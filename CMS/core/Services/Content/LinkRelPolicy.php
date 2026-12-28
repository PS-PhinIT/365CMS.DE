<?php
/**
 * Eine Quelle für Link-Beziehungen (`rel`) und für die Frage „Ist dieser Link extern?“ (4.3.5, L-01/L-02).
 *
 * - `ALLOWED_REL` ist die einzige Liste erlaubter `rel`-Werte. Sie gilt für den Editor.js-Sanitizer beim Speichern und
 *   Rendern (`EditorJsHtmlSanitizer`), für den HTMLPurifier (`PurifierService`, `Attr.AllowedRel`) und – als gleich
 *   lautende Kopie `CMS_ALLOWED_REL` – für den Client-Sanitizer in `assets/js/editor-init.js`.
 * - `normalizeRel()` ist die Normalisierung der Sanitizer: erlaubte Tokens klein, ohne Dubletten, in der Reihenfolge der
 *   Eingabe; bei `target="_blank"` werden `noopener noreferrer` hinten ergänzt. Keine Sortierung, damit gespeicherte
 *   Inhalte byte-gleich rendern.
 * - `ensureTokens()` ergänzt Tokens an einem fertigen `rel`-Wert, ohne vorhandene zu entfernen oder umzustellen
 *   (Linkregel beim Ausgeben, siehe `SponsoredLinkPolicy`).
 * - `isExternal()` ist die verbindliche Hosterkennung beim Rendern: nur `http`, `https` und protokollrelative URLs
 *   (`//host`) können extern sein; `mailto:`, `tel:`, Anker und relative Pfade nie. Verglichen wird der Hostname
 *   (ohne Port, wie `PurifierService::isForeignUrl`) mit dem Host aus `SITE_URL` und aus `cms_runtime_base_url()`.
 *   `www.` wird nicht gleichgesetzt.
 * - `transformAnchors()` parst fertiges HTML einmal mit dem HTML5-Parser (`Dom\HTMLDocument`) und ändert nur `rel` an
 *   `<a href>`. Ändert sich kein Link, kommt der Eingabestring unverändert zurück.
 *
 * @package CMSv2\Core\Services\Content
 */

declare(strict_types=1);

namespace CMS\Services\Content;

if (!defined('ABSPATH')) {
    exit;
}

final class LinkRelPolicy
{
    /**
     * Erlaubte `rel`-Werte (D435-03). Gleiche Liste in `assets/js/editor-init.js` (`CMS_ALLOWED_REL`).
     * `follow` und `dofollow` sind keine Linktypen und fallen weg (D435-04).
     */
    public const ALLOWED_REL = [
        'nofollow',
        'sponsored',
        'ugc',
        'noopener',
        'noreferrer',
        'external',
        'author',
        'bookmark',
        'license',
        'tag',
    ];

    /** Werte, die Suchmaschinen eine Linkbeziehung mitteilen (Panel: „Beziehung“). */
    public const SEO_TOKENS = ['nofollow', 'sponsored', 'ugc'];

    /** Pflichtwerte bei `target="_blank"`. */
    public const BLANK_TOKENS = ['noopener', 'noreferrer'];

    private const HTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';

    /** @var list<string>|null */
    private static ?array $siteHosts = null;

