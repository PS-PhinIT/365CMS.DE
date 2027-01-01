<?php
/** Teil von public-upload: Teilstücke, Grenzen und Ablage (T452-32, T452-33; S453-01 bis S453-03, S453-07, S453-08). */

declare(strict_types=1);

require __DIR__ . '/helfer.php';

use CMS\Hooks;
use CMS\Services\Media\ChunkedUploadService;
use CMS\Services\PrivateStorageService;
use CMS\Services\PublicUpload\UploadRepository;

$privat = PrivateStorageService::getInstance()->root();
$mb = 1048576;

Hoch::teil('Einsendung mit mehreren Dateien', static function () use ($privat): void {
    Hoch::leere();
    Hoch::stelle(['access_login' => '1']);
    $konto = Hoch::als('mona');
    $ereignisse = [];
    Hooks::addAction('cms_public_upload_received', static function (int $id, array $info) use (&$ereignisse): void {
        $ereignisse[] = [$id, $info];
    });
    Hooks::addAction('cms_public_upload_received', static function (): void {
        throw new RuntimeException('Plugin');
    }, 1);
    $antwort = Hoch::sende(['Foto „Ä“.png' => Hoch::PNG, '<b>notiz</b>.txt' => 'Hallo'], ['name' => '<b>Mona</b>', 'email' => 'mona@example.com', 'message' => "Zeile 1\nZeile 2"]);
    Hoch::pruefe($antwort['success'] && preg_match('/^[A-Z2-9]{12}$/', $antwort['reference']) === 1 && str_contains($antwort['message'], 'Vorgang ' . $antwort['reference']), 'angenommen mit Vorgangsnummer', $antwort);
    Hoch::pruefe(preg_match('~/|[0-9a-f]{32}~', $antwort['reference'] . $antwort['message'] . $antwort['thanks']) === 0, 'S453-02 keine Adresse und kein Dateiname in der Antwort', $antwort);
    $einsendung = UploadRepository::getInstance()->find(Hoch::id($antwort));
    Hoch::gleich(['login', $konto, '<b>Mona</b>', 'mona@example.com', "Zeile 1\nZeile 2", 'new', 2], [$einsendung['access_mode'], (int) $einsendung['user_id'], $einsendung['sender_name'], $einsendung['sender_email'], $einsendung['message'], $einsendung['status'], count($einsendung['files'])], 'Angaben gespeichert, HTML bleibt Text');
    Hoch::pruefe(preg_match('/^[0-9a-f]{64}$/', (string) $einsendung['consent_text_hash']) === 1, 'Einwilligung mit Prüfsumme des Textes');
    $datei = UploadRepository::getInstance()->file((int) $einsendung['files'][0]['id']);
    $pfad = UploadRepository::getInstance()->path($datei);
    Hoch::gleich([true, Hoch::PNG, hash('sha256', Hoch::PNG), 'Foto „Ä“.png', 'png', 'image/png', 'unchecked'], [str_starts_with((string) $pfad, realpath($privat) . '/public-uploads/' . strtolower($antwort['reference']) . '/'), file_get_contents((string) $pfad), $datei['sha256'], $datei['original_name'], $datei['extension'], $datei['mime'], $datei['scan_result']], 'S453-01 Datei im privaten Speicher, ursprünglicher Name nur in der Datenbank');
    Hoch::gleich([1, '', 0], [preg_match('/^[0-9a-f]{32}$/', basename((string) $pfad)), pathinfo((string) $pfad, PATHINFO_EXTENSION), fileperms((string) $pfad) & 0o177], 'Zufallsname ohne Endung, nur für den Server lesbar');
    Hoch::pruefe(is_file(dirname((string) $pfad) . '/.htaccess') && !is_file(dirname((string) $pfad) . '/.pending'), 'Zugriffssperre liegt daneben, keine Marke übrig');
    Hoch::gleich([1, ['access_mode' => 'login', 'bytes' => strlen(Hoch::PNG) + 5, 'files' => 2, 'reference' => $antwort['reference']]], [count($ereignisse), (static function (array $info): array { ksort($info); return $info; })($ereignisse[0][1] ?? [])], 'Aktion einmal, ohne Angaben zur Person, auch wenn ein Plugin scheitert');
    $nochmal = Hoch::ruf('complete', ['draft' => $antwort['draft']]);
    Hoch::gleich([$antwort['reference'], 1], [$nochmal['reference'] ?? '', Hoch::bestand()[0]], 'doppeltes Absenden: dieselbe Nummer, kein zweiter Eintrag');
    Hoch::gleich('no_files', Hoch::sende([])['code'], 'ohne Datei geht es nicht');
});

