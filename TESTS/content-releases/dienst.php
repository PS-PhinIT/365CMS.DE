<?php
/** Teil von content-releases, läuft in der Testinstallation: Veröffentlichen, Zurückziehen, Fehler, Nacharbeit (T451-47 bis T451-50, T451-52, T451-55, T451-70). */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Content\ContentLock;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Releases\ReleaseRunner;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\Content\Types\ContentEntryService;

require __DIR__ . '/helfer.php';

$db = Fassung::db();
// Legt beim ersten Aufruf die mitgelieferten Kategorien an.
new PostsModule();
Pakete::hoere();

Fassung::teil('Ohne Pakete', static function () use ($db): void {
    $beitrag = Fassung::inhalt('post', ['status' => 'draft']);
    Fassung::gleich([false, null, null, []], [ReleaseService::isUsed(), Pakete::dienst()->holding('post', $beitrag->id), Pakete::dienst()->saveRefusal('post', $beitrag->id, 'draft', null, 'published', null), Pakete::dienst()->holdingMany('post', [$beitrag->id])], 'nichts gesperrt');
    $frage = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value;
    $vorher = $frage();
    Pakete::dienst()->refusal('post', $beitrag->id);
    Pakete::dienst()->saveRefusal('post', $beitrag->id, 'draft', null, 'published', null);
    Fassung::gleich($vorher + 1, $frage(), 'keine Abfrage');
});

Fassung::teil('T451-47 Ein Zeitpunkt für alle', static function () use ($db): void {
    $vier = Pakete::vier();
    $id = Pakete::paket($vier);
    Fassung::gleich([], Pakete::gruende($id), 'Prüfung ohne Gründe');
    Pakete::$ereignisse = [];
    $start = date('Y-m-d H:i:s');
    $antwort = Pakete::veroeffentliche($id);
    Fassung::pruefe($antwort['success'], 'veröffentlicht', $antwort);
    $paket = Pakete::dienst()->find($id);
    $moment = (string) $paket['published_at'];
    Fassung::pruefe($paket['status'] === 'published' && $moment >= $start && $paket['attempts'] === 1 && $paket['published_by'] === Fassung::als('admin'), 'Zustand, Zeitpunkt, Konto', $paket);
    $zeilen = array_map(Pakete::zeile(...), $vier);
    Fassung::gleich(array_fill(0, 4, ['published', $moment]), array_map(static fn (array $zeile): array => [$zeile['status'], $zeile['updated_at']], $zeilen), 'alle öffentlich, gleiches Änderungsdatum');
    Fassung::gleich([$moment, null, $moment, $moment], array_column($zeilen, 'published_at'), 'neue Inhalte erscheinen zum selben Zeitpunkt; eine Seite, die schon öffentlich war, behält ihr Datum');
    Fassung::gleich('Neue Seite', $zeilen[1]['title'], 'Arbeitsfassung übernommen');
    Fassung::gleich(null, Fassung::fassung($vier[1]), 'Arbeitsfassung erledigt');
    sort(Pakete::$ereignisse);
    $soll = ["cms_release_published:{$id}", "fassung:page:{$vier[1]->id}", "sprache:post:{$vier[3]->id}:fr", "status:notiz:{$vier[2]->id}:draft>published", "status:post:{$vier[0]->id}:draft>published"];
    sort($soll);
    Fassung::gleich($soll, Pakete::$ereignisse, 'jede Folgeaktion einmal');
    Fassung::gleich([4, 0], [Pakete::zahl('SELECT COUNT(*) FROM cms_content_release_items WHERE release_id = ? AND announced_at IS NOT NULL AND before_json IS NOT NULL AND after_version IS NOT NULL', [$id]), Pakete::zahl('SELECT COUNT(*) FROM cms_content_release_items WHERE release_id = ? AND open_key IS NOT NULL', [$id])], 'Einträge erledigt, Inhalte frei');
    Fassung::gleich('already_published', Pakete::veroeffentliche($id)['code'], 'ein zweites Mal geht nicht');
    Fassung::gleich('{"published":4,"unpublished":0}', $paket['result_json'], 'Ergebnis nur mit Zahlen');
    Fassung::pruefe(in_array('published', Pakete::verlauf($vier[0]), true) || in_array('approved', Pakete::verlauf($vier[0]), true) || Pakete::verlauf($vier[0]) === [], 'Verlauf lesbar', Pakete::verlauf($vier[0]));
});

