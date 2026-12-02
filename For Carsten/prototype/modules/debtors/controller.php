<?php
// Money owed to Bend – pages.
declare(strict_types=1);
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/../budget/model.php';   // bmoney()

$u = current_user();
$today = date('Y-m-d');
require_can('debtors.view');
$manage = can('debtors.manage');
$planTag = fn($p) => !$p ? '' : ($p['status'] === 'agreed' ? '<span class="tag ok">payment plan</span>' : '<span class="tag warn">plan requested – answer by ' . fmt_date(debtors_answer_by($p['requested_on'])) . '</span>');

switch ($a) {

case '':
    $d = debtors_contacts();
    if (!$d['import']) { page('Money owed', '<p class="empty">Nothing imported yet.</p>' . ($manage ? '<p><a class="btn" href="' . h(url('debtors', 'import')) . '">Import what is owed</a></p>' : '')); break; }
    $s = debtors_summary($d['as_at']);
    $html = '<p class="lead">What is owed to Bend on <b>' . fmt_date($d['as_at']) . '</b> (' . h($d['import']['source']) . '). A clear system instead of awkward conversations: on-time statements, friendly automatic reminders, the policy\'s steps – personal contact only for the exceptions it names.</p>';
    $html .= '<div class="tiles"><div class="tile"><b>' . bmoney0($s['total']) . '</b><span>owed by ' . $s['households'] . ' households</span></div><div class="tile"><b>' . bmoney0($s['over90']) . '</b><span>more than 90 days overdue</span></div><div class="tile"><b>' . bmoney0($s['on_plan']) . '</b><span>under payment plans</span></div><div class="tile"><b>' . bmoney0($s['cost_per_year']) . '</b><span>a year it costs everyone (interest forgone)</span></div></div>';
    $todo = array_filter($d['rows'], fn($r) => $r['next'] || ($r['plan'] && $r['plan']['status'] === 'requested'));
    $html .= '<h2>To do now</h2>' . (!$todo ? '<p class="empty">Nothing due – thank you, everyone.</p>' : '<table><tr><th>Who</th><th class="num">Overdue</th><th class="num">Days</th><th>Next step (policy)</th><th></th></tr>' . implode('', array_map(fn($r) => '<tr><td>' . h($r['contact']) . ' ' . $planTag($r['plan']) . '</td><td class="num">' . bmoney($r['overdue']) . '</td><td class="num">' . $r['days'] . '</td><td>' . ($r['next'] ? h($r['next']['step']) : 'answer the payment-plan request') . '</td><td><a class="btn small ghost" href="' . h(url('debtors', 'contact', ['c' => $r['contact']])) . '">Open</a></td></tr>', $todo)) . '</table>');
    $html .= '<h2>Everyone with something owing</h2><table><tr><th>Who</th><th class="num">Owed</th><th class="num">Overdue</th><th class="num">Oldest due</th>' . (req_setting('debtors.levy_interest', $today) === 'act_10' ? '<th class="num">Interest (Act 10%)</th>' : '') . '<th></th></tr>';
    foreach ($d['rows'] as $r) $html .= '<tr><td>' . h($r['contact']) . ' ' . $planTag($r['plan']) . '</td><td class="num">' . bmoney($r['owed']) . '</td><td class="num">' . ($r['overdue'] > 0 ? bmoney($r['overdue']) : '–') . '</td><td class="num">' . fmt_date($r['oldest']) . '</td>' . (req_setting('debtors.levy_interest', $today) === 'act_10' ? '<td class="num">' . bmoney($r['interest']) . '</td>' : '') . '<td><a class="btn small ghost" href="' . h(url('debtors', 'contact', ['c' => $r['contact']])) . '">Open</a></td></tr>';
    $html .= '</table><p class="hint">Interest on overdue levies: ' . (req_setting('debtors.levy_interest', $today) === 'act_10' ? 'the Act\'s 10% simple after one month (s 90) – shown above' : 'none (the NA may resolve this, Act s 90)') . ' · policy setting <code>debtors.levy_interest</code>. Payments go to the oldest levies first, then interest, then costs (s 91A).</p>';
    if ($manage) $html .= '<p><a class="btn ghost" href="' . h(url('debtors', 'import')) . '">Import what is owed</a></p>';
    page('Money owed to Bend', $html);
    break;

case 'contact':
    $c = (string)($_GET['c'] ?? $_POST['c'] ?? '');
    $d = debtors_contacts(); $row = null; foreach ($d['rows'] as $r) if ($r['contact'] === $c) $row = $r;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_can('debtors.manage'); check_csrf(); $op = $_POST['op'] ?? ''; $back = url('debtors', 'contact', ['c' => $c]);
        if ($op === 'step') {
            $plan = $row['plan'] ?? null;
            $days = ($_POST['step_days'] ?? '') === '' ? null : (int)$_POST['step_days'];
            if ($days !== null && $plan && $plan['status'] === 'agreed' && $days >= (int)req_setting('debtors.recovery_from_days', $today)) { flash('No recovery steps while a payment plan is being kept (Act s 91).'); redirect($back); }
            q("INSERT INTO debt_steps (contact,step_days,step,note,done_by) VALUES (?,?,?,?,?)", [$c, $days, mb_substr((string)($_POST['step'] ?? 'Note'), 0, 160), trim((string)($_POST['note'] ?? '')) ?: null, $u['id']]);
            audit('debtors', 'step', 'debt_steps', (int)db()->lastInsertId(), 'Money owed – ' . $c . ': ' . ($_POST['step'] ?? 'note') . (trim((string)($_POST['note'] ?? '')) ? ' (' . trim((string)$_POST['note']) . ')' : ''));
            flash('Recorded.'); redirect($back);
        }
        if ($op === 'plan_request') {
            $amt = (float)($_POST['amount'] ?? 0); $inst = (float)($_POST['instalment'] ?? 0); $freq = (string)($_POST['frequency'] ?? 'monthly'); $req = (string)($_POST['requested_on'] ?? $today);
            $per = ['weekly' => 52 / 12, 'fortnightly' => 26 / 12, 'monthly' => 1][$freq] ?? 1;
            $months = $inst > 0 ? (int)ceil($amt / ($inst * $per)) : 0;
            $max = (int)req_setting('debtors.plan_max_months', $today);
            if ($amt <= 0 || $inst <= 0 || !valid_date($req)) { flash('Amount, instalment and the date it was asked for, please.'); redirect($back); }
            if ($months > $max) { flash("That takes $months months – a plan runs up to $max months (Act s 90); a further plan can follow. Raise the instalment, or agree part now."); redirect($back); }
            q("INSERT INTO payment_plans (contact,amount,instalment,frequency,first_payment,months,interest_note,requested_on,created_by) VALUES (?,?,?,?,?,?,?,?,?)", [$c, $amt, $inst, $freq, valid_date((string)($_POST['first_payment'] ?? '')) ? $_POST['first_payment'] : null, $months, trim((string)($_POST['interest_note'] ?? '')) ?: null, $req, $u['id']]);
            audit('debtors', 'plan_request', 'payment_plans', (int)db()->lastInsertId(), "Payment plan requested – $c: " . bmoney($amt) . ' at ' . bmoney($inst) . " $freq ($months months); answer by " . fmt_date(debtors_answer_by($req)));
            flash('Recorded. Answer in writing by ' . fmt_date(debtors_answer_by($req)) . ' (Regulation cl 18B).'); redirect($back);
        }
        if ($op === 'plan_decide' && ($pl = q("SELECT * FROM payment_plans WHERE id=? AND contact=? AND status='requested'", [(int)$_POST['plan_id'], $c])->fetch())) {
            $yes = ($_POST['answer'] ?? '') === 'agree'; $why = trim((string)($_POST['refusal_reason'] ?? '')); $ref = trim((string)($_POST['decision_ref'] ?? ''));
            if (!$yes && $why === '') { flash('A refusal needs its reasons, applied to this case – and it is only reasonable if the plan would leave a fund short (Regulation cl 17I).'); redirect($back); }
            q("UPDATE payment_plans SET status=?, decided_on=?, decided_by=?, refusal_reason=?, decision_ref=? WHERE id=?", [$yes ? 'agreed' : 'refused', $today, $u['id'], $yes ? null : $why, $ref ?: null, $pl['id']]);
            audit('debtors', $yes ? 'plan_agreed' : 'plan_refused', 'payment_plans', (int)$pl['id'], "Payment plan " . ($yes ? 'agreed' : 'refused') . " – $c" . ($yes ? '' : ': ' . $why) . ($today > debtors_answer_by($pl['requested_on']) ? ' (answered after the 28 days)' : ''));
            flash($yes ? 'Agreed – recovery steps pause while it is kept. Send the written plan (cl 18 items below).' : 'Refused, with reasons. NCAT can be asked to order a plan.'); redirect($back);
        }
        if ($op === 'plan_end' && ($pl = q("SELECT * FROM payment_plans WHERE id=? AND contact=? AND status='agreed'", [(int)$_POST['plan_id'], $c])->fetch())) {
            $how = ($_POST['how'] ?? '') === 'completed' ? 'completed' : 'ended';
            q("UPDATE payment_plans SET status=? WHERE id=?", [$how, $pl['id']]);
            audit('debtors', 'plan_' . $how, 'payment_plans', (int)$pl['id'], "Payment plan $how – $c" . (trim((string)($_POST['note'] ?? '')) ? ': ' . trim((string)$_POST['note']) : ''));
            flash('Saved.'); redirect($back);
        }
        redirect($back);
    }
    if (!$row) { page('Not found', '<p class="empty">Nothing owing for this name.</p>'); break; }
    $inv = q("SELECT * FROM receivables WHERE import_id=? AND contact=? ORDER BY due", [$d['import']['id'], $c])->fetchAll();
    $html = '<p class="lead"><a href="' . h(url('debtors')) . '">Money owed</a> · ' . fmt_date($d['as_at']) . '</p><div class="welcome wide"><h2>' . h($c) . ' ' . $planTag($row['plan']) . '</h2><table><tr><th>Invoice</th><th>What</th><th>Issued</th><th>Due</th><th class="num">Outstanding</th></tr>';
    foreach ($inv as $i) $html .= '<tr><td>' . h($i['invoice_no']) . '</td><td>' . h($i['kind']) . '</td><td>' . fmt_date($i['issued']) . '</td><td>' . fmt_date($i['due']) . ($i['due'] < $d['as_at'] ? ' <span class="tag warn">overdue</span>' : '') . '</td><td class="num">' . bmoney((float)$i['outstanding']) . '</td></tr>';
    $html .= '<tr><td colspan="4"><b>Total</b></td><td class="num"><b>' . bmoney($row['owed']) . '</b></td></tr></table></div>';
    // next step + reminder text
    if ($row['next']) {
        $txt = strtr(req_setting('debtors.reminder_text', $today), ['{name}' => $c, '{amount}' => bmoney($row['overdue']), '{oldest}' => fmt_date($row['oldest'])]);
        $html .= '<h2>Next step: ' . h($row['next']['step']) . '</h2><pre class="reminder">' . h($txt) . '</pre>'
            . ($manage ? '<form method="post" class="inline policyform">' . csrf_field() . '<input type="hidden" name="c" value="' . h($c) . '"><input type="hidden" name="op" value="step"><input type="hidden" name="step_days" value="' . (int)$row['next']['days'] . '"><input type="hidden" name="step" value="' . h($row['next']['step']) . '"><input name="note" placeholder="Note (optional), e.g. emailed with the statement" size="34"><button class="small">Done</button></form>' : '');
    }
    $html .= '<h2>Steps taken</h2>' . ($row['done'] ? '<ul>' . implode('', array_map(fn($s) => '<li>' . fmt_date(substr($s['done_at'], 0, 10)) . ' – ' . h($s['step']) . ($s['note'] ? ' <span class="hint">(' . h($s['note']) . ')</span>' : '') . '</li>', $row['done'])) . '</ul>' : '<p class="empty">None since the oldest amount fell due.</p>');
    if ($manage) $html .= '<form method="post" class="inline policyform">' . csrf_field() . '<input type="hidden" name="c" value="' . h($c) . '"><input type="hidden" name="op" value="step"><input type="hidden" name="step" value="Note"><input name="note" placeholder="Add a note, e.g. called, will pay Friday" size="40"><button class="small ghost-btn">Add note</button></form>';
    // payment plan
    $plans = q("SELECT * FROM payment_plans WHERE contact=? ORDER BY id DESC", [$c])->fetchAll();
    $html .= '<h2>Payment plan</h2>';
    foreach ($plans as $p) {
        $html .= '<div class="idea"><p><b>' . bmoney((float)$p['amount']) . '</b> at ' . bmoney((float)$p['instalment']) . ' ' . h($p['frequency']) . ' (' . (int)$p['months'] . ' months) · asked ' . fmt_date($p['requested_on']) . ' · <b>' . h($p['status']) . '</b>' . ($p['refusal_reason'] ? ' – ' . h($p['refusal_reason']) : '') . ($p['decision_ref'] ? ' · ' . h($p['decision_ref']) : '') . '</p>';
        if ($manage && $p['status'] === 'requested') $html .= '<p class="hint">Answer in writing by ' . fmt_date(debtors_answer_by($p['requested_on'])) . '. No fees. Refuse only if it would leave the capital works or administrative fund short (cl 17I), with reasons.</p><form method="post" class="inline policyform">' . csrf_field() . '<input type="hidden" name="c" value="' . h($c) . '"><input type="hidden" name="op" value="plan_decide"><input type="hidden" name="plan_id" value="' . (int)$p['id'] . '"><input name="decision_ref" placeholder="Who agreed, e.g. finance team 9 Dec"><input name="refusal_reason" placeholder="Reasons, if refusing" size="24"><button name="answer" value="agree" class="small">Agree</button> <button name="answer" value="refuse" class="small ghost-btn">Refuse</button></form>';
        if ($manage && $p['status'] === 'agreed') $html .= '<p class="hint">The written plan states: member and lot details, address for service, the overdue amount, interest and how it is worked out, the schedule, how to pay, a contact person, that a further plan may be agreed, and the date agreed (Regulation cl 18). Monthly statements on request.</p><form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="c" value="' . h($c) . '"><input type="hidden" name="op" value="plan_end"><input type="hidden" name="plan_id" value="' . (int)$p['id'] . '"><input name="note" placeholder="Note"><button name="how" value="completed" class="small">Paid off</button> <button name="how" value="ended" class="small ghost-btn">Not kept – ended</button></form>';
        $html .= '</div>';
    }
    if ($manage && !array_filter($plans, fn($p) => in_array($p['status'], ['requested', 'agreed'], true)))
        $html .= '<form method="post" class="welcome">' . csrf_field() . '<input type="hidden" name="c" value="' . h($c) . '"><input type="hidden" name="op" value="plan_request"><h3>Record a request (on the prescribed form)</h3><label>Asked on<input type="date" name="requested_on" value="' . $today . '"></label><label>Amount ($)<input type="number" step="0.01" name="amount" value="' . h((string)round($row['overdue'], 2)) . '"></label><label>Instalment ($)<input type="number" step="0.01" name="instalment"></label><label>How often<select name="frequency"><option>monthly</option><option>fortnightly</option><option>weekly</option></select></label><label>First payment<input type="date" name="first_payment"></label><label>Interest <span class="hint">(if any, and how it is worked out)</span><input name="interest_note" placeholder="e.g. none – the NA resolved no interest"></label><p class="save"><button>Record the request</button></p></form>';
    page($c, $html);
    break;

