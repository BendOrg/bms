<?php
// Electricity module: meter readings, the quarter (calculate, review, sign off), bills.
declare(strict_types=1);
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/../register/model.php';

$u = current_user();
$today = date('Y-m-d');
$photoDir = __DIR__ . '/../../storage/photos';

switch ($a) {

// ---------------------------------------------------------------- home
case '':
    $html = '';
    if (can('elec.read')) $html .= '<p><a class="btn" href="' . h(url('electricity', 'read')) . '">Enter meter readings</a></p>';
    if (can('elec.quarter')) {
        $html .= '<h2>Quarters</h2><table><tr><th>Quarter</th><th>Readings</th><th>Status</th><th></th></tr>';
        foreach (q("SELECT * FROM elec_quarters ORDER BY read_date DESC")->fetchAll() as $qt) {
            $st = $qt['status'] === 'signed_off' ? '<span class="tag ok">signed off ' . fmt_date($qt['signed_off_at']) . ', bills released</span>' : ($qt['calculated_at'] ? '<span class="tag warn">calculated – waiting for sign-off</span>' : '<span class="tag soft">draft</span>');
            $html .= '<tr><td>' . h($qt['label']) . '</td><td>' . fmt_date($qt['prev_date']) . ' – ' . fmt_date($qt['read_date']) . '</td><td>' . $st . '</td><td><a class="btn small ghost" href="' . h(url('electricity', 'quarter', ['id' => $qt['id']])) . '">Open</a></td></tr>';
        }
        $html .= '</table><p><a class="btn ghost" href="' . h(url('electricity', 'quarter')) . '">Start a new quarter</a></p>';
        // credits owed to households (net producers), latest bill per household only
        $credits = q("SELECT b.*, q.label, hh.label AS hh FROM elec_bills b JOIN elec_quarters q ON q.id=b.quarter_id JOIN households hh ON hh.id=b.household_id
                      WHERE b.due<0 AND b.refunded_at IS NULL AND b.id=(SELECT b2.id FROM elec_bills b2 WHERE b2.household_id=b.household_id ORDER BY b2.issue_date DESC, b2.id DESC LIMIT 1) ORDER BY hh.label")->fetchAll();
        $rule = req_setting('elec.net_credit', $today);
        $html .= '<h2>Credits owed to households</h2><p class="hint">Net producers. Rule now: ' . h(['carry' => 'used against the next bills; refunded on request or on a final bill', 'refund' => 'paid out after each quarter'][$rule] ?? $rule) . ' (policy setting <code>elec.net_credit</code>).</p>';
        if (!$credits) $html .= '<p class="empty">No credits outstanding.</p>';
        else {
            $html .= '<table><tr><th>House</th><th>From</th><th class="num">Credit</th><th>Refund</th></tr>';
            foreach ($credits as $c) $html .= '<tr><td>' . h($c['hh']) . '</td><td>' . h($c['label']) . '</td><td class="num">' . money(-(float)$c['due']) . '</td><td><form method="post" action="' . h(url('electricity', 'quarter')) . '" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="refund"><input type="hidden" name="bill_id" value="' . (int)$c['id'] . '"><input name="refund_ref" placeholder="Bank transfer ref"><button class="small ghost-btn">Mark refunded</button></form></td></tr>';
            $html .= '</table>';
        }
    }
    // A household's own bills
    $mine = own_household_ids($u);
    if ($mine) {
        $in = implode(',', array_map('intval', $mine));
        $bills = q("SELECT b.*, q.label, hh.label AS hh FROM elec_bills b JOIN elec_quarters q ON q.id=b.quarter_id JOIN households hh ON hh.id=b.household_id WHERE b.household_id IN ($in) ORDER BY q.read_date DESC")->fetchAll();
        $html .= '<h2>Your electricity bills</h2>';
        if (!$bills) $html .= '<p class="empty">No bills yet. They appear here once a quarter is signed off.</p>';
        else {
            $html .= '<table><tr><th>Quarter</th><th>House</th><th class="num">Used</th><th class="num">Solar</th><th class="num">To pay</th><th>Pay by</th><th></th></tr>';
            $dueOf = fn($b) => (float)($b['due'] ?? $b['net']);
            foreach ($bills as $b) $html .= '<tr><td>' . h($b['label']) . '</td><td>' . h($b['hh']) . '</td><td class="num">' . (int)$b['used'] . ' kWh</td><td class="num">' . ((int)$b['produced'] ? (int)$b['produced'] . ' kWh' : '') . '</td><td class="num">' . ($dueOf($b) < 0 ? '<span class="tag ok">credit ' . money(-$dueOf($b)) . '</span>' : money($dueOf($b))) . '</td><td>' . ($dueOf($b) > 0 ? fmt_date($b['pay_by']) : '–') . '</td><td><a class="btn small ghost" href="' . h(url('electricity', 'bill', ['id' => $b['id']])) . '">View</a></td></tr>';
            $html .= '</table>';
        }
    }
    page('Electricity', $html ?: '<p class="empty">Nothing here for your access level.</p>');
    break;

// ---------------------------------------------------------------- meter readings (phone)
case 'read':
    require_can('elec.read');
    $date = valid_date((string)($_GET['date'] ?? '')) ? $_GET['date'] : $today;
    $high = req_num('elec.high_daily_kwh', $today);
    $pts = elec_points();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $date = (string)($_POST['read_date'] ?? '');
        if (!valid_date($date) || $date > $today) { flash('Please give the reading date (not in the future).'); redirect(url('electricity', 'read')); }
        $saved = 0; $warn = [];
        foreach ($pts as $i => $pt) {
            $m = trim((string)($_POST['meter'][$i] ?? '')); $inv = trim((string)($_POST['inverter'][$i] ?? ''));
            if ($m === '' && $inv === '') continue;
            if (($m !== '' && !is_numeric($m)) || ($inv !== '' && !is_numeric($inv))) { $warn[] = $pt['label'] . ': not a number – not saved'; continue; }
            $photo = null;
            if (!empty($_FILES['photo']['tmp_name'][$i]) && is_uploaded_file($_FILES['photo']['tmp_name'][$i])) {
                $type = @mime_content_type($_FILES['photo']['tmp_name'][$i]) ?: '';
                if (in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/heic'], true) && $_FILES['photo']['size'][$i] <= 8_000_000) {
                    if (!is_dir($photoDir)) mkdir($photoDir, 0770, true);
                    $photo = bin2hex(random_bytes(8)) . '.' . (['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic'][$type]);
                    move_uploaded_file($_FILES['photo']['tmp_name'][$i], $photoDir . '/' . $photo);
                } else $warn[] = $pt['label'] . ': photo not saved (JPG, PNG, WEBP or HEIC up to 8 MB)';
            }
            $est = !empty($_POST['estimated'][$i]) ? 1 : 0;
            q("INSERT INTO elec_readings (household_id,community_code,read_date,meter_kwh,inverter_kwh,estimated,photo,entered_by) VALUES (?,?,?,?,?,?,?,?)",
              [$pt['id'], $pt['code'], $date, $m === '' ? null : (float)$m, $inv === '' ? null : (float)$inv, $est, $photo, $u['id']]);
            audit('electricity', 'reading', 'elec_readings', (int)db()->lastInsertId(), $pt['label'] . ' read on ' . fmt_date($date) . ($m !== '' ? ": meter $m" : '') . ($inv !== '' ? ", inverter $inv" : '') . ($est ? ' (estimated)' : '') . ($photo ? ', with photo' : ''));
            $saved++;
            // plausibility check after saving (warn, never block)
            $last = elec_last_reading($pt, $date);
            if ($last && $m !== '' && $last['meter_kwh'] !== null) {
                $d = max(1, elec_days($last['read_date'], $date)); $use = ((float)$m - (float)$last['meter_kwh']) / $d;
                if ($use < 0) $warn[] = $pt['label'] . ': lower than last time – please check';
                elseif ($use > $high) $warn[] = $pt['label'] . ': ' . round($use, 1) . ' kWh a day – please check';
            }
        }
        flash("$saved readings saved for " . fmt_date($date) . '.' . ($warn ? ' Please check: ' . implode('; ', $warn) . '.' : ''));
        redirect(url('electricity', 'read', ['date' => $date]));
    }
    $html = '<form method="post" enctype="multipart/form-data" class="welcome wide readform">' . csrf_field()
        . '<label>Reading date<input type="date" name="read_date" value="' . h($date) . '" max="' . $today . '"></label>'
        . '<p class="hint">Last reading on the left, today\'s on the right. Add a photo of the display if you can. A check appears if a number looks unusual.</p>';
    foreach ($pts as $i => $pt) {
        $last = elec_last_reading($pt, $date);
        $done = elec_reading($pt, $date);
        $lastTxt = $last ? fmt_date($last['read_date']) . '<br>' . ($pt['has_meter'] ? 'meter ' . h(rtrim(rtrim((string)$last['meter_kwh'], '0'), '.')) : '') . ($pt['has_inverter'] ? '<br>solar ' . h(rtrim(rtrim((string)$last['inverter_kwh'], '0'), '.')) . ($pt['unit'] === 'MWh' ? ' MWh' : '') : '') : '<span class="empty">no earlier reading</span>';
        $html .= '<div class="readrow" data-last="' . h($last['meter_kwh'] ?? '') . '" data-lastdate="' . h($last['read_date'] ?? '') . '" data-high="' . h((string)$high) . '">'
            . '<div class="rl"><b>' . h($pt['label']) . '</b>' . ($pt['portal'] ? ' <span class="tag">portal export</span>' : '') . '<div class="last">' . $lastTxt . '</div></div><div class="rr">'
            . ($done ? '<span class="tag ok">read: ' . h(rtrim(rtrim((string)$done['meter_kwh'], '0'), '.')) . '</span>' : '')
            . ($pt['has_meter'] ? '<label>Meter (kWh)<input type="number" step="0.1" inputmode="decimal" name="meter[' . $i . ']" class="m-in"></label>' : '')
            . ($pt['has_inverter'] ? '<label>Solar inverter (' . h($pt['unit']) . ')<input type="number" step="0.001" inputmode="decimal" name="inverter[' . $i . ']"></label>' : '')
            . '<label class="photo">Photo<input type="file" name="photo[' . $i . ']" accept="image/*" capture="environment"></label>'
            . '<label class="check"><input type="checkbox" name="estimated[' . $i . ']" value="1"> estimated</label><span class="check-msg"></span></div></div>';
    }
    $html .= '<p class="save"><button>Save readings</button></p></form>'
        . '<script>document.querySelectorAll(".readrow").forEach(function(r){var i=r.querySelector(".m-in"),m=r.querySelector(".check-msg");if(!i)return;i.addEventListener("input",function(){var last=parseFloat(r.dataset.last),d=r.dataset.lastdate,h=parseFloat(r.dataset.high),v=parseFloat(i.value),dt=document.querySelector("input[name=read_date]").value;m.textContent="";m.className="check-msg";if(isNaN(v)||isNaN(last)||!d)return;var days=Math.max(1,Math.round((new Date(dt)-new Date(d))/864e5)),per=(v-last)/days;if(per<0){m.textContent="Lower than last time – please check";m.className="check-msg bad";}else if(per>h){m.textContent=per.toFixed(1)+" kWh a day – please check";m.className="check-msg bad";}else{m.textContent=per.toFixed(1)+" kWh a day";m.className="check-msg good";}});});</script>';
    page('Meter readings', $html);
    break;

// ---------------------------------------------------------------- a quarter
case 'quarter':
    require_can('elec.quarter');
    $qt = isset($_GET['id']) ? q("SELECT * FROM elec_quarters WHERE id=?", [(int)$_GET['id']])->fetch() : null;
    $fields = ['from' => 'Bill from', 'to' => 'Bill to', 'usage_kwh' => 'Usage (kWh)', 'usage_rate' => 'Usage rate ($/kWh)', 'usage_aud' => 'Usage ($)', 'discount_aud' => 'Discount ($)', 'supply_days' => 'Supply days',
               'supply_aud' => 'Supply charge ($)', 'export_kwh' => 'Export (kWh)', 'export_rate' => 'Feed-in rate ($/kWh)', 'export_aud' => 'Export credit ($)', 'rebate_aud' => 'Rebate ($)', 'total_aud' => 'Total on the bill ($)'];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $op = $_POST['op'] ?? '';
        if ($op === 'save') {
            if ($qt && $qt['status'] === 'signed_off') { flash('This quarter is signed off and can\'t be changed.'); redirect(url('electricity', 'quarter', ['id' => $qt['id']])); }
            $origin = [];
            foreach ($fields as $k => $l) {
                $v = trim((string)($_POST['o'][$k] ?? ''));
                if (in_array($k, ['from', 'to'], true)) { if (!valid_date($v)) { flash("Please check: $l."); redirect(url('electricity', 'quarter', $qt ? ['id' => $qt['id']] : [])); } $origin[$k] = $v; }
                else { if (!is_numeric($v)) { flash("Please check: $l (a number)."); redirect(url('electricity', 'quarter', $qt ? ['id' => $qt['id']] : [])); } $origin[$k] = (float)$v; }
            }
            $prev = (string)($_POST['prev_date'] ?? ''); $read = (string)($_POST['read_date'] ?? '');
            if (!valid_date($prev) || !valid_date($read) || $read <= $prev) { flash('Please choose the two reading dates, the earlier one first.'); redirect(url('electricity', 'quarter', $qt ? ['id' => $qt['id']] : [])); }
            $vals = [trim((string)$_POST['label']) ?: 'Quarter', $prev, $read, json_encode($origin), (float)($_POST['gp_cost'] ?? 0)];
            if ($qt) { q("UPDATE elec_quarters SET label=?, prev_date=?, read_date=?, origin_json=?, gp_cost=?, calculated_at=NULL, snapshot_json=NULL WHERE id=?", [...$vals, $qt['id']]); $id = (int)$qt['id']; }
            else { q("INSERT INTO elec_quarters (label,prev_date,read_date,origin_json,gp_cost) VALUES (?,?,?,?,?)", $vals); $id = (int)db()->lastInsertId(); }
            audit('electricity', 'quarter_save', 'elec_quarters', $id, 'Quarter ' . $vals[0] . ': Origin bill and Green Power saved', null, ['origin' => $origin, 'gp_cost' => $vals[4]]);
            flash('Saved. Now calculate.');
            redirect(url('electricity', 'quarter', ['id' => $id]));
        }
        if ($op === 'calculate' && $qt && $qt['status'] === 'draft') {
            $in = elec_quarter_input($qt); $set = elec_settings($qt['read_date']);
            $res = elec_calculate($in, $set);
            q("UPDATE elec_quarters SET snapshot_json=?, calculated_by=?, calculated_at=NOW() WHERE id=?", [json_encode(['input' => $in, 'settings' => $set, 'result' => $res]), $u['id'], $qt['id']]);
            audit('electricity', 'calculate', 'elec_quarters', (int)$qt['id'], 'Quarter ' . $qt['label'] . ' calculated: price $' . $res['price'] . ', factor ' . $res['factor'] . ', shortfall $' . number_format($res['shortfall'] ?? 0, 2));
            flash('Calculated. Check the warnings and the figures below, then a second person signs off.');
            redirect(url('electricity', 'quarter', ['id' => $qt['id']]));
        }
        if ($op === 'refund' && can('elec.quarter')) {
            $bid = (int)($_POST['bill_id'] ?? 0); $ref = trim((string)($_POST['refund_ref'] ?? ''));
            if ($ref === '') { flash('Please give the payment reference (e.g. the bank transfer).'); redirect(url('electricity')); }
            q("UPDATE elec_bills SET refunded_at=NOW(), refunded_by=?, refund_ref=? WHERE id=? AND due<0 AND refunded_at IS NULL", [$u['id'], mb_substr($ref, 0, 80), $bid]);
            audit('electricity', 'refund', 'elec_bills', $bid, 'Electricity credit refunded, ref ' . $ref);
            flash('Marked as refunded – the credit won\'t carry to the next bill.');
            redirect(url('electricity'));
        }
        if ($op === 'signoff' && $qt && $qt['status'] === 'draft' && $qt['snapshot_json']) {
            if ((int)$qt['calculated_by'] === (int)$u['id']) { flash('Someone other than the person who calculated it signs off (no self-approval).'); redirect(url('electricity', 'quarter', ['id' => $qt['id']])); }
            $snap = json_decode($qt['snapshot_json'], true); $res = $snap['result'];
            if (!empty($res['blocking'])) { flash('Can\'t sign off yet: ' . implode('; ', $res['blocking'])); redirect(url('electricity', 'quarter', ['id' => $qt['id']])); }
            $issue = $today; $payBy = elec_pay_by($issue);
            foreach ($res['households'] as $h) {
                if (!empty($h['skipped'])) continue;
                // credit left on this household's last bill (net producer earlier) and not refunded → used on this bill
                $prevBill = q("SELECT due, net, refunded_at FROM elec_bills WHERE household_id=? ORDER BY issue_date DESC, id DESC LIMIT 1", [$h['household_id']])->fetch();
                $prevDue = $prevBill ? (float)($prevBill['due'] ?? $prevBill['net']) : 0;
                $creditIn = ($prevBill && $prevDue < 0 && !$prevBill['refunded_at']) ? -$prevDue : 0;
                $due = round((float)$h['net'] - $creditIn, 2);
                q("INSERT INTO elec_bills (quarter_id,household_id,meter_prev,meter_now,inv_prev,inv_now,estimated,used,produced,price,fit,bill,credit,net,credit_in,due,issue_date,pay_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
                  [$qt['id'], $h['household_id'], $h['meter_prev'], $h['meter_now'], $h['inv_prev'], $h['inv_now'], !empty($h['estimated']) ? 1 : 0, $h['used'], $h['produced'], $res['price'], $res['fit'], $h['bill'], $h['credit'], $h['net'], $creditIn, $due, $issue, $payBy]);
                if ($due < 0) audit('electricity', 'credit', 'elec_bills', (int)db()->lastInsertId(), 'House ' . $h['key'] . ' is a net producer: credit ' . money(-$due) . (!empty($h['final']) ? ' (final bill – to refund)' : ''));
            }
            q("UPDATE elec_quarters SET status='signed_off', signed_off_by=?, signed_off_at=NOW() WHERE id=?", [$u['id'], $qt['id']]);
            audit('electricity', 'signoff', 'elec_quarters', (int)$qt['id'], 'Quarter ' . $qt['label'] . ' signed off; bills released, pay by ' . fmt_date($payBy));
            flash('Signed off. Households can now see their bills; the invoice lines are ready to download.');
            redirect(url('electricity', 'quarter', ['id' => $qt['id']]));
        }
        redirect(url('electricity', 'quarter', $qt ? ['id' => $qt['id']] : []));
    }

    if ($qt && ($_GET['xero'] ?? '') === '1' && $qt['status'] === 'signed_off') {
        require_once __DIR__ . '/../../core/xero.php';
        $snap = json_decode($qt['snapshot_json'], true); $res = $snap['result']; $on = $qt['read_date'];
        $first = (int)($_GET['first_no'] ?? 0); $invDate = (string)($_GET['inv_date'] ?? ''); $due = (string)($_GET['due_date'] ?? '');
        if ($first < 1 || !valid_date($invDate) || !valid_date($due)) { flash('Please give the first invoice number and both dates.'); redirect(url('electricity', 'quarter', ['id' => $qt['id']])); }
        $it = ['u' => req_setting('elec.item_usage', $on), 'p' => req_setting('elec.item_production', $on), 's' => req_setting('elec.item_shared', $on)];
        $acU = req_setting('xero.account_elec_usage', $on); $acC = req_setting('xero.account_elec_credit', $on);
        $invoices = [];
        foreach ($res['households'] as $h) {
            if (!empty($h['skipped'])) continue;
            $cust = q("SELECT COALESCE(org.name, CONCAT(p.first_name,' ',p.last_name)) FROM households hh JOIN lot_owners lo ON lo.lot_id=hh.lot_id AND lo.owned_to IS NULL LEFT JOIN people p ON p.id=lo.person_id LEFT JOIN organisations org ON org.id=lo.organisation_id WHERE hh.id=? LIMIT 1", [$h['household_id']])->fetchColumn();
            $lines = [['item' => $it['u'], 'desc' => 'House ' . $h['key'] . ': meter ' . $h['meter_prev'] . ' to ' . $h['meter_now'] . ', ' . $res['days'] . ' days ' . fmt_date($qt['prev_date']) . ' to ' . fmt_date($qt['read_date']) . ', ' . $h['daily_used'] . ' kWh/day' . (!empty($h['estimated']) ? ' (ESTIMATED)' : ''), 'qty' => $h['used'], 'unit' => $res['price'], 'account' => $acU]];
            if (!empty($h['chl'])) $lines[] = ['item' => $it['s'], 'desc' => 'Shared solar and battery credit', 'qty' => 1, 'unit' => -round($h['credit'], 2), 'account' => $acC];
            elseif (!empty($h['pv'])) $lines[] = ['item' => $it['p'], 'desc' => 'Solar ' . $h['inv_prev'] . ' to ' . $h['inv_now'] . ', ' . $h['daily_prod'] . ' kWh/day', 'qty' => $h['produced'], 'unit' => -$res['fit'], 'account' => $acC];
            $invoices[] = ['contact' => (string)$cust, 'reference' => 'Electricity ' . $qt['label'] . ' – house ' . $h['key'], 'lines' => $lines];
        }
        audit('electricity', 'export_xero', 'elec_quarters', (int)$qt['id'], 'Xero import file downloaded: ' . $qt['label'] . ' (from no. ' . $first . ')');
        xero_send('xero-electricity-' . $qt['read_date'] . '.csv', $invoices, $first, $invDate, $due, $on);
    }
    if ($qt && ($_GET['csv'] ?? '') === '1' && $qt['status'] === 'signed_off') {
        $snap = json_decode($qt['snapshot_json'], true); $res = $snap['result'];
        audit('electricity', 'export', 'elec_quarters', (int)$qt['id'], 'Invoice lines downloaded: ' . $qt['label']);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="electricity-' . $qt['read_date'] . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['House', 'Customer', 'Item', 'Description', 'Quantity', 'Price', 'Amount', 'Pay by']);
        $it = ['u' => req_setting('elec.item_usage', $qt['read_date']), 'p' => req_setting('elec.item_production', $qt['read_date']), 's' => req_setting('elec.item_shared', $qt['read_date'])];
        $payBy = q("SELECT pay_by FROM elec_bills WHERE quarter_id=? LIMIT 1", [$qt['id']])->fetchColumn();
        foreach ($res['households'] as $h) {
            if (!empty($h['skipped'])) continue;
            $cust = q("SELECT COALESCE(org.name, CONCAT(p.first_name,' ',p.last_name)) FROM households hh JOIN lot_owners lo ON lo.lot_id=hh.lot_id AND lo.owned_to IS NULL LEFT JOIN people p ON p.id=lo.person_id LEFT JOIN organisations org ON org.id=lo.organisation_id WHERE hh.id=? LIMIT 1", [$h['household_id']])->fetchColumn();
            $desc = 'Meter ' . $h['meter_prev'] . ' to ' . $h['meter_now'] . ', ' . $res['days'] . ' days ' . fmt_date($qt['prev_date']) . ' to ' . fmt_date($qt['read_date']) . ', ' . $h['daily_used'] . ' kWh/day' . (!empty($h['estimated']) ? ' (ESTIMATED)' : '');
            fputcsv($out, [$h['key'], $cust, $it['u'], $desc, $h['used'], $res['price'], number_format($h['bill'], 2, '.', ''), $payBy]);
            if (!empty($h['chl'])) fputcsv($out, [$h['key'], $cust, $it['s'], 'Shared solar and battery credit', 1, -$res['chl_share'], number_format(-$h['credit'], 2, '.', ''), $payBy]);
            elseif (!empty($h['pv'])) fputcsv($out, [$h['key'], $cust, $it['p'], 'Solar ' . $h['inv_prev'] . ' to ' . $h['inv_now'] . ', ' . $h['daily_prod'] . ' kWh/day', $h['produced'], -$res['fit'], number_format(-$h['credit'], 2, '.', ''), $payBy]);
        }
        exit;
    }

    $o = $qt ? json_decode($qt['origin_json'], true) : [];
    $dates = array_column(q("SELECT DISTINCT read_date FROM elec_readings ORDER BY read_date DESC LIMIT 12")->fetchAll(), 'read_date');
    $dOpts = fn($sel) => implode('', array_map(fn($d) => '<option value="' . $d . '"' . ($d === $sel ? ' selected' : '') . '>' . fmt_date($d) . '</option>', $dates));
    $locked = $qt && $qt['status'] === 'signed_off';
    $html = '';
    if ($qt && $qt['snapshot_json']) {
        $snap = json_decode($qt['snapshot_json'], true); $res = $snap['result']; $set = $snap['settings'];
        $html .= '<h2>Review</h2>';
        if (!empty($res['blocking'])) $html .= '<div class="flash block"><b>Must be fixed before sign-off:</b><ul>' . implode('', array_map(fn($w) => '<li>' . h($w) . '</li>', $res['blocking'])) . '</ul></div>';
        if ($res['warnings']) $html .= '<div class="flash"><b>Please check:</b><ul>' . implode('', array_map(fn($w) => '<li>' . h($w) . '</li>', $res['warnings'])) . '</ul></div>';
        $html .= '<div class="tiles">' . tile((int)round($res['price'] * 10000) / 100 == 0 ? 0 : (int)round($res['price'] * 100), 'cents per kWh (price ' . $res['price'] . ')') . tile((int)round($res['fit'] * 100), 'cents per kWh credit (FIT ' . $res['fit'] . ')') . tile((int)round($res['net_rebilled']), 'dollars re-billed (net)') . tile((int)round($res['shortfall']), 'dollars cost to the NA', '') . '</div>';
        $html .= '<div class="cols"><div class="welcome"><h2>How the price and credit were worked out</h2><table class="kv">'
            . '<tr><td>Origin rate</td><td>' . $res['origin_rate'] . ' $/kWh</td></tr><tr><td>Green Power</td><td>' . money($res['gp_cost']) . ' ÷ ' . number_format($res['total_usage']) . ' kWh</td></tr><tr><td><b>Price</b></td><td><b>' . $res['price'] . ' $/kWh</b></td></tr>'
            . '<tr><td>Credit before factor</td><td>' . $res['fit_base'] . '</td></tr><tr><td>Factor (' . h($res['factor_mode']) . ')</td><td>' . $res['factor'] . '</td></tr><tr><td><b>Credit (FIT)</b></td><td><b>' . $res['fit'] . ' $/kWh</b></td></tr>'
            . '<tr><td>Shared credit, each of ' . (int)$set['chl_share_count'] . ' (' . h($set['chl_share_source']) . ')</td><td>' . money($res['chl_share']) . '</td></tr>'
            . '<tr><td>Two NA-cost views differ by</td><td>' . money($res['difference']) . ' (within ' . money($set['tolerance_aud']) . '?)</td></tr></table></div>'
            . '<div class="welcome"><h2>Electricity balance (kWh)</h2><table class="kv"><tr><th>In</th><th class="num"></th><th>Out</th><th class="num"></th></tr>'
            . '<tr><td>From the grid (pro-rated)</td><td class="num">' . number_format($res['import_adj']) . '</td><td>Households</td><td class="num">' . number_format($res['household_used']) . '</td></tr>'
            . '<tr><td>Household solar</td><td class="num">' . number_format($res['household_prod']) . '</td><td>Neighbourhood House</td><td class="num">' . number_format($res['nh_used']) . '</td></tr>'
            . '<tr><td>NH and shed solar</td><td class="num">' . number_format($res['nh_prod'] + $res['shed_prod']) . '</td><td>To the grid (pro-rated)</td><td class="num">' . number_format($res['export_adj']) . '</td></tr>'
            . '<tr><td>Batteries (' . h((string)$set['battery_kwh_per_day']) . ' kWh/day × ' . h((string)$set['batteries']) . ')</td><td class="num">' . number_format($res['battery_kwh']) . '</td><td>Un-metered (balancing)</td><td class="num">' . number_format($res['unmetered']) . '</td></tr></table>'
            . '<p class="hint">' . $res['days'] . ' reading days, ' . $res['origin_days'] . ' bill days. Un-metered = ' . round($res['unmetered'] / max(1, $res['days']), 1) . ' kWh a day (shed, pumps, losses).</p></div></div>';
        $html .= '<h2>Households</h2><table><tr><th>House</th><th class="num">Used</th><th class="num">kWh/day</th><th class="num">Solar</th><th class="num">Bill</th><th class="num">Credit</th><th class="num">Net</th></tr>';
        foreach ($res['households'] as $hrow) {
            if (!empty($hrow['skipped'])) { $html .= '<tr class="past"><td>' . h($hrow['key']) . '</td><td colspan="6"><span class="tag warn">no reading – not billed</span></td></tr>'; continue; }
            $html .= '<tr><td>' . h($hrow['key']) . (!empty($hrow['chl']) ? ' <span class="tag">shared credit</span>' : '') . (!empty($hrow['estimated']) ? ' <span class="tag warn">estimated</span>' : '') . '</td><td class="num">' . number_format($hrow['used']) . '</td><td class="num">' . $hrow['daily_used'] . '</td><td class="num">' . ($hrow['produced'] ? number_format($hrow['produced']) : '') . '</td><td class="num">' . money($hrow['bill']) . '</td><td class="num">' . ($hrow['credit'] ? '−' . money($hrow['credit']) : '') . '</td><td class="num"><b>' . money($hrow['net']) . '</b></td></tr>';
        }
        $it = $res['items'];
        $html .= '</table><div class="cols"><div class="welcome"><h2>Totals to tick off in the accounts</h2><table class="kv"><tr><td>Usage (' . h(req_setting('elec.item_usage', $qt['read_date'])) . ')</td><td>' . number_format($it['usage_qty']) . ' kWh · ' . money($it['usage_value']) . '</td></tr><tr><td>Own solar credit (' . h(req_setting('elec.item_production', $qt['read_date'])) . ')</td><td>' . number_format($it['production_qty']) . ' kWh · ' . money($it['production_value']) . '</td></tr><tr><td>Shared credit (' . h(req_setting('elec.item_shared', $qt['read_date'])) . ')</td><td>' . money($it['chl_share_value']) . '</td></tr><tr><td><b>Net re-billed</b></td><td><b>' . money($res['net_rebilled']) . '</b></td></tr></table></div>'
            . '<div class="welcome"><h2>Cost to the NA</h2><table class="kv"><tr><td>Origin bill</td><td>' . money($res['origin_total']) . '</td></tr><tr><td>Green Power</td><td>' . money($res['gp_cost']) . '</td></tr><tr><td>Less net re-billed</td><td>−' . money($res['net_rebilled']) . '</td></tr><tr><td><b>Shortfall (to journal)</b></td><td><b>' . money($res['cash_shortfall']) . '</b></td></tr><tr><td colspan="2" class="hint">Check: NH usage ' . money($res['nh_bill']) . ' + un-metered ' . money($res['unmetered_cost']) . ' + supply ' . money($res['supply_used']) . ' − NH and shed solar ' . money($res['na_pv_earned']) . ' = ' . money($res['calc_na_cost']) . '</td></tr></table></div></div>';
        $html .= '<p class="hint">Calculated ' . fmt_date($qt['calculated_at']) . ' by ' . h((string)q("SELECT username FROM users WHERE id=?", [$qt['calculated_by']])->fetchColumn()) . ' with the settings in force on ' . fmt_date($qt['read_date']) . '. Everything used is saved with the quarter.</p>';
        if ($locked) {
            $html .= '<p class="flash">Signed off by ' . h((string)q("SELECT username FROM users WHERE id=?", [$qt['signed_off_by']])->fetchColumn()) . ' on ' . fmt_date($qt['signed_off_at']) . '. Bills are released. <a class="btn small" href="' . h(url('electricity', 'quarter', ['id' => $qt['id'], 'csv' => 1])) . '">Invoice lines (CSV)</a></p>';
            require_once __DIR__ . '/../../core/xero.php';
            $html .= xero_form('electricity', 'quarter', ['id' => $qt['id']], (string)q("SELECT pay_by FROM elec_bills WHERE quarter_id=? LIMIT 1", [$qt['id']])->fetchColumn());
        } else {
            $html .= '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="calculate"><button class="ghost-btn">Calculate again</button></form> '
                . '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="signoff"><button>Sign off and release the bills</button></form>'
                . '<p class="hint">Sign-off is by someone other than the person who calculated it.</p>';
        }
    }
    if (!$locked) {
        $html .= ($qt ? '<details' . ($qt['snapshot_json'] ? '' : ' open') . '><summary>The quarter\'s inputs</summary>' : '') . '<form method="post" class="welcome wide">' . csrf_field() . '<input type="hidden" name="op" value="save">'
            . '<div class="row2"><label>Quarter name<input name="label" value="' . h($qt['label'] ?? '') . '" placeholder="e.g. Jan 2027"></label><label>Green Power bought ($ incl GST)<input name="gp_cost" type="number" step="0.01" value="' . h((string)($qt['gp_cost'] ?? '0')) . '"></label></div>'
            . '<div class="row2"><label>Previous readings<select name="prev_date">' . $dOpts($qt['prev_date'] ?? ($dates[1] ?? '')) . '</select></label><label>This quarter\'s readings<select name="read_date">' . $dOpts($qt['read_date'] ?? ($dates[0] ?? '')) . '</select></label></div>'
            . '<h2>Origin bill – check every figure</h2><p class="hint">In the full version these are read from the PDF and shown here to confirm (the treasurer\'s program already does this).</p><div class="grid3f">';
        foreach ($fields as $k => $l) $html .= '<label>' . h($l) . '<input name="o[' . $k . ']" ' . (in_array($k, ['from', 'to'], true) ? 'type="date"' : 'inputmode="decimal"') . ' value="' . h((string)($o[$k] ?? '')) . '"></label>';
        $html .= '</div><p class="save"><button>Save</button></p></form>' . ($qt ? '</details>' : '');
        if ($qt && !$qt['snapshot_json']) $html .= '<form method="post">' . csrf_field() . '<input type="hidden" name="op" value="calculate"><p><button>Calculate</button></p></form>';
    }
    page($qt ? 'Electricity · ' . $qt['label'] : 'New quarter', $html);
    break;

