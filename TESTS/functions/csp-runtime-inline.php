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

T::run('CSP-Laufzeit inline: Template-Literale und mehrzeilige Zeichenketten bleiben unverändert (PERF-14)', static function (): void {
    $root = dirname(__DIR__, 2) . '/CMS/';
    $render = static function (string $runtimeSource) use ($root): ?string {
        $assets = sys_get_temp_dir() . '/cms-csp-inline-assets-' . bin2hex(random_bytes(4));
        mkdir($assets . '/js', 0777, true);
        file_put_contents($assets . '/js/cms-csp-runtime.js', $runtimeSource);
        $script = tempnam(sys_get_temp_dir(), 'cms-csp-inline');
        file_put_contents($script, '<?php define("ABSPATH", ' . var_export($root, true) . '); define("ASSETS_PATH", ' . var_export($assets . '/', true) . ');'
            . ' define("SITE_URL", "https://example.test"); require ABSPATH . "includes/functions/options-runtime.php"; echo cms_csp_runtime_tags(true);');
        try {
            $html = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');
        } finally {
            @unlink($script);
            @unlink($assets . '/js/cms-csp-runtime.js');
            @rmdir($assets . '/js');
            @rmdir($assets);
        }

        return preg_match('~<script id="cms-csp-runtime">(.*?)</script>~s', $html, $m) === 1 ? $m[1] : null;
    };

    $literal = "const html = `<p>\n    eingerückt\n// x\n</p>`;";
    $source = "/** Kopf */\n(function () {\n    // Kommentar\n    " . $literal . "\n    var s = 'a\\\n    b';\n})();\n";
    $inline = $render($source);
    T::check($inline !== null && str_contains($inline, $literal), 'mehrzeiliges Template-Literal byteweise erhalten (Einrückung und Zeile „// x“)', (string) $inline);
    T::check($inline !== null && str_contains($inline, "var s = 'a\\\n    b';"), 'Zeichenkette mit Zeilenfortsetzung (Backslash am Zeilenende) byteweise erhalten', (string) $inline);

    // Ohne solche Konstrukte wird weiter gekürzt.
    $plain = $render("/** Kopf */\n(function () {\n    // Kommentar mit `Backtick`\n    /* Block\n     * `auch hier`\n     */\n    var a = 1;\n})();\n");
    T::same("(function () {\n/* Block\n* `auch hier`\n*/\nvar a = 1;\n})();", $plain, 'ohne Template-Literal: Kommentarzeilen und Einrückung entfernt (Backtick nur in Kommentarzeilen)');

    // Die ausgelieferte Datei bleibt gekürzt: Backticks nur in Kommentarzeilen.
    $shipped = (string) file_get_contents($root . 'assets/js/cms-csp-runtime.js');
    $codeLines = array_filter(preg_split('/\R/', (string) preg_replace('~\A\s*/\*.*?\*/~s', '', $shipped)) ?: [], static fn (string $line): bool => !preg_match('~^\s*(//|\*|/\*)~', $line));
    T::same([], array_values(array_filter($codeLines, static fn (string $line): bool => str_contains($line, '`') || str_ends_with(rtrim($line), '\\'))), 'cms-csp-runtime.js: kein Backtick und keine Zeilenfortsetzung außerhalb von Kommentarzeilen (Inline-Fassung wird gekürzt)');
});
