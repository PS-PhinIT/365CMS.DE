<?php
/** Teil von content-releases, läuft in der Testinstallation: veröffentlichte Pakete zurücknehmen, samt Aufbewahrung (T451-62, T451-63). */

declare(strict_types=1);

use CMS\Services\Content\CollaborationData;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Releases\ReleaseRunner;
use CMS\Services\Media\MediaReferenceRewriter;
use CMS\Services\UserService;

require __DIR__ . '/helfer.php';

$db = Fassung::db();
new PostsModule();
Pakete::hoere();
(new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, 60000);

/** Öffentlicher Stand ohne die Zeiten, die jedes Speichern setzt; leer ist leer, Leerzeichen am Ende zählen nicht. @param list<DraftKey> $inhalte @return list<array<string, mixed>> */
$oeffentlich = static fn (array $inhalte): array => array_map(static fn (DraftKey $key): array => array_map(static fn (mixed $wert): mixed => is_string($wert) ? trim($wert) : $wert ?? '', array_diff_key(Fassung::zeile($key), ['updated_at' => 1, 'content_updated_at' => 1, 'updated_by' => 1])), $inhalte);
$zurueck = static fn (int $id, string $konto = 'admin'): array => Pakete::dienst()->revert($id, Fassung::als($konto));
/** Gründe je Eintrag. @return list<string> */
$gruende = static function (int $id, string $konto = 'admin'): array {
    $nutzer = Fassung::als($konto);
    $bericht = Pakete::dienst()->checkRevert((array) Pakete::dienst()->find($id), $nutzer);

    return $bericht === null ? ['frist'] : array_merge(...array_map(static fn (array $eintrag): array => array_column($eintrag['blocks'], 'text'), array_values($bericht['items'])));
};
/** Alle Arten von Einträgen: drei neue, vier mit Arbeitsfassung, vier zum Zurückziehen. @return list<DraftKey> */
$paket = static function (): array {
    Fassung::als('admin');
    $neu = [Fassung::inhalt('post', ['status' => 'draft', 'published_at' => null]), Fassung::inhalt('content_entry', ['status' => 'draft', 'published_at' => null]), Fassung::inhalt('post/fr', ['status' => 'draft'])];
    $fassungen = [Fassung::inhalt('post'), Fassung::inhalt('page'), Fassung::inhalt('content_entry'), Fassung::inhalt('page/fr')];
    $weg = [Fassung::inhalt('post'), Fassung::inhalt('page'), Fassung::inhalt('content_entry'), Fassung::inhalt('post/fr')];

    return [...$neu, ...$fassungen, ...$weg];
};
$starte = static function (array $inhalte): int {
    foreach (array_slice($inhalte, 3, 4) as $n => $key) {
        Pakete::fassung($key, "Neuer Titel {$n}");
    }
    $id = Pakete::paket(array_slice($inhalte, 0, 7));
    Pakete::nimm($id, array_slice($inhalte, 7), 'unpublish');
    $antwort = Pakete::veroeffentliche($id);
    Fassung::pruefe($antwort['success'], 'Paket veröffentlicht', $antwort);

    return $id;
};