Fassung::teil('Zurückziehen', static function (): void {
    $inhalte = [Fassung::inhalt('post'), Fassung::inhalt('page'), Fassung::inhalt('content_entry'), Fassung::inhalt('page/fr')];
    $neu = Fassung::inhalt('post', ['status' => 'draft']);
    $id = Pakete::paket($inhalte, 'unpublish');
    Pakete::nimm($id, [$neu]);
    Pakete::$ereignisse = [];
    $antwort = Pakete::veroeffentliche($id);
    Fassung::pruefe($antwort['success'], 'veröffentlicht', $antwort);
    Fassung::gleich(['draft', 'draft', 'draft', 'draft', 'published'], array_map(static fn (DraftKey $key): string => Pakete::zeile($key)['status'], [...$inhalte, $neu]), 'vier Entwürfe, ein neuer Beitrag');
    Fassung::gleich('{"published":1,"unpublished":4}', Pakete::dienst()->find($id)['result_json'], 'Ergebnis');
    Fassung::pruefe(in_array("status:post:{$inhalte[0]->id}:published>draft", Pakete::$ereignisse, true), 'Ereignis „published>draft“', Pakete::$ereignisse);
    Fassung::gleich(['block:nothing'], Pakete::gruende(Pakete::paket([$inhalte[0]], 'unpublish')), 'was nicht öffentlich ist, lässt sich nicht zurückziehen');
});

