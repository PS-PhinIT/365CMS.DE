<?php
/**
 * Teil von public-upload: die Seite „Eingegangene Dateien“ ohne JavaScript, mit Konten mit und ohne Adminrolle (T452-40, T452-41; S453-02, S453-09,
 * S453-10), dazu Abbruch und zwei Klicks zugleich.
 */

declare(strict_types=1);

const EINGANG = '/admin/upload-inbox';

// vera: nur Eingang, mit Medien und Downloads; paul: nur Eingang; emil: Redaktion ohne das Recht.
foreach (['vera' => 'vertrieb', 'paul' => 'posteingang'] as $name => $rolle) {
    $site->createUser($name, 'Hochladen-Kennwort-7!' . $name, $rolle);
    $site->grant($rolle, 'uploads.inbox');
}
$site->grant('vertrieb', 'manage_media');
$site->grant('vertrieb', 'manage_downloads');

$pdo = $site->pdo();
$zahl = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
$jar = static function (string $konto) use ($site): string {
    static $jars = [];

    return $jars[$konto] ??= $site->login($konto, $konto === LiveSite::ADMIN_USER ? LiveSite::ADMIN_PASSWORD : 'Hochladen-Kennwort-7!' . $konto) ?? throw new RuntimeException("Anmeldung {$konto}");
};
$dom = static fn (array $antwort): \Dom\HTMLDocument => \Dom\HTMLDocument::createFromString($antwort['body'] ?: '<p></p>', LIBXML_NOERROR);
$folge = static function (string $konto, array $antwort) use ($site, $jar, $dom): \Dom\HTMLDocument {
    for ($mal = 0; $mal < 4 && in_array($antwort['status'], [302, 303], true); $mal++) {
        $antwort = $site->request(explode('#', str_replace($site->base, '', $antwort['location']))[0], $jar($konto));
    }

    return $dom($antwort);
};
$hole = static fn (string $konto, string $adresse): \Dom\HTMLDocument => $folge($konto, $site->request($adresse, $jar($konto)));
$text = static fn (?\Dom\Element $element): string => trim((string) preg_replace('/\s+/u', ' ', (string) $element?->textContent));
/** Formular mit dem angegebenen Knopf abschicken, wie ein Browser ohne JavaScript; `$eingaben` ersetzt Felder. */
$sende = static function (string $konto, \Dom\HTMLDocument $seite, string $auswahl, array $eingaben = []) use ($site, $jar, $folge, $text): \Dom\HTMLDocument {
    $form = $seite->querySelector($auswahl);
    if (!T::check($form !== null, "{$konto}: Formular {$auswahl} ist da", mb_substr($text($seite->querySelector('#cms-main') ?? $seite->body), 0, 700))) {
        return $seite;
    }
    $felder = [...$form->querySelectorAll('input, select'), ...($form->id !== '' ? $seite->querySelectorAll('[form="' . $form->id . '"]') : [])];
    $werte = [];
    foreach ($felder as $feld) {
        $name = (string) $feld->getAttribute('name');
        if ($name === '' || $feld->hasAttribute('disabled') || ($feld->getAttribute('type') === 'checkbox' && !$feld->hasAttribute('checked'))) {
            continue;
        }
        $wert = $feld->tagName === 'SELECT' ? (string) ($feld->querySelector('option[selected]') ?? $feld->querySelector('option'))?->getAttribute('value') : (string) $feld->getAttribute('value');
        str_ends_with($name, '[]') ? $werte[substr($name, 0, -2)][] = $wert : $werte[$name] = $wert;
    }

    return $folge($konto, $site->request((string) $form->getAttribute('action'), $jar($konto), $eingaben + $werte));
};
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
/** Einsendungen von mona anlegen. @return list<int> Nummern */
$neu = static fn (string $liste): array => $stelle("Hoch::stelle(['access_login' => '1', 'max_per_hour' => 1000, 'extensions' => 'jpg, png, txt']); Hoch::als('mona'); return array_map(static function (array \$dateien): int { \$antwort = Hoch::sende(\$dateien, ['name' => 'Mona <b>X</b>', 'email' => 'mona@example.test', 'message' => \"Bitte\\n<script>alert(1)</script>\"]); return Hoch::id(\$antwort) ?: throw new RuntimeException(json_encode(\$antwort)); }, {$liste});") ?? [];
$datei = static fn (int $einsendung, int $nummer = 0): array => $pdo->query("SELECT f.*, s.reference, s.status FROM cms_upload_files f JOIN cms_upload_submissions s ON s.id = f.submission_id WHERE f.submission_id = {$einsendung} ORDER BY f.id LIMIT 1 OFFSET {$nummer}")->fetch(PDO::FETCH_ASSOC) ?: [];

