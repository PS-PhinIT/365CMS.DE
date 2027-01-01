<?php
/**
 * Newsletter-Mails: Ausgaben (personalisiert), Testversand, Bestätigungsmail (Double-Opt-In), Webversion.
 *
 * Platzhalter in Betreff und Inhalt: {{first_name}}, {{last_name}}, {{email}}, {{site_name}}, {{site_url}},
 * {{unsubscribe_url}}, {{web_url}}, {{date}}; bei Kampagnen aus Beiträgen auch die aus NewsletterDigest. Jede Ausgabe erhält eine Fußzeile mit Abmelde- und Weblink sowie
 * die Kopfzeilen `List-Unsubscribe` und `List-Unsubscribe-Post` (RFC 8058, Abmeldung mit einem Klick).
 * Aussehen: `NewsletterMailLayout` im Layout der Kampagne, sonst der Einstellungen (`NewsletterLayouts`, seit 4.5.1).
 *
 * @package CMS\Services\Newsletter
 */

declare(strict_types=1);

namespace CMS\Services\Newsletter;

use CMS\Logger;
use CMS\Services\MailQueueService;
use CMS\Services\MailService;

if (!defined('ABSPATH')) {
    exit;
}

final class NewsletterMailer
{
    public const MAIL_SOURCE = 'newsletter';
    /** Bestätigungsmails je Postfach und Tag, Unteradressen zählen gemeinsam. */
    public const CONFIRMATION_MAILBOX_LIMIT = 5;

    /**
     * Inhalt einer Kampagne: eigener Inhalt, sonst Inhalt der Vorlage.
     *
     * @param array<string, mixed> $campaign
     * @return array{subject: string, html: string, text: string}
     */
    public static function content(array $campaign): array
    {
        $html = trim((string) ($campaign['content_html'] ?? ''));
        $text = trim((string) ($campaign['content_text'] ?? ''));
        if ($html === '' && $text === '' && (int) ($campaign['template_id'] ?? 0) > 0) {
            $template = NewsletterRepository::instance()->template((int) $campaign['template_id']);
            $html = trim((string) ($template['content_html'] ?? ''));
            $text = trim((string) ($template['content_text'] ?? ''));
        }
        $digest = NewsletterDigest::of($campaign);
        $html = trim(NewsletterDigest::fill($html, $digest));
        $text = trim(NewsletterDigest::fill($text, $digest));
        if ($html === '' && $text !== '') {
            $html = nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
        }

        return ['subject' => NewsletterDigest::fill((string) ($campaign['subject'] ?? ''), $digest), 'html' => $html, 'text' => $text];
    }

    /**
     * Personalisierte Ausgabe für einen Abonnenten.
     *
     * @param array<string, mixed> $campaign
     * @param array<string, mixed> $subscriber
     * @return array{subject: string, html: string, headers: array<string, string>}
     */
    public static function renderCampaign(array $campaign, array $subscriber): array
    {
        $locale = NewsletterI18n::locale((string) ($subscriber['locale'] ?? 'de'));
        $token = (string) ($subscriber['optin_token'] ?? '');
        $unsubscribe = self::unsubscribeUrl($token, $locale);
        $web = (string) ($campaign['web_url'] ?? '') ?: self::webUrl((int) $campaign['id'], $locale, $token);
        $vars = self::vars($subscriber, $locale, $unsubscribe, $web);
        $content = self::content($campaign);
        $design = NewsletterLayouts::design($campaign);
        $subject = self::replace($content['subject'], $vars, false);
        $body = self::replace(NewsletterMailLayout::inline($content['html'], $design), $vars, true);

        return [
            'subject' => $subject,
            'html' => self::layout($body, self::replace(NewsletterDigest::fill((string) ($campaign['preview_text'] ?? ''), NewsletterDigest::of($campaign)), $vars, false), $locale, $unsubscribe, $web, $vars, $subject, $design),
            'headers' => self::listHeaders($unsubscribe),
        ];
    }

