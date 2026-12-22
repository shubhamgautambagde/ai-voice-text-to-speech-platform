<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/** Active, unexpired consent exists for this custom voice + owner? */
function consent_is_active(int $userId, int $voiceId): bool
{
    $st = db()->prepare("SELECT COUNT(*) FROM consent_records
        WHERE user_id = ? AND voice_profile_id = ? AND status = 'active'
          AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())");
    $st->execute([$userId, $voiceId]);
    return (int)$st->fetchColumn() > 0;
}

/** Voice usable by this user? Returns [voiceRow|null, errorMessage|null]. */
function usable_voice(array $user, int $voiceId): array
{
    $st = db()->prepare('SELECT * FROM voice_profiles WHERE id = ? AND is_active = 1');
    $st->execute([$voiceId]);
    $v = $st->fetch();
    if (!$v) return [null, 'That voice is not available.'];
    if ($v['owner_id'] !== null && (int)$v['owner_id'] !== (int)$user['id'] && $user['role'] !== 'admin') {
        return [null, 'That voice is not available.']; // no existence leak for other users' voices
    }
    if ((int)$v['is_custom'] === 1 && !consent_is_active((int)$v['owner_id'], (int)$v['id'])) {
        return [null, 'Custom voice blocked: no active consent record. Add/renew consent first.'];
    }
    return [$v, null];
}

/**
 * Create a synthesis job and reserve credits atomically.
 * Same (user, idempotency_key) returns the existing job WITHOUT charging again.
 * Returns [jobRow, createdBool, errorMessage|null].
 */
