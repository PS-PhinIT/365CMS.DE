<?php
/**
 * Audit 4.2.0 AP-16 (16.3): Verhalten unter Trusted Types, ohne Browser (Quelltextverträge).
 *
 * Im Browser geprüft (Nachtrag 13.12.2026, Skript TESTS/editorjs-csp/browser/trusted-types-site.cjs gegen eine Testinstallation):
 * keine Verletzung von `require-trusted-types-for` auf öffentlichen Seiten, im Mitgliederbereich und auf allen Admin-Seiten.
 * Hier wird festgehalten, worauf das beruht, und die Korrekturen aus dem Lauf:
 *  - CSP mit `trusted-types` und `require-trusted-types-for 'script'`, Default-Policy mit DOMPurify, String-zu-Skript gesperrt.
 *  - cookieconsent-init.js: Endlosrekursion ohne gespeicherte Entscheidung (TMP-AP16-6).
 *  - editor-init.js: Embed-Vorschau nur mit den Hosts aus frame-src, Link-Einfügen erzeugt wieder Embed-Blöcke (TMP-AP16-7).
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('Audit 4.2.0 AP-16 16.3: CSP verlangt Trusted Types, Default-Policy bereinigt mit DOMPurify', static function (): void {
    $security = (string) file_get_contents(ABSPATH . 'core/Security.php');
    T::same(2, substr_count($security, '"trusted-types cms365 default sanitize-html dompurify",'), 'erzwungene und Report-Only-CSP nennen die Policies');
    T::same(2, substr_count($security, "\"require-trusted-types-for 'script'\","), "erzwungene und Report-Only-CSP verlangen Trusted Types für 'script'");

    $runtime = (string) file_get_contents(ABSPATH . 'assets/js/cms-csp-runtime.js');
    T::check(str_contains($runtime, "trustedTypes.createPolicy('default', {"), 'cms-csp-runtime.js registriert die Default-Policy');
    T::check(str_contains($runtime, 'createHTML: sanitizeHtml,') && str_contains($runtime, 'return purify.sanitize(html, PURIFY_CONFIG);'), 'HTML-Zuweisungen laufen über DOMPurify');
    T::check((bool) preg_match('/function sanitizeHtml\(input\)\s*\{\s*var purify = getPurify\(\);\s*if \(!purify\) \{\s*return null;/', $runtime), 'ohne DOMPurify bleibt jede HTML-Zuweisung blockiert (fail closed)');
    T::check((bool) preg_match("/createScript: function \(\) \{\s*return null;\s*\}/", $runtime), 'String-zu-Skript (eval, new Function, script.text) bleibt gesperrt');
    T::check(str_contains($runtime, 'createScriptURL: allowSameOriginScriptUrl,') && str_contains($runtime, 'url.origin === window.location.origin'), 'Skript-URLs nur von der eigenen Website oder freigegebenen Analytics-Origins');
});

T::run('Audit 4.2.0 AP-16 16.3 (TMP-AP16-6): cookieconsent-init.js ruft sich ohne Entscheidung nicht selbst auf', static function (): void {
    $js = (string) file_get_contents(ABSPATH . 'assets/js/cookieconsent-init.js');
    $start = strpos($js, 'function getConsentPreferences()');
    $end = $start === false ? false : strpos($js, 'function getConfig()', $start);
    $body = $start !== false && $end !== false ? substr($js, $start, $end - $start) : '';
    T::check($body !== '', 'getConsentPreferences() gefunden');
    T::check(str_contains($body, 'cc.getUserPreferences !== getConsentPreferences'), 'Rückfall auf die API nur, wenn sie nicht dieselbe Funktion ist');
    T::check(str_contains($js, 'getUserPreferences: getConsentPreferences,'), 'die eigene API liefert getConsentPreferences (Grund der Prüfung)');
});

T::run('Audit 4.2.0 AP-16 16.3 (TMP-AP16-7): Embed-Vorschau im Editor passt zu frame-src', static function (): void {
    $js = (string) file_get_contents(ABSPATH . 'assets/js/editor-init.js');
    T::check(str_contains($js, "var CMS_EMBED_FRAME_SERVICES = { youtube: true, vimeo: true, gmaps: true };"), 'nur YouTube, Vimeo und Google Maps als iframe-Vorschau');
    T::check(str_contains($js, "'https://www.youtube-nocookie.com/embed/'") && str_contains($js, "'dnt=1'"), 'Vorschau-Adressen: youtube-nocookie.com und Vimeo mit dnt=1');
    T::check(str_contains($js, "services[key].html = '<div class=\"cms-embed-preview-unavailable\">"), 'andere Dienste zeigen einen Hinweis statt eines blockierten iframes');
    T::check(str_contains($js, "if (type === 'embed') {\n            normalizedBlock = { type: type, data: normalizeEmbedData(data) };"), 'gespeicherte Embed-Blöcke werden beim Laden auf dieselben Adressen umgestellt');
    T::check(str_contains($js, "if (html === '' && isEmbedServiceUrl(text)) {\n                return;\n            }"), 'eingefügter Link eines Embed-Dienstes wird an Editor.js weitergereicht');
    T::check(str_contains($js, 'gmaps: {') && str_contains($js, "embedUrl: 'https://www.google.com/maps/embed?pb=<%= remote_id %>'"), 'Google-Maps-Einbettungslinks werden als Embed erkannt');

    // Der Platzhalter-Text kommt als feste Zeichenkette über template.innerHTML des Embed-Plugins (Default-Policy, DOMPurify);
    // eigene Werte fließen nicht hinein.
    T::check(!preg_match("/services\\[key\\]\\.html = [^;]*\\+/", $js), 'Vorschau-Hinweis ohne zusammengesetzte Werte');
});
