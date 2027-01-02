<?php
declare(strict_types=1);

namespace CMS\Services\Payments\EInvoice;

use CMS\Services\Payments\InvoiceService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Erzeugt das XML der E-Rechnung (4.6.0) in der Syntax UN/CEFACT Cross Industry Invoice (CII, D16B) für ZUGFeRD im Profil EN 16931 und für
 * XRechnung. Quelle ist allein der Snapshot: gleicher Snapshot und gleiches Format ergeben gleiche Bytes.
 *
 * Aufgebaut wird nur über DOM-Knoten. Text aus Bestellung oder Einstellungen kann die Struktur deshalb nicht verändern (S460-01). Beträge
 * sind feste Zeichenketten mit zwei Nachkommastellen. Leere Angaben ergeben kein Element; einzige Ausnahme ist
 * `ApplicableHeaderTradeDelivery`, das Schema verlangt es auch ohne Inhalt.
 *
 * Nummern in Klammern (BT, BG) sind die Felder der Norm EN 16931.
 */
final class CiiBuilder
{
    private const NS = [
        'rsm' => 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100',
        'ram' => 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100',
        'qdt' => 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100',
        'udt' => 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100',
    ];

    private const TYPE_CODES = [InvoiceService::TYPE_INVOICE => '380', InvoiceService::TYPE_CANCELLATION => '384'];
    private const DEFAULT_UNIT = 'C62';

    private \DOMDocument $dom;

    /** @param array<string, mixed> $snapshot */
    private function __construct(private array $snapshot, private string $format)
    {
        $this->dom = new \DOMDocument('1.0', 'UTF-8');
        $this->dom->formatOutput = true;
    }

    /**
     * XML zu einem Snapshot mit Nummer (Aufbau: EInvoiceProfile).
     *
     * @param array<string, mixed> $snapshot
     * @throws \InvalidArgumentException unbekanntes Format
     * @throws \DomainException          Angaben fehlen oder sind falsch (EInvoiceRules); die Meldung nennt nur Felder
     */
    public static function build(array $snapshot, string $format): string
    {
        $missing = EInvoiceRules::missing($snapshot, $format);
        if ($missing !== []) {
            throw new \DomainException('Angaben für die E-Rechnung fehlen: ' . implode(', ', $missing) . '.');
        }

        return (new self($snapshot, $format))->render();
    }

