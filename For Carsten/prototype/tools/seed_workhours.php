<?php
// Made-up policy settings, birthdates, tasks and hours for the work-hours prototype.
// Included from seed_fake_data.php ($pdo is set there).
declare(strict_types=1);

$defs = [
 // key, label, kind, choices, help
 ['wh.hours_per_adult_month', 'Hours per adult resident per month', 'number', null, 'Work Contributions Policy: 4 hours per adult resident per month.'],
 ['wh.hours_per_vacant_lot_month', 'Hours per vacant lot per month (owner)', 'number', null, 'Owners of vacant lots: 4 hours per lot per month.'],
 ['wh.period_months', 'Length of a period (months)', 'number', null, 'Six-monthly cycle.'],
 ['wh.period_starts', 'Months a period starts', 'text', null, 'Month numbers, comma-separated. 1,7 = January–June and July–December.'],
 ['wh.rate_dollars', 'Rate per hour not worked ($)', 'money', null, 'Charged for each hour short at the end of a period.'],
 ['wh.rate_sapphs', 'Rate per hour not worked (sapphs)', 'number', null, 'For people who pay in sapphs.'],
 ['wh.adult_age', 'Age from which someone owes hours', 'number', null, 'Children are listed under their carer until this age.'],
 ['wh.exempt_from_age', 'Age from which someone no longer owes hours', 'number', null, 'Leave empty for no upper age. An example to discuss: 75.'],
 ['wh.cutoff_days', 'Days after a period ends to enter hours', 'number', null, 'After this the period closes and the shortfall is worked out.'],
 ['wh.carry_over', 'Who may move hours to the next or previous period', 'choice', 'none=Nobody|vacant_nonresident=Non-resident owners of vacant lots|everyone=Everyone', 'Policy: only non-resident owners of vacant lots.'],
 ['wh.household_offset', 'Hours can be shared within a household', 'yesno', null, 'Not in the policy today: each adult owes their own hours.'],
 ['wh.bill_to', 'Who is billed for a shortfall', 'choice', 'lot_owner=The lot owner|person=Each person', 'Policy: unpaid hours are a debt against the lot; private landlords are debited for their tenants.'],
 ['wh.org_billing', 'How organisation-owned lots (e.g. CHL) are billed', 'choice', 'all_hours=The organisation pays for all hours owed|shortfall=The organisation pays for hours not worked, like any owner|residents=Each resident is billed for their own shortfall|none=Not billed', 'Policy clause (m): CHL pays per hour per BENCH household; in practice all hours. The written CHL agreement can\'t be found, so this may change.'],
 ['wh.org_rate', 'Rate per hour for organisation-owned lots ($)', 'money', null, 'Leave empty to use the normal rate.'],
 ['wh.org_passon', 'What is passed on from organisation lots', 'choice', 'worked=The value of the hours residents worked|received=Everything received from the organisation|none=Nothing', 'Today: the value of hours worked by BENCH residents goes to BENCH for the Burrow; Bend keeps the rest.'],
 ['wh.org_passon_to', 'Passed on to', 'text', null, 'Who receives the pass-on, e.g. BENCH.'],
 ['wh.billing_on', 'Billing for hours not worked is switched on', 'yesno', null, 'Recording works either way. Switch off if the NA stops charging.'],
 ['wh.roles_owing', 'Who in a household owes hours', 'text', null, 'Comma-separated: owner, tenant, family, visitor, housesitter, other. Visitors and house-sitters stay temporarily and don\'t owe hours.'],
 ['wh.board_nudge', 'Point people who are behind to the job board', 'yesno', null, 'Shows "N hours to go – jobs on the board" on someone\'s Work hours page. Gentle wording: not every job suits everyone (abilities, regular group work). Switch off if it doesn\'t help.'],
 ['wh.task_approver', 'Who adds tasks and says yes to own ideas', 'choice', 'convenor=The group convenor|two_members=Any two group members|meeting=The group at its meeting', 'For the finance team to decide. Prototype default: the convenor.'],
];
$st = $pdo->prepare("INSERT INTO policy_setting_defs (setting_key,module,label,kind,choices,help,sort_order) VALUES (?,?,?,?,?,?,?)");
foreach ($defs as $i => $d) $st->execute([$d[0], 'workhours', $d[1], $d[2], $d[3], $d[4], $i]);

