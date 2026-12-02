<?php
// Made-up sapphs data for the prototype. The real opening balance comes from Bend's BVLETS statement at the changeover.
$defs = [
 ['lets.levy_percent', 'BVLETS levy on transactions (%)', 'number', null, 'Charged by BVLETS; added automatically when a transaction is recorded.'],
 ['lets.levy_on', 'BVLETS levy is charged on', 'choice', 'received=Sapphs Bend receives|both=Sapphs Bend receives and pays|none=Nothing', 'As BVLETS charges it – check with BVLETS (question 76).'],
];
$st = $pdo->prepare("INSERT INTO policy_setting_defs (setting_key,module,label,kind,choices,help,sort_order) VALUES (?,?,?,?,?,?,?)");
foreach ($defs as $i => $d) $st->execute([$d[0], 'sapphs', $d[1], $d[2], $d[3], $d[4], 800 + $i]);
$st = $pdo->prepare("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES (?,?,?,?)");
$st->execute(['lets.levy_percent', '1', '2004-01-01', 'BVLETS (FY26 working sheet: Sa6 on Sa600)']);
$st->execute(['lets.levy_on', 'received', '2004-01-01', 'Example – to check with BVLETS (question 76)']);

// four people pay in sapphs (example account numbers)
$sp = $pdo->query("SELECT p.id FROM people p JOIN occupancies o ON o.person_id=p.id WHERE o.moved_out IS NULL AND p.carer_person_id IS NULL AND o.role IN ('owner','tenant') ORDER BY p.id LIMIT 4 OFFSET 2")->fetchAll(PDO::FETCH_COLUMN);
$ins = $pdo->prepare("INSERT INTO payment_choices (person_id,currency,lets_account,from_date,entered_by) VALUES (?,?,?,?,1)");
foreach ($sp as $i => $pid) $ins->execute([$pid, 'sapphs', sprintf('EX%04d', 100 + $i), '2025-06-01']);

$L = $pdo->prepare("INSERT INTO sapphs_ledger (tx_date,kind,person_id,amount,description,period_start,decision_ref,bvlets_status,bvlets_ref,recorded_by,recorded_at,related_id,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1)");
$L->execute(['2026-05-01', 'opening', null, 1000.00, 'Opening balance (made-up)', null, 'BVLETS statement 30 Apr 2026 (example)', 'recorded', 'statement', 1, '2026-05-01 09:00:00', null]);
$L->execute(['2026-06-20', 'charge', $sp[1], 30.00, '10 hay bales at Sa3', null, null, 'recorded', 'T-1001', 1, '2026-06-21 10:00:00', null]);
$L->execute(['2026-06-21', 'levy', null, -0.30, '1% BVLETS levy on the hay', null, null, 'recorded', 'T-1001', 1, '2026-06-21 10:00:00', null]);
$L->execute(['2026-09-14', 'work_contract', $sp[2], -120.00, 'Slashing the north paddock, 6 h at Sa20', null, 'SFG + CC approval 2 Sep 2026 (example)', 'recorded', 'T-1044', 1, '2026-09-20 10:00:00', null]);
$L->execute(['2026-10-02', 'membership', null, -25.00, 'BVLETS membership 2026–27', null, null, 'recorded', 'T-1051', 1, '2026-10-02 10:00:00', null]);
$L->execute(['2026-11-10', 'charge', $sp[0], 15.00, 'Pumpkins from the garden', null, null, 'to_record', null, null, null, null]);
$pdo->prepare("INSERT INTO sapphs_reconciliations (statement_date,statement_balance,bms_balance,note,checked_by) VALUES (?,?,?,?,1)")->execute(['2026-10-31', 884.70, 884.70, null]);
