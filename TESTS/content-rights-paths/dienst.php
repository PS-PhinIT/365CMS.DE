<?php
/** Teil von content-rights-paths, läuft im Prozess der Testinstallation. */

declare(strict_types=1);

use CMS\Services\AdminMenu\CommandSearchService;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Approval\ApprovalInbox;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Notes\ContentNoteAccess;
use CMS\Services\Content\Notes\ContentNoteService;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Translation\XliffDocument;
use CMS\Services\Content\Translation\XliffExchangeService;
use CMS\Services\DashboardService;
use CMS\Services\EditorialCalendarService;
use CMS\Services\Exchange\ContentExchangeService;
use CMS\Services\ContentTypes\ExchangeFilter;
use CMS\Services\Links\LinkReplacer;
use CMS\Services\Links\LinkCheckService;
use CMS\Services\SEO\PostSeoMetaCsvService;
use CMS\Services\TranslationStatusService;
use CMS\Services\Trash\TrashService;

require __DIR__ . '/helfer.php';
require_once ABSPATH . 'admin/modules/trash/TrashModule.php';
require_once ABSPATH . 'admin/modules/seo/SeoSuiteModule.php';
require_once ABSPATH . 'admin/modules/reusable-blocks/ReusableBlocksModule.php';

$db = Fassung::db();
new PostsModule();
(new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, 70000);

Fassung::teil('T461-23 Sammelaktion: nur der eigene Bereich, der Rest gezählt', static function (): void {
    Wege::regeln();
    Wege::als('admin');
    $eigene = Wege::beitraege('news', 5);
    $fremde = Wege::beitraege('technik', 15, ['title' => 'Geheimer Titel']);
    $auswahl = array_map(static fn (DraftKey $key): int => $key->id, [...$fremde, ...$eigene]);
    Wege::als('nina');
    $antwort = (new PostsModule())->bulkAction('draft', $auswahl);
    $entwurf = static fn (array $keys): int => count(array_filter($keys, static fn (DraftKey $key): bool => Wege::spalte($key, 'status') === 'draft'));
    Fassung::gleich([5, 0], [$entwurf($eigene), $entwurf($fremde)], 'fünf geändert, kein fremder');
    Fassung::pruefe(str_contains(Wege::text($antwort), '15 Inhalte übersprungen') && !str_contains(Wege::text($antwort), 'Geheimer'), 'Meldung nennt die Zahl, keinen Titel', $antwort);
    $antwort = (new PostsModule())->bulkAction('draft', [$fremde[0]->id, 9999999]);
    Fassung::pruefe(empty($antwort['success']) && str_contains(Wege::text($antwort), '2 Inhalte übersprungen'), 'fremde und fehlende Nummer zählen gleich', $antwort);
    Fassung::gleich('published', Wege::spalte($fremde[0], 'status'), 'bleibt veröffentlicht');

    $antwort = (new PostsModule())->bulkAction('set_category', [$eigene[0]->id], ['bulk_category_id' => (string) Fassung::kategorie('technik')]);
    Fassung::gleich((string) Fassung::kategorie('news'), (string) Wege::spalte($eigene[0], 'category_id'), 'kein Verschieben in eine fremde Kategorie');
    Fassung::pruefe(empty($antwort['success']), 'abgelehnt', $antwort);

    $seiten = [Fassung::seite(['category_id' => Fassung::kategorie('news')]), Fassung::seite(['category_id' => Fassung::kategorie('technik'), 'title' => 'Geheime Seite'])];
    $antwort = (new PagesModule())->bulkAction('draft', [$seiten[0]->id, $seiten[1]->id]);
    Fassung::gleich(['draft', 'published'], [Wege::spalte($seiten[0], 'status', 'pages'), Wege::spalte($seiten[1], 'status', 'pages')], 'Seiten ebenso');
    Fassung::pruefe(str_contains(Wege::text($antwort), '1 Inhalt übersprungen') && !str_contains(Wege::text($antwort), 'Geheime'), 'auch dort gezählt', $antwort);

    Wege::als('rita');
    Fassung::pruefe(!empty((new PostsModule())->bulkAction('draft', [$fremde[1]->id])['success']) && Wege::spalte($fremde[1], 'status') === 'draft', 'Rolle ohne Regel ändert wie bisher alles');
    Wege::leereInhalte();
});

