<?php
/**
 * Formularvorlagen (4.4.0, V44-10): fertige Felder, Texte, Mails und Löschfristen in Deutsch und Englisch.
 *
 * Aus einer Vorlage entsteht ein eigenständiges, zunächst inaktives Formular; spätere Änderungen an den Vorlagen wirken nicht
 * auf vorhandene Formulare. Die mit `legal` gekennzeichneten Vorlagen sind keine Rechtsberatung (Hinweis im Admin).
 *
 * @package CMSv2\Core\Services\Forms
 */

declare(strict_types=1);

namespace CMS\Services\Forms;

if (!defined('ABSPATH')) {
    exit;
}

final class FormTemplates
{
    public const BLANK = 'blank';

    /** @var array<string, bool> Kennung => rechtliche Vorlage */
    public const CATALOG = [
        self::BLANK => false,
        'contact' => false,
        'quote' => false,
        'callback' => false,
        'support' => false,
        'feedback' => false,
        'application' => false,
        'security' => false,
        'privacy' => true,
        'withdrawal' => true,
        'cancellation' => true,
    ];

    /**
     * Definition einer Vorlage; unbekannte Kennungen ergeben das leere Formular.
     *
     * @return array{title: string, form_key: string, fields: list<array<string, mixed>>, settings: array<string, mixed>}
     */
    public static function definition(string $template): array
    {
        return match ($template) {
            'contact' => FormService::defaultContactDefinition() + ['form_key' => ''],
            'quote' => self::quote(),
            'callback' => self::callback(),
            'support' => self::support(),
            'feedback' => self::feedback(),
            'application' => self::application(),
            'security' => self::security(),
            'privacy' => self::privacy(),
            'withdrawal' => self::withdrawal(),
            'cancellation' => self::cancellation(),
            default => ['title' => '', 'form_key' => '', 'fields' => [], 'settings' => []],
        };
    }

    /** @return array<string, mixed> */
    private static function quote(): array
    {
        return self::build('Angebot anfragen', 'angebot', [
            self::name(), self::email(),
            self::field('text', 'company', 'Firma', 'Company', ['width' => 'half', 'validation' => ['max_length' => 150]]),
            self::field('tel', 'phone', 'Telefon', 'Phone', ['width' => 'half']),
            self::choice('select', 'service', 'Leistung', 'Service', [
                ['beratung', 'Beratung', 'Consulting'], ['umsetzung', 'Umsetzung', 'Implementation'], ['wartung', 'Wartung und Betreuung', 'Maintenance and support'], ['sonstiges', 'Etwas anderes', 'Something else'],
            ], ['required' => true, 'role' => 'subject', 'width' => 'half']),
            self::choice('select', 'budget', 'Budget', 'Budget', [
                ['offen', 'Noch offen', 'Not decided yet'], ['bis-1000', 'bis 1.000 €', 'up to €1,000'], ['1000-5000', '1.000 bis 5.000 €', '€1,000 to €5,000'], ['ab-5000', 'über 5.000 €', 'more than €5,000'],
            ], ['width' => 'half']),
            self::field('text', 'service_other', 'Welche Leistung brauchst du?', 'Which service do you need?', ['required' => true, 'conditions' => self::when('service', 'equals', 'sonstiges')]),
            self::field('date', 'start_date', 'Gewünschter Beginn', 'Preferred start', ['width' => 'half']),
            self::message('Beschreibung des Vorhabens', 'Description of your project'),
            self::consent(),
        ], [
            'submit_label' => self::texts('Angebot anfragen', 'Request a quote'),
            'success_message' => self::texts('Danke für deine Anfrage. Wir melden uns mit einem Angebot oder Rückfragen.', 'Thank you for your request. We will get back to you with a quote or questions.'),
            'mail_subject' => '[{form_title}] {field:service} – {name}',
            'confirmation' => self::confirmation(
                'Deine Anfrage an {site_name}', 'Your request to {site_name}',
                "Hallo,\n\nwir haben deine Anfrage vom {date} erhalten und melden uns mit einem Angebot oder Rückfragen.\n\nViele Grüße\n{from_name}",
                "Hello,\n\nwe have received your request of {date} and will get back to you with a quote or questions.\n\nKind regards\n{from_name}"
            ),
            'retention_days' => 365,
        ]);
    }

