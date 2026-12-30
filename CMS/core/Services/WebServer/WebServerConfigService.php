<?php
/**
 * Prüft und repariert die Webserver-Regeln dieser Installation (4.3.8, Website-Zustand → Webserver & .htaccess).
 *
 * - {@see overview()}: alle Ordner, die eine `.htaccess` brauchen, mit „vorhanden/fehlt“, Fehlern und fehlenden Sperren.
 * - {@see fix()}, {@see reset()}, {@see restore()}: schreiben nur berechnete oder gesicherte Inhalte, nie Eingaben aus dem
 *   Formular. Vor jeder Änderung entsteht eine Sicherung im privaten Speicher; danach ruft das CMS die Website auf und nimmt
 *   die Änderung zurück, wenn der Server mit einem Fehler antwortet, der vorher nicht da war.
 * - {@see liveCheck()}: legt kurz eine Testdatei in jeden Ordner und fragt sie über die öffentliche Adresse ab. Das gilt für
 *   jeden Webserver, auch wenn er keine `.htaccess` auswertet.
 *
 * @package CMSv2\Core\Services\WebServer
 */

declare(strict_types=1);

namespace CMS\Services\WebServer;

use CMS\AuditLogger;
use CMS\Http\Client;
use CMS\Ops\JobLock;
use CMS\Services\MediaService;
use CMS\Services\PrivateStorageService;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

final class WebServerConfigService
{
    public const SETTINGS_GROUP = 'webserver';
    public const BACKUP_AREA = 'htaccess-backups';
    public const BLOCK_NOTE = '# Ergänzt von 365CMS (Diagnose → Webserver & .htaccess)';

    private const BACKUPS_PER_FILE = 20;
    private const MAX_FILE_BYTES = 524288;
    private const SCAN_SECONDS = 2.0;
    private const SCAN_FOLDERS = 5000;
    private const PROBE_PREFIX = '365cms-probe-';

    private const DENY_CONTENT = "# Verweigert jeden direkten HTTP-Zugriff auf diesen Ordner (365CMS).\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order Deny,Allow\n    Deny from all\n</IfModule>\n";

    /**
     * Pfade, die der Webserver sperren muss: Name der Sperre => Beispiele.
     */
    private const PROTECTED_PATHS = [
        'Konfiguration und Werkzeuge im Hauptordner' => ['config.php', 'cli.php', 'update-recover.php', '.env', 'composer.json', 'README.md', 'Changelog.md'],
        'Versionsmanifest (update.json)' => ['update.json'],
        'Git- und Editor-Ordner' => ['.git/config', 'themes/beispiel/.svn/entries'],
        'Interne Ordner (config, core, logs, backups, cache, private)' => ['config/app.php', 'core/Version.php', 'logs/error.log', 'backups/sicherung.sql', 'cache/eintrag.php', 'private/datei.pdf'],
        'Arbeitsordner der Wiederherstellung' => ['.365cms_restore_1/a.php', '365cms_restore_1/a.php'],
        'Arbeitsordner laufender Updates' => ['plugins/365cms_upd_stage_1/a.php', 'themes/365cms_upd_backup_1/a.php'],
        'Sicherungen der .htaccess' => ['.htaccess.bak-4.3.6', 'uploads/.htpasswd'],
        'Gebündelte Bibliotheken' => ['vendor/autoload.php', 'assets/paket/datei.php', 'assets/paket/composer.json', 'assets/paket/.version'],
        'Sicherungskopien von Editoren (.bak, .old, ~)' => ['themes/beispiel/functions.php.bak', 'index.php~'],
        'Dateien des Installers' => ['install/InstallerService.php'],
        'Skripte im Upload-Ordner' => ['uploads/2026/shell.php', 'uploads/shell.PHTML', 'uploads/shell.cgi', 'uploads/2026/.versteckt'],
        'Private Uploads von Mitgliedern und Importen' => ['uploads/member/datei.pdf', 'uploads/import/datei.xml'],
        'Berichte und Quellen des Importers' => ['plugins/cms-importer/reports/bericht.json', 'plugins/cms-importer/wp_import/export.xml', 'plugins/cms-importer/wp_import_files/bild.jpg'],
    ];

    private const ROUTES = ['Adminbereich über index.php' => 'admin/settings', 'Mitgliederbereich über index.php' => 'member/profil', 'Seiten und Beiträge über index.php' => 'beispiel/seite'];

    private HtaccessInspector $inspector;

    public function __construct(private readonly string $root = ABSPATH)
    {
        $this->inspector = new HtaccessInspector();
    }

    // ── Webserver und Hoster ─────────────────────────────────────────────────

    /**
     * @return array{key:string,label:string,htaccess:bool,note:string,manual:string,detected:string,source:string}
     */
    public function server(): array
    {
        $detected = WebServerDetector::detect($_SERVER);
        $catalog = WebServerDetector::catalog();
        $manual = SettingsService::getInstance()->getString(self::SETTINGS_GROUP, 'server');
        $manual = isset($catalog[$manual]) ? $manual : '';
        $key = $manual !== '' ? $manual : $detected['key'];

        return ($catalog[$key] ?? ['label' => 'nicht erkannt', 'htaccess' => true, 'note' => 'Bitte den Webserver von Hand auswählen. Bis dahin gelten die Regeln für Apache.'])
            + ['key' => $key, 'manual' => $manual, 'detected' => $detected['key'], 'source' => mb_substr($detected['source'], 0, 120)];
    }

    public function saveServer(string $key): bool
    {
        if ($key !== '' && !isset(WebServerDetector::catalog()[$key])) {
            return false;
        }

        return SettingsService::getInstance()->set(self::SETTINGS_GROUP, 'server', $key);
    }

    /** @return array{key:string,guessed:bool} */
    public function hoster(): array
    {
        $saved = SettingsService::getInstance()->getString(self::SETTINGS_GROUP, 'hoster');
        if (isset(HosterCatalog::all()[$saved])) {
            return ['key' => $saved, 'guessed' => false];
        }
        $guess = $saved === 'none' ? '' : HosterCatalog::guess($this->root);

        return ['key' => $guess, 'guessed' => $guess !== ''];
    }

    public function saveHoster(string $key): bool
    {
        if ($key !== '' && !isset(HosterCatalog::all()[$key])) {
            return false;
        }

        return SettingsService::getInstance()->set(self::SETTINGS_GROUP, 'hoster', $key !== '' ? $key : 'none');
    }

    // ── Bestand ──────────────────────────────────────────────────────────────

