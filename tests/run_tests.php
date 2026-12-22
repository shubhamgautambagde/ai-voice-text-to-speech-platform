<?php
declare(strict_types=1);
/**
 * Native PHP tests. Unit tests always run.
 * Integration tests run only when TEST_DB_* env vars point at a THROWAWAY MySQL DB
 * with schema+seeds imported (they create/delete their own fictional user).
 *   php tests/run_tests.php
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
$pass = 0; $fail = 0;
function check(string $name, bool $cond): void {
    global $pass, $fail;
    echo ($cond ? "PASS" : "FAIL") . "  $name\n";
    $cond ? $pass++ : $fail++;
}

/* --- pronunciation substitution --- */
$entries = [
    ['written_form' => 'Nagpur', 'spoken_form' => 'Naag-poor'],
    ['written_form' => 'Manewada', 'spoken_form' => 'Maa-nay-waa-daa'],
];
check('pronunciation whole-word', apply_pronunciation('Welcome to Nagpur!', $entries) === 'Welcome to Naag-poor!');
check('pronunciation case-insensitive', apply_pronunciation('nagpur city', $entries) === 'Naag-poor city');
check('pronunciation does not touch substrings', apply_pronunciation('Nagpuri food', $entries) === 'Nagpuri food');
check('pronunciation multiple entries', apply_pronunciation('Manewada, Nagpur', $entries) === 'Maa-nay-waa-daa, Naag-poor');

/* --- credit maths --- */
check('credits = characters', credits_for_text('Hello') === 5);
check('credits trim + minimum 1', credits_for_text('  a  ') === 1);
check('credits unicode aware', credits_for_text('नमस्ते') === 6);

/* --- integration (optional, throwaway DB only) --- */
if (getenv('TEST_DB_NAME')) {
    putenv('DB_NAME=' . getenv('TEST_DB_NAME'));
    // config is cached per-process; integration expects config.php/env to already target the test DB.
    require_once dirname(__DIR__) . '/app/services.php';
    $email = 'test-' . bin2hex(random_bytes(4)) . '@example.invalid';
    $plan = db()->query("SELECT * FROM plans WHERE slug='pro'")->fetch();
    db()->prepare('INSERT INTO users (name,email,password_hash,plan_id) VALUES (?,?,?,?)')
        ->execute(['Test User', $email, password_hash('test-password-123', PASSWORD_DEFAULT), $plan['id']]);
    $uid = (int)db()->lastInsertId();
    grant_credits($uid, 1000, 'admin_adjust', 'test grant');
    $user = db()->query("SELECT u.*, p.max_chars_per_job, p.can_download, p.can_custom_voice FROM users u JOIN plans p ON p.id=u.plan_id WHERE u.id=$uid")->fetch();

    // Preview-only voice must be rejected for downloadable jobs.
    $browserVoice = db()->query("SELECT id FROM voice_profiles WHERE provider='browser' LIMIT 1")->fetchColumn();
    [, , $err] = create_job($user, ['text' => 'Hello', 'voice_id' => (int)$browserVoice, 'project_id' => 0,
        'rate' => 1.0, 'pitch' => 1.0, 'format' => 'mp3', 'idempotency_key' => 't1']);
    check('preview-only voice rejected for download job', $err !== null);

    // Downloadable system voice (fictional provider id) + idempotency.
    db()->prepare("INSERT INTO voice_profiles (name,locale,language_name,provider,provider_voice_id,is_downloadable) VALUES ('Test Voice','en-IN','English (India)','api','test-voice',1)")->execute();
    $voiceId = (int)db()->lastInsertId();
    $input = ['text' => 'Hello Nagpur', 'voice_id' => $voiceId, 'project_id' => 0,
              'rate' => 1.0, 'pitch' => 1.0, 'format' => 'mp3', 'idempotency_key' => 'dup-key'];
    [$job1, $created1, $err1] = create_job($user, $input);
    [$job2, $created2] = create_job($user, $input);
    check('job created once', $err1 === null && $created1 && !$created2 && $job1['id'] === $job2['id']);
    $bal = (int)db()->query("SELECT credit_balance FROM users WHERE id=$uid")->fetchColumn();
    check('no duplicate charge on retry', $bal === 1000 - credits_for_text('Hello Nagpur'));

    // No provider configured in tests => clean failure + full refund.
    if (!tts_configured()) {
        $res = process_job((int)$job1['id']);
        $bal2 = (int)db()->query("SELECT credit_balance FROM users WHERE id=$uid")->fetchColumn();
        check('unconfigured provider fails cleanly + refunds', !$res['ok'] && $bal2 === 1000);
    }

    // Custom voice without consent must be blocked.
    db()->prepare("INSERT INTO voice_profiles (owner_id,name,locale,language_name,provider,provider_voice_id,is_custom,is_downloadable) VALUES (?,'My Voice','hi-IN','Hindi','api','custom-1',1,1)")
        ->execute([$uid]);
    $customId = (int)db()->lastInsertId();
    [, , $err3] = create_job($user, ['text' => 'Namaste', 'voice_id' => $customId, 'project_id' => 0,
        'rate' => 1.0, 'pitch' => 1.0, 'format' => 'mp3', 'idempotency_key' => 't-consent']);
    check('custom voice blocked without consent', $err3 !== null && str_contains($err3, 'consent'));
    db()->prepare("INSERT INTO consent_records (user_id,voice_profile_id,subject_name,relationship,attestation) VALUES (?,?,?,'self','I consent to synthetic speech with my own voice for testing.')")
        ->execute([$uid, $customId, 'Test User']);
    [, , $err4] = create_job($user, ['text' => 'Namaste', 'voice_id' => $customId, 'project_id' => 0,
        'rate' => 1.0, 'pitch' => 1.0, 'format' => 'mp3', 'idempotency_key' => 't-consent-2']);
    check('custom voice allowed with active consent', $err4 === null);

    // Cleanup fictional data.
    db()->prepare('DELETE FROM users WHERE id=?')->execute([$uid]);
    db()->prepare('DELETE FROM voice_profiles WHERE id=?')->execute([$voiceId]);
    echo "(integration data cleaned up)\n";
} else {
    echo "SKIP  integration tests (set TEST_DB_NAME + point config/env at a throwaway DB with schema+seeds)\n";
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
