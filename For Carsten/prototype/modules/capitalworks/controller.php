<?php
// Capital works plan – pages.
declare(strict_types=1);
require_once __DIR__ . '/model.php';

$u = current_user();
$today = date('Y-m-d');
require_can('budget.view_all');
$manage = can('budget.manage');
$years = q("SELECT * FROM budget_years ORDER BY start_date DESC")->fetchAll();
$yid = (int)($_GET['year'] ?? $_POST['year'] ?? 0);
if (!$yid) $yid = (int)(q("SELECT id FROM budget_years WHERE status IN ('draft','proposed') ORDER BY start_date DESC LIMIT 1")->fetchColumn() ?: ($years[0]['id'] ?? 0));
$y = $yid ? budget_year($yid) : null;
if (!$y) { page('Capital works plan', '<p class="empty">Start a budget year first.</p>'); return; }
$tabs = '<p class="yeartabs">' . implode(' ', array_map(fn($yy) => '<a class="btn small ' . ((int)$yy['id'] === (int)$y['id'] ? '' : 'ghost') . '" href="' . h(url('capitalworks', $a ?: '', ['year' => $yy['id']])) . '">' . h($yy['fy']) . '</a>', $years)) . '</p>';
$groups = q("SELECT g.id, COALESCE(CONCAT(pg.name,' › ',g.name), g.name) AS n FROM groups_tree g LEFT JOIN groups_tree pg ON pg.id=g.parent_id WHERE g.active=1 ORDER BY n")->fetchAll();
$mayEvent = fn(array $asset) => $manage || budget_is_convenor($u, (int)$asset['group_id']);
$stateTag = fn($r) => $r['state'] === 'past' ? '<span class="tag soft">past its year – check</span>' : ($r['state'] === 'due' ? '<span class="tag warn">due in ' . $r['years_left'] . ' yr</span>' : '');

