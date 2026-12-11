<?php

declare(strict_types=1);

namespace App;

use Throwable;

final class ClientChatIframe
{
    private function __construct(
        public readonly string $url,
        public readonly string $frameOrigin,
        public readonly string $portalOrigin,
        private readonly string $ticketUrl,
        private readonly string $apiKey
    ) {}

    public static function configured(): ?self
    {
        $frame = self::parse(trim(\env_value('S14_CHAT_IFRAME_URL', '')));
        $portal = self::parse(trim(\env_value('S14_CHAT_PORTAL_ORIGIN', '')));
        $apiKey = trim(\env_value('S14_CHAT_IFRAME_API_KEY', ''));
        if ($frame === null || $portal === null || strlen($apiKey) < 32 || preg_match('/[\x00-\x20\x7f]/', $apiKey)
            || !in_array($portal['path'] ?? '', ['', '/'], true) || isset($portal['query'])
            || (isset($frame['query']) && $frame['query'] !== 'chat_iframe=1')) {
            return null;
        }
        $base = $frame['origin'] . ($frame['path'] ?? '/') . '?chat_iframe=1';
        return new self(
            $base . '&origin=' . rawurlencode($portal['origin']),
            $frame['origin'],
            $portal['origin'],
            $base . '&chat_api=ticket',
            $apiKey
        );
    }

    public static function isClient(string $role): bool
    {
        return strtolower(trim($role)) === 'cliente';
    }

    public static function handleTicket(?self $iframe): never
    {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, private, max-age=0');
        header('Vary: Origin, Sec-Fetch-Site');
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
                header('Allow: GET');
                throw new ChatException('Método no permitido.', 405);
            }
            if (($_GET['chat_ticket'] ?? null) !== '1') {
                throw new ChatException('Ruta de autorización no disponible.', 404);
            }
            if (!self::isClient((string) (\current_user()['type'] ?? ''))) {
                throw new ChatException('El chat integrado está disponible para cuentas de cliente.', 403);
            }
            if ($iframe === null || !function_exists('curl_init')) {
                throw new ChatException('El chat integrado aún no está configurado.', 503);
            }
            $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
            $site = (string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
            if (($origin !== '' && $origin !== $iframe->portalOrigin) || !in_array($site, ['', 'same-origin', 'none'], true)) {
                throw new ChatException('El origen de la solicitud no está autorizado.', 403);
            }
            $userId = \current_operator_id();
            session_write_close();
            echo json_encode(['ticket' => $iframe->requestTicket($userId)], JSON_THROW_ON_ERROR);
        } catch (ChatException $error) {
            http_response_code($error->status);
            echo json_encode(['message' => $error->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $error) {
            error_log('Autorización del iframe de chat: ' . $error::class . ' ' . $error->getCode());
            http_response_code(502);
            echo json_encode(['message' => 'No fue posible autorizar el chat.'], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    private function requestTicket(int $userId): string
    {
        $request = curl_init($this->ticketUrl);
        curl_setopt_array($request, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'user_id' => $userId, 'origin' => $this->portalOrigin,
            ], '', '&', PHP_QUERY_RFC3986),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->apiKey,
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
        ]);
        $response = curl_exec($request);
        $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        if ($status === 403) {
            throw new ChatException('Sistema 14 no autorizó a esta cuenta para el chat.', 403);
        }
        $result = $status === 200 && is_string($response) ? json_decode($response, true) : null;
        $ticket = $result['ticket'] ?? null;
        if (!is_string($ticket) || $ticket === '') {
            throw new ChatException('Sistema 14 no pudo emitir el ticket del chat. Intenta nuevamente.', 502);
        }
        return $ticket;
    }

    private static function parse(string $url): ?array
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['fragment'])) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $loopback = in_array($host, ['localhost', '[::1]'], true)
            || (str_starts_with($host, '127.') && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4));
        if ($host === '' || ($scheme !== 'https' && !($scheme === 'http' && $loopback))) {
            return null;
        }
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = $parts['port'] ?? $defaultPort;
        $parts['origin'] = $scheme . '://' . $host . ($port === $defaultPort ? '' : ':' . $port);
        return $parts;
    }
}
