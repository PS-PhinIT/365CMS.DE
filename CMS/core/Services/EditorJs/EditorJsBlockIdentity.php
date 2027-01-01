<?php
/**
 * Kennungen der Editor.js-Blöcke (4.5.0). Seit 4.5.1 bleiben sie beim Bearbeiten und Speichern erhalten.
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
     * seine. In Spalten und Akkordeons werden nur vorhandene Kennungen berichtigt. Listen in den Daten anderer Blöcke bleiben, wie sie
     * sind: Deren „id“ gehört dem Block. Dieselben Blöcke ergeben immer dieselben Kennungen.
     *
     * @param array<array-key, mixed> $blocks
     * @param bool $complete false: auch auf der obersten Ebene nur vorhandene Kennungen berichtigen (4.5.1)
     * @return array<array-key, mixed>
     */
    public static function ensureUnique(array $blocks, bool $complete = true): array
    {
        $taken = [];
        self::eachId($blocks, static function (array $block) use (&$taken): array {
            if (self::isValid($block['id'] ?? null)) {
                $taken[$block['id']] = true;
            }

            return $block;
        });
        $seen = [];

        return self::eachId($blocks, static function (array $block, bool $nested) use (&$seen, $taken, $complete): array {
            if (($nested || !$complete) && !array_key_exists('id', $block)) {
                return $block;
            }
            $id = $block['id'] ?? null;
            if (!self::isValid($id) || isset($seen[$id])) {
                $seed = self::textHash($block) . "\0" . (is_scalar($id) ? (string) $id : '');
                for ($number = 0; !self::isValid($id) || isset($seen[$id]) || isset($taken[$id]); $number++) {
                    // Nie nur Ziffern: PHP machte daraus einen Zahlenschlüssel.
                    $id = 'b' . substr(md5($seed . "\0" . $number), 0, 11);
                }
            }
            $seen[$id] = true;

            return ['id' => $id] + array_diff_key($block, ['id' => 1]);
        });
    }

    /** `ensureUnique()` ohne neue Kennungen für gespeichertes JSON; ist nichts zu berichtigen, bleibt der Text, wie er ist (4.5.1). */
    public static function repairJson(string $json): string
    {
        $document = str_contains($json, '"id"') ? self::document($json) : null;
        if ($document === null) {
            return $json;
        }
        $blocks = self::ensureUnique($document['blocks'], false);
        if ($blocks === $document['blocks']) {
            return $json;
        }
        $document['blocks'] = $blocks;
        $repaired = json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($repaired) ? $repaired : $json;
    }

    /**
     * Stelle eines Blocks der obersten Ebene, zu dem etwas gehört: über die Kennung, sonst über Art und Text (4.5.1). Passt beides nicht
     * auf genau einen Block, gibt es keine Stelle.
     *
     * @param array<array-key, mixed> $blocks
     * @param string $textHash Wert aus `textHash()`; '' sucht nur nach der Kennung
     * @return int|null Nummer ab 0
     */
    public static function locate(array $blocks, string $id, string $textHash = ''): ?int
    {
        $blocks = array_values($blocks);
        $only = static function (callable $matches) use ($blocks): ?int {
            $found = array_keys(array_filter($blocks, static fn (mixed $block): bool => is_array($block) && $matches($block)));

            return count($found) === 1 ? $found[0] : null;
        };

        return ($id !== '' ? $only(static fn (array $block): bool => ($block['id'] ?? null) === $id) : null)
            ?? ($textHash !== '' ? $only(static fn (array $block): bool => self::textHash($block) === $textHash) : null);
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
     * Blöcke dort, wo Editor und Website wirklich Blöcke lesen: oberste Ebene, Spalten und Akkordeons.
     *
     * @param array<array-key, mixed> $blocks
     * @param callable(array<array-key, mixed>, bool): array<array-key, mixed> $change Block, verschachtelt
     * @return array<array-key, mixed>
     */
    private static function eachId(array $blocks, callable $change, bool $nested = false): array
    {
        foreach ($blocks as $index => $block) {
            if (!is_array($block)) {
                continue;
            }
            $block = $change($block, $nested);
            if (is_array($block['data'] ?? null)) {
                $data = &$block['data'];
                $type = EditorJsContentNormalizer::blockType($block);
                if ($type === 'columns' && is_array($data['cols'] ?? null)) {
                    foreach ($data['cols'] as $number => $column) {
                        if (is_array($column['blocks'] ?? null)) {
                            $data['cols'][$number]['blocks'] = self::eachId($column['blocks'], $change, true);
                        }
                    }
                } elseif ($type === 'accordion') {
                    if (is_array($data['blocks'] ?? null)) {
                        $data['blocks'] = self::eachId($data['blocks'], $change, true);
                    }
                    if (is_array($data['content']['blocks'] ?? null)) {
                        $data['content']['blocks'] = self::eachId($data['content']['blocks'], $change, true);
                    } elseif (is_array($data['content'] ?? null) && array_is_list($data['content'])) {
                        $data['content'] = self::eachId($data['content'], $change, true);
                    }
                }
                unset($data);
            }
            $blocks[$index] = $block;
        }

        return $blocks;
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