    /** @return array<string, mixed> */
    private static function callback(): array
    {
        return self::build('Rückruf und Termin', 'rueckruf', [
            self::choice('radio', 'request', 'Was möchtest du?', 'What would you like?', [
                ['rueckruf', 'Rückruf', 'A call back'], ['termin', 'Termin vereinbaren', 'An appointment'],
            ], ['required' => true, 'role' => 'subject', 'default' => 'rueckruf']),
            self::name(), self::email(),
            self::field('tel', 'phone', 'Telefon', 'Phone', ['required' => true, 'width' => 'half', 'conditions' => self::when('request', 'equals', 'rueckruf')]),
            self::field('date', 'date', 'Wunschtermin', 'Preferred date', ['required' => true, 'width' => 'half', 'conditions' => self::when('request', 'equals', 'termin')]),
            self::choice('select', 'time', 'Zeitraum', 'Time of day', [
                ['egal', 'Egal', 'Any time'], ['vormittag', 'Vormittag', 'Morning'], ['nachmittag', 'Nachmittag', 'Afternoon'],
            ], ['width' => 'half']),
            self::field('textarea', 'message', 'Worum geht es?', 'What is it about?', ['role' => 'message', 'validation' => ['max_length' => 2000]]),
            self::consent(),
        ], [
            'submit_label' => self::texts('Anfrage senden', 'Send request'),
            'success_message' => self::texts('Danke, wir melden uns bei dir.', 'Thank you, we will get in touch with you.'),
            'mail_subject' => '[{form_title}] {field:request} – {name}',
            'confirmation' => self::confirmation(
                'Deine Anfrage an {site_name}', 'Your request to {site_name}',
                "Hallo,\n\ndeine Anfrage vom {date} ist angekommen. Ein Termin gilt erst, wenn wir ihn bestätigt haben.\n\nViele Grüße\n{from_name}",
                "Hello,\n\nyour request of {date} has arrived. An appointment is only valid once we have confirmed it.\n\nKind regards\n{from_name}"
            ),
            'retention_days' => 180,
        ]);
    }

    /** @return array<string, mixed> */
    private static function support(): array
    {
        return self::build('Support', 'support', [
            self::name(), self::email(),
            self::choice('select', 'topic', 'Thema', 'Topic', [
                ['fehler', 'Etwas funktioniert nicht', 'Something does not work'], ['frage', 'Frage zur Nutzung', 'Question about usage'], ['konto', 'Konto und Anmeldung', 'Account and sign-in'], ['sonstiges', 'Etwas anderes', 'Something else'],
            ], ['required' => true, 'role' => 'subject', 'width' => 'half']),
            self::choice('select', 'priority', 'Dringlichkeit', 'Priority', [
                ['normal', 'Normal', 'Normal'], ['hoch', 'Hoch: ich kann nicht weiterarbeiten', 'High: I cannot continue working'],
            ], ['width' => 'half', 'default' => 'normal']),
            self::field('url', 'page', 'Adresse der betroffenen Seite', 'Address of the affected page', ['conditions' => self::when('topic', 'equals', 'fehler')]),
            self::message('Beschreibung', 'Description'),
            self::field('file', 'attachment', 'Bildschirmfoto oder Datei', 'Screenshot or file', ['validation' => ['accept' => ['png', 'jpg', 'jpeg', 'webp', 'pdf', 'txt'], 'max_files' => 3]]),
            self::consent(),
        ], [
            'submit_label' => self::texts('Anfrage senden', 'Send request'),
            'success_message' => self::texts('Danke, deine Anfrage ist angekommen. Wir kümmern uns darum.', 'Thank you, your request has arrived. We are looking into it.'),
            'mail_subject' => '[{form_title}] {field:topic} ({field:priority})',
            'confirmation' => self::confirmation(
                'Deine Supportanfrage an {site_name}', 'Your support request to {site_name}',
                "Hallo,\n\ndeine Supportanfrage vom {date} ist angekommen. Wir melden uns, sobald wir sie geprüft haben.\n\nViele Grüße\n{from_name}",
                "Hello,\n\nyour support request of {date} has arrived. We will get back to you once we have looked into it.\n\nKind regards\n{from_name}"
            ),
            'retention_days' => 365,
        ]);
    }

