<?php
declare(strict_types=1);
/**
 * CLI installer (run once, from the project root):
 *   php scripts/install.php --admin-email=you@example.com --admin-name="Your Name"
 * It checks extensions, imports schema+seeds, and creates the first admin.
 * The admin password is read from the ADMIN_PASSWORD env var (never an argument,
 * so it does not land in shell history / process lists).
 * Refuses to run if users already exist (never wipes a live database).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
require_once dirname(__DIR__) . '/app/bootstrap.php';

$opts = getopt('', ['admin-email:', 'admin-name::']);
$email = strtolower(trim((string)($opts['admin-email'] ?? '')));
$name = trim((string)($opts['admin-name'] ?? 'Admin'));
$password = (string)getenv('ADMIN_PASSWORD');

foreach (['pdo_mysql', 'curl', 'mbstring', 'openssl', 'json'] as $ext) {
    if (!extension_loaded($ext)) { fwrite(STDERR, "Missing PHP extension: $ext\n"); exit(1); }
}
if (PHP_VERSION_ID < 80100) { fwrite(STDERR, "PHP 8.1+ required (8.3+ recommended).\n"); exit(1); }
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "Pass --admin-email=you@example.com\n"); exit(1); }
if (mb_strlen($password) < 12) { fwrite(STDERR, "Set ADMIN_PASSWORD env var (12+ characters).\n"); exit(1); }
if (!is_file(APP_ROOT . '/config/config.php')) {
    fwrite(STDERR, "Copy config/config.example.php to config/config.php and set DB credentials first.\n"); exit(1);
}

$pdo = db();
$exists = $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
if ($exists && (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
    fwrite(STDERR, "Users already exist — installer refuses to touch a live database.\n"); exit(1);
}
foreach (['database/schema.sql', 'database/seeds.sql'] as $file) {
    $sql = file_get_contents(APP_ROOT . '/' . $file);
    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) {
        $pdo->exec($stmt);
    }
    echo "Imported $file\n";
}
$planId = $pdo->query("SELECT id FROM plans WHERE slug='pro'")->fetchColumn();
$pdo->prepare("INSERT INTO users (name,email,password_hash,role,plan_id) VALUES (?,?,?,'admin',?)")
    ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $planId ?: null]);
$uid = (int)$pdo->lastInsertId();
require_once APP_ROOT . '/app/services.php';
grant_credits($uid, 100000, 'admin_adjust', 'Initial admin credits');
foreach (['storage/private/audio', 'storage/logs'] as $d) {
    if (!is_dir(APP_ROOT . '/' . $d)) mkdir(APP_ROOT . '/' . $d, 0775, true);
}
echo "Done. Admin created: $email\n";
echo "Next: point the web root at public/, enable HTTPS, set TTS_* env/config for downloads,\n";
echo "replace sample prices + privacy/terms, and schedule scripts/cron/process_jobs.php.\n";
