<?php
// Register module: who lives where.
declare(strict_types=1);
require_once __DIR__ . '/model.php';

$u = current_user();

switch ($a) {

// ---------------------------------------------------------------- overview
case '':
    if (!can('register.view_all')) {
        // A neighbour sees only their own household.
        $own = own_household_ids($u);
        if (!$own) { page('Who lives where', '<p class="empty">You are not linked to a household yet.</p>'); break; }
        $lotId = (int)q("SELECT lot_id FROM households WHERE id=?", [$own[0]])->fetchColumn();
        redirect(url('register', 'lot', ['id' => $lotId]));
    }
    $search = trim($_GET['q'] ?? '');
    $stats = register_stats();
    $html = '<div class="tiles">'
        . tile($stats['lots'], 'lots') . tile($stats['households'], 'households') . tile($stats['residents'], 'residents now')
        . tile($stats['vacant'], 'households empty', $stats['vacant'] ? 'warn' : '')
        . tile($stats['open_final'], 'final accounts to do', $stats['open_final'] ? 'warn' : '', can('register.final') ? url('register', 'final') : null)
        . (can('register.edit') ? tile($stats['requests'], 'corrections to check', $stats['requests'] ? 'warn' : '', url('register', 'requests')) : '')
        . tile($stats['unconfirmed'], 'residents still to check their details')
        . '</div>';
    $html .= '<form class="bar" method="get"><input type="hidden" name="m" value="register"><input name="q" value="' . h($search) . '" placeholder="Search a name or house number"><button>Search</button>';
    if (can('register.edit')) $html .= ' <a class="btn ghost" href="' . h(url('register', 'person_new')) . '">Add a person</a>';
    if (can('register.contacts')) $html .= ' <a class="btn ghost" href="' . h(url('register', 'export')) . '">Download (CSV)</a>';
    $html .= '</form>';

    $html .= '<table><tr><th>Lot</th><th>House</th><th>Unit ent.</th><th>Households</th><th>Owner</th><th>Living there now</th><th>Agreement</th></tr>';
    foreach (lots_overview($search) as $l) {
        $hhCells = [];
        foreach ($l['households'] as $hh) {
            $names = $hh['residents'] ? implode(', ', array_map(fn($r) => person_link($r) . (in_array($r['role'], ROLE_TEMPORARY, true) ? ' <span class="tag warn">' . h(strtolower(ROLE_NAMES[$r['role']])) . '</span>' : ''), $hh['residents'])) : '<span class="tag warn">empty</span>';
            $hhCells[] = '<b>' . h($hh['label']) . '</b> ' . $names;
        }
        $agreed = array_sum(array_map(fn($hh) => $hh['agreement'] ? 1 : 0, $l['households']));
        $agTag = $agreed === count($l['households']) ? '<span class="tag ok">signed</span>' : '<span class="tag warn">' . $agreed . ' of ' . count($l['households']) . '</span>';
        $html .= '<tr><td><a href="' . h(url('register', 'lot', ['id' => $l['id']])) . '">' . h($l['lot_no']) . '</a></td><td>' . h($l['street_no']) . '</td><td class="num">' . h($l['unit_entitlement'])
            . '</td><td class="num">' . (int)$l['households_count'] . '</td><td>' . $l['owner_html'] . '</td><td>' . implode('<br>', $hhCells) . '</td><td>' . $agTag . '</td></tr>';
    }
    $html .= '</table><p class="hint">Facts only: who lives where and since when. Each rule (levies, electricity, work hours) applies its own definition of a resident.</p>';
    page('Who lives where', $html);
    break;

// ---------------------------------------------------------------- one lot
case 'lot':
    $lot = q("SELECT * FROM lots WHERE id=?", [(int)($_GET['id'] ?? 0)])->fetch();
    if (!$lot) { page('Not found', '<p class="empty">No such lot.</p>'); break; }
    $hhs = q("SELECT * FROM households WHERE lot_id=? ORDER BY label", [$lot['id']])->fetchAll();
    if (!can('register.view_all') && !array_intersect(array_column($hhs, 'id'), own_household_ids($u))) require_can('register.view_all');

    $html = '<p class="crumbs"><a href="' . h(url('register')) . '">Who lives where</a> › Lot ' . h($lot['lot_no']) . '</p>';
    $html .= '<div class="facts"><div><span>House number</span><b>' . h($lot['street_no']) . '</b></div><div><span>Unit entitlement</span><b>' . h($lot['unit_entitlement']) . '</b></div><div><span>Registered households</span><b>' . (int)$lot['households_count'] . '</b></div></div>';

    $html .= '<h2>Owners</h2><table><tr><th>Owner</th><th>From</th><th>To</th></tr>';
    foreach (lot_owner_history((int)$lot['id']) as $o) {
        $html .= '<tr' . ($o['owned_to'] ? ' class="past"' : '') . '><td>' . $o['name_html'] . '</td><td>' . fmt_date($o['owned_from']) . '</td><td>' . ($o['owned_to'] ? fmt_date($o['owned_to']) : 'now') . '</td></tr>';
    }
    $html .= '</table>';

    foreach ($hhs as $hh) {
        $ag = q("SELECT * FROM electricity_agreements WHERE household_id=? ORDER BY signed_on DESC LIMIT 1", [$hh['id']])->fetch();
        $html .= '<h2>Household ' . h($hh['label']) . '</h2><p class="flags">'
            . ($hh['pays_electricity'] ? '<span class="tag">pays electricity</span>' : '')
            . ($hh['does_work_hours'] ? '<span class="tag">does work hours</span>' : '')
            . ($ag ? '<span class="tag ok">Electricity Agreement v' . h($ag['version']) . ', signed ' . fmt_date($ag['signed_on']) . '</span>' : '<span class="tag warn">no Electricity Agreement on file</span>')
            . '</p>';
        $occ = q("SELECT o.*, p.first_name, p.last_name, p.carer_person_id FROM occupancies o JOIN people p ON p.id=o.person_id WHERE o.household_id=? ORDER BY o.moved_out IS NOT NULL, o.moved_in", [$hh['id']])->fetchAll();
        $html .= '<table><tr><th>Name</th><th>As</th><th>Moved in</th><th>Moved out</th><th></th></tr>';
        if (!$occ) $html .= '<tr><td colspan="5" class="empty">Nobody has lived here yet.</td></tr>';
        foreach ($occ as $o) {
            $act = '';
            if (!$o['moved_out'] && can('register.edit')) $act = '<a class="btn small ghost" href="' . h(url('register', 'move_out', ['id' => $o['id']])) . '">Moving out</a>';
            $html .= '<tr' . ($o['moved_out'] ? ' class="past"' : '') . '><td>' . person_link($o) . ($o['carer_person_id'] ? ' <span class="tag">child</span>' : '') . '</td><td>' . h(ROLE_NAMES[$o['role']]) . ' <span class="info" tabindex="0" title="' . h(role_help($o['role'])) . '">i</span>' . (!in_array($o['role'], roles_owing(), true) ? '<br><span class="hint">no work hours</span>' : '') . '</td><td>' . fmt_date($o['moved_in']) . '</td><td>' . ($o['moved_out'] ? fmt_date($o['moved_out']) : ($o['expected_until'] ? '<span class="tag warn">until about ' . fmt_date($o['expected_until']) . '</span>' : '<span class="tag ok">living here</span>')) . '</td><td>' . $act . '</td></tr>';
        }
        $html .= '</table>';
        if (can('register.edit')) $html .= '<p><a class="btn" href="' . h(url('register', 'move_in', ['household' => $hh['id']])) . '">Someone is moving in</a></p>';
    }
    page('Lot ' . $lot['lot_no'] . ' · house ' . $lot['street_no'], $html);
    break;

// ---------------------------------------------------------------- one person
case 'person':
    $p = q("SELECT * FROM people WHERE id=?", [(int)($_GET['id'] ?? 0)])->fetch();
    if (!$p) { page('Not found', '<p class="empty">No such person.</p>'); break; }
    $isMe = (int)($u['person_id'] ?? 0) === (int)$p['id'];
    if (!can('register.view_all') && !$isMe) require_can('register.view_all');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_can('register.edit'); check_csrf();
        $new = person_from_post();
        if ($new['first_name'] === '' || $new['last_name'] === '') { flash('First and last name are needed.'); redirect(url('register', 'person', ['id' => $p['id']])); }
        $before = array_intersect_key($p, $new);
        if ($before != $new) {
            q("UPDATE people SET first_name=?, last_name=?, email=?, phone=?, postal_address=? WHERE id=?", [...array_values($new), $p['id']]);
            audit('register', 'update', 'people', (int)$p['id'], 'Details changed: ' . $new['first_name'] . ' ' . $new['last_name'], $before, $new);
        }
        $oldG = array_map('intval', array_column(q("SELECT group_id FROM person_groups WHERE person_id=? ORDER BY group_id", [$p['id']])->fetchAll(), 'group_id'));
        $newG = array_values(array_unique(array_map('intval', (array)($_POST['groups'] ?? []))));
        sort($newG);
        if ($oldG !== $newG) {
            q("DELETE FROM person_groups WHERE person_id=?" . ($newG ? " AND group_id NOT IN (" . implode(',', $newG) . ")" : ''), [$p['id']]);   // keeps the convenor role in groups still ticked
            foreach ($newG as $gid) q("INSERT IGNORE INTO person_groups (person_id,group_id) VALUES (?,?)", [$p['id'], $gid]);
            audit('register', 'update', 'person_groups', (int)$p['id'], 'Groups changed: ' . $new['first_name'] . ' ' . $new['last_name'], ['groups' => $oldG], ['groups' => $newG]);
        }
        save_birth_date($p, $new['first_name'] . ' ' . $new['last_name']);
        flash(flash() ?? 'Saved.');
        redirect(url('register', 'person', ['id' => $p['id']]));
    }

    $html = '<p class="crumbs"><a href="' . h(url('register')) . '">Who lives where</a> › ' . h($p['first_name'] . ' ' . $p['last_name']) . '</p>';
    if ($p['carer_person_id']) $html .= '<p class="stay-now">Listed under their carer, ' . person_link(['id' => $p['carer_person_id'], 'first_name' => person_name((int)$p['carer_person_id']), 'last_name' => '']) . ', until they turn ' . h((string)(setting('wh.adult_age') ?: 'the adult age')) . '.</p>';
    $kids = q("SELECT id, first_name, last_name FROM people WHERE carer_person_id=?", [$p['id']])->fetchAll();
    if ($kids) $html .= '<p>Children listed under them: ' . implode(', ', array_map('person_link', $kids)) . '</p>';
    $html .= '<h2>Where they live or lived</h2><table><tr><th>Household</th><th>As</th><th>Moved in</th><th>Moved out</th></tr>';
    $hist = q("SELECT o.*, hh.label, hh.lot_id FROM occupancies o JOIN households hh ON hh.id=o.household_id WHERE o.person_id=? ORDER BY o.moved_in DESC", [$p['id']])->fetchAll();
    if (!$hist) $html .= '<tr><td colspan="4" class="empty">Not living at Bend (owner or contact only).</td></tr>';
    foreach ($hist as $o) {
        $html .= '<tr' . ($o['moved_out'] ? ' class="past"' : '') . '><td><a href="' . h(url('register', 'lot', ['id' => $o['lot_id']])) . '">' . h($o['label']) . '</a></td><td>' . h(ROLE_NAMES[$o['role']]) . '</td><td>' . fmt_date($o['moved_in']) . '</td><td>' . ($o['moved_out'] ? fmt_date($o['moved_out']) : 'living here') . '</td></tr>';
    }
    $html .= '</table>';
    $owns = q("SELECT l.id, l.lot_no, lo.owned_from, lo.owned_to FROM lot_owners lo JOIN lots l ON l.id=lo.lot_id WHERE lo.person_id=?", [$p['id']])->fetchAll();
    if ($owns) {
        $html .= '<h2>Owns</h2><ul>';
        foreach ($owns as $o) $html .= '<li><a href="' . h(url('register', 'lot', ['id' => $o['id']])) . '">Lot ' . h($o['lot_no']) . '</a>, ' . fmt_date($o['owned_from']) . ' to ' . ($o['owned_to'] ? fmt_date($o['owned_to']) : 'now') . '</li>';
        $html .= '</ul>';
    }
    $myGroups = array_column(q("SELECT group_id FROM person_groups WHERE person_id=?", [$p['id']])->fetchAll(), 'group_id');

    if (can('register.edit')) {
        $html .= '<h2>Details and groups</h2><form method="post" class="form">' . csrf_field() . person_fields($p) . birth_field($p) . groups_field($myGroups) . '<p><button>Save</button></p></form>';
    } else {
        $html .= '<h2>Groups</h2><p>' . (group_names($myGroups) ?: '<span class="empty">none yet</span>') . '</p>';
        if (can('register.contacts') || $isMe) {
            $html .= '<h2>Contact details</h2><div class="facts"><div><span>Email</span><b>' . h($p['email']) . '</b></div><div><span>Phone</span><b>' . h($p['phone']) . '</b></div></div>';
        } else {
            $html .= '<p class="hint">Contact details are only shown to the Secretary and the finance team.</p>';
        }
    }
    page($p['first_name'] . ' ' . $p['last_name'], $html);
    break;

