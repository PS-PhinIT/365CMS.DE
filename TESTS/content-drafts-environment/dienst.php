<?php
/** Teil von content-drafts-environment, läuft in der Testinstallation. */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentEntryRevisions;
use CMS\Services\Downloads\DownloadStatsService;
use CMS\Services\Exchange\ContentExchangeService;
use CMS\Services\Links\LinkCheckService;
use CMS\Services\Links\LinkReplacer;
use CMS\Services\SEO\PostSeoMetaCsvService;
use CMS\Services\SiteTimeZone;
use CMS\Services\UserDataEraser;
use CMS\Services\UserDataExporter;

require dirname(__DIR__) . '/content-drafts/helfer.php';
require_once ABSPATH . 'admin/modules/media/MediaModule.php';
require_once ABSPATH . 'admin/modules/legal/LegalSitesModule.php';

$_SERVER['REQUEST_METHOD'] = 'POST';
$db = Fassung::db();
$admin = Fassung::als('admin');
$dienst = ContentDraftService::getInstance();
\CMS\Services\SEOService::getInstance();
\CMS\Services\RedirectService::getInstance();
Fassung::typ(); // vor dem ersten Zugriff auf den Verwendungsindex: Er kennt Einträge nur, wenn es einen Inhaltstyp gibt
$index = \CMS\Services\Media\MediaUsageIndex::getInstance();
for ($schritt = ['state' => [], 'done' => false], $i = 0; !$schritt['done'] && $i < 50; $i++) {
    $schritt = $index->rebuildStep($schritt['state'], 200);
}
$arten = ['post' => 'Beitrag', 'page' => 'Seite', 'content_entry' => 'Eintrag', 'kb_entry' => 'Wissensdatenbank', 'post/fr' => 'Beitrag französisch', 'page/fr' => 'Seite französisch', 'content_entry/fr' => 'Eintrag französisch', 'kb_entry/en' => 'Wissensdatenbank englisch', 'download/fr' => 'Download französisch'];

Fassung::teil('T450-60 Medien, die nur eine Arbeitsfassung zeigt', static function () use ($dienst, $admin, $arten, $db): void {
    $medien = new MediaModule();
    $papierkorb = new \CMS\Services\Trash\MediaTrashProvider();
    foreach ($arten as $art => $name) {
        $bild = Fassung::datei('umfeld/' . strtr($art, '/_', '--') . '.jpg');
        $key = Fassung::inhalt($art);
        $antwort = $dienst->save($key, [str_starts_with($art, 'kb_entry/') ? 'section_content' : 'content' => Fassung::bild('/uploads/' . $bild)], $admin);
        Fassung::pruefe($antwort['success'], $name . ': Fassung angelegt', $antwort['error'] ?? '');
        $umbenennen = $medien->renameItem($bild, 'anders.jpg');
        Fassung::pruefe(empty($umbenennen['success']) && str_contains($umbenennen['error'], 'Wird in 1 Inhalt(en) verwendet') && is_file(ABSPATH . 'uploads/' . $bild), $name . ': Umbenennen lehnt ab', $umbenennen);
        // Löschen legt in den Papierkorb und lässt sich zurücknehmen; erst das endgültige Löschen fragt nach.
        $medien->deleteItem($bild);
        $nummer = (int) $db->get_var('SELECT MAX(id) FROM cms_trash_media');
        $frage = $papierkorb->deletePermanently($nummer, $admin);
        Fassung::pruefe(!$frage->ok && $papierkorb->deletionWarnings($nummer) !== [], $name . ': Endgültig löschen warnt', $papierkorb->deletionWarnings($nummer));
        $dienst->discard($key, $admin);
        Fassung::pruefe($papierkorb->deletionWarnings($nummer) === [] && $papierkorb->deletePermanently($nummer, $admin)->ok, $name . ': nach dem Verwerfen ohne Rückfrage', $papierkorb->deletionWarnings($nummer));
    }
});

Fassung::teil('T450-61 Vorlage nur in einer Arbeitsfassung', static function () use ($dienst, $admin, $arten): void {
    $vorlagen = \CMS\Services\ReusableBlocks\ReusableBlockService::getInstance();
    // Die Wissensdatenbank führt keine Vorlagen im Verwendungsnachweis, Downloads seit 4.5.1 (A45-0-Z3-01).
    foreach (array_intersect_key($arten, array_flip(['post', 'page', 'content_entry', 'post/fr', 'page/fr', 'content_entry/fr', 'download/fr'])) as $art => $name) {
        $vorlage = (int) ($vorlagen->save(0, 'Vorlage ' . $name, Fassung::text('Vorlagentext'), null, $admin)['id'] ?? 0);
        $key = Fassung::inhalt($art);
        $dienst->save($key, ['content' => (string) json_encode(['blocks' => [['type' => 'reusableBlock', 'data' => ['id' => $vorlage]]]])], $admin);
        $frage = $vorlagen->delete($vorlage, false);
        Fassung::pruefe(!empty($frage['needs_confirmation']) && in_array($key->id, array_map(intval(...), array_column($frage['usages'], 'id')), true), $name . ': Löschen fragt nach und nennt den Inhalt', $frage);
        $dienst->discard($key, $admin);
        Fassung::pruefe($vorlagen->delete($vorlage, false)['success'], $name . ': nach dem Verwerfen ohne Rückfrage');
    }
});

