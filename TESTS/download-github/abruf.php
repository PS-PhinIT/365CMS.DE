<?php
/** Teil von download-github: Repository, Umleitungen, Schlüssel, Fehler und Grenzen (T453-21 bis T453-23, T453-25; S454-01 bis S454-06, S454-14, S454-15). */

declare(strict_types=1);

use CMS\Services\Downloads\Github\GithubClient;
use CMS\Services\Downloads\Github\GithubException;
use CMS\Services\Downloads\Github\GithubRateLimit;
use CMS\Services\Downloads\Github\GithubToken;

/** Frisches GitHub mit einem Repository; die gemeinsame Sperre beginnt leer. */
function werkstatt(): NachgestelltesGithub
{
    (new GithubRateLimit())->clear();
    $hub = new NachgestelltesGithub();
    $hub->repo('anna/werkzeuge', ['id' => 42, 'license' => 'MIT', 'description' => 'Kleine <b>Helfer</b>', 'topics' => ['windows', 'Böse<script>', 'windows', 'cli']]);
    $hub->commit('anna/werkzeuge', 'main', ['README.md' => '# Hallo', 'a/b.zip' => 'B']);

    return $hub;
}

T::run('Repository und Branch lesen', static function (): void {
    $hub = werkstatt();
    $client = new GithubClient(fetch: $hub->abruf());
    T::same(['id' => 42, 'name' => 'anna/werkzeuge', 'owner' => 'anna', 'repo' => 'werkzeuge', 'default_branch' => 'main', 'description' => 'Kleine Helfer', 'license' => 'MIT', 'license_name' => 'MIT License', 'topics' => ['windows', 'cli'], 'archived' => false, 'moved' => false], $client->repository('Anna/Werkzeuge', 42), 'Felder, Texte bereinigt');
    $kopf = implode("\n", $hub->anfragen[0]['headers']);
    T::check(str_contains($kopf, 'X-GitHub-Api-Version: 2022-11-28') && !str_contains($kopf, 'Authorization'), 'API-Version, ohne Schlüssel keine Anmeldung', $kopf);
    T::same('Europe/Berlin', date_default_timezone_get(), 'Zeitzone der Website');
    $branch = $client->branch('anna/werkzeuge', 'main');
    T::same([40, 40, strtotime('2026-12-31T10:00:00Z')], [strlen($branch['commit_sha']), strlen($branch['tree_sha']), $branch['committed_at']], 'Commit, Baum und Datum');
    T::same(null, $client->branch('anna/werkzeuge', 'main', $branch['etag']), 'T453-25: mit ETag unverändert');
    T::same('branch_missing', grund(static fn () => $client->branch('anna/werkzeuge', 'weg')), 'Branch fehlt');
    $hub->antworte('~/branches/alt~', ['status' => 301, 'body' => '{}', 'headers' => ['Location' => 'https://api.github.com/repositories/42/branches/neu']]);
    $hub->commit('anna/werkzeuge', 'neu', ['a' => 'A']);
    T::same('branch_missing', grund(static fn () => $client->branch('anna/werkzeuge', 'alt')), 'umbenannter Branch: keine Umleitung');
    T::check(!str_contains(implode(' ', $hub->adressen()), 'branches/neu'), 'neuer Name nicht abgefragt');
    $hub->commit('anna/werkzeuge', 'feature/x', ['a' => 'A'], '1970-01-01T00:00:00Z');
    $hub->commit('anna/werkzeuge', 'morgen', ['a' => 'A'], '2099-01-01T00:00:00Z');
    $jetzt = 1800000000;
    $uhr = new GithubClient(fetch: $hub->abruf(), clock: static fn (): float => (float) $jetzt);
    T::same([$jetzt, $jetzt], [$uhr->branch('anna/werkzeuge', 'feature/x')['committed_at'], $uhr->branch('anna/werkzeuge', 'morgen')['committed_at']], 'T453-49: Datum 1970 und 2099 gelten nicht');
    T::check(str_ends_with($hub->anfragen[0]['url'], '/branches/feature%2Fx'), 'Schrägstrich im Branch kodiert', $hub->anfragen[0]['url']);
    T::same(8, $client->requests() + $uhr->requests() + 1, 'Abfragen gezählt');
});

