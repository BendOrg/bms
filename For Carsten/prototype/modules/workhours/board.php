<?php
// Job board: stand-alone jobs (e.g. "the bench outside the Neighbourhood House needs painting").
//   1. A group posts a job (or anyone suggests one – the group says yes before it shows).
//   2. A neighbour takes it on → it leaves the open board and shows under "My jobs".
//   3. They do it and claim their hours (with a photo if they like) → hours show as "waiting".
//   4. The group checks it was done → the hours count. Not done yet → back to the neighbour.
// Who decides for a group follows the policy setting wh.task_approver, as for own ideas. Nobody checks their own job.
declare(strict_types=1);

$approver = req_setting('wh.task_approver', $today);
$me = (int)($u['person_id'] ?? 0);
$job = function (int $id) { $t = q("SELECT t.*, p.group_id, p.name AS pname, g.name AS gname FROM tasks t JOIN projects p ON p.id=t.project_id JOIN groups_tree g ON g.id=p.group_id WHERE t.id=? AND t.board=1", [$id])->fetch(); return $t ?: null; };
$back = url('workhours', 'board');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $op = $_POST['op'] ?? '';
    $t = isset($_POST['task_id']) ? $job((int)$_POST['task_id']) : null;

    if ($op === 'post') {
        $gid = (int)($_POST['group_id'] ?? 0); $title = trim((string)($_POST['title'] ?? ''));
        if (!$gid || $title === '') { flash('Please say what needs doing and which group it belongs to.'); redirect($back); }
        $pid = (int)($_POST['project_id'] ?? 0);
        if (!$pid || (int)q("SELECT group_id FROM projects WHERE id=?", [$pid])->fetchColumn() !== $gid) $pid = wh_general_project($gid);
        [$isGroup] = wh_may_decide($u, $gid, $approver);
        $est = ($_POST['est_hours'] ?? '') === '' ? null : max(0.25, min(100, (float)$_POST['est_hours']));
        $need = valid_date((string)($_POST['needed_by'] ?? '')) ? $_POST['needed_by'] : null;
        q("INSERT INTO tasks (project_id,name,description,status,board,board_state,est_hours,needed_by,posted_by,posted_at,proposed_by) VALUES (?,?,?,?,1,?,?,?,?,NOW(),?)",
          [$pid, mb_substr($title, 0, 160), mb_substr(trim((string)($_POST['description'] ?? '')), 0, 400) ?: null, 'waiting', $isGroup ? 'open' : 'suggested', $est, $need, $u['id'], $me ?: null]);
        $tid = (int)db()->lastInsertId();
        audit('workhours', 'board_post', 'tasks', $tid, ($isGroup ? 'Job posted: ' : 'Job suggested: ') . $title . ' (' . q("SELECT name FROM groups_tree WHERE id=?", [$gid])->fetchColumn() . ')');
        flash($isGroup ? 'Posted on the board.' : 'Thank you – the group will look at it, and it shows on the board once they say yes.');
        redirect($back);
    }
    if (!$t) { flash('That job isn\'t on the board any more.'); redirect($back); }
    [$isGroup, $why] = wh_may_decide($u, (int)$t['group_id'], $approver);

    switch ($op) {
    case 'approve':   // a suggestion becomes an open job
        if (!$isGroup || $t['board_state'] !== 'suggested') { flash($why ?: 'Already decided.'); break; }
        q("UPDATE tasks SET board_state='open', decided_by=?, decided_at=NOW() WHERE id=?", [$u['id'], $t['id']]);
        audit('workhours', 'board_approve', 'tasks', (int)$t['id'], 'Suggested job agreed and posted: ' . $t['name']);
        flash('On the board now.'); break;
    case 'take':
        if (!$me) { flash('Your log-in isn\'t linked to a person.'); break; }
        if ($t['board_state'] !== 'open') { flash('Someone has just taken this one.'); break; }
        q("UPDATE tasks SET board_state='taken', taken_by=?, taken_at=NOW() WHERE id=? AND board_state='open'", [$me, $t['id']]);
        audit('workhours', 'board_take', 'tasks', (int)$t['id'], person_name($me) . ' took on: ' . $t['name']);
        flash('Thank you! It\'s under "My jobs" now. When it\'s done, claim your hours there.'); break;
    case 'give_back':
        if ((int)$t['taken_by'] !== $me || $t['board_state'] !== 'taken') { flash('Only the person who took it can give it back.'); break; }
        q("UPDATE tasks SET board_state='open', taken_by=NULL, taken_at=NULL WHERE id=?", [$t['id']]);
        audit('workhours', 'board_give_back', 'tasks', (int)$t['id'], person_name($me) . ' gave back: ' . $t['name']);
        flash('Back on the board – no problem.'); break;
    case 'claim':
        if ((int)$t['taken_by'] !== $me || $t['board_state'] !== 'taken') { flash('Only the person who took the job can claim it.'); break; }
        $date = (string)($_POST['work_date'] ?? ''); $hours = (float)str_replace(',', '.', (string)($_POST['hours'] ?? '0'));
        $err = !valid_date($date) || $date > $today ? 'Please give the day you finished (not in the future).' : ($date < wh_earliest_date($today) ? 'That period has closed.' : ($hours <= 0 || $hours > 16 * 7 ? 'Please give the hours you worked on it.' : ''));
        if (!$err && ($dups = array_filter(wh_double_check($me, $me, $date, (int)$t['id'], $hours), fn($w) => str_contains($w, 'on one day')))) $err = 'Not saved: ' . implode('; ', $dups) . '. If the job took several days, give the last day and the total – or ask the group.';
        if ($err) { flash($err); break; }
        $photo = null;
        if (!empty($_FILES['photo']['tmp_name']) && is_uploaded_file($_FILES['photo']['tmp_name']) && $_FILES['photo']['size'] <= 8 * 1024 * 1024) {
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][mime_content_type($_FILES['photo']['tmp_name'])] ?? null;
            if ($ext) { $photo = 'job_' . $t['id'] . '_' . bin2hex(random_bytes(4)) . '.' . $ext; move_uploaded_file($_FILES['photo']['tmp_name'], __DIR__ . '/../../storage/photos/' . $photo); }
        }
        q("INSERT INTO wh_entries (worker_id,credit_to_id,task_id,work_date,hours,note,entered_by) VALUES (?,?,?,?,?,?,?)", [$me, $me, $t['id'], $date, $hours, mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null, $u['id']]);
        q("UPDATE tasks SET board_state='claimed', claimed_at=NOW(), claim_photo=COALESCE(?, claim_photo) WHERE id=?", [$photo, $t['id']]);
        audit('workhours', 'board_claim', 'tasks', (int)$t['id'], person_name($me) . ' finished "' . $t['name'] . '" and claimed ' . fmt_h($hours) . ' h' . ($photo ? ' (with a photo)' : ''));
        flash('Thank you! Your ' . fmt_h($hours) . ' hour' . ($hours == 1 ? '' : 's') . ' show' . ($hours == 1 ? 's' : '') . ' as "waiting" until the group has had a look.'); break;
    case 'check':
        // the group checks; if the job was done by the person who'd normally check, the finance team can check instead
        $takerDecides = $t['taken_by'] && wh_may_decide(['person_id' => (int)$t['taken_by']], (int)$t['group_id'], $approver)[0];
        if (!$isGroup && !($takerDecides && can('wh.periods'))) { flash($why); break; }
        if ((int)$t['taken_by'] === $me) { flash('Someone else checks a job you did yourself.'); break; }
        if ($t['board_state'] !== 'claimed') { flash('Nothing to check on this one yet.'); break; }
        $done = ($_POST['answer'] ?? '') === 'done'; $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null;
        if ($done) {
            q("UPDATE tasks SET board_state='checked', status='closed', checked_by=?, checked_at=NOW(), check_note=? WHERE id=?", [$u['id'], $note, $t['id']]);
            audit('workhours', 'board_checked', 'tasks', (int)$t['id'], 'Job checked as done: ' . $t['name'] . ' – ' . person_name((int)$t['taken_by']) . '\'s hours now count' . ($note ? " ($note)" : ''));
            flash('Checked – the hours count now. Thanks for looking.');
        } else {
            if (!$note) { flash('Please say what still needs doing, so they know.'); break; }
            q("UPDATE wh_entries SET withdrawn_at=NOW(), withdrawn_by=?, withdrawn_reason=? WHERE task_id=? AND withdrawn_at IS NULL", [$u['id'], 'job not finished yet: ' . $note, $t['id']]);
            q("UPDATE tasks SET board_state='taken', claimed_at=NULL, check_note=? WHERE id=?", [$note, $t['id']]);
            audit('workhours', 'board_not_done', 'tasks', (int)$t['id'], 'Job not finished yet: ' . $t['name'] . ' – ' . $note . ' (claim withdrawn; back with ' . person_name((int)$t['taken_by']) . ')');
            flash('Sent back with your note; the claim is withdrawn until it\'s finished.');
        }
        break;
    case 'withdraw':
        if (!$isGroup) { flash($why); break; }
        if (in_array($t['board_state'], ['claimed', 'checked'], true)) { flash('This job has been done – check it instead.'); break; }
        q("UPDATE tasks SET board_state='withdrawn', status='declined', check_note=? WHERE id=?", [mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null, $t['id']]);
        audit('workhours', 'board_withdraw', 'tasks', (int)$t['id'], 'Job taken off the board: ' . $t['name']);
        flash('Taken off the board.'); break;
    }
    redirect($back);
}

