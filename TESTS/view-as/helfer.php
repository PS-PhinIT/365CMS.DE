<?php
/** Wegwerf-Installation für „Als Benutzer ansehen“: Anmeldung, Start, Aufrufe und Vergleich von Datenbank und Dateien. */

declare(strict_types=1);

final class Ansicht
{
    public const PASSWORT = 'Mitglied-2026!x';
    public const GRUND = 'Mitglied meldet eine leere Seite';

    public readonly LiveSite $site;
    public readonly PDO $pdo;
    public int $mitglied;
    public string $admin;

    public function __construct(string $name)
    {
        $this->site = LiveSite::start($name);
        $this->pdo = $this->site->pdo();
        // Vor der ersten Anfrage: PHP merkt sich das Ziel der Verknüpfung auf das Repository.
        unlink($this->site->dir . '/plugins');
        mkdir($this->site->dir . '/plugins');
        $this->pdo->exec("SET SESSION sql_mode = ''");
        $this->option('view_as_enabled', '1');
        $this->php("CMS\\Services\\SettingsService::getInstance()->set('core_modules', 'community', true); melde(true);");
        $this->mitglied = $this->site->createUser('erika', self::PASSWORT);
        $this->anmelden();
    }

    public function anmelden(): void
    {
        $this->admin = (string) $this->site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
        T::check($this->admin !== '', 'Administration angemeldet');
    }

