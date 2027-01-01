<?php
/** Teil von public-upload: Zugänge, Passwort und Einladungen (T452-22, T452-23; S453-04 bis S453-08, S453-13). */

declare(strict_types=1);

require __DIR__ . '/helfer.php';

use CMS\Database;
use CMS\Services\PublicUpload\PublicUploadSettings;
use CMS\Services\PublicUpload\UploadAccess;
use CMS\Services\PublicUpload\UploadIntake;
use CMS\Services\PublicUpload\UploadInvitationService;
use CMS\WP_Error;

$zugang = UploadAccess::getInstance();
$einladungen = UploadInvitationService::getInstance();
$abgelaufen = 'Diese Einladung ist abgelaufen oder wurde schon verwendet.';

Hoch::teil('Einstellungen hängen zusammen', static function (): void {
    $s = PublicUploadSettings::getInstance();
    $fehler = static fn (array $werte, string $konflikt = ''): array => array_keys($s->save($werte, $konflikt)['errors']);
    Hoch::gleich([['enabled'], ['password'], ['access_open'], ['password']], [$fehler(['enabled' => '1']), $fehler(['access_password' => '1']), $fehler(['access_open' => '1']), $fehler(['password' => 'kurz'])], 'ohne Zugang, Passwort oder Bestätigung bleibt alles, wie es war');
    Hoch::gleich(['groups'], $fehler(['enabled' => '1', 'access_login' => '1', 'groups' => []]), 'ohne Dateiart nicht einschalten');
    $antwort = $s->save(['enabled' => '1', 'access_login' => '1'], 'Die Adresse ist vergeben.');
    Hoch::gleich([false, 'Die Adresse ist vergeben.', false], [$antwort['success'], $antwort['message'], $s->isEnabled()], 'vergebene Adresse verhindert das Einschalten');
    Hoch::gleich([], $fehler(['access_password' => '1', 'password' => 'geheim-123']), 'mit Passwort geht es');
    Hoch::pruefe($s->hasPassword() && !str_contains((string) json_encode($s->all()), '$2y$'), 'all() nennt den Hash nicht');
    Hoch::gleich(0, (int) Hoch::wert("SELECT COUNT(*) FROM cms_settings WHERE option_value LIKE '%geheim-123%'"), 'das Passwort steht nirgends im Klartext');
    Hoch::gleich(0, (int) Hoch::wert("SELECT COUNT(*) FROM cms_audit_log WHERE metadata LIKE '%geheim-123%' OR metadata LIKE '%$2y$%'"), 'auch nicht im Protokoll');
    $s->save(['access_password' => '0', 'remove_password' => '1']);
    Hoch::gleich(false, $s->hasPassword(), 'Passwort entfernt');
    $s->save(['open_max_file_mb' => '900', 'max_file_mb' => '20', 'retention_days' => '-5', 'max_files' => '99999']);
    Hoch::gleich([20 * 1048576, 0, 100], [$s->limits('open')->fileBytes, $s->int('retention_days'), $s->int('max_files')], '„Offen“ nie über den allgemeinen Grenzen, Zahlen in ihren Spannen');
});

Hoch::teil('Anmeldung und Rollen', static function () use ($zugang): void {
    Hoch::stelle(['access_login' => '1']);
    Hoch::gleich([null, true, false], [$zugang->grant(), $zugang->options()['login'], $zugang->options()['password']], 'ohne Anmeldung kein Zugang, die Seite bietet sie an');
    $id = Hoch::als('mona');
    Hoch::gleich(['login', $id, false], [$zugang->grant()?->mode, $zugang->grant()?->userId, $zugang->grant()?->captchaRequired], 'jedes Konto');
    Hoch::stelle(['access_login' => '1', 'login_roles' => ['editor']]);
    Hoch::gleich([null, true], [$zugang->grant(), $zugang->options()['denied_role']], 'andere Rolle abgelehnt');
    Hoch::als('emil');
    Hoch::gleich('login', $zugang->grant()?->mode, 'eingestellte Rolle zugelassen');
    Hoch::stelle(['access_login' => '1', 'login_roles' => ['editor', 'autoren']]);
    CMS\Services\RoleReferences::replace('editor', 'redaktion');
    Hoch::gleich(['redaktion', 'autoren'], PublicUploadSettings::getInstance()->get('login_roles'), 'umbenannte Rolle zieht mit');
    CMS\Services\RoleReferences::replace('redaktion', '');
    CMS\Services\RoleReferences::replace('autoren', '');
    Hoch::gleich([[], false], [PublicUploadSettings::getInstance()->get('login_roles'), PublicUploadSettings::getInstance()->bool('access_login')], 'war die gelöschte Rolle die einzige, schließt der Zugang statt sich für alle zu öffnen');
    Hoch::stelle(['enabled' => false, 'access_login' => '1']);
    Hoch::gleich([null, 404], [$zugang->grant(), Hoch::ruf('begin', Hoch::angaben())['status']], 'ausgeschaltete Seite nimmt nichts an');
});

