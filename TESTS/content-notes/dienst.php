<?php
/** Teil von content-notes, läuft in der Testinstallation: Notizen auf der Ebene des Dienstes. */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Notes\ContentNoteBlocks;
use CMS\Services\Content\Notes\ContentNoteService;
use CMS\Services\EditorJs\EditorJsBlockIdentity;

require dirname(__DIR__) . '/content-drafts/helfer.php';

$_SERVER['REQUEST_METHOD'] = 'POST';
$db = Fassung::db();
$konto = [];
foreach ($db->get_results("SELECT id, username FROM cms_users") as $zeile) {
    $konto[(string) $zeile->username] = (int) $zeile->id;
}
$admin = Fassung::als('admin');
$notizen = ContentNoteService::getInstance();

$block = static fn (string $id, string $text, string $art = 'paragraph'): array => ['id' => $id, 'type' => $art, 'data' => ['text' => $text] + ($art === 'header' ? ['level' => 2] : [])];
$dokument = static fn (array ...$bloecke): string => (string) json_encode(['time' => 1, 'version' => '2.31.0', 'blocks' => $bloecke], JSON_UNESCAPED_UNICODE);
$inhalt = static fn (string $art, int $id, string $sprache = 'de'): array => $notizen->access->content($art, $id, $sprache) ?? throw new LogicException('Inhalt fehlt');
$notiz = static fn (int $id): ?object => $db->get_row('SELECT * FROM cms_content_notes WHERE id = ?', [$id]);
/** Karte im Editor, wie die Ansicht sie lädt: Nummer der Notiz => Stelle; „ohne“ steht für „Ohne Zuordnung“, „ganz“ für den ganzen Inhalt. */
$stellen = static function (string $art, int $id, string $sprache = 'de') use ($notizen, $db, $admin): array {
    $liste = $notizen->notesOf($art, $id, [$sprache => ContentNoteBlocks::stored($db, $art, $id, $sprache)], $admin, 'admin')[$sprache];

    return array_column(array_map(static fn (array $note): array => [$note['id'], $note['block_id'] === '' ? 'ganz' : $note['position'] ?? 'ohne'], $liste), 1, 0);
};
$schreibe = static fn (DraftKey $key, string $text, string $spalte = 'content') => $db->execute("UPDATE cms_posts SET {$spalte} = ? WHERE id = ?", [$text, $key->id]);
$frei = static fn () => $db->execute("DELETE FROM cms_login_attempts WHERE action = 'content_note'");
$gesehen = 0;
/** Mitteilungen und Mails seit dem letzten Aufruf: [Konten], [[Adresse, Text, Format]] */
$post = static function () use ($db, $konto, &$gesehen): array {
    $namen = array_flip($konto);
    $neue = $db->get_results('SELECT id, user_id FROM cms_notifications WHERE id > ? ORDER BY user_id', [$gesehen]) ?: [];
    $gesehen = max($gesehen, ...array_map(static fn (object $zeile): int => (int) $zeile->id, $neue), ...[0]);
    $mails = array_map(static fn (object $zeile): array => [(string) $zeile->recipient, (string) $zeile->body, (string) $zeile->content_type], $db->get_results("SELECT recipient, body, content_type FROM cms_mail_queue WHERE source = 'content_notes' ORDER BY recipient, id") ?: []);
    $db->execute('DELETE FROM cms_mail_queue');

    return [array_map(static fn (object $zeile): string => $namen[(int) $zeile->user_id], $neue), $mails];
};
$leer = static function () use ($db): void {
    $db->execute('DELETE FROM cms_notifications');
    $db->execute('DELETE FROM cms_mail_queue');
};
$abfragen = static function (Closure $lauf) use ($db): int {
    $zaehle = static fn (): int => (int) $db->getPdo()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
    $vorher = $zaehle();
    $lauf();

    return $zaehle() - $vorher - 1;
};

Fassung::teil('Ohne Notizen keine zusätzliche Arbeit', static function () use ($notizen, $abfragen, $admin, $db): void {
    $key = Fassung::beitrag();
    $notizen->available();
    \CMS\Services\OptionStore::getInstance();
    get_option('site_name');
    Fassung::gleich(0, $abfragen(static fn () => $notizen->reconcile('post', $key->id)), 'Speichern fragt nicht nach Notizen');
    Fassung::gleich(0, $abfragen(static fn () => $notizen->remindDue()), 'der tägliche Lauf auch nicht');
    Fassung::gleich(1, $abfragen(static fn () => $notizen->notesOf('post', $key->id, ['de' => [], 'en' => []], $admin, 'admin')), 'Editor öffnen: genau eine Abfrage, auch mit zwei Sprachen');
    $db->execute('DELETE FROM cms_notifications');
});

