<?php
/**
 * Dateiadressen einer Seite, die nicht über die Hauptdomain aufgerufen wurde (4.5.1).
 *
 * Themes, Plugins, Medien und gespeicherte Inhalte bauen Adressen aus SITE_URL. Öffnet jemand dieselbe Website über eine Hub-Domain,
 * eine MultiSites-Domain oder einen anderen Aliasnamen, verweisen Stylesheets, Skripte, Bilder, Schriften und Formulare auf eine
 * fremde Domain. Die CSP ('self') und `Cross-Origin-Resource-Policy: same-site` sperren sie dort, die Seite erscheint ohne Gestaltung.
 *
 * Diese Klasse macht solche Adressen in der fertigen Seite relativ zur aufgerufenen Domain (`https://haupt/x.css` → `/x.css`). Der
 * Host-Header steht dabei nie in der Ausgabe, ein gefälschter Wert kann also keinen Cache vergiften. Canonical, hreflang, Feeds,
 * Links, Open Graph und strukturierte Daten behalten die Hauptdomain. Nur Links in die Administration, den Mitgliederbereich und zum
 * Abmelden bleiben auf der aufgerufenen Domain, denn die Anmeldung gilt nur dort. Dasselbe gilt für die Seite „Cookies und Dienste“
 * (4.5.2): Die Auswahl im Cookie-Banner gehört zur aufgerufenen Domain.
 *
 * @package CMSv2\Core\Http
 */

declare(strict_types=1);

namespace CMS\Http;

if (!defined('ABSPATH')) {
    exit;
}

final class AliasHostRewriter
{
    /** Nächster Kommentar oder nächstes Tag; Anführungszeichen dürfen `>` enthalten. */
    private const string NEXT = '~<(?:!--|([a-z][a-z0-9:-]*+)(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+(>?))~i';
    /** So viele Tags ohne Ende (Anführungszeichen bis zum Schluss offen) darf eine Seite haben; jedes kostet einen Lauf bis ans Ende. */
    private const int MAX_UNCLOSED = 100;
    /** Inhalt ist Text, kein HTML: Was darin wie ein Tag aussieht, bleibt unverändert (bei `style` zählt nur CSS, bei der Importmap jede Adresse). */
    private const array RAW_TEXT = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes'];
    private const string ATTRIBUTES = '~((?:\s|/|(?<=["\']))([^\s"\'>/=]++)\s*+=\s*+)("[^"]*+"|\'[^\']*+\')~';
    private const array LINK_RELS = ['stylesheet', 'icon', 'apple-touch-icon', 'apple-touch-icon-precomposed', 'mask-icon', 'preload', 'modulepreload', 'prefetch', 'manifest'];
    private const array URLS = ['src', 'poster', 'data', 'action', 'formaction', 'data-src', 'data-poster', 'data-bg', 'data-background', 'data-background-image', 'data-cms-icons-full'];
    /**
     * Was nach dem Hostnamen als Pfad der eigenen Website gilt. Der Browser liest auch `\`, `&#47;` und `/` mit Tabulator oder
     * Zeilenumbruch dazwischen als Schrägstrich; aus `https://haupt\fremd.de` würde sonst `/\fremd.de`, also eine fremde Website.
     */
    private const string PATH = '/(?=[a-z0-9_.\~%@:!$\'()*+,;=\x80-\xFF-])';
    private const string SESSION_PATH = '(?:admin|member|logout|(?:[a-z]{2}(?:-[a-z]{2})?/)?(?:cookies|cookie-einstellungen|cookie-settings))(?=[/?#]|$)';
    private const array LISTS = ['srcset', 'imagesrcset', 'data-srcset'];

    public static function process(string $html): string
    {
        if (!defined('CMS_MODE') || !in_array(CMS_MODE, ['web', 'admin'], true) || !defined('SITE_URL')) {
            return $html;
        }

        return self::isAlias((string) ($_SERVER['HTTP_HOST'] ?? ''), (string) SITE_URL) ? self::rewrite($html, (string) SITE_URL) : $html;
    }

    /** Anderer Name oder anderer Port als in der Hauptadresse; beides ist für den Browser eine fremde Herkunft. */
    public static function isAlias(string $requestHost, string $siteUrl): bool
    {
        $site = parse_url($siteUrl);
        $requestHost = strtolower(trim($requestHost));
        if ($requestHost === '' || !is_array($site) || ($site['host'] ?? '') === '') {
            return false;
        }
        // Internationaler Name in SITE_URL: Der Browser sendet ihn als `xn--…`. Ohne Vergleichsmöglichkeit gilt der Aufruf als Hauptdomain.
        if (preg_match('/[^\x00-\x7F]/', $site['host']) === 1) {
            $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($site['host']) : false;
            if ($ascii === false) {
                return false;
            }
            $site['host'] = $ascii;
        }
        $normalize = static fn (string $host): string => rtrim((string) preg_replace('/:(?:80|443)$/', '', $host), '.');

        return $normalize($requestHost) !== $normalize(strtolower($site['host']) . (isset($site['port']) ? ':' . $site['port'] : ''));
    }