Hoch::teil('S453-04 Passwort', static function () use ($zugang): void {
    Hoch::stelle(['access_password' => '1', 'password' => 'richtig-123']);
    $falsch = $zugang->unlock('falsch');
    Hoch::pruefe($falsch instanceof WP_Error && $zugang->grant() === null, 'falsches Passwort');
    Hoch::gleich([true, 'password', false], [$zugang->unlock('richtig-123'), $zugang->grant()?->mode, $zugang->options()['password']], 'richtiges Passwort schaltet frei');
    Hoch::neueSitzung();
    Hoch::gleich(null, $zugang->grant(), 'nur diese Sitzung');
    for ($i = 2; $i < UploadAccess::PASSWORD_TRIES; $i++) {
        $zugang->unlock('falsch' . $i);
    }
    $gesperrt = $zugang->unlock('richtig-123');
    Hoch::pruefe($gesperrt instanceof WP_Error, 'nach zu vielen Versuchen auch das richtige nicht', $gesperrt);
    Hoch::gleich($falsch->get_error_message(), $gesperrt instanceof WP_Error ? $gesperrt->get_error_message() : '', 'dieselbe Meldung wie bei jedem Fehlversuch');
    Hoch::adresse('198.51.100.9');
    Hoch::gleich(true, $zugang->unlock('richtig-123'), 'andere Adresse ist nicht betroffen');
    Database::instance()->execute("INSERT INTO cms_login_attempts (username, ip_address, action, attempted_at) SELECT 'all', '192.0.2.1', 'public_upload_password_all', NOW() FROM (SELECT 1 FROM information_schema.COLUMNS LIMIT " . UploadAccess::PASSWORD_FAILURES_TOTAL . ') x');
    Hoch::pruefe($zugang->unlock('richtig-123') instanceof WP_Error, 'Begrenzung über alle Adressen');
    Hoch::adresse('203.0.113.7');
});

Hoch::teil('S453-05 Einladungen', static function () use ($zugang, $einladungen, $abgelaufen): void {
    Hoch::stelle(['access_invitation' => '1']);
    Hoch::pruefe($einladungen->create(['label' => ' '], 1) instanceof WP_Error && $einladungen->create(['label' => 'A', 'email' => 'kaputt'], 1) instanceof WP_Error, 'ohne Bezeichnung oder mit ungültiger Adresse nicht anlegen');
    $neu = $einladungen->create(['label' => 'Familie', 'email' => 'tante@example.com', 'days' => '9999', 'max_submissions' => '2', 'max_file_mb' => '500', 'max_files' => '', 'max_submission_mb' => '600'], 1);
    $zeile = (array) Database::instance()->get_row('SELECT * FROM cms_upload_invitations WHERE id = ?', [$neu['id']]);
    Hoch::gleich([64, hash('sha256', $neu['token']), false], [strlen($neu['token']), $zeile['token_hash'], str_contains(json_encode($zeile), $neu['token'])], '256 Bit, gespeichert ist nur der Hash');
    Hoch::pruefe($zeile['expires_at'] <= date('Y-m-d H:i:s', time() + 365 * 86400 + 5), 'höchstens ein Jahr', $zeile);
    Hoch::pruefe(!array_key_exists('token_hash', $einladungen->find($neu['id'])), 'find() nennt den Hash nicht');
    $meldungen = [];
    foreach (['', 'kaputt', str_repeat('0', 64)] as $token) {
        $meldungen[] = $zugang->acceptInvitation($token)->get_error_message();
    }
    Hoch::gleich([$abgelaufen], array_values(array_unique($meldungen)), 'unbekannte Links: eine Meldung');
    Hoch::gleich([true, 'invitation', 500 * 1048576, 10, 600 * 1048576], [$zugang->acceptInvitation($neu['token']), $zugang->grant()?->mode, $zugang->grant()?->limits->fileBytes, $zugang->grant()?->limits->files, $zugang->grant()?->limits->submissionBytes], 'eigene Grenzen, sonst die eingestellten');
    Hoch::pruefe(!str_contains((string) json_encode($_SESSION), $neu['token']), 'die Sitzung kennt den Link nicht');
    Hoch::pruefe(str_ends_with(UploadInvitationService::url('abc', 'en'), '/en/upload?invitation=abc'), 'Adresse', UploadInvitationService::url('abc', 'en'));

    $zweiter = $einladungen->renew($neu['id']);
    Hoch::gleich([null, true], [$zugang->grant(), $zugang->invitationLapsed()], 'neuer Link: der alte gilt nicht mehr');
    Hoch::gleich(true, $zugang->acceptInvitation((string) $zweiter), 'der neue gilt');
    Hoch::gleich([true, false, null], [$einladungen->revoke($neu['id']), $einladungen->revoke($neu['id']), $einladungen->renew($neu['id'])], 'widerrufen, kein zweites Mal, nicht erneuerbar');
    Hoch::gleich([null, 'revoked'], [$zugang->grant(), $einladungen->find($neu['id'])['state']], 'Widerruf gilt sofort');
});

