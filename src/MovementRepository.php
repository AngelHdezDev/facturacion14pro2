<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;
use Throwable;

final class MovementRepository
{
    private const ASSIGNED_PAYMENT_CONDITION = "p.status = 'asignado' AND p.tipo_movimiento <> 'Abono por comisión'
        AND p.banco <> 'STP' AND p.banco <> '99' AND COALESCE(p.id_factura, 0) <> 2";

    public function __construct(private readonly PDO $pdo, private readonly ClientPortalAccess $portal)
    {
    }

    private function listingQuery(
        string $view,
        array $definition,
        string $search,
        ?int $clientId = null,
        array|string $documentFilters = [],
        string $movementTypeFilter = '',
        string $dateFrom = '',
        string $dateTo = '',
        string $dateType = 'assigned',
        array $excludedCompanyIds = [],
        bool $includeExportFields = false
    ): array
    {
        if ($this->portal !== null) {
            if (!in_array($view, ['asignados', 'cartera'], true)) {
                throw new RuntimeException('Tu usuario no tiene acceso a esta consulta de movimientos.');
            }
            $clientId = $this->portal->walletId;
            $this->portal->assertWallet($clientId);
        }
        $filterByClient = $clientId !== null && $clientId > 0 && in_array($view, ['asignados', 'reasignar', 'totales', 'cartera'], true);
        $documentFilters = is_array($documentFilters) ? $documentFilters : [$documentFilters];
        $documentFilters = $view === 'asignados'
            ? array_values(array_unique(array_intersect(
                array_map('strval', $documentFilters),
                ['document', 'none']
            )))
            : [];
        if (in_array('document', $documentFilters, true)
            && in_array('none', $documentFilters, true)) {
            $documentFilters = array_values(array_filter(
                $documentFilters,
                static fn (string $filter): bool => $filter !== 'none'
            ));
        }
        $movementTypeFilter = $view === 'asignados'
            && in_array($movementTypeFilter, ['deposit', 'withdrawal'], true)
                ? $movementTypeFilter
                : '';
        if ($movementTypeFilter === 'withdrawal') {
            $documentFilters = array_values(array_filter(
                $documentFilters,
                static fn (string $filter): bool => !in_array($filter, ['document', 'none'], true)
            ));
        } elseif (array_intersect(['document', 'none'], $documentFilters) !== []) {
            $movementTypeFilter = 'deposit';
        }
        $excludedCompanyIds = $view === 'asignados'
            ? array_values(array_unique(array_filter(
                array_map('intval', $excludedCompanyIds),
                static fn (int $id): bool => $id > 0
            )))
            : [];
        $supportsDateRange = in_array($view, ['cartera', 'asignados'], true);
        $dateFrom = $supportsDateRange ? self::dateFilterValue($dateFrom) : '';
        $dateTo = $supportsDateRange ? self::dateFilterValue($dateTo) : '';
        $dateType = $supportsDateRange && in_array($dateType, ['bank', 'assigned'], true)
            ? $dateType
            : ($view === 'asignados' ? 'assigned' : 'bank');
        $dateColumn = $dateType === 'bank' ? 'fecha_banco' : 'fecha_asignacion';
        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }
        // Las vistas con paginación completa consultan el histórico necesario para
        // calcular un total exacto; las demás conservan su límite rápido sin filtros.
        $supportsFullPagination = in_array($view, ['cartera', 'asignados'], true);
        $hasAppliedFilter = $filterByClient || $search !== '' || $documentFilters !== []
            || $movementTypeFilter !== '' || $dateFrom !== '' || $dateTo !== ''
            || $excludedCompanyIds !== [];
        [$source, $sort] = $this->source(
            $view,
            $view === 'asignados' || $hasAppliedFilter,
            $documentFilters,
            $movementTypeFilter,
            $includeExportFields
        );
        $columns = array_keys($definition['columns']);
        $searchableColumns = $columns;
        foreach ($definition['columns'] as $column) {
            if (!is_array($column)) {
                continue;
            }
            foreach ((array) ($column['secondary'] ?? []) as $key => $value) {
                $searchableColumns[] = is_int($key) ? (string) $value : (string) $key;
            }
        }
        if (in_array($view, ['sin-asignar', 'asignados'], true)) {
            $searchableColumns = array_merge($searchableColumns, [
                '__descripcion', '__detalle', '__descripcion_detallada', 'detalles',
            ]);
        }
        $searchableColumns = array_values(array_unique($searchableColumns));
        $params = [];
        $conditions = [];
        $normalizedSearchAmount = null;
        if ($filterByClient) {
            $conditions[] = 'client_id = :client_id';
            $params['client_id'] = $clientId;
        }
        if ($view !== 'asignados') {
            $conditions[] = $this->portal->companyCondition('company_id');
        }
        if ($excludedCompanyIds !== []) {
            $companyPlaceholders = [];
            foreach ($excludedCompanyIds as $index => $companyId) {
                $placeholder = 'excluded_company_' . $index;
                $companyPlaceholders[] = ':' . $placeholder;
                $params[$placeholder] = $companyId;
            }
            $conditions[] = 'company_id NOT IN (' . implode(', ', $companyPlaceholders) . ')';
        }
        if ($dateFrom !== '') {
            $conditions[] = $dateColumn . ' >= :date_from';
            $params['date_from'] = $dateFrom;
        }
        if ($dateTo !== '') {
            $conditions[] = $dateColumn . ' < DATE_ADD(:date_to, INTERVAL 1 DAY)';
            $params['date_to'] = $dateTo;
        }
        $search = trim($search);
        if ($view === 'asignados' && preg_match('/^"([^"]*)"$/sD', $search, $quoted)) {
            $conditions[] = "LOCATE(CONVERT(:client_name USING utf8mb4) COLLATE utf8mb4_unicode_ci,
                CONVERT(COALESCE(cliente, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci) > 0";
            $params['client_name'] = $quoted[1];
        } elseif ($search !== '') {
            $searchColumns = implode(', ', array_map([$this, 'identifier'], $searchableColumns));
            $textSearch = "CONCAT_WS(' ', {$searchColumns}) LIKE :search";
            $amount = self::moneySearchValue($search);
            if ($amount !== null && in_array('monto', $searchableColumns, true)) {
                $conditions[] = "(`monto` = :search_amount OR {$textSearch})";
                $params['search_amount'] = $amount;
                $params['search_amount_sort'] = $amount;
                $normalizedSearchAmount = $amount;
            } else {
                $conditions[] = $textSearch;
            }
            $params['search'] = '%' . $search . '%';
        }
        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $order = $normalizedSearchAmount !== null
            ? "(`monto` = :search_amount_sort) DESC, {$sort}"
            : $sort;
        return [$source, $where, $params, $order, $supportsFullPagination, $hasAppliedFilter];
    }