switch ($a) {

case '':
    $c = cw_compute($y);
    $html = $tabs . '<p class="lead">Saving each year so shared assets can be replaced when they wear out – without special levies. <b>' . h($y['fy']) . '</b>: replacement costs indexed at ' . round($c['rate'] * 100, 2) . '% a year (policy setting <code>cw.index_percent</code>).</p>';
    $html .= '<div class="tiles">' . '<div class="tile"><b>' . bmoney0($c['tot']['contribution']) . '</b><span>contribution for ' . h($y['fy']) . ' → the budget</span></div>'
        . '<div class="tile"><b>' . bmoney0($c['tot']['repl']) . '</b><span>replacement cost of ' . count($c['rows']) . ' assets</span></div>'
        . '<div class="tile"><b>' . bmoney0($c['tot']['provided']) . '</b><span>provided so far</span></div>'
        . ($c['check'] ? '<div class="tile"><b>' . bmoney0($c['check']['unallocated']) . '</b><span>in the fund but not allocated to an asset (fund ' . fmt_date($c['check']['as_at']) . ')</span></div>' : '') . '</div>';
    $html .= '<h2>By group</h2><table><tr><th>Group</th><th class="num">Assets</th><th class="num">Replacement cost</th><th class="num">Provided</th><th class="num">Contribution ' . h($y['fy']) . '</th></tr>';
    foreach ($c['by_group'] as $g) $html .= '<tr><td>' . h($g['name']) . '</td><td class="num">' . $g['assets'] . '</td><td class="num">' . bmoney0($g['repl']) . '</td><td class="num">' . bmoney0($g['provided']) . '</td><td class="num"><b>' . bmoney0($g['contribution']) . '</b></td></tr>';
    $html .= '</table>';
    $look = array_filter($c['rows'], fn($r) => $r['state'] !== 'ok');
    $html .= '<h2>To look at</h2><p class="hint">Assets due within ' . (int)req_setting('cw.due_window_years', $y['start_date']) . ' years, or past their year. The year is a prompt to look, not a deadline: nothing that still works is replaced just because its year has come.</p>';
    if (!$look) $html .= '<p class="empty">Nothing due.</p>';
    else { $html .= '<table><tr><th>Asset</th><th>Group</th><th>Year</th><th class="num">Replacement now</th><th class="num">Provided</th><th></th></tr>';
        foreach ($look as $r) $html .= '<tr><td>' . h($r['asset_no'] . ' ' . $r['name']) . '</td><td>' . h($r['gname']) . '</td><td>' . (int)$r['replace_year'] . ' ' . $stateTag($r) . '</td><td class="num">' . bmoney0($r['repl_now']) . '</td><td class="num">' . bmoney0($r['provided']) . '</td><td><a class="btn small ghost" href="' . h(url('capitalworks', 'asset', ['id' => $r['id'], 'year' => $y['id']])) . '">Open</a></td></tr>';
        $html .= '</table>'; }
    $html .= '<h2>By category</h2><table><tr><th>Category</th><th class="num">Replacement cost</th><th class="num">Provided</th><th class="num">Contribution</th></tr>';
    foreach ($c['by_cat'] as $k => $v) $html .= '<tr><td>' . h($k) . '</td><td class="num">' . bmoney0($v['repl']) . '</td><td class="num">' . bmoney0($v['provided']) . '</td><td class="num">' . bmoney0($v['contribution']) . '</td></tr>';
    $html .= '</table><p class="hint">Replacement cost of the buildings is also the starting point for the insurance reinstatement value (handed to the Secretary).</p>';
    if ($c['check']) $html .= '<p class="hint">Fund check (' . h($c['check']['source']) . '): fund ' . bmoney($c['check']['balance']) . ' − committed ' . bmoney($c['check']['committed']) . ' = ' . bmoney($c['check']['available']) . ' available; provisions to the start of that year ' . bmoney($c['check']['provisions']) . '.</p>';
    $html .= '<p><a class="btn" href="' . h(url('capitalworks', 'register', ['year' => $y['id']])) . '">Asset register</a> ';
    if ($manage) {
        if ($y['status'] === 'draft') $html .= '<form method="post" action="' . h(url('capitalworks', 'send')) . '" class="inline">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><button class="ghost-btn">Hand the contributions to the ' . h($y['fy']) . ' budget</button></form> ';
        if (in_array($y['status'], ['adopted', 'closed'], true)) $html .= '<form method="post" action="' . h(url('capitalworks', 'book')) . '" class="inline">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><button class="ghost-btn">Book ' . h($y['fy']) . '\'s contributions as provisions</button></form> ';
        $html .= '<a class="btn ghost" href="' . h(url('capitalworks', 'fund', ['year' => $y['id']])) . '">Fund balance</a>';
    }
    page('Capital works plan ' . $y['fy'], $html . '</p>');
    break;

case 'register':
    $c = cw_compute($y);
    $html = $tabs . '<div class="scrollx"><table class="budget"><tr><th>Asset</th><th>Group</th><th>Category</th><th class="num">Age</th><th>Year</th><th class="num">Replacement now</th><th class="num">Per year</th><th class="num">Provided</th><th class="num">Catch-up</th><th class="num">' . h($y['fy']) . '</th><th></th></tr>';
    foreach ($c['rows'] as $r) $html .= '<tr><td>' . h($r['asset_no'] . ' ' . $r['name']) . '</td><td>' . h($r['gname']) . '</td><td>' . h($r['category']) . '</td><td class="num">' . $r['age'] . '</td><td>' . (int)$r['replace_year'] . ' ' . $stateTag($r) . '</td><td class="num">' . bmoney0($r['repl_now']) . '</td><td class="num">' . bmoney0($r['per_year']) . '</td><td class="num">' . bmoney0($r['provided']) . ($r['fully'] ? ' <span class="tag ok">fully</span>' : '') . '</td><td class="num">' . bmoney0($r['catch_up']) . '</td><td class="num"><b>' . bmoney0($r['contribution']) . '</b></td><td><a class="btn small ghost" href="' . h(url('capitalworks', 'asset', ['id' => $r['id'], 'year' => $y['id']])) . '">Open</a></td></tr>';
    $html .= '</table></div>';
    $gone = q("SELECT asset_no, name FROM assets WHERE status='gone' ORDER BY asset_no")->fetchAll();
    if ($gone) $html .= '<p class="hint">No longer in use (history kept): ' . h(implode(', ', array_map(fn($g) => $g['asset_no'] . ' ' . $g['name'], $gone))) . '</p>';
    if ($manage) $html .= '<p><a class="btn" href="' . h(url('capitalworks', 'asset', ['new' => 1, 'year' => $y['id']])) . '">Add an asset</a></p>';
    page('Asset register', $html);
    break;

case 'asset':
    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    $as = $id ? q("SELECT * FROM assets WHERE id=?", [$id])->fetch() : null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $op = $_POST['op'] ?? 'save';
        if ($op === 'event' && $as) {
            if (!$mayEvent($as)) { flash('Only the group looking after it, or the finance team, can record this.'); redirect(url('capitalworks', 'asset', ['id' => $id, 'year' => $y['id']])); }
            $kind = (string)($_POST['kind'] ?? 'note'); $detail = trim((string)($_POST['detail'] ?? '')); $ny = (int)($_POST['new_replace_year'] ?? 0);
            if (!in_array($kind, ['checked', 'repaired', 'life_extended', 'replaced', 'gone', 'note'], true) || $detail === '') { flash('Please say what happened.'); redirect(url('capitalworks', 'asset', ['id' => $id, 'year' => $y['id']])); }
            if ($kind === 'life_extended' && $ny <= (int)$as['replace_year']) { flash('Give the new year to look at it again (later than ' . (int)$as['replace_year'] . ').'); redirect(url('capitalworks', 'asset', ['id' => $id, 'year' => $y['id']])); }
            if (in_array($kind, ['replaced', 'gone'], true) && !$manage) { flash('Tell the finance team – they record a replacement or removal (it changes the plan).'); redirect(url('capitalworks', 'asset', ['id' => $id, 'year' => $y['id']])); }
            q("INSERT INTO asset_events (asset_id,event_date,kind,detail,amount,new_replace_year,decision_ref,entered_by) VALUES (?,?,?,?,?,?,?,?)", [$id, $today, $kind, mb_substr($detail, 0, 255), ($_POST['amount'] ?? '') === '' ? null : (float)$_POST['amount'], $ny ?: null, trim((string)($_POST['decision_ref'] ?? '')) ?: null, $u['id']]);
            if ($kind === 'life_extended') q("UPDATE assets SET replace_year=? WHERE id=?", [$ny, $id]);
            if ($kind === 'gone') q("UPDATE assets SET status='gone' WHERE id=?", [$id]);
            audit('capitalworks', 'event', 'assets', $id, $as['asset_no'] . ' ' . $as['name'] . ': ' . str_replace('_', ' ', $kind) . ' – ' . $detail . ($kind === 'life_extended' ? " (look again in $ny)" : ''));
            flash('Recorded.'); redirect(url('capitalworks', 'asset', ['id' => $id, 'year' => $y['id']]));
        }
        require_can('budget.manage');
        $f = ['asset_no' => trim((string)($_POST['asset_no'] ?? '')), 'name' => trim((string)($_POST['name'] ?? '')), 'group_id' => (int)($_POST['group_id'] ?? 0), 'category' => trim((string)($_POST['category'] ?? '')),
              'account_code' => trim((string)($_POST['account_code'] ?? '')) ?: null, 'acquired' => (string)($_POST['acquired'] ?? ''), 'cost' => (float)($_POST['cost'] ?? 0),
              'replacement_cost' => (float)($_POST['replacement_cost'] ?? 0), 'base_year' => (int)($_POST['base_year'] ?? 0), 'life_years' => (float)($_POST['life_years'] ?? 0), 'replace_year' => (int)($_POST['replace_year'] ?? 0), 'notes' => trim((string)($_POST['notes'] ?? '')) ?: null];
        $err = ($f['asset_no'] === '' || $f['name'] === '' || $f['category'] === '' || !$f['group_id']) ? 'Number, name, group and category are needed.' : (!valid_date($f['acquired']) ? 'Please give the date acquired.' : ($f['replacement_cost'] <= 0 || $f['life_years'] <= 0 || $f['base_year'] < 1990 ? 'Replacement cost, its year and the life are needed.' : ''));
        if (!$err && !$f['replace_year']) $f['replace_year'] = (int)date('Y', strtotime($f['acquired'])) + (int)round($f['life_years']);
        if (!$err && q("SELECT COUNT(*) FROM assets WHERE asset_no=? AND id<>?", [$f['asset_no'], $id])->fetchColumn()) $err = 'That asset number is taken.';
        if ($err) { flash($err); redirect($as ? url('capitalworks', 'asset', ['id' => $id, 'year' => $y['id']]) : url('capitalworks', 'asset', ['new' => 1, 'year' => $y['id']])); }
        if ($as) {
            q("UPDATE assets SET asset_no=?,name=?,group_id=?,category=?,account_code=?,acquired=?,cost=?,replacement_cost=?,base_year=?,life_years=?,replace_year=?,notes=? WHERE id=?", [...array_values($f), $id]);
            audit('capitalworks', 'asset_change', 'assets', $id, 'Asset changed: ' . $f['asset_no'] . ' ' . $f['name'], array_intersect_key($as, $f), $f);
        } else {
            q("INSERT INTO assets (asset_no,name,group_id,category,account_code,acquired,cost,replacement_cost,base_year,life_years,replace_year,notes,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)", [...array_values($f), $u['id']]);
            $id = (int)db()->lastInsertId();
            $old = (int)($_POST['replaces'] ?? 0);
            if ($old) { q("UPDATE assets SET status='gone', replaced_by=? WHERE id=?", [$id, $old]); q("INSERT INTO asset_events (asset_id,event_date,kind,detail,entered_by) VALUES (?,?,'replaced',?,?)", [$old, $today, 'Replaced by ' . $f['asset_no'], $u['id']]); }
            audit('capitalworks', 'asset_add', 'assets', $id, 'Asset added: ' . $f['asset_no'] . ' ' . $f['name'] . ($old ? ' (replaces ' . q("SELECT asset_no FROM assets WHERE id=?", [$old])->fetchColumn() . ')' : ''), null, $f);
        }
        flash('Saved.'); redirect(url('capitalworks', 'asset', ['id' => $id, 'year' => $y['id']]));
    }
    $calc = null; if ($as) foreach (cw_compute($y)['rows'] as $r) if ((int)$r['id'] === $id) $calc = $r;
    $A = $as ?: ['asset_no' => '', 'name' => '', 'group_id' => 0, 'category' => '', 'account_code' => '', 'acquired' => $today, 'cost' => 0, 'replacement_cost' => 0, 'base_year' => (int)date('Y'), 'life_years' => 20, 'replace_year' => '', 'notes' => ''];
    $dis = $manage ? '' : ' disabled';
    $html = '<p class="lead"><a href="' . h(url('capitalworks', 'register', ['year' => $y['id']])) . '">Asset register</a> · ' . h($y['fy']) . '</p>';
    if ($calc) $html .= '<div class="welcome wide"><table class="kv"><tr><td>Replacement cost now</td><td>' . bmoney($calc['repl_now']) . ' <span class="hint">(' . bmoney((float)$as['replacement_cost']) . ' in ' . (int)$as['base_year'] . ', indexed)</span></td></tr>'
        . '<tr><td>Per year</td><td>' . bmoney($calc['per_year']) . ' over ' . (float)$as['life_years'] . ' years</td></tr><tr><td>Should be saved by now</td><td>' . bmoney($calc['target']) . ' (age ' . $calc['age'] . ')</td></tr>'
        . '<tr><td>Provided so far</td><td>' . bmoney($calc['provided']) . ($calc['fully'] ? ' – fully provided' : '') . '</td></tr><tr><td>Catch-up</td><td>' . bmoney($calc['catch_up']) . ($calc['years_left'] > 0 ? ' (shortfall over ' . $calc['years_left'] . ' years)' : ' (its year has come – no catch-up)') . '</td></tr>'
        . '<tr><td><b>Contribution ' . h($y['fy']) . '</b></td><td><b>' . bmoney($calc['contribution']) . '</b></td></tr></table></div>';
    $html .= '<form method="post" class="welcome">' . csrf_field() . ($as ? '<input type="hidden" name="id" value="' . $id . '">' : '') . '<input type="hidden" name="year" value="' . $y['id'] . '"><fieldset' . $dis . '>'
        . '<label>Asset number<input name="asset_no" value="' . h($A['asset_no']) . '"></label><label>Name<input name="name" value="' . h($A['name']) . '"></label>'
        . '<label>Looked after by<select name="group_id">' . implode('', array_map(fn($g) => '<option value="' . (int)$g['id'] . '"' . ((int)$g['id'] === (int)$A['group_id'] ? ' selected' : '') . '>' . h($g['n']) . '</option>', $groups)) . '</select></label>'
        . '<label>Category<input name="category" value="' . h($A['category']) . '" placeholder="e.g. Water, Buildings, Roads"></label><label>Account (spending)<input name="account_code" value="' . h((string)$A['account_code']) . '"></label>'
        . '<label>Acquired<input type="date" name="acquired" value="' . h($A['acquired']) . '"></label><label>Cost when bought ($)<input type="number" step="1" name="cost" value="' . (float)$A['cost'] . '"></label>'
        . '<label>Replacement cost ($)<input type="number" step="1" name="replacement_cost" value="' . (float)$A['replacement_cost'] . '"></label><label>…in the money of year<input type="number" name="base_year" value="' . (int)$A['base_year'] . '"></label>'
        . '<label>Life (years)<input type="number" step="0.5" name="life_years" value="' . (float)$A['life_years'] . '"></label><label>Year to look at replacing it <span class="hint">(empty = acquired + life)</span><input type="number" name="replace_year" value="' . h((string)$A['replace_year']) . '"></label>'
        . ($as ? '' : '<label>Replaces (optional)<select name="replaces"><option value="0">– a new asset –</option>' . implode('', array_map(fn($x) => '<option value="' . (int)$x['id'] . '">' . h($x['asset_no'] . ' ' . $x['name']) . '</option>', q("SELECT id, asset_no, name FROM assets WHERE status='active' ORDER BY asset_no")->fetchAll())) . '</select></label>')
        . '<label>Notes<input name="notes" value="' . h((string)$A['notes']) . '"></label>' . ($manage ? '<p class="save"><button>Save</button></p>' : '') . '</fieldset></form>';
    if ($as) {
        $ev = q("SELECT e.*, us.username FROM asset_events e LEFT JOIN users us ON us.id=e.entered_by WHERE e.asset_id=? ORDER BY e.event_date DESC, e.id DESC", [$id])->fetchAll();
        $html .= '<h2>What happened</h2>' . ($ev ? '<table><tr><th>Date</th><th>What</th><th>Detail</th><th>By</th></tr>' . implode('', array_map(fn($e) => '<tr><td>' . fmt_date($e['event_date']) . '</td><td>' . h(str_replace('_', ' ', $e['kind'])) . '</td><td>' . h($e['detail']) . ($e['new_replace_year'] ? ' → look again in ' . (int)$e['new_replace_year'] : '') . ($e['amount'] !== null ? ' · ' . bmoney((float)$e['amount']) : '') . '</td><td>' . h((string)$e['username']) . '</td></tr>', $ev)) . '</table>' : '<p class="empty">Nothing recorded yet.</p>');
        if ($mayEvent($as)) $html .= '<form method="post" class="welcome">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="year" value="' . $y['id'] . '"><input type="hidden" name="op" value="event"><h3>Record something</h3>'
            . '<label>What<select name="kind"><option value="checked">Checked – still fine</option><option value="repaired">Repaired</option><option value="life_extended">Keep going – look again later</option>' . ($manage ? '<option value="replaced">Replaced</option><option value="gone">No longer in use</option>' : '') . '<option value="note">Note</option></select></label>'
            . '<label>Detail<input name="detail" placeholder="e.g. new impeller fitted, runs well"></label><label>Cost, if any ($)<input type="number" step="1" name="amount"></label><label>Look again in (year, for "keep going")<input type="number" name="new_replace_year"></label><label>Decision (optional)<input name="decision_ref" placeholder="e.g. BAT meeting 3 Mar 2027"></label><p class="save"><button>Record</button></p></form>';
        $prov = q("SELECT fy, amount FROM asset_provisions WHERE asset_id=? ORDER BY fy='opening' DESC, fy", [$id])->fetchAll();
        if ($prov) $html .= '<h2>Provided</h2><table><tr><th>Year</th><th class="num">Amount</th></tr>' . implode('', array_map(fn($p) => '<tr><td>' . h($p['fy'] === 'opening' ? 'To FY26 (opening)' : $p['fy']) . '</td><td class="num">' . bmoney((float)$p['amount']) . '</td></tr>', $prov)) . '</table>';
    }
    page($as ? $as['asset_no'] . ' ' . $as['name'] : 'New asset', $html);
    break;

