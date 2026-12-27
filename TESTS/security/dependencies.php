<?php
/**
 * Gebündelte Bibliotheken (ohne Datenbank, ohne Netzwerk): Die Bibliotheken liegen als Kopie unter CMS/assets/.
 * Diese Prüfungen halten die ausgelieferten Bundles und DOC/assets/README.md zusammen. Die Spiegel-Manifeste unter
 * .github/deps/, .github/dependabot.yml und .github/workflows/security.yml wurden am 27.12.2026 (a48e4ba) gelöscht;
 * Prüfungen, deren einziger Gegenstand diese Dateien waren, sind entfernt. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

$depsRoot = dirname(ABSPATH);
$depsRead = static fn (string $relative): string => (string) @file_get_contents($depsRoot . '/' . $relative);
$depsJson = static function (string $relative) use ($depsRead): array {
    $data = json_decode($depsRead($relative), true);

    return is_array($data) ? $data : [];
};
$depsNormalize = static fn (string $version): string => ltrim($version, 'v');

/**
 * Liest aus den Paket-Tabellen in DOC/assets/README.md die Spalte „Runtime-Stand“ (Paket => Version).
 * Zeilen ohne führende Versionsnummer (lokal gebaute Plugins) werden ausgelassen.
 */
$depsDocVersions = static function () use ($depsRead): array {
    $versions = [];
    foreach (preg_split('/\R/', $depsRead('DOC/assets/README.md')) ?: [] as $line) {
        if (preg_match('/^\| [^|]+ \| `([^` ]+)[^`]*` \| `CMS\/assets\/[^|]*\| (\d+(?:\.\d+)+)[^|]*\|/', $line, $m) === 1) {
            $versions[$m[1]] = $m[2];
        }
    }

    return $versions;
};

// Prüfung „Dependabot überwacht nur vorhandene Manifeste“ entfernt: .github/dependabot.yml und .github/deps/ wurden am 27.12.2026 gelöscht.

// Die Abgleiche Manifest ↔ Lockdatei (.github/deps/composer.json, composer.lock) sind mit den Dateien entfallen; die Versionen,
// die sich aus den Bundles selbst lesen lassen, prüft der Test weiter gegen die Spalte „Runtime-Stand“ in DOC/assets/README.md.
T::run('Abhängigkeiten: PHP-Bundles entsprechen DOC/assets/README.md', static function () use ($depsJson, $depsRead, $depsNormalize, $depsDocVersions): void {
    $documented = $depsDocVersions();
    T::check(count($documented) >= 60, 'DOC/assets/README.md führt die gebündelten Pakete mit Runtime-Stand', 'Anzahl: ' . count($documented));

    // Dompdf-Bundle: die Version steht in der VERSION-Datei bzw. im composer.json des Pakets.
    T::same((string) ($documented['dompdf/dompdf'] ?? ''), $depsNormalize(trim($depsRead('CMS/assets/dompdf/VERSION'))), 'Dompdf-Bundle dompdf/dompdf entspricht DOC/assets/README.md');
    foreach (['dompdf-php-font-lib', 'dompdf-php-svg-lib', 'masterminds-html5', 'sabberworm-php-css-parser'] as $dir) {
        $manifest = $depsJson('CMS/assets/' . $dir . '/composer.json');
        $name = (string) ($manifest['name'] ?? $dir);
        T::same((string) ($documented[$name] ?? ''), $depsNormalize((string) ($manifest['version'] ?? '')), 'Dompdf-Bundle ' . $name . ' entspricht DOC/assets/README.md');
    }

    preg_match("/const VERSION = '([^']+)'/", $depsRead('CMS/assets/htmlpurifier/HTMLPurifier.php'), $purifier);
    T::same((string) ($documented['ezyang/htmlpurifier'] ?? ''), $purifier[1] ?? '', 'HTMLPurifier::VERSION entspricht DOC/assets/README.md');
    T::same(
        (string) ($documented['poliander/cron'] ?? ''),
        (string) ($depsJson('CMS/assets/cron/composer.json')['version'] ?? ''),
        'poliander/cron entspricht DOC/assets/README.md'
    );
});

