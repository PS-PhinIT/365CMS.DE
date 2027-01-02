<?php
/**
 * Rechnungen (4.1.0, Bereich 5b) – rechtssicher nach § 14 UStG.
 *
 * - **Nummernkreis** je Format (Einstellung, z. B. `RE-{YYYY}-{NNNNN}`): Platzhalter `{YYYY}`, `{YY}`, `{MM}` und
 *   genau ein Zähler `{N…}` (3–10 Stellen). Datumsplatzhalter bilden den Kreis (`sequence_key`), z. B. `RE-2026-#`:
 *   jedes Jahr beginnt bei der Startnummer. Vergabe in **einer Transaktion** mit Sperre auf den Zähler
 *   (`SELECT … FOR UPDATE` auf `invoice_sequences`, in SQLite genügt die Transaktion) zusammen mit PDF, Datei und
 *   Rechnungszeile; scheitert ein Schritt, wird alles zurückgerollt (**lückenlos**). Die Zeile des Kreises entsteht vor der
 *   Transaktion im Autocommit; in der Transaktion sperrt die Vergabe sie als erste Anweisung exklusiv. Ein vorheriges
 *   `INSERT IGNORE` in der Transaktion nahm auf die vorhandene Zeile eine Lesesperre; zwei gleichzeitige Vergaben hielten sie
 *   beide und gerieten beim `FOR UPDATE` in einen Deadlock (Audit AP-10, TMP-AP10-3). Der Zähler sinkt nie,
 *   `UNIQUE (sequence_key, sequence_number)` und `UNIQUE (invoice_number)` verhindern eine **Wiederverwendung**.
 * - **Unveränderlich:** Rechnungsdaten als JSON-Snapshot, PDF über `PdfService` (Dompdf) im privaten Speicher
 *   `invoices/{yyyy}/` (außerhalb des Webroots), SHA-256 gespeichert und bei jedem Download geprüft.
 *   Korrektur nur über eine **Storno-Rechnung** (eigener Nummernkreis, Verweis `cancels_invoice_id`).
 * - **Pflichtangaben** (§ 14 Abs. 4 UStG, § 33 UStDV für Kleinbetragsrechnungen bis 250 € brutto) werden vor der
 *   Vergabe geprüft; fehlt eine, wird keine Nummer verbraucht. Steuermodi: Regelbesteuerung, Kleinunternehmer
 *   (§ 19 UStG), Reverse Charge (§ 13b UStG, USt-IdNr. des Empfängers Pflicht).
 * - Absenderdaten aus den Einstellungen `invoices.*`, ersatzweise aus dem Rechtstexte-Profil (`legal_profile_*`).
 * - Nach dem Erstellen: Mail mit PDF-Anhang (Mail-Warteschlange) und Hook `cms_invoice_created`.
 * - **E-Rechnung (4.6.0):** Das Format legt `EInvoicePolicy` fest. Das XML entsteht in derselben Transaktion aus demselben Snapshot und
 *   liegt neben dem PDF; bei ZUGFeRD steckt es zusätzlich im PDF/A-3. Fehlt eine Angabe, wird keine Nummer verbraucht und **nicht**
 *   auf ein einfaches PDF ausgewichen. Ausgeschaltet bleiben Snapshot, PDF und Mail wie in 4.5.4.
 * - Aufbewahrung 8 Jahre: Rechnungen werden nie gelöscht; DSGVO-Löschungen setzen nur einen Sperrvermerk.
 *
 * Datenbank, Uhr, Ablage, PDF-Erzeuger, Mailversand und Einstellungen sind für Tests ersetzbar.
 *
 * @package CMSv2\Core\Services\Payments
 */

declare(strict_types=1);

namespace CMS\Services\Payments;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Payments\EInvoice\CiiBuilder;
use CMS\Services\Payments\EInvoice\CountryCodes;
use CMS\Services\Payments\EInvoice\EInvoiceCustomer;
use CMS\Services\Payments\EInvoice\EInvoicePolicy;
use CMS\Services\Payments\EInvoice\EInvoiceProfile;
use CMS\Services\Payments\EInvoice\EInvoiceRules;

if (!defined('ABSPATH')) {
    exit;
}

final class InvoiceService
{
    /** Feste Reihenfolge von listInvoices() (4.5.0). */
    private const LIST_ORDER = 'issued_at DESC, id DESC';
    public const TYPE_INVOICE = 'invoice';
    public const TYPE_CANCELLATION = 'cancellation';

    public const TAX_STANDARD = 'standard';
    public const TAX_SMALL_BUSINESS = 'small_business';
    public const TAX_REVERSE_CHARGE = 'reverse_charge';
    public const TAX_MODES = [
        self::TAX_STANDARD => 'Regelbesteuerung',
        self::TAX_SMALL_BUSINESS => 'Kleinunternehmer (§ 19 UStG)',
        self::TAX_REVERSE_CHARGE => 'Reverse Charge (§ 13b UStG)',
    ];

    /** Einstellung `einvoice_mode` (4.6.0): Wer bekommt eine E-Rechnung? */
    public const EINVOICE_OFF = 'off';
    public const EINVOICE_BUSINESS = 'business';
    public const EINVOICE_ALL = 'all';
    public const EINVOICE_MODES = [
        self::EINVOICE_OFF => 'Aus',
        self::EINVOICE_BUSINESS => 'Für Geschäftskunden in Deutschland',
        self::EINVOICE_ALL => 'Für alle Kunden',
    ];

    public const DEFAULT_NUMBER_FORMAT = 'RE-{YYYY}-{NNNNN}';
    public const DEFAULT_CANCELLATION_FORMAT = 'ST-{YYYY}-{NNNNN}';
    public const PAID_STATUSES = ['paid', 'confirmed', 'completed'];
    /** § 33 UStDV: Kleinbetragsrechnung bis 250 € brutto (ohne Empfänger und Steuernummer). */
    public const SMALL_AMOUNT_LIMIT = 250.0;
    public const SNAPSHOT_VERSION = 1;
    /** Aufbewahrung ab Ende des Ausstellungsjahres (§ 14b UStG, seit 2025 acht statt zehn Jahre). Nur Anzeige, gelöscht wird nichts. */
    public const RETENTION_YEARS = 8;
    /** Sekunden, bis eine Datei ohne Rechnung als übrig geblieben gilt: Eine laufende Vergabe hat ihre Zeile noch nicht gespeichert. */
    public const ORPHAN_FILE_AGE = 3600;
    /** Höchstzahl der Dateien ohne Rechnung, die ein Aufruf von removeOrphanFiles() entfernt. */
    public const ORPHAN_FILE_LIMIT = 100;
    /** Namen, die store() vergibt: Jahr, bereinigte Nummer, acht zufällige Zeichen. */
    private const FILE_PATTERN = '#^\d{4}/[A-Za-z0-9\-_.]+-[0-9a-f]{8}\.(pdf|xml)$#D';
    /** Versuche je Vergabe bei Sperrkonflikten der Datenbank. */
    public const MAX_ATTEMPTS = 3;
    public const SETTINGS_GROUP = 'invoices';
    public const STORAGE_AREA = 'invoices';
    public const SMALL_BUSINESS_NOTE = 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet (Kleinunternehmerregelung).';
    public const REVERSE_CHARGE_NOTE = 'Steuerschuldnerschaft des Leistungsempfängers (Reverse Charge, § 13b UStG / Art. 196 MwStSystRL).';

    /** Einstellungen der Gruppe `invoices` mit Standardwerten (leere Absenderfelder → Rechtstexte-Profil). */
    public const SETTING_DEFAULTS = [
        'number_format' => self::DEFAULT_NUMBER_FORMAT,
        'cancellation_format' => self::DEFAULT_CANCELLATION_FORMAT,
        'start_number' => '1',
        'tax_mode' => self::TAX_STANDARD,
        'exempt_note' => '',
        'auto_create' => '1',
        'send_mail' => '1',
        'sender_name' => '',
        'sender_street' => '',
        'sender_zip' => '',
        'sender_city' => '',
        'sender_country' => '',
        'sender_email' => '',
        'tax_number' => '',
        'vat_id' => '',
        'bank_name' => '',
        'iban' => '',
        'bic' => '',
        'footer_note' => '',
        // E-Rechnung (4.6.0): ab Werk aus. Leeres Land → aus der Anschrift abgeleitet, leeres Telefon → Rechtstexte-Profil.
        'einvoice_mode' => self::EINVOICE_OFF,
        'einvoice_allow_xrechnung' => '0',
        'sender_country_code' => '',
        'sender_contact' => '',
        'sender_phone' => '',
        // Hinweis auf die Fristen unter „Rechnungen“ ausgeblendet.
        'einvoice_hint_hidden' => '0',
    ];

    /** Absenderfeld → Schlüssel im Rechtstexte-Profil (Einstellungen → Rechtstexte). */
    public const LEGAL_PROFILE_FALLBACK = [
        'sender_street' => 'legal_profile_street',
        'sender_zip' => 'legal_profile_postal_code',
        'sender_city' => 'legal_profile_city',
        'sender_country' => 'legal_profile_country',
        'sender_email' => 'legal_profile_email',
        'vat_id' => 'legal_profile_vat_id',
    ];

    /** EU-Mitgliedstaaten (ISO 3166-1 alpha-2) für die Erkennung von Reverse Charge. */
    private const EU_COUNTRIES = EInvoice\CountryCodes::EU;
    private const COUNTRY_ALIASES = ['DEUTSCHLAND' => 'DE', 'GERMANY' => 'DE', 'ÖSTERREICH' => 'AT', 'OESTERREICH' => 'AT', 'AUSTRIA' => 'AT',
        'NIEDERLANDE' => 'NL', 'NETHERLANDS' => 'NL', 'FRANKREICH' => 'FR', 'FRANCE' => 'FR', 'BELGIEN' => 'BE', 'BELGIUM' => 'BE',
        'ITALIEN' => 'IT', 'ITALY' => 'IT', 'SPANIEN' => 'ES', 'SPAIN' => 'ES', 'POLEN' => 'PL', 'POLAND' => 'PL', 'LUXEMBURG' => 'LU',
        'LUXEMBOURG' => 'LU', 'DÄNEMARK' => 'DK', 'DENMARK' => 'DK', 'SCHWEDEN' => 'SE', 'SWEDEN' => 'SE', 'TSCHECHIEN' => 'CZ', 'IRLAND' => 'IE',
        'IRELAND' => 'IE', 'SCHWEIZ' => 'CH', 'SWITZERLAND' => 'CH'];

    private static ?self $instance = null;
    /** @var list<array{service: self, id: int, files: list<string>}> Dateien aus einer fremden, noch offenen Transaktion */
    private static array $uncommitted = [];
    /** @var array<string, true> Dateien einer laufenden Vergabe; endet PHP mittendrin, entfernt sie removeUnfinished() */
    private static array $unfinished = [];
    private static bool $shutdownRegistered = false;
    /** Spalten von v36 gefunden; ein Nein wird nicht gemerkt, das Datenbank-Update kann im selben Aufruf laufen. */
    private bool $einvoiceColumns = false;

    private Database $db;
    private string $prefix;
    /** @var \Closure(): int */
    private \Closure $clock;
    /** @var \Closure(string): string Unterordner ('' oder 'yyyy') → absoluter Ordner mit abschließendem Slash */
    private \Closure $storageDir;
    /** @var \Closure(string): string HTML → PDF-Binärdaten */
    private \Closure $pdfRenderer;
    /** @var \Closure(string, string, string, string, string): bool Empfänger, Betreff, HTML, PDF-Pfad, Dateiname */
    private \Closure $mailer;
    /** @var \Closure(): array<string, mixed> */
    private \Closure $readSettings;
    /** @var \Closure(array<string, string>): bool */
    private \Closure $writeSettings;
    /** @var \Closure(): array<string, string> */
    private \Closure $readLegalProfile;
    /** @var \Closure(string, string, string): string HTML, Pfad des XML, XMP-Angaben → PDF/A-3 */
    private \Closure $archivalRenderer;
    /** @var \Closure(string, string, ?int, array<string, mixed>): void Aktion, Text, Rechnung, Angaben → Audit-Protokoll */
    private \Closure $audit;

