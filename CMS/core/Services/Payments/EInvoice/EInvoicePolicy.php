<?php
declare(strict_types=1);

namespace CMS\Services\Payments\EInvoice;

use CMS\Services\Payments\InvoiceService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Entscheidung über das Format einer Rechnung (4.6.0), die einzige Stelle dafür. decide() liest den Snapshot, die Einstellungen und den
 * Wunsch des Kunden und liefert Format und Grund. Ob die Angaben für das Format reichen, prüft danach EInvoiceRules; fehlt etwas,
 * entsteht keine Rechnung – auf ein einfaches PDF weicht das CMS nie von selbst aus.
 *
 * `blocked` heißt: Die Automatik stellt diese Rechnung nicht aus. Die Bestellung bleibt unter „Bezahlte Bestellungen ohne Rechnung“, bis
 * die Verwaltung die Angaben ergänzt oder das Format selbst wählt.
 */
final class EInvoicePolicy
{
    /** Ausdrückliche Auswahl der Verwaltung: diese eine Rechnung als einfaches PDF. */
    public const PLAIN = 'pdf';

    public const REASON_OFF = 'off';
    /** Die Verwaltung hat das Format gewählt. */
    public const REASON_MANUAL = 'manual';
    /** Storno im Format der ursprünglichen Rechnung. */
    public const REASON_ORIGINAL = 'original';
    /** Regelbesteuerung mit 0 %, aber kein Hinweis zur Befreiung: keine Rechnung. */
    public const REASON_TAX_NOTE = 'tax_note_missing';
    public const REASON_SMALL_AMOUNT = 'small_amount';
    public const REASON_SMALL_BUSINESS = 'small_business';
    public const REASON_PRIVATE = 'private';
    public const REASON_ABROAD = 'abroad';
    /** Kunde im Ausland mit USt-IdNr., die Bestellung enthält trotzdem Umsatzsteuer. */
    public const REASON_ABROAD_TAXED = 'abroad_vat_taxed';
    /** Reverse Charge außerhalb der EU: Dafür kennt der Erzeuger keine eindeutige Steuerkategorie. */
    public const REASON_ABROAD_UNCLEAR = 'abroad_tax_unclear';
    public const REASON_BUSINESS = 'business';
    public const REASON_CUSTOMER_WISH = 'customer_wish';
    public const REASON_ALL = 'all_customers';

    private function __construct()
    {
    }

    /**
     * Format und Grund für eine Rechnung, Reihenfolge wie in der Tabelle des Katalogs.
     *
     * @param array<string, mixed> $snapshot Rechnung ohne Nummer, mit customer.type und country_code
     * @param array<string, string> $settings aus InvoiceService::settings()
     * @param string $wish Wunsch des Kunden aus der Bestellung; nur `xrechnung` zählt
     * @param string $choice Auswahl der Verwaltung: `pdf`, `zugferd`, `xrechnung`, leer = Automatik
     * @return array{format: string, reason: string, blocked: bool} `format` leer = einfaches PDF
     */
    public static function decide(array $snapshot, array $settings, string $wish = '', string $choice = ''): array
    {
        if ($choice !== '') {
            if (!self::isChoice($choice)) {
                throw new \InvalidArgumentException('Unbekanntes Format der E-Rechnung.');
            }

            return self::result($choice === self::PLAIN ? '' : $choice, self::REASON_MANUAL);
        }
        $mode = $settings['einvoice_mode'] ?? InvoiceService::EINVOICE_OFF;
        if (!in_array($mode, [InvoiceService::EINVOICE_BUSINESS, InvoiceService::EINVOICE_ALL], true)) {
            return self::result('', self::REASON_OFF);
        }
        $customer = (array) ($snapshot['customer'] ?? []);
        $taxMode = (string) ($snapshot['tax_mode'] ?? '');
        $tax = round((float) ($snapshot['totals']['tax'] ?? 0), 2);
        if ($taxMode === InvoiceService::TAX_STANDARD && $tax <= 0.0 && trim((string) ($snapshot['tax_note'] ?? '')) === '') {
            return self::result('', self::REASON_TAX_NOTE, true);
        }
        if (!empty($snapshot['small_amount'])) {
            return self::result('', self::REASON_SMALL_AMOUNT);
        }
        // Fehlt das Land oder ist es unbekannt, gilt der Kunde nicht als Ausland: EInvoiceRules verlangt dann die Angabe.
        $country = EInvoiceRules::country($customer);
        $abroad = $country !== null && $country !== 'DE';
        $taxedAbroad = $abroad && $tax > 0.0 && trim((string) ($customer['vat_id'] ?? '')) !== '';
        $business = ($customer['type'] ?? '') === 'business';

        if ($mode === InvoiceService::EINVOICE_BUSINESS) {
            $reason = match (true) {
                $taxedAbroad => self::REASON_ABROAD_TAXED,
                $abroad => self::REASON_ABROAD,
                !$business => self::REASON_PRIVATE,
                $taxMode === InvoiceService::TAX_SMALL_BUSINESS => self::REASON_SMALL_BUSINESS,
                default => '',
            };
            if ($reason !== '') {
                return self::result('', $reason);
            }
        } elseif ($taxedAbroad) {
            return self::result('', self::REASON_ABROAD_TAXED, true);
        } elseif ($abroad && $taxMode === InvoiceService::TAX_REVERSE_CHARGE && !CountryCodes::isEu((string) $country)) {
            return self::result('', self::REASON_ABROAD_UNCLEAR, true);
        }

        // XRechnung ohne Referenz lehnt EInvoiceRules ab; der Wunsch wird nicht stillschweigend zu ZUGFeRD.
        if ($business && !$abroad && $wish === EInvoiceProfile::XRECHNUNG && ($settings['einvoice_allow_xrechnung'] ?? '0') === '1') {
            return self::result(EInvoiceProfile::XRECHNUNG, self::REASON_CUSTOMER_WISH);
        }

        return self::result(EInvoiceProfile::ZUGFERD, $business && !$abroad ? self::REASON_BUSINESS : self::REASON_ALL);
    }

