<?php
/**
 * CMS WordPress Importer – Herkunft und Ziel eines Eintrags
 *
 * Vorschau und Import entscheiden hier gemeinsam, ob ein Beitrag oder eine Seite angelegt, als englische Fassung ergänzt oder
 * übersprungen wird. Bis 3.2.3 entschieden beide getrennt und kamen zu verschiedenen Ergebnissen.
 *
 * @package CMS_Importer
 */

declare(strict_types=1);

use CMS\Services\Content\Translation\EnglishTextReader;

if (!defined('ABSPATH')) {
    exit;
}

if (defined('CMS_IMPORTER_SERVICE_TARGETS_TRAIT_LOADED') || trait_exists('CMS_Importer_Service_Targets_Trait', false)) {
    return;
}

define('CMS_IMPORTER_SERVICE_TARGETS_TRAIT_LOADED', true);

trait CMS_Importer_Service_Targets_Trait
{
    /** Adresse der WordPress-Website dieser Datei (ohne Schema, „www.“ und Schrägstrich am Ende); leer = unbekannt. */
    private string $source_base = '';

    /** @var list<string> Adressen aller bisher importierten Websites */
    private array $known_source_bases = [];

    /** @var array<string, true> weitere Domains der Einträge dieser Datei (mehrsprachige Websites mit eigener Domain je Sprache) */
    private array $source_hosts = [];

    /** Adresse des Eintrags, der gerade verarbeitet wird. */
    private string $current_source_url = '';

    /** @var array<int, array{slug: string, parent: int}> Seiten dieser Datei nach WordPress-ID */
    private array $page_index = [];

    /** @var array<string, int> Hinweise für Meldung und Bericht: Text => Anzahl */
    private array $notices = [];

    // ── Herkunft ──────────────────────────────────────────────────────────────

    /**
     * WordPress-IDs und Kurzadressen gelten nur innerhalb einer Website. Als Kennung dient `wp:base_blog_url`: In einem
     * WordPress-Netzwerk ist `wp:base_site_url` für alle Websites gleich.
     */
    private function set_import_source(\CMS\Database $db, string $p, array $parsed, bool $remember): void
    {
        $site = is_array($parsed['site'] ?? null) ? $parsed['site'] : [];
        $this->source_base = '';
        if (($parsed['source_format'] ?? 'wxr') === 'wxr') {
            foreach (['base_blog_url', 'base_site_url', 'link'] as $field) {
                $this->source_base = $this->normalize_source_address((string) ($site[$field] ?? ''));
                if ($this->source_base !== '') {
                    break;
                }
            }
        }

        $this->source_hosts = [];
        if ($this->source_base !== '') {
            foreach (['posts', 'pages', 'others'] as $kind) {
                foreach ((array) ($parsed[$kind] ?? []) as $entry) {
                    $this->source_hosts[$this->source_host((string) ($entry['link'] ?? ''))] = true;
                }
            }
            unset($this->source_hosts[''], $this->source_hosts[$this->source_host('https://' . $this->source_base)]);
        }

        $this->page_index = [];
        foreach ((array) ($parsed['pages'] ?? []) as $page) {
            $this->page_index[(int) ($page['wp_id'] ?? 0)] = ['slug' => (string) ($page['slug'] ?? ''), 'parent' => (int) ($page['parent_id'] ?? 0)];
        }

        $stored = json_decode((string) ($db->get_var("SELECT option_value FROM {$p}settings WHERE option_name = ? LIMIT 1", [self::SOURCES_OPTION]) ?? ''), true);
        $this->known_source_bases = array_values(array_filter(is_array($stored) ? $stored : [], 'is_string'));
        if ($this->source_base === '' || in_array($this->source_base, $this->known_source_bases, true)) {
            return;
        }
        $this->known_source_bases[] = $this->source_base;
        if ($remember) {
            $this->store_private_option($db, $p, self::SOURCES_OPTION, $this->known_source_bases);
        }
    }

    /** Einstellung nur für den Importer (nicht autoload). */
    private function store_private_option(\CMS\Database $db, string $p, string $name, array $value): void
    {
        $db->execute(
            "INSERT INTO {$p}settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 0",
            [$name, (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]
        );
    }

    private function normalize_source_address(string $url): string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (preg_match('#^(?:https?:)?//(?:www\.)?([^/?\#]+)(.*)$#i', $url, $match) !== 1) {
            return '';
        }

        return rtrim($this->safe_lower($match[1]) . $match[2], '/');
    }

