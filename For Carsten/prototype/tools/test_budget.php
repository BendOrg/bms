<?php
// Checks of the budget rules against the made-up data. Run after `php tools/seed_fake_data.php` (it changes the data).
declare(strict_types=1);
require __DIR__ . '/../core/app.php';
require __DIR__ . '/../modules/budget/model.php';
$_SESSION['user_id'] = 1;
$pass = 0; $fail = 0;
function check(string $what, bool $ok) { global $pass, $fail; echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n"; $ok ? $pass++ : $fail++; }
$yid = fn($fy) => (int)q("SELECT id FROM budget_years WHERE fy=?", [$fy])->fetchColumn();
$line = function (array $c, string $code) { foreach ($c['lines'] as $l) if ($l['line_code'] === $code) return $l; return null; };
$set = fn($k, $v) => q("UPDATE policy_settings SET value=? WHERE setting_key=? ORDER BY effective_from DESC LIMIT 1", [$v, $k]);
$fy27 = $yid('FY27'); $fy28 = $yid('FY28');

echo "The carry-forward rule\n";
$c = budget_compute($fy28);
$l = $line($c, 'TT-PUMPS');
check('unspent = last year\'s budget − last year\'s actual − estimate', abs($l['unspent'] - ((float)$l['prev_budget'] - $l['spent_prev'] - (float)$l['estimate'])) < 0.005);
check('levy = new budget − unspent', abs($l['levy'] - ($l['new_total'] - $l['unspent'])) < 0.005);
check('last year\'s actual comes from last year\'s latest import, by account', abs($l['spent_prev'] - 3900) < 0.005);
$o = $line($c, 'CC-EMERG');
check('overspending last year (negative unspent) raises the levy', $o['unspent'] < 0 && $o['levy'] > $o['new_total']);
$i = $line($c, 'CW-INT');
check('income (interest) reduces the levy by its amount', abs($i['levy'] + $i['new_total']) < 0.005 && $i['kind'] === 'income');
$w = $line($c, 'CW-WATER');
q("INSERT INTO budget_adjustments (line_id,amount,reason,created_by) VALUES (?,?,?,1)", [$w['id'], 2000, 'test']);
$w2 = $line(budget_compute($fy28), 'CW-WATER');
check('an adjustment (with its reason) adds to the new budget and the levy', abs($w2['new_total'] - $w['new_total'] - 2000) < 0.005 && abs($w2['levy'] - $w['levy'] - 2000) < 0.005);
$set('budget.carry_forward', 'none');
$l2 = $line(budget_compute($fy28), 'TT-PUMPS');
check('setting "no carry-forward": levy = budget', abs($l2['levy'] - $l2['new_total']) < 0.005);
$set('budget.carry_forward', 'unspent_reduces_levy');

echo "The split\n";
$c = budget_compute($fy28);
$num = 0; $den = 0; foreach ($c['lines'] as $x) if ($x['fund_code'] === 'admin' && $x['split_mode'] === 'fixed' && $x['kind'] === 'expense') { $num += $x['new_total'] * (float)$x['split_ue']; $den += $x['new_total']; }
check('pro-rata share = the fund\'s fixed lines\' split, weighted by budget', abs($c['prorata']['admin'] - $num / $den) < 0.0001);
$p = $line($c, 'CC-ADMIN');
check('a pro-rata line uses that share', abs($p['share_ue'] - $c['prorata']['admin']) < 0.0001 && abs($p['levy_ue'] + $p['levy_hh'] - $p['levy']) < 0.011);
check('Land fund lines aren\'t levied (paid from hay and produce)', $line($c, 'LAND-SLASH')['levy'] == 0 && ($c['totals']['land']['levy'] ?? 0) == 0);
check('fund totals: levy = by unit entitlement + per household', abs($c['totals']['admin']['levy'] - $c['totals']['admin']['levy_ue'] - $c['totals']['admin']['levy_hh']) < 0.05);
q("UPDATE budget_lines SET split_ue=NULL WHERE year_id=? AND line_code='TT-ROADS'", [$fy28]);
check('a levied line without a split is flagged (and blocks proposing)', (bool)budget_compute($fy28)['warnings']);
q("UPDATE budget_lines SET split_ue=1 WHERE year_id=? AND line_code='TT-ROADS'", [$fy28]);

echo "The levy roll\n";
$r = budget_levy_roll($fy28);
foreach ($r['checks'] as $ch) check('lots add up to "' . $ch['what'] . '" within rounding (' . number_format($ch['lots'] - $ch['target'], 2) . ')', abs($ch['lots'] - $ch['target']) <= 0.10);
check('total of all lots = total to raise, within rounding', abs($r['total'] - $r['target']) <= 0.25);
$admin = $r['rates']['admin'];
check('rate per unit entitlement = UE part ÷ total unit entitlements', abs($admin['per_ue'] - $admin['ue_total'] / $r['total_ue']) < 0.000001);
check('charge per household = household part ÷ households', abs($admin['per_hh'] - $admin['hh_total'] / $r['total_hh']) < 0.000001);
$vac = null; foreach ($r['rows'] as $row) if ($row['lot']['lot_no'] === 'L17') $vac = $row;
check('a lot without a household (vacant lot 17) pays the unit-entitlement part only', $vac && $vac['households'] === 0 && $vac['waste'] == 0 && $vac['parts']['admin']['hh'] == 0 && $vac['parts']['admin']['ue'] > 0);
$dual = null; foreach ($r['rows'] as $row) if ($row['households'] === 2) { $dual = $row; break; }
check('a dual-occupancy lot pays two household charges', $dual && abs($dual['parts']['admin']['hh'] - round(2 * $admin['per_hh'], 2)) < 0.011);
$extra = false; foreach ($r['rows'] as $row) if ($row['waste'] > round($row['households'] * $r['waste_per_hh'], 2) + 100) $extra = true;
check('extra bins are paid by that household on top', $extra);
$set('levy.household_basis', 'register');
$r2 = budget_levy_roll($fy28);
check('setting "every household in the register" counts empty households too (vacant lot 17 and any empty on the count date)', $r2['total_hh'] === (int)q("SELECT COUNT(*) FROM households")->fetchColumn() && $r2['total_hh'] > $r['total_hh']);
$set('levy.household_basis', 'occupied');

echo "Adopted budgets are frozen\n";
$b = budget_levy_roll($fy27); $bc = budget_compute($fy27);
q("INSERT INTO budget_actual_imports (year_id,as_at,source,rows_count,total,imported_by) VALUES (?,?,?,?,?,1)", [$yid('FY26'), '2026-06-30', 'late correction', 1, 1]);
q("INSERT INTO budget_actual_rows VALUES (?,?,?)", [db()->lastInsertId(), '6-1100', 99999]);
q("UPDATE lots SET unit_entitlement=unit_entitlement+50 WHERE lot_no='L01'");
check('a late import or a register change doesn\'t alter the adopted levy', abs(budget_compute($fy27)['totals']['admin']['levy'] - $bc['totals']['admin']['levy']) < 0.005 && abs(budget_levy_roll($fy27)['total'] - $b['total']) < 0.005);
check('…while the draft still follows the register', abs(budget_levy_roll($fy28)['total_ue'] - $r['total_ue'] - 50) < 0.005);
q("UPDATE lots SET unit_entitlement=unit_entitlement-50 WHERE lot_no='L01'");
check('"budget now" = adopted + changes since the AGM', abs($line(budget_compute($fy27), 'CC-INS')['current'] - $line(budget_compute($fy27), 'CC-INS')['new_total'] - 600) < 0.005);

echo "Next year\n";
$c27 = budget_compute($fy27); $c28 = budget_compute($fy28);
$a = $line($c27, 'CC-INS'); $n = $line($c28, 'CC-INS');
check('last year\'s budget carried over = its budget after changes since the AGM', abs((float)$n['prev_budget'] - $a['current']) < 0.005);
check('last year\'s levy carried over = the adopted levy', abs((float)$n['prev_levy'] - $a['levy']) < 0.005);
check('line codes stay the same, so projects stay linked', (bool)q("SELECT COUNT(*) FROM projects p JOIN budget_lines l ON l.line_code=p.budget_line_code WHERE l.year_id=?", [$fy28])->fetchColumn());
$ok = false; try { budget_start_next(budget_year($fy27), ['id' => 1]); } catch (RuntimeException $e) { $ok = true; }
check('a year can\'t be started twice', $ok);

echo "Who may change what\n";
$conv = q("SELECT * FROM users WHERE username='convenor'")->fetch();
$tt = (int)q("SELECT id FROM groups_tree WHERE name='Technical Team'")->fetchColumn();
q("INSERT INTO person_groups (person_id,group_id,group_role) VALUES (?,?, 'convenor') ON DUPLICATE KEY UPDATE group_role='convenor'", [$conv['person_id'], $tt]);
$_SESSION['user_id'] = (int)$conv['id'];
$y28 = budget_year($fy28); $y27 = budget_year($fy27);
$ttLine = $line(budget_compute($fy28), 'TT-PUMPS'); $ccLine = $line(budget_compute($fy28), 'CC-RATES');
$ccConv = budget_is_convenor($conv, (int)$ccLine['group_id']);
check('a convenor may change their group\'s lines in a draft', budget_may_edit($conv, $ttLine, $y28));
check('…not another group\'s', $ccConv || !budget_may_edit($conv, $ccLine, $y28));
check('…and nobody changes an adopted budget\'s lines', !budget_may_edit($conv, $line(budget_compute($fy27), 'TT-PUMPS'), $y27));
$_SESSION['user_id'] = 1;
check('the finance team can\'t change adopted lines either', !budget_may_edit(q("SELECT * FROM users WHERE id=1")->fetch(), $line(budget_compute($fy27), 'TT-PUMPS'), $y27));

echo "Timetable\n";
$t = budget_timetable($y28);
check('steps counted back from the AGM, AGM last', end($t)['date'] === $y28['agm_date'] && $t[0]['date'] === date('Y-m-d', strtotime($y28['agm_date'] . ' -11 weeks')));

echo "Capital works plan\n";
require_once __DIR__ . '/../modules/capitalworks/model.php';
$cw = cw_compute(budget_year($fy28));
$r = null; foreach ($cw['rows'] as $x) if ($x['asset_no'] === 'A01') $r = $x;
check('replacement cost indexed by the setting from its base year', abs($r['repl_now'] - round((float)$r['replacement_cost'] * pow(1 + $cw['rate'], $cw['yr'] - (int)$r['base_year']), 2)) < 0.01);
check('contribution = per year + shortfall spread over the years left', abs($r['contribution'] - round($r['per_year'] + max(0, $r['target'] - $r['provided']) / $r['years_left'], 2)) < 0.02);
$past = null; foreach ($cw['rows'] as $x) if ($x['state'] === 'past') { $past = $x; break; }
check('an asset past its year gets no catch-up (keeps the steady amount)', $past && $past['catch_up'] == 0 && ($past['fully'] || abs($past['contribution'] - $past['per_year']) < 0.01));
q("UPDATE asset_provisions SET amount=999999 WHERE asset_id=? AND fy='opening'", [$r['id']]);
$r2 = null; foreach (cw_compute(budget_year($fy28))['rows'] as $x) if ($x['asset_no'] === 'A01') $r2 = $x;
check('a fully provided asset costs nothing', $r2['fully'] && $r2['contribution'] == 0);
$cwl = q("SELECT COUNT(*) FROM budget_lines WHERE year_id=? AND source='cw_plan'", [$fy28])->fetchColumn();
$ln = null; foreach (budget_compute($fy28)['lines'] as $x) if (($x['source'] ?? '') === 'cw_plan') { $ln = $x; break; }
check('the plan hands the budget one line per group, raised in full (no carry-forward)', $cwl > 0 && $ln && $ln['unspent'] == 0 && abs($ln['levy'] - $ln['new_total']) < 0.005);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
