<?php
/**
 * E-Rechnung im Ablauf der Rechnung (4.6.0), Teil der Gruppe `invoices` (Aufruf über run.php): ausgeschaltet wie 4.5.4, Format, Ablage,
 * Abruf, Mail, Storno, Neuausstellung, Erstattung, Alarm, Fehler an jeder Stelle und gleichzeitige Vergaben.
 *
 * Die Abläufe laufen auf SQLite, mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER zusätzlich auf MariaDB oder MySQL.
 */

declare(strict_types=1);

require __DIR__ . '/baseline.php';

use CMS\Database;
use CMS\Hooks;
use CMS\SchemaManager;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;
use CMS\Services\FeatureHooks\InvoiceHooks;
use CMS\Services\Payments\EInvoice\EInvoiceProfile;
use CMS\Services\Payments\InvoiceAlerts;
use CMS\Services\Payments\InvoiceService as I;

const INV_ZF = EInvoiceProfile::ZUGFERD;
const INV_XR = EInvoiceProfile::XRECHNUNG;
/** Absender mit allen Angaben, die auch die XRechnung verlangt. */
const INV_ESELLER = ['einvoice_mode' => 'business', 'einvoice_allow_xrechnung' => '1', 'sender_contact' => 'Mia Muster', 'sender_phone' => '+49 761 123456'] + INV_SELLER;

/** @return array<string, mixed> Bestellung eines Kunden in Österreich */
function invAustria(array $values = []): array
{
    return $values + ['country' => 'AT', 'city' => 'Wien', 'zip' => '1010'];
}

/** Wert der Spalte contact_data. */
function invContact(array $values): array
{
    return ['contact_data' => (string) json_encode($values)];
}

/** @return list<string> Dateien der Rechnungen, nur die Endungen zählen */
function invFiles(array $f): array
{
    $files = array_map(static fn (string $file): string => pathinfo($file, PATHINFO_EXTENSION), glob($f['dir'] . '/invoices/*/*') ?: []);
    sort($files);

    return $files;
}

/** Erster Treffer im XML ohne Rücksicht auf Namensräume, null ohne Treffer. */
function invXml(string $xml, string ...$path): ?string
{
    $dom = new DOMDocument();
    if (!@$dom->loadXML($xml, LIBXML_NONET)) {
        return null;
    }

    return (new DOMXPath($dom))->query('/' . implode('', array_map(static fn (string $name): string => '/*[local-name() = "' . $name . '"]', ['CrossIndustryInvoice', ...$path])))->item(0)?->textContent;
}

/** @return list<string> eingebettete XML-Dateien eines PDF; die Länge im Kopf zählt, denn gepackte Daten können auf einen Zeilenumbruch enden */
function invEmbedded(string $pdf): array
{
    $files = [];
    preg_match_all('#/Length (\d+)[^\n]*(?:\n[^\n]{0,200}){0,8}?\nstream\r?\n#', $pdf, $heads, PREG_OFFSET_CAPTURE);
    foreach ($heads[0] as $i => [$head, $at]) {
        $raw = substr($pdf, $at + strlen($head), (int) $heads[1][$i][0]);
        $text = str_starts_with($raw, '<?xml') ? $raw : (string) @gzuncompress($raw);
        if (str_contains($text, 'CrossIndustryInvoice>')) {
            $files[] = $text;
        }
    }

    return $files;
}

/** Gültig nach dem CII-Schema? */
function invXmlValid(string $xml): bool
{
    $previous = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $valid = $dom->loadXML($xml, LIBXML_NONET) && $dom->schemaValidate(dirname(__DIR__) . '/einvoice/schema/d16b/data/standard/CrossIndustryInvoice_100pD16B.xsd');
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    return $valid;
}

T::run('T460-03: ausgeschaltet sind Snapshot, PDF und Mail Byte für Byte wie in 4.5.4', static function (): void {
    $old = json_decode((string) file_get_contents(__DIR__ . '/baseline-4.5.4.json'), true);
    $new = invBaseline();
    T::same([14, array_keys($old)], [count($old), array_keys($new)], 'sieben Lagen, je Rechnung und Storno');
    foreach ($old as $name => $expected) {
        foreach ($expected as $part => $value) {
            T::same($value, $new[$name][$part] ?? null, $name . ': ' . $part);
        }
    }
    $f = invFixture();
    $invoice = $f['service']->createForOrder(invOrder($f['db'], invContact(['customer_type' => 'business', 'einvoice_format' => 'xrechnung', 'buyer_reference' => 'R-1'])), ['einvoice' => 'pdf'])['invoice'];
    T::same([1, '', '', '', ['pdf'], 0], [$invoice['snapshot']['version'], $invoice['einvoice_format'], $invoice['xml_path'], $invoice['einvoice_text'], invFiles($f), count($f['audit'])], 'auch mit der Auswahl „einfaches PDF“: kein XML, kein Protokolleintrag');
});