Fassung::teil('T451-62 Zurücknehmen ohne Änderung', static function () use ($paket, $starte, $oeffentlich, $zurueck, $gruende): void {
    $inhalte = $paket();
    $vorher = $oeffentlich($inhalte);
    $id = $starte($inhalte);
    $neu = $oeffentlich($inhalte);
    Fassung::pruefe($vorher !== $neu, 'das Paket hat etwas geändert');
    Fassung::gleich([], $gruende($id), 'nichts spricht dagegen');
    Pakete::$ereignisse = [];
    $antwort = $zurueck($id);
    Fassung::pruefe($antwort['success'], 'zurückgenommen', $antwort);
    $nachher = $oeffentlich($inhalte);
    foreach ($inhalte as $n => $key) {
        Fassung::gleich([], array_diff_assoc(array_map(json_encode(...), $nachher[$n]), array_map(json_encode(...), $vorher[$n])), "Inhalt {$n} ({$key->type}{$key->locale}) steht wie vorher");
    }
    foreach (array_slice($inhalte, 3, 4) as $n => $key) {
        $fassung = ContentDraftService::getInstance()->find($key);
        Fassung::gleich("Neuer Titel {$n}", $fassung?->fields['title'] ?? null, "zurückgenommener Text ist Arbeitsfassung ({$key->type}{$key->locale})");
        Fassung::gleich('draft', $fassung?->status, 'zum Weiterarbeiten');
    }
    $release = Pakete::dienst()->find($id);
    Fassung::pruefe($release['status'] === 'reverted' && $release['reverted_at'] !== null && $release['reverted_by'] === Fassung::als('admin'), 'Zustand, Zeit, Konto', $release);
    Fassung::gleich(1, count(array_keys(Pakete::$ereignisse, "cms_release_reverted:{$id}", true)), 'ein Ereignis für das Paket');
    Fassung::pruefe(in_array("status:post:{$inhalte[0]->id}:published>draft", Pakete::$ereignisse, true) && in_array("status:post:{$inhalte[7]->id}:draft>published", Pakete::$ereignisse, true) && in_array("fassung:page:{$inhalte[4]->id}", Pakete::$ereignisse, true), 'Ereignisse der Inhalte', Pakete::$ereignisse);
    Fassung::gleich([0, 0], [Pakete::zahl('SELECT COUNT(*) FROM cms_content_release_items WHERE release_id = ? AND announced_at IS NULL', [$id]), Pakete::zahl('SELECT COUNT(*) FROM cms_content_release_items WHERE release_id = ? AND before_json IS NOT NULL', [$id])], 'nichts offen, kein alter Stand mehr gespeichert');
    Fassung::gleich('revert_not_published', $zurueck($id)['code'], 'ein zweites Mal geht nicht');

    // Der zurückgenommene Text lässt sich wieder veröffentlichen, auch in einem neuen Paket.
    Fassung::als('admin');
    $zweites = Pakete::paket(array_slice($inhalte, 3, 4));
    Fassung::pruefe(Pakete::veroeffentliche($zweites)['success'], 'in einem neuen Paket wieder veröffentlicht');
    Fassung::gleich(array_slice(array_column($neu, 'title'), 3, 4), array_slice(array_column($oeffentlich($inhalte), 'title'), 3, 4), 'mit dem neuen Text');
});

Fassung::teil('T451-62 Gesperrte Rücknahme', static function () use ($db, $paket, $starte, $oeffentlich, $zurueck, $gruende): void {
    $inhalte = $paket();
    $id = $starte($inhalte);
    $stand = $oeffentlich($inhalte);
    $pruefe = static function (string $fall, string $grund) use ($id, $inhalte, $gruende, $zurueck, $oeffentlich): void {
        $vorher = $oeffentlich($inhalte);
        $liste = $gruende($id);
        $antwort = $zurueck($id);
        Fassung::pruefe(count($liste) === 1 && str_contains($liste[0], $grund), "{$fall}: Grund", $liste);
        Fassung::gleich([false, 'published', true], [$antwort['success'], Pakete::status($id), $vorher === $oeffentlich($inhalte)], "{$fall}: nichts geändert");
    };
    $db->execute("UPDATE cms_pages SET title = 'Von Hand' WHERE id = ?", [$inhalte[4]->id]);
    $pruefe('geändert', 'Seit dem Paket geändert');
    $db->execute('UPDATE cms_pages SET title = ? WHERE id = ?', [$stand[4]['title'], $inhalte[4]->id]);
    Fassung::gleich([], $gruende($id), 'Änderung zurückgesetzt: wieder möglich');
    $db->execute("UPDATE cms_posts SET status = 'draft' WHERE id = ?", [$inhalte[0]->id]);
    $pruefe('anderer Status', 'Seit dem Paket geändert');
    $db->execute("UPDATE cms_posts SET status = 'published' WHERE id = ?", [$inhalte[0]->id]);
    Pakete::fassung($inhalte[3], 'Schon weiter');
    $pruefe('neue Arbeitsfassung', 'Arbeitsfassung');
    Fassung::gleich('Schon weiter', ContentDraftService::getInstance()->find($inhalte[3])?->fields['title'], 'die neue Arbeitsfassung bleibt');
    ContentDraftService::getInstance()->discard($inhalte[3], Fassung::als('admin'));
    $anderes = Pakete::paket([$inhalte[7]], 'publish', 'Nachfolger');
    $pruefe('in einem anderen Paket', 'Nachfolger');
    Pakete::dienst()->delete($anderes, 1);
    $db->execute("UPDATE cms_posts SET status = 'trash' WHERE id = ?", [$inhalte[0]->id]);
    $pruefe('Papierkorb', 'Papierkorb');
    $db->execute("UPDATE cms_posts SET status = 'published' WHERE id = ?", [$inhalte[0]->id]);
    // Der Planer darf Pakete verwalten, aber nicht veröffentlichen.
    Fassung::pruefe($gruende($id, 'planer') !== [] && !$zurueck($id, 'planer')['success'] && $stand === $oeffentlich($inhalte), 'ohne Recht am Inhalt gesperrt', $gruende($id, 'planer'));

    $adresse = Fassung::zeile($inhalte[3]);
    foreach ([30 => true, 31 => false] as $tage => $moeglich) {
        $db->execute('UPDATE cms_content_releases SET published_at = ? WHERE id = ?', [date('Y-m-d H:i:s', (int) strtotime("-{$tage} days") + ($moeglich ? 60 : 0)), $id]);
        Fassung::gleich($moeglich ? [] : ['frist'], $gruende($id), "nach {$tage} Tagen");
    }
    Fassung::gleich(['revert_expired', 'published'], [$zurueck($id)['code'], Pakete::status($id)], 'Frist vorbei');
    Fassung::pruefe(CollaborationData::countUndoDue($db) >= 11 && CollaborationData::pruneUndo($db) >= 11, 'Aufbewahrung findet die Einträge');
    Fassung::gleich(0, Pakete::zahl('SELECT COUNT(*) FROM cms_content_release_items WHERE release_id = ? AND before_json IS NOT NULL', [$id]), 'Aufbewahrung löscht den früheren Stand');
    $db->execute('UPDATE cms_content_releases SET published_at = ? WHERE id = ?', [date('Y-m-d H:i:s'), $id]);
    Fassung::gleich(array_fill(0, 11, 'Der frühere Stand ist nicht mehr gespeichert.'), $gruende($id), 'ohne früheren Stand keine Rücknahme');
    Fassung::pruefe($adresse === Fassung::zeile($inhalte[3]), 'Inhalt unberührt');
});

