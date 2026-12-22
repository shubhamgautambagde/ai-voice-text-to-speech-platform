<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/services.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self'; img-src 'self' data:; media-src 'self' blob:; base-uri 'self'; form-action 'self'");

$page = preg_replace('/[^a-z_]/', '', (string)($_GET['page'] ?? 'home')) ?: 'home';
$user = current_user();
$ready = db_ready();

/* ---------------- POST actions ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$ready) { flash('Database is not set up yet. Run the installer first (see README).', 'err'); redirect('home'); }
    $action = (string)($_POST['action'] ?? '');
    try {
        switch ($action) {
            case 'register': {
                $name = trim((string)$_POST['name']); $email = strtolower(trim((string)$_POST['email']));
                $pass = (string)$_POST['password'];
                if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($pass) < 10) {
                    flash('Enter your name, a valid email and a password of at least 10 characters.', 'err'); redirect('register');
                }
                $plan = db()->query("SELECT * FROM plans WHERE slug='free' AND is_active=1")->fetch();
                try {
                    db()->prepare('INSERT INTO users (name,email,password_hash,plan_id) VALUES (?,?,?,?)')
                        ->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT), $plan['id'] ?? null]);
                } catch (PDOException) { flash('An account with this email already exists. Try logging in.', 'err'); redirect('register'); }
                $uid = (int)db()->lastInsertId();
                if ($plan) grant_credits($uid, (int)$plan['monthly_chars'], 'plan_grant', 'Welcome credits (' . $plan['name'] . ')');
                start_session(); session_regenerate_id(true); $_SESSION['user_id'] = $uid;
                audit($uid, 'user.register');
                flash('Welcome! Your free character credits are ready.');
                redirect('studio');
            }
            case 'login': {
                $email = strtolower(trim((string)$_POST['email'])); $pass = (string)$_POST['password'];
                $ip = $_SERVER['REMOTE_ADDR'] ?? '';
                $st = db()->prepare("SELECT COUNT(*) FROM login_attempts WHERE email=? AND succeeded=0 AND created_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE");
                $st->execute([$email]);
                if ((int)$st->fetchColumn() >= 10) { flash('Too many failed attempts. Wait 15 minutes and try again.', 'err'); redirect('login'); }
                $st = db()->prepare('SELECT * FROM users WHERE email=?'); $st->execute([$email]);
                $row = $st->fetch();
                $ok = $row && $row['status'] === 'active' && password_verify($pass, $row['password_hash']);
                db()->prepare('INSERT INTO login_attempts (email,ip_address,succeeded) VALUES (?,?,?)')->execute([$email, $ip, $ok ? 1 : 0]);
                if (!$ok) { flash('Email or password is incorrect.', 'err'); redirect('login'); }
                start_session(); session_regenerate_id(true); $_SESSION['user_id'] = (int)$row['id'];
                db()->prepare('UPDATE users SET last_login_at=UTC_TIMESTAMP() WHERE id=?')->execute([$row['id']]);
                audit((int)$row['id'], 'user.login');
                redirect($row['role'] === 'admin' ? 'admin' : 'dashboard');
            }
            case 'logout': {
                start_session(); $_SESSION = []; session_destroy(); redirect('home');
            }
            case 'forgot': {
                $email = strtolower(trim((string)$_POST['email']));
                $st = db()->prepare('SELECT id FROM users WHERE email=?'); $st->execute([$email]);
                if ($uid = $st->fetchColumn()) {
                    $token = bin2hex(random_bytes(32));
                    db()->prepare('INSERT INTO password_reset_tokens (user_id,token_hash,expires_at) VALUES (?,?,UTC_TIMESTAMP()+INTERVAL 1 HOUR)')
                        ->execute([$uid, hash('sha256', $token)]);
                    $link = (app_config()['app']['base_url'] ?: '') . '/index.php?page=reset&token=' . $token;
                    $from = app_config()['mail_from'];
                    if ($from) @mail($email, 'Reset your ' . site_name() . ' password', "Reset link (valid 1 hour):\n$link", 'From: ' . $from);
                    audit((int)$uid, 'user.password_reset_requested');
                }
                flash('If that email has an account, a reset link has been sent.');
                redirect('login');
            }
            case 'reset': {
                $token = (string)($_POST['token'] ?? ''); $pass = (string)$_POST['password'];
                if (mb_strlen($pass) < 10) { flash('Password must be at least 10 characters.', 'err'); redirect('reset', ['token' => $token]); }
                $st = db()->prepare('SELECT * FROM password_reset_tokens WHERE token_hash=? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()');
                $st->execute([hash('sha256', $token)]);
                $row = $st->fetch();
                if (!$row) { flash('This reset link is invalid or expired.', 'err'); redirect('forgot'); }
                db()->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($pass, PASSWORD_DEFAULT), $row['user_id']]);
                db()->prepare('UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() WHERE id=?')->execute([$row['id']]);
                flash('Password updated. Please log in.'); redirect('login');
            }
            case 'save_project': {
                $u = require_user();
                $title = trim((string)$_POST['title']) ?: 'Untitled project';
                $text = (string)$_POST['text']; $voiceId = (int)($_POST['voice_id'] ?? 0) ?: null;
                $id = (int)($_POST['project_id'] ?? 0);
                if ($id) {
                    db()->prepare('UPDATE speech_projects SET title=?,body_text=?,voice_profile_id=?,rate=?,pitch=? WHERE id=? AND user_id=?')
                        ->execute([$title, $text, $voiceId, (float)$_POST['rate'], (float)$_POST['pitch'], $id, $u['id']]);
                } else {
                    db()->prepare('INSERT INTO speech_projects (user_id,title,body_text,voice_profile_id,rate,pitch) VALUES (?,?,?,?,?,?)')
                        ->execute([$u['id'], $title, $text, $voiceId, (float)$_POST['rate'], (float)$_POST['pitch']]);
                    $id = (int)db()->lastInsertId();
                }
                flash('Project saved.'); redirect('studio', ['project' => $id]);
            }
            case 'delete_project': {
                $u = require_user();
                db()->prepare('DELETE FROM speech_projects WHERE id=? AND user_id=?')->execute([(int)$_POST['project_id'], $u['id']]);
                flash('Project deleted.'); redirect('projects');
            }
            case 'create_job': {
                $u = require_user();
                [$job, $created, $err] = create_job($u, [
                    'text' => (string)$_POST['text'], 'voice_id' => (int)$_POST['voice_id'],
                    'project_id' => (int)($_POST['project_id'] ?? 0),
                    'rate' => max(0.5, min(2.0, (float)$_POST['rate'])),
                    'pitch' => max(0.5, min(2.0, (float)$_POST['pitch'])),
                    'format' => in_array($_POST['format'] ?? '', ['mp3', 'wav'], true) ? $_POST['format'] : 'mp3',
                    'idempotency_key' => (string)($_POST['idempotency_key'] ?? ''),
                ]);
                if ($err) { flash($err, 'err'); redirect('studio', ['project' => (int)($_POST['project_id'] ?? 0)]); }
                if (!$created) { flash('That request was already submitted — showing the existing job (no double charge).'); redirect('jobs'); }
                // Process immediately when a provider exists; cron is the safety net for queued jobs.
                $res = process_job((int)$job['id']);
                flash($res['message'], $res['ok'] ? 'ok' : 'err');
                redirect($res['ok'] ? 'library' : 'jobs');
            }
            case 'cancel_job': {
                $u = require_user();
                $st = db()->prepare("SELECT * FROM synthesis_jobs WHERE id=? AND user_id=? AND status='queued'");
                $st->execute([(int)$_POST['job_id'], $u['id']]);
                if ($job = $st->fetch()) {
                    $up = db()->prepare("UPDATE synthesis_jobs SET status='cancelled',completed_at=UTC_TIMESTAMP() WHERE id=? AND status='queued'");
                    $up->execute([$job['id']]);
                    if ($up->rowCount() === 1) refund_job($job, 'Refund: cancelled by user');
                    flash('Job cancelled and credits refunded.');
                } else flash('Only queued jobs can be cancelled.', 'err');
                redirect('jobs');
            }
            case 'retry_job': {
                $u = require_user();
                $st = db()->prepare("SELECT * FROM synthesis_jobs WHERE id=? AND user_id=? AND status='failed'");
                $st->execute([(int)$_POST['job_id'], $u['id']]);
                $old = $st->fetch();
                if (!$old) { flash('Only failed jobs can be retried.', 'err'); redirect('jobs'); }
                // Retry = new job with a fresh idempotency key (old one was refunded already).
                [$job, , $err] = create_job($u, ['text' => $old['input_text'], 'voice_id' => (int)$old['voice_profile_id'],
                    'project_id' => (int)$old['project_id'], 'rate' => (float)$old['rate'], 'pitch' => (float)$old['pitch'],
                    'format' => $old['output_format'], 'idempotency_key' => bin2hex(random_bytes(16))]);
                if ($err) { flash($err, 'err'); redirect('jobs'); }
                $res = process_job((int)$job['id']);
                flash($res['message'], $res['ok'] ? 'ok' : 'err'); redirect($res['ok'] ? 'library' : 'jobs');
            }
            case 'save_pronunciation': {
                $u = require_user();
                $written = trim((string)$_POST['written_form']); $spoken = trim((string)$_POST['spoken_form']);
                $locale = trim((string)($_POST['locale'] ?? '')) ?: null;
                if ($written === '' || $spoken === '') { flash('Both forms are required.', 'err'); redirect('pronunciation'); }
                db()->prepare('INSERT INTO pronunciation_entries (user_id,written_form,spoken_form,locale) VALUES (?,?,?,?)
                               ON DUPLICATE KEY UPDATE spoken_form=VALUES(spoken_form), is_active=1')
                    ->execute([$u['id'], $written, $spoken, $locale]);
                flash('Pronunciation saved.'); redirect('pronunciation');
            }
            case 'delete_pronunciation': {
                $u = require_user();
                db()->prepare('DELETE FROM pronunciation_entries WHERE id=? AND user_id=?')->execute([(int)$_POST['id'], $u['id']]);
                flash('Entry deleted.'); redirect('pronunciation');
            }
            case 'save_consent': {
                $u = require_user();
                $voiceId = (int)($_POST['voice_id'] ?? 0) ?: null;
                if ($voiceId) { // consent only for own custom voices
                    $st = db()->prepare('SELECT id FROM voice_profiles WHERE id=? AND owner_id=? AND is_custom=1');
                    $st->execute([$voiceId, $u['id']]);
                    if (!$st->fetch()) { flash('That custom voice does not belong to you.', 'err'); redirect('consent'); }
                }
                $subject = trim((string)$_POST['subject_name']);
                $rel = in_array($_POST['relationship'] ?? '', ['self', 'authorized_representative', 'licensed'], true) ? $_POST['relationship'] : 'self';
                $att = trim((string)$_POST['attestation']);
                $expires = trim((string)($_POST['expires_at'] ?? '')) ?: null;
                if ($subject === '' || mb_strlen($att) < 20 || empty($_POST['confirm'])) {
                    flash('Name the voice subject, write the attestation (20+ characters) and tick the confirmation.', 'err'); redirect('consent');
                }
                db()->prepare('INSERT INTO consent_records (user_id,voice_profile_id,subject_name,relationship,attestation,evidence_ref,expires_at)
                               VALUES (?,?,?,?,?,?,?)')
                    ->execute([$u['id'], $voiceId, $subject, $rel, $att, trim((string)($_POST['evidence_ref'] ?? '')) ?: null, $expires]);
                audit((int)$u['id'], 'consent.create', 'consent_record', (int)db()->lastInsertId());
                flash('Consent recorded. Custom-voice synthesis is allowed while it stays active.');
                redirect('consent');
            }
            case 'revoke_consent': {
                $u = require_user();
                db()->prepare("UPDATE consent_records SET status='revoked',revoked_at=UTC_TIMESTAMP() WHERE id=? AND user_id=? AND status='active'")
                    ->execute([(int)$_POST['id'], $u['id']]);
                audit((int)$u['id'], 'consent.revoke', 'consent_record', (int)$_POST['id']);
                flash('Consent revoked. Queued jobs for that voice will now be blocked and refunded.');
                redirect('consent');
            }
            case 'create_custom_voice': {
                $u = require_user();
                if (empty($u['can_custom_voice'])) { flash('Custom voices need a plan that includes them.', 'err'); redirect('voices'); }
                $name = trim((string)$_POST['name']); $locale = trim((string)$_POST['locale']);
                $providerId = trim((string)$_POST['provider_voice_id']);
                if ($name === '' || !preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $locale) || $providerId === '') {
                    flash('Give the voice a name, a locale like hi-IN, and the provider voice ID from your licensed provider account.', 'err'); redirect('voices');
                }
                db()->prepare("INSERT INTO voice_profiles (owner_id,name,locale,language_name,provider,provider_voice_id,description,is_custom,is_downloadable)
                               VALUES (?,?,?,?,'api',?,?,1,1)")
                    ->execute([$u['id'], $name, $locale, $locale, $providerId, 'Custom voice — consent required before synthesis.']);
                flash('Custom voice created. Now record consent for it before generating audio.');
                redirect('consent');
            }
            case 'delete_audio': {
                $u = require_user();
                $st = db()->prepare('SELECT * FROM audio_assets WHERE id=? AND user_id=?');
                $st->execute([(int)$_POST['id'], $u['id']]);
                if ($a = $st->fetch()) {
                    $path = APP_ROOT . '/storage/private/audio/' . basename($a['storage_name']);
                    if (is_file($path)) unlink($path);
                    db()->prepare('DELETE FROM audio_assets WHERE id=?')->execute([$a['id']]);
                    flash('Audio deleted.');
                }
                redirect('library');
            }
            case 'update_account': {
                $u = require_user();
                db()->prepare('UPDATE users SET name=?,locale=?,timezone=? WHERE id=?')
                    ->execute([trim((string)$_POST['name']) ?: $u['name'], trim((string)$_POST['locale']) ?: 'en-IN',
                               trim((string)$_POST['timezone']) ?: 'Asia/Kolkata', $u['id']]);
                if (!empty($_POST['new_password'])) {
                    if (!password_verify((string)$_POST['current_password'], $u['password_hash']) || mb_strlen((string)$_POST['new_password']) < 10) {
                        flash('Password not changed: current password wrong or new one under 10 characters.', 'err'); redirect('account');
                    }
                    db()->prepare('UPDATE users SET password_hash=? WHERE id=?')
                        ->execute([password_hash((string)$_POST['new_password'], PASSWORD_DEFAULT), $u['id']]);
                }
                flash('Account updated.'); redirect('account');
            }
            case 'delete_account': {
                $u = require_user();
                if (!password_verify((string)$_POST['password'], $u['password_hash'])) { flash('Password incorrect.', 'err'); redirect('account'); }
                $st = db()->prepare('SELECT storage_name FROM audio_assets WHERE user_id=?'); $st->execute([$u['id']]);
                foreach ($st->fetchAll() as $a) { $p = APP_ROOT . '/storage/private/audio/' . basename($a['storage_name']); if (is_file($p)) unlink($p); }
                db()->prepare('DELETE FROM users WHERE id=?')->execute([$u['id']]); // cascades projects/jobs/ledger/consents
                start_session(); $_SESSION = []; session_destroy();
                redirect('home');
            }
            /* ---- admin ---- */
            case 'admin_save_voice': {
                $u = require_admin();
                $id = (int)($_POST['id'] ?? 0);
                $providerId = trim((string)($_POST['provider_voice_id'] ?? '')) ?: null;
                $downloadable = ($providerId && !empty($_POST['is_downloadable'])) ? 1 : 0;
                $vals = [trim((string)$_POST['name']), trim((string)$_POST['locale']), trim((string)$_POST['language_name']),
                         $providerId ? 'api' : 'browser', $providerId, trim((string)($_POST['description'] ?? '')),
                         $downloadable, !empty($_POST['is_active']) ? 1 : 0];
                if ($id) {
                    db()->prepare('UPDATE voice_profiles SET name=?,locale=?,language_name=?,provider=?,provider_voice_id=?,description=?,is_downloadable=?,is_active=? WHERE id=? AND owner_id IS NULL')
                        ->execute([...$vals, $id]);
                } else {
                    db()->prepare('INSERT INTO voice_profiles (name,locale,language_name,provider,provider_voice_id,description,is_downloadable,is_active) VALUES (?,?,?,?,?,?,?,?)')
                        ->execute($vals);
                }
                audit((int)$u['id'], 'admin.voice_save', 'voice_profile', $id ?: (int)db()->lastInsertId());
                flash('Voice saved.' . ($downloadable && !tts_configured() ? ' Note: TTS API key is not configured yet, so jobs will fail cleanly until it is.' : ''));
                redirect('admin_voices');
            }
            case 'admin_assign_plan': {
                $u = require_admin();
                $target = (int)$_POST['user_id']; $planId = (int)$_POST['plan_id'];
                $st = db()->prepare('SELECT * FROM plans WHERE id=?'); $st->execute([$planId]); $plan = $st->fetch();
                if (!$plan) { flash('Plan not found.', 'err'); redirect('admin_users'); }
                db()->prepare("UPDATE subscriptions SET status='cancelled' WHERE user_id=? AND status='active'")->execute([$target]);
                db()->prepare("INSERT INTO subscriptions (user_id,plan_id,status,current_period_start,current_period_end)
                               VALUES (?,?,'active',UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 1 MONTH)")->execute([$target, $planId]);
                db()->prepare('UPDATE users SET plan_id=? WHERE id=?')->execute([$planId, $target]);
                grant_credits($target, (int)$plan['monthly_chars'], 'plan_grant', 'Admin assigned ' . $plan['name']);
                audit((int)$u['id'], 'admin.plan_assign', 'user', $target, $plan['slug']);
                flash('Plan assigned and monthly credits granted.'); redirect('admin_users');
            }
            case 'admin_adjust_credits': {
                $u = require_admin();
                grant_credits((int)$_POST['user_id'], (int)$_POST['chars'], 'admin_adjust', 'Admin adjustment');
                flash('Credits adjusted.'); redirect('admin_users');
            }
            case 'admin_toggle_user': {
                $u = require_admin();
                db()->prepare("UPDATE users SET status = IF(status='active','suspended','active') WHERE id=? AND role='user'")
                    ->execute([(int)$_POST['user_id']]);
                flash('User status updated.'); redirect('admin_users');
            }
            case 'admin_settings': {
                $u = require_admin();
                foreach (['site_name', 'support_email', 'guest_preview_max_chars'] as $k) {
                    db()->prepare('INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')
                        ->execute([$k, trim((string)($_POST[$k] ?? ''))]);
                }
                flash('Settings saved.'); redirect('admin');
            }
            default:
                flash('Unknown action.', 'err'); redirect('home');
        }
    } catch (Throwable $ex) {
        error_log('[' . site_name() . '] ' . $ex->getMessage());
        flash('Something went wrong. Please try again.', 'err');
        redirect($user ? 'dashboard' : 'home');
    }
}

