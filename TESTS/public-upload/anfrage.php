<?php
/**
 * Teil von public-upload: echte Anfragen mit Dateien. Eine kleine Datei in der Testinstallation ruft UploadIntake auf, denn Adresse und Oberfläche
 * gehören nicht zur Annahme. Dazu zwei Abschlüsse derselben Einladung in zwei Prozessen (T452-22, S453-06).
 */

declare(strict_types=1);

file_put_contents($site->dir . '/annahme-probe.php', <<<'PHP'
<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
spl_autoload_register(static function (string $class): void {
    $file = __DIR__ . '/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'CMS\\') && is_file($file)) {
        require_once $file;
    }
});
session_start();
\CMS\Bootstrap::instance();
use CMS\Services\PublicUpload\UploadAccess;
use CMS\Services\PublicUpload\UploadIntake;
$annahme = UploadIntake::getInstance();
if (isset($_GET['einladung'])) {
    UploadAccess::getInstance()->acceptInvitation((string) $_GET['einladung']);
}
$antwort = match (true) {
    isset($_GET['einfach']) => $annahme->submit($_POST, $_FILES),
    isset($_POST['action']) => $annahme->handle($_POST, $_FILES),
    default => ['token' => UploadIntake::csrfToken(), 'zeit' => \CMS\Services\Forms\FormSpamGuard::timestampToken(UploadIntake::FORM_KEY, time() - 10)],
};
http_response_code((int) ($antwort['status'] ?? 200));
echo json_encode($antwort, JSON_UNESCAPED_UNICODE);
PHP);

$stelle = static function (string $code) use ($site): mixed {
    $ausgabe = $site->runPhp('require ' . var_export(__DIR__ . '/helfer.php', true) . "; echo '@@' . json_encode((static function () { {$code} })()) . '@@';");
    $teile = explode('@@', $ausgabe);
    T::check(count($teile) === 3 && trim($teile[0]) === '', 'Vorbereitung ohne PHP-Meldung', mb_substr($ausgabe, 0, 1500));

    return json_decode($teile[1] ?? '', true);
};
$ruf = static fn (string $frage, string $jar, ?array $post = null): array => json_decode(($antwort = $site->request('/annahme-probe.php' . $frage, $jar, $post))['body'], true) ?? ['roh' => mb_substr($antwort['body'], 0, 600), 'status' => $antwort['status']];
$ablage = sys_get_temp_dir() . '/upload-probe-' . getmypid();
mkdir($ablage);
$datei = static function (string $name, string $daten) use ($ablage): \CURLFile {
    file_put_contents($ablage . '/' . md5($name), $daten);

    return new \CURLFile($ablage . '/' . md5($name), 'application/octet-stream', $name);
};
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$zahl = static fn (string $sql): int => (int) $site->pdo()->query($sql)->fetchColumn();