Hoch::teil('T452-32 Teilstücke, Abbruch und Fortsetzen', static function () use ($mb): void {
    Hoch::leere();
    Hoch::stelle(['access_password' => '1', 'password' => 'kennwort-1', 'extra_extensions' => 'dwg']);
    CMS\Services\PublicUpload\UploadAccess::getInstance()->unlock('kennwort-1');
    // Größer, als PHP in einer Anfrage annimmt: Teilstücke begrenzt der Dienst auf chunk_size.
    $daten = 'AC1032' . random_bytes(1) . str_repeat(random_bytes(1024), 9 * 1024);
    $vorgang = Hoch::ruf('begin', Hoch::angaben())['draft'];
    $angabe = ['draft' => $vorgang, 'name' => 'plan.dwg', 'size' => strlen($daten), 'fingerprint' => 'plan-1'];
    $start = Hoch::ruf('start', $angabe);
    $groesse = $start['chunk_size'];
    Hoch::pruefe($start['success'] && $groesse >= 65536 && $groesse <= 8 * $mb, 'Größe eines Teilstücks genannt', $start);
    $sende = static fn (int $ab, int $laenge, array $mehr = []): array => Hoch::ruf('append', $mehr + ['draft' => $vorgang, 'id' => $start['id'], 'offset' => $ab], Hoch::stueck(substr($daten, $ab, $laenge)));
    Hoch::gleich([$mb, false], [$sende(0, $mb)['offset'], $sende($mb, 10)['complete']], 'Teilstücke kommen an');
    Hoch::gleich(['offset', 409, $mb + 10], [($a = $sende(0, 10))['code'], $a['status'], $a['offset']], 'falsche Stelle: der Stand wird genannt');
    Hoch::gleich('chunk', $sende($mb + 10, 10, ['sha256' => str_repeat('0', 64)])['code'], 'beschädigtes Teilstück');
    $frueh = Hoch::ruf('complete', ['draft' => $vorgang]);
    Hoch::gleich(['incomplete', $mb + 10], [$frueh['code'], $frueh['offset']], 'Abschluss vor dem Ende');

    // Neu geladene Seite: derselbe Vorgang, der Stand ist noch da.
    $wieder = Hoch::ruf('begin', ['draft' => $vorgang] + Hoch::angaben(['message' => 'neu']));
    Hoch::gleich([$vorgang, [['id' => $start['id'], 'name' => 'plan.dwg', 'size' => strlen($daten), 'offset' => $mb + 10, 'fingerprint' => 'plan-1']]], [$wieder['draft'], $wieder['files']], 'Fortsetzen nennt Dateien und Stand');
    Hoch::gleich([$start['id'], $mb + 10], [($a = Hoch::ruf('start', $angabe))['id'], $a['offset']], 'dieselbe Datei noch einmal gewählt: kein zweiter Upload');

    // S453-08: Eine andere Sitzung kennt die Nummern, aber nicht den Vorgang.
    $meine = $_SESSION;
    Hoch::neueSitzung();
    CMS\Services\PublicUpload\UploadAccess::getInstance()->unlock('kennwort-1');
    $eigener = Hoch::ruf('begin', Hoch::angaben())['draft'];
    Hoch::gleich(['unknown', 'unknown', 'unknown', 404], [$sende($mb + 10, 10)['code'], $sende($mb + 10, 10, ['draft' => $eigener])['code'], ($a = Hoch::ruf('complete', ['draft' => $vorgang]))['code'], $a['status']], 'fremder Vorgang ist unbekannt');
    $chunks = ChunkedUploadService::getInstance();
    Hoch::gleich([null, false, null], [$chunks->inspect(1, $start['id']), $chunks->abort(1, $start['id']), $chunks->inspect(0, $start['id'], 'pu-gfremd')], 'auch für die Medienverwaltung und andere Gäste');
    Hoch::ruf('abort', ['draft' => $vorgang]);
    $_SESSION = $meine;

    for ($ab = $mb + 10; $ab < strlen($daten); $ab += 4 * $mb) {
        $letzte = $sende($ab, 4 * $mb);
    }
    $fertig = Hoch::ruf('complete', ['draft' => $vorgang]);
    Hoch::gleich([true, true], [$letzte['complete'] ?? null, $fertig['success']], 'zu Ende gebracht');
    $datei = UploadRepository::getInstance()->find(Hoch::id($fertig))['files'][0];
    Hoch::gleich([hash('sha256', $daten), (string) strlen($daten), 'neu'], [$datei['sha256'], (string) $datei['size_bytes'], Hoch::wert('SELECT message FROM cms_upload_submissions WHERE id = ?', [Hoch::id($fertig)])], 'Datei vollständig, letzte Angaben gelten');

    $vorgang = Hoch::ruf('begin', Hoch::angaben())['draft'];
    $a = Hoch::datei($vorgang, 'a.png', Hoch::PNG);
    Hoch::datei($vorgang, 'b.png', Hoch::PNG);
    Hoch::ruf('abort', ['draft' => $vorgang, 'id' => $a['id']]);
    Hoch::gleich(1, count(Hoch::ruf('begin', ['draft' => $vorgang] + Hoch::angaben())['files']), 'eine Datei entfernt');
    Hoch::ruf('abort', ['draft' => $vorgang]);
    Hoch::gleich([0, 'unknown'], [Hoch::bestand()[3], Hoch::ruf('complete', ['draft' => $vorgang])['code']], 'Vorgang abgebrochen, keine Teile übrig');

    $vorgang = Hoch::ruf('begin', Hoch::angaben())['draft'];
    Hoch::datei($vorgang, 'a.png', Hoch::PNG);
    Hoch::gleich([1, 2], [count(glob(PrivateStorageService::getInstance()->root() . 'upload-parts/owner-*.lock') ?: []) > 0 ? 1 : 0, ChunkedUploadService::getInstance()->cleanupExpired(time() + 86500)], 'S453-03 nach 24 Stunden räumt der Cron auf');
    Hoch::gleich([0, []], [Hoch::bestand()[3], glob(PrivateStorageService::getInstance()->root() . 'upload-parts/owner-*') ?: []], 'auch die Sperrdateien der Gäste');
    Hoch::gleich('unknown', Hoch::ruf('complete', ['draft' => $vorgang])['code'], 'danach fehlt keine Datei still');
});