T::run('Seite ohne Einsendungen', static function () use ($site, $stelle, $hole, $jar, $pdo): void {
    $stelle('Hoch::leere(); return true;');
    $seite = $hole(LiveSite::ADMIN_USER, EINGANG);
    T::check($seite->querySelector('[data-upload-empty]') !== null && $seite->querySelector('[data-upload-filter]') === null, 'nur ein Hinweis, kein Filter');
    T::same([null, 0], [$seite->querySelector('#cms-sidebar [data-badge="public_uploads"]'), $seite->querySelectorAll('form[data-bulk]')->length], 'kein Zähler, keine Leiste');
    T::check($seite->querySelector('a[href$="/admin/upload-inbox"]') !== null, 'Menüpunkt da', implode(' ', array_map(static fn (\Dom\Element $link): string => (string) $link->getAttribute('href'), [...$seite->querySelectorAll('aside a, nav a')])));
});

T::run('Vor dem Datenbank-Update', static function () use ($site, $hole, $jar, $pdo): void {
    $pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('public_uploads_open', '1', 1)");
    $pdo->exec('RENAME TABLE cms_upload_files TO cms_upload_files_weg');
    array_map(unlink(...), glob($site->dir . '/cache/db_runtime_*') ?: []);
    try {
        foreach ([EINGANG, EINGANG . '?id=1', EINGANG . '?file=1', '/admin', '/'] as $adresse) {
            $antwort = $site->request($adresse, $jar(LiveSite::ADMIN_USER));
            T::check($antwort['status'] < 400, "{$adresse} ohne Tabelle kein Fehler", (string) $antwort['status']);
        }
        T::check($hole(LiveSite::ADMIN_USER, EINGANG)->querySelector('[data-upload-not-ready], [data-upload-empty]') !== null, 'die Seite nennt das Datenbank-Update oder ist leer');
    } finally {
        $da = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'cms_upload_files'")->fetchColumn();
        $pdo->exec($da === 1 ? 'DROP TABLE cms_upload_files_weg' : 'RENAME TABLE cms_upload_files_weg TO cms_upload_files');
    }
});

T::run('S453-09 Rechte', static function () use ($site, $hole, $jar, $neu, $datei, $zahl, $text): void {
    [$id] = $neu("[['bild.png' => Hoch::PNG]]");
    $nummer = $datei($id)['id'];
    foreach (['' => null, 'emil' => 'emil', 'mona' => 'mona'] as $konto) {
        foreach (['', "?id={$id}", "?file={$nummer}", "?preview={$nummer}"] as $frage) {
            $antwort = $site->request(EINGANG . $frage, $konto === null ? $site->newJar() : $jar($konto));
            T::check(in_array($antwort['status'], [302, 303, 403], true) && !str_contains($antwort['body'], 'bild.png') && !str_contains($antwort['body'], 'PNG'), ($konto ?? 'Gast') . ' ohne Recht: ' . EINGANG . $frage, $antwort['status'] . ' ' . $antwort['location']);
        }
        $site->request(EINGANG, $konto === null ? $site->newJar() : $jar($konto), ['action' => 'bulk', 'bulk_action' => 'delete', 'bulk_confirmed' => '1', 'ids' => [(string) $id]]);
    }
    T::same(1, $zahl("SELECT COUNT(*) FROM cms_upload_submissions WHERE id = {$id}"), 'ohne Recht nichts gelöscht');

    $liste = $hole('paul', EINGANG);
    T::check($liste->querySelector("[data-submission=\"{$id}\"]") !== null, 'Recht ohne Adminrolle: Liste');
    $werte = array_map(static fn (\Dom\Element $option): string => (string) $option->getAttribute('value'), [...$liste->querySelectorAll('select[name="bulk_action"] option')]);
    T::same(['', 'reject', 'delete'], $werte, 'ohne Recht am Ziel keine Übernahme in der Liste');
    $seite = $hole('paul', EINGANG . "?id={$id}");
    T::check($seite->querySelector('[data-upload-take]') === null && $seite->querySelector('[data-upload-no-right]') !== null, 'und nicht in der Einsendung');
    $token = (string) $seite->querySelector('[data-upload-close] input[name="csrf_token"]')?->getAttribute('value');
    foreach (['media', 'download'] as $ziel) {
        $site->request(EINGANG, $jar('paul'), ['csrf_token' => $token, 'action' => 'files', 'submission_id' => (string) $id, 'bulk_action' => $ziel, 'ids' => [(string) $nummer]]);
        $token = (string) $hole('paul', EINGANG . "?id={$id}")->querySelector('[data-upload-close] input[name="csrf_token"]')?->getAttribute('value');
    }
    T::same(['', 'new'], [(string) $datei($id)['target_type'], $datei($id)['status']], 'auch gefälscht keine Übernahme ohne Recht am Ziel');
    $antwort = $site->request(EINGANG, $jar('vera'), ['csrf_token' => 'falsch', 'action' => 'files', 'submission_id' => (string) $id, 'bulk_action' => 'media', 'ids' => [(string) $nummer]]);
    T::same('', (string) $datei($id)['target_type'], 'ohne gültiges Token nichts');
});

