<?php
// Checks the PHP electricity calculation against the treasurer's Python run for Oct 2026, to the cent.
// Usage: php tools/test_electricity.php  (needs tools/elec_fixture_2026_10.json – house keys only, no names)
declare(strict_types=1);
require __DIR__ . '/../modules/electricity/calc.php';
$fx = json_decode((string)file_get_contents(__DIR__ . '/elec_fixture_2026_10.json'), true);
$settings = ['prorate' => 'kwh_only', 'factor' => 'auto', 'tolerance_aud' => 1.0, 'battery_kwh_per_day' => $fx['battery_kwh_per_day'], 'batteries' => $fx['batteries'],
             'unmetered_mode' => 'balance', 'unmetered_nh_factor' => 1.5, 'chl_share_count' => $fx['chl_share_count'], 'high_daily_kwh' => 25];
$q = ['prev_date' => $fx['prev_date'], 'read_date' => $fx['read_date'], 'origin' => $fx['origin'], 'gp_cost' => $fx['gp_cost'],
      'households' => array_map(fn($h) => ['key' => $h['key'], 'pv' => $h['pv'], 'chl' => $h['chl'], 'meter_prev' => $h['meter_prev'], 'meter_now' => $h['meter_now'], 'inv_prev' => $h['inv_prev'], 'inv_now' => $h['inv_now']], $fx['households']),
      'nh' => $fx['nh'], 'shed' => $fx['shed']];
$r = elec_calculate($q, $settings);
$ok = 0; $fail = 0;
function eq(string $name, $got, $want, float $tol = 0.0001): void { global $ok, $fail; if (abs((float)$got - (float)$want) <= $tol) { $ok++; } else { $fail++; echo "  FAIL $name: got $got, want $want\n"; } }
$e = $fx['expect'];
eq('Origin rate', $r['origin_rate'], $e['origin_rate']);
eq('import pro-rated', $r['import_adj'], $e['import_adj']);
eq('export pro-rated', $r['export_adj'], $e['export_adj']);
eq('battery kWh', $r['battery_kwh'], $e['battery_kwh']);
eq('un-metered kWh', $r['unmetered'], $e['unmetered']);
eq('PRICE', $r['price'], $e['price']);
eq('FIT before factor', $r['fit_base'], $e['fit_base']);
eq('factor (solved)', $r['factor'], $e['factor']);
eq('CHL share each', $r['chl_share'], $e['chl_share']);
eq('usage kWh (ElecG qty)', $r['items']['usage_qty'], $e['elecg_qty']);
eq('usage $ (ElecG value)', $r['items']['usage_value'], $e['elecg_value'], 0.005);
eq('CHL credits (ElecPB value)', $r['items']['chl_share_value'], $e['elecpb_value'], 0.005);
eq('production kWh (ElecP qty)', $r['items']['production_qty'], $e['elecp_qty']);
eq('production credits (ElecP value)', $r['items']['production_value'], $e['elecp_value'], 0.005);
eq('net re-billed', $r['net_rebilled'], $e['net_rebilled'], 0.005);
eq('shortfall', $r['shortfall'], $e['shortfall'], 0.005);
eq('calculated NA cost', $r['calc_na_cost'], $e['calc_na_cost'], 0.005);
$byKey = []; foreach ($r['households'] as $h) $byKey[$h['key']] = $h;
foreach ($fx['households'] as $h) {
    $g = $byKey[$h['key']];
    foreach (['used', 'produced', 'bill', 'credit', 'net'] as $f) eq("house {$h['key']} $f", $g[$f] ?? 0, $h['expect'][$f] ?? 0, 0.005);
}
echo "Electricity, Oct 2026: $ok figures match the Python run to the cent, $fail differ.\n";
foreach ($r['warnings'] as $w) echo "  warning: $w\n";
exit($fail ? 1 : 0);
