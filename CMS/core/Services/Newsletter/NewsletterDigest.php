<?php
/**
 * Kampagnen aus Beiträgen (4.5.1): Vorlagen, Auswahl, Vorschläge für Name und Betreff, Beitragsliste im Inhalt.
 *
 * Die Auswahl steht als JSON in `newsletter_campaigns.digest_json`. Im Inhalt steht die Liste zwischen MARKER_START und MARKER_END;
 * beim Aktualisieren wird nur dieser Teil ersetzt, Texte davor und danach bleiben. Mail und Webansicht zeigen die Markierungen nicht.
 * Platzhalter zusätzlich zu denen des Newsletters: {{posts_count}} und {{posts_period}}.
 *
 * Ist `refresh` gesetzt, bestimmt NewsletterDispatcher::start() die Beiträge beim Versand neu und friert sie ein. Sonst prüft der Start,
 * ob die Beiträge der Liste noch öffentlich sind (withdrawn()).
 *
 * @package CMS\Services\Newsletter
 */

declare(strict_types=1);

namespace CMS\Services\Newsletter;

use CMS\Database;
use CMS\Services\ContentLocalizationService;

if (!defined('ABSPATH')) {
    exit;
}

final class NewsletterDigest
{
    public const TEMPLATES = ['hours24', 'hours72', 'days7', 'category', 'tag', 'month', 'since_last', 'popular', 'updated', 'selected', 'custom', 'announcement'];
    public const PERIODS = ['hours24', 'hours72', 'days7', 'days14', 'days30', 'last_month', 'since_last', 'custom', 'all'];
    public const SORTS = ['newest', 'oldest', 'title', 'views'];
    public const MODES = ['excerpt', 'title'];
    /** Mehr Beiträge stehen in keiner Ausgabe; die Mail nennt, wie viele fehlen. */
    public const MAX_POSTS = 200;
    public const MARKER_START = '{{posts_start}}';
    public const MARKER_END = '{{posts_end}}';
    /** So viele Titel nennt der vorgeschlagene Vorschautext. */
    private const PREVIEW_TITLES = 3;
    /** Vorlagen, deren Liste alles Neue bis zum Anlegen enthält (für „seit der letzten Kampagne“). */
    private const UP_TO_NOW = ['hours24', 'hours72', 'days7', 'since_last'];

    private const DEFAULTS = [
        'period' => 'days7', 'from' => '', 'to' => '', 'cats' => [], 'sub' => true, 'tags' => [], 'lang' => 'de', 'other' => false,
        'sort' => 'newest', 'max' => 50, 'images' => true, 'mode' => 'excerpt', 'group' => false, 'ids' => [], 'exclude' => [], 'refresh' => false,
    ];
    /** @var array<string, array<string, mixed>> Abweichungen je Vorlage */
    private const PRESETS = [
        'hours24' => ['period' => 'hours24'],
        'hours72' => ['period' => 'hours72'],
        'days7' => ['period' => 'days7'],
        'month' => ['period' => 'last_month', 'group' => true, 'max' => self::MAX_POSTS, 'images' => false],
        'since_last' => ['period' => 'since_last'],
        'popular' => ['period' => 'days30', 'sort' => 'views', 'max' => 10],
        'updated' => ['period' => 'days30'],
        'selected' => ['period' => 'all', 'max' => self::MAX_POSTS],
        'custom' => ['period' => 'custom'],
    ];

