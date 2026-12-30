<?php
/**
 * Formulare ohne Datenbank: bedingte Anzeige, Empfänger nach Auswahl, Platzhalter-Warnung, HTML-Mails und Vorlagen.
 *
 * Eingebunden von TESTS/forms/run.php.
 */

declare(strict_types=1);

use CMS\Services\Forms\FormCases;
use CMS\Services\Forms\FormFieldTypes;
use CMS\Services\Forms\FormMailer;
use CMS\Services\Forms\FormService;
use CMS\Services\Forms\FormTemplates;
use CMS\Services\Forms\FormValidator;

foreach (['FormI18n', 'FormFieldTypes', 'FormService', 'FormSettings', 'FormSubmissionService', 'FormCases', 'FormTemplates'] as $class) {
    require_once ABSPATH . 'core/Services/Forms/' . $class . '.php';
}
require_once ABSPATH . 'core/Services/Content/Translation/LocaleRegistry.php';
require_once ABSPATH . 'core/Services/FieldConditions.php';
require_once ABSPATH . 'core/Services/MailService.php';

$conditional = FormFieldTypes::normalizeFields([
    ['type' => 'radio', 'name' => 'art', 'options' => ['a', 'b'], 'required' => true],
    ['type' => 'text', 'name' => 'grund', 'required' => true, 'conditions' => ['rules' => [['field' => 'art', 'op' => 'equals', 'value' => 'b']]]],
    ['type' => 'text', 'name' => 'detail', 'required' => true, 'conditions' => ['rules' => [['field' => 'grund', 'op' => 'not_empty']]]],
]);

T::run('Bedingte Anzeige: ausgeblendete Felder zählen nicht', static function () use ($conditional): void {
    $hidden = FormValidator::validate($conditional, ['art' => 'a', 'grund' => 'heimlich', 'detail' => 'x'], 'de');
    T::same([['art' => 'a'], []], [$hidden['values'], $hidden['errors']], 'Werte verworfen, kein Pflichtfehler, auch bei verketteten Regeln');
    $shown = FormValidator::validate($conditional, ['art' => 'b'], 'de');
    T::same(['grund'], array_keys($shown['errors']), 'sichtbar gilt die Pflicht wieder');
    $all = FormValidator::validate($conditional, ['art' => 'b', 'grund' => 'g', 'detail' => 'd'], 'de');
    T::same([['art' => 'b', 'grund' => 'g', 'detail' => 'd'], []], [$all['values'], $all['errors']], 'verkettete Regeln treffen zu');
});

T::run('Bedingte Anzeige: ungültige Regeln entfallen beim Speichern', static function () use ($conditional): void {
    T::check(!isset($conditional[0]['conditions']), 'Feld ohne Regel bleibt ohne Eintrag');
    $rule = static fn (string $field): array => ['rules' => [['field' => $field, 'op' => 'not_empty']]];
    $fields = FormFieldTypes::normalizeFields([
        ['type' => 'file', 'name' => 'datei'], ['type' => 'heading', 'name' => 'titel', 'content' => 'T'],
        ['type' => 'text', 'name' => 'a', 'conditions' => $rule('a')], ['type' => 'text', 'name' => 'b', 'conditions' => $rule('fehlt')],
        ['type' => 'text', 'name' => 'c', 'conditions' => $rule('datei')], ['type' => 'text', 'name' => 'd', 'conditions' => $rule('titel')],
        ['type' => 'paragraph', 'name' => 'text', 'content' => 'Hinweis', 'conditions' => $rule('a')],
    ]);
    T::same(['text'], array_keys(FormFieldTypes::conditions($fields)), 'eigenes, fehlendes, Datei- und Textfeld sind keine Quelle');
    T::same($fields, FormFieldTypes::normalizeFields($fields), 'erneutes Speichern ändert nichts');
});

T::run('Empfänger nach Auswahlfeld', static function (): void {
    $settings = FormService::normalizeSettings([
        'recipients' => 'alle@example.test',
        'recipient_routing' => ['field' => 'thema', 'rules' => [
            ['value' => 'technik', 'emails' => 'technik@example.test, kaputt'], ['value' => 'verkauf', 'emails' => ['verkauf@example.test', 'chef@example.test']], ['value' => 'leer', 'emails' => ''],
        ]],
    ]);
    $form = ['settings' => $settings];
    T::same(2, count($settings['recipient_routing']['rules']), 'Regeln ohne gültige Adresse entfallen');
    T::same(['technik@example.test'], FormMailer::recipients($form, ['thema' => 'technik']), 'passender Wert');
    T::same(['technik@example.test', 'verkauf@example.test', 'chef@example.test'], FormMailer::recipients($form, ['thema' => ['technik', 'verkauf']]), 'Mehrfachauswahl');
    T::same(['alle@example.test'], FormMailer::recipients($form, ['thema' => 'anderes']), 'ohne Treffer gelten die Empfänger des Formulars');
    T::same(['alle@example.test'], FormMailer::recipients($form), 'ohne Werte ebenso');
    T::same(['field' => '', 'rules' => []], FormService::normalizeRouting(['field' => 'x', 'rules' => 'kaputt']), 'ungültige Angaben ergeben keine Regel');
});

