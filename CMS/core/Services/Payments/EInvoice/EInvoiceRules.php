<?php
declare(strict_types=1);

namespace CMS\Services\Payments\EInvoice;

use CMS\Services\Payments\InvoiceService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Prüfung eines Snapshots vor der E-Rechnung (4.6.0): Pflichtangaben, Ländercode, Steuerkategorie, Summen, IBAN. Geprüft wird, was
 * Eingaben verursachen können; die Form des XML stellt CiiBuilder sicher, die vollständigen Regeln laufen in TESTS/einvoice.
 *
 * Eine Lage, die der Erzeuger nicht kennt, wird abgelehnt statt geraten. Die Meldungen nennen Felder, nie deren Inhalt – sie dürfen ins
 * Protokoll. Bezeichnungen, die auch InvoiceService::missingMandatoryFields() kennt, sind gleich geschrieben.
 */
final class EInvoiceRules
{
    public const MISSING = 'missing';
    public const INVALID = 'invalid';

    /** Erlaubte Abweichung zwischen Steuerbetrag und Satz × Netto in Cent. Bei Bruttopreisen entsteht höchstens ein Cent. */
    private const TAX_TOLERANCE = 2;

    private const LABELS = [
        'seller.name' => 'Name des Leistenden',
        'seller.street' => 'Straße des Leistenden',
        'seller.zip' => 'PLZ des Leistenden',
        'seller.city' => 'Ort des Leistenden',
        'seller.country_code' => 'Land des Leistenden',
        'seller.tax_number' => 'Steuernummer oder USt-IdNr. des Leistenden',
        'seller.vat_id' => 'USt-IdNr. des Leistenden',
        'seller.email' => 'E-Mail des Leistenden',
        'seller.contact_name' => 'Ansprechpartner des Leistenden',
        'seller.phone' => 'Telefon des Leistenden',
        'seller.iban' => 'IBAN des Leistenden',
        'seller.bic' => 'BIC des Leistenden',
        'customer.name' => 'Name des Leistungsempfängers',
        'customer.street' => 'Straße des Leistungsempfängers',
        'customer.zip' => 'PLZ des Leistungsempfängers',
        'customer.city' => 'Ort des Leistungsempfängers',
        'customer.country_code' => 'Land des Leistungsempfängers',
        'customer.vat_id' => 'USt-IdNr. des Leistungsempfängers',
        'customer.email' => 'E-Mail des Leistungsempfängers',
        'customer.buyer_reference' => 'Referenz des Leistungsempfängers',
        'type' => 'Art der Rechnung',
        'number' => 'Rechnungsnummer',
        'issued_at' => 'Ausstellungsdatum',
        'service_period' => 'Leistungszeitpunkt bzw. -zeitraum',
        'items' => 'Menge und Art der Leistung',
        'totals.currency' => 'Währung',
        'totals' => 'Entgelt und Steuerbetrag',
        'tax_mode' => 'Steuermodus',
        'tax_note' => 'Hinweis auf die Steuerbefreiung',
        'payment' => 'Zahlungsangaben',
        'cancels' => 'Verweis auf die stornierte Rechnung',
    ];

    private function __construct()
    {
    }

    /**
     * Bezeichnungen der fehlenden und falschen Angaben, leer wenn die E-Rechnung möglich ist.
     *
     * @param array<string, mixed> $snapshot vor der Vergabe mit einer Nummer als Platzhalter
     * @return list<string>
     */
    public static function missing(array $snapshot, string $format): array
    {
        return array_values(array_unique(array_column(self::problems($snapshot, $format), 'message')));
    }

