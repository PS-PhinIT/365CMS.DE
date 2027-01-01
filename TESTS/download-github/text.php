<?php
/** Teil von download-github: Texte, Lizenz und Themen (T453-34; S454-07). */

declare(strict_types=1);

use CMS\Services\Downloads\Github\GithubText;

T::run('T453-34: README wird reiner Text', static function (): void {
    $readme = <<<'MD'
        ---
        title: Kopf
        ---
        <!-- versteckt -->
        # Werkzeuge :rocket:

        [![Build](https://ci.example/b.svg)](https://ci.example) ![Logo](logo.png)

        [Start](#start) • [Hilfe](https://hilfe.example) | [Lizenz](LICENSE)

        <p align="center"><img src="x.png" alt="Bild"><b>Kleine Helfer</b> f&uuml;r<br>Windows.</p>

        Mehr steht in der [Anleitung](https://fremd.example/a "Titel") oder unter https://fremd.example/b <script>alert(1)</script>
        und *kostet* `nichts` &amp; <b onclick="x()">läuft</b>. 5 < 6

        > [!NOTE]
        > Nur ein Hinweis.

        | A | B |
        |---|---|
        | tabelle | zelle |

        ```sh
        rm -rf /
        ```

            eingerückter code

        - schnell
        - klein

        ## Installation

        Setup starten.
        MD;
    $text = GithubText::readme($readme);
    T::same('Kleine Helfer für Windows. Mehr steht in der Anleitung oder unter und kostet nichts & läuft. 5 < 6 Nur ein Hinweis. • schnell • klein', $text, 'Text ohne Links, Bilder, Code, Tabellen und Überschriften, Ende vor dem nächsten Abschnitt');
    T::same($text, GithubText::readme("\u{FEFF}" . str_replace("\n", "\r\n", $readme)), 'mit BOM und Windows-Zeilenenden gleich');
    T::same('', GithubText::excerpt($readme, ''), 'D45-82: ohne erkannte Lizenz leer');
    T::same($text, GithubText::excerpt($readme, 'MIT'), 'mit Lizenz');
    T::same('Nur kurz. Zweiter Absatz.', GithubText::readme("# T\n\nNur kurz.\n\n## Mehr\n\nZweiter Absatz."), 'kurze Einleitung: es geht weiter');
    T::same(['', '', ''], [GithubText::readme(''), GithubText::readme("# Nur ein Titel"), GithubText::readme('![x](y)')], 'nichts Brauchbares: leer');
});

T::run('T453-34: 600 Zeichen', static function (): void {
    $laenge = static fn (int $zeichen): string => GithubText::readme(str_repeat('ä', $zeichen));
    T::same([600, 600], [mb_strlen($laenge(600)), mb_strlen($laenge(601))], 'höchstens 600 Zeichen');
    T::same([false, true], [str_ends_with($laenge(600), '…'), str_ends_with($laenge(601), '…')], 'gekürzt mit Auslassung');
    $worte = GithubText::readme(str_repeat('Werkzeug und ', 100));
    T::check(mb_strlen($worte) <= 600 && preg_match('/ (?:Werkzeug|und)…$/u', $worte) === 1, 'Ende am Wort', $worte);
});

T::run('S454-07: Unsichtbares, Schreibrichtung und HTML', static function (): void {
    T::same('Kurz exe.zip <3 Ende', GithubText::line("Kurz\u{202E} exe\u{200B}.zip\n<3 <script>\u{2066}Ende</script>"), 'Beschreibung');
    T::same('a b', GithubText::line("a\x00\x07 \xC2\x85 b"), 'Steuerzeichen');
    T::check(mb_check_encoding(GithubText::line("kaputt \xFF\xFE"), 'UTF-8'), 'ungültiges UTF-8');
    foreach (['<<b>script>alert(1)</script>', '&lt;script&gt;alert(1)&lt;/script&gt;', '<scr<script></script>ipt>x', "<img src=x\nonerror=alert(1)>", '<svg><script>x</script>'] as $angriff) {
        foreach ([GithubText::readme("Text $angriff"), GithubText::readme($angriff), GithubText::notes($angriff), GithubText::line($angriff)] as $ergebnis) {
            T::check(preg_match('/<[a-z\/!?]/i', $ergebnis) !== 1 || str_contains($angriff, '&lt;') && $ergebnis === GithubText::line($angriff), 'kein Tag übrig: ' . $angriff, $ergebnis);
        }
    }
});

T::run('Änderungen eines Releases als Text', static function (): void {
    $notes = "## Neu\r\n\r\n\r\n\r\n* **Schneller** in [#12](https://github.com/a/b/pull/12) von @jemand\r\n  + `cli` __neu__\r\n![Bild](x.png)\r\n```\r\ncode < 5\r\n```\r\n<details>\r\n<summary>Mehr</summary>\r\nText &amp; mehr\r\n</details>\r\n\r\n**Full Changelog**: https://github.com/a/b/compare/v1...v2";
    T::same("Neu\n\n- Schneller in #12 von @jemand\n  - cli neu\n\ncode < 5\n\nMehr\nText & mehr\n\nFull Changelog: https://github.com/a/b/compare/v1...v2", GithubText::notes($notes), 'Zeilen und Listen bleiben');
    T::same(20000, mb_strlen(GithubText::notes(str_repeat('x', 30000))), 'höchstens 20000 Zeichen');
    T::same('snake_case_name und 2 * 3 * 4', GithubText::notes('snake_case_name und 2 * 3 * 4'), 'kein Zeichen zu viel entfernt');
});

T::run('Lizenz und Themen', static function (): void {
    $arten = [[['spdx_id' => 'MIT'], 'MIT'], [['spdx_id' => 'GPL-3.0'], 'GPL-3.0'], [['spdx_id' => 'NOASSERTION', 'name' => 'Other'], ''], [null, ''], [['spdx_id' => null], ''], ['MIT', ''], [['spdx_id' => '<b>'], ''], [['spdx_id' => ['x']], '']];
    foreach ($arten as [$lizenz, $soll]) {
        T::same($soll, GithubText::license($lizenz), 'Lizenz ' . json_encode($lizenz));
    }
    T::same(['a', 'b-2'], GithubText::topics(['a', 'b-2', 'a', '', 5, 'Ä', 'x y', str_repeat('z', 51)]), 'nur gültige Themen');
    T::same([20, []], [count(GithubText::topics(array_map(static fn (int $nr): string => 't' . $nr, range(1, 30)))), GithubText::topics(null)], 'höchstens 20');
});

T::run('Böswillig verschachtelte Texte kosten keine Zeit', static function (): void {
    foreach (['[' , '*a ', '> ', '<!-- ', '<a ', '![', '`', '- ', '|a', '<script>', "[a]: x\n", '(', '**a', '[a]('] as $teil) {
        $text = str_repeat($teil, 40000);
        $start = hrtime(true);
        GithubText::readme($text);
        GithubText::notes($text);
        GithubText::images($text, 'README.md', 'a/b');
        $ms = (hrtime(true) - $start) / 1e6;
        T::check($ms < 2500, json_encode($teil) . ' in unter 2,5 s', round($ms) . ' ms');
    }
});
