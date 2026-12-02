<?php
// Tax – the July–June return, PAYG instalments, and term deposits so no interest is missed.
declare(strict_types=1);
require_once __DIR__ . '/../budget/model.php';   // bmoney(), req_setting()

$u = current_user();
$today = date('Y-m-d');
require_can('tax.view');
$manage = can('tax.manage');
// tax year July–June, e.g. "2026-27"
$tyOf = fn(string $d) => ((int)substr($d, 5, 2) >= 7 ? (int)substr($d, 0, 4) : (int)substr($d, 0, 4) - 1);
$ty = (int)($_GET['ty'] ?? $_POST['ty'] ?? $tyOf($today));
$label = $ty . '–' . substr((string)($ty + 1), 2);
$from = "$ty-07-01"; $to = ($ty + 1) . '-06-30';
$rate = (float)req_setting('tax.company_rate', $from) / 100;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_can('tax.manage'); check_csrf(); $op = $_POST['op'] ?? ''; $back = url('tax', '', ['ty' => $ty]);
    if ($op === 'interest') {
        $d = (string)($_POST['received'] ?? ''); $amt = (float)($_POST['amount'] ?? 0); $src = trim((string)($_POST['source'] ?? ''));
        if (!valid_date($d) || $amt <= 0 || $src === '') { flash('Date, amount and where it came from, please.'); redirect($back); }
        q("INSERT INTO interest_receipts (received,amount,source,term_deposit_id,entered_by) VALUES (?,?,?,?,?)", [$d, $amt, mb_substr($src, 0, 120), ((int)($_POST['td'] ?? 0)) ?: null, $u['id']]);
        audit('tax', 'interest', 'interest_receipts', (int)db()->lastInsertId(), 'Interest received ' . fmt_date($d) . ': ' . bmoney($amt) . " ($src)");
    } elseif ($op === 'td') {
        $f = [trim((string)($_POST['bank'] ?? '')), (float)($_POST['amount'] ?? 0), (float)($_POST['rate'] ?? 0), (string)($_POST['start_date'] ?? ''), (string)($_POST['maturity'] ?? '')];
        if ($f[0] === '' || $f[1] <= 0 || !valid_date($f[3]) || !valid_date($f[4]) || $f[4] <= $f[3]) { flash('Bank, amount, rate, start and maturity, please.'); redirect($back); }
        q("INSERT INTO term_deposits (bank,amount,rate,start_date,maturity,entered_by) VALUES (?,?,?,?,?,?)", [...$f, $u['id']]);
        audit('tax', 'term_deposit', 'term_deposits', (int)db()->lastInsertId(), "Term deposit: {$f[0]} " . bmoney($f[1]) . " at {$f[2]}% to " . fmt_date($f[4]));
    } elseif ($op === 'td_status') {
        q("UPDATE term_deposits SET status=? WHERE id=?", [in_array($_POST['status'] ?? '', ['matured', 'rolled_over', 'closed'], true) ? $_POST['status'] : 'matured', (int)$_POST['id']]);
        audit('tax', 'term_deposit', 'term_deposits', (int)$_POST['id'], 'Term deposit marked ' . ($_POST['status'] ?? ''));
    } elseif ($op === 'payg') {
        $qn = (int)($_POST['quarter'] ?? 0);
        q("UPDATE payg_instalments SET amount=?, paid_on=?, paid_ref=? WHERE tax_year=? AND quarter=?", [($_POST['amount'] ?? '') === '' ? null : (float)$_POST['amount'], valid_date((string)($_POST['paid_on'] ?? '')) ? $_POST['paid_on'] : null, trim((string)($_POST['paid_ref'] ?? '')) ?: null, $label, $qn]);
        audit('tax', 'payg', 'payg_instalments', null, "PAYG $label Q$qn: " . (($_POST['amount'] ?? '') === '' ? '' : bmoney((float)$_POST['amount'])) . (valid_date((string)($_POST['paid_on'] ?? '')) ? ' paid ' . fmt_date($_POST['paid_on']) : ''));
    } elseif ($op === 'return') {
        q("REPLACE INTO tax_returns (tax_year,interest,other_income,tax_payable,lodged_on,method,lodged_by,note,entered_by) VALUES (?,?,?,?,?,?,?,?,?)", [$label, (float)($_POST['interest'] ?? 0), (float)($_POST['other_income'] ?? 0), (float)($_POST['tax_payable'] ?? 0), valid_date((string)($_POST['lodged_on'] ?? '')) ? $_POST['lodged_on'] : null, trim((string)($_POST['method'] ?? '')) ?: null, trim((string)($_POST['lodged_by'] ?? '')) ?: null, trim((string)($_POST['note'] ?? '')) ?: null, $u['id']]);
        audit('tax', 'return', 'tax_returns', null, "Tax return $label recorded" . (valid_date((string)($_POST['lodged_on'] ?? '')) ? ', lodged ' . fmt_date($_POST['lodged_on']) : ''));
    }
    flash('Saved.'); redirect($back);
}

