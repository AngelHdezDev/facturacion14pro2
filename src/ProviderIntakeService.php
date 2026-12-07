<?php

declare(strict_types=1);

namespace App;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class ProviderIntakeService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ProviderDocumentStorage $storage,
        private readonly ProviderDocumentLink $link,
        private readonly ProviderDocumentAnalyzer $analyzer,
    ) {
    }

    /** @return array{id: int, path: string, receiver_id: ?int} */
    public function register(array $upload, int $walletId, int $operatorId): array
    {
        $path = $this->storage->store($upload, $walletId, $operatorId);

        try {
            $columns = $this->pdo->query("SHOW COLUMNS FROM preingreso_provedores WHERE Field IN ('id_usuario', 'id_usario')")
                ->fetchAll(PDO::FETCH_COLUMN);
            $userColumn = match (true) {
                in_array('id_usuario', $columns, true) => 'id_usuario',
                in_array('id_usario', $columns, true) => 'id_usario',
                default => throw new RuntimeException('La tabla preingreso_provedores no tiene id_usuario ni id_usario.'),
            };
            $query = $this->pdo->prepare("INSERT INTO preingreso_provedores ({$userColumn}, id_cartera, ruta_relativa, procesado)
                VALUES (:operator, :wallet, :path, 0)");
            $query->execute(['operator' => $operatorId, 'wallet' => $walletId, 'path' => $path]);
        } catch (Throwable $exception) {
            error_log('Registro de preingreso de proveedor: ' . $exception->getMessage());
            if ($exception instanceof PDOException && in_array((int) ($exception->errorInfo[1] ?? 0), [1054, 1146], true)) {
                $this->logActiveTableSchema();
            }
            try {
                $this->storage->delete($path);
            } catch (Throwable $cleanupError) {
                error_log('Limpieza de documento de proveedor: ' . $cleanupError->getMessage());
            }
            throw new RuntimeException('No fue posible registrar el documento de proveedor.', 0, $exception);
        }

        $intakeId = (int) $this->pdo->lastInsertId();
        $receiverId = null;
        try {
            $result = $this->analyzer->analyze($this->link->create($path), $walletId);
            $receiverId = $this->saveReceiver($result, $intakeId, $walletId, $operatorId);
        } catch (Throwable $exception) {
            error_log('Análisis de proveedor #' . $intakeId . ': ' . $exception->getMessage());
        }
        return ['id' => $intakeId, 'path' => $path, 'receiver_id' => $receiverId];
    }

    private function saveReceiver(array $result, int $intakeId, int $walletId, int $operatorId): int
    {
        if (array_is_list($result) && count($result) === 1 && is_array($result[0])) {
            $result = $result[0];
        }
        $code = self::text($result, 'clave_corta', 24) ?? '';
        $name = self::text($result, 'razon_social', 200) ?? '';
        $rfc = mb_strtoupper(self::text($result, 'rfc', 100) ?? '', 'UTF-8');
        $postalCode = self::text($result, 'cp', 6);
        $regime = self::unsignedInteger($result, 'regimen_fiscal');
        if ($code === '' || $name === '' || !preg_match('/^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/uD', $rfc)
            || ($postalCode !== null && !preg_match('/^\d{5}$/D', $postalCode))) {
            throw new RuntimeException('El análisis no devolvió una clave corta, razón social y RFC válidos o el código postal es inválido.');
        }
        $this->pdo->beginTransaction();
        try {
            $wallet = $this->pdo->prepare('SELECT id FROM clientes WHERE id = :wallet FOR UPDATE');
            $wallet->execute(['wallet' => $walletId]);
            if ($wallet->fetchColumn() === false) {
                throw new RuntimeException('La cartera del documento ya no está disponible.');
            }
            $wallet->closeCursor();

            $existing = $this->pdo->prepare('SELECT id, rfc FROM claves_cortas
                WHERE id_cliente = :wallet AND clave_corta = :code ORDER BY id LIMIT 1');
            $existing->execute(['wallet' => $walletId, 'code' => $code]);
            $receiver = $existing->fetch(PDO::FETCH_ASSOC);
            if ($receiver !== false) {
                if (mb_strtoupper(trim($receiver['rfc']), 'UTF-8') !== $rfc) {
                    throw new RuntimeException('La clave corta devuelta ya pertenece a otro RFC de la cartera.');
                }
                $receiverId = (int) $receiver['id'];
            } else {
                $insert = $this->pdo->prepare('INSERT INTO claves_cortas
                    (id_cliente, usuario_crea, clave_corta, razon_social, rfc, domicilio, facturacion_automatica,
                     cp, regimen_fiscal, correo_respuesta, documentos_vivos)
                    VALUES (:wallet, :operator, :code, :name, :rfc, :address, :automatic,
                            :postal_code, :regime, :email, :live_documents)');
                $insert->execute([
                    'wallet' => $walletId, 'operator' => $operatorId, 'code' => $code, 'name' => $name, 'rfc' => $rfc,
                    'address' => self::text($result, 'domicilio') ?? '',
                    'automatic' => self::text($result, 'facturacion_automatica', 5) ?? 'No',
                    'postal_code' => $postalCode, 'regime' => $regime,
                    'email' => self::text($result, 'correo_respuesta', 256),
                    'live_documents' => self::unsignedInteger($result, 'documentos_vivos'),
                ]);
                $receiverId = (int) $this->pdo->lastInsertId();
            }
            $mark = $this->pdo->prepare('UPDATE preingreso_provedores SET procesado = 1 WHERE id = :id AND id_cartera = :wallet');
            $mark->execute(['id' => $intakeId, 'wallet' => $walletId]);
            if ($mark->rowCount() !== 1) {
                throw new RuntimeException('No se pudo marcar el preingreso como procesado.');
            }
            $this->pdo->commit();
            return $receiverId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function text(array $result, string $field, ?int $limit = null): ?string
    {
        $value = $result[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if ((!is_string($value) && !is_int($value))
            || ($limit !== null && mb_strlen(trim((string) $value), 'UTF-8') > $limit)) {
            throw new RuntimeException('El análisis devolvió un valor inválido para ' . $field . '.');
        }
        $text = trim((string) $value);
        return $text === '' ? null : $text;
    }

    private static function unsignedInteger(array $result, string $field): ?int
    {
        $value = self::text($result, $field);
        if ($value === null) {
            return null;
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
        if ($integer === false) {
            throw new RuntimeException('El análisis devolvió un entero inválido para ' . $field . '.');
        }
        return $integer;
    }

    private function logActiveTableSchema(): void
    {
        try {
            $context = $this->pdo->query("SELECT DATABASE() AS base, @@hostname AS servidor, @@port AS puerto,
                (SELECT TABLE_TYPE FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'preingreso_provedores') AS tipo_tabla,
                (SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION)
                 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'preingreso_provedores') AS columnas,
                (SELECT GROUP_CONCAT(TRIGGER_NAME ORDER BY TRIGGER_NAME)
                 FROM information_schema.TRIGGERS
                 WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'preingreso_provedores'
                   AND EVENT_MANIPULATION = 'INSERT') AS triggers_insert")->fetch();
            error_log('Esquema activo de preingreso_provedores: ' . json_encode($context, JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (Throwable $exception) {
            error_log('No fue posible consultar el esquema de preingreso_provedores: ' . $exception->getMessage());
        }
    }
}
