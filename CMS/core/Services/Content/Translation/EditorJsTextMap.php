<?php
/**
 * Übersetzbare Texte in Editor.js-Blöcken (4.4.0, V44-11.4). Programmcode, Adressen, Bilder und Einstellungen bleiben außen vor.
 */
declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\Hooks;

if (!defined('ABSPATH')) {
    exit;
}

final class EditorJsTextMap
{
    /** Blocktyp => Felder; `*` steht für jedes Element einer Liste, `=` am Ende für reinen Text ohne HTML. */
    private const array FIELDS = [
        'paragraph' => ['text'],
        'header' => ['text'],
        'quote' => ['text', 'caption'],
        'warning' => ['title', 'message'],
        'callout' => ['title', 'message'],
        'alert' => ['message'],
        'button' => ['text'],
        'image' => ['caption', 'alt='],
        'attaches' => ['title'],
        'linkTool' => ['meta.title=', 'meta.description='],
        'embed' => ['caption'],
        'imageGallery' => ['images.*.caption'],
        'mediaText' => ['heading=', 'alt=', 'text'],
        'checklist' => ['items.*.text'],
        'table' => ['content.*.*'],
        'raw' => ['html'],
        'terminal' => ['title'],
        'codeTabs' => ['title'],
        'mermaid' => ['title', 'caption'],
        'apiEndpoint' => ['summary'],
        'changelog' => ['title', 'items.*='],
        'prosCons' => ['title', 'prosTitle', 'consTitle', 'pros.*', 'cons.*'],
        'details' => ['summary', 'content'],
        'carousel' => ['*.caption', '*.alt='],
        'accordion' => ['title'],
        'video' => ['title=', 'caption'],
        'timeline' => ['title=', 'items.*.label=', 'items.*.title=', 'items.*.text'],
    ];

    /**
     * Ersetzt jeden Text durch das Ergebnis von `$callback`.
     *
     * @param array<mixed> $document Editor.js-Dokument mit `blocks`
     * @param callable(string, bool): string $callback Text, enthält HTML
     * @return array<mixed>
     */
    public static function map(array $document, callable $callback): array
    {
        $fields = Hooks::applyFilters('cms_translation_block_fields', self::FIELDS);
        $fields = is_array($fields) ? $fields : self::FIELDS;
        foreach (is_array($document['blocks'] ?? null) ? $document['blocks'] : [] as $index => $block) {
            if (!is_array($block) || !is_array($block['data'] ?? null)) {
                continue;
            }
            $type = (string) ($block['type'] ?? '');
            if ($type === 'list') {
                $block['data']['items'] = self::listItems(is_array($block['data']['items'] ?? null) ? $block['data']['items'] : [], $callback);
            } elseif ($type === 'columns') {
                foreach (is_array($block['data']['cols'] ?? null) ? $block['data']['cols'] : [] as $column => $value) {
                    if (is_array($value)) {
                        $block['data']['cols'][$column] = self::map($value, $callback);
                    }
                }
            }
            foreach (is_array($fields[$type] ?? null) ? $fields[$type] : [] as $path) {
                $html = !str_ends_with((string) $path, '=');
                $block['data'] = self::apply($block['data'], explode('.', rtrim((string) $path, '=')), $html, $callback);
            }
            $document['blocks'][$index] = $block;
        }

        return $document;
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $path
     * @return array<mixed>
     */
    private static function apply(array $data, array $path, bool $html, callable $callback): array
    {
        $key = array_shift($path);
        foreach ($key === '*' ? array_keys($data) : [$key] as $name) {
            $value = $data[$name] ?? null;
            if ($path !== [] && is_array($value)) {
                $data[$name] = self::apply($value, $path, $html, $callback);
            } elseif ($path === [] && is_string($value) && trim($value) !== '') {
                $data[$name] = $callback($value, $html);
            }
        }

        return $data;
    }

    /**
     * @param array<mixed> $items
     * @return array<mixed>
     */
    private static function listItems(array $items, callable $callback): array
    {
        foreach ($items as $index => $item) {
            if (is_string($item)) {
                $items[$index] = trim($item) !== '' ? $callback($item, true) : $item;
            } elseif (is_array($item)) {
                $key = array_key_exists('content', $item) ? 'content' : 'text';
                if (is_string($item[$key] ?? null) && trim($item[$key]) !== '') {
                    $item[$key] = $callback($item[$key], true);
                }
                if (is_array($item['items'] ?? null)) {
                    $item['items'] = self::listItems($item['items'], $callback);
                }
                $items[$index] = $item;
            }
        }

        return $items;
    }
}
