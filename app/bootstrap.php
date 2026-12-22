<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

function app_config(): array
{
    static $config = null;
    if ($config === null) {
        $file = APP_ROOT . '/config/config.php';
        $config = is_file($file) ? require $file : require APP_ROOT . '/config/config.example.php';
    }
    return $config;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = app_config()['db'];
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $c['host'], $c['port'], $c['name']);
        $pdo = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}

function db_ready(): bool
{
    try { db()->query('SELECT 1 FROM users LIMIT 1'); return true; }
    catch (Throwable) { return false; }
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
    session_start();
}

function e(?string $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'; }
function csrf_check(): void
{
    start_session();
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        http_response_code(419); exit('Session expired. Go back and try again.');
    }
}

function flash(string $msg, string $type = 'ok'): void { start_session(); $_SESSION['flash'][] = [$type, $msg]; }
function take_flashes(): array { start_session(); $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f; }

function redirect(string $page, array $params = []): never
{
    $q = array_merge(['page' => $page], $params);
    header('Location: index.php?' . http_build_query($q));
    exit;
}

function current_user(): ?array
{
    start_session();
    if (empty($_SESSION['user_id']) || !db_ready()) return null;
    $st = db()->prepare('SELECT u.*, p.name AS plan_name, p.slug AS plan_slug, p.max_chars_per_job,
                                p.can_download, p.can_custom_voice, p.monthly_chars
                         FROM users u LEFT JOIN plans p ON p.id = u.plan_id WHERE u.id = ?');
    $st->execute([(int)$_SESSION['user_id']]);
    $u = $st->fetch();
    if (!$u || $u['status'] !== 'active') return null;
    return $u;
}
function require_user(): array { $u = current_user(); if (!$u) redirect('login'); return $u; }
function require_admin(): array { $u = require_user(); if ($u['role'] !== 'admin') { http_response_code(403); exit('Admin access required.'); } return $u; }

function audit(?int $actorId, string $action, ?string $entity = null, ?int $entityId = null, ?string $details = null): void
{
    try {
        db()->prepare('INSERT INTO audit_logs (actor_id,action,entity_type,entity_id,details,ip_address) VALUES (?,?,?,?,?,?)')
            ->execute([$actorId, $action, $entity, $entityId, $details ? mb_substr($details, 0, 500) : null, $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Throwable) { /* audit must never break the request */ }
}

function setting(string $key, string $default = ''): string
{
    if (!db_ready()) return $default;
    $st = db()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false || $v === null ? $default : (string)$v;
}
function site_name(): string { return setting('site_name', app_config()['app']['name'] ?: 'VoiceStudio'); }

function fmt_dt(?string $utc, string $tz = 'Asia/Kolkata'): string
{
    if (!$utc) return '—';
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($tz))->format('d M Y, h:i A');
    } catch (Throwable) { return $utc; }
}

/** Apply a user's pronunciation dictionary (whole-word, case-insensitive, longest first). */
function apply_pronunciation(string $text, array $entries): string
{
    usort($entries, fn($a, $b) => mb_strlen($b['written_form']) <=> mb_strlen($a['written_form']));
    foreach ($entries as $en) {
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($en['written_form'], '/') . '(?![\p{L}\p{N}])/iu';
        $text = preg_replace($pattern, $en['spoken_form'], $text) ?? $text;
    }
    return $text;
}

/** Credits are 1 per character (configurable business rule kept in one place). */
function credits_for_text(string $text): int { return max(1, mb_strlen(trim($text))); }

function tts_configured(): bool
{
    $t = app_config()['tts'];
    return !empty($t['endpoint']) && !empty($t['api_key']) && !empty($t['model']);
}