/** Pakete des CommonMark-Bündels (PR #2b, CMS/assets/commonmark/commonmark.php). */
const DEPS_COMMONMARK_PACKAGES = ['league/commonmark', 'league/config', 'dflydev/dot-access-data', 'nette/schema', 'nette/utils'];

T::run('Abhängigkeiten: CommonMark-Bündel entspricht Doku, Prüfsumme und Lizenz', static function () use ($depsRoot, $depsRead, $depsDocVersions): void {
    // Stände und dist-Referenzen stehen seit dem Wegfall von .github/deps/composer.lock nur noch in DOC/assets/commonmark/README.md.
    $readme = $depsRead('DOC/assets/commonmark/README.md');
    $lock = [];
    preg_match_all('/^\| `([a-z0-9\/.-]+)` \| (\d+\.\d+\.\d+) \| `([0-9a-f]{40})` \|/m', $readme, $tableRows, PREG_SET_ORDER);
    foreach ($tableRows as [, $package, $version, $ref]) {
        $lock[$package] = ['version' => $version, 'ref' => $ref];
    }
    T::same(DEPS_COMMONMARK_PACKAGES, array_keys($lock), 'DOC/assets/commonmark/README.md nennt genau die fünf Pakete mit Version und dist-Referenz');
    $documented = $depsDocVersions();
    foreach (DEPS_COMMONMARK_PACKAGES as $package) {
        T::same($lock[$package]['version'] ?? '?', (string) ($documented[$package] ?? ''), 'DOC/assets/README.md nennt ' . $package . ' im Stand des Bündels');
    }

    $bundle = str_replace(["\r\n", "\r"], "\n", $depsRead('CMS/assets/commonmark/commonmark.php'));
    $license = str_replace(["\r\n", "\r"], "\n", $depsRead('CMS/assets/commonmark/LICENSE'));
    T::check($bundle !== '' && $license !== '', 'CMS/assets/commonmark/commonmark.php und LICENSE liegen vor');
    $entries = array_values(array_diff(scandir($depsRoot . '/CMS/assets/commonmark') ?: [], ['.', '..']));
    sort($entries);
    T::same(['LICENSE', 'commonmark.php'], $entries, 'CMS/assets/commonmark/ enthält genau diese zwei Dateien');

    // Kopf des Bündels: je Paket eine Zeile „Paket Version dist-Ref“ wie in der Lockdatei, in der Reihenfolge des Build-Skripts.
    $head = substr($bundle, 0, (int) strpos($bundle, '*/'));
    preg_match_all('/^ \*   (\S+)\s+(\d+\.\d+\.\d+)\s+([0-9a-f]{40})$/m', $head, $rows, PREG_SET_ORDER);
    $header = [];
    foreach ($rows as [, $package, $version, $ref]) {
        $header[$package] = ['version' => $version, 'ref' => $ref];
    }
    T::same(DEPS_COMMONMARK_PACKAGES, array_keys($header), 'Kopf des Bündels nennt genau die fünf Pakete');
    T::same($lock, $header, 'Kopfzeilen des Bündels (Version, dist-Referenz) = DOC/assets/commonmark/README.md');
    T::check(str_contains($head, 'GENERIERT, nicht von Hand ändern'), 'Kopf kennzeichnet die Datei als generiert');
    T::check(str_starts_with(substr($bundle, strlen($head)), "*/\n\ndeclare(strict_types=1);\n\nnamespace {\n    if (!\\defined('ABSPATH')) {\n        return;\n    }\n}\n"), 'nach dem Kopf: declare(strict_types=1) und Wächter ohne ABSPATH');
    T::same(1, substr_count($bundle, 'declare(strict_types=1);'), 'genau ein declare(strict_types=1)');

    // Nur Namensräume unter CMS\Vendor\ (außer dem Wächter-Block `namespace {`).
    preg_match_all('/^namespace\b(.*)$/m', $bundle, $spaces);
    $foreign = array_values(array_filter($spaces[1], static fn (string $rest): bool => $rest !== ' {' && preg_match('/^ CMS\\\\Vendor\\\\(?:League\\\\CommonMark|League\\\\Config|Dflydev\\\\DotAccessData|Nette)(?:\\\\[A-Za-z0-9_]+)* \{$/', $rest) !== 1));
    T::check(count($spaces[1]) > 100, 'Bündel besteht aus geklammerten namespace-Blöcken (' . count($spaces[1]) . ')');
    T::same([], $foreign, 'keine namespace-Zeile außer „namespace {“ und „namespace CMS\\Vendor\\…“');
    // Einfuhren auf oberster Ebene (Spalte 0) und voll qualifizierte Namen tragen das Präfix; Trait-Einfuhren in Klassen lösen über diese Aliase auf.
    $unscoped = [];
    $closing = 0;
    foreach (token_get_all($bundle) as $token) {
        if (is_array($token) && $token[0] === T_NAME_FULLY_QUALIFIED && preg_match('/^\\\\(?:League|Nette|Dflydev)\\\\/', $token[1]) === 1) {
            $unscoped[] = $token[1];
        }
        $closing += is_array($token) && $token[0] === T_CLOSE_TAG ? 1 : 0;
    }
    preg_match_all('/^use\s+((?:League|Nette|Dflydev)\\\\[^;]*);/m', $bundle, $imports);
    T::same([], array_values(array_unique(array_merge($unscoped, $imports[1]))), 'keine ungescopten Einfuhren oder voll qualifizierten Namen League\\, Nette\\, Dflydev\\');
    T::same(0, $closing, 'kein schließendes ?> im Bündel');

    // Prüfsummen über LF-normalisierte Bytes = Werte in DOC/assets/commonmark/README.md.
    preg_match_all('/^\| `(commonmark\.php|LICENSE)` \| (\d+) \| `([0-9a-f]{64})` \|$/m', $readme, $sums, PREG_SET_ORDER);
    $documented = [];
    foreach ($sums as [, $file, $bytes, $sha]) {
        $documented[$file] = [(int) $bytes, $sha];
    }
    T::same(['commonmark.php' => [strlen($bundle), hash('sha256', $bundle)], 'LICENSE' => [strlen($license), hash('sha256', $license)]], $documented, 'Bytes und SHA-256 von commonmark.php und LICENSE = DOC/assets/commonmark/README.md');
    foreach (DEPS_COMMONMARK_PACKAGES as $package) {
        T::check(preg_match('/^-{72}\n' . preg_quote($package . ' ' . ($lock[$package]['version'] ?? '?') . ' (' . ($lock[$package]['ref'] ?? '?') . ')', '/') . '\n-{72}\n\n\S/m', $license) === 1, 'LICENSE enthält den Lizenztext von ' . $package . ' ' . ($lock[$package]['version'] ?? '?'));
    }
    T::check(preg_match('#^CMS/assets/commonmark/\* -text$#m', $depsRead('.gitattributes')) === 1, '.gitattributes: CMS/assets/commonmark/* -text (Zeilenenden stabil)');

    // Neubau mit --verify entfällt: das Build-Skript und die Lockdatei (.github/deps/) wurden am 27.12.2026 gelöscht.
});

