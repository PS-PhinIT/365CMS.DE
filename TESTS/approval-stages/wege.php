<?php
/**
 * Teil von approval-stages, läuft im Prozess der Testinstallation: jeder Schreibweg aus der Tabelle „Schreibwege“ mit offenen Stufen,
 * ohne Freigaberecht, mit Freigaberecht und als Admin (T451-36).
 */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ContentExpiryService;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\XliffExchangeService;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\EditorialCalendarService;
use CMS\Services\Exchange\ContentEntryExchangeProvider;
use CMS\Services\Exchange\ContentRowExchangeProvider;
use CMS\Services\Links\LinkCheckService;
use CMS\Services\Links\LinkReplacer;
use CMS\Services\ReusableBlocks\ReusableBlockService;

require __DIR__ . '/helfer.php';
require dirname(__DIR__) . '/content-drafts-required/wege.php';

// Dieselbe Datenbank wie in dienst.php: andere Slugs.
(new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, 5000);
Stufen::richteEin(Stufen::DREI);
$pflicht(false);

foreach ($wege as $weg => [$behandlung, $art, $aufruf]) {
    $feld = $wege[$weg][3] ?? null;
    $mehr = $wege[$weg][4] ?? [];
    Fassung::teil('T451-36 ' . $weg, static function () use ($behandlung, $art, $aufruf, $feld, $mehr, $neu, $stand, $felder, $vorlage, $db): void {
        foreach (['autor', 'chef', 'admin'] as $konto) {
            $key = $neu($art, $mehr);
            $fassungKey = $feld === 'seo_en' ? new DraftKey($key->type, $key->id) : $key;
            $block = $behandlung === 'vorlage' ? $vorlage($key) : 0;
            $text = static fn (): string => (string) $db->get_var('SELECT content FROM cms_reusable_blocks WHERE id = ?', [$block]);
            [$vorher, $textVorher] = [$stand($key), $text()];
            $antwort = $aufruf($key, Fassung::als($konto), $block);
            Fassung::pruefe($stand($key) === $vorher && $text() === $textVorher, "{$konto}: die öffentliche Fassung bleibt", [$antwort, $vorher, $stand($key)]);
            if ($behandlung === 'fassung') {
                Fassung::pruefe($antwort['success'] && (string) ($felder($fassungKey)[$feld] ?? '') !== '', "{$konto}: die Änderung steht in der Arbeitsfassung", [$antwort, $felder($fassungKey)]);
            } else {
                Fassung::pruefe(!$antwort['success'] && Fassung::fassung($fassungKey) === null, "{$konto}: abgelehnt, ohne Fassung", $antwort);
            }
        }
    });
}

