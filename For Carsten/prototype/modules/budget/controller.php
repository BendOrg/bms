<?php
// Budget & levies – pages. All figures come from model.php.
declare(strict_types=1);
require_once __DIR__ . '/model.php';

$u = current_user();
$today = date('Y-m-d');
$manage = can('budget.manage');
$viewAll = can('budget.view_all');
$years = q("SELECT * FROM budget_years ORDER BY start_date DESC")->fetchAll();
$yearId = (int)($_GET['year'] ?? $_POST['year'] ?? 0);
if (!$yearId) { $cur = budget_year_for($today); $draft = q("SELECT id FROM budget_years WHERE status IN ('draft','proposed') ORDER BY start_date DESC LIMIT 1")->fetchColumn();
    $yearId = ($viewAll && $draft) ? (int)$draft : (int)($cur['id'] ?? ($years[0]['id'] ?? 0)); }
$y = $yearId ? budget_year($yearId) : null;
// neighbours see adopted budgets only (members' money – transparency); drafts are for the groups and the finance team
if ($y && !$viewAll && !in_array($y['status'], ['adopted', 'closed'], true)) { $cur = budget_year_for($today); $y = $cur && in_array($cur['status'], ['adopted', 'closed'], true) ? $cur : null; }
$statusTag = fn($st) => ['draft' => '<span class="tag warn">draft</span>', 'proposed' => '<span class="tag warn">proposed for the AGM</span>', 'adopted' => '<span class="tag ok">adopted</span>', 'closed' => '<span class="tag soft">closed</span>'][$st];
$yearTabs = function (string $action, array $extra = []) use ($years, $y, $viewAll) {
    $h = '<p class="yeartabs">';
    foreach ($years as $yy) { if (!$viewAll && !in_array($yy['status'], ['adopted', 'closed'], true)) continue;
        $h .= '<a class="btn small ' . ($y && (int)$yy['id'] === (int)$y['id'] ? '' : 'ghost') . '" href="' . h(url('budget', $action, ['year' => $yy['id']] + $extra)) . '">' . h($yy['fy']) . '</a> '; }
    return $h . '</p>';
};
$pct = fn($a, $b) => $b > 0 ? (int)round($a / $b * 100) : null;
$bar = function (?float $actual, float $budget) {
    if ($actual === null || $budget <= 0) return '';
    $p = $actual / $budget * 100;
    return '<div class="bbar"><span style="width:' . min(100, round($p)) . '%" class="' . ($p > 100 ? 'over' : ($p > 85 ? 'near' : '')) . '"></span></div><span class="hint">' . round($p) . '%</span>';
};

