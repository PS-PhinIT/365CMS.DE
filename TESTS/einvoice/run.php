<?php
/**
 * E-Rechnung (4.6.0): Erzeuger, Regeln und Formate. Vergleicht die Ausgabe Byte für Byte mit den Mustern unter fixtures/, prüft sie gegen
 * das CII-Schema D16B und hält fest, welche Lagen EInvoiceRules ablehnt. Braucht weder Java noch Internet noch Datenbank.
 *
 * Die amtlichen Regeln laufen in abnahme.php. Ändert sich ein Muster, muss diese Abnahme neu laufen (README.md).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/einvoice/run.php [-v]
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/lib/TestRunner.php';

use CMS\Services\Payments\EInvoice\CiiBuilder;
use CMS\Services\Payments\EInvoice\EInvoicePolicy;
use CMS\Services\Payments\EInvoice\EInvoiceProfile;
use CMS\Services\Payments\EInvoice\EInvoiceRules;
use CMS\Services\Payments\InvoiceService as I;

T::$verbose = in_array('-v', $argv ?? [], true);

const ZF = EInvoiceProfile::ZUGFERD;
const XR = EInvoiceProfile::XRECHNUNG;

function einvXPath(string $xml): DOMXPath
{
    $dom = new DOMDocument();
    $dom->loadXML($xml, LIBXML_NONET);
    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
    $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
    $xpath->registerNamespace('udt', 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100');
    $xpath->registerNamespace('qdt', 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100');

    return $xpath;
}

/** Text des ersten Treffers, null ohne Treffer. */
function einvValue(DOMXPath $xpath, string $query): ?string
{
    return $xpath->query($query)->item(0)?->textContent;
}

/**
 * Snapshot mit einer geänderten Angabe; null entfernt das Feld.
 *
 * @param array<string, mixed> $snapshot
 * @return array<string, mixed>
 */
function einvWith(array $snapshot, string $path, mixed $value): array
{
    $keys = explode('.', $path);
    $last = array_pop($keys);
    $target = &$snapshot;
    foreach ($keys as $key) {
        $target = &$target[$key];
    }
    if ($value === null) {
        unset($target[$last]);
    } else {
        $target[$last] = $value;
    }

    return $snapshot;
}

/** @return list<string> Felder mit Art, z. B. `customer.zip:missing` */
function einvFields(array $snapshot, string $format): array
{
    return array_map(static fn (array $p): string => $p['field'] . ':' . $p['kind'], EInvoiceRules::problems($snapshot, $format));
}

$cases = einvCases();

T::run('Muster: gleiche Bytes und gültiges Schema (T460-30, T460-32 bis -34, -36, -38, -40, -50, -85)', static function () use ($cases): void {
    $expected = [];
    foreach (EInvoiceProfile::FORMATS as $format) {
        foreach ($cases as $name => $snapshot) {
            $expected[] = $format . '/' . $name . '.xml';
            T::same([], EInvoiceRules::missing($snapshot, $format), $format . '/' . $name . ': keine Angabe fehlt');
            $xml = CiiBuilder::build($snapshot, $format);
            T::check($xml === @file_get_contents(__DIR__ . '/fixtures/' . $format . '/' . $name . '.xml'), $format . '/' . $name . ': gleich wie das Muster', 'Gewollte Änderung: muster.php, danach abnahme.php ausführen');
            T::same([], einvSchemaErrors($xml, EINV_SCHEMA), $format . '/' . $name . ': Schema gültig');
        }
    }
    foreach (einvCounterSamples() as $name => $sample) {
        $expected[] = 'ungueltig/' . $name . '.xml';
        $xml = einvCounterSample($name);
        T::check($xml === @file_get_contents(__DIR__ . '/fixtures/ungueltig/' . $name . '.xml'), 'ungueltig/' . $name . ': gleich wie das Muster');
        T::same($sample[4] === 'schema', einvSchemaErrors($xml, EINV_SCHEMA) !== [], 'ungueltig/' . $name . ': ' . ($sample[4] === 'schema' ? 'Schema lehnt ab' : 'Form gültig, erst die Regel ' . $sample[4] . ' schlägt an'));
    }
    $present = array_map(static fn (string $path): string => basename(dirname($path)) . '/' . basename($path), glob(__DIR__ . '/fixtures/*/*.xml') ?: []);
    sort($expected);
    sort($present);
    T::same($expected, $present, 'keine überzähligen oder fehlenden Musterdateien');
});

T::run('Gleicher Snapshot, gleiche Bytes (T460-44)', static function () use ($cases): void {
    foreach (EInvoiceProfile::FORMATS as $format) {
        foreach ($cases as $name => $snapshot) {
            $xml = CiiBuilder::build($snapshot, $format);
            $stored = json_decode((string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), true);
            T::check($xml === CiiBuilder::build($snapshot, $format) && $xml === CiiBuilder::build($stored, $format), $format . '/' . $name . ': zweiter Lauf und Snapshot aus der Datenbank');
        }
    }
    $before = setlocale(LC_ALL, '0');
    $locale = setlocale(LC_ALL, 'de_DE.UTF-8', 'de_DE.utf8', 'de_DE');
    $zone = date_default_timezone_get();
    date_default_timezone_set('Pacific/Auckland');
    T::same((string) file_get_contents(__DIR__ . '/fixtures/zugferd/netto-19.xml'), CiiBuilder::build($cases['netto-19'], ZF), 'Sprache und Zeitzone des Servers ändern nichts (' . ($locale === false ? 'de_DE nicht installiert, nur Zeitzone geprüft' : 'de_DE') . ')');
    date_default_timezone_set($zone);
    setlocale(LC_ALL, (string) $before);
});