    /**
     * Webversion (ohne Personalisierung; mit Token des Empfängers inkl. Abmeldelink).
     *
     * @param array<string, mixed> $campaign
     * @param array<string, mixed>|null $subscriber
     */
    public static function renderWebVersion(array $campaign, ?array $subscriber, string $locale): string
    {
        $unsubscribe = $subscriber !== null ? self::unsubscribeUrl((string) $subscriber['optin_token'], $locale) : NewsletterI18n::url('/newsletter', $locale);
        $vars = self::vars($subscriber ?? [], $locale, $unsubscribe, '');

        // Audit 4.2.0 (AP-04, 04.10): Die Webansicht steht im Layout der öffentlichen Seite. Wie Beiträge und Seiten wird der Inhalt
        // bei jeder Ausgabe bereinigt, nicht nur beim Speichern: ältere Bestände (Übernahme aus dem früheren Plugin) und direkt
        // geschriebene Daten liefen sonst ungefiltert in die Seite, geschützt nur durch die CSP.
        return self::replace(NewsletterRepository::html(self::content($campaign)['html']), $vars, true);
    }

    /** Betreff oder Vorschautext für öffentliche Seiten: Platzhalter der Website ersetzt, persönliche mit der neutralen Anrede. */
    public static function publicText(string $text, string $locale): string
    {
        return self::replace($text, self::vars([], $locale, NewsletterI18n::url('/newsletter', $locale), ''), false);
    }

    /** Beispielmail für die Auswahl der Layouts. */
    public static function renderSample(string $layout, string $locale = 'de'): string
    {
        $t = static fn (string $key): string => NewsletterI18n::t('newsletter.sample.' . $key, $locale);
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $html = '<p>' . $e($t('intro')) . '</p><h2>' . $e($t('first_title')) . '</h2><p>' . $e($t('first_text')) . '</p><p><a href="{{site_url}}">' . $e($t('read')) . '</a></p>'
            . '<h2>' . $e($t('second_title')) . '</h2><p>' . $e($t('second_text')) . '</p><ul><li>' . $e($t('item_one')) . '</li><li>' . $e($t('item_two')) . '</li></ul><blockquote><p>' . $e($t('quote')) . '</p></blockquote>';

        return self::renderCampaign(
            ['id' => 0, 'subject' => $t('subject'), 'preview_text' => $t('preview'), 'content_html' => $html, 'layout' => $layout, 'web_url' => NewsletterI18n::url('/newsletter', $locale)],
            ['email' => 'max@example.org', 'first_name' => 'Max', 'last_name' => 'Muster', 'locale' => $locale, 'optin_token' => str_repeat('0', 48)]
        )['html'];
    }

    /**
     * Ausgabe an einen Abonnenten senden (über die Mail-Warteschlange, wenn aktiv).
     *
     * @param array<string, mixed> $campaign
     * @param array<string, mixed> $subscriber `send_id` = Versandzeile (aus dem Versandlauf)
     * @return array{success: bool, error?: string}
     */
    public static function sendCampaignTo(array $campaign, array $subscriber): array
    {
        $mail = self::renderCampaign($campaign, $subscriber);

        return self::deliver((string) $subscriber['email'], $mail['subject'], $mail['html'], $mail['headers'], false, self::queueSource((int) ($subscriber['send_id'] ?? 0)));
    }

    /** Herkunft in der Mail-Warteschlange mit Nummer der Versandzeile, damit Abmeldung und Stoppen die Mail dort finden (4.4.6). */
    public static function queueSource(int $sendId): string
    {
        return $sendId > 0 ? self::MAIL_SOURCE . ':' . $sendId : self::MAIL_SOURCE;
    }

    /**
     * Testversand an eine beliebige Adresse (Platzhalter mit Beispielwerten, Betreff mit Präfix).
     *
     * @param array<string, mixed> $campaign
     * @return array{success: bool, error?: string}
     */
    public static function sendTest(array $campaign, string $to, string $locale = 'de'): array
    {
        $to = NewsletterRepository::normalizeEmail($to);
        if ($to === '') {
            return ['success' => false, 'error' => (string) __('newsletter.error.email_invalid')];
        }
        $sample = ['email' => $to, 'first_name' => 'Max', 'last_name' => 'Muster', 'locale' => $locale, 'optin_token' => str_repeat('0', 48)];
        $mail = self::renderCampaign($campaign + ['id' => 0], $sample);

        return self::deliver($to, '[Test] ' . $mail['subject'], $mail['html'], [], true);
    }