T::run('Einfacher Upload ohne JavaScript', static function () use ($site, $stelle, $ruf, $datei, $png, $zahl): void {
    $token = $stelle("Hoch::leere(); Hoch::ohneBegrenzung(); Hoch::stelle(['access_invitation' => '1', 'max_per_hour' => 1000]); return CMS\\Services\\PublicUpload\\UploadInvitationService::getInstance()->create(['label' => 'A', 'max_submissions' => 5], 1)['token'];");
    $jar = $site->newJar();
    $form = $ruf('?einladung=' . $token, $jar);
    $post = ['csrf_token' => $form['token'], '_ts' => $form['zeit'], 'consent' => '1', 'name' => 'Oma'];
    $falsch = $ruf('?einfach=1', $jar, $post + ['files[0]' => $datei('bild.png', $png), 'files[1]' => $datei('skript.php', '<?php')]);
    T::same(['blocked', 422, 0], [$falsch['code'] ?? $falsch, $falsch['status'], $zahl('SELECT COUNT(*) FROM cms_upload_submissions')], 'eine falsche Datei: nichts gespeichert');
    $form = $ruf('', $jar);
    $post = ['csrf_token' => $form['token']] + $post;
    $gut = $ruf('?einfach=1', $jar, $post + ['files[0]' => $datei('bild.png', $png), 'files[1]' => $datei('notiz.txt', 'Hallo')]);
    T::check(($gut['success'] ?? false) === true, 'zwei Dateien angenommen', (string) json_encode($gut));
    $nochmal = $ruf('?einfach=1', $jar, $post + ['files[0]' => $datei('bild.png', $png)]);
    T::same([$gut['reference'] ?? '', 1, 2, 1], [$nochmal['reference'] ?? '', $zahl('SELECT COUNT(*) FROM cms_upload_submissions'), $zahl('SELECT COUNT(*) FROM cms_upload_files'), $zahl('SELECT used_submissions FROM cms_upload_invitations')], 'Doppelklick: dieselbe Vorgangsnummer, einmal gezählt');
    T::same(['name' => 'Oma', 'dateien' => 2], ['name' => $site->pdo()->query('SELECT sender_name FROM cms_upload_submissions')->fetchColumn(), 'dateien' => count(glob($site->dir . '/private/public-uploads/*/' . str_repeat('[0-9a-f]', 32)) ?: [])], 'Angaben und Dateien da');
    $form = $ruf('', $jar);
    $leer = $ruf('?einfach=1', $jar, ['csrf_token' => $form['token']] + $post);
    T::same('no_files', $leer['code'] ?? $leer, 'ohne Datei eine Meldung');
    $form = $ruf('', $jar);
    $grenze = (int) CMS_upload_grenze();
    $zuviel = $ruf('?einfach=1', $jar, ['csrf_token' => $form['token']] + $post + ['files[0]' => $datei('gross.txt', str_repeat('a', $grenze + 1))]);
    T::same('file_too_large', $zuviel['code'] ?? $zuviel, 'über upload_max_filesize: Meldung statt stiller Ablehnung');
    $fremd = $ruf('?einfach=1', $site->newJar(), $post + ['files[0]' => $datei('bild.png', $png)]);
    T::same([403, false], [$fremd['status'], $fremd['success'] ?? true], 'ohne Sitzung nichts');
});

T::run('Teilstücke über echte Anfragen', static function () use ($site, $ruf, $datei, $png, $stelle): void {
    $token = $stelle("return CMS\\Services\\PublicUpload\\UploadInvitationService::getInstance()->create(['label' => 'B', 'max_submissions' => 5], 1)['token'];");
    $jar = $site->newJar();
    $form = $ruf('?einladung=' . $token, $jar);
    $daten = '%PDF-1.4' . "\n" . str_repeat("%\xe2\xe3\n1 0 obj\n", 300000);
    $antwort = $ruf('', $jar, ['action' => 'begin', 'csrf_token' => $form['token'], '_ts' => $form['zeit'], 'consent' => '1']);
    $vorgang = $antwort['draft'] ?? '';
    $antwort = $ruf('', $jar, ['action' => 'start', 'csrf_token' => $antwort['new_token'], 'draft' => $vorgang, 'name' => 'bericht.pdf', 'size' => (string) strlen($daten)]);
    $id = $antwort['id'] ?? '';
    T::check(strlen($daten) > (int) ($antwort['chunk_size'] ?? 0), 'Datei größer als eine Anfrage', strlen($daten) . ' / ' . json_encode($antwort));
    for ($ab = 0; $ab < strlen($daten) && !empty($antwort['success']); $ab += $groesse) {
        $groesse ??= $antwort['chunk_size'];
        $antwort = $ruf('', $jar, ['action' => 'append', 'csrf_token' => $antwort['new_token'], 'draft' => $vorgang, 'id' => $id, 'offset' => (string) $ab, 'chunk' => $datei('blob', substr($daten, $ab, $groesse))]);
    }
    T::check(!empty($antwort['complete']), 'alle Teilstücke angekommen', (string) json_encode($antwort));
    $antwort = $ruf('', $jar, ['action' => 'complete', 'csrf_token' => $antwort['new_token'], 'draft' => $vorgang]);
    T::same(hash('sha256', $daten), $site->pdo()->query("SELECT sha256 FROM cms_upload_files WHERE original_name = 'bericht.pdf'")->fetchColumn(), 'Datei vollständig');
    $pfad = '/private/public-uploads/' . strtolower((string) ($antwort['reference'] ?? 'fehlt')) . '/';
    T::check(is_dir($site->dir . $pfad) && str_contains((string) file_get_contents($site->dir . $pfad . '.htaccess'), 'denied'), 'Ordner mit Zugriffssperre');
});

