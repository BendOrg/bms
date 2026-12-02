<?php
// Checks of the work-hours rules against made-up cases.
// Usage: php tools/seed_fake_data.php && php tools/test_workhours.php   (changes the made-up data; re-seed afterwards)
declare(strict_types=1);
require __DIR__ . '/../core/app.php';
require __DIR__ . '/../modules/register/model.php';
require __DIR__ . '/../modules/workhours/model.php';
$_SESSION['user_id'] = 1;
$ok = 0; $fail = 0;
function check(string $name, bool $cond, $info = ''): void { global $ok, $fail; if ($cond) { $ok++; echo "  ok   $name\n"; } else { $fail++; echo "  FAIL $name " . (is_string($info) ? $info : json_encode($info)) . "\n"; } }
function lotline(array $rows, string $lotNo): array { return array_values(array_filter($rows, fn($r) => $r['lot']['lot_no'] === $lotNo))[0]; }
function personline(array $rows, string $lotNo, int $pid): ?array { foreach (lotline($rows, $lotNo)['people'] as $x) if ((int)$x['person']['id'] === $pid) return $x; return null; }
function person(int $id): array { return q("SELECT * FROM people WHERE id=?", [$id])->fetch(); }

$p = wh_period('2026-09-15');
check('period Jul–Dec', $p['start'] === '2026-07-01' && $p['end'] === '2026-12-31', $p);
check('period Jan–Jun', wh_period('2026-02-01')['start'] === '2026-01-01' && wh_period('2026-02-01')['end'] === '2026-06-30');
check('previous period', wh_previous_period($p)['start'] === '2026-01-01');
check('union days, overlap counted once', union_days([['2026-07-01','2026-07-10'],['2026-07-05','2026-07-20']]) === 20);
check('union days, gap', union_days([['2026-07-01','2026-07-10'],['2026-07-15','2026-07-20']]) === 16);
check('union days, back to back', union_days([['2026-07-01','2026-07-10'],['2026-07-11','2026-07-20']]) === 20);

// A: someone moves from lot 1 to lot 2 on 1 Oct and worked 12 h
q("INSERT INTO people (first_name,last_name,birth_date) VALUES ('Test','Mover','1980-01-01')"); $m = (int)db()->lastInsertId();
$hh = fn($lot) => q("SELECT hh.id FROM households hh JOIN lots l ON l.id=hh.lot_id WHERE l.lot_no=? LIMIT 1", [$lot])->fetchColumn();
q("INSERT INTO occupancies (person_id,household_id,role,moved_in,moved_out) VALUES (?,?,'tenant','2026-07-01','2026-09-30')", [$m, $hh('L01')]);
q("INSERT INTO occupancies (person_id,household_id,role,moved_in) VALUES (?,?,'tenant','2026-10-01')", [$m, $hh('L02')]);
$t = q("SELECT id FROM tasks WHERE status='listed' LIMIT 1")->fetchColumn();
q("INSERT INTO wh_entries (worker_id,credit_to_id,task_id,work_date,hours) VALUES (?,?,?,'2026-08-01',12)", [$m, $m, $t]);
check('mover owes 24 overall', abs(wh_expected(person($m), $p)['expected'] - 24) < 0.01);
$rows = wh_period_overview($p);
$a1 = personline($rows, 'L01', $m); $a2 = personline($rows, 'L02', $m);
check('mover: owed split between the two lots', abs($a1['expected'] + $a2['expected'] - 24) < 0.05, [$a1['expected'], $a2['expected']]);
check('mover: hours split, not counted twice', abs($a1['counted'] + $a2['counted'] - 12) < 0.05, [$a1['counted'], $a2['counted']]);
check('mover: 12 h short in total', abs($a1['short'] + $a2['short'] - 12) < 0.05, [$a1['short'], $a2['short']]);

// B: lot 17 empty all period; its owner house-sits at 11
$own17 = (int)q("SELECT lo.person_id FROM lot_owners lo JOIN lots l ON l.id=lo.lot_id WHERE l.lot_no='L17' AND lo.owned_to IS NULL")->fetchColumn();
$r17 = lotline($rows, 'L17'); $done17 = wh_done($own17, $p)['counted'];
check('vacant lot: owner owes 24', abs($r17['expected'] - 24) < 0.01, $r17['expected']);
check('vacant lot: owner\'s hours count there', abs($r17['counted'] - min(24, $done17)) < 0.01, [$r17['counted'], $done17]);
$x11 = personline($rows, 'L11', $own17);
check('house-sitter owes nothing at the host lot, hours not counted there', $x11 && $x11['expected'] == 0 && $x11['counted'] == 0, $x11);
check('My hours: house-sitter sees the vacant-lot hours', abs(wh_my_expected(person($own17), $p)['expected'] - 24) < 0.01);

// C: organisation lot (2 households)
$r19 = lotline($rows, 'L19');
check('organisation lot: nobody billed personally', $r19['short'] == 0);
check('organisation lot: 2 households × 4 × 6 × $25 = $1,200', abs($r19['charge'] - 1200) < 0.01, $r19['charge']);