switch ($a) {

// ---------------------------------------------------------------- overview
case '':
    if (!$y) { page('Budget', '<p class="empty">No budget yet.</p>' . ($manage ? '' : '')); break; }
    $c = budget_compute((int)$y['id']);
    $prevY = $c['prev'];
    $html = $yearTabs('') . '<p class="lead"><b>' . h($y['fy']) . '</b> · ' . fmt_date($y['start_date']) . ' – ' . fmt_date($y['end_date']) . ' · ' . $statusTag($y['status'])
        . ($y['adopted_ref'] ? ' · ' . h($y['adopted_ref']) : ($y['proposed_ref'] ? ' · ' . h($y['proposed_ref']) : '')) . '</p>';
    foreach ($c['warnings'] as $w) $html .= '<p class="flash block">' . h($w) . '</p>';
    if (!empty($c['frozen'])) $html .= '<p class="hint">Budget and levy as adopted at the AGM (frozen). "Budget now" includes changes approved since; "spent" comes from the latest actuals.</p>';

    // funds
    $html .= '<div class="tiles">';
    foreach ($c['funds'] as $code => $f) { $t = $c['totals'][$code] ?? null; if (!$t) continue;
        $html .= '<div class="tile"><b>' . bmoney0($t['budget']) . '</b><span>' . h($f['name']) . ' budget' . ($f['levied'] ? '<br>levy ' . bmoney0($t['levy']) . ($t['prev_levy'] ? ' (' . ($t['levy'] >= $t['prev_levy'] ? '+' : '') . round(($t['levy'] - $t['prev_levy']) / max(1, abs($t['prev_levy'])) * 100) . '% on last year)' : '') : '<br>not levied – paid from its own income') . '</span></div>'; }
    $html .= '</div>';

    if (in_array($y['status'], ['draft', 'proposed'], true)) {
        $tt = budget_timetable($y);
        if ($tt) { $html .= '<h2>Timetable</h2><ol class="timeline">'; foreach ($tt as $s) $html .= '<li class="' . ($s['date'] < $today ? 'done' : '') . '"><b>' . fmt_date($s['date']) . '</b> ' . h($s['what']) . '</li>'; $html .= '</ol>'; }
    }

    // groups
    $live = in_array($y['status'], ['adopted', 'closed'], true);
    $html .= '<h2>By group</h2><table><tr><th>Group</th><th class="num">Budget</th><th class="num">Levy</th>' . ($live ? '<th class="num">Budget now</th><th class="num">Spent' . ($c['actuals_as_at'] ? ' to ' . fmt_date($c['actuals_as_at']) : '') . '</th><th></th>' : '') . '<th></th></tr>';
    foreach ($c['groups'] as $gid => $gr) {
        $html .= '<tr><td>' . h($gr['name']) . '</td><td class="num">' . bmoney0($gr['budget']) . '</td><td class="num">' . bmoney0($gr['levy']) . '</td>'
            . ($live ? '<td class="num">' . bmoney0($gr['current']) . '</td><td class="num">' . bmoney0($gr['actual']) . '</td><td style="min-width:120px">' . $bar($gr['actual'], $gr['current']) . '</td>' : '')
            . '<td><a class="btn small ghost" href="' . h(url('budget', 'lines', ['year' => $y['id'], 'group' => $gid])) . '">Lines</a></td></tr>';
    }
    $html .= '</table>';
    $html .= '<p class="hint">Levy = new budget − last year\'s unspent (' . h($c['carry'] === 'unspent_reduces_levy' ? 'carry-forward rule' : 'no carry-forward') . ', policy setting). Interest income reduces the levy. Pro-rata lines take the fund\'s overall split: Admin ' . ($c['prorata']['admin'] !== null ? round($c['prorata']['admin'] * 100) . '/' . (100 - round($c['prorata']['admin'] * 100)) : '–') . ', Capital Works ' . ($c['prorata']['cw'] !== null ? round($c['prorata']['cw'] * 100) . '/' . (100 - round($c['prorata']['cw'] * 100)) : '–') . ' (by unit entitlement / per household).</p>';

    // actions
    $act = '<p><a class="btn" href="' . h(url('budget', 'lines', ['year' => $y['id']])) . '">All lines</a> ';
    if ($viewAll) $act .= '<a class="btn ghost" href="' . h(url('budget', 'levy', ['year' => $y['id']])) . '">Levy roll</a> <a class="btn ghost" href="' . h(url('budget', 'versions', ['year' => $y['id']])) . '">Versions</a> ';
    if ($live && $viewAll) $act .= '<a class="btn ghost" href="' . h(url('budget', 'changes', ['year' => $y['id']])) . '">Changes since the AGM</a> ';
    if ($manage) $act .= '<a class="btn ghost" href="' . h(url('budget', 'actuals', ['year' => $y['id']])) . '">Import actuals</a> <a class="btn ghost" href="' . h(url('budget', 'settings', ['year' => $y['id']])) . '">Year settings and waste</a> ';
    $html .= $act . '</p>';
    if ($manage) {
        $html .= '<div class="welcome wide"><h2>Stage</h2>';
        if ($y['status'] === 'draft') $html .= '<form method="post" action="' . h(url('budget', 'stage')) . '" class="inline policyform">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><input type="hidden" name="to" value="proposed"><input name="ref" placeholder="e.g. CC agreed the draft, 10 Apr 2027" size="34"><button class="small">Propose for the AGM</button></form>';
        if ($y['status'] === 'proposed') $html .= '<form method="post" action="' . h(url('budget', 'stage')) . '" class="inline policyform">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><input type="hidden" name="to" value="adopted"><input name="ref" placeholder="e.g. AGM 15 May 2027, consensus" size="30"><button class="small">Adopted by the AGM</button></form> '
            . '<form method="post" action="' . h(url('budget', 'stage')) . '" class="inline">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><input type="hidden" name="to" value="draft"><input name="ref" placeholder="Why back to draft" size="20"><button class="small ghost-btn">Back to draft</button></form>';
        if ($y['status'] === 'adopted') $html .= '<p class="hint">Adopted – lines are locked. Changes go through "Changes since the AGM" (group convenor within a group, CC between groups).</p>';
        if (in_array($y['status'], ['draft', 'proposed'], true)) $html .= ' <form method="post" action="' . h(url('budget', 'version')) . '" class="inline">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><input name="label" placeholder="Version name, e.g. Draft to the NA" size="26"><button class="small ghost-btn">Save a version</button></form>';
        $next = q("SELECT COUNT(*) FROM budget_years WHERE start_date>?", [$y['start_date']])->fetchColumn();
        if (in_array($y['status'], ['adopted', 'closed'], true) && !$next) $html .= '<form method="post" action="' . h(url('budget', 'start')) . '" class="inline">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><button class="small">Start next year\'s budget from ' . h($y['fy']) . '</button></form>';
        $html .= '</div>';
    }
    // a neighbour's own lot levy
    if (!$viewAll && !empty($u['person_id']) && $live) {
        $mine = array_map('intval', own_household_ids($u));
        if ($mine) {
            $roll = budget_levy_roll((int)$y['id']);
            $lotIds = q("SELECT DISTINCT lot_id FROM households WHERE id IN (" . implode(',', $mine) . ")")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($roll['rows'] as $r) if (in_array((int)$r['lot']['id'], array_map('intval', $lotIds), true)) $html .= '<p class="flash">Levy for house ' . h($r['lot']['street_no']) . ' in ' . h($y['fy']) . ': <b>' . bmoney($r['total']) . '</b> (unit entitlement ' . (float)$r['lot']['unit_entitlement'] . ', ' . $r['households'] . ' household' . ($r['households'] === 1 ? '' : 's') . ').</p>';
        }
    }
    page('Budget ' . $y['fy'], $html);
    break;

// ---------------------------------------------------------------- lines (the workbook view)
case 'lines':
    if (!$y) { page('Budget', '<p class="empty">No budget yet.</p>'); break; }
    $c = budget_compute((int)$y['id']);
    $gf = (int)($_GET['group'] ?? 0);
    $live = in_array($y['status'], ['adopted', 'closed'], true);
    $prevFy = $c['prev']['fy'] ?? 'last year';
    $html = $yearTabs('lines', $gf ? ['group' => $gf] : []) . '<p class="lead"><b>' . h($y['fy']) . '</b> ' . $statusTag($y['status']) . ' · <a href="' . h(url('budget', '', ['year' => $y['id']])) . '">overview</a>'
        . ($c['prev_actuals_as_at'] ? ' · ' . h($prevFy) . ' spent: actuals to ' . fmt_date($c['prev_actuals_as_at']) . ' + estimate to year end' : '') . '</p>';
    $groupNow = null;
    $cols = '<tr><th>Line</th><th>Fund</th><th class="num">' . h($prevFy) . ' budget</th><th class="num">' . h($prevFy) . ' spent</th><th class="num">Estimate</th><th class="num">Unspent</th><th class="num">New budget</th><th class="num">Levy</th><th>Split UE/HH</th>' . ($live ? '<th class="num">Budget now</th><th class="num">Spent</th><th></th>' : '') . '<th></th></tr>';
    $html .= '<div class="scrollx"><table class="budget">';
    foreach ($c['lines'] as $l) {
        if ($gf && (int)$l['group_id'] !== $gf) continue;
        $gname = ($l['parent_name'] ? $l['parent_name'] . ' › ' : '') . $l['group_name'];
        if ($gname !== $groupNow) { $html .= '<tr class="grouprow"><th colspan="' . ($live ? 13 : 10) . '">' . h($gname) . (budget_is_convenor($u, (int)$l['group_id']) ? ' <span class="tag ok">you convene</span>' : '') . '</th></tr>' . $cols; $groupNow = $gname; }
        $split = !empty($l['not_levied']) ? 'not levied' : ($l['share_ue'] === null ? '<span class="tag warn">missing</span>' : round($l['share_ue'] * 100) . '/' . (100 - round($l['share_ue'] * 100)) . ($l['split_mode'] === 'prorata' ? ' <span class="hint">pro-rata</span>' : ''));
        $html .= '<tr' . ($l['kind'] === 'income' ? ' class="income"' : '') . '><td>' . h($l['name']) . ($l['kind'] === 'income' ? ' <span class="tag soft">income</span>' : '') . ($l['special'] ? ' <span class="tag">special project</span>' : '') . '<br><span class="hint">' . h($l['line_code']) . ($l['account_code'] ? ' · acct ' . h($l['account_code']) : '') . '</span></td>'
            . '<td>' . h($c['funds'][$l['fund_code']]['name'] ?? $l['fund_code']) . '</td><td class="num">' . bmoney0((float)$l['prev_budget']) . '</td><td class="num">' . ($l['kind'] === 'income' ? '' : bmoney0($l['spent_prev'])) . '</td><td class="num">' . ($l['kind'] === 'income' ? '' : bmoney0((float)$l['estimate'])) . '</td>'
            . '<td class="num">' . ($l['kind'] === 'income' ? '' : bmoney0($l['unspent'])) . '</td><td class="num"><b>' . bmoney0($l['new_total']) . '</b>' . ($l['adjustments'] ? '<br><span class="hint">incl. ' . bmoney0($l['adjustments']) . ' adj.</span>' : '') . '</td>'
            . '<td class="num">' . (!empty($l['not_levied']) ? '–' : bmoney0($l['levy'])) . '</td><td>' . $split . '</td>'
            . ($live ? '<td class="num">' . bmoney0($l['current']) . '</td><td class="num">' . ($l['actual'] !== null ? bmoney0($l['actual']) : '–') . '</td><td style="min-width:100px">' . ($l['kind'] === 'income' ? '' : $bar($l['actual'], $l['current'])) . '</td>' : '')
            . '<td><a class="btn small ghost" href="' . h(url('budget', 'line', ['id' => $l['id']])) . '">' . (budget_may_edit($u, $l, $y) ? 'Edit' : 'Open') . '</a></td></tr>';
    }
    $html .= '</table></div>';
    $canAdd = $manage && in_array($y['status'], ['draft', 'proposed'], true);
    if (!$canAdd && $y['status'] === 'draft') foreach (array_keys($c['groups']) as $gid) if (budget_is_convenor($u, $gid)) $canAdd = true;
    if ($canAdd) $html .= '<p><a class="btn" href="' . h(url('budget', 'line', ['year' => $y['id'], 'new' => 1] + ($gf ? ['group' => $gf] : []))) . '">Add a line</a></p>';
    page('Budget lines ' . $y['fy'], $html);
    break;

// ---------------------------------------------------------------- one line: edit, adjustments, projects
case 'line':
    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    $line = $id ? q("SELECT * FROM budget_lines WHERE id=?", [$id])->fetch() : null;
    if ($line) { $y = budget_year((int)$line['year_id']); } elseif (!$y) { page('Not found', '<p class="empty">No such line.</p>'); break; }
    if ($line && !$viewAll && !in_array($y['status'], ['adopted', 'closed'], true)) require_can('budget.view_all');
    $new = !$line;
    $groupsAll = q("SELECT g.id, COALESCE(CONCAT(pg.name,' › ',g.name), g.name) AS n FROM groups_tree g LEFT JOIN groups_tree pg ON pg.id=g.parent_id WHERE g.active=1 ORDER BY n")->fetchAll();
    $editGroups = $manage ? $groupsAll : array_values(array_filter($groupsAll, fn($g) => budget_is_convenor($u, (int)$g['id'])));
    $may = $new ? (($manage && in_array($y['status'], ['draft', 'proposed'], true)) || ($y['status'] === 'draft' && $editGroups)) : budget_may_edit($u, $line, $y);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        if (!$may) { flash('This line can\'t be changed now (the budget is ' . $y['status'] . ', or it isn\'t your group\'s).'); redirect(url('budget', 'lines', ['year' => $y['id']])); }
        $op = $_POST['op'] ?? 'save';
        if ($op === 'adjust') {
            $amt = (float)str_replace(',', '.', (string)($_POST['amount'] ?? '0')); $why = trim((string)($_POST['reason'] ?? ''));
            if (!$amt || $why === '') { flash('An adjustment needs an amount and a reason.'); redirect(url('budget', 'line', ['id' => $id])); }
            q("INSERT INTO budget_adjustments (line_id,amount,reason,created_by) VALUES (?,?,?,?)", [$id, $amt, mb_substr($why, 0, 200), $u['id']]);
            audit('budget', 'adjust', 'budget_lines', $id, $y['fy'] . ' ' . $line['name'] . ': adjustment ' . bmoney($amt) . ' – ' . $why);
            flash('Adjustment added.'); redirect(url('budget', 'line', ['id' => $id]));
        }
        if ($op === 'delete' && !$new) {
            if ($y['status'] !== 'draft') { flash('Lines can only be removed while the budget is a draft.'); redirect(url('budget', 'line', ['id' => $id])); }
            q("DELETE FROM budget_adjustments WHERE line_id=?", [$id]); q("DELETE FROM budget_lines WHERE id=?", [$id]);
            audit('budget', 'line_remove', 'budget_lines', $id, $y['fy'] . ': line removed – ' . $line['name'], $line, null);
            flash('Line removed from the draft.'); redirect(url('budget', 'lines', ['year' => $y['id']]));
        }
        if ($op === 'project') {
            $pid = (int)($_POST['project_id'] ?? 0);
            q("UPDATE projects SET budget_line_code=? WHERE id=?", [$line['line_code'], $pid]);
            audit('budget', 'project_link', 'projects', $pid, 'Project linked to budget line ' . $line['line_code'] . ' (' . $line['name'] . ')');
            flash('Project linked.'); redirect(url('budget', 'line', ['id' => $id]));
        }
        $f = ['group_id' => (int)($_POST['group_id'] ?? 0), 'name' => trim((string)($_POST['name'] ?? '')), 'fund_code' => (string)($_POST['fund_code'] ?? ''), 'account_code' => trim((string)($_POST['account_code'] ?? '')) ?: null,
              'kind' => ($_POST['kind'] ?? '') === 'income' ? 'income' : 'expense', 'split_mode' => ($_POST['split_mode'] ?? '') === 'prorata' ? 'prorata' : 'fixed',
              'split_ue' => ($_POST['split_ue'] ?? '') === '' ? null : max(0, min(100, (float)$_POST['split_ue'])) / 100,
              'estimate' => (float)str_replace(',', '.', (string)($_POST['estimate'] ?? '0')), 'new_budget' => (float)str_replace(',', '.', (string)($_POST['new_budget'] ?? '0')),
              'special' => !empty($_POST['special']) ? 1 : 0, 'note' => trim((string)($_POST['note'] ?? '')) ?: null];
        $funds = budget_funds();
        $err = $f['name'] === '' ? 'Please give the line a name.' : (!isset($funds[$f['fund_code']]) ? 'Please choose a fund.' : (!in_array($f['group_id'], array_map(fn($g) => (int)$g['id'], $editGroups), true) ? 'Please choose one of your groups.' : ''));
        if (!$err && $f['split_mode'] === 'fixed' && $f['split_ue'] === null && $funds[$f['fund_code']]['levied']) $err = 'Please give the split (the share raised by unit entitlement, 0–100%), or choose pro-rata.';
        if (!$err && $f['account_code'] && q("SELECT COUNT(*) FROM budget_lines WHERE year_id=? AND account_code=? AND id<>?", [$y['id'], $f['account_code'], $id])->fetchColumn()) $err = 'Another line already uses account ' . $f['account_code'] . ' – each line has its own account, so the actuals can be matched.';
        if ($err) { flash($err); redirect($new ? url('budget', 'line', ['year' => $y['id'], 'new' => 1]) : url('budget', 'line', ['id' => $id])); }
        if ($new) {
            $code = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', (string)($_POST['line_code'] ?? ''))) ?: ('L' . substr(bin2hex(random_bytes(3)), 0, 5));
            if (q("SELECT COUNT(*) FROM budget_lines WHERE year_id=? AND line_code=?", [$y['id'], $code])->fetchColumn()) { flash("The code $code is already used this year."); redirect(url('budget', 'line', ['year' => $y['id'], 'new' => 1])); }
            q("INSERT INTO budget_lines (year_id,line_code,group_id,name,fund_code,account_code,kind,split_mode,split_ue,estimate,new_budget,special,note,sort) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,99)",
              [$y['id'], $code, $f['group_id'], $f['name'], $f['fund_code'], $f['account_code'], $f['kind'], $f['split_mode'], $f['split_ue'], $f['estimate'], $f['new_budget'], $f['special'], $f['note']]);
            $id = (int)db()->lastInsertId();
            audit('budget', 'line_add', 'budget_lines', $id, $y['fy'] . ': new line ' . $f['name'] . ' (' . bmoney($f['new_budget']) . ')', null, $f);
        } else {
            $before = array_intersect_key($line, $f);
            q("UPDATE budget_lines SET group_id=?, name=?, fund_code=?, account_code=?, kind=?, split_mode=?, split_ue=?, estimate=?, new_budget=?, special=?, note=? WHERE id=?",
              [$f['group_id'], $f['name'], $f['fund_code'], $f['account_code'], $f['kind'], $f['split_mode'], $f['split_ue'], $f['estimate'], $f['new_budget'], $f['special'], $f['note'], $id]);
            audit('budget', 'line_change', 'budget_lines', $id, $y['fy'] . ' ' . $f['name'] . ': changed' . ((float)$before['new_budget'] != $f['new_budget'] ? ' (new budget ' . bmoney((float)$before['new_budget']) . ' → ' . bmoney($f['new_budget']) . ')' : ''), $before, $f);
        }
        flash('Saved.'); redirect(url('budget', 'line', ['id' => $id]));
    }
    $L = $line ?: ['group_id' => (int)($_GET['group'] ?? 0), 'name' => '', 'fund_code' => 'admin', 'account_code' => '', 'kind' => 'expense', 'split_mode' => 'fixed', 'split_ue' => null, 'estimate' => 0, 'new_budget' => 0, 'special' => 0, 'note' => '', 'line_code' => ''];
    $calc = null; if ($line) foreach (budget_compute((int)$y['id'])['lines'] as $cl) if ((int)$cl['id'] === $id) $calc = $cl;
    $dis = $may ? '' : ' disabled';
    $html = '<p class="lead">' . h($y['fy']) . ' ' . $statusTag($y['status']) . ' · <a href="' . h(url('budget', 'lines', ['year' => $y['id']])) . '">all lines</a></p>';
    if ($calc) $html .= '<div class="welcome wide"><table class="kv"><tr><td>Last year\'s budget</td><td>' . bmoney((float)$calc['prev_budget']) . '</td></tr>'
        . ($calc['kind'] === 'expense' ? '<tr><td>Last year spent</td><td>' . bmoney($calc['spent_prev']) . ' + estimate ' . bmoney((float)$calc['estimate']) . '</td></tr><tr><td>Unspent</td><td>' . bmoney($calc['unspent']) . '</td></tr>' : '')
        . '<tr><td>New budget</td><td><b>' . bmoney($calc['new_total']) . '</b>' . ($calc['adjustments'] ? ' (incl. adjustments ' . bmoney($calc['adjustments']) . ')' : '') . '</td></tr>'
        . (!empty($calc['not_levied']) ? '<tr><td>Levy</td><td>not levied (fund paid from its own income)</td></tr>' : '<tr><td>Levy</td><td><b>' . bmoney($calc['levy']) . '</b> = ' . ($calc['kind'] === 'income' ? '− income' : 'new budget − unspent') . ' → ' . bmoney($calc['levy_ue']) . ' by unit entitlement, ' . bmoney($calc['levy_hh']) . ' per household</td></tr>')
        . (in_array($y['status'], ['adopted', 'closed'], true) ? '<tr><td>Budget now</td><td>' . bmoney($calc['current']) . ' · spent ' . ($calc['actual'] !== null ? bmoney($calc['actual']) : '–') . '</td></tr>' : '') . '</table></div>';
    $fundOpts = implode('', array_map(fn($f) => '<option value="' . h($f['code']) . '"' . ($f['code'] === $L['fund_code'] ? ' selected' : '') . '>' . h($f['name']) . '</option>', array_map(fn($k, $v) => $v + ['code' => $k], array_keys(budget_funds()), budget_funds())));
    $grpOpts = implode('', array_map(fn($g) => '<option value="' . (int)$g['id'] . '"' . ((int)$g['id'] === (int)$L['group_id'] ? ' selected' : '') . '>' . h($g['n']) . '</option>', $may ? $editGroups : $groupsAll));
    $html .= '<form method="post" class="welcome">' . csrf_field() . ($line ? '<input type="hidden" name="id" value="' . $id . '">' : '<input type="hidden" name="year" value="' . $y['id'] . '">') . '<fieldset' . $dis . '>'
        . ($new ? '<label>Code <span class="hint">(stays the same every year; links projects)</span><input name="line_code" placeholder="e.g. TT-TANKS"></label>' : '<p class="hint">Code ' . h($line['line_code']) . '</p>')
        . '<label>Group or team<select name="group_id">' . $grpOpts . '</select></label>'
        . '<label>Line<input name="name" value="' . h($L['name']) . '"></label>'
        . '<label>Fund<select name="fund_code">' . $fundOpts . '</select></label>'
        . '<label>Account (accounting software)<input name="account_code" value="' . h((string)$L['account_code']) . '" placeholder="e.g. 6-2100"></label>'
        . '<label>Kind<select name="kind"><option value="expense"' . ($L['kind'] === 'expense' ? ' selected' : '') . '>Spending</option><option value="income"' . ($L['kind'] === 'income' ? ' selected' : '') . '>Income (reduces the levy, e.g. interest)</option></select></label>'
        . '<label>Split<select name="split_mode"><option value="fixed"' . ($L['split_mode'] === 'fixed' ? ' selected' : '') . '>Own split</option><option value="prorata"' . ($L['split_mode'] === 'prorata' ? ' selected' : '') . '>Pro-rata (the fund\'s overall split)</option></select></label>'
        . '<label>Share by unit entitlement (%) <span class="hint">– the rest is per household; each team decides for its own lines</span><input type="number" name="split_ue" min="0" max="100" step="1" value="' . ($L['split_ue'] === null ? '' : round((float)$L['split_ue'] * 100)) . '"></label>'
        . '<label>Estimate: further spending before last year ends<input type="number" step="1" name="estimate" value="' . (float)$L['estimate'] . '"></label>'
        . '<label>New budget<input type="number" step="1" name="new_budget" value="' . (float)$L['new_budget'] . '"></label>'
        . '<label class="check"><input type="checkbox" name="special" value="1"' . ($L['special'] ? ' checked' : '') . '> Special project</label>'
        . '<label>Note<input name="note" value="' . h((string)$L['note']) . '"></label>'
        . ($may ? '<p class="save"><button>Save</button></p>' : '') . '</fieldset></form>';
    if ($line) {
        $adjs = q("SELECT a.*, us.username FROM budget_adjustments a LEFT JOIN users us ON us.id=a.created_by WHERE a.line_id=? ORDER BY a.id", [$id])->fetchAll();
        $html .= '<h2>Adjustments</h2>' . ($adjs ? '<table><tr><th class="num">Amount</th><th>Reason</th><th>By</th></tr>' . implode('', array_map(fn($a) => '<tr><td class="num">' . bmoney((float)$a['amount']) . '</td><td>' . h($a['reason']) . '</td><td>' . h((string)$a['username']) . '</td></tr>', $adjs)) . '</table>' : '<p class="empty">None.</p>');
        if ($may) $html .= '<form method="post" class="inline policyform">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="op" value="adjust"><input type="number" step="1" name="amount" placeholder="Amount, e.g. 5000"><input name="reason" placeholder="Reason, e.g. saving up for the new tank" size="34"><button class="small">Add adjustment</button></form>';
        $projs = q("SELECT p.*, g.name AS g FROM projects p JOIN groups_tree g ON g.id=p.group_id WHERE p.budget_line_code=? ORDER BY p.name", [$line['line_code']])->fetchAll();
        $html .= '<h2>Projects under this line</h2><p class="hint">Work hours (and later expense claims) are recorded against projects, so money and hours can be reported together.</p>'
            . ($projs ? '<ul>' . implode('', array_map(fn($p) => '<li>' . h($p['g'] . ': ' . $p['name']) . '</li>', $projs)) . '</ul>' : '<p class="empty">No projects linked.</p>');
        if ($manage || budget_is_convenor($u, (int)$line['group_id'])) {
            $free = q("SELECT p.id, p.name, g.name AS g FROM projects p JOIN groups_tree g ON g.id=p.group_id WHERE p.budget_line_code IS NULL OR p.budget_line_code<>? ORDER BY g.name, p.name", [$line['line_code']])->fetchAll();
            if ($free) $html .= '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="op" value="project"><select name="project_id">' . implode('', array_map(fn($p) => '<option value="' . (int)$p['id'] . '">' . h($p['g'] . ': ' . $p['name']) . '</option>', $free)) . '</select><button class="small ghost-btn">Link a project</button></form>';
        }
        if ($may && $y['status'] === 'draft') $html .= '<form method="post" class="inline" style="margin-top:18px" onsubmit="return confirm(\'Remove this line from the draft?\')">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="op" value="delete"><button class="small ghost-btn">Remove from the draft</button></form>';
    }
    page($new ? 'New budget line' : $L['name'], $html);
    break;

