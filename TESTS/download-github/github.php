<?php
/**
 * Nachgestelltes GitHub für Tests ohne Netz (4.5.3): Repositorys, Branches, Bäume, Dateien, Releases, Umleitungen und Grenzen.
 *
 *   $hub = new NachgestelltesGithub();
 *   $hub->repo('anna/werkzeuge', ['license' => 'MIT', 'topics' => ['windows']]);
 *   $hub->commit('anna/werkzeuge', 'main', ['README.md' => '# Werkzeuge', 'tool/a.zip' => '…'], '2026-12-31T10:00:00Z');
 *   $client = new GithubClient(fetch: $hub->abruf());              // oder GithubClient::useFetch($hub->abruf());
 *   $hub->antworte('~/branches/~', ['status' => 500], 1);          // eine gestörte Antwort
 *   $hub->anfragen;                                                // Adresse, Kopfzeilen und Grenzen jeder Anfrage
 *
 * Für eine Testinstallation (LiveSite) gilt es mit `$hub->einrichten($site)` in jedem ihrer Prozesse, auch hinter dem Webserver und im Cron.
 * Nach jeder Änderung noch einmal aufrufen; `$hub->protokoll($site)` nennt, was die Installation abgerufen hat.
 *
 * Prüfsummen von Dateien und Bäumen entsprechen Git. Dateien sind Text oder `['link' => Ziel]` und `['submodul' => Prüfsumme]`.
 */

declare(strict_types=1);

final class NachgestelltesGithub
{
    /** @var list<array{url: string, headers: list<string>, timeout: int, maxBytes: int}> */
    public array $anfragen = [];
    /** Verbleibende Abfragen; null = keine Kopfzeilen zur Grenze */
    public ?int $rest = 4000;
    public int $zurueckAb = 0;
    /** @var list<string> gültige Zugangsschlüssel; mit ihnen sind auch private Repositorys lesbar */
    public array $schluessel = [];
    /** Ab so vielen Einträgen meldet der Baum `truncated`. */
    public int $baumgrenze = 100000;
    private ?string $protokolldatei = null;
    /** @var array<int, array<string, mixed>> */
    private array $repos = [];
    /** @var array<string, int> Name klein => Kennung */
    private array $namen = [];
    /** @var array<string, int> frühere Namen */
    private array $umleitungen = [];
    private int $naechste = 1000;
    /** @var list<array{muster: string, antwort: array<string, mixed>|Closure, anzahl: int}> */
    private array $gestoert = [];

    /** @param array<string, mixed> $felder überschreibt Felder der Antwort; `license` darf eine SPDX-Kennung sein */
    public function repo(string $name, array $felder = []): int
    {
        $id = $this->namen[strtolower($name)] ?? null;
        if ($id === null) {
            $id = (int) ($felder['id'] ?? ++$this->naechste);
            $this->namen[strtolower($name)] = $id;
            unset($this->umleitungen[strtolower($name)]);
            $this->repos[$id] = ['felder' => ['id' => $id, 'full_name' => $name, 'private' => false, 'visibility' => 'public', 'default_branch' => 'main', 'description' => null, 'license' => null, 'topics' => [], 'archived' => false], 'branches' => [], 'tags' => [], 'commits' => [], 'baeume' => [], 'releases' => []];
        }
        if (is_string($felder['license'] ?? null)) {
            $felder['license'] = ['key' => strtolower($felder['license']), 'spdx_id' => $felder['license'], 'name' => $felder['license'] . ' License'];
        }
        $this->repos[$id]['felder'] = $felder + $this->repos[$id]['felder'];

        return $id;
    }

    /** Der alte Name leitet um, bis ihn ein neues Repository belegt. */
    public function umbenennen(string $alt, string $neu): void
    {
        $id = $this->namen[strtolower($alt)];
        unset($this->namen[strtolower($alt)], $this->umleitungen[strtolower($neu)]);
        $this->umleitungen[strtolower($alt)] = $id;
        $this->namen[strtolower($neu)] = $id;
        $this->repos[$id]['felder']['full_name'] = $neu;
    }

