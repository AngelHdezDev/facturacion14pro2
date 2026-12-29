<?php

declare(strict_types=1);

use App\MovementRepository;
use App\InvoiceRepository;
use App\ClientPortalAccess;
use App\PaymentComplementRepository;
use App\FiscalDocumentService;
use App\GlobalSearchRepository;
use App\PdfDocumentService;
use App\InvoiceEmailService;
use App\ComplementEmailService;
use App\LocalComplementStampService;
use App\XlsxExportService;

const APP_ROOT = __DIR__ . '/..';
const PORTAL_HOME = '?invoice=list';
const PROVIDER_DOCUMENT_OUTDATED_MESSAGE = 'La constancia tiene más de 2 meses de antigüedad. Sube una más reciente.';

function load_env(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('No se encontró el archivo de configuración .env.');
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new RuntimeException('No fue posible leer el archivo de configuración .env.');
    }

    $values = [];
    foreach ($lines as $index => $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
            continue;
        }
        if (str_starts_with($line, 'export ')) {
            $line = ltrim(substr($line, 7));
        }

        $separator = strpos($line, '=');
        if ($separator === false) {
            throw new RuntimeException('La línea ' . ($index + 1) . ' del archivo .env no tiene un formato válido.');
        }
        $key = trim(substr($line, 0, $separator));
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) {
            throw new RuntimeException('La variable de la línea ' . ($index + 1) . ' del archivo .env no es válida.');
        }

        $value = trim(substr($line, $separator + 1));
        if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
            $quote = $value[0];
            if (strlen($value) < 2 || substr($value, -1) !== $quote) {
                throw new RuntimeException('La variable ' . $key . ' tiene comillas sin cerrar en el archivo .env.');
            }
            $value = substr($value, 1, -1);
            $value = str_replace(['\\' . $quote, '\\\\'], [$quote, '\\'], $value);
        }

        $values[$key] ??= $value;
    }
    return $values;
}

function env_value(string $key, ?string $default = null): string
{
    $value = getenv($key);
    if ($value === false && array_key_exists($key, APP_FILE_ENV)) {
        return APP_FILE_ENV[$key];
    }
    if ($value === false) {
        if ($default !== null) {
            return $default;
        }
        throw new RuntimeException("Falta la variable {$key} en el archivo .env.");
    }
    return (string) $value;
}