T::run('Formate und Kennungen', static function () use ($cases): void {
    $zugferd = einvXPath(CiiBuilder::build($cases['brutto-19'], ZF));
    $xrechnung = einvXPath(CiiBuilder::build($cases['brutto-19'], XR));
    $guideline = '//ram:GuidelineSpecifiedDocumentContextParameter/ram:ID';
    T::same('urn:cen.eu:en16931:2017', einvValue($zugferd, $guideline), 'ZUGFeRD: Kennung des Profils EN 16931');
    T::same('urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0', einvValue($xrechnung, $guideline), 'XRechnung 3.0');
    T::same(['2.6', '3.0.2'], [EInvoiceProfile::version(ZF), EInvoiceProfile::version(XR)], 'Regelstände');
    T::same([true, false], [EInvoiceProfile::isEmbedded(ZF), EInvoiceProfile::isEmbedded(XR)], 'nur ZUGFeRD gehört ins PDF');
    T::same(['EN 16931', ''], [EInvoiceProfile::xmpLevel(ZF), EInvoiceProfile::xmpLevel(XR)], 'XMP-Stufe');
    T::same(['ZUGFeRD', 'XRechnung', ''], [EInvoiceProfile::label(ZF), EInvoiceProfile::label(XR), EInvoiceProfile::label('ubl')], 'Anzeigenamen');
    foreach ([EInvoiceProfile::version(...), static fn (string $f): array => EInvoiceRules::missing($cases['brutto-19'], $f), static fn (string $f): string => CiiBuilder::build($cases['brutto-19'], $f)] as $i => $call) {
        try {
            $call('ubl');
            T::check(false, 'unbekanntes Format abgelehnt (' . $i . ')');
        } catch (InvalidArgumentException) {
            T::check(true, 'unbekanntes Format abgelehnt (' . $i . ')');
        }
    }
});

T::run('Beträge in Cent-Schritten von 1,00 bis 1.000,00 Euro (T460-31)', static function (): void {
    foreach ([7.0, 19.0] as $rate) {
        $worst = 0;
        $failed = [];
        $different = [];
        for ($cents = 100; $cents <= 100000; $cents++) {
            $gross = $cents / 100;
            // Wie cms_checkout_calculate_totals(): Netto aus Brutto gerundet, Steuer als Differenz.
            $net = round($gross / (1 + $rate / 100), 2);
            $tax = round($gross - $net, 2);
            $netCents = (int) round($net * 100);
            $taxCents = (int) round($tax * 100);
            $worst = max($worst, abs($taxCents - (int) round($netCents * $rate / 100)));
            if ($netCents + $taxCents !== $cents) {
                $failed[] = $cents;
            }
            foreach ([$net, $tax, $gross] as $amount) {
                if (I::formatMoney($amount, 'EUR') !== number_format((float) CiiBuilder::amount($amount), 2, ',', '.') . ' €') {
                    $different[] = $amount;
                }
            }
            // Jeder siebte Betrag läuft ganz durch Regeln und Erzeuger, dazu jeder mit Rundungsabweichung unter 20 Euro.
            if ($cents % 7 === 0 || ($cents < 2000 && $taxCents !== (int) round($netCents * $rate / 100))) {
                $snapshot = einvSnapshot($net, $tax, $rate);
                if (EInvoiceRules::missing($snapshot, ZF) !== []) {
                    $failed[] = $cents;
                }
            }
        }
        T::same([], $failed, $rate . ' %: Netto + Steuer = Brutto, keine Ablehnung');
        T::same([], $different, $rate . ' %: XML und PDF zeigen denselben Betrag');
        T::check($worst <= 1, $rate . ' %: höchstens ein Cent Abweichung zur gerechneten Steuer', (string) $worst);
    }
});

T::run('XML und PDF nennen dieselben Beträge, Namen und Daten (S460-06)', static function () use ($cases): void {
    foreach ($cases as $name => $snapshot) {
        $html = html_entity_decode(strip_tags(str_replace('<', ' <', preg_replace('~<style>.*?</style>~s', '', I::renderHtml($snapshot)))), ENT_QUOTES, 'UTF-8');
        $plain = static fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', CiiBuilder::text($text)));
        $html = $plain($html);
        $x = einvXPath(CiiBuilder::build($snapshot, XR));
        $absent = [];
        foreach ([
            '//rsm:ExchangedDocument/ram:ID', '//ram:IncludedNote/ram:Content[not(starts-with(., "Nachlass:"))]', '//ram:SpecifiedTradeProduct/ram:Name', '//ram:SellerTradeParty/ram:Name', '//ram:BuyerTradeParty/ram:Name',
            '//ram:BuyerTradeParty/ram:DefinedTradeContact/ram:PersonName', '//ram:LineOne', '//ram:PostcodeCode', '//ram:CityName', '//ram:SpecifiedTaxRegistration/ram:ID',
            '//ram:SellerOrderReferencedDocument/ram:IssuerAssignedID', '//ram:InvoiceReferencedDocument/ram:IssuerAssignedID', '//ram:ExemptionReason', '//ram:SpecifiedTradePaymentTerms/ram:Description', '//ram:IBANID', '//ram:BICID',
        ] as $query) {
            foreach ($x->query($query) as $node) {
                if (!str_contains($html, $plain($node->textContent))) {
                    $absent[] = $node->nodeName;
                }
            }
        }
        foreach ($x->query('//udt:DateTimeString | //qdt:DateTimeString') as $node) {
            if (!str_contains($html, DateTimeImmutable::createFromFormat('!Ymd', $node->textContent)->format('d.m.Y'))) {
                $absent[] = 'Datum ' . $node->textContent;
            }
        }
        // Bei mehreren Steuersätzen nennt das PDF Netto und Steuer je Satz, nicht als Summe.
        $single = count($snapshot['totals']['by_rate']) === 1 ? ' | //ram:TaxTotalAmount | //ram:TaxBasisTotalAmount' : '';
        foreach ($x->query('//ram:CalculatedAmount | //ram:BasisAmount | //ram:GrandTotalAmount | //ram:SpecifiedLineTradeSettlement//ram:LineTotalAmount' . $single) as $node) {
            if (!str_contains($html, I::formatMoney((float) $node->textContent, 'EUR'))) {
                $absent[] = $node->nodeName . ' ' . $node->textContent;
            }
        }
        T::same([], $absent, $name);
    }
});

