<?php
/**
 * Audit 4.2.0 (AP-04, Punkt 04.10): Die öffentliche Webansicht einer Kampagne bereinigt den Inhalt bei der Ausgabe.
 * Ohne Datenbank. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

if (!defined('SITE_URL')) {
    define('SITE_URL', 'https://example.test');
}

T::run('AP-04 / 04.10: Newsletter-Webansicht gibt keinen ungefilterten Kampagneninhalt aus', static function (): void {
    $campaign = [
        'id' => 1, 'subject' => 'Betreff', 'template_id' => 0, 'preview_text' => '', 'locale' => 'de', 'content_text' => '',
        // So kann der Inhalt aus älteren Beständen oder direkt geschriebenen Daten stammen (beim Speichern im Admin wird bereinigt).
        'content_html' => '<p>Hallo {{first_name}}</p><img src=x onerror="alert(1)"><script>alert(2)</script>'
            . '<a href="javascript:alert(3)">x</a><svg onload="alert(4)"></svg><iframe src="https://evil.test/"></iframe>'
            . '<a href="{{unsubscribe_url}}">Abmelden</a>',
    ];
    $html = \CMS\Services\Newsletter\NewsletterMailer::renderWebVersion($campaign, null, 'de');

    T::check(stripos($html, '<script') === false, 'kein <script>');
    T::check(preg_match('/\son[a-z]+\s*=/i', $html) !== 1, 'keine Event-Handler (on…=)');
    T::check(stripos($html, 'javascript:') === false, 'keine javascript:-URL');
    T::check(stripos($html, '<iframe') === false && stripos($html, '<svg') === false, 'kein <iframe>, kein <svg>');
    T::check(str_contains($html, '<p>Hallo '), 'normaler Inhalt bleibt erhalten');
    T::check(!str_contains($html, '{{'), 'Platzhalter werden ersetzt (Bereinigung lässt sie stehen)');
    T::check(str_contains($html, 'https://example.test/newsletter'), 'Abmelde-Platzhalter wird zum Link der Website');
});
