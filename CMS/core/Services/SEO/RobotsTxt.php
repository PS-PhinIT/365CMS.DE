<?php
declare(strict_types=1);

namespace CMS\Services\SEO;

use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Standardregeln der `robots.txt` und ihre Prüfung (4.5.0).
 *
 * Bis 4.4.6 sperrten die Standardregeln `/cache/` ganz. Dort liegen auch die zusammengefassten CSS- und JS-Dateien, ohne die
 * Suchmaschinen die Seiten ohne Design sehen. Eine statische Datei im Webroot mit diesen Regeln erneuert das Datenbank-Update.
 */
final class RobotsTxt
{
    /** Einziger öffentlicher Ordner unter `cache/`, siehe `.htaccess` und `AssetOptimizerService` */
    public const PUBLIC_CACHE = '/cache/optimized-assets/';

    /** `Allow` steht vor `Disallow`, weil einfache Crawler die erste passende Zeile nehmen, die großen die längste. */
    private const RULES = ['Allow: /', 'Disallow: /admin/', 'Disallow: /core/', 'Allow: ' . self::PUBLIC_CACHE, 'Disallow: /cache/', 'Disallow: /logs/', 'Disallow: /backups/', 'Disallow: /member/'];

    /** Beispieladressen für das, was eine Seite zum Darstellen braucht */
    private const DESIGN_PATHS = [self::PUBLIC_CACHE . '000000000000000000000000.min.css', '/assets/css/main.css', '/themes/theme/style.css'];

    private const SEARCH_ENGINES = ['googlebot', 'bingbot'];

    public static function defaultRules(): string
    {
        return "User-agent: *\n" . implode("\n", self::RULES) . "\n";
    }

    /** Besteht der Text nur aus Standardregeln einer beliebigen Version, abgesehen von Kommentaren, KI-Sperren und Sitemap? */
    public static function isDefault(string $text): bool
    {
        $rules = [];
        foreach (self::groups($text) as $group) {
            if ($group['agents'] === ['*'] && $rules === []) {
                $rules = $group['rules'];
            } elseif ($group['rules'] !== ['Disallow: /']) {
                return false;
            }
        }
        $current = array_values(array_diff(self::RULES, ['Allow: ' . self::PUBLIC_CACHE]));
        $rules = array_values(array_diff($rules, ['Allow: ' . self::PUBLIC_CACHE]));

        // `/member/` kam erst später dazu.
        return $rules === $current || $rules === array_values(array_diff($current, ['Disallow: /member/']));
    }

