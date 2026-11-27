<?php
declare(strict_types=1);

const ROOT = __DIR__ . '/..';

/** HTML-encode anything user-controlled before it goes into HTML. */
function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Character-aware length/cut that work even when the optional mbstring extension is missing. */
function text_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : (int) preg_match_all('/./us', $s);
}
function text_cut(string $s, int $max): string
{
    if (function_exists('mb_substr')) { return mb_substr($s, 0, $max, 'UTF-8'); }
    return implode('', array_slice(preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, $max));
}

/** One PDO connection per request. Every query with user input uses prepared statements. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $path = getenv('GREENLOOP_DB') ?: ROOT . '/database/greenloop.sqlite';
    if (!is_file($path)) {
        throw new RuntimeException('Database not found. Run: php database/seed.php');
    }
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 3000');
    return $pdo;
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('greenloop');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    if (empty($_SESSION['owner'])) {
        $_SESSION['owner'] = bin2hex(random_bytes(16));
    }
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function current_owner(): string { return (string) $_SESSION['owner']; }
function csrf_token(): string    { return (string) $_SESSION['csrf']; }

class ApiError extends Exception
{
    public function __construct(
        public int $status,
        string $message,
        public array $errors = [],
        public string $codeName = 'error'
    ) {
        parent::__construct($message);
    }
}

/** State-changing requests must carry the session's CSRF token in X-CSRF-Token. */
function require_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if ($sent === '' || !hash_equals(csrf_token(), $sent)) {
        throw new ApiError(403, 'Security token missing or expired. Please try again.', [], 'csrf');
    }
}

function json_out(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit;
}

function read_json_body(): array
{
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($type, 'application/json') !== 0) {
        throw new ApiError(415, 'Send the request body as application/json.');
    }
    $raw = file_get_contents('php://input', false, null, 0, 20001);
    if ($raw === false || $raw === '' || strlen($raw) > 20000) {
        throw new ApiError(400, 'Request body is empty or too large.');
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || array_is_list($data)) {
        throw new ApiError(400, 'Request body must be a JSON object.');
    }
    return $data;
}

/** Common setup for every endpoint: headers, session, and one place to turn errors into JSON. */
function api(callable $handler): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    try {
        start_session();
        $handler();
    } catch (ApiError $e) {
        json_out($e->status, ['ok' => false, 'code' => $e->codeName, 'message' => $e->getMessage(), 'errors' => $e->errors]);
    } catch (Throwable $e) {
        error_log('GreenLoop: ' . $e->getMessage());   // details stay in the server log
        json_out(500, ['ok' => false, 'code' => 'server', 'message' => 'Something went wrong on the server. Please try again.', 'errors' => []]);
    }
}

function only_methods(string ...$allowed): string
{
    $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($m, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        throw new ApiError(405, 'Method not allowed.');
    }
    return $m;
}

require_once __DIR__ . '/service.php';