T::run('Steuerkategorien (T460-32, T460-33, T460-34)', static function () use ($cases): void {
    $of = static function (string $case, string $format = ZF) use ($cases): array {
        $x = einvXPath(CiiBuilder::build($cases[$case], $format));
        $tax = '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/';

        return [einvValue($x, $tax . 'ram:CategoryCode'), einvValue($x, $tax . 'ram:RateApplicablePercent'), einvValue($x, $tax . 'ram:ExemptionReasonCode'), einvValue($x, $tax . 'ram:ExemptionReason')];
    };
    T::same(['S', '19.00', null, null], $of('brutto-19'), 'Regelbesteuerung 19 %');
    T::same(['S', '7.00', null, null], $of('brutto-7'), 'Regelbesteuerung 7 %');
    T::same(['E', '0.00', null, I::SMALL_BUSINESS_NOTE], $of('kleinunternehmer-ustid'), 'Kleinunternehmer');
    T::same(['AE', '0.00', 'VATEX-EU-AE', I::REVERSE_CHARGE_NOTE], $of('reverse-charge-at'), 'Reverse Charge');
    T::same(['E', '0.00', null, 'Steuerfrei nach § 4 Nr. 21 UStG.'], $of('befreit-0'), '0 % mit Hinweis');

    $seller = '//ram:SellerTradeParty/';
    $x = einvXPath(CiiBuilder::build($cases['kleinunternehmer-steuernummer'], ZF));
    T::same(['12/345/67890', '12/345/67890', null], [einvValue($x, $seller . 'ram:ID'), einvValue($x, $seller . 'ram:SpecifiedTaxRegistration/ram:ID[@schemeID="FC"]'), einvValue($x, $seller . 'ram:SpecifiedTaxRegistration/ram:ID[@schemeID="VA"]')], 'nur Steuernummer: auch als Kennung des Verkäufers');
    $x = einvXPath(CiiBuilder::build($cases['kleinunternehmer-ustid'], ZF));
    T::same([null, null, 'DE123456789'], [einvValue($x, $seller . 'ram:ID'), einvValue($x, $seller . 'ram:SpecifiedTaxRegistration/ram:ID[@schemeID="FC"]'), einvValue($x, $seller . 'ram:SpecifiedTaxRegistration/ram:ID[@schemeID="VA"]')], 'nur USt-IdNr.');

    T::same(['seller.vat_id:missing'], einvFields(einvWith($cases['reverse-charge-at'], 'seller.vat_id', ''), ZF), 'Reverse Charge ohne eigene USt-IdNr. abgelehnt');
    T::same(['customer.vat_id:missing'], einvFields(einvWith($cases['reverse-charge-at'], 'customer.vat_id', ''), ZF), 'Reverse Charge ohne USt-IdNr. des Kunden abgelehnt');
    T::same(['customer.country_code:invalid'], einvFields(einvWith(einvWith($cases['reverse-charge-at'], 'customer.country_code', 'CH'), 'customer.vat_id', 'CHE123456789'), ZF), 'Reverse Charge außerhalb der EU abgelehnt');
    foreach (['EL123456789' => [], 'DE987654321' => [], 'CHE123456789' => ['customer.vat_id:invalid'], 'GB123456789' => ['customer.vat_id:invalid'], 'XI123456789' => ['customer.vat_id:invalid']] as $vatId => $expected) {
        T::same($expected, einvFields(einvWith($cases['reverse-charge-at'], 'customer.vat_id', $vatId), ZF), 'Reverse Charge an eine Adresse in der EU mit ' . $vatId);
    }
    T::same(['tax_note:missing'], einvFields(einvWith($cases['befreit-0'], 'tax_note', ''), ZF), '0 % ohne Hinweis abgelehnt');
    T::same(['seller.tax_number:missing'], einvFields(einvWith($cases['kleinunternehmer-steuernummer'], 'seller.tax_number', ''), ZF), 'weder Steuernummer noch USt-IdNr.');
    T::same(['tax_mode:invalid'], einvFields(einvWith($cases['befreit-0'], 'tax_mode', 'margin'), ZF), 'unbekannter Steuermodus abgelehnt');
});

