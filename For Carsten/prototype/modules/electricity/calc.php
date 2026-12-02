<?php
// The quarterly electricity calculation, ported from the treasurer's tested Python
// program (bend_elec.py, Nov 2026). Same method, same rounding, no database access:
// everything comes in as arrays, so it can be tested on its own
// (tools/test_electricity.php checks it against the Oct 2026 run to the cent).
//
// $q = [
//   'prev_date','read_date',
//   'origin' => [from,to,usage_kwh,usage_rate,usage_aud,discount_aud,supply_days,supply_aud,export_kwh,export_rate,export_aud,rebate_aud,total_aud],
//   'gp_cost',                                   // Green Power bought this quarter, incl GST
//   'households' => [[key,pv,chl,meter_prev,meter_now,inv_prev,inv_now], ...],
//   'nh' => [meter_prev,meter_now,inv_prev,inv_now], 'shed' => [inv_prev,inv_now],
// ]
// $s = settings in force (all from the policy settings page):
//   prorate (kwh_only|all), factor ('auto'|number), tolerance_aud, battery_kwh_per_day, batteries,
//   unmetered_mode (balance|estimate), unmetered_nh_factor, chl_share_count, high_daily_kwh,
//   shared_divide (all_marked|billed), battery_source (estimate|readings – then $q['battery_readings']=[prev,now])
declare(strict_types=1);

/** Excel-style ROUND (half away from zero), working to 9 decimals first like Excel's 15 digits. */
function xround(float $x, int $n = 0): float { return round(round($x, 9), $n, PHP_ROUND_HALF_UP); }

function elec_days(string $a, string $b): int { return (int)round((strtotime($b) - strtotime($a)) / 86400); }

