<?php
// Export in the layout of Xero's sales-invoice import file (Business › Invoices › Import).
// Column names follow Xero's CSV template as known on 2 Dec 2026 – CHECK against the template downloaded from
// Bend's own Xero before the first real import (Xero changes it now and then). Dates are dd/mm/yyyy (Australian Xero).
// Account codes, tax type, item codes and the invoice number prefix are dated policy settings (xero.*), not code.
declare(strict_types=1);

const XERO_COLUMNS = ['*ContactName', 'EmailAddress', 'POAddressLine1', 'POAddressLine2', 'POAddressLine3', 'POAddressLine4', 'POCity', 'PORegion',
    'POPostalCode', 'POCountry', '*InvoiceNumber', 'Reference', '*InvoiceDate', '*DueDate', 'InventoryItemCode', '*Description', '*Quantity',
    '*UnitAmount', 'Discount', '*AccountCode', '*TaxType', 'TrackingName1', 'TrackingOption1', 'TrackingName2', 'TrackingOption2', 'Currency', 'BrandingTheme'];

/** Form asking for the first invoice number and dates (the bookkeeper reads the next number from Xero once per batch). */
function xero_form(string $module, string $action, array $keep, string $defaultDue): string {
    $hidden = '<input type="hidden" name="m" value="' . h($module) . '"><input type="hidden" name="a" value="' . h($action) . '"><input type="hidden" name="xero" value="1">';
    foreach ($keep as $k => $v) $hidden .= '<input type="hidden" name="' . h($k) . '" value="' . h((string)$v) . '">';
    return '<details class="xero"><summary>File for Xero import</summary><form method="get" class="inline policyform">' . $hidden
        . '<label>First invoice number <input type="number" name="first_no" min="1" required placeholder="next number in Xero"></label>'
        . '<label>Invoice date <input type="date" name="inv_date" value="' . date('Y-m-d') . '"></label>'
        . '<label>Due date <input type="date" name="due_date" value="' . h($defaultDue) . '"></label><button class="small">Download</button>'
        . '<p class="hint">Layout of Xero\'s sales-invoice import – check it against the template from Bend\'s Xero before the first real import. Account codes and tax type come from the policy settings (xero.*). In Xero, an invoice whose total is below zero needs to be a credit note: these are listed separately at the end of the file.</p></form></details>';
}

/**
 * $invoices: [ ['contact' => 'Name', 'reference' => '…', 'lines' => [ ['item' => code, 'desc' => '…', 'qty' => n, 'unit' => n, 'account' => code], … ] ], … ]
 * Invoices with a negative total come last and are marked in the Reference, so the bookkeeper can enter them as credit notes.
 */
function xero_send(string $filename, array $invoices, int $firstNo, string $invDate, string $dueDate, string $onDate): void {
    $prefix = req_setting('xero.invoice_prefix', $onDate); $tax = req_setting('xero.tax_type', $onDate);
    $d = fn($x) => date('d/m/Y', strtotime($x));
    $total = fn($inv) => array_sum(array_map(fn($l) => round($l['qty'] * $l['unit'], 2), $inv['lines']));
    usort($invoices, fn($a, $b) => ($total($a) < 0) <=> ($total($b) < 0));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fputcsv($out, XERO_COLUMNS);
    $no = $firstNo;
    foreach ($invoices as $inv) {
        if (!$inv['lines']) continue;
        $neg = $total($inv) < 0;
        foreach ($inv['lines'] as $l) {
            $row = array_fill_keys(XERO_COLUMNS, '');
            $row['*ContactName'] = $inv['contact']; $row['*InvoiceNumber'] = $prefix . $no;
            $row['Reference'] = ($neg ? 'CREDIT NOTE – ' : '') . $inv['reference'];
            $row['*InvoiceDate'] = $d($invDate); $row['*DueDate'] = $d($dueDate);
            $row['InventoryItemCode'] = $l['item'] ?? ''; $row['*Description'] = $l['desc'];
            $row['*Quantity'] = (string)$l['qty']; $row['*UnitAmount'] = (string)$l['unit'];
            $row['*AccountCode'] = $l['account']; $row['*TaxType'] = $tax; $row['Currency'] = 'AUD';
            fputcsv($out, array_values($row));
        }
        $no++;
    }
    exit;
}
