<?php
// Budget & levies – the rules. Pages are in controller.php; every number on them comes from here.
//
//   unspent    = last year's budget − last year's actual − estimate to year end          (expense lines)
//   levy       = new budget (+ adjustments) − unspent                                     (setting budget.carry_forward)
//              = − new budget                                                              (income lines, e.g. interest)
//   split      = fixed share by unit entitlement per line, or "pro-rata": the fund's overall share of the fixed lines
//   levy roll  = per levied fund: unit-entitlement part ÷ total unit entitlements → rate per unit,
//                household part ÷ households → charge per household; plus waste per household and extra bins.
declare(strict_types=1);
require_once __DIR__ . '/../register/model.php';
require_once __DIR__ . '/../workhours/model.php';   // req_setting(), people helpers

function bmoney(float $x): string { return ($x < 0 ? '−' : '') . '$' . number_format(abs($x), 2); }
function bmoney0(float $x): string { return ($x < 0 ? '−' : '') . '$' . number_format(abs($x), 0); }

function budget_year(int $id): ?array { $y = q("SELECT * FROM budget_years WHERE id=?", [$id])->fetch(); return $y ?: null; }
/** The year a date falls in (Bend's year runs May–April). */
function budget_year_for(string $date): ?array { $y = q("SELECT * FROM budget_years WHERE start_date<=? AND end_date>=?", [$date, $date])->fetch(); return $y ?: null; }
function budget_prev_year(array $y): ?array { $p = q("SELECT * FROM budget_years WHERE end_date<? ORDER BY end_date DESC LIMIT 1", [$y['start_date']])->fetch(); return $p ?: null; }
function budget_funds(): array { return q("SELECT * FROM funds ORDER BY sort")->fetchAll(PDO::FETCH_UNIQUE); }

/** Latest actuals import for a year: ['as_at'=>…, 'by_account'=>[code=>amount], 'import'=>row] or null. */
function budget_actuals(int $yearId): ?array {
    $imp = q("SELECT * FROM budget_actual_imports WHERE year_id=? ORDER BY imported_at DESC, id DESC LIMIT 1", [$yearId])->fetch();
    if (!$imp) return null;
    $by = [];
    foreach (q("SELECT account_code, amount FROM budget_actual_rows WHERE import_id=?", [$imp['id']])->fetchAll() as $r) $by[$r['account_code']] = (float)$r['amount'];
    return ['as_at' => $imp['as_at'], 'by_account' => $by, 'import' => $imp];
}

/** The frozen snapshot of what the AGM adopted (null while a draft or if none was frozen). */
function budget_adopted_snapshot(array $y): ?array {
    if (!in_array($y['status'], ['adopted', 'closed'], true)) return null;
    $j = q("SELECT snapshot_json FROM budget_versions WHERE year_id=? AND label LIKE 'Adopted%' ORDER BY number DESC, id DESC LIMIT 1", [$y['id']])->fetchColumn();
    return $j ? json_decode($j, true) : null;
}

/** Changes after the AGM, per line: + moved in, − moved out. */
function budget_changes_by_line(int $yearId): array {
    $c = [];
    foreach (q("SELECT * FROM budget_changes WHERE year_id=?", [$yearId])->fetchAll() as $r) {
        $c[(int)$r['to_line_id']] = ($c[(int)$r['to_line_id']] ?? 0) + (float)$r['amount'];
        if ($r['from_line_id']) $c[(int)$r['from_line_id']] = ($c[(int)$r['from_line_id']] ?? 0) - (float)$r['amount'];
    }
    return $c;
}

/**
 * Every line of a year with all derived figures, plus totals per fund and per group.
 * Rules are read from the dated settings in force at the year's start.
 */
