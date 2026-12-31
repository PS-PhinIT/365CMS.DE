<?php
/**
 * Was der Textvergleich eines Editor.js-Blocks nicht zeigt (4.5.0): Linkziele, Adressen von Einbettungen und Medien, die Nummer einer
 * Vorlage und ob sich Formatierung oder Einstellungen unterscheiden. Wer eine Änderung freigibt, soll auch das sehen.
 *
 * @package CMSv2\Core\Services\EditorJs
 */

declare(strict_types=1);

namespace CMS\Services\EditorJs;

use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\ReusableBlocks\ReusableBlockService;

if (!defined('ABSPATH')) {
    exit;
}

final class EditorJsBlockFacts
{
    /** Angaben, die der Textvergleich überspringt und die trotzdem eine Adresse sind */
    private const ADDRESS_KEYS = ['source', 'embed'];
    private const URL_ATTRIBUTES = '/\s(href|src|srcset|poster|action|formaction|data)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i';

    /**
     * @param array<array-key, mixed> $block Block mit `type`, `data` und `tunes`
     * @param list<string> $hidden Schlüssel, die der Textvergleich überspringt
     * @return array{link: list<string>, address: list<string>, template: list<string>, formal: string, hidden: list<string>, block: array<array-key, mixed>}
     */
    public static function of(array $block, array $hidden): array
    {
        $facts = ['link' => [], 'address' => [], 'template' => array_map(strval(...), ReusableBlockService::extractBlockIds($block))];
        $formal = [];
        $data = EditorJsBlockIdentity::strip([$block])[0];
        self::collect(array_intersect_key($data, ['data' => 1, 'tunes' => 1]), $facts, $formal, array_flip($hidden), ($block['type'] ?? '') === ReusableBlockService::BLOCK_TYPE);

        return $facts + ['formal' => $formal === [] ? '' : md5((string) json_encode($formal, JSON_PARTIAL_OUTPUT_ON_ERROR)), 'hidden' => $hidden, 'block' => $block];
    }

    /** Dasselbe für Text, der kein Editor.js-Dokument ist. @return array{link: list<string>, address: list<string>, template: list<string>, formal: string, hidden: list<string>, block: array<array-key, mixed>} */
    public static function ofHtml(string $html): array
    {
        return self::of(['data' => ['html' => $html]], []);
    }

    /**
     * Unterschiede als Zeilen, die im Vergleich hinter dem Text des Blocks stehen.
     *
     * @param array<string, mixed>|null $before null: Der Block ist neu
     * @param array<string, mixed>|null $after null: Der Block entfällt
     * @param bool $sameText Der Text des Blocks ist unverändert
     * @return list<array{op: string, text: string}>
     */
    public static function diff(?array $before, ?array $after, bool $sameText = false): array
    {
        $segments = [];
        foreach (['link', 'address', 'template'] as $kind) {
            foreach (self::pairs($before[$kind] ?? [], $after[$kind] ?? []) as [$old, $new]) {
                [$old, $new] = array_map(static fn (?string $value): ?string => $value !== null && $kind === 'template' ? self::templateLabel((int) $value) : $value, [$old, $new]);
                array_push(
                    $segments,
                    ['op' => 'eq', 'text' => "\n" . ContentDraftService::text('diff.' . $kind) . ' '],
                    ...($old !== null ? [['op' => 'del', 'text' => $old]] : []),
                    ...($old !== null && $new !== null ? [['op' => 'eq', 'text' => ' → ']] : []),
                    ...($new !== null ? [['op' => 'ins', 'text' => $new]] : [])
                );
            }
        }
        if ($before !== null && $after !== null && $before['formal'] !== $after['formal'] && self::formal($before) !== self::formal($after)) {
            $segments[] = ['op' => 'eq', 'text' => "\n" . ContentDraftService::text($sameText && $segments === [] ? 'diff.formal' : 'diff.formal_block')];
        }

        return $segments;
    }

    /**
     * Formatierung und Einstellungen, wie das Speichern sie ablegt: Ergänzt es an älteren Blöcken nur übliche Vorgaben, ist das keine
     * Änderung. Blöcke, deren Plugin fehlt, zählen, wie sie sind.
     *
     * @param array<string, mixed> $facts
     */
    private static function formal(array $facts): string
    {
        $clean = json_decode((new EditorJsSanitizer())->sanitize((string) json_encode(['blocks' => [$facts['block']]])), true)['blocks'] ?? [];

        return count($clean) === 1 ? self::of($clean[0], $facts['hidden'])['formal'] : $facts['formal'];
    }

    /**
     * Bei gleich vielen Angaben zählt die Stelle: Auch zwei vertauschte Linkziele sind eine Änderung.
     *
     * @param list<string> $before
     * @param list<string> $after
     * @return list<array{?string, ?string}>
     */
    private static function pairs(array $before, array $after): array
    {
        if (count($before) !== count($after)) {
            $left = $after;
            $before = array_values(array_filter($before, static function (string $value) use (&$left): bool {
                $at = array_search($value, $left, true);
                if ($at !== false) {
                    unset($left[$at]);
                }

                return $at === false;
            }));
            $after = array_values($left);
        }

        return array_values(array_filter(array_map(null, $before, $after), static fn (array $pair): bool => $pair[0] !== $pair[1]));
    }

    private static function templateLabel(int $id): string
    {
        $template = ReusableBlockService::getInstance()->find($id);

        return ContentDraftService::text($template !== null ? 'diff.template_name' : 'diff.template_missing', $id, (string) ($template['title'] ?? ''));
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, list<string>> $facts
     * @param list<mixed> $formal
     * @param array<string, int> $hidden
     */
    private static function collect(array $node, array &$facts, array &$formal, array $hidden, bool $template, int $depth = 0): void
    {
        if ($depth > 32) {
            return;
        }
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                self::collect($value, $facts, $formal, $hidden, $template || ($key === 'data' && ($node['type'] ?? null) === ReusableBlockService::BLOCK_TYPE), $depth + 1);
                continue;
            }
            // Leere Angaben ergänzt der Editor beim Speichern selbst; die Nummer der Vorlage steht schon als eigene Zeile da.
            if (in_array($value, [null, '', false], true) || ($template && $key === 'id')) {
                continue;
            }
            if (is_string($key) && in_array($key, self::ADDRESS_KEYS, true)) {
                $facts['address'][] = (string) $value;
            } elseif (is_string($key) && isset($hidden[$key])) {
                $formal[] = [$key, (string) $value];
            } elseif (is_string($value)) {
                $nested = $value[0] === '{' ? json_decode($value, true, 64) : null;
                is_array($nested) ? self::collect($nested, $facts, $formal, $hidden, false, $depth + 1) : self::markup($value, $facts, $formal);
            }
        }
    }

    /**
     * @param array<string, list<string>> $facts
     * @param list<mixed> $formal
     */
    private static function markup(string $html, array &$facts, array &$formal): void
    {
        preg_match_all('/<\/?[a-z][^>]*>/i', $html, $tags);
        foreach (preg_grep('/^<br\b/i', $tags[0], PREG_GREP_INVERT) ?: [] as $tag) {
            $formal[] = preg_replace_callback(self::URL_ATTRIBUTES, static function (array $match) use (&$facts): string {
                $facts[strtolower($match[1]) === 'href' ? 'link' : 'address'][] = html_entity_decode(implode('', array_slice($match, 2)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

                return ' ' . $match[1];
            }, $tag);
        }
    }
}