    /**
     * Normalisiert einen `rel`-Wert aus Benutzereingaben: nur Tokens aus `ALLOWED_REL`, klein geschrieben, ohne
     * Dubletten, Reihenfolge der Eingabe; bei `$blankTarget` werden fehlende `noopener noreferrer` angehängt.
     */
    public static function normalizeRel(string $rel, bool $blankTarget = false): string
    {
        $tokens = [];
        foreach (preg_split('/\s+/', strtolower(trim($rel))) ?: [] as $token) {
            if ($token !== '' && in_array($token, self::ALLOWED_REL, true) && !in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        }

        if ($blankTarget) {
            foreach (self::BLANK_TOKENS as $requiredToken) {
                if (!in_array($requiredToken, $tokens, true)) {
                    $tokens[] = $requiredToken;
                }
            }
        }

        return implode(' ', $tokens);
    }

    /**
     * Linkbeziehung eines Blocks mit eigener URL (`button`, `linkTool`: `data.rel`, L-07, D435-20): nur Werte aus
     * `SEO_TOKENS`, klein, ohne Dubletten, in der Reihenfolge der Eingabe. Leer, wenn nichts Erlaubtes übrig bleibt.
     */
    public static function blockRel(mixed $rel): string
    {
        if (is_array($rel)) {
            $rel = implode(' ', array_filter($rel, 'is_string'));
        }
        if (!is_string($rel)) {
            return '';
        }

        $tokens = [];
        foreach (preg_split('/\s+/', strtolower(trim($rel))) ?: [] as $token) {
            if (in_array($token, self::SEO_TOKENS, true) && !in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        }

        return implode(' ', $tokens);
    }

    /**
     * Hängt fehlende Tokens an einen vorhandenen `rel`-Wert an. Vorhandene Tokens bleiben in Reihenfolge und
     * Schreibweise erhalten (Vergleich ohne Groß-/Kleinschreibung); nur Tokens aus `ALLOWED_REL` werden ergänzt.
     * Fehlt nichts, kommt `$rel` unverändert zurück. Zweimal angewendet ergibt dasselbe wie einmal.
     *
     * @param list<string> $tokens
     */
    public static function ensureTokens(string $rel, array $tokens): string
    {
        $existing = preg_split('/[\t\n\f\r ]+/', trim($rel, "\t\n\f\r ")) ?: [];
        $existing = array_values(array_filter($existing, static fn (string $token): bool => $token !== ''));
        $present = array_map('strtolower', $existing);
        $added = false;

        foreach ($tokens as $token) {
            $token = strtolower(trim((string) $token));
            if ($token === '' || !in_array($token, self::ALLOWED_REL, true) || in_array($token, $present, true)) {
                continue;
            }
            $existing[] = $token;
            $present[] = $token;
            $added = true;
        }

        return $added ? implode(' ', $existing) : $rel;
    }

    /**
     * Ist `$href` ein Link auf einen fremden Host? Nur `http`, `https` und protokollrelative URLs können extern sein.
     * Entities werden vorher aufgelöst, Tab/Zeilenumbruch entfernt und `\` wie `/` behandelt (wie Browser bei
     * http(s)). Eine http(s)-URL ohne erkennbaren Host gilt vorsichtshalber als extern.
     */
    public static function isExternal(string $href): bool
    {
        $url = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $url = str_replace(["\t", "\n", "\r"], '', $url);
        $url = trim($url, "\x00..\x20");
        if ($url === '') {
            return false;
        }

        $url = str_replace('\\', '/', $url);
        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        }

        if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $url, $match) !== 1) {
            return false;
        }
        if (!in_array(strtolower($match[1]), ['http', 'https'], true)) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        $host = is_string($host) ? self::normalizeHost($host) : '';
        if ($host === '') {
            return true;
        }

