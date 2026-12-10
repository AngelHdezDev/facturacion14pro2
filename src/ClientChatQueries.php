<?php

declare(strict_types=1);

namespace App;

use DOMDocument;
use DOMXPath;
use PDO;

final class ClientChatQueries
{
    public const NOT_FOUND = 'No encontré un registro disponible para tu cartera.';
    public const TOOLS = [
        'facturas' => 'Facturas por ID, folio, UUID, emisor, fecha o importe',
        'factura' => 'Detalle, conceptos y retenciones de una factura',
        'pago_factura' => 'Estado de pago, saldo y número de pagos de facturas PUE o PPD por ID, folio, UUID o periodo',
        'facturacion_mensual' => 'Facturación timbrada por mes y moneda',
        'ppd' => 'Facturas PPD con saldo pendiente o sin saldo verificable',
        'complementos' => 'Complementos de pago y aplicaciones por referencia',
        'movimientos' => 'Depósitos asignados, retiros, traspasos y conciliación documental',
        'cartera' => 'Saldo acreditable y cambios por fecha de asignación',
        'mi_cuenta' => 'Nombre e ID de la cartera de mi sesión y empresa seleccionada en el portal',
        'estado_cartera' => 'Consultar si mi cartera está activa',
        'stp' => 'Órdenes STP por folio, ID, fecha e incidencias',
        'sat' => 'Verificar en el SAT facturas por folio, UUID, ID o lote de referencias',
        'referencia' => 'Distinguir una referencia sin tipo entre documentos, movimientos y STP',
    ];
    public const FILTERS = [
        'id' => 'integer', 'empresa_id' => 'integer', 'referencia' => 'string', 'folio' => 'string', 'empresa' => 'string',
        'rfc' => 'string', 'clave_corta' => 'string', 'desde' => 'string', 'hasta' => 'string',
        'importe' => 'number', 'limite' => 'integer', 'pagina' => 'integer', 'modo' => 'string', 'tipo' => 'string',
        'estado_pago' => 'string',
    ];
    public const FILTER_ENUMS = [
        'modo' => ['lista', 'conteo', 'total', 'estados'],
        'estado_pago' => ['liquidada', 'no_liquidada', 'sin_pagos'],
        'tipo' => ['deposito', 'retiro', 'salida_cartera', 'traspaso', 'sin_documento', 'incidencias', 'pue', 'ppd'],
    ];

    public function __construct(private readonly PDO $pdo, private readonly ?SatCfdiStatus $sat = null) {}

    public static function filterKeys(string $tool): array
    {
        return match ($tool) {
            'pago_factura' => array_keys(self::FILTERS),
            'facturas', 'factura', 'ppd' => array_diff(array_keys(self::FILTERS), ['estado_pago']),
            'complementos' => array_diff(array_keys(self::FILTERS), ['tipo', 'estado_pago']),
            'sat' => ['id', 'referencia', 'folio'],
            'movimientos' => ['id', 'referencia', 'empresa_id', 'empresa', 'desde', 'hasta', 'importe', 'limite', 'pagina', 'modo', 'tipo'],
            'stp' => ['id', 'referencia', 'folio', 'desde', 'hasta', 'importe', 'limite', 'pagina', 'modo', 'tipo'],
            'cartera' => ['desde', 'hasta', 'empresa_id'],
            'facturacion_mensual' => ['desde', 'hasta', 'empresa_id', 'empresa', 'rfc', 'tipo'],
            'referencia' => ['referencia'],
            'mi_cuenta', 'estado_cartera' => [],
            default => throw new ChatException('Esa consulta no está disponible en el portal.'),
        };
    }

