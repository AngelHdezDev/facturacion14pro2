<?php

declare(strict_types=1);

function auth_client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (filter_var(env_value('TRUST_PROXY', 'false'), FILTER_VALIDATE_BOOL)) {
        $forwarded = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
        if (filter_var($forwarded, FILTER_VALIDATE_IP)) {
            $ip = $forwarded;
        }
    }
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'unknown';
}

function auth_user_agent_hash(): string
{
    return hash_hmac('sha256', substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500), env_value('APP_KEY'));
}

function auth_company_cookie_name(int $userId): string
{
    $accountKey = hash_hmac('sha256', 'company-cookie:' . session_name() . ':' . $userId, env_value('APP_KEY'));
    return 'portal_company_' . substr($accountKey, 0, 32);
}

function auth_company_cookie_value(int $userId, int $companyId): string
{
    $signature = hash_hmac('sha256', 'company-choice:' . $userId . ':' . $companyId, env_value('APP_KEY'));
    return $companyId . '.' . $signature;
}

function auth_remembered_company(int $userId): ?int
{
    $value = $_COOKIE[auth_company_cookie_name($userId)] ?? null;
    if (!is_string($value) || !preg_match('/^(\d+)\.[a-f0-9]{64}$/D', $value, $matches)) {
        return null;
    }
    $companyId = filter_var($matches[1], FILTER_VALIDATE_INT);
    return $companyId !== false && hash_equals(auth_company_cookie_value($userId, $companyId), $value)
        ? $companyId : null;
}

function auth_remember_company(int $userId, int $companyId): void
{
    $name = auth_company_cookie_name($userId);
    $value = auth_company_cookie_value($userId, $companyId);
    $options = session_get_cookie_params();
    unset($options['lifetime']);
    $options['expires'] = time() + 365 * 86400;
    if (setcookie($name, $value, $options)) {
        $_COOKIE[$name] = $value;
    }
}

function auth_idle_marker_name(): string
{
    $sessionName = preg_replace('/[^a-zA-Z0-9_]/', '_', session_name()) ?: 's14_session';
    return $sessionName . '_idle';
}

function auth_idle_marker_value(int $timestamp): string
{
    $timestamp = max(1, $timestamp);
    $payload = (string) $timestamp;
    $signature = hash_hmac('sha256', $payload . '|' . auth_user_agent_hash(), env_value('APP_KEY'));
    return $payload . '.' . $signature;
}

function auth_idle_marker_timestamp(): ?int
{
    $marker = (string) ($_COOKIE[auth_idle_marker_name()] ?? '');
    if (!preg_match('/^(\d{1,12})\.([a-f0-9]{64})$/', $marker, $matches)) {
        return null;
    }

    $timestamp = (int) $matches[1];
    if ($timestamp <= 0) {
        return null;
    }
    $expected = hash_hmac('sha256', $matches[1] . '|' . auth_user_agent_hash(), env_value('APP_KEY'));
    return hash_equals($expected, $matches[2]) ? $timestamp : null;
}

function auth_write_idle_marker(int $timestamp): void
{
    if (headers_sent()) {
        return;
    }
    $parameters = session_get_cookie_params();
    $value = auth_idle_marker_value($timestamp);
    setcookie(auth_idle_marker_name(), $value, [
        'expires' => time() + max(86400, (int) env_value('SESSION_ABSOLUTE_SECONDS', '28800')),
        'path' => (string) ($parameters['path'] ?? '/'),
        'domain' => (string) ($parameters['domain'] ?? ''),
        'secure' => (bool) ($parameters['secure'] ?? false),
        'httponly' => true,
        'samesite' => (string) ($parameters['samesite'] ?? 'Lax'),
    ]);
    // Permite que varias validaciones dentro de la misma solicitud utilicen el valor nuevo.
    $_COOKIE[auth_idle_marker_name()] = $value;
}

function auth_clear_idle_marker(): void
{
    $name = auth_idle_marker_name();
    unset($_COOKIE[$name]);
    if (headers_sent()) {
        return;
    }
    $parameters = session_get_cookie_params();
    setcookie($name, '', [
        'expires' => time() - 42000,
        'path' => (string) ($parameters['path'] ?? '/'),
        'domain' => (string) ($parameters['domain'] ?? ''),
        'secure' => (bool) ($parameters['secure'] ?? false),
        'httponly' => true,
        'samesite' => (string) ($parameters['samesite'] ?? 'Lax'),
    ]);
}