// ---------------------------------------------------------------- stage changes
case 'stage':
    require_can('budget.manage'); check_csrf();
    $to = (string)($_POST['to'] ?? ''); $ref = trim((string)($_POST['ref'] ?? ''));
    $ok = ['draft' => ['proposed'], 'proposed' => ['adopted', 'draft']];
    if (!$y || !in_array($to, $ok[$y['status']] ?? [], true)) { flash('That step isn\'t possible from here.'); redirect(url('budget', '', ['year' => $yearId])); }
    if ($ref === '') { flash($to === 'adopted' ? 'Please give the AGM (date and minutes).' : ($to === 'proposed' ? 'Please give the CC decision that agreed the draft.' : 'Please say why it goes back to draft.')); redirect(url('budget', '', ['year' => $y['id']])); }
    $c = budget_compute((int)$y['id']);
    if ($to !== 'draft' && $c['warnings']) { flash('Please fix first: ' . implode(' ', $c['warnings'])); redirect(url('budget', '', ['year' => $y['id']])); }
    if ($to === 'proposed') q("UPDATE budget_years SET status='proposed', proposed_ref=? WHERE id=?", [$ref, $y['id']]);
    if ($to === 'draft') q("UPDATE budget_years SET status='draft' WHERE id=?", [$y['id']]);
    if ($to === 'adopted') {
        q("UPDATE budget_years SET status='adopted', adopted_ref=?, adopted_at=NOW(), adopted_by=? WHERE id=?", [$ref, $u['id'], $y['id']]);
        $n = 1 + (int)q("SELECT COALESCE(MAX(number),0) FROM budget_versions WHERE year_id=?", [$y['id']])->fetchColumn();
        $n = max($n, 400);
        q("INSERT INTO budget_versions (year_id,number,label,snapshot_json,created_by) VALUES (?,?,?,?,?)", [$y['id'], $n, 'Adopted – ' . $ref, json_encode(budget_snapshot((int)$y['id'])), $u['id']]);
    }
    audit('budget', 'stage', 'budget_years', (int)$y['id'], $y['fy'] . ': ' . $y['status'] . ' → ' . $to . ' (' . $ref . ')');
    flash($to === 'adopted' ? 'Adopted. The budget is locked and frozen as a version; the levy roll is ready.' : 'Saved.');
    redirect(url('budget', '', ['year' => $y['id']]));
    break;