Fassung::teil('T461-23 Ohne „veröffentlichen“ nimmt keine Sammelaktion etwas von der Website', static function (): void {
    Wege::regeln(['actions' => 'view,edit']);
    Wege::als('admin');
    [$offen, $entwurf] = [Wege::beitraege('news', 1)[0], Wege::beitraege('news', 1, ['status' => 'pending'])[0]];
    Wege::als('nina');
    (new PostsModule())->bulkAction('draft', [$offen->id, $entwurf->id]);
    Fassung::gleich(['published', 'draft'], [Wege::spalte($offen, 'status'), Wege::spalte($entwurf, 'status')], 'veröffentlicht bleibt, in Prüfung wird Entwurf');
    (new PostsModule())->bulkAction('trash', [$offen->id, $entwurf->id]);
    Fassung::gleich(['published', 'draft'], [Wege::spalte($offen, 'status'), Wege::spalte($entwurf, 'status')], 'ohne „in den Papierkorb“ nichts verschoben');
    Wege::leereInhalte();
});

Fassung::teil('T461-24 Papierkorb leeren', static function () use ($db): void {
    Wege::regeln();
    Wege::als('admin');
    $muell = ['status' => 'trash', 'trashed_at' => '2026-12-01 10:00:00', 'previous_status' => 'draft'];
    [$eigene, $fremde] = [Wege::beitraege('news', 3, $muell), Wege::beitraege('technik', 2, $muell + ['title' => 'Geheimer Müll'])];
    Wege::als('nina');
    $anbieter = TrashService::getInstance()->provider('post');
    Fassung::gleich([3, 3], [$anbieter->countTrashed(), count($anbieter->listTrashed(0, 50))], 'Zahl und Liste: nur der eigene Bereich');
    Fassung::gleich(3, (int) ((new PostsModule())->getListData()['counts']['trash'] ?? -1), 'derselbe Zähler über der Beitragsliste');
    $antwort = (new TrashModule())->handlePost(['action' => 'empty', 'type' => 'post', 'confirmed' => '1']);
    Fassung::gleich([0, 2], [(int) $db->get_var('SELECT COUNT(*) FROM cms_posts WHERE category_id = ?', [Fassung::kategorie('news')]), (int) $db->get_var('SELECT COUNT(*) FROM cms_posts WHERE category_id = ?', [Fassung::kategorie('technik')])], 'nur Eigenes gelöscht');
    Fassung::pruefe(!str_contains(Wege::text($antwort), 'Geheim'), 'kein fremder Titel', $antwort);
    $einzeln = (new TrashModule())->handlePost(['action' => 'delete_permanently', 'type' => 'post', 'id' => (string) $fremde[0]->id, 'confirmed' => '1']);
    Fassung::pruefe(empty($einzeln['success']) && !str_contains(Wege::text($einzeln), 'Geheim') && Wege::spalte($fremde[0], 'id') !== null, 'einzelner fremder Beitrag: nicht gefunden', $einzeln);

    Wege::regeln(['actions' => 'view,edit,trash']);
    Wege::als('admin');
    $mit = Wege::beitraege('news', 1, $muell)[0];
    Wege::als('nina');
    (new TrashModule())->handlePost(['action' => 'empty', 'type' => 'post', 'confirmed' => '1']);
    Fassung::pruefe(Wege::spalte($mit, 'id') !== null, 'ohne „endgültig löschen“ bleibt alles');
    Wege::leereInhalte();
});

Fassung::teil('T461-25 Wiederherstellen', static function (): void {
    Wege::regeln();
    Wege::als('admin');
    $muell = ['status' => 'trash', 'trashed_at' => '2026-12-01 10:00:00', 'previous_status' => 'published'];
    [$eigener, $fremder] = [Wege::beitraege('news', 1, $muell)[0], Wege::beitraege('technik', 1, $muell + ['title' => 'Geheim'])[0]];
    Wege::als('nina');
    $antwort = (new TrashModule())->handlePost(['action' => 'restore', 'type' => 'post', 'id' => (string) $fremder->id]);
    Fassung::pruefe(empty($antwort['success']) && !str_contains(Wege::text($antwort), 'Geheim'), 'fremde Kategorie: abgelehnt, kein Titel', $antwort);
    Fassung::gleich('trash', Wege::spalte($fremder, 'status'), 'bleibt im Papierkorb');
    Fassung::pruefe(empty((new PostsModule())->restore($fremder->id)['success']) && Wege::spalte($fremder, 'status') === 'trash', 'auch über die Beitragsliste');
    (new PostsModule())->restore($eigener->id);
    Fassung::gleich('published', Wege::spalte($eigener, 'status'), 'eigener Beitrag wie vorher');

    Wege::regeln(['actions' => 'view,edit,trash']);
    Wege::als('admin');
    $ohne = Wege::beitraege('news', 1, $muell)[0];
    Wege::als('nina');
    $antwort = (new PostsModule())->restore($ohne->id);
    Fassung::gleich('draft', Wege::spalte($ohne, 'status'), 'ohne „veröffentlichen“ als Entwurf');
    Fassung::pruefe(str_contains(Wege::text($antwort), 'Entwurf'), 'und die Meldung sagt es', $antwort);
    Wege::leereInhalte();
});