/* ---------------- file download / export (GET, ownership-checked) ---------------- */
if ($page === 'download' && $ready) {
    $u = require_user();
    $st = db()->prepare('SELECT * FROM audio_assets WHERE id=? AND user_id=?');
    $st->execute([(int)($_GET['id'] ?? 0), $u['id']]);
    $a = $st->fetch();
    $path = $a ? APP_ROOT . '/storage/private/audio/' . basename($a['storage_name']) : '';
    if (!$a || !is_file($path)) { http_response_code(404); exit('Audio not found.'); }
    db()->prepare('UPDATE audio_assets SET download_count=download_count+1 WHERE id=?')->execute([$a['id']]);
    audit((int)$u['id'], 'audio.download', 'audio_asset', (int)$a['id']);
    header('Content-Type: ' . $a['mime_type']);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . $a['original_label'] . '"');
    readfile($path); exit;
}
if ($page === 'export_usage' && $ready) {
    $u = require_user();
    $st = db()->prepare('SELECT created_at,entry_type,chars_delta,balance_after,note FROM usage_ledger WHERE user_id=? ORDER BY id DESC LIMIT 5000');
    $st->execute([$u['id']]);
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="usage.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['created_at_utc', 'type', 'chars_delta', 'balance_after', 'note']);
    foreach ($st->fetchAll() as $r) fputcsv($out, $r);
    fclose($out); exit;
}

