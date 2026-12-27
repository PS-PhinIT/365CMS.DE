<?php
/**
 * Inline-CSP-Laufzeit im Frontend (Audit 4.3.6 PERF-14): `cms_csp_runtime_tags(true)` gibt `cms-csp-runtime.js` in jeder
 * HTML-Antwort inline aus. Vorher samt Doc-Kommentar, Kommentarzeilen und Einrückung (rund 7,8 KB), jetzt ohne sie; der Code
 * selbst bleibt Zeichen für Zeichen erhalten (nur Leerraum und ganze Kommentarzeilen entfallen).
 * Läuft in einem eigenen PHP-Prozess (die Funktion merkt sich die erste Ausgabe je Prozess).
 * Wird von TESTS/functions/run.php eingebunden.
 */

declare(strict_types=1);

T::run('CSP-Laufzeit inline ohne Kommentare und Einrückung (PERF-14)', static function (): void {
    $root = dirname(__DIR__, 2) . '/CMS/';
    $script = tempnam(sys_get_temp_dir(), 'cms-csp-inline');
    file_put_contents($script, '<?php define("ABSPATH", ' . var_export($root, true) . '); define("SITE_URL", "https://example.test");'
        . ' require ABSPATH . "includes/functions/options-runtime.php"; echo cms_csp_runtime_tags(true);');
    try {
        $html = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');
    } finally {
        @unlink($script);
    }

    $inline = preg_match('~<script id="cms-csp-runtime">(.*?)</script>~s', $html, $m) === 1 ? $m[1] : null;
    if (!T::check($inline !== null, 'Frontend-Variante gibt die Laufzeit inline aus', substr($html, 0, 300))) {
        return;
    }

    $original = (string) file_get_contents($root . 'assets/js/cms-csp-runtime.js');
    T::check(strlen($inline) < 5000, sprintf('inline %d Byte (Datei %d Byte, Grenze 5.000)', strlen($inline), strlen($original)));
    T::check(!str_contains($inline, '/*') && !str_contains($inline, '365CMS CSP-Runtime'), 'ohne Doc-Kommentar');
    T::check(preg_match('~^\s*//~m', $inline) !== 1, 'ohne Kommentarzeilen');
    T::check(preg_match('~^[ \t]~m', $inline) !== 1 && !str_contains($inline, "\n\n"), 'ohne Einrückung und Leerzeilen');
    T::check(str_contains($inline, "trustedTypes.createPolicy('default'"), 'Default-Policy weiterhin enthalten');

    // Code unverändert: Datei ohne Kopfkommentar und Kommentarzeilen, Leerraum entfernt = Ausgabe, Leerraum entfernt.
    $code = (string) preg_replace('~\A\s*/\*.*?\*/~s', '', $original);
    $code = implode("\n", array_filter(preg_split('/\R/', $code) ?: [], static fn (string $line): bool => !str_starts_with(ltrim($line), '//')));
    $squash = static fn (string $value): string => (string) preg_replace('/\s+/', '', $value);
    T::same($squash($code), $squash($inline), 'Code Zeichen für Zeichen erhalten (ohne Leerraum verglichen)');
    // Zeilenumbrüche bleiben (automatische Semikolons): gleiche Zahl Codezeilen.
    T::same(count(array_filter(preg_split('/\R/', $code) ?: [], static fn (string $line): bool => trim($line) !== '')), substr_count($inline, "\n") + 1, 'jede Codezeile bleibt eine eigene Zeile');
});