// ---------------------------------------------------------------- the board
$card = function (array $t, string $actions) {
    $over = $t['needed_by'] && $t['needed_by'] < date('Y-m-d');
    return '<div class="jobcard"><div class="jobtop"><span class="tag">' . h($t['gname']) . '</span>' . ($t['est_hours'] ? '<span class="hint">about ' . fmt_h((float)$t['est_hours']) . ' h</span>' : '') . '</div>'
        . '<h3>' . h($t['name']) . '</h3>' . ($t['description'] ? '<p>' . h($t['description']) . '</p>' : '')
        . '<p class="hint">' . ($t['pname'] !== 'General jobs' ? h($t['pname']) . ' · ' : '') . 'posted ' . fmt_date(substr((string)$t['posted_at'], 0, 10)) . ($t['needed_by'] ? ' · <span class="' . ($over ? 'warnword' : '') . '">needed by ' . fmt_date($t['needed_by']) . '</span>' : '') . '</p>' . $actions . '</div>';
};
$sel = "SELECT t.*, p.group_id, p.name AS pname, g.name AS gname, (SELECT COALESCE(SUM(hours),0) FROM wh_entries e WHERE e.task_id=t.id AND e.withdrawn_at IS NULL) AS claimed_h FROM tasks t JOIN projects p ON p.id=t.project_id JOIN groups_tree g ON g.id=p.group_id WHERE t.board=1";
$html = '<p class="lead">Stand-alone jobs anyone can take on for work hours. Take one, do it, claim your hours – the group has a quick look and then they count.</p>';

