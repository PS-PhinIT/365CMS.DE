<?php
/** Teil von content-releases, läuft in der Testinstallation: planen, umplanen, Lauf im Cron, Fehler und Alarme (T451-51, T451-60, T451-61, T451-64). */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Content\ContentLock;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Releases\ReleaseRepository;
use CMS\Services\Content\Releases\ReleaseRunner;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\CronRunnerService;
use CMS\Services\EditorialCalendarService;

require __DIR__ . '/helfer.php';

$db = Fassung::db();
new PostsModule();
Pakete::hoere();
(new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, 50000);
$morgen = date('Y-m-d', time() + 86400);
$entwurf = static fn (): CMS\Services\Content\Drafts\DraftKey => Fassung::inhalt('post', ['status' => 'draft', 'published_at' => null]);

Fassung::teil('T451-61 Ortszeit und Sommerzeit', static function (): void {
    $zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Berlin');
    foreach ([
        ['2027-03-28', '01:59', '2027-03-28T00:59:00+00:00', 'vor der Umstellung'],
        ['2027-03-28', '03:00', '2027-03-28T01:00:00+00:00', 'nach der Umstellung'],
        ['2027-07-01', '08:00:00', '2027-07-01T06:00:00+00:00', 'mit Sekunden aus dem Formular'],
    ] as [$tag, $zeit, $soll, $text]) {
        $ist = ReleaseService::moment($tag, $zeit);
        Fassung::gleich($soll, is_int($ist) ? gmdate('Y-m-d\TH:i:sP', $ist) : $ist, $text);
    }
    Fassung::gleich('schedule_gap', ReleaseService::moment('2027-03-28', '02:30'), 'Stunde, die es nicht gibt');
    foreach ([['2027-02-30', '10:00'], ['2027-05-01', '25:00'], ['', ''], ['morgen', '10:00'], ['01.05.2027', '10:00'], ['2027-05-01', '10']] as [$tag, $zeit]) {
        Fassung::gleich('schedule_invalid', ReleaseService::moment($tag, $zeit), "ungültig: {$tag} {$zeit}");
    }
    $paket = ['scheduled_at' => '2027-10-31 02:30:00'];
    $doppelt = ReleaseService::moment('2027-10-31', '02:30');
    Fassung::pruefe(in_array($doppelt, [strtotime('2027-10-31T00:30:00Z'), strtotime('2027-10-31T01:30:00Z')], true), 'doppelte Stunde: eine der beiden', $doppelt);
    Fassung::gleich([false, true], [ReleaseRepository::isDue($paket, $doppelt - 1), ReleaseRepository::isDue($paket, $doppelt)], 'der Lauf meint dieselbe');
    Fassung::gleich(false, ReleaseRepository::isDue(['scheduled_at' => null], time()), 'ohne Termin nie fällig');
    date_default_timezone_set($zone);
});