Fassung::teil('T451-13: Anlegen, antworten, erledigen, öffnen, löschen', static function () use ($notizen, $notiz, $inhalt, $stellen, $admin, $konto, $db, $block, $dokument, $schreibe): void {
    $ereignisse = [];
    foreach (['cms_content_note_created', 'cms_content_note_resolved'] as $hook) {
        Hooks::addAction($hook, static function (mixed ...$werte) use ($hook, &$ereignisse): void {
            $ereignisse[] = [$hook, ...$werte];
        });
    }
    $typ = Fassung::typ();
    $franzoesisch = Fassung::uebersetzung('post', 'fr');
    foreach ([['post', Fassung::beitrag()->id, 'de'], ['page', Fassung::seite()->id, 'en'], [$typ->key, Fassung::eintrag()->id, 'de'], ['post', $franzoesisch->id, 'fr']] as [$art, $id, $sprache]) {
        $ereignisse = [];
        $name = "{$art}/{$sprache}";
        $ziel = $inhalt($art, $id, $sprache);
        $bloecke = ContentNoteBlocks::stored($db, $art, $id, $sprache);
        $erste = $notizen->create($ziel, ['body' => "  Bitte prüfen \r\n zweite Zeile ", 'block' => $bloecke[0]['id'], 'assignee' => $konto['bernd'], 'due_on' => '2030-02-03'], $admin);
        $zeile = $notiz($erste['note_id'] ?? 0);
        Fassung::pruefe($erste['success'] && $zeile !== null && $zeile->body === "Bitte prüfen \n zweite Zeile" && $zeile->due_on === '2030-02-03' && (int) $zeile->assignee_id === $konto['bernd'] && $zeile->status === 'open' && $zeile->locale === $sprache && $zeile->content_type === $art && $zeile->block_hash === EditorJsBlockIdentity::textHash($bloecke[0]) && $zeile->excerpt !== '', "{$name}: Aufgabe am Block angelegt", [$erste, $zeile]);
        $antwort = $notizen->create($ziel, ['parent_id' => $erste['note_id'], 'body' => 'Mache ich', 'assignee' => $admin, 'due_on' => '2030-01-01'], $konto['bernd']);
        $zeile = $notiz($antwort['note_id'] ?? 0);
        Fassung::pruefe($antwort['success'] && (int) $zeile->parent_id === $erste['note_id'] && $zeile->assignee_id === null && $zeile->due_on === null && $zeile->block_id === null, "{$name}: Antwort ohne eigene Aufgabe", [$antwort, $zeile]);
        Fassung::pruefe(!$notizen->create($ziel, ['parent_id' => $antwort['note_id'], 'body' => 'Tiefer'], $admin)['success'], "{$name}: nur eine Ebene Antworten");
        Fassung::pruefe(!$notizen->setDone($ziel, $antwort['note_id'], true, $admin)['success'], "{$name}: eine Antwort hat keinen eigenen Stand");
        $notizen->setDone($ziel, $erste['note_id'], true, $konto['bernd']);
        $zeile = $notiz($erste['note_id']);
        Fassung::pruefe($zeile->status === 'done' && (int) $zeile->resolved_by === $konto['bernd'] && $zeile->resolved_at !== null, "{$name}: erledigt", $zeile);
        $notizen->setDone($ziel, $erste['note_id'], false, $admin);
        $zeile = $notiz($erste['note_id']);
        Fassung::pruefe($zeile->status === 'open' && $zeile->resolved_by === null && $zeile->resolved_at === null, "{$name}: wieder offen", $zeile);
        Fassung::gleich([['cms_content_note_created', $erste['note_id'], $art, $id, $sprache, 0], ['cms_content_note_created', $antwort['note_id'], $art, $id, $sprache, $erste['note_id']], ['cms_content_note_resolved', $erste['note_id'], $art, $id, $sprache, $konto['bernd']]], $ereignisse, "{$name}: Hooks mit Typ, Nummer und Sprache");
        Fassung::gleich([$erste['note_id'] => 0], $stellen($art, $id, $sprache), "{$name}: steht im Editor am ersten Block");
        Fassung::pruefe(!$notizen->delete($ziel, $erste['note_id'], $konto['bernd'], 'editor')['success'] && $notiz($erste['note_id']) !== null, "{$name}: fremde Notiz löscht nur ein Admin");
        $db->execute('INSERT INTO cms_content_note_mentions (note_id, user_id) VALUES (?, ?)', [$antwort['note_id'], $admin]);
        $notizen->delete($ziel, $erste['note_id'], $admin, 'admin');
        Fassung::gleich([null, null, 0], [$notiz($erste['note_id']), $notiz($antwort['note_id']), (int) $db->get_var('SELECT COUNT(*) FROM cms_content_note_mentions WHERE note_id = ?', [$antwort['note_id']])], "{$name}: gelöscht mit Antworten und Erwähnungen");
    }

    $key = Fassung::beitrag(['content' => '<p>Alter HTML-Text</p>']);
    $ziel = $inhalt('post', $key->id);
    Fassung::pruefe(!$notizen->create($ziel, ['body' => 'Am Block', 'block' => 'abcdef123', 'block_json' => (string) json_encode($block('abcdef123', 'x'))], $admin)['success'] && $notizen->create($ziel, ['body' => 'Am Ganzen', 'block' => ''], $admin)['success'], 'HTML: nur Notizen am ganzen Inhalt');

    $key = Fassung::beitrag();
    $ziel = $inhalt('post', $key->id);
    $neu = $notizen->create($ziel, ['body' => 'Zu einem Block, den noch niemand gespeichert hat', 'block' => 'neuer_Block1', 'block_json' => (string) json_encode($block('neuer_Block1', 'Ganz neu &amp; <b>fett</b>'))], $admin);
    Fassung::pruefe($neu['success'] && $notiz($neu['note_id'])->excerpt === 'Ganz neu & fett' && $stellen('post', $key->id) === [$neu['note_id'] => 'ohne'], 'Block aus dem offenen Editor', $neu);
    $schreibe($key, $dokument($block('anderer_001', 'Davor'), $block('neuer_Block1', 'Ganz neu &amp; fett')));
    $notizen->reconcile('post', $key->id);
    Fassung::gleich([$neu['note_id'] => 1], $stellen('post', $key->id), 'nach dem Speichern zugeordnet');
});