function create_job(array $user, array $input): array
{
    $pdo = db();
    $text = trim((string)$input['text']);
    $voiceId = (int)$input['voice_id'];
    $idem = mb_substr(trim((string)$input['idempotency_key']), 0, 80);
    if ($text === '') return [null, false, 'Enter some text first.'];
    if ($idem === '') $idem = bin2hex(random_bytes(16));

    // Idempotent replay (double-click / retry) — never double-charge.
    $st = $pdo->prepare('SELECT * FROM synthesis_jobs WHERE user_id = ? AND idempotency_key = ?');
    $st->execute([$user['id'], $idem]);
    if ($existing = $st->fetch()) return [$existing, false, null];

    [$voice, $err] = usable_voice($user, $voiceId);
    if ($err) return [null, false, $err];
    if ((int)$voice['is_downloadable'] !== 1 || $voice['provider'] !== 'api') {
        return [null, false, 'This is a preview-only device voice. Downloadable audio needs a provider voice (Admin > Voices) and a configured TTS API.'];
    }
    if (empty($user['can_download'])) {
        return [null, false, 'Your current plan does not include downloads. Upgrade or ask the admin to assign a plan.'];
    }
    $maxChars = (int)($user['max_chars_per_job'] ?? 1000);
    if (mb_strlen($text) > $maxChars) return [null, false, "Text is longer than your plan limit of {$maxChars} characters per job."];

    // Pronunciation substitution happens before synthesis; stored text is what is sent.
    $st = $pdo->prepare('SELECT written_form, spoken_form FROM pronunciation_entries
                         WHERE user_id = ? AND is_active = 1 AND (locale IS NULL OR locale = ?)');
    $st->execute([$user['id'], $voice['locale']]);
    $spokenText = apply_pronunciation($text, $st->fetchAll());
    $credits = credits_for_text($spokenText);

    $pdo->beginTransaction();
    try {
        // Lock the user row so parallel requests cannot overspend the balance.
        $st = $pdo->prepare('SELECT credit_balance FROM users WHERE id = ? FOR UPDATE');
        $st->execute([$user['id']]);
        $balance = (int)$st->fetchColumn();
        if ($balance < $credits) {
            $pdo->rollBack();
            return [null, false, "Not enough character credits: need {$credits}, balance is {$balance}."];
        }
        $pdo->prepare('INSERT INTO synthesis_jobs
            (user_id, project_id, voice_profile_id, input_text, char_count, credits_charged, rate, pitch, output_format, idempotency_key)
            VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$user['id'], $input['project_id'] ?: null, $voiceId, $spokenText, mb_strlen($spokenText),
                       $credits, $input['rate'], $input['pitch'], $input['format'], $idem]);
        $jobId = (int)$pdo->lastInsertId();
        $newBalance = $balance - $credits;
        $pdo->prepare('UPDATE users SET credit_balance = ? WHERE id = ?')->execute([$newBalance, $user['id']]);
        $pdo->prepare("INSERT INTO usage_ledger (user_id, job_id, entry_type, chars_delta, balance_after, note)
                       VALUES (?,?,'reserve',?,?,?)")
            ->execute([$user['id'], $jobId, -$credits, $newBalance, 'Synthesis job reserved']);
        $pdo->commit();
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // Unique-key race on idempotency: return the winner's job, uncharged for us.
        $st = $pdo->prepare('SELECT * FROM synthesis_jobs WHERE user_id = ? AND idempotency_key = ?');
        $st->execute([$user['id'], $idem]);
        if ($existing = $st->fetch()) return [$existing, false, null];
        throw $ex;
    }
    $st = $pdo->prepare('SELECT * FROM synthesis_jobs WHERE id = ?');
    $st->execute([$jobId]);
    audit((int)$user['id'], 'job.create', 'synthesis_job', $jobId, $credits . ' chars');
    return [$st->fetch(), true, null];
}

/** Refund a job's reserved credits exactly once (only from queued/processing -> failed/cancelled). */
function refund_job(array $job, string $note): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT credit_balance FROM users WHERE id = ? FOR UPDATE');
        $st->execute([$job['user_id']]);
        $balance = (int)$st->fetchColumn() + (int)$job['credits_charged'];
        $pdo->prepare('UPDATE users SET credit_balance = ? WHERE id = ?')->execute([$balance, $job['user_id']]);
        $pdo->prepare("INSERT INTO usage_ledger (user_id, job_id, entry_type, chars_delta, balance_after, note)
                       VALUES (?,?,'refund',?,?,?)")
            ->execute([$job['user_id'], $job['id'], (int)$job['credits_charged'], $balance, $note]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
}

function fail_job(array $job, string $code, string $message): void
{
    // Conditional update = refund happens only for the caller that wins the transition.
    $st = db()->prepare("UPDATE synthesis_jobs SET status='failed', error_code=?, error_message=?, completed_at=UTC_TIMESTAMP()
                         WHERE id=? AND status IN ('queued','processing')");
    $st->execute([$code, mb_substr($message, 0, 500), $job['id']]);
    if ($st->rowCount() === 1) refund_job($job, 'Refund: ' . $code);
}

/**
 * Process one queued job through the configured provider.
 * No provider configured -> job fails cleanly as provider_not_configured + refund.
 * Audio is never fabricated.
 */
function process_job(int $jobId): array
{
    $pdo = db();
    $st = $pdo->prepare("UPDATE synthesis_jobs SET status='processing', started_at=UTC_TIMESTAMP(), attempts=attempts+1
                         WHERE id=? AND status='queued'");
    $st->execute([$jobId]);
    if ($st->rowCount() !== 1) return ['ok' => false, 'message' => 'Job is not queued (already processed or cancelled).'];

    $st = $pdo->prepare('SELECT j.*, v.provider_voice_id, v.is_custom, v.owner_id AS voice_owner
                         FROM synthesis_jobs j JOIN voice_profiles v ON v.id = j.voice_profile_id WHERE j.id = ?');
    $st->execute([$jobId]);
    $job = $st->fetch();

    // Consent may have been revoked after queueing — re-check before synthesis.
    if ((int)$job['is_custom'] === 1 && !consent_is_active((int)$job['voice_owner'], (int)$job['voice_profile_id'])) {
        fail_job($job, 'consent_revoked', 'Consent for this custom voice is no longer active.');
        return ['ok' => false, 'message' => 'Blocked: consent no longer active. Credits refunded.'];
    }
    if (!tts_configured()) {
        fail_job($job, 'provider_not_configured', 'No TTS provider is configured yet. Preview still works in the browser.');
        return ['ok' => false, 'message' => 'No TTS provider configured — job failed cleanly and credits were refunded.'];
    }
    if (empty($job['provider_voice_id'])) {
        fail_job($job, 'voice_not_configured', 'This voice has no provider voice ID.');
        return ['ok' => false, 'message' => 'Voice has no provider voice ID. Credits refunded.'];
    }

    $t = app_config()['tts'];
    $payload = json_encode([
        'model' => $t['model'],
        'input' => $job['input_text'],
        'voice' => $job['provider_voice_id'],
        'response_format' => $job['output_format'],
        'speed' => (float)$job['rate'],
    ]);
    $ch = curl_init($t['endpoint']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => (int)($t['timeout'] ?? 60),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $t['api_key']],
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    $isAudio = $status >= 200 && $status < 300 && is_string($body) && strlen($body) > 100
        && (str_starts_with($ctype, 'audio/') || str_starts_with($ctype, 'application/octet-stream'));
    if (!$isAudio) {
        // Do not store provider error bodies verbatim (may echo input); keep a safe summary.
        fail_job($job, 'provider_error', 'Provider returned HTTP ' . $status . ($curlErr ? ' (' . $curlErr . ')' : '') . '.');
        return ['ok' => false, 'message' => 'Provider error (HTTP ' . $status . '). Credits refunded.'];
    }

    $ext = $job['output_format'] === 'wav' ? 'wav' : 'mp3';
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    $dir = APP_ROOT . '/storage/private/audio';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    if (file_put_contents($dir . '/' . $name, $body) === false) {
        fail_job($job, 'storage_error', 'Could not store generated audio.');
        return ['ok' => false, 'message' => 'Storage error. Credits refunded.'];
    }
    $pdo->prepare('INSERT INTO audio_assets (user_id, job_id, storage_name, original_label, mime_type, byte_size)
                   VALUES (?,?,?,?,?,?)')
        ->execute([$job['user_id'], $job['id'], $name, 'speech-' . $job['id'] . '.' . $ext,
                   $ext === 'wav' ? 'audio/wav' : 'audio/mpeg', strlen($body)]);
    $pdo->prepare("UPDATE synthesis_jobs SET status='completed', completed_at=UTC_TIMESTAMP(), error_code=NULL, error_message=NULL WHERE id=?")
        ->execute([$job['id']]);
    audit((int)$job['user_id'], 'job.complete', 'synthesis_job', (int)$job['id']);
    return ['ok' => true, 'message' => 'Audio generated and saved to your library.'];
}

function grant_credits(int $userId, int $chars, string $type, string $note): int
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT credit_balance FROM users WHERE id = ? FOR UPDATE');
        $st->execute([$userId]);
        $balance = (int)$st->fetchColumn() + $chars;
        $pdo->prepare('UPDATE users SET credit_balance = ? WHERE id = ?')->execute([$balance, $userId]);
        $pdo->prepare('INSERT INTO usage_ledger (user_id, entry_type, chars_delta, balance_after, note) VALUES (?,?,?,?,?)')
            ->execute([$userId, $type, $chars, $balance, $note]);
        $pdo->commit();
        return $balance;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
}