/* ---------------- layout & views ---------------- */
function layout(string $title, string $body, ?array $user, bool $indexable = false): void
{
    $name = e(site_name());
    $nav = $user
        ? '<a href="index.php?page=dashboard">Dashboard</a><a href="index.php?page=studio">Studio</a><a href="index.php?page=projects">Projects</a>'
          . '<a href="index.php?page=library">Library</a><a href="index.php?page=jobs">Jobs</a><a href="index.php?page=usage">Usage</a>'
          . ($user['role'] === 'admin' ? '<a href="index.php?page=admin">Admin</a>' : '')
          . '<a href="index.php?page=account">Account</a>'
          . '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="logout"><button class="linkbtn">Log out</button></form>'
        : '<a href="index.php?page=pricing">Pricing</a><a href="index.php?page=faq">FAQ</a><a href="index.php?page=login">Log in</a>'
          . '<a class="btn small" href="index.php?page=register">Start free</a>';
    $flashes = '';
    foreach (take_flashes() as [$type, $msg]) $flashes .= '<div class="flash ' . e($type) . '" role="status">' . e($msg) . '</div>';
    $credits = $user ? '<span class="pill">' . number_format((int)$user['credit_balance']) . ' chars</span>' : '';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($title) . ' · ' . $name . '</title>'
        . '<meta name="description" content="Turn text into natural speech. Preview instantly in your browser; download audio with a licensed provider voice.">'
        . ($indexable ? '' : '<meta name="robots" content="noindex">')
        . '<link rel="stylesheet" href="assets/css/app.css"></head><body>'
        . '<header class="top"><a class="brand" href="index.php">' . $name . '</a><nav>' . $nav . $credits . '</nav></header>'
        . '<main>' . $flashes . $body . '</main>'
        . '<footer><a href="index.php?page=pricing">Pricing</a> · <a href="index.php?page=faq">FAQ</a> · '
        . '<a href="index.php?page=privacy">Privacy</a> · <a href="index.php?page=terms">Terms</a>'
        . '<p>Only use voices you own or are licensed/consented to use. No impersonation.</p></footer>'
        . '<script src="assets/js/app.js" defer></script></body></html>';
}