Hoch::teil('T452-31 Ablehnung beim Hochladen ohne Reste', static function (): void {
    Hoch::leere();
    Hoch::stelle(['access_login' => '1']);
    Hoch::als('mona');
    $vorgang = Hoch::ruf('begin', Hoch::angaben())['draft'];
    foreach ([['bild.php.jpg', Hoch::PNG, 'double_extension'], ['foto.jpg', '<?php echo 1;', 'content'], ['seite.txt', '<html><script>x</script></html>', 'content'], ['skript.php', 'x', 'blocked'], ['film.mp4', 'x', 'type'], ['ohne', 'x', 'no_extension']] as [$name, $daten, $code]) {
        $antwort = Hoch::datei($vorgang, $name, $daten);
        Hoch::gleich([$code, 0], [$antwort['code'] ?? '', Hoch::bestand()[3]], "{$name} abgelehnt, Teile weg");
        Hoch::pruefe(!str_contains($antwort['error'], 'public_upload') && !preg_match('/\{[a-z]+\}/', $antwort['error']), 'mit verständlicher Meldung', $antwort);
    }
    Hoch::pruefe(str_starts_with(Hoch::datei($vorgang, 'film.mp4', 'x')['error'], 'Diese Dateiart ist hier nicht erlaubt. Erlaubt sind: jpg, '), 'Meldung nennt die erlaubten Endungen');
    Hoch::gleich('empty', Hoch::ruf('start', ['draft' => $vorgang, 'name' => 'leer.txt', 'size' => 0])['code'], 'leere Datei');
    Hoch::datei($vorgang, 'bild.png', Hoch::PNG);
    CMS\Services\PublicUpload\PublicUploadSettings::getInstance()->save(['groups' => ['document']]);
    Hoch::gleich(['type', [0, 0, 0]], [Hoch::ruf('complete', ['draft' => $vorgang])['code'], array_slice(Hoch::bestand(), 0, 3)], 'Dateiart seit dem Hochladen abgeschaltet');
});

