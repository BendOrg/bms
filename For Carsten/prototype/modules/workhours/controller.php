<?php
// Work hours module.
declare(strict_types=1);
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/../register/model.php';

$u = current_user();
$today = date('Y-m-d');
$cur = wh_period($today);

switch ($a) {

// ---------------------------------------------------------------- my hours
case '':
    $html = '';
    if (can('wh.periods')) $html .= '<p><a class="btn ghost" href="' . h(url('workhours', 'period')) . '">Period overview (finance)</a> ';
    if (can('wh.tasks')) $html .= (can('wh.periods') ? '' : '<p>') . '<a class="btn ghost" href="' . h(url('workhours', 'tasks')) . '">Group task lists</a>';
    if (can('wh.periods') || can('wh.tasks')) $html .= '</p>';
    if (empty($u['person_id'])) {
        $html .= '<p class="empty">Your log-in isn\'t linked to a person, so there are no hours of your own here.</p>';
        page('Work hours', $html); break;
    }
    $me = q("SELECT * FROM people WHERE id=?", [$u['person_id']])->fetch();
    $e = wh_my_expected($me, $cur);
    $d = wh_done((int)$me['id'], $cur);
    $left = max(0, $e['expected'] - $d['counted']);
    $html .= '<div class="welcome wide"><h2>This period: ' . h($cur['label']) . '</h2>'
        . '<p class="big-line"><b>' . fmt_h($d['counted']) . '</b> of ' . fmt_h($e['expected']) . ' hours' . ($d['waiting'] ? ' <span class="tag warn">' . fmt_h($d['waiting']) . ' h waiting for a group\'s yes</span>' : '') . '</p>'
        . progress($d['counted'], $e['expected'], $d['waiting'])
        . '<p class="hint">' . ($left > 0 ? fmt_h($left) . ' hours to go by ' . fmt_date($cur['end']) . '.' : 'All done for this period – thank you!') . ($e['notes'] ? ' ' . h(ucfirst(implode('; ', $e['notes']))) . '.' : '') . '</p>'
        . ($nudge = wh_board_nudge($left - $d['waiting'], $today ?? date('Y-m-d')))
        . '<p><a class="btn" href="' . h(url('workhours', 'record')) . '">Record time</a> ' . ($nudge ? '' : '<a class="btn ghost" href="' . h(url('workhours', 'board')) . '">Job board</a> ') . '<a class="btn ghost" href="' . h(url('workhours', 'printsheet')) . '">Print a paper sheet</a></p></div>';

    $rows = q("SELECT e.*, t.name AS tname, t.status, p.name AS pname, w.first_name wf, w.last_name wl, c.first_name cf, c.last_name cl, ps.ref AS paper_ref
               FROM wh_entries e LEFT JOIN wh_paper_sheets ps ON ps.id=e.paper_sheet_id JOIN tasks t ON t.id=e.task_id JOIN projects p ON p.id=t.project_id JOIN people w ON w.id=e.worker_id JOIN people c ON c.id=e.credit_to_id
               WHERE (e.credit_to_id=? OR e.worker_id=?) AND e.work_date BETWEEN ? AND ? ORDER BY e.work_date DESC", [$me['id'], $me['id'], $cur['start'], $cur['end']])->fetchAll();
    $html .= '<h2>Your hours this period</h2><table><tr><th>Date</th><th>What</th><th class="num">Hours</th><th></th></tr>';
    if (!$rows) $html .= '<tr><td colspan="4" class="empty">Nothing recorded yet this period.</td></tr>';
    foreach ($rows as $r) {
        $who = '';
        if ((int)$r['worker_id'] !== (int)$me['id']) $who = '<span class="hint">done for you by ' . h($r['wf'] . ' ' . $r['wl']) . '</span>';
        elseif ((int)$r['credit_to_id'] !== (int)$me['id']) $who = '<span class="hint">you did this for ' . h($r['cf'] . ' ' . $r['cl']) . ' (counts for them)</span>';
        if ($r['paper_ref']) $who .= ($who ? ' · ' : '<span class="hint">') . 'from paper sheet ' . h($r['paper_ref']) . ($who ? '' : '</span>');
        if ($r['withdrawn_at']) { $html .= '<tr class="past"><td>' . fmt_date($r['work_date']) . '</td><td>' . h($r['pname'] . ': ' . $r['tname']) . '<br><span class="hint">withdrawn: ' . h((string)$r['withdrawn_reason']) . '</span></td><td class="num">' . fmt_h((float)$r['hours']) . '</td><td><span class="tag soft">doesn\'t count</span></td></tr>'; continue; }
        $st = $r['status'] === 'waiting' ? '<span class="tag warn">waiting for the group</span>' : ($r['status'] === 'declined' ? '<span class="tag soft">not agreed</span>' : '');
        $html .= '<tr><td>' . fmt_date($r['work_date']) . '</td><td>' . h($r['pname'] . ': ' . $r['tname']) . ($r['note'] ? '<br><span class="hint">' . h($r['note']) . '</span>' : '') . ($who ? ($r['note'] ? ' · ' : '<br>') . $who : '') . '</td><td class="num">' . fmt_h((float)$r['hours']) . '</td><td>' . $st
            . ((int)$r['entered_by'] === (int)$u['id'] && !$r['paper_sheet_id'] ? ' <form method="post" action="' . h(url('workhours', 'withdraw')) . '" class="inline" onsubmit="return confirm(\'Withdraw this entry? It stays in the history but no longer counts.\')">' . csrf_field() . '<input type="hidden" name="entry_id" value="' . (int)$r['id'] . '"><input type="hidden" name="reason" value="entered by mistake (withdrawn by the person)"><button class="small ghost-btn">Withdraw</button></form>' : '')
            . '</td></tr>';
    }
    page('Work hours', $html . '</table>');
    break;

// ---------------------------------------------------------------- record time
case 'record':
    $onBehalf = can('wh.on_behalf');
    if (empty($u['person_id']) && !$onBehalf) { page('Record time', '<p class="empty">Your log-in isn\'t linked to a person.</p>'); break; }
    $prev = wh_previous_period($cur);
    // Cut-off: hours for the previous period can be entered for this many days after it ends.
    // Not set = the previous period stays open (until it is billed); the current period is always open.
    $cutoffRaw = req_setting('wh.cutoff_days', $today);
    $cutoff = $cutoffRaw === '' ? null : (int)$cutoffRaw;
    $earliest = ($cutoff === null || strtotime($prev['end'] . " +$cutoff days") >= strtotime($today)) ? $prev['start'] : $cur['start'];
    // Paper sheet: lines are entered against a logged sheet; the cut-off counts from the day the sheet was handed in.
    $sheet = null;
    $sheetId = (int)($_POST['sheet_id'] ?? $_GET['sheet'] ?? 0);
    if ($sheetId) {
        if (!$onBehalf) require_can('wh.on_behalf');
        $sheet = q("SELECT * FROM wh_paper_sheets WHERE id=? AND status='to_enter'", [$sheetId])->fetch();
        if (!$sheet) { flash('That sheet is already checked off or doesn\'t exist.'); redirect(url('workhours', 'paper')); }
        $rPrev = wh_previous_period(wh_period($sheet['received_date']));
        $earliest = ($cutoff === null || strtotime($rPrev['end'] . " +$cutoff days") >= strtotime($sheet['received_date'])) ? $rPrev['start'] : wh_period($sheet['received_date'])['start'];
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $worker = $sheet ? (int)$sheet['person_id'] : ($onBehalf && !empty($_POST['worker_id']) ? (int)$_POST['worker_id'] : (int)$u['person_id']);
        $credit = !empty($_POST['credit_other']) && !empty($_POST['credit_to_id']) ? (int)$_POST['credit_to_id'] : $worker;
        $date = (string)($_POST['work_date'] ?? '');
        $hours = (float)str_replace(',', '.', (string)($_POST['hours'] ?? '0'));
        $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null;
        $taskId = (int)($_POST['task_id'] ?? 0);
        $idea = trim((string)($_POST['idea'] ?? ''));
        $err = !$worker ? 'Please choose who did the work.'
            : (!valid_date($date) ? 'Please give the date.'
            : ($date > ($sheet ? $sheet['received_date'] : $today) ? ($sheet ? 'That date is after the sheet was handed in.' : 'Time can only be recorded after the work is done.')
            : ($date < $earliest ? 'That period has closed' . ($cutoff !== null ? ' (hours can be entered up to ' . $cutoff . ' days after a period ends)' : '') . '.'
            : ($hours <= 0 || $hours > 16 ? 'Please give the hours (up to 16 in a day).' : ''))));
        if (!$err && !$taskId && $idea === '') $err = 'Choose a task from a group\'s list, or describe your own idea.';
        if (!$err && $idea !== '' && !(int)($_POST['idea_project'] ?? 0)) $err = 'Choose which group\'s project your idea belongs to.';
        $back = $sheet ? url('workhours', 'record', ['sheet' => $sheet['id']]) : url('workhours', 'record');
        $dupOk = !empty($_POST['dup_ok']);
        if (!$err && $taskId && ($why = wh_double_check($worker, $credit, $date, $taskId, $hours))) {
            $long = (bool)array_filter($why, fn($w) => str_contains($w, 'on one day'));
            if ($long) $err = 'Not saved: ' . implode('; ', $why) . '. Please check the hours.';
            elseif (!$dupOk) $err = 'Not saved yet – possible double entry: ' . implode('; ', $why) . (str_ends_with(end($why), '?') ? '' : '.') . ' If it really is separate work, tick "I\'ve checked: not a double-up" and save again.';
        }
        if ($err) { flash($err); redirect($back); }
        if ($idea !== '') {
            q("INSERT INTO tasks (project_id,name,description,status,own_idea,proposed_by) VALUES (?,?,?,?,?,?)", [(int)$_POST['idea_project'], mb_substr($idea, 0, 160), 'Own idea', 'waiting', 1, $worker]);
            $taskId = (int)db()->lastInsertId();
            audit('workhours', 'idea', 'tasks', $taskId, 'Own idea proposed: ' . $idea);
        } elseif (!q("SELECT COUNT(*) FROM tasks WHERE id=? AND board=0 AND (status='listed' OR (status='waiting' AND proposed_by=?))", [$taskId, $worker])->fetchColumn()) {
            flash('That task isn\'t on a group\'s list.'); redirect(url('workhours', 'record'));
        }
        $countIn = null;
        $move = $_POST['count_in'] ?? 'same';
        if ($move !== 'same') {
            $wp = wh_period($date);
            if (!wh_carry_allowed($credit, $wp)) { flash('Moving hours to another period isn\'t allowed for this person under the current policy.'); redirect(url('workhours', 'record')); }
            $target = $move === 'next' ? wh_next_period($wp) : wh_previous_period($wp);
            if ($move === 'previous' && $target['start'] < wh_period($earliest)['start']) { flash('The previous period has already closed.'); redirect(url('workhours', 'record')); }
            $countIn = $target['start'];
        }
        q("INSERT INTO wh_entries (worker_id,credit_to_id,task_id,work_date,hours,note,entered_by,count_in_period,paper_sheet_id,dup_ok_by) VALUES (?,?,?,?,?,?,?,?,?,?)", [$worker, $credit, $taskId, $date, $hours, $note, $u['id'], $countIn, $sheet ? (int)$sheet['id'] : null, ($dupOk && !empty($why)) ? $u['id'] : null]);
        $eid = (int)db()->lastInsertId();
        audit('workhours', 'record', 'wh_entries', $eid, person_name($worker) . ' recorded ' . fmt_h($hours) . ' h on ' . fmt_date($date) . ($credit !== $worker ? ' for ' . person_name($credit) : '') . ($countIn ? ' (counted in the period from ' . fmt_date($countIn) . ')' : '') . ((int)($u['person_id'] ?? 0) !== $worker ? ' (entered by ' . $u['username'] . ')' : '') . ($sheet ? ' from paper sheet ' . $sheet['ref'] : '') . (($dupOk && !empty($why)) ? ' – confirmed not a double-up' : ''));
        if ($sheet) { flash(fmt_h($hours) . ' h entered from sheet ' . $sheet['ref'] . '. Next line, or check the sheet off when it\'s all in.'); redirect(url('workhours', 'record', ['sheet' => $sheet['id']])); }
        flash('Thank you! ' . fmt_h($hours) . ' hours recorded' . ($idea !== '' ? '. Your idea is with the group – the hours count once they say yes.' : '.'));
        redirect(url('workhours', ($onBehalf && $worker !== (int)($u['person_id'] ?? 0)) ? 'record' : ''));
    }

    $people = q("SELECT p.id, p.first_name, p.last_name FROM people p WHERE p.carer_person_id IS NULL ORDER BY p.last_name, p.first_name")->fetchAll();
    $pOpts = fn($sel) => implode('', array_map(fn($p) => '<option value="' . (int)$p['id'] . '"' . ((int)$p['id'] === $sel ? ' selected' : '') . '>' . h($p['last_name'] . ', ' . $p['first_name']) . '</option>', $people));
    $projOpts = '';
    foreach (q("SELECT p.id, p.name, g.name AS g FROM projects p JOIN groups_tree g ON g.id=p.group_id WHERE p.status='active' ORDER BY g.name, p.name")->fetchAll() as $pr) $projOpts .= '<option value="' . (int)$pr['id'] . '">' . h($pr['g'] . ': ' . $pr['name']) . '</option>';

    $html = '';
    if ($sheet) {
        $done = (float)q("SELECT COALESCE(SUM(hours),0) FROM wh_entries WHERE withdrawn_at IS NULL AND paper_sheet_id=?", [$sheet['id']])->fetchColumn();
        $html .= '<div class="flash paper"><b>Paper sheet ' . h($sheet['ref']) . '</b> – ' . h(person_name((int)$sheet['person_id'])) . ', handed in ' . fmt_date($sheet['received_date']) . '. Entered so far: <b>' . fmt_h($done) . ' h</b>' . ($sheet['hours_on_sheet'] !== null ? ' of ' . fmt_h((float)$sheet['hours_on_sheet']) . ' h on the sheet' : '') . '. <a href="' . h(url('workhours', 'sheet', ['id' => $sheet['id']])) . '">Back to the sheet</a></div>';
    }
    $html .= '<form method="post" class="welcome">' . csrf_field() . ($sheet ? '<input type="hidden" name="sheet_id" value="' . (int)$sheet['id'] . '">' : '');
    if ($onBehalf && !$sheet) $html .= '<label>Who did the work <span class="hint">(e.g. from a paper sheet)</span><select name="worker_id"><option value="">– me –</option>' . $pOpts(0) . '</select></label>';
    $html .= '<label>When<input type="date" name="work_date" value="' . $today . '" min="' . $earliest . '" max="' . $today . '"></label>'
        . '<label>What<select name="task_id"><option value="">– choose a task –</option>' . task_options(null, true, $sheet ? (int)$sheet['person_id'] : (int)($u['person_id'] ?? 0)) . '</select></label>'
        . '<details><summary>Not on the list? Your own idea</summary><label>What you did<input name="idea" placeholder="e.g. planted a tree near the dam"></label><label>Which group\'s project<select name="idea_project"><option value="">– choose –</option>' . $projOpts . '</select></label>'
        . '<p class="hint">The group decides whether it counts. Your hours show as "waiting" until they say yes.</p></details>'
        . '<label>Hours<input type="number" name="hours" step="0.25" min="0.25" max="16" value="2"></label>'
        . '<label>Note (optional)<input name="note" placeholder="e.g. with the working bee"></label>'
        . '<label class="check"><input type="checkbox" name="dup_ok" value="1"> I\'ve checked: not a double-up <span class="hint">(only tick this after a warning, if it really is separate work)</span></label>'
        . (($onBehalf || ($u['person_id'] && wh_carry_allowed((int)$u['person_id'], $cur))) ? '<label>Count these hours in<select name="count_in"><option value="same">the period they were worked in</option><option value="next">the next period</option><option value="previous">the previous period</option></select><span class="hint">Allowed for: ' . h(['none' => 'nobody', 'vacant_nonresident' => 'non-resident owners of vacant lots', 'everyone' => 'everyone'][req_setting('wh.carry_over', $today)] ?? '?') . ' (Work Contributions Policy, a policy setting).</span></label>' : '')
        . '<label class="check"><input type="checkbox" name="credit_other" value="1" onchange="document.getElementById(\'cto\').classList.toggle(\'hidden\',!this.checked)"> These hours count for someone else</label>'
        . '<label id="cto" class="hidden">Who they count for<select name="credit_to_id"><option value="">– choose –</option>' . $pOpts(0) . '</select></label>'
        . '<p class="save"><button>Save</button></p></form>';
    if ($onBehalf && !$sheet) $html = '<p><a class="btn ghost" href="' . h(url('workhours', 'paper')) . '">Paper sheets</a> <span class="hint">– enter a handed-in sheet through its log, so nothing is missed or entered twice.</span></p>' . $html;
    page($sheet ? 'Enter a paper sheet' : 'Record time', $html);
    break;

// ---------------------------------------------------------------- group task lists
case 'tasks':
    require_can('wh.tasks');
    $approver = req_setting('wh.task_approver', $today);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $op = $_POST['op'] ?? '';
        if ($op === 'decide') {
            $tid = (int)$_POST['task_id']; $yes = ($_POST['answer'] ?? '') === 'yes';
            $t = q("SELECT t.*, p.group_id FROM tasks t JOIN projects p ON p.id=t.project_id WHERE t.id=? AND t.status='waiting' AND t.board=0", [$tid])->fetch();
            if (!$t) { flash('That idea has already been decided.'); redirect(url('workhours', 'tasks')); }
            [$ok, $why] = wh_may_decide($u, (int)$t['group_id'], $approver, $t['proposed_by'] ? (int)$t['proposed_by'] : null);
            if (!$ok) { flash($why); redirect(url('workhours', 'tasks')); }
            $note = trim((string)($_POST['note'] ?? '')) ?: null;
            $meeting = trim((string)($_POST['meeting_ref'] ?? ''));
            if ($approver === 'meeting' && $meeting === '') { flash('Please give the meeting (date or minutes) where the group decided.'); redirect(url('workhours', 'tasks')); }
            if ($yes && $approver === 'two_members' && !$t['first_yes_by']) {
                q("UPDATE tasks SET first_yes_by=? WHERE id=?", [$u['id'], $tid]);
                audit('workhours', 'idea_first_yes', 'tasks', $tid, 'First yes for own idea: ' . $t['name']);
                flash('Thank you – one more group member needs to say yes.');
                redirect(url('workhours', 'tasks'));
            }
            if ($yes && $approver === 'two_members' && (int)$t['first_yes_by'] === (int)$u['id']) { flash('You already said yes – a second member is needed.'); redirect(url('workhours', 'tasks')); }
            q("UPDATE tasks SET status=?, decided_by=?, decided_at=NOW(), decision_note=?, meeting_ref=? WHERE id=? AND status='waiting'", [$yes ? 'listed' : 'declined', $u['id'], $note, $meeting ?: null, $tid]);
            audit('workhours', $yes ? 'idea_yes' : 'idea_no', 'tasks', $tid, ($yes ? 'Own idea agreed: ' : 'Own idea not agreed: ') . $t['name'] . ($meeting ? ' (meeting: ' . $meeting . ')' : ''));
            flash($yes ? 'Agreed – the hours now count, and the task is on the list.' : 'Noted. The person sees that it wasn\'t agreed.');
        } elseif ($op === 'add') {
            $name = trim((string)($_POST['name'] ?? ''));
            $gid = (int)q("SELECT group_id FROM projects WHERE id=?", [(int)$_POST['project_id']])->fetchColumn();
            [$ok, $why] = wh_may_decide($u, $gid, $approver);
            if (!$ok) { flash(str_replace('decide', 'add tasks', $why)); redirect(url('workhours', 'tasks')); }
            if ($name !== '') {
                q("INSERT INTO tasks (project_id,name,description,status) VALUES (?,?,?,?)", [(int)$_POST['project_id'], mb_substr($name, 0, 160), trim((string)($_POST['description'] ?? '')) ?: null, 'listed']);
                audit('workhours', 'task_add', 'tasks', (int)db()->lastInsertId(), 'Task added: ' . $name);
                flash('Task added.');
            }
        } elseif ($op === 'project_add') {
            $gid = (int)($_POST['group_id'] ?? 0); $name = trim((string)($_POST['name'] ?? ''));
            [$ok, $why] = wh_may_decide($u, $gid, $approver);
            if (!$ok) { flash(str_replace('decide', 'add projects', $why)); redirect(url('workhours', 'tasks')); }
            if ($name === '') { flash('Please give the project a name.'); redirect(url('workhours', 'tasks')); }
            if (q("SELECT COUNT(*) FROM projects WHERE group_id=? AND name=? AND status='active'", [$gid, $name])->fetchColumn()) { flash('This group already has a project with that name.'); redirect(url('workhours', 'tasks')); }
            $code = trim((string)($_POST['budget_line_code'] ?? '')) ?: null;
            q("INSERT INTO projects (group_id,name,budget_line_code) VALUES (?,?,?)", [$gid, mb_substr($name, 0, 120), $code]);
            audit('workhours', 'project_add', 'projects', (int)db()->lastInsertId(), 'Project added: ' . $name . ' (' . q("SELECT name FROM groups_tree WHERE id=?", [$gid])->fetchColumn() . ')' . ($code ? ', budget line ' . $code : ''));
            flash('Project added – now add its tasks.');
        } elseif ($op === 'project_done') {
            $pr = q("SELECT * FROM projects WHERE id=?", [(int)($_POST['project_id'] ?? 0)])->fetch();
            [$ok, $why] = $pr ? wh_may_decide($u, (int)$pr['group_id'], $approver) : [false, 'No such project.'];
            if (!$ok) { flash($why); redirect(url('workhours', 'tasks')); }
            q("UPDATE projects SET status='completed' WHERE id=?", [$pr['id']]);
            audit('workhours', 'project_done', 'projects', (int)$pr['id'], 'Project completed: ' . $pr['name'] . ' (hours already recorded still count)');
            flash('Project marked completed. Its hours still count; it no longer appears in the lists.');
        } elseif ($op === 'convenor' && can('register.edit')) {
            $gid = (int)$_POST['group_id']; $pid = (int)$_POST['person_id'];
            q("UPDATE person_groups SET group_role='member' WHERE group_id=? AND group_role='convenor'", [$gid]);
            if ($pid) q("INSERT INTO person_groups (person_id,group_id,group_role) VALUES (?,?,'convenor') ON DUPLICATE KEY UPDATE group_role='convenor'", [$pid, $gid]);
            audit('workhours', 'convenor', 'groups_tree', $gid, 'Convenor set: ' . ($pid ? person_name($pid) : 'none') . ' for ' . q("SELECT name FROM groups_tree WHERE id=?", [$gid])->fetchColumn());
            flash('Convenor saved.');
        } elseif ($op === 'close') {
            $gid = (int)q("SELECT p.group_id FROM tasks t JOIN projects p ON p.id=t.project_id WHERE t.id=?", [(int)$_POST['task_id']])->fetchColumn();
            [$ok, $why] = wh_may_decide($u, $gid, $approver);
            if (!$ok) { flash(str_replace('decide', 'close tasks', $why)); redirect(url('workhours', 'tasks')); }
            q("UPDATE tasks SET status='closed' WHERE id=?", [(int)$_POST['task_id']]);
            audit('workhours', 'task_close', 'tasks', (int)$_POST['task_id'], 'Task closed');
            flash('Task closed. Hours already recorded still count.');
        }
        redirect(url('workhours', 'tasks'));
    }
    $labels = ['convenor' => 'the group convenor', 'two_members' => 'any two group members', 'meeting' => 'the group at its meeting'];
    $html = '<p class="lead">Work counts when a focus group or the CC agrees it\'s needed (Work Contributions Policy). Each group keeps its own task list. Who adds tasks and says yes to own ideas: <b>' . h($labels[$approver] ?? $approver) . '</b> <span class="hint">(a policy setting – for the finance team to decide)</span>.</p>';
    $waiting = q("SELECT t.*, p.group_id, p.name AS pname, g.name AS gname, pp.first_name, pp.last_name, (SELECT COALESCE(SUM(hours),0) FROM wh_entries WHERE withdrawn_at IS NULL AND task_id=t.id) AS h FROM tasks t JOIN projects p ON p.id=t.project_id JOIN groups_tree g ON g.id=p.group_id LEFT JOIN people pp ON pp.id=t.proposed_by WHERE t.status='waiting' AND t.board=0 ORDER BY t.id")->fetchAll();
    $html .= '<h2>Own ideas waiting for a yes</h2>';
    if (!$waiting) $html .= '<p class="empty">Nothing waiting.</p>';
    foreach ($waiting as $t) {
        $html .= '<div class="idea"><p><b>' . h($t['name']) . '</b> · ' . h($t['gname'] . ': ' . $t['pname']) . '<br><span class="hint">Proposed by ' . h($t['first_name'] . ' ' . $t['last_name']) . ', ' . fmt_h((float)$t['h']) . ' h recorded</span></p>'
            . ($t['first_yes_by'] ? '<p class="hint">One yes so far – needs a second member.</p>' : '');
        [$ok, $why] = wh_may_decide($u, (int)$t['group_id'], $approver, $t['proposed_by'] ? (int)$t['proposed_by'] : null);
        $html .= $ok ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="decide"><input type="hidden" name="task_id" value="' . (int)$t['id'] . '">' . ($approver === 'meeting' ? '<input name="meeting_ref" placeholder="Meeting, e.g. 14 Jan 2027 minutes">' : '') . '<input name="note" placeholder="Note (optional), e.g. please plant in the marked strip"><button name="answer" value="yes" class="small">Yes, it counts</button><button name="answer" value="no" class="small ghost-btn">No</button></form></div>'
            : '<p class="hint">' . h($why) . '</p></div>';
    }
    $html .= '<p><a class="btn" href="' . h(url('workhours', 'board')) . '">Job board</a> <span class="hint">– stand-alone jobs anyone can take on</span></p>';
    foreach (q("SELECT g.id, COALESCE(CONCAT(pg.name, ' › ', g.name), g.name) AS gname FROM groups_tree g LEFT JOIN groups_tree pg ON pg.id=g.parent_id WHERE g.active=1 ORDER BY gname")->fetchAll() as $g) {
        $projs = q("SELECT * FROM projects WHERE group_id=? AND status='active' ORDER BY name", [$g['id']])->fetchAll();
        [$mayEditG] = wh_may_decide($u, (int)$g['id'], $approver);
        if (!$projs && !$mayEditG) continue;
        $conv = q("SELECT p.id, p.first_name, p.last_name FROM person_groups pg JOIN people p ON p.id=pg.person_id WHERE pg.group_id=? AND pg.group_role='convenor'", [$g['id']])->fetch();
        [$mayEdit] = wh_may_decide($u, (int)$g['id'], $approver);
        $html .= '<h2>' . h($g['gname']) . ' <span class="hint">· convenor: ' . ($conv ? h($conv['first_name'] . ' ' . $conv['last_name']) : 'none yet') . '</span></h2>';
        if (can('register.edit')) {
            $mem = q("SELECT p.id, p.first_name, p.last_name FROM people p WHERE p.carer_person_id IS NULL ORDER BY p.last_name, p.first_name")->fetchAll();
            $html .= '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="convenor"><input type="hidden" name="group_id" value="' . (int)$g['id'] . '"><select name="person_id"><option value="0">– no convenor –</option>' . implode('', array_map(fn($m) => '<option value="' . (int)$m['id'] . '"' . ($conv && (int)$conv['id'] === (int)$m['id'] ? ' selected' : '') . '>' . h($m['last_name'] . ', ' . $m['first_name']) . '</option>', $mem)) . '</select><button class="small ghost-btn">Set convenor</button></form>';
        }
        foreach ($projs as $pr) {
            $bl = $pr['budget_line_code'] && module_on('budget') ? q("SELECT l.name FROM budget_lines l JOIN budget_years y ON y.id=l.year_id WHERE l.line_code=? AND y.start_date<=? ORDER BY y.start_date DESC LIMIT 1", [$pr['budget_line_code'], $today])->fetchColumn() : null;
            $html .= '<table class="tasks"><tr><th>' . h($pr['name']) . ($bl ? ' <span class="hint">· budget line: ' . h($bl) . '</span>' : '') . '</th><th class="num">Hours this period</th><th>' . ($mayEdit ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="project_done"><input type="hidden" name="project_id" value="' . (int)$pr['id'] . '"><button class="small ghost-btn" title="Hours already recorded still count">Project completed</button></form>' : '') . '</th></tr>';
            foreach (q("SELECT t.*, (SELECT COALESCE(SUM(hours),0) FROM wh_entries WHERE withdrawn_at IS NULL AND task_id=t.id AND work_date BETWEEN ? AND ?) AS h FROM tasks t WHERE project_id=? AND status IN ('listed','declined') ORDER BY status, name", [$cur['start'], $cur['end'], $pr['id']])->fetchAll() as $t) {
                $html .= '<tr' . ($t['status'] === 'declined' ? ' class="past"' : '') . '><td>' . h($t['name']) . ($t['description'] ? '<br><span class="hint">' . h($t['description']) . '</span>' : '') . ($t['status'] === 'declined' ? ' <span class="tag soft">not agreed</span>' : '') . '</td><td class="num">' . fmt_h((float)$t['h']) . '</td><td>'
                    . ($t['status'] === 'listed' && $mayEdit ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="close"><input type="hidden" name="task_id" value="' . (int)$t['id'] . '"><button class="small ghost-btn">Close</button></form>' : '') . '</td></tr>';
            }
            if ($mayEdit) $html .= '<tr><td colspan="3"><form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="add"><input type="hidden" name="project_id" value="' . (int)$pr['id'] . '"><input name="name" placeholder="New task"><input name="description" placeholder="Scope, e.g. which area"><button class="small">Add</button></form></td></tr>';
            $html .= '</table>';
        }
        if ($mayEditG) {
            $lines = module_on('budget') ? q("SELECT l.line_code, l.name FROM budget_lines l JOIN budget_years y ON y.id=l.year_id WHERE l.group_id=? AND y.start_date<=? AND y.end_date>=? ORDER BY l.name", [$g['id'], $today, $today])->fetchAll() : [];
            $html .= '<form method="post" class="inline policyform newproject">' . csrf_field() . '<input type="hidden" name="op" value="project_add"><input type="hidden" name="group_id" value="' . (int)$g['id'] . '"><input name="name" placeholder="New project, e.g. Bench repairs" size="28">'
                . ($lines ? '<select name="budget_line_code"><option value="">– budget line (optional) –</option>' . implode('', array_map(fn($l) => '<option value="' . h($l['line_code']) . '">' . h($l['name']) . '</option>', $lines)) . '</select>' : '')
                . '<button class="small">Add project</button></form>';
        }
    }
    page('Group task lists', $html);
    break;



// ---------------------------------------------------------------- job board
case 'board':
    require __DIR__ . '/board.php';
    break;

// ---------------------------------------------------------------- withdraw an entry (never deleted)
case 'withdraw':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect(url('workhours'));
    check_csrf();
    $e = q("SELECT * FROM wh_entries WHERE id=? AND withdrawn_at IS NULL", [(int)($_POST['entry_id'] ?? 0)])->fetch();
    $reason = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 160);
    $own = $e && (int)$e['entered_by'] === (int)$u['id'] && !$e['paper_sheet_id'] && $e['work_date'] >= wh_previous_period($cur)['start'];
    if (!$e || (!$own && !can('wh.on_behalf'))) { flash('That entry can\'t be withdrawn here – ask the Secretary or the treasurer.'); redirect(url('workhours')); }
    if ($reason === '') { flash('Please give a reason, e.g. "entered twice".'); redirect($_SERVER['HTTP_REFERER'] ?? url('workhours')); }
    q("UPDATE wh_entries SET withdrawn_at=NOW(), withdrawn_by=?, withdrawn_reason=? WHERE id=?", [$u['id'], $reason, $e['id']]);
    audit('workhours', 'withdraw', 'wh_entries', (int)$e['id'], 'Entry withdrawn (' . fmt_h((float)$e['hours']) . ' h on ' . fmt_date($e['work_date']) . ' for ' . person_name((int)$e['credit_to_id']) . '): ' . $reason);
    flash('Withdrawn – it stays in the history but no longer counts.');
    redirect(can('wh.on_behalf') && !$own ? url('workhours', 'doubles', ['p' => wh_period($e['work_date'])['start']]) : url('workhours'));
    break;

// ---------------------------------------------------------------- possible double entries (review before billing)
case 'doubles':
    require_can('wh.on_behalf');
    $start = (string)($_GET['p'] ?? $_POST['p'] ?? $cur['start']);
    $p = valid_date($start) ? wh_period($start) : $cur;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['op'] ?? '') === 'ok') {
        check_csrf();
        $ids = array_map('intval', explode(',', (string)($_POST['ids'] ?? '')));
        foreach ($ids as $id) q("UPDATE wh_entries SET dup_reviewed_by=? WHERE id=?", [$u['id'], $id]);
        audit('workhours', 'dup_ok', 'wh_entries', null, 'Confirmed not double entries: ' . implode(', ', $ids));
        flash('Marked as separate work.');
        redirect(url('workhours', 'doubles', ['p' => $p['start']]));
    }
    $d = wh_period_doubles($p);
    $html = '<p class="lead">Entries that look like the same work recorded twice – same day, same task, counting for the same person – whether entered online, on paper or on someone\'s behalf. Please look at these before the period is billed. Withdraw the wrong one (it stays in the history), or confirm they\'re separate work.</p>'
        . '<p><a class="btn ghost" href="' . h(url('workhours', 'period', ['p' => $p['start']])) . '">Back to the period overview</a></p>';
    if (!$d['groups'] && !$d['long_days']) $html .= '<p class="empty">No possible double entries in ' . h($p['label']) . '.</p>';
    foreach ($d['groups'] as $g) {
        $k = $g['key']; $first = $g['entries'][0];
        $html .= '<div class="idea"><p><b>' . h(person_name((int)$k['credit_to_id'])) . '</b> · ' . fmt_date($k['work_date']) . ' · ' . h($first['tname']) . '</p><table><tr><th>Done by</th><th class="num">Hours</th><th>How</th><th>Entered by</th><th></th></tr>';
        foreach ($g['entries'] as $e) {
            $html .= '<tr><td>' . h($e['wf'] . ' ' . $e['wl']) . '</td><td class="num">' . fmt_h((float)$e['hours']) . '</td><td>' . ($e['ref'] ? 'paper sheet ' . h($e['ref']) : 'online') . ($e['dup_ok_by'] ? ' <span class="tag warn">ticked "not a double-up" when entering</span>' : '') . '</td><td>' . h((string)$e['username']) . '</td><td>'
                . '<form method="post" action="' . h(url('workhours', 'withdraw')) . '" class="inline">' . csrf_field() . '<input type="hidden" name="entry_id" value="' . (int)$e['id'] . '"><input name="reason" value="entered twice" size="14"><button class="small ghost-btn">Withdraw</button></form></td></tr>';
        }
        $html .= '</table><form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="ok"><input type="hidden" name="p" value="' . h($p['start']) . '"><input type="hidden" name="ids" value="' . h(implode(',', array_column($g['entries'], 'id'))) . '"><button class="small">They\'re separate work – keep all</button></form></div>';
    }
    if ($d['long_days']) {
        $html .= '<h2>More than 16 hours on one day</h2><table><tr><th>Who</th><th>Day</th><th class="num">Hours</th></tr>';
        foreach ($d['long_days'] as $l) $html .= '<tr><td>' . h(person_name((int)$l['worker_id'])) . '</td><td>' . fmt_date($l['work_date']) . '</td><td class="num">' . fmt_h((float)$l['h']) . '</td></tr>';
        $html .= '</table>';
    }
    page('Possible double entries · ' . $p['label'], $html);
    break;

