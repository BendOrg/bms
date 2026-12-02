<?php
// Core pages: audit trail and module switches.
declare(strict_types=1);

if ($a === 'audit') {
    require_can('audit.view');
    require_once __DIR__ . '/../modules/register/model.php';
    // filters: dates, module, who, words
    $from = valid_date((string)($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-d', strtotime('-30 days'));
    $to   = valid_date((string)($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');
    $mod  = preg_replace('/[^a-z_]/', '', (string)($_GET['module'] ?? ''));
    $who  = (int)($_GET['user'] ?? 0);
    $text = trim((string)($_GET['q'] ?? ''));
    $where = "l.happened_at >= ? AND l.happened_at < DATE_ADD(?, INTERVAL 1 DAY)"; $args = [$from, $to];
    if ($mod !== '') { $where .= " AND l.module=?"; $args[] = $mod; }
    if ($who) { $where .= " AND l.user_id=?"; $args[] = $who; }
    if ($text !== '') { $where .= " AND l.summary LIKE ?"; $args[] = '%' . $text . '%'; }

    if (($_GET['csv'] ?? '') === '1') {
        $v = audit_verify(true);
        audit('core', 'audit_export', 'audit_log', null, "Audit trail downloaded: $from to $to" . ($mod ? ", module $mod" : '') . ($text ? ", words \"$text\"" : ''));
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="bms-audit-trail_' . $from . '_to_' . $to . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['# Bend BMS audit trail, ' . $from . ' to ' . $to . ', downloaded ' . date('Y-m-d H:i') . ' by ' . current_user()['username']]);
        fputcsv($out, ['# Chain check at download: ' . ($v['ok'] ? 'intact, ' . $v['total'] . ' entries; last fingerprint ' . $v['last_hash'] : 'BROKEN at entry ' . $v['first_bad'] . ' – ' . $v['problem'])]);
        fputcsv($out, ['Entry', 'When', 'User', 'Role', 'IP', 'Module', 'Action', 'Table', 'Record', 'What happened', 'Before', 'After', 'Previous fingerprint', 'Fingerprint']);
        $st = q("SELECT l.*, u.username, u.role FROM audit_log l LEFT JOIN users u ON u.id=l.user_id WHERE $where ORDER BY l.id", $args);
        while ($r = $st->fetch()) fputcsv($out, [$r['id'], $r['happened_at'], $r['username'] ?? '(system or not logged in)', $r['role'] ?? '', $r['ip'], $r['module'], $r['action'], $r['table_name'], $r['record_id'], $r['summary'], $r['before_json'], $r['after_json'], $r['prev_hash'], $r['row_hash']]);
        exit;
    }

    $full = ($_GET['full'] ?? '') === '1' && can('audit.view');
    $v = audit_verify(!$full);
    $lastFull = q("SELECT checked_at FROM audit_checkpoints WHERE full_check=1 ORDER BY id DESC LIMIT 1")->fetchColumn();
    $html = '<div class="tiles">' . tile($v['total'], 'entries in the audit trail') . '</div>';
    $html .= $v['ok']
        ? '<p class="flash ok-flash"><b>Chain intact.</b> Every entry since the start is unchanged, none removed or slipped in. Latest fingerprint (entry ' . (int)($v['last_id'] ?? 0) . '): <code>' . h(substr($v['last_hash'], 0, 16)) . '…</code> <span class="hint">– note it in the monthly finance report or minutes: if the trail were ever rebuilt, this number wouldn\'t match.</span><br><span class="hint">Checked now: ' . ($full ? 'the whole trail' : 'the ' . $v['count'] . ' entries since the last check') . '. Last full check: ' . ($lastFull ? h(date('j M Y H:i', strtotime($lastFull))) : 'not yet') . '. <a href="' . h(url('core', 'audit', ['full' => 1])) . '">Check the whole trail now</a></span></p>'
        : '<p class="flash block"><b>Chain broken at entry ' . (int)$v['first_bad'] . ':</b> ' . h($v['problem']) . '. Tell the treasurer and the auditor; compare with a backup.</p>';
    $mods = q("SELECT DISTINCT module FROM audit_log ORDER BY module")->fetchAll(PDO::FETCH_COLUMN);
    $users = q("SELECT id, username FROM users ORDER BY username")->fetchAll();
    $html .= '<form method="get" class="bar policyform"><input type="hidden" name="m" value="core"><input type="hidden" name="a" value="audit">'
        . '<label>From <input type="date" name="from" value="' . h($from) . '"></label><label>to <input type="date" name="to" value="' . h($to) . '"></label>'
        . '<select name="module"><option value="">All modules</option>' . implode('', array_map(fn($m) => '<option' . ($m === $mod ? ' selected' : '') . '>' . h($m) . '</option>', $mods)) . '</select>'
        . '<select name="user"><option value="0">Everyone</option>' . implode('', array_map(fn($x) => '<option value="' . (int)$x['id'] . '"' . ((int)$x['id'] === $who ? ' selected' : '') . '>' . h($x['username']) . '</option>', $users)) . '</select>'
        . '<input name="q" value="' . h($text) . '" placeholder="Words, e.g. a name or house"><button class="small">Show</button> '
        . '<button class="small ghost-btn" name="csv" value="1">Download (CSV)</button></form>';
    $rows = q("SELECT l.*, u.username FROM audit_log l LEFT JOIN users u ON u.id=l.user_id WHERE $where ORDER BY l.id DESC LIMIT 500", $args)->fetchAll();
    $html .= '<p class="lead">Every change in the BMS – who, when, what, before and after. Entries can\'t be changed or deleted: the database refuses, and each entry carries a fingerprint of itself and the one before, so any tampering shows up above. ' . (count($rows) === 500 ? 'Showing the newest 500 – narrow the dates or download for all.' : '') . '</p>';
    if (!$rows) $html .= '<p class="empty">Nothing in this range.</p>';
    else {
        $html .= '<table><tr><th>#</th><th>When</th><th>Who</th><th>Module</th><th>What</th><th>Before → after</th></tr>';
        foreach ($rows as $r) {
            $diff = ($r['before_json'] || $r['after_json']) ? '<details><summary>Show</summary><pre>' . h($r['before_json'] ?? '–') . "\n→\n" . h($r['after_json'] ?? '–') . '</pre></details>' : '';
            $html .= '<tr><td class="hint">' . (int)$r['id'] . '</td><td>' . h(date('j M Y H:i', strtotime($r['happened_at']))) . '</td><td>' . h($r['username'] ?? 'system / not logged in') . '</td><td>' . h($r['module']) . '</td><td>' . h($r['summary']) . '</td><td>' . $diff . '</td></tr>';
        }
        $html .= '</table>';
    }
    page('Audit trail', $html);
    exit;
}

if ($a === 'modules') {
    require_can('modules.manage');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        foreach (modules() as $mod) {
            $on = isset($_POST['on'][$mod['code']]) ? 1 : 0;
            if ($mod['code'] === 'register') $on = 1; // everything hangs off the register
            if ((int)$mod['enabled'] !== $on) {
                q("UPDATE modules SET enabled=? WHERE code=?", [$on, $mod['code']]);
                audit('core', $on ? 'enable' : 'disable', 'modules', null, ($on ? 'Switched on: ' : 'Switched off: ') . $mod['name']);
            }
        }
        flash('Modules saved.');
        redirect(url('core', 'modules'));
    }
    $html = '<p class="lead">Each part of the BMS is a module that can be switched on or off. New modules (for example a document store) can be added later. The register is always on, because the others depend on it.</p><form method="post">' . csrf_field() . '<table><tr><th>Module</th><th>On</th><th></th></tr>';
    foreach (modules() as $mod) {
        $built = $mod['code'] === 'register' ? '' : '<span class="tag soft">not built yet</span>';
        $html .= '<tr><td>' . h($mod['name']) . '</td><td><input type="checkbox" name="on[' . h($mod['code']) . ']"' . ($mod['enabled'] ? ' checked' : '') . ($mod['code'] === 'register' ? ' disabled' : '') . '></td><td>' . $built . '</td></tr>';
    }
    $html .= '</table><p><button>Save</button></p></form>';
    page('Modules', $html);
    exit;
}
if ($a === 'policy') {
    require_can('policy.view');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_can('policy.edit'); check_csrf();
        $key = (string)($_POST['key'] ?? '');
        $def = q("SELECT * FROM policy_setting_defs WHERE setting_key=?", [$key])->fetch();
        $val = trim((string)($_POST['value'] ?? ''));
        $from = (string)($_POST['effective_from'] ?? '');
        $ref = trim((string)($_POST['decision_ref'] ?? ''));
        $err = !$def ? 'Unknown setting.' : (!valid_date($from) ? 'Please give the date it starts.' : ($ref === '' ? 'Please say which decision this comes from (e.g. "GM 15 Mar 2027").' : ''));
        if (!$err && in_array($def['kind'], ['number', 'money'], true) && $val !== '' && !is_numeric($val)) $err = 'Please enter a number (or leave it empty for "not set").';
        if (!$err && $def['kind'] === 'yesno' && !in_array($val, ['0', '1'], true)) $err = 'Please choose yes or no.';
        if (!$err && $def['kind'] === 'choice' && !in_array($val, array_map(fn($c) => explode('=', $c, 2)[0], explode('|', (string)$def['choices'])), true)) $err = 'Please choose one of the options.';
        if (!$err && $key === 'wh.roles_owing') {
            $bad = array_diff(array_filter(array_map('trim', explode(',', $val))), ['owner', 'tenant', 'family', 'visitor', 'housesitter', 'other']);
            if ($bad) $err = 'Unknown role(s): ' . implode(', ', $bad) . '. Use owner, tenant, family, visitor, housesitter, other.';
        }
        if (!$err && $key === 'wh.period_starts' && !preg_match('/^\s*(1[0-2]|[1-9])(\s*,\s*(1[0-2]|[1-9]))*\s*$/', $val)) $err = 'Months as numbers 1–12, comma-separated (e.g. 1,7).';
        if ($err) { flash($err); redirect(url('core', 'policy')); }
        $old = setting($key, $from);
        q("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref,created_by) VALUES (?,?,?,?,?)", [$key, $val, $from, $ref, current_user()['id']]);
        audit('core', 'policy', 'policy_settings', (int)db()->lastInsertId(), $def['label'] . ': ' . ($val === '' ? 'not set' : $val) . ' from ' . fmt_date($from) . " ($ref)", ['value' => $old], ['value' => $val, 'from' => $from]);
        flash('Saved. It applies from ' . fmt_date($from) . '; earlier periods keep the old value.');
        redirect(url('core', 'policy'));
    }
    $show = function (array $def, ?string $v): string {
        if ($v === null) return '<span class="empty">–</span>';
        if ($v === '') return '<span class="empty">not set</span>';
        if ($def['kind'] === 'yesno') return $v === '1' ? 'Yes' : 'No';
        if ($def['kind'] === 'money') return '$' . h($v);
        if ($def['kind'] === 'choice') {
            foreach (explode('|', (string)$def['choices']) as $c) { [$k, $l] = explode('=', $c, 2); if ($k === $v) return h($l); }
        }
        return h($v);
    };
    $html = '<p><a class="btn ghost small" href="' . h(url('core', 'holidays')) . '">Public holidays</a></p><p class="lead">Every rule that can change lives here, not in the program: the policy, rates, ages, periods. A change is a new line with the date it starts and the decision it comes from. Each period is worked out with the values in force at its start, so earlier periods never change.</p>';
    $mods = q("SELECT DISTINCT d.module, m.name FROM policy_setting_defs d LEFT JOIN modules m ON m.code=d.module ORDER BY d.module")->fetchAll();
    foreach ($mods as $mod) {
        $html .= '<h2>' . h($mod['name'] ?? $mod['module']) . '</h2><table><tr><th>Setting</th><th>Now</th><th>Since</th><th>Decision</th><th></th></tr>';
        foreach (q("SELECT * FROM policy_setting_defs WHERE module=? ORDER BY sort_order", [$mod['module']])->fetchAll() as $d) {
            $cur = q("SELECT * FROM policy_settings WHERE setting_key=? AND effective_from<=CURDATE() ORDER BY effective_from DESC, id DESC LIMIT 1", [$d['setting_key']])->fetch();
            $hist = q("SELECT * FROM policy_settings WHERE setting_key=? ORDER BY effective_from DESC, id DESC", [$d['setting_key']])->fetchAll();
            $future = array_filter($hist, fn($x) => $x['effective_from'] > date('Y-m-d'));
            $histHtml = '';
            if (count($hist) > 1 || can('policy.edit')) {
                $histHtml = '<details><summary>' . (count($hist) > 1 ? 'History' : 'Change') . '</summary>';
                foreach ($hist as $x) $histHtml .= '<div class="hist">' . $show($d, $x['value']) . ' from ' . fmt_date($x['effective_from']) . ' · ' . h($x['decision_ref']) . '</div>';
                if (can('policy.edit')) {
                    $input = match ($d['kind']) {
                        'yesno' => '<select name="value"><option value="1">Yes</option><option value="0">No</option></select>',
                        'choice' => '<select name="value">' . implode('', array_map(function ($c) { [$k, $l] = explode('=', $c, 2); return '<option value="' . h($k) . '">' . h($l) . '</option>'; }, explode('|', (string)$d['choices']))) . '</select>',
                        default => '<input name="value" placeholder="new value (empty = not set)">',
                    };
                    $histHtml .= '<form method="post" class="inline policyform">' . csrf_field() . '<input type="hidden" name="key" value="' . h($d['setting_key']) . '">' . $input
                        . '<input type="date" name="effective_from" value="' . date('Y-m-d') . '"><input name="decision_ref" placeholder="Decision, e.g. GM 15 Mar 2027"><button class="small">Add</button></form>';
                }
                $histHtml .= '</details>';
            }
            $html .= '<tr><td><b>' . h($d['label']) . '</b><br><span class="hint">' . h($d['help']) . '</span></td><td>' . $show($d, $cur['value'] ?? null)
                . ($future ? '<br><span class="tag warn">changes ' . fmt_date(end($future)['effective_from']) . '</span>' : '') . '</td><td>' . ($cur ? fmt_date($cur['effective_from']) : '') . '</td><td>' . h($cur['decision_ref'] ?? '') . '</td><td>' . $histHtml . '</td></tr>';
        }
        $html .= '</table>';
    }
    page('Policy settings', $html);
    exit;
}

if ($a === 'holidays') {
    require_can('policy.view');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_can('policy.edit'); check_csrf();
        if (($_POST['op'] ?? '') === 'add' && valid_date((string)($_POST['date'] ?? '')) && trim((string)($_POST['name'] ?? '')) !== '') {
            q("REPLACE INTO public_holidays (holiday_date,name,note) VALUES (?,?,?)", [$_POST['date'], trim((string)$_POST['name']), trim((string)($_POST['note'] ?? '')) ?: null]);
            audit('core', 'holiday_add', 'public_holidays', null, 'Public holiday: ' . $_POST['date'] . ' ' . trim((string)$_POST['name']));
            flash('Saved.');
        } elseif (($_POST['op'] ?? '') === 'remove' && valid_date((string)($_POST['date'] ?? ''))) {
            q("DELETE FROM public_holidays WHERE holiday_date=?", [$_POST['date']]);
            audit('core', 'holiday_remove', 'public_holidays', null, 'Public holiday removed: ' . $_POST['date']);
            flash('Removed.');
        } else flash('Please give a date and a name.');
        redirect(url('core', 'holidays'));
    }
    $rows = q("SELECT * FROM public_holidays WHERE holiday_date>=? ORDER BY holiday_date", [date('Y') . '-01-01'])->fetchAll();
    $html = '<p class="lead">Used for business-day counts, such as the electricity pay-by date (at least 13 business days, AER guideline). Please check against the NSW Government list once a year.</p><table><tr><th>Date</th><th>Holiday</th><th>Note</th><th></th></tr>';
    foreach ($rows as $r) $html .= '<tr><td>' . fmt_date($r['holiday_date']) . ' (' . date('D', strtotime($r['holiday_date'])) . ')</td><td>' . h($r['name']) . '</td><td class="hint">' . h($r['note']) . '</td><td>' . (can('policy.edit') ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="remove"><input type="hidden" name="date" value="' . h($r['holiday_date']) . '"><button class="small ghost-btn">Remove</button></form>' : '') . '</td></tr>';
    $html .= '</table>';
    if (can('policy.edit')) $html .= '<form method="post" class="inline policyform" style="margin-top:12px">' . csrf_field() . '<input type="hidden" name="op" value="add"><input type="date" name="date"><input name="name" placeholder="Holiday"><input name="note" placeholder="Note (optional)"><button class="small">Add</button></form>';
    page('Public holidays', $html);
    exit;
}

http_response_code(404);
page('Not found', '<p class="empty">No such page.</p>');
