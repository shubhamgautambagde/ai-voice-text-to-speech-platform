<?php
declare(strict_types=1);
/** Cron worker: process queued synthesis jobs (safety net if inline processing was interrupted).
 *  Suggested crontab (every minute): * * * * * php /path/to/scripts/cron/process_jobs.php >> storage/logs/cron.log 2>&1
 *  Also expires stale consent records' effect is enforced at read time; this marks them for reporting. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
require_once dirname(__DIR__, 2) . '/app/services.php';

db()->exec("UPDATE consent_records SET status='expired' WHERE status='active' AND expires_at IS NOT NULL AND expires_at <= UTC_TIMESTAMP()");
// Jobs stuck in processing >15 min (crashed worker): fail + refund rather than hang forever.
$stuck = db()->query("SELECT * FROM synthesis_jobs WHERE status='processing' AND started_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE")->fetchAll();
foreach ($stuck as $job) { fail_job($job, 'worker_timeout', 'Processing timed out; credits refunded.'); echo "job {$job['id']}: timed out, refunded\n"; }

$ids = db()->query("SELECT id FROM synthesis_jobs WHERE status='queued' ORDER BY id LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);
foreach ($ids as $id) {
    $res = process_job((int)$id);
    echo "job $id: {$res['message']}\n";
}
if (!$ids && !$stuck) echo "queue empty\n";
