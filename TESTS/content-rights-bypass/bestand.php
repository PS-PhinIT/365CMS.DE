<?php
/**
 * Teil von content-rights-bypass, läuft im Prozess der Testinstallation: je Art ein eigener, ein fremder und ein gemeinsamer Bestand.
 * Jeder Text eines fremden Inhalts enthält `Geheimsache`; taucht das Wort in einer Antwort auf, ist etwas durchgesickert.
 */

declare(strict_types=1);

use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Notes\ContentNoteService;
use CMS\Services\Content\Translation\TranslationRepository;

require_once dirname(__DIR__) . '/content-rights-paths/helfer.php';

$db = Fassung::db();
new PostsModule();
// Eigene Nummern, damit sich Adressen nicht mit denen der Testinstallation treffen.
(new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, 90000);
$admin = Wege::als('admin');
$konto = static fn (string $name): int => (int) $db->get_var('SELECT id FROM cms_users WHERE username = ?', [$name]);
$ids = [];
$adresse = static fn (string $wort, string $art): string => strtolower($wort) . '-' . $art . '-' . bin2hex(random_bytes(3));

/** Vorher gespeicherte Version, neue Arbeitsfassung, Übersetzung und Notiz zu einem Inhalt. */
$umfeld = static function (DraftKey $key, string $wort, bool $fassung) use ($admin, $db): void {
    $text = Fassung::text("{$wort} im Text der Version");
    match ($key->type) {
        'post' => $db->execute("INSERT INTO cms_post_revisions (post_id, title, title_en, content, content_en, excerpt, category_id, revision_type, author_id, created_at) SELECT id, CONCAT(title, ' Version'), title_en, ?, content_en, excerpt, category_id, 'manual', author_id, '2026-02-01 10:00:00' FROM cms_posts WHERE id = ?", [$text, $key->id]),
        'page' => $db->execute("INSERT INTO cms_page_revisions (page_id, title, title_en, content, content_en, author_id, created_at) SELECT id, CONCAT(title, ' Version'), title_en, ?, content_en, author_id, '2026-02-01 10:00:00' FROM cms_pages WHERE id = ?", [$text, $key->id]),
        default => null,
    };
    if ($fassung) {
        $antwort = ContentDraftService::getInstance()->save($key, ['title' => "{$wort} Arbeitsfassung"], $admin);
        if (!$antwort['success']) {
            throw new RuntimeException((string) $antwort['error']);
        }
    }
    TranslationRepository::getInstance()->save($key->type, $key->id, 'fr', ['scope_id' => $key->type === 'content_entry' ? Fassung::typ()->id : 0, 'title' => "{$wort} en français", 'slug' => strtolower($wort) . '-fr-' . $key->type . $key->id, 'excerpt' => "{$wort} extrait", 'content' => $text, 'status' => 'draft', 'method' => 'edit']);
    $notizen = new ContentNoteService();
    $inhalt = $notizen->access->content($key->type === 'content_entry' ? 'notiz' : $key->type, $key->id, 'de');
    if ($inhalt !== null) {
        $notizen->create($inhalt, ['body' => "{$wort} in der Notiz"], $admin);
    }
};

foreach (['eigen' => ['Offensache', 'news', 'nina'], 'fremd' => ['Geheimsache', 'technik', 'rita']] as $bereich => [$wort, $kategorie, $autor]) {
    foreach (['post', 'page', 'content_entry'] as $art) {
        foreach (['draft' => [], 'published' => ['published_at' => '2026-01-10 10:00:00'], 'pending' => [], 'trash' => ['trashed_at' => '2026-12-01 10:00:00', 'previous_status' => 'published', 'trashed_by' => $admin]] as $status => $zusatz) {
            // Einträge haben keine Kategorie: eigen ist dort, was `eva` geschrieben hat.
            $werte = $zusatz + ['status' => $status, 'title' => "{$wort} {$art} {$status}", 'title_en' => "{$wort} {$art} {$status} EN", 'slug' => $adresse($wort, $art), 'content' => Fassung::text("{$wort} im Text"), 'content_en' => Fassung::text("{$wort} im englischen Text"),
                'author_id' => $konto($art === 'content_entry' && $bereich === 'eigen' ? 'eva' : $autor)]
                + ($art === 'content_entry' ? [] : ['category_id' => Fassung::kategorie($kategorie), 'meta_title' => "{$wort} Meta"]) + ($art === 'page' ? [] : ['excerpt' => "{$wort} Auszug", 'excerpt_en' => "{$wort} excerpt"])
                + ($art === 'post' ? ['planned_at' => '2027-03-04 10:00:00'] : []);
            $key = Fassung::inhalt($art, $werte);
            $ids[$bereich][$art][$status] = $key->id;
            if ($status !== 'trash') {
                $umfeld($key, $wort, $status === 'published');
            }
        }
    }
}
// Nur Eigenes: Emil hat einen Beitrag in „Technik“, Nina keinen Zugriff darauf.
$ids['emil']['post']['draft'] = Fassung::beitrag(['status' => 'draft', 'title' => 'Eigenes von Emil', 'author_id' => $konto('emil'), 'category_id' => Fassung::kategorie('technik'), 'content' => Fassung::text('Eigenes')])->id;

// Ein Paket der Redaktion mit eigenen und fremden Inhalten.
$paket = Pakete::paket([new DraftKey('post', $ids['fremd']['post']['published']), new DraftKey('page', $ids['fremd']['page']['published']), new DraftKey('post', $ids['eigen']['post']['published'])], 'publish', 'Sammelpaket');
$ids['paket'] = $paket;
Bereich::antworte($ids);
