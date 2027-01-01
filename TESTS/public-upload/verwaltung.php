<?php
/**
 * Teil von public-upload: „Upload-Seite“ in der Verwaltung ohne JavaScript, mit Konten mit und ohne Adminrolle (T452-20; S453-05, S453-14).
 * Nutzt `$pdo`, `$stelle`, `$hole` und `$ansicht` aus `seite.php`.
 */

declare(strict_types=1);

const UPLOADSEITE = '/admin/upload-page';

foreach (['stella' => ['einsteller', 'uploads.settings'], 'ina' => ['einlader', 'uploads.invite']] as $name => [$rolle, $recht]) {
    $site->createUser($name, 'Hochladen-Kennwort-7!' . $name, $rolle);
    $site->grant($rolle, $recht);
}
$konten = [];
$jar = static function (string $konto) use ($site, &$konten): string {
    return $konten[$konto] ??= $site->login($konto, $konto === LiveSite::ADMIN_USER ? LiveSite::ADMIN_PASSWORD : 'Hochladen-Kennwort-7!' . $konto) ?? throw new RuntimeException("Anmeldung {$konto}");
};
$seite = static fn (string $konto, string $pfad): \Dom\HTMLDocument => $dom($hole($pfad, $jar($konto)));
/** Formular absenden, wie ein Browser es ohne Eingaben täte; `$eingaben` ersetzt Felder, `null` entfernt sie. Folgt der Umleitung. */
$sende = static function (string $konto, \Dom\HTMLDocument $dokument, string $auswahl, array $eingaben = []) use ($site, $jar, $hole, $dom): \Dom\HTMLDocument {
    $form = $dokument->querySelector($auswahl);
    if (!T::check($form !== null, "{$konto}: Formular {$auswahl} ist da")) {
        return $dokument;
    }
    $felder = [];
    foreach ($form->querySelectorAll('input[name], select[name], textarea[name]') as $feld) {
        if ($feld->hasAttribute('disabled') || (in_array($feld->getAttribute('type'), ['checkbox', 'radio'], true) && !$feld->hasAttribute('checked'))) {
            continue;
        }
        $wert = match ($feld->tagName) {
            'TEXTAREA' => $feld->textContent,
            'SELECT' => (string) ($feld->querySelector('option[selected]') ?? $feld->querySelector('option'))?->getAttribute('value'),
            default => (string) $feld->getAttribute('value'),
        };
        $name = (string) $feld->getAttribute('name');
        str_ends_with($name, '[]') ? $felder[substr($name, 0, -2)][] = $wert : $felder[$name] = $wert;
    }
    $antwort = $site->request((string) $form->getAttribute('action'), $jar($konto), array_filter($eingaben + $felder, static fn (mixed $wert): bool => $wert !== null));
    T::check(in_array($antwort['status'], [302, 303], true), "{$konto}: Umleitung nach dem Absenden", (string) $antwort['status']);

    return $dom($hole(explode('#', str_replace($site->base, '', $antwort['location']))[0], $jar($konto)));
};
$meldung = static fn (\Dom\HTMLDocument $dokument): string => implode(' | ', array_map($text, iterator_to_array($dokument->querySelectorAll('#cms-main .alert, main .alert'))));
$einstellung = static fn (string $name): mixed => $stelle("return CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->get('{$name}');");
$stelle("Hoch::leere(); Hoch::ohneBegrenzung(); CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->save(CMS\\Services\\PublicUpload\\PublicUploadSettings::DEFAULTS + ['remove_password' => true]); return 1;");

