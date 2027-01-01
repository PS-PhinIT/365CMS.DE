<?php
/** Teil von download-github: Adressen zerlegen und Links bauen (T453-20, T453-31, T453-32; S454-01, S454-08). */

declare(strict_types=1);

use CMS\Services\Downloads\Github\GithubAddress;
use CMS\Services\Downloads\Github\GithubClient;
use CMS\Services\Downloads\Github\GithubException;

T::run('Texte zu allen Gründen in beiden Sprachen', static function (): void {
    $code = '';
    foreach (glob(ABSPATH . 'core/Services/Downloads/Github/*.php') as $datei) {
        $code .= file_get_contents($datei);
    }
    preg_match_all('/GithubException\([^\n;]*?\'([a-z_]+)\'/', $code, $direkt);
    preg_match_all('/=> \'([a-z_]+)\',$/m', substr($code, (int) strpos($code, '$reason = match'), 900), $status);
    preg_match_all('/(?:(?<!json_)decode|assertSuccess)\([^\n]*\'([a-z_]+)\'/', $code, $fehlt);
    $gruende = array_unique([...$direkt[1], ...$status[1], ...$fehlt[1], 'too_large', 'address_tag', 'token', 'forbidden', 'not_found']);
    $de = fehlertexte('de');
    $en = fehlertexte('en');
    T::check(count($gruende) > 30, 'Gründe im Code gefunden', (string) count($gruende));
    T::same([], array_values(array_diff($gruende, array_keys($de))), 'jeder Grund hat einen Text');
    T::same(array_keys($de), array_keys($en), 'gleiche Namen');
    $platz = static fn (string $text): array => preg_match_all('/\{[a-z]+\}/', $text, $treffer) > 0 ? $treffer[0] : [];
    T::same(array_map($platz, $de), array_map($platz, $en), 'gleiche Platzhalter');
    T::same([], array_values(array_diff(array_keys($de), $gruende)), 'kein Text ohne Verwendung');
});

T::run('T453-20: Adresse zerlegen', static function (): void {
    $gut = [
        'https://github.com/anna/werkzeuge' => ['repository', ''],
        ' https://github.com/anna/werkzeuge/ ' => ['repository', ''],
        'github.com/anna/werkzeuge.git' => ['repository', ''],
        'http://www.github.com/anna/werkzeuge?tab=readme-ov-file#start' => ['repository', ''],
        'https://github.com:443/anna/werkzeuge/tree' => ['repository', ''],
        'https://GitHub.com/anna/werkzeuge/tree/main' => ['folder', 'main'],
        'https://github.com/anna/werkzeuge/tree/feature/x/ordner/' => ['folder', 'feature/x/ordner'],
        'https://github.com/anna/werkzeuge/tree/refs/heads/main/a' => ['folder', 'main/a'],
        'https://github.com/anna/werkzeuge/tree/main/Mein%20Ordner/%C3%BCber%23uns%3F%25' => ['folder', 'main/Mein Ordner/über#uns?%'],
        'https://github.com/anna/werkzeuge/tree/main/über' => ['folder', 'main/über'],
        'https://github.com/anna/werkzeuge/blob/main/a/b.zip#L3' => ['file', 'main/a/b.zip'],
        'https://github.com/anna/werkzeuge/raw/refs/heads/main/b.zip' => ['file', 'main/b.zip'],
    ];
    foreach ($gut as $eingabe => [$art, $ref]) {
        $adresse = GithubAddress::parse($eingabe);
        T::same(['anna/werkzeuge', $art, $ref], [$adresse->name(), $adresse->type, $adresse->refPath], trim($eingabe));
    }
    $sha = str_repeat('a', 40);
    $schlecht = [
        '' => 'address_empty',
        'kein link' => 'address_host',
        "https://github.com/a/b\nc" => 'address_invalid',
        'https://github.com/a\\b/c' => 'address_invalid',
        'ftp://github.com/a/b' => 'address_invalid',
        'https://github.com/a/..' => 'address_invalid',
        'https://github.com/a/%2e%2e' => 'address_invalid',
        'https://github.com/a%2Fx/b' => 'address_invalid',
        'https://github.com/a/b/tree/main/../x' => 'address_invalid',
        'https://github.com/a/b/tree/main/%00' => 'address_invalid',
        'https://github.com/a/b/tree/main/%FF' => 'address_invalid',
        'https://github.com/' . str_repeat('a', 2000) => 'address_invalid',
        'https://github.com/anna' => 'address_owner',
        'https://github.com/' => 'address_owner',
        'https://name:geheim@github.com/a/b' => 'address_credentials',
        'https://github.com@fremd.example/a/b' => 'address_credentials',
        'git@github.com:a/b.git' => 'address_credentials',
        'https://fremd.example/a/b' => 'address_host',
        'https://github.com.fremd.example/a/b' => 'address_host',
        'https://github.com:8443/a/b' => 'address_host',
        'https://127.0.0.1/a/b' => 'address_host',
        'https://api.github.com/repos/a/b' => 'address_host',
        'https://raw.githubusercontent.com/a/b/main/c' => 'address_host',
        'https://gist.github.com/a/' . $sha => 'address_gist',
        'https://github.com/a/b/releases/tag/v1' => 'address_tag',
        'https://github.com/a/b/tree/refs/tags/v1' => 'address_tag',
        'https://github.com/a/b/tags' => 'address_tag',
        'https://github.com/a/b/commit/abc1234' => 'address_commit',
        'https://github.com/a/b/tree/' . $sha => 'address_commit',
        'https://github.com/a/b/blob/' . $sha . '/x.zip' => 'address_commit',
        'https://github.com/a/b/issues/3' => 'address_page',
    ];
    foreach ($schlecht as $eingabe => $soll) {
        T::same($soll, grund(static fn () => GithubAddress::parse((string) $eingabe)), 'abgelehnt: ' . addcslashes(substr((string) $eingabe, 0, 60), "\n"));
    }
    try {
        GithubAddress::parse('https://github.com/anna/werkzeuge/releases');
    } catch (GithubException $e) {
        T::check(str_contains(strtr(fehlertexte('de')['address_tag'], ['{url}' => 'X']), 'X'), 'Meldung nennt die passende Adresse');
        T::check(!$e->isTemporary(), 'kein vorübergehender Fehler');
    }
});

