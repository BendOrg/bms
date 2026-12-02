<?php
// Register module: queries and small view helpers.
declare(strict_types=1);

const ROLE_NAMES = ['owner' => 'Owner', 'tenant' => 'Tenant', 'family' => 'Family or partner', 'visitor' => 'Visitor', 'housesitter' => 'House-sitter', 'other' => 'Other'];
const ROLE_TEMPORARY = ['visitor', 'housesitter'];

/** Roles that owe work hours: a policy setting, never code. */
function roles_owing(?string $onDate = null): array {
    return array_filter(array_map('trim', explode(',', (string)setting('wh.roles_owing', $onDate))));
}
/** The little (i) text for a role, built from the settings. */
function role_help(string $role): string {
    $owes = in_array($role, roles_owing(), true) ? 'is responsible for work hours' : 'is not responsible for work hours';
    return match ($role) {
        'owner'       => 'Owns the lot and lives here; ' . $owes . '.',
        'tenant'      => 'Lives here long term; ' . $owes . '.',
        'family'      => 'Family member or partner living here; ' . $owes . '.',
        'visitor'     => 'Stays here temporarily; ' . $owes . '.',
        'housesitter' => 'Lives here temporarily, looking after the house; ' . $owes . '.',
        default       => 'Something else – the Secretary will check what applies; for now ' . $owes . '.',
    };
}
function role_select(string $name, string $selected, array $only = []): string {
    $opts = '';
    foreach (ROLE_NAMES as $k => $v) {
        if ($only && !in_array($k, $only, true)) continue;
        $opts .= '<option value="' . h($k) . '" data-help="' . h(role_help($k)) . '"' . ($k === $selected ? ' selected' : '') . '>' . h($v) . '</option>';
    }
    return '<span class="rolepick"><select name="' . h($name) . '" class="role-select">' . $opts . '</select><span class="info" tabindex="0" aria-label="What this means">i</span><span class="role-help">' . h($selected ? role_help($selected) : '') . '</span></span>';
}
const ROLE_SCRIPT = '<script>document.querySelectorAll(".role-select").forEach(function(s){function u(){var o=s.options[s.selectedIndex];s.parentNode.querySelector(".role-help").textContent=o?o.dataset.help:"";}s.addEventListener("change",u);u();});</script>';

