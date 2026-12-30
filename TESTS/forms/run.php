<?php
/**
 * Formulare im Betrieb: zu große Absendungen, wirksame Dateigrenze, Platzhalter und Löschen samt wartender Mails; dazu
 * Vorlagen, bedingte Anzeige, Empfängerregeln und die Widerrufs- und Kündigungsfunktion (rules.php, templates.php).
 *
 * Braucht `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER` (LiveSite); ohne Datenbank läuft nur Teil 1.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/forms/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once ABSPATH . 'core/Services/Forms/FormValidator.php';
require_once ABSPATH . 'core/Services/Forms/FormMailer.php';

use CMS\Services\Forms\FormMailer;
use CMS\Services\Forms\FormValidator;

T::run('Dateigrenze: genannt wird der kleinste wirksame Wert', static function (): void {
    $server = min(array_filter([FormValidator::iniKb('upload_max_filesize'), FormValidator::iniKb('post_max_size')]) ?: [PHP_INT_MAX]);
    T::same(min(50 * 1024 * 1024, $server), FormValidator::maxKb([], ['upload_max_kb' => 50 * 1024 * 1024]), 'die PHP-Grenze begrenzt die Einstellung');
    T::same(100, FormValidator::maxKb(['max_size_kb' => 100], ['upload_max_kb' => 200]), 'eine kleinere Grenze am Feld gilt weiter');
    T::same(200, FormValidator::maxKb([], ['upload_max_kb' => 200]), 'eine kleinere globale Grenze gilt weiter');
});

T::run('Platzhalter: unbekannte verschwinden, eingegebener Text bleibt', static function (): void {
    $vars = ['{name}' => 'Ada', '{message}' => 'Text mit {name} und {field:x} und {irgendwas}'];
    T::same('Hallo Ada, : Text mit {name} und {field:x} und {irgendwas}', FormMailer::replace('Hallo {name}, {vorname}{field:alt}: {message}', $vars), 'nur die Vorlage wird bereinigt');
    T::same('{ kein Platzhalter } {1}', FormMailer::replace('{ kein Platzhalter } {1}', $vars), 'andere Klammern bleiben');
});

require __DIR__ . '/rules.php';

if (!LiveSite::configured()) {
    T::info('Teil 2 ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('forms');
$pdo = $site->pdo();

T::run('Absendung über post_max_size: Meldung statt leerem Formular', static function () use ($site): void {
    $limit = FormValidator::iniKb('post_max_size');
    if ($limit <= 0 || $limit > 64 * 1024) {
        T::info('post_max_size ist hier unbegrenzt oder zu groß für den Test');

        return;
    }
    $jar = $site->newJar();
    $page = $site->request('/contact', $jar);
    preg_match('/name="cms_form" value="([^"]+)"/', $page['body'], $match);
    $key = $match[1] ?? '';
    T::check($key !== '', 'Kontaktformular vorhanden');
    $huge = ['cms_form' => $key, 'fields[nachricht]' => str_repeat('x', ($limit + 64) * 1024)];
    foreach (['/contact', '/contact/' . $key] as $path) {
        $response = $site->request($path, $jar, $huge);
        T::same(303, $response['status'], $path . ': zurück zum Formular');
        $after = $site->request('/contact/' . $key, $jar);
        T::check(str_contains($after['body'], 'sind zu groß (höchstens ' . FormValidator::formatKb($limit) . ')'), $path . ': Meldung nennt die Grenze');
    }
    $api = $site->request('/api/contact/' . $key . '/submit', $jar, $huge);
    T::check($api['status'] === 413 && str_contains($api['body'], 'zu gro'), 'Schnittstelle: 413 mit Meldung', $api['status'] . ' ' . substr($api['body'], 0, 200));
    T::check(!str_contains($site->request('/contact', $site->newJar())['body'], 'sind zu groß'), 'normale Aufrufe zeigen keine Meldung');
});

T::run('Eingang löschen entfernt auch seine Mails', static function () use ($site, $pdo): void {
    $formId = (int) $pdo->query('SELECT id FROM cms_form_forms ORDER BY id LIMIT 1')->fetchColumn();
    foreach ([1, 2, 12] as $id) {
        $pdo->exec("INSERT INTO cms_form_submissions (id, form_id, status, sender_email, data_json) VALUES ({$id}, {$formId}, 'new', 'a{$id}@example.test', '{}')");
        $pdo->exec("INSERT INTO cms_mail_queue (recipient, subject, body, source, status) VALUES ('x@example.test', 'S', 'geheim {$id}', 'forms:{$id}', '" . ($id === 2 ? 'sent' : 'pending') . "')");
    }
    $pdo->exec("INSERT INTO cms_mail_queue (recipient, subject, body, source) VALUES ('x@example.test', 'S', 'andere', 'forms')");
    $output = $site->runPhp('$s = CMS\\Services\\Forms\\FormSubmissionService::getInstance(); echo $s->deleteMany([1]), $s->deletePermanently(2) ? "ja" : "nein";');
    T::same('1ja', trim($output), 'beide Löschwege melden Erfolg');
    T::same(['andere', 'geheim 12'], $pdo->query('SELECT body FROM cms_mail_queue ORDER BY body')->fetchAll(PDO::FETCH_COLUMN), 'fremde Mails bleiben');
});

require __DIR__ . '/templates.php';

T::finish();
