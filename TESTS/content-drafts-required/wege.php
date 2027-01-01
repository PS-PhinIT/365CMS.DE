<?php
/**
 * Teil von content-drafts-required und approval-stages, läuft im Prozess der Testinstallation: die Schreibwege als Tabelle, dazu die
 * Helfer, die Inhalte anlegen und ihren öffentlichen Stand lesen.
 */

declare(strict_types=1);

use CMS\Database;
use CMS\PageManager;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\TranslationDraftProvider;
use CMS\Services\Content\Translation\EnglishTextWriter;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Translation\XliffExchangeService;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryRevisions;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\Exchange\ContentEntryExchangeProvider;
use CMS\Services\Exchange\ContentRowExchangeProvider;
use CMS\Services\PostRevisionService;
use CMS\Services\ReusableBlocks\ReusableBlockService;
use CMS\Services\SEO\PostSeoMetaCsvService;
use CMS\Services\SEOService;

require_once dirname(__DIR__) . '/content-drafts/helfer.php';
require_once ABSPATH . 'admin/modules/seo/SeoSuiteModule.php';
require_once ABSPATH . 'admin/modules/seo/SeoDashboardModule.php';

$db = Database::instance();
$dienst = ContentDraftService::getInstance();
$pflicht = static function (bool $an) use ($db): void {
    $db->execute("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('setting_content_draft_required', ?, 1)", [$an ? '1' : '0']);
};
/** Alles, was Besucher von einem Inhalt sehen. */
$stand = static function (DraftKey $key) use ($db): array {
    SEOService::getInstance()->forgetContentMeta($key->type, $key->id);

    return [
        Fassung::zeile(new DraftKey($key->type, $key->id)),
        $key->locale !== '' ? Fassung::zeile($key) : null,
        TranslationRepository::getInstance()->find($key->type, $key->id, 'en')['meta'] ?? [],
        (array) $db->get_row('SELECT * FROM cms_seo_meta WHERE content_type = ? AND content_id = ?', [$key->type, $key->id]),
        $key->type === 'post' ? [$db->get_col('SELECT tag_id FROM cms_post_tag_rel WHERE post_id = ? ORDER BY tag_id', [$key->id]), $db->get_col('SELECT category_id FROM cms_post_category_rel WHERE post_id = ? ORDER BY category_id', [$key->id])] : [],
    ];
};
$felder = static function (DraftKey $key): array {
    $zeile = Fassung::fassung($key);

    return $zeile !== null ? json_decode((string) $zeile['fields_json'], true) : [];
};
Fassung::typ();
/** Beitrag, Seite, Eintrag oder Sprachfassung; das Konto ohne Freigaberecht hat sie verfasst. */
$autor = Fassung::als('autor');
$neu = static fn (string $art, array $mehr = []): DraftKey => str_contains($art, '/')
    ? Fassung::uebersetzung(explode('/', $art)[0], explode('/', $art)[1], [], ($art === 'content_entry/fr' ? Fassung::eintrag($mehr + ['author_id' => $autor]) : Fassung::inhalt(explode('/', $art)[0], $mehr + ['author_id' => $autor]))->id)
    : Fassung::inhalt($art, $mehr + ['author_id' => $autor]);
