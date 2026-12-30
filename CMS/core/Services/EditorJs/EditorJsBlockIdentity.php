<?php
/**
 * Kennungen der Editor.js-Blöcke (4.5.0).
 *
 * Eine Kennung ordnet einem Block Notizen zu (ab 4.5.1). Sie ist kein Inhalt: Ändern sich nur Kennungen, Zeitstempel oder
 * Editor-Version, gilt der Text als unverändert, es entsteht keine Version und kein neues Änderungsdatum. Kopien und
 * Austauschpakete enthalten keine Kennungen, sonst gehörte die Notiz des Originals auch zur Kopie.
 *
 * @package CMSv2\Core\Services\EditorJs
 */

declare(strict_types=1);

namespace CMS\Services\EditorJs;

use CMS\Services\Content\Translation\EditorJsTextMap;

if (!defined('ABSPATH')) {
    exit;
}

final class EditorJsBlockIdentity
{
    private const PATTERN = '/^[A-Za-z0-9_-]{6,32}$/D';
    /** Angaben des Dokuments, die der Editor bei jedem Speichern neu setzt. */
    private const VOLATILE = ['time' => 1, 'version' => 1];

    public static function isValid(mixed $id): bool
    {
        return is_string($id) && preg_match(self::PATTERN, $id) === 1;
    }

    /**
     * Jeder Block der obersten Ebene hat danach eine gültige Kennung, und keine kommt doppelt vor. Der erste Block behält
     * seine. In Spalten und anderen verschachtelten Blöcken werden nur vorhandene Kennungen berichtigt.
     *
     * @param array<array-key, mixed> $blocks
     * @return array<array-key, mixed>
     */
    public static function ensureUnique(array $blocks): array
    {
        $seen = [];

        return self::walk($blocks, static function (array $block, bool $nested) use (&$seen): array {
            if ($nested && !array_key_exists('id', $block)) {
                return $block;
            }
            $id = $block['id'] ?? null;
            while (!self::isValid($id) || isset($seen[$id])) {
                $id = bin2hex(random_bytes(6));
            }
            $seen[$id] = true;

            return ['id' => $id] + array_diff_key($block, ['id' => 1]);
        });
    }

    /**
     * Blöcke ohne Kennungen, auch in Spalten und anderen verschachtelten Blöcken.
     *
     * @param array<array-key, mixed> $blocks
     * @return array<array-key, mixed>
     */
    public static function strip(array $blocks): array
    {
        return self::walk($blocks, static function (array $block): array {
            unset($block['id']);

            return $block;
        });
    }

    /** `strip()` für gespeichertes JSON; Text, der kein Editor.js-Dokument ist, bleibt unverändert. */
    public static function stripJson(string $json): string
    {
        $document = self::document($json);
        if ($document === null) {
            return $json;
        }
        $document['blocks'] = self::strip($document['blocks']);
        $stripped = json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($stripped) ? $stripped : $json;
    }

    /** Derselbe Inhalt, abgesehen von Kennungen, Zeitstempel und Editor-Version? */
    public static function same(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $first = self::content($a);

        return $first !== null && $first === self::content($b);
    }

    /**
     * Inhalt ohne Kennungen, Zeitstempel und Editor-Version, zum Vergleichen; null, wenn der Text kein Editor.js-Dokument ist.
     *
     * @return array<array-key, mixed>|null
     */
    public static function content(string $json): ?array
    {
        $document = self::document($json);
        if ($document === null) {
            return null;
        }
        $document = array_diff_key($document, self::VOLATILE);
        $document['blocks'] = self::strip($document['blocks']);
        ksort($document);

        return $document;
    }

    /**
     * Unterscheiden sich die neuen Werte vom gespeicherten Stand nur in Kennungen? Dann bleibt das Änderungsdatum stehen.
     *
     * @param array<string, mixed> $stored gespeicherte Zeile
     * @param array<string, mixed> $values Spalte => neuer Wert
     * @param list<string> $contentFields Spalten mit Editor.js-Inhalt
     */
    public static function onlyIdsDiffer(array $stored, array $values, array $contentFields): bool
    {
        $differs = false;
        foreach ($values as $field => $value) {
            $old = $stored[$field] ?? null;
            if ($value === null || $old === null ? $value === $old : (string) $value === (string) $old) {
                continue;
            }
            if (!in_array($field, $contentFields, true) || !is_string($value) || !is_string($old) || !self::same($value, $old)) {
                return false;
            }
            $differs = true;
        }

        return $differs;
    }

    /**
     * Art und Text eines Blocks als Prüfsumme (32 Zeichen). Formatierung und Einstellungen zählen nicht; Blöcke ohne Text, etwa
     * Bilder ohne Bildunterschrift, vergleicht die Prüfsumme über ihre Daten.
     *
     * @param array<string, mixed> $block
     */
    public static function textHash(array $block): string
    {
        $texts = [];
        EditorJsTextMap::map(['blocks' => [$block]], static function (string $text) use (&$texts): string {
            $plain = html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />'], ' ', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $texts[] = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $plain));

            return $text;
        });
        $text = trim(implode("\n", $texts));
        if ($text === '') {
            $text = "\0" . json_encode(self::strip([$block])[0]['data'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        $type = is_string($block['type'] ?? null) ? $block['type'] : '';

        return md5($type . "\0" . $text);
    }

    /**
     * @param array<array-key, mixed> $blocks
     * @param callable(array<array-key, mixed>, bool): array<array-key, mixed> $change Block, verschachtelt
     * @return array<array-key, mixed>
     */
    private static function walk(array $blocks, callable $change, bool $nested = false): array
    {
        foreach ($blocks as $index => $block) {
            // Unter „blocks“ in den Daten eines fremden Blocks können auch andere Listen stehen; deren „id“ gehört ihm.
            if (!is_array($block) || ($nested && !is_string($block['type'] ?? null))) {
                continue;
            }
            $block = $change($block, $nested);
            if (is_array($block['data'] ?? null)) {
                $block['data'] = self::walkData($block['data'], $change);
            }
            $blocks[$index] = $block;
        }

        return $blocks;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function walkData(array $data, callable $change): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $key === 'blocks' ? self::walk($value, $change, true) : self::walkData($value, $change);
            }
        }

        return $data;
    }

    /** @return array{blocks: array<array-key, mixed>}|null */
    private static function document(string $json): ?array
    {
        $document = json_decode(trim($json), true);

        return is_array($document) && is_array($document['blocks'] ?? null) ? $document : null;
    }
}
