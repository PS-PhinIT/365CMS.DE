<?php
/** Teil von public-upload: Übernehmen, Ablehnen, Prüfung durch ein Plugin, Aufbewahrung, Auskunft, Löschung und Sicherung (T452-42; S453-12). */

declare(strict_types=1);

require __DIR__ . '/helfer.php';

use CMS\Database;
use CMS\Hooks;
use CMS\Services\PublicUpload\PublicUploadSettings;
use CMS\Services\PublicUpload\UploadInvitationService;
use CMS\Services\PublicUpload\UploadRepository;
use CMS\Services\UserDataExporter;
use CMS\WP_Error;

$eingang = UploadRepository::getInstance();
$db = Database::instance();
Hoch::leere();
Hoch::stelle(['access_login' => '1', 'max_per_hour' => 1000]);
$von = static function (string $konto, array $dateien = ['a.png' => Hoch::PNG, 'b.txt' => 'Hallo'], array $angaben = []): int {
    Hoch::als($konto);
    $id = Hoch::id($antwort = Hoch::sende($dateien, $angaben + ['name' => ucfirst($konto), 'email' => $konto . '@example.test', 'message' => 'Bitte']));
    if ($id === 0) {
        throw new RuntimeException(json_encode($antwort, JSON_UNESCAPED_UNICODE));
    }

    return $id;
};
$ziel = static function (string $pfad, array $datei): array {
    copy($pfad, $pfad . '.ziel');
    unlink($pfad . '.ziel');

    return ['type' => 'media', 'ref' => 'uploads/' . $datei['original_name']];
};

Hoch::teil('Übernehmen und Ablehnen', static function () use ($eingang, $von, $ziel): void {
    $id = $von('mona');
    [$a, $b] = $eingang->filesOf($id);
    $pfad = $eingang->path($eingang->file((int) $a['id']));
    Hoch::gleich(['type' => 'media', 'ref' => 'uploads/a.png', 'already' => false], $eingang->adopt((int) $a['id'], 1, $ziel), 'Datei übernommen');
    Hoch::gleich([false, 'new'], [is_file((string) $pfad), $eingang->find($id)['status']], 'aus dem Eingang weg, die Einsendung bleibt offen');
    $aufrufe = 0;
    $doppelt = $eingang->adopt((int) $a['id'], 1, static function () use (&$aufrufe): array {
        $aufrufe++;

        return ['type' => 'media', 'ref' => 'zweite'];
    });
    Hoch::gleich([0, true, 'uploads/a.png'], [$aufrufe, $doppelt['already'], $doppelt['ref']], 'ein zweites Mal legt nichts an');
    $fehler = $eingang->adopt((int) $b['id'], 1, static fn (): WP_Error => new WP_Error('ziel', 'Kein Platz'));
    Hoch::pruefe($fehler instanceof WP_Error && $fehler->get_error_code() === 'ziel' && $eingang->path($eingang->file((int) $b['id'])) !== null, 'scheitert das Ziel, bleibt die Datei im Eingang');
    $eingang->adopt((int) $b['id'], 7, $ziel);
    $fertig = $eingang->find($id);
    Hoch::gleich(['accepted', 7, 0], [$fertig['status'], (int) $fertig['handled_by'], Hoch::bestand()[2]], 'alles übernommen: Einsendung fertig, Ordner weg');

    $id = $von('mona');
    Hoch::gleich([true, 'rejected', 0, 2], [$eingang->reject($id, 1), $eingang->find($id)['status'], Hoch::bestand()[2], count($eingang->filesOf($id))], 'Ablehnen löscht die Dateien, der Eintrag bleibt lesbar');
    Hoch::pruefe($eingang->reject($id, 1) instanceof WP_Error && $eingang->adopt((int) $eingang->filesOf($id)[0]['id'], 1, $ziel) instanceof WP_Error, 'danach geht nichts mehr');
    $id = $von('mona');
    $eingang->adopt((int) $eingang->filesOf($id)[0]['id'], 1, $ziel);
    $eingang->reject($id, 1);
    Hoch::gleich(['accepted', 0], [$eingang->find($id)['status'], Hoch::bestand()[2]], 'Rest abgelehnt: gilt als übernommen');
    Hoch::gleich([1, 2, 3, 3, 0], [$eingang->count(['status' => 'rejected']), $eingang->count(['status' => 'accepted']), $eingang->count(['search' => 'b.tx']), count($eingang->list(['search' => 'mona@'])), $eingang->count(['search' => '100%'])], 'Filter und Suche');
    Hoch::gleich([2, strlen(Hoch::PNG) + 5], array_map(intval(...), [$eingang->list()[0]['file_count'], $eingang->list()[0]['total_bytes']]), 'Liste nennt Zahl und Größe');
});

