<?php
/** Teil von public-upload im Prozess der Testinstallation: Meldung neuer Einsendungen und Mail mit dem Einladungslink (S453-05, S453-14). */

declare(strict_types=1);

use CMS\Database;
use CMS\Hooks;
use CMS\Services\PublicUpload\PublicUploadSettings;
use CMS\Services\PublicUpload\UploadInvitationMailer;
use CMS\Services\PublicUpload\UploadInvitationService;
use CMS\Services\PublicUpload\UploadNotifier;

require __DIR__ . '/helfer.php';

$GLOBALS['mails'] = [];
$melder = static fn (): UploadNotifier => new UploadNotifier(Database::instance(), PublicUploadSettings::getInstance(), static function (string $an, string $betreff, string $text): bool {
    $GLOBALS['mails'][] = [$an, $betreff, $text];

    return true;
});
/** Lauf zu einer bestimmten Zeit: `$neu` nach einer Einsendung, sonst wie der Cron. */
$lauf = static fn (bool $neu, int $zeit): int => (new ReflectionMethod(UploadNotifier::class, 'run'))->invoke($melder(), $neu, $zeit);
$einsendung = static function (string $name, string $status = 'new'): int {
    static $nummer = 0;
    $nummer++;
    Database::instance()->execute("INSERT INTO cms_upload_submissions (reference, status, access_mode, sender_name, created_at, updated_at) VALUES (?, ?, 'open', ?, NOW(), NOW())", ['MELDUNG-' . $nummer, $status, $name]);

    return (int) Database::instance()->get_var("SELECT id FROM cms_upload_submissions WHERE reference = ?", ['MELDUNG-' . $nummer]);
};
$nummern = [];
foreach (['admin', 'mona', 'emil'] as $konto) {
    $nummern[$konto] = Hoch::als($konto);
}
Hoch::als(null);

Hoch::teil('Meldung neuer Einsendungen', static function () use ($lauf, $einsendung, $nummern, $melder): void {
    Hoch::leere();
    update_option(UploadNotifier::OPTION, '');
    Hoch::stelle(['access_login' => '1']);
    $einsendung('Davor');
    Hoch::gleich([0, []], [$lauf(true, 1000000), $GLOBALS['mails']], 'niemand ausgewählt: keine Meldung');

    $kandidaten = $melder()->candidates();
    Hoch::gleich([true, false, false], [isset($kandidaten[$nummern['admin']]), isset($kandidaten[$nummern['mona']]), isset($kandidaten[$nummern['emil']])], 'zur Wahl stehen nur Konten mit dem Recht für den Eingang');
    // Mona und Emil haben das Recht nicht; auch wenn sie in den Einstellungen stehen, geht nichts an sie.
    PublicUploadSettings::getInstance()->save(['notify_users' => array_values($nummern)]);
    Hoch::gleich(0, $lauf(false, 1000000), 'was vor der Auswahl kam, wird nicht nachgemeldet');

    $einsendung('Geheimer Name');
    Hoch::gleich(1, $lauf(true, 1000000), 'erste Einsendung: sofort, nur an das Konto mit Recht');
    [$an, $betreff, $text] = $GLOBALS['mails'][0] ?? ['', '', ''];
    Hoch::pruefe($an === $kandidaten[$nummern['admin']]['email'] && str_starts_with($betreff, 'Neue Einsendung') && str_contains($text, '/admin/upload-inbox?status=new'), 'Mail mit Verweis auf den Eingang', $GLOBALS['mails']);
    Hoch::pruefe(!str_contains($betreff . $text, 'Geheimer Name') && !str_contains($text, 'MELDUNG'), 'ohne Namen und Vorgangsnummer', $text);
    Hoch::gleich(1, (int) Database::instance()->get_var('SELECT COUNT(*) FROM cms_notifications WHERE user_id = ? AND url LIKE ?', [$nummern['admin'], '%/admin/upload-inbox%']), 'Mitteilung in der Verwaltung');

    $einsendung('Zwei');
    $einsendung('Drei');
    $einsendung('Schon erledigt', 'done');
    Hoch::gleich([0, 0, 1], [$lauf(true, 1000001), $lauf(false, 1000899), count($GLOBALS['mails'])], 'innerhalb der Viertelstunde keine zweite');
    Hoch::gleich([1, 2], [$lauf(false, 1000900), count($GLOBALS['mails'])], 'danach meldet der Cron');
    Hoch::pruefe(str_starts_with($GLOBALS['mails'][1][1] ?? '', '2 neue Einsendungen'), 'zusammen in einer Mail, Erledigtes zählt nicht', $GLOBALS['mails'][1] ?? '');
    Hoch::gleich([0, 2], [$lauf(false, 1009999), count($GLOBALS['mails'])], 'nichts Neues: keine Meldung');
    $einsendung('Vier');
    Hoch::gleich(1, $lauf(true, 500), 'zurückgestellte Uhr blockiert nicht');
});

Hoch::teil('Meldung ist eingehängt', static function () use ($einsendung): void {
    $vorher = (string) get_option(UploadNotifier::OPTION, '');
    $einsendung('Haken');
    PublicUploadSettings::getInstance()->save(['notify_users' => []]);
    Hooks::doAction(CMS\Services\PublicUpload\UploadIntake::RECEIVED_ACTION, 0, 'x', []);
    Hoch::pruefe((string) get_option(UploadNotifier::OPTION, '') !== $vorher, 'jede Einsendung erreicht die Meldung');
    Hoch::pruefe(Hooks::hasAction('cms_cron_mail_queue') && Hooks::hasAction('cms_cron_hourly'), 'Cron eingehängt');
});

Hoch::teil('Mail mit dem Einladungslink', static function (): void {
    $dienst = UploadInvitationService::getInstance();
    $neu = $dienst->create(['label' => 'Interner Vermerk', 'email' => 'gast@example.test', 'max_submissions' => 3], 1);
    $mails = [];
    $bote = new UploadInvitationMailer(static function (string $an, string $betreff, string $text) use (&$mails): bool {
        $mails[] = [$an, $betreff, $text];

        return true;
    });
    $einladung = $dienst->find($neu['id']);
    Hoch::gleich([true, true], [$bote->send($einladung, $neu['token'], 'de'), $bote->send($einladung, $neu['token'], 'en')], 'gesendet');
    Hoch::pruefe($mails[0][0] === 'gast@example.test' && str_contains($mails[0][2], '/upload?invitation=' . $neu['token']) && str_contains($mails[0][2], '3 Einsendungen'), 'Link, Frist und Anzahl', $mails[0][2]);
    Hoch::pruefe(str_contains($mails[1][2], '/en/upload?invitation=') && str_contains($mails[1][1], 'Invitation'), 'auf Englisch mit englischer Adresse', $mails[1]);
    Hoch::pruefe(!str_contains(json_encode($mails, JSON_UNESCAPED_UNICODE), 'Interner Vermerk'), 'die Bezeichnung bleibt intern');
    Hoch::gleich(false, $bote->send(['email' => "a@b.de\nBcc: x@y.de"] + $einladung, $neu['token'], 'de'), 'keine ungültige Adresse');
    Hoch::gleich(0, (int) Database::instance()->get_var('SELECT COUNT(*) FROM cms_mail_queue WHERE body LIKE ?', ['%invitation=%']), 'der Link steht nie in der Warteschlange');
});

Database::instance()->execute("DELETE FROM cms_upload_submissions WHERE reference LIKE 'MELDUNG-%'");
Hoch::leere();
update_option(UploadNotifier::OPTION, '');
Hoch::antworten();