    private function source_host(string $url): string
    {
        return explode('/', explode('?', $this->normalize_source_address($url), 2)[0], 2)[0];
    }

    /** Adresse für die Import-Zuordnung; ohne Link die Kurzadresse, damit die Zeile ihrer Website zugeordnet bleibt. */
    private function item_source_url(array $item): string
    {
        $link = trim((string) ($item['link'] ?? ''));
        if ($link !== '' || $this->source_base === '') {
            return $link;
        }

        return 'https://' . $this->source_base . '/?p=' . (int) ($item['wp_id'] ?? 0);
    }

    /**
     * Gehört eine Import-Zuordnung zur Website dieser Datei? Ohne Adresse (Datei oder Zeile) gilt sie wie bis 3.2.3 als eigene.
     * Bei ineinanderliegenden Adressen (Netzwerk mit Unterordnern) zählt die längste passende.
     */
    private function mapping_belongs_to_source(?string $sourceUrl): bool
    {
        $address = $this->normalize_source_address((string) $sourceUrl);
        if ($this->source_base === '' || $address === '' || $address === $this->normalize_source_address($this->current_source_url)) {
            return true;
        }

        $owner = '';
        foreach ($this->known_source_bases as $base) {
            if (strlen($base) > strlen($owner) && ($address === $base || str_starts_with($address, $base . '/') || str_starts_with($address, $base . '?'))) {
                $owner = $base;
            }
        }

        return $owner === $this->source_base || ($owner === '' && isset($this->source_hosts[$this->source_host((string) $sourceUrl)]));
    }

