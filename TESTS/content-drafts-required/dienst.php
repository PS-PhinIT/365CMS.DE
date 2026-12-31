<?php
/**
 * Teil von content-drafts-required, läuft im Prozess der Testinstallation: jeder Schreibweg aus der Tabelle „Schreibwege“ dreimal, mit
 * Freigabepflicht ohne und mit Freigaberecht und ohne Pflicht (T450-50, T450-51, S450-03).
 */

declare(strict_types=1);

use CMS\Database;
use CMS\Hooks;
use CMS\PageManager;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentExpiryService;
use CMS\Services\Content\ContentWorkflow;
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
use CMS\Services\EditorialCalendarService;
use CMS\Services\Exchange\ContentEntryExchangeProvider;
use CMS\Services\Exchange\ContentRowExchangeProvider;
use CMS\Services\Links\LinkCheckService;
use CMS\Services\Links\LinkReplacer;
use CMS\Services\PostRevisionService;
use CMS\Services\ReusableBlocks\ReusableBlockService;
use CMS\Services\SEO\PostSeoMetaCsvService;
use CMS\Services\SEOService;

require dirname(__DIR__) . '/content-drafts/helfer.php';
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

foreach ($wege as $weg => [$behandlung, $art, $aufruf]) {
    $feld = $wege[$weg][3] ?? null;
    $mehr = $wege[$weg][4] ?? [];
    Fassung::teil('T450-50 ' . $weg, static function () use ($weg, $behandlung, $art, $aufruf, $feld, $mehr, $neu, $stand, $felder, $pflicht, $vorlage, $db): void {
        foreach (['ohne Recht' => ['autor', true], 'mit Recht' => ['admin', true], 'ohne Pflicht' => ['autor', false]] as $lage => [$konto, $an]) {
            $key = $neu($art, $mehr);
            $fassungKey = $feld === 'seo_en' ? new DraftKey($key->type, $key->id) : $key;
            $block = $behandlung === 'vorlage' ? $vorlage($key) : 0;
            $text = static fn (): string => (string) $db->get_var('SELECT content FROM cms_reusable_blocks WHERE id = ?', [$block]);
            [$vorher, $textVorher] = [$stand($key), $text()];
            $pflicht($an);
            $antwort = $aufruf($key, Fassung::als($konto), $block);
            $meldung = ($antwort['message'] ?? '') . ' ' . ($antwort['error'] ?? '');
            $gleich = $stand($key) === $vorher && $text() === $textVorher;
            // Sprachfassungen ändert schon seit 4.4 nur, wer veröffentlichen darf.
            $immer = !$an && (str_contains($art, '/') || $feld === 'seo_en' || str_starts_with($weg, 'XLIFF'));
            if ($lage === 'ohne Recht') {
                Fassung::pruefe($gleich, 'mit Pflicht ohne Recht bleibt die öffentliche Fassung', [$antwort, $vorher, $stand($key)]);
                if ($behandlung === 'fassung') {
                    Fassung::pruefe($antwort['success'] && isset($felder($fassungKey)[$feld]) && (string) $felder($fassungKey)[$feld] !== '' && $felder($fassungKey)[$feld] !== ($vorher[$key->locale !== '' ? 1 : 0][$feld] ?? ''), 'die Änderung steht in der Arbeitsfassung', [$antwort, $felder($fassungKey)]);
                    Fassung::pruefe(str_contains($meldung, 'Zur Prüfung einreichen'), 'die Meldung nennt den nächsten Schritt', $meldung);
                    Fassung::pruefe(!str_contains((string) json_encode($antwort), 'fields_json') && !is_object($antwort['draft'] ?? null), 'die Antwort enthält keine Feldwerte');
                } else {
                    Fassung::pruefe(!$antwort['success'] && Fassung::fassung($fassungKey) === null, 'abgelehnt, ohne Fassung', $antwort);
                    Fassung::pruefe($behandlung === 'still' || (str_contains($meldung, 'Freigabe') && str_contains($meldung, 'Arbeitsfassung')), 'die Meldung nennt Grund und Ausweg', $meldung);
                }
            } elseif ($immer) {
                Fassung::pruefe(!$antwort['success'] && $gleich && !str_contains($meldung, 'Zur Prüfung einreichen'), 'ohne Pflicht abgelehnt wie in 4.4', $antwort);
            } else {
                Fassung::pruefe($antwort['success'] && !$gleich && Fassung::fassung($fassungKey) === null, $lage . ' gilt die Änderung sofort', [$antwort, Fassung::fassung($fassungKey)]);
            }
        }
        $pflicht(true);
    });
}

