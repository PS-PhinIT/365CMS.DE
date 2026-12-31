<?php
/**
 * Was der Textvergleich eines Editor.js-Blocks zeigt (4.5.0) und was ihm entgeht: Linkziele, Adressen von Einbettungen und Medien, die
 * Nummer einer Vorlage und ob sich Formatierung oder Einstellungen unterscheiden. Wer eine Änderung freigibt, soll alles sehen, was sie
 * veröffentlicht. Deshalb legt eine Stelle fest, was ein Tag ist: Tags gehen in diese Angaben ein, alles andere steht im Text.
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
    /** Angaben, die auf der Website wörtlich erscheinen oder eine Adresse sind: Ein „<“ darin ist kein Tag. */
    private const LITERAL_KEYS = [
        'code' => 1, 'command' => 1, 'output' => 1, 'requestExample' => 1, 'responseExample' => 1, 'path' => 1, 'url' => 1, 'link' => 1,
        'sourceUrl' => 1, 'src' => 1, 'poster' => 1, 'file' => 1, 'version' => 1, 'date' => 1, 'label' => 1,
    ];
    /** Endet am nächsten „<“, damit auch absichtlich kaputtes HTML nur einmal gelesen wird; was nicht passt, bleibt sichtbarer Text. */
    private const TAG = '/<!--(?:[^-<]|-(?!->))*+-->|<\/?[a-z](?:"[^"<]*"|\'[^\'<]*\'|[^"\'<>])*+>/i';
    private const URL_ATTRIBUTES = '/\s(href|src|srcset|poster|action|formaction|data)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i';
    /** Tiefer kann ein gespeichertes Dokument samt eingebettetem JSON nicht verschachtelt sein. */
    private const MAX_DEPTH = 1024;

    /**
     * Sichtbarer Text einer Angabe, für den Vergleich.
     *
     * @param int|string $key Name der Angabe im Block; leer für HTML
     */
    public static function visible(int|string $key, string $value): string
    {
        if (isset(self::LITERAL_KEYS[$key])) {
            return trim(str_replace(["\r\n", "\r"], "\n", $value), "\n");
        }
        $text = html_entity_decode((string) preg_replace(['/<br\b[^<>]*>/i', self::TAG], [' ', ''], $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map(static fn (string $line): string => trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $line) ?? $line), preg_split('/\R/u', $text) ?: [$text]);

        return implode("\n", array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    /**
     * @param array<array-key, mixed> $block Block mit `type`, `data` und `tunes`
     * @param list<string> $hidden Schlüssel, die der Textvergleich überspringt
     * @return array{link: list<string>, address: list<string>, template: list<string>, formal: list<array{what: list<string>, at: string, near: string}>, hidden: list<string>, block: array<array-key, mixed>}
     */
    public static function of(array $block, array $hidden): array
    {
        $facts = ['link' => [], 'address' => [], 'template' => [], 'formal' => []];
        $data = EditorJsBlockIdentity::strip([$block])[0];
        $values = is_array($data['data'] ?? null) ? $data['data'] : [];
        // Der Text einer Tabelle sind ihre Zellen.
        $type = EditorJsContentNormalizer::blockType($block);
        $shown = $type === 'table' ? array_intersect_key($values, ['content' => 1]) : $values;
        $template = $type === ReusableBlockService::BLOCK_TYPE;
        self::collect($shown, $facts, array_flip($hidden), $template, true);
        self::collect(['tunes' => $data['tunes'] ?? null] + array_diff_key($values, $shown), $facts, array_flip($hidden), $template, false);

        return $facts + ['hidden' => $hidden, 'block' => $block];
    }

    /** Dasselbe für Text, der kein Editor.js-Dokument ist. @return array{link: list<string>, address: list<string>, template: list<string>, formal: list<array{what: list<string>, at: string, near: string}>, hidden: list<string>, block: array<array-key, mixed>} */
    public static function ofHtml(string $html): array
    {
        return self::of(['data' => ['html' => $html]], []);
    }

    /** Text aus HTML samt Linkzielen und Adressen in eigenen Zeilen, für Werte, die der Vergleich als reinen Text zeigt. */
    public static function readable(string $html): string
    {
        $facts = self::ofHtml($html);
        $lines = [self::visible('', $html)];
        foreach (['link', 'address'] as $kind) {
            foreach ($facts[$kind] as $address) {
                $lines[] = ContentDraftService::text('diff.' . $kind) . ' ' . $address;
            }
        }

        return implode("\n", array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    /**
     * Unterschiede als Zeilen, die im Vergleich hinter dem Text des Blocks stehen. Bei gleichem Text entgeht ihnen nichts: Unterscheiden
     * sich die Daten und passt keine genauere Zeile, steht da, dass sich Formatierung oder Einstellungen geändert haben.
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
        $unexplained = $sameText && $segments === [];
        // Ergänzt das Speichern an älteren Blöcken nur übliche Vorgaben, ist das keine Änderung.
        if ($before !== null && $after !== null && self::formalChange($before, $after, $unexplained) && self::formalChange(self::cleaned($before), self::cleaned($after), $unexplained)) {
            $segments[] = ['op' => 'eq', 'text' => "\n" . ContentDraftService::text($unexplained ? 'diff.formal' : 'diff.formal_block')];
        }

        return $segments;
    }

    /**
     * Unterscheiden sich Formatierung oder Einstellungen? Ein Punkt mehr in einer Liste verschiebt nur die Stelle der übrigen, ein
     * bearbeiteter ändert nur den Text daneben; erst beides zusammen heißt, dass eine Angabe jetzt woanders gilt.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param bool $any Jeder Unterschied der Daten zählt
     */
    private static function formalChange(array $before, array $after, bool $any): bool
    {
        if (array_column($before['formal'], 'what') !== array_column($after['formal'], 'what')) {
            return true;
        }
        foreach ($before['formal'] as $index => $entry) {
            $other = $after['formal'][$index];
            if ($entry['at'] !== $other['at'] && $entry['near'] !== $other['near']) {
                return true;
            }
        }

        return $any && self::content($before['block']) !== self::content($after['block']);
    }

    /**
     * Angaben, wie das Speichern den Block ablegt; Blöcke, deren Plugin fehlt, zählen, wie sie sind.
     *
     * @param array<string, mixed> $facts
     * @return array<string, mixed>
     */
    private static function cleaned(array $facts): array
    {
        $clean = json_decode((new EditorJsSanitizer())->sanitize((string) json_encode(['blocks' => [$facts['block']]])), true)['blocks'] ?? [];

        return count($clean) === 1 ? self::of($clean[0], $facts['hidden']) : $facts;
    }

    /**
     * Daten eines Blocks zum Vergleichen: ohne Kennungen, leere Angaben und Reihenfolge der Schlüssel.
     *
     * @param array<array-key, mixed> $block
     */
    private static function content(array $block): mixed
    {
        $normal = static function (mixed $value) use (&$normal): mixed {
            if (!is_array($value)) {
                return $value;
            }
            $value = array_map($normal, $value);
            if (!array_is_list($value)) {
                $value = array_filter($value, static fn (mixed $entry): bool => !in_array($entry, [null, '', false, []], true));
                ksort($value);
            }

            return $value;
        };

        return $normal(array_intersect_key(EditorJsBlockIdentity::strip([$block])[0], ['data' => 1, 'tunes' => 1]));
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
     * @param array<string, mixed> $facts
     * @param array<string, int> $hidden
     * @param bool $shown Der Textvergleich zeigt die übrigen Angaben
     * @param string $at Stelle im Block
     * @param string $near Text, zu dem eine Einstellung gehört
     */
    private static function collect(array $node, array &$facts, array $hidden, bool $template, bool $shown, string $at = '', string $near = '', int $depth = 0): void
    {
        if ($depth > self::MAX_DEPTH) {
            // Nie erreicht, solange JSON selbst eine Grenze hat; dann zählt der Rest als Ganzes.
            $facts['formal'][] = ['what' => [md5(serialize($node))], 'at' => $at, 'near' => $near];

            return;
        }
        $texts = array_filter(array_diff_key($node, $hidden), static fn (mixed $value): bool => is_string($value) && $value !== '');
        $near = $texts !== [] ? implode("\n", $texts) : $near;
        foreach ($node as $key => $value) {
            $here = $at . '/' . $key;
            if (is_array($value)) {
                self::collect($value, $facts, $hidden, $template || ($key === 'data' && EditorJsContentNormalizer::blockType($node) === ReusableBlockService::BLOCK_TYPE), $shown, $here, $near, $depth + 1);
                continue;
            }
            // Leere Angaben ergänzt der Editor beim Speichern selbst.
            if (in_array($value, [null, '', false], true)) {
                continue;
            }
            if ($template && $key === 'id') {
                $facts['template'][] = (string) ReusableBlockService::normalizeId($value);
            } elseif (is_string($key) && in_array($key, self::ADDRESS_KEYS, true)) {
                $facts['address'][] = (string) $value;
            } elseif (!$shown || $value === true || isset($hidden[$key])) {
                $facts['formal'][] = ['what' => [(string) $key, (string) $value], 'at' => $here, 'near' => $near];
            } elseif (is_string($value) && !isset(self::LITERAL_KEYS[$key])) {
                $nested = $value[0] === '{' ? json_decode($value, true) : null;
                is_array($nested) ? self::collect($nested, $facts, $hidden, false, true, $here, $near, $depth + 1) : self::markup($value, $facts, $here);
            }
        }
    }

    /** @param array<string, mixed> $facts */
    private static function markup(string $html, array &$facts, string $at): void
    {
        preg_match_all(self::TAG, $html, $tags, PREG_OFFSET_CAPTURE);
        $end = 0;
        $length = 0;
        foreach ($tags[0] as $index => [$tag, $offset]) {
            $length += strlen(self::visible('', substr($html, $end, $offset - $end)));
            $end = $offset + strlen($tag);
            if (preg_match('/^<br\b/i', $tag) === 1) {
                continue;
            }
            $what = (string) preg_replace_callback(self::URL_ATTRIBUTES, static function (array $match) use (&$facts): string {
                $facts[strtolower($match[1]) === 'href' ? 'link' : 'address'][] = html_entity_decode(implode('', array_slice($match, 2)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

                return ' ' . $match[1];
            }, $tag);
            // Ein schließendes Tag steht, wo der formatierte Text endet; darüber sagt das öffnende schon genug.
            $opens = $tag[1] !== '/';
            $next = $tags[0][$index + 1][1] ?? strlen($html);
            $facts['formal'][] = ['what' => [$what], 'at' => $opens ? $at . ':' . $length : '', 'near' => $opens ? self::visible('', substr($html, $end, $next - $end)) : ''];
        }
    }
}
