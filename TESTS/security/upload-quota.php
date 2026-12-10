<?php
/**
 * Audit 4.2.0 (AP-06, Punkt 06.6): Speicherkontingent für Mitglieder-Uploads. Ohne Datenbank.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Services\Media\MemberUploadQuota;

T::run('AP-06 / 06.6: Mitglieder-Uploads haben ein Speicherkontingent je Mitglied (TMP-AP06-2)', static function (): void {
    // Gemessen: Mit eingeschalteten Mitglieder-Uploads nahm /api/upload 4 × 4 MB nacheinander und 6 × 3 MB gleichzeitig an,
    // ohne Grenze je Mitglied. Mit Kontingent 10 MB: 2 von 4 bzw. 3 von 6 angenommen.
    T::check(!defined('CMS_MEMBER_UPLOAD_QUOTA_MB'), 'Testprozess ohne eigene Konstante');
    T::same(200 * 1024 * 1024, MemberUploadQuota::limitBytes(), 'Standard: 200 MB je Mitglied');
    $mb = 1024 * 1024;
    T::check(MemberUploadQuota::allows(8 * $mb, 2 * $mb, 10 * $mb), 'genau bis zur Grenze erlaubt');
    T::check(!MemberUploadQuota::allows(8 * $mb, 2 * $mb + 1, 10 * $mb), 'ein Byte darüber abgelehnt');
    T::check(!MemberUploadQuota::allows(11 * $mb, 0, 10 * $mb), 'schon überschritten: auch leere Datei abgelehnt');
    T::check(MemberUploadQuota::allows(500 * $mb, 500 * $mb, 0), 'Grenze 0: ohne Kontingent');

    $dir = sys_get_temp_dir() . '/cms-ap06-quota-' . getmypid();
    @mkdir($dir . '/unter/tiefer', 0700, true);
    file_put_contents($dir . '/a.pdf', str_repeat('a', 1000));
    file_put_contents($dir . '/unter/b.png', str_repeat('b', 300));
    file_put_contents($dir . '/unter/tiefer/c.webp', str_repeat('c', 24));
    $outside = sys_get_temp_dir() . '/cms-ap06-quota-aussen-' . getmypid();
    file_put_contents($outside, str_repeat('x', 5000));
    @symlink($outside, $dir . '/link');
    T::same(1324, MemberUploadQuota::directoryBytes($dir), 'alle Dateien des Ordners samt Unterordnern, Verweise nicht');
    T::same(0, MemberUploadQuota::directoryBytes($dir . '/fehlt'), 'fehlender Ordner: 0');
    @unlink($dir . '/link');
    @unlink($outside);
    @unlink($dir . '/unter/tiefer/c.webp');
    @unlink($dir . '/unter/b.png');
    @unlink($dir . '/a.pdf');
    @rmdir($dir . '/unter/tiefer');
    @rmdir($dir . '/unter');
    @rmdir($dir);

    // Prüfung im Upload-Weg: nur für Mitglieder, unter der Sperre, vor der Ablage; Sperre auch bei Fehlern frei.
    $source = (string) file_get_contents(ABSPATH . 'core/Services/FileUploadService.php');
    $lock = strpos($source, '$quotaLock = Media\MemberUploadQuota::lock($userId);');
    $check = strpos($source, 'if (!Media\MemberUploadQuota::allows($quotaUsed, (int) ($uploadFile[\'size\'] ?? 0), $quotaLimit)) {');
    $store = strpos($source, '$uploadResult = $mediaService->uploadManagedFile($uploadFile, $targetPath, !$isAdmin);');
    T::check($lock !== false && $check !== false && $store !== false && $lock < $check && $check < $store, 'Sperre, dann Kontingent, dann Ablage');
    T::check(preg_match('/if \(!\$isAdmin\) \{\s*\$quotaLimit = Media\\\\MemberUploadQuota::limitBytes\(\);/', $source) === 1, 'Kontingent nur für Mitglieder (Admins unbegrenzt)');
    T::check(preg_match('/\} finally \{\s*Media\\\\MemberUploadQuota::release\(\$quotaLock\);/', $source) === 1, 'Sperre im finally freigegeben');
    T::check(str_contains(substr($source, (int) $check, 900), "'upload.member_quota_exceeded'"), 'eigener Fehlercode für das Protokoll');
});