// PAYG quarters exist for every tax year shown (due dates from the setting)
foreach (array_values(array_filter(array_map('trim', explode('|', req_setting('tax.payg_due', $from))))) as $i => $md) {
    $mm = (int)substr($md, 0, 2); $due = ($mm >= 7 ? $ty : $ty + 1) . '-' . $md;
    q("INSERT IGNORE INTO payg_instalments (tax_year,quarter,due) VALUES (?,?,?)", [$label, $i + 1, $due]);
}
$interest = (float)q("SELECT COALESCE(SUM(amount),0) FROM interest_receipts WHERE received BETWEEN ? AND ?", [$from, $to])->fetchColumn();
$payg = q("SELECT * FROM payg_instalments WHERE tax_year=? ORDER BY quarter", [$label])->fetchAll();
$paid = array_sum(array_map(fn($p) => $p['paid_on'] ? (float)$p['amount'] : 0, $payg));
$ret = q("SELECT * FROM tax_returns WHERE tax_year=?", [$label])->fetch() ?: null;
$alertDays = (int)req_setting('tax.td_alert_days', $today);

$html = '<p class="yeartabs">' . implode(' ', array_map(fn($t) => '<a class="btn small ' . ($t === $ty ? '' : 'ghost') . '" href="' . h(url('tax', '', ['ty' => $t])) . '">' . $t . '–' . substr((string)($t + 1), 2) . '</a>', [$tyOf($today) + 1, $tyOf($today), $tyOf($today) - 1])) . '</p>'
    . '<p class="lead">Tax year <b>' . $label . '</b> (1 July – 30 June). Only interest is assessable – levies and charges from members aren\'t (principle of mutuality). Return due by ' . fmt_date(($ty + 1) . '-' . req_setting('tax.return_due', $from)) . ' (setting).</p>';
$html .= '<div class="tiles"><div class="tile"><b>' . bmoney0($interest) . '</b><span>interest received so far</span></div><div class="tile"><b>' . bmoney0($interest * $rate) . '</b><span>tax at ' . round($rate * 100) . '% (estimate)</span></div><div class="tile"><b>' . bmoney0($paid) . '</b><span>PAYG instalments paid</span></div><div class="tile"><b>' . ($ret && $ret['lodged_on'] ? 'Lodged' : 'Not yet') . '</b><span>return ' . ($ret && $ret['lodged_on'] ? fmt_date($ret['lodged_on']) : '') . '</span></div></div>';

