<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DomainException;
use PDO;
use RuntimeException;
use Throwable;

final class ProviderReceiverRegistration
{
    private const RFC_SEPARATORS = '[\s\p{Z}\p{Pd}\x{FEFF}]+';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function hasReceiverData(array $result): bool
    {
        return array_intersect(['clave_corta', 'razon_social', 'rfc'], array_keys($result)) !== [];
    }

    /** @return array{receiver_id: int, updated: bool}|null */
    public function save(array $result, int $intakeId, int $walletId, int $operatorId, bool $storesValidation = false): ?array
    {
        // Una respuesta que solo confirma la recepción aún no contiene una clave corta.
        if (!self::hasReceiverData($result)) {
            return null;
        }
        $code = self::text($result, 'clave_corta', 24);
        $name = self::text($result, 'razon_social', 200);
        $rfc = self::normalizeRfc(self::text($result, 'rfc', 100) ?? '');
        if (!preg_match('/^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/uD', $rfc)) {
            throw new DomainException('La respuesta de n8n debe incluir un RFC válido.');
        }
        $postalCode = self::text($result, 'cp', 5);
        if (is_int($result['cp'] ?? null) && $result['cp'] >= 1000 && $result['cp'] < 10000) {
            $postalCode = str_pad((string) $result['cp'], 5, '0', STR_PAD_LEFT);
        }
        if ($postalCode !== null && !preg_match('/^[0-9]{5}$/D', $postalCode)) {
            throw new DomainException('El código postal devuelto por n8n no tiene cinco dígitos.');
        }
        $fields = [
            'domicilio' => self::text($result, 'domicilio') ?? '',
            'facturacion_automatica' => self::text($result, 'facturacion_automatica', 5) ?? 'No',
            'cp' => $postalCode,
            'regimen_fiscal' => self::unsignedInteger($result, 'regimen_fiscal'),
            'correo_respuesta' => self::text($result, 'correo_respuesta', 256),
            'documentos_vivos' => self::unsignedInteger($result, 'documentos_vivos'),
        ];
        $date = self::modificationDate($result);
        $data = ['rfc' => $rfc] + array_filter(
            ['clave_corta' => $code, 'razon_social' => $name, 'fecha_mod' => $date],
            static fn (?string $value): bool => $value !== null
        );

        $this->pdo->beginTransaction();
        try {
            $wallet = $this->pdo->prepare('SELECT id FROM clientes WHERE id = :id FOR UPDATE');
            $wallet->execute(['id' => $walletId]);
            if ($wallet->fetchColumn() === false) {
                throw new RuntimeException('La cartera del documento ya no está disponible.');
            }
            $wallet->closeCursor();

            $existing = $this->pdo->prepare("SELECT id, rfc, clave_corta = :preferred_code AS matches_code
                FROM claves_cortas WHERE id_cliente = :wallet
                    AND (clave_corta = :code OR REGEXP_REPLACE(UPPER(rfc), :separators, '') = :rfc)
                ORDER BY matches_code DESC, id");
            $existing->execute(['wallet' => $walletId, 'preferred_code' => $code, 'code' => $code,
                'separators' => self::RFC_SEPARATORS, 'rfc' => $rfc]);
            $receiverId = null;
            foreach ($existing->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
                if (self::normalizeRfc((string) $candidate['rfc']) === $rfc) {
                    $receiverId ??= (int) $candidate['id'];
                } elseif ($candidate['matches_code']) {
                    throw new DomainException('La clave corta devuelta ya está asociada a otro RFC en esta cartera.');
                }
            }
            $updated = $receiverId !== null;
            if (!$updated) {
                if ($code === null || $name === null) {
                    throw new DomainException('Para registrar un RFC nuevo, n8n debe devolver su clave corta y razón social.');
                }
                $values = $data + $fields + ['id_cliente' => $walletId, 'usuario_crea' => $operatorId];
                $columns = array_keys($values);
                $insert = $this->pdo->prepare('INSERT INTO claves_cortas (' . implode(', ', $columns)
                    . ') VALUES (:' . implode(', :', $columns) . ')');
                $insert->execute($values);
                $receiverId = (int) $this->pdo->lastInsertId();
            } else {
                $values = $data + array_intersect_key($fields, $result);
                $assignments = array_map(static fn (string $column): string => "$column = :$column", array_keys($values));
                $update = $this->pdo->prepare('UPDATE claves_cortas SET ' . implode(', ', $assignments)
                    . ' WHERE id = :receiver AND id_cliente = :wallet');
                $update->execute($values + ['receiver' => $receiverId, 'wallet' => $walletId]);
            }

            $intake = ['id' => $intakeId, 'wallet' => $walletId];
            $validation = $storesValidation ? ', valido = 1' : '';
            $mark = $this->pdo->prepare("UPDATE preingreso_provedores SET procesado = 1{$validation} WHERE id = :id AND id_cartera = :wallet");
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
            return ['receiver_id' => $receiverId, 'updated' => $updated];
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function modificationDate(array $result): ?string
    {
        $value = self::text($result, 'fecha', 40);
        if ($value === null) {
            return null;
        }
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s.uP'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
            if ($date !== false && DateTimeImmutable::getLastErrors() === false) {
                return $date->format(str_contains($format, ':') ? 'Y-m-d H:i:s' : 'Y-m-d');
            }
        }
        throw new DomainException('La fecha devuelta por n8n no es válida.');
    }

    private static function normalizeRfc(string $value): string
    {
        return preg_replace('/' . self::RFC_SEPARATORS . '/u', '', mb_strtoupper($value, 'UTF-8')) ?? '';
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
            throw new DomainException('La respuesta de n8n contiene un valor inválido para ' . $field . '.');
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
            throw new DomainException('La respuesta de n8n contiene un entero inválido para ' . $field . '.');
        }
        return $number;
    }
}
