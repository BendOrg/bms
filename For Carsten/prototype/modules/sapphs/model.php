<?php
// Sapphs module – helpers.
declare(strict_types=1);

const SAPPHS_KINDS = [
    'opening' => 'Opening balance', 'wh_shortfall' => 'Hours not worked', 'charge' => 'Other charge (to Bend)',
    'work_contract' => 'Work contract (paid by Bend)', 'levy' => 'BVLETS levy', 'membership' => 'BVLETS membership fee', 'adjustment' => 'Adjustment',
];
// Which kinds bring sapphs in (+) and which pay them out (−); adjustments can go either way.
const SAPPHS_SIGN = ['opening' => 1, 'wh_shortfall' => 1, 'charge' => 1, 'work_contract' => -1, 'levy' => -1, 'membership' => -1, 'adjustment' => 0];

function sa(float $x): string { return ($x < 0 ? '−' : '') . 'Sa' . number_format(abs($x), 2); }

/** Bend's balance from the BMS ledger. $recordedOnly: only what is already in BVLETS (compares with the statement). */
function sapphs_balance(?string $upTo = null, bool $recordedOnly = false): float {
    return (float)q("SELECT COALESCE(SUM(amount),0) FROM sapphs_ledger WHERE withdrawn_at IS NULL AND tx_date<=?" . ($recordedOnly ? " AND bvlets_status='recorded'" : ''), [$upTo ?? '9999-12-31'])->fetchColumn();
}

/** Movements between two dates, by kind (for the quarterly report). */
function sapphs_movements(string $from, string $to): array {
    $rows = q("SELECT kind, SUM(amount) a, COUNT(*) n FROM sapphs_ledger WHERE withdrawn_at IS NULL AND tx_date BETWEEN ? AND ? GROUP BY kind", [$from, $to])->fetchAll();
    $out = []; foreach ($rows as $r) $out[$r['kind']] = ['amount' => (float)$r['a'], 'n' => (int)$r['n']];
    return $out;
}

/** Quarter around a date, following the treasury's May–April year (quarters start May, Aug, Nov, Feb). */
function sapphs_quarter(string $date): array {
    $m = (int)substr($date, 5, 2); $y = (int)substr($date, 0, 4);
    $startM = [2, 5, 8, 11]; $sm = 11; $sy = $y;
    foreach ($startM as $s) if ($m >= $s) $sm = $s;
    if ($m < 2) { $sm = 11; $sy = $y - 1; }
    $start = sprintf('%04d-%02d-01', $sy, $sm);
    return ['start' => $start, 'end' => date('Y-m-d', strtotime("$start +3 months -1 day")), 'label' => date('M', strtotime($start)) . '–' . date('M Y', strtotime("$start +2 months"))];
}

/** Add one ledger entry (always through here, so it's audited). */
function sapphs_add(array $e, array $u): int {
    q("INSERT INTO sapphs_ledger (tx_date,kind,person_id,amount,description,period_start,project_id,decision_ref,bvlets_status,bvlets_ref,recorded_by,recorded_at,related_id,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)", [
        $e['tx_date'], $e['kind'], $e['person_id'] ?? null, $e['amount'], mb_substr($e['description'], 0, 255), $e['period_start'] ?? null, $e['project_id'] ?? null, $e['decision_ref'] ?? null,
        $e['bvlets_status'] ?? 'to_record', $e['bvlets_ref'] ?? null, ($e['bvlets_status'] ?? '') === 'recorded' ? $u['id'] : null, ($e['bvlets_status'] ?? '') === 'recorded' ? date('Y-m-d H:i:s') : null, $e['related_id'] ?? null, $u['id']]);
    $id = (int)db()->lastInsertId();
    audit('sapphs', 'add', 'sapphs_ledger', $id, SAPPHS_KINDS[$e['kind']] . ': ' . sa((float)$e['amount']) . ' – ' . $e['description'] . (!empty($e['person_id']) ? ' (' . person_name((int)$e['person_id']) . ')' : ''));
    return $id;
}