Fassung::teil('T461-26 Kalender', static function (): void {
    Wege::regeln();
    Wege::als('admin');
    $termin = ['status' => 'published', 'published_at' => date('Y-m-d', time() + 3 * 86400) . ' 10:00:00'];
    [$eigener, $fremder] = [Wege::beitraege('news', 1, $termin)[0], Wege::beitraege('technik', 1, ['title' => 'Geheimer Termin'] + $termin)[0]];
    $userId = Wege::als('nina');
    $kalender = EditorialCalendarService::getInstance();
    $ereignisse = $kalender->getEvents(date('Y-m-d'), date('Y-m-d', time() + 10 * 86400), EditorialCalendarService::normalizeFilters([], []));
    Fassung::pruefe(str_contains(Wege::text($ereignisse), 'News-Beitrag') && !str_contains(Wege::text($ereignisse), 'Geheim'), 'Liste nur mit eigenem Bereich', $ereignisse);
    $ziel = date('Y-m-d', time() + 5 * 86400);
    $fremd = $kalender->move('post', $fremder->id, $ziel, false);
    Fassung::gleich($kalender->move('post', 9999999, $ziel, false), $fremd, 'fremder Beitrag: dieselbe Antwort wie eine fehlende Nummer');
    Fassung::gleich($termin['published_at'], (string) Wege::spalte($fremder, 'published_at'), 'Termin unverändert');
    Fassung::gleich(200, $kalender->move('post', $eigener->id, $ziel, false)['status'], 'eigener Beitrag lässt sich verschieben');
    Fassung::pruefe(!str_contains(Wege::text($kalender->getUpcoming($userId, true)), 'Geheim'), 'Widget „Demnächst“ ebenso');

    Wege::regeln(['actions' => 'view,edit']);
    Wege::als('nina');
    $kalender = EditorialCalendarService::getInstance();
    Fassung::gleich(403, $kalender->move('post', $eigener->id, date('Y-m-d', time() + 6 * 86400), false)['status'], 'geplant ohne „veröffentlichen“: sichtbar, aber fest');
    Fassung::gleich([false], array_values(array_unique(array_column($kalender->getEvents(date('Y-m-d'), date('Y-m-d', time() + 10 * 86400), EditorialCalendarService::normalizeFilters([], []))['events'] ?? [], 'movable'))), 'und ohne Griff zum Ziehen');
    Wege::leereInhalte();
});

Fassung::teil('T461-27 Liste, Zähler, Palette, Dashboard, Übersetzungen: dieselbe Menge', static function () use ($db): void {
    Wege::regeln();
    Wege::als('admin');
    Wege::beitraege('news', 4, ['title' => 'Messwort News', 'title_en' => '']);
    Wege::beitraege('technik', 3, ['title' => 'Messwort Technik', 'title_en' => '']);
    Wege::beitraege('news', 2, ['title' => 'Messwort Entwurf', 'status' => 'draft']);
    foreach (['nina' => [6, 4, 2], 'rita' => [9, 7, 2], 'admin' => [9, 7, 2]] as $konto => [$alle, $offen, $entwuerfe]) {
        Wege::als($konto);
        $liste = (new PostsModule())->getListData();
        $status = $liste['counts'] ?? [];
        $zahlen = DashboardService::getInstance()->getPostStats();
        $zeilen = count($liste['posts'] ?? []);
        Fassung::gleich([$alle, $offen, $entwuerfe], [$zeilen, (int) ($status['published'] ?? -1), (int) ($status['drafts'] ?? $status['draft'] ?? -1)], $konto . ': Liste und Zähler darüber');
        Fassung::gleich([$alle, $offen, $entwuerfe], [(int) $zahlen['total'], (int) $zahlen['published'], (int) $zahlen['drafts']], $konto . ': Dashboard');
        $uebersicht = TranslationStatusService::getInstance()->matrix(['types' => ['post'], 'type' => 'post'], 1, 50);
        Fassung::gleich([$alle, $alle], [$uebersicht['total'], count($uebersicht['items'])], $konto . ': Übersicht der Übersetzungen');
        $treffer = implode('|', array_map(Wege::text(...), (new CommandSearchService())->search('Messwort Technik')));
        Fassung::gleich($konto !== 'nina', str_contains($treffer, 'Messwort Technik'), $konto . ': Befehlspalette');
    }
    Wege::als('nina');
    $fremd = (int) $db->get_var("SELECT MIN(id) FROM cms_posts WHERE title = 'Messwort Technik'");
    Fassung::gleich([], (new CommandSearchService())->recent('post:' . $fremd), '„Zuletzt genutzt“ ohne fremden Titel');
    Fassung::gleich([], (new CommandSearchService())->search('#' . $fremd), 'auch nicht über die Nummer');
    Wege::leereInhalte();
});

