<?php
/**
 * Prüfkern für Barrierefreiheit (4.5.4, V50-13): wertet einen Inhalt so aus, wie die Website ihn zeigt.
 *
 * Editor, Bericht und SEO-Auswertung nutzen denselben Kern. Der Weg gleicht `EditorService::renderContent()`: Editor.js-Blöcke, HTML und
 * WordPress-Blöcke werden aufbereitet und je Block ausgegeben; geprüft wird die Ausgabe. Nur was dort nicht mehr zu sehen ist (Dateiname als
 * Unterschrift, fehlende Beschriftung eines Aufklappblocks), kommt aus den Blockdaten.
 *
 * Angemeldete Blöcke (`EditorJsBlockRegistry`) gehören Plugins und Bereichen mit eigenen Daten. Sie werden nicht ausgeführt, nur gezählt.
 * Blockvorlagen zählen nicht mit: Sie werden als eigener Inhalt geprüft. Der Kern ruft nichts aus dem Netz ab.
 *
 * @package CMSv2\Core\Services\Accessibility
 */

declare(strict_types=1);

namespace CMS\Services\Accessibility;

use CMS\Services\Content\HtmlNestingGuard;
use CMS\Services\EditorJs\EditorJsBlockRegistry;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\EditorJs\EditorJsHtmlSanitizer;
use CMS\Services\EditorJsRenderer;
use CMS\Services\ReusableBlocks\ReusableBlockService;

if (!defined('ABSPATH')) {
    exit;
}

final class AccessibilityChecker
{
    public const MAX_BYTES = 2_097_152;
    public const MAX_BLOCKS = 1000;
    public const MAX_FINDINGS = 200;
    public const MAX_SECONDS = 5.0;
    /** Längere Adressen als Linktext sind vorgelesen unverständlich. */
    public const RAW_URL_LENGTH = 40;
    public const EXCERPT_LENGTH = 190;

    private const MAX_NESTING = 12;
    private const MAX_HTML_DEPTH = 512;

    /** Überschriften, deren Ebene der Renderer fest vorgibt; der Autor kann sie nicht ändern. */
    private const FIXED_HEADINGS = '.editorjs-media-text__heading, .editorjs-pros-cons__title';
    private const DEFAULT_ACCORDION_TITLE = 'Accordion';
    private const DEFAULT_FRAME_TITLE = 'Eingebetteter Inhalt';

    /** Arten, die ein Bild ausgeben; alle übrigen nur, wenn `<img` in ihren Daten steht. */
    private const IMAGE_BLOCKS = ['image', 'imageGallery', 'carousel', 'mediaText', 'drawingTool'];

    /** Linktexte ohne Ziel, klein und ohne Satzzeichen am Rand. */
    private const GENERIC_LINKS = [
        'hier', 'hier klicken', 'klick hier', 'klicke hier', 'klicken sie hier', 'mehr', 'mehr dazu', 'mehr erfahren', 'mehr lesen', 'mehr infos', 'mehr informationen',
        'weiter', 'weiterlesen', 'details', 'link', 'zum link', 'siehe hier', 'dort', 'lesen', 'jetzt lesen', 'infos', 'website', 'webseite', 'zur website', 'zur webseite',
        'here', 'click here', 'more', 'read more', 'learn more', 'more info', 'more information', 'see more', 'continue', 'continue reading', 'this link', 'this page',
        'ici', 'cliquez ici', 'en savoir plus', 'lire la suite', 'plus', 'aquí', 'haz clic aquí', 'leer más', 'más', 'más información', 'qui', 'clicca qui', 'leggi di più', 'scopri di più',
    ];

    private string $locale = '';
    private string $field = '';
    /** Ebene der letzten Überschrift; 0 = unbekannt, dann gibt es keinen Sprung. */
    private int $level = 0;
    private bool $imagesOnly = false;
    private float $deadline = 0.0;
    private int $blocks = 0;
    private int $images = 0;
    private bool $truncated = false;
    /** @var list<Finding> */
    private array $findings = [];
    /** @var array<string, int> */
    private array $unchecked = [];
    /** @var array<string, int> gleiche Funde => Anzahl */
    private array $repeated = [];
    /** @var array<string, int> */
    private array $ids = [];