Fassung::teil('T451-14: Was mit der Notiz geschieht', static function () use ($notizen, $notiz, $inhalt, $stellen, $admin, $db, $block, $dokument, $frei, $schreibe): void {
    $frei();
    $a = $block('block_a_001', 'Erster Absatz');
    $b = $block('block_b_001', 'Zweiter Absatz mit Text');
    $c = $block('block_c_001', 'Dritter Absatz');
    /** Inhalt mit A, B, C und einer Notiz an B; danach `$neu` speichern. Zurück: Stelle der Notiz */
    $nach = static function (string $neu, string $start = '') use ($notizen, $inhalt, $stellen, $admin, $dokument, $a, $b, $c, $frei, $schreibe): int|string {
        $frei();
        $key = Fassung::beitrag(['content' => $start !== '' ? $start : $dokument($a, $b, $c)]);
        $id = $notizen->create($inhalt('post', $key->id), ['body' => 'Zu B', 'block' => 'block_b_001'], $admin)['note_id'];
        $schreibe($key, $neu);
        $notizen->reconcile('post', $key->id);

        return $stellen('post', $key->id)[$id];
    };
    Fassung::gleich(1, $nach($dokument($a, ['data' => ['text' => 'Ganz anderer Text']] + $b, $c)), 'Text ändern: bleibt');
    Fassung::gleich(2, $nach($dokument($a, $c, $b)), 'Block verschieben: bleibt');
    Fassung::gleich(1, $nach($dokument($a, ['data' => ['text' => 'Zweiter Absatz']] + $b, $block('block_neu_1', 'mit Text'), $c)), 'Block teilen: bleibt am ersten Teil');
    Fassung::gleich('ohne', $nach($dokument(['data' => ['text' => 'Erster AbsatzZweiter Absatz mit Text']] + $a, $c)), 'Blöcke verbinden: Art und Text passen nicht mehr, ohne Zuordnung');
    Fassung::gleich('ohne', $nach($dokument($a, $block('block_neu_2', 'Zweiter Absatz mit Text', 'header'), $c)), 'Umwandeln in eine andere Art: ohne Zuordnung');
    Fassung::gleich(2, $nach($dokument($a, $c, ['id' => 'block_neu_3'] + $b)), 'Ausschneiden und Einfügen: über den Text, wenn er einmal vorkommt');
    Fassung::gleich('ohne', $nach($dokument($a, ['id' => 'block_neu_3'] + $b, ['id' => 'block_neu_4'] + $b)), 'kommt er zweimal vor: keine Zuordnung');
    Fassung::gleich(1, $nach($dokument($a, $b, $c, ['id' => 'block_neu_5'] + $b)), 'Block kopieren: Die Notiz bleibt am Original');

    // Löschen und rückgängig, über mehrere Speicherungen hinweg.
    $key = Fassung::beitrag(['content' => $dokument($a, $b, $c)]);
    $id = $notizen->create($inhalt('post', $key->id), ['body' => 'Zu B', 'block' => 'block_b_001'], $admin)['note_id'];
    $folge = [];
    foreach ([$dokument($a, $c), $dokument($a, $c, $block('block_d_001', 'Vierter')), $dokument($a, $b, $c)] as $text) {
        $schreibe($key, $text);
        $notizen->reconcile('post', $key->id);
        $folge[] = $stellen('post', $key->id)[$id];
    }
    Fassung::gleich(['ohne', 'ohne', 1], $folge, 'Löschen und rückgängig: wieder zugeordnet, auch nach mehreren Speicherungen');
    $schreibe($key, $dokument($a, $c, ['id' => 'nach_wieder1'] + $b));
    $notizen->reconcile('post', $key->id);
    Fassung::gleich([2, 'nach_wieder1'], [$stellen('post', $key->id)[$id], $notiz($id)->block_id], 'Version wiederherstellen: über den Text, die neue Kennung ist gemerkt');

    // Texte aus 4.5.0 und wiederhergestellte alte Stände: gespeicherte Blöcke ohne Kennung, der Editor vergibt sie beim Öffnen.
    $ohneKennung = EditorJsBlockIdentity::stripJson($dokument($a, $b, $c));
    $alt = Fassung::beitrag(['content' => $ohneKennung]);
    $eins = $notizen->create($inhalt('post', $alt->id), ['body' => 'Zu B', 'block' => 'vom_Editor_1', 'block_json' => (string) json_encode(['id' => 'vom_Editor_1'] + $b)], $admin)['note_id'];
    $zwei = $notizen->create($inhalt('post', $alt->id), ['body' => 'Zu C', 'block' => 'frueher_0001', 'block_json' => (string) json_encode(['id' => 'frueher_0001'] + $c)], $admin)['note_id'];
    $notizen->reconcile('post', $alt->id);
    Fassung::gleich(['vom_Editor_1', 'frueher_0001', [$eins => 1, $zwei => 2]], [$notiz($eins)->block_id, $notiz($zwei)->block_id, $stellen('post', $alt->id)], 'gespeicherter Text ohne Kennungen: Die Notiz merkt sich keine erfundene');
    $schreibe($alt, $dokument($a, $block('vom_Editor_1', 'B ist jetzt ganz anders'), $block('vom_Editor_2', 'C auch')));
    $_POST = ['content_note_blocks_de' => "{$zwei}:vom_Editor_2,{$eins}:<b>,0:vom_Editor_1", 'content_note_blocks_en' => ['x']];
    Hooks::doAction('cms_after_post_save', $alt->id);
    $_POST = [];
    Fassung::gleich([[$eins => 1, $zwei => 2], 'vom_Editor_2'], [$stellen('post', $alt->id), $notiz($zwei)->block_id], 'danach Text geändert: bleibt, auch wenn der Editor den Block unter anderer Kennung zeigte');
    $notizen->reconcile('post', $alt->id, [$zwei => 'gibt_es_nicht']);
    Fassung::gleich('vom_Editor_2', $notiz($zwei)->block_id, 'eine unbekannte Kennung aus dem Formular ändert nichts');
    $schreibe($alt, '<p>Jetzt HTML</p>');
    $antwort = $notizen->update($inhalt('post', $alt->id), $eins, ['body' => 'Neuer Text', 'block' => 'vom_Editor_1'], $admin, 'admin');
    Fassung::gleich([true, 'Neuer Text', 'vom_Editor_1'], [$antwort['success'], $notiz($eins)->body, $notiz($eins)->block_id], 'auf HTML umgestellt: Die Notiz lässt sich weiter ändern');

    // Über den Editor: speichern, Arbeitsfassung, veröffentlichen.
    $key = Fassung::beitrag(['content' => $dokument($a, $b, $c), 'content_en' => $dokument($a, $b)]);
    $id = $notizen->create($inhalt('post', $key->id), ['body' => 'Zu B', 'block' => 'block_b_001'], $admin)['note_id'];
    $englisch = $notizen->create($inhalt('post', $key->id, 'en'), ['body' => 'Zu B, englisch', 'block' => 'block_b_001'], $admin)['note_id'];
    $dienst = ContentDraftService::getInstance();
    $antwort = $dienst->save($key, ['content' => $dokument($c, ['id' => 'in_fassung_1'] + $b)], $admin, 'de', Fassung::version($key));
    Fassung::gleich([true, [$id => 1], 'in_fassung_1', [$englisch => 1]], [$antwort['success'], $stellen('post', $key->id), $notiz($id)->block_id, $stellen('post', $key->id, 'en')], 'Arbeitsfassung speichern: Der Editor zeigt sie, also zählt sie');
    $antwort = $dienst->publish($key, $admin, (string) $antwort['version']);
    Fassung::gleich([true, [$id => 1], [$englisch => 1]], [$antwort['success'], $stellen('post', $key->id), $stellen('post', $key->id, 'en')], 'Veröffentlichen: bleibt');
    $antwort = $dienst->save($key, ['content' => $dokument($b)], $admin, 'de', Fassung::version($key));
    $dienst->discard($key, $admin);
    Fassung::gleich([$id => 1], $stellen('post', $key->id), 'Arbeitsfassung verwerfen: wieder nach dem veröffentlichten Text');

    // Kopien, Papierkorb, endgültiges Löschen.
    $vorher = (int) $db->get_var('SELECT COUNT(*) FROM cms_content_notes');
    $kopie = Fassung::beitrag(['content' => EditorJsBlockIdentity::stripJson((string) Fassung::zeile($key)['content'])])->id;
    $notizen->reconcile('post', $kopie);
    Fassung::pruefe($stellen('post', $kopie) === [] && (int) $db->get_var('SELECT COUNT(*) FROM cms_content_notes') === $vorher, 'Inhalt kopieren: Kopie ohne Notiz', $kopie);
    $schreibe($key, $dokument($c, $b), 'content_en');
    $notizen->reconcile('post', $key->id);
    Fassung::gleich([[$id => 1], [$englisch => 1]], [$stellen('post', $key->id), $stellen('post', $key->id, 'en')], 'Englisch aus Deutsch kopiert: Jede Sprache behält nur ihre Notizen');
    $austausch = new \CMS\Services\Exchange\ContentExchangeService();
    $austausch->setCapabilityChecker(static fn (): bool => true);
    $auftrag = $austausch->startExport(['post'], \CMS\Services\ContentTypes\ExchangeFilter::fromArray([]), $admin)['job'];
    for ($n = 0, $datei = ''; $n < 200 && $datei === ''; $n++) {
        $austausch->stepExport((int) $auftrag['id']);
        $datei = (string) (\CMS\Services\BatchJobService::getInstance()->find((int) $auftrag['id'])['state']['file'] ?? '');
    }
    $zip = new ZipArchive();
    $zip->open((string) $austausch->exportFile($datei));
    for ($n = 0, $paket = ''; $n < $zip->numFiles; $n++) {
        $paket .= $zip->getFromIndex($n);
    }
    $zip->close();
    $xliff = (string) json_encode((new \CMS\Services\Content\Translation\XliffExchangeService())->export([['post', $key->id]], 'en'), JSON_UNESCAPED_UNICODE);
    Fassung::pruefe(str_contains($paket, 'Dritter Absatz') && !str_contains($paket, 'Zu B') && str_contains($xliff, 'Dritter Absatz') && !str_contains($xliff, 'Zu B'), 'Export und Übersetzungsdatei: ohne Notizen', $xliff);
    Fassung::pruefe(!str_contains(\CMS\Services\Exchange\ExchangeSupport::editorJson($dokument($b)), 'block_b_001'), 'ein importierter Inhalt bekommt neue Kennungen');
    $db->execute("UPDATE cms_posts SET previous_status = status, status = 'trash' WHERE id = ?", [$key->id]);
    Fassung::pruefe($notizen->access->content('post', $key->id, 'de') === null && $notiz($id) !== null, 'Papierkorb: bleibt gespeichert, lässt sich aber nicht öffnen');
    $db->execute("UPDATE cms_posts SET status = previous_status WHERE id = ?", [$key->id]);
    Fassung::gleich([$id => 1], $stellen('post', $key->id), 'aus dem Papierkorb zurück: wieder da');
    (new PostsModule())->trash($key->id);
    (new PostsModule())->deletePermanently($key->id, true);
    Fassung::gleich([null, null, null], [$db->get_row('SELECT id FROM cms_posts WHERE id = ?', [$key->id]), $notiz($id), $notiz($englisch)], 'endgültig gelöscht: Notizen mit');
});