Fassung::teil('T450-50 Sammelaktion über gemischte Inhalte', static function () use ($neu, $pflicht, $autor, $kategorie): void {
    $pflicht(true);
    Fassung::als('autor');
    $offen = $neu('post');
    $entwurf = $neu('post', ['status' => 'draft']);
    $antwort = (new PostsModule())->bulkAction('set_category', [$offen->id, $entwurf->id, $neu('post')->id], ['bulk_category_id' => $kategorie]);
    Fassung::pruefe($antwort['success'] && ($antwort['type'] ?? '') === 'warning' && str_contains($antwort['message'], '1 Beitrag') && str_contains($antwort['message'], '2 veröffentlichte Inhalte'), 'Entwürfe ändern sich, die Meldung nennt die Zahl der übrigen', $antwort);
    Fassung::gleich([$kategorie, false], [(int) Fassung::zeile($entwurf)['category_id'], (int) Fassung::zeile($offen)['category_id'] === $kategorie], 'nur der Entwurf hat die Kategorie');
    // „Veröffentlichen“ reicht ein, was das Konto nicht freigeben darf.
    (new PostsModule())->bulkAction('publish', [$entwurf->id, $offen->id]);
    Fassung::gleich('pending', Fassung::zeile($entwurf)['status'], 'Entwurf ist eingereicht statt veröffentlicht');
});

Fassung::teil('T450-50 Kalender', static function () use ($neu, $pflicht): void {
    foreach ([true, false] as $an) {
        $pflicht($an);
        Fassung::als('autor');
        $key = $neu('post', ['published_at' => '2097-01-01 10:00:00']);
        $vorher = Fassung::zeile($key);
        $antwort = EditorialCalendarService::getInstance()->move('post', $key->id, '2098-02-02', false);
        Fassung::pruefe($antwort['status'] === 403 && Fassung::zeile($key) === $vorher, 'geplanten Beitrag verschiebt nur, wer freigeben darf, auch ohne Pflicht', $antwort);
    }
});

Fassung::teil('T450-50 Neue Inhalte aus einem Paket', static function () use ($neu, $pflicht, $paket, $db): void {
    foreach (['page' => new ContentRowExchangeProvider('page'), 'post' => new ContentRowExchangeProvider('post'), 'content_entry' => new ContentEntryExchangeProvider()] as $art => $provider) {
        foreach ([['autor', true, 'draft'], ['admin', true, 'published'], ['autor', false, 'published']] as $n => [$konto, $an, $status]) {
            $pflicht($an);
            $nutzer = Fassung::als($konto);
            $vorlage = $neu($art);
            $antwort = $provider->import($paket($vorlage, ['slug' => "paket-{$n}-" . strtr($art, '_', '-'), 'slug_en' => '', 'translations' => [['locale' => 'fr', 'title' => 'Nouveau', 'slug' => "nouveau-{$n}", 'content' => Fassung::text('Nouveau'), 'status' => 'published']]]), new ImportContext('skip', $nutzer));
            $key = new DraftKey($art, (int) $antwort->newId);
            Fassung::gleich([$status, $status], [Fassung::zeile($key)['status'] ?? null, Fassung::zeile(new DraftKey($art, $key->id, 'fr'))['status'] ?? null], "{$art}: {$konto}, Pflicht " . ($an ? 'an' : 'aus') . ' → ' . $status);
            Fassung::gleich($status === 'draft', str_contains($antwort->notice, 'Freigabe'), "{$art}: Bericht nennt den Grund");
        }
    }
});