Fassung::teil('Planen, umplanen, aufheben', static function () use ($db, $morgen, $entwurf): void {
    $beitrag = $entwurf();
    $seite = Pakete::fassung(Fassung::inhalt('page'), 'Geplanter Titel');
    $id = Pakete::paket([$beitrag, $seite]);
    $admin = Fassung::als('admin');
    Pakete::$ereignisse = [];
    foreach ([[date('Y-m-d', time() - 86400), '10:00', 'Vergangenheit'], ['', '', 'gültiges Datum']] as [$tag, $zeit, $grund]) {
        $antwort = Pakete::dienst()->schedule($id, $tag, $zeit, $admin);
        Fassung::pruefe(!$antwort['success'] && str_contains($antwort['error'], $grund), "abgelehnt: {$grund}", $antwort);
    }
    Fassung::gleich([['draft', null], []], [[Pakete::status($id), Pakete::dienst()->find($id)['scheduled_at']], Pakete::$ereignisse], 'bleibt Entwurf, kein Ereignis');
    $antwort = Pakete::dienst()->schedule($id, $morgen, '08:30', $admin);
    $paket = Pakete::dienst()->find($id);
    Fassung::gleich([true, 'scheduled', $morgen . ' 08:30:00', $admin, 0], [$antwort['success'], $paket['status'], $paket['scheduled_at'], $paket['scheduled_by'], $paket['attempts']], 'geplant');
    Fassung::gleich(['cms_release_scheduled:' . $id], Pakete::$ereignisse, 'Ereignis');
    Fassung::gleich(2, Pakete::zahl("SELECT COUNT(*) FROM cms_content_release_items WHERE release_id = ? AND planned_version <> ''", [$id]), 'geprüfter Stand vermerkt');
    Fassung::gleich([], Pakete::gruende($id), 'kein Hinweis ohne Änderung');
    Fassung::pruefe(!Pakete::nimm($id, [$entwurf()])['success'], 'Auswahl gesperrt');
    Fassung::pruefe(!Pakete::dienst()->remove($id, array_column(Pakete::dienst()->items($id), 'id'))['success'], 'auch zum Entfernen');
    ContentDraftService::getInstance()->discard($seite, $admin);
    Pakete::fassung($seite, 'Später geändert');
    Fassung::gleich(['hinweis:planned'], Pakete::gruende($id), 'Text darf sich ändern, die Prüfung sagt es');

    $kalender = static fn (string $konto): int => count(array_filter(EditorialCalendarService::getInstance()->getEvents(date('Y-m-d'), date('Y-m-d', time() + 172800), EditorialCalendarService::normalizeFilters([], []))['events'], static fn (array $e): bool => Fassung::als($konto) > 0 && $e['type'] === 'release'));
    Fassung::als('chef');
    Fassung::gleich(0, $kalender('chef'), 'Kalender: ohne Recht auf Pakete nicht zu sehen');
    Fassung::als('admin');
    Fassung::gleich(1, $kalender('admin'), 'Kalender: mit Recht einmal');

    $bernd = Fassung::als('bernd');
    $antwort = Pakete::dienst()->schedule($id, $morgen, '09:45', $bernd);
    $paket = Pakete::dienst()->find($id);
    Fassung::gleich([true, $morgen . ' 09:45:00', $bernd], [$antwort['success'], $paket['scheduled_at'], $paket['scheduled_by']], 'umgeplant; es gelten die Rechte des neuen Kontos');
    Fassung::gleich([], Pakete::gruende($id), 'Hinweis erledigt');
    Fassung::gleich([0, 'scheduled'], [Pakete::cron(), Pakete::status($id)], 'vor dem Termin passiert nichts');
    Fassung::als('admin');
    Fassung::gleich([true, false], [Pakete::dienst()->unschedule($id, $admin)['success'], Pakete::dienst()->unschedule($id, $admin)['success']], 'aufgehoben, einmal');
    $paket = Pakete::dienst()->find($id);
    Fassung::gleich(['draft', null, 0], [$paket['status'], $paket['scheduled_at'], $paket['scheduled_by']], 'wieder Entwurf');
    Fassung::pruefe(Pakete::nimm($id, [$entwurf()])['success'], 'Auswahl wieder offen');

    // Zum Termin wäre der Beitrag abgelaufen, heute noch nicht.
    $kurz = $entwurf();
    $db->execute('UPDATE cms_posts SET expires_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() + 3600), $kurz->id]);
    $id = Pakete::paket([$kurz]);
    $antwort = Pakete::dienst()->schedule($id, date('Y-m-d', time() + 172800), '10:00', $admin);
    Fassung::gleich([[], false, 'blocked', 'draft'], [Pakete::gruende($id), $antwort['success'], $antwort['code'], Pakete::status($id)], 'geprüft wird zum Termin');
    Fassung::pruefe(($antwort['details'] ?? []) !== [], 'mit Grund', $antwort);
    Fassung::gleich(['is_failed', 'already_published', 'release_missing'], array_map(static function (string $status) use ($db, $id, $morgen, $admin): string {
        $db->execute('UPDATE cms_content_releases SET status = ? WHERE id = ?', [$status ?: 'draft', $id]);

        return Pakete::dienst()->schedule($status === '' ? 999999 : $id, $morgen, '10:00', $admin)['code'];
    }, ['failed', 'published', '']), 'nur Entwürfe und geplante Pakete');
    $db->execute("DELETE FROM cms_content_releases WHERE id = ?", [$id]);
});

Fassung::teil('Nach der Planung geändert', static function () use ($db, $morgen, $entwurf): void {
    $aendere = static function (CMS\Services\Content\Drafts\DraftKey $beitrag, CMS\Services\Content\Drafts\DraftKey $seite, string $was) use ($db): void {
        if ($was === 'Entwurf') {
            $db->execute("UPDATE cms_posts SET title = 'Ungesehen' WHERE id = ?", [$beitrag->id]);
        } else {
            ContentDraftService::getInstance()->discard($seite, 1);
            Pakete::fassung($seite, 'Ungesehen');
        }
    };
    foreach (['Entwurf', 'Arbeitsfassung'] as $was) {
        Fassung::als('admin');
        $beitrag = $entwurf();
        $seite = Pakete::fassung(Fassung::inhalt('page'), 'Gesehen');
        $vorher = (string) Pakete::zeile($seite)['title'];
        $id = Pakete::faellig(Pakete::paket([$beitrag, $seite]));
        $aendere($beitrag, $seite, $was);
        Fassung::gleich([1, 'failed', 'draft', $vorher], [Pakete::cron(), Pakete::status($id), Pakete::zeile($beitrag)['status'], Pakete::zeile($seite)['title']], "{$was}: zum Termin erscheint nichts");
        $paket = Pakete::dienst()->find($id);
        Fassung::pruefe(str_contains($paket['last_error'] . json_encode($paket, JSON_UNESCAPED_UNICODE), 'Nach der Planung geändert'), "{$was}: Grund am Paket", $paket);
        Fassung::pruefe(Pakete::alarm($id) !== null, "{$was}: Alarm");
        Fassung::als('admin');
        Pakete::dienst()->reopen($id, 1);
        $id = Pakete::faellig($id);
        Fassung::gleich([1, 'published'], [Pakete::cron(), Pakete::status($id)], "{$was}: neu geplant erscheint der neue Stand");
    }

    // Erst im Lauf geändert, zwischen Prüfung und Transaktion.
    Fassung::als('admin');
    $beitrag = $entwurf();
    $id = Pakete::faellig(Pakete::paket([$beitrag]));
    $andere = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    GestoertesPdo::setzeEin();
    GestoertesPdo::$vor = static function (GestoertesPdo $pdo, string $sql) use ($andere, $beitrag): void {
        if (str_contains($sql, 'content_releases') && str_contains($sql, 'FOR UPDATE')) {
            GestoertesPdo::$vor = null;
            $andere->exec("UPDATE cms_posts SET title = 'Ungesehen' WHERE id = {$beitrag->id}");
        }
    };
    Fassung::gleich([1, 'failed', 'draft'], [Pakete::cron(), Pakete::status($id), Pakete::zeile($beitrag)['status']], 'auch mitten im Lauf');
    Fassung::gleich(null, GestoertesPdo::$vor, 'die Änderung kam an');
    GestoertesPdo::$vor = null;

    Fassung::als('admin');
    $beitrag = $entwurf();
    $id = Pakete::paket([$beitrag]);
    Pakete::dienst()->schedule($id, $morgen, '08:00', 1);
    $db->execute("UPDATE cms_posts SET title = 'Anders' WHERE id = ?", [$beitrag->id]);
    Fassung::pruefe(Pakete::veroeffentliche($id)['success'], 'von Hand geht es: Die Seite zeigt den Stand vorher');

    $weg = Fassung::inhalt('post');
    $id = Pakete::faellig(Pakete::paket([$weg], 'unpublish'));
    $db->execute("UPDATE cms_posts SET title = 'Anders' WHERE id = ?", [$weg->id]);
    Fassung::gleich([1, 'published', 'draft'], [Pakete::cron(), Pakete::status($id), Pakete::zeile($weg)['status']], 'Zurückziehen hängt nicht am Text');

    // Ein neuer Dateiname ist keine Änderung.
    Fassung::als('admin');
    $bild = json_encode(['blocks' => [['type' => 'image', 'data' => ['file' => ['url' => '/uploads/pakete/plan.jpg'], 'caption' => '']]]], JSON_UNESCAPED_SLASHES);
    $beitrag = Fassung::inhalt('post', ['status' => 'draft', 'published_at' => null, 'content' => $bild]);
    $seite = Pakete::fassung(Fassung::inhalt('page'), 'Mit Bild', 'admin', ['content' => $bild]);
    $id = Pakete::faellig(Pakete::paket([$beitrag, $seite]));
    $umsteller = new CMS\Services\Media\MediaReferenceRewriter($db);
    $umsteller->rewrite('pakete/plan.jpg', 'pakete/plan.webp', $umsteller->buildIndex()['rows']['plan.jpg'] ?? []);
    Fassung::pruefe(str_contains((string) Fassung::zeile($beitrag)['content'], 'plan.webp'), 'Pfad umgestellt');
    Fassung::gleich([1, 'published'], [Pakete::cron(), Pakete::status($id)], 'nach der WebP-Umwandlung erscheint das Paket');

    // Der Prüftermin ist nicht öffentlich, und eine andere Zeitzone verschiebt ihn auf einen anderen Tag.
    $zone = date_default_timezone_get();
    foreach (['neuer Prüftermin' => [$zone, '2035-06-01 00:00:00'], 'andere Zeitzone' => ['America/New_York', '2035-01-31 19:00:00']] as $fall => [$neueZone, $termin]) {
        Fassung::als('admin');
        $felder = ['content_updated_at' => null, 'review_due_at' => '2035-02-01 00:00:00'];
        $beitrag = Fassung::inhalt('post', ['status' => 'draft', 'published_at' => null] + $felder);
        $seite = Pakete::fassung(Fassung::inhalt('page', $felder), 'Mit Prüftermin');
        $id = Pakete::faellig(Pakete::paket([$beitrag, $seite]));
        $db->execute('UPDATE cms_posts SET review_due_at = ? WHERE id = ?', [$termin, $beitrag->id]);
        $db->execute('UPDATE cms_pages SET review_due_at = ? WHERE id = ?', [$termin, $seite->id]);
        $db->execute("UPDATE cms_content_releases SET scheduled_at = '2020-01-01 00:00:00' WHERE id = ?", [$id]);
        date_default_timezone_set($neueZone);
        $ergebnis = [Pakete::cron(), Pakete::status($id)];
        date_default_timezone_set($zone);
        Fassung::gleich([1, 'published'], $ergebnis, "{$fall}: das Paket erscheint");
    }

    // Eine Blockvorlage ändert den Text, ohne dass jemand den Inhalt speichert. Ohne Freigabepflicht wirkt sie überall sofort.
    $vorlagen = CMS\Services\ReusableBlocks\ReusableBlockService::getInstance();
    $pflicht = static fn (string $wert) => $db->execute("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('setting_content_draft_required', ?, 1)", [$wert]);
    foreach (['1' => 'failed', '0' => 'published'] as $an => $soll) {
        $admin = Fassung::als('admin');
        $vorlage = $vorlagen->save(0, "Hinweis {$an}", Fassung::text('Gesehen'), null, $admin)['id'];
        $seite = Pakete::fassung(Fassung::inhalt('page'), 'Mit Vorlage', 'admin', ['content' => json_encode(['blocks' => [['id' => 'vorlage001', 'type' => 'reusableBlock', 'data' => ['id' => $vorlage]]]])]);
        $pflicht((string) $an);
        $id = Pakete::faellig(Pakete::paket([$seite]));
        Fassung::pruefe($vorlagen->save($vorlage, 'Hinweis', Fassung::text('Ungesehen'), null, Fassung::als('admin'))['success'], 'Vorlage geändert');
        Fassung::gleich([1, $soll], [Pakete::cron(), Pakete::status($id)], "Blockvorlage geändert, Freigabepflicht {$an}");
    }
    $pflicht('0');
});

Fassung::teil('T451-59 Lauf zum Termin', static function () use ($entwurf): void {
    // Lena ist keine Administratorin. Im Lauf ist niemand angemeldet; gelten muss ihre Rolle.
    $lena = Fassung::als('lena');
    $vier = Pakete::vier();
    Fassung::als('admin');
    $zweites = Pakete::faellig(Pakete::paket([$entwurf()]), 'admin', 30);
    $erstes = Pakete::faellig(Pakete::paket($vier), 'lena', 600);
    Pakete::$ereignisse = [];
    Fassung::gleich([1, 'published', 'scheduled'], [Pakete::cron(), Pakete::status($erstes), Pakete::status($zweites)], 'ein Paket je Lauf, das älteste zuerst');
    $paket = Pakete::dienst()->find($erstes);
    Fassung::gleich([$lena, 1], [$paket['published_by'], $paket['attempts']], 'im Namen des planenden Kontos');
    Fassung::gleich(array_fill(0, 4, 'published'), array_map(static fn ($key): string => Pakete::zeile($key)['status'], $vier), 'alle öffentlich');
    Fassung::gleich('Neue Seite', Pakete::zeile($vier[1])['title'], 'mit dem Text der Arbeitsfassung');
    Fassung::gleich([5, null], [count(Pakete::$ereignisse), Pakete::alarm($erstes)], 'Folgeaktionen gelaufen, kein Alarm');
    Fassung::gleich([1, 'published', 0], [Pakete::cron(), Pakete::status($zweites), Pakete::cron()], 'das zweite im nächsten Lauf, danach nichts mehr');
});

Fassung::teil('T451-60 Konto ohne Zugang oder Recht', static function () use ($db, $entwurf): void {
    foreach ([
        'gesperrt' => ["UPDATE cms_users SET status = 'banned' WHERE username = 'lena'", 'nicht mehr aktiv'],
        'ohne Recht auf Pakete' => ["UPDATE cms_users SET role = 'freigabe' WHERE username = 'lena'", 'keine Pakete mehr'],
        'ohne Recht am Inhalt' => ["UPDATE cms_users SET role = 'planung' WHERE username = 'lena'", 'Recht'],
    ] as $fall => [$sql, $grund]) {
        Fassung::als('admin');
        $beitrag = $entwurf();
        $id = Pakete::faellig(Pakete::paket([$beitrag], 'publish', "Geheim {$fall}"), 'lena');
        $db->execute($sql);
        Pakete::$ereignisse = [];
        Fassung::gleich([1, 'failed', 'draft'], [Pakete::cron(), Pakete::status($id), Pakete::zeile($beitrag)['status']], "{$fall}: fehlgeschlagen, nichts veröffentlicht");
        $db->execute("UPDATE cms_users SET status = 'active', role = 'leitung' WHERE username = 'lena'");
        Fassung::pruefe(str_contains((string) Pakete::dienst()->find($id)['last_error'], $grund), "{$fall}: Grund am Paket", Pakete::dienst()->find($id)['last_error']);
        Fassung::gleich(["cms_release_failed:{$id}"], Pakete::$ereignisse, "{$fall}: Ereignis");
        [$stand, $text] = Pakete::alarm($id) ?? ['fehlt', ''];
        Fassung::pruefe($stand === 'offen' && str_contains($text, "Geheim {$fall}") && str_contains($text, "/admin/content-releases?id={$id}") && !str_contains($text, 'lena') && !str_contains($text, (string) Pakete::zeile($beitrag)['title']), "{$fall}: Alarm mit Titel, Nummer und Verweis, sonst nichts", $text);
        Fassung::als('admin');
        Fassung::pruefe(Pakete::dienst()->reopen($id, 1)['success'], "{$fall}: wieder geöffnet");
        Fassung::gleich('erledigt', (Pakete::alarm($id) ?? [''])[0], "{$fall}: Entwarnung");
        Fassung::pruefe(Pakete::veroeffentliche($id)['success'], "{$fall}: von Hand veröffentlicht");
    }
});

Fassung::teil('T451-51 Belegt, abgebrochen, fehlgeschlagen', static function () use ($entwurf): void {
    Fassung::als('admin');
    $beitrag = $entwurf();
    $id = Pakete::faellig(Pakete::paket([$beitrag]));
    $anderer = $entwurf();
    $freies = Pakete::faellig(Pakete::paket([$anderer]), 'admin', 10);
    $andere = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME, DB_USER, DB_PASS);
    $andere->prepare('SELECT GET_LOCK(?, 1)')->execute([ContentLock::name($beitrag->lockKey())]);
    Fassung::gleich([1, 'published'], [Pakete::cron(), Pakete::status($freies)], 'ein belegtes Paket hält das nächste nicht auf');
    foreach ([2, 3] as $mal) {
        Fassung::gleich([0, 'scheduled', 0], [Pakete::cron(), Pakete::status($id), Pakete::dienst()->find($id)['attempts']], "belegt, Lauf {$mal}: nicht gezählt, bleibt geplant");
    }
    $andere->prepare('SELECT RELEASE_LOCK(?)')->execute([ContentLock::name($beitrag->lockKey())]);

    // Fehler beim Schreiben, wie bei einer vollen Platte: zweimal weiter geplant, beim dritten Mal Schluss.
    GestoertesPdo::setzeEin();
    GestoertesPdo::$vor = static function (GestoertesPdo $pdo, string $sql): void {
        if (preg_match('/^\s*UPDATE cms_posts/i', $sql)) {
            throw new RuntimeException('Platte voll');
        }
    };
    foreach ([1 => 'scheduled', 2 => 'scheduled', 3 => 'failed'] as $mal => $soll) {
        Fassung::gleich([1, $soll, $mal, 'draft'], [Pakete::cron(), Pakete::status($id), Pakete::dienst()->find($id)['attempts'], Pakete::zeile($beitrag)['status']], "Abbruch {$mal}");
        Fassung::gleich($soll === 'failed', Pakete::alarm($id) !== null, "Abbruch {$mal}: Alarm erst am Ende");
    }
    GestoertesPdo::$vor = null;
    Fassung::gleich(0, Pakete::cron(), 'danach lässt der Cron es in Ruhe');

    // Der Prozess endet mitten im Lauf: Gezählt ist trotzdem.
    Fassung::als('admin');
    $id = Pakete::faellig(Pakete::paket([$entwurf()]));
    Fassung::db()->execute('UPDATE cms_content_releases SET attempts = 3 WHERE id = ?', [$id]);
    Fassung::gleich([1, 'failed'], [Pakete::cron(), Pakete::status($id)], 'nach drei abgebrochenen Läufen fehlgeschlagen');
    Fassung::als('admin');
    Pakete::dienst()->delete($id, 1);
    Fassung::gleich('erledigt', (Pakete::alarm($id) ?? [''])[0], 'gelöscht: Entwarnung');
});