// ---------------------------------------------------------------- add a person
case 'person_new':
    require_can('register.edit');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $new = person_from_post();
        if ($new['first_name'] === '' || $new['last_name'] === '') { flash('First and last name are needed.'); redirect(url('register', 'person_new')); }
        q("INSERT INTO people (first_name,last_name,email,phone,postal_address) VALUES (?,?,?,?,?)", array_values($new));
        $id = (int)db()->lastInsertId();
        audit('register', 'create', 'people', $id, 'Person added: ' . $new['first_name'] . ' ' . $new['last_name'], null, $new);
        flash('Added. Next: move them into a household from the lot\'s page.');
        redirect(url('register', 'person', ['id' => $id]));
    }
    page('Add a person', '<form method="post" class="form">' . csrf_field() . person_fields([]) . '<p><button>Add</button></p></form>');
    break;

// ---------------------------------------------------------------- moving in
case 'move_in':
    require_can('register.edit');
    $hh = q("SELECT hh.*, l.lot_no, l.id AS lot_id FROM households hh JOIN lots l ON l.id=hh.lot_id WHERE hh.id=?", [(int)($_GET['household'] ?? 0)])->fetch();
    if (!$hh) { page('Not found', '<p class="empty">No such household.</p>'); break; }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $date = $_POST['moved_in'] ?? '';
        $role = $_POST['role'] ?? '';
        $pid = (int)($_POST['person_id'] ?? 0);
        $err = !valid_date($date) ? 'Please give the moving-in date.' : (!isset(ROLE_NAMES[$role]) ? 'Please choose how they live here.' : '');
        if (!$err && !$pid) {
            $new = person_from_post();
            if ($new['first_name'] === '' || $new['last_name'] === '') $err = 'Choose someone from the list, or type a new name.';
            else {
                q("INSERT INTO people (first_name,last_name,email,phone,postal_address) VALUES (?,?,?,?,?)", array_values($new));
                $pid = (int)db()->lastInsertId();
                audit('register', 'create', 'people', $pid, 'Person added: ' . $new['first_name'] . ' ' . $new['last_name'], null, $new);
            }
        }
        if (!$err && q("SELECT COUNT(*) FROM occupancies WHERE person_id=? AND household_id=? AND moved_out IS NULL", [$pid, $hh['id']])->fetchColumn()) $err = 'This person already lives here.';
        if ($err) { flash($err); redirect(url('register', 'move_in', ['household' => $hh['id']])); }
        $until = (string)($_POST['expected_until'] ?? '');
        q("INSERT INTO occupancies (person_id,household_id,role,moved_in,expected_until) VALUES (?,?,?,?,?)", [$pid, $hh['id'], $role, $date, valid_date($until) ? $until : null]);
        $oid = (int)db()->lastInsertId();
        $name = person_name($pid);
        audit('register', 'move_in', 'occupancies', $oid, "$name moved into {$hh['label']} on " . fmt_date($date), null, ['person_id' => $pid, 'household_id' => (int)$hh['id'], 'role' => $role, 'moved_in' => $date]);
        $msg = "$name is now living in {$hh['label']}.";
        if ($role === 'owner' && !q("SELECT COUNT(*) FROM lot_owners WHERE lot_id=? AND person_id=? AND owned_to IS NULL", [$hh['lot_id'], $pid])->fetchColumn()) $msg .= ' Note: they aren\'t recorded as an owner of this lot – please check the owners list.';
        if (!q("SELECT COUNT(*) FROM electricity_agreements WHERE household_id=?", [$hh['id']])->fetchColumn()) $msg .= ' Reminder: this household has no Electricity Agreement on file yet, and new residents get the information pack.';
        flash($msg);
        redirect(url('register', 'lot', ['id' => $hh['lot_id']]));
    }
    $people = q("SELECT id, first_name, last_name FROM people ORDER BY last_name, first_name")->fetchAll();
    $opts = '<option value="">– new person (type below) –</option>';
    foreach ($people as $p) $opts .= '<option value="' . (int)$p['id'] . '">' . h($p['last_name'] . ', ' . $p['first_name']) . '</option>';
    $roles = '';
    foreach (ROLE_NAMES as $k => $v) $roles .= '<label class="radio"><input type="radio" name="role" value="' . h($k) . '"> ' . h($v) . '</label>';
    $html = '<p class="crumbs"><a href="' . h(url('register', 'lot', ['id' => $hh['lot_id']])) . '">Lot ' . h($hh['lot_no']) . '</a> › Moving in</p>'
        . '<form method="post" class="form">' . csrf_field()
        . '<label>Who<select name="person_id">' . $opts . '</select></label>'
        . '<fieldset><legend>Or a new person</legend>' . person_fields([]) . '</fieldset>'
        . '<div class="field"><span>Living here as</span>' . role_select('role', 'tenant') . '</div><label>Until about (for visitors and house-sitters, optional)<input type="date" name="expected_until"></label>'
        . '<label>Moving-in date<input type="date" name="moved_in" value="' . date('Y-m-d') . '"></label>'
        . '<p><button>Save</button> <a class="btn ghost" href="' . h(url('register', 'lot', ['id' => $hh['lot_id']])) . '">Cancel</a></p></form>';
    page('Moving into ' . $hh['label'], $html . ROLE_SCRIPT);
    break;

