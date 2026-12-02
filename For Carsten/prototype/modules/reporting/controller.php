<?php
// Reporting – the GM pack in one page, plus the inputs it needs.
declare(strict_types=1);
require_once __DIR__ . '/model.php';

$u = current_user();
$today = date('Y-m-d');
require_can('report.view');
$manage = can('report.manage');
$years = q("SELECT * FROM budget_years WHERE status IN ('adopted','closed') ORDER BY start_date DESC")->fetchAll();
$yid = (int)($_GET['year'] ?? $_POST['year'] ?? ($years[0]['id'] ?? 0));
$y = $yid ? budget_year($yid) : null;
if (!$y) { page('Reporting', '<p class="empty">No adopted budget year yet.</p>'); return; }
$tabs = '<p class="yeartabs noprint">' . implode(' ', array_map(fn($yy) => '<a class="btn small ' . ((int)$yy['id'] === (int)$y['id'] ? '' : 'ghost') . '" href="' . h(url('reporting', $a ?: '', ['year' => $yy['id']])) . '">' . h($yy['fy']) . '</a>', $years)) . '</p>';
$rules = ['fund_balance' => 'in proportion to each fund\'s opening balance', 'where_earned' => 'to the fund where it was earned'];

switch ($a) {

case '':
    $r = report_funds($y);
    $html = $tabs . '<div class="gmpack"><p class="lead"><b>' . h($y['fy']) . '</b> (' . fmt_date($y['start_date']) . ' – ' . fmt_date($y['end_date']) . ') · figures to <b>' . ($r['as_at'] ? fmt_date($r['as_at']) : '–') . '</b> (latest import from the accounts)</p>';
    foreach ($r['missing_openings'] as $m) $html .= '<p class="flash block noprint">Opening balance missing for ' . h($r['funds'][$m]['name']) . ' – enter it under "Opening balances".</p>';
    if ($r['unmapped']) $html .= '<p class="flash block noprint">Accounts not yet assigned to a fund: ' . h(implode(', ', array_keys($r['unmapped']))) . ' – see "Accounts and funds".</p>';

    // 1. funds
    $html .= '<h2>1. The funds</h2><table><tr><th>Fund</th><th class="num">Opening</th><th class="num">Money in</th><th class="num">Money out</th><th class="num">Interest share</th><th class="num">Now</th></tr>';
    $t = ['o' => 0, 'i' => 0, 'x' => 0, 'n' => 0, 'c' => 0];
    foreach ($r['funds'] as $f) { $html .= '<tr><td>' . h($f['name']) . '</td><td class="num">' . ($f['opening'] === null ? '–' : bmoney0($f['opening'])) . '</td><td class="num">' . bmoney0($f['in']) . '</td><td class="num">' . bmoney0($f['out']) . '</td><td class="num">' . bmoney0($f['interest']) . '</td><td class="num"><b>' . ($f['closing'] === null ? '–' : bmoney0($f['closing'])) . '</b></td></tr>';
        $t['o'] += (float)$f['opening']; $t['i'] += $f['in']; $t['x'] += $f['out']; $t['n'] += $f['interest']; $t['c'] += (float)$f['closing']; }
    $html .= '<tr><td><b>Total</b></td><td class="num">' . bmoney0($t['o']) . '</td><td class="num">' . bmoney0($t['i']) . '</td><td class="num">' . bmoney0($t['x']) . '</td><td class="num">' . bmoney0($t['n']) . '</td><td class="num"><b>' . bmoney0($t['c']) . '</b></td></tr></table>';
    if ($r['check']) { $d = $r['check']['difference'];
        $html .= '<p class="' . (abs($d) < 1 ? 'flash ok-flash' : 'flash block') . '">Check: funds ' . bmoney($r['check']['funds']) . ' = net assets excluding sapphs ' . bmoney($r['check']['net']) . ' (balance sheet ' . fmt_date($r['check']['as_at']) . ') → ' . (abs($d) < 1 ? '<b>OK</b>' : '<b>difference ' . bmoney($d) . '</b> – find it before the GM') . '</p>'; }
    else $html .= '<p class="hint">No balance-sheet figures entered yet for the "funds = net assets" check.</p>';

    // 2. interest
    $html .= '<h2>2. Interest, shared by the written rule</h2><table class="kv"><tr><td>Interest received</td><td>' . bmoney($r['interest']) . '</td></tr><tr><td>Set aside for tax (' . round($r['tax_pct'] * 100) . '%)</td><td>' . bmoney($r['tax']) . '</td></tr><tr><td>Shared ' . h($rules[$r['rule']] ?? $r['rule']) . '</td><td>' . bmoney($r['to_share']) . '</td></tr></table>'
        . '<p class="hint">Proposed journal: ' . implode(' · ', array_map(fn($f) => h($f['name']) . ' ' . bmoney($f['interest']), $r['funds'])) . ' · Income tax payable ' . bmoney($r['tax']) . '. Rule and rate are policy settings (<code>report.interest_share</code>, <code>report.interest_tax_percent</code>) – adopted with the budget.</p>';

    // 3. budget against actual
    $c = budget_compute((int)$y['id']);
    $html .= '<h2>3. Spending against the budget</h2><table><tr><th>Group</th><th class="num">Budget now</th><th class="num">Spent</th><th class="num">%</th></tr>';
    foreach ($c['groups'] as $g) { if ($g['current'] <= 0) continue; $p = $g['current'] > 0 ? round($g['actual'] / $g['current'] * 100) : 0;
        $html .= '<tr><td>' . h($g['name']) . '</td><td class="num">' . bmoney0($g['current']) . '</td><td class="num">' . bmoney0($g['actual']) . '</td><td class="num">' . ($p > 100 ? '<span class="tag warn">' . $p . '%</span>' : $p . '%') . '</td></tr>'; }
    $html .= '</table><p class="hint">Where the levy goes: ' . implode(' · ', array_filter(array_map(fn($code, $t2) => $c['funds'][$code]['levied'] ? h($c['funds'][$code]['name']) . ' levy ' . bmoney0($t2['levy']) : null, array_keys($c['totals']), $c['totals']))) . ' (as adopted).</p>';

    // 4. owed to Bend (no names)
    $html .= '<h2>4. Money owed to Bend</h2>';
    if (module_on('debtors') && is_file(__DIR__ . '/../debtors/model.php')) { require_once __DIR__ . '/../debtors/model.php'; $s = debtors_summary($r['as_at'] ?: $today);
        $html .= '<table class="kv"><tr><td>Owed in total</td><td>' . bmoney($s['total']) . ' by ' . $s['households'] . ' households</td></tr><tr><td>Overdue more than 90 days</td><td>' . bmoney($s['over90']) . '</td></tr><tr><td>Under a payment plan</td><td>' . bmoney($s['on_plan']) . '</td></tr>'
            . '<tr><td>What it costs everyone</td><td>about ' . bmoney($s['cost_per_year']) . ' a year in interest forgone (at ' . h((string)req_setting('debtors.forgone_rate', $today)) . '%)</td></tr></table><p class="hint">No names – the totals only (Level 2 answer 7).</p>'; }
    else $html .= '<p class="empty">Comes from the Money owed module.</p>';

    // 5. capital works, sapphs, electricity
    $html .= '<h2>5. Capital works, sapphs, electricity</h2><table class="kv">';
    if (module_on('capitalworks')) { require_once __DIR__ . '/../capitalworks/model.php'; $cw = cw_compute($y); $html .= '<tr><td>Capital works</td><td>replacement cost ' . bmoney0($cw['tot']['repl']) . ', provided ' . bmoney0($cw['tot']['provided']) . '; ' . count(array_filter($cw['rows'], fn($x) => $x['state'] !== 'ok')) . ' assets to look at</td></tr>'; }
    if (module_on('sapphs')) { require_once __DIR__ . '/../sapphs/model.php'; $html .= '<tr><td>Sapphs</td><td>Bend holds ' . h(sa(sapphs_balance($r['as_at'] ?: $today))) . ' – <b>how should we spend it?</b></td></tr>'; }
    $q = q("SELECT * FROM elec_quarters WHERE status='signed_off' ORDER BY read_date DESC LIMIT 1")->fetch();
    if ($q) { $res = json_decode($q['snapshot_json'], true)['result'] ?? [];
        $html .= '<tr><td>Electricity (' . h($q['label']) . ')</td><td>Origin ' . bmoney((float)($res['origin_total'] ?? 0)) . ', households re-billed ' . bmoney((float)($res['net_rebilled'] ?? 0)) . ', cost to the NA ' . bmoney((float)($res['cash_shortfall'] ?? 0)) . '</td></tr>'; }
    $html .= '</table></div>';
    $html .= '<p class="noprint"><button onclick="window.print()">Print the GM pack</button> <a class="btn ghost" href="' . h(url('reporting', 'csv', ['year' => $y['id']])) . '">Fund statement (CSV)</a>'
        . ($manage ? ' <a class="btn ghost" href="' . h(url('reporting', 'openings', ['year' => $y['id']])) . '">Opening balances</a> <a class="btn ghost" href="' . h(url('reporting', 'balance', ['year' => $y['id']])) . '">Balance sheet figures</a> <a class="btn ghost" href="' . h(url('reporting', 'accounts', ['year' => $y['id']])) . '">Accounts and funds</a>' : '') . '</p>';
    page('Report ' . $y['fy'], $html);
    break;

case 'csv':
    $r = report_funds($y);
    audit('reporting', 'export', 'fund_openings', null, $y['fy'] . ' fund statement downloaded (to ' . $r['as_at'] . ')');
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="fund-statement-' . $y['fy'] . '.csv"');
    $o = fopen('php://output', 'w'); fputcsv($o, ['Fund', 'Opening', 'Money in', 'Money out', 'Interest share', 'Now', 'To ' . $r['as_at']]);
    foreach ($r['funds'] as $f) fputcsv($o, [$f['name'], $f['opening'], round($f['in'], 2), round($f['out'], 2), $f['interest'], $f['closing']]);
    fputcsv($o, ['Income tax payable (interest set aside)', '', '', '', $r['tax'], '']);
    exit;

case 'openings':
    require_can('report.manage');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf(); $src = trim((string)($_POST['source'] ?? ''));
        if ($src === '') { flash('Please say where the figures come from (e.g. AGM accounts 30 Apr 2026).'); redirect(url('reporting', 'openings', ['year' => $y['id']])); }
        foreach (budget_funds() as $code => $f) if (($_POST['f'][$code] ?? '') !== '') {
            q("REPLACE INTO fund_openings (fy,fund_code,amount,source,entered_by) VALUES (?,?,?,?,?)", [$y['fy'], $code, (float)$_POST['f'][$code], mb_substr($src, 0, 160), $u['id']]);
            audit('reporting', 'opening', 'fund_openings', null, $y['fy'] . ' opening balance ' . $f['name'] . ': ' . bmoney((float)$_POST['f'][$code]) . ' (' . $src . ')'); }
        flash('Saved.'); redirect(url('reporting', '', ['year' => $y['id']]));
    }
    $html = $tabs . '<form method="post" class="welcome">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><p>Each fund\'s balance on ' . fmt_date($y['start_date']) . ', from the accounts presented at the AGM.</p>';
    foreach (budget_funds() as $code => $f) { $o = q("SELECT amount FROM fund_openings WHERE fy=? AND fund_code=?", [$y['fy'], $code])->fetchColumn(); $html .= '<label>' . h($f['name']) . ' ($)<input type="number" step="0.01" name="f[' . h($code) . ']" value="' . h($o === false ? '' : (string)$o) . '"></label>'; }
    page('Opening balances ' . $y['fy'], $html . '<label>Source<input name="source" placeholder="e.g. AGM accounts, 30 Apr 2026"></label><p class="save"><button>Save</button></p></form>');
    break;