Hoch::teil('T452-33 Grenzen genau und um eins darüber', static function () use ($mb): void {
    Hoch::leere();
    $start = static fn (string $vorgang, string $name, int $groesse): string => Hoch::ruf('start', ['draft' => $vorgang, 'name' => $name, 'size' => $groesse])['code'] ?? 'ja';
    $beginn = static function (): string {
        Hoch::ohneBegrenzung();

        return Hoch::ruf('begin', Hoch::angaben())['draft'];
    };
    foreach ([['login', ['access_login' => '1', 'max_file_mb' => 2, 'max_files' => 3, 'max_submission_mb' => 5]], ['open', ['access_open' => '1', 'open_max_file_mb' => 2, 'open_max_files' => 3, 'open_max_submission_mb' => 5]]] as [$art, $werte]) {
        Hoch::neueSitzung();
        Hoch::stelle($werte);
        if ($art === 'login') {
            Hoch::als('mona');
        }
        $v = $beginn();
        Hoch::gleich(['ja', 'file_too_large'], [$start($v, 'a.pdf', 2 * $mb), $start($v, 'b.pdf', 2 * $mb + 1)], "{$art}: Größe je Datei");
        Hoch::gleich(['ja', 'submission_too_large', 'ja'], [$start($v, 'b.pdf', 2 * $mb), $start($v, 'c.pdf', $mb + 1), $start($v, 'c.pdf', $mb)], "{$art}: Größe je Einsendung");
        $v = $beginn();
        Hoch::gleich(['ja', 'ja', 'ja', 'too_many_files'], [$start($v, 'a.pdf', 1), $start($v, 'b.pdf', 1), $start($v, 'c.pdf', 1), $start($v, 'd.pdf', 1)], "{$art}: Zahl der Dateien");
        Hoch::leere();
    }

    Hoch::neueSitzung();
    Hoch::als('mona');
    Hoch::ohneBegrenzung();
    Hoch::stelle(['access_login' => '1', 'max_per_hour' => 2]);
    Hoch::gleich([true, true, 'rate_limit', 429], [Hoch::sende()['success'], Hoch::sende()['success'], ($a = Hoch::sende())['code'], $a['status']], 'Einsendungen je Stunde');
    Hoch::als('emil');
    Hoch::gleich(true, Hoch::sende()['success'], 'je Konto gezählt');

    // Gesamtspeicher: ein Eingang von 10 MB, in dem schon 9 MB liegen.
    Hoch::leere();
    Hoch::ohneBegrenzung();
    Hoch::stelle(['access_login' => '1', 'inbox_max_mb' => 10]);
    $voll = Hoch::sende();
    CMS\Database::instance()->execute('UPDATE cms_upload_files SET size_bytes = ? WHERE submission_id = ?', [9 * $mb, Hoch::id($voll)]);
    $v = $beginn();
    Hoch::gleich(['inbox_full', 'ja', 'inbox_full'], [$start($v, 'a.pdf', $mb + 1), $start($v, 'a.pdf', $mb), $start($v, 'b.pdf', 1)], 'Eingang voll, laufende Uploads zählen mit');
    Hoch::ruf('abort', ['draft' => $v]);
    $v = $beginn();
    Hoch::datei($v, 'bild.png', Hoch::PNG);
    CMS\Database::instance()->execute('UPDATE cms_upload_files SET size_bytes = ? WHERE submission_id = ?', [10 * $mb, Hoch::id($voll)]);
    $a = Hoch::ruf('complete', ['draft' => $v]);
    Hoch::gleich(['inbox_full', 507, [1, 1, 1, 0]], [$a['code'], $a['status'], Hoch::bestand()], 'beim Abschluss voll: Meldung, keine Reste');
    UploadRepository::getInstance()->reject(Hoch::id($voll), 1);
    Hoch::gleich([0, true], [UploadRepository::getInstance()->inboxBytes(), Hoch::sende()['success']], 'nach dem Ablehnen ist wieder Platz');

    $v = $beginn();
    Hoch::$frei = 100.0 * $mb + 999;
    Hoch::gleich(['disk_full', 'ja'], [$start($v, 'a.pdf', 1000), $start($v, 'a.pdf', 999)], 'Datenträger fast voll: 100 MB bleiben frei');
    Hoch::$frei = null;
    Hoch::ruf('abort', ['draft' => $v]);
    Hoch::gleich(0, Hoch::bestand()[3], 'keine Teile übrig');
});