function portal_base_path(): string
{
    $script = str_replace(chr(92), '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $directory = trim(str_replace(chr(92), '/', dirname($script)), '/.');
    if ($directory === '') {
        return '/';
    }
    return '/' . implode('/', array_map('rawurlencode', explode('/', $directory))) . '/';
}

function complement_storage_root(): string
{
    return env_value('FACTURACION_COMPLEMENT_STORAGE', APP_ROOT . '/storage/fiscal/complements');
}

function provider_document_storage(): App\ProviderDocumentStorage
{
    return new App\ProviderDocumentStorage(APP_ROOT . '/' . App\ProviderDocumentStorage::RELATIVE_ROOT);
}

function provider_document_link(): App\ProviderDocumentLink
{
    $publicUrl = trim(env_value('FACTURACION_PROVIDER_PUBLIC_URL', ''));
    if ($publicUrl === '') {
        $appUrl = trim(env_value('APP_URL', ''));
        $appHost = strtolower((string) parse_url($appUrl, PHP_URL_HOST));
        // El portal general de Sistema 14 no sirve la ruta pública de este proyecto.
        $publicUrl = in_array($appHost, ['sistema14.com', 'www.sistema14.com'], true)
            ? 'https://dev.facturacion14pro.com.10h.io/'
            : $appUrl;
    }
    return new App\ProviderDocumentLink(
        $publicUrl,
        env_value('APP_KEY', ''),
    );
}

/** @return array{id: int, path: string, url: string, webhook_notified: bool, receiver_id: ?int, receiver_updated: bool, validado: ?int, validation_message: ?string} */
function publish_provider_document(array $upload, int $walletId, int $operatorId): array
{
    $storage = provider_document_storage();
    $path = $storage->store($upload, $walletId, $operatorId);
    try {
        $url = provider_document_link()->create($path);
        $pdo = db();
        $columns = $pdo->query("SHOW COLUMNS FROM preingreso_provedores WHERE Field IN ('id_usuario', 'id_usario', 'validado', 'valido')")
            ->fetchAll(PDO::FETCH_COLUMN);
        $userColumn = match (true) {
            in_array('id_usuario', $columns, true) => 'id_usuario',
            in_array('id_usario', $columns, true) => 'id_usario',
            default => throw new RuntimeException('La tabla preingreso_provedores no tiene una columna de usuario.'),
        };
        $storesValidation = in_array('valido', $columns, true);
        $validationColumn = $storesValidation ? ', valido' : '';
        $initialValidation = $storesValidation ? ', NULL' : '';
        $insert = $pdo->prepare("INSERT INTO preingreso_provedores ({$userColumn}, id_cartera, ruta_relativa, procesado{$validationColumn})
            VALUES (:operator, :wallet, :path, 0{$initialValidation})");
        $insert->execute(['operator' => $operatorId, 'wallet' => $walletId, 'path' => $path]);
        $id = (int) $pdo->lastInsertId();
    } catch (Throwable $exception) {
        try {
            $storage->delete($path);
        } catch (Throwable $cleanupError) {
            error_log('Limpieza de documento de proveedor: ' . $cleanupError->getMessage());
        }
        if ($exception instanceof PDOException) {
            error_log('Registro de preingreso de proveedor: ' . $exception->getMessage());
            throw new RuntimeException('No fue posible registrar el documento en preingreso_provedores.', 0, $exception);
        }
        throw $exception;
    }

    $notified = false;
    $registration = null;
    $validated = null;
    $validationMessage = null;
    try {
        $response = (new App\ProviderDocumentWebhook())->notify($url, $walletId);
        $notified = true;
        $validation = $response['validado'] ?? null;
        if ($validation === null && in_array('validado', $columns, true)
            && App\ProviderReceiverRegistration::hasReceiverData($response)) {
            $query = $pdo->prepare('SELECT validado FROM preingreso_provedores WHERE id = :id AND id_cartera = :wallet');
            $query->execute(['id' => $id, 'wallet' => $walletId]);
            $validation = $query->fetch(PDO::FETCH_ASSOC)['validado'] ?? null;
        }
        try {
            match ($validation) {
                0, '0', false => throw new DomainException(PROVIDER_DOCUMENT_OUTDATED_MESSAGE),
                1, '1', true, null => null,
                default => throw new DomainException('El resultado de validación de n8n debe ser 0 o 1.'),
            };
            $registration = (new App\ProviderReceiverRegistration($pdo))->save(
                $response, $id, $walletId, $operatorId, $storesValidation
            );
            $validated = $registration === null ? null : 1;
        } catch (DomainException $exception) {
            if ($storesValidation) {
                $reject = $pdo->prepare('UPDATE preingreso_provedores SET valido = 0 WHERE id = :id AND id_cartera = :wallet');
                $reject->execute(['id' => $id, 'wallet' => $walletId]);
            }
            $validated = 0;
            $validationMessage = $exception->getMessage();
        }
    } catch (Throwable $exception) {
        $step = $notified ? 'Registro de clave corta' : 'Webhook de documento de proveedor';
        error_log($step . ' #' . $id . ': ' . $exception->getMessage());
    }
    return ['id' => $id, 'path' => $path, 'url' => $url, 'webhook_notified' => $notified,
        'receiver_id' => $registration['receiver_id'] ?? null, 'receiver_updated' => $registration['updated'] ?? false,
        'validado' => $validated, 'validation_message' => $validationMessage];
}

define('APP_FILE_ENV', load_env(APP_ROOT . '/.env'));

require_once APP_ROOT . '/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $path = APP_ROOT . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    $sameSite = env_value('SESSION_COOKIE_SAMESITE', 'Lax');
    session_name(env_value('FACTURACION_SESSION_NAME', 'S14FACTURACION'));
    session_set_cookie_params([
        'lifetime' => max(0, (int) env_value('SESSION_LIFETIME', '0')),
        'path' => portal_base_path(),
        'domain' => env_value('SESSION_COOKIE_DOMAIN', ''),
        'secure' => filter_var(env_value('SESSION_SECURE_COOKIE', $https ? 'true' : 'false'), FILTER_VALIDATE_BOOL),
        'httponly' => filter_var(env_value('SESSION_COOKIE_HTTPONLY', 'true'), FILTER_VALIDATE_BOOL),
        'samesite' => in_array($sameSite, ['Lax', 'Strict', 'None'], true) ? $sameSite : 'Lax',
    ]);
    session_start();
}

date_default_timezone_set(env_value('APP_TIMEZONE', 'America/Mexico_City'));

function current_operator_id(): int
{
    $operatorId = (int) ($_SESSION['auth_user']['id'] ?? 0);
    if ($operatorId <= 0) {
        throw new RuntimeException('La sesión autenticada no está disponible.');
    }
    return $operatorId;
}

function current_user(): array
{
    return is_array($_SESSION['auth_user'] ?? null) ? $_SESSION['auth_user'] : [];
}

function app_url(string $path = ''): string
{
    return portal_base_path() . ltrim($path, '/.');
}

function company_asset_url(?string $path): string
{
    $path = trim((string) $path);
    if ($path === '') {
        return '';
    }
    $path = preg_replace('#^https?://[^/]+/#i', '', $path) ?? $path;
    $path = ltrim($path, '/');
    if (str_starts_with($path, 'app/')) {
        $path = substr($path, strlen('app/'));
    }
    if (str_starts_with($path, 'sistema/')) {
        $path = substr($path, strlen('sistema/'));
    }
    $base = rtrim(env_value('COMPANY_ASSET_BASE_URL', 'https://sistema14.com/app'), '/');
    $segments = array_values(array_filter(explode('/', preg_replace('#/+#', '/', $path) ?? $path), 'strlen'));
    return $base . '/' . implode('/', array_map('rawurlencode', $segments));
}

function db(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = require APP_ROOT . '/config/database.php';
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $config['host'],
        $config['port'],
        $config['database'],
        $config['charset']
    );

    $pdo = new PDO($dsn, $config['username'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

function movement_repository(): MovementRepository
{
    static $repository;
    return $repository ??= new MovementRepository(db(), client_portal_access());
}

function client_portal_access(): ?ClientPortalAccess
{
    if (!ClientPortalAccess::canAccessRole((string) (current_user()['type'] ?? ''))) {
        return null;
    }
    static $access;
    return $access ??= ClientPortalAccess::load(db(), current_operator_id(), (int) ($_SESSION['portal_company_id'] ?? 0));
}

function fiscal_portal_access(): ?ClientPortalAccess
{
    $fiscalRoute = isset($_GET['invoice']) || isset($_GET['complement']) || isset($_GET['document'])
        || isset($_GET['invoice_email']) || isset($_GET['complement_email'])
        || isset($_GET['invoice_status']) || isset($_GET['associated_complement_status']);
    if (!$fiscalRoute || !ClientPortalAccess::isTotalInvoiceRole((string) (current_user()['type'] ?? ''))) {
        return client_portal_access();
    }
    static $access;
    return $access ??= ClientPortalAccess::load(db(), current_operator_id(), (int) ($_SESSION['portal_company_id'] ?? 0), true);
}

function invoice_repository(): InvoiceRepository
{
    static $repository;
    return $repository ??= new InvoiceRepository(db(), fiscal_portal_access());
}

function payment_complement_repository(): PaymentComplementRepository
{
    static $repository;
    return $repository ??= new PaymentComplementRepository(db(), fiscal_portal_access());
}

function payment_movement_options(array $movements): array
{
    return array_map(static fn (array $movement): array => [
        'id' => (int) $movement['id'],
        'amount' => round(abs((float) $movement['amount']), 2),
        'label' => payment_movement_label(
            (int) $movement['id'], (string) $movement['tipo_movimiento'], $movement['amount'], $movement['bank_date'] ?? null
        ),
    ], $movements);
}

function payment_movement_label(int $id, string $type, mixed $amount, ?string $bankDate): string
{
    $type = trim($type) ?: 'Movimiento';
    $type = strcasecmp($type, 'Deposito') === 0 ? 'Depósito' : $type;
    $label = '#' . $id . ' · ' . $type . ' · ' . report_value($amount, 'money');
    $date = filter_date_value($bankDate);
    return $date === '' ? $label : $label . ' · ' . display_date($date);
}

function xlsx_export_service(): XlsxExportService
{
    static $service;
    return $service ??= new XlsxExportService();
}

function fiscal_document_service(): FiscalDocumentService
{
    static $service;
    return $service ??= new FiscalDocumentService(db());
}

function pdf_document_service(): PdfDocumentService
{
    static $service;
    return $service ??= new PdfDocumentService(db());
}

function invoice_email_service(): InvoiceEmailService
{
    static $service;
    return $service ??= new InvoiceEmailService(db(), pdf_document_service(), fiscal_portal_access());
}

function complement_email_service(): ComplementEmailService
{
    static $service;
    return $service ??= new ComplementEmailService(
        db(),
        pdf_document_service(),
        complement_storage_root(),
        fiscal_portal_access()
    );
}

function local_complement_stamp_service(): LocalComplementStampService
{
    static $service;
    return $service ??= new LocalComplementStampService(
        db(),
        pdf_document_service(),
        complement_storage_root()
    );
}

function global_search_repository(): GlobalSearchRepository
{
    static $repository;
    return $repository ??= new GlobalSearchRepository(db(), client_portal_access());
}

function auth_service(): App\AuthService
{
    static $service;
    return $service ??= new App\AuthService(db());
}

function auth_rate_limiter(): App\AuthRateLimiter
{
    static $limiter;
    return $limiter ??= new App\AuthRateLimiter(
        env_value('APP_KEY'),
        max(3, (int) env_value('AUTH_MAX_ATTEMPTS', '5')),
        max(60, (int) env_value('AUTH_LOCK_SECONDS', '900')),
    );
}

function webauthn_options_rate_limiter(): App\AuthRateLimiter
{
    static $limiter;
    return $limiter ??= new App\AuthRateLimiter(
        env_value('APP_KEY'),
        max(10, (int) env_value('WEBAUTHN_MAX_OPTIONS_PER_MINUTE', '30')),
        60,
    );
}

function webauthn_config(): array
{
    static $config;
    return $config ??= require APP_ROOT . '/config/webauthn.php';
}

function passkey_repository(): App\PasskeyRepository
{
    static $repository;
    return $repository ??= new App\PasskeyRepository(db());
}

function webauthn_service(): App\WebAuthnService
{
    static $service;
    return $service ??= new App\WebAuthnService(webauthn_config(), passkey_repository());
}

function report_value(mixed $value, string $format = 'text'): string
{
    if ($value === null || $value === '') {
        return '—';
    }

    return match ($format) {
        'money' => '$' . number_format((float) $value, 2),
        'percent' => number_format((float) $value, 2) . '%',
        default => (string) $value,
    };
}

function display_date(mixed $value, bool $includeTime = false): string
{
    $raw = trim((string) $value);
    if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
        return '—';
    }
    try {
        $date = new DateTimeImmutable($raw);
    } catch (Throwable) {
        return $raw;
    }
    $showTime = $includeTime
        && preg_match('/(?:T|\s)(\d{2}):(\d{2})/', $raw, $matches) === 1
        && ($matches[1] !== '00' || $matches[2] !== '00');
    $weekdays = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
    $months = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
    $formatted = sprintf(
        '%s %s de %s del %s',
        $weekdays[(int) $date->format('w')],
        $date->format('d'),
        $months[(int) $date->format('n')],
        $date->format('Y')
    );
    return $showTime ? $formatted . ' · ' . $date->format('H:i') : $formatted;
}

function is_display_date_field(string $field): bool
{
    $field = strtolower(trim($field));
    return $field === 'fecha'
        || str_contains($field, 'fecha_')
        || str_ends_with($field, '_fecha')
        || in_array($field, ['created_at', 'updated_at', 'deleted_at', 'last_used_at', 'ultimo_uso'], true);
}

function display_field_value(string $field, mixed $value, string $format = 'text'): string
{
    if ($format === 'date' || $format === 'datetime' || ($format === 'text' && is_display_date_field($field))) {
        return display_date($value, $format !== 'date');
    }
    return report_value($value, $format);
}

function filter_date_value(mixed $value): string
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return '';
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    return $date instanceof DateTimeImmutable && $date->format('Y-m-d') === $raw ? $raw : '';
}

function filter_date_range(mixed $from, mixed $to): array
{
    $from = filter_date_value($from);
    $to = filter_date_value($to);
    if ($from !== '' && $to !== '' && $from > $to) {
        [$from, $to] = [$to, $from];
    }
    return [$from, $to];
}

function e(mixed $value): string
{
    return htmlspecialchars(App\PortalText::repair((string) $value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(): void
{
    $sent = (string) ($_POST['csrf_token'] ?? '');
    $expectedWasPresent = isset($_SESSION['csrf_token']);
    $expected = csrf_token();
    if (!hash_equals($expected, $sent)) {
        if (function_exists('auth_log_event')) {
            auth_log_event(
                'csrf_invalid',
                'Sesión vencida',
                'El formulario fue rechazado porque el token de seguridad no coincide con la sesión actual.',
                [
                    'expected_token_was_present' => $expectedWasPresent,
                    'submitted_token_was_present' => $sent !== '',
                    'submitted_token_length' => strlen($sent),
                    'form_action' => mb_substr((string) ($_POST['action'] ?? ''), 0, 100),
                    'authenticated_user_was_present' => is_array($_SESSION['auth_user'] ?? null),
                ],
                null,
                (string) ($_POST['email'] ?? ''),
                'csrf'
            );
        }
        throw new RuntimeException('La sesión del formulario venció. Recarga la página e inténtalo otra vez.');
    }
}

function flash(string $type, string $message, ?string $context = null): void
{
    $_SESSION['flash'] = compact('type', 'message', 'context');
}

function take_flash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}

function redirect(string $url): never
{
    if (!preg_match('#^https?://#i', $url)) {
        $url = app_url($url);
    }
    header('Location: ' . $url);
    exit;
}

function csp_nonce(): string
{
    static $nonce;
    return $nonce ??= base64_encode(random_bytes(18));
}

function send_security_headers(?string $chatFrameOrigin = null): void
{
    if (headers_sent()) {
        return;
    }
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), publickey-credentials-get=(self), publickey-credentials-create=(self)');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cache-Control: no-store, private, max-age=0');
    if ((!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
    $framePolicy = $chatFrameOrigin === null ? '' : "; frame-src 'self' " . $chatFrameOrigin;
    header('Content-Security-Policy: default-src \'self\'; base-uri \'self\'; form-action \'self\'; frame-ancestors \'none\'; object-src \'none\'; img-src \'self\' data: https://sistema14.com; style-src \'self\' \'unsafe-inline\'; script-src \'self\' \'nonce-' . csp_nonce() . '\'; connect-src \'self\'' . $framePolicy);
}
