<?php
/** Teil von content-drafts-pages, läuft in der Testinstallation: Arbeitsfassungen von Seiten auf der Ebene der Dienste. */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\EditLockService;
use CMS\Services\SEOService;

require dirname(__DIR__) . '/content-drafts/helfer.php';

$_SERVER['REQUEST_METHOD'] = 'POST';
$db = Fassung::db();
$admin = Fassung::als('admin');
$dienst = ContentDraftService::getInstance();
$provider = $dienst->provider('page');
$modul = new PagesModule();
// Beide legen beim ersten Aufruf ihre Tabellen an.
SEOService::getInstance();
\CMS\Services\RedirectService::getInstance();
$tokens = static fn (DraftKey $key, int $nutzer): array => (static fn (array $stand): array => ['draft_version' => $stand['version'], 'draft_read' => $stand['read'], 'draft_controls' => $stand['controls'], 'edit_base_version' => EditLockService::getInstance()->version('page', $key->id), 'edit_session' => bin2hex(random_bytes(8))])((new DraftEditor())->state($key, $nutzer));

Fassung::teil('Veröffentlichen wie direktes Speichern', static function () use ($db, $dienst, $provider, $modul, $admin): void {
    $ablauf = [];
    foreach (['cms_after_page_save', 'cms_content_status_changed'] as $haken) {
        Hooks::addAction($haken, static function (mixed ...$werte) use (&$ablauf, $haken): void {
            $ablauf[] = [$haken, count($werte), is_int($werte[0]) ? 'id' : $werte[0]];
        }, 10, 6);
    }
    Hooks::addFilter('cms_prepare_page_save_payload', static function (array $payload) use (&$ablauf): array {
        ksort($payload);
        $ablauf[] = ['filter', $payload];

        return $payload;
    }, 10, 4);
    $id = 5000;
    $anlegen = static function () use ($db, $id): DraftKey {
        foreach (['cms_pages WHERE id', 'cms_seo_meta WHERE content_type = \'page\' AND content_id', 'cms_page_revisions WHERE page_id', 'cms_content_drafts WHERE entity_type = \'page\' AND entity_id', 'cms_content_edit_locks WHERE content_type = \'page\' AND content_id'] as $wo) {
            $db->execute("DELETE FROM {$wo} = ?", [$id]);
        }
        $db->execute("DELETE FROM cms_redirect_rules WHERE source_path LIKE '%vergleich%' OR target_url LIKE '%vergleich%'");
        SEOService::getInstance()->forgetContentMeta('page', $id);
        Fassung::seite(['id' => $id, 'title' => 'Vergleich', 'title_en' => 'Compare', 'slug' => 'vergleich', 'slug_en' => 'vergleich-en', 'content' => Fassung::text('Alt'), 'content_en' => Fassung::text('Old'), 'page_template' => 'test', 'page_meta_json' => '{"untertitel":"Alt"}', 'custom_fields_json' => '{"v":1,"fields":{"preis":1,"hinweis":"Alt"}}']);

        return new DraftKey('page', $id);
    };
    $eingaben = [
        'title' => 'Vergleich neu', 'slug' => 'vergleich-neu', 'content' => Fassung::text('Neu <b>fett</b>', 'Zweiter Absatz'), 'hide_title' => '0', 'show_title_toc' => '1', 'category_id' => (string) Fassung::kategorie('outlook'), 'featured_image' => '/uploads/neu.png', 'featured_image_temp_path' => '',
        'page_template' => 'test', 'page_meta' => ['untertitel' => 'Neu', 'quelle' => 'https://example.test/', 'tag' => '', 'art' => 'zwei', 'punkte' => ''], 'meta_title' => 'Metatitel neu', 'meta_description' => 'Beschreibung neu', 'focus_keyphrase' => 'Fokus', 'keywords' => 'eins, zwei',
        'canonical_url' => 'https://example.test/kanonisch', 'robots_index' => '0', 'robots_follow' => '1', 'og_title' => 'OG', 'og_description' => 'OG Text', 'og_image' => '/uploads/og.png', 'twitter_title' => 'X', 'twitter_description' => 'X Text', 'twitter_image' => '', 'twitter_card' => 'summary',
        'schema_type' => 'Organization', 'sitemap_priority' => '0.7', 'sitemap_changefreq' => 'monthly', 'hreflang_group' => 'gruppe', SEOService::FORM_COMPLETE_FIELD => '1', 'content_updated_date' => '2025-02-03', 'content_updated_time' => '04:05', 'expires_date' => '2098-01-01', 'expires_time' => '10:00',
        'review_due_date' => '2097-01-01', 'custom_fields_present' => '1', 'custom_fields' => ['preis' => '12,5', 'hinweis' => 'Neu'],
    ];
    $ohne = static fn (?object $zeile, string ...$spalten): array => array_diff_key((array) $zeile, array_flip($spalten));
    $messen = static function (Closure $speichern) use (&$ablauf, $db, $id, $ohne): array {
        $grenze = (int) $db->get_var('SELECT COALESCE(MAX(id), 0) FROM cms_audit_log');
        $ablauf = [];
        $antwort = $speichern();
        SEOService::getInstance()->forgetContentMeta('page', $id);
        $werte = ['antwort' => array_diff_key($antwort, ['edit_version' => 1]), 'ablauf' => $ablauf, 'zeile' => $ohne($db->get_row('SELECT * FROM cms_pages WHERE id = ?', [$id]), 'updated_at'),
            'seo' => $ohne($db->get_row("SELECT * FROM cms_seo_meta WHERE content_type = 'page' AND content_id = ?", [$id]), 'id', 'created_at', 'updated_at'),
            'revisionen' => array_map(static fn (object $zeile): array => $ohne($zeile, 'id', 'created_at'), $db->get_results('SELECT * FROM cms_page_revisions WHERE page_id = ? ORDER BY id', [$id])),
            'weiterleitungen' => array_map(static fn (object $zeile): array => [$zeile->source_path, $zeile->target_url], $db->get_results("SELECT * FROM cms_redirect_rules WHERE source_path LIKE '%vergleich%' ORDER BY source_path")),
            'spiegel' => array_map(static fn (object $zeile): array => [$zeile->locale, $zeile->title, $zeile->slug], $db->get_results("SELECT * FROM cms_content_translations WHERE entity_type = 'page' AND entity_id = ? ORDER BY locale", [$id])),
            'audit' => array_map(static fn (object $zeile): array => [(string) $zeile->action, (string) $zeile->description, (string) $zeile->metadata], $db->get_results("SELECT action, description, metadata FROM cms_audit_log WHERE id > ? AND action NOT LIKE 'content.draft%' ORDER BY id", [$grenze]))];

        return json_decode((string) preg_replace('/20(?:2[6-9]|3\d)-\d\d-\d\d[T ]\d\d:\d\d:\d\d/', '<jetzt>', (string) json_encode($werte, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), true);
    };
    $anlegen();
    $direkt = $messen(static fn (): array => $modul->save($eingaben + ['id' => (string) $id, 'editor_locale' => 'de', 'status' => 'published'], $admin));
    Fassung::pruefe($direkt['antwort']['success'] && $direkt['zeile']['title'] === 'Vergleich neu' && $direkt['zeile']['show_title_toc'] == 1 && str_contains((string) $direkt['zeile']['page_meta_json'], 'example.test') && str_contains((string) $direkt['zeile']['custom_fields_json'], '12.5')
        && $direkt['seo']['schema_type'] === 'Organization' && $direkt['weiterleitungen'] !== [] && $direkt['revisionen'] !== [] && $direkt['ablauf'] !== [], 'Direktes Speichern hat überall Spuren hinterlassen', $direkt);
    $key = $anlegen();
    $gespeichert = $dienst->save($key, $provider->formFields($eingaben), $admin, 'de', Fassung::version($key));
    Fassung::pruefe($gespeichert['success'] && $gespeichert['conflicts'] === [], 'Dieselben Eingaben als Fassung', $gespeichert);
    Fassung::pruefe(Fassung::zeile($key)['title'] === 'Vergleich' && Fassung::zeile($key)['slug'] === 'vergleich' && (int) $db->get_var("SELECT COUNT(*) FROM cms_redirect_rules WHERE source_path LIKE '%vergleich%'") === 0, 'bis dahin bleibt die Seite samt Adresse, wie sie war');
    $ueber = $messen(static fn (): array => $dienst->publish($key, $admin, (string) $gespeichert['version']));
    foreach ($direkt as $bereich => $soll) {
        Fassung::gleich($soll, $ueber[$bereich], 'Gleich: ' . $bereich);
    }
    Fassung::gleich(null, Fassung::fassung($key), 'Fassung nach dem Veröffentlichen weg');
    Fassung::gleich(['draft_published'], array_column(ContentWorkflow::instance()->history('page', $id), 'action'), 'Verlauf nennt die Veröffentlichung');
});

Fassung::teil('Ohne Unterschied', static function () use ($dienst, $provider, $admin): void {
    $key = Fassung::seite(['page_template' => 'test', 'page_meta_json' => '{"untertitel":"Alt","art":"eins"}', 'custom_fields_json' => '{"v":1,"fields":{"hinweis":"Alt"}}']);
    $felder = $provider->currentFields($key);
    $felder['content'] = Fassung::neuGespeichert($felder['content']);
    $felder['page_meta'] = ['art' => 'eins', 'untertitel' => 'Alt', 'quelle' => ''];
    $felder['sitemap_changefreq'] = 'weekly';
    $felder['schema_type'] = 'WebPage';
    $antwort = $dienst->save($key, $felder, $admin, 'de', Fassung::version($key));
    Fassung::pruefe($antwort['success'] && $antwort['code'] === 'draft_unchanged' && Fassung::fassung($key) === null, 'Nur geöffnet und gespeichert: keine Fassung', array_diff_key($antwort, ['fields' => 1]));
});

Fassung::teil('Unbekannte Blöcke und Bereinigung', static function () use ($dienst, $provider, $modul, $admin): void {
    $text = (string) json_encode(['time' => 1, 'blocks' => [['id' => 'fremd00001', 'type' => 'pluginKarte', 'data' => ['ort' => 'Berlin', 'tief' => ['a' => [1, 2]]]], ['id' => 'b000000001', 'type' => 'paragraph', 'data' => ['text' => 'Neu <script>alert(1)</script>']]], 'version' => '2.31.0'], JSON_UNESCAPED_SLASHES);
    $key = Fassung::seite();
    $antwort = $dienst->save($key, ['content' => $text], $admin, 'de', Fassung::version($key));
    Fassung::gleich($text, $dienst->find($key)?->fields['content'], 'Fassung hält unbekannten Block und Kennungen');
    Fassung::pruefe($dienst->publish($key, $admin, $antwort['version'])['success'] && Fassung::zeile($key)['content'] === $text, 'Veröffentlichen auch', Fassung::zeile($key)['content']);
    $direkt = Fassung::seite();
    $modul->save(['id' => (string) $direkt->id, 'editor_locale' => 'de', 'status' => 'published', 'title' => 'Direkt', 'slug' => 'direkt-block', 'content' => $text], $admin);
    Fassung::gleich($text, Fassung::zeile($direkt)['content'], 'und direktes Speichern genauso');
    Fassung::pruefe(!str_contains(\CMS\Services\EditorJsRenderer::getInstance()->render($text), '<script'), 'bereinigt wird die Ausgabe');
});

Fassung::teil('Vorlage, die das Theme nicht kennt', static function () use ($dienst, $provider, $modul, $admin): void {
    $key = Fassung::seite(['page_template' => 'altes-theme', 'page_meta_json' => '{"farbe":"rot"}']);
    $form = $modul->formEditData(['id' => $key->id] + $provider->currentFields($key), 'de', true);
    Fassung::gleich(['altes-theme', ['farbe' => 'rot']], [$form['page']->page_template, json_decode((string) $form['page']->page_meta_json, true)], 'Editor bekommt Vorlage und Felder');
    // Die Auswahl kennt die Vorlage nicht und schickt „default“.
    $antwort = $dienst->save($key, ['title' => 'Anderer Titel'], $admin, 'de', Fassung::version($key));
    Fassung::pruefe($dienst->publish($key, $admin, (string) $antwort['version'])['success'], 'veröffentlicht', $antwort);
    Fassung::gleich(['Anderer Titel', 'altes-theme', '{"farbe":"rot"}'], array_values(array_intersect_key(Fassung::zeile($key), ['title' => 1, 'page_template' => 1, 'page_meta_json' => 1])), 'Vorlage und Zusatzfelder bleiben');
});

Fassung::teil('Eigene Felder für eine andere Rolle', static function () use ($dienst, $provider, $modul, $admin, $db): void {
    $db->execute("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json, settings_json) VALUES (1001, 'Intern', 'intern', '[\"page\"]', '{\"locations\":{\"roles\":[\"admin\"]}}')");
    $db->execute("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1001, 'Gehalt', 'gehalt', 'text')");
    \CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository::getInstance()->forget();
    $key = Fassung::seite(['custom_fields_json' => '{"v":1,"fields":{"hinweis":"Alt","gehalt":"geheim-1"}}']);
    $dienst->save($key, ['custom_fields_present' => '1', 'custom_fields' => ['hinweis' => 'Alt', 'gehalt' => 'geheim-2']], $admin, 'de', Fassung::version($key));
    $redakteur = Fassung::als('redakteur');
    $editor = new DraftEditor();
    $stand = $editor->state($key, $redakteur);
    $sichtbar = json_encode([array_diff_key($stand, ['fields' => 1]), $editor->compare($key, $redakteur)], JSON_UNESCAPED_UNICODE);
    Fassung::pruefe(!str_contains($sichtbar, 'geheim'), 'Vergleich, Rückfragen und Prüfsummen nennen den Wert nicht', $sichtbar);
    $antwort = $dienst->save($key, $provider->formFields(['custom_fields_present' => '1', 'custom_fields' => ['hinweis' => 'Neu', 'gehalt' => 'untergeschoben']]), $redakteur, 'de', $dienst->find($key)->version);
    $dienst->publish($key, $admin, (string) $antwort['version']);
    Fassung::gleich(['gehalt' => 'geheim-2', 'hinweis' => 'Neu'], json_decode((string) Fassung::zeile($key)['custom_fields_json'], true)['fields'] ?? [], 'Der Wert der Fassung bleibt, ein untergeschobener zählt nicht');
    $db->execute('DELETE FROM cms_custom_fields WHERE group_id = 1001');
    $db->execute('DELETE FROM cms_custom_field_groups WHERE id = 1001');
    \CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository::getInstance()->forget();
});

Fassung::teil('Rechtstexte und andere Schreibwege', static function () use ($dienst, $admin, $db): void {
    $seiten = \CMS\PageManager::instance();
    $key = Fassung::seite();
    $dienst->save($key, ['title' => 'Impressum neu'], $admin, 'de', Fassung::version($key));
    $seiten->updatePage($key->id, ['content' => Fassung::text('Geprüfter Rechtstext')]);
    $stand = (new DraftEditor())->state($key, $admin);
    Fassung::pruefe($stand['conflicts'] === [] && str_contains($stand['fields']['content'], 'Geprüfter Rechtstext') && $stand['fields']['title'] === 'Impressum neu', 'Anderes Feld: Der neue Rechtstext steht ohne Rückfrage in der Fassung', $stand['fields']['content']);
    $dienst->discard($key, $admin);
    $antwort = $dienst->save($key, ['content' => Fassung::text('Eigener Text')], $admin, 'de', Fassung::version($key));
    $seiten->updatePage($key->id, ['content' => Fassung::text('Neuer Rechtstext')]);
    $abgelehnt = $dienst->publish($key, $admin, (string) $antwort['version']);
    Fassung::pruefe(!$abgelehnt['success'] && str_contains(Fassung::zeile($key)['content'], 'Neuer Rechtstext'), 'Gleiches Feld: Veröffentlichen fragt nach, der Rechtstext bleibt', array_diff_key($abgelehnt, ['fields' => 1]));
    Fassung::gleich(['content'], array_keys((new DraftEditor())->state($key, $admin)['conflicts']), 'Rückfrage nennt den Inhalt');
});

Fassung::teil('Version laden', static function () use ($dienst, $modul, $admin, $db, $tokens): void {
    $key = Fassung::seite(['page_template' => 'test', 'page_meta_json' => '{"untertitel":"Alt"}', 'custom_fields_json' => '{"v":1,"fields":{"hinweis":"Alt"}}', 'meta_title' => 'Metatitel']);
    $alt = Fassung::zeile($key);
    $modul->save(['id' => (string) $key->id, 'editor_locale' => 'de', 'status' => 'published', 'title' => 'Zweite', 'slug' => 'zweite-fassung', 'content' => Fassung::text('Zweiter Text'), 'page_template' => 'default', 'custom_fields_present' => '1', 'custom_fields' => ['hinweis' => 'Zwei', 'preis' => '2'], 'meta_title' => 'Neuer Metatitel'], $admin);
    $version = (int) $db->get_var('SELECT MAX(id) FROM cms_page_revisions WHERE page_id = ?', [$key->id]);
    $antwort = $modul->loadRevisionIntoDraft($key->id, $version, $admin, $tokens($key, $admin));
    $felder = $dienst->find($key)?->fields ?? [];
    Fassung::pruefe($antwort['success'] && str_contains($antwort['message'], 'Arbeitsfassung'), 'geladen', $antwort);
    Fassung::gleich([$alt['title'], $alt['content'], 'test', ['untertitel' => 'Alt'], 'Alt'], [$felder['title'] ?? '', $felder['content'] ?? '', $felder['page_template'] ?? '', array_filter($felder['page_meta'] ?? []), $felder['custom_fields']['hinweis'] ?? ''], 'Titel, Inhalt, Vorlage und eigene Felder der Version');
    Fassung::gleich(['zweite-fassung', 'Zweite'], [$felder['slug'] ?? '', Fassung::zeile($key)['title']], 'Slug und veröffentlichte Seite bleiben');
    Fassung::pruefe(empty($felder['custom_fields']['preis']), 'Feld, das es damals nicht gab, ist leer', $felder['custom_fields']);
    $fremd = Fassung::seite();
    Fassung::pruefe(!$modul->loadRevisionIntoDraft($fremd->id, $version, $admin, $tokens($fremd, $admin))['success'] && Fassung::fassung($fremd) === null, 'Version einer anderen Seite wird abgelehnt');
    $db->execute("UPDATE cms_page_revisions SET page_template = 'gibt-es-nicht' WHERE id = ?", [$version]);
    $dienst->discard($key, $admin);
    $antwort = $modul->loadRevisionIntoDraft($key->id, $version, $admin, $tokens($key, $admin));
    Fassung::pruefe($antwort['success'] && ($antwort['details'] ?? []) !== [] && $dienst->find($key)->fields['page_template'] === 'default', 'Unbekannte Vorlage: Hinweis, die aktuelle bleibt', $antwort);
});

Fassung::teil('Englische Fassung', static function () use ($dienst, $modul, $admin, $db, $tokens): void {
    $sperre = static fn (DraftKey $key): int => (int) $db->get_var('SELECT COALESCE(MAX(user_id), 0) FROM cms_content_edit_locks WHERE content_type = ? AND content_id = ?', [$key->type, $key->id]);
    $key = Fassung::seite(['title_en' => '', 'content_en' => '', 'slug_en' => null]);
    Fassung::pruefe($modul->copyGermanToEnglish($key->id, $admin)['success'] && Fassung::zeile($key)['title_en'] === Fassung::zeile($key)['title'] && $sperre($key) === 0, 'Ohne Editorfenster kopiert: keine Bearbeitungssperre', $sperre($key));
    $beitrag = Fassung::beitrag(['title_en' => '', 'content_en' => '', 'slug_en' => null, 'excerpt_en' => 'Kept excerpt']);
    Fassung::pruefe((new PostsModule())->copyGermanToEnglish($beitrag->id, $admin, null, true)['success'] && Fassung::zeile($beitrag)['excerpt_en'] === 'Kept excerpt' && $sperre($beitrag) === 0, 'Übersetzung anlegen behält den englischen Auszug und sperrt nicht', Fassung::zeile($beitrag)['excerpt_en']);
    // Mit Fenster: gelesener Stand und Sperre zählen.
    $key = Fassung::seite();
    $fenster = ['id' => (string) $key->id, 'editor_locale' => 'en'] + $tokens($key, $admin);
    $db->execute("UPDATE cms_pages SET title_en = 'Fremder Titel' WHERE id = ?", [$key->id]);
    $antwort = $modul->copyGermanToEnglish($key->id, $admin, $fenster);
    Fassung::pruefe(!$antwort['success'] && Fassung::zeile($key)['title_en'] === 'Fremder Titel', 'Inzwischen geänderte englische Fassung wird nicht überschrieben', $antwort);
    EditLockService::getInstance()->takeOver('page', $key->id, Fassung::als('redakteur'));
    Fassung::als('admin');
    $antwort = $modul->copyGermanToEnglish($key->id, $admin, ['id' => (string) $key->id, 'editor_locale' => 'en'] + $tokens($key, $admin));
    Fassung::pruefe(!$antwort['success'] && Fassung::zeile($key)['title_en'] === 'Fremder Titel', 'Bearbeitet jemand anders die Seite, wird nichts überschrieben', $antwort);
});

Fassung::teil('Rechte', static function () use ($dienst, $modul, $admin): void {
    $key = Fassung::seite();
    $dienst->save($key, ['title' => 'Streng geheim'], $admin);
    $vorher = Fassung::fassung($key);
    $autor = Fassung::als('autor');
    foreach (['Speichern' => $dienst->save($key, ['title' => 'x'], $autor), 'Vergleichen' => $dienst->compare($key, $autor), 'Verwerfen' => $dienst->discard($key, $autor), 'Veröffentlichen' => $dienst->publish($key, $autor, 'x'), 'Version laden' => (new DraftEditor())->replace($key, [], ['title' => 'x'], $autor)] as $name => $antwort) {
        Fassung::pruefe(($antwort['code'] ?? '') === 'draft_forbidden' && !str_contains((string) json_encode($antwort), 'geheim'), $name . ': abgelehnt, ohne etwas zu verraten', $antwort);
    }
    Fassung::gleich([$vorher, null], [Fassung::fassung($key), (new DraftEditor())->state($key, $autor)], 'Fassung unverändert und unsichtbar');
    Fassung::gleich(null, (new DraftEditor())->state(Fassung::seite(['status' => 'draft']), Fassung::als('admin')), 'Entwürfe haben keine Fassung');
});

Fassung::teil('Löschen, Medien und Blockvorlagen', static function () use ($dienst, $modul, $admin, $db): void {
    $key = Fassung::seite();
    $dienst->save($key, ['title' => 'Wird gelöscht'], $admin);
    $modul->trash($key->id);
    Fassung::pruefe(Fassung::fassung($key) !== null, 'Im Papierkorb bleibt die Fassung');
    $geloescht = $modul->deletePermanently($key->id, true);
    Fassung::pruefe(Fassung::zeile($key) === [] && Fassung::fassung($key) === null, 'Endgültiges Löschen nimmt sie mit', $geloescht);
    [$key, $bleibt] = [Fassung::seite(), Fassung::seite()];
    $dienst->save($key, ['title' => 'Verwaist'], $admin);
    $dienst->save($bleibt, ['title' => 'Bleibt'], $admin);
    $db->execute('DELETE FROM cms_pages WHERE id = ?', [$key->id]);
    Hooks::doAction('cms_cron_daily');
    Fassung::pruefe(Fassung::fassung($key) === null && Fassung::fassung($bleibt) !== null, 'Täglicher Lauf entfernt nur verwaiste');

    $bild = Fassung::datei('medien/nur-seite.jpg');
    $key = Fassung::seite();
    $dienst->save($key, ['content' => Fassung::bild('/uploads/' . $bild), 'og_image' => '/uploads/' . $bild], $admin);
    Fassung::gleich([['page', $key->id]], array_values(array_unique(array_map(static fn (array $treffer): array => [$treffer['content_type'], (int) $treffer['content_id']], \CMS\Services\MediaUsageService::getInstance()->buildUsageMap([$bild])[$bild] ?? []), SORT_REGULAR)), 'Bild nur in der Fassung gilt als verwendet');
    \CMS\Services\Media\MediaUsageIndex::getInstance()->reindexContent('page', $key->id);
    Fassung::pruefe((int) $db->get_var("SELECT COUNT(*) FROM cms_media_usage WHERE content_type = 'page' AND content_id = ? AND media_path = ?", [$key->id, $bild]) > 0, 'auch im Verzeichnis der Verwendungen');
    $umschreiber = new \CMS\Services\Media\MediaReferenceRewriter($db);
    $zeilen = $umschreiber->buildIndex();
    $ergebnis = $umschreiber->rewrite($bild, 'medien/nur-seite.webp', $zeilen['rows']['nur-seite.jpg'] ?? []);
    Fassung::pruefe(in_array(['page', $key->id], $ergebnis['changed'], true) && !str_contains(Fassung::fassung($key)['fields_json'], 'nur-seite.jpg') && $dienst->find($key)?->readable === true, 'Umbenennen stellt die Fassung um', $ergebnis);
    $dienst->discard($key, $admin);
    Fassung::pruefe((int) $db->get_var("SELECT COUNT(*) FROM cms_media_usage WHERE content_type = 'page' AND content_id = ? AND media_path LIKE '%nur-seite%'", [$key->id]) === 0, 'Nach dem Verwerfen zählt das Bild nicht mehr');

    $temp = [Fassung::datei('pages/temp/kopf.png', 'a'), Fassung::datei('pages/temp/text.png', 'b')];
    $key = Fassung::seite(['slug' => 'seite-mit-bild']);
    $fassung = $dienst->save($key, ['featured_image' => '/uploads/' . $temp[0], 'featured_image_temp_path' => $temp[0], 'content' => Fassung::bild('/uploads/' . $temp[1])], $admin, 'de', Fassung::version($key));
    Fassung::pruefe($fassung['success'] && is_file(ABSPATH . 'uploads/' . $temp[0]), 'Temporäre Bilder bleiben liegen, solange nichts veröffentlicht ist', $fassung['error'] ?? '');
    $antwort = $dienst->publish($key, $admin, (string) $fassung['version']);
    $zeile = Fassung::zeile($key);
    Fassung::pruefe($antwort['success'] && !str_contains($zeile['featured_image'] . $zeile['content'], '/temp/') && !is_file(ABSPATH . 'uploads/' . $temp[0]), 'Veröffentlichen räumt sie in den Ordner der Seite', [$antwort, $zeile['featured_image'], $zeile['content']]);

    $vorlagen = \CMS\Services\ReusableBlocks\ReusableBlockService::getInstance();
    $vorlage = (int) ($vorlagen->save(0, 'Hinweis', Fassung::text('Vorlagentext'), null, $admin)['id'] ?? 0);
    $dienst->save($key, ['content' => (string) json_encode(['blocks' => [['type' => 'reusableBlock', 'data' => ['id' => $vorlage]]]])], $admin);
    Fassung::pruefe($vorlage > 0 && ($vorlagen->delete($vorlage, false)['needs_confirmation'] ?? false) === true, 'Blockvorlage nur in der Fassung: Löschen fragt nach');
    $dienst->discard($key, $admin);
    Fassung::pruefe($vorlagen->delete($vorlage, false)['success'], 'Nach dem Verwerfen nicht mehr verwendet');
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