    /**
     * Wie missing(), aber mit Feld, Art und Regel für die Oberfläche. `field` ist der Pfad im Snapshot, `rule` die Nummer der Regel in
     * EN 16931 oder XRechnung, leer bei eigenen Prüfungen.
     *
     * @param array<string, mixed> $snapshot
     * @return list<array{field: string, kind: string, rule: string, message: string}>
     */
    public static function problems(array $snapshot, string $format): array
    {
        if (!EInvoiceProfile::isFormat($format)) {
            throw new \InvalidArgumentException('Unbekanntes Format der E-Rechnung.');
        }
        $seller = self::part($snapshot, 'seller');
        $customer = self::part($snapshot, 'customer');
        $mode = (string) ($snapshot['tax_mode'] ?? '');
        $xrechnung = $format === EInvoiceProfile::XRECHNUNG;
        $problems = self::sellerProblems($seller, $format, $mode);
        $add = static function (string $field, string $kind, string $rule = '', string $hint = '') use (&$problems): void {
            $problems[] = self::problem($field, $kind, $rule, $hint);
        };

        // ── Empfänger ──
        if (CiiBuilder::text($customer['company'] ?? '') === '' && CiiBuilder::text($customer['name'] ?? '') === '') {
            $add('customer.name', self::MISSING, 'BR-07');
        }
        foreach (['street', 'zip', 'city'] as $key) {
            if (CiiBuilder::text($customer[$key] ?? '') === '') {
                $add('customer.' . $key, self::MISSING, ['street' => '', 'zip' => 'BR-DE-9', 'city' => 'BR-DE-8'][$key]);
            }
        }
        $country = self::country($customer);
        if ($country === null) {
            $add('customer.country_code', self::countryProblem($customer), 'BR-CL-14');
        }
        $vat = trim((string) ($customer['vat_id'] ?? ''));
        if ($vat !== '' && !self::isVatId($vat)) {
            $add('customer.vat_id', self::INVALID, 'BR-CO-09');
        }
        $email = trim((string) ($customer['email'] ?? ''));
        if ($email !== '' ? !self::isEmail($email) : $xrechnung) {
            $add('customer.email', $email !== '' ? self::INVALID : self::MISSING, 'PEPPOL-EN16931-R010');
        }
        if ($xrechnung && CiiBuilder::text($customer['buyer_reference'] ?? '') === '') {
            $add('customer.buyer_reference', self::MISSING, 'BR-DE-15', 'bei Behörden die Leitweg-ID');
        }

        // ── Kopf ──
        $type = (string) ($snapshot['type'] ?? '');
        if (!in_array($type, [InvoiceService::TYPE_INVOICE, InvoiceService::TYPE_CANCELLATION], true)) {
            $add('type', self::INVALID, 'BR-04');
        }
        if (CiiBuilder::text($snapshot['number'] ?? '') === '') {
            $add('number', self::MISSING, 'BR-02');
        }
        self::requireDate((string) ($snapshot['issued_at'] ?? ''), 'issued_at', 'BR-03', $add);
        $period = self::part($snapshot, 'service_period');
        $start = (string) ($period['start'] ?? '');
        $end = (string) ($period['end'] ?? '');
        if ($start === '' || $end === '') {
            $add('service_period', self::MISSING);
        } elseif (CiiBuilder::date($start) === null || CiiBuilder::date($end) === null || $start > $end) {
            $add('service_period', self::INVALID, 'BR-29');
        }
        $sign = $type === InvoiceService::TYPE_CANCELLATION ? -1 : 1;
        if ($sign < 0) {
            $cancels = self::part($snapshot, 'cancels');
            if (CiiBuilder::text($cancels['number'] ?? '') === '' || CiiBuilder::date((string) ($cancels['issued_at'] ?? '')) === null) {
                $add('cancels', self::MISSING, 'BR-DE-26');
            }
        }

        // ── Steuer ──
        if ($mode === InvoiceService::TAX_REVERSE_CHARGE) {
            if ($vat === '') {
                $add('customer.vat_id', self::MISSING, 'BR-AE-02', 'Reverse Charge');
            } elseif ($country !== null && CountryCodes::isEu($country) && self::isVatId($vat) && !self::isEuVatId($vat)) {
                $add('customer.vat_id', self::INVALID, '', 'Reverse Charge nur mit einer Nummer aus der EU');
            }
            if ($country !== null && !CountryCodes::isEu($country)) {
                $add('customer.country_code', self::INVALID, '', 'Reverse Charge nur innerhalb der EU');
            }
        } elseif (!isset(InvoiceService::TAX_MODES[$mode])) {
            $add('tax_mode', $mode === '' ? self::MISSING : self::INVALID);
        }

        self::checkAmounts($snapshot, $mode, $sign, $add);
        self::checkPayment($snapshot, $seller, $add);

        return $problems;
    }

