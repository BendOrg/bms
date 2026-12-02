<?php
// Sapphs module: Bend's sapphires (BVLETS). The BMS lists what is due and paid; the sapphs keeper records each
// transaction in BVLETS and checks the statement quarterly. Sapphs stay out of the accounting software.
declare(strict_types=1);
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/../register/model.php';
require_once __DIR__ . '/../workhours/model.php';

$u = current_user();
$today = date('Y-m-d');
$keep = can('sapphs.keep');
$view = can('sapphs.view');
$personOpts = function (int $sel = 0): string {
    return implode('', array_map(fn($p) => '<option value="' . (int)$p['id'] . '"' . ((int)$p['id'] === $sel ? ' selected' : '') . '>' . h($p['last_name'] . ', ' . $p['first_name']) . '</option>',
        q("SELECT id, first_name, last_name FROM people WHERE carer_person_id IS NULL ORDER BY last_name, first_name")->fetchAll()));
};

switch ($a) {

// ---------------------------------------------------------------- overview
case '':
    $html = '';
    if ($view) {
        $bal = sapphs_balance(); $rec = sapphs_balance(null, true);
        $toRecord = q("SELECT COUNT(*) FROM sapphs_ledger WHERE withdrawn_at IS NULL AND bvlets_status='to_record'")->fetchColumn();
        $last = q("SELECT * FROM sapphs_reconciliations ORDER BY statement_date DESC, id DESC LIMIT 1")->fetch();
        $qt = sapphs_quarter($today);
        $html .= '<div class="tiles">' . tile((int)round($bal), 'sapphs Bend holds (BMS)') . tile((int)$toRecord, 'to record in BVLETS', $toRecord ? 'warn' : '', url('sapphs', 'record'))
            . tile($last ? (int)round((float)$last['statement_balance'] - (float)$last['bms_balance']) : 0, $last ? 'difference at the last check (' . fmt_date($last['statement_date']) . ')' : 'no statement checked yet', $last && abs((float)$last['statement_balance'] - (float)$last['bms_balance']) > 0.004 ? 'warn' : '', url('sapphs', 'reconcile')) . '</div>';
        $html .= '<div class="welcome wide spend"><h2>Bend holds ' . h(sa($bal)) . ' – how should we spend it?</h2><p>Sapphs only help when they move: they can pay members for project work (Work Contracts Policy: work hours first, then sapphs, then dollars), and spending them strengthens the local economy beyond Bend. This question goes into every finance team report.</p>'
            . ($bal !== $rec ? '<p class="hint">' . h(sa($bal - $rec)) . ' of this is still to be recorded in BVLETS.</p>' : '') . '</div>';
        $html .= '<p>' . ($keep ? '<a class="btn" href="' . h(url('sapphs', 'record')) . '">To record in BVLETS</a> <a class="btn ghost" href="' . h(url('sapphs', 'add')) . '">Add an entry</a> <a class="btn ghost" href="' . h(url('sapphs', 'wh')) . '">Charges from work hours</a> ' : '')
            . '<a class="btn ghost" href="' . h(url('sapphs', 'reconcile')) . '">Check the BVLETS statement</a> <a class="btn ghost" href="' . h(url('sapphs', 'choices')) . '">Who pays in sapphs</a></p>';

        // quarter report
        $mv = sapphs_movements($qt['start'], $qt['end']);
        $open = sapphs_balance(date('Y-m-d', strtotime($qt['start'] . ' -1 day')));
        $html .= '<h2>This quarter (' . h($qt['label']) . ')</h2><table class="kv"><tr><td>Opening</td><td class="num">' . h(sa($open)) . '</td></tr>';
        foreach (SAPPHS_KINDS as $k => $lbl) if (isset($mv[$k]) && $k !== 'opening') $html .= '<tr><td>' . h($lbl) . ' (' . $mv[$k]['n'] . ')</td><td class="num">' . h(sa($mv[$k]['amount'])) . '</td></tr>';
        $html .= '<tr><td><b>Closing</b></td><td class="num"><b>' . h(sa(sapphs_balance($qt['end']))) . '</b></td></tr></table>'
            . '<p><a class="btn small ghost" href="' . h(url('sapphs', 'report', ['from' => $qt['start'], 'to' => $qt['end']])) . '">Download the quarter (CSV) for the finance team report</a></p>';

        $rows = q("SELECT l.*, p.first_name, p.last_name FROM sapphs_ledger l LEFT JOIN people p ON p.id=l.person_id ORDER BY l.tx_date DESC, l.id DESC LIMIT 60")->fetchAll();
        $html .= '<h2>Latest entries</h2><table><tr><th>Date</th><th>What</th><th>Who</th><th class="num">Sapphs</th><th>BVLETS</th></tr>';
        foreach ($rows as $r) {
            $html .= '<tr' . ($r['withdrawn_at'] ? ' class="past"' : '') . '><td>' . fmt_date($r['tx_date']) . '</td><td>' . h(SAPPHS_KINDS[$r['kind']]) . '<br><span class="hint">' . h($r['description']) . ($r['decision_ref'] ? ' · ' . h($r['decision_ref']) : '') . ($r['withdrawn_at'] ? ' · withdrawn: ' . h((string)$r['withdrawn_reason']) : '') . '</span></td><td>' . h(trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: '–') . '</td><td class="num">' . h(sa((float)$r['amount'])) . '</td><td>'
                . ($r['withdrawn_at'] ? '' : ($r['bvlets_status'] === 'recorded' ? '<span class="tag ok">recorded' . ($r['bvlets_ref'] ? ' · ' . h($r['bvlets_ref']) : '') . '</span>' : '<span class="tag warn">to record</span>')) . '</td></tr>';
        }
        $html .= '</table>';
    }
    // a neighbour's own sapphs
    if (!empty($u['person_id'])) {
        $c = payment_choice((int)$u['person_id'], $today);
        $mine = q("SELECT * FROM sapphs_ledger WHERE person_id=? AND withdrawn_at IS NULL ORDER BY tx_date DESC", [$u['person_id']])->fetchAll();
        $html .= '<h2>Your sapphs</h2><p>You pay for hours not worked in <b>' . ($c['currency'] === 'sapphs' ? 'sapphs' : 'dollars') . '</b>' . ($c['lets_account'] ? ' (BVLETS account ' . h($c['lets_account']) . ')' : '') . '. <a href="' . h(url('sapphs', 'choice')) . '">Change</a></p>';
        if ($mine) {
            $html .= '<table><tr><th>Date</th><th>What</th><th class="num">Sapphs</th><th></th></tr>';
            foreach ($mine as $r) $html .= '<tr><td>' . fmt_date($r['tx_date']) . '</td><td>' . h($r['description']) . '</td><td class="num">' . h(sa(abs((float)$r['amount']))) . ' ' . ((float)$r['amount'] > 0 ? 'to Bend' : 'to you') . '</td><td>' . ($r['bvlets_status'] === 'recorded' ? '<span class="tag ok">done in BVLETS</span>' : '<span class="tag warn">the sapphs keeper will record it</span>') . '</td></tr>';
            $html .= '</table>';
        }
        $html .= '<p class="hint">Sapphs are the Bega Valley LETS currency (BVLETS). In LETS the one who is owed records the transaction, so Bend\'s sapphs keeper takes sapphs owed to Bend from your account – you don\'t need to do anything. New to sapphs? Ask the finance team about the next LETS workshop.</p>';
    }
    page('Sapphs', $html ?: '<p class="empty">Nothing here for your access level.</p>');
    break;

// ---------------------------------------------------------------- to record in BVLETS
case 'record':
    require_can('sapphs.view');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_can('sapphs.keep'); check_csrf();
        $e = q("SELECT * FROM sapphs_ledger WHERE id=? AND bvlets_status='to_record' AND withdrawn_at IS NULL", [(int)($_POST['id'] ?? 0)])->fetch();
        $ref = trim((string)($_POST['bvlets_ref'] ?? ''));
        if (!$e || $ref === '') { flash('Please give the BVLETS transaction number or date.'); redirect(url('sapphs', 'record')); }
        q("UPDATE sapphs_ledger SET bvlets_status='recorded', bvlets_ref=?, recorded_by=?, recorded_at=NOW() WHERE id=?", [mb_substr($ref, 0, 60), $u['id'], $e['id']]);
        audit('sapphs', 'recorded', 'sapphs_ledger', (int)$e['id'], 'Recorded in BVLETS (' . $ref . '): ' . sa((float)$e['amount']) . ' – ' . $e['description']);
        // BVLETS takes its levy on transactions – as a policy setting, so a change in BVLETS' rules is a setting, not code
        $pct = (float)req_setting('lets.levy_percent', $e['tx_date']); $on = req_setting('lets.levy_on', $e['tx_date']);
        if ($pct > 0 && in_array($e['kind'], ['wh_shortfall', 'charge', 'work_contract'], true) && ($on === 'both' || ($on === 'received' && (float)$e['amount'] > 0))) {
            $levy = -round(abs((float)$e['amount']) * $pct / 100, 2);
            if ($levy != 0) sapphs_add(['tx_date' => $e['tx_date'], 'kind' => 'levy', 'person_id' => null, 'amount' => $levy, 'description' => rtrim(rtrim(number_format($pct, 2), '0'), '.') . '% BVLETS levy on entry ' . $e['id'], 'bvlets_status' => 'recorded', 'bvlets_ref' => $ref, 'related_id' => $e['id']], $u);
        }
        flash('Marked as recorded in BVLETS.');
        redirect(url('sapphs', 'record'));
    }
    $rows = q("SELECT l.*, p.first_name, p.last_name FROM sapphs_ledger l LEFT JOIN people p ON p.id=l.person_id WHERE l.bvlets_status='to_record' AND l.withdrawn_at IS NULL ORDER BY l.tx_date, l.id")->fetchAll();
    $html = '<p class="lead">Each line still has to be entered in BVLETS (Bend NA log-in). In LETS the one owed records the transaction: for sapphs owed <b>to Bend</b>, the sapphs keeper takes them from the member\'s account; for sapphs Bend <b>pays</b> (work contracts), the member records it and the sapphs keeper ticks it off once it shows on Bend\'s statement.</p>';
    if (!$rows) $html .= '<p class="empty">Nothing to record – all done.</p>';
    else {
        $html .= '<table><tr><th>Date</th><th>Member</th><th>BVLETS account</th><th>What</th><th class="num">Sapphs</th><th></th></tr>';
        foreach ($rows as $r) {
            $acct = $r['person_id'] ? payment_choice((int)$r['person_id'], $today)['lets_account'] : null;
            $html .= '<tr><td>' . fmt_date($r['tx_date']) . '</td><td>' . h(trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: '–') . '</td><td>' . ($acct ? h($acct) : ($r['person_id'] ? '<span class="tag warn">missing</span>' : '–')) . '</td><td>' . h($r['description']) . '</td><td class="num">' . h(sa((float)$r['amount'])) . '<br><span class="hint">' . ((float)$r['amount'] > 0 ? 'to Bend – you record it' : 'Bend pays – they record it') . '</span></td><td>'
                . ($keep ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input name="bvlets_ref" placeholder="BVLETS no. or date" size="12"><button class="small">Recorded</button></form> <form method="post" action="' . h(url('sapphs', 'withdraw')) . '" class="inline">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input name="reason" placeholder="Why withdraw" size="10"><button class="small ghost-btn">Withdraw</button></form>' : '') . '</td></tr>';
        }
        $html .= '</table>';
    }
    page('To record in BVLETS', $html);
    break;

// ---------------------------------------------------------------- add an entry
case 'add':
    require_can('sapphs.keep');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $kind = (string)($_POST['kind'] ?? ''); $amt = abs((float)str_replace(',', '.', (string)($_POST['amount'] ?? '0')));
        $date = (string)($_POST['tx_date'] ?? ''); $desc = trim((string)($_POST['description'] ?? '')); $ref = trim((string)($_POST['decision_ref'] ?? ''));
        $dir = (string)($_POST['direction'] ?? 'in');
        $err = !isset(SAPPHS_KINDS[$kind]) || $kind === 'wh_shortfall' ? 'Please choose what kind of entry it is (hours not worked come from the work-hours period).'
            : (!valid_date($date) || $date > $today ? 'Please give the date (not in the future).'
            : ($amt <= 0 ? 'Please give the amount in sapphs.'
            : ($desc === '' ? 'Please say what it was for.'
            : (in_array($kind, ['work_contract', 'adjustment', 'opening'], true) && $ref === '' ? 'Work contracts, adjustments and the opening balance need the decision or document they rest on (e.g. "SFG + CC approval 12 Jan 2027", "BVLETS statement 30 Apr 2027").' : ''))));
        if ($kind === 'opening' && q("SELECT COUNT(*) FROM sapphs_ledger WHERE kind='opening' AND withdrawn_at IS NULL")->fetchColumn()) $err = 'There is already an opening balance – withdraw it first if it was wrong.';
        if ($err) { flash($err); redirect(url('sapphs', 'add')); }
        $sign = SAPPHS_SIGN[$kind] ?: ($dir === 'out' ? -1 : 1);
        sapphs_add(['tx_date' => $date, 'kind' => $kind, 'person_id' => ((int)($_POST['person_id'] ?? 0)) ?: null, 'amount' => $sign * $amt, 'description' => $desc, 'decision_ref' => $ref ?: null,
                    'project_id' => ((int)($_POST['project_id'] ?? 0)) ?: null, 'bvlets_status' => in_array($kind, ['levy', 'membership', 'opening'], true) ? 'recorded' : 'to_record'], $u);
        flash('Saved.' . (in_array($kind, ['levy', 'membership', 'opening'], true) ? ' (Already in BVLETS – nothing to record.)' : ' It\'s on the "to record in BVLETS" list.'));
        redirect(url('sapphs'));
    }
    $projOpts = implode('', array_map(fn($pr) => '<option value="' . (int)$pr['id'] . '">' . h($pr['g'] . ': ' . $pr['name']) . '</option>', q("SELECT p.id, p.name, g.name AS g FROM projects p JOIN groups_tree g ON g.id=p.group_id ORDER BY g.name, p.name")->fetchAll()));
    $kinds = implode('', array_map(fn($k, $v) => $k === 'wh_shortfall' ? '' : '<option value="' . $k . '">' . h($v) . '</option>', array_keys(SAPPHS_KINDS), SAPPHS_KINDS));
    $html = '<form method="post" class="welcome">' . csrf_field()
        . '<label>What<select name="kind"><option value="">– choose –</option>' . $kinds . '</select></label>'
        . '<label>Date<input type="date" name="tx_date" value="' . $today . '" max="' . $today . '"></label>'
        . '<label>Member <span class="hint">(if any)</span><select name="person_id"><option value="0">–</option>' . $personOpts() . '</select></label>'
        . '<label>Sapphs<input type="number" name="amount" step="0.01" min="0.01"></label>'
        . '<label>Adjustments only: direction<select name="direction"><option value="in">to Bend (+)</option><option value="out">from Bend (−)</option></select></label>'
        . '<label>What it was for<input name="description" placeholder="e.g. 10 hay bales; slashing the north paddock"></label>'
        . '<label>Project <span class="hint">(work contracts – for project reports)</span><select name="project_id"><option value="0">–</option>' . $projOpts . '</select></label>'
        . '<label>Decision or document <span class="hint">(needed for work contracts, adjustments, opening balance)</span><input name="decision_ref" placeholder="e.g. SFG + CC approval 12 Jan 2027"></label>'
        . '<p class="save"><button>Save</button></p></form>'
        . '<p class="hint">Work contracts follow the Work Contracts Policy: approved by the focus group and then the CC. Levies and the membership fee are charged by BVLETS itself, so they\'re saved as already recorded.</p>';
    page('Add a sapphs entry', $html);
    break;