Fassung::teil('T461-27 Zähler für Freigaben', static function (): void {
    Wege::regeln();
    foreach (['news', 'news', 'technik'] as $bereich) {
        Stufen::eingereicht('post', 'rita', ['category_id' => Fassung::kategorie($bereich), 'title' => 'Wartet ' . $bereich]);
    }
    foreach (['news', 'technik'] as $bereich) {
        Stufen::fassung(Fassung::beitrag(['category_id' => Fassung::kategorie($bereich), 'title' => 'Online ' . $bereich]), ['title' => 'Geändert ' . $bereich], 'rita');
    }
    foreach (['nina' => 3, 'tina' => 2, 'rudi' => 5] as $konto => $soll) {
        $id = Wege::als($konto);
        $eingang = (new ApprovalInbox())->toReview($id);
        Wege::frisch();
        $zaehler = (new ApprovalInbox())->counts($id);
        Fassung::gleich([$soll, $soll], [$eingang['total'], count($eingang['items'] ?? $eingang['rows'] ?? [])], $konto . ': Eingang');
        Fassung::pruefe(in_array($soll, array_map(intval(...), array_filter($zaehler, is_numeric(...))), true), $konto . ': Zähler nennt dieselbe Zahl', $zaehler);
        Fassung::pruefe($konto !== 'nina' || !str_contains(mb_strtolower(Wege::text($eingang)), 'technik'), $konto . ': kein fremder Titel');
    }
    Wege::leereInhalte();
});

Fassung::teil('T461-29 Freigabe außerhalb des Bereichs', static function () use ($db): void {
    Wege::regeln();
    $db->execute('DELETE FROM cms_notifications');
    $key = Stufen::eingereicht('post', 'rita', ['category_id' => Fassung::kategorie('technik'), 'title' => 'Wartet auf Technik']);
    $empfaenger = static fn (): array => array_map(strval(...), $db->get_col("SELECT DISTINCT u.username FROM cms_notifications n INNER JOIN cms_users u ON u.id = n.user_id WHERE u.username IN ('nina', 'nils', 'tina', 'rudi') ORDER BY u.username") ?: []);
    Fassung::gleich(['rudi', 'tina'], $empfaenger(), 'Mitteilung nur an Konten, die entscheiden dürfen');
    foreach (['approve', 'returnToAuthor'] as $schritt) {
        $id = Wege::als('nina');
        $antwort = ContentWorkflow::instance()->{$schritt}('post', $key->id, $id, 'nein');
        Fassung::pruefe(empty($antwort['success']) && !str_contains(Wege::text($antwort), 'Wartet auf'), "{$schritt} abgelehnt", $antwort);
    }
    Fassung::gleich('pending', Wege::spalte($key, 'status'), 'wartet weiter');

    $fertig = Stufen::richteEin([['name' => 'Fach', 'roles' => ['nachrichten', 'technikteam'], 'min_approvals' => 1]], 'post');
    Fassung::pruefe(!empty($fertig['success']), 'Stufe eingerichtet');
    $zweiter = Stufen::eingereicht('post', 'rita', ['category_id' => Fassung::kategorie('technik'), 'title' => 'Mit Stufe']);
    $id = Wege::als('nina');
    Fassung::pruefe(!str_contains(Wege::text((new ApprovalInbox())->toReview($id)), 'Mit Stufe'), 'Stufe der eigenen Rolle, fremder Bereich: nicht im Eingang');
    Fassung::pruefe(empty(Stufen::gibFrei($zweiter, 'nina')['success']) && Wege::spalte($zweiter, 'status') === 'pending', 'Entscheidung abgelehnt');
    $id = Wege::als('tina');
    Fassung::pruefe(str_contains(Wege::text((new ApprovalInbox())->toReview($id)), 'Mit Stufe'), 'im eigenen Bereich im Eingang');
    Fassung::pruefe(!empty(Stufen::gibFrei($zweiter, 'tina')['success']), 'und entscheidbar');
    Wege::als('admin');
    Stufen::richteEin([], 'post');
    Wege::leereInhalte();
});

