<?php
declare(strict_types=1);

/**
 * Newsletter – Kampagne aus Beiträgen (4.5.1): Vorlagen anbieten, Auswahl einlesen, Vorschau, Entwurf anlegen, Liste neu laden.
 *
 * Ablauf ohne JavaScript: `preview_digest` leitet auf die Seite mit der Auswahl in der Adresse um, `create_digest` legt den Entwurf an.
 * Geänderte Texte (Name, Betreff, Vorschautext) merkt sich dabei die Sitzung, damit sie nicht in Serverprotokollen stehen.
 *
 * @package CMS\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Database;
use CMS\Services\Content\Translation\TermTranslationService;
use CMS\Services\Newsletter\NewsletterDigest;
use CMS\Services\Newsletter\NewsletterDigestPosts;
use CMS\Services\Newsletter\NewsletterRepository;
use CMS\Services\Newsletter\NewsletterSettings;

final class NewsletterDigestForm
{
    public const ICONS = ['hours24' => 'clock', 'hours72' => 'clock-hour-3', 'days7' => 'calendar-week', 'category' => 'folder', 'tag' => 'tag', 'month' => 'calendar-stats',
        'since_last' => 'mail-forward', 'popular' => 'flame', 'updated' => 'refresh', 'selected' => 'checkbox', 'custom' => 'calendar-event', 'announcement' => 'speakerphone'];
    private const TAG_LIMIT = 300;
    private const SESSION = 'newsletter_digest_text';
    /** Felder der Auswahl, deren Änderung eine neue Vorschau verlangt. */
    private const OPTIONS = ['template', 'period', 'from', 'to', 'cats', 'sub', 'tags', 'lang', 'other', 'sort', 'max', 'images', 'mode', 'group'];

    /**
     * Vorlagen, die mit den vorhandenen Daten etwas ergeben.
     *
     * @return list<string>
     */
    public static function available(): array
    {
        $db = Database::instance();
        $p = $db->getPrefix();
        $has = static fn (string $sql): bool => $db->get_var($sql) !== null;
        if (!$has("SELECT 1 FROM {$p}posts WHERE status = 'published' LIMIT 1")) {
            return ['announcement'];
        }
        $missing = array_keys(array_filter([
            'category' => !$has("SELECT 1 FROM {$p}post_categories LIMIT 1"),
            'tag' => !$has("SELECT 1 FROM {$p}post_tags LIMIT 1"),
            'since_last' => !$has("SELECT 1 FROM {$p}newsletter_campaigns WHERE status IN ('sending', 'sent') LIMIT 1"),
            'popular' => !(new NewsletterDigestPosts())->hasViews(),
            'updated' => !$has("SELECT 1 FROM {$p}posts WHERE content_updated_at IS NOT NULL LIMIT 1"),
        ]));

        return array_values(array_diff(NewsletterDigest::TEMPLATES, $missing));
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>|null null: unbekannte Vorlage
     */
    public static function data(array $query): ?array
    {
        $available = self::available();
        $template = is_string($query['template'] ?? null) ? $query['template'] : '';
        if (!in_array($template, $available, true)) {
            return null;
        }
        // Frischer Aufruf einer Vorlage: gemerkte Texte einer früheren Auswahl gelten nicht mehr.
        if (!isset($query['period'])) {
            unset($_SESSION[self::SESSION]);
        }
        $config = NewsletterDigest::normalize($query);
        $segments = NewsletterRepository::instance()->adminSegments();
        $segment = self::segment($query, $segments);
        $search = is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 100) : '';
        $found = NewsletterDigest::find($config, self::context($config, $segment), null, true);
        $chosen = ['posts' => array_values(array_filter($found['posts'], static fn (array $post): bool => empty($post['excluded'])))] + $found;
        $candidates = [];
        if ($template === 'selected') {
            $known = array_column($found['posts'], 'id');
            $candidates = array_values(array_filter(
                (new NewsletterDigestPosts())->candidates($config, ['from' => null, 'to' => date('Y-m-d H:i:s')], $search),
                static fn (array $post): bool => !in_array($post['id'], $known, true)
            ));
        }
        $suggested = NewsletterDigest::suggest($config, $chosen, self::topics($config));
        $texts = $_SESSION[self::SESSION] ?? null;
        $texts = is_array($texts) && ($texts['template'] ?? '') === $template ? array_intersect_key($texts, $suggested) : [];

        return [
            'view' => 'digest',
            'template' => $template,
            'config' => $config,
            'periods' => array_values(array_filter(NewsletterDigest::PERIODS, static fn (string $period): bool => $period !== 'since_last' || in_array('since_last', $available, true))),
            'sorts' => array_values(array_filter(NewsletterDigest::SORTS, static fn (string $sort): bool => $sort !== 'views' || in_array('popular', $available, true))),
            'languages' => NewsletterDigest::languages(),
            'categories' => self::categories(),
            'tags' => self::tags($config['tags']),
            'tags_more' => (int) Database::instance()->get_var('SELECT COUNT(*) FROM ' . Database::instance()->getPrefix() . 'post_tags') > self::TAG_LIMIT,
            'found' => $found,
            'chosen' => count($chosen['posts']),
            'candidates' => $candidates,
            'search' => $search,
            'segments' => $segments,
            'segment' => $segment,
            'suggested' => $suggested,
            'texts' => $texts + $suggested,
            'hash' => self::hash($config, $segment),
        ];
    }

    /** @param array<string, mixed> $post */
    public static function preview(array $post): array
    {
        $config = self::fromPost($post);
        self::rememberTexts($post, $config['template']);

        return ['success' => true, 'message' => (string) __('newsletter.digest.preview_updated'), '__redirect' => self::url($config, $post)];
    }

    /** @param array<string, mixed> $post */
    public static function create(array $post, int $userId): array
    {
        $config = self::fromPost($post);
        $segment = self::segment($post, NewsletterRepository::instance()->adminSegments());
        if ($config['template'] !== 'announcement' && !hash_equals(self::hash($config, $segment), is_string($post['options_hash'] ?? null) ? $post['options_hash'] : '')) {
            // Auswahl geändert, ohne die Beiträge noch einmal zu sehen: erst zeigen, dann anlegen.
            self::rememberTexts($post, $config['template']);

            return ['success' => true, 'type' => 'info', 'message' => (string) __('newsletter.digest.options_changed'), '__redirect' => self::url($config, $post)];
        }
        $found = NewsletterDigest::find($config, self::context($config, $segment));
        $fail = static function (string $key) use ($post, $config): array {
            self::rememberTexts($post, $config['template']);

            return ['success' => false, 'error' => (string) __($key), '__redirect' => self::url($config, $post)];
        };
        $incomplete = match ($config['template']) {
            'category' => $config['cats'] === [] ? 'newsletter.digest.need_category' : '',
            'tag' => $config['tags'] === [] ? 'newsletter.digest.need_tag' : '',
            default => '',
        };
        if ($incomplete !== '') {
            return $fail($incomplete);
        }
        // Ohne Beiträge nur, wenn die Liste erst beim Versand entsteht.
        if ($config['template'] !== 'announcement' && $found['posts'] === [] && !$config['refresh']) {
            return $fail('newsletter.digest.nothing_found');
        }

        // Nicht geänderte Vorschläge noch einmal bilden: Seit der Vorschau können Beiträge abgewählt sein.
        $texts = $suggestedTexts = NewsletterDigest::suggest($config, $found, self::topics($config));
        foreach ($texts as $field => $fresh) {
            $value = is_string($post[$field] ?? null) ? trim($post[$field]) : '';
            $suggested = is_string($post['suggested'][$field] ?? null) ? trim($post['suggested'][$field]) : null;
            $texts[$field] = $value === $suggested ? $fresh : $value;
        }
        $automatic = $texts['preview_text'] === $suggestedTexts['preview_text'];
        $repo = NewsletterRepository::instance();
        $result = $repo->saveCampaign($texts + [
            'segment_slug' => $segment,
            'locale' => self::campaignLocale($config),
        ] + NewsletterDigest::compose($config, $found), 0, $userId);
        if (empty($result['success'])) {
            return $fail('newsletter.error.campaign_required');
        }
        $id = (int) $result['id'];
        if ($config['template'] !== 'announcement') {
            $repo->setCampaignDigest($id, NewsletterDigest::encode($config + NewsletterDigest::state($config, $found, $automatic ? $texts['preview_text'] : '')));
        }
        unset($_SESSION[self::SESSION]);
        AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, 'newsletter.campaign.digest', 'Newsletter-Kampagne aus Beiträgen angelegt', 'newsletter_campaign', $id, [
            'template' => $config['template'],
            'posts' => count($found['posts']),
        ]);

        return [
            'success' => true,
            'message' => (string) __($config['template'] === 'announcement' ? 'newsletter.digest.created_announcement' : 'newsletter.digest.created'),
            '__redirect' => NewsletterModule::url(['section' => 'campaign', 'id' => $id]),
        ];
    }

    /** Beitragsliste eines Entwurfs oder einer geplanten Kampagne sofort neu bestimmen. */
    public static function refresh(int $id): array
    {
        $repo = NewsletterRepository::instance();
        $campaign = $repo->campaign($id);
        $redirect = ['__redirect' => NewsletterModule::url(['section' => 'campaign', 'id' => $id])];
        if ($campaign === null || !in_array($campaign['status'], ['draft', 'scheduled'], true) || NewsletterDigest::of($campaign) === null) {
            return ['success' => false, 'error' => (string) __('newsletter.error.campaign_not_sendable')] + $redirect;
        }
        if (!NewsletterDigest::hasList((string) $campaign['content_html'])) {
            return ['success' => false, 'error' => (string) __('newsletter.digest.markers_missing')] + $redirect;
        }
        $fresh = NewsletterDigest::refresh($campaign);
        if ($fresh === null) {
            return ['success' => false, 'error' => (string) __('newsletter.digest.nothing_found')] + $redirect;
        }
        $digest = $fresh['digest'];
        unset($fresh['digest']);
        $result = $repo->saveCampaign($fresh + $campaign, $id);
        if (empty($result['success'])) {
            return $result + $redirect;
        }
        $repo->setCampaignDigest($id, NewsletterDigest::encode(['notice' => null] + $digest));

        return ['success' => true, 'message' => sprintf((string) __('newsletter.digest.refreshed'), $digest['count'])] + $redirect;
    }

    /**
     * Häkchen „beim Versand aktualisieren“ nach dem Speichern einer Kampagne übernehmen.
     *
     * @param array<string, mixed> $post
     * @return string Hinweis, falls die Markierungen im Inhalt fehlen, sonst leer
     */
    public static function afterSave(int $id, array $post): string
    {
        $repo = NewsletterRepository::instance();
        $campaign = $repo->campaign($id);
        $digest = $campaign !== null ? NewsletterDigest::of($campaign) : null;
        if ($digest === null || empty($post['digest_present']) || !in_array($campaign['status'], ['draft', 'scheduled'], true)) {
            return '';
        }
        $wanted = !empty($post['digest_refresh']);
        $possible = NewsletterDigest::hasList((string) $campaign['content_html']);
        $repo->setCampaignDigest($id, NewsletterDigest::encode(['refresh' => $wanted && $possible, 'notice' => null] + $digest));

        return $wanted && !$possible ? (string) __('newsletter.digest.markers_missing') : '';
    }

    /**
     * Auswahl auf eine Kopie übertragen; $source ist die Vorlage der Kopie.
     *
     * @param array<string, mixed> $source
     */
    public static function copy(array $source, int $id): void
    {
        $digest = NewsletterDigest::of($source);
        if ($digest !== null && $id > 0) {
            NewsletterRepository::instance()->setCampaignDigest($id, NewsletterDigest::encode(['notice' => null, 'subject_source' => '', 'preview_source' => ''] + $digest));
        }
    }

    /**
     * Auswahl aus dem Formular. Schalter stehen dort immer als 0 oder 1, abgewählte Beiträge ergeben sich aus den gezeigten.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private static function fromPost(array $post): array
    {
        $shown = is_string($post['shown'] ?? null) ? array_filter(array_map('intval', explode(',', $post['shown']))) : [];
        $checked = is_array($post['posts'] ?? null) ? array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $post['posts']) : [];
        $raw = ($post['template'] ?? '') === 'selected' ? ['ids' => $checked] : ['exclude' => array_diff($shown, $checked)];
        $raw['tags'] = [...(is_array($post['tags'] ?? null) ? $post['tags'] : []), ...self::tagIds(is_string($post['tag_names'] ?? null) ? $post['tag_names'] : '')];
        foreach (['ids', 'exclude'] as $field) {
            unset($post[$field]);
        }
        $post['cats'] ??= [];

        return NewsletterDigest::normalize($raw + $post);
    }

    /** @return list<int> Schlagwörter nach Namen, durch Komma getrennt */
    private static function tagIds(string $names): array
    {
        $names = array_slice(array_values(array_filter(array_map('trim', explode(',', $names)), static fn (string $name): bool => $name !== '')), 0, 50);
        if ($names === []) {
            return [];
        }
        $db = Database::instance();

        return array_map('intval', $db->get_col("SELECT id FROM {$db->getPrefix()}post_tags WHERE name IN (" . implode(', ', array_fill(0, count($names), '?')) . ')', $names));
    }

    /** Adresse der Vorschau: nur Schlüssel, Nummern und die Suche, keine Texte. */
    private static function url(array $config, array $post): string
    {
        $query = ['section' => 'digest'];
        foreach ([...self::OPTIONS, 'refresh', 'ids', 'exclude'] as $field) {
            $value = $config[$field];
            $query[$field] = is_bool($value) ? ($value ? '1' : '0') : (is_array($value) ? implode(',', $value) : (string) $value);
        }
        foreach (['segment', 'q'] as $field) {
            $query[$field] = is_string($post[$field] ?? null) ? mb_substr(trim($post[$field]), 0, 120) : '';
        }

        return NewsletterModule::url($query) . '#nlDigestPosts';
    }

    /** Von Hand geänderte Texte für die nächste Vorschau merken; unveränderte Vorschläge passen sich der Auswahl an. */
    private static function rememberTexts(array $post, string $template): void
    {
        $texts = ['template' => $template];
        foreach (['name' => 180, 'subject' => 255, 'preview_text' => 255] as $field => $length) {
            $value = is_string($post[$field] ?? null) ? trim($post[$field]) : '';
            $suggested = is_string($post['suggested'][$field] ?? null) ? trim($post['suggested'][$field]) : '';
            if ($value !== $suggested && ($value !== '' || $field === 'preview_text')) {
                $texts[$field] = mb_substr($value, 0, $length);
            }
        }
        $_SESSION[self::SESSION] = $texts;
    }

    private static function hash(array $config, string $segment): string
    {
        return substr(hash('sha256', serialize([array_map(static fn (string $field): mixed => $config[$field], self::OPTIONS), $segment])), 0, 32);
    }

    private static function campaignLocale(array $config): string
    {
        return count(NewsletterDigest::languages()) > 1 ? (string) $config['lang'] : '';
    }

    /** @return array{segment: string, locale: string} */
    private static function context(array $config, string $segment): array
    {
        return ['segment' => $segment, 'locale' => self::campaignLocale($config) ?: (string) $config['lang']];
    }

    /** @param array<string, mixed> $segments */
    private static function segment(array $input, array $segments): string
    {
        $segment = is_string($input['segment'] ?? null) ? NewsletterSettings::slug($input['segment']) : '';

        return isset($segments[$segment]) ? $segment : '';
    }

    /** @return list<string> */
    private static function topics(array $config): array
    {
        $names = [];
        foreach (['category' => ['post_categories', $config['cats']], 'tag' => ['post_tags', $config['tags']]] as $type => [$table, $ids]) {
            $ids = array_slice($ids, 0, 5);
            if ($ids === []) {
                continue;
            }
            $db = Database::instance();
            foreach ($db->execute("SELECT * FROM {$db->getPrefix()}{$table} WHERE id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY name', $ids)->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
                $names[] = (string) TermTranslationService::getInstance()->localize($type, $row, (string) $config['lang'])['name'];
            }
        }

        return $names;
    }

    /** @return list<array{id: int, name: string, depth: int}> Kategorien als Baum, in der Reihenfolge der Website */
    private static function categories(): array
    {
        $db = Database::instance();
        $children = $names = [];
        foreach ($db->execute("SELECT id, name, parent_id FROM {$db->getPrefix()}post_categories ORDER BY sort_order, name, id")->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
            $children[(int) ($row['parent_id'] ?? 0)][] = (int) $row['id'];
        }
        $list = $seen = [];
        $walk = static function (int $parent, int $depth) use (&$walk, &$list, &$seen, $children, $names): void {
            foreach ($children[$parent] ?? [] as $id) {
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    $list[] = ['id' => $id, 'name' => $names[$id], 'depth' => min(3, $depth)];
                    $walk($id, $depth + 1);
                }
            }
        };
        $walk(0, 0);
        // Übergeordnete Kategorie gelöscht oder im Kreis zugeordnet: trotzdem wählbar.
        foreach ($names as $id => $name) {
            if (!isset($seen[$id])) {
                $list[] = ['id' => $id, 'name' => $name, 'depth' => 0];
            }
        }

        return $list;
    }

    /**
     * @param list<int> $selected
     * @return list<array{id: int, name: string}> häufigste Schlagwörter und die gewählten, nach Namen
     */
    private static function tags(array $selected): array
    {
        $db = Database::instance();
        $table = $db->getPrefix() . 'post_tags';
        $rows = $db->execute("SELECT id, name FROM {$table} ORDER BY post_count DESC, name LIMIT " . self::TAG_LIMIT)->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        $missing = array_values(array_diff($selected, array_map('intval', array_column($rows, 'id'))));
        if ($missing !== []) {
            $rows = [...$rows, ...($db->execute("SELECT id, name FROM {$table} WHERE id IN (" . implode(', ', array_fill(0, count($missing), '?')) . ')', $missing)->fetchAll(\PDO::FETCH_ASSOC) ?: [])];
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']], $rows);
    }
}