Fassung::teil('T450-50 WordPress-Import', static function () use ($neu, $pflicht, $db): void {
    require_once ABSPATH . 'plugins/cms-importer/includes/class-xml-parser.php';
    require_once ABSPATH . 'plugins/cms-importer/includes/class-importer.php';
    CMS_Importer_DB::create_tables();
    $eintraege = static fn (int $n): string => implode('', array_map(static fn (array $e): string => "<item><title><![CDATA[{$e[1]}]]></title><link>https://alt{$n}.example.test/{$e[2]}/</link><guid isPermaLink=\"false\">https://alt{$n}.example.test/?p={$e[0]}</guid>"
        . "<content:encoded><![CDATA[<p>Importiert</p>]]></content:encoded><wp:post_id>{$e[0]}</wp:post_id><wp:post_date>2024-03-05 10:11:12</wp:post_date><wp:post_name>{$e[3]}</wp:post_name><wp:status>publish</wp:status><wp:post_parent>0</wp:post_parent><wp:post_type>post</wp:post_type></item>",
        [[1, 'Neu', "neu-{$n}", "neu-{$n}"], [2, 'Imported', "en/blog/offen-{$n}", "offen-{$n}"]]));
    foreach ([['autor', true, 'draft', false], ['admin', true, 'published', true], ['autor', false, 'published', true]] as $n => [$konto, $an, $status, $ersetzt]) {
        $pflicht($an);
        $key = $neu('post', ['slug' => "offen-{$n}", 'title_en' => null, 'slug_en' => null, 'content_en' => null, 'excerpt_en' => null]);
        $nutzer = Fassung::als($konto);
        $datei = (string) tempnam(sys_get_temp_dir(), 'wxr');
        file_put_contents($datei, '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>Alt</title>'
            . "<link>https://alt{$n}.example.test</link><wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>https://alt{$n}.example.test</wp:base_site_url><wp:base_blog_url>https://alt{$n}.example.test</wp:base_blog_url>" . $eintraege($n) . '</channel></rss>');
        $gelesen = (new CMS_Importer_XML_Parser())->parse($datei);
        unlink($datei);
        $wahl = ['skip_duplicates' => true, 'import_drafts' => true, 'generate_report' => false];
        $vorschau = (new CMS_Importer_Service())->preview($gelesen, 'alt.xml', $wahl);
        $antwort = (new CMS_Importer_Service())->import($gelesen, 'alt.xml', $nutzer, $wahl);
        $lage = "{$konto}, Pflicht " . ($an ? 'an' : 'aus');
        Fassung::gleich($status, $db->get_var('SELECT status FROM cms_posts WHERE slug = ?', ["neu-{$n}"]), "{$lage}: neuer Beitrag als {$status}");
        Fassung::pruefe((Fassung::zeile($key)['title_en'] === 'Imported') === $ersetzt, "{$lage}: englische Fassung eines veröffentlichten Beitrags " . ($ersetzt ? 'ergänzt' : 'bleibt'), [Fassung::zeile($key), $antwort]);
        Fassung::gleich([$antwort['imported'], !$ersetzt], [$vorschau['would_import'], str_contains((string) json_encode([$antwort, $vorschau['skip_reasons']], JSON_UNESCAPED_UNICODE), 'brauchen eine Freigabe')], "{$lage}: Vorschau und Bericht passen dazu");
    }
});

Fassung::teil('T450-50 Links ersetzen', static function () use ($neu, $pflicht, $dienst, $db): void {
    $ersetze = static function (DraftKey $key, string $konto) use ($db): array {
        LinkCheckService::getInstance()->indexSource('post', $key->id, true);
        $ziel = (int) $db->get_var("SELECT id FROM cms_link_targets WHERE url = '/altes-ziel'");

        return (new LinkReplacer(LinkCheckService::getInstance()))->apply($ziel, '/neues-ziel', Fassung::als($konto));
    };
    foreach ([['autor', true, false], ['verwalter', true, true], ['autor', false, true]] as [$konto, $an, $ersetzt]) {
        $pflicht($an);
        $key = $neu('post', ['content' => Fassung::text('Siehe <a href="/altes-ziel">hier</a>')]);
        $antwort = $ersetze($key, $konto);
        Fassung::pruefe($antwort['success'] === $ersetzt && str_contains(Fassung::zeile($key)['content'], '/neues-ziel') === $ersetzt, "{$konto}, Pflicht " . ($an ? 'an' : 'aus') . ($ersetzt ? ': ersetzt' : ': bleibt'), $antwort);
        if (!$ersetzt) {
            Fassung::pruefe(str_contains($antwort['error'], 'Freigabe') && str_contains($antwort['error'], 'Arbeitsfassung'), 'Meldung nennt Grund und Ausweg', $antwort);
        }
        $db->execute('DELETE FROM cms_posts WHERE id = ?', [$key->id]);
        LinkCheckService::getInstance()->indexSource('post', $key->id, true);
    }
    Fassung::pruefe((int) $db->get_var("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'seo.links.replaced'") >= 2, 'die Ausnahme steht im Protokoll');
});

