<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Hooks;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Quellen mit Ereignis (4.3.0, W3.3): verbinden die Hooks von Cron, Sicherung, Offsite, Update, Schema und Webhooks
 * mit `AlertService::raise()` und `resolve()`.
 *
 * | Hook | Alarm | Entwarnung |
 * |---|---|---|
 * | `cms_cron_run_finished` (`task`, `success`) | `cron.failed:<task>` (error) | nächster erfolgreicher Lauf |
 * | `cms_cron_ran_as_root` (`task`, Quelle) / `cms_cron_ran_as_user` (Benutzer) | `cron.as_root` (warning, Audit 4.3.6 UPD-04) | nächster Lauf als anderer Benutzer |
 * | `cms_cron_callback_failed` (`hook`, Klasse) / `cms_cron_hook_finished` (`hook`, Anzahl) | `cron.callback_failed:<hook>` (warning) | Lauf des Hooks ohne Fehler |
 * | `cms_backup_failed` (`typ`, Fehlercode) / `cms_backup_created` (Name, `typ`) | `backup.failed:<typ>` (error) | nächste Sicherung des Typs |
 * | `cms_backup_verified` (Name, bestanden; 4.4.0) | `backup.verify_failed` (error) | nächste bestandene Prüfung |
 * | `cms_backup_offsite_failed` / `cms_backup_offsite_uploaded` | `offsite.failed` (error) | nächster Upload |
 * | `cms_update_core_checked` (Ergebnis) | `update.critical` (critical) | kein kritisches Update mehr angeboten |
 * | `cms_update_install_failed` (Aktion, Typ) / `cms_update_installed` (Typ, Name, Version) | `update.failed` (error) | nächste Installation |
 * | `cms_schema_update_failed` (Klasse) / `cms_schema_updated` (von, nach) | `schema.failed` (critical) | erfolgreicher Lauf |
 * | `cms_webhook_endpoint_disabled` (ID, Grund) / `cms_webhook_endpoint_enabled`, `cms_webhook_endpoint_deleted` (ID) | `webhook.endpoint_disabled:<id>` (warning) | Empfänger wieder aktiv oder gelöscht |
 *
 * Dazu entwarnen die Ereignisse die Prüfer (W3.4) sofort: jeder Cron-Lauf `cron.stale`, jede Sicherung `backup.stale`,
 * ein gelungenes Datenbank-Update `schema.pending`.
 *
 * Die Listener werfen nie. Fehlt `alert_state` noch (Datenbank-Update auf v28 steht aus), tun sie nichts.
 */
final class EventSources
{
    /** @var \Closure(): AlertService */
    private readonly \Closure $service;

    /** @param (\Closure(): AlertService)|null $service Standard: `AlertService::instance()` beim ersten Ereignis */
    public function __construct(?\Closure $service = null)
    {
        $this->service = $service ?? static fn (): AlertService => AlertService::instance();
    }

    public static function register(?self $sources = null): void
    {
        $sources ??= new self();
        Hooks::addAction('cms_cron_run_finished', $sources->cronRunFinished(...));
        Hooks::addAction('cms_cron_ran_as_root', $sources->cronRanAsRoot(...));
        Hooks::addAction('cms_cron_ran_as_user', $sources->cronRanAsUser(...));
        Hooks::addAction('cms_cron_callback_failed', $sources->cronCallbackFailed(...));
        Hooks::addAction('cms_cron_hook_finished', $sources->cronHookFinished(...));
        Hooks::addAction('cms_backup_failed', $sources->backupFailed(...));
        Hooks::addAction('cms_backup_created', $sources->backupCreated(...));
        Hooks::addAction('cms_backup_verified', $sources->backupVerified(...));
        Hooks::addAction('cms_backup_offsite_failed', $sources->offsiteFailed(...));
        Hooks::addAction('cms_backup_offsite_uploaded', $sources->offsiteUploaded(...));
        Hooks::addAction('cms_update_core_checked', $sources->coreUpdateChecked(...));
        Hooks::addAction('cms_update_install_failed', $sources->updateInstallFailed(...));
        Hooks::addAction('cms_update_installed', $sources->updateInstalled(...));
        Hooks::addAction('cms_schema_update_failed', $sources->schemaUpdateFailed(...));
        Hooks::addAction('cms_schema_updated', $sources->schemaUpdated(...));
        Hooks::addAction('cms_webhook_endpoint_disabled', $sources->webhookEndpointDisabled(...));
        Hooks::addAction('cms_webhook_endpoint_enabled', $sources->webhookEndpointBack(...));
        Hooks::addAction('cms_webhook_endpoint_deleted', $sources->webhookEndpointBack(...));
        Hooks::addAction('cms_api_client_rejected', $sources->apiClientRejected(...));
        Hooks::addAction('cms_api_client_changed', $sources->apiClientChanged(...));
    }

