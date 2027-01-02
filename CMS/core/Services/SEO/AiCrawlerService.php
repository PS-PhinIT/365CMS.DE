<?php
declare(strict_types=1);

namespace CMS\Services\SEO;

use CMS\Database;
use CMS\Hooks;
use CMS\Json;
use CMS\PlainText;
use CMS\Services\Access\ContentAccess;
use CMS\Services\OptionStore;
use CMS\Services\PermalinkService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * KI-Crawler (4.4.0, V50-41): Sperren je Crawler in der `robots.txt` und eine `llms.txt` mit Links zu den Inhalten.
 *
 * Namen und Zwecke stammen aus den Angaben der Betreiber (Stand 12/2026), bei Bytespider aus Dritthand. Eigene Zeilen in der
 * `robots.txt` haben Vorrang: Ein Crawler, den sie nennen, bekommt keine zweite Regel.
 */
final class AiCrawlerService
{
    public const BLOCKED_OPTION = 'seo_ai_crawlers_blocked';
    public const LLMS_OPTION = 'seo_llms_txt_enabled';
    public const LLMS_INTRO_OPTION = 'seo_llms_txt_intro';

    public const KINDS = ['training' => 'Training von KI-Modellen', 'search' => 'KI-Suche', 'user' => 'Abruf auf Wunsch eines Nutzers'];

    /** Name in der robots.txt => [Betreiber, Zweck, Hinweis] */
    private const CRAWLERS = [
        'GPTBot' => ['OpenAI', 'training', ''],
        'ClaudeBot' => ['Anthropic', 'training', ''],
        'Google-Extended' => ['Google', 'training', 'Steuert nur die Nutzung für Gemini; die Google-Suche bleibt unberührt.'],
        'Applebot-Extended' => ['Apple', 'training', 'Steuert nur das Training; die Suche von Apple bleibt unberührt.'],
        'meta-externalagent' => ['Meta', 'training', ''],
        'Amazonbot' => ['Amazon', 'training', ''],
        'CCBot' => ['Common Crawl', 'training', 'Offener Datenbestand, den viele Anbieter nutzen.'],
        'Bytespider' => ['ByteDance', 'training', 'Hält sich Berichten zufolge nicht immer an die robots.txt.'],
        'OAI-SearchBot' => ['OpenAI', 'search', 'Gesperrt erscheinen Deine Inhalte nicht in Antworten der ChatGPT-Suche.'],
        'Claude-SearchBot' => ['Anthropic', 'search', ''],
        'PerplexityBot' => ['Perplexity', 'search', ''],
        'Amzn-SearchBot' => ['Amazon', 'search', ''],
        'ChatGPT-User' => ['OpenAI', 'user', 'Beachtet die robots.txt laut Betreiber nicht immer.'],
        'Claude-User' => ['Anthropic', 'user', ''],
        'Perplexity-User' => ['Perplexity', 'user', 'Beachtet die robots.txt laut Betreiber in der Regel nicht.'],
        'meta-externalfetcher' => ['Meta', 'user', 'Beachtet die robots.txt laut Betreiber nicht immer.'],
        'Amzn-User' => ['Amazon', 'user', 'Beachtet die robots.txt laut Betreiber nicht immer.'],
    ];

    private const MAX_PAGES = 100;
    private const MAX_POSTS = 50;
    private const MAX_INTRO = 2000;

    private function __construct()
    {
    }

    /** @return array<string, array{operator: string, kind: string, note: string}> */
    public static function crawlers(): array
    {
        $crawlers = [];
        foreach (self::CRAWLERS as $token => [$operator, $kind, $note]) {
            $crawlers[$token] = ['operator' => $operator, 'kind' => $kind, 'note' => $note];
        }
        $filtered = Hooks::applyFilters('cms_ai_crawlers', $crawlers);
        $result = [];
        foreach (is_array($filtered) ? $filtered : $crawlers as $token => $crawler) {
            if (is_string($token) && preg_match('/^[A-Za-z_-]{2,60}$/', $token) === 1 && is_array($crawler) && isset(self::KINDS[$crawler['kind'] ?? ''])) {
                $result[$token] = ['operator' => (string) ($crawler['operator'] ?? ''), 'kind' => (string) $crawler['kind'], 'note' => (string) ($crawler['note'] ?? '')];
            }
        }

        return $result;
    }