$vals = [
 ['wh.hours_per_adult_month', '4', '2016-11-19', 'Work Contributions Policy, GM 19 Nov 2016'],
 ['wh.hours_per_vacant_lot_month', '4', '2016-11-19', 'Work Contributions Policy, GM 19 Nov 2016'],
 ['wh.period_months', '6', '2016-11-19', 'Work Contributions Policy'],
 ['wh.period_starts', '1,7', '2016-11-19', 'Work Contributions Policy'],
 ['wh.rate_dollars', '20', '2016-11-19', 'Work Contributions Policy, GM 19 Nov 2016'],
 ['wh.rate_dollars', '25', '2022-07-01', 'Rate update 2022 (example date)'],
 ['wh.rate_sapphs', '20', '2016-11-19', 'Work Contributions Policy'],
 ['wh.rate_sapphs', '25', '2022-07-01', 'Rate update 2022 (example date)'],
 ['wh.adult_age', '18', '2016-11-19', 'Work Contributions Policy ("adult resident")'],
 ['wh.exempt_from_age', '', '2016-11-19', 'No upper age in the policy'],
 ['wh.cutoff_days', '', '2016-11-19', 'Not in the policy: previous period stays open until billed'],
 ['wh.cutoff_days', '30', '2027-01-01', 'Suggestion for the finance team (example)'],
 ['wh.carry_over', 'vacant_nonresident', '2016-11-19', 'Work Contributions Policy'],
 ['wh.household_offset', '0', '2016-11-19', 'Work Contributions Policy'],
 ['wh.bill_to', 'lot_owner', '2018-09-08', 'Policy clause (l), updated 8 Sep 2018'],
 ['wh.org_billing', 'all_hours', '2016-11-19', 'Policy clause (m) and practice; agreement with CHL not found'],
 ['wh.org_rate', '', '2016-11-19', 'Same as the normal rate'],
 ['wh.org_passon', 'worked', '2016-11-19', 'Policy clause (m)'],
 ['wh.org_passon_to', 'BENCH', '2016-11-19', 'Policy clause (m)'],
 ['wh.billing_on', '1', '2016-11-19', 'Work Contributions Policy'],
 ['wh.roles_owing', 'owner,tenant,family,other', '2016-11-19', 'Work Contributions Policy ("adult resident")'],
 ['wh.board_nudge', '1', '2026-12-02', 'Tina, 2 Dec 2026 – on for now, may come out later'],
 ['wh.task_approver', 'convenor', '2026-12-02', 'Prototype default – finance team to decide'],
];
$st = $pdo->prepare("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES (?,?,?,?)");
foreach ($vals as $v) $st->execute($v);

// Birthdates (made up). Most adults; one older resident; two without a birthdate yet.
$people = $pdo->query("SELECT DISTINCT p.id FROM people p JOIN occupancies o ON o.person_id=p.id WHERE o.moved_out IS NULL ORDER BY p.id")->fetchAll(PDO::FETCH_COLUMN);
$upd = $pdo->prepare("UPDATE people SET birth_date=? WHERE id=?");
foreach ($people as $i => $pid) {
    if ($i === 3 || $i === 17) continue;                 // birthdate not known yet
    $y = $i === 5 ? 1948 : mt_rand(1950, 2004);           // one resident born 1948
    $upd->execute([sprintf('%d-%02d-%02d', $y, mt_rand(1, 12), mt_rand(1, 28)), $pid]);
}
// Children listed under a carer (and one who turns 18 during the period).
$kids = [['Mila','Example','2012-04-10'], ['Jasper','Example','2015-09-01'], ['Tess','Sample','2008-10-20'], ['Ollie','Demo','2014-02-14']];
$hosts = $pdo->query("SELECT o.household_id, o.person_id FROM occupancies o WHERE o.moved_out IS NULL AND o.role IN ('owner','tenant') ORDER BY o.id LIMIT 4 OFFSET 2")->fetchAll();
$insP = $pdo->prepare("INSERT INTO people (first_name,last_name,birth_date,carer_person_id) VALUES (?,?,?,?)");
$insO = $pdo->prepare("INSERT INTO occupancies (person_id,household_id,role,moved_in) VALUES (?,?,?,?)");
foreach ($kids as $k => $kid) {
    $insP->execute([$kid[0], $kid[1], $kid[2], $hosts[$k]['person_id']]);
    $insO->execute([(int)$pdo->lastInsertId(), $hosts[$k]['household_id'], 'family', $kid[2] < '2010-01-01' ? '2010-01-01' : $kid[2]]);
}