    /**
     * @param string $field logischer Name des Feldes, in allen Sprachen gleich (`content`); er geht in den Fingerabdruck ein
     * @param int $headingLevel Ebene der Überschrift über dem Inhalt: 1 unter dem Titel einer Seite, 0 = unbekannt
     */
    public function check(string $content, string $locale = 'de', string $field = 'content', int $headingLevel = 1): CheckResult
    {
        return $this->run($content, $locale, $field, $headingLevel, false);
    }

    /** Fertiges HTML, das die Website ohne Umweg über Blöcke ausgibt, etwa aus eigenen Feldern. Parameter wie bei check(). */
    public function checkHtml(string $html, string $locale = 'de', string $field = 'content', int $headingLevel = 0): CheckResult
    {
        return $this->run($html, $locale, $field, $headingLevel, false, true);
    }

    /**
     * Nur die Bilder eines Inhalts, für die SEO-Auswertung vieler Inhalte: Blöcke ohne Bild werden nicht ausgegeben.
     *
     * @return array{count: int, missing: int}
     */
    public function images(string $content): array
    {
        // Ohne Aufbereitung verwerfen, was sicher kein Bild enthält; „wp:image“ und „"image"“ stehen auch in den Blockdaten.
        if (stripos($content, '<img') === false && stripos($content, 'image') === false && stripos($content, 'mediaText') === false
            && stripos($content, 'media-text') === false && stripos($content, 'gallery') === false && stripos($content, 'carousel') === false
            && stripos($content, '\u003cimg') === false && stripos($content, '"file"') === false && stripos($content, '"url"') === false) {
            return ['count' => 0, 'missing' => 0];
        }
        $result = $this->run($content, 'de', 'content', 0, true);

        return ['count' => $result->images, 'missing' => $result->imagesWithoutAlt()];
    }

    private function run(string $content, string $locale, string $field, int $headingLevel, bool $imagesOnly, bool $isHtml = false): CheckResult
    {
        $content = trim($content);
        if ($content === '') {
            return new CheckResult();
        }
        if (strlen($content) > self::MAX_BYTES) {
            return new CheckResult([], ['' => 1], true);
        }
        $this->locale = $locale;
        $this->field = $field;
        $this->level = $headingLevel;
        $this->imagesOnly = $imagesOnly;
        $this->deadline = microtime(true) + self::MAX_SECONDS;
        $this->blocks = $this->images = 0;
        $this->truncated = false;
        $this->findings = $this->unchecked = $this->repeated = $this->ids = [];

        if ($isHtml) {
            $this->inspect($content, [], null);

            return new CheckResult($this->findings, [], $this->truncated, $this->images);
        }
        // Die Ausgabe ist nur zum Lesen da: Die aufrufende Seite braucht deshalb kein Stylesheet für Inhalte.
        EditorJsRenderer::withoutContentMark(function () use ($content): void {
            $decoded = json_decode($content, true);
            $isDocument = is_array($decoded) && isset($decoded['blocks']);
            if ($this->imagesOnly && $isDocument && is_array($decoded['blocks'])) {
                $decoded['blocks'] = self::blocksWithImages($decoded['blocks']);
            }
            $visible = $this->walk($this->normalized($isDocument ? $decoded : $content), null, 0);
            if (!$isDocument && !$visible) {
                $html = str_contains($content, '<') ? EditorJsHtmlSanitizer::sanitizeRawBlock($content) : htmlspecialchars($content, ENT_QUOTES, 'UTF-8');
                $this->inspect($html, [], null);
            }
        });

        return new CheckResult($this->findings, $this->unchecked, $this->truncated, $this->images);
    }

    /**
     * @param string|array<array-key, mixed> $content
     * @return list<array<string, mixed>>
     */
    private function normalized(string|array $content): array
    {
        $blocks = EditorJsContentNormalizer::normalize($content)['blocks'] ?? [];

        return is_array($blocks) ? array_values(array_filter($blocks, 'is_array')) : [];
    }