function auth_idle_notice_from_marker(?int $now = null): string
{
    $lastActivity = auth_idle_marker_timestamp();
    if ($lastActivity === null) {
        return '';
    }

    $now ??= time();
    $idleSeconds = max(0, $now - $lastActivity);
    $idleLimit = max(300, (int) env_value('SESSION_IDLE_SECONDS', '1800'));
    if ($idleSeconds <= $idleLimit) {
        return '';
    }

    $idleMinutes = max(1, intdiv($idleSeconds, 60));
    return 'Tu sesión terminó después de ' . $idleMinutes
        . ' minuto' . ($idleMinutes === 1 ? '' : 's') . ' de inactividad. Vuelve a ingresar.';
}

function auth_request_id(): string
{
    static $requestId;
    if (is_string($requestId)) {
        return $requestId;
    }
    $provided = trim((string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? ''));
    return $requestId = preg_match('/^[a-zA-Z0-9._:-]{8,100}$/', $provided)
        ? $provided
        : bin2hex(random_bytes(8));
}

function auth_safe_log_context(array $context): array
{
    $safe = [];
    foreach ($context as $key => $value) {
        $key = mb_substr((string) $key, 0, 80);
        if (preg_match('/password|secret|token|challenge|signature|credential|assertion|cookie|client_data|auth_data/i', $key)) {
            $safe[$key] = '[redactado]';
            continue;
        }
        if (is_array($value)) {
            $safe[$key] = auth_safe_log_context($value);
        } elseif (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
            $safe[$key] = $value;
        } else {
            $safe[$key] = mb_substr(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value) ?? '', 0, 1000);
        }
    }
    return $safe;
}