$invFlows = static function (string $server, Closure $database): void {
    T::run($server . ': ZUGFeRD und XRechnung entstehen mit Nummer, Ablage, Prüfsumme und Abruf', static function () use ($database): void {
        $f = invFixture(INV_ESELLER, [], $database());
        $s = $f['service'];
        $zugferd = $s->createForOrder(invOrder($f['db']))['invoice'] ?? [];
        $file = $s->xmlDownloadFor((int) $zugferd['id'], 7, false);
        $xml = (string) file_get_contents((string) ($file['path'] ?? ''));
        T::same(['RE-2026-00001', INV_ZF, EInvoiceProfile::version(INV_ZF), 'business', 'ZUGFeRD, weil Geschäftskunde in Deutschland'], [$zugferd['invoice_number'], $zugferd['einvoice_format'], $zugferd['einvoice_version'], $zugferd['einvoice_reason'], $zugferd['einvoice_text']], 'Geschäftskunde: ZUGFeRD mit Grund');
        T::same([hash('sha256', $xml), str_replace('.pdf', '.xml', $zugferd['pdf_path']), 'RE-2026-00001.xml'], [$zugferd['xml_sha256'], $zugferd['xml_path'], $file['filename'] ?? null], 'XML neben dem PDF, mit Prüfsumme');
        T::same([true, 'RE-2026-00001', '119.00'], [invXmlValid($xml), invXml($xml, 'ExchangedDocument', 'ID'), invXml($xml, 'SupplyChainTradeTransaction', 'ApplicableHeaderTradeSettlement', 'SpecifiedTradeSettlementHeaderMonetarySummation', 'GrandTotalAmount')], 'gültiges XML mit Nummer und Betrag');
        T::check(str_contains((string) file_get_contents((string) $s->downloadFor((int) $zugferd['id'], 7, false)['path']), $xml), 'das PDF trägt dieselben Bytes');
        $snapshot = $zugferd['snapshot'];
        T::same([2, 'business', 'derived', 'DE', 'DE', 'Mia Muster', 'C62', false], [$snapshot['version'], $snapshot['customer']['type'], $snapshot['customer']['type_source'], $snapshot['customer']['country_code'], $snapshot['seller']['country_code'],
            $snapshot['seller']['contact_name'], $snapshot['items'][0]['unit'], str_contains((string) $f['html'][0], 'Maßgeblich')], 'Snapshot Version 2, Kundentyp aus der Firma abgeleitet');
        T::check(str_contains(invText((string) $f['html'][0]), 'Ansprechpartner: Mia Muster'), 'Ansprechpartner auch im PDF');

        $xrechnung = $s->createForOrder(invOrder($f['db'], invContact(['customer_type' => 'business', 'einvoice_format' => 'xrechnung', 'buyer_reference' => '04011000-12345-34'])))['invoice'] ?? [];
        $xml = (string) file_get_contents((string) ($s->xmlDownloadFor((int) $xrechnung['id'], 7, false)['path'] ?? ''));
        T::same([INV_XR, 'customer_wish', 'given', '04011000-12345-34', true], [$xrechnung['einvoice_format'], $xrechnung['einvoice_reason'], $xrechnung['snapshot']['customer']['type_source'], invXml($xml, 'SupplyChainTradeTransaction', 'ApplicableHeaderTradeAgreement', 'BuyerReference'), invXmlValid($xml)], 'XRechnung auf Wunsch mit Referenz');
        $text = invText((string) $f['html'][1]);
        T::check(str_contains($text, 'Ansicht zur elektronischen Rechnung RE-2026-00002. Maßgeblich ist die XML-Datei.') && str_contains($text, 'Ihre Referenz: 04011000-12345-34'), 'das PDF ist nur die Ansicht');
        T::check(!str_contains((string) file_get_contents((string) $s->downloadFor((int) $xrechnung['id'], 7, false)['path']), '<rsm:'), 'ohne eingebettetes XML');

        $private = $s->createForOrder(invOrder($f['db'], ['company' => '']))['invoice'] ?? [];
        T::same(['', 'PDF, weil Privatperson', 2, '', null], [$private['einvoice_format'], $private['einvoice_text'], $private['snapshot']['version'], $private['xml_path'], $s->xmlDownloadFor((int) $private['id'], 7, false)], 'Privatperson: einfaches PDF mit Grund, kein XML');
        T::same([['pdf', 'pdf', 'pdf', 'xml', 'xml'], [1, 1, 1, 3]], [invFiles($f), array_map(static fn (string $format): int => $s->countInvoices($format === '' ? [] : ['einvoice' => $format]), [INV_ZF, INV_XR, 'pdf', ''])], 'Filter nach Format');
        T::same([[INV_XR], 3], [array_column($s->listInvoices(['einvoice' => INV_XR]), 'einvoice_format'), $s->countInvoices(['einvoice' => 'docx'])], 'Liste gefiltert, unbekanntes Format ohne Wirkung');
    });

    T::run($server . ': T460-21, T460-33, T460-34, T460-83: fehlende Angaben verbrauchen keine Nummer', static function () use ($database): void {
        $f = invFixture(['einvoice_mode' => 'all'] + INV_ESELLER, [], $database());
        $s = $f['service'];
        $format = static fn (array $result): string => !empty($result['success']) ? ($result['invoice']['einvoice_format'] ?: 'pdf') : implode(', ', $result['missing'] ?? [$result['error'] ?? '?']);
        $noAddress = ['street' => '', 'zip' => '', 'city' => '', 'company' => ''];
        $big = ['amount' => 210.09, 'tax_amount' => 39.92, 'total_amount' => 250.01];
        $limit = ['amount' => 210.08, 'tax_amount' => 39.92, 'total_amount' => 250.00];
        T::same([INV_ZF, 'pdf', INV_ZF], [$format($s->createForOrder(invOrder($f['db'], $limit))), $format($s->createForOrder(invOrder($f['db'], $noAddress + $limit))), $format($s->createForOrder(invOrder($f['db'], $big)))], '250,00 Euro mit und ohne Adresse, 250,01 Euro mit Adresse');
        $numbers = (int) $f['db']->get_var('SELECT next_number FROM cms_invoice_sequences');
        $files = invFiles($f);
        $failed = [
            '250,01 Euro ohne Adresse' => [invOrder($f['db'], $noAddress + $big), 'PLZ'],
            'Ausland mit USt-IdNr. und 19 %' => [invOrder($f['db'], invAustria(invContact(['vat_id' => 'ATU12345678']))), 'Steuer prüfen'],
            '0 % ohne Hinweis' => [invOrder($f['db'], ['amount' => 100, 'tax_amount' => 0, 'total_amount' => 100]), 'Hinweis auf die Steuerbefreiung'],
            'unbekanntes Land' => [invOrder($f['db'], ['country' => 'Atlantis']), 'Land'],
            'XRechnung ohne Referenz' => [invOrder($f['db'], invContact(['customer_type' => 'business', 'einvoice_format' => 'xrechnung'])), 'Referenz'],
        ];
        foreach ($failed as $name => [$order, $needle]) {
            $result = $s->createForOrder($order);
            T::check(empty($result['success']) && ($result['missing'] ?? []) !== [] && str_contains(implode(', ', $result['missing']), $needle), $name . ': keine Rechnung, Angabe genannt', json_encode($result, JSON_UNESCAPED_UNICODE));
        }
        T::same([$numbers, $files, count($f['html'])], [(int) $f['db']->get_var('SELECT next_number FROM cms_invoice_sequences'), invFiles($f), 3], 'kein Zähler, keine Datei, kein PDF');
        $open = array_column($s->ordersWithoutInvoice(), null, 'id');
        foreach ($failed as $name => [$order, $needle]) {
            T::check(str_contains(implode(', ', $open[$order]['missing'] ?? []), $needle), $name . ': steht mit der Angabe in der Liste', json_encode($open[$order] ?? null, JSON_UNESCAPED_UNICODE));
        }
        $f['settings']['vat_id'] = '';
        $reverse = ['amount' => 100, 'tax_amount' => 0, 'total_amount' => 100];
        T::check(str_contains($format($s->createForOrder(invOrder($f['db'], invAustria($reverse)), ['customer_vat_id' => 'ATU12345678'])), 'USt-IdNr.'), 'Reverse Charge ohne eigene USt-IdNr.: keine Nummer');
        $f['settings']['vat_id'] = 'DE123456789';
        T::same([INV_ZF, $numbers + 1], [$format($s->createForOrder(invOrder($f['db'], invAustria($reverse)), ['customer_vat_id' => 'ATU12345678'])), (int) $f['db']->get_var('SELECT next_number FROM cms_invoice_sequences')], 'mit eigener USt-IdNr. die nächste Nummer, ohne Lücke');
        $f['settings']['exempt_note'] = 'Steuerfrei nach § 4 Nr. 21 UStG.';
        $exempt = $s->createForOrder($failed['0 % ohne Hinweis'][0])['invoice'] ?? [];
        T::same(['E', INV_ZF], [invXml((string) file_get_contents($f['dir'] . '/invoices/' . $exempt['xml_path']), 'SupplyChainTradeTransaction', 'ApplicableHeaderTradeSettlement', 'ApplicableTradeTax', 'CategoryCode'), $exempt['einvoice_format']], '0 % mit Hinweis: Kategorie E');

        $f['settings']['einvoice_mode'] = 'business';
        $abroad = $s->createForOrder($failed['Ausland mit USt-IdNr. und 19 %'][0])['invoice'] ?? [];
        T::same(['', 'PDF, weil Kunde in Österreich mit USt-IdNr., aber mit Umsatzsteuer. Prüfe die Steuer.'], [$abroad['einvoice_format'], $abroad['einvoice_text']], '„Geschäftskunden“: PDF mit Hinweis');
        $f['settings']['einvoice_mode'] = 'off';
        T::same([[], ''], [array_values(array_filter(array_column($s->ordersWithoutInvoice(), 'missing'))), implode('', array_column($s->ordersWithoutInvoice(), 'format_text'))], 'ausgeschaltet nennt die Liste nichts');
    });

    T::run($server . ': Auswahl und Angaben der Verwaltung gelten nur für diese Rechnung', static function () use ($database): void {
        $f = invFixture(INV_ESELLER, [], $database());
        $s = $f['service'];
        $plain = $s->createForOrder(invOrder($f['db']), ['einvoice' => 'pdf', 'created_by' => 5])['invoice'] ?? [];
        T::same(['', 'PDF, von der Verwaltung gewählt'], [$plain['einvoice_format'], $plain['einvoice_text']], 'einfaches PDF nur ausdrücklich');
        T::same([['invoices.plain_pdf', $plain['id'], ['invoice' => 'RE-2026-00001', 'order_id' => $plain['order_id'], 'user_id' => 5]]], $f['audit']->getArrayCopy(), 'steht im Audit-Protokoll, ohne Kundendaten');
        $s->createForOrder(invOrder($f['db'], ['company' => '']), ['einvoice' => 'pdf']);
        T::same(1, count($f['audit']), 'kein Eintrag, wenn ohnehin ein PDF entsteht');
        $order = invOrder($f['db'], ['company' => '', 'country' => 'AT']);
        $before = (array) $f['db']->get_row('SELECT * FROM cms_orders WHERE id = ?', [$order]);
        $customer = ['type' => 'business', 'company' => ' <b>Neue</b> GmbH ', 'country' => 'DE', 'zip' => '20095', 'city' => 'Hamburg', 'buyer_reference' => 'PO 4711', 'vat_id' => 'de 123 456 789', 'unbekannt' => 'x'];
        $preview = $s->previewForOrder($order, ['customer' => $customer]);
        T::same(['', INV_ZF, 'ZUGFeRD, weil Geschäftskunde in Deutschland', false, [], [], ''], [$preview['error'], $preview['format'], $preview['text'], $preview['blocked'], $preview['missing'], $preview['problems'], $preview['snapshot']['number']], 'Vorschau nennt Format und Grund');
        T::same(2, $s->countInvoices(), 'und vergibt nichts');
        $changed = $s->createForOrder($order, ['customer' => $customer])['invoice'] ?? [];
        $used = $changed['snapshot']['customer'];
        T::same(['Neue GmbH', 'Erika Mustermann', 'Hamburg', 'business', 'manual', 'PO 4711', 'DE123456789', false, INV_ZF], [$used['company'], $used['name'], $used['city'], $used['type'], $used['type_source'], $used['buyer_reference'], $used['vat_id'], isset($used['unbekannt']), $changed['einvoice_format']], 'Angaben übernommen und bereinigt');
        T::same($before, (array) $f['db']->get_row('SELECT * FROM cms_orders WHERE id = ?', [$order]), 'die Bestellung bleibt unverändert');
        T::check(str_contains((string) ($s->createForOrder(invOrder($f['db']), ['einvoice' => 'docx'])['error'] ?? ''), 'Unbekanntes Format') && $s->previewForOrder(999999)['error'] === 'Bestellung nicht gefunden.', 'unbekanntes Format, unbekannte Bestellung');
        // D46-17: Ein vorbelegtes Feld mit der Nummer aus der Bestellung ist keine Eingabe, eine andere Nummer schon.
        $f['settings']['exempt_note'] = 'Steuerfrei nach § 4 Nr. 21 UStG.';
        $exempt = invAustria(['amount' => 100, 'tax_amount' => 0, 'total_amount' => 100] + invContact(['customer_type' => 'business', 'vat_id' => 'ATU12345678']));
        $mode = static fn (string $vat): string => (string) ($s->previewForOrder(invOrder($f['db'], $exempt), ['customer' => ['vat_id' => $vat]])['snapshot']['tax_mode'] ?? '');
        T::same([I::TAX_STANDARD, I::TAX_REVERSE_CHARGE, I::TAX_STANDARD], [$mode('ATU12345678'), $mode('ATU87654321'), $mode('')], 'Befreiung bleibt, geänderte Nummer löst Reverse Charge aus');
    });

    T::run($server . ': PDF und XML nennen dasselbe Land des Absenders', static function () use ($database): void {
        $countryOf = static fn (array $f, array $invoice): ?string => invXml((string) file_get_contents($f['dir'] . '/invoices/' . $invoice['xml_path']), 'SupplyChainTradeTransaction', 'ApplicableHeaderTradeAgreement', 'SellerTradeParty', 'PostalTradeAddress', 'CountryID');
        foreach (['anderes Land gewählt' => ['AT', 'Deutschland', 'Österreich'], 'Anschrift ohne Land' => ['DE', '', 'Deutschland'], 'gleiches Land' => ['DE', 'BRD', 'BRD'], 'nichts gewählt' => ['', 'Germany', 'Germany']] as $name => [$code, $text, $shown]) {
            $f = invFixture(['sender_country_code' => $code, 'sender_country' => $text] + INV_ESELLER, [], $database());
            $invoice = $f['service']->createForOrder(invOrder($f['db'], ['country' => 'DE']))['invoice'] ?? [];
            $storno = $f['service']->createCancellation((int) $invoice['id'], 'Test')['invoice'] ?? [];
            foreach ([$invoice, $storno] as $i => $document) {
                T::same([$code ?: 'DE', $shown, true], [$countryOf($f, $document), $document['snapshot']['seller']['country'], str_contains(invText((string) $f['html'][$i]), "79098 Freiburg\n" . $shown . "\n")], $name . ($i === 1 ? ', Storno' : ''));
            }
        }
        $f = invFixture(['sender_country_code' => 'AT'] + INV_ESELLER, [], $database());
        T::same('Deutschland', $f['service']->createForOrder(invOrder($f['db'], ['company' => '']))['invoice']['snapshot']['seller']['country'] ?? null, 'einfaches PDF: Land wie eingetragen');
    });

    T::run($server . ': T460-70 Abruf des XML mit denselben Prüfungen wie beim PDF', static function () use ($database): void {
        $f = invFixture(INV_ESELLER, [], $database());
        $s = $f['service'];
        $mine = (int) $s->createForOrder(invOrder($f['db'], ['user_id' => 7]))['invoice']['id'];
        $other = $s->createForOrder(invOrder($f['db'], ['user_id' => 8]))['invoice'];
        $may = static fn (int $id, int $user, bool $all): array => [$s->downloadFor($id, $user, $all) !== null, $s->xmlDownloadFor($id, $user, $all) !== null];
        T::same([[true, true], [false, false], [false, false], [false, false], [true, true]], [$may($mine, 7, false), $may((int) $other['id'], 7, false), $may($mine, 0, false), $may(999, 7, true), $may((int) $other['id'], 1, true)], 'eigene, fremde, ohne Konto, unbekannte, mit invoices.view');
        $s->restrictForUser(7);
        T::same([[false, false], [true, true]], [$may($mine, 7, false), $may($mine, 1, true)], 'gesperrt: nur noch mit invoices.view');
        $export = $s->exportForPrivacy(7, '');
        T::same([INV_ZF, false, false, false], [$export[0]['einvoice_format'], isset($export[0]['xml_path']), isset($export[0]['pdf_path']), str_contains((string) json_encode($export), '.xml')], 'Auskunft mit Format, ohne Pfad');
        file_put_contents($f['dir'] . '/invoices/' . $other['xml_path'], ' ', FILE_APPEND);
        T::same([true, false], $may((int) $other['id'], 8, false), 'verändertes XML: kein Abruf, das PDF schon');
        foreach (['../../../etc/passwd', '2026/../../db.xml', '/etc/x.xml', '2026/fehlt.xml', $other['pdf_path'], $other['xml_path'] . "\n"] as $path) {
            $f['db']->execute('UPDATE cms_invoices SET xml_path = ? WHERE id = ?', [$path, $mine]);
            T::same(null, $s->xmlDownloadFor($mine, 1, true), 'Pfad abgelehnt: ' . trim($path));
        }
    });

    T::run($server . ': T460-71 Mail mit genau einem Anhang und Angabe des Formats', static function () use ($database): void {
        $f = invFixture(INV_ESELLER, [], $database());
        $s = $f['service'];
        $zugferd = $s->createForOrder(invOrder($f['db']))['invoice'];
        $xrechnung = $s->createForOrder(invOrder($f['db'], invContact(['einvoice_format' => 'xrechnung', 'buyer_reference' => 'R-1'])))['invoice'];
        $s->createForOrder(invOrder($f['db'], ['company' => '']));
        $s->resendMail((int) $xrechnung['id']);
        T::same(['RE-2026-00001.pdf', 'RE-2026-00002.xml', 'RE-2026-00003.pdf', 'RE-2026-00002.xml'], array_column($f['mails']->getArrayCopy(), 'name'), 'ZUGFeRD als PDF, XRechnung als XML, erneut dieselbe Datei');
        T::same($f['mails'][1]['path'], $f['mails'][3]['path'], 'aus derselben Ablage');
        T::check(str_contains($f['mails'][0]['body'], 'als E-Rechnung im Format ZUGFeRD') && str_contains($f['mails'][1]['body'], 'als E-Rechnung im Format XRechnung') && str_contains($f['mails'][1]['body'], 'PDF zur Ansicht') && str_contains($f['mails'][2]['body'], ' als PDF.</p>'), 'der Text nennt das Format');
        file_put_contents($f['dir'] . '/invoices/' . $xrechnung['xml_path'], ' ', FILE_APPEND);
        file_put_contents($f['dir'] . '/invoices/' . $zugferd['pdf_path'], ' ', FILE_APPEND);
        T::same([true, true, 4], [empty($s->resendMail((int) $xrechnung['id'])['success']), empty($s->resendMail((int) $zugferd['id'])['success']), count($f['mails'])], 'eine veränderte Datei geht nie hinaus (S460-05)');
    });

    T::run($server . ': T460-50, T460-52 Storno im Format der Rechnung', static function () use ($database): void {
        $f = invFixture(INV_ESELLER, [], $database());
        $s = $f['service'];
        $orders = [INV_ZF => invOrder($f['db']), INV_XR => invOrder($f['db'], invContact(['einvoice_format' => 'xrechnung', 'buyer_reference' => 'R-1']))];
        $ids = array_map(static fn (int $order): int => (int) $s->createForOrder($order)['invoice']['id'], $orders);
        $f['settings']['einvoice_mode'] = 'off';
        $old = (int) $s->createForOrder(invOrder($f['db']))['invoice']['id'];
        $old2 = (int) $s->createForOrder(invOrder($f['db']))['invoice']['id'];
        $manual = $s->createCancellation($ids[INV_ZF], 'Bestellung widerrufen')['invoice'] ?? [];
        $refund = $s->cancelForOrder($orders[INV_XR], 'Erstattung')['invoice'] ?? [];
        foreach ([[$manual, INV_ZF, 'RE-2026-00001'], [$refund, INV_XR, 'RE-2026-00002']] as [$storno, $format, $number]) {
            $xml = (string) file_get_contents($f['dir'] . '/invoices/' . ($storno['xml_path'] ?? ''));
            $settlement = ['SupplyChainTradeTransaction', 'ApplicableHeaderTradeSettlement'];
            T::same([$format, 'original', true, '384', $number, '-119.00'], [$storno['einvoice_format'] ?? null, $storno['einvoice_reason'] ?? null, invXmlValid($xml), invXml($xml, 'ExchangedDocument', 'TypeCode'),
                invXml($xml, ...[...$settlement, 'InvoiceReferencedDocument', 'IssuerAssignedID']), invXml($xml, ...[...$settlement, 'SpecifiedTradeSettlementHeaderMonetarySummation', 'GrandTotalAmount'])], $format . ': Format des Originals trotz ausgeschalteter E-Rechnung, Verweis, negative Summe');
        }
        T::same([['R-1', 'XRechnung, wie die stornierte Rechnung']], [[$refund['snapshot']['customer']['buyer_reference'], $refund['einvoice_text']]], 'Referenz übernommen');
        $f['settings']['einvoice_mode'] = 'all';
        $plain = $s->createCancellation($old, 'Test')['invoice'] ?? [];
        T::same(['', 1, ''], [$plain['einvoice_format'], $plain['snapshot']['version'], $plain['xml_path']], 'alte PDF-Rechnung: Storno bleibt PDF, auch bei „Alle Kunden“');
        T::check(str_contains((string) ($s->createCancellation($old2, 'Test', 0, null, INV_XR)['error'] ?? ''), 'Nur zu einem einfachen PDF ist ZUGFeRD wählbar'), 'XRechnung nicht wählbar');
        $chosen = $s->createCancellation($old2, 'Test', 0, null, INV_ZF)['invoice'] ?? [];
        T::same([INV_ZF, 'manual', true], [$chosen['einvoice_format'] ?? null, $chosen['einvoice_reason'] ?? null, invXmlValid((string) file_get_contents($f['dir'] . '/invoices/' . $chosen['xml_path']))], 'ZUGFeRD ausdrücklich gewählt');
        T::same([1, 2, 3, 4], array_map('intval', array_column($f['db']->get_results("SELECT sequence_number FROM cms_invoices WHERE type = 'cancellation' ORDER BY sequence_number"), 'sequence_number')), 'Storno-Nummern lückenlos');
    });

    T::run($server . ': T460-51 „Stornieren und neu ausstellen“', static function () use ($database): void {
        $f = invFixture(INV_ESELLER, [], $database());
        $s = $f['service'];
        $f['settings']['einvoice_mode'] = 'off';
        $order = invOrder($f['db']);
        $old = $s->createForOrder($order, ['period_end' => strtotime('2027-11-14 09:30:00')])['invoice'];
        $f['settings']['einvoice_mode'] = 'business';
        $result = $s->cancelAndReissue((int) $old['id'], 'Jetzt als E-Rechnung', ['created_by' => 5]);
        T::same([true, 'ST-2026-00001', '', 'RE-2026-00002', INV_ZF], [$result['success'], $result['cancellation']['invoice_number'] ?? null, $result['cancellation']['einvoice_format'] ?? null, $result['invoice']['invoice_number'] ?? null, $result['invoice']['einvoice_format'] ?? null], 'Storno als PDF, neue Rechnung als ZUGFeRD');
        T::same($old['snapshot']['service_period'], $result['invoice']['snapshot']['service_period'] ?? null, 'gleicher Leistungszeitraum');
        $failed = $s->cancelAndReissue((int) $result['invoice']['id'], 'Falsches Land', ['customer' => ['country' => 'Atlantis']]);
        T::check(empty($failed['success']) && ($failed['missing'] ?? []) !== [] && ($failed['cancellation']['invoice_number'] ?? '') === 'ST-2026-00002' && str_contains($failed['error'], 'Storniert mit ST-2026-00002'), 'zweiter Schritt scheitert: das Storno besteht', json_encode($failed['error'] ?? null));
        T::same([$order], array_column($s->ordersWithoutInvoice(), 'id'), 'die Bestellung steht in der Liste');
        T::same('RE-2026-00003', $s->createForOrder($order)['invoice']['invoice_number'] ?? null, 'danach die nächste Nummer ohne Lücke');
        $active = (int) $f['db']->get_var('SELECT MAX(id) FROM cms_invoices');
        $count = $s->countInvoices();
        $f['db']->execute("UPDATE cms_orders SET status = 'refunded' WHERE id = ?", [$order]);
        T::same([true, true, true, true, $count], [str_contains($s->cancelAndReissue($active)['error'], 'Nichts wurde storniert'), $s->cancelAndReissue(999)['error'] === 'Rechnung nicht gefunden.', str_contains($s->cancelAndReissue((int) $old['id'])['error'], 'Nichts wurde storniert'),
            empty($s->cancelAndReissue($active, '', ['einvoice' => 'docx'])['success']), $s->countInvoices()], 'nicht bezahlt, unbekannt, schon storniert, falsches Format: nichts geschieht');
    });

    T::run($server . ': T460-60 Fehler an jeder Stelle verbrauchen keine Nummer und lassen keine Datei zurück', static function () use ($database): void {
        $f = invFixture(INV_ESELLER, [], $database());
        $s = $f['service'];
        $s->createForOrder(invOrder($f['db']));
        $state = static fn (): array => [$s->countInvoices(), (int) $f['db']->get_var('SELECT next_number FROM cms_invoice_sequences'), invFiles($f), $f['db']->getPdo()->inTransaction()];
        $good = $state();
        $order = invOrder($f['db']);
        $fail = static function (string $needle) use ($f): void {
            $f['db']->beforeExecute = static function (string $sql) use ($needle): void {
                if (str_contains($sql, $needle)) {
                    throw new RuntimeException('Testfehler');
                }
            };
        };
        $folder = $f['dir'] . '/invoices/2026';
        $planted = '';
        foreach ([
            'PDF erzeugen' => static function () use ($f): void { $f['pdf']['fail'] = true; },
            'XML schreiben' => static function () use ($f): void { rename($f['dir'] . '/invoices', $f['dir'] . '/weg'); touch($f['dir'] . '/invoices'); },
            'PDF schreiben' => static function () use ($f, &$planted): void {
                $f['pdf']['before'] = static function (string $xml) use (&$planted): void { touch($planted = substr($xml, 0, -4) . '.pdf'); };
            },
            'Zeile schreiben' => static fn () => $fail('INSERT INTO cms_invoices '),
            'Format an der Zeile' => static fn () => $fail('SET einvoice_format'),
            'Zähler' => static fn () => $fail('UPDATE cms_invoice_sequences'),
        ] as $step => $break) {
            $break();
            $result = @$s->createForOrder($order);
            $f['pdf']['fail'] = false;
            $f['pdf']['before'] = null;
            $f['db']->beforeExecute = null;
            if (is_dir($f['dir'] . '/weg')) {
                unlink($f['dir'] . '/invoices');
                rename($f['dir'] . '/weg', $f['dir'] . '/invoices');
            }
            if ($planted !== '') {
                T::check(is_file($planted) && filesize($planted) === 0, 'eine vorhandene fremde Datei bleibt unberührt');
                unlink($planted);
                $planted = '';
            }
            T::same([true, $good], [empty($result['success']), $state()], $step . ': nichts verbraucht, nichts übrig');
        }
        T::same(['RE-2026-00002', INV_ZF], [$s->createForOrder($order)['invoice']['invoice_number'] ?? null, $s->listInvoices()[0]['einvoice_format']], 'danach die nächste Nummer');
        T::check(is_dir($folder), 'Ordner unverändert');
    });
};
$invFlows('SQLite', static fn (): Database => invDatabase());
if (MariaDbTestDatabase::configured()) {
    $invServers = [];
    $invFlows('Datenbankserver', static function () use (&$invServers): Database {
        $server = MariaDbTestDatabase::create();
        $invServers[] = $server;
        invMysqlSchema($server->getPdo());

        return invDatabase(null, $server->getPdo());
    });
    foreach ($invServers as $server) {
        $server->dispose();
    }
} else {
    T::info('E-Rechnung auf MariaDB/MySQL: ' . MariaDbTestDatabase::skipNotice());
}