// Die Abgleiche mit .github/deps/package.json und package-lock.json sind mit den Dateien entfallen; die Versionen in den
// JS-Bundles prüft der Test weiter gegen DOC/assets/README.md.
T::run('Abhängigkeiten: JS-Bundles entsprechen DOC/assets/README.md', static function () use ($depsRead, $depsDocVersions): void {
    $documented = $depsDocVersions();
    $readme = $depsRead('DOC/assets/README.md');
    $pins = $documented;
    // Bootstrap steckt in tabler.min.js und hat keine eigene Tabellenzeile; der Stand steht im Hinweis zu @tabler/core.
    $pins['bootstrap'] = preg_match('/`@tabler\/core` [0-9.]+ enthält in `tabler\.min\.js` Bootstrap `(\d+\.\d+\.\d+)`/', $readme, $bootstrapDoc) === 1 ? $bootstrapDoc[1] : '';

    // Versionen, die sich aus den ausgelieferten Dateien selbst lesen lassen.
    $markers = [
        'dompurify' => ['CMS/assets/dompurify/purify.min.js', '/DOMPurify (\d+\.\d+\.\d+)/'],
        'photoswipe' => ['CMS/assets/photoswipe/photoswipe.esm.min.js', '/PhotoSwipe (\d+\.\d+\.\d+)/'],
        '@tabler/core' => ['CMS/assets/tabler/js/tabler.min.js', '/Tabler v(\d+\.\d+\.\d+)/'],
        'bootstrap' => ['CMS/assets/tabler/js/tabler.min.js', '/VERSION\(\)\{return"(\d+\.\d+\.\d+)"/'],
        '@tabler/icons-webfont' => ['CMS/assets/tabler-icons/tabler-icons.min.css', '/Tabler Icons (\d+\.\d+\.\d+)/'],
        '@editorjs/editorjs' => ['CMS/assets/editorjs/editorjs.umd.js', '/version:"(\d+\.\d+\.\d+)"/'],
    ];
    foreach ($markers as $package => [$file, $pattern]) {
        preg_match($pattern, $depsRead($file), $m);
        T::same((string) ($pins[$package] ?? ''), $m[1] ?? '', $package . ': Version im Bundle entspricht DOC/assets/README.md');
    }

    // anchor.umd.js ist der Build von @coolbytes/editorjs-anchor (Global „Anchor“), nicht von editorjs-anchor
    // (Global „AnchorTune“); bis 4.2.15 stand hier das falsche Paket (Audit AP-16.2).
    $anchor = $depsRead('CMS/assets/editorjs/anchor.umd.js');
    T::check(
        str_contains($anchor, 'define("Anchor",[],t)') && !str_contains($anchor, 'AnchorTune')
            && isset($documented['@coolbytes/editorjs-anchor']) && !isset($documented['editorjs-anchor']),
        'anchor.umd.js: DOC/assets/README.md führt das Paket, aus dem das Bundle stammt'
    );
});