Fassung::teil('T461-30 Regel wird zwischen Planung und Ausführung enger', static function () use ($db): void {
    Bereich::leeren();
    Wege::als('admin');
    $beitraege = [Wege::beitraege('news', 1, ['status' => 'draft', 'published_at' => null])[0], Wege::beitraege('technik', 1, ['status' => 'draft', 'published_at' => null, 'title' => 'Technik im Paket'])[0]];
    Wege::als('nina');
    $paket = Pakete::paket($beitraege, 'publish', 'Abendpaket');
    Pakete::faellig($paket, 'nina');
    Wege::regeln();
    Pakete::cron();
    Fassung::gleich(['draft', 'draft'], array_map(static fn (DraftKey $key): mixed => Wege::spalte($key, 'status'), $beitraege), 'nichts veröffentlicht, auch nicht der erlaubte Teil');
    $fehler = (string) $db->get_var('SELECT last_error FROM cms_content_releases WHERE id = ?', [$paket]);
    Fassung::pruefe(Pakete::status($paket) !== 'published' && $fehler !== '', 'Paket hält an, Grund genannt', [Pakete::status($paket), $fehler]);

    Wege::als('admin');
    $gemischt = Pakete::paket([Wege::beitraege('technik', 1, ['status' => 'draft', 'title' => 'Geheimes Vorhaben'])[0]], 'publish', 'Fremdes');
    Wege::als('nina');
    Fassung::pruefe(!str_contains(Wege::text(Pakete::dienst()->items($gemischt)), 'Geheimes') && !str_contains(Wege::text(Pakete::dienst()->check($gemischt, CMS\Services\ContentEditPermission::currentUserId())), 'Geheimes'), 'fremdes Paket ohne Titel aus anderen Bereichen');
    Fassung::pruefe(empty(Pakete::dienst()->publish($gemischt, CMS\Services\ContentEditPermission::currentUserId())['success']), 'und nicht zu veröffentlichen');
    $antwort = Pakete::dienst()->add($gemischt, [['type' => 'post', 'id' => $beitraege[1]->id, 'locale' => '']], 'publish', CMS\Services\ContentEditPermission::currentUserId());
    Fassung::pruefe(!str_contains(Wege::text($antwort), 'Technik im Paket'), 'Aufnehmen nennt den fremden Titel nicht', $antwort);
    Wege::leereInhalte();
});

Fassung::teil('T461-31 Vorschau eines fremden Entwurfs', static function () use ($db): void {
    Wege::regeln();
    Wege::als('admin');
    $fremd = Wege::beitraege('technik', 1, ['status' => 'draft'])[0];
    $id = Wege::als('nina');
    Fassung::pruefe(!str_contains(Wege::text((new DraftEditor())->preview($fremd, 'de', $id)), '/preview/'), 'kein Link aus dem Editor');
    Fassung::pruefe(!str_contains(Wege::text((new PostsModule())->workflowAction('preview_link', $fremd->id, '')), 'token'), 'kein Link zum Weitergeben');
    Fassung::gleich(0, (int) $db->get_var('SELECT COUNT(*) FROM cms_content_preview_links'), 'keiner gespeichert');
    Wege::leereInhalte();
});

Fassung::teil('T461-33, T461-53 Notizen', static function () use ($db): void {
    Wege::regeln();
    $admin = Wege::als('admin');
    $fremd = Wege::beitraege('technik', 1)[0];
    $zugang = new ContentNoteAccess($db);
    $notizen = new ContentNoteService();
    $nummer = static fn (string $name): int => (int) $db->get_var('SELECT id FROM cms_users WHERE username = ?', [$name]);
    $inhalt = $zugang->content('post', $fremd->id, 'de');
    Fassung::gleich(['rita', 'tina'], array_values(array_intersect(['nina', 'nils', 'rita', 'tina'], array_map(static fn (array $konto): string => (string) $db->get_var('SELECT username FROM cms_users WHERE id = ?', [$konto['id']]), $zugang->readers([$nummer('nina'), $nummer('nils'), $nummer('rita'), $nummer('tina')], $inhalt)))), 'nur Konten mit Zugriff');
    $db->execute('DELETE FROM cms_notifications');
    $notizen->create($inhalt, ['body' => 'Bitte ansehen', 'mentions' => [$nummer('nina'), $nummer('tina')]], $admin);
    Fassung::gleich(0, (int) $db->get_var('SELECT COUNT(*) FROM cms_notifications WHERE user_id = ?', [$nummer('nina')]), 'keine Zustellung ohne Zugriff');
    $id = Wege::als('nina');
    Fassung::gleich(0, $notizen->mentionsFor($id)['total'], 'nicht unter „Erwähnungen“');
    Fassung::gleich(false, $zugang->canOpen('nachrichten', $id, 'post', 'de', $inhalt['author_id'], $inhalt['subject']), 'nicht „alle oder eigene“, sondern der Bereich');
    Wege::leereInhalte();
});