// ---------------------------------------------------------------- versions
case 'version':
    require_can('budget.manage'); check_csrf();
    if (!$y) redirect(url('budget'));
    $label = trim((string)($_POST['label'] ?? '')) ?: 'Version of ' . date('j M Y H:i');
    $n = 100 * (1 + intdiv((int)q("SELECT COALESCE(MAX(number),0) FROM budget_versions WHERE year_id=?", [$y['id']])->fetchColumn(), 100));
    q("INSERT INTO budget_versions (year_id,number,label,snapshot_json,created_by) VALUES (?,?,?,?,?)", [$y['id'], $n, mb_substr($label, 0, 120), json_encode(budget_snapshot((int)$y['id'])), $u['id']]);
    audit('budget', 'version', 'budget_versions', (int)db()->lastInsertId(), $y['fy'] . ": version $n saved – $label");
    flash("Saved as version $n."); redirect(url('budget', 'versions', ['year' => $y['id']]));
    break;

case 'versions':
    require_can('budget.view_all');
    if (!$y) { page('Versions', '<p class="empty">No budget.</p>'); break; }
    $vs = q("SELECT v.id, v.number, v.label, v.created_at, us.username FROM budget_versions v LEFT JOIN users us ON us.id=v.created_by WHERE v.year_id=? ORDER BY v.number", [$y['id']])->fetchAll();
    $html = $yearTabs('versions') . '<p class="lead">Frozen copies of the budget, like the numbered workbooks (100 template, 200 draft, 300 to the NA, 400 for the AGM). Compare any two, or a version with the budget as it is now.</p>';
    $html .= '<table><tr><th>No.</th><th>Version</th><th>Saved</th><th>By</th></tr>';
    if (!$vs) $html .= '<tr><td colspan="4" class="empty">No versions saved yet.</td></tr>';
    foreach ($vs as $v) $html .= '<tr><td>' . (int)$v['number'] . '</td><td>' . h($v['label']) . '</td><td>' . h(date('j M Y H:i', strtotime($v['created_at']))) . '</td><td>' . h((string)$v['username']) . '</td></tr>';
    $html .= '</table>';
    if ($vs) {
        $opt = fn($sel) => implode('', array_map(fn($v) => '<option value="' . (int)$v['id'] . '"' . ((int)$v['id'] === $sel ? ' selected' : '') . '>' . (int)$v['number'] . ' ' . h($v['label']) . '</option>', $vs));
        $va = (int)($_GET['a_v'] ?? $vs[0]['id']); $vb = (int)($_GET['b_v'] ?? 0);
        $html .= '<h2>Compare</h2><form method="get" class="bar"><input type="hidden" name="m" value="budget"><input type="hidden" name="a" value="versions"><input type="hidden" name="year" value="' . $y['id'] . '"><select name="a_v">' . $opt($va) . '</select> with <select name="b_v"><option value="0">the budget now</option>' . $opt($vb) . '</select><button class="small">Compare</button></form>';
        $sa = json_decode((string)q("SELECT snapshot_json FROM budget_versions WHERE id=? AND year_id=?", [$va, $y['id']])->fetchColumn(), true);
        $sb = $vb ? json_decode((string)q("SELECT snapshot_json FROM budget_versions WHERE id=? AND year_id=?", [$vb, $y['id']])->fetchColumn(), true) : budget_snapshot((int)$y['id']);
        if ($sa && $sb) {
            $ia = array_column($sa['lines'], null, 'line_code'); $ib = array_column($sb['lines'], null, 'line_code');
            $rows = '';
            foreach (array_unique(array_merge(array_keys($ia), array_keys($ib))) as $code) {
                $x = $ia[$code] ?? null; $z = $ib[$code] ?? null;
                $d1 = ($z['new_total'] ?? 0) - ($x['new_total'] ?? 0); $d2 = ($z['levy'] ?? 0) - ($x['levy'] ?? 0);
                if (abs($d1) < 0.005 && abs($d2) < 0.005 && $x && $z) continue;
                $rows .= '<tr><td>' . h(($z ?? $x)['name']) . (!$x ? ' <span class="tag ok">new</span>' : (!$z ? ' <span class="tag soft">removed</span>' : '')) . '</td><td class="num">' . bmoney0((float)($x['new_total'] ?? 0)) . '</td><td class="num">' . bmoney0((float)($z['new_total'] ?? 0)) . '</td><td class="num">' . ($d1 >= 0 ? '+' : '') . bmoney0($d1) . '</td><td class="num">' . ($d2 >= 0 ? '+' : '') . bmoney0($d2) . '</td></tr>';
            }
            $html .= '<table><tr><th>Line</th><th class="num">Budget (first)</th><th class="num">Budget (second)</th><th class="num">Change</th><th class="num">Levy change</th></tr>' . ($rows ?: '<tr><td colspan="5" class="empty">No differences.</td></tr>') . '</table>'
                . '<p class="hint">Levy total: ' . bmoney((float)($sa['levy_total'] ?? 0)) . ' → ' . bmoney((float)($sb['levy_total'] ?? 0)) . '.</p>';
        }
    }
    page('Budget versions ' . $y['fy'], $html);
    break;