Fassung::teil('T451-15: Erwähnen und Rechte', static function () use ($notizen, $inhalt, $admin, $konto, $post, $leer, $db, $frei, $notiz): void {
    $frei();
    $leer();
    $key = Fassung::beitrag();
    $ziel = $inhalt('post', $key->id);
    $darf = static fn (string $name, array $ziel): bool => $notizen->access->canOpen((string) $db->get_var('SELECT role FROM cms_users WHERE username = ?', [$name]), $konto[$name], $ziel['type'], $ziel['locale'], $ziel['author_id']);
    $eigen = $inhalt('post', Fassung::beitrag(['author_id' => $konto['autor']])->id);
    $seite = $inhalt('page', Fassung::seite()->id);
    $typ = Fassung::typ()->key;
    $eintrag = $inhalt($typ, Fassung::eintrag()->id);
    $eigenerEintrag = $inhalt($typ, Fassung::eintrag(['author_id' => $konto['autor']])->id);
    $fr = $inhalt('post', Fassung::uebersetzung('post', 'fr', ['author_id' => $konto['autor']])->id, 'fr');
    $matrix = [];
    foreach (['admin', 'redakteur', 'autor', 'mitglied'] as $name) {
        $matrix[$name] = array_map(static fn (array $ziel): bool => $darf($name, $ziel), [$ziel, $eigen, $seite, $eintrag, $eigenerEintrag, $fr]);
    }
    Fassung::gleich(['admin' => [true, true, true, true, true, true], 'redakteur' => [true, true, true, true, true, false], 'autor' => [false, true, false, false, true, false], 'mitglied' => [false, false, false, false, false, false]], $matrix, 'Notizen sieht, wer den Inhalt bearbeiten darf; weitere Sprachen nur mit dem Recht an Übersetzungen');

    $antwort = $notizen->create($ziel, ['body' => 'Hallo', 'notify' => true, 'mentions' => [$konto['mitglied']]], $admin);
    Fassung::gleich([false, [[], []]], [$antwort['success'], $post()], 'Erwähnung ohne Leserecht: abgelehnt, keine Mitteilung');
    Fassung::pruefe(!$notizen->create($ziel, ['body' => 'Hallo', 'assignee' => $konto['autor']], $admin)['success'], 'zuständig ohne Leserecht: abgelehnt');
    Fassung::pruefe(!$notizen->create($ziel, ['body' => 'Hallo', 'mentions' => [999999]], $admin)['success'], 'unbekanntes Konto: dieselbe Antwort');
    $antwort = $notizen->create($ziel, ['body' => 'An mich', 'notify' => true, 'assignee' => $admin, 'mentions' => [$admin]], $admin);
    Fassung::gleich([true, [[], []], null], [$antwort['success'], $post(), $notiz($antwort['note_id'])->notified_at], 'eigene Erwähnung und eigene Aufgabe: keine Mitteilung');

    $still = $notizen->create($ziel, ['body' => 'Später', 'mentions' => [$konto['redakteur']]], $admin)['note_id'];
    $db->execute("UPDATE cms_users SET role = 'member' WHERE id = ?", [$konto['redakteur']]);
    $antwort = $notizen->update($ziel, $still, ['body' => 'Später', 'notify' => true, 'mentions' => [$konto['redakteur'], $konto['bernd']]], $admin, 'admin');
    [$mitteilungen, $mails] = $post();
    Fassung::gleich([true, ['bernd'], ['bernd@example.test']], [$antwort['success'], $mitteilungen, array_column($mails, 0)], 'entzogenes Recht: bleibt erwähnt, bekommt aber nichts');
    $db->execute("UPDATE cms_users SET role = 'editor', status = 'inactive' WHERE id = ?", [$konto['redakteur']]);
    Fassung::gleich([], $notizen->access->readers([$konto['redakteur']], $ziel), 'gesperrtes Konto: kein Empfänger');
    $db->execute("UPDATE cms_users SET status = 'active' WHERE id = ?", [$konto['redakteur']]);

    // Was fremde Notizen angeht
    $fremd = $notizen->update($ziel, $still, ['body' => 'Umgeschrieben', 'notify' => false, 'mentions' => [], 'assignee' => $konto['redakteur'], 'due_on' => '2030-05-06', 'block' => ''], $konto['redakteur'], 'editor');
    $zeile = $notiz($still);
    Fassung::pruefe($fremd['success'] && $zeile->body === 'Später' && (int) $zeile->notify === 1 && (int) $zeile->assignee_id === $konto['redakteur'] && $zeile->due_on === '2030-05-06' && $zeile->edited_at === null && (int) $db->get_var('SELECT COUNT(*) FROM cms_content_note_mentions WHERE note_id = ?', [$still]) === 2, 'fremde Notiz: Aufgabe änderbar, Text, Erwähnungen und „Benachrichtigen“ nicht', $zeile);
    $leer();
});

