<?php
/**
 * Links in einem gespeicherten Inhalt finden und ersetzen (4.4.0, V44-15): Editor.js-JSON, HTML, Einstellungen von Hub-Sites.
 *
 * Suchen und Ersetzen laufen über denselben Weg, damit nur ersetzt wird, was der Bericht auch zeigt. Geschrieben wird nur an den
 * Stellen mit neuer Adresse, alles andere bleibt Byte für Byte stehen (4.5.1). Welche Angaben ein Link sind, richtet sich nach der
 * Ausgabe im `EditorJsRenderer`.
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

use CMS\Http\Client;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\EditorJs\EmbedConsent;

if (!defined('ABSPATH')) {
    exit;
}

final class LinkWalker
{
    /** Block Editor: `url` ist nur bei der Schaltfläche ein Link, sonst eine Bild- oder Videoadresse. */
    public const CONTENT = 'content';
    /** Karten und Einstellungen einer Hub-Site: jedes Feld `url`, `actionUrl`, `…_url` und `…_link` ist ein Link. */
    public const SETTINGS = 'settings';

    private const URL_LINK_BLOCKS = ['button'];
    private const FILE_KEYS = ['url', 'src', 'file', 'poster'];
    /** Blöcke, die nur diese Felder als HTML ausgeben. Alles andere erscheint als Quelltext und bleibt unangetastet. */
    private const HTML_FIELDS = [
        'code' => [],
        'terminal' => ['title'],
        'codeTabs' => ['title'],
        'mermaid' => ['title', 'caption'],
        'apiEndpoint' => ['summary', 'auth'],
        'changelog' => ['title'],
    ];
    /** Felder für die Quelle eines Bilds; wie in der Ausgabe zählt nur das erste gesetzte. */
    private const IMAGE_SOURCES = ['sourceUrl', 'source_url', 'imageSource', 'source'];
    /** Listen eines Galerieblocks, die auch reine Adressen enthalten dürfen. */
    private const GALLERY_LISTS = ['images', 'items', 'files', 'gallery', 'urls'];
    /** Elemente, deren Inhalt der Browser nicht als HTML liest. */
    private const RAW_TEXT = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes'];
    private const MAX_DEPTH = 32;
    /** Jedes Tag ohne Ende kostet einen Blick bis zum Schluss des Textes; mehr davon hat kein brauchbarer Inhalt. */
    private const MAX_OPEN_TAGS = 10;

    /** @param \Closure(string $url, string $text): ?string $visit neue Adresse oder null */
    private function __construct(private readonly \Closure $visit, private readonly string $mode)
    {
    }

    /** @param \Closure(string $url, string $text): ?string $visit neue Adresse oder null */
    public static function walk(string $value, \Closure $visit, string $mode = self::CONTENT): string
    {
        return trim($value) === '' ? $value : (new self($visit, $mode))->text($value, 0);
    }

    /**
     * Links der Form `[Text](https://…)`, wie Versionslisten und Formulartexte sie ausgeben (4.5.1).
     *
     * @param \Closure(string $url, string $text): ?string $visit neue Adresse oder null
     * @param bool $paths auch Pfade dieser Website; sonst zeigt die Ausgabe nur vollständige Adressen als Link
     */
    public static function walkMarkdown(string $value, \Closure $visit, bool $paths = false): string
    {
        return (new self($visit, self::CONTENT))->markdown($value, $paths);
    }

    private function text(string $value, int $depth): string
    {
        $trimmed = ltrim($value);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            $decoded = json_decode($value);
            if (is_object($decoded) || is_array($decoded)) {
                $changes = [];
                $this->node($decoded, '', $depth + 1, [], $changes);

                return $changes !== [] ? self::spliceJson($value, $changes) : $value;
            }
        }

        return $this->html($value);
    }

    /**
     * @param list<int|string> $path Weg zu diesem Knoten
     * @param list<array{0: list<int|string>, 1: string}> $changes Weg und neuer Text
     */
    private function node(object|array $node, string $block, int $depth, array $path, array &$changes): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }
        $fields = (array) $node;
        // `name` allein macht noch keinen Block: Einstellungen haben auch ein Feld, das so heißt.
        $type = is_object($node) && isset($fields['data']) ? EditorJsContentNormalizer::blockType($fields) : '';
        if ($type !== '' && (is_object($fields['data']) || is_array($fields['data']))) {
            $this->blockData((array) $fields['data'], $type, $depth + 1, [...$path, 'data'], $changes);
            unset($fields['data']);
        }
        $this->fields($fields, $type !== '' ? $type : $block, $depth, $path, $changes);
    }

    /**
     * @param array<int|string, mixed> $fields
     * @param list<int|string> $path
     * @param list<array{0: list<int|string>, 1: string}> $changes
     */
    private function fields(array $fields, string $block, int $depth, array $path, array &$changes): void
    {
        foreach ($fields as $key => $value) {
            if (is_object($value) || is_array($value)) {
                $this->node($value, $block, $depth + 1, [...$path, $key], $changes);
            } elseif (is_string($value) && $value !== '') {
                self::note($changes, [...$path, $key], $value, $this->field((string) $key, $value, $block, $depth, $fields));
            }
        }
    }

    /**
     * Felder eines Blocks, deren Bedeutung vom Blocktyp abhängt; der Rest läuft wie jedes andere Feld.
     *
     * @param array<int|string, mixed> $data
     * @param list<int|string> $path
     * @param list<array{0: list<int|string>, 1: string}> $changes
     */
    private function blockData(array $data, string $type, int $depth, array $path, array &$changes): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }
        if ($type === 'changelog') {
            foreach ((array) ($data['items'] ?? []) as $index => $item) {
                if (is_string($item)) {
                    self::note($changes, [...$path, 'items', $index], $item, $this->markdown($item, false));
                }
            }
        }
        if ($type === 'image' || $type === 'embed') {
            // Eine Einbettung mit freigegebenem Anbieter ist ein Video oder eine Karte, jede andere gibt die Website als Link aus.
            $keys = $type === 'image' ? self::IMAGE_SOURCES : ['source', 'embed'];
            $isLink = $type === 'image' || EmbedConsent::resolve(is_string($data['embed'] ?? null) ? trim($data['embed']) : '') === null;
            $key = array_values(array_filter($keys, static fn (string $key): bool => isset($data[$key])))[0] ?? '';
            if ($isLink && is_string($data[$key] ?? null) && preg_match('#^\s*https?://#i', $data[$key]) === 1) {
                self::note($changes, [...$path, $key], $data[$key], $this->visitAbsolute($data[$key], (string) (is_string($data['caption'] ?? null) ? $data['caption'] : '')));
            }
            $data = array_diff_key($data, array_flip($keys));
        }
        if ($type === 'linkTool' && is_string($data['link'] ?? null) && $data['link'] !== '') {
            self::note($changes, [...$path, 'link'], $data['link'], $this->visitAbsolute($data['link'], self::label($data)));
            unset($data['link']);
        }
        if ($type === 'imageGallery') {
            $this->gallery($data, $depth + 1, $path, $changes);
        }
        if (isset(self::HTML_FIELDS[$type])) {
            $data = array_intersect_key($data, array_flip(self::HTML_FIELDS[$type]));
        }
        $this->fields($data, $type, $depth, $path, $changes);
    }

    /**
     * Reine Adressen in den Listen einer Galerie. `urls` wiederholt meist die Bilder: Eine Wiederholung zählt nicht doppelt, zieht beim
     * Ersetzen aber mit, sonst käme das alte Bild zurück.
     *
     * @param array<int|string, mixed> $data
     * @param list<int|string> $path
     * @param list<array{0: list<int|string>, 1: string}> $changes
     */
    private function gallery(array &$data, int $depth, array $path, array &$changes): void
    {
        $known = [];
        foreach (self::GALLERY_LISTS as $list) {
            foreach (is_array($data[$list] ?? null) ? $data[$list] : [] as $index => $item) {
                if (is_object($item)) {
                    // Zählt über die übliche Suche in den Feldern; hier nur merken, wohin die Adresse zeigt.
                    $before = count($changes);
                    $this->node($item, 'imageGallery', $depth, [...$path, $list, $index], $changes);
                    $url = $item->file->url ?? $item->url ?? $item->src ?? '';
                    if (is_string($url) && $url !== '') {
                        $known[$url] ??= $url;
                        foreach (array_slice($changes, $before) as [$changed, $new]) {
                            if (in_array(end($changed), ['url', 'src'], true)) {
                                $known[$url] = $new;
                            }
                        }
                    }
                } elseif (is_string($item) && $item !== '') {
                    $known[$item] ??= LinkTarget::parse($item)?->kind === LinkTarget::FILE ? $this->visit($item, '') : $item;
                    self::note($changes, [...$path, $list, $index], $item, $known[$item]);
                }
            }
            unset($data[$list]);
        }
    }

    /** @param array<int|string, mixed> $owner Felder daneben, aus denen die Bezeichnung stammt */
    private function field(string $key, string $value, string $block, int $depth, array $owner): string
    {
        if (str_ends_with($key, '_json')) {
            return $this->text($value, $depth);
        }
        // Ein Block in einem Text der Hub-Site folgt den Regeln des Editors.
        $settings = $this->mode === self::SETTINGS && $block === '';
        $isLink = $key === 'link' || $key === 'href' || str_ends_with($key, '_link') || str_ends_with($key, '_href')
            || ($key === 'url' && ($settings || in_array($block, self::URL_LINK_BLOCKS, true)))
            || ($settings && ($key === 'actionUrl' || str_ends_with($key, '_url')));
        if ($isLink) {
            return $this->visit($value, self::label($owner));
        }
        // Eigene Dateien (Bilder, Videos, Anhänge) werden im Dateisystem geprüft; fremde Bildadressen sind keine Links.
        if (in_array($key, self::FILE_KEYS, true) && LinkTarget::parse($value)?->kind === LinkTarget::FILE) {
            return $this->visit($value, '');
        }

        return $this->html($value);
    }

    /** @param array<int|string, mixed> $owner */
    private static function label(array $owner): string
    {
        foreach (['actionLabel', 'title', 'label', 'text', 'name'] as $candidate) {
            if (is_string($owner[$candidate] ?? null) && $owner[$candidate] !== '') {
                return $owner[$candidate];
            }
        }

        return '';
    }

    /**
     * Zerlegt HTML wie ein Browser: Tag für Tag, darin Attribut für Attribut. So zählt nur ein echtes `href`, kein Text in einem anderen
     * Attribut, und Angaben ohne Anführungszeichen gehen mit. Kommentare und Skripte bleiben unberührt.
     */
    private function html(string $html): string
    {
        if (stripos($html, '<a') === false && stripos($html, '<img') === false) {
            return $html;
        }

        $edits = [];
        $at = 0;
        $open = 0;
        while (($at = strpos($html, '<', $at)) !== false) {
            if (substr_compare($html, '<!--', $at, 4) === 0) {
                $at = self::commentEnd($html, $at + 4);
                continue;
            }
            if (preg_match('~\G<([a-z][^ \t\r\n\f/>]*+)~i', $html, $match, 0, $at) !== 1) {
                $at++;
                continue;
            }
            $at += strlen($match[0]);
            $name = strtolower($match[1]);
            $wanted = match ($name) {
                'a' => 'href',
                'img' => 'src',
                default => '',
            };
            $tag = self::attribute($html, $at, $wanted);
            if ($tag === null) {
                // Das Tag endet nicht: weiter hinter seinem Namen.
                if (++$open >= self::MAX_OPEN_TAGS) {
                    break;
                }
                continue;
            }
            [$at, $value] = $tag;
            if (in_array($name, self::RAW_TEXT, true)) {
                $close = stripos($html, '</' . $name, $at);
                $at = $close !== false ? $close : strlen($html);
                continue;
            }
            if ($value === null) {
                continue;
            }
            [$start, $length, $quote] = $value;
            $url = html_entity_decode(substr($html, $start, $length), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($name === 'img') {
                $new = LinkTarget::parse($url)?->kind === LinkTarget::FILE ? $this->visit($url, '') : $url;
            } else {
                $rest = substr($html, $at, 404);
                $new = $this->visit($url, substr($rest, 0, (int) stripos($rest, '</a>')));
            }
            if ($new !== $url) {
                $edits[] = [$start, $length, $quote . htmlspecialchars($new, ENT_QUOTES, 'UTF-8') . $quote];
            }
        }

        return self::splice($html, $edits);
    }

    /**
     * Liest die Attribute eines Tags ab `$at`.
     *
     * @return array{0: int, 1: array{0: int, 1: int, 2: string}|null}|null Stelle hinter dem Tag und das erste Attribut `$wanted` als
     *     Anfang, Länge und das Anführungszeichen, das beim Schreiben dazugehört; null = das Tag endet nicht
     */
    private static function attribute(string $html, int $at, string $wanted): ?array
    {
        $found = null;
        while (preg_match('~\G[ \t\r\n\f/]*+(?:(>)|([^ \t\r\n\f/>][^ \t\r\n\f/>=]*+)(?:[ \t\r\n\f]*+=[ \t\r\n\f]*+(?:"([^"]*+)"|\'([^\']*+)\'|([^ \t\r\n\f"\'>][^ \t\r\n\f>]*+)|(?=>)))?+)~', $html, $match, PREG_OFFSET_CAPTURE, $at) === 1) {
            $at = $match[0][1] + strlen($match[0][0]);
            if ($match[1][1] >= 0) {
                return [$at, $found];
            }
            // Ein Wert, dessen Anführungszeichen fehlt, reicht im Browser bis zum Ende des Textes.
            if (!isset($match[3]) && preg_match('~\G[ \t\r\n\f]*+=[ \t\r\n\f]*+["\']~', $html, $open, 0, $at) === 1) {
                return null;
            }
            if ($found !== null || $wanted === '' || strcasecmp($match[2][0], $wanted) !== 0 || count($match) < 4) {
                continue;
            }
            [$value, $start] = $match[count($match) - 1];
            $bare = isset($match[5]);
            // Reste von maskiertem JSON (`href=\"…\"`) sind keine Adresse.
            if (!$bare || preg_match('/^\\\\["\']/', $value) !== 1) {
                $found = [$start, strlen($value), $bare ? '"' : ''];
            }
        }

        return null;
    }

    /** Stelle hinter dem Kommentar, der vor `$at` beginnt. */
    private static function commentEnd(string $html, int $at): int
    {
        if (preg_match('~\G-?>~', $html, $match, 0, $at) === 1) {
            return $at + strlen($match[0]);
        }
        $end = strpos($html, '-->', $at);

        return $end !== false ? $end + 3 : strlen($html);
    }

    private function markdown(string $value, bool $paths): string
    {
        if (!str_contains($value, '](')) {
            return $value;
        }
        $edits = [];
        preg_match_all($paths ? '~\[([^\]]{1,200})\]\(((?:https?://|/)[^\s)"<>]++)\)~i' : '~\[([^\]]+)\]\((https?://[^\s)]++)\)~i', $value, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as [, [$label], [$url, $start]]) {
            $new = $paths ? $this->visit($url, $label) : $this->visitAbsolute($url, $label);
            if ($new !== $url) {
                // Eine schließende Klammer oder ein Leerzeichen würde den Link vorzeitig beenden.
                $edits[] = [$start, strlen($url), str_replace([')', ' '], ['%29', '%20'], $new)];
            }
        }

        return self::splice($value, $edits);
    }

    /** Für Felder, die nur eine vollständige Adresse ausgeben: Ein Pfad dieser Website bekommt ihren Host. */
    private function visitAbsolute(string $url, string $text): string
    {
        $new = $this->visit($url, $text);
        if ($new === $url || !str_starts_with($new, '/')) {
            return $new;
        }
        $origin = preg_match('#^https?://[^/?\#]+#i', (string) SITE_URL, $match) === 1 ? $match[0] : '';

        return Client::asciiUrl(str_starts_with($new, '//') ? 'https:' . $new : $origin . $new);
    }

    private function visit(string $url, string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return ($this->visit)($url, mb_substr($text, 0, 150)) ?? $url;
    }

    /**
     * @param list<array{0: list<int|string>, 1: string}> $changes
     * @param list<int|string> $path
     */
    private static function note(array &$changes, array $path, string $old, string $new): void
    {
        if ($new !== $old) {
            $changes[] = [$path, $new];
        }
    }

    /**
     * Ersetzt einzelne Texte im gespeicherten JSON, ohne den Rest neu zu schreiben: Zahlen, Leerzeichen und Maskierungen bleiben.
     *
     * @param list<array{0: list<int|string>, 1: string}> $changes
     */
    private static function spliceJson(string $json, array $changes): string
    {
        // Dasselbe JSON, in dem jeder Text durch seine laufende Nummer ersetzt ist: Der Weg führt so zur Stelle im Original.
        $texts = [];
        $numbered = preg_replace_callback('~"(?:[^"\\\\]++|\\\\.)*+"([ \t\r\n]*+:)?~s', static function (array $match) use (&$texts): string {
            if (($match[1][0] ?? '') !== '') {
                return $match[0][0];
            }
            $texts[] = [$match[0][1], $match[0][0]];

            return '"' . (count($texts) - 1) . '"';
        }, $json, -1, $count, PREG_OFFSET_CAPTURE);
        $index = $numbered !== null ? json_decode($numbered) : null;
        $edits = [];
        foreach ($changes as [$path, $new]) {
            $number = $index;
            foreach ($path as $key) {
                $number = is_object($number) ? ($number->{$key} ?? null) : ($number[$key] ?? null);
            }
            if (!is_string($number) || !isset($texts[(int) $number])) {
                throw new \RuntimeException('Die Fundstelle ließ sich im gespeicherten Text nicht zuordnen.');
            }
            [$start, $literal] = $texts[(int) $number];
            $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_LINE_TERMINATORS;
            $flags |= str_contains($literal, '\/') ? 0 : JSON_UNESCAPED_SLASHES;
            $flags |= preg_match('/\\\\u[0-9a-f]{4}/i', $literal) === 1 && preg_match('/[\x80-\xFF]/', $literal) !== 1 ? 0 : JSON_UNESCAPED_UNICODE;
            $edits[] = [$start, strlen($literal), (string) json_encode($new, $flags)];
        }

        return self::splice($json, $edits);
    }

    /** @param list<array{0: int, 1: int, 2: string}> $edits Anfang, Länge, neuer Text */
    private static function splice(string $text, array $edits): string
    {
        usort($edits, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $result = '';
        $at = 0;
        foreach ($edits as [$start, $length, $new]) {
            $result .= substr($text, $at, $start - $at) . $new;
            $at = $start + $length;
        }

        return $edits === [] ? $text : $result . substr($text, $at);
    }
}