Fassung::teil('Während des Laufs umgeplant', static function () use ($entwurf, $morgen): void {
    Fassung::als('admin');
    $beitrag = $entwurf();
    $id = Pakete::faellig(Pakete::paket([$beitrag]));
    $andere = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    GestoertesPdo::$vor = static function () use ($andere, $id, $morgen): void {
        GestoertesPdo::$vor = null;
        $andere->exec("UPDATE cms_content_releases SET scheduled_at = '{$morgen} 10:00:00', attempts = 0 WHERE id = {$id}");
    };
    Fassung::gleich([0, 'scheduled', $morgen . ' 10:00:00', 'draft', null], [Pakete::cron(), Pakete::status($id), Pakete::dienst()->find($id)['scheduled_at'], Pakete::zeile($beitrag)['status'], Pakete::alarm($id)], 'der neue Termin gilt');
    Fassung::als('admin');
    Fassung::pruefe(Pakete::veroeffentliche($id)['success'], 'ein geplantes Paket lässt sich vorher von Hand veröffentlichen');

    $fremd = $entwurf();
    $id = Pakete::faellig(Pakete::paket([$fremd]));
    Fassung::db()->execute("UPDATE cms_posts SET status = 'trash' WHERE id = ?", [$fremd->id]);
    Fassung::gleich(['blocked', 'scheduled'], [Pakete::veroeffentliche($id)['code'], Pakete::status($id)], 'von Hand abgelehnt: Termin bleibt');
    Fassung::gleich([1, 'failed'], [Pakete::cron(), Pakete::status($id)], 'zum Termin abgelehnt: fehlgeschlagen');
});