Hoch::teil('T452-22 Abgelaufen, widerrufen, verbraucht', static function () use ($zugang, $einladungen, $abgelaufen): void {
    Hoch::stelle(['access_invitation' => '1']);
    $neu = $einladungen->create(['label' => 'Zwei', 'max_submissions' => 2], 1);
    $zugang->acceptInvitation($neu['token']);
    $antworten = [Hoch::sende(), Hoch::sende(), Hoch::sende()];
    Hoch::gleich([true, true, false, 'invitation', $abgelaufen], [$antworten[0]['success'], $antworten[1]['success'], $antworten[2]['success'], $antworten[2]['code'], $antworten[2]['error']], 'zwei Einsendungen, die dritte nicht');
    Hoch::gleich([2, 'used', 2], [(int) $einladungen->find($neu['id'])['used_submissions'], $einladungen->find($neu['id'])['state'], (int) Hoch::wert('SELECT COUNT(*) FROM cms_upload_submissions WHERE invitation_id = ?', [$neu['id']])], 'gezählt und verbraucht');
    Hoch::pruefe($zugang->acceptInvitation($neu['token'])->get_error_message() === $abgelaufen, 'verbrauchter Link: dieselbe Meldung');

    foreach (['abgelaufen' => static fn (int $id) => Database::instance()->execute('UPDATE cms_upload_invitations SET expires_at = NOW() - INTERVAL 1 DAY WHERE id = ?', [$id]), 'widerrufen' => static fn (int $id) => $einladungen->revoke($id)] as $wort => $ende) {
        $neu = $einladungen->create(['label' => $wort], 1);
        $ende($neu['id']);
        Hoch::gleich($abgelaufen, $zugang->acceptInvitation($neu['token'])->get_error_message(), "{$wort}: dieselbe Meldung");
    }

    // Zwei Abschlüsse mit einer Einsendung übrig: Beide Vorgänge sind hochgeladen, nur einer zählt.
    $neu = $einladungen->create(['label' => 'Eine'], 1);
    $vorgaenge = [];
    foreach ([0, 1] as $nummer) {
        Hoch::neueSitzung();
        $zugang->acceptInvitation($neu['token']);
        $vorgang = Hoch::ruf('begin', Hoch::angaben())['draft'];
        Hoch::datei($vorgang, 'bild.png', Hoch::PNG);
        $vorgaenge[$nummer] = [$vorgang, $_SESSION];
    }
    $vorher = Hoch::bestand();
    $antworten = [];
    foreach ($vorgaenge as [$vorgang, $sitzung]) {
        $_SESSION = $sitzung;
        $antworten[] = Hoch::ruf('complete', ['draft' => $vorgang]);
    }
    Hoch::gleich([true, false, $abgelaufen], [$antworten[0]['success'], $antworten[1]['success'], $antworten[1]['error'] ?? ''], 'der zweite Abschluss wird abgelehnt');
    $nachher = Hoch::bestand();
    Hoch::gleich([$vorher[0] + 1, $vorher[1] + 1, $vorher[2] + 1, 0], $nachher, 'ohne Reste');
});