    public function __construct(
        ?Database $db = null,
        ?\Closure $clock = null,
        ?\Closure $storageDir = null,
        ?\Closure $pdfRenderer = null,
        ?\Closure $mailer = null,
        ?\Closure $readSettings = null,
        ?\Closure $writeSettings = null,
        ?\Closure $readLegalProfile = null,
        ?\Closure $archivalRenderer = null,
        ?\Closure $audit = null
    ) {
        $this->db = $db ?? Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->clock = $clock ?? static fn (): int => time();
        $this->storageDir = $storageDir ?? static fn (string $sub): string => \CMS\Services\PrivateStorageService::getInstance()
            ->path($sub === '' ? self::STORAGE_AREA : self::STORAGE_AREA . '/' . $sub);
        $this->pdfRenderer = $pdfRenderer ?? static fn (string $html): string => \CMS\Services\PdfService::getInstance()->generateFromHtml($html);
        $this->archivalRenderer = $archivalRenderer ?? static fn (string $html, string $xmlPath, string $rdf): string => \CMS\Services\PdfService::getInstance()
            ->generateArchival($html, $xmlPath, $rdf);
        $this->audit = $audit ?? static function (string $action, string $text, ?int $invoiceId, array $context): void {
            \CMS\AuditLogger::instance()->log(\CMS\AuditLogger::CAT_SETTING, $action, $text, 'invoice', $invoiceId, $context, 'warning');
        };
        $this->mailer = $mailer ?? \Closure::fromCallable([self::class, 'defaultMailer']);
        $this->readSettings = $readSettings ?? static fn (): array => \CMS\Services\SettingsService::getInstance()->getGroup(self::SETTINGS_GROUP);
        $this->writeSettings = $writeSettings ?? static fn (array $values): bool => \CMS\Services\SettingsService::getInstance()->setMany(self::SETTINGS_GROUP, $values);
        $this->readLegalProfile = $readLegalProfile ?? function (): array {
            $rows = $this->db->get_results(
                "SELECT option_name, option_value FROM {$this->prefix}settings WHERE option_name LIKE ?",
                ['legal_profile_%']
            ) ?: [];
            $profile = [];
            foreach ($rows as $row) {
                $profile[(string) $row->option_name] = (string) $row->option_value;
            }

            return $profile;
        };
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /** Nur für Tests und Hooks-Prüfungen: Instanz ersetzen bzw. mit null zurücksetzen. */
    public static function setInstance(?self $instance): void
    {
        self::$instance = $instance;
    }

    // ── Schema ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * MySQL-CREATE-Statements der v26-Tabellen (für SchemaManager::getSchemaQueries()).
     *
     * @return array<string, string>
     */
    public static function schemaQueries(string $prefix, string $charset = 'utf8mb4'): array
    {
        $p = $prefix;
        $c = $charset;

        return [
            'invoice_sequences' => "CREATE TABLE IF NOT EXISTS {$p}invoice_sequences (
                sequence_key VARCHAR(30) NOT NULL PRIMARY KEY,
                next_number INT UNSIGNED NOT NULL,
                updated_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Rechnungs-Nummernkreise (lückenlos, nie rückwärts)'",
            'invoices' => "CREATE TABLE IF NOT EXISTS {$p}invoices (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                invoice_number VARCHAR(40) NOT NULL,
                sequence_key VARCHAR(30) NOT NULL,
                sequence_number INT UNSIGNED NOT NULL,
                type VARCHAR(12) NOT NULL DEFAULT 'invoice',
                order_id BIGINT UNSIGNED NULL,
                user_id INT UNSIGNED NULL,
                cancels_invoice_id BIGINT UNSIGNED NULL,
                issued_at DATETIME NOT NULL,
                service_period_start DATE NULL,
                service_period_end DATE NULL,
                currency CHAR(3) NOT NULL,
                net_total DECIMAL(12,2) NOT NULL,
                tax_total DECIMAL(12,2) NOT NULL,
                gross_total DECIMAL(12,2) NOT NULL,
                tax_mode VARCHAR(20) NOT NULL DEFAULT 'standard',
                snapshot_json LONGTEXT NOT NULL,
                pdf_path VARCHAR(255) NOT NULL,
                pdf_sha256 CHAR(64) NOT NULL,
                created_by INT UNSIGNED NULL,
                restricted_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                einvoice_format VARCHAR(20) NULL,
                einvoice_version VARCHAR(20) NULL,
                xml_path VARCHAR(255) NULL,
                xml_sha256 CHAR(64) NULL,
                UNIQUE KEY uq_invoices_number (invoice_number),
                UNIQUE KEY uq_invoices_sequence (sequence_key, sequence_number),
                UNIQUE KEY uq_invoices_cancels (cancels_invoice_id),
                KEY idx_invoices_user (user_id, issued_at),
                KEY idx_invoices_order (order_id),
                KEY idx_invoices_einvoice (einvoice_format, issued_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Rechnungen und Storno-Rechnungen (unveränderlich, 8 Jahre)'",
        ];
    }

    // ── Reine Regeln: Nummernkreis ──────────────────────────────────────────────────────────────────────────────

    /**
     * @return string|null Fehlermeldung oder null
     */
    public static function validateFormat(string $format): ?string
    {
        if ($format === '' || strlen($format) > 40) {
            return 'Das Nummernformat muss 1 bis 40 Zeichen lang sein.';
        }
        if (preg_match_all('/\{N{3,10}\}/', $format) !== 1) {
            return 'Das Nummernformat braucht genau einen Zähler {NNN} bis {NNNNNNNNNN}.';
        }
        $rest = (string) preg_replace('/\{(?:YYYY|YY|MM|N{3,10})\}/', '', $format);
        if (preg_match('/^[A-Za-z0-9\-_\/.]*$/', $rest) !== 1) {
            return 'Erlaubt sind Buchstaben, Ziffern, - _ / . und die Platzhalter {YYYY}, {YY}, {MM}, {NNNNN}.';
        }
        if (strlen(self::formatNumber($format, 9999999999, 0)) > 40) {
            return 'Die Rechnungsnummer würde länger als 40 Zeichen.';
        }

        return null;
    }

    public static function formatNumber(string $format, int $number, int $timestamp): string
    {
        $dated = strtr($format, ['{YYYY}' => date('Y', $timestamp), '{YY}' => date('y', $timestamp), '{MM}' => date('m', $timestamp)]);

        return (string) preg_replace_callback(
            '/\{(N{3,10})\}/',
            static fn (array $m): string => str_pad((string) $number, strlen($m[1]), '0', STR_PAD_LEFT),
            $dated
        );
    }

    /** Nummernkreis eines Formats zum Zeitpunkt: Datumsplatzhalter aufgelöst, Zähler als `#` (max. 30 Zeichen). */
    public static function sequenceKey(string $format, int $timestamp): string
    {
        $key = (string) preg_replace('/\{N{3,10}\}/', '#', strtr($format, ['{YYYY}' => date('Y', $timestamp), '{YY}' => date('y', $timestamp), '{MM}' => date('m', $timestamp)]));

        return strlen($key) <= 30 ? $key : 'h:' . substr(hash('sha256', $key), 0, 28);
    }

    // ── Reine Regeln: Pflichtangaben und Darstellung ───────────────────────────────────────────────────────────

    /**
     * Fehlende Pflichtangaben eines Snapshots (§ 14 Abs. 4 UStG; Kleinbetragsrechnung § 33 UStDV).
     *
     * @param array<string, mixed> $snapshot
     * @return list<string>
     */
    public static function missingMandatoryFields(array $snapshot): array
    {
        $missing = [];
        $seller = is_array($snapshot['seller'] ?? null) ? $snapshot['seller'] : [];
        $customer = is_array($snapshot['customer'] ?? null) ? $snapshot['customer'] : [];
        $totals = is_array($snapshot['totals'] ?? null) ? $snapshot['totals'] : [];
        $items = is_array($snapshot['items'] ?? null) ? $snapshot['items'] : [];
        $mode = (string) ($snapshot['tax_mode'] ?? '');
        $small = !empty($snapshot['small_amount']);
        $filled = static fn (array $source, string $key): bool => trim((string) ($source[$key] ?? '')) !== '';

        foreach (['name' => 'Name des Leistenden', 'street' => 'Straße des Leistenden', 'zip' => 'PLZ des Leistenden', 'city' => 'Ort des Leistenden'] as $key => $label) {
            if (!$filled($seller, $key)) {
                $missing[] = $label;
            }
        }
        if (!$small && !$filled($seller, 'tax_number') && !$filled($seller, 'vat_id')) {
            $missing[] = 'Steuernummer oder USt-IdNr. des Leistenden';
        }
        if (!$small) {
            foreach (['name' => 'Name des Leistungsempfängers', 'street' => 'Straße des Leistungsempfängers', 'zip' => 'PLZ des Leistungsempfängers', 'city' => 'Ort des Leistungsempfängers'] as $key => $label) {
                if (!$filled($customer, $key)) {
                    $missing[] = $label;
                }
            }
        }
        if (!$filled($snapshot, 'number')) {
            $missing[] = 'Rechnungsnummer';
        }
        if (!$filled($snapshot, 'issued_at')) {
            $missing[] = 'Ausstellungsdatum';
        }
        $period = is_array($snapshot['service_period'] ?? null) ? $snapshot['service_period'] : [];
        if (!$filled($period, 'start') || !$filled($period, 'end')) {
            $missing[] = 'Leistungszeitpunkt bzw. -zeitraum';
        }
        if ($items === []) {
            $missing[] = 'Menge und Art der Leistung';
        }
        foreach ($items as $item) {
            if (!is_array($item) || trim((string) ($item['description'] ?? '')) === '' || (float) ($item['quantity'] ?? 0) <= 0) {
                $missing[] = 'Menge und Art der Leistung';
                break;
            }
        }
        if (!$filled($totals, 'currency') || !isset($totals['net'], $totals['tax'], $totals['gross'])) {
            $missing[] = 'Entgelt und Steuerbetrag';
        }
        if (!isset(self::TAX_MODES[$mode])) {
            $missing[] = 'Steuermodus';
        } elseif ($mode === self::TAX_STANDARD) {
            $rates = is_array($totals['by_rate'] ?? null) ? $totals['by_rate'] : [];
            if ($rates === []) {
                $missing[] = 'Entgelt nach Steuersätzen';
            }
            $zero = array_filter($rates, static fn (mixed $rate): bool => is_array($rate) && (float) ($rate['rate'] ?? 0) == 0.0);
            if ($zero !== [] && !$filled($snapshot, 'tax_note')) {
                $missing[] = 'Hinweis auf die Steuerbefreiung';
            }
        } elseif ($mode === self::TAX_REVERSE_CHARGE && !$filled($customer, 'vat_id')) {
            $missing[] = 'USt-IdNr. des Leistungsempfängers (Reverse Charge)';
        }
        if (($snapshot['type'] ?? '') === self::TYPE_CANCELLATION) {
            $cancels = is_array($snapshot['cancels'] ?? null) ? $snapshot['cancels'] : [];
            if (!$filled($cancels, 'number') || !$filled($cancels, 'issued_at')) {
                $missing[] = 'Verweis auf die stornierte Rechnung';
            }
        }

        return array_values(array_unique($missing));
    }

    public static function formatMoney(float $amount, string $currency): string
    {
        return number_format($amount, 2, ',', '.') . ' ' . ($currency === 'EUR' ? '€' : $currency);
    }

    public static function formatDate(string $date): string
    {
        $timestamp = strtotime($date);

        return $timestamp === false ? $date : date('d.m.Y', $timestamp);
    }

    public static function formatRate(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 2, ',', ''), '0'), ',') . ' %';
    }

    /**
     * HTML des PDFs aus dem Snapshot (alle Werte escaped; keine Skripte, keine externen Ressourcen).
     *
     * @param array<string, mixed> $snapshot
     */
    public static function renderHtml(array $snapshot): string
    {
        $e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $seller = (array) ($snapshot['seller'] ?? []);
        $customer = (array) ($snapshot['customer'] ?? []);
        $totals = (array) ($snapshot['totals'] ?? []);
        $currency = (string) ($totals['currency'] ?? 'EUR');
        $money = static fn (mixed $amount): string => self::formatMoney((float) $amount, $currency);
        $isCancellation = ($snapshot['type'] ?? '') === self::TYPE_CANCELLATION;
        $mode = (string) ($snapshot['tax_mode'] ?? self::TAX_STANDARD);
        $title = $isCancellation ? 'Stornorechnung' : 'Rechnung';
        $period = (array) ($snapshot['service_period'] ?? []);
        $periodText = ($period['start'] ?? '') === ($period['end'] ?? '')
            ? 'Leistungsdatum: ' . self::formatDate((string) ($period['start'] ?? ''))
            : 'Leistungszeitraum: ' . self::formatDate((string) ($period['start'] ?? '')) . ' – ' . self::formatDate((string) ($period['end'] ?? ''));

        $lines = static fn (array $values): string => implode('<br>', array_map($e, array_values(array_filter($values, static fn (mixed $v): bool => trim((string) $v) !== ''))));
        $sellerLine = $lines([$seller['name'] ?? '', $seller['street'] ?? '', trim(($seller['zip'] ?? '') . ' ' . ($seller['city'] ?? '')), $seller['country'] ?? '']);
        $customerLine = $lines([$customer['company'] ?? '', $customer['name'] ?? '', $customer['street'] ?? '', trim(($customer['zip'] ?? '') . ' ' . ($customer['city'] ?? '')), $customer['country'] ?? '']);

        $taxIds = [];
        if (trim((string) ($seller['tax_number'] ?? '')) !== '') {
            $taxIds[] = 'Steuernummer: ' . $e($seller['tax_number']);
        }
        if (trim((string) ($seller['vat_id'] ?? '')) !== '') {
            $taxIds[] = 'USt-IdNr.: ' . $e($seller['vat_id']);
        }

        $meta = '<tr><td>Rechnungsnummer:</td><td><strong>' . $e($snapshot['number'] ?? '') . '</strong></td></tr>'
            . '<tr><td>Rechnungsdatum:</td><td>' . $e(self::formatDate((string) ($snapshot['issued_at'] ?? ''))) . '</td></tr>'
            . '<tr><td colspan="2">' . $e($periodText) . '</td></tr>';
        if (!empty($snapshot['order']['order_number'])) {
            $meta .= '<tr><td>Bestellnummer:</td><td>' . $e($snapshot['order']['order_number']) . '</td></tr>';
        }
        if (trim((string) ($customer['vat_id'] ?? '')) !== '') {
            $meta .= '<tr><td>USt-IdNr. Empfänger:</td><td>' . $e($customer['vat_id']) . '</td></tr>';
        }
        // Referenz und Ansprechpartner gibt es nur in Snapshots ab Version 2 (4.6.0); sie stehen auch im XML.
        if (trim((string) ($customer['buyer_reference'] ?? '')) !== '') {
            $meta .= '<tr><td>Ihre Referenz:</td><td>' . $e($customer['buyer_reference']) . '</td></tr>';
        }

        $rows = '';
        foreach ((array) ($snapshot['items'] ?? []) as $index => $item) {
            $item = (array) $item;
            $rows .= '<tr><td>' . ((int) $index + 1) . '</td><td>' . $e($item['description'] ?? '') . '</td><td class="r">'
                . $e(rtrim(rtrim(number_format((float) ($item['quantity'] ?? 0), 2, ',', '.'), '0'), ',')) . '</td><td class="r">' . $e($money($item['unit_net'] ?? 0))
                . '</td><td class="r">' . $e($mode === self::TAX_STANDARD ? self::formatRate((float) ($item['tax_rate'] ?? 0)) : '–')
                . '</td><td class="r">' . $e($money($item['net'] ?? 0)) . '</td></tr>';
        }

        $sum = '';
        if ($mode === self::TAX_STANDARD) {
            foreach ((array) ($totals['by_rate'] ?? []) as $rate) {
                $rate = (array) $rate;
                $label = self::formatRate((float) ($rate['rate'] ?? 0));
                $sum .= '<tr><td>Nettobetrag (' . $e($label) . '):</td><td class="r">' . $e($money($rate['net'] ?? 0)) . '</td></tr>'
                    . '<tr><td>Umsatzsteuer ' . $e($label) . ':</td><td class="r">' . $e($money($rate['tax'] ?? 0)) . '</td></tr>';
            }
        } else {
            $sum .= '<tr><td>Nettobetrag:</td><td class="r">' . $e($money($totals['net'] ?? 0)) . '</td></tr>'
                . '<tr><td>Umsatzsteuer:</td><td class="r">' . $e($money(0)) . '</td></tr>';
        }
        $sum .= '<tr class="total"><td>Gesamtbetrag:</td><td class="r">' . $e($money($totals['gross'] ?? 0)) . '</td></tr>';

        $notes = [];
        if ($isCancellation) {
            $cancels = (array) ($snapshot['cancels'] ?? []);
            $notes[] = 'Diese Stornorechnung storniert die Rechnung Nr. ' . ($cancels['number'] ?? '') . ' vom ' . self::formatDate((string) ($cancels['issued_at'] ?? '')) . '.';
            if (trim((string) ($snapshot['reason'] ?? '')) !== '') {
                $notes[] = 'Grund: ' . $snapshot['reason'];
            }
        }
        if ($mode === self::TAX_SMALL_BUSINESS) {
            $notes[] = self::SMALL_BUSINESS_NOTE;
        } elseif ($mode === self::TAX_REVERSE_CHARGE) {
            $notes[] = self::REVERSE_CHARGE_NOTE;
        }
        if (trim((string) ($snapshot['tax_note'] ?? '')) !== '' && $mode === self::TAX_STANDARD) {
            $notes[] = (string) $snapshot['tax_note'];
        }
        if (!empty($snapshot['small_amount'])) {
            $notes[] = 'Kleinbetragsrechnung (§ 33 UStDV).';
        }
        if (trim((string) ($snapshot['payment_note'] ?? '')) !== '') {
            $notes[] = (string) $snapshot['payment_note'];
        }

        $footer = [];
        if ($taxIds !== []) {
            $footer[] = implode(' · ', $taxIds);
        }
        if (trim((string) ($seller['contact_name'] ?? '')) !== '') {
            $footer[] = $e('Ansprechpartner: ' . $seller['contact_name']);
        }
        $contact = array_filter([$seller['email'] ?? '', $seller['phone'] ?? '', $seller['website'] ?? ''], static fn (mixed $v): bool => trim((string) $v) !== '');
        if ($contact !== []) {
            $footer[] = $e(implode(' · ', $contact));
        }
        $director = trim((string) ($seller['managing_director'] ?? ''));
        $register = array_filter([$director !== '' ? 'Geschäftsführung: ' . $director : '', $seller['register'] ?? ''], static fn (mixed $v): bool => trim((string) $v) !== '');
        if ($register !== []) {
            $footer[] = $e(implode(' · ', $register));
        }
        $bank = array_filter([$seller['bank_name'] ?? '', ($seller['iban'] ?? '') !== '' ? 'IBAN ' . $seller['iban'] : '', ($seller['bic'] ?? '') !== '' ? 'BIC ' . $seller['bic'] : ''], static fn (mixed $v): bool => trim((string) $v) !== '');
        if ($bank !== []) {
            $footer[] = $e(implode(' · ', $bank));
        }
        if (trim((string) ($seller['footer_note'] ?? '')) !== '') {
            $footer[] = $e($seller['footer_note']);
        }

        $viewNote = ($snapshot['einvoice']['format'] ?? '') === EInvoiceProfile::XRECHNUNG
            ? '<p><strong>' . $e('Ansicht zur elektronischen Rechnung ' . ($snapshot['number'] ?? '') . '. Maßgeblich ist die XML-Datei.') . '</strong></p>'
            : '';

        // Lange Wörter (Firmenname, Beschreibung, Bestellnummer) brechen in Zellen und Absätzen um statt über den Rand
        // zu laufen (Beträge bleiben ganz, weil die Tabelle ihren Spalten die volle Breite gibt, solange Platz ist).
        $css = 'body{font-family:DejaVu Sans,sans-serif;font-size:9.5pt;color:#1e293b;margin:1.6cm 1.8cm}td,p{overflow-wrap:anywhere}'
            . 'h1{font-size:16pt;margin:18pt 0 6pt}table{width:100%;border-collapse:collapse}'
            . '.sender{font-size:7.5pt;color:#64748b;border-bottom:1px solid #cbd5e1;margin-bottom:4pt}'
            . '.items th,.items td{border-bottom:1px solid #e2e8f0;padding:4pt;text-align:left}.items th{background:#f1f5f9}'
            . '.r{text-align:right}.sum{width:55%;margin-left:45%;margin-top:8pt}.sum td{padding:2pt 4pt}'
            . '.total td{font-weight:bold;border-top:1px solid #1e293b}.notes{margin-top:14pt}.foot{margin-top:24pt;font-size:7.5pt;color:#64748b}';

        return '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><title>' . $e($title . ' ' . ($snapshot['number'] ?? '')) . '</title><style>' . $css . '</style></head><body>'
            . '<div class="sender">' . $e(trim(($seller['name'] ?? '') . ' · ' . ($seller['street'] ?? '') . ' · ' . trim(($seller['zip'] ?? '') . ' ' . ($seller['city'] ?? '')), ' ·')) . '</div>'
            . '<table><tr><td>' . $customerLine . '</td><td><table>' . $meta . '</table></td></tr></table>'
            . '<h1>' . $e($title) . '</h1>' . $viewNote
            . '<table class="items"><thead><tr><th>Pos.</th><th>Leistung</th><th class="r">Menge</th><th class="r">Einzelpreis (netto)</th><th class="r">USt</th><th class="r">Betrag (netto)</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<table class="sum">' . $sum . '</table>'
            . '<div class="notes">' . implode('', array_map(static fn (string $note): string => '<p>' . htmlspecialchars($note, ENT_QUOTES, 'UTF-8') . '</p>', $notes)) . '</div>'
            . '<div class="foot"><p>' . $sellerLine . '</p><p>' . implode('</p><p>', $footer) . '</p></div>'
            . '</body></html>';
    }

    // ── Einstellungen ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return array<string, string> wirksame Einstellungen (Standardwerte ergänzt)
     */
    public function settings(): array
    {
        try {
            $stored = ($this->readSettings)();
        } catch (\Throwable) {
            $stored = [];
        }
        $settings = self::SETTING_DEFAULTS;
        foreach (self::SETTING_DEFAULTS as $key => $default) {
            if (isset($stored[$key]) && is_scalar($stored[$key])) {
                $settings[$key] = trim((string) $stored[$key]);
            }
        }
        if (self::validateFormat($settings['number_format']) !== null) {
            $settings['number_format'] = self::DEFAULT_NUMBER_FORMAT;
        }
        if (self::validateFormat($settings['cancellation_format']) !== null) {
            $settings['cancellation_format'] = self::DEFAULT_CANCELLATION_FORMAT;
        }
        if (!isset(self::TAX_MODES[$settings['tax_mode']])) {
            $settings['tax_mode'] = self::TAX_STANDARD;
        }
        // Ohne die Spalten (Datenbank-Update steht aus, ältere Sicherung) bleibt die E-Rechnung aus wie in 4.5.4.
        if (!isset(self::EINVOICE_MODES[$settings['einvoice_mode']])
            || ($settings['einvoice_mode'] !== self::EINVOICE_OFF && !$this->einvoiceAvailable())) {
            $settings['einvoice_mode'] = self::EINVOICE_OFF;
        }

        return $settings;
    }

    /** Hat `invoices` die Spalten der E-Rechnung (Schema v36)? */
    public function einvoiceAvailable(): bool
    {
        if (!$this->einvoiceColumns) {
            try {
                $columns = implode(', ', array_keys(\CMS\Services\Schema\SchemaV36::COLUMNS['invoices']));
                $this->einvoiceColumns = $this->db->getPdo()->query("SELECT {$columns} FROM {$this->prefix}invoices WHERE 1 = 0") !== false;
            } catch (\Throwable) {
                return false;
            }
        }

        return $this->einvoiceColumns;
    }

    /**
     * Angaben des Absenders, die nur die E-Rechnung braucht. Land: eigene Auswahl, sonst aus der Anschrift; leer, wenn sich daraus kein
     * Ländercode ergibt. Das Telefon steht in seller().
     *
     * @param array<string, string>|null $seller Anschrift, falls schon gelesen
     * @return array{country_code: string, contact_name: string}
     */
    public function einvoiceSeller(?array $settings = null, ?array $seller = null): array
    {
        $settings ??= $this->settings();

        return [
            'country_code' => CountryCodes::code($settings['sender_country_code'] !== ''
                ? $settings['sender_country_code'] : (string) (($seller ?? $this->seller($settings)['data'])['country'] ?? '')) ?? '',
            'contact_name' => $settings['sender_contact'],
        ];
    }

    /** Rechnung mit Reverse Charge, auf der die eigene USt-IdNr. fehlt (B46-02)? Nur für Hinweise, die Rechnung bleibt gültig. */
    public static function lacksOwnVatId(array $snapshot): bool
    {
        return ($snapshot['tax_mode'] ?? '') === self::TAX_REVERSE_CHARGE && trim((string) ($snapshot['seller']['vat_id'] ?? '')) === '';
    }

    /** Hinweis für die Verwaltung: Reverse Charge ist eingestellt oder kam schon vor, aber die eigene USt-IdNr. fehlt (B46-02). */
    public function needsOwnVatIdHint(?array $settings = null): bool
    {
        $settings ??= $this->settings();
        if ($this->seller($settings)['data']['vat_id'] !== '') {
            return false;
        }

        return $settings['tax_mode'] === self::TAX_REVERSE_CHARGE
            || $this->db->get_var("SELECT 1 FROM {$this->prefix}invoices WHERE tax_mode = ? LIMIT 1", [self::TAX_REVERSE_CHARGE]) !== null;
    }

    /**
     * Absenderdaten: eigene Einstellung, sonst Rechtstexte-Profil. `sources` nennt die Herkunft je Feld.
     *
     * @return array{data: array<string, string>, sources: array<string, string>}
     */
    public function seller(?array $settings = null): array
    {
        $settings ??= $this->settings();
        try {
            $profile = ($this->readLegalProfile)();
        } catch (\Throwable) {
            $profile = [];
        }
        $p = static fn (string $key): string => trim((string) ($profile[$key] ?? ''));
        $data = [];
        $sources = [];
        $take = static function (string $field, string $own, string $fallback) use (&$data, &$sources): void {
            $data[$field] = $own !== '' ? $own : $fallback;
            $sources[$field] = $own !== '' ? 'invoices' : ($fallback !== '' ? 'legal_profile' : '');
        };

        $profileName = $p('legal_profile_entity_type') === 'private' || $p('legal_profile_company_name') === ''
            ? $p('legal_profile_owner_name')
            : $p('legal_profile_company_name');
        if ($profileName !== '' && $p('legal_profile_legal_form') !== '' && $p('legal_profile_entity_type') !== 'private'
            && stripos($profileName, $p('legal_profile_legal_form')) === false) {
            $profileName .= ' ' . $p('legal_profile_legal_form');
        }
        $take('name', $settings['sender_name'], $profileName);
        foreach (['street' => 'sender_street', 'zip' => 'sender_zip', 'city' => 'sender_city', 'country' => 'sender_country', 'email' => 'sender_email', 'vat_id' => 'vat_id'] as $field => $key) {
            $take($field, $settings[$key], $p(self::LEGAL_PROFILE_FALLBACK[$key]));
        }
        $take('tax_number', $settings['tax_number'], '');
        $take('phone', $settings['sender_phone'] ?? '', $p('legal_profile_phone'));
        $take('website', '', $p('legal_profile_website'));
        $take('managing_director', '', $p('legal_profile_managing_director'));
        $take('register', '', trim($p('legal_profile_register_court') . ' ' . $p('legal_profile_register_number')));
        foreach (['bank_name', 'iban', 'bic', 'footer_note'] as $key) {
            $take($key, $settings[$key], '');
        }

        return ['data' => $data, 'sources' => $sources];
    }

    /**
     * @param array<string, mixed> $post
     * @return array{success: bool, message?: string, error?: string}
     */
    public function saveSettings(array $post): array
    {
        $text = static fn (string $key, int $max): string => mb_substr(trim(\CMS\PlainText::stripTags(is_scalar($post[$key] ?? null) ? (string) $post[$key] : '')), 0, $max);
        $values = [];
        foreach (['number_format', 'cancellation_format'] as $key) {
            $values[$key] = $text($key, 40);
            $error = self::validateFormat($values[$key]);
            if ($error !== null) {
                return ['success' => false, 'error' => ($key === 'number_format' ? 'Rechnungen: ' : 'Storno-Rechnungen: ') . $error];
            }
        }
        $mode = $text('tax_mode', 20);
        if (!isset(self::TAX_MODES[$mode])) {
            return ['success' => false, 'error' => 'Unbekannter Steuermodus.'];
        }
        $values['tax_mode'] = $mode;
        $rejected = new \CMS\Http\RejectedInput();
        $values['start_number'] = (string) $rejected->number('Startnummer neuer Nummernkreise', $post['start_number'] ?? null, 1, 999999999, (int) $this->settings()['start_number']);
        $values['auto_create'] = !empty($post['auto_create']) ? '1' : '0';
        $values['send_mail'] = !empty($post['send_mail']) ? '1' : '0';
        foreach (['sender_name' => 150, 'sender_street' => 150, 'sender_zip' => 20, 'sender_city' => 100, 'sender_country' => 100,
            'tax_number' => 40, 'vat_id' => 20, 'bank_name' => 100, 'bic' => 11, 'exempt_note' => 300, 'footer_note' => 300] as $key => $max) {
            $values[$key] = $text($key, $max);
        }
        $email = $text('sender_email', 150);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['success' => false, 'error' => 'Bitte eine gültige Absender-E-Mail angeben.'];
        }
        $values['sender_email'] = $email;
        $iban = strtoupper((string) preg_replace('/\s+/', '', $text('iban', 40)));
        if ($iban !== '' && preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', $iban) !== 1) {
            return ['success' => false, 'error' => 'Die IBAN hat kein gültiges Format.'];
        }
        $values['iban'] = $iban;
        $values['vat_id'] = strtoupper((string) preg_replace('/\s+/', '', $values['vat_id']));
        $einvoice = $this->einvoiceInput($post);
        if ($einvoice['error'] !== '') {
            return ['success' => false, 'error' => $einvoice['error']];
        }
        $values += $einvoice['values'];

        return ($this->writeSettings)($values)
            ? $rejected->result('Rechnungseinstellungen gespeichert.')
            : ['success' => false, 'error' => 'Einstellungen konnten nicht gespeichert werden.'];
    }

    /**
     * Felder der E-Rechnung aus einem Formular (4.6.0). Es zählt nur, was das Formular mitschickt; die übrigen Einstellungen bleiben.
     *
     * @param array<string, mixed> $post
     * @return array{values: array<string, string>, error: string}
     */
    public function einvoiceInput(array $post): array
    {
        $text = static fn (string $key, int $max): string => mb_substr(trim(\CMS\PlainText::stripTags(is_scalar($post[$key] ?? null) ? (string) $post[$key] : '')), 0, $max);
        $values = [];
        $error = '';
        foreach (['sender_contact' => 100, 'sender_phone' => 50] as $key => $max) {
            if (isset($post[$key])) {
                $values[$key] = $text($key, $max);
            }
        }
        if (isset($post['sender_country_code'])) {
            $values['sender_country_code'] = $text('sender_country_code', 100);
            if ($values['sender_country_code'] !== '' && !CountryCodes::isCode($values['sender_country_code'])) {
                $error = 'Bitte ein Land aus der Liste wählen.';
            }
        }
        if (isset($post['einvoice_mode'])) {
            $values['einvoice_mode'] = $text('einvoice_mode', 20);
            $values['einvoice_allow_xrechnung'] = !empty($post['einvoice_allow_xrechnung']) ? '1' : '0';
            if ($error === '' && !isset(self::EINVOICE_MODES[$values['einvoice_mode']])) {
                $error = 'Unbekannte Auswahl für E-Rechnungen.';
            } elseif ($error === '' && $values['einvoice_mode'] !== self::EINVOICE_OFF && !$this->einvoiceAvailable()) {
                $error = 'E-Rechnungen lassen sich erst nach dem Datenbank-Update einschalten. Starte es unter Updates.';
            }
        }

        return ['values' => $values, 'error' => $error];
    }

    /**
     * Speichert nur einzelne Einstellungen dieser Gruppe (4.6.0), zum Beispiel die geprüften Werte aus einvoiceInput().
     *
     * @param array<string, string> $values
     */
    public function storeSettings(array $values): bool
    {
        return ($this->writeSettings)(array_intersect_key($values, self::SETTING_DEFAULTS));
    }

    // ── Rechnungen erstellen ───────────────────────────────────────────────────────────────────────────────────

    /**
     * Rechnung für eine bezahlte Bestellung. Idempotent: Hat die Bestellung bereits eine nicht stornierte Rechnung,
     * wird diese zurückgegeben (`existing`).
     *
     * Seit 4.6.0 kennt `$options` dazu:
     * - `einvoice`: Auswahl der Verwaltung für diese Rechnung, `pdf`, `zugferd` oder `xrechnung`; leer oder ohne Schlüssel entscheidet
     *   {@see EInvoicePolicy}. Ein `pdf` anstelle einer E-Rechnung steht im Audit-Protokoll.
     * - `customer`: abweichende Angaben zum Empfänger nur für diese Rechnung: `type` (`business`|`private`), `company`, `name`, `street`,
     *   `zip`, `city`, `country`, `email`, `vat_id`, `buyer_reference`. Die Bestellung bleibt unverändert.
     * - `service_period`: fester Leistungszeitraum `{start, end}` statt der Berechnung.
     *
     * Entscheidet die Automatik nicht (`blocked`), enthält die Antwort `reason` und `missing`.
     *
     * @param array{period_end?: int, tax_mode?: string, customer_vat_id?: string, send_mail?: bool, created_by?: int, source?: string,
     *     einvoice?: string, customer?: array<string, string>, service_period?: array{start: string, end: string}} $options
     * @return array{success: bool, invoice?: array<string, mixed>, existing?: bool, error?: string, missing?: list<string>, reason?: string}
     */
    public function createForOrder(int $orderId, array $options = []): array
    {
        $order = $this->loadOrder($orderId);
        if ($order === null) {
            return ['success' => false, 'error' => 'Bestellung nicht gefunden.'];
        }
        if (!in_array(strtolower(trim((string) ($order->status ?? ''))), self::PAID_STATUSES, true)) {
            return ['success' => false, 'error' => 'Rechnungen werden nur für bezahlte Bestellungen erstellt.'];
        }
        $existing = $this->activeInvoiceIdForOrder($orderId);
        if ($existing !== null) {
            return ['success' => true, 'existing' => true, 'invoice' => (array) $this->invoice($existing)];
        }

        $settings = $this->settings();
        $now = ($this->clock)();
        $built = $this->buildInvoiceSnapshot($order, $settings, $options, $now);
        if (isset($built['error'])) {
            return ['success' => false, 'error' => $built['error']];
        }
        $snapshot = $built['snapshot'];
        $decision = $built['decision'];
        if ($decision['blocked']) {
            $missing = array_values(array_unique([...self::missingMandatoryFields(['number' => 'x'] + $snapshot), EInvoicePolicy::blockedLabel($decision)]));
            $this->log('warning', 'Rechnung nicht erstellt: Die Automatik legt kein Format fest.', ['reason' => $decision['reason'], 'missing' => $missing, 'order' => $orderId]);

            return ['success' => false, 'error' => 'Keine Rechnung erstellt. Es fehlt: ' . implode(', ', $missing) . '.', 'missing' => $missing, 'reason' => $decision['reason']];
        }

        $result = $this->issue(
            $snapshot,
            $settings['number_format'],
            (int) $settings['start_number'],
            [
                'type' => self::TYPE_INVOICE,
                'order_id' => $orderId,
                'user_id' => (int) ($order->user_id ?? 0) ?: null,
                'cancels_invoice_id' => null,
                'created_by' => (int) ($options['created_by'] ?? 0) ?: null,
            ],
            fn (): ?string => $this->activeInvoiceIdForOrder($orderId) !== null ? 'Für diese Bestellung wurde soeben eine Rechnung erstellt.' : null,
            $options['send_mail'] ?? ($settings['send_mail'] === '1'),
            $now
        );
        if (!empty($result['success']) && empty($result['existing']) && $built['plain_instead']) {
            try {
                ($this->audit)('invoices.plain_pdf', 'Rechnung ausdrücklich als einfaches PDF statt als E-Rechnung erstellt', (int) $result['invoice']['id'], [
                    'invoice' => $result['invoice']['invoice_number'], 'order_id' => $orderId, 'user_id' => (int) ($options['created_by'] ?? 0),
                ]);
            } catch (\Throwable $e) {
                $this->log('error', 'Audit-Eintrag zum einfachen PDF fehlgeschlagen.', ['invoice' => $result['invoice']['id'], 'exception' => $e::class]);
            }
        }

        return $result;
    }

    /**
     * Vorschau ohne Vergabe (4.6.0): Format mit Grund und fehlende Angaben, wie createForOrder() mit denselben `$options` entscheiden
     * würde. `problems` nennt zusätzlich Feld und Regel (siehe EInvoiceRules::problems()).
     *
     * @param array<string, mixed> $options wie createForOrder()
     * @return array{error: string, format: string, reason: string, text: string, blocked: bool, missing: list<string>, problems: list<array<string, string>>, snapshot: array<string, mixed>}
     */
    public function previewForOrder(int $orderId, array $options = []): array
    {
        $order = $this->loadOrder($orderId);

        return $order === null
            ? self::previewResult(['error' => 'Bestellung nicht gefunden.'])
            : self::previewResult($this->buildInvoiceSnapshot($order, $this->settings(), $options, ($this->clock)()));
    }

    /**
     * Angaben zum Empfänger, wie sie in der Bestellung stehen, zum Vorbelegen des Formulars der Verwaltung (4.6.0). Schlüssel wie
     * `customer` in createForOrder(); wer nur geänderte Felder zurückgibt, erhält dieselbe Rechnung wie die Automatik.
     *
     * @return array{order_number: string, paid: bool, type_source: string, customer: array<string, string>}|null
     */
    public function recipientForOrder(int $orderId): ?array
    {
        $order = $this->loadOrder($orderId);
        if ($order === null) {
            return null;
        }
        $given = EInvoiceCustomer::forOrder($order);

        return [
            'order_number' => (string) ($order->order_number ?? ''),
            'paid' => in_array(strtolower(trim((string) ($order->status ?? ''))), self::PAID_STATUSES, true),
            'type_source' => $given['type_source'],
            'customer' => ['type' => $given['type'], 'buyer_reference' => $given['buyer_reference']] + self::orderCustomer($order),
        ];
    }

    /**
     * Snapshot eines Musters mit erfundenem Empfänger, aus denselben Schritten wie eine echte Rechnung (4.6.0). Vergibt keine Nummer
     * und speichert nichts.
     *
     * @param array<string, string> $settings wirksame Einstellungen, auch noch nicht gespeicherte
     * @return array{error: string, snapshot: array<string, mixed>}
     */
    public function sampleSnapshot(string $format, array $settings): array
    {
        $now = ($this->clock)();
        $reverse = $settings['tax_mode'] === self::TAX_REVERSE_CHARGE;
        $rate = $this->configuredTaxRate() ?? 19.0; // nie gespeichert: Vorgabe der Kasse
        $tax = $settings['tax_mode'] === self::TAX_STANDARD ? round(max(0.0, $rate), 2) : 0.0; // auf 100 Euro netto
        $order = (object) [
            'id' => 0, 'order_number' => 'MUSTER', 'plan_name' => 'Muster', 'billing_cycle' => 'yearly', 'payment_method' => 'invoice', 'currency' => 'EUR',
            'amount' => 100.0, 'tax_amount' => $tax, 'total_amount' => 100.0 + $tax, 'paid_at' => date('Y-m-d H:i:s', $now),
            'company' => 'Beispiel GmbH', 'forename' => 'Erika', 'lastname' => 'Mustermann', 'street' => 'Musterweg 1', 'email' => 'erika@kunde.example',
            'zip' => $reverse ? '1010' : '10115', 'city' => $reverse ? 'Wien' : 'Berlin', 'country' => $reverse ? 'Österreich' : 'Deutschland',
            'contact_data' => (string) json_encode(['customer_type' => EInvoiceCustomer::BUSINESS, 'buyer_reference' => 'MUSTER-1', 'vat_id' => $reverse ? 'ATU12345678' : '']),
        ];
        $settings['footer_note'] = trim('Muster, keine Rechnung. ' . $settings['footer_note']);
        $built = $this->buildInvoiceSnapshot($order, $settings, ['einvoice' => $format], $now);

        return ['error' => (string) ($built['error'] ?? ''), 'snapshot' => isset($built['snapshot']) ? ['number' => 'MUSTER'] + $built['snapshot'] : []];
    }

    /**
     * @param array<string, mixed> $built aus buildInvoiceSnapshot()
     * @return array{error: string, format: string, reason: string, text: string, blocked: bool, missing: list<string>, problems: list<array<string, string>>, snapshot: array<string, mixed>}
     */
    private static function previewResult(array $built): array
    {
        if (isset($built['error'])) {
            return ['error' => (string) $built['error'], 'format' => '', 'reason' => '', 'text' => '', 'blocked' => false, 'missing' => [], 'problems' => [], 'snapshot' => []];
        }
        $snapshot = $built['snapshot'];
        $decision = $built['decision'];
        $checked = ['number' => 'x'] + $snapshot;
        $missing = self::missingFields($checked);
        if ($decision['blocked']) {
            $missing[] = EInvoicePolicy::blockedLabel($decision);
        }

        return [
            'error' => '',
            'format' => $decision['format'],
            'reason' => $decision['reason'],
            'text' => EInvoicePolicy::text($decision['format'], $decision['reason'], (array) $snapshot['customer']),
            'blocked' => $decision['blocked'],
            'missing' => array_values(array_unique($missing)),
            'problems' => $decision['format'] !== '' ? EInvoiceRules::problems($checked, $decision['format']) : [],
            'snapshot' => $snapshot,
        ];
    }

    /**
     * Storno-Rechnung zu einer Rechnung (eigene Nummer, Verweis, negative Beträge). Je Rechnung genau eine.
     *
     * Das Storno hat das Format der Rechnung, unabhängig von der heutigen Einstellung (4.6.0). Nur zu einem einfachen PDF kann die
     * Verwaltung mit `$einvoice = 'zugferd'` ein anderes Format wählen.
     *
     * @return array{success: bool, invoice?: array<string, mixed>, error?: string, missing?: list<string>}
     */
    public function createCancellation(int $invoiceId, string $reason = '', int $actorId = 0, ?bool $sendMail = null, string $einvoice = ''): array
    {
        $original = $this->invoice($invoiceId);
        if ($original === null) {
            return ['success' => false, 'error' => 'Rechnung nicht gefunden.'];
        }
        if ($original['type'] !== self::TYPE_INVOICE) {
            return ['success' => false, 'error' => 'Eine Storno-Rechnung kann nicht storniert werden.'];
        }
        if ($this->cancellationIdFor($invoiceId) !== null) {
            return ['success' => false, 'error' => 'Diese Rechnung wurde bereits storniert.'];
        }
        $einvoiceFormat = $original['einvoice_format'];
        if ($einvoice !== '' && $einvoice !== ($einvoiceFormat !== '' ? $einvoiceFormat : EInvoicePolicy::PLAIN)) {
            if ($einvoiceFormat !== '' || $einvoice !== EInvoiceProfile::ZUGFERD) {
                return ['success' => false, 'error' => 'Das Storno hat das Format der ursprünglichen Rechnung. Nur zu einem einfachen PDF ist ZUGFeRD wählbar.'];
            }
            if (!$this->einvoiceAvailable()) {
                return ['success' => false, 'error' => 'E-Rechnungen sind erst nach dem Datenbank-Update möglich. Starte es unter Updates.'];
            }
            $einvoiceFormat = EInvoiceProfile::ZUGFERD;
        }

        $settings = $this->settings();
        $now = ($this->clock)();
        $source = $original['snapshot'];
        $negate = static fn (mixed $value): float => round(-1 * (float) $value, 2);
        $items = [];
        foreach ((array) ($source['items'] ?? []) as $item) {
            $item = (array) $item;
            $items[] = ['unit_net' => $negate($item['unit_net'] ?? 0), 'net' => $negate($item['net'] ?? 0), 'tax' => $negate($item['tax'] ?? 0)] + $item;
        }
        $byRate = [];
        foreach ((array) ($source['totals']['by_rate'] ?? []) as $rate) {
            $rate = (array) $rate;
            $byRate[] = ['net' => $negate($rate['net'] ?? 0), 'tax' => $negate($rate['tax'] ?? 0)] + $rate;
        }
        $seller = $this->seller($settings)['data'];
        $snapshot = [
            'version' => self::SNAPSHOT_VERSION,
            'type' => self::TYPE_CANCELLATION,
            'number' => '',
            'issued_at' => date('Y-m-d', $now),
            'service_period' => (array) ($source['service_period'] ?? []),
            'seller' => array_filter($seller, static fn (string $v): bool => $v !== '') !== [] ? $seller : (array) ($source['seller'] ?? []),
            'customer' => (array) ($source['customer'] ?? []),
            'items' => $items,
            'totals' => [
                'currency' => (string) ($source['totals']['currency'] ?? $original['currency']),
                'net' => $negate($source['totals']['net'] ?? 0),
                'tax' => $negate($source['totals']['tax'] ?? 0),
                'gross' => $negate($source['totals']['gross'] ?? 0),
                'by_rate' => $byRate,
            ],
            'tax_mode' => (string) ($source['tax_mode'] ?? self::TAX_STANDARD),
            'tax_note' => (string) ($source['tax_note'] ?? ''),
            'small_amount' => !empty($source['small_amount']),
            'order' => (array) ($source['order'] ?? []),
            'cancels' => ['id' => $invoiceId, 'number' => $original['invoice_number'], 'issued_at' => substr($original['issued_at'], 0, 10)],
            'reason' => mb_substr(trim(\CMS\PlainText::stripTags($reason)), 0, 300),
            'payment_note' => '',
        ];
        // Das Storno eines Snapshots Version 1 als einfaches PDF bleibt wie in 4.5.4.
        if ($einvoiceFormat !== '' || (int) ($source['version'] ?? 1) >= EInvoiceProfile::SNAPSHOT_VERSION) {
            $snapshot = $this->withEinvoice($snapshot, $settings, ['format' => $einvoiceFormat,
                'reason' => $einvoiceFormat === $original['einvoice_format'] ? EInvoicePolicy::REASON_ORIGINAL : EInvoicePolicy::REASON_MANUAL]);
        }

        return $this->issue(
            $snapshot,
            $settings['cancellation_format'],
            (int) $settings['start_number'],
            [
                'type' => self::TYPE_CANCELLATION,
                'order_id' => $original['order_id'] ?: null,
                'user_id' => $original['user_id'] ?: null,
                'cancels_invoice_id' => $invoiceId,
                'created_by' => $actorId ?: null,
            ],
            fn (): ?string => $this->cancellationIdFor($invoiceId) !== null ? 'Diese Rechnung wurde soeben storniert.' : null,
            $sendMail ?? ($settings['send_mail'] === '1'),
            $now
        );
    }

    /**
     * „Stornieren und neu ausstellen“ (4.6.0): erst die Storno-Rechnung, dann eine neue Rechnung für dieselbe Bestellung mit demselben
     * Leistungszeitraum. Scheitert der zweite Schritt an Angaben, bleibt das Storno bestehen und die Bestellung steht unter
     * „Bezahlte Bestellungen ohne Rechnung“. Ohne bezahlte Bestellung wird gar nicht erst storniert.
     *
     * @param array<string, mixed> $options wie createForOrder(); `created_by` und `send_mail` gelten für beide Schritte
     * @return array{success: bool, cancellation?: array<string, mixed>, invoice?: array<string, mixed>, error?: string, missing?: list<string>, reason?: string}
     *     `success` nur, wenn beide Schritte gelungen sind; `cancellation` ist gesetzt, sobald storniert wurde
     */
    public function cancelAndReissue(int $invoiceId, string $reason = '', array $options = []): array
    {
        $original = $this->invoice($invoiceId);
        if ($original === null) {
            return ['success' => false, 'error' => 'Rechnung nicht gefunden.'];
        }
        $order = $this->loadOrder((int) $original['order_id']);
        if ($order === null || !in_array(strtolower(trim((string) ($order->status ?? ''))), self::PAID_STATUSES, true)) {
            return ['success' => false, 'error' => 'Neu ausstellen geht nur, solange die Bestellung vorhanden und bezahlt ist. Nichts wurde storniert.'];
        }
        $choice = (string) ($options['einvoice'] ?? '');
        if ($choice !== '' && ($problem = $this->choiceProblem($choice)) !== '') {
            return ['success' => false, 'error' => $problem];
        }
        $cancelled = $this->createCancellation($invoiceId, $reason, (int) ($options['created_by'] ?? 0), isset($options['send_mail']) ? (bool) $options['send_mail'] : null);
        if (empty($cancelled['success'])) {
            return $cancelled;
        }
        $period = (array) ($original['snapshot']['service_period'] ?? []);
        if (!isset($options['service_period']) && !isset($options['period_end']) && ($period['start'] ?? '') !== '' && ($period['end'] ?? '') !== '') {
            $options['service_period'] = ['start' => (string) $period['start'], 'end' => (string) $period['end']];
        }
        $issued = $this->createForOrder((int) $original['order_id'], $options);
        if (empty($issued['success'])) {
            $issued['error'] = 'Storniert mit ' . $cancelled['invoice']['invoice_number'] . '. Die neue Rechnung fehlt noch: ' . ($issued['error'] ?? '');
        }

        return ['cancellation' => $cancelled['invoice']] + $issued;
    }

    /**
     * Mail mit PDF erneut senden (Admin).
     *
     * @return array{success: bool, message?: string, error?: string}
     */
    public function resendMail(int $invoiceId): array
    {
        $invoice = $this->invoice($invoiceId);
        if ($invoice === null) {
            return ['success' => false, 'error' => 'Rechnung nicht gefunden.'];
        }

        return $this->mailInvoice($invoice)
            ? ['success' => true, 'message' => 'Rechnung ' . $invoice['invoice_number'] . ' wurde zum Versand eingeplant.']
            : ['success' => false, 'error' => 'Versand nicht möglich (keine gültige E-Mail-Adresse, oder die Datei fehlt oder wurde verändert).'];
    }

    // ── Lesen, Rechte, Download ────────────────────────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>|null
     */
    public function invoice(int $id): ?array
    {
        $row = $id > 0 ? $this->db->get_row("SELECT * FROM {$this->prefix}invoices WHERE id = ? LIMIT 1", [$id]) : null;

        return $row !== null ? $this->mapInvoice($row, true) : null;
    }

    /**
     * @param array{q?: string, type?: string, user_id?: int, einvoice?: string} $filter
     * @param string $sort Sortierschlüssel aus ListRegistry (4.5.4); '' = neueste zuerst
     * @return list<array<string, mixed>>
     */
    public function listInvoices(array $filter = [], int $limit = 100, int $offset = 0, string $sort = ''): array
    {
        [$where, $params] = $this->invoiceFilter($filter);
        $rows = $this->db->get_results(
            "SELECT * FROM {$this->prefix}invoices{$where}"
            . ' ORDER BY ' . ($sort === '' ? self::LIST_ORDER : \CMS\Services\AdminLists\ListRegistry::orderSql('invoices', $sort)) . ' LIMIT ' . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset),
            $params
        ) ?: [];
        $cancelled = $this->cancelledIds(array_map(static fn (object $row): int => (int) $row->id, $rows));

        return array_map(fn (object $row): array => $this->mapInvoice($row, false) + ['is_cancelled' => isset($cancelled[(int) $row->id])], $rows);
    }

    /**
     * Anzahl der Rechnungen zu demselben Filter wie {@see self::listInvoices()}.
     *
     * @param array{q?: string, type?: string, user_id?: int, einvoice?: string} $filter
     */
    public function countInvoices(array $filter = []): int
    {
        [$where, $params] = $this->invoiceFilter($filter);

        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}invoices{$where}", $params);
    }

    /**
     * @param array{q?: string, type?: string, user_id?: int, einvoice?: string} $filter
     * @return array{0: string, 1: list<int|string>}
     */
    private function invoiceFilter(array $filter): array
    {
        $where = [];
        $params = [];
        $q = trim((string) ($filter['q'] ?? ''));
        if ($q !== '') {
            $where[] = 'invoice_number LIKE ?';
            $params[] = '%' . addcslashes(mb_substr($q, 0, 40), '%_\\') . '%';
        }
        if (in_array($filter['type'] ?? '', [self::TYPE_INVOICE, self::TYPE_CANCELLATION], true)) {
            $where[] = 'type = ?';
            $params[] = $filter['type'];
        }
        $einvoice = $filter['einvoice'] ?? '';
        if (is_string($einvoice) && EInvoicePolicy::isChoice($einvoice) && $this->einvoiceAvailable()) {
            $where[] = $einvoice === EInvoicePolicy::PLAIN ? 'einvoice_format IS NULL' : 'einvoice_format = ?';
            if ($einvoice !== EInvoicePolicy::PLAIN) {
                $params[] = $einvoice;
            }
        }
        if ((int) ($filter['user_id'] ?? 0) > 0) {
            $where[] = 'user_id = ?';
            $params[] = (int) $filter['user_id'];
        }

        return [$where !== [] ? ' WHERE ' . implode(' AND ', $where) : '', $params];
    }

    /**
     * Rechnungen des Kontos für den Mitgliederbereich (ohne gesperrte).
     *
     * @return list<array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $rows = $this->db->get_results(
            "SELECT * FROM {$this->prefix}invoices WHERE user_id = ? AND restricted_at IS NULL ORDER BY issued_at DESC, id DESC LIMIT 500",
            [$userId]
        ) ?: [];
        $cancelled = $this->cancelledIds(array_map(static fn (object $row): int => (int) $row->id, $rows));

        return array_map(fn (object $row): array => $this->mapInvoice($row, false) + ['is_cancelled' => isset($cancelled[(int) $row->id])], $rows);
    }

    /**
     * DSGVO-Auskunft (Art. 15): alle gespeicherten Rechnungen der Person – auch gesperrte –, zugeordnet über das
     * Konto oder die E-Mail-Adresse der Bestellung. Mit den Rechnungsdaten (Snapshot), ohne Speicherpfad.
     *
     * @return list<array<string, mixed>>
     */
    public function exportForPrivacy(int $userId, string $email): array
    {
        $email = strtolower(trim($email));
        if ($userId <= 0 && $email === '') {
            return [];
        }
        // 4.4.6: ohne Obergrenze, blockweise gelesen; vorher endete die Auskunft ohne Hinweis nach 2.000 Rechnungen.
        $invoices = [];
        do {
            $rows = $this->db->get_results(
                "SELECT * FROM {$this->prefix}invoices
                 WHERE (user_id = ? AND user_id > 0)
                    OR (? <> '' AND order_id IN (SELECT id FROM {$this->prefix}orders WHERE LOWER(email) = ? OR LOWER(customer_email) = ?))
                 ORDER BY issued_at ASC, id ASC LIMIT 1000 OFFSET " . count($invoices),
                [$userId, $email, $email, $email]
            ) ?: [];
            foreach ($rows as $row) {
                $invoice = $this->mapInvoice($row, true);
                // Grund und Zeichen stehen im Snapshot.
                unset($invoice['pdf_path'], $invoice['xml_path'], $invoice['einvoice_reason'], $invoice['einvoice_text'], $invoice['einvoice_glyphs']);
                if ($invoice['einvoice_format'] === '') {
                    unset($invoice['einvoice_format'], $invoice['einvoice_version'], $invoice['xml_sha256']);
                }
                $invoices[] = $invoice;
            }
        } while (count($rows) === 1000);

        return $invoices;
    }

    /**
     * Darf das Konto die Rechnung sehen? Eigentümer (nicht gesperrt) oder Recht `invoices.view`.
     *
     * @param array<string, mixed> $invoice
     */
    public static function canAccess(array $invoice, int $userId, bool $canViewAll): bool
    {
        if ($canViewAll) {
            return true;
        }

        return $userId > 0
            && (int) ($invoice['user_id'] ?? 0) === $userId
            && (string) ($invoice['restricted_at'] ?? '') === '';
    }

    /**
     * Datei für den Download – nur mit Recht, vorhandener Datei im Rechnungsbereich und passender SHA-256.
     *
     * @return array{path: string, filename: string, invoice: array<string, mixed>}|null
     */
    public function downloadFor(int $invoiceId, int $userId, bool $canViewAll): ?array
    {
        $invoice = $this->invoice($invoiceId);
        if ($invoice === null || !self::canAccess($invoice, $userId, $canViewAll)) {
            return null;
        }
        $path = $this->verifiedFile($invoice, 'pdf');

        return $path === null ? null : ['path' => $path, 'filename' => self::downloadName($invoice), 'invoice' => $invoice];
    }

    /**
     * XML der E-Rechnung für den Download (4.6.0), mit denselben Prüfungen wie downloadFor(). Rechnungen ohne XML ergeben null.
     *
     * @return array{path: string, filename: string, invoice: array<string, mixed>}|null
     */
    public function xmlDownloadFor(int $invoiceId, int $userId, bool $canViewAll): ?array
    {
        $invoice = $this->invoice($invoiceId);
        if ($invoice === null || !self::canAccess($invoice, $userId, $canViewAll) || $invoice['xml_path'] === '') {
            return null;
        }
        $path = $this->verifiedFile($invoice, 'xml');

        return $path === null ? null : ['path' => $path, 'filename' => self::xmlDownloadName($invoice), 'invoice' => $invoice];
    }

    /**
     * Pfad einer abgelegten Datei, wenn sie im Rechnungsbereich liegt und ihre SHA-256 stimmt.
     *
     * @param array<string, mixed> $invoice
     * @param 'pdf'|'xml' $type
     */
    private function verifiedFile(array $invoice, string $type): ?string
    {
        $label = $type === 'pdf' ? 'Rechnungs-PDF' : 'Rechnungs-XML';
        $path = $this->resolveFile((string) ($invoice[$type . '_path'] ?? ''), $type);
        if ($path === null) {
            $this->log('warning', $label . ' fehlt.', ['invoice' => $invoice['id']]);

            return null;
        }
        if (!hash_equals((string) $invoice[$type . '_sha256'], (string) hash_file('sha256', $path))) {
            $this->log('error', $label . ' wurde verändert (SHA-256 stimmt nicht).', ['invoice' => $invoice['id']]);

            return null;
        }

        return $path;
    }

    /** @param array<string, mixed> $invoice */
    public static function xmlDownloadName(array $invoice): string
    {
        return substr(self::downloadName($invoice), 0, -4) . '.xml';
    }

    /** @param array<string, mixed> $invoice */
    public static function downloadName(array $invoice): string
    {
        return (string) preg_replace('/[^A-Za-z0-9\-_.]+/', '_', (string) $invoice['invoice_number']) . '.pdf';
    }

    /**
     * Bezahlte Bestellungen ohne gültige Rechnung (Admin: manuell erstellen, z. B. Rechnungskauf). Bei eingeschalteter E-Rechnung nennt
     * `missing` die Angaben, an denen die Automatik scheitert, und `format_text` das vorgesehene Format mit Grund (4.6.0); sonst leer.
     *
     * @return list<array{id: int, order_number: string, customer: string, total: float, currency: string, created_at: string, missing: list<string>, format_text: string}>
     */
    public function ordersWithoutInvoice(int $limit = 50): array
    {
        $placeholders = implode(', ', array_fill(0, count(self::PAID_STATUSES), '?'));
        try {
            $rows = $this->db->get_results(
                "SELECT o.id, o.order_number, o.forename, o.lastname, o.company, o.customer_name, o.email, o.customer_email, o.total_amount, o.amount, o.tax_amount, o.currency, o.created_at
                 FROM {$this->prefix}orders o
                 WHERE LOWER(o.status) IN ({$placeholders})
                   AND NOT EXISTS (
                     SELECT 1 FROM {$this->prefix}invoices i
                     WHERE i.order_id = o.id AND i.type = 'invoice'
                       AND NOT EXISTS (SELECT 1 FROM {$this->prefix}invoices c WHERE c.cancels_invoice_id = i.id)
                   )
                 ORDER BY o.id DESC LIMIT " . max(1, min(200, $limit)),
                self::PAID_STATUSES
            ) ?: [];
        } catch (\Throwable $e) {
            $this->log('warning', 'Bestellungen ohne Rechnung konnten nicht gelesen werden.', ['exception' => $e->getMessage()]);

            return [];
        }

        $checks = $this->settings()['einvoice_mode'] === self::EINVOICE_OFF ? [] : $this->previewOrders(array_map(static fn (object $row): int => (int) $row->id, $rows));

        return array_map(static fn (object $row): array => [
            'id' => (int) $row->id,
            'order_number' => (string) $row->order_number,
            'customer' => trim((string) ($row->company ?? '') . ' ' . trim((string) ($row->forename ?? '') . ' ' . (string) ($row->lastname ?? ''))) ?: (string) ($row->customer_name ?? $row->email ?? $row->customer_email ?? ''),
            'total' => (float) ((float) ($row->total_amount ?? 0) > 0 ? $row->total_amount : (float) ($row->amount ?? 0) + (float) ($row->tax_amount ?? 0)),
            'currency' => (string) ($row->currency ?: 'EUR'),
            'created_at' => (string) $row->created_at,
            'missing' => $checks[(int) $row->id]['missing'] ?? [],
            'format_text' => $checks[(int) $row->id]['format_text'] ?? '',
        ], $rows);
    }

    /**
     * Prüft Bestellungen wie die Automatik, mit einer Abfrage für alle.
     *
     * @param list<int> $ids
     * @return array<int, array{missing: list<string>, format_text: string}>
     */
    private function previewOrders(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $checks = [];
        try {
            $settings = $this->settings();
            $shared = ['seller' => $this->seller($settings)['data'], 'rate' => $this->configuredTaxRate()];
            $orders = $this->db->get_results(
                "SELECT o.*, p.name AS plan_name FROM {$this->prefix}orders o LEFT JOIN {$this->prefix}subscription_plans p ON p.id = o.plan_id WHERE o.id IN ("
                . implode(', ', array_fill(0, count($ids), '?')) . ')',
                $ids
            ) ?: [];
            foreach ($orders as $order) {
                $preview = self::previewResult($this->buildInvoiceSnapshot($order, $settings, [], ($this->clock)(), $shared));
                $checks[(int) $order->id] = ['missing' => $preview['error'] !== '' ? [rtrim($preview['error'], '.')] : $preview['missing'], 'format_text' => $preview['text']];
            }
        } catch (\Throwable $e) {
            $this->log('warning', 'Bestellungen ohne Rechnung konnten nicht geprüft werden.', ['exception' => $e::class]);
        }

        return $checks;
    }

    /**
     * Nächste Nummern je Format zum aktuellen Datum (Vorschau im Admin, ohne Vergabe).
     *
     * @return array{invoice: string, cancellation: string}
     */
    public function nextNumbers(): array
    {
        $settings = $this->settings();
        $now = ($this->clock)();
        $preview = function (string $format) use ($settings, $now): string {
            $next = $this->db->get_var("SELECT next_number FROM {$this->prefix}invoice_sequences WHERE sequence_key = ?", [self::sequenceKey($format, $now)]);

            return self::formatNumber($format, $next !== null ? (int) $next : max(1, (int) $settings['start_number']), $now);
        };

        return ['invoice' => $preview($settings['number_format']), 'cancellation' => $preview($settings['cancellation_format'])];
    }

    // ── Dateien ohne Rechnung ──────────────────────────────────────────────────────────────────────────────────

    /**
     * PDF und XML im Rechnungsordner, zu denen keine Rechnung gehört (4.6.0), neueste zuerst. Sie bleiben, wenn PHP mitten in einer Vergabe
     * hart endet (Absturz, Stromausfall), oder wenn nur die Datenbank aus einer älteren Sicherung stammt; dann gehören sie zu Rechnungen,
     * die der Kunde schon hat. Deshalb löscht das CMS sie nie von selbst. Jüngere Dateien als ORPHAN_FILE_AGE und fremde Namen zählen nicht.
     *
     * @return list<array{path: string, size: int, modified: int, number_known: bool}> `number_known`: Zur Nummer im Namen gibt es eine Rechnung
     */
    public function orphanFiles(): array
    {
        if (!$this->einvoiceAvailable()) {
            return []; // vor dem Datenbank-Update ist nicht zu sagen, wozu ein XML gehört
        }
        $open = [];
        try {
            $base = rtrim(($this->storageDir)(''), '/\\') . DIRECTORY_SEPARATOR;
            // Erst die Dateien, dann die Zeilen: Eine Rechnung, die dazwischen entsteht, fällt so nicht auf.
            foreach (is_dir($base) ? (scandir($base, SCANDIR_SORT_NONE) ?: []) : [] as $year) {
                foreach (preg_match('/^\d{4}$/D', $year) === 1 && is_dir($base . $year) ? (scandir($base . $year, SCANDIR_SORT_NONE) ?: []) : [] as $name) {
                    $open[$year . '/' . $name] = true;
                }
            }
            $numbers = [];
            $rows = $open === [] ? [] : $this->db->getPdo()->query("SELECT pdf_path, xml_path FROM {$this->prefix}invoices", \PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                unset($open[(string) $row['pdf_path']], $open[(string) ($row['xml_path'] ?? '')]);
                $numbers[substr((string) $row['pdf_path'], 0, -13)] = true;
            }
        } catch (\Throwable $e) {
            $this->log('warning', 'Rechnungsordner konnte nicht abgeglichen werden.', ['exception' => $e::class]);

            return [];
        }
        $files = [];
        $limit = ($this->clock)() - self::ORPHAN_FILE_AGE;
        foreach (array_keys($open) as $path) {
            if (preg_match(self::FILE_PATTERN, $path) !== 1 || !is_file($base . $path) || is_link($base . $path)) {
                continue;
            }
            $modified = (int) @filemtime($base . $path);
            if ($modified > 0 && $modified <= $limit) {
                $files[] = ['path' => $path, 'size' => (int) @filesize($base . $path), 'modified' => $modified, 'number_known' => isset($numbers[substr($path, 0, -13)])];
            }
        }
        usort($files, static fn (array $a, array $b): int => [$b['modified'], $a['path']] <=> [$a['modified'], $b['path']]);

        return $files;
    }

    /**
     * Entfernt ausgewählte Dateien ohne Rechnung, höchstens ORPHAN_FILE_LIMIT. Prüft jede Datei direkt davor noch einmal: Name, Ort, Alter und
     * dass keine Rechnung auf sie zeigt. Im Zweifel bleibt die Datei.
     *
     * @param array<mixed> $paths `path` aus orphanFiles()
     * @return array{removed: list<string>, kept: list<string>}
     */
    public function removeOrphanFiles(array $paths): array
    {
        $result = ['removed' => [], 'kept' => []];
        $base = (string) realpath(($this->storageDir)(''));
        foreach (array_slice(array_unique(array_filter($paths, is_string(...))), 0, self::ORPHAN_FILE_LIMIT) as $path) {
            $gone = false;
            try {
                if (preg_match(self::FILE_PATTERN, $path, $m) === 1 && $this->einvoiceAvailable()) {
                    $file = $base . DIRECTORY_SEPARATOR . strtr($path, '/', DIRECTORY_SEPARATOR);
                    // resolveFile() folgt Verknüpfungen; nur eine Datei, die wirklich hier liegt, kommt infrage.
                    $gone = $this->resolveFile($path, $m[1]) === $file
                        && (int) filemtime($file) <= ($this->clock)() - self::ORPHAN_FILE_AGE
                        && $this->db->get_var("SELECT 1 FROM {$this->prefix}invoices WHERE pdf_path = ? OR xml_path = ? LIMIT 1", [$path, $path]) === null
                        && @unlink($file);
                }
            } catch (\Throwable $e) {
                $this->log('warning', 'Datei ohne Rechnung nicht entfernt.', ['exception' => $e::class]);
            }
            $result[$gone ? 'removed' : 'kept'][] = $path;
        }

        return $result;
    }

    // ── Aufbewahrung und DSGVO ─────────────────────────────────────────────────────────────────────────────────

    /**
     * DSGVO-Löschung: Rechnungen bleiben (Aufbewahrungspflicht § 147 AO, § 14b UStG; Art. 17 Abs. 3 lit. b DSGVO),
     * erhalten aber einen Sperrvermerk (Art. 18 DSGVO) – danach nur noch im Admin sichtbar. Mit `$email` (geprüft) auch
     * Rechnungen ohne Konto, zugeordnet über die Adresse der Bestellung wie in der Auskunft (4.4.6).
     */
    public function restrictForUser(int $userId, string $email = ''): int
    {
        $email = mb_strtolower(trim($email));
        $where = [];
        $params = [date('Y-m-d H:i:s', ($this->clock)())];
        if ($userId > 0) {
            $where[] = 'user_id = ?';
            $params[] = $userId;
        }
        if ($email !== '') {
            $where[] = "(user_id IS NULL AND order_id IN (SELECT id FROM {$this->prefix}orders WHERE LOWER(email) = ? OR LOWER(customer_email) = ?))";
            array_push($params, $email, $email);
        }
        if ($where === []) {
            return 0;
        }

        return $this->db->execute(
            "UPDATE {$this->prefix}invoices SET restricted_at = ? WHERE restricted_at IS NULL AND (" . implode(' OR ', $where) . ')',
            $params
        )->rowCount();
    }

    /** Rechnungen, deren 8-jährige Frist (ab Ende des Ausstellungsjahres) abgelaufen ist – nur Anzeige, nie Löschung. */
    public function countBeyondRetention(): int
    {
        $year = (int) date('Y', ($this->clock)()) - self::RETENTION_YEARS;

        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}invoices WHERE issued_at < ?", [sprintf('%04d-01-01 00:00:00', $year)]);
    }

    // ── Intern: Vergabe ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Nummer vergeben, PDF und bei einer E-Rechnung das XML erzeugen und ablegen, Zeile schreiben – alles in einer Transaktion.
     * Scheitert ein Schritt, werden Nummer und Zeile zurückgerollt und beide Dateien entfernt.
     *
     * @param array<string, mixed> $snapshot ohne Nummer
     * @param array{type: string, order_id: ?int, user_id: ?int, cancels_invoice_id: ?int, created_by: ?int} $row
     * @param \Closure(): ?string $precondition nach der Sperre geprüft (Doppelvergabe), Fehlermeldung oder null
     * @return array{success: bool, invoice?: array<string, mixed>, error?: string, missing?: list<string>}
     */
    private function issue(array $snapshot, string $format, int $startNumber, array $row, \Closure $precondition, bool $sendMail, int $now): array
    {
        // Pflichtangaben vor der Vergabe prüfen (Nummer als Platzhalter), damit keine Nummer verbraucht wird.
        $missing = self::missingFields(['number' => 'x'] + $snapshot);
        if ($missing !== []) {
            $this->log('warning', 'Rechnung nicht erstellt: Pflichtangaben fehlen.', ['missing' => $missing, 'order' => $row['order_id']]);

            return ['success' => false, 'error' => 'Pflichtangaben fehlen: ' . implode(', ', $missing) . '.', 'missing' => $missing];
        }

        $einvoice = (string) ($snapshot['einvoice']['format'] ?? '');
        $pdo = $this->db->getPdo();
        $nested = $pdo->inTransaction();
        $mysql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
        $key = self::sequenceKey($format, $now);
        $stamp = date('Y-m-d H:i:s', $now);
        $createSequence = fn () => $this->db->execute(
            ($mysql ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . " INTO {$this->prefix}invoice_sequences (sequence_key, next_number, updated_at) VALUES (?, ?, ?)",
            [$key, max(1, $startNumber), $stamp]
        );
        $lockSequence = fn (): mixed => $this->db->get_var(
            "SELECT next_number FROM {$this->prefix}invoice_sequences WHERE sequence_key = ?" . ($mysql ? ' FOR UPDATE' : ''),
            [$key]
        );
        // Zeile des Kreises vor der Transaktion anlegen (Autocommit, nur wenn sie fehlt): In der Transaktion nähme ein
        // INSERT IGNORE auf die vorhandene Zeile eine Lesesperre, und zwei Vergaben mit dieser Sperre geraten beim FOR UPDATE
        // in einen Deadlock (TMP-AP10-3). Innerhalb einer fremden Transaktion bleibt das Anlegen dort (Rückfall unten).
        if (!$nested && $this->db->get_var("SELECT 1 FROM {$this->prefix}invoice_sequences WHERE sequence_key = ?", [$key]) === null) {
            $createSequence();
        }
        for ($attempt = 1; ; $attempt++) {
            $written = [];
            $conflict = null;
            $hidden = null;
            $nested ? $pdo->exec('SAVEPOINT cms_invoice_issue') : $pdo->beginTransaction();
            try {
                if ($nested && $mysql) {
                    // Audit 4.2.0 (AP-10, Nachtrag 13.12.2026): Innerhalb der Transaktion eines Webhooks (Rechnung nach
                    // Zahlungseingang, Storno nach Erstattung) kann die Zeile nicht vorab im Autocommit entstehen. Ein
                    // `SELECT … FOR UPDATE` auf die fehlende Zeile nahm eine Lückensperre; zwei Webhooks mit dieser Sperre
                    // gerieten beim INSERT in einen Deadlock, der die ganze Transaktion des Webhooks zurückrollte. Das
                    // Upsert sperrt die Zeile sofort exklusiv (vorhanden oder neu angelegt), ohne Lücken- oder Lesesperre.
                    $this->db->execute(
                        "INSERT INTO {$this->prefix}invoice_sequences (sequence_key, next_number, updated_at) VALUES (?, ?, ?)
                         ON DUPLICATE KEY UPDATE sequence_key = sequence_key",
                        [$key, max(1, $startNumber), $stamp]
                    );
                }
                $sequenceNumber = $lockSequence();
                if ($sequenceNumber === null) {
                    $createSequence();
                    $sequenceNumber = $lockSequence();
                }
                $sequenceNumber = (int) $sequenceNumber;
                if ($sequenceNumber < 1) {
                    throw new \RuntimeException('Nummernkreis konnte nicht gelesen werden.');
                }
                $conflict = $precondition();
                if ($conflict === null && $nested && $mysql && $row['type'] === self::TYPE_INVOICE && $row['order_id'] !== null) {
                    $hidden = $this->invoiceMeanwhile($row['order_id'], $key, $sequenceNumber);
                    $conflict = $hidden !== null ? 'Für diese Bestellung wurde soeben eine Rechnung erstellt.' : null;
                }
                if ($conflict !== null) {
                    throw new \RuntimeException($conflict);
                }
                $number = self::formatNumber($format, $sequenceNumber, $now);
                if ($this->db->get_var("SELECT id FROM {$this->prefix}invoices WHERE invoice_number = ? LIMIT 1", [$number]) !== null) {
                    throw new \RuntimeException('Rechnungsnummer ' . $number . ' ist bereits vergeben (Nummernformat prüfen).');
                }
                $snapshot['number'] = $number;
                $missing = self::missingFields($snapshot);
                if ($missing !== []) {
                    throw new \RuntimeException('Pflichtangaben fehlen: ' . implode(', ', $missing));
                }

                $year = date('Y', $now);
                $base = $year . '/' . preg_replace('/[^A-Za-z0-9\-_.]+/', '_', $number) . '-' . bin2hex(random_bytes(4));
                $folder = rtrim(($this->storageDir)($year), '/\\') . DIRECTORY_SEPARATOR;
                $xml = '';
                if ($einvoice !== '') {
                    // Erst das XML ablegen: PDF/A-3 bettet genau diese Datei ein.
                    $xml = CiiBuilder::build($snapshot, $einvoice);
                    self::store($folder . basename($base) . '.xml', $xml, 'Rechnungs-XML', $written);
                }
                $html = self::renderHtml($snapshot);
                $pdf = $einvoice !== '' && EInvoiceProfile::isEmbedded($einvoice)
                    ? ($this->archivalRenderer)($html, $folder . basename($base) . '.xml', \CMS\Services\PdfService::facturXRdf(EInvoiceProfile::xmpLevel($einvoice)))
                    : ($this->pdfRenderer)($html);
                if (!str_starts_with($pdf, '%PDF')) {
                    throw new \RuntimeException('Das PDF konnte nicht erzeugt werden.');
                }
                $relative = $base . '.pdf';
                self::store($folder . basename($relative), $pdf, 'Rechnungs-PDF', $written);

                $totals = (array) $snapshot['totals'];
                $period = (array) $snapshot['service_period'];
                $this->db->execute(
                    "INSERT INTO {$this->prefix}invoices (invoice_number, sequence_key, sequence_number, type, order_id, user_id, cancels_invoice_id, issued_at,
                        service_period_start, service_period_end, currency, net_total, tax_total, gross_total, tax_mode, snapshot_json, pdf_path, pdf_sha256,
                        created_by, restricted_at, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?)",
                    [
                        $number, $key, $sequenceNumber, $row['type'], $row['order_id'], $row['user_id'], $row['cancels_invoice_id'], $stamp,
                        $period['start'] ?? null, $period['end'] ?? null, (string) $totals['currency'],
                        number_format((float) $totals['net'], 2, '.', ''), number_format((float) $totals['tax'], 2, '.', ''), number_format((float) $totals['gross'], 2, '.', ''),
                        (string) $snapshot['tax_mode'], (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                        $relative, hash('sha256', $pdf), $row['created_by'], $stamp,
                    ]
                );
                $invoiceId = (int) $this->db->lastInsertId();
                if ($einvoice !== '') {
                    // Eigene Anweisung: Ohne E-Rechnung bleibt der Weg auch vor dem Datenbank-Update auf v36 gangbar.
                    $this->db->execute(
                        "UPDATE {$this->prefix}invoices SET einvoice_format = ?, einvoice_version = ?, xml_path = ?, xml_sha256 = ? WHERE id = ?",
                        [$einvoice, (string) $snapshot['einvoice']['version'], $base . '.xml', hash('sha256', $xml), $invoiceId]
                    );
                }
                // Vergleichen-und-Setzen: läuft parallel eine zweite Vergabe, scheitert eine der beiden hier.
                $updated = $this->db->execute(
                    "UPDATE {$this->prefix}invoice_sequences SET next_number = next_number + 1, updated_at = ? WHERE sequence_key = ? AND next_number = ?",
                    [$stamp, $key, $sequenceNumber]
                )->rowCount();
                if ($updated !== 1) {
                    throw new \RuntimeException('Nummernkreis wurde parallel geändert – bitte erneut versuchen.');
                }
                $nested ? $pdo->exec('RELEASE SAVEPOINT cms_invoice_issue') : $pdo->commit();
                if ($nested) {
                    self::$uncommitted[] = ['service' => $this, 'id' => $invoiceId, 'files' => $written];
                }
                self::$unfinished = [];
                break;
            } catch (\Throwable $e) {
                try {
                    if ($nested) {
                        $pdo->exec('ROLLBACK TO SAVEPOINT cms_invoice_issue');
                        $pdo->exec('RELEASE SAVEPOINT cms_invoice_issue');
                    } elseif ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                } catch (\Throwable) {
                }
                foreach ($written as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
                self::$unfinished = [];
                // In der Transaktion eines Webhooks sieht $precondition() nur den Stand vom Beginn; ein gleichzeitiges Storno zeigt erst der
                // eindeutige Schlüssel (4.6.0).
                if ($conflict === null && $row['cancels_invoice_id'] !== null && $e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062
                    && $this->cancelledMeanwhile($row['cancels_invoice_id'])) {
                    $conflict = 'Diese Rechnung wurde soeben storniert.';
                }
                // Sperrkonflikt (Deadlock, Lock-Timeout, SQLite belegt): bis zu dreimal neu versuchen – die Nummer war nie vergeben.
                if (!$nested && $conflict === null && $attempt < self::MAX_ATTEMPTS && self::isRetryable($e)) {
                    usleep(100000 * $attempt);
                    continue;
                }
                if ($hidden !== null) {
                    // Die eigene Transaktion sieht diese Zeile nicht, deshalb wie gerade gelesen zurückgeben.
                    return ['success' => true, 'existing' => true, 'invoice' => $hidden];
                }
                if ($conflict !== null) {
                    $existing = $row['type'] === self::TYPE_INVOICE && $row['order_id'] !== null ? $this->activeInvoiceIdForOrder((int) $row['order_id']) : null;

                    return $existing !== null
                        ? ['success' => true, 'existing' => true, 'invoice' => (array) $this->invoice($existing)]
                        : ['success' => false, 'error' => $conflict];
                }
                $this->log('error', 'Rechnung konnte nicht erstellt werden.', ['order' => $row['order_id'], 'exception' => $e->getMessage()]);

                return ['success' => false, 'error' => 'Rechnung konnte nicht erstellt werden: ' . ($e instanceof \PDOException
                    ? 'Datenbank belegt oder Fehler beim Speichern – bitte erneut versuchen.'
                    : self::cleanError($e->getMessage()))];
            }
        }

        $invoice = (array) $this->invoice($invoiceId);
        if ($sendMail) {
            $this->mailInvoice($invoice);
        }
        try {
            Hooks::doAction('cms_invoice_created', $invoiceId, (string) $row['type'], (int) ($row['order_id'] ?? 0), (int) ($row['user_id'] ?? 0));
        } catch (\Throwable $e) {
            $this->log('warning', 'Hook cms_invoice_created fehlgeschlagen.', ['exception' => $e->getMessage()]);
        }

        return ['success' => true, 'invoice' => $invoice];
    }

    /**
     * Nach dem Ende einer Transaktion, in der Rechnungen entstanden sind (Webhook, 4.6.0). Nach einem Rollback entfernt der Aufruf die
     * Dateien der zurückgerollten Rechnungen; gibt es die Zeile noch, bleiben sie.
     */
    public static function afterTransaction(bool $committed): void
    {
        $entries = self::$uncommitted;
        self::$uncommitted = [];
        if ($committed) {
            return;
        }
        foreach ($entries as ['service' => $service, 'id' => $id, 'files' => $files]) {
            try {
                if ($service->invoice($id) !== null) {
                    continue;
                }
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            } catch (\Throwable $e) {
                $service->log('warning', 'Dateien einer zurückgerollten Rechnung nicht entfernt.', ['exception' => $e::class]);
            }
        }
    }

    /**
     * Am Ende von PHP: Bricht ein Laufzeit- oder Speicherlimit eine Vergabe ab, läuft kein `catch`. Die Datenbank rollt von selbst
     * zurück, die schon geschriebenen Dateien mit Kundendaten blieben liegen (4.6.0).
     */
    private static function removeUnfinished(): void
    {
        foreach (array_keys(self::$unfinished) as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        self::$unfinished = [];
        try {
            foreach (self::$uncommitted as ['service' => $service]) {
                // Eine jetzt noch offene Transaktion verwirft PHP ohnehin; erst danach ist die Zeile sicher weg.
                if ($service->db->getPdo()->inTransaction()) {
                    $service->db->getPdo()->rollBack();
                }
            }
            self::afterTransaction(false);
        } catch (\Throwable) {
            // Ohne Datenbank bleibt offen, ob die Rechnung gespeichert ist: Dateien behalten.
        }
    }

    /**
     * Legt eine Datei exklusiv an und merkt sie vor, damit ein Abbruch sie entfernt.
     *
     * @param list<string> $written
     */
    private static function store(string $path, string $bytes, string $label, array &$written): void
    {
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new \RuntimeException($label . ' konnte nicht gespeichert werden.');
        }
        $written[] = $path;
        self::$unfinished[$path] = true;
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(self::removeUnfinished(...));
        }
        $ok = @fwrite($handle, $bytes) === strlen($bytes);
        $ok = fclose($handle) && $ok;
        if (!$ok) {
            throw new \RuntimeException($label . ' konnte nicht vollständig gespeichert werden.');
        }
        @chmod($path, 0640);
    }

    /**
     * @param array<string, mixed> $options siehe createForOrder()
     * @param array<string, string> $settings
     * @param array{seller?: array<string, string>, rate?: float|null} $shared einmal gelesene Angaben für viele Bestellungen
     * @return array{snapshot?: array<string, mixed>, decision?: array{format: string, reason: string, blocked: bool}, plain_instead?: bool, error?: string}
     */
    private function buildInvoiceSnapshot(object $order, array $settings, array $options, int $now, array $shared = []): array
    {
        $choice = is_scalar($options['einvoice'] ?? null) ? (string) $options['einvoice'] : '';
        if ($choice !== '' && ($problem = $this->choiceProblem($choice)) !== '') {
            return ['error' => $problem];
        }
        $contact = json_decode((string) ($order->contact_data ?? ''), true);
        $contact = is_array($contact) ? $contact : [];
        $vatInput = trim((string) ($options['customer_vat_id'] ?? ''));
        $customer = self::orderCustomer($order, $vatInput);
        $changed = self::customerChanges($options['customer'] ?? null);
        if (isset($changed['vat_id']) && $changed['vat_id'] !== '' && $changed['vat_id'] !== EInvoiceCustomer::normalizeVatId($customer['vat_id'])) {
            // Nur eine geänderte Nummer ist eine Eingabe der Verwaltung; ein vorbelegtes, unverändertes Feld nicht (D46-17).
            $vatInput = $changed['vat_id'];
        }
        $customer = array_intersect_key($changed, $customer) + $customer;
        // Ohne Angabe des Kunden entscheidet die Firma, auch eine hier geänderte (D46-08).
        $given = EInvoiceCustomer::forOrder(['company' => $customer['company'], 'contact_data' => (string) ($order->contact_data ?? '')]);
        $type = $changed['type'] ?? ($given['type_source'] === EInvoiceCustomer::SOURCE_GIVEN || !isset($changed['company'])
            ? $given['type'] : ($customer['company'] !== '' ? EInvoiceCustomer::BUSINESS : EInvoiceCustomer::PRIVATE));
        if ($customer['name'] === '' && $customer['company'] !== '') {
            $customer['name'] = $customer['company'];
            $customer['company'] = '';
        }

        $currency = strtoupper(substr(trim((string) ($order->currency ?? 'EUR')) ?: 'EUR', 0, 3));
        $net = round((float) ($order->amount ?? 0), 2);
        $tax = round((float) ($order->tax_amount ?? 0), 2);
        $gross = round((float) ($order->total_amount ?? 0), 2);
        if ($gross <= 0.0) {
            $gross = round($net + $tax, 2);
        }

        $mode = (string) ($options['tax_mode'] ?? '') !== '' ? (string) $options['tax_mode'] : $settings['tax_mode'];
        if (!isset(self::TAX_MODES[$mode])) {
            return ['error' => 'Unbekannter Steuermodus.'];
        }
        // Reverse Charge automatisch: Regelbesteuerung, keine Steuer berechnet, EU-Ausland mit USt-IdNr. Die Nummer, die der Kunde im
        // Bestellablauf angibt (4.6.0, dort immer mit `customer_type`), ändert nichts, solange ein Hinweis zur Befreiung gilt (D46-17):
        // Sonst würde aus der steuerfreien Leistung eines befreiten Betreibers Reverse Charge. Eine Nummer der Verwaltung wirkt wie bisher.
        $country = self::countryCode($customer['country']);
        $exemptStays = $vatInput === '' && isset($contact['customer_type']) && $settings['exempt_note'] !== '';
        if ($mode === self::TAX_STANDARD && !$exemptStays && $tax == 0.0 && $customer['vat_id'] !== '' && $country !== 'DE' && in_array($country, self::EU_COUNTRIES, true)) {
            $mode = self::TAX_REVERSE_CHARGE;
        }

        if ($mode === self::TAX_SMALL_BUSINESS) {
            $net = $gross;
            $tax = 0.0;
            $rate = 0.0;
        } elseif ($mode === self::TAX_REVERSE_CHARGE) {
            if ($tax > 0.0) {
                return ['error' => 'Reverse Charge: Die Bestellung enthält Umsatzsteuer – Rechnung bitte manuell prüfen.'];
            }
            $gross = $net;
            $rate = 0.0;
        } else {
            if (abs($net + $tax - $gross) > 0.01) {
                return ['error' => 'Die Beträge der Bestellung sind widersprüchlich (Netto + Steuer ≠ Brutto).'];
            }
            $rate = self::taxRate($net, $tax, array_key_exists('rate', $shared) ? $shared['rate'] : $this->configuredTaxRate());
        }
        if ($gross <= 0.0) {
            return ['error' => 'Die Bestellung hat keinen Rechnungsbetrag.'];
        }

        $cycle = strtolower(trim((string) ($order->billing_cycle ?? 'monthly')));
        $cycleLabel = ['monthly' => 'monatlich', 'yearly' => 'jährlich', 'lifetime' => 'einmalig (unbefristet)'][$cycle] ?? $cycle;
        $plan = trim((string) ($order->plan_name ?? ''));
        $description = ($plan !== '' ? 'Abonnement „' . $plan . '“' : 'Abonnement') . ' – ' . $cycleLabel;
        $paidAt = trim((string) ($order->paid_at ?? '')) !== '' ? (string) $order->paid_at : (string) ($order->updated_at ?? $order->created_at ?? '');
        $paidTs = strtotime($paidAt) ?: $now;

        $small = $gross <= self::SMALL_AMOUNT_LIMIT
            && ($customer['street'] === '' || $customer['zip'] === '' || $customer['city'] === '' || $customer['name'] === '');

        $snapshot = [
            'version' => self::SNAPSHOT_VERSION,
            'type' => self::TYPE_INVOICE,
            'number' => '',
            'issued_at' => date('Y-m-d', $now),
            'service_period' => self::fixedPeriod($options['service_period'] ?? null)
                ?? self::servicePeriod($cycle, $paidTs, isset($options['period_end']) ? (int) $options['period_end'] : null),
            'seller' => $shared['seller'] ?? $this->seller($settings)['data'],
            'customer' => $customer,
            'items' => [[
                'description' => $description,
                'quantity' => 1,
                'unit_net' => $net,
                'net' => $net,
                'tax_rate' => $rate,
                'tax' => $tax,
            ]],
            'totals' => [
                'currency' => $currency,
                'net' => $net,
                'tax' => $tax,
                'gross' => $gross,
                'by_rate' => [['rate' => $rate, 'net' => $net, 'tax' => $tax]],
            ],
            'tax_mode' => $mode,
            'tax_note' => $mode === self::TAX_STANDARD && $tax == 0.0 ? $settings['exempt_note'] : '',
            'small_amount' => $small,
            'order' => [
                'id' => (int) $order->id,
                'order_number' => (string) ($order->order_number ?? ''),
                'payment_method' => (string) ($order->payment_method ?? ''),
                'provider' => (string) ($order->provider ?? ''),
                'paid_at' => date('Y-m-d', $paidTs),
            ],
            'payment_note' => 'Der Rechnungsbetrag wurde am ' . date('d.m.Y', $paidTs) . ' beglichen.',
        ];

        // Ausgeschaltet und ohne Auswahl der Verwaltung bleibt der Snapshot bei Version 1, Byte für Byte wie in 4.5.4.
        if ($settings['einvoice_mode'] === self::EINVOICE_OFF && ($choice === '' || $choice === EInvoicePolicy::PLAIN)) {
            return ['snapshot' => $snapshot, 'decision' => EInvoicePolicy::decide($snapshot, $settings), 'plain_instead' => false];
        }
        $snapshot['customer'] += [
            'type' => $type,
            'type_source' => isset($changed['type']) ? EInvoiceCustomer::SOURCE_MANUAL : $given['type_source'],
            'country_code' => CountryCodes::code($customer['country']) ?? '',
            'buyer_reference' => $changed['buyer_reference'] ?? $given['buyer_reference'],
        ];
        $decision = EInvoicePolicy::decide($snapshot, $settings, $given['einvoice_format'], $choice);
        $automatic = $choice === EInvoicePolicy::PLAIN ? EInvoicePolicy::decide($snapshot, $settings, $given['einvoice_format']) : $decision;

        return [
            'snapshot' => $this->withEinvoice($snapshot, $settings, $decision),
            'decision' => $decision,
            'plain_instead' => $choice === EInvoicePolicy::PLAIN && ($automatic['format'] !== '' || $automatic['blocked']),
        ];
    }

    /**
     * Ergänzt einen Snapshot zu Version 2 (Aufbau: EInvoiceProfile).
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, string> $settings
     * @param array{format: string, reason: string} $decision
     * @return array<string, mixed>
     */
    private function withEinvoice(array $snapshot, array $settings, array $decision): array
    {
        $format = $decision['format'];
        $snapshot['version'] = EInvoiceProfile::SNAPSHOT_VERSION;
        $seller = (array) $snapshot['seller'];
        $own = $this->einvoiceSeller($settings, $seller);
        $snapshot['seller'] = array_filter($own, static fn (string $value): bool => $value !== '') + $seller + $own;
        $land = (string) $snapshot['seller']['country_code'];
        if ($format !== '' && $land !== '' && CountryCodes::code((string) ($seller['country'] ?? '')) !== $land) {
            // Weicht das gewählte Land von der Anschrift ab oder fehlt es dort, nennt auch das PDF das Land aus dem XML.
            $snapshot['seller']['country'] = CountryCodes::name($land);
        }
        $customer = (array) $snapshot['customer'];
        $snapshot['customer'] = $customer + [
            'type' => ($customer['company'] ?? '') !== '' ? EInvoiceCustomer::BUSINESS : EInvoiceCustomer::PRIVATE,
            'type_source' => EInvoiceCustomer::SOURCE_DERIVED,
            'country_code' => CountryCodes::code((string) ($customer['country'] ?? '')) ?? '',
            'buyer_reference' => '',
        ];
        $snapshot['items'] = array_map(static fn (mixed $item): array => (array) $item + ['unit' => 'C62'], (array) $snapshot['items']);
        $snapshot['payment'] = EInvoiceProfile::payment($snapshot);
        $snapshot['einvoice'] = [
            'format' => $format,
            'profile' => $format !== '' ? EInvoiceProfile::profile($format) : '',
            'version' => $format !== '' ? EInvoiceProfile::version($format) : '',
            'reason' => $decision['reason'],
        ];
        if ($format !== '') {
            try {
                $glyphs = \CMS\Services\PdfService::fieldsWithMissingGlyphs(['seller' => $snapshot['seller'], 'customer' => $snapshot['customer'], 'items' => $snapshot['items']]);
            } catch (\Throwable) {
                $glyphs = [];
            }
            // Zeichen, die im PDF als „?“ erscheinen: nur die Namen der Felder, für den Hinweis in der Verwaltung.
            if ($glyphs !== []) {
                $snapshot['einvoice']['glyphs'] = $glyphs;
            }
        }

        return $snapshot;
    }

    /**
     * Empfänger aus der Bestellung, ersatzweise aus `contact_data`.
     *
     * @param string $vatInput USt-IdNr. der Verwaltung, geht vor
     * @return array{name: string, company: string, street: string, zip: string, city: string, country: string, email: string, vat_id: string}
     */
    private static function orderCustomer(object $order, string $vatInput = ''): array
    {
        $contact = json_decode((string) ($order->contact_data ?? ''), true);
        $contact = is_array($contact) ? $contact : [];
        $field = static function (string ...$keys) use ($order, $contact): string {
            foreach ($keys as $key) {
                $value = trim((string) ($order->{$key} ?? $contact[$key] ?? ''));
                if ($value !== '') {
                    return $value;
                }
            }

            return '';
        };
        $customerVat = strtoupper((string) preg_replace('/\s+/', '', $vatInput !== '' ? $vatInput : $field('vat_id', 'ust_id', 'ustid', 'vat')));

        return [
            'name' => trim($field('forename', 'firstname', 'first_name') . ' ' . $field('lastname', 'last_name')) ?: $field('customer_name', 'name'),
            'company' => $field('company'),
            'street' => $field('street', 'address'),
            'zip' => $field('zip', 'postal_code'),
            'city' => $field('city'),
            'country' => $field('country'),
            'email' => $field('email', 'customer_email'),
            'vat_id' => mb_substr($customerVat, 0, 20),
        ];
    }

    /** Warum diese Auswahl der Verwaltung nicht geht; leer, wenn sie geht. */
    private function choiceProblem(string $choice): string
    {
        return match (true) {
            !EInvoicePolicy::isChoice($choice) => 'Unbekanntes Format der Rechnung.',
            $choice !== EInvoicePolicy::PLAIN && !$this->einvoiceAvailable() => 'E-Rechnungen sind erst nach dem Datenbank-Update möglich. Starte es unter Updates.',
            default => '',
        };
    }

    /**
     * Angaben der Verwaltung zum Empfänger, nur bekannte Felder und bereinigt. Ein leerer Text leert das Feld.
     *
     * @return array<string, string>
     */
    private static function customerChanges(mixed $input): array
    {
        $changed = [];
        foreach (['company' => 150, 'name' => 200, 'street' => 200, 'zip' => 20, 'city' => 100, 'country' => 100, 'email' => 150, 'vat_id' => 40, 'buyer_reference' => EInvoiceCustomer::REFERENCE_MAX_LENGTH] as $key => $max) {
            if (is_array($input) && is_scalar($input[$key] ?? null)) {
                $changed[$key] = mb_substr(trim(\CMS\PlainText::stripTags((string) $input[$key])), 0, $max);
            }
        }
        if (isset($changed['vat_id'])) {
            $changed['vat_id'] = mb_substr(EInvoiceCustomer::normalizeVatId($changed['vat_id']), 0, 20);
        }
        if (is_array($input) && in_array($input['type'] ?? null, EInvoiceCustomer::TYPES, true)) {
            $changed['type'] = $input['type'];
        }

        return $changed;
    }

    /** @return array{start: string, end: string}|null Zeitraum aus gültigen Kalendertagen, sonst null */
    private static function fixedPeriod(mixed $period): ?array
    {
        $start = is_array($period) && is_string($period['start'] ?? null) ? $period['start'] : '';
        $end = is_array($period) && is_string($period['end'] ?? null) ? $period['end'] : '';

        return CiiBuilder::date($start) !== null && CiiBuilder::date($end) !== null && $start <= $end
            ? ['start' => substr($start, 0, 10), 'end' => substr($end, 0, 10)] : null;
    }

    /**
     * Fehlende Pflichtangaben einer Rechnung, bei einer E-Rechnung samt den Angaben für ihr Format.
     *
     * @param array<string, mixed> $snapshot
     * @return list<string>
     */
    private static function missingFields(array $snapshot): array
    {
        $format = (string) ($snapshot['einvoice']['format'] ?? '');

        return array_values(array_unique([...self::missingMandatoryFields($snapshot), ...($format !== '' ? EInvoiceRules::missing($snapshot, $format) : [])]));
    }

    /**
     * Steuersatz zu Netto und Steuer. Die Division allein verfehlt ihn bei kleinen Beträgen (1,60 zu 8,39 ergibt 19,07 statt 19):
     * Zuerst gilt der eingestellte Satz, dann der nächste ganze, sofern die Abweichung aus der Rundung auf Cent stammen kann.
     */
    public static function taxRate(float $net, float $tax, ?float $configured = null): float
    {
        if ($net <= 0.0 || $tax <= 0.0) {
            return 0.0;
        }
        $rate = $tax / $net * 100;
        foreach ([$configured, round($rate)] as $candidate) {
            if ($candidate !== null && $candidate > 0.0 && abs($net * $candidate / 100 - $tax) < 0.005 * (1 + $candidate / 100) + 0.0001) {
                return $candidate;
            }
        }

        return round($rate, 2);
    }

    /**
     * Aufteilung des unveränderten Gesamtbetrags einer Verlängerung nach dem heutigen Steuermodus (4.4.6): als Kleinunternehmer
     * ohne Steuer; nach dem Wechsel zur Regelbesteuerung mit dem eingestellten Satz, wenn die Vorlage als Kleinunternehmer
     * abgerechnet wurde. Leeres Array: Die Beträge der Vorlage gelten weiter.
     *
     * @param array<string, mixed> $order
     * @return array{amount?: float, tax_amount?: float, total_amount?: float}
     */
    public function renewalAmounts(array $order): array
    {
        $total = AbstractGateway::amountCents($order) / 100;
        $taxed = (float) ($order['tax_amount'] ?? 0) > 0.0;
        $mode = $this->settings()['tax_mode'];
        if ($total <= 0.0) {
            return [];
        }
        if ($mode === self::TAX_SMALL_BUSINESS) {
            return $taxed ? ['amount' => $total, 'tax_amount' => 0.0, 'total_amount' => $total] : [];
        }
        $rate = $this->configuredTaxRate() ?? 19.0; // nie gespeichert: Vorgabe der Kasse
        if ($mode !== self::TAX_STANDARD || $taxed || $rate <= 0.0 || $this->db->get_var(
            "SELECT tax_mode FROM {$this->prefix}invoices WHERE order_id = ? AND type = ? ORDER BY id DESC LIMIT 1",
            [(int) ($order['id'] ?? 0), self::TYPE_INVOICE]
        ) !== self::TAX_SMALL_BUSINESS) {
            return [];
        }
        $net = round($total / (1 + $rate / 100), 2);

        return ['amount' => $net, 'tax_amount' => round($total - $net, 2), 'total_amount' => $total];
    }

    /** Steuersatz der Paket-Einstellungen (Kasse) oder null. */
    private function configuredTaxRate(): ?float
    {
        try {
            $rate = $this->db->get_var("SELECT option_value FROM {$this->prefix}settings WHERE option_name = 'tax_rate' LIMIT 1");
        } catch (\Throwable) {
            return null;
        }

        return is_numeric($rate) ? (float) $rate : null;
    }

    /**
     * Leistungszeitraum: Verlängerung = Ende minus Abrechnungszeitraum bis Ende; sonst ab Zahlung bis zum Kalendertag vor dem Folgetermin.
     *
     * @return array{start: string, end: string}
     */
    public static function servicePeriod(string $cycle, int $paidTs, ?int $periodEnd = null): array
    {
        if (!isset(BillingCycle::MONTHS[$cycle])) {
            $day = date('Y-m-d', $periodEnd ?? $paidTs);

            return ['start' => $day, 'end' => $day];
        }
        // W4.2 (AP-08 INFO-6): Monatsschritte in der Zeitzone der Seite, am Monatsletzten begrenzt.
        $zone = new \DateTimeZone(date_default_timezone_get());
        if ($periodEnd !== null && $periodEnd > 0) {
            // Ende = Kalendertag vor dem Folgetermin. Anbieter melden eine Uhrzeit, der Tag selbst gehört schon zur nächsten Rechnung.
            return [
                'start' => date('Y-m-d', (int) BillingCycle::shift($periodEnd, $cycle, -1, $zone)),
                'end' => (new \DateTimeImmutable('@' . $periodEnd))->setTimezone($zone)->modify('-1 day')->format('Y-m-d'),
            ];
        }

        // Audit 4.3 REST-07: Ende = Kalendertag vor dem Folgetermin in der Zeitzone der Seite, nicht minus 86400 s
        // (Tage mit 23 oder 25 Stunden beim Sommerzeitwechsel).
        $paid = (new \DateTimeImmutable('@' . $paidTs))->setTimezone($zone);

        return ['start' => $paid->format('Y-m-d'), 'end' => BillingCycle::addMonths($paid, BillingCycle::MONTHS[$cycle])->modify('-1 day')->format('Y-m-d')];
    }

    /**
     * Land für die Erkennung von Reverse Charge. Bewusst nicht streng: leer heißt DE, Unbekanntes kommt unverändert zurück. Mehr Namen zu
     * erkennen, würde den Steuermodus künftiger Rechnungen ändern; die E-Rechnung nimmt deshalb EInvoice\CountryCodes.
     */
    private static function countryCode(string $country): string
    {
        $value = strtoupper(trim($country));
        if ($value === '') {
            return 'DE';
        }
        if (strlen($value) === 2) {
            return $value;
        }

        return self::COUNTRY_ALIASES[$value] ?? $value;
    }

    private function loadOrder(int $orderId): ?object
    {
        if ($orderId <= 0) {
            return null;
        }
        try {
            return $this->db->get_row(
                "SELECT o.*, p.name AS plan_name FROM {$this->prefix}orders o LEFT JOIN {$this->prefix}subscription_plans p ON p.id = o.plan_id WHERE o.id = ? LIMIT 1",
                [$orderId]
            );
        } catch (\Throwable) {
            return $this->db->get_row("SELECT * FROM {$this->prefix}orders WHERE id = ? LIMIT 1", [$orderId]);
        }
    }

    /**
     * Release-Prüfung 4.1.0 (FUN-410-27): Stornorechnung zur aktiven Rechnung einer Bestellung (Erstattung beim
     * Anbieter). Ohne Rechnung oder bei bereits storniertem Beleg nichts zu tun.
     *
     * @return array<string, mixed>
     */
    public function cancelForOrder(int $orderId, string $reason): array
    {
        $invoiceId = $this->activeInvoiceIdForOrder($orderId);
        if ($invoiceId === null) {
            return ['success' => true, 'skipped' => true];
        }

        $result = $this->createCancellation($invoiceId, $reason);

        // Die Verwaltung war schneller: Das Storno ist da, kein Fehler und kein Alarm (4.6.0).
        return empty($result['success']) && $this->cancelledMeanwhile($invoiceId) ? ['success' => true, 'skipped' => true] : $result;
    }

    /** Nummer der gültigen (nicht stornierten) Rechnung einer Bestellung oder null. */
    public function activeInvoiceNumberForOrder(int $orderId): ?string
    {
        $id = $this->activeInvoiceIdForOrder($orderId);

        return $id === null ? null : (string) $this->db->get_var("SELECT invoice_number FROM {$this->prefix}invoices WHERE id = ?", [$id]);
    }

    private function activeInvoiceIdForOrder(int $orderId): ?int
    {
        $id = $this->db->get_var(
            "SELECT i.id FROM {$this->prefix}invoices i WHERE i.order_id = ? AND i.type = ?
               AND NOT EXISTS (SELECT 1 FROM {$this->prefix}invoices c WHERE c.cancels_invoice_id = i.id)
             ORDER BY i.id DESC LIMIT 1",
            [$orderId, self::TYPE_INVOICE]
        );

        return $id !== null ? (int) $id : null;
    }

    private function cancellationIdFor(int $invoiceId): ?int
    {
        $id = $this->db->get_var("SELECT id FROM {$this->prefix}invoices WHERE cancels_invoice_id = ? LIMIT 1", [$invoiceId]);

        return $id !== null ? (int) $id : null;
    }

    /** Gibt es inzwischen ein Storno? Liest mit Sperre und damit den gespeicherten Stand, nicht den vom Beginn einer fremden Transaktion. */
    private function cancelledMeanwhile(int $invoiceId): bool
    {
        $lock = $this->db->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' LOCK IN SHARE MODE' : '';
        try {
            return $this->db->get_var("SELECT id FROM {$this->prefix}invoices WHERE cancels_invoice_id = ? LIMIT 1{$lock}", [$invoiceId]) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Gültige Rechnung zur Bestellung, die nach dem Beginn einer fremden Transaktion entstanden und darin nicht zu sehen ist (4.6.0).
     *
     * Die Sperre des Nummernkreises liegt schon: Alle kleineren Nummern sind gespeichert und kommen nicht mehr dazu. Gelesen werden nur die
     * Nummern, die der eigenen Transaktion fehlen, einzeln über den eindeutigen Schlüssel. So sperrt die Abfrage nur fertige Zeilen und
     * keine Lücken; eine Lückensperre auf der Bestellung hielte gleichzeitige Stornos auf und könnte Deadlocks auslösen. Nur wenn es eine
     * solche Rechnung gibt, warten neue Stornos bis zum Ende der Transaktion (Frage nach ihrem Storno).
     *
     * @return array<string, mixed>|null
     */
    private function invoiceMeanwhile(int $orderId, string $key, int $nextNumber): ?array
    {
        // Selbst vergebene Nummern stehen oben und sind sichtbar. Eine Zeile mehr gehört sicher zum Stand vom Beginn der Transaktion.
        $limit = count(self::$uncommitted) + 1;
        $visible = [];
        foreach ($this->db->get_results(
            "SELECT sequence_number FROM {$this->prefix}invoices WHERE sequence_key = ? AND sequence_number < ? ORDER BY sequence_number DESC LIMIT {$limit}",
            [$key, $nextNumber]
        ) ?: [] as $row) {
            $visible[(int) $row->sequence_number] = true;
        }
        $last = count($visible) === $limit ? (int) array_key_last($visible) : 0;
        for ($number = $nextNumber - 1; $number > $last; $number--) {
            if (isset($visible[$number])) {
                continue;
            }
            $row = $this->db->get_row(
                "SELECT * FROM {$this->prefix}invoices WHERE sequence_key = ? AND sequence_number = ? LOCK IN SHARE MODE",
                [$key, $number]
            );
            if ($row === null) {
                break; // Anfang des Nummernkreises
            }
            if ((int) $row->order_id === $orderId && $row->type === self::TYPE_INVOICE && !$this->cancelledMeanwhile((int) $row->id)) {
                return $this->mapInvoice($row, true);
            }
        }

        return null;
    }

    /**
     * @param list<int> $ids
     * @return array<int, true>
     */
    private function cancelledIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->get_results(
            "SELECT cancels_invoice_id FROM {$this->prefix}invoices WHERE cancels_invoice_id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')',
            $ids
        ) ?: [];
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->cancels_invoice_id] = true;
        }

        return $result;
    }

    /** @param 'pdf'|'xml' $type */
    private function resolveFile(string $relative, string $type): ?string
    {
        if (preg_match('#^\d{4}/[A-Za-z0-9\-_.]+\.' . $type . '$#D', $relative) !== 1 || str_contains($relative, '..')) {
            return null;
        }
        try {
            $base = realpath(($this->storageDir)(''));
        } catch (\Throwable) {
            return null;
        }
        $candidate = $base !== false ? realpath($base . DIRECTORY_SEPARATOR . $relative) : false;
        if ($base === false || $candidate === false || !is_file($candidate) || !str_starts_with($candidate, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $candidate;
    }

    /** @param array<string, mixed> $invoice */
    private function mailInvoice(array $invoice): bool
    {
        $email = trim((string) ($invoice['snapshot']['customer']['email'] ?? ''));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        // Ein Anhang: bei XRechnung das XML, sonst das PDF. Beide nur unverändert (SHA-256).
        $format = (string) ($invoice['einvoice_format'] ?? '');
        $asXml = $format !== '' && !EInvoiceProfile::isEmbedded($format);
        $path = $this->verifiedFile($invoice, $asXml ? 'xml' : 'pdf');
        if ($path === null) {
            return false;
        }
        $form = match (true) {
            $format === '' => 'als PDF',
            $asXml => 'als E-Rechnung im Format ' . EInvoiceProfile::label($format) . ' (XML-Datei)',
            default => 'als E-Rechnung im Format ' . EInvoiceProfile::label($format) . ' (PDF mit eingebetteten Rechnungsdaten)',
        };
        $isCancellation = $invoice['type'] === self::TYPE_CANCELLATION;
        $seller = (string) ($invoice['snapshot']['seller']['name'] ?? '');
        $subject = ($isCancellation ? 'Stornorechnung ' : 'Ihre Rechnung ') . $invoice['invoice_number'] . ($seller !== '' ? ' – ' . $seller : '');
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $html = '<p>Guten Tag ' . $e((string) ($invoice['snapshot']['customer']['name'] ?? '')) . ',</p>'
            . '<p>' . ($isCancellation ? 'anbei erhalten Sie die Stornorechnung ' : 'vielen Dank für Ihre Zahlung. Anbei erhalten Sie Ihre Rechnung ')
            . '<strong>' . $e((string) $invoice['invoice_number']) . '</strong> über ' . $e(self::formatMoney((float) $invoice['gross_total'], (string) $invoice['currency'])) . ' ' . $form . '.</p>'
            . '<p>Alle Rechnungen finden Sie auch im Mitgliederbereich unter „Abo &amp; Bestellungen → Rechnungen“.' . ($asXml ? ' Dort liegt auch ein PDF zur Ansicht.' : '') . '</p>'
            . ($seller !== '' ? '<p>Mit freundlichen Grüßen<br>' . $e($seller) . '</p>' : '');
        try {
            return ($this->mailer)($email, $subject, $html, $path, $asXml ? self::xmlDownloadName($invoice) : self::downloadName($invoice));
        } catch (\Throwable $e) {
            $this->log('warning', 'Rechnungsmail konnte nicht eingeplant werden.', ['invoice' => $invoice['id'], 'exception' => $e->getMessage()]);

            return false;
        }
    }

    private static function defaultMailer(string $to, string $subject, string $html, string $path, string $filename): bool
    {
        $mail = \CMS\Services\MailService::getInstance();
        $headers = ['X-365CMS-Test-Source' => 'invoices'];
        if (\CMS\Services\MailQueueService::getInstance()->isEnabled()) {
            return !empty($mail->queueWithAttachment($to, $subject, $html, $path, $filename, true, $headers, null, 'invoices')['success']);
        }

        return $mail->sendWithAttachment($to, $subject, $html, $path, $filename, true, $headers);
    }

    /**
     * @return array<string, mixed>
     */
    private function mapInvoice(object $row, bool $withSnapshot): array
    {
        $invoice = [
            'id' => (int) $row->id,
            'invoice_number' => (string) $row->invoice_number,
            'sequence_key' => (string) $row->sequence_key,
            'sequence_number' => (int) $row->sequence_number,
            'type' => (string) $row->type,
            'order_id' => (int) ($row->order_id ?? 0),
            'user_id' => (int) ($row->user_id ?? 0),
            'cancels_invoice_id' => (int) ($row->cancels_invoice_id ?? 0),
            'issued_at' => (string) $row->issued_at,
            'service_period_start' => (string) ($row->service_period_start ?? ''),
            'service_period_end' => (string) ($row->service_period_end ?? ''),
            'currency' => (string) $row->currency,
            'net_total' => (float) $row->net_total,
            'tax_total' => (float) $row->tax_total,
            'gross_total' => (float) $row->gross_total,
            'tax_mode' => (string) $row->tax_mode,
            'pdf_path' => (string) $row->pdf_path,
            'pdf_sha256' => (string) $row->pdf_sha256,
            'einvoice_format' => (string) ($row->einvoice_format ?? ''),
            'einvoice_version' => (string) ($row->einvoice_version ?? ''),
            'xml_path' => (string) ($row->xml_path ?? ''),
            'xml_sha256' => (string) ($row->xml_sha256 ?? ''),
            'created_by' => (int) ($row->created_by ?? 0),
            'restricted_at' => (string) ($row->restricted_at ?? ''),
            'created_at' => (string) $row->created_at,
        ];
        $snapshot = json_decode((string) $row->snapshot_json, true);
        $snapshot = is_array($snapshot) ? $snapshot : [];
        $invoice['customer_name'] = trim((string) ($snapshot['customer']['company'] ?? '') . ' ' . (string) ($snapshot['customer']['name'] ?? ''));
        $invoice['cancels_number'] = (string) ($snapshot['cancels']['number'] ?? '');
        // Grund des Formats und Felder mit ersetzten Zeichen für die Verwaltung (4.6.0); leer ohne E-Rechnung.
        $einvoice = (array) ($snapshot['einvoice'] ?? []);
        $invoice['einvoice_reason'] = (string) ($einvoice['reason'] ?? '');
        $invoice['einvoice_text'] = EInvoicePolicy::text($invoice['einvoice_format'], $invoice['einvoice_reason'], (array) ($snapshot['customer'] ?? []));
        $invoice['einvoice_glyphs'] = array_values((array) ($einvoice['glyphs'] ?? []));
        if ($withSnapshot) {
            $invoice['snapshot'] = $snapshot;
        }

        return $invoice;
    }

    private static function isRetryable(\Throwable $e): bool
    {
        if (!$e instanceof \PDOException) {
            return false;
        }
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $e->getCode() === '40001' || in_array($driverCode, [1205, 1213], true) || ($driverCode === 5 && str_contains($e->getMessage(), 'locked'));
    }

    private static function cleanError(string $error): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $error)), 0, 300);
    }

    /** @param array<string, mixed> $context */
    private function log(string $level, string $message, array $context = []): void
    {
        try {
            Logger::instance()->withChannel('invoices')->{$level}($message, $context);
        } catch (\Throwable) {
        }
    }
}