Fassung::teil('T451-48 Fehler in der Transaktion', static function () use ($db): void {
    $vorbereitet = static function (): array {
        $inhalte = [...Pakete::vier(), Fassung::inhalt('post')];
        $id = Pakete::paket(array_slice($inhalte, 0, 4));
        Pakete::nimm($id, [$inhalte[4]], 'unpublish');

        return [$id, $inhalte, array_map(Pakete::zeile(...), $inhalte)];
    };
    foreach ([['posts', 0], ['pages', 1], ['content_entries', 2], ['content_translations', 3], ['posts', 4]] as [$tabelle, $nummer]) {
        [$id, $inhalte, $vorher] = $vorbereitet();
        $spalte = $tabelle === 'content_translations' ? 'entity_id' : 'id';
        $db->getPdo()->exec("CREATE TRIGGER cms_stoerung BEFORE UPDATE ON cms_{$tabelle} FOR EACH ROW BEGIN IF NEW.{$spalte} = {$inhalte[$nummer]->id} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Platte voll'; END IF; END");
        Pakete::$ereignisse = [];
        $antwort = Pakete::veroeffentliche($id);
        $db->getPdo()->exec('DROP TRIGGER cms_stoerung');
        Fassung::gleich([false, $vorher, 'failed', ["cms_release_failed:{$id}"]], [$antwort['success'], array_map(Pakete::zeile(...), $inhalte), Pakete::status($id), Pakete::$ereignisse], 'Fehler beim Eintrag ' . ($nummer + 1) . ': nichts veröffentlicht, fehlgeschlagen');
        Fassung::pruefe(!str_contains(json_encode($antwort, JSON_UNESCAPED_UNICODE) . Pakete::dienst()->find($id)['last_error'], 'Platte'), 'Meldung ohne Angaben aus der Datenbank', $antwort);
    }
    // Nach dem Fehlschlag: Die Inhalte sind frei, das Paket lässt sich wieder öffnen und veröffentlichen.
    Fassung::gleich(null, Pakete::dienst()->holding('post', $inhalte[0]->id), 'Inhalte sind frei');
    Fassung::gleich('is_failed', Pakete::veroeffentliche($id)['code'], 'fehlgeschlagene Pakete laufen nicht von selbst wieder');
    Fassung::pruefe(Pakete::dienst()->reopen($id, 1)['success'] && Pakete::veroeffentliche($id)['success'], 'wieder geöffnet und veröffentlicht');

    GestoertesPdo::setzeEin();
    [$id, $inhalte, $vorher] = $vorbereitet();
    GestoertesPdo::$vorCommit = static function (): void {
        GestoertesPdo::$vorCommit = null;
        throw new PDOException('Commit gescheitert');
    };
    // Der erste Commit eines Laufs ist der des Pakets.
    $antwort = Pakete::veroeffentliche($id);
    GestoertesPdo::$vorCommit = null;
    Fassung::gleich([false, $vorher, 'failed'], [$antwort['success'], array_map(Pakete::zeile(...), $inhalte), Pakete::status($id)], 'Fehler beim Commit: nichts veröffentlicht, fehlgeschlagen');

    [$id, $inhalte, $vorher] = $vorbereitet();
    GestoertesPdo::$vorCommit = static fn (GestoertesPdo $pdo) => $pdo->trenne();
    $antwort = Pakete::veroeffentliche($id);
    GestoertesPdo::setzeEin();
    Fassung::gleich([false, $vorher, 'draft', 1], [$antwort['success'], array_map(Pakete::zeile(...), $inhalte), Pakete::status($id), Pakete::dienst()->find($id)['attempts']], 'Verbindung weg: nichts veröffentlicht, neuer Versuch möglich');
    Fassung::pruefe(Pakete::veroeffentliche($id)['success'], 'der neue Versuch gelingt');

    // Die Antwort auf den Commit geht verloren, der Commit selbst gelang.
    [$id] = $vorbereitet();
    GestoertesPdo::$nachCommit = static function (): void {
        GestoertesPdo::$nachCommit = null;
        throw new PDOException('Antwort verloren');
    };
    $antwort = Pakete::veroeffentliche($id);
    Fassung::gleich([true, 'published', 0], [$antwort['success'], Pakete::status($id), Pakete::zahl('SELECT COUNT(*) FROM cms_content_release_items WHERE release_id = ? AND announced_at IS NULL', [$id])], 'verlorene Antwort: erkannt und abgeschlossen');
});