T::run('Einsendung, Herunterladen und Vorschau', static function () use ($site, $hole, $jar, $neu, $datei, $text, $png): void {
    [$id] = $neu("[['bild.jpg' => Hoch::foto(), 'notiz.txt' => 'Hallo Vera']]");
    $antwort = $site->request(EINGANG . "?id={$id}", $jar('vera'));
    T::check(!str_contains($antwort['body'], '<script>alert(1)') && !str_contains($antwort['body'], 'Mona <b>'), 'Angaben des Absenders maskiert');
    $seite = $hole('vera', EINGANG . "?id={$id}");
    T::check(str_contains($text($seite->querySelector('[data-upload-facts]')), 'mona@example.test') && str_contains($text($seite->querySelector('[data-upload-message]')), 'alert(1)'), 'Absender und Nachricht da');
    T::same(['off', 'unchecked', 1], [$seite->querySelector('[data-upload-scanner]')?->getAttribute('data-upload-scanner'), $seite->querySelector('[data-upload-scan]')?->getAttribute('data-upload-scan'), $seite->querySelectorAll('img[src*="preview="]')->length], 'Hinweis ohne Prüf-Plugin, Prüfergebnis, eine Vorschau');
    [$bild, $notiz] = [$datei($id), $datei($id, 1)];

    $antwort = $site->request(EINGANG . "?file={$notiz['id']}", $jar('vera'));
    $kopf = static fn (string $name): string => implode(' | ', $antwort['headers'][$name] ?? []);
    T::same([200, 'Hallo Vera', 'application/octet-stream', 'nosniff', "default-src 'none'; sandbox"], [$antwort['status'], $antwort['body'], $kopf('content-type'), $kopf('x-content-type-options'), $kopf('content-security-policy')], 'Datei mit eigener CSP');
    T::check(str_starts_with($kopf('content-disposition'), 'attachment') && str_contains($kopf('content-disposition'), 'notiz.txt') && str_contains($kopf('cache-control'), 'no-store'), 'nur als Anhang, nicht zwischengespeichert', (string) json_encode($antwort['headers']));

    $antwort = $site->request(EINGANG . "?preview={$bild['id']}", $jar('vera'));
    T::same([200, 'image/jpeg', "default-src 'none'; sandbox", "\xff\xd8", false], [$antwort['status'], $antwort['headers']['content-type'][0] ?? '', implode(' | ', $antwort['headers']['content-security-policy'] ?? []), substr($antwort['body'], 0, 2), str_contains($antwort['body'], 'GPSORT')], 'Vorschau neu berechnet');
    T::same([404, ''], array_values(array_intersect_key($site->request(EINGANG . "?preview={$notiz['id']}", $jar('vera')), ['status' => 1, 'body' => 1])), 'keine Vorschau für Text');
    T::check(str_contains($text($hole('vera', EINGANG . '?file=999999')->querySelector('#cms-main')), 'nicht mehr im Eingang'), 'fehlende Datei: Meldung statt Fehler');
    T::check(str_contains($text($hole('vera', EINGANG . '?id=999999')->querySelector('#cms-main')), 'nicht mehr'), 'fehlende Einsendung ebenso');
});