Fassung::teil('T450-62 Papierkorb', static function () use ($dienst, $admin): void {
    foreach (['post' => new PostsModule(), 'page' => new PagesModule()] as $art => $modul) {
        $key = Fassung::inhalt($art);
        $sprache = Fassung::uebersetzung($art, 'fr', [], $key->id);
        $dienst->save($key, ['title' => 'Wartet'], $admin);
        $dienst->save($sprache, ['title' => 'Attend'], $admin);
        $modul->bulkAction('trash', [$key->id]);
        $dabei = Fassung::zeile($key)['status'] === 'trash' && Fassung::fassung($key) !== null && Fassung::fassung($sprache) !== null;
        \CMS\Hooks::doAction('cms_cron_daily');
        Fassung::pruefe($dabei && Fassung::fassung($key) !== null, $art . ': Im Papierkorb bleiben die Fassungen, auch nach dem täglichen Lauf');
        $zurueck = $modul->bulkAction('restore', [$key->id]);
        Fassung::pruefe(!empty($zurueck['success']) && $dienst->find($key)?->fields['title'] === 'Wartet' && $dienst->find($sprache)?->fields['title'] === 'Attend', $art . ': Wiederherstellen behält sie', $zurueck);
        $modul->trash($key->id);
        $weg = $modul->bulkAction('delete_permanently', [$key->id], ['confirmed' => '1', 'trash_confirmed' => '1']);
        if (Fassung::zeile($key) !== []) {
            $weg = $modul->deletePermanently($key->id, true);
        }
        Fassung::pruefe(Fassung::zeile($key) === [] && Fassung::fassung($key) === null && Fassung::fassung($sprache) === null, $art . ': Endgültig löschen nimmt alle mit', $weg);
    }
});

Fassung::teil('T450-23 Wechsel der Zeitzone der Website', static function () use ($dienst, $admin, $db): void {
    $zone = date_default_timezone_get();
    $wechsel = static function (string $neu) use ($db): void {
        (new ReflectionMethod(SiteTimeZone::class, 'convertStored'))->invoke(null, $db, $neu);
        date_default_timezone_set($neu);
    };
    try {
        $wechsel('Europe/Berlin');
        $key = Fassung::beitrag(['expires_at' => '2097-01-01 08:00:00']);
        $dienst->save($key, ['expires_date' => '2097-07-01', 'expires_time' => '12:30', 'review_due_date' => '2097-06-01'], $admin, 'de', Fassung::version($key));
        $wechsel('America/New_York');
        Fassung::gleich('2097-01-01 02:00:00', Fassung::zeile($key)['expires_at'], 'Zeile umgerechnet');
        $verglichen = $dienst->compare($key, $admin);
        Fassung::pruefe($verglichen['success'] && ($verglichen['conflicts'] ?? []) === [], 'Kein Widerspruch durch den Wechsel', $verglichen['conflicts'] ?? $verglichen);
        $antwort = $dienst->publish($key, $admin, (string) $dienst->find($key)?->version);
        Fassung::pruefe($antwort['success'] && Fassung::zeile($key)['expires_at'] === '2097-07-01 06:30:00', 'Veröffentlicht zum selben Zeitpunkt', [$antwort['error'] ?? '', Fassung::zeile($key)['expires_at']]);
    } finally {
        $wechsel($zone);
    }
});

Fassung::teil('T450-24 Temporäre Bilder', static function () use ($dienst): void {
    $autor = Fassung::als('mitglied');
    $datei = Fassung::datei('articles/temp/umfeld-fremd.png', 'a');
    $key = Fassung::beitrag(['author_id' => $autor]);
    foreach ([$datei, 'articles/temp/../temp/umfeld-fremd.png'] as $pfad) {
        $antwort = $dienst->save($key, ['content' => Fassung::bild('/uploads/' . $pfad)], $autor);
        Fassung::pruefe(!$antwort['success'] && Fassung::fassung($key) === null, 'Ohne Uploadrecht abgelehnt: ' . $pfad, $antwort);
    }
    Fassung::als('admin');
});

