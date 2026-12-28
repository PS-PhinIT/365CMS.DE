<?php
/**
 * Audit 4.3.6 UPD-03: Neu geschriebene config/app.php behält eigene Konstanten (Installer: Update/Neuinstallation,
 * Einstellungsmodul: Ersatzvorlage). Ohne Datenbank; die geschriebene Datei wird in einem eigenen Prozess geladen.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

/** Eigene Zeilen, die die Vorlagen nicht kennen (bis 4.3.5 gingen sie beim Neuschreiben verloren). */
function upd03CustomLines(): string
{
    return "\n// Von Hand ergänzt\n"
        . "define('CMS_UPDATE_SIGNATURE_MODE', 'enforce');\n"
        . "define('CMS_UPDATE_TRUST_ANCHORS', 'release-2027:ed25519:" . str_repeat('A', 43) . "=');\n"
        . "defined('CMS_LOCK_PATH') || define('CMS_LOCK_PATH', '/var/lock/365cms');\n"
        . "define('LDAP_TIMEOUT', 5);\n"
        . "define(\"CMS_CUSTOM_LIST\", ['a', 'b; c', \"d)\"]);\n"
        . "define('CMS_CUSTOM_EXPR', SITE_URL . '/extern');\n";
}

/**
 * Lädt config/app.php unter `$root` in einem eigenen Prozess und liefert die Konstanten und den Signaturmodus.
 *
 * @return array<string, mixed>
 */