Fassung::teil('T451-62 Alles oder nichts', static function () use ($db, $paket, $starte, $oeffentlich, $zurueck): void {
    $inhalte = $paket();
    $vorher = $oeffentlich($inhalte);
    $id = $starte($inhalte);
    $neu = $oeffentlich($inhalte);
    foreach ([['posts', 0], ['pages', 4], ['content_entries', 5], ['content_translations', 6], ['content_translations', 10]] as [$tabelle, $n]) {
        $spalte = $tabelle === 'content_translations' ? 'entity_id' : 'id';
        $db->getPdo()->exec("CREATE TRIGGER cms_stoerung BEFORE UPDATE ON cms_{$tabelle} FOR EACH ROW BEGIN IF NEW.{$spalte} = {$inhalte[$n]->id} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Platte voll'; END IF; END");
        $antwort = $zurueck($id);
        $db->getPdo()->exec('DROP TRIGGER cms_stoerung');
        Fassung::gleich([false, 'revert_failed', 'published', true, 0], [$antwort['success'], $antwort['code'], Pakete::status($id), $neu === $oeffentlich($inhalte), count(array_filter(array_map(static fn (DraftKey $key) => Fassung::fassung($key), $inhalte)))], "Fehler bei {$tabelle}: nichts zurückgenommen, keine Arbeitsfassung");
    }
    GestoertesPdo::setzeEin();
    GestoertesPdo::$vor = static function (GestoertesPdo $pdo, string $sql): void {
        if (preg_match('/^\s*UPDATE cms_content_entries/i', $sql)) {
            GestoertesPdo::$vor = null;
            $pdo->deadlock();
        }
    };
    GestoertesPdo::$anweisungen = [];
    $antwort = $zurueck($id);
    Fassung::pruefe($antwort['success'], 'Deadlock: wiederholt', $antwort);
    Fassung::gleich($vorher, $oeffentlich($inhalte), 'alles steht wie vorher');
    Fassung::gleich([], array_values(array_filter(GestoertesPdo::$anweisungen, static fn (string $sql): bool => preg_match('/^\s*(CREATE|ALTER|DROP|RENAME|TRUNCATE|LOCK)/i', $sql) === 1)), 'keine Schemaänderung in der Transaktion');
});

Fassung::teil('Mit Freigabestufen zurücknehmen', static function () use ($zurueck): void {
    Stufen::richteEin(Stufen::EINE);
    $seite = Stufen::fassung(Fassung::inhalt('page'), ['title' => 'Geprüft']);
    $alt = Pakete::zeile($seite)['title'];
    Fassung::als('admin');
    $id = Pakete::paket([$seite]);
    Stufen::gibFrei($seite, 'chef');
    Fassung::als('admin');
    Fassung::pruefe(Pakete::veroeffentliche($id)['success'], 'veröffentlicht');
    $antwort = $zurueck($id);
    Fassung::gleich([true, $alt, 'Geprüft'], [$antwort['success'], Pakete::zeile($seite)['title'], ContentDraftService::getInstance()->find($seite)?->fields['title']], 'der Stand davor war schon geprüft und braucht keine neue Freigabe');
    Fassung::als('admin');
    Fassung::gleich(['block:approval'], Pakete::gruende(Pakete::paket([$seite])), 'der zurückgenommene Text braucht eine neue');
    Stufen::richteEin([]);
});