// ---------------------------------------------------------------- charges from a work-hours period
case 'wh':
    require_can('sapphs.view');
    $cur = wh_period($today);
    $start = (string)($_GET['p'] ?? $_POST['p'] ?? wh_previous_period($cur)['start']);
    $p = valid_date($start) ? wh_period($start) : wh_previous_period($cur);
    $lines = array_values(array_filter(wh_billing_lines($p), fn($bl) => $bl['currency'] === 'sapphs'));
    $exists = fn($pid) => (bool)q("SELECT COUNT(*) FROM sapphs_ledger WHERE kind='wh_shortfall' AND person_id=? AND period_start=? AND withdrawn_at IS NULL", [$pid, $p['start']])->fetchColumn();
    $open = $p['end'] >= $today;   // charges only once a period has ended
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_can('sapphs.keep'); check_csrf();
        if ($open) { flash('This period hasn\'t ended yet – charges are made after ' . fmt_date($p['end']) . '.'); redirect(url('sapphs', 'wh', ['p' => $p['start']])); }
        $n = 0;
        foreach ($lines as $bl) {
            if (!$bl['payer_id'] || $exists($bl['payer_id'])) continue;   // never twice for the same person and period
            sapphs_add(['tx_date' => min($today, date('Y-m-d', strtotime($p['end'] . ' +1 day'))), 'kind' => 'wh_shortfall', 'person_id' => $bl['payer_id'], 'amount' => $bl['sapphs'], 'description' => 'Work hours ' . $p['label'] . ', ' . $bl['desc'] . ' × Sa' . fmt_h(req_num('wh.rate_sapphs', $p['start'])), 'period_start' => $p['start']], $u);
            $n++;
        }
        flash($n ? "$n sapphs charge" . ($n === 1 ? '' : 's') . ' created – now on the "to record in BVLETS" list.' : 'Nothing new to create.');
        redirect(url('sapphs', 'wh', ['p' => $p['start']]));
    }
    $periods = [$cur]; for ($i = 0; $i < 3; $i++) $periods[] = wh_previous_period(end($periods));
    $html = '<form method="get" class="bar"><input type="hidden" name="m" value="sapphs"><input type="hidden" name="a" value="wh"><select name="p" onchange="this.form.submit()">'
        . implode('', array_map(fn($pp) => '<option value="' . $pp['start'] . '"' . ($pp['start'] === $p['start'] ? ' selected' : '') . '>' . h($pp['label']) . '</option>', $periods)) . '</select></form>'
        . '<p class="lead">Payers who chose sapphs for ' . h($p['label']) . ' (their choice on ' . fmt_date($p['end']) . '). They\'re left out of the Xero file; here their charges go onto the "to record in BVLETS" list. Rate: Sa' . fmt_h(req_num('wh.rate_sapphs', $p['start'])) . ' per hour (policy setting).</p>';
    if (!$lines) $html .= '<p class="empty">Nobody paying in sapphs is short of hours in this period.</p>';
    else {
        $html .= '<table><tr><th>Payer</th><th>What</th><th class="num">Hours</th><th class="num">Sapphs</th><th></th></tr>';
        $new = 0;
        foreach ($lines as $bl) { $done = $bl['payer_id'] && $exists($bl['payer_id']); if (!$done) $new++;
            $html .= '<tr><td>' . h($bl['payer']) . '</td><td>' . h($bl['desc']) . '</td><td class="num">' . fmt_h($bl['hours']) . '</td><td class="num">' . h(sa($bl['sapphs'])) . '</td><td>' . ($done ? '<span class="tag ok">charge created</span>' : '') . '</td></tr>'; }
        $html .= '</table>';
        if ($open) $html .= '<p class="flash">This period runs until ' . fmt_date($p['end']) . ' – the list can still change. Charges are made once it has ended.</p>';
        elseif ($keep && $new) $html .= '<form method="post">' . csrf_field() . '<input type="hidden" name="p" value="' . h($p['start']) . '"><p><button>Create ' . $new . ' sapphs charge' . ($new === 1 ? '' : 's') . '</button> <span class="hint">Check the possible double entries for the period first.</span></p></form>';
    }
    page('Sapphs charges from work hours', $html);
    break;