function elec_calculate(array $q, array $s): array {
    $o = $q['origin'];
    $r = ['warnings' => [], 'blocking' => [], 'households' => []];
    $days = elec_days($q['prev_date'], $q['read_date']);          // Bend reading days
    $odays = elec_days($o['from'], $o['to']) + 1;                  // Origin bill days
    $r['days'] = $days; $r['origin_days'] = $odays;
    if ($days <= 0) { $r['warnings'][] = 'The reading dates are in the wrong order.'; return $r; }

    // --- readings -------------------------------------------------------
    $active = [];
    foreach ($q['households'] as $h) {
        $h += ['used' => 0.0, 'produced' => 0.0, 'bill' => 0.0, 'credit' => 0.0];
        if ($h['meter_prev'] === null || $h['meter_now'] === null) { $r['warnings'][] = "{$h['key']}: no meter reading – left out"; $r['households'][] = $h + ['skipped' => true]; continue; }
        $h['used'] = xround($h['meter_now'] - $h['meter_prev'], 0);
        if (!empty($h['pv'])) {
            if ($h['inv_prev'] === null || $h['inv_now'] === null) $r['warnings'][] = "{$h['key']}: solar house without inverter reading – production 0";
            else $h['produced'] = xround($h['inv_now'] - $h['inv_prev'], 0);
        }
        $h['daily_used'] = xround($h['used'] / $days, 2);
        $h['daily_prod'] = xround($h['produced'] / $days, 2);
        if ($h['used'] < 0 || $h['produced'] < 0) $r['warnings'][] = "{$h['key']}: NEGATIVE usage or production – reading error?";
        if ($h['daily_used'] > $s['high_daily_kwh']) $r['warnings'][] = "{$h['key']}: very high daily usage {$h['daily_used']} kWh – check the reading";
        if (!empty($h['estimated']) && (!empty($h['first']) || !empty($h['final']))) {
            $r['blocking'][] = "{$h['key']}: " . (!empty($h['first']) ? 'first' : 'final') . ' bill from an estimated reading – the AER guideline doesn\'t allow this; take a real reading first';
        }
        $h['skipped'] = false;
        $active[] = $h;
    }
    $nh = $q['nh']; $shed = $q['shed'];
    $nhUsed = xround($nh['meter_now'] - $nh['meter_prev'], 0);
    $nhProd = xround($nh['inv_now'] - $nh['inv_prev'], 0);
    $shedProd = xround($shed['inv_now'] - $shed['inv_prev'], 0);

    // --- totals -----------------------------------------------------------
    $hhUsed = array_sum(array_column($active, 'used'));
    $hhProd = array_sum(array_column($active, 'produced'));
    $benchProd = array_sum(array_map(fn($h) => !empty($h['chl']) ? $h['produced'] : 0, $active));
    $usageMetered = $hhUsed + $nhUsed;
    $prodMetered = $hhProd + $nhProd + $shedProd;

    // --- Origin, pro-rated to our reading days ---------------------------------
    $usageNet = xround($o['usage_aud'] - $o['discount_aud'], 2);
    $originRate = xround(($usageNet - $o['rebate_aud']) / $o['usage_kwh'], 6);
    $importAdj = xround($o['usage_kwh'] / $odays * $days, 0);
    $exportAdj = xround($o['export_kwh'] / $odays * $days, 0);
    $computedTotal = xround($usageNet + $o['supply_aud'] - $o['export_aud'] - $o['rebate_aud'], 2);
    if (abs($computedTotal - $o['total_aud']) > 0.01) $r['warnings'][] = 'The Origin bill parts ($' . number_format($computedTotal, 2) . ') don\'t add up to its total ($' . number_format($o['total_aud'], 2) . ') – check the bill figures';

    // --- electricity balance: input = output -----------------------------------
    $measuredOut = $usageMetered + $exportAdj;
    $measuredIn = $importAdj + $prodMetered;
    if ($s['unmetered_mode'] === 'estimate') {
        $unmetered = xround($nhUsed * $s['unmetered_nh_factor'], 0);
        $battery = ($measuredOut + $unmetered) - $measuredIn;
    } else {
        if (($s['battery_source'] ?? 'estimate') === 'readings' && isset($q['battery_readings'])) {
            $battery = xround($q['battery_readings']['now'] - $q['battery_readings']['prev'], 0);
        } else {
            $battery = xround($s['battery_kwh_per_day'] * $s['batteries'] * $days, 0);
        }
        $unmetered = $measuredIn + $battery - $measuredOut;
    }
    if ($unmetered < 0) $r['warnings'][] = "Un-metered usage is NEGATIVE ($unmetered kWh) – the balance is implausible";
    $totalUsage = $usageMetered + $unmetered;
    $totalProd = $prodMetered + $battery;

    // --- usage price ------------------------------------------------------
    $gp = (float)$q['gp_cost'];
    $gpPerKwh = $totalUsage ? $gp / $totalUsage : 0.0;
    $price = xround($originRate + $gpPerKwh, 4);
    foreach ($active as &$h) $h['bill'] = xround($h['used'] * $price, 2);
    unset($h);
    $totalBilled = xround(array_sum(array_column($active, 'bill')), 2);
    $nhBill = xround($nhUsed * $price, 2);
    $unmeteredCost = xround($unmetered * $price, 2);

    // --- feed-in tariff (FIT) ------------------------------------------------------
    $ratio = $days / $odays;
    if ($s['prorate'] === 'all') {
        $usageUsed = xround($usageNet * $ratio, 2);
        $rebateUsed = xround($o['rebate_aud'] * $ratio, 2);
        $supplyUsed = xround($o['supply_aud'] * $ratio, 2);
        $exportUsed = xround($o['export_aud'] * $ratio, 2);
        $originBill = xround($usageUsed + $supplyUsed - $exportUsed - $rebateUsed, 2);
        $usedInBend = $totalProd - $exportAdj;
    } else {
        $supplyUsed = $o['supply_aud'];
        $originBill = $computedTotal;
        $usedInBend = $prodMetered - $exportAdj;
    }
    $fitValue = $usedInBend * $originRate + $exportAdj * $o['export_rate'];
    $fitBase = $totalProd ? xround($fitValue / $totalProd, 4) : 0.0;
    $totalCost = $originBill + $gp;
    $billedShared = count(array_filter($active, fn($h) => !empty($h['chl'])));
    if (($s['shared_divide'] ?? 'all_marked') === 'billed') $n = max(1, $billedShared);
    else {
        $n = max(1, (int)$s['chl_share_count']);
        if ($billedShared < $n) $r['warnings'][] = 'Only ' . $billedShared . ' of ' . $n . ' shared-credit households are billed this quarter – ' . ($n - $billedShared) . ' share(s) of the shared credit go to nobody (setting: divide among all marked)';
    }

    $credits = function (float $fit) use ($active, $battery, $benchProd, $n): array {
        $batt = xround($battery * $fit, 2);
        $pv = $benchProd * $fit;
        $share = xround(($batt + $pv) / $n, 2);
        $total = 0.0;
        foreach ($active as $h) {
            if (!empty($h['chl'])) $total += $share;
            elseif (!empty($h['pv'])) $total += xround($h['produced'] * $fit, 2);
        }
        return [$share, $batt, $pv, xround($total, 2)];
    };
    $difference = function (float $factor) use ($fitBase, $credits, $totalBilled, $totalCost, $nhProd, $shedProd, $nhBill, $unmeteredCost, $supplyUsed): array {
        $fit = xround($fitBase * $factor, 4);
        [, , , $credited] = $credits($fit);
        $netRebilled = xround($totalBilled - $credited, 2);
        $shortfall = $totalCost - $netRebilled;
        $naPv = xround(($nhProd + $shedProd) * $fit, 2);
        $calc = $nhBill + $unmeteredCost + $supplyUsed - $naPv;
        return [$calc - $shortfall, $fit];
    };
    if ((string)$s['factor'] === 'auto') {
        // The difference is almost linear in the factor: secant steps absorb the per-household rounding.
        $f0 = 1.0; $f1 = 1.1; [$d0] = $difference($f0); [$d1] = $difference($f1);
        for ($i = 0; $i < 20; $i++) {
            if (abs($d1 - $d0) < 1e-9) break;
            $f2 = $f1 - $d1 * ($f1 - $f0) / ($d1 - $d0);
            [$f0, $d0, $f1] = [$f1, $d1, $f2];
            [$d1] = $difference($f1);
            if (abs($d1) < 0.005) break;
        }
        $factor = xround($f1, 4); $factorMode = 'solved';
    } else {
        $factor = (float)$s['factor']; $factorMode = 'fixed in the settings';
    }
    [$diff, $fit] = $difference($factor);
    if (abs($diff) > $s['tolerance_aud']) $r['warnings'][] = 'The two NA-cost views differ by $' . number_format($diff, 2) . ', more than the tolerance';

    [$chlShare, $benchBatt, $benchPv, $totalCredited] = $credits($fit);
    foreach ($active as &$h) {
        if (!empty($h['chl'])) $h['credit'] = $chlShare;
        elseif (!empty($h['pv'])) $h['credit'] = xround($h['produced'] * $fit, 2);
        $h['net'] = xround($h['bill'] - $h['credit'], 2);
    }
    unset($h);
    $netRebilled = xround($totalBilled - $totalCredited, 2);
    $shortfall = xround($totalCost - $netRebilled, 2);
    $cashShortfall = xround($computedTotal + $gp - $netRebilled, 2);
    $naPv = xround(($nhProd + $shedProd) * $fit, 2);
    $calcNa = xround($nhBill + $unmeteredCost + $supplyUsed - $naPv, 2);

    // Usage summary (as on the invoices): average of the 5 lowest, the 6 in the middle, the 5 highest
    $vals = array_column($active, 'daily_used'); sort($vals); $cnt = count($vals);
    $avg = fn($a) => $a ? array_sum($a) / count($a) : 0;
    $summary = $cnt ? sprintf('Low %.1f, Med %.1f, High %.1f (kWh)', $avg(array_slice($vals, 0, 5)), $avg(array_slice($vals, intdiv($cnt - 5, 2), 6)), $avg(array_slice($vals, -5))) : '';

    // Keep the households in input order, with results
    $byKey = []; foreach ($active as $h) $byKey[$h['key']] = $h;
    $r['households'] = array_map(fn($h) => $byKey[$h['key']] ?? $h, $r['households'] ?: []) ;
    $all = [];
    foreach ($q['households'] as $h) $all[] = $byKey[$h['key']] ?? ($h + ['skipped' => true, 'used' => 0, 'produced' => 0, 'bill' => 0, 'credit' => 0, 'net' => 0]);
    $r['households'] = $all;

    return $r + [
        'nh_used' => $nhUsed, 'nh_prod' => $nhProd, 'shed_prod' => $shedProd,
        'household_used' => $hhUsed, 'household_prod' => $hhProd, 'bench_prod' => $benchProd,
        'origin_rate' => $originRate, 'import_adj' => $importAdj, 'export_adj' => $exportAdj, 'origin_total' => $computedTotal,
        'battery_kwh' => $battery, 'unmetered' => $unmetered, 'total_usage' => $totalUsage, 'total_prod' => $totalProd, 'prod_metered' => $prodMetered,
        'gp_cost' => $gp, 'gp_per_kwh' => $gpPerKwh, 'price' => $price,
        'used_in_bend' => $usedInBend, 'fit_value' => $fitValue, 'fit_base' => $fitBase, 'factor' => $factor, 'factor_mode' => $factorMode, 'fit' => $fit,
        'chl_share' => $chlShare, 'bench_batt_aud' => $benchBatt, 'bench_pv_aud' => $benchPv,
        'total_billed' => $totalBilled, 'total_credited' => $totalCredited, 'net_rebilled' => $netRebilled,
        'total_cost' => $totalCost, 'shortfall' => $shortfall, 'cash_shortfall' => $cashShortfall, 'supply_used' => $supplyUsed,
        'nh_bill' => $nhBill, 'unmetered_cost' => $unmeteredCost, 'na_pv_earned' => $naPv, 'calc_na_cost' => $calcNa, 'difference' => $diff,
        'usage_summary' => $summary,
        'items' => [
            'usage_qty' => $hhUsed, 'usage_value' => $totalBilled,
            'chl_share_value' => xround(array_sum(array_map(fn($h) => !empty($h['chl']) ? $h['credit'] : 0, $active)), 2),
            'production_qty' => array_sum(array_map(fn($h) => (!empty($h['pv']) && empty($h['chl'])) ? $h['produced'] : 0, $active)),
            'production_value' => xround(array_sum(array_map(fn($h) => (!empty($h['pv']) && empty($h['chl'])) ? $h['credit'] : 0, $active)), 2),
        ],
    ];
}