    /**
     * Nur die Angaben des Absenders, für die Prüfung vor dem Einschalten.
     *
     * @param array<string, mixed> $seller Form wie `seller` im Snapshot
     * @return list<array{field: string, kind: string, rule: string, message: string}>
     */
    public static function sellerProblems(array $seller, string $format, string $taxMode): array
    {
        $problems = [];
        $add = static function (string $field, string $kind, string $rule = '', string $hint = '') use (&$problems): void {
            $problems[] = self::problem($field, $kind, $rule, $hint);
        };
        $xrechnung = $format === EInvoiceProfile::XRECHNUNG;
        foreach (['name' => 'BR-06', 'street' => '', 'zip' => 'BR-DE-4', 'city' => 'BR-DE-3'] as $key => $rule) {
            if (CiiBuilder::text($seller[$key] ?? '') === '') {
                $add('seller.' . $key, self::MISSING, $rule);
            }
        }
        if (self::country($seller) === null) {
            $add('seller.country_code', self::countryProblem($seller), 'BR-CL-14');
        }
        $vat = trim((string) ($seller['vat_id'] ?? ''));
        if ($vat !== '' && !self::isVatId($vat)) {
            $add('seller.vat_id', self::INVALID, 'BR-CO-09');
        } elseif ($vat === '' && $taxMode === InvoiceService::TAX_REVERSE_CHARGE) {
            $add('seller.vat_id', self::MISSING, 'BR-AE-02', 'Reverse Charge');
        } elseif ($vat === '' && CiiBuilder::text($seller['tax_number'] ?? '') === '') {
            $add('seller.tax_number', self::MISSING, 'BR-CO-26');
        }
        $email = trim((string) ($seller['email'] ?? ''));
        if ($email !== '' ? !self::isEmail($email) : $xrechnung) {
            $add('seller.email', $email !== '' ? self::INVALID : self::MISSING, $email !== '' ? 'BR-DE-28' : 'BR-DE-7');
        }
        if ($xrechnung) {
            if (CiiBuilder::text($seller['contact_name'] ?? '') === '') {
                $add('seller.contact_name', self::MISSING, 'BR-DE-5');
            }
            $phone = CiiBuilder::text($seller['phone'] ?? '');
            if ($phone === '' || preg_match_all('/\d/', $phone) < 3) {
                $add('seller.phone', $phone === '' ? self::MISSING : self::INVALID, $phone === '' ? 'BR-DE-6' : 'BR-DE-27');
            }
        }

        return $problems;
    }

    /**
     * Ländercode einer Partei: `country_code`, sonst streng aus `country` abgeleitet; null bei fehlendem oder unbekanntem Land.
     *
     * @param array<string, mixed> $party
     */
    public static function country(array $party): ?string
    {
        $code = trim((string) ($party['country_code'] ?? ''));

        return $code !== '' ? (CountryCodes::isCode($code) ? $code : null) : CountryCodes::code((string) ($party['country'] ?? ''));
    }