// ---------------------------------------------------------------- quarterly check against the BVLETS statement
case 'reconcile':
    require_can('sapphs.view');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_can('sapphs.keep'); check_csrf();
        $d = (string)($_POST['statement_date'] ?? ''); $bal = (float)str_replace(',', '.', (string)($_POST['statement_balance'] ?? ''));
        $note = trim((string)($_POST['note'] ?? ''));
        if (!valid_date($d) || $d > $today || ($_POST['statement_balance'] ?? '') === '') { flash('Please give the statement date and Bend\'s balance on it.'); redirect(url('sapphs', 'reconcile')); }
        $bms = sapphs_balance($d, true);
        if (abs($bal - $bms) > 0.004 && $note === '') { flash('The statement (' . sa($bal) . ') and the BMS (' . sa($bms) . ') differ by ' . sa($bal - $bms) . '. Please find the difference, or say what it is.'); redirect(url('sapphs', 'reconcile')); }
        q("INSERT INTO sapphs_reconciliations (statement_date,statement_balance,bms_balance,note,checked_by) VALUES (?,?,?,?,?)", [$d, $bal, $bms, $note ?: null, $u['id']]);
        audit('sapphs', 'reconcile', 'sapphs_reconciliations', (int)db()->lastInsertId(), 'BVLETS statement ' . fmt_date($d) . ': ' . sa($bal) . ', BMS ' . sa($bms) . (abs($bal - $bms) > 0.004 ? ', difference ' . sa($bal - $bms) . ' (' . $note . ')' : ', agrees'));
        flash(abs($bal - $bms) > 0.004 ? 'Saved with the difference explained.' : 'Agrees – saved.');
        redirect(url('sapphs', 'reconcile'));
    }
    $html = '<p class="lead">Each quarter (with the GM report): print or download Bend\'s BVLETS statement, then compare its closing balance with what the BMS shows as recorded on that day. A difference needs finding – usually a transaction not yet ticked off, or a levy or fee not entered.</p>';
    if ($keep) $html .= '<form method="post" class="welcome">' . csrf_field() . '<label>Statement date<input type="date" name="statement_date" value="' . $today . '" max="' . $today . '"></label><label>Bend\'s balance on the statement (Sa)<input type="number" step="0.01" name="statement_balance"></label><label>If it differs, why <span class="hint">(e.g. "Sa6 levy not yet entered")</span><input name="note"></label><p class="save"><button>Check and save</button></p><p class="hint">BMS balance recorded in BVLETS up to today: <b>' . h(sa(sapphs_balance($today, true))) . '</b></p></form>';
    $rows = q("SELECT r.*, us.username FROM sapphs_reconciliations r LEFT JOIN users us ON us.id=r.checked_by ORDER BY r.statement_date DESC, r.id DESC")->fetchAll();
    $html .= '<h2>Checks so far</h2><table><tr><th>Statement</th><th class="num">BVLETS</th><th class="num">BMS</th><th class="num">Difference</th><th>Note</th><th>Checked by</th></tr>';
    if (!$rows) $html .= '<tr><td colspan="6" class="empty">No checks yet.</td></tr>';
    foreach ($rows as $r) { $dif = (float)$r['statement_balance'] - (float)$r['bms_balance'];
        $html .= '<tr><td>' . fmt_date($r['statement_date']) . '</td><td class="num">' . h(sa((float)$r['statement_balance'])) . '</td><td class="num">' . h(sa((float)$r['bms_balance'])) . '</td><td class="num">' . (abs($dif) > 0.004 ? '<span class="tag warn">' . h(sa($dif)) . '</span>' : '<span class="tag ok">agrees</span>') . '</td><td>' . h((string)$r['note']) . '</td><td>' . h((string)$r['username']) . '</td></tr>'; }
    page('Check the BVLETS statement', $html . '</table>');
    break;

