<?php
declare(strict_types=1);

function config(): array {
    static $c = null;
    if ($c === null) {
        $file = __DIR__ . '/../config.php';
        if (!is_file($file)) { http_response_code(500); exit("Missing config.php – copy config.sample.php and fill it in.\n"); }
        $c = require $file;
        // All dates and times in Bend's own time zone (audit trail, sign-offs, pay-by dates), whatever the server uses.
        date_default_timezone_set($c['timezone'] ?? 'Australia/Sydney');
    }
    return $c;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $c = config();
        $pdo = new PDO($c['db_dsn'], $c['db_user'], $c['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec("SET time_zone = '" . date('P') . "'");   // NOW() in the database = the same local time as PHP
    }
    return $pdo;
}

function q(string $sql, array $args = []): PDOStatement {
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}

/**
 * Write one audit entry, chained to the one before (SHA-256 over the previous fingerprint and this entry's fields).
 * The only way anything is written to audit_log. Runs in a transaction with the last row locked, so two changes at
 * the same moment can't both chain to the same predecessor.
 */
function audit_insert(?int $userId, string $module, string $action, string $table, ?int $id, string $summary, ?string $before, ?string $after, ?string $ip): void {
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $prev = $pdo->query("SELECT row_hash FROM audit_log ORDER BY id DESC LIMIT 1 FOR UPDATE")->fetchColumn() ?: str_repeat('0', 64);
        $at = date('Y-m-d H:i:s');
        $hash = audit_hash($prev, $at, $userId, $module, $action, $table, $id, $summary, $before, $after, $ip);
        q("INSERT INTO audit_log (happened_at,user_id,module,action,table_name,record_id,summary,before_json,after_json,ip,prev_hash,row_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
          [$at, $userId, $module, $action, $table, $id, mb_substr($summary, 0, 255), $before, $after, $ip, $prev, $hash]);
        if ($own) $pdo->commit();
    } catch (Throwable $e) { if ($own) $pdo->rollBack(); throw $e; }
}
function audit_hash(string $prev, string $at, ?int $userId, string $module, string $action, string $table, ?int $id, string $summary, ?string $before, ?string $after, ?string $ip): string {
    return hash('sha256', json_encode([$prev, $at, $userId, $module, $action, $table, $id, mb_substr($summary, 0, 255), $before, $after, $ip], JSON_UNESCAPED_UNICODE));
}
/**
 * Check the chain. Full check from the first entry, or – $fromCheckpoint – only the entries since the last checked point
 * (fast for the page, however long the trail gets). Rows are streamed, not loaded into memory all at once.
 * Returns ['ok'=>bool, 'count'=>entries checked, 'total'=>entries in the trail, 'first_bad'=>id|null, 'last_hash', 'last_id', 'problem', 'since'].
 */
function audit_verify(bool $fromCheckpoint = false): array {
    $prev = str_repeat('0', 64); $startId = 0; $since = null;
    if ($fromCheckpoint) {
        $cp = db()->query("SELECT * FROM audit_checkpoints ORDER BY id DESC LIMIT 1")->fetch();
        if ($cp) {
            // the checkpoint must still match the trail, or something before it changed
            $still = q("SELECT row_hash FROM audit_log WHERE id=?", [$cp['last_id']])->fetchColumn();
            if ($still !== $cp['last_hash']) return ['ok' => false, 'count' => 0, 'total' => audit_total(), 'first_bad' => (int)$cp['last_id'], 'last_hash' => $prev, 'last_id' => 0, 'problem' => 'an entry checked earlier was changed or removed', 'since' => $cp['checked_at']];
            $prev = $cp['last_hash']; $startId = (int)$cp['last_id']; $since = $cp['checked_at'];
        }
    }
    $n = 0; $lastId = $startId;
    $pdo = db(); $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $bad = null;
    try {
        $st = $pdo->prepare("SELECT * FROM audit_log WHERE id>? ORDER BY id"); $st->execute([$startId]);
        while ($r = $st->fetch()) {
            $n++;
            if ($r['prev_hash'] === null) { $bad = [(int)$r['id'], 'entry without a fingerprint']; break; }
            if ($r['prev_hash'] !== $prev) { $bad = [(int)$r['id'], 'doesn\'t follow on from the entry before (an entry was removed or inserted)']; break; }
            $h = audit_hash($r['prev_hash'], $r['happened_at'], $r['user_id'] === null ? null : (int)$r['user_id'], $r['module'], $r['action'], $r['table_name'], $r['record_id'] === null ? null : (int)$r['record_id'], $r['summary'], $r['before_json'], $r['after_json'], $r['ip']);
            if (!hash_equals($h, (string)$r['row_hash'])) { $bad = [(int)$r['id'], 'its content was changed after it was written']; break; }
            $prev = $r['row_hash']; $lastId = (int)$r['id'];
        }
        $st->closeCursor();
    } finally { $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); }
    if ($bad) return ['ok' => false, 'count' => $n, 'total' => audit_total(), 'first_bad' => $bad[0], 'last_hash' => $prev, 'last_id' => $lastId, 'problem' => $bad[1], 'since' => $since];
    if ($lastId > $startId || !$fromCheckpoint) q("INSERT INTO audit_checkpoints (last_id,last_hash,full_check) VALUES (?,?,?)", [$lastId, $prev, $fromCheckpoint ? 0 : 1]);
    return ['ok' => true, 'count' => $n, 'total' => audit_total(), 'first_bad' => null, 'last_hash' => $prev, 'last_id' => $lastId, 'problem' => '', 'since' => $since];
}
function audit_total(): int { return (int)db()->query("SELECT COUNT(*) FROM audit_log")->fetchColumn(); }