Fassung::teil('T451-16: Mitteilungen nur mit „Benachrichtigen“', static function () use ($notizen, $notiz, $inhalt, $admin, $konto, $post, $leer, $db, $frei): void {
    $frei();
    $leer();
    $db->execute('DELETE FROM cms_content_notes');
    $key = Fassung::beitrag(['title' => 'Titel & mehr']);
    $ziel = $inhalt('post', $key->id);
    $heute = date('Y-m-d');
    $gestern = date('Y-m-d', strtotime('-1 day'));

    $still = $notizen->create($ziel, ['body' => 'Stille Aufgabe', 'assignee' => $konto['bernd'], 'due_on' => $gestern, 'mentions' => [$konto['redakteur']]], $admin)['note_id'];
    $notizen->create($ziel, ['parent_id' => $still, 'body' => 'Stille Antwort', 'mentions' => [$konto['redakteur']]], $admin);
    $notizen->setDone($ziel, $still, true, $admin);
    $notizen->setDone($ziel, $still, false, $admin);
    $erinnert = $notizen->remindDue();
    Fassung::gleich([0, [[], []], null], [$erinnert, $post(), $notiz($still)->notified_at], 'ohne: Notiz, Antwort, Erwähnung, Aufgabe und fällige Frist ohne Mitteilung und Mail');

    $laut = $notizen->create($ziel, ['body' => "Bitte <b>prüfen</b>\nbis morgen", 'notify' => true, 'assignee' => $konto['bernd'], 'due_on' => $heute, 'mentions' => [$konto['redakteur'], $konto['bernd']]], $admin);
    [$mitteilungen, $mails] = $post();
    Fassung::gleich([2, ['bernd', 'redakteur'], ['bernd@example.test', 'redakteur@example.test']], [$laut['notified'], array_values(array_intersect(['bernd', 'redakteur'], $mitteilungen)), array_column($mails, 0)], 'mit: je Person eine Mitteilung und eine Mail, auch bei doppelter Nennung');
    Fassung::pruefe(str_contains($mails[0][1], "Bitte <b>prüfen</b>\nbis morgen") && str_contains($mails[0][1], 'Aufgabe zugewiesen') && str_contains($mails[0][1], ContentNoteService::date($heute)) && str_contains($mails[0][1], '#contentNote-' . $laut['note_id']) && str_contains($mails[1][1], 'erwähnt'), 'Mail mit Text, Frist und Verweis', $mails);
    Fassung::pruefe($mails[0][2] === 'plain' && $notiz($laut['note_id'])->notified_at !== null, 'als reiner Text, Zeitpunkt gemerkt', $mails);
    $antwort = $notizen->update($ziel, $laut['note_id'], ['body' => 'Anderer Text', 'notify' => true, 'assignee' => $konto['bernd'], 'due_on' => $heute, 'mentions' => [$konto['redakteur']]], $admin, 'admin');
    Fassung::gleich([0, []], [$antwort['notified'], $post()[1]], 'Ändern schickt nichts noch einmal');
    $notizen->update($ziel, $laut['note_id'], ['body' => 'Anderer Text', 'notify' => true, 'assignee' => $konto['bernd'], 'due_on' => $heute, 'mentions' => []], $admin, 'admin');
    $antwort = $notizen->update($ziel, $laut['note_id'], ['body' => 'Anderer Text', 'notify' => true, 'assignee' => $konto['bernd'], 'due_on' => $heute, 'mentions' => [$konto['redakteur']]], $admin, 'admin');
    Fassung::gleich([0, []], [$antwort['notified'], $post()[1]], 'entfernt und wieder erwähnt: bleibt bei einer Mail');
    $leer();

    $antwort = $notizen->update($ziel, $still, ['body' => 'Stille Aufgabe', 'notify' => true, 'assignee' => $konto['bernd'], 'due_on' => $gestern, 'mentions' => [$konto['redakteur']]], $admin, 'admin');
    Fassung::gleich([2, ['bernd@example.test', 'redakteur@example.test']], [$antwort['notified'], array_column($post()[1], 0)], 'nachträglich gewählt: geht einmal hinaus');
    $leer();

    $notizen->create($ziel, ['parent_id' => $laut['note_id'], 'body' => 'Meine Antwort', 'notify' => true, 'mentions' => [$admin]], $konto['redakteur']);
    [$mitteilungen, $mails] = $post();
    Fassung::gleich([['admin', 'bernd'], 2], [array_values(array_intersect(['admin', 'bernd'], $mitteilungen)), count($mails)], 'Antwort: an die zuständige und die erwähnte Person, nicht an die schreibende');
    $leer();

    Fassung::gleich([2, 0], [$notizen->remindDue(), $notizen->remindDue()], 'Frist: eine Erinnerung je Aufgabe, beim zweiten Lauf keine');
    [$mitteilungen, $mails] = $post();
    Fassung::pruefe($mitteilungen === ['bernd', 'bernd'] && count($mails) === 2 && str_contains($mails[0][1] . $mails[1][1], 'Anderer Text') && str_contains($mails[0][1], 'fällig'), 'nur an die zuständige Person, mit Text', [$mitteilungen, $mails]);
    $notizen->update($ziel, $laut['note_id'], ['body' => 'Anderer Text', 'notify' => true, 'assignee' => $konto['bernd'], 'due_on' => $gestern, 'mentions' => [$konto['redakteur']]], $admin, 'admin');
    $notizen->setDone($ziel, $laut['note_id'], true, $admin);
    Fassung::gleich(0, $notizen->remindDue(), 'erledigt: keine Erinnerung');
    $notizen->setDone($ziel, $laut['note_id'], false, $admin);
    Fassung::gleich(1, $notizen->remindDue(), 'neue Frist: wieder eine');
    $morgen = $notizen->create($ziel, ['body' => 'Morgen', 'notify' => true, 'assignee' => $konto['bernd'], 'due_on' => date('Y-m-d', strtotime('+1 day'))], $admin)['note_id'];
    Fassung::pruefe($notizen->remindDue() === 0 && $notiz($morgen)->reminded_at === null, 'Frist noch nicht erreicht: keine');
    $db->execute("UPDATE cms_content_notes SET due_on = ? WHERE id = ?", [$heute, $morgen]);
    $db->execute("UPDATE cms_users SET role = 'member' WHERE id = ?", [$konto['bernd']]);
    $leer();
    $ohne = $notizen->remindDue();
    $db->execute("UPDATE cms_users SET role = 'admin' WHERE id = ?", [$konto['bernd']]);
    Fassung::gleich([0, [[], []], 1], [$ohne, $post(), $notizen->remindDue()], 'ohne Leserecht keine Erinnerung, mit wiederbekommenem Recht schon');
    $leer();
    $db->execute("UPDATE cms_content_notes SET reminded_at = NULL WHERE id = ?", [$morgen]);
    Hooks::doAction('cms_cron_daily');
    Fassung::gleich(1, count($post()[1]), 'der tägliche Lauf verschickt sie');
    $leer();
});

