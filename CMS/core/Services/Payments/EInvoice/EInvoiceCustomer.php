<?php
declare(strict_types=1);

namespace CMS\Services\Payments\EInvoice;

use CMS\Services\Payments\InvoiceService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Angaben des Kunden zur E-Rechnung (4.6.0): Kundentyp, USt-IdNr., Referenz und Wunschformat.
 *
 * Der Bestellablauf (`orders.php`) prüft die Eingaben mit fromInput() und legt das Ergebnis in `orders.contact_data` ab, immer alle vier
 * Schlüssel zusammen; Verlängerungen kopieren das Feld. forOrder() liest sie wieder und leitet bei älteren Bestellungen den Kundentyp aus
 * der Firma ab. Keine dieser Angaben ändert Preis oder Steuer der Bestellung (D46-17).
 */
final class EInvoiceCustomer
{
    public const BUSINESS = 'business';
    public const PRIVATE = 'private';
    public const TYPES = [self::BUSINESS, self::PRIVATE];

    /** Herkunft des Kundentyps (`customer.type_source` im Snapshot): vom Kunden angegeben, abgeleitet, in der Verwaltung gewählt. */
    public const SOURCE_GIVEN = 'given';
    public const SOURCE_DERIVED = 'derived';
    public const SOURCE_MANUAL = 'manual';

    /** Schlüssel in `orders.contact_data`. */
    public const CONTACT_KEYS = ['customer_type', 'vat_id', 'buyer_reference', 'einvoice_format'];

    public const REFERENCE_MAX_LENGTH = 100;

    /**
     * Muster und Beispiel der USt-IdNr. je Ländervorsatz: EU-Staaten, Nordirland (XI) und die Schweiz. Griechenland verwendet EL.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const VAT_PATTERNS = [
        'AT' => ['U\d{8}', 'ATU12345678'],
        'BE' => ['[01]\d{9}', 'BE0123456789'],
        'BG' => ['\d{9,10}', 'BG123456789'],
        'CH' => ['E\d{9}(?:MWST|TVA|IVA)?', 'CHE123456789MWST'],
        'CY' => ['\d{8}[A-Z]', 'CY12345678X'],
        'CZ' => ['\d{8,10}', 'CZ12345678'],
        'DE' => ['[1-9]\d{8}', 'DE123456789'],
        'DK' => ['\d{8}', 'DK12345678'],
        'EE' => ['\d{9}', 'EE123456789'],
        'EL' => ['\d{9}', 'EL123456789'],
        'ES' => ['(?:[A-Z]\d{7}[A-Z0-9]|\d{8}[A-Z])', 'ESX12345678'],
        'FI' => ['\d{8}', 'FI12345678'],
        'FR' => ['[A-HJ-NP-Z0-9]{2}\d{9}', 'FR12345678901'],
        'HR' => ['\d{11}', 'HR12345678901'],
        'HU' => ['\d{8}', 'HU12345678'],
        'IE' => ['(?:\d{7}[A-W][A-I]?|\d[A-Z+*]\d{5}[A-W])', 'IE1234567WA'],
        'IT' => ['\d{11}', 'IT12345678901'],
        'LT' => ['(?:\d{9}|\d{12})', 'LT123456789'],
        'LU' => ['\d{8}', 'LU12345678'],
        'LV' => ['\d{11}', 'LV12345678901'],
        'MT' => ['\d{8}', 'MT12345678'],
        'NL' => ['\d{9}B\d{2}', 'NL123456789B01'],
        'PL' => ['\d{10}', 'PL1234567890'],
        'PT' => ['\d{9}', 'PT123456789'],
        'RO' => ['\d{2,10}', 'RO1234567890'],
        'SE' => ['\d{12}', 'SE123456789001'],
        'SI' => ['\d{8}', 'SI12345678'],
        'SK' => ['\d{10}', 'SK1234567890'],
        'XI' => ['(?:\d{9}|\d{12}|(?:GD|HA)\d{3})', 'XI123456789'],
    ];

    private function __construct()
    {
    }

    /** USt-IdNr. ohne Leerzeichen, Punkte und Striche, in Großbuchstaben. Geprüft wird hier nichts. */
    public static function normalizeVatId(string $vatId): string
    {
        return mb_strtoupper((string) preg_replace('/[\p{Z}\p{C}.\p{Pd}]+/u', '', $vatId), 'UTF-8');
    }

    /** Passt die vereinheitlichte Nummer zum Muster ihres Landes? Ob es sie gibt, fragt das CMS nirgends ab (D46-16). */
    public static function isVatId(string $vatId): bool
    {
        $pattern = self::VAT_PATTERNS[substr($vatId, 0, 2)][0] ?? null;

        return $pattern !== null && preg_match('/^' . $pattern . '$/D', substr($vatId, 2)) === 1;
    }

    /** Beispiel für das Land, mit dem die Nummer beginnt; leer bei fehlendem oder unbekanntem Vorsatz. */
    public static function vatIdExample(string $vatId): string
    {
        return self::VAT_PATTERNS[substr($vatId, 0, 2)][1] ?? '';
    }

