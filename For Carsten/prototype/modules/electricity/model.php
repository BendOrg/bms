<?php
// Electricity: from the database to the calculation, and the bill dates.
declare(strict_types=1);
require_once __DIR__ . '/calc.php';
require_once __DIR__ . '/../workhours/model.php'; // req_setting(), opt_num()

/** All calculation settings in force on a date (none of them are in the code). */
function elec_settings(string $onDate): array {
    $shared = opt_num('elec.shared_credit_count', $onDate);
    return [
        'prorate' => req_setting('elec.prorate', $onDate),
        'factor' => req_setting('elec.factor', $onDate),
        'tolerance_aud' => req_num('elec.tolerance_aud', $onDate),
        'battery_kwh_per_day' => req_num('elec.battery_kwh_per_day', $onDate),
        'batteries' => req_num('elec.batteries', $onDate),
        'unmetered_mode' => req_setting('elec.unmetered_mode', $onDate),
        'unmetered_nh_factor' => req_num('elec.unmetered_nh_factor', $onDate),
        'chl_share_count' => $shared ?? (int)q("SELECT COUNT(*) FROM households WHERE elec_shared_credit=1 AND pays_electricity=1")->fetchColumn(),
        'chl_share_source' => $shared === null ? 'counted from the register' : 'policy setting',
        'high_daily_kwh' => req_num('elec.high_daily_kwh', $onDate),
        'shared_divide' => req_setting('elec.shared_credit_divide', $onDate),
        'battery_source' => req_setting('elec.battery_source', $onDate),
    ];
}

/** Meter points: households that pay for electricity, then the community meters. */
function elec_points(): array {
    $pts = [];
    foreach (q("SELECT hh.*, l.lot_no FROM households hh JOIN lots l ON l.id=hh.lot_id WHERE hh.pays_electricity=1 ORDER BY CAST(hh.label AS UNSIGNED), hh.label")->fetchAll() as $h) {
        $pts[] = ['kind' => 'household', 'id' => (int)$h['id'], 'code' => null, 'label' => 'House ' . $h['label'], 'key' => $h['label'], 'has_meter' => true, 'has_inverter' => (bool)$h['elec_solar'], 'unit' => 'kWh', 'portal' => (bool)$h['elec_portal'], 'row' => $h];
    }
    foreach (q("SELECT * FROM elec_community ORDER BY code")->fetchAll() as $c) {
        $pts[] = ['kind' => 'community', 'id' => null, 'code' => $c['code'], 'label' => $c['label'], 'key' => $c['code'], 'has_meter' => (bool)$c['has_meter'], 'has_inverter' => (bool)$c['has_inverter'], 'unit' => $c['inverter_unit'], 'portal' => false, 'row' => $c];
    }
    return $pts;
}

/** The reading for a point on a date (the last one entered for that date: corrections are new entries). */
function elec_reading(array $pt, string $date): ?array {
    $r = $pt['kind'] === 'household'
        ? q("SELECT * FROM elec_readings WHERE household_id=? AND read_date=? ORDER BY id DESC LIMIT 1", [$pt['id'], $date])->fetch()
        : q("SELECT * FROM elec_readings WHERE community_code=? AND read_date=? ORDER BY id DESC LIMIT 1", [$pt['code'], $date])->fetch();
    return $r ?: null;
}
/** The latest reading before a date. */
function elec_last_reading(array $pt, string $before): ?array {
    $r = $pt['kind'] === 'household'
        ? q("SELECT * FROM elec_readings WHERE household_id=? AND read_date<? ORDER BY read_date DESC, id DESC LIMIT 1", [$pt['id'], $before])->fetch()
        : q("SELECT * FROM elec_readings WHERE community_code=? AND read_date<? ORDER BY read_date DESC, id DESC LIMIT 1", [$pt['code'], $before])->fetch();
    return $r ?: null;
}
function elec_kwh(?array $r, string $field, string $unit = 'kWh'): ?float {
    if (!$r || $r[$field] === null) return null;
    return (float)$r[$field] * ($unit === 'MWh' ? 1000 : 1);
}

