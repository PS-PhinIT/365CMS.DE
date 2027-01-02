<?php
/**
 * Stand 4.5.4 als Vergleich (T460-03): Snapshot, HTML des PDF und Mail fester Bestellungen bei ausgeschalteter E-Rechnung.
 * `baseline-4.5.4.json` entstand mit dem InvoiceService der Version 4.5.4 aus genau dieser Funktion. Die Datei wird nicht neu erzeugt:
 * Weicht ein Wert ab, hat sich die einfache Rechnung geändert.
 */

declare(strict_types=1);

use CMS\Services\Payments\InvoiceService as I;

/** @return array<string, array{snapshot: string, html: string, mail: array<string, string>}> */
function invBaseline(): array
{
    $bank = ['bank_name' => 'Musterbank', 'iban' => 'DE02120300000000202051', 'bic' => 'BYLADEM1001', 'footer_note' => 'Vielen Dank.'];
    $contact = ['contact_data' => '{"customer_type":"business","buyer_reference":"R-1","einvoice_format":"xrechnung"}'];
    $cases = [
        'geschaeftskunde' => [INV_SELLER + $bank, $contact, []],
        'privatperson' => [INV_SELLER, ['company' => '', 'amount' => 8.39, 'tax_amount' => 1.60, 'total_amount' => 9.99, 'billing_cycle' => 'yearly'], []],
        'rechnungskauf' => [INV_SELLER + $bank, ['payment_method' => 'invoice', 'provider' => '', 'billing_cycle' => 'lifetime'], []],
        'kleinunternehmer' => [['tax_mode' => I::TAX_SMALL_BUSINESS] + INV_SELLER, ['amount' => 49, 'tax_amount' => 0, 'total_amount' => 49], []],
        'reverse-charge' => [INV_SELLER, ['country' => 'AT', 'amount' => 200, 'tax_amount' => 0, 'total_amount' => 200], ['customer_vat_id' => 'ATU12345678']],
        'befreit' => [['exempt_note' => 'Steuerfrei nach § 4 Nr. 21 UStG.'] + INV_SELLER, ['amount' => 80, 'tax_amount' => 0, 'total_amount' => 80], []],
        'kleinbetrag-ohne-adresse' => [INV_SELLER, ['company' => '', 'street' => '', 'zip' => '', 'city' => '', 'amount' => 10, 'tax_amount' => 1.9, 'total_amount' => 11.9], []],
    ];
    $result = [];
    foreach ($cases as $name => [$settings, $order, $options]) {
        $f = invFixture($settings);
        $invoice = $f['service']->createForOrder(invOrder($f['db'], $order + ['order_number' => 'ORD-454']), $options)['invoice'] ?? [];
        $f['service']->createCancellation((int) ($invoice['id'] ?? 0), 'Bestellung widerrufen');
        foreach ($f['db']->get_results('SELECT snapshot_json FROM cms_invoices ORDER BY id') as $i => $row) {
            $mail = (array) $f['mails'][$i];
            unset($mail['path']);
            $result[$name . ($i === 1 ? '-storno' : '')] = ['snapshot' => (string) $row->snapshot_json, 'html' => (string) $f['html'][$i], 'mail' => $mail];
        }
    }

    return $result;
}