    /** @return array<string, mixed> */
    private static function feedback(): array
    {
        $contact = self::when('contact_me', 'equals', '1');

        return self::build('Feedback', 'feedback', [
            self::choice('radio', 'rating', 'Wie zufrieden bist du?', 'How satisfied are you?', [
                ['5', 'Sehr zufrieden', 'Very satisfied'], ['4', 'Zufrieden', 'Satisfied'], ['3', 'Teils, teils', 'Neutral'], ['2', 'Unzufrieden', 'Dissatisfied'], ['1', 'Sehr unzufrieden', 'Very dissatisfied'],
            ], ['required' => true, 'role' => 'subject']),
            self::field('textarea', 'good', 'Was gefällt dir?', 'What do you like?', ['validation' => ['max_length' => 2000]]),
            self::field('textarea', 'message', 'Was können wir besser machen?', 'What can we do better?', ['role' => 'message', 'validation' => ['max_length' => 2000]]),
            self::field('checkbox', 'contact_me', 'Ich möchte eine Antwort erhalten', 'I would like to receive a reply'),
            ['conditions' => $contact] + self::name(),
            ['conditions' => $contact] + self::email(),
            ['conditions' => $contact] + self::consent(),
        ], [
            'submit_label' => self::texts('Feedback senden', 'Send feedback'),
            'success_message' => self::texts('Danke für dein Feedback!', 'Thank you for your feedback!'),
            'mail_subject' => '[{form_title}] {field:rating}',
            'retention_days' => 365,
        ]);
    }

    /** @return array<string, mixed> */
    private static function application(): array
    {
        return self::build('Bewerbung', 'bewerbung', [
            self::field('text', 'position', 'Stelle', 'Position', ['required' => true, 'role' => 'subject', 'validation' => ['max_length' => 200]]),
            self::name(), self::email(),
            self::field('tel', 'phone', 'Telefon', 'Phone', ['width' => 'half']),
            self::field('date', 'available_from', 'Frühester Beginn', 'Available from', ['width' => 'half']),
            self::field('textarea', 'message', 'Anschreiben', 'Cover letter', ['role' => 'message', 'validation' => ['max_length' => 5000]]),
            self::field('file', 'documents', 'Unterlagen (PDF)', 'Documents (PDF)', ['required' => true, 'validation' => ['accept' => ['pdf'], 'max_files' => 5]]),
            self::consent(
                'Ich bin damit einverstanden, dass meine Angaben und Unterlagen für das Bewerbungsverfahren gespeichert und verarbeitet werden. Hinweise dazu stehen in der {privacy}.',
                'I agree that my details and documents are stored and processed for the application procedure. Details can be found in the {privacy}.'
            ),
        ], [
            'submit_label' => self::texts('Bewerbung absenden', 'Submit application'),
            'success_message' => self::texts('Danke für deine Bewerbung. Wir prüfen sie und melden uns.', 'Thank you for your application. We will review it and get back to you.'),
            'mail_subject' => '[{form_title}] {field:position} – {name}',
            'confirmation' => self::confirmation(
                'Deine Bewerbung bei {site_name}', 'Your application to {site_name}',
                "Hallo,\n\ndeine Bewerbung vom {date} ist angekommen. Wir prüfen sie und melden uns bei dir.\n\nViele Grüße\n{from_name}",
                "Hello,\n\nyour application of {date} has arrived. We will review it and get back to you.\n\nKind regards\n{from_name}"
            ),
            'retention_days' => 180,
        ]);
    }