T::run('Land (T460-35)', static function () use ($cases): void {
    foreach (['seller', 'customer'] as $party) {
        $with = static fn (string $country): array => einvWith(einvWith($cases['brutto-19'], $party . '.country_code', null), $party . '.country', $country);
        $code = static fn (string $country): ?string => einvValue(einvXPath(CiiBuilder::build($with($country), ZF)), ($party === 'seller' ? '//ram:SellerTradeParty' : '//ram:BuyerTradeParty') . '/ram:PostalTradeAddress/ram:CountryID');
        T::same(['DE', 'DE'], [$code('Deutschland'), $code('DE')], $party . ': Deutschland und DE ergeben DE');
        T::same([$party . '.country_code:missing'], einvFields($with(''), ZF), $party . ': leeres Land wird verlangt');
        T::same([$party . '.country_code:invalid'], einvFields($with('Atlantis'), ZF), $party . ': unbekanntes Land abgelehnt');
        T::same([$party . '.country_code:invalid'], einvFields(einvWith($cases['brutto-19'], $party . '.country_code', 'XX'), ZF), $party . ': nicht vergebener Code abgelehnt');
        T::same([$party . '.country_code:invalid'], einvFields(einvWith($with('Atlantis'), $party . '.country_code', ''), ZF), $party . ': leerer Code bei unbekanntem Land');
    }
});

T::run('Leistungsdatum und Zeitraum (T460-36)', static function () use ($cases): void {
    $of = static function (string $case) use ($cases): array {
        $x = einvXPath(CiiBuilder::build($cases[$case], XR));

        return [einvValue($x, '//ram:OccurrenceDateTime/udt:DateTimeString'), einvValue($x, '//ram:BillingSpecifiedPeriod/ram:StartDateTime/udt:DateTimeString'), einvValue($x, '//ram:BillingSpecifiedPeriod/ram:EndDateTime/udt:DateTimeString')];
    };
    T::same(['20270115', null, null], $of('einmalig'), 'einmalige Zahlung: Leistungsdatum');
    T::same([null, '20260701', '20270630'], $of('jahresabo-jahreswechsel'), 'Jahresabo über den Jahreswechsel: Zeitraum');
    T::same(['service_period:invalid'], einvFields(einvWith($cases['einmalig'], 'service_period.end', '2027-01-01'), ZF), 'Ende vor dem Beginn abgelehnt');
    T::same(['service_period:invalid'], einvFields(einvWith($cases['einmalig'], 'service_period', ['start' => '2027-02-30', 'end' => '2027-03-01']), ZF), 'unmögliches Datum abgelehnt');
    T::same(['service_period:missing'], einvFields(einvWith($cases['einmalig'], 'service_period', []), ZF), 'fehlender Zeitraum abgelehnt');
    T::same(['issued_at:invalid'], einvFields(einvWith($cases['einmalig'], 'issued_at', '15.01.2027'), ZF), 'Rechnungsdatum in falscher Form abgelehnt');
});

T::run('Pflichtangaben je Format (T460-37)', static function () use ($cases): void {
    $base = $cases['brutto-19'];
    foreach (['customer.buyer_reference' => 'Referenz des Leistungsempfängers (bei Behörden die Leitweg-ID)', 'seller.contact_name' => 'Ansprechpartner des Leistenden', 'seller.phone' => 'Telefon des Leistenden',
        'seller.email' => 'E-Mail des Leistenden', 'customer.email' => 'E-Mail des Leistungsempfängers'] as $field => $label) {
        foreach (['', null, "\x00 "] as $empty) {
            T::same([$label], EInvoiceRules::missing(einvWith($base, $field, $empty), XR), 'XRechnung ohne ' . $field . ' abgelehnt, Feld genannt');
        }
        $without = einvWith($base, $field, '');
        T::same([], EInvoiceRules::missing($without, ZF), 'ZUGFeRD braucht ' . $field . ' nicht');
        T::same([], einvSchemaErrors(CiiBuilder::build($without, ZF), EINV_SCHEMA), 'ZUGFeRD ohne ' . $field . ' ist gültig');
    }
    T::same(['seller.phone:invalid'], einvFields(einvWith($base, 'seller.phone', '12'), XR), 'Telefon mit zwei Ziffern abgelehnt');
    foreach ([ZF, XR] as $format) {
        foreach (['seller.name', 'seller.street', 'seller.zip', 'seller.city', 'customer.street', 'customer.zip', 'customer.city', 'number', 'issued_at'] as $field) {
            T::same([$field . ':missing'], einvFields(einvWith($base, $field, ''), $format), $format . ' ohne ' . $field . ' abgelehnt');
        }
        T::same(['customer.name:missing'], einvFields(einvWith(einvWith($base, 'customer.name', ''), 'customer.company', ''), $format), $format . ' ohne Namen des Kunden abgelehnt');
        foreach (['seller.vat_id' => '123456789', 'customer.vat_id' => 'QQ123456789', 'seller.email' => 'keine Adresse', 'customer.email' => 'a@b@c', 'type' => 'deposit'] as $field => $value) {
            T::same([$field . ':invalid'], einvFields(einvWith($base, $field, $value), $format), $format . ': falsche Angabe in ' . $field);
        }
    }
    T::same(['cancels:missing'], einvFields(einvWith($cases['storno-brutto-19'], 'cancels.number', ''), ZF), 'Storno ohne Verweis abgelehnt');

    // Gleiche Bezeichnung wie in der vorhandenen Prüfung, damit eine Angabe nicht zweimal in der Meldung steht.
    foreach (['seller.name', 'seller.street', 'seller.zip', 'seller.city', 'customer.street', 'customer.zip', 'customer.city', 'number', 'issued_at', 'service_period'] as $field) {
        $snapshot = einvWith($base, $field, $field === 'service_period' ? [] : '');
        T::same(I::missingMandatoryFields($snapshot), EInvoiceRules::missing($snapshot, ZF), 'Bezeichnung wie InvoiceService: ' . $field);
    }
    T::same(I::missingMandatoryFields(einvWith($cases['reverse-charge-at'], 'customer.vat_id', '')), EInvoiceRules::missing(einvWith($cases['reverse-charge-at'], 'customer.vat_id', ''), ZF), 'Bezeichnung wie InvoiceService: Reverse Charge');

    $seller = EInvoiceRules::sellerProblems([], XR, I::TAX_STANDARD);
    T::same(['seller.name', 'seller.street', 'seller.zip', 'seller.city', 'seller.country_code', 'seller.tax_number', 'seller.email', 'seller.contact_name', 'seller.phone'], array_column($seller, 'field'), 'Prüfung nur des Absenders, leer');
    T::same([], EInvoiceRules::sellerProblems($base['seller'], XR, I::TAX_STANDARD), 'Prüfung nur des Absenders, vollständig');
});

