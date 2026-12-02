<?php
// Checks the audit trail's fingerprint chain from the first entry to the last.
//   php tools/verify_audit.php                 → intact or where it breaks
//   php tools/verify_audit.php <fingerprint>   → also confirms an earlier noted fingerprint (e.g. from last month's
//                                                finance report) is still in the chain – so the trail wasn't rebuilt.
// Run nightly from cron (e.g. 23 3 * * *) – the Audit trail page itself only checks entries since the last check.
// Exit code 0 = intact, 1 = broken or noted fingerprint missing. Can run from cron and email on failure.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/../core/db.php';
config();
$v = audit_verify();
if (!$v['ok']) { echo "BROKEN at entry {$v['first_bad']}: {$v['problem']}\n"; exit(1); }
echo "Intact: {$v['total']} entries (full check). Latest fingerprint (entry " . ($v['last_id'] ?? 0) . "): {$v['last_hash']}\n";
if (!empty($argv[1])) {
    $row = q("SELECT id, happened_at FROM audit_log WHERE row_hash=?", [strtolower(trim($argv[1]))])->fetch();
    if (!$row) { echo "Noted fingerprint NOT found – the trail may have been rebuilt since it was noted.\n"; exit(1); }
    echo "Noted fingerprint found: entry {$row['id']} ({$row['happened_at']}) – nothing before it has changed.\n";
}
exit(0);