/** Ereignis eines Zahlungsanbieters für PaymentService::receive(). */
function invEvent(string $id, string $kind, int $order): array
{
    return ['event_id' => $id, 'type' => $kind, 'kind' => $kind, 'order_id' => $order, 'payment_ref' => 'pi_' . $order, 'checkout_id' => '', 'subscription_id' => '', 'amount_cents' => 11900, 'currency' => 'EUR', 'period_end' => null]
        + ($kind === 'refunded' ? ['reason' => 'refund'] : []);
}

T::run('T460-62, T460-52: Alarm, wenn die Automatik scheitert', static function (): void {
    if (!MariaDbTestDatabase::configured()) {
        T::info(MariaDbTestDatabase::skipNotice());

        return;
    }
    $server = MariaDbTestDatabase::create();
    $pdo = $server->getPdo();
    invMysqlSchema($pdo);
    $queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
    $pdo->exec($queries['settings']);
    $pdo->exec($queries['alert_state']);
    $f = invFixture(INV_ESELLER, [], invDatabase(null, $pdo));
    $s = $f['service'];
    I::setInstance($s);
    $inside = [];
    InvoiceAlerts::useService(static function () use ($server, $pdo, &$inside): AlertService {
        $inside[] = $pdo->inTransaction();

        return new AlertService($server, new AlertSettings($server), []);
    });
    // Nur die Aktionen der Rechnungen, wie InvoiceHooks::register() sie anmeldet; im Gruppenlauf sind sie schon aktiv.
    if (!Hooks::hasAction('cms_payment_succeeded')) {
        InvoiceHooks::register();
    }
    $payments = new \CMS\Services\Payments\PaymentService(
        $server,
        new \CMS\Services\Payments\PaymentSettings(['stripe_enabled' => '1', 'test_mode' => '0', 'stripe_secret_live' => 'sk_live_abcdefghijklmnop']),
        [],
        static fn (): int => strtotime('2026-11-15 10:00:00'),
        static fn (int $userId, int $planId, string $cycle): bool => (bool) $server->insert('user_subscriptions', ['user_id' => $userId, 'plan_id' => $planId, 'status' => 'active'])
    );
    $alerts = static fn (): array => $pdo->query('SELECT alert_key, severity, resolved_at IS NULL AS open, title, message, context_json FROM cms_alert_state ORDER BY alert_key')->fetchAll(PDO::FETCH_ASSOC);
    $open = static fn (): array => array_values(array_map(static fn (array $row): string => $row['alert_key'], array_filter($alerts(), static fn (array $row): bool => (int) $row['open'] === 1)));
    $pending = ['status' => 'pending', 'paid_at' => null, 'email' => 'geheim@kunde.example'];

    $bad = invOrder($f['db'], $pending + ['country' => 'Atlantis']);
    T::same('processed', $payments->receive('stripe', invEvent('evt_1', 'paid', $bad)), 'die Zahlung wird trotzdem verbucht');
    $row = $alerts()[0] ?? [];
    T::same([['payment.invoice_failed:' . $bad], 'warning', 0, false], [$open(), $row['severity'] ?? null, $s->countInvoices(), in_array(true, $inside, true)], 'ein Alarm nach dem Commit, kein einfaches PDF');
    T::check(str_contains($row['message'] ?? '', 'Land') && !str_contains(implode(' ', $row), 'geheim') && !str_contains(implode(' ', $row), 'Mustermann') && !str_contains(implode(' ', $row), 'Atlantis'), 'nennt die Angabe, keine Kundendaten', json_encode($row, JSON_UNESCAPED_UNICODE));
    T::same([$bad], array_column($s->ordersWithoutInvoice(), 'id'), 'die Bestellung ist sichtbar');
    T::same([true, []], [$s->createForOrder($bad, ['customer' => ['country' => 'DE']])['success'], $open()], 'nach der Korrektur entwarnt');

    $failing = invOrder($f['db'], $pending);
    $f['pdf']['fail'] = true;
    $payments->receive('stripe', invEvent('evt_2', 'paid', $failing));
    $f['pdf']['fail'] = false;
    T::check($open() === ['payment.invoice_failed:' . $failing] && !str_contains(implode(' ', $alerts()[1]), 'Dompdf'), 'Fehler beim Erzeugen: Alarm ohne technische Einzelheiten');
    $payments->receive('stripe', invEvent('evt_3', 'refunded', $failing));
    T::same([], $open(), 'Zahlung erstattet: entwarnt, es fehlt keine Rechnung mehr');

    $good = invOrder($f['db'], $pending);
    $payments->receive('stripe', invEvent('evt_4', 'paid', $good));
    T::same([INV_ZF, []], [$s->listInvoices()[0]['einvoice_format'], $open()], 'vollständige Angaben: ZUGFeRD im Webhook, kein Alarm');
    $f['pdf']['fail'] = true;
    $payments->receive('stripe', invEvent('evt_5', 'refunded', $good));
    $f['pdf']['fail'] = false;
    T::same(['payment.cancellation_failed:' . $good], $open(), 'Erstattung ohne Storno: Alarm');
    $storno = $s->cancelForOrder($good, 'Erstattung')['invoice'] ?? [];
    T::same([INV_ZF, []], [$storno['einvoice_format'] ?? null, $open()], 'Storno von Hand im Format der Rechnung, entwarnt');

    // Die Verwaltung storniert, während die Erstattung schon läuft: Deren Transaktion sieht das Storno nicht, nur den eindeutigen Schlüssel.
    $both = invOrder($f['db'], $pending);
    $payments->receive('stripe', invEvent('evt_8', 'paid', $both));
    $bothId = (int) $pdo->query('SELECT MAX(id) FROM cms_invoices')->fetchColumn();
    $second = new PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $server->databaseName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $desk = invFixture(INV_ESELLER, [], invDatabase(null, $second));
    $byDesk = [];
    $f['db']->beforeExecute = static function (string $sql) use ($f, $desk, $bothId, &$byDesk): void {
        if (str_contains($sql, 'ON DUPLICATE KEY UPDATE')) {
            $f['db']->beforeExecute = null;
            $byDesk = $desk['service']->createCancellation($bothId, 'Verwaltung');
        }
    };
    $filesBefore = invFiles($f);
    $status = $payments->receive('stripe', invEvent('evt_9', 'refunded', $both));
    $f['db']->beforeExecute = null;
    T::same([true, 'processed', 1, [], $filesBefore], [$byDesk['success'] ?? null, $status, (int) $pdo->query('SELECT COUNT(*) FROM cms_invoices WHERE cancels_invoice_id = ' . $bothId)->fetchColumn(), $open(), invFiles($f)], 'Storno der Verwaltung während der Erstattung: ein Storno, kein falscher Alarm, keine Datei übrig');

    // Rollback der Zahlung: Nummer, Datei und Alarm entfallen; die Wiederholung des Anbieters verarbeitet alles neu.
    $before = [$s->countInvoices(), invFiles($f), $s->nextNumbers()['invoice'], count($alerts())];
    $broken = invOrder($f['db'], $pending);
    $rollback = static function () use ($pdo): void { $pdo->rollBack(); };
    Hooks::addAction('cms_payment_succeeded', $rollback, 99);
    $status = $payments->receive('stripe', invEvent('evt_6', 'paid', $broken));
    Hooks::removeAction('cms_payment_succeeded', $rollback, 99);
    T::same(['error', $before], [$status, [$s->countInvoices(), invFiles($f), $s->nextNumbers()['invoice'], count($alerts())]], 'Zahlung zurückgerollt: keine Nummer, keine Datei, kein Alarm');
    T::same(['processed', $before[2]], [$payments->receive('stripe', invEvent('evt_6', 'paid', $broken)), $s->listInvoices()[0]['invoice_number']], 'Wiederholung: die nächste Nummer, ohne Lücke');

    $f['settings']['einvoice_mode'] = 'off';
    $payments->receive('stripe', invEvent('evt_7', 'paid', invOrder($f['db'], $pending + ['street' => ''])));
    T::same([], $open(), 'ausgeschaltet bleibt es beim Eintrag im Protokoll');
    InvoiceAlerts::useService(null);
    I::setInstance(null);
    $server->dispose();
});