// ---------------------------------------------------------------- start next year
case 'start':
    require_can('budget.manage'); check_csrf();
    try { $nid = budget_start_next($y, $u); flash('Next year\'s budget started: lines carried over with last year\'s budget and levy. Groups can now put in their new budgets.'); redirect(url('budget', '', ['year' => $nid])); }
    catch (RuntimeException $e) { flash($e->getMessage()); redirect(url('budget', '', ['year' => $yearId])); }
    break;

// ---------------------------------------------------------------- levy roll
case 'levy':
    require_can('budget.view_all');
    if (!$y) { page('Levy roll', '<p class="empty">No budget.</p>'); break; }
    $r = budget_levy_roll((int)$y['id']);
    if (($_GET['xero'] ?? '') === '1' && $manage) {
        if ($y['status'] !== 'adopted') { flash('The levy invoices are made once the AGM has adopted the budget.'); redirect(url('budget', 'levy', ['year' => $y['id']])); }
        require_once __DIR__ . '/../../core/xero.php';
        $first = (int)($_GET['first_no'] ?? 0); $invDate = (string)($_GET['inv_date'] ?? ''); $due = (string)($_GET['due_date'] ?? '');
        if ($first < 1 || !valid_date($invDate) || !valid_date($due)) { flash('Please give the first invoice number and both dates.'); redirect(url('budget', 'levy', ['year' => $y['id']])); }
        $on = $y['start_date']; $items = ['admin' => req_setting('levy.item_admin_ue', $on), 'cw' => req_setting('levy.item_cw_ue', $on)]; $iHh = req_setting('levy.item_household', $on); $iW = req_setting('levy.item_waste', $on);
        $acct = ['admin' => req_setting('xero.account_levy_admin', $on), 'cw' => req_setting('xero.account_levy_cw', $on)]; $aW = req_setting('xero.account_waste', $on);
        $inv = [];
        foreach ($r['rows'] as $row) {
            $lines = []; $ue = (float)$row['lot']['unit_entitlement'];
            foreach ($row['parts'] as $code => $p) {
                if ($p['ue']) $lines[] = ['item' => $items[$code] ?? '', 'desc' => $y['fy'] . ' levy, ' . $r['rates'][$code]['name'] . ': ' . $ue . ' unit entitlement × $' . number_format($r['rates'][$code]['per_ue'], 4), 'qty' => 1, 'unit' => $p['ue'], 'account' => $acct[$code] ?? ''];
                if ($p['hh']) $lines[] = ['item' => $iHh, 'desc' => $y['fy'] . ' charge, ' . $r['rates'][$code]['name'] . ': ' . $row['households'] . ' household(s) × $' . number_format($r['rates'][$code]['per_hh'], 2), 'qty' => 1, 'unit' => $p['hh'], 'account' => $acct[$code] ?? ''];
            }
            if ($row['waste']) $lines[] = ['item' => $iW, 'desc' => $y['fy'] . ' waste: ' . $row['households'] . ' household(s)' . ($row['extras'] ? ' + extra bins' : ''), 'qty' => 1, 'unit' => $row['waste'], 'account' => $aW];
            $inv[] = ['contact' => (string)$row['lot']['owner_name'], 'reference' => $y['fy'] . ' levy – lot ' . $row['lot']['lot_no'] . ' (house ' . $row['lot']['street_no'] . ')', 'lines' => $lines];
        }
        audit('budget', 'levy_xero', 'budget_years', (int)$y['id'], $y['fy'] . ' levy invoices file downloaded (' . count($inv) . ' lots, ' . bmoney($r['total']) . ', from no. ' . $first . ')');
        xero_send('xero-levies-' . $y['fy'] . '.csv', $inv, $first, $invDate, $due, $y['start_date']);
    }
    if (($_GET['csv'] ?? '') === '1') {
        audit('budget', 'levy_csv', 'budget_years', (int)$y['id'], $y['fy'] . ' levy roll downloaded');
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="levy-roll-' . $y['fy'] . '.csv"');
        $o = fopen('php://output', 'w');
        $head = ['Lot', 'House', 'Owner', 'Unit entitlement', 'Households']; foreach ($r['rates'] as $rt) { $head[] = $rt['name'] . ' by UE'; $head[] = $rt['name'] . ' per household'; } $head[] = 'Waste'; $head[] = 'Total';
        fputcsv($o, $head);
        foreach ($r['rows'] as $row) { $l = [$row['lot']['lot_no'], $row['lot']['street_no'], $row['lot']['owner_name'], (float)$row['lot']['unit_entitlement'], $row['households']]; foreach ($row['parts'] as $p) { $l[] = number_format($p['ue'], 2, '.', ''); $l[] = number_format($p['hh'], 2, '.', ''); } $l[] = number_format($row['waste'], 2, '.', ''); $l[] = number_format($row['total'], 2, '.', ''); fputcsv($o, $l); }
        exit;
    }
    $html = $yearTabs('levy') . '<p class="lead"><b>' . h($y['fy']) . '</b> ' . $statusTag($y['status']) . ' – ' . (!empty($r['frozen']) ? 'as adopted and invoiced (frozen: later changes in the register don\'t alter it).' : 'from the ' . $y['status'] . ' budget; it changes until the AGM adopts it.') . ' Households counted on ' . fmt_date($y['households_date'] ?: $y['start_date']) . ' (' . h(req_setting('levy.household_basis', $y['start_date']) === 'occupied' ? 'with someone living there' : 'every household in the register') . ', policy setting).</p>';
    $html .= '<div class="tiles">';
    foreach ($r['rates'] as $rt) $html .= '<div class="tile"><b>$' . number_format($rt['per_ue'], 2) . '</b><span>per unit entitlement – ' . h($rt['name']) . '</span></div><div class="tile"><b>$' . number_format($rt['per_hh'], 2) . '</b><span>per household – ' . h($rt['name']) . '</span></div>';
    $html .= '<div class="tile"><b>$' . number_format($r['waste_per_hh'], 2) . '</b><span>waste per household</span></div></div>';
    $html .= '<p class="hint">' . number_format($r['total_ue'], 0) . ' unit entitlements · ' . $r['total_hh'] . ' households · lots without a household pay the unit-entitlement part only.</p>';
    $html .= '<h2>Check</h2><table><tr><th>Part</th><th class="num">To raise</th><th class="num">Lots add up to</th><th class="num">Difference</th></tr>';
    foreach ($r['checks'] as $ch) { $d = $ch['lots'] - $ch['target']; $html .= '<tr><td>' . h($ch['what']) . '</td><td class="num">' . bmoney($ch['target']) . '</td><td class="num">' . bmoney($ch['lots']) . '</td><td class="num">' . (abs($d) < 0.005 ? '<span class="tag ok">0</span>' : (abs($d) <= 0.5 ? '<span class="tag soft">' . bmoney($d) . ' rounding</span>' : '<span class="tag warn">' . bmoney($d) . '</span>')) . '</td></tr>'; }
    $html .= '<tr><td><b>Total</b></td><td class="num"><b>' . bmoney($r['target']) . '</b></td><td class="num"><b>' . bmoney($r['total']) . '</b></td><td></td></tr></table>';
    $html .= '<h2>Per lot</h2><div class="scrollx"><table><tr><th>Lot</th><th>House</th><th>Owner</th><th class="num">UE</th><th class="num">HH</th>';
    foreach ($r['rates'] as $rt) $html .= '<th class="num">' . h(explode(' ', $rt['name'])[0]) . ' UE</th><th class="num">' . h(explode(' ', $rt['name'])[0]) . ' HH</th>';
    $html .= '<th class="num">Waste</th><th class="num">Total</th></tr>';
    foreach ($r['rows'] as $row) { $html .= '<tr><td>' . h($row['lot']['lot_no']) . '</td><td>' . h($row['lot']['street_no']) . '</td><td>' . h((string)$row['lot']['owner_name']) . '</td><td class="num">' . (float)$row['lot']['unit_entitlement'] . '</td><td class="num">' . $row['households'] . '</td>';
        foreach ($row['parts'] as $p) $html .= '<td class="num">' . bmoney($p['ue']) . '</td><td class="num">' . bmoney($p['hh']) . '</td>';
        $html .= '<td class="num">' . bmoney($row['waste']) . '</td><td class="num"><b>' . bmoney($row['total']) . '</b></td></tr>'; }
    $html .= '</table></div><p><a class="btn ghost" href="' . h(url('budget', 'levy', ['year' => $y['id'], 'csv' => 1])) . '">Levy roll (CSV)</a></p>';
    if ($manage && $y['status'] === 'adopted') { require_once __DIR__ . '/../../core/xero.php'; $html .= xero_form('budget', 'levy', ['year' => $y['id']], date('Y-m-d', strtotime('+28 days'))); }
    page('Levy roll ' . $y['fy'], $html);
    break;