Hoch::teil('S453-12 Prüfung durch ein Plugin', static function () use ($eingang, $von, $ziel): void {
    Hoch::gleich([false, true, false], [UploadRepository::scannerActive(), UploadRepository::mayAdopt('unchecked'), UploadRepository::mayAdopt('infected')], 'ohne Plugin: ungeprüft übernehmbar, bekannte Funde nicht');
    $gesehen = [];
    Hooks::addFilter('cms_public_upload_scan', static function (string $stand, string $pfad, array $datei) use (&$gesehen): string {
        $gesehen[] = [$stand, is_file($pfad), $datei['name'], $datei['size']];

        return match ($datei['name']) {
            'virus.txt' => 'infected',
            'warte.txt' => 'pending',
            'kaputt.txt' => throw new RuntimeException('Scanner'),
            'quatsch.txt' => 'vielleicht',
            default => 'clean',
        };
    }, 10);
    $protokoll = ini_set('error_log', '/dev/null');
    $id = $von('mona', ['gut.txt' => 'gut', 'virus.txt' => 'x', 'warte.txt' => 'x', 'kaputt.txt' => 'x', 'quatsch.txt' => 'x']);
    ini_set('error_log', (string) $protokoll);
    $dateien = $eingang->filesOf($id);
    Hoch::gleich(['clean', 'infected', 'pending', 'error', 'error'], array_column($dateien, 'scan_result'), 'Ergebnis je Datei');
    Hoch::gleich(['unchecked', true, 'gut.txt', 3], $gesehen[0], 'das Plugin bekommt Pfad und Angaben');
    Hoch::gleich([false, true, true, true, true], array_map(static fn (array $datei): bool => $eingang->adopt((int) $datei['id'], 1, $ziel) instanceof WP_Error, $dateien), 'nur saubere Dateien lassen sich übernehmen');
    $eingang->setScanResult((int) $dateien[2]['id'], 'clean');
    Hoch::pruefe(is_array($eingang->adopt((int) $dateien[2]['id'], 1, $ziel)), 'spätere Antwort des Plugins gilt');
});

Hoch::teil('T452-42 Aufbewahrung', static function () use ($db, $eingang, $von, $ziel): void {
    Hoch::leere();
    $alt = date('Y-m-d H:i:s', time() - 91 * 86400);
    $jung = date('Y-m-d H:i:s', time() - 89 * 86400);
    $ids = [];
    foreach (['offen' => $alt, 'offenJung' => $jung, 'abgelehnt' => $alt, 'abgelehntJung' => $jung, 'fertig' => $alt, 'fertigJung' => $jung] as $name => $zeit) {
        $ids[$name] = $von('mona');
        if (str_starts_with($name, 'abgelehnt')) {
            $eingang->reject($ids[$name], 1);
        } elseif (str_starts_with($name, 'fertig')) {
            foreach ($eingang->filesOf($ids[$name]) as $datei) {
                $eingang->setScanResult((int) $datei['id'], 'clean');
                $eingang->adopt((int) $datei['id'], 1, $ziel);
            }
        }
        $db->execute('UPDATE cms_upload_submissions SET created_at = ?, handled_at = IF(handled_at IS NULL, NULL, ?) WHERE id = ?', [$alt > $zeit ? $alt : $zeit, $zeit, $ids[$name]]);
    }
    $einladungen = UploadInvitationService::getInstance();
    $leer = $einladungen->create(['label' => 'leer', 'email' => 'x@example.com'], 1)['id'];
    $benutzt = $einladungen->create(['label' => 'benutzt', 'email' => 'y@example.com'], 1)['id'];
    $gueltig = $einladungen->create(['label' => 'gültig', 'email' => 'z@example.com'], 1)['id'];
    $db->execute('UPDATE cms_upload_invitations SET expires_at = ? WHERE id IN (?, ?)', [$alt, $leer, $benutzt]);
    $db->execute('UPDATE cms_upload_submissions SET invitation_id = ? WHERE id = ?', [$benutzt, $ids['offenJung']]);

    CMS\Services\FeatureHooks\PublicUploadHooks::registerRetentionRule();
    $regel = array_values(array_filter(CMS\Services\DataRetentionService::getInstance()->getRules(), static fn (mixed $regel): bool => is_object($regel) && $regel->key === 'public_uploads.submissions'))[0];
    Hoch::gleich([90, 5], [$regel->days(), $regel->countDue()], 'Vorgabe 90 Tage, Vorschau zählt');
    PublicUploadSettings::getInstance()->save(['retention_days' => '0']);
    Hoch::gleich([0, 0], [$regel->days(), $regel->prune()], '0 schaltet die Regel aus');
    PublicUploadSettings::getInstance()->save(['retention_days' => '90']);
    Hoch::gleich([5, 0, 0], [$regel->prune(), $regel->countDue(), $regel->prune()], 'ein Lauf erledigt alles');
    Hoch::gleich([null, 'new', null, 'rejected', 'accepted', 'accepted'], array_map(static fn (int $id): ?string => $eingang->find($id)['status'] ?? null, array_values($ids)), 'alte offene und abgelehnte sind weg, junge bleiben');
    Hoch::gleich([1, 8], [Hoch::bestand()[2], Hoch::bestand()[1]], 'samt Dateien');
    $fertig = $eingang->find($ids['fertig']);
    Hoch::gleich([null, null, null, null, 'Mona'], [$fertig['user_id'], $fertig['sender_name'], $fertig['sender_email'], $fertig['message'], $eingang->find($ids['fertigJung'])['sender_name']], 'übernommene verlieren die Angaben zur Person');
    Hoch::gleich([null, null, 'z@example.com'], [$einladungen->find($leer), $einladungen->find($benutzt)['email'], $einladungen->find($gueltig)['email']], 'abgelaufene Einladungen');
});