    public function cronRunFinished(mixed $task = '', mixed $success = false): void
    {
        // W3.4: jeder Lauf zeigt, dass der Cron wieder läuft.
        $this->resolve(CronStaleCheck::KEY, 'Der Cron läuft wieder.');
        $task = self::part($task, 'all');
        if ($success === true) {
            $this->resolve('cron.failed:' . $task, 'Der Cron-Lauf „' . $task . '“ ist wieder erfolgreich gelaufen.');

            return;
        }
        $this->raise(new Alert(
            'cron.failed:' . $task,
            'cron',
            'error',
            'Cron-Lauf „' . $task . '“ fehlgeschlagen',
            'Der Cron-Lauf „' . $task . '“ ist mit einem Fehler beendet worden. Details stehen im Log-Kanal „cron“ und unter Website-Zustand → Cron-Job-Status.',
            ['task' => $task]
        ));
    }

    /** Audit 4.3.6 UPD-04: Cron als root gestartet (`cron.php` weist das auf der Konsole seit 4.4.0 ab, Ausnahme CMS_CRON_ALLOW_ROOT). */
    public function cronRanAsRoot(mixed $task = '', mixed $source = ''): void
    {
        $this->raise(new Alert(
            'cron.as_root',
            'cron',
            'warning',
            'Cron läuft als root',
            'Der Cron („' . self::part($task, 'all') . '“, ' . self::part($source, 'cron') . ') ist als root gelaufen. Neue Dateien in cache/, '
            . 'Sicherungen und Logs gehören dann root und sind für PHP im Webserver nicht mehr schreibbar. Den Cron in der Crontab des '
            . 'Webserver-Benutzers eintragen (crontab -u <Webserver-Benutzer> -e) und root-eigene Dateien zurückgeben. Seit 4.4.0 weist '
            . 'cron.php den Aufruf als root ab (Ausnahme: Konstante CMS_CRON_ALLOW_ROOT).',
            ['task' => self::part($task, 'all'), 'source' => self::part($source, 'cron')]
        ));
    }

    public function cronRanAsUser(mixed $user = ''): void
    {
        $this->resolve('cron.as_root', 'Der Cron läuft wieder als ' . self::part($user, 'anderer Benutzer') . '.');
    }

    public function cronCallbackFailed(mixed $hook = '', mixed $exceptionClass = ''): void
    {
        $hook = self::part($hook, 'unknown');
        $this->raise(new Alert(
            'cron.callback_failed:' . $hook,
            'cron',
            'warning',
            'Cron-Aufgabe in „' . $hook . '“ fehlgeschlagen',
            'Ein Listener des Cron-Hooks „' . $hook . '“ hat eine Ausnahme geworfen; die übrigen Listener sind weitergelaufen. Details stehen im Log-Kanal „cron“.',
            ['hook' => $hook, 'exception' => self::className($exceptionClass)]
        ));
    }

    public function cronHookFinished(mixed $hook = '', mixed $failed = 0): void
    {
        if ((int) $failed === 0) {
            $hook = self::part($hook, 'unknown');
            $this->resolve('cron.callback_failed:' . $hook, 'Der Cron-Hook „' . $hook . '“ ist ohne Fehler gelaufen.');
        }
    }

    public function backupFailed(mixed $type = '', mixed $errorCode = ''): void
    {
        $type = self::part($type, 'unknown');
        $this->raise(new Alert(
            'backup.failed:' . $type,
            'backup',
            'error',
            'Sicherung „' . $type . '“ fehlgeschlagen',
            'Die Sicherung vom Typ „' . $type . '“ ist gescheitert (Fehlercode ' . self::part($errorCode, 'failed') . '). Details stehen unter Werkzeuge → Backups und im Log-Kanal „backup“.',
            ['type' => $type, 'error_code' => self::part($errorCode, 'failed')]
        ));
    }

