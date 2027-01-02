<?php
declare(strict_types=1);

namespace CMS\Services\Payments\EInvoice;

use CMS\Services\Payments\InvoiceService;
use CMS\Services\PdfService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Einrichtung der E-Rechnung in der Verwaltung (4.6.0): Angaben prüfen, Muster erzeugen, einschalten.
 *
 * Geprüft wird ein Muster aus denselben Schritten wie eine echte Rechnung. Es hat keine Nummer aus dem Nummernkreis, steht in keiner
 * Tabelle und geht an niemanden. Eingeschaltet wird erst, wenn das Muster gelingt.
 */
final class EInvoiceSetup
{
    /** Angaben, die die Übersicht immer nennt. Weitere erscheinen nur, wenn mit ihnen etwas nicht stimmt. */
    private const ALWAYS = [
        'seller.name' => 'Name oder Firma',
        'seller.street' => 'Straße und Hausnummer',
        'seller.zip' => 'PLZ',
        'seller.city' => 'Ort',
        'seller.country_code' => 'Land',
        'seller.tax_number' => 'Steuernummer oder USt-IdNr.',
    ];
    private const XRECHNUNG = [
        'seller.contact_name' => 'Ansprechpartner',
        'seller.phone' => 'Telefon',
        'seller.email' => 'E-Mail',
    ];
    private const OTHER = [
        'seller.vat_id' => 'Eigene USt-IdNr.',
        'seller.email' => 'E-Mail',
        'seller.iban' => 'IBAN',
        'seller.bic' => 'BIC',
        'tax_note' => 'Hinweis bei 0 % Umsatzsteuer',
    ];

    public function __construct(private readonly InvoiceService $invoices)
    {
    }

    /**
     * Angaben des Absenders für die Übersicht. Der Ort heißt `einvoice` (Karte „E-Rechnung“) oder `settings` (Karte „Einstellungen“).
     *
     * @param array<string, string> $settings wirksame Einstellungen, auch noch nicht gespeicherte
     * @return list<array{field: string, label: string, ok: bool, kind: string, xrechnung: bool, place: string}>
     */
    public function checklist(array $settings): array
    {
        $rows = [];
        $add = static function (string $field, string $label, string $kind, bool $xrechnung) use (&$rows): void {
            $rows[] = ['field' => $field, 'label' => $label, 'ok' => $kind === '', 'kind' => $kind, 'xrechnung' => $xrechnung,
                'place' => in_array($field, ['seller.country_code', 'seller.contact_name', 'seller.phone'], true) ? 'einvoice' : 'settings'];
        };
        $found = $this->problems($settings, EInvoiceProfile::ZUGFERD);
        foreach (self::ALWAYS as $field => $label) {
            $add($field, $label, $found[$field] ?? '', false);
        }
        foreach (array_intersect_key(self::OTHER, $found) as $field => $label) {
            $add($field, $label, $found[$field], false);
        }
        if (($settings['einvoice_allow_xrechnung'] ?? '0') === '1') {
            $extra = array_diff_key($this->problems($settings, EInvoiceProfile::XRECHNUNG), $found);
            foreach (array_diff_key(self::XRECHNUNG, $found) as $field => $label) {
                $add($field, $label, $extra[$field] ?? '', true);
            }
        }

        return $rows;
    }

    /**
     * Was fehlt oder falsch ist, als Liste mit dem Ort der Eingabe, zum Beispiel „Telefon fehlt (Karte „E-Rechnung“)“.
     *
     * @param list<array{field: string, label: string, ok: bool, kind: string, xrechnung: bool, place: string}> $checklist
     * @return list<string>
     */
    public static function open(array $checklist): array
    {
        return array_values(array_map(
            static fn (array $row): string => $row['label'] . ($row['kind'] === EInvoiceRules::MISSING ? ' fehlt' : ' ist ungültig')
                . ($row['xrechnung'] ? ', nötig für XRechnung' : '') . ' (Karte „' . ($row['place'] === 'einvoice' ? 'E-Rechnung' : 'Einstellungen') . '“)',
            array_filter($checklist, static fn (array $row): bool => !$row['ok'])
        ));
    }