case 'balance':
    require_can('report.manage');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf(); $d = (string)($_POST['as_at'] ?? ''); $src = trim((string)($_POST['source'] ?? ''));
        if (!valid_date($d) || $src === '') { flash('Date and source, please.'); redirect(url('reporting', 'balance', ['year' => $y['id']])); }
        $v = fn($k) => (float)($_POST[$k] ?? 0);
        q("INSERT INTO balance_checks (as_at,cash,debtors,other_assets,creditors,tax_payable,other_liabilities,source,entered_by) VALUES (?,?,?,?,?,?,?,?,?)", [$d, $v('cash'), $v('debtors'), $v('other_assets'), $v('creditors'), $v('tax_payable'), $v('other_liabilities'), mb_substr($src, 0, 160), $u['id']]);
        audit('reporting', 'balance', 'balance_checks', (int)db()->lastInsertId(), 'Balance sheet figures ' . fmt_date($d) . ' (' . $src . ')');
        flash('Saved.'); redirect(url('reporting', '', ['year' => $y['id']]));
    }
    $html = $tabs . '<p class="lead">From the accounting software\'s balance sheet, without sapphs – for the check that the funds add up to the net assets. Once Xero is connected this comes in by itself.</p><form method="post" class="welcome">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '">'
        . '<label>As at<input type="date" name="as_at" value="' . $today . '"></label><label>Cash (bank and term deposits)<input type="number" step="0.01" name="cash"></label><label>Owed to Bend (debtors)<input type="number" step="0.01" name="debtors"></label><label>Other assets (not sapphs)<input type="number" step="0.01" name="other_assets" value="0"></label>'
        . '<label>Owed by Bend (creditors)<input type="number" step="0.01" name="creditors"></label><label>Income tax payable<input type="number" step="0.01" name="tax_payable"></label><label>Other liabilities<input type="number" step="0.01" name="other_liabilities" value="0"></label><label>Source<input name="source" placeholder="e.g. MYOB balance sheet 31 Oct 2026"></label><p class="save"><button>Save</button></p></form>';
    page('Balance sheet figures', $html);
    break;

