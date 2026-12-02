<?php
// Checks for the rules added on 2 Dec 2026: carry-over, group approvals, AER first/final, shared credit, battery readings, holidays.
// Run after `php tools/seed_fake_data.php`.
require __DIR__ . '/../core/app.php';
require __DIR__ . '/../modules/register/model.php';
require __DIR__ . '/../modules/workhours/model.php';
require __DIR__ . '/../modules/electricity/calc.php';
require __DIR__ . '/../modules/electricity/model.php';
require __DIR__ . '/../modules/sapphs/model.php';
$pass = 0; $fail = 0;
function check(string $what, bool $ok) { global $pass, $fail; echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n"; $ok ? $pass++ : $fail++; }
$set = fn($k, $v) => q("UPDATE policy_settings SET value=? WHERE setting_key=? ORDER BY effective_from DESC LIMIT 1", [$v, $k]);

echo "Work hours – carry-over\n";
$p = wh_period('2026-10-15');
$own17 = (int)q("SELECT person_id FROM lot_owners lo JOIN lots l ON l.id=lo.lot_id WHERE l.lot_no='L17' AND lo.owned_to IS NULL")->fetchColumn();
$resident = (int)q("SELECT o.person_id FROM occupancies o WHERE o.role='owner' AND o.moved_out IS NULL AND o.person_id<>? LIMIT 1", [$own17])->fetchColumn();
check('owner of vacant lot 17 (house-sitting elsewhere) may carry over', wh_carry_allowed($own17, $p));
check('resident owner may not (policy: vacant non-resident owners only)', !wh_carry_allowed($resident, $p));
$set('wh.carry_over', 'everyone');  check('setting "everyone" allows the resident', wh_carry_allowed($resident, $p));
$set('wh.carry_over', 'none');      check('setting "nobody" blocks the lot-17 owner', !wh_carry_allowed($own17, $p));
$set('wh.carry_over', 'vacant_nonresident');
$task = (int)q("SELECT id FROM tasks WHERE status='listed' LIMIT 1")->fetchColumn();
$next = wh_next_period($p);
$before = wh_done($own17, $p)['counted']; $beforeN = wh_done($own17, $next)['counted'];
q("INSERT INTO wh_entries (worker_id,credit_to_id,task_id,work_date,hours,entered_by,count_in_period) VALUES (?,?,?,?,?,1,?)", [$own17, $own17, $task, '2026-10-20', 3, $next['start']]);
check('hours moved to next period don\'t count in the period worked', abs(wh_done($own17, $p)['counted'] - $before) < 0.001);
check('… and do count in the next period', abs(wh_done($own17, $next)['counted'] - $beforeN - 3) < 0.001);

echo "Work hours – who says yes\n";
$conv = q("SELECT * FROM users WHERE username='convenor'")->fetch();
$neigh = q("SELECT * FROM users WHERE username='neighbour'")->fetch();
$groups = q("SELECT DISTINCT p.group_id, (SELECT person_id FROM person_groups WHERE group_id=p.group_id AND group_role='convenor') AS c FROM projects p ORDER BY p.group_id")->fetchAll();
$gMine = null; $gOther = null; foreach ($groups as $g) { if ((int)$g['c'] === (int)$conv['person_id']) $gMine ??= (int)$g['group_id']; else $gOther ??= (int)$g['group_id']; }
check('convenor may decide for their group', wh_may_decide($conv, $gMine, 'convenor')[0]);
check('convenor may not decide for a group they don\'t convene', !wh_may_decide($conv, $gOther, 'convenor')[0]);
check('nobody decides on their own idea', !wh_may_decide($conv, $gMine, 'convenor', (int)$conv['person_id'])[0]);
$member = q("SELECT person_id FROM person_groups WHERE group_id=? AND group_role='member' LIMIT 1", [$gMine])->fetchColumn();
check('"two members": a plain member may give a yes', wh_may_decide(['person_id' => $member], $gMine, 'two_members')[0]);
$outsider = q("SELECT id FROM people WHERE carer_person_id IS NULL AND id NOT IN (SELECT person_id FROM person_groups WHERE group_id=?) LIMIT 1", [$gMine])->fetchColumn();
check('"two members": a non-member may not', !wh_may_decide(['person_id' => $outsider], $gMine, 'two_members')[0]);
check('finance log-in without a group role may not (approval belongs to the group)', !wh_may_decide(['person_id' => null], $gMine, 'convenor')[0]);

echo "Work hours – double entries\n";
$t1 = (int)q("SELECT id FROM tasks WHERE status='listed' ORDER BY id LIMIT 1")->fetchColumn();
$t2 = (int)q("SELECT id FROM tasks WHERE status='listed' ORDER BY id LIMIT 1 OFFSET 1")->fetchColumn();
[$pa, $pb] = q("SELECT id FROM people WHERE carer_person_id IS NULL ORDER BY id LIMIT 2 OFFSET 10")->fetchAll(PDO::FETCH_COLUMN);
$add = fn($w, $c, $d, $t, $h, $sheet = null) => q("INSERT INTO wh_entries (worker_id,credit_to_id,task_id,work_date,hours,entered_by,paper_sheet_id) VALUES (?,?,?,?,?,1,?)", [$w, $c, $t, $d, $h, $sheet]);
$add($pa, $pa, '2026-11-03', $t1, 3);
check('exact repeat is caught', (bool)array_filter(wh_double_check($pa, $pa, '2026-11-03', $t1, 3), fn($w) => str_contains($w, 'exactly')));
check('same day and task, different hours is caught', (bool)array_filter(wh_double_check($pa, $pa, '2026-11-03', $t1, 2), fn($w) => str_contains($w, 'same task and day')));
check('a different task the same day is fine', !wh_double_check($pa, $pa, '2026-11-03', $t2, 3));
$add($pb, $pa, '2026-11-04', $t1, 2);
check('someone else already recorded it for this person → caught', (bool)array_filter(wh_double_check($pa, $pa, '2026-11-04', $t1, 2), fn($w) => str_contains($w, 'same work twice')));
check('more than 16 h on one day is caught', (bool)array_filter(wh_double_check($pa, $pa, '2026-11-03', $t2, 14), fn($w) => str_contains($w, 'on one day')));
$p11 = wh_period('2026-11-03');
$before = wh_done($pa, $p11)['counted'];
$add($pa, $pa, '2026-11-03', $t1, 3); $last = (int)db()->lastInsertId();
$dd = wh_period_doubles($p11);
check('the review list shows the double', (bool)array_filter($dd['groups'], fn($g) => (int)$g['key']['credit_to_id'] === (int)$pa && $g['key']['work_date'] === '2026-11-03'));
q("UPDATE wh_entries SET withdrawn_at=NOW(), withdrawn_by=1, withdrawn_reason='entered twice' WHERE id=?", [$last]);
check('a withdrawn entry stops counting', abs(wh_done($pa, $p11)['counted'] - ($before)) < 0.001);
check('… and leaves the review list', !array_filter(wh_period_doubles($p11)['groups'], fn($g) => (int)$g['key']['credit_to_id'] === (int)$pa && $g['key']['work_date'] === '2026-11-03'));
check('… and isn\'t counted as an existing entry any more', !array_filter(wh_double_check($pa, $pa, '2026-11-05', $t1, 3)));

echo "Electricity\n";
$fx = json_decode((string)file_get_contents(__DIR__ . '/elec_fixture_2026_10.json'), true);
$s = ['prorate' => 'kwh_only', 'factor' => 'auto', 'tolerance_aud' => 1.0, 'battery_kwh_per_day' => $fx['battery_kwh_per_day'], 'batteries' => $fx['batteries'],
      'unmetered_mode' => 'balance', 'unmetered_nh_factor' => 1.5, 'chl_share_count' => $fx['chl_share_count'], 'high_daily_kwh' => 25, 'shared_divide' => 'all_marked', 'battery_source' => 'estimate'];
$q = ['prev_date' => $fx['prev_date'], 'read_date' => $fx['read_date'], 'origin' => $fx['origin'], 'gp_cost' => $fx['gp_cost'],
      'households' => array_map(fn($h) => ['key' => $h['key'], 'pv' => $h['pv'], 'chl' => $h['chl'], 'meter_prev' => $h['meter_prev'], 'meter_now' => $h['meter_now'], 'inv_prev' => $h['inv_prev'], 'inv_now' => $h['inv_now']], $fx['households']),
      'nh' => $fx['nh'], 'shed' => $fx['shed']];
$net = function ($r, $key) { foreach ($r['households'] as $h) if ($h['key'] === $key) return (float)($h['net'] ?? 0); return null; };
$base = elec_calculate($q, $s);
$chlIdx = array_keys(array_filter($q['households'], fn($h) => !empty($h['chl'])));
$q2 = $q; $q2['households'][$chlIdx[0]]['meter_now'] = null;
$r2 = elec_calculate($q2, $s);
check('a shared-credit house without a reading triggers the "share goes to nobody" warning', (bool)array_filter($r2['warnings'], fn($w) => str_contains($w, 'go to nobody')));
$s2 = $s; $s2['shared_divide'] = 'billed'; $r3 = elec_calculate($q2, $s2);
check('"divide among those billed" gives no such warning', !array_filter($r3['warnings'], fn($w) => str_contains($w, 'go to nobody')));
check('… and each billed shared-credit house gets a bigger share', $r3['chl_share'] > $r2['chl_share']);
$q4 = $q; $q4['households'][0]['estimated'] = true; $q4['households'][0]['final'] = true;
check('final bill from an estimated reading blocks sign-off (AER)', (bool)elec_calculate($q4, $s)['blocking']);
$q4['households'][0]['final'] = false;
check('an estimated reading on an ordinary bill: no block', !elec_calculate($q4, $s)['blocking']);
check('the Oct 2026 run has nothing blocking', !$base['blocking']);
$s5 = $s; $s5['battery_source'] = 'readings'; $q5 = $q; $q5['battery_readings'] = ['prev' => 1000, 'now' => 1000 + $base['battery_kwh']];
$k = $q['households'][0]['key'];
check('battery readings equal to the estimate give the same bills', abs($net(elec_calculate($q5, $s5), $k) - $net($base, $k)) < 0.005);
$q5['battery_readings']['now'] += 100;
check('100 more battery kWh from readings → 100 more production and un-metered usage', ($r6 = elec_calculate($q5, $s5))['total_prod'] - $base['total_prod'] == 100 && $r6['unmetered'] - $base['unmetered'] == 100);

echo "Job board\n";
$bj = (int)q("SELECT id FROM tasks WHERE board=1 AND board_state='open' ORDER BY id LIMIT 1")->fetchColumn();
$bp = (int)q("SELECT id FROM people WHERE carer_person_id IS NULL ORDER BY id LIMIT 1 OFFSET 15")->fetchColumn();
$pp = wh_period(date('Y-m-d')); $d0 = wh_done($bp, $pp);
q("UPDATE tasks SET board_state='claimed', taken_by=? WHERE id=?", [$bp, $bj]);
q("INSERT INTO wh_entries (worker_id,credit_to_id,task_id,work_date,hours,entered_by) VALUES (?,?,?,?,?,1)", [$bp, $bp, $bj, date('Y-m-d'), 2]);
$d1 = wh_done($bp, $pp);
check('claimed board hours show as waiting, not counted', abs($d1['waiting'] - $d0['waiting'] - 2) < 0.001 && abs($d1['counted'] - $d0['counted']) < 0.001);
q("UPDATE tasks SET board_state='checked', status='closed' WHERE id=?", [$bj]);
check('once the group checks the job, the hours count', abs(wh_done($bp, $pp)['counted'] - $d0['counted'] - 2) < 0.001);
check('board jobs aren\'t offered in the ordinary record form', !str_contains(task_options(null, true, $bp), '"' . $bj . '"'));
$gid = (int)q("SELECT p.group_id FROM tasks t JOIN projects p ON p.id=t.project_id WHERE t.id=?", [$bj])->fetchColumn();
$g1 = wh_general_project($gid); $g2 = wh_general_project($gid);
check('a group\'s "General jobs" project is made once and reused', $g1 === $g2);

echo "Sapphs\n";
$pS = wh_period('2026-01-15');
$bl = wh_billing_lines($pS);
$sap = array_values(array_filter($bl, fn($x) => $x['currency'] === 'sapphs'));
check('people who chose sapphs are billed in sapphs, the rest in dollars', $sap && count($sap) < count($bl));
check('sapphs amount = hours short × sapphs rate', abs($sap[0]['sapphs'] - round($sap[0]['hours'] * req_num('wh.rate_sapphs', $pS['start']), 2)) < 0.005);
check('organisations always pay dollars', !array_filter($bl, fn($x) => $x['payer_id'] === null && $x['currency'] !== 'dollars'));
$someone = (int)$sap[0]['payer_id'];
check('the choice is dated: before choosing sapphs it was dollars', payment_choice($someone, '2025-01-01')['currency'] === 'dollars' && payment_choice($someone, '2026-06-30')['currency'] === 'sapphs');
$b0 = sapphs_balance(); $r0 = sapphs_balance(null, true);
sapphs_add(['tx_date' => '2026-11-20', 'kind' => 'charge', 'person_id' => $someone, 'amount' => 12.5, 'description' => 'test'], ['id' => 1]);
check('a charge raises the BMS balance, but not the recorded (BVLETS) balance until it is recorded', abs(sapphs_balance() - $b0 - 12.5) < 0.005 && abs(sapphs_balance(null, true) - $r0) < 0.005);
check('quarters follow the May–April year', sapphs_quarter('2026-12-02')['start'] === '2026-11-01' && sapphs_quarter('2027-03-15')['start'] === '2027-02-01' && sapphs_quarter('2027-01-10')['start'] === '2026-11-01');

echo "Reporting and money owed\n";
require_once __DIR__ . '/../modules/reporting/model.php';
require_once __DIR__ . '/../modules/debtors/model.php';
$fy27y = q("SELECT * FROM budget_years WHERE fy='FY27'")->fetch();
$rf = report_funds($fy27y);
check('interest: tax set aside + shares to the funds = interest received', abs($rf['tax'] + array_sum(array_column($rf['funds'], 'interest')) - $rf['interest']) < 0.011);
check('each fund: now = opening + in − out + interest share', !array_filter($rf['funds'], fn($f) => abs($f['closing'] - ($f['opening'] + $f['in'] - $f['out'] + $f['interest'])) > 0.011));
check('funds = net assets (made-up balance sheet agrees)', $rf['check'] && abs($rf['check']['difference']) < 0.01);
$dc = debtors_contacts();
$first = null; foreach ($dc['rows'] as $r) if ($r['days'] > 120 && !$r['done'] && !$r['plan']) { $first = $r; break; }
check('money owed: steps go in order – no reminder yet means the friendly reminder comes first, even at 120+ days', $first && $first['next'] && $first['next']['days'] === debtors_steps($dc['as_at'])[0]['days']);
$onPlan = null; foreach ($dc['rows'] as $r) if ($r['plan'] && $r['plan']['status'] === 'agreed') $onPlan = $r;
check('no steps suggested while a payment plan is kept', $onPlan && $onPlan['next'] === null);
$sum = debtors_summary($dc['as_at']);
check('the report shows totals only (no names in the summary)', !array_filter(array_keys($sum), fn($k) => in_array($k, ['contact', 'name', 'rows'], true)) && $sum['households'] > 0);
check('a payment-plan request must be answered within 28 days', debtors_answer_by('2026-12-01') === '2026-12-29');

echo "Pay-by date\n";
check('issued Fri 18 Dec 2026: 13 business days skipping Christmas, the extra day and New Year → 11 Jan if due days were short', (function () use ($set) { $set('elec.due_days', '7'); $d = elec_pay_by('2026-12-18'); $set('elec.due_days', '28'); return $d === '2027-01-11'; })());
check('issued 18 Dec with 28 due days → 15 Jan (the longer rule wins)', elec_pay_by('2026-12-18') === '2027-01-15');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