T::run('T453-21: Privates Repository', static function (): void {
    $hub = werkstatt();
    $hub->schluessel = ['gueltiger-schluessel-1234567890'];
    $mit = new GithubClient('gueltiger-schluessel-1234567890', fetch: $hub->abruf());
    $mit->repository('anna/werkzeuge', 42);
    T::check(str_contains(implode("\n", $hub->anfragen[0]['headers']), 'Authorization: Bearer gueltiger-schluessel-1234567890'), 'Schlüssel geht an die API');
    $hub->repo('anna/werkzeuge', ['private' => true, 'visibility' => 'private']);
    T::same('not_public', grund(static fn () => $mit->repository('anna/werkzeuge', 42)), 'mit berechtigtem Schlüssel abgelehnt');
    T::same('not_found', grund(static fn () => (new GithubClient(fetch: $hub->abruf()))->repository('anna/werkzeuge', 42)), 'ohne Schlüssel nicht zu finden');
    T::same(fehlertexte('de')['not_found'], fehlertexte('de')['not_public'], 'gleiche Meldung');
    foreach ([['private' => false, 'visibility' => 'internal'], ['private' => false, 'visibility' => null], ['private' => null, 'visibility' => 'public'], ['private' => 0, 'visibility' => 'public']] as $felder) {
        $hub->repo('anna/werkzeuge', $felder);
        T::same('not_public', grund(static fn () => $mit->repository('anna/werkzeuge', 42)), 'nur ausdrücklich öffentlich: ' . json_encode($felder));
    }
});

T::run('T453-22: Umleitungen', static function (): void {
    $hub = werkstatt();
    $hub->schluessel = ['gueltiger-schluessel-1234567890'];
    $client = new GithubClient('gueltiger-schluessel-1234567890', fetch: $hub->abruf());
    $hub->umbenennen('anna/werkzeuge', 'team/tools');
    $repo = $client->repository('anna/werkzeuge', 42);
    T::same(['team/tools', true, 42], [$repo['name'], $repo['moved'], $repo['id']], 'umgezogen, gleiche Kennung');
    T::same(['api.github.com/repos/anna/werkzeuge', 'api.github.com/repositories/42'], $hub->adressen(), 'eine Umleitung');
    $hub->repo('anna/werkzeuge', ['id' => 77]);
    T::same('foreign', grund(static fn () => $client->repository('anna/werkzeuge', 42)), 'alter Name gehört einem fremden Repository');

    $hub->adressen();
    $ziel = static fn (string $adresse): array => ['status' => 301, 'headers' => ['Location' => $adresse]];
    foreach (['https://fremd.example/repos/a/b', 'http://api.github.com/repositories/42', 'https://api.github.com.fremd.example/repositories/42', 'https://x@api.github.com/repositories/42', 'https://api.github.com:444/repositories/42',
        'https://api.github.com/user', '//fremd.example/', '/repositories/42', "https://api.github.com/repositories/42\n", ''] as $adresse) {
        $hub->antworte('~repos/anna/werkzeuge$~', $ziel($adresse), 1);
        T::same('redirect', grund(static fn () => $client->repository('anna/werkzeuge', 42)), 'nicht gefolgt: ' . json_encode($adresse));
        T::same(1, count($hub->adressen()), 'nur die erste Adresse abgerufen');
        $hub->normal();
    }
    $hub->antworte('~repos/anna/werkzeuge$~', $ziel('https://api.github.com/repos/zwei/b'));
    $hub->antworte('~repos/zwei/b$~', $ziel('https://api.github.com/repositories/42'));
    T::same('team/tools', $client->repository('anna/werkzeuge', 42)['name'], 'zwei Umleitungen');
    $hub->antworte('~repositories/42$~', $ziel('https://api.github.com/repos/drei/c'));
    $hub->adressen();
    T::same('redirect', grund(static fn () => $client->repository('anna/werkzeuge', 42)), 'dritte Umleitung');
    T::same(3, count($hub->adressen()), 'nach der dritten Antwort ist Schluss');
    $hub->normal();
    $hub->antworte('~repos/anna/werkzeuge$~', $ziel('https://api.github.com/repositories/77'));
    T::same('foreign', grund(static fn () => $client->repository('anna/werkzeuge', 42)), 'Umleitung zu fremder Kennung');

    // Dateien kommen ohne Schlüssel, auch wenn die API ihn braucht.
    $hub->normal();
    $stand = $client->branch('team/tools', 'main');
    $baum = $client->tree('team/tools', $stand['tree_sha']);
    $hub->anfragen = [];
    $client->readme('team/tools', $stand['commit_sha'], $baum->readme(''));
    T::same(['https://raw.githubusercontent.com/team/tools/' . $stand['commit_sha'] . '/README.md', []], [$hub->anfragen[0]['url'], $hub->anfragen[0]['headers']], 'kein Schlüssel an raw.githubusercontent.com');
});