    /** Darf die Verwaltung diesen Wert als Format übergeben? */
    public static function isChoice(string $choice): bool
    {
        return $choice === self::PLAIN || EInvoiceProfile::isFormat($choice);
    }

    /** Braucht die Rechnung einen Hinweis in der Liste, obwohl sie ausgestellt ist? */
    public static function needsAttention(string $reason): bool
    {
        return $reason === self::REASON_ABROAD_TAXED;
    }

    /**
     * Satz für die Verwaltung, zum Beispiel „PDF, weil Kunde in Österreich“. Leer ohne Grund und bei ausgeschalteter E-Rechnung.
     *
     * @param array<string, mixed> $customer `customer` aus dem Snapshot, für den Namen des Landes
     */
    public static function text(string $format, string $reason, array $customer = []): string
    {
        $where = self::where((string) EInvoiceRules::country($customer));
        $because = match ($reason) {
            self::REASON_MANUAL => 'von der Verwaltung gewählt',
            self::REASON_ORIGINAL => 'wie die stornierte Rechnung',
            self::REASON_TAX_NOTE => 'weil der Hinweis zur Steuerbefreiung fehlt',
            self::REASON_SMALL_AMOUNT => 'weil Kleinbetrag ohne vollständige Adresse',
            self::REASON_SMALL_BUSINESS => 'weil Absender Kleinunternehmer',
            self::REASON_PRIVATE => 'weil Privatperson',
            self::REASON_ABROAD => 'weil Kunde ' . $where,
            self::REASON_ABROAD_TAXED => 'weil Kunde ' . $where . ' mit USt-IdNr., aber mit Umsatzsteuer. Prüfe die Steuer.',
            self::REASON_ABROAD_UNCLEAR => 'weil Reverse Charge mit Kunde ' . $where . '. Prüfe die Steuer.',
            self::REASON_BUSINESS => 'weil Geschäftskunde in Deutschland',
            self::REASON_CUSTOMER_WISH => 'weil vom Kunden gewünscht',
            self::REASON_ALL => 'weil für alle Kunden eingestellt',
            default => '',
        };

        return $because === '' ? '' : (EInvoiceProfile::label($format) ?: 'PDF') . ', ' . $because;
    }

    /** „in Österreich“, „in der Schweiz“; ohne bekanntes Land „im Ausland“. */
    private static function where(string $code): string
    {
        return match ($code) {
            'CH' => 'in der Schweiz',
            'TR' => 'in der Türkei',
            'SK' => 'in der Slowakei',
            'UA' => 'in der Ukraine',
            'NL' => 'in den Niederlanden',
            'GB' => 'im Vereinigten Königreich',
            'US' => 'in den Vereinigten Staaten',
            '', 'AE', 'BS', 'CF', 'CG', 'CD', 'DO', 'IQ', 'IR', 'LB', 'MN', 'MV', 'PH', 'VA' => 'im Ausland',
            default => 'in ' . CountryCodes::name($code),
        };
    }

    /**
     * Angabe für die Liste der fehlenden Angaben, wenn die Automatik sperrt.
     *
     * @param array{format: string, reason: string, blocked: bool} $decision
     */
    public static function blockedLabel(array $decision): string
    {
        return !$decision['blocked'] ? '' : match ($decision['reason']) {
            // Gleiche Bezeichnung wie in InvoiceService::missingMandatoryFields().
            self::REASON_TAX_NOTE => 'Hinweis auf die Steuerbefreiung',
            self::REASON_ABROAD_TAXED => 'Steuer prüfen: Kunde im Ausland mit USt-IdNr., Bestellung mit Umsatzsteuer',
            default => 'Steuer prüfen: Reverse Charge außerhalb der EU',
        };
    }

    /** @return array{format: string, reason: string, blocked: bool} */
    private static function result(string $format, string $reason, bool $blocked = false): array
    {
        return ['format' => $format, 'reason' => $reason, 'blocked' => $blocked];
    }
}
