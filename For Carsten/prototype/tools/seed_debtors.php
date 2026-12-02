<?php
// Made-up amounts owed (names from the made-up register).
$pdo->exec("INSERT INTO modules (code,name,enabled,sort_order) VALUES ('debtors','Money owed',1,9) ON DUPLICATE KEY UPDATE enabled=1");
$defs = [
 ['debtors.steps', 'Steps for overdue amounts (days overdue:step)', 'text', null, 'From the debtors policy (to be adopted by the NA). Personal contact only where a step says so.'],
 ['debtors.recovery_from_days', 'Recovery steps start at (days overdue)', 'number', null, 'No recovery steps while a payment plan is kept (Act s 91); at least 30 days\' written notice first.'],
 ['debtors.plan_max_months', 'Longest payment plan (months)', 'number', null, 'Act s 90: 12 months; a further plan can follow.'],
 ['debtors.levy_interest', 'Interest on overdue levies', 'choice', 'none=None (the NA resolved no interest)|act_10=The Act\'s 10% simple, after one month', 'Act s 90; a finance team decision (Level 2 answer 5).'],
 ['debtors.forgone_rate', 'Interest forgone on money owed (% a year, for reports)', 'number', null, 'Roughly the term-deposit rate.'],
 ['debtors.reminder_text', 'Friendly reminder text', 'text', null, '{name}, {amount}, {oldest} are filled in.'],
];
$st = $pdo->prepare("INSERT INTO policy_setting_defs (setting_key,module,label,kind,choices,help,sort_order) VALUES (?,?,?,?,?,?,?)");
foreach ($defs as $i => $d) $st->execute([$d[0], 'debtors', $d[1], $d[2], $d[3], $d[4], 550 + $i]);
$st = $pdo->prepare("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES (?,?,?,?)");
foreach ([
 ['debtors.steps', '14:Friendly reminder (email)|30:Second reminder with the payment-plan offer and hardship information|60:Letter: overdue amount, payment plan, hardship statement|90:Finance team contact (exception)|120:Recovery notice – 30 days\' written notice (Act s 91)', '2026-05-01', 'Draft for the debtors policy (paper E) – to adopt'],
 ['debtors.recovery_from_days', '120', '2026-05-01', 'Draft debtors policy'],
 ['debtors.plan_max_months', '12', '2021-11-01', 'Community Land Management Act 2021 s 90'],
 ['debtors.levy_interest', 'none', '2026-05-01', 'Not decided – finance team (question for tonight)'],
 ['debtors.forgone_rate', '4', '2026-05-01', 'Term deposit 4% to 28 Feb 2027'],
 ['debtors.reminder_text', "Hi {name},\n\nA friendly reminder: {amount} is overdue on your Bend account (the oldest amount was due on {oldest}).\n\nIf you've already paid, thank you – please ignore this. If paying is hard right now, a payment plan is an option: no fees, up to 12 months. Just reply to this email.\n\nFree, confidential help: National Debt Helpline 1800 007 007 (ndh.org.au).\n\nThe Bend finance team", '2026-05-01', 'Draft (paper E)'],
] as $v) $st->execute($v);
$names = $pdo->query("SELECT CONCAT(first_name,' ',last_name) FROM people WHERE carer_person_id IS NULL ORDER BY id LIMIT 8 OFFSET 3")->fetchAll(PDO::FETCH_COLUMN);
$pdo->prepare("INSERT INTO receivable_imports (as_at,source,rows_count,total,imported_by) VALUES (?,?,?,?,1)")->execute(['2026-11-30', 'MYOB aged receivables 30 Nov 2026 (made up)', 0, 0]);
$iid = (int)$pdo->lastInsertId();
$R = $pdo->prepare("INSERT INTO receivables (import_id,contact,invoice_no,kind,issued,due,outstanding) VALUES (?,?,?,?,?,?,?)");
$rows = [
 [0, 'INV-0412', 'levy', '2026-05-25', '2026-06-24', 2690.96], [0, 'INV-0530', 'electricity', '2026-10-20', '2026-11-17', 214.55],
 [1, 'INV-0418', 'levy', '2026-05-25', '2026-06-24', 1345.48],
 [2, 'INV-0533', 'electricity', '2026-10-20', '2026-11-17', 152.40],
 [3, 'INV-0301', 'workhours', '2026-02-10', '2026-03-10', 600.00], [3, 'INV-0420', 'levy', '2026-05-25', '2026-06-24', 2805.12],
 [4, 'INV-0540', 'electricity', '2026-11-25', '2026-12-23', 98.10],
 [5, 'INV-0425', 'levy', '2026-05-25', '2026-06-24', 900.00],
];
foreach ($rows as $r) $R->execute([$iid, $names[$r[0]], $r[1], $r[2], $r[3], $r[4], $r[5]]);
$pdo->exec("UPDATE receivable_imports SET rows_count=" . count($rows) . ", total=(SELECT SUM(outstanding) FROM receivables WHERE import_id=$iid) WHERE id=$iid");
$pdo->prepare("INSERT INTO debt_steps (contact,step_days,step,note,done_by,done_at) VALUES (?,?,?,?,1,?)")->execute([$names[0], 14, 'Friendly reminder (email)', 'with the quarterly statement', '2026-07-10 10:00:00']);
$pdo->prepare("INSERT INTO payment_plans (contact,amount,instalment,frequency,first_payment,months,interest_note,requested_on,decided_on,status,decided_by,decision_ref,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,1,?,1)")
    ->execute([$names[5], 900, 150, 'monthly', '2026-11-01', 6, 'none – no interest resolved', '2026-10-05', '2026-10-15', 'agreed', 'Finance team, 15 Oct 2026 (example)']);