    /** @return list<string> gesperrte Crawler in der Reihenfolge der Liste */
    public static function blocked(): array
    {
        $stored = Json::decodeArray(OptionStore::getInstance()->get(self::BLOCKED_OPTION, ''), []);

        return array_values(array_filter(array_keys(self::crawlers()), static fn (string $token): bool => in_array($token, $stored, true)));
    }

    /** Eigene Zeilen der robots.txt um die gewählten Sperren ergänzen. */
    public static function appendRules(string $robotsTxt): string
    {
        $own = self::namedAgents($robotsTxt);
        $tokens = array_filter(self::blocked(), static fn (string $token): bool => !in_array(strtolower($token), $own, true));
        if ($tokens === []) {
            return $robotsTxt;
        }

        return rtrim($robotsTxt) . "\n\n# KI-Crawler\n" . implode('', array_map(static fn (string $token): string => 'User-agent: ' . $token . "\n", $tokens)) . "Disallow: /\n";
    }

    /** @return list<string> Crawler (klein geschrieben), für die der Text eigene Regeln enthält */
    public static function namedAgents(string $robotsTxt): array
    {
        preg_match_all('/^\h*user-agent\h*:\h*([^\s#\/]+)/im', $robotsTxt, $matches);

        return array_values(array_unique(array_map('strtolower', $matches[1])));
    }

    /** @return array<string, mixed> Daten für *SEO → Sitemap & robots.txt* */
    public static function adminData(): array
    {
        $options = OptionStore::getInstance();
        $custom = trim((string) $options->get('seo_robots_txt_content', '')) ?: (string) $options->get('robots_txt', '');

        $generated = RobotsTxt::generate();
        $robots = RobotsTxt::file() ?? $generated;

        return [
            'kinds' => self::KINDS,
            'crawlers' => self::crawlers(),
            'blocked' => self::blocked(),
            'own' => self::namedAgents($custom),
            'llms_enabled' => $options->get(self::LLMS_OPTION, '0') === '1',
            'llms_intro' => (string) $options->get(self::LLMS_INTRO_OPTION, ''),
            'static_robots' => is_file(ABSPATH . 'robots.txt'),
            'robots_blocks_design' => RobotsTxt::blocksDesign($robots),
            'robots_foreign_sitemap' => RobotsTxt::hasForeignSitemap($robots),
            // Stehen die Zeilen in den Einstellungen, hilft es nicht, die Datei neu zu schreiben.
            'robots_fix_settings' => RobotsTxt::blocksDesign($generated) || RobotsTxt::hasForeignSitemap($generated),
            'static_llms' => is_file(ABSPATH . 'llms.txt'),
        ];
    }

    /**
     * Werte für `settings` aus dem Formular.
     *
     * @return array<string, string>
     */
    public static function settingsFromPost(array $post): array
    {
        $chosen = is_array($post['ai_blocked'] ?? null) ? $post['ai_blocked'] : [];
        $intro = PlainText::stripTags(is_string($post['llms_intro'] ?? null) ? str_replace("\r\n", "\n", $post['llms_intro']) : '');

        return [
            self::BLOCKED_OPTION => (string) json_encode(array_values(array_filter(array_keys(self::crawlers()), static fn (string $token): bool => in_array($token, $chosen, true)))),
            self::LLMS_OPTION => !empty($post['llms_enabled']) ? '1' : '0',
            self::LLMS_INTRO_OPTION => mb_substr(trim($intro), 0, self::MAX_INTRO),
        ];
    }

    /**
     * Stammt eine statische robots.txt im Webroot unverändert vom CMS (Kopfkommentare ausgenommen)? Nur dann darf es sie neu
     * schreiben. Vor dem Speichern neuer Einstellungen fragen.
     */
    public static function isGeneratedRobotsFile(): bool
    {
        $current = RobotsTxt::file();
        if ($current === null) {
            return false;
        }
        // Auch Standardregeln früherer Versionen stammen vom CMS.
        if (RobotsTxt::isDefault($current)) {
            return true;
        }
        try {
            $expected = RobotsTxt::generate();
        } catch (\Throwable) {
            return false;
        }
        $normalize = static function (string $content): string {
            $content = str_replace(["\r\n", "\r"], "\n", $content);
            $content = (string) preg_replace('/^# (?:robots\.txt for |Generated: ).*$/m', '', $content);

            return trim((string) preg_replace("/\n{2,}/", "\n", $content));
        };

        return $normalize($current) === $normalize($expected);
    }

