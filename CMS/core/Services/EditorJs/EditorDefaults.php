<?php
/**
 * Voreinstellungen für den Block-Editor (4.5.0): Beziehung neuer Links, Abstände und Startwerte neuer Blöcke.
 *
 * Eine JSON-Einstellung (`setting_editor_defaults`), gepflegt unter „Beiträge & Sites“ → Editor. Die Vorgaben gelten nur für
 * neue Links und neue Blöcke; gespeicherte Inhalte ändern sich nie. Ausnahmen, die beim Ausgeben wirken und nichts umschreiben:
 * der Abstand zwischen den Blöcken und `nofollow` an Links aus Forenbeiträgen (`UgcLinkPolicy`).
 *
 * @package CMSv2\Services
 */

declare(strict_types=1);

namespace CMS\Services\EditorJs;

use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

final class EditorDefaults
{
    public const SETTING = 'setting_editor_defaults';

    /** Höchstzahl der Domains je Liste. */
    public const MAX_DOMAINS = 200;

    /** Höchstlänge einer eingegebenen Liste in Zeichen. */
    public const MAX_LIST_LENGTH = 60000;

    /** Kennung im Formular: ohne sie bleiben die gespeicherten Werte (Formulare ohne diesen Bereich). */
    public const FORM_MARKER = 'editor_defaults_form';

    /** Auswahlfelder: erlaubte Werte, der erste ist die Werkseinstellung. */
    public const CHOICES = [
        'editor_link_rel' => ['follow', 'nofollow', 'sponsored', 'ugc'],
        'editor_block_gap' => ['theme', 'tight', 'normal', 'wide'],
        'editor_spacer_height' => ['40', '10', '15', '25', '60', '75', '100', '150', '200'],
        'editor_delimiter_thickness' => ['2', '1', '3', '4', '5', '6'],
        'editor_heading_level' => ['2', '3', '4'],
        'editor_list_style' => ['unordered', 'ordered', 'checklist'],
        'editor_quote_design' => ['bar', 'card', 'minimal', 'mark'],
        'editor_notice_type' => ['info', 'success', 'warning', 'danger'],
        'editor_image_size' => ['normal', 'wide', 'full'],
        'editor_image_alignment' => ['center', 'left', 'right'],
        'editor_image_border' => ['none', 'thin', 'medium', 'thick'],
        'editor_gallery_columns' => ['3', '2', '4', '5', '6'],
        'editor_button_color' => ['primary', 'secondary', 'info', 'success', 'warning', 'danger', 'light', 'dark'],
        'editor_button_align' => ['left', 'center', 'right'],
    ];

    /** Schalter mit Werkseinstellung. */
    public const SWITCHES = [
        'editor_link_new_tab' => true,
        'editor_ugc_nofollow' => true,
        'editor_table_headings' => false,
    ];

    /** Domainlisten, je Zeile eine Domain. */
    public const LISTS = ['editor_link_sponsored_domains', 'editor_link_untrusted_domains'];

    private static ?string $cachedRaw = null;

    /** @var array<string, string|bool|list<string>>|null */
    private static ?array $cached = null;

    /** @return array<string, string|bool|list<string>> */
    public static function factory(): array
    {
        $values = array_map(static fn (array $allowed): string => $allowed[0], self::CHOICES) + self::SWITCHES;

        return $values + array_fill_keys(self::LISTS, []);
    }

    /**
     * Gespeicherte Vorgaben, unbrauchbare und fehlende Werte als Werkseinstellung.
     *
     * @return array<string, string|bool|list<string>>
     */
    public static function get(): array
    {
        try {
            $raw = (string) OptionStore::getInstance()->get(self::SETTING, '');
        } catch (\Throwable) {
            $raw = '';
        }
        if (self::$cached === null || self::$cachedRaw !== $raw) {
            $decoded = $raw === '' ? [] : json_decode($raw, true);
            self::$cached = self::normalize(is_array($decoded) ? $decoded : []);
            self::$cachedRaw = $raw;
        }

        return self::$cached;
    }