// ---------------------------------------------------------------- dollars or sapphs
case 'choice':
    $pid = (int)($_GET['person'] ?? $_POST['person'] ?? 0);
    $staff = can('register.edit') || $keep;
    if (!$pid || !$staff) $pid = (int)($u['person_id'] ?? 0);
    if (!$pid) { page('Dollars or sapphs', '<p class="empty">Your log-in isn\'t linked to a person.</p>'); break; }
    $c = payment_choice($pid, $today);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $cur = ($_POST['currency'] ?? '') === 'sapphs' ? 'sapphs' : 'dollars';
        $acct = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['lets_account'] ?? '')));
        if ($cur === 'sapphs' && $acct === '') { flash('Please give the BVLETS account number, so the sapphs keeper can record it.'); redirect(url('sapphs', 'choice', ['person' => $pid])); }
        q("INSERT INTO payment_choices (person_id,currency,lets_account,from_date,entered_by) VALUES (?,?,?,?,?)", [$pid, $cur, $acct ?: null, $today, $u['id']]);
        audit('sapphs', 'choice', 'payment_choices', (int)db()->lastInsertId(), person_name($pid) . ' pays for hours not worked in ' . $cur . ' from ' . fmt_date($today), ['currency' => $c['currency']], ['currency' => $cur]);
        flash('Saved. It applies to periods ending from today.');
        redirect($staff && $pid !== (int)($u['person_id'] ?? 0) ? url('sapphs', 'choices') : url('sapphs'));
    }
    $html = '<form method="post" class="welcome">' . csrf_field() . '<input type="hidden" name="person" value="' . $pid . '"><p><b>' . h(person_name($pid)) . '</b></p>'
        . '<p>How to pay for work hours not done (Work Contributions Policy: $' . fmt_h(req_num('wh.rate_dollars', $today)) . ' or Sa' . fmt_h(req_num('wh.rate_sapphs', $today)) . ' per hour):</p>'
        . '<label class="check"><input type="radio" name="currency" value="dollars"' . ($c['currency'] === 'dollars' ? ' checked' : '') . '> Dollars <span class="hint">(an invoice)</span></label>'
        . '<label class="check"><input type="radio" name="currency" value="sapphs"' . ($c['currency'] === 'sapphs' ? ' checked' : '') . '> Sapphs <span class="hint">(the sapphs keeper takes them from your BVLETS account)</span></label>'
        . '<label>BVLETS account number <span class="hint">(for sapphs)</span><input name="lets_account" value="' . h((string)$c['lets_account']) . '" placeholder="e.g. BVCE1234"></label>'
        . '<p class="save"><button>Save</button></p></form>';
    $hist = q("SELECT pc.*, us.username FROM payment_choices pc LEFT JOIN users us ON us.id=pc.entered_by WHERE pc.person_id=? ORDER BY pc.from_date DESC, pc.id DESC", [$pid])->fetchAll();
    if ($hist) { $html .= '<h2>History</h2><table><tr><th>From</th><th>Pays in</th><th>Entered by</th></tr>'; foreach ($hist as $hr) $html .= '<tr><td>' . fmt_date($hr['from_date']) . '</td><td>' . h($hr['currency']) . '</td><td>' . h((string)$hr['username']) . '</td></tr>'; $html .= '</table>'; }
    page('Dollars or sapphs', $html);
    break;