    public function loeschen(string $name): void
    {
        unset($this->repos[$this->namen[strtolower($name)]], $this->namen[strtolower($name)]);
    }

    /**
     * Neuer Stand eines Branches; `$dateien` ist der ganze Inhalt.
     *
     * @param array<string, string|array<string, string>> $dateien
     * @return array{commit: string, tree: string}
     */
    public function commit(string $name, string $branch, array $dateien, string $datum = '2026-12-31T10:00:00Z'): array
    {
        $id = $this->namen[strtolower($name)];
        $baum = $this->baum($id, $dateien);
        $commit = sha1($name . $branch . $baum . $datum . count($this->repos[$id]['commits']));
        $this->repos[$id]['commits'][$commit] = ['tree' => $baum, 'datum' => $datum, 'dateien' => $dateien];
        $this->repos[$id]['branches'][$branch] = $commit;

        return ['commit' => $commit, 'tree' => $baum];
    }

    public function branchLoeschen(string $name, string $branch): void
    {
        unset($this->repos[$this->namen[strtolower($name)]]['branches'][$branch]);
    }

    /**
     * Release anlegen oder ändern (gleicher Tag = gleiches Release).
     *
     * @param array<string, mixed> $felder Felder der Antwort; `assets` als Liste von Dateinamen
     */
    public function release(string $name, string $tag, array $felder = []): int
    {
        $repo = &$this->repos[$this->namen[strtolower($name)]];
        $alt = $repo['releases'][$tag] ?? null;
        $id = (int) ($alt['id'] ?? $felder['id'] ?? 50000 + count($repo['releases']) + 100 * ($repo['felder']['id'] % 1000));
        $web = 'https://github.com/' . $repo['felder']['full_name'] . '/releases/';
        if (isset($felder['assets'])) {
            $felder['assets'] = array_map(static fn (string $datei, int $nr): array => ['id' => $id * 100 + $nr, 'name' => $datei, 'size' => 1000 + $nr, 'state' => 'uploaded', 'browser_download_url' => $web . 'download/' . rawurlencode($tag) . '/' . rawurlencode($datei)], $felder['assets'], array_keys($felder['assets']));
        }
        $repo['releases'][$tag] = $felder + ($alt ?? ['id' => $id, 'tag_name' => $tag, 'name' => $tag, 'body' => '', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-12-01T10:00:00Z', 'html_url' => $web . 'tag/' . rawurlencode($tag), 'assets' => [], 'author' => ['login' => 'jemand']]);
        $repo['tags'][$tag] = true;

        return $id;
    }

    public function releaseLoeschen(string $name, string $tag): void
    {
        unset($this->repos[$this->namen[strtolower($name)]]['releases'][$tag]);
    }

    /**
     * Anfragen, auf die das Muster passt, anders beantworten. `$antwort` ergänzt `status`, `body`, `headers` oder ist eine Funktion der Adresse,
     * die null für die normale Antwort liefert. Eine Funktion übersteht einrichten() nicht.
     *
     * @param array<string, mixed>|Closure $antwort
     * @param int $anzahl 0 = immer
     */
    public function antworte(string $muster, array|Closure $antwort, int $anzahl = 0): void
    {
        $this->gestoert[] = ['muster' => $muster, 'antwort' => $antwort, 'anzahl' => $anzahl];
    }

    public function normal(): void
    {
        $this->gestoert = [];
    }

    public function abruf(): Closure
    {
        return fn (string $url, array $options): array => $this->anfrage($url, $options);
    }

    /** @return list<string> Adressen seit dem letzten Aufruf, ohne `https://` */
    public function adressen(): array
    {
        $adressen = array_map(static fn (array $anfrage): string => substr($anfrage['url'], 8), $this->anfragen);
        $this->anfragen = [];

        return $adressen;
    }

    /** In jedem Prozess der Testinstallation antwortet danach dieses GitHub mit dem heutigen Stand. */
    public function einrichten(LiveSite $site): void
    {
        $ablage = $site->dir . '/private/nachgestelltes-github';
        $kopie = clone $this;
        $kopie->anfragen = [];
        $kopie->protokolldatei = $ablage . '.log';
        $kopie->gestoert = array_values(array_filter($kopie->gestoert, static fn (array $regel): bool => is_array($regel['antwort'])));
        file_put_contents($ablage . '.ser.neu', serialize($kopie));
        rename($ablage . '.ser.neu', $ablage . '.ser');
        $vorspann = $site->dir . '/private/live-prepend.php';
        $code = (string) file_get_contents($vorspann);
        if (!str_contains($code, 'nachgestelltes-github')) {
            file_put_contents($vorspann, $code . <<<'PHP_CODE'
                spl_autoload_register(static function (string $class): void {
                    if ($class !== 'CMS\\Services\\Downloads\\Github\\GithubClient') {
                        return;
                    }
                    require_once dirname(__DIR__) . '/core/Services/Downloads/Github/GithubClient.php';
                    require_once '%TESTS%';
                    CMS\Services\Downloads\Github\GithubClient::useFetch(unserialize((string) file_get_contents(__DIR__ . '/nachgestelltes-github.ser'))->abruf());
                }, true, true);

                PHP_CODE);
            file_put_contents($vorspann, str_replace('%TESTS%', __FILE__, (string) file_get_contents($vorspann)));
        }
    }

    /** @return list<array{url: string, schluessel: bool}> Anfragen der Testinstallation seit dem letzten Aufruf */
    public function protokoll(LiveSite $site): array
    {
        $datei = $site->dir . '/private/nachgestelltes-github.log';
        $zeilen = is_file($datei) ? array_map(static fn (string $zeile): array => json_decode($zeile, true), file($datei, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
        @unlink($datei);

        return $zeilen;
    }

    // ── Antworten ──────────────────────────────────────────────────────────

    /** @param array<string, mixed> $options */
    private function anfrage(string $url, array $options): array
    {
        $kopf = (array) ($options['headers'] ?? []);
        $this->anfragen[] = ['url' => $url, 'headers' => $kopf, 'timeout' => (int) ($options['timeout'] ?? 0), 'maxBytes' => (int) ($options['maxBytes'] ?? 0)];
        $mit = implode("\n", $kopf);
        $schluessel = preg_match('/^Authorization: Bearer (.+)$/m', $mit, $treffer) === 1 ? $treffer[1] : null;
        if ($this->protokolldatei !== null) {
            file_put_contents($this->protokolldatei, json_encode(['url' => $url, 'schluessel' => $schluessel !== null], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        }
        $api = str_starts_with($url, 'https://api.github.com/');
        $antwort = null;
        foreach ($this->gestoert as $nr => $regel) {
            if (preg_match($regel['muster'], $url) !== 1) {
                continue;
            }
            $antwort = $regel['antwort'] instanceof Closure ? ($regel['antwort'])($url, $options) : $regel['antwort'];
            if ($antwort !== null) {
                if ($regel['anzahl'] === 1) {
                    unset($this->gestoert[$nr]);
                } elseif ($regel['anzahl'] > 1) {
                    $this->gestoert[$nr]['anzahl']--;
                }
                break;
            }
        }
        if ($antwort === null) {
            $antwort = match (true) {
                $api && $schluessel !== null && !in_array($schluessel, $this->schluessel, true) => self::json(['message' => 'Bad credentials'], 401),
                $api => $this->api(substr($url, 23), $schluessel !== null),
                str_starts_with($url, 'https://raw.githubusercontent.com/') => $this->datei(substr($url, 34)),
                default => throw new RuntimeException('Fremde Adresse abgerufen: ' . $url),
            };
        }
        $antwort += ['status' => 200, 'body' => '', 'headers' => []];
        $antwort['headers'] = array_change_key_case($antwort['headers']);
        if ($api && $antwort['status'] === 200) {
            $etag = '"' . sha1($antwort['body']) . '"';
            $antwort['headers'] += ['etag' => $etag];
            if (str_contains($mit, 'If-None-Match: ' . $etag)) {
                $antwort = ['status' => 304, 'body' => ''] + $antwort;
            }
        }
        if ($api && $this->rest !== null) {
            $this->rest = max(0, $this->rest - ($antwort['status'] === 304 && $schluessel !== null ? 0 : 1));
            $antwort['headers'] += ['x-ratelimit-remaining' => (string) $this->rest, 'x-ratelimit-reset' => (string) ($this->zurueckAb ?: time() + 1800)];
        }
        $zuGross = ($options['maxBytes'] ?? 0) > 0 && strlen($antwort['body']) > $options['maxBytes'];
        $erfolg = !$zuGross && $antwort['status'] >= 200 && $antwort['status'] < 300;

        // Wie Http\Client: Fehler tragen `error`, eine zu große Antwort `tooLarge` und keinen Inhalt.
        return ['success' => $erfolg, 'body' => $zuGross ? '' : $antwort['body']] + $antwort + ['contentType' => 'application/json'] + ($erfolg ? [] : ['error' => 'Status ' . $antwort['status']]) + ($zuGross ? ['tooLarge' => true] : []);
    }

    private function api(string $pfad, bool $berechtigt): array
    {
        if (preg_match('~^(?:repositories/(\d+)|repos/([^/?]+/[^/?]+))(?:/([^?]*))?(?:\?(.*))?\z~', $pfad, $treffer) !== 1) {
            return self::json(['message' => 'Not Found'], 404);
        }
        $name = strtolower(rawurldecode($treffer[2] ?? ''));
        $rest = $treffer[3] ?? '';
        if (isset($this->umleitungen[$name])) {
            return self::json(['message' => 'Moved Permanently'], 301, ['location' => 'https://api.github.com/repositories/' . $this->umleitungen[$name] . ($rest !== '' ? '/' . $rest : '')]);
        }
        $repo = $this->repos[$name !== '' ? ($this->namen[$name] ?? 0) : (int) $treffer[1]] ?? null;
        if ($repo === null || ($repo['felder']['private'] !== false && !$berechtigt)) {
            return self::json(['message' => 'Not Found'], 404);
        }
        parse_str($treffer[4] ?? '', $abfrage);
        if ($rest === '') {
            return self::json($repo['felder']);
        }
        if (str_starts_with($rest, 'branches/')) {
            $branch = rawurldecode(substr($rest, 9));
            $sha = $repo['branches'][$branch] ?? null;
            if ($sha === null) {
                return self::json(['message' => 'Branch not found'], 404);
            }
            $commit = $repo['commits'][$sha];

            return self::json(['name' => $branch, 'commit' => ['sha' => $sha, 'commit' => ['author' => ['name' => 'Jemand', 'email' => 'jemand@example.test', 'date' => $commit['datum']], 'committer' => ['name' => 'Jemand', 'date' => $commit['datum']], 'tree' => ['sha' => $commit['tree']]]]]);
        }
        if (preg_match('~^git/matching-refs/(heads|tags)/(.+)\z~', $rest, $ref) === 1) {
            $anfang = rawurldecode($ref[2]);
            $namen = array_filter(array_map('strval', array_keys($repo[$ref[1] === 'heads' ? 'branches' : 'tags'])), static fn (string $eintrag): bool => str_starts_with($eintrag, $anfang));

            return self::json(array_values(array_map(static fn (string $eintrag): array => ['ref' => 'refs/' . $ref[1] . '/' . $eintrag], $namen)));
        }
        if (preg_match('~^git/trees/([0-9a-f]{40})\z~', $rest, $ref) === 1) {
            if (!isset($repo['baeume'][$ref[1]])) {
                return self::json(['message' => $repo['commits'] === [] ? 'Git Repository is empty.' : 'Not Found'], $repo['commits'] === [] ? 409 : 404);
            }
            $liste = self::aufzaehlen($repo['baeume'], $ref[1], isset($abfrage['recursive']));

            return self::json(['sha' => $ref[1], 'tree' => array_slice($liste, 0, $this->baumgrenze), 'truncated' => count($liste) > $this->baumgrenze]);
        }
        $sichtbar = array_values(array_filter($repo['releases'], static fn (array $release): bool => !$release['draft'] || $berechtigt));
        usort($sichtbar, static fn (array $a, array $b): int => strcmp((string) $b['published_at'], (string) $a['published_at']));
        if ($rest === 'releases') {
            return self::json(array_slice($sichtbar, 0, (int) ($abfrage['per_page'] ?? 30)));
        }
        if ($rest === 'releases/latest') {
            $regulaer = array_values(array_filter($sichtbar, static fn (array $release): bool => !$release['draft'] && !$release['prerelease']));
            $gewaehlt = array_values(array_filter($regulaer, static fn (array $release): bool => ($release['make_latest'] ?? false) === true));

            return $regulaer === [] ? self::json(['message' => 'Not Found'], 404) : self::json($gewaehlt[0] ?? $regulaer[0]);
        }

        return self::json(['message' => 'Not Found'], 404);
    }

    private function datei(string $pfad): array
    {
        [$besitzer, $repo, $commit, $datei] = array_map('rawurldecode', explode('/', $pfad, 4)) + ['', '', '', ''];
        $eintrag = $this->repos[$this->namen[strtolower($besitzer . '/' . $repo)] ?? 0] ?? null;
        $inhalt = $eintrag !== null && $eintrag['felder']['private'] === false ? ($eintrag['commits'][$commit]['dateien'][$datei] ?? null) : null;

        return is_string($inhalt) ? ['body' => $inhalt] : ['status' => 404, 'body' => '404: Not Found'];
    }

    private static function json(array $daten, int $status = 200, array $kopf = []): array
    {
        return ['status' => $status, 'body' => (string) json_encode($daten, JSON_UNESCAPED_SLASHES), 'headers' => $kopf];
    }

    // ── Bäume wie in Git ───────────────────────────────────────────────────

    /** @param array<string, string|array<string, string>> $dateien */
    private function baum(int $id, array $dateien): string
    {
        $ordner = [];
        $eintraege = [];
        foreach ($dateien as $pfad => $inhalt) {
            [$kopf, $rest] = explode('/', (string) $pfad, 2) + ['', null];
            if ($rest !== null) {
                $ordner[$kopf][$rest] = $inhalt;
                continue;
            }
            $eintraege[$kopf] = match (true) {
                isset($inhalt['submodul']) && is_array($inhalt) => ['mode' => '160000', 'type' => 'commit', 'sha' => $inhalt['submodul']],
                is_array($inhalt) => ['mode' => '120000', 'type' => 'blob', 'sha' => self::blob($inhalt['link']), 'size' => strlen($inhalt['link'])],
                default => ['mode' => '100644', 'type' => 'blob', 'sha' => self::blob($inhalt), 'size' => strlen($inhalt)],
            };
        }
        foreach ($ordner as $name => $inhalt) {
            $eintraege[$name] = ['mode' => '040000', 'type' => 'tree', 'sha' => $this->baum($id, $inhalt)];
        }
        $schluessel = static fn (int|string $name): string => $name . ($eintraege[$name]['type'] === 'tree' ? '/' : '');
        uksort($eintraege, static fn (int|string $a, int|string $b): int => strcmp($schluessel($a), $schluessel($b)));
        $roh = '';
        foreach ($eintraege as $name => $eintrag) {
            $roh .= ltrim($eintrag['mode'], '0') . ' ' . $name . "\0" . hex2bin($eintrag['sha']);
        }
        $sha = sha1('tree ' . strlen($roh) . "\0" . $roh);
        $this->repos[$id]['baeume'][$sha] = $eintraege;

        return $sha;
    }

    public static function blob(string $inhalt): string
    {
        return sha1('blob ' . strlen($inhalt) . "\0" . $inhalt);
    }

    /** @return list<array<string, mixed>> */
    private static function aufzaehlen(array $baeume, string $sha, bool $tief, string $davor = ''): array
    {
        $liste = [];
        foreach ($baeume[$sha] as $name => $eintrag) {
            $liste[] = ['path' => $davor . $name] + $eintrag;
            if ($tief && $eintrag['type'] === 'tree') {
                array_push($liste, ...self::aufzaehlen($baeume, $eintrag['sha'], true, $davor . $name . '/'));
            }
        }

        return $liste;
    }
}