// Projects and tasks
$gid = fn($name) => (int)$pdo->query("SELECT id FROM groups_tree WHERE name=" . $pdo->quote($name))->fetchColumn();
$proj = $pdo->prepare("INSERT INTO projects (group_id,name) VALUES (?,?)");
$task = $pdo->prepare("INSERT INTO tasks (project_id,name,description,status,own_idea,proposed_by) VALUES (?,?,?,?,?,?)");
$plan = [
  ['Pasture & weeds', 'Main paddock care', [['Mowing the main paddock', 'Not the planted windbreak strip along the dam'], ['Blackberry control', null]]],
  ['Pasture & weeds', 'Windbreak planting', [['Planting and watering the windbreak', 'Trees go in the marked strip only']]],
  ['Community garden', 'Community garden', [['Garden working bee', null], ['Watering roster', null]]],
  ['Neighbourhood House', 'Neighbourhood House upkeep', [['Cleaning roster', null], ['Gutters and small repairs', null]]],
  ['Technical Team', 'Water and pumps', [['Pump checks', null], ['Meter reading', 'Quarterly meter and inverter readings']]],
  ['Finance team', 'Treasury', [['Finance team meetings', 'Meeting time counts (CC decision, Jan 2025)'], ['Bookkeeping', null]]],
  ['Coordination Committee', 'Coordination Committee', [['CC meetings', 'Meeting time counts (CC decision, Jan 2025)']]],
];
$taskIds = [];
foreach ($plan as [$g, $pname, $ts]) {
    $proj->execute([$gid($g), $pname]); $pidp = (int)$pdo->lastInsertId();
    foreach ($ts as [$tn, $td]) { $task->execute([$pidp, $tn, $td, 'listed', 0, null]); $taskIds[] = (int)$pdo->lastInsertId(); }
}
$windbreak = (int)$pdo->query("SELECT id FROM projects WHERE name='Windbreak planting'")->fetchColumn();

// Hours for July–November 2026 (current period), so some people are on track and some short.
$adults = $pdo->query("SELECT p.id FROM people p JOIN occupancies o ON o.person_id=p.id WHERE o.moved_out IS NULL AND p.carer_person_id IS NULL")->fetchAll(PDO::FETCH_COLUMN);
$insE = $pdo->prepare("INSERT INTO wh_entries (worker_id,credit_to_id,task_id,work_date,hours,note,entered_by) VALUES (?,?,?,?,?,?,?)");
foreach ($adults as $i => $pid) {
    $target = [0, 6, 14, 20, 26, 30][$i % 6];
    $done = 0;
    while ($done < $target) {
        $h = [1, 1.5, 2, 3, 4][mt_rand(0, 4)];
        $insE->execute([$pid, $pid, $taskIds[array_rand($taskIds)], sprintf('2026-%02d-%02d', mt_rand(7, 11), mt_rand(1, 28)), $h, null, null]);
        $done += $h;
    }
}
// The house-sitter: the host family does some hours for them, in return for the garden watering.
$own17 = (int)$pdo->query("SELECT lo.person_id FROM lot_owners lo JOIN lots l ON l.id=lo.lot_id WHERE l.lot_no='L17' AND lo.owned_to IS NULL")->fetchColumn();
$host = (int)$pdo->query("SELECT o.person_id FROM occupancies o JOIN households hh ON hh.id=o.household_id JOIN lots l ON l.id=hh.lot_id WHERE l.lot_no='L11' AND o.moved_out IS NULL LIMIT 1")->fetchColumn();
$insE->execute([$host, $own17, $taskIds[0], '2026-11-12', 3, 'Done for our house-sitter, who waters our garden', null]);
$insE->execute([$own17, $own17, $taskIds[4], '2026-10-03', 4, null, null]);
// An own idea waiting for the group's yes: planting a tree (the story).
$task->execute([$windbreak, 'Planted a tree near the dam', 'Own idea', 'waiting', 1, $adults[2]]);
$idea = (int)$pdo->lastInsertId();
$insE->execute([$adults[2], $adults[2], $idea, '2026-11-20', 2, 'Planted a lilly pilly', null]);
// Entered from a paper sheet by the Secretary.
$secUser = null; // users are created later in the main seed; set after
// An exemption approved by the CC (no reason stored).
$pdo->prepare("INSERT INTO wh_exemptions (person_id,from_date,to_date,share,decision_ref) VALUES (?,?,?,?,?)")->execute([$adults[7], '2026-07-01', '2026-12-31', 1, 'CC meeting 14 Jun 2026 (example)']);