T::run('Verwaltung: Wer darf was', static function () use ($site, $jar, $seite, $text, $pdo): void {
    T::check(in_array($site->request(UPLOADSEITE)['status'], [302, 303], true) && in_array($site->request(UPLOADSEITE, $jar('mona'))['status'], [302, 303], true), 'ohne Recht nicht offen');
    $menue = static fn (\Dom\HTMLDocument $dokument): bool => $dokument->querySelector('a[href$="/admin/upload-page"]') !== null;
    $reiter = static fn (\Dom\HTMLDocument $dokument): array => array_map($text, iterator_to_array($dokument->querySelectorAll('.nav-tabs a')));
    $admin = $seite(LiveSite::ADMIN_USER, UPLOADSEITE);
    T::same([true, ['Einstellungen', 'Einladungen']], [$menue($admin), $reiter($admin)], 'Administrator: Menüpunkt, beide Reiter');
    $stella = $seite('stella', UPLOADSEITE . '?tab=invitations');
    T::same([true, true], [$menue($stella), $stella->querySelector('[data-upload-settings]') !== null && $stella->querySelector('[data-upload-invite]') === null], 'nur Einstellungen: keine Einladungen');
    $ina = $seite('ina', UPLOADSEITE . '?tab=settings');
    T::same([true, true], [$menue($ina), $ina->querySelector('[data-upload-invite]') !== null && $ina->querySelector('[data-upload-settings]') === null], 'nur Einladungen: keine Einstellungen');
    // Mit gültigem Prüfwert, aber ohne das Recht.
    $wert = (string) $ina->querySelector('[data-upload-invite] input[name=csrf_token]')?->getAttribute('value');
    $site->request(UPLOADSEITE, $jar('ina'), ['csrf_token' => $wert, 'action' => 'save_settings', 'settings' => ['access_login' => '1']]);
    $wert = (string) $stella->querySelector('[data-upload-settings] input[name=csrf_token]')?->getAttribute('value');
    $site->request(UPLOADSEITE, $jar('stella'), ['csrf_token' => $wert, 'action' => 'create_invitation', 'label' => 'Fremd']);
    $site->request(UPLOADSEITE, $jar('ina'), ['csrf_token' => 'falsch', 'action' => 'create_invitation', 'label' => 'Fremd']);
    T::same([0, 0], [(int) $pdo->query("SELECT COUNT(*) FROM cms_settings WHERE option_value LIKE '%\"access_login\":true%' OR option_value LIKE '%\"access_login\":\"1\"%'")->fetchColumn(), (int) $pdo->query('SELECT COUNT(*) FROM cms_upload_invitations')->fetchColumn()], 'fremde Aktionen und falscher Prüfwert ändern nichts');
});

T::run('Verwaltung: Einstellungen', static function () use ($site, $seite, $sende, $meldung, $einstellung, $pdo, $ansicht, $hole, $stelle): void {
    $formular = '[data-upload-settings]';
    $dokument = $sende('stella', $seite('stella', UPLOADSEITE), $formular, ['settings[enabled]' => '1']);
    T::check(str_contains($meldung($dokument), 'Zugang') && !$einstellung('enabled'), 'ohne Zugang nicht einzuschalten', $meldung($dokument));
    $dokument = $sende('stella', $dokument, $formular, ['settings[access_password]' => '1', 'new_password' => 'kurz']);
    T::check($meldung($dokument) !== '' && !$einstellung('access_password'), 'zu kurzes Passwort abgelehnt', $meldung($dokument));
    $dokument = $sende('stella', $dokument, $formular, ['settings[access_open]' => '1']);
    T::check($meldung($dokument) !== '' && !$einstellung('access_open'), '„Offen für alle“ nur mit Bestätigung', $meldung($dokument));

    $pdo->exec("INSERT INTO cms_pages (slug, title, content, status, published_at, created_at, updated_at) VALUES ('upload', 'Alte Seite', '<p>Alt</p>', 'published', NOW(), NOW(), NOW())");
    $dokument = $seite('stella', UPLOADSEITE);
    T::same('page', $dokument->querySelector('[data-upload-conflict]')?->getAttribute('data-upload-conflict'), 'T452-20 belegte Adresse steht oben');
    $dokument = $sende('stella', $dokument, $formular, ['settings[access_password]' => '1', 'new_password' => 'Lange genug 8', 'settings[enabled]' => '1']);
    T::check(str_contains($meldung($dokument), 'Alte Seite') && !$einstellung('enabled'), 'T452-20 und verhindert das Einschalten', $meldung($dokument));
    $pdo->exec("DELETE FROM cms_pages WHERE slug = 'upload'");

    $dokument = $sende('stella', $seite('stella', UPLOADSEITE), $formular, ['settings[access_password]' => '1', 'new_password' => 'Lange genug 8', 'settings[enabled]' => '1', 'settings[heading_de]' => '<b>Her damit</b>',
        'groups' => ['image', 'video'], 'extensions' => ['png', 'mp4', 'pdf'], 'settings[extra_extensions]' => 'dwg', 'settings[field_email]' => 'required', 'settings[max_files]' => '4']);
    T::check($einstellung('enabled') && $dokument->querySelector('[data-upload-conflict]') === null, 'gespeichert und eingeschaltet', $meldung($dokument));
    T::check($dokument->querySelector('#cms-main b, main b') === null && $dokument->querySelector('#up_heading_de')?->getAttribute('value') === '<b>Her damit</b>', 'eigener Text bleibt Text');
    T::same(['dwg', 'mp4', 'png'], $stelle('$e = CMS\Services\PublicUpload\PublicUploadSettings::getInstance()->allowedExtensions(); sort($e); return $e;'), 'nur gewählte Gruppen und Endungen');
    T::same('access', $ansicht($hole('/upload', $site->newJar())), 'die Seite ist da');
    $dokument = $sende('stella', $dokument, $formular);
    T::check($einstellung('enabled') && $stelle("return CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->hasPassword();"), 'unverändert gespeichert bleibt das Passwort');
    $dokument = $sende('stella', $dokument, $formular, ['settings[extra_extensions]' => 'dwg, php, svg']);
    T::check($meldung($dokument) !== '' && $einstellung('extra_extensions') === ['dwg'], 'gesperrte Endungen abgelehnt', $meldung($dokument));
    $sende('stella', $dokument, $formular, ['settings[enabled]' => null]);
    T::same(404, $site->request('/upload')['status'], 'ausgeschaltet ist sie wieder weg');
});

