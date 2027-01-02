<?php
declare(strict_types=1);

/**
 * SecurityAuditModule – Sicherheitsprüfungen & Audit-Log
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Services\Security\FileIntegrityService;
use CMS\Logger;

class SecurityAuditModule
{
    private const MAX_AUDIT_LOG_ROWS = 50;
    private const MAX_CHECK_NAME_LENGTH = 120;
    private const MAX_CHECK_DETAIL_LENGTH = 320;
    private const MAX_AUDIT_DETAIL_LENGTH = 240;
    private const MAX_HTACCESS_BYTES = 131072;
    private const AUDIT_LOG_RETENTION_DAYS = 30;

    private readonly \CMS\Database $db;
    private readonly string $prefix;

    public function __construct()
    {
        $this->db     = \CMS\Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    public function getData(): array
    {
        if (!$this->canAccess()) {
            return [
                'checks' => [],
                'stats' => ['passed' => 0, 'warning' => 0, 'critical' => 0, 'total' => 0],
                'audit_log' => [],
                'error' => 'Zugriff verweigert.',
            ];
        }

        $checks = $this->performChecks();

        return [
            'checks'  => $checks,
            'stats'   => $this->summarizeChecks($checks),
            'audit_log' => $this->fetchRecentAuditLog(),
            'log_retention' => $this->getLogRetention(),
            'files' => ['result' => FileIntegrityService::getInstance()->lastResult(), 'accepted' => count(FileIntegrityService::getInstance()->accepted())],
        ];
    }

    /**
     * @return array{activity_log:int, audit_log:int, view_as_sessions:int, minimum:int}
     */
    private function getLogRetention(): array
    {
        $days = ['activity_log' => 0, 'audit_log' => 0, 'view_as_sessions' => 180];
        try {
            $configured = \CMS\Services\DataRetentionService::getInstance()->getRetentionDays();
            $days['activity_log'] = (int) ($configured['activity_log'] ?? 0);
            $days['audit_log'] = (int) ($configured['audit_log'] ?? 0);
            $days['view_as_sessions'] = (int) ($configured['view_as_sessions'] ?? 180);
        } catch (\Throwable) {
        }

        return $days + ['minimum' => \CMS\Services\DataRetentionService::MIN_LOG_RETENTION_DAYS];
    }

    public function saveLogRetention(array $post): array
    {
        if (!$this->canAccess()) {
            return ['success' => false, 'error' => 'Zugriff verweigert.'];
        }

        try {
            $service = \CMS\Services\DataRetentionService::getInstance();
            $current = $service->getRetentionDays();
            $rejected = new \CMS\Http\RejectedInput();
            $saved = $service->saveLogRetentionDays([
                'activity_log' => $rejected->number('Aktivitätsprotokoll', $post['activity_log_days'] ?? null, 0, 3650, (int) ($current['activity_log'] ?? 0)),
                'audit_log' => $rejected->number('Audit-Protokoll', $post['audit_log_days'] ?? null, 0, 3650, (int) ($current['audit_log'] ?? 0)),
            ] + (isset($post['view_as_days']) ? [
                'view_as_sessions' => $rejected->number('Protokoll „Als Benutzer ansehen“', $post['view_as_days'], 0, 3650, (int) ($current['view_as_sessions'] ?? 180)),
            ] : []));

            AuditLogger::instance()->log(
                AuditLogger::CAT_SETTING,
                'security.audit.log_retention',
                'Aufbewahrungsfristen der Protokolle gespeichert',
                'setting',
                null,
                $saved,
                'warning'
            );

            return $rejected->result('Aufbewahrungsfristen gespeichert. Die Löschung läuft mit dem täglichen Cron.');
        } catch (\Throwable $e) {
            $this->logFailure('security.audit.log_retention_failed', 'Aufbewahrungsfristen konnten nicht gespeichert werden.', [
                'exception' => $e::class,
            ]);

            return ['success' => false, 'error' => 'Aufbewahrungsfristen konnten nicht gespeichert werden.'];
        }
    }

    public function runAudit(): array
    {
        if (!$this->canAccess()) {
            return ['success' => false, 'error' => 'Sie dürfen dieses Audit nicht ausführen.'];
        }

        $checks = $this->performChecks();
        $stats = $this->summarizeChecks($checks);

        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            'security.audit.run',
            'Sicherheits-Audit manuell ausgeführt',
            'security_audit',
            null,
            [
                'critical' => $stats['critical'],
                'warning' => $stats['warning'],
                'total' => $stats['total'],
            ],
            $stats['critical'] > 0 ? 'warning' : 'info'
        );

        return ['success' => true, 'message' => "Audit abgeschlossen. {$stats['critical']} kritische Probleme gefunden."];
    }

    /**
     * Dateiprüfung (4.4.3, V50-54): prüfen, gemeldete Abweichungen übernehmen, übernommene zurücksetzen.
     *
     * @param array<string, mixed> $post
     * @return array{success: bool, message?: string, error?: string}
     */
    public function fileIntegrityAction(string $action, array $post): array
    {
        if (!$this->canAccess()) {
            return ['success' => false, 'error' => 'Sie dürfen diese Prüfung nicht ausführen.'];
        }
        $service = FileIntegrityService::getInstance();
        if ($action === 'accept_files') {
            $paths = array_values(array_filter(is_array($post['files'] ?? null) ? $post['files'] : [], 'is_string'));
            $count = $service->accept($paths);

            return $count > 0
                ? ['success' => true, 'message' => $count . ' Abweichung(en) übernommen. Sie gelten, bis sich die Datei erneut ändert.']
                : ['success' => false, 'error' => 'Keine Datei ausgewählt.'];
        }
        if ($action === 'reset_files') {
            $service->resetAccepted();

            return ['success' => true, 'message' => 'Übernommene Abweichungen zurückgesetzt und neu geprüft.'];
        }
        $result = $service->run(true);
        if ($result['state'] === FileIntegrityService::STATE_NO_LIST) {
            return ['success' => true, 'message' => 'Diese Installation hat keine Prüfsummenliste (aus dem Git installiert oder älter als 4.4.3).'];
        }
        if ($result['state'] === FileIntegrityService::STATE_VERSION) {
            return ['success' => false, 'error' => 'Die Prüfsummenliste gehört zu Version ' . $result['version'] . '. Bitte alle Dateien des Updates vollständig übertragen.'];
        }
        $list = $result['list'] ?? 'unavailable';
        if ($list === 'mismatch') {
            return ['success' => false, 'error' => 'Die Prüfsummenliste selbst weicht vom veröffentlichten Release ab. Das Ergebnis ist nicht verlässlich; bitte die Dateien von außen prüfen.'];
        }
        $note = $list === 'match' ? ' Die Prüfsummenliste entspricht dem veröffentlichten Release.' : ' Der veröffentlichte Wert der Prüfsummenliste war nicht abrufbar.';
        $count = array_sum($result['counts']);

        return $count === 0
            ? ['success' => true, 'message' => $result['files'] . ' Dateien geprüft, keine Abweichung.' . $note]
            : ['success' => false, 'error' => $result['files'] . ' Dateien geprüft, ' . $count . ' Abweichung(en).' . $note];
    }

    public function clearLog(): array
    {
        if (!$this->canAccess()) {
            return ['success' => false, 'error' => 'Sie dürfen Audit-Logs nicht bereinigen.'];
        }

        try {
            $auditCategories = $this->getAuditLogCategories();
            $olderEntries = (int) ($this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}audit_log WHERE category IN (?, ?) AND created_at < DATE_SUB(NOW(), INTERVAL " . self::AUDIT_LOG_RETENTION_DAYS . " DAY)",
                $auditCategories
            ) ?? 0);

            $this->db->execute(
                "DELETE FROM {$this->prefix}audit_log WHERE category IN (?, ?) AND created_at < DATE_SUB(NOW(), INTERVAL " . self::AUDIT_LOG_RETENTION_DAYS . " DAY)",
                $auditCategories
            );

            AuditLogger::instance()->log(
                AuditLogger::CAT_SECURITY,
                'security.audit.clear_log',
                'Alte Sicherheits-Audit-Logs bereinigt',
                'security_audit',
                null,
                [
                    'deleted_entries' => $olderEntries,
                    'retention_days' => self::AUDIT_LOG_RETENTION_DAYS,
                    'categories' => $auditCategories,
                ],
                'warning'
            );

            return ['success' => true, 'message' => 'Alte Sicherheits-Audit-Einträge (> 30 Tage) gelöscht.'];
        } catch (\Throwable $e) {
            $this->logFailure('security.audit.clear_log_failed', 'Audit-Log-Bereinigung fehlgeschlagen.', [
                'exception' => $e::class,
            ]);

            return ['success' => false, 'error' => 'Audit-Log-Bereinigung fehlgeschlagen.'];
        }
    }

    private function performChecks(): array
    {
        $checks = [];
        $abspath = defined('ABSPATH') ? ABSPATH : '';
        $headerProfile = class_exists('\CMS\Security') ? \CMS\Security::instance()->getSecurityHeaderProfile() : [];
        $htaccessStatus = $this->inspectHtaccessHeaders($abspath);
        $isHttps = (bool) ($headerProfile['https'] ?? false);
        $debugOn = defined('CMS_DEBUG') && CMS_DEBUG;

        $checks[] = $this->buildCheck(
            'HTTPS aktiv',
            $isHttps ? 'ok' : 'critical',
            $isHttps ? 'Verbindung ist verschlüsselt.' : 'HTTPS ist nicht aktiv! Alle Daten werden unverschlüsselt übertragen.'
        );

        $phpVersion    = PHP_VERSION;
        $minPhpVersion = \CMS\Version::minimumPhp();
        $phpStatus     = match (true) {
            version_compare($phpVersion, $minPhpVersion, '>=') => 'ok',
            version_compare($phpVersion, '8.2.0', '>=')        => 'warning',
            default                                             => 'critical',
        };
        $checks[] = $this->buildCheck(
            'PHP-Version (' . $phpVersion . ')',
            $phpStatus,
            match ($phpStatus) {
                'ok'       => 'PHP-Version erfüllt die Mindestanforderung (' . $minPhpVersion . '+).',
                'warning'  => 'PHP-Version liegt unter der Mindestanforderung – Update auf ' . $minPhpVersion . '+ erforderlich.',
                'critical' => 'PHP-Version ist veraltet! Mindestens ' . $minPhpVersion . ' erforderlich.',
            }
        );

        $checks = array_merge($checks, $this->buildConfigPermissionChecks($abspath));

        // install.php wird mit jedem Update ausgeliefert; nach der Installation sperrt config/install.lock
        // den Installer für alle außer angemeldeten Admins (InstallerController::guardInstalledInstaller()).
        $installExists = is_file($abspath . 'install.php');
        $installLocked = $installExists && is_file($abspath . 'config/install.lock');
        $checks[] = $this->buildCheck(
            $installExists ? 'install.php gesperrt' : 'install.php entfernt',
            (!$installExists || $installLocked) ? 'ok' : 'warning',
            !$installExists
                ? 'install.php wurde entfernt.'
                : ($installLocked
                    ? 'install.php ist vorhanden, aber über config/install.lock gesperrt (nur angemeldete Admins). Optional nach jedem Update löschen.'
                    : 'install.php existiert ohne Sperrdatei config/install.lock – Datei löschen oder den Installer einmal als Admin aufrufen, damit die Sperre geschrieben wird.')
        );

        $checks[] = $this->buildCheck(
            'Debug-Modus',
            $debugOn ? 'warning' : 'ok',
            $debugOn ? 'Debug-Modus ist aktiv. Sollte in Produktion deaktiviert sein.' : 'Debug-Modus ist deaktiviert.'
        );

        $uploadsDir = $abspath . 'uploads/';
        if (is_dir($uploadsDir)) {
            $htaccess = is_file($uploadsDir . '.htaccess');
            $checks[] = $this->buildCheck(
                'Uploads-Schutz (.htaccess)',
                $htaccess ? 'ok' : 'warning',
                $htaccess ? 'Upload-Verzeichnis ist geschützt.' : 'Kein .htaccess im Upload-Verzeichnis. PHP-Ausführung sollte blockiert sein.'
            );
        }

        $elfinderCheck = $this->buildLegacyElfinderCheck([$uploadsDir, defined('UPLOAD_PATH') && is_string(UPLOAD_PATH) ? UPLOAD_PATH : '']);
        if ($elfinderCheck !== null) {
            $checks[] = $elfinderCheck;
        }

        $checks[] = $this->buildCheck(
            'Passwort-Policy',
            method_exists('\CMS\Auth', 'validatePasswordPolicy') ? 'ok' : 'critical',
            method_exists('\CMS\Auth', 'validatePasswordPolicy')
                ? 'Passwort-Policy ist implementiert.'
                : 'Keine Passwort-Policy-Validierung gefunden.'
        );

        $checks[] = $this->buildCheck(
            'CSRF-Token-System',
            class_exists('\CMS\Security') ? 'ok' : 'critical',
            class_exists('\CMS\Security') ? 'CSRF-Token-System ist aktiv.' : 'Security-Klasse nicht gefunden.'
        );

        $cspStatus = (($headerProfile['csp_mode'] ?? '') === 'enforced' && !empty($headerProfile['csp_uses_nonce']))
            ? 'ok'
            : 'warning';
        $checks[] = $this->buildCheck(
            'Content-Security-Policy (CSP)',
            $cspStatus,
            !empty($headerProfile['csp_uses_nonce'])
                ? ('Nonce-basierte CSP aktiv; Modus: ' . (($headerProfile['csp_mode'] ?? 'report-only') === 'enforced' ? 'enforced' : 'report-only') . (($debugOn && ($headerProfile['csp_mode'] ?? '') !== 'enforced') ? ' (Debug-Modus)' : '') . '.')
                : 'Keine nonce-basierte CSP erkannt.'
        );

        $trustedTypesStatus = !empty($headerProfile['trusted_types_enforced'])
            ? 'ok'
            : (!empty($headerProfile['trusted_types_report_only']) ? 'warning' : 'critical');
        $checks[] = $this->buildCheck(
            'Trusted Types',
            $trustedTypesStatus,
            !empty($headerProfile['trusted_types_enforced'])
                ? 'Trusted Types werden erzwungen.'
                : (!empty($headerProfile['trusted_types_report_only'])
                    ? 'Trusted Types laufen aktuell im Report-Only-Modus zur Kompatibilitätsprüfung.'
                    : 'Trusted Types sind nicht konfiguriert.')
        );

        $hstsRuntimeOk = !empty($headerProfile['hsts_enabled']) && !empty($headerProfile['hsts_include_subdomains']) && !empty($headerProfile['hsts_preload']);
        $hstsFallbackOk = !empty($htaccessStatus['hsts_include_subdomains']) && !empty($htaccessStatus['hsts_preload']) && !empty($htaccessStatus['proxy_https_detection']);
        $hstsStatus = !$isHttps
            ? 'warning'
            : (($hstsRuntimeOk || $hstsFallbackOk) ? 'ok' : 'critical');
        $checks[] = $this->buildCheck(
            'Strict-Transport-Security (HSTS)',
            $hstsStatus,
            !$isHttps
                ? 'HSTS kann erst bei aktivem HTTPS vollständig bewertet werden.'
                : ($hstsRuntimeOk
                    ? 'HSTS aktiv mit includeSubDomains und preload.'
                    : ($hstsFallbackOk
                        ? 'HSTS wird über den Apache-/Proxy-Fallback mit includeSubDomains und preload gesetzt.'
                    : ($debugOn
                        ? 'HSTS ist im Debug-Modus absichtlich nicht erzwungen.'
                        : 'HSTS ist für HTTPS-Anfragen nicht vollständig aktiv.')))
        );

        $setifemptyOnLiteSpeed = !$htaccessStatus['setifempty_scoped']
            && \CMS\Services\WebServer\WebServerDetector::detect($_SERVER)['key'] === \CMS\Services\WebServer\WebServerDetector::LITESPEED;
        $fallbackStatus = !$htaccessStatus['exists']
            ? 'warning'
            : (($htaccessStatus['csp_setifempty'] && !$setifemptyOnLiteSpeed
                && !$htaccessStatus['csp_has_unsafe_inline']
                && !$htaccessStatus['csp_has_unsafe_eval']
                && !$htaccessStatus['report_only_present']
                && $htaccessStatus['trusted_types_present']
                && $htaccessStatus['hsts_include_subdomains']
                && $htaccessStatus['hsts_preload']
                && $htaccessStatus['proxy_https_detection']) ? 'ok' : 'warning');
        $checks[] = $this->buildCheck(
            '.htaccess Sicherheits-Fallback',
            $fallbackStatus,
            !$htaccessStatus['exists']
                ? 'Keine .htaccess-Datei gefunden – Apache-Fallback kann nicht geprüft werden.'
                : ($fallbackStatus === 'ok'
                    ? 'Apache-Fallback für CSP/HSTS ist konsistent gehärtet.'
                    : ($setifemptyOnLiteSpeed
                        ? 'LiteSpeed kennt „setifempty“ nicht: Statischen Dateien fehlen Sicherheits-Header, stattdessen sendet der Server eine Kopfzeile „setifempty“. Die .htaccess stammt aus einer Fassung vor 4.5.1. Unter Website-Zustand → Webserver & .htaccess beheben oder zurücksetzen.'
                        : 'Apache-Fallback prüfen: kein Report-Only-Header im Produktivpfad, CSP ohne unsafe-inline/unsafe-eval, Trusted Types sowie HSTS inklusive Proxy-HTTPS-Erkennung sollten aktiv sein.'))
        );

        $checks[] = $this->buildBackupCheck();
        $checks[] = $this->buildBackupStorageCheck();
        $checks[] = $this->buildStoredSecretsKeyCheck();
        $checks[] = $this->buildUpdateLeftoversCheck();

        try {
            $weakAdmins = $this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}users WHERE role = 'admin' AND LENGTH(password) < 50"
            );
            $checks[] = $this->buildCheck(
                'Admin-Passwort-Hashes',
                ((int) $weakAdmins === 0) ? 'ok' : 'critical',
                ((int) $weakAdmins === 0)
                    ? 'Alle Admin-Passwörter sind korrekt gehasht.'
                    : "{$weakAdmins} Admin-Accounts haben möglicherweise schwache oder ungehashte Passwörter."
            );
        } catch (\Throwable $e) {
            $this->logFailure('security.audit.weak_admins_failed', 'Admin-Passwort-Hash-Prüfung konnte nicht ausgeführt werden.', [
                'exception' => $e::class,
            ]);
        }

        $checks[] = $this->buildFirewallCheck($abspath);
        $checks[] = $this->buildAntispamCheck($abspath);

        $externalRuntimeHits = [];
        foreach ([
            'themes/cms-default/functions.php',
            'core/Security.php',
            '.htaccess',
        ] as $relativePath) {
            $path = $abspath . $relativePath;
            if ($this->fileContainsAny($path, ['img-src \'self\' data: https:', 'script-src \'self\' https:', 'frame-src https:', 'child-src https:'])) {
                $externalRuntimeHits[] = $relativePath;
            }
        }
        $checks[] = $this->buildCheck(
            'Unerwartete Runtime-Fremdassets',
            $externalRuntimeHits === [] ? 'ok' : 'warning',
            $externalRuntimeHits === []
                ? 'Default-Theme und CSP erlauben keine ungeplanten Remote-Embeds; genehmigte Google-Font-Fallbacks bleiben optional.'
                : 'Runtime-Fremdasset-Verweise prüfen: ' . implode(', ', $externalRuntimeHits)
        );

        $editorAssetOk = is_file($abspath . 'core/Services/EditorJs/EditorJsAssetService.php')
            && !$this->fileContainsAny($abspath . 'core/Services/EditorJs/EditorJsAssetService.php', ['columns.umd.js', 'drawing-tool.umd.js', 'cropper-tune.umd.js'])
            && !$this->fileContainsAny($abspath . 'assets/js/editor-init.js', ['createEmbedConfig', 'createColumnsConfig']);
        $checks[] = $this->buildCheck(
            'Editor.js Alt-Embeds gehärtet',
            $editorAssetOk ? 'ok' : 'warning',
            $editorAssetOk
                ? 'Editor.js lädt keine nicht registrierten Columns-/Drawing-/Cropper-Bundles; aktive Embed-Blöcke laufen über die lokale, sanitizte Tool-Kette.'
                : 'Editor.js Alt-Bundles oder riskante Tool-Konfigurationen sind weiterhin aktiv.'
        );

        // Hoster-CDNs (z. B. Hostinger) mit unbekannten Edge-Adressen: ohne vertrauenswürdigen Proxy
        // teilen sich alle Besucher hinter derselben Edge-Adresse Rate-Limits und Sperren.
        // Nur die eigene Admin-Anfrage ist ein verlässliches Signal; Header-Statistiken fremder
        // Anfragen sind fälschbar und lösen deshalb keine Übernahme-Empfehlung aus.
        $currentProxyNetwork = \CMS\Services\TrustedProxyService::currentRequestCandidate();
        $loggedProxyNetworks = count(array_filter(
            \CMS\Services\TrustedProxyService::getCandidates(),
            static fn(array $candidate): bool => empty($candidate['trusted'])
        ));
        $checks[] = $this->buildCheck(
            'Proxy/CDN vor dem Server',
            $currentProxyNetwork === '' ? 'ok' : 'warning',
            $currentProxyNetwork !== ''
                ? 'Ihre eigene Anfrage kam über das nicht vertrauenswürdige Weiterleitungs-Netz ' . $currentProxyNetwork . '. Ist das das CDN bzw. der Proxy Ihres Hosters (z. B. Hostinger), unter Firewall → „Proxy / CDN & Client-IP“ übernehmen – sonst teilen sich Besucher Rate-Limits und Sperren.'
                : ($loggedProxyNetworks > 0
                    ? 'Die eigene Anfrage kam direkt bzw. über einen vertrauenswürdigen Proxy. ' . $loggedProxyNetworks . ' weitere Netz(e) mit Weiterleitungs-Headern protokolliert (unbestätigt, Header können gefälscht sein).'
                    : 'Die eigene Anfrage kam direkt bzw. über einen vertrauenswürdigen Proxy; Client-IPs werden korrekt ermittelt.')
        );

        return $checks;
    }

    /**
     * @return array{name:string, status:string, detail:string}
     */
    /**
     * Audit 4.3.6 FILES-10: Der elFinder-Connector ist seit 4.3.2 entfernt, seine Vorschaubilder liefert der Core nicht
     * mehr aus. Ein verbliebener Ordner `.elfinder` im Upload-Verzeichnis (ABSPATH/uploads oder ein abweichendes
     * UPLOAD_PATH) ist Altbestand und kann gelöscht werden.
     *
     * @param list<string> $uploadDirs
     * @return array<string, string>|null
     */
    private function buildLegacyElfinderCheck(array $uploadDirs): ?array
    {
        $seen = [];
        foreach ($uploadDirs as $uploadDir) {
            if ($uploadDir === '') {
                continue;
            }
            $directory = rtrim(str_replace('\\', '/', $uploadDir), '/') . '/.elfinder';
            if (isset($seen[$directory])) {
                continue;
            }
            $seen[$directory] = true;
            if (!is_dir($directory)) {
                continue;
            }
            $abspath = defined('ABSPATH') ? rtrim(str_replace('\\', '/', ABSPATH), '/') . '/' : '';
            $shown = $abspath !== '' && str_starts_with($directory, $abspath) ? substr($directory, strlen($abspath)) : $directory;

            return $this->buildCheck(
                'Altbestand uploads/.elfinder',
                'warning',
                'Der Ordner ' . $shown . ' stammt vom entfernten Dateimanager elFinder (vor 4.3.2) und wird nicht mehr verwendet. Ordner samt Inhalt löschen.'
            );
        }

        return null;
    }

    private function buildBackupCheck(): array
    {
        try {
            $overview = \CMS\Services\BackupService::getInstance()->getBackupOverview();
        } catch (\Throwable $e) {
            $this->logFailure('security.audit.backup_check_failed', 'Backup-Status konnte für das Sicherheits-Audit nicht ermittelt werden.', [
                'exception' => $e::class,
            ]);

            return $this->buildCheck(
                'Letztes Backup',
                'warning',
                'Backup-Status konnte nicht ermittelt werden – Backup-Verzeichnis (backups/ bzw. CMS_BACKUP_PATH) und dessen Schreib-/Leserechte prüfen.'
            );
        }

        $incompleteHint = $overview['incomplete'] > 0
            ? ' ' . $overview['incomplete'] . ' unvollständige(s) Backup(s) unter Werkzeuge → Backups prüfen bzw. löschen.'
            : '';
        $latest = $overview['latest'];

        if ($latest === null) {
            return $this->buildCheck(
                'Letztes Backup',
                'critical',
                'Kein vollständiges lokales Backup im Backup-Verzeichnis gefunden. Unter Werkzeuge → Backups ein Backup erstellen (externe Hoster-Backups kann das Audit nicht erkennen).' . $incompleteHint
            );
        }

        $timestamp = (int) $latest['timestamp'];
        $ageSeconds = $timestamp > 0 ? max(0, time() - $timestamp) : PHP_INT_MAX;
        $ageDays = intdiv($ageSeconds, 86400);
        $status = $ageSeconds <= 7 * 86400 ? 'ok' : ($ageSeconds <= 30 * 86400 ? 'warning' : 'critical');
        $ageLabel = match (true) {
            $timestamp <= 0 => 'mit unbekanntem Datum',
            $ageDays === 0 => 'vor weniger als 24 Stunden',
            $ageDays === 1 => 'vor 1 Tag',
            default => 'vor ' . $ageDays . ' Tagen',
        };

        return $this->buildCheck(
            'Letztes Backup',
            $status,
            sprintf(
                'Letztes Backup %s (%s%s); %d vollständige(s) lokale(s) Backup(s).%s',
                $ageLabel,
                $latest['type'] === 'full' ? 'Vollbackup' : 'Datenbank-Backup',
                $timestamp > 0 ? ', ' . date('d.m.Y H:i', $timestamp) : '',
                $overview['count'],
                $incompleteHint
            ) . ($status === 'ok' ? '' : ' Empfehlung: mindestens wöchentlich sichern.')
        );
    }

    /**
     * Backups im Webroot schützt nur .htaccess (Apache); nginx/IIS liefern sie ohne eigene Regel aus.
     *
     * @return array{name:string, status:string, detail:string}
     */
    private function buildBackupStorageCheck(): array
    {
        $name = 'Backup-Speicherort & Verschlüsselung';

        try {
            $storage = \CMS\Services\BackupService::getInstance()->getStorageStatus();
        } catch (\Throwable $e) {
            $this->logFailure('security.audit.backup_storage_check_failed', 'Backup-Speicherort konnte für das Sicherheits-Audit nicht ermittelt werden.', [
                'exception' => $e::class,
            ]);

            return $this->buildCheck($name, 'warning', 'Backup-Verzeichnis ist nicht nutzbar – CMS_BACKUP_PATH in config/app.php prüfen.');
        }

        $legacyHint = $storage['legacy_webroot_backups'] > 0
            ? ' ' . $storage['legacy_webroot_backups'] . ' Alt-Backup(s) liegen noch im bisherigen Verzeichnis backups/ des CMS – verschieben oder löschen.'
            : '';
        // Audit 4.3 F7-4: Arbeitsverzeichnisse abgebrochener Datei-Wiederherstellungen im CMS-Verzeichnis.
        $restoreLeftovers = (int) ($storage['restore_leftovers'] ?? 0);
        if ($restoreLeftovers > 0) {
            $legacyHint .= ' ' . $restoreLeftovers . ' Restore-Arbeitsverzeichnis(se) einer abgebrochenen Wiederherstellung liegen im CMS-Verzeichnis – prüfen und löschen (siehe Werkzeuge → Backups).';
        }

        if ($storage['encryption_enabled'] && $storage['weak_key']) {
            return $this->buildCheck($name, 'warning', 'Backup-Verschlüsselung ist aktiv, aber ohne sicheren Schlüssel (Platzhalter in config/app.php) – CMS_ENCRYPTION_KEY setzen.' . $legacyHint);
        }

        if ($storage['inside_webroot'] && !$storage['encryption_enabled']) {
            return $this->buildCheck($name, 'warning', 'Backups liegen unverschlüsselt im Webroot und sind nur per .htaccess geschützt (nginx/IIS ignorieren sie). CMS_BACKUP_PATH außerhalb des Webroots setzen oder unter Einstellungen → Backup-Einstellungen die Verschlüsselung aktivieren.' . $legacyHint);
        }

        if ($storage['inside_webroot'] && $storage['unencrypted_backups'] > 0) {
            return $this->buildCheck($name, 'warning', 'Neue Backups werden verschlüsselt, ' . $storage['unencrypted_backups'] . ' ältere(s) Backup(s) liegen aber unverschlüsselt im Webroot – unter Werkzeuge → Backups löschen oder außerhalb des Webroots verschieben.' . $legacyHint);
        }

        $keyHint = $storage['encryption_enabled'] ? ' (Schlüssel ' . $storage['key_id'] . ' getrennt von den Backups sichern)' : '';
        $detail = ($storage['inside_webroot']
                ? 'Backups liegen im Webroot, werden aber verschlüsselt' . $keyHint . '.'
                : 'Backups liegen außerhalb des Webroots' . ($storage['encryption_enabled'] ? ' und werden verschlüsselt' . $keyHint : '') . '.')
            . $legacyHint;

        return $this->buildCheck($name, $legacyHint === '' ? 'ok' : 'warning', $detail);
    }

    /**
     * 4.3.4 (Audit 4.2 AP-07): Liegen nach einem Schlüsselwechsel noch gespeicherte Geheimnisse (Einstellungen, TOTP,
     * Webhook-Geheimnisse) auf einem früheren Schlüssel, oder fehlt ein Schlüssel? Erst wenn alles auf dem aktuellen
     * Schlüssel liegt, kann CMS_ENCRYPTION_KEYS_PREVIOUS geleert werden.
     *
     * @return array{name:string, status:string, detail:string}
     */
    private function buildStoredSecretsKeyCheck(): array
    {
        $name = 'Gespeicherte Geheimnisse und Schlüsselring';

        try {
            $summary = \CMS\Services\Security\StoredSecretKeyReport::summarize((new \CMS\Services\Security\StoredSecretKeyReport())->collect());
        } catch (\Throwable $e) {
            $this->logFailure('security.audit.stored_secrets_check_failed', 'Schlüssel der gespeicherten Geheimnisse konnten für das Sicherheits-Audit nicht ermittelt werden.', [
                'exception' => $e::class,
            ]);

            return $this->buildCheck($name, 'warning', 'Schlüssel der gespeicherten Geheimnisse konnten nicht ermittelt werden – Protokoll prüfen.');
        }

        return $this->buildCheck($name, $summary['status'], $summary['detail']);
    }

    /**
     * 4.3.5 (Audit 4.2 AP-09.3 INFO-4): unterbrochener Core-Tausch (Tauschjournal) und Arbeitsverzeichnisse abgebrochener
     * Updates (`365cms_upd_stage_*`, `365cms_upd_backup_*`) älter als 6 Stunden; Bewertung wie die Zeile `update_swap` der
     * Vorprüfung. Rollback-Verzeichnisse können alte Plugin- oder Theme-Dateien enthalten.
     *
     * @return array{name:string, status:string, detail:string}
     */
    private function buildUpdateLeftoversCheck(): array
    {
        $name = 'Reste abgebrochener Updates';

        try {
            $row = \CMS\Ops\Preflight::updateSwapRow(is_file(\CMS\Services\UpdateService::swapJournalPath()), \CMS\Services\UpdateService::findUpdateWorkdirs());
        } catch (\Throwable $e) {
            $this->logFailure('security.audit.update_leftovers_check_failed', 'Reste abgebrochener Updates konnten für das Sicherheits-Audit nicht ermittelt werden.', [
                'exception' => $e::class,
            ]);

            return $this->buildCheck($name, 'warning', 'Reste abgebrochener Updates konnten nicht ermittelt werden – Protokoll prüfen.');
        }

        return match ($row['status']) {
            'blocked' => $this->buildCheck($name, 'critical', $row['instruction']),
            'warning' => $this->buildCheck($name, 'warning', $row['instruction']),
            default => $this->buildCheck($name, 'ok', 'Kein unterbrochener Core-Tausch und keine Arbeitsverzeichnisse abgebrochener Updates (365cms_upd_*), die älter als 6 Stunden sind.'),
        };
    }

    /**
     * Die Verdrahtung allein genügt nicht: Ohne `firewall_enabled = 1` kehrt
     * SecurityRuntimeService::handleRequest() vor Regeln und Request-Rate-Limit zurück.
     *
     * @return array{name:string, status:string, detail:string}
     */
    private function buildFirewallCheck(string $abspath): array
    {
        $name = 'Firewall Runtime aktiv';
        $wired = class_exists('\CMS\Services\SecurityRuntimeService')
            && $this->fileContains($abspath . 'core/Bootstrap.php', 'SecurityRuntimeService::getInstance()->handleRequest()');
        if (!$wired) {
            return $this->buildCheck($name, 'critical', 'Firewall ist nicht vollständig im Runtime-Pfad verdrahtet.');
        }

        try {
            $enabled = (\CMS\Services\OptionStore::getInstance()->get('firewall_enabled') ?? '0') === '1';
        } catch (\Throwable $e) {
            $this->logFailure('security.audit.firewall_state_failed', 'Firewall-Schalter konnte für das Sicherheits-Audit nicht gelesen werden.', [
                'exception' => $e::class,
            ]);

            return $this->buildCheck($name, 'warning', 'Firewall-Schalter konnte nicht gelesen werden – Einstellungen unter Einstellungen → Firewall prüfen.');
        }

        return $enabled
            ? $this->buildCheck($name, 'ok', 'Firewall ist aktiviert; Regeln und Request-Rate-Limit greifen im Bootstrap-Runtime-Pfad.')
            : $this->buildCheck($name, 'warning', 'Firewall ist deaktiviert: Firewall-Regeln und das Request-Rate-Limit greifen nicht. Unter Einstellungen → Firewall aktivieren; Login-Sperren bleiben unabhängig davon aktiv.');
    }

    /**
     * Ohne `antispam_enabled = 1` lässt AntispamService::evaluate() jede Einsendung durch;
     * aufgeführt werden nur die tatsächlich aktiven Einzelprüfungen. Geprüft werden die Kommentare und die integrierten
     * Formulare des Core (Formularmodul mit `FormSpamGuard`, seit 4.0 auch das Kontaktformular).
     *
     * @return array{name:string, status:string, detail:string}
     */
    private function buildAntispamCheck(string $abspath): array
    {
        $commentWired = class_exists('\CMS\Services\AntispamService')
            && $this->fileContains($abspath . 'core/Services/CommentService.php', 'AntispamService::getInstance()->evaluate')
            && $this->fileContains($abspath . 'themes/cms-default/blog-single.php', 'comment_hp')
            && $this->fileContains($abspath . 'themes/cms-default/blog-single.php', 'comment_started_at');
        $formsRuntime = $this->inspectFormsAntispamRuntime($abspath);

        if (!$commentWired || !$formsRuntime['ok']) {
            return $this->evaluateAntispamCheck($commentWired, $formsRuntime, [], false);
        }

        try {
            $settings = \CMS\Services\AntispamService::getInstance()->getSettings();
            $commentsEnabled = class_exists('\CMS\Services\CommentService')
                ? \CMS\Services\CommentService::getInstance()->areCommentsEnabledGlobally()
                : true;
        } catch (\Throwable $e) {
            $this->logFailure('security.audit.antispam_state_failed', 'AntiSpam-Einstellungen konnten für das Sicherheits-Audit nicht gelesen werden.', [
                'exception' => $e::class,
            ]);

            return $this->buildCheck('AntiSpam Runtime aktiv', 'warning', 'AntiSpam-Einstellungen konnten nicht gelesen werden – Einstellungen unter Einstellungen → Anti-Spam prüfen.');
        }

        return $this->evaluateAntispamCheck(true, $formsRuntime, $settings, $commentsEnabled);
    }

    /**
     * Bewertung der Zeile „AntiSpam Runtime aktiv“ aus Verdrahtung, Formularzustand und AntiSpam-Einstellungen.
     *
     * @param array{ok:bool,active:bool,unknown:bool,weak:list<string>,detail:string} $formsRuntime
     * @param array<string,mixed> $settings
     * @return array{name:string, status:string, detail:string}
     */
    private function evaluateAntispamCheck(bool $commentWired, array $formsRuntime, array $settings, bool $commentsEnabled): array
    {
        $name = 'AntiSpam Runtime aktiv';
        $formsDetail = $formsRuntime['detail'] !== '' ? ' ' . $formsRuntime['detail'] : '';

        if (!$commentWired || !$formsRuntime['ok']) {
            return $this->buildCheck(
                $name,
                'critical',
                ($commentWired
                    ? 'Kommentar-Runtime nutzt die zentrale AntiSpam-Auswertung.'
                    : 'Kommentar-Runtime ist nicht vollständig mit der zentralen AntiSpam-Auswertung verbunden.') . $formsDetail
            );
        }

        if (($settings['antispam_enabled'] ?? '0') !== '1') {
            $targets = array_values(array_filter([
                $commentsEnabled ? 'Kommentare' : '',
                $formsRuntime['active'] ? 'Formulare' : '',
            ]));

            if ($targets === []) {
                return $this->buildCheck($name, 'ok', 'AntiSpam ist deaktiviert; Kommentare sind global abgeschaltet und kein Formular ist aktiv.');
            }

            return $this->buildCheck(
                $name,
                'warning',
                'AntiSpam ist deaktiviert: ' . implode(' und ', $targets) . ' werden ohne die zentralen Regeln (Mindestzeit, User-Agent-, Link- und Blacklist-Prüfung) angenommen. Unter Einstellungen → Anti-Spam aktivieren.' . $formsDetail
            );
        }

        $minimumSeconds = max(0, min(60, (int) ($settings['antispam_min_time'] ?? 0)));
        $maxLinks = max(0, min(50, (int) ($settings['antispam_max_links'] ?? 0)));
        $activeRules = array_values(array_filter([
            ($settings['antispam_honeypot'] ?? '0') === '1' ? 'Honeypot' : '',
            $minimumSeconds > 0 ? 'Mindestzeit ' . $minimumSeconds . ' s' : '',
            ($settings['antispam_block_empty_ua'] ?? '0') === '1' ? 'User-Agent-Prüfung' : '',
            $maxLinks > 0 ? 'höchstens ' . $maxLinks . ' Links' : '',
            'Blacklist',
        ]));

        // Formulare mit Stufe niedrig erreichen die zentrale Auswertung nicht (FormSpamGuard::check() endet nach dem Honeypot).
        $lowForms = (int) ($formsRuntime['low'] ?? 0);
        $formCount = (int) ($formsRuntime['count'] ?? 0);
        $rulesList = ' (aktiv: ' . implode(', ', $activeRules) . ')';
        if ($lowForms > 0 && $lowForms >= $formCount) {
            $rulesDetail = 'Kommentare nutzen die zentrale AntiSpam-Auswertung' . $rulesList . ', Formulare mit Stufe niedrig nicht.';
        } elseif ($lowForms > 0) {
            // Kurz gehalten: bei schwachen Formularen steht dieser Satz hinter der Warnung und das Detail wird gekürzt.
            $rulesDetail = 'Kommentare und Formulare ab Stufe standard nutzen die zentrale AntiSpam-Auswertung' . $rulesList . '.';
        } else {
            $rulesDetail = 'Kommentare und Formulare nutzen die zentrale AntiSpam-Auswertung' . $rulesList . '.';
        }
        if ($formsRuntime['weak'] !== [] || $formsRuntime['unknown']) {
            // Der Grund der Warnung zuerst: das Detail wird auf MAX_CHECK_DETAIL_LENGTH gekürzt.
            return $this->buildCheck($name, 'warning', ltrim($formsDetail) . ' ' . $rulesDetail);
        }

        return $this->buildCheck($name, 'ok', $rulesDetail . $formsDetail);
    }

    private function fileContains(string $path, string $needle): bool
    {
        return $this->fileContainsAny($path, [$needle]);
    }

    /**
     * Spam-Schutz der integrierten Formulare (Formularmodul, auch das Kontaktformular): Verdrahtung
     * `FormFrontendController` → `FormSpamGuard::check()` → `AntispamService::evaluate()` und die Schutzstufe der aktiven
     * Formulare. Als schwach gilt ein aktives Formular mit Stufe „niedrig“ (nur Honeypot) oder ohne Rate-Limit.
     *
     * @param list<array<string,mixed>>|null $activeForms aktive Formulare (null: mit `$readActiveForms` bzw. aus dem Formularmodul lesen)
     * @param (\Closure(): list<array<string,mixed>>)|null $readActiveForms Leser der aktiven Formulare (null: readActiveFormsForAudit()
     *        mit FormService und der Einstellung `contact_form_key`); eine Ausnahme ergibt „unbekannt“
     * @return array{ok:bool,active:bool,unknown:bool,weak:list<string>,detail:string,count?:int,low?:int}
     */
    private function inspectFormsAntispamRuntime(string $abspath, ?array $activeForms = null, ?\Closure $readActiveForms = null): array
    {
        $result = static fn (bool $ok, bool $active, string $detail, array $weak = [], bool $unknown = false): array => [
            'ok' => $ok, 'active' => $active, 'unknown' => $unknown, 'weak' => $weak, 'detail' => $detail,
        ];

        $wired = $this->fileContains($abspath . 'core/Services/Forms/FormFrontendController.php', 'FormSpamGuard::check(')
            && $this->fileContains($abspath . 'core/Services/Forms/FormSpamGuard.php', 'AntispamService::getInstance()->evaluate')
            && $this->fileContains($abspath . 'core/Services/Forms/FormRenderer.php', 'FormSpamGuard::HONEYPOT_FIELD');
        if (!$wired) {
            return $result(false, true, 'Die integrierten Formulare sind nicht vollständig an den Formularschutz (FormSpamGuard) und die zentrale AntiSpam-Auswertung angebunden.');
        }

        if ($activeForms === null) {
            try {
                $activeForms = $readActiveForms !== null
                    ? $readActiveForms()
                    : $this->readActiveFormsForAudit(
                        \CMS\Services\Forms\FormService::getInstance(),
                        \CMS\Services\Forms\FormSettings::string('contact_form_key', \CMS\Services\Forms\FormService::CONTACT_FORM_KEY)
                    );
            } catch (\Throwable $e) {
                $this->logFailure('security.audit.forms_antispam_inspect_failed', 'Formulare konnten für das Sicherheits-Audit nicht gelesen werden.', [
                    'exception' => $e::class,
                ]);

                return $result(true, true, 'Aktive Formulare konnten nicht gelesen werden; Schutzstufen unter Formulare prüfen.', [], true);
            }
        }

        if ($activeForms === []) {
            return $result(true, false, 'Kein aktives Formular.');
        }

        $weak = [];
        $high = 0;
        $low = 0;
        $rateLimited = 0;
        foreach ($activeForms as $form) {
            $settings = is_array($form['settings'] ?? null) ? $form['settings'] : [];
            $level = (string) ($settings['antispam_level'] ?? 'standard');
            $title = trim((string) ($form['title'] ?? $form['form_key'] ?? ''));
            $title = $title !== '' ? $title : '#' . (int) ($form['id'] ?? 0);
            // FormSpamGuard::check(): Stufe niedrig endet nach dem Honeypot (keine Mindestzeit, kein Rate-Limit, keine
            // zentrale AntiSpam-Auswertung); das Rate-Limit greift nur ab Stufe standard und mit einem Wert über 0.
            if ($level === 'low') {
                $weak[] = $title . ' (Stufe niedrig: nur Honeypot)';
                $low++;
            } elseif ((int) ($settings['rate_limit'] ?? 5) <= 0) {
                $weak[] = $title . ' (ohne Rate-Limit)';
            } else {
                $rateLimited++;
            }
            if ($level === 'high') {
                $high++;
            }
        }

        $count = count($activeForms);
        $minimum = 'Mindestzeit ' . \CMS\Services\Forms\FormSpamGuard::MIN_SECONDS . ' s';
        $captcha = $high > 0 ? '; Captcha bei ' . $high . ' mit Stufe hoch' : '';
        // Nur der eigene Schutz der Formulare: ob die zentralen AntiSpam-Regeln greifen, sagt evaluateAntispamCheck().
        // Schutz je Formularzahl statt pauschal, sobald nicht jedes Formular Mindestzeit und Rate-Limit hat.
        $detail = $count . ($count === 1 ? ' aktives Formular' : ' aktive Formulare') . ' mit eigenem Schutz';
        if ($weak === []) {
            $detail .= ' (Honeypot, ' . $minimum . ', Rate-Limit' . $captcha . ').';
        } elseif ($count === 1) {
            $detail .= ': ' . ($low > 0 ? 'nur Honeypot' : 'Honeypot, ' . $minimum . ', ohne Rate-Limit' . $captcha) . '.';
        } else {
            $detail .= ': Honeypot bei allen, ' . $minimum . ' bei ' . ($count - $low) . ', Rate-Limit bei ' . $rateLimited . $captcha . '.';
        }
        if ($weak !== []) {
            $shown = array_slice($weak, 0, 3);
            $detail .= ' Schwach geschützt: ' . implode(', ', $shown) . (count($weak) > 3 ? ' und ' . (count($weak) - 3) . ' weitere' : '')
                . '. Schutzstufe unter Formulare → Einstellungen anheben.';
        }

        return $result(true, true, $detail, $weak) + ['count' => $count, 'low' => $low];
    }

    /**
     * Aktive Formulare für die Audit-Zeile, nur lesend. Das eingebaute Kontaktformular legt FormService::ensureContactForm()
     * erst beim ersten Aufruf von `/kontakt` bzw. `/contact` oder der Formularverwaltung an; die Adressen sind aber immer
     * geroutet und nehmen Einsendungen an. Fehlt die Zeile `kontakt` und ist kein aktives Formular mit dem Schlüssel aus
     * `contact_form_key` vorhanden, zählt das eingebaute Kontaktformular mit seinen Standardeinstellungen (Stufe standard,
     * Rate-Limit 5) deshalb als aktiv – ohne es anzulegen.
     *
     * @param object $forms FormService oder ein Ersatz mit isAvailable(), list() und findByKey()
     * @return list<array<string,mixed>>
     */
    private function readActiveFormsForAudit(object $forms, string $contactKey): array
    {
        if (!$forms->isAvailable()) {
            return [];
        }

        $activeForms = array_values($forms->list(['status' => \CMS\Services\Forms\FormService::STATUS_ACTIVE], 0, 500));
        foreach ($activeForms as $form) {
            if ((string) ($form['form_key'] ?? '') === $contactKey) {
                return $activeForms;
            }
        }
        if ($forms->findByKey(\CMS\Services\Forms\FormService::CONTACT_FORM_KEY) !== null) {
            return $activeForms;
        }

        $definition = \CMS\Services\Forms\FormService::defaultContactDefinition();
        $activeForms[] = [
            'id' => 0,
            'form_key' => \CMS\Services\Forms\FormService::CONTACT_FORM_KEY,
            'title' => $definition['title'],
            'status' => \CMS\Services\Forms\FormService::STATUS_ACTIVE,
            'is_builtin' => 1,
            'settings' => \CMS\Services\Forms\FormService::normalizeSettings($definition['settings']),
        ];

        return $activeForms;
    }

    /** @param array<int,string> $needles */
    private function fileContainsAny(string $path, array $needles): bool
    {
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }

        $content = file_get_contents($path, false, null, 0, self::MAX_HTACCESS_BYTES);
        if (!is_string($content) || $content === '') {
            return false;
        }

        foreach ($needles as $needle) {
            if ($needle !== '' && str_contains($content, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function inspectHtaccessHeaders(string $abspath): array
    {
        $path = $abspath . '.htaccess';
        $content = '';

        if (is_file($path) && is_readable($path)) {
            $warning = null;
            set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
                $warning = $message;
                return true;
            });

            try {
                $rawContent = file_get_contents($path, false, null, 0, self::MAX_HTACCESS_BYTES + 1);
            } finally {
                restore_error_handler();
            }

            if (is_string($rawContent)) {
                if (strlen($rawContent) > self::MAX_HTACCESS_BYTES) {
                    $this->logFailure('security.audit.htaccess_limit', '.htaccess-Prüfung auf maximale Dateigröße begrenzt.', [
                        'path' => '.htaccess',
                        'max_bytes' => self::MAX_HTACCESS_BYTES,
                    ]);
                    $rawContent = substr($rawContent, 0, self::MAX_HTACCESS_BYTES);
                }

                $content = $rawContent;
            } elseif ($warning !== null) {
                $this->logFailure('security.audit.htaccess_read_failed', '.htaccess konnte für das Sicherheits-Audit nicht gelesen werden.', [
                    'path' => '.htaccess',
                ]);
            }
        }

        $normalizedContent = preg_replace('/^\s*#.*$/m', '', $content) ?: $content;

        return [
            'exists' => $content !== '',
            'csp_setifempty' => preg_match('/Header\s+always\s+setifempty\s+Content-Security-Policy\b/i', $normalizedContent) === 1,
            // 4.5.1: LiteSpeed sendet aus `setifempty` eine Kopfzeile dieses Namens, deshalb nur in `<IfModule !LiteSpeed>`.
            'setifempty_scoped' => (new \CMS\Services\WebServer\HtaccessInspector())->unscopedSetIfEmpty($content) === [],
            'csp_has_unsafe_inline' => str_contains($normalizedContent, "'unsafe-inline'"),
            'csp_has_unsafe_eval' => str_contains($normalizedContent, "'unsafe-eval'"),
            'report_only_present' => preg_match('/Header\s+always\s+set(?:ifempty)?\s+Content-Security-Policy-Report-Only\b/i', $normalizedContent) === 1,
            'trusted_types_present' => stripos($normalizedContent, 'trusted-types') !== false,
            'hsts_include_subdomains' => stripos($normalizedContent, 'includeSubDomains') !== false,
            'hsts_preload' => stripos($normalizedContent, 'preload') !== false,
            'proxy_https_detection' => stripos($normalizedContent, 'X-Forwarded-Proto') !== false,
        ];
    }

    private function canAccess(): bool
    {
        return class_exists('\CMS\Auth')
            && \CMS\Auth::instance()->isAdmin()
            && \CMS\Auth::instance()->hasCapability('manage_settings');
    }

    /**
     * @return array{passed:int, warning:int, critical:int, total:int}
     */
    private function summarizeChecks(array $checks): array
    {
        $summary = ['passed' => 0, 'warning' => 0, 'critical' => 0, 'total' => count($checks)];

        foreach ($checks as $check) {
            $status = (string) ($check['status'] ?? 'warning');
            if ($status === 'ok') {
                $summary['passed']++;
            } elseif ($status === 'critical') {
                $summary['critical']++;
            } else {
                $summary['warning']++;
            }
        }

        return $summary;
    }

    /**
     * @return array<int, array<string, scalar|null>>
     */
    private function fetchRecentAuditLog(): array
    {
        try {
            $rows = $this->db->get_results(
                "SELECT created_at, action, user_id, description, category, severity, ip_address, metadata
                 FROM {$this->prefix}audit_log
                 WHERE category IN (?, ?)
                 ORDER BY created_at DESC
                 LIMIT " . self::MAX_AUDIT_LOG_ROWS,
                $this->getAuditLogCategories()
            ) ?: [];

            return array_map(fn (mixed $row): array => $this->normalizeAuditLogRow($row), $rows);
        } catch (\Throwable $e) {
            $this->logFailure('security.audit.log_fetch_failed', 'Audit-Log konnte für das Sicherheits-Audit nicht geladen werden.', [
                'exception' => $e::class,
            ]);

            return [];
        }
    }

    /**
     * @return array<string, scalar|null|list<array{name: string, before: string, after: string}>>
     */
    private function normalizeAuditLogRow(mixed $row): array
    {
        $data = is_object($row) ? get_object_vars($row) : (is_array($row) ? $row : []);
        $metadataPreview = '';

        if (!empty($data['metadata']) && is_string($data['metadata'])) {
            $metadataPreview = $this->truncateText($this->sanitizeAuditText($data['metadata']), self::MAX_AUDIT_DETAIL_LENGTH);
        }

        $details = $this->sanitizeAuditText((string) ($data['description'] ?? ''));
        if ($details === '' && $metadataPreview !== '') {
            $details = $metadataPreview;
        }

        return [
            'created_at' => (string) ($data['created_at'] ?? ''),
            'action' => $this->truncateText((string) ($data['action'] ?? ''), 120),
            'user_id' => isset($data['user_id']) ? (int) $data['user_id'] : null,
            'details' => $this->truncateText($details, self::MAX_AUDIT_DETAIL_LENGTH),
            'category' => $this->truncateText((string) ($data['category'] ?? ''), 40),
            'severity' => $this->truncateText((string) ($data['severity'] ?? ''), 20),
            'ip_address' => $this->maskIpAddress((string) ($data['ip_address'] ?? '')),
            'changes' => $this->auditChanges((string) ($data['metadata'] ?? '')),
        ];
    }

    /**
     * Stand vor und nach einer Änderung, je geänderter Angabe eine Zeile (4.6.1). Leer, wenn der Eintrag beides nicht nennt.
     *
     * @return list<array{name: string, before: string, after: string}>
     */
    private function auditChanges(string $metadata): array
    {
        $data = str_contains($metadata, '"before"') || str_contains($metadata, '"after"') ? json_decode($metadata, true) : null;
        if (!is_array($data)) {
            return [];
        }
        $states = [$data['before'] ?? null, $data['after'] ?? null];
        $named = array_all($states, static fn (mixed $state): bool => $state === null || (is_array($state) && $state !== [] && !array_is_list($state))) && $states !== [null, null];
        $changes = [];
        foreach ($named ? array_keys(($states[0] ?? []) + ($states[1] ?? [])) : [''] as $name) {
            [$before, $after] = $named ? [$states[0][$name] ?? null, $states[1][$name] ?? null] : $states;
            if ($before !== $after) {
                $changes[] = ['name' => $this->truncateText((string) $name, 60), 'before' => $this->auditValue($before), 'after' => $this->auditValue($after)];
            }
        }

        return array_slice($changes, 0, 30);
    }

    private function auditValue(mixed $value): string
    {
        $text = match (true) {
            $value === null, $value === '', $value === [] => '–',
            is_bool($value) => $value ? 'ja' : 'nein',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        };

        return $this->truncateText($this->sanitizeAuditText($text), self::MAX_AUDIT_DETAIL_LENGTH);
    }

    /**
     * @return array{name:string, status:string, detail:string}
     */
    private function buildCheck(string $name, string $status, string $detail): array
    {
        if (!in_array($status, ['ok', 'warning', 'critical'], true)) {
            $status = 'warning';
        }

        return [
            'name' => $this->truncateText($name, self::MAX_CHECK_NAME_LENGTH),
            'status' => $status,
            'detail' => $this->truncateText($detail, self::MAX_CHECK_DETAIL_LENGTH),
        ];
    }

    private function truncateText(string $text, int $maxLength): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return $text;
        }

        return cms_truncate_text($text, $maxLength);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function logFailure(string $action, string $message, array $context = []): void
    {
        $sanitizedContext = $this->sanitizeAuditContext($context);

        Logger::instance()->withChannel('admin.security-audit')->warning($message, $sanitizedContext);
        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            $action,
            $message,
            'security_audit',
            null,
            $sanitizedContext,
            'warning'
        );
    }

    /**
     * @return array<int,string>
     */
    private function getAuditLogCategories(): array
    {
        return [AuditLogger::CAT_SECURITY, AuditLogger::CAT_AUTH];
    }

    /**
     * @return array<int, array{name:string,status:string,detail:string}>
     */
    private function buildConfigPermissionChecks(string $abspath): array
    {
        $checks = [];

        $configFiles = [
            ['label' => 'config.php', 'path' => $abspath . 'config.php', 'required' => true],
            ['label' => 'config/app.php', 'path' => $abspath . 'config/app.php', 'required' => false],
        ];

        foreach ($configFiles as $configFile) {
            $path = (string) ($configFile['path'] ?? '');
            $label = (string) ($configFile['label'] ?? basename($path));
            $required = !empty($configFile['required']);

            if (!is_file($path)) {
                if ($required) {
                    $checks[] = $this->buildCheck(
                        $label . ' vorhanden',
                        'critical',
                        $label . ' fehlt oder ist nicht lesbar.'
                    );
                }

                continue;
            }

            $mode = @fileperms($path);
            if (!is_int($mode)) {
                $checks[] = $this->buildCheck($label . ' Berechtigungen', 'warning', 'Dateiberechtigungen von ' . $label . ' konnten nicht gelesen werden.');
                continue;
            }

            // Entscheidend ist, dass Gruppe/Welt nicht schreiben dürfen – schreibgeschützte Modi (0444/0440/0400) sind ebenfalls sicher.
            $perms = sprintf('%04o', $mode & 0o7777);
            $configOk = ($mode & 0o022) === 0;
            $checks[] = $this->buildCheck(
                $label . ' Berechtigungen (' . $perms . ')',
                $configOk ? 'ok' : 'warning',
                $configOk
                    ? 'Dateiberechtigungen sind korrekt.'
                    : ($label . ' ist für Gruppe oder alle beschreibbar (empfohlen: 640, 600 oder 644).')
            );
        }

        return $checks;
    }

    /**
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private function sanitizeAuditContext(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($value)) {
                $context[$key] = $this->sanitizeAuditText($value);
            } elseif (is_array($value)) {
                $context[$key] = $this->sanitizeAuditContext($value);
            }
        }

        return $context;
    }

    private function sanitizeAuditText(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if ($value === '') {
            return '';
        }

        $value = preg_replace('/([A-Z0-9._%+-])[A-Z0-9._%+-]*@([A-Z0-9.-]+\.[A-Z]{2,})/iu', '$1***@$2', $value) ?? $value;
        $value = preg_replace('/\b(\d{1,3}\.\d{1,3}\.)(\d{1,3})\.(\d{1,3})\b/', '$1***.***', $value) ?? $value;

        return $this->truncateText($value, self::MAX_AUDIT_DETAIL_LENGTH);
    }

    private function maskIpAddress(string $ipAddress): string
    {
        $ipAddress = trim($ipAddress);
        if ($ipAddress === '') {
            return '';
        }

        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ipAddress);
            if (count($parts) === 4) {
                return $parts[0] . '.' . $parts[1] . '.***.***';
            }
        }

        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $segments = explode(':', $ipAddress);
            if (count($segments) > 2) {
                return implode(':', array_slice($segments, 0, 2)) . ':****:****';
            }
        }

        return $this->truncateText($ipAddress, 45);
    }
}
