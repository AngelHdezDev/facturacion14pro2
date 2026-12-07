<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class ProviderDocumentLink
{
    public const VALID_MINUTES = 10;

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
            throw new RuntimeException('El portal necesita una URL HTTPS pública para compartir el archivo.');
        }
        if ($this->key === '') {
            throw new RuntimeException('El portal no pudo firmar el enlace de descarga. Falta configurar APP_KEY.');
        }
        $expires = time() + self::VALID_MINUTES * 60;
        return rtrim($this->baseUrl, '/') . '/index.php?' . http_build_query([
            'provider_document' => 'public-download',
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
        return hash_hmac('sha256', "provider-public-download:{$expires}:{$path}", $this->key);
    }
}