T::run('Verwaltung: Einladungen', static function () use ($site, $seite, $sende, $meldung, $text, $stelle, $hole, $ansicht, $pdo): void {
    $liste = UPLOADSEITE . '?tab=invitations';
    $dokument = $seite('ina', $liste);
    T::check(str_contains($meldung($dokument), 'Einladungslinks funktionieren gerade nicht'), 'Hinweis, solange der Zugang aus ist', $meldung($dokument));
    $stelle("Hoch::stelle(['access_invitation' => '1']); return 1;");
    $dokument = $sende('ina', $seite('ina', $liste), '[data-upload-invite]', ['label' => '<i>Kunde</i> & Co', 'days' => '5', 'max_submissions' => '2', 'max_files' => '3']);
    $link = (string) $dokument->querySelector('#inviteLink')?->getAttribute('value');
    T::check(preg_match('#/upload\?invitation=[0-9a-f]{32,}$#', $link) === 1, 'Link erscheint nach dem Anlegen', $link);
    T::check(str_contains((string) $dokument->querySelector('h1, h2')?->ownerDocument->body->textContent, '<i>Kunde</i> & Co') && $dokument->querySelector('main i:not([class])') === null, 'Bezeichnung nur als Text');
    $nummer = (int) $pdo->query('SELECT MAX(id) FROM cms_upload_invitations')->fetchColumn();
    $detail = $liste . '&id=' . $nummer;
    T::check($seite('ina', $detail)->querySelector('#inviteLink') === null, 'und danach nie wieder');
    $ziel = str_replace($site->base, '', $link) . '&hop=1';
    $gast = $site->newJar();
    $hole($ziel, $gast);
    T::same('form', $ansicht($hole('/upload', $gast)), 'der Link öffnet das Formular');
    $pdo->exec("INSERT INTO cms_upload_submissions (reference, status, access_mode, invitation_id, sender_name, created_at, updated_at) VALUES ('EINLADUNG-1', 'new', 'invitation', {$nummer}, '<u>Gast</u>', NOW(), NOW())");
    $dokument = $seite('ina', $detail);
    T::check(str_contains($text($dokument->body), 'EINLADUNG-1') && !str_contains($text($dokument->body), 'Gast') && $dokument->querySelector('a[href*="upload-inbox?id="]') === null, 'Einsendungen dazu; ohne Recht für den Eingang weder Absender noch Verweis');
    $admin = $seite(LiveSite::ADMIN_USER, $detail);
    T::check($admin->querySelector('a[href*="/admin/upload-inbox?id="]') !== null && str_contains($text($admin->body), '<u>Gast</u>'), 'mit dem Recht beides, der Absender nur als Text');

    $dokument = $sende('ina', $dokument, '[data-upload-resend]', ['days' => '9', 'mail_locale' => 'en']);
    $neu = (string) $dokument->querySelector('#inviteLink')?->getAttribute('value');
    T::check($neu !== '' && $neu !== $link && str_contains($neu, '/en/upload?'), 'erneut: neuer Link in der gewählten Sprache', $neu);
    T::same('access', $ansicht($hole('/upload', $gast)), 'der alte gilt nicht mehr');
    $gast = $site->newJar();
    $hole(str_replace($site->base, '', $neu) . '&hop=1', $gast);
    T::same('form', $ansicht($hole('/upload', $gast)), 'der neue gilt');
    $dokument = $sende('ina', $dokument, '[data-upload-revoke]');
    T::check(str_contains($meldung($dokument), 'Einladung widerrufen') && $dokument->querySelector('[data-upload-resend], [data-upload-revoke]') === null, 'widerrufen', $meldung($dokument));
    T::same('access', $ansicht($hole('/upload', $gast)), 'der Zugang ist sofort weg');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_upload_submissions WHERE reference = 'EINLADUNG-1'")->fetchColumn(), 'die Einsendung bleibt');

    $dokument = $sende('ina', $seite('ina', $liste), '[data-upload-invite]', ['label' => 'Mit Mail', 'email' => 'gast@example.test']);
    T::check(str_contains($meldung($dokument), 'gast@example.test') && $dokument->querySelector('#inviteLink') !== null, 'mit Adresse: Ergebnis des Versands und der Link', $meldung($dokument));
    $dokument = $sende('ina', $seite('ina', $liste), '[data-upload-invite]', ['label' => '']);
    T::check($meldung($dokument) !== '' && (int) $pdo->query('SELECT COUNT(*) FROM cms_upload_invitations')->fetchColumn() === 2, 'ohne Bezeichnung nicht angelegt', $meldung($dokument));
    T::check(str_contains($meldung($seite('ina', $liste . '&id=999999')), 'gibt es nicht mehr'), 'unbekannte Einladung: Meldung statt Fehler');
    $protokoll = (string) json_encode($pdo->query("SELECT * FROM cms_audit_log WHERE action LIKE 'public_uploads.%'")->fetchAll(PDO::FETCH_ASSOC));
    T::check(str_contains($protokoll, 'invitation_created') && str_contains($protokoll, 'invitation_renewed') && str_contains($protokoll, 'invitation_revoked') && !str_contains($protokoll, substr($link, -32)), 'Aktionen im Protokoll, ohne den Link');
});

T::run('Vor dem Datenbank-Update: Verwaltung', static function () use ($site, $jar, $pdo): void {
    $pdo->exec('RENAME TABLE cms_upload_files TO geparkt');
    array_map(unlink(...), glob($site->dir . '/cache/db_runtime_exists_*') ?: []);
    $antwort = $site->request(UPLOADSEITE, $jar(LiveSite::ADMIN_USER));
    T::check($antwort['status'] === 200 && str_contains($antwort['body'], 'braucht das Datenbank-Update'), 'Hinweis statt Fehler', (string) $antwort['status']);
    T::same(200, $site->request(UPLOADSEITE . '?tab=invitations', $jar(LiveSite::ADMIN_USER))['status'], 'auch bei den Einladungen');
    $pdo->exec('RENAME TABLE geparkt TO cms_upload_files');
    array_map(unlink(...), glob($site->dir . '/cache/db_runtime_exists_*') ?: []);
});
$pdo->exec("DELETE FROM cms_upload_submissions WHERE reference = 'EINLADUNG-1'");
$stelle("Hoch::leere(); CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->save(['enabled' => '0']); return 1;");