T::run('Meldungen enthalten keine Inhalte (S460-14)', static function () use ($cases): void {
    $snapshot = $cases['brutto-19'];
    foreach (['seller', 'customer', 'service_period', 'cancels'] as $part) {
        foreach ($snapshot[$part] ?? [] as $key => $value) {
            $snapshot[$part][$key] = 'geheim@@geheim';
        }
    }
    foreach (['number', 'type', 'tax_mode', 'issued_at'] as $key) {
        $snapshot[$key] = 'geheim@@geheim';
    }
    $snapshot['totals']['currency'] = 'geheim';
    try {
        CiiBuilder::build($snapshot, XR);
        T::check(false, 'Erzeuger lehnt ab');
    } catch (DomainException $e) {
        T::check(!str_contains($e->getMessage(), 'geheim') && str_contains($e->getMessage(), 'Währung'), 'Ausnahme nennt nur Felder', $e->getMessage());
    }
    T::check(!str_contains((string) json_encode(EInvoiceRules::problems($snapshot, XR)), 'geheim'), 'Liste nennt nur Felder');
});

T::run('Summen und Nachlass: widersprüchliche Angaben abgelehnt (T460-85)', static function () use ($cases): void {
    $base = $cases['brutto-19'];
    $storno = $cases['storno-brutto-19'];
    $discount = $cases['rabatt-19'];
    foreach ([
        'Steuer 3,00 auf 8,39' => einvWith(einvWith(einvWith($base, 'totals.tax', 3.0), 'totals.gross', 11.39), 'totals.by_rate.0.tax', 3.0),
        'Brutto passt nicht' => einvWith($base, 'totals.gross', 10.0),
        'Position passt nicht zur Summe' => einvWith(einvWith($base, 'items.0.net', 8.0), 'items.0.unit_net', 8.0),
        'Menge passt nicht zum Betrag' => einvWith($base, 'items.0.quantity', 2),
        'Steuersatz der Position fehlt in der Summe' => einvWith($base, 'items.0.tax_rate', 7.0),
        'Rechnung mit negativem Betrag' => ['type' => I::TYPE_INVOICE] + $storno,
        'Storno mit positivem Betrag' => ['type' => I::TYPE_CANCELLATION, 'cancels' => $storno['cancels']] + $base,
        'Steuer als Kleinunternehmer' => ['tax_mode' => I::TAX_SMALL_BUSINESS] + $base,
        'zwei Summen zum selben Satz' => einvWith($base, 'totals.by_rate', [$base['totals']['by_rate'][0], $base['totals']['by_rate'][0]]),
        'keine Position' => einvWith($base, 'items', []),
        'Position ohne Text' => einvWith($base, 'items.0.description', "\x01"),
        'Betrag fehlt' => einvWith($base, 'totals.net', null),
        'Betrag als Text' => einvWith($base, 'totals.net', '8,39'),
        'fremde Währung' => einvWith($base, 'totals.currency', 'USD'),
        'Zahlung passt nicht zum Betrag' => einvWith($base, 'payment.due', 1.0),
        'unbekannte Zahlungsart' => einvWith($base, 'payment.means', '48'),
        'Nachlass ohne regulären Preis' => einvWith($discount, 'items.0.regular_net', null),
        'Nachlass rechnerisch falsch' => einvWith($discount, 'items.0.discount', 10.0),
        'negativer Nachlass' => einvWith(einvWith($discount, 'items.0.discount', -20.0), 'items.0.regular_net', 60.0),
    ] as $label => $snapshot) {
        T::check(EInvoiceRules::missing($snapshot, ZF) !== [], $label . ' abgelehnt');
    }

    $line = '//ram:IncludedSupplyChainTradeLineItem/';
    foreach (['rabatt-19' => ['100.00', '20.00', '80.00', '1', '80.00'], 'storno-rabatt-19' => ['100.00', '20.00', '80.00', '-1', '-80.00']] as $case => $expected) {
        $x = einvXPath(CiiBuilder::build($cases[$case], XR));
        T::same($expected, [einvValue($x, $line . '/ram:GrossPriceProductTradePrice/ram:ChargeAmount'), einvValue($x, $line . '/ram:ActualAmount'), einvValue($x, $line . '/ram:NetPriceProductTradePrice/ram:ChargeAmount'),
            einvValue($x, $line . '/ram:BilledQuantity'), einvValue($x, $line . '/ram:LineTotalAmount')], $case . ': Preis vor Nachlass, Nachlass, Preis, Menge, Betrag');
    }
});

