<?php
/**
 * Eigene Inhaltstypen lesen und pflegen (`content_types`, Schema v30).
 *
 * Der Schlüssel steht nach dem Anlegen fest: Rechte, Papierkorb, Suchindex und Feldgruppen hängen daran. Löschen geht nur
 * ohne Einträge (auch nicht im Papierkorb); „inaktiv“ nimmt Adressen, Suche und Sitemap zurück, die Einträge bleiben.
 *
 * @package CMSv2\Core\Services\Content\Types
 */

declare(strict_types=1);

namespace CMS\Services\Content\Types;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Router;
use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\ContentLocalizationService;
use CMS\Services\ContentTypes\ContentTypeRegistry;
use CMS\Services\PermalinkService;
use CMS\Services\SEO\EntrySchema;
use CMS\Services\SiteTable\SiteTableRepository;
use CMS\Slug;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentTypeRepository
{
    /** Schlüssel von Kernbereichen, die Verlauf, Medienindex, SEO-Daten oder Austausch nach Typ ablegen. */
    private const RESERVED_KEYS = [
        'post', 'posts', 'page', 'pages', 'hub', 'hub_site', 'content', 'content_type', 'content_entry', 'custom_field_group',
        'kb', 'kb_entry', 'download', 'form', 'reusable_block', 'comment', 'category', 'tag', 'media', 'menu', 'user', 'users',
        'redirect', 'setting', 'settings', 'site_table', 'table', 'theme', 'plugin', 'community', 'newsletter', 'event', 'events',
        'request', 'home', 'archive', 'single', 'all', 'type',
    ];

    /** Adressen des Kerns. Im Adminbereich sind die öffentlichen Routen nicht angemeldet, daher stehen sie hier aus. */
    private const RESERVED_PREFIXES = [
        'admin', 'api', 'member', 'login', 'logout', 'register', 'preview', 'search', 'suche', 'feed', 'sitemap', 'assets',
        'uploads', 'media', 'media-file', 'category', 'kategorie', 'tag', 'author', 'autor', 'install', 'update', 'cron',
        'authors', 'autoren', 'blog', 'cms-confirm-email-change', 'cms-emergency', 'cms-login', 'cms-password-forgot', 'cms-register', 'cms-verify-email',
        'comments', 'contact', 'cookie-einstellungen', 'dashboard', 'forgot-password', 'health', 'kontakt',
        'mfa-challenge', 'mfa-disable', 'mfa-setup', 'newsletter', 'order', 'payments', 'site-table',
    ];

    private static ?self $instance = null;

    /** @var array<string, ContentTypeDefinition>|null */
    private ?array $types = null;
    private Database $db;
    private string $table;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->table = $this->db->getPrefix() . 'content_types';
    }

    public function forget(): void
    {
        $this->types = null;
    }

    /** @return array<string, ContentTypeDefinition> Schlüssel => Typ, auch inaktive, nach Bezeichnung */
    public function all(): array
    {
        if ($this->types !== null) {
            return $this->types;
        }

        $types = [];
        try {
            foreach ($this->db->get_results("SELECT * FROM {$this->table} ORDER BY label ASC, id ASC") as $row) {
                $type = ContentTypeDefinition::fromRow((array) $row);
                if (preg_match(ContentTypeDefinition::KEY_PATTERN, $type->key) === 1) {
                    $types[$type->key] = $type;
                }
            }
        } catch (\Throwable $e) {
            // Tabelle fehlt (Datenbank-Update steht aus): Das CMS läuft ohne eigene Typen weiter.
            Logger::instance()->withChannel('content.types')->warning('Eigene Inhaltstypen nicht lesbar.', ['exception' => $e->getMessage()]);

            return $this->types = [];
        }

        return $this->types = $types;
    }

    /** @return array<string, ContentTypeDefinition> */
    public function active(): array
    {
        return array_filter($this->all(), static fn (ContentTypeDefinition $type): bool => $type->active);
    }

    public function find(int $id): ?ContentTypeDefinition
    {
        foreach ($this->all() as $type) {
            if ($type->id === $id) {
                return $type;
            }
        }

        return null;
    }

    public function byKey(string $key): ?ContentTypeDefinition
    {
        return $this->all()[$key] ?? null;
    }

    /** @return array<int, int> Typ-ID => Anzahl der Einträge samt Papierkorb */
    public function entryCounts(): array
    {
        $counts = [];
        try {
            foreach ($this->db->get_results("SELECT content_type_id, COUNT(*) AS n FROM {$this->db->getPrefix()}content_entries GROUP BY content_type_id") ?: [] as $row) {
                $counts[(int) $row->content_type_id] = (int) $row->n;
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.types')->warning('Einträge eigener Inhaltstypen nicht lesbar.', ['exception' => $e->getMessage()]);
        }

        return $counts;
    }

    /**
     * @param array<string, mixed> $input key (nur neu), label, singular, label_en, singular_en, description, description_en,
     *                                    route_prefix, icon, content, excerpt, image, archive, per_page, search, sitemap, is_active,
     *                                    schema (type, map, fixed; siehe EntrySchema)
     * @return array{success:bool, id?:int, error?:string}
     */
    public function save(int $id, array $input): array
    {
        $existing = $id > 0 ? $this->find($id) : null;
        if ($id > 0 && $existing === null) {
            return self::error('Diesen Inhaltstyp gibt es nicht mehr.');
        }
        $label = self::line($input['label'] ?? '', 150);
        if ($label === '') {
            return self::error('Bitte eine Bezeichnung (Mehrzahl) angeben.');
        }

        $key = $existing?->key;
        if ($key === null) {
            $key = strtolower(self::line($input['key'] ?? '', 60));
            $key = $key !== '' ? $key : self::keyFromLabel($label);
            $error = $this->keyError($key);
            if ($error !== null) {
                return self::error($error);
            }
        }

        $prefix = strtolower(trim(self::line($input['route_prefix'] ?? '', 100), '/'));
        $prefix = $prefix !== '' ? $prefix : str_replace('_', '-', $key);
        $archive = !empty($input['archive']);
        $active = !empty($input['is_active']);
        if ($existing === null || $prefix !== $existing->routePrefix || ($active && !$existing->active) || ($archive && !$existing->hasArchive)) {
            $error = $this->prefixError($prefix, $id, $archive);
            if ($error !== null) {
                return self::error($error);
            }
        }

        $settings = ['v' => ContentTypeDefinition::SETTINGS_VERSION];
        foreach (['singular' => 150, 'label_en' => 150, 'singular_en' => 150, 'description' => 500, 'description_en' => 500] as $name => $max) {
            $settings[$name] = self::line($input[$name] ?? '', $max);
        }
        $icon = self::line($input['icon'] ?? '', 40);
        $settings['icon'] = in_array($icon, ContentTypeDefinition::ICONS, true) ? $icon : ContentTypeDefinition::ICONS[0];
        foreach (['content', 'excerpt', 'image', 'archive', 'search', 'sitemap'] as $flag) {
            $settings[$flag] = !empty($input[$flag]);
        }
        $perPage = is_scalar($input['per_page'] ?? null) ? (int) $input['per_page'] : 0;
        $settings['per_page'] = $perPage > 0 ? min(100, $perPage) : 12;
        // Ohne Angabe (älteres Austauschpaket) bleibt die vorhandene Zuordnung.
        $settings['schema'] = array_key_exists('schema', $input) ? EntrySchema::normalize($input['schema']) : ($existing->schema ?? []);
        // Die Vorgabe für Zugriffsregeln (4.6.1) gehört nicht zu diesem Formular; AccessRuleRepository setzt sie samt Merker.
        if ($existing?->accessRuleId !== null) {
            $settings['access_rule_id'] = $existing->accessRuleId;
        }

        $values = [
            'label' => $label,
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'route_prefix' => $prefix,
            'field_schema_version' => ContentTypeDefinition::SETTINGS_VERSION,
            'is_active' => $active ? 1 : 0,
        ];
        try {
            if ($existing !== null) {
                $ok = $this->db->update('content_types', $values, ['id' => $id]);
            } else {
                $id = (int) $this->db->insert('content_types', $values + ['slug' => $key]);
                $ok = $id > 0;
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.types')->warning('Inhaltstyp konnte nicht gespeichert werden.', ['type' => $key, 'exception' => $e->getMessage()]);
            $ok = false;
        }
        $this->forget();
        if (!$ok) {
            return self::error('Speichern fehlgeschlagen. Bitte erneut versuchen.');
        }
        Hooks::doAction('cms_content_type_saved', $key, $id);

        return ['success' => true, 'id' => $id];
    }

    /** @return array{success:bool, error?:string} */
    public function delete(int $id): array
    {
        $type = $this->find($id);
        if ($type === null) {
            return self::error('Diesen Inhaltstyp gibt es nicht mehr.');
        }
        // Prüfung und Löschen in einer Anweisung, damit ein gleichzeitig angelegter Eintrag nicht verwaist.
        $deleted = $this->db->execute(
            "DELETE FROM {$this->table} WHERE id = ? AND NOT EXISTS (SELECT 1 FROM {$this->db->getPrefix()}content_entries e WHERE e.content_type_id = ?)",
            [$id, $id]
        )->rowCount() > 0;
        if (!$deleted) {
            return self::error(sprintf('„%s“ hat noch Einträge (auch der Papierkorb zählt). Erst löschen oder den Typ auf inaktiv setzen.', $type->label));
        }
        $this->forget();
        Hooks::doAction('cms_content_type_deleted', $type->key, $id);

        return ['success' => true];
    }

    /** Meldung, warum ein neuer Schlüssel nicht verwendbar ist, sonst null. */
    public function keyError(string $key): ?string
    {
        if (preg_match(ContentTypeDefinition::KEY_PATTERN, $key) !== 1) {
            return 'Der Schlüssel darf nur Kleinbuchstaben, Ziffern und Unterstriche enthalten und muss mit einem Buchstaben beginnen und darf nicht mit einem Unterstrich enden (2 bis 30 Zeichen).';
        }
        if ($this->byKey($key) !== null) {
            return sprintf('Der Schlüssel „%s“ ist bereits vergeben.', $key);
        }
        $registry = ContentTypeRegistry::getInstance();
        if (in_array($key, self::RESERVED_KEYS, true) || $registry->trashProvider($key) !== null
            || $registry->searchProvider($key) !== null || $registry->exchangeProvider($key) !== null) {
            return sprintf('Der Schlüssel „%s“ ist für das CMS oder ein Plugin reserviert.', $key);
        }

        return null;
    }

    /** Meldung, warum ein Adressanfang nicht verwendbar ist, sonst null. */
    public function prefixError(string $prefix, int $ignoreTypeId = 0, bool $archive = true): ?string
    {
        if (mb_strlen($prefix) < 2 || mb_strlen($prefix) > 60 || preg_match(ContentTypeDefinition::PREFIX_PATTERN, $prefix) !== 1) {
            return 'Der Adressanfang darf nur Kleinbuchstaben, Ziffern und einzelne Bindestriche enthalten (2 bis 60 Zeichen).';
        }
        $own = [];
        foreach ($this->all() as $type) {
            if ($type->id === $ignoreTypeId) {
                $own[] = $type->routePrefix;
            } elseif ($type->routePrefix === $prefix) {
                return sprintf('Den Adressanfang „/%s“ nutzt schon der Inhaltstyp „%s“.', $prefix, $type->label);
            }
        }
        // Nur Ziffern: Beiträge können unter /<jahr>/<slug> liegen.
        $taken = in_array($prefix, self::RESERVED_PREFIXES, true)
            || ctype_digit($prefix)
            || in_array($prefix, self::archiveBases(), true)
            || in_array($prefix, ['de', ...ContentLocalizationService::getInstance()->getContentLocales()], true)
            || file_exists(ABSPATH . $prefix)
            || (!in_array($prefix, $own, true) && class_exists(Router::class) && Router::instance()->hasRouteSegment($prefix));
        if ($taken) {
            return sprintf('Der Adressanfang „/%s“ ist schon vom CMS oder einem Plugin belegt.', $prefix);
        }
        // Eine Seite mit gleichem Slug wäre hinter der Übersicht nicht mehr erreichbar; ohne Übersicht darf sie dort stehen.
        if ($archive) {
            $page = $this->db->get_var("SELECT title FROM {$this->db->getPrefix()}pages WHERE slug = ? OR slug_en = ? LIMIT 1", [$prefix, $prefix]);
            if ($page !== null && $page !== false) {
                return sprintf('Unter „/%s“ liegt schon die Seite „%s“. Anderen Adressanfang wählen oder die Übersicht abschalten.', $prefix, (string) $page);
            }
            if ((new SiteTableRepository($this->db, $this->db->getPrefix()))->getHubTableBySlug($prefix) !== null) {
                return sprintf('Unter „/%s“ liegt schon eine Hub-Site. Anderen Adressanfang wählen oder die Übersicht abschalten.', $prefix);
            }
            if (PermalinkService::getInstance()->usesSlugOnlyStructure()
                && (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->db->getPrefix()}posts WHERE slug = ? OR slug_en = ?", [$prefix, $prefix]) > 0) {
                return sprintf('Unter „/%s“ liegt schon ein Beitrag. Anderen Adressanfang wählen oder die Übersicht abschalten.', $prefix);
            }
        }

        return null;
    }

    /** Aktiver Typ, dessen Übersicht unter `/<slug>` liegt: Eine Seite oder Hub-Site wäre dort nicht erreichbar. */
    public function archiveAt(string $slug): ?ContentTypeDefinition
    {
        foreach ($slug !== '' ? $this->active() : [] as $type) {
            if ($type->hasArchive && $type->routePrefix === $slug) {
                return $type;
            }
        }

        return null;
    }

    /** @return list<string> erste Adressteile der Kategorie- und Schlagwortarchive */
    private static function archiveBases(): array
    {
        $bases = [];
        foreach (\cms_get_archive_locales() as $locale) {
            foreach (['category', 'tag'] as $kind) {
                foreach ([\cms_get_archive_base($kind, $locale), \cms_get_default_archive_base($kind, $locale)] as $base) {
                    $bases[] = explode('/', trim((string) $base, '/'))[0];
                }
            }
        }

        return $bases;
    }

    /** Feldgruppen, die nur diesem Typ zugeordnet sind (Hinweis im Admin). @return list<string> */
    public function fieldGroupNames(string $key): array
    {
        $names = [];
        foreach (CustomFieldDefinitionRepository::getInstance()->groups() as $group) {
            if (in_array($key, $group['targets'], true)) {
                $names[] = $group['name'];
            }
        }

        return $names;
    }

    private static function keyFromLabel(string $label): string
    {
        $key = trim(str_replace('-', '_', Slug::fromText($label)), '_');

        return rtrim(substr(preg_match('/^[a-z]/', $key) === 1 ? $key : 'typ_' . $key, 0, 30), '_');
    }

    private static function line(mixed $value, int $max): string
    {
        $value = is_scalar($value) ? (string) $value : '';

        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)), 0, $max);
    }

    /** @return array{success:false, error:string} */
    private static function error(string $message): array
    {
        return ['success' => false, 'error' => $message];
    }
}