// ---------------------------------------------------------------- paper sheets (log, enter, check off)
case 'paper':
    require_can('wh.on_behalf');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $pid = (int)($_POST['person_id'] ?? 0); $rd = (string)($_POST['received_date'] ?? '');
        $tot = trim((string)($_POST['hours_on_sheet'] ?? ''));
        if (!$pid || !valid_date($rd) || $rd > $today) { flash('Please choose whose sheet it is and the day it was handed in.'); redirect(url('workhours', 'paper')); }
        $y = substr($rd, 0, 4);
        $n = 1 + (int)q("SELECT COUNT(*) FROM wh_paper_sheets WHERE ref LIKE ?", ["P-$y-%"])->fetchColumn();
        $ref = sprintf('P-%s-%03d', $y, $n);
        $scan = null;
        if (!empty($_FILES['scan']['tmp_name']) && is_uploaded_file($_FILES['scan']['tmp_name']) && $_FILES['scan']['size'] <= 8 * 1024 * 1024) {
            $mime = mime_content_type($_FILES['scan']['tmp_name']);
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'][$mime] ?? null;
            if ($ext) { $scan = 'sheet_' . $ref . '_' . bin2hex(random_bytes(4)) . '.' . $ext; move_uploaded_file($_FILES['scan']['tmp_name'], __DIR__ . '/../../storage/photos/' . $scan); }
        }
        q("INSERT INTO wh_paper_sheets (ref,person_id,received_date,received_by,hours_on_sheet,scan,note) VALUES (?,?,?,?,?,?,?)", [$ref, $pid, $rd, $u['id'], $tot === '' ? null : (float)str_replace(',', '.', $tot), $scan, trim((string)($_POST['note'] ?? '')) ?: null]);
        $sid = (int)db()->lastInsertId();
        audit('workhours', 'paper_in', 'wh_paper_sheets', $sid, "Paper sheet $ref logged for " . person_name($pid) . ', handed in ' . fmt_date($rd));
        flash("Logged as $ref – please write $ref on the sheet. Now enter its lines.");
        redirect(url('workhours', 'record', ['sheet' => $sid]));
    }
    $people = q("SELECT id, first_name, last_name FROM people WHERE carer_person_id IS NULL ORDER BY last_name, first_name")->fetchAll();
    $html = '<p class="lead">Every paper sheet handed in gets a number (write it on the sheet), its lines are entered against it, and someone checks it off when the total matches. So nothing is missed, nothing is entered twice, and every paper hour can be traced back to its sheet.</p>'
        . '<p><a class="btn ghost" href="' . h(url('workhours', 'printsheet')) . '">Print blank sheets</a> <a class="btn ghost" href="' . h(url('workhours', 'doubles')) . '">Possible double entries</a></p>'
        . '<h2>Log a sheet that was handed in</h2><form method="post" enctype="multipart/form-data" class="welcome">' . csrf_field()
        . '<label>Whose sheet<select name="person_id"><option value="">– choose –</option>' . implode('', array_map(fn($p) => '<option value="' . (int)$p['id'] . '">' . h($p['last_name'] . ', ' . $p['first_name']) . '</option>', $people)) . '</select></label>'
        . '<label>Handed in on <span class="hint">(this counts for the cut-off, not the day it\'s typed in)</span><input type="date" name="received_date" value="' . $today . '" max="' . $today . '"></label>'
        . '<label>Total hours written on the sheet <span class="hint">(optional – to check against)</span><input type="number" name="hours_on_sheet" step="0.25" min="0"></label>'
        . '<label>Photo or scan of the sheet <span class="hint">(optional)</span><input type="file" name="scan" accept="image/*,application/pdf"></label>'
        . '<label>Note (optional)<input name="note" placeholder="e.g. left in the treasurer\'s letterbox"></label><p class="save"><button>Log the sheet and enter its lines</button></p></form>';
    $sheets = q("SELECT s.*, p.first_name, p.last_name, (SELECT COALESCE(SUM(hours),0) FROM wh_entries WHERE withdrawn_at IS NULL AND paper_sheet_id=s.id) AS entered, (SELECT COUNT(*) FROM wh_entries WHERE withdrawn_at IS NULL AND paper_sheet_id=s.id) AS line_count
                 FROM wh_paper_sheets s JOIN people p ON p.id=s.person_id ORDER BY s.status='entered', s.received_date DESC, s.id DESC LIMIT 100")->fetchAll();
    $html .= '<h2>Sheets</h2><table><tr><th>Sheet</th><th>Whose</th><th>Handed in</th><th class="num">On the sheet</th><th class="num">Entered</th><th>Status</th><th></th></tr>';
    if (!$sheets) $html .= '<tr><td colspan="7" class="empty">No paper sheets yet.</td></tr>';
    foreach ($sheets as $sh) {
        $html .= '<tr><td>' . h($sh['ref']) . '</td><td>' . h($sh['first_name'] . ' ' . $sh['last_name']) . '</td><td>' . fmt_date($sh['received_date']) . '</td><td class="num">' . ($sh['hours_on_sheet'] !== null ? fmt_h((float)$sh['hours_on_sheet']) : '–') . '</td><td class="num">' . fmt_h((float)$sh['entered']) . ' (' . (int)$sh['line_count'] . ' lines)</td><td>'
            . ($sh['status'] === 'entered' ? '<span class="tag ok">checked off</span>' : '<span class="tag warn">to enter</span>') . '</td><td><a class="btn small ghost" href="' . h(url('workhours', 'sheet', ['id' => $sh['id']])) . '">Open</a></td></tr>';
    }
    page('Paper sheets', $html . '</table>');
    break;

case 'sheet':
    require_can('wh.on_behalf');
    $sh = q("SELECT s.*, p.first_name, p.last_name FROM wh_paper_sheets s JOIN people p ON p.id=s.person_id WHERE s.id=?", [(int)($_GET['id'] ?? $_POST['id'] ?? 0)])->fetch();
    if (!$sh) { page('Not found', '<p class="empty">No such sheet.</p>'); break; }
    $lines = q("SELECT e.*, t.name AS tname, pr.name AS pname, c.first_name cf, c.last_name cl, us.username FROM wh_entries e JOIN tasks t ON t.id=e.task_id JOIN projects pr ON pr.id=t.project_id JOIN people c ON c.id=e.credit_to_id LEFT JOIN users us ON us.id=e.entered_by WHERE e.paper_sheet_id=? ORDER BY e.work_date", [$sh['id']])->fetchAll();
    $entered = array_sum(array_map(fn($l) => $l['withdrawn_at'] ? 0 : (float)$l['hours'], $lines));
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $mismatch = $sh['hours_on_sheet'] !== null && abs($entered - (float)$sh['hours_on_sheet']) > 0.001;
        $why = trim((string)($_POST['why'] ?? ''));
        if ($mismatch && $why === '') { flash('The entered total (' . fmt_h($entered) . ' h) differs from the sheet (' . fmt_h((float)$sh['hours_on_sheet']) . ' h). Please say why, e.g. "a line was crossed out".'); redirect(url('workhours', 'sheet', ['id' => $sh['id']])); }
        q("UPDATE wh_paper_sheets SET status='entered', checked_by=?, checked_at=NOW(), note=CONCAT_WS(' · ', note, ?) WHERE id=? AND status='to_enter'", [$u['id'], $why ?: null, $sh['id']]);
        audit('workhours', 'paper_done', 'wh_paper_sheets', (int)$sh['id'], 'Paper sheet ' . $sh['ref'] . ' checked off: ' . count($lines) . ' lines, ' . fmt_h($entered) . ' h' . ($why ? " ($why)" : ''));
        flash('Sheet ' . $sh['ref'] . ' checked off. Keep the paper with the treasury records.');
        redirect(url('workhours', 'paper'));
    }
    $html = '<div class="welcome wide"><p><b>' . h($sh['ref']) . '</b> · ' . h($sh['first_name'] . ' ' . $sh['last_name']) . ' · handed in ' . fmt_date($sh['received_date']) . ' (logged by ' . h((string)q("SELECT username FROM users WHERE id=?", [$sh['received_by']])->fetchColumn()) . ')'
        . ($sh['scan'] ? ' · scan kept' : '') . ($sh['note'] ? '<br><span class="hint">' . h($sh['note']) . '</span>' : '') . '</p>'
        . '<p class="big-line">Entered: <b>' . fmt_h($entered) . ' h</b>' . ($sh['hours_on_sheet'] !== null ? ' of ' . fmt_h((float)$sh['hours_on_sheet']) . ' h on the sheet' : '') . '</p></div>';
    $html .= '<table><tr><th>Date</th><th>Task</th><th>Counts for</th><th class="num">Hours</th><th>Entered by</th></tr>';
    if (!$lines) $html .= '<tr><td colspan="5" class="empty">No lines entered yet.</td></tr>';
    foreach ($lines as $l) $html .= '<tr' . ($l['withdrawn_at'] ? ' class="past"' : '') . '><td>' . fmt_date($l['work_date']) . '</td><td>' . h($l['pname'] . ': ' . $l['tname']) . ($l['note'] ? '<br><span class="hint">' . h($l['note']) . '</span>' : '') . '</td><td>' . h($l['cf'] . ' ' . $l['cl']) . '</td><td class="num">' . fmt_h((float)$l['hours']) . ($l['withdrawn_at'] ? ' <span class="tag soft">withdrawn</span>' : '') . '</td><td>' . h((string)$l['username']) . '</td></tr>';
    $html .= '</table>';
    if ($sh['status'] === 'to_enter') {
        $html .= '<p><a class="btn" href="' . h(url('workhours', 'record', ['sheet' => $sh['id']])) . '">Enter a line</a></p>'
            . '<form method="post" class="welcome">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$sh['id'] . '"><h2>All lines in?</h2>'
            . '<label>If the total differs from the sheet, why <span class="hint">(e.g. a line crossed out, a task not on any list)</span><input name="why"></label><p class="save"><button>Check the sheet off</button></p></form>';
    } else $html .= '<p class="flash">Checked off by ' . h((string)q("SELECT username FROM users WHERE id=?", [$sh['checked_by']])->fetchColumn()) . ' on ' . fmt_date(substr((string)$sh['checked_at'], 0, 10)) . '.</p>';
    page('Paper sheet ' . $sh['ref'], $html);
    break;