    /**
     * Text für das XML: gültiges UTF-8, ohne die in XML 1.0 verbotenen Zeichen, Zeilenenden als `\n`, außen ohne Leerraum. Sonst unverändert.
     */
    public static function text(mixed $value): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub(is_scalar($value) ? (string) $value : '', 'UTF-8'));

        return trim((string) preg_replace('/[^\x{9}\x{A}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]+/u', '', $text));
    }

    /** Kennung ohne Leerraum in Großbuchstaben (IBAN, BIC, USt-IdNr.). */
    public static function compact(mixed $value): string
    {
        return strtoupper((string) preg_replace('/\s+/u', '', self::text($value)));
    }

    /** Betrag als feste Zeichenkette mit Punkt und zwei Stellen, unabhängig von der Sprache des Servers. */
    public static function amount(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /** Steuersatz in Prozent, gleiche Form wie Beträge. */
    public static function rate(mixed $value): string
    {
        return self::amount($value);
    }

    /** `JJJJ-MM-TT` (auch mit Uhrzeit dahinter) → `JJJJMMTT`, null bei einem ungültigen Datum. */
    public static function date(string $value): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[ T])/', $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return $m[1] . $m[2] . $m[3];
    }

    private function render(): string
    {
        $root = $this->dom->createElementNS(self::NS['rsm'], 'rsm:CrossIndustryInvoice');
        foreach (['ram', 'qdt', 'udt'] as $prefix) {
            $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:' . $prefix, self::NS[$prefix]);
        }
        $this->dom->appendChild($root);

        $context = $this->group($root, 'rsm:ExchangedDocumentContext');
        if (EInvoiceProfile::process($this->format) !== '') {
            $this->leaf($this->group($context, 'ram:BusinessProcessSpecifiedDocumentContextParameter'), 'ram:ID', EInvoiceProfile::process($this->format)); // BT-23
        }
        $this->leaf($this->group($context, 'ram:GuidelineSpecifiedDocumentContextParameter'), 'ram:ID', EInvoiceProfile::guideline($this->format)); // BT-24

        $document = $this->group($root, 'rsm:ExchangedDocument');
        $this->leaf($document, 'ram:ID', $this->snapshot['number']); // BT-1
        $this->leaf($document, 'ram:TypeCode', self::TYPE_CODES[$this->snapshot['type']]); // BT-3
        $this->dateTime($document, 'ram:IssueDateTime', (string) $this->snapshot['issued_at']); // BT-2
        foreach ($this->notes() as $note) {
            $this->leaf($this->group($document, 'ram:IncludedNote'), 'ram:Content', $note); // BT-22
        }

        $transaction = $this->group($root, 'rsm:SupplyChainTradeTransaction');
        foreach (array_values((array) $this->snapshot['items']) as $index => $item) {
            $this->item($transaction, $index + 1, (array) $item);
        }
        $this->agreement($transaction);
        $this->delivery($transaction);
        $this->settlement($transaction);

        return (string) $this->dom->saveXML();
    }

    /**
     * Hinweise für die ganze Rechnung, im selben Wortlaut wie im PDF. Steuer- und Zahlungshinweis haben eigene Felder.
     *
     * @return list<string>
     */
    private function notes(): array
    {
        $notes = [];
        if ($this->isCancellation()) {
            $cancels = (array) $this->snapshot['cancels'];
            $notes[] = 'Diese Stornorechnung storniert die Rechnung Nr. ' . $cancels['number'] . ' vom ' . InvoiceService::formatDate((string) $cancels['issued_at']) . '.';
            if (self::text($this->snapshot['reason'] ?? '') !== '') {
                $notes[] = 'Grund: ' . self::text($this->snapshot['reason']);
            }
        }
        if (!empty($this->snapshot['small_amount'])) {
            $notes[] = 'Kleinbetragsrechnung (§ 33 UStDV).';
        }
        $notes[] = self::text($this->snapshot['seller']['footer_note'] ?? '');

        return array_values(array_filter($notes, static fn (string $note): bool => $note !== ''));
    }

    /**
     * Position (BG-25). Ein Storno hat die Menge −1 und einen positiven Preis, denn die Norm verbietet negative Einzelpreise (BR-27).
     *
     * @param array<string, mixed> $item
     */
    private function item(\DOMElement $transaction, int $position, array $item): void
    {
        $line = $this->group($transaction, 'ram:IncludedSupplyChainTradeLineItem');
        $document = $this->group($line, 'ram:AssociatedDocumentLineDocument');
        $this->leaf($document, 'ram:LineID', (string) $position); // BT-126
        $discountLabel = self::text($item['discount_label'] ?? '');
        if (isset($item['discount']) && $discountLabel !== '') {
            // BT-127: Ein Grund direkt am Nachlass des Preises ist in EN 16931 nicht vorgesehen (CII-SR-128).
            $this->leaf($this->group($document, 'ram:IncludedNote'), 'ram:Content', 'Nachlass: ' . $discountLabel);
        }
        $this->leaf($this->group($line, 'ram:SpecifiedTradeProduct'), 'ram:Name', $item['description']); // BT-153

        $agreement = $this->group($line, 'ram:SpecifiedLineTradeAgreement');
        if (isset($item['regular_net'], $item['discount'])) {
            $gross = $this->group($agreement, 'ram:GrossPriceProductTradePrice');
            $this->leaf($gross, 'ram:ChargeAmount', self::amount($item['regular_net'])); // BT-148
            $allowance = $this->group($gross, 'ram:AppliedTradeAllowanceCharge');
            $this->leaf($this->group($allowance, 'ram:ChargeIndicator'), 'udt:Indicator', 'false');
            $this->leaf($allowance, 'ram:ActualAmount', self::amount($item['discount'])); // BT-147
        }
        $this->leaf($this->group($agreement, 'ram:NetPriceProductTradePrice'), 'ram:ChargeAmount', self::amount(abs((float) $item['unit_net']))); // BT-146

        $quantity = rtrim(rtrim(number_format((float) $item['quantity'], 4, '.', ''), '0'), '.');
        $this->leaf(
            $this->group($line, 'ram:SpecifiedLineTradeDelivery'),
            'ram:BilledQuantity', // BT-129, BT-130
            ($this->isCancellation() ? '-' : '') . $quantity,
            ['unitCode' => self::text($item['unit'] ?? '') ?: self::DEFAULT_UNIT]
        );

        $settlement = $this->group($line, 'ram:SpecifiedLineTradeSettlement');
        $tax = $this->group($settlement, 'ram:ApplicableTradeTax');
        $this->leaf($tax, 'ram:TypeCode', 'VAT');
        $this->leaf($tax, 'ram:CategoryCode', $this->category((float) ($item['tax_rate'] ?? 0))); // BT-151
        $this->leaf($tax, 'ram:RateApplicablePercent', self::rate($item['tax_rate'] ?? 0)); // BT-152
        $this->leaf($this->group($settlement, 'ram:SpecifiedTradeSettlementLineMonetarySummation'), 'ram:LineTotalAmount', self::amount($item['net'])); // BT-131
    }

    private function agreement(\DOMElement $transaction): void
    {
        $seller = (array) $this->snapshot['seller'];
        $customer = (array) $this->snapshot['customer'];
        $agreement = $this->group($transaction, 'ram:ApplicableHeaderTradeAgreement');
        $this->leaf($agreement, 'ram:BuyerReference', $customer['buyer_reference'] ?? ''); // BT-10

        // Verkäufer (BG-4)
        $party = $this->group($agreement, 'ram:SellerTradeParty');
        $vat = self::compact($seller['vat_id'] ?? '');
        $taxNumber = self::text($seller['tax_number'] ?? '');
        if ($vat === '') {
            $this->leaf($party, 'ram:ID', $taxNumber); // BT-29: Ohne USt-IdNr. kennzeichnet die Steuernummer den Verkäufer (BR-CO-26)
        }
        $this->leaf($party, 'ram:Name', $seller['name']); // BT-27
        $director = self::text($seller['managing_director'] ?? '');
        $legal = array_filter([$director !== '' ? 'Geschäftsführung: ' . $director : '', self::text($seller['register'] ?? '')], static fn (string $part): bool => $part !== '');
        $this->leaf($party, 'ram:Description', implode(' · ', $legal)); // BT-33
        $contactName = self::text($seller['contact_name'] ?? '');
        if ($contactName !== '') {
            $contact = $this->group($party, 'ram:DefinedTradeContact'); // BG-6
            $this->leaf($contact, 'ram:PersonName', $contactName); // BT-41
            if (self::text($seller['phone'] ?? '') !== '') {
                $this->leaf($this->group($contact, 'ram:TelephoneUniversalCommunication'), 'ram:CompleteNumber', $seller['phone']); // BT-42
            }
            if (self::text($seller['email'] ?? '') !== '') {
                $this->leaf($this->group($contact, 'ram:EmailURIUniversalCommunication'), 'ram:URIID', $seller['email']); // BT-43
            }
        }
        $this->address($party, $seller);
        $this->electronicAddress($party, $seller); // BT-34
        if ($taxNumber !== '') {
            $this->leaf($this->group($party, 'ram:SpecifiedTaxRegistration'), 'ram:ID', $taxNumber, ['schemeID' => 'FC']); // BT-32
        }
        if ($vat !== '') {
            $this->leaf($this->group($party, 'ram:SpecifiedTaxRegistration'), 'ram:ID', $vat, ['schemeID' => 'VA']); // BT-31
        }

        // Käufer (BG-7)
        $party = $this->group($agreement, 'ram:BuyerTradeParty');
        $company = self::text($customer['company'] ?? '');
        $person = self::text($customer['name'] ?? '');
        $this->leaf($party, 'ram:Name', $company !== '' ? $company : $person); // BT-44
        if ($company !== '' && $person !== '') {
            $this->leaf($this->group($party, 'ram:DefinedTradeContact'), 'ram:PersonName', $person); // BT-56
        }
        $this->address($party, $customer);
        $this->electronicAddress($party, $customer); // BT-49
        $vat = self::compact($customer['vat_id'] ?? '');
        if ($vat !== '') {
            $this->leaf($this->group($party, 'ram:SpecifiedTaxRegistration'), 'ram:ID', $vat, ['schemeID' => 'VA']); // BT-48
        }

        // Nummer der Bestellung im CMS: BT-14, nicht BT-13, denn der Käufer hat sie nicht vergeben.
        if (self::text($this->snapshot['order']['order_number'] ?? '') !== '') {
            $this->leaf($this->group($agreement, 'ram:SellerOrderReferencedDocument'), 'ram:IssuerAssignedID', $this->snapshot['order']['order_number']);
        }
    }

    private function delivery(\DOMElement $transaction): void
    {
        $delivery = $this->group($transaction, 'ram:ApplicableHeaderTradeDelivery');
        $period = (array) $this->snapshot['service_period'];
        if ($period['start'] === $period['end']) {
            $this->dateTime($this->group($delivery, 'ram:ActualDeliverySupplyChainEvent'), 'ram:OccurrenceDateTime', (string) $period['start']); // BT-72
        }
    }

    private function settlement(\DOMElement $transaction): void
    {
        $seller = (array) $this->snapshot['seller'];
        $totals = (array) $this->snapshot['totals'];
        $payment = (array) ($this->snapshot['payment'] ?? []) ?: EInvoiceProfile::payment($this->snapshot);
        $settlement = $this->group($transaction, 'ram:ApplicableHeaderTradeSettlement');
        $this->leaf($settlement, 'ram:InvoiceCurrencyCode', $totals['currency']); // BT-5

        $means = $this->group($settlement, 'ram:SpecifiedTradeSettlementPaymentMeans'); // BG-16
        $this->leaf($means, 'ram:TypeCode', $payment['means']); // BT-81
        $this->leaf($means, 'ram:Information', EInvoiceProfile::paymentText($this->snapshot)); // BT-82
        if ($payment['means'] === EInvoiceProfile::MEANS_TRANSFER) {
            $account = $this->group($means, 'ram:PayeePartyCreditorFinancialAccount');
            $this->leaf($account, 'ram:IBANID', self::compact($seller['iban'])); // BT-84
            $this->leaf($account, 'ram:AccountName', $seller['name']); // BT-85
            if (self::compact($seller['bic'] ?? '') !== '') {
                $this->leaf($this->group($means, 'ram:PayeeSpecifiedCreditorFinancialInstitution'), 'ram:BICID', self::compact($seller['bic'])); // BT-86
            }
        }

        foreach ((array) $totals['by_rate'] as $group) { // BG-23
            $group = (array) $group;
            $category = $this->category((float) $group['rate']);
            $tax = $this->group($settlement, 'ram:ApplicableTradeTax');
            $this->leaf($tax, 'ram:CalculatedAmount', self::amount($group['tax'])); // BT-117
            $this->leaf($tax, 'ram:TypeCode', 'VAT');
            if ($category !== 'S') {
                $this->leaf($tax, 'ram:ExemptionReason', $this->exemptionReason()); // BT-120
            }
            $this->leaf($tax, 'ram:BasisAmount', self::amount($group['net'])); // BT-116
            $this->leaf($tax, 'ram:CategoryCode', $category); // BT-118
            if ($category === 'AE') {
                $this->leaf($tax, 'ram:ExemptionReasonCode', 'VATEX-EU-AE'); // BT-121
            }
            $this->leaf($tax, 'ram:RateApplicablePercent', self::rate($group['rate'])); // BT-119
        }

        $period = (array) $this->snapshot['service_period'];
        if ($period['start'] !== $period['end']) {
            $billing = $this->group($settlement, 'ram:BillingSpecifiedPeriod'); // BG-14
            $this->dateTime($billing, 'ram:StartDateTime', (string) $period['start']); // BT-73
            $this->dateTime($billing, 'ram:EndDateTime', (string) $period['end']); // BT-74
        }
        if (self::text($this->snapshot['payment_note'] ?? '') !== '') {
            $this->leaf($this->group($settlement, 'ram:SpecifiedTradePaymentTerms'), 'ram:Description', $this->snapshot['payment_note']); // BT-20
        }

        $sum = $this->group($settlement, 'ram:SpecifiedTradeSettlementHeaderMonetarySummation'); // BG-22
        $this->leaf($sum, 'ram:LineTotalAmount', self::amount($totals['net'])); // BT-106
        $this->leaf($sum, 'ram:TaxBasisTotalAmount', self::amount($totals['net'])); // BT-109
        $this->leaf($sum, 'ram:TaxTotalAmount', self::amount($totals['tax']), ['currencyID' => (string) $totals['currency']]); // BT-110
        $this->leaf($sum, 'ram:GrandTotalAmount', self::amount($totals['gross'])); // BT-112
        $this->leaf($sum, 'ram:TotalPrepaidAmount', self::amount($payment['paid'])); // BT-113
        $this->leaf($sum, 'ram:DuePayableAmount', self::amount($payment['due'])); // BT-115

        if ($this->isCancellation()) {
            $cancels = (array) $this->snapshot['cancels'];
            $reference = $this->group($settlement, 'ram:InvoiceReferencedDocument'); // BG-3
            $this->leaf($reference, 'ram:IssuerAssignedID', $cancels['number']); // BT-25
            $this->dateTime($reference, 'ram:FormattedIssueDateTime', (string) $cancels['issued_at'], 'qdt'); // BT-26
        }
    }

    /** @param array<string, mixed> $party */
    private function address(\DOMElement $parent, array $party): void
    {
        $address = $this->group($parent, 'ram:PostalTradeAddress'); // BG-5, BG-8
        $this->leaf($address, 'ram:PostcodeCode', $party['zip']);
        $this->leaf($address, 'ram:LineOne', $party['street']);
        $this->leaf($address, 'ram:CityName', $party['city']);
        $this->leaf($address, 'ram:CountryID', EInvoiceRules::country($party));
    }

    /** @param array<string, mixed> $party */
    private function electronicAddress(\DOMElement $parent, array $party): void
    {
        if (self::text($party['email'] ?? '') !== '') {
            $this->leaf($this->group($parent, 'ram:URIUniversalCommunication'), 'ram:URIID', $party['email'], ['schemeID' => 'EM']);
        }
    }

    /** Steuerkategorie nach UNTDID 5305: S Regelsatz, E befreit, AE Steuerschuldnerschaft des Leistungsempfängers. */
    private function category(float $rate): string
    {
        return match ((string) $this->snapshot['tax_mode']) {
            InvoiceService::TAX_REVERSE_CHARGE => 'AE',
            InvoiceService::TAX_SMALL_BUSINESS => 'E',
            default => $rate > 0.0 ? 'S' : 'E',
        };
    }

    private function exemptionReason(): string
    {
        return match ((string) $this->snapshot['tax_mode']) {
            InvoiceService::TAX_REVERSE_CHARGE => InvoiceService::REVERSE_CHARGE_NOTE,
            InvoiceService::TAX_SMALL_BUSINESS => InvoiceService::SMALL_BUSINESS_NOTE,
            default => self::text($this->snapshot['tax_note'] ?? ''),
        };
    }

    private function isCancellation(): bool
    {
        return $this->snapshot['type'] === InvoiceService::TYPE_CANCELLATION;
    }

    private function group(\DOMElement $parent, string $name): \DOMElement
    {
        $element = $this->dom->createElementNS(self::NS[strstr($name, ':', true)], $name);
        $parent->appendChild($element);

        return $element;
    }

    /** @param array<string, string> $attributes */
    private function leaf(\DOMElement $parent, string $name, mixed $value, array $attributes = []): void
    {
        $text = self::text($value);
        if ($text === '') {
            return;
        }
        $element = $this->group($parent, $name);
        foreach ($attributes as $attribute => $attributeValue) {
            $element->setAttribute($attribute, $attributeValue);
        }
        $element->appendChild($this->dom->createTextNode($text));
    }

    private function dateTime(\DOMElement $parent, string $name, string $date, string $type = 'udt'): void
    {
        $this->leaf($this->group($parent, $name), $type . ':DateTimeString', self::date($date), ['format' => '102']);
    }
}