Fassung::teil('T451-36 Veröffentlichen an den Stufen vorbei', static function () use ($neu, $formular, $db): void {
    foreach (['autor', 'chef', 'admin'] as $konto) {
        foreach (['post' => PostsModule::class, 'page' => PagesModule::class] as $art => $modul) {
            $entwurf = $neu($art, ['status' => 'draft']);
            $antwort = (new $modul())->save($formular($entwurf, ['status' => 'published', 'publish_date' => '2024-01-01', 'publish_time' => '10:00']), Fassung::als($konto));
            Fassung::gleich('pending', Fassung::zeile($entwurf)['status'], "{$konto}, {$art}: „Veröffentlichen“ reicht ein");
            Fassung::pruefe(Stufen::durchlauf($entwurf) !== null && str_contains($antwort['message'] ?? '', 'Stufe 1'), "{$konto}, {$art}: der Durchlauf beginnt, die Meldung sagt es", $antwort);
            $entwurf = $neu($art, ['status' => 'draft']);
            $antwort = (new $modul())->bulkAction('publish', [$entwurf->id]);
            Fassung::gleich(['pending', true], [Fassung::zeile($entwurf)['status'], $antwort['success']], "{$konto}, {$art}: die Sammelaktion reicht ein");
            $antwort = (new $modul())->bulkAction('publish', [$entwurf->id]);
            Fassung::gleich(['pending', false], [Fassung::zeile($entwurf)['status'], $antwort['success']], "{$konto}, {$art}: auch beim zweiten Mal erscheint nichts");
            Fassung::pruefe(!(new $modul())->workflowAction('approve', $entwurf->id, '')['success'], "{$konto}, {$art}: „Freigeben“ ohne geprüften Stand abgelehnt");
            $fassung = $neu($art);
            $dienst = ContentDraftService::getInstance();
            $nutzer = Fassung::als($konto);
            $version = $dienst->save($fassung, ['title' => 'Neu'], $nutzer)['version'];
            Fassung::pruefe(!$dienst->publish($fassung, $nutzer, $version)['success'] && Fassung::zeile($fassung)['title'] !== 'Neu', "{$konto}, {$art}: die Arbeitsfassung lässt sich nicht direkt veröffentlichen");
        }
        $entwurf = $neu('content_entry', ['status' => 'draft']);
        $antwort = CMS\Services\Content\Types\ContentEntryService::getInstance()->save(Fassung::typ(), $entwurf->id, $formular($entwurf, ['status' => 'published', 'published_date' => '2024-02-03', 'published_time' => '04:05']), Fassung::als($konto));
        Fassung::gleich('pending', Fassung::zeile($entwurf)['status'], "{$konto}, Eintrag: reicht ein" . ($antwort['success'] ? '' : ' – ' . $antwort['error']));
        $fr = Fassung::uebersetzung('page', 'fr', ['status' => 'draft']);
        $antwort = TranslationEditorService::getInstance()->save('page', $fr->id, 'fr', ['title' => 'Nouveau', 'content' => Fassung::text('Neuf'), 'status' => 'published'], Fassung::als($konto));
        Fassung::pruefe(Fassung::zeile($fr)['status'] === 'draft' && str_contains($antwort['message'] ?? '', 'Freigabestufen'), "{$konto}, Sprachfassung: bleibt Entwurf, die Meldung sagt es", $antwort);
    }
});

Fassung::teil('T451-36 Kalender, Löschen einer Sprachfassung, Papierkorb', static function () use ($neu): void {
    foreach (['autor' => false, 'chef' => true, 'admin' => true] as $konto => $darf) {
        Fassung::als($konto);
        $key = $neu('post', ['published_at' => '2097-01-01 10:00:00']);
        Fassung::gleich($darf, EditorialCalendarService::getInstance()->move('post', $key->id, '2098-02-02', false)['status'] === 200, "{$konto}: geplanten Termin verschieben braucht das Freigaberecht");
        $fr = $neu('page/fr');
        Fassung::gleich($darf, TranslationEditorService::getInstance()->delete('page', $fr->id, 'fr', Fassung::als($konto))['success'], "{$konto}: veröffentlichte Sprachfassung löschen ebenso");
        $seite = $neu('page');
        Fassung::pruefe((new PagesModule())->trash($seite->id)['success'] && (new PagesModule())->restore($seite->id)['success'] && Fassung::zeile($seite)['status'] === 'published', "{$konto}: der Papierkorb folgt dem Löschrecht");
    }
});