Fassung::teil('W13 Übersetzungen: Sprache und Feldgruppen', static function (): void {
    Wege::regeln(['locales_json' => '["fr"]']);
    Wege::als('admin');
    [$eigener, $fremder] = [Wege::beitraege('news', 1)[0], Wege::beitraege('technik', 1)[0]];
    $dienst = TranslationEditorService::getInstance();
    $id = Wege::als('nina');
    $eingabe = ['title' => 'Titre', 'slug' => '', 'excerpt' => 'Court', 'content' => Fassung::text('Texte'), 'status' => 'draft', 'meta' => ['meta_title' => 'Meta']];
    Fassung::gleich([true, false, false], array_map(static fn (array $fall): bool => TranslationEditorService::canEdit('post', $fall[0]->id, locale: $fall[1]), [[$eigener, 'fr'], [$eigener, 'it'], [$fremder, 'fr']]), 'nur die erlaubte Sprache im eigenen Bereich');
    Fassung::pruefe(!empty(($antwort = $dienst->save('post', $eigener->id, 'fr', $eingabe, $id))['success']), 'Französisch gespeichert', $antwort);
    Fassung::pruefe(empty($dienst->save('post', $eigener->id, 'it', $eingabe, $id)['success']) && TranslationRepository::getInstance()->find('post', $eigener->id, 'it') === null, 'Italienisch nicht');
    Fassung::pruefe(empty($dienst->save('post', $fremder->id, 'fr', $eingabe, $id)['success']) && TranslationRepository::getInstance()->find('post', $fremder->id, 'fr') === null, 'fremder Beitrag nicht');
    Fassung::pruefe((new TranslationsModule())->editContext('post', $fremder->id, 'fr') === null && (new TranslationsModule())->editContext('post', $eigener->id, 'fr') !== null, 'Bearbeitung öffnet nur im Bereich');

    Wege::regeln(['fields_json' => '["title","text"]']);
    $id = Wege::als('nina');
    $antwort = $dienst->save('post', $eigener->id, 'fr', ['title' => 'Nouveau', 'excerpt' => 'Autre', 'meta' => ['meta_title' => 'Autre meta']] + $eingabe, $id);
    $zeile = TranslationRepository::getInstance()->find('post', $eigener->id, 'fr');
    Fassung::gleich(['Nouveau', 'Court', 'Meta'], [$zeile['title'], $zeile['excerpt'], $zeile['meta']['meta_title'] ?? ''], 'erlaubte Felder neu, gesperrte wie gespeichert');
    Fassung::pruefe(!empty($antwort['success']) && str_contains((string) $antwort['message'], 'SEO'), 'Meldung nennt die gesperrten Felder', $antwort);
    Fassung::pruefe(empty($dienst->delete('post', $eigener->id, 'fr', $id)['success']) && TranslationRepository::getInstance()->find('post', $eigener->id, 'fr') !== null, 'Löschen verlangt alle Felder');
    Wege::leereInhalte();
});

