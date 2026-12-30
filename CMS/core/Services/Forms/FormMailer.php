<?php
/**
 * Formular-Mails: Benachrichtigung an die Empfänger (Website-Sprache) und optionale Bestätigung an die
 * absendende Person (Sprache der Absendung). Versand über die Mail-Queue, sofern aktiv, sonst direkt.
 *
 * Platzhalter: {form_title} {site_name} {site_url} {date} {name} {email} {subject} {message} {fields}
 * {page_url} {admin_url} {from_name} {case_number} {received_at} {field:<feldname>}. IP-Adresse und User-Agent enthalten die Mails
 * bewusst nicht (Datenminimierung).
 *
 * Die Bestätigung geht an eine frei eingegebene, unbestätigte Adresse: Eingabewerte werden dort nur
 * entschärft (ohne Links, gekürzt) eingesetzt und der Versand ist je Empfängeradresse begrenzt.
 *
 * @package CMSv2\Core\Services\Forms
 */

declare(strict_types=1);

namespace CMS\Services\Forms;

use CMS\Services\MailQueueService;
use CMS\Services\MailService;
use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

final class FormMailer
{
    /** Platzhalter ohne die Feldwerte `{field:<feldname>}`. */
    public const PLACEHOLDERS = [
        'form_title', 'site_name', 'site_url', 'date', 'name', 'email', 'subject', 'message', 'fields', 'page_url', 'admin_url', 'from_name',
        'case_number', 'received_at',
    ];

    public const CONFIRMATION_SENT = 'sent';
    public const CONFIRMATION_OFF = 'off';
    public const CONFIRMATION_LIMITED = 'limited';
    public const CONFIRMATION_FAILED = 'failed';

    private const PLACEHOLDER_PATTERN = '/\{(?:field:)?[a-z][a-z0-9_]*\}/i';
    /** Widerruf und Kündigung: Die Bestätigung muss den Inhalt der Erklärung vollständig nennen. */
    private const CASE_FIELDS_LENGTH = 6000;
    private const CONFIRMATION_LINE_LENGTH = 60;
    private const CONFIRMATION_TEXT_LENGTH = 500;
    private const CONFIRMATION_FIELDS_LENGTH = 1000;
    /** Adressen mit Schema (auch `hxxp`, `//host`) oder `www.`. */
    private const URL_PATTERN = '~(?:\b[a-z][a-z0-9+.-]{1,15}:/{1,}|(?<![\w/])//(?=\w)|\bwww\.)[^\s<>"\']*~iu';
    /** Bloße Domains (`beispiel.de/pfad`); E-Mail-Adressen bleiben unberührt. */
    private const DOMAIN_PATTERN = '~(?<![@\w.-])(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}(?![\w-])(?:/[^\s<>"\']*)?~iu';