Fassung::teil('Links ersetzen', static function () use ($dienst, $admin, $db): void {
    $link = static fn (string $adresse, string $rest = ''): string => Fassung::text('Siehe <a href="' . $adresse . '#teil">hier</a>' . $rest);
    $beide = Fassung::beitrag(['content' => $link('/umzug'), 'content_en' => $link('/umzug')]);
    $nur = Fassung::seite();
    $eintrag = Fassung::eintrag();
    $sprache = Fassung::uebersetzung('post');
    $papierkorb = Fassung::beitrag();
    $dienst->save($beide, ['content' => $link('/umzug', ' neu')], $admin);
    foreach ([[$nur, 'content_en'], [$eintrag, 'content'], [$sprache, 'content'], [$papierkorb, 'content']] as [$key, $feld]) {
        $antwort = $dienst->save($key, [$feld => $link('/umzug')], $admin, str_ends_with($feld, '_en') ? 'en' : 'de');
        Fassung::pruefe($antwort['success'], 'Fassung angelegt', $antwort);
    }
    (new PostsModule())->trash($papierkorb->id);
    LinkCheckService::getInstance()->indexSource('post', $beide->id, true);
    $ziel = (int) $db->get_var("SELECT id FROM cms_link_targets WHERE url = '/umzug'");
    $ersetzer = new LinkReplacer(LinkCheckService::getInstance());
    $vorschau = $ersetzer->preview($ziel, '/neu-da');
    $zeilen = array_map(static fn (array $zeile): array => [$zeile['label'], $zeile['locale'], $zeile['count']], $vorschau['rows']);
    sort($zeilen);
    Fassung::pruefe($vorschau['total'] === 7 && in_array(['Seite (Arbeitsfassung)', 'en', 1], $zeilen, true) && in_array(['Beitrag (Arbeitsfassung)', 'fr', 1], $zeilen, true) && in_array(['Beitrag (Arbeitsfassung)', 'de', 1], $zeilen, true), 'Vorschau nennt die Arbeitsfassungen mit Sprache', $zeilen);
    $version = $dienst->find($nur)->version;
    $beteiligt = static fn (DraftKey $key): array => array_map(intval(...), (array) json_decode((string) $db->get_var('SELECT editors_json FROM cms_content_drafts WHERE entity_type = ? AND entity_id = ? AND locale = ?', [$key->type, $key->id, $key->locale]), true));
    $bernd = Fassung::als('bernd');
    $antwort = $ersetzer->apply($ziel, '/neu-da', $bernd);
    Fassung::als('admin');
    foreach ([$beide, $nur, $eintrag, $sprache] as $key) {
        Fassung::gleich([$admin, $bernd], $beteiligt($key), $key->type . '/' . $key->locale . ': Wer den vorgeschlagenen Text ändert, zählt als beteiligt');
    }
    Fassung::gleich([$admin], $beteiligt($papierkorb), 'Papierkorb: nicht beteiligt');
    Fassung::pruefe($antwort['success'] && str_contains($antwort['message'], 'Auch in 4 Arbeitsfassungen ersetzt.'), 'Meldung nennt sie', $antwort);
    foreach ([[$beide, 'content'], [$nur, 'content_en'], [$eintrag, 'content'], [$sprache, 'content']] as [$key, $feld]) {
        $text = $dienst->find($key)->fields[$feld];
        Fassung::pruefe(str_contains($text, '/neu-da#teil') && !str_contains($text, '/umzug'), $key->type . '/' . $key->locale . ': neue Adresse in der Fassung, Anker bleibt', $text);
    }
    Fassung::pruefe($dienst->find($nur)->version !== $version, 'Ein offener Editor erkennt die Änderung');
    Fassung::pruefe(str_contains($dienst->find($papierkorb)->fields['content'], '/umzug'), 'Papierkorb bleibt unberührt');
    $audit = json_decode((string) $db->get_var("SELECT metadata FROM cms_audit_log WHERE action = 'seo.links.replaced' ORDER BY id DESC LIMIT 1"), true);
    Fassung::gleich([1, 4], [$audit['contents'] ?? null, $audit['drafts'] ?? null], 'Audit zählt Inhalte und Fassungen');
    $verglichen = $dienst->compare($beide, $admin);
    Fassung::gleich([], $verglichen['conflicts'] ?? null, 'Kein Widerspruch zwischen Fassung und ersetztem Inhalt');
    $antwort = $dienst->publish($beide, $admin, $verglichen['version']);
    Fassung::pruefe($antwort['success'] && !str_contains(Fassung::zeile($beide)['content'] . Fassung::zeile($beide)['content_en'], '/umzug'), 'Veröffentlichen bringt den alten Link nicht zurück', $antwort['error'] ?? '');
    Fassung::pruefe(empty($ersetzer->apply($ziel, '/noch-neuer', $admin)['success']), 'Danach nichts mehr zu ersetzen');

    // Eine Fassung, die den Text gar nicht ändert: Wer Links ersetzt, arbeitet an ihr nicht mit.
    $titel = Fassung::beitrag(['content' => $link('/zweiter-umzug')]);
    $dienst->save($titel, ['title' => 'Nur der Titel'], $admin);
    LinkCheckService::getInstance()->indexSource('post', $titel->id, true);
    $antwort = $ersetzer->apply((int) $db->get_var("SELECT id FROM cms_link_targets WHERE url = '/zweiter-umzug'"), '/angekommen', $bernd);
    Fassung::pruefe($antwort['success'] && !str_contains(Fassung::zeile($titel)['content'], '/zweiter-umzug'), 'Link im Inhalt ersetzt', $antwort);
    Fassung::gleich([$admin], $beteiligt($titel), 'Text wie veröffentlicht: nicht beteiligt');
});

Fassung::teil('Mitgliedereditor', static function () use ($dienst, $db): void {
    $mitglied = Fassung::als('mitglied');
    $eingabe = static fn (DraftKey $key): array => ['id' => $key->id, 'title' => 'Vom Mitglied', 'slug' => Fassung::zeile($key)['slug'], 'excerpt' => 'Kurz', 'content' => Fassung::text('Text des Mitglieds'), 'category_id' => 0, 'featured_image' => '', 'tags' => '', 'status' => 'draft', 'meta_title' => 'Vom Mitglied', 'meta_description' => 'Kurz'];
    $aenderung = ['author_display_name' => 'Redaktion', 'meta_title' => 'Eigener Suchtitel', 'og_title' => 'Eigener OG', 'content_updated_date' => '2025-03-04', 'content_updated_time' => '05:06'];
    $meta = ['meta_title' => '', 'meta_description' => ''];
    $key = Fassung::beitrag(['author_id' => $mitglied] + $meta);
    $admin = Fassung::als('admin');
    $antwort = $dienst->save($key, $aenderung, $admin);
    $db->execute("UPDATE cms_posts SET status = 'draft' WHERE id = ?", [$key->id]);
    Fassung::pruefe($antwort['success'] && $dienst->find($key) !== null, 'Zurückgezogener Beitrag mit Arbeitsfassung', $antwort);
    Fassung::als('mitglied');
    $antwort = (new PostsModule())->saveMemberDraft($eingabe($key), $mitglied);
    $zeile = Fassung::zeile($key);
    Fassung::pruefe(!empty($antwort['success']) && (int) ($antwort['id'] ?? 0) === $key->id, 'Mitglied speichert', $antwort);
    Fassung::gleich(['Vom Mitglied', 'Redaktion', 'Eigener Suchtitel', '2025-03-04 05:06:00', 'Eigener OG'], [$zeile['title'], $zeile['author_display_name'], $zeile['meta_title'], $zeile['content_updated_at'], $db->get_var("SELECT og_title FROM cms_seo_meta WHERE content_type = 'post' AND content_id = ?", [$key->id])], 'Ergänzte Angaben kommen aus der Arbeitsfassung');

    $key = Fassung::beitrag(['status' => 'draft', 'author_id' => $mitglied, 'author_display_name' => 'Aus der Zeile', 'published_at' => null] + $meta);
    (new PostsModule())->saveMemberDraft($eingabe($key), $mitglied);
    Fassung::gleich(['Aus der Zeile', 'Vom Mitglied'], [Fassung::zeile($key)['author_display_name'], Fassung::zeile($key)['meta_title']], 'Ohne Fassung wie bisher');

    $key = Fassung::beitrag(['author_id' => $mitglied, 'author_display_name' => 'Aus der Zeile']);
    Fassung::als('admin');
    $dienst->save($key, $aenderung, $admin);
    Fassung::als('mitglied');
    (new PostsModule())->saveMemberDraft($eingabe($key), $mitglied);
    Fassung::gleich('Aus der Zeile', Fassung::zeile($key)['author_display_name'], 'Zurückgehaltenes eines öffentlichen Beitrags bleibt in der Fassung');
    Fassung::gleich('Redaktion', $dienst->find($key)->fields['author_display_name'], 'und geht dort nicht verloren');
    Fassung::als('admin');
});

