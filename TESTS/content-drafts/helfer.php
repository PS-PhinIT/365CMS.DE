<?php
/** Teil von content-drafts: Helfer der Teile, die im Prozess der Testinstallation laufen. */

declare(strict_types=1);

use CMS\Auth;
use CMS\Database;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Translation\FeatureTranslation;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\Knowledgebase\Support\ContentSections;
use CMS\Services\SEOService;

\CMS\Bootstrap::instance();
require_once ABSPATH . 'admin/modules/posts/PostsModule.php';
require_once ABSPATH . 'admin/modules/pages/PagesModule.php';
require_once ABSPATH . 'admin/modules/content-types/ContentEntriesModule.php';
require_once ABSPATH . 'admin/modules/knowledgebase/KnowledgebaseModule.php';
require_once ABSPATH . 'admin/modules/translations/TranslationsModule.php';

final class Fassung
{
    /** @var list<array{string, bool, string, string}> */
    public static array $pruefungen = [];
    private static string $abschnitt = '';
    private static int $nummer = 0;

    public static function db(): Database
    {
        return Database::instance();
    }

    public static function teil(string $abschnitt, Closure $pruefungen): void
    {
        self::$abschnitt = $abschnitt;
        try {
            $pruefungen();
        } catch (Throwable $e) {
            self::pruefe(false, 'Ausnahme ' . $e::class . ': ' . $e->getMessage(), $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
        }
        self::als('admin');
    }

    public static function pruefe(bool $ok, string $text, mixed $detail = ''): void
    {
        self::$pruefungen[] = [self::$abschnitt, $ok, $text, $ok ? '' : mb_substr(is_string($detail) ? $detail : (string) json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 1800)];
    }

    public static function gleich(mixed $soll, mixed $ist, string $text): void
    {
        self::pruefe($soll === $ist, $text, ['soll' => $soll, 'ist' => $ist]);
    }

    public static function als(string $konto): int
    {
        $nutzer = self::db()->get_row('SELECT * FROM cms_users WHERE username = ?', [$konto]);
        (new ReflectionProperty(Auth::class, 'currentUser'))->setValue(Auth::instance(), $nutzer);

        return (int) $nutzer->id;
    }

    public static function text(string ...$absaetze): string
    {
        $bloecke = array_map(static fn (string $text): array => ['id' => 'b' . substr(md5($text), 0, 9), 'type' => 'paragraph', 'data' => ['text' => $text]], $absaetze);

        return (string) json_encode(['time' => 1700000000000, 'blocks' => $bloecke, 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Gleicher Inhalt, wie ihn der Editor beim nächsten Speichern schickt: neue Zeit, neue Kennungen. */
    public static function neuGespeichert(string $text): string
    {
        $dokument = json_decode($text, true);
        $dokument['time'] = 1800000000000;
        $dokument['version'] = '2.99.0';
        foreach ($dokument['blocks'] as $nummer => $block) {
            $dokument['blocks'][$nummer]['id'] = 'neu' . $nummer . 'abcdef';
        }

        return (string) json_encode($dokument, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function kategorie(string $slug): int
    {
        return (int) self::db()->get_var('SELECT id FROM cms_post_categories WHERE slug = ?', [$slug]);
    }

    /** Zeile direkt in eine Tabelle schreiben; deren Nummer. @param array<string, mixed> $werte */
    private static function datensatz(string $tabelle, array $werte): int
    {
        self::db()->execute("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')', array_values($werte));

        return (int) self::db()->lastInsertId();
    }

    /** Veröffentlichter Beitrag, direkt in die Tabelle geschrieben. */
    public static function beitrag(array $anders = [], ?int $id = null): DraftKey
    {
        $n = ++self::$nummer;
        $slug = (string) ($anders['slug'] ?? "bestand-{$n}");
        $werte = $anders + [
            'title' => "Bestand {$n}", 'title_en' => "Existing {$n}", 'slug' => $slug, 'slug_en' => 'en-' . $slug, 'content' => self::text("Alter Text {$n}"), 'content_en' => self::text("Old text {$n}"),
            'excerpt' => 'Alter Auszug', 'excerpt_en' => 'Old excerpt', 'featured_image' => '/uploads/alt.png', 'status' => 'published', 'author_id' => (int) self::db()->get_var("SELECT id FROM cms_users WHERE username = 'admin'"),
            'category_id' => self::kategorie('microsoft-365'), 'tags' => '', 'meta_title' => 'Alter Metatitel', 'meta_description' => str_repeat('Beschreibung mit genug Zeichen. ', 5), 'post_template' => 'default',
            'published_at' => '2024-02-03 04:05:06', 'content_updated_at' => '2024-03-04 05:06:07', 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05',
        ] + ($id !== null ? ['id' => $id] : []);
        $neu = self::datensatz('posts', $werte);

        return new DraftKey('post', $id ?? $neu);
    }

    /** Veröffentlichte Seite, direkt in die Tabelle geschrieben. */
    public static function seite(array $anders = []): DraftKey
    {
        $n = ++self::$nummer;
        $slug = (string) ($anders['slug'] ?? "seite-{$n}");
        $werte = $anders + [
            'title' => "Seite {$n}", 'title_en' => "Page {$n}", 'slug' => $slug, 'slug_en' => 'en-' . $slug, 'content' => self::text("Alter Text {$n}"), 'content_en' => self::text("Old text {$n}"),
            'hide_title' => 1, 'featured_image' => '/uploads/alt.png', 'status' => 'published', 'author_id' => (int) self::db()->get_var("SELECT id FROM cms_users WHERE username = 'admin'"), 'category_id' => self::kategorie('microsoft-365'),
            'meta_title' => 'Alter Metatitel', 'meta_description' => 'Alte Beschreibung', 'page_template' => 'default', 'content_updated_at' => '2024-03-04 05:06:07', 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05',
        ];

        return new DraftKey('page', self::datensatz('pages', $werte));
    }

    /** Eigener Inhaltstyp „notiz“ mit allen Bereichen, beim ersten Aufruf angelegt. */
    public static function typ(): ContentTypeDefinition
    {
        $typen = ContentTypeRepository::getInstance();
        if ($typen->byKey('notiz') === null) {
            $typen->save(0, ['label' => 'Notizen', 'singular' => 'Notiz', 'key' => 'notiz', 'route_prefix' => 'notizen', 'content' => '1', 'excerpt' => '1', 'image' => '1', 'archive' => '1', 'search' => '1', 'sitemap' => '1', 'is_active' => '1']);
        }

        return $typen->byKey('notiz') ?? throw new LogicException('Inhaltstyp fehlt');
    }

    /** Veröffentlichter Eintrag des Typs „notiz“, direkt in die Tabelle geschrieben. */
    public static function eintrag(array $anders = []): DraftKey
    {
        $n = ++self::$nummer;
        $slug = (string) ($anders['slug'] ?? "eintrag-{$n}");
        $werte = $anders + [
            'content_type_id' => self::typ()->id, 'title' => "Eintrag {$n}", 'title_en' => "Entry {$n}", 'slug' => $slug, 'slug_en' => 'en-' . $slug, 'content' => self::text("Alter Text {$n}"), 'content_en' => self::text("Old text {$n}"),
            'excerpt' => 'Alter Auszug', 'excerpt_en' => 'Old excerpt', 'featured_image' => '/uploads/alt.png', 'status' => 'published', 'author_id' => (int) self::db()->get_var("SELECT id FROM cms_users WHERE username = 'admin'"),
            'published_at' => '2024-02-03 04:05:06', 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05',
        ];

        return new DraftKey('content_entry', self::datensatz('content_entries', $werte));
    }

    /** Aktiver Eintrag der Wissensdatenbank, direkt in die Tabelle geschrieben. */
    public static function begriff(array $anders = []): DraftKey
    {
        $n = ++self::$nummer;
        $werte = $anders + ['title' => "Begriff {$n}", 'keyword' => "Begriff{$n}", 'slug' => "begriff-{$n}", 'excerpt' => 'Alter Auszug', 'content' => '<p>Alter Abschnitt</p>', 'content_details' => self::text("Alte Details {$n}"), 'synonyms' => '', 'is_active' => 1,
            'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05'];

        return new DraftKey('kb_entry', self::datensatz('kb_entries', $werte));
    }

    /** Veröffentlichter Inhalt eines Typs; mit Sprache dahinter („post/fr“) dessen Sprachfassung. */
    public static function inhalt(string $art, array $anders = []): DraftKey
    {
        [$typ, $sprache] = explode('/', $art . '/');

        return match (true) {
            $sprache !== '' => self::uebersetzung($typ, $sprache, $anders),
            $typ === 'page' => self::seite($anders),
            $typ === 'content_entry' => self::eintrag($anders),
            $typ === 'kb_entry' => self::begriff($anders),
            default => self::beitrag($anders),
        };
    }

    /** Formular des Editors speichern, wie es die Seite der Verwaltung tut. @return array<string, mixed> */
    public static function speichere(DraftKey $key, array $post, int $nutzer): array
    {
        return match ($key->locale !== '' ? 'translation' : $key->type) {
            'translation' => array_diff_key((new TranslationsModule())->save($key->type, $key->id, $key->locale, $post), ['runtime_context' => 1]),
            'page' => (new PagesModule())->saveFromEditor($post, $nutzer),
            'content_entry' => (new ContentEntriesModule(self::typ(), $nutzer))->handlePost(['_action' => 'save', 'id' => (string) $key->id] + $post),
            'kb_entry' => (new KnowledgebaseModule())->handlePost(['action' => 'save_entry', 'entry_id' => (string) $key->id] + $post, $nutzer),
            default => (new PostsModule())->saveFromEditor($post, $nutzer),
        };
    }

    /** Veröffentlichte Sprachfassung eines veröffentlichten Inhalts. @param array<string, mixed> $anders Werte wie bei `TranslationRepository::save()` */
    public static function uebersetzung(string $typ, string $sprache = 'fr', array $anders = [], ?int $id = null): DraftKey
    {
        $n = ++self::$nummer;
        // Jeder Prozess zählt von vorn; die Adressen müssen trotzdem verschieden sein.
        $eigen = $n . '-' . bin2hex(random_bytes(3));
        $id ??= match ($typ) {
            'post' => self::beitrag(['slug' => "original-{$eigen}"])->id,
            'page' => self::seite(['slug' => "original-{$eigen}"])->id,
            'content_entry' => self::eintrag(['slug' => "original-{$eigen}"])->id,
            'kb_entry' => self::begriff(['slug' => "original-{$eigen}", 'keyword' => "Begriff {$eigen}", 'content' => self::text("Allgemein {$n}")])->id,
            'download' => self::datensatz('downloads_items', ['title' => "Datei {$n}", 'slug' => "datei-{$eigen}", 'summary' => 'Kurz', 'description' => self::text("Lang {$n}"), 'status' => 'published', 'created_by' => 1]),
        };
        $text = self::text("Ancien texte {$n}");
        TranslationRepository::getInstance()->save($typ, $id, $sprache, $anders + [
            'scope_id' => $typ === 'content_entry' ? self::typ()->id : 0, 'title' => "Ancien {$n}", 'slug' => "ancien-{$eigen}", 'excerpt' => 'Ancien extrait', 'status' => 'published', 'method' => 'edit', 'meta' => ['meta_title' => 'Ancien titre'],
            'content' => $typ === 'kb_entry' ? FeatureTranslation::join(['content' => $text] + array_fill_keys(ContentSections::columns(), '')) : $text,
        ]);

        return new DraftKey($typ, $id, $sprache);
    }

    /** @return array<string, mixed> */
    public static function zeile(DraftKey $key): array
    {
        if ($key->locale !== '') {
            return TranslationRepository::getInstance()->find($key->type, $key->id, $key->locale) ?? [];
        }

        return (array) self::db()->get_row('SELECT * FROM cms_' . (['page' => 'pages', 'content_entry' => 'content_entries', 'kb_entry' => 'kb_entries'][$key->type] ?? 'posts') . ' WHERE id = ?', [$key->id]);
    }

    /** @return array<string, mixed>|null */
    public static function fassung(DraftKey $key): ?array
    {
        $zeile = self::db()->get_row('SELECT * FROM cms_content_drafts WHERE entity_type = ? AND entity_id = ? AND locale = ?', [$key->type, $key->id, $key->locale]);

        return $zeile !== null ? (array) $zeile : null;
    }

    /** Version des veröffentlichten Stands, wie sie ein eben geöffneter Editor kennt. */
    public static function version(DraftKey $key): string
    {
        return ContentDraftService::getInstance()->providerFor($key)->currentVersion($key);
    }

    /** Alle Werte des Beitrags außer Zählern, Zeitstempel des Änderns und dem, was sich zwischen zwei Beiträgen unterscheiden muss. */
    public static function stand(int $id): array
    {
        $db = self::db();
        $ohne = static fn (?object $zeile, string ...$spalten): array => array_diff_key((array) $zeile, array_flip($spalten));
        SEOService::getInstance()->forgetContentMeta('post', $id);

        return [
            'zeile' => $ohne($db->get_row('SELECT * FROM cms_posts WHERE id = ?', [$id]), 'id', 'views', 'updated_at'),
            'seo' => $ohne($db->get_row("SELECT * FROM cms_seo_meta WHERE content_type = 'post' AND content_id = ?", [$id]), 'id', 'content_id', 'created_at', 'updated_at'),
            'schlagwoerter' => $db->get_col('SELECT t.slug FROM cms_post_tag_rel r JOIN cms_post_tags t ON t.id = r.tag_id WHERE r.post_id = ? ORDER BY t.slug', [$id]),
            'kategorien' => $db->get_col('SELECT category_id FROM cms_post_category_rel WHERE post_id = ? ORDER BY category_id', [$id]),
            'revisionen' => array_map(static fn (object $zeile): array => $ohne($zeile, 'id', 'post_id', 'created_at', 'updated_at'), $db->get_results('SELECT * FROM cms_post_revisions WHERE post_id = ? ORDER BY id', [$id])),
        ];
    }

    public static function datei(string $pfad, string $farbe = ''): string
    {
        $datei = ABSPATH . 'uploads/' . $pfad;
        if (!is_dir(dirname($datei))) {
            mkdir(dirname($datei), 0755, true);
        }
        file_put_contents($datei, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==') . $farbe);

        return $pfad;
    }

    public static function bild(string $adresse): string
    {
        return (string) json_encode(['time' => 1700000000000, 'blocks' => [['id' => 'bild000001', 'type' => 'image', 'data' => ['file' => ['url' => $adresse], 'caption' => 'Bild']]], 'version' => '2.31.0'], JSON_UNESCAPED_SLASHES);
    }
}