// ---------------------------------------------------------------- actuals from the accounting software
case 'actuals':
    require_can('budget.manage');
    if (!$y) redirect(url('budget'));
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $asAt = (string)($_POST['as_at'] ?? ''); $text = (string)($_POST['rows'] ?? '');
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name']) && $_FILES['file']['size'] < 2 * 1024 * 1024) $text = (string)file_get_contents($_FILES['file']['tmp_name']);
        if (!valid_date($asAt) || trim($text) === '') { flash('Please give the date the figures are up to, and the figures (file or pasted).'); redirect(url('budget', 'actuals', ['year' => $y['id']])); }
        $rows = []; $bad = 0;
        foreach (preg_split('/\r\n|\r|\n/', $text) as $ln) {
            $cells = str_getcsv($ln, str_contains($ln, "\t") ? "\t" : ','); if (count($cells) < 2) continue;
            $acct = trim((string)$cells[0]); $amt = str_replace(['$', ',', ' '], '', trim((string)end($cells)));
            if (preg_match('/^\((.*)\)$/', $amt, $mm)) $amt = '-' . $mm[1];
            if ($acct === '' || !is_numeric($amt)) { $bad++; continue; }
            $rows[$acct] = ($rows[$acct] ?? 0) + (float)$amt;
        }
        if (!$rows) { flash('No rows read. Each line: account code, amount (e.g. 6-2100, 3900.00).'); redirect(url('budget', 'actuals', ['year' => $y['id']])); }
        $known = array_merge(q("SELECT account_code FROM budget_lines WHERE year_id=? AND account_code IS NOT NULL", [$y['id']])->fetchAll(PDO::FETCH_COLUMN), q("SELECT account_code FROM account_map")->fetchAll(PDO::FETCH_COLUMN));
        $unmatched = array_values(array_diff(array_keys($rows), $known));
        q("INSERT INTO budget_actual_imports (year_id,as_at,source,rows_count,total,unmatched,imported_by) VALUES (?,?,?,?,?,?,?)", [$y['id'], $asAt, mb_substr(trim((string)($_POST['source'] ?? '')) ?: 'Accounting software export', 0, 80), count($rows), array_sum($rows), $unmatched ? implode(', ', $unmatched) : null, $u['id']]);
        $iid = (int)db()->lastInsertId();
        $st = db()->prepare("INSERT INTO budget_actual_rows (import_id,account_code,amount) VALUES (?,?,?)"); foreach ($rows as $a => $v) $st->execute([$iid, $a, $v]);
        audit('budget', 'actuals', 'budget_actual_imports', $iid, $y['fy'] . ' actuals imported to ' . fmt_date($asAt) . ': ' . count($rows) . ' accounts' . ($unmatched ? ', not matched to a line: ' . implode(', ', $unmatched) : ''));
        flash(count($rows) . ' accounts imported' . ($bad ? ", $bad lines skipped (headings or text)" : '') . ($unmatched ? '. Not matched to any budget line: ' . implode(', ', $unmatched) . ' – add the account to a line, or check the code.' : '.'));
        redirect(url('budget', 'actuals', ['year' => $y['id']]));
    }
    $imps = q("SELECT i.*, us.username FROM budget_actual_imports i LEFT JOIN users us ON us.id=i.imported_by WHERE i.year_id=? ORDER BY i.imported_at DESC, i.id DESC", [$y['id']])->fetchAll();
    $html = $yearTabs('actuals') . '<p class="lead">Spending and income per account from the accounting software (MYOB now, Xero from May 2027 – until the direct Xero connection exists). The latest import counts; earlier ones are kept. Each line is matched by its account code.</p>'
        . '<form method="post" enctype="multipart/form-data" class="welcome">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><label>Figures up to<input type="date" name="as_at" value="' . $today . '"></label><label>Source<input name="source" placeholder="e.g. MYOB P&L by account, 30 Nov 2026"></label>'
        . '<label>File (CSV: account code, amount)<input type="file" name="file" accept=".csv,.txt"></label><label>…or paste<textarea name="rows" rows="6" placeholder="6-2100, 3900.00&#10;6-2200, 1100.00"></textarea></label><p class="save"><button>Import</button></p></form>'
        . '<h2>Imports</h2><table><tr><th>Up to</th><th>Source</th><th class="num">Accounts</th><th class="num">Total</th><th>Not matched</th><th>By</th></tr>';
    if (!$imps) $html .= '<tr><td colspan="6" class="empty">None yet.</td></tr>';
    foreach ($imps as $i) $html .= '<tr><td>' . fmt_date($i['as_at']) . '</td><td>' . h($i['source']) . '</td><td class="num">' . (int)$i['rows_count'] . '</td><td class="num">' . bmoney((float)$i['total']) . '</td><td>' . ($i['unmatched'] ? '<span class="tag warn">' . h($i['unmatched']) . '</span>' : '<span class="tag ok">all matched</span>') . '</td><td>' . h((string)$i['username']) . '</td></tr>';
    page('Actuals ' . $y['fy'], $html . '</table>');
    break;

