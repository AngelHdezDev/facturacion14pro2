<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;
use Throwable;

final class ProviderReceiverRegistration
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function save(array $result, int $intakeId, int $walletId, int $operatorId): ?int
    {
        // Una respuesta que solo confirma la recepción aún no contiene una clave corta.
        if (array_intersect(['clave_corta', 'razon_social', 'rfc'], array_keys($result)) === []) {
            return null;
        }
        $code = self::text($result, 'clave_corta', 24);
        $name = self::text($result, 'razon_social', 200);
        $rfc = self::normalizeRfc(self::text($result, 'rfc', 100) ?? '');
        if ($code === null || $name === null || !preg_match('/^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/uD', $rfc)) {
            throw new RuntimeException('La respuesta de n8n debe incluir clave corta, razón social y RFC válidos.');
        }
        $postalCode = self::text($result, 'cp', 5);
        if (is_int($result['cp'] ?? null) && $result['cp'] >= 1000 && $result['cp'] < 10000) {
            $postalCode = str_pad((string) $result['cp'], 5, '0', STR_PAD_LEFT);
        }
        if ($postalCode !== null && !preg_match('/^[0-9]{5}$/D', $postalCode)) {
            throw new RuntimeException('El código postal devuelto por n8n no tiene cinco dígitos.');
        }

        $this->pdo->beginTransaction();
        try {
            $wallet = $this->pdo->prepare('SELECT id FROM clientes WHERE id = :id FOR UPDATE');
            $wallet->execute(['id' => $walletId]);
            if ($wallet->fetchColumn() === false) {
                throw new RuntimeException('La cartera del documento ya no está disponible.');
            }
            $wallet->closeCursor();

            $existing = $this->pdo->prepare('SELECT id, rfc FROM claves_cortas
                WHERE id_cliente = :wallet AND clave_corta = :code ORDER BY id LIMIT 1');
            $existing->execute(['wallet' => $walletId, 'code' => $code]);
            $receiver = $existing->fetch(PDO::FETCH_ASSOC);
            if ($receiver !== false && self::normalizeRfc($receiver['rfc']) !== $rfc) {
                throw new RuntimeException('La clave corta devuelta ya está asociada a otro RFC en esta cartera.');
            }
            if ($receiver === false) {
                $insert = $this->pdo->prepare('INSERT INTO claves_cortas
                    (id_cliente, usuario_crea, clave_corta, razon_social, rfc, domicilio, facturacion_automatica,
                     cp, regimen_fiscal, correo_respuesta, documentos_vivos)
                    VALUES (:wallet, :operator, :code, :name, :rfc, :address, :automatic,
                            :postal_code, :regime, :email, :live_documents)');
                $insert->execute([
                    'wallet' => $walletId, 'operator' => $operatorId, 'code' => $code, 'name' => $name, 'rfc' => $rfc,
                    'address' => self::text($result, 'domicilio') ?? '',
                    'automatic' => self::text($result, 'facturacion_automatica', 5) ?? 'No',
                    'postal_code' => $postalCode, 'regime' => self::unsignedInteger($result, 'regimen_fiscal'),
                    'email' => self::text($result, 'correo_respuesta', 256),
                    'live_documents' => self::unsignedInteger($result, 'documentos_vivos'),
                ]);
                $receiverId = (int) $this->pdo->lastInsertId();
            } else {
                $receiverId = (int) $receiver['id'];
            }

            $intake = ['id' => $intakeId, 'wallet' => $walletId];
            $mark = $this->pdo->prepare('UPDATE preingreso_provedores SET procesado = 1 WHERE id = :id AND id_cartera = :wallet');
            $mark->execute($intake);
            if ($mark->rowCount() === 0) {
                $check = $this->pdo->prepare('SELECT 1 FROM preingreso_provedores
                    WHERE id = :id AND id_cartera = :wallet AND procesado = 1');
                $check->execute($intake);
                if ($check->fetchColumn() === false) {
                    throw new RuntimeException('El preingreso del documento no está disponible en la cartera.');
                }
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

    private static function normalizeRfc(string $value): string
    {
        return preg_replace('/[\s\p{Z}\p{Pd}\x{FEFF}]+/u', '', mb_strtoupper($value, 'UTF-8')) ?? '';
    }

    private static function text(array $result, string $field, ?int $limit = null): ?string
    {
        $value = $result[$field] ?? null;
        if ($value === null) {
            return null;
        }
        $text = is_string($value) || is_int($value)
            ? preg_replace('/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', (string) $value)
            : null;
        if ($text === null || ($limit !== null && mb_strlen($text, 'UTF-8') > $limit)) {
            throw new RuntimeException('La respuesta de n8n contiene un valor inválido para ' . $field . '.');
        }
        return $text === '' ? null : $text;
    }

    private static function unsignedInteger(array $result, string $field): ?int
    {
        $value = self::text($result, $field);
        if ($value === null) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
        if ($number === false) {
            throw new RuntimeException('La respuesta de n8n contiene un entero inválido para ' . $field . '.');
        }
        return $number;
    }
}
