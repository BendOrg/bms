<?php
// Made-up electricity settings, meters, readings and an Origin bill for the prototype.
// Included from seed_fake_data.php ($pdo is set there).
declare(strict_types=1);

$defs = [
 ['elec.prorate', 'How the Origin bill is matched to our reading days', 'choice', 'kwh_only=Pro-rate Origin kWh only; balance with the factor (in use)|all=Pro-rate kWh and dollars; factor 1 (trialled, not adopted)', 'Method decided Nov 2026 (the retired treasurer\'s factor method, solved exactly).'],
 ['elec.factor', 'Feed-in factor', 'text', null, '"auto" = solved so the two NA-cost views agree. A number forces it (only to reproduce an old sheet).'],
 ['elec.tolerance_aud', 'Accepted difference between the two NA-cost views ($)', 'money', null, 'A warning shows above this.'],
 ['elec.battery_kwh_per_day', 'Shared battery estimate (kWh per day per battery)', 'number', null, 'Used until battery readings are available.'],
 ['elec.batteries', 'Number of shared batteries', 'number', null, 'BENCH batteries.'],
 ['elec.unmetered_mode', 'How the balance is closed', 'choice', 'balance=Solve un-metered usage (normal)|estimate=Fix un-metered usage from the Neighbourhood House, solve the batteries', 'Normal: un-metered usage is the balancing figure.'],
 ['elec.unmetered_nh_factor', 'Un-metered usage as a multiple of Neighbourhood House usage', 'number', null, 'Only used with "estimate".'],
 ['elec.shared_credit_count', 'Households sharing the shared solar and battery credit', 'number', null, 'Leave empty to count the households marked "shared credit" in the register.'],
 ['elec.shared_credit_divide', 'Shared credit is divided among', 'choice', 'all_marked=All households marked "shared credit" (today)|billed=Only those billed this quarter', 'Today a house without a reading still counts, so its share goes to nobody (question 73 for the treasurer).'],
 ['elec.battery_source', 'Battery figure comes from', 'choice', 'estimate=The estimate (kWh per day × batteries)|readings=Battery meter readings', 'Use readings once the battery portal (SolarEdge) readings are entered as a community meter "Batteries".'],
 ['elec.net_credit', 'When a household produces more than it uses', 'choice', 'carry=Credit used against the next bills; refunded on request or on a final bill|refund=Credit paid out after each quarter', 'For the finance team to decide (question 74). A final bill\'s credit is always paid out.'],
 ['elec.high_daily_kwh', 'Warn above this daily usage (kWh)', 'number', null, 'Plausibility check when readings are entered and calculated.'],
 ['elec.payby_business_days', 'Pay-by date at least (business days after issue)', 'number', null, 'AER Retail Exempt Selling Guideline v8: at least 13 business days.'],
 ['elec.due_days', 'Bills due (calendar days after issue)', 'number', null, 'Electricity Agreement: four weeks. The later of this and the AER minimum is used.'],
 ['elec.payment_methods', 'How to pay (printed on the bill)', 'text', null, 'Must include a way to pay without internet (AER guideline).'],
 ['elec.enquiries', 'Enquiries (printed on the bill)', 'text', null, 'Treasury address only, no personal names (Tina, 30 Nov 2026).'],
 ['elec.hardship', 'Help if you\'re having trouble paying (printed on the bill)', 'text', null, 'From the Hardship Policy.'],
 ['elec.ombudsman', 'Ombudsman details (printed on the bill)', 'text', null, 'EWON details (AER guideline).'],
 ['elec.item_usage', 'Accounting item: usage', 'text', null, 'MYOB item today; Xero item from 1 May.'],
 ['elec.item_production', 'Accounting item: own solar credit', 'text', null, ''],
 ['elec.item_shared', 'Accounting item: shared solar and battery credit', 'text', null, ''],
];
$st = $pdo->prepare("INSERT INTO policy_setting_defs (setting_key,module,label,kind,choices,help,sort_order) VALUES (?,?,?,?,?,?,?)");
foreach ($defs as $i => $d) $st->execute([$d[0], 'electricity', $d[1], $d[2], $d[3], $d[4], $i]);
$vals = [
 ['elec.prorate', 'kwh_only', '2024-01-01', 'Method in use; confirmed by the finance team Nov 2026'],
 ['elec.factor', 'auto', '2024-01-01', 'Program setting'],
 ['elec.tolerance_aud', '1', '2024-01-01', 'Program setting'],
 ['elec.battery_kwh_per_day', '7.5', '2024-01-01', 'Earlier estimate'],
 ['elec.battery_kwh_per_day', '4.2', '2026-10-01', 'Estimate from Oct 2026 (question 65: who decided?)'],
 ['elec.batteries', '2', '2024-01-01', 'BENCH batteries'],
 ['elec.unmetered_mode', 'balance', '2024-01-01', 'Program setting'],
 ['elec.unmetered_nh_factor', '1.5', '2024-01-01', 'Program setting'],
 ['elec.shared_credit_count', '', '2024-01-01', 'Counted from the register'],
 ['elec.shared_credit_divide', 'all_marked', '2024-01-01', 'As the program does today (question 73)'],
 ['elec.battery_source', 'estimate', '2024-01-01', 'No battery readings in use (question 58)'],
 ['elec.net_credit', 'carry', '2024-01-01', 'Suggestion – for the finance team to decide (question 74)'],
 ['elec.high_daily_kwh', '25', '2024-01-01', 'Program setting'],
 ['elec.payby_business_days', '13', '2024-01-01', 'AER Retail Exempt Selling Guideline v8'],
 ['elec.due_days', '28', '2026-07-22', 'Electricity Agreement (reviewed 22 Jul 2026)'],
 ['elec.payment_methods', 'Bank transfer to the NA account (BSB and account on the invoice), or cash/cheque to the treasurer\'s letterbox.', '2026-07-22', 'Example text'],
 ['elec.enquiries', 'cc.finance@bendna.groups.io', '2026-11-30', 'Tina, 30 Nov 2026: no personal names'],
 ['elec.hardship', 'If you\'re having trouble paying, contact the treasury: we can agree a payment plan, with no fees.', '2026-07-22', 'Hardship Policy (example wording)'],
 ['elec.ombudsman', 'Energy & Water Ombudsman NSW (EWON): 1800 246 545, ewon.com.au', '2024-01-01', 'AER guideline (example – check current details)'],
 ['elec.item_usage', 'ElecG', '2024-01-01', 'MYOB'],
 ['elec.item_production', 'ElecP', '2024-01-01', 'MYOB'],
 ['elec.item_shared', 'ElecPB', '2024-01-01', 'MYOB'],
];
$st = $pdo->prepare("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES (?,?,?,?)");
foreach ($vals as $v) $st->execute($v);