function upd03Load(string $root, array $extra = []): array
{
    $script = $root . '/load-config.php';
    file_put_contents($script, '<?php
define("ABSPATH", ' . var_export($root . '/', true) . ');
spl_autoload_register(static function (string $class): void {
    $file = ' . var_export(dirname(__DIR__, 2) . '/CMS/core/', true) . ' . str_replace("\\\\", "/", substr($class, 4)) . ".php";
    if (str_starts_with($class, "CMS\\\\") && is_file($file)) { require $file; }
});
require ABSPATH . "config/app.php";
$out = [];
foreach (array_merge(["CMS_UPDATE_SIGNATURE_MODE", "CMS_UPDATE_TRUST_ANCHORS", "CMS_LOCK_PATH", "LDAP_TIMEOUT", "CMS_CUSTOM_LIST", "CMS_CUSTOM_EXPR", "SITE_NAME", "SITE_URL"], ' . var_export($extra, true) . ') as $c) {
    $out[$c] = defined($c) ? constant($c) : null;
}
$out["mode"] = \CMS\Services\Security\UpdateSignatureVerifier::fromEnvironment()->mode();
echo json_encode($out);
');
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');

    return json_decode((string) $output, true) ?? ['raw' => (string) $output];
}

/** Eingaben für InstallerService::createConfigFile(). */
function upd03InstallerData(): array
{
    $data = array_fill_keys([
        'admin_email', 'auth_key', 'cms_backup_path', 'cms_encryption_key', 'cms_encryption_keys_previous', 'cms_hsts_mode',
        'cms_https_redirect_strategy', 'cms_private_path', 'db_charset', 'db_host', 'db_name', 'db_pass', 'db_prefix', 'db_user',
        'default_theme', 'jwt_issuer', 'jwt_secret', 'ldap_base_dn', 'ldap_default_role', 'ldap_filter', 'ldap_host',
        'ldap_password', 'ldap_username', 'nonce_key', 'secure_auth_key', 'site_name', 'smtp_encryption', 'smtp_from_email',
        'smtp_from_name', 'smtp_host', 'smtp_pass', 'smtp_user',
    ], 'x');
    $data = ['created_at' => '2026-12-27 10:00:00', 'debug_mode' => 'false', 'site_url' => 'https://alt.example.test', 'admin_email' => 'a@example.test',
        'cms_hsts_max_age' => 300, 'jwt_ttl' => 3600, 'login_timeout' => 900, 'max_login_attempts' => 5, 'smtp_port' => 587, 'ldap_port' => 389,
        'ldap_use_ssl' => false, 'ldap_use_tls' => true, 'db_prefix' => 'cms_', 'site_name' => 'Alt', 'cms_hsts_mode' => 'off', 'cms_https_redirect_strategy' => 'auto'] + $data;

    return $data;
}

function upd03Cleanup(string $dir): void
{
    if (is_link($dir . '/core')) {
        unlink($dir . '/core');
    }
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

T::run('Audit 4.3.6 UPD-03: Zusammenführen eigener Konstanten (ConfigCustomConstants)', static function (): void {
    $old = "<?php\ndefine('DB_HOST', 'localhost');\n" . upd03CustomLines() . "define('VAR_BASED', \$x . 'y');\n";
    $defines = \CMS\ConfigCustomConstants::defines($old);
    T::same("['a', 'b; c', \"d)\"]", $defines['CMS_CUSTOM_LIST'] ?? null, 'Wert-Ausdruck mit Klammern, Komma und Semikolon in Strings vollständig');
    T::same("SITE_URL . '/extern'", $defines['CMS_CUSTOM_EXPR'] ?? null, 'Ausdruck mit Konstante bleibt Ausdruck');
    $merged = \CMS\ConfigCustomConstants::merge($old, "<?php\ndefine('DB_HOST', 'db');\n");
    T::check(str_starts_with($merged['error'], 'Fehler: Eigene Konstante(n) VAR_BASED verwenden Variablen'), 'Wert mit Variable: Abbruch statt stillem Verlust', $merged['error']);
    $merged = \CMS\ConfigCustomConstants::merge("<?php\ndefine('DB_HOST', 'localhost');\n" . upd03CustomLines(), "<?php\ndefine('DB_HOST', 'db');\n");
    T::same('', $merged['error'], 'ohne Variablen: kein Fehler');
    T::same(['CMS_UPDATE_SIGNATURE_MODE', 'CMS_UPDATE_TRUST_ANCHORS', 'CMS_LOCK_PATH', 'LDAP_TIMEOUT', 'CMS_CUSTOM_LIST', 'CMS_CUSTOM_EXPR'], $merged['carried'], 'übernommen: alle Namen, die die neue Datei nicht kennt');
    T::check(!str_contains($merged['content'], "'localhost'"), 'Werte der Vorlage gewinnen (DB_HOST aus der neuen Datei)');
    T::check(str_contains($merged['content'], \CMS\ConfigCustomConstants::BLOCK_START) && str_contains($merged['content'], "defined('CMS_UPDATE_SIGNATURE_MODE') || define('CMS_UPDATE_SIGNATURE_MODE', 'enforce');"), 'markierter Block „Eigene Konstanten“');
    T::same([], \CMS\ConfigCustomConstants::missing("<?php\ndefine('DB_HOST', 'localhost');\n" . upd03CustomLines(), $merged['content']), 'Gegenprobe: keine Konstante fehlt');
    // Verifier 4.3.6 (UPD-03): Gegenprobe und merge() werten `const` der neuen Datei gleich – sonst meldete missing() eine
    // Konstante als verloren, die merge() zu Recht nicht übernimmt, und das Neuschreiben bräche grundlos ab.
    $constTemplate = "<?php\nconst DB_HOST = 'db';\n";
    T::same('', \CMS\ConfigCustomConstants::merge("<?php\ndefine('DB_HOST', 'localhost');\n", $constTemplate)['error'], 'merge(): Konstante der Vorlage per const gilt als vorhanden');
    T::same([], \CMS\ConfigCustomConstants::missing("<?php\ndefine('DB_HOST', 'localhost');\n", $constTemplate), 'Gegenprobe: Konstante der neuen Datei per const gilt als vorhanden');
    T::same(['LDAP_TIMEOUT'], \CMS\ConfigCustomConstants::missing("<?php\ndefine('DB_HOST', 'localhost');\ndefine('LDAP_TIMEOUT', 5);\n", $constTemplate), 'Gegenprobe: fehlende Konstante weiter gemeldet');
    // Wiederholtes Schreiben: der Block wird nicht verdoppelt.
    $again = \CMS\ConfigCustomConstants::merge($merged['content'], "<?php\ndefine('DB_HOST', 'db');\n");
    T::same(1, substr_count($again['content'], \CMS\ConfigCustomConstants::BLOCK_START), 'zweites Neuschreiben: ein Block');
    T::same($merged['content'], $again['content'], 'zweites Neuschreiben: gleicher Inhalt');
});

T::run('Audit 4.3.6 UPD-03 (Nachprüfung): bedingte, mehrfache und const-Konstanten brechen ab statt ohne Bedingung übernommen zu werden', static function (): void {
    $new = "<?php\ndefine('DB_HOST', 'db');\n";
    $refused = [
        'if/else' => ["if (getenv('CMS_ENV') === 'staging') {\n    define('CMS_UPDATE_SIGNATURE_MODE', 'off');\n} else {\n    define('CMS_UPDATE_SIGNATURE_MODE', 'enforce');\n}\n", 'CMS_UPDATE_SIGNATURE_MODE'],
        'Ternär' => ["getenv('X') ? define('A_ONE', 1) : define('A_ONE', 2);\n", 'A_ONE'],
        'if ohne Klammern' => ["if (getenv('X')) define('C_IF', 1);\n", 'C_IF'],
        'alternative Syntax' => ["if (getenv('X')):\n    define('C_ALT', 1);\nendif;\n", 'C_ALT'],
        'Funktionsrumpf' => ["function cmsLocal(): void { define('C_FN', 1); }\n", 'C_FN'],
        'Schutz mit fremdem Namen' => ["defined('ANDERS') || define('C_GUARD', 1);\n", 'C_GUARD'],
        'if (!defined) mit else' => ["if (!defined('C_ELSE')) { define('C_ELSE', 1); } else { error_log('x'); }\n", 'C_ELSE'],
        'zweimal definiert' => ["define('C_TWICE', 'a');\ndefine('C_TWICE', 'b');\n", 'C_TWICE'],
        'Kette mit &&' => ["define('C_AND1', 1) && define('C_AND2', 2);\n", 'C_AND1, C_AND2'],
        'const' => ["const MY_CONST = 'x', MY_OTHER = 2;\n", 'MY_CONST, MY_OTHER'],
    ];
    foreach ($refused as $label => [$body, $names]) {
        $merged = \CMS\ConfigCustomConstants::merge("<?php\ndefine('DB_HOST', 'localhost');\n" . $body, $new);
        T::check(str_starts_with($merged['error'], 'Fehler: Eigene Konstante(n) ' . $names), $label . ': Abbruch mit Namen', $merged['error']);
        T::same($new, $merged['content'], $label . ': nichts angehängt');
    }
    $accepted = [
        "defined('G_OR') || define('G_OR', 1);\n" => 'G_OR',
        "!defined('G_AND') && define('G_AND', 1);\n" => 'G_AND',
        "if (!defined('G_IF')) {\n    define('G_IF', 1);\n}\n" => 'G_IF',
        "if (!defined('G_IF2')) define('G_IF2', 1);\n" => 'G_IF2',
        "\\define('G_FQ', 1);\n" => 'G_FQ',
        "define('G_FN', (function (): int { return 5; })());\n" => 'G_FN',
    ];
    foreach ($accepted as $body => $name) {
        $merged = \CMS\ConfigCustomConstants::merge("<?php\ndefine('DB_HOST', 'localhost');\n" . $body, $new);
        T::same(['', [$name]], [$merged['error'], $merged['carried']], 'Schutzform übernommen: ' . trim($body));
    }
    // Was die Vorlage selbst definiert, zählt nicht: ABSPATH im if (!defined) der Vorlage, DB_HOST zweimal in der alten Datei.
    $merged = \CMS\ConfigCustomConstants::merge("<?php\nif (!defined('ABSPATH')) { define('ABSPATH', '/x/'); }\ndefine('DB_HOST', 'a');\ndefine('DB_HOST', 'b');\nconst DB_HOST2 = 1;\n", "<?php\nif (!defined('ABSPATH')) { define('ABSPATH', '/y/'); }\ndefine('DB_HOST', 'db');\nconst DB_HOST2 = 2;\n");
    T::same('', $merged['error'], 'Namen der Vorlage: kein Abbruch');
});

/** Ob `$content` sich als PHP parsen lässt (unabhängig vom geprüften Code). */
function upd03Parses(string $content): bool
{
    try {
        token_get_all($content, TOKEN_PARSE);
    } catch (\ParseError) {
        return false;
    }

    return true;
}

/** Eigene Konstanten mit Kommentar im Wert (Zeilenkommentar vor `);`, Hash, Doku- und Blockkommentar). */
function upd03CommentLines(): string
{
    return "define('MY_FLAG', true // Schalter\n);\n"
        . "define('MY_COUNT', 5 # Anzahl\n);\n"
        . "define('MY_DOC', /** Doku */ 'x' /* Ende */);\n"
        . "define('MY_SUM', 1 /* a */ + 2 // b\n);\n";
}

T::run('Abschlussprüfung 4.3.6 N1: Kommentare im define()-Wert ergeben keine kaputte config/app.php', static function (): void {
    $old = "<?php\ndefine('DB_HOST', 'localhost');\n" . upd03CommentLines();
    T::check(upd03Parses($old), 'Ausgangsdatei ist gültiges PHP');
    $defines = \CMS\ConfigCustomConstants::defines($old);
    T::same('true', $defines['MY_FLAG'] ?? null, 'Zeilenkommentar gehört nicht zum Wert');
    T::same('5', $defines['MY_COUNT'] ?? null, 'Hash-Kommentar gehört nicht zum Wert');
    T::same("'x'", $defines['MY_DOC'] ?? null, 'Doku- und Blockkommentar gehören nicht zum Wert');
    $merged = \CMS\ConfigCustomConstants::merge($old, "<?php\ndefine('DB_HOST', 'db');\n");
    T::same(['', ['MY_FLAG', 'MY_COUNT', 'MY_DOC', 'MY_SUM']], [$merged['error'], $merged['carried']], 'alle vier übernommen');
    T::check(upd03Parses($merged['content']), 'zusammengeführte Datei ist gültiges PHP', $merged['content']);
    T::check(!str_contains($merged['content'], 'Schalter') && !str_contains($merged['content'], 'Anzahl'), 'Kommentare nicht übernommen');
    T::check(str_contains($merged['content'], "defined('MY_FLAG') || define('MY_FLAG', true);"), 'Zeile für MY_FLAG', $merged['content']);
    // Ausgeführt: Werte wie in der alten Datei.
    $file = sys_get_temp_dir() . '/cms-n1-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '.php';
    file_put_contents($file, $merged['content'] . "echo json_encode([MY_FLAG, MY_COUNT, MY_DOC, MY_SUM]);\n");
    try {
        T::same('[true,5,"x",3]', trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1')), 'Werte nach dem Laden');
    } finally {
        @unlink($file);
    }
    // Zweites Neuschreiben bleibt stabil.
    $again = \CMS\ConfigCustomConstants::merge($merged['content'], "<?php\ndefine('DB_HOST', 'db');\n");
    T::same($merged['content'], $again['content'], 'zweites Neuschreiben: gleicher Inhalt');
    // Prüfung vor dem Schreiben: nicht parsbares PHP wird erkannt.
    T::same([true, false], [\CMS\ConfigCustomConstants::isParsable("<?php\ndefine('A', 1);\n"), \CMS\ConfigCustomConstants::isParsable("<?php\ndefined('A') || define('A', true // x);\n")], 'isParsable');
});

T::run('Audit 4.3.6 UPD-03: Installer (install.php → Update) behält eigene Konstanten, Signaturzwang bleibt', static function (): void {
    require_once ABSPATH . 'install/InstallerService.php';
    $dir = sys_get_temp_dir() . '/cms-upd03-inst-' . getmypid() . '-' . bin2hex(random_bytes(3));
    @mkdir($dir, 0777, true);
    symlink(ABSPATH . 'core', $dir . '/core'); // config/app.php bindet core/Version.php ein
    try {
        $data = upd03InstallerData();
        $service = new \CMS\Install\InstallerService($dir);
        T::same(true, $service->createConfigFile($data), 'Ausgangskonfiguration geschrieben');
        file_put_contents($dir . '/config/app.php', upd03CustomLines(), FILE_APPEND);
        $before = upd03Load($dir);
        T::same('enforce', $before['mode'] ?? null, 'vorher: Signaturzwang aktiv', T::export($before));

        $existing = $service->parseExistingConfig();
        T::check(is_array($existing), 'bestehende Konfiguration erkannt');
        T::same(true, $service->updateConfigFile((array) $existing, ['site_name' => 'Neu', 'site_url' => 'https://neu.example.test', 'admin_email' => 'n@example.test', 'debug_mode' => 'false']), 'Update schreibt config/app.php neu');
        $after = upd03Load($dir);
        T::same('Neu', $after['SITE_NAME'] ?? null, 'neuer Website-Name übernommen', T::export($after));
        T::same('enforce', $after['mode'] ?? null, 'Signaturzwang bleibt (CMS_UPDATE_SIGNATURE_MODE übernommen)');
        foreach (['CMS_UPDATE_TRUST_ANCHORS', 'CMS_LOCK_PATH', 'LDAP_TIMEOUT', 'CMS_CUSTOM_LIST'] as $constant) {
            T::same($before[$constant] ?? 'fehlt vorher', $after[$constant] ?? 'fehlt', $constant . ' bleibt erhalten');
        }
        T::same('https://neu.example.test/extern', $after['CMS_CUSTOM_EXPR'] ?? null, 'Ausdruck mit SITE_URL wird mit dem neuen Wert ausgewertet');

        // Eine Konstante mit Variable lässt sich nicht übernehmen: die Datei bleibt unverändert.
        $content = (string) file_get_contents($dir . '/config/app.php');
        file_put_contents($dir . '/config/app.php', $content . "\$base = '/srv';\ndefine('CMS_FROM_VAR', \$base . '/x');\n");
        $result = $service->updateConfigFile((array) $service->parseExistingConfig(), ['site_name' => 'Noch neuer']);
        T::check(is_string($result) && str_contains($result, 'CMS_FROM_VAR'), 'Konstante mit Variable: Abbruch mit Meldung', T::export($result));
        T::same('Neu', upd03Load($dir)['SITE_NAME'] ?? null, 'Datei nach dem Abbruch unverändert');

        // Nachprüfung: bedingt definierter Signaturmodus. Übernommen würde nur die erste Fassung ohne Bedingung ('off');
        // Produktion verlöre still den Signaturzwang. Abbruch, config/app.php bleibt byteweise gleich.
        $conditional = str_replace("define('CMS_UPDATE_SIGNATURE_MODE', 'enforce');\n", '', $content)
            . "if (getenv('CMS_ENV') === 'staging') {\n    define('CMS_UPDATE_SIGNATURE_MODE', 'off');\n} else {\n    define('CMS_UPDATE_SIGNATURE_MODE', 'enforce');\n}\n";
        file_put_contents($dir . '/config/app.php', $conditional);
        T::same('enforce', upd03Load($dir)['mode'] ?? null, 'bedingt: vorher Signaturzwang aktiv (CMS_ENV nicht staging)');
        $result = $service->updateConfigFile((array) $service->parseExistingConfig(), ['site_name' => 'Noch neuer']);
        T::check(is_string($result) && str_contains($result, 'CMS_UPDATE_SIGNATURE_MODE') && str_contains($result, 'Bedingung'), 'bedingter Signaturmodus: Abbruch mit Meldung', T::export($result));
        T::same($conditional, (string) file_get_contents($dir . '/config/app.php'), 'bedingter Signaturmodus: config/app.php unverändert');
        T::same('enforce', upd03Load($dir)['mode'] ?? null, 'bedingter Signaturmodus: Signaturzwang bleibt aktiv');
    } finally {
        upd03Cleanup($dir);
    }
});

T::run('Audit 4.3.6 UPD-03: Einstellungsmodul (Ersatzvorlage) behält eigene Konstanten', static function (): void {
    $dir = sys_get_temp_dir() . '/cms-upd03-set-' . getmypid() . '-' . bin2hex(random_bytes(3));
    @mkdir($dir . '/config', 0777, true);
    symlink(ABSPATH . 'core', $dir . '/core');
    try {
        // SITE_NAME über getenv(): das gezielte Ersetzen greift nicht, das Modul schreibt die Ersatzvorlage.
        file_put_contents($dir . '/config/app.php', "<?php\ndeclare(strict_types=1);\nif (!defined('ABSPATH')) {\n    define('ABSPATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);\n}\n"
            . "define('CMS_DEBUG', false);\ndefine('DB_HOST', 'localhost');\ndefine('DB_NAME', 'cms');\ndefine('DB_USER', 'cms');\ndefine('DB_PASS', 'geheim');\ndefine('DB_PREFIX', 'cms_');\n"
            . "define('SITE_NAME', getenv('CMS_SITE_NAME') ?: 'Alt');\ndefine('SITE_URL', 'https://alt.example.test');\ndefine('ADMIN_EMAIL', 'a@example.test');\n" . upd03CustomLines() . upd03CommentLines());
        $child = $dir . '/settings-child.php';
        file_put_contents($child, '<?php
declare(strict_types=1);
define("ABSPATH", ' . var_export($dir . '/', true) . ');
spl_autoload_register(static function (string $class): void {
    $file = ' . var_export(dirname(__DIR__, 2) . '/CMS/core/', true) . ' . str_replace("\\\\", "/", substr($class, 4)) . ".php";
    if (str_starts_with($class, "CMS\\\\") && is_file($file)) { require $file; }
});
require ' . var_export(dirname(__DIR__, 2) . '/CMS/admin/modules/settings/SettingsModule.php', true) . ';
$module = (new ReflectionClass(SettingsModule::class))->newInstanceWithoutConstructor();
$existing = ["db_host" => "localhost", "db_name" => "cms", "db_user" => "cms", "db_pass" => "geheim", "db_prefix" => "cms_", "auth_key" => "k1", "secure_auth_key" => "k2", "nonce_key" => "k3", "site_name" => "Alt", "site_url" => "https://alt.example.test", "admin_email" => "a@example.test"];
$result = (new ReflectionMethod($module, "updateConfigFile"))->invoke($module, $existing, ["site_name" => "Neu", "site_url" => "https://neu.example.test", "admin_email" => "n@example.test", "debug_mode" => "false"]);
echo json_encode($result);
');
        $result = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child) . ' 2>&1');
        T::same('true', trim((string) $result), 'Einstellungsmodul schreibt config/app.php (Ersatzvorlage)');
        $written = (string) file_get_contents($dir . '/config/app.php');
        T::check(!str_contains($written, "getenv('CMS_SITE_NAME')"), 'Ersatzvorlage verwendet (nicht gezielt ersetzt)');
        $after = upd03Load($dir, ['MY_FLAG', 'MY_SUM']);
        T::same('Neu', $after['SITE_NAME'] ?? null, 'neuer Website-Name', T::export($after));
        T::same('enforce', $after['mode'] ?? null, 'Signaturzwang bleibt');
        T::same([true, 3], [$after['MY_FLAG'] ?? null, $after['MY_SUM'] ?? null], 'Abschlussprüfung N1: define() mit Kommentar übernommen');
        T::same('/var/lock/365cms', $after['CMS_LOCK_PATH'] ?? null, 'CMS_LOCK_PATH bleibt');
        T::same(['a', 'b; c', 'd)'], $after['CMS_CUSTOM_LIST'] ?? null, 'Array-Konstante bleibt');
    } finally {
        upd03Cleanup($dir);
    }
});

T::run('Abschlussprüfung 4.3.6 N1: Installer übernimmt define() mit Kommentar lauffähig', static function (): void {
    require_once ABSPATH . 'install/InstallerService.php';
    $dir = sys_get_temp_dir() . '/cms-n1-inst-' . getmypid() . '-' . bin2hex(random_bytes(3));
    @mkdir($dir, 0777, true);
    symlink(ABSPATH . 'core', $dir . '/core');
    try {
        $service = new \CMS\Install\InstallerService($dir);
        T::same(true, $service->createConfigFile(upd03InstallerData()), 'Ausgangskonfiguration geschrieben');
        file_put_contents($dir . '/config/app.php', "\n" . upd03CommentLines(), FILE_APPEND);
        $before = upd03Load($dir, ['MY_FLAG', 'MY_COUNT']);
        T::same([true, 5], [$before['MY_FLAG'] ?? null, $before['MY_COUNT'] ?? null], 'vorher: Konstanten gesetzt', T::export($before));
        T::same(true, $service->updateConfigFile((array) $service->parseExistingConfig(), ['site_name' => 'Neu', 'site_url' => 'https://neu.example.test', 'admin_email' => 'n@example.test', 'debug_mode' => 'false']), 'Update schreibt config/app.php neu');
        T::check(upd03Parses((string) file_get_contents($dir . '/config/app.php')), 'geschriebene config/app.php ist gültiges PHP');
        $after = upd03Load($dir, ['MY_FLAG', 'MY_COUNT', 'MY_DOC', 'MY_SUM']);
        T::same(['Neu', true, 5, 'x', 3], [$after['SITE_NAME'] ?? null, $after['MY_FLAG'] ?? null, $after['MY_COUNT'] ?? null, $after['MY_DOC'] ?? null, $after['MY_SUM'] ?? null], 'Werte nach dem Update', T::export($after));
    } finally {
        upd03Cleanup($dir);
    }
});

T::run('Abschlussprüfung 4.3.6 N1: Installer schreibt keine config/app.php mit Parse-Fehler', static function (): void {
    $dir = sys_get_temp_dir() . '/cms-n1-guard-' . getmypid() . '-' . bin2hex(random_bytes(3));
    @mkdir($dir, 0777, true);
    symlink(ABSPATH . 'core', $dir . '/core');
    try {
        // Erst eine gültige Datei schreiben, dann im eigenen Prozess mit einem Zusammenführen, das kaputtes PHP liefert
        // (steht für jeden künftigen Fehler beim Zusammensetzen), erneut schreiben.
        $service = new \CMS\Install\InstallerService($dir);
        T::same(true, $service->createConfigFile(upd03InstallerData()), 'Ausgangskonfiguration geschrieben');
        $before = (string) file_get_contents($dir . '/config/app.php');
        $child = $dir . '/guard-child.php';
        // Übrige Methoden (Gegenprobe missing(), Meldungen) aus der echten Klasse unter anderem Namensraum.
        upd03RealCopy($dir);
        file_put_contents($child, '<?php
declare(strict_types=1);
namespace CMS {
    final class ConfigCustomConstants
    {
        public static function merge(string $old, string $new): array
        {
            return ["content" => $new . "defined(\'MY_FLAG\') || define(\'MY_FLAG\', true // Schalter);\n", "carried" => ["MY_FLAG"], "error" => ""];
        }

        public static function __callStatic(string $name, array $arguments): mixed
        {
            return \\Upd03Real\\ConfigCustomConstants::$name(...$arguments);
        }
    }
}
namespace {
    define("ABSPATH", ' . var_export(ABSPATH, true) . ');
    require ' . var_export($dir . '/real-ccc.php', true) . ';
    require ' . var_export(ABSPATH . 'install/InstallerService.php', true) . ';
    $service = new \CMS\Install\InstallerService(' . var_export($dir, true) . ');
    $data = json_decode(' . var_export(json_encode(upd03InstallerData()), true) . ', true);
    echo json_encode($service->createConfigFile($data));
}
');
        $result = json_decode(trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child) . ' 2>&1')), true);
        T::check(is_string($result) && str_contains($result, 'ungültiges PHP'), 'Abbruch mit Meldung', T::export($result));
        T::same($before, (string) file_get_contents($dir . '/config/app.php'), 'bisherige config/app.php unverändert');
    } finally {
        upd03Cleanup($dir);
    }
});