    /**
     * @return array{files:list<array<string,mixed>>,covered:list<array<string,mixed>>,extra:list<array<string,mixed>>,truncated:bool,webconfig:array<string,mixed>|null,summary:array{missing:int,errors:int,warnings:int,fixable:int}}
     */
    public function overview(): array
    {
        $server = $this->server();
        $files = [];
        $known = [];
        foreach ($this->targets() as $target) {
            $files[] = $this->describe($target);
            $known[$target['path']] = true;
        }
        [$found, $truncated] = $this->findOthers($known);
        $extra = array_map(fn (array $target): array => $this->describe($target), $found);
        $webconfig = $server['key'] === WebServerDetector::IIS ? $this->describeWebConfig() : null;
        $covered = $this->coveredFolders($webconfig !== null ? $this->webConfigRules() : $this->rootRules());

        $summary = ['missing' => 0, 'errors' => 0, 'warnings' => 0, 'fixable' => 0];
        if ($server['htaccess']) {
            foreach (array_merge($files, $extra) as $file) {
                $summary['missing'] += $file['state'] === 'missing' ? 1 : 0;
                $summary['fixable'] += $file['fixable'] ? 1 : 0;
                foreach ($file['issues'] as $issue) {
                    $summary['errors'] += $issue['severity'] === 'error' ? 1 : 0;
                    $summary['warnings'] += $issue['severity'] === 'warning' ? 1 : 0;
                }
            }
        } elseif ($webconfig !== null) {
            $summary = ['missing' => $webconfig['state'] === 'missing' ? 1 : 0, 'errors' => count($webconfig['issues']), 'warnings' => 0, 'fixable' => $webconfig['fixable'] ? 1 : 0];
        }

        return ['files' => $files, 'covered' => $covered, 'extra' => $extra, 'truncated' => $truncated, 'webconfig' => $webconfig, 'summary' => $summary];
    }

    /**
     * Ordner, in die eine eigene `.htaccess` gehört. `state`: wanted (soll da sein), absent (Ordner fehlt), outside (nicht im Webroot).
     *
     * @return list<array{key:string,label:string,area:string,path:string,purpose:string,wanted:string}>
     */
    private function targets(): array
    {
        $root = $this->root();
        $backup = defined('CMS_BACKUP_PATH') && trim((string) CMS_BACKUP_PATH) !== '' ? (string) CMS_BACKUP_PATH : $root . 'backups';
        $private = defined('CMS_PRIVATE_PATH') && trim((string) CMS_PRIVATE_PATH) !== '' ? (string) CMS_PRIVATE_PATH : $root . 'private';
        $list = [
            ['root', 'root', $root, 'Weiterleitung an index.php, Sperren, Header, Komprimierung und Browser-Cache'],
            ['config', 'deny', $root . 'config', 'Zugangsdaten und Schlüssel'],
            ['logs', 'deny', defined('LOG_PATH') ? (string) LOG_PATH : $root . 'logs', 'Protokolle mit internen Angaben'],
            ['backups', 'deny', $backup, 'Sicherungen mit allen Daten der Website'],
            ['private', 'deny', $private, 'Geschützte Downloads, Formular-Uploads und Importe'],
            ['uploads', 'uploads', defined('UPLOAD_PATH') ? (string) UPLOAD_PATH : $root . 'uploads', 'Öffentliche Medien, aber keine Ausführung von Skripten'],
        ];
        if (is_dir($root . 'plugins/cms-importer')) {
            $list[] = ['plugins/cms-importer/reports', 'deny', $root . 'plugins/cms-importer/reports', 'Import-Berichte'];
        }

        $targets = [];
        foreach ($list as [$key, $area, $folder, $purpose]) {
            $folder = rtrim(str_replace('\\', '/', $folder), '/') . '/';
            $inside = str_starts_with($folder, str_replace('\\', '/', $root));
            $targets[] = [
                'key' => $key,
                'label' => $key === 'root' ? '/' : ($inside ? '/' . rtrim(substr($folder, strlen($root)), '/') . '/' : $folder),
                'area' => $area,
                'path' => $folder . '.htaccess',
                'purpose' => $purpose,
                'wanted' => !is_dir($folder) ? 'absent' : ($inside ? 'wanted' : 'outside'),
            ];
        }

        return $targets;
    }

    /**
     * Weitere `.htaccess`-Dateien unterhalb der Website (Plugins, Themes, Uploads, eigene Ordner).
     *
     * @param array<string, true> $known
     * @return array{0:list<array<string,string>>,1:bool}
     */
    private function findOthers(array $known): array
    {
        $root = $this->root();
        $uploads = rtrim(str_replace('\\', '/', defined('UPLOAD_PATH') ? (string) UPLOAD_PATH : $root . 'uploads'), '/') . '/';
        $queue = [$root];
        $found = [];
        $start = microtime(true);
        for ($i = 0; $i < count($queue); $i++) {
            if ($i >= self::SCAN_FOLDERS || microtime(true) - $start > self::SCAN_SECONDS) {
                return [$found, true];
            }
            $folder = $queue[$i];
            $path = $folder . '.htaccess';
            if ((is_file($path) || is_link($path)) && !isset($known[$path])) {
                $relative = substr($path, strlen($root));
                $found[] = [
                    'key' => 'file:' . $relative,
                    'label' => '/' . dirname($relative) . '/',
                    'area' => str_starts_with($path, $uploads) ? 'uploads' : 'other',
                    'path' => $path,
                    'purpose' => str_starts_with($path, $uploads) ? 'Zusätzliche Datei im Upload-Ordner' : 'Zusätzliche Datei, nicht vom Core',
                    'wanted' => 'extra',
                ];
            }
            foreach (@scandir($folder) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..' || $entry === '.git' || $entry === 'node_modules' || ($folder === $root && in_array($entry, ['cache', 'core', 'assets', 'config', 'logs', 'backups', 'private'], true))) {
                    continue;
                }
                if (is_dir($folder . $entry) && !is_link($folder . $entry)) {
                    $queue[] = $folder . $entry . '/';
                }
            }
        }