    /**
     * @param array<array-key, mixed> $stored
     * @return array<string, string|bool|list<string>>
     */
    public static function normalize(array $stored): array
    {
        $values = self::factory();
        foreach (self::CHOICES as $key => $allowed) {
            $value = $stored[$key] ?? null;
            if (is_scalar($value) && in_array((string) $value, $allowed, true)) {
                $values[$key] = (string) $value;
            }
        }
        foreach (array_keys(self::SWITCHES) as $key) {
            if (is_bool($stored[$key] ?? null)) {
                $values[$key] = $stored[$key];
            }
        }
        foreach (self::LISTS as $key) {
            $domains = array_map(static fn (mixed $entry): string => is_string($entry) ? self::normalizeDomain($entry) : '', (array) ($stored[$key] ?? []));
            $values[$key] = array_slice(array_values(array_unique(array_filter($domains, static fn (string $domain): bool => $domain !== ''))), 0, self::MAX_DOMAINS);
        }

        return $values;
    }

    /**
     * Prüft die Eingaben des Formulars.
     *
     * @param array<array-key, mixed> $post
     * @return array{values: array<string, string|bool|list<string>>, errors: array<string, string>} Fehler je Feldname
     */
    public static function fromPost(array $post): array
    {
        $values = self::get();
        $errors = [];
        if (($post[self::FORM_MARKER] ?? '') !== '1') {
            return ['values' => $values, 'errors' => []];
        }
        foreach (self::CHOICES as $key => $allowed) {
            if (!array_key_exists($key, $post)) {
                continue;
            }
            if (!is_string($post[$key]) || !in_array($post[$key], $allowed, true)) {
                $errors[$key] = __('admin.settings.editor_defaults.error_choice');
                continue;
            }
            $values[$key] = $post[$key];
        }
        foreach (array_keys(self::SWITCHES) as $key) {
            $values[$key] = !empty($post[$key]);
        }
        foreach (self::LISTS as $key) {
            $text = $post[$key] ?? '';
            if (!is_string($text) || mb_strlen($text, 'UTF-8') > self::MAX_LIST_LENGTH) {
                $errors[$key] = sprintf(__('admin.settings.editor_defaults.error_count'), self::MAX_DOMAINS);
                continue;
            }
            [$domains, $invalid] = self::parseList($text);
            if ($invalid !== []) {
                $shown = array_map(static fn (string $line): string => mb_strimwidth($line, 0, 80, '…', 'UTF-8'), array_slice($invalid, 0, 5));
                $errors[$key] = sprintf(__('admin.settings.editor_defaults.error_domain'), implode(', ', $shown)) . (count($invalid) > 5 ? ' …' : '');
                continue;
            }
            if (count($domains) > self::MAX_DOMAINS) {
                $errors[$key] = sprintf(__('admin.settings.editor_defaults.error_count'), self::MAX_DOMAINS);
                continue;
            }
            $values[$key] = $domains;
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /** @return array{0: list<string>, 1: list<string>} Domains und nicht erkannte Zeilen */
    public static function parseList(string $text): array
    {
        $domains = [];
        $invalid = [];
        foreach (preg_split('/\R/u', $text) ?: explode("\n", $text) as $line) {
            $line = rtrim(trim($line), ",; \t");
            if ($line === '') {
                continue;
            }
            $domain = self::normalizeDomain($line);
            if ($domain === '') {
                $invalid[] = $line;
            } else {
                $domains[$domain] = true;
            }
        }

        return [array_map('strval', array_keys($domains)), $invalid];
    }

    /** Domain ohne Schema, `www.`, Pfad und Port, Umlaute als `xn--…`; '' ohne erkennbare Domain. */
    public static function normalizeDomain(string $input): string
    {
        $host = mb_strtolower(trim($input), 'UTF-8');
        $host = (string) preg_replace('#^(?:https?:)?//#', '', $host);
        $host = (string) preg_replace('#[/?\#\\\\].*$#s', '', $host);
        $host = (string) preg_replace('/:\d{1,5}$/', '', $host);
        $host = rtrim((string) preg_replace('/^(?:\*\.)?(?:www\.)?/', '', $host), '.');
        if ($host !== '' && preg_match('/[^\x00-\x7F]/', $host) === 1 && preg_match('/[\s@:]/u', $host) !== 1) {
            $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) : false;
            $host = is_string($ascii) ? $ascii : '';
        }
        if (strlen($host) > 253 || preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/', $host) !== 1) {
            return '';
        }
        if (preg_match('/\.\d+$/', $host) === 1 && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return '';
        }

        return $host;
    }

    /** @param list<string> $domains Text für das Eingabefeld, Umlaute lesbar */
    public static function listText(array $domains): string
    {
        return implode("\n", array_map(static function (string $domain): string {
            $readable = function_exists('idn_to_utf8') && str_contains($domain, 'xn--') ? idn_to_utf8($domain, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46) : false;

            // Nur anzeigen, was beim nächsten Speichern dieselbe Domain ergibt.
            return is_string($readable) && self::normalizeDomain($readable) === $domain ? $readable : $domain;
        }, $domains));
    }

    /** Zeichenkette für die Einstellungstabelle; '' in der Werkseinstellung. */
    public static function encode(array $values): string
    {
        $values = self::normalize($values);

        return $values === self::factory() ? '' : (string) json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Abstand zwischen den Blöcken: `tight`, `normal`, `wide` oder '' (Vorgabe des Themes). */
    public static function blockGap(): string
    {
        $gap = (string) self::get()['editor_block_gap'];

        return $gap === 'theme' ? '' : $gap;
    }

    /** `nofollow` zusätzlich zu `ugc` an Links aus Forenbeiträgen und Signaturen? */
    public static function ugcNofollow(): bool
    {
        return self::get()['editor_ugc_nofollow'] === true;
    }

    /**
     * Angaben für die Editor-Skripte, nur Abweichungen von der Werkseinstellung.
     *
     * @return array<string, mixed>
     */
    public static function clientConfig(): array
    {
        $values = self::get();
        $factory = self::factory();
        $changed = static fn (string $key): bool => $values[$key] !== $factory[$key];
        $config = array_filter([
            'rel' => $changed('editor_link_rel') ? $values['editor_link_rel'] : null,
            'sponsored' => $values['editor_link_sponsored_domains'] ?: null,
            'untrusted' => $values['editor_link_untrusted_domains'] ?: null,
            'newTab' => $changed('editor_link_new_tab') ? $values['editor_link_new_tab'] : null,
            'gap' => $changed('editor_block_gap') ? $values['editor_block_gap'] : null,
        ], static fn (mixed $value): bool => $value !== null);

        $blocks = [];
        foreach ([
            'editor_heading_level' => ['header', 'level', true],
            'editor_list_style' => ['list', 'style', false],
            'editor_quote_design' => ['quote', 'design', false],
            'editor_image_size' => ['image', 'size', false],
            'editor_image_alignment' => ['image', 'alignment', false],
            'editor_image_border' => ['image', 'borderStyle', false],
            'editor_gallery_columns' => ['imageGallery', 'columns', true],
            'editor_button_color' => ['button', 'color', false],
            'editor_button_align' => ['button', 'align', false],
            'editor_spacer_height' => ['spacer', 'height', true],
            'editor_delimiter_thickness' => ['delimiter', 'lineThickness', true],
        ] as $key => [$block, $field, $numeric]) {
            if ($changed($key)) {
                $blocks[$block][$field] = $numeric ? (int) $values[$key] : $values[$key];
            }
        }
        if ($changed('editor_notice_type')) {
            $blocks['warning'] = ['variant' => $values['editor_notice_type']];
            $blocks['alert'] = ['type' => $values['editor_notice_type']];
        }
        if ($changed('editor_table_headings')) {
            $blocks['table'] = ['withHeadings' => true];
        }
        if (isset($blocks['spacer'])) {
            $blocks['spacer']['preset'] = $blocks['spacer']['height'] . 'px';
        }

        return $blocks === [] ? $config : $config + ['blocks' => $blocks];
    }

    /** Attribut ` data-cms-editor-defaults="…"` (JSON, maskiert) für `<body>` oder Editor-Rahmen; '' in der Werkseinstellung. */
    public static function clientAttribute(): string
    {
        $config = self::clientConfig();

        return $config === [] ? '' : ' data-cms-editor-defaults="' . htmlspecialchars((string) json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') . '"';
    }
}