    /** Ohne Typ (Aufruf wie vor 4.3.0) ist der Schlüssel `backup.failed:` ungültig; `resolve()` tut dann nichts. */
    public function backupCreated(mixed $backupName = '', mixed $type = ''): void
    {
        $type = self::part($type, '');
        $this->resolve('backup.failed:' . $type, 'Die Sicherung vom Typ „' . $type . '“ ist wieder gelungen.');
        $this->resolve(BackupStaleCheck::KEY, 'Es gibt wieder eine aktuelle Sicherung.');
        // 4.4.0: Eine Vollsicherung enthält die Datenbank und deckt deren Zeitplan mit ab.
        foreach ($type === 'full' ? ['full', 'database'] : [$type] as $covered) {
            $this->resolve(BackupStaleCheck::KEY . ':' . $covered, 'Es gibt wieder eine aktuelle Sicherung.');
        }
    }

    /** 4.4.0: wöchentliche Prüfung des Zeitplans mit Probe-Wiederherstellung. */
    public function backupVerified(mixed $backupName = '', mixed $passed = false): void
    {
        if ($passed === true) {
            $this->resolve('backup.verify_failed', 'Die wöchentliche Prüfung einer Sicherung ist wieder bestanden.');

            return;
        }
        $this->raise(new Alert(
            'backup.verify_failed',
            'backup',
            'error',
            'Sicherung nicht einspielbar',
            'Die wöchentliche Prüfung einer geplanten Sicherung ist gescheitert. Unter Werkzeuge → Backups die Sicherung prüfen und eine neue erstellen; Details stehen im Log-Kanal „backup“.',
            ['backup' => self::part($backupName, 'unknown')]
        ));
    }

    public function offsiteFailed(mixed $backupName = '', mixed $error = ''): void
    {
        $this->raise(new Alert(
            'offsite.failed',
            'offsite',
            'error',
            'Offsite-Kopie fehlgeschlagen',
            'Eine Sicherung konnte nicht an das Offsite-Ziel übertragen werden. Der tägliche Cron versucht es erneut; Details stehen unter Werkzeuge → Backups und im Log-Kanal „backup.offsite“.',
            ['backup' => self::part($backupName, 'unknown')]
        ));
    }

    public function offsiteUploaded(mixed $backupName = '', mixed $bytes = 0): void
    {
        $this->resolve('offsite.failed', 'Die Offsite-Kopie ist wieder gelungen.');
    }

    /** @param mixed $result Ergebnis von `UpdateService::checkCoreUpdates()` nach einer frischen Abfrage */
    public function coreUpdateChecked(mixed $result = []): void
    {
        if (!is_array($result)) {
            return;
        }
        if (empty($result['update_available']) || empty($result['critical'])) {
            $this->resolve('update.critical', 'Es wird kein kritisches Core-Update mehr angeboten.');

            return;
        }
        $latest = self::version($result['latest_version'] ?? '');
        $current = self::version($result['current_version'] ?? '');
        $this->raise(new Alert(
            'update.critical',
            'update',
            'critical',
            'Kritisches Core-Update ' . $latest . ' verfügbar',
            'Für 365CMS ist ein als kritisch markiertes Update auf Version ' . $latest . ' verfügbar (installiert: ' . $current . '). Bitte zeitnah unter Updates installieren.',
            ['latest_version' => $latest, 'current_version' => $current]
        ));
    }

    public function updateInstallFailed(mixed $action = '', mixed $type = ''): void
    {
        $type = self::part($type, 'unknown');
        $this->raise(new Alert(
            'update.failed',
            'update',
            'error',
            'Update-Installation fehlgeschlagen',
            'Die Installation eines Updates (' . $type . ') ist gescheitert. Details stehen im Audit-Log (' . self::part($action, 'updates.install.failed') . ') und im Log-Kanal „updates.service“.',
            ['type' => $type, 'action' => self::part($action, 'updates.install.failed')]
        ));
    }

    public function updateInstalled(mixed $type = '', mixed $name = '', mixed $version = ''): void
    {
        $this->resolve('update.failed', 'Die nächste Update-Installation ist gelungen.');
    }

    public function schemaUpdateFailed(mixed $exceptionClass = ''): void
    {
        $this->raise(new Alert(
            'schema.failed',
            'schema',
            'critical',
            'Datenbank-Update fehlgeschlagen',
            'Das Datenbank-Update ist gescheitert; die Installation läuft mit einem älteren Schema. Details stehen im Audit-Log (system.schema.update_failed). Das Update lässt sich unter Updates oder mit „php cli.php db:upgrade“ erneut starten.',
            ['exception' => self::className($exceptionClass)]
        ));
    }