function auth_request_log_context(): array
{
    $sessionId = session_id();
    return [
        'request_id' => auth_request_id(),
        'http_method' => (string) ($_SERVER['REQUEST_METHOD'] ?? 'CLI'),
        'request_uri' => mb_substr((string) ($_SERVER['REQUEST_URI'] ?? ''), 0, 1000),
        'host' => mb_substr((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''), 0, 255),
        'origin_header' => mb_substr((string) ($_SERVER['HTTP_ORIGIN'] ?? ''), 0, 1000),
        'referer' => mb_substr((string) ($_SERVER['HTTP_REFERER'] ?? ''), 0, 1000),
        'https' => (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443',
        'auth_route' => mb_substr((string) ($_GET['auth'] ?? ''), 0, 100),
        'webauthn_route' => mb_substr((string) ($_GET['webauthn'] ?? ''), 0, 100),
        'session_cookie_present' => isset($_COOKIE[session_name()]),
        'session_id_hash' => $sessionId !== ''
            ? substr(hash_hmac('sha256', $sessionId, env_value('APP_KEY')), 0, 24)
            : '',
    ];
}

function auth_log_event(
    string $event,
    string $result,
    string $message,
    array $context = [],
    ?array $user = null,
    string $identifier = '',
    string $method = ''
): void {
    try {
        $user ??= is_array($_SESSION['auth_user'] ?? null) ? $_SESSION['auth_user'] : null;
        $identifier = trim($identifier);
        if ($identifier === '') {
            $identifier = trim((string) ($user['email'] ?? $_SESSION['auth_pending']['email'] ?? ''));
        }
        if ($identifier === '') {
            $identifier = 'sin identificar';
        }
        $identifier = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $identifier) ?? 'sin identificar', 0, 100);
        $event = mb_substr(preg_replace('/[^a-z0-9_.:-]+/i', '_', $event) ?? 'auth_event', 0, 80);
        $method = mb_substr(preg_replace('/[^a-z0-9_.:-]+/i', '_', $method) ?? '', 0, 30);
        $result = in_array($result, ['Correcto', 'Error', 'Bloqueado', 'Sesión vencida'], true) ? $result : 'Error';
        $safeContext = auth_safe_log_context(array_merge(auth_request_log_context(), $context));
        $detailParts = ['Mensaje: ' . mb_substr($message, 0, 2000)];
        foreach ($safeContext as $key => $value) {
            if (is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } elseif (is_bool($value)) {
                $value = $value ? 'sí' : 'no';
            } elseif ($value === null) {
                $value = 'null';
            }
            $detailParts[] = $key . ': ' . (string) $value;
        }
        $payload = json_encode([
            'schema' => 1,
            'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'No disponible'), 0, 1000),
            'event' => $event,
            'method' => $method,
            'message' => mb_substr($message, 0, 2000),
            'detail' => implode(' | ', $detailParts),
            'context' => $safeContext,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $insert = db()->prepare('INSERT INTO logsesiones
            (usuario, agent, ip, hora_i, fecha, hora_f, tipo, activa, tiempo_conexion)
            VALUES (:user, :agent, :ip, :time, :date, NULL, :result, :active, :method)');
        $insert->execute([
            'user' => $identifier,
            'agent' => $payload,
            'ip' => auth_client_ip(),
            'time' => date('H:i:s'),
            'date' => date('Y-m-d'),
            'result' => $result,
            'active' => $result === 'Correcto' ? 'si' : 'no',
            'method' => mb_substr(($method !== '' ? $method . ' · ' : '') . $event, 0, 100),
        ]);
    } catch (Throwable $exception) {
        error_log('No fue posible registrar el evento de autenticación [' . $event . ']: ' . $exception->getMessage());
    }
}

function auth_forget_identity(): void
{
    unset(
        $_SESSION['auth_user'],
        $_SESSION['auth_pending'],
        $_SESSION['usuario_id'],
        $_SESSION['email'],
        $_SESSION['usuario'],
        $_SESSION['tipo_usuario'],
        $_SESSION['id_cliente_14'],
        $_SESSION['nombre'],
        $_SESSION['webauthn_challenges'],
        $_SESSION['portal_company_id']
    );
}

function auth_destroy_session(): void
{
    auth_clear_idle_marker();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $parameters = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $parameters['path'],
            'domain' => $parameters['domain'],
            'secure' => $parameters['secure'],
            'httponly' => $parameters['httponly'],
            'samesite' => $parameters['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
}

function auth_validate_session(): void
{
    $user = $_SESSION['auth_user'] ?? null;
    if (!is_array($user)) {
        return;
    }

    $now = time();
    $idleLimit = max(300, (int) env_value('SESSION_IDLE_SECONDS', '1800'));
    $absoluteLimit = max($idleLimit, (int) env_value('SESSION_ABSOLUTE_SECONDS', '28800'));
    $lastActivity = (int) ($user['last_activity'] ?? 0);
    $idleSeconds = $lastActivity > 0 ? max(0, $now - $lastActivity) : null;
    $idleExpired = $idleSeconds !== null && $idleSeconds > $idleLimit;
    $reasons = [];
    $userId = (int) ($user['id'] ?? 0);
    $sameBrowser = hash_equals((string) ($user['ua_hash'] ?? ''), auth_user_agent_hash());
    if ($userId <= 0) $reasons[] = 'identificador de usuario ausente';
    if (!$sameBrowser) $reasons[] = 'el navegador cambió durante la sesión';
    if ($lastActivity <= 0) $reasons[] = 'última actividad de sesión ausente';
    elseif ($idleExpired) $reasons[] = 'límite de inactividad excedido';
    if ($now - (int) ($user['authenticated_at'] ?? 0) > $absoluteLimit) $reasons[] = 'duración máxima de sesión excedida';
    $invalid = $reasons !== [];

    // Conserva las selecciones que se hicieron antes de que existiera la cookie.
    $sessionCompany = $_SESSION['portal_company_id'] ?? null;
    if ($userId > 0 && $sameBrowser && is_int($sessionCompany) && $sessionCompany >= 0
        && !isset($_COOKIE[auth_company_cookie_name($userId)])) {
        auth_remember_company($userId, $sessionCompany);
    }

    if ($invalid) {
        auth_log_event('session_invalidated', 'Sesión vencida', 'La sesión fue invalidada por seguridad.', [
            'reasons' => $reasons,
            'idle_seconds' => $idleSeconds,
            'idle_limit_seconds' => $idleLimit,
            'session_age_seconds' => $now - (int) ($user['authenticated_at'] ?? 0),
            'absolute_limit_seconds' => $absoluteLimit,
        ], $user, '', (string) ($user['method'] ?? 'session'));
        auth_forget_identity();
        unset($_SESSION['csrf_token']);
        if ($idleExpired) {
            $idleMinutes = max(1, intdiv((int) $idleSeconds, 60));
            $_SESSION['auth_notice'] = 'Tu sesión terminó después de ' . $idleMinutes
                . ' minuto' . ($idleMinutes === 1 ? '' : 's') . ' de inactividad. Vuelve a ingresar.';
        } else {
            $_SESSION['auth_notice'] = 'Tu sesión terminó por seguridad. Vuelve a ingresar.';
        }
        session_regenerate_id(true);
        return;
    }

    $_SESSION['auth_user']['last_activity'] = $now;
    auth_write_idle_marker($now);
    if ($now - (int) ($user['rotated_at'] ?? 0) > 900) {
        // Renovar el identificador protege la sesión sin invalidar formularios
        // que el usuario ya tiene abiertos. El token CSRF sólo cambia al
        // autenticar, cerrar o invalidar completamente la sesión.
        session_regenerate_id(true);
        $_SESSION['auth_user']['rotated_at'] = $now;
    }
}

function auth_establish_session(array $user, string $method): string
{
    if (!App\ClientPortalAccess::canAccessRole((string) ($user['tipo'] ?? ''))) {
        throw new RuntimeException('El portal está disponible para cuentas de cliente y administrador.');
    }

    session_regenerate_id(true);
    $now = time();
    $fullName = trim(implode(' ', array_filter([
        trim((string) ($user['nombre'] ?? '')),
        trim((string) ($user['appat'] ?? '')),
        trim((string) ($user['apmat'] ?? '')),
    ])));
    $_SESSION['auth_user'] = [
        'id' => (int) $user['id'],
        'email' => (string) $user['email'],
        'name' => $fullName !== '' ? $fullName : (string) $user['email'],
        'type' => (string) ($user['tipo'] ?? ''),
        'client_id' => (int) ($user['cliente'] ?? 0),
        'method' => $method,
        'authenticated_at' => $now,
        'last_activity' => $now,
        'rotated_at' => $now,
        'ua_hash' => auth_user_agent_hash(),
    ];

    // Alias de sesión conservados para el código migrado; no implican escrituras en BD.
    $_SESSION['usuario_id'] = (int) $user['id'];
    $_SESSION['email'] = (string) $user['email'];
    $_SESSION['usuario'] = (string) ($user['usuario'] ?? '');
    $_SESSION['tipo_usuario'] = (string) ($user['tipo'] ?? '');
    $_SESSION['id_cliente_14'] = (int) ($user['cliente'] ?? 0);
    $_SESSION['nombre'] = (string) ($user['nombre'] ?? '');
    unset($_SESSION['auth_pending'], $_SESSION['csrf_token']);
    auth_write_idle_marker($now);

    auth_log_event('login_success', 'Correcto', 'Inicio de sesión completado correctamente.', [
        'user_id' => (int) $user['id'],
        'user_type' => (string) ($user['tipo'] ?? ''),
        'two_factor_used' => $method === 'totp',
    ], $user, (string) $user['email'], $method);

    unset($_SESSION['auth_return_to']);
    $_SESSION['portal_company_id'] = auth_remembered_company((int) $user['id']);
    return PORTAL_HOME;
}

function auth_complete(array $user, string $method = 'password'): never
{
    if (!App\ClientPortalAccess::canAccessRole((string) ($user['tipo'] ?? ''))) {
        auth_render_login('password', 'El portal está disponible para cuentas de cliente y administrador.');
    }
    redirect(auth_establish_session($user, $method));
}

function auth_render_login(string $step = 'password', ?string $error = null, string $email = ''): never
{
    http_response_code($error === null ? 200 : 401);
    header('Cache-Control: no-store, max-age=0');
    header('Pragma: no-cache');
    $notice = (string) ($_SESSION['auth_notice'] ?? '');
    if ($notice === '') {
        $notice = auth_idle_notice_from_marker();
    }
    unset($_SESSION['auth_notice']);
    require APP_ROOT . '/login.php';
    exit;
}

function handle_password_change(): never
{
    try {
        verify_csrf();
        $current = $_POST['current_password'] ?? null;
        $new = $_POST['new_password'] ?? null;
        $confirmation = $_POST['confirm_password'] ?? null;
        if (($_POST['action'] ?? '') !== 'change_password'
            || !is_string($current) || !is_string($new) || !is_string($confirmation)) {
            throw new RuntimeException('Completa el formulario de cambio de contraseña.');
        }

        $userId = current_operator_id();
        $identity = 'password-change:' . $userId;
        $limiter = auth_rate_limiter();
        $remaining = $limiter->blockedFor($identity, '');
        if ($remaining > 0) {
            throw new RuntimeException('Demasiados intentos. Espera ' . (int) ceil($remaining / 60) . ' minutos.');
        }
        if (!auth_service()->changePassword($userId, $current, $new, $confirmation)) {
            $limiter->recordFailure($identity, '');
            auth_failure_delay();
            throw new RuntimeException('La contraseña actual no es correcta.');
        }

        $limiter->clear($identity, '');
        if (session_regenerate_id(true)) {
            $_SESSION['auth_user']['rotated_at'] = time();
        }
        unset($_SESSION['csrf_token']);
        flash('success', 'Tu contraseña se actualizó correctamente.');
    } catch (PDOException $exception) {
        error_log('No fue posible guardar el cambio de contraseña. Código: ' . $exception->getCode());
        flash('error', 'No se pudo guardar la contraseña. Inténtalo de nuevo.');
    } catch (RuntimeException $exception) {
        flash('error', $exception->getMessage());
    }
    redirect('?security=password');
}

function auth_failure_delay(): void
{
    usleep(random_int(250_000, 450_000));
}

function handle_authentication(bool $expectJson = false): void
{
    auth_validate_session();
    $authRoute = (string) ($_GET['auth'] ?? '');
    $webauthnRoute = (string) ($_GET['webauthn'] ?? '');

    if (is_array($_SESSION['auth_user'] ?? null)) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $authRoute === 'logout') {
            verify_csrf();
            auth_destroy_session();
            redirect('?auth=login');
        }
        if ($authRoute !== '') {
            redirect(PORTAL_HOME);
        }
        return;
    }

    if ($expectJson) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => false, 'message' => 'Tu sesión terminó. Vuelve a ingresar para continuar.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $authRoute === 'login') {
        try {
            verify_csrf();
        } catch (Throwable) {
            auth_render_login('password', 'La sesión del formulario venció. Recarga e inténtalo de nuevo.');
        }

        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        // La columna `email` funciona como identificador, pero también puede contener
        // cuentas históricas como "usuario@admin" que no son correos RFC válidos.
        $invalidIdentifier = $email === '' || strlen($email) > 254
            || preg_match('/[\x00-\x1F\x7F]/', $email) === 1;
        if ($invalidIdentifier || $password === '' || strlen($password) > 4096) {
            auth_log_event('credentials_rejected', 'Error', 'El formulario de acceso contiene credenciales con formato no válido.', [
                'identifier_present' => $email !== '',
                'identifier_length' => strlen($email),
                'identifier_contains_control_characters' => preg_match('/[\x00-\x1F\x7F]/', $email) === 1,
                'password_present' => $password !== '',
                'password_length' => strlen($password),
            ], null, $email, 'password');
            auth_failure_delay();
            auth_render_login('password', 'El correo o la contraseña no son válidos.', $email);
        }

        $ip = auth_client_ip();
        $limiter = auth_rate_limiter();
        $remaining = $limiter->blockedFor($email, $ip);
        if ($remaining > 0) {
            auth_log_event('login_rate_limited', 'Bloqueado', 'El inicio de sesión fue bloqueado temporalmente por exceso de intentos.', [
                'remaining_seconds' => $remaining,
            ], null, $email, 'password');
            auth_render_login('password', 'Demasiados intentos. Espera ' . max(1, (int) ceil($remaining / 60)) . ' minutos.', $email);
        }

        $user = auth_service()->findByEmail($email);
        if (!$user || !auth_service()->verifyPassword($user, $password)) {
            $limiter->recordFailure($email, $ip);
            auth_log_event('credentials_invalid', 'Error', 'El identificador no existe o la contraseña no coincide.', [
                'account_was_found' => is_array($user),
                'rate_limit_failure_recorded' => true,
            ], null, $email, 'password');
            auth_failure_delay();
            auth_render_login('password', 'El correo o la contraseña no son válidos.', $email);
        }

        if (!App\ClientPortalAccess::canAccessRole((string) ($user['tipo'] ?? ''))) {
            auth_render_login('password', 'El portal está disponible para cuentas de cliente y administrador.');
        }

        if (auth_service()->requiresTwoFactor($user)) {
            session_regenerate_id(true);
            $_SESSION['auth_pending'] = [
                'user_id' => (int) $user['id'],
                'email' => (string) $user['email'],
                'expires_at' => time() + 300,
                'ua_hash' => auth_user_agent_hash(),
            ];
            unset($_SESSION['csrf_token']);
            redirect('?auth=2fa');
        }

        $limiter->clear($email, $ip);
        auth_complete($user, 'password');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $authRoute === '2fa') {
        try {
            verify_csrf();
        } catch (Throwable) {
            auth_render_login('2fa', 'La sesión del formulario venció. Inicia de nuevo.');
        }

        $pending = $_SESSION['auth_pending'] ?? null;
        if (!is_array($pending)
            || (int) ($pending['expires_at'] ?? 0) < time()
            || !hash_equals((string) ($pending['ua_hash'] ?? ''), auth_user_agent_hash())) {
            auth_log_event('two_factor_expired', 'Sesión vencida', 'La verificación en dos pasos ya no es válida.', [
                'pending_session_present' => is_array($pending),
                'expired' => is_array($pending) && (int) ($pending['expires_at'] ?? 0) < time(),
                'browser_matches' => is_array($pending) && hash_equals((string) ($pending['ua_hash'] ?? ''), auth_user_agent_hash()),
            ], null, (string) ($pending['email'] ?? ''), 'totp');
            auth_forget_identity();
            auth_render_login('password', 'La verificación venció. Ingresa de nuevo.');
        }

        $email = (string) ($pending['email'] ?? '');
        $ip = auth_client_ip();
        $limiter = auth_rate_limiter();
        $remaining = $limiter->blockedFor($email, $ip);
        if ($remaining > 0) {
            auth_log_event('two_factor_rate_limited', 'Bloqueado', 'La verificación en dos pasos fue bloqueada temporalmente por exceso de intentos.', [
                'remaining_seconds' => $remaining,
            ], null, $email, 'totp');
            auth_forget_identity();
            auth_render_login('password', 'Demasiados intentos. Espera ' . max(1, (int) ceil($remaining / 60)) . ' minutos.');
        }

        $user = auth_service()->findById((int) $pending['user_id']);
        $code = (string) ($_POST['code'] ?? '');
        $window = max(0, min(3, (int) env_value('TOTP_WINDOW', '3')));
        if (!$user || !auth_service()->requiresTwoFactor($user) || !auth_service()->verifyTotp($user, $code, $window)) {
            $limiter->recordFailure($email, $ip);
            auth_log_event('two_factor_invalid', 'Error', 'El código de verificación en dos pasos no fue válido.', [
                'account_was_found' => is_array($user),
                'two_factor_was_configured' => is_array($user) && auth_service()->requiresTwoFactor($user),
                'code_was_present' => $code !== '',
                'code_length' => strlen($code),
                'code_was_numeric' => ctype_digit($code),
            ], $user ?: null, $email, 'totp');
            auth_failure_delay();
            auth_render_login('2fa', 'El código de verificación no es válido.');
        }

        $limiter->clear($email, $ip);
        auth_complete($user, 'totp');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST'
        && in_array($webauthnRoute, [
            'login-options', 'login-verify', 'register-options', 'register-verify', 'rename', 'delete',
        ], true)) {
        return;
    }

    if ($authRoute === 'login') {
        unset($_SESSION['auth_pending']);
    }
    $pending = $_SESSION['auth_pending'] ?? null;
    if ($authRoute === '2fa' && is_array($pending) && (int) ($pending['expires_at'] ?? 0) >= time()) {
        auth_render_login('2fa');
    }
    auth_render_login('password');
}
