<?php

declare(strict_types=1);

use App\ChatException;
use App\ChatRepository;
use App\ClientChatAccess;
use App\ClientChatQueries;
use App\ClientChatService;
use App\ClientPortalAccess;
use App\DeepSeekChatClient;
use App\LocalComplementStampService;
use App\PdfDocumentService;

function handle_client_chat(mixed $route): never
{
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: private, no-store, max-age=0');
    try {
        if (!ClientPortalAccess::canAccessClientFeatures((string) (current_user()['type'] ?? ''))) {
            throw new ChatException('Tu cuenta no tiene acceso al asistente de cartera.', 403);
        }
        $method = match ($route) {
            'list', 'thread', 'download' => 'GET',
            'new', 'send', 'close', 'review' => 'POST',
            default => throw new ChatException('Operación de chat no disponible.', 404),
        };
        if ($_SERVER['REQUEST_METHOD'] !== $method) {
            header('Allow: ' . $method);
            throw new ChatException('Método no permitido.', 405);
        }
        if ($method === 'POST') {
            try {
                verify_csrf();
            } catch (RuntimeException) {
                throw new ChatException('Tu sesión cambió. Recarga la página para continuar.', 403);
            }
        }
        $user = current_operator_id();
        $company = (int) ($_SESSION['portal_company_id'] ?? 0);
        session_write_close();
        $pdo = db();
        $load = static fn (): ClientChatAccess => ClientChatAccess::load($pdo, $user, $company);
        $access = $load();
        $signature = $access->signature;
        $fresh = static function () use ($load, $signature): ClientChatAccess {
            $fresh = $load();
            if (!hash_equals($signature, $fresh->signature)) {
                throw new ChatException('Tu alcance cambió. Abre una conversación nueva.', 403);
            }
            return $fresh;
        };
        $repository = new ChatRepository($pdo);
        $queries = new ClientChatQueries($pdo);
        if ($route === 'download') {
            client_chat_download($pdo, $queries, $fresh);
        }
        $webhook = client_chat_review_url();
        $data = match ($route) {
            'list' => $repository->conversations($user, $signature, client_chat_number($_GET['offset'] ?? 0, 0))
                + ['revision_disponible' => $webhook !== null],
            'thread' => $repository->thread(client_chat_number($_GET['id'] ?? null), $user,
                $signature, client_chat_number($_GET['antes'] ?? 0, 0)),
            'new' => $repository->withUserLock($user, static fn (): array => [
                'id' => $repository->create($user, $fresh()->signature, client_chat_request_id($_POST['solicitud'] ?? null)),
            ]),
            'send' => (new ClientChatService($repository, $queries, $fresh, (new DeepSeekChatClient())->complete(...)))
                ->send($user, client_chat_number($_POST['id'] ?? null), client_chat_request_id($_POST['solicitud'] ?? null),
                    is_string($_POST['mensaje'] ?? null) ? $_POST['mensaje'] : ''),
            'close' => $repository->withUserLock($user, static function () use ($user, $fresh, $repository): array {
                $id = client_chat_number($_POST['id'] ?? null);
                $scope = $fresh()->signature;
                $repository->close($id, $user, $scope);
                return $repository->thread($id, $user, $scope, 0);
            }),
            'review' => $repository->withUserLock($user, static function () use ($user, $fresh, $repository, $webhook): array {
                if ($webhook === null) {
                    throw new ChatException('El envío a revisión no está disponible.', 404);
                }
                $id = client_chat_number($_POST['id'] ?? null);
                $repository->markForReview($id, $user, $fresh()->signature, static function (int $id) use ($fresh, $webhook): void {
                    $fresh();
                    client_chat_notify_review($webhook, $id);
                });
                return ['revision' => 1];
            }),
        };
        $fresh();
        echo ChatRepository::json(['ok' => true] + $data);
    } catch (ChatException $error) {
        http_response_code($error->status);
        echo ChatRepository::json(['ok' => false, 'message' => $error->getMessage()]);
    } catch (Throwable $error) {
        error_log('Chat portal: ' . $error::class . ' ' . $error->getCode());
        http_response_code(500);
        echo ChatRepository::json(['ok' => false, 'message' => 'No fue posible completar la consulta. Puedes reintentar.']);
    }
    exit;
}

function client_chat_number(mixed $value, int $minimum = 1): int
{
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);
    if ($number === false) {
        throw new ChatException('La solicitud de chat no es válida.');
    }
    return $number;
}

function client_chat_request_id(mixed $value): string
{
    if (!is_string($value) || !preg_match('/^[a-f0-9]{32}$/D', $value)) {
        throw new ChatException('La solicitud de chat no es válida.');
    }
    return $value;
}

function client_chat_review_url(): ?string
{
    $url = trim(env_value('S14_CHAT_REVIEW_WEBHOOK_URL', ''));
    if (!filter_var($url, FILTER_VALIDATE_URL) || !function_exists('curl_init')) {
        return null;
    }
    $urlParts = parse_url($url);
    if (($urlParts['scheme'] ?? '') !== 'https' || isset($urlParts['user']) || isset($urlParts['fragment'])) {
        return null;
    }
    return $url;
}

function client_chat_notify_review(string $url, int $id): void
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => ChatRepository::json(['conversacion_id' => $id]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Chat-Origin: portal-clientes',
            'Idempotency-Key: portal-clientes-conversacion-' . $id],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
    ]);
    $result = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($result === false || $status < 200 || $status >= 300) {
        throw new ChatException('No fue posible enviar la conversación a revisión. Puedes reintentar.', 502);
    }
}

function client_chat_download(PDO $pdo, ClientChatQueries $queries, Closure $fresh): never
{
    $type = $_GET['tipo'] ?? '';
    $kind = match ($type) {
        'invoice_pdf', 'invoice_xml' => 'factura',
        'complement_pdf', 'complement_xml' => 'complemento',
        default => throw new ChatException(ClientChatQueries::NOT_FOUND, 404),
    };
    $id = client_chat_number($_GET['id'] ?? null);
    $access = $fresh()->portal;
    $record = $queries->document($kind, $id, $access);
    if ($type === 'complement_pdf' && trim((string) $record['xml_firmado']) !== '') {
        $queries->assertComplementXml($record['xml_firmado'], $id, $access);
    }
    $pdf = new PdfDocumentService($pdo);
    try {
        $document = match ($type) {
            'invoice_pdf' => $pdf->invoice($id),
            'complement_pdf' => $pdf->complement($id),
            'invoice_xml' => trim((string) $record['xml_firmado']) === ''
                ? throw new RuntimeException('XML vacío')
                : ['bytes' => $record['xml_firmado'], 'filename' => "factura-{$id}.xml"],
            'complement_xml' => (new LocalComplementStampService($pdo, $pdf, complement_storage_root()))->xmlDocument($id),
        };
    } catch (RuntimeException) {
        throw new ChatException(ClientChatQueries::NOT_FOUND, 404);
    }
    $access = $fresh()->portal;
    $queries->document($kind, $id, $access);
    if ($type === 'complement_xml') {
        $queries->assertComplementXml($document['bytes'], $id, $access);
    }
    $extension = str_ends_with($type, '_xml') ? 'xml' : 'pdf';
    header('Content-Type: ' . ($extension === 'xml' ? 'application/xml; charset=UTF-8' : 'application/pdf'));
    header("Content-Disposition: attachment; filename=\"{$kind}-{$id}.{$extension}\"");
    header('Content-Length: ' . strlen($document['bytes']));
    echo $document['bytes'];
    exit;
}