Hoch::teil('T452-23 Zugang entfällt während des Uploads', static function () use ($zugang, $einladungen): void {
    $faelle = [
        'Passwort geändert' => [['access_password' => '1', 'password' => 'altes-kennwort'], static fn () => $zugang->unlock('altes-kennwort'), static fn () => PublicUploadSettings::getInstance()->save(['password' => 'neues-kennwort']), 'access'],
        'Einladung widerrufen' => [['access_invitation' => '1'], static fn () => $zugang->acceptInvitation($einladungen->create(['label' => 'W'], 1)['token']), static fn () => $einladungen->revoke((int) Hoch::wert('SELECT MAX(id) FROM cms_upload_invitations')), 'invitation'],
        'Zugang ausgeschaltet, ein anderer ist offen' => [['access_password' => '1', 'password' => 'altes-kennwort', 'access_open' => '1'], static fn () => $zugang->unlock('altes-kennwort'), static fn () => PublicUploadSettings::getInstance()->save(['access_password' => '0']), 'access'],
        'Abgemeldet' => [['access_login' => '1'], static fn () => Hoch::als('mona'), static fn () => Hoch::als(null), 'access'],
        'Anderes Konto' => [['access_login' => '1'], static fn () => Hoch::als('mona'), static fn () => Hoch::als('emil'), 'access'],
        'Seite ausgeschaltet' => [['access_login' => '1'], static fn () => Hoch::als('mona'), static fn () => PublicUploadSettings::getInstance()->save(['enabled' => '0']), 'disabled'],
    ];
    foreach ($faelle as $name => [$werte, $oeffne, $ende, $code]) {
        foreach (['append', 'complete'] as $schritt) {
            Hoch::leere();
            Hoch::neueSitzung();
            Hoch::stelle($werte);
            $oeffne();
            $beginn = Hoch::ruf('begin', Hoch::angaben());
            $start = Hoch::ruf('start', ['draft' => $beginn['draft'] ?? '', 'name' => 'bild.png', 'size' => strlen(Hoch::PNG)]);
            $erst = Hoch::ruf('append', ['draft' => $beginn['draft'] ?? '', 'id' => $start['id'] ?? '', 'offset' => 0], Hoch::stueck($schritt === 'append' ? substr(Hoch::PNG, 0, 20) : Hoch::PNG));
            Hoch::pruefe($erst['success'], "{$name}: erstes Teilstück angenommen", [$beginn, $start, $erst]);
            $ende();
            $antwort = Hoch::ruf($schritt, ['draft' => $beginn['draft'] ?? '', 'id' => $start['id'] ?? '', 'offset' => 20], $schritt === 'append' ? Hoch::stueck(substr(Hoch::PNG, 20)) : []);
            Hoch::gleich([false, $code], [$antwort['success'], $antwort['code'] ?? ''], "{$name}: nächster Schritt ({$schritt}) abgelehnt");
            Hoch::gleich([0, 0, 0], array_slice(Hoch::bestand(), 0, 3), "{$name}: nichts eingegangen");
            if ($code !== 'disabled') {
                Hoch::gleich(0, Hoch::bestand()[3], "{$name}: angefangene Teile weg");
            }
        }
    }
    Hoch::leere();
});

Hoch::teil('S453-13 Offen für alle', static function (): void {
    Hoch::stelle(['access_open' => '1']);
    $fehler = static fn (array $mehr): string => Hoch::ruf('begin', $mehr + Hoch::angaben())['code'] ?? 'angenommen';
    Hoch::gleich(['captcha', 'captcha', 'angenommen'], [$fehler(['cms_captcha_answer' => '-1']), $fehler(['cms_captcha_id' => '']), $fehler([])], 'nie ohne gelöstes Captcha');
    Hoch::gleich(['expired', 'expired', 'too_fast', 'spam', 'consent', 'email'], [$fehler(['_ts' => '']), $fehler(['_ts' => (time() - 9) . '.' . str_repeat('a', 32)]), $fehler(['_ts' => UploadIntake::timeToken()]), $fehler(['website_url' => 'x']), $fehler(['consent' => '']), $fehler(['email' => 'kaputt'])], 'Zeitmarke, Falle, Einwilligung, Adresse');
    $antwort = Hoch::annahme()->handle(['action' => 'begin', 'csrf_token' => 'falsch'] + Hoch::angaben(), [], 'en');
    Hoch::pruefe($antwort['code'] === 'csrf' && $antwort['status'] === 403 && strlen($antwort['new_token']) === 64 && str_contains($antwort['error'], 'form has expired'), 'ohne gültigen Prüfwert nichts, Meldung auf Englisch', $antwort);
    Hoch::stelle(['access_open' => '1', 'field_name' => 'required', 'field_email' => 'off', 'consent_required' => '0']);
    Hoch::gleich(['name_required', 'angenommen'], [$fehler([]), $fehler(['name' => "Mo\u{202E}na", 'email' => 'kaputt', 'consent' => ''])], 'Pflichtfeld, ausgeschaltetes Feld und Einwilligung');
});

Hoch::leere();
PublicUploadSettings::getInstance()->save(['enabled' => '0']);
Hoch::antworten();