T::run('T460-61: gleichzeitige Vergabe von E-Rechnungen, auch im Webhook, lückenlos und ohne Deadlock', static function (): void {
    if (!MariaDbTestDatabase::configured()) {
        T::info(MariaDbTestDatabase::skipNotice());

        return;
    }
    global $invTempDirs;
    $invTempDirs[] = $dir = sys_get_temp_dir() . '/cms-invoices-einv-' . bin2hex(random_bytes(4));
    mkdir($dir, 0750, true);
    $server = MariaDbTestDatabase::create();
    $pdo = $server->getPdo();
    invMysqlSchema($pdo);
    $db = invDatabase(null, $pdo);
    putenv('CMS_INV_EINVOICE=all');
    $jobs = [];
    $bad = [];
    for ($w = 0; $w < 8; $w++) {
        $jobs[$w] = ['paid:' . invOrder($db, ['status' => 'pending', 'paid_at' => null]), 'inv:' . invOrder($db), 'inv:' . ($bad[] = invOrder($db, ['country' => 'Atlantis'])), 'paid:' . invOrder($db, ['status' => 'pending', 'paid_at' => null])];
    }
    $race = invRace($server->databaseName, $dir, $jobs);
    $numbers = static fn (string $key): array => array_map('intval', $pdo->query("SELECT sequence_number FROM cms_invoices WHERE sequence_key = '{$key}' ORDER BY sequence_number")->fetchAll(PDO::FETCH_COLUMN));
    T::same([[], 0, 24, 8], [$race['problems'], $race['deadlocks'], count(array_filter($race['results'], static fn (array $r): bool => $r['success'])), count(array_filter($race['results'], static fn (array $r): bool => in_array($r['order'], $bad, true) && !$r['success']))], '24 gelingen, acht ohne gültiges Land nicht, kein Deadlock');
    T::same(range(1, 24), $numbers('RE-2026-#'), 'Nummern 1 bis 24 lückenlos');
    $ids = $pdo->query('SELECT id, order_id FROM cms_invoices ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
    $jobs = [];
    foreach (array_keys($ids) as $i => $id) {
        $jobs[$i % 8][] = 'cancel:' . $id;
        $jobs[($i + 1) % 8][] = 'refund:' . $ids[$id];
    }
    foreach ($ids as $order) {
        $pdo->exec("UPDATE cms_orders SET payment_ref = 'pi_{$order}' WHERE id = {$order}");
    }
    $race = invRace($server->databaseName, $dir, array_values($jobs));
    putenv('CMS_INV_EINVOICE');
    T::same([[], 0, range(1, 24)], [$race['problems'], $race['deadlocks'], $numbers('ST-2026-#')], 'Storno und Erstattung gleichzeitig: je Rechnung ein Storno, lückenlos');
    $wrong = [];
    foreach ($pdo->query('SELECT invoice_number, einvoice_format, pdf_path, pdf_sha256, xml_path, xml_sha256 FROM cms_invoices')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $xml = (string) @file_get_contents($dir . '/invoices/' . $row['xml_path']);
        if ($row['einvoice_format'] !== INV_ZF || hash('sha256', $xml) !== $row['xml_sha256'] || hash_file('sha256', $dir . '/invoices/' . $row['pdf_path']) !== $row['pdf_sha256'] || invXml($xml, 'ExchangedDocument', 'ID') !== $row['invoice_number']) {
            $wrong[] = $row['invoice_number'];
        }
    }
    T::same([[], 48, 48], [$wrong, count(glob($dir . '/invoices/2026/*.xml') ?: []), count(glob($dir . '/invoices/2026/*.pdf') ?: [])], 'zu jeder Nummer genau ein PDF und ein XML mit richtiger Prüfsumme');
    $server->dispose();
});

T::run('Fremde Transaktion mit altem Lesestand: keine zweite Rechnung zur selben Bestellung', static function (): void {
    if (!MariaDbTestDatabase::configured()) {
        T::info(MariaDbTestDatabase::skipNotice());

        return;
    }
    $server = MariaDbTestDatabase::create();
    $pdo = $server->getPdo();
    invMysqlSchema($pdo);
    $a = invFixture(INV_ESELLER, [], invDatabase(null, $pdo));
    $b = invFixture(INV_ESELLER, [], invDatabase(null, $server->connection()), $a['dir']);
    $number = static fn (array $result): string => (string) ($result['invoice']['invoice_number'] ?? $result['error'] ?? '?');
    $rows = static fn (string $where): int => (int) $b['db']->get_var('SELECT COUNT(*) FROM cms_invoices WHERE ' . $where);
    $begin = static function () use ($pdo): void {
        $pdo->beginTransaction();
        $pdo->query('SELECT COUNT(*) FROM cms_invoices')->fetchAll();
    };
    for ($i = 0; $i < 3; $i++) {
        $a['service']->createForOrder(invOrder($a['db'])); // 1 bis 3: Die Transaktion sieht schon Rechnungen
    }
    $order = invOrder($a['db']);
    $begin();
    $theirs = $b['service']->createForOrder($order);
    $mails = count($a['mails']);
    $files = invFiles($a);
    $mine = $a['service']->createForOrder($order);
    T::same([true, true, $number($theirs), $theirs['invoice']['snapshot'] ?? null, 0], [$mine['success'], $mine['existing'] ?? null, $number($mine), $mine['invoice']['snapshot'] ?? null, count($a['mails']) - $mails], 'liefert die vorhandene Rechnung, ohne zweite Mail');
    $pdo->commit();
    T::same([1, $files], [$rows('order_id = ' . $order), invFiles($a)], 'eine Rechnung, keine Datei übrig');

    // Erst eigene Nummern, dann die fremde: Die Lücke im eigenen Lesestand liegt unter den eigenen Zeilen.
    $order = invOrder($a['db']);
    $begin();
    $theirs = $b['service']->createForOrder($order);
    $own = [$a['service']->createForOrder(invOrder($a['db'])), $a['service']->createForOrder(invOrder($a['db']))];
    // Solange die Transaktion offen ist, kommen Stornos im anderen Nummernkreis durch: Gesperrt sind nur fertige Zeilen, keine Lücken.
    $b['db']->getPdo()->exec('SET SESSION innodb_lock_wait_timeout = 2');
    $ids = array_column($b['db']->get_results("SELECT id FROM cms_invoices WHERE sequence_key = 'RE-2026-#' AND sequence_number IN (1, 4) ORDER BY id"), 'id');
    T::same([true, true], array_map(static fn (mixed $id): bool => $b['service']->createCancellation((int) $id, 'Test')['success'], $ids), 'Stornos warten nicht auf die fremde Transaktion');
    $mine = $a['service']->createForOrder($order);
    T::same(['RE-2026-00005', 'RE-2026-00006', 'RE-2026-00007', 'RE-2026-00005'], [$number($theirs), $number($own[0]), $number($own[1]), $number($mine)], 'auch nach eigenen Rechnungen in derselben Transaktion');
    $pdo->commit();
    T::same(1, $rows("type = 'invoice' AND order_id = " . $order), 'eine Rechnung');

    $order = invOrder($a['db']);
    $begin();
    $gone = $b['service']->createForOrder($order);
    $b['service']->createCancellation((int) $gone['invoice']['id'], 'Test');
    $again = $a['service']->createForOrder($order);
    $pdo->commit();
    T::same([true, false, 'RE-2026-00009'], [$again['success'], $again['existing'] ?? false, $number($again)], 'inzwischen storniert: neue Rechnung');
    T::same(range(1, 9), array_map('intval', array_column($b['db']->get_results("SELECT sequence_number FROM cms_invoices WHERE sequence_key = 'RE-2026-#' ORDER BY sequence_number"), 'sequence_number')), 'Nummern lückenlos');

    // Erste Rechnung eines Nummernkreises, in der eigenen Transaktion ist er noch leer.
    $a['clock']['now'] = $b['clock']['now'] = strtotime('2027-02-01 10:00:00');
    $order = invOrder($a['db']);
    $begin();
    $theirs = $b['service']->createForOrder($order);
    T::same([$number($theirs), 'RE-2027-00002'], [$number($a['service']->createForOrder($order)), $number($a['service']->createForOrder(invOrder($a['db'])))], 'neuer Nummernkreis');
    $pdo->commit();

    // Acht Prozesse mit denselben Bestellungen, jeder in fremder Transaktion, dazu Stornos anderer Rechnungen.
    $orders = [];
    $jobs = array_fill(0, 8, []);
    for ($i = 0; $i < 8; $i++) {
        $orders[] = invOrder($a['db']);
        $cancel = $a['service']->createForOrder(invOrder($a['db']))['invoice']['id'];
        $jobs[$i][] = 'cancel:' . $cancel;
    }
    foreach ($jobs as $w => &$list) {
        for ($i = 0; $i < 8; $i++) {
            $list[] = ($i % 2 === $w % 2 ? 'plugin:' : 'inv:') . $orders[($i + $w) % 8];
        }
    }
    unset($list);
    $race = invRace($server->databaseName, $a['dir'], $jobs);
    T::same([[], 0, 72], [$race['problems'], $race['deadlocks'], count(array_filter($race['results'], static fn (array $r): bool => $r['success']))], 'acht Prozesse: alles gelingt, kein Deadlock');
    T::same([array_fill(0, 8, 1), true], [array_map(static fn (int $order): int => $rows("type = 'invoice' AND order_id = " . $order), $orders), $rows("sequence_key = 'RE-2026-#'") === (int) $b['db']->get_var("SELECT next_number - 1 FROM cms_invoice_sequences WHERE sequence_key = 'RE-2026-#'")], 'je Bestellung eine Rechnung, lückenlos');
    $server->dispose();
});

T::run('Dateien ohne Rechnung: finden, prüfen, nur ausdrücklich entfernen', static function (): void {
    $f = invFixture(INV_ESELLER);
    $s = $f['service'];
    T::same([], $s->orphanFiles(), 'ohne Rechnungen und Dateien nichts');
    $invoice = $s->createForOrder(invOrder($f['db']))['invoice'];
    $plain = $s->createForOrder(invOrder($f['db'], ['company' => '']))['invoice'];
    $folder = $f['dir'] . '/invoices/2026/';
    $old = (int) $f['clock']['now'] - I::ORPHAN_FILE_AGE;
    $put = static function (string $name, int $time) use ($folder): void {
        file_put_contents($folder . $name, 'x');
        touch($folder . $name, $time);
    };
    foreach ([$invoice['pdf_path'], $invoice['xml_path'], $plain['pdf_path']] as $path) {
        touch($f['dir'] . '/invoices/' . $path, $old - 10);
    }
    $put('RE-2026-00001-0123abcd.xml', $old);
    $put('RE-2026-00099-0123abcd.pdf', $old - 60);
    $put('RE-2026-00100-0123abcd.xml', $old + 1);
    foreach (['notiz.pdf', 'RE-2026-00001-0123ABCD.xml', 'RE-2026-00001-0123abcd.txt', '.htaccess'] as $name) {
        $put($name, $old - 60);
    }
    symlink($f['dir'] . '/invoices/' . $plain['pdf_path'], $folder . 'RE-2026-00098-0123abcd.pdf');
    T::same([['2026/RE-2026-00001-0123abcd.xml', true], ['2026/RE-2026-00099-0123abcd.pdf', false]], array_map(static fn (array $file): array => [$file['path'], $file['number_known']], $s->orphanFiles()), 'nur Dateien nach dem Muster, älter als eine Stunde, ohne Rechnung und ohne Verknüpfung');
    $before = scandir($folder);
    $refused = [$invoice['pdf_path'], $invoice['xml_path'], $plain['pdf_path'], '2026/RE-2026-00100-0123abcd.xml', '2026/RE-2026-00098-0123abcd.pdf', '2026/notiz.pdf', '2026/.htaccess', '../2026/RE-2026-00001-0123abcd.xml',
        '2026/../2026/RE-2026-00001-0123abcd.xml', "2026/RE-2026-00001-0123abcd.xml\n", "2026/RE-2026-00001-0123abcd.xml\0", $folder . 'RE-2026-00001-0123abcd.xml', '2026/RE-2026-00097-0123abcd.pdf'];
    $result = $s->removeOrphanFiles([...$refused, ['2026/RE-2026-00001-0123abcd.xml'], 7]);
    T::same([[], $refused, $before], [$result['removed'], $result['kept'], scandir($folder)], 'Rechnungen, neue, verknüpfte, fremde und unbekannte Dateien bleiben');
    $found = $s->orphanFiles();
    $f['db']->execute('UPDATE cms_invoices SET xml_path = ? WHERE id = ?', ['2026/RE-2026-00001-0123abcd.xml', $plain['id']]);
    T::same([['2026/RE-2026-00099-0123abcd.pdf'], ['2026/RE-2026-00001-0123abcd.xml']], array_values($s->removeOrphanFiles(array_column($found, 'path'))), 'seit der Anzeige vergeben: bleibt');
    $f['db']->execute('UPDATE cms_invoices SET xml_path = NULL WHERE id = ?', [$plain['id']]);
    $f['db']->beforeExecute = static function (string $sql): void { throw new RuntimeException('Datenbank weg'); };
    T::same(['removed' => [], 'kept' => ['2026/RE-2026-00001-0123abcd.xml']], $s->removeOrphanFiles(['2026/RE-2026-00001-0123abcd.xml']), 'ohne Datenbank bleibt alles');
    $f['db']->beforeExecute = null;
    // Nur die Datenbank aus einer älteren Sicherung: Die Dateien neuerer Rechnungen gehören zu keiner Zeile, auch ihre Nummer fehlt.
    $f['db']->execute('DELETE FROM cms_invoices WHERE id = ?', [$invoice['id']]);
    T::same([[$invoice['pdf_path'], false], [$invoice['xml_path'], false]], array_values(array_filter(array_map(static fn (array $file): array => [$file['path'], $file['number_known']], $s->orphanFiles()), static fn (array $file): bool => in_array($file[0], [$invoice['pdf_path'], $invoice['xml_path']], true))), 'ältere Datenbank: erkennbar an der unbekannten Nummer');
    T::check(is_file($f['dir'] . '/invoices/' . $plain['pdf_path']), 'das Ziel der Verknüpfung ist noch da');
});

T::run('T460-41, T460-80: echtes PDF/A-3 im ganzen Ablauf', static function (): void {
    if (!is_file(ABSPATH . 'assets/dompdf/src/Dompdf.php')) {
        T::info('Dompdf nicht gebündelt – übersprungen');

        return;
    }
    $pdf = \CMS\Services\PdfService::getInstance();
    $f = invFixture(INV_ESELLER);
    $dir = $f['dir'];
    $make = static fn (array $settings): I => new I(
        $f['db'],
        static fn (): int => strtotime('2026-11-15 10:00:00'),
        static function (string $sub) use ($dir): string {
            is_dir($path = $dir . '/echt/' . $sub . '/') || mkdir($path, 0750, true);

            return $path;
        },
        static fn (string $html): string => $pdf->generateFromHtml($html),
        static fn (): bool => true,
        static fn (): array => $settings,
        null,
        static fn (): array => []
    );
    $s = $make(INV_ESELLER);
    $plain = $s->createForOrder(invOrder($f['db']))['invoice'];
    $bytes = (string) file_get_contents($dir . '/echt/' . $plain['pdf_path']);
    $xml = (string) file_get_contents($dir . '/echt/' . $plain['xml_path']);
    $embedded = invEmbedded($bytes);
    T::check(str_contains($bytes, '(factur-x.xml)') && str_contains($bytes, '/GTS_PDFA1') && $embedded === [$xml] && !isset($plain['snapshot']['einvoice']['glyphs']), 'ZUGFeRD als PDF/A-3 mit eingebettetem XML, kein Hinweis auf Zeichen');
    $foreign = $s->createForOrder(invOrder($f['db'], ['company' => '王小明 🎉 GmbH']))['invoice'];
    T::same([['customer.company'], true], [$foreign['einvoice_glyphs'], str_contains((string) file_get_contents($dir . '/echt/' . $foreign['xml_path']), '王小明 🎉 GmbH')], 'fehlende Zeichen: Hinweis auf das Feld, Original im XML');
    $measure = static function (I $service) use ($f): array {
        $orders = array_map(static fn (): int => invOrder($f['db']), range(1, 15));
        $times = [];
        $memory = memory_get_usage();
        memory_reset_peak_usage();
        foreach ($orders as $order) {
            $start = hrtime(true);
            $service->createForOrder($order);
            $times[] = (hrtime(true) - $start) / 1e6;
        }
        sort($times);

        return [$times[7], (memory_get_peak_usage() - $memory) / 1048576];
    };
    $off = $measure($make(INV_SELLER));
    $on = $measure($s);
    T::info(sprintf('Je Rechnung (Median aus 15): PDF %.0f ms, ZUGFeRD %.0f ms, Speicherspitze %.1f und %.1f MB', $off[0], $on[0], $off[1], $on[1]));
    T::check($on[0] - $off[0] <= 50 && $on[1] - $off[1] <= 10, 'höchstens 50 ms und 10 MB mehr je Rechnung', sprintf('%.1f ms, %.1f MB', $on[0] - $off[0], $on[1] - $off[1]));
});

T::run('T460-70 bis T460-73, T460-81: Wege, Mail, Auskunft, Sicherung und fremde Ansicht in einer Installation', static function (): void {
    if (!LiveSite::configured()) {
        T::info(LiveSite::skipNotice());

        return;
    }
    $site = LiveSite::start('einvoice');
    $pdo = $site->pdo();
    $run = static function (string $code) use ($site): mixed {
        $output = $site->runPhp("require_once dirname(__DIR__) . '/includes/functions.php'; ini_set('error_log', '/dev/null'); \$s = CMS\\Services\\Payments\\InvoiceService::getInstance();\n" . $code);
        $data = json_decode($output, true);
        T::check($data !== null, 'Aufruf in der Installation', mb_substr($output, 0, 600));

        return $data;
    };
    $set = static function (array $values) use ($pdo): void {
        foreach ($values as $key => $value) {
            $pdo->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)')->execute(['invoices.' . $key, $value]);
        }
    };
    $order = static function (int $user, array $values = []) use ($pdo): int {
        static $count = 0;
        $row = $values + ['order_number' => 'ORD-E-' . ++$count, 'user_id' => $user, 'amount' => '100.00', 'tax_amount' => '19.00', 'total_amount' => '119.00', 'currency' => 'EUR', 'status' => 'paid', 'billing_cycle' => 'yearly', 'forename' => 'Erika',
            'lastname' => 'Mustermann', 'company' => 'Beispiel AG', 'email' => 'erika@kunde.example', 'street' => 'Kundenweg 5', 'zip' => '10115', 'city' => 'Berlin', 'country' => 'DE', 'paid_at' => '2026-12-14 09:30:00'];
        $pdo->prepare('INSERT INTO cms_orders (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

        return (int) $pdo->lastInsertId();
    };
    $create = static fn (int $order, string $mail = 'false'): array => (array) ($run('echo json_encode($s->createForOrder(' . $order . ', ["send_mail" => ' . $mail . ']));')['invoice'] ?? []);
    $file = static fn (string $path): string => $site->dir . '/private/invoices/' . $path;

    // T460-81: eine Rechnung ohne E-Rechnung, danach einschalten.
    $set(['sender_contact' => 'Mia Muster', 'sender_phone' => '+49 761 123456'] + INV_SELLER);
    $mia = $site->createUser('mia-rechnung', 'Passwort-123!');
    $ben = $site->createUser('ben-rechnung', 'Passwort-123!');
    $old = $create($order($mia));
    $path = (string) $run('echo json_encode($s->downloadFor(' . (int) $old['id'] . ', ' . $mia . ', false)["path"] ?? "");');
    $row = static fn (): mixed => $pdo->query('SELECT * FROM cms_invoices WHERE id = ' . (int) $old['id'])->fetch(PDO::FETCH_ASSOC);
    $before = [$row(), hash_file('sha256', $path)];
    $set(['einvoice_mode' => 'business', 'einvoice_allow_xrechnung' => '1']);
    $zugferd = $create($order($mia));
    $xrechnung = $create($order($ben, ['contact_data' => json_encode(['customer_type' => 'business', 'einvoice_format' => 'xrechnung', 'buyer_reference' => 'R-1'])]));
    T::same(['', INV_ZF, INV_XR], [$old['einvoice_format'] ?? null, $zugferd['einvoice_format'] ?? null, $xrechnung['einvoice_format'] ?? null], 'drei Formate');
    T::same([$before, null], [[$row(), hash_file('sha256', $path)], $before[0]['xml_path']], 'die ältere Rechnung bleibt unverändert, ohne XML');

    // T460-70: Wege.
    $mine = (string) $site->login('mia-rechnung', 'Passwort-123!');
    $admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $link = static fn (array $invoice): string => '/member/invoices/' . (int) $invoice['id'];
    $answer = $site->request($link($zugferd) . '/xml', $mine);
    $header = static fn (array $answer, string $name): string => implode(' ', $answer['headers'][$name] ?? []);
    T::same([200, hash('sha256', $answer['body']), true, true, true, true], [$answer['status'], $zugferd['xml_sha256'], str_contains($header($answer, 'content-type'), 'application/xml'), str_contains($header($answer, 'content-disposition'), 'attachment; filename="' . $zugferd['invoice_number'] . '.xml"'),
        $header($answer, 'x-content-type-options') === 'nosniff', str_contains($header($answer, 'cache-control'), 'no-store')], 'eigenes XML: als Anhang, nie zur Anzeige, nicht zwischengespeichert', json_encode($answer['headers']));
    T::check(str_starts_with($site->request($link($zugferd), $mine)['body'], '%PDF'), 'PDF wie bisher');
    $status = static fn (string $path, ?string $jar = null): int => $site->request($path, $jar)['status'];
    T::same([404, 404, 404, 404], [$status($link($xrechnung) . '/xml', $mine), $status($link($old) . '/xml', $mine), $status('/member/invoices/99999/xml', $mine), $status('/member/invoices/1x/xml', $mine)], 'fremd, ohne XML, unbekannt, keine Zahl: gleich');
    $guest = $site->request($link($zugferd) . '/xml');
    T::check($guest['status'] !== 200 && !str_contains($guest['body'], 'CrossIndustryInvoice'), 'ohne Anmeldung kein XML', (string) $guest['status']);
    $adminXml = $site->request('/admin/invoices?xml=' . (int) $xrechnung['id'], $admin);
    T::same([200, $xrechnung['xml_sha256']], [$adminXml['status'], hash('sha256', $adminXml['body'])], 'Verwaltung: XML jeder Rechnung');
    T::same([303, 303, 303], [$status('/admin/invoices?xml=' . (int) $old['id'], $admin), $status('/admin/invoices?xml=abc', $admin), $status('/admin/invoices?xml[]=1', $admin)], 'ohne XML oder mit falscher Angabe zurück zur Seite');
    T::check(str_contains($site->request('/admin/invoices', $admin)['body'], 'kein XML'), 'mit Meldung');
    T::check(!str_contains($site->request('/admin/invoices?xml=' . (int) $xrechnung['id'], $mine)['body'], 'CrossIndustryInvoice'), 'Mitglied kommt nicht über den Weg der Verwaltung');
    $site->createUser('buchhaltung-xml', 'Passwort-123!', 'editor');
    $editor = (string) $site->login('buchhaltung-xml', 'Passwort-123!');
    T::check(!str_contains($site->request('/admin/invoices?xml=' . (int) $xrechnung['id'], $editor)['body'], 'CrossIndustryInvoice'), 'Redakteur ohne invoices.view: kein XML');
    $site->grant('editor', 'invoices.view');
    T::same($xrechnung['xml_sha256'], hash('sha256', $site->request('/admin/invoices?xml=' . (int) $xrechnung['id'], $editor)['body']), 'mit invoices.view schon');

    // T460-62: die Liste der Verwaltung nennt das fehlende Feld.
    $open = $order($mia, ['country' => 'Atlantis', 'order_number' => 'ORD-OFFEN']);
    $page = $site->request('/admin/invoices', $admin)['body'];
    T::check(str_contains($page, 'Für diese Bestellungen fehlen Angaben') && preg_match('/ORD-OFFEN: [^<]*Land/', $page) === 1, 'fehlendes Feld unter den bezahlten Bestellungen ohne Rechnung');

    // T460-71: Warteschlange und direkter Versand.
    $mime = [];
    $set(['einvoice_mode' => 'business']);
    $queued = $run('CMS\Services\SettingsService::getInstance()->set("mail", "queue_enabled", "1"); echo json_encode([$s->resendMail(' . (int) $zugferd['id'] . '), $s->resendMail(' . (int) $xrechnung['id'] . ')]);');
    $mails = $pdo->query("SELECT attachment_name, attachment_mime, attachment_path FROM cms_mail_queue WHERE source = 'invoices' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    T::same([[true, true], [[$zugferd['invoice_number'] . '.pdf', 'application/pdf', true], [$xrechnung['invoice_number'] . '.xml', 'text/xml', true]]], [array_column((array) $queued, 'success'), array_map(static fn (array $mail): array => [$mail['attachment_name'], $mail['attachment_mime'], is_file($mail['attachment_path'])], $mails)], 'Warteschlange: je ein Anhang mit Name und Typ');
    mkdir($mailDir = $site->dir . '/private/mails');
    $sink = proc_open([PHP_BINARY, dirname(__DIR__) . '/release-4.3.0/smtp-sink.php', $mailDir], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $port = (int) trim((string) fgets($pipes[1]));
    $sent = $run('require_once ABSPATH . "assets/autoload.php"; $set = CMS\Services\SettingsService::getInstance(); foreach (["queue_enabled" => "0", "driver" => "smtp", "smtp_host" => "127.0.0.1", "smtp_port" => "' . $port . '", "smtp_encryption" => "", "from_email" => "cms@example.test"] as $k => $v) { $set->set("mail", $k, $v); } echo json_encode([$s->resendMail(' . (int) $zugferd['id'] . '), $s->resendMail(' . (int) $xrechnung['id'] . ')]);');
    proc_terminate($sink);
    proc_close($sink);
    $direct = [];
    foreach (glob($mailDir . '/*.eml') ?: [] as $mail) {
        $raw = (string) file_get_contents($mail);
        preg_match_all('/Content-Disposition: attachment;.*?filename="?([^"\r\n;]+)/s', $raw, $names);
        preg_match('/Content-Type: (application\/pdf|text\/xml|application\/xml)/', $raw, $type);
        $direct[] = [$names[1], $type[1] ?? ''];
    }
    sort($direct);
    T::same([[true, true], [[[$zugferd['invoice_number'] . '.pdf'], 'application/pdf'], [[$xrechnung['invoice_number'] . '.xml'], 'text/xml']]], [array_column((array) $sent, 'success'), $direct], 'direkt: je genau ein Anhang mit Name und Typ');

    // T460-73: fremde Ansicht.
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('view_as_enabled', '1', 1) ON DUPLICATE KEY UPDATE option_value = '1'");
    $edit = '/admin/users?action=edit&id=' . $mia;
    $token = LiveSite::csrfToken($site->request('/admin/invoices', $admin)['body'], 'method="post" action="/admin/invoices"');
    $started = $site->request($edit, $admin, ['csrf_token' => LiveSite::csrfToken($site->request($edit, $admin)['body']), 'action' => 'view_as', 'id' => (string) $mia, 'view_as_reason' => 'Mitglied vermisst eine Rechnung', 'view_as_password' => LiveSite::ADMIN_PASSWORD]);
    T::same([303, 1], [$started['status'], (int) $pdo->query('SELECT COUNT(*) FROM cms_view_as_sessions WHERE ended_at IS NULL')->fetchColumn()], 'Ansicht läuft');
    $count = (int) $pdo->query('SELECT COUNT(*) FROM cms_invoices')->fetchColumn();
    foreach ([$link($zugferd), $link($zugferd) . '/xml', '/member/subscription/invoices', '/admin/invoices?download=' . (int) $zugferd['id'], '/admin/invoices?xml=' . (int) $zugferd['id']] as $path) {
        $answer = $site->request($path, $admin);
        T::check($answer['status'] === 403 && !str_contains($answer['body'], 'CrossIndustryInvoice') && !str_contains($answer['body'], '%PDF'), 'fremde Ansicht: ' . preg_replace('/\d+/', '…', $path) . ' gesperrt', (string) $answer['status']);
    }
    $post = $site->request('/admin/invoices', $admin, ['csrf_token' => $token, 'action' => 'create', 'order_id' => (string) $order($mia)]);
    T::same([403, $count], [$post['status'], (int) $pdo->query('SELECT COUNT(*) FROM cms_invoices')->fetchColumn()], 'fremde Ansicht: kein Erstellen');
    $token = preg_match('/name="view_as_token" value="([0-9a-f]{64})"/', $site->request('/admin', $admin)['body'], $m) === 1 ? $m[1] : '';
    $site->request('/view-as/end', $admin, ['view_as_token' => $token]);

    // T460-72: Auskunft, Selbstauskunft, Löschung, Sicherung.
    $export = $run('echo json_encode([$s->exportForPrivacy(' . $mia . ', ""), CMS\Hooks::applyFilters("cms_member_export_data", [], ' . $mia . ')]);');
    T::check(str_contains((string) json_encode($export[0]), '"einvoice_format":"zugferd"') && !preg_match('/\.(xml|pdf)"/', (string) json_encode($export)), 'Auskunft und Selbstauskunft nennen das Format, keinen Pfad', mb_substr((string) json_encode($export), 0, 400));
    T::same([2, 404, 404, 200], [$run('echo json_encode($s->restrictForUser(' . $mia . '));'), $status($link($zugferd) . '/xml', $mine), $status($link($zugferd), $mine), $status('/admin/invoices?xml=' . (int) $zugferd['id'], $admin)], 'nach der Löschung gesperrt, für die Verwaltung aufbewahrt');
    // Die Wiederherstellung selbst prüft die Gruppe backup-restore; hier zählt, dass XML und PDF unverändert im Archiv liegen.
    $backup = $run('$b = CMS\Services\BackupService::getInstance()->createFullBackup(); echo json_encode([!empty($b["success"]), $b["manifest"]["private"] ?? "", $b["error"] ?? ""]);');
    $archive = '';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site->dir . '/backups', FilesystemIterator::SKIP_DOTS)) as $entry) {
        $archive = $entry->getFilename() === $backup[1] ? $entry->getPathname() : $archive;
    }
    $zip = new ZipArchive();
    $found = [];
    if ($archive !== '' && $zip->open($archive, ZipArchive::RDONLY) === true) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            foreach (['xml', 'pdf'] as $type) {
                if (str_ends_with($name, '/' . $zugferd[$type . '_path'])) {
                    $found[$type] = hash('sha256', (string) $zip->getFromIndex($i));
                }
            }
        }
    }
    ksort($found);
    T::same([true, ['pdf' => $zugferd['pdf_sha256'], 'xml' => $zugferd['xml_sha256']]], [$backup[0], $found], 'Vollsicherung enthält PDF und XML mit gültiger Prüfsumme', json_encode($backup));

    // S460-08: Endet PHP mitten in der Vergabe (Speicher- oder Laufzeitlimit), läuft kein `catch`; das XML liegt da schon im Ordner.
    $state = static fn (): array => [count(glob($site->dir . '/private/invoices/*/*.{xml,pdf}', GLOB_BRACE) ?: []), (int) $pdo->query('SELECT COUNT(*) FROM cms_invoices')->fetchColumn(), $pdo->query('SELECT sequence_key, next_number FROM cms_invoice_sequences')->fetchAll(PDO::FETCH_KEY_PAIR)];
    $abort = static function (string $render, string $before = '', string $after = '') use ($site, $order, $ben): void {
        $site->runPhp("require_once dirname(__DIR__) . '/includes/functions.php'; ini_set('error_log', '/dev/null'); \$db = CMS\\Database::instance(); {$before}
            \$s = new CMS\\Services\\Payments\\InvoiceService(\$db, archivalRenderer: static function (string \$html, string \$xml, string \$rdf): string { {$render} });
            \$s->createForOrder(" . $order($ben) . ", ['einvoice' => 'zugferd', 'send_mail' => false]); {$after}");
    };
    $before = $state();
    $memory = 'ini_set("memory_limit", (string) (memory_get_usage(true) + 4194304)); $a = []; while (true) { $a[] = str_repeat("x", 500000); }';
    $abort($memory);
    T::same($before, $state(), 'Speicherlimit beim PDF: keine Nummer, keine Datei');
    $abort('set_time_limit(1); while (true) { }', '$db->getPdo()->beginTransaction();');
    T::same($before, $state(), 'Laufzeitlimit im Webhook: keine Nummer, keine Datei');
    $abort('return "%PDF";', '$db->getPdo()->beginTransaction();', $memory);
    T::same($before, $state(), 'Abbruch nach der Rechnung, vor dem Commit des Webhooks: keine Nummer, keine Datei');
    $abort('return "%PDF";', '$db->getPdo()->beginTransaction();', '$db->getPdo()->commit();');
    T::same([$before[0] + 2, $before[1] + 1], array_slice($state(), 0, 2), 'mit Commit bleiben Rechnung, PDF und XML');

    $log = $site->logs();
    T::check(preg_match('/PHP (Fatal error|Warning|Deprecated)|Uncaught/', $log) !== 1, 'Server-Protokoll ohne PHP-Fehler', substr($log, -1200));
    $site->stop();
});