case 'printsheet':
    // A blank sheet for neighbours who aren't online, with this period's tasks and their codes (code = T + task number).
    $pid = can('wh.on_behalf') ? (int)($_GET['person'] ?? 0) : (int)($u['person_id'] ?? 0);
    $name = $pid ? person_name($pid) : '';
    $tasks = q("SELECT t.id, t.name, pr.name AS pname, g.name AS gname FROM tasks t JOIN projects pr ON pr.id=t.project_id JOIN groups_tree g ON g.id=pr.group_id WHERE t.status='listed' AND pr.status='active' ORDER BY g.name, pr.name, t.name")->fetchAll();
    $html = '';
    if (can('wh.on_behalf')) {
        $html .= '<form method="get" class="bar noprint"><input type="hidden" name="m" value="workhours"><input type="hidden" name="a" value="printsheet"><select name="person" onchange="this.form.submit()"><option value="0">– blank name –</option>'
            . implode('', array_map(fn($p) => '<option value="' . (int)$p['id'] . '"' . ((int)$p['id'] === $pid ? ' selected' : '') . '>' . h($p['last_name'] . ', ' . $p['first_name']) . '</option>', q("SELECT id, first_name, last_name FROM people WHERE carer_person_id IS NULL ORDER BY last_name, first_name")->fetchAll())) . '</select></form>';
    }
    $html .= '<div class="papersheet"><div class="billhead"><div><b>Bend Neighbourhood Association – Work hours</b><br>Period: ' . h($cur['label']) . '</div><div class="num">Sheet no. ______<br><span class="hint">(filled in by the treasury)</span></div></div>'
        . '<p>Name: <b>' . ($name !== '' ? h($name) : str_repeat('_', 40)) . '</b> &nbsp; House no.: ________</p>'
        . '<table class="sheetgrid"><tr><th style="width:14%">Date</th><th style="width:12%">Task code</th><th>What you did (if not on the list: describe it, and the group decides)</th><th style="width:9%">Hours</th><th style="width:20%">Counts for (if not you)</th></tr>'
        . str_repeat('<tr><td></td><td></td><td></td><td></td><td></td></tr>', 14)
        . '<tr><td colspan="3" class="num"><b>Total hours</b></td><td></td><td></td></tr></table>'
        . '<p>Signed: ______________________ &nbsp; Date handed in: ____________</p>'
        . '<p class="hint">Hand the sheet to the Secretary or the treasurer (or the treasurer\'s letterbox). It gets a number, is entered into the BMS, and kept.</p>'
        . '<h2>Task codes</h2><table class="codes">';
    foreach ($tasks as $t) $html .= '<tr><td>T' . (int)$t['id'] . '</td><td>' . h($t['gname'] . ' · ' . $t['pname'] . ': ' . $t['name']) . '</td></tr>';
    $html .= '</table></div><p class="noprint"><button onclick="window.print()">Print</button></p>';
    page('Paper sheet', $html);
    break;