$pdo->exec("INSERT INTO elec_community (code,label,has_meter,has_inverter,inverter_unit) VALUES ('NH','Neighbourhood House',1,1,'kWh'),('Shed','Shed',0,1,'MWh')");

// Household flags: solar on about two thirds; the organisation's houses share the BENCH credit; one portal house.
$hh = $pdo->query("SELECT hh.id, hh.label, l.lot_no, (SELECT organisation_id FROM lot_owners lo WHERE lo.lot_id=l.id AND lo.owned_to IS NULL LIMIT 1) AS org FROM households hh JOIN lots l ON l.id=hh.lot_id ORDER BY hh.id")->fetchAll();
$upd = $pdo->prepare("UPDATE households SET elec_meter_id=?, elec_solar=?, elec_shared_credit=?, elec_portal=? WHERE id=?");
foreach ($hh as $i => $h) {
    $solar = $h['org'] ? 1 : (mt_rand(0, 2) ? 1 : 0);
    $upd->execute(['EX' . str_pad((string)(1000 + $i * 7), 6, '0', STR_PAD_LEFT), $solar, $h['org'] ? 1 : 0, $h['lot_no'] === 'L08' ? 1 : 0, $h['id']]);
}

// Readings: 28 Jun 2026 and 1 Oct 2026 (a full quarter), all made up.
$insR = $pdo->prepare("INSERT INTO elec_readings (household_id,community_code,read_date,meter_kwh,inverter_kwh,estimated,note) VALUES (?,?,?,?,?,?,?)");
$days = 95; $U = 0; $P = 0;
foreach ($pdo->query("SELECT id, elec_solar, label FROM households ORDER BY id")->fetchAll() as $h) {
    if ($h['label'] === '17') continue;                         // empty house, no meter reading this quarter
    $m0 = mt_rand(20000, 60000) + mt_rand(0, 9) / 10; $use = mt_rand(5, 18) * $days + mt_rand(0, 90);
    $i0 = $h['elec_solar'] ? mt_rand(10000, 30000) : null; $prod = $h['elec_solar'] ? mt_rand(1, 7) * $days + mt_rand(0, 90) : 0;
    $insR->execute([$h['id'], null, '2026-06-28', $m0, $i0, 0, null]);
    $insR->execute([$h['id'], null, '2026-10-01', $m0 + $use, $h['elec_solar'] ? $i0 + $prod : null, 0, null]);
    $U += $use; $P += $prod;
}
$insR->execute([null, 'NH', '2026-06-28', 15000, 9000, 0, null]);
$insR->execute([null, 'NH', '2026-10-01', 15418, 10200, 0, null]);
$insR->execute([null, 'Shed', '2026-06-28', null, 120.5, 0, 'MWh']);
$insR->execute([null, 'Shed', '2026-10-01', null, 121.5, 0, 'MWh']);