    public static function rewrite(string $html, string $siteUrl): string
    {
        $host = (string) (parse_url($siteUrl, PHP_URL_HOST) ?: '');
        if ($host === '' || stripos($html, $host) === false) {
            return $html;
        }
        $port = parse_url($siteUrl, PHP_URL_PORT);
        // Bis zum Ende des Hostnamens, damit `haupt.de.fremd.de` und `haupt.de:8443` fremd bleiben.
        $origin = '(?:https?:)?//' . preg_quote($host, '~') . ($port === null ? '(?::(?:80|443))?' : ':' . (int) $port) . '(?![a-z0-9.:@_-])';
        $session = preg_quote(rtrim((string) (parse_url($siteUrl, PHP_URL_PATH) ?: ''), '/') . '/', '~') . self::SESSION_PATH;

        // Das Ende von Kommentaren und Rohtext sucht strpos(): Ein Ausdruck über den ganzen Block bräche bei Skripten ab etwa 1 MB am
        // Limit von PCRE ab, und die ganze Seite bliebe ohne Umschreibung. Ohne Ende reicht der Block wie im Browser bis zum Schluss.
        $lower = strtolower($html);
        $length = strlen($html);
        $out = '';
        $done = 0;
        $pos = 0;
        $unclosed = 0;
        while ($pos < $length && ($found = preg_match(self::NEXT, $html, $match, PREG_OFFSET_CAPTURE, $pos)) !== 0) {
            if ($found === false) {
                return $html;
            }
            [$tag, $start] = $match[0];
            if (!isset($match[1])) {
                // Ab dem zweiten Zeichen, denn auch `<!-->` ist ein vollständiger Kommentar.
                $end = strpos($html, '-->', $start + 2);
                $pos = $end === false ? $length : $end + 3;
                continue;
            }
            if ($match[2][0] === '') {
                if (++$unclosed > self::MAX_UNCLOSED) {
                    break;
                }
                $pos = $start + 1;
                continue;
            }
            $name = strtolower($match[1][0]);
            $pos = $start + strlen($tag);
            $new = self::tag($tag, $name, $origin, $session);
            if (in_array($name, self::RAW_TEXT, true)) {
                $contentStart = $pos;
                $pos = self::rawTextEnd($lower, $name, $pos, $length);
                $importMap = $name === 'script' && preg_match('~\stype\s*+=\s*+["\']?importmap["\'\s>]~i', $tag) === 1;
                if ($name === 'style' || $importMap) {
                    $tag .= $content = substr($html, $contentStart, $pos - $contentStart);
                    $new .= $importMap ? self::importMap($content, $origin) : self::css($content, $origin);
                }
            }
            if ($new !== $tag) {
                $out .= substr($html, $done, $start - $done) . $new;
                $done = $start + strlen($tag);
            }
        }

        return $done === 0 ? $html : $out . substr($html, $done);
    }

    /** Stelle des schließenden Tags (`</script` mit Leerraum, `/` oder `>` danach), sonst das Ende der Seite. */
    private static function rawTextEnd(string $lower, string $name, int $pos, int $length): int
    {
        $close = '</' . $name;
        while (($pos = strpos($lower, $close, $pos)) !== false) {
            $after = $pos + strlen($close);
            if ($after >= $length || strpos(" \t\n\f\r/>", $lower[$after]) !== false) {
                return $pos;
            }
            $pos = $after;
        }

        return $length;
    }

    private static function tag(string $tag, string $name, string $origin, string $session): string
    {
        if (preg_match('~' . $origin . '~i', $tag) !== 1) {
            return $tag;
        }
        $loadingHref = in_array($name, ['use', 'image', 'feimage'], true) || ($name === 'link' && self::isLoadingLink($tag));

        return preg_replace_callback(self::ATTRIBUTES, static function (array $match) use ($name, $origin, $session, $loadingHref): string {
            [$all, $lead, $attribute, $quoted] = $match;
            $attribute = strtolower($attribute);
            $value = substr($quoted, 1, -1);
            if (in_array($attribute, self::URLS, true) || (in_array($attribute, ['href', 'xlink:href'], true) && $loadingHref)
                || preg_match('/^data-(?:[a-z0-9-]+-)?(?:endpoint|ajax|api)(?:-url)?$/', $attribute) === 1) {
                $new = preg_replace('~^\s*+' . $origin . '(?:' . self::PATH . '|/?+(?=[?#]|$))~iD', '/', $value) ?? $value;
            } elseif (in_array($attribute, self::LISTS, true)) {
                // Ein Komma ohne Leerraum trennt nur nach einer Angabe wie `1x`, sonst gehört es zur Adresse (Bilddienste).
                $new = preg_replace('~(^\s*+|,\s++|\s[0-9.]++[wxh],)' . $origin . self::PATH . '~i', '$1/', $value) ?? $value;
            } elseif ($name === 'a' && $attribute === 'href') {
                $new = preg_replace('~^\s*+' . $origin . '(?=' . $session . ')~iD', '', $value) ?? $value;
            } elseif ($attribute === 'style') {
                $new = self::css($value, $origin);
            } else {
                return $all;
            }

            return $lead . $quoted[0] . $new . $quoted[0];
        }, $tag) ?? $tag;
    }

    private static function isLoadingLink(string $tag): bool
    {
        preg_match_all(self::ATTRIBUTES, $tag, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if (strtolower($match[2]) === 'rel') {
                $rels = preg_split('/\s+/', strtolower(trim(substr($match[3], 1, -1)))) ?: [];

                return array_intersect($rels, self::LINK_RELS) !== [] && !in_array('canonical', $rels, true);
            }
        }

        return false;
    }

    private static function css(string $css, string $origin): string
    {
        return preg_replace('~(url\(\s*+(?:"|\'|&quot;|&\#0?39;)?|@import\s++(?:"|\'))' . $origin . self::PATH . '~i', '$1/', $css) ?? $css;
    }

    /** Skriptmodule lädt der Browser unter den Adressen der Importmap; ohne Umschreibung sperrt die CSP sie. */
    private static function importMap(string $json, string $origin): string
    {
        return preg_replace('~"' . $origin . self::PATH . '~i', '"/', $json) ?? $json;
    }
}
