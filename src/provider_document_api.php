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

    $requestMethod = $_SERVER['REQUEST_METHOD'] ?? '';
    $method = $operation === 'delete' ? 'DELETE' : 'GET';
    $methods = $publicDownload ? ['GET', 'HEAD', 'DELETE'] : [$method];
    $checkHeaders = $publicDownload && $requestMethod === 'HEAD';
    if (!in_array($requestMethod, $methods, true)) {
        $allowed = implode(', ', $methods);
        header('Allow: ' . $allowed);
        send_provider_document_json(405, ['ok' => false, 'message' => 'Métodos permitidos: ' . $allowed . '.']);
    }
    $path = $_GET['path'] ?? null;
    if (!is_string($path)) {
        send_provider_document_json(400, ['ok' => false, 'message' => 'Envía la ruta del documento en el parámetro path.']);
    }
    if ($publicDownload) {
        $expires = $_GET['expires'] ?? null;
        if (!$link->hasValidSignature($path, $expires, $_GET['signature'] ?? null)) {
            send_provider_document_json(403, ['ok' => false, 'message' => 'La firma del enlace del documento es inválida.']);
        }
        if ((int) $expires < time()) {
            send_provider_document_json(410, ['ok' => false, 'message' => 'El enlace del documento venció.']);
        }
    }

    try {
        if ($requestMethod === 'DELETE') {
            $deleted = $storage->delete($path);
            if ($publicDownload) {
                http_response_code(204);
                exit;
            }
            if ($deleted) {
                send_provider_document_json(200, ['ok' => true, 'path' => $path]);
            }
        } else {
            $file = $storage->open($path);
            if ($file !== null) {
                $stream = $file['stream'];
                $size = fstat($stream)['size'] ?? null;
                header('Content-Type: ' . $file['mime']);
                header('Content-Disposition: attachment; filename="' . $file['name'] . '"');
                if ($size !== null) {
                    header('Content-Length: ' . $size);
                }
                if (!$checkHeaders) {
                    fpassthru($stream);
                }
                fclose($stream);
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