Fassung::teil('T451-64 Hauptsperre des Cron belegt', static function () use ($entwurf): void {
    Fassung::als('admin');
    $beitrag = $entwurf();
    $id = Pakete::faellig(Pakete::paket([$beitrag]));
    $lauf = static function (string $aufgabe = 'mail-queue'): array {
        (new ReflectionProperty(CMS\Auth::class, 'currentUser'))->setValue(CMS\Auth::instance(), null);

        return CronRunnerService::getInstance()->run(['task' => $aufgabe, 'mode' => 'cli', 'source' => 'test']);
    };
    $sperre = CMS\Ops\JobLock::acquire((new ReflectionClassConstant(CronRunnerService::class, 'RUN_LOCK'))->getValue(), 3600, 'test');
    Fassung::pruefe($sperre instanceof CMS\Ops\JobLock, 'Sperre gehalten');
    $lauf();
    Fassung::gleich(['scheduled', 0], [Pakete::status($id), Pakete::dienst()->find($id)['attempts']], 'belegt: nichts gezählt, bleibt geplant');
    $sperre->release();
    Fassung::als('admin');
    $zweites = Pakete::faellig(Pakete::paket([$entwurf()]), 'admin', 10);
    $lauf();
    Fassung::gleich(['published', 'scheduled'], [Pakete::status($id), Pakete::status($zweites)], 'im nächsten freien Lauf erschienen; Warteschlange und stündliche Aufgaben zusammen nehmen ein Paket');
    $lauf();
    Fassung::gleich('published', Pakete::status($zweites), 'das nächste im Lauf danach');
});