    /** @return array<string, mixed> */
    private static function security(): array
    {
        return self::build('Sicherheitslücke melden', 'sicherheit', [
            self::text(
                'Beschreibe die Lücke so, dass wir sie nachstellen können. Bitte greife nicht auf Daten anderer zu und veröffentliche die Lücke erst, wenn wir sie geschlossen haben. Name und E-Mail-Adresse sind freiwillig.',
                'Describe the vulnerability so that we can reproduce it. Please do not access other people\'s data and do not publish the vulnerability until we have fixed it. Name and email address are optional.'
            ),
            ['required' => false] + self::name(), ['required' => false] + self::email(),
            self::choice('select', 'type', 'Art der Lücke', 'Type of vulnerability', [
                ['zugriff', 'Unberechtigter Zugriff', 'Unauthorised access'], ['einschleusung', 'Eingeschleuster Code (z. B. XSS, SQL)', 'Injected code (e.g. XSS, SQL)'], ['datenleck', 'Offene Daten', 'Exposed data'], ['sonstiges', 'Etwas anderes', 'Something else'],
            ], ['required' => true, 'role' => 'subject', 'width' => 'half']),
            self::field('text', 'location', 'Betroffene Adresse oder Funktion', 'Affected address or feature', ['required' => true, 'width' => 'half', 'validation' => ['max_length' => 500]]),
            self::message('Beschreibung und Schritte zum Nachstellen', 'Description and steps to reproduce'),
            self::field('textarea', 'impact', 'Mögliche Folgen', 'Possible impact', ['validation' => ['max_length' => 2000]]),
        ], [
            'submit_label' => self::texts('Meldung senden', 'Send report'),
            'success_message' => self::texts('Danke für deine Meldung. Wir prüfen sie umgehend.', 'Thank you for your report. We will look into it right away.'),
            'mail_subject' => '[{form_title}] {field:type}',
            'confirmation' => self::confirmation(
                'Deine Meldung an {site_name}', 'Your report to {site_name}',
                "Hallo,\n\ndeine Meldung vom {date} ist angekommen. Wir prüfen sie und melden uns bei Rückfragen.\n\nViele Grüße\n{from_name}",
                "Hello,\n\nyour report of {date} has arrived. We will look into it and get in touch if we have questions.\n\nKind regards\n{from_name}"
            ),
            'retention_days' => 730,
        ]);
    }

    /** @return array<string, mixed> */
    private static function privacy(): array
    {
        return self::build('Datenschutzanfrage', 'datenschutzanfrage', [
            self::choice('radio', 'request', 'Dein Anliegen', 'Your request', [
                ['auskunft', 'Auskunft über meine Daten (Art. 15 DSGVO)', 'Access to my data (Art. 15 GDPR)'],
                ['berichtigung', 'Berichtigung (Art. 16 DSGVO)', 'Rectification (Art. 16 GDPR)'],
                ['loeschung', 'Löschung (Art. 17 DSGVO)', 'Erasure (Art. 17 GDPR)'],
                ['einschraenkung', 'Einschränkung der Verarbeitung (Art. 18 DSGVO)', 'Restriction of processing (Art. 18 GDPR)'],
                ['uebertragung', 'Übertragung meiner Daten (Art. 20 DSGVO)', 'Portability of my data (Art. 20 GDPR)'],
                ['widerspruch', 'Widerspruch gegen die Verarbeitung (Art. 21 DSGVO)', 'Objection to processing (Art. 21 GDPR)'],
            ], ['required' => true, 'role' => 'subject']),
            self::name(), self::email(),
            self::field('text', 'account', 'Benutzername oder Kundennummer', 'Username or customer number', ['help' => self::texts('Hilft uns, deine Daten zu finden.', 'Helps us find your data.'), 'validation' => ['max_length' => 150]]),
            self::field('textarea', 'correction', 'Was sollen wir berichtigen?', 'What should we correct?', ['required' => true, 'validation' => ['max_length' => 2000], 'conditions' => self::when('request', 'equals', 'berichtigung')]),
            self::field('textarea', 'message', 'Ergänzende Angaben', 'Additional information', ['role' => 'message', 'validation' => ['max_length' => 2000]]),
            self::text(
                'Bevor wir Daten herausgeben oder löschen, prüfen wir, ob die Anfrage von dir stammt. Wir verwenden deine Angaben nur, um die Anfrage zu bearbeiten.',
                'Before we disclose or erase data, we check whether the request comes from you. We use your details only to process the request.'
            ),
        ], [
            'submit_label' => self::texts('Anfrage senden', 'Send request'),
            'success_message' => self::texts('Deine Anfrage ist angekommen. Wir antworten spätestens innerhalb eines Monats.', 'Your request has arrived. We will reply within one month at the latest.'),
            'mail_subject' => '[{form_title}] {field:request}',
            'confirmation' => self::confirmation(
                'Deine Datenschutzanfrage an {site_name}', 'Your privacy request to {site_name}',
                "Hallo,\n\ndeine Datenschutzanfrage ist am {date} eingegangen. Wir antworten spätestens innerhalb eines Monats.\n\nViele Grüße\n{from_name}",
                "Hello,\n\nyour privacy request was received on {date}. We will reply within one month at the latest.\n\nKind regards\n{from_name}"
            ),
            'retention_days' => 1095,
        ]);
    }

