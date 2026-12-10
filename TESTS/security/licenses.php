<?php
/**
 * Lizenz (AGPL-3.0-or-later) und Lizenzhinweise der eingebundenen Komponenten.
 * - LICENSE (Wurzel) und CMS/LICENSE enthalten denselben, unveränderten AGPL-3.0-Text.
 * - Jede Komponente unter CMS/assets/ und CMS/vendor/dompdf/ steht in CMS/THIRD-PARTY-NOTICES.md,
 *   jeder dort genannte Lizenztext liegt vor.
 * - Jede Lizenz aus DOC/assets/README.md ist mit AGPL-3.0 vereinbar.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('Lizenz: LICENSE und CMS/LICENSE sind der AGPL-3.0-Text', static function (): void {
    $root = dirname(ABSPATH);
    $rootLicense = (string) file_get_contents($root . '/LICENSE');
    $cmsLicense = (string) file_get_contents(ABSPATH . 'LICENSE');
    T::same('0d96a4ff68ad6d4b6f1f30f713b18d5184912ba8dd389f86aa7710db079abcb0', hash('sha256', $rootLicense), 'LICENSE ist der unveränderte Text von gnu.org/licenses/agpl-3.0.txt');
    T::same($rootLicense, $cmsLicense, 'CMS/LICENSE (Paketinhalt) gleich LICENSE');
    $notices = (string) file_get_contents(ABSPATH . 'THIRD-PARTY-NOTICES.md');
    T::check(str_contains($notices, 'either version 3 of the License, or (at your option) any') && str_contains($notices, '`AGPL-3.0-or-later`'), 'Hinweis nennt AGPL-3.0 „or later“');
    $readme = (string) file_get_contents($root . '/README.md');
    T::check(substr_count($readme, 'AGPL-3.0-or-later') >= 2, 'README nennt die Lizenz (EN und DE)');
});

T::run('Lizenz: jede eingebundene Komponente hat einen Hinweis und einen Lizenztext', static function (): void {
    $notices = (string) file_get_contents(ABSPATH . 'THIRD-PARTY-NOTICES.md');
    $own = ['css', 'js', 'images'];
    foreach (glob(ABSPATH . 'assets/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $name = basename($dir);
        if (in_array($name, $own, true)) {
            continue;
        }
        T::check(str_contains($notices, '`assets/' . $name . '/'), 'THIRD-PARTY-NOTICES nennt assets/' . $name);
    }
    foreach (['dompdf/dompdf/dompdf', 'dompdf/dompdf/php-font-lib', 'dompdf/dompdf/php-svg-lib', 'dompdf/masterminds/html5', 'dompdf/sabberworm/php-css-parser'] as $package) {
        T::check(str_contains($notices, '`vendor/' . $package . '/'), 'THIRD-PARTY-NOTICES nennt vendor/' . $package);
    }
    preg_match_all('/^\| [^|]+ \| [^|]+ \| [^|]+ \| [^|]+ \| ([^|]+) \|/m', $notices, $rows);
    $checked = 0;
    foreach ($rows[1] as $cell) {
        preg_match_all('/`((?:licenses|assets|vendor)\/[^`]+)`/', $cell, $paths);
        foreach ($paths[1] as $path) {
            $checked++;
            T::check(is_file(ABSPATH . $path) && filesize(ABSPATH . $path) > 200, 'Lizenztext vorhanden: ' . $path);
        }
    }
    T::check($checked >= 80, 'Lizenzspalte ausgewertet (' . $checked . ' Verweise)');
    $cron = (string) file_get_contents(ABSPATH . 'licenses/poliander-cron.txt');
    T::check(str_contains($cron, 'GNU GENERAL PUBLIC LICENSE') && str_contains($cron, 'Version 3, 29 June 2007'), 'GPL-3.0-Text für poliander/cron (und php-svg-lib, LGPL-3.0) liegt bei');
    $purifier = (string) file_get_contents(ABSPATH . 'licenses/htmlpurifier.txt');
    T::check(str_contains($purifier, 'GNU LESSER GENERAL PUBLIC LICENSE') && str_contains($purifier, 'Version 2.1'), 'LGPL-2.1-Text für HTMLPurifier liegt bei');
});

T::run('Lizenz: alle Komponentenlizenzen sind mit AGPL-3.0 vereinbar', static function (): void {
    $doc = (string) file_get_contents(dirname(ABSPATH) . '/DOC/assets/README.md');
    preg_match_all('/^\| [^|]+ \| `([^`]+)` \| `CMS\/[^|]+ \| [^|]+ \| [^|]+ \| ([^|]+) \|/m', $doc, $rows, PREG_SET_ORDER);
    T::check(count($rows) >= 70, 'Komponenten aus DOC/assets/README.md gelesen (' . count($rows) . ')');
    $compatible = ['MIT', 'ISC', 'BSD-2-Clause', 'BSD-3-Clause', 'Apache-2.0', 'MPL-2.0', 'LGPL-2.1', 'LGPL-2.1-or-later', 'LGPL-3.0-or-later', 'GPL-3.0-or-later', 'OFL-1.1'];
    foreach ($rows as [, $package, $license]) {
        $license = trim($license);
        // „A / B“ = Wahl zwischen Lizenzen; „X (gewählt; auch …)“ = gewählte Lizenz zuerst.
        $first = trim((string) preg_split('/\s*(?:\/|\()\s*/', $license)[0]);
        T::check(in_array($first, $compatible, true), $package . ': Lizenz ' . $license . ' ist mit AGPL-3.0 vereinbar');
    }
});