/** Formular eines Aufrufers außerhalb des Editors, ohne Angaben zur Arbeitsfassung. */
$formular = static function (DraftKey $key, array $mehr) use ($dienst): array {
    $zeile = Fassung::zeile($key);

    return $mehr + ['id' => (string) $key->id, 'editor_locale' => 'de', 'status' => (string) $zeile['status']] + $dienst->providerFor($key)->currentFields($key);
};
/** Angaben, mit denen ein eben geöffneter Editor speichert. */
$fenster = static function (DraftKey $key): array {
    $stand = (new CMS\Services\Content\Drafts\DraftEditor())->state($key, CMS\Services\ContentEditPermission::currentUserId());

    return ['draft_version' => $stand['version'], 'draft_read' => $stand['read'], 'draft_controls' => $stand['controls']];
};
$eintrag = static fn (DraftKey $key): array => ContentEntryRepository::getInstance()->find(Fassung::typ(), $key->id);
$xliff = static function (DraftKey $key, string $sprache, int $konto): array {
    $dienst = new XliffExchangeService();
    $xml = (string) preg_replace('#<target[^>]*>.*?</target>#s', '', $dienst->export([[$key->type, $key->id]], $sprache)['xml']);
    $xml = (string) preg_replace('#<source[^>]*>(.*?)</source>#s', '$0<target>Neu $1</target>', $xml);
    $antwort = $dienst->import($xml, true, [
        'post' => static fn (int $id, array $texte, int $nutzer): array => (new PostsModule())->saveEnglishTexts($id, $texte, $nutzer),
        'page' => static fn (int $id, array $texte, int $nutzer): array => (new PagesModule())->saveEnglishTexts($id, $texte, $nutzer),
    ], $konto);

    return ['success' => $antwort['saved'] === 1, 'message' => implode(' ', $antwort['messages'])];
};
$paket = static fn (DraftKey $key, array $mehr): array => $mehr + ['id' => 9000 + $key->id] + Fassung::zeile($key) + ($key->type === 'content_entry' ? ['content_type' => 'notiz'] : []);
$ergebnis = static fn (object $antwort): array => ['success' => $antwort->succeeded(), 'message' => $antwort->message . $antwort->notice, 'error' => $antwort->message, 'id' => $antwort->newId];
$db->execute("INSERT INTO cms_post_categories (name, slug, sort_order) VALUES ('Pflicht', 'pflicht', 99)");
$kategorie = (int) $db->lastInsertId();
$umbenannt = Fassung::text('Neuer Text');

/**
 * Weg => [Behandlung, Art, Aufruf(Inhalt, Konto), Feld der Fassung oder null]. `fassung`: Die Änderung kommt in die Arbeitsfassung;
 * `ablehnen`: nichts geschieht, und die Meldung nennt den Editor.
 */