Fassung::teil('T450-52 Rechtstextseite neu erzeugen', static function () use ($dienst, $admin, $db): void {
    $modul = new LegalSitesModule();
    $erst = $modul->createOrUpdatePage('imprint', $admin, true);
    $key = new DraftKey('page', (int) ($erst['page_id'] ?? 0));
    Fassung::pruefe(!empty($erst['success']) && $key->id > 0 && !str_contains(implode(' ', $erst['details']), 'Arbeitsfassung'), 'Seite angelegt, ohne Hinweis', $erst);
    $dienst->save($key, ['content' => Fassung::text('Eigene Fassung'), 'excerpt' => 'Eigener Auszug'], $admin, 'de', Fassung::version($key));
    $db->execute("INSERT INTO cms_settings (option_name, option_value) VALUES ('legal_imprint', ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", [Fassung::text('Neues Impressum')]);
    \CMS\Services\OptionStore::getInstance()->flush();
    foreach (['einzeln' => static fn (): array => (new LegalSitesModule())->createOrUpdatePage('imprint', $admin, true), 'alle' => static fn (): array => (new LegalSitesModule())->createOrUpdateAllPages($admin, true)] as $weg => $lauf) {
        $antwort = $lauf();
        Fassung::pruefe(!empty($antwort['success']) && str_contains(implode(' ', $antwort['details']), 'Dazu gibt es eine Arbeitsfassung.'), $weg . ': Meldung nennt die wartende Fassung', $antwort);
    }
    Fassung::pruefe(str_contains(Fassung::zeile($key)['content'], 'Neues Impressum'), 'Seite neu erzeugt');
    Fassung::pruefe(str_contains($dienst->find($key)->fields['content'], 'Eigene Fassung'), 'Arbeitsfassung bleibt');
    $antwort = $dienst->publish($key, $admin, (string) $dienst->find($key)->version);
    Fassung::pruefe(!$antwort['success'] && in_array('content', $antwort['conflicts'] ?? [], true) && str_contains(Fassung::zeile($key)['content'], 'Neues Impressum'), 'Veröffentlichen fragt nach, statt den neuen Text zu überschreiben', $antwort);
    Fassung::pruefe((int) $db->get_var("SELECT COUNT(*) FROM cms_audit_log WHERE action LIKE 'legal.page.%'") > 0, 'Audit');
});

Fassung::teil('T450-63 Export und Import', static function () use ($dienst, $admin): void {
    $key = Fassung::beitrag(['slug' => 'austausch-mit-fassung']);
    $sprache = Fassung::uebersetzung('post', 'fr', [], $key->id);
    $dienst->save($key, ['title' => 'Geheimer neuer Titel'], $admin);
    $dienst->save($sprache, ['title' => 'Titre secret'], $admin);
    $austausch = new ContentExchangeService();
    $austausch->setCapabilityChecker(static fn (): bool => true);
    $job = $austausch->startExport(['post'], \CMS\Services\ContentTypes\ExchangeFilter::fromArray([]), $admin)['job'];
    $datei = '';
    for ($i = 0; $i < 200 && $datei === ''; $i++) {
        $austausch->stepExport((int) $job['id']);
        $job = \CMS\Services\BatchJobService::getInstance()->find((int) $job['id']);
        $datei = (string) ($job['state']['file'] ?? '');
    }
    $alle = (int) Fassung::db()->get_var("SELECT COUNT(*) FROM cms_content_drafts d JOIN cms_posts p ON p.id = d.entity_id WHERE d.entity_type = 'post' AND p.status <> 'trash'");
    $bericht = (string) json_encode($job, JSON_UNESCAPED_UNICODE);
    Fassung::pruefe($alle >= 2 && str_contains($bericht, 'Arbeitsfassungen') && str_contains($bericht, (string) $alle), 'Bericht des Exports nennt die Zahl der Fassungen', $bericht);
    $pfad = (string) $austausch->exportFile($datei);
    $zip = new ZipArchive();
    $zip->open($pfad);
    $inhalt = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $inhalt .= $zip->getFromIndex($i);
    }
    $zip->close();
    Fassung::pruefe(str_contains($inhalt, 'austausch-mit-fassung') && !str_contains($inhalt, 'Geheimer neuer Titel') && !str_contains($inhalt, 'Titre secret'), 'Das Paket enthält keine Fassung');

    $einlesen = static function (string $token) use ($austausch, $admin): array {
        $id = (int) $austausch->startImport($token, ['strategy' => 'overwrite'], $admin)['job']['id'];
        for ($i = 0; $i < 200; $i++) {
            $austausch->stepImport($id);
            $job = \CMS\Services\BatchJobService::getInstance()->find($id);
            if (!in_array($job['status'], ['pending', 'running'], true)) {
                break;
            }
        }

        return $job;
    };
    $token = (string) $austausch->stageArchive($pfad)['token'];
    $job = $einlesen($token);
    $vorher = Fassung::fassung($key);
    Fassung::pruefe($job['status'] === 'done' && str_contains((string) json_encode($job, JSON_UNESCAPED_UNICODE), 'Dazu gibt es eine Arbeitsfassung.'), 'Bericht des Imports nennt Inhalte mit wartender Fassung', $job);
    Fassung::pruefe($dienst->find($key)?->fields['title'] === 'Geheimer neuer Titel' && $dienst->find($sprache)?->fields['title'] === 'Titre secret' && $vorher !== null, 'Beide Fassungen bleiben');

    $zip->open($pfad);
    $daten = json_decode((string) $zip->getFromName('manifest.json'), true);
    $zip->addFromString('manifest.json', (string) json_encode(['schema_version' => 'v999'] + $daten));
    $zip->close();
    $antwort = $austausch->stageArchive($pfad);
    Fassung::pruefe(empty($antwort['success']) && str_contains((string) json_encode($antwort, JSON_UNESCAPED_UNICODE), trim(explode('%', (string) __('exchange.error.schema'))[0])), 'T450-65 Paket mit neuerer Schemaversion wird abgelehnt', $antwort);
});