// ---------------------------------------------------------------- changes since the AGM
case 'changes':
    require_can('budget.view_all');
    if (!$y) redirect(url('budget'));
    $c = budget_compute((int)$y['id']);
    $byId = array_column($c['lines'], null, 'id');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        if ($y['status'] !== 'adopted') { flash('Changes are for an adopted budget.'); redirect(url('budget', 'changes', ['year' => $y['id']])); }
        $from = (int)($_POST['from_line'] ?? 0); $to = (int)($_POST['to_line'] ?? 0); $amt = round((float)str_replace(',', '.', (string)($_POST['amount'] ?? '0')), 2);
        $why = trim((string)($_POST['reason'] ?? '')); $ref = trim((string)($_POST['decision_ref'] ?? ''));
        $L1 = $from ? ($byId[$from] ?? null) : null; $L2 = $byId[$to] ?? null;
        $err = !$L2 || $amt <= 0 || $why === '' ? 'Please choose the line, the amount and the reason.' : ($from && !$L1 ? 'Unknown line.' : ($from === $to ? 'Choose two different lines.' : ''));
        // who approves: the group's convenor when both lines are in the same group; otherwise (or new money) the CC
        $sameGroup = $L1 && (int)$L1['group_id'] === (int)$L2['group_id'];
        $approval = $sameGroup ? 'group' : 'cc';
        if (!$err && $L1 && $L1['fund_code'] !== $L2['fund_code']) $err = 'Both lines must be in the same fund (money can\'t move between funds this way).';
        if (!$err && $approval === 'group' && !(budget_is_convenor($u, (int)$L2['group_id']) || $manage)) $err = 'Moves within a group are approved by its convenor.';
        if (!$err && $approval === 'cc' && (!$manage || $ref === '')) $err = 'Moves between groups, or extra money, need the CC: the finance team records it with the CC decision (meeting and minutes).';
        if (!$err && $L1 && $amt > $L1['current'] - (float)($L1['actual'] ?? 0) + 0.004) $err = 'That\'s more than is left on "' . $L1['name'] . '" (' . bmoney($L1['current'] - (float)($L1['actual'] ?? 0)) . ').';
        if ($err) { flash($err); redirect(url('budget', 'changes', ['year' => $y['id']])); }
        q("INSERT INTO budget_changes (year_id,from_line_id,to_line_id,amount,reason,approval,decision_ref,approved_by) VALUES (?,?,?,?,?,?,?,?)", [$y['id'], $from ?: null, $to, $amt, mb_substr($why, 0, 200), $approval, $ref ?: null, $u['id']]);
        audit('budget', 'change', 'budget_changes', (int)db()->lastInsertId(), $y['fy'] . ': ' . bmoney($amt) . ($L1 ? ' moved from ' . $L1['name'] : ' added') . ' to ' . $L2['name'] . ' – ' . $why . ' (' . ($approval === 'group' ? 'group convenor' : 'CC: ' . $ref) . ')');
        flash('Recorded. Members hear about it through their focus-group representative at the CC.');
        redirect(url('budget', 'changes', ['year' => $y['id']]));
    }
    $rows = q("SELECT ch.*, us.username FROM budget_changes ch LEFT JOIN users us ON us.id=ch.approved_by WHERE ch.year_id=? ORDER BY ch.created_at DESC", [$y['id']])->fetchAll();
    $html = $yearTabs('changes') . '<p class="lead">Moving budget after the AGM: within a group its convenor approves; between groups – or new money, e.g. from the emergency line – the CC approves (Level 2, 29 Nov 2026). Members are told through their focus-group representatives at the CC.</p>';
    $html .= '<table><tr><th>When</th><th>From</th><th>To</th><th class="num">Amount</th><th>Why</th><th>Approved</th></tr>';
    if (!$rows) $html .= '<tr><td colspan="6" class="empty">No changes since the AGM.</td></tr>';
    foreach ($rows as $r) $html .= '<tr><td>' . fmt_date(substr($r['created_at'], 0, 10)) . '</td><td>' . h($r['from_line_id'] ? ($byId[$r['from_line_id']]['name'] ?? '?') : '(new money)') . '</td><td>' . h($byId[$r['to_line_id']]['name'] ?? '?') . '</td><td class="num">' . bmoney((float)$r['amount']) . '</td><td>' . h($r['reason']) . '</td><td>' . ($r['approval'] === 'group' ? 'group convenor (' . h((string)$r['username']) . ')' : 'CC – ' . h((string)$r['decision_ref'])) . '</td></tr>';
    $html .= '</table>';
    $mayAny = $manage; foreach ($c['groups'] as $gid => $g) if (budget_is_convenor($u, $gid)) $mayAny = true;
    if ($y['status'] === 'adopted' && $mayAny) {
        $opts = fn($withNew) => ($withNew ? '<option value="0">– new money (needs the CC) –</option>' : '') . implode('', array_map(fn($l) => $l['kind'] === 'expense' ? '<option value="' . (int)$l['id'] . '">' . h(($l['parent_name'] ? $l['parent_name'] . ' › ' : '') . $l['group_name'] . ': ' . $l['name']) . ' (left ' . bmoney0($l['current'] - (float)($l['actual'] ?? 0)) . ')</option>' : '', $c['lines']));
        $html .= '<h2>Record a change</h2><form method="post" class="welcome">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><label>From<select name="from_line">' . $opts(true) . '</select></label><label>To<select name="to_line">' . $opts(false) . '</select></label>'
            . '<label>Amount<input type="number" step="1" min="1" name="amount"></label><label>Why<input name="reason" placeholder="e.g. insurance renewal higher than budgeted"></label><label>CC decision <span class="hint">(between groups or new money)</span><input name="decision_ref" placeholder="e.g. CC minutes 12 Sep 2026"></label><p class="save"><button>Record</button></p></form>';
    }
    page('Changes since the AGM ' . $y['fy'], $html);
    break;