Fassung::teil('T461-28 XLIFF', static function (): void {
    Wege::regeln(['locales_json' => '["fr"]', 'fields_json' => '["title","text"]']);
    Wege::als('admin');
    [$eigener, $fremder] = [Wege::beitraege('news', 1, ['title' => 'Offener Titel', 'excerpt' => 'Kurzer Text'])[0], Wege::beitraege('technik', 1, ['title' => 'Geheimer Titel'])[0]];
    $dienst = new XliffExchangeService();
    $alles = $dienst->export([['post', $eigener->id], ['post', $fremder->id]], 'fr')['xml'];
    $italienisch = $dienst->export([['post', $eigener->id]], 'it')['xml'];
    $id = Wege::als('nina');
    $teil = $dienst->export([['post', $eigener->id], ['post', $fremder->id]], 'fr');
    Fassung::pruefe($teil['count'] === 1 && str_contains($teil['xml'], 'Offener Titel') && !str_contains($teil['xml'], 'Geheimer'), 'Ausgabe ohne fremden Beitrag', $teil);
    Fassung::pruefe($teil['locked'] > 0 && !str_contains($teil['xml'], 'Kurzer Text') && !str_contains($teil['xml'], 'Alter Metatitel'), 'und ohne gesperrte Texte', $teil);
    Fassung::gleich('', $dienst->export([['post', $eigener->id]], 'it')['xml'], 'gesperrte Sprache: keine Datei');

    $uebersetzt = static function (string $xml): string {
        $dokument = new DOMDocument();
        $dokument->loadXML($xml);
        foreach (iterator_to_array($dokument->getElementsByTagName('trans-unit')) as $einheit) {
            $quelle = $einheit->getElementsByTagName('source')->item(0);
            foreach (iterator_to_array($einheit->getElementsByTagName('target')) as $alt) {
                $alt->parentNode->removeChild($alt);
            }
            $ziel = $dokument->createElementNS($quelle->namespaceURI, 'target');
            foreach ($quelle->childNodes as $kind) {
                $kopie = $kind->cloneNode(true);
                $ziel->appendChild($kopie);
            }
            $ziel->insertBefore($dokument->createTextNode('F '), $ziel->firstChild);
            $quelle->parentNode->insertBefore($ziel, $quelle->nextSibling);
        }

        return (string) $dokument->saveXML();
    };
    $bericht = $dienst->import($uebersetzt($alles), false, [], $id);
    $zeile = TranslationRepository::getInstance()->find('post', $eigener->id, 'fr');
    Fassung::gleich([1, 'F Offener Titel', ''], [$bericht['saved'], $zeile['title'] ?? null, $zeile['excerpt'] ?? null], 'Titel und Text übernommen, Kurztext nicht');
    Fassung::pruefe(preg_match('/\d+ Texte übersprungen, weil deine Rolle sie nur lesen darf/', Wege::text($bericht)) === 1, 'Bericht nennt die übersprungenen Texte', $bericht);
    Fassung::pruefe(!str_contains(Wege::text($bericht), 'Geheimer') && TranslationRepository::getInstance()->find('post', $fremder->id, 'fr') === null, 'fremder Beitrag ohne Titel abgelehnt', $bericht);
    $bericht = $dienst->import($uebersetzt($italienisch), false, [], $id);
    Fassung::pruefe($bericht['saved'] === 0 && str_contains(Wege::text($bericht), 'diese Sprache nicht schreiben'), 'gesperrte Sprache im Bericht', $bericht);

    Wege::regeln(['fields_json' => '["title"]']);
    Wege::als('admin');
    $entwurf = Wege::beitraege('news', 1, ['status' => 'draft', 'title' => 'Nur der Titel', 'title_en' => 'Old title', 'excerpt_en' => 'Old excerpt'])[0];
    $englisch = $dienst->export([['post', $entwurf->id]], 'en')['xml'];
    $id = Wege::als('nina');
    $vorher = (string) Wege::spalte($entwurf, 'content_en');
    $bericht = $dienst->import($uebersetzt($englisch), false, ['post' => static fn (int $nummer, array $texte, int $konto): array => (new PostsModule())->saveEnglishTexts($nummer, $texte, $konto)], $id);
    Fassung::gleich(['F Nur der Titel', $vorher, 'Old excerpt'], [Wege::spalte($entwurf, 'title_en'), (string) Wege::spalte($entwurf, 'content_en'), Wege::spalte($entwurf, 'excerpt_en')], 'englische Spalten: nur der erlaubte Titel');
    Fassung::gleich(1, $bericht['saved'], 'gezählt');
    Wege::leereInhalte();
});