case 'choices':
    if (!$view && !can('register.edit')) require_can('sapphs.view');
    $rows = q("SELECT p.id, p.first_name, p.last_name, pc.lets_account, pc.from_date FROM payment_choices pc JOIN people p ON p.id=pc.person_id
               WHERE pc.id=(SELECT pc2.id FROM payment_choices pc2 WHERE pc2.person_id=pc.person_id AND pc2.from_date<=? ORDER BY pc2.from_date DESC, pc2.id DESC LIMIT 1) AND pc.currency='sapphs' ORDER BY p.last_name", [$today])->fetchAll();
    $html = '<p class="lead">Everyone not listed pays in dollars (the default). People change their own choice on their Sapphs page; the Secretary or sapphs keeper can change it for someone.</p><table><tr><th>Person</th><th>BVLETS account</th><th>Since</th><th></th></tr>';
    if (!$rows) $html .= '<tr><td colspan="4" class="empty">Nobody pays in sapphs yet.</td></tr>';
    foreach ($rows as $r) $html .= '<tr><td>' . h($r['first_name'] . ' ' . $r['last_name']) . '</td><td>' . h((string)$r['lets_account']) . '</td><td>' . fmt_date($r['from_date']) . '</td><td>' . (can('register.edit') || $keep ? '<a class="btn small ghost" href="' . h(url('sapphs', 'choice', ['person' => $r['id']])) . '">Change</a>' : '') . '</td></tr>';
    $html .= '</table>';
    if (can('register.edit') || $keep) $html .= '<form method="get" class="bar"><input type="hidden" name="m" value="sapphs"><input type="hidden" name="a" value="choice"><select name="person"><option value="">– someone else –</option>' . $personOpts() . '</select><button class="small">Set their choice</button></form>';
    page('Who pays in sapphs', $html);
    break;

// ---------------------------------------------------------------- withdraw an entry (never deleted)
case 'withdraw':
    require_can('sapphs.keep');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect(url('sapphs'));
    check_csrf();
    $e = q("SELECT * FROM sapphs_ledger WHERE id=? AND withdrawn_at IS NULL", [(int)($_POST['id'] ?? 0)])->fetch();
    $reason = trim((string)($_POST['reason'] ?? ''));
    if (!$e || $reason === '') { flash('Please give a reason.'); redirect(url('sapphs')); }
    if ($e['bvlets_status'] === 'recorded') { flash('This one is already in BVLETS – reverse it with an adjustment instead, so the BMS and the statement still agree.'); redirect(url('sapphs')); }
    q("UPDATE sapphs_ledger SET withdrawn_at=NOW(), withdrawn_by=?, withdrawn_reason=? WHERE id=?", [$u['id'], mb_substr($reason, 0, 160), $e['id']]);
    audit('sapphs', 'withdraw', 'sapphs_ledger', (int)$e['id'], 'Sapphs entry withdrawn (' . sa((float)$e['amount']) . ', ' . $e['description'] . '): ' . $reason);
    flash('Withdrawn.');
    redirect(url('sapphs', 'record'));
    break;

// ---------------------------------------------------------------- quarter report (CSV)
case 'report':
    require_can('sapphs.view');
    $from = valid_date((string)($_GET['from'] ?? '')) ? $_GET['from'] : sapphs_quarter($today)['start'];
    $to = valid_date((string)($_GET['to'] ?? '')) ? $_GET['to'] : sapphs_quarter($today)['end'];
    audit('sapphs', 'export', 'sapphs_ledger', null, "Sapphs report downloaded: $from to $to");
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="sapphs_' . $from . '_to_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    $open = sapphs_balance(date('Y-m-d', strtotime("$from -1 day"))); $close = sapphs_balance($to);
    fputcsv($out, ['Bend NA sapphs (BVLETS)', "$from to $to"]);
    fputcsv($out, ['Opening balance', number_format($open, 2, '.', '')]);
    foreach (sapphs_movements($from, $to) as $k => $m) if ($k !== 'opening') fputcsv($out, [SAPPHS_KINDS[$k] . ' (' . $m['n'] . ')', number_format($m['amount'], 2, '.', '')]);
    fputcsv($out, ['Closing balance', number_format($close, 2, '.', '')]);
    fputcsv($out, ['How should we spend it?', '']);
    fputcsv($out, []);
    fputcsv($out, ['Date', 'Kind', 'Member', 'Description', 'Project', 'Decision', 'Sapphs', 'BVLETS', 'BVLETS ref']);
    foreach (q("SELECT l.*, p.first_name, p.last_name, pr.name AS proj FROM sapphs_ledger l LEFT JOIN people p ON p.id=l.person_id LEFT JOIN projects pr ON pr.id=l.project_id WHERE l.withdrawn_at IS NULL AND l.tx_date BETWEEN ? AND ? ORDER BY l.tx_date, l.id", [$from, $to])->fetchAll() as $r)
        fputcsv($out, [$r['tx_date'], SAPPHS_KINDS[$r['kind']], trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')), $r['description'], $r['proj'], $r['decision_ref'], number_format((float)$r['amount'], 2, '.', ''), $r['bvlets_status'], $r['bvlets_ref']]);
    exit;

default:
    http_response_code(404);
    page('Not found', '<p class="empty">No such page.</p>');
}