// ---------------------------------------------------------------- year settings and waste
case 'settings':
    require_can('budget.manage');
    if (!$y) redirect(url('budget'));
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        if (in_array($y['status'], ['adopted', 'closed'], true) && ($_POST['op'] ?? '') !== 'close') { flash('The year is adopted – its settings are locked.'); redirect(url('budget', 'settings', ['year' => $y['id']])); }
        if (($_POST['op'] ?? '') === 'close') {
            if ($y['status'] !== 'adopted' || $y['end_date'] >= $today) { flash('A year can be closed after it has ended.'); redirect(url('budget', 'settings', ['year' => $y['id']])); }
            q("UPDATE budget_years SET status='closed' WHERE id=?", [$y['id']]); audit('budget', 'close', 'budget_years', (int)$y['id'], $y['fy'] . ' closed'); flash('Closed.'); redirect(url('budget', '', ['year' => $y['id']]));
        }
        if (($_POST['op'] ?? '') === 'extra') {
            $hid = (int)($_POST['household_id'] ?? 0); $amt = (float)($_POST['amount'] ?? 0);
            if ($hid && $amt) { q("INSERT INTO waste_extras (year_id,household_id,amount,note) VALUES (?,?,?,?)", [$y['id'], $hid, $amt, trim((string)($_POST['note'] ?? '')) ?: null]); audit('budget', 'waste_extra', 'waste_extras', (int)db()->lastInsertId(), $y['fy'] . ': extra bins ' . bmoney($amt)); }
            redirect(url('budget', 'settings', ['year' => $y['id']]));
        }
        $new = ['agm_date' => valid_date((string)($_POST['agm_date'] ?? '')) ? $_POST['agm_date'] : null, 'households_date' => valid_date((string)($_POST['households_date'] ?? '')) ? $_POST['households_date'] : $y['start_date'],
                'waste_total' => (float)($_POST['waste_total'] ?? 0), 'waste_na_share' => (float)($_POST['waste_na_share'] ?? 0)];
        q("UPDATE budget_years SET agm_date=?, households_date=?, waste_total=?, waste_na_share=? WHERE id=?", [$new['agm_date'], $new['households_date'], $new['waste_total'], $new['waste_na_share'], $y['id']]);
        audit('budget', 'year_settings', 'budget_years', (int)$y['id'], $y['fy'] . ': year settings changed', array_intersect_key($y, $new), $new);
        flash('Saved.'); redirect(url('budget', 'settings', ['year' => $y['id']]));
    }
    $dis = in_array($y['status'], ['adopted', 'closed'], true) ? ' disabled' : '';
    $html = $yearTabs('settings') . '<form method="post" class="welcome">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><fieldset' . $dis . '>'
        . '<label>AGM date <span class="hint">(always the third week of May; the timetable counts back from it)</span><input type="date" name="agm_date" value="' . h((string)$y['agm_date']) . '"></label>'
        . '<label>Households counted on<input type="date" name="households_date" value="' . h((string)($y['households_date'] ?: $y['start_date'])) . '"></label>'
        . '<label>Council waste bill for the year ($)<input type="number" step="0.01" name="waste_total" value="' . (float)$y['waste_total'] . '"></label>'
        . '<label>The NA\'s own share of it ($) <span class="hint">– base charge and green bin, in the CC budget</span><input type="number" step="0.01" name="waste_na_share" value="' . (float)$y['waste_na_share'] . '"></label>'
        . ($dis ? '' : '<p class="save"><button>Save</button></p>') . '</fieldset></form>';
    $ex = q("SELECT w.*, hh.label FROM waste_extras w JOIN households hh ON hh.id=w.household_id WHERE w.year_id=?", [$y['id']])->fetchAll();
    $html .= '<h2>Extra bins</h2>' . ($ex ? '<table><tr><th>Household</th><th class="num">Amount</th><th>Note</th></tr>' . implode('', array_map(fn($e) => '<tr><td>' . h($e['label']) . '</td><td class="num">' . bmoney((float)$e['amount']) . '</td><td>' . h((string)$e['note']) . '</td></tr>', $ex)) . '</table>' : '<p class="empty">None.</p>');
    if (!$dis) $html .= '<form method="post" class="inline policyform">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><input type="hidden" name="op" value="extra"><select name="household_id">' . implode('', array_map(fn($h) => '<option value="' . (int)$h['id'] . '">House ' . h($h['label']) . '</option>', q("SELECT id, label FROM households ORDER BY CAST(label AS UNSIGNED), label")->fetchAll())) . '</select><input type="number" step="0.01" name="amount" placeholder="$"><input name="note" placeholder="e.g. two extra bins"><button class="small">Add</button></form>';
    if ($y['status'] === 'adopted' && $y['end_date'] < $today) $html .= '<form method="post" style="margin-top:18px">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><input type="hidden" name="op" value="close"><button class="ghost-btn">Close ' . h($y['fy']) . '</button></form>';
    page('Year settings ' . $y['fy'], $html);
    break;

default:
    http_response_code(404);
    page('Not found', '<p class="empty">No such page.</p>');
}