// A made-up Origin bill that balances with about 44 kWh a day un-metered.
$export = 3302.868; $exportAdj = round($export / 92 * $days);
$battery = round(4.2 * 2 * $days);
$importAdj = $U + 418 + $exportAdj + 4190 - ($P + 1200 + 1000) - $battery;
$usageKwh = round($importAdj * 92 / $days, 3);
$rate = 0.334301; $usageAud = round($usageKwh * $rate, 2); $exportAud = round($export * 0.03, 2); $supply = 237.92;
$origin = ['from' => '2026-07-01', 'to' => '2026-09-30', 'usage_kwh' => $usageKwh, 'usage_rate' => $rate, 'usage_aud' => $usageAud, 'discount_aud' => 0, 'supply_days' => 92, 'supply_aud' => $supply,
           'export_kwh' => $export, 'export_rate' => 0.03, 'export_aud' => $exportAud, 'rebate_aud' => 0, 'total_aud' => round($usageAud + $supply - $exportAud, 2)];
$pdo->prepare("INSERT INTO elec_quarters (label,prev_date,read_date,origin_json,gp_cost) VALUES (?,?,?,?,?)")->execute(['Oct 2026', '2026-06-28', '2026-10-01', json_encode($origin), 371.25]);

// NSW public holidays 2026–2027 (for business-day counts). Entered from general knowledge:
// check against the NSW Government list each year and correct on the Public holidays page.
$hol = [['2026-01-01','New Year\'s Day'],['2026-01-26','Australia Day'],['2026-04-03','Good Friday'],['2026-04-04','Easter Saturday'],['2026-04-05','Easter Sunday'],['2026-04-06','Easter Monday'],
 ['2026-04-25','Anzac Day'],['2026-06-08','King\'s Birthday'],['2026-10-05','Labour Day'],['2026-12-25','Christmas Day'],['2026-12-26','Boxing Day'],['2026-12-28','Additional day (Boxing Day on a Saturday)'],
 ['2027-01-01','New Year\'s Day'],['2027-01-26','Australia Day'],['2027-03-26','Good Friday'],['2027-03-27','Easter Saturday'],['2027-03-28','Easter Sunday'],['2027-03-29','Easter Monday'],
 ['2027-04-25','Anzac Day'],['2027-06-14','King\'s Birthday'],['2027-10-04','Labour Day'],['2027-12-25','Christmas Day'],['2027-12-26','Boxing Day'],['2027-12-27','Additional day (Christmas on a Saturday)'],['2027-12-28','Additional day (Boxing Day on a Sunday)']];
$st = $pdo->prepare("INSERT INTO public_holidays (holiday_date,name,note) VALUES (?,?,?)");
foreach ($hol as $x) $st->execute([$x[0], $x[1], 'to check against the NSW Government list']);

// Xero import settings – EXAMPLE values: replace with the codes from Bend's new Xero chart of accounts.
$xd = [['xero.invoice_prefix', 'Invoice number prefix (Xero)', 'text', null, 'Put in front of every invoice number in the Xero import file, e.g. INV-.'],
 ['xero.tax_type', 'Tax type on invoice lines (Xero)', 'text', null, 'Exactly as Xero names it, e.g. "BAS Excluded" if Bend isn\'t registered for GST – check with the bookkeeper.'],
 ['xero.account_workhours', 'Account code: work hours charged', 'text', null, 'From the Xero chart of accounts.'],
 ['xero.item_workhours', 'Item code: work hours', 'text', null, 'Optional item code in Xero.'],
 ['xero.account_elec_usage', 'Account code: electricity re-billed', 'text', null, 'From the Xero chart of accounts.'],
 ['xero.account_elec_credit', 'Account code: solar and shared credits', 'text', null, 'From the Xero chart of accounts.']];
$st = $pdo->prepare("INSERT INTO policy_setting_defs (setting_key,module,label,kind,choices,help,sort_order) VALUES (?,?,?,?,?,?,?)");
foreach ($xd as $i => $x) $st->execute([$x[0], 'xero', $x[1], $x[2], $x[3], $x[4], 900 + $i]);
$st = $pdo->prepare("INSERT INTO policy_settings (setting_key,value,effective_from,decision_ref) VALUES (?,?,?,?)");
foreach ([['xero.invoice_prefix','INV-'],['xero.tax_type','BAS Excluded'],['xero.account_workhours','4100'],['xero.item_workhours','WCH'],['xero.account_elec_usage','4200'],['xero.account_elec_credit','4210']] as $x)
    $st->execute([$x[0], $x[1], '2024-01-01', 'EXAMPLE – replace with Bend\'s Xero codes']);
