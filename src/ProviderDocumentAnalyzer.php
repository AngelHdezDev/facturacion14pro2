<?php

declare(strict_types=1);

namespace App;

use JsonException;
use RuntimeException;

final class ProviderDocumentAnalyzer
{
    public function analyze(string $fileUrl, int $walletId): array
    {
        @set_time_limit(75);
        $curl = curl_init('https://n8n.srv924237.hstgr.cloud/webhook/analizar-documento');
        if ($curl === false) {
            throw new RuntimeException('No fue posible preparar la solicitud de análisis.');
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
                throw new RuntimeException('No se pudo recibir el análisis de n8n (cURL ' . curl_errno($curl) . ').');
            }
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException('El análisis de n8n devolvió HTTP ' . $status . '.');
            }
        } finally {
            curl_close($curl);
        }

        try {
            $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('El análisis de n8n no devolvió JSON válido.', 0, $exception);
        }
        if (!is_array($result) || $result === []) {
            throw new RuntimeException('El análisis de n8n no devolvió datos del proveedor.');
        }
        return $result;
    }
}