/** Households a person may see: where they live now, and the households on lots they own. */
function own_household_ids(array $user): array {
    if (empty($user['person_id'])) return [];
    return array_map('intval', array_column(q("SELECT household_id AS id FROM occupancies WHERE person_id=? AND moved_out IS NULL
        UNION SELECT hh.id FROM lot_owners lo JOIN households hh ON hh.lot_id=lo.lot_id WHERE lo.person_id=? AND lo.owned_to IS NULL", [$user['person_id'], $user['person_id']])->fetchAll(), 'id'));
}

function register_stats(): array {
    return [
        'lots'       => (int)q("SELECT COUNT(*) FROM lots")->fetchColumn(),
        'households' => (int)q("SELECT COUNT(*) FROM households")->fetchColumn(),
        'residents'  => (int)q("SELECT COUNT(DISTINCT person_id) FROM occupancies WHERE moved_out IS NULL")->fetchColumn(),
        'vacant'     => (int)q("SELECT COUNT(*) FROM households hh WHERE NOT EXISTS (SELECT 1 FROM occupancies o WHERE o.household_id=hh.id AND o.moved_out IS NULL)")->fetchColumn(),
        'open_final' => (int)q("SELECT COUNT(*) FROM final_accounts WHERE done_on IS NULL")->fetchColumn(),
        'requests'   => (int)q("SELECT COUNT(*) FROM change_requests WHERE done_on IS NULL")->fetchColumn(),
        'unconfirmed'=> (int)q("SELECT COUNT(DISTINCT o.person_id) FROM occupancies o JOIN people p ON p.id=o.person_id WHERE o.moved_out IS NULL AND p.details_confirmed_at IS NULL AND p.carer_person_id IS NULL")->fetchColumn(),
    ];
}

function tile(int $n, string $label, string $cls = '', ?string $href = null): string {
    $inner = '<b>' . $n . '</b><span>' . h($label) . '</span>';
    return $href ? '<a class="tile ' . $cls . '" href="' . h($href) . '">' . $inner . '</a>' : '<div class="tile ' . $cls . '">' . $inner . '</div>';
}

function person_link(array $p): string {
    $id = $p['person_id'] ?? $p['id'];
    return '<a href="' . h(url('register', 'person', ['id' => $id])) . '">' . h($p['first_name'] . ' ' . $p['last_name']) . '</a>';
}
function person_name(int $id): string {
    $p = q("SELECT first_name, last_name FROM people WHERE id=?", [$id])->fetch();
    return $p ? $p['first_name'] . ' ' . $p['last_name'] : '?';
}

function owner_html(array $o): string {
    if ($o['organisation_id']) {
        $c = $o['contact_person_id'] ? ' <span class="hint">(contact: ' . person_link(['id' => $o['contact_person_id'], 'first_name' => $o['c_first'], 'last_name' => $o['c_last']]) . ')</span>' : ' <span class="tag warn">no contact person</span>';
        return h($o['org_name']) . $c;
    }
    return person_link(['id' => $o['person_id'], 'first_name' => $o['first_name'], 'last_name' => $o['last_name']]);
}

function lot_owner_history(int $lotId, bool $currentOnly = false): array {
    $rows = q("SELECT lo.*, p.first_name, p.last_name, org.name AS org_name, org.contact_person_id, c.first_name AS c_first, c.last_name AS c_last
               FROM lot_owners lo
               LEFT JOIN people p ON p.id=lo.person_id
               LEFT JOIN organisations org ON org.id=lo.organisation_id
               LEFT JOIN people c ON c.id=org.contact_person_id
               WHERE lo.lot_id=?" . ($currentOnly ? " AND lo.owned_to IS NULL" : "") . " ORDER BY lo.owned_from DESC", [$lotId])->fetchAll();
    foreach ($rows as &$r) $r['name_html'] = owner_html($r);
    return $rows;
}

function lots_overview(string $search = ''): array {
    $lots = q("SELECT * FROM lots ORDER BY CAST(street_no AS UNSIGNED), lot_no")->fetchAll();
    $out = [];
    foreach ($lots as $l) {
        $owners = lot_owner_history((int)$l['id'], true);
        $l['owner_html'] = $owners ? implode('<br>', array_column($owners, 'name_html')) : '<span class="tag warn">unknown</span>';
        $l['households'] = [];
        $text = $l['lot_no'] . ' ' . $l['street_no'] . ' ' . strip_tags($l['owner_html']);
        foreach (q("SELECT * FROM households WHERE lot_id=? ORDER BY label", [$l['id']])->fetchAll() as $hh) {
            $hh['residents'] = q("SELECT o.person_id, o.role, p.first_name, p.last_name FROM occupancies o JOIN people p ON p.id=o.person_id WHERE o.household_id=? AND o.moved_out IS NULL ORDER BY o.moved_in", [$hh['id']])->fetchAll();
            $hh['agreement'] = (bool)q("SELECT COUNT(*) FROM electricity_agreements WHERE household_id=?", [$hh['id']])->fetchColumn();
            foreach ($hh['residents'] as $r) $text .= ' ' . $r['first_name'] . ' ' . $r['last_name'];
            $text .= ' ' . $hh['label'];
            $l['households'][] = $hh;
        }
        if ($search === '' || stripos($text, $search) !== false) $out[] = $l;
    }
    return $out;
}

function person_from_post(): array {
    $t = fn($k) => trim((string)($_POST[$k] ?? ''));
    return ['first_name' => $t('first_name'), 'last_name' => $t('last_name'), 'email' => $t('email') ?: null, 'phone' => $t('phone') ?: null, 'postal_address' => $t('postal_address') ?: null];
}

function person_fields(array $p): string {
    $f = fn($name, $label, $type = 'text') => '<label>' . $label . '<input type="' . $type . '" name="' . $name . '" value="' . h($p[$name] ?? '') . '"></label>';
    return '<div class="row2">' . $f('first_name', 'First name') . $f('last_name', 'Last name') . '</div>'
        . '<div class="row2">' . $f('email', 'Email', 'email') . $f('phone', 'Phone', 'tel') . '</div>'
        . $f('postal_address', 'Postal address (if not living at Bend)');
}

function groups_field(array $selected): string {
    $html = '<div class="field"><span>Focus groups and teams</span><div class="checks">';
    foreach (q("SELECT g.*, p.name AS parent FROM groups_tree g LEFT JOIN groups_tree p ON p.id=g.parent_id WHERE g.active=1 ORDER BY COALESCE(p.name, g.name), g.parent_id IS NOT NULL, g.name")->fetchAll() as $g) {
        $label = $g['parent'] ? $g['parent'] . ' › ' . $g['name'] : $g['name'];
        $html .= '<label class="check"><input type="checkbox" name="groups[]" value="' . (int)$g['id'] . '"' . (in_array((int)$g['id'], array_map('intval', $selected), true) ? ' checked' : '') . '> ' . h($label) . '</label>';
    }
    return $html . '</div></div>';
}

function group_names(array $ids): string {
    if (!$ids) return '';
    $in = implode(',', array_map('intval', $ids));
    return h(implode(', ', array_column(q("SELECT name FROM groups_tree WHERE id IN ($in) ORDER BY name")->fetchAll(), 'name')));
}

function birth_field(array $p): string {
    return '<label>Date of birth <span class="hint">(only you, the Secretary and the finance team see this)</span><input type="date" name="birth_date" value="' . h($p['birth_date'] ?? '') . '"></label>';
}
/** Saves a birthdate change from the form, with an audit entry. */
function save_birth_date(array $p, string $who): void {
    if (!array_key_exists('birth_date', $_POST)) return;
    $b = trim((string)$_POST['birth_date']);
    if ($b !== '' && (!valid_date($b) || $b > date('Y-m-d'))) { flash('That date of birth doesn\'t look right.'); return; }
    $b = $b ?: null;
    if ($b !== ($p['birth_date'] ?? null)) {
        q("UPDATE people SET birth_date=? WHERE id=?", [$b, $p['id']]);
        audit('register', 'update', 'people', (int)$p['id'], 'Date of birth changed: ' . $who, ['birth_date' => $p['birth_date'] ? 'set' : null], ['birth_date' => $b ? 'set' : null]);
    }
}