Fassung::teil('W15 bis W18 Werkzeuge der ganzen Website lehnen Rollen mit Regeln ab', static function () use ($db): void {
    Wege::regeln();
    Wege::als('admin');
    $beitrag = Wege::beitraege('news', 1)[0];
    $id = Wege::als('nina');
    $meldung = static function (Closure $arbeit): string {
        try {
            return Wege::text((array) $arbeit());
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    };
    $wege = [
        'Export' => static fn (int $konto): mixed => ContentExchangeService::getInstance()->startExport(['post'], new ExchangeFilter(), $konto),
        'SEO-Import' => static fn (int $konto): mixed => PostSeoMetaCsvService::getInstance()->importFromCsv("post_id;slug;meta_title\n{$beitrag->id};;Neu\n"),
        'SEO-Audit' => static fn (int $konto): mixed => (new SeoSuiteModule())->saveAuditItem(['content_type' => 'post', 'content_id' => (string) $beitrag->id, 'meta_title' => 'Neu']),
        'Links ersetzen' => static fn (int $konto): mixed => (new LinkReplacer(LinkCheckService::getInstance()))->apply(1, 'https://example.org/neu', $konto),
    ];
    foreach ($wege as $name => $weg) {
        Fassung::pruefe(str_contains($meldung(static fn (): mixed => $weg($id)), 'nur bestimmte Bereiche'), $name . ': abgelehnt', $meldung(static fn (): mixed => $weg($id)));
    }
    Fassung::gleich('Alter Metatitel', Wege::spalte($beitrag, 'meta_title'), 'nichts geändert');
    $rita = Wege::als('rita');
    foreach ($wege as $name => $weg) {
        Fassung::pruefe(!str_contains($meldung(static fn (): mixed => $weg($rita)), 'nur bestimmte Bereiche'), $name . ': Rolle ohne Regel wie bisher');
    }
    $datensatz = ['type' => 'post', 'id' => 99001, 'title' => 'Aus dem Import', 'slug' => 'aus-dem-import', 'status' => 'draft', 'content' => Fassung::text('Text'), 'author_id' => 1, 'author' => 1];
    $kontext = static fn (int $konto): CMS\Services\ContentTypes\ImportContext => new CMS\Services\ContentTypes\ImportContext('skip', $konto);
    $einlesen = static fn (int $konto): array => [($ergebnis = (new CMS\Services\Exchange\ContentRowExchangeProvider('post'))->import($datensatz, $kontext($konto)))->status, (string) $ergebnis->message];
    Fassung::pruefe($einlesen($id)[0] === 'failed' && str_contains($einlesen($id)[1], 'nur bestimmte Bereiche'), 'Import je Datensatz: abgelehnt');
    $ergebnis = $einlesen($rita);
    Fassung::pruefe($ergebnis[0] === 'created', 'Import je Datensatz: Rolle ohne Regel wie bisher', [...$ergebnis, $db->last_error ?? '']);
    Fassung::gleich(null, ContentRights::siteWideRefusal(Wege::als('admin')), 'Administrator nie');
    if (!class_exists('CMS_Importer_Service')) {
        require_once ABSPATH . 'plugins/cms-importer/includes/class-xml-parser.php';
        require_once ABSPATH . 'plugins/cms-importer/includes/class-importer.php';
    }
    Fassung::pruefe(str_contains((string) ((new CMS_Importer_Service())->start([], '', 'export.xml', $id)['error'] ?? ''), 'nur bestimmte Bereiche'), 'Importer: abgelehnt, bevor er beginnt');
    $db->execute('DELETE FROM cms_batch_jobs');
    Wege::leereInhalte();
});

Fassung::teil('W20 Blockvorlagen: Verwendungen nur aus dem eigenen Bereich', static function (): void {
    Wege::regeln();
    Wege::als('admin');
    $verwendet = [];
    foreach (['news' => 'Offene Stelle', 'technik' => 'Geheime Stelle'] as $bereich => $titel) {
        $verwendet[] = ['type' => 'post', 'id' => Wege::beitraege($bereich, 1, ['title' => $titel])[0]->id, 'label' => 'Beitrag', 'title' => $titel];
    }
    Wege::als('nina');
    $sicht = (new ReflectionMethod(ReusableBlocksModule::class, 'visibleUsages'))->invoke((new ReflectionClass(ReusableBlocksModule::class))->newInstanceWithoutConstructor(), $verwendet);
    Fassung::gleich([['Offene Stelle'], 1], [array_column($sicht['usages'], 'title'), $sicht['foreign_usages']], 'Titel im Bereich, sonst nur die Zahl');
    Wege::leereInhalte();
});

Fassung::teil('T461-48 Abfragen', static function (): void {
    Wege::als('admin');
    Wege::beitraege('news', 12);
    Wege::beitraege('technik', 12);
    $zahl = static function (string $konto, Closure $arbeit): int {
        Wege::als($konto);
        $arbeit();
        Wege::als($konto);

        return Bereich::abfragen($arbeit);
    };
    $wege = [
        'Beitragsliste' => static fn (): mixed => (new PostsModule())->getListData(),
        'Seitenliste' => static fn (): mixed => (new PagesModule())->getListData(),
        'Kalender' => static fn (): mixed => EditorialCalendarService::getInstance()->getEvents('2024-01-01', '2024-03-01', EditorialCalendarService::normalizeFilters(['published' => '1'], [])),
        'Befehlspalette' => static fn (): mixed => (new CommandSearchService())->search('Beitrag'),
        'Papierkorb' => static fn (): mixed => TrashService::getInstance()->provider('post')->countTrashed(),
        'Übersetzungen' => static fn (): mixed => TranslationStatusService::getInstance()->matrix(['types' => ['post']]),
    ];
    Bereich::leeren();
    $ohne = [];
    foreach ($wege as $name => $weg) {
        $ohne[$name] = ['rita' => $zahl('rita', $weg), 'admin' => $zahl('admin', $weg)];
    }
    Wege::regeln();
    foreach ($wege as $name => $weg) {
        Fassung::gleich($ohne[$name]['admin'], $zahl('admin', $weg), $name . ': Administrator ohne zusätzliche Abfrage');
        $mehr = $zahl('nina', $weg) - $ohne[$name]['rita'];
        Fassung::pruefe($mehr <= 3, $name . ': höchstens drei mehr für eine Rolle mit Regeln', $mehr);
    }
    Bereich::leeren();
    Wege::leereInhalte();
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