    /**
     * Speichert die Karte „E-Rechnung“. Wer einschaltet oder XRechnung neu erlaubt, braucht vollständige Angaben und ein gelungenes
     * Muster; sonst bleibt alles, wie es war. Ist die E-Rechnung schon an, wird gespeichert und die Antwort nennt, was noch fehlt.
     *
     * @param array<string, mixed> $post
     * @return array{success: bool, message?: string, error?: string, details?: list<string>, type?: string}
     */
    public function save(array $post): array
    {
        $input = $this->invoices->einvoiceInput($post);
        if ($input['error'] !== '') {
            return ['success' => false, 'error' => $input['error']];
        }
        $before = $this->invoices->settings();
        $settings = $input['values'] + $before;
        $on = $settings['einvoice_mode'] !== InvoiceService::EINVOICE_OFF;
        $open = $on ? self::open($this->checklist($settings)) : [];
        $starts = $on && ($before['einvoice_mode'] === InvoiceService::EINVOICE_OFF
            || ($settings['einvoice_allow_xrechnung'] === '1' && $before['einvoice_allow_xrechnung'] !== '1'));
        if ($starts && $open !== []) {
            return ['success' => false, 'error' => 'Nicht gespeichert: Für E-Rechnungen sind noch nicht alle Angaben da.', 'details' => $open];
        }
        if ($starts) {
            foreach ($settings['einvoice_allow_xrechnung'] === '1' ? EInvoiceProfile::FORMATS : [EInvoiceProfile::ZUGFERD] as $format) {
                $sample = $this->sample($format, EInvoiceProfile::isEmbedded($format) ? 'pdf' : 'xml', $settings);
                if ($sample['error'] !== '') {
                    return ['success' => false, 'error' => 'Nicht gespeichert: ' . $sample['error']];
                }
            }
        }
        if (!$this->invoices->storeSettings($input['values'])) {
            return ['success' => false, 'error' => 'Einstellungen konnten nicht gespeichert werden.'];
        }

        return match (true) {
            !$on => ['success' => true, 'message' => 'Gespeichert. E-Rechnungen sind aus.'],
            $open !== [] => ['success' => true, 'type' => 'warning', 'message' => 'Gespeichert. Solange Angaben fehlen, entsteht keine E-Rechnung:', 'details' => $open],
            default => ['success' => true, 'message' => 'Gespeichert. E-Rechnungen: ' . InvoiceService::EINVOICE_MODES[$settings['einvoice_mode']] . '.'],
        };
    }

    /**
     * Muster als Datei im Arbeitsspeicher. Für das PDF/A-3 liegt das XML kurz im Ordner für temporäre Dateien und wird gleich gelöscht.
     *
     * @param 'pdf'|'xml' $type
     * @param array<string, string>|null $settings null = gespeicherte Einstellungen
     * @return array{error: string, bytes: string, filename: string}
     */
    public function sample(string $format, string $type, ?array $settings = null): array
    {
        $fail = static fn (string $error): array => ['error' => $error, 'bytes' => '', 'filename' => ''];
        if (!EInvoiceProfile::isFormat($format) || !in_array($type, ['pdf', 'xml'], true)) {
            return $fail('Dieses Muster gibt es nicht.');
        }
        $settings ??= $this->invoices->settings();
        $built = $this->invoices->sampleSnapshot($format, $settings);
        if ($built['error'] !== '') {
            return $fail($built['error']);
        }
        $missing = EInvoiceRules::missing($built['snapshot'], $format);
        if ($missing !== []) {
            return $fail('Für ein Muster fehlen noch Angaben: ' . implode(', ', $missing) . '.');
        }
        $file = '';
        try {
            $xml = CiiBuilder::build($built['snapshot'], $format);
            $bytes = $xml;
            if ($type === 'pdf') {
                $html = str_replace('<body>', '<body><p class="muster"><strong>MUSTER – keine Rechnung. Empfänger und Beträge sind erfunden.</strong></p>',
                    InvoiceService::renderHtml($built['snapshot']), $marked);
                if ($marked !== 1) {
                    throw new \RuntimeException('Vorlage ohne <body>.');
                }
                if (EInvoiceProfile::isEmbedded($format)) {
                    $file = (string) tempnam(sys_get_temp_dir(), 'cms-muster-');
                    if ($file === '' || file_put_contents($file, $xml) !== strlen($xml)) {
                        throw new \RuntimeException('Temporäre Datei nicht beschreibbar.');
                    }
                    $bytes = PdfService::getInstance()->generateArchival($html, $file, PdfService::facturXRdf(EInvoiceProfile::xmpLevel($format)));
                } else {
                    $bytes = PdfService::getInstance()->generateFromHtml($html);
                }
                if (!str_starts_with($bytes, '%PDF')) {
                    throw new \RuntimeException('Kein PDF erzeugt.');
                }
            }
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('invoices')->error('Muster einer E-Rechnung nicht erzeugt.', ['format' => $format, 'type' => $type, 'exception' => $e->getMessage()]);

            return $fail('Das Muster ließ sich nicht erzeugen. Das Protokoll „invoices“ nennt den Grund.');
        } finally {
            if ($file !== '' && is_file($file)) {
                unlink($file);
            }
        }

        return ['error' => '', 'bytes' => $bytes, 'filename' => 'Muster-' . EInvoiceProfile::label($format) . '.' . $type];
    }

    /**
     * Probleme des Musters je Feld.
     *
     * @param array<string, string> $settings
     * @return array<string, string> Feld => `missing` oder `invalid`
     */
    private function problems(array $settings, string $format): array
    {
        $snapshot = $this->invoices->sampleSnapshot($format, $settings)['snapshot'];

        return $snapshot === [] ? [] : array_column(EInvoiceRules::problems($snapshot, $format), 'kind', 'field');
    }
}