// my jobs
if ($me) {
    $mine = q("$sel AND t.taken_by=? AND t.board_state IN ('taken','claimed') ORDER BY t.taken_at", [$me])->fetchAll();
    if ($mine) {
        $html .= '<h2>My jobs</h2><div class="jobgrid">';
        foreach ($mine as $t) {
            if ($t['board_state'] === 'claimed') $a = '<p class="tag warn">' . fmt_h((float)$t['claimed_h']) . ' h claimed – waiting for the group to check</p>';
            else $a = ($t['check_note'] ? '<p class="flash">Note from the group: ' . h($t['check_note']) . '</p>' : '')
                . '<details open><summary>Done? Claim your hours</summary><form method="post" enctype="multipart/form-data" class="welcome">' . csrf_field() . '<input type="hidden" name="op" value="claim"><input type="hidden" name="task_id" value="' . (int)$t['id'] . '">'
                . '<label>Finished on<input type="date" name="work_date" value="' . date('Y-m-d') . '" max="' . date('Y-m-d') . '" min="' . wh_earliest_date(date('Y-m-d')) . '"></label><label>Hours, in total<input type="number" name="hours" step="0.25" min="0.25" value="' . h((string)($t['est_hours'] ?: 2)) . '"></label>'
                . '<label>Photo of the finished job <span class="hint">(optional – helps the group check)</span><input type="file" name="photo" accept="image/*" capture="environment"></label><label>Note (optional)<input name="note"></label><p class="save"><button>Claim my hours</button></p></form></details>'
                . '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="give_back"><input type="hidden" name="task_id" value="' . (int)$t['id'] . '"><button class="small ghost-btn">Give it back</button></form>';
            $html .= $card($t, $a);
        }
        $html .= '</div>';
    }
}

// to check / suggestions (for those who decide for a group)
$toCheck = array_filter(q("$sel AND t.board_state IN ('claimed','suggested') ORDER BY t.claimed_at, t.posted_at")->fetchAll(), fn($t) => wh_may_decide($u, (int)$t['group_id'], $approver)[0]
    || ($t['board_state'] === 'claimed' && can('wh.periods') && $t['taken_by'] && wh_may_decide(['person_id' => (int)$t['taken_by']], (int)$t['group_id'], $approver)[0]));