Fassung::teil('T451-49 Deadlock', static function () use ($db): void {
    GestoertesPdo::setzeEin();
    foreach (['posts', 'page_revisions', 'content_translation_revisions', 'content_entry_revisions', 'content_release_items'] as $tabelle) {
        $inhalte = [...array_map(static fn (string $art): DraftKey => Pakete::fassung(Fassung::inhalt($art), 'Nach dem Deadlock'), ['post', 'page', 'content_entry', 'post/fr'])];
        $id = Pakete::paket($inhalte);
        $mal = 0;
        GestoertesPdo::$vor = static function (GestoertesPdo $pdo, string $sql) use ($tabelle, &$mal): void {
            if ($mal === 0 && preg_match("/^\s*(?:INSERT(?: IGNORE)? INTO|UPDATE) `?cms_{$tabelle}`?\s/i", $sql)) {
                $mal++;
                $pdo->deadlock();
            }
        };
        Pakete::$ereignisse = [];
        $antwort = Pakete::veroeffentliche($id);
        GestoertesPdo::$vor = null;
        Fassung::gleich([1, true], [$mal, $antwort['success']], "{$tabelle}: wiederholt und veröffentlicht");
        Fassung::gleich([array_fill(0, 4, 'Nach dem Deadlock'), 6], [array_map(static fn (DraftKey $key): string => Pakete::zeile($key)['title'], $inhalte), count(Pakete::$ereignisse)], "{$tabelle}: alle vollständig, jede Folgeaktion einmal");
    }
    // Jede schreibende Anweisung der Transaktion einmal auf Dauer stören: Es darf nichts stehen bleiben.
    $neu = static function (): array {
        $inhalte = [...Pakete::vier(), Pakete::fassung(Fassung::inhalt('post'), 'Nicht sichtbar', felder: ['slug' => 'umzug-' . uniqid(), 'tags' => 'Umzug']), Pakete::fassung(Fassung::inhalt('content_entry'), 'Nicht sichtbar'), Pakete::fassung(Fassung::inhalt('page/fr'), 'Nicht sichtbar')];

        return [Pakete::paket($inhalte), $inhalte, array_map(Pakete::stand(...), $inhalte)];
    };
    $schreibt = static fn (string $sql): bool => preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $sql) === 1;
    [$id] = $neu();
    GestoertesPdo::$anweisungen = [];
    $anzahl = 0;
    GestoertesPdo::$nachCommit = static function () use ($schreibt, &$anzahl): void {
        // Spätere Transaktionen gehören zur Nacharbeit, etwa Weiterleitungen.
        $anzahl = $anzahl ?: count(array_filter(GestoertesPdo::$anweisungen, $schreibt));
    };
    Fassung::pruefe(Pakete::veroeffentliche($id)['success'], 'ungestört veröffentlicht');
    GestoertesPdo::$nachCommit = null;
    Fassung::pruefe($anzahl > 20, 'schreibende Anweisungen gefunden', $anzahl);
    $halb = [];
    foreach (range(1, $anzahl) as $stelle) {
        [$id, $inhalte, $vorher] = $neu();
        $n = 0;
        $gestoert = '';
        GestoertesPdo::$vor = static function (GestoertesPdo $pdo, string $sql) use ($schreibt, $stelle, &$n, &$gestoert): void {
            if ($schreibt($sql) && ($gestoert === '' ? ++$n === $stelle : $sql === $gestoert)) {
                $gestoert = $sql;
                $pdo->deadlock();
            }
        };
        $antwort = Pakete::veroeffentliche($id);
        GestoertesPdo::$vor = null;
        if ($antwort['success'] || array_map(Pakete::stand(...), $inhalte) !== $vorher) {
            $halb[] = "{$stelle}: " . mb_substr(trim((string) preg_replace('/\s+/', ' ', $gestoert)), 0, 120);
        }
    }
    Fassung::gleich([], $halb, 'nach jedem dauerhaften Deadlock steht alles wie zuvor');

    // Vorher fing der Dienst für Ablaufdaten den Fehler ab, weil die Transaktion danach schon weg war.
    $seite = Fassung::inhalt('page');
    $gemeldet = false;
    GestoertesPdo::$vor = static function (GestoertesPdo $pdo): void {
        GestoertesPdo::$vor = null;
        $pdo->deadlock();
    };
    $db->getPdo()->beginTransaction();
    try {
        CMS\Services\Content\ContentExpiryService::instance()->saveDates('page', $seite->id, null, null);
    } catch (PDOException) {
        $gemeldet = true;
    }
    Fassung::gleich(true, $gemeldet, 'Ablaufdatum speichern meldet den Deadlock');

    // Ein Deadlock, den unterwegs jemand verschluckt: Der Lauf merkt, dass seine Transaktion fehlt, und beginnt von vorn.
    $inhalte = [Fassung::inhalt('post', ['status' => 'draft']), Fassung::inhalt('page', ['status' => 'draft'])];
    $id = Pakete::paket($inhalte);
    GestoertesPdo::$vor = static function (GestoertesPdo $pdo, string $sql): void {
        if (preg_match('/^\s*UPDATE cms_content_release_items/i', $sql)) {
            GestoertesPdo::$vor = null;
            $pdo->exec('ROLLBACK');
        }
    };
    $antwort = Pakete::veroeffentliche($id);
    GestoertesPdo::$vor = null;
    $zeiten = array_column(array_map(Pakete::zeile(...), $inhalte), 'published_at');
    Fassung::gleich([true, 1], [$antwort['success'], count(array_unique($zeiten))], 'verschluckter Abbruch: wiederholt, ein Zeitpunkt');
});

