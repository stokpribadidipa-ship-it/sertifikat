<?php

declare(strict_types=1);

$https = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off';
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_trans_sid', '0');
session_set_cookie_params([
    'httponly' => true,
    'secure' => $https,
    'samesite' => 'Lax',
    'path' => '/',
]);
session_start();

require_once __DIR__ . '/../config/database.php';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
$logDirectory = dirname(__DIR__) . '/storage/logs';
if (!is_dir($logDirectory) && !mkdir($logDirectory, 0750, true) && !is_dir($logDirectory)) {
    error_log('Unable to create the application log directory.');
} elseif (is_writable($logDirectory)) {
    ini_set('error_log', $logDirectory . '/app.log');
} else {
    error_log('The application log directory is not writable.');
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function app_log(string $level, string $message, array $context = []): void
{
    $entry = [
        'timestamp' => date(DATE_ATOM),
        'level' => $level,
        'message' => $message,
        'context' => $context,
    ];
    $encoded = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    error_log($encoded !== false ? $encoded : $message);
}

function log_exception(string $message, Throwable $exception): void
{
    app_log('error', $message, [
        'exception' => get_class($exception),
        'detail' => $exception->getMessage(),
        'file' => $exception->getFile(),
        'line' => $exception->getLine(),
    ]);
}

function render_http_error_page(int $status, string $title, string $message): never
{
    $GLOBALS['app_error_page_rendered'] = true;
    http_response_code($status);
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . e($title) . ' - EVENT SCHOOL</title>';
    echo '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">';
    echo '<link href="' . e(base_url('assets/css/app.css')) . '" rel="stylesheet"></head>';
    echo '<body class="app-body"><main class="container py-5"><div class="card border-0 shadow-sm mx-auto" style="max-width: 38rem">';
    echo '<div class="card-body p-4 p-md-5 text-center"><div class="display-5 fw-bold text-success mb-3">' . $status . '</div>';
    echo '<h1 class="h3">' . e($title) . '</h1><p class="text-secondary">' . e($message) . '</p>';
    echo '<a class="btn btn-primary" href="' . e(base_url()) . '">Kembali ke EVENT SCHOOL</a></div></div></main></body></html>';
    exit;
}

set_exception_handler(static function (Throwable $exception): void {
    log_exception('Unhandled application exception', $exception);
    render_http_error_page(500, 'Terjadi kesalahan', 'Aplikasi sedang mengalami kendala. Silakan coba kembali nanti.');
});

register_shutdown_function(static function (): void {
    if (!empty($GLOBALS['app_error_page_rendered'])) {
        return;
    }

    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        app_log('critical', 'Fatal PHP error', [
            'message' => $error['message'],
            'file' => $error['file'],
            'line' => $error['line'],
        ]);
        if (!headers_sent()) {
            render_http_error_page(500, 'Terjadi kesalahan', 'Aplikasi sedang mengalami kendala. Silakan coba kembali nanti.');
        }
    }
});

function base_url(string $path = ''): string
{
    static $base = null;

    if ($base === null) {
        $projectRoot = realpath(dirname(__DIR__));
        $documentRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $base = '';

        if ($projectRoot !== false && $documentRoot !== false) {
            $projectRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');
            $documentRoot = rtrim(str_replace('\\', '/', $documentRoot), '/');
            if (stripos($projectRoot, $documentRoot . '/') === 0) {
                $relative = substr($projectRoot, strlen($documentRoot) + 1);
                $base = '/' . trim($relative, '/');
            }
        }

        if ($base === '') {
            $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/'));
            $parts = explode('/', trim($script, '/'));
            if (isset($parts[0]) && in_array($parts[0], ['admin', 'auth', 'peserta'], true)) {
                $base = '';
            } elseif (count($parts) > 1) {
                $base = '/' . $parts[0];
            }
        }
    }

    return rtrim($base, '/') . '/' . ltrim($path, '/');
}

function redirect(string $path): never
{
    if (str_starts_with($path, '//') || parse_url($path, PHP_URL_SCHEME) !== null || parse_url($path, PHP_URL_HOST) !== null) {
        $path = '/';
    }

    if (str_starts_with($path, '/')) {
        $base = rtrim(base_url(), '/');
        if ($base !== '' && !str_starts_with($path, $base . '/')) {
            $path = $base . $path;
        }
    }
    header('Location: ' . $path);
    exit;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        app_log('warning', 'Invalid CSRF token rejected', [
            'path' => (string) ($_SERVER['REQUEST_URI'] ?? ''),
            'role' => (string) ($_SESSION['auth']['type'] ?? 'guest'),
        ]);
        render_http_error_page(419, 'Sesi formulir tidak valid', 'Muat ulang halaman lalu kirim formulir kembali.');
    }
}

function flash(string $key): ?string
{
    $message = $_SESSION[$key] ?? null;
    unset($_SESSION[$key]);
    return is_string($message) ? $message : null;
}