    public static function filters(string $tool, array $input): array
    {
        $allowed = self::filterKeys($tool);
        $filters = [];
        foreach ($input as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                throw new ChatException('El filtro no está disponible en el portal.');
            }
            if (isset(self::FILTER_ENUMS[$key]) && is_string($value)) {
                $value = strtolower(trim($value));
            }
            $valid = match ($key) {
                'id', 'empresa_id' => is_int($value) && $value > 0 && $value <= 2147483647,
                'limite' => is_int($value) && $value >= 1 && $value <= 25,
                'pagina' => is_int($value) && $value >= 1 && $value <= 500,
                'importe' => (is_int($value) || is_float($value)) && is_finite((float) $value) && abs($value) <= 999999999999,
                'desde', 'hasta' => is_string($value) && self::validDate($value),
                'modo', 'estado_pago', 'tipo' => in_array($value, self::FILTER_ENUMS[$key], true),
                default => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 400,
            };
            if (!$valid) {
                throw new ChatException('Un filtro de la consulta tiene un valor inválido.');
            }
            $filters[$key] = is_string($value) ? trim($value) : $value;
        }
        if (isset($filters['desde'], $filters['hasta']) && $filters['desde'] > $filters['hasta']) {
            throw new ChatException('La fecha inicial debe ser anterior o igual a la fecha final.');
        }
        return $filters;
    }

    public function run(string $tool, array $filters, ClientChatAccess $access): array
    {
        $filters = self::filters($tool, $filters);
        return match ($tool) {
            'facturas', 'factura', 'pago_factura', 'ppd', 'facturacion_mensual', 'sat' => $this->invoices($tool, $filters, $access->portal),
            'complementos' => $this->complements($filters, $access->portal),
            'movimientos', 'cartera' => $this->movements($tool, $filters, $access->portal),
            'stp' => $this->stp($filters, $access->portal),
            'referencia' => $this->reference($filters, $access),
            'mi_cuenta' => $this->fetch('SELECT id AS cartera_id, nombre AS cartera FROM clientes WHERE id = ?', [$access->portal->walletId]),
            'estado_cartera' => $this->fetch('SELECT id AS cartera_id, activo FROM clientes WHERE id = ?', [$access->portal->walletId]),
        };
    }

    public function document(string $kind, int $id, ClientPortalAccess $portal): array
    {
        try {
            $portal->assertDocument($kind, $id);
        } catch (\RuntimeException) {
            throw new ChatException(self::NOT_FOUND, 404);
        }
        if ($kind === 'complemento' && !$this->complementSafe($id, $portal)) {
            throw new ChatException(self::NOT_FOUND, 404);
        }
        $table = $kind === 'factura' ? 'facturas' : 'facturas_complementos';
        return $this->fetch("SELECT id, uuid, xml_firmado FROM {$table} WHERE id = ?
            AND TRIM(COALESCE(uuid, '')) <> ''" . $portal->scope('nombre', 'razon'), [$id])[0]
            ?? throw new ChatException(self::NOT_FOUND, 404);
    }

    public function assertComplementXml(string $xml, int $id, ClientPortalAccess $portal): void
    {
        $dom = new DOMDocument();
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false || !@$dom->loadXML($xml, LIBXML_NONET) || $dom->doctype !== null) {
            throw new ChatException(self::NOT_FOUND, 404);
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('pagos10', 'http://www.sat.gob.mx/Pagos');
        $xpath->registerNamespace('pagos20', 'http://www.sat.gob.mx/Pagos20');
        $ids = [];
        foreach ($xpath->query('//pagos10:DoctoRelacionado/@IdDocumento | //pagos20:DoctoRelacionado/@IdDocumento') as $node) {
            $ids[] = strtoupper(trim($node->nodeValue));
        }
        $rows = $this->fetch("SELECT DISTINCT UPPER(TRIM(f.uuid)) AS uuid
            FROM facturar_rel_complementos rel JOIN facturas f ON f.id = rel.id_factura
            JOIN facturas_complementos cmp ON cmp.id = rel.id_complemento
            WHERE cmp.id = ? AND COALESCE(f.desactivado, 0) = 0"
            . $portal->scope('cmp.nombre', 'cmp.razon') . $portal->scope('f.nombre', 'f.razon'), [$id]);
        if ($ids === [] || array_diff($ids, array_column($rows, 'uuid')) !== []) {
            throw new ChatException(self::NOT_FOUND, 404);
        }
    }

    private function invoices(string $tool, array $filters, ClientPortalAccess $portal): array
    {
        $params = [];
        $where = $portal->scope('f.nombre', 'f.razon');
        $where .= $this->conditions($filters, $params, 'f.fecha', 'f.id', 'f.razon', 'e.razon', 'f.total_iva');
        $where .= $this->invoiceReferences($filters, $params, 'f', $tool === 'sat');
        $source = "FROM facturas f LEFT JOIN empresas e ON e.id = f.razon
            LEFT JOIN claves_cortas cc ON cc.id = f.id_clave_corta AND cc.id_cliente = f.nombre
            LEFT JOIN catalogo_monedas m ON m.id = f.moneda LEFT JOIN metodos_pago mp ON mp.id = f.metodo_pago
            WHERE COALESCE(f.desactivado, 0) = 0{$where}";
        if (isset($filters['clave_corta'])) {
            $keys = $this->fetch("SELECT DISTINCT UPPER(TRIM(rfc)) AS rfc FROM claves_cortas
                WHERE id_cliente = ? AND UPPER(TRIM(clave_corta)) = ? AND TRIM(COALESCE(rfc,'')) <> '' LIMIT 2",
                [$portal->walletId, mb_strtoupper($filters['clave_corta'])]);
            if (count($keys) > 1) {
                throw new ChatException('La clave corta corresponde a más de un RFC. Indica el RFC del receptor.');
            }
            if ($keys === [] || (isset($filters['rfc']) && mb_strtoupper($filters['rfc']) !== $keys[0]['rfc'])) {
                return [];
            }
            $filters['rfc'] = $keys[0]['rfc'];
        }
        if (isset($filters['rfc'])) {
            $source .= ' AND UPPER(TRIM(cc.rfc)) = ?';
            $params[] = mb_strtoupper($filters['rfc']);
        }
        $stamped = " AND TRIM(COALESCE(f.uuid, '')) <> '' AND COALESCE(f.cancelado, 0) = 0
            AND UPPER(TRIM(COALESCE(f.status, ''))) NOT IN ('CANCELADO','CAPDEL')";
        if (in_array($filters['tipo'] ?? '', ['pue', 'ppd'], true)) {
            $source .= ($filters['tipo'] === 'ppd' ? ' AND f.metodo_pago = 2' : " AND UPPER(TRIM(mp.clave)) = 'PUE'");
            if ($tool === 'facturas') {
                $source .= ' AND ' . InvoiceRepository::NOT_CANCELLED . ' AND NOT (' . InvoiceRepository::PENDING_STAMP . ')';
            }
        }
        if ($tool === 'facturacion_mensual') {
            return $this->fetch("SELECT DATE_FORMAT(f.fecha,'%Y-%m') AS mes, m.clave_moneda AS moneda,
                COUNT(*) AS facturas, ROUND(SUM(COALESCE(f.total_iva, 0)), 2) AS total
                {$source}{$stamped} AND f.fecha >= '1000-01-01' GROUP BY mes, moneda ORDER BY mes, moneda", $params);
        }
        if ($tool === 'sat') {
            if (!isset($filters['id']) && !isset($filters['referencia']) && !isset($filters['folio'])) {
                throw new ChatException('Indica el ID, folio o UUID de la factura que quieres verificar.');
            }
            $rows = $this->fetch("SELECT f.id AS factura_id, f.uuid, f.status AS estado_portal,
                f.xml_firmado, e.rfc AS empresa_rfc, cc.rfc AS receptor_rfc,
                f.xml_total AS total_sat, f.sello_cfd {$source} ORDER BY f.fecha DESC, f.id DESC LIMIT 11", $params);
            if (count($rows) > SatCfdiStatus::MAX_BATCH) {
                throw new ChatException('Encontré más de diez coincidencias. Indica los UUID de las facturas.');
            }
            $states = ($this->sat ?? new SatCfdiStatus())->check($rows);
            foreach ($rows as $key => &$row) {
                $row = array_intersect_key($row, array_flip(['factura_id', 'uuid', 'estado_portal'])) + $states[$key];
            }
            return $rows;
        }
        $columns = "f.id AS factura_id, CONCAT(COALESCE(f.serie,''), COALESCE(f.folio,'')) AS folio,
            f.uuid, f.fecha, e.razon AS emisor, cc.razon_social AS receptor,
            m.clave_moneda AS moneda, ROUND(f.total_iva, 2) AS total,
            CASE WHEN f.metodo_pago = 2 THEN 'PPD' ELSE UPPER(TRIM(mp.clave)) END AS metodo_pago";
        if ($tool === 'ppd' || $tool === 'pago_factura') {
            $visible = $portal->scope('cmp.nombre', 'cmp.razon');
            $safe = $this->safeComplementCondition('cmp.id', $portal);
            $verified = "NOT EXISTS (SELECT 1 FROM facturar_rel_complementos rel WHERE rel.id_factura = f.id
                AND NOT EXISTS (SELECT 1 FROM facturas_complementos cmp WHERE cmp.id = rel.id_complemento{$visible} AND {$safe}))";
            $valid = "rel.id_factura = f.id AND UPPER(TRIM(COALESCE(cmp.status,''))) <> 'CANCELADO'{$visible} AND {$safe}";
            $relations = 'FROM facturar_rel_complementos rel JOIN facturas_complementos cmp ON cmp.id = rel.id_complemento';
            $difference = "ROUND(f.total_iva - COALESCE((SELECT SUM(rel.monto) {$relations} WHERE {$valid}), 0), 2)";
            $count = "(SELECT COUNT(DISTINCT cmp.id) {$relations} WHERE {$valid})";
            if ($tool === 'ppd') {
                $columns .= ", CASE WHEN {$verified} THEN {$difference} END AS saldo_pendiente,
                    CASE WHEN {$verified} THEN {$count} END AS pagos,
                    CASE WHEN NOT ({$verified}) THEN 'No verificable' ELSE 'Pendiente' END AS saldo_estado";
                $source .= "{$stamped} AND f.metodo_pago = 2 AND (NOT ({$verified}) OR {$difference} > 0.005)";
            } else {
                $scope = $portal->scope('p.nombre');
                $puePayment = "(COALESCE(f.pagada_marca,0) = 1 OR EXISTS (
                    SELECT 1 FROM pagos p WHERE p.id = f.id_pago{$scope}
                ) OR EXISTS (SELECT 1 FROM relacion_factura_pago rp JOIN pagos p ON p.id = rp.id_pago
                    WHERE rp.id_factura = f.id{$scope}))";
                $settled = 'ABS(' . $difference . ') <= ' . InvoiceRepository::SETTLEMENT_TOLERANCE;
                $status = "CASE WHEN COALESCE(f.cancelado,0) <> 0 OR UPPER(TRIM(COALESCE(f.status,''))) IN ('CANCELADO','CAPDEL') THEN 'Cancelada'
                    WHEN TRIM(COALESCE(f.uuid,'')) = '' THEN 'Pendiente de timbrar'
                    WHEN f.metodo_pago = 2 THEN CASE WHEN NOT ({$verified}) THEN 'No verificable'
                        WHEN {$settled} THEN 'Liquidada' ELSE 'No liquidada' END
                    WHEN UPPER(TRIM(mp.clave)) = 'PUE' THEN IF({$puePayment}, 'Liquidada', 'No liquidada')
                    ELSE 'Método de pago no identificado' END";
                $columns .= ", {$status} AS estado_de_pago, CASE WHEN f.metodo_pago = 2{$stamped} AND {$verified}
                    THEN CASE WHEN {$settled} THEN 0 ELSE {$difference} END END AS saldo_pendiente,
                    CASE WHEN f.metodo_pago = 2{$stamped} AND {$verified} THEN {$count} END AS pagos";
                if (isset($filters['estado_pago'])) {
                    $source .= match ($filters['estado_pago']) {
                        'liquidada' => " AND ({$status}) = 'Liquidada'",
                        'no_liquidada' => " AND ({$status}) = 'No liquidada'",
                        'sin_pagos' => " AND ({$status}) = 'No liquidada' AND (f.metodo_pago <> 2 OR {$count} = 0)",
                    };
                }
            }
        }
        $rows = $this->collection($columns, $source, $params, $filters, 'fecha DESC, factura_id DESC', $tool === 'ppd' ? 'saldo_pendiente' : 'total');
        if ($tool === 'factura' && count($rows) === 1 && isset($rows[0]['factura_id'])) {
            $rows[0] += $this->invoiceDetail((int) $rows[0]['factura_id'], $portal);
        }
        return $rows;
    }

    private function invoiceDetail(int $id, ClientPortalAccess $portal): array
    {
        $scope = $portal->scope('f.nombre', 'f.razon');
        $row = $this->fetch('SELECT f.retencion_transporte, f.retencion_iva_tasa, f.uuid,
            f.xml_firmado, u.nombre AS capturo FROM facturas f LEFT JOIN usuarios u ON u.id = f.usuario_crea
            WHERE f.id = ? AND COALESCE(f.desactivado,0) = 0' . $scope, [$id])[0] ?? [];
        if ($row === []) {
            return [];
        }
        $xml = (string) $row['xml_firmado'];
        unset($row['xml_firmado'], $row['uuid']);
        $row['retenciones_cfdi'] = self::taxWithheld($xml);
        $row['conceptos'] = $this->fetch("SELECT COALESCE(NULLIF(d.concepto,''), c.concepto) AS concepto, d.cantidad,
            d.precio_unitario AS precio_unitario, d.precio_neto AS subtotal, d.precio_neto_iva AS total
            FROM detalle_factura d JOIN facturas f ON f.id = d.id_factura
            LEFT JOIN conceptos c ON c.id = d.id_producto AND c.razon = f.razon WHERE f.id = ?
            AND COALESCE(f.desactivado,0) = 0{$scope} ORDER BY d.id LIMIT 25", [$id]);
        return $row;
    }

    private static function taxWithheld(string $xml): array
    {
        $dom = new DOMDocument();
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false || !@$dom->loadXML($xml, LIBXML_NONET) || $dom->doctype !== null) {
            return [];
        }
        $ns = $dom->documentElement->namespaceURI;
        if (!in_array($ns, ['http://www.sat.gob.mx/cfd/3', 'http://www.sat.gob.mx/cfd/4'], true)) {
            return [];
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('cfdi', $ns);
        $taxes = [];
        foreach ($xpath->query('/cfdi:Comprobante/cfdi:Impuestos/cfdi:Retenciones/cfdi:Retencion') as $tax) {
            $taxes[] = ['impuesto' => $tax->getAttribute('Impuesto'), 'importe' => $tax->getAttribute('Importe')];
        }
        return $taxes;
    }

    private function complements(array $filters, ClientPortalAccess $portal): array
    {
        $params = [];
        $scope = $portal->scope('cmp.nombre', 'cmp.razon');
        $safe = $this->safeComplementCondition('cmp.id', $portal);
        $where = $this->conditions($filters, $params, 'cmp.fecha_pago', 'cmp.id', 'cmp.razon', 'e.razon', null);
        $where .= $this->invoiceReferences($filters, $params, 'cmp');
        if (isset($filters['importe'])) {
            $where .= " AND ({$safe}) AND ROUND(cmp.total_factura, 2) = ?";
            $params[] = $filters['importe'];
        }
        if (isset($filters['rfc'])) {
            $where .= ' AND UPPER(TRIM(cc.rfc)) = ?';
            $params[] = mb_strtoupper($filters['rfc']);
        }
        if (isset($filters['clave_corta'])) {
            $where .= ' AND UPPER(TRIM(cc.clave_corta)) = ?';
            $params[] = mb_strtoupper($filters['clave_corta']);
        }
        $source = "FROM facturas_complementos cmp LEFT JOIN empresas e ON e.id = cmp.razon
            LEFT JOIN claves_cortas cc ON cc.id = cmp.id_clave_corta AND cc.id_cliente = cmp.nombre
            LEFT JOIN catalogo_monedas m ON m.id = cmp.moneda WHERE 1 = 1{$scope}{$where}";
        $rows = $this->collection("cmp.id AS complemento_id, cmp.uuid,
            CONCAT(COALESCE(cmp.serie,''), COALESCE(cmp.folio,'')) AS folio, cmp.fecha_pago AS fecha,
            e.razon AS emisor, m.clave_moneda AS moneda, cmp.status AS estado,
            CASE WHEN {$safe} THEN ROUND(cmp.total_factura, 2) END AS total,
            CASE WHEN NOT ({$safe}) THEN 'No verificable' END AS aplicaciones_estado",
            $source, $params, $filters, 'fecha DESC, complemento_id DESC', 'total');
        if (count($rows) === 1 && isset($rows[0]['complemento_id']) && $rows[0]['aplicaciones_estado'] === null) {
            $rows[0]['aplicaciones'] = $this->fetch("SELECT f.id AS factura_id, rel.monto, rel.num_pago, rel.saldo, rel.restante
                FROM facturar_rel_complementos rel JOIN facturas f ON f.id = rel.id_factura
                JOIN facturas_complementos cmp ON cmp.id = rel.id_complemento
                WHERE cmp.id = ?{$scope}" . $portal->scope('f.nombre', 'f.razon') . "
                AND COALESCE(f.desactivado,0) = 0 AND {$safe} ORDER BY rel.num_pago, rel.id LIMIT 25",
                [(int) $rows[0]['complemento_id']]);
        }
        return $rows;
    }

    private function complementSafe(int $id, ClientPortalAccess $portal): bool
    {
        return $this->fetch('SELECT cmp.id FROM facturas_complementos cmp WHERE cmp.id = ?'
            . $portal->scope('cmp.nombre', 'cmp.razon') . ' AND ' . $this->safeComplementCondition('cmp.id', $portal), [$id]) !== [];
    }

    private function safeComplementCondition(string $id, ClientPortalAccess $portal): string
    {
        return "EXISTS (SELECT 1 FROM facturar_rel_complementos registered WHERE registered.id_complemento = {$id})
            AND NOT EXISTS (SELECT 1 FROM facturar_rel_complementos cr WHERE cr.id_complemento = {$id}
            AND NOT EXISTS (SELECT 1 FROM facturas cf WHERE cf.id = cr.id_factura
            AND COALESCE(cf.desactivado, 0) = 0" . $portal->scope('cf.nombre', 'cf.razon') . '))';
    }

    private function movements(string $tool, array $filters, ClientPortalAccess $portal): array
    {
        $params = [(string) $portal->walletId];
        $type = $filters['tipo'] ?? '';
        $wallet = $tool === 'cartera' || $type === 'salida_cartera' || $type === 'traspaso';
        $company = 'CAST(COALESCE(c.razon, p.empresa) AS UNSIGNED)';
        $bankDate = "COALESCE(NULLIF(p.fecha_banco, ''), NULLIF(p.fecha_operacion, ''), p.fecha_captura)";
        $date = $wallet ? 'p.fecha_asignacion' : $bankDate;
        $where = $this->conditions($filters, $params, $date, 'p.id', $company, 'e.razon', 'p.monto');
        if (isset($filters['referencia'])) {
            $where .= " AND (CAST(p.id AS CHAR) = ? OR TRIM(ce.referencia) = ?)";
            array_push($params, $filters['referencia'], $filters['referencia']);
        }
        $source = "FROM pagos p LEFT JOIN captura c ON c.id = p.id_captura
            LEFT JOIN empresas e ON e.id = {$company}
            LEFT JOIN bancos b ON b.id = CAST(COALESCE(c.nombre_corto,p.nombre_corto) AS UNSIGNED)
            LEFT JOIN captura_edo_cta ce ON ce.id = p.id_captura_edo_cta
                AND COALESCE(NULLIF(CAST(ce.cliente_asignado AS UNSIGNED), 0), (
                    SELECT CASE WHEN MIN(bp.nombre) = MAX(bp.nombre) THEN MIN(bp.nombre) END
                    FROM pagos bp WHERE bp.id_captura_edo_cta = ce.id
                )) = p.nombre
            WHERE p.nombre = ?{$where}";
        if ($wallet) {
            $source .= " AND COALESCE(p.saldo_acreditable,0) <> 0 AND p.fecha_asignacion >= DATE_SUB(CURDATE(), INTERVAL 32 MONTH)
                AND p.fecha_asignacion <= CURDATE() AND " . $portal->companyCondition($company);
        } else {
            $source .= " AND p.status = 'asignado' AND p.banco NOT IN ('STP','99') AND COALESCE(p.id_factura,0) <> 2";
            $source .= match ($type) {
                'retiro' => " AND p.tipo_movimiento = 'Retiro'",
                default => " AND p.tipo_movimiento = 'Deposito'",
            };
        }
        $source .= match ($type) {
            'traspaso' => " AND p.banco = '99'",
            'salida_cartera' => " AND p.saldo_acreditable < 0
                AND (p.tipo_movimiento IN ('Retiro', 'Retiro STP') OR p.banco IN ('99','STP'))",
            'sin_documento' => " AND COALESCE(p.id_factura,0) <= 0
                AND NOT (TRIM(COALESCE(p.id_factura_res,'')) REGEXP '^[0-9]+$' AND CAST(p.id_factura_res AS UNSIGNED) > 0)
                AND NOT EXISTS (SELECT 1 FROM relacion_factura_pago rp WHERE rp.id_pago = p.id)
                AND NOT EXISTS (SELECT 1 FROM facturas f WHERE f.id_pago = p.id)
                AND NOT EXISTS (SELECT 1 FROM facturas_complementos cmp WHERE cmp.id_pago = p.id)",
            default => '',
        };
        if ($tool === 'cartera') {
            $category = "CASE WHEN p.banco = '99' THEN 'Traspaso'
                WHEN p.tipo_movimiento = 'Abono por comisión' THEN 'Abono por comisión'
                WHEN p.tipo_movimiento = 'Retiro' OR p.saldo_acreditable < 0 THEN 'Retiro' ELSE 'Depósito' END";
            return $this->fetch("SELECT {$category} AS tipo, COUNT(*) AS cantidad,
                ROUND(SUM(p.saldo_acreditable), 2) AS saldo_acreditable, 'MXN' AS moneda
                {$source} GROUP BY tipo ORDER BY tipo", $params);
        }
        $transfer = $type === 'traspaso' ? ", CASE WHEN p.saldo_acreditable < 0 THEN 'Salida' ELSE 'Entrada' END AS direccion,
            (SELECT other.id FROM s14_traspaso_links l JOIN pagos other ON other.id =
                CASE WHEN l.pago_entrada_id = p.id THEN l.pago_salida_id ELSE l.pago_entrada_id END
                LEFT JOIN captura oc ON oc.id = other.id_captura
                WHERE (l.pago_entrada_id = p.id OR l.pago_salida_id = p.id)
                AND other.banco = '99' AND ROUND(other.saldo_acreditable + p.saldo_acreditable, 2) = 0"
                . $portal->scope('other.nombre', 'CAST(COALESCE(oc.razon, other.empresa) AS UNSIGNED)') . " LIMIT 1) AS contraparte_id" : '';
        $rows = $this->collection("p.id AS movimiento_id, p.tipo_movimiento AS tipo, e.razon AS emisor,
            {$date} AS fecha, ROUND(p.monto, 2) AS total, ROUND(p.saldo_acreditable, 2) AS saldo_acreditable,
            COALESCE(NULLIF(b.moneda,''), CASE WHEN p.banco IN ('99','STP') THEN 'MXN' END) AS moneda{$transfer}",
            $source, $params, $filters, 'fecha DESC, movimiento_id DESC', 'total');
        foreach ($rows as &$row) {
            if ($type === 'traspaso' && array_key_exists('contraparte_id', $row) && $row['contraparte_id'] === null) {
                $row['contraparte_id'] = $this->historicalTransfer((int) $row['movimiento_id'], $portal);
            }
        }
        return $rows;
    }

    private function historicalTransfer(int $id, ClientPortalAccess $portal): ?int
    {
        $rows = $this->fetch("SELECT other.id FROM pagos p JOIN pagos other ON other.id <> p.id
            AND other.nombre = p.nombre AND other.banco = '99'
            AND ABS(other.saldo_acreditable + p.saldo_acreditable) < 0.00001
            AND ABS(CAST(other.id AS SIGNED) - CAST(p.id AS SIGNED)) <= 3
            AND COALESCE(other.fecha_asignacion,other.fecha_captura) = COALESCE(p.fecha_asignacion,p.fecha_captura)
            LEFT JOIN captura oc ON oc.id = other.id_captura
            WHERE p.id = ? AND NOT EXISTS (SELECT 1 FROM s14_traspaso_links l
                WHERE p.id IN (l.pago_entrada_id, l.pago_salida_id) OR other.id IN (l.pago_entrada_id, l.pago_salida_id))"
            . $portal->scope('p.nombre') . ' AND ' . $portal->companyCondition('CAST(COALESCE(oc.razon, other.empresa) AS UNSIGNED)')
            . ' ORDER BY ABS(CAST(other.id AS SIGNED) - CAST(p.id AS SIGNED)) LIMIT 2', [$id]);
        return count($rows) === 1 ? (int) $rows[0]['id'] : null;
    }

    private function stp(array $filters, ClientPortalAccess $portal): array
    {
        $params = [$portal->walletId];
        $where = $this->conditions($filters, $params, 's.fecha_creacion', 's.id', null, null, 's.monto');
        if (isset($filters['referencia'])) {
            $where .= ' AND (UPPER(TRIM(s.folio)) = ? OR CAST(s.id AS CHAR) = ?)';
            array_push($params, mb_strtoupper($filters['referencia']), $filters['referencia']);
        }
        if (isset($filters['folio'])) {
            $where .= ' AND UPPER(TRIM(s.folio)) = ?';
            $params[] = mb_strtoupper($filters['folio']);
        }
        $code = "UPPER(TRIM(COALESCE(s.estado,'')))";
        $state = "CASE {$code} WHEN 'LQ' THEN 'Liquidado' WHEN 'CONFIRMADO' THEN 'Liquidado y comprobante enviado'
            WHEN 'D' THEN 'Devuelto' WHEN 'C' THEN 'Cancelado' WHEN '' THEN 'En espera' ELSE 'Estado no reconocido' END";
        $incident = "(COALESCE(s.causa_devolucion,'') REGEXP '[^[:space:]]' OR COALESCE(s.status_pre,'') REGEXP '[^[:space:]]')";
        $source = "FROM pre_ejecuta_plantilla s WHERE s.cliente = ?{$where}";
        if (($filters['tipo'] ?? '') === 'incidencias') {
            $source .= " AND ({$code} = 'D' OR {$incident})";
        }
        if (($filters['modo'] ?? '') === 'estados') {
            return $this->fetch("SELECT {$state} AS estado, COUNT(*) AS cantidad,
                SUM({$code} = 'D' OR {$incident}) AS con_incidencia {$source} GROUP BY estado ORDER BY estado", $params);
        }
        return $this->collection("s.id AS orden_stp_id, s.folio, s.fecha_creacion AS fecha, s.fecha_ejecucion,
            LEFT(REGEXP_REPLACE(s.status, '[[:digit:]]{10,}', '••••'), 25) AS estado_operativo,
            LEFT(REGEXP_REPLACE(s.status_banxico, '[[:digit:]]{10,}', '••••'), 100) AS status_banxico,
            {$state} AS estado, {$incident} AS posible_incidencia,
            CASE WHEN {$code} = 'CONFIRMADO' THEN 'Sí' END AS comprobante_enviado,
            (SELECT p.id FROM pagos p WHERE p.id = s.id_pago AND p.nombre = CAST(s.cliente AS CHAR)
                AND ROUND(p.monto,2) = ROUND(s.monto,2)) AS movimiento_id, ROUND(s.monto,2) AS total, 'MXN' AS moneda",
            $source, $params, $filters, 'fecha DESC, orden_stp_id DESC', 'total');
    }

    private function reference(array $filters, ClientChatAccess $access): array
    {
        if (!isset($filters['referencia'])) {
            throw new ChatException('Indica el ID, folio o UUID que quieres consultar.');
        }
        $rows = [];
        foreach (['facturas', 'complementos', 'movimientos', 'stp'] as $tool) {
            foreach ($this->run($tool, $filters, $access) as $row) {
                $rows[] = array_intersect_key($row,
                    array_flip(['factura_id', 'complemento_id', 'movimiento_id', 'orden_stp_id', 'folio', 'uuid', 'fecha']));
            }
        }
        return $rows;
    }

    private function conditions(array $filters, array &$params, string $date, string $id, ?string $company, ?string $issuer, ?string $amount): string
    {
        $where = '';
        foreach (['id' => $id, 'empresa_id' => $company, 'empresa' => $issuer, 'importe' => $amount, 'desde' => $date, 'hasta' => $date] as $key => $column) {
            if ($column === null || !isset($filters[$key])) {
                continue;
            }
            $where .= match ($key) {
                'desde' => " AND {$column} >= ?",
                'hasta' => " AND {$column} < DATE_ADD(?, INTERVAL 1 DAY)",
                'empresa' => " AND LOCATE(UPPER(?), UPPER({$column})) > 0",
                'importe' => " AND ROUND({$column}, 2) = ?",
                default => " AND {$column} = ?",
            };
            $params[] = $filters[$key];
        }
        return $where;
    }

    private function invoiceReferences(array $filters, array &$params, string $alias, bool $batch = false): string
    {
        if (isset($filters['folio'])) {
            $folio = mb_strtoupper($filters['folio']);
            array_push($params, $folio, $folio, $folio);
            return " AND (CAST({$alias}.folio AS CHAR) = ?
                OR UPPER(CONCAT_WS('',{$alias}.serie,{$alias}.folio)) = ?
                OR UPPER(CONCAT_WS('-',{$alias}.serie,{$alias}.folio)) = ?)";
        }
        if (!isset($filters['referencia'])) {
            return '';
        }
        $references = $batch ? preg_split('/[\s,;]+/', strtoupper($filters['referencia']), -1, PREG_SPLIT_NO_EMPTY)
            : [strtoupper($filters['referencia'])];
        if ($references === false || count($references) > SatCfdiStatus::MAX_BATCH || $references === []) {
            throw new ChatException('Puedes verificar hasta diez referencias de factura por consulta.');
        }
        $clauses = [];
        foreach ($references as $reference) {
            $clauses[] = "(CAST({$alias}.id AS CHAR) = ? OR CAST({$alias}.folio AS CHAR) = ?
                OR UPPER(CONCAT(COALESCE({$alias}.serie,''), COALESCE({$alias}.folio,''))) = ?
                OR UPPER(CONCAT_WS('-',{$alias}.serie,{$alias}.folio)) = ? OR UPPER(TRIM({$alias}.uuid)) = ?)";
            array_push($params, $reference, $reference, $reference, $reference, $reference);
        }
        return ' AND (' . implode(' OR ', $clauses) . ')';
    }

    private function collection(string $columns, string $source, array $params, array $filters, string $order, string $total): array
    {
        $mode = $filters['modo'] ?? 'lista';
        if ($mode === 'conteo') {
            return $this->fetch("SELECT COUNT(*) AS cantidad {$source}", $params);
        }
        if ($mode === 'total') {
            return $this->fetch("SELECT moneda, COUNT({$total}) AS cantidad_verificada,
                COUNT(*) - COUNT({$total}) AS cantidad_sin_verificar, ROUND(SUM({$total}),2) AS total
                FROM (SELECT {$columns} {$source}) autorizados GROUP BY moneda ORDER BY moneda", $params);
        }
        $limit = $filters['limite'] ?? 5;
        $offset = (($filters['pagina'] ?? 1) - 1) * $limit;
        return $this->fetch("SELECT {$columns} {$source} ORDER BY {$order} LIMIT {$limit} OFFSET {$offset}", $params);
    }

    private function fetch(string $sql, array $params): array
    {
        $query = $this->pdo->prepare($sql);
        $query->execute($params);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function validDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $date)
            && (int) $date[1] >= 1000 && (int) $date[1] <= 9998
            && checkdate((int) $date[2], (int) $date[3], (int) $date[1]);
    }
}
