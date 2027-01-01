<?php
/**
 * E-Mail mit dem Einladungslink zur Upload-Seite (4.5.2).
 *
 * Geht direkt an den Mailserver und nie in die Warteschlange: Dort stünde der Link im Klartext in der Datenbank, die sonst nur seinen Hash kennt.
 * Die Bezeichnung der Einladung ist für die Verwaltung gedacht und steht nicht in der Mail.
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

use CMS\Logger;
use CMS\Services\MailService;

if (!defined('ABSPATH')) {
    exit;
}

final class UploadInvitationMailer
{
    /** @param (\Closure(string, string, string): bool)|null $send Versand (Adresse, Betreff, Text), austauschbar für Prüfungen */
    public function __construct(private readonly ?\Closure $send = null)
    {
    }

    /** @param array<string, mixed> $invitation aus UploadInvitationService::find() */
    public function send(array $invitation, #[\SensitiveParameter] string $token, string $locale): bool
    {
        $email = (string) ($invitation['email'] ?? '');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $subject = UploadText::t('public_upload.invite_mail.subject', $locale, ['{site}' => defined('SITE_NAME') ? (string) SITE_NAME : '365CMS']);
        $text = self::text($invitation, $token, $locale);
        try {
            return $this->send !== null ? ($this->send)($email, $subject, $text) : !empty(MailService::getInstance()->sendPlainDetailed($email, $subject, $text)['success']);
        } catch (\Throwable $e) {
            // Ohne Meldung der Ausnahme: Sie kann den Text der Mail enthalten.
            Logger::instance()->withChannel('public.uploads')->warning('Einladung konnte nicht versendet werden.', ['invitation' => (int) ($invitation['id'] ?? 0), 'exception' => $e::class]);

            return false;
        }
    }

    /** @param array<string, mixed> $invitation */
    private static function text(array $invitation, #[\SensitiveParameter] string $token, string $locale): string
    {
        $left = max(1, (int) $invitation['max_submissions'] - (int) $invitation['used_submissions']);
        $expires = strtotime((string) $invitation['expires_at']) ?: time();

        return implode("\n\n", [
            UploadText::t('public_upload.invite_mail.intro', $locale, ['{site}' => defined('SITE_NAME') ? (string) SITE_NAME : '365CMS']),
            UploadInvitationService::url($token, $locale),
            UploadText::t($left === 1 ? 'public_upload.invite_mail.valid_once' : 'public_upload.invite_mail.valid', $locale, ['{date}' => date(str_starts_with(strtolower($locale), 'en') ? 'j F Y, H:i' : 'd.m.Y, H:i', $expires), '{count}' => (string) $left]),
            UploadText::t('public_upload.invite_mail.private', $locale),
        ]);
    }
}