    /**
     * Auswahl prüfen und ergänzen. Fehlende Angaben kommen aus der Vorlage.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function normalize(array $raw): array
    {
        $template = in_array($raw['template'] ?? '', self::TEMPLATES, true) ? (string) $raw['template'] : 'days7';
        $defaults = (self::PRESETS[$template] ?? []) + self::DEFAULTS;
        $raw = array_intersect_key($raw, self::DEFAULTS) + $defaults;
        $choice = static fn (string $key, array $allowed): string => in_array($raw[$key], $allowed, true) ? (string) $raw[$key] : (string) $defaults[$key];
        $config = [
            'template' => $template,
            'period' => $choice('period', self::PERIODS),
            'from' => self::day($raw['from']),
            'to' => self::day($raw['to']),
            'cats' => self::ids($raw['cats']),
            'sub' => (bool) $raw['sub'],
            'tags' => self::ids($raw['tags']),
            'lang' => $choice('lang', self::languages()),
            'other' => (bool) $raw['other'],
            'sort' => $choice('sort', self::SORTS),
            'max' => is_numeric($raw['max']) ? max(1, min(self::MAX_POSTS, (int) $raw['max'])) : (int) $defaults['max'],
            'images' => (bool) $raw['images'],
            'mode' => $choice('mode', self::MODES),
            'group' => (bool) $raw['group'],
            'ids' => array_slice(self::ids($raw['ids']), 0, self::MAX_POSTS),
            'exclude' => self::ids($raw['exclude']),
            'refresh' => (bool) $raw['refresh'],
        ];
        if ($config['from'] !== '' && $config['to'] !== '' && $config['from'] > $config['to']) {
            [$config['from'], $config['to']] = [$config['to'], $config['from']];
        }

        return $config;
    }

    /**
     * Gespeicherte Auswahl einer Kampagne samt Stand der letzten Aktualisierung, null bei Kampagnen ohne Beitragsliste.
     *
     * @param array<string, mixed> $campaign
     * @return array<string, mixed>|null
     */
    public static function of(array $campaign): ?array
    {
        $stored = json_decode((string) ($campaign['digest_json'] ?? ''), true);
        if (!is_array($stored) || !in_array($stored['template'] ?? '', self::TEMPLATES, true)) {
            return null;
        }

        return self::normalize($stored) + [
            'count' => (int) ($stored['count'] ?? 0),
            'label' => is_string($stored['label'] ?? null) ? $stored['label'] : '',
            'subject_source' => is_string($stored['subject_source'] ?? null) ? $stored['subject_source'] : '',
            'preview_source' => is_string($stored['preview_source'] ?? null) ? $stored['preview_source'] : '',
            'notice' => is_array($stored['notice'] ?? null) ? ['at' => (string) ($stored['notice']['at'] ?? ''), 'key' => (string) ($stored['notice']['key'] ?? ''), 'posts' => (string) ($stored['notice']['posts'] ?? '')] : null,
            'listed' => is_array($stored['listed'] ?? null) ? array_filter($stored['listed'], is_string(...)) : [],
            'preview_auto' => is_string($stored['preview_auto'] ?? null) ? $stored['preview_auto'] : '',
            'until' => is_string($stored['until'] ?? null) ? $stored['until'] : '',
        ];
    }

    /** @return list<string> Sprachen, in denen die Website Beiträge und der Newsletter Mails hat */
    public static function languages(): array
    {
        try {
            return in_array('en', ContentLocalizationService::getInstance()->getContentLocales(), true) ? ['de', 'en'] : ['de'];
        } catch (\Throwable) {
            return ['de'];
        }
    }

    /**
     * Zeitraum in Ortszeit der Website, beide Grenzen eingeschlossen. `hours*` zählen echte Stunden, auch über die Zeitumstellung;
     * `days*` enden zur selben Uhrzeit.
     *
     * @param array<string, mixed> $config
     * @param string|null $lastSent Start der letzten versendeten Kampagne (nur `since_last`)
     * @return array{from: ?string, to: string}|null null: kein Zeitraum, weil noch keine Kampagne versendet wurde
     */
    public static function period(array $config, int $now, ?string $lastSent = null): ?array
    {
        $zone = new \DateTimeZone(date_default_timezone_get());
        $end = (new \DateTimeImmutable('@' . $now))->setTimezone($zone);
        $format = static fn (\DateTimeImmutable $time): string => $time->format('Y-m-d H:i:s');
        // Eine Sekunde später: Was genau auf der unteren Grenze liegt, gehört zum vorigen Zeitraum.
        $hours = static fn (int $count): string => $format((new \DateTimeImmutable('@' . ($now - $count * 3600 + 1)))->setTimezone($zone));
        $days = static fn (int $count): string => $format($end->modify('-' . $count . ' days')->modify('+1 second'));

        return match ($config['period']) {
            'hours24' => ['from' => $hours(24), 'to' => $format($end)],
            'hours72' => ['from' => $hours(72), 'to' => $format($end)],
            'days7' => ['from' => $days(7), 'to' => $format($end)],
            'days14' => ['from' => $days(14), 'to' => $format($end)],
            'days30' => ['from' => $days(30), 'to' => $format($end)],
            'last_month' => [
                'from' => $end->modify('first day of last month')->format('Y-m-d 00:00:00'),
                'to' => $end->modify('last day of last month')->format('Y-m-d 23:59:59'),
            ],
            'since_last' => $lastSent !== null && $lastSent !== ''
                ? ['from' => $format((new \DateTimeImmutable($lastSent, $zone))->modify('+1 second')), 'to' => $format($end)]
                : null,
            'custom' => [
                'from' => $config['from'] !== '' ? $config['from'] . ' 00:00:00' : null,
                'to' => $config['to'] !== '' ? $config['to'] . ' 23:59:59' : $format($end),
            ],
            default => ['from' => null, 'to' => $format($end)],
        };
    }