T::run('T452-40 Eine eingesandte Datei ist nirgends öffentlich', static function () use ($site, $neu, $datei, $jar): void {
    [$id] = $neu("[['GEHEIMNIS.txt' => 'streng-geheimer-inhalt']]");
    $zeile = $datei($id);
    $ordner = strtolower($zeile['reference']);
    T::check(is_file("{$site->dir}/private/public-uploads/{$ordner}/{$zeile['stored_name']}"), 'Datei liegt im privaten Speicher');
    foreach (['/uploads/GEHEIMNIS.txt', "/uploads/public-uploads/{$ordner}/{$zeile['stored_name']}", "/public-uploads/{$ordner}/{$zeile['stored_name']}", '/download/geheimnis', '/downloads', '/media/GEHEIMNIS.txt', '/search?q=GEHEIMNIS',
        '/api/v1/media', '/sitemap.xml', '/feed', EINGANG . "?file={$zeile['id']}", "/admin/media?file=public-uploads/{$ordner}/{$zeile['stored_name']}"] as $adresse) {
        foreach ([$site->newJar(), $jar('mona')] as $wer => $glas) {
            $antwort = $site->request($adresse, $glas);
            T::check(!str_contains($antwort['body'], 'streng-geheimer') && !str_contains($antwort['body'], 'GEHEIMNIS.txt') && $antwort['status'] < 500, ($wer === 0 ? 'Gast' : 'Mitglied') . " {$adresse}", $antwort['status'] . ' ' . mb_substr($antwort['body'], 0, 200));
        }
    }
    // Webserver ohne Auswertung von .htaccess liefern private/ sonst aus; der eingebaute Testserver gehört dazu. Geprüft wird die Sperre selbst.
    T::check(str_contains((string) file_get_contents("{$site->dir}/private/public-uploads/{$ordner}/.htaccess"), 'denied'), 'Ordner gesperrt');
});

T::run('T452-41 Übernehmen über die Seite', static function () use ($site, $hole, $sende, $neu, $datei, $zahl, $text, $pdo): void {
    @mkdir("{$site->dir}/uploads/eingang", 0755, true);
    [$id] = $neu("[['a.jpg' => Hoch::foto(), 'b.txt' => 'Text B', 'c.txt' => 'Text C']]");
    $seite = $hole('vera', EINGANG . "?id={$id}");
    $ordner = array_map(static fn (\Dom\Element $option): string => (string) $option->getAttribute('value'), [...$seite->querySelectorAll('#uploadFolder option')]);
    T::check(in_array('eingang', $ordner, true) && in_array('', $ordner, true), 'Ordner zur Auswahl', implode(', ', $ordner));
    $ergebnis = $sende('vera', $seite, '[data-upload-take]', ['bulk_action' => 'media', 'folder' => 'eingang', 'ids' => [(string) $datei($id)['id']]]);
    T::check(str_contains($text($ergebnis->querySelector('#cms-main')), '1 Datei übernommen.') && $ergebnis->querySelector('[data-upload-target="media"]') !== null, 'eine Datei, Meldung und Ziel', mb_substr($text($ergebnis->querySelector('#cms-main')), 0, 500));
    $zeile = $datei($id);
    $inhalt = (string) @file_get_contents("{$site->dir}/uploads/{$zeile['target_ref']}");
    T::check(str_starts_with((string) $zeile['target_ref'], 'eingang/') && $inhalt !== '' && !str_contains($inhalt, 'GPSORT') && !str_contains($inhalt, 'GEHEIMKAMERA'), 'im Ordner, ohne Standort und Kameradaten', (string) json_encode($zeile));
    // Dieselbe Seite noch einmal abgeschickt: die alte Ansicht kennt die Übernahme nicht.
    $sende('vera', $seite, '[data-upload-take]', ['csrf_token' => $ergebnis->querySelector('[data-upload-take] input[name="csrf_token"]')->getAttribute('value'), 'bulk_action' => 'download', 'ids' => [(string) $zeile['id']]]);
    T::same([$zeile['target_ref'], 'media'], [$datei($id)['target_ref'], $datei($id)['target_type']], 'dieselbe Datei kommt nicht ein zweites Mal an');
    $entwuerfe = $zahl('SELECT COUNT(*) FROM cms_downloads_items');
    $ergebnis = $sende('vera', $hole('vera', EINGANG . "?id={$id}"), '[data-upload-take]', ['bulk_action' => 'download']);
    T::same(['accepted', $entwuerfe + 2, 'accepted'], [$datei($id)['status'], $zahl('SELECT COUNT(*) FROM cms_downloads_items'), $ergebnis->querySelector('[data-upload-status]')?->getAttribute('data-upload-status')], 'die übrigen als zwei Download-Entwürfe, Einsendung fertig');
    T::same(0, $zahl("SELECT COUNT(*) FROM cms_downloads_items WHERE status <> 'draft'"), 'nichts veröffentlicht');
    T::same(null, $ergebnis->querySelector('a[href^="/admin/media?"]'), 'ohne Adminrolle kein Link auf gesperrte Seiten');
    T::check($hole(LiveSite::ADMIN_USER, EINGANG . "?id={$id}")->querySelector('a[href*="/admin/media?path=eingang"]') !== null, 'mit Adminrolle Link zur Datei');
});