Fassung::teil('T451-63 Nach WebP-Umwandlung und Löschung des Autors', static function () use ($db, $zurueck, $gruende): void {
    $bild = static fn (string $datei): string => json_encode(['blocks' => [['type' => 'image', 'data' => ['file' => ['url' => "/uploads/pakete/{$datei}"], 'caption' => '']]]], JSON_UNESCAPED_SLASHES);
    $db->execute("INSERT INTO cms_users (username, email, password, display_name, role, status) VALUES ('weg', 'weg@example.com', 'x', 'Weg', 'editor', 'active')");
    $autor = (int) $db->get_var("SELECT id FROM cms_users WHERE username = 'weg'");
    Fassung::als('admin');
    $beitrag = Fassung::inhalt('post', ['author_id' => $autor, 'content' => $bild('alt.jpg')]);
    $neuer = Fassung::inhalt('post', ['author_id' => $autor, 'status' => 'draft', 'published_at' => null, 'content' => $bild('alt.jpg')]);
    Pakete::fassung($beitrag, 'Mit neuem Bild', 'admin', ['content' => $bild('neu.jpg')]);
    $id = Pakete::paket([$beitrag, $neuer]);
    Fassung::pruefe(Pakete::veroeffentliche($id)['success'], 'veröffentlicht');

    $umsteller = new MediaReferenceRewriter($db);
    foreach (['alt', 'neu'] as $name) {
        $zeilen = $umsteller->buildIndex()['rows']["{$name}.jpg"] ?? [];
        $umsteller->rewrite("pakete/{$name}.jpg", "pakete/{$name}.webp", $zeilen);
    }
    Fassung::pruefe(str_contains((string) Fassung::zeile($beitrag)['content'], 'neu.webp'), 'öffentlicher Text umgestellt', Fassung::zeile($beitrag)['content']);
    Fassung::gleich([], $gruende($id), 'Umwandlung ist keine Änderung');
    $db->execute("UPDATE cms_posts SET title = 'Von Hand' WHERE id = ?", [$neuer->id]);
    $umsteller->rewrite('pakete/alt.webp', 'pakete/alt.avif', $umsteller->buildIndex()['rows']['alt.webp'] ?? []);
    Fassung::gleich(['Seit dem Paket geändert.'], $gruende($id), 'eine echte Änderung bleibt eine, auch nach einer weiteren Umwandlung');
    $zweites = Fassung::inhalt('post', ['author_id' => $autor, 'content' => $bild('drei.jpg')]);
    Pakete::fassung($zweites, 'Nochmal', 'admin', ['content' => $bild('vier.jpg')]);
    $id = Pakete::paket([$zweites]);
    Pakete::veroeffentliche($id);
    foreach (['drei', 'vier'] as $name) {
        $umsteller->rewrite("pakete/{$name}.jpg", "pakete/{$name}.webp", $umsteller->buildIndex()['rows']["{$name}.jpg"] ?? []);
    }
    // Legt die Tabelle der Datenschutzanfragen an.
    require_once CORE_PATH . '../admin/modules/legal/PrivacyRequestsModule.php';
    new PrivacyRequestsModule();
    $geloescht = UserService::getInstance()->deleteUser($autor, true);
    Fassung::pruefe($geloescht === true, 'Konto gelöscht', $geloescht);
    // Die Redaktion hat den Beitrag einem anderen Konto zugeordnet.
    $db->execute('UPDATE cms_posts SET author_id = 1 WHERE id = ?', [$zweites->id]);
    Fassung::gleich([], $gruende($id), 'ein anderer Autor ist keine Änderung');
    $antwort = $zurueck($id);
    Fassung::pruefe($antwort['success'], 'zurückgenommen', $antwort);
    $zeile = Fassung::zeile($zweites);
    $fassung = ContentDraftService::getInstance()->find($zweites);
    Fassung::pruefe(str_contains((string) $zeile['content'], 'drei.webp') && !str_contains((string) $zeile['content'], '.jpg'), 'alter Text mit dem neuen Pfad', $zeile['content']);
    Fassung::pruefe(str_contains(json_encode($fassung?->fields, JSON_UNESCAPED_SLASHES), 'vier.webp'), 'Arbeitsfassung ebenso', $fassung?->fields);
    Fassung::gleich(1, (int) $zeile['author_id'], 'kein gelöschter Autor zurück');
});

Stufen::ausgabe();
