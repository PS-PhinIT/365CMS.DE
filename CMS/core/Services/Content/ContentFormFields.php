<?php
/**
 * Formularfelder, die Beiträge und Seiten gemeinsam haben (4.5.0): Namen, Werte aus der gespeicherten Zeile und Aufbereitung für
 * den Editor. Die vollständigen Feldlisten stehen in `PostsModule::FIELDS` und `PagesModule::FIELDS`.
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Services\EditorJs\EditorJsBlockIdentity;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Translation\EditorJsTextMap;
use CMS\Services\SEOService;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentFormFields
{
    /** Angaben der SEO-Karte aus `seo_meta` */
    public const SEO = [
        'focus_keyphrase', 'keywords', 'canonical_url', 'robots_index', 'robots_follow', 'og_title', 'og_description', 'og_image',
        'twitter_title', 'twitter_description', 'twitter_image', 'twitter_card', 'schema_type', 'sitemap_priority', 'sitemap_changefreq', 'hreflang_group',
    ];
    /** Alles, was ein unvollständig übertragenes Formular nicht überschreiben darf */
    public const SEO_FORM = ['meta_title', 'meta_description', ...self::SEO, SEOService::FORM_COMPLETE_FIELD];
    public const DATES = ['content_updated_date', 'content_updated_time', 'expires_date', 'expires_time', 'review_due_date'];
    public const CUSTOM = [CustomFieldService::FIELD_PRESENT, CustomFieldService::FIELD_VALUES];
    /**
     * Felder, die nicht zum Inhalt gehören: Status, Termine, Aktionen, Bearbeitungsstand. Eine Arbeitsfassung enthält sie nie.
     */
    public const CONTROL = [
        'csrf_token', '_action', 'action', 'id', 'editor_locale', 'content_original', 'content_en_original', 'content_untouched', 'content_en_untouched', 'status', 'publish_intent', 'publish_date', 'publish_time',
        'treat_update_as_new', 'planned_date', 'planned_time', 'review_done', 'workflow_comment', CustomFieldService::FIELD_TEMPLATE, EditLockService::FIELD_VERSION, EditLockService::FIELD_SESSION, EditLockService::FIELD_CONFIRM,
        ...DraftEditor::FORM_FIELDS, 'accessibility_token',
    ];

    /** @return array{string, string} Tag und Uhrzeit für Datumsfelder, leer ohne Zeitpunkt */
    public static function splitDateTime(mixed $value): array
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        $timestamp = $value !== '' && !str_starts_with($value, '0000') ? strtotime($value) : false;

        return $timestamp !== false ? [date('Y-m-d', $timestamp), date('H:i', $timestamp)] : ['', ''];
    }

    /** Eingegebener Zeitpunkt für das erneut gezeigte Formular, auch ein geleerter; der gespeicherte gilt nur, wenn das Feld fehlt. */
    public static function submittedDateTime(array $post, string $prefix, mixed $stored): string
    {
        $date = trim((string) ($post[$prefix . '_date'] ?? ''));
        $time = trim((string) ($post[$prefix . '_time'] ?? ''));

        return $date !== '' ? $date . ' ' . ($time !== '' ? $time : '00:00') . ':00' : (array_key_exists($prefix . '_date', $post) ? '' : trim((string) ($stored ?? '')));
    }

    /**
     * Ablauf und Wiedervorlage aus den Eingaben für das erneut gezeigte Formular. Geleert heißt hier „keins“.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed> leer, wenn das Formular die Felder nicht enthielt
     */
    public static function expiryDraft(array $post): array
    {
        $draft = [];
        foreach (['expires' => 'expires_at', 'review_due' => 'review_due_at'] as $prefix => $column) {
            if (array_key_exists($prefix . '_date', $post)) {
                $draft[$column] = self::submittedDateTime($post, $prefix, null);
            }
        }

        return $draft === [] ? [] : $draft + ['review_done' => ($post['review_done'] ?? '') === '1'];
    }

    /**
     * Gespeicherte Zeile mit den Werten einer Arbeitsfassung, wie der Editor sie zeigt (4.5.0).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $fields Feldwerte der Fassung
     * @return array<string, mixed>
     */
    public static function draftRow(array $row, array $fields): array
    {
        $custom = $fields[CustomFieldService::FIELD_VALUES] ?? null;

        return array_replace($row, array_intersect_key($fields, $row), self::expiryDraft($fields), is_array($custom)
            ? [CustomFieldService::COLUMN => CustomFieldService::getInstance()->withValues(isset($row[CustomFieldService::COLUMN]) ? (string) $row[CustomFieldService::COLUMN] : null, $custom)]
            : []);
    }

    /**
     * Geladener Editor.js-Inhalt, wenn ihn laut Formular niemand bearbeitet hat: Der Editor schreibt älteren Text schon beim Öffnen um.
     * Stimmt der Text nicht überein, zählt die Eingabe; sonst ginge sie ohne Hinweis verloren. Ohne JavaScript meldet das Formular nichts:
     * Dann gilt der Inhalt als unbearbeitet, wenn es genau das zurückschickt, was die Ansicht aus dem geladenen gemacht hat.
     *
     * @param array<string, mixed> $post
     * @return string|null null, wenn die Eingabe gilt
     */
    public static function untouchedContent(array $post, string $field): ?string
    {
        [$original, $input] = [$post[$field . '_original'] ?? null, $post[$field] ?? null];
        if (!is_string($original) || !is_string($input)) {
            return null;
        }
        $untouched = ($post[$field . DraftEditor::UNTOUCHED] ?? '') === '1'
            ? self::plainText($input) === self::plainText($original)
            // Meist genügt der direkte Vergleich; das Aufbereiten langer Texte kostet mehr als das übrige Speichern.
            : trim($original) !== '' && (EditorJsBlockIdentity::same($input, $original) || EditorJsBlockIdentity::same($input, (string) json_encode(EditorJsContentNormalizer::normalize($original))));

        return $untouched ? $original : null;
    }

    /** Reiner Text ohne Leerraum, aus HTML oder einem Editor.js-Dokument; Bildbeschreibungen zählen mit, der Editor macht daraus Bildunterschriften. */
    private static function plainText(string $content): string
    {
        $document = json_decode($content, true);
        if (is_array($document) && is_array($document['blocks'] ?? null)) {
            $content = '';
            foreach ($document['blocks'] as $block) {
                $content .= is_scalar($block['data']['code'] ?? null) ? htmlspecialchars((string) $block['data']['code']) : '';
                EditorJsTextMap::map(['blocks' => [$block]], static function (string $text, bool $isHtml) use (&$content): string {
                    $content .= $isHtml ? $text : htmlspecialchars($text);

                    return $text;
                });
            }
        }
        $content = (string) preg_replace('/<img\b[^>]*?\salt=(["\'])(.*?)\1[^>]*>/is', '$2', $content);

        return (string) preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Felder aus Zeile und `seo_meta`, die Beiträge und Seiten gemeinsam haben.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function fromRow(string $type, array $row): array
    {
        [$updatedDate, $updatedTime] = self::splitDateTime($row['content_updated_at'] ?? null);
        [$expiresDate, $expiresTime] = self::splitDateTime($row['expires_at'] ?? null);
        $fields = [
            'category_id' => (int) ($row['category_id'] ?? 0),
            'featured_image' => (string) ($row['featured_image'] ?? ''),
            'featured_image_temp_path' => '',
            'content_updated_date' => $updatedDate,
            'content_updated_time' => $updatedTime,
            'expires_date' => $expiresDate,
            'expires_time' => $expiresTime,
            'review_due_date' => self::splitDateTime($row['review_due_at'] ?? null)[0],
            'meta_title' => (string) ($row['meta_title'] ?? ''),
            'meta_description' => (string) ($row['meta_description'] ?? ''),
        ];
        $seo = SEOService::getInstance()->getContentMeta($type, (int) ($row['id'] ?? 0));
        foreach (self::SEO as $field) {
            $value = $seo[$field] ?? '';
            $fields[$field] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        }

        return $fields + [
            SEOService::FORM_COMPLETE_FIELD => '1',
            CustomFieldService::FIELD_PRESENT => '1',
            CustomFieldService::FIELD_VALUES => CustomFieldService::getInstance()->formValues(isset($row[CustomFieldService::COLUMN]) ? (string) $row[CustomFieldService::COLUMN] : null),
        ];
    }

    /**
     * SEO-Angaben aus Feldwerten, wie die Editoren sie erwarten.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function seoEditorData(array $post, string $defaultSchema, string $defaultChangefreq): array
    {
        $defaults = ['twitter_card' => 'summary_large_image', 'schema_type' => $defaultSchema, 'sitemap_changefreq' => $defaultChangefreq];
        $data = [];
        foreach (self::SEO as $field) {
            $data[$field] = str_starts_with($field, 'robots_') ? !empty($post[$field]) : (string) ($post[$field] ?? $defaults[$field] ?? '');
        }

        return $data;
    }

    /**
     * Eigene Felder (V44-01) für das erneut gezeigte Formular: gültige Eingaben für die Spalte, Rohwerte zum Korrigieren.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    public static function customFieldsDraft(string $type, array $post, array $stored): array
    {
        $present = $post[CustomFieldService::FIELD_PRESENT] ?? '';
        if (!is_scalar($present) || (string) $present !== '1') {
            return [];
        }

        return [
            CustomFieldService::COLUMN => CustomFieldService::getInstance()->applyInput($type, $post, isset($stored[CustomFieldService::COLUMN]) ? (string) $stored[CustomFieldService::COLUMN] : null, false, true)['json'],
            'custom_fields_form' => is_array($post[CustomFieldService::FIELD_VALUES] ?? null) ? $post[CustomFieldService::FIELD_VALUES] : [],
        ];
    }

    /**
     * Redaktionskalender: eingegebenes „Geplantes Datum“ für das erneut gezeigte Formular.
     *
     * @param array<string, mixed> $post
     * @return array<string, string>
     */
    public static function plannedDraft(array $post): array
    {
        return array_key_exists('planned_date', $post)
            ? ['planned_date' => trim((string) $post['planned_date']), 'planned_time' => trim((string) ($post['planned_time'] ?? ''))]
            : [];
    }

    /**
     * Zusatzfelder einer Vorlage als Texte, wie das Formular sie schickt: Listen zeilenweise.
     *
     * @return array<string, string|int|float|bool|null>
     */
    public static function templateValues(?string $json, bool $nestedAsJson = false): array
    {
        $values = json_decode((string) $json, true);
        $values = is_array($values) ? $values : [];
        // Reservierter Kernblock (`_cms`, z. B. Kennzeichnung „Anzeige“) ist kein Vorlagenfeld.
        unset($values[SponsoredContentService::META_NAMESPACE]);
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $nestedAsJson
                    ? (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
                    : implode("\n", array_map(static fn (mixed $line): string => is_scalar($line) ? (string) $line : '', $value));
            } elseif (!is_scalar($value) && $value !== null) {
                unset($values[$key]);
            }
        }

        return $values;
    }
}