/** Echte ConfigCustomConstants unter dem Namensraum Upd03Real (`$dir/real-ccc.php`) für Kindprozesse mit Ersatzklasse. */
function upd03RealCopy(string $dir): void
{
    $real = (string) file_get_contents(ABSPATH . 'core/ConfigCustomConstants.php');
    file_put_contents($dir . '/real-ccc.php', str_replace("\nnamespace CMS;\n", "\nnamespace Upd03Real;\n", $real));
}

/**
 * Verifier 4.3.6 (UPD-03, 07.7): Kindprozess-Vorspann, der ConfigCustomConstants durch eine Fassung ersetzt, deren merge()
 * die Konstante CMS_LOCK_PATH fallen lässt (steht für jeden künftigen Fehler beim Zusammenführen) und ohne Fehlermeldung
 * zurückkehrt. Alle übrigen Methoden (missing(), lostMessage() …) kommen aus der echten Klasse unter anderem Namensraum.
 */
function upd03LossyMergeStub(string $dir): string
{
    upd03RealCopy($dir);

    return '
namespace CMS {
    final class ConfigCustomConstants
    {
        public static function merge(string $old, string $new): array
        {
            $merged = \Upd03Real\ConfigCustomConstants::merge($old, $new);
            $merged["content"] = (string) preg_replace("/^.*\'CMS_LOCK_PATH\'.*\n/m", "", $merged["content"]);

            return $merged;
        }

        public static function __callStatic(string $name, array $arguments): mixed
        {
            return \Upd03Real\ConfigCustomConstants::$name(...$arguments);
        }
    }
}
';
}

