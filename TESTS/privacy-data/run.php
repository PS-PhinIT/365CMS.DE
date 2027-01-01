<?php
/**
 * Datenschutz: Sitzungskennungen, Löschung, Aufbewahrung, Schlüssel (Audit 4.3.6, AP-436-10).
 *
 * Teil 1 ohne Datenbankserver (SQLite im Speicher, Dateisystem, Quelltext):
 *  - PRIV-05: UserDataEraser löscht kontobezogene Theme-Anpassungen, Passwort-Links und Anmeldeversuche der Adresse bzw. des
 *    Benutzernamens, nimmt Seitenaufrufen und Web-Vitals den Kontobezug, löscht die Upload-Ordner des Mitglieds samt
 *    Medienzeilen; Beiträge zeigen statt des Bildes einen Platzhalter.
 *  - PRIV-06: ohne CMS_ENCRYPTION_KEY und mit Platzhaltern (oder leeren) AUTH_KEY/SECURE_AUTH_KEY verschlüsselt CryptoService
 *    nichts, die Schlüsselprüfung des Sicherheits-Audits ist kritisch.
 *  - PRIV-01: Seitenaufrufe, Web-Vitals und Funktionsnutzung speichern den Besucherschlüssel statt session_id().
 *  - REFS-18: Cookie-Banner ohne festes /datenschutz.
 *
 * Teil 2 mit MariaDB/MySQL (frische Installation über den Installer, eingebauter PHP-Server, Kindprozesse wie cli.php):
 *  - PRIV-01: nach Anmeldung und Seitenaufruf mit Statistik-Einwilligung steht in page_views nicht die Sitzungskennung des
 *    Cookies; der gespeicherte Wert als Cookie öffnet /member/profile nicht.
 *  - PRIV-02/03/05: endgültiges Löschen über die Benutzerverwaltung löscht Formulareingänge, Newsletter, Feed-Abo und -Digest,
 *    Exportdateien, Uploads, Theme-Anpassungen, Passwort-Links und Anmeldeversuche; der Löschantrag löst
 *    `dsgvo_delete_data` genau einmal aus.
 *  - PRIV-03: der tägliche Cron löscht Konto- und Rechnungsexporte nach 30 Tagen.
 *  - PRIV-04: `retention:run` löscht abgelaufene Sitzungen, Passwort-Links, Anmeldeversuche und E-Mail-Bestätigungen.
 *  - REFS-09: Bezeichnungen der Löschregeln auf Englisch bei Sprache `en`.
 *  - REFS-18: frische Installation ohne Link auf eine fehlende Datenschutzseite; nach Zuordnung zeigen Formular, Newsletter
 *    und Banner deren Adresse.
 *  - PRIV-06: schwacher Schlüssel: SettingsService speichert kein neues Geheimnis, Bericht kritisch.
 *
 *   CMS_TEST_DB_HOST=127.0.0.1 CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… php TESTS/privacy-data/run.php [-v]
 *
 * Ohne Datenbank läuft nur Teil 1 (Hinweis, Exit 0). Datenbank und Testinstallation werden am Ende entfernt.
 */

declare(strict_types=1);

const PD_MEMBER_PASSWORD = 'Mitglied-Daten-2026!x';
const PD_ADMIN_PASSWORD = 'Admin-Daten-2026!x';

// Kindprozess: Installer wie install.php (setzt ABSPATH auf die Testinstallation).
if (($argv[1] ?? '') === '--install') {
    define('ABSPATH', rtrim((string) $argv[2], '/') . '/');
    pdInstall((string) $argv[2], (string) $argv[3], (string) $argv[4]);
}

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';

T::$verbose = in_array('-v', $argv ?? [], true);

use CMS\Services\UserDataEraser;

// ── Teil 1: ohne Datenbankserver ────────────────────────────────────────────────────────────────────────────────────