    /**
     * Höchstens CONFIRMATION_MAILBOX_LIMIT Bestätigungsmails je Postfach und Tag: Jede Unteradresse („opfer+1@“) ist ein eigener
     * Abonnent mit eigener Wartezeit, erreicht aber dasselbe Postfach.
     */
    private static function claimMailbox(string $email): bool
    {
        $mailbox = \CMS\Security::mailboxIdentifier($email);
        if (!\CMS\Security::checkDbIdentifierRateLimit($mailbox, 'newsletter_confirm', self::CONFIRMATION_MAILBOX_LIMIT, 86400)) {
            return false;
        }
        \CMS\Security::recordDbRateLimitAttempt(\CMS\Security::getClientIp(), 'newsletter_confirm', $mailbox);

        return true;
    }

    /**
     * Bestätigungsmail (Double-Opt-In). Wird direkt versendet; nur wenn das scheitert, über die Warteschlange.
     *
     * RACE-03: Vor dem Versand wird er atomar beansprucht (`NewsletterRepository::claimConfirmationSend()`): höchstens eine Mail je
     * Empfänger und CONFIRMATION_RESEND_LOCK, auch bei parallelen Anmeldungen. Ohne Beanspruchung `false` (keine Mail). Scheitert
     * der Versand, gilt wieder der vorige Zeitpunkt. `$force` (Admin: „erneut senden“, Import, Anlegen) übergeht die Sperre.
     *
     * @param array<string, mixed> $subscriber
     */
    public static function sendConfirmation(array $subscriber, bool $force = false): bool
    {
        $repo = NewsletterRepository::instance();
        $id = (int) ($subscriber['id'] ?? 0);
        $previous = $repo->claimConfirmationSend($id, $force);
        if ($previous === false) {
            return false;
        }
        if (!$force && !self::claimMailbox((string) ($subscriber['email'] ?? ''))) {
            $repo->releaseConfirmationSend($id, $previous);

            return false;
        }
        // Token, Adresse und Sprache nach der Beanspruchung frisch lesen: Der übergebene Stand kann veraltet sein (eine
        // erneute Anmeldung dazwischen rotiert das Token), die Mail soll den Link tragen, der jetzt gilt.
        $current = $repo->subscriber($id);
        if ($current !== null) {
            $subscriber = $current + $subscriber;
        }

        $locale = NewsletterI18n::locale((string) ($subscriber['locale'] ?? 'de'));
        $url = NewsletterI18n::url('/newsletter/confirm/' . rawurlencode((string) $subscriber['optin_token']), $locale);
        $site = self::siteName();
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $design = NewsletterLayouts::design();
        $body = '<p>' . $e(NewsletterI18n::t('newsletter.mail.confirm_intro', $locale, $site)) . '</p>'
            . '{{button}}'
            . '<p class="nl-meta">' . $e(NewsletterI18n::t('newsletter.mail.confirm_link_hint', $locale)) . '<br><a href="' . $e($url) . '">' . $e($url) . '</a></p>'
            . '<p class="nl-meta">' . $e(NewsletterI18n::t('newsletter.mail.confirm_ignore', $locale, NewsletterSettings::int('confirm_expiry_days'))) . '</p>';
        $body = str_replace('{{button}}', NewsletterMailLayout::button($url, NewsletterI18n::t('newsletter.mail.confirm_button', $locale), $design), NewsletterMailLayout::inline($body, $design));
        $html = self::layout($body, '', $locale, '', '', [], NewsletterI18n::t('newsletter.public.confirm_title', $locale), $design);
        $subject = NewsletterI18n::t('newsletter.mail.confirm_subject', $locale, $site);

        $result = self::deliver((string) $subscriber['email'], $subject, $html, ['X-365CMS-Force-Direct' => '1'], false);
        if (!$result['success']) {
            $result = self::deliver((string) $subscriber['email'], $subject, $html, [], false);
        }
        if (!$result['success']) {
            $repo->releaseConfirmationSend($id, $previous);
        }

        return $result['success'];
    }

    public static function unsubscribeUrl(string $token, string $locale): string
    {
        return $token !== '' ? NewsletterI18n::url('/newsletter/unsubscribe/' . rawurlencode($token), $locale) : '';
    }

