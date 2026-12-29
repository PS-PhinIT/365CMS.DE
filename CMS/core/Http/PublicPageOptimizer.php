<?php
declare(strict_types=1);

namespace CMS\Http;

use CMS\Auth;
use CMS\Logger;
use CMS\Services\AssetOptimizerService;
use CMS\Services\OptionStore;
use CMS\Services\Performance\CriticalCssService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Letzter Schritt vor dem Senden einer öffentlichen Theme-Seite (4.4.0, V44-08 und V50-64).
 *
 * `ThemeManager::render()` ruft {@see prepare()} auf, der Ausgabepuffer des {@see InlineStyleRewriter} danach {@see process()} mit
 * dem fertigen Dokument. Je nach Einstellung: Stylesheets verkleinern, kritisches CSS, verzögerte Skripte, Lazy Loading für alle
 * Bilder, Rahmen und Videos sowie Vorab-Laden von Links. Admin, Mitgliederbereich, Feeds und APIs laufen nicht hier durch.
 */
final class PublicPageOptimizer
{
    public const OPTIONS = [
        'perf_minify_css' => '0',
        'perf_lazy_loading' => '1',
        'perf_lazy_loading_eager_images' => '1',
        'perf_critical_css' => '0',
        'perf_critical_css_themes' => '',
        'perf_delay_js' => '',
        'perf_delay_js_timeout' => '5',
        'perf_prefetch' => '0',
    ];
    /** Dieses Theme ist geprüft; andere brauchen eine Freigabe in den Einstellungen. */
    public const RELEASED_THEME = 'cms-default';

    private const TAG = '/\G<([a-zA-Z][a-zA-Z0-9:-]*+)((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/';
    private const RAW_ELEMENTS = ['script', 'style', 'textarea', 'title', 'xmp', 'noembed', 'noframes', 'noscript', 'template'];
    /** Skripte, ohne die Sicherheit oder Einwilligung nicht greifen. */
    private const NEVER_DELAY = '~purify|cms-csp-runtime|cookieconsent|cookie-consent|cms-embed-consent~i';
    private const MAX_PREFETCH_LINKS = 150;
    /** Bilder ohne eigene Angabe, die am Seitenanfang sofort laden (Logo, Kopfbild). */
    private const MIN_EAGER_IMAGES = 3;

    private static ?self $prepared = null;

    /**
     * @param array<string, string> $options siehe {@see OPTIONS}
     * @param \Closure(string): string|null $minify Pfad und URL → URL der verkleinerten Datei
     */
    public function __construct(
        private readonly array $options,
        private readonly string $theme,
        private readonly string $template,
        private readonly bool $anonymous,
        private readonly string $root,
        private readonly string $siteUrl,
        private readonly string $requestHost,
        private readonly string $requestPath,
        private readonly ?CriticalCssService $critical = null,
        private readonly ?\Closure $minify = null,
    ) {
    }

    public static function prepare(string $theme, string $template): void
    {
        self::$prepared = null;
        try {
            $options = array_map('strval', array_filter(OptionStore::getInstance()->getMany(array_keys(self::OPTIONS)), static fn (mixed $value): bool => $value !== null)) + self::OPTIONS;
            $anonymous = !Auth::isLoggedIn() && trim((string) ($_COOKIE['cms_device'] ?? '')) === '' && (int) ($_SESSION['mfa_pending_user_id'] ?? 0) === 0;
            self::$prepared = new self(
                $options,
                $theme,
                $template,
                $anonymous && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true),
                rtrim(str_replace('\\', '/', (string) ABSPATH), '/') . '/',
                (string) SITE_URL,
                strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')),
                (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'),
                CriticalCssService::getInstance(),
                static fn (string $file, string $url): string => AssetOptimizerService::instance()->getAssetUrl($file, $url, 'css'),
            );
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('performance')->warning('Seitenoptimierung übersprungen.', ['exception' => $e]);
        }
    }

    /** Fertiges Dokument der vorbereiteten Seite; ohne Vorbereitung oder bei einem Fehler unverändert. */
    public static function process(string $html, string $nonce): string
    {
        if (self::$prepared === null) {
            return $html;
        }
        try {
            return self::$prepared->optimize($html, $nonce, (int) http_response_code());
        } catch (\Throwable $e) {
            error_log('PublicPageOptimizer: ' . $e::class . ' ' . $e->getMessage());

            return $html;
        }
    }

    public function criticalCssActive(): bool
    {
        return $this->options['perf_critical_css'] === '1' && $this->critical !== null
            && in_array($this->theme, [self::RELEASED_THEME, ...self::lines($this->options['perf_critical_css_themes'])], true);
    }