    /**
     * Zeitraum als Text, etwa „Dezember 2026“ oder „01.12.2026 bis 07.12.2026“.
     *
     * @param array{from: ?string, to: string}|null $period
     */
    public static function periodLabel(array $config, ?array $period): string
    {
        $locale = (string) $config['lang'];
        if ($period === null || $period['from'] === null) {
            return $period === null ? '' : NewsletterI18n::t('newsletter.digest.until', $locale, NewsletterI18n::date($period['to'], $locale));
        }
        if ($config['period'] === 'last_month') {
            $months = explode(',', NewsletterI18n::t('newsletter.digest.months', $locale));

            return trim(($months[(int) substr($period['from'], 5, 2) - 1] ?? '') . ' ' . substr($period['from'], 0, 4));
        }
        $from = NewsletterI18n::date($period['from'], $locale);
        $to = NewsletterI18n::date($period['to'], $locale);

        return $from === $to ? $from : NewsletterI18n::t('newsletter.digest.range', $locale, $from, $to);
    }

    /**
     * Bis wohin die Empfänger informiert sind: Start der letzten versendeten Kampagne an dieselben Empfänger (gleiches Thema oder alle
     * Themen, gleiche Sprache oder alle Sprachen). Stand ihre Beitragsliste schon früher fest, gilt deren Ende, sonst fehlten die
     * Beiträge zwischen Anlegen und Versand in jeder Ausgabe.
     */
    public static function lastSent(string $segment, string $locale, int $exceptId = 0): ?string
    {
        $db = Database::instance();
        $rows = $db->execute(
            "SELECT COALESCE(started_at, sent_at) AS started, digest_json FROM {$db->getPrefix()}newsletter_campaigns
             WHERE status IN ('sending', 'sent') AND COALESCE(started_at, sent_at) IS NOT NULL AND id <> ? AND segment_slug IN ('', ?) AND locale IN ('', ?)
             ORDER BY started DESC LIMIT 20",
            [$exceptId, $segment, $locale]
        )->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        $known = [];
        foreach ($rows as $row) {
            $until = (string) (self::of($row)['until'] ?? '');
            $known[] = $until !== '' ? min($until, (string) $row['started']) : (string) $row['started'];
        }

        return $known !== [] ? max($known) : null;
    }

    /**
     * Beiträge zur Auswahl suchen.
     *
     * @param array<string, mixed> $config aus normalize()
     * @param array{segment?: string, locale?: string, campaign?: int} $context Empfänger der Kampagne (für `since_last`) und ihre Nummer
     * @return array{posts: list<array<string, mixed>>, total: int, period: array{from: ?string, to: string}|null, label: string}
     */
    public static function find(array $config, array $context = [], ?int $now = null, bool $withExcluded = false): array
    {
        $now ??= time();
        $lastSent = $config['period'] === 'since_last'
            ? self::lastSent((string) ($context['segment'] ?? ''), (string) ($context['locale'] ?? $config['lang']), (int) ($context['campaign'] ?? 0))
            : null;
        $period = self::period($config, $now, $lastSent);
        $label = self::periodLabel($config, $period);
        // „Nach Kategorie“ und „nach Schlagwort“ ohne Auswahl wären alle Beiträge; das ist nicht gemeint.
        $incomplete = ($config['template'] === 'category' && $config['cats'] === []) || ($config['template'] === 'tag' && $config['tags'] === []);
        if ($period === null || $incomplete || $config['template'] === 'announcement') {
            return ['posts' => [], 'total' => 0, 'period' => $period, 'label' => $label];
        }
        $found = (new NewsletterDigestPosts())->find($config, $period, $withExcluded);

        return $found + ['period' => $period, 'label' => $label];
    }