    /** Sperrt der Text Google oder Bing CSS- und JS-Dateien? Eine Sperre der ganzen Website ist Absicht und zählt nicht. */
    public static function blocksDesign(string $text): bool
    {
        $groups = self::groups($text);
        foreach (self::SEARCH_ENGINES as $agent) {
            $rules = self::rulesFor($groups, $agent);
            if (!self::allowed($rules, '/')) {
                continue;
            }
            foreach (self::DESIGN_PATHS as $path) {
                if (!self::allowed($rules, $path)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Nennt der Text Sitemaps, aber keine dieser Website? */
    public static function hasForeignSitemap(string $text, ?string $siteUrl = null): bool
    {
        preg_match_all('/^\h*sitemap\h*:\h*(\S+)/im', $text, $matches);
        $host = static fn (string $url): string => (string) preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
        $own = $host($siteUrl ?? SITE_URL);

        return $matches[1] !== [] && $own !== '' && !in_array($own, array_map($host, $matches[1]), true);
    }

    /** Statische Datei im Webroot, die Vorrang vor der Ausgabe des CMS hat */
    public static function file(): ?string
    {
        $file = ABSPATH . 'robots.txt';
        $text = is_file($file) ? @file_get_contents($file, false, null, 0, 65536) : false;

        return is_string($text) ? $text : null;
    }

    /**
     * Inhalt der `robots.txt`: eigene Regeln aus den Einstellungen, sonst die Standardregeln, dazu KI-Sperren und Sitemap. Ohne
     * `SEOService`, weil dessen Aufbau Tabellen anlegt und das Datenbank-Update diesen Text auch braucht.
     */
    public static function generate(?string $siteUrl = null): string
    {
        $sitemapLine = 'Sitemap: ' . rtrim($siteUrl ?? SITE_URL, '/') . '/sitemap.xml';
        $options = OptionStore::getInstance();
        // `robots_txt` ist das Feld unter Einstellungen → Allgemein.
        $custom = trim((string) $options->get('seo_robots_txt_content', '')) ?: trim((string) $options->get('robots_txt', ''));
        if ($custom !== '') {
            $custom = trim(AiCrawlerService::appendRules($custom));
            // Eigene Regeln ohne Sitemap-Zeile machen das Sitemap-Bundle für Crawler unauffindbar.
            if (preg_match('/^\s*sitemap\s*:/im', $custom) !== 1) {
                $custom .= "\n\n" . $sitemapLine;
            }

            return $custom . "\n";
        }
        $text = '# robots.txt for ' . SITE_NAME . "\n# Generated: " . date('Y-m-d H:i:s') . "\n\n";

        return AiCrawlerService::appendRules($text . self::defaultRules()) . "\n" . $sitemapLine . "\n";
    }

    /**
     * Eine Datei mit den unveränderten Standardregeln neu schreiben, wenn sie das Design sperrt oder die Sitemap einer anderen Website
     * nennt. Von Hand geänderte Dateien bleiben.
     */
    public static function repairFile(): bool
    {
        $text = self::file();

        return $text !== null && self::isDefault($text) && (self::blocksDesign($text) || self::hasForeignSitemap($text)) 
            && @file_put_contents(ABSPATH . 'robots.txt', self::generate(), LOCK_EX) !== false;
    }

    /** @return list<array{agents: list<string>, rules: list<string>}> Regeln als `Allow: …` und `Disallow: …` */
    private static function groups(string $text): array
    {
        $groups = [];
        $open = false;
        foreach (preg_split('/\R/', (string) preg_replace('/^\xEF\xBB\xBF/', '', $text)) ?: [] as $line) {
            if (preg_match('/^\s*(user-agent|allow|disallow)\s*:\s*([^#]*)/i', $line, $match) !== 1) {
                continue;
            }
            $value = trim($match[2]);
            if (strtolower($match[1]) === 'user-agent') {
                if (!$open) {
                    $groups[] = ['agents' => [], 'rules' => []];
                }
                $groups[array_key_last($groups)]['agents'][] = strtolower($value);
                $open = true;
                continue;
            }
            $open = false;
            // Eine leere Regel gilt für nichts.
            if ($groups !== [] && $value !== '') {
                $groups[array_key_last($groups)]['rules'][] = ucfirst(strtolower($match[1])) . ': ' . $value;
            }
        }

        return $groups;
    }

    /**
     * @param list<array{agents: list<string>, rules: list<string>}> $groups
     * @return list<string> Regeln der Gruppen für diesen Crawler, sonst die für alle
     */
    private static function rulesFor(array $groups, string $agent): array
    {
        $of = static fn (string $name): array => array_filter($groups, static fn (array $group): bool => in_array($name, $group['agents'], true));

        return array_merge(...array_column($of($agent) ?: $of('*'), 'rules'));
    }

    /**
     * Nach RFC 9309: Die längste passende Regel gilt, bei gleicher Länge `Allow`.
     *
     * @param list<string> $rules
     */
    private static function allowed(array $rules, string $path): bool
    {
        $best = [-1, true];
        foreach ($rules as $rule) {
            [$kind, $pattern] = explode(': ', $rule, 2);
            $end = str_ends_with($pattern, '$');
            $regex = implode('.*', array_map(static fn (string $part): string => preg_quote($part, '~'), explode('*', $end ? substr($pattern, 0, -1) : $pattern)));
            if (preg_match('~^' . $regex . ($end ? '$' : '') . '~D', $path) === 1) {
                $best = max($best, [strlen($pattern), $kind === 'Allow']);
            }
        }

        return $best[1];
    }
}
