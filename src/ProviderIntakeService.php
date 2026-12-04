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
        private readonly ProviderDocumentStorage $storage
    ) {
    }

    /** @return array{id: int, path: string} */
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

        return ['id' => (int) $this->pdo->lastInsertId(), 'path' => $path];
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