Fassung::teil('T451-36 Import legt nur Entwürfe an', static function () use ($neu, $paket, $db): void {
    foreach (['page' => new ContentRowExchangeProvider('page'), 'post' => new ContentRowExchangeProvider('post'), 'content_entry' => new ContentEntryExchangeProvider()] as $art => $provider) {
        foreach (['autor', 'chef', 'admin'] as $konto) {
            $nutzer = Fassung::als($konto);
            $antwort = $provider->import($paket($neu($art), ['slug' => "stufe-{$konto}-" . strtr($art, '_', '-'), 'slug_en' => '', 'translations' => [['locale' => 'fr', 'title' => 'Nouveau', 'slug' => "etape-{$konto}", 'content' => Fassung::text('Nouveau'), 'status' => 'published']]]), new ImportContext('skip', $nutzer));
            $key = new DraftKey($art, (int) $antwort->newId);
            Fassung::gleich(['draft', 'draft'], [Fassung::zeile($key)['status'] ?? null, Fassung::zeile(new DraftKey($art, $key->id, 'fr'))['status'] ?? null], "{$konto}, {$art}");
        }
    }
    require_once ABSPATH . 'plugins/cms-importer/includes/class-xml-parser.php';
    require_once ABSPATH . 'plugins/cms-importer/includes/class-importer.php';
    CMS_Importer_DB::create_tables();
    $offen = $neu('post', ['slug' => 'stufen-offen', 'title_en' => null, 'slug_en' => null, 'content_en' => null, 'excerpt_en' => null]);
    $eintrag = static fn (int $n, string $titel, string $pfad, string $slug): string => "<item><title>{$titel}</title><link>https://alt.example.test/{$pfad}/</link><guid isPermaLink=\"false\">https://alt.example.test/?p={$n}</guid><content:encoded><![CDATA[<p>Importiert</p>]]></content:encoded><wp:post_id>{$n}</wp:post_id><wp:post_date>2024-03-05 10:11:12</wp:post_date><wp:post_name>{$slug}</wp:post_name><wp:status>publish</wp:status><wp:post_parent>0</wp:post_parent><wp:post_type>post</wp:post_type></item>";
    $datei = (string) tempnam(sys_get_temp_dir(), 'wxr');
    file_put_contents($datei, '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>Alt</title>'
        . '<link>https://alt.example.test</link><wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>https://alt.example.test</wp:base_site_url><wp:base_blog_url>https://alt.example.test</wp:base_blog_url>'
        . $eintrag(1, 'Neu', 'stufen-neu', 'stufen-neu') . $eintrag(2, 'Imported', 'en/blog/stufen-offen', 'stufen-offen') . '</channel></rss>');
    $gelesen = (new CMS_Importer_XML_Parser())->parse($datei);
    unlink($datei);
    (new CMS_Importer_Service())->import($gelesen, 'alt.xml', Fassung::als('admin'), ['skip_duplicates' => true, 'import_drafts' => true, 'generate_report' => false]);
    Fassung::gleich(['draft', null], [$db->get_var("SELECT status FROM cms_posts WHERE slug = 'stufen-neu'"), Fassung::zeile($offen)['title_en']], 'WordPress, Admin: Neues als Entwurf, Veröffentlichtes bleibt');
});

Fassung::teil('T451-36 Verwaltung mit Protokoll', static function () use ($neu, $db): void {
    foreach (['autor' => false, 'verwalter' => true, 'admin' => true] as $konto => $darf) {
        foreach (['post', 'page'] as $art) {
            $key = $neu($art, ['content' => Fassung::text('Siehe <a href="/altes-ziel">hier</a>')]);
            LinkCheckService::getInstance()->indexSource($art, $key->id, true);
            $ziel = (int) $db->get_var("SELECT id FROM cms_link_targets WHERE url = '/altes-ziel'");
            $davor = (int) $db->get_var("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'seo.links.replaced'");
            $antwort = (new LinkReplacer(LinkCheckService::getInstance()))->apply($ziel, '/neues-ziel', Fassung::als($konto));
            Fassung::gleich([$darf, $darf ? 1 : 0], [str_contains(Fassung::zeile($key)['content'], '/neues-ziel'), (int) $db->get_var("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'seo.links.replaced'") - $davor], "{$konto}, {$art}: toten Link ersetzen " . ($darf ? 'geht' : 'nicht') . ($antwort['success'] === $darf ? '' : ' (Meldung passt nicht)'));
            $db->execute('DELETE FROM cms_' . ($art === 'post' ? 'posts' : 'pages') . ' WHERE id = ?', [$key->id]);
            LinkCheckService::getInstance()->indexSource($art, $key->id, true);
        }
    }
    require_once ABSPATH . 'admin/modules/legal/LegalSitesModule.php';
    Fassung::als('admin');
    $seite = $neu('page');
    $modul = new LegalSitesModule();
    Fassung::pruefe((new ReflectionMethod($modul, 'updatePage'))->invoke($modul, $seite->id, ['title' => 'Impressum']) && Fassung::zeile($seite)['title'] === 'Impressum', 'Rechtstexte schreibt der Admin sofort');
    Fassung::gleich(1, (int) $db->get_var("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'content.approval_exempt' AND entity_id = ?", [$seite->id]), 'die Ausnahme steht im Protokoll');
});