    /**
     * Blöcke einer Ebene; Spalten und Akkordeons werden bis zu den einzelnen Blöcken aufgelöst, damit jeder für sich zählt.
     *
     * @param list<array<string, mixed>> $blocks
     * @param array{int, string}|null $top Nummer und Kennung des Blocks auf der obersten Ebene
     * @return bool Zeigt die Website davon etwas an?
     */
    private function walk(array $blocks, ?array $top, int $depth): bool
    {
        $visible = false;
        $count = count($blocks);
        for ($index = 0; $index < $count; $index++) {
            $block = $blocks[$index];
            $type = EditorJsContentNormalizer::blockType($block);
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $place = $top ?? [$index, is_string($block['id'] ?? null) ? $block['id'] : ''];

            if ($this->blocks >= self::MAX_BLOCKS || $depth > self::MAX_NESTING || microtime(true) >= $this->deadline) {
                $this->truncated = true;
                $this->countUnchecked('');

                continue;
            }
            $this->blocks++;

            if (EditorJsBlockRegistry::has($type)) {
                if ($type !== ReusableBlockService::BLOCK_TYPE) {
                    $this->countUnchecked($type);
                }
                // Der Block kann Überschriften enthalten.
                $this->level = 0;
                $visible = true;
            } elseif ($type === 'columns') {
                foreach (is_array($data['cols'] ?? null) ? $data['cols'] : [] as $column) {
                    $visible = (is_array($column) && $this->walk($this->normalized($column), $place, $depth + 1)) || $visible;
                }
            } elseif ($type === 'accordion') {
                // Wie im Renderer: Die nächsten Blöcke bis zum nächsten Akkordeon stecken darin.
                $inner = [];
                $limit = max(1, (int) ($data['settings']['blockCount'] ?? 3));
                while (count($inner) < $limit && isset($blocks[$index + 1]) && ($blocks[$index + 1]['type'] ?? '') !== 'accordion') {
                    $inner[] = $blocks[++$index];
                }
                $visible = $this->accordion($data, $inner, $place, $depth) || $visible;
            } else {
                $visible = $this->leaf($block, $type, $data, $place) || $visible;
            }
        }

        return $visible;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $inner
     * @param array{int, string} $place
     */
    private function accordion(array $data, array $inner, array $place, int $depth): bool
    {
        if ($inner === []) {
            $own = is_array($data['content'] ?? null) ? $data['content'] : (is_array($data['blocks'] ?? null) ? ['blocks' => $data['blocks']] : null);
            $text = self::scalar($data['content'] ?? $data['text'] ?? $data['description'] ?? '');
            $inner = $own !== null ? $this->normalized($own) : ($text !== '' ? [['type' => 'paragraph', 'data' => ['text' => $text]]] : []);
        }
        $title = self::scalar($data['title'] ?? '');
        if ($title !== '' && $title !== self::DEFAULT_ACCORDION_TITLE) {
            $this->leaf([], 'paragraph', ['text' => $title], $place);
        }
        $visible = $this->walk($inner, $place, $depth + 1);
        $label = self::plain($title);
        if ($visible && ($label === '' || $label === self::DEFAULT_ACCORDION_TITLE)) {
            $this->report(AccessibilityRules::DETAILS_SUMMARY, 'accordion|' . $this->textOf($inner), $this->textOf($inner), $place);
        }

        return $visible;
    }

    /**
     * @param array<string, mixed> $block
     * @param array<string, mixed> $data
     * @param array{int, string} $place
     */
    private function leaf(array $block, string $type, array $data, array $place): bool
    {
        if ($this->imagesOnly && !in_array($type, self::IMAGE_BLOCKS, true) && !self::mentionsImage($data)) {
            return true;
        }
        try {
            $html = EditorJsRenderer::getInstance()->render(['blocks' => [['type' => $type, 'data' => $data] + $block]]);
        } catch (\Throwable) {
            // Die Website zeigt an dieser Stelle auch nichts Brauchbares; der Block gilt als nicht geprüft.
            $this->countUnchecked($type);

            return true;
        }
        if (trim($html) === '') {
            return false;
        }
        $this->inspect($html, $data, $place, $type);
        if ($type === 'details' && self::plain(self::scalar($data['summary'] ?? $data['title'] ?? '')) === '') {
            $text = self::plain(self::scalar($data['content'] ?? $data['text'] ?? $data['description'] ?? ''));
            $this->report(AccessibilityRules::DETAILS_SUMMARY, 'details|' . $text, $text, $place);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $data Blockdaten, aus denen die Ausgabe entstand
     * @param array{int, string}|null $place
     */
    private function inspect(string $html, array $data, ?array $place, string $type = ''): void
    {
        if (HtmlNestingGuard::exceeds($html, self::MAX_HTML_DEPTH)) {
            $html = HtmlNestingGuard::rebuild($html, self::MAX_HTML_DEPTH);
        }
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR, 'UTF-8');
        $selector = $this->imagesOnly ? 'img' : 'h1, h2, h3, h4, h5, h6, a[href], img, table, iframe, [data-cms-embed], .editorjs-embed--link-only, [id]';
        $filenameCaptions = null;
        $number = 0;
        foreach ($document->querySelectorAll($selector) as $element) {
            if (++$number % 100 === 0 && microtime(true) >= $this->deadline) {
                $this->truncated = true;
                $this->countUnchecked('');

                return;
            }
            if ($element->closest('[aria-hidden="true"], [hidden]') !== null) {
                continue;
            }
            $name = $element->localName;
            if ($name === 'img') {
                $filenameCaptions ??= self::filenameCaptions($data);
                $this->image($element, $data, $filenameCaptions, $place);
            }
            if ($this->imagesOnly) {
                continue;
            }
            if ($name === 'a') {
                $this->link($element, $place);
            } elseif ($name === 'table') {
                $this->table($element, $place);
            } elseif (preg_match('/^h[1-6]$/', $name) === 1) {
                $this->heading($element, (int) $name[1], $place);
            }
            if ($name === 'iframe' || $element->hasAttribute('data-cms-embed') || $element->classList->contains('editorjs-embed--link-only')) {
                $this->embed($element, $type === 'embed' ? self::plain(self::scalar($data['caption'] ?? '')) : '', $place);
            }
            $id = (string) $element->getAttribute('id');
            if ($id !== '') {
                $this->ids[$id] = ($this->ids[$id] ?? 0) + 1;
                if ($this->ids[$id] === 2) {
                    $this->report(AccessibilityRules::DUPLICATE_ID, $id, $id, $place);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, true> $filenameCaptions aus filenameCaptions()
     * @param array{int, string}|null $place
     */
    private function image(\Dom\Element $image, array $data, array $filenameCaptions, ?array $place): void
    {
        // Das Vorschaubild einer Einbettung steht neben der Schaltfläche und ist Schmuck.
        if ($image->classList->contains('editorjs-embed__poster') || in_array($image->getAttribute('role'), ['presentation', 'none'], true)) {
            return;
        }
        $this->images++;
        $source = (string) $image->getAttribute('src');
        $alt = self::squash((string) $image->getAttribute('alt'));
        $name = $alt !== '' ? $alt : self::squash((string) $image->getAttribute('aria-label'));
        if ($name !== '') {
            if (self::isFilename($name, $source)) {
                $this->report(AccessibilityRules::IMAGE_ALT_FILENAME, $source, $name, $place);
            }

            return;
        }
        $link = $image->closest('a[href]');
        if ($link !== null) {
            // Nennt der Link sein Ziel in Worten, ist ein Bild ohne Text darin richtig.
            if (self::name($link) === '') {
                $this->report(AccessibilityRules::IMAGE_LINK_ALT, $source, self::basename($source), $place);
            }

            return;
        }
        // Gleicht die Unterschrift dem Dateinamen, hat der Renderer sie als Alternativtext weggelassen. Beim Bildblock kann ein Zuschnitt gezeigt sein.
        $filename = isset($filenameCaptions[self::basename($source)])
            || (is_string($data['caption'] ?? null) && EditorJsRenderer::isGeneratedFilenameCaption($data['caption'], $source));
        $this->report($filename ? AccessibilityRules::IMAGE_ALT_FILENAME : AccessibilityRules::IMAGE_ALT_MISSING, $source, self::basename($source), $place);
    }

    /** @param array{int, string}|null $place */
    private function link(\Dom\Element $link, ?array $place): void
    {
        $name = self::name($link);
        $href = (string) $link->getAttribute('href');
        if ($name === '') {
            if ($link->querySelector('img') === null) {
                $this->report(AccessibilityRules::LINK_EMPTY, $href, $href, $place);
            }

            return;
        }
        $plain = trim((string) preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', mb_strtolower($name)));
        if (in_array($plain, self::GENERIC_LINKS, true)) {
            $this->report(AccessibilityRules::LINK_GENERIC, $plain . '|' . $href, $name, $place);
        } elseif (mb_strlen($name) > self::RAW_URL_LENGTH && self::isUrl($name) && $link->closest('.editorjs-embed') === null) {
            $this->report(AccessibilityRules::LINK_RAW_URL, $href, $name, $place);
        }
    }

    /** @param array{int, string}|null $place */
    private function heading(\Dom\Element $heading, int $level, ?array $place): void
    {
        $name = self::name($heading);
        if ($name === '') {
            $this->report(AccessibilityRules::HEADING_EMPTY, 'h' . $level, '<h' . $level . '>', $place);

            return;
        }
        if ($heading->matches(self::FIXED_HEADINGS)) {
            return;
        }
        if ($level === 1) {
            $this->report(AccessibilityRules::HEADING_H1, $name, $name, $place);
        } elseif ($this->level > 0 && $level > $this->level + 1) {
            $this->report(AccessibilityRules::HEADING_SKIP, 'h' . $level . '|' . $name, 'H' . $this->level . ' → H' . $level . ': ' . $name, $place);
        }
        $this->level = $level;
    }

    /** @param array{int, string}|null $place */
    private function table(\Dom\Element $table, ?array $place): void
    {
        if (in_array($table->getAttribute('role'), ['presentation', 'none'], true)) {
            return;
        }
        $cells = [];
        foreach ($table->querySelectorAll('th, td') as $cell) {
            if ($cell->closest('table') !== $table) {
                continue;
            }
            if ($cell->localName === 'th') {
                return;
            }
            if (count($cells) < 20) {
                $cells[] = self::squash((string) $cell->textContent);
            }
        }
        if ($cells !== []) {
            $text = implode(' | ', $cells);
            $this->report(AccessibilityRules::TABLE_NO_HEADER, $text, $text, $place);
        }
    }

    /**
     * @param string $caption Unterschrift aus den Blockdaten
     * @param array{int, string}|null $place
     */
    private function embed(\Dom\Element $element, string $caption, ?array $place): void
    {
        $root = $element->closest('.editorjs-embed') ?? $element->closest('figure') ?? $element;
        // Im HTML-Block steht die Einbettung oft in einer eigenen <figure> mit Unterschrift.
        $shown = self::squash((string) ($root->querySelector('figcaption') ?? $root->closest('figure:has(figcaption)')?->querySelector('figcaption'))?->textContent);
        if ($shown === '' && $root->classList->contains('editorjs-embed--link-only')) {
            $shown = self::squash((string) $root->querySelector('p')?->textContent);
        }
        $title = self::squash((string) ($element->getAttribute('data-cms-embed-title') ?? $element->getAttribute('title')));
        if ($caption !== '' || $shown !== '' || ($title !== '' && $title !== self::DEFAULT_FRAME_TITLE && !self::isUrl($title))) {
            return;
        }
        $source = (string) ($element->getAttribute('data-cms-embed-src') ?? $element->getAttribute('src') ?? $root->querySelector('a[href]')?->getAttribute('href'));
        $this->report(AccessibilityRules::EMBED_NO_CAPTION, $source, $source, $place);
    }

    /**
     * Fund vermerken. Der Fingerabdruck nennt Regel, Sprache, Feld, Merkmal und die laufende Nummer gleicher Funde, aber keine Position.
     *
     * @param array{int, string}|null $place
     */
    private function report(string $rule, string $feature, string $excerpt, ?array $place): void
    {
        if ($this->imagesOnly && !in_array($rule, AccessibilityRules::IMAGE_RULES, true)) {
            return;
        }
        if (count($this->findings) >= self::MAX_FINDINGS) {
            $this->truncated = true;

            return;
        }
        $key = implode("\n", [$rule, $this->locale, $this->field, self::squash($feature)]);
        $number = $this->repeated[sha1($key)] = ($this->repeated[sha1($key)] ?? 0) + 1;
        $excerpt = self::squash($excerpt);
        $this->findings[] = new Finding(
            $rule,
            $this->locale,
            $this->field,
            sha1($key . "\n" . $number),
            $place[0] ?? null,
            $place[1] ?? '',
            mb_strlen($excerpt) > self::EXCERPT_LENGTH ? mb_substr($excerpt, 0, self::EXCERPT_LENGTH - 1) . '…' : $excerpt
        );
    }

    private function countUnchecked(string $type): void
    {
        $this->unchecked[$type] = ($this->unchecked[$type] ?? 0) + 1;
    }

    /** @param list<array<string, mixed>> $blocks */
    private function textOf(array $blocks): string
    {
        $text = '';
        array_walk_recursive($blocks, static function (mixed $value, int|string $key) use (&$text): void {
            if (is_string($value) && !in_array($key, ['id', 'type', 'url'], true) && strlen($text) < 1000) {
                $text .= ' ' . self::plain($value);
            }
        });

        return mb_substr(self::squash($text), 0, 200);
    }

    /** Name, den ein Vorleseprogramm nennt: Beschriftung, sichtbarer Text samt Alternativtexten, sonst `title`. */
    private static function name(\Dom\Element $element): string
    {
        $label = self::squash((string) $element->getAttribute('aria-label'));
        if ($label !== '') {
            return $label;
        }
        $text = '';
        $collect = static function (\Dom\Node $node) use (&$collect, &$text): void {
            foreach ($node->childNodes as $child) {
                if ($child instanceof \Dom\Text) {
                    $text .= $child->data;
                } elseif ($child instanceof \Dom\Element && $child->getAttribute('aria-hidden') !== 'true') {
                    $own = self::squash((string) ($child->getAttribute('aria-label') ?? ($child->localName === 'img' ? $child->getAttribute('alt') : '')));
                    if ($own !== '' || $child->localName === 'br') {
                        $text .= ' ' . $own . ' ';
                    } else {
                        $collect($child);
                    }
                }
            }
        };
        $collect($element);
        $text = self::squash($text);

        return $text !== '' ? $text : self::squash((string) $element->getAttribute('title'));
    }

    private static function isFilename(string $text, string $source): bool
    {
        // „Sommerfest 2026“ zu sommerfest-2026.jpg beschreibt das Bild; „IMG_2041“ nicht.
        return preg_match('/^\S+\.(?:jpe?g|png|gif|webp|avif|svg|bmp|tiff?|heic)$/i', $text) === 1
            || (preg_match('/^\S*[\d_]\S*$/', $text) === 1 && EditorJsRenderer::isGeneratedFilenameCaption($text, $source));
    }

    /**
     * Dateinamen der Bilder eines Blocks, deren Unterschrift nur den Dateinamen wiederholt. Ein Durchgang für alle Bilder, damit große Galerien
     * schnell bleiben.
     *
     * @param array<array-key, mixed> $data
     * @return array<string, true>
     */
    private static function filenameCaptions(array $data): array
    {
        $names = [];
        $url = $data['file']['url'] ?? $data['url'] ?? $data['src'] ?? null;
        if (is_string($url) && is_string($data['caption'] ?? null) && EditorJsRenderer::isGeneratedFilenameCaption($data['caption'], $url)) {
            $names[self::basename($url)] = true;
        }
        foreach ($data as $value) {
            if (is_array($value)) {
                $names += self::filenameCaptions($value);
            }
        }

        return $names;
    }

    private static function isUrl(string $text): bool
    {
        return preg_match('~^(?:https?://|www\.)\S+$~i', $text) === 1;
    }

    private static function basename(string $url): string
    {
        if (str_starts_with($url, 'data:')) {
            return 'data:';
        }

        return rawurldecode(basename((string) (parse_url($url, PHP_URL_PATH) ?: $url)));
    }

    /**
     * Blöcke ohne Bild schon vor dem Aufbereiten weglassen, das kostet die meiste Zeit. Ein Akkordeon mit eigenem Inhalt zeigt ihn nur, wenn
     * kein Block folgt; dann bleibt die Liste, wie sie ist.
     *
     * @param array<array-key, mixed> $blocks
     * @return array<array-key, mixed>
     */
    private static function blocksWithImages(array $blocks): array
    {
        $kept = [];
        foreach ($blocks as $block) {
            $data = is_array($block) && is_array($block['data'] ?? null) ? $block['data'] : [];
            $type = is_array($block) ? EditorJsContentNormalizer::blockType($block) : 'paragraph';
            if ($type === 'accordion' && (isset($data['content']) || isset($data['blocks']))) {
                return $blocks;
            }
            if ($type === '' || $type === 'columns' || in_array($type, self::IMAGE_BLOCKS, true) || self::mentionsImage($data)) {
                $kept[] = $block;
            }
        }

        return $kept;
    }

    /** @param array<array-key, mixed> $data */
    private static function mentionsImage(array $data): bool
    {
        $found = false;
        array_walk_recursive($data, static function (mixed $value) use (&$found): void {
            $found = $found || (is_string($value) && stripos($value, '<img') !== false);
        });

        return $found;
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function plain(string $html): string
    {
        return self::squash(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Leerraum zusammenziehen; geschützte und unsichtbare Zeichen sind kein Text. */
    private static function squash(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');

        return trim((string) preg_replace('/[\s\x{00A0}\x{200B}\x{2060}\x{FEFF}]+/u', ' ', $text));
    }
}