    /**
     * Empfänger: Regel nach Auswahlfeld (mit Werten) → Formular → Option `contact_email` (Einstellungen › Allgemein › Kontaktangaben) → `forms.default_recipient` → ADMIN_EMAIL.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $values
     * @return list<string>
     */
    public static function recipients(array $form, array $values = []): array
    {
        $routing = $form['settings']['recipient_routing'] ?? [];
        $chosen = $values[$routing['field'] ?? ''] ?? null;
        if ($chosen !== null && $chosen !== '' && $chosen !== []) {
            $emails = [];
            foreach ($routing['rules'] ?? [] as $rule) {
                if (in_array((string) $rule['value'], array_map('strval', (array) $chosen), true)) {
                    array_push($emails, ...$rule['emails']);
                }
            }
            $emails = FormService::normalizeEmails($emails);
            if ($emails !== []) {
                return $emails;
            }
        }

        $recipients = FormService::normalizeEmails($form['settings']['recipients'] ?? []);
        if ($recipients !== []) {
            return $recipients;
        }

        $candidates = [];
        try {
            $candidates[] = (string) OptionStore::getInstance()->get('contact_email', '');
        } catch (\Throwable) {
        }
        $candidates[] = FormSettings::string('default_recipient');
        $candidates[] = defined('ADMIN_EMAIL') ? (string) ADMIN_EMAIL : '';
        foreach ($candidates as $candidate) {
            $emails = FormService::normalizeEmails($candidate);
            if ($emails !== []) {
                return [$emails[0]];
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed> $values Bereinigte Feldwerte
     * @param array<string, mixed> $context submission_id, locale, page_url
     */
    public static function sendNotification(array $form, array $values, array $context = []): bool
    {
        if (empty($form['settings']['notify'])) {
            return true;
        }
        $recipients = self::recipients($form, $values);
        if ($recipients === []) {
            return false;
        }

        $locale = FormI18n::siteLocale();
        $vars = self::placeholders($form, $values, $locale, $context);
        $subjectTemplate = trim((string) ($form['settings']['mail_subject'] ?? ''));
        if ($subjectTemplate === '') {
            $subjectTemplate = FormSettings::mailTemplate('notification_subject', $locale);
        }
        $subject = self::headerSafe(self::replace($subjectTemplate, $vars));
        if ($subject === '' || trim(str_replace(['[', ']', $vars['{form_title}']], '', $subject)) === '') {
            $subject = self::headerSafe(self::replace(FormSettings::mailTemplate('notification_subject', $locale), $vars));
        }
        $body = FormI18n::pick($form['settings']['notification_body'] ?? [], $locale);
        $body = $body !== '' ? $body : FormSettings::mailTemplate('notification_body', $locale);
        $html = !empty($form['settings']['mail_html']);
        $body = $html ? self::html($body, $vars, self::fieldRows($form, $values, $locale)) : self::replace($body, $vars);

        $headers = self::fromHeader();
        $summary = FormSubmissionService::summary($form['fields'] ?? [], $values);
        if (!empty($form['settings']['reply_to_sender']) && $summary['sender_email'] !== '') {
            $headers['Reply-To'] = self::address($summary['sender_email'], $summary['sender_name']);
        }

        $ok = true;
        foreach ($recipients as $index => $recipient) {
            $mailHeaders = $headers;
            if ($index === 0) {
                $cc = array_values(array_diff(FormService::normalizeEmails($form['settings']['cc'] ?? []), $recipients));
                $bcc = array_values(array_diff(FormService::normalizeEmails($form['settings']['bcc'] ?? []), $recipients, $cc));
                if ($cc !== []) {
                    $mailHeaders['Cc'] = implode(', ', $cc);
                }
                if ($bcc !== []) {
                    $mailHeaders['Bcc'] = implode(', ', $bcc);
                }
            }
            $ok = self::dispatch($recipient, $subject, $body, $mailHeaders, (int) ($context['submission_id'] ?? 0), $html) && $ok;
        }

        return $ok;
    }

    /**
     * Bestätigung an die absendende Person (nur bei aktivierter Option und gültiger Adresse).
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $values
     * @param array<string, mixed> $context
     */
    public static function sendConfirmation(array $form, array $values, array $context = []): bool
    {
        // Die Absendung bleibt auch gültig, wenn die Bestätigung wegen des Grenzwerts entfällt.
        return self::deliverConfirmation($form, $values, $context) !== self::CONFIRMATION_FAILED;
    }

    /**
     * Wie `sendConfirmation()`, mit Ergebnis (`CONFIRMATION_*`).
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $values
     * @param array<string, mixed> $context
     */
    public static function deliverConfirmation(array $form, array $values, array $context = []): string
    {
        $confirmation = $form['settings']['confirmation'] ?? [];
        if (empty($confirmation['enabled'])) {
            return self::CONFIRMATION_OFF;
        }
        $summary = FormSubmissionService::summary($form['fields'] ?? [], $values);
        if ($summary['sender_email'] === '') {
            return self::CONFIRMATION_FAILED;
        }

        if (!FormSpamGuard::claimConfirmation($summary['sender_email'])) {
            FormSpamGuard::logRejection('confirm_limit', $form);

            return self::CONFIRMATION_LIMITED;
        }

        $locale = FormI18n::normalizeLocale($context['locale'] ?? FormI18n::siteLocale());
        $case = FormCases::type($form);
        $vars = self::placeholders($form, $values, $locale, $context);
        // Nur wer angemeldet an die eigene Kontoadresse schreibt, bekommt seine Angaben unverändert zurück.
        $userEmail = trim((string) ($context['user_email'] ?? ''));
        if ($userEmail === '' || strcasecmp($userEmail, $summary['sender_email']) !== 0) {
            $vars = self::confirmationVars($vars, $case !== '' ? self::CASE_FIELDS_LENGTH : self::CONFIRMATION_FIELDS_LENGTH);
        }
        $subject = FormI18n::pick($confirmation['subject'] ?? [], $locale);
        $body = FormI18n::pick($confirmation['body'] ?? [], $locale);
        $subject = self::headerSafe(self::replace($subject !== '' ? $subject : FormSettings::mailTemplate('confirmation_subject', $locale), $vars));
        $body = $body !== '' ? $body : FormSettings::mailTemplate('confirmation_body', $locale);
        // Ein geänderter Text darf die vorgeschriebenen Angaben nicht verlieren.
        if ($case !== '' && (!str_contains($body, '{received_at}') || !str_contains($body, '{fields}'))) {
            $body .= "\n\n" . FormCases::receipt($case, '{case_number}', '{received_at}', '{fields}', $locale);
        }
        $html = !empty($form['settings']['mail_html']);
        // Entschärfte Angaben als Text statt als Tabelle: Dort gelten die Kürzungen je Feld und insgesamt.
        $body = $html ? self::html($body, $vars) : self::replace($body, $vars);

        $headers = self::fromHeader();
        $recipients = self::recipients($form, $values);
        if ($recipients !== []) {
            $headers['Reply-To'] = $recipients[0];
        }

        return self::dispatch($summary['sender_email'], $subject, $body, $headers, (int) ($context['submission_id'] ?? 0), $html)
            ? self::CONFIRMATION_SENT
            : self::CONFIRMATION_FAILED;
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed> $values
     * @param array<string, mixed> $context
     * @return array<string, string>
     */
    public static function placeholders(array $form, array $values, string $locale, array $context = []): array
    {
        $fields = $form['fields'] ?? [];
        $data = FormSubmissionService::buildData($fields, $values, $locale);
        $summary = FormSubmissionService::summary($fields, $values);
        $siteUrl = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
        $submissionId = (int) ($context['submission_id'] ?? 0);
        $createdAt = (string) ($context['created_at'] ?? date('Y-m-d H:i:s'));

        $lines = [];
        foreach ($data as $entry) {
            $text = trim((string) $entry['text']);
            if ($text === '') {
                $text = '–';
            }
            $lines[] = str_contains($text, "\n")
                ? $entry['label'] . ":\n" . self::indent($text)
                : $entry['label'] . ': ' . $text;
        }

        $pageUrl = trim((string) ($context['page_url'] ?? ''));
        if ($pageUrl !== '' && str_starts_with($pageUrl, '/')) {
            $pageUrl = $siteUrl . $pageUrl;
        }

        $vars = [
            '{form_title}' => (string) ($form['title'] ?? ''),
            '{site_name}' => self::siteName(),
            '{site_url}' => $siteUrl,
            '{date}' => self::formatDate($locale),
            '{name}' => $summary['sender_name'],
            '{email}' => $summary['sender_email'],
            '{subject}' => $summary['subject'] !== '' ? $summary['subject'] : (string) ($form['title'] ?? ''),
            '{message}' => $summary['message'],
            '{fields}' => implode("\n", $lines),
            '{page_url}' => $pageUrl !== '' ? $pageUrl : $siteUrl . '/',
            '{admin_url}' => $submissionId > 0
                ? $siteUrl . '/admin/form-submissions?view=' . $submissionId
                : $siteUrl . '/admin/form-submissions',
            '{from_name}' => FormSettings::fromName(),
            '{case_number}' => $submissionId > 0 ? FormCases::number(FormCases::type($form), $submissionId, $createdAt) : '',
            '{received_at}' => FormCases::receivedAt($createdAt, $locale),
        ];
        foreach ($data as $entry) {
            $vars['{field:' . $entry['name'] . '}'] = (string) $entry['text'];
        }

        return $vars;
    }

    /**
     * Entschärft die vom Absender stammenden Platzhalter für die Bestätigung: `{name}`/`{subject}` einzeilig,
     * kurz und leer bei Link-Mustern; `{message}`, `{fields}`, `{field:*}` ohne Links und gekürzt. Sonst ließe
     * sich über die Bestätigung beliebiger Text samt Links im Namen der Website an fremde Adressen schicken.
     *
     * @param array<string, string> $vars
     * @return array<string, string>
     */
    public static function confirmationVars(array $vars, int $fieldsLength = self::CONFIRMATION_FIELDS_LENGTH): array
    {
        foreach ($vars as $key => $value) {
            if ($key === '{name}' || $key === '{subject}') {
                $line = self::headerSafe((string) $value);
                $vars[$key] = self::containsLink($line) ? '' : self::truncate($line, self::CONFIRMATION_LINE_LENGTH);
            } elseif ($key === '{message}' || $key === '{fields}' || str_starts_with((string) $key, '{field:')) {
                $vars[$key] = self::truncate(
                    self::stripLinks((string) $value),
                    $key === '{fields}' ? $fieldsLength : self::CONFIRMATION_TEXT_LENGTH
                );
            }
        }
        if (($vars['{subject}'] ?? '') === '') {
            $vars['{subject}'] = (string) ($vars['{form_title}'] ?? '');
        }

        return $vars;
    }

    private static function containsLink(string $text): bool
    {
        return preg_match(self::URL_PATTERN, $text) === 1 || preg_match(self::DOMAIN_PATTERN, $text) === 1;
    }

    /** Entfernt Adressen mit Schema/`www.` und macht bloße Domains für Mailprogramme unverlinkbar. */
    private static function stripLinks(string $text): string
    {
        $text = (string) preg_replace(self::URL_PATTERN, '[…]', $text);

        return (string) preg_replace_callback(
            self::DOMAIN_PATTERN,
            static fn (array $match): string => str_replace('.', '[.]', $match[0]),
            $text
        );
    }

    private static function truncate(string $text, int $length): string
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8') > $length ? rtrim(mb_substr($text, 0, $length, 'UTF-8')) . ' …' : $text;
        }

        return strlen($text) > $length ? rtrim(substr($text, 0, $length)) . ' …' : $text;
    }

    /**
     * @param array<string, string> $vars
     */
    public static function replace(string $template, array $vars): string
    {
        // Unbekannte Platzhalter der Vorlage leeren (Tippfehler, entfernte Felder), bevor die Angaben eingesetzt werden:
        // Text in geschweiften Klammern, den die absendende Person geschrieben hat, bleibt stehen.
        $template = (string) preg_replace_callback(
            self::PLACEHOLDER_PATTERN,
            static fn (array $match): string => array_key_exists($match[0], $vars) ? $match[0] : '',
            $template
        );

        return strtr($template, $vars);
    }

    /**
     * Platzhalter der eigenen Vorlagen eines Formulars, die es nicht gibt (Warnung im Admin; beim Versand entfallen sie).
     *
     * @param array<string, mixed> $form
     * @return list<string>
     */
    public static function unknownPlaceholders(array $form): array
    {
        $settings = $form['settings'] ?? [];
        $templates = [(string) ($settings['mail_subject'] ?? '')];
        foreach ([$settings['notification_body'] ?? [], $settings['confirmation']['subject'] ?? [], $settings['confirmation']['body'] ?? []] as $texts) {
            array_push($templates, ...array_values(array_map('strval', (array) $texts)));
        }
        $known = array_map(static fn (string $name): string => '{' . $name . '}', self::PLACEHOLDERS);
        foreach ($form['fields'] ?? [] as $field) {
            if (FormFieldTypes::isInput((string) $field['type'])) {
                $known[] = '{field:' . $field['name'] . '}';
            }
        }

        return array_values(array_diff(self::placeholdersIn(implode("\n", $templates)), $known));
    }

    /** @return list<string> */
    public static function placeholdersIn(string $text): array
    {
        preg_match_all(self::PLACEHOLDER_PATTERN, $text, $matches);

        return array_values(array_unique($matches[0]));
    }

    /**
     * HTML-Fassung einer Vorlage: Text und Angaben werden maskiert, Links entstehen nur aus der Vorlage und den Adressen der
     * Website. Mit `$rows` steht `{fields}` als Tabelle.
     *
     * @param array<string, string> $vars
     * @param list<array{label: string, text: string}> $rows
     */
    public static function html(string $template, array $vars, array $rows = []): string
    {
        $esc = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $link = static fn (string $url): string => '<a href="' . $esc($url) . '">' . $esc($url) . '</a>';
        $html = '';
        foreach (preg_split('/(\{(?:field:)?[a-z][a-z0-9_]*\})/i', trim($template), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $index => $part) {
            if ($index % 2 === 0) {
                $html .= (string) preg_replace_callback(
                    '~https?://[^\s<>"\']+[^\s<>"\'.,;:!?)]~i',
                    static fn (array $match): string => '<a href="' . $match[0] . '">' . $match[0] . '</a>',
                    $esc($part)
                );
            } elseif ($part === '{fields}' && $rows !== []) {
                $html .= '<table cellpadding="6" cellspacing="0" border="0" style="border-collapse:collapse;width:100%">';
                foreach ($rows as $row) {
                    $html .= '<tr><th align="left" valign="top" style="border-bottom:1px solid #ddd;width:35%">' . $esc($row['label']) . "</th>\n"
                        . '<td valign="top" style="border-bottom:1px solid #ddd">' . nl2br($esc($row['text']), false) . "</td></tr>\n";
                }
                $html .= '</table>';
            } elseif (in_array($part, ['{site_url}', '{page_url}', '{admin_url}'], true)) {
                $html .= $link((string) ($vars[$part] ?? ''));
            } else {
                $html .= $esc((string) ($vars[$part] ?? ''));
            }
        }
        // Zeilen außerhalb der Tabelle umbrechen.
        $html = implode('', array_map(
            static fn (string $chunk): string => str_starts_with($chunk, '<table') ? $chunk : nl2br($chunk, false),
            preg_split('~(<table.*?</table>)~s', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html]
        ));

        return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#222;max-width:640px">' . $html . '</div>';
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed> $values
     * @return list<array{label: string, text: string}>
     */
    private static function fieldRows(array $form, array $values, string $locale): array
    {
        return array_map(
            static fn (array $entry): array => ['label' => (string) $entry['label'], 'text' => trim((string) $entry['text']) !== '' ? trim((string) $entry['text']) : '–'],
            FormSubmissionService::buildData($form['fields'] ?? [], $values, $locale)
        );
    }

    /** Herkunft in der Mail-Warteschlange; mit Nummer des Eingangs, damit dessen Löschung auch die Mails entfernt. */
    public static function queueSource(int $submissionId): string
    {
        return $submissionId > 0 ? 'forms:' . $submissionId : 'forms';
    }

    /**
     * @param array<string, string> $headers
     */
    private static function dispatch(string $to, string $subject, string $body, array $headers, int $submissionId, bool $html = false): bool
    {
        try {
            $queue = MailQueueService::getInstance();
            if ($queue->shouldQueue($headers)) {
                $result = $html
                    ? $queue->enqueue($to, $subject, $body, $headers, null, self::queueSource($submissionId))
                    : $queue->enqueuePlain($to, $subject, $body, $headers, null, self::queueSource($submissionId));

                return !empty($result['success']);
            }

            return $html
                ? MailService::getInstance()->send($to, $subject, $body, $headers)
                : MailService::getInstance()->sendPlain($to, $subject, $body, $headers);
        } catch (\Throwable $e) {
            error_log('FormMailer: Versand fehlgeschlagen – ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @return array<string, string>
     */
    private static function fromHeader(): array
    {
        $fromEmail = FormSettings::string('from_email');
        if ($fromEmail === '' || filter_var($fromEmail, FILTER_VALIDATE_EMAIL) === false) {
            return [];
        }

        return ['From' => self::address($fromEmail, FormSettings::fromName())];
    }

    private static function address(string $email, string $name): string
    {
        $name = trim(str_replace(['"', '\\', '<', '>', ',', ';'], '', self::headerSafe($name)));

        return $name !== '' ? '"' . $name . '" <' . $email . '>' : $email;
    }

    private static function headerSafe(string $value): string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));

        return function_exists('mb_substr') ? mb_substr($value, 0, 250, 'UTF-8') : substr($value, 0, 250);
    }

    private static function indent(string $text): string
    {
        return '  ' . str_replace("\n", "\n  ", $text);
    }

    private static function siteName(): string
    {
        try {
            if (function_exists('cms_get_site_title')) {
                $title = trim((string) cms_get_site_title());
                if ($title !== '') {
                    return $title;
                }
            }
        } catch (\Throwable) {
        }

        return defined('SITE_NAME') ? (string) SITE_NAME : '365CMS';
    }

    private static function formatDate(string $locale): string
    {
        return $locale === 'en' ? date('Y-m-d H:i') : date('d.m.Y H:i');
    }
}
