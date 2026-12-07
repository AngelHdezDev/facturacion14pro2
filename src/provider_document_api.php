<?php

declare(strict_types=1);

use App\ProviderDocumentStorage;
use App\ProviderDocumentLink;

function send_provider_document_json(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function handle_provider_document_api(string $operation, ProviderDocumentStorage $storage, ProviderDocumentLink $link): never
{
    header('Cache-Control: private, no-store');
    $publicDownload = $operation === 'public-download';
    if (!$publicDownload) {
        $token = env_value('FACTURACION_PROVIDER_API_TOKEN', '');
        if (strlen($token) < 32) {
            send_provider_document_json(503, ['ok' => false, 'message' => 'La API de documentos aún no está configurada.']);
        }
        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (!preg_match('/^Bearer ([^\s]+)$/iD', $authorization, $matches) || !hash_equals($token, $matches[1])) {
            header('WWW-Authenticate: Bearer');
            send_provider_document_json(401, ['ok' => false, 'message' => 'Token de acceso inválido o ausente.']);
        }
    }

    $method = $operation === 'delete' ? 'DELETE' : 'GET';
    $requestMethod = $_SERVER['REQUEST_METHOD'] ?? '';
    $checkHeaders = $publicDownload && $requestMethod === 'HEAD';
    if ($requestMethod !== $method && !$checkHeaders) {
        header('Allow: ' . ($publicDownload ? 'GET, HEAD' : $method));
        send_provider_document_json(405, ['ok' => false, 'message' => 'Utiliza el método ' . $method . '.']);
    }
    $path = $_GET['path'] ?? null;
    if (!is_string($path)) {
        send_provider_document_json(400, ['ok' => false, 'message' => 'Envía la ruta del documento en el parámetro path.']);
    }
    if ($publicDownload && !$link->isValid($path, $_GET['expires'] ?? null, $_GET['signature'] ?? null)) {
        send_provider_document_json(403, ['ok' => false, 'message' => 'El enlace del documento es inválido o venció.']);
    }

    try {
        if ($operation === 'delete') {
            if ($storage->delete($path)) {
                send_provider_document_json(200, ['ok' => true, 'path' => $path]);
            }
        } else {
            $file = $storage->open($path);
            if ($file !== null) {
                $stream = $file['stream'];
                if ($publicDownload && !$checkHeaders && !flock($stream, LOCK_EX | LOCK_NB)) {
                    fclose($stream);
                    send_provider_document_json(409, ['ok' => false, 'message' => 'El documento ya se está descargando.']);
                }
                $size = fstat($stream)['size'] ?? null;
                header('Content-Type: ' . $file['mime']);
                header('Content-Disposition: attachment; filename="' . $file['name'] . '"');
                if ($size !== null) {
                    header('Content-Length: ' . $size);
                }
                if ($checkHeaders) {
                    fclose($stream);
                    exit;
                }
                if ($publicDownload) {
                    ignore_user_abort(true);
                }
                $written = fpassthru($stream);
                if ($publicDownload) {
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    flush();
                }
                fclose($stream);
                if ($publicDownload && $written !== false && $written === $size && connection_status() === CONNECTION_NORMAL) {
                    try {
                        $storage->delete($path);
                    } catch (RuntimeException $exception) {
                        error_log('Limpieza tras descargar documento de proveedor: ' . $exception->getMessage());
                    }
                }
                exit;
            }
        }

        send_provider_document_json(404, ['ok' => false, 'message' => 'El documento no está en csftemp.']);
    } catch (UnexpectedValueException $exception) {
        send_provider_document_json(400, ['ok' => false, 'message' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        error_log('API de documentos de proveedor: ' . $exception->getMessage());
        send_provider_document_json(500, ['ok' => false, 'message' => 'No fue posible completar la operación del documento.']);
    }
}