Fassung::teil('Eingaben, die der Fassung widersprechen', static function () use ($neu, $pflicht, $dienst, $formular, $felder): void {
    $pflicht(true);
    $admin = Fassung::als('admin');
    $key = $neu('post');
    $dienst->save($key, ['title' => 'Von der Redaktion'], $admin);
    $antwort = (new PostsModule())->save($formular($key, ['title' => 'Von außen']), Fassung::als('autor'));
    Fassung::pruefe(!$antwort['success'] && str_contains($antwort['error'], 'Titel') && str_contains($antwort['error'], 'Editor') && $felder($key)['title'] === 'Von der Redaktion', 'fremder Text in der Fassung bleibt, die Meldung nennt das Feld', $antwort);
    $antwort = (new PostsModule())->save($formular($key, ['excerpt' => 'Von außen']), Fassung::als('autor'));
    Fassung::pruefe($antwort['success'] && $felder($key)['title'] === 'Von der Redaktion' && $felder($key)['excerpt'] === 'Von außen', 'andere Felder kommen dazu', $antwort);
    $antwort = (new PostsModule())->save($formular($neu('post'), ['slug' => Fassung::zeile($key)['slug']]), Fassung::als('autor'));
    Fassung::pruefe(!$antwort['success'] && str_contains($antwort['error'], 'Slug'), 'ungültige Eingaben lehnt dieselbe Prüfung ab', $antwort);
});

Fassung::teil('Freigabe hebt die Pflicht nicht aus', static function () use ($neu, $pflicht, $dienst, $formular): void {
    $pflicht(true);
    $autor = Fassung::als('autor');
    foreach (['post' => PostsModule::class, 'page' => PagesModule::class] as $art => $modul) {
        $key = $neu($art);
        (new $modul())->save($formular($key, ['title' => 'Eingereicht']), $autor);
        $version = $dienst->find($key)->version;
        Fassung::gleich('draft_forbidden', $dienst->publish($key, $autor, $version)['code'] ?? '', $art . ': ohne Recht wird nichts veröffentlicht');
        Fassung::pruefe($dienst->submit($key, $autor, $version)['success'], $art . ': einreichen geht');
        Fassung::gleich('draft_forbidden', $dienst->approve($key, $autor, $version)['code'] ?? '', $art . ': selbst freigeben nicht');
        $admin = Fassung::als('admin');
        Fassung::pruefe($dienst->approve($key, $admin, $version)['success'] && Fassung::zeile($key)['title'] === 'Eingereicht', $art . ': die Freigabe veröffentlicht');
        Fassung::als('autor');
    }
});