T::run('Verifier 4.3.6 UPD-03 (07.7): Gegenprobe missing() nach dem Zusammenführen – Installer und Einstellungsmodul schreiben nicht, wenn eine Konstante fehlt', static function (): void {
    require_once ABSPATH . 'install/InstallerService.php';
    $dir = sys_get_temp_dir() . '/cms-upd03-lost-' . getmypid() . '-' . bin2hex(random_bytes(3));
    @mkdir($dir, 0777, true);
    symlink(ABSPATH . 'core', $dir . '/core');
    try {
        $service = new \CMS\Install\InstallerService($dir);
        T::same(true, $service->createConfigFile(upd03InstallerData()), 'Ausgangskonfiguration geschrieben');
        file_put_contents($dir . '/config/app.php', upd03CustomLines(), FILE_APPEND);
        $before = (string) file_get_contents($dir . '/config/app.php');
        $stub = upd03LossyMergeStub($dir);

        // Installer (Neuschreiben über createConfigFile(), wie install.php bei Update und Neuinstallation).
        $child = $dir . '/lost-installer.php';
        file_put_contents($child, "<?php\ndeclare(strict_types=1);\n" . $stub . '
namespace {
    define("ABSPATH", ' . var_export(ABSPATH, true) . ');
    require ' . var_export($dir . '/real-ccc.php', true) . ';
    require ' . var_export(ABSPATH . 'install/InstallerService.php', true) . ';
    $service = new \CMS\Install\InstallerService(' . var_export($dir, true) . ');
    $data = json_decode(' . var_export(json_encode(upd03InstallerData()), true) . ', true);
    echo json_encode($service->createConfigFile($data));
}
');
        $output = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child) . ' 2>&1'));
        $result = json_decode($output, true);
        T::check(is_string($result) && str_contains($result, 'CMS_LOCK_PATH') && str_contains($result, 'verloren'), 'Installer: Abbruch mit Meldung, die die verlorene Konstante nennt', $output);
        T::same($before, (string) file_get_contents($dir . '/config/app.php'), 'Installer: config/app.php byteweise unverändert');

        // Einstellungsmodul (Ersatzvorlage): SITE_NAME über getenv(), damit das gezielte Ersetzen nicht greift.
        $settingsConfig = "<?php\ndeclare(strict_types=1);\nif (!defined('ABSPATH')) {\n    define('ABSPATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);\n}\n"
            . "define('CMS_DEBUG', false);\ndefine('DB_HOST', 'localhost');\ndefine('DB_NAME', 'cms');\ndefine('DB_USER', 'cms');\ndefine('DB_PASS', 'geheim');\ndefine('DB_PREFIX', 'cms_');\n"
            . "define('SITE_NAME', getenv('CMS_SITE_NAME') ?: 'Alt');\ndefine('SITE_URL', 'https://alt.example.test');\ndefine('ADMIN_EMAIL', 'a@example.test');\n" . upd03CustomLines();
        file_put_contents($dir . '/config/app.php', $settingsConfig);
        $child = $dir . '/lost-settings.php';
        file_put_contents($child, "<?php\ndeclare(strict_types=1);\n" . $stub . '
namespace {
    define("ABSPATH", ' . var_export($dir . '/', true) . ');
    require ' . var_export($dir . '/real-ccc.php', true) . ';
    spl_autoload_register(static function (string $class): void {
        $file = ' . var_export(dirname(__DIR__, 2) . '/CMS/core/', true) . ' . str_replace("\\\\", "/", substr($class, 4)) . ".php";
        if (str_starts_with($class, "CMS\\\\") && is_file($file)) { require $file; }
    });
    require ' . var_export(dirname(__DIR__, 2) . '/CMS/admin/modules/settings/SettingsModule.php', true) . ';
    $module = (new ReflectionClass(SettingsModule::class))->newInstanceWithoutConstructor();
    $existing = ["db_host" => "localhost", "db_name" => "cms", "db_user" => "cms", "db_pass" => "geheim", "db_prefix" => "cms_", "auth_key" => "k1", "secure_auth_key" => "k2", "nonce_key" => "k3", "site_name" => "Alt", "site_url" => "https://alt.example.test", "admin_email" => "a@example.test"];
    echo json_encode((new ReflectionMethod($module, "updateConfigFile"))->invoke($module, $existing, ["site_name" => "Neu", "site_url" => "https://neu.example.test", "admin_email" => "n@example.test", "debug_mode" => "false"]));
}
');
        $output = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child) . ' 2>&1'));
        $result = json_decode($output, true);
        T::check(is_string($result) && str_contains($result, 'CMS_LOCK_PATH') && str_contains($result, 'verloren'), 'Einstellungsmodul: Abbruch mit Meldung, die die verlorene Konstante nennt', $output);
        T::same($settingsConfig, (string) file_get_contents($dir . '/config/app.php'), 'Einstellungsmodul: config/app.php byteweise unverändert');
        T::same([], glob($dir . '/config/*.tmp*') ?: [], 'Einstellungsmodul: keine temporäre Datei zurückgelassen');
    } finally {
        upd03Cleanup($dir);
    }
});