    /**
     * Vorschläge für Name (Sprache der Verwaltung), Betreff und Vorschautext (Sprache der Kampagne). Mit „beim Versand aktualisieren“
     * stehen Platzhalter darin, damit sie zum Stand beim Versand passen.
     *
     * @param array<string, mixed> $config
     * @param array{posts: list<array<string, mixed>>, total: int, label: string} $found
     * @param list<string> $topics Namen der gewählten Kategorien und Schlagwörter
     * @return array{name: string, subject: string, preview_text: string}
     */
    public static function suggest(array $config, array $found, array $topics = []): array
    {
        $locale = (string) $config['lang'];
        $kind = match (true) {
            in_array($config['template'], ['month', 'popular', 'updated', 'selected', 'announcement'], true) => (string) $config['template'],
            $topics !== [] => 'topic',
            in_array($config['period'], ['hours24', 'hours72', 'days7'], true) => (string) $config['period'],
            default => 'range',
        };
        $label = $config['refresh'] ? '{{posts_period}}' : $found['label'];
        // Der Rückblick über einen anderen Zeitraum heißt ebenso, nur mit dessen Daten.
        $argument = $kind === 'topic' ? self::inert(implode(', ', $topics)) : $label;
        $posts = $found['posts'];
        $preview = match (true) {
            $kind === 'announcement' => '',
            $config['refresh'] => NewsletterI18n::t('newsletter.digest.preview_count', $locale, '{{posts_count}}'),
            $posts === [] => '',
            default => self::shorten(implode(' · ', array_map(static fn (array $post): string => self::inert((string) $post['title']), array_slice($posts, 0, self::PREVIEW_TITLES))), 200),
        };
        $name = (string) __('newsletter.digest.template_' . $config['template']);

        return [
            'name' => mb_substr($name . ($found['label'] !== '' && $config['period'] !== 'all' ? ': ' . $found['label'] : ' ' . date('d.m.Y')) . ($topics !== [] ? ' (' . implode(', ', $topics) . ')' : ''), 0, 180),
            'subject' => mb_substr(NewsletterI18n::t('newsletter.digest.subject_' . $kind, $locale, $argument), 0, 255),
            'preview_text' => $preview,
        ];
    }

    /**
     * Inhalt einer neuen Kampagne: Anrede, Einleitung, Beitragsliste, Gruß.
     *
     * @param array<string, mixed> $config
     * @param array{posts: list<array<string, mixed>>, total: int} $found
     * @return array{content_html: string, content_text: string}
     */
    public static function compose(array $config, array $found): array
    {
        $locale = (string) $config['lang'];
        $intro = match ($config['template'] === 'month' && $config['period'] !== 'last_month' ? '' : $config['template']) {
            'month', 'popular', 'updated', 'selected', 'announcement', 'since_last' => (string) $config['template'],
            default => 'default',
        };
        $hello = NewsletterI18n::t('newsletter.digest.hello', $locale);
        $intro = NewsletterI18n::t('newsletter.digest.intro_' . $intro, $locale);
        $bye = NewsletterI18n::t('newsletter.digest.bye', $locale);
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $list = $config['template'] === 'announcement' ? ['html' => '', 'text' => ''] : self::blocks($config, $found);

        return [
            'content_html' => '<p>' . $e($hello) . "</p>\n<p>" . $e($intro) . "</p>\n" . ($list['html'] !== '' ? $list['html'] . "\n" : '') . '<p>' . $e($bye) . '<br>{{site_name}}</p>',
            'content_text' => $hello . "\n\n" . $intro . "\n\n" . ($list['text'] !== '' ? $list['text'] . "\n\n" : '') . $bye . "\n{{site_name}}",
        ];
    }

    /** @return array{html: string, text: string} Beitragsliste samt Markierungen */
    private static function blocks(array $config, array $found): array
    {
        $list = NewsletterDigestRenderer::render($config, $found['posts'], $found['total']);
        $strip = static fn (string $value): string => str_replace([self::MARKER_START, self::MARKER_END], '', $value);

        return [
            'html' => self::MARKER_START . "\n" . $strip(NewsletterRepository::html($list['html'])) . "\n" . self::MARKER_END,
            'text' => self::MARKER_START . "\n" . $strip(NewsletterRepository::plain($list['text'])) . "\n" . self::MARKER_END,
        ];
    }

    public static function hasList(string $content): bool
    {
        $start = strpos($content, self::MARKER_START);

        return $start !== false && strpos($content, self::MARKER_END, $start) !== false;
    }

    /** Liste zwischen den Markierungen ersetzen; ohne Markierungen bleibt der Inhalt, wie er ist. */
    private static function replaceList(string $content, string $block): string
    {
        if (!self::hasList($content)) {
            return $content;
        }
        $start = (int) strpos($content, self::MARKER_START);
        $end = (int) strpos($content, self::MARKER_END, $start) + strlen(self::MARKER_END);

        return substr($content, 0, $start) . $block . substr($content, $end);
    }