        return !in_array($host, self::siteHosts(), true);
    }

    /**
     * Hostnamen der eigenen Installation (klein, ohne Port): `SITE_URL` und `cms_runtime_base_url()`.
     *
     * @return list<string>
     */
    public static function siteHosts(): array
    {
        if (self::$siteHosts !== null) {
            return self::$siteHosts;
        }

        $candidates = [];
        if (defined('SITE_URL')) {
            $candidates[] = (string) SITE_URL;
        }
        if (function_exists('cms_runtime_base_url')) {
            try {
                $candidates[] = (string) \cms_runtime_base_url();
            } catch (\Throwable) {
                // SITE_URL genügt.
            }
        }

        $hosts = [];
        foreach ($candidates as $candidate) {
            $host = parse_url(trim($candidate), PHP_URL_HOST);
            $host = is_string($host) ? self::normalizeHost($host) : '';
            if ($host !== '') {
                $hosts[$host] = true;
            }
        }

        return self::$siteHosts = array_keys($hosts);
    }

    /** Leert den Host-Cache (Tests, geänderte Laufzeitumgebung). */
    public static function resetSiteHosts(): void
    {
        self::$siteHosts = null;
    }

    /**
     * Ruft `$callback(string $href, string $rel, string $target): ?string` für jedes HTML-`<a href>` im Fragment auf.
     * Gibt der Callback einen anderen Wert als `$rel` zurück, wird `rel` gesetzt (leerer String entfernt es);
     * `null` lässt den Link unverändert. Ändert sich kein Link, kommt `$html` byte-gleich zurück. Sonst wird das
     * Fragment mit dem HTML5-Serializer neu geschrieben (z. B. `open=""` an booleschen Attributen).
     *
     * @param callable(string, string, string): ?string $callback
     */
    public static function transformAnchors(string $html, callable $callback): string
    {
        if ($html === '' || stripos($html, '<a') === false || !class_exists(\Dom\HTMLDocument::class)) {
            return $html;
        }

        try {
            $document = \Dom\HTMLDocument::createFromString(
                '<!DOCTYPE html><html><head></head><body></body></html>',
                LIBXML_NOERROR
            );
            $body = $document->body;
            if ($body === null) {
                return $html;
            }
            // Fragment-Parser mit <body> als Kontext: verirrte </div>, </body> o. Ä. verlassen den Container nicht.
            $source = self::parseableHtml($html);
            $body->innerHTML = $source;

            $changed = $source !== $html;
            foreach ($body->getElementsByTagName('a') as $anchor) {
                if ($anchor->namespaceURI !== self::HTML_NAMESPACE || !$anchor->hasAttribute('href')) {
                    continue;
                }

                $rel = (string) $anchor->getAttribute('rel');
                $newRel = $callback(
                    (string) $anchor->getAttribute('href'),
                    $rel,
                    (string) $anchor->getAttribute('target')
                );
                if ($newRel === null || $newRel === $rel) {
                    continue;
                }

                if ($newRel === '') {
                    $anchor->removeAttribute('rel');
                } else {
                    $anchor->setAttribute('rel', $newRel);
                }
                $changed = true;
            }

            return $changed ? $body->innerHTML : $html;
        } catch (\Throwable) {
            return $html;
        }
    }

    /**
     * Fügt hinter jedem HTML-`<a href>` ein `<span class="$class">Text</span>` ein, für das `$callback(string $href,
     * string $rel): ?string` einen Text liefert (`null`/`''` = nichts). Steht dort schon ein solches `<span>`, bleibt der
     * Link unverändert (idempotent). Ohne Einfügung kommt `$html` byte-gleich zurück. Text wird als Textknoten gesetzt.
     *
     * @param callable(string, string): ?string $callback
     */
    public static function insertAfterAnchors(string $html, string $class, callable $callback): string
    {
        if ($html === '' || $class === '' || stripos($html, '<a') === false || !class_exists(\Dom\HTMLDocument::class)) {
            return $html;
        }

        try {
            $document = \Dom\HTMLDocument::createFromString(
                '<!DOCTYPE html><html><head></head><body></body></html>',
                LIBXML_NOERROR
            );
            $body = $document->body;
            if ($body === null) {
                return $html;
            }
            $source = self::parseableHtml($html);
            $body->innerHTML = $source;

            $changed = $source !== $html;
            foreach (iterator_to_array($body->getElementsByTagName('a'), false) as $anchor) {
                if ($anchor->namespaceURI !== self::HTML_NAMESPACE || !$anchor->hasAttribute('href')) {
                    continue;
                }
                $text = $callback((string) $anchor->getAttribute('href'), (string) $anchor->getAttribute('rel'));
                if ($text === null || $text === '') {
                    continue;
                }
                $next = $anchor->nextElementSibling;
                if ($next !== null && $next->localName === 'span' && $next->classList->contains($class)) {
                    continue;
                }

                $marker = $document->createElement('span');
                $marker->setAttribute('class', $class);
                $marker->textContent = $text;
                $anchor->after($document->createTextNode(' '), $marker);
                $changed = true;
            }

            return $changed ? $body->innerHTML : $html;
        } catch (\Throwable) {
            return $html;
        }
    }

    /**
     * Zu tief verschachteltes HTML (geschätzt über `HtmlNestingGuard::MAX_DEPTH`) würde den HTML5-Parser Sekunden
     * kosten (Audit 4.3.6, XSS-01). Es wird vorher wohlgeformt neu geschrieben (Elemente unterhalb von Ebene 256
     * entfallen, ihr Text bleibt; Kommentare und Rohtext-Elemente wie `<script>` entfallen) und immer in dieser Form
     * zurückgegeben: So bleibt kein Link ohne die Regel stehen, auch keiner unterhalb der Grenze (er wird zu Text).
     */
    private static function parseableHtml(string $html): string
    {
        return HtmlNestingGuard::exceeds($html)
            ? HtmlNestingGuard::rebuild($html, intdiv(HtmlNestingGuard::MAX_DEPTH, 2))
            : $html;
    }

    private static function normalizeHost(string $host): string
    {
        return trim(strtolower(trim($host)), '.');
    }
}