T::run('T453-23: Fehler ohne Sperrzeit', static function (): void {
    $hub = werkstatt();
    $client = new GithubClient(fetch: $hub->abruf(), maxRequests: 100);
    $faelle = [
        'forbidden' => [['status' => 403, 'body' => '{"message":"Repository access blocked"}', 'headers' => ['X-RateLimit-Remaining' => '50']], false],
        'blocked' => [['status' => 451], false],
        'empty_repository' => [['status' => 409], false],
        'server' => [['status' => 502, 'body' => '<html>'], true],
        'api_version' => [['status' => 410], false],
        'network' => [['status' => 0], true],
        'invalid_response' => [['status' => 200, 'body' => '{"id":'], true],
        'unexpected' => [['status' => 418], true],
    ];
    foreach ($faelle as $grund => [$antwort, $vorueber]) {
        $hub->antworte('~/werkzeuge$~', $antwort, 1);
        try {
            $client->repository('anna/werkzeuge', 42);
            T::check(false, $grund . ' gemeldet');
        } catch (GithubException $e) {
            T::same([$grund, $vorueber, $antwort['status'] === 200 ? 0 : $antwort['status']], [$e->reason, $e->isTemporary(), $e->status], 'Status ' . $antwort['status']);
        }
        T::same(0, (new GithubRateLimit())->blockedUntil(), 'keine Sperrzeit');
    }
    $hub->antworte('~/werkzeuge$~', ['status' => 400, 'body' => '{"message":"Unsupported X-GitHub-Api-Version header"}'], 1);
    T::same('api_version', grund(static fn () => $client->repository('anna/werkzeuge')), 'abgelehnte API-Version');
    $hub->antworte('~/werkzeuge$~', ['body' => '{"private":false,"visibility":"public"}'], 1);
    T::same('invalid_response', grund(static fn () => $client->repository('anna/werkzeuge')), 'Antwort ohne Kennung');
    T::same('not_found', grund(static fn () => $client->repository('anna/../x')), 'ungültiger Name wird nicht abgefragt');

    $hub->adressen();
    $falsch = new GithubClient('abgelaufener-schluessel-1234567890', fetch: $hub->abruf());
    T::same('token', grund(static fn () => $falsch->repository('anna/werkzeuge', 42)), '401: Schlüssel abgelehnt');
    T::same(1, count($hub->adressen()), 'nicht ohne Schlüssel wiederholt');
    ob_start();
    var_dump($falsch);
    T::check(!str_contains((string) ob_get_clean(), 'abgelaufener'), 'Schlüssel steht in keiner Ausgabe des Objekts');
    T::same([true, true, false, false, false], array_map(GithubToken::isValid(...), ['github_pat_' . str_repeat('a', 30), 'ghp_' . str_repeat('B', 36), 'kurz', "ghp_aaaaaaaaaaaaaaaaaaaaaaa\nX: y", str_repeat('ä', 30)]), 'Schreibweise eines Schlüssels');
});

