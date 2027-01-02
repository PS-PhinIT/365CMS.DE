<?php
/**
 * Lagen für die Muster der E-Rechnung (4.6.0). Alle Namen, Nummern und Adressen sind erfunden; die IBAN ist eine bekannte Beispielnummer.
 *
 * einvCases() liefert je Lage einen Snapshot Version 2 (Aufbau: EInvoiceProfile). muster.php schreibt daraus die Dateien unter fixtures/,
 * run.php vergleicht sie Byte für Byte, abnahme.php prüft sie mit den amtlichen Regeln.
 */

declare(strict_types=1);

use CMS\Services\Payments\EInvoice\EInvoiceProfile;
use CMS\Services\Payments\InvoiceService;

/**
 * Snapshot einer Rechnung mit einer Position.
 *
 * @param array<string, array<string, mixed>|scalar> $change Felder, die vom Normalfall abweichen (eine Ebene tief zusammengeführt)
 * @return array<string, mixed>
 */
function einvSnapshot(float $net, float $tax, float $rate, array $change = []): array
{
    $gross = round($net + $tax, 2);
    $snapshot = [
        'version' => EInvoiceProfile::SNAPSHOT_VERSION,
        'type' => InvoiceService::TYPE_INVOICE,
        'number' => 'RE-2027-00042',
        'issued_at' => '2027-01-15',
        'service_period' => ['start' => '2027-01-15', 'end' => '2027-02-14'],
        'seller' => [
            'name' => 'Musterbetrieb GmbH', 'street' => 'Beispielweg 1', 'zip' => '10115', 'city' => 'Berlin', 'country' => 'Deutschland',
            'email' => 'rechnung@example.org', 'vat_id' => 'DE123456789', 'tax_number' => '12/345/67890', 'phone' => '+49 30 1234567',
            'website' => 'https://example.org', 'managing_director' => 'Erika Muster', 'register' => 'Amtsgericht Musterstadt HRB 12345',
            'bank_name' => 'Musterbank', 'iban' => 'DE02120300000000202051', 'bic' => 'BYLADEM1001', 'footer_note' => '',
            'country_code' => 'DE', 'contact_name' => 'Erika Muster',
        ],
        'customer' => [
            'name' => 'Max Beispiel', 'company' => 'Beispiel & Söhne KG', 'street' => 'Musterallee 12', 'zip' => '80331', 'city' => 'München',
            'country' => 'DE', 'email' => 'einkauf@example.com', 'vat_id' => '', 'type' => 'business', 'type_source' => 'given',
            'country_code' => 'DE', 'buyer_reference' => '04011000-12345-34',
        ],
        'items' => [[
            'description' => 'Abonnement „Pro“ – monatlich', 'quantity' => 1, 'unit_net' => $net, 'net' => $net, 'tax_rate' => $rate, 'tax' => $tax, 'unit' => 'C62',
        ]],
        'totals' => ['currency' => 'EUR', 'net' => $net, 'tax' => $tax, 'gross' => $gross, 'by_rate' => [['rate' => $rate, 'net' => $net, 'tax' => $tax]]],
        'tax_mode' => InvoiceService::TAX_STANDARD,
        'tax_note' => '',
        'small_amount' => false,
        'order' => ['id' => 7, 'order_number' => 'ORD-2027-0007', 'payment_method' => 'stripe', 'provider' => 'stripe', 'paid_at' => '2027-01-15'],
        'payment_note' => 'Der Rechnungsbetrag wurde am 15.01.2027 beglichen.',
    ];
    foreach ($change as $key => $value) {
        $snapshot[$key] = is_array($value) && !array_is_list($value) ? $value + (array) ($snapshot[$key] ?? []) : $value;
    }
    $snapshot['payment'] ??= EInvoiceProfile::payment($snapshot);

    return $snapshot;
}

/**
 * Storno, aufgebaut wie in InvoiceService::createCancellation().
 *
 * @param array<string, mixed> $source
 * @return array<string, mixed>
 */
