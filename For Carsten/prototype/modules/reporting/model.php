<?php
// Reporting – fund statements, the interest share-out and the net-assets check.
//   closing (before interest) = opening + money in − money out        per fund, from the latest actuals import
//   interest share-out        = interest received − tax set aside (setting report.interest_tax_percent),
//                               shared between the funds by the written rule (setting report.interest_share)
//   check                     = funds total (after interest, less tax set aside) = net assets excluding sapphs
declare(strict_types=1);
require_once __DIR__ . '/../budget/model.php';

function report_funds(array $y): array {
    $on = $y['start_date'];
    $taxPct = (float)req_setting('report.interest_tax_percent', $on) / 100;
    $rule = req_setting('report.interest_share', $on);              // fund_balance | where_earned
    $act = budget_actuals((int)$y['id']);
    $map = q("SELECT * FROM account_map")->fetchAll(PDO::FETCH_UNIQUE);
    $funds = budget_funds();
    $f = []; $unmapped = []; $interest = 0.0; $interestBy = [];
    foreach ($funds as $code => $fd) {
        $o = q("SELECT amount, source FROM fund_openings WHERE fy=? AND fund_code=?", [$y['fy'], $code])->fetch();
        $f[$code] = ['name' => $fd['name'], 'opening' => $o ? (float)$o['amount'] : null, 'opening_source' => $o['source'] ?? null, 'in' => 0.0, 'out' => 0.0, 'interest' => 0.0];
    }
    foreach (($act['by_account'] ?? []) as $acct => $amt) {
        if (!isset($map[$acct])) { $unmapped[$acct] = $amt; continue; }
        $m = $map[$acct]; $fc = $m['fund_code'];
        if ($m['kind'] === 'interest') { $interest += $amt; $interestBy[$fc] = ($interestBy[$fc] ?? 0) + $amt; }
        elseif ($m['kind'] === 'income') $f[$fc]['in'] += $amt;
        else $f[$fc]['out'] += $amt;
    }
    $tax = round($interest * $taxPct, 2); $toShare = round($interest - $tax, 2);
    // the share-out
    $base = [];
    if ($rule === 'fund_balance') foreach ($f as $code => $x) $base[$code] = max(0, (float)$x['opening']);
    else foreach ($f as $code => $x) $base[$code] = (float)($interestBy[$code] ?? 0);
    $sum = array_sum($base); $shared = 0.0; $codes = array_keys($f);
    foreach ($codes as $i => $code) {
        $share = $sum > 0 ? ($i === count($codes) - 1 ? round($toShare - $shared, 2) : round($toShare * $base[$code] / $sum, 2)) : 0.0;
        $f[$code]['interest'] = $share; $shared += $share;
        $f[$code]['closing'] = $f[$code]['opening'] === null ? null : round($f[$code]['opening'] + $f[$code]['in'] - $f[$code]['out'] + $share, 2);
    }
    $total = array_sum(array_map(fn($x) => (float)($x['closing'] ?? 0), $f));
    $bc = $act ? q("SELECT * FROM balance_checks WHERE as_at<=? ORDER BY as_at DESC, id DESC LIMIT 1", [$act['as_at']])->fetch() : null;
    $check = null;
    if ($bc) {
        $net = (float)$bc['cash'] + (float)$bc['debtors'] + (float)$bc['other_assets'] - (float)$bc['creditors'] - (float)$bc['tax_payable'] - (float)$bc['other_liabilities'];
        $check = ['as_at' => $bc['as_at'], 'net' => round($net, 2), 'funds' => round($total, 2), 'difference' => round($total - $net, 2), 'source' => $bc['source'], 'row' => $bc];
    }
    return ['year' => $y, 'as_at' => $act['as_at'] ?? null, 'funds' => $f, 'interest' => $interest, 'interest_by' => $interestBy, 'tax' => $tax, 'to_share' => $toShare, 'rule' => $rule,
            'tax_pct' => $taxPct, 'total' => $total, 'unmapped' => $unmapped, 'check' => $check, 'missing_openings' => array_keys(array_filter($f, fn($x) => $x['opening'] === null))];
}
