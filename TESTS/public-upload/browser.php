<?php
/**
 * Teil von public-upload: die Upload-Seite im Browser bei 390 und 1280 Pixeln, mit und ohne JavaScript, mit Tastatur und axe (T452-34), dazu die
 * Verwaltung. Startet `browser.cjs`; zwischen den Abschnitten stellt es die Seite über kleine Skripte um.
 */

declare(strict_types=1);

T::run('T452-34 Upload-Seite im Browser', static function () use ($site, $stelle, $pdo): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $ordner = sys_get_temp_dir() . '/upload-browser-' . getmypid();
    mkdir($ordner);
    file_put_contents($ordner . '/bild.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkM+M/HgAFTgJ/lR7+iQAAAABJRU5ErkJggg=='));
    file_put_contents($ordner . '/notiz.txt', "Eine Notiz\n");
    file_put_contents($ordner . '/gross.txt', str_repeat("Zeile mit Umlauten und mehr\n", 190000));
    file_put_contents($ordner . '/boese.php', '<?php echo 1;');
    file_put_contents($ordner . '/falsch.pdf', 'kein PDF');
    $links = $stelle("Hoch::leere(); Hoch::ohneBegrenzung(); CMS\\Database::instance()->execute('DELETE FROM cms_login_attempts');
        Hoch::stelle(['access_login' => '1', 'access_password' => '1', 'password' => 'Sesam öffne dich', 'access_invitation' => '1', 'max_per_hour' => 100, 'field_name' => 'required', 'field_message' => 'optional', 'intro_de' => 'Schick uns deine Unterlagen.', 'privacy_de' => 'Wir löschen die Dateien nach 90 Tagen.']);
        \$neu = CMS\\Services\\PublicUpload\\UploadInvitationService::getInstance()->create(['label' => 'Browser', 'max_submissions' => 50, 'days' => 5], 1); return ['einladung' => \$neu['token'], 'nummer' => \$neu['id']];");
    $laufe = static function (string $abschnitt) use ($node, $site, $links, $ordner): void {
        putenv('CMS_UPLOAD_ADMIN=' . LiveSite::ADMIN_USER . "\n" . LiveSite::ADMIN_PASSWORD);
        $zeilen = [];
        exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, $abschnitt, $ordner, (string) json_encode($links)])) . ' 2>&1', $zeilen, $code);
        $fertig = false;
        foreach ($zeilen as $zeile) {
            $ergebnis = json_decode($zeile, true);
            if (is_array($ergebnis) && isset($ergebnis['label'])) {
                T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) ($ergebnis['detail'] ?? ''));
            } else {
                $fertig = $fertig || $zeile === 'fertig';
                if (str_starts_with($zeile, 'axe-core fehlt')) {
                    T::info($zeile);
                }
            }
        }
        T::check($code === 0 && $fertig, "{$abschnitt}: Ablauf vollständig", implode("\n", array_slice($zeilen, -25)));
    };
    $laufe('zugang');
    $laufe('hochladen');
    $namen = $pdo->query('SELECT DISTINCT original_name FROM cms_upload_files ORDER BY original_name')->fetchAll(PDO::FETCH_COLUMN);
    T::same(['bild.png', 'gross.txt', 'notiz.txt'], $namen, 'angekommen ist, was angenommen wurde');
    T::same([hash_file('sha256', $ordner . '/gross.txt')], array_values(array_unique($pdo->query("SELECT sha256 FROM cms_upload_files WHERE original_name = 'gross.txt'")->fetchAll(PDO::FETCH_COLUMN))), 'fortgesetzte Datei ist vollständig');
    T::same([], glob($site->dir . '/private/upload-parts/*.part') ?: [], 'keine Reste abgebrochener Uploads');
    $stelle("Hoch::ohneBegrenzung(); Hoch::stelle(['access_open' => '1', 'max_per_hour' => 100, 'open_max_per_hour' => 50]); return 1;");
    $laufe('offen');
    $stelle("Hoch::stelle(['access_invitation' => '1']); return 1;");
    $laufe('verwaltung');
    foreach (glob($ordner . '/*') ?: [] as $rest) {
        unlink($rest);
    }
    rmdir($ordner);
});
