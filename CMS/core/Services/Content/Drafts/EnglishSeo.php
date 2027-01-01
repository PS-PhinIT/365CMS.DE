<?php
/**
 * SEO-Angaben der englischen Fassung als Feld der Arbeitsfassung (4.5.0).
 *
 * Englischer Titel und Text stehen in den Spalten des Inhalts, die SEO-Angaben dazu in seiner englischen Zeile von `content_translations`.
 * Gepflegt werden sie unter „Übersetzungen“. Gibt es zum Inhalt eine Arbeitsfassung, wandern sie in deren englische Gruppe und erscheinen
 * mit ihr; sonst stünden sie schon auf der Website, während der Text dazu noch wartet.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationMirror;
use CMS\Services\Content\Translation\TranslationRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class EnglishSeo
{
    /** Feld der Fassung: JSON mit den ausgefüllten Angaben, leer ohne */
    public const FIELD = 'seo_en';

    /**
     * @param array<string, list<string>> $fields Felder je Gruppe
     * @return array<string, list<string>>
     */
    public static function withField(array $fields): array
    {
        return array_replace($fields, ['en' => [...$fields['en'], self::FIELD]]);
    }

    public static function current(string $type, int $id): string
    {
        return self::encode(TranslationRepository::getInstance()->find($type, $id, 'en')['meta'] ?? []);
    }

    /** Die Angaben stehen nicht in der Zeile des Inhalts; ihre Änderung soll das Veröffentlichen trotzdem bemerken. @param string|null $current aus `current()`, wenn schon gelesen */
    public static function withVersion(string $rowVersion, string $type, int $id, ?string $current = null): string
    {
        return $rowVersion !== '' ? $rowVersion . '.' . hash('crc32b', $current ?? self::current($type, $id)) : '';
    }

    /** @param array<string, mixed> $meta */
    public static function encode(array $meta): string
    {
        $values = [];
        foreach (array_keys(TranslationEditorService::META_FIELDS) as $field) {
            // Immer dieselbe Reihenfolge: Verglichen wird der Text.
            $value = is_string($meta[$field] ?? null) ? trim($meta[$field]) : '';
            $values += $value !== '' ? [$field => $value] : [];
        }

        return $values !== [] ? (string) json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
    }

    /** @return array<string, string> */
    public static function decode(mixed $value): array
    {
        $meta = is_string($value) ? json_decode($value, true) : null;

        return array_filter(array_intersect_key(is_array($meta) ? $meta : [], TranslationEditorService::META_FIELDS), is_string(...));
    }

    /**
     * Unveränderte Angaben gelten ohne Prüfung: Im Editor des Inhalts sieht sie niemand, dort ließe sich ein alter Fehler nicht beheben.
     *
     * @param string|null $current aus `current()`, wenn schon gelesen
     * @return array{value: string, error?: string}
     */
    public static function clean(string $type, int $id, mixed $value, ?string $current = null): array
    {
        $current ??= self::current($type, $id);
        if ($value === $current) {
            return ['value' => $current];
        }
        $result = TranslationEditorService::getInstance()->cleanMeta($type, self::decode($value));

        return ['value' => self::encode($result['values'])] + array_intersect_key($result, ['error' => 1]);
    }

    /** In der Transaktion der Veröffentlichung, nachdem die Spalten geschrieben sind. */
    public static function apply(string $type, int $id, mixed $value): void
    {
        if (!is_string($value) || $value === self::current($type, $id)) {
            return;
        }
        TranslationMirror::getInstance()->sync($type, $id);
        TranslationRepository::getInstance()->saveMeta($type, $id, 'en', self::decode($value));
    }

    /** Lesbar für den Vergleich, je Zeile eine Angabe. */
    public static function describe(mixed $value): string
    {
        $values = self::decode($value);

        return implode("\n", array_map(static fn (string $field, string $text): string => ContentDraftService::unitLabel($field) . ': ' . $text, array_keys($values), $values));
    }
}
