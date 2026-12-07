<?php

declare(strict_types=1);

namespace App;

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
            throw new ProviderAnalysisException('El portal no tiene configurada una URL HTTPS pública para entregar el archivo a n8n.');
        }
        if ($this->key === '') {
            throw new ProviderAnalysisException('El portal no pudo firmar el enlace de descarga. Falta configurar APP_KEY.');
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