T::run('Liste: Filter, Seiten und Mehrfachauswahl', static function () use ($stelle, $hole, $sende, $neu, $datei, $zahl, $text, $pdo): void {
    $stelle('Hoch::leere(); return true;');
    [$a, $b, $c] = $neu("[['a.txt' => 'Text A'], ['b.txt' => 'Text B'], ['c.txt' => 'Text C']]");
    $pdo->exec("INSERT INTO cms_upload_invitations (label, token_hash, max_submissions, used_submissions, expires_at, created_at, updated_at) VALUES ('Messe', '" . str_repeat('a', 64) . "', 1, 1, '2030-01-01', NOW(), NOW())");
    $einladung = (int) $pdo->lastInsertId();
    $pdo->exec("UPDATE cms_upload_submissions SET access_mode = 'invitation', invitation_id = {$einladung} WHERE id = {$b}");
    $zeilen = static fn (\Dom\HTMLDocument $seite): array => array_map(static fn (\Dom\Element $zeile): int => (int) $zeile->getAttribute('data-submission'), [...$seite->querySelectorAll('[data-submission]')]);
    T::same([[$c, $b, $a], [$b], [$b], [$c, $a], [$a], []], array_map(static fn (string $frage): array => $zeilen($hole('vera', EINGANG . $frage)),
        ['', '?access=invitation', "?invitation={$einladung}", '?access=login&status=new', '?q=a.txt', '?status=rejected']), 'Filter nach Zugang, Einladung, Status und Suche');

    // Ablehnen und löschen erst nach der Zwischenseite, ganz ohne JavaScript.
    $frage = $sende('vera', $hole('vera', EINGANG . '?access=login'), '#uploadInboxBulk', ['bulk_action' => 'reject', 'ids' => [(string) $a]]);
    T::same(['new', true], [$datei($a)['status'], $frage->querySelector('[data-bulk-confirm]') !== null], 'Ablehnen fragt nach');
    $ergebnis = $sende('vera', $frage, '[data-bulk-confirm]');
    T::same(['rejected', '', [$c, $a]], [$datei($a)['status'], $datei($a)['stored_name'], $zeilen($ergebnis)], 'abgelehnt, Datei weg, Filter bleibt');
    $frage = $sende('vera', $hole('vera', EINGANG . "?id={$b}"), '[data-upload-close]', ['bulk_action' => 'delete']);
    T::check($frage->querySelector('[data-bulk-confirm]') !== null && $datei($b) !== [], 'Löschen fragt nach');
    T::same(EINGANG . "?id={$b}", $frage->querySelector('[data-bulk-confirm] a.btn')?->getAttribute('href'), 'Abbrechen führt zurück zur Einsendung');
    $ergebnis = $sende('vera', $frage, '[data-bulk-confirm]');
    T::same([0, [$c, $a]], [$zahl("SELECT COUNT(*) FROM cms_upload_submissions WHERE id = {$b}"), $zeilen($ergebnis)], 'gelöscht, zurück zur Liste');

    [$d] = $neu("[['d.txt' => 'Text D', 'e.txt' => 'Text E']]");
    $ergebnis = $sende('vera', $hole('vera', EINGANG), '#uploadInboxBulk', ['bulk_action' => 'media', 'folder' => 'eingang', 'ids' => [(string) $c, (string) $d]]);
    T::check(str_contains($text($ergebnis->querySelector('#cms-main')), '2 Einsendungen übernommen.'), 'Meldung', mb_substr($text($ergebnis->querySelector('#cms-main')), 0, 700));
    T::same(['accepted', 'accepted', 3], [$datei($c)['status'], $datei($d)['status'], $zahl("SELECT COUNT(*) FROM cms_upload_files WHERE target_ref LIKE 'eingang/%' AND submission_id IN ({$c}, {$d})")], 'zwei Einsendungen in einen Ordner');

    $pdo->exec("INSERT INTO cms_upload_submissions (reference, access_mode, status, created_at, updated_at) VALUES " . implode(', ', array_map(static fn (int $n): string => sprintf("('FUELL%07d', 'login', 'rejected', '2020-01-01 00:00:00', '2020-01-01 00:00:00')", $n), range(1, 60))));
    $seite = $hole('vera', EINGANG . '?status=rejected&page=3');
    T::same([11, '3', '61'], [count($zeilen($seite)), $seite->querySelector('[data-list-pagination]')?->getAttribute('data-page'), $seite->querySelector('[data-list-pagination]')?->getAttribute('data-total')], 'seitenweise, Filter bleibt');
    $pdo->exec("DELETE FROM cms_upload_submissions WHERE reference LIKE 'FUELL%'");
});

