<?php
// Work hours: periods, what people owe and what they did.
// Every number comes from the policy settings in force at the start of the period.
// There are no fallback numbers in the code: a missing setting stops with a clear message.
declare(strict_types=1);

/** A setting that must exist (no hidden default). Empty string = "not set". */
function req_setting(string $key, string $onDate): string {
    $v = setting($key, $onDate);
    if ($v === null) {
        http_response_code(500);
        page('Policy setting missing', '<p class="flash">The policy setting <b>' . h($key) . '</b> has no value for ' . fmt_date($onDate) . '. Add it under <a href="' . h(url('core', 'policy')) . '">Policy settings</a>.</p>');
        exit;
    }
    return $v;
}
function req_num(string $key, string $onDate): float { return (float)req_setting($key, $onDate); }
function opt_num(string $key, string $onDate): ?float { $v = req_setting($key, $onDate); return $v === '' ? null : (float)$v; }
function roles_owing_on(string $onDate): array { return array_filter(array_map('trim', explode(',', req_setting('wh.roles_owing', $onDate)))); }

/** The period containing $date: ['start'=>..., 'end'=>..., 'label'=>...]. */
function wh_period(string $date): array {
    $len = (int)req_num('wh.period_months', $date);
    $starts = array_map('intval', array_filter(explode(',', req_setting('wh.period_starts', $date))));
    sort($starts);
    $y = (int)substr($date, 0, 4); $m = (int)substr($date, 5, 2);
    $sm = null;
    foreach ($starts as $s) if ($s <= $m) $sm = $s;
    if ($sm === null) { $sm = end($starts); $y--; }
    $start = sprintf('%04d-%02d-01', $y, $sm);
    $end = date('Y-m-d', strtotime("$start +$len months -1 day"));
    return ['start' => $start, 'end' => $end, 'label' => date('M Y', strtotime($start)) . ' – ' . date('M Y', strtotime($end))];
}
function wh_next_period(array $p): array { return wh_period(date('Y-m-d', strtotime($p['end'] . ' +1 day'))); }
function wh_previous_period(array $p): array { return wh_period(date('Y-m-d', strtotime($p['start'] . ' -1 day'))); }

function days_between(string $a, string $b): int { return $b < $a ? 0 : (int)round((strtotime($b) - strtotime($a)) / 86400) + 1; }
function d_max(string ...$d): string { return max($d); }
function d_min(string ...$d): string { return min($d); }
function add_years(string $date, float $years): string { return date('Y-m-d', strtotime($date . ' +' . (int)$years . ' years')); }

/** Number of days covered by a list of [from,to] intervals, overlaps counted once. */
function union_days(array $iv): int {
    usort($iv, fn($a, $b) => strcmp($a[0], $b[0]));
    $days = 0; $curA = null; $curB = null;
    foreach ($iv as [$a, $b]) {
        if ($b < $a) continue;
        if ($curA === null) { [$curA, $curB] = [$a, $b]; continue; }
        if ($a <= date('Y-m-d', strtotime("$curB +1 day"))) { $curB = max($curB, $b); }
        else { $days += days_between($curA, $curB); [$curA, $curB] = [$a, $b]; }
    }
    if ($curA !== null) $days += days_between($curA, $curB);
    return $days;
}

/** The window in which a person counts as an adult who owes hours, within the period; null if none. */
function owing_window(array $person, array $p, array &$notes): ?array {
    $s = $p['start'];
    $adultAge = opt_num('wh.adult_age', $s);
    $exemptAge = opt_num('wh.exempt_from_age', $s);
    $from = $p['start']; $to = $p['end'];
    if (!$person['birth_date']) { $notes[] = 'birthdate missing – counted as an adult'; return [$from, $to]; }
    if ($adultAge !== null) {
        $adultFrom = add_years($person['birth_date'], $adultAge);
        if ($adultFrom > $p['end']) { $notes[] = 'under ' . (int)$adultAge . ' (listed under their carer)'; return null; }
        if ($adultFrom > $p['start']) { $from = $adultFrom; $notes[] = 'turns ' . (int)$adultAge . ' on ' . fmt_date($adultFrom); }
    }
    if ($exemptAge !== null) {
        $exFrom = add_years($person['birth_date'], $exemptAge);
        if ($exFrom <= $p['start']) { $notes[] = (int)$exemptAge . ' or over'; return null; }
        if ($exFrom <= $p['end']) { $to = date('Y-m-d', strtotime("$exFrom -1 day")); $notes[] = 'turns ' . (int)$exemptAge . ' on ' . fmt_date($exFrom); }
    }
    return [$from, $to];
}

