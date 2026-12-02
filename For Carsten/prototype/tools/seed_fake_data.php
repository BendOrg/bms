<?php
// Fills the prototype database with MADE-UP data. No real residents.
// Usage: php tools/seed_fake_data.php   (uses config.php)
declare(strict_types=1);
require __DIR__ . '/../core/db.php';
$pdo = db();
mt_srand(42); // same fake data every time

foreach (['tax_returns','payg_instalments','term_deposits','interest_receipts','payment_plans','debt_steps','receivables','receivable_imports','balance_checks','fund_openings','account_map','cw_fund_checks','asset_events','asset_provisions','assets','budget_actual_rows','budget_actual_imports','waste_extras','budget_changes','budget_versions','budget_adjustments','budget_lines','budget_years','funds','sapphs_reconciliations','sapphs_ledger','payment_choices','wh_paper_sheets','public_holidays','elec_bills','elec_quarters','elec_readings','elec_community','wh_exemptions','wh_entries','tasks','projects','policy_settings','policy_setting_defs','change_requests','final_accounts','electricity_agreements','person_groups','occupancies','households','lot_owners','organisations','lots','users','groups_tree','people','modules'] as $t) {
    $pdo->exec("SET FOREIGN_KEY_CHECKS=0; DELETE FROM `$t`; ALTER TABLE `$t` AUTO_INCREMENT=1; SET FOREIGN_KEY_CHECKS=1;");
}