Fassung::teil('Entwürfe, Papierkorb und Abläufe des CMS bleiben, wie sie sind', static function () use ($neu, $pflicht, $formular, $db): void {
    $pflicht(true);
    $autor = Fassung::als('autor');
    foreach (['post' => PostsModule::class, 'page' => PagesModule::class] as $art => $modul) {
        $antwort = (new $modul())->save(['title' => 'Ganz neu ' . $art, 'slug' => 'ganz-neu-' . $art, 'content' => Fassung::text('Neu'), 'status' => 'draft', 'editor_locale' => 'de'], $autor);
        Fassung::pruefe($antwort['success'] && Fassung::zeile(new DraftKey($art, (int) $antwort['id']))['title'] === 'Ganz neu ' . $art, $art . ': neue Inhalte legt das Konto an', $antwort);
        $key = $neu($art, ['status' => 'draft']);
        $antwort = (new $modul())->save($formular($key, ['title' => 'Entwurf']), $autor);
        Fassung::pruefe($antwort['success'] && Fassung::zeile($key)['title'] === 'Entwurf' && Fassung::fassung($key) === null, $art . ': Entwürfe speichert das Konto direkt', $antwort);
        $antwort = (new $modul())->save($formular($key, ['title' => 'Entwurf', 'status' => 'published', 'publish_date' => '2024-01-01', 'publish_time' => '10:00', 'category_id' => Fassung::kategorie('microsoft-365')]), $autor);
        Fassung::gleich('pending', Fassung::zeile($key)['status'], $art . ': veröffentlichen heißt weiter einreichen');
        $offen = $neu($art);
        $text = Fassung::zeile($offen)['content'];
        $modulObjekt = new $modul();
        Fassung::pruefe($modulObjekt->trash($offen->id)['success'] && $modulObjekt->restore($offen->id)['success'], $art . ': Papierkorb folgt dem Löschrecht');
        Fassung::gleich($text, Fassung::zeile($offen)['content'], $art . ': und ändert keinen Text');
    }
    $abgelaufen = $neu('page', ['expires_at' => '2024-05-05 10:00:00']);
    (new ReflectionProperty(CMS\Auth::class, 'currentUser'))->setValue(CMS\Auth::instance(), null);
    ContentExpiryService::instance()->processExpired();
    Fassung::gleich('draft', Fassung::zeile($abgelaufen)['status'], 'der Ablauf im Cron gilt');
    $seite = $neu('page');
    Fassung::pruefe(PageManager::instance()->updatePage($seite->id, ['title' => 'Vom CMS']) && Fassung::zeile($seite)['title'] === 'Vom CMS', 'ohne Konto handelt das CMS selbst');
});

Fassung::teil('Nur eine Person mit Freigaberecht', static function () use ($neu, $pflicht, $dienst, $formular, $db): void {
    $pflicht(true);
    $gesendet = [];
    $konten = $db->get_col("SELECT id FROM cms_users WHERE role = 'admin' AND username <> 'admin' AND status = 'active'");
    $db->execute("UPDATE cms_users SET status = 'inactive' WHERE role = 'admin' AND username <> 'admin'");
    $admin = Fassung::als('admin');
    $autor = Fassung::als('autor');
    // Der Beitrag gehört dem einzigen Konto mit Freigaberecht, geändert hat ihn ein anderes.
    $key = $neu('post', ['author_id' => $admin]);
    (new PostsModule())->save($formular($key, ['title' => 'Vom Autor']), $autor);
    $mitteilungen = (int) $db->get_var('SELECT COUNT(*) FROM cms_notifications WHERE user_id = ?', [$admin]);
    Fassung::pruefe($dienst->submit($key, $autor, $dienst->find($key)->version)['success'], 'eingereicht');
    Fassung::gleich($mitteilungen + 1, (int) $db->get_var('SELECT COUNT(*) FROM cms_notifications WHERE user_id = ?', [$admin]), 'die einzige Person mit Freigaberecht erfährt davon');
    Fassung::als('admin');
    $ansicht = static fn (): ?array => (new CMS\Services\Content\Drafts\DraftEditor())->state($key, $admin)['review'];
    Fassung::gleich([true, true, false], [$ansicht()['alone'], $ansicht()['can_withdraw'], $ansicht()['can_review']], 'sie gibt nicht frei, sieht aber den Ausweg');
    $db->execute('UPDATE cms_users SET status = \'active\' WHERE id = ?', [$konten[0]]);
    Fassung::gleich(false, $ansicht()['alone'], 'gibt es eine zweite, muss die freigeben');
    $db->execute('UPDATE cms_users SET status = \'inactive\' WHERE id = ?', [$konten[0]]);
    Fassung::pruefe($dienst->withdraw($key, $admin)['success'] && $dienst->publish($key, $admin, $dienst->find($key)->version)['success'] && Fassung::zeile($key)['title'] === 'Vom Autor', 'zurückziehen und selbst veröffentlichen geht');
    $eigener = $neu('page', ['author_id' => $admin]);
    Fassung::pruefe((new PagesModule())->save($formular($eigener, ['title' => 'Eigene Seite']), $admin)['success'] && Fassung::zeile($eigener)['title'] === 'Eigene Seite', 'eigene Inhalte aktualisiert sie wie bisher sofort');
    $db->execute("UPDATE cms_users SET status = 'active' WHERE role = 'admin'");
});