T::run('Zahlungsarten (T460-38)', static function () use ($cases): void {
    $of = static function (string $case) use ($cases): array {
        $x = einvXPath(CiiBuilder::build($cases[$case], ZF));
        $means = '//ram:SpecifiedTradeSettlementPaymentMeans/';

        return [einvValue($x, $means . 'ram:TypeCode'), einvValue($x, $means . 'ram:Information'), einvValue($x, $means . '/ram:IBANID'), einvValue($x, '//ram:TotalPrepaidAmount'), einvValue($x, '//ram:DuePayableAmount')];
    };
    T::same(['58', 'Überweisung', 'DE02120300000000202051', '119.00', '0.00'], $of('zahlung-rechnung-iban'), 'Rechnungskauf mit IBAN');
    T::same(['ZZZ', 'Überweisung', null, '119.00', '0.00'], $of('zahlung-rechnung-ohne-iban'), 'Rechnungskauf ohne IBAN');
    T::same(['ZZZ', 'Kreditkarte (Stripe)', null, '9.99', '0.00'], $of('brutto-19'), 'Stripe');
    T::same(['ZZZ', 'Online-Zahlung (Mollie)', null, '119.00', '0.00'], $of('zahlung-mollie'), 'Mollie');
    T::same(['ZZZ', 'PayPal', null, '119.00', '0.00'], $of('zahlung-paypal'), 'PayPal');
    T::same(['ZZZ', 'Storno, keine Zahlung erforderlich', null, '0.00', '-119.00'], $of('storno-zahlung-rechnung-iban'), 'Storno: negativer Betrag, keine Zahlungsaufforderung');

    $transfer = $cases['zahlung-rechnung-iban'];
    T::same(['seller.iban:invalid'], einvFields(einvWith($transfer, 'seller.iban', 'DE03120300000000202051'), ZF), 'falsche Prüfziffer abgelehnt');
    T::same(['seller.iban:missing'], einvFields(einvWith($transfer, 'seller.iban', ''), ZF), 'Überweisung ohne IBAN abgelehnt');
    T::same(['seller.bic:invalid'], einvFields(einvWith($transfer, 'seller.bic', 'XY'), ZF), 'falsche BIC abgelehnt');
    T::same([], einvFields(einvWith($cases['brutto-19'], 'seller.iban', 'falsch'), ZF), 'bei Kartenzahlung spielt die IBAN keine Rolle');
    T::same([true, true, true, false, false, false], array_map(EInvoiceRules::isIban(...), ['DE02 1203 0000 0000 2020 51', 'at611904300234573201', 'CH9300762011623852957', 'DE0212030000000020205', 'DE02120300000000202052', '']), 'IBAN: Länge und Prüfziffern');
});

T::run('Text: nichts ändert die Struktur, nur verbotene Zeichen fehlen (T460-40, S460-01)', static function () use ($cases): void {
    $shape = static function (string $xml): array {
        $names = [];
        foreach (einvXPath($xml)->query('//*') as $node) {
            $names[] = $node->nodeName;
        }

        return $names;
    };
    foreach ([ZF, XR] as $format) {
        $xml = CiiBuilder::build($cases['sonderzeichen'], $format);
        T::same($shape(CiiBuilder::build($cases['netto-19'], $format)), $shape($xml), $format . ': gleiche Elemente wie ohne Sonderzeichen');
        $x = einvXPath($xml);
        T::same("<b>Beispiel</b> & \"Söhne\" ]]> 'KG'", einvValue($x, '//ram:BuyerTradeParty/ram:Name'), $format . ': Firma bis auf das Steuerzeichen unverändert');
        T::same('Straße <!-- 1 -->', einvValue($x, '//ram:BuyerTradeParty//ram:LineOne'), $format . ': Kommentar bleibt Text');
        T::same($cases['sonderzeichen']['items'][0]['description'], einvValue($x, '//ram:SpecifiedTradeProduct/ram:Name'), $format . ': Beschreibung mit 300 Zeichen ungekürzt');
        T::same(300, mb_strlen((string) einvValue($x, '//ram:SpecifiedTradeProduct/ram:Name')), $format . ': 300 Zeichen');
        T::same('王小明 🎉', einvValue(einvXPath(CiiBuilder::build($cases['schriften'], $format)), '//ram:BuyerTradeParty/ram:DefinedTradeContact/ram:PersonName'), $format . ': Zeichen außerhalb der PDF-Schrift bleiben');
    }
    $all = '';
    for ($code = 0; $code < 0x20; $code++) {
        $all .= chr($code);
    }
    T::same("a\t\n\nb", CiiBuilder::text('a' . $all . 'b'), 'Steuerzeichen entfernt, Tabulator und Zeilenende bleiben');
    T::same('ab', CiiBuilder::text("a\u{FFFE}\u{FFFF}b"), 'Nichtzeichen entfernt');
    T::same("Zeile 1\nZeile 2", CiiBuilder::text(" Zeile 1\r\nZeile 2\r\n"), 'Zeilenenden vereinheitlicht');
    T::same('a?b', CiiBuilder::text("a\xC3b"), 'ungültiges UTF-8 ersetzt');
    T::same(['', '', '42'], [CiiBuilder::text(null), CiiBuilder::text(['x']), CiiBuilder::text(42)], 'andere Typen');
    T::same(['0.00', '-8.39', '1000.00', '0.00'], array_map(CiiBuilder::amount(...), [-0.001, -8.39, 1000, null]), 'Beträge als feste Zeichenketten');
    foreach (glob(__DIR__ . '/fixtures/[xz]*/*.xml') ?: [] as $file) {
        $empty = [];
        foreach (einvXPath((string) file_get_contents($file))->query('//*[not(*) and normalize-space() = ""]') as $node) {
            $empty[] = $node->nodeName;
        }
        T::check($empty === [] || $empty === ['ram:ApplicableHeaderTradeDelivery'], basename(dirname($file)) . '/' . basename($file) . ': keine leeren Elemente', implode(', ', $empty));
    }
});

