<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class ProviderDocumentWebhook
{
    public function notify(string $url, int $walletId): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('La conexión con n8n requiere la extensión cURL de PHP.');
        }
        @set_time_limit(75);
        $request = curl_init('https://n8n.srv924237.hstgr.cloud/webhook/analizar-documento');
        if ($request === false) {
            throw new RuntimeException('No se pudo preparar la solicitud a n8n.');
        }
        $body = '';
        $responseTooLarge = false;
        try {
            curl_setopt_array($request, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => ['url' => $url, 'id_cliente' => (string) $walletId],
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$responseTooLarge): int {
                    if (strlen($body) + strlen($chunk) > 65536) {
                        $responseTooLarge = true;
                    }
                    if (!$responseTooLarge) {
                        $body .= $chunk;
                    }
                    return strlen($chunk);
                },
            ]);
            if (curl_exec($request) === false) {
                throw new RuntimeException('No se pudo confirmar la solicitud a n8n. Error de cURL ' . curl_errno($request) . '.');
            }
            $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException('n8n respondió con HTTP ' . $status . '.');
            }
        } finally {
            curl_close($request);
        }
        if ($responseTooLarge) {
            return [];
        }
        $response = json_decode($body, true);
        if (is_array($response) && array_is_list($response) && count($response) === 1) {
            $response = $response[0];
        }
        return is_array($response) ? $response : [];
    }
}