    /**
     * Liste einer Kampagne neu bestimmen.
     *
     * @param array<string, mixed> $campaign
     * @return array{content_html: string, content_text: string, digest: array<string, mixed>, preview_text?: string}|null null: keine Beiträge gefunden
     */
    public static function refresh(array $campaign, ?int $now = null): ?array
    {
        $digest = self::of($campaign);
        if ($digest === null) {
            return null;
        }
        $found = self::find($digest, self::context($campaign, $digest), $now);
        if ($found['posts'] === []) {
            return null;
        }
        $list = self::blocks($digest, $found);
        // Der vorgeschlagene Vorschautext nennt Titel der alten Liste und wechselt mit; ein eigener bleibt.
        $preview = self::suggest($digest, $found)['preview_text'];

        return [
            'content_html' => self::replaceList((string) ($campaign['content_html'] ?? ''), $list['html']),
            'content_text' => self::replaceList((string) ($campaign['content_text'] ?? ''), $list['text']),
            'digest' => self::state($digest, $found, self::autoPreview($campaign, $digest) ? $preview : '') + $digest,
        ] + (self::autoPreview($campaign, $digest) ? ['preview_text' => $preview] : []);
    }

    /**
     * Stand der Liste für `digest_json`: Anzahl, Zeitraum, enthaltene Beiträge (Nummer => Kennung ihrer Adresse) und der Vorschautext,
     * falls er noch der Vorschlag ist.
     *
     * @param array<string, mixed> $config
     * @param array{posts: list<array<string, mixed>>, period: array{from: ?string, to: string}|null, label: string} $found
     * @return array<string, mixed>
     */
    public static function state(array $config, array $found, string $preview = ''): array
    {
        $listed = [];
        foreach ($found['posts'] as $post) {
            if (!empty($post['own'])) {
                $listed[(int) $post['id']] = self::linkKey((string) $post['url']);
            }
        }

        return [
            'count' => count($found['posts']),
            'label' => $found['label'],
            'listed' => $listed,
            'preview_auto' => $preview !== '' ? self::textKey($preview) : '',
            'until' => in_array($config['template'], self::UP_TO_NOW, true) && !in_array($config['period'], ['last_month', 'custom', 'all'], true) ? (string) ($found['period']['to'] ?? '') : '',
        ];
    }

    /**
     * Beiträge, die im Inhalt noch verlinkt (oder im vorgeschlagenen Vorschautext genannt), aber nicht mehr öffentlich sind: gelöscht,
     * zurückgezogen, abgelaufen oder ohne diese Sprachfassung. Leer, wenn der Start die Liste ohnehin neu bestimmt.
     *
     * @param array<string, mixed> $campaign
     * @return list<string> Titel, bei gelöschten Beiträgen die Nummer
     */
    public static function withdrawn(array $campaign): array
    {
        $digest = self::of($campaign);
        if ($digest === null || $digest['listed'] === [] || ($digest['refresh'] && self::hasList((string) ($campaign['content_html'] ?? '')))) {
            return [];
        }
        $gone = (new NewsletterDigestPosts())->unavailable(array_keys($digest['listed']), $digest);
        if ($gone === []) {
            return [];
        }
        // Der Textteil zählt nur, wenn er die Mail ergibt, siehe NewsletterMailer::content().
        $html = trim((string) ($campaign['content_html'] ?? ''));
        preg_match_all('#href\s*=\s*["\']([^"\']+)["\']|(https?://[^\s<>"\']+)#i', $html !== '' ? $html : (string) ($campaign['content_text'] ?? ''), $links, PREG_SET_ORDER);
        $present = [];
        foreach ($links as $link) {
            $present[self::linkKey($link[2] ?? $link[1])] = true;
        }
        $named = self::autoPreview($campaign, $digest) ? array_slice(array_keys($digest['listed']), 0, self::PREVIEW_TITLES) : [];

        return array_values(array_filter($gone, static fn (int $id): bool => isset($present[$digest['listed'][$id]]) || in_array($id, $named, true), ARRAY_FILTER_USE_KEY));
    }

    /** Ist der Vorschautext noch der Vorschlag mit den Titeln der ersten Beiträge? */
    private static function autoPreview(array $campaign, array $digest): bool
    {
        return $digest['preview_auto'] !== '' && self::textKey((string) ($campaign['preview_text'] ?? '')) === $digest['preview_auto'];
    }

    private static function textKey(string $text): string
    {
        return substr(hash('sha256', NewsletterRepository::text($text, 255)), 0, 12);
    }