Fassung::teil('T451-36 Ablauf und Aufrufe ohne Konto', static function () use ($neu, $db): void {
    $seite = $neu('page');
    $abgelaufen = $neu('page', ['expires_at' => '2024-05-05 10:00:00']);
    $wartet = Stufen::eingereicht('page');
    (new ReflectionProperty(CMS\Auth::class, 'currentUser'))->setValue(CMS\Auth::instance(), null);
    ContentExpiryService::instance()->processExpired();
    Fassung::gleich('draft', Fassung::zeile($abgelaufen)['status'], 'der Ablauf im Cron gilt');
    Fassung::pruefe(CMS\PageManager::instance()->updatePage($seite->id, ['title' => 'Vom CMS']), 'ohne Konto handelt das CMS selbst');
    Hooks::doAction('cms_cron_hourly');
    Hooks::doAction('cms_cron_daily');
    Fassung::gleich('pending', Fassung::zeile($wartet)['status'], 'kein Lauf gibt etwas frei');
    Fassung::pruefe(!ApprovalRunService::getInstance()->approve('page', $wartet->id, 0, ApprovalRunService::getInstance()->version('page', $wartet->id))['success'], 'ohne Konto keine Entscheidung');
});

Fassung::teil('T451-36 Folgeaktionen bekommen keine Ausnahme', static function () use ($neu): void {
    Stufen::richteEin(Stufen::EINE);
    $andere = $neu('page');
    Hooks::addAction('cms_after_page_save', $hook = static function () use ($andere): void {
        CMS\PageManager::instance()->updatePage($andere->id, ['title' => 'Über den Hook']);
    });
    $fassung = Stufen::fassung($neu('page'), ['title' => 'Freigegeben']);
    $antwort = Stufen::gibFrei($fassung, 'chef');
    Hooks::removeAction('cms_after_page_save', $hook);
    Fassung::pruefe($antwort['success'] && Fassung::zeile($fassung)['title'] === 'Freigegeben', 'die Freigabe erscheint', $antwort);
    Fassung::pruefe(Fassung::zeile($andere)['title'] !== 'Über den Hook', 'ein Plugin ändert dabei keinen anderen Inhalt');
    Stufen::richteEin(Stufen::DREI);
});