T::run('PRIV-05: UserDataEraser – Theme-Anpassungen, Passwort-Links, Anmeldeversuche, Kontobezug der Statistik', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE cms_theme_customizations (id INTEGER PRIMARY KEY, user_id INTEGER NULL, setting_key TEXT)');
    $pdo->exec("INSERT INTO cms_theme_customizations (user_id, setting_key) VALUES (7, 'farbe'), (NULL, 'site'), (8, 'farbe')");
    $pdo->exec('CREATE TABLE cms_page_views (id INTEGER PRIMARY KEY, user_id INTEGER NULL, page_slug TEXT)');
    $pdo->exec("INSERT INTO cms_page_views (user_id, page_slug) VALUES (7, 'a'), (7, 'b'), (8, 'c')");
    $pdo->exec('CREATE TABLE cms_core_web_vitals (id INTEGER PRIMARY KEY, user_id INTEGER NULL)');
    $pdo->exec('INSERT INTO cms_core_web_vitals (user_id) VALUES (7), (9)');
    $pdo->exec('CREATE TABLE cms_feature_usage (id INTEGER PRIMARY KEY, user_id INTEGER NULL, feature_key TEXT)');
    $pdo->exec("INSERT INTO cms_feature_usage (user_id, feature_key) VALUES (7, 'admin.posts'), (7, 'member.profile'), (8, 'admin.posts')");
    $pdo->exec('CREATE TABLE cms_password_resets (id INTEGER PRIMARY KEY, email TEXT, token TEXT)');
    $pdo->exec("INSERT INTO cms_password_resets (email, token) VALUES ('Maria@Example.org', 't1'), ('otto@example.org', 't2')");
    $pdo->exec('CREATE TABLE cms_login_attempts (id INTEGER PRIMARY KEY, username TEXT, ip_address TEXT)');
    $pdo->exec("INSERT INTO cms_login_attempts (username, ip_address) VALUES ('maria', '203.0.113.1'), ('MARIA@example.org', '203.0.113.2'), ('otto', '203.0.113.3'), (NULL, '203.0.113.4')");

    $result = UserDataEraser::erase($pdo, 'cms_', 7, ['maria@example.org', 'Maria', '', '  ']);

    T::same(1, $result['theme_customizations'] ?? null, 'Theme-Anpassung des Kontos gelöscht');
    T::same(['site', 'farbe'], $pdo->query('SELECT setting_key FROM cms_theme_customizations ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'Anpassungen der Website (user_id NULL) und anderer Konten bleiben');
    T::same(['3', '0'], [(string) $pdo->query('SELECT COUNT(*) FROM cms_page_views')->fetchColumn(), (string) $pdo->query('SELECT COUNT(*) FROM cms_page_views WHERE user_id = 7')->fetchColumn()], 'Seitenaufrufe bleiben, ohne Kontobezug');
    T::same('1', (string) $pdo->query('SELECT COUNT(*) FROM cms_core_web_vitals WHERE user_id IS NULL')->fetchColumn(), 'Web-Vitals ohne Kontobezug');
    T::same(2, $result['feature_usage'] ?? null, 'Funktionsnutzung: Kontobezug entfernt (2 Zeilen)');
    T::same([null, null, '8'], array_map(static fn ($v) => $v === null ? null : (string) $v, $pdo->query('SELECT user_id FROM cms_feature_usage ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)), 'Funktionsnutzung bleibt für die Statistik, fremdes Konto unverändert');
    T::same(['otto@example.org'], $pdo->query('SELECT email FROM cms_password_resets')->fetchAll(PDO::FETCH_COLUMN), 'Passwort-Link der Adresse gelöscht (ohne Groß-/Kleinschreibung)');
    T::same(['otto', null], $pdo->query('SELECT username FROM cms_login_attempts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'Anmeldeversuche mit Benutzername und Adresse gelöscht, fremde bleiben');
    T::same(0, UserDataEraser::erase($pdo, 'cms_', 8)['password_resets'] ?? 0, 'ohne Kennungen werden Passwort-Links nicht angefasst');
});

T::run('PRIV-05: Anmeldeversuche unter Kontoschlüsseln (uid:, user:, login:, gekürzte Kennungen) werden gelöscht', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }
    $email = 'Maria.Mustermann-mit-sehr-langer-adresse@example-organisation.example.org';
    $username = 'Maria';
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE cms_login_attempts (id INTEGER PRIMARY KEY, username TEXT, ip_address TEXT, action TEXT)');
    $insert = $pdo->prepare('INSERT INTO cms_login_attempts (username, ip_address, action) VALUES (?, ?, ?)');
    // Schlüssel wie Auth/AuthManager sie über Security::recordDbRateLimitAttempt() schreiben (lange Kennungen als SHA-256).
    $own = [
        ['uid:7', 'login_account'],
        ['user:7', 'mfa_verify'],
        ['user:7', 'mfa_lock_notice'],
        ['user:7', 'reauth'],
        ['login:maria', 'login_account'],
        ['regname:maria', 'register_reserved'],
        [\CMS\Security::normalizeRateLimitIdentifier('login:' . mb_strtolower($email)), 'login_account'],
        [\CMS\Security::normalizeRateLimitIdentifier($email), 'login'],
        [\CMS\Security::normalizeRateLimitIdentifier('regnotice:' . strtolower($email)), 'register_existing'],
    ];
    $foreign = [['uid:70', 'login_account'], ['user:17', 'mfa_verify'], ['login:otto', 'login_account'], [\CMS\Security::normalizeRateLimitIdentifier('login:' . str_repeat('x', 70)), 'login_account']];
    foreach ([...$own, ...$foreign] as $i => [$identifier, $action]) {
        $insert->execute([$identifier, '203.0.113.' . ($i + 1), $action]);
    }
    T::check(strlen($own[6][0]) === \CMS\Security::RATE_LIMIT_IDENTIFIER_MAX_LENGTH && !str_contains($own[6][0], '@'), 'Vorbedingung: lange Kennung als Hash gespeichert');

    $identifiers = UserDataEraser::accountIdentifiers(7, $email, $username);
    $result = UserDataEraser::erase($pdo, 'cms_', 7, $identifiers);

    T::same(count($own), $result['login_attempts'] ?? null, 'alle ' . count($own) . ' Einträge des Kontos gelöscht (samt IP-Adresse)');
    T::same(array_column($foreign, 0), $pdo->query('SELECT username FROM cms_login_attempts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'Einträge anderer Konten bleiben');
    T::same([], array_values(array_filter(UserDataEraser::accountIdentifiers(0, '', ''), static fn (string $v): bool => $v !== '')), 'ohne Konto-ID, Adresse und Namen keine Kennungen');
    $source = (string) file_get_contents(ABSPATH . 'core/Services/UserService.php');
    T::check(str_contains($source, 'UserDataEraser::accountIdentifiers($user_id,'), 'UserService::deleteUser() übergibt die Kennungen aus accountIdentifiers()');
});

T::run('PRIV-05 (F8-11): Upload-Ordner des Mitglieds samt Medienzeilen gelöscht, Platzhalter im Beitrag', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }
    $root = sys_get_temp_dir() . '/cms-privacy-uploads-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $outside = $root . '-outside';
    foreach (['member/user-7/2026', 'editorjs/user-7', 'member/user-70', '2026/01'] as $dir) {
        mkdir($root . '/' . $dir, 0755, true);
    }
    mkdir($outside, 0755, true);
    register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($root) . ' ' . escapeshellarg($outside)));
    file_put_contents($root . '/member/user-7/2026/foto.jpg', 'x');
    file_put_contents($root . '/member/user-7/avatar.png', 'x');
    file_put_contents($root . '/editorjs/user-7/bild.png', 'x');
    file_put_contents($root . '/member/user-70/fremd.jpg', 'x');
    file_put_contents($root . '/2026/01/site.jpg', 'x');
    file_put_contents($outside . '/ziel.txt', 'bleibt');
    symlink($outside, $root . '/member/user-7/link');

    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE cms_media (id INTEGER PRIMARY KEY, filepath TEXT, uploaded_by INTEGER)');
    $pdo->exec("INSERT INTO cms_media (filepath, uploaded_by) VALUES ('member/user-7/2026/foto.jpg', 7), ('/uploads/editorjs/user-7/bild.png', 7), ('member/user-70/fremd.jpg', 70), ('2026/01/site.jpg', 7), ('member/user-7', 7)");

    $called = [];
    $result = UserDataEraser::eraseMemberUploads($pdo, 'cms_', 7, $root, static function (string $relative) use (&$called): bool {
        $called[] = $relative;

        return false;
    });

    T::same(['member/user-7', 'editorjs/user-7'], $called, 'Mediathek wird je Ordner zuerst gefragt (Bildfassungen, Metadaten)');
    T::same(['folders' => 2, 'files' => 3, 'media' => 3], $result, 'zwei Ordner, drei Dateien, drei Medienzeilen gelöscht');
    T::check(!is_dir($root . '/member/user-7') && !is_dir($root . '/editorjs/user-7'), 'Ordner member/user-7 und editorjs/user-7 sind weg');
    T::check(is_file($root . '/member/user-70/fremd.jpg') && is_file($root . '/2026/01/site.jpg'), 'Ordner von Konto 70 und allgemeine Uploads bleiben');
    T::check(is_file($outside . '/ziel.txt'), 'Ziel einer symbolischen Verknüpfung bleibt (nicht verfolgt)');
    T::same(['member/user-70/fremd.jpg', '2026/01/site.jpg'], $pdo->query('SELECT filepath FROM cms_media ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'nur die Medienzeilen der Mitgliedsordner gelöscht');
    T::same(['folders' => 0, 'files' => 0, 'media' => 0], UserDataEraser::eraseMemberUploads($pdo, 'cms_', 0, $root), 'Konto-ID 0 löscht nichts');

    T::check(UserDataEraser::isRemovedMemberUpload('https://example.test/uploads/member/user-7/2026/foto.jpg', $root, 'example.test'), 'Bild des gelöschten Kontos gilt als entfernt');
    T::check(UserDataEraser::isRemovedMemberUpload('https://EXAMPLE.test/uploads/member/user-7/2026/foto.jpg', $root, 'example.test'), 'Host ohne Groß-/Kleinschreibung');
    T::check(!UserDataEraser::isRemovedMemberUpload('https://other.example/uploads/member/user-7/2026/foto.jpg', $root, 'example.test'), 'Bild eines fremden Servers nicht (kein Platzhalter für externe Bilder)');
    T::check(!UserDataEraser::isRemovedMemberUpload('//other.example/uploads/member/user-7/2026/foto.jpg', $root, 'example.test'), 'protokollrelative Adresse eines fremden Servers nicht');
    // Kodierte Pfadanteile: kein Datei-Orakel außerhalb des Mitgliedsordners (vorhandene und fehlende Datei gleich behandelt).
    file_put_contents($outside . '/geheim.txt', 'x');
    // Vom vorhandenen Ordner user-70 aus drei Ebenen hoch liegt das Verzeichnis mit dem Ordner `$outside`.
    $up = str_repeat('%2e%2e/', 3) . basename($outside) . '/';
    T::check(is_file($root . '/member/user-70/' . rawurldecode($up) . 'geheim.txt'), 'Vorbedingung: dekodierter Pfad erreicht die Datei außerhalb');
    foreach (['vorhandene' => 'geheim.txt', 'fehlende' => 'fehlt.txt'] as $label => $name) {
        foreach (['/uploads/member/user-70/' . $up . $name, '/uploads/member/user-70/' . str_replace('%2e%2e', '%2E.', $up) . $name, '/uploads/member/user-70/..%2f..%2f..%2f' . basename($outside) . '%2f' . $name, '/uploads/member/user-70/%252e%252e/' . $name, '/uploads/member/user-70/..%5c' . $name, '/uploads/member/user-70/x%00.jpg'] as $url) {
            T::check(!UserDataEraser::isRemovedMemberUpload($url, $root, 'example.test'), 'kodierter Pfad (' . $label . ' Datei außerhalb): kein Platzhalter – ' . $url);
        }
    }
    T::check(UserDataEraser::isRemovedMemberUpload('/uploads/editorjs/user-7/bild.png?v=2', $root), 'auch mit Abfrageteil');
    T::check(!UserDataEraser::isRemovedMemberUpload('/uploads/member/user-70/fremd.jpg', $root), 'vorhandene Datei eines anderen Kontos nicht');
    T::check(!UserDataEraser::isRemovedMemberUpload('/uploads/2026/01/fehlt.jpg', $root), 'fehlende allgemeine Datei nicht (kein Mitgliedsordner)');
    T::check(!UserDataEraser::isRemovedMemberUpload('/uploads/member/user-7/../../2026/01/site.jpg', $root), 'kein Pfad mit ..');
    T::check(UserDataEraser::isRemovedMemberUpload('/uploads/member/user-7/neues%20foto.jpg', $root), 'kodiertes Leerzeichen bleibt erlaubt');
    T::check(UserDataEraser::isRemovedMemberUpload('/unterordner/uploads/member/user-7/2026/foto.jpg', $root), 'Installation in einem Unterordner');

    // Platzhalter im gerenderten Beitrag (EditorJsRenderer, Bild-Block).
    $renderer = str_replace("\r\n", "\n", (string) file_get_contents(ABSPATH . 'core/Services/EditorJsRenderer.php'));
    $method = preg_match('/private function renderImage\(.*?\n    }\n/s', $renderer, $m) === 1 ? $m[0] : '';
    T::check(str_contains($method, 'UserDataEraser::isRemovedMemberUpload($imageUrl)') && str_contains($method, 'editorjs-image--removed'), 'EditorJsRenderer::renderImage() zeigt für entfernte Mitglieds-Uploads einen Platzhalter');
    foreach (['de' => 'Bild entfernt', 'en' => 'Image removed'] as $lang => $text) {
        T::check(str_contains((string) file_get_contents(ABSPATH . 'lang/' . $lang . '.yaml'), '"editorjs.image.removed": "' . $text . '"'), 'Sprachschlüssel editorjs.image.removed (' . $lang . ')');
    }

});

T::run('PRIV-03: Exportdateien – Bereiche aus den Diensten, Person auch bei Adressen mit { und }', static function (): void {
    T::same([
        \CMS\Services\AccountPrivacyExport::EXPORT_AREA,
        \CMS\Services\Payments\InvoicePrivacy::EXPORT_AREA,
        \CMS\Services\Forms\FormPrivacyService::EXPORT_AREA,
        \CMS\Services\Newsletter\NewsletterPrivacy::EXPORT_AREA,
        \CMS\Services\Community\CommunityPrivacy::EXPORT_AREA,
    ], array_keys(\CMS\Services\PrivacyExportFiles::AREAS), 'AREAS = EXPORT_AREA der fünf Dienste');
    $source = (string) file_get_contents(ABSPATH . 'core/Services/PrivacyExportFiles.php');
    preg_match('/public const AREAS = \[(.*?)\];/s', $source, $m);
    T::same(5, substr_count($m[1] ?? '', '::EXPORT_AREA =>'), 'AREAS nutzt die Konstanten (keine Kopie der Pfade)');

    $read = new \ReflectionMethod(\CMS\Services\PrivacyExportFiles::class, 'readSubject');
    $matches = new \ReflectionMethod(\CMS\Services\PrivacyExportFiles::class, 'matches');
    $file = (string) tempnam(sys_get_temp_dir(), 'cms-privacy-export');
    register_shutdown_function(static fn () => @unlink($file));
    $cases = [
        'Adresse mit }' => ['user_id' => 12, 'email' => 'max}mustermann@example.org'],
        'Adresse mit {' => ['user_id' => 12, 'email' => '{max@example.org'],
        'Adresse mit {} und "' => ['user_id' => null, 'email' => '"a{b}c"@example.org'],
    ];
    foreach ($cases as $label => $subject) {
        foreach ([JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 0] as $flags) {
            file_put_contents($file, json_encode(['type' => 'account', 'generated_at' => date('c'), 'subject' => $subject, 'data' => ['comments' => [['subject' => ['x' => 1]]]]], $flags));
            $parsed = $read->invoke(null, $file);
            T::same($subject, $parsed, $label . ($flags === 0 ? ' (kompakt)' : ' (eingerückt)') . ': subject gelesen');
            T::check(is_array($parsed) && $matches->invoke(null, $parsed, 0, mb_strtolower((string) $subject['email'])), $label . ': Abgleich über die Adresse');
        }
    }
    T::check($matches->invoke(null, $read->invoke(null, $file) ?? [], 0, '"a{b}c"@example.org'), 'Adresse mit Anführungszeichen wird erkannt');
});

T::run('PRIV-06: schwacher Schlüssel – keine neuen Geheimnisse, Schlüsselprüfung kritisch', static function (): void {
    $script = <<<'PHP'
        define('ABSPATH', getenv('PD_ABSPATH'));
        define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');
        define('LOG_LEVEL', 'emergency');
        if (getenv('PD_KEYS') === 'placeholder') {
            define('AUTH_KEY', 'REPLACE_VIA_INSTALLER_AUTH_KEY');
            define('SECURE_AUTH_KEY', 'YOUR_SECURE_AUTH_KEY');
        } elseif (getenv('PD_KEYS') === 'dedicated') {
            define('AUTH_KEY', 'REPLACE_VIA_INSTALLER_AUTH_KEY');
            define('SECURE_AUTH_KEY', 'YOUR_SECURE_AUTH_KEY');
            define('CMS_ENCRYPTION_KEY', str_repeat('ab', 32));
        }
        spl_autoload_register(static function (string $class): void {
            $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (str_starts_with($class, 'CMS\\') && is_file($file)) {
                require $file;
            }
        });
        $crypto = \CMS\Services\CryptoService::getInstance();
        try {
            $cipher = $crypto->encrypt('geheim', \CMS\Services\CryptoService::CONTEXT_SETTINGS, 'test');
            $result = ['encrypted' => $crypto->decrypt($cipher, \CMS\Services\CryptoService::CONTEXT_SETTINGS, 'test') === 'geheim'];
        } catch (\CMS\Services\WeakEncryptionKeyException $e) {
            $result = ['encrypted' => false, 'exception' => $e->getMessage()];
        }
        $result['weak'] = $crypto->hasWeakKey();
        echo json_encode($result);
        PHP;
    foreach (['placeholder' => true, 'none' => true, 'dedicated' => false] as $keys => $weak) {
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['PD_ABSPATH' => ABSPATH, 'PD_KEYS' => $keys]));
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        proc_close($process);
        $result = json_decode($output, true) ?: [];
        T::same($weak, $result['weak'] ?? null, 'Schlüssel ' . $keys . ': hasWeakKey() = ' . ($weak ? 'true' : 'false'), $errors);
        T::same(!$weak, $result['encrypted'] ?? null, 'Schlüssel ' . $keys . ': ' . ($weak ? 'encrypt() lehnt ab' : 'encrypt() verschlüsselt'));
        if ($weak) {
            T::check(str_contains((string) ($result['exception'] ?? ''), 'CMS_ENCRYPTION_KEY'), 'Meldung nennt die Abhilfe CMS_ENCRYPTION_KEY');
        }
    }

    $summary = \CMS\Services\Security\StoredSecretKeyReport::summarize(['weak_key' => true, 'current_key' => 'abc', 'total' => 3, 'stores' => [], 'missing' => [], 'unavailable' => []]);
    T::same('critical', $summary['status'] ?? null, 'Bericht mit weak_key: Status kritisch (Sicherheits-Audit, Systemstatus)');
    T::check(str_contains((string) ($summary['detail'] ?? ''), 'CMS_ENCRYPTION_KEY'), 'Hinweis nennt CMS_ENCRYPTION_KEY');
    T::check(str_contains((string) ($summary['detail'] ?? ''), 'Verschlüsselte Backups werden weiter erstellt, sind mit diesem Schlüssel aber nicht geschützt'), 'Hinweis nennt auch die Backups (encryptFile() verschlüsselt weiter, ohne Schutz)');
    T::check((\CMS\Services\Security\StoredSecretKeyReport::summarize(['weak_key' => false, 'current_key' => 'abc', 'total' => 0, 'stores' => [], 'missing' => [], 'unavailable' => []])['status'] ?? '') !== 'critical', 'ohne weak_key nicht kritisch');

    // Bestätigen der Einrichtung (Schlüssel zwischen Start und Bestätigung schwach geworden): ebenfalls Meldung statt Fehlerseite.
    $member = (string) file_get_contents(ABSPATH . 'member/includes/class-member-controller.php');
    T::same(2, substr_count($member, 'catch (WeakEncryptionKeyException)'), 'Mitgliederbereich: totp_start und totp_confirm fangen die Ablehnung ab');
    $router = (string) file_get_contents(ABSPATH . 'core/Routing/PublicRouter.php');
    T::same(2, substr_count($router, 'catch (Services\\WeakEncryptionKeyException)'), '/mfa-setup: Anzeige und Bestätigung fangen die Ablehnung ab');
    $settings = (string) file_get_contents(ABSPATH . 'core/Services/SettingsService.php');
    T::check(str_contains($settings, 'catch (WeakEncryptionKeyException $e)'), 'SettingsService::set() fängt die Ablehnung ab und meldet false');
    $installer = (string) file_get_contents(ABSPATH . 'install/InstallerService.php');
    T::check(str_contains($installer, "\$normalized['cms_encryption_key'] = \$normalized['cms_encryption_key'] !== '' ? \$normalized['cms_encryption_key'] : \$this->generateSecurityKey();"), 'Installer erzeugt CMS_ENCRYPTION_KEY');
});

T::run('PRIV-01: Statistik speichert den Besucherschlüssel statt session_id()', static function (): void {
    foreach ([
        'core/Services/TrackingService.php' => "'session_id' => VisitorKey::forCurrentSession(),",
        'core/Services/CoreWebVitalsService.php' => '$sessionId = VisitorKey::forCurrentSession();',
        'core/Services/FeatureUsageService.php' => '$sessionId = VisitorKey::forCurrentSession() ?? $this->buildFallbackSessionId();',
    ] as $file => $needle) {
        $source = (string) file_get_contents(ABSPATH . $file);
        T::check(str_contains($source, $needle), $file . ': Besucherschlüssel (VisitorKey)');
        T::check(preg_match("/session_id\\(\\)\\s*\\?:|=>\\s*session_id\\(\\)|\\\$sessionId\\s*=\\s*session_id\\(\\)/", $source) !== 1, $file . ': kein rohes session_id() als gespeicherter Wert');
    }
    $key = \CMS\Services\VisitorKey::fromSessionId('abcdef0123456789abcdef0123456789');
    T::check(\CMS\Services\VisitorKey::isKey($key) && !str_contains((string) $key, 'abcdef0123456789'), 'Besucherschlüssel enthält die Sitzungskennung nicht');
});

T::run('REFS-18: Banner und Formular ohne festes /datenschutz', static function (): void {
    $script = (string) file_get_contents(ABSPATH . 'assets/js/cookieconsent-init.js');
    T::check(!str_contains($script, "cfg.policyUrl || '/datenschutz'"), 'cookieconsent-init.js: kein Rückfall auf /datenschutz');
    T::check(str_contains($script, "var policyLink = policyUrl !== '' ? createElement('a'"), 'cookieconsent-init.js: Datenschutz-Link nur mit Adresse');
    T::same('', \CMS\Services\Forms\FormSettings::defaults()['privacy_url'] ?? null, 'Formulare: Standard privacy_url leer (= zugeordnete Datenschutzerklärung)');
    $register = (string) file_get_contents(ABSPATH . 'themes/cms-default/register.php');
    T::check(!str_contains($register, '/datenschutz"') && str_contains($register, 'LegalPageLinks::privacyUrl()'), 'Registrierung: Datenschutz-Link über LegalPageLinks::privacyUrl()');
    $formsView = (string) file_get_contents(ABSPATH . 'admin/views/forms/settings.php');
    T::check(str_contains($formsView, "\$fmInput('privacy_url', 'forms.settings.privacy_url', 'text', 500, 'forms.settings.privacy_url_hint_legal')"), 'Formular-Einstellungen: kein Platzhalter /datenschutz, Hinweis „Leer = zugeordnete Datenschutzerklärung“');
    foreach (['de' => 'Leer = zugeordnete Datenschutzerklärung', 'en' => 'Empty = assigned privacy policy'] as $lang => $text) {
        T::check((bool) preg_match('/"forms\.settings\.privacy_url_hint_legal": "[^"]*' . preg_quote($text, '/') . '/u', (string) file_get_contents(ABSPATH . 'lang/' . $lang . '.yaml')), 'Sprachschlüssel forms.settings.privacy_url_hint_legal (' . $lang . ')');
    }
    $cookieView = (string) file_get_contents(ABSPATH . 'admin/views/legal/cookies.php');
    T::check(!str_contains($cookieView, "\$settings['cookie_policy_url'] ?? '/datenschutz'") && str_contains($cookieView, 'Leer = zugeordnete Datenschutzerklärung'), 'Cookie-Manager: Feld ohne Vorgabe /datenschutz, mit Hinweis');
    $cookieModule = (string) file_get_contents(ABSPATH . 'admin/modules/legal/CookieManagerModule.php');
    preg_match('/private function normalizePolicyUrl\(string \$url\): string\n    \{.*?\n    \}\n/s', $cookieModule, $m);
    T::check(($m[0] ?? '') !== '' && !str_contains($m[0], '/datenschutz'), 'CookieManagerModule::normalizePolicyUrl(): leer bzw. ungültig = \'\' statt /datenschutz');
    T::check(!str_contains($cookieModule, "\$post['cookie_policy_url'] ?? '/datenschutz'"), 'CookieManagerModule: fehlendes Feld = \'\'');
    $consentService = (string) file_get_contents(ABSPATH . 'core/Services/CookieConsentService.php');
    T::check(!str_contains($consentService, "return '/datenschutz';"), 'CookieConsentService: kein Rückfall auf /datenschutz');
    $newsletter = (string) file_get_contents(ABSPATH . 'core/Services/Newsletter/NewsletterFrontendController.php');
    preg_match('/private static function privacyUrl\(\): string\n    \{.*?\n    \}\n/s', $newsletter, $m);
    T::check(($m[0] ?? '') !== '' && !str_contains($m[0], '/datenschutz') && str_contains($m[0], "return '';"), 'Newsletter: bei Fehler kein Link statt /datenschutz');
    $legal = (string) file_get_contents(ABSPATH . 'admin/modules/legal/LegalSitesModule.php');
    T::check(str_contains($legal, "set(\\CMS\\Services\\Forms\\FormSettings::GROUP, 'privacy_url', \$privacyPath)"), 'Rechtstexte: Zuordnung der Datenschutzerklärung setzt auch forms.privacy_url');
});

T::run('REFS-09: Sprachschlüssel für alle eingebauten Löschregeln (de/en)', static function (): void {
    $keys = ['filter_hint', 'page_views', 'core_web_vitals', 'not_found_logs', 'log_files', 'lock_files', 'activity_log', 'audit_log', 'security_log', 'alert_state',
        'sessions', 'sessions_desc', 'password_resets', 'password_resets_desc', 'login_attempts', 'login_attempts_desc', 'email_tokens', 'email_tokens_desc',
        'mail_queue', 'mail_queue_desc', 'mail_log', 'mail_log_desc', 'webhooks.deliveries', 'webhooks.deliveries_desc', 'invoices.archive', 'invoices.archive_desc', 'api.usage', 'api.usage_desc',
        'content.release_undo', 'content.release_undo_desc', 'public_uploads.submissions', 'public_uploads.submissions_desc'];
    foreach (['ip_hash', 'read_states', 'orphan_uploads', 'drafts', 'reports', 'moderation_log', 'warnings', 'bans', 'revisions'] as $rule) {
        $keys[] = 'community.' . $rule;
        $keys[] = 'community.' . $rule . '_desc';
    }
    foreach (['de', 'en'] as $lang) {
        $yaml = (string) file_get_contents(ABSPATH . 'lang/' . $lang . '.yaml');
        $missing = array_values(array_filter($keys, static fn (string $key): bool => !str_contains($yaml, '"retention.rule.' . $key . '":')));
        T::same([], $missing, $lang . '.yaml: alle Schlüssel retention.rule.* vorhanden');
    }
    T::same('Rückfall', \CMS\Services\Retention\RetentionRule::text('retention.rule.gibt_es_nicht', 'Rückfall'), 'RetentionRule::text(): ohne Übersetzung der deutsche Text');
    foreach (['core/Services/FeatureHooks/WebhookHooks.php' => "RetentionRule::text('retention.rule.' . self::RETENTION_RULE", 'core/Services/FeatureHooks/InvoiceHooks.php' => "RetentionRule::text('retention.rule.' . self::RETENTION_RULE", 'core/Services/Community/CommunityRetention.php' => "RetentionRule::text('retention.rule.' . self::PREFIX . \$key", 'core/Services/Retention/MailRetention.php' => 'return RetentionRule::text($key, $fallback);'] as $file => $needle) {
        T::check(str_contains((string) file_get_contents(ABSPATH . $file), $needle), $file . ': Bezeichnung über Sprachschlüssel');
    }
});

// ── Teil 2: mit Datenbank ───────────────────────────────────────────────────────────────────────────────────────────

$host = (string) getenv('CMS_TEST_DB_HOST');
if ($host === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql') || !extension_loaded('curl') || !function_exists('proc_open')) {
    $why = 'Teil 2 übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl/proc_open fehlt)';
    echo '  ' . $why . PHP_EOL;
    T::info($why);
    T::finish();
}
$minPhp = preg_match("/MIN_PHP = '([0-9.]+)'/", (string) file_get_contents(ABSPATH . 'core/Version.php'), $m) === 1 ? $m[1] : '8.4.1';
if (version_compare(PHP_VERSION, $minPhp, '<')) {
    $why = 'Teil 2 übersprungen: PHP ' . PHP_VERSION . ' liegt unter der Mindestversion ' . $minPhp;
    echo '  ' . $why . PHP_EOL;
    T::info($why);
    T::finish();
}

$dbName = TestDatabasePrefix::resolve('privacy_') . getmypid() . '_' . bin2hex(random_bytes(3));
$site = sys_get_temp_dir() . '/cms-privacy-data-' . $dbName;
$server = null;
register_shutdown_function(static function () use (&$server, $dbName, $site): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    try {
        pdAdminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
    } catch (\Throwable) {
    }
    exec('rm -rf ' . escapeshellarg($site));
});

pdBuildSite($site);
pdAdminPdo()->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$port = pdFreePort();
$base = 'http://127.0.0.1:' . $port;
$install = pdProcess([PHP_BINARY, __FILE__, '--install', $site, $dbName, $base]);
if ($install['code'] !== 0) {
    T::check(false, 'Testinstallation angelegt (Installer)', $install['out'] . $install['err']);
    T::finish();
}
$pdo = pdSitePdo($dbName);
// Cookie-Banner an (Einwilligung für Statistik), sonst zählt TrackingService nichts.
pdSetOption($pdo, 'cookie_consent_enabled', '1');
$server = pdServer($site, $port);
$memberId = pdCreateMember($pdo, 'mitglied', 'mitglied@example.test');

T::run('PRIV-01: page_views speichert nicht die Sitzungskennung des Cookies; der Wert öffnet kein Konto', static function () use ($base, $pdo, $memberId, $site): void {
    $jar = pdJar();
    $login = pdLogin($base, $jar, 'mitglied', PD_MEMBER_PASSWORD);
    T::same(302, $login['status'], 'Anmeldung des Mitglieds', $login['body']);
    $consent = 'cc_cookie=' . rawurlencode(json_encode(['categories' => ['necessary', 'analytics']]));
    $page = pdHttp($base, '/?statistik=1', $jar, [], $consent);
    T::same(200, $page['status'], 'Startseite mit Statistik-Einwilligung');
    $rows = $pdo->query('SELECT session_id FROM cms_page_views WHERE user_id = ' . $memberId)->fetchAll(PDO::FETCH_COLUMN);
    T::check($rows !== [], 'Seitenaufruf des Mitglieds gezählt (' . count($rows) . ')', (string) @file_get_contents($site . '/logs/server.log'));
    $cookies = pdJarCookies($jar);
    $sessionCookie = '';
    foreach (array_keys($cookies) as $name) {
        if (preg_match('/sess/i', (string) $name) === 1) {
            $sessionCookie = (string) $name;
        }
    }
    T::check($sessionCookie !== '', 'Sitzungs-Cookie gefunden (' . implode(', ', array_keys($cookies)) . ')');
    foreach ($rows as $stored) {
        T::check(!in_array((string) $stored, array_values($cookies), true), 'gespeicherter Wert ist nicht die Sitzungskennung des Cookies');
        T::check(\CMS\Services\VisitorKey::isKey((string) $stored), 'gespeicherter Wert ist ein Besucherschlüssel (vk1:…)');
    }
    T::same(200, pdHttp($base, '/member/profile', $jar)['status'], 'Gegenprobe: echte Sitzung öffnet /member/profile');
    if ($rows !== [] && $sessionCookie !== '') {
        // Alle übrigen Cookies (z. B. Gerätekennung) unverändert, nur die Sitzungskennung durch den gespeicherten Wert ersetzt.
        $header = static function (string $sessionValue) use ($cookies, $sessionCookie): string {
            $pairs = [];
            foreach ($cookies + [$sessionCookie => ''] as $name => $value) {
                $pairs[] = $name . '=' . ($name === $sessionCookie ? $sessionValue : $value);
            }

            return implode('; ', $pairs);
        };
        T::same(200, pdHttp($base, '/member/profile', pdJar(), [], $header($cookies[$sessionCookie]))['status'], 'Gegenprobe: dieselben Cookies mit der echten Sitzungskennung öffnen /member/profile');
        $profile = pdHttp($base, '/member/profile', pdJar(), [], $header((string) $rows[0]));
        T::check(in_array($profile['status'], [301, 302, 303], true) && str_contains($profile['location'], 'login'), 'gespeicherter Wert als Sitzungs-Cookie: Weiterleitung zur Anmeldung (' . $profile['status'] . ' ' . $profile['location'] . ')');
    }
});

T::run('REFS-18: frische Installation ohne Link auf eine fehlende Datenschutzseite', static function () use ($base, $pdo, $site): void {
    T::same(404, pdHttp($base, '/datenschutz', pdJar())['status'], 'Vorbedingung: /datenschutz gibt es nicht');
    $contact = pdHttp($base, '/contact', pdJar());
    T::same(200, $contact['status'], '/contact erreichbar');
    T::check(str_contains($contact['body'], 'type="checkbox"'), '/contact: Formular mit Einwilligung');
    T::check(!preg_match('#href="[^"]*/datenschutz"#', $contact['body']), '/contact: kein Link auf /datenschutz');
    $newsletter = pdHttp($base, '/newsletter', pdJar());
    T::same(200, $newsletter['status'], '/newsletter erreichbar');
    T::check(str_contains($newsletter['body'], 'name="consent"'), '/newsletter: Einwilligung vorhanden');
    T::check(!preg_match('#href="[^"]*/datenschutz"#', $newsletter['body']), '/newsletter: kein Link auf /datenschutz');
    $home = pdHttp($base, '/?banner=1', pdJar());
    T::check(str_contains($home['body'], '"policyUrl":""'), 'Cookie-Banner: policyUrl leer (kein Link)', pdExcerpt($home['body'], 'policyUrl'));

    // Seite „privacy-policy“ veröffentlichen und als Datenschutzerklärung zuordnen (Recht → Rechtstexte).
    $pdo->exec("INSERT INTO cms_pages (slug, title, content, status, created_at, updated_at) VALUES ('privacy-policy', 'Datenschutzerklärung', '<p>Text</p>', 'published', NOW(), NOW())");
    $pageId = (int) $pdo->lastInsertId();
    pdSetOption($pdo, 'privacy_page_id', (string) $pageId);
    $sync = pdWorker($site, 'normal', 'sync-privacy', ['page_id' => $pageId]);
    T::same('/privacy-policy', $sync['forms_privacy_url'] ?? null, 'Zuordnung setzt forms.privacy_url', $sync['_raw'] ?? '');
    T::same('/privacy-policy', pdOption($pdo, 'forms.privacy_url'), 'Einstellung forms.privacy_url gespeichert');
    pdClearCache($site);
    $contact = pdHttp($base, '/contact?z=1', pdJar());
    T::check((bool) preg_match('#href="[^"]*/privacy-policy"#', $contact['body']), '/contact: Link auf /privacy-policy', pdExcerpt($contact['body'], 'consent'));
    $newsletter = pdHttp($base, '/newsletter?z=1', pdJar());
    T::check((bool) preg_match('#href="[^"]*/privacy-policy"#', $newsletter['body']), '/newsletter: Link auf /privacy-policy', pdExcerpt($newsletter['body'], 'consent'));
    $home = pdHttp($base, '/?banner=2', pdJar());
    T::check(str_contains($home['body'], '"policyUrl":"/privacy-policy"'), 'Cookie-Banner: policyUrl /privacy-policy', pdExcerpt($home['body'], 'policyUrl'));

    // Entwurf: kein Link mehr; externe Adresse bleibt.
    $pdo->exec("UPDATE cms_pages SET status = 'draft' WHERE id = " . $pageId);
    $urls = pdWorker($site, 'normal', 'privacy-url', ['configured' => '/privacy-policy']);
    T::same(['', ''], [$urls['forms'] ?? null, $urls['legal'] ?? null], 'Seite als Entwurf: kein Link (Formular, Helfer)');
    $urls = pdWorker($site, 'normal', 'privacy-url', ['configured' => 'https://example.org/privacy']);
    T::same('https://example.org/privacy', $urls['legal'] ?? null, 'externe Adresse bleibt');
    $pdo->exec("UPDATE cms_pages SET status = 'published' WHERE id = " . $pageId);
});

T::run('PRIV-02/03/05: endgültiges Löschen über die Benutzerverwaltung entfernt alle Daten der Person', static function () use ($pdo, $site): void {
    $email = 'loeschbar@example.test';
    $userId = pdCreateMember($pdo, 'loeschbar', $email);
    pdSeedPersonalData($pdo, $site, $userId, $email, 'loeschbar');
    $export = pdWorker($site, 'normal', 'export', ['user_id' => $userId, 'email' => $email]);
    T::check(($export['path'] ?? '') !== '' && is_file((string) $export['path']), 'Vorbedingung: Auskunftsdatei geschrieben', $export['_raw'] ?? '');
    $before = pdCounts($pdo, $userId, $email, 'loeschbar');
    T::same(array_fill_keys(array_keys($before), true), array_map(static fn (int $n): bool => $n > 0, $before), 'Vorbedingung: Daten in allen Bereichen');

    $result = pdWorker($site, 'normal', 'hard-delete', ['user_id' => $userId]);
    T::check(!empty($result['result']['success']), 'UsersModule::deleteUser() erfolgreich', $result['_raw'] ?? '');
    T::same([[$userId, $email]], $result['fires'] ?? null, 'dsgvo_delete_data genau einmal mit Konto-ID und bestätigter Adresse');
    $after = pdCounts($pdo, $userId, $email, 'loeschbar');
    T::same(array_fill_keys(array_keys($after), 0), $after, 'keine Zeilen mehr: Formulare, Newsletter, Feeds, Uploads, Theme, Passwort-Links, Anmeldeversuche, Kontobezug der Statistik');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_content_notes WHERE body = 'Privacy-Test'")->fetchColumn(), 'die Notiz bleibt (ohne Kontobezug)');
    T::same(['draft', null], $pdo->query("SELECT status, scheduled_at FROM cms_content_releases WHERE title = 'Privacy-Paket {$userId}'")->fetch(\PDO::FETCH_NUM), 'geplantes Paket steht auf Entwurf');
    T::check((int) $pdo->query("SELECT COUNT(*) FROM cms_notifications n INNER JOIN cms_users u ON u.id = n.user_id AND u.role = 'admin' WHERE n.title LIKE '%Privacy-Paket {$userId}%'")->fetchColumn() > 0, 'Admins erhalten eine Mitteilung, das Paket hatte keinen anderen Ersteller');
    T::same(2, (int) $pdo->query("SELECT COUNT(*) FROM cms_page_views WHERE page_slug = 'privacy-test'")->fetchColumn(), 'Seitenaufrufe bleiben (ohne Kontobezug)');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_feature_usage WHERE feature_key = 'member.profile' AND session_id = 'vk1:00' AND user_id IS NULL")->fetchColumn(), 'Funktionsnutzung bleibt (ohne Kontobezug)');
    T::check(!is_file((string) ($export['path'] ?? '')), 'Auskunftsdatei der Person gelöscht');
    T::check(!is_dir($site . '/uploads/member/user-' . $userId) && !is_dir($site . '/uploads/editorjs/user-' . $userId), 'Upload-Ordner des Mitglieds gelöscht');
    T::check(is_file($site . '/uploads/member/user-' . ($userId + 1000) . '/fremd.jpg'), 'Upload-Ordner anderer Konten bleiben');
});

T::run('PRIV-02: Löschantrag löst dsgvo_delete_data genau einmal aus und löscht die Exportdateien', static function () use ($pdo, $site): void {
    $email = 'antrag@example.test';
    $userId = pdCreateMember($pdo, 'antrag', $email);
    $export = pdWorker($site, 'normal', 'export', ['user_id' => $userId, 'email' => $email]);
    T::check(is_file((string) ($export['path'] ?? '')), 'Vorbedingung: Auskunftsdatei geschrieben');
    pdWorker($site, 'normal', 'deletion-table');
    $pdo->prepare("INSERT INTO cms_privacy_requests (type, user_id, email, status, execute_after) VALUES ('deletion', ?, ?, 'processing', NOW() - INTERVAL 1 DAY)")->execute([$userId, $email]);
    $requestId = (int) $pdo->lastInsertId();
    $result = pdWorker($site, 'normal', 'execute-deletion', ['request_id' => $requestId]);
    T::check(!empty($result['result']['success']), 'Löschantrag ausgeführt', $result['_raw'] ?? '');
    T::same(1, count($result['fires'] ?? []), 'dsgvo_delete_data genau einmal (nicht zusätzlich aus UserService::deleteUser)');
    T::same('0', (string) $pdo->query('SELECT COUNT(*) FROM cms_users WHERE id = ' . $userId)->fetchColumn(), 'Konto gelöscht');
    T::check(!is_file((string) ($export['path'] ?? '')), 'Auskunftsdatei gelöscht');
});

T::run('PRIV-03: täglicher Cron löscht Konto- und Rechnungsexporte nach 30 Tagen', static function () use ($pdo, $site): void {
    $email = 'export@example.test';
    $userId = pdCreateMember($pdo, 'export', $email);
    $old = pdWorker($site, 'normal', 'export', ['user_id' => $userId, 'email' => $email]);
    sleep(1);
    $fresh = pdWorker($site, 'normal', 'export', ['user_id' => $userId, 'email' => $email]);
    T::check(is_file((string) ($old['path'] ?? '')) && is_file((string) ($fresh['path'] ?? '')), 'Vorbedingung: zwei Auskunftsdateien geschrieben');
    // Erst nach dem letzten Export altern lassen: bisher räumte nur der nächste Export auf, kein Cron.
    touch((string) $old['path'], time() - 31 * 86400);
    $invoiceDir = (string) (pdWorker($site, 'normal', 'storage-path', ['area' => 'invoices/privacy-exports'])['path'] ?? '');
    $invoiceOld = $invoiceDir . 'invoices-20260101-120000-0123456789ab.json';
    $invoiceFresh = $invoiceDir . 'invoices-20261201-120000-0123456789ac.json';
    foreach ([$invoiceOld, $invoiceFresh] as $file) {
        file_put_contents($file, json_encode(['type' => 'invoices', 'generated_at' => date('c'), 'subject' => ['user_id' => $userId, 'email' => $email], 'data' => []], JSON_PRETTY_PRINT));
    }
    touch($invoiceOld, time() - 40 * 86400);
    pdWorker($site, 'normal', 'cron-daily');
    clearstatcache();
    T::check(!is_file((string) $old['path']), 'Kontoexport älter als 30 Tage gelöscht');
    T::check(is_file((string) ($fresh['path'] ?? '')), 'frischer Kontoexport bleibt');
    T::check(!is_file($invoiceOld), 'Rechnungsexport älter als 30 Tage gelöscht');
    T::check(is_file($invoiceFresh), 'frischer Rechnungsexport bleibt');
    @unlink($invoiceFresh);
});

T::run('PRIV-04: retention:run löscht abgelaufene Sitzungen, Passwort-Links, Anmeldeversuche und E-Mail-Bestätigungen', static function () use ($pdo, $site): void {
    $userId = pdCreateMember($pdo, 'fristen', 'fristen@example.test');
    $pdo->exec("INSERT INTO cms_sessions (id, user_id, ip_address, user_agent, last_activity, expires_at) VALUES
        ('pd-alt', {$userId}, '203.0.113.1', 'UA', NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 3 DAY),
        ('pd-neu', {$userId}, '203.0.113.2', 'UA', NOW(), NOW() + INTERVAL 1 DAY),
        ('pd-ohne-ablauf-alt', {$userId}, '203.0.113.3', 'UA', NOW() - INTERVAL 400 DAY, NULL),
        ('pd-ohne-ablauf-neu', {$userId}, '203.0.113.4', 'UA', NOW() - INTERVAL 10 DAY, NULL)");
    $pdo->exec("INSERT INTO cms_password_resets (email, token, expires_at) VALUES
        ('fristen@example.test', '" . str_repeat('a', 64) . "', NOW() - INTERVAL 3 DAY),
        ('fristen@example.test', '" . str_repeat('b', 64) . "', NOW() + INTERVAL 1 HOUR)");
    $pdo->exec("INSERT INTO cms_login_attempts (username, ip_address, action, attempted_at) VALUES
        ('fristen', '203.0.113.5', 'login', NOW() - INTERVAL 5 DAY),
        ('fristen', '203.0.113.6', 'login', NOW())");
    $meta = $pdo->prepare('INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES (?, ?, ?)');
    foreach ([['pending_email', 'neu@example.test'], ['pending_email_token', 'tok'], ['pending_email_expires', (string) (time() - 3 * 86400)], ['email_verification_token', 'vtok'], ['email_verification_expires', (string) (time() - 3 * 86400)]] as [$key, $value]) {
        $meta->execute([$userId, $key, $value]);
    }
    $freshUser = pdCreateMember($pdo, 'fristen2', 'fristen2@example.test');
    foreach ([['pending_email', 'neu2@example.test'], ['pending_email_token', 'tok2'], ['pending_email_expires', (string) (time() + 3600)]] as [$key, $value]) {
        $meta->execute([$freshUser, $key, $value]);
    }

    $run = pdProcess([PHP_BINARY, $site . '/cli.php', 'retention:run', '--json', '--allow-root']);
    T::same(0, $run['code'], 'retention:run läuft (Exit 0)', $run['out'] . $run['err']);
    T::same(['pd-neu', 'pd-ohne-ablauf-neu'], $pdo->query("SELECT id FROM cms_sessions WHERE id LIKE 'pd-%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN), 'abgelaufene Sitzungen (und Altzeilen ohne Ablauf über 1 Jahr) gelöscht, gültige bleiben');
    T::same([str_repeat('b', 64)], $pdo->query("SELECT token FROM cms_password_resets WHERE email = 'fristen@example.test'")->fetchAll(PDO::FETCH_COLUMN), 'abgelaufener Passwort-Link gelöscht, gültiger bleibt');
    T::same(['203.0.113.6'], $pdo->query("SELECT ip_address FROM cms_login_attempts WHERE username = 'fristen'")->fetchAll(PDO::FETCH_COLUMN), 'alter Anmeldeversuch gelöscht, frischer bleibt');
    T::same(['email_verified_at'], $pdo->query('SELECT meta_key FROM cms_user_meta WHERE user_id = ' . $userId . ' ORDER BY meta_key')->fetchAll(PDO::FETCH_COLUMN), 'abgelaufene E-Mail-Änderung und Bestätigungs-Link gelöscht, Bestätigungsstatus bleibt');
    T::same(['email_verified_at', 'pending_email', 'pending_email_expires', 'pending_email_token'], $pdo->query('SELECT meta_key FROM cms_user_meta WHERE user_id = ' . $freshUser . ' ORDER BY meta_key')->fetchAll(PDO::FETCH_COLUMN), 'offene, gültige E-Mail-Änderung bleibt');
    $json = json_decode($run['out'], true) ?: [];
    T::check(str_contains($run['out'], 'sessions') && str_contains($run['out'], 'login_attempts'), 'Ergebnis nennt die neuen Regeln', substr($run['out'], 0, 2000));
    unset($json);
});

T::run('REFS-09: Bezeichnungen der Löschregeln folgen der Sprache', static function () use ($pdo, $site): void {
    pdSetOption($pdo, 'language', 'en');
    pdClearCache($site);
    $en = pdWorker($site, 'normal', 'retention-labels')['labels'] ?? [];
    T::same('Mail queue (completed jobs)', $en['mail_queue'][0] ?? null, 'mail_queue englisch');
    T::same('Page views (statistics)', $en['page_views'][0] ?? null, 'page_views englisch');
    T::same('Expired sessions', $en['sessions'][0] ?? null, 'sessions englisch');
    T::same('Webhook delivery log', $en['webhooks.deliveries'][0] ?? null, 'webhooks.deliveries englisch');
    T::same('Invoices', $en['invoices.archive'][0] ?? null, 'invoices.archive englisch');
    T::check(str_contains((string) ($en['page_views'][1] ?? ''), 'Period adjustable'), 'Filter-Hinweis englisch', (string) ($en['page_views'][1] ?? ''));
    foreach ($en as $key => [$label]) {
        if (str_starts_with((string) $key, 'community.')) {
            T::check(str_starts_with((string) $label, 'Community: ') || $key === 'community.ip_hash', $key . ' englisch (' . $label . ')');
        }
    }
    pdSetOption($pdo, 'language', 'de');
    pdClearCache($site);
    $de = pdWorker($site, 'normal', 'retention-labels')['labels'] ?? [];
    T::same('Mail-Queue (erledigte Jobs)', $de['mail_queue'][0] ?? null, 'mail_queue deutsch');
    T::same('Abgelaufene Sitzungen', $de['sessions'][0] ?? null, 'sessions deutsch');
});

T::run('PRIV-06: schwacher Schlüssel – SettingsService speichert kein Geheimnis, Bericht kritisch', static function () use ($pdo, $site): void {
    $weak = pdWorker($site, 'weak', 'secrets');
    T::same(true, $weak['weak'] ?? null, 'Platzhalter-Konfiguration erkannt', $weak['_raw'] ?? '');
    T::same(false, $weak['stored'] ?? null, 'SettingsService::set(..., verschlüsselt) lehnt ab');
    T::same(null, pdOption($pdo, 'privacy_test.api_secret'), 'kein Wert gespeichert');
    T::same('critical', $weak['summary']['status'] ?? null, 'Schlüsselprüfung kritisch');
    $normal = pdWorker($site, 'normal', 'secrets');
    T::same([false, true], [$normal['weak'] ?? null, $normal['stored'] ?? null], 'Gegenprobe mit Installer-Schlüssel: gespeichert');
    T::check(str_starts_with((string) pdOption($pdo, 'privacy_test.api_secret'), 'enc:') || !str_contains((string) pdOption($pdo, 'privacy_test.api_secret'), 'geheim'), 'verschlüsselt gespeichert');
});

T::run('PRIV-06: schwacher Schlüssel – Webhook-Empfänger ohne Geheimnis wird nicht angelegt, Geheimnis bleibt', static function () use ($pdo, $site): void {
    $count = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM cms_webhook_endpoints')->fetchColumn();
    $before = $count();
    $weak = pdWorker($site, 'weak', 'webhook-create');
    T::same(false, $weak['result']['success'] ?? null, 'createEndpoint() meldet Misserfolg statt Ausnahme', $weak['_raw'] ?? '');
    T::same(\CMS\Services\WeakEncryptionKeyException::MESSAGE, $weak['result']['error'] ?? null, 'Meldung nennt die Abhilfe');
    T::same($before, $count(), 'kein (aktiver) Empfänger ohne Geheimnis angelegt');

    $normal = pdWorker($site, 'normal', 'webhook-create');
    T::check(!empty($normal['result']['success']) && (int) ($normal['result']['id'] ?? 0) > 0, 'Gegenprobe mit Installer-Schlüssel: Empfänger angelegt', $normal['_raw'] ?? '');
    $id = (int) ($normal['result']['id'] ?? 0);
    $stored = static fn (): string => (string) $pdo->query('SELECT secret_encrypted FROM cms_webhook_endpoints WHERE id = ' . $id)->fetchColumn();
    $secretBefore = $stored();
    T::check($secretBefore !== '', 'Geheimnis gespeichert');
    $regenerate = pdWorker($site, 'weak', 'webhook-regenerate', ['id' => $id]);
    T::same(false, $regenerate['result']['success'] ?? null, 'regenerateSecret() meldet Misserfolg statt Ausnahme', $regenerate['_raw'] ?? '');
    T::same($secretBefore, $stored(), 'bisheriges Geheimnis bleibt');
    $pdo->exec('DELETE FROM cms_webhook_endpoints WHERE id = ' . $id);
});

T::run('PRIV-06: schwacher Schlüssel – TOTP-Einrichtung zeigt eine Meldung statt einer Fehlerseite', static function () use ($base, $pdo, $site): void {
    $userId = pdCreateMember($pdo, 'mfaschwach', 'mfaschwach@example.test');
    $config = $site . '/config/app.php';
    $original = (string) file_get_contents($config);
    file_put_contents($config, pdWeakConfig($original));
    try {
        pdClearCache($site);
        $jar = pdJar();
        $login = pdLogin($base, $jar, 'mfaschwach', PD_MEMBER_PASSWORD);
        T::same(302, $login['status'], 'Anmeldung mit schwacher Konfiguration', substr($login['body'], 0, 500));
        $page = pdHttp($base, '/member/security', $jar);
        T::same(200, $page['status'], '/member/security erreichbar');
        preg_match('/name="action" value="totp_start">\s*<input type="hidden" name="csrf_token" value="([^"]+)"/', $page['body'], $m);
        T::check(($m[1] ?? '') !== '', 'Formular „Authenticator einrichten“ mit CSRF-Token', pdExcerpt($page['body'], 'totp_start'));
        $start = pdHttp($base, '/member/security', $jar, ['action' => 'totp_start', 'csrf_token' => $m[1] ?? '', 'current_password' => PD_MEMBER_PASSWORD]);
        T::check(in_array($start['status'], [302, 303], true) && str_contains($start['location'], '/member/security'), 'totp_start: Weiterleitung zur Sicherheitsseite statt Fehlerseite (' . $start['status'] . ' ' . $start['location'] . ')', substr($start['body'], 0, 500));
        $after = pdHttp($base, '/member/security', $jar);
        T::check(str_contains($after['body'], 'Die Zwei-Faktor-Einrichtung mit Authenticator-App ist auf dieser Website gerade nicht möglich'), 'Sicherheitsseite zeigt die Meldung (member.security.totp_unavailable)', pdExcerpt($after['body'], 'alert'));
        T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE user_id = {$userId} AND meta_key IN ('mfa_pending_secret', 'mfa_secret')")->fetchColumn(), 'kein TOTP-Geheimnis gespeichert');

        $setup = pdHttp($base, '/mfa-setup', $jar);
        T::same(200, $setup['status'], '/mfa-setup: Seite statt Fehlerseite', substr($setup['body'], 0, 500));
        T::check(str_contains($setup['body'], htmlspecialchars(\CMS\Services\WeakEncryptionKeyException::MFA_USER_MESSAGE)), '/mfa-setup: Hinweis statt QR-Code', pdExcerpt($setup['body'], 'cms-mfa'));
        T::check(!str_contains($setup['body'], 'cms-mfa-secret') && !str_contains($setup['body'], 'name="totp_code"'), '/mfa-setup: kein Geheimnis, kein Formular');
    } finally {
        file_put_contents($config, $original);
        pdClearCache($site);
    }
});

T::run('Server-Log ohne PHP-Fehler', static function () use ($site): void {
    $log = (string) @file_get_contents($site . '/logs/server.log');
    preg_match_all('/PHP (Fatal error|Warning|Parse error|Deprecated).*$/m', $log, $matches);
    T::same([], array_values(array_unique($matches[0])), 'keine PHP-Fehler im Server-Log');
});

T::finish();

// ── Hilfsfunktionen ────────────────────────────────────────────────────────────────────────────────────────────────

function pdAdminPdo(): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

function pdSitePdo(string $dbName): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

/** Testinstallation: Code per symbolischer Verknüpfung, eigene cache/, logs/, uploads/, config/, private/ (nicht darin bearbeiten). */
function pdBuildSite(string $site): void
{
    $source = dirname(__DIR__, 2) . '/CMS';
    mkdir($site, 0755, true);
    foreach (scandir($source) ?: [] as $entry) {
        if (in_array($entry, ['.', '..', 'cache', 'logs', 'uploads', 'config', 'backups', 'private', 'index.php', 'config.php', 'cli.php', 'install.lock'], true)) {
            continue;
        }
        symlink($source . '/' . $entry, $site . '/' . $entry);
    }
    foreach (['index.php', 'config.php', 'cli.php'] as $file) {
        copy($source . '/' . $file, $site . '/' . $file);
    }
    foreach (['cache', 'logs', 'uploads', 'config', 'backups', 'private'] as $dir) {
        mkdir($site . '/' . $dir, 0755, true);
    }
}

function pdInstall(string $site, string $dbName, string $base): never
{
    define('CMS_INSTALLER_RUNNING', true);
    require $site . '/install/InstallerService.php';
    $installer = new \CMS\Install\InstallerService($site);
    $db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
    $siteData = ['site_name' => 'Datenschutz-Test', 'site_url' => $base, 'admin_email' => 'admin@example.test'];
    $ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + $siteData);
    $pdo = pdSitePdo($dbName);
    $installer->createDatabaseTables($pdo, 'cms_');
    $ok = $ok === true && $installer->createAdminUser($pdo, 'admin', 'admin@example.test', PD_ADMIN_PASSWORD, 'cms_') === true;
    $ok = $ok && $installer->createDefaultSettings($pdo, $siteData['site_name'], $siteData['admin_email'], 'cms_', $installer->getDefaultInstallableCoreModuleStates(), 'classic');
    $installer->initializeLandingPageData($pdo, 'cms_');
    $installer->clearSchemaManagerFlagFile();
    $installer->writeInstallerLockFile(['site_url' => $base]);
    exit($ok ? 0 : 1);
}

/** Konfiguration mit Platzhaltern in AUTH_KEY/SECURE_AUTH_KEY und ohne CMS_ENCRYPTION_KEY (wie worker.php `weak`, PRIV-06). */
function pdWeakConfig(string $config): string
{
    $config = (string) preg_replace("/define\\('(AUTH_KEY|SECURE_AUTH_KEY)',\\s*'[^']*'\\);/", "define('$1', 'REPLACE_VIA_INSTALLER');", $config);

    return (string) preg_replace("/^.*CMS_ENCRYPTION_KEY'.*$/m", '', $config);
}

function pdSetOption(\PDO $pdo, string $name, string $value): void
{
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)')->execute([$name, $value]);
}

function pdOption(\PDO $pdo, string $name): ?string
{
    $statement = $pdo->prepare('SELECT option_value FROM cms_settings WHERE option_name = ?');
    $statement->execute([$name]);
    $value = $statement->fetchColumn();

    return $value === false ? null : (string) $value;
}

/** Zwischenspeicher der Installation leeren (Optionen, Seiten), nachdem der Test direkt in die Datenbank geschrieben hat. */
function pdClearCache(string $site): void
{
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($site . '/cache', \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        if ($entry->isFile() && !str_starts_with($entry->getFilename(), 'platform_ok_') && !str_starts_with($entry->getFilename(), '.')) {
            @unlink($entry->getPathname());
        }
    }
    if (function_exists('apcu_clear_cache')) {
        @apcu_clear_cache();
    }
}

function pdCreateMember(\PDO $pdo, string $username, string $email): int
{
    $pdo->prepare("INSERT INTO cms_users (username, email, password, display_name, role, status, password_changed_at) VALUES (?, ?, ?, ?, 'member', 'active', UTC_TIMESTAMP())")
        ->execute([$username, $email, password_hash(PD_MEMBER_PASSWORD, PASSWORD_BCRYPT), ucfirst($username)]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES (?, 'email_verified_at', ?)")->execute([$id, date('Y-m-d H:i:s')]);

    return $id;
}

/** Personendaten in allen Bereichen, die beim Löschen verschwinden müssen (PRIV-02, PRIV-05). */
function pdSeedPersonalData(\PDO $pdo, string $site, int $userId, string $email, string $username): void
{
    $pdo->prepare("INSERT INTO cms_form_submissions (form_id, user_id, sender_name, sender_email, subject, data_json) VALUES (1, NULL, 'Gast', ?, 'Anfrage', '{}')")->execute([$email]);
    $pdo->prepare("INSERT INTO cms_newsletter_subscribers (email, status, source, user_id, confirmed_at) VALUES (?, 'confirmed', 'form', NULL, NOW())")->execute([$email]);
    $pdo->prepare("INSERT INTO cms_feeds_subscriptions (user_id, source_ids) VALUES (?, '[]')")->execute([$userId]);
    $pdo->prepare("INSERT INTO cms_feeds_digests (name, email, category_ids) VALUES ('Digest', ?, '[]')")->execute([$email]);
    $pdo->prepare("INSERT INTO cms_page_views (page_slug, page_title, user_id, session_id) VALUES ('privacy-test', 'Test', ?, 'vk1:00'), ('privacy-test', 'Test', ?, 'vk1:01')")->execute([$userId, $userId]);
    $pdo->prepare("INSERT INTO cms_theme_customizations (theme_slug, setting_category, setting_key, setting_value, user_id) VALUES ('cms-default', 'farben', 'akzent', '#f00', ?)")->execute([$userId]);
    $pdo->prepare('INSERT INTO cms_password_resets (email, token, expires_at) VALUES (?, ?, NOW() + INTERVAL 1 HOUR)')->execute([strtoupper($email), str_repeat('c', 64)]);
    $pdo->prepare("INSERT INTO cms_login_attempts (username, ip_address, action) VALUES (?, '203.0.113.9', 'login'), (?, '203.0.113.9', 'login')")->execute([$username, $email]);
    // Kontobezogene Sperrschlüssel aus Auth/AuthManager (Konto-ID, MFA, Anmeldename).
    $pdo->prepare("INSERT INTO cms_login_attempts (username, ip_address, action) VALUES (?, '203.0.113.9', 'login_account'), (?, '203.0.113.9', 'mfa_verify'), (?, '203.0.113.9', 'login_account')")
        ->execute(['uid:' . $userId, 'user:' . $userId, 'login:' . mb_strtolower($username)]);
    pdWorker($site, 'normal', 'feature-usage-table');
    $pdo->prepare("INSERT INTO cms_feature_usage (feature_key, feature_label, feature_area, route_path, user_id, session_id, usage_date) VALUES ('member.profile', 'Profil', 'member', '/member/profile', ?, 'vk1:00', CURDATE())")->execute([$userId]);
    // 4.5.1: Notiz, Erwähnung, Durchlauf mit Entscheidung und geplantes Paket
    $pdo->prepare("INSERT INTO cms_content_notes (content_type, content_id, body, author_id, assignee_id, resolved_by, created_at, updated_at) VALUES ('page', 1, 'Privacy-Test', ?, ?, ?, NOW(), NOW())")->execute([$userId, $userId, $userId]);
    $pdo->prepare('INSERT INTO cms_content_note_mentions (note_id, user_id) VALUES (?, ?)')->execute([$pdo->lastInsertId(), $userId]);
    $pdo->prepare("INSERT INTO cms_content_approval_runs (content_type, content_id, stages_json, editors_json, stage_since, author_id, submitted_by, submitted_at) VALUES ('page', 1, '[]', ?, NOW(), ?, ?, NOW())")
        ->execute(['[1,' . $userId . ']', $userId, $userId]);
    $pdo->prepare("INSERT INTO cms_content_approvals (run_id, position, user_id, approval_key, decision, created_at) VALUES (?, 1, ?, ?, 'approved', NOW())")->execute([$pdo->lastInsertId(), $userId, $userId]);
    $pdo->prepare("INSERT INTO cms_content_releases (title, status, scheduled_at, scheduled_by, created_by, created_at, updated_at) VALUES (?, 'scheduled', NOW() + INTERVAL 2 DAY, ?, ?, NOW(), NOW())")->execute(['Privacy-Paket ' . $userId, $userId, $userId]);
    foreach (['member/user-' . $userId => 'foto.jpg', 'editorjs/user-' . $userId => 'bild.png', 'member/user-' . ($userId + 1000) => 'fremd.jpg'] as $dir => $file) {
        @mkdir($site . '/uploads/' . $dir, 0755, true);
        file_put_contents($site . '/uploads/' . $dir . '/' . $file, 'x');
    }
    $pdo->prepare("INSERT INTO cms_media (filename, filepath, filetype, filesize, uploaded_by) VALUES ('foto.jpg', ?, 'image/jpeg', 1, ?), ('bild.png', ?, 'image/png', 1, ?)")
        ->execute(['member/user-' . $userId . '/foto.jpg', $userId, 'editorjs/user-' . $userId . '/bild.png', $userId]);
}

/** @return array<string, int> */
function pdCounts(\PDO $pdo, int $userId, string $email, string $username): array
{
    $count = static function (string $sql, array $params) use ($pdo): int {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    };

    return [
        'form_submissions' => $count('SELECT COUNT(*) FROM cms_form_submissions WHERE sender_email = ? OR user_id = ?', [$email, $userId]),
        'newsletter_subscribers' => $count('SELECT COUNT(*) FROM cms_newsletter_subscribers WHERE email = ?', [$email]),
        'feeds_subscriptions' => $count('SELECT COUNT(*) FROM cms_feeds_subscriptions WHERE user_id = ?', [$userId]),
        'feeds_digests' => $count('SELECT COUNT(*) FROM cms_feeds_digests WHERE email = ?', [$email]),
        'media' => $count("SELECT COUNT(*) FROM cms_media WHERE filepath LIKE ? OR filepath LIKE ?", ['member/user-' . $userId . '/%', 'editorjs/user-' . $userId . '/%']),
        'theme_customizations' => $count('SELECT COUNT(*) FROM cms_theme_customizations WHERE user_id = ?', [$userId]),
        'password_resets' => $count('SELECT COUNT(*) FROM cms_password_resets WHERE LOWER(email) = ?', [$email]),
        'login_attempts' => $count('SELECT COUNT(*) FROM cms_login_attempts WHERE username IN (?, ?)', [$username, $email]),
        'login_attempts_account_keys' => $count('SELECT COUNT(*) FROM cms_login_attempts WHERE username IN (?, ?, ?)', ['uid:' . $userId, 'user:' . $userId, 'login:' . mb_strtolower($username)]),
        'feature_usage_user' => $count('SELECT COUNT(*) FROM cms_feature_usage WHERE user_id = ?', [$userId]),
        'page_views_user' => $count('SELECT COUNT(*) FROM cms_page_views WHERE user_id = ?', [$userId]),
        'content_notes_user' => $count('SELECT COUNT(*) FROM cms_content_notes WHERE author_id = ? OR assignee_id = ? OR resolved_by = ?', [$userId, $userId, $userId]),
        'content_note_mentions' => $count('SELECT COUNT(*) FROM cms_content_note_mentions WHERE user_id = ?', [$userId]),
        'content_approval_runs_user' => $count('SELECT COUNT(*) FROM cms_content_approval_runs WHERE author_id = ? OR submitted_by = ? OR FIND_IN_SET(?, TRIM(TRAILING \']\' FROM TRIM(LEADING \'[\' FROM editors_json)))', [$userId, $userId, $userId]),
        'content_approvals_user' => $count('SELECT COUNT(*) FROM cms_content_approvals WHERE user_id = ? OR approval_key = ?', [$userId, $userId]),
        'content_releases_user' => $count('SELECT COUNT(*) FROM cms_content_releases WHERE scheduled_by = ? OR created_by = ?', [$userId, $userId]),
    ];
}

/** @return array{code: int, out: string, err: string} */
function pdProcess(array $command): array
{
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['code' => proc_close($process), 'out' => $out, 'err' => $err];
}

/** @return array<string, mixed> */
function pdWorker(string $site, string $mode, string $action, array $args = []): array
{
    $result = pdProcess([PHP_BINARY, '-d', 'opcache.jit=disable', __DIR__ . '/worker.php', $site, $mode, $action, (string) json_encode($args)]);
    $lines = array_values(array_filter(explode("\n", trim($result['out'])), static fn (string $line): bool => $line !== ''));
    $decoded = json_decode((string) end($lines), true);
    $decoded = is_array($decoded) ? $decoded : [];
    $decoded['_raw'] = 'Exit ' . $result['code'] . ': ' . substr($result['out'] . $result['err'], -3000);
    if (T::$verbose) {
        echo '    worker ' . $mode . ' ' . $action . ' → ' . $result['code'] . PHP_EOL;
    }

    return $decoded;
}

function pdFreePort(): int
{
    require_once __DIR__ . '/../lib/TestPort.php';

    return \TestPort::take();
}

/** @return resource */
function pdServer(string $site, int $port)
{
    $env = array_merge(getenv(), ['CMS_PRIVACY_TEST_SITE' => $site, 'PHP_CLI_SERVER_WORKERS' => '2']);
    $process = proc_open([PHP_BINARY, '-d', 'opcache.jit=disable', '-S', '127.0.0.1:' . $port, '-t', $site, __DIR__ . '/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $site . '/logs/server.log', 'a'], 2 => ['file', $site . '/logs/server.log', 'a']], $pipes, $site, $env);
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(50000);
    }

    return $process;
}

function pdJar(): string
{
    static $jars = null;
    if ($jars === null) {
        $jars = [];
        register_shutdown_function(static function () use (&$jars): void {
            foreach ($jars as $jar) {
                @unlink($jar);
            }
        });
    }
    $jar = (string) tempnam(sys_get_temp_dir(), 'cms-privacy-jar');
    $jars[] = $jar;

    return $jar;
}

/** @return array<string, string> Name => Wert der Cookies in der Cookie-Datei */
function pdJarCookies(string $jar): array
{
    $cookies = [];
    foreach (file($jar) ?: [] as $line) {
        $line = rtrim($line, "\r\n");
        if (str_starts_with($line, '#HttpOnly_')) {
            $line = substr($line, strlen('#HttpOnly_'));
        } elseif ($line === '' || $line[0] === '#') {
            continue;
        }
        $parts = explode("\t", $line);
        if (count($parts) >= 7) {
            $cookies[$parts[5]] = $parts[6];
        }
    }

    return $cookies;
}

/** @return array{status: int, location: string, body: string} */
function pdHttp(string $base, string $path, string $jar, array $post = [], string $extraCookie = ''): array
{
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) privacy-data'],
        CURLOPT_TIMEOUT => 60,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_COOKIEJAR => $jar,
    ]);
    if ($extraCookie !== '') {
        curl_setopt($ch, CURLOPT_COOKIE, $extraCookie);
    }
    if ($post !== []) {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    }
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $location = (string) (curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '');
    unset($ch);

    return ['status' => $status, 'location' => $location, 'body' => $body];
}

/** @return array{status: int, location: string, body: string} */
function pdLogin(string $base, string $jar, string $user, string $password): array
{
    $form = pdHttp($base, '/cms-login', $jar);
    preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m);

    return pdHttp($base, '/cms-login', $jar, ['csrf_token' => $m[1] ?? '', 'redirect' => '/member', 'username' => $user, 'password' => $password]);
}

function pdExcerpt(string $body, string $needle): string
{
    $pos = strpos($body, $needle);

    return $pos === false ? '(nicht gefunden: ' . $needle . ')' : substr($body, max(0, $pos - 300), 900);
}