function budget_compute(int $yearId): array {
    $y = budget_year($yearId);
    $on = $y['start_date'];
    $carry = req_setting('budget.carry_forward', $on);          // unspent_reduces_levy | none
    $basis = req_setting('budget.prorata_basis', $on);          // budget | levy
    $prev = budget_prev_year($y);
    $prevAct = $prev ? budget_actuals((int)$prev['id']) : null;  // last year's actuals = "spent" while preparing this year
    $thisAct = budget_actuals($yearId);                          // this year's actuals, for budget against actual
    $changes = budget_changes_by_line($yearId);
    $adj = [];
    foreach (q("SELECT a.line_id, SUM(a.amount) s FROM budget_adjustments a JOIN budget_lines l ON l.id=a.line_id WHERE l.year_id=? GROUP BY a.line_id", [$yearId])->fetchAll() as $r) $adj[(int)$r['line_id']] = (float)$r['s'];
    $lines = q("SELECT l.*, g.name AS group_name, g.parent_id AS group_parent, pg.name AS parent_name FROM budget_lines l JOIN groups_tree g ON g.id=l.group_id LEFT JOIN groups_tree pg ON pg.id=g.parent_id
                WHERE l.year_id=? ORDER BY COALESCE(pg.name, g.name), g.parent_id IS NOT NULL, g.name, l.sort, l.name", [$yearId])->fetchAll();
    $warnings = [];

    // pass 1: budget, unspent, levy per line
    foreach ($lines as &$l) {
        $l['adjustments'] = $adj[(int)$l['id']] ?? 0.0;
        $l['new_total'] = round((float)$l['new_budget'] + $l['adjustments'], 2);
        $l['spent_prev'] = ($prevAct && $l['account_code'] !== null) ? ($prevAct['by_account'][$l['account_code']] ?? 0.0) : 0.0;
        if ($l['kind'] === 'income') {
            $l['unspent'] = 0.0;
            $l['levy'] = -$l['new_total'];                       // income reduces what has to be raised
        } elseif (($l['source'] ?? null) === 'cw_plan') {
            $l['unspent'] = 0.0;                                  // a contribution from the capital works plan is saving: raised in full
            $l['levy'] = $l['new_total'];
        } else {
            $l['unspent'] = round((float)$l['prev_budget'] - $l['spent_prev'] - (float)$l['estimate'], 2);
            $l['levy'] = $carry === 'unspent_reduces_levy' ? round($l['new_total'] - $l['unspent'], 2) : $l['new_total'];
        }
        $l['current'] = round($l['new_total'] + ($changes[(int)$l['id']] ?? 0), 2);   // budget after changes since the AGM
        $l['actual'] = ($thisAct && $l['account_code'] !== null) ? ($thisAct['by_account'][$l['account_code']] ?? 0.0) : null;
    }
    unset($l);

    // pro-rata share per fund: the overall split of the lines that have their own split
    $funds = budget_funds(); $prorata = [];
    foreach ($funds as $code => $f) {
        $num = 0.0; $den = 0.0;
        foreach ($lines as $l) if ($l['fund_code'] === $code && $l['split_mode'] === 'fixed' && $l['kind'] === 'expense' && $l['split_ue'] !== null) {
            $base = $basis === 'levy' ? $l['levy'] : $l['new_total'];
            $num += $base * (float)$l['split_ue']; $den += $base;
        }
        $prorata[$code] = $den != 0 ? $num / $den : null;
    }

    // pass 2: split
    $tot = []; $groups = [];
    foreach ($lines as &$l) {
        if (!$funds[$l['fund_code']]['levied']) {   // e.g. Land fund: paid from hay and produce, nothing levied
            $l['levy'] = 0.0; $l['share_ue'] = null; $l['levy_ue'] = 0.0; $l['levy_hh'] = 0.0; $l['not_levied'] = true;
        }
        $share = !empty($l['not_levied']) ? null : ($l['split_mode'] === 'prorata' ? $prorata[$l['fund_code']] : ($l['split_ue'] === null ? null : (float)$l['split_ue']));
        if ($share === null && $funds[$l['fund_code']]['levied']) $warnings[] = 'Line "' . $l['name'] . '" has no split' . ($l['split_mode'] === 'prorata' ? ' (no lines in its fund have their own split to take the pro-rata share from)' : '') . '.';
        if (empty($l['not_levied'])) {
            $l['share_ue'] = $share;
            $s = $share ?? 0.0;
            $l['levy_ue'] = round($l['levy'] * $s, 2); $l['levy_hh'] = round($l['levy'] - $l['levy_ue'], 2);
        }
        $fc = $l['fund_code'];
        $tot[$fc] ??= ['budget' => 0.0, 'income' => 0.0, 'levy' => 0.0, 'levy_ue' => 0.0, 'levy_hh' => 0.0, 'current' => 0.0, 'actual' => 0.0, 'prev_budget' => 0.0, 'prev_levy' => 0.0];
        if ($l['kind'] === 'income') $tot[$fc]['income'] += $l['new_total']; else $tot[$fc]['budget'] += $l['new_total'];
        foreach (['levy', 'levy_ue', 'levy_hh', 'current', 'prev_budget', 'prev_levy'] as $k) $tot[$fc][$k] += (float)$l[$k];
        $tot[$fc]['actual'] += (float)($l['actual'] ?? 0);
        $gk = (int)$l['group_id'];
        $groups[$gk] ??= ['name' => ($l['parent_name'] ? $l['parent_name'] . ' › ' : '') . $l['group_name'], 'budget' => 0.0, 'levy' => 0.0, 'current' => 0.0, 'actual' => 0.0, 'lines' => 0];
        $groups[$gk]['budget'] += $l['kind'] === 'income' ? 0 : $l['new_total']; $groups[$gk]['levy'] += $l['levy'];
        $groups[$gk]['current'] += $l['kind'] === 'income' ? 0 : $l['current']; $groups[$gk]['actual'] += $l['kind'] === 'income' ? 0 : (float)($l['actual'] ?? 0); $groups[$gk]['lines']++;
    }
    unset($l);
    // Adopted years: the figures the AGM adopted are frozen – later imports or setting changes don't alter them.
    $frozen = budget_adopted_snapshot($y);
    if ($frozen) {
        $fz = array_column($frozen['lines'], null, 'line_code');
        $tot = []; $groups = [];
        foreach ($lines as &$l) {
            if (isset($fz[$l['line_code']])) foreach (['prev_budget', 'prev_levy', 'spent_prev', 'estimate', 'unspent', 'new_budget', 'adjustments', 'new_total', 'levy', 'levy_ue', 'levy_hh', 'share_ue'] as $k) if (array_key_exists($k, $fz[$l['line_code']])) $l[$k] = $fz[$l['line_code']][$k];
            $l['frozen'] = isset($fz[$l['line_code']]);
            $l['current'] = round((float)$l['new_total'] + ($changes[(int)$l['id']] ?? 0), 2);
            $fc = $l['fund_code'];
            $tot[$fc] ??= ['budget' => 0.0, 'income' => 0.0, 'levy' => 0.0, 'levy_ue' => 0.0, 'levy_hh' => 0.0, 'current' => 0.0, 'actual' => 0.0, 'prev_budget' => 0.0, 'prev_levy' => 0.0];
            if ($l['kind'] === 'income') $tot[$fc]['income'] += $l['new_total']; else $tot[$fc]['budget'] += $l['new_total'];
            foreach (['levy', 'levy_ue', 'levy_hh', 'current', 'prev_budget', 'prev_levy'] as $k) $tot[$fc][$k] += (float)$l[$k];
            $tot[$fc]['actual'] += (float)($l['actual'] ?? 0);
            $gk = (int)$l['group_id'];
            $groups[$gk] ??= ['name' => ($l['parent_name'] ? $l['parent_name'] . ' › ' : '') . $l['group_name'], 'budget' => 0.0, 'levy' => 0.0, 'current' => 0.0, 'actual' => 0.0, 'lines' => 0];
            $groups[$gk]['budget'] += $l['kind'] === 'income' ? 0 : $l['new_total']; $groups[$gk]['levy'] += $l['levy'];
            $groups[$gk]['current'] += $l['kind'] === 'income' ? 0 : $l['current']; $groups[$gk]['actual'] += $l['kind'] === 'income' ? 0 : (float)($l['actual'] ?? 0); $groups[$gk]['lines']++;
        }
        unset($l);
        $prorata = $frozen['prorata'] ?? $prorata; $warnings = [];
    }
    return ['year' => $y, 'frozen' => (bool)$frozen, 'lines' => $lines, 'funds' => $funds, 'totals' => $tot, 'groups' => $groups, 'prorata' => $prorata, 'warnings' => $warnings,
            'actuals_as_at' => $thisAct['as_at'] ?? null, 'prev_actuals_as_at' => $prevAct['as_at'] ?? null, 'prev' => $prev, 'carry' => $carry];
}

/** Households counted for the levy on the year's count date, per lot (setting levy.household_basis). */
function budget_households(array $y): array {
    $basis = req_setting('levy.household_basis', $y['start_date']);   // occupied | register
    $date = $y['households_date'] ?: $y['start_date'];
    $out = [];
    foreach (q("SELECT id FROM lots")->fetchAll(PDO::FETCH_COLUMN) as $lotId) {
        if ($basis === 'register') $ids = q("SELECT id FROM households WHERE lot_id=?", [$lotId])->fetchAll(PDO::FETCH_COLUMN);
        else $ids = q("SELECT DISTINCT hh.id FROM households hh JOIN occupancies o ON o.household_id=hh.id
                       WHERE hh.lot_id=? AND o.role NOT IN ('visitor','housesitter') AND o.moved_in<=? AND (o.moved_out IS NULL OR o.moved_out>=?)", [$lotId, $date, $date])->fetchAll(PDO::FETCH_COLUMN);
        $out[(int)$lotId] = array_map('intval', $ids);
    }
    return $out;
}

/**
 * The levy roll: rates per fund and one amount per lot, with a check that the lots add back up to the totals.
 * Uses the adopted (or current draft) figures of the year.
 */
function budget_levy_roll(int $yearId): array {
    $c = budget_compute($yearId); $y = $c['year'];
    $frozen = budget_adopted_snapshot($y);
    if ($frozen && isset($frozen['roll'])) return budget_levy_roll_frozen($c, $frozen);
    $hh = budget_households($y);
    $lots = q("SELECT l.*, lo.person_id AS owner_person, lo.organisation_id AS owner_org, COALESCE(org.name, CONCAT(p.first_name,' ',p.last_name)) AS owner_name
               FROM lots l LEFT JOIN lot_owners lo ON lo.lot_id=l.id AND lo.owned_from<=? AND (lo.owned_to IS NULL OR lo.owned_to>=?)
               LEFT JOIN people p ON p.id=lo.person_id LEFT JOIN organisations org ON org.id=lo.organisation_id ORDER BY CAST(l.street_no AS UNSIGNED)", [$y['start_date'], $y['start_date']])->fetchAll();
    $totalUe = array_sum(array_map(fn($l) => (float)$l['unit_entitlement'], $lots));
    $totalHh = array_sum(array_map('count', $hh));
    $rates = [];
    foreach ($c['funds'] as $code => $f) {
        if (!$f['levied']) continue;
        $t = $c['totals'][$code] ?? ['levy_ue' => 0, 'levy_hh' => 0];
        $rates[$code] = ['name' => $f['name'], 'ue_total' => round($t['levy_ue'], 2), 'hh_total' => round($t['levy_hh'], 2),
                         'per_ue' => $totalUe ? $t['levy_ue'] / $totalUe : 0, 'per_hh' => $totalHh ? $t['levy_hh'] / $totalHh : 0];
    }
    $extras = [];
    foreach (q("SELECT household_id, SUM(amount) a FROM waste_extras WHERE year_id=? GROUP BY household_id", [$yearId])->fetchAll() as $e) $extras[(int)$e['household_id']] = (float)$e['a'];
    $wasteShared = (float)$y['waste_total'] - (float)$y['waste_na_share'] - array_sum($extras);
    $wastePerHh = $totalHh ? $wasteShared / $totalHh : 0;
    $rows = []; $sum = ['ue' => [], 'hh' => [], 'waste' => 0.0, 'total' => 0.0];
    foreach ($lots as $l) {
        $ue = (float)$l['unit_entitlement']; $n = count($hh[(int)$l['id']] ?? []);
        $r = ['lot' => $l, 'households' => $n, 'parts' => [], 'waste' => 0.0, 'extras' => 0.0];
        foreach ($rates as $code => $rt) {
            $r['parts'][$code] = ['ue' => round($ue * $rt['per_ue'], 2), 'hh' => round($n * $rt['per_hh'], 2)];
            $sum['ue'][$code] = ($sum['ue'][$code] ?? 0) + $r['parts'][$code]['ue']; $sum['hh'][$code] = ($sum['hh'][$code] ?? 0) + $r['parts'][$code]['hh'];
        }
        foreach ($hh[(int)$l['id']] ?? [] as $hid) $r['extras'] += $extras[$hid] ?? 0;
        $r['waste'] = round($n * $wastePerHh + $r['extras'], 2);
        $r['total'] = round(array_sum(array_map(fn($p) => $p['ue'] + $p['hh'], $r['parts'])) + $r['waste'], 2);
        $sum['waste'] += $r['waste']; $sum['total'] += $r['total'];
        $rows[] = $r;
    }
    // check: what the lots add up to against what had to be raised (rounding to the cent can leave a few cents)
    $target = array_sum(array_map(fn($rt) => $rt['ue_total'] + $rt['hh_total'], $rates)) + $wasteShared + array_sum($extras);
    $checks = [];
    foreach ($rates as $code => $rt) {
        $checks[] = ['what' => $rt['name'] . ' by unit entitlement', 'target' => $rt['ue_total'], 'lots' => round($sum['ue'][$code] ?? 0, 2)];
        $checks[] = ['what' => $rt['name'] . ' per household', 'target' => $rt['hh_total'], 'lots' => round($sum['hh'][$code] ?? 0, 2)];
    }
    $checks[] = ['what' => 'Waste (shared + extra bins)', 'target' => round($wasteShared + array_sum($extras), 2), 'lots' => round($sum['waste'], 2)];
    $notInRoll = 0.0;   // a household part can't be raised if there are no households, etc.
    if (!$totalHh) foreach ($rates as $rt) $notInRoll += $rt['hh_total'];
    return ['year' => $y, 'compute' => $c, 'rates' => $rates, 'rows' => $rows, 'total_ue' => $totalUe, 'total_hh' => $totalHh, 'waste_per_hh' => $wastePerHh,
            'waste_shared' => $wasteShared, 'extras' => $extras, 'target' => round($target, 2), 'total' => round($sum['total'], 2), 'checks' => $checks, 'not_in_roll' => $notInRoll];
}

/** Everything about a year as data – frozen in versions. */
function budget_snapshot(int $yearId): array {
    $c = budget_compute($yearId);
    $lr = budget_levy_roll($yearId);
    return ['taken_at' => date('Y-m-d H:i:s'), 'year' => $c['year'], 'carry' => $c['carry'], 'prorata' => $c['prorata'], 'totals' => $c['totals'],
            'lines' => array_map(fn($l) => array_intersect_key($l, array_flip(['line_code', 'name', 'group_name', 'parent_name', 'fund_code', 'account_code', 'kind', 'split_mode', 'share_ue', 'prev_budget', 'prev_levy', 'spent_prev', 'estimate', 'unspent', 'new_budget', 'adjustments', 'new_total', 'levy', 'levy_ue', 'levy_hh', 'special', 'note'])), $c['lines']),
            'rates' => $lr['rates'], 'waste_per_hh' => $lr['waste_per_hh'], 'levy_total' => $lr['total'],
            'roll' => array_map(fn($r) => ['lot_no' => $r['lot']['lot_no'], 'street_no' => $r['lot']['street_no'], 'owner' => $r['lot']['owner_name'], 'ue' => (float)$r['lot']['unit_entitlement'], 'households' => $r['households'], 'parts' => $r['parts'], 'waste' => $r['waste'], 'total' => $r['total']], $lr['rows'])];
}

/** Who may change a line: finance/admin while not adopted; the group's (or parent group's) convenor while in draft. */
function budget_may_edit(array $u, array $line, array $y): bool {
    if ($y['status'] === 'adopted' || $y['status'] === 'closed') return false;
    if (can('budget.manage')) return true;
    if ($y['status'] !== 'draft') return false;
    return budget_is_convenor($u, (int)$line['group_id']);
}
function budget_is_convenor(array $u, int $groupId): bool {
    if (empty($u['person_id'])) return false;
    $parent = q("SELECT parent_id FROM groups_tree WHERE id=?", [$groupId])->fetchColumn();
    return (bool)q("SELECT COUNT(*) FROM person_groups WHERE person_id=? AND group_role='convenor' AND group_id IN (?, ?)", [$u['person_id'], $groupId, $parent ?: $groupId])->fetchColumn();
}

/** The year's timetable, counted back from the AGM (setting budget.timetable: "weeks:step|weeks:step"). */
function budget_timetable(array $y): array {
    if (!$y['agm_date']) return [];
    $out = [];
    foreach (array_filter(explode('|', req_setting('budget.timetable', $y['start_date']))) as $step) {
        [$w, $what] = array_map('trim', explode(':', $step, 2)) + [1 => ''];
        $out[] = ['date' => date('Y-m-d', strtotime($y['agm_date'] . ' -' . (int)$w . ' weeks')), 'what' => $what, 'weeks' => (int)$w];
    }
    $out[] = ['date' => $y['agm_date'], 'what' => 'AGM adopts the budget and levies', 'weeks' => 0];
    usort($out, fn($a, $b) => strcmp($a['date'], $b['date']));
    return $out;
}

/** Start next year's budget from this one: same lines and codes, last year's budget and levy carried over. */
function budget_start_next(array $prevYear, array $u): int {
    $start = date('Y-m-d', strtotime($prevYear['end_date'] . ' +1 day'));
    $end = date('Y-m-d', strtotime("$start +1 year -1 day"));
    $fy = 'FY' . substr(date('Y', strtotime($end)), 2);
    if (q("SELECT COUNT(*) FROM budget_years WHERE fy=?", [$fy])->fetchColumn()) throw new RuntimeException("$fy already exists.");
    // AGM: third week of May (Level 2 answer) – a suggestion, editable
    $may1 = strtotime(date('Y', strtotime($start)) . '-05-01'); $sat = strtotime('saturday this week', $may1); if ($sat < $may1) $sat = strtotime('+1 week', $sat);
    $agm = date('Y-m-d', strtotime('+2 weeks', $sat));
    q("INSERT INTO budget_years (fy,start_date,end_date,agm_date,status,households_date,waste_total,waste_na_share,created_by) VALUES (?,?,?,?,?,?,?,?,?)",
      [$fy, $start, $end, $agm, 'draft', $start, $prevYear['waste_total'], $prevYear['waste_na_share'], $u['id']]);
    $newId = (int)db()->lastInsertId();
    $c = budget_compute((int)$prevYear['id']);
    $ins = db()->prepare("INSERT INTO budget_lines (year_id,line_code,group_id,name,fund_code,account_code,kind,split_mode,split_ue,prev_budget,prev_levy,estimate,new_budget,special,note,sort,source) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    foreach ($c['lines'] as $l) {
        if ($l['special'] && $l['note'] && stripos((string)$l['note'], 'one-off') !== false) continue;  // one-off special projects aren't carried over
        // last year's budget = its budget after any changes since its AGM; new budget starts at the same figure for the group to change
        $ins->execute([$newId, $l['line_code'], $l['group_id'], $l['name'], $l['fund_code'], $l['account_code'], $l['kind'], $l['split_mode'], $l['split_ue'], $l['current'], $l['levy'], 0, $l['current'], $l['special'], null, $l['sort'], $l['source'] ?? null]);
    }
    foreach (q("SELECT * FROM waste_extras WHERE year_id=?", [$prevYear['id']])->fetchAll() as $e) q("INSERT INTO waste_extras (year_id,household_id,amount,note) VALUES (?,?,?,?)", [$newId, $e['household_id'], $e['amount'], $e['note']]);
    audit('budget', 'start_year', 'budget_years', $newId, "Budget $fy started from {$prevYear['fy']} (" . count($c['lines']) . ' lines carried over)');
    return $newId;
}

/** The levy roll as adopted (frozen): exactly what was invoiced, whatever has changed in the register since. */
function budget_levy_roll_frozen(array $c, array $fz): array {
    $rows = []; $total = 0.0; $sumUe = []; $sumHh = []; $sumW = 0.0; $ue = 0.0; $hh = 0;
    $lots = q("SELECT * FROM lots")->fetchAll(PDO::FETCH_UNIQUE);
    $byNo = []; foreach ($lots as $id => $l) $byNo[$l['lot_no']] = $l + ['id' => $id];
    foreach ($fz['roll'] as $r) {
        $lot = ($byNo[$r['lot_no']] ?? ['id' => 0, 'lot_no' => $r['lot_no'], 'street_no' => $r['street_no']]);
        $lot['unit_entitlement'] = $r['ue']; $lot['owner_name'] = $r['owner'];
        $rows[] = ['lot' => $lot, 'households' => (int)$r['households'], 'parts' => $r['parts'], 'waste' => (float)$r['waste'], 'extras' => 0.0, 'total' => (float)$r['total']];
        $total += (float)$r['total']; $sumW += (float)$r['waste']; $ue += (float)$r['ue']; $hh += (int)$r['households'];
        foreach ($r['parts'] as $code => $p) { $sumUe[$code] = ($sumUe[$code] ?? 0) + $p['ue']; $sumHh[$code] = ($sumHh[$code] ?? 0) + $p['hh']; }
    }
    $checks = [];
    foreach ($fz['rates'] as $code => $rt) {
        $checks[] = ['what' => $rt['name'] . ' by unit entitlement', 'target' => $rt['ue_total'], 'lots' => round($sumUe[$code] ?? 0, 2)];
        $checks[] = ['what' => $rt['name'] . ' per household', 'target' => $rt['hh_total'], 'lots' => round($sumHh[$code] ?? 0, 2)];
    }
    $checks[] = ['what' => 'Waste (shared + extra bins)', 'target' => round($sumW, 2), 'lots' => round($sumW, 2)];
    return ['year' => $c['year'], 'compute' => $c, 'rates' => $fz['rates'], 'rows' => $rows, 'total_ue' => $ue, 'total_hh' => $hh, 'waste_per_hh' => (float)$fz['waste_per_hh'],
            'waste_shared' => $sumW, 'extras' => [], 'target' => round(array_sum(array_map(fn($ch) => $ch['target'], $checks)), 2), 'total' => round($total, 2), 'checks' => $checks, 'not_in_roll' => 0, 'frozen' => true];
}