T::run('Storno (T460-50, Dienstebene)', static function () use ($cases): void {
    $x = einvXPath(CiiBuilder::build($cases['storno-brutto-19'], XR));
    T::same(['384', 'RE-2027-00042', '20270115', '-1', '8.39', '-9.99'], [einvValue($x, '//rsm:ExchangedDocument/ram:TypeCode'), einvValue($x, '//ram:InvoiceReferencedDocument/ram:IssuerAssignedID'),
        einvValue($x, '//ram:InvoiceReferencedDocument//qdt:DateTimeString'), einvValue($x, '//ram:BilledQuantity'), einvValue($x, '//ram:NetPriceProductTradePrice/ram:ChargeAmount'), einvValue($x, '//ram:GrandTotalAmount')], 'Typ, Verweis, Menge −1, positiver Preis, negative Summe');
    T::same('Grund: Bestellung widerrufen', $x->query('//rsm:ExchangedDocument/ram:IncludedNote')->item(1)?->textContent !== null ? trim($x->query('//rsm:ExchangedDocument/ram:IncludedNote')->item(1)->textContent) : null, 'Grund als Hinweis');
    T::same([], EInvoiceRules::missing($cases['storno-alte-rechnung'], ZF), 'Storno zu einem Snapshot aus 4.5.4 möglich');
});

T::run('Entscheidung über das Format, jede Zeile des Katalogs (T460-20, T460-21, T460-34, T460-83)', static function () use ($cases): void {
    $decide = static function (array $snapshot, string $mode, string $wish = '', string $xrechnung = '1', string $choice = ''): string {
        $d = EInvoicePolicy::decide($snapshot, ['einvoice_mode' => $mode, 'einvoice_allow_xrechnung' => $xrechnung], $wish, $choice);

        return ($d['blocked'] ? 'gesperrt' : ($d['format'] ?: 'pdf')) . ':' . $d['reason'];
    };
    $austria = ['country' => 'AT', 'country_code' => 'AT'];
    $private = ['company' => '', 'type' => 'private'];
    $reverse = ['tax_mode' => I::TAX_REVERSE_CHARGE];
    // Lage => [Snapshot, „Geschäftskunden“, „Alle“]
    $table = [
        'Unternehmen, DE, Regelbesteuerung' => [$cases['netto-19'], 'zugferd:business', 'zugferd:business'],
        'Privatperson' => [$cases['privatperson'], 'pdf:private', 'zugferd:all_customers'],
        'Privatperson im Ausland' => [$cases['privatperson-at-19'], 'pdf:abroad', 'zugferd:all_customers'],
        'Unternehmen im Ausland, 19 %, ohne USt-IdNr.' => [einvSnapshot(100.0, 19.0, 19.0, ['customer' => $austria]), 'pdf:abroad', 'zugferd:all_customers'],
        'Ausland mit USt-IdNr. und Steuer' => [einvSnapshot(100.0, 19.0, 19.0, ['customer' => $austria + ['vat_id' => 'ATU12345678']]), 'pdf:abroad_vat_taxed', 'gesperrt:abroad_vat_taxed'],
        'Reverse Charge Österreich' => [$cases['reverse-charge-at'], 'pdf:abroad', 'zugferd:all_customers'],
        'Reverse Charge Schweiz' => [einvSnapshot(100.0, 0.0, 0.0, $reverse + ['customer' => ['country' => 'CH', 'country_code' => 'CH', 'vat_id' => 'CHE123456789']]), 'pdf:abroad', 'gesperrt:abroad_tax_unclear'],
        'Absender Kleinunternehmer' => [$cases['kleinunternehmer-ustid'], 'pdf:small_business', 'zugferd:business'],
        '0 % ohne Hinweis' => [einvSnapshot(100.0, 0.0, 0.0), 'gesperrt:tax_note_missing', 'gesperrt:tax_note_missing'],
        '0 % mit Hinweis' => [$cases['befreit-0'], 'zugferd:business', 'zugferd:business'],
        'Kleinbetrag ohne Adresse' => [einvSnapshot(100.0, 19.0, 19.0, ['small_amount' => true]), 'pdf:small_amount', 'pdf:small_amount'],
        'Unternehmen ohne Land' => [einvSnapshot(100.0, 19.0, 19.0, ['customer' => ['country' => '', 'country_code' => '']]), 'zugferd:business', 'zugferd:business'],
    ];
    foreach ($table as $name => [$snapshot, $business, $all]) {
        T::same([$business, $all, 'pdf:off'], [$decide($snapshot, 'business'), $decide($snapshot, 'all'), $decide($snapshot, 'off')], $name);
    }
    foreach (['business', 'all'] as $mode) {
        T::same(['xrechnung:customer_wish', 'zugferd:business', 'zugferd:business'], [$decide($cases['netto-19'], $mode, XR), $decide($cases['netto-19'], $mode, XR, '0'), $decide($cases['netto-19'], $mode, 'irgendwas')], $mode . ': Wunsch nach XRechnung, nur wenn erlaubt');
        $noReference = einvWith($cases['netto-19'], 'customer.buyer_reference', '');
        T::same(['xrechnung:customer_wish', true], [$decide($noReference, $mode, XR), EInvoiceRules::missing($noReference, XR) !== []], $mode . ': ohne Referenz lehnen die Regeln ab, kein Wechsel zu ZUGFeRD');
    }
    T::same(['pdf:private', 'zugferd:all_customers'], [$decide($cases['privatperson'], 'business', XR), $decide($cases['privatperson'], 'all', XR)], 'Wunsch einer Privatperson ohne Wirkung');
    T::same(['pdf:off', 'pdf:off'], [$decide($cases['netto-19'], ''), $decide($cases['netto-19'], 'immer')], 'unbekannte Einstellung zählt als aus');
    T::same(['pdf:manual', 'zugferd:manual', 'xrechnung:manual', 'zugferd:manual'], [$decide($cases['netto-19'], 'all', '', '1', 'pdf'), $decide($cases['privatperson'], 'business', '', '1', ZF), $decide($cases['netto-19'], 'off', '', '0', XR),
        $decide($table['Ausland mit USt-IdNr. und Steuer'][0], 'all', '', '1', ZF)], 'Auswahl der Verwaltung geht vor');
    try {
        $decide($cases['netto-19'], 'all', '', '1', 'docx');
        T::check(false, 'unbekannte Auswahl abgelehnt');
    } catch (InvalidArgumentException) {
        T::check(true, 'unbekannte Auswahl abgelehnt');
    }
});

