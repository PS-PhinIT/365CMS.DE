<?php
declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\Json;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\EditorJsService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Übersetzbare Texte eines Inhalts als flache Liste (4.4.2): Titel, Kurztext, Texte der Blöcke und zusätzliche Angaben.
 *
 * Übersetzungsdienst und XLIFF-Austausch lesen die Texte hier und setzen die Übersetzungen hier wieder ein.
 */
final class ContentTexts
{
    /**
     * @param array<array-key, array{0: string, 1: bool}> $texts `title`, `excerpt`, fortlaufende Nummer je Blocktext, `meta.<Feld>` => [Text, enthält HTML]
     * @param array<mixed> $document
     */
    private function __construct(public readonly array $texts, private readonly array $document)
    {
    }

    /** @param array<string, mixed> $source title, excerpt, content (Editor.js-JSON oder HTML), source_meta */
    public static function fromSource(array $source): self
    {
        $content = trim((string) ($source['content'] ?? ''));
        $document = $content !== '' ? Json::decodeArray($content, []) : [];
        if ($content !== '' && !is_array($document['blocks'] ?? null)) {
            $document = EditorJsContentNormalizer::normalize($content);
        }
        $texts = ['title' => [(string) ($source['title'] ?? ''), false], 'excerpt' => [(string) ($source['excerpt'] ?? ''), false]];
        EditorJsTextMap::map($document, static function (string $text, bool $html) use (&$texts): string {
            $texts[] = [$text, $html];

            return $text;
        });
        // Zusätzliche Angaben nur, soweit sie im Deutschen ausgefüllt sind.
        foreach (is_array($source['source_meta'] ?? null) ? $source['source_meta'] : [] as $field => $value) {
            if (is_string($value) && trim($value) !== '') {
                $texts['meta.' . $field] = [$value, false];
            }
        }

        return new self($texts, $document);
    }

    /**
     * Übersetzungen einsetzen; fehlende Schlüssel behalten den Text der Quelle.
     *
     * @param array<array-key, string> $translated
     * @return array{title: string, excerpt: string, content: string, meta?: array<string, string>}
     */
    public function build(array $translated): array
    {
        $next = 0;
        $document = EditorJsTextMap::map($this->document, static function (string $text) use (&$next, $translated): string {
            return $translated[$next++] ?? $text;
        });
        $json = !empty($document['blocks']) ? (string) json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
        if ($json !== '') {
            $json = TranslationEditorService::withoutBlockIds(isset($document['sections']) ? FeatureTranslation::clean($json) : EditorJsService::getInstance()->sanitize($json));
        }
        $meta = [];
        foreach ($this->texts as $key => [$text]) {
            if (is_string($key) && str_starts_with($key, 'meta.')) {
                $meta[substr($key, 5)] = $translated[$key] ?? $text;
            }
        }

        return [
            'title' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $translated['title'] ?? $this->texts['title'][0])), 0, 255),
            'excerpt' => $translated['excerpt'] ?? $this->texts['excerpt'][0],
            'content' => $json,
        ] + ($meta !== [] ? ['meta' => $meta] : []);
    }

    /**
     * Texte einer vorhandenen Fassung den Texten dieser Quelle zuordnen. Blocktexte nur bei gleicher Folge der Blöcke.
     *
     * @return array<array-key, string>
     */
    public function pair(self $translation): array
    {
        $same = $this->sameStructure($translation);
        $pairs = [];
        foreach (array_keys($this->texts) as $key) {
            $text = is_string($key) || $same ? (string) ($translation->texts[$key][0] ?? '') : '';
            if (trim($text) !== '') {
                $pairs[$key] = $text;
            }
        }

        return $pairs;
    }

    /** Gleiche Folge der Blöcke mit gleich vielen Texten? */
    public function sameStructure(self $other): bool
    {
        $types = static fn (self $texts): array => array_map(static fn (mixed $block): string => is_array($block) ? (string) ($block['type'] ?? '') : '', array_values(is_array($texts->document['blocks'] ?? null) ? $texts->document['blocks'] : []));
        $blocks = static fn (self $texts): array => array_column(array_filter($texts->texts, 'is_int', ARRAY_FILTER_USE_KEY), 1);

        return $types($this) === $types($other) && $blocks($this) === $blocks($other);
    }

    /** Enthält der Text Wörter? Zahlen und Zeichen brauchen keine Übersetzung. */
    public static function hasWords(string $text): bool
    {
        return preg_match('/\p{L}{2}/u', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === 1;
    }
}
