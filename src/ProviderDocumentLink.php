<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class ProviderDocumentLink
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $key,
    ) {
    }

    public function create(string $path): string
    {
        $base = parse_url($this->baseUrl);
        if (($base['scheme'] ?? '') !== 'https' || empty($base['host'])
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($base))) {
            throw new RuntimeException('Configura APP_URL o FACTURACION_PROVIDER_PUBLIC_URL con la dirección HTTPS pública del portal.');
        }
        if ($this->key === '') {
            throw new RuntimeException('El portal requiere APP_KEY para firmar enlaces de documentos.');
        }
        $expires = time() + 600;
        return rtrim($this->baseUrl, '/') . '/index.php?' . http_build_query([
            'provider_document' => 'analyze-file',
            'path' => $path,
            'expires' => $expires,
            'signature' => $this->sign($path, $expires),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function isValid(string $path, mixed $expires, mixed $signature): bool
    {
        $expiration = filter_var($expires, FILTER_VALIDATE_INT);
        return $this->key !== '' && $expiration !== false && $expiration >= time()
            && is_string($signature) && hash_equals($this->sign($path, $expiration), $signature);
    }

    private function sign(string $path, int $expires): string
    {
        return hash_hmac('sha256', "provider-document:{$expires}:{$path}", $this->key);
    }
}