function einvCancel(array $source): array
{
    $negate = static fn (mixed $value): float => round(-1 * (float) $value, 2);
    $items = [];
    foreach ($source['items'] as $item) {
        $items[] = ['unit_net' => $negate($item['unit_net']), 'net' => $negate($item['net']), 'tax' => $negate($item['tax'])] + $item;
    }
    $byRate = [];
    foreach ($source['totals']['by_rate'] as $rate) {
        $byRate[] = ['net' => $negate($rate['net']), 'tax' => $negate($rate['tax'])] + $rate;
    }
    $snapshot = [
        'type' => InvoiceService::TYPE_CANCELLATION,
        'number' => 'ST-2027-00003',
        'issued_at' => '2027-01-20',
        'items' => $items,
        'totals' => ['net' => $negate($source['totals']['net']), 'tax' => $negate($source['totals']['tax']), 'gross' => $negate($source['totals']['gross']), 'by_rate' => $byRate] + $source['totals'],
        'cancels' => ['id' => 1, 'number' => $source['number'], 'issued_at' => $source['issued_at']],
        'reason' => 'Bestellung widerrufen',
        'payment_note' => '',
    ] + $source;
    if (isset($source['payment'])) {
        $snapshot['payment'] = EInvoiceProfile::payment($snapshot);
    }

    return $snapshot;
}

/** @return array<string, array<string, mixed>> Name der Musterdatei => Snapshot */
function einvCases(): array
{
    $smallBusiness = ['tax_mode' => InvoiceService::TAX_SMALL_BUSINESS];
    $austria = ['company' => 'Beispiel Handel GmbH', 'street' => 'Musterring 3', 'zip' => '1010', 'city' => 'Wien', 'country' => 'AT', 'country_code' => 'AT'];
    $order = static fn (string $method): array => ['payment_method' => $method, 'provider' => $method === 'invoice' ? '' : ($method === 'paypal' ? 'mollie' : $method)];
    $discount = static function (float $regular, float $discount, float $tax, float $rate, array $change = []): array {
        $snapshot = einvSnapshot(round($regular - $discount, 2), $tax, $rate, $change);
        $snapshot['items'][0] += ['regular_net' => $regular, 'discount' => $discount, 'discount_label' => 'Gutschein WILLKOMMEN'];

        return $snapshot;
    };

    $cases = [
        // 9,99 Euro brutto: 8,39 und 1,60, rechnerisch wären es 1,59.
        'brutto-19' => einvSnapshot(8.39, 1.60, 19.0),
        'netto-19' => einvSnapshot(100.0, 19.0, 19.0),
        'brutto-7' => einvSnapshot(45.79, 3.21, 7.0),
        'netto-7' => einvSnapshot(100.0, 7.0, 7.0),
        'zahlung-rechnung-iban' => einvSnapshot(100.0, 19.0, 19.0, ['order' => $order('invoice')]),
        'zahlung-rechnung-ohne-iban' => einvSnapshot(100.0, 19.0, 19.0, ['order' => $order('invoice'), 'seller' => ['iban' => '', 'bic' => '', 'bank_name' => '']]),
        'zahlung-mollie' => einvSnapshot(100.0, 19.0, 19.0, ['order' => $order('mollie')]),
        'zahlung-paypal' => einvSnapshot(100.0, 19.0, 19.0, ['order' => $order('paypal')]),
        'kleinunternehmer-steuernummer' => einvSnapshot(49.0, 0.0, 0.0, $smallBusiness + ['seller' => ['vat_id' => '', 'managing_director' => '', 'register' => '']]),
        'kleinunternehmer-ustid' => einvSnapshot(49.0, 0.0, 0.0, $smallBusiness + ['seller' => ['tax_number' => '']]),
        'reverse-charge-at' => einvSnapshot(200.0, 0.0, 0.0, ['tax_mode' => InvoiceService::TAX_REVERSE_CHARGE, 'customer' => $austria + ['vat_id' => 'ATU12345678']]),
        'befreit-0' => einvSnapshot(80.0, 0.0, 0.0, ['tax_note' => 'Steuerfrei nach § 4 Nr. 21 UStG.']),
        'jahresabo-jahreswechsel' => einvSnapshot(420.0, 79.80, 19.0, ['service_period' => ['start' => '2026-07-01', 'end' => '2027-06-30']]),
        'einmalig' => einvSnapshot(420.0, 79.80, 19.0, ['service_period' => ['start' => '2027-01-15', 'end' => '2027-01-15']]),
        'privatperson' => einvSnapshot(8.39, 1.60, 19.0, ['customer' => ['company' => '', 'type' => 'private']]),
        'privatperson-at-19' => einvSnapshot(8.39, 1.60, 19.0, ['customer' => ['company' => '', 'type' => 'private'] + $austria]),
        'zwei-positionen' => einvSnapshot(150.0, 22.50, 19.0, [
            'items' => [
                ['description' => 'Abonnement „Pro“ – monatlich', 'quantity' => 1, 'unit_net' => 100.0, 'net' => 100.0, 'tax_rate' => 19.0, 'tax' => 19.0, 'unit' => 'C62'],
                ['description' => 'Handbuch, gedruckt', 'quantity' => 2, 'unit_net' => 25.0, 'net' => 50.0, 'tax_rate' => 7.0, 'tax' => 3.50, 'unit' => 'C62'],
            ],
            'totals' => ['by_rate' => [['rate' => 19.0, 'net' => 100.0, 'tax' => 19.0], ['rate' => 7.0, 'net' => 50.0, 'tax' => 3.50]]],
        ]),
        'sonderzeichen' => einvSnapshot(100.0, 19.0, 19.0, [
            'customer' => ['company' => "<b>Beispiel</b> & \"Söhne\" ]]> 'KG'\x07", 'street' => "Straße \x00<!-- 1 -->"],
            'items' => [['description' => mb_str_pad('Abonnement <Pro> & „Plus“ ', 300, 'Lange Beschreibung '), 'quantity' => 1, 'unit_net' => 100.0, 'net' => 100.0, 'tax_rate' => 19.0, 'tax' => 19.0, 'unit' => 'C62']],
        ]),
        'schriften' => einvSnapshot(100.0, 19.0, 19.0, ['customer' => ['company' => 'Παράδειγμα Пример Şükrü Łódź', 'name' => '王小明 🎉', 'city' => 'Αθήνα']]),
        'fusszeile' => einvSnapshot(100.0, 19.0, 19.0, ['seller' => ['footer_note' => 'Vielen Dank für Ihre Bestellung.']]),
        // Nachlass an der Position, im Betrieb erst ab 4.6.3 gefüllt (T460-85).
        'rabatt-19' => $discount(100.0, 20.0, 15.20, 19.0),
        'rabatt-kleinunternehmer' => $discount(49.0, 9.80, 0.0, 0.0, $smallBusiness),
    ];

    foreach (['brutto-19', 'brutto-7', 'zahlung-rechnung-iban', 'kleinunternehmer-steuernummer', 'reverse-charge-at', 'befreit-0', 'zwei-positionen', 'rabatt-19', 'rabatt-kleinunternehmer'] as $name) {
        $cases['storno-' . $name] = einvCancel($cases[$name]);
    }
    // Storno zu einer Rechnung aus 4.5.4: Snapshot Version 1 ohne Ländercode, Einheit und Zahlungsblock.
    $old = $cases['brutto-19'];
    unset($old['payment'], $old['items'][0]['unit'], $old['customer']['country_code'], $old['customer']['type'], $old['customer']['type_source']);
    $cases['storno-alte-rechnung'] = einvCancel(['version' => 1] + $old);

    return $cases;
}