function voices_for(?array $user): array
{
    if (!db_ready()) return [];
    $sql = 'SELECT * FROM voice_profiles WHERE is_active=1 AND (owner_id IS NULL'
        . ($user ? ' OR owner_id=' . (int)$user['id'] : '') . ') ORDER BY locale, name';
    return db()->query($sql)->fetchAll();
}
function voice_options(array $voices, ?int $selected = null): string
{
    $h = '';
    foreach ($voices as $v) {
        $tag = (int)$v['is_downloadable'] ? 'downloadable' : 'preview only';
        if ((int)$v['is_custom']) $tag .= ', custom — consent required';
        $h .= '<option value="' . (int)$v['id'] . '" data-locale="' . e($v['locale']) . '" data-downloadable="' . (int)$v['is_downloadable'] . '"'
            . ($selected === (int)$v['id'] ? ' selected' : '') . '>'
            . e($v['name']) . ' (' . e($v['locale']) . ' · ' . $tag . ')</option>';
    }
    return $h ?: '<option value="">No voices available</option>';
}
function studio_form(?array $user, ?array $project = null): string
{
    $voices = voices_for($user);
    $guestMax = (int)setting('guest_preview_max_chars', '500');
    $text = $project['body_text'] ?? 'Namaste! Welcome to our class. Today we will learn something new.';
    $idem = bin2hex(random_bytes(16));
    $h = '<div class="card"><label for="tts-text">Text</label>'
        . '<textarea id="tts-text" name="text" rows="7" maxlength="' . ($user ? 20000 : $guestMax) . '" required>' . e($text) . '</textarea>'
        . '<div class="row between"><span class="muted"><span id="char-count">0</span> characters'
        . ($user ? ' · plan limit ' . number_format((int)($user['max_chars_per_job'] ?? 1000)) . '/job' : ' · guest preview limit ' . $guestMax) . '</span>'
        . '<span class="muted" id="voice-support"></span></div>'
        . '<div class="grid2"><div><label for="voice">Voice / locale</label><select id="voice" name="voice_id">' . voice_options($voices, isset($project['voice_profile_id']) ? (int)$project['voice_profile_id'] : null) . '</select></div>'
        . '<div><label for="format">Download format</label><select id="format" name="format"><option value="mp3">MP3</option><option value="wav">WAV</option></select></div></div>'
        . '<div class="grid2"><div><label for="rate">Speed <span id="rate-val">1.00×</span></label>'
        . '<input id="rate" name="rate" type="range" min="0.5" max="2" step="0.05" value="' . e((string)($project['rate'] ?? '1.00')) . '"></div>'
        . '<div><label for="pitch">Pitch <span id="pitch-val">1.00</span></label>'
        . '<input id="pitch" name="pitch" type="range" min="0.5" max="2" step="0.05" value="' . e((string)($project['pitch'] ?? '1.00')) . '"></div></div>'
        . '<div class="row"><button type="button" class="btn" id="preview-btn">▶ Preview in browser</button>'
        . '<button type="button" class="btn ghost" id="stop-btn">Stop</button></div>'
        . '<p class="muted">Preview uses a voice on <em>your device</em> — free, instant, and nothing is uploaded. '
        . 'Downloadable MP3/WAV is generated server-side only with a licensed provider voice.</p>';
    if ($user) {
        $h .= '<input type="hidden" name="idempotency_key" value="' . $idem . '">'
            . '<input type="hidden" name="project_id" value="' . (int)($project['id'] ?? 0) . '">'
            . '<div class="row"><button class="btn primary" name="action" value="create_job">Generate downloadable audio</button>'
            . '<span class="muted">Charges 1 credit per character; refunded automatically on failure.</span></div>'
            . '<div class="row"><input name="title" placeholder="Project title" value="' . e($project['title'] ?? '') . '">'
            . '<button class="btn ghost" name="action" value="save_project">Save as project</button></div>';
    } else {
        $h .= '<p><a class="btn primary" href="index.php?page=register">Create free account to save projects &amp; download</a></p>';
    }
    return $h . '</div>';
}