T::run('T453-20: Branch mit Schrägstrich, Unterordner, Datei und Tag über den Abruf', static function (): void {
    $hub = new NachgestelltesGithub();
    $hub->repo('anna/werkzeuge');
    foreach (['main', 'feature', 'feature/x', 'feature-neu'] as $branch) {
        $hub->commit('anna/werkzeuge', $branch, ['x/ordner/a.zip' => 'A', 'ordner/b.zip' => 'B']);
    }
    $hub->release('anna/werkzeuge', 'v1.0');
    $hub->release('anna/werkzeuge', 'paket/2.0');
    $loese = static function (string $adresse) use ($hub): array {
        $ergebnis = (new GithubClient(fetch: $hub->abruf()))->resolve(GithubAddress::parse('https://github.com/anna/werkzeuge' . $adresse));
        unset($ergebnis['repository']);

        return array_values($ergebnis);
    };
    T::same(['main', true, '', ''], $loese(''), 'Repository folgt dem Hauptbranch');
    T::same(['main', false, '', ''], $loese('/tree/main'), 'genannter Branch ist fest');
    T::same(['feature/x', false, 'ordner', ''], $loese('/tree/feature/x/ordner'), 'längster Branch am Schrägstrich');
    T::same(['feature', false, 'xy', ''], $loese('/tree/feature/xy'), 'nur ganze Teile zählen');
    T::same(['feature-neu', false, '', ''], $loese('/tree/feature-neu'), 'Anfang eines anderen Branches');
    T::same(['main', false, 'x/ordner', 'x/ordner/a.zip'], $loese('/blob/main/x/ordner/a.zip'), 'Datei: ihr Ordner und die Datei');
    T::same(['main', false, '', 'a.zip'], $loese('/blob/main/a.zip'), 'Datei in der obersten Ebene');
    T::same('address_tag', grund(static fn () => $loese('/tree/v1.0')), 'Tag');
    T::same('address_tag', grund(static fn () => $loese('/tree/paket/2.0/x')), 'Tag mit Schrägstrich');
    T::same('branch_missing', grund(static fn () => $loese('/tree/fehlt')), 'unbekannter Branch');
    $hub->adressen();
    $loese('/tree/feature/x/ordner');
    T::same(['api.github.com/repos/anna/werkzeuge', 'api.github.com/repos/anna/werkzeuge/git/matching-refs/heads/feature'], $hub->adressen(), 'zwei Abfragen, nur an GitHub');
    T::same('not_found', grund(static fn () => (new GithubClient(fetch: $hub->abruf()))->resolve(GithubAddress::parse('https://github.com/anna/fehlt'))), 'unbekanntes Repository');
});

T::run('T453-31, T453-32: Links aus Namen mit Sonderzeichen', static function (): void {
    $pfad = 'Über uns/a b#c?d%e&"<script>.zip';
    $kodiert = '%C3%9Cber%20uns/a%20b%23c%3Fd%25e%26%22%3Cscript%3E.zip';
    T::same('https://github.com/a/b/tree/feature/x/' . $kodiert, GithubAddress::folderUrl('a/b', 'feature/x', $pfad), 'Ordner');
    T::same('https://github.com/a/b/tree/main', GithubAddress::folderUrl('a/b', 'main'), 'Branch');
    T::same('https://github.com/a/b/blob/main/' . $kodiert, GithubAddress::fileUrl('a/b', 'main', $pfad), 'Datei');
    T::same('https://github.com/a/b/raw/refs/heads/main/' . $kodiert, GithubAddress::downloadUrl('a/b', 'main', $pfad), 'direkter Download');
    T::same('https://github.com/a/b/archive/refs/heads/feature/x.zip', GithubAddress::branchZipUrl('a/b', 'feature/x'), 'ZIP des Branches');
    T::same('https://github.com/a/b/archive/refs/tags/v1%2B2.zip', GithubAddress::tagZipUrl('a/b', 'v1+2'), 'ZIP des Tags');
    foreach ([GithubAddress::fileUrl('a/b', 'main', $pfad), GithubAddress::downloadUrl('a/b', 'main', $pfad)] as $link) {
        T::same(null, GithubAddress::linkProblem($link, ''), 'taugt als Ziel');
        T::same(null, GithubAddress::linkProblem($link, 'github.com'), 'erlaubte Domain');
        T::same('domain', GithubAddress::linkProblem($link, 'example.org'), 'github.com fehlt in den Zieldomains');
    }
    $davor = strlen(GithubAddress::fileUrl('a/b', 'main', ''));
    T::same([null, 'too_long'], [GithubAddress::linkProblem(GithubAddress::fileUrl('a/b', 'main', str_repeat('x', 500 - $davor)), ''), GithubAddress::linkProblem(GithubAddress::fileUrl('a/b', 'main', str_repeat('x', 501 - $davor)), '')], '500 Zeichen gehen, 501 nicht');
    T::same([false, false, false, false, false, true, true], array_map(GithubAddress::isPath(...), ['', '/a', 'a//b', 'a/../b', "a\nb", '.github/a', 'a/...b']), 'Pfade');
});