Hoch::teil('T452-42 Auskunft und Löschung', static function () use ($db, $eingang, $von, $ziel): void {
    Hoch::leere();
    $mona = Hoch::als('mona');
    $offen = $von('mona');
    $teils = $von('mona');
    $eingang->adopt((int) $eingang->filesOf($teils)[0]['id'], 1, $ziel);
    $fremd = $von('emil');
    $gast = $von('emil', ['c.txt' => 'x'], ['email' => 'MONA@example.test', 'name' => 'Mona als Gast']);
    $db->execute('UPDATE cms_upload_submissions SET user_id = NULL WHERE id = ?', [$gast]);
    $einladung = UploadInvitationService::getInstance()->create(['label' => 'Von Mona', 'email' => 'dritte@example.com'], $mona)['id'];
    $fuerMona = UploadInvitationService::getInstance()->create(['label' => 'Für Mona', 'email' => 'mona@example.test'], 1)['id'];
    $db->execute('UPDATE cms_upload_submissions SET handled_by = ? WHERE id = ?', [$mona, $fremd]);

    $auskunft = UserDataExporter::collect($db->getPdo(), $db->getPrefix(), $mona, 'mona@example.test');
    Hoch::gleich([3, 5, ['Für Mona', 'Von Mona']], [count($auskunft['upload_submissions']), count($auskunft['upload_files']), array_column($auskunft['upload_invitations'], 'label')], 'Auskunft: Einsendungen nach Konto und Adresse, Dateien, Einladungen');
    Hoch::pruefe(in_array('a.png', array_column($auskunft['upload_files'], 'original_name'), true) && !str_contains((string) json_encode($auskunft['upload_invitations'] + [], JSON_UNESCAPED_UNICODE), 'dritte@'), 'mit Dateinamen, ohne Adresse anderer', $auskunft['upload_files']);
    Hoch::pruefe(!str_contains((string) json_encode([$auskunft['upload_files'], $auskunft['upload_submissions'], $auskunft['upload_invitations']]), 'stored_name') && !str_contains((string) json_encode($auskunft['upload_invitations']), 'token'), 'ohne Ablagenamen und Link');
    $ohneKonto = UserDataExporter::collect($db->getPdo(), $db->getPrefix(), 0, 'mona@example.test');
    Hoch::gleich([3, 5, false], [count($ohneKonto['upload_submissions']), count($ohneKonto['upload_files']), isset($ohneKonto['content_mentions'])], 'Auskunft ohne Konto über die Adresse');
    Hoch::gleich([2, 4], [count(($nurKonto = UserDataExporter::collect($db->getPdo(), $db->getPrefix(), $mona))['upload_submissions']), count($nurKonto['upload_files'])], 'ohne bestätigte Adresse nur das Konto');

    Hooks::doAction('dsgvo_delete_data', $mona, 'mona@example.test');
    CMS\Services\UserDataEraser::erase($db->getPdo(), $db->getPrefix(), $mona);
    $rest = $eingang->find($teils);
    Hoch::gleich([null, null, 'accepted'], [$eingang->find($offen), $eingang->find($gast), $rest['status']], 'nicht übernommene gelöscht, auch ohne Konto unter der Adresse');
    Hoch::gleich([null, null, null, null, 'media'], [$rest['user_id'], $rest['sender_name'], $rest['sender_email'], $rest['message'], $rest['files'][0]['target_type']], 'übernommene ohne Angaben zur Person');
    Hoch::gleich(['Emil', null, 1], [$eingang->find($fremd)['sender_name'], $eingang->find($fremd)['handled_by'], Hoch::bestand()[2]], 'fremde bleibt, ohne das Konto als Bearbeiter; nur ihr Ordner ist noch da');
    Hoch::gleich([null, 'dritte@example.com', null], [UploadInvitationService::getInstance()->find($einladung)['created_by'], UploadInvitationService::getInstance()->find($einladung)['email'], UploadInvitationService::getInstance()->find($fuerMona)['email']], 'Einladungen ohne Ersteller und ohne Adresse der Person');

    $weg = $von('emil');
    $db->execute('UPDATE cms_upload_submissions SET user_id = 999999 WHERE id = ?', [$weg]);
    Hoch::gleich([1, null], [$eingang->eraseRemovedAccounts(), $eingang->find($weg)], 'Tageslauf räumt Reste gelöschter Konten weg');
});