    public function page(
        string $view,
        array $definition,
        string $search,
        int $page,
        int $perPage = 25,
        ?int $clientId = null,
        array|string $documentFilters = [],
        string $movementTypeFilter = '',
        string $dateFrom = '',
        string $dateTo = '',
        string $dateType = 'assigned',
        array $excludedCompanyIds = []
    ): array {
        [$source, $where, $params, $order, $supportsFullPagination, $hasAppliedFilter] = $this->listingQuery(
            $view, $definition, $search, $clientId, $documentFilters, $movementTypeFilter,
            $dateFrom, $dateTo, $dateType, $excludedCompanyIds
        );
        $queryText = "SELECT * FROM ({$source}) movement_data{$where}";
        $showAll = $view === 'sin-asignar'
            || ($supportsFullPagination && $perPage <= 0 && $hasAppliedFilter);
        if (!$showAll) {
            $perPage = $perPage > 0 ? $perPage : 25;
        }
        $page = $showAll ? 1 : max(1, $page);
        $totalExact = false;
        $total = null;
        $lastPage = $page;
        if ($supportsFullPagination && !$showAll) {
            $countQueryText = "SELECT COUNT(*) FROM ({$source}) movement_count{$where}";
            $countParams = $params;
            unset($countParams['search_amount_sort']);
            $countQuery = $this->pdo->prepare($countQueryText);
            $countQuery->execute($countParams);
            $total = (int) $countQuery->fetchColumn();
            $totalExact = true;
            $lastPage = max(1, (int) ceil($total / $perPage));
            $page = min($page, $lastPage);
        }
        $pageClause = '';
        if (!$showAll) {
            $offset = ($page - 1) * $perPage;
            $fetchLimit = $perPage + 1;
            $pageClause = " LIMIT {$fetchLimit} OFFSET {$offset}";
        }
        $query = $this->pdo->prepare($queryText . " ORDER BY {$order}" . $pageClause);
        $query->execute($params);
        $rows = $query->fetchAll();
        $hasNext = !$showAll && count($rows) > $perPage;
        if ($hasNext) {
            array_pop($rows);
        }
        foreach ($rows as &$row) {
            if (array_key_exists('__detalle', $row)) {
                $row['detalles'] = Movements::uniqueDetailText(
                    $row['__detalle'],
                    $row['__descripcion_detallada'],
                    $row['__descripcion'],
                );
                unset($row['__detalle'], $row['__descripcion'], $row['__descripcion_detallada']);
            }
        }
        unset($row);
        if ($view === 'asignados') {
            $rows = $this->attachPortfolioThirteenInvoices($rows);
        }
        if ($showAll) {
            $total = count($rows);
            $totalExact = true;
            $lastPage = 1;
        } elseif (!$totalExact) {
            $total = count($rows);
            $lastPage = $page + ($hasNext ? 1 : 0);
        }
        return [
            'rows' => $rows, 'total' => $total, 'page' => $page,
            'lastPage' => $lastPage, 'hasNext' => $hasNext, 'totalExact' => $totalExact,
        ];
    }