T::run('Unbekannte Platzhalter werden genannt', static function (): void {
    $form = ['fields' => [['type' => 'text', 'name' => 'firma'], ['type' => 'heading', 'name' => 'titel']], 'settings' => FormService::normalizeSettings([
        'mail_subject' => '{form_title} {vorname}',
        'notification_body' => ['de' => '{field:firma} {field:titel}', 'en' => '{admin_url}'],
        'confirmation' => ['enabled' => true, 'subject' => ['de' => '{case_number}'], 'body' => ['en' => '{received_at} {field:alt} { frei }']],
    ])];
    T::same(['{vorname}', '{field:titel}', '{field:alt}'], FormMailer::unknownPlaceholders($form), 'nur die unbekannten');
});

T::run('HTML-Mails: Angaben maskiert, Tabelle, Textfassung', static function (): void {
    $html = FormMailer::html("Hallo {name} & Co.\nSiehe https://example.test/a?b=1&c=2.\n{fields}\n{admin_url}", [
        '{name}' => '<b>Ada</b> {fields}', '{fields}' => 'x', '{admin_url}' => 'https://example.test/admin?view=1',
    ], [['label' => 'A <i>', 'text' => "eins\n<script>alert(1)</script>"]]);
    T::check(!str_contains($html, '<script') && !str_contains($html, '<b>Ada') && str_contains($html, '&lt;b&gt;Ada&lt;/b&gt; {fields}'), 'Eingaben sind maskiert und werden nicht erneut ersetzt', $html);
    T::check(str_contains($html, '<a href="https://example.test/a?b=1&amp;c=2">') && str_contains($html, '<a href="https://example.test/admin?view=1">'), 'Links der Vorlage', $html);
    T::same(1, substr_count($html, '<table'), 'Angaben als Tabelle');
    $plain = (new ReflectionMethod(\CMS\Services\MailService::class, 'createPlainTextBody'))->invoke((new ReflectionClass(\CMS\Services\MailService::class))->newInstanceWithoutConstructor(), $html);
    T::check(str_contains($plain, "Hallo <b>Ada</b> {fields} & Co.\nSiehe https://example.test/a?b=1&c=2.\n"), 'Textfassung lesbar mit Umbrüchen', $plain);
});

T::run('Vorlagen: vollständig in beiden Sprachen und ohne unbekannte Platzhalter', static function (): void {
    foreach (FormTemplates::CATALOG as $key => $legal) {
        if ($key === FormTemplates::BLANK) {
            continue;
        }
        $definition = FormTemplates::definition($key);
        $fields = FormFieldTypes::normalizeFields($definition['fields']);
        $settings = FormService::normalizeSettings($definition['settings']);
        T::check($definition['title'] !== '' && $fields !== [], $key . ': Titel und Felder');
        T::same([], FormMailer::unknownPlaceholders(['fields' => $fields, 'settings' => $settings]), $key . ': Platzhalter bekannt');
        $raw = array_filter($definition['fields'], static fn (array $field): bool => isset($field['conditions']));
        T::same(count($raw), count(FormFieldTypes::conditions($fields)), $key . ': alle Regeln gelten');
        $missing = [];
        foreach ($fields as $field) {
            foreach ([$field['label'], ...array_column($field['options'], 'label'), $field['content'] ?? ['de' => 'x', 'en' => 'x'], $field['help']] as $texts) {
                if (($texts['de'] === '') !== ($texts['en'] === '')) {
                    $missing[] = $field['name'];
                }
            }
        }
        foreach (['submit_label', 'success_message', 'intro'] as $name) {
            if (($settings[$name]['de'] === '') !== ($settings[$name]['en'] === '')) {
                $missing[] = $name;
            }
        }
        T::same([], $missing, $key . ': Texte in Deutsch und Englisch');
        T::check($key === 'contact' || $settings['retention_days'] > 0, $key . ': eigene Löschfrist');
    }
    $cancel = FormService::normalizeSettings(['case_type' => FormCases::CANCELLATION, 'store_submissions' => false, 'confirmation' => ['enabled' => false]]);
    T::check($cancel['store_submissions'] && $cancel['confirmation']['enabled'], 'Kündigung: Speichern und Bestätigen sind nicht abschaltbar');
    T::same('', FormService::normalizeSettings(['case_type' => 'fremd'])['case_type'], 'unbekannte Verwendung entfällt');
});
