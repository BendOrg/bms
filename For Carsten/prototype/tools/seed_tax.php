<?php
$pdo->exec("INSERT INTO modules (code,name,enabled,sort_order) VALUES ('tax','Tax',1,10) ON DUPLICATE KEY UPDATE enabled=1");
$defs = [
 ['tax.company_rate', 'Tax rate on interest (%)', 'number', null, 'ATO company rate for strata/community bodies.'],
 ['tax.payg_due', 'PAYG instalment due dates (MM-DD|…)', 'text', null, 'From the ATO notices – check each year.'],
 ['tax.return_due', 'Return due (MM-DD, after the tax year)', 'text', null, 'Check with the ATO each year (depends on how it is lodged).'],
 ['tax.td_alert_days', 'Flag a matured term deposit without interest after (days)', 'number', null, 'So term-deposit interest is never missed again (Feb 2026: $6,825 found late).'],
];
$st = $pdo->prepare("INSERT INTO policy_setting_defs (setting_key,module,label,kind,choices,help,sort_order) VALUES (?,?,?,?,?,?,?)");
foreach ($defs as $i => $d) $st->execute([$d[0], 'tax', $d[1], $d[2], $d[3], $d[4], 500 + $i]);
$st = $pdo->prepare("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES (?,?,?,?)");
foreach ([['tax.company_rate', '30', '2015-07-01', 'ATO (to check each year)'], ['tax.payg_due', '10-28|02-28|04-28|07-28', '2015-07-01', 'ATO quarterly instalments (example – check the notices)'],
          ['tax.return_due', '10-31', '2015-07-01', 'Example – check with the ATO'], ['tax.td_alert_days', '14', '2026-05-01', 'Suggestion']] as $v) $st->execute($v);
$pdo->exec("INSERT INTO term_deposits (bank,amount,rate,start_date,maturity,status,note,entered_by) VALUES
  ('Example Bank',200000,4.00,'2026-02-28','2027-02-28','running','Made up',1),
  ('Example Bank',50000,3.80,'2026-03-01','2026-09-01','matured','Made up – matured, interest not yet recorded',1)");
$R = $pdo->prepare("INSERT INTO interest_receipts (received,amount,source,entered_by) VALUES (?,?,?,1)");
foreach ([['2026-07-31', 38.20], ['2026-08-31', 41.05], ['2026-09-30', 39.70], ['2026-10-31', 40.10], ['2026-11-30', 37.95]] as $r) $R->execute([$r[0], $r[1], 'Everyday account, monthly (made up)']);
