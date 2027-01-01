<?php
/** Teil von download-github: Releases lesen (T453-51 bis T453-54, soweit ohne Datenbank; S454-17). */

declare(strict_types=1);

use CMS\Services\Downloads\Github\GithubClient;

T::run('Releases lesen, unveröffentlichte nie', static function (): void {
    $hub = werkstatt();
    $hub->schluessel = ['schluessel-mit-schreibrecht-1234'];
    $client = new GithubClient('schluessel-mit-schreibrecht-1234', fetch: $hub->abruf());
    T::same([null, []], [$client->latestRelease('anna/werkzeuge'), $client->releases('anna/werkzeuge')['releases']], 'T453-52: noch kein Release');
    $hub->release('anna/werkzeuge', 'v1.0', ['published_at' => '2026-10-01T08:00:00Z', 'body' => "## Neu\r\n* **Schnell**\r\n<script>alert(1)</script>", 'assets' => ['tool mit leer.zip', 'tool.exe']]);
    $hub->release('anna/werkzeuge', 'v2.0-rc1', ['published_at' => '2026-12-01T08:00:00Z', 'prerelease' => true]);
    $hub->release('anna/werkzeuge', 'geheim', ['draft' => true, 'published_at' => null, 'body' => 'noch geheim']);
    $hub->release('anna/werkzeuge', 'halb', ['draft' => true]);
    $hub->release('anna/werkzeuge', '@paket/kern@1.2', ['published_at' => '2026-11-01T08:00:00Z']);
    $liste = $client->releases('anna/werkzeuge');
    T::same(['v2.0-rc1', '@paket/kern@1.2', 'v1.0'], array_column($liste['releases'], 'tag'), 'T453-53: nur veröffentlichte, neueste zuerst');
    T::check(!str_contains((string) json_encode($liste), 'geheim'), 'von unveröffentlichten bleibt nichts übrig');
    T::same([30, true, strtotime('2026-10-01T08:00:00Z')], [$liste['size'], $liste['complete'], $liste['oldest']], 'Umfang der Seite');
    $eins = $liste['releases'][2];
    T::same(["Neu\n- Schnell", false, 'https://github.com/anna/werkzeuge/releases/tag/v1.0', 'https://github.com/anna/werkzeuge/archive/refs/tags/v1.0.zip'], [$eins['notes'], $eins['prerelease'], $eins['url'], $eins['zip_url']], 'Text und Links');
    T::same([['tool mit leer.zip', 'https://github.com/anna/werkzeuge/releases/download/v1.0/tool%20mit%20leer.zip'], ['tool.exe', 'https://github.com/anna/werkzeuge/releases/download/v1.0/tool.exe']], array_map(static fn (array $datei): array => [$datei['name'], $datei['url']], $eins['assets']), 'Dateien');
    T::same('@paket/kern@1.2', $client->latestRelease('anna/werkzeuge')['tag'] ?? null, 'T453-51: neuestes ohne Vorabversion');
    T::same(null, $client->releases('anna/werkzeuge', $liste['etag']), 'unverändert seit dem letzten Lauf');
    $hub->release('anna/werkzeuge', 'geheim', ['draft' => false, 'published_at' => '2026-12-20T08:00:00Z']);
    T::same('geheim', $client->releases('anna/werkzeuge', $liste['etag'])['releases'][0]['tag'] ?? null, 'nach der Veröffentlichung dabei');

    $hub->antworte('~releases/latest~', ['body' => '{"id":1,"draft":true,"tag_name":"x","published_at":"2026-01-01T00:00:00Z"}'], 1);
    T::same(null, $client->latestRelease('anna/werkzeuge'), 'auch als neuestes nie unveröffentlicht');
    $fremd = ['id' => 5, 'draft' => false, 'tag_name' => 'x y', 'published_at' => '2026-01-01T00:00:00Z', 'html_url' => 'https://fremd.example/x', 'assets' => [['id' => 1, 'name' => 'a.zip', 'browser_download_url' => 'https://fremd.example/a.zip'], ['id' => 2, 'name' => 'b.zip', 'browser_download_url' => 'https://github.com/anderer/name/releases/download/x/b.zip']]];
    $hub->antworte('~releases/latest~', ['body' => json_encode($fremd)], 1);
    $neu = $client->latestRelease('anna/werkzeuge');
    T::same(['https://github.com/anna/werkzeuge/releases/tag/x%20y', []], [$neu['url'] ?? null, $neu['assets'] ?? null], 'Links führen nur in dieses Repository');
});

T::run('T453-54: Zu große Liste wird kürzer', static function (): void {
    $hub = werkstatt();
    for ($i = 1; $i <= 12; $i++) {
        $hub->release('anna/werkzeuge', 'v' . $i, ['published_at' => sprintf('2026-01-%02dT00:00:00Z', $i)]);
    }
    $gross = ['body' => str_repeat('x', 8388609)];
    $client = new GithubClient(fetch: $hub->abruf());
    T::same([12, true], [count($client->releases('anna/werkzeuge')['releases']), $client->releases('anna/werkzeuge')['complete']], 'alle auf einer Seite');
    $hub->antworte('~per_page=30~', $gross);
    $kurz = $client->releases('anna/werkzeuge');
    T::same([10, 10, false, 'v12', ''], [count($kurz['releases']), $kurz['size'], $kurz['complete'], $kurz['releases'][0]['tag'], $kurz['etag']], 'zehn statt dreißig');
    $hub->antworte('~per_page=10~', $gross);
    $ohne = $client->releases('anna/werkzeuge');
    T::same([[], 0, false], [$ohne['releases'], $ohne['size'], $ohne['complete']], 'auch das zu groß: keine Liste, kein Abbruch');
    T::same('v12', $client->latestRelease('anna/werkzeuge')['tag'] ?? null, 'das neueste kommt trotzdem');
    $hub->normal();
    $hub->antworte('~per_page=30~', ['status' => 500]);
    T::same('server', grund(static fn () => $client->releases('anna/werkzeuge')), 'andere Fehler brechen ab');
    $hub->normal();
    $hub->antworte('~per_page=30~', ['body' => '{"message":"?"}']);
    T::same('invalid_response', grund(static fn () => $client->releases('anna/werkzeuge')), 'keine Liste');
});
