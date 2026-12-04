<?php

declare(strict_types=1);

namespace App;

use PDO;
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
            $query = $this->pdo->prepare('INSERT INTO preingreso_provedores (id_usuario, id_cartera, ruta_relativa, procesado)
                VALUES (:operator, :wallet, :path, 0)');
            $query->execute(['operator' => $operatorId, 'wallet' => $walletId, 'path' => $path]);
        } catch (Throwable $exception) {
            error_log('Registro de preingreso de proveedor: ' . $exception->getMessage());
            try {
                $this->storage->delete($path);
            } catch (Throwable $cleanupError) {
                error_log('Limpieza de documento de proveedor: ' . $cleanupError->getMessage());
            }
            throw new RuntimeException('No fue posible registrar el documento de proveedor.', 0, $exception);
        }

        return ['id' => (int) $this->pdo->lastInsertId(), 'path' => $path];
    }
}