    /** @return array<string, mixed> */
    private static function withdrawal(): array
    {
        return self::build('Vertrag widerrufen', 'widerruf', [
            self::name(),
            ['help' => self::texts('An diese Adresse senden wir sofort die Eingangsbestätigung.', 'We immediately send the confirmation of receipt to this address.')] + self::email(),
            self::reference(),
            self::field('textarea', 'items', 'Was widerrufst du?', 'What are you withdrawing from?', ['help' => self::texts('Leer lassen, wenn du den ganzen Vertrag widerrufst.', 'Leave empty to withdraw from the entire contract.'), 'validation' => ['max_length' => 500]]),
        ], [
            'case_type' => FormCases::WITHDRAWAL,
            'intro' => self::texts('Hiermit kannst du einen online geschlossenen Vertrag widerrufen. Gründe musst du nicht nennen.', 'Here you can withdraw from a contract concluded online. You do not have to give any reasons.'),
            'submit_label' => self::texts('Widerruf bestätigen', 'Confirm withdrawal'),
            'mail_subject' => '[{form_title}] {case_number}',
            'confirmation' => self::confirmation(
                'Eingangsbestätigung deines Widerrufs {case_number}', 'Confirmation of receipt of your withdrawal {case_number}',
                "Hallo,\n\ndein Widerruf ist am {received_at} bei uns eingegangen.\n\nVorgangsnummer: {case_number}\n\nInhalt deiner Erklärung:\n{fields}\n\nDiese Nachricht bestätigt den Eingang. Bewahre sie bitte auf.\n\nViele Grüße\n{from_name}",
                "Hello,\n\nwe received your withdrawal on {received_at}.\n\nCase number: {case_number}\n\nContent of your declaration:\n{fields}\n\nThis message confirms receipt. Please keep it.\n\nKind regards\n{from_name}"
            ),
            'retention_days' => 1095,
        ]);
    }

    /** @return array<string, mixed> */
    private static function cancellation(): array
    {
        return self::build('Vertrag kündigen', 'kuendigung', [
            self::name(),
            ['help' => self::texts('An diese Adresse senden wir sofort die Eingangsbestätigung.', 'We immediately send the confirmation of receipt to this address.')] + self::email(),
            self::reference(),
            self::choice('radio', 'kind', 'Art der Kündigung', 'Type of cancellation', [
                ['ordentlich', 'Ordentliche Kündigung', 'Ordinary cancellation'], ['ausserordentlich', 'Außerordentliche Kündigung', 'Extraordinary cancellation'],
            ], ['required' => true, 'default' => 'ordentlich']),
            self::field('textarea', 'reason', 'Kündigungsgrund', 'Reason for cancellation', ['required' => true, 'validation' => ['max_length' => 500], 'conditions' => self::when('kind', 'equals', 'ausserordentlich')]),
            self::choice('radio', 'end', 'Der Vertrag soll enden', 'The contract should end', [
                ['fruehestmoeglich', 'Zum frühestmöglichen Zeitpunkt', 'At the earliest possible date'], ['datum', 'Zu einem bestimmten Datum', 'On a specific date'],
            ], ['required' => true, 'default' => 'fruehestmoeglich']),
            self::field('date', 'end_date', 'Vertragsende', 'End of contract', ['required' => true, 'width' => 'half', 'conditions' => self::when('end', 'equals', 'datum')]),
        ], [
            'case_type' => FormCases::CANCELLATION,
            'intro' => self::texts('Hiermit kannst du einen online geschlossenen Vertrag kündigen.', 'Here you can cancel a contract concluded online.'),
            'submit_label' => self::texts('jetzt kündigen', 'cancel now'),
            'mail_subject' => '[{form_title}] {case_number}',
            'confirmation' => self::confirmation(
                'Eingangsbestätigung deiner Kündigung {case_number}', 'Confirmation of receipt of your cancellation {case_number}',
                "Hallo,\n\ndeine Kündigung ist am {received_at} bei uns eingegangen.\n\nVorgangsnummer: {case_number}\n\nInhalt deiner Erklärung:\n{fields}\n\nDiese Nachricht bestätigt den Eingang. Bewahre sie bitte auf.\n\nViele Grüße\n{from_name}",
                "Hello,\n\nwe received your cancellation on {received_at}.\n\nCase number: {case_number}\n\nContent of your declaration:\n{fields}\n\nThis message confirms receipt. Please keep it.\n\nKind regards\n{from_name}"
            ),
            'retention_days' => 1095,
        ]);
    }