Fassung::teil('Folgeaktionen scheitern immer wieder', static function () use ($entwurf): void {
    Fassung::als('admin');
    $beitrag = $entwurf();
    $id = Pakete::paket([$beitrag], 'publish', 'Zäh');
    Pakete::veroeffentliche($id);
    $db = Fassung::db();
    $db->execute('UPDATE cms_content_release_items SET announced_at = NULL WHERE release_id = ?', [$id]);
    $db->execute('UPDATE cms_content_releases SET announce_attempts = 5 WHERE id = ?', [$id]);
    $runner = new ReleaseRunner($db);
    $runner->reportGivenUp();
    [$stand, $text] = Pakete::alarm($id) ?? ['fehlt', ''];
    Fassung::pruefe($stand === 'offen' && str_contains($text, 'Zäh') && str_contains($text, 'Folgeaktionen'), 'Alarm', $text);
    $mal = Pakete::zahl('SELECT occurrences FROM cms_alert_state WHERE alert_key = ?', ["content.release_failed:{$id}"]);
    $runner->reportGivenUp();
    Fassung::gleich($mal, Pakete::zahl('SELECT occurrences FROM cms_alert_state WHERE alert_key = ?', ["content.release_failed:{$id}"]), 'nur einmal gemeldet');
    Pakete::$ereignisse = [];
    Fassung::als('admin');
    Fassung::pruefe(Pakete::dienst()->retrySteps($id)['success'], 'von Hand nachgeholt');
    Fassung::gleich([["status:post:{$beitrag->id}:draft>published"], 'erledigt'], [Pakete::$ereignisse, (Pakete::alarm($id) ?? [''])[0]], 'nur die offene Folgeaktion, Entwarnung');
});

Stufen::ausgabe();
