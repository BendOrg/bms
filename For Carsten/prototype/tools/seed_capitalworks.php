<?php
// Made-up asset register (same kinds of assets as Bend's, invented figures).
$pdo->exec("INSERT INTO modules (code,name,enabled,sort_order) VALUES ('capitalworks','Capital works plan',1,2) ON DUPLICATE KEY UPDATE enabled=1");
$defs = [
 ['cw.index_percent', 'Replacement costs indexed by (% a year)', 'number', null, 'FY27 workbook: 4% + 2% = 6%. The written steps say CPI from the ABS – for the finance team to decide.'],
 ['cw.due_window_years', 'Show assets due within (years)', 'number', null, 'A prompt to look, not a deadline.'],
 ['cw.split_ue', 'Capital works contributions: share by unit entitlement (0–1)', 'number', null, 'FY27: $33,199 by unit entitlement and $2,225 per household (about 0.94).'],
];
$st = $pdo->prepare("INSERT INTO policy_setting_defs (setting_key,module,label,kind,choices,help,sort_order) VALUES (?,?,?,?,?,?,?)");
foreach ($defs as $i => $d) $st->execute([$d[0], 'capitalworks', $d[1], $d[2], $d[3], $d[4], 650 + $i]);
$st = $pdo->prepare("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES (?,?,?,?)");
$st->execute(['cw.index_percent', '6', '2021-05-01', 'FY27 capital-works workbook (4% + 2%) – to confirm']);
$st->execute(['cw.due_window_years', '3', '2021-05-01', 'Level 2 – Capital works plan']);
$st->execute(['cw.split_ue', '0.94', '2021-05-01', 'FY27 budget workbook (approx.)']);
$g = fn($n) => (int)$pdo->query("SELECT id FROM groups_tree WHERE name=" . $pdo->quote($n))->fetchColumn();
//        no      name                                group                    category        acquired      cost   repl   base  life  replace
$A = [
 ['A01', 'Concrete water tanks (4)',           'Technical Team',        'Water',        '2008-06-01', 60000, 160000, 2026, 50, 2058],
 ['A02', 'Roads and drains',                    'Technical Team',        'Roads',        '2006-03-01', 90000, 200000, 2026, 60, 2066],
 ['A03', 'Pressure pump, main bore',            'Technical Team',        'Water',        '2018-09-01',  3800,   5200, 2026, 10, 2028],
 ['A04', 'Fire system jacking pump',            'Technical Team',        'Fire fighting','2012-02-01',  2500,   3900, 2026, 12, 2024],
 ['A05', 'Solar array, Neighbourhood House',    'Technical Team',        'Electricity',  '2016-11-01', 18000,  16000, 2026, 25, 2041],
 ['A06', 'Neighbourhood House building',        'Building Assets Team',  'Buildings',    '2009-05-01',250000, 420000, 2026, 60, 2069],
 ['A07', 'NH hot-water system',                 'Building Assets Team',  'Buildings',    '2015-04-01',  4200,   6500, 2026, 12, 2027],
 ['A08', 'Retaining wall, west (replacement)',  'Building Assets Team',  'Other infrastructure','2026-08-01', 28358, 30000, 2026, 50, 2076],
 ['A09', 'Washing machines (2)',                'Neighbourhood House',   'NH contents',  '2013-07-01',  1800,   2400, 2026, 10, 2023],
 ['A10', 'Stove and oven, NH kitchen',          'Neighbourhood House',   'NH contents',  '2011-07-01',  2200,   3200, 2026, 12, 2023],
 ['A11', 'Reed bed (greywater)',                'Technical Team',        'Grey water',   '2007-01-01', 15000,  38000, 2026, 40, 2047],
 ['A12', 'Slasher and tractor implements',      'Pasture & weeds',       'Machinery',    '2014-10-01',  6500,   9000, 2026, 15, 2029],
 ['A13', 'Garden shed and tools',               'Community garden',      'Other infrastructure','2017-09-01',  3000,  4200, 2026, 20, 2037],
];
$ins = $pdo->prepare("INSERT INTO assets (asset_no,name,group_id,category,acquired,cost,replacement_cost,base_year,life_years,replace_year,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,1)");
$prov = $pdo->prepare("INSERT INTO asset_provisions (asset_id,fy,amount) VALUES (?,?,?)");
foreach ($A as $i => $a) {
    $ins->execute([$a[0], $a[1], $g($a[2]), $a[3], $a[4], $a[5], $a[6], $a[7], $a[8], $a[9]]);
    $id = (int)$pdo->lastInsertId();
    // opening provision: somewhat behind schedule for most, ahead for a couple (made up)
    $age = 2026 - (int)substr($a[4], 0, 4); $steady = $a[6] / $a[8] * $age;
    $prov->execute([$id, 'opening', round(min($a[6], $steady * [0.7, 0.85, 1.0, 0.6, 1.1][$i % 5]), 2)]);
}
$pdo->prepare("INSERT INTO cw_fund_checks (as_at,fund_balance,committed,source,entered_by) VALUES (?,?,?,?,1)")->execute(['2026-10-31', 247810, 22000, 'Fund statements 31 Oct 2026 (made up for the prototype)']);
