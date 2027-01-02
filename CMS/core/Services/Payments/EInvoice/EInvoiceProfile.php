<?php
declare(strict_types=1);

namespace CMS\Services\Payments\EInvoice;

use CMS\Services\Payments\InvoiceService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Formate der E-Rechnung (4.6.0): Kennungen, Regelstände, Dateinamen und XMP-Stufe an einer Stelle. Ein neuer Regelstand ändert nur
 * diese Klasse und die Muster unter TESTS/einvoice.
 *
 * **Snapshot Version 2.** CiiBuilder und EInvoiceRules lesen nur den Snapshot einer Rechnung. Zu den Feldern aus Version 1 kommen:
 *
 *     version                2
 *     einvoice               { format, profile, version, reason }
 *                            format = zugferd|xrechnung, profile = profile(), version = version(), reason = Grund aus EInvoicePolicy
 *     seller.country_code    Ländercode (CountryCodes::code()), leer bei unbekanntem Land
 *     seller.contact_name    Ansprechpartner (Pflicht bei XRechnung, ebenso phone und email)
 *     customer.type          business|private
 *     customer.type_source   given|derived|manual
 *     customer.country_code  wie beim Absender
 *     customer.buyer_reference  Referenz des Kunden, bei Behörden die Leitweg-ID (Pflicht bei XRechnung)
 *     items[].unit           Einheit nach UN/ECE Rec. 20, immer C62 (Stück); fehlt sie, gilt C62
 *     payment                { means, paid, due } aus payment(): Code der Zahlungsart, bezahlter und offener Betrag
 *
 * Unabhängig von der E-Rechnung festgelegt, gefüllt erst mit Gutscheinen (4.6.3):
 *
 *     items[].regular_net    Einzelpreis netto vor dem Nachlass
 *     items[].discount       Nachlass je Stück netto; regular_net − discount = Betrag von unit_net
 *     items[].discount_label Bezeichnung des Nachlasses, darf leer sein
 *
 * Die drei Rabattfelder stehen an der Position, weil InvoiceService::createCancellation() nur Felder der Position in das Storno übernimmt.
 * Sie bleiben dort **positiv**; nur unit_net, net und tax wechseln das Vorzeichen.
 *
 * Fehlen country_code oder payment (Snapshot Version 1, etwa beim Storno einer alten Rechnung), leiten beide Klassen sie aus
 * denselben Feldern ab wie beim Erstellen.
 */
final class EInvoiceProfile
{
    public const ZUGFERD = 'zugferd';
    public const XRECHNUNG = 'xrechnung';
    public const FORMATS = [self::ZUGFERD, self::XRECHNUNG];

    /** Version des Snapshots mit den Feldern oben. */
    public const SNAPSHOT_VERSION = 2;

    /** Name des XML im PDF, von Factur-X fest vorgegeben. */
    public const EMBEDDED_FILE = 'factur-x.xml';

    /** Zahlungsart nach UNTDID 4461: SEPA-Überweisung. */
    public const MEANS_TRANSFER = '58';
    /** Zahlungsart nach UNTDID 4461: gegenseitig vereinbart, mit Klartext. */
    public const MEANS_OTHER = 'ZZZ';

    /** Angaben je Format: Anzeigename, Regelstand, Kennung (BT-24), Geschäftsprozess (BT-23), Profil, XMP-Stufe (leer = kein PDF/A-3). */
    private const PROFILES = [
        self::ZUGFERD => [
            'label' => 'ZUGFeRD',
            'version' => '2.6',
            'guideline' => 'urn:cen.eu:en16931:2017',
            'process' => '',
            'profile' => 'EN 16931',
            'xmp' => 'EN 16931',
        ],
        self::XRECHNUNG => [
            'label' => 'XRechnung',
            'version' => '3.0.2',
            'guideline' => 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0',
            'process' => 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0',
            'profile' => 'XRechnung 3.0',
            'xmp' => '',
        ],
    ];

    private function __construct()
    {
    }

    public static function isFormat(string $format): bool
    {
        return isset(self::PROFILES[$format]);
    }

    /** Anzeigename, zum Beispiel „ZUGFeRD“. Unbekanntes Format: leer. */
    public static function label(string $format): string
    {
        return self::PROFILES[$format]['label'] ?? '';
    }

    /** Regelstand für `einvoice.version` und `invoices.einvoice_version`. */
    public static function version(string $format): string
    {
        return self::get($format, 'version');
    }

    /** Kennung der Spezifikation (BT-24). */
    public static function guideline(string $format): string
    {
        return self::get($format, 'guideline');
    }

    /** Kennung des Geschäftsprozesses (BT-23), leer wenn das Format keine verlangt. */
    public static function process(string $format): string
    {
        return self::get($format, 'process');
    }

    /** Name des Profils für `einvoice.profile`. */
    public static function profile(string $format): string
    {
        return self::get($format, 'profile');
    }

    /** Stufe für PdfService::facturXRdf(); leer, wenn das XML nicht ins PDF gehört. */
    public static function xmpLevel(string $format): string
    {
        return self::get($format, 'xmp');
    }

    /** Liegt das XML im PDF (ZUGFeRD) oder ist es selbst die Rechnung (XRechnung)? */
    public static function isEmbedded(string $format): bool
    {
        return self::get($format, 'xmp') !== '';
    }

    /**
     * Block `payment` des Snapshots. Rechnungen entstehen erst nach der Zahlung, offen ist also nichts; ein Storno hat nichts Bezahltes
     * und den negativen Betrag als offenen Betrag.
     *
     * Überweisung (58) nur beim Rechnungskauf mit hinterlegter IBAN, sonst „gegenseitig vereinbart“ (ZZZ) mit Klartext.
     *
     * @param array<string, mixed> $snapshot braucht type, order.payment_method, seller.iban und totals.gross
     * @return array{means: string, paid: float, due: float}
     */
    public static function payment(array $snapshot): array
    {
        $gross = round((float) ($snapshot['totals']['gross'] ?? 0), 2);
        if (($snapshot['type'] ?? '') === InvoiceService::TYPE_CANCELLATION) {
            return ['means' => self::MEANS_OTHER, 'paid' => 0.0, 'due' => $gross];
        }
        $transfer = self::method($snapshot) === 'invoice' && trim((string) ($snapshot['seller']['iban'] ?? '')) !== '';

        return ['means' => $transfer ? self::MEANS_TRANSFER : self::MEANS_OTHER, 'paid' => $gross, 'due' => 0.0];
    }

    /**
     * Klartext zur Zahlungsart (BT-82).
     *
     * @param array<string, mixed> $snapshot
     */
    public static function paymentText(array $snapshot): string
    {
        if (($snapshot['type'] ?? '') === InvoiceService::TYPE_CANCELLATION) {
            return 'Storno, keine Zahlung erforderlich';
        }

        return match (self::method($snapshot)) {
            'stripe' => 'Kreditkarte (Stripe)',
            'mollie' => 'Online-Zahlung (Mollie)',
            'paypal' => 'PayPal',
            'invoice' => 'Überweisung',
            default => 'Zahlung wie vereinbart',
        };
    }

    /** @param array<string, mixed> $snapshot */
    private static function method(array $snapshot): string
    {
        return strtolower(trim((string) ($snapshot['order']['payment_method'] ?? '')));
    }

    private static function get(string $format, string $key): string
    {
        return self::PROFILES[$format][$key] ?? throw new \InvalidArgumentException('Unbekanntes Format der E-Rechnung.');
    }
}
