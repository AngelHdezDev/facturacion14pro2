<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;
use Throwable;

final class InvoiceRepository
{
    public const NOT_CANCELLED = "COALESCE(f.cancelado, 0) = 0
        AND LOWER(TRIM(COALESCE(f.status, ''))) NOT LIKE 'cancelad%'";
    public const PENDING_STAMP = "TRIM(COALESCE(f.sello_sat, '')) = ''
        AND TRIM(COALESCE(f.uuid, '')) = ''
        AND LOWER(TRIM(COALESCE(f.status, ''))) NOT IN ('timbrado', 'timbrada')";
    public const HISTORICAL_STATUS_CUTOFF = '2026-10-01';
    public const SETTLEMENT_TOLERANCE = 10;
    private const PUE_METHOD = "f.metodo_pago IN (SELECT id FROM metodos_pago WHERE UPPER(TRIM(clave)) = 'PUE')";
    private const AVAILABLE_PAYMENT_QUERY = "FROM pagos p
        LEFT JOIN captura ca ON ca.id = p.id_captura
        INNER JOIN empresas e ON e.id = CAST(COALESCE(ca.razon, p.empresa) AS UNSIGNED)
        WHERE p.nombre = :client AND p.status = 'asignado'
          AND TRIM(p.tipo_movimiento) NOT IN ('Abono por comisión', 'Retiro')
          AND p.banco NOT IN ('STP', '99') AND COALESCE(p.id_factura, 0) <= 0
          AND NOT (TRIM(COALESCE(p.id_factura_res, '')) REGEXP '^[0-9]+$'
              AND CAST(TRIM(p.id_factura_res) AS UNSIGNED) > 0)";

    public function __construct(private readonly PDO $pdo, private readonly ?ClientPortalAccess $portal = null)
    {
    }