$pdo->exec("TRUNCATE TABLE audit_log"); // prototype only: TRUNCATE skips the no-delete trigger. Never run the seed on the live site.
$pdo->exec("INSERT INTO modules (code,name,enabled,sort_order) VALUES
 ('register','Who lives where',1,1),('budget','Budget & levies',1,2),('workhours','Work hours',1,3),
 ('receipts','Receipts',0,4),('electricity','Electricity',1,5),('sapphs','Sapphs',1,7),('levies','Levies',0,6),('documents','Documents',0,9)");

$first = ['Alex','Sam','Jo','Robin','Kim','Lee','Morgan','Pat','Chris','Jamie','Taylor','Jordan','Casey','Riley','Avery','Quinn','Drew','Sage','Rowan','Ellis','Harper','Kai','Noa','Remy','Luca','Mia','Ana','Tom','Ivy','Ben','Zoe','Max','Ruby','Leo','Ada','Finn','Isla','Hugo','Nell','Otto'];
$last  = ['Example','Sample','Testing','Placeholder','Demo','Mockford','Fakely','Dummy','Trial','Pretend','Madeup','Notreal','Fiction','Imaginary','Specimen','Draft','Model','Pilot','Rehearsal','Stand-in'];
$person = function(string $f, string $l) use ($pdo): int {
    $slug = strtolower($f . '.' . preg_replace('/[^a-z]/i', '', $l));
    $st = $pdo->prepare("INSERT INTO people (first_name,last_name,email,phone) VALUES (?,?,?,?)");
    $st->execute([$f, $l, $slug . '@example.org', '04' . str_pad((string)mt_rand(0, 99999999), 8, '0', STR_PAD_LEFT)]);
    return (int)$pdo->lastInsertId();
};
$names = [];
foreach ($last as $l) foreach ($first as $f) $names[] = [$f, $l];
shuffle($names);
$ni = 0;
$next = function() use (&$names, &$ni, $person): int { [$f, $l] = $names[$ni++]; return $person($f, $l); };

// Groups
$g = fn(?int $parent, string $kind, string $name) => ($pdo->prepare("INSERT INTO groups_tree (parent_id,kind,name) VALUES (?,?,?)")->execute([$parent, $kind, $name]) ? (int)$pdo->lastInsertId() : 0);
$cc  = $g(null, 'committee', 'Coordination Committee');
$lfg = $g(null, 'focus_group', 'Land Focus Group');
$sfg = $g(null, 'focus_group', 'Social Focus Group');
$tfg = $g(null, 'focus_group', 'Technical Focus Group');
$teams = [$g($lfg, 'team', 'Pasture & weeds'), $g($lfg, 'team', 'Community garden'), $g($sfg, 'team', 'Neighbourhood House'),
          $g($tfg, 'team', 'Technical Team'), $g($tfg, 'team', 'Building Assets Team'), $g($cc, 'team', 'Finance team')];
$allGroups = array_merge([$cc, $lfg, $sfg, $tfg], $teams);

// Organisation (housing co-operative) with a contact person
$coopContact = $next();
$pdo->prepare("INSERT INTO organisations (name,contact_person_id) VALUES (?,?)")->execute(['Housing co-op (example)', $coopContact]);
$coop = (int)$pdo->lastInsertId();

$insLot = $pdo->prepare("INSERT INTO lots (lot_no,street_no,unit_entitlement,households_count) VALUES (?,?,?,?)");
$insHh  = $pdo->prepare("INSERT INTO households (lot_id,label,pays_electricity,does_work_hours) VALUES (?,?,?,?)");
$insOwn = $pdo->prepare("INSERT INTO lot_owners (lot_id,person_id,organisation_id,owned_from,owned_to) VALUES (?,?,?,?,?)");
$insOcc = $pdo->prepare("INSERT INTO occupancies (person_id,household_id,role,moved_in,moved_out) VALUES (?,?,?,?,?)");
$insAg  = $pdo->prepare("INSERT INTO electricity_agreements (household_id,version,signed_on,info_pack_given_on) VALUES (?,?,?,?)");
$insPg  = $pdo->prepare("INSERT IGNORE INTO person_groups (person_id,group_id) VALUES (?,?)");
$date = fn(int $y1, int $y2) => sprintf('%d-%02d-%02d', mt_rand($y1, $y2), mt_rand(1, 12), mt_rand(1, 28));

$neighbourPerson = null;
for ($n = 1; $n <= 24; $n++) {
    $two = in_array($n, [4, 9, 14, 19, 20, 21, 22], true);
    // unit entitlements in the registered scheme's style (2021: 160/154/148/130/123, from land values) – made up per lot
    $insLot->execute([sprintf('L%02d', $n), (string)$n, [123, 130, 148, 154, 160][mt_rand(100, 350) % 5], $two ? 2 : 1]);
    $lot = (int)$pdo->lastInsertId();
    $isCoop = $n >= 19 && $n <= 23;
    $absentOwner = in_array($n, [6, 15], true);
    $owner = null;
    if ($isCoop) {
        $insOwn->execute([$lot, null, $coop, '2012-07-01', null]);
    } else {
        // earlier owner for a few lots (sold)
        if (in_array($n, [3, 11], true)) { $old = $next(); $insOwn->execute([$lot, $old, null, '2009-03-01', '2021-06-30']); }
        $owner = $next();
        $insOwn->execute([$lot, $owner, null, in_array($n, [3, 11], true) ? '2021-07-01' : $date(2009, 2020), null]);
    }
    foreach ($two ? ['a', 'b'] : [''] as $suffix) {
        $insHh->execute([$lot, $n . $suffix, 1, 1]);
        $hh = (int)$pdo->lastInsertId();
        if ($n === 17) continue; // vacant lot/household
        $insAg->execute([$hh, mt_rand(0, 3) ? '2024.1' : '2026.1', $date(2024, 2026), $date(2024, 2026)]);
        // residents
        $residents = [];
        if (!$isCoop && !$absentOwner && $suffix !== 'b') {
            $insOcc->execute([$owner, $hh, 'owner', $date(2010, 2022), null]);
            $residents[] = $owner;
        } else {
            $p = $next(); $insOcc->execute([$p, $hh, 'tenant', $date(2018, 2026), null]); $residents[] = $p;
        }
        if (mt_rand(0, 2) > 0) { $p = $next(); $insOcc->execute([$p, $hh, mt_rand(0, 3) ? 'family' : 'tenant', $date(2015, 2026), null]); $residents[] = $p; }
        // a former resident (history)
        if (mt_rand(0, 3) === 0) {
            $p = $next(); $in = $date(2012, 2018); $out = $date(2019, 2025);
            $insOcc->execute([$p, $hh, 'tenant', $in, $out]);
        }
        foreach ($residents as $r) $insPg->execute([$r, $allGroups[array_rand($allGroups)]]);
        $neighbourPerson ??= $residents[0];
    }
}
// one recent move-out with an open final account
$o = $pdo->query("SELECT id FROM occupancies WHERE moved_out IS NULL AND role='tenant' ORDER BY id DESC LIMIT 1")->fetchColumn();
$pdo->prepare("UPDATE occupancies SET moved_out='2026-11-15' WHERE id=?")->execute([$o]);
$pdo->prepare("INSERT INTO final_accounts (occupancy_id,raised_on) VALUES (?, '2026-11-15')")->execute([$o]);

// Example: the owner of lot 17 hasn't built yet and is house-sitting at house 11 for three months.
$own17 = $pdo->query("SELECT lo.person_id FROM lot_owners lo JOIN lots l ON l.id=lo.lot_id WHERE l.lot_no='L17' AND lo.owned_to IS NULL")->fetchColumn();
$hh11  = $pdo->query("SELECT hh.id FROM households hh JOIN lots l ON l.id=hh.lot_id WHERE l.lot_no='L11' LIMIT 1")->fetchColumn();
$pdo->prepare("INSERT INTO occupancies (person_id,household_id,role,moved_in,expected_until) VALUES (?,?,?,?,?)")->execute([$own17, $hh11, 'housesitter', '2026-11-01', '2027-01-31']);
$hh6 = $pdo->query("SELECT hh.id FROM households hh JOIN lots l ON l.id=hh.lot_id WHERE l.lot_no='L06' LIMIT 1")->fetchColumn();
$pdo->prepare("INSERT INTO occupancies (person_id,household_id,role,moved_in,moved_out) VALUES (?,?,?,?,?)")->execute([$own17, $hh6, 'housesitter', '2025-03-01', '2025-05-31']);

$skPerson = (int)$pdo->query("SELECT p.id FROM people p JOIN occupancies o ON o.person_id=p.id WHERE o.role='owner' AND o.moved_out IS NULL AND p.carer_person_id IS NULL ORDER BY p.id LIMIT 1 OFFSET 9")->fetchColumn();
$convPerson = (int)$pdo->query("SELECT p.id FROM people p JOIN occupancies o ON o.person_id=p.id WHERE o.role='owner' AND o.moved_out IS NULL AND p.carer_person_id IS NULL AND p.id<>" . (int)$neighbourPerson . " ORDER BY p.id LIMIT 1 OFFSET 5")->fetchColumn();
$pdo->prepare("INSERT INTO users (person_id,username,role) VALUES (NULL,'treasurer','admin'),(NULL,'bookkeeper','finance'),(NULL,'secretary','secretary'),(?,'convenor','group'),(?,'neighbour','neighbour'),(?,'housesitter','neighbour'),(NULL,'auditor','auditor'),(?,'sapphskeeper','sapphs')")->execute([$convPerson, $neighbourPerson, $own17, $skPerson]);

require __DIR__ . "/seed_workhours.php";
require __DIR__ . "/seed_electricity.php";
require __DIR__ . "/seed_sapphs.php";
require __DIR__ . "/seed_capitalworks.php";
require __DIR__ . "/seed_debtors.php";
require __DIR__ . "/seed_tax.php";
require __DIR__ . "/seed_budget.php";
echo "Fake data loaded: " . $pdo->query("SELECT COUNT(*) FROM lots")->fetchColumn() . " lots, "
   . $pdo->query("SELECT COUNT(*) FROM households")->fetchColumn() . " households, "
   . $pdo->query("SELECT COUNT(*) FROM people")->fetchColumn() . " people.\n";