    public function schemaUpdated(mixed $from = '', mixed $to = ''): void
    {
        $this->resolve('schema.failed', 'Das Datenbank-Update ist gelungen.');
        $this->resolve(SchemaPendingCheck::KEY, 'Das Datenbank-Schema ist aktuell.');
    }

    public function webhookEndpointDisabled(mixed $id = 0, mixed $reason = ''): void
    {
        $id = (int) $id;
        if ($id <= 0) {
            return;
        }
        $this->raise(new Alert(
            'webhook.endpoint_disabled:' . $id,
            'webhook',
            'warning',
            'Webhook-Empfänger #' . $id . ' abgeschaltet',
            'Der Webhook-Empfänger #' . $id . ' wurde nach wiederholten Fehlschlägen abgeschaltet; offene Zustellungen wurden aufgegeben. Unter Einstellungen → Webhooks lässt er sich prüfen und wieder einschalten.',
            ['endpoint_id' => $id, 'reason' => mb_substr(trim((string) (is_scalar($reason) ? $reason : '')), 0, 120)]
        ));
    }

    public function webhookEndpointBack(mixed $id = 0): void
    {
        $id = (int) $id;
        $this->resolve('webhook.endpoint_disabled:' . $id, 'Der Webhook-Empfänger #' . $id . ' ist wieder aktiv oder wurde entfernt.');
    }

    /** Verwaltete API (4.4.0, V44-04): gesperrter Client wird weiter benutzt, Geheimnisse werden durchprobiert. */
    public function apiClientRejected(mixed $id = 0, mixed $reason = ''): void
    {
        $id = (int) $id;
        $reasons = [
            'revoked' => 'Eine widerrufene Integration wird weiter benutzt.',
            'expired' => 'Eine abgelaufene Integration wird weiter benutzt.',
            'paused' => 'Eine abgeschaltete Integration wird weiter benutzt.',
            'ip' => 'Die Zugangsdaten werden von einer nicht erlaubten IP-Adresse aus benutzt.',
            'wrong_kind' => 'Die Zugangsdaten werden auf dem falschen Weg benutzt.',
            'wrong_secret' => 'Für eine Integration kommen gehäuft falsche Geheimnisse an.',
            'too_many_failures' => 'Von einer IP-Adresse kommen so viele fehlgeschlagene Anmeldungen, dass sie vorübergehend gesperrt ist.',
        ];
        if (!is_string($reason) || !isset($reasons[$reason])) {
            return;
        }
        $this->raise(new Alert(
            $id > 0 ? 'api.client:' . $id : 'api.login_failures',
            'security',
            'warning',
            $id > 0 ? 'API-Integration #' . $id . ' abgelehnt' : 'Fehlgeschlagene Anmeldungen an der API',
            $reasons[$reason] . ' Einzelheiten stehen unter Einstellungen → API-Integrationen.',
            ['client_id' => $id, 'reason' => $reason]
        ));
    }

    public function apiClientChanged(mixed $id = 0): void
    {
        $this->resolve('api.client:' . (int) $id, 'Die API-Integration #' . (int) $id . ' wurde bearbeitet.');
    }

    private function raise(Alert $alert): void
    {
        $service = $this->service();
        $service?->raise($alert);
    }

    private function resolve(string $key, string $message): void
    {
        $service = $this->service();
        $service?->resolve($key, $message);
    }

    private function service(): ?AlertService
    {
        try {
            $service = ($this->service)();

            return $service->available() ? $service : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Schlüsselteil: klein, nur `a-z0-9_.-`, höchstens 60 Zeichen. */
    private static function part(mixed $value, string $fallback): string
    {
        $value = is_scalar($value) ? strtolower(trim((string) $value)) : '';
        $value = trim((string) preg_replace('/[^a-z0-9_.-]+/', '_', $value), '_');

        return $value !== '' ? substr($value, 0, 60) : $fallback;
    }

    private static function className(mixed $value): string
    {
        $value = is_string($value) ? $value : '';

        return preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]{0,150}\z/', $value) === 1 ? $value : 'unknown';
    }

    private static function version(mixed $value): string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return preg_match('/^v?\d+(?:\.\d+){0,3}(?:-[0-9A-Za-z.]{1,20})?\z/', $value) === 1 ? ltrim($value, 'v') : 'unbekannt';
    }
}