// ---------------------------------------------------------------- a household's bill
case 'bill':
    $b = q("SELECT b.*, q.label, q.prev_date, q.read_date, hh.label AS hh, hh.elec_meter_id, hh.lot_id FROM elec_bills b JOIN elec_quarters q ON q.id=b.quarter_id JOIN households hh ON hh.id=b.household_id WHERE b.id=?", [(int)($_GET['id'] ?? 0)])->fetch();
    if (!$b) { page('Not found', '<p class="empty">No such bill.</p>'); break; }
    if (!can('elec.quarter') && !in_array((int)$b['household_id'], own_household_ids($u), true)) require_can('elec.quarter');
    $days = elec_days($b['prev_date'], $b['read_date']);
    $s = fn($k) => h((string)req_setting($k, $b['issue_date']));
    $due = (float)($b['due'] ?? $b['net']); $creditIn = (float)($b['credit_in'] ?? 0);
    $isCredit = $due < 0;
    $final = (bool)q("SELECT COUNT(*) FROM occupancies WHERE household_id=? AND role IN ('owner','tenant') AND moved_out>=? AND moved_out<=?", [$b['household_id'], $b['prev_date'], $b['read_date']])->fetchColumn();
    $rule = req_setting('elec.net_credit', $b['issue_date']);
    if ($isCredit) {
        $creditText = $b['refunded_at'] ? 'This credit was paid to you on ' . fmt_date(substr($b['refunded_at'], 0, 10)) . '.'
            : ($final || $rule === 'refund' ? 'We\'ll pay this credit to you – please make sure the treasury has your bank details.'
            : 'Nothing to pay. The credit is used against your next electricity bills. You can ask for it to be paid out any time.');
    }
    $head = $isCredit ? '<span class="hint">Your credit</span><br><span class="big credit">' . money(-$due) . '</span><br><span class="hint">nothing to pay</span>'
                      : '<span class="hint">To pay</span><br><span class="big">' . money(max(0, $due)) . '</span><br><span class="hint">' . ($due > 0 ? 'by ' . fmt_date($b['pay_by']) : 'nothing to pay') . '</span>';
    $html = '<div class="welcome wide billcard"><div class="billhead"><div><b>Bend Neighbourhood Association</b><br><span class="hint">Electricity · ' . h($b['label']) . '</span></div><div class="num">' . $head . '</div></div>'
        . '<table class="kv"><tr><td>House</td><td>' . h($b['hh']) . ' ' . h(config()['street_name'] ?? '') . '</td></tr><tr><td>Meter</td><td>' . h($b['elec_meter_id']) . '</td></tr>'
        . '<tr><td>Period</td><td>' . fmt_date($b['prev_date']) . ' to ' . fmt_date($b['read_date']) . ' (' . $days . ' days)</td></tr>'
        . '<tr><td>Meter readings</td><td>' . h((string)$b['meter_prev']) . ' → ' . h((string)$b['meter_now']) . ($b['estimated'] ? ' <span class="tag warn">estimated</span>' : '') . '</td></tr>'
        . '<tr><td>Used</td><td>' . (int)$b['used'] . ' kWh (' . round($b['used'] / max(1, $days), 1) . ' a day) × ' . round((float)$b['price'] * 100, 2) . ' c/kWh = ' . money((float)$b['bill']) . '</td></tr>'
        . ((float)$b['credit'] ? '<tr><td>Solar credit</td><td>' . ((int)$b['produced'] ? (int)$b['produced'] . ' kWh × ' . round((float)$b['fit'] * 100, 2) . ' c/kWh' : 'shared solar and batteries') . ' = −' . money((float)$b['credit']) . '</td></tr>' : '')
        . ($creditIn > 0 ? '<tr><td>This quarter</td><td>' . money((float)$b['net']) . '</td></tr><tr><td>Credit from your last bill</td><td>−' . money($creditIn) . '</td></tr>' : '')
        . ($isCredit ? '<tr class="creditrow"><td><b>Your credit</b></td><td><b>' . money(-$due) . '</b> · issued ' . fmt_date($b['issue_date']) . '</td></tr></table><p class="credit-note">' . h($creditText) . '</p>'
                     : '<tr><td><b>To pay</b></td><td><b>' . money(max(0, $due)) . '</b> · issued ' . fmt_date($b['issue_date']) . ($due > 0 ? ', pay by ' . fmt_date($b['pay_by']) : '') . '</td></tr></table>')
        . ($isCredit ? '' : '<h2>How to pay</h2><p>' . $s('elec.payment_methods') . '</p><h2>Trouble paying?</h2><p>' . $s('elec.hardship') . '</p>')
        . '<h2>Questions or complaints</h2><p>' . $s('elec.enquiries') . '<br>' . $s('elec.ombudsman') . '</p>'
        . '<p class="hint">No late fees are charged.</p></div><p><button onclick="window.print()" class="ghost-btn">Print</button></p>';
    page('Electricity bill', $html);
    break;

default:
    http_response_code(404);
    page('Not found', '<p class="empty">No such page.</p>');
}