    /** Inhalt der llms.txt (Markdown nach llmstxt.org) oder null, wenn sie ausgeschaltet ist. */
    public static function llmsTxt(): ?string
    {
        $options = OptionStore::getInstance();
        if ($options->get(self::LLMS_OPTION, '0') !== '1') {
            return null;
        }
        $text = '# ' . self::line((string) $options->get('site_name', SITE_NAME)) . "\n";
        $description = self::line((string) $options->get('site_description', ''));
        if ($description !== '') {
            $text .= "\n> " . $description . "\n";
        }
        // Überschriften der Ebenen 1 und 2 gliedern die Datei und sind im freien Text nicht erlaubt.
        $intro = trim((string) preg_replace('/^\h*#{1,2}(?=\h)/m', '###', (string) $options->get(self::LLMS_INTRO_OPTION, '')));
        if ($intro !== '') {
            $text .= "\n" . $intro . "\n";
        }
        foreach (['Seiten' => self::pages(), 'Beiträge' => self::posts()] as $heading => $links) {
            if ($links !== []) {
                $text .= "\n## " . $heading . "\n\n" . implode("\n", $links) . "\n";
            }
        }

        return $text . "\n## Optional\n\n- [Sitemap](" . rtrim((string) SITE_URL, '/') . "/sitemap.xml)\n";
    }

    /** @return list<string> */
    private static function pages(): array
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();

        return self::links($db->get_results(
            "SELECT p.slug, p.title, p.excerpt, p.meta_description, sm.canonical_url
             FROM {$prefix}pages p
             LEFT JOIN {$prefix}seo_meta sm ON sm.content_type = 'page' AND sm.content_id = p.id
             WHERE " . \cms_post_publication_where('p') . self::readable('page') . ' AND COALESCE(sm.robots_index, 1) = 1
             ORDER BY p.title, p.id LIMIT ' . self::MAX_PAGES
        ), static fn (object $row): string => '/' . ltrim((string) $row->slug, '/'));
    }

    /** @return list<string> */
    private static function posts(): array
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();

        return self::links($db->get_results(
            "SELECT p.slug, p.title, p.excerpt, p.meta_description, p.published_at, p.created_at, sm.canonical_url
             FROM {$prefix}posts p
             LEFT JOIN {$prefix}seo_meta sm ON sm.content_type = 'post' AND sm.content_id = p.id
             WHERE " . \cms_post_publication_where('p') . self::readable('post') . ' AND COALESCE(sm.robots_index, 1) = 1
             ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC LIMIT ' . self::MAX_POSTS
        ), static fn (object $row): string => PermalinkService::getInstance()->buildPostUrlFromValues((string) $row->slug, (string) ($row->published_at ?? ''), (string) ($row->created_at ?? '')));
    }

    /** Inhalte mit Zugriffsregel fehlen ganz, auch wenn jemand mit Zugang die Datei abruft (4.6.1). */
    private static function readable(string $type): string
    {
        $sql = ContentAccess::asGuest(static fn (): string => ContentAccess::fullTextSql('p', $type));

        return $sql === '1 = 1' ? '' : ' AND ' . $sql;
    }

    /**
     * @param array<int, object> $rows
     * @param callable(object): string $url Pfad oder absolute Adresse
     * @return list<string>
     */
    private static function links(array $rows, callable $url): array
    {
        $links = [];
        foreach ($rows as $row) {
            $title = self::line((string) $row->title);
            $address = $url($row);
            $address = str_starts_with($address, '/') ? rtrim((string) SITE_URL, '/') . $address : $address;
            $canonical = trim((string) ($row->canonical_url ?? ''));
            if ($title === '' || trim((string) $row->slug) === '' || ($canonical !== '' && rtrim($canonical, '/') !== rtrim($address, '/'))) {
                continue;
            }
            $note = self::line((string) ($row->meta_description ?? '')) ?: self::line((string) ($row->excerpt ?? ''));
            $links[] = '- [' . addcslashes($title, '[]\\') . '](' . strtr($address, [' ' => '%20', '(' => '%28', ')' => '%29']) . ')' . ($note !== '' ? ': ' . mb_strimwidth($note, 0, 200, '…') : '');
        }

        return $links;
    }

    private static function line(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', PlainText::stripTags($text)));
    }
}