    public function assignedExportRows(
        string $search,
        array $documentFilters,
        string $movementTypeFilter,
        string $dateFrom,
        string $dateTo,
        string $dateType,
        array $excludedCompanyIds
    ): iterable {
        [$source, $where, $params, $order] = $this->listingQuery(
            'asignados', Movements::all()['asignados'], $search, $this->portal->walletId, $documentFilters,
            $movementTypeFilter, $dateFrom, $dateTo, $dateType, $excludedCompanyIds, includeExportFields: true
        );
        $query = $this->pdo->prepare("SELECT id, client_id, cliente, empresa, monto, tipo_movimiento, banco, cuenta,
            referencia, fecha_banco, fecha_asignacion, fecha_captura, asigno, __detalle, __descripcion, __descripcion_detallada
            FROM ({$source}) movement_data{$where} ORDER BY {$order}");
        $buffered = $this->pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        try {
            $query->execute($params);
            while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                $row['monto'] = (float) $row['monto'];
                yield $row;
            }
        } finally {
            $query->closeCursor();
            $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
        }
    }

    public function companiesForFilter(): array
    {
        $walletId = $this->portal->walletId;
        $this->portal->assertWallet($walletId);
        $query = $this->pdo->prepare("SELECT e.id, e.razon FROM empresas e
            WHERE EXISTS (
                SELECT 1 FROM pagos p LEFT JOIN captura c ON c.id = p.id_captura
                WHERE p.nombre = :wallet AND " . self::ASSIGNED_PAYMENT_CONDITION . "
                    AND CAST(COALESCE(c.razon, p.empresa) AS UNSIGNED) = e.id
            ) ORDER BY e.razon ASC, e.id ASC");
        $query->execute(['wallet' => $walletId]);
        return $query->fetchAll();
    }

    public function bankCaptureForMovement(int $paymentId): ?array
    {
        $scope = $this->portal->scope('p.nombre');
        $query = $this->pdo->prepare("SELECT c.id, c.fecha, c.hora, e.razon AS empresa,
                b.nombre_corto AS cuenta, p.id AS movement_id, p.monto, p.banco
            FROM pagos p
            INNER JOIN captura c ON c.id = p.id_captura
            LEFT JOIN empresas e ON e.id = COALESCE(c.razon, p.empresa)
            LEFT JOIN bancos b ON b.id = c.nombre_corto
            WHERE p.id = :id AND " . self::ASSIGNED_PAYMENT_CONDITION . $scope);
        $query->execute(['id' => $paymentId]);
        return $query->fetch() ?: null;
    }

    private function attachPortfolioThirteenInvoices(array $rows): array
    {
        $targetRows = [];
        foreach ($rows as &$row) {
            if ((int) ($row['client_id'] ?? 0) !== 13) {
                continue;
            }
            $linkedInvoiceId = (int) ($row['id_factura'] ?? 0);
            if ($linkedInvoiceId > 0) {
                $row['matched_invoice_id'] = $linkedInvoiceId;
                $row['matched_invoice_count'] = 1;
                continue;
            }
            if (abs((float) ($row['monto'] ?? 0)) > 0.005) {
                $targetRows[] = $row;
            }
        }
        unset($row);
        if ($targetRows === []) {
            return $rows;
        }

        $amounts = [];
        foreach ($targetRows as $row) {
            $key = number_format(round((float) $row['monto'], 2), 2, '.', '');
            $amounts[$key] = (float) $key;
        }
        $placeholders = implode(',', array_fill(0, count($amounts), '?'));
        $query = $this->pdo->prepare("SELECT f.id, f.id_pago, f.razon AS company_id,
                f.total_iva, f.serie, f.folio, f.uuid, f.metodo_pago, f.fecha
            FROM facturas f
            INNER JOIN (
                SELECT MAX(id) AS id
                FROM facturas
                WHERE nombre = 13 AND total_iva IN ({$placeholders})
                GROUP BY total_iva, razon
            ) latest ON latest.id = f.id
            ORDER BY f.id DESC");
        $query->execute(array_values($amounts));

        $byAmount = [];
        foreach ($query->fetchAll() as $invoice) {
            $key = number_format(round((float) $invoice['total_iva'], 2), 2, '.', '');
            $byAmount[$key][] = $invoice;
        }

        foreach ($rows as &$row) {
            if ((int) ($row['client_id'] ?? 0) !== 13) {
                continue;
            }
            $key = number_format(round((float) ($row['monto'] ?? 0), 2), 2, '.', '');
            $candidates = $byAmount[$key] ?? [];
            if ($candidates === []) {
                continue;
            }
            $linkedInvoiceId = (int) ($row['id_factura'] ?? 0);
            $paymentId = (int) ($row['id'] ?? 0);
            $companyId = (int) ($row['company_id'] ?? 0);
            $match = null;
            foreach ($candidates as $candidate) {
                if ($linkedInvoiceId > 0 && (int) $candidate['id'] === $linkedInvoiceId) {
                    $match = $candidate;
                    break;
                }
            }
            if ($match === null) {
                foreach ($candidates as $candidate) {
                    if ($paymentId > 0 && (int) ($candidate['id_pago'] ?? 0) === $paymentId) {
                        $match = $candidate;
                        break;
                    }
                }
            }
            if ($match === null && $companyId > 0) {
                foreach ($candidates as $candidate) {
                    if ((int) ($candidate['company_id'] ?? 0) === $companyId) {
                        $match = $candidate;
                        break;
                    }
                }
            }
            $match ??= $candidates[0];
            $row['matched_invoice_id'] = (int) $match['id'];
            $row['matched_invoice_folio'] = trim((string) ($match['serie'] ?? '') . (string) ($match['folio'] ?? ''));
            $row['matched_invoice_uuid'] = trim((string) ($match['uuid'] ?? ''));
            $row['matched_invoice_count'] = 1;
        }
        unset($row);

        return $rows;
    }

    public function client(int $id): ?array
    {
        $query = $this->pdo->prepare('SELECT id, nombre FROM clientes WHERE id = :id');
        $query->execute(['id' => $id]);
        $client = $query->fetch();
        return $client ?: null;
    }

    private function source(
        string $view,
        bool $filterByClient = false,
        array $documentFilters = [],
        string $movementTypeFilter = '',
        bool $includeExportFields = false
    ): array
    {
        $includeReference = $view === 'sin-asignar' || $includeExportFields;
        $accountStatementReference = $includeReference
            ? 'cec.referencia AS referencia,'
            : '';
        $accountStatementJoin = $includeReference
            ? ' LEFT JOIN captura_edo_cta cec ON cec.id = p.id_captura_edo_cta'
            : '';
        $documentConditions = [];
        foreach ($documentFilters as $documentFilter) {
            $documentConditions[] = match ($documentFilter) {
                'document' => "(COALESCE(p.id_factura, 0) > 0
                    OR (TRIM(COALESCE(p.id_factura_res, '')) REGEXP '^[0-9]+$'
                        AND CAST(TRIM(p.id_factura_res) AS UNSIGNED) > 0))",
                'none' => "COALESCE(p.nombre, '') <> '13'
                    AND COALESCE(p.id_factura, 0) <= 0
                    AND NOT (TRIM(COALESCE(p.id_factura_res, '')) REGEXP '^[0-9]+$'
                        AND CAST(TRIM(p.id_factura_res) AS UNSIGNED) > 0)",
            };
        }
        $assignedDocumentCondition = $documentConditions === []
            ? ''
            : ' AND ((' . implode(') OR (', $documentConditions) . '))';
        $assignedMovementTypeCondition = match ($movementTypeFilter) {
            'deposit' => " AND p.tipo_movimiento = 'Deposito'",
            'withdrawal' => " AND p.tipo_movimiento = 'Retiro'",
            default => '',
        };
        $base = "SELECT p.id, p.nombre AS client_id, p.status, p.id_factura, p.id_factura_res,
                        client_balance.facturas_vivas AS pending_invoice_count,
                        CAST(COALESCE(c.razon, p.empresa) AS UNSIGNED) AS company_id,
                        e.id AS registered_company_id,
                        EXISTS (
                            SELECT 1 FROM facturas linked
                            WHERE linked.id = p.id_factura AND linked.nombre = p.nombre AND linked.razon = e.id
                              AND TRIM(COALESCE(linked.uuid, '')) = ''
                        ) AS linked_invoice_pending,
                        COALESCE(e.razon, p.empresa) AS empresa, cl.nombre AS cliente,
                        COALESCE(b.nombre_corto, p.nombre_corto) AS cuenta, p.banco, p.monto,
                        COALESCE(p.saldo_acreditable, 0) AS saldo_acreditable, p.tipo_movimiento,
                        {$accountStatementReference}
                        " . ($includeExportFields ? 'p.fecha_captura,' : '') . "
                        p.detalle AS __detalle, p.descripcion AS __descripcion,
                        p.descripcion_detallada AS __descripcion_detallada,
                        CONCAT_WS(' ', p.detalle, p.descripcion, p.descripcion_detallada) AS detalles,
                        COALESCE(NULLIF(p.fecha_banco, ''), NULLIF(p.fecha_operacion, ''), p.fecha_captura) AS fecha_banco,
                        p.fecha_asignacion, u.nombre AS asigno
                 FROM pagos p
                 LEFT JOIN captura c ON c.id = p.id_captura
                 LEFT JOIN bancos b ON b.id = c.nombre_corto
                 LEFT JOIN empresas e ON e.id = COALESCE(c.razon, p.empresa)
                 LEFT JOIN clientes cl ON cl.id = p.nombre
                 LEFT JOIN (
                     SELECT id_cliente, SUM(COALESCE(documentos_vivos, 0)) AS facturas_vivas
                     FROM claves_cortas GROUP BY id_cliente
                 ) client_balance ON client_balance.id_cliente = CAST(p.nombre AS UNSIGNED)
                 LEFT JOIN usuarios u ON u.id = p.usuario_asigna_fac{$accountStatementJoin}";

        return match ($view) {
            'asignados' => [
                $base . ' WHERE ' . self::ASSIGNED_PAYMENT_CONDITION
                    . $assignedDocumentCondition . $assignedMovementTypeCondition
                    . ($filterByClient ? '' : ' ORDER BY p.id DESC LIMIT 500'),
                '`id` DESC',
            ],
            'cartera' => [
                "SELECT p.id, p.nombre AS client_id, p.status, p.id_factura, p.id_factura_res,
                         client_balance.facturas_vivas AS pending_invoice_count,
                        CAST(COALESCE(c.razon, p.empresa) AS UNSIGNED) AS company_id,
                        COALESCE(e.razon, p.empresa) AS empresa,
                        COALESCE(b.nombre_corto, p.nombre_corto) AS cuenta, p.monto,
                        COALESCE(p.saldo_acreditable, 0) AS saldo_acreditable, p.tipo_movimiento,
                        p.detalle AS __detalle, p.descripcion AS __descripcion,
                        p.descripcion_detallada AS __descripcion_detallada,
                        CONCAT_WS(' ', p.detalle, p.descripcion, p.descripcion_detallada) AS detalles,
                        COALESCE(NULLIF(p.fecha_banco, ''), p.fecha_operacion, p.fecha_captura) AS fecha_banco,
                        p.fecha_asignacion, origin.nombre AS origen_comision
                 FROM pagos p
                 LEFT JOIN captura c ON c.id = p.id_captura
                 LEFT JOIN bancos b ON b.id = c.nombre_corto
                 LEFT JOIN empresas e ON e.id = COALESCE(c.razon, p.empresa)
                 LEFT JOIN clientes origin ON origin.id = p.cliente_origen_comision
                  LEFT JOIN (
                       SELECT id_cliente, SUM(COALESCE(documentos_vivos, 0)) AS facturas_vivas
                       FROM claves_cortas GROUP BY id_cliente
                  ) client_balance ON client_balance.id_cliente = CAST(p.nombre AS UNSIGNED)
                 WHERE COALESCE(p.saldo_acreditable, 0) <> 0
                   AND p.fecha_asignacion >= DATE_SUB(CURDATE(), INTERVAL 32 MONTH)
                   AND p.fecha_asignacion <= CURDATE()" . ($filterByClient ? '' : ' ORDER BY p.id DESC LIMIT 500'),
                '`fecha_asignacion` DESC, `id` DESC',
            ],
            default => throw new RuntimeException('Consulta de movimientos no disponible.'),
        };
    }

    private function identifier(string $name): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            throw new RuntimeException('Columna de movimiento no permitida.');
        }
        return '`' . $name . '`';
    }

    private static function moneySearchValue(string $value): ?float
    {
        $normalized = preg_replace('/[\s$]/u', '', trim($value)) ?? '';
        if ($normalized === '') {
            return null;
        }

        if (preg_match('/^[+-]?\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', $normalized) === 1) {
            $normalized = str_replace(',', '', $normalized);
        } elseif (preg_match('/^[+-]?\d{1,3}(?:\.\d{3})+,\d+$/', $normalized) === 1) {
            $normalized = str_replace(['.', ','], ['', '.'], $normalized);
        } elseif (preg_match('/^[+-]?\d+,\d{1,2}$/', $normalized) === 1) {
            $normalized = str_replace(',', '.', $normalized);
        }

        return is_numeric($normalized) ? (float) $normalized : null;
    }

    private static function positiveIntegerReference(mixed $value): int
    {
        $normalized = trim((string) $value);
        return preg_match('/^[0-9]+$/D', $normalized) === 1 && (int) $normalized > 0
            ? (int) $normalized
            : 0;
    }

    private static function dateFilterValue(string $value): string
    {
        $value = trim($value);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date instanceof \DateTimeImmutable && $date->format('Y-m-d') === $value
            ? $value
            : '';
    }
}