Fassung::teil('T451-17 und S451-02, -04, -05: Text, Grenzen, Personensuche', static function () use ($notizen, $notiz, $inhalt, $admin, $konto, $db, $frei, $block): void {
    $frei();
    $key = Fassung::beitrag();
    $ziel = $inhalt('post', $key->id);
    $skript = '<script>alert(1)</script> & "Zitat"';
    $id = $notizen->create($ziel, ['body' => $skript], $admin)['note_id'];
    Fassung::gleich($skript, $notiz($id)->body, 'Skript bleibt Text');
    $anderer = $inhalt('post', Fassung::beitrag()->id);
    Fassung::gleich(['not_found', 'not_found', 'not_found', 'not_found'], [$notizen->update($anderer, $id, ['body' => 'x'], $admin, 'admin')['code'], $notizen->setDone($anderer, $id, true, $admin)['code'], $notizen->delete($anderer, $id, $admin, 'admin')['code'], $notizen->create($anderer, ['parent_id' => $id, 'body' => 'x'], $admin)['code']], 'Nummer einer Notiz an einem anderen Inhalt: nicht gefunden');
    Fassung::gleich([null, null, null, null], [$notizen->access->content('kb_entry', 1, 'de'), $notizen->access->content('download', 1, 'de'), $notizen->access->content('post', $key->id, 'it'), $notizen->access->content('post', $key->id, 'fr')], 'Wissensdatenbank, Downloads, abgeschaltete Sprache, fehlende Sprachfassung: keine Notizen');

    $fehler = static fn (array $eingabe): bool => !$notizen->create($ziel, $eingabe + ['body' => 'Text'], $admin)['success'];
    $viele = [];
    for ($n = 0; $n < 11; $n++) {
        $db->execute("INSERT INTO cms_users (username, email, password, display_name, role, status) VALUES (?, ?, 'x', ?, 'admin', 'active')", ["zusatz{$n}", "zusatz{$n}@example.test", "Zusatz {$n}"]);
        $viele[] = (int) $db->lastInsertId();
    }
    Fassung::gleich([true, true, false, true, false], [$fehler(['body' => " \n "]), $fehler(['body' => str_repeat('ä', 2001)]), $fehler(['body' => str_repeat('ä', 2000)]), $fehler(['mentions' => $viele]), $fehler(['mentions' => array_slice($viele, 0, 10)])], 'Text bis 2.000 Zeichen, höchstens 10 Erwähnungen');
    Fassung::gleich([true, true, true, true, true], [$fehler(['due_on' => '2030-02-31', 'assignee' => $admin]), $fehler(['due_on' => '2030-02-03']), $fehler(['block' => '<b>xxxxx']), $fehler(['block' => 'unbekannt01']), $fehler(['block' => 'richtig0001', 'block_json' => (string) json_encode($block('anders00001', 'x'))])], 'falsches Datum, Frist ohne Person, ungültige und fremde Kennungen abgelehnt');
    $lang = $notizen->create($ziel, ['body' => 'x', 'block' => 'langer_Block', 'block_json' => (string) json_encode($block('langer_Block', str_repeat('Wort ', 200)))], $admin)['note_id'];
    Fassung::gleich(300, mb_strlen($notiz($lang)->excerpt), 'Auszug höchstens 300 Zeichen');

    $frei();
    $erfolge = 0;
    for ($n = 0; $n < 32; $n++) {
        $antwort = $notizen->create($ziel, ['body' => "Nummer {$n}"], $admin);
        $erfolge += $antwort['success'] ? 1 : 0;
    }
    Fassung::gleich([30, 'rate_limit', true], [$erfolge, $antwort['code'] ?? '', $notizen->create($ziel, ['body' => 'Anderes Konto'], $konto['bernd'])['success']], '30 Notizen in 10 Minuten je Konto');
    $frei();

    $db->execute("UPDATE cms_users SET display_name = 'geheim@example.test' WHERE id = ?", [$viele[0]]);
    $db->execute("UPDATE cms_users SET display_name = 'Zusatz 1%' WHERE id = ?", [$viele[1]]);
    $suche = static fn (string $wort, array $ziel): array => array_column($notizen->access->search($wort, $ziel), 'name');
    Fassung::gleich([[], 10, [], ['Redakteur'], [], [], ['Zusatz 1%'], ['zusatz0']], [$suche('z', $ziel), count($suche('zusatz', $ziel)), $suche('example', $ziel), $suche(' redakt ', $ziel), $suche('mitglied', $ziel), $suche('autor', $ziel), $suche('1%', $ziel), $suche('zusatz0', $ziel)], 'Suche ab 2 Zeichen, 10 Treffer, nur mit Leserecht, keine Mailadressen');
    Fassung::gleich(['id', 'name'], array_keys($notizen->access->search('redakt', $ziel)[0]), 'ein Treffer hat nur Nummer und Namen');
    Fassung::gleich([['Autor'], []], [$suche('autor', $inhalt('post', Fassung::beitrag(['author_id' => $konto['autor']])->id)), $suche('redakteur', $inhalt('post', Fassung::uebersetzung('post', 'fr')->id, 'fr'))], 'der Autor an seinem Beitrag; an der Übersetzung nur, wer übersetzen darf');
    $db->execute('DELETE FROM cms_content_notes');
    $db->execute('DELETE FROM cms_content_note_mentions');
    $db->execute("DELETE FROM cms_users WHERE username LIKE 'zusatz%'");
});