Fassung::teil('T451-36 Eingereichtes ändern beginnt bei Stufe 1', static function () use ($kategorie, $xliff, $db): void {
    $aenderungen = [
        'Sammelaktion Kategorie' => static fn (DraftKey $k, int $n): mixed => (new PostsModule())->bulkAction('set_category', [$k->id], ['bulk_category_id' => $kategorie]),
        'SEO-Angaben' => static fn (DraftKey $k, int $n): mixed => CMS\Services\SEOService::getInstance()->saveContentMeta('post', $k->id, ['focus_keyphrase' => 'Neu']),
        'SEO-Angaben als CSV' => static fn (DraftKey $k, int $n): mixed => CMS\Services\SEO\PostSeoMetaCsvService::getInstance()->importFromCsv("post_id;slug;meta_title\n{$k->id};" . Fassung::zeile($k)['slug'] . ";Neuer Metatitel\n"),
        'englische Texte' => static fn (DraftKey $k, int $n): mixed => CMS\Services\Content\Translation\EnglishTextWriter::update('post', $k->id, ['title' => 'New']),
        'DE nach EN kopieren' => static fn (DraftKey $k, int $n): mixed => (new PostsModule())->copyGermanToEnglish($k->id, $n),
        'Englische SEO-Angaben' => static fn (DraftKey $k, int $n): mixed => TranslationEditorService::getInstance()->save('post', $k->id, 'en', ['meta' => ['meta_title' => 'New meta']], $n),
        'Revision' => static function (DraftKey $k, int $n) use ($db): mixed {
            CMS\Services\PostRevisionService::getInstance()->captureBaseline($k->id, null, false);
            $db->execute("UPDATE cms_post_revisions SET title = 'Alte Version' WHERE post_id = ?", [$k->id]);

            return (new PostsModule())->restorePostRevision($k->id, (int) $db->get_var('SELECT MAX(id) FROM cms_post_revisions WHERE post_id = ?', [$k->id]), $n);
        },
    ];
    foreach ($aenderungen as $name => $aendere) {
        $key = Stufen::eingereicht('post');
        Stufen::gibFrei($key, 'fach');
        $antwort = $aendere($key, Fassung::als('recht'));
        $sicht = Stufen::zustand($key, 'recht');
        Fassung::gleich([0, ApprovalStages::text('refused_involved')], [count($sicht['stages'][0]['approvals'] ?? [1]), $sicht['refusal'] ?? ''], "{$name}: neu bei Stufe 1, und das Konto ist beteiligt" . (($antwort['success'] ?? true) ? '' : ' – ' . json_encode($antwort, JSON_UNESCAPED_UNICODE)));
        Fassung::gleich('superseded', $db->get_var('SELECT status FROM cms_content_approval_runs WHERE content_id = ? AND content_type = ? ORDER BY id LIMIT 1', [$key->id, 'post']), "{$name}: der alte Durchlauf ist beendet");
    }
    $key = Stufen::eingereicht('post');
    $antwort = $xliff($key, 'en', Fassung::als('admin'));
    Fassung::pruefe(!$antwort['success'] && str_contains($antwort['message'], 'wartet auf eine Freigabe'), 'XLIFF ändert Eingereichtes nicht', $antwort);
});

Fassung::teil('S451-08 Autorwechsel im Durchlauf', static function () use ($formular, $db): void {
    Stufen::richteEin(Stufen::DREI);
    foreach (['post' => PostsModule::class, 'page' => PagesModule::class] as $art => $modul) {
        $key = Fassung::inhalt($art, ['status' => 'draft', 'author_id' => Fassung::als('fach')]);
        $autor = Fassung::als('autor');
        ContentWorkflow::instance()->submit($art, $key->id, $autor);
        $db->execute("UPDATE cms_{$art}s SET author_id = ? WHERE id = ?", [$autor, $key->id]);
        (new $modul())->save($formular($key, ['title' => 'Danach geändert', 'status' => 'pending']), $autor);
        Fassung::gleich(['Danach geändert', false], [Fassung::zeile($key)['title'], Stufen::gibFrei($key, 'fach')['success']], "{$art}: wer beim Einreichen Autor war, gibt auch nach dem Wechsel nicht frei");
        Fassung::pruefe(Stufen::gibFrei($key, 'fachzwei')['success'], "{$art}: andere Konten der Stufe geben weiter frei");
    }
});