// ---------------------------------------------------------------- moving out
case 'move_out':
    require_can('register.edit');
    $o = q("SELECT o.*, hh.label, hh.lot_id FROM occupancies o JOIN households hh ON hh.id=o.household_id WHERE o.id=? AND o.moved_out IS NULL", [(int)($_GET['id'] ?? 0)])->fetch();
    if (!$o) { page('Not found', '<p class="empty">Nothing to change: this person has already moved out.</p>'); break; }
    $name = person_name((int)$o['person_id']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $date = $_POST['moved_out'] ?? '';
        if (!valid_date($date) || $date < $o['moved_in']) { flash('Please give a moving-out date after the moving-in date.'); redirect(url('register', 'move_out', ['id' => $o['id']])); }
        q("UPDATE occupancies SET moved_out=? WHERE id=?", [$date, $o['id']]);
        $needsFinal = in_array($o['role'], roles_owing(), true) || in_array($o['role'], ['owner', 'tenant'], true);
        if ($needsFinal) q("INSERT INTO final_accounts (occupancy_id,raised_on) VALUES (?, CURDATE())", [$o['id']]);
        audit('register', 'move_out', 'occupancies', (int)$o['id'], "$name moved out of {$o['label']} on " . fmt_date($date), ['moved_out' => null], ['moved_out' => $date]);
        flash("$name has moved out." . ($needsFinal ? " A final account (levies, electricity, unworked hours) is now on the finance team's list." : ''));
        redirect(url('register', 'lot', ['id' => $o['lot_id']]));
    }
    $html = '<form method="post" class="form">' . csrf_field()
        . '<p>' . h($name) . ' has lived in ' . h($o['label']) . ' since ' . fmt_date($o['moved_in']) . '.</p>'
        . '<label>Moving-out date<input type="date" name="moved_out" value="' . date('Y-m-d') . '"></label>'
        . '<p class="hint">They stay on the records as a former resident. The finance team gets a reminder for the final account.</p>'
        . '<p><button>Save</button> <a class="btn ghost" href="' . h(url('register', 'lot', ['id' => $o['lot_id']])) . '">Cancel</a></p></form>';
    page($name . ' is moving out', $html);
    break;