/**
 * Gegenproben: je Datei ein gültiges Muster, eine Textersetzung darin und die Regel, die anschlagen muss. `schema` heißt: schon das
 * CII-Schema lehnt ab.
 *
 * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}> Name => [Format, Muster, Suchmuster, Ersatz, Regel]
 */
function einvCounterSamples(): array
{
    $x = EInvoiceProfile::XRECHNUNG;
    $z = EInvoiceProfile::ZUGFERD;

    return [
        'ohne-rechnungsnummer' => [$z, 'brutto-19', '~(<rsm:ExchangedDocument>\s*)<ram:ID>[^<]+</ram:ID>\s*~', '$1', 'schema'],
        'falsche-reihenfolge' => [$z, 'brutto-19', '~(<ram:TypeCode>380</ram:TypeCode>)(\s*)(<ram:IssueDateTime>.*?</ram:IssueDateTime>)~s', '$3$2$1', 'schema'],
        'unbekanntes-element' => [$z, 'brutto-19', '~<ram:TypeCode>380</ram:TypeCode>~', '$0<ram:Anlage>x</ram:Anlage>', 'schema'],
        'land-als-text' => [$z, 'brutto-19', '~<ram:CountryID>DE<~', '<ram:CountryID>Deutschland<', 'BR-CL-14'],
        'falsche-steuer' => [$z, 'brutto-19', '~<ram:CalculatedAmount>1.60<~', '<ram:CalculatedAmount>3.00<', 'BR-CO-17'],
        'falsche-summe' => [$z, 'brutto-19', '~<ram:GrandTotalAmount>9.99<~', '<ram:GrandTotalAmount>10.99<', 'BR-CO-15'],
        'falscher-zahlbetrag' => [$z, 'brutto-19', '~<ram:DuePayableAmount>0.00<~', '<ram:DuePayableAmount>9.99<', 'BR-CO-16'],
        'positionen-passen-nicht' => [$z, 'zwei-positionen', '~(<ram:SpecifiedTradeSettlementLineMonetarySummation>\s*<ram:LineTotalAmount>)50.00<~', '${1}60.00<', 'BR-CO-10'],
        'negativer-preis' => [$z, 'storno-brutto-19', '~<ram:ChargeAmount>8.39<~', '<ram:ChargeAmount>-8.39<', 'BR-27'],
        'kleinunternehmer-ohne-kennung' => [$z, 'kleinunternehmer-steuernummer', '~<ram:ID>12/345/67890</ram:ID>\s*~', '', 'BR-CO-26'],
        'befreit-ohne-grund' => [$z, 'befreit-0', '~<ram:ExemptionReason>.*?</ram:ExemptionReason>\s*~', '', 'BR-E-10'],
        'reverse-charge-ohne-ustid-kunde' => [$z, 'reverse-charge-at', '~<ram:SpecifiedTaxRegistration>\s*<ram:ID schemeID="VA">ATU12345678</ram:ID>\s*</ram:SpecifiedTaxRegistration>\s*~', '', 'BR-AE-02'],
        'reverse-charge-ohne-kennung-absender' => [$z, 'reverse-charge-at', '~<ram:SpecifiedTaxRegistration>\s*<ram:ID schemeID="(?:FC|VA)">(?:12/|DE)[^<]+</ram:ID>\s*</ram:SpecifiedTaxRegistration>\s*~', '', 'BR-AE-02'],
        'reverse-charge-mit-steuer' => [$z, 'reverse-charge-at', '~<ram:CalculatedAmount>0.00<~', '<ram:CalculatedAmount>38.00<', 'BR-AE-09'],
        'ueberweisung-ohne-iban' => [$z, 'zahlung-rechnung-iban', '~<ram:PayeePartyCreditorFinancialAccount>.*?</ram:PayeePartyCreditorFinancialAccount>\s*~s', '', 'CII-SR-470'],
        'zeitraum-verkehrt' => [$z, 'jahresabo-jahreswechsel', '~20270630~', '20260630', 'BR-29'],
        'xrechnung-ohne-referenz' => [$x, 'brutto-19', '~<ram:BuyerReference>.*?</ram:BuyerReference>\s*~', '', 'BR-DE-15'],
        'xrechnung-ohne-ansprechpartner' => [$x, 'brutto-19', '~<ram:DefinedTradeContact>\s*<ram:PersonName>Erika.*?</ram:DefinedTradeContact>\s*~s', '', 'BR-DE-2'],
        'xrechnung-ohne-telefon' => [$x, 'brutto-19', '~<ram:TelephoneUniversalCommunication>.*?</ram:TelephoneUniversalCommunication>\s*~s', '', 'BR-DE-6'],
        'xrechnung-ohne-mail-kunde' => [$x, 'brutto-19', '~<ram:URIUniversalCommunication>\s*<ram:URIID schemeID="EM">einkauf.*?</ram:URIUniversalCommunication>\s*~s', '', 'PEPPOL-EN16931-R010'],
        'xrechnung-ueberweisung-ohne-iban' => [$x, 'zahlung-rechnung-iban', '~<ram:PayeePartyCreditorFinancialAccount>.*?</ram:PayeePartyCreditorFinancialAccount>\s*~s', '', 'BR-DE-23-a'],
        'xrechnung-falsche-iban' => [$x, 'zahlung-rechnung-iban', '~DE02120300000000202051~', 'DE03120300000000202051', 'BR-DE-19'],
        'xrechnung-leeres-element' => [$x, 'brutto-19', '~<ram:Description>Der Rechnungsbetrag.*?</ram:Description>~', '<ram:Description/>', 'PEPPOL-EN16931-R008'],
        'xrechnung-storno-ohne-verweis' => [$x, 'storno-brutto-19', '~<ram:InvoiceReferencedDocument>.*?</ram:InvoiceReferencedDocument>\s*~s', '', 'BR-DE-26'],
        'xrechnung-falscher-rabatt' => [$x, 'rabatt-19', '~<ram:ActualAmount>20.00<~', '<ram:ActualAmount>25.00<', 'PEPPOL-EN16931-R046'],
    ];
}

/** XML einer Gegenprobe; ein Suchmuster ohne Treffer ist ein Fehler im Muster. */
function einvCounterSample(string $name): string
{
    [$format, $case, $pattern, $replacement] = einvCounterSamples()[$name];
    $xml = (string) preg_replace($pattern, $replacement, \CMS\Services\Payments\EInvoice\CiiBuilder::build(einvCases()[$case], $format), -1, $count);
    if ($count < 1) {
        throw new \LogicException('Gegenprobe ohne Wirkung: ' . $name);
    }

    return $xml;
}