T::run('T452-22 Zwei Abschlüsse zugleich', static function () use ($site, $stelle, $zahl): void {
    for ($lauf = 0; $lauf < 4; $lauf++) {
        $sitzungen = $stelle("Hoch::leere(); Hoch::ohneBegrenzung();
            \$neu = CMS\\Services\\PublicUpload\\UploadInvitationService::getInstance()->create(['label' => 'Eine'], 1); \$sitzungen = [];
            foreach ([1, 2, 3] as \$n) { Hoch::neueSitzung(); CMS\\Services\\PublicUpload\\UploadAccess::getInstance()->acceptInvitation(\$neu['token']);
                \$vorgang = Hoch::ruf('begin', Hoch::angaben())['draft']; Hoch::datei(\$vorgang, 'bild.png', Hoch::PNG); \$sitzungen[] = [\$vorgang, base64_encode(serialize(\$_SESSION))]; }
            return \$sitzungen;");
        $start = microtime(true) + 1.0;
        $laeufe = [];
        foreach ($sitzungen ?? [] as $nummer => [$vorgang, $sitzung]) {
            $skript = $site->dir . "/private/abschluss-{$nummer}.php";
            file_put_contents($skript, "<?php\nrequire_once __DIR__ . '/live-prepend.php';\nrequire dirname(__DIR__) . '/config.php';\nspl_autoload_register(static function (string \$class): void { \$file = dirname(__DIR__) . '/core/' . str_replace('\\\\', '/', substr(\$class, 4)) . '.php'; if (str_starts_with(\$class, 'CMS\\\\') && is_file(\$file)) { require_once \$file; } });\n"
                . 'require ' . var_export(__DIR__ . '/helfer.php', true) . "; \$_SESSION = unserialize(base64_decode('{$sitzung}'));\n"
                . "while (microtime(true) < {$start}) { usleep(200); } \$a = Hoch::ruf('complete', ['draft' => '{$vorgang}']); echo json_encode([\$a['success'], \$a['code'] ?? '']);");
            $laeufe[] = [proc_open([PHP_BINARY, $skript], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre), $rohre, $skript];
        }
        $antworten = [];
        foreach ($laeufe as [$prozess, $rohre, $skript]) {
            $antworten[] = stream_get_contents($rohre[1]) . stream_get_contents($rohre[2]);
            proc_close($prozess);
            unlink($skript);
        }
        sort($antworten);
        T::same(['[false,"invitation"]', '[false,"invitation"]', '[true,""]'], $antworten, 'einer angenommen, die anderen abgelehnt');
        T::same([1, 1, 1, 0], [$zahl('SELECT COUNT(*) FROM cms_upload_submissions'), $zahl('SELECT used_submissions FROM cms_upload_invitations'), count(glob($site->dir . '/private/public-uploads/*', GLOB_ONLYDIR) ?: []), count(glob($site->dir . '/private/upload-parts/*.part') ?: [])], 'eine Einsendung, einmal gezählt, keine Reste');
    }
});

foreach (glob($ablage . '/*') ?: [] as $rest) {
    unlink($rest);
}
rmdir($ablage);
unlink($site->dir . '/annahme-probe.php');
$stelle("Hoch::leere(); CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->save(['enabled' => '0']); return true;");

/** `upload_max_filesize` dieses PHP in Byte. */
function CMS_upload_grenze(): int
{
    return ini_parse_quantity((string) ini_get('upload_max_filesize'));
}