    /**
     * Kann der Bestellablauf XRechnung anbieten? Nicht bei „Für Geschäftskunden in Deutschland“ und Kleinunternehmern als Absender:
     * Dort entsteht ein einfaches PDF, der Wunsch liefe ins Leere.
     *
     * @param array<string, string> $settings InvoiceService::settings()
     */
    public static function offersXrechnung(array $settings): bool
    {
        return ($settings['einvoice_mode'] ?? InvoiceService::EINVOICE_OFF) !== InvoiceService::EINVOICE_OFF
            && ($settings['einvoice_allow_xrechnung'] ?? '0') === '1'
            && !($settings['einvoice_mode'] === InvoiceService::EINVOICE_BUSINESS && ($settings['tax_mode'] ?? '') === InvoiceService::TAX_SMALL_BUSINESS);
    }

    /**
     * Eingaben des Bestellablaufs prüfen. Was nur Unternehmen angeben, zählt bei Privatpersonen nicht: `contact` enthält es dann leer,
     * auch wenn es mitgeschickt wurde (ohne JavaScript sind die Felder immer sichtbar).
     *
     * `errors` nennt je Feld den Sprachschlüssel der Meldung und deren Platzhalter.
     *
     * @param array{customer_type?: string, company?: string, vat_id?: string, buyer_reference?: string, xrechnung?: string} $input
     * @param string $country Ländercode der Rechnungsadresse
     * @return array{contact: array{company: string, customer_type: string, vat_id: string, buyer_reference: string, einvoice_format: string}, errors: array<string, array{0: string, 1: array<string, string>}>}
     */
    public static function fromInput(array $input, string $country, bool $xrechnungOffered): array
    {
        $contact = ['company' => '', 'customer_type' => '', 'vat_id' => '', 'buyer_reference' => '', 'einvoice_format' => ''];
        $type = $input['customer_type'] ?? '';
        if (!in_array($type, self::TYPES, true)) {
            return ['contact' => $contact, 'errors' => ['customer_type' => ['checkout.einvoice.error.type', []]]];
        }
        $contact['customer_type'] = $type;
        if ($type === self::PRIVATE) {
            return ['contact' => $contact, 'errors' => []];
        }

        $errors = [];
        $contact['company'] = trim($input['company'] ?? '');
        if ($contact['company'] === '') {
            $errors['company'] = ['checkout.einvoice.error.company', []];
        }
        $contact['vat_id'] = self::normalizeVatId($input['vat_id'] ?? '');
        if ($contact['vat_id'] !== '' && !self::isVatId($contact['vat_id'])) {
            $example = self::vatIdExample($contact['vat_id']);
            $errors['vat_id'] = $example === '' ? ['checkout.einvoice.error.vat_prefix', []] : ['checkout.einvoice.error.vat_format', ['{example}' => $example]];
        }
        $contact['buyer_reference'] = trim($input['buyer_reference'] ?? '');
        if (mb_strlen($contact['buyer_reference']) > self::REFERENCE_MAX_LENGTH) {
            $errors['buyer_reference'] = ['checkout.einvoice.error.reference_length', ['{max}' => (string) self::REFERENCE_MAX_LENGTH]];
        }
        if (($input['xrechnung'] ?? '') !== '') {
            if (!$xrechnungOffered) {
                $errors['xrechnung'] = ['checkout.einvoice.error.xrechnung_off', []];
            } elseif ($country !== 'DE') {
                $errors['xrechnung'] = ['checkout.einvoice.error.xrechnung_country', []];
            } else {
                $contact['einvoice_format'] = EInvoiceProfile::XRECHNUNG;
                if ($contact['buyer_reference'] === '') {
                    $errors['buyer_reference'] = ['checkout.einvoice.error.reference_required', []];
                }
            }
        }

        return ['contact' => $contact, 'errors' => $errors];
    }

    /**
     * Angaben einer gespeicherten Bestellung. Ohne gültigen `customer_type` (vor 4.6.0, E-Rechnung aus, Bestellung eines Plugins)
     * zählt eine Bestellung mit Firma als Unternehmen, sonst als Privatperson; `type_source` ist dann `derived` (D46-08).
     *
     * @param object|array<string, mixed> $order Zeile aus `orders`
     * @return array{type: string, type_source: string, vat_id: string, buyer_reference: string, einvoice_format: string}
     */
    public static function forOrder(object|array $order): array
    {
        $order = (array) $order;
        $contact = json_decode((string) ($order['contact_data'] ?? ''), true);
        $contact = is_array($contact) ? $contact : [];
        $text = static fn (string $key): string => is_scalar($contact[$key] ?? null) ? trim((string) $contact[$key]) : '';
        $given = in_array($text('customer_type'), self::TYPES, true);
        $company = trim((string) ($order['company'] ?? '')) ?: $text('company');

        return [
            'type' => $given ? $text('customer_type') : ($company !== '' ? self::BUSINESS : self::PRIVATE),
            'type_source' => $given ? self::SOURCE_GIVEN : self::SOURCE_DERIVED,
            'vat_id' => self::normalizeVatId($text('vat_id')),
            'buyer_reference' => mb_substr($text('buyer_reference'), 0, self::REFERENCE_MAX_LENGTH),
            'einvoice_format' => EInvoiceProfile::isFormat($text('einvoice_format')) ? $text('einvoice_format') : '',
        ];
    }
}