// ---------------------------------------------------------------- final accounts
case 'final':
    require_can('register.final');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $id = (int)($_POST['id'] ?? 0);
        q("UPDATE final_accounts SET done_on=CURDATE(), notes=? WHERE id=? AND done_on IS NULL", [trim($_POST['notes'] ?? ''), $id]);
        audit('register', 'final_done', 'final_accounts', $id, 'Final account done', null, ['notes' => trim($_POST['notes'] ?? '')]);
        flash('Marked as done.');
        redirect(url('register', 'final'));
    }
    $rows = q("SELECT f.*, o.person_id, o.moved_out, hh.label FROM final_accounts f JOIN occupancies o ON o.id=f.occupancy_id JOIN households hh ON hh.id=o.household_id ORDER BY f.done_on IS NOT NULL, f.raised_on DESC")->fetchAll();
    $html = '<p class="lead">When someone moves out, their final account is checked: levies, electricity to the moving-out date, and any unworked hours.</p><table><tr><th>Who</th><th>Household</th><th>Moved out</th><th>Status</th></tr>';
    if (!$rows) $html .= '<tr><td colspan="4" class="empty">Nothing to do.</td></tr>';
    foreach ($rows as $r) {
        $status = $r['done_on'] ? '<span class="tag ok">done ' . fmt_date($r['done_on']) . '</span> ' . h($r['notes'])
            : '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input name="notes" placeholder="Note (optional)"><button class="small">Done</button></form>';
        $html .= '<tr><td>' . h(person_name((int)$r['person_id'])) . '</td><td>' . h($r['label']) . '</td><td>' . fmt_date($r['moved_out']) . '</td><td>' . $status . '</td></tr>';
    }
    page('Final accounts', $html . '</table>');
    break;

