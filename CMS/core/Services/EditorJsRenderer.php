<?php
/**
 * Editor.js Renderer
 *
 * Rendert Editor.js JSON-Daten in sauberes HTML für das Frontend.
 * Unterstützt Standard-Tools sowie zusätzliche 365CMS-Plugins.
 *
 * @package CMSv2\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Services\Content\LinkRelPolicy;
use CMS\Services\EditorJs\EditorDefaults;
use CMS\Services\EditorJs\EditorJsBlockRegistry;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\EditorJs\EditorJsHtmlSanitizer;
use CMS\Services\EditorJs\EmbedConsent;
use CMS\Services\ReusableBlocks\ReusableBlockService;

if (!defined('ABSPATH')) {
    exit;
}

final class EditorJsRenderer
{
    private static ?self $instance = null;
    private ?bool $lazyLoadingEnabled = null;
    private ?int $eagerImageCount = null;
    private int $renderDepth = 0;
    private int $renderedImageCount = 0;

    /** Zählt Tabellen je Seite, damit mehrere Tabellenbereiche unterscheidbare Namen tragen (AP-14). */
    private int $renderedTableCount = 0;
    /**
     * Release-Prüfung 4.1.0 (PERF, cwv:7): Bildmaße lokaler Uploads je Request gemerkt (Pfad => [Breite, Höhe] oder null).
     *
     * @var array<string, array{0:int,1:int}|null>
     */
    private static array $imageDimensionCache = [];

    /**
     * Audit 4.3.6 (PERF-25): Wurde in dieser Anfrage Inhalt gerendert? Steuert, ob `editorjs-content.css` im `<head>` (oder,
     * wenn der Inhalt erst danach entsteht, am Seitenende) eingebunden wird. Seiten nur mit Karten (Startseite, Blogliste,
     * Archive) laden die 47 KB nicht mehr render-blockierend.
     */
    private static bool $contentRendered = false;

    /** Attribute, die der Renderer an die ersten `perf_lazy_loading_eager_images` Inhaltsbilder hängt (PERF-23). */
    public const EAGER_IMAGE_ATTRIBUTES = ' loading="eager" fetchpriority="high" decoding="async"';

    /** Zusatzangaben eines Bildblocks mit einem Zuschnitt (`croppedImage`), den die Website anstelle der Bilddatei zeigt; der erste gilt. */
    public const CROP_TUNES = ['Cropper', 'CropperTune'];

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /** Merkt, dass Editor.js- bzw. Editor-Inhalt gerendert wurde (auch von `EditorService` für HTML-Altinhalte). */
    public static function markContentRendered(): void
    {
        self::$contentRendered = true;
    }

    public static function hasRenderedContent(): bool
    {
        return self::$contentRendered;
    }

    /**
     * Führt `$callback` aus, ohne dass dabei gerenderter Inhalt als Editor-Inhalt der Seite zählt. Für Aufrufer, die nur Text aus
     * dem gerenderten HTML ziehen (Auszüge auf Karten, Meta-Beschreibungen): Sonst bänden Startseite, Blogliste und Archive
     * `editorjs-content.css` am Seitenende ein, obwohl kein Editor-Markup ausgegeben wird (PERF-25).
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withoutContentMark(callable $callback): mixed
    {
        $before = self::$contentRendered;
        try {
            return $callback();
        } finally {
            self::$contentRendered = $before;
        }
    }

    /**
     * Audit 4.3.6 (PERF-23): Gibt das Theme über dem Inhalt schon ein Bild mit hoher Priorität aus (Hero bzw. Beitragsbild),
     * konkurrierten die „eager“ geladenen ersten Inhaltsbilder mit ihm um die Bandbreite (mobil LCP 7,9 statt 4,3 s). Das Theme
     * reicht den gerenderten Inhalt dann hierdurch: Die Inhaltsbilder laden lazy und ohne `fetchpriority`. Betrifft nur die
     * Attribute, die der Renderer selbst setzt (`EAGER_IMAGE_ATTRIBUTES`).
     */
    public static function withoutEagerImages(string $html): string
    {
        if ($html === '' || !str_contains($html, 'fetchpriority="high"')) {
            return $html;
        }

        return str_replace(ltrim(self::EAGER_IMAGE_ATTRIBUTES), 'loading="lazy" decoding="async"', $html);
    }

    private function __construct()
    {
    }

    /**
     * Editor.js JSON rendern.
     *
     * @param string|array<string,mixed> $data
     */
    public function render(string|array $data): string
    {
        $isRootRender = $this->renderDepth === 0;
        if ($isRootRender) {
            $this->renderedImageCount = 0;
            $this->renderedTableCount = 0;
        }

        $this->renderDepth++;
        self::$contentRendered = true;

        $data = is_string($data) ? EditorJsContentNormalizer::normalize($data) : EditorJsContentNormalizer::normalize($data);

        if (!isset($data['blocks']) || !is_array($data['blocks'])) {
            $this->renderDepth = max(0, $this->renderDepth - 1);
            return '';
        }

        // Vorlagen gemeinsam laden statt je Block einzeln (4.5.0).
        $templates = $isRootRender ? ReusableBlockService::extractBlockIds($data) : [];
        if ($templates !== []) {
            ReusableBlockService::getInstance()->preload($templates);
        }

        try {
            return $this->renderBlocks($data['blocks']);
        } finally {
            $this->renderDepth = max(0, $this->renderDepth - 1);
            if ($templates !== []) {
                ReusableBlockService::getInstance()->forgetPreloaded();
            }
        }
    }

    /**
     * @param array<int, array<string,mixed>> $blocks
     */
    private function renderBlocks(array $blocks): string
    {
        // Eingestellter Abstand (4.5.0) auf jeder Ebene, auch in Vorlagen, Spalten und Akkordeons; '' lässt die Ausgabe unverändert.
        $gap = EditorDefaults::blockGap();
        $gapClass = $gap === '' ? '' : 'cms-block-gap--' . $gap;
        $html = '';
        $count = count($blocks);

        for ($index = 0; $index < $count; $index++) {
            $block = $blocks[$index] ?? null;
            if (!is_array($block)) {
                continue;
            }

            $type = (string)($block['type'] ?? '');
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];

            if ($type === 'accordion') {
                $nestedBlocks = [];
                $blockCount = max(1, (int)($data['settings']['blockCount'] ?? 3));

                for ($offset = 1; $offset <= $blockCount; $offset++) {
                    $nextBlock = $blocks[$index + $offset] ?? null;
                    if (!is_array($nextBlock) || (string)($nextBlock['type'] ?? '') === 'accordion') {
                        break;
                    }
                    $nestedBlocks[] = $nextBlock;
                }
                try {
                    $html .= self::addRootClasses($this->renderAccordion($data, $nestedBlocks), $gapClass);
                } catch (\Throwable) {
                    $html .= $this->renderUnknownBlockFallback($data);
                }
                $index += count($nestedBlocks);
                continue;
            }

            try {
                $html .= self::addRootClasses($this->renderBlock($block), $gapClass);
            } catch (\Throwable) {
                $html .= $this->renderUnknownBlockFallback($data);
            }
        }

        return $html;
    }

    /**
     * @param array<string,mixed> $block
     */
    private function renderBlock(array $block): string
    {
        $type = $this->normalizeBlockType((string)($block['type'] ?? ''));
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $tunes = is_array($block['tunes'] ?? null) ? $block['tunes'] : [];
        $data = $this->applyVisualTuneData($data, $tunes);
        $html = '';

        if ((string)($block['type'] ?? '') === 'checklist') {
            $data['style'] = 'checklist';
        }

        $html = match ($type) {
            'paragraph' => $this->renderParagraph($data),
            'header' => $this->renderHeader($data),
            'list' => $this->renderList($data),
            'checklist' => $this->renderChecklist($data),
            'quote' => $this->renderQuote($data),
            'warning' => $this->renderWarning($data),
            'alert' => $this->renderAlert($data),
            'code' => $this->renderCode($data),
            'raw' => $this->renderRaw($data),
            'table' => $this->renderTable($data),
            'image' => $this->renderImage($data, $tunes),
            'attaches' => $this->renderAttaches($data),
            'linkTool' => $this->renderLinkTool($data),
            'delimiter' => $this->renderDelimiter($data),
            'spacer' => $this->renderSpacer($data),
            'embed' => $this->renderEmbed($data),
            'imageGallery' => $this->renderImageGallery($data),
            'carousel' => $this->renderCarousel($data),
            'columns' => $this->renderColumns($data),
            'drawingTool' => $this->renderDrawingTool($data),
            'mediaText' => $this->renderMediaText($data),
            'button' => $this->renderButton($data),
            'callout' => $this->renderCallout($data),
            'terminal' => $this->renderTerminal($data),
            'codeTabs' => $this->renderCodeTabs($data),
            'mermaid' => $this->renderMermaid($data),
            'apiEndpoint' => $this->renderApiEndpoint($data),
            'changelog' => $this->renderChangelog($data),
            'prosCons' => $this->renderProsCons($data),
            'details' => $this->renderDetails($data),
            default => EditorJsBlockRegistry::has($type)
                ? EditorJsBlockRegistry::render($type, $data, $tunes)
                : $this->renderUnknownBlockFallback($data),
        };

        return $this->applyBlockTuneAttributes($html, $tunes);
    }

    private function normalizeBlockType(string $type): string
    {
        return match ($type) {
            'checklist' => 'list',
            'link' => 'linkTool',
            'gallery', 'image_gallery', 'image-gallery' => 'imageGallery',
            'space' => 'spacer',
            'media-text', 'media_text', 'mediatext', 'core/media-text', 'wp:media-text' => 'mediaText',
            'core/image', 'wp:image' => 'image',
            'core/paragraph', 'wp:paragraph' => 'paragraph',
            'core/heading', 'wp:heading' => 'header',
            'core/list', 'wp:list' => 'list',
            'core/quote', 'wp:quote' => 'quote',
            'core/html', 'wp:html' => 'raw',
            'core/separator', 'wp:separator' => 'delimiter',
            default => $type,
        };
    }

    /**
     * @param array<string,mixed> $tunes
     */
    private function applyBlockTuneAttributes(string $html, array $tunes): string
    {
        if ($html === '' || $tunes === []) {
            return $html;
        }

        $attributes = [];
        $classes = [];
        $anchor = $this->sanitizeAnchorTune($tunes['anchor'] ?? null);
        $textVariant = $this->sanitizeTextVariantTune($tunes['textVariant'] ?? null);
        $indentLevel = $this->sanitizeIndentLevel($tunes['indentTune'] ?? null);

        if ($anchor !== '') {
            $attributes[] = 'id="' . htmlspecialchars($anchor, ENT_QUOTES, 'UTF-8') . '"';
            $attributes[] = 'data-editorjs-anchor="' . htmlspecialchars($anchor, ENT_QUOTES, 'UTF-8') . '"';
        }

        if ($textVariant !== '') {
            $classes[] = 'editorjs-text-variant';
            $classes[] = 'editorjs-text-variant--' . $textVariant;
            $attributes[] = 'data-editorjs-text-variant="' . htmlspecialchars($textVariant, ENT_QUOTES, 'UTF-8') . '"';
        }

        if ($indentLevel > 0) {
            $classes[] = 'editorjs-indent';
            $classes[] = 'editorjs-indent--' . $indentLevel;
            $attributes[] = 'data-editorjs-indent="' . $indentLevel . '"';
            // Einzug über .editorjs-indent--N in editorjs-content.css (CSP: keine style-Attribute).
        }

        if ($attributes === [] && $classes === []) {
            return $html;
        }

        if ($attributes !== []) {
            $html = (string) preg_replace('/^<([a-z][a-z0-9:-]*)(\s[^>]*)?>/i', '<$1$2 ' . implode(' ', $attributes) . '>', $html, 1);
        }

        return self::addRootClasses($html, implode(' ', $classes));
    }

    /** Ergänzt Klassen am ersten Element eines Blocks; ohne Klassen oder ohne führendes Element unverändert. */
    private static function addRootClasses(string $html, string $classes): string
    {
        if ($classes === '' || $html === '') {
            return $html;
        }
        $classValue = htmlspecialchars($classes, ENT_QUOTES, 'UTF-8');
        if (preg_match('/^<[^>]+\sclass="[^"]*"/i', $html) === 1) {
            return (string) preg_replace('/^(<[^>]+\sclass=")([^"]*)(")/i', '$1$2 ' . $classValue . '$3', $html, 1);
        }

        return (string) preg_replace('/^<([a-z][a-z0-9:-]*)(\s[^>]*)?>/i', '<$1$2 class="' . $classValue . '">', $html, 1);
    }

    private function sanitizeAnchorTune(mixed $value): string
    {
        $anchor = strtolower(trim((string) $value));
        $anchor = (string) preg_replace('/\s+/', '-', $anchor);
        $anchor = (string) preg_replace('/[^a-z0-9_-]/', '', $anchor);
        $anchor = trim($anchor, '-_');

        return substr($anchor, 0, 80);
    }

    private function sanitizeTextVariantTune(mixed $value): string
    {
        $variant = (string) $value;

        return in_array($variant, ['call-out', 'citation', 'details'], true) ? $variant : '';
    }

    private function sanitizeIndentLevel(mixed $value): int
    {
        if (!is_array($value)) {
            return 0;
        }

        return max(0, min(8, (int) ($value['indentLevel'] ?? 0)));
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $tunes
     * @return array<string,mixed>
     */
    private function applyVisualTuneData(array $data, array $tunes): array
    {
        $visualTune = $this->extractVisualTuneData($tunes);

        if (!isset($data['spacing']) && isset($visualTune['spacing'])) {
            $data['spacing'] = $visualTune['spacing'];
        }
        if (!isset($data['alignment']) && isset($visualTune['alignment'])) {
            $data['alignment'] = $visualTune['alignment'];
        }

        return $data;
    }

    /**
     * @param array<string,mixed> $tunes
     * @return array{spacing?:string,alignment?:string}
     */
    private function extractVisualTuneData(array $tunes): array
    {
        $sources = [];
        foreach (['cmsVisual', 'cmsSpacing', 'spacing', 'spacingTune', 'alignmentTune'] as $key) {
            if (isset($tunes[$key]) && is_array($tunes[$key])) {
                $sources[] = $tunes[$key];
            }
        }

        $visual = [];
        foreach ($sources as $source) {
            $spacing = (string)($source['spacing'] ?? $source['space'] ?? '');
            if ($spacing !== '' && in_array($spacing, ['compact', 'normal', 'relaxed', 'loose'], true)) {
                $visual['spacing'] = $spacing;
            }

            $alignment = (string)($source['alignment'] ?? $source['align'] ?? '');
            if ($alignment !== '' && in_array($alignment, ['left', 'center', 'right', 'justify'], true)) {
                $visual['alignment'] = $alignment;
            }
        }

        return $visual;
    }

    /** @param array<string,mixed> $data */
    private function renderUnknownBlockFallback(array $data): string
    {
        $text = $this->sanitizeInline((string)($data['text'] ?? $data['content'] ?? $data['html'] ?? $data['caption'] ?? ''));

        return $text !== '' ? '<div class="editorjs-block editorjs-unknown"><p>' . $text . '</p></div>' : '';
    }

    /** @param array<string,mixed> $data */
    private function renderParagraph(array $data): string
    {
        $rawText = (string)($data['text'] ?? '');
        $text = $this->sanitizeInline($rawText);
        $attributes = $this->buildTextBlockAttributes($data, 'editorjs-paragraph');

        if ($text === '') {
            return array_key_exists('text', $data)
                ? '<div' . $attributes . '><p><br></p></div>'
                : '';
        }

        return '<div' . $attributes . '><p>' . $text . '</p></div>';
    }

    /** @param array<string,mixed> $data */
    private function renderHeader(array $data): string
    {
        $text = $this->sanitizeInline((string)($data['text'] ?? ''));
        $level = max(1, min(6, (int)($data['level'] ?? 2)));
        $attributes = $this->buildTextBlockAttributes($data, 'editorjs-header');

        return $text !== '' ? '<div' . $attributes . '><h' . $level . '>' . $text . '</h' . $level . '></div>' : '';
    }

    /** @param array<string,mixed> $data */
    private function buildTextBlockAttributes(array $data, string $baseClass): string
    {
        $alignment = (string)($data['alignment'] ?? 'left');
        $spacing = (string)($data['spacing'] ?? 'normal');
        $classes = ['editorjs-block', $baseClass];

        if (!in_array($alignment, ['left', 'center', 'right', 'justify'], true)) {
            $alignment = 'left';
        }
        if (!in_array($spacing, ['compact', 'normal', 'relaxed', 'loose'], true)) {
            $spacing = 'normal';
        }

        $classes[] = $baseClass . '--align-' . $alignment;
        $classes[] = $baseClass . '--spacing-' . $spacing;

        // Ausrichtung und Abstand kommen aus den Modifier-Klassen in editorjs-content.css (CSP: keine style-Attribute).
        return ' class="' . htmlspecialchars(implode(' ', $classes), ENT_QUOTES, 'UTF-8') . '" data-cms-editorjs-spacing="' . htmlspecialchars($spacing, ENT_QUOTES, 'UTF-8') . '" data-cms-editorjs-align="' . htmlspecialchars($alignment, ENT_QUOTES, 'UTF-8') . '"';
    }

    /** @param array<string,mixed> $data */
    private function renderList(array $data): string
    {
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        if ($items === []) {
            return '';
        }

        $style = (string)($data['style'] ?? 'unordered');
        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        return '<div class="editorjs-block editorjs-list">' . $this->renderListMarkup($items, $style, $meta) . '</div>';
    }

    /** @param array<int, mixed> $items */
    private function renderListMarkup(array $items, string $style, array $meta = []): string
    {
        $tag = $style === 'ordered' ? 'ol' : 'ul';
        $attributes = '';

        if ($style === 'ordered') {
            $start = max(1, (int)($meta['start'] ?? 1));
            if ($start > 1) {
                $attributes .= ' start="' . $start . '"';
            }

            $counterType = (string)($meta['counterType'] ?? 'numeric');
            $typeMap = [
                'numeric' => '1',
                'lower-alpha' => 'a',
                'upper-alpha' => 'A',
                'lower-roman' => 'i',
                'upper-roman' => 'I',
            ];
            if (isset($typeMap[$counterType])) {
                $attributes .= ' type="' . $typeMap[$counterType] . '"';
            }
        }

        $class = 'editorjs-list__items';
        if ($style === 'checklist') {
            $class .= ' editorjs-list__items--checklist';
        }

        $html = '<' . $tag . ' class="' . $class . '"' . $attributes . '>';
        foreach ($items as $item) {
            if (is_string($item)) {
                $item = ['content' => $item, 'items' => []];
            }
            if (!is_array($item)) {
                continue;
            }

            $content = $this->sanitizeInline((string)($item['content'] ?? $item['text'] ?? ''));
            $children = is_array($item['items'] ?? null) ? $item['items'] : [];
            $itemMeta = is_array($item['meta'] ?? null) ? $item['meta'] : [];

            $html .= '<li class="editorjs-list__item">';
            if ($style === 'checklist') {
                $checked = (!empty($itemMeta['checked']) || !empty($item['checked'])) ? ' checked' : '';
                // <label> statt <span>: Der Text des Punkts benennt das (deaktivierte) Kästchen (WCAG 4.1.2, Audit 4.2.0, AP-14).
                $html .= '<label class="editorjs-checklist__label"><input type="checkbox" disabled' . $checked . '><span>' . $content . '</span></label>';
            } else {
                $html .= $content;
            }

            if ($children !== []) {
                $html .= $this->renderListMarkup($children, $style, $itemMeta);
            }
            $html .= '</li>';
        }
        $html .= '</' . $tag . '>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderChecklist(array $data): string
    {
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        if ($items === []) {
            return '';
        }

        $html = '<div class="editorjs-block editorjs-checklist"><ul>';
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $itemMeta = is_array($item['meta'] ?? null) ? $item['meta'] : [];
            $text = $this->sanitizeInline((string)($item['text'] ?? $item['content'] ?? ''));
            $checked = (!empty($item['checked']) || !empty($itemMeta['checked'])) ? ' checked' : '';
            $html .= '<li><label><input type="checkbox" disabled' . $checked . '> ' . $text . '</label></li>';
        }
        $html .= '</ul></div>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderQuote(array $data): string
    {
        $text = $this->sanitizeInline((string)($data['text'] ?? ''));
        $caption = $this->sanitizeInline((string)($data['caption'] ?? ''));
        $alignment = (string)($data['alignment'] ?? 'left');
        $alignmentClass = in_array($alignment, ['left', 'center'], true) ? ' editorjs-quote--' . $alignment : '';
        $design = (string)($data['design'] ?? 'bar');
        if (!in_array($design, ['bar', 'card', 'minimal', 'mark'], true)) {
            $design = 'bar';
        }
        if ($text === '') {
            return '';
        }

        $html = '<div class="editorjs-block editorjs-quote' . $alignmentClass . ' editorjs-quote--design-' . $design . '"><blockquote><p>' . $text . '</p>';
        if ($caption !== '') {
            $html .= '<cite>' . $caption . '</cite>';
        }
        $html .= '</blockquote></div>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderWarning(array $data): string
    {
        $variant = (string)($data['variant'] ?? $data['type'] ?? $data['tone'] ?? 'info');
        $title = $this->sanitizeInline((string)($data['title'] ?? 'Hinweis'));
        $message = $this->sanitizeInline((string)($data['message'] ?? ''));
        if ($title === '' && $message === '') {
            return '';
        }

        if (!in_array($variant, ['info', 'warning', 'success', 'danger'], true)) {
            $variant = 'info';
        }

        return '<div class="editorjs-block editorjs-warning editorjs-warning--' . htmlspecialchars($variant, ENT_QUOTES, 'UTF-8') . '" data-variant="' . htmlspecialchars($variant, ENT_QUOTES, 'UTF-8') . '"><div class="warning-title">' . ($title !== '' ? $title : 'Hinweis') . '</div><div class="warning-message">' . $message . '</div></div>';
    }

    /** @param array<string,mixed> $data */
    private function renderAlert(array $data): string
    {
        $type = strtolower((string) ($data['type'] ?? $data['variant'] ?? 'info'));
        $align = strtolower((string) ($data['align'] ?? $data['alignment'] ?? 'left'));
        $message = $this->sanitizeInline((string) ($data['message'] ?? $data['text'] ?? ''));

        if ($message === '') {
            return '';
        }

        if (!in_array($type, ['primary', 'secondary', 'info', 'success', 'warning', 'danger', 'light', 'dark'], true)) {
            $type = 'info';
        }
        if (!in_array($align, ['left', 'center', 'right'], true)) {
            $align = 'left';
        }

        $variantMap = [
            'primary' => 'info',
            'secondary' => 'info',
            'light' => 'info',
            'dark' => 'info',
            'info' => 'info',
            'success' => 'success',
            'warning' => 'warning',
            'danger' => 'danger',
        ];
        $warningVariant = $variantMap[$type] ?? 'info';

        return '<div class="editorjs-block editorjs-alert editorjs-alert--' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . ' editorjs-alert--align-' . htmlspecialchars($align, ENT_QUOTES, 'UTF-8') . ' editorjs-warning editorjs-warning--' . htmlspecialchars($warningVariant, ENT_QUOTES, 'UTF-8') . '" data-variant="' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . '"><div class="warning-message">' . $message . '</div></div>';
    }

    /** @param array<string,mixed> $data */
    private function renderCode(array $data): string
    {
        $code = htmlspecialchars((string)($data['code'] ?? ''), ENT_QUOTES, 'UTF-8');
        if ($code === '') {
            return '';
        }

        $language = trim((string)($data['language'] ?? ''));
        $class = $language !== '' ? ' class="language-' . htmlspecialchars($language, ENT_QUOTES, 'UTF-8') . '"' : '';

        return '<div class="editorjs-block editorjs-code"><pre><code' . $class . '>' . $code . '</code></pre></div>';
    }

    /** @param array<string,mixed> $data */
    private function renderRaw(array $data): string
    {
        // Audit 4.2.0 (AP-17, INFO-4): <iframe> freigegebener Anbieter auch im HTML-Block nur mit Einwilligung.
        $html = EmbedConsent::replaceFramesInHtml(EditorJsHtmlSanitizer::sanitizeRawBlock((string)($data['html'] ?? '')));
        return $html !== '' ? '<div class="editorjs-block editorjs-raw">' . $html . '</div>' : '';
    }

    /** @param array<string,mixed> $data */
    private function renderTable(array $data): string
    {
        $rows = is_array($data['content'] ?? null) ? $data['content'] : [];
        if ($rows === []) {
            return '';
        }

        $withHeadings = !empty($data['withHeadings']);
        // Breite Tabellen scrollen seitlich (overflow-x): der Rahmen muss per Tastatur erreichbar und benannt sein (WCAG 2.1.1,
        // axe `scrollable-region-focusable`, Audit 4.2.0, AP-14).
        $regionLabel = function_exists('__') ? __('editorjs.table.region') : 'Tabelle';
        $regionLabel = $regionLabel !== 'editorjs.table.region' ? $regionLabel : 'Tabelle';
        $this->renderedTableCount++;
        if ($this->renderedTableCount > 1) {
            $regionLabel .= ' ' . $this->renderedTableCount;
        }
        $html = '<div class="editorjs-block editorjs-table" tabindex="0" role="region" aria-label="'
            . htmlspecialchars($regionLabel, ENT_QUOTES, 'UTF-8') . '"><table>';

        foreach ($rows as $rowIndex => $row) {
            if (!is_array($row)) {
                continue;
            }
            $html .= '<tr>';
            foreach ($row as $cell) {
                $isHeading = $withHeadings && $rowIndex === 0;
                $tag = $isHeading ? 'th' : 'td';
                $html .= '<' . $tag . ($isHeading ? ' scope="col"' : '') . '>' . $this->sanitizeInline((string)$cell) . '</' . $tag . '>';
            }
            $html .= '</tr>';
        }

        $html .= '</table></div>';
        return $html;
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $tunes
     */
    private function renderImage(array $data, array $tunes = []): string
    {
        $file = is_array($data['file'] ?? null) ? $data['file'] : [];
        $imageUrl = $this->normalizeRenderableAssetUrl((string)($file['url'] ?? $data['url'] ?? ''), true);

        foreach (self::CROP_TUNES as $tuneKey) {
            $croppedImage = $this->normalizeRenderableAssetUrl((string) ($tunes[$tuneKey]['croppedImage'] ?? ''), true);
            if ($croppedImage !== '') {
                $imageUrl = $croppedImage;
                break;
            }
        }

        if ($imageUrl === '') {
            return '';
        }
        // Audit 4.3.6 (PRIV-05, F8-11): Uploads eines endgültig gelöschten Kontos sind entfernt; Platzhalter statt kaputtem Bild.
        if (\CMS\Services\UserDataEraser::isRemovedMemberUpload($imageUrl)) {
            $removed = function_exists('__') ? (string) __('editorjs.image.removed') : '';
            return '<figure class="editorjs-block editorjs-image editorjs-image--removed"><p>'
                . htmlspecialchars($removed !== '' && $removed !== 'editorjs.image.removed' ? $removed : 'Bild entfernt', ENT_QUOTES, 'UTF-8')
                . '</p></figure>';
        }

        $caption = $this->sanitizeInline((string)($data['caption'] ?? ''));
        $sourceUrl = EditorJsHtmlSanitizer::sanitizeUrl(
            (string) ($data['sourceUrl'] ?? $data['source_url'] ?? $data['imageSource'] ?? $data['source'] ?? ''),
            ['http', 'https'],
            false
        );
        $classes = ['editorjs-block', 'editorjs-image'];
        $alignment = (string) ($data['alignment'] ?? $data['align'] ?? 'center');
        $size = (string) ($data['size'] ?? $data['widthPreset'] ?? (!empty($data['stretched']) ? 'full' : 'normal'));
        $borderStyle = (string) ($data['borderStyle'] ?? (!empty($data['withBorder']) ? 'thin' : 'none'));
        $imageFit = $this->normalizeImageFit($data['imageFit'] ?? $data['objectFit'] ?? $data['fit'] ?? 'contain', 'contain');
        $maxHeight = $this->normalizeImageMaxHeight($data['maxHeight'] ?? $data['imageMaxHeight'] ?? $data['max_height'] ?? 0);

        if (!in_array($alignment, ['left', 'center', 'right'], true)) {
            $alignment = 'center';
        }
        if (!in_array($size, ['normal', 'wide', 'full'], true)) {
            $size = 'normal';
        }
        if (!in_array($borderStyle, ['none', 'thin', 'medium', 'thick'], true)) {
            $borderStyle = !empty($data['withBorder']) ? 'thin' : 'none';
        }

        // Darstellung ausschließlich über Klassen und data-Attribute (editorjs-content.css):
        // Die Produktiv-CSP blockiert style-Attribute (style-src-attr).
        $classes[] = 'editorjs-image--align-' . $alignment;
        $classes[] = 'editorjs-image--' . $size;
        $classes[] = 'editorjs-image--fit-' . $imageFit;
        $classes[] = 'editorjs-image--max-height-' . $maxHeight;

        if ($borderStyle !== 'none') {
            $classes[] = 'editorjs-image--border';
            $classes[] = 'editorjs-image--border-' . $borderStyle;
        }
        if (!empty($data['withBackground'])) {
            $classes[] = 'editorjs-image--background';
        }
        if ($size === 'full' || !empty($data['stretched'])) {
            $classes[] = 'editorjs-image--stretched';
        }
        if (array_key_exists('rounded', $data) ? !empty($data['rounded']) : false) {
            $classes[] = 'editorjs-image--rounded';
        }
        if (!empty($data['shadow'])) {
            $classes[] = 'editorjs-image--shadow';
        }

        $dataAttributes = ' data-align="' . htmlspecialchars($alignment, ENT_QUOTES, 'UTF-8') . '"'
            . ' data-size="' . htmlspecialchars($size, ENT_QUOTES, 'UTF-8') . '"'
            . ' data-border="' . htmlspecialchars($borderStyle, ENT_QUOTES, 'UTF-8') . '"'
            . ' data-image-fit="' . htmlspecialchars($imageFit, ENT_QUOTES, 'UTF-8') . '"'
            . ' data-max-height="' . $maxHeight . '"'
            . ' data-background="' . (!empty($data['withBackground']) ? '1' : '0') . '"'
            . ' data-rounded="' . ((array_key_exists('rounded', $data) ? !empty($data['rounded']) : false) ? '1' : '0') . '"'
            . ' data-shadow="' . (!empty($data['shadow']) ? '1' : '0') . '"';

        $isGeneratedCaption = $caption !== '' && self::isGeneratedFilenameCaption($caption, $imageUrl);
        // Eigenes Feld für den Alternativtext (4.5.4); ohne Angabe gilt wie bisher die Bildunterschrift.
        $altText = self::ownAltText($data);
        if ($altText === '') {
            $altText = $isGeneratedCaption ? '' : strip_tags($caption);
        }

        $html = '<figure class="' . implode(' ', $classes) . '"' . $dataAttributes . '>';
        // Release-Prüfung 4.1.0 (PERF, cwv:7): width/height gegen Layout-Verschiebung (gespeicherte Blockdaten nur ohne Zuschnitt).
        $storedDimensions = $imageUrl === $this->normalizeRenderableAssetUrl((string)($file['url'] ?? $data['url'] ?? ''), true) ? $file : [];
        $html .= $this->wrapPicture($imageUrl, '<img src="' . htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($altText, ENT_QUOTES, 'UTF-8') . '"' . $this->getImageDimensionAttributes($imageUrl, $storedDimensions) . $this->getLazyLoadingAttribute() . '>');
        $html .= $this->renderImageFigcaption(
            !$isGeneratedCaption ? $caption : '',
            $imageUrl,
            'image',
            $this->normalizeRenderableAssetUrl((string)($file['url'] ?? $data['url'] ?? ''), true)
        );
        if ($sourceUrl !== '') {
            $html .= '<a class="editorjs-image__source" href="' . htmlspecialchars($sourceUrl, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer external" aria-label="Bildquelle in neuem Tab öffnen">';
            $html .= '<span class="editorjs-image__source-label">QUELLE</span>';
            $html .= '<span class="editorjs-image__source-icon" aria-hidden="true">↗</span>';
            $html .= '</a>';
        }
        $html .= '</figure>';

        return $html;
    }

    /**
     * Alternativtext aus dem eigenen Feld `alt` eines Bildes, sonst leer (4.5.4).
     *
     * @param array<string,mixed> $data
     */
    private static function ownAltText(array $data): string
    {
        return is_scalar($data['alt'] ?? null) ? trim((string) $data['alt']) : '';
    }

    /**
     * Bildunterschrift inkl. optionaler Credit-Zeile (Filter `cms_image_figcaption_credit`, #11).
     * Ohne Bildunterschrift und ohne Credit entsteht kein `figcaption`.
     */
    private function renderImageFigcaption(string $captionHtml, string $imageUrl, string $context, string $originalUrl = ''): string
    {
        $credit = \CMS\Hooks::applyFilters('cms_image_figcaption_credit', '', $imageUrl, [
            'context' => $context,
            'original_url' => $originalUrl !== '' ? $originalUrl : $imageUrl,
        ]);
        $credit = is_string($credit) ? trim($credit) : '';

        if ($captionHtml === '' && $credit === '') {
            return '';
        }

        return '<figcaption>' . $captionHtml . ($captionHtml !== '' && $credit !== '' ? ' ' : '') . $credit . '</figcaption>';
    }

    /** @param array<string,mixed> $data */
    private function renderAttaches(array $data): string
    {
        $file = is_array($data['file'] ?? null) ? $data['file'] : [];
        $url = $this->normalizeRenderableAssetUrl((string)($file['url'] ?? ''), false);
        if ($url === '') {
            return '';
        }

        $title = (string) ($data['title'] ?? '');
        if (trim($title) === '') {
            // Ohne Titel bekam der Link keinen Text (4.5.4).
            $title = trim((string) ($file['name'] ?? '')) !== '' ? (string) $file['name'] : 'Download';
        }
        $name = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $size = max(0, (int)($file['size'] ?? 0));
        $sizeLabel = $size > 0 ? ' <span>(' . $this->formatFileSize($size) . ')</span>' : '';

        return '<div class="editorjs-block editorjs-attaches"><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer">' . $name . $sizeLabel . '</a></div>';
    }

    /**
     * ` target="…" rel="…"` für Button und Link-Karte: neuer Tab, außer der Block nennt `_self` (4.5.0).
     *
     * @param array<string,mixed> $data
     */
    private static function blockLinkTarget(array $data): string
    {
        $sameTab = ($data['target'] ?? '') === '_self';
        $rel = LinkRelPolicy::normalizeRel(LinkRelPolicy::blockRel($data['rel'] ?? ''), !$sameTab);

        return ' target="' . ($sameTab ? '_self' : '_blank') . '"' . ($rel !== '' ? ' rel="' . htmlspecialchars($rel, ENT_QUOTES, 'UTF-8') . '"' : '');
    }

    /** @param array<string,mixed> $data */
    private function renderLinkTool(array $data): string
    {
        $link = EditorJsHtmlSanitizer::sanitizeUrl((string)($data['link'] ?? ''), ['http', 'https', 'mailto', 'tel'], false);
        if ($link === '') {
            return '';
        }

        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $title = $this->sanitizeInline((string)($meta['title'] ?? $link));
        $description = $this->sanitizeInline((string)($meta['description'] ?? ''));
        $image = $this->normalizeRenderableAssetUrl((string)($meta['image']['url'] ?? ''), true);

        // Linkbeziehung des Blocks (data.rel, L-07) vor noopener noreferrer; ohne Angabe wie bisher.
        $html = '<div class="editorjs-block editorjs-link"><a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '"' . self::blockLinkTarget($data) . '>';
        if ($image !== '') {
            // Release-Prüfung 4.1.0 (PERF, cwv:6/cwv:7): Vorschaubild nie eager/fetchpriority=high (zählt nicht zum Eager-Budget), Maße für lokale Uploads.
            $html .= '<div class="editorjs-link__image"><img src="' . htmlspecialchars($image, ENT_QUOTES, 'UTF-8') . '" alt=""' . $this->getImageDimensionAttributes($image) . $this->getLazyLoadingAttribute(false) . '></div>';
        }
        $html .= '<div class="editorjs-link__content"><strong>' . $title . '</strong>';
        if ($description !== '') {
            $html .= '<p>' . $description . '</p>';
        }
        $html .= '<small>' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '</small></div></a></div>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderDelimiter(array $data): string
    {
        $style = strtolower((string) ($data['style'] ?? $data['type'] ?? 'line'));
        $lineWidth = (int) ($data['lineWidth'] ?? $data['width'] ?? 35);
        $lineThickness = (int) ($data['lineThickness'] ?? $data['thickness'] ?? 2);

        if (!in_array($style, ['line', 'dash', 'star'], true)) {
            $style = 'line';
        }
        $lineWidth = $this->snapNumberToPreset($lineWidth, [8, 15, 25, 35, 50, 60, 100], 35);
        $lineThickness = $this->snapNumberToPreset($lineThickness, [1, 2, 3, 4, 5, 6], 2);

        $classes = ['editorjs-block', 'editorjs-delimiter', 'editorjs-delimiter--' . $style];
        if ($style === 'line') {
            $classes[] = 'editorjs-delimiter--width-' . $lineWidth;
            $classes[] = 'editorjs-delimiter--thickness-' . $lineThickness;
        }
        $attributes = ' class="' . htmlspecialchars(implode(' ', $classes), ENT_QUOTES, 'UTF-8') . '"'
            . ' data-style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"';

        if ($style === 'line') {
            // Breite/Stärke über .editorjs-delimiter--width-N / --thickness-N (Presets, editorjs-content.css).
            $attributes .= ' data-line-width="' . $lineWidth . '" data-line-thickness="' . $lineThickness . '"';
            return '<div' . $attributes . '><hr aria-hidden="true"></div>';
        }

        $symbol = $style === 'dash' ? '———' : '***';
        return '<div' . $attributes . ' role="separator" aria-hidden="true"><span>' . htmlspecialchars($symbol, ENT_QUOTES, 'UTF-8') . '</span></div>';
    }

    /** @param array<string,mixed> $data */
    private function renderEmbed(array $data): string
    {
        $sourceUrl = EditorJsHtmlSanitizer::sanitizeUrl((string)($data['source'] ?? $data['embed'] ?? ''), ['http', 'https'], false);
        $embedUrl = EditorJsHtmlSanitizer::sanitizeUrl((string)($data['embed'] ?? ''), ['https'], false);
        if ($sourceUrl === '') {
            return '';
        }

        $caption = $this->sanitizeInline((string)($data['caption'] ?? ''));
        $label = $caption !== '' ? $caption : htmlspecialchars($sourceUrl, ENT_QUOTES, 'UTF-8');

        // Audit 4.2.0 (AP-17, INFO-4): nur freigegebene Anbieter, nie ein <iframe> vom Server, sondern ein Platzhalter mit
        // Zwei-Klick-Lösung (EmbedConsent, js/cms-embed-consent.js). Andere Ziele (CodePen, X, Instagram …) werden ein Link.
        $resolved = $embedUrl !== '' ? EmbedConsent::resolve($embedUrl) : null;
        if ($resolved !== null) {
            $width = max(200, min(1920, (int)($data['width'] ?? 640)));
            $height = max(120, min(1080, (int)($data['height'] ?? 360)));
            // Seitenverhältnis ohne style-Attribut (CSP style-src-attr): Ein unsichtbares <canvas width height> hat genau
            // dieses Verhältnis als natürliche Größe und spannt den Rahmen auf (editorjs-content.css).
            return EmbedConsent::placeholder($resolved, $sourceUrl, html_entity_decode(strip_tags($label), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $width, $height, $caption);
        }

        return '<div class="editorjs-block editorjs-embed editorjs-embed--link-only"><a href="'
            . htmlspecialchars($sourceUrl, ENT_QUOTES, 'UTF-8')
            . '" target="_blank" rel="noopener noreferrer">'
            . $label
            . '</a></div>';
    }

    /** @param array<string,mixed> $data */
    private function renderSpacer(array $data): string
    {
        $allowedHeights = [0, 8, 10, 15, 16, 24, 25, 32, 40, 48, 56, 60, 64, 72, 75, 80, 96, 100, 120, 140, 150, 160, 180, 200];
        $height = $this->normalizeSpacerHeight($data);

        if (!in_array($height, $allowedHeights, true)) {
            $height = max(0, min(200, $height));
        }

        // Höhe über [data-height="N"] (Presets) bzw. Ziffernklassen für freie Werte 0–200 (editorjs-content.css);
        // die Produktiv-CSP blockiert style-Attribute (style-src-attr).
        $classes = ['editorjs-block', 'editorjs-spacer'];
        if (!in_array($height, $allowedHeights, true)) {
            $classes[] = 'editorjs-spacer--custom';
            $classes[] = 'editorjs-spacer--h100-' . intdiv($height, 100);
            $classes[] = 'editorjs-spacer--h10-' . intdiv($height % 100, 10);
            $classes[] = 'editorjs-spacer--h1-' . ($height % 10);
        }

        return '<div class="' . implode(' ', $classes) . '" aria-hidden="true" role="presentation" data-height="' . $height . '"><span class="editorjs-spacer__marker" aria-hidden="true">&#8203;</span></div>';
    }

    /** @param array<string,mixed> $data */
    private function normalizeSpacerHeight(array $data): int
    {
        $presetMap = [
            'none' => 0,
            'xs' => 8,
            'small' => 15,
            'sm' => 15,
            'medium' => 40,
            'md' => 40,
            'normal' => 40,
            'large' => 75,
            'lg' => 75,
            'xl' => 100,
            'xlarge' => 100,
            'huge' => 140,
            'xxl' => 160,
        ];
        $raw = (string)($data['height'] ?? $data['size'] ?? $data['value'] ?? $data['spacer'] ?? $data['space'] ?? $data['preset'] ?? '40');
        $key = strtolower(preg_replace('/\s+/', '', trim($raw)) ?? trim($raw));
        if (isset($presetMap[$key])) {
            return $presetMap[$key];
        }

        return (int)preg_replace('/[^0-9]/', '', $key);
    }

    private function normalizeMediaTextSpacing(mixed $value): string
    {
        $spacing = (int) preg_replace('/[^0-9]/', '', (string) $value);
        $allowed = [0, 5, 10, 15, 20, 30, 40, 60, 80, 100];

        return in_array($spacing, $allowed, true) ? (string) $spacing : '10';
    }

    private function normalizeMediaTextVerticalAlignment(mixed $value): string
    {
        $alignment = strtolower(trim((string) $value));

        return match ($alignment) {
            'middle', 'centre', 'center' => 'center',
            'bottom', 'end', 'flex-end' => 'bottom',
            'top', 'start', 'flex-start' => 'top',
            default => 'top',
        };
    }

    private function normalizeImageFit(mixed $value, string $fallback): string
    {
        $fit = (string) $value;

        return in_array($fit, ['contain', 'cover', 'fill', 'none', 'scale-down'], true) ? $fit : $fallback;
    }

    private function normalizeImageMaxHeight(mixed $value): int
    {
        $height = (int) preg_replace('/[^0-9]/', '', (string) $value);
        $allowed = [0, 200, 300, 400, 500, 600, 800, 1000];

        return $this->snapNumberToPreset($height, $allowed, 0);
    }

    /** @param int[] $presets */
    private function snapNumberToPreset(int $value, array $presets, int $fallback): int
    {
        if ($presets === []) {
            return $fallback;
        }

        $closest = in_array($fallback, $presets, true) ? $fallback : (int) $presets[0];
        foreach ($presets as $preset) {
            if (abs($preset - $value) < abs($closest - $value)) {
                $closest = (int) $preset;
            }
        }

        return $closest;
    }

    private function truncatePlainText(string $value, int $maxLength): string
    {
        $value = trim($value);

        return function_exists('mb_substr')
            ? mb_substr($value, 0, $maxLength, 'UTF-8')
            : substr($value, 0, $maxLength);
    }

    /** @param array<string,mixed> $data */
    private function renderImageGallery(array $data): string
    {
        $columns = (int)($data['columns'] ?? 3);
        if (!in_array($columns, [2, 3, 4, 5, 6], true)) {
            $columns = 3;
        }

        $borderStyle = (string)($data['borderStyle'] ?? (!empty($data['withBorder']) ? 'thin' : 'none'));
        if (!in_array($borderStyle, ['none', 'thin', 'medium', 'thick'], true)) {
            $borderStyle = !empty($data['withBorder']) ? 'thin' : 'none';
        }

        $images = [];
        foreach ((is_array($data['images'] ?? null) ? $data['images'] : []) as $item) {
            $itemData = is_array($item) ? $item : ['url' => (string)$item];
            $file = is_array($itemData['file'] ?? null) ? $itemData['file'] : [];
            $url = $this->normalizeRenderableAssetUrl((string)($file['url'] ?? $itemData['url'] ?? $itemData['src'] ?? ''), true);
            if ($url === '') {
                continue;
            }

            $itemCaption = $this->sanitizeInline((string)($itemData['caption'] ?? $itemData['alt'] ?? ''));
            $isGeneratedItemCaption = $itemCaption !== '' && self::isGeneratedFilenameCaption($itemCaption, $url);

            $images[] = [
                'url' => $url,
                'caption' => $itemCaption,
                'is_generated_caption' => $isGeneratedItemCaption,
                'alt' => $isGeneratedItemCaption ? '' : htmlspecialchars(strip_tags($itemCaption), ENT_QUOTES, 'UTF-8'),
            ];
        }

        if ($images === []) {
            $urls = is_array($data['urls'] ?? null) ? $data['urls'] : [];
            foreach ($urls as $url) {
                $urlValue = is_array($url) ? (string)($url['url'] ?? $url['src'] ?? $url['file']['url'] ?? '') : (string)$url;
                $normalizedUrl = $this->normalizeRenderableAssetUrl($urlValue, true);
                if ($normalizedUrl === '') {
                    continue;
                }

                $images[] = [
                    'url' => $normalizedUrl,
                    'caption' => '',
                    'is_generated_caption' => false,
                    'alt' => '',
                ];
            }
        }

        if ($images === []) {
            return '';
        }

        $galleryClasses = ['editorjs-block', 'editorjs-gallery', 'editorjs-gallery--cols-' . $columns, 'editorjs-gallery--border-' . $borderStyle];
        if ($borderStyle !== 'none') {
            $galleryClasses[] = 'editorjs-gallery--border';
        }

        $html = '<div class="' . implode(' ', $galleryClasses) . '" data-columns="' . $columns . '" data-border="' . htmlspecialchars($borderStyle, ENT_QUOTES, 'UTF-8') . '">';
        foreach ($images as $image) {
            $html .= '<figure class="editorjs-gallery__item">';
            $html .= $this->wrapPicture((string) $image['url'], '<img src="' . htmlspecialchars($image['url'], ENT_QUOTES, 'UTF-8') . '" alt="' . $image['alt'] . '"' . $this->getLazyLoadingAttribute() . '>');
            $html .= $this->renderImageFigcaption(!$image['is_generated_caption'] ? $image['caption'] : '', $image['url'], 'gallery');
            $html .= '</figure>';
        }
        $html .= '</div>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderMediaText(array $data): string
    {
        $file = is_array($data['file'] ?? null) ? $data['file'] : [];
        $imageUrl = $this->normalizeRenderableAssetUrl((string)($file['url'] ?? ''), true);

        $heading = $this->truncatePlainText(strip_tags((string)($data['heading'] ?? $data['title'] ?? $data['headline'] ?? ''), ''), 180);
        $textHtml = $this->renderMediaTextContent((string)($data['text'] ?? ''));
        if ($imageUrl === '' && $textHtml === '' && $heading === '') {
            return '';
        }

        $altText = trim((string)($data['alt'] ?? ''));
        $alt = htmlspecialchars($altText, ENT_QUOTES, 'UTF-8');
        $imagePosition = (string)($data['imagePosition'] ?? $data['position'] ?? $data['mediaPosition'] ?? 'left');
        $imageWidth = (string)($data['imageWidth'] ?? $data['mediaWidth'] ?? '40');
        $imageFit = $this->normalizeImageFit($data['imageFit'] ?? $data['objectFit'] ?? $data['fit'] ?? 'cover', 'cover');
        $verticalAlignment = $this->normalizeMediaTextVerticalAlignment($data['verticalAlignment'] ?? $data['mediaVerticalAlignment'] ?? $data['imageVerticalAlignment'] ?? $data['verticalAlign'] ?? 'top');
        $showBorder = filter_var($data['showBorder'] ?? $data['border'] ?? $data['hasBorder'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $spacingTop = $this->normalizeMediaTextSpacing($data['spacingTop'] ?? $data['marginTop'] ?? $data['blockSpacingTop'] ?? 10);
        $spacingBottom = $this->normalizeMediaTextSpacing($data['spacingBottom'] ?? $data['marginBottom'] ?? $data['blockSpacingBottom'] ?? 10);

        if (!in_array($imagePosition, ['left', 'right'], true)) {
            $imagePosition = 'left';
        }
        if (!in_array($imageWidth, ['33', '40', '50'], true)) {
            $imageWidth = '40';
        }

        $classes = [
            'editorjs-block',
            'editorjs-media-text',
            'editorjs-media-text--image-' . $imagePosition,
            'editorjs-media-text--image-width-' . $imageWidth,
            'editorjs-media-text--image-fit-' . $imageFit,
            'editorjs-media-text--valign-' . $verticalAlignment,
            'editorjs-media-text--spacing-top-' . $spacingTop,
            'editorjs-media-text--spacing-bottom-' . $spacingBottom,
        ];
        if ($showBorder) {
            $classes[] = 'editorjs-media-text--bordered';
        }
        if ($heading !== '') {
            $classes[] = 'editorjs-media-text--has-heading';
        }
        // Layout über die Modifier-Klassen in editorjs-content.css (CSP: keine style-Attribute).
        $html = '<section class="' . htmlspecialchars(implode(' ', $classes), ENT_QUOTES, 'UTF-8') . '" data-image-position="' . htmlspecialchars($imagePosition, ENT_QUOTES, 'UTF-8') . '" data-image-width="' . htmlspecialchars($imageWidth, ENT_QUOTES, 'UTF-8') . '" data-image-fit="' . htmlspecialchars($imageFit, ENT_QUOTES, 'UTF-8') . '" data-vertical-alignment="' . htmlspecialchars($verticalAlignment, ENT_QUOTES, 'UTF-8') . '" data-spacing-top="' . $spacingTop . '" data-spacing-bottom="' . $spacingBottom . '">';
        if ($heading !== '') {
            $html .= '<h4 class="editorjs-media-text__heading">' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h4>';
        }
        if ($imageUrl !== '') {
            $html .= '<figure class="editorjs-media-text__media">';
            $html .= $this->wrapPicture($imageUrl, '<img class="editorjs-media-text__image" src="' . htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') . '" alt="' . $alt . '"' . $this->getLazyLoadingAttribute() . '>');
            $html .= '</figure>';
        }

        $html .= '<div class="editorjs-media-text__content">';
        $html .= $textHtml !== '' ? $textHtml : '<p></p>';
        $html .= '</div>';
        $html .= '</section>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderButton(array $data): string
    {
        $url = EditorJsHtmlSanitizer::sanitizeButtonUrl((string)($data['url'] ?? $data['link'] ?? ''));
        $text = $this->sanitizeInline((string)($data['text'] ?? $data['label'] ?? ''));
        if ($url === '' || $text === '') {
            return '';
        }

        $align = (string)($data['align'] ?? $data['alignment'] ?? 'left');
        if (!in_array($align, ['left', 'center', 'right'], true)) {
            $align = 'left';
        }

        $color = (string)($data['color'] ?? $data['variant'] ?? 'primary');
        if (!in_array($color, ['primary', 'secondary', 'info', 'success', 'warning', 'danger', 'light', 'dark'], true)) {
            $color = 'primary';
        }

        $size = (string)($data['size'] ?? 'medium');
        if (!in_array($size, ['small', 'medium', 'large'], true)) {
            $size = 'medium';
        }

        $isExternal = (bool) preg_match('#^https?://#i', $url);
        // Linkbeziehung des Blocks (data.rel, L-07); ohne Angabe wie bisher.
        if ($isExternal) {
            $relAttr = self::blockLinkTarget($data);
        } else {
            $blockRel = LinkRelPolicy::blockRel($data['rel'] ?? '');
            $relAttr = $blockRel !== '' ? ' rel="' . htmlspecialchars($blockRel, ENT_QUOTES, 'UTF-8') . '"' : '';
        }

        $classes = [
            'editorjs-block',
            'editorjs-button',
            'editorjs-button--align-' . $align,
        ];
        $linkClasses = [
            'editorjs-button__link',
            'editorjs-button__link--' . $color,
            'editorjs-button__link--' . $size,
        ];

        $html = '<div class="' . htmlspecialchars(implode(' ', $classes), ENT_QUOTES, 'UTF-8') . '" data-align="' . htmlspecialchars($align, ENT_QUOTES, 'UTF-8') . '">';
        $html .= '<a class="' . htmlspecialchars(implode(' ', $linkClasses), ENT_QUOTES, 'UTF-8') . '" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"' . $relAttr . '>' . $text . '</a>';
        $html .= '</div>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderCallout(array $data): string
    {
        $variant = (string) ($data['variant'] ?? 'info');
        $title = $this->sanitizeInline((string) ($data['title'] ?? ''));
        $message = $this->sanitizeInline((string) ($data['message'] ?? ''));

        if ($title === '' && $message === '') {
            return '';
        }

        $variantMap = [
            'info' => ['class' => 'callout-info', 'icon' => 'ℹ️'],
            'warning' => ['class' => 'callout-warn', 'icon' => '⚠️'],
            'success' => ['class' => 'callout-ok', 'icon' => '✅'],
            'danger' => ['class' => 'callout-danger', 'icon' => '⛔'],
        ];
        $resolved = $variantMap[$variant] ?? $variantMap['info'];

        return '<aside class="editorjs-block editorjs-callout callout ' . $resolved['class'] . '"><span class="ci">' . $resolved['icon'] . '</span><div><strong>' . ($title !== '' ? $title : 'Hinweis') . '</strong>' . ($message !== '' ? '<div>' . $message . '</div>' : '') . '</div></aside>';
    }

    /** @param array<string,mixed> $data */
    private function renderTerminal(array $data): string
    {
        $shell = htmlspecialchars((string) ($data['shell'] ?? 'bash'), ENT_QUOTES, 'UTF-8');
        $title = $this->sanitizeInline((string) ($data['title'] ?? ''));
        $command = trim((string) ($data['command'] ?? ''));
        $output = trim((string) ($data['output'] ?? ''));

        if ($command === '') {
            return '';
        }

        $html = '<section class="editorjs-block editorjs-terminal">';
        $html .= '<div class="editorjs-terminal__header"><strong>' . ($title !== '' ? $title : 'Terminal') . '</strong><span class="editorjs-terminal__shell">' . $shell . '</span></div>';
        $html .= '<pre class="editorjs-terminal__command"><code>' . htmlspecialchars($command, ENT_QUOTES, 'UTF-8') . '</code></pre>';
        if ($output !== '') {
            $html .= '<div class="editorjs-terminal__output">' . htmlspecialchars($output, ENT_QUOTES, 'UTF-8') . '</div>';
        }
        $html .= '</section>';

        return $html;
    }

    /**
     * Kennung eines Blocks: eindeutig auf der Seite und bei gleichem Inhalt in jeder Anfrage gleich (ETag der verwalteten API).
     *
     * @param array<string,mixed> $data
     */
    private static function instanceKey(array $data): string
    {
        static $counter = 0;

        return substr(hash('xxh128', (string) json_encode($data, JSON_PARTIAL_OUTPUT_ON_ERROR)), 0, 12) . '-' . ++$counter;
    }

    /** @param array<string,mixed> $data */
    private function renderCodeTabs(array $data): string
    {
        $tabs = is_array($data['tabs'] ?? null) ? $data['tabs'] : [];
        if ($tabs === []) {
            return '';
        }

        $instanceId = 'editorjs-code-tabs-' . self::instanceKey($data);
        $title = $this->sanitizeInline((string) ($data['title'] ?? ''));
        $buttonsHtml = '';
        $panesHtml = '';
        $renderedTabs = 0;

        foreach ($tabs as $index => $tab) {
            if (!is_array($tab)) {
                continue;
            }

            $tabId = $instanceId . '-pane-' . $index;
            $label = htmlspecialchars((string) ($tab['label'] ?? ('Tab ' . ($index + 1))), ENT_QUOTES, 'UTF-8');
            $language = htmlspecialchars((string) ($tab['language'] ?? ''), ENT_QUOTES, 'UTF-8');
            $code = trim((string) ($tab['code'] ?? ''));

            if ($code === '') {
                continue;
            }

            $isActive = $renderedTabs === 0;
            $renderedTabs++;

            $buttonsHtml .= '<button type="button" class="editorjs-code-tabs__tab" data-target="' . htmlspecialchars($tabId, ENT_QUOTES, 'UTF-8') . '" aria-pressed="' . ($isActive ? 'true' : 'false') . '">' . $label . '</button>';
            $panesHtml .= '<div id="' . htmlspecialchars($tabId, ENT_QUOTES, 'UTF-8') . '" class="editorjs-code-tabs__pane" data-code-tab-pane' . ($isActive ? '' : ' hidden') . '>'
                . '<div class="editorjs-code-tabs__language">' . ($language !== '' ? $language : 'code') . '</div>'
                . '<pre class="editorjs-code-tabs__code"><code class="' . ($language !== '' ? 'language-' . $language : '') . '">' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '</code></pre>'
                . '</div>';
        }

        if ($buttonsHtml === '' || $panesHtml === '') {
            return '';
        }

        $script = '(function(){var root=document.getElementById(' . json_encode($instanceId) . ');if(!root){return;}var buttons=root.querySelectorAll("[data-target]");var panes=root.querySelectorAll("[data-code-tab-pane]");buttons.forEach(function(button){button.addEventListener("click",function(){var targetId=button.getAttribute("data-target");buttons.forEach(function(item){var active=item===button;item.setAttribute("aria-pressed",active?"true":"false");});panes.forEach(function(pane){pane.hidden=pane.id!==targetId;});});});})();';

        $html = '<section class="editorjs-block editorjs-code-tabs" id="' . htmlspecialchars($instanceId, ENT_QUOTES, 'UTF-8') . '">';
        if ($title !== '') {
            $html .= '<div class="editorjs-code-tabs__title">' . $title . '</div>';
        }
        $html .= '<div class="editorjs-code-tabs__tabs">' . $buttonsHtml . '</div>';
        $html .= $panesHtml;
        $html .= '<script ' . \CMS\Security::instance()->nonceAttr() . '>' . $script . '</script>';
        $html .= '</section>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderMermaid(array $data): string
    {
        $code = trim((string) ($data['code'] ?? ''));
        if ($code === '') {
            return '';
        }

        $instanceId = 'editorjs-mermaid-' . self::instanceKey($data);
        $title = $this->sanitizeInline((string) ($data['title'] ?? ''));
        $caption = $this->sanitizeInline((string) ($data['caption'] ?? ''));
        $script = '(function(){var root=document.getElementById(' . json_encode($instanceId) . ');if(!root||!window.mermaid||typeof window.mermaid.render!=="function"){return;}var source=root.querySelector("[data-mermaid-source]");var target=root.querySelector("[data-mermaid-target]");var preview=root.querySelector("[data-mermaid-preview]");if(!source||!target){return;}try{window.mermaid.initialize({startOnLoad:false,securityLevel:"strict"});window.mermaid.render(' . json_encode($instanceId . '-svg') . ',source.textContent||"").then(function(result){target.innerHTML=result.svg;target.hidden=false;if(preview){preview.hidden=true;}}).catch(function(){});}catch(error){}})();';

        $html = '<figure class="editorjs-block editorjs-mermaid" id="' . htmlspecialchars($instanceId, ENT_QUOTES, 'UTF-8') . '">';
        if ($title !== '') {
            $html .= '<div class="editorjs-mermaid__title">' . $title . '</div>';
        }
        $html .= '<div class="editorjs-mermaid__diagram" data-mermaid-target hidden></div>';
        $html .= '<pre class="editorjs-mermaid__source" data-mermaid-preview><code data-mermaid-source class="language-mermaid">' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '</code></pre>';
        if ($caption !== '') {
            $html .= '<figcaption>' . $caption . '</figcaption>';
        }
        $html .= '<script ' . \CMS\Security::instance()->nonceAttr() . '>' . $script . '</script>';
        $html .= '</figure>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderApiEndpoint(array $data): string
    {
        $method = htmlspecialchars((string) ($data['method'] ?? 'GET'), ENT_QUOTES, 'UTF-8');
        $path = htmlspecialchars((string) ($data['path'] ?? ''), ENT_QUOTES, 'UTF-8');
        $summary = $this->sanitizeInline((string) ($data['summary'] ?? ''));
        $auth = $this->sanitizeInline((string) ($data['auth'] ?? ''));
        $requestExample = trim((string) ($data['requestExample'] ?? ''));
        $responseExample = trim((string) ($data['responseExample'] ?? ''));

        if ($path === '') {
            return '';
        }

        $html = '<section class="editorjs-block editorjs-api-endpoint">';
        $html .= '<div class="editorjs-api-endpoint__head"><span class="editorjs-api-endpoint__method">' . $method . '</span><code class="editorjs-api-endpoint__path">' . $path . '</code></div>';
        if ($summary !== '') {
            $html .= '<p class="editorjs-api-endpoint__summary">' . $summary . '</p>';
        }
        if ($auth !== '') {
            $html .= '<div class="editorjs-api-endpoint__auth"><strong>Auth:</strong> ' . $auth . '</div>';
        }
        if ($requestExample !== '' || $responseExample !== '') {
            $html .= '<div class="editorjs-api-endpoint__examples">';
            if ($requestExample !== '') {
                $html .= '<div><div class="editorjs-api-endpoint__label">Request</div><pre class="editorjs-api-endpoint__code"><code>' . htmlspecialchars($requestExample, ENT_QUOTES, 'UTF-8') . '</code></pre></div>';
            }
            if ($responseExample !== '') {
                $html .= '<div><div class="editorjs-api-endpoint__label">Response</div><pre class="editorjs-api-endpoint__code"><code>' . htmlspecialchars($responseExample, ENT_QUOTES, 'UTF-8') . '</code></pre></div>';
            }
            $html .= '</div>';
        }
        $html .= '</section>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderChangelog(array $data): string
    {
        $title = $this->sanitizeInline((string) ($data['title'] ?? ''));
        $version = htmlspecialchars((string) ($data['version'] ?? ''), ENT_QUOTES, 'UTF-8');
        $date = htmlspecialchars((string) ($data['date'] ?? ''), ENT_QUOTES, 'UTF-8');
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];

        if ($version === '' && $items === []) {
            return '';
        }

        $html = '<section class="editorjs-block editorjs-changelog">';
        $html .= '<div class="editorjs-changelog__header">';
        $html .= '<div class="editorjs-changelog__title"><strong>' . ($title !== '' ? $title : 'Changelog') . '</strong></div>';
        $html .= '<div class="editorjs-changelog__meta">' . ($version !== '' ? '<span class="badge badge-b">' . $version . '</span>' : '') . ($date !== '' ? '<span class="badge">' . $date . '</span>' : '') . '</div>';
        $html .= '</div>';
        if ($items !== []) {
            $html .= '<ul class="changelog-list editorjs-changelog__items">';
            foreach ($items as $item) {
                $itemText = $this->renderMarkdownInline((string) $item);
                if ($itemText === '') {
                    continue;
                }
                $html .= '<li>' . $itemText . '</li>';
            }
            $html .= '</ul>';
        }
        $html .= '</section>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderProsCons(array $data): string
    {
        $title = $this->sanitizeInline((string) ($data['title'] ?? ''));
        $prosTitle = $this->sanitizeInline((string) ($data['prosTitle'] ?? 'Vorteile'));
        $consTitle = $this->sanitizeInline((string) ($data['consTitle'] ?? 'Nachteile'));
        $pros = is_array($data['pros'] ?? null) ? $data['pros'] : [];
        $cons = is_array($data['cons'] ?? null) ? $data['cons'] : [];

        if ($pros === [] && $cons === []) {
            return '';
        }

        $html = '<section class="editorjs-block editorjs-pros-cons">';
        if ($title !== '') {
            $html .= '<h3 class="editorjs-pros-cons__title">' . $title . '</h3>';
        }
        $html .= '<div class="editorjs-pros-cons__grid">';
        $html .= '<div class="editorjs-pros-cons__column editorjs-pros-cons__column--pros"><strong>' . ($prosTitle !== '' ? $prosTitle : 'Vorteile') . '</strong><ul class="editorjs-pros-cons__list">';
        foreach ($pros as $item) {
            $itemText = $this->sanitizeInline((string) $item);
            if ($itemText !== '') {
                $html .= '<li>' . $itemText . '</li>';
            }
        }
        $html .= '</ul></div>';
        $html .= '<div class="editorjs-pros-cons__column editorjs-pros-cons__column--cons"><strong>' . ($consTitle !== '' ? $consTitle : 'Nachteile') . '</strong><ul class="editorjs-pros-cons__list">';
        foreach ($cons as $item) {
            $itemText = $this->sanitizeInline((string) $item);
            if ($itemText !== '') {
                $html .= '<li>' . $itemText . '</li>';
            }
        }
        $html .= '</ul></div>';
        $html .= '</div></section>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderDetails(array $data): string
    {
        $summary = $this->sanitizeInline((string)($data['summary'] ?? $data['title'] ?? ''));
        $content = $this->sanitizeInline((string)($data['content'] ?? $data['text'] ?? $data['description'] ?? ''));

        if ($summary === '' && $content === '') {
            return '';
        }

        $resolvedSummary = $summary !== '' ? $summary : 'Details';
        $resolvedContent = $content !== '' ? $content : '<br>';

        return '<div class="editorjs-block editorjs-details"><details><summary>' . $resolvedSummary . '</summary><div class="editorjs-details__content"><p>' . $resolvedContent . '</p></div></details></div>';
    }

    /** @param array<string,mixed> $data */
    private function renderCarousel(array $data): string
    {
        if (!array_is_list($data) || $data === []) {
            return '';
        }

        $html = '<div class="editorjs-block editorjs-carousel">';
        foreach ($data as $item) {
            if (!is_array($item)) {
                continue;
            }

            $url = $this->normalizeRenderableAssetUrl((string)($item['url'] ?? ''), true);
            if ($url === '') {
                continue;
            }

            $caption = $this->sanitizeInline((string)($item['caption'] ?? ''));
            $html .= '<figure class="editorjs-carousel__item">';
            // Release-Prüfung 4.1.0 (PERF, cwv:7): width/height für lokale Uploads gegen Layout-Verschiebung.
            $html .= '<img src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars(self::ownAltText($item), ENT_QUOTES, 'UTF-8') . '"' . $this->getImageDimensionAttributes($url, $item) . $this->getLazyLoadingAttribute() . '>';
            $html .= $this->renderImageFigcaption(
                $caption !== '' && !self::isGeneratedFilenameCaption($caption, $url) ? $caption : '',
                $url,
                'carousel'
            );
            $html .= '</figure>';
        }
        $html .= '</div>';

        return $html;
    }

    /** @param array<string,mixed> $data */
    private function renderColumns(array $data): string
    {
        $columns = is_array($data['cols'] ?? null) ? $data['cols'] : [];
        if ($columns === []) {
            return '';
        }

        $html = '<div class="editorjs-block editorjs-columns editorjs-columns--' . count($columns) . '">';
        foreach ($columns as $column) {
            if (!is_array($column)) {
                continue;
            }
            $html .= '<div class="editorjs-columns__col">' . $this->render($column) . '</div>';
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * @param array<string,mixed> $data
     * @param array<int, array<string,mixed>> $nestedBlocks
     */
    private function renderAccordion(array $data, array $nestedBlocks): string
    {
        $title = $this->sanitizeInline((string)($data['title'] ?? 'Accordion'));
        if ($nestedBlocks === []) {
            $content = $this->renderAccordionDataContent($data);
            if ($content !== '') {
                $open = !empty($data['settings']['defaultExpanded']) || !empty($data['open']) ? ' open' : '';
                return '<div class="editorjs-block editorjs-accordion"><details' . $open . '><summary>' . $title . '</summary><div class="editorjs-accordion__content">' . $content . '</div></details></div>';
            }
        }

        $content = $this->renderBlocks($nestedBlocks);
        if ($content === '') {
            return '';
        }

        $open = !empty($data['settings']['defaultExpanded']) ? ' open' : '';
        return '<div class="editorjs-block editorjs-accordion"><details' . $open . '><summary>' . $title . '</summary><div class="editorjs-accordion__content">' . $content . '</div></details></div>';
    }

    /** @param array<string,mixed> $data */
    private function renderAccordionDataContent(array $data): string
    {
        if (isset($data['content']) && is_array($data['content'])) {
            return $this->render($data['content']);
        }

        if (isset($data['blocks']) && is_array($data['blocks'])) {
            return $this->render(['blocks' => $data['blocks']]);
        }

        $html = $this->sanitizeInline((string)($data['content'] ?? $data['text'] ?? $data['description'] ?? ''));

        return $html !== '' ? '<p>' . $html . '</p>' : '';
    }

    /** @param array<string,mixed> $data */
    private function renderDrawingTool(array $data): string
    {
        $images = is_array($data['canvasImages'] ?? null) ? $data['canvasImages'] : [];
        if ($images === []) {
            return '';
        }

        $html = '<div class="editorjs-block editorjs-drawing">';
        foreach ($images as $image) {
            if (!is_array($image)) {
                continue;
            }

            $src = $this->normalizeRenderableAssetUrl((string)($image['src'] ?? ''), true, true);
            if ($src === '') {
                continue;
            }

            // Release-Prüfung 4.1.0 (PERF, cwv:7): width/height aus den Blockdaten oder für lokale Uploads.
            $html .= '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" alt="Zeichnung"' . $this->getImageDimensionAttributes($src, $image) . $this->getLazyLoadingAttribute() . '>';
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * 4.1.0 (2a): `<picture>` mit AVIF/WebP-Quellen, sofern für die Upload-URL Fassungen existieren
     * (AvifDerivativeService::pictureHtml()); sonst bleibt das `<img>` unverändert.
     */
    private function wrapPicture(string $url, string $imgHtml): string
    {
        try {
            return \CMS\Services\Media\AvifDerivativeService::getInstance()->pictureHtml($url, $imgHtml);
        } catch (\Throwable) {
            return $imgHtml;
        }
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, cwv:7): ` width="…" height="…"` für ein Inhaltsbild, damit der Browser vor dem
     * Dekodieren Platz reserviert. Quellen: positive Maße aus den Blockdaten, sonst getimagesize() der lokalen
     * Upload-Datei (je Request gemerkt). Externe URLs, data:-URLs und nicht lesbare Dateien bleiben ohne Angabe.
     *
     * @param array<string,mixed> $stored
     */
    private function getImageDimensionAttributes(string $url, array $stored = []): string
    {
        $dimensions = self::resolveImageDimensions($url, $stored);

        return $dimensions === null ? '' : ' width="' . $dimensions[0] . '" height="' . $dimensions[1] . '"';
    }

    /**
     * @param array<string,mixed> $stored
     * @return array{0:int,1:int}|null
     */
    public static function resolveImageDimensions(string $url, array $stored = []): ?array
    {
        $actual = self::localImageDimensions($url);
        $storedWidth = $stored['width'] ?? null;
        $storedHeight = $stored['height'] ?? null;
        if (is_numeric($storedWidth) && is_numeric($storedHeight)) {
            $width = (int) $storedWidth;
            $height = (int) $storedHeight;
            if ($width > 0 && $height > 0 && $width <= 20000 && $height <= 20000) {
                // 4.4.1: Wurde die Datei ersetzt, passt das im Block gespeicherte Seitenverhältnis nicht mehr; dann gilt die Datei.
                return $actual === null || abs(($width / $height) / ($actual[0] / $actual[1]) - 1) <= 0.02 ? [$width, $height] : $actual;
            }
        }

        return $actual;
    }

    /** @return array{0:int,1:int}|null Maße einer Datei der Mediathek, null bei fremden Adressen */
    private static function localImageDimensions(string $url): ?array
    {
        $url = trim($url);
        if ($url === '' || str_starts_with(strtolower($url), 'data:')) {
            return null;
        }

        try {
            $local = \CMS\Services\Media\AvifDerivativeService::getInstance()->urlToLocalPath($url);
        } catch (\Throwable) {
            return null;
        }
        if ($local === null) {
            return null;
        }

        $path = $local[0];
        if (array_key_exists($path, self::$imageDimensionCache)) {
            return self::$imageDimensionCache[$path];
        }

        $dimensions = null;
        if (is_file($path) && is_readable($path)) {
            $info = @getimagesize($path);
            if (is_array($info) && (int) ($info[0] ?? 0) > 0 && (int) ($info[1] ?? 0) > 0) {
                $dimensions = [(int) $info[0], (int) $info[1]];
            }
        }

        if (count(self::$imageDimensionCache) >= 512) {
            self::$imageDimensionCache = [];
        }

        return self::$imageDimensionCache[$path] = $dimensions;
    }

    /**
     * @param bool $countsTowardEager Release-Prüfung 4.1.0 (PERF, cwv:6): false für Nebenbilder wie Link-Vorschauen,
     *                                die weder eager laden noch das Eager-Budget verbrauchen.
     */
    private function getLazyLoadingAttribute(bool $countsTowardEager = true): string
    {
        if (!$this->isLazyLoadingEnabled()) {
            return '';
        }

        if (!$countsTowardEager) {
            return ' loading="lazy" decoding="async"';
        }

        $this->renderedImageCount++;
        if ($this->renderedImageCount <= $this->getEagerImageCount()) {
            return self::EAGER_IMAGE_ATTRIBUTES;
        }

        return ' loading="lazy" decoding="async"';
    }

    private function isLazyLoadingEnabled(): bool
    {
        if ($this->lazyLoadingEnabled !== null) {
            return $this->lazyLoadingEnabled;
        }

        try {
            if (function_exists('get_option')) {
                $this->lazyLoadingEnabled = (string) get_option('perf_lazy_loading', '1') !== '0';
                return $this->lazyLoadingEnabled;
            }

            $db = \CMS\Database::instance();
            $value = $db->get_var(
                "SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = 'perf_lazy_loading' LIMIT 1"
            );
            $this->lazyLoadingEnabled = (string) $value !== '0';
        } catch (\Throwable) {
            $this->lazyLoadingEnabled = true;
        }

        return $this->lazyLoadingEnabled;
    }

    private function getEagerImageCount(): int
    {
        if ($this->eagerImageCount !== null) {
            return $this->eagerImageCount;
        }

        try {
            if (function_exists('get_option')) {
                $this->eagerImageCount = max(0, min(5, (int)get_option('perf_lazy_loading_eager_images', '1')));
                return $this->eagerImageCount;
            }

            $db = \CMS\Database::instance();
            $value = $db->get_var(
                "SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = 'perf_lazy_loading_eager_images' LIMIT 1"
            );
            $this->eagerImageCount = max(0, min(5, (int)($value ?? 1)));
        } catch (\Throwable) {
            $this->eagerImageCount = 1;
        }

        return $this->eagerImageCount;
    }

    private function sanitizeInline(string $html): string
    {
        return EditorJsHtmlSanitizer::sanitizeInline($html);
    }

    private function normalizeRenderableAssetUrl(string $url, bool $preferInline = false, bool $allowDataImage = false): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        if ($allowDataImage) {
            $dataImage = EditorJsHtmlSanitizer::sanitizeUrl($url, [], false, true);
            if ($dataImage !== '') {
                return $dataImage;
            }
        }

        try {
            $normalizedUrl = \CMS\Services\MediaDeliveryService::getInstance()->normalizeUrl($url, $preferInline);
        } catch (\Throwable) {
            $normalizedUrl = $url;
        }
        $normalizedUrl = trim($normalizedUrl);

        if ($normalizedUrl === '') {
            return '';
        }

        $absoluteUrl = EditorJsHtmlSanitizer::sanitizeUrl($normalizedUrl, ['http', 'https'], false);
        if ($absoluteUrl !== '') {
            return $absoluteUrl;
        }

        return preg_match('#^/(?:media-file(?:\?|$)|uploads(?:/|$))#', $normalizedUrl) === 1
            ? $normalizedUrl
            : '';
    }

    private function renderMarkdownInline(string $markdown): string
    {
        $markdown = trim($markdown);
        if ($markdown === '') {
            return '';
        }

        $escaped = htmlspecialchars($markdown, ENT_QUOTES, 'UTF-8');
        $placeholders = [];
        $placeholderIndex = 0;

        $escaped = preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^\s\)]+)\)/i',
            function (array $matches) use (&$placeholders, &$placeholderIndex): string {
                $label = $matches[1];
                $href = html_entity_decode($matches[2], ENT_QUOTES, 'UTF-8');
                if (!filter_var($href, FILTER_VALIDATE_URL)) {
                    return $matches[0];
                }

                $key = '@@MDLINK' . $placeholderIndex++ . '@@';
                $placeholders[$key] = '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer">'
                    . $label
                    . '</a>';

                return $key;
            },
            $escaped
        ) ?? $escaped;

        $escaped = preg_replace('/`([^`]+)`/', '<code>$1</code>', $escaped) ?? $escaped;
        $escaped = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $escaped) ?? $escaped;
        $escaped = preg_replace('/__([^_]+)__/', '<strong>$1</strong>', $escaped) ?? $escaped;
        $escaped = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/', '<em>$1</em>', $escaped) ?? $escaped;
        $escaped = preg_replace('/(?<!_)_([^_]+)_(?!_)/', '<em>$1</em>', $escaped) ?? $escaped;

        if ($placeholders !== []) {
            $escaped = strtr($escaped, $placeholders);
        }

        return $escaped;
    }



    private function renderMediaTextContent(string $html): string
    {
        $raw = trim($html);
        if ($raw === '') {
            return '';
        }

        $blockHtml = trim(EditorJsHtmlSanitizer::sanitizeRawBlock($raw));
        if ($blockHtml === '') {
            return '';
        }

        if (preg_match('/<(?:p|div|ul|ol|blockquote|pre|table|h[1-6]|hr)\b/i', $blockHtml) === 1) {
            return $blockHtml;
        }

        $inline = trim($this->sanitizeInline($raw));
        return $inline !== '' ? '<p>' . $inline . '</p>' : '';
    }

    /** Ist die Bildunterschrift nur der Dateiname? Die Ausgabe lässt sie dann weg. Öffentlich für Prüfungen am Inhalt (4.5.0). */
    public static function isGeneratedFilenameCaption(string $caption, string $assetUrl): bool
    {
        $plainCaption = trim(html_entity_decode(strip_tags($caption), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($plainCaption === '' || $assetUrl === '') {
            return false;
        }

        $path = (string) (parse_url($assetUrl, PHP_URL_PATH) ?: $assetUrl);
        $basename = rawurldecode((string) basename($path));
        if ($basename === '' || $basename === '.' || $basename === '..') {
            return false;
        }

        $filename = pathinfo($basename, PATHINFO_FILENAME);
        $candidates = array_filter(array_unique([
            $basename,
            $filename,
            str_replace(['-', '_'], ' ', $filename),
        ]), static fn(string $value): bool => trim($value) !== '');

        $normalizedCaption = self::normalizeFilenameCaptionComparison($plainCaption);
        foreach ($candidates as $candidate) {
            if ($normalizedCaption === self::normalizeFilenameCaptionComparison($candidate)) {
                return true;
            }
        }

        return false;
    }

    private static function normalizeFilenameCaptionComparison(string $value): string
    {
        $value = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $value = preg_replace('/\.[a-z0-9]{2,5}$/iu', '', $value) ?? $value;
        $value = preg_replace('/[-_]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    private function formatFileSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }

        return $bytes . ' B';
    }
}
