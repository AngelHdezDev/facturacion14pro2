<?php

declare(strict_types=1);

namespace App;

final class Movements
{
    public const BANK_DATE_SQL = "COALESCE(NULLIF(p.fecha_banco, ''), NULLIF(p.fecha_operacion, ''), p.fecha_captura)";

    public static function isFromPriorBankMonth(mixed $value, string $monthStart): bool
    {
        $date = substr(trim((string) $value), 0, 10);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)) {
            return false;
        }
        return (int) $parts[1] >= 1000 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && $date < $monthStart;
    }

    public static function all(): array
    {
        return [
            'asignados' => [
                'label' => 'Movimientos sin asignar',
                'description' => 'Movimientos con cartera asignada. Al desasignar se revierten sus comisiones.',
                'action' => 'unassign',
                'columns' => self::baseColumns(true, false),
            ],
            'cartera' => [
                'label' => 'Movimientos por cartera',
                'description' => 'Consulta histórica de movimientos acreditables por cartera.',
                'columns' => [
                    'id' => 'ID',
                    'empresa' => ['label' => 'Origen', 'secondary' => ['cuenta' => 'Cuenta']],
                    'saldo_acreditable' => ['label' => 'Importes', 'format' => 'money', 'secondary' => ['monto' => 'Cantidad original'], 'secondaryFormat' => ['monto' => 'money']],
                    'tipo_movimiento' => ['label' => 'Movimiento', 'secondary' => ['detalles' => 'Detalle']],
                    'fecha_banco' => ['label' => 'Fechas', 'secondary' => ['fecha_asignacion' => 'Asignación']],
                    'origen_comision' => 'Origen comisión',
                ],
            ],
        ];
    }

    public static function uniqueDetailText(mixed ...$values): string
    {
        $unique = [];
        $seen = [];
        foreach ($values as $value) {
            $text = preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '';
            if ($text === '') {
                continue;
            }
            $normalized = mb_strtolower($text, 'UTF-8');
            if (isset($seen[$normalized])) {
                continue;
            }
            $seen[$normalized] = true;
            $unique[] = $text;
        }
        return implode(' · ', $unique);
    }

    public static function invoiceDocumentId(mixed $value): int
    {
        $id = (int) $value;
        return $id > 0 && $id !== 2 ? $id : 0;
    }

    private static function baseColumns(
        bool $assigned,
        bool $showCreditable = true,
        bool $showReference = false
    ): array
    {
        $columns = ['id' => 'ID'];
        if ($assigned) {
            $columns['cliente'] = ['label' => 'Cartera', 'secondary' => ['asigno' => 'Asignó']];
        }
        $columns += [
            'empresa' => ['label' => 'Origen', 'secondary' => ['cuenta' => 'Cuenta', 'banco' => 'Banco']],
            'monto' => $assigned && $showCreditable
                ? ['label' => 'Importe', 'format' => 'money', 'secondary' => ['saldo_acreditable' => 'Acreditable'], 'secondaryFormat' => ['saldo_acreditable' => 'money']]
                : ['label' => $assigned ? 'Importe' : 'Monto', 'format' => 'money'],
            'tipo_movimiento' => ['label' => 'Movimiento', 'secondary' => ['detalles' => 'Detalle']],
        ];
        if ($showReference) {
            $columns['referencia'] = 'Referencia';
        }
        $columns['fecha_banco'] = $assigned
            ? ['label' => 'Fechas', 'secondary' => ['fecha_asignacion' => 'Asignado']]
            : 'Fecha';
        return $columns;
    }
}