T::run('T453-23: Gemeinsame Sperrzeit an der Grenze', static function (): void {
    $jetzt = 1800000000;
    $uhr = static function () use (&$jetzt): float {
        return (float) $jetzt;
    };
    $frisch = static fn (): GithubRateLimit => new GithubRateLimit(null, $uhr);
    $faelle = [
        'retry-after' => [['status' => 429, 'headers' => ['Retry-After' => '120']], 120],
        'retry-after bei 403' => [['status' => 403, 'headers' => ['retry-after' => '30']], 30],
        'remaining 0' => [['status' => 403, 'headers' => ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => (string) ($jetzt + 900)]], 900],
        'Hinweis im Text' => [['status' => 403, 'body' => '{"message":"You have exceeded a secondary rate limit."}'], 60],
        'riesiges retry-after' => [['status' => 429, 'headers' => ['retry-after' => '99999999']], 86400],
        'Uhr geht falsch' => [['status' => 403, 'headers' => ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => (string) ($jetzt + 999999)]], 4500],
        'Ende schon vorbei' => [['status' => 429, 'headers' => ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => (string) ($jetzt - 5)]], 60],
    ];
    foreach ($faelle as $name => [$antwort, $sekunden]) {
        $hub = werkstatt();
        $hub->rest = null;
        $hub->antworte('~~', $antwort, 1);
        $client = new GithubClient(fetch: $hub->abruf(), clock: $uhr);
        try {
            $client->repository('anna/werkzeuge');
            T::check(false, $name . ': gemeldet');
        } catch (GithubException $e) {
            T::same(['limit', $jetzt + $sekunden], [$e->reason, $e->retryAt], $name);
        }
        $hub->adressen();
        $zweiter = new GithubClient('anderer-lauf-mit-schluessel-123', fetch: $hub->abruf(), clock: $uhr);
        T::same('limit', grund(static fn () => $zweiter->repository('anna/werkzeuge')), 'gilt auch für den nächsten Lauf');
        T::same([], $hub->adressen(), 'ohne weitere Abfrage');
    }

    // Ohne Angabe von GitHub wächst die Wartezeit, nach einem Erfolg beginnt sie von vorn.
    $hub = werkstatt();
    $hub->rest = null;
    $client = new GithubClient(fetch: $hub->abruf(), clock: $uhr);
    $wartezeiten = [];
    for ($i = 0; $i < 8; $i++) {
        $hub->antworte('~~', ['status' => 429], 1);
        grund(static fn () => $client->repository('anna/werkzeuge'));
        $ende = $frisch()->blockedUntil();
        $wartezeiten[] = $ende - $jetzt;
        $jetzt = $ende;
    }
    T::same([60, 120, 240, 480, 960, 1920, 3600, 3600], $wartezeiten, 'eine Minute, dann länger, höchstens eine Stunde');
    $client->repository('anna/werkzeuge');
    $hub->antworte('~~', ['status' => 429], 1);
    grund(static fn () => $client->repository('anna/werkzeuge'));
    T::same(60, $frisch()->blockedUntil() - $jetzt, 'nach einem Erfolg wieder eine Minute');
    $frisch()->clear();
    T::same(0, $frisch()->blockedUntil(), 'aufgehoben');
    T::check(is_file(CMS_PRIVATE_PATH . '/download-sources/.htaccess'), 'Ablage ist gegen Abruf gesperrt');
});