case 'send':
    require_can('budget.manage'); check_csrf();
    if ($y['status'] !== 'draft') { flash('Contributions go into a draft budget.'); redirect(url('capitalworks', '', ['year' => $y['id']])); }
    $n = cw_send_to_budget($y, $u);
    flash($n ? 'Handed to the ' . $y['fy'] . ' budget: one capital-works line per group, raised in full.' : 'The budget already has these figures.');
    redirect(url('budget', 'lines', ['year' => $y['id']]));
    break;

case 'book':
    require_can('budget.manage'); check_csrf();
    $n = cw_book_provisions($y, $u);
    flash($n . ' provisions booked for ' . $y['fy'] . '.'); redirect(url('capitalworks', '', ['year' => $y['id']]));
    break;

case 'fund':
    require_can('budget.manage');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $d = (string)($_POST['as_at'] ?? ''); $src = trim((string)($_POST['source'] ?? ''));
        if (!valid_date($d) || $src === '' || ($_POST['fund_balance'] ?? '') === '') { flash('Date, balance and where it comes from, please.'); redirect(url('capitalworks', 'fund', ['year' => $y['id']])); }
        q("INSERT INTO cw_fund_checks (as_at,fund_balance,committed,source,entered_by) VALUES (?,?,?,?,?)", [$d, (float)$_POST['fund_balance'], (float)($_POST['committed'] ?? 0), mb_substr($src, 0, 120), $u['id']]);
        audit('capitalworks', 'fund', 'cw_fund_checks', (int)db()->lastInsertId(), 'Capital Works fund balance ' . fmt_date($d) . ': ' . bmoney((float)$_POST['fund_balance']) . ' (' . $src . ')');
        flash('Saved.'); redirect(url('capitalworks', '', ['year' => $y['id']]));
    }
    $html = '<p class="lead">The Capital Works fund balance from the accounts, and what is already committed to planned purchases – to check the money in the fund matches the provisions. Once Xero is connected this comes in by itself.</p>'
        . '<form method="post" class="welcome">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><label>As at<input type="date" name="as_at" value="' . $today . '"></label><label>Fund balance ($)<input type="number" step="0.01" name="fund_balance"></label><label>Committed to planned purchases ($)<input type="number" step="0.01" name="committed" value="0"></label><label>Source<input name="source" placeholder="e.g. Fund statements 31 Oct 2026"></label><p class="save"><button>Save</button></p></form>';
    page('Capital Works fund', $html);
    break;

default:
    http_response_code(404); page('Not found', '<p class="empty">No such page.</p>');
}