    // ── Bausteine ──────────────────────────────────────────────────────

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function build(string $title, string $key, array $fields, array $settings): array
    {
        return ['title' => $title, 'form_key' => $key, 'fields' => $fields, 'settings' => $settings];
    }

    /** @return array{de: string, en: string} */
    private static function texts(string $de, string $en): array
    {
        return ['de' => $de, 'en' => $en];
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function field(string $type, string $name, string $de, string $en, array $extra = []): array
    {
        return $extra + ['type' => $type, 'name' => $name, 'label' => self::texts($de, $en)];
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $options Wert, Deutsch, Englisch
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function choice(string $type, string $name, string $de, string $en, array $options, array $extra = []): array
    {
        return self::field($type, $name, $de, $en, $extra + [
            'options' => array_map(static fn (array $option): array => ['value' => $option[0], 'label' => self::texts($option[1], $option[2])], $options),
        ]);
    }

    /** @return array{match: string, rules: list<array{field: string, op: string, value: string}>} */
    private static function when(string $field, string $operator, string $value): array
    {
        return ['match' => 'all', 'rules' => [['field' => $field, 'op' => $operator, 'value' => $value]]];
    }

    /** @return array<string, mixed> */
    private static function name(): array
    {
        return self::field('text', 'name', 'Name', 'Name', ['role' => 'name', 'required' => true, 'width' => 'half', 'validation' => ['max_length' => 100]]);
    }

    /** @return array<string, mixed> */
    private static function email(): array
    {
        return self::field('email', 'email', 'E-Mail', 'Email', ['role' => 'email', 'required' => true, 'width' => 'half', 'validation' => ['max_length' => 200]]);
    }

    /** @return array<string, mixed> */
    private static function reference(): array
    {
        return self::field('text', 'reference', 'Bestell- oder Vertragsnummer', 'Order or contract number', [
            'role' => 'reference',
            'required' => true,
            'help' => self::texts('Steht in der Bestellbestätigung und auf der Rechnung. Ohne Nummer: Vertrag oder Paket beschreiben.', 'Shown in the order confirmation and on the invoice. Without a number: describe the contract or plan.'),
            'validation' => ['max_length' => 200],
        ]);
    }

    /** @return array<string, mixed> */
    private static function message(string $de, string $en): array
    {
        return self::field('textarea', 'message', $de, $en, ['role' => 'message', 'required' => true, 'validation' => ['max_length' => 5000]]);
    }

    /** @return array<string, mixed> */
    private static function consent(string $de = '', string $en = ''): array
    {
        return self::field('consent', 'privacy_consent', $de, $en, ['required' => true]);
    }

    /** @return array<string, mixed> */
    private static function text(string $de, string $en): array
    {
        return ['type' => 'paragraph', 'content' => self::texts($de, $en)];
    }

    /** @return array<string, mixed> */
    private static function confirmation(string $subjectDe, string $subjectEn, string $bodyDe, string $bodyEn): array
    {
        return ['enabled' => true, 'subject' => self::texts($subjectDe, $subjectEn), 'body' => self::texts($bodyDe, $bodyEn)];
    }
}
