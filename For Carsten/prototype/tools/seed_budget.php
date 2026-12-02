<?php
// Made-up budget data: FY26 (closed, actuals only), FY27 (adopted, actuals to 30 Nov 2026, one change after the AGM),
// FY28 (draft, started from FY27). Amounts are of the same order as Bend's, but invented.
require_once __DIR__ . '/../core/app.php';
require_once __DIR__ . '/../modules/budget/model.php';

$pdo->exec("INSERT INTO funds (code,name,levied,sort) VALUES ('admin','Administrative fund',1,1),('cw','Capital Works fund',1,2),('land','Land fund',0,3)");

$defs = [
 ['budget.carry_forward', 'Carry-forward rule', 'choice', 'unspent_reduces_levy=Last year\'s unspent reduces this year\'s levy (levy = budget − unspent)|none=Levy = budget (no carry-forward)', 'Kept by the finance team (Level 2, 29 Nov 2026). To be written into the Management Statement annex.'],
 ['budget.prorata_basis', 'Pro-rata lines take the split of', 'choice', 'budget=The fund\'s lines with their own split, by budget|levy=The fund\'s lines with their own split, by levy', 'FY27 workbook: by budget (56/44 Admin, 83/17 Capital Works).'],
 ['levy.household_basis', 'Households counted for the levy', 'choice', 'occupied=Households with someone living there on the count date|register=Every household in the register', 'Lots without a household pay the unit-entitlement part only. Until the resident definition is settled (Level 2 answer 8).'],
 ['budget.timetable', 'Budget timetable (weeks before the AGM)', 'text', null, 'Format: weeks:step|weeks:step. From the FY26 Levy Summary tab.'],
 ['levy.item_admin_ue', 'Levy item: Admin by unit entitlement', 'text', null, 'MYOB today: Levy-A.'],
 ['levy.item_cw_ue', 'Levy item: Capital Works by unit entitlement', 'text', null, 'MYOB today: Levy-S.'],
 ['levy.item_household', 'Levy item: per-household charge', 'text', null, 'MYOB today: Charge.'],
 ['levy.item_waste', 'Levy item: waste', 'text', null, 'MYOB today: Waste.'],
 ['xero.account_levy_admin', 'Account code: Admin levy and charge', 'text', null, 'From the Xero chart of accounts.'],
 ['xero.account_levy_cw', 'Account code: Capital Works levy and charge', 'text', null, 'From the Xero chart of accounts.'],
 ['xero.account_waste', 'Account code: waste re-billed', 'text', null, 'From the Xero chart of accounts.'],
];
$st = $pdo->prepare("INSERT INTO policy_setting_defs (setting_key,module,label,kind,choices,help,sort_order) VALUES (?,?,?,?,?,?,?)");
foreach ($defs as $i => $d) $st->execute([$d[0], 'budget', $d[1], $d[2], $d[3], $d[4], 700 + $i]);
$st = $pdo->prepare("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES (?,?,?,?)");
foreach ([
 ['budget.carry_forward', 'unspent_reduces_levy', '2015-05-01', 'Practice in the budget workbook; confirmed by the treasurer 29 Nov 2026'],
 ['budget.prorata_basis', 'budget', '2015-05-01', 'FY27 budget workbook'],
 ['levy.household_basis', 'occupied', '2021-05-01', 'Example – until the resident definition is settled'],
 ['budget.timetable', '11:Reminder to groups|7:Group drafts to the treasurer|6:Draft to the NA|3:Final input|1:Final budget', '2015-05-01', 'FY26 Levy Summary tab'],
 ['levy.item_admin_ue', 'Levy-A', '2021-05-01', 'MYOB'], ['levy.item_cw_ue', 'Levy-S', '2021-05-01', 'MYOB'], ['levy.item_household', 'Charge', '2021-05-01', 'MYOB'], ['levy.item_waste', 'Waste', '2021-05-01', 'MYOB'],
 ['xero.account_levy_admin', '4100', '2021-05-01', 'EXAMPLE – replace with Bend\'s Xero codes'], ['xero.account_levy_cw', '4300', '2021-05-01', 'EXAMPLE – replace with Bend\'s Xero codes'], ['xero.account_waste', '4150', '2021-05-01', 'EXAMPLE – replace with Bend\'s Xero codes'],
] as $v) $st->execute($v);