    public function option(string $name, string $wert): void
    {
        $this->pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)')->execute([$name, $wert]);
    }

    /** @param array<string, mixed> $werte */
    public function einfuegen(string $tabelle, array $werte): int
    {
        $this->pdo->prepare('INSERT INTO cms_' . $tabelle . ' (' . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

        return (int) $this->pdo->lastInsertId();
    }

    public function wert(string $sql, array $werte = []): mixed
    {
        $abfrage = $this->pdo->prepare($sql);
        $abfrage->execute($werte);

        return $abfrage->fetchColumn();
    }

    /**
     * Start über die Benutzerverwaltung, wie ihn das Formular absendet.
     *
     * @param array<string, string> $felder überschreibt die Felder der Anfrage
     * @return array{status: int, headers: array<string, list<string>>, body: string, location: string}
     */
    public function starten(array $felder = [], ?string $jar = null): array
    {
        $jar ??= $this->admin;
        $seite = '/admin/users?action=edit&id=' . $this->mitglied;
        $token = LiveSite::csrfToken($this->site->request($seite, $jar)['body'], 'name="username"') ?: LiveSite::csrfToken($this->site->request($seite, $jar)['body']);

        return $this->site->request($seite, $jar, $felder + [
            'csrf_token' => $token, 'action' => 'view_as', 'id' => (string) $this->mitglied, 'view_as_reason' => self::GRUND, 'view_as_password' => LiveSite::ADMIN_PASSWORD,
        ]);
    }

    /** Ansicht, die für den folgenden Abschnitt laufen muss; ID. */
    public function laufend(?string $jar = null): int
    {
        $antwort = $this->starten([], $jar);
        T::same([303, '/'], [$antwort['status'], (string) parse_url($antwort['location'], PHP_URL_PATH)], 'Ansicht gestartet');

        return (int) $this->wert('SELECT MAX(id) FROM cms_view_as_sessions');
    }

    /** @return array{status: int, headers: array<string, list<string>>, body: string, location: string} */
    public function holen(string $weg, ?string $jar = null): array
    {
        return $this->site->request($weg, $jar ?? $this->admin);
    }

    /** Token des Knopfs „Ansicht beenden“ von einer gesperrten Seite. */
    public function endToken(?string $jar = null): string
    {
        return preg_match('/name="view_as_token" value="([0-9a-f]{64})"/', $this->holen('/admin', $jar)['body'], $m) === 1 ? $m[1] : '';
    }

    /** @return array{status: int, headers: array<string, list<string>>, body: string, location: string} */
    public function beenden(?string $jar = null): array
    {
        return $this->site->request('/view-as/end', $jar ?? $this->admin, ['view_as_token' => $this->endToken($jar)]);
    }

    public function sitzungsnummer(?string $jar = null): string
    {
        return preg_match('/\tPHPSESSID\t(\S+)/', (string) file_get_contents($jar ?? $this->admin), $m) === 1 ? $m[1] : '';
    }

    public function ansicht(int $id): array
    {
        $abfrage = $this->pdo->prepare('SELECT * FROM cms_view_as_sessions WHERE id = ?');
        $abfrage->execute([$id]);

        return $abfrage->fetch() ?: [];
    }

    /** @return list<array{method: string, path: string, result: string}> */
    public function aufrufe(int $id): array
    {
        return $this->pdo->query('SELECT method, path, result FROM cms_view_as_requests WHERE view_id = ' . $id . ' ORDER BY id')->fetchAll();
    }

    /** @return array{method: string, path: string, result: string}|null */
    public function letzterAufruf(): ?array
    {
        return $this->pdo->query('SELECT method, path, result FROM cms_view_as_requests ORDER BY id DESC LIMIT 1')->fetch() ?: null;
    }

    /** @return array<string, string> Tabelle => Prüfsumme */
    public function tabellen(): array
    {
        $namen = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $summen = [];
        foreach ($this->pdo->query('CHECKSUM TABLE `' . implode('`, `', $namen) . '`')->fetchAll(PDO::FETCH_NUM) as [$name, $summe]) {
            $summen[substr((string) $name, strpos((string) $name, '.cms_') + 5)] = (string) $summe;
        }

        return $summen;
    }

    /** @return array<string, string> eigene Dateien der Installation => Rechte, Zeit, Größe und Inhalt (ohne Serverprotokoll) */
    public function dateien(): array
    {
        clearstatcache();
        $liste = [];
        foreach (['cache', 'logs', 'uploads', 'config', 'backups', 'private'] as $ordner) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->site->dir . '/' . $ordner, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $datei) {
                $weg = substr($datei->getPathname(), strlen($this->site->dir) + 1);
                if ($weg !== 'logs/server.log') {
                    $liste[$weg] = decoct($datei->getPerms()) . ($datei->isFile() ? ' ' . $datei->getMTime() . ' ' . $datei->getSize() . ' ' . md5_file($datei->getPathname()) : '');
                }
            }
        }

        return $liste;
    }

    /** @return list<string> Schlüssel, die neu, weg oder anders sind */
    public static function unterschiede(array $vorher, array $nachher): array
    {
        $namen = array_keys(array_diff_assoc($vorher, $nachher) + array_diff_assoc($nachher, $vorher));
        sort($namen);

        return $namen;
    }

    /** PHP in einem eigenen Prozess der Installation; das Ergebnis steht als JSON in der letzten Zeile. */
    public function php(string $code): mixed
    {
        $ausgabe = trim($this->site->runPhp("require_once dirname(__DIR__) . '/includes/functions.php';\n" . 'function melde(mixed $wert): void { echo "\n", json_encode($wert, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }' . "\n" . $code));
        $zeilen = explode("\n", $ausgabe);
        $ergebnis = json_decode((string) end($zeilen), true);
        if ($ergebnis === null && end($zeilen) !== 'null') {
            T::check(false, 'Prozess ohne Ergebnis', substr($ausgabe, 0, 1500));
        }

        return $ergebnis;
    }

    /** Genau dieses Plugin anlegen und einschalten. */
    public function plugin(string $name, string $code): void
    {
        $ordner = $this->site->dir . '/plugins';
        if (!is_dir($ordner . '/' . $name)) {
            mkdir($ordner . '/' . $name);
        }
        file_put_contents($ordner . '/' . $name . '/' . $name . '.php', "<?php\n/* Plugin Name: {$name}\n * Version: 1.0.0 */\n" . $code);
        $this->option('active_plugins', (string) json_encode([$name]));
    }

    /** Eigene Zeilen im Protokoll der Installation, die auf einen Fehler im Kern deuten. */
    public function fehler(): string
    {
        preg_match_all('/^.*(?:PHP (?:Fatal|Warning|Notice|Deprecated)|Uncaught|ReadOnlyException).*$/m', $this->site->logs(), $treffer);

        return implode("\n", array_slice(array_unique($treffer[0]), 0, 5));
    }
}