/** Build the calculation input for a quarter from the stored readings. */
function elec_quarter_input(array $qt): array {
    $hh = []; $nh = ['meter_prev' => 0, 'meter_now' => 0, 'inv_prev' => 0, 'inv_now' => 0]; $shed = ['inv_prev' => 0, 'inv_now' => 0]; $bat = null;
    foreach (elec_points() as $pt) {
        $a = elec_reading($pt, $qt['prev_date']); $b = elec_reading($pt, $qt['read_date']);
        if ($pt['kind'] === 'household') {
            $hh[] = ['key' => $pt['key'], 'household_id' => $pt['id'], 'pv' => $pt['has_inverter'], 'chl' => (bool)$pt['row']['elec_shared_credit'],
                     'meter_prev' => elec_kwh($a, 'meter_kwh'), 'meter_now' => elec_kwh($b, 'meter_kwh'), 'inv_prev' => elec_kwh($a, 'inverter_kwh'), 'inv_now' => elec_kwh($b, 'inverter_kwh'),
                     'estimated' => ($a['estimated'] ?? 0) || ($b['estimated'] ?? 0),
                     // first bill: someone who pays moved in during the quarter; final bill: someone moved out during it
                     'first' => (bool)q("SELECT COUNT(*) FROM occupancies WHERE household_id=? AND role IN ('owner','tenant') AND moved_in>? AND moved_in<=?", [$pt['id'], $qt['prev_date'], $qt['read_date']])->fetchColumn(),
                     'final' => (bool)q("SELECT COUNT(*) FROM occupancies WHERE household_id=? AND role IN ('owner','tenant') AND moved_out>=? AND moved_out<=?", [$pt['id'], $qt['prev_date'], $qt['read_date']])->fetchColumn()];
        } elseif ($pt['code'] === 'NH') {
            $nh = ['meter_prev' => elec_kwh($a, 'meter_kwh') ?? 0, 'meter_now' => elec_kwh($b, 'meter_kwh') ?? 0, 'inv_prev' => elec_kwh($a, 'inverter_kwh', $pt['unit']) ?? 0, 'inv_now' => elec_kwh($b, 'inverter_kwh', $pt['unit']) ?? 0];
        } elseif ($pt['code'] === 'Batteries') {
            $bat = ['prev' => elec_kwh($a, 'inverter_kwh', $pt['unit']) ?? 0, 'now' => elec_kwh($b, 'inverter_kwh', $pt['unit']) ?? 0];
        } else { // other community production meters (shed and any added later)
            $shed['inv_prev'] += elec_kwh($a, 'inverter_kwh', $pt['unit']) ?? 0; $shed['inv_now'] += elec_kwh($b, 'inverter_kwh', $pt['unit']) ?? 0;
        }
    }
    return ['prev_date' => $qt['prev_date'], 'read_date' => $qt['read_date'], 'origin' => json_decode($qt['origin_json'], true), 'gp_cost' => (float)$qt['gp_cost'], 'households' => $hh, 'nh' => $nh, 'shed' => $shed] + ($bat ? ['battery_readings' => $bat] : []);
}

/** Pay-by date: the later of the policy's due days and the legal minimum in business days (weekends and public holidays skipped). */
function elec_pay_by(string $issue): string {
    $due = date('Y-m-d', strtotime($issue . ' +' . (int)req_num('elec.due_days', $issue) . ' days'));
    $d = $issue; $n = (int)req_num('elec.payby_business_days', $issue);
    $hol = array_flip(array_column(q("SELECT holiday_date FROM public_holidays WHERE holiday_date>? AND holiday_date<=?", [$issue, date('Y-m-d', strtotime("$issue +90 days"))])->fetchAll(), 'holiday_date'));
    while ($n > 0) { $d = date('Y-m-d', strtotime("$d +1 day")); if ((int)date('N', strtotime($d)) < 6 && !isset($hol[$d])) $n--; }
    return max($due, $d);
}

function money(float $v): string { return ($v < 0 ? '−' : '') . '$' . number_format(abs($v), 2); }
