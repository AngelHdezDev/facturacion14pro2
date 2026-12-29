<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

final class ClientPortalAccess
{
    private ?array $companies = null;
    private ?array $movementCompany = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $userId,
        public readonly int $walletId,
        private int $requestedCompanyId = 0,
        public readonly bool $totalInvoice = false
    )
    {
    }

    public static function canAccessRole(string $role): bool
    {
        return trim($role) !== '';
    }

    public static function isTotalInvoiceRole(string $role): bool
    {
        return self::canAccessRole($role) && strtolower(trim($role)) !== 'cliente';
    }

    public static function canAccessClientFeatures(string $role): bool
    {
        return strtolower(trim($role)) === 'cliente' || self::isAdministratorRole($role);
    }

    public static function isAdministratorRole(string $role): bool
    {
        return in_array(strtolower(trim($role)), ['administrador', 'administrador_b'], true);
    }

    public static function load(PDO $pdo, int $userId, int $companyId = 0, bool $fiscal = false): self
    {
        $query = $pdo->prepare('SELECT c.id, u.tipo FROM usuarios u
            LEFT JOIN clientes c ON c.id = u.cliente WHERE u.id = :user');
        $query->execute(['user' => $userId]);
        $account = $query->fetch();
        $totalInvoice = $fiscal && self::isTotalInvoiceRole((string) ($account['tipo'] ?? ''));
        return new self($pdo, $userId, (int) ($account['id'] ?? 0), $totalInvoice ? 0 : $companyId, $totalInvoice);
    }

    public static function allowsRoute(array $query, string $method): bool
    {
        if (($query['security'] ?? '') === 'password') {
            return in_array($method, ['GET', 'POST'], true) && count($query) === 1;
        }
        if (($query['invoice'] ?? '') === 'provider-upload') {
            return in_array($method, ['GET', 'POST'], true) && count($query) === 1;
        }
        if (array_key_exists('movement_company', $query)) {
            if (($query['invoice'] ?? '') !== 'create'
                && !(($query['invoice'] ?? '') === 'edit' && isset($query['payment_id'], $query['id']))
                && !(($query['invoice'] ?? '') === 'list' && $method === 'POST' && isset($query['payment_id'], $query['id']))
                && !in_array($query['complement'] ?? '', ['create', 'detail'], true)
                && ($query['document'] ?? '') !== 'invoice_pdf') {
                return false;
            }
            unset($query['movement_company']);
        }
        if (isset($query['movement'], $query['export'])
            && ($query['movement'] !== 'asignados' || $query['export'] !== 'xlsx')) {
            return false;
        }
        foreach ([
            'movement' => [['asignados', 'cartera'], ['GET'], 'client q from to date_type movement_type doc_filter company_exclude per_page page capture_movement export'],
            'invoice' => [['list', 'create', 'edit', 'complements'], ['GET', 'POST'], 'id q from to pending automatic page per_page export payment_method payment_status payment_id data client company return_movement'],
            'complement' => [['list', 'create', 'detail'], ['GET', 'POST'], 'id q from to page per_page export payment_id invoice_id data client company_id lookup_mode uuid receiver_id return_movement'],
            'document' => [['invoice_pdf', 'invoice_pre_pdf', 'invoice_xml', 'invoice_pre_xml', 'complement_pdf', 'complement_xml'], ['GET'], 'id payment_id'],
            'invoice_email' => [['1'], ['POST'], ''],
            'invoice_status' => [['1'], ['POST'], ''],
            'associated_complement_status' => [['1'], ['POST'], ''],
            'complement_email' => [['1'], ['POST'], ''],
            'global_search' => [['1'], ['GET'], 'q'],
            'security' => [['passkeys'], ['GET'], ''],
            'company_context' => [['select'], ['GET', 'POST'], 'q'],
        ] as $route => [$values, $methods, $parameters]) {
            if (isset($query[$route])) {
                return in_array($query[$route], $values, true)
                    && in_array($method, $methods, true)
                    && array_diff(array_keys($query), [$route, ...explode(' ', $parameters)]) === [];
            }
        }
        return false;
    }

    public static function movementModules(): array
    {
        $movements = array_intersect_key(Movements::all(), ['asignados' => true, 'cartera' => true]);
        unset($movements['asignados']['action']);
        $movements['asignados']['description'] = 'Consulta los movimientos de tu cartera y filtra los que no tienen un documento asociado.';
        $movements['cartera']['label'] = 'Mi cartera';
        return $movements;
    }

    public function companies(): array
    {
        if ($this->companies === null) {
            if ($this->totalInvoice) {
                return $this->companies = $this->pdo->query('SELECT id, razon, rfc FROM empresas ORDER BY razon, id')->fetchAll();
            }
            $query = $this->pdo->prepare('SELECT e.id, e.razon, e.rfc, cc.id AS receiver_id, cc.clave_corta
                FROM empresas e
                LEFT JOIN claves_cortas cc ON cc.id = (
                    SELECT MIN(candidate.id) FROM claves_cortas candidate
                    WHERE candidate.id_cliente = :wallet
                      AND TRIM(COALESCE(e.rfc, "")) <> ""
                      AND UPPER(TRIM(candidate.rfc)) = UPPER(TRIM(e.rfc))
                )
                WHERE EXISTS (SELECT 1 FROM cliente_empresa ce WHERE ce.id_usuario = :user AND ce.id_empresa = e.id)
                ORDER BY e.razon, e.id');
            $query->execute(['user' => $this->userId, 'wallet' => $this->walletId]);
            $this->companies = $query->fetchAll();
        }
        return $this->companies;
    }

    public function activeCompany(): ?array
    {
        if ($this->movementCompany !== null) {
            return $this->movementCompany;
        }
        if ($this->requestedCompanyId <= 0 || (!$this->totalInvoice && $this->walletId <= 0)) {
            return null;
        }
        foreach ($this->companies() as $company) {
            if ((int) $company['id'] === $this->requestedCompanyId) {
                return $company;
            }
        }
        return null;
    }

    public function companiesInContext(): array
    {
        $company = $this->activeCompany();
        return $company === null ? $this->companies() : [$company];
    }

    public function companyCondition(string $column): string
    {
        $companyIds = array_map('intval', array_column($this->companiesInContext(), 'id'));
        return $companyIds === [] ? '1 = 0' : "{$column} IN (" . implode(', ', $companyIds) . ')';
    }

    public function ownedCompanyCondition(string $column): string
    {
        return "EXISTS (SELECT 1 FROM cliente_empresa ce
            WHERE ce.id_usuario = {$this->userId} AND ce.id_empresa = {$column} AND ce.tipo_rel = 1)";
    }

    public function walletOptions(): array
    {
        if ($this->totalInvoice) {
            return $this->pdo->query('SELECT id, nombre FROM clientes ORDER BY nombre, id')->fetchAll();
        }
        $query = $this->pdo->prepare('SELECT id, nombre FROM clientes WHERE id = :wallet');
        $query->execute(['wallet' => $this->walletId]);
        return $query->fetchAll();
    }

    public function canIssue(int $companyId): bool
    {
        return ($this->totalInvoice || $this->walletId > 0) && $companyId > 0
            && ((int) ($this->movementCompany['id'] ?? 0) === $companyId
                || in_array($companyId, array_map('intval', array_column($this->companies(), 'id')), true));
    }

    public function assertCompany(int $companyId): void
    {
        if (!$this->canIssue($companyId)) {
            throw new RuntimeException('La empresa emisora no está autorizada para tu usuario.');
        }
    }

    public function selectCompanyForRequest(int $companyId): void
    {
        $this->assertCompany($companyId);
        $this->requestedCompanyId = $companyId;
    }

    public function selectMovementCompanyForRequest(int $paymentId, int $companyId, ?string $linkedDocument = null, int $documentId = 0): void
    {
        $query = $this->pdo->prepare("SELECT e.id, e.razon, e.rfc, p.id_factura, p.id_factura_res
            FROM pagos p
            LEFT JOIN captura ca ON ca.id = p.id_captura
            INNER JOIN empresas e ON e.id = CAST(COALESCE(ca.razon, p.empresa) AS UNSIGNED)
            WHERE p.id = :payment AND e.id = :company AND p.status = 'asignado'
              AND TRIM(p.tipo_movimiento) NOT IN ('Retiro', 'Abono por comisión')
              AND p.banco NOT IN ('STP', '99') AND COALESCE(p.id_factura, 0) <> 2" . $this->scope('p.nombre'));
        $query->execute(['payment' => $paymentId, 'company' => $companyId]);
        $company = $query->fetch();
        if (!$company) {
            throw new RuntimeException('El depósito no está disponible para esta cartera y empresa.');
        }
        if ($linkedDocument !== null) {
            $complementReference = trim((string) $company['id_factura_res']);
            $linkedId = $linkedDocument === 'factura'
                ? Movements::invoiceDocumentId($company['id_factura'])
                : (ctype_digit($complementReference) ? (int) $complementReference : 0);
            if ($documentId <= 0 || $linkedId !== $documentId) {
                throw new RuntimeException('El documento no está vinculado al depósito.');
            }
        }
        $this->movementCompany = $company;
    }

    public function forAllAuthorizedCompanies(): self
    {
        $access = clone $this;
        $access->requestedCompanyId = 0;
        $access->movementCompany = null;
        return $access;
    }

    public function assertCompanyInContext(int $companyId): void
    {
        $this->assertCompany($companyId);
        $active = $this->activeCompany();
        if ($active !== null && (int) $active['id'] !== $companyId) {
            throw new RuntimeException('La empresa no coincide con la seleccionada en el portal.');
        }
    }

    public function assertWallet(mixed $walletId): void
    {
        if ($this->totalInvoice) {
            $walletId = filter_var($walletId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($walletId !== false) {
                $query = $this->pdo->prepare('SELECT 1 FROM clientes WHERE id = :wallet');
                $query->execute(['wallet' => $walletId]);
                if ($query->fetchColumn() !== false) {
                    return;
                }
            }
            throw new RuntimeException('Selecciona una cartera válida.');
        }
        if ($this->walletId <= 0 || (string) $walletId !== (string) $this->walletId) {
            throw new RuntimeException('El registro no está disponible para tu cartera.');
        }
    }

    public function scope(string $column, ?string $companyColumn = null): string
    {
        if ($this->totalInvoice) {
            $company = $this->activeCompany();
            return $companyColumn === null || $company === null ? '' : ' AND ' . $this->companyCondition($companyColumn);
        }
        // El ID se obtiene de la base de datos y se convierte a entero al cargar el usuario.
        if ($this->walletId <= 0) {
            return ' AND 1 = 0';
        }
        $scope = " AND {$column} = '{$this->walletId}'";
        return $companyColumn === null ? $scope : $scope . ' AND ' . $this->companyCondition($companyColumn);
    }

    public function visibleDocumentCompanies(string $kind, array $ids, bool $includeWalletCompanies = false): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $table = $this->documentTable($kind);
        $visible = [];
        foreach (array_chunk($ids, 1000) as $batch) {
            $placeholders = implode(',', array_fill(0, count($batch), '?'));
            $query = $this->pdo->prepare("SELECT id, razon FROM {$table} WHERE id IN ({$placeholders})"
                . ($kind === 'factura' ? ' AND COALESCE(desactivado, 0) = 0' : '')
                . $this->scope('nombre', $includeWalletCompanies ? null : 'razon'));
            $query->execute($batch);
            $visible += $query->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        return $visible;
    }

    public function assertDocument(string $kind, int $id, bool $issuing = false): void
    {
        $table = $this->documentTable($kind);
        $query = $this->pdo->prepare("SELECT razon, nombre FROM {$table} WHERE id = :id"
            . ($kind === 'factura' ? ' AND COALESCE(desactivado, 0) = 0' : '')
            . $this->scope('nombre', 'razon'));
        $query->execute(['id' => $id]);
        $document = $query->fetch();
        if (!$document) {
            throw new RuntimeException('El documento no está disponible para tu cartera y empresa seleccionada.');
        }
        if ($issuing) {
            $this->assertCompany((int) $document['razon']);
        }
        if ($kind === 'complemento') {
            $walletId = $this->totalInvoice ? (int) $document['nombre'] : $this->walletId;
            $relations = $this->pdo->prepare('SELECT 1 FROM facturar_rel_complementos rel
                WHERE rel.id_complemento = :id AND NOT EXISTS (
                    SELECT 1 FROM facturas f WHERE f.id = rel.id_factura AND f.nombre = :wallet
                ) LIMIT 1');
            $relations->execute(['id' => $id, 'wallet' => (string) $walletId]);
            if ($relations->fetchColumn() !== false) {
                throw new RuntimeException('El archivo completo requiere revisión de un administrador porque incluye facturas fuera de tu cartera.');
            }
        }
    }

    private function documentTable(string $kind): string
    {
        return match ($kind) {
            'factura' => 'facturas',
            'complemento' => 'facturas_complementos',
        };
    }
}