// ---------------------------------------------------------------- CSV export
case 'export':
    require_can('register.contacts');
    audit('register', 'export', 'people', null, 'Register downloaded (CSV)');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="register-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Lot', 'House', 'Unit entitlement', 'Household', 'First name', 'Last name', 'As', 'Moved in', 'Email', 'Phone']);
    foreach (q("SELECT l.lot_no, l.street_no, l.unit_entitlement, hh.label, p.first_name, p.last_name, o.role, o.moved_in, p.email, p.phone
                FROM occupancies o JOIN people p ON p.id=o.person_id JOIN households hh ON hh.id=o.household_id JOIN lots l ON l.id=hh.lot_id
                WHERE o.moved_out IS NULL ORDER BY l.id, hh.label, p.last_name") as $r) fputcsv($out, $r);
    exit;

// ---------------------------------------------------------------- first log-in: welcome
case 'welcome':
    if (empty($u['person_id'])) redirect(url('register'));
    $p = q("SELECT * FROM people WHERE id=?", [$u['person_id']])->fetch();
    $homes = q("SELECT hh.id, hh.label FROM occupancies o JOIN households hh ON hh.id=o.household_id WHERE o.person_id=? AND o.moved_out IS NULL ORDER BY o.moved_in", [$p['id']])->fetchAll();
    $street = config()['street_name'] ?? '';
    $homeText = $homes ? implode(' and ', array_map(fn($x) => $x['label'] . ' ' . $street, $homes)) : 'not living at Bend';
    $myGroups = array_map('intval', array_column(q("SELECT group_id FROM person_groups WHERE person_id=?", [$p['id']])->fetchAll(), 'group_id'));

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $new = person_from_post();
        $new['postal_address'] = $p['postal_address'];
        if ($new['first_name'] === '' || $new['last_name'] === '') { flash('Your first and last name are needed.'); redirect(url('register', 'welcome')); }
        if ($new['email'] !== null && !filter_var($new['email'], FILTER_VALIDATE_EMAIL)) { flash('That email address doesn\'t look right – please check it.'); redirect(url('register', 'welcome')); }
        $before = array_intersect_key($p, $new);
        if ($before != $new) {
            q("UPDATE people SET first_name=?, last_name=?, email=?, phone=?, postal_address=? WHERE id=?", [...array_values($new), $p['id']]);
            audit('register', 'update', 'people', (int)$p['id'], 'Checked own details and changed them: ' . $new['first_name'] . ' ' . $new['last_name'], $before, $new);
        }
        $keep = array_map('intval', (array)($_POST['keep'] ?? []));
        $add = array_filter(array_map('intval', (array)($_POST['add'] ?? [])));
        $newG = array_values(array_unique(array_merge(array_intersect($myGroups, $keep), $add)));
        sort($newG); $oldG = $myGroups; sort($oldG);
        if ($newG !== $oldG) {
            q("DELETE FROM person_groups WHERE person_id=?" . ($newG ? " AND group_id NOT IN (" . implode(',', $newG) . ")" : ''), [$p['id']]);   // keeps the convenor role in groups still ticked
            foreach ($newG as $gid) q("INSERT IGNORE INTO person_groups (person_id,group_id) VALUES (?,?)", [$p['id'], $gid]);
            audit('register', 'update', 'person_groups', (int)$p['id'], 'Changed own groups: ' . $new['first_name'] . ' ' . $new['last_name'], ['groups' => $oldG], ['groups' => $newG]);
        }
        $homeFix = trim((string)($_POST['home_fix'] ?? ''));
        if ($homeFix !== '') {
            q("INSERT INTO change_requests (person_id,field,current_value,requested_value) VALUES (?,?,?,?)", [$p['id'], 'home', $homeText, mb_substr($homeFix, 0, 255)]);
            audit('register', 'request', 'change_requests', (int)db()->lastInsertId(), 'Asked for a correction to where they live: ' . $new['first_name'] . ' ' . $new['last_name'], null, ['requested' => $homeFix]);
        }
        q("UPDATE people SET details_confirmed_at=NOW() WHERE id=?", [$p['id']]);
        audit('register', 'confirm', 'people', (int)$p['id'], 'Confirmed own details: ' . $new['first_name'] . ' ' . $new['last_name']);
        flash('Thank you, that\'s all done.' . ($homeFix !== '' ? ' The Secretary will check the change to where you live.' : ''));
        redirect(url('register'));
    }

    $field = fn(string $name, string $label, string $type = 'text') =>
        '<div class="wf"><label for="f-' . $name . '">' . $label . '</label><div class="wrow">'
        . '<input id="f-' . $name . '" type="' . $type . '" name="' . $name . '" value="' . h($p[$name] ?? '') . '" readonly>'
        . '<button type="button" class="btn ghost small edit" data-for="f-' . $name . '">Edit</button></div></div>';
    $allGroups = q("SELECT g.id, g.name, p.name AS parent FROM groups_tree g LEFT JOIN groups_tree p ON p.id=g.parent_id WHERE g.active=1 ORDER BY COALESCE(p.name, g.name), g.parent_id IS NOT NULL, g.name")->fetchAll();
    $gName = []; foreach ($allGroups as $g) $gName[(int)$g['id']] = $g['parent'] ? $g['parent'] . ' › ' . $g['name'] : $g['name'];
    $chips = '';
    foreach ($myGroups as $gid) $chips .= '<label class="chip"><input type="checkbox" name="keep[]" value="' . $gid . '" checked> ' . h($gName[$gid] ?? '?') . '</label>';
    $opts = '<option value="">– add a group –</option>';
    foreach ($gName as $id => $n) if (!in_array($id, $myGroups, true)) $opts .= '<option value="' . $id . '">' . h($n) . '</option>';

    $html = '<form method="post" class="welcome">' . csrf_field()
        . '<p class="lead">We\'ve brought your details over from the old system. Please check them – you only need to do this once. Tap <b>Edit</b> to change anything. Later you can change your details any time under <b>My details</b>.</p>'
        . '<h2>About you</h2>' . $field('first_name', 'First name') . $field('last_name', 'Last name')
        . '<h2>Where you live</h2><div class="wf"><div class="wrow"><input value="' . h($homeText) . '" readonly aria-label="Where you live"><button type="button" class="btn ghost small edit" data-for="f-home_fix" data-show="1">Not right?</button></div>'
        . '<input id="f-home_fix" name="home_fix" class="hidden" placeholder="What should it be? The Secretary will check and change it."></div>'
        . '<h2>How to reach you</h2>' . $field('phone', 'Phone', 'tel') . $field('email', 'Email', 'email')
        . '<p class="hint">Only the Secretary and the finance team see your phone and email.</p>'
        . '<h2>Groups you\'re part of</h2><div class="chips">' . ($chips ?: '<span class="empty">none yet</span>') . '</div>'
        . '<p class="hint">Untick a group you\'ve left. Add any you\'re part of:</p>'
        . '<div class="row2"><select name="add[]">' . $opts . '</select><select name="add[]">' . $opts . '</select></div>'
        . '<p class="save"><button>All correct – save</button></p></form>'
        . '<script>document.querySelectorAll(".edit").forEach(function(b){b.addEventListener("click",function(){var i=document.getElementById(b.dataset.for);if(b.dataset.show){i.classList.remove("hidden");}else{i.readOnly=false;}i.focus();b.classList.add("done");b.textContent=b.dataset.show?"Thanks":"Editing";});});</script>';
    page('Welcome to the new BMS!', $html);
    break;

// ---------------------------------------------------------------- my details (any time)
case 'me':
    if (empty($u['person_id'])) redirect(url('register'));
    $p = q("SELECT * FROM people WHERE id=?", [$u['person_id']])->fetch();
    $who = $p['first_name'] . ' ' . $p['last_name'];
    $myGroups = array_map('intval', array_column(q("SELECT group_id FROM person_groups WHERE person_id=?", [$p['id']])->fetchAll(), 'group_id'));

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $op = $_POST['op'] ?? '';
        if ($op === 'details') {
            $new = person_from_post();
            if ($new['first_name'] === '' || $new['last_name'] === '') { flash('Your first and last name are needed.'); redirect(url('register', 'me')); }
            if ($new['email'] !== null && !filter_var($new['email'], FILTER_VALIDATE_EMAIL)) { flash('That email address doesn\'t look right – please check it.'); redirect(url('register', 'me')); }
            $before = array_intersect_key($p, $new);
            if ($before != $new) {
                q("UPDATE people SET first_name=?, last_name=?, email=?, phone=?, postal_address=? WHERE id=?", [...array_values($new), $p['id']]);
                audit('register', 'update', 'people', (int)$p['id'], 'Changed own details: ' . $new['first_name'] . ' ' . $new['last_name'], $before, $new);
            }
            $keep = array_map('intval', (array)($_POST['keep'] ?? []));
            $add = array_filter(array_map('intval', (array)($_POST['add'] ?? [])));
            $newG = array_values(array_unique(array_merge(array_intersect($myGroups, $keep), $add)));
            sort($newG); $oldG = $myGroups; sort($oldG);
            if ($newG !== $oldG) {
                q("DELETE FROM person_groups WHERE person_id=?" . ($newG ? " AND group_id NOT IN (" . implode(',', $newG) . ")" : ''), [$p['id']]);   // keeps the convenor role in groups still ticked
                foreach ($newG as $gid) q("INSERT IGNORE INTO person_groups (person_id,group_id) VALUES (?,?)", [$p['id'], $gid]);
                audit('register', 'update', 'person_groups', (int)$p['id'], 'Changed own groups: ' . $who, ['groups' => $oldG], ['groups' => $newG]);
            }
            save_birth_date($p, $who);
            flash(flash() ?? 'Saved.');
        } elseif ($op === 'role') {
            // Changing how you live in your own household changes who owes hours, so the Secretary checks it.
            $oid = (int)($_POST['occupancy_id'] ?? 0); $role = (string)($_POST['role'] ?? '');
            $o = q("SELECT o.*, hh.label FROM occupancies o JOIN households hh ON hh.id=o.household_id WHERE o.id=? AND o.person_id=? AND o.moved_out IS NULL", [$oid, $p['id']])->fetch();
            if ($o && isset(ROLE_NAMES[$role]) && $role !== $o['role']) {
                if (in_array($o['role'], ROLE_TEMPORARY, true) && in_array($role, ROLE_TEMPORARY, true)) {
                    q("UPDATE occupancies SET role=? WHERE id=?", [$role, $oid]);
                    audit('register', 'update', 'occupancies', $oid, "$who now staying at {$o['label']} as " . ROLE_NAMES[$role], ['role' => $o['role']], ['role' => $role]);
                    flash('Saved.');
                } else {
                    q("INSERT INTO change_requests (person_id,field,current_value,requested_value) VALUES (?,?,?,?)", [$p['id'], 'role', ROLE_NAMES[$o['role']] . ' at ' . $o['label'], ROLE_NAMES[$role] . ' at ' . $o['label']]);
                    audit('register', 'request', 'change_requests', (int)db()->lastInsertId(), "$who asked to change from " . ROLE_NAMES[$o['role']] . ' to ' . ROLE_NAMES[$role] . " at {$o['label']}");
                    flash('Thanks – the Secretary will check and change it, because it affects who owes work hours.');
                }
            }
        } elseif ($op === 'stay_add') {
            $hh = (int)($_POST['household_id'] ?? 0); $role = (string)($_POST['role'] ?? '');
            $from = (string)($_POST['moved_in'] ?? ''); $until = (string)($_POST['expected_until'] ?? '');
            $err = !$hh ? 'Choose the house.' : (!in_array($role, array_merge(ROLE_TEMPORARY, ['other']), true) ? 'Choose visitor, house-sitter or other.'
                : (!valid_date($from) ? 'Please give the date you start staying there.' : (($until !== '' && (!valid_date($until) || $until < $from)) ? 'The "until" date needs to be after the start.' : '')));
            if ($err) { flash($err); redirect(url('register', 'me')); }
            q("INSERT INTO occupancies (person_id,household_id,role,moved_in,expected_until) VALUES (?,?,?,?,?)", [$p['id'], $hh, $role, $from, $until ?: null]);
            $oid = (int)db()->lastInsertId();
            $lbl = q("SELECT label FROM households WHERE id=?", [$hh])->fetchColumn();
            audit('register', 'move_in', 'occupancies', $oid, "$who staying at $lbl as " . ROLE_NAMES[$role] . ' from ' . fmt_date($from) . ($until ? ' until about ' . fmt_date($until) : ''));
            flash('Saved.' . ($role === 'other' ? ' The Secretary will check what applies.' : ''));
        } elseif ($op === 'stay_end') {
            $oid = (int)($_POST['occupancy_id'] ?? 0);
            $o = q("SELECT o.*, hh.label FROM occupancies o JOIN households hh ON hh.id=o.household_id WHERE o.id=? AND o.person_id=? AND o.moved_out IS NULL AND o.role IN ('visitor','housesitter','other')", [$oid, $p['id']])->fetch();
            if ($o) {
                q("UPDATE occupancies SET moved_out=CURDATE() WHERE id=?", [$oid]);
                audit('register', 'move_out', 'occupancies', $oid, "$who left {$o['label']} (" . ROLE_NAMES[$o['role']] . ')');
                flash('Saved.');
            }
        }
        redirect(url('register', 'me'));
    }

    $street = config()['street_name'] ?? '';
    $homes = q("SELECT o.id, o.role, o.moved_in, o.expected_until, hh.label FROM occupancies o JOIN households hh ON hh.id=o.household_id WHERE o.person_id=? AND o.moved_out IS NULL ORDER BY FIELD(o.role,'visitor','housesitter','other'), o.moved_in", [$p['id']])->fetchAll();
    $owns = q("SELECT l.id, l.street_no FROM lot_owners lo JOIN lots l ON l.id=lo.lot_id WHERE lo.person_id=? AND lo.owned_to IS NULL", [$p['id']])->fetchAll();
    $allGroups = q("SELECT g.id, g.name, p.name AS parent FROM groups_tree g LEFT JOIN groups_tree p ON p.id=g.parent_id WHERE g.active=1 ORDER BY COALESCE(p.name, g.name), g.parent_id IS NOT NULL, g.name")->fetchAll();
    $gName = []; foreach ($allGroups as $g) $gName[(int)$g['id']] = $g['parent'] ? $g['parent'] . ' › ' . $g['name'] : $g['name'];
    $chips = '';
    foreach ($myGroups as $gid) $chips .= '<label class="chip"><input type="checkbox" name="keep[]" value="' . $gid . '" checked> ' . h($gName[$gid] ?? '?') . '</label>';
    $gOpts = '<option value="">– add a group –</option>';
    foreach ($gName as $id => $n) if (!in_array($id, $myGroups, true)) $gOpts .= '<option value="' . $id . '">' . h($n) . '</option>';

    $html = '<div class="cols"><form method="post" class="welcome">' . csrf_field() . '<input type="hidden" name="op" value="details">'
        . '<h2>About you</h2>' . person_fields($p) . birth_field($p)
        . '<p class="hint">Only the Secretary and the finance team see your phone, email and date of birth.</p>'
        . '<h2>Groups you\'re part of</h2><div class="chips">' . ($chips ?: '<span class="empty">none yet</span>') . '</div>'
        . '<div class="row2" style="margin-top:8px"><select name="add[]">' . $gOpts . '</select><select name="add[]">' . $gOpts . '</select></div>'
        . '<p class="save"><button>Save</button></p></form>';

    $hhOpts = '<option value="">– house –</option>';
    foreach (q("SELECT id, label FROM households ORDER BY CAST(label AS UNSIGNED), label")->fetchAll() as $x) $hhOpts .= '<option value="' . (int)$x['id'] . '">' . h($x['label'] . ' ' . $street) . '</option>';

    $html .= '<div class="welcome"><h2>Where you live</h2>';
    if (!$homes && !$owns) $html .= '<p class="empty">Not linked to a house yet. If that\'s wrong, tell the Secretary.</p>';
    foreach ($homes as $x) {
        $temp = in_array($x['role'], ROLE_TEMPORARY, true) || $x['role'] === 'other';
        $html .= '<form method="post" class="liverow">' . csrf_field() . '<input type="hidden" name="op" value="role"><input type="hidden" name="occupancy_id" value="' . (int)$x['id'] . '">'
            . '<b>' . h($x['label'] . ' ' . $street) . '</b>' . role_select('role', $x['role']) . '<button class="small">Save</button>'
            . ($x['expected_until'] ? '<span class="hint">staying until about ' . fmt_date($x['expected_until']) . '</span>' : '') . '</form>';
        if ($temp) $html .= '<form method="post" class="inline endstay">' . csrf_field() . '<input type="hidden" name="op" value="stay_end"><input type="hidden" name="occupancy_id" value="' . (int)$x['id'] . '"><button class="small ghost-btn">I\'ve left ' . h($x['label']) . '</button></form>';
    }
    $homeLots = array_map('intval', array_column(q("SELECT DISTINCT hh.lot_id FROM occupancies o JOIN households hh ON hh.id=o.household_id WHERE o.person_id=? AND o.moved_out IS NULL AND o.role NOT IN ('visitor','housesitter')", [$p['id']])->fetchAll(), 'lot_id'));
    foreach ($owns as $x) if (!in_array((int)$x['id'], $homeLots, true)) $html .= '<p class="liverow"><b>' . h($x['street_no'] . ' ' . $street) . '</b> <span class="hint">you own this lot (not living there)</span></p>';
    $html .= '<details><summary>Staying at another house for a while?</summary><form method="post" class="stayform">' . csrf_field() . '<input type="hidden" name="op" value="stay_add">'
        . '<div class="row2"><label>House<select name="household_id">' . $hhOpts . '</select></label><label>As' . role_select('role', 'housesitter', ['visitor', 'housesitter', 'other']) . '</label></div>'
        . '<div class="row2"><label>From<input type="date" name="moved_in" value="' . date('Y-m-d') . '"></label><label>Until about (optional)<input type="date" name="expected_until"></label></div>'
        . '<p class="save"><button>Save</button></p></form></details>'
        . '<p class="hint">Changing how you live in your own home goes to the Secretary to check, because it affects who owes work hours.</p></div></div>' . ROLE_SCRIPT;
    if (module_on('sapphs')) {
        require_once __DIR__ . '/../workhours/model.php';
        $pc = payment_choice((int)$p['id'], date('Y-m-d'));
        $html .= '<div class="welcome wide"><h2>Paying for hours not worked</h2><p>' . ($pc['currency'] === 'sapphs' ? 'In <b>sapphs</b>' . ($pc['lets_account'] ? ' (BVLETS account ' . h($pc['lets_account']) . ')' : '') : 'In <b>dollars</b> (an invoice)') . '. <a href="' . h(url('sapphs', 'choice')) . '">Change</a></p></div>';
    }
    page('My details', $html);
    break;