Fassung::teil('T450-64 XLIFF ohne Freigaberecht', static function () use ($dienst): void {
    $schreiber = [
        'post' => static fn (int $id, array $texte, int $nutzer): array => (new PostsModule())->saveEnglishTexts($id, $texte, $nutzer),
        'page' => static fn (int $id, array $texte, int $nutzer): array => (new PagesModule())->saveEnglishTexts($id, $texte, $nutzer),
    ];
    foreach (['post' => 'en', 'page' => 'en', 'post/fr' => 'fr', 'page/fr' => 'fr'] as $art => $sprache) {
        $autor = Fassung::als('autor');
        $key = Fassung::inhalt($art);
        $dienstXliff = new \CMS\Services\Content\Translation\XliffExchangeService();
        $export = $dienstXliff->export([[$key->type, $key->id]], $sprache);
        $xml = (string) preg_replace('#<target[^>]*>.*?</target>#s', '', $export['xml']);
        $xml = (string) preg_replace('#<source[^>]*>(.*?)</source>#s', '$0<target>Neu $1</target>', $xml);
        $vorher = Fassung::zeile($key);
        $antwort = $dienstXliff->import($xml, true, $schreiber, $autor);
        Fassung::pruefe($antwort['saved'] === 0 && str_contains(implode(' ', $antwort['messages']), 'Freigaberecht') && Fassung::zeile($key) === $vorher && Fassung::fassung($key) === null, $art . ': öffentliche Fassung ersetzen braucht das Freigaberecht', $antwort);
        $antwort = $dienstXliff->import($xml, false, $schreiber, $autor);
        $feld = $sprache === 'en' ? 'title_en' : 'title';
        Fassung::pruefe($antwort['saved'] === 1 && $antwort['drafts'] === 1 && Fassung::zeile($key) === $vorher, $art . ': ohne die Wahl in die Arbeitsfassung, öffentlich unverändert', $antwort);
        Fassung::pruefe(str_starts_with((string) ($dienst->find($key)->fields[$feld] ?? ''), 'Neu ') && $dienst->find($key)->source === 'import' && $dienst->find($key)->updatedBy === $autor, $art . ': Text, Quelle und Konto der Fassung');
        // Eine Korrekturdatei zu einer eingereichten Fassung: Ohne Freigaberecht ist die Einreichung damit zurückgezogen, und der Bericht sagt es.
        $eingereicht = $dienst->submit($key, $autor, $dienst->find($key)->version);
        Fassung::pruefe($eingereicht['success'], $art . ': eingereicht', $eingereicht);
        $antwort = $dienstXliff->import(str_replace('Neu ', 'Korrigiert ', $xml), false, $schreiber, $autor);
        $review = static fn (): string => $dienst->find($key)->status;
        Fassung::pruefe($antwort['saved'] === 1 && $review() === 'draft' && str_contains(implode(' ', $antwort['messages']), 'Einreichung ist damit zurückgezogen'), $art . ': Bericht nennt die zurückgezogene Einreichung', $antwort);
        if ($sprache !== 'en') {
            $antwort = $dienst->publish($key, $autor, $dienst->find($key)->version);
            Fassung::pruefe(empty($antwort['success']) && Fassung::zeile($key) === $vorher, $art . ': die Sprachfassung veröffentlicht das Konto nicht', $antwort);
        }
    }
    // Wer den Inhalt nicht bearbeiten darf, legt über eine Datei auch keine Arbeitsfassung an.
    $antwort = (new \CMS\Services\Content\Translation\XliffExchangeService())->import(str_replace('Neu ', 'Fremd ', $xml), false, $schreiber, Fassung::als('mitglied'));
    Fassung::pruefe($antwort['saved'] === 0 && !str_starts_with((string) $dienst->find($key)->fields['title'], 'Fremd '), 'Ohne Bearbeitungsrecht bleibt alles', $antwort);
    Fassung::als('admin');
});