        return [$found, false];
    }

    /** @return array<string, mixed> */
    private function describe(array $target): array
    {
        $result = $target + ['state' => 'ok', 'issues' => [], 'fixable' => false, 'pristine' => false, 'writable' => false, 'size' => 0, 'modified' => 0];
        $exists = is_file($target['path']);
        if (!$exists && !is_link($target['path'])) {
            $result['state'] = $target['wanted'] === 'wanted' ? 'missing' : $target['wanted'];
            $result['writable'] = is_writable(dirname($target['path']));
            $result['fixable'] = $result['state'] === 'missing' && $result['writable'];

            return $result;
        }
        $result['size'] = (int) @filesize($target['path']);
        $result['modified'] = (int) @filemtime($target['path']);
        $result['writable'] = !is_link($target['path']) && is_writable($target['path']) && is_writable(dirname($target['path']));
        $content = $this->read($target['path']);
        if ($content === null) {
            $result['issues'][] = $this->finding('unreadable', 'error', 'Die Datei ist nicht lesbar, eine Verknüpfung oder größer als 512 KB und wird deshalb nicht geprüft.');
            $result['state'] = 'error';

            return $result;
        }
        $result['pristine'] = $target['key'] === 'root' && $this->normalize($content) === $this->normalize($this->template('htaccess.txt'));
        foreach ($this->inspector->inspect($content, $this->context($target['area'])) as $issue) {
            $result['issues'][] = ['code' => $issue['code'], 'severity' => $issue['severity'], 'line' => $issue['line'], 'message' => $issue['message'], 'fix' => $issue['fix'], 'auto' => $issue['edit'] !== null];
        }
        if ($target['wanted'] !== 'extra') {
            $result['issues'] = array_merge($result['issues'], $this->requirements($target, $content));
        }
        $severities = array_column($result['issues'], 'severity');
        $result['state'] = in_array('error', $severities, true) ? 'error' : (in_array('warning', $severities, true) ? 'warning' : 'ok');
        $result['fixable'] = $result['writable'] && in_array(true, array_column($result['issues'], 'auto'), true);

        return $result;
    }

    /** Fehlende Regeln einer Pflichtdatei. @return list<array<string, mixed>> */
    private function requirements(array $target, string $content): array
    {
        if ($target['area'] === 'deny') {
            return $this->inspector->deniesDirectory($content) ? [] : [$this->finding('not_denied', 'error', 'Die Datei sperrt den Ordner nicht. Der Inhalt kann über den Browser abrufbar sein.', 'Durch die Sperrdatei des CMS ersetzen')];
        }
        if ($target['area'] === 'uploads') {
            return $this->inspector->deniesFiles($content, ['a.php', 'a.PHP', 'a.phtml', 'a.phar', 'a.cgi', '.htpasswd'])
                ? [] : [$this->finding('uploads_open', 'error', 'Die Datei sperrt Skripte im Upload-Ordner nicht.', 'Durch die Schutzdatei des CMS ersetzen')];
        }

        $findings = [];
        $rules = RewriteRuleSet::fromHtaccess($content, $this->inspector);
        foreach ($this->openPaths($rules) as $label => $paths) {
            $findings[] = $this->finding('rule_missing', 'error', 'Sperre fehlt: ' . $label . ' (z. B. /' . $paths[0] . ').', 'Regel aus der mitgelieferten .htaccess ergänzen');
        }
        foreach ($this->brokenRoutes($rules) as $label) {
            $findings[] = $this->finding('route_missing', 'error', 'Weiterleitung fehlt: ' . $label . '.', 'Regel aus der mitgelieferten .htaccess ergänzen');
        }
        $names = [];
        $listing = false;
        $authorization = false;
        foreach ($this->inspector->parse($content)[0] as $line) {
            $names[$line['name']] = true;
            $raw = strtolower($line['raw']);
            $listing = $listing || ($line['name'] === 'options' && $line['stack'] === [] && (str_contains($raw, '-indexes') || (!str_contains($raw, 'indexes') && preg_match('/^[a-z]/', $raw) === 1 && !str_contains($raw, 'all'))));
            $authorization = $authorization || str_contains($raw, 'e=http_authorization') || ($line['name'] === 'cgipassauth' && $raw === 'on') || (str_starts_with($line['name'], 'setenvif') && str_starts_with($raw, 'authorization'));
        }
        if (!$listing) {
            $findings[] = $this->finding('indexes', 'warning', 'Ordnerlisten sind nicht abgeschaltet („Options -Indexes“ fehlt).', '„Options -Indexes“ ergänzen');
        }
        if (!$authorization) {
            $findings[] = $this->finding('authorization', 'warning', 'Der Kopf „Authorization“ kommt mit PHP-FPM nicht beim CMS an. Bearer-Token der REST-API funktionieren dann nicht.', 'Regel aus der mitgelieferten .htaccess ergänzen');
        }
        if (!isset($names['header'])) {
            $findings[] = $this->finding('headers', 'info', 'Sicherheits-Header für statische Dateien fehlen. „Zurücksetzen“ stellt sie mit dem Auslieferungsstand her.', '');
        }

        return $findings;
    }

    /** @return array<string, list<string>> offene Pfade je Sperre */
    private function openPaths(RewriteRuleSet $rules): array
    {
        $open = [];
        foreach (self::PROTECTED_PATHS as $label => $paths) {
            $failing = array_values(array_filter($paths, static fn (string $path): bool => !$rules->denies($path)));
            if ($failing !== []) {
                $open[$label] = $failing;
            }
        }

        return $open;
    }

    /** @return list<string> */
    private function brokenRoutes(RewriteRuleSet $rules): array
    {
        return array_keys(array_filter(self::ROUTES, static fn (string $path): bool => !$rules->routesToIndex($path)));
    }

    /** Ordner ohne eigene Datei, die der Hauptordner sperrt. @return list<array<string, mixed>> */
    private function coveredFolders(RewriteRuleSet $rules): array
    {
        $folders = [
            ['core', 'core/Version.php', 'Programmcode des CMS'],
            ['cache', 'cache/eintrag.php', 'Zwischenspeicher, nur optimierte CSS- und JS-Dateien sind öffentlich'],
            ['install', 'install/InstallerService.php', 'Dateien des Installers'],
            ['uploads/member', 'uploads/member/datei.pdf', 'Private Dateien der Mitglieder, Auslieferung über /media-file'],
            ['uploads/import', 'uploads/import/datei.xml', 'Quelldateien von Importen'],
            ['vendor', 'vendor/autoload.php', 'Gebündelte Bibliotheken älterer Versionen'],
        ];
        $result = [];
        foreach ($folders as [$folder, $path, $purpose]) {
            if (is_dir($this->root() . $folder)) {
                $result[] = ['label' => '/' . $folder . '/', 'purpose' => $purpose, 'own' => is_file($this->root() . $folder . '/.htaccess'), 'protected' => $rules->denies($path)];
            }
        }

        return $result;
    }

    private function rootRules(): RewriteRuleSet
    {
        return RewriteRuleSet::fromHtaccess($this->read($this->root() . '.htaccess') ?? '', $this->inspector);
    }

    // ── Beheben ──────────────────────────────────────────────────────────────

    /**
     * Behebt alle automatisch lösbaren Meldungen einer Datei bzw. legt sie an.
     *
     * @return array{success:bool,message?:string,error?:string,details?:list<string>}
     */
    public function fix(string $key): array
    {
        if ($key === 'webconfig') {
            return $this->locked(fn (): array => $this->fixWebConfig());
        }

        return $this->locked(function () use ($key): array {
            $target = $this->findTarget($key);
            if ($target === null) {
                return ['success' => false, 'error' => 'Die Datei gehört nicht zu den geprüften Dateien.'];
            }
            $status = $this->describe($target);
            if (!$status['fixable']) {
                return $status['writable'] || in_array($status['state'], ['absent', 'outside'], true)
                    ? ['success' => false, 'error' => $target['label'] . '.htaccess: Es gibt nichts, was sich automatisch beheben lässt.']
                    : ['success' => false, 'error' => $target['label'] . '.htaccess ist nicht beschreibbar. Dateirechte prüfen.'];
            }
            if ($target['key'] === 'uploads') {
                return $this->fixUploads($target);
            }
            [$content, $applied] = $this->repaired($target);

            return $this->write($target, $content, $applied, $status['state'] === 'missing' ? 'create' : 'fix');
        });
    }

    /** @return array{success:bool,message?:string,error?:string,details?:list<string>} */
    public function fixAll(): array
    {
        $server = $this->server();
        if (!$server['htaccess']) {
            return $server['key'] === WebServerDetector::IIS ? $this->fix('webconfig') : ['success' => false, 'error' => $server['label'] . ' wertet keine .htaccess-Dateien aus. Bitte die angezeigten Regeln in die Server-Konfiguration übernehmen.'];
        }
        $details = [];
        $failed = 0;
        $done = 0;
        $overview = $this->overview();
        foreach (array_merge($overview['files'], $overview['extra']) as $file) {
            if (!$file['fixable']) {
                continue;
            }
            $result = $this->fix($file['key']);
            $done += $result['success'] ? 1 : 0;
            $failed += $result['success'] ? 0 : 1;
            $details[] = $result['message'] ?? $result['error'] ?? '';
            $details = array_merge($details, $result['details'] ?? []);
        }
        if ($done + $failed === 0) {
            return ['success' => true, 'message' => 'Es gibt nichts zu beheben.'];
        }

        return $failed === 0
            ? ['success' => true, 'message' => $done === 1 ? 'Eine Datei wurde angepasst.' : $done . ' Dateien wurden angepasst.', 'details' => $details]
            : ['success' => false, 'error' => $done . ' Dateien angepasst, ' . $failed . ' nicht.', 'details' => $details];
    }

    /** Setzt eine Pflichtdatei auf den Auslieferungsstand zurück. */
    public function reset(string $key): array
    {
        return $this->locked(function () use ($key): array {
            $target = $this->findTarget($key);
            if ($target === null || $target['wanted'] !== 'wanted') {
                return ['success' => false, 'error' => 'Diese Datei hat keinen Auslieferungsstand.'];
            }
            if ($target['key'] === 'uploads') {
                return $this->fixUploads($target);
            }

            return $this->write($target, $this->standardContent($target), ['Auslieferungsstand eingesetzt'], 'reset');
        });
    }

    /** @return array{0:string,1:list<string>} */
    private function repaired(array $target): array
    {
        $content = $this->read($target['path']);
        if ($content === null) {
            return [$this->standardContent($target), ['Datei angelegt']];
        }
        $result = $this->inspector->repair($content, $this->context($target['area']));
        $content = $result['content'];
        $applied = $result['applied'];
        if ($target['area'] === 'deny' && $target['wanted'] === 'wanted' && !$this->inspector->deniesDirectory($content)) {
            return [self::DENY_CONTENT, ['Durch die Sperrdatei des CMS ersetzt']];
        }
        if ($target['key'] === 'root') {
            [$content, $added] = $this->completeRoot($content);
            $applied = array_merge($applied, $added);
        }

        return [$content, $applied];
    }

    /**
     * Ergänzt in der Haupt-`.htaccess` nur die fehlenden Regeln der mitgelieferten Fassung; eigene Zeilen bleiben stehen.
     *
     * @return array{0:string,1:list<string>}
     */
    private function completeRoot(string $content): array
    {
        $template = RewriteRuleSet::fromHtaccess($this->template('htaccess.txt'), $this->inspector);
        $current = RewriteRuleSet::fromHtaccess($content, $this->inspector);
        $applied = [];
        $top = [];
        foreach ($this->requirements(['area' => 'root'], $content) as $finding) {
            if ($finding['code'] === 'authorization') {
                foreach ($template->rules() as $rule) {
                    if (str_contains($rule['source'], 'E=HTTP_AUTHORIZATION')) {
                        $top[] = $rule['source'];
                    }
                }
                $applied[] = 'Regel für den Kopf „Authorization“ ergänzt';
            }
        }
        $denyRules = [];
        foreach ($this->openPaths($current) as $label => $paths) {
            foreach ($paths as $path) {
                $index = $template->evaluate($path)['rule'];
                if ($index !== null) {
                    $denyRules[$index] = $template->rules()[$index]['source'];
                }
            }
            $applied[] = 'Sperre ergänzt: ' . $label;
        }
        if ($denyRules !== []) {
            // Optimierte CSS- und JS-Dateien unter cache/ bleiben öffentlich; die Ausnahme steht vor der Sperre.
            $exception = $template->evaluate('cache/optimized-assets/' . str_repeat('a', 24) . '.min.css')['rule'];
            if ($exception !== null && $template->rules()[$exception]['action'] === 'pass') {
                $denyRules[$exception] = $template->rules()[$exception]['source'];
            }
            ksort($denyRules);
            $top = array_merge($top, array_values($denyRules));
        }
        $bottom = [];
        $broken = $this->brokenRoutes($current);
        if ($broken !== []) {
            $indexes = [];
            foreach (self::ROUTES as $label => $path) {
                $index = in_array($label, $broken, true) ? $template->evaluate($path, false)['rule'] : null;
                if ($index !== null) {
                    $indexes[$index] = $template->rules()[$index]['source'];
                    $applied[] = 'Weiterleitung ergänzt: ' . $label;
                }
            }
            ksort($indexes);
            $bottom = array_values($indexes);
        }

        $content = $this->insertRewriteRules($content, $top, $bottom);
        foreach ($this->requirements(['area' => 'root'], $content) as $finding) {
            if ($finding['code'] === 'indexes') {
                $content = "Options -Indexes\n" . $content;
                $applied[] = '„Options -Indexes“ ergänzt';
            }
        }

        return [$content, $applied];
    }

    /**
     * @param list<string> $top Regeln direkt nach RewriteEngine/RewriteBase
     * @param list<string> $bottom Regeln am Ende
     */
    private function insertRewriteRules(string $content, array $top, array $bottom): string
    {
        if ($top === [] && $bottom === []) {
            return $content;
        }
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $content));
        $engine = null;
        $first = null;
        $last = null;
        foreach ($this->inspector->parse($content)[0] as $line) {
            if ($line['kind'] !== 'directive') {
                continue;
            }
            if ($line['name'] === 'rewriteengine' || ($line['name'] === 'rewritebase' && $first === null)) {
                $engine = $line;
            } elseif ($line['name'] === 'rewriterule' || $line['name'] === 'rewritecond') {
                $first ??= $line;
                $last = $line;
            }
        }
        $format = static function (array $rules, string $indent): array {
            $result = [$indent . self::BLOCK_NOTE];
            foreach ($rules as $rule) {
                foreach (explode("\n", $rule) as $row) {
                    $result[] = $indent . $row;
                }
            }

            return $result;
        };
        if ($engine === null || ($first !== null && $engine['from'] > $first['from'])) {
            // Kein RewriteEngine vor der ersten Regel: eigener Abschnitt am Anfang bzw. Ende der Datei.
            $wrap = static fn (array $rules): array => array_merge(['<IfModule mod_rewrite.c>', '    RewriteEngine On'], $format($rules, '    '), ['</IfModule>', '']);

            return implode("\n", array_merge($top !== [] ? $wrap($top) : [], $lines, $bottom !== [] ? array_merge([''], $wrap($bottom)) : []));
        }
        $insert = [];
        if ($bottom !== []) {
            $anchor = $last ?? $engine;
            $insert[$anchor['to']] = $format($bottom, $anchor['indent']);
        }
        if ($top !== []) {
            $insert[$engine['to']] = array_merge($format($top, $engine['indent']), $insert[$engine['to']] ?? []);
        }
        krsort($insert);
        foreach ($insert as $after => $rows) {
            array_splice($lines, $after, 0, $rows);
        }

        return implode("\n", $lines);
    }

    /** Die Schutzdatei des Upload-Ordners erzeugt der MediaService passend zu den Medien-Einstellungen. */
    private function fixUploads(array $target): array
    {
        $before = $this->read($target['path']);
        $probe = $this->probe($target);
        $backup = $this->backup($target, $before, 'fix');
        if ($backup === null) {
            return ['success' => false, 'error' => 'Die Sicherung konnte nicht angelegt werden. Es wurde nichts geändert.'];
        }
        $result = MediaService::getInstance()->syncUploadDirectoryPolicy();
        if ($result !== true) {
            return ['success' => false, 'error' => 'Die Schutzdatei des Upload-Ordners konnte nicht geschrieben werden.'];
        }

        return $this->verify($target, $before, $probe, ['Schutzdatei des CMS geschrieben']);
    }

    // ── Schreiben mit Sicherung und Selbsttest ───────────────────────────────

    /**
     * @param list<string> $applied
     * @return array{success:bool,message?:string,error?:string,details?:list<string>}
     */
    private function write(array $target, string $content, array $applied, string $reason): array
    {
        $before = $this->read($target['path']);
        $name = $target['label'] . basename($target['path']);
        if ($before === $content) {
            return ['success' => true, 'message' => $name . ' ist bereits auf diesem Stand.'];
        }
        if ($target['area'] !== 'webconfig') {
            $remaining = array_filter($this->inspector->inspect($content, $this->context($target['area'])), static fn (array $issue): bool => $issue['severity'] === 'error' && $issue['edit'] !== null);
            if ($remaining !== []) {
                return ['success' => false, 'error' => $name . ': Die berechnete Fassung enthält noch Fehler. Es wurde nichts geändert.'];
            }
        }
        $probe = $this->probe($target);
        if ($this->backup($target, $before, $reason) === null) {
            return ['success' => false, 'error' => 'Die Sicherung konnte nicht angelegt werden. Es wurde nichts geändert.'];
        }
        if (!$this->put($target['path'], $content)) {
            return ['success' => false, 'error' => $name . ' konnte nicht geschrieben werden. Dateirechte prüfen.'];
        }

        return $this->verify($target, $before, $probe, $applied);
    }

    /**
     * Vergleicht die Antworten vor und nach der Änderung und nimmt sie bei neuen Serverfehlern zurück.
     *
     * @param array<string, int> $before Status je Adresse
     * @param list<string> $applied
     */
    private function verify(array $target, ?string $original, array $before, array $applied): array
    {
        $name = $target['label'] . basename($target['path']);
        $after = $this->probe($target);
        $broken = '';
        $reached = false;
        foreach ($after as $url => $status) {
            $old = $before[$url] ?? 0;
            $reached = $reached || $status > 0;
            if (($status >= 500 && $old > 0 && $old < 500) || ($status === 404 && $old >= 200 && $old < 400)) {
                $broken = $url . ' antwortete mit ' . $status . ' statt ' . $old;
            }
        }
        if ($broken !== '') {
            $restored = $original === null ? @unlink($target['path']) : $this->put($target['path'], $original);
            $this->audit('webserver.config.rolled_back', $name . ' zurückgenommen: ' . $broken, 'warning');

            return $restored
                ? ['success' => false, 'error' => $name . ': Die Änderung wurde zurückgenommen, weil die Website danach nicht mehr richtig antwortete (' . $broken . ').']
                : ['success' => false, 'error' => $name . ': Die Website antwortet nicht mehr richtig (' . $broken . '), und die alte Fassung ließ sich nicht zurückschreiben. Bitte per FTP aus private/' . self::BACKUP_AREA . '/ wiederherstellen.'];
        }
        $this->audit('webserver.config.changed', $name . ': ' . implode('; ', $applied));
        if (!$reached) {
            $applied[] = 'Der Selbsttest war nicht möglich, weil der Server die eigene Adresse nicht erreicht. Bitte die Website im Browser prüfen.';
        }

        return ['success' => true, 'message' => $name . ' wurde angepasst.', 'details' => $applied];
    }

    /** @return array<string, int> Status je Adresse, 0 = nicht erreichbar */
    private function probe(array $target): array
    {
        $paths = $target['key'] === 'root' || $target['key'] === 'webconfig'
            ? ['/', '/cms-login', '/uploads/' . self::PROBE_PREFIX . 'fehlt.txt']
            : [rtrim($target['label'], '/') . '/' . self::PROBE_PREFIX . 'fehlt.txt'];
        $result = [];
        foreach ($paths as $path) {
            $result[$path] = $this->request($path)['status'];
            if ($result[$path] === 0) {
                break; // Adresse nicht erreichbar: nicht für jede weitere Anfrage auf die Zeitgrenze warten
            }
        }

        return $result;
    }

    /** @return array{status:int,body:string,server:string,error:string} */
    private function request(string $path): array
    {
        $base = rtrim((string) (defined('SITE_URL') ? SITE_URL : ''), '/');
        if ($base === '') {
            return ['status' => 0, 'body' => '', 'server' => '', 'error' => 'SITE_URL ist leer.'];
        }
        $response = Client::getInstance()->get($base . $path, [
            'userAgent' => '365CMS-WebServerCheck/1.0', 'timeout' => 8, 'connectTimeout' => 3, 'allowPrivateHosts' => true, 'allowUnresolvedHosts' => true, 'maxBytes' => 4194304,
            'headers' => ['Cache-Control: no-cache'],
        ]);

        return ['status' => (int) $response['status'], 'body' => (string) $response['body'], 'server' => (string) ($response['headers']['server'] ?? ''), 'error' => (string) ($response['error'] ?? '')];
    }

    private function put(string $path, string $content): bool
    {
        if (is_link($path)) {
            return false;
        }
        $mode = is_file($path) ? (@fileperms($path) & 0777) : 0644;
        $temp = $path . '.tmp-' . bin2hex(random_bytes(6));
        if (@file_put_contents($temp, $content, LOCK_EX) !== strlen($content)) {
            @unlink($temp);

            return false;
        }
        // Der Webserver liest die Datei oft als anderer Benutzer; ohne Leserecht sperrt Apache den ganzen Ordner (403).
        @chmod($temp, $mode | 0444);
        if (!@rename($temp, $path)) {
            @unlink($temp);

            return false;
        }
        clearstatcache(true, $path);

        return @file_get_contents($path) === $content;
    }

    // ── Sicherungen ──────────────────────────────────────────────────────────

    private function backup(array $target, ?string $content, string $reason): ?string
    {
        try {
            $folder = PrivateStorageService::getInstance()->path(self::BACKUP_AREA);
        } catch (\Throwable) {
            return null;
        }
        $id = (new \DateTimeImmutable())->format('Ymd_His_u') . '_' . bin2hex(random_bytes(3));
        $json = json_encode([
            'key' => $target['key'], 'file' => $target['label'] . basename($target['path']), 'reason' => $reason, 'created' => time(),
            'version' => defined('CMS_VERSION') ? (string) CMS_VERSION : '', 'content' => $content === null ? null : base64_encode($content),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json) || @file_put_contents($folder . $id . '.json', $json, LOCK_EX) !== strlen($json)) {
            return null;
        }
        @chmod($folder . $id . '.json', 0640);
        $same = array_values(array_filter($this->backups(), static fn (array $backup): bool => $backup['key'] === $target['key']));
        foreach (array_slice($same, self::BACKUPS_PER_FILE) as $old) {
            @unlink($folder . $old['id'] . '.json');
        }

        return $id;
    }

    /** @return list<array{id:string,key:string,file:string,reason:string,created:int,existed:bool,version:string}> neueste zuerst */
    public function backups(): array
    {
        $folder = PrivateStorageService::getInstance()->path(self::BACKUP_AREA);
        $result = [];
        foreach (glob($folder . '*.json') ?: [] as $path) {
            $data = json_decode((string) @file_get_contents($path), true);
            if (is_array($data) && isset($data['key'], $data['file'])) {
                $result[] = [
                    'id' => basename($path, '.json'), 'key' => (string) $data['key'], 'file' => (string) $data['file'], 'reason' => (string) ($data['reason'] ?? ''),
                    'created' => (int) ($data['created'] ?? 0), 'existed' => ($data['content'] ?? null) !== null, 'version' => (string) ($data['version'] ?? ''),
                ];
            }
        }
        usort($result, static fn (array $a, array $b): int => strcmp($b['id'], $a['id']));

        return $result;
    }

    /** Stellt den Stand vor einer Änderung wieder her; war die Datei damals nicht da, wird sie entfernt. */
    public function restore(string $id): array
    {
        if (preg_match('/^\d{8}_\d{6}_\d{6}_[a-f0-9]{6}$/', $id) !== 1) {
            return ['success' => false, 'error' => 'Unbekannte Sicherung.'];
        }

        return $this->locked(function () use ($id): array {
            $data = json_decode((string) @file_get_contents(PrivateStorageService::getInstance()->path(self::BACKUP_AREA) . $id . '.json'), true);
            $target = is_array($data) ? $this->findTarget((string) ($data['key'] ?? ''), true) : null;
            if ($target === null) {
                return ['success' => false, 'error' => 'Die Sicherung fehlt oder ihr Ordner ist nicht mehr vorhanden.'];
            }
            $before = $this->read($target['path']);
            $probe = $this->probe($target);
            if ($this->backup($target, $before, 'restore') === null) {
                return ['success' => false, 'error' => 'Die Sicherung des jetzigen Stands konnte nicht angelegt werden. Es wurde nichts geändert.'];
            }
            $content = is_string($data['content'] ?? null) ? base64_decode($data['content'], true) : null;
            if ($content === false) {
                return ['success' => false, 'error' => 'Die Sicherung ist beschädigt.'];
            }
            $done = $content === null ? (!is_file($target['path']) || @unlink($target['path'])) : $this->put($target['path'], $content);
            if (!$done) {
                return ['success' => false, 'error' => 'Die Datei konnte nicht geschrieben werden. Dateirechte prüfen.'];
            }

            return $this->verify($target, $before, $probe, [$content === null ? 'Datei entfernt, sie fehlte vor der Änderung' : 'Sicherung wiederhergestellt']);
        });
    }

    // ── Live-Prüfung ─────────────────────────────────────────────────────────

    /**
     * Fragt je Ordner eine Testdatei über die öffentliche Adresse ab.
     *
     * @return array{time:int,reachable:bool,server:string,message:string,rows:list<array{label:string,state:string,text:string}>}
     */
    public function liveCheck(): array
    {
        $rows = [];
        $server = '';
        $uploads = $this->findTarget('uploads');
        $control = $uploads !== null && $uploads['wanted'] === 'wanted' ? $this->fetchProbe($uploads, '.txt') : ['state' => 'unknown', 'status' => 0, 'server' => '', 'text' => 'Upload-Ordner nicht im Webroot'];
        $server = $control['server'];
        // Gegenprobe: Nur wenn eine erlaubte Datei ankommt, sagt „nicht erreichbar“ bei den übrigen etwas aus.
        $reachable = $control['state'] === 'open';
        if ($reachable) {
            foreach ($this->targets() as $target) {
                if ($target['area'] !== 'deny' || $target['wanted'] !== 'wanted') {
                    continue;
                }
                $rows[] = $this->liveRow($target['label'], $this->fetchProbe($target, '.txt'));
            }
            $rows[] = $this->liveRow('/cache/', $this->fetchProbe(['path' => $this->root() . 'cache/.htaccess', 'label' => '/cache/'], '.txt'));
            $rows[] = $this->liveRow($uploads['label'] . '*.phtml', $this->fetchProbe($uploads, '.phtml'));
        }
        $open = count(array_filter($rows, static fn (array $row): bool => $row['state'] === 'open'));
        $message = match (true) {
            !$reachable => 'Die Live-Prüfung war nicht möglich: Eine Testdatei im Upload-Ordner ist über ' . (defined('SITE_URL') ? SITE_URL : '') . ' nicht abrufbar (' . $control['text'] . ').',
            $open > 0 => $open . ' geschützte Ordner sind über den Browser erreichbar.' . ($this->server()['htaccess'] ? ' Der Webserver wertet die .htaccess-Dateien nicht oder nicht vollständig aus (z. B. „AllowOverride None“ oder ein vorgeschaltetes nginx).' : ' Die Regeln fehlen in der Server-Konfiguration.'),
            in_array('unknown', array_column($rows, 'state'), true) => 'Kein Ordner ist offen erreichbar, einige ließen sich aber nicht prüfen.',
            default => 'Alle geprüften Ordner sind gesperrt, der Upload-Ordner ist erreichbar.',
        };
        $result = ['time' => time(), 'reachable' => $reachable, 'server' => mb_substr($server, 0, 80), 'message' => $message, 'rows' => $rows];
        SettingsService::getInstance()->set(self::SETTINGS_GROUP, 'live_check', $result);

        return $result;
    }

    /** @return array<string, mixed>|null */
    public function lastLiveCheck(): ?array
    {
        $stored = SettingsService::getInstance()->get(self::SETTINGS_GROUP, 'live_check');

        return is_array($stored) && isset($stored['time'], $stored['message']) ? $stored : null;
    }

    /** @param array{state:string,status:int,text:string} $probe */
    private function liveRow(string $label, array $probe): array
    {
        return ['label' => $label, 'state' => $probe['state'], 'text' => $probe['text']];
    }

    /** @return array{state:string,status:int,server:string,text:string} state: open, blocked, unknown */
    private function fetchProbe(array $target, string $extension): array
    {
        $folder = dirname($target['path']) . '/';
        foreach (glob($folder . self::PROBE_PREFIX . '*') ?: [] as $old) {
            if (is_file($old) && (int) @filemtime($old) < time() - 300) {
                @unlink($old); // Rest einer abgebrochenen Prüfung
            }
        }
        $token = bin2hex(random_bytes(16));
        $name = self::PROBE_PREFIX . bin2hex(random_bytes(8)) . $extension;
        if (!is_dir($folder) || @file_put_contents($folder . $name, $token) !== strlen($token)) {
            return ['state' => 'unknown', 'status' => 0, 'server' => '', 'text' => 'Ordner fehlt oder ist nicht beschreibbar'];
        }
        @chmod($folder . $name, 0644);
        try {
            $response = $this->request(rtrim($target['label'], '/') . '/' . $name);
        } finally {
            @unlink($folder . $name);
        }
        if ($response['status'] === 0) {
            return ['state' => 'unknown', 'status' => 0, 'server' => $response['server'], 'text' => $response['error'] !== '' ? $response['error'] : 'keine Antwort'];
        }
        $open = str_contains($response['body'], $token);

        return ['state' => $open ? 'open' : 'blocked', 'status' => $response['status'], 'server' => $response['server'], 'text' => ($open ? 'erreichbar' : 'gesperrt') . ', Status ' . $response['status']];
    }

    // ── Regeln für andere Webserver ──────────────────────────────────────────

    /** Fertige Konfiguration für Webserver ohne `.htaccess`; leer, wenn keine nötig ist. */
    public function snippet(string $server): string
    {
        return match ($server) {
            WebServerDetector::NGINX => $this->template('nginx.conf.txt'),
            WebServerDetector::CADDY => str_replace('/pfad/zur/website', rtrim($this->root(), '/'), $this->template('Caddyfile.txt')),
            WebServerDetector::IIS => $this->mergedWebConfig(null),
            default => '',
        };
    }

    /** @return array<string, mixed> */
    private function describeWebConfig(): array
    {
        $path = $this->root() . 'web.config';
        $exists = is_file($path);
        $result = ['key' => 'webconfig', 'label' => '/', 'path' => $path, 'state' => $exists ? 'ok' : 'missing', 'issues' => [], 'writable' => $exists ? is_writable($path) && !is_link($path) : is_writable($this->root()), 'fixable' => false];
        if (!$exists) {
            $result['fixable'] = $result['writable'];

            return $result;
        }
        $document = $this->loadXml($this->read($path) ?? '');
        if ($document === null) {
            $result['state'] = 'error';
            $result['issues'][] = $this->finding('xml', 'error', 'Die web.config ist kein gültiges XML oder enthält kein <configuration>. IIS antwortet mit Fehler 500.19. Bitte von Hand korrigieren.');

            return $result;
        }
        $rules = RewriteRuleSet::fromWebConfig($document);
        foreach ($this->openPaths($rules) as $label => $paths) {
            $result['issues'][] = $this->finding('rule_missing', 'error', 'Sperre fehlt: ' . $label . ' (z. B. /' . $paths[0] . ').', 'Regel ergänzen');
        }
        foreach ($this->brokenRoutes($rules) as $label) {
            $result['issues'][] = $this->finding('route_missing', 'error', 'Weiterleitung fehlt: ' . $label . '.', 'Regel ergänzen');
        }
        $result['state'] = $result['issues'] === [] ? 'ok' : 'error';
        $result['fixable'] = $result['writable'] && $result['issues'] !== [];

        return $result;
    }

    private function webConfigRules(): RewriteRuleSet
    {
        $document = $this->loadXml($this->read($this->root() . 'web.config') ?? '');

        return RewriteRuleSet::fromWebConfig($document ?? new \DOMDocument());
    }

    private function fixWebConfig(): array
    {
        $status = $this->describeWebConfig();
        if (!$status['fixable']) {
            return ['success' => false, 'error' => $status['writable'] ? 'web.config: Es gibt nichts, was sich automatisch beheben lässt.' : 'web.config ist nicht beschreibbar. Dateirechte prüfen.'];
        }
        $target = $this->findTarget('webconfig', true);

        return $this->write((array) $target, $this->mergedWebConfig($this->read($this->root() . 'web.config')), [$status['state'] === 'missing' ? 'web.config angelegt' : 'Fehlende Regeln ergänzt'], 'fix');
    }

    /** Fügt die Regeln der mitgelieferten `.htaccess` als IIS-Rewrite-Regeln vor den vorhandenen ein. */
    private function mergedWebConfig(?string $existing): string
    {
        $document = $existing !== null ? $this->loadXml($existing) : null;
        if ($document === null) {
            $document = new \DOMDocument('1.0', 'UTF-8');
            $document->appendChild($document->createElement('configuration'));
        }
        $document->formatOutput = true;
        $child = static function (\DOMElement $parent, string $name) use ($document): \DOMElement {
            foreach ($parent->childNodes as $node) {
                if ($node instanceof \DOMElement && $node->nodeName === $name) {
                    return $node;
                }
            }

            return $parent->appendChild($document->createElement($name));
        };
        $web = $child($document->documentElement, 'system.webServer');
        if ($existing === null) {
            $child($web, 'directoryBrowse')->setAttribute('enabled', 'false');
            $files = $child($child($web, 'defaultDocument'), 'files');
            foreach (['remove', 'add'] as $tag) {
                $files->appendChild($document->createElement($tag))->setAttribute('value', 'index.php');
            }
            $types = $child($web, 'staticContent');
            foreach (['.webp' => 'image/webp', '.avif' => 'image/avif', '.woff2' => 'font/woff2'] as $extension => $mime) {
                $types->appendChild($document->createElement('remove'))->setAttribute('fileExtension', $extension);
                $map = $types->appendChild($document->createElement('mimeMap'));
                $map->setAttribute('fileExtension', $extension);
                $map->setAttribute('mimeType', $mime);
            }
            $headers = $child($child($web, 'httpProtocol'), 'customHeaders');
            foreach (['remove', 'add'] as $tag) {
                $headers->appendChild($document->createElement($tag))->setAttribute('name', 'X-Content-Type-Options');
            }
            $headers->lastChild->setAttribute('value', 'nosniff');
            $child($web, 'httpErrors')->setAttribute('existingResponse', 'PassThrough');
        }
        $rules = $child($child($web, 'rewrite'), 'rules');
        foreach (iterator_to_array($rules->childNodes) as $node) {
            if ($node instanceof \DOMElement && str_starts_with($node->getAttribute('name'), '365CMS ')) {
                $rules->removeChild($node);
            }
        }
        $anchor = $rules->firstChild;
        $number = 0;
        foreach (RewriteRuleSet::fromHtaccess($this->template('htaccess.txt'), $this->inspector)->rules() as $rule) {
            $supported = array_filter($rule['conditions'], static fn (array $condition): bool => $condition['test'] !== '%{REQUEST_FILENAME}') === [];
            if (!$supported || str_contains($rule['source'], 'E=HTTP_AUTHORIZATION')) {
                continue;
            }
            $element = $document->createElement('rule');
            $rules->insertBefore($element, $rule['action'] === 'rewrite' && $rule['conditions'] !== [] ? null : $anchor);
            $element->setAttribute('name', '365CMS ' . str_pad((string) ++$number, 2, '0', STR_PAD_LEFT));
            $element->setAttribute('stopProcessing', 'true');
            $match = $element->appendChild($document->createElement('match'));
            $match->setAttribute('url', $rule['pattern']);
            $match->setAttribute('ignoreCase', $rule['nocase'] ? 'true' : 'false');
            if ($rule['conditions'] !== []) {
                $conditions = $element->appendChild($document->createElement('conditions'));
                foreach ($rule['conditions'] as $condition) {
                    $add = $conditions->appendChild($document->createElement('add'));
                    $add->setAttribute('input', '{REQUEST_FILENAME}');
                    $add->setAttribute('matchType', str_ends_with($condition['value'], 'd') ? 'IsDirectory' : 'IsFile');
                    if (str_starts_with($condition['value'], '!')) {
                        $add->setAttribute('negate', 'true');
                    }
                }
            }
            $action = $element->appendChild($document->createElement('action'));
            if ($rule['action'] === 'deny') {
                $missing = str_contains($rule['source'], 'R=404');
                $action->setAttribute('type', 'CustomResponse');
                $action->setAttribute('statusCode', $missing ? '404' : '403');
                $action->setAttribute('statusReason', $missing ? 'Not Found' : 'Forbidden');
            } elseif ($rule['action'] === 'pass') {
                $action->setAttribute('type', 'None');
            } else {
                $action->setAttribute('type', 'Rewrite');
                $action->setAttribute('url', $rule['target']);
                $action->setAttribute('appendQueryString', 'true');
            }
        }

        return (string) $document->saveXML();
    }

    private function loadXml(string $content): ?\DOMDocument
    {
        if (trim($content) === '' || stripos($content, '<!DOCTYPE') !== false) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $document->preserveWhiteSpace = false;
        $loaded = $document->loadXML($content, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded && $document->documentElement?->nodeName === 'configuration' ? $document : null;
    }

    // ── Hilfen ───────────────────────────────────────────────────────────────

    private function root(): string
    {
        return rtrim(str_replace('\\', '/', $this->root), '/') . '/';
    }

    private function template(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/templates/' . $name);
    }

    private function standardContent(array $target): string
    {
        return $target['key'] === 'root' ? $this->template('htaccess.txt') : self::DENY_CONTENT;
    }

    /** @return array{area:string,sapi:string,server:string,base:string} */
    private function context(string $area): array
    {
        $path = trim((string) parse_url(defined('SITE_URL') ? (string) SITE_URL : '', PHP_URL_PATH), '/');

        return ['area' => $area, 'sapi' => PHP_SAPI, 'server' => $this->server()['key'], 'base' => $path === '' ? '/' : '/' . $path . '/'];
    }

    /** Nur bekannte Ziele: Pflichtdateien, gefundene weitere Dateien, web.config. */
    private function findTarget(string $key, bool $forWebConfig = false): ?array
    {
        if ($key === 'webconfig') {
            return $forWebConfig ? ['key' => 'webconfig', 'label' => '/', 'area' => 'webconfig', 'path' => $this->root() . 'web.config', 'purpose' => '', 'wanted' => 'wanted'] : null;
        }
        $targets = $this->targets();
        $known = [];
        foreach ($targets as $target) {
            if ($target['key'] === $key) {
                return $target;
            }
            $known[$target['path']] = true;
        }
        foreach (str_starts_with($key, 'file:') ? $this->findOthers($known)[0] : [] as $target) {
            if ($target['key'] === $key) {
                return $target;
            }
        }

        return null;
    }

    private function read(string $path): ?string
    {
        if (!is_file($path) || is_link($path) || (int) @filesize($path) > self::MAX_FILE_BYTES) {
            return null;
        }
        $content = @file_get_contents($path);

        return is_string($content) ? $content : null;
    }

    private function normalize(string $content): string
    {
        return rtrim(str_replace(["\r\n", "\r"], "\n", $content));
    }

    /** @return array{code:string,severity:string,line:int,message:string,fix:string,auto:bool} */
    private function finding(string $code, string $severity, string $message, string $fix = ''): array
    {
        return ['code' => $code, 'severity' => $severity, 'line' => 0, 'message' => $message, 'fix' => $fix, 'auto' => $fix !== ''];
    }

    /** @param \Closure(): array $task */
    private function locked(\Closure $task): array
    {
        // Schreiben und Selbsttest nicht mittendrin abbrechen: sonst fehlt das Zurücknehmen.
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }
        $lock = JobLock::acquire('webserver-config', ttlSeconds: 300, source: 'admin');
        if ($lock === null) {
            return ['success' => false, 'error' => 'Eine andere Änderung läuft gerade. Bitte gleich noch einmal versuchen.'];
        }
        try {
            return $task();
        } finally {
            $lock->release();
        }
    }

    private function audit(string $action, string $description, string $severity = 'info'): void
    {
        AuditLogger::instance()->log(AuditLogger::CAT_SYSTEM, $action, $description, 'file', null, [], $severity);
    }
}
