<?php
/**
 * Meldung neuer Einsendungen der Upload-Seite (4.5.2) an die in den Einstellungen gewählten Konten: Mitteilung in der Verwaltung und E-Mail,
 * höchstens einmal je Viertelstunde und für alle inzwischen eingegangenen Einsendungen zusammen.
 *
 * Die Meldung nennt nur Zahlen, keine Namen, Nachrichten oder Dateien. Empfänger sind nie frei eingetragene Adressen, sondern aktive Konten mit dem
 * Recht `uploads.inbox`; geprüft wird unmittelbar vor dem Versand.
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

use CMS\Database;
use CMS\Logger;
use CMS\Services\Content\ContentLock;
use CMS\Services\MailQueueService;
use CMS\Services\MailService;
use CMS\Services\NotificationService;
use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

final class UploadNotifier
{
    /** JSON: `at` Zeitpunkt der letzten Meldung, `last_id` letzte gemeldete Einsendung */
    public const OPTION = 'public_uploads_notified';
    public const INTERVAL = 900;
    private const LOCK = 'upload:notify';

    /** @param (\Closure(string, string, string): bool)|null $mail Versand (Adresse, Betreff, Text), austauschbar für Prüfungen */
    public function __construct(private readonly Database $db, private readonly PublicUploadSettings $settings, private readonly ?\Closure $mail = null)
    {
    }

    public static function getInstance(): self
    {
        return new self(Database::instance(), PublicUploadSettings::getInstance());
    }

    /** Nach einer Einsendung. Ist die letzte Meldung noch keine Viertelstunde her, meldet der nächste Cron-Lauf danach. */
    public function received(): int
    {
        return $this->run(true);
    }

    /** Aufgeschobene Meldungen, für den Cron. Ohne gewählte Konten ohne Abfrage. */
    public function flush(): int
    {
        return $this->run(false);
    }

    /** @return int Zahl der benachrichtigten Konten */
    private function run(bool $received, ?int $now = null): int
    {
        $now ??= time();
        $chosen = (array) $this->settings->get('notify_users');
        // Ohne Wartezeit: Wer die Sperre hält, meldet diese Einsendung mit, spätestens der nächste Lauf.
        if ($chosen === []) {
            if ($received) {
                // Wer später Konten auswählt, bekommt nicht alles Frühere gemeldet.
                $this->save($this->state()['at'], $this->lastId());
            }

            return 0;
        }
        if (!$received && !UploadRepository::getInstance()->ready()) {
            return 0;
        }

        return (int) ContentLock::run(self::LOCK, function () use ($chosen, $now): int {
            $state = $this->state();
            if ($now - $state['at'] < self::INTERVAL && $state['at'] <= $now) {
                return 0;
            }
            $last = $this->lastId();
            if ($last <= $state['last_id']) {
                return 0;
            }
            $prefix = $this->db->getPrefix();
            $row = $this->db->get_row(
                "SELECT COUNT(DISTINCT s.id) AS submissions, COUNT(f.id) AS files FROM {$prefix}upload_submissions s LEFT JOIN {$prefix}upload_files f ON f.submission_id = s.id WHERE s.id > ? AND s.id <= ? AND s.status = ?",
                [$state['last_id'], $last, UploadRepository::NEW]
            );
            $submissions = (int) ($row->submissions ?? 0);
            $recipients = $submissions > 0 ? array_intersect_key($this->candidates(), array_flip($chosen)) : [];
            // Vor dem Versand merken: Lieber fällt eine Meldung aus, als dass jede Minute dieselbe kommt.
            $this->save($recipients !== [] ? $now : $state['at'], $last);
            foreach ($recipients as $id => $recipient) {
                $this->deliver((int) $id, $recipient['email'], $submissions, (int) ($row->files ?? 0));
            }

            return count($recipients);
        }, static fn (): int => 0, 0);
    }

    /**
     * Aktive Konten, die den Eingang öffnen dürfen.
     *
     * @return array<int, array{name: string, email: string}> Nummer => Konto
     */
    public function candidates(): array
    {
        $accounts = [];
        $allowed = [];
        foreach ($this->db->get_results("SELECT id, username, display_name, email, role FROM {$this->db->getPrefix()}users WHERE status = 'active' AND role <> 'member' ORDER BY display_name, username") ?: [] as $user) {
            $role = (string) $user->role;
            $allowed[$role] ??= $role === 'admin' || !empty(\cms_load_role_capabilities($role)[UploadPage::INBOX_CAPABILITY]);
            if ($allowed[$role]) {
                $accounts[(int) $user->id] = ['name' => trim((string) $user->display_name) !== '' ? (string) $user->display_name : (string) $user->username, 'email' => (string) $user->email];
            }
        }

        return $accounts;
    }

    private function deliver(int $userId, string $email, int $submissions, int $files): void
    {
        $values = ['{submissions}' => (string) $submissions, '{files}' => (string) $files, '{site}' => defined('SITE_NAME') ? (string) SITE_NAME : '365CMS'];
        $subject = UploadText::t($submissions === 1 ? 'public_upload.notify.subject_one' : 'public_upload.notify.subject', null, $values);
        $text = UploadText::t('public_upload.notify.text', null, $values);
        $url = UploadPage::INBOX_ROUTE . '?status=' . UploadRepository::NEW;
        try {
            NotificationService::getInstance()->create($userId, 'system', $subject, $text, $url);
        } catch (\Throwable $e) {
            self::log($e);
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        try {
            $this->send($email, $subject . ' – ' . $values['{site}'], $text . "\n\n" . UploadText::t('public_upload.notify.link', null, ['{url}' => rtrim((string) SITE_URL, '/') . $url]));
        } catch (\Throwable $e) {
            self::log($e);
        }
    }

    private function send(string $email, string $subject, string $text): bool
    {
        if ($this->mail !== null) {
            return ($this->mail)($email, $subject, $text);
        }
        $queue = MailQueueService::getInstance();

        return !empty(($queue->isEnabled() ? $queue->enqueuePlain($email, $subject, $text, [], null, 'public_uploads') : MailService::getInstance()->sendPlainDetailed($email, $subject, $text))['success']);
    }

    private function lastId(): int
    {
        return (int) $this->db->get_var("SELECT COALESCE(MAX(id), 0) FROM {$this->db->getPrefix()}upload_submissions");
    }

    /** @return array{at: int, last_id: int} unmittelbar aus der Datenbank */
    private function state(): array
    {
        OptionStore::getInstance()->flush();
        $state = json_decode((string) (OptionStore::getInstance()->get(self::OPTION) ?? ''), true);

        return ['at' => (int) ($state['at'] ?? 0), 'last_id' => (int) ($state['last_id'] ?? 0)];
    }

    private function save(int $at, int $lastId): void
    {
        \update_option(self::OPTION, (string) json_encode(['at' => $at, 'last_id' => $lastId]));
    }

    private static function log(\Throwable $e): void
    {
        Logger::instance()->withChannel('public.uploads')->warning('Meldung zu neuen Einsendungen fehlgeschlagen.', ['exception' => $e::class]);
    }
}