// C2: the CHL arrangement is a setting (the agreement can't be found)
$counted19 = $r19['counted'];
check('organisation lot: pass on value of hours worked', abs($r19['passon'] - min($counted19, 48) * 25) < 0.01, [$r19['passon'], $counted19]);
q("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES ('wh.org_billing','shortfall','2026-07-01','test')");
$rx = lotline(wh_period_overview($p), 'L19');
check('setting "shortfall": organisation pays for hours not worked', $rx['short'] > 0 || $rx['expected'] <= $rx['counted'] ? abs($rx['charge'] - round($rx['short'] * 25, 2)) < 0.01 : false, [$rx['charge'], $rx['short']]);
q("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES ('wh.org_billing','residents','2026-07-01','test')");
$rx = lotline(wh_period_overview($p), 'L19');
check('setting "residents": billed per person', $rx['bill_to'] === 'each person');
q("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES ('wh.org_billing','none','2026-07-01','test'),('wh.org_passon','none','2026-07-01','test')");
$rx = lotline(wh_period_overview($p), 'L19');
check('setting "none": nothing billed, nothing passed on', $rx['charge'] == 0 && $rx['passon'] == 0 && $rx['short'] == 0, [$rx['charge'], $rx['passon']]);
q("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES ('wh.org_billing','all_hours','2026-07-01','test'),('wh.org_rate','30','2026-07-01','test'),('wh.org_passon','received','2026-07-01','test')");
$rx = lotline(wh_period_overview($p), 'L19');
check('own rate for organisation lots ($30) and pass on everything', abs($rx['charge'] - 48 * 30) < 0.01 && abs($rx['passon'] - $rx['charge']) < 0.01, [$rx['charge'], $rx['passon']]);
q("DELETE FROM policy_settings WHERE decision_ref='test' AND setting_key LIKE 'wh.org%'");
$rows = wh_period_overview($p);

// D: ages
$tess = q("SELECT * FROM people WHERE first_name='Tess' AND last_name='Sample'")->fetch();
check('turns 18 on 20 Oct: owes 73 of 184 days', abs(wh_expected($tess, $p)['expected'] - round(24 * 73 / 184, 2)) < 0.02, wh_expected($tess, $p)['expected']);
check('a child owes nothing', wh_expected(q("SELECT * FROM people WHERE first_name='Mila'")->fetch(), $p)['expected'] == 0);

// E: lot 5 empties on 30 Sep: owner owes vacant hours for Oct–Dec
$l5 = (int)q("SELECT id FROM lots WHERE lot_no='L05'")->fetchColumn();
q("UPDATE occupancies o JOIN households hh ON hh.id=o.household_id SET o.moved_out='2026-09-30' WHERE hh.lot_id=? AND o.moved_out IS NULL", [$l5]);
check('lot 5 empty for 92 days', lot_vacant_days($l5, $p) === 92, lot_vacant_days($l5, $p));
$rows = wh_period_overview($p);
$ownerLine = array_values(array_filter(lotline($rows, 'L05')['people'], fn($x) => str_contains(implode(';', $x['notes']), 'without residents')));
check('owner owes vacant hours for that share (12 h)', $ownerLine && abs($ownerLine[0]['expected'] - 12) < 0.01, $ownerLine[0]['expected'] ?? null);

// F: a rate change applies from its date only
q("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES ('wh.rate_dollars','30','2026-10-01','test')");
check('Jul–Dec 2026 keeps $25 (in force at the period start)', req_num('wh.rate_dollars', $p['start']) == 25);
check('Jan–Jun 2027 uses $30', req_num('wh.rate_dollars', '2027-01-01') == 30);
check('2020 used $20', req_num('wh.rate_dollars', '2020-01-01') == 20);

// G: exemption
$ex = (int)q("SELECT person_id FROM wh_exemptions LIMIT 1")->fetchColumn();
check('exempt person owes nothing', wh_expected(person($ex), $p)['expected'] == 0);

// H: an upper age, once the NA agrees one
$old = q("SELECT * FROM people WHERE YEAR(birth_date)=1948 LIMIT 1")->fetch();
$before = wh_expected($old, $p)['expected'];
q("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES ('wh.exempt_from_age','75','2026-07-01','test')");
check('born 1948: owed before the upper age is set', $before > 0, $before);
check('born 1948: nothing owed once 75 is set', wh_expected($old, $p)['expected'] == 0);
check('…earlier periods unchanged', wh_expected($old, wh_period('2026-03-01'))['expected'] > 0);

// I: which roles owe is a setting
q("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES ('wh.roles_owing','owner,tenant,family,other,housesitter','2026-07-01','test')");
check('house-sitters owe at the host lot if the setting says so', wh_expected(person($own17), $p, (int)q("SELECT id FROM lots WHERE lot_no='L11'")->fetchColumn())['expected'] > 0);

// J: sharing within a household (setting)
q("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES ('wh.household_offset','1','2026-07-01','test')");
$rows = wh_period_overview($p);
$r2 = lotline($rows, 'L02');
check('with sharing on, lot short = owed − done (not below 0)', abs($r2['short'] - max(0, $r2['expected'] - $r2['counted'])) < 0.05, [$r2['short'], $r2['expected'], $r2['counted']]);

echo "\n$ok passed, $fail failed\n";
exit($fail ? 1 : 0);