// Prüfung „Trivy-Job bricht bei behebbaren HIGH/CRITICAL-Funden ab“ entfernt: .github/workflows/security.yml wurde am 27.12.2026 gelöscht.

T::run('Abhängigkeiten: SunEditor ist der korrigierte Stand und lässt keine iframes zu', static function () use ($depsRead, $depsDocVersions): void {
    $version = (string) ($depsDocVersions()['suneditor'] ?? '0');
    T::check(version_compare($version, '3.4.3', '>='), 'DOC/assets/README.md führt SunEditor >= 3.4.3', $version);

    $bundle = $depsRead('CMS/assets/suneditor/suneditor.min.js');
    // Merkmale der korrigierten Fassung: Option allowedURLProtocols (ab 3.4.0) und srcdoc-Filter.
    T::check(str_contains($bundle, 'allowedURLProtocols'), 'Bundle kennt allowedURLProtocols (ab 3.4.0)');
    T::check(str_contains($bundle, 'srcdoc'), 'Bundle filtert srcdoc');
    // Das Quellarchiv liegt seit dem Umzug von CMS_ASSETS in einem privaten Repository und ist hier nicht mehr prüfbar. Die Herkunft
    // belegen die dokumentierten SHA-256-Werte der Runtime-Dateien (unverändert aus dem npm-Paket übernommen).
    $suneditorDoc = $depsRead('DOC/assets/suneditor/README.md');
    foreach (['suneditor.min.js' => 'CMS/assets/suneditor/suneditor.min.js', 'css/suneditor.min.css' => 'CMS/assets/suneditor/css/suneditor.min.css', 'lang/de.js' => 'CMS/assets/suneditor/lang/de.js'] as $label => $path) {
        $documented = preg_match('/`' . preg_quote($label, '/') . '` `([0-9a-f]{64})`/', $suneditorDoc, $hashMatch) === 1 ? $hashMatch[1] : '';
        T::same($documented, hash('sha256', $depsRead($path)), 'SHA-256 von ' . $label . ' = DOC/assets/suneditor/README.md');
    }

    $service = $depsRead('CMS/core/Services/EditorService.php');
    T::check(str_contains($service, "elementBlacklist: 'iframe'"), 'EditorService sperrt iframe-Elemente');
    T::check(str_contains($service, 'data-se-iframe-holder-attrs'), 'EditorService sperrt die iframe-Platzhalter-Attribute');
    T::check(preg_match('/attributeWhitelist:\s*\{[^}]*iframe:/', $service) !== 1, 'attributeWhitelist enthält keinen iframe-Eintrag mehr');
});
