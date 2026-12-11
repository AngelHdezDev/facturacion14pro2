<?php

declare(strict_types=1);

namespace App;

use Closure;
use DateTimeImmutable;
use Throwable;

final class ClientChatService
{
    public function __construct(
        private readonly ChatRepository $repository,
        private readonly ClientChatQueries $queries,
        private readonly Closure $scope,
        private readonly Closure $classify
    ) {}

    public function send(int $user, int $id, string $request, string $text): array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 1600) {
            throw new ChatException('Escribe un mensaje de entre 1 y 1600 caracteres.');
        }
        return $this->repository->withUserLock($user, function () use ($user, $id, $request, $text): array {
            $access = ($this->scope)();
            $signature = $access->signature;
            $conversation = $this->repository->conversation($id, $user, $signature);
            if ($conversation['cerrado_en'] !== null) {
                throw new ChatException('Esta conversación está cerrada.', 409);
            }
            $context = json_decode($conversation['contexto_json'], true, 64, JSON_THROW_ON_ERROR);
            $turn = $this->repository->turn($id, $request);
            if ($turn !== null && !hash_equals($turn['huella'], hash('sha256', $text))) {
                throw new ChatException('Esta solicitud corresponde a otro mensaje.', 409);
            }
            if (($turn['estado'] ?? '') === 'completada') {
                $this->fresh($signature);
                return $this->repository->thread($id, $user, $signature, 0);
            }
            if ($turn !== null && ($context['turno']['solicitud'] ?? '') !== $request) {
                throw new ChatException('Esta consulta fue reemplazada por un mensaje posterior.', 409);
            }
            $message = $turn === null
                ? $this->repository->startTurn($id, $text, $request, $conversation, $context)
                : (int) $turn['id'];
            $previous = $context['referencia'] ?? [];
            $intent = self::intent($text, $previous) ?? $this->interpret($text, $previous);
            $tool = $intent['herramienta'] ?? null;
            if ($tool === null) {
                $answer = $intent['respuesta'];
            } else {
                try {
                    $filters = ClientChatQueries::filters($tool, $intent['filtros'] ?? []);
                    $rows = $this->queries->run($tool, $filters, $this->fresh($signature));
                    $this->repository->audit($message, $tool, $filters, 'completada', count($rows));
                } catch (Throwable $error) {
                    $this->repository->audit($message, $tool, [], $error instanceof ChatException ? 'denegada' : 'error', null);
                    throw $error;
                }
                $access = $this->fresh($signature);
                $answer = $this->answer($tool, $rows, $filters, $access);
                $context['referencia'] = ['herramienta' => $tool, 'filtros' => $filters];
                foreach (['factura_id', 'orden_stp_id'] as $key) {
                    if (count($rows) === 1 && isset($rows[0][$key])) {
                        $context['referencia'][$key] = (int) $rows[0][$key];
                    }
                }
            }
            if (isset($intent['contexto'])) {
                $context['referencia'] = $intent['contexto'];
            }
            $this->fresh($signature);
            $this->repository->finishTurn($id, $answer, $context);
            $this->fresh($signature);
            return $this->repository->thread($id, $user, $signature, 0);
        });
    }

    public static function intent(string $text, array $previous = []): ?array
    {
        $normalized = mb_strtolower(strtr($text, ['á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u', 'Á'=>'a', 'É'=>'e', 'Í'=>'i', 'Ó'=>'o', 'Ú'=>'u']));
        if (preg_match('/\b(grupo|todas las carteras|otras carteras|saldo bancario)\b/u', $normalized)) {
            return ['respuesta' => 'El portal únicamente puede consultar los registros de tu cartera.'];
        }
        if (preg_match('/carteras? activ[ao]s?|estado de (mi|la) cartera|mi cartera esta activa/u', $normalized)) {
            return self::request('estado_cartera');
        }
        if (preg_match('/\b(?:en\s+)?(?:que|cual)\s+(?:cuenta|cartera|empresa)\s+(?:estoy|tengo|uso|seleccione)\b'
            . '|\bcual\s+es\s+mi\s+(?:cuenta|cartera|empresa)\b'
            . '|^\s*¿?\s*(?:mi cuenta|mi cartera|empresa seleccionada)\s*[?.!]*$/u', $normalized)
            && !preg_match('/\b(saldo|retiros?|depositos?|movimientos?|facturas?|complementos?)\b/u', $normalized)) {
            return self::request('mi_cuenta');
        }
        $last = $previous['herramienta'] ?? '';
        if (preg_match('/^(?:folio[: #]*|#)?([\w-]{1,36})$/uD', trim($text), $match)
            && preg_match('/[0-9]/', $match[1])) {
            $tool = in_array($last, ['stp', 'pago_factura'], true) ? $last : 'referencia';
            return self::request($tool, ['referencia' => $match[1]]);
        }
        if (preg_match('/\b(siguiente|anterior)\s+pagina\b/u', $normalized, $match) && isset(ClientChatQueries::TOOLS[$last])) {
            $filters = $previous['filtros'] ?? [];
            $filters['pagina'] = max(1, min(500, ($filters['pagina'] ?? 1) + ($match[1] === 'siguiente' ? 1 : -1)));
            return self::request($last, $filters);
        }
        $today = new DateTimeImmutable('today');
        $filters = [];
        if (preg_match('/\bhoy\b/u', $normalized)) {
            $filters['desde'] = $filters['hasta'] = $today->format('Y-m-d');
        } elseif (preg_match('/\besta semana\b/u', $normalized)) {
            $filters['desde'] = $today->modify('monday this week')->format('Y-m-d');
            $filters['hasta'] = $today->format('Y-m-d');
        } elseif (preg_match('/recientemente|ultimos dias/u', $normalized)) {
            $filters['desde'] = $today->modify('-6 days')->format('Y-m-d');
            $filters['hasta'] = $today->format('Y-m-d');
        } elseif (preg_match('/\b(\d{4}-\d{2}-\d{2})(?:\s+(?:a|al|hasta)\s+(\d{4}-\d{2}-\d{2}))?\b/', $normalized, $date)) {
            $filters['desde'] = $date[1];
            $filters['hasta'] = $date[2] ?? $date[1];
        } elseif (preg_match('/\b(este mes|mes pasado|mes anterior)\b/u', $normalized, $month)) {
            $start = $today->modify($month[1] === 'este mes' ? 'first day of this month' : 'first day of last month');
            $filters['desde'] = $start->format('Y-m-d');
            $filters['hasta'] = $start->modify('last day of this month')->format('Y-m-d');
        } elseif (preg_match('/\b(?:en|de|del)\s+(enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|octubre|noviembre|diciembre)'
            . '(?:\s+(?:de\s+)?(\d{4}))?\b/u', $normalized, $month)) {
            $months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
            $number = array_search($month[1], $months, true) + 1;
            $year = (int) ($month[2] ?? $today->format('Y'));
            $start = $today->setDate($year, $number, 1);
            $filters['desde'] = $start->format('Y-m-d');
            $filters['hasta'] = $start->modify('last day of this month')->format('Y-m-d');
        }
        if (preg_match('/\bultim[ao]s?\s+(\d{1,2})\b/u', $normalized, $limit)) {
            $filters['limite'] = max(1, min(25, (int) $limit[1]));
        } elseif (preg_match('/\b(ultim[ao]|mas reciente)\b/u', $normalized)) {
            $filters['limite'] = 1;
        }
        if (preg_match('/\b(cuant[ao]s?|conteo|numero de)\b/u', $normalized)) {
            $filters['modo'] = 'conteo';
        } elseif (preg_match('/\b(total|suma|cuanto sume)\b/u', $normalized)) {
            $filters['modo'] = 'total';
        }
        if (preg_match('/\b(?:importe|monto|por|de)\s+\$?([\d,]+(?:\.\d{1,2})?)(?![-\d])\b/u', $normalized, $amount)) {
            $filters['importe'] = (float) str_replace(',', '', $amount[1]);
        }
        preg_match_all('/\b' . SatCfdiStatus::UUID . '\b/i', $text, $uuids);
        if ($uuids[0] !== []) {
            $filters['referencia'] = implode(' ', $uuids[0]);
        } elseif (preg_match('/\b(folio|id|factura|complemento|movimiento|orden)\s*[:#]?\s*([a-z]{0,10}\d[\w-]*)\b/iu', $text, $reference)
            && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $reference[2])) {
            if (strtolower($reference[1]) === 'id' && ctype_digit($reference[2])) {
                $filters['id'] = (int) $reference[2];
            } elseif (strtolower($reference[1]) === 'folio') {
                $filters['folio'] = $reference[2];
            } else {
                $filters['referencia'] = $reference[2];
            }
        }
        if (preg_match('/\brfc\s*[:=]?\s*([a-zñ&]{3,4}\d{6}[a-z\d]{3})\b/iu', $text, $rfc)) {
            $filters['rfc'] = $rfc[1];
        }
        if (preg_match('/\bclave corta\s*[:=]?\s*([\w-]+)\b/iu', $text, $shortKey)) {
            $filters['clave_corta'] = $shortKey[1];
        }
        if (preg_match('/\b(?:emisor(?:a)?|empresa)\s*[:=]\s*(.+)$/iu', $text, $issuer)
            || preg_match('/\b(?:de|del) (?:la )?(?:emisor(?:a)?|empresa)\s+(.+?)(?:\s+con\s+(?:rfc|clave corta)\b|[?]?$)/iu', $text, $issuer)) {
            $filters['empresa'] = trim($issuer[1]);
        }
        if (preg_match('/\b(sat|vigente|cancelad[ao])\b/u', $normalized) && !str_contains($normalized, 'stp')
            && (str_contains($normalized, 'sat') || preg_match('/\b(factura|cfdi)\b/u', $normalized) || isset($previous['factura_id']))) {
            if (!isset($filters['referencia']) && !isset($filters['folio']) && isset($previous['factura_id'])) {
                $filters['id'] ??= $previous['factura_id'];
            }
            return self::request('sat', $filters);
        }
        if (preg_match('/\b(facturacion (?:mensual|total|de |este mes|del mes)|facturas por mes|facture por mes|facturado por mes|cuanto (?:he |se )?factur\w*|total facturado|facture este mes|facture el mes)/u', $normalized)) {
            if (preg_match('/\b(pue|ppd)\b/u', $normalized, $method)) {
                $filters['tipo'] = $method[1];
            }
            return self::request('facturacion_mensual', $filters);
        }
        if (preg_match('/\b(saldo.*cartera|cartera.*saldo|cambios.*cartera)\b/u', $normalized)) {
            return self::request('cartera', array_intersect_key($filters, array_flip(['desde', 'hasta'])));
        }
        $isInvoice = preg_match('/\b(facturas?|cfdi|pue|ppd)\b/u', $normalized);
        $isPaymentStatus = preg_match('/\b(pagos?|pagad[ao]s?|pague|liquidad[ao]s?|liquido|saldo|por pagar|me deben)\b/u', $normalized);
        $identified = isset($filters['id']) || isset($filters['folio']) || isset($filters['referencia']);
        if ($isPaymentStatus && ($isInvoice || isset($previous['factura_id']) || ($identified && !empty($uuids[0])))
            && !preg_match('/\b(stp|complementos?|depositos?|movimientos?)\b/u', $normalized)
            && ($identified || !str_contains($normalized, 'ppd') || !preg_match('/saldo|pendientes?/u', $normalized))) {
            if (preg_match('/\b(pue|ppd)\b/u', $normalized, $method)) {
                $filters['tipo'] = $method[1];
            }
            if (preg_match('/\bsin pagos\b/u', $normalized)) {
                $filters['estado_pago'] = 'sin_pagos';
            } elseif (preg_match('/\b(no liquidad[ao]s?|no pagad[ao]s?|por pagar|pendientes de pago|me deben)\b/u', $normalized)) {
                $filters['estado_pago'] = 'no_liquidada';
            } elseif (preg_match('/\b(?:facturas|cfdi)\s+(?:liquidad[ao]s|pagad[ao]s)\b/u', $normalized)) {
                $filters['estado_pago'] = 'liquidada';
            }
            if (!$identified && !isset($filters['estado_pago']) && !preg_match('/\bfacturas\b/u', $normalized)) {
                if (!isset($previous['factura_id'])) {
                    return ['respuesta' => 'Indica el ID, folio o UUID de la factura para consultar su pago.',
                        'contexto' => ['herramienta' => 'pago_factura']];
                }
                $filters['id'] = $previous['factura_id'];
            }
            return self::request('pago_factura', $filters);
        }
        $transferQuestion = preg_match('/(salio bien|se hizo|se concreto|hubo.*problema).*ultim[ao].*(transferencia|pago|transaccion)/u', $normalized);
        if (str_contains($normalized, 'stp') || ($last === 'stp' && ($transferQuestion || isset($filters['referencia']) || isset($filters['folio'])))) {
            unset($filters['empresa'], $filters['rfc'], $filters['clave_corta']);
            if ((str_contains($normalized, 'hoy') && ($filters['limite'] ?? 0) !== 1)
                || (($filters['modo'] ?? '') === 'conteo' && (isset($filters['desde']) || str_contains($normalized, 'estado')))) {
                $filters['modo'] = 'estados';
            }
            if (preg_match('/problema|incidencia|devolucion|devuelt/u', $normalized) && ($filters['limite'] ?? 0) !== 1) {
                $filters['tipo'] = 'incidencias';
            }
            return self::request('stp', $filters);
        }
        if ($transferQuestion) {
            return ['respuesta' => '¿Te refieres a una orden STP o a otro pago de tu cartera?',
                'contexto' => ['herramienta' => 'aclarar_pago']];
        }
        if (preg_match('/^\s*¿?(?:ya\s+)?(?:se pago|esta pagad[ao]|esta liquidad[ao])\s*[?.!]*$/u', $normalized)) {
            return ['respuesta' => 'Indica el ID, folio o UUID de la factura para consultar su pago.',
                'contexto' => ['herramienta' => 'pago_factura']];
        }
        if (preg_match('/complemento|aplicaciones/u', $normalized)) {
            return self::request('complementos', $filters);
        }
        if (str_contains($normalized, 'ppd') && preg_match('/saldo|pendiente/u', $normalized)) {
            return self::request('ppd', $filters);
        }
        if (preg_match('/\b(pagos? recibid[oa]s?|pagos? (?:que )?(?:he |hemos )?recibi(?:mos|do)?|pagos? entrantes?'
            . '|cuanto (?:he |hemos )?recibi\w*|(?:cuanto|cuantos pagos) me (?:han )?pag\w*)\b/u', $normalized)) {
            $filters['tipo'] = 'deposito';
            if (preg_match('/\bcuanto\b/u', $normalized)) {
                $filters['modo'] = 'total';
            }
            return self::request('movimientos', $filters);
        }
        if (preg_match('/movimiento|deposito|retiro|traspaso|conciliar/u', $normalized)) {
            $filters['tipo'] = match (true) {
                preg_match('/traspaso/u', $normalized) === 1 => 'traspaso',
                preg_match('/retiros?.*cartera/u', $normalized) === 1 => 'salida_cartera',
                str_contains($normalized, 'retiro') => 'retiro',
                preg_match('/conciliar|sin documento/u', $normalized) === 1 => 'sin_documento',
                default => 'deposito',
            };
            return self::request('movimientos', array_diff_key($filters, array_flip(['rfc', 'clave_corta'])));
        }
        if ($isInvoice || preg_match('/\b(conceptos|retencion(?:es)?)\b/u', $normalized)) {
            if (preg_match('/\b(pue|ppd)\b/u', $normalized, $method)) {
                $filters['tipo'] = $method[1];
            }
            if (preg_match('/conceptos|retencion|quien|detalle|\bpdf\b|\bxml\b/u', $normalized)
                || isset($filters['id']) || isset($filters['referencia']) || isset($filters['folio'])) {
                if (!isset($filters['id']) && !isset($filters['referencia']) && !isset($filters['folio']) && isset($previous['factura_id'])) {
                    $filters['id'] = $previous['factura_id'];
                }
                return self::request('factura', $filters);
            }
            return self::request('facturas', $filters);
        }
        if (isset($filters['referencia']) && count($uuids[0]) <= 1) {
            return self::request('referencia', ['referencia' => $filters['referencia']]);
        }
        return null;
    }

    private static function request(string $tool, array $filters = []): array
    {
        return ['herramienta' => $tool, 'filtros' => array_intersect_key($filters, array_flip(ClientChatQueries::filterKeys($tool)))];
    }

    private function interpret(string $text, array $previous): array
    {
        if (preg_match('/<[^>]+>|https?:\/\/|\b(?:\d[ -]?){10,}\b|\b(api[_ -]?key|password|contrase[nñ]a|token|clabe|tarjeta|cuenta bancaria)\b/iu', $text)) {
            return ['respuesta' => 'Haz una consulta usando el tipo de registro y su ID, folio o UUID. Evita pegar documentos o datos bancarios.'];
        }
        $tools = [];
        foreach (ClientChatQueries::TOOLS as $name => $description) {
            $properties = [];
            foreach (ClientChatQueries::filterKeys($name) as $field) {
                $properties[$field] = ['type' => ClientChatQueries::FILTERS[$field]];
                if (isset(ClientChatQueries::FILTER_ENUMS[$field])) {
                    $properties[$field]['enum'] = ClientChatQueries::FILTER_ENUMS[$field];
                }
            }
            $tools[] = ['type' => 'function', 'function' => [
                'name' => $name, 'description' => $description,
                'parameters' => ['type' => 'object', 'properties' => (object) $properties, 'additionalProperties' => false],
            ]];
        }
        $message = ($this->classify)([
            ['role' => 'system', 'content' => 'Clasifica la pregunta usando como máximo una herramienta. Solo cartera personal. Usa ID, folio y UUID como filtros, no los inventes. Fechas YYYY-MM-DD. Modo lista, conteo, total o estados. Si es ambiguo, no llames herramientas. Consulta previa: ' . ($previous['herramienta'] ?? 'ninguna')],
            ['role' => 'user', 'content' => $text],
        ], $tools, microtime(true) + 15);
        $function = $message['tool_calls'][0]['function'] ?? null;
        $tool = $function['name'] ?? '';
        if (!is_string($tool) || !isset(ClientChatQueries::TOOLS[$tool])) {
            return ['respuesta' => 'Indica si buscas una factura, un complemento, un movimiento, tu saldo de cartera o una orden STP.'];
        }
        $arguments = json_decode((string) ($function['arguments'] ?? ''), false, 16);
        if (!$arguments instanceof \stdClass) {
            throw new ChatException('El asistente no pudo interpretar los filtros. Reformula la consulta.');
        }
        return self::request($tool, (array) $arguments);
    }

    private function fresh(string $signature): ClientChatAccess
    {
        $access = ($this->scope)();
        if (!hash_equals($signature, $access->signature)) {
            throw new ChatException('Tu alcance cambió. Abre una conversación nueva.', 403);
        }
        return $access;
    }

    private function answer(string $tool, array $rows, array $filters, ClientChatAccess $access): string
    {
        $range = isset($filters['desde'], $filters['hasta']) ? "Periodo {$filters['desde']} a {$filters['hasta']}.\n" : '';
        if ($rows === []) {
            return $range . match (true) {
                $tool === 'cartera' => 'Saldo acreditable del periodo: $0.00 MXN. No hay movimientos incluidos.',
                $tool === 'stp' && ($filters['modo'] ?? '') === 'estados' => 'Órdenes STP en tu cartera: 0.',
                default => ClientChatQueries::NOT_FOUND,
            };
        }
        if ($tool === 'estado_cartera') {
            $active = (int) $rows[0]['activo'] === 1;
            return $active ? 'Tu cartera está activa. Carteras activas en tu alcance personal: 1.'
                : 'Tu cartera está inactiva. Carteras activas en tu alcance personal: 0.';
        }
        if ($tool === 'mi_cuenta') {
            $company = $access->portal->activeCompany();
            $name = (string) $rows[0]['cartera'];
            $wallet = (int) $rows[0]['cartera_id'];
            return "Estás en la cartera {$name} (#{$wallet}).\n"
                . ($company === null ? 'Tu vista está en Todas mis empresas.' : "Empresa seleccionada: {$company['razon']}.");
        }
        if ($tool === 'cartera') {
            $total = array_sum(array_column($rows, 'saldo_acreditable'));
            $range .= (isset($filters['desde']) ? 'Cambio en el saldo acreditable' : 'Saldo acreditable de tu cartera (periodo de Mi cartera)')
                . ': $' . number_format($total, 2) . " MXN\n";
        }
        if ($tool === 'facturacion_mensual') {
            $range .= "Facturación timbrada por mes y moneda.\n";
        }
        if ($tool === 'facturas' && ($filters['modo'] ?? '') === 'conteo'
            && in_array($filters['tipo'] ?? '', ['pue', 'ppd'], true)) {
            $method = strtoupper($filters['tipo']);
            $count = (int) $rows[0]['cantidad'];
            return $range . "Facturas {$method} en tu cartera: {$count}.";
        }
        if ($tool === 'movimientos' && ($filters['tipo'] ?? '') === 'deposito') {
            $range .= "Depósitos asignados de tu cartera.\n";
        }
        if (count($rows) > 1 && ($tool === 'referencia'
                || ((isset($filters['referencia']) || isset($filters['folio'])) && in_array($tool, ['stp', 'factura', 'pago_factura', 'complementos'], true)))) {
            $range .= "Encontré varias coincidencias. Indica el tipo de registro y su ID.\n";
        }
        if (in_array($tool, ['factura', 'complementos'], true) && count($rows) === 1) {
            $key = $tool === 'factura' ? 'factura_id' : 'complemento_id';
            if (isset($rows[0][$key]) && !empty($rows[0]['uuid'])) {
                $id = (int) $rows[0][$key];
                try {
                    $document = $this->queries->document($tool === 'factura' ? 'factura' : 'complemento', $id, $access->portal);
                    $kind = $tool === 'factura' ? 'invoice' : 'complement';
                    $links = "\n[PDF](?chat=download&tipo={$kind}_pdf&id={$id})";
                    if (trim((string) $document['xml_firmado']) !== '') {
                        $links .= " [XML](?chat=download&tipo={$kind}_xml&id={$id})";
                    }
                } catch (ChatException) {
                    $links = '';
                }
            }
        }
        return $range . implode("\n\n", array_map(self::formatRow(...), $rows)) . ($links ?? '');
    }

    private static function formatRow(array $row): string
    {
        $labels = ['factura_id' => 'ID de factura', 'complemento_id' => 'ID de complemento', 'orden_stp_id' => 'ID de orden STP',
            'movimiento_id' => 'ID de movimiento', 'uuid' => 'UUID', 'estado_sat' => 'Estado en el SAT',
            'estado_portal' => 'Estado en el portal', 'status_banxico' => 'Estado Banxico', 'rfc' => 'RFC'];
        $parts = [];
        foreach ($row as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $label = $labels[$key] ?? ucfirst(str_replace('_', ' ', $key));
            if (is_array($value)) {
                $parts[] = $label . "\n" . implode("\n", array_map(static fn (array $item): string => '• ' . self::formatRow($item), $value));
            } else {
                $parts[] = $label . ': ' . str_replace(['[', ']'], ['(', ')'], (string) $value);
            }
        }
        return implode(' · ', $parts);
    }
}