T::run('T453-23: Die Sperrzeit gilt auch für die Dokumentation', static function (): void {
    require_once ABSPATH . 'admin/modules/system/DocumentationSyncFilesystem.php';
    require_once ABSPATH . 'admin/modules/system/DocumentationGithubSync.php';
    $hub = werkstatt();
    $ordner = CMS_PRIVATE_PATH . '/doku-' . bin2hex(random_bytes(3));
    mkdir($ordner);
    $anfragen = 0;
    $antwort = ['success' => false, 'status' => 403];
    $laden = static function () use ($ordner, &$anfragen, &$antwort): string {
        $sync = new DocumentationGithubSync($ordner, $ordner . '/DOC', 'https://codeload.github.com/a/b/zip/refs/heads/main', new DocumentationSyncFilesystem($ordner, $ordner . '/DOC', sys_get_temp_dir()), static function () use (&$anfragen, &$antwort): array {
            $anfragen++;

            return $antwort;
        }, $ordner);

        return (string) ($sync->sync()['error'] ?? '');
    };
    $laden();
    T::same(0, (new GithubRateLimit())->blockedUntil(), '403 ohne Hinweis auf die Grenze sperrt nicht');
    $antwort = ['success' => false, 'status' => 403, 'headers' => ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => (string) (time() + 600)]];
    T::check(str_contains($laden(), '60 je Stunde'), 'Meldung an der Grenze wie bisher');
    T::same('limit', grund(static fn () => (new GithubClient(fetch: $hub->abruf()))->repository('anna/werkzeuge')), 'Downloads warten mit');
    $anfragen = 0;
    T::check(str_contains($laden(), 'nimmt gerade keine Abfragen mehr an. Weiter geht es ab ' . date('H:i', (new GithubRateLimit())->blockedUntil())), 'Dokumentation nennt die Uhrzeit');
    T::same(0, $anfragen, 'und fragt nicht ab');
    (new GithubRateLimit())->clear();
});

T::run('S454-14: Abfragen, Reserve und Restzeit je Lauf', static function (): void {
    $hub = werkstatt();
    $client = new GithubClient(fetch: $hub->abruf());
    for ($i = 0; $i < GithubClient::MAX_REQUESTS; $i++) {
        $client->repository('anna/werkzeuge');
    }
    T::same('requests', grund(static fn () => $client->repository('anna/werkzeuge')), 'höchstens 40 Abfragen');
    T::same([40, 40], [$client->requests(), count($hub->anfragen)], 'die 41. geht nicht hinaus');

    $hub = werkstatt();
    $hub->rest = 11;
    $hub->zurueckAb = time() + 700;
    $client = new GithubClient(fetch: $hub->abruf());
    $client->repository('anna/werkzeuge');
    T::same(10, $client->remaining(), 'zehn frei: noch eine');
    $stand = $client->branch('anna/werkzeuge', 'main');
    try {
        $client->tree('anna/werkzeuge', $stand['tree_sha']);
        T::check(false, 'unter zehn hört der Lauf auf');
    } catch (GithubException $e) {
        T::same(['reserve', $hub->zurueckAb, true], [$e->reason, $e->retryAt, $e->isTemporary()], 'unter zehn hört der Lauf auf');
    }
    T::same(0, (new GithubRateLimit())->blockedUntil(), 'die Reserve sperrt nicht alle');

    $jetzt = 1000.0;
    $hub = werkstatt();
    $client = new GithubClient(deadline: 1030.0, fetch: $hub->abruf(), clock: static function () use (&$jetzt): float {
        return $jetzt;
    });
    foreach ([1000.0, 1015.2, 1028.9] as $jetzt) {
        $client->repository('anna/werkzeuge');
    }
    T::same([20, 14, 1], array_column($hub->anfragen, 'timeout'), 'Zeitlimit höchstens die Restzeit');
    $jetzt = 1029.5;
    T::same('time', grund(static fn () => $client->repository('anna/werkzeuge')), 'keine Abfrage mehr ohne Restzeit');
    T::same(3, count($hub->anfragen), 'nichts mehr abgerufen');
});