    /** @return list<string> Einträge einer Einstellung mit einem Wert je Zeile */
    public static function lines(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $value) ?: []), static fn (string $line): bool => $line !== '')));
    }

    public function optimize(string $html, string $nonce, int $status = 200): string
    {
        if ($nonce === '' || stripos($html, '</head>') === false) {
            return $html;
        }
        $critical = $this->criticalCssActive();
        $lazy = $this->options['perf_lazy_loading'] !== '0';
        $delay = self::lines($this->options['perf_delay_js']);
        $prefetch = $this->options['perf_prefetch'] === '1' && $this->anonymous && $status === 200;
        $nonceAttribute = ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') . '"';

        $tokens = [];
        $sheets = [];
        $links = [];
        $edits = [];
        $images = 0;
        $eager = max(self::MIN_EAGER_IMAGES, (int) $this->options['perf_lazy_loading_eager_images']);
        $delayed = false;
        $length = strlen($html);

        for ($pos = 0; ($lt = strpos($html, '<', $pos)) !== false;) {
            if (substr_compare($html, '<!--', $lt, 4) === 0) {
                $end = strpos($html, '-->', $lt + 4);
                $pos = $end === false ? $length : $end + 3;
                continue;
            }
            if (preg_match(self::TAG, $html, $match, 0, $lt) !== 1) {
                $pos = $lt + 1;
                continue;
            }
            [$tag, $name, $raw] = $match;
            $name = strtolower($name);
            $pos = $lt + strlen($tag);

            if ($critical) {
                $tokens[$name] = true;
                if (stripos($raw, 'class') !== false || stripos($raw, 'id') !== false) {
                    $attributes = self::attributes($raw);
                    foreach (preg_split('/\s+/', (string) ($attributes['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $class) {
                        $tokens['.' . $class] = true;
                    }
                    if (($attributes['id'] ?? '') !== '') {
                        $tokens['#' . $attributes['id']] = true;
                    }
                }
            }

            $replacement = null;
            if ($name === 'link') {
                $sheet = $this->stylesheet($tag, self::attributes($raw));
                if ($sheet !== null) {
                    $sheets[] = $sheet + ['offset' => $lt, 'length' => strlen($tag)];
                }
            } elseif ($name === 'script' && $delay !== []) {
                $replacement = self::delayScript($raw, $delay);
                $delayed = $delayed || $replacement !== null;
            } elseif (in_array($name, ['img', 'iframe'], true)) {
                $attributes = self::attributes($raw);
                if (!$lazy) {
                    $replacement = strtolower((string) ($attributes['loading'] ?? '')) === 'lazy' ? self::withoutAttribute($tag, 'loading') : null;
                } elseif (!isset($attributes['loading']) && !str_starts_with((string) ($attributes['src'] ?? 'data:'), 'data:')
                    && strtolower((string) ($attributes['fetchpriority'] ?? '')) !== 'high' && ($name === 'iframe' || ++$images > $eager)) {
                    $replacement = self::withAttribute($tag, 'loading="lazy"');
                }
            } elseif ($name === 'video' && $lazy) {
                $attributes = self::attributes($raw);
                if (!isset($attributes['autoplay']) && in_array(strtolower((string) ($attributes['preload'] ?? '')), ['', 'metadata', 'auto'], true)) {
                    // Ohne Vorschaubild braucht der Browser die Maße und das erste Bild, sonst springt das Layout beim Abspielen.
                    $replacement = self::withAttribute(self::withoutAttribute($tag, 'preload'), 'preload="' . (isset($attributes['poster']) ? 'none' : 'metadata') . '"');
                }
            } elseif ($name === 'a' && $prefetch && count($links) < self::MAX_PREFETCH_LINKS) {
                $path = $this->prefetchPath(self::attributes($raw));
                if ($path !== null) {
                    $links[$path] = true;
                }
            }
            if ($replacement !== null && $replacement !== $tag) {
                $edits[$lt] = [strlen($tag), $replacement];
            }

            if (in_array($name, self::RAW_ELEMENTS, true)) {
                $close = stripos($html, '</' . $name, $pos);
                $pos = $close === false ? $length : $close;
            }
        }

        $record = [];
        $late = false;
        $key = CriticalCssService::key($this->theme, $this->template);
        foreach ($sheets as $sheet) {
            $link = $sheet['tag'];
            $file = $sheet['file'];
            $url = $sheet['url'];
            if ($this->options['perf_minify_css'] === '1' && $this->minify !== null && !str_ends_with($file, '.min.css')) {
                $optimized = ($this->minify)($file, (string) strtok($url, '?'));
                if (str_contains($optimized, '/cache/optimized-assets/')) {
                    $link = self::withAttribute(self::withoutAttribute($link, 'href'), 'href="' . htmlspecialchars($optimized, ENT_QUOTES, 'UTF-8') . '"');
                }
            }
            if ($critical && $sheet['plain']) {
                $relative = substr($file, strlen($this->root));
                $short = $this->critical?->cssFor($key, $relative, $file, $tokens) ?? ['css' => '', 'record' => null];
                if ($short['css'] !== '') {
                    // Kurzfassung und vollständige Datei stehen an derselben Stelle: Die Reihenfolge der Regeln ändert sich nicht.
                    $link = ($late ? '' : self::lateCssScript($nonceAttribute))
                        . '<style data-cms-critical' . $nonceAttribute . '>' . $short['css'] . '</style>'
                        . self::withAttribute(self::withoutAttribute($link, 'media'), 'media="print" data-cms-late-css')
                        . '<noscript>' . $link . '</noscript>';
                    $late = true;
                } elseif ($short['record'] !== null) {
                    $record[$relative] = ['file' => $file, 'url' => (string) strtok($url, '?'), 'tokens' => $short['record']];
                }
            }
            if ($link !== $sheet['tag']) {
                $edits[$sheet['offset']] = [$sheet['length'], $link];
            }
        }
        if ($record !== [] && $this->anonymous && $status === 200) {
            $this->critical?->record($key, $record);
        }

        ksort($edits);
        $out = '';
        $pos = 0;
        foreach ($edits as $offset => [$size, $replacement]) {
            $out .= substr($html, $pos, $offset - $pos) . $replacement;
            $pos = $offset + $size;
        }
        $out .= substr($html, $pos);

        $tail = ($delayed ? $this->delayLoader($nonceAttribute) : '') . ($links !== [] ? self::speculationRules(array_keys($links), $nonceAttribute) : '');
        if ($tail === '') {
            return $out;
        }
        $end = strripos($out, '</body>');

        return $end === false ? $out . $tail : substr($out, 0, $end) . $tail . substr($out, $end);
    }

    /**
     * Lokales Stylesheet hinter einem `<link>`; null = nicht anfassen.
     *
     * @param array<string, string> $attributes
     * @return array{tag: string, file: string, url: string, plain: bool}|null
     */
    private function stylesheet(string $tag, array $attributes): ?array
    {
        if (strtolower(trim((string) ($attributes['rel'] ?? ''))) !== 'stylesheet' || isset($attributes['disabled'])) {
            return null;
        }
        $url = trim((string) ($attributes['href'] ?? ''));
        $path = $this->localPath($url);
        if ($path === null || !str_ends_with($path, '.css') || preg_match('~^(?:assets|themes|plugins|cache/optimized-assets|uploads/fonts)/[A-Za-z0-9_./-]+$~', $path) !== 1 || str_contains($path, '..')) {
            return null;
        }
        $file = $this->root . $path;
        if (!is_file($file)) {
            return null;
        }

        return ['tag' => $tag, 'file' => $file, 'url' => $url, 'plain' => in_array(strtolower(trim((string) ($attributes['media'] ?? ''))), ['', 'all', 'screen'], true)
            && !isset($attributes['title']) && !isset($attributes['integrity'])];
    }

    /** Pfad einer eigenen Adresse relativ zur Installation, ohne führenden Schrägstrich; null = fremd. */
    private function localPath(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['path'] ?? '') === '' || $parts['path'][0] !== '/') {
            return null;
        }
        if (isset($parts['host'])) {
            if (!in_array(strtolower((string) ($parts['scheme'] ?? 'https')), ['http', 'https'], true)) {
                return null;
            }
            $host = strtolower($parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
            $site = parse_url($this->siteUrl);
            $siteHost = is_array($site) ? strtolower(($site['host'] ?? '') . (isset($site['port']) ? ':' . $site['port'] : '')) : '';
            if ($host !== $siteHost && $host !== $this->requestHost) {
                return null;
            }
        }
        $base = rtrim((string) (parse_url($this->siteUrl, PHP_URL_PATH) ?: ''), '/') . '/';

        return str_starts_with($parts['path'], $base) ? substr($parts['path'], strlen($base)) : null;
    }

    /** @param array<string, string> $attributes */
    private function prefetchPath(array $attributes): ?string
    {
        $href = trim((string) ($attributes['href'] ?? ''));
        if ($href === '' || $href[0] === '#' || isset($attributes['download']) || str_contains($href, '?') || isset($attributes['data-no-prefetch'])
            || preg_match('/\b(?:nofollow|sponsored|ugc|external)\b/i', (string) ($attributes['rel'] ?? '')) === 1
            || !in_array(strtolower((string) ($attributes['target'] ?? '')), ['', '_self'], true)) {
            return null;
        }
        $local = $this->localPath($href);
        // Der Browser lädt nur Adressen desselben Ursprungs; maßgeblich ist der aufgerufene Host.
        $host = parse_url($href, PHP_URL_HOST);
        $port = parse_url($href, PHP_URL_PORT);
        if ($local === null || (is_string($host) && strtolower($host . ($port ? ':' . $port : '')) !== $this->requestHost) || !PrefetchRequest::isSafePath($local)) {
            return null;
        }
        $path = (string) parse_url($href, PHP_URL_PATH);

        return $path === $this->requestPath ? null : $path;
    }

    /** @param list<string> $delay */
    private static function delayScript(string $raw, array $delay): ?string
    {
        $attributes = self::attributes($raw);
        $src = (string) ($attributes['src'] ?? '');
        $type = strtolower(trim((string) ($attributes['type'] ?? '')));
        // Skripte, die auf eine Einwilligung warten, haben einen anderen Typ oder eine Kategorie: Die Einwilligung geht vor.
        if ($src === '' || !in_array($type, ['', 'module', 'text/javascript', 'application/javascript'], true)
            || isset($attributes['data-category']) || isset($attributes['data-service']) || isset($attributes['data-consent']) || isset($attributes['nomodule'])
            || preg_match(self::NEVER_DELAY, $src) === 1) {
            return null;
        }
        foreach ($delay as $fragment) {
            if (stripos($src, $fragment) !== false) {
                return self::withAttribute(self::withoutAttribute('<script' . $raw . '>', 'type'), 'type="text/cms-delayed" data-cms-type="' . $type . '"');
            }
        }

        return null;
    }

    private function delayLoader(string $nonce): string
    {
        $timeout = max(1, min(30, (int) $this->options['perf_delay_js_timeout'])) * 1000;

        return '<script' . $nonce . '>(function(){var n=document.currentScript.nonce,d=false,e=["pointerdown","pointermove","keydown","touchstart","wheel","scroll"];'
            // Browser melden nach dem Aufbau eine Mausbewegung ohne Bewegung; sie ist keine Eingabe.
            . 'function r(v){if(d||(v&&v.type==="pointermove"&&!v.movementX&&!v.movementY))return;d=true;e.forEach(function(t){removeEventListener(t,r,true)});'
            . 'document.querySelectorAll(\'script[type="text/cms-delayed"]\').forEach(function(o){var s=document.createElement("script");'
            . 'for(var i=0;i<o.attributes.length;i++){var a=o.attributes[i];if(["type","src","nonce","defer","data-cms-type"].indexOf(a.name)<0)s.setAttribute(a.name,a.value)}'
            . 'var t=o.getAttribute("data-cms-type");if(t)s.type=t;s.nonce=n;s.async=o.hasAttribute("async");s.src=o.getAttribute("src");o.replaceWith(s)})}'
            . 'e.forEach(function(t){addEventListener(t,r,{capture:true,passive:true})});'
            . 'function w(){setTimeout(function(){r()},' . $timeout . ')}document.readyState==="complete"?w():addEventListener("load",w)})();</script>';
    }

    private static function lateCssScript(string $nonce): string
    {
        return '<script' . $nonce . '>document.addEventListener("load",function(e){var l=e.target;if(l&&l.nodeName==="LINK"&&l.hasAttribute("data-cms-late-css")){'
            . 'l.media="all";l.removeAttribute("data-cms-late-css")}},true);</script>';
    }

    /** @param list<string> $paths */
    private static function speculationRules(array $paths, string $nonce): string
    {
        $rules = ['prefetch' => [['source' => 'list', 'urls' => $paths, 'eagerness' => 'moderate']]];

        return '<script type="speculationrules"' . $nonce . '>' . json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) . '</script>';
    }

    /** @return array<string, string> Namen klein, erste Angabe zählt */
    private static function attributes(string $raw): array
    {
        $result = [];
        if (preg_match_all('/([^\s"\'>\/=]++)(?:\s*+=\s*+("[^"]*+"|\'[^\']*+\'|[^\s"\'=<>`]++))?/', $raw, $matches, PREG_SET_ORDER) !== false) {
            foreach ($matches as $match) {
                $value = $match[2] ?? '';
                if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                    $value = substr($value, 1, -1);
                }
                $result[strtolower($match[1])] ??= html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return $result;
    }

    private static function withAttribute(string $tag, string $attribute): string
    {
        $end = preg_match('~\s*/?>$~', $tag, $match) === 1 ? strlen($match[0]) : 1;

        return substr($tag, 0, -$end) . ' ' . $attribute . (str_contains($match[0] ?? '', '/') ? ' />' : '>');
    }

    /** Entfernt ein Attribut außerhalb von Werten. */
    private static function withoutAttribute(string $tag, string $name): string
    {
        return (string) preg_replace_callback(
            '/(\s++)([^\s"\'>\/=]++)((?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'=<>`]++))?)/',
            static fn (array $match): string => strtolower($match[2]) === $name ? '' : $match[0],
            $tag
        );
    }
}