T::run('S453-10 Zähler in Menü und Dashboard', static function () use ($site, $stelle, $neu, $hole, $text): void {
    $stelle('Hoch::leere(); return true;');
    $admin = LiveSite::ADMIN_USER;
    T::check(!str_contains($text($hole($admin, '/admin')->body), 'Einsendung mit Dateien'), 'nichts offen: kein Hinweis');
    $neu("[['a.txt' => 'Text A']]");
    $seite = $hole($admin, '/admin');
    T::check(str_contains($text($seite->body), '1 neue Einsendung mit Dateien'), 'Hinweis auf dem Dashboard');
    T::check(str_contains($text($seite->body), '1 neue Einsendung '), 'Zahl im Menü');
    T::check(!str_contains($text($hole('paul', EINGANG)->body), 'Fehler 500'), 'auch ohne Adminrolle');
});

T::run('S453-12 Prüfung durch ein Plugin', static function () use ($site, $stelle, $hole, $sende, $neu, $datei, $text, $pdo): void {
    [$id] = $neu("[['a.txt' => 'Text A', 'b.txt' => 'Text B']]");
    $vorspann = "{$site->dir}/private/live-prepend.php";
    $bisher = (string) file_get_contents($vorspann);
    // Das Plugin meldet nur a.txt als sauber.
    file_put_contents($vorspann, $bisher . <<<'PHP'

spl_autoload_register(static function (string $klasse): void {
    if ($klasse === 'CMS\Services\PublicUpload\UploadRepository') {
        require_once ABSPATH . 'core/Services/PublicUpload/UploadRepository.php';
        CMS\Hooks::addFilter('cms_public_upload_scan', static fn (string $stand, string $pfad, array $datei): string => $datei['name'] === 'a.txt' ? 'clean' : 'infected');
    }
}, true, true);
PHP);
    sleep(3); // OPcache prüft geänderte Dateien nur alle zwei Sekunden
    try {
        $seite = $hole('vera', EINGANG . "?id={$id}");
        T::same(['on', 0], [$seite->querySelector('[data-upload-scanner]')?->getAttribute('data-upload-scanner'), $seite->querySelectorAll('[data-upload-take]')->length], 'ungeprüft: keine Übernahme');
        $seite = $sende('vera', $seite, '[data-upload-rescan]');
        T::same(['clean', 'infected', 1, 1], [$datei($id)['scan_result'], $datei($id, 1)['scan_result'], $seite->querySelectorAll('input[name="ids[]"][form]:not([disabled])')->length, $seite->querySelectorAll('input[name="ids[]"][form][disabled]')->length], 'erneut geprüft: nur die saubere ist wählbar');
        $sende('vera', $seite, '[data-upload-take]', ['bulk_action' => 'media', 'ids' => [(string) $datei($id)['id'], (string) $datei($id, 1)['id']]]);
        T::same(['media', ''], [(string) $datei($id)['target_type'], (string) $datei($id, 1)['target_type']], 'auch gefälscht kommt die andere nicht durch');
    } finally {
        file_put_contents($vorspann, $bisher);
        sleep(3);
    }
});