if ($toCheck) {
    $html .= '<h2>For your group to look at</h2><div class="jobgrid">';
    foreach ($toCheck as $t) {
        if ($t['board_state'] === 'suggested') {
            $a = '<p class="hint">Suggested by ' . h($t['proposed_by'] ? person_name((int)$t['proposed_by']) : 'someone') . '</p><form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="task_id" value="' . (int)$t['id'] . '"><button name="op" value="approve" class="small">Yes, post it</button> <button name="op" value="withdraw" class="small ghost-btn">Not needed</button></form>';
        } elseif ((int)$t['taken_by'] === $me) {
            $a = '<p class="hint">Your own job – someone else in the group' . ($approver === 'convenor' ? ' (or the finance team)' : '') . ' checks it.</p>';
        } else {
            $big = $t['est_hours'] && (float)$t['claimed_h'] > 1.5 * (float)$t['est_hours'];
            $a = '<p><b>' . h(person_name((int)$t['taken_by'])) . '</b> claims <b>' . fmt_h((float)$t['claimed_h']) . ' h</b>' . ($big ? ' <span class="tag warn">more than the ' . fmt_h((float)$t['est_hours']) . ' h estimated</span>' : '') . '</p>'
                . ($t['claim_photo'] ? '<p class="hint">📷 photo attached (in the BMS files)</p>' : '')
                . '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="check"><input type="hidden" name="task_id" value="' . (int)$t['id'] . '"><input name="note" placeholder="Note (needed if not finished)" size="22"><button name="answer" value="done" class="small">Done – hours count</button> <button name="answer" value="not" class="small ghost-btn">Not finished yet</button></form>';
        }
        $html .= $card($t, $a);
    }
    $html .= '</div>';
}

// open jobs
$open = q("$sel AND t.board_state='open' ORDER BY t.needed_by IS NULL, t.needed_by, t.posted_at")->fetchAll();
$html .= '<h2>Open jobs</h2>';
if (!$open) $html .= '<p class="empty">No open jobs right now.</p>';
else {
    $html .= '<div class="jobgrid">';
    foreach ($open as $t) {
        [$isGroup] = wh_may_decide($u, (int)$t['group_id'], $approver);
        $a = ($me ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="take"><input type="hidden" name="task_id" value="' . (int)$t['id'] . '"><button class="small">I\'ll do it</button></form> ' : '')
            . ($isGroup ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="withdraw"><input type="hidden" name="task_id" value="' . (int)$t['id'] . '"><button class="small ghost-btn">Take off the board</button></form>' : '');
        $html .= $card($t, $a);
    }
    $html .= '</div>';
}
$doneN = (int)q("SELECT COUNT(*) FROM tasks WHERE board=1 AND board_state='checked' AND checked_at >= ?", [date('Y-m-01')])->fetchColumn();
$doneH = (float)q("SELECT COALESCE(SUM(e.hours),0) FROM tasks t JOIN wh_entries e ON e.task_id=t.id AND e.withdrawn_at IS NULL WHERE t.board=1 AND t.board_state='checked' AND t.checked_at >= ?", [date('Y-m-01')])->fetchColumn();
if ($doneN) $html .= '<p class="hint">Done this month: ' . $doneN . ' job' . ($doneN === 1 ? '' : 's') . ', ' . fmt_h($doneH) . ' hours – thank you, everyone.</p>';

// post / suggest a job
$groups = q("SELECT g.id, COALESCE(CONCAT(pg.name,' › ',g.name), g.name) AS n FROM groups_tree g LEFT JOIN groups_tree pg ON pg.id=g.parent_id WHERE g.active=1 ORDER BY n")->fetchAll();
$projs = q("SELECT p.id, p.name, p.group_id FROM projects p WHERE p.status='active' AND p.name<>'General jobs' ORDER BY p.name")->fetchAll();
$html .= '<details class="welcome postjob"><summary>Post a job</summary><form method="post">' . csrf_field() . '<input type="hidden" name="op" value="post">'
    . '<label>What needs doing<input name="title" placeholder="e.g. Paint the wooden bench outside the Neighbourhood House"></label>'
    . '<label>Details (optional)<input name="description" placeholder="e.g. paint and brushes are in the NH shed"></label>'
    . '<label>Which group it belongs to<select name="group_id"><option value="">– choose –</option>' . implode('', array_map(fn($g) => '<option value="' . (int)$g['id'] . '">' . h($g['n']) . '</option>', $groups)) . '</select></label>'
    . '<label>Project (optional)<select name="project_id"><option value="0">– none, a stand-alone job –</option>' . implode('', array_map(fn($p) => '<option value="' . (int)$p['id'] . '">' . h($p['name']) . '</option>', $projs)) . '</select></label>'
    . '<label>About how many hours (optional)<input type="number" name="est_hours" step="0.5" min="0.5"></label>'
    . '<label>Needed by (optional)<input type="date" name="needed_by"></label>'
    . '<p class="hint">If you\'re not the group\'s ' . h(['convenor' => 'convenor', 'two_members' => 'member', 'meeting' => 'member'][$approver] ?? 'convenor') . ', it\'s a suggestion: it shows once the group says yes.</p><p class="save"><button>Post</button></p></form></details>';

page('Job board', $html);