Hoch::teil('Sicherung', static function () use ($db): void {
    $bereiche = CMS\Services\Backup\PrivateBackupAreas::all($db);
    Hoch::gleich([true, false], [in_array('public-uploads', $bereiche, true), in_array('upload-parts', $bereiche, true)], 'Eingang wird gesichert, angefangene Teile nicht');
});

Hoch::teil('Vor dem Datenbank-Update', static function () use ($db, $eingang): void {
    Hoch::leere();
    Hoch::stelle(['access_login' => '1', 'access_invitation' => '1']);
    Hoch::als('mona');
    $tabellen = ['upload_submissions', 'upload_files', 'upload_invitations'];
    foreach ($tabellen as $tabelle) {
        $db->getPdo()->exec("RENAME TABLE cms_{$tabelle} TO weg_{$tabelle}");
    }
    $protokoll = ini_set('error_log', '/dev/null');
    try {
        $einladung = UploadInvitationService::getInstance()->findByToken(str_repeat('a', 64));
        $zugang = CMS\Services\PublicUpload\UploadAccess::getInstance()->acceptInvitation(str_repeat('a', 64));
        $antwort = Hoch::sende();
        Hooks::doAction('dsgvo_delete_data', 999, 'weg@example.test');
        $geloescht = $eingang->erasePerson(999, 'weg@example.test');
        $aufgeraeumt = [$eingang->countDue(90), $eingang->prune(90), $eingang->eraseRemovedAccounts()];
        $auskunft = UserDataExporter::collect($db->getPdo(), $db->getPrefix(), 999, 'weg@example.test');
    } finally {
        ini_set('error_log', (string) $protokoll);
        foreach ($tabellen as $tabelle) {
            $db->getPdo()->exec("RENAME TABLE weg_{$tabelle} TO cms_{$tabelle}");
        }
    }
    Hoch::pruefe($einladung === null && $zugang instanceof WP_Error, 'Einladung gilt als unbekannt');
    Hoch::pruefe($antwort['success'] === false && ($antwort['error'] ?? '') !== '' && !str_contains($antwort['error'], 'SQL'), 'Annahme lehnt mit einer Meldung ab', $antwort);
    Hoch::gleich([0, [0, 0, 0], false], [$geloescht, $aufgeraeumt, isset($auskunft['upload_submissions'])], 'Löschung, Aufräumen und Auskunft laufen ohne die Tabellen durch');
});

Hoch::leere();
PublicUploadSettings::getInstance()->save(['enabled' => '0']);
Hoch::antworten();