Fassung::teil('T451-51 Belegte Sperre und abgebrochene Läufe', static function () use ($db): void {
    $beitrag = Fassung::inhalt('post', ['status' => 'draft']);
    $id = Pakete::paket([$beitrag]);
    $andere = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME, DB_USER, DB_PASS);
    $andere->prepare('SELECT GET_LOCK(?, 1)')->execute([ContentLock::name($beitrag->lockKey())]);
    foreach (range(1, 3) as $mal) {
        $antwort = (new ReleaseRunner($db))->run($id, Fassung::als('admin'), null, 0);
        Fassung::gleich(['busy', 'draft', 0], [$antwort['code'], Pakete::status($id), Pakete::dienst()->find($id)['attempts']], "belegt, Versuch {$mal}: nicht gezählt");
    }
    $andere->prepare('SELECT RELEASE_LOCK(?)')->execute([ContentLock::name($beitrag->lockKey())]);
    $db->execute('UPDATE cms_content_releases SET attempts = 3 WHERE id = ?', [$id]);
    $antwort = Pakete::veroeffentliche($id);
    Fassung::gleich([false, 'failed', 'draft'], [$antwort['success'], Pakete::status($id), Pakete::zeile($beitrag)['status']], 'nach drei Läufen ohne Ergebnis fehlgeschlagen');
});

Fassung::teil('T451-55 Inhalte werden wieder frei', static function (): void {
    Stufen::richteEin(Stufen::EINE, 'post');
    foreach (['gelöscht', 'entfernt', 'fehlgeschlagen'] as $fall) {
        foreach (['veröffentlichen', 'zurückgeben'] as $danach) {
            $beitrag = Stufen::eingereicht('post');
            Fassung::als('admin');
            $id = Pakete::paket([$beitrag]);
            $frei = Stufen::gibFrei($beitrag, 'chef');
            Fassung::gleich([true, 'pending'], [$frei['success'], Pakete::zeile($beitrag)['status']], "{$fall}: freigegeben, wartet auf das Paket");
            $stand = CMS\Services\Content\Approval\ApprovalRunService::getInstance()->version('post', $beitrag->id);
            $runs = CMS\Services\Content\Approval\ApprovalRunService::getInstance();
            Fassung::pruefe(!$runs->publishApproved('post', $beitrag->id, Fassung::als('chef'), $stand)['success'], "{$fall}: einzeln gesperrt");
            Fassung::als('admin');
            match ($fall) {
                'gelöscht' => Pakete::dienst()->delete($id, 1),
                'entfernt' => Pakete::dienst()->remove($id, array_column(Pakete::dienst()->items($id), 'id')),
                default => (static function () use ($id): void {
                    Fassung::db()->execute("UPDATE cms_content_releases SET status = 'scheduled', scheduled_at = ?, scheduled_by = ? WHERE id = ?", [date('Y-m-d H:i:s', time() - 60), Fassung::als('admin'), $id]);
                    Fassung::db()->execute("INSERT INTO cms_content_release_items (release_id, content_type, content_id, locale, action, sort_order, open_key) VALUES (?, 'post', 999999, '', 'publish', 9, 'post:999999:')", [$id]);
                    Fassung::gleich([1, 'failed'], [(new ReleaseRunner(Fassung::db()))->runDue(), Pakete::status($id)], 'ein geplantes Paket, das nicht erscheinen kann, schlägt fehl');
                })(),
            };
            $stand = $runs->version('post', $beitrag->id);
            $antwort = $danach === 'veröffentlichen' ? $runs->publishApproved('post', $beitrag->id, Fassung::als('chef'), $stand) : $runs->returnToAuthor('post', $beitrag->id, Fassung::als('chef'), 'Bitte kürzen');
            Fassung::gleich([true, $danach === 'veröffentlichen' ? 'published' : 'draft'], [$antwort['success'], Pakete::zeile($beitrag)['status']], "{$fall}: danach lässt er sich {$danach}");
        }
    }
    Stufen::richteEin([], 'post');
});