case 'accounts':
    require_can('report.manage');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf(); $acct = trim((string)($_POST['account_code'] ?? '')); $fund = (string)($_POST['fund_code'] ?? ''); $kind = (string)($_POST['kind'] ?? '');
        if ($acct === '' || !isset(budget_funds()[$fund]) || !in_array($kind, ['income', 'expense', 'interest'], true)) { flash('Account, fund and kind, please.'); redirect(url('reporting', 'accounts', ['year' => $y['id']])); }
        q("REPLACE INTO account_map (account_code,name,fund_code,kind) VALUES (?,?,?,?)", [$acct, mb_substr(trim((string)($_POST['name'] ?? '')) ?: $acct, 0, 120), $fund, $kind]);
        audit('reporting', 'account_map', 'account_map', null, "Account $acct → " . budget_funds()[$fund]['name'] . " ($kind)");
        flash('Saved.'); redirect(url('reporting', 'accounts', ['year' => $y['id']]));
    }
    $rows = q("SELECT m.*, f.name AS fname FROM account_map m JOIN funds f ON f.code=m.fund_code ORDER BY m.account_code")->fetchAll();
    $html = $tabs . '<p class="lead">Which fund each account belongs to. Funds are kept in the accounts by account (Admin 4-1xxx/6-xxxx, Land 4-3xxx/6-6xxx, Capital Works 4-2xxx/6-8xxx today); this map turns the imported actuals into the fund statements.</p><table><tr><th>Account</th><th>Name</th><th>Fund</th><th>Kind</th></tr>';
    foreach ($rows as $m) $html .= '<tr><td>' . h($m['account_code']) . '</td><td>' . h($m['name']) . '</td><td>' . h($m['fname']) . '</td><td>' . h($m['kind']) . '</td></tr>';
    $html .= '</table><form method="post" class="inline policyform">' . csrf_field() . '<input type="hidden" name="year" value="' . $y['id'] . '"><input name="account_code" placeholder="Account"><input name="name" placeholder="Name"><select name="fund_code">' . implode('', array_map(fn($k, $f) => '<option value="' . h($k) . '">' . h($f['name']) . '</option>', array_keys(budget_funds()), budget_funds())) . '</select><select name="kind"><option value="expense">spending</option><option value="income">income</option><option value="interest">interest</option></select><button class="small">Save</button></form>';
    page('Accounts and funds', $html);
    break;

default:
    http_response_code(404); page('Not found', '<p class="empty">No such page.</p>');
}