Fassung::teil('T450-63 SEO-Angaben als CSV', static function () use ($dienst, $admin): void {
    $key = Fassung::beitrag(['slug' => 'csv-mit-fassung']);
    $dienst->save($key, ['title' => 'Bleibt in der Fassung', 'meta_title' => 'Meta der Fassung'], $admin);
    $antwort = (PostSeoMetaCsvService::getInstance())->importFromCsv("post_id;slug;meta_title\n{$key->id};csv-mit-fassung;Meta aus CSV\n");
    Fassung::pruefe($antwort['success'] && str_contains(implode(' ', $antwort['details']), 'gibt es eine Arbeitsfassung'), 'Bericht nennt die Fassung', $antwort);
    Fassung::gleich(['Meta der Fassung', 'Bleibt in der Fassung'], [$dienst->find($key)->fields['meta_title'], $dienst->find($key)->fields['title']], 'Fassung bleibt');
});

Fassung::teil('T450-63 Pakete der Wissensdatenbank', static function () use ($dienst, $admin): void {
    $key = Fassung::begriff(['title' => 'Paketbegriff', 'keyword' => 'Paketbegriff', 'slug' => 'paketbegriff']);
    $dienst->save($key, ['title' => 'Eigener Name'], $admin);
    $paket = [['title' => 'Paketbegriff', 'keyword' => 'Paketbegriff', 'slug' => 'paketbegriff', 'content' => '<p>Aus dem Paket</p>'], ['title' => 'Paket neu', 'keyword' => 'Paketneu', 'slug' => 'paket-neu', 'content' => '<p>Neu</p>']];
    $antwort = \CMS\Services\Knowledgebase\Repository\EntryRepository::instance()->importPresetEntries($paket, 'test');
    Fassung::pruefe($antwort['updated'] === 1 && $antwort['created'] === 1 && $antwort['drafts'] === 1, 'Import zählt überschriebene Einträge mit Arbeitsfassung', $antwort);
    Fassung::gleich('Eigener Name', $dienst->find($key)?->fields['title'], 'Fassung bleibt');
});