Fassung::teil('Mit Freigabestufen', static function (): void {
    Stufen::richteEin(Stufen::EINE);
    $inhalte = [Stufen::eingereicht('post'), Stufen::fassung(Fassung::inhalt('page'), ['title' => 'Geprüft']), Stufen::eingereicht('content_entry')];
    Fassung::als('admin');
    $id = Pakete::paket($inhalte);
    Fassung::gleich(array_fill(0, 3, 'block:approval'), Pakete::gruende($id), 'ohne Freigabe gesperrt, auch für Admins');
    foreach ($inhalte as $inhalt) {
        Stufen::gibFrei($inhalt, 'chef');
    }
    Fassung::gleich([], Pakete::gruende($id), 'nach der Freigabe bereit');
    $antwort = Pakete::veroeffentliche($id, 'chef');
    Fassung::pruefe($antwort['success'], 'veröffentlicht', $antwort);
    Fassung::gleich([['published', 'published', 'published'], ['published', 'published', 'published']], [array_map(static fn (DraftKey $key): string => Pakete::zeile($key)['status'], $inhalte), array_map(static fn (DraftKey $key): string => (string) Stufen::durchlauf($key)['status'], $inhalte)], 'Inhalte und Durchläufe');
    Fassung::gleich('Geprüft', Pakete::zeile($inhalte[1])['title'], 'freigegebene Fassung');
    Stufen::richteEin([]);
});

Fassung::teil('T451-70 Hundert Einträge', static function () use ($db): void {
    $inhalte = [];
    foreach (range(1, 25) as $n) {
        array_push($inhalte, Fassung::inhalt('post', ['status' => 'draft']), Pakete::fassung(Fassung::inhalt('post'), "Viele {$n}"), Pakete::fassung(Fassung::inhalt('page'), "Viele {$n}"), Fassung::inhalt('content_entry', ['status' => 'draft']));
    }
    Fassung::als('admin');
    $id = Pakete::paket($inhalte);
    Fassung::gleich('too_many', Pakete::nimm($id, [Fassung::inhalt('post', ['status' => 'draft'])])['code'], 'mehr als 100 passen nicht hinein');
    $beginn = $dauer = 0.0;
    GestoertesPdo::setzeEin();
    GestoertesPdo::$anweisungen = [];
    GestoertesPdo::$vor = static function () use (&$beginn): void {
        $beginn = $beginn ?: microtime(true);
    };
    GestoertesPdo::$nachCommit = static function () use (&$beginn, &$dauer): void {
        $dauer = $dauer ?: microtime(true) - $beginn;
    };
    $antwort = Pakete::veroeffentliche($id);
    GestoertesPdo::$vor = GestoertesPdo::$nachCommit = null;
    Fassung::pruefe($antwort['success'], 'veröffentlicht', $antwort);
    Fassung::pruefe($dauer > 0 && $dauer < 5, 'Transaktion unter fünf Sekunden', $dauer);
    Fassung::gleich(1, Pakete::zahl('SELECT COUNT(DISTINCT updated_at) FROM (SELECT updated_at FROM cms_posts WHERE id IN (' . implode(',', array_map(static fn (DraftKey $key): int => $key->id, array_values(array_filter($inhalte, static fn (DraftKey $key): bool => $key->type === 'post')))) . ')) t'), 'ein Zeitpunkt');
    Fassung::$pruefungen[] = ['T451-70 Hundert Einträge', true, sprintf('Dauer der Transaktion: %.2f s', $dauer), ''];
});

Stufen::ausgabe();