    public static function webUrl(int $campaignId, string $locale, string $token = ''): string
    {
        if ($campaignId <= 0) {
            return '';
        }

        return NewsletterI18n::url('/newsletter/issue/' . $campaignId, $locale) . ($token !== '' ? '?t=' . rawurlencode($token) : '');
    }

    /** @return array<string, string> */
    public static function listHeaders(string $unsubscribeUrl): array
    {
        if ($unsubscribeUrl === '') {
            return [];
        }
        $parts = ['<' . $unsubscribeUrl . '>'];
        $sender = NewsletterSettings::senderEmail();
        if ($sender !== '') {
            $parts[] = '<mailto:' . $sender . '?subject=unsubscribe>';
        }

        return ['List-Unsubscribe' => implode(', ', $parts), 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
    }

    /**
     * @param array<string, mixed> $subscriber
     * @return array<string, string>
     */
    private static function vars(array $subscriber, string $locale, string $unsubscribe, string $web): array
    {
        $first = trim((string) ($subscriber['first_name'] ?? ''));

        return [
            'first_name' => $first !== '' ? $first : NewsletterI18n::t('newsletter.mail.name_fallback', $locale),
            'last_name' => trim((string) ($subscriber['last_name'] ?? '')),
            'email' => (string) ($subscriber['email'] ?? ''),
            'site_name' => self::siteName(),
            'site_url' => rtrim(defined('SITE_URL') ? (string) SITE_URL : '', '/') . ($locale === 'en' ? '/en' : ''),
            'unsubscribe_url' => $unsubscribe,
            'web_url' => $web,
            'date' => NewsletterI18n::date(date('Y-m-d'), $locale),
        ];
    }

    /** @param array<string, string> $vars */
    private static function replace(string $text, array $vars, bool $html): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', static function (array $m) use ($vars, $html): string {
            if (!array_key_exists($m[1], $vars)) {
                return $m[0];
            }

            return $html ? htmlspecialchars($vars[$m[1]], ENT_QUOTES, 'UTF-8') : $vars[$m[1]];
        }, $text);
    }

    /**
     * @param array<string, string> $vars
     * @param array{key: string, structure: string, accent: string, mail: array<string, string|int>} $design
     */
    private static function layout(string $body, string $preheader, string $locale, string $unsubscribe, string $web, array $vars, string $title, array $design): string
    {
        $footer = NewsletterSettings::localized('mail_footer', $locale);

        return NewsletterMailLayout::render([
            'body' => $body,
            'title' => $title,
            'preheader' => $preheader,
            'locale' => $locale,
            'unsubscribe' => $unsubscribe,
            'web' => $web,
            'footer' => $vars !== [] ? self::replace($footer, $vars, false) : $footer,
            'date' => $vars['date'] ?? '',
        ], $design);
    }

    /**
     * @param array<string, string> $headers
     * @return array{success: bool, error?: string}
     */
    private static function deliver(string $to, string $subject, string $html, array $headers, bool $test, string $source = self::MAIL_SOURCE): array
    {
        $headers['X-365CMS-Source'] = self::MAIL_SOURCE;
        if ($test) {
            $headers['X-365CMS-Test-Source'] = self::MAIL_SOURCE;
        }
        $from = NewsletterSettings::senderEmail();
        if ($from !== '') {
            $headers['From'] = '"' . NewsletterSettings::senderName() . '" <' . $from . '>';
        }
        $reply = NewsletterSettings::get('reply_to_email');
        if (filter_var($reply, FILTER_VALIDATE_EMAIL) !== false) {
            $headers['Reply-To'] = $reply;
        }

        try {
            $queue = MailQueueService::getInstance();
            if ($queue->shouldQueue($headers)) {
                $result = $queue->enqueue($to, $subject, $html, $headers, null, $source);

                return !empty($result['success']) ? ['success' => true] : ['success' => false, 'error' => (string) ($result['error'] ?? 'queue')];
            }
            $result = MailService::getInstance()->sendDetailed($to, $subject, $html, $headers);

            return !empty($result['success']) ? ['success' => true] : ['success' => false, 'error' => (string) ($result['error'] ?? 'mail')];
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('newsletter')->warning('Newsletter-Mail konnte nicht versendet werden.', ['error' => $e->getMessage()]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    private static function siteName(): string
    {
        return defined('SITE_NAME') ? (string) SITE_NAME : '365CMS';
    }
}