Fassung::teil('Auch im Papierkorb gilt die Freigabepflicht', static function () use ($pflicht, $neu, $db): void {
    // Wiederhergestellt käme der Inhalt mit dem früheren Status zurück, samt allem, was inzwischen geändert wurde.
    $wege = [
        'SEO-Angaben' => static function (DraftKey $k): bool { try { SEOService::getInstance()->saveContentMeta($k->type, $k->id, ['focus_keyphrase' => 'Neu']); return true; } catch (RuntimeException) { return false; } },
        'englische Texte' => static fn (DraftKey $k): bool => EnglishTextWriter::update($k->type, $k->id, ['title' => 'New']),
        'SEO-Prüfung' => static fn (DraftKey $k): bool => (new SeoSuiteModule())->saveAuditItem(['content_type' => $k->type, 'content_id' => (string) $k->id, 'meta_title' => 'Neu'])['success'],
        'SEO-Übersicht' => static fn (DraftKey $k): bool => (new SeoDashboardModule())->saveAuditItem(['content_type' => $k->type, 'content_id' => (string) $k->id, 'meta_title' => 'Neu'])['success'],
        'PageManager' => static fn (DraftKey $k): bool => $k->type === 'page' && PageManager::instance()->updatePage($k->id, ['title' => 'Neu']),
    ];
    $pflicht(true);
    foreach (['post' => 'posts', 'page' => 'pages'] as $art => $tabelle) {
        foreach (['published' => 'veröffentlicht', 'draft' => 'Entwurf'] as $vorher => $name) {
            foreach (['autor' => $vorher === 'draft', 'admin' => true] as $konto => $erlaubt) {
                foreach ($wege as $weg => $aufruf) {
                    if ($weg === 'PageManager' && $art === 'post') {
                        continue;
                    }
                    $key = $neu($art);
                    $db->execute("UPDATE cms_{$tabelle} SET status = 'trash', previous_status = ?, trashed_at = NOW() WHERE id = ?", [$vorher, $key->id]);
                    $davor = [Fassung::zeile($key), (array) $db->get_row('SELECT * FROM cms_seo_meta WHERE content_type = ? AND content_id = ?', [$art, $key->id])];
                    Fassung::als($konto);
                    Fassung::gleich($erlaubt, $aufruf($key), "{$art}, vorher {$name}, {$konto}: {$weg}");
                    if (!$erlaubt) {
                        Fassung::gleich($davor, [Fassung::zeile($key), (array) $db->get_row('SELECT * FROM cms_seo_meta WHERE content_type = ? AND content_id = ?', [$art, $key->id])], "{$art}, {$konto}: {$weg} ändert nichts");
                    }
                }
            }
        }
    }
});

Fassung::teil('Freigabepflicht je Typ', static function () use ($pflicht, $db): void {
    $gate = PublishGate::instance();
    $pflicht(true);
    Fassung::gleich([true, true, true, false], array_map($gate->isApprovalRequired(...), ['post', 'page', 'notiz', '']), 'Beiträge, Seiten und eigene Inhaltstypen, nicht aber Inhalte ohne Freigabe');
    Fassung::als('autor');
    Fassung::gleich([], [...$gate->heldIds('kb_entry', [1]), ...$gate->heldIds('download', [1])], 'Wissensdatenbank und Downloads kennen keine Freigabe');
    $db->execute("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
    Fassung::gleich([false, false, false], [$gate->isActive(), $gate->isApprovalRequired('post'), $gate->isApprovalRequired('notiz')], 'fehlt die Einstellung wie nach einem Update, ist die Pflicht aus');
});

Fassung::teil('Ohne Pflicht keine zusätzliche Abfrage', static function () use ($neu, $dienst, $db): void {
    Fassung::als('autor');
    $key = $neu('post');
    $frage = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value;
    $davor = $frage();
    $dienst->isHeld($key, 5);
    PublishGate::instance()->heldIds('post', [$key->id]);
    PublishGate::instance()->heldIds('content_entry', [$key->id]);
    Fassung::gleich(1, $frage() - $davor, 'die Prüfung liest nur die geladene Einstellung');
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
