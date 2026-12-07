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

    /** @return array{id: int, path: string, receiver_id: ?int, analysis_error: ?string} */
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
        $analysisError = null;
        try {
            $result = $this->analyzer->analyze($this->link->create($path), $walletId);
            $receiverId = $this->saveReceiver($result, $intakeId, $walletId, $operatorId);
        } catch (ProviderAnalysisException $exception) {
            $analysisError = $exception->getMessage();
            error_log('Análisis de proveedor #' . $intakeId . ': ' . $analysisError);
        } catch (PDOException $exception) {
            $analysisError = 'Se recibieron los datos de n8n, pero la base de datos no pudo guardar la clave corta.';
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
            $databaseCode = (int) ($exception->errorInfo[1] ?? 0);
            error_log("Análisis de proveedor #{$intakeId}: Error al guardar la clave corta (SQLSTATE {$sqlState}, error {$databaseCode}).");
        } catch (Throwable $exception) {
            $analysisError = 'El servidor no pudo completar el análisis. Consulta el registro con el número de preingreso.';
            error_log('Análisis de proveedor #' . $intakeId . ': ' . $exception::class . ' en '
                . basename($exception->getFile()) . ':' . $exception->getLine());
        }
        return ['id' => $intakeId, 'path' => $path, 'receiver_id' => $receiverId, 'analysis_error' => $analysisError];
    }

    private function saveReceiver(array $result, int $intakeId, int $walletId, int $operatorId): int
    {
        $result = self::receiverFields($result);
        $code = self::text($result, 'clave_corta', 24) ?? '';
        $name = self::text($result, 'razon_social', 200) ?? '';
        $rfc = self::normalizeRfc(self::text($result, 'rfc', 100) ?? '');
        $missing = array_keys(array_filter(['clave_corta' => $code, 'razon_social' => $name, 'rfc' => $rfc],
            static fn (string $value): bool => $value === ''));
        if ($missing !== []) {
            throw new ProviderAnalysisException('La respuesta de n8n no incluye estos campos: ' . implode(', ', $missing) . '.');
        }
        $postalCode = self::text($result, 'cp', 6);
        if (is_int($result['cp'] ?? null) && $result['cp'] >= 1000 && $result['cp'] < 10000) {
            $postalCode = str_pad((string) $result['cp'], 5, '0', STR_PAD_LEFT);
        }
        $regime = self::unsignedInteger($result, 'regimen_fiscal');
        if (!preg_match('/^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/uD', $rfc)) {
            throw new ProviderAnalysisException('n8n devolvió un RFC con formato inválido.');
        }
        if ($postalCode !== null && !preg_match('/^\d{5}$/D', $postalCode)) {
            throw new ProviderAnalysisException('n8n devolvió un código postal que no tiene cinco dígitos.');
        }
        $this->pdo->beginTransaction();
        try {
            $wallet = $this->pdo->prepare('SELECT id FROM clientes WHERE id = :wallet FOR UPDATE');
            $wallet->execute(['wallet' => $walletId]);
            if ($wallet->fetchColumn() === false) {
                throw new ProviderAnalysisException('La cartera del documento ya no está disponible.');
            }
            $wallet->closeCursor();

            $existing = $this->pdo->prepare('SELECT id, rfc FROM claves_cortas
                WHERE id_cliente = :wallet AND clave_corta = :code ORDER BY id LIMIT 1');
            $existing->execute(['wallet' => $walletId, 'code' => $code]);
            $receiver = $existing->fetch(PDO::FETCH_ASSOC);
            if ($receiver !== false) {
                if (self::normalizeRfc($receiver['rfc']) !== $rfc) {
                    throw new ProviderAnalysisException('La clave corta devuelta ya pertenece a otro RFC de la cartera.');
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
                throw new ProviderAnalysisException('No se pudo marcar el preingreso como procesado.');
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

    private static function receiverFields(array $result): array
    {
        for ($depth = 0; $depth < 4; $depth++) {
            if (array_intersect(['clave_corta', 'razon_social', 'rfc', 'cp'], array_keys($result))) {
                break;
            }
            $nested = array_is_list($result) && count($result) === 1
                ? $result[0]
                : ($result['json'] ?? $result['data'] ?? $result['output'] ?? null);
            if (is_string($nested)) {
                $nested = json_decode($nested, true);
            }
            if (!is_array($nested)) {
                break;
            }
            $result = $nested;
        }
        return $result;
    }

    private static function text(array $result, string $field, ?int $limit = null): ?string
    {
        $value = $result[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_int($value)) {
            throw new ProviderAnalysisException('El análisis devolvió un valor inválido para ' . $field . '.');
        }
        $text = preg_replace('/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', (string) $value);
        if ($text === null || ($limit !== null && mb_strlen($text, 'UTF-8') > $limit)) {
            throw new ProviderAnalysisException('El análisis devolvió un valor inválido para ' . $field . '.');
        }
        return $text === '' ? null : $text;
    }

    private static function normalizeRfc(string $rfc): string
    {
        return preg_replace('/[\s\p{Z}\p{Pd}\x{FEFF}]+/u', '', mb_strtoupper($rfc, 'UTF-8')) ?? '';
    }

    private static function unsignedInteger(array $result, string $field): ?int
    {
        $value = self::text($result, $field);
        if ($value === null) {
            return null;
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
        if ($integer === false) {
            throw new ProviderAnalysisException('El análisis devolvió un entero inválido para ' . $field . '.');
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