T::run('Grund in Worten', static function (): void {
    $text = static fn (string $format, string $reason, string $country = 'AT'): string => EInvoicePolicy::text($format, $reason, ['country' => $country, 'country_code' => $country]);
    T::same(['PDF, weil Kunde in Österreich', 'PDF, weil Kunde in der Schweiz', 'PDF, weil Kunde in den Niederlanden', 'PDF, weil Kunde im Ausland', 'PDF, weil Privatperson', 'ZUGFeRD, weil Geschäftskunde in Deutschland', 'XRechnung, weil vom Kunden gewünscht', 'PDF, von der Verwaltung gewählt', ''], [
        $text('', 'abroad'), $text('', 'abroad', 'CH'), $text('', 'abroad', 'NL'), $text('', 'abroad', ''), $text('', 'private'), $text(ZF, 'business'), $text(XR, 'customer_wish'), $text('', 'manual'), $text('', 'off')], 'kurze Sätze');
    $silent = [];
    foreach ((new ReflectionClass(EInvoicePolicy::class))->getConstants() as $name => $value) {
        if (str_starts_with($name, 'REASON_') && $name !== 'REASON_OFF' && $text('', $value) === '') {
            $silent[] = $name;
        }
    }
    T::same([], $silent, 'jeder Grund hat einen Text');
    T::same(['abroad_vat_taxed'], array_values(array_filter(['abroad', 'abroad_vat_taxed', 'private', 'manual', ''], EInvoicePolicy::needsAttention(...))), 'Hinweis in der Liste nur bei Steuer trotz USt-IdNr.');
});

T::run('Prüfwerkzeuge bleiben draußen (S460-02, S460-17)', static function (): void {
    $root = dirname(__DIR__, 2);
    $found = [];
    foreach ([$root . '/CMS', __DIR__] as $folder) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($files as $file) {
            if (in_array(strtolower($file->getExtension()), ['jar', 'whl', 'xslt', 'sch'], true)) {
                $found[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }
    T::same([], $found, 'kein Prüfprogramm und keine fremden Regeln im Projekt');
    $tools = json_decode((string) file_get_contents(__DIR__ . '/werkzeuge.json'), true);
    $readme = (string) file_get_contents(__DIR__ . '/README.md');
    foreach ($tools as $name => $tool) {
        T::check(preg_match('/^[0-9a-f]{64}$/', $tool['sha256']) === 1 && str_contains($readme, $tool['sha256']) && str_contains($readme, $name), $name . ': Version und Prüfsumme in der README');
    }
    foreach (glob(ABSPATH . 'core/Services/Payments/EInvoice/*.php') ?: [] as $file) {
        $source = (string) file_get_contents($file);
        T::check(preg_match('/loadXML|->load\(|simplexml|curl_|https?:\/\/(?!www\.w3\.org\/2000\/xmlns)/i', $source) === 0, basename($file) . ': liest kein fremdes XML und ruft nichts ab');
        T::check(str_contains($source, 'declare(strict_types=1);') && str_contains($source, "defined('ABSPATH')"), basename($file) . ': Schutz am Anfang');
    }
});

T::finish();