Fassung::teil('Zähler und Versionen', static function () use ($dienst, $admin, $db): void {
    $key = Fassung::beitrag();
    $fassung = $dienst->save($key, ['title' => 'Gezählt'], $admin, 'de', Fassung::version($key));
    $db->execute('UPDATE cms_posts SET views = views + 5, updated_at = updated_at WHERE id = ?', [$key->id]);
    $antwort = $dienst->publish($key, $admin, (string) $fassung['version']);
    Fassung::pruefe($antwort['success'], 'Aufrufe eines Beitrags sind kein Widerspruch', $antwort);
    $key = Fassung::inhalt('download/fr');
    $db->execute("UPDATE cms_downloads_items SET updated_at = '2024-05-06 07:08:09' WHERE id = ?", [$key->id]);
    $fassung = $dienst->save($key, ['title' => 'Compté'], $admin, 'de', Fassung::version($key));
    DownloadStatsService::getInstance()->recordHit($key->id, 0, null, 'besucher', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Firefox/140.0', false);
    Fassung::gleich(['1', '2024-05-06 07:08:09'], array_map(strval(...), array_values((array) $db->get_row('SELECT download_count, updated_at FROM cms_downloads_items WHERE id = ?', [$key->id]))), 'Ein Abruf zählt, ohne das Änderungsdatum zu verschieben');
    Fassung::pruefe($dienst->publish($key, $admin, (string) $fassung['version'])['success'], 'und ist kein Widerspruch');

    $eintrag = ['title' => 'Neu', 'id' => 4242, 'status' => 'published'];
    $kaputt = new ContentEntryRevisions($db);
    // Die Datenbank meldet beim Eintragen der Version einen Deadlock.
    $db->getPdo()->exec("CREATE TRIGGER cms_deadlock BEFORE INSERT ON cms_content_entry_revisions FOR EACH ROW SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Deadlock im Test'");
    try {
        Fassung::gleich(false, $kaputt->record($eintrag, 'manual', $admin), 'Fehler beim Verlauf außerhalb einer Transaktion: nur gemeldet');
        $db->getPdo()->beginTransaction();
        $geworfen = '';
        try {
            $kaputt->record($eintrag, 'manual', $admin);
        } catch (Throwable $e) {
            $geworfen = $e->getMessage();
        }
        $db->getPdo()->rollBack();
        Fassung::pruefe(str_contains($geworfen, 'Deadlock im Test'), 'In einer Transaktion bricht er das Speichern ab', $geworfen);
    } finally {
        $db->getPdo()->exec('DROP TRIGGER cms_deadlock');
    }
});

Fassung::teil('Neue Domain in den Einstellungen', static function () use ($dienst, $admin, $db): void {
    require_once ABSPATH . 'admin/modules/settings/SettingsModule.php';
    $mitLink = static fn (string $text): string => Fassung::text($text . ' <a href="https://alt.example/seite">Link</a>');
    $beitrag = Fassung::beitrag(['content' => $mitLink('Alt')]);
    $dienst->save($beitrag, ['content' => $mitLink('Neu')], $admin);
    $nurEntwurf = Fassung::beitrag();
    $dienst->save($nurEntwurf, ['content' => $mitLink('Link erst in der Fassung')], $admin);
    $fr = Fassung::inhalt('post/fr', ['content' => $mitLink('Ancien')]);
    $begriff = Fassung::begriff(['content_details' => $mitLink('Details')]);
    $download = Fassung::inhalt('download/fr');
    $db->execute('UPDATE cms_downloads_items SET description = ? WHERE id = ?', [$mitLink('Datei'), $download->id]);
    $unbeteiligt = Fassung::beitrag();
    $dienst->save($unbeteiligt, ['title' => 'Ohne Link'], $admin);
    $davor = Fassung::fassung($unbeteiligt);

    $antwort = (new SettingsModule())->runSiteUrlMigration(['site_url' => 'https://neu.example', 'migrate_from_site_url' => 'https://alt.example']);
    Fassung::pruefe($antwort['success'], 'Nachmigration läuft', $antwort);
    $adresse = static fn (string $text): string => str_contains($text, 'alt.example') ? 'alt' : (str_contains($text, 'neu.example') ? 'neu' : 'keine');
    Fassung::gleich(['neu', 'neu', 'neu', 'neu'], array_map($adresse, [
        (string) Fassung::zeile($beitrag)['content'], (string) $db->get_var("SELECT content_json FROM cms_content_translations WHERE entity_type = 'post' AND entity_id = ?", [$fr->id]),
        (string) Fassung::zeile($begriff)['content_details'], (string) $db->get_var('SELECT description FROM cms_downloads_items WHERE id = ?', [$download->id]),
    ]), 'Beitrag, Sprachfassung, Wissensdatenbank und Download zeigen auf die neue Domain');
    foreach (['Text auch in der Fassung geändert' => $beitrag, 'Link nur in der Fassung' => $nurEntwurf] as $fall => $key) {
        $vergleich = $dienst->compare($key, $admin);
        Fassung::gleich([], $vergleich['conflicts'] ?? null, $fall . ': kein Widerspruch zur veröffentlichten Fassung');
        Fassung::pruefe($dienst->publish($key, $admin, $vergleich['version'])['success'] && $adresse((string) Fassung::zeile($key)['content']) === 'neu', $fall . ': auch nach dem Veröffentlichen die neue Domain');
    }
    Fassung::gleich($davor, Fassung::fassung($unbeteiligt), 'eine Fassung ohne alte Adresse bleibt unberührt');
});

Fassung::teil('Sprachfassung offen, Inhalt fehlt', static function () use ($dienst, $admin, $db): void {
    foreach (['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries', 'kb_entry' => 'kb_entries'] as $art => $tabelle) {
        $key = Fassung::inhalt($art . '/fr');
        $sichern = static fn (): string => (string) ($dienst->save($key, ['title' => 'Nouveau'], $admin)['error'] ?? '');
        $db->execute("UPDATE cms_{$tabelle} SET trashed_at = NOW()" . ($art !== 'kb_entry' ? ", previous_status = status, status = 'trash'" : '') . ' WHERE id = ?', [$key->id]);
        Fassung::gleich(ContentDraftService::text('in_trash'), $sichern(), $art . ' im Papierkorb: Die Meldung nennt das Wiederherstellen');
        $db->execute("DELETE FROM cms_{$tabelle} WHERE id = ?", [$key->id]);
        Fassung::gleich(ContentDraftService::text('content_missing'), $sichern(), $art . ' endgültig gelöscht: Den Inhalt gibt es nicht mehr');
    }
    $key = Fassung::inhalt('post/fr');
    TranslationRepository::getInstance()->delete('post', $key->id, 'fr');
    Fassung::gleich(ContentDraftService::text('translation_missing'), $dienst->save($key, ['title' => 'Nouveau'], $admin)['error'] ?? '', 'nur die Sprachfassung gelöscht: wie bisher');
});

Fassung::teil('Vorschau-Links gehen mit der Sprachfassung', static function () use ($dienst, $admin, $db): void {
    foreach (['post' => 'post', 'page' => 'page', 'content_entry' => 'notiz'] as $art => $typ) {
        $key = Fassung::inhalt($art . '/fr');
        $dienst->save($key, ['title' => 'Entwurf'], $admin);
        $workflow = ContentWorkflow::instance();
        $workflow->createPreviewLink($typ, $key->id, $admin, true, 'fr');
        $dienst->save(new DraftKey($art, $key->id), ['title' => 'Deutscher Entwurf'], $admin);
        $workflow->createPreviewLink($typ, $key->id, $admin, true, '');
        Fassung::gleich([1, 1], [count($workflow->activePreviewLinks($typ, $key->id, 'fr')), count($workflow->activePreviewLinks($typ, $key->id, ''))], $art . ': je ein Link für beide Fassungen');
        TranslationRepository::getInstance()->delete($art, $key->id, 'fr');
        Fassung::gleich([0, 1], [count($workflow->activePreviewLinks($typ, $key->id, 'fr')), count($workflow->activePreviewLinks($typ, $key->id, ''))], $art . ': Link der gelöschten Sprache weg, der andere bleibt');
    }
});

Fassung::teil('Zähler wartender Änderungen ohne Obergrenze', static function () use ($admin, $db): void {
    $workflow = ContentWorkflow::instance();
    $zahlen = static function (int $konto = 0) use ($workflow): array {
        $workflow->forgetPending();

        return array_map(static fn (string $typ): int => $workflow->pendingCount($konto, static fn (): bool => true, $typ), ['post', 'page', 'notiz']);
    };
    $davor = $zahlen();
    $davorAdmin = $zahlen($admin);
    $fremd = (int) $db->get_var("SELECT id FROM cms_users WHERE username = 'mitglied'");
    $einreichen = static function (DraftKey $key, string $datum, int $von, string $beteiligt) use ($db): void {
        $db->execute("INSERT INTO cms_content_drafts (site_id, entity_type, entity_id, locale, format, title, fields_json, base_json, base_version, version, status, source, editors_json, created_by, updated_by, submitted_by, submitted_at, created_at, updated_at)
            VALUES (1, ?, ?, '', 1, 'Warten', '{\"title\":\"neu\"}', '{\"title\":\"alt\"}', 'x', ?, 'pending', 'human', ?, ?, ?, ?, ?, NOW(), NOW())", [$key->type, $key->id, 'v' . $key->type . $key->id, $beteiligt, $von, $von, $von, $datum]);
    };
    $db->getPdo()->beginTransaction();
    $db->execute("INSERT INTO cms_pages (title, slug, content, status, author_id, created_at, updated_at) SELECT CONCAT('Masse ', a.n + b.n * 10 + c.n * 100), CONCAT('masse-', a.n + b.n * 10 + c.n * 100), '', 'published', ?, NOW(), NOW()
        FROM (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a
        CROSS JOIN (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) b
        CROSS JOIN (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9 UNION SELECT 10) c", [$fremd]);
    foreach ($db->get_col("SELECT id FROM cms_pages WHERE slug LIKE 'masse-%'") as $id) {
        $einreichen(new DraftKey('page', (int) $id), '2024-01-01 00:00:00', $fremd, '[]');
    }
    $db->getPdo()->commit();
    $einreichen(Fassung::beitrag(['author_id' => $fremd]), '2026-01-01 00:00:00', $fremd, '[]');
    $einreichen(Fassung::beitrag(['author_id' => $fremd]), '2026-01-01 00:00:00', $fremd, "[{$fremd},{$admin}]");
    $einreichen(Fassung::beitrag(['author_id' => $admin]), '2026-01-01 00:00:00', $fremd, '[]');
    $einreichen(Fassung::beitrag(['author_id' => $fremd]), '2026-01-01 00:00:00', $admin, '[]');
    $einreichen(Fassung::beitrag(['author_id' => $fremd]), '2026-01-01 00:00:00', $fremd, "[{$admin}0]");
    $einreichen(Fassung::eintrag(['author_id' => $fremd]), '2026-01-01 00:00:00', $fremd, '[]');
    Fassung::gleich([$davor[0] + 5, $davor[1] + 1100, $davor[2] + 1], $zahlen(), 'mehr als 1000 ältere Einreichungen verdrängen die übrigen nicht');
    Fassung::gleich([$davorAdmin[0] + 2, $davorAdmin[1] + 1100, $davorAdmin[2] + 1], $zahlen($admin), 'für ein prüfendes Konto nur, woran es weder als Autor noch beim Bearbeiten oder Einreichen beteiligt war');
    $db->execute("DELETE FROM cms_content_drafts WHERE title = 'Warten'");
    $db->execute("DELETE FROM cms_pages WHERE slug LIKE 'masse-%'");
    $workflow->forgetPending();
});

Fassung::teil('Automatisches Speichern liest nicht mehrfach', static function () use ($admin, $db): void {
    // Läuft jede Minute je offenem Fenster. Vor der Korrektur waren es 69 und 50.
    $frage = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value;
    foreach (['post' => 50, 'page' => 40] as $art => $hoechstens) {
        $key = Fassung::inhalt($art);
        $editor = new DraftEditor();
        $stand = $editor->state($key, $admin);
        $formular = ['id' => (string) $key->id, 'editor_locale' => 'de', 'draft_version' => $stand['version'], 'draft_read' => $stand['read'], 'draft_controls' => $stand['controls'], 'title' => 'Automatisch'] + ContentDraftService::getInstance()->providerFor($key)->currentFields($key);
        $davor = $frage();
        $antwort = $editor->autosave($key, $formular, $admin);
        $abfragen = $frage() - $davor - 1;
        Fassung::pruefe($antwort['success'] && ($antwort['draft']['changes'] ?? []) !== [] && Fassung::fassung($key) !== null, $art . ': gesichert, mit Liste der Änderungen', $antwort);
        Fassung::pruefe($abfragen <= $hoechstens, "{$art}: höchstens {$hoechstens} Abfragen", $abfragen);
    }
});

Fassung::teil('Datenauskunft und Kontolöschung', static function () use ($dienst, $admin, $db): void {
    $konto = Fassung::als('redakteur');
    $key = Fassung::inhalt('download/fr');
    $db->execute("UPDATE cms_downloads_items SET created_by = ?, updated_by = ?, trashed_by = ?, updated_at = '2024-05-06 07:08:09' WHERE id = ?", [$konto, $konto, $konto, $key->id]);
    $db->execute("INSERT INTO cms_downloads_versions (download_id, version, file_name, created_by) VALUES (?, '1.0', 'eigene.zip', ?)", [$key->id, $konto]);
    Fassung::als('admin');
    $dienst->save($key, ['title' => 'Bleibt'], $admin);
    $db->execute('UPDATE cms_content_drafts SET updated_by = ?, editors_json = ? WHERE entity_type = ? AND entity_id = ?', [$konto, "[{$konto}]", $key->type, $key->id]);
    $auskunft = UserDataExporter::collect($db->getPdo(), 'cms_', $konto);
    Fassung::pruefe(in_array($key->id, array_map(intval(...), array_column($auskunft['downloads'] ?? [], 'id')), true) && in_array('eigene.zip', array_column($auskunft['download_versions'] ?? [], 'file_name'), true) && count($auskunft['content_drafts'] ?? []) >= 1, 'Auskunft nennt Downloads, Versionen und Fassungen', $auskunft['downloads'] ?? null);
    Fassung::pruefe(!str_contains((string) json_encode($auskunft['content_drafts']), 'Bleibt'), 'ohne den Text der Fassung');
    UserDataEraser::erase($db->getPdo(), 'cms_', $konto);
    Fassung::gleich([null, null, null, '2024-05-06 07:08:09'], array_values((array) $db->get_row('SELECT created_by, updated_by, trashed_by, updated_at FROM cms_downloads_items WHERE id = ?', [$key->id])), 'Download ohne Kontonummern, Änderungsdatum bleibt');
    Fassung::gleich(null, $db->get_var("SELECT created_by FROM cms_downloads_versions WHERE file_name = 'eigene.zip'"), 'Version ohne Kontonummer');
    Fassung::pruefe($dienst->find($key)?->fields['title'] === 'Bleibt' && !in_array($konto, $dienst->find($key)->editors, true), 'Die Fassung bleibt, das Konto steht nicht mehr darin');
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
