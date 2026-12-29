<?php

declare(strict_types=1);

$providerOperation = $_GET['provider_document'] ?? '';
$providerUploadApi = $providerOperation === 'upload' && count($_GET) === 1;
$providerAutomationApi = in_array($providerOperation, ['download', 'delete', 'public-download'], true);
$providerInvoiceJson = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json'
    && in_array($_GET['invoice'] ?? '', ['create', 'edit'], true) && ($_POST['action'] ?? '') === 'provider_upload';
$chatTicketRequest = isset($_GET['chat_ticket']);
$jsonRequest = $providerUploadApi || $providerInvoiceJson || $providerAutomationApi || $chatTicketRequest || isset($_GET['chat']) || isset($_GET['invoice_status']) || isset($_GET['associated_complement_status'])
    || (isset($_GET['data']) && (isset($_GET['invoice']) || isset($_GET['complement'])));
if ($jsonRequest) {
    ini_set('display_errors', '0');
}
try {
    require_once __DIR__ . '/src/bootstrap.php';
    require_once __DIR__ . '/src/auth.php';
    require_once __DIR__ . '/src/webauthn.php';
    $chatIframe = App\ClientChatIframe::configured();
    send_security_headers($chatIframe?->frameOrigin);
    if ($providerAutomationApi) {
        require_once __DIR__ . '/src/provider_document_api.php';
        session_write_close();
        handle_provider_document_api($providerOperation, provider_document_storage(), provider_document_link());
    }
    handle_authentication($jsonRequest);
} catch (Throwable $exception) {
    if (!$jsonRequest) {
        throw $exception;
    }
    error_log('Inicio de solicitud JSON: ' . $exception->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'message' => 'El servidor no pudo iniciar la solicitud.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($chatTicketRequest) {
    App\ClientChatIframe::handleTicket($chatIframe);
}
if (isset($_GET['chat'])) {
    require_once APP_ROOT . '/src/client-chat.php';
    handle_client_chat($_GET['chat']);
}
if (isset($_GET['webauthn'])) {
    handle_webauthn_endpoint((string) $_GET['webauthn']);
}

$clientPortal = fiscal_portal_access();
$totalInvoice = $clientPortal?->totalInvoice ?? false;
$role = (string) (current_user()['type'] ?? '');
$hasPortalRole = App\ClientPortalAccess::canAccessClientFeatures($role);
if ($providerUploadApi) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        echo json_encode(['ok' => false, 'message' => 'Utiliza POST para subir el documento.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!$hasPortalRole || $clientPortal === null || $clientPortal->walletId <= 0 || $clientPortal->companies() === []) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Tu cuenta no tiene acceso a la carga de documentos de proveedor.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        verify_csrf();
    } catch (RuntimeException $exception) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        $published = publish_provider_document($_FILES['provider_document'] ?? [], $clientPortal->walletId, current_operator_id());
        http_response_code(201);
        echo json_encode([
            'ok' => true,
            'preingreso_id' => $published['id'],
            'path' => $published['path'],
            'url' => $published['url'],
            'n8n_notificado' => $published['webhook_notified'],
            'clave_corta_id' => $published['receiver_id'],
            'validado' => $published['validado'],
            'message' => $published['validation_message'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } catch (UnexpectedValueException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $exception) {
        error_log('Carga de documento de proveedor: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible guardar el documento de proveedor.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
if ($clientPortal === null) {
    http_response_code(403);
    exit('Tu cuenta no tiene un tipo de usuario asignado.');
}
if ($_GET === [] && $_SERVER['REQUEST_METHOD'] === 'GET') {
    redirect(PORTAL_HOME);
}
$isAdministrator = App\ClientPortalAccess::isAdministratorRole($role);
$hasWallet = $hasPortalRole && $clientPortal->walletId > 0;
$securityView = (string) ($_GET['security'] ?? '');
$securityModule = in_array($securityView, ['passkeys', 'password'], true);
$useChatIframe = $hasWallet && $chatIframe !== null
    && App\ClientChatIframe::isClient((string) (current_user()['type'] ?? ''));
$administratorHome = $isAdministrator && $_SERVER['REQUEST_METHOD'] === 'GET'
    && $_GET === ['invoice' => 'list'];
if (!App\ClientPortalAccess::allowsRoute($_GET, $_SERVER['REQUEST_METHOD'])
    || (!$hasWallet && !$totalInvoice && !$securityModule && !$administratorHome)) {
    http_response_code(403);
    header('Cache-Control: no-store');
    $message = $clientPortal->walletId <= 0
        ? 'Tu usuario no tiene una cartera asignada. Solicita la asignación a un administrador.'
        : 'Tu usuario no tiene acceso a esta operación.';
    if (isset($_GET['data']) || isset($_GET['global_search']) || isset($_GET['invoice_email'])
        || isset($_GET['invoice_status']) || isset($_GET['associated_complement_status']) || isset($_GET['complement_email'])) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'message' => $message], JSON_UNESCAPED_UNICODE);
    } else {
        header('Content-Type: text/plain; charset=UTF-8');
        echo $message;
    }
    exit;
}

$movementCompanyId = null;
$movementPaymentId = null;
$movementDocumentId = null;
if (isset($_GET['movement_company'])) {
    $movementCompanyId = filter_var($_GET['movement_company'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    try {
        if (isset($_GET['payment_id'])) {
            $movementPaymentId = filter_var($_GET['payment_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $linkedDocument = match (true) {
                ($_GET['document'] ?? '') === 'invoice_pdf' || in_array($_GET['invoice'] ?? '', ['list', 'edit'], true) => 'factura',
                ($_GET['complement'] ?? '') === 'detail' => 'complemento',
                default => null,
            };
            $movementDocumentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $clientPortal->selectMovementCompanyForRequest(
                $movementPaymentId ?: 0, $movementCompanyId ?: 0, $linkedDocument, $movementDocumentId
            );
        } else {
            $clientPortal->selectCompanyForRequest($movementCompanyId ?: 0);
        }
    } catch (RuntimeException $exception) {
        http_response_code(403);
        header('Cache-Control: no-store');
        if (isset($_GET['data'])) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
        } else {
            header('Content-Type: text/plain; charset=UTF-8');
            echo $exception->getMessage();
        }
        exit;
    }
}

$companyModule = ($_GET['company_context'] ?? '') === 'select';
if ($companyModule && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verify_csrf();
        $companyId = filter_var($_POST['company_id'] ?? '', FILTER_VALIDATE_INT);
        if ($companyId === false || $companyId < 0) {
            throw new RuntimeException('Selecciona una empresa válida.');
        }
        if ($companyId > 0) {
            $clientPortal->assertCompany($companyId);
        }
        $_SESSION['portal_company_id'] = $companyId;
        auth_remember_company(current_operator_id(), $companyId);
        redirect(PORTAL_HOME);
    } catch (RuntimeException $exception) {
        flash('error', $exception->getMessage());
        redirect('?company_context=select');
    }
}

if (isset($_GET['global_search']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: application/json; charset=UTF-8');
    $query = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 120);
    if (mb_strlen($query) < 2) {
        echo json_encode(['ok' => true, 'query' => $query, 'results' => [
            'payments' => [], 'invoices' => [], 'complements' => [], 'captures' => [],
        ], 'total' => 0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }
    try {
        $results = global_search_repository()->search($query, current_operator_id());
        $total = array_sum(array_map('count', $results));
        echo json_encode(['ok' => true, 'query' => $query, 'results' => App\PortalText::repairValues($results), 'total' => $total],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible completar la búsqueda. Inténtalo nuevamente.'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if (isset($_GET['document']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        current_operator_id();
        $documentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$documentId) {
            throw new RuntimeException('El documento solicitado no es válido.');
        }
        $documentType = (string) $_GET['document'];
        $documentKind = match ($documentType) {
            'invoice_pdf', 'invoice_pre_pdf', 'invoice_xml', 'invoice_pre_xml' => 'factura',
            'complement_pdf', 'complement_xml' => 'complemento',
            default => throw new RuntimeException('Tipo de documento no disponible.'),
        };
        $clientPortal->assertDocument($documentKind, (int) $documentId);
        $document = match ($documentType) {
            'invoice_pdf' => pdf_document_service()->invoice((int) $documentId),
            'invoice_pre_pdf' => pdf_document_service()->invoice((int) $documentId, true),
            'invoice_xml' => invoice_email_service()->xmlDocument((int) $documentId, false),
            'invoice_pre_xml' => invoice_email_service()->xmlDocument((int) $documentId, true),
            'complement_pdf' => pdf_document_service()->complement((int) $documentId),
            'complement_xml' => local_complement_stamp_service()->xmlDocument((int) $documentId),
            default => throw new RuntimeException('Tipo de documento no disponible.'),
        };
        if ($documentType === 'invoice_pdf') {
            header('X-Frame-Options: SAMEORIGIN');
            header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'");
        }
        header('Content-Type: ' . (str_ends_with($documentType, '_xml') ? 'application/xml; charset=UTF-8' : 'application/pdf'));
        $download = str_ends_with($documentType, '_xml') || $documentType === 'invoice_pre_pdf';
        header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $document['filename'] . '"');
        header('Content-Length: ' . strlen($document['bytes']));
        header('Cache-Control: private, no-store');
        echo $document['bytes'];
    } catch (RuntimeException $exception) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Documento fiscal: ' . $exception->getMessage());
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'No fue posible generar el documento solicitado.';
    }
    exit;
}

if (($_GET['invoice_status'] ?? '') === '1' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        verify_csrf();
    } catch (RuntimeException) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'La sesión venció. Recarga la página.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $invoiceId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    try {
        $invoice = $invoiceId ? invoice_repository()->invoiceForSatStatus($invoiceId) : null;
        if ($invoice === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'message' => 'La factura no está disponible en tu cartera y empresa seleccionada.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        session_write_close();
        $cancelled = App\InvoiceRepository::displayStatus($invoice) === 'Cancelado';
        $state = 'Cancelado';
        if (!$cancelled) {
            $state = (new App\InvoiceSatStatus())->lookup($invoice);
            $cancelled = preg_match('/^cancelad[oa](?:\s|$)/iu', $state) === 1;
            if ($cancelled) {
                invoice_repository()->markSatCancellation($invoiceId, $invoice['uuid']);
            }
        }
        echo json_encode(['ok' => true, 'estado' => $state, 'cancelada' => $cancelled], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $exception) {
        error_log('Consulta de estado CFDI #' . $invoiceId . ': ' . $exception->getMessage());
        http_response_code(502);
        echo json_encode(['ok' => false, 'message' => 'No se pudo comprobar el estado en el SAT.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if (($_GET['associated_complement_status'] ?? '') === '1' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    try {
        verify_csrf();
    } catch (RuntimeException) {
        http_response_code(403);
        echo json_encode(['ok' => false]);
        exit;
    }
    $invoiceId = filter_var($_POST['invoice_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $complementId = filter_var($_POST['complement_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    try {
        $complement = $invoiceId && $complementId
            ? invoice_repository()->associatedComplementForSatStatus($invoiceId, $complementId) : null;
        if ($complement === null) {
            http_response_code(404);
            echo json_encode(['ok' => false]);
            exit;
        }
        session_write_close();
        $state = (new App\InvoiceSatStatus())->lookup($complement, paymentComplement: true);
        echo json_encode(['ok' => true, 'vigente' => strcasecmp($state, 'Vigente') === 0]);
    } catch (Throwable $exception) {
        error_log('Consulta SAT del complemento #' . $complementId . ': ' . $exception->getMessage());
        http_response_code(502);
        echo json_encode(['ok' => false]);
    }
    exit;
}

if (isset($_GET['invoice_email']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        verify_csrf();
        $clientPortal->assertDocument('factura', (int) ($_POST['invoice_id'] ?? 0));
        $result = invoice_email_service()->send(
            (int) ($_POST['invoice_id'] ?? 0),
            (string) ($_POST['email'] ?? ''),
            current_operator_id(),
            requireStampedDocument: true,
        );
        $accepted = in_array((string) ($result['status'] ?? ''), ['sent', 'queued', 'scheduled'], true);
        if (!$accepted) http_response_code(422);
        echo json_encode(['ok' => $accepted, 'result' => $result, 'message' => $result['message'] ?? ''],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (RuntimeException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        error_log('Invoice email: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible confirmar el envío. Inténtalo nuevamente.'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if (isset($_GET['complement_email']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        verify_csrf();
        $clientPortal->assertDocument('complemento', (int) ($_POST['complement_id'] ?? 0));
        $result = complement_email_service()->send(
            (int) ($_POST['complement_id'] ?? 0),
            (string) ($_POST['email'] ?? ''),
            current_operator_id()
        );
        $accepted = in_array((string) ($result['status'] ?? ''), ['sent', 'queued', 'scheduled'], true);
        if (!$accepted) http_response_code(422);
        echo json_encode(['ok' => $accepted, 'result' => $result, 'message' => $result['message'] ?? ''],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (RuntimeException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        error_log('Complement email: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible confirmar el envío. Inténtalo nuevamente.'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

$movements = App\ClientPortalAccess::movementModules();
$movementKey = (string) ($_GET['movement'] ?? '');
$movement = $movements[$movementKey] ?? null;
$invoiceView = (string) ($_GET['invoice'] ?? '');
$movementReturnUrl = null;
if (is_string($_GET['return_movement'] ?? null)) {
    parse_str($_GET['return_movement'], $movementReturn);
    unset($movementReturn['capture_movement']);
    if (($movementReturn['movement'] ?? '') === 'asignados'
        && App\ClientPortalAccess::allowsRoute($movementReturn, 'GET')) {
        $movementReturnUrl = '?' . http_build_query($movementReturn);
    }
}
$withMovementReturn = static function (string $route) use ($movementReturnUrl, $movementCompanyId, $movementPaymentId): string {
    $parameters = [];
    if ($movementReturnUrl !== null) {
        $parameters['return_movement'] = substr($movementReturnUrl, 1);
    }
    if ($movementCompanyId !== null) {
        if (str_starts_with($route, '?invoice=list') || str_starts_with($route, '?complement=list')) {
            return $movementReturnUrl ?? '?movement=asignados';
        }
        $parameters['movement_company'] = $movementCompanyId;
        if ($movementPaymentId !== null && !str_contains($route, 'payment_id=')) {
            $parameters['payment_id'] = $movementPaymentId;
        }
    }
    return $parameters === [] ? $route : $route . '&' . http_build_query($parameters);
};
$invoiceModule = in_array($invoiceView, ['list', 'create', 'edit', 'complements', 'provider-upload'], true);
$invoicePendingOnly = $invoiceView === 'list' && ($_GET['pending'] ?? '') === '1';
$invoiceAutomaticOnly = $invoiceView === 'list' && ($_GET['automatic'] ?? '') === '1';
$requestedPaymentMethod = $_GET['payment_method'] ?? '';
$invoicePaymentMethod = in_array($requestedPaymentMethod, ['PPD', 'PUE'], true) ? $requestedPaymentMethod : '';
$invoicePaymentStatusOptions = ['' => 'Todas', 'settled' => 'Liquidadas', 'no_payments' => 'No liquidadas'];
$requestedPaymentStatus = $_GET['payment_status'] ?? '';
$invoicePaymentStatus = !$invoicePendingOnly && is_string($requestedPaymentStatus) && isset($invoicePaymentStatusOptions[$requestedPaymentStatus])
    ? $requestedPaymentStatus : '';
$documentListSearch = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 160) : '';
$documentPageSizes = [25, 50, 100, 500];
$documentPerPage = filter_var($_GET['per_page'] ?? null, FILTER_VALIDATE_INT);
$documentPerPage = in_array($documentPerPage, $documentPageSizes, true) ? $documentPerPage : 25;
$documentRequestedPage = max(1, filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1);
$complementView = (string) ($_GET['complement'] ?? '');
$complementModule = in_array($complementView, ['list', 'create', 'detail'], true);
$canIssueFiscalDocuments = ($hasWallet || $totalInvoice) && ($movementPaymentId !== null || $clientPortal->companies() !== []);
if ($invoiceView === 'provider-upload' && !$canIssueFiscalDocuments) {
    http_response_code(403);
    exit('Tu cuenta no tiene acceso a la carga de documentos de proveedor.');
}
if (!$canIssueFiscalDocuments && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['data'])
    && ($invoiceView === 'create' || $complementView === 'create')) {
    flash('error', 'Tu usuario no tiene empresas emisoras autorizadas.');
    redirect($movementReturnUrl ?? ($invoiceView === 'create' ? '?invoice=list' : '?complement=list'));
}
if ($securityView === 'password' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    handle_password_change();
}
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
if ($movement) {
    require APP_ROOT . '/src/movement-filters.php';
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $movementKey === 'asignados' && ($_GET['export'] ?? '') === 'xlsx') {
    $path = null;
    try {
        $rows = movement_repository()->assignedExportRows(
            $movementSearch, $movementDocumentFilters,
            $movementFrom, $movementTo, $movementDateType, $movementExcludedCompanies
        );
        $headers = [
            'id' => 'ID de movimiento', 'cliente' => 'Cartera', 'client_id' => 'ID de cartera',
            'empresa' => 'Empresa', 'tipo_movimiento' => 'Tipo de movimiento', 'monto' => 'Importe',
            'banco' => 'Banco', 'cuenta' => 'Cuenta bancaria', 'referencia' => 'Referencia bancaria',
            'fecha_banco' => 'Fecha de banco', 'fecha_asignacion' => 'Fecha de asignación', 'fecha_captura' => 'Fecha de captura',
            'asigno' => 'Asignó', '__detalle' => 'Detalle', '__descripcion' => 'Descripción',
            '__descripcion_detallada' => 'Descripción detallada',
        ];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        @set_time_limit(300);
        $path = tempnam(sys_get_temp_dir(), 's14-movimientos-');
        if ($path === false) {
            throw new RuntimeException('No fue posible preparar el archivo de Excel.');
        }
        xlsx_export_service()->write($path, 'Movimientos sin asignar', $headers, $rows, [
            'widths' => ['cliente' => 30, 'empresa' => 32, '__detalle' => 40, '__descripcion' => 45, '__descripcion_detallada' => 65],
            'wrap_text' => true,
        ]);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="movimientos-sin-asignar-' . date('Y-m-d') . '.xlsx"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store, max-age=0');
        readfile($path);
    } catch (Throwable $exception) {
        error_log('Excel movimientos sin asignar: ' . $exception->getMessage());
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'No fue posible generar el archivo de Excel.';
    } finally {
        if (is_string($path)) {
            unlink($path);
        }
    }
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['export'] ?? '') === 'xlsx'
    && (($invoiceModule && $invoiceView === 'list') || ($complementModule && $complementView === 'list'))) {
    try {
        $search = $documentListSearch;
        [$dateFrom, $dateTo] = filter_date_range($_GET['from'] ?? '', $_GET['to'] ?? '');
        $hasInvoicePaymentStatus = $invoiceModule && $invoicePaymentStatus !== '';
        if ($search === '' && $dateFrom === '' && $dateTo === '' && !$hasInvoicePaymentStatus) {
            http_response_code(422);
            header('Content-Type: text/plain; charset=UTF-8');
            echo match (true) {
                $invoicePendingOnly => 'Ingresa una búsqueda o una fecha para exportar las prefacturas.',
                $invoiceModule => 'Ingresa una búsqueda, elige una fecha o selecciona un estado de pago para exportar las facturas.',
                default => 'Ingresa una búsqueda o una fecha para exportar los complementos.',
            };
            exit;
        }
        if ($invoiceModule) {
            $sourceRows = invoice_repository()->exportRows($search, $dateFrom, $dateTo, $invoicePendingOnly, $invoiceAutomaticOnly, $invoicePaymentMethod, $invoicePaymentStatus);
            $headers = [
                'id' => 'ID', 'fecha' => 'Fecha', 'serie' => 'Serie', 'folio' => 'Folio',
                'uuid' => 'UUID', 'empresa' => 'Empresa emisora', 'cliente' => 'Cliente',
                'rfc' => 'RFC receptor', 'receptor' => 'Razón social receptora',
                'metodo_pago' => 'Método de pago', 'forma_pago' => 'Forma de pago',
                'status_pago' => 'Estado del pago', 'total' => 'Total',
                'saldo_pendiente' => 'Saldo pendiente', 'estado_fiscal' => 'Estado fiscal',
                'usuario' => 'Usuario',
            ];
            if ($invoicePendingOnly) {
                unset($headers['saldo_pendiente']);
            }
            $rows = array_map(static fn (array $row): array => [
                'id' => (int) $row['id'], 'fecha' => (string) $row['fecha'],
                'serie' => (string) ($row['serie'] ?? ''), 'folio' => (string) ($row['folio'] ?? ''),
                'uuid' => (string) ($row['uuid'] ?? ''), 'empresa' => (string) ($row['empresa'] ?? ''),
                'cliente' => (string) ($row['cliente'] ?? ''), 'rfc' => (string) ($row['rfc'] ?? ''),
                'receptor' => (string) ($row['receptor'] ?? ''),
                'metodo_pago' => (string) ($row['metodo_pago'] ?? ''),
                'forma_pago' => (string) ($row['forma_pago'] ?? ''),
                'status_pago' => (string) ($row['status_pago'] ?? ''),
                'total' => (float) ($row['total_iva'] ?? 0),
                'saldo_pendiente' => isset($row['saldo_pendiente']) ? (float) $row['saldo_pendiente'] : null,
                'estado_fiscal' => (string) (($row['status'] ?? '') ?: (($row['uuid'] ?? '') !== '' ? 'Timbrada' : (($row['status_error'] ?? '') ?: 'Pendiente'))),
                'usuario' => (string) ($row['usuario'] ?? ''),
            ], $sourceRows);
            $sheet = 'Facturas';
            $fileName = 'facturas-' . date('Y-m-d') . '.xlsx';
        } else {
            $sourceRows = payment_complement_repository()->exportRows($search, $dateFrom, $dateTo);
            $headers = [
                'id' => 'ID', 'fecha_pago' => 'Fecha de pago', 'fecha_timbrado' => 'Fecha de timbrado',
                'serie' => 'Serie', 'folio' => 'Folio', 'folio_interno' => 'Folio interno',
                'uuid' => 'UUID', 'empresa' => 'Empresa emisora', 'cliente' => 'Cliente',
                'rfc' => 'RFC receptor', 'receptor' => 'Razón social receptora',
                'forma_pago' => 'Forma de pago', 'tratamiento' => 'Tratamiento',
                'total' => 'Total', 'facturas' => 'Facturas relacionadas', 'estado' => 'Estado',
            ];
            $rows = array_map(static fn (array $row): array => [
                'id' => (int) $row['id'], 'fecha_pago' => (string) ($row['fecha_pago'] ?? ''),
                'fecha_timbrado' => (string) ($row['fecha_timbrado'] ?? ''),
                'serie' => (string) ($row['serie'] ?? ''), 'folio' => (string) ($row['folio'] ?? ''),
                'folio_interno' => (string) ($row['folio_interno'] ?? ''),
                'uuid' => (string) ($row['uuid'] ?? ''), 'empresa' => (string) ($row['empresa'] ?? ''),
                'cliente' => (string) ($row['cliente'] ?? ''), 'rfc' => (string) ($row['rfc'] ?? ''),
                'receptor' => (string) ($row['receptor'] ?? ''),
                'forma_pago' => (string) ($row['forma_pago'] ?? ''),
                'tratamiento' => (string) (($row['tipo_complemento'] ?? '') ?: 'T'),
                'total' => (float) ($row['total_factura'] ?? 0),
                'facturas' => (int) ($row['facturas_relacionadas'] ?? 0),
                'estado' => (string) (($row['uuid'] ?? '') !== '' ? 'Timbrado' : (($row['status'] ?? '') ?: (($row['status_error'] ?? '') ?: 'Pendiente'))),
            ], $sourceRows);
            $sheet = 'Complementos de pago';
            $fileName = 'complementos-de-pago-' . date('Y-m-d') . '.xlsx';
        }
        $bytes = xlsx_export_service()->create($sheet, $headers, $rows);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Content-Length: ' . strlen($bytes));
        header('Cache-Control: private, no-store, max-age=0');
        echo $bytes;
    } catch (Throwable $exception) {
        error_log('Excel fiscal: ' . $exception->getMessage());
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'No fue posible generar el archivo de Excel.';
    }
    exit;
}
if ($invoiceModule && isset($_GET['data'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    try {
        $data = match ((string) $_GET['data']) {
            'receivers' => invoice_repository()->receivers((int) ($_GET['client'] ?? 0), (int) ($_GET['company'] ?? 0)),
            'concepts' => invoice_repository()->concepts((int) ($_GET['company'] ?? 0)),
            'payments' => payment_movement_options(invoice_repository()->availablePaymentMovements(
                (int) ($_GET['client'] ?? 0), (int) ($_GET['company'] ?? 0)
            )),
            default => throw new RuntimeException('Catálogo de facturación desconocido.'),
        };
        echo json_encode(['ok' => true, 'data' => App\PortalText::repairValues($data)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    } catch (PDOException | JsonException $exception) {
        error_log('Catálogo de facturación: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible consultar el catálogo de facturación.'], JSON_UNESCAPED_UNICODE);
    } catch (RuntimeException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if ($complementModule && isset($_GET['data'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    try {
        $dataType = (string) $_GET['data'];
        $catalogClientId = $totalInvoice ? (int) ($_GET['client'] ?? 0) : $clientPortal->walletId;
        if ($totalInvoice) {
            $clientPortal->assertWallet($catalogClientId);
        }
        $receiverPaymentId = $dataType === 'receivers' ? (int) ($_GET['payment_id'] ?? 0) : 0;
        $receiverPayment = $receiverPaymentId > 0 ? payment_complement_repository()->paymentPrefill($receiverPaymentId) : null;
        if ($totalInvoice && $receiverPayment !== null
            && ($receiverPayment['client_id'] !== $catalogClientId || $receiverPayment['company_id'] !== (int) ($_GET['company_id'] ?? 0))) {
            throw new RuntimeException('El movimiento no pertenece a la cartera y emisora seleccionadas.');
        }
        $data = match ($dataType) {
            'receivers' => payment_complement_repository()->receivers(
                (int) ($_GET['client'] ?? 0),
                (int) ($_GET['company_id'] ?? 0),
                $receiverPayment['movement_amount'] ?? null
            ),
            'invoice' => payment_complement_repository()->invoiceByUuid(
                (string) ($_GET['uuid'] ?? ''),
                (string) ($_GET['lookup_mode'] ?? '') === 'manual' ? (int) ($_GET['company_id'] ?? 0) : 0,
                (int) ($_GET['receiver_id'] ?? 0),
                $totalInvoice ? $catalogClientId : null
            ),
            'pending_invoices' => payment_complement_repository()->pendingInvoicesForReceiver(
                $catalogClientId,
                (int) ($_GET['company_id'] ?? 0),
                (int) ($_GET['receiver_id'] ?? 0),
                (int) ($_GET['payment_id'] ?? 0)
            ),
            'payments' => payment_movement_options(payment_complement_repository()->availablePaymentMovements(
                (int) ($_GET['client'] ?? 0), (int) ($_GET['company_id'] ?? 0)
            )),
            default => throw new RuntimeException('Consulta de complementos desconocida.'),
        };
        echo json_encode(['ok' => true, 'data' => App\PortalText::repairValues($data)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    } catch (RuntimeException $exception) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        error_log('Complement data: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'No fue posible consultar la información de complementos.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $postAction = (string) ($_POST['action'] ?? '');
        $providerFromInvoice = in_array($invoiceView, ['create', 'edit'], true) && $postAction === 'provider_upload';
        if (!$providerFromInvoice && (($invoiceView === 'edit') !== ($postAction === 'invoice_update'))) {
            throw new RuntimeException('Acción de edición no permitida.');
        }
        if ($invoiceView === 'provider-upload' || $providerFromInvoice) {
            if ($postAction !== 'provider_upload' || !$canIssueFiscalDocuments) {
                throw new RuntimeException('Acción de proveedor no permitida.');
            }
            $providerWalletId = $clientPortal->walletId;
            if ($totalInvoice) {
                $providerWalletId = (int) ($_POST['provider_client_id'] ?? 0);
            }
            if ($invoiceView === 'edit') {
                $draft = invoice_repository()->pendingDraft((int) $id);
                $clientPortal->assertCompanyInContext((int) $draft['company_id']);
                $providerWalletId = (int) $draft['client_id'];
            }
            if ($totalInvoice && $invoiceView === 'create' && isset($_GET['payment_id'])) {
                $providerWalletId = invoice_repository()->paymentPrefill((int) $_GET['payment_id'])['client_id'];
            }
            $clientPortal->assertWallet($providerWalletId);
            $published = publish_provider_document($_FILES['provider_document'] ?? [], $providerWalletId, current_operator_id());
            $registered = $published['receiver_id'] !== null;
            $rejected = $published['validado'] === 0;
            $message = match (true) {
                $rejected => $published['validation_message'],
                $registered => 'La clave corta del proveedor ya está disponible en tu cartera.',
                $published['webhook_notified'] => 'La solicitud se envió correctamente. El sistema aún no ha confirmado el registro de la clave corta.',
                default => 'No se pudo confirmar el envío del documento. El preingreso #' . $published['id'] . ' quedó registrado.',
            };
            $noticeType = $rejected ? 'error' : ($registered ? 'success' : 'warning');
            $successTitle = $published['receiver_updated'] ? 'Datos del proveedor actualizados' : 'Proveedor registrado correctamente';
            if ($providerInvoiceJson) {
                $receiverId = $published['receiver_id'];
                $issuerId = !$totalInvoice && $invoiceView === 'create' && $receiverId !== null && (int) ($_POST['provider_company_id'] ?? 0) === 0
                    ? invoice_repository()->compatibleIssuerForReceiver($providerWalletId, $receiverId) : 0;
                header('Content-Type: application/json; charset=UTF-8');
                header('Cache-Control: no-store');
                echo json_encode([
                    'ok' => true, 'type' => $noticeType, 'message' => $registered ? $successTitle : $message,
                    'receiver_id' => $receiverId, 'company_id' => $issuerId,
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            flash($noticeType, $message, 'provider-upload');
            $_SESSION['flash']['provider_company_id'] = (int) ($_POST['provider_company_id'] ?? 0);
            $_SESSION['flash']['provider_client_id'] = $providerWalletId;
            $_SESSION['flash']['provider_receiver_id'] = $published['receiver_id'];
            $_SESSION['flash']['provider_success_title'] = $successTitle;
            $_SESSION['flash']['provider_validado'] = $published['validado'];
            $returnQuery = $invoiceView === 'edit' ? ['invoice' => 'edit', 'id' => (int) $id] : ['invoice' => 'create'];
            if ($providerFromInvoice && isset($_GET['payment_id'])) {
                $returnQuery['payment_id'] = (int) $_GET['payment_id'];
            }
            redirect($withMovementReturn('?' . http_build_query($returnQuery)));
        }
        if ($movementPaymentId !== null) {
            $validMovementAction = match (true) {
                $invoiceView === 'create' => $postAction === 'invoice_create',
                $invoiceView === 'edit' => $postAction === 'invoice_update',
                $invoiceView === 'list' => $postAction === 'invoice_stamp'
                    && (int) ($_POST['id'] ?? 0) === $movementDocumentId,
                $complementView === 'create' => $postAction === 'complement_create'
                    && (int) ($_POST['payment_id'] ?? 0) === $movementPaymentId,
                $complementView === 'detail' => $postAction === 'complement_stamp'
                    && (int) ($_POST['id'] ?? 0) === $movementDocumentId,
                default => false,
            };
            if (!$validMovementAction) {
                throw new RuntimeException('La acción debe corresponder al depósito seleccionado.');
            }
        }
        if ($complementModule) {
            if (in_array($postAction, ['complement_create', 'complement_stamp'], true)) {
                $operatorId = current_operator_id();
                $isNewComplement = $postAction === 'complement_create';
                $stampOnSave = $isNewComplement && ($_POST['stamp_on_save'] ?? '') === '1';
                if ($isNewComplement) {
                    if ($stampOnSave) {
                        $submission = $_POST['stamp_submission'] ?? '';
                        if (!is_string($submission) || preg_match('/^[a-f0-9]{32}$/D', $submission) !== 1) {
                            throw new RuntimeException('Recarga el formulario antes de guardar y timbrar el complemento.');
                        }
                        $previousComplementId = (int) ($_SESSION['complement_stamp_submissions'][$submission] ?? 0);
                        if ($previousComplementId > 0) {
                            redirect($withMovementReturn('?complement=detail&id=' . $previousComplementId));
                        }
                        ignore_user_abort(true);
                    }
                    $complementId = payment_complement_repository()->create($_POST, $movementCompanyId);
                    if (!$stampOnSave) {
                        flash('success', 'Complemento #' . $complementId . ' guardado con sus facturas relacionadas. Quedó pendiente de timbrado.');
                        redirect($withMovementReturn('?complement=detail&id=' . $complementId));
                    }
                    $_SESSION['complement_stamp_submissions'][$submission] = $complementId;
                    $_SESSION['complement_stamp_submissions'] = array_slice($_SESSION['complement_stamp_submissions'], -50, null, true);
                } else {
                    $complementId = (int) ($_POST['id'] ?? 0);
                }
                ignore_user_abort(true);
                @set_time_limit(0);
                try {
                    $clientPortal->assertDocument('complemento', $complementId, true);
                    $stampResult = local_complement_stamp_service()->stamp($complementId, $operatorId);
                } catch (Throwable $stampException) {
                    if (!$stampOnSave) throw $stampException;
                    flash('error', 'El complemento #' . $complementId . ' se guardó, pero no se pudo confirmar el timbrado. '
                        . $stampException->getMessage() . ' Revisa su estado antes de reintentar.');
                    redirect($withMovementReturn('?complement=detail&id=' . $complementId));
                }
                $message = (string) $stampResult['message'];
                try {
                    $emailResult = complement_email_service()->sendToComplementContact($complementId, $operatorId, true, true);
                    $message .= ' ' . ($emailResult['status'] === 'skipped'
                        ? $emailResult['message']
                        : 'Se adjuntaron el PDF y el XML al correo del cliente. ' . $emailResult['message']);
                } catch (Throwable $emailException) {
                    error_log('Complement automatic email #' . $complementId . ': ' . $emailException->getMessage());
                    $message .= ' El complemento quedó timbrado, pero el correo automático no pudo completarse: ' . $emailException->getMessage();
                }
                flash('success', $stampOnSave ? 'Complemento #' . $complementId . ' guardado. ' . $message : $message);
                redirect($withMovementReturn($stampOnSave ? '?complement=detail&id=' . $complementId : '?complement=list'));
            } elseif ($postAction === 'complement_delete') {
                payment_complement_repository()->deletePending((int) ($_POST['id'] ?? 0));
                flash('success', 'Complemento pendiente eliminado junto con sus relaciones.');
                redirect('?complement=list');
            } elseif ($postAction === 'complement_resend') {
                $complementId = (int) ($_POST['id'] ?? 0);
                $clientPortal->assertDocument('complemento', $complementId);
                ignore_user_abort(true);
                @set_time_limit(180);
                $emailResult = complement_email_service()->sendToComplementContact(
                    $complementId, current_operator_id(), true, true
                );
                if (($emailResult['status'] ?? '') === 'skipped') {
                    throw new RuntimeException((string) $emailResult['message']);
                }
                flash('success', 'Se prepararon el PDF y el XML del complemento. ' . ($emailResult['message'] ?? ''));
                redirect('?complement=list');
            } else {
                throw new RuntimeException('Acción de complemento no permitida.');
            }
        } elseif ($invoiceModule) {
            if (in_array($postAction, ['invoice_create', 'invoice_update', 'invoice_stamp'], true)) {
                $operatorId = current_operator_id();
                $isNewInvoice = $postAction === 'invoice_create';
                $isEditingInvoice = $postAction === 'invoice_update';
                $stampOnSave = ($isNewInvoice || $isEditingInvoice) && ($_POST['stamp_on_save'] ?? '') === '1';
                $savedRevision = null;
                if ($isNewInvoice || $isEditingInvoice) {
                    if ($stampOnSave) {
                        $submission = $_POST['stamp_submission'] ?? '';
                        if (!is_string($submission) || preg_match('/^[a-f0-9]{32}$/D', $submission) !== 1) {
                            throw new RuntimeException('Recarga el formulario antes de guardar y timbrar la factura.');
                        }
                        $previousInvoiceId = (int) ($_SESSION['invoice_stamp_submissions'][$submission] ?? 0);
                        if ($previousInvoiceId > 0) {
                            redirect($withMovementReturn('?invoice=list&q=' . $previousInvoiceId));
                        }
                        ignore_user_abort(true);
                    }
                    if ($isEditingInvoice) {
                        $invoiceId = (int) $id;
                        $savedRevision = invoice_repository()->updatePending($invoiceId, $_POST, requireReceiver: $stampOnSave);
                    } else {
                        $sourcePaymentId = $movementPaymentId;
                        if ($sourcePaymentId === null && isset($_GET['payment_id'])) {
                            $sourcePaymentId = filter_var($_GET['payment_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                            if ($sourcePaymentId === false) {
                                throw new RuntimeException('El movimiento seleccionado no es válido.');
                            }
                        }
                        $invoiceId = invoice_repository()->create(
                            $_POST, $operatorId, $movementCompanyId, $sourcePaymentId, requireReceiver: $stampOnSave
                        );
                    }
                    if (!$stampOnSave) {
                        flash('success', $isEditingInvoice
                            ? 'Se guardaron los cambios de la prefactura. Sigue pendiente de timbrado.'
                            : 'Factura #' . $invoiceId . ' guardada con sus conceptos y relaciones. Quedó pendiente de timbrado.');
                        redirect($withMovementReturn('?invoice=list&pending=1'));
                    }
                    $_SESSION['invoice_stamp_submissions'][$submission] = $invoiceId;
                    $_SESSION['invoice_stamp_submissions'] = array_slice($_SESSION['invoice_stamp_submissions'], -50, null, true);
                } else {
                    $invoiceId = (int) ($_POST['id'] ?? 0);
                }
                ignore_user_abort(true);
                @set_time_limit(0);
                try {
                    $clientPortal->assertDocument('factura', $invoiceId, true);
                    $message = fiscal_document_service()->stampInvoice($invoiceId, $operatorId, $savedRevision);
                } catch (Throwable $stampException) {
                    if (!$stampOnSave) throw $stampException;
                    flash('error', 'La factura #' . $invoiceId . ' se guardó, pero no se pudo confirmar el timbrado. '
                        . $stampException->getMessage() . ' Revisa su estado antes de reintentar.');
                    redirect($withMovementReturn('?invoice=list&pending=1&q=' . $invoiceId));
                }
                try {
                    $emailResult = invoice_email_service()->sendToInvoiceContact($invoiceId, $operatorId, true, true);
                    $message .= ' ' . ($emailResult['status'] === 'skipped'
                        ? $emailResult['message']
                        : 'Se prepararon el PDF y el XML para el correo del cliente. ' . $emailResult['message']);
                } catch (Throwable $emailException) {
                    error_log('Invoice automatic email #' . $invoiceId . ': ' . $emailException->getMessage());
                    $message .= ' La factura quedó timbrada, pero el correo automático no pudo completarse: ' . $emailException->getMessage();
                }
                flash('success', $stampOnSave ? 'Factura #' . $invoiceId . ' guardada. ' . $message : $message);
                redirect($withMovementReturn($stampOnSave || $invoicePendingOnly ? '?invoice=list&q=' . $invoiceId : '?invoice=list'));
            } elseif ($postAction === 'invoice_mark_paid' && $invoiceView === 'list') {
                $liquidationWantsJson = ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
                $invoiceId = (int) ($_POST['id'] ?? 0);
                try {
                    if (($_POST['confirm_liquidation'] ?? '') !== 'yes') {
                        throw new RuntimeException('Confirma la liquidación antes de continuar.');
                    }
                    invoice_repository()->markPueAsPaid($invoiceId);
                } catch (RuntimeException $exception) {
                    if (!$liquidationWantsJson) {
                        throw $exception;
                    }
                    $databaseError = $exception instanceof PDOException;
                    if ($databaseError) {
                        error_log('Liquidación de factura #' . $invoiceId . ': ' . $exception->getMessage());
                    }
                    http_response_code($databaseError ? 500 : 422);
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode(['ok' => false, 'message' => $databaseError ? 'No se pudo guardar la liquidación.' : $exception->getMessage()], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                $liquidationMessage = 'La factura #' . $invoiceId . ' quedó marcada como liquidada.';
                $refreshUnsettledList = $invoicePaymentStatus === 'no_payments';
                if ($refreshUnsettledList || !$liquidationWantsJson) {
                    flash('success', $liquidationMessage);
                }
                if ($liquidationWantsJson) {
                    header('Content-Type: application/json; charset=UTF-8');
                    header('Cache-Control: no-store');
                    echo json_encode([
                        'ok' => true, 'pagada_marca' => 1, 'message' => $liquidationMessage,
                        'refresh_unsettled_list' => $refreshUnsettledList,
                    ], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                if ($refreshUnsettledList) {
                    $filters = array_intersect_key($_GET, array_flip(['q', 'from', 'to', 'automatic', 'payment_method', 'per_page', 'page']));
                    redirect('?' . http_build_query(['invoice' => 'list', 'payment_status' => 'no_payments'] + $filters));
                }
                redirect('?invoice=list&q=' . $invoiceId);
            } elseif ($postAction === 'invoice_resend') {
                $invoiceId = (int) ($_POST['id'] ?? 0);
                $clientPortal->assertDocument('factura', $invoiceId);
                ignore_user_abort(true);
                @set_time_limit(180);
                $result = invoice_email_service()->sendToInvoiceContact($invoiceId, current_operator_id(), true, true);
                if (($result['status'] ?? '') === 'skipped') {
                    throw new RuntimeException((string) $result['message']);
                }
                flash('success', 'Se prepararon el PDF y el XML de Sistema 14 para el correo del cliente. ' . ($result['message'] ?? ''));
                redirect('?invoice=list');
            } elseif ($postAction === 'invoice_delete') {
                $selection = $_POST['invoice_ids'] ?? [$_POST['id'] ?? null];
                $count = invoice_repository()->deactivatePending(is_array($selection) ? $selection : []);
                flash('success', $count === 1 ? 'Prefactura eliminada del listado.' : "{$count} prefacturas eliminadas del listado.");
                redirect($invoicePendingOnly ? '?invoice=list&pending=1' : '?invoice=list');
            } else {
                throw new RuntimeException('Acción de facturación no permitida.');
            }
        } else {
            throw new RuntimeException('Acción no disponible.');
        }
    }
} catch (RuntimeException $exception) {
    if ($providerInvoiceJson) {
        $databaseError = $exception instanceof PDOException;
        if ($databaseError) {
            error_log('Carga de constancia desde facturación: ' . $exception->getMessage());
        }
        http_response_code($databaseError ? 500 : 422);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => false, 'message' => $databaseError ? 'No se pudo guardar la constancia.' : $exception->getMessage()], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $providerError = $invoiceView === 'provider-upload'
        || (in_array($invoiceView, ['create', 'edit'], true) && ($_POST['action'] ?? '') === 'provider_upload');
    flash('error', $exception->getMessage(), $providerError ? 'provider-upload' : null);
    if ($providerError && $invoiceView === 'create') {
        $_SESSION['flash']['provider_company_id'] = (int) ($_POST['provider_company_id'] ?? 0);
    }
    $route = $complementModule ? 'complement' : 'invoice';
    $view = $complementModule ? $complementView : $invoiceView;
    $query = [$route => $view ?: 'list'];
    foreach (['id', 'payment_id', 'invoice_id', 'pending'] as $parameter) {
        if (isset($_GET[$parameter])) {
            $query[$parameter] = (int) $_GET[$parameter];
        }
    }
    redirect($withMovementReturn('?' . http_build_query($query)));
}
$flash = take_flash();
$complementPrefill = null;
$complementPaymentPrefill = null;
$invoicePaymentPrefill = null;
$invoiceDraft = null;
if ($invoiceView === 'edit') {
    try {
        $invoiceDraft = invoice_repository()->pendingDraft((int) $id);
    } catch (RuntimeException $exception) {
        flash('error', $exception->getMessage());
        redirect($movementReturnUrl ?? '?invoice=list&pending=1');
    }
}
if ($complementView === 'create' && isset($_GET['invoice_id']) && $movementPaymentId === null) {
    try {
        $sourceInvoiceId = filter_var($_GET['invoice_id'], FILTER_VALIDATE_INT) ?: 0;
        $complementPrefill = payment_complement_repository()->invoiceById($sourceInvoiceId);
        if (!$complementPrefill || (int) $complementPrefill['metodo_pago'] !== 2) {
            throw new RuntimeException('La factura seleccionada no existe o no usa el método PPD.');
        }
        $clientPortal->assertCompany((int) $complementPrefill['company_id']);
        if (trim((string) $complementPrefill['uuid']) === '') {
            throw new RuntimeException('La factura PPD debe estar timbrada antes de crear su complemento de pago.');
        }
        if ((float) $complementPrefill['saldo'] <= 0) {
            throw new RuntimeException('La factura seleccionada ya no tiene saldo pendiente.');
        }
    } catch (RuntimeException $exception) {
        flash('error', $exception->getMessage());
        redirect('?invoice=list');
    }
} elseif ($complementView === 'create' && isset($_GET['payment_id'])) {
    try {
        $sourcePaymentId = filter_var($_GET['payment_id'], FILTER_VALIDATE_INT) ?: 0;
        $complementPaymentPrefill = payment_complement_repository()->paymentPrefill($sourcePaymentId);
    } catch (RuntimeException $exception) {
        flash('error', $exception->getMessage());
        redirect($movementReturnUrl ?? '?movement=asignados');
    }
}
if ($invoiceView === 'create' && isset($_GET['payment_id'])) {
    try {
        $sourcePaymentId = filter_var($_GET['payment_id'], FILTER_VALIDATE_INT) ?: 0;
        $invoicePaymentPrefill = invoice_repository()->paymentPrefill($sourcePaymentId);
    } catch (RuntimeException $exception) {
        flash('error', $exception->getMessage());
        redirect($movementReturnUrl ?? '?movement=asignados');
    }
}
$pageTitle = match (true) {
    $companyModule => 'Seleccionar empresa',
    $securityView === 'password' => 'Cambiar contraseña',
    $securityModule => 'Llaves de acceso',
    $invoiceView === 'create' => 'Crear factura',
    $invoiceView === 'edit' => 'Editar prefactura',
    $invoiceView === 'provider-upload' => 'Agregar proveedor',
    $invoiceView === 'complements' => 'Complementos asociados',
    $invoiceModule => 'Facturas',
    $complementView === 'create' => 'Nuevo complemento de pago',
    $complementView === 'detail' => 'Facturas asociadas al complemento',
    $complementModule => 'Complementos de pago',
    default => $movement['label'] ?? $movements['asignados']['label'],
};
$prefacturaCount = null;
$showNewComplement = ($hasWallet || $totalInvoice) && $complementView === 'list';
if (($hasWallet || $totalInvoice) && $invoiceView === 'create') {
    $navigationPortal = $movementCompanyId === null ? $clientPortal : App\ClientPortalAccess::load(
        db(), current_operator_id(), (int) ($_SESSION['portal_company_id'] ?? 0), $totalInvoice
    );
    $invoiceListRepository = $movementCompanyId === null ? invoice_repository() : new App\InvoiceRepository(db(), $navigationPortal);
    $prefacturaCount = $invoiceListRepository->countPendingStamp('', '', '');
}
$captureMovementId = $movementKey === 'asignados' ? filter_var($_GET['capture_movement'] ?? null, FILTER_VALIDATE_INT) : false;
$captureReturnQuery = $captureMovementId > 0 ? array_intersect_key($_GET, array_flip([
    'movement', 'client', 'q', 'doc_filter', 'movement_type', 'company_exclude', 'from', 'to', 'date_type', 'per_page', 'page',
])) : [];
[$backUrl, $backLabel] = match (true) {
    $companyModule => [app_url(PORTAL_HOME), 'Volver a Facturas'],
    $invoiceView === 'provider-upload' => ['?invoice=create', 'Volver a crear factura'],
    $invoiceView === 'edit' && $movementReturnUrl === null => ['?invoice=list&pending=1', 'Volver'],
    $movementReturnUrl !== null => [$movementReturnUrl, 'Volver a movimientos'],
    $invoiceView === 'create' => ['?invoice=list', 'Volver'],
    $invoiceView === 'complements' => ['?invoice=list', 'Volver a facturas'],
    in_array($complementView, ['create', 'detail'], true) => ['?complement=list', 'Volver'],
    $captureReturnQuery !== [] => ['?' . http_build_query($captureReturnQuery), 'Volver al listado'],
    default => [null, ''],
};
$passkeys = $securityView === 'passkeys' ? passkey_repository()->publicCredentialsForUser(current_operator_id()) : [];
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <base href="<?= e(app_url('/')) ?>">
    <link rel="icon" type="image/png" sizes="32x32" href="assets/favicon-facturacion14.png">
    <link rel="icon" type="image/svg+xml" sizes="any" href="assets/logo-facturacion14.svg">
    <link rel="apple-touch-icon" sizes="180x180" href="assets/apple-touch-icon-facturacion14.png">
    <title><?= e($pageTitle) ?> · <?= $totalInvoice ? 'Total Invoice' : 'Sistema 14' ?></title>
    <!-- theme.css contiene todos los tokens visuales; app.css define componentes. -->
    <link rel="stylesheet" href="assets/theme.css">
    <link rel="stylesheet" href="assets/app.css?v=<?= e(filemtime(APP_ROOT . '/assets/app.css')) ?>">
    <?php if ($hasWallet): ?>
        <link rel="stylesheet" href="assets/client-chat.css?v=<?= e(filemtime(APP_ROOT . '/assets/client-chat.css')) ?>">
    <?php endif; ?>
</head>
<body class="portal-page">
<a class="skip-link" href="#main-content">Saltar al contenido</a>
<?php require APP_ROOT . '/views/portal-header.php'; ?>

<main id="main-content">
    <header class="topbar portal-module-header">
        <div class="topbar-copy">
            <p class="eyebrow"><?php if ($totalInvoice): ?>Total Invoice<?php elseif ($companyModule): ?>Configuración / Empresa actual<?php elseif ($securityModule): ?>Seguridad de la cuenta<?php elseif ($movement): ?>Operación<?php else: ?><?= $invoiceView === 'list' ? 'Facturas / CFDI emitidos' : 'Facturación CFDI' ?><?php endif; ?></p>
            <div class="portal-module-title">
                <h1><?= e($pageTitle) ?></h1>
                <?php if ($backUrl !== null): ?>
                    <a class="button portal-module-back" href="<?= e($backUrl) ?>"><?= e($backLabel) ?></a>
                <?php endif; ?>
            </div>
            <?php if ($securityView === 'passkeys'): ?><p class="topbar-description">Administra los dispositivos que pueden autenticar tu cuenta sin contraseña.</p><?php endif; ?>
        </div>
        <?php if (!$companyModule && $invoiceView !== 'provider-upload'): ?>
            <nav class="topbar-actions portal-module-actions" aria-label="Módulos y acciones">
                <?php $showInvoiceFromMovement = $invoiceView === 'list' && $hasWallet && $canIssueFiscalDocuments && $movementReturnUrl === null; ?>
                <?php if ($invoiceView !== 'list'): ?><a class="button" href="<?= e(app_url(PORTAL_HOME)) ?>">Facturas</a><?php endif; ?>
                <?php if ($securityView === 'password'): ?><a class="button" href="?security=passkeys">Llaves de acceso</a><?php endif; ?>
                <?php if ($prefacturaCount !== null): ?><a class="button" href="?invoice=list&amp;pending=1">Ver prefacturas (<?= number_format($prefacturaCount) ?>)</a><?php endif; ?>
                <?php if ($showInvoiceFromMovement): ?><a class="button" href="?movement=asignados">Documento desde movimiento</a><?php endif; ?>
                <?php if (($hasWallet || $totalInvoice) && $complementView !== 'list'): ?>
                    <a class="button" href="?complement=list">Complementos de pago</a>
                <?php endif; ?>
                <?php if ($movementReturnUrl === null && !$showInvoiceFromMovement && $hasWallet && $movementKey !== 'asignados'): ?>
                    <a class="button" href="?movement=asignados"><?= e($movements['asignados']['label']) ?></a>
                <?php endif; ?>
                <?php if ($invoiceView === 'list'): ?>
                    <a class="button primary" href="?invoice=create">+ Nueva factura</a>
                <?php endif; ?>
                <?php if ($showNewComplement): ?>
                    <a class="button primary" href="?complement=create">+ Nuevo complemento de pago</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    </header>

    <?php if ($hasWallet): ?>
    <div class="global-search-backdrop" data-global-search-backdrop hidden>
        <section class="global-search-dialog" id="global-search-dialog" role="dialog" aria-modal="true" aria-labelledby="global-search-title" aria-describedby="global-search-help">
            <header class="global-search-header">
                <span class="global-search-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg></span>
                <div><h2 id="global-search-title">Búsqueda general</h2><p id="global-search-help">Busca movimientos, facturas y complementos de tu cartera.</p></div>
                <button type="button" class="global-search-close" data-global-search-close aria-label="Cerrar búsqueda"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
            </header>
            <form class="global-search-form" data-global-search-form role="search">
                <label class="sr-only" for="global-search-input">Buscar por ID, descripción, monto, folio, UUID o referencia</label>
                <span class="global-search-input-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg></span>
                <input id="global-search-input" type="search" name="q" minlength="2" maxlength="120" autocomplete="off" spellcheck="false" placeholder="ID, descripción, monto, folio, UUID o referencia…" aria-describedby="global-search-status">
                <kbd>Esc</kbd>
            </form>
            <div class="global-search-status" id="global-search-status" data-global-search-status role="status" aria-live="polite">Escribe al menos 2 caracteres para buscar.</div>
            <div class="global-search-results" data-global-search-results></div>
        </section>
    </div>
    <?php endif; ?>

    <?php if (($flash['context'] ?? null) === 'provider-upload'): ?>
        <?php
        $providerUploadSucceeded = $flash['type'] === 'success';
        $providerNoticeTitle = match (true) {
            ($flash['provider_validado'] ?? null) === 0 => 'Constancia de situación fiscal desactualizada',
            $providerUploadSucceeded => $flash['provider_success_title'] ?? 'Proveedor registrado correctamente',
            $flash['type'] === 'warning' => 'Registro de proveedor pendiente',
            default => 'No se pudo subir el documento',
        };
        ?>
        <div class="provider-upload-notice is-<?= e($flash['type']) ?>">
            <span class="toast-icon" aria-hidden="true"><?= $providerUploadSucceeded ? '✓' : '!' ?></span>
            <div role="<?= $providerUploadSucceeded ? 'status' : 'alert' ?>">
                <strong><?= e($providerNoticeTitle) ?></strong>
                <p><?= e($flash['message']) ?></p>
            </div>
            <button type="button" class="provider-notice-close" data-provider-notice-close aria-label="Cerrar aviso">×</button>
        </div>
    <?php endif; ?>

    <?php if ($companyModule): ?>
        <?php require APP_ROOT . '/views/seleccionar-empresa.php'; ?>
    <?php elseif ($securityView === 'password'): ?>
        <?php require APP_ROOT . '/views/cambiar-contrasena.php'; ?>
    <?php elseif ($securityView === 'passkeys'): ?>
        <div class="passkey-shell">
            <?php require APP_ROOT . '/views/passkeys.php'; ?>
            <section class="passkey-hero" aria-labelledby="security-password-heading">
                <div class="passkey-hero-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 5v2"/></svg>
                </div>
                <div>
                    <h2 id="security-password-heading">Contraseña de la cuenta</h2>
                    <p>Necesitas tu contraseña actual para cambiarla.</p>
                </div>
                <a class="button primary" href="?security=password">Cambiar contraseña</a>
            </section>
        </div>
    <?php elseif ($complementModule): ?>
        <?php require APP_ROOT . '/views/complementos.php'; ?>
    <?php elseif ($invoiceModule): ?>
        <?php if (!$hasWallet && !$totalInvoice): ?>
            <section class="report-intro"><p>Tu cuenta tiene acceso al portal. Para consultar registros necesita una cartera y empresas relacionadas.</p></section>
        <?php else: ?>
            <?php if ($isAdministrator && !$canIssueFiscalDocuments): ?>
                <section class="report-intro"><p>Tu cuenta aún no tiene empresas relacionadas. Los registros aparecerán cuando se asignen.</p></section>
            <?php endif; ?>
            <?php require APP_ROOT . '/views/facturas.php'; ?>
        <?php endif; ?>
    <?php elseif ($movement): ?>
        <?php require APP_ROOT . '/views/movimientos.php'; ?>
    <?php endif; ?>
</main>

<div class="glass-modal-backdrop" id="confirmationModal" hidden>
    <section class="glass-modal" role="dialog" aria-modal="true" aria-labelledby="confirmationTitle" aria-describedby="confirmationMessage">
        <div class="glass-modal-icon">?</div>
        <div class="glass-modal-copy">
            <p class="eyebrow">Confirmación requerida</p>
            <h2 id="confirmationTitle">Confirmar operación</h2>
            <p id="confirmationMessage"></p>
        </div>
        <div class="commission-preview" id="confirmationDetails" hidden></div>
        <div class="glass-modal-actions">
            <button type="button" class="button" id="confirmationCancel">Cancelar</button>
            <button type="button" class="button primary" id="confirmationAccept">Confirmar</button>
        </div>
    </section>
</div>

<div class="system-loader" id="systemLoader" role="status" aria-live="polite" aria-busy="true" hidden>
    <div class="system-loader-card">
        <span class="system-loader-emblem" aria-hidden="true"><img src="assets/logo-facturacion14.svg" alt=""></span>
        <div class="system-loader-copy"><strong id="systemLoaderTitle">Cargando módulo</strong><p id="systemLoaderMessage">Preparando la información solicitada…</p></div>
        <span class="system-loader-progress" aria-hidden="true"></span>
    </div>
</div>

<div class="record-context-menu" id="recordContextMenu" role="menu" aria-label="Acciones del registro" hidden></div>

<div class="glass-modal-backdrop invoice-email-modal" id="invoiceEmailModal" hidden>
    <section class="glass-modal invoice-email-dialog" role="dialog" aria-modal="true" aria-labelledby="invoiceEmailTitle" aria-describedby="invoiceEmailDescription">
        <div class="glass-modal-icon invoice-email-icon" aria-hidden="true">@</div>
        <div class="glass-modal-copy">
            <p class="eyebrow">Mailchimp Transactional</p>
            <h2 id="invoiceEmailTitle">Enviar PDF y XML por correo</h2>
            <p id="invoiceEmailDescription">El correo incluye el PDF y el XML timbrado de la factura.</p>
        </div>
        <form id="invoiceEmailForm" class="invoice-email-form" data-endpoint="?invoice_email=1">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="invoice_id" id="invoiceEmailInvoiceId" value="">
            <div class="invoice-email-document"><span>Factura seleccionada</span><strong id="invoiceEmailFolio">—</strong></div>
            <label class="field"><span>Correo destinatario *</span><input type="email" name="email" id="invoiceEmailRecipient" maxlength="100" autocomplete="email" placeholder="cliente@empresa.com" required></label>
            <div class="invoice-email-sender"><span>Remitente</span><strong>no-reply@sistema14.org</strong></div>
            <div class="invoice-email-result" id="invoiceEmailResult" role="status" aria-live="polite" hidden></div>
            <div class="glass-modal-actions">
                <button type="button" class="button" id="invoiceEmailCancel">Cancelar</button>
                <button type="submit" class="button primary" id="invoiceEmailSend"><span>Enviar factura</span></button>
            </div>
        </form>
    </section>
</div>

<div class="glass-modal-backdrop invoice-email-modal" id="complementEmailModal" hidden>
    <section class="glass-modal invoice-email-dialog" role="dialog" aria-modal="true" aria-labelledby="complementEmailTitle" aria-describedby="complementEmailDescription">
        <div class="glass-modal-icon invoice-email-icon" aria-hidden="true">@</div>
        <div class="glass-modal-copy">
            <p class="eyebrow">Mailchimp Transactional</p>
            <h2 id="complementEmailTitle">Enviar complemento por correo</h2>
            <p id="complementEmailDescription">Se adjuntarán el PDF generado por Sistema 14 y el XML timbrado.</p>
        </div>
        <form id="complementEmailForm" class="invoice-email-form" data-endpoint="?complement_email=1">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="complement_id" id="complementEmailComplementId" value="">
            <div class="invoice-email-document"><span>Complemento seleccionado</span><strong id="complementEmailFolio">—</strong></div>
            <label class="field"><span>Correo destinatario *</span><input type="email" name="email" id="complementEmailRecipient" maxlength="100" autocomplete="email" placeholder="destinatario@empresa.com" required></label>
            <div class="invoice-email-sender"><span>Remitente</span><strong>no-reply@sistema14.org</strong></div>
            <div class="invoice-email-result" id="complementEmailResult" role="status" aria-live="polite" hidden></div>
            <div class="glass-modal-actions">
                <button type="button" class="button" id="complementEmailCancel">Cancelar</button>
                <button type="submit" class="button primary" id="complementEmailSend"><span>Enviar complemento</span></button>
            </div>
        </form>
    </section>
</div>
<div class="toast-stack" aria-live="polite" aria-relevant="additions">
<?php if ($flash && ($flash['context'] ?? null) !== 'provider-upload'): ?>
    <?php
    [$toastTitle, $toastIcon] = match ($flash['type']) {
        'success' => ['Operación completada', '✓'],
        'warning' => ['Aviso', '!'],
        default => ['No se pudo completar', '!'],
    };
    ?>
    <div class="glass-toast <?= e($flash['type']) ?>">
        <span class="toast-icon" aria-hidden="true"><?= $toastIcon ?></span>
        <div><strong><?= e($toastTitle) ?></strong><p><?= e($flash['message']) ?></p></div>
        <button type="button" class="toast-close" aria-label="Cerrar notificación">×</button>
    </div>
<?php endif; ?>
</div>
<script src="assets/date-display.js"></script>
<script src="assets/ui-motion.js"></script>
<script src="assets/movement-highlights.js"></script>
<script src="assets/global-search.js"></script>
<script src="assets/searchable-select.js?v=<?= e(filemtime(APP_ROOT . '/assets/searchable-select.js')) ?>"></script>
<?php if ($invoiceView === 'list' && !$invoicePendingOnly): ?>
    <script src="assets/sweetalert2/sweetalert2.all.min.js?v=11.26.26"></script>
<?php endif; ?>
<script src="assets/portal.js?v=<?= e(filemtime(APP_ROOT . '/assets/portal.js')) ?>"></script>
<?php if (in_array($invoiceView, ['list', 'complements'], true)): ?>
    <script src="assets/invoice-list.js?v=<?= e(filemtime(APP_ROOT . '/assets/invoice-list.js')) ?>"></script>
<?php endif; ?>
<?php if ($securityView === 'passkeys'): ?><script src="assets/passkeys.js"></script><?php endif; ?>
<?php if ($hasWallet): ?>
    <?php require APP_ROOT . '/views/client-chat.php'; ?>
    <?php $chatScript = $useChatIframe ? 'assets/client-chat-iframe.js' : 'assets/client-chat.js'; ?>
    <script src="<?= e($chatScript) ?>?v=<?= e(filemtime(APP_ROOT . '/' . $chatScript)) ?>"></script>
<?php endif; ?>
</body>
</html>