// Group convenors (example): the "convenor" log-in convenes every group with projects except one,
// which another neighbour convenes – so both "you may decide" and "waiting for the convenor" can be seen.
$gs = $pdo->query("SELECT DISTINCT group_id FROM projects ORDER BY group_id")->fetchAll(PDO::FETCH_COLUMN);
$setConv = $pdo->prepare("INSERT INTO person_groups (person_id,group_id,group_role) VALUES (?,?,'convenor') ON DUPLICATE KEY UPDATE group_role='convenor'");
foreach ($gs as $i => $g) {
    $who = $i === 1 ? (int)$pdo->query("SELECT person_id FROM person_groups WHERE group_id=$g AND person_id<>$convPerson ORDER BY person_id LIMIT 1")->fetchColumn() : $convPerson;
    if ($who) $setConv->execute([$who, $g]);
}

// Job board (made up): two open jobs, one taken, one suggested by a neighbour
$gidN = fn($n) => (int)$pdo->query("SELECT id FROM groups_tree WHERE name=" . $pdo->quote($n))->fetchColumn();
$gp = function ($gid) use ($pdo) { $id = $pdo->query("SELECT id FROM projects WHERE group_id=$gid AND name='General jobs'")->fetchColumn(); if ($id) return (int)$id; $pdo->prepare("INSERT INTO projects (group_id,name) VALUES (?, 'General jobs')")->execute([$gid]); return (int)$pdo->lastInsertId(); };
$J = $pdo->prepare("INSERT INTO tasks (project_id,name,description,status,board,board_state,est_hours,needed_by,posted_by,posted_at,proposed_by,taken_by,taken_at) VALUES (?,?,?,'waiting',1,?,?,?,1,?,?,?,?)");
$J->execute([$gp($gidN('Social Focus Group')), 'Paint the wooden bench outside the Neighbourhood House', 'Paint and brushes are in the NH shed.', 'open', 3, '2027-01-31', '2026-11-28 10:00:00', null, null, null]);
$J->execute([$gp($gidN('Community garden')), 'Turn the compost bays', null, 'open', 2, null, '2026-11-30 09:00:00', null, null, null]);
$someone = (int)$pdo->query("SELECT p.id FROM people p JOIN occupancies o ON o.person_id=p.id WHERE o.moved_out IS NULL AND p.carer_person_id IS NULL ORDER BY p.id LIMIT 1 OFFSET 7")->fetchColumn();
$J->execute([$gp($gidN('Technical Team')), 'Clear leaves from the Neighbourhood House gutters', 'Ladder in the shed – two people please.', 'taken', 2, null, '2026-11-20 09:00:00', null, $someone, '2026-11-25 17:00:00']);
$J->execute([$gp($gidN('Pasture & weeds')), 'Fix the gate latch at the north paddock', null, 'suggested', 1, null, '2026-12-01 08:00:00', $someone, null, null]);
