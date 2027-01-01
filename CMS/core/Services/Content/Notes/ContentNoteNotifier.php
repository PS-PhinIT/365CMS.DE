<?php
/**
 * Mitteilungen zu Notizen (4.5.1). Notizen sind still: Nur wenn an der Notiz „Benachrichtigen“ gewählt ist, bekommen die zuständige und
 * die erwähnten Personen eine Mitteilung und eine Mail mit dem Text, je Notiz und Person höchstens einmal. Zur Frist einer solchen Aufgabe
 * kommt eine Erinnerung an die zuständige Person.
 *
 * Wer die Notiz schreibt, bekommt nichts. Konto und Recht am Inhalt liest dieser Dienst unmittelbar vor dem Versand neu.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Notes;

use CMS\Database;
use CMS\Logger;
use CMS\Services\Content\Approval\ContentReviews;
use CMS\Services\MailQueueService;
use CMS\Services\NotificationService;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentNoteNotifier
{
    /** `notifications.group_key` nennt die Notiz; daran ist zu sehen, wer sie schon bekommen hat. */
    private const GROUP = 'content-note:';
    private const BATCH = 100;

    public function __construct(
        private readonly Database $db,
        private readonly ContentNoteRepository $notes,
        private readonly ContentNoteAccess $access,
    ) {
    }

    /**
     * Notiz oder Antwort an diese Personen, soweit sie den Inhalt öffnen dürfen und die Notiz noch nicht bekommen haben.
     *
     * @param list<int> $candidates
     * @return int Zahl der benachrichtigten Personen
     */
    public function announce(int $noteId, int $actorId, array $candidates): int
    {
        $note = $this->notes->find($noteId);
        $candidates = array_values(array_unique(array_diff($candidates, [0, $actorId])));
        if ($note === null || (int) $note->notify !== 1 || $candidates === []) {
            return 0;
        }
        $content = $this->access->content((string) $note->content_type, (int) $note->content_id, (string) $note->locale);
        $recipients = $content !== null ? $this->access->readers(array_values(array_diff($candidates, $this->informed($noteId, $candidates))), $content) : [];
        if ($recipients === [] || (!$this->notes->claim($noteId, 'notified_at', date('Y-m-d H:i:s')) && $note->notified_at === null)) {
            return 0;
        }
        $author = $this->access->readers([(int) $note->author_id], $content)[(int) $note->author_id]['name'] ?? ContentNoteService::text('deleted_account');
        foreach ($recipients as $recipient) {
            $intro = match (true) {
                $note->parent_id !== null => 'mail_reply',
                $recipient['id'] === (int) $note->assignee_id => 'mail_task',
                default => 'mail_mention',
            };
            $this->deliver($noteId, $recipient, $content, ContentNoteService::text($intro, $author), $note);
        }

        return count($recipients);
    }

    /** Erinnerungen an fällige Aufgaben, für den täglichen Lauf. @return int Zahl der Erinnerungen */
    public function remindDue(): int
    {
        $sent = $last = 0;
        do {
            $due = $this->notes->dueForReminder(date('Y-m-d'), $last, self::BATCH);
            foreach ($due as $note) {
                $last = (int) $note->id;
                $content = $this->access->content((string) $note->content_type, (int) $note->content_id, (string) $note->locale);
                $recipient = $content !== null ? $this->access->readers([(int) $note->assignee_id], $content)[(int) $note->assignee_id] ?? null : null;
                // Ohne Recht bleibt die Erinnerung offen: Sie kommt, falls die Person es zurückbekommt.
                if ($recipient !== null && $this->notes->claim($last, 'reminded_at', date('Y-m-d H:i:s'))) {
                    $this->deliver($last, $recipient, $content, ContentNoteService::text('mail_due', ContentNoteService::date((string) $note->due_on)), $note, true);
                    $sent++;
                }
            }
        } while (count($due) === self::BATCH);

        return $sent;
    }

    /** @param non-empty-list<int> $userIds @return list<int> wer davon schon eine Mitteilung zu dieser Notiz hat */
    private function informed(int $noteId, array $userIds): array
    {
        return array_map(intval(...), $this->db->get_col(
            "SELECT user_id FROM {$this->db->getPrefix()}notifications WHERE user_id IN (" . implode(', ', $userIds) . ') AND group_key = ?',
            [self::GROUP . $noteId]
        ) ?: []);
    }

    /** @param array{id: int, name: string, email: string, role: string} $recipient @param array{type: string, id: int, locale: string, title: string} $content */
    private function deliver(int $noteId, array $recipient, array $content, string $intro, object $note, bool $reminder = false): void
    {
        $url = ContentReviews::urlFor($recipient['role'], ContentNoteService::editorUrl($content['type'], $content['id'], $content['locale'], $noteId));
        $subject = ContentNoteService::text($reminder ? 'mail_subject_due' : 'mail_subject', $content['title'] !== '' ? $content['title'] : ContentNoteService::text('untitled'));
        $body = (string) $note->body;
        try {
            $id = NotificationService::getInstance()->create($recipient['id'], 'system', $subject, $intro . "\n\n" . $body, $url);
            if ($id > 0 && !$reminder) {
                $this->db->execute("UPDATE {$this->db->getPrefix()}notifications SET group_key = ? WHERE id = ?", [self::GROUP . $noteId, $id]);
            }
        } catch (\Throwable $e) {
            self::log('Mitteilung zu einer Notiz fehlgeschlagen.', $noteId, $e);
        }
        if (filter_var($recipient['email'], FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        try {
            $lines = [$intro, $body];
            if ($note->due_on !== null && !$reminder && $note->parent_id === null) {
                $lines[] = ContentNoteService::text('mail_due_on', ContentNoteService::date((string) $note->due_on));
            }
            $lines[] = ContentNoteService::text('mail_link', (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '') . $url);
            MailQueueService::getInstance()->enqueuePlain($recipient['email'], $subject, implode("\n\n", $lines), [], null, 'content_notes');
        } catch (\Throwable $e) {
            self::log('Mail zu einer Notiz fehlgeschlagen.', $noteId, $e);
        }
    }

    /** Ohne Text, Titel und Namen: Protokolle enthalten keine Inhalte. */
    private static function log(string $message, int $noteId, \Throwable $e): void
    {
        Logger::instance()->withChannel('content.notes')->warning($message, ['note' => $noteId, 'exception' => $e::class]);
    }
}