$wege = [
    'Beitrag speichern' => ['fassung', 'post', static fn (DraftKey $k, int $n): array => (new PostsModule())->save($formular($k, ['title' => 'Neuer Titel', 'content' => $umbenannt]), $n), 'title'],
    'Beitrag aus einem Fenster mit „Aktualisieren“' => ['fassung', 'post', static fn (DraftKey $k, int $n): array => (new PostsModule())->saveFromEditor($formular($k, ['title' => 'Neuer Titel', 'save_target' => 'publish'] + $fenster($k)), $n), 'title'],
    'Beitrag aus dem Mitgliederbereich' => ['fassung', 'post', static fn (DraftKey $k, int $n): array => (new PostsModule())->saveMemberDraft(['id' => $k->id, 'title' => 'Neuer Titel', 'slug' => Fassung::zeile($k)['slug'], 'excerpt' => 'Neu', 'content' => $umbenannt, 'category_id' => Fassung::kategorie('microsoft-365'), 'featured_image' => '/uploads/alt.png', 'tags' => '', 'status' => 'published'], $n), 'title'],
    'Beitrag mit Status „Entwurf“' => ['fassung', 'post', static fn (DraftKey $k, int $n): array => (new PostsModule())->save($formular($k, ['title' => 'Neuer Titel', 'status' => 'draft']), $n), 'title'],
    'Seite speichern' => ['fassung', 'page', static fn (DraftKey $k, int $n): array => (new PagesModule())->save($formular($k, ['title' => 'Neuer Titel']), $n), 'title'],
    'Private Seite speichern' => ['fassung', 'page', static fn (DraftKey $k, int $n): array => (new PagesModule())->save($formular($k, ['title' => 'Neuer Titel']), $n), 'title', ['status' => 'private']],
    'Eintrag speichern' => ['fassung', 'content_entry', static fn (DraftKey $k, int $n): array => ContentEntryService::getInstance()->save(Fassung::typ(), $k->id, $formular($k, ['title' => 'Neuer Titel', 'published_date' => '2024-02-03', 'published_time' => '04:05']), $n), 'title'],
    'Sprachfassung speichern' => ['fassung', 'post/fr', static fn (DraftKey $k, int $n): array => TranslationEditorService::getInstance()->save($k->type, $k->id, 'fr', ['title' => 'Nouveau', 'status' => 'published'] + TranslationDraftProvider::toInput('post', TranslationDraftProvider::fromSnapshot('post', TranslationEditorService::snapshot(Fassung::zeile($k)))), $n), 'title'],
    'Englische SEO-Angaben' => ['fassung', 'page', static fn (DraftKey $k, int $n): array => TranslationEditorService::getInstance()->save('page', $k->id, 'en', ['meta' => ['meta_title' => 'New meta']], $n), 'seo_en'],
    'Englische SEO-Angaben in der Verwaltung' => ['fassung', 'post', static fn (DraftKey $k, int $n): array => array_diff_key((new TranslationsModule())->save('post', $k->id, 'en', ['meta' => ['meta_title' => 'New meta']]), ['runtime_context' => 1]), 'seo_en'],
    'Version eines Beitrags wiederherstellen' => ['fassung', 'post', static function (DraftKey $k, int $n) use ($db): array {
        PostRevisionService::getInstance()->captureBaseline($k->id, null, false);
        $db->execute("UPDATE cms_post_revisions SET title = 'Neuer Titel' WHERE post_id = ?", [$k->id]);

        return (new PostsModule())->restorePostRevision($k->id, (int) $db->get_var('SELECT MAX(id) FROM cms_post_revisions WHERE post_id = ?', [$k->id]), $n);
    }, 'title'],
    'Fassung eines Eintrags wiederherstellen' => ['fassung', 'content_entry', static function (DraftKey $k, int $n) use ($db, $eintrag): array {
        (new ContentEntryRevisions())->record(['title' => 'Neuer Titel'] + $eintrag($k), PostRevisionService::TYPE_BASELINE, 0);

        return ContentEntryService::getInstance()->restoreRevision(Fassung::typ(), $k->id, (int) $db->get_var('SELECT MAX(id) FROM cms_content_entry_revisions WHERE entry_id = ?', [$k->id]), $n);
    }, 'title'],
    'Version einer Sprachfassung wiederherstellen' => ['fassung', 'page/fr', static function (DraftKey $k, int $n) use ($db): array {
        TranslationRepository::getInstance()->addRevision($k->type, $k->id, 'fr', ['title' => 'Nouveau'] + TranslationEditorService::snapshot(Fassung::zeile($k)), 1);

        return TranslationEditorService::getInstance()->restoreRevision($k->type, $k->id, 'fr', TranslationRepository::getInstance()->revisions($k->type, $k->id, 'fr')[0]['id'], $n);
    }, 'title'],
    'Beitrag: DE nach EN kopieren' => ['fassung', 'post', static fn (DraftKey $k, int $n): array => (new PostsModule())->copyGermanToEnglish($k->id, $n), 'title_en'],
    'Seite: DE nach EN kopieren' => ['fassung', 'page', static fn (DraftKey $k, int $n): array => (new PagesModule())->copyGermanToEnglish($k->id, $n), 'title_en'],
    'Beitrag: englische Texte eines Austauschs' => ['fassung', 'post', static fn (DraftKey $k, int $n): array => (new PostsModule())->saveEnglishTexts($k->id, ['title' => 'New', 'content' => $umbenannt, 'excerpt' => ''], $n), 'title_en'],
    'Seite: englische Texte eines Austauschs' => ['fassung', 'page', static fn (DraftKey $k, int $n): array => (new PagesModule())->saveEnglishTexts($k->id, ['title' => 'New', 'content' => $umbenannt, 'excerpt' => ''], $n), 'title_en'],
    'XLIFF Englisch mit „Auch öffentliche Fassungen ersetzen“' => ['fassung', 'post', static fn (DraftKey $k, int $n): array => $xliff($k, 'en', $n), 'title_en'],
    'XLIFF Französisch mit „Auch öffentliche Fassungen ersetzen“' => ['fassung', 'page/fr', static fn (DraftKey $k, int $n): array => $xliff($k, 'fr', $n), 'title'],
    'SEO-Audit' => ['ablehnen', 'post', static fn (DraftKey $k, int $n): array => (new SeoSuiteModule())->saveAuditItem(['content_type' => 'post', 'content_id' => $k->id, 'meta_title' => 'Neu', 'robots_index' => '1'])],
    'SEO-Übersicht' => ['ablehnen', 'page', static fn (DraftKey $k, int $n): array => (new SeoDashboardModule())->saveAuditItem(['content_type' => 'page', 'content_id' => $k->id, 'meta_title' => 'Neu'])],
    'SEO-Angaben als CSV' => ['ablehnen', 'post', static function (DraftKey $k, int $n): array {
        $antwort = PostSeoMetaCsvService::getInstance()->importFromCsv("post_id;slug;meta_title\n{$k->id};" . Fassung::zeile($k)['slug'] . ";Neuer Metatitel\n");

        return ['error' => ($antwort['error'] ?? '') . ' ' . implode(' ', $antwort['details'])] + $antwort;
    }],
    'Beiträge: Kategorie für mehrere' => ['ablehnen', 'post', static fn (DraftKey $k, int $n): array => (new PostsModule())->bulkAction('set_category', [$k->id], ['bulk_category_id' => $kategorie])],
    'Beiträge: Kategorie entfernen' => ['ablehnen', 'post', static fn (DraftKey $k, int $n): array => (new PostsModule())->bulkAction('clear_category', [$k->id])],
    'Beiträge: Autorenname für mehrere' => ['ablehnen', 'post', static fn (DraftKey $k, int $n): array => (new PostsModule())->bulkAction('set_author_display_name', [$k->id], ['bulk_author_display_name' => 'Neu'])],
    'Beiträge auf Entwurf setzen' => ['ablehnen', 'post', static fn (DraftKey $k, int $n): array => (new PostsModule())->bulkAction('draft', [$k->id])],
    'Seiten: Kategorie für mehrere' => ['ablehnen', 'page', static fn (DraftKey $k, int $n): array => (new PagesModule())->bulkAction('set_category', [$k->id], ['bulk_category_id' => $kategorie])],
    'Seiten auf Entwurf setzen' => ['ablehnen', 'page', static fn (DraftKey $k, int $n): array => (new PagesModule())->bulkAction('draft', [$k->id])],
    'PageManager::updatePage()' => ['still', 'page', static fn (DraftKey $k, int $n): array => ['success' => PageManager::instance()->updatePage($k->id, ['title' => 'Neuer Titel'])]],
    'EnglishTextWriter::update()' => ['still', 'post', static fn (DraftKey $k, int $n): array => ['success' => EnglishTextWriter::update('post', $k->id, ['title' => 'New'])]],
    'EnglishTextWriter::update() bei einem Eintrag' => ['still', 'content_entry', static fn (DraftKey $k, int $n): array => ['success' => EnglishTextWriter::update('content_entry', $k->id, ['title' => 'New'])]],
    'SEOService::saveContentMeta()' => ['ablehnen', 'page', static function (DraftKey $k, int $n): array {
        try {
            SEOService::getInstance()->saveContentMeta('page', $k->id, ['canonical_url' => 'https://example.test/neu']);
        } catch (RuntimeException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        return ['success' => true];
    }],
    'Paket überschreibt eine Seite' => ['ablehnen', 'page', static fn (DraftKey $k, int $n): array => $ergebnis((new ContentRowExchangeProvider('page'))->import($paket($k, ['title' => 'Neuer Titel']), new ImportContext('overwrite', $n)))],
    'Paket überschreibt einen Beitrag' => ['ablehnen', 'post', static fn (DraftKey $k, int $n): array => $ergebnis((new ContentRowExchangeProvider('post'))->import($paket($k, ['title' => 'Neuer Titel']), new ImportContext('overwrite', $n)))],
    'Paket überschreibt einen Eintrag' => ['ablehnen', 'content_entry', static fn (DraftKey $k, int $n): array => $ergebnis((new ContentEntryExchangeProvider())->import($paket($k, ['title' => 'Neuer Titel']), new ImportContext('overwrite', $n)))],
    'Blockvorlage ändern' => ['vorlage', 'post', static fn (DraftKey $k, int $n, int $vorlage): array => ReusableBlockService::getInstance()->save($vorlage, 'Vorlage', $umbenannt, null, $n)],
    'Blockvorlage löschen' => ['vorlage', 'post', static fn (DraftKey $k, int $n, int $vorlage): array => ReusableBlockService::getInstance()->delete($vorlage, true)],
];
/** Legt für die Wege mit Vorlage eine an, die der Beitrag nur mittelbar enthält. */
$vorlage = static function (DraftKey $key) use ($db): int {
    $vorlagen = ReusableBlockService::getInstance();
    $innen = (int) $vorlagen->save(0, 'Vorlage', Fassung::text('Alter Baustein'), null, 1)['id'];
    $block = static fn (int $id): string => (string) json_encode(['blocks' => [['id' => 'vorlage001', 'type' => ReusableBlockService::BLOCK_TYPE, 'data' => ['id' => $id]]]]);
    $aussen = $block((int) $vorlagen->save(0, 'Hülle', $block($innen), null, 1)['id']);
    $db->execute('UPDATE cms_posts SET content = ? WHERE id = ?', [$aussen, $key->id]);
    $vorlagen->syncUsage('post', $key->id, [$aussen]);

    return $innen;
};