Fassung::teil('Aufgaben und Erwähnungen für die Arbeitsseite (S451-03)', static function () use ($notizen, $inhalt, $admin, $konto, $db, $frei): void {
    $frei();
    $typ = Fassung::typ()->key;
    $beitrag = $inhalt('post', Fassung::beitrag(['title' => 'Beitrag eins'])->id);
    $seite = $inhalt('page', Fassung::seite(['title' => 'Seite eins'])->id);
    $eintrag = $inhalt($typ, Fassung::eintrag(['title' => 'Eintrag eins'])->id);
    $fr = $inhalt('post', Fassung::uebersetzung('post', 'fr')->id, 'fr');
    $r = $konto['redakteur'];
    $anlegen = static fn (array $ziel, array $eingabe): int => $notizen->create($ziel, $eingabe + ['body' => 'Text'], $admin)['note_id'] ?? 0;
    $spaet = $anlegen($beitrag, ['assignee' => $r, 'due_on' => '2031-01-01']);
    $ohne = $anlegen($seite, ['assignee' => $r]);
    $frueh = $anlegen($eintrag, ['assignee' => $r, 'due_on' => '2020-01-01']);
    $fertig = $anlegen($beitrag, ['assignee' => $r]);
    $notizen->setDone($beitrag, $fertig, true, $admin);
    $erwaehnt = $anlegen($seite, ['mentions' => [$r]]);
    $antwort = $anlegen($seite, ['parent_id' => $erwaehnt, 'mentions' => [$r]]);
    $alt = $anlegen($beitrag, ['parent_id' => $fertig, 'mentions' => [$r]]);
    $db->execute('UPDATE cms_content_notes SET assignee_id = ? WHERE id = ?', [$r, $franz = $anlegen($fr, [])]);

    $ids = static fn (array $seite): array => array_column($seite['items'], 'id');
    $aufgaben = $notizen->tasksFor($r);
    Fassung::gleich([[$frueh, $spaet, $ohne], 3, 1, 1], [$ids($aufgaben), $aufgaben['total'], $aufgaben['page'], $aufgaben['pages']], 'Aufgaben nach Frist, ohne erledigte und ohne Inhalte, die das Konto nicht öffnen darf');
    Fassung::gleich([$typ, 'Eintrag eins', 'Notiz', true, '/admin/content-entries?action=edit&id=' . $eintrag['id'] . '#contentNote-' . $frueh], [$aufgaben['items'][0]['type'], $aufgaben['items'][0]['title'], $aufgaben['items'][0]['type_label'], $aufgaben['items'][0]['overdue'], $aufgaben['items'][0]['url']], 'mit Titel, Art, Frist und Verweis');
    Fassung::gleich([[$frueh, $spaet], [$ohne], 2], [$ids($notizen->tasksFor($r, 1, 2)), $ids($notizen->tasksFor($r, 2, 2)), $notizen->tasksFor($r, 2, 2)['pages']], 'seitenweise');
    Fassung::gleich([$frueh, $spaet, $ohne, $fertig], $ids($notizen->tasksFor($r, 1, 20, true)), 'auf Wunsch mit erledigten, die hinten');
    Fassung::gleich([[$antwort, $erwaehnt], [$alt, $antwort, $erwaehnt]], [$ids($notizen->mentionsFor($r)), $ids($notizen->mentionsFor($r, 1, 20, true))], 'Erwähnungen in Notizen und Antworten, neueste zuerst');
    $db->execute("UPDATE cms_users SET role = 'author' WHERE id = ?", [$r]);
    $db->execute('UPDATE cms_content_entries SET author_id = ? WHERE id = ?', [$r, $eintrag['id']]);
    Fassung::gleich([[$frueh], []], [$ids($notizen->tasksFor($r)), $ids($notizen->mentionsFor($r))], 'Recht eingeschränkt: nur noch eigene Inhalte');
    $db->execute("UPDATE cms_users SET role = 'member' WHERE id = ?", [$r]);
    Fassung::gleich(0, $notizen->tasksFor($r)['total'], 'Recht entzogen: nichts');
    $db->execute("UPDATE cms_users SET role = 'admin' WHERE id = ?", [$r]);
    $db->execute("UPDATE cms_pages SET status = 'trash' WHERE id = ?", [$seite['id']]);
    Fassung::gleich([[$frueh, $spaet, $franz], []], [$ids($notizen->tasksFor($r)), $ids($notizen->mentionsFor($r))], 'Papierkorb ausgeblendet, mit Übersetzungsrecht auch Französisch');
    $db->execute("UPDATE cms_users SET role = 'editor' WHERE id = ?", [$r]);
    Fassung::gleich(['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1], $notizen->tasksFor(0), 'ohne Konto leer');
    $db->execute('DELETE FROM cms_content_notes');
    $db->execute('DELETE FROM cms_content_note_mentions');
});

Fassung::teil('T451-10: Konto löschen', static function () use ($notizen, $inhalt, $admin, $db, $frei, $leer): void {
    $frei();
    $leer();
    $db->execute("INSERT INTO cms_users (username, email, password, display_name, role, status) VALUES ('geht', 'geht@example.test', 'x', 'Geht', 'admin', 'active')");
    $konto = (int) $db->lastInsertId();
    $notizen->create($inhalt('post', Fassung::beitrag()->id), ['body' => 'Interner Text', 'notify' => true, 'assignee' => $konto, 'mentions' => [$konto]], $admin);
    $wartend = static fn (): int => (int) $db->get_var("SELECT COUNT(*) FROM cms_mail_queue WHERE recipient = 'geht@example.test'");
    $vorher = $wartend();
    $geloescht = \CMS\Services\UserService::getInstance()->deleteUser($konto, true);
    Fassung::gleich([1, true, 0], [$vorher, $geloescht, $wartend()], 'eine noch wartende Mail mit dem Text der Notiz geht nicht mehr hinaus');
    Fassung::gleich([0, 0], [(int) $db->get_var('SELECT COUNT(*) FROM cms_content_notes WHERE ? IN (author_id, assignee_id, resolved_by)', [$konto]), (int) $db->get_var('SELECT COUNT(*) FROM cms_content_note_mentions WHERE user_id = ?', [$konto])], 'die Notiz bleibt ohne das Konto');
    $db->execute('DELETE FROM cms_content_notes');
    $leer();
});

Fassung::teil('Ohne Tabellen', static function () use ($db, $admin): void {
    $db->execute('RENAME TABLE cms_content_notes TO cms_content_notes_weg');
    try {
        $neu = new ContentNoteService();
        Fassung::gleich([false, 0, 0], [$neu->available(), $neu->remindDue(), $neu->tasksFor($admin)['total']], 'kein Fehler, nichts zu zeigen');
    } finally {
        $db->execute('RENAME TABLE cms_content_notes_weg TO cms_content_notes');
    }
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