case 'import':
    require_can('debtors.manage');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf(); $asAt = (string)($_POST['as_at'] ?? ''); $text = (string)($_POST['rows'] ?? '');
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name']) && $_FILES['file']['size'] < 2 * 1024 * 1024) $text = (string)file_get_contents($_FILES['file']['tmp_name']);
        if (!valid_date($asAt) || trim($text) === '') { flash('The date and the list, please.'); redirect(url('debtors', 'import')); }
        $rows = []; $skip = 0;
        foreach (preg_split('/\r\n|\r|\n/', $text) as $ln) {
            $c = str_getcsv($ln, str_contains($ln, "\t") ? "\t" : ','); if (count($c) < 5) { if (trim($ln) !== '') $skip++; continue; }
            [$who, $no, $iss, $due, $amt] = array_map('trim', array_slice($c, 0, 5)); $kind = strtolower(trim((string)($c[5] ?? 'other')));
            $amt = str_replace(['$', ','], '', $amt);
            $iss = ($t = strtotime(str_replace('/', '-', $iss))) ? date('Y-m-d', $t) : ''; $due = ($t = strtotime(str_replace('/', '-', $due))) ? date('Y-m-d', $t) : '';
            if ($who === '' || !is_numeric($amt) || !$iss || !$due) { $skip++; continue; }
            $rows[] = [$who, $no, in_array($kind, ['levy', 'electricity', 'workhours'], true) ? $kind : 'other', $iss, $due, (float)$amt];
        }
        if (!$rows) { flash('No rows read. Each line: contact, invoice no., issued, due, outstanding[, kind].'); redirect(url('debtors', 'import')); }
        q("INSERT INTO receivable_imports (as_at,source,rows_count,total,imported_by) VALUES (?,?,?,?,?)", [$asAt, mb_substr(trim((string)($_POST['source'] ?? '')) ?: 'Aged receivables', 0, 120), count($rows), array_sum(array_column($rows, 5)), $u['id']]);
        $iid = (int)db()->lastInsertId(); $st = db()->prepare("INSERT INTO receivables (import_id,contact,invoice_no,kind,issued,due,outstanding) VALUES (?,?,?,?,?,?,?)");
        foreach ($rows as $r) $st->execute([$iid, $r[0], $r[1], $r[2], $r[3], $r[4], $r[5]]);
        audit('debtors', 'import', 'receivable_imports', $iid, 'What is owed imported to ' . fmt_date($asAt) . ': ' . count($rows) . ' invoices, ' . bmoney(array_sum(array_column($rows, 5))));
        flash(count($rows) . ' invoices imported' . ($skip ? ", $skip lines skipped" : '') . '.'); redirect(url('debtors'));
    }
    page('Import what is owed', '<p class="lead">The aged receivables (outstanding invoices) from the accounting software, as CSV: contact, invoice no., issued, due, outstanding, and optionally the kind (levy, electricity, workhours). Each import is kept; the latest counts. Once Xero is connected, this comes in by itself.</p><form method="post" enctype="multipart/form-data" class="welcome">' . csrf_field() . '<label>Up to<input type="date" name="as_at" value="' . $today . '"></label><label>Source<input name="source" placeholder="e.g. MYOB aged receivables 30 Nov 2026"></label><label>File<input type="file" name="file" accept=".csv,.txt"></label><label>…or paste<textarea name="rows" rows="6"></textarea></label><p class="save"><button>Import</button></p></form>');
    break;

default:
    http_response_code(404); page('Not found', '<p class="empty">No such page.</p>');
}