    /**
     * Wer hat ein vorhandenes Ziel angelegt?
     *
     * @return string `cms` (nicht der Importer), `self` (dieser Eintrag), `entry` (anderer Eintrag dieser Website), `other` (andere Website)
     */
    private function resolve_target_owner(\CMS\Database $db, string $p, string $targetType, int $targetId, string $sourceType, int $sourceWpId): string
    {
        $rows = $db->get_results(
            "SELECT source_type, source_wp_id, source_url FROM {$p}import_items WHERE target_type = ? AND target_id = ? AND target_created = 1 ORDER BY id DESC",
            [$targetType, $targetId]
        );
        $address = $this->normalize_source_address($this->current_source_url);
        $owner = 'cms';
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!$this->mapping_belongs_to_source((string) ($row->source_url ?? ''))) {
                $owner = $owner === 'cms' ? 'other' : $owner;
                continue;
            }
            // Gleiche Adresse zählt auch bei anderer ID: Ein neu aufgesetztes WordPress vergibt neue IDs.
            if ((string) $row->source_type === $sourceType && ((int) $row->source_wp_id === $sourceWpId
                || ($address !== '' && $this->normalize_source_address((string) ($row->source_url ?? '')) === $address))) {
                return 'self';
            }
            $owner = 'entry';
        }

        return $owner;
    }

    // ── Status und Hinweise ───────────────────────────────────────────────────

    /**
     * Zielstatus eines Eintrags (4.4.6): Passwortgeschütztes und Einträge unbekannter Inhaltstypen werden nie direkt
     * veröffentlicht. 365CMS kennt keinen Passwortschutz je Beitrag, und ob ein fremder Typ öffentlich war, steht nicht im Export.
     */
    private function resolve_item_status(array $item, bool $isCustomType): string
    {
        $status = self::STATUS_MAP[$item['post_status'] ?? ''] ?? 'draft';

        return $status === 'published' && ($isCustomType || !empty($item['password_protected'])) ? 'draft' : $status;
    }

    private function resolve_status_skip_reason(array $item, string $status, bool $isCustomType): string
    {
        if ($this->should_skip_item_by_locale_filter($item)) {
            return $this->get_locale_filter_skip_reason($item);
        }
        if ($isCustomType && !$this->options['import_custom_types']) {
            return 'Custom Post Types deaktiviert';
        }
        if ($status === 'trash' && !$this->options['import_trashed']) {
            return 'Papierkorb-Elemente deaktiviert';
        }
        if ($status === 'draft' && !$this->options['import_drafts']) {
            return match (true) {
                (self::STATUS_MAP[$item['post_status'] ?? ''] ?? 'draft') === 'draft' => 'Entwürfe deaktiviert',
                !empty($item['password_protected']) => 'Passwortgeschützt: nur als Entwurf möglich, Entwürfe deaktiviert',
                default => 'Eigener Inhaltstyp: nur als Entwurf möglich, Entwürfe deaktiviert',
            };
        }

        return '';
    }

    /** @return list<string> Hinweise zu einem übernommenen Eintrag */
    private function item_notices(array $item, bool $isCustomType): array
    {
        if ((self::STATUS_MAP[$item['post_status'] ?? ''] ?? 'draft') === 'trash') {
            return [];
        }
        if (!empty($item['password_protected'])) {
            return ['In WordPress passwortgeschützt, nur als Entwurf übernommen'];
        }

        return $isCustomType && $this->resolve_item_status($item, false) === 'published'
            ? ['Inhaltstyp „' . (string) ($item['post_type'] ?? '') . '“ nur als Entwurf übernommen, bitte prüfen und veröffentlichen']
            : [];
    }

    /** @return list<string> Felder mit Adressen über 500 Zeichen (Grenze der Datenbankspalten) */
    private function long_seo_urls(array $seo): array
    {
        return array_values(array_filter(
            ['canonical_url', 'og_image', 'twitter_image'],
            static fn (string $field): bool => mb_strlen(trim((string) ($seo[$field] ?? ''))) > 500
        ));
    }

    /** @return list<string> */
    private function long_url_notices(array $seo): array
    {
        return $this->long_seo_urls($seo) !== []
            ? ['Canonical oder Social-Bild mit mehr als 500 Zeichen nicht übernommen, bitte im Editor neu setzen']
            : [];
    }

    /** @return list<string> */
    private function settings_notices(array $settingsBundle): array
    {
        return ($settingsBundle['placeholder_fields'] ?? []) !== []
            ? ['SEO-Texte mit WordPress-Platzhaltern (%sitename% …); 365CMS setzt sie bei der Ausgabe ein, bitte prüfen']
            : [];
    }

    /** Zum überschriebenen Inhalt wartet eine Arbeitsfassung (365CMS ab 4.5.0). @return list<string> */
    private function draft_notices(string $type, int $id): array
    {
        $service = \CMS\Services\Content\Drafts\ContentDraftService::class;

        return method_exists($service, 'countFor') && $service::getInstance()->countFor($type, [$id]) !== []
            ? ['Zum überschriebenen Inhalt gibt es eine Arbeitsfassung; bitte dort prüfen, welcher englische Text gilt']
            : [];
    }

    /** @param list<string> $notices */
    private function add_notices(array $notices): void
    {
        foreach ($notices as $notice) {
            $this->notices[$notice] = ($this->notices[$notice] ?? 0) + 1;
        }
    }

    /** @return array<string, int> Hinweise samt der beim Lesen ausgelassenen internen Typen */
    private function summarize_notices(array $parsed): array
    {
        $notices = $this->notices;
        foreach ((array) ($parsed['excluded_types'] ?? []) as $type => $count) {
            $notices['Interner WordPress-Typ „' . $type . '“ nicht übernommen'] = (int) $count;
        }

        return $notices;
    }

    // ── Ziel ──────────────────────────────────────────────────────────────────

    /**
     * Entscheidung für einen Beitrag oder eine Seite. Mit `$context` (Vorschau) zählen auch die Einträge derselben Datei, die
     * der Import bis dahin angelegt hätte.
     *
     * `comments`: `none` (nicht gezählt), `skip` (als übersprungen gezählt), `target` (mit `target` abgleichen).
     *
     * @return array{action: string, reason: string, status: string, slug: string, base_slug: string, locale: string, target: ?array, map: bool, comments: string}
     */
    private function plan_content_item(\CMS\Database $db, string $p, array $item, string $targetType, bool $isCustomType, ?array &$context = null): array
    {
        $this->current_source_url = $this->item_source_url($item);
        $status = $this->resolve_item_status($item, $isCustomType);
        $baseSlug = $this->resolve_target_slug($item, (string) ($item['title'] ?? ''));
        $plan = [
            'action' => 'skip', 'reason' => $this->resolve_status_skip_reason($item, $status, $isCustomType), 'status' => $status, 'slug' => $baseSlug,
            'base_slug' => $baseSlug, 'locale' => $this->resolve_item_locale($item), 'target' => null, 'map' => false, 'comments' => 'none',
        ];
        if ($plan['reason'] !== '') {
            return $plan;
        }

        $plan = $plan['locale'] !== 'de'
            ? $this->plan_localized_item($db, $p, $item, $targetType, $plan, $context)
            : $this->plan_primary_item($db, $p, $item, $targetType, $plan, $context);

        $gate = $this->publish_gate();
        if ($plan['action'] === 'create' && in_array($status, ['published', 'private'], true) && $gate?->holdsNew($targetType)) {
            $plan['status'] = 'draft';
        }
        if ($plan['action'] === 'merge' && $gate !== null && $gate->heldIds($targetType, [(int) ($plan['target']['target_id'] ?? 0)]) !== []) {
            return ['action' => 'skip', 'reason' => self::REASON_APPROVAL] + $plan;
        }

        if ($context !== null && $plan['action'] !== 'skip') {
            $this->remember_planned_item($item, $targetType, $plan, $context);
        }

        return $plan;
    }

    /**
     * Freigabepflicht ab 365CMS 4.5.0: Ein Konto ohne Freigaberecht legt nur Entwürfe an und ergänzt nichts Veröffentlichtes. Ältere
     * Versionen kennen sie nicht.
     */
    private function publish_gate(): ?\CMS\Services\Content\Approval\PublishGate
    {
        return method_exists('CMS\\Services\\Content\\Approval\\PublishGate', 'holdsNew') ? \CMS\Services\Content\Approval\PublishGate::instance() : null;
    }

    private function plan_primary_item(\CMS\Database $db, string $p, array $item, string $targetType, array $plan, ?array &$context): array
    {
        $sourceType = $this->content_source_type($item, $targetType);
        $wpId = (int) ($item['wp_id'] ?? 0);
        $skip = static fn (string $reason, ?array $target, bool $map = false): array => ['reason' => $reason, 'target' => $target, 'map' => $map, 'comments' => $target !== null ? 'target' : 'skip'] + $plan;

        if ($wpId > 0 && isset($context['planned_items'][$sourceType . '|' . $wpId])) {
            return $skip($this->options['skip_duplicates'] ? 'Bereits per Import-Mapping vorhanden' : 'Bereits in diesem Import angelegt', null);
        }

        if (!$this->options['skip_duplicates']) {
            // Nach einem Abbruch nicht doppelt anlegen, was dieser Import schon angelegt hat.
            $created = $this->find_mapping_created_in_this_import($db, $p, $sourceType, $wpId, $this->resolve_content_source_reference($item), $targetType);
            if ($created !== null) {
                return $skip('Bereits in diesem Import angelegt', $created);
            }

            return ['action' => 'create', 'slug' => $this->pick_unique_slug($db, $p, $targetType, $plan['base_slug'], !empty($item['slug']), $context)] + $plan;
        }

        $mapping = $this->find_existing_mapping_by_wp_id($db, $p, $sourceType, $wpId, $targetType, $context === null);
        if ($mapping !== null && !$this->is_misdirected_mapping($db, $p, $mapping, $item, $targetType, $plan['base_slug'])) {
            return $skip('Bereits per Import-Mapping vorhanden', $mapping);
        }

        $planned = $context['reserved_slugs'][$targetType][$plan['base_slug']] ?? null;
        $existing = $this->find_target_by_slug($db, $p, $targetType, $plan['base_slug']);
        if ($existing === null && $planned === null) {
            return ['action' => 'create'] + $plan;
        }

        $target = $existing !== null ? ['target_id' => (int) $existing->id, 'target_slug' => $plan['base_slug']] : null;
        $owner = $target !== null ? $this->resolve_target_owner($db, $p, $targetType, $target['target_id'], $sourceType, $wpId) : 'entry';
        if ($owner === 'other') {
            return $skip(self::REASON_OTHER_SOURCE, null);
        }
        $englishOnly = $existing !== null ? trim((string) $existing->title) === '' : !empty($planned['english_only']);
        if ($owner !== 'entry' || $englishOnly) {
            return $skip('Slug bereits vorhanden', $target, $target !== null);
        }

        // Ein anderer Eintrag derselben Website hat den Slug belegt (Unterseite mit gleichem Namen, eigener Inhaltstyp neben
        // einem Beitrag). 365CMS führt Seiten flach; der Eintrag erhält einen eigenen Slug, statt zu fehlen (4.4.6).
        $slug = $this->build_distinct_slug($item, $targetType, $plan['base_slug']);
        $distinct = $slug !== $plan['base_slug'] ? $this->find_target_by_slug($db, $p, $targetType, $slug) : null;
        if ($distinct !== null && $this->resolve_target_owner($db, $p, $targetType, (int) $distinct->id, $sourceType, $wpId) === 'self') {
            return $skip('Slug bereits vorhanden', ['target_id' => (int) $distinct->id, 'target_slug' => $slug], true);
        }

        return ['action' => 'create', 'slug' => $this->pick_unique_slug($db, $p, $targetType, $slug, true, $context)] + $plan;
    }

    private function find_target_by_slug(\CMS\Database $db, string $p, string $targetType, string $slug): ?object
    {
        return $db->get_row('SELECT id, title FROM ' . $p . ($targetType === 'page' ? 'pages' : 'posts') . ' WHERE slug = ? ORDER BY id ASC LIMIT 1', [$slug]);
    }

    private function plan_localized_item(\CMS\Database $db, string $p, array $item, string $targetType, array $plan, ?array &$context): array
    {
        $sourceType = $this->content_source_type($item, $targetType);
        $wpId = (int) ($item['wp_id'] ?? 0);
        $target = $this->find_preferred_localized_content_target($db, $p, $targetType, $sourceType, $this->resolve_content_source_reference($item), $plan['base_slug'], $item, $context);

        if ($target === null && $this->options['skip_duplicates']) {
            $mapping = $this->find_existing_mapping_by_wp_id($db, $p, $sourceType, $wpId, $targetType, $context === null);
            if (!$this->should_ignore_existing_source_mapping($mapping, $plan['base_slug'], $this->resolve_content_source_reference($item))) {
                $target = $mapping;
            }
        } elseif ($target === null) {
            $target = $this->find_mapping_created_in_this_import($db, $p, $sourceType, $wpId, $this->resolve_content_source_reference($item), $targetType);
        }

        if ($target === null) {
            return ['action' => 'create', 'slug' => $this->pick_unique_slug($db, $p, $targetType, $plan['base_slug'], !empty($item['slug']), $context)] + $plan;
        }

        $reason = isset($target['planned_slug'])
            ? $this->localized_skip_reason($plan['status'], (string) $target['status'], !empty($target['has_english']), null)
            : $this->stored_target_skip_reason($db, $p, $targetType, (int) $target['target_id'], $sourceType, $wpId, $plan['status'], $context);
        if ($reason === '') {
            return ['action' => 'merge', 'target' => $target] + $plan;
        }

        $sameSource = $reason !== self::REASON_OTHER_SOURCE && $plan['status'] === 'published' && !isset($target['planned_slug']);

        return ['reason' => $reason, 'target' => $target, 'comments' => $sameSource ? 'target' : 'skip'] + $plan;
    }

    private function stored_target_skip_reason(\CMS\Database $db, string $p, string $targetType, int $targetId, string $sourceType, int $wpId, string $status, ?array $context): string
    {
        $row = EnglishTextReader::find($targetType === 'page' ? 'page' : 'post', $targetId, ['title', 'content'], ['status']);
        if ($row === null) {
            return '';
        }
        if ($this->resolve_target_owner($db, $p, $targetType, $targetId, $sourceType, $wpId) === 'other') {
            return self::REASON_OTHER_SOURCE;
        }

        $entry = null;
        $mappings = $db->get_results(
            "SELECT log_id, source_type, source_wp_id, source_url, target_created FROM {$p}import_items WHERE target_type = ? AND target_id = ? ORDER BY id DESC",
            [$targetType, $targetId]
        );
        foreach (is_array($mappings) ? $mappings : [] as $mapping) {
            $sameLog = $this->log_id > 0 && (int) $mapping->log_id === $this->log_id;
            if ((string) $mapping->source_type === $sourceType && (int) $mapping->source_wp_id === $wpId && $this->mapping_belongs_to_source((string) ($mapping->source_url ?? ''))) {
                $entry = $sameLog ? 'log' : 'mapped';
                break;
            }
            // Ein anderer Eintrag dieses Imports hat die englische Fassung gerade geschrieben.
            if ($sameLog && (int) $mapping->target_created === 0) {
                $entry = 'taken';
            }
        }

        $hasEnglish = $this->is_english_filled($row['english']);

        return $this->localized_skip_reason($status, (string) ($row['status'] ?? ''), $hasEnglish || isset($context['english_targets'][$targetType . '|' . $targetId]), $entry);
    }

    /** Leer = die englische Fassung darf in das Ziel geschrieben werden. */
    private function localized_skip_reason(string $status, string $targetStatus, bool $hasEnglish, ?string $entry): string
    {
        // Beide Sprachen teilen sich in 365CMS einen Status: Privates würde mit dem deutschen Beitrag öffentlich (4.4.6).
        if ($status !== 'published' && !in_array($targetStatus, ['draft', 'trash'], true)) {
            return 'Englische Fassung war in WordPress nicht öffentlich, das Ziel ist es';
        }
        if ($entry === 'log') {
            return 'Bereits in diesem Import angelegt';
        }
        if ($entry === 'taken') {
            return 'Englische Fassung bereits vorhanden';
        }
        if (!$this->options['skip_duplicates']) {
            return '';
        }
        if ($entry === 'mapped') {
            return 'Bereits per Import-Mapping vorhanden';
        }

        return $hasEnglish ? 'Englische Fassung bereits vorhanden' : '';
    }

    private function is_empty_content(string $content): bool
    {
        $content = trim($content);
        if ($content === '') {
            return true;
        }
        $decoded = $content[0] === '{' ? json_decode($content, true) : null;

        return is_array($decoded) && ($decoded['blocks'] ?? null) === [];
    }

    private function content_source_type(array $item, string $targetType): string
    {
        return $targetType === 'page' ? 'page' : (string) ($item['post_type'] ?? 'post');
    }

    /**
     * Zuordnungen eines deutschen Eintrags, die nicht zu ihm gehören: Bis 3.2.3 bekam ein wegen gleichem Slug übersprungener
     * Eintrag eine Zuordnung zur Seite eines anderen Eintrags und wäre sonst dauerhaft als „vorhanden“ übersprungen worden.
     */
    private function is_misdirected_mapping(\CMS\Database $db, string $p, array $mapping, array $item, string $targetType, string $baseSlug): bool
    {
        if (!empty($mapping['target_created'])) {
            return false;
        }
        $owner = $this->resolve_target_owner($db, $p, $targetType, (int) $mapping['target_id'], $this->content_source_type($item, $targetType), (int) ($item['wp_id'] ?? 0));

        return $owner === 'entry' || $this->should_ignore_existing_source_mapping($mapping, $baseSlug, $this->resolve_content_source_reference($item));
    }

    /** Seiten aus ihrem Pfad (`jobs-team`), Beiträge anderer Typen mit dem Typ davor (`standort-berlin`). */
    private function build_distinct_slug(array $item, string $targetType, string $baseSlug): string
    {
        if ($targetType === 'page') {
            return $this->build_page_path_slug($item) ?: $baseSlug;
        }
        $type = (string) ($item['post_type'] ?? 'post');

        return $type === 'post' ? $baseSlug : $this->preserve_source_slug($type . '-' . $baseSlug);
    }

    /** Pfad einer Seite mit Bindestrichen, ohne Sprachkürzel; ohne Permalink (Entwurf) aus den übergeordneten Seiten. */
    private function build_page_path_slug(array $item): string
    {
        $address = (string) preg_replace('/[?#].*$/', '', $this->normalize_source_address((string) ($item['link'] ?? '')));
        if ($this->source_base !== '' && ($address === $this->source_base || str_starts_with($address, $this->source_base . '/'))) {
            $path = substr($address, strlen($this->source_base));
        } else {
            $path = str_contains($address, '/') ? substr($address, (int) strpos($address, '/')) : '';
        }

        $segments = array_values(array_filter(explode('/', $path), static fn (string $segment): bool => trim($segment) !== ''));
        if ($segments === []) {
            $segments = [(string) ($item['slug'] ?? '')];
            $parent = (int) ($item['parent_id'] ?? 0);
            for ($depth = 0; $depth < 20 && isset($this->page_index[$parent]); $depth++) {
                array_unshift($segments, $this->page_index[$parent]['slug']);
                $parent = $this->page_index[$parent]['parent'];
            }
        }
        $segments = array_filter($segments, fn (string $segment): bool => $segment !== '' && !$this->is_language_path_segment($segment));

        return $this->preserve_source_slug(implode('-', array_map(static fn (string $segment): string => rawurldecode($segment), $segments)));
    }

    private function pick_unique_slug(\CMS\Database $db, string $p, string $targetType, string $base, bool $preserve, ?array &$context): string
    {
        $table = $p . ($targetType === 'page' ? 'pages' : 'posts');

        return $context === null ? $this->unique_slug($db, $table, $base, $preserve) : $this->preview_unique_slug($db, $table, $base, $targetType, $context, $preserve);
    }

    /** Vorschau: was der Import mit diesem Eintrag anlegt, müssen die folgenden Einträge vorfinden. */
    private function remember_planned_item(array $item, string $targetType, array $plan, array &$context): void
    {
        $context['planned_items'][$this->content_source_type($item, $targetType) . '|' . (int) ($item['wp_id'] ?? 0)] = true;
        if ($plan['action'] === 'merge') {
            if (isset($plan['target']['planned_slug'])) {
                $context['reserved_slugs'][$targetType][$plan['target']['planned_slug']]['has_english'] = true;
            } else {
                $context['english_targets'][$targetType . '|' . (int) $plan['target']['target_id']] = true;
            }

            return;
        }

        $english = $plan['locale'] !== 'de';
        $context['reserved_slugs'][$targetType][$plan['slug']] = ['status' => $plan['status'], 'has_english' => $english, 'english_only' => $english];
        $reference = $this->resolve_content_source_reference($item);
        if ($reference !== null) {
            $context['planned_references'][$targetType . '|' . $this->content_source_type($item, $targetType) . '|' . $reference] = $plan['slug'];
        }
    }

    /**
     * Beitrag oder Seite, zu der ein englischer Eintrag gehört: gleiche Adresse ohne Sprachkürzel, sonst gleicher Slug.
     *
     * @return array<string, mixed>|null
     */
    private function find_preferred_localized_content_target(\CMS\Database $db, string $p, string $targetType, string $sourceType, ?string $sourceReference, string $desiredSlug, array $item = [], ?array $context = null): ?array
    {
        $pathSlug = $targetType === 'page' ? $this->build_page_path_slug($item) : '';
        $planned = static fn (string $slug): ?array => isset($context['reserved_slugs'][$targetType][$slug])
            ? ['target_id' => 0, 'target_slug' => $slug, 'planned_slug' => $slug] + $context['reserved_slugs'][$targetType][$slug]
            : null;

        if ($sourceReference !== null && $sourceReference !== '') {
            $mapping = $this->find_existing_mapping_by_reference($db, $p, $sourceType, $sourceReference, $targetType, $context === null);
            if ($mapping !== null && (
                ($pathSlug !== '' && strcasecmp((string) $mapping['target_slug'], $pathSlug) === 0)
                || !$this->should_ignore_existing_source_mapping($mapping, $desiredSlug, $sourceReference)
            )) {
                return $mapping;
            }
            $plannedSlug = $context['planned_references'][$targetType . '|' . $sourceType . '|' . $sourceReference] ?? null;
            if ($plannedSlug !== null) {
                return $planned($plannedSlug);
            }
        }

        $candidates = $this->build_localized_merge_slug_candidates((string) ($sourceReference ?? ''), $desiredSlug);
        foreach (array_unique(array_filter([$pathSlug, ...$candidates])) as $candidateSlug) {
            $resolved = $this->resolve_mapping_target($db, $p, $targetType, 0, $candidateSlug) ?? $planned($candidateSlug);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return null;
    }
}
