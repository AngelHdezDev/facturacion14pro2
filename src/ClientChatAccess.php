<?php

declare(strict_types=1);

namespace App;

use PDO;

final class ClientChatAccess
{
    private function __construct(
        public readonly ClientPortalAccess $portal,
        public readonly string $signature
    ) {}

    public static function load(PDO $pdo, int $user, int $company): self
    {
        $query = $pdo->prepare('SELECT c.id, u.tipo FROM usuarios u JOIN clientes c ON c.id = u.cliente
            WHERE u.id = ?');
        $query->execute([$user]);
        $account = $query->fetch(PDO::FETCH_ASSOC);
        $wallet = (int) ($account['id'] ?? 0);
        if ($wallet <= 0 || !ClientPortalAccess::canAccessClientFeatures((string) ($account['tipo'] ?? ''))) {
            throw new ChatException('Tu cuenta no tiene acceso al asistente de cartera.', 403);
        }
        $portal = new ClientPortalAccess($pdo, $user, $wallet, $company);
        $companies = array_map('intval', array_column($portal->companies(), 'id'));
        sort($companies, SORT_NUMERIC);
        $active = (int) ($portal->activeCompany()['id'] ?? 0);
        if ($company > 0 && $active !== $company) {
            throw new ChatException('La empresa seleccionada ya no está disponible. Actualiza el contexto del portal.', 403);
        }
        $scope = hash('sha256', ChatRepository::json([$user, $wallet, $active, $companies]));
        return new self($portal, 'portal-clientes:v1:' . $scope);
    }
}