    /** IBAN mit Länge und Prüfziffern nach ISO 13616. */
    public static function isIban(string $iban): bool
    {
        $iban = strtoupper((string) preg_replace('/\s+/', '', $iban));
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) !== 1 || (str_starts_with($iban, 'DE') && strlen($iban) !== 22)) {
            return false;
        }
        $rest = 0;
        foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $char) {
            $value = ctype_digit($char) ? (int) $char : ord($char) - 55;
            $rest = ($rest * ($value > 9 ? 100 : 10) + $value) % 97;
        }

        return $rest === 1;
    }

    /**
     * Summen je Position, je Steuersatz und für die Rechnung. Gerechnet wird in ganzen Cent.
     *
     * @param array<string, mixed> $snapshot
     * @param \Closure(string, string, string=, string=): void $add
     */
    private static function checkAmounts(array $snapshot, string $mode, int $sign, \Closure $add): void
    {
        $totals = self::part($snapshot, 'totals');
        $currency = (string) ($totals['currency'] ?? '');
        // Andere Währungen brauchen den Steuerbetrag zusätzlich in Euro (BT-111). Den kennt der Snapshot nicht.
        if ($currency !== 'EUR') {
            $add('totals.currency', $currency === '' ? self::MISSING : self::INVALID, 'BR-05', $currency === '' ? '' : 'nur Euro');
        }
        $net = self::cents($totals['net'] ?? null);
        $tax = self::cents($totals['tax'] ?? null);
        $gross = self::cents($totals['gross'] ?? null);
        if ($net === null || $tax === null || $gross === null) {
            $add('totals', self::MISSING);

            return;
        }
        if ($net + $tax !== $gross) {
            $add('totals', self::INVALID, 'BR-CO-15');
        }
        if ($gross * $sign <= 0 || $net * $sign < 0 || $tax * $sign < 0) {
            $add('totals', self::INVALID, '', 'Vorzeichen');
        }

        $items = array_values(array_filter((array) ($snapshot['items'] ?? []), is_array(...)));
        if ($items === []) {
            $add('items', self::MISSING, 'BR-16');

            return;
        }
        $itemNet = [];
        foreach ($items as $item) {
            $quantity = is_numeric($item['quantity'] ?? null) ? round((float) $item['quantity'], 4) : 0.0;
            $unit = self::cents($item['unit_net'] ?? null);
            $line = self::cents($item['net'] ?? null);
            if (CiiBuilder::text($item['description'] ?? '') === '' || $quantity <= 0.0 || $unit === null || $line === null) {
                $add('items', self::MISSING, 'BR-25');

                return;
            }
            if ($unit * $sign < 0 || (int) round($unit * $quantity) !== $line) {
                $add('items', self::INVALID, 'PEPPOL-EN16931-R120');
            }
            $regular = self::cents($item['regular_net'] ?? null);
            $discount = self::cents($item['discount'] ?? null);
            if (($regular !== null || $discount !== null) && ($regular === null || $discount === null || $discount <= 0 || $regular - $discount !== abs($unit))) {
                $add('items', self::INVALID, 'PEPPOL-EN16931-R046', 'Nachlass');
            }
            $key = CiiBuilder::rate($item['tax_rate'] ?? 0);
            $itemNet[$key] = ($itemNet[$key] ?? 0) + $line;
        }

        $sumNet = 0;
        $sumTax = 0;
        $byRate = [];
        foreach ((array) ($totals['by_rate'] ?? []) as $group) {
            $group = is_array($group) ? $group : [];
            $rate = is_numeric($group['rate'] ?? null) ? round((float) $group['rate'], 2) : -1.0;
            $groupNet = self::cents($group['net'] ?? null);
            $groupTax = self::cents($group['tax'] ?? null);
            $key = CiiBuilder::rate($rate);
            if ($rate < 0.0 || $rate > 100.0 || $groupNet === null || $groupTax === null || isset($byRate[$key])) {
                $add('totals', self::INVALID, 'BR-CO-18');

                return;
            }
            $byRate[$key] = $groupNet;
            $sumNet += $groupNet;
            $sumTax += $groupTax;
            if ($groupTax * $sign < 0 || abs($groupTax - $groupNet * $rate / 100) > self::TAX_TOLERANCE) {
                $add('totals', self::INVALID, 'BR-CO-17');
            }
            if ($mode !== InvoiceService::TAX_STANDARD && ($rate > 0.0 || $groupTax !== 0)) {
                $add('totals', self::INVALID, $mode === InvoiceService::TAX_REVERSE_CHARGE ? 'BR-AE-09' : 'BR-E-09');
            }
            if ($mode === InvoiceService::TAX_STANDARD && $rate === 0.0 && CiiBuilder::text($snapshot['tax_note'] ?? '') === '') {
                $add('tax_note', self::MISSING, 'BR-E-10');
            }
        }
        ksort($byRate);
        ksort($itemNet);
        if ($byRate === [] || $sumNet !== $net || $sumTax !== $tax || $byRate !== $itemNet) {
            $add('totals', self::INVALID, 'BR-CO-10');
        }
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $seller
     * @param \Closure(string, string, string=, string=): void $add
     */
    private static function checkPayment(array $snapshot, array $seller, \Closure $add): void
    {
        $payment = self::part($snapshot, 'payment') ?: EInvoiceProfile::payment($snapshot);
        $means = (string) ($payment['means'] ?? '');
        $paid = self::cents($payment['paid'] ?? null);
        $due = self::cents($payment['due'] ?? null);
        $gross = self::cents($snapshot['totals']['gross'] ?? null);
        if (!in_array($means, [EInvoiceProfile::MEANS_TRANSFER, EInvoiceProfile::MEANS_OTHER], true) || $paid === null || $due === null || ($gross !== null && $paid + $due !== $gross)) {
            $add('payment', self::INVALID, 'BR-CO-16');
        }
        if ($means === EInvoiceProfile::MEANS_TRANSFER) {
            $iban = trim((string) ($seller['iban'] ?? ''));
            if (!self::isIban($iban)) {
                $add('seller.iban', $iban === '' ? self::MISSING : self::INVALID, $iban === '' ? 'BR-DE-23-a' : 'BR-DE-19');
            }
            $bic = CiiBuilder::compact($seller['bic'] ?? '');
            if ($bic !== '' && preg_match('/^[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?$/', $bic) !== 1) {
                $add('seller.bic', self::INVALID);
            }
        }
    }

    /** @param \Closure(string, string, string=, string=): void $add */
    private static function requireDate(string $value, string $field, string $rule, \Closure $add): void
    {
        if (CiiBuilder::date($value) === null) {
            $add($field, trim($value) === '' ? self::MISSING : self::INVALID, $rule);
        }
    }

    /** @return array{field: string, kind: string, rule: string, message: string} */
    private static function problem(string $field, string $kind, string $rule, string $hint): array
    {
        $notes = array_filter([$hint, $kind === self::INVALID ? 'ungültig' : ''], static fn (string $note): bool => $note !== '');

        return ['field' => $field, 'kind' => $kind, 'rule' => $rule, 'message' => self::LABELS[$field] . ($notes === [] ? '' : ' (' . implode(', ', $notes) . ')')];
    }

    /** @param array<string, mixed> $party */
    private static function countryProblem(array $party): string
    {
        return trim((string) ($party['country_code'] ?? '')) === '' && trim((string) ($party['country'] ?? '')) === '' ? self::MISSING : self::INVALID;
    }

    /** Ländervorsatz und Form; ob es die Nummer gibt, fragt das CMS nirgends ab. */
    private static function isVatId(string $vatId): bool
    {
        $vatId = CiiBuilder::compact($vatId);

        return preg_match('/^[A-Z]{2}[A-Z0-9+*.\-]{2,18}$/', $vatId) === 1
            && (CountryCodes::isCode(substr($vatId, 0, 2)) || in_array(substr($vatId, 0, 2), ['EL', 'XI'], true));
    }

    /** Von einem EU-Staat vergeben? Griechenland verwendet EL; Nordirland (XI) zählt nicht, weil XI nur für Waren gilt. */
    private static function isEuVatId(string $vatId): bool
    {
        $prefix = substr(CiiBuilder::compact($vatId), 0, 2);

        return CountryCodes::isEu($prefix === 'EL' ? 'GR' : $prefix);
    }

    private static function isEmail(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Betrag in ganzen Cent, null wenn er fehlt oder keine Zahl ist. */
    private static function cents(mixed $value): ?int
    {
        return is_numeric($value) ? (int) round((float) $value * 100) : null;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private static function part(array $snapshot, string $key): array
    {
        return is_array($snapshot[$key] ?? null) ? $snapshot[$key] : [];
    }
}
