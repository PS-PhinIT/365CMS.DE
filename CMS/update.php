<?php
declare(strict_types=1);

/**
 * 365CMS Datenbank-Updater
 *
 * Web: Nur für angemeldete Administratoren mit manage_settings und CSRF-Schutz.
 * CLI: php update.php [--status|--dry-run] [--allow-root] (seit 4.3.0 Alias von `cli.php schema:status` bzw.
 * `schema:update`). Prüft wie diese die Update-Sperre (seit 4.3.2, Exit 75), seit 4.3.3 die root-Sperre (Exit 4,
 * `root_denied`/`root_unknown`) und beim Lauf die Vorprüfung `schema` (Exit 3, 75 bei laufendem Update). JSON auf STDOUT
 * wie in 4.2, Hinweise der Vorprüfung auf STDERR.
 *
 * @package 365CMS
 */

// Audit 4.3 OPS-10: Update-Sperre wie in cli.php und cron.php. Während eines Core-Updates oder des Datenbank-Imports
// einer Wiederherstellung kann die Installation unvollständig sein; schon das Öffnen der Datenbank kann das Schema
// anheben. Deshalb hier ohne config.php, core/, Autoloader und Datenbank. Exit 75 = später erneut versuchen.
(static function (): void {
    // 4.3.4 (Audit 4.2 AP-09.3 INFO-4): Tauschjournal eines abgebrochenen Core-Updates = Sperre ohne Ablauf, bis
    // `php CMS/update-recover.php` den halb getauschten Stand auflöst; ein Datenbank-Update darauf migrierte einen halben Core.
    $swapPending = is_file(__DIR__ . '/cache/.update-swap.json');
    // 4.4.6: Auch ein abgebrochener Datenbank-Import von backup:restore sperrt; ein Datenbank-Update auf dem halben Bestand
    // legte fehlende Tabellen leer an.
    $restorePending = !$swapPending && is_file(__DIR__ . '/cache/.restore-journal.json');
    $lockFile = __DIR__ . '/cache/.update.lock';
    $lockMtime = is_file($lockFile) ? (int) @filemtime($lockFile) : 0;
    if ($lockMtime <= 0 && !$swapPending && !$restorePending) {
        return;
    }
    $lockUntil = (int) trim((string) @file_get_contents($lockFile, false, null, 0, 32));
    $lockUntil = $lockUntil > 0 ? min($lockUntil, $lockMtime + 3600) : $lockMtime + 3600;
    if ($lockUntil <= time() && !$swapPending && !$restorePending) {
        return;
    }
    $message = $swapPending
        ? 'Update unterbrochen – Wiederherstellung erforderlich: php CMS/update-recover.php'
        : ($restorePending
            ? 'Eine Wiederherstellung läuft oder wurde abgebrochen; Stand mit: php CMS/cli.php status'
            : 'Ein Core-Update läuft, bitte später erneut versuchen.');
    if ($swapPending || $restorePending) {
        $lockUntil = time() + 120;
    }
    if (PHP_SAPI === 'cli') {
        // Dieselben Schlüssel wie bei belegter Sperre `schema`; before/after leer, weil die Datenbank nicht geöffnet wird.
        fwrite(STDOUT, (string) json_encode([
            'success' => false,
            'error_code' => $swapPending ? 'update_interrupted' : ($restorePending ? 'restore_pending' : 'update_in_progress'),
            'message' => $message,
            'before' => new stdClass(),
            'after' => new stdClass(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
        exit(75);
    }
    http_response_code(503);
    header('Retry-After: ' . max(5, min(120, $lockUntil - time())));
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex');
    header('Content-Type: text/plain; charset=UTF-8');
    echo $swapPending ? 'Update unterbrochen – Wiederherstellung erforderlich.'
        : ($restorePending ? 'Eine Sicherung wird wiederhergestellt, bitte später erneut versuchen.' : $message);
    exit;
})();

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
}

define('CMS_UPDATE_RUNNING', true);

require_once __DIR__ . '/config.php';
require_once CORE_PATH . 'autoload.php';

use CMS\Auth;
use CMS\Database;
use CMS\DatabaseUpdateRunner;
use CMS\Security;

if (PHP_SAPI === 'cli') {
    $arguments = array_values(array_slice($_SERVER['argv'] ?? [], 1));
    $statusOnly = in_array('--status', $arguments, true) || in_array('--dry-run', $arguments, true);
    // Audit 4.3 OPS-10 (4.3.3): root-Sperre wie cli.php, vor dem Öffnen der Datenbank. Muss davor bleiben: Das Öffnen
    // kann das Schema anheben, Logs anlegen und seit 4.3.3 (F7-2) cache/locks/schema.lock und Flag-Dateien schreiben,
    // die als root danach root gehörten. Gilt wie bei `schema:status` auch für --status/--dry-run. Exit 4.
    $denied = \CMS\Cli\Application::rootCheck(in_array('--allow-root', $arguments, true), 'php ' . (string) ($_SERVER['argv'][0] ?? 'update.php'));
    if ($denied !== null) {
        fwrite(STDOUT, (string) json_encode([
            'success' => false,
            'error_code' => $denied->code,
            'message' => $denied->message,
            'before' => new stdClass(),
            'after' => new stdClass(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
        exit($denied->exitCode());
    }
}

try {
    $runner = new DatabaseUpdateRunner(Database::instance());
} catch (\Throwable $e) {
    // 4.4.6: Datenbank nicht erreichbar. Meldung ohne den Text der Ausnahme (nennt Host und Benutzer), der steht im Protokoll.
    error_log('365CMS update.php: ' . $e::class);
    $message = 'Die Datenbank ist nicht erreichbar oder lehnt die Zugangsdaten ab (config/app.php prüfen).';
    if (PHP_SAPI === 'cli') {
        fwrite(STDOUT, (string) json_encode([
            'success' => false,
            'error_code' => 'bootstrap_failed',
            'message' => $message,
            'before' => new stdClass(),
            'after' => new stdClass(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
        exit(1);
    }
    http_response_code(503);
    header('Retry-After: 120');
    header('Cache-Control: no-store, private');
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Die Datenbank ist gerade nicht erreichbar.';
    exit;
}

if (PHP_SAPI === 'cli') {
    // 4.3.0: Alias von `cli.php schema:status` bzw. `schema:update`: Quelle `cli` in allen Audit-Einträgen und beim Lauf
    // derselbe Eintrag `cli.schema:update` (Metadatum `entry=update.php`). Ausgabe wie in 4.2; Exitcodes seit 4.3.3
    // zusätzlich 3 (Vorprüfung blockiert) und 4 (root).
    $started = hrtime(true);
    $previousContext = \CMS\Ops\OpsContext::activate(\CMS\Ops\OpsContext::forProcess('cli', $statusOnly ? 'schema:status' : 'schema:update'));
    try {
        // Audit 4.3 OPS-10 (4.3.3): Vorprüfung `schema` wie `cli.php schema:update`, nur beim Lauf (--status liest nur).
        $check = $statusOnly ? null : \CMS\Ops\RunResult::fromPreflight(\CMS\Ops\Preflight::run('schema'));
        foreach ($check?->warnings ?? [] as $warning) {
            // Hinweise auf STDERR: Das JSON auf STDOUT bleibt wie in 4.2.
            fwrite(STDERR, '365CMS: Hinweis: ' . \CMS\Cli\Output::clean($warning) . PHP_EOL);
        }
        if ($check !== null && !$check->succeeded()) {
            $result = ['success' => false, 'error_code' => $check->code, 'message' => $check->message, 'before' => new stdClass(), 'after' => new stdClass()];
            $audited = $check;
        } elseif ($statusOnly) {
            $result = ['success' => true, 'message' => 'Update-Status ermittelt.', 'before' => $runner->getStatus(), 'after' => $runner->getStatus()];
            $audited = null;
        } else {
            $result = $runner->run();
            $audited = \CMS\Cli\Commands\SchemaUpdateCommand::toRunResult($result);
        }
        if ($audited !== null) {
            \CMS\Cli\Application::recordAudit(
                'schema:update',
                new \CMS\Cli\Commands\SchemaUpdateCommand(),
                \CMS\Cli\Input::parse(['schema:update'], static fn (): array => []),
                $audited->withDuration((int) round((hrtime(true) - $started) / 1_000_000)),
                null,
                ['entry' => 'update.php']
            );
        }
    } finally {
        \CMS\Ops\OpsContext::restore($previousContext);
    }

    fwrite(STDOUT, (string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
    // 4.3.0: Exit 75 (EX_TEMPFAIL), wenn ein anderes Datenbank-Update die Sperre `schema` hält – wie `cron.php`.
    // 4.3.3: Vorprüfung blockiert → Exit 3, laufendes Core-Update → 75 (wie `cli.php schema:update`).
    exit($check !== null && !$check->succeeded() ? $check->exitCode() : (!empty($result['success']) ? 0 : (($result['error_code'] ?? '') === 'lock_active' ? 75 : 1)));
}

$security = Security::instance();
$security->init();
header('Cache-Control: no-store, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow');

$auth = Auth::instance();
// „Als Benutzer ansehen“ (4.5.4): Diese Datei läuft ohne Bootstrap und Router. Eine laufende Ansicht sperrt sie hier und protokolliert den Aufruf.
if (isset($_SESSION['view_as'])) {
    require_once ABSPATH . 'includes/functions.php';
    \CMS\Services\ViewAs\ViewAsService::handleRequest();
}
// SEC-410-08: Direkt ausgeliefert, also ohne Router – MFA-Zwang und Passwort-Ablauf hier selbst prüfen.
\CMS\Services\Security\MfaEnforcementService::enforceOnEntryPoint('/update.php');
if (!$auth->isAdmin() || !$auth->hasCapability('manage_settings')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Zugriff verweigert. Bitte als Administrator anmelden.';
    exit;
}

$flash = is_array($_SESSION['cms_database_update_flash'] ?? null)
    ? $_SESSION['cms_database_update_flash']
    : null;
unset($_SESSION['cms_database_update_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = trim((string) ($_POST['csrf_token'] ?? ''));
    if (!$security->verifyToken($csrfToken, 'database_update')) {
        $_SESSION['cms_database_update_flash'] = [
            'type' => 'error',
            'message' => 'Sicherheitsprüfung fehlgeschlagen. Bitte die Seite neu laden und erneut versuchen.',
        ];
    } else {
        $result = $runner->run();
        $_SESSION['cms_database_update_flash'] = [
            'type' => !empty($result['success']) ? 'success' : 'error',
            'message' => (string) ($result['message'] ?? 'Datenbank-Update konnte nicht abgeschlossen werden.'),
        ];
    }

    $currentPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/update.php'), PHP_URL_PATH) ?? '/update.php');
    header('Location: ' . ($currentPath !== '' ? $currentPath : '/update.php'), true, 303);
    exit;
}

$status = $runner->getStatus();
$csrfToken = $security->generateToken('database_update');
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$statusInstalledVersion = $status['installed_version'] !== '' ? $status['installed_version'] : 'Unbekannt';
$statusInstalledSchema = $status['installed_schema_version'] !== '' ? $status['installed_schema_version'] : 'Unbekannt';
$nonceAttr = $security->nonceAttr();
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>365CMS Datenbank-Update</title>
    <style <?php echo $nonceAttr; ?>>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 2rem; background: #0f172a; color: #0f172a; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; }
        main { width: min(100%, 760px); padding: clamp(1.5rem, 5vw, 3rem); border-radius: 18px; background: #fff; box-shadow: 0 24px 72px rgba(0, 0, 0, .35); }
        h1 { margin: 0 0 .5rem; font-size: clamp(1.6rem, 4vw, 2.2rem); }
        p { color: #475569; line-height: 1.6; }
        .warning { margin: 1.5rem 0; padding: 1rem; border-left: 4px solid #f59e0b; border-radius: 8px; background: #fffbeb; color: #78350f; }
        .status { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: .75rem; margin: 1.5rem 0; }
        .status div { padding: 1rem; border: 1px solid #e2e8f0; border-radius: 10px; background: #f8fafc; }
        .status span { display: block; color: #64748b; font-size: .76rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; }
        .status strong { display: block; margin-top: .3rem; font-size: 1rem; }
        .flash { margin: 1rem 0; padding: 1rem; border-radius: 8px; }
        .flash--success { background: #ecfdf5; color: #065f46; }
        .flash--error { background: #fef2f2; color: #991b1b; }
        form { margin-top: 1.5rem; }
        button { width: 100%; padding: .95rem 1.25rem; border: 0; border-radius: 9px; background: #0f766e; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
        button:hover { background: #115e59; }
        .back { display: inline-block; margin-top: 1.25rem; color: #0f766e; font-weight: 600; text-decoration: none; }
    </style>
</head>
<body>
<main>
    <h1>365CMS Datenbank-Update</h1>
    <p>Dieses Werkzeug führt ausschließlich die zentralen, idempotenten Schema-Migrationen aus. Inhalte, Benutzerkonten und Einstellungen werden nicht gelöscht.</p>

    <?php if (is_array($flash)): ?>
        <div class="flash flash--<?php echo $escape($flash['type'] ?? 'error'); ?>"><?php echo $escape($flash['message'] ?? ''); ?></div>
    <?php endif; ?>

    <?php if (!empty($status['downgrade_detected'])): ?>
        <div class="warning">Die Datenbank ist laut Installationsprotokoll neuer als dieser Core. Ein automatischer Downgrade ist gesperrt.</div>
    <?php endif; ?>

    <section class="status" aria-label="Update-Status">
        <div><span>Installierte CMS-Version</span><strong><?php echo $escape($statusInstalledVersion); ?></strong></div>
        <div><span>Zielversion</span><strong><?php echo $escape($status['target_version']); ?></strong></div>
        <div><span>Installiertes Schema</span><strong><?php echo $escape($statusInstalledSchema); ?></strong></div>
        <div><span>Zielschema</span><strong><?php echo $escape($status['target_schema_version']); ?></strong></div>
    </section>

    <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
        <button type="submit"<?php echo !empty($status['downgrade_detected']) ? ' disabled' : ''; ?>>Schema prüfen und Update ausführen</button>
    </form>
    <a class="back" href="/admin/updates">← Zurück zu Updates</a>
</main>
</body>
</html>