// term deposits
$tds = q("SELECT td.*, (SELECT COALESCE(SUM(amount),0) FROM interest_receipts r WHERE r.term_deposit_id=td.id) AS got FROM term_deposits td ORDER BY td.status='running' DESC, td.maturity")->fetchAll();
$html .= '<h2>Term deposits</h2><table><tr><th>Bank</th><th class="num">Amount</th><th class="num">Rate</th><th>Matures</th><th class="num">Interest expected</th><th class="num">Recorded</th><th></th></tr>';
foreach ($tds as $t) {
    $exp = round((float)$t['amount'] * (float)$t['rate'] / 100 * (strtotime($t['maturity']) - strtotime($t['start_date'])) / 86400 / 365, 2);
    $late = $t['maturity'] <= date('Y-m-d', strtotime("-$alertDays days")) && (float)$t['got'] < 0.01;
    $html .= '<tr><td>' . h($t['bank']) . '</td><td class="num">' . bmoney0((float)$t['amount']) . '</td><td class="num">' . (float)$t['rate'] . '%</td><td>' . fmt_date($t['maturity']) . ' ' . ($late ? '<span class="tag warn">matured – no interest recorded</span>' : ($t['status'] === 'running' && $t['maturity'] <= date('Y-m-d', strtotime('+30 days')) ? '<span class="tag">matures soon</span>' : '')) . '</td><td class="num">' . bmoney($exp) . '</td><td class="num">' . bmoney((float)$t['got']) . '</td><td>'
        . ($manage && $t['status'] === 'running' ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="ty" value="' . $ty . '"><input type="hidden" name="op" value="td_status"><input type="hidden" name="id" value="' . (int)$t['id'] . '"><select name="status"><option value="rolled_over">rolled over</option><option value="matured">matured</option><option value="closed">closed</option></select><button class="small ghost-btn">Save</button></form>' : h($t['status'])) . '</td></tr>';
}
$html .= '</table>';
if ($manage) $html .= '<details><summary>Add a term deposit</summary><form method="post" class="inline policyform">' . csrf_field() . '<input type="hidden" name="ty" value="' . $ty . '"><input type="hidden" name="op" value="td"><input name="bank" placeholder="Bank"><input type="number" step="0.01" name="amount" placeholder="Amount"><input type="number" step="0.001" name="rate" placeholder="Rate %"><input type="date" name="start_date"><input type="date" name="maturity"><button class="small">Add</button></form></details>';

// interest received
$rec = q("SELECT * FROM interest_receipts WHERE received BETWEEN ? AND ? ORDER BY received", [$from, $to])->fetchAll();
$html .= '<h2>Interest received ' . $label . '</h2>' . ($rec ? '<table><tr><th>Date</th><th>From</th><th class="num">Amount</th></tr>' . implode('', array_map(fn($r) => '<tr><td>' . fmt_date($r['received']) . '</td><td>' . h($r['source']) . '</td><td class="num">' . bmoney((float)$r['amount']) . '</td></tr>', $rec)) . '<tr><td colspan="2"><b>July–June total (for the return)</b></td><td class="num"><b>' . bmoney($interest) . '</b></td></tr></table>' : '<p class="empty">None recorded for this tax year.</p>');
if ($manage) $html .= '<form method="post" class="inline policyform">' . csrf_field() . '<input type="hidden" name="ty" value="' . $ty . '"><input type="hidden" name="op" value="interest"><input type="date" name="received" value="' . $today . '"><input type="number" step="0.01" name="amount" placeholder="Amount"><input name="source" placeholder="e.g. S10 account, monthly"><select name="td"><option value="0">– not a term deposit –</option>' . implode('', array_map(fn($t) => '<option value="' . (int)$t['id'] . '">' . h($t['bank'] . ' ' . bmoney0((float)$t['amount']) . ' to ' . fmt_date($t['maturity'])) . '</option>', $tds)) . '</select><button class="small">Add</button></form>';

// PAYG
$html .= '<h2>PAYG instalments</h2><table><tr><th>Quarter</th><th>Due</th><th class="num">Amount</th><th>Paid</th><th></th></tr>';
foreach ($payg as $p) $html .= '<tr><td>Q' . (int)$p['quarter'] . '</td><td>' . fmt_date($p['due']) . ($p['paid_on'] ? '' : ($p['due'] < $today ? ' <span class="tag warn">overdue</span>' : ($p['due'] <= date('Y-m-d', strtotime('+21 days')) ? ' <span class="tag">due soon</span>' : ''))) . '</td><td class="num">' . ($p['amount'] !== null ? bmoney((float)$p['amount']) : '–') . '</td><td>' . ($p['paid_on'] ? fmt_date($p['paid_on']) . ' ' . h((string)$p['paid_ref']) : '') . '</td><td>'
    . ($manage && !$p['paid_on'] ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="ty" value="' . $ty . '"><input type="hidden" name="op" value="payg"><input type="hidden" name="quarter" value="' . (int)$p['quarter'] . '"><input type="number" step="0.01" name="amount" placeholder="$ (from the ATO notice)" size="10" value="' . h((string)$p['amount']) . '"><input type="date" name="paid_on"><input name="paid_ref" placeholder="BPAY ref" size="8"><button class="small ghost-btn">Save</button></form>' : '') . '</td></tr>';
$html .= '</table>';

// the return
$html .= '<h2>The return</h2><ol class="checklist"><li>Interest July–June from the list above: <b>' . bmoney($interest) . '</b></li><li>Any other assessable income (finance team decision: income from non-members – hay, hall hire)</li><li>Tax at ' . round($rate * 100) . '%, less PAYG paid (' . bmoney($paid) . ')</li><li>Lodge (paper or online – finance team to decide) and record it below</li></ol>';
if ($ret) $html .= '<p class="flash">' . ($ret['lodged_on'] ? 'Lodged ' . fmt_date($ret['lodged_on']) . ' (' . h((string)$ret['method']) . ', ' . h((string)$ret['lodged_by']) . ')' : 'Prepared, not lodged') . ' – interest ' . bmoney((float)$ret['interest']) . ', tax ' . bmoney((float)$ret['tax_payable']) . ($ret['note'] ? ' · ' . h($ret['note']) : '') . '</p>';
if ($manage) $html .= '<form method="post" class="welcome">' . csrf_field() . '<input type="hidden" name="ty" value="' . $ty . '"><input type="hidden" name="op" value="return"><label>Interest declared<input type="number" step="0.01" name="interest" value="' . h((string)($ret['interest'] ?? round($interest, 2))) . '"></label><label>Other assessable income<input type="number" step="0.01" name="other_income" value="' . h((string)($ret['other_income'] ?? 0)) . '"></label><label>Tax payable<input type="number" step="0.01" name="tax_payable" value="' . h((string)($ret['tax_payable'] ?? round($interest * $rate, 2))) . '"></label><label>Lodged on<input type="date" name="lodged_on" value="' . h((string)($ret['lodged_on'] ?? '')) . '"></label><label>How<input name="method" value="' . h((string)($ret['method'] ?? '')) . '" placeholder="paper / online"></label><label>By (public officer)<input name="lodged_by" value="' . h((string)($ret['lodged_by'] ?? '')) . '"></label><label>Note<input name="note" value="' . h((string)($ret['note'] ?? '')) . '"></label><p class="save"><button>Save</button></p></form>';
page('Tax ' . $label, $html);