switch ($page) {
    case 'home': {
        $body = '<section class="hero"><h1>Text ko awaaz do.</h1>'
            . '<p class="lead">Type, preview instantly in your browser, and — with a licensed provider voice — download clean MP3/WAV for lessons, videos and accessibility.</p></section>'
            . '<form method="post">' . csrf_field() . studio_form($user) . '</form>'
            . '<section class="grid3">'
            . '<div class="card"><h3>Instant preview</h3><p>Device voices for English, Hindi and Marathi. No upload, no waiting.</p></div>'
            . '<div class="card"><h3>Pronunciation control</h3><p>Teach it how to say names and places — Nagpur, Manewada, your brand — once.</p></div>'
            . '<div class="card"><h3>Consent-first custom voices</h3><p>Custom voices stay blocked until an active consent record exists. No impersonation, ever.</p></div></section>'
            . ($ready ? '' : '<div class="flash err">Setup pending: database not connected yet. See README installer steps.</div>');
        layout('AI Voice & Text to Speech', $body, $user, true);
        break;
    }
    case 'pricing': {
        $plans = $ready ? db()->query('SELECT * FROM plans WHERE is_active=1 ORDER BY sort_order')->fetchAll() : [];
        $cards = '';
        foreach ($plans as $p) {
            $cards .= '<div class="card"><h3>' . e($p['name']) . '</h3><p class="price">'
                . ($p['price_monthly'] > 0 ? e($p['currency']) . ' ' . number_format((float)$p['price_monthly']) . '/month' : 'Free') . '</p><ul>'
                . '<li>' . number_format((int)$p['monthly_chars']) . ' characters / month</li>'
                . '<li>Up to ' . number_format((int)$p['max_chars_per_job']) . ' characters per job</li>'
                . '<li>' . ($p['can_download'] ? 'MP3/WAV downloads' : 'Browser preview only') . '</li>'
                . '<li>' . ($p['can_custom_voice'] ? 'Custom voices (with consent)' : 'System voices') . '</li></ul>'
                . '<a class="btn" href="index.php?page=register">Start</a></div>';
        }
        layout('Pricing', '<h1>Pricing</h1><p class="muted">Sample prices — the owner sets real pricing in the plans table before launch. '
            . 'Online payment is not enabled until a payment gateway is connected; plans can be assigned by the admin meanwhile.</p>'
            . '<section class="grid3">' . ($cards ?: '<p>No plans configured yet.</p>') . '</section>', $user, true);
        break;
    }
    case 'faq': {
        layout('FAQ', '<h1>FAQ</h1>'
            . '<div class="card"><h3>Why can I preview but not download?</h3><p>Preview uses voices already on your device. Downloadable audio must come from a licensed TTS provider, so it needs a provider voice + API key configured by the site owner and a plan with downloads.</p></div>'
            . '<div class="card"><h3>Can I clone someone\'s voice?</h3><p>No. Custom voices require an active consent record from the voice subject (or a licence). Synthesis is blocked automatically when consent is missing, expired or revoked.</p></div>'
            . '<div class="card"><h3>What if generation fails?</h3><p>Credits reserved for that job are refunded automatically, and the job shows the reason.</p></div>'
            . '<div class="card"><h3>Which languages?</h3><p>Depends on voices: device preview covers locales installed on your device (commonly en-IN, hi-IN, mr-IN); downloadable languages depend on the provider voices the owner adds.</p></div>', $user, true);
        break;
    }
    case 'privacy': case 'terms': {
        $isPrivacy = $page === 'privacy';
        layout($isPrivacy ? 'Privacy' : 'Terms', '<h1>' . ($isPrivacy ? 'Privacy policy' : 'Terms of use') . '</h1>'
            . '<div class="card"><p><strong>Placeholder — owner must review and replace before launch.</strong></p>'
            . ($isPrivacy
                ? '<p>We store your account details, projects, pronunciation entries, consent records, synthesis jobs and generated audio so the service can work. Browser preview text never leaves your device. Text sent for downloadable synthesis goes to the configured TTS provider. You can export usage and delete your account (and its audio) from Account settings.</p>'
                : '<p>Use only text and voices you have rights to. Impersonation and non-consensual voice use are prohibited and may lead to suspension. Generated audio rights follow your plan and the underlying provider licence.</p>')
            . '</div>', $user, true);
        break;
    }
    case 'login': case 'register': case 'forgot': case 'reset': {
        if ($user && $page !== 'reset') redirect('dashboard');
        if ($page === 'login') $body = '<h1>Log in</h1><form method="post" class="card narrow">' . csrf_field()
            . '<input type="hidden" name="action" value="login"><label>Email<input type="email" name="email" required autocomplete="email"></label>'
            . '<label>Password<input type="password" name="password" required autocomplete="current-password"></label>'
            . '<button class="btn primary">Log in</button><p><a href="index.php?page=forgot">Forgot password?</a> · <a href="index.php?page=register">Create account</a></p></form>';
        elseif ($page === 'register') $body = '<h1>Create free account</h1><form method="post" class="card narrow">' . csrf_field()
            . '<input type="hidden" name="action" value="register"><label>Name<input name="name" required autocomplete="name"></label>'
            . '<label>Email<input type="email" name="email" required autocomplete="email"></label>'
            . '<label>Password (10+ characters)<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>'
            . '<button class="btn primary">Start free</button></form>';
        elseif ($page === 'forgot') $body = '<h1>Forgot password</h1><form method="post" class="card narrow">' . csrf_field()
            . '<input type="hidden" name="action" value="forgot"><label>Email<input type="email" name="email" required></label>'
            . '<button class="btn primary">Send reset link</button></form>';
        else $body = '<h1>Set new password</h1><form method="post" class="card narrow">' . csrf_field()
            . '<input type="hidden" name="action" value="reset"><input type="hidden" name="token" value="' . e((string)($_GET['token'] ?? '')) . '">'
            . '<label>New password (10+ characters)<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>'
            . '<button class="btn primary">Update password</button></form>';
        layout(ucfirst($page), $body, $user);
        break;
    }
    case 'dashboard': {
        $u = require_user();
        $q = fn(string $sql) => (int)db()->query(str_replace('?', (string)(int)$u['id'], $sql))->fetchColumn();
        $body = '<h1>Namaste, ' . e($u['name']) . '</h1><section class="grid3">'
            . '<div class="card stat"><span>' . number_format((int)$u['credit_balance']) . '</span>character credits left</div>'
            . '<div class="card stat"><span>' . $q('SELECT COUNT(*) FROM speech_projects WHERE user_id=?') . '</span>projects</div>'
            . '<div class="card stat"><span>' . $q('SELECT COUNT(*) FROM audio_assets WHERE user_id=?') . '</span>audio files in library</div>'
            . '<div class="card stat"><span>' . $q("SELECT COUNT(*) FROM synthesis_jobs WHERE user_id=? AND status='completed'") . '</span>completed jobs</div>'
            . '<div class="card stat"><span>' . e($u['plan_name'] ?? 'No plan') . '</span>current plan</div>'
            . '<div class="card stat"><span>' . (tts_configured() ? 'Connected' : 'Preview only') . '</span>TTS provider</div></section>'
            . '<p><a class="btn primary" href="index.php?page=studio">Open Studio</a> '
            . '<a class="btn ghost" href="index.php?page=pronunciation">Pronunciation</a> '
            . '<a class="btn ghost" href="index.php?page=voices">Voices</a> '
            . '<a class="btn ghost" href="index.php?page=consent">Consent records</a></p>'
            . (tts_configured() ? '' : '<div class="flash err">Downloadable synthesis is off until the owner adds a TTS API key + provider voice. Browser preview works now.</div>');
        layout('Dashboard', $body, $u);
        break;
    }
    case 'studio': {
        $u = require_user();
        $project = null;
        if (!empty($_GET['project'])) {
            $st = db()->prepare('SELECT * FROM speech_projects WHERE id=? AND user_id=?');
            $st->execute([(int)$_GET['project'], $u['id']]); $project = $st->fetch() ?: null;
        }
        layout('Studio', '<h1>Studio</h1><form method="post">' . csrf_field() . studio_form($u, $project) . '</form>'
            . '<p class="muted">Tip: add pronunciation entries for names/places, then generate — substitution is applied before synthesis and shown in the job record.</p>', $u);
        break;
    }
    case 'projects': {
        $u = require_user();
        $st = db()->prepare('SELECT p.*, v.name AS voice_name FROM speech_projects p LEFT JOIN voice_profiles v ON v.id=p.voice_profile_id WHERE p.user_id=? ORDER BY p.updated_at DESC LIMIT 100');
        $st->execute([$u['id']]); $rows = '';
        foreach ($st->fetchAll() as $p) {
            $rows .= '<tr><td><a href="index.php?page=studio&project=' . (int)$p['id'] . '">' . e($p['title']) . '</a></td>'
                . '<td>' . e(mb_strimwidth($p['body_text'], 0, 80, '…')) . '</td><td>' . e($p['voice_name'] ?? '—') . '</td>'
                . '<td>' . fmt_dt($p['updated_at'], $u['timezone']) . '</td>'
                . '<td><form method="post" onsubmit="return confirm(\'Delete this project?\')">' . csrf_field()
                . '<input type="hidden" name="action" value="delete_project"><input type="hidden" name="project_id" value="' . (int)$p['id'] . '">'
                . '<button class="linkbtn danger">Delete</button></form></td></tr>';
        }
        layout('Projects', '<h1>Projects</h1><p><a class="btn primary" href="index.php?page=studio">New project</a></p>'
            . ($rows ? '<div class="tablewrap"><table><tr><th>Title</th><th>Text</th><th>Voice</th><th>Updated</th><th></th></tr>' . $rows . '</table></div>'
                     : '<div class="card">No projects yet. Write something in the Studio and save it.</div>'), $u);
        break;
    }
    case 'pronunciation': {
        $u = require_user();
        $st = db()->prepare('SELECT * FROM pronunciation_entries WHERE user_id=? ORDER BY written_form');
        $st->execute([$u['id']]); $rows = '';
        foreach ($st->fetchAll() as $r) {
            $rows .= '<tr><td>' . e($r['written_form']) . '</td><td>' . e($r['spoken_form']) . '</td><td>' . e($r['locale'] ?? 'all') . '</td>'
                . '<td><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="delete_pronunciation">'
                . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="linkbtn danger">Delete</button></form></td></tr>';
        }
        layout('Pronunciation', '<h1>Pronunciation dictionary</h1>'
            . '<p class="muted">Whole-word substitution applied before synthesis (and shown in the job). Example: <em>Nagpur → Naag-poor</em>.</p>'
            . '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="save_pronunciation">'
            . '<div class="grid3"><label>Written form<input name="written_form" required placeholder="Nagpur"></label>'
            . '<label>Say it as<input name="spoken_form" required placeholder="Naag-poor"></label>'
            . '<label>Locale (blank = all)<input name="locale" placeholder="en-IN" pattern="[a-z]{2,3}-[A-Z]{2}"></label></div>'
            . '<button class="btn primary">Save entry</button></form>'
            . ($rows ? '<div class="tablewrap"><table><tr><th>Written</th><th>Spoken</th><th>Locale</th><th></th></tr>' . $rows . '</table></div>' : '<div class="card">No entries yet.</div>'), $u);
        break;
    }
    case 'voices': {
        $u = require_user();
        $cards = '';
        foreach (voices_for($u) as $v) {
            $consent = (int)$v['is_custom'] ? (consent_is_active((int)$v['owner_id'], (int)$v['id']) ? ' · consent active' : ' · ⚠ no active consent') : '';
            $cards .= '<div class="card"><h3>' . e($v['name']) . '</h3><p>' . e($v['language_name']) . ' (' . e($v['locale']) . ')<br>'
                . '<span class="pill">' . ((int)$v['is_downloadable'] ? 'downloadable' : 'preview only') . '</span> '
                . ((int)$v['is_custom'] ? '<span class="pill">custom' . $consent . '</span>' : '') . '</p>'
                . '<p class="muted">' . e($v['description'] ?? '') . '</p></div>';
        }
        $custom = !empty($u['can_custom_voice'])
            ? '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="create_custom_voice">'
              . '<h3>Add custom voice</h3><p class="muted">Use a voice ID from your own licensed provider account. Synthesis stays blocked until consent is recorded.</p>'
              . '<div class="grid3"><label>Name<input name="name" required></label><label>Locale<input name="locale" required placeholder="hi-IN" pattern="[a-z]{2,3}-[A-Z]{2}"></label>'
              . '<label>Provider voice ID<input name="provider_voice_id" required></label></div><button class="btn primary">Create voice</button></form>'
            : '<div class="card">Custom voices are included in higher plans. <a href="index.php?page=pricing">See pricing</a>.</div>';
        layout('Voices', '<h1>Voices</h1><section class="grid3">' . $cards . '</section>' . $custom, $u);
        break;
    }
    case 'consent': {
        $u = require_user();
        $st = db()->prepare('SELECT c.*, v.name AS voice_name FROM consent_records c LEFT JOIN voice_profiles v ON v.id=c.voice_profile_id WHERE c.user_id=? ORDER BY c.created_at DESC');
        $st->execute([$u['id']]); $rows = '';
        foreach ($st->fetchAll() as $c) {
            $rows .= '<tr><td>' . e($c['subject_name']) . '</td><td>' . e($c['voice_name'] ?? '—') . '</td><td>' . e($c['relationship']) . '</td>'
                . '<td><span class="pill">' . e($c['status']) . '</span></td><td>' . fmt_dt($c['expires_at'], $u['timezone']) . '</td>'
                . '<td>' . ($c['status'] === 'active'
                    ? '<form method="post" onsubmit="return confirm(\'Revoke this consent? Synthesis for the voice will stop.\')">' . csrf_field()
                      . '<input type="hidden" name="action" value="revoke_consent"><input type="hidden" name="id" value="' . (int)$c['id'] . '">'
                      . '<button class="linkbtn danger">Revoke</button></form>' : '') . '</td></tr>';
        }
        $ownVoices = '';
        $st = db()->prepare('SELECT * FROM voice_profiles WHERE owner_id=? AND is_custom=1'); $st->execute([$u['id']]);
        foreach ($st->fetchAll() as $v) $ownVoices .= '<option value="' . (int)$v['id'] . '">' . e($v['name']) . '</option>';
        layout('Consent records', '<h1>Consent records</h1>'
            . '<p class="muted">A custom voice cannot generate audio without an active, unexpired consent record. Revoking takes effect immediately, including queued jobs.</p>'
            . '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="save_consent">'
            . '<div class="grid2"><label>Custom voice<select name="voice_id"><option value="">— select —</option>' . $ownVoices . '</select></label>'
            . '<label>Voice subject (person\'s name)<input name="subject_name" required></label></div>'
            . '<label>Relationship<select name="relationship"><option value="self">It is my own voice</option>'
            . '<option value="authorized_representative">I am authorized by the subject</option><option value="licensed">Licensed voice</option></select></label>'
            . '<label>Attestation<textarea name="attestation" rows="3" required minlength="20" placeholder="I confirm the subject consented to synthetic speech generation with this voice for the uses described…"></textarea></label>'
            . '<div class="grid2"><label>Evidence reference (contract/file ID you hold)<input name="evidence_ref"></label>'
            . '<label>Expires (optional)<input type="date" name="expires_at"></label></div>'
            . '<label class="check"><input type="checkbox" name="confirm" required> I confirm this consent is genuine and current.</label>'
            . '<button class="btn primary">Record consent</button></form>'
            . ($rows ? '<div class="tablewrap"><table><tr><th>Subject</th><th>Voice</th><th>Relationship</th><th>Status</th><th>Expires</th><th></th></tr>' . $rows . '</table></div>'
                     : '<div class="card">No consent records yet.</div>'), $u);
        break;
    }
    case 'jobs': {
        $u = require_user();
        $st = db()->prepare('SELECT j.*, v.name AS voice_name FROM synthesis_jobs j JOIN voice_profiles v ON v.id=j.voice_profile_id WHERE j.user_id=? ORDER BY j.id DESC LIMIT 100');
        $st->execute([$u['id']]); $rows = '';
        foreach ($st->fetchAll() as $j) {
            $act = '';
            if ($j['status'] === 'queued') $act = '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="cancel_job"><input type="hidden" name="job_id" value="' . (int)$j['id'] . '"><button class="linkbtn danger">Cancel</button></form>';
            if ($j['status'] === 'failed') $act = '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="retry_job"><input type="hidden" name="job_id" value="' . (int)$j['id'] . '"><button class="linkbtn">Retry</button></form>';
            $rows .= '<tr><td>#' . (int)$j['id'] . '</td><td>' . e(mb_strimwidth($j['input_text'], 0, 70, '…')) . '</td>'
                . '<td>' . e($j['voice_name']) . '</td><td>' . number_format((int)$j['char_count']) . '</td>'
                . '<td><span class="pill st-' . e($j['status']) . '">' . e($j['status']) . '</span>'
                . ($j['error_message'] ? '<br><span class="muted">' . e($j['error_message']) . '</span>' : '') . '</td>'
                . '<td>' . fmt_dt($j['created_at'], $u['timezone']) . '</td><td>' . $act . '</td></tr>';
        }
        layout('Jobs', '<h1>Synthesis jobs</h1>'
            . ($rows ? '<div class="tablewrap"><table><tr><th>#</th><th>Text sent</th><th>Voice</th><th>Chars</th><th>Status</th><th>Created</th><th></th></tr>' . $rows . '</table></div>'
                     : '<div class="card">No jobs yet. Generate audio from the Studio.</div>'), $u);
        break;
    }
    case 'library': {
        $u = require_user();
        $st = db()->prepare('SELECT a.*, j.input_text FROM audio_assets a JOIN synthesis_jobs j ON j.id=a.job_id WHERE a.user_id=? ORDER BY a.id DESC LIMIT 100');
        $st->execute([$u['id']]); $cards = '';
        foreach ($st->fetchAll() as $a) {
            $cards .= '<div class="card"><h3>' . e($a['original_label']) . '</h3>'
                . '<p class="muted">' . e(mb_strimwidth($a['input_text'], 0, 100, '…')) . '</p>'
                . '<audio controls preload="none" src="index.php?page=download&id=' . (int)$a['id'] . '"></audio>'
                . '<p class="muted">' . number_format((int)$a['byte_size'] / 1024) . ' KB · ' . (int)$a['download_count'] . ' downloads · ' . fmt_dt($a['created_at'], $u['timezone']) . '</p>'
                . '<div class="row"><a class="btn" href="index.php?page=download&id=' . (int)$a['id'] . '">Download</a>'
                . '<form method="post" onsubmit="return confirm(\'Delete this audio?\')">' . csrf_field()
                . '<input type="hidden" name="action" value="delete_audio"><input type="hidden" name="id" value="' . (int)$a['id'] . '">'
                . '<button class="btn ghost danger">Delete</button></form></div></div>';
        }
        layout('Library', '<h1>Audio library</h1>' . ($cards ? '<section class="grid2">' . $cards . '</section>'
            : '<div class="card">Nothing here yet. Generated audio will appear here for preview and download.</div>'), $u);
        break;
    }
    case 'usage': {
        $u = require_user();
        $st = db()->prepare('SELECT * FROM usage_ledger WHERE user_id=? ORDER BY id DESC LIMIT 200');
        $st->execute([$u['id']]); $rows = '';
        foreach ($st->fetchAll() as $r) {
            $rows .= '<tr><td>' . fmt_dt($r['created_at'], $u['timezone']) . '</td><td>' . e($r['entry_type']) . '</td>'
                . '<td>' . ($r['chars_delta'] > 0 ? '+' : '') . number_format((int)$r['chars_delta']) . '</td>'
                . '<td>' . number_format((int)$r['balance_after']) . '</td><td>' . e($r['note'] ?? '') . '</td></tr>';
        }
        layout('Usage', '<h1>Usage &amp; credits</h1><p>Balance: <strong>' . number_format((int)$u['credit_balance']) . ' characters</strong> · Plan: ' . e($u['plan_name'] ?? '—')
            . ' · <a href="index.php?page=export_usage">Export CSV</a></p>'
            . ($rows ? '<div class="tablewrap"><table><tr><th>When</th><th>Type</th><th>Chars</th><th>Balance after</th><th>Note</th></tr>' . $rows . '</table></div>'
                     : '<div class="card">No usage yet.</div>'), $u);
        break;
    }
    case 'account': {
        $u = require_user();
        layout('Account', '<h1>Account</h1><form method="post" class="card narrow">' . csrf_field()
            . '<input type="hidden" name="action" value="update_account">'
            . '<label>Name<input name="name" value="' . e($u['name']) . '"></label>'
            . '<label>Email<input value="' . e($u['email']) . '" disabled></label>'
            . '<div class="grid2"><label>Locale<input name="locale" value="' . e($u['locale']) . '"></label>'
            . '<label>Timezone<input name="timezone" value="' . e($u['timezone']) . '"></label></div>'
            . '<label>Current password (to change password)<input type="password" name="current_password" autocomplete="current-password"></label>'
            . '<label>New password<input type="password" name="new_password" minlength="10" autocomplete="new-password"></label>'
            . '<button class="btn primary">Save</button></form>'
            . '<form method="post" class="card narrow danger-zone" onsubmit="return confirm(\'Delete account and all audio permanently?\')">' . csrf_field()
            . '<input type="hidden" name="action" value="delete_account"><h3>Delete account</h3>'
            . '<p class="muted">Deletes projects, jobs, consent records, usage history and audio files.</p>'
            . '<label>Password<input type="password" name="password" required></label>'
            . '<button class="btn danger">Delete my account</button></form>', $u);
        break;
    }
    case 'admin': {
        $u = require_admin();
        $counts = [];
        foreach (['users', 'synthesis_jobs', 'audio_assets', 'consent_records'] as $t) {
            $counts[$t] = (int)db()->query("SELECT COUNT(*) FROM $t")->fetchColumn();
        }
        $queued = (int)db()->query("SELECT COUNT(*) FROM synthesis_jobs WHERE status IN ('queued','processing')")->fetchColumn();
        $failed = (int)db()->query("SELECT COUNT(*) FROM synthesis_jobs WHERE status='failed'")->fetchColumn();
        layout('Admin', '<h1>Admin</h1><section class="grid3">'
            . '<div class="card stat"><span>' . $counts['users'] . '</span>users</div>'
            . '<div class="card stat"><span>' . $counts['synthesis_jobs'] . '</span>jobs (' . $queued . ' active, ' . $failed . ' failed)</div>'
            . '<div class="card stat"><span>' . $counts['audio_assets'] . '</span>audio files</div>'
            . '<div class="card stat"><span>' . $counts['consent_records'] . '</span>consent records</div>'
            . '<div class="card stat"><span>' . (tts_configured() ? 'Connected' : 'Not configured') . '</span>TTS provider API</div></section>'
            . '<p><a class="btn" href="index.php?page=admin_voices">Voices</a> <a class="btn" href="index.php?page=admin_users">Users &amp; plans</a> '
            . '<a class="btn" href="index.php?page=admin_audit">Audit log</a></p>'
            . '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="admin_settings"><h3>Site settings</h3>'
            . '<div class="grid3"><label>Site name<input name="site_name" value="' . e(site_name()) . '"></label>'
            . '<label>Support email<input name="support_email" value="' . e(setting('support_email')) . '"></label>'
            . '<label>Guest preview max chars<input name="guest_preview_max_chars" type="number" min="50" max="5000" value="' . e(setting('guest_preview_max_chars', '500')) . '"></label></div>'
            . '<button class="btn primary">Save settings</button>'
            . '<p class="muted">TTS API key is set via server config/env only (never in the database or browser). See README.</p></form>', $u);
        break;
    }
    case 'admin_voices': {
        $u = require_admin();
        $rows = '';
        foreach (db()->query('SELECT * FROM voice_profiles WHERE owner_id IS NULL ORDER BY locale,name')->fetchAll() as $v) {
            $rows .= '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="admin_save_voice">'
                . '<input type="hidden" name="id" value="' . (int)$v['id'] . '"><div class="grid3">'
                . '<label>Name<input name="name" value="' . e($v['name']) . '" required></label>'
                . '<label>Locale<input name="locale" value="' . e($v['locale']) . '" required></label>'
                . '<label>Language<input name="language_name" value="' . e($v['language_name']) . '" required></label>'
                . '<label>Provider voice ID<input name="provider_voice_id" value="' . e($v['provider_voice_id'] ?? '') . '" placeholder="blank = preview only"></label>'
                . '<label>Description<input name="description" value="' . e($v['description'] ?? '') . '"></label>'
                . '<label class="check"><input type="checkbox" name="is_downloadable" ' . ($v['is_downloadable'] ? 'checked' : '') . '> Downloadable</label>'
                . '<label class="check"><input type="checkbox" name="is_active" ' . ($v['is_active'] ? 'checked' : '') . '> Active</label></div>'
                . '<button class="btn">Save</button></form>';
        }
        layout('Admin voices', '<h1>System voices</h1><p class="muted">A voice becomes downloadable only with a provider voice ID from a licensed provider account + TTS API key in server config.</p>'
            . $rows
            . '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="admin_save_voice"><h3>Add voice</h3><div class="grid3">'
            . '<label>Name<input name="name" required></label><label>Locale<input name="locale" required placeholder="hi-IN"></label>'
            . '<label>Language<input name="language_name" required placeholder="Hindi (India)"></label>'
            . '<label>Provider voice ID<input name="provider_voice_id"></label><label>Description<input name="description"></label>'
            . '<label class="check"><input type="checkbox" name="is_downloadable"> Downloadable</label>'
            . '<label class="check"><input type="checkbox" name="is_active" checked> Active</label></div>'
            . '<button class="btn primary">Add voice</button></form>', $u);
        break;
    }
    case 'admin_users': {
        $u = require_admin();
        $plans = db()->query('SELECT * FROM plans ORDER BY sort_order')->fetchAll();
        $planOpts = ''; foreach ($plans as $p) $planOpts .= '<option value="' . (int)$p['id'] . '">' . e($p['name']) . '</option>';
        $rows = '';
        foreach (db()->query('SELECT u.*, p.name AS plan_name FROM users u LEFT JOIN plans p ON p.id=u.plan_id ORDER BY u.id DESC LIMIT 200')->fetchAll() as $r) {
            $rows .= '<tr><td>' . e($r['name']) . '<br><span class="muted">' . e($r['email']) . '</span></td>'
                . '<td>' . e($r['role']) . ' · ' . e($r['status']) . '</td><td>' . e($r['plan_name'] ?? '—') . '</td>'
                . '<td>' . number_format((int)$r['credit_balance']) . '</td>'
                . '<td><form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="admin_assign_plan">'
                . '<input type="hidden" name="user_id" value="' . (int)$r['id'] . '"><select name="plan_id">' . $planOpts . '</select>'
                . '<button class="linkbtn">Assign</button></form><br>'
                . '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="admin_adjust_credits">'
                . '<input type="hidden" name="user_id" value="' . (int)$r['id'] . '"><input name="chars" type="number" value="1000" style="width:90px">'
                . '<button class="linkbtn">± credits</button></form>'
                . ($r['role'] === 'user' ? '<br><form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="admin_toggle_user">'
                    . '<input type="hidden" name="user_id" value="' . (int)$r['id'] . '"><button class="linkbtn danger">'
                    . ($r['status'] === 'active' ? 'Suspend' : 'Reactivate') . '</button></form>' : '')
                . '</td></tr>';
        }
        layout('Admin users', '<h1>Users &amp; plans</h1><p class="muted">Assigning a plan grants its monthly characters immediately. '
            . 'Online checkout stays disabled until a payment gateway is connected and verified.</p>'
            . '<div class="tablewrap"><table><tr><th>User</th><th>Role</th><th>Plan</th><th>Credits</th><th>Actions</th></tr>' . $rows . '</table></div>', $u);
        break;
    }
    case 'admin_audit': {
        $u = require_admin();
        $rows = '';
        foreach (db()->query('SELECT a.*, u.email FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_id ORDER BY a.id DESC LIMIT 200')->fetchAll() as $r) {
            $rows .= '<tr><td>' . fmt_dt($r['created_at'], $u['timezone']) . '</td><td>' . e($r['email'] ?? 'system') . '</td>'
                . '<td>' . e($r['action']) . '</td><td>' . e(trim(($r['entity_type'] ?? '') . ' ' . ($r['entity_id'] ?? ''))) . '</td>'
                . '<td>' . e($r['details'] ?? '') . '</td></tr>';
        }
        layout('Audit log', '<h1>Audit log</h1><div class="tablewrap"><table><tr><th>When</th><th>Actor</th><th>Action</th><th>Entity</th><th>Details</th></tr>'
            . $rows . '</table></div>', $u);
        break;
    }
    default: {
        http_response_code(404);
        layout('Not found', '<h1>Page not found</h1><p><a href="index.php">Go home</a></p>', $user);
    }
}