function is_logged_in(): bool
{
    return isset($_SESSION['auth'], $_SESSION['auth']['type'], $_SESSION['auth']['id']);
}

function require_login(): void
{
    if (!is_logged_in()) {
        app_log('warning', 'Authentication required', [
            'path' => (string) ($_SERVER['REQUEST_URI'] ?? ''),
        ]);
        redirect('/auth/login.php');
    }

    $accountType = (string) $_SESSION['auth']['type'];
    if (!in_array($accountType, ['admin', 'participant'], true)) {
        logout();
        redirect('/auth/login.php');
    }

    $table = $accountType === 'admin' ? 'admins' : 'participants';
    $stmt = database()->prepare(
        'SELECT id FROM ' . $table . ' WHERE id = :id AND account_status = :account_status LIMIT 1'
    );
    $stmt->execute([
        'id' => (int) $_SESSION['auth']['id'],
        'account_status' => 'active',
    ]);
    if (!$stmt->fetchColumn()) {
        app_log('warning', 'Inactive or missing account session rejected', [
            'path' => (string) ($_SERVER['REQUEST_URI'] ?? ''),
            'role' => $accountType,
        ]);
        logout();
        redirect('/auth/login.php');
    }
}

function require_admin(): void
{
    require_login();
    if ($_SESSION['auth']['type'] !== 'admin') {
        app_log('warning', 'Admin access denied', [
            'path' => (string) ($_SERVER['REQUEST_URI'] ?? ''),
            'role' => (string) $_SESSION['auth']['type'],
        ]);
        render_http_error_page(403, 'Akses ditolak', 'Halaman ini hanya dapat dibuka oleh Admin.');
    }
}

function require_participant(): void
{
    require_login();
    if ($_SESSION['auth']['type'] !== 'participant') {
        app_log('warning', 'Participant access denied', [
            'path' => (string) ($_SERVER['REQUEST_URI'] ?? ''),
            'role' => (string) $_SESSION['auth']['type'],
        ]);
        render_http_error_page(403, 'Akses ditolak', 'Halaman ini hanya dapat dibuka oleh Peserta.');
    }
}

function login_session(string $type, int $id, string $name): void
{
    if (!in_array($type, ['admin', 'participant'], true) || $id < 1) {
        throw new InvalidArgumentException('Invalid authenticated account.');
    }

    session_regenerate_id(true);
    $_SESSION = [
        'auth' => [
            'type' => $type,
            'id' => $id,
            'name' => $name,
        ],
        'csrf_token' => bin2hex(random_bytes(32)),
    ];
}

function auth_hash(string $value): string
{
    $key = env_or_default('APP_KEY', DB_NAME . '|replace-this-default-before-production');
    return hash_hmac('sha256', $value, $key);
}

function auth_login_is_limited(string $identity): bool
{
    $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (filter_var($remoteAddress, FILTER_VALIDATE_IP) === false) {
        $remoteAddress = 'unknown';
    }

    $stmt = database()->prepare(
        'SELECT
            (SELECT COUNT(*) FROM auth_login_failures
             WHERE identity_hash = :identity_hash
               AND attempted_at >= CURRENT_TIMESTAMP - INTERVAL 15 MINUTE) AS identity_attempts,
            (SELECT COUNT(*) FROM auth_login_failures
             WHERE ip_hash = :ip_hash
               AND attempted_at >= CURRENT_TIMESTAMP - INTERVAL 15 MINUTE) AS ip_attempts'
    );
    $stmt->execute([
        'identity_hash' => auth_hash(strtolower(trim($identity))),
        'ip_hash' => auth_hash($remoteAddress),
    ]);
    $attempts = $stmt->fetch();
    return (int) $attempts['identity_attempts'] >= 5 || (int) $attempts['ip_attempts'] >= 25;
}

function auth_record_login_failure(string $identity): void
{
    $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (filter_var($remoteAddress, FILTER_VALIDATE_IP) === false) {
        $remoteAddress = 'unknown';
    }

    $stmt = database()->prepare(
        'INSERT INTO auth_login_failures (identity_hash, ip_hash)
         VALUES (:identity_hash, :ip_hash)'
    );
    $stmt->execute([
        'identity_hash' => auth_hash(strtolower(trim($identity))),
        'ip_hash' => auth_hash($remoteAddress),
    ]);
    database()->exec(
        'DELETE FROM auth_login_failures
         WHERE attempted_at < CURRENT_TIMESTAMP - INTERVAL 1 DAY
         LIMIT 500'
    );
}

function auth_clear_login_failures(string $identity): void
{
    $stmt = database()->prepare(
        'DELETE FROM auth_login_failures WHERE identity_hash = :identity_hash'
    );
    $stmt->execute([
        'identity_hash' => auth_hash(strtolower(trim($identity))),
    ]);
}

function logout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}