Hoch::teil('S453-03 Grenzen nicht zu umgehen', static function () use ($mb, $privat): void {
    Hoch::leere();
    Hoch::stelle(['access_login' => '1', 'max_file_mb' => 8, 'max_files' => 2, 'max_submission_mb' => 10, 'inbox_max_mb' => 10]);
    Hoch::als('mona');
    $start = static fn (string $vorgang, string $name, int $groesse, string $kennung = ''): array => Hoch::ruf('start', ['draft' => $vorgang, 'name' => $name, 'size' => $groesse, 'fingerprint' => $kennung]);
    $v = Hoch::ruf('begin', Hoch::angaben())['draft'];
    // Von der Kennung bleibt serverseitig nichts übrig; jede Anmeldung ist dann ein neuer Upload und zählt.
    Hoch::gleich(['ja', 'submission_too_large', 2], [$start($v, 'a.txt', 8 * $mb, '!!!')['code'] ?? 'ja', $start($v, 'a.txt', 8 * $mb, '!!!')['code'] ?? 'ja', Hoch::bestand()[3]], 'Kennung nur aus Sonderzeichen umgeht keine Grenze');
    Hoch::ruf('abort', ['draft' => $v]);

    // Ein unterbrochener Upload zählt nur mit dem, was da ist. Geht er weiter, muss der Rest noch passen.
    $v = Hoch::ruf('begin', Hoch::angaben())['draft'];
    $alt = $start($v, 'a.txt', 6 * $mb)['id'];
    $sende = static fn (int $ab): array => Hoch::ruf('append', ['draft' => $v, 'id' => $alt, 'offset' => $ab], Hoch::stueck(str_repeat('a', $mb)));
    $sende(0);
    touch($privat . "upload-parts/{$alt}.part", time() - 1000);
    $meine = $_SESSION;
    Hoch::neueSitzung();
    Hoch::als('emil');
    $w = Hoch::ruf('begin', Hoch::angaben())['draft'];
    Hoch::gleich('ja', $start($w, 'b.txt', 8 * $mb)['code'] ?? 'ja', 'unterbrochener Upload hält keinen Platz frei');
    [$emil, $_SESSION] = [$_SESSION, $meine];
    Hoch::als('mona');
    Hoch::gleich(['inbox_full', 507, $mb], [($a = $sende($mb))['code'] ?? 'ja', $a['status'], filesize($privat . "upload-parts/{$alt}.part")], 'fortgesetzt ohne Platz: Meldung, nichts angehängt');
    $meine = $_SESSION;
    $_SESSION = $emil;
    Hoch::als('emil');
    Hoch::ruf('abort', ['draft' => $w]);
    $_SESSION = $meine;
    Hoch::als('mona');
    Hoch::gleich(2 * $mb, $sende($mb)['offset'] ?? 0, 'ist wieder Platz, geht es weiter');
    Hoch::ruf('abort', ['draft' => $v]);
});

Hoch::teil('Fehler beim Ablegen', static function () use ($privat): void {
    Hoch::leere();
    Hoch::ohneBegrenzung();
    Hoch::stelle(['access_invitation' => '1']);
    $einladung = CMS\Services\PublicUpload\UploadInvitationService::getInstance()->create(['label' => 'E'], 1);
    CMS\Services\PublicUpload\UploadAccess::getInstance()->acceptInvitation($einladung['token']);
    $pdo = CMS\Database::instance()->getPdo();
    $pdo->exec("CREATE TRIGGER cms_stoerung BEFORE INSERT ON cms_upload_files FOR EACH ROW BEGIN IF NEW.original_name = 'zwei.png' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Platte voll'; END IF; END");
    $protokoll = ini_set('error_log', '/dev/null');
    $antwort = Hoch::sende(['eins.png' => Hoch::PNG, 'zwei.png' => Hoch::PNG]);
    ini_set('error_log', (string) $protokoll);
    $pdo->exec('DROP TRIGGER cms_stoerung');
    Hoch::gleich(['write', 500, false], [$antwort['code'], $antwort['status'], str_contains(json_encode($antwort), 'Platte')], 'Meldung ohne Angaben aus der Datenbank');
    Hoch::gleich([[0, 0, 0, 0], 0], [Hoch::bestand(), (int) Hoch::wert('SELECT used_submissions FROM cms_upload_invitations WHERE id = ?', [$einladung['id']])], 'kein Eintrag, kein Ordner, Einladung nicht gezählt');

    // Ordner eines Prozesses, der vor dem Commit endete.
    $ordner = PrivateStorageService::getInstance()->path('public-uploads/abcdefghjklm');
    file_put_contents($ordner . 'rest', 'x');
    touch($ordner . '.pending', time() - 86500);
    $fertig = PrivateStorageService::getInstance()->path('public-uploads/mnpqrstuvwxy');
    Hoch::gleich([1, false, true], [UploadRepository::getInstance()->cleanupOrphans(), is_dir($ordner), is_dir($fertig)], 'nur der markierte Ordner verschwindet');
    UploadRepository::removeFolder('MNPQRSTUVWXY');
});

Hoch::leere();
CMS\Services\PublicUpload\PublicUploadSettings::getInstance()->save(['enabled' => '0']);
Hoch::antworten();
