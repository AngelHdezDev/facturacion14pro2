<?php

declare(strict_types=1);

namespace App;

use JsonException;

final class ProviderDocumentAnalyzer
{
    public function analyze(string $fileUrl, int $walletId): array
    {
        @set_time_limit(75);
        if (!function_exists('curl_init')) {
            throw new ProviderAnalysisException('En este servidor falta habilitar la extensión cURL de PHP.');
        }
        $curl = curl_init('https://n8n.srv924237.hstgr.cloud/webhook/analizar-documento');
        if ($curl === false) {
            throw new ProviderAnalysisException('No fue posible preparar la solicitud de análisis.');
        }
        $body = '';
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => ['url' => $fileUrl, 'id_cliente' => (string) $walletId],
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    $length = strlen($chunk);
                    if (strlen($body) + $length > 1024 * 1024) {
                        return 0;
                    }
                    $body .= $chunk;
                    return $length;
                },
            ]);
            if (curl_exec($curl) === false) {
                $error = curl_errno($curl);
                throw new ProviderAnalysisException($error === CURLE_OPERATION_TIMEDOUT
                    ? 'n8n no terminó el análisis dentro de 60 segundos.'
                    : "No se pudo completar la conexión con n8n (cURL {$error}).");
            }
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($status < 200 || $status >= 300) {
                throw new ProviderAnalysisException(match ($status) {
                    404 => 'El webhook de n8n devolvió HTTP 404. Revisa la URL de producción y que el flujo esté activo.',
                    401, 403 => "El webhook de n8n rechazó la solicitud (HTTP {$status}).",
                    default => "El webhook de n8n devolvió HTTP {$status}. Revisa la ejecución del flujo.",
                });
            }
        } finally {
            curl_close($curl);
        }

        try {
            $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            if (is_string($result)) {
                $result = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
            }
        } catch (JsonException $exception) {
            throw new ProviderAnalysisException('El webhook respondió, pero no devolvió JSON válido.', 0, $exception);
        }
        if (!is_array($result) || $result === []) {
            throw new ProviderAnalysisException('El webhook no devolvió datos del proveedor.');
        }
        if (isset($result['message']) && $result['message'] === 'Workflow was started') {
            throw new ProviderAnalysisException('n8n confirmó el inicio del flujo. Configura el webhook para devolver el JSON al terminar el análisis.');
        }
        return $result;
    }
}