    public static function catalogJoins(bool $includeWithoutReceiver = false): string
    {
        return 'INNER JOIN clientes c ON c.id = f.nombre
            INNER JOIN empresas e ON e.id = f.razon ' . ($includeWithoutReceiver
            ? 'LEFT JOIN claves_cortas cc ON cc.id = f.id_clave_corta AND cc.id_cliente = f.nombre'
            : 'INNER JOIN claves_cortas cc ON cc.id = f.id_clave_corta');
    }

    private function listConditions(
        string $search,
        string $dateFrom,
        string $dateTo,
        ?bool $pendingStampOnly,
        bool $automaticOnly,
        bool $includeCancelled = false,
        string $paymentMethod = '',
        string $paymentStatus = '',
    ): array {
        $where = 'WHERE COALESCE(f.desactivado, 0) = 0';
        if (!$includeCancelled) {
            $where .= ' AND ' . self::NOT_CANCELLED;
        }
        $where .= $this->portal?->scope('f.nombre', 'f.razon') ?? '';
        if ($pendingStampOnly !== null) {
            $pending = self::PENDING_STAMP;
            $where .= $pendingStampOnly ? " AND ({$pending})" : " AND NOT ({$pending})";
        }
        if ($automaticOnly) {
            $where .= ' AND f.usuario_crea IS NULL';
        }
        $params = [];
        if ($paymentMethod !== '') {
            $where .= ' AND f.metodo_pago IN (SELECT id FROM metodos_pago WHERE UPPER(TRIM(clave)) = :payment_method)';
            $params['payment_method'] = $paymentMethod;
        }
        if ($search !== '') {
            $searchable = "CONCAT_WS(' ', f.id, f.folio, f.serie, CONCAT(f.serie, f.folio),
                CONCAT_WS('-', NULLIF(f.serie, ''), f.folio),
                f.uuid, c.nombre, e.razon, cc.rfc, cc.razon_social, f.total_iva)";
            $matches = [];
            foreach (PortalText::searchVariants($search) as $index => $term) {
                $parameter = 'search_' . $index;
                $matches[] = "{$searchable} LIKE :{$parameter} ESCAPE '!'";
                $params[$parameter] = '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            }
            $amount = self::numericSearchValue($search);
            if ($amount !== null) {
                $matches[] = 'CAST(f.total_iva AS DECIMAL(20, 2)) = :search_amount';
                $params['search_amount'] = $amount;
            }
            $where .= ' AND (' . implode(' OR ', $matches) . ')';
        }
        if ($dateFrom !== '') {
            $where .= ' AND f.fecha >= :date_from';
            $params['date_from'] = $dateFrom . ' 00:00:00';
        }
        if ($dateTo !== '') {
            $where .= ' AND f.fecha < :date_to';
            $params['date_to'] = (new \DateTimeImmutable($dateTo))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        }
        $paymentSql = null;
        if ($paymentStatus !== '' && $pendingStampOnly !== true) {
            $paymentSql = $this->paymentBalanceSql();
            if ($paymentStatus === 'no_payments') {
                $where .= ' AND NOT (' . $paymentSql['settled'] . ')';
            } else {
                $where .= ' AND (' . $paymentSql['state'] . ') = :payment_status';
                $params['payment_status'] = $paymentStatus;
            }
        }
        return [$where, $params, $paymentSql];
    }

    public function invoiceForSatStatus(int $id): ?array
    {
        [$where] = $this->listConditions('', '', '', null, false, includeCancelled: true);
        $query = $this->pdo->prepare("SELECT f.uuid, f.cancelado, f.status,
            e.rfc AS issuer_rfc, COALESCE(NULLIF(TRIM(cc.rfc), ''), c.rfc) AS receiver_rfc,
            COALESCE(f.xml_total, f.total_factura, f.total_iva, 0) AS total, f.sello_cfd
            FROM facturas f " . self::catalogJoins() . ' ' . $where . "
            AND f.id = :id AND TRIM(COALESCE(f.uuid, '')) <> ''");
        $query->execute(['id' => $id]);
        $invoice = $query->fetch();
        return $invoice === false ? null : $invoice;
    }

    public function markSatCancellation(int $id, string $uuid): void
    {
        $query = $this->pdo->prepare('UPDATE facturas SET cancelado = 1
            WHERE id = :id AND uuid = :uuid AND COALESCE(desactivado, 0) = 0 AND COALESCE(cancelado, 0) = 0'
            . ($this->portal?->scope('nombre', 'razon') ?? ''));
        $query->execute(['id' => $id, 'uuid' => $uuid]);
    }

    public static function displayStatus(array $invoice): string
    {
        $status = mb_strtolower(trim((string) ($invoice['status'] ?? '')), 'UTF-8');
        return match (true) {
            (int) ($invoice['cancelado'] ?? 0) !== 0, str_starts_with($status, 'cancelad') => 'Cancelado',
            trim((string) ($invoice['uuid'] ?? '')) !== '' => 'Timbrado',
            $status === 'error', trim((string) ($invoice['status_error'] ?? '')) !== '' => 'Error',
            self::isPendingDocument($invoice) => 'Prefactura',
            default => 'Pendiente',
        };
    }

    public function countPendingStamp(
        string $search,
        string $dateFrom,
        string $dateTo,
        bool $automaticOnly = false,
        string $paymentMethod = '',
        string $paymentStatus = '',
    ): int {
        return $this->countForList($search, $dateFrom, $dateTo, true, $automaticOnly, $paymentMethod, $paymentStatus);
    }

    public function countForList(
        string $search,
        string $dateFrom,
        string $dateTo,
        bool $pendingStampOnly,
        bool $automaticOnly = false,
        string $paymentMethod = '',
        string $paymentStatus = '',
    ): int {
        [$where, $params, $paymentSql] = $this->listConditions($search, $dateFrom, $dateTo, $pendingStampOnly, $automaticOnly,
            paymentMethod: $paymentMethod, paymentStatus: $paymentStatus);
        $query = $this->pdo->prepare('SELECT COUNT(*) FROM facturas f ' . self::catalogJoins($pendingStampOnly) . ($paymentSql['join'] ?? '') . ' ' . $where);
        $query->execute($params);
        return (int) $query->fetchColumn();
    }

    public function page(
        string $search,
        int $page,
        int $perPage = 25,
        string $dateFrom = '',
        string $dateTo = '',
        bool $pendingStampOnly = false,
        bool $automaticOnly = false,
        string $paymentMethod = '',
        string $paymentStatus = '',
    ): array {
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;
        $rows = $this->listRows($search, $dateFrom, $dateTo, $pendingStampOnly, $automaticOnly, $paymentMethod, $paymentStatus, $perPage + 1, $offset);
        $hasNext = count($rows) > $perPage;
        if ($hasNext) {
            array_pop($rows);
        }
        return [
            'rows' => $rows, 'total' => count($rows), 'page' => $page,
            'lastPage' => $page + ($hasNext ? 1 : 0), 'hasNext' => $hasNext, 'totalExact' => false,
        ];
    }

    private function visiblePaymentIdSql(string $paymentScope): string
    {
        return $this->portal === null ? 'f.id_pago' : "(SELECT p.id FROM pagos p WHERE p.id = f.id_pago{$paymentScope})";
    }

    private function paymentBalanceSql(): array
    {
        $paymentScope = $this->portal?->scope('p.nombre') ?? '';
        $visibleComplementScope = $this->portal?->scope('fc.nombre', 'fc.razon') ?? '';
        $join = ' LEFT JOIN (
                SELECT rel.id_factura,
                    SUM(CASE WHEN COALESCE(fc.status, "") <> "Cancelado" THEN rel.monto ELSE 0 END) AS total_pagado,
                    COUNT(DISTINCT CASE WHEN COALESCE(fc.status, "") <> "Cancelado" THEN fc.id END) AS cantidad_pagos,
                    COUNT(CASE WHEN 1 = 1' . $visibleComplementScope . ' THEN fc.id END) > 0 AS has_visible_complements
                FROM facturar_rel_complementos rel
                INNER JOIN facturas_complementos fc ON fc.id = rel.id_complemento
                GROUP BY rel.id_factura
            ) pagos_factura ON pagos_factura.id_factura = f.id ';
        $paymentId = $this->visiblePaymentIdSql($paymentScope);
        $difference = 'ROUND(COALESCE(f.total_iva, 0) - COALESCE(pagos_factura.total_pagado, 0), 2)';
        $linkedPayment = "EXISTS (SELECT 1 FROM relacion_factura_pago rel_pago
            INNER JOIN pagos p ON p.id = rel_pago.id_pago
            WHERE rel_pago.id_factura = f.id{$paymentScope})";
        $markedPuePayment = "(COALESCE(f.pagada_marca, 0) = 1 AND " . self::PUE_METHOD
            . " AND TRIM(COALESCE(f.uuid, '')) <> '')";
        $paid = "CASE WHEN f.metodo_pago = 2 THEN ABS({$difference}) <= " . self::SETTLEMENT_TOLERANCE
            . " ELSE (COALESCE({$paymentId}, 0) > 0 OR {$linkedPayment} OR {$markedPuePayment}) END";
        $historical = "TRIM(COALESCE(f.uuid, '')) <> '' AND COALESCE(f.metodo_pago, 0) <> 23
            AND f.fecha_timbrado >= '1000-01-01' AND f.fecha_timbrado < '" . self::HISTORICAL_STATUS_CUTOFF . "'";
        $settled = "(CASE WHEN {$historical} THEN 1 ELSE ({$paid}) END)";
        $balance = "CASE WHEN ({$paid}) THEN 0 WHEN f.metodo_pago = 2 THEN {$difference}
            ELSE COALESCE(f.total_iva, 0) END";
        $state = "CASE WHEN ({$settled}) THEN 'settled'
            WHEN f.metodo_pago = 2 AND COALESCE(pagos_factura.total_pagado, 0) > 0 THEN 'pending'
            ELSE 'no_payments' END";
        return compact('join', 'paymentId', 'settled', 'balance', 'state');
    }

    public function markPueAsPaid(int $id): void
    {
        $this->portal?->assertDocument('factura', $id, true);
        $ownedCompany = $this->portal?->ownedCompanyCondition('f.razon') ?? '1 = 1';
        $where = " WHERE f.id = :id AND COALESCE(f.desactivado, 0) = 0
            AND TRIM(COALESCE(f.uuid, '')) <> '' AND " . self::NOT_CANCELLED . ' AND ' . self::PUE_METHOD
            . " AND {$ownedCompany}" . ($this->portal?->scope('f.nombre', 'f.razon') ?? '');
        $params = ['id' => $id];
        $update = $this->pdo->prepare('UPDATE facturas AS f SET pagada_marca = 1' . $where . ' AND COALESCE(f.pagada_marca, 0) <> 1');
        $update->execute($params);
        if ($update->rowCount() === 0) {
            $alreadyPaid = $this->pdo->prepare('SELECT 1 FROM facturas f' . $where . ' AND f.pagada_marca = 1');
            $alreadyPaid->execute($params);
            if ($alreadyPaid->fetchColumn() === false) {
                throw new RuntimeException('Solo puedes liquidar facturas PUE timbradas y vigentes de empresas propias.');
            }
        }
    }

    private function listRows(
        string $search,
        string $dateFrom,
        string $dateTo,
        bool $pendingStampOnly,
        bool $automaticOnly,
        string $paymentMethod,
        string $paymentStatus,
        ?int $limit = null,
        int $offset = 0,
    ): array {
        [$where, $params, $paymentSql] = $this->listConditions($search, $dateFrom, $dateTo, $pendingStampOnly, $automaticOnly,
            paymentMethod: $paymentMethod, paymentStatus: $paymentStatus);
        if (!$pendingStampOnly) {
            $paymentSql ??= $this->paymentBalanceSql();
        }
        $paymentId = $paymentSql['paymentId'] ?? $this->visiblePaymentIdSql($this->portal?->scope('p.nombre') ?? '');
        $ownedCompany = $pendingStampOnly ? '0' : ($this->portal?->ownedCompanyCondition('f.razon') ?? '1');
        $paymentColumns = $paymentSql === null
            ? 'NULL AS saldo_pendiente, 0 AS is_settled, 0 AS cantidad_pagos, 0 AS has_visible_complements'
            : $paymentSql['balance'] . ' AS saldo_pendiente, ' . $paymentSql['settled'] . ' AS is_settled,
                CASE WHEN f.metodo_pago = 2 THEN COALESCE(pagos_factura.cantidad_pagos, 0) ELSE 0 END AS cantidad_pagos,
                COALESCE(pagos_factura.has_visible_complements, 0) AS has_visible_complements';
        $joins = ' FROM facturas f ' . self::catalogJoins($pendingStampOnly) . '
            LEFT JOIN formas_pago fp ON fp.id = f.forma_pago
            LEFT JOIN metodos_pago mp ON mp.id = f.metodo_pago
            LEFT JOIN usuarios u ON u.id = f.usuario_crea ' . ($paymentSql['join'] ?? '');
        $pagination = $limit === null ? '' : " LIMIT {$limit} OFFSET {$offset}";
        $query = $this->pdo->prepare('SELECT f.id, f.fecha, f.fecha_timbrado, f.serie, f.folio, f.total_iva, f.uuid, f.token,
            f.sello_sat, f.cancelado, f.desactivado, f.retencion_isr_tasa, f.retencion_iva_tasa,
            CASE WHEN TRIM(COALESCE(f.xml_firmado, "")) <> "" THEN 1 ELSE 0 END AS has_signed_xml,
            f.status, f.status_error, f.status_pago, ' . $paymentId . ' AS id_pago, f.metodo_pago AS method_id,
            f.nombre AS client_id, f.razon AS company_id, cc.id AS receiver_id,
            ' . $ownedCompany . ' AS has_owned_issuer,
            ' . $paymentColumns . ',
            c.nombre AS cliente, c.correo AS cliente_correo,
            e.razon AS empresa, cc.razon_social AS receptor, cc.rfc,
            fp.forma_pago, mp.metodo_pago, mp.clave AS method_code, COALESCE(u.nombre, "AUTO") AS usuario' .
            $joins . $where . ' ORDER BY f.id DESC' . $pagination);
        $query->execute($params);
        return $query->fetchAll();
    }

    public function exportRows(
        string $search,
        string $dateFrom = '',
        string $dateTo = '',
        bool $pendingStampOnly = false,
        bool $automaticOnly = false,
        string $paymentMethod = '',
        string $paymentStatus = '',
    ): array
    {
        return $this->listRows($search, $dateFrom, $dateTo, $pendingStampOnly, $automaticOnly, $paymentMethod, $paymentStatus);
    }

    private static function numericSearchValue(string $value): ?float
    {
        $normalized = str_replace([',', '$', ' '], '', trim($value));
        return $normalized !== '' && is_numeric($normalized) ? (float) $normalized : null;
    }

    public function formData(bool $creating = false): array
    {
        return [
            'companies' => $creating ? $this->creationCompanies()
                : ($this->portal?->companiesInContext() ?? $this->pdo->query('SELECT id, razon, rfc FROM empresas ORDER BY razon')->fetchAll()),
            'clients' => $this->portal?->walletOptions() ?? $this->pdo->query('SELECT id, nombre FROM clientes WHERE COALESCE(activo, 1) = 1 ORDER BY nombre')->fetchAll(),
            'methods' => $this->pdo->query('SELECT id, clave, metodo_pago FROM metodos_pago ORDER BY id')->fetchAll(),
            'forms' => $this->pdo->query('SELECT id, clave, forma_pago FROM formas_pago ORDER BY clave')->fetchAll(),
            'uses' => $this->pdo->query('SELECT id, cod_sat, uso_cfdi FROM catalogo_usos_cfdi ORDER BY cod_sat')->fetchAll(),
            'currencies' => $this->pdo->query('SELECT id, clave_moneda, moneda FROM catalogo_monedas ORDER BY id')->fetchAll(),
        ];
    }

    private function creationCompanies(): array
    {
        if ($this->portal === null) {
            return $this->pdo->query('SELECT id, razon, rfc FROM empresas ORDER BY razon')->fetchAll();
        }
        $companies = $this->portal->companiesInContext();
        if ($companies === [] || $this->portal->walletId <= 0) {
            return [];
        }

        $query = $this->pdo->prepare('SELECT 1 ' . self::AVAILABLE_PAYMENT_QUERY . ' LIMIT 1');
        $query->execute(['client' => (string) $this->portal->walletId]);
        if ($query->fetchColumn() !== false) {
            return $companies;
        }

        $owned = $this->portal->ownedCompanyCondition('e.id');
        $inContext = $this->portal->companyCondition('e.id');
        return $this->pdo->query("SELECT e.id, e.razon, e.rfc FROM empresas e
            WHERE {$inContext} AND {$owned} ORDER BY e.razon, e.id")->fetchAll();
    }

    public function availablePaymentMovements(int $clientId, int $companyId): array
    {
        $this->portal?->assertWallet($clientId);
        $this->portal?->assertCompanyInContext($companyId);
        $query = $this->pdo->prepare("SELECT p.id, p.tipo_movimiento, ABS(p.monto) AS amount,
                DATE(" . Movements::BANK_DATE_SQL . ") AS bank_date "
            . self::AVAILABLE_PAYMENT_QUERY . "
              AND e.id = :company
            ORDER BY p.id DESC");
        $query->execute(['client' => (string) $clientId, 'company' => $companyId]);
        return $query->fetchAll();
    }

    public function paymentPrefill(int $paymentId): array
    {
        if ($paymentId <= 0) {
            throw new RuntimeException('El movimiento seleccionado no es válido.');
        }
        $scope = $this->portal?->scope('p.nombre', 'CAST(COALESCE(ca.razon, p.empresa) AS UNSIGNED)') ?? '';
        $query = $this->pdo->prepare("SELECT p.id, p.monto, p.tipo_movimiento, p.id_factura, p.id_factura_res,
                DATE(" . Movements::BANK_DATE_SQL . ") AS bank_date,
                CAST(p.nombre AS UNSIGNED) AS client_id,
                CAST(COALESCE(ca.razon, p.empresa) AS UNSIGNED) AS company_id,
                cl.nombre AS cliente, e.razon AS empresa
            FROM pagos p
            LEFT JOIN captura ca ON ca.id = p.id_captura
            LEFT JOIN clientes cl ON cl.id = CAST(p.nombre AS UNSIGNED)
            LEFT JOIN empresas e ON e.id = CAST(COALESCE(ca.razon, p.empresa) AS UNSIGNED)
            WHERE p.id = :id AND p.status = 'asignado'
              AND p.tipo_movimiento <> 'Abono por comisión'
              AND p.banco <> 'STP' AND p.banco <> '99'{$scope}
            LIMIT 1");
        $query->execute(['id' => $paymentId]);
        $payment = $query->fetch();
        if (!$payment) {
            throw new RuntimeException('El movimiento ya no está asignado o no está disponible para facturación.');
        }
        if (strcasecmp(trim((string) ($payment['tipo_movimiento'] ?? '')), 'Retiro') === 0) {
            throw new RuntimeException('Los retiros no se pueden relacionar con facturas.');
        }
        if ((int) ($payment['id_factura'] ?? 0) > 0) {
            throw new RuntimeException('El movimiento ya está relacionado con una factura.');
        }
        if (self::positiveIntegerReference($payment['id_factura_res'] ?? null) > 0) {
            throw new RuntimeException('El movimiento ya está relacionado con un complemento de pago.');
        }
        if ((int) $payment['client_id'] <= 0 || (int) $payment['company_id'] <= 0) {
            throw new RuntimeException('El movimiento no tiene empresa y cliente válidos para crear la factura.');
        }

        return [
            'id' => (int) $payment['id'],
            'tipo_movimiento' => (string) $payment['tipo_movimiento'],
            'amount' => round(abs((float) $payment['monto']), 2),
            'bank_date' => $payment['bank_date'],
            'client_id' => (int) $payment['client_id'],
            'company_id' => (int) $payment['company_id'],
            'cliente' => (string) ($payment['cliente'] ?? ''),
            'empresa' => (string) ($payment['empresa'] ?? ''),
        ];
    }

    public function receivers(int $clientId, int $issuerId): array
    {
        $this->portal?->assertWallet($clientId);
        $this->portal?->assertCompanyInContext($issuerId);
        $query = $this->pdo->prepare('SELECT id, clave_corta, razon_social, rfc, cp, regimen_fiscal
            FROM claves_cortas WHERE id_cliente = ? ORDER BY razon_social, id');
        $query->execute([$clientId]);
        return $query->fetchAll();
    }

    public function compatibleIssuerForReceiver(int $clientId, int $receiverId, ?array $companies = null): int
    {
        if ($this->portal === null || $receiverId <= 0) {
            return 0;
        }
        $this->portal->assertWallet($clientId);
        $query = $this->pdo->prepare('SELECT UPPER(TRIM(rfc)) FROM claves_cortas WHERE id = :id AND id_cliente = :client');
        $query->execute(['id' => $receiverId, 'client' => $clientId]);
        $rfc = $query->fetchColumn();
        if (!is_string($rfc) || $rfc === '') {
            return 0;
        }
        $companies ??= $this->creationCompanies();
        return (int) ($companies[0]['id'] ?? 0);
    }

    public function concepts(int $companyId): array
    {
        $this->portal?->assertCompanyInContext($companyId);
        $query = $this->pdo->prepare('SELECT id, concepto, clave_sat, clave_unidad_medida, aplica_iva, impuesto FROM conceptos WHERE razon = :company ORDER BY concepto');
        $query->execute(['company' => $companyId]);
        return $query->fetchAll();
    }

    public function associatedComplements(int $invoiceId): ?array
    {
        if ($invoiceId <= 0) {
            return null;
        }
        $invoiceQuery = $this->pdo->prepare('SELECT f.id, f.fecha, f.serie, f.folio, f.uuid,
            f.total_iva, f.metodo_pago, c.nombre AS cliente, e.razon AS empresa,
            (SELECT COALESCE(SUM(r.monto), 0) FROM facturar_rel_complementos r
                INNER JOIN facturas_complementos cmp ON cmp.id = r.id_complemento WHERE r.id_factura = f.id) AS total_paid,
            cc.clave_corta, cc.razon_social AS receptor, cc.rfc
            FROM facturas f
            INNER JOIN clientes c ON c.id = f.nombre
            INNER JOIN empresas e ON e.id = f.razon
            INNER JOIN claves_cortas cc ON cc.id = f.id_clave_corta
            WHERE f.id = :id AND COALESCE(f.desactivado, 0) = 0'
            . ($this->portal?->scope('f.nombre', 'f.razon') ?? '') . ' LIMIT 1');
        $invoiceQuery->execute(['id' => $invoiceId]);
        $invoice = $invoiceQuery->fetch();
        if (!$invoice) {
            return null;
        }

        $relationsQuery = $this->pdo->prepare('SELECT rel.id, rel.id_complemento, rel.monto,
            rel.num_pago, rel.saldo, rel.restante, rel.fecha_pago,
            fc.serie, fc.folio, fc.uuid
            FROM facturar_rel_complementos rel
            INNER JOIN facturas_complementos fc ON fc.id = rel.id_complemento
            WHERE rel.id_factura = :invoice AND TRIM(COALESCE(fc.uuid, \'\')) <> \'\''
            . ($this->portal?->scope('fc.nombre', 'fc.razon') ?? '') . '
            ORDER BY rel.num_pago ASC, rel.id ASC');
        $relationsQuery->execute(['invoice' => $invoiceId]);
        $relations = $relationsQuery->fetchAll();
        $paid = (float) $invoice['total_paid'];
        $invoice['paid'] = round($paid, 2);
        $invoice['balance'] = max(0, round((float) $invoice['total_iva'] - $paid, 2));
        $invoice['complements'] = $relations;
        return $invoice;
    }

    public function associatedComplementForSatStatus(int $invoiceId, int $complementId): ?array
    {
        $query = $this->pdo->prepare('SELECT fc.uuid, fc.sello_cfd, e.rfc AS issuer_rfc, cc.rfc AS receiver_rfc
            FROM facturar_rel_complementos rel
            INNER JOIN facturas f ON f.id = rel.id_factura
            INNER JOIN facturas_complementos fc ON fc.id = rel.id_complemento
            LEFT JOIN empresas e ON e.id = fc.razon
            LEFT JOIN claves_cortas cc ON cc.id = fc.id_clave_corta
            WHERE f.id = :invoice AND fc.id = :complement AND COALESCE(f.desactivado, 0) = 0
            AND TRIM(COALESCE(fc.uuid, \'\')) <> \'\''
            . ($this->portal?->scope('f.nombre', 'f.razon') ?? '')
            . ($this->portal?->scope('fc.nombre', 'fc.razon') ?? '') . ' LIMIT 1');
        $query->execute(['invoice' => $invoiceId, 'complement' => $complementId]);
        $complement = $query->fetch();
        return $complement === false ? null : $complement;
    }

    public function create(array $input, int $operatorId, ?int $movementCompanyId = null, ?int $movementPaymentId = null, bool $requireReceiver = false): int
    {
        if ($this->portal !== null) {
            $companyId = (int) ($input['company_id'] ?? 0);
            $this->portal->assertCompanyInContext($companyId);
            if (!in_array($companyId, array_map('intval', array_column($this->creationCompanies(), 'id')), true)) {
                throw new RuntimeException('Sin movimientos disponibles para facturar, solo puedes crear facturas con empresas propias.');
            }
        }
        return $this->save($input, $operatorId, $movementCompanyId, movementPaymentId: $movementPaymentId, requireReceiver: $requireReceiver);
    }

    public static function isPendingDocument(array $invoice): bool
    {
        return trim((string) ($invoice['uuid'] ?? '')) === ''
            && trim((string) ($invoice['sello_sat'] ?? '')) === ''
            && (int) ($invoice['cancelado'] ?? 0) === 0
            && (int) ($invoice['desactivado'] ?? 0) === 0
            && !in_array(strtolower(trim((string) ($invoice['status'] ?? ''))), ['timbrado', 'timbrada', 'cancelado', 'cancelada'], true);
    }

    public static function supportsPendingEdit(array $invoice): bool
    {
        return self::isPendingDocument($invoice)
            && empty($invoice['has_signed_xml'])
            && (float) ($invoice['retencion_isr_tasa'] ?? 0) === 0.0
            && in_array((float) ($invoice['retencion_iva_tasa'] ?? 0), [0.0, 4.0], true);
    }

    public function pendingDraft(int $id, bool $lock = false): array
    {
        $query = $this->pdo->prepare('SELECT id, razon AS company_id, nombre AS client_id, id_clave_corta AS receiver_id,
            metodo_pago AS method_id, forma_pago AS form_id, uso_cfdi AS use_id, moneda AS currency_id,
            tipo_comprobante AS voucher_type, status_pago AS status_payment, retencion_transporte AS retention,
            tipo_factura, serie, folio, uuid, sello_sat, cancelado, desactivado, status,
            retencion_isr_tasa, retencion_iva_tasa,
            CASE WHEN TRIM(COALESCE(xml_firmado, "")) <> "" THEN 1 ELSE 0 END AS has_signed_xml
            FROM facturas WHERE id = :id' . ($this->portal?->scope('nombre', 'razon') ?? '')
            . ($lock ? ' FOR UPDATE' : ''));
        $query->execute(['id' => $id]);
        $invoice = $query->fetch();
        if (!$invoice || !self::supportsPendingEdit($invoice)) {
            throw new RuntimeException('Esta factura no está disponible para edición como prefactura.');
        }

        $query = $this->pdo->prepare('SELECT id AS detail_id, id_producto AS concept_id, cantidad AS quantity,
            precio_con_iva AS price, concepto AS description, iva AS tax
            FROM detalle_factura WHERE id_factura = :id ORDER BY id');
        $query->execute(['id' => $id]);
        $invoice['details'] = $query->fetchAll();
        $invoice['revision'] = hash('sha256', serialize($invoice));
        // Las facturas anteriores al selector se abren en avanzada para conservar sus valores.
        $invoice['tipo_factura'] = ($invoice['tipo_factura'] === 'sencilla') ? 'sencilla' : 'completa';
        return $invoice;
    }

    public function withWriteLock(int $id, callable $operation): mixed
    {
        return $this->withWriteLocks([$id], $operation);
    }

    private function withWriteLocks(array $ids, callable $operation): mixed
    {
        $held = [];
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:name, 0)');
        $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
        try {
            foreach ($ids as $id) {
                $name = 's14:invoice:' . $id;
                $lock->execute(['name' => $name]);
                if ((int) $lock->fetchColumn() !== 1) {
                    throw new RuntimeException('La factura #' . $id . ' se está procesando. Revisa su estado antes de reintentar.');
                }
                $held[] = $name;
            }
            return $operation();
        } finally {
            foreach ($held as $name) {
                $release->execute(['name' => $name]);
            }
        }
    }

    public function updatePending(int $id, array $input, bool $requireReceiver = false): string
    {
        return $this->withWriteLock($id, function () use ($id, $input, $requireReceiver): string {
            $draft = $this->pendingDraft($id);
            $input['company_id'] = $draft['company_id'];
            $input['client_id'] = $draft['client_id'];
            unset($input['payment_id']);
            $this->save($input, 0, null, $id, requireReceiver: $requireReceiver);
            return $this->pendingDraft($id)['revision'];
        });
    }

    private function save(array $input, int $operatorId, ?int $movementCompanyId, ?int $draftId = null, ?int $movementPaymentId = null, bool $requireReceiver = false): int
    {
        $companyId = (int) ($input['company_id'] ?? 0);
        $clientId = (int) ($input['client_id'] ?? 0);
        $receiver = $input['receiver_id'] ?? '';
        $receiverId = $receiver === '' ? 0 : filter_var($receiver, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($receiverId === 0) {
            if ($requireReceiver) {
                throw new RuntimeException('Selecciona una razón social para timbrar la factura.');
            }
            $this->portal?->assertWallet($clientId);
            $this->portal?->assertCompanyInContext($companyId);
        } elseif ($receiverId === false || !in_array($receiverId, array_map('intval', array_column($this->receivers($clientId, $companyId), 'id')), true)) {
            throw new RuntimeException('La razón social no está disponible en tu cartera.');
        }
        $invoiceType = strtolower(trim((string) ($input['tipo_factura'] ?? $input['invoice_type'] ?? 'sencilla')));
        if (!in_array($invoiceType, ['sencilla', 'completa'], true)) {
            throw new RuntimeException('Selecciona un tipo de factura válido.');
        }
        $methodId = (int) ($input['method_id'] ?? 0);
        $formId = (int) ($input['form_id'] ?? 0);
        $useId = (int) ($input['use_id'] ?? 0);
        $currencyId = (int) ($input['currency_id'] ?? 0);
        $paymentId = (int) ($input['payment_id'] ?? 0);
        $statusPayment = 'Pagado';
        $voucherType = (string) ($input['voucher_type'] ?? 'I');
        $retention = (string) ($input['retention'] ?? 'No');
        if ($invoiceType === 'sencilla') {
            $methodId = $this->catalogIdByCode('metodos_pago', 'clave', 'PUE');
            $useId = $this->catalogIdByCode('catalogo_usos_cfdi', 'cod_sat', 'G03');
            $currencyId = $this->catalogIdByCode('catalogo_monedas', 'clave_moneda', 'MXN');
            $voucherType = 'I';
            $retention = 'No';
        } elseif ($this->catalogCodeById('metodos_pago', 'clave', $methodId) === 'PPD') {
            $formId = $this->catalogIdByCode('formas_pago', 'clave', '99');
            $paymentId = 0;
            $movementPaymentId = null;
        }
        if ($movementPaymentId !== null && $paymentId !== $movementPaymentId) {
            throw new RuntimeException('La acción debe corresponder al depósito seleccionado.');
        }
        if (!in_array($voucherType, ['I', 'E', 'T', 'N', 'P'], true) || !in_array($retention, ['No', 'Si'], true)) {
            throw new RuntimeException('La configuración fiscal contiene valores no permitidos.');
        }
        foreach (['empresa' => [$companyId, 'empresas'], 'cliente' => [$clientId, 'clientes'], 'método' => [$methodId, 'metodos_pago'], 'forma' => [$formId, 'formas_pago'], 'uso CFDI' => [$useId, 'catalogo_usos_cfdi'], 'moneda' => [$currencyId, 'catalogo_monedas']] as $label => [$id, $table]) {
            if ($id <= 0 || !$this->exists($table, $id)) {
                throw new RuntimeException('Selecciona un valor válido para ' . $label . '.');
            }
        }
        if ($invoiceType === 'sencilla' && in_array($this->catalogCodeById('formas_pago', 'clave', $formId), ['30', '99'], true)) {
            throw new RuntimeException('La factura sencilla PUE no permite las formas de pago 30 ni 99.');
        }
        $conceptIds = (array) ($input['concept_id'] ?? []);
        $quantities = (array) ($input['quantity'] ?? []);
        $descriptions = (array) ($input['description'] ?? []);
        $prices = (array) ($input['unit_price'] ?? []);
        $taxRates = (array) ($input['tax_rate'] ?? []);
        $detailIds = (array) ($input['detail_id'] ?? []);
        if ($conceptIds === []) {
            throw new RuntimeException('Agrega al menos un concepto a la factura.');
        }
        $conceptQuery = $this->pdo->prepare('SELECT * FROM conceptos WHERE id = :id AND razon = :company');
        $details = [];
        $total = 0.0;
        $subtotal = 0.0;
        $retainedTax = 0.0;
        foreach ($conceptIds as $index => $rawId) {
            $conceptQuery->execute(['id' => (int) $rawId, 'company' => $companyId]);
            $concept = $conceptQuery->fetch();
            if (!$concept) {
                throw new RuntimeException('Uno de los conceptos no pertenece a la empresa emisora.');
            }
            $quantity = (float) ($quantities[$index] ?? 0);
            $grossUnit = (float) ($prices[$index] ?? 0);
            $tax = (int) ($taxRates[$index] ?? $concept['impuesto'] ?? 16);
            if ($quantity <= 0 || $grossUnit < 0 || !in_array($tax, [0, 16], true)) {
                throw new RuntimeException('Revisa cantidad, precio e IVA de los conceptos.');
            }
            $description = trim((string) ($descriptions[$index] ?? $concept['concepto']));
            if ($description === '') {
                throw new RuntimeException('La descripción del concepto es obligatoria.');
            }
            $appliesTax = $tax > 0 && strtolower((string) $concept['aplica_iva']) !== 'no';
            $netUnit = $appliesTax ? $grossUnit / (1 + ($tax / 100)) : $grossUnit;
            $net = round($netUnit * $quantity, 2);
            $gross = round($grossUnit * $quantity, 2);
            $subtotal += $net;
            $total += $gross;
            if ($retention === 'Si' && $appliesTax) {
                $retainedTax += round($net * 0.04, 6);
            }
            $detailId = (int) ($detailIds[$index] ?? 0);
            $details[] = compact('concept', 'quantity', 'grossUnit', 'tax', 'netUnit', 'net', 'gross', 'description', 'detailId');
        }
        $retainedTax = round($retainedTax, 2);
        $payableTotal = round($total - $retainedTax, 2);

        $this->pdo->beginTransaction();
        try {
            $draft = $draftId !== null ? $this->pendingDraft($draftId, true) : null;
            if ($draft !== null) {
                $revision = $input['revision'] ?? '';
                if (!is_string($revision) || !hash_equals($draft['revision'], $revision)
                    || (int) $draft['company_id'] !== $companyId || (int) $draft['client_id'] !== $clientId) {
                    throw new RuntimeException('La prefactura cambió. Revisa sus datos antes de guardar otra vez.');
                }
                $update = $this->pdo->prepare('UPDATE facturas SET metodo_pago = :method, moneda = :currency,
                    forma_pago = :form, status_pago = :payment_status, total_iva = :total, total_factura = :invoice_total,
                    total_sin_iva = :subtotal, tipo_comprobante = :voucher, uso_cfdi = :use_cfdi,
                    id_clave_corta = :receiver, retencion_transporte = :retention, retencion_iva_tasa = :retention_rate,
                    xml_total = :xml_total, xml_subtotal = :xml_subtotal, tipo_factura = :invoice_type,
                    status = "Pendiente", status_error = NULL WHERE id = :id');
                $update->execute(['method' => $methodId, 'currency' => $currencyId, 'form' => $formId,
                    'payment_status' => $statusPayment, 'total' => $payableTotal, 'invoice_total' => $payableTotal,
                    'subtotal' => round($subtotal, 2), 'voucher' => $voucherType, 'use_cfdi' => $useId,
                    'receiver' => $receiverId, 'retention' => $retention, 'retention_rate' => $retention === 'Si' ? 4 : 0,
                    'xml_total' => $payableTotal, 'xml_subtotal' => round($subtotal, 2), 'invoice_type' => $invoiceType,
                    'id' => $draftId]);
                $this->updateDraftDetails($draftId, $draft['details'], $details);
                $this->pdo->commit();
                return $draftId;
            }
            $token = bin2hex(random_bytes(20));
            $series = chr(random_int(65, 90)) . chr(random_int(65, 90));
            $folio = random_int(100000, 900000);
            $insert = $this->pdo->prepare('INSERT INTO facturas
                (nombre, metodo_pago, moneda, forma_pago, status_pago, razon, total_iva, token,
                 tipo_comprobante, uso_cfdi, id_clave_corta, id_captura, folio, usuario_crea,
                 serie, retencion_transporte, xml_total, xml_subtotal, factura_manual, status, tipo_factura)
                VALUES (:client, :method, :currency, :form, :payment_status, :company, :total, :token,
                 :voucher, :use_cfdi, :receiver, 0, :folio, :operator, :series, :retention,
                 :xml_total, :xml_subtotal, 1, "Pendiente", :invoice_type)');
            $insert->execute(['client' => $clientId, 'method' => $methodId, 'currency' => $currencyId,
                'form' => $formId, 'payment_status' => $statusPayment, 'company' => $companyId,
                'total' => $payableTotal, 'token' => $token, 'voucher' => $voucherType,
                'use_cfdi' => $useId, 'receiver' => $receiverId, 'folio' => $folio,
                'operator' => $operatorId, 'series' => $series, 'retention' => $retention,
                'xml_total' => $payableTotal, 'xml_subtotal' => round($subtotal, 2),
                'invoice_type' => $invoiceType]);
            $invoiceId = (int) $this->pdo->lastInsertId();
            $this->updateDraftDetails($invoiceId, [], $details);
            if ($paymentId > 0) {
                $scope = $this->portal === null ? '' : " AND status = 'asignado'
                    AND tipo_movimiento <> 'Abono por comisión' AND banco NOT IN ('STP', '99')"
                    . $this->portal->scope('nombre');
                $payment = $this->pdo->prepare('SELECT id, tipo_movimiento, id_factura, id_factura_res,
                    CAST(COALESCE((SELECT ca.razon FROM captura ca WHERE ca.id = pagos.id_captura), pagos.empresa) AS UNSIGNED) AS company_id
                    FROM pagos WHERE id = :id' . $scope . ' FOR UPDATE');
                $payment->execute(['id' => $paymentId]);
                $row = $payment->fetch();
                if (!$row) {
                    throw new RuntimeException('El pago asociado no existe.');
                }
                $paymentCompanyId = (int) $row['company_id'];
                if ($paymentCompanyId !== $companyId || ($movementCompanyId !== null && $paymentCompanyId !== $movementCompanyId)) {
                    throw new RuntimeException('El pago asociado no pertenece a la empresa emisora seleccionada.');
                }
                if (strcasecmp(trim((string) ($row['tipo_movimiento'] ?? '')), 'Retiro') === 0) {
                    throw new RuntimeException('Los retiros no se pueden relacionar con facturas.');
                }
                if ((int) ($row['id_factura'] ?? 0) > 0) {
                    throw new RuntimeException('El pago seleccionado ya está relacionado con otra factura.');
                }
                if (self::positiveIntegerReference($row['id_factura_res'] ?? null) > 0) {
                    throw new RuntimeException('El pago seleccionado ya está relacionado con un complemento de pago.');
                }
                $this->pdo->prepare('UPDATE pagos SET id_factura = :invoice WHERE id = :payment')->execute(['invoice' => $invoiceId, 'payment' => $paymentId]);
                $this->pdo->prepare('UPDATE facturas SET id_pago = :payment WHERE id = :invoice')->execute(['payment' => $paymentId, 'invoice' => $invoiceId]);
            }
            $this->pdo->commit();
            return $invoiceId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function updateDraftDetails(int $invoiceId, array $original, array $details): void
    {
        $remaining = array_fill_keys(array_column($original, 'detail_id'), true);
        $insert = $this->pdo->prepare('INSERT INTO detalle_factura
            (id_factura, id_producto, cantidad, precio_unitario, precio_con_iva, precio_neto, precio_neto_iva, concepto, iva)
            VALUES (:invoice, :product, :quantity, :unit_net, :unit_gross, :net, :gross, :description, :tax)');
        $update = $original === [] ? null : $this->pdo->prepare('UPDATE detalle_factura SET
            id_producto = :product, cantidad = :quantity, precio_unitario = :unit_net, precio_con_iva = :unit_gross,
            precio_neto = :net, precio_neto_iva = :gross, concepto = :description, iva = :tax
            WHERE id_factura = :invoice AND id = :detail_id');
        foreach ($details as $detail) {
            $params = ['invoice' => $invoiceId, 'product' => $detail['concept']['id'],
                'quantity' => $detail['quantity'], 'unit_net' => round($detail['netUnit'], 6),
                'unit_gross' => $detail['grossUnit'], 'net' => $detail['net'], 'gross' => $detail['gross'],
                'description' => $detail['description'], 'tax' => $detail['tax']];
            $id = $detail['detailId'];
            if ($id === 0) {
                $insert->execute($params);
                continue;
            }
            if ($update === null || !isset($remaining[$id])) {
                throw new RuntimeException('Una partida no pertenece a la prefactura.');
            }
            $update->execute($params + ['detail_id' => $id]);
            unset($remaining[$id]);
        }
        if ($remaining !== []) {
            $ids = array_keys($remaining);
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $delete = $this->pdo->prepare("DELETE FROM detalle_factura WHERE id_factura = ? AND id IN ({$placeholders})");
            $delete->execute([$invoiceId, ...$ids]);
        }
    }

    public function deactivatePending(array $selection): int
    {
        if ($selection === [] || count($selection) > 50) {
            throw new RuntimeException('Selecciona entre 1 y 50 prefacturas para eliminar.');
        }
        $ids = [];
        foreach ($selection as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new RuntimeException('La selección contiene una prefactura no válida.');
            }
            $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);

        return $this->withWriteLocks($ids, function () use ($ids): int {
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $this->pdo->beginTransaction();
            try {
                $query = $this->pdo->prepare("SELECT id, uuid, sello_sat, status, cancelado, desactivado,
                    CASE WHEN TRIM(COALESCE(xml_firmado, '')) <> '' THEN 1 ELSE 0 END AS has_signed_xml
                    FROM facturas WHERE id IN ({$placeholders})"
                    . ($this->portal?->scope('nombre', 'razon') ?? '') . ' FOR UPDATE');
                $query->execute($ids);
                $invoices = $query->fetchAll();
                if (count($invoices) !== count($ids)) {
                    throw new RuntimeException('Alguna prefactura no está disponible para tu cartera y empresa seleccionada.');
                }
                foreach ($invoices as $invoice) {
                    if (!self::isPendingDocument($invoice) || !empty($invoice['has_signed_xml'])) {
                        throw new RuntimeException('La factura #' . $invoice['id'] . ' ya no se puede eliminar como prefactura.');
                    }
                }
                $relations = $this->pdo->prepare("SELECT 1 FROM facturar_rel_complementos
                    WHERE id_factura IN ({$placeholders}) LIMIT 1");
                $relations->execute($ids);
                if ($relations->fetchColumn() !== false) {
                    throw new RuntimeException('Alguna prefactura está relacionada con un complemento de pago.');
                }
                $this->pdo->prepare("UPDATE facturas SET desactivado = 1 WHERE id IN ({$placeholders})")->execute($ids);
                $this->pdo->prepare("UPDATE pagos p INNER JOIN facturas f
                    ON f.id = p.id_factura AND f.id_pago = p.id AND f.nombre = p.nombre
                    SET p.id_factura = NULL WHERE f.id IN ({$placeholders})")->execute($ids);
                $this->pdo->commit();
                return count($ids);
            } catch (Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $exception;
            }
        });
    }

    private function exists(string $table, int $id): bool
    {
        $allowed = ['empresas', 'clientes', 'claves_cortas', 'metodos_pago', 'formas_pago', 'catalogo_usos_cfdi', 'catalogo_monedas'];
        if (!in_array($table, $allowed, true)) {
            return false;
        }
        $query = $this->pdo->prepare("SELECT id FROM {$table} WHERE id = :id");
        $query->execute(['id' => $id]);
        return (bool) $query->fetchColumn();
    }

    private function catalogIdByCode(string $table, string $column, string $code): int
    {
        $allowed = [
            'metodos_pago' => ['clave'],
            'formas_pago' => ['clave'],
            'catalogo_usos_cfdi' => ['cod_sat'],
            'catalogo_monedas' => ['clave_moneda'],
        ];
        if (!in_array($column, $allowed[$table] ?? [], true)) {
            throw new RuntimeException('El catálogo fiscal solicitado no está permitido.');
        }
        $query = $this->pdo->prepare("SELECT id FROM {$table} WHERE UPPER(TRIM({$column})) = :code ORDER BY id LIMIT 1");
        $query->execute(['code' => strtoupper(trim($code))]);
        $id = (int) $query->fetchColumn();
        if ($id <= 0) {
            throw new RuntimeException("No está configurada la clave fiscal {$code} requerida para la factura.");
        }
        return $id;
    }

    private function catalogCodeById(string $table, string $column, int $id): string
    {
        $allowed = ['formas_pago' => ['clave'], 'metodos_pago' => ['clave']];
        if (!in_array($column, $allowed[$table] ?? [], true)) {
            throw new RuntimeException('El catálogo fiscal solicitado no está permitido.');
        }
        $query = $this->pdo->prepare("SELECT {$column} FROM {$table} WHERE id = :id LIMIT 1");
        $query->execute(['id' => $id]);
        return str_pad(strtoupper(trim((string) $query->fetchColumn())), 2, '0', STR_PAD_LEFT);
    }

    private static function positiveIntegerReference(mixed $value): int
    {
        $value = trim((string) $value);
        return preg_match('/^[0-9]+$/D', $value) && (int) $value > 0 ? (int) $value : 0;
    }
}