    /** Kennung einer Adresse, gleich für die Schreibweisen vor und nach dem Purifier. */
    private static function linkKey(string $url): string
    {
        return substr(hash('sha256', rawurldecode(html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 0, 12);
    }

    /**
     * Felder einer Kampagne für den Versand festlegen: Liste bei Bedarf neu bestimmen, Betreff und Vorschautext ohne offene Platzhalter
     * der Beitragsliste. Kopien der Kampagne bekommen die Vorlage dieser beiden Texte zurück (sources()).
     *
     * @param array<string, mixed> $campaign
     * @return array<string, string>|null Spalte => Wert; null: keine Beiträge, es geht nichts hinaus
     */
    public static function freeze(array $campaign, ?int $now = null): ?array
    {
        $digest = self::of($campaign);
        if ($digest === null) {
            return [];
        }
        $fields = [];
        if ($digest['refresh'] && self::hasList((string) ($campaign['content_html'] ?? ''))) {
            $fresh = self::refresh($campaign, $now);
            if ($fresh === null) {
                return null;
            }
            $digest = $fresh['digest'];
            $fields = ['content_html' => $fresh['content_html'], 'content_text' => $fresh['content_text']];
            $campaign['preview_text'] = $fresh['preview_text'] ?? ($campaign['preview_text'] ?? '');
        }
        foreach (['subject' => 'subject_source', 'preview_text' => 'preview_source'] as $field => $source) {
            $text = (string) ($campaign[$field] ?? '');
            $filled = mb_substr(self::fill($text, $digest), 0, 255);
            $digest[$source] = $filled !== $text ? $text : '';
            $fields[$field] = $filled;
        }
        $digest['notice'] = null;

        return $fields + ['digest_json' => self::encode($digest)];
    }

    /**
     * Betreff und Vorschautext, wie sie vor dem Versand standen.
     *
     * @param array<string, mixed> $campaign
     * @return array<string, string>
     */
    public static function sources(array $campaign): array
    {
        $digest = self::of($campaign) ?? [];

        return array_filter(['subject' => (string) ($digest['subject_source'] ?? ''), 'preview_text' => (string) ($digest['preview_source'] ?? '')], static fn (string $text): bool => $text !== '');
    }

    /**
     * Platzhalter der Beitragsliste füllen und Markierungen entfernen.
     *
     * @param array<string, mixed>|null $digest aus of()
     */
    public static function fill(string $text, ?array $digest): string
    {
        $values = ['start' => '', 'end' => ''];
        if ($digest !== null) {
            $values += ['count' => (string) (int) $digest['count'], 'period' => htmlspecialchars((string) $digest['label'], ENT_QUOTES, 'UTF-8')];
        }

        return (string) preg_replace_callback('/\{\{\s*posts_([a-z]+)\s*\}\}/', static fn (array $match): string => $values[$match[1]] ?? $match[0], $text);
    }

    /** @param array<string, mixed> $digest */
    public static function encode(array $digest): string
    {
        return json_encode(array_filter($digest, static fn (mixed $value): bool => $value !== null && $value !== ''), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * Fremder Text in Mails: Zwei geschweifte Klammern stehen mit Leerzeichen da, damit sie kein Platzhalter sind. Unsichtbare Zeichen
     * fallen vorher weg, sonst entstünde aus ihnen später doch einer.
     */
    public static function inert(string $text): string
    {
        $text = (string) preg_replace('/[^\P{C}\n\t]+/u', '', mb_scrub($text, 'UTF-8'));

        return trim((string) preg_replace(['/\{(?=\{)/', '/\s+/u'], ['{ ', ' '], $text));
    }

    /** Kürzt an einer Wortgrenze. */
    public static function shorten(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > $max / 2 ? mb_substr($cut, 0, $space) : $cut, " \t,;:–-") . '…';
    }

    /** @return array{segment: string, locale: string, campaign: int} */
    private static function context(array $campaign, array $digest): array
    {
        return [
            'segment' => (string) ($campaign['segment_slug'] ?? ''),
            'locale' => (string) (($campaign['locale'] ?? '') ?: $digest['lang']),
            'campaign' => (int) ($campaign['id'] ?? 0),
        ];
    }

    private static function day(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value && $value >= '1970-01-01' ? $value : '';
    }

    /** @return list<int> */
    private static function ids(mixed $value): array
    {
        $value = is_string($value) ? explode(',', $value) : (is_array($value) ? $value : []);
        $ids = array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, array_slice($value, 0, 2000));

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }
}