// ---------------------------------------------------------------- corrections asked for by neighbours
case 'requests':
    require_can('register.edit');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $id = (int)($_POST['id'] ?? 0);
        q("UPDATE change_requests SET done_on=CURDATE(), done_note=? WHERE id=? AND done_on IS NULL", [trim($_POST['note'] ?? ''), $id]);
        audit('register', 'request_done', 'change_requests', $id, 'Correction checked', null, ['note' => trim($_POST['note'] ?? '')]);
        flash('Marked as done.');
        redirect(url('register', 'requests'));
    }
    $rows = q("SELECT * FROM change_requests ORDER BY done_on IS NOT NULL, created_at DESC")->fetchAll();
    $html = '<p class="lead">Changes neighbours asked for that they can\'t make themselves, such as where they live. Make the change on the lot\'s page, then mark it done.</p><table><tr><th>Who</th><th>Says now</th><th>Should be</th><th>Asked</th><th>Status</th></tr>';
    if (!$rows) $html .= '<tr><td colspan="5" class="empty">Nothing to check.</td></tr>';
    foreach ($rows as $r) {
        $status = $r['done_on'] ? '<span class="tag ok">done ' . fmt_date($r['done_on']) . '</span> ' . h($r['done_note'])
            : '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input name="note" placeholder="Note (optional)"><button class="small">Done</button></form>';
        $html .= '<tr><td>' . person_link(['id' => $r['person_id'], 'first_name' => person_name((int)$r['person_id']), 'last_name' => '']) . '</td><td>' . h($r['current_value']) . '</td><td>' . h($r['requested_value']) . '</td><td>' . fmt_date($r['created_at']) . '</td><td>' . $status . '</td></tr>';
    }
    page('Corrections to check', $html . '</table>');
    break;

default:
    http_response_code(404);
    page('Not found', '<p class="empty">No such page.</p>');
}