// ---------------------------------------------------------------- period overview (finance)
case 'period':
    require_can('wh.periods');
    $start = (string)($_GET['p'] ?? $cur['start']);
    $p = valid_date($start) ? wh_period($start) : $cur;
    $rows = wh_period_overview($p);
    $billing = req_setting('wh.billing_on', $p['start']) === '1';
    $rate = req_num('wh.rate_dollars', $p['start']);
    $perPerson = req_setting('wh.bill_to', $p['start']) === 'person';

    if (($_GET['xero'] ?? '') === '1') {
        require_once __DIR__ . '/../../core/xero.php';
        $first = (int)($_GET['first_no'] ?? 0); $invDate = (string)($_GET['inv_date'] ?? ''); $due = (string)($_GET['due_date'] ?? '');
        if ($first < 1 || !valid_date($invDate) || !valid_date($due)) { flash('Please give the first invoice number and both dates.'); redirect(url('workhours', 'period', ['p' => $p['start']])); }
        $acct = req_setting('xero.account_workhours', $p['start']); $item = req_setting('xero.item_workhours', $p['start']);
        $inv = []; $skipped = 0;
        foreach (wh_billing_lines($p) as $bl) {
            if ($bl['currency'] !== 'dollars') { $skipped++; continue; }   // sapphs payers go to the Sapphs module, not Xero
            $inv[$bl['payer']]['lines'][] = ['item' => $item, 'desc' => 'Work hours ' . $p['label'] . ', ' . $bl['desc'], 'qty' => round($bl['hours'], 2), 'unit' => round($bl['dollars'] / max(0.0001, $bl['hours']), 4), 'account' => $acct];
        }
        $invoices = []; foreach ($inv as $c => $x) $invoices[] = ['contact' => $c, 'reference' => 'Work hours ' . $p['label'], 'lines' => $x['lines']];
        audit('workhours', 'export_xero', 'wh_entries', null, 'Xero import file downloaded: ' . $p['label'] . ' (' . count($invoices) . ' invoices from no. ' . $first . ($skipped ? ", $skipped paying in sapphs left out" : '') . ')');
        xero_send('xero-work-hours-' . $p['start'] . '.csv', $invoices, $first, $invDate, $due, $p['start']);
    }
    if (($_GET['csv'] ?? '') === '1') {
        audit('workhours', 'export', 'wh_entries', null, 'Shortfall list downloaded: ' . $p['label']);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="work-hours-' . $p['start'] . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Lot', 'House', 'Bill to', 'Person', 'Hours owed', 'Hours done', 'Waiting', 'Hours short', 'Rate', 'Amount', 'Pays in', 'Notes']);
        $payIn = fn($pid) => $pid ? payment_choice((int)$pid, $p['end'])['currency'] : 'dollars';
        foreach ($rows as $r) {
            $org = $r['kind'] === 'organisation' && !empty($r['org_hours']);
            foreach ($r['people'] as $pp) {
                $name = $pp['person']['first_name'] . ' ' . $pp['person']['last_name'];
                fputcsv($out, [$r['lot']['lot_no'], $r['lot']['street_no'], $org ? $r['bill_to'] : ($perPerson ? $name : $r['bill_to']), $name, fmt_h($pp['expected']), fmt_h($pp['counted']), fmt_h($pp['waiting']), $org ? '' : fmt_h($pp['short']), $org ? '' : $rate, $org ? '' : number_format($pp['short'] * $rate, 2, '.', ''), $org ? 'dollars' : $payIn($perPerson ? $pp['person']['id'] : $r['payer_id']), implode('; ', $pp['notes'])]);
            }
            if (!empty($r['org_hours'])) fputcsv($out, [$r['lot']['lot_no'], $r['lot']['street_no'], $r['bill_to'], '(all households)', fmt_h($r['org_hours']), '', '', '', '', number_format($r['charge'], 2, '.', ''), 'dollars', implode('; ', $r['notes'])]);
            if ($r['passon'] > 0) fputcsv($out, [$r['lot']['lot_no'], $r['lot']['street_no'], 'PASS ON to ' . $r['passon_to'], '', '', '', '', '', '', number_format(-$r['passon'], 2, '.', ''), '', 'paid out, not invoiced']);
        }
        exit;
    }

    $periods = [$cur]; for ($i = 0; $i < 3; $i++) $periods[] = wh_previous_period(end($periods));
    $sel = '<form method="get" class="bar"><input type="hidden" name="m" value="workhours"><input type="hidden" name="a" value="period"><select name="p" onchange="this.form.submit()">';
    foreach ($periods as $pp) $sel .= '<option value="' . $pp['start'] . '"' . ($pp['start'] === $p['start'] ? ' selected' : '') . '>' . h($pp['label']) . '</option>';
    $sel .= '</select> <a class="btn ghost" href="' . h(url('workhours', 'period', ['p' => $p['start'], 'csv' => 1])) . '">Shortfall list (CSV) to check</a></form>';
    $nd = count(wh_period_doubles($p)['groups']);
    $sel .= '<p>' . ($nd ? '<span class="tag warn">' . $nd . ' possible double ' . ($nd === 1 ? 'entry' : 'entries') . ' to check before billing</span> ' : '') . '<a class="btn small ghost" href="' . h(url('workhours', 'doubles', ['p' => $p['start']])) . '">Possible double entries</a></p>';
    require_once __DIR__ . '/../../core/xero.php';
    $sel .= xero_form('workhours', 'period', ['p' => $p['start']], date('Y-m-d', strtotime('+28 days')));
    if (module_on('sapphs')) {
        $ns = count(array_filter(wh_billing_lines($p), fn($bl) => $bl['currency'] === 'sapphs'));
        if ($ns) $sel .= '<p class="hint">' . $ns . ' payer' . ($ns === 1 ? '' : 's') . ' chose sapphs – they\'re left out of the Xero file. <a href="' . h(url('sapphs', 'wh', ['p' => $p['start']])) . '">Sapphs charges for this period</a></p>';
    }

    $tot = ['e' => 0, 'c' => 0, 'w' => 0, 's' => 0, 'm' => 0, 'p' => 0];
    foreach ($rows as $r) { $tot['e'] += $r['expected']; $tot['c'] += $r['counted']; $tot['w'] += $r['waiting']; $tot['s'] += $r['short']; $tot['m'] += $r['charge']; $tot['p'] += $r['passon']; }
    $ex = opt_num('wh.exempt_from_age', $p['start']); $ad = opt_num('wh.adult_age', $p['start']);
    $html = $sel . '<p class="lead">Worked out with the policy settings in force on ' . fmt_date($p['start']) . ': ' . fmt_h(req_num('wh.hours_per_adult_month', $p['start'])) . ' hours per adult per month, ' . fmt_h(req_num('wh.hours_per_vacant_lot_month', $p['start'])) . ' per vacant lot, $' . fmt_h($rate) . ' per hour short' . ($ad !== null ? ', adults from ' . (int)$ad : '') . ($ex !== null ? ', no hours from ' . (int)$ex : '') . '; owing: ' . h(implode(', ', roles_owing_on($p['start']))) . '; organisation lots: ' . h(str_replace('_', ' ', req_setting('wh.org_billing', $p['start']))) . '. Carry-over between periods isn\'t worked out in the prototype yet. <a href="' . h(url('core', 'policy')) . '">Policy settings</a></p>';
    if (!$billing) $html .= '<p class="flash">Billing is switched off in the policy settings: this shows contributions only, no amounts.</p>';
    if ($p['end'] >= date('Y-m-d')) $html .= '<p class="flash">This period is still running – figures will change until it closes.</p>';
    $html .= '<div class="tiles">' . tile((int)round($tot['c']), 'hours done') . tile((int)round($tot['e']), 'hours owed') . tile((int)round($tot['w']), 'hours waiting for a yes', $tot['w'] ? 'warn' : '') . tile((int)round($tot['s']), 'hours short') . ($billing ? tile((int)round($tot['m']), 'dollars to invoice') . ($tot['p'] ? tile((int)round($tot['p']), 'dollars to pass on') : '') : '') . '</div>';
    $html .= '<table><tr><th>Lot</th><th>Who</th><th class="num">Owed</th><th class="num">Done</th><th class="num">Short</th>' . ($billing ? '<th class="num">Amount</th><th>Bill to</th>' : '') . '</tr>';
    foreach ($rows as $r) {
        $who = [];
        foreach ($r['people'] as $pp) {
            $who[] = person_link(['id' => $pp['person']['id'], 'first_name' => $pp['person']['first_name'], 'last_name' => $pp['person']['last_name']])
                . ' <span class="hint">' . fmt_h($pp['counted']) . '/' . fmt_h($pp['expected']) . ' h' . ($pp['waiting'] ? ', ' . fmt_h($pp['waiting']) . ' waiting' : '') . ($pp['notes'] ? ' · ' . h(implode('; ', $pp['notes'])) : '') . '</span>';
        }
        if ($r['notes']) $who[] = '<span class="tag">' . h(implode('; ', $r['notes'])) . '</span>';
        $html .= '<tr><td>' . h($r['lot']['lot_no']) . '</td><td>' . implode('<br>', $who) . '</td><td class="num">' . fmt_h($r['expected']) . '</td><td class="num">' . fmt_h($r['counted']) . '</td><td class="num">' . fmt_h($r['short']) . '</td>'
            . ($billing ? '<td class="num">' . ($r['charge'] ? '$' . number_format($r['charge'], 2) : '') . '</td><td>' . h($r['bill_to']) . '</td>' : '') . '</tr>';
    }
    $html .= '</table><p class="hint">Nothing is sent from here. The list is checked first, then invoiced (MYOB until 30 April, Xero from 1 May).</p>';
    page('Work hours · ' . $p['label'], $html);
    break;

default:
    http_response_code(404);
    page('Not found', '<p class="empty">No such page.</p>');
}