/**
 * What one person owes in a period – in one lot ($lotId) or overall (null).
 * Only roles that owe hours count (setting); days in several households of the same lot count once.
 */
function wh_expected(array $person, array $p, ?int $lotId = null): array {
    $s = $p['start'];
    $perMonth = req_num('wh.hours_per_adult_month', $s);
    $months = req_num('wh.period_months', $s);
    $owing = roles_owing_on($s);
    $periodDays = days_between($p['start'], $p['end']);
    $notes = [];
    $win = owing_window($person, $p, $notes);
    if ($win === null) return ['expected' => 0.0, 'days' => 0, 'notes' => $notes];
    [$from, $to] = $win;

    $iv = []; $tempOnly = false;
    $sql = "SELECT o.role, o.moved_in, o.moved_out FROM occupancies o JOIN households hh ON hh.id=o.household_id
            WHERE o.person_id=? AND o.moved_in<=? AND (o.moved_out IS NULL OR o.moved_out>=?)" . ($lotId ? " AND hh.lot_id=" . (int)$lotId : '');
    foreach (q($sql, [$person['id'], $to, $from])->fetchAll() as $o) {
        if (!in_array($o['role'], $owing, true)) { $tempOnly = true; continue; }
        $iv[] = [d_max($from, $o['moved_in']), d_min($to, $o['moved_out'] ?? $to)];
    }
    $days = union_days($iv);
    if ($days === 0 && $tempOnly) $notes[] = 'staying temporarily (visitor or house-sitter) – no hours owed here';
    elseif ($days > 0 && $days < $periodDays && !array_filter($notes, fn($n) => str_starts_with($n, 'turns'))) $notes[] = 'part of the period (' . $days . ' days)';

    // Exemptions (decision only, no reasons), never more than the days lived here.
    $exDays = 0.0;
    foreach (q("SELECT * FROM wh_exemptions WHERE person_id=? AND from_date<=? AND (to_date IS NULL OR to_date>=?)", [$person['id'], $to, $from])->fetchAll() as $e) {
        $exDays += $e['share'] * days_between(d_max($from, $e['from_date']), d_min($to, $e['to_date'] ?? $to));
        $notes[] = ($e['share'] < 1 ? 'partly exempt' : 'exempt') . ' (' . $e['decision_ref'] . ')';
    }
    $counted = max(0, $days - min($exDays, $days));
    return ['expected' => round($perMonth * $months * $counted / $periodDays, 2), 'days' => $days, 'notes' => $notes];
}