Fassung::teil('T451-36 PageManager veröffentlicht nicht', static function () use ($neu): void {
    $seiten = CMS\PageManager::instance();
    Stufen::richteEin(Stufen::DREI);
    foreach (['autor', 'chef', 'admin'] as $konto) {
        $key = $neu('page', ['status' => 'draft']);
        $nutzer = Fassung::als($konto);
        Fassung::gleich([false, 'draft'], [$seiten->updatePage($key->id, ['status' => 'published']), Fassung::zeile($key)['status']], "{$konto}: updatePage() lehnt „published“ ab");
        $id = $seiten->createPage('Aus einem Plugin', Fassung::text('Text'), 'published', $nutzer);
        Fassung::gleich('draft', Fassung::zeile(new DraftKey('page', $id))['status'], "{$konto}: createPage() legt einen Entwurf an");
    }
    Fassung::pruefe($seiten->updatePage($key->id, ['title' => 'Nur der Titel']), 'andere Änderungen am Entwurf gehen weiter');
    Stufen::richteEin([]);
    $id = $seiten->createPage('Ohne Stufen', Fassung::text('Text'), 'published', Fassung::als('chef'));
    Fassung::gleich('published', Fassung::zeile(new DraftKey('page', $id))['status'], 'ohne Stufen legt createPage() veröffentlicht an wie bisher');
    Fassung::gleich([true, 'published'], [$seiten->updatePage($key->id, ['status' => 'published']), Fassung::zeile($key)['status']], 'ohne Stufen veröffentlicht updatePage() wie bisher');
    Stufen::richteEin(Stufen::DREI);
});

Fassung::teil('S451-08 Blockvorlage in Eingereichtem', static function () use ($neu, $db): void {
    $vorlagen = ReusableBlockService::getInstance();
    foreach (['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries'] as $art => $tabelle) {
        foreach (['ändert', 'löscht'] as $weg) {
            $block = $vorlagen->save(0, 'Baustein', Fassung::text('Alter Baustein'), null, 1)['id'];
            $inhalt = (string) json_encode(['blocks' => [['id' => 'vorlage001', 'type' => ReusableBlockService::BLOCK_TYPE, 'data' => ['id' => $block]]]]);
            $key = $neu($art, ['status' => 'draft']);
            $db->execute("UPDATE cms_{$tabelle} SET content = ? WHERE id = ?", [$inhalt, $key->id]);
            $vorlagen->syncUsage($art, $key->id, [$inhalt]);
            ContentWorkflow::instance()->submit(Stufen::typ($key), $key->id, Fassung::als('autor'));
            $nutzer = Fassung::als('fach');
            $antwort = $weg === 'ändert' ? $vorlagen->save($block, 'Baustein', Fassung::text('Neuer Baustein'), null, $nutzer) : $vorlagen->delete($block, true);
            Fassung::gleich([true, false], [$antwort['success'], Stufen::gibFrei($key, 'fach')['success']], "{$art}: wer die Vorlage {$weg}, gibt den Inhalt nicht frei");
            Fassung::pruefe(Stufen::gibFrei($key, 'fachzwei')['success'], "{$art}: andere Konten der Stufe geben weiter frei");
        }
    }
});

Fassung::teil('T451-36 Import überschreibt Eingereichtes', static function () use ($paket): void {
    $autor = Fassung::als('autor');
    foreach (['page' => new ContentRowExchangeProvider('page'), 'post' => new ContentRowExchangeProvider('post'), 'content_entry' => new ContentEntryExchangeProvider()] as $art => $import) {
        foreach (['published', 'pending'] as $status) {
            $key = Stufen::eingereicht($art);
            $nutzer = Fassung::als('fach');
            $import->import($paket($key, ['title' => 'Aus dem Paket', 'status' => $status]), new ImportContext('overwrite', $nutzer, authorMap: [$autor => $autor]));
            $lauf = Stufen::durchlauf($key);
            if ($status === 'published') {
                Fassung::gleich(['draft', null, 'withdrawn'], [Fassung::zeile($key)['status'], $lauf['open_key'], $lauf['status']], "{$art}: als Entwurf übernommen, der Durchlauf ist beendet");
                ContentWorkflow::instance()->submit(Stufen::typ($key), $key->id, Fassung::als('autor'));
            }
            Fassung::gleich(['pending', false], [Fassung::zeile($key)['status'], Stufen::gibFrei($key, 'fach')['success']], "{$art}, {$status} im Paket: das importierende Konto gibt nicht frei");
            Fassung::pruefe(Stufen::gibFrei($key, 'fachzwei')['success'], "{$art}, {$status} im Paket: andere Konten der Stufe geben weiter frei");
        }
    }
});

Stufen::ausgabe();