T::run('Abbruch beim Übernehmen', static function () use ($site, $stelle, $neu, $datei, $zahl): void {
    $kopf = 'require ' . var_export(__DIR__ . '/helfer.php', true) . ';';
    $treffer = static fn (string $name): int => count(array_filter(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$site->dir}/uploads", FilesystemIterator::SKIP_DOTS)), false), static fn (SplFileInfo $datei): bool => str_contains($datei->getFilename(), $name)));
    [$id, $zwei, $drei] = $neu("[['abbruch.txt' => 'einmalig'], ['entwurf.txt' => 'Entwurf A'], ['halb.txt' => 'Entwurf B']]");

    $nummer = (int) $datei($id)['id'];
    $ausgabe = $site->runPhp($kopf . " \$eingang = CMS\\Services\\PublicUpload\\UploadInbox::getInstance(); (new ReflectionMethod(\$eingang, 'adopt'))->invoke(\$eingang, {$nummer}, 1, 'media', 'eingang', static function (array \$upload, Closure \$bereit): string { \$bereit(); CMS\\Services\\MediaService::getInstance()->uploadManagedFile(\$upload, 'eingang'); exit('weg'); }); echo 'zu weit';");
    T::same(['weg', 1, 'new'], [$ausgabe, $treffer('abbruch'), $datei($id)['status']], 'Prozess endet, bevor der Vermerk in der Datenbank steht');
    $antwort = $stelle("return CMS\\Services\\PublicUpload\\UploadInbox::getInstance()->adoptAsMedia({$nummer}, 1, '');");
    T::same([1, 'accepted'], [$treffer('abbruch'), $datei($id)['status']], 'zweiter Versuch findet die Datei, auch mit anderem Ordner: ' . json_encode($antwort));
    T::check(str_starts_with((string) $datei($id)['target_ref'], 'eingang/'), 'vermerkt ist der erste Ort', (string) json_encode($datei($id)));

    $entwuerfe = $zahl('SELECT COUNT(*) FROM cms_downloads_items');
    $nummer = (int) $datei($zwei)['id'];
    $ausgabe = $site->runPhp($kopf . " \$eingang = CMS\\Services\\PublicUpload\\UploadInbox::getInstance(); (new ReflectionMethod(\$eingang, 'adopt'))->invoke(\$eingang, {$nummer}, 1, 'download', '', static function (array \$upload, Closure \$bereit): string { \$bereit(); CMS\\Services\\Downloads\\DownloadService::getInstance()->createFromUpload(\$upload, ['status' => 'draft'], 1); exit('weg'); }); echo 'zu weit';");
    $stelle("return CMS\\Services\\PublicUpload\\UploadInbox::getInstance()->adoptAsDownload({$nummer}, 1);");
    T::same(['weg', $entwuerfe + 1, 'accepted'], [$ausgabe, $zahl('SELECT COUNT(*) FROM cms_downloads_items'), $datei($zwei)['status']], 'Download: ein Entwurf trotz Abbruch');

    $nummer = (int) $datei($drei)['id'];
    $ausgabe = $site->runPhp($kopf . " CMS\\Hooks::addAction('cms_after_download_save', static function (): void { exit('weg'); }); CMS\\Services\\PublicUpload\\UploadInbox::getInstance()->adoptAsDownload({$nummer}, 1); echo 'zu weit';");
    $stelle("return CMS\\Services\\PublicUpload\\UploadInbox::getInstance()->adoptAsDownload({$nummer}, 1);");
    T::same(['weg', $entwuerfe + 2, 0], [$ausgabe, $zahl('SELECT COUNT(*) FROM cms_downloads_items'), $zahl('SELECT COUNT(*) FROM cms_downloads_items i LEFT JOIN cms_downloads_versions v ON v.download_id = i.id WHERE v.id IS NULL')], 'Abbruch vor der Version: kein leerer Entwurf bleibt');
});

T::run('Zwei Klicks zugleich', static function () use ($site, $neu, $datei, $zahl): void {
    $geruest = str_replace('echo file_get_contents(__FILE__);', '/*CODE*/', $site->runPhp('echo file_get_contents(__FILE__);'));
    foreach (['media' => "adoptAsMedia(%d, 1, 'eingang')", 'download' => 'adoptAsDownload(%d, 1)'] as $ziel => $aufruf) {
        [$id] = $neu("[['zugleich-{$ziel}.txt' => '" . $ziel . " zugleich']]");
        $vorher = $zahl('SELECT COUNT(*) FROM cms_downloads_items');
        $beginn = microtime(true) + 1.0;
        $laeufe = [];
        foreach ([0, 1, 2] as $n) {
            $skript = "{$site->dir}/private/klick-{$n}.php";
            file_put_contents($skript, str_replace('/*CODE*/', 'require ' . var_export(__DIR__ . '/helfer.php', true) . "; while (microtime(true) < {$beginn}) { usleep(200); } \$a = CMS\\Services\\PublicUpload\\UploadInbox::getInstance()->" . sprintf($aufruf, $datei($id)['id']) . "; echo '@@' . json_encode(is_array(\$a) ? [\$a['ref'], \$a['already']] : \$a->get_error_message()) . '@@';", $geruest));
            $laeufe[] = [proc_open([PHP_BINARY, $skript], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $rohre), $rohre[1], $skript];
        }
        $antworten = [];
        foreach ($laeufe as [$prozess, $rohr, $skript]) {
            $ausgabe = (string) stream_get_contents($rohr);
            proc_close($prozess);
            unlink($skript);
            $antworten[] = json_decode(explode('@@', $ausgabe)[1] ?? '', true) ?? $ausgabe;
        }
        $schon = array_column(array_filter($antworten, is_array(...)), 1);
        sort($schon);
        T::same([[false, true, true], 1], [$schon, count(array_unique(array_column($antworten, 0)))], "{$ziel}: einer übernimmt, alle nennen dasselbe Ziel: " . json_encode($antworten));
        T::same($ziel === 'media' ? 0 : 1, $zahl('SELECT COUNT(*) FROM cms_downloads_items') - $vorher, "{$ziel}: nichts doppelt");
        if ($ziel === 'media') {
            T::same(1, count(glob("{$site->dir}/uploads/eingang/{,*/*/*/}zugleich-media*.txt", GLOB_BRACE) ?: []), 'eine Datei im Ordner');
        }
    }
});

T::run('Bedienung im Browser bei 390 und 1280 Pixeln', static function () use ($site, $stelle, $neu): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $stelle('Hoch::leere(); return true;');
    $lang = 'Donaudampfschifffahrtsgesellschaftskapitaensmuetzenabzeichen_und_noch_viel_laenger_mit_Unterstrichen';
    [$viele, $a, $b] = $neu("[['{$lang}.jpg' => Hoch::foto(), 'zweites Bild.jpg' => Hoch::foto(), 'notiz.txt' => 'Text Notiz'], ['a.txt' => 'Text A'], ['b.txt' => 'Text B']]");
    $site->pdo()->exec("UPDATE cms_upload_submissions SET sender_name = '{$lang}' WHERE id = {$viele}");
    putenv('CMS_UPLOAD_PASSWORD=Hochladen-Kennwort-7!vera');
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/eingang-browser.cjs', $site->base, (string) json_encode(['viele' => $viele, 'zwei' => [$a, $b]])])) . ' 2>&1', $zeilen, $code);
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
    T::check($code === 0 && $fertig, 'Ablauf vollständig', implode("\n", array_slice($zeilen, -30)));
});