$g = fn($name) => (int)$pdo->query("SELECT id FROM groups_tree WHERE name=" . $pdo->quote($name))->fetchColumn();
$Y = $pdo->prepare("INSERT INTO budget_years (fy,start_date,end_date,agm_date,status,proposed_ref,adopted_ref,adopted_at,adopted_by,households_date,waste_total,waste_na_share,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1)");
$Y->execute(['FY26', '2025-05-01', '2026-04-30', '2025-05-17', 'closed', 'CC agreed the draft (example)', 'AGM 17 May 2025 (example)', '2025-05-17 15:00:00', 1, '2025-05-01', 2400, 470]);
$fy26 = (int)$pdo->lastInsertId();
$Y->execute(['FY27', '2026-05-01', '2027-04-30', '2026-05-16', 'adopted', 'CC agreed the draft, 18 Apr 2026 (example)', 'AGM 16 May 2026, consensus (example)', '2026-05-16 15:00:00', 1, '2026-05-01', 2600, 470]);
$fy27 = (int)$pdo->lastInsertId();

//            code          group                     name                              fund    account  kind      mode      ue    FY26 bud  FY26 levy  FY27 bud
$lines = [
 ['CC-ADMIN',  'Coordination Committee', 'CC administration',                 'admin', '6-1100', 'expense', 'prorata', null,  8500,  6100,  9000],
 ['CC-INS',    'Coordination Committee', 'Insurance',                         'admin', '6-1200', 'expense', 'prorata', null,  7200,  7100,  7600],
 ['CC-RATES',  'Coordination Committee', 'Council rates (common property)',   'admin', '6-1300', 'expense', 'fixed',   1.0,   3400,  3400,  3550],
 ['CC-WASTE',  'Coordination Committee', 'Waste – the NA\'s own share',        'admin', '6-1350', 'expense', 'fixed',   1.0,    470,   470,   470],
 ['CC-EMERG',  'Coordination Committee', 'Emergency and unforeseen',          'admin', '6-1900', 'expense', 'prorata', null,  2000,   500,  2000],
 ['CC-INT',    'Coordination Committee', 'Interest income (Admin share)',     'admin', '4-1900', 'income',  'prorata', null,  1200, -1200,  1500],
 ['CW-INT',    'Coordination Committee', 'Interest income (Capital Works share)', 'cw', '4-2900', 'income',  'prorata', null,  4500, -4500,  6000],
 ['CW-WATER',  'Coordination Committee', 'Water provision (capital works plan)', 'cw',  '6-8100', 'expense', 'fixed',   1.0,  12000, 12000, 13000],
 ['FIN-BANK',  'Finance team',           'Bank fees and accounting software', 'admin', '6-1400', 'expense', 'prorata', null,  2600,  2300,  2900],
 ['TT-PUMPS',  'Technical Team',         'Pumps and water maintenance',       'admin', '6-2100', 'expense', 'fixed',   0.5,   9000,  6000,  9500],
 ['TT-ROADS',  'Technical Team',         'Roads and drains',                  'admin', '6-2200', 'expense', 'fixed',   1.0,   6000,  2500,  6500],
 ['BAT-REPAIR','Building Assets Team',   'Building repairs (capital works plan)', 'cw', '6-8200', 'expense', 'fixed',   0.8,  15000, 14000, 16000],
 ['NH-RUN',    'Neighbourhood House',    'Neighbourhood House running costs', 'admin', '6-3100', 'expense', 'fixed',   0.0,   2500,  2300,  2600],
 ['SOC-EVENTS','Social Focus Group',     'Community events',                  'admin', '6-3200', 'expense', 'fixed',   0.0,    800,   600,   800],
 ['LAND-SLASH','Pasture & weeds',        'Slashing and weed control',         'land',  '6-6100', 'expense', 'fixed',   null,  6000,     0,  6500],
 ['LAND-GARDEN','Community garden',      'Garden water and plants',           'land',  '6-6200', 'expense', 'fixed',   null,  1500,     0,  1500],
 ['LAND-HAY',  'Pasture & weeds',        'Hay and produce sales',             'land',  '4-3100', 'income',  'fixed',   null,  3000,     0,  3200],
];
$L = $pdo->prepare("INSERT INTO budget_lines (year_id,line_code,group_id,name,fund_code,account_code,kind,split_mode,split_ue,prev_budget,prev_levy,estimate,new_budget,sort) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
foreach ($lines as $i => $x) $L->execute([$fy27, $x[0], $g($x[1]), $x[2], $x[3], $x[4], $x[5], $x[6], $x[7], $x[8], $x[9], round($x[8] * 0.15), $x[10], $i]);
$pdo->prepare("INSERT INTO budget_adjustments (line_id,amount,reason,created_by) VALUES ((SELECT id FROM budget_lines WHERE year_id=? AND line_code='CW-WATER'),?,?,1)")->execute([$fy27, 5000, 'Saving up for the new 30 kL tank (CC, Apr 2026, example)']);

// actuals from the accounting software: FY26 full year, FY27 to 30 Nov 2026
$imp = function (int $yearId, string $asAt, array $rows) use ($pdo) {
    $pdo->prepare("INSERT INTO budget_actual_imports (year_id,as_at,source,rows_count,total,imported_by) VALUES (?,?,?,?,?,1)")->execute([$yearId, $asAt, 'MYOB P&L by account (made up)', count($rows), array_sum($rows)]);
    $id = (int)$pdo->lastInsertId(); $r = $pdo->prepare("INSERT INTO budget_actual_rows (import_id,account_code,amount) VALUES (?,?,?)");
    foreach ($rows as $a => $v) $r->execute([$id, $a, $v]);
};
$imp($fy26, '2026-04-30', ['6-1100' => 7900, '6-1200' => 7150, '6-1300' => 3400, '6-1350' => 470, '6-1900' => 650, '4-1900' => 1650, '4-2900' => 5200, '6-8100' => 4300, '6-1400' => 2450, '6-2100' => 5100, '6-2200' => 2900, '6-8200' => 11800, '6-3100' => 2350, '6-3200' => 720, '6-6100' => 5800, '6-6200' => 1240, '4-3100' => 3400]);
$imp($fy27, '2026-11-30', ['6-1100' => 5650, '6-1200' => 7600, '6-1300' => 1775, '6-1350' => 470, '6-1900' => 2600, '4-1900' => 874, '4-2900' => 2100, '6-8100' => 9200, '6-1400' => 1420, '6-2100' => 3900, '6-2200' => 1100, '6-8200' => 6400, '6-3100' => 1300, '6-3200' => 150, '6-6100' => 3100, '6-6200' => 610, '4-3100' => 1200, '6-9999' => 85, '4100' => 40411, '4300' => 21150, '4150' => 2130]);

// waste: one household with extra bins
$hhExtra = (int)$pdo->query("SELECT id FROM households ORDER BY id LIMIT 1 OFFSET 5")->fetchColumn();
$pdo->prepare("INSERT INTO waste_extras (year_id,household_id,amount,note) VALUES (?,?,?,?)")->execute([$fy27, $hhExtra, 222, 'Two extra bins (example)']);

// a version as adopted (frozen) and one change after the AGM
$_SESSION['user_id'] = 1;
$snap = budget_snapshot($fy27);
$pdo->prepare("INSERT INTO budget_versions (year_id,number,label,snapshot_json,created_by,created_at) VALUES (?,?,?,?,1,?)")->execute([$fy27, 400, 'Adopted at the AGM, 16 May 2026', json_encode($snap), '2026-05-16 15:00:00']);
$from = (int)$pdo->query("SELECT id FROM budget_lines WHERE year_id=$fy27 AND line_code='CC-EMERG'")->fetchColumn();
$to = (int)$pdo->query("SELECT id FROM budget_lines WHERE year_id=$fy27 AND line_code='CC-INS'")->fetchColumn();
$pdo->prepare("INSERT INTO budget_changes (year_id,from_line_id,to_line_id,amount,reason,approval,decision_ref,approved_by,created_at) VALUES (?,?,?,?,?,?,?,?,?)")->execute([$fy27, $from, $to, 600, 'Insurance renewal higher than budgeted', 'cc', 'CC minutes 12 Sep 2026 (example)', 1, '2026-09-12 19:00:00']);

// projects belong to budget lines
foreach (['Main paddock care' => 'LAND-SLASH', 'Windbreak planting' => 'LAND-SLASH', 'Community garden' => 'LAND-GARDEN', 'Neighbourhood House upkeep' => 'NH-RUN', 'Water and pumps' => 'TT-PUMPS', 'Treasury' => 'FIN-BANK', 'Coordination Committee' => 'CC-ADMIN'] as $pn => $code)
    $pdo->prepare("UPDATE projects SET budget_line_code=? WHERE name=?")->execute([$code, $pn]);

// capital works: FY27's contributions were set aside (booked as provisions)
require_once __DIR__ . '/../modules/capitalworks/model.php';
cw_book_provisions(budget_year($fy27), ['id' => 1]);

// FY28 draft, started from FY27 the way the treasurer would
$fy28 = budget_start_next(budget_year($fy27), ['id' => 1]);
foreach (['CC-INS' => [8200, 0], 'TT-PUMPS' => [10000, 2500], 'BAT-REPAIR' => [18000, 5000], 'CC-RATES' => [3700, 1775], 'TT-ROADS' => [6500, 1500]] as $code => [$nb, $est])
    $pdo->prepare("UPDATE budget_lines SET new_budget=?, estimate=? WHERE year_id=? AND line_code=?")->execute([$nb, $est, $fy28, $code]);
$pdo->prepare("UPDATE budget_lines SET estimate=ROUND(GREATEST(0, prev_budget*0.35)) WHERE year_id=? AND estimate=0 AND kind='expense'")->execute([$fy28]);
cw_send_to_budget(budget_year($fy28), ['id' => 1]);   // the plan hands FY28 its contributions

// reporting: accounts → funds, opening balances (made up), a balance sheet that agrees with the funds
$pdo->exec("INSERT INTO modules (code,name,enabled,sort_order) VALUES ('reporting','Reporting',1,8) ON DUPLICATE KEY UPDATE enabled=1");
$rd = [['report.interest_tax_percent', 'Interest set aside for income tax (%)', 'number', null, 'Strata bodies are taxed at 30% on interest (ATO). Moved to Income Tax Payable each quarter.'],
       ['report.interest_share', 'Interest (after tax) is shared', 'choice', 'fund_balance=In proportion to each fund\'s opening balance|where_earned=To the fund where it was earned', 'The written rule, adopted with the budget (Level 2 – Reporting). Option C suggestion: by fund balance after tax.']];
$st = $pdo->prepare("INSERT INTO policy_setting_defs (setting_key,module,label,kind,choices,help,sort_order) VALUES (?,?,?,?,?,?,?)");
foreach ($rd as $i => $d) $st->execute([$d[0], 'reporting', $d[1], $d[2], $d[3], $d[4], 600 + $i]);
$st = $pdo->prepare("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES (?,?,?,?)");
$st->execute(['report.interest_tax_percent', '30', '2015-05-01', 'Practice since FY16 (ATO company rate)']);
$st->execute(['report.interest_share', 'fund_balance', '2026-05-01', 'Suggestion (option C) – for the finance team to adopt']);
$map = $pdo->prepare("REPLACE INTO account_map (account_code,name,fund_code,kind) VALUES (?,?,?,?)");
foreach ($pdo->query("SELECT DISTINCT account_code, name, fund_code, kind, line_code FROM budget_lines WHERE account_code IS NOT NULL") as $l)
    $map->execute([$l['account_code'], $l['name'], $l['fund_code'], str_contains($l['line_code'], 'INT') ? 'interest' : ($l['kind'] === 'income' ? 'income' : 'expense')]);
foreach ([['4100', 'Admin levy and charge', 'admin', 'income'], ['4300', 'Capital Works levy and charge', 'cw', 'income'], ['4150', 'Waste re-billed', 'admin', 'income'], ['6-9999', 'Sundry', 'admin', 'expense']] as $m) $map->execute($m);
$op = $pdo->prepare("INSERT INTO fund_openings (fy,fund_code,amount,source,entered_by) VALUES (?,?,?,?,1)");
foreach (['admin' => 52000, 'cw' => 240000, 'land' => 12500] as $fc => $amt) $op->execute(['FY27', $fc, $amt, 'AGM accounts 30 Apr 2026 (made up)']);
require_once __DIR__ . '/../modules/reporting/model.php';
$rf = report_funds(budget_year($fy27));
$pdo->prepare("INSERT INTO balance_checks (as_at,cash,debtors,other_assets,creditors,tax_payable,other_liabilities,source,entered_by) VALUES (?,?,?,?,?,?,?,?,1)")
    ->execute(['2026-11-30', round($rf['total'] + 9500 + $rf['tax'] - 31000, 2), 31000, 0, 9500, $rf['tax'], 0, 'Balance sheet 30 Nov 2026 (made up to agree)']);
$pdo->exec("TRUNCATE TABLE audit_log");
