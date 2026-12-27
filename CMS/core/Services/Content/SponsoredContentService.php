<?php
/**
 * Kennzeichnung „Gesponsert / Anzeige“ für Inhalte (4.3.5, S-01, D436-01/D436-12).
 *
 * Speicherort ohne Schemaänderung: reservierter Schlüssel `_cms.sponsored` in der Meta-JSON-Spalte des Inhalts
 * (Beiträge: `posts.post_meta_json`). Der Namensraum `_cms` gehört dem Kern; andere Schlüssel darunter bleiben beim
 * Schreiben unberührt.
 *
 * ```json
 * {"_cms": {"sponsored": {"v": 1, "enabled": true, "label": "anzeige", "sponsor_name": "…", "sponsor_url": "https://…",
 *   "disclosure": "", "set_by": 12, "set_at": "2026-12-27T10:15:00+01:00"}}}
 * ```
 *
 * - `fromRow()`/`forContent()` liefern die normalisierte Kennzeichnung oder `null` (nicht gekennzeichnet). Für
 *   Beiträge läuft das Ergebnis durch den Filter `cms_post_sponsorship` (`?array $sponsorship, array|object $row`).
 * - `normalizeStored()` übernimmt nur bekannte Schlüssel mit Typprüfung (Formular, Import, Filter-Rückgaben).
 * - `normalizeInput()` liest die Felder des Adminformulars (`sponsored_present`, `sponsored_enabled`,
 *   `sponsored_label`, `sponsor_name`, `sponsor_url`, `sponsored_disclosure`).
 * - `mergeIntoMetaJson()` schreibt/entfernt `_cms.sponsored` in einem Meta-JSON-String.
 *
 * Typoffen: `CONTENT_TYPES` ordnet Inhaltstyp → Tabelle/Spalte zu. In 4.3.5 nur `post` (D436-12); Seiten
 * (`pages.page_meta_json`) lassen sich später ohne Umbau ergänzen.
 *
 * @package CMSv2\Core\Services\Content
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Database;
use CMS\Hooks;

if (!defined('ABSPATH')) {
    exit;
}

final class SponsoredContentService
{
    public const META_NAMESPACE = '_cms';
    public const META_KEY = 'sponsored';
    public const VERSION = 1;

    /** Sichtbare Kennzeichnung (D436-07); Standard „Anzeige“. */
    public const LABELS = ['anzeige', 'werbung', 'gesponsert'];
    public const DEFAULT_LABEL = 'anzeige';

    public const MAX_SPONSOR_NAME = 150;
    public const MAX_SPONSOR_URL = 500;
    public const MAX_DISCLOSURE = 300;

    /** Inhaltstyp → Tabelle (ohne Präfix) und Meta-JSON-Spalte. */
    public const CONTENT_TYPES = [
        'post' => ['table' => 'posts', 'column' => 'post_meta_json'],
    ];

    /** Formularfelder (nicht `post_meta[...]`, damit die Vorlagenlogik sie nicht verarbeitet). */
    public const FIELD_PRESENT = 'sponsored_present';
    public const FIELD_ENABLED = 'sponsored_enabled';
    public const FIELD_LABEL = 'sponsored_label';
    public const FIELD_SPONSOR_NAME = 'sponsor_name';
    public const FIELD_SPONSOR_URL = 'sponsor_url';
    public const FIELD_DISCLOSURE = 'sponsored_disclosure';

    private const ENGLISH_LABELS = [
        'anzeige' => 'Advertisement',
        'werbung' => 'Advertising',
        'gesponsert' => 'Sponsored',
    ];
    private const GERMAN_LABELS = [
        'anzeige' => 'Anzeige',
        'werbung' => 'Werbung',
        'gesponsert' => 'Gesponsert',
    ];

    private static ?self $instance = null;

    /** @var array<string, ?string> Meta-JSON je `typ:id` (Cache pro Anfrage) */
    private array $metaCache = [];

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function supportsType(string $type): bool
    {
        return isset(self::CONTENT_TYPES[$type]);
    }

    /**
     * Kennzeichnung aus einer Inhaltszeile (`SELECT p.*`). Fehlt die Meta-Spalte in der Zeile, gilt der Inhalt als
     * nicht gekennzeichnet (keine Datenbankabfrage; dafür `forContent()`).
     *
     * @param array<string,mixed>|object|null $row
     * @return array<string,mixed>|null
     */
    public function fromRow(array|object|null $row, string $type = 'post'): ?array
    {
        if ($row === null || !$this->supportsType($type)) {
            return null;
        }

        $data = is_object($row) ? get_object_vars($row) : $row;
        $column = self::CONTENT_TYPES[$type]['column'];
        $raw = $data[$column] ?? null;

        return $this->filtered($this->fromMetaJson(is_string($raw) ? $raw : null), $row, $type);
    }

    /**
     * Kennzeichnung per ID aus der Datenbank (Cache pro Anfrage). Unbekannter Typ oder ID ≤ 0 → `null` ohne Abfrage.
     *
     * @return array<string,mixed>|null
     */
    public function forContent(string $type, int $id): ?array
    {
        if ($id <= 0 || !$this->supportsType($type)) {
            return null;
        }

        $json = $this->loadMetaJson($type, $id);

        return $this->filtered($this->fromMetaJson($json), ['id' => $id, self::CONTENT_TYPES[$type]['column'] => $json], $type);
    }

    /**
     * Rohwert ohne Filter aus einem Meta-JSON-String.
     *
     * @return array<string,mixed>|null
     */
    public function fromMetaJson(?string $json): ?array
    {
        $meta = $this->decodeMeta($json);
        $namespace = $meta[self::META_NAMESPACE] ?? null;

        return is_array($namespace) ? $this->normalizeStored($namespace[self::META_KEY] ?? null) : null;
    }

    /**
     * Prüft einen gespeicherten oder importierten Block: nur bekannte Schlüssel mit Typprüfung, `enabled` muss
     * `true` sein. Ergebnis enthält immer alle Schlüssel; sonst `null`.
     *
     * @return array{v:int,enabled:bool,label:string,sponsor_name:string,sponsor_url:string,disclosure:string,set_by:int,set_at:string}|null
     */
    public function normalizeStored(mixed $value): ?array
    {
        if (!is_array($value) || ($value['enabled'] ?? false) !== true) {
            return null;
        }

        $setBy = $value['set_by'] ?? 0;
        $setAt = is_string($value['set_at'] ?? null) ? trim($value['set_at']) : '';
        if ($setAt !== '' && (strlen($setAt) > 40 || strtotime($setAt) === false)) {
            $setAt = '';
        }

        return [
            'v' => self::VERSION,
            'enabled' => true,
            'label' => $this->normalizeLabel($value['label'] ?? null),
            'sponsor_name' => $this->plainText($value['sponsor_name'] ?? '', self::MAX_SPONSOR_NAME),
            'sponsor_url' => $this->normalizeSponsorUrl($value['sponsor_url'] ?? ''),
            'disclosure' => $this->plainText($value['disclosure'] ?? '', self::MAX_DISCLOSURE),
            'set_by' => is_int($setBy) && $setBy > 0 ? $setBy : 0,
            'set_at' => $setAt,
        ];
    }

    /**
     * Liest die Formularfelder. `present` ist nur wahr, wenn das Formular die Gruppe mitgeschickt hat
     * (`sponsored_present=1`); nur dann bedeutet ein fehlendes Kästchen „aus“. `value` enthält keine
     * `set_by`/`set_at` (setzt der Server). Eine ungültige Sponsor-URL wird verworfen und als `error` gemeldet.
     *
     * @param array<string,mixed> $post
     * @return array{present:bool,value:array<string,mixed>|null,error:string|null}
     */
    public function normalizeInput(array $post): array
    {
        $present = is_scalar($post[self::FIELD_PRESENT] ?? null) && (string) $post[self::FIELD_PRESENT] === '1';
        if (!$present) {
            return ['present' => false, 'value' => null, 'error' => null];
        }

        $enabled = is_scalar($post[self::FIELD_ENABLED] ?? null) && in_array((string) $post[self::FIELD_ENABLED], ['1', 'on', 'true'], true);
        if (!$enabled) {
            return ['present' => true, 'value' => null, 'error' => null];
        }

        $rawUrl = is_scalar($post[self::FIELD_SPONSOR_URL] ?? null) ? trim((string) $post[self::FIELD_SPONSOR_URL]) : '';
        $url = $this->normalizeSponsorUrl($rawUrl);
        $error = ($rawUrl !== '' && $url === '')
            ? $this->translate('posts.sponsored.error_url', 'Die Sponsor-URL muss mit http:// oder https:// beginnen und darf höchstens 500 Zeichen lang sein.')
            : null;

        $value = $this->normalizeStored([
            'enabled' => true,
            'label' => is_scalar($post[self::FIELD_LABEL] ?? null) ? (string) $post[self::FIELD_LABEL] : self::DEFAULT_LABEL,
            'sponsor_name' => is_scalar($post[self::FIELD_SPONSOR_NAME] ?? null) ? (string) $post[self::FIELD_SPONSOR_NAME] : '',
            'sponsor_url' => $url,
            'disclosure' => is_scalar($post[self::FIELD_DISCLOSURE] ?? null) ? (string) $post[self::FIELD_DISCLOSURE] : '',
        ]);

        return ['present' => true, 'value' => $value, 'error' => $error];
    }

    /**
     * Schreibt (`$sponsorship` ≠ null) oder entfernt `_cms.sponsored` im Meta-JSON. Andere Schlüssel bleiben; ein
     * leerer `_cms`-Block wird entfernt; ein leeres Ergebnis ist `null`. Ungültiges JSON wird wie leer behandelt.
     *
     * @param array<string,mixed>|null $sponsorship
     */
    public function mergeIntoMetaJson(?string $json, ?array $sponsorship): ?string
    {
        $meta = $this->decodeMeta($json);
        $namespace = is_array($meta[self::META_NAMESPACE] ?? null) ? $meta[self::META_NAMESPACE] : [];

        $normalized = $sponsorship !== null ? $this->normalizeStored($sponsorship) : null;
        if ($normalized !== null) {
            $namespace[self::META_KEY] = $normalized;
        } else {
            unset($namespace[self::META_KEY]);
        }

        if ($namespace === []) {
            unset($meta[self::META_NAMESPACE]);
        } else {
            $meta[self::META_NAMESPACE] = $namespace;
        }

        if ($meta === []) {
            return null;
        }

        $encoded = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : null;
    }

    /**
     * Übernimmt den ganzen `_cms`-Block aus `$sourceJson` in `$targetJson` (z. B. Speichern ohne die Formulargruppe,
     * weil `post_meta_json` aus den Vorlagenfeldern neu entsteht).
     */
    public function carryReservedNamespace(?string $targetJson, ?string $sourceJson): ?string
    {
        $source = $this->decodeMeta($sourceJson);
        $target = $this->decodeMeta($targetJson);
        unset($target[self::META_NAMESPACE]);
        if (is_array($source[self::META_NAMESPACE] ?? null) && $source[self::META_NAMESPACE] !== []) {
            $target[self::META_NAMESPACE] = $source[self::META_NAMESPACE];
        }

        if ($target === []) {
            return null;
        }

        $encoded = json_encode($target, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : null;
    }

    /** Ändern sich sichtbare Angaben (Label, Sponsor, Hinweis)? `set_by`/`set_at` zählen nicht. */
    public function sameDisclosure(?array $a, ?array $b): bool
    {
        $strip = static function (?array $value): ?array {
            if ($value === null) {
                return null;
            }
            unset($value['set_by'], $value['set_at']);
            ksort($value);

            return $value;
        };

        return $strip($a === null ? null : $this->normalizeStored($a)) === $strip($b === null ? null : $this->normalizeStored($b));
    }

    /**
     * Sichtbares Label in der Sprache `$locale` (`de`/`en`) über `theme.post.sponsored.<label>` aus `CMS/lang`.
     *
     * @param array<string,mixed> $sponsorship
     */
    public function label(array $sponsorship, string $locale = 'de'): string
    {
        $label = $this->normalizeLabel($sponsorship['label'] ?? null);
        $fallback = strtolower($locale) === 'en' ? self::ENGLISH_LABELS[$label] : self::GERMAN_LABELS[$label];

        return $this->translate('theme.post.sponsored.' . $label, $fallback, $locale);
    }

    /** Cache leeren, z. B. nach dem Speichern (`null` = alles). */
    public function forgetCache(?string $type = null, ?int $id = null): void
    {
        if ($type === null || $id === null) {
            $this->metaCache = [];
            return;
        }

        unset($this->metaCache[$type . ':' . $id]);
    }

    public function normalizeLabel(mixed $label): string
    {
        $label = is_string($label) ? strtolower(trim($label)) : '';

        return in_array($label, self::LABELS, true) ? $label : self::DEFAULT_LABEL;
    }

    /** Nur absolute http(s)-URLs ohne Steuerzeichen, höchstens 500 Zeichen; sonst leer. */
    public function normalizeSponsorUrl(mixed $url): string
    {
        $url = is_string($url) ? trim($url) : '';
        if ($url === '' || strlen($url) > self::MAX_SPONSOR_URL || preg_match('/[\x00-\x20\x7F<>"\'\\\\]/', $url) === 1) {
            return '';
        }
        if (preg_match('#^https?://[^/?\#@]+(?:[/?\#]|$)#i', $url) !== 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return '';
        }

        return $url;
    }

    /**
     * @param array<string,mixed>|null $sponsorship
     * @param array<string,mixed>|object $row
     * @return array<string,mixed>|null
     */
    private function filtered(?array $sponsorship, array|object $row, string $type): ?array
    {
        if ($type !== 'post') {
            return $sponsorship;
        }

        $result = Hooks::applyFilters('cms_post_sponsorship', $sponsorship, $row);

        return is_array($result) ? $this->normalizeStored($result) : null;
    }

    private function loadMetaJson(string $type, int $id): ?string
    {
        $key = $type . ':' . $id;
        if (array_key_exists($key, $this->metaCache)) {
            return $this->metaCache[$key];
        }

        $json = null;
        try {
            $db = Database::instance();
            $table = self::CONTENT_TYPES[$type]['table'];
            $column = self::CONTENT_TYPES[$type]['column'];
            $value = $db->get_var("SELECT {$column} FROM {$db->getPrefix()}{$table} WHERE id = ? LIMIT 1", [$id]);
            $json = is_string($value) ? $value : null;
        } catch (\Throwable) {
            $json = null;
        }

        return $this->metaCache[$key] = $json;
    }

    /** @return array<string,mixed> */
    private function decodeMeta(?string $json): array
    {
        if ($json === null || trim($json) === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) && !array_is_list($decoded) ? $decoded : [];
    }

    private function plainText(mixed $value, int $maxLength): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $text = strip_tags($text);
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_substr($text, 0, $maxLength);
    }

    private function translate(string $key, string $fallback, ?string $locale = null): string
    {
        try {
            if (class_exists(\CMS\Services\TranslationService::class)) {
                $translated = \CMS\Services\TranslationService::getInstance()->translate($key, 'default', [], $locale);
                if ($translated !== '' && $translated !== $key) {
                    return $translated;
                }
            }
        } catch (\Throwable) {
            // Rückfall auf den festen Text.
        }

        return $fallback;
    }
}