/** Hours credited to a person in a period: counted (listed or closed tasks) and waiting (own ideas not yet agreed). */
function wh_done(int $personId, array $p): array {
    $r = q("SELECT COALESCE(SUM(CASE WHEN t.status IN ('listed','closed') THEN e.hours END),0) AS counted,
                   COALESCE(SUM(CASE WHEN t.status='waiting' THEN e.hours END),0) AS waiting
            FROM wh_entries e JOIN tasks t ON t.id=e.task_id
            WHERE e.withdrawn_at IS NULL AND e.credit_to_id=? AND (e.count_in_period=? OR (e.count_in_period IS NULL AND e.work_date BETWEEN ? AND ?))", [$personId, $p['start'], $p['start'], $p['end']])->fetch();
    return ['counted' => (float)$r['counted'], 'waiting' => (float)$r['waiting']];
}

/** Days in the period with nobody who owes hours living on the lot. */
function lot_vacant_days(int $lotId, array $p): int {
    $owing = roles_owing_on($p['start']);
    $in = implode(',', array_map(fn($r) => db()->quote($r), $owing ?: ['-']));
    $iv = [];
    foreach (q("SELECT o.moved_in, o.moved_out FROM occupancies o JOIN households hh ON hh.id=o.household_id
                WHERE hh.lot_id=? AND o.role IN ($in) AND o.moved_in<=? AND (o.moved_out IS NULL OR o.moved_out>=?)", [$lotId, $p['end'], $p['start']])->fetchAll() as $o) {
        $iv[] = [d_max($p['start'], $o['moved_in']), d_min($p['end'], $o['moved_out'] ?? $p['end'])];
    }
    return days_between($p['start'], $p['end']) - union_days($iv);
}

/** One line per lot for a period: who owes what, what was done, the shortfall and who's billed. */
function wh_period_overview(array $p): array {
    $s = $p['start'];
    $rate = req_num('wh.rate_dollars', $s);
    $offset = req_setting('wh.household_offset', $s) === '1';
    $orgMode = req_setting('wh.org_billing', $s);            // all_hours | shortfall | residents | none
    $orgRate = opt_num('wh.org_rate', $s) ?? $rate;
    $passMode = req_setting('wh.org_passon', $s);            // worked | received | none
    $passTo = req_setting('wh.org_passon_to', $s);
    $billTo = req_setting('wh.bill_to', $s);
    $perMonth = req_num('wh.hours_per_adult_month', $s);
    $vacantPerMonth = req_num('wh.hours_per_vacant_lot_month', $s);
    $months = req_num('wh.period_months', $s);
    $periodDays = days_between($p['start'], $p['end']);
    $rows = [];
    foreach (q("SELECT * FROM lots ORDER BY CAST(street_no AS UNSIGNED)")->fetchAll() as $lot) {
        $owner = q("SELECT lo.*, p.first_name, p.last_name, org.name AS org_name FROM lot_owners lo LEFT JOIN people p ON p.id=lo.person_id LEFT JOIN organisations org ON org.id=lo.organisation_id
                    WHERE lo.lot_id=? AND lo.owned_from<=? AND (lo.owned_to IS NULL OR lo.owned_to>=?) ORDER BY lo.owned_from DESC LIMIT 1", [$lot['id'], $p['end'], $p['end']])->fetch();
        $ownerName = $owner ? ($owner['org_name'] ?? $owner['first_name'] . ' ' . $owner['last_name']) : 'owner unknown';
        $isOrgLot = $owner && $owner['organisation_id'];
        $isOrg = $isOrgLot && $orgMode === 'all_hours';           // the organisation pays instead of the people
        $noBill = $isOrgLot && $orgMode === 'none';
        $perPersonBill = $isOrgLot ? $orgMode === 'residents' : $billTo === 'person';
        $line = ['lot' => $lot, 'bill_to' => $noBill ? 'not billed' : ($perPersonBill ? 'each person' : $ownerName), 'people' => [], 'expected' => 0.0, 'counted' => 0.0, 'waiting' => 0.0, 'short' => 0.0, 'kind' => $isOrgLot ? 'organisation' : 'residents', 'notes' => [], 'charge' => 0.0, 'passon' => 0.0, 'passon_to' => ''];
        $line['payer_id'] = ($owner && $owner['person_id'] && !$perPersonBill && !$noBill) ? (int)$owner['person_id'] : null;
        $people = q("SELECT DISTINCT p.* FROM people p JOIN occupancies o ON o.person_id=p.id JOIN households hh ON hh.id=o.household_id
                     WHERE hh.lot_id=? AND o.moved_in<=? AND (o.moved_out IS NULL OR o.moved_out>=?) ORDER BY p.carer_person_id IS NOT NULL, p.last_name", [$lot['id'], $p['end'], $p['start']])->fetchAll();
        $hhShort = []; // household id => [expected, counted] for sharing within a household
        foreach ($people as $pp) {
            $eLot = wh_expected($pp, $p, (int)$lot['id']);
            $d = wh_done((int)$pp['id'], $p);
            // Someone who owed hours in two lots this period: their hours are shared between the lots in the same proportion.
            $share = 1.0;
            if ($eLot['expected'] > 0) {
                $eAll = wh_expected($pp, $p);
                if ($eAll['expected'] > $eLot['expected']) { $share = $eLot['expected'] / $eAll['expected']; $eLot['notes'][] = 'also owed hours in another lot this period'; }
            }
            $counted = $eLot['expected'] > 0 ? round($d['counted'] * $share, 2) : 0.0;
            $waiting = $eLot['expected'] > 0 ? round($d['waiting'] * $share, 2) : 0.0;
            if ($eLot['expected'] == 0 && $d['counted'] > 0) $eLot['notes'][] = fmt_h($d['counted']) . ' h counted where they owe hours';
            $short = max(0, $eLot['expected'] - $counted);
            if ($isOrg || $noBill) $short = 0; // the organisation pays for all hours instead, or nothing is billed
            $line['people'][] = ['person' => $pp, 'expected' => $eLot['expected'], 'counted' => $counted, 'waiting' => $waiting, 'short' => $short, 'notes' => $eLot['notes']];
            $line['expected'] += $eLot['expected']; $line['counted'] += $counted; $line['waiting'] += $waiting; $line['short'] += $short;
            if ($offset && $eLot['expected'] > 0) {
                $hid = (int)q("SELECT o.household_id FROM occupancies o JOIN households hh ON hh.id=o.household_id WHERE o.person_id=? AND hh.lot_id=? ORDER BY o.moved_out IS NULL DESC, o.moved_in DESC LIMIT 1", [$pp['id'], $lot['id']])->fetchColumn();
                $hhShort[$hid][0] = ($hhShort[$hid][0] ?? 0) + $eLot['expected'];
                $hhShort[$hid][1] = ($hhShort[$hid][1] ?? 0) + $counted;
            }
        }
        if ($offset && !$isOrg && !$noBill) $line['short'] = array_sum(array_map(fn($x) => max(0, $x[0] - $x[1]), $hhShort));

        // Vacant days: the (non-organisation) owner owes the vacant-lot hours for that share of the period.
        $vacant = lot_vacant_days((int)$lot['id'], $p);
        if ($vacant > 0 && $owner && $owner['person_id'] && !$isOrgLot) {
            $exp = round($vacantPerMonth * $months * $vacant / $periodDays, 2);
            $already = array_values(array_filter($line['people'], fn($x) => (int)$x['person']['id'] === (int)$owner['person_id']));
            $d = wh_done((int)$owner['person_id'], $p);
            $counted = $already ? max(0, $d['counted'] - $already[0]['counted']) : $d['counted']; // hours not already used for a home lot
            $short = max(0, $exp - $counted);
            $line['people'][] = ['person' => ['id' => $owner['person_id'], 'first_name' => $owner['first_name'], 'last_name' => $owner['last_name']], 'expected' => $exp, 'counted' => min($counted, $exp), 'waiting' => $d['waiting'], 'short' => $short,
                                 'notes' => [$vacant === $periodDays ? 'owner of a vacant lot' : 'owner – lot without residents for ' . $vacant . ' days']];
            $line['expected'] += $exp; $line['counted'] += min($counted, $exp); $line['waiting'] += $d['waiting']; $line['short'] += $short;
            if ($vacant === $periodDays) $line['kind'] = 'vacant';
        }
        if ($isOrgLot) {
            $hh = (int)q("SELECT COUNT(*) FROM households WHERE lot_id=?", [$lot['id']])->fetchColumn();
            $labels = ['all_hours' => 'the organisation pays for all hours owed', 'shortfall' => 'the organisation pays for hours not worked', 'residents' => 'each resident is billed for their own shortfall', 'none' => 'not billed'];
            $line['notes'][] = ($labels[$orgMode] ?? $orgMode) . ' (policy setting)';
            if ($isOrg) {
                $line['org_hours'] = $hh * $perMonth * $months;
                $line['notes'][] = $hh . ' households × ' . fmt_h($perMonth) . ' × ' . fmt_h($months) . ' = ' . fmt_h($line['org_hours']) . ' h at $' . fmt_h($orgRate);
                $line['charge'] = round($line['org_hours'] * $orgRate, 2);
            } elseif (!$noBill) {
                $line['charge'] = round($line['short'] * $orgRate, 2);
            }
            // Pass-on (e.g. to BENCH): only from what the organisation lot actually brings in.
            if ($passMode === 'worked' && !$noBill) $line['passon'] = round(min($line['counted'], $line['expected'] ?: $line['counted']) * $orgRate, 2);
            if ($passMode === 'received') $line['passon'] = $line['charge'];
            if ($isOrg && $passMode === 'worked') $line['passon'] = round(min($line['counted'], $line['org_hours']) * $orgRate, 2);
            if ($line['passon'] > 0) { $line['passon_to'] = $passTo; $line['notes'][] = 'pass on $' . number_format($line['passon'], 2) . ' to ' . $passTo; }
        } else {
            $line['charge'] = round($line['short'] * $rate, 2);
        }
        $rows[] = $line;
    }
    return $rows;
}

/** For "My hours": what someone owes overall – their home lots plus any vacant lot they own. */
function wh_my_expected(array $person, array $p): array {
    $e = wh_expected($person, $p);
    foreach (q("SELECT l.id, l.street_no FROM lot_owners lo JOIN lots l ON l.id=lo.lot_id WHERE lo.person_id=? AND lo.owned_from<=? AND (lo.owned_to IS NULL OR lo.owned_to>=?)", [$person['id'], $p['end'], $p['start']])->fetchAll() as $l) {
        $vacant = lot_vacant_days((int)$l['id'], $p);
        if ($vacant > 0) {
            $e['expected'] += round(req_num('wh.hours_per_vacant_lot_month', $p['start']) * req_num('wh.period_months', $p['start']) * $vacant / days_between($p['start'], $p['end']), 2);
            $e['notes'] = array_values(array_filter($e['notes'], fn($n) => !str_starts_with($n, 'staying temporarily')));
            $e['notes'][] = 'owner of lot ' . $l['street_no'] . ($vacant < days_between($p['start'], $p['end']) ? ', without residents for ' . $vacant . ' days' : ', which has no residents');
        }
    }
    return $e;
}

function task_options(?int $selected = null, bool $includeWaitingOf = false, ?int $personId = null): string {
    $html = '';
    foreach (q("SELECT g.id, COALESCE(CONCAT(pg.name, ' › ', g.name), g.name) AS gname FROM groups_tree g LEFT JOIN groups_tree pg ON pg.id=g.parent_id ORDER BY gname")->fetchAll() as $g) {
        $tasks = q("SELECT t.id, t.name, p.name AS pname, t.status FROM tasks t JOIN projects p ON p.id=t.project_id WHERE p.group_id=? AND p.status='active' AND t.board=0 AND (t.status='listed'" . ($includeWaitingOf && $personId ? " OR (t.status='waiting' AND t.proposed_by=" . (int)$personId . ")" : '') . ") ORDER BY p.name, t.name", [$g['id']])->fetchAll();
        if (!$tasks) continue;
        $html .= '<optgroup label="' . h($g['gname']) . '">';
        foreach ($tasks as $t) $html .= '<option value="' . (int)$t['id'] . '"' . ($selected === (int)$t['id'] ? ' selected' : '') . '>' . h('T' . $t['id'] . ' · ' . $t['pname'] . ': ' . $t['name']) . ($t['status'] === 'waiting' ? ' (waiting)' : '') . '</option>';
        $html .= '</optgroup>';
    }
    return $html;
}

function fmt_h(float $h): string { return rtrim(rtrim(number_format($h, 2, '.', ''), '0'), '.'); }

function progress(float $done, float $expected, float $waiting = 0): string {
    $pct = $expected > 0 ? min(100, round($done / $expected * 100)) : 100;
    $wpct = $expected > 0 ? min(100 - $pct, round($waiting / $expected * 100)) : 0;
    return '<div class="progress" role="img" aria-label="' . fmt_h($done) . ' of ' . fmt_h($expected) . ' hours"><span class="done" style="width:' . $pct . '%"></span><span class="wait" style="width:' . $wpct . '%"></span></div>';
}

/** May this person count hours in the period before or after the one worked in? Per setting wh.carry_over. */
function wh_carry_allowed(int $personId, array $p): bool {
    $mode = req_setting('wh.carry_over', $p['start']);
    if ($mode === 'everyone') return true;
    if ($mode !== 'vacant_nonresident') return false;
    // owns a lot (personally) that stands vacant during the period, and doesn't live on it
    foreach (q("SELECT lot_id FROM lot_owners WHERE person_id=? AND owned_from<=? AND (owned_to IS NULL OR owned_to>=?)", [$personId, $p['end'], $p['start']])->fetchAll() as $o) {
        $livesThere = q("SELECT COUNT(*) FROM occupancies o JOIN households hh ON hh.id=o.household_id WHERE o.person_id=? AND hh.lot_id=? AND o.moved_in<=? AND (o.moved_out IS NULL OR o.moved_out>=?)", [$personId, $o['lot_id'], $p['end'], $p['start']])->fetchColumn();
        if (!$livesThere && lot_vacant_days((int)$o['lot_id'], $p) > 0) return true;
    }
    return false;
}

/** The person's role in a group: 'convenor', 'member' or null. */
function group_role_of(?int $personId, int $groupId): ?string {
    if (!$personId) return null;
    $r = q("SELECT group_role FROM person_groups WHERE person_id=? AND group_id=?", [$personId, $groupId])->fetchColumn();
    return $r ?: null;
}

/** Who may say yes or no to an own idea, or add tasks to a group's list (setting wh.task_approver). Returns [allowed, reason]. */
function wh_may_decide(array $u, int $groupId, string $approver, ?int $proposedBy = null): array {
    $pid = isset($u['person_id']) ? (int)$u['person_id'] : null;
    if ($proposedBy && $pid === $proposedBy) return [false, 'You proposed this, so someone else decides.'];
    $role = group_role_of($pid, $groupId);
    if ($approver === 'convenor') return $role === 'convenor' ? [true, ''] : [false, 'Waiting for the group\'s convenor.'];
    if (in_array($approver, ['two_members', 'meeting'], true)) return $role ? [true, ''] : [false, 'Only members of this group can decide.'];
    return [false, 'The approval setting has an unknown value.'];
}

/**
 * Possible double entries for a new line, before it is saved. Returns plain-language reasons (empty = none).
 * Checked across online and paper entries, whoever entered them; withdrawn entries don't count.
 */
function wh_double_check(int $worker, int $credit, string $date, int $taskId, float $hours, int $maxDay = 16): array {
    $why = [];
    $same = q("SELECT e.hours, e.worker_id, e.credit_to_id, ps.ref FROM wh_entries e LEFT JOIN wh_paper_sheets ps ON ps.id=e.paper_sheet_id
               WHERE e.withdrawn_at IS NULL AND e.work_date=? AND e.task_id=? AND (e.worker_id=? OR e.credit_to_id=?)", [$date, $taskId, $worker, $credit])->fetchAll();
    foreach ($same as $x) {
        $src = $x['ref'] ? ' (paper sheet ' . $x['ref'] . ')' : ' (online)';
        if ((int)$x['worker_id'] === $worker && abs((float)$x['hours'] - $hours) < 0.001) $why[] = 'exactly these hours are already recorded' . $src;
        elseif ((int)$x['worker_id'] === $worker) $why[] = fmt_h((float)$x['hours']) . ' h on the same task and day are already recorded' . $src . ' – a correction, or extra time?';
        else $why[] = person_name((int)$x['worker_id']) . ' already recorded ' . fmt_h((float)$x['hours']) . ' h on the same task and day counting for ' . person_name((int)$x['credit_to_id']) . $src . ' – the same work twice?';
    }
    $day = (float)q("SELECT COALESCE(SUM(hours),0) FROM wh_entries WHERE withdrawn_at IS NULL AND worker_id=? AND work_date=?", [$worker, $date])->fetchColumn();
    if ($day + $hours > $maxDay) $why[] = 'with this line, ' . person_name($worker) . ' would have ' . fmt_h($day + $hours) . ' h on one day';
    return array_values(array_unique($why));
}

/** Groups of entries in a period that look like the same work twice (same day and task, for the same person), not yet confirmed. */
function wh_period_doubles(array $p): array {
    $groups = q("SELECT e.credit_to_id, e.work_date, e.task_id, COUNT(*) n FROM wh_entries e WHERE e.withdrawn_at IS NULL AND e.work_date BETWEEN ? AND ?
                 GROUP BY e.credit_to_id, e.work_date, e.task_id HAVING n>1 AND SUM(e.dup_reviewed_by IS NULL) > 0 ORDER BY e.work_date", [$p['start'], $p['end']])->fetchAll();
    $out = [];
    foreach ($groups as $g) {
        $out[] = ['key' => $g, 'entries' => q("SELECT e.*, t.name AS tname, w.first_name wf, w.last_name wl, ps.ref, us.username FROM wh_entries e JOIN tasks t ON t.id=e.task_id JOIN people w ON w.id=e.worker_id
                  LEFT JOIN wh_paper_sheets ps ON ps.id=e.paper_sheet_id LEFT JOIN users us ON us.id=e.entered_by
                  WHERE e.withdrawn_at IS NULL AND e.credit_to_id=? AND e.work_date=? AND e.task_id=? ORDER BY e.id", [$g['credit_to_id'], $g['work_date'], $g['task_id']])->fetchAll()];
    }
    // days with more hours than possible
    $long = q("SELECT worker_id, work_date, SUM(hours) h FROM wh_entries WHERE withdrawn_at IS NULL AND work_date BETWEEN ? AND ? GROUP BY worker_id, work_date HAVING h>16", [$p['start'], $p['end']])->fetchAll();
    return ['groups' => $out, 'long_days' => $long];
}

/**
 * Who pays what for a period, one line per payer and lot: the owner (per lot), each person, or an organisation –
 * following the bill-to and organisation settings. 'currency' is the payer's choice in force at the period's end
 * (people only; organisations pay dollars). Used by the Xero file (dollars) and the sapphs charges (sapphs).
 */
function wh_billing_lines(array $p): array {
    $rateD = req_num('wh.rate_dollars', $p['start']); $rateS = req_num('wh.rate_sapphs', $p['start']);
    $out = [];
    $choice = fn(?int $pid) => $pid ? payment_choice($pid, $p['end'])['currency'] : 'dollars';
    foreach (wh_period_overview($p) as $r) {
        $lotTxt = 'lot ' . $r['lot']['lot_no'] . ' (house ' . $r['lot']['street_no'] . ')';
        if ($r['bill_to'] === 'not billed') continue;
        if ($r['kind'] === 'organisation' && $r['bill_to'] !== 'each person') {
            if ($r['charge'] > 0) $out[] = ['payer_id' => null, 'payer' => $r['bill_to'], 'currency' => 'dollars', 'hours' => (float)($r['org_hours'] ?? $r['short']), 'dollars' => (float)$r['charge'], 'sapphs' => null, 'desc' => $lotTxt . (!empty($r['org_hours']) ? ': ' . fmt_h($r['org_hours']) . ' h for all households' : ': ' . fmt_h($r['short']) . ' h not worked')];
            continue;
        }
        if ($r['bill_to'] === 'each person') {
            foreach ($r['people'] as $pp) {
                if ($pp['short'] <= 0) continue;
                $pid = (int)$pp['person']['id']; $c = $choice($pid);
                $out[] = ['payer_id' => $pid, 'payer' => $pp['person']['first_name'] . ' ' . $pp['person']['last_name'], 'currency' => $c, 'hours' => (float)$pp['short'], 'dollars' => round($pp['short'] * $rateD, 2), 'sapphs' => round($pp['short'] * $rateS, 2), 'desc' => $lotTxt . ': ' . fmt_h($pp['expected']) . ' h owed, ' . fmt_h($pp['counted']) . ' h done'];
            }
        } elseif ($r['short'] > 0) {
            $c = $choice($r['payer_id']);
            $who = implode(', ', array_map(fn($pp) => $pp['person']['first_name'] . ' ' . fmt_h($pp['short']) . ' h', array_filter($r['people'], fn($pp) => $pp['short'] > 0)));
            $out[] = ['payer_id' => $r['payer_id'], 'payer' => $r['bill_to'], 'currency' => $c, 'hours' => (float)$r['short'], 'dollars' => (float)$r['charge'], 'sapphs' => round($r['short'] * $rateS, 2), 'desc' => $lotTxt . ': ' . fmt_h($r['short']) . ' h not worked (' . $who . ')'];
        }
    }
    return $out;
}

/** A person's choice for paying unworked hours on a date: dollars unless they chose sapphs. */
function payment_choice(int $personId, string $onDate): array {
    $r = q("SELECT currency, lets_account, from_date FROM payment_choices WHERE person_id=? AND from_date<=? ORDER BY from_date DESC, id DESC LIMIT 1", [$personId, $onDate])->fetch();
    return $r ?: ['currency' => 'dollars', 'lets_account' => null, 'from_date' => null];
}

/** Earliest work date that can still be recorded today (cut-off setting wh.cutoff_days; empty = previous period stays open). */
function wh_earliest_date(string $today): string {
    $cur = wh_period($today); $prev = wh_previous_period($cur);
    $raw = req_setting('wh.cutoff_days', $today);
    return ($raw === '' || strtotime($prev['end'] . ' +' . (int)$raw . ' days') >= strtotime($today)) ? $prev['start'] : $cur['start'];
}

/** The project for a group's stand-alone jobs ("General jobs"), made the first time it's needed. */
function wh_general_project(int $groupId): int {
    $id = q("SELECT id FROM projects WHERE group_id=? AND name='General jobs'", [$groupId])->fetchColumn();
    if ($id) return (int)$id;
    q("INSERT INTO projects (group_id,name) VALUES (?, 'General jobs')", [$groupId]);
    return (int)db()->lastInsertId();
}

// Job board nudge (setting wh.board_nudge): only when someone still has hours to go and there are open jobs.
// Worded as an invitation – not every job suits everyone.
function wh_board_nudge(float $toGo, string $onDate): string {
    if ($toGo <= 0 || req_setting('wh.board_nudge', $onDate) !== '1') return '';
    $j = q("SELECT COUNT(*) AS n, COALESCE(SUM(est_hours),0) AS h FROM tasks WHERE board=1 AND board_state='open'")->fetch();
    if (!$j['n']) return '';
    $n = (int)$j['n'];
    return '<div class="nudge"><span><b>' . $n . ' job' . ($n == 1 ? '' : 's') . ' on the job board</b>'
        . ($j['h'] > 0 ? ' – about ' . fmt_h((float)$j['h']) . ' hours' : '') . '. Have a look if ' . ($n == 1 ? 'it suits' : 'any suit') . ' you.</span>'
        . ' <a class="btn small" href="' . h(url('workhours', 'board')) . '">See the jobs</a></div>';
}
