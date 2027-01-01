<?php
/**
 * Werkzeug für die Abläufe in `abgleich/`: eine Website, ein nachgestelltes GitHub und eine Uhr, die nur der Test stellt. Läuft in einem Prozess der
 * Testinstallation; die Ergebnisse gehen als JSON an `verbindung.php`.
 */

declare(strict_types=1);

use CMS\Database;
use CMS\Hooks;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Downloads\DownloadService;
use CMS\Services\Downloads\Github\{EntryPlanner, EntryWriter, GithubClient, GithubException, GithubRateLimit, SourceException, SourceItems, SourceRepository, SourceService, SourceSync};

require_once dirname(__DIR__) . '/github.php';

final class Lauf
{
    public NachgestelltesGithub $hub;
    public SourceRepository $quellen;
    public SourceService $dienst;
    public SourceItems $ziele;
    public EntryPlanner $planer;
    public EntryWriter $schreiber;
    public DownloadService $downloads;
    public Database $db;
    /** Uhr des Laufs (Unixzeit) */
    public float $zeit;
    /** @var list<array{0: bool, 1: string, 2: string}> */
    private static array $ergebnisse = [];
    private static int $nummer = 0;

    public function __construct(public string $repo = 'anna/werkzeuge', array $felder = ['license' => 'MIT', 'topics' => ['windows']])
    {
        $this->zeit = (float) strtotime('2027-03-01 08:00:00');
        $this->hub = new NachgestelltesGithub();
        $this->hub->repo($repo, ['id' => 7000 + getmypid() % 100000 * 100 + ++self::$nummer] + $felder);
        $this->db = Database::instance();
        $this->quellen = new SourceRepository();
        $this->dienst = new SourceService($this->quellen, fn (float $ende): GithubClient => $this->client($this->zeit + 25));
        $this->schreiber = new EntryWriter($this->quellen);
        $this->ziele = new SourceItems($this->dienst, $this->schreiber);
        $this->planer = new EntryPlanner($this->dienst, $this->schreiber);
        $this->downloads = DownloadService::getInstance();
    }

    public function client(float $ende): GithubClient
    {
        return new GithubClient(null, $ende, $this->hub->abruf(), new GithubRateLimit(sys_get_temp_dir() . '/grenze-' . getmypid() . '-' . spl_object_id($this) . '.json', fn (): float => $this->zeit), clock: fn (): float => $this->zeit);
    }

    public function abgleich(): SourceSync
    {
        return new SourceSync($this->quellen, $this->client(...), fn (): float => $this->zeit, writer: $this->schreiber);
    }

    public function kategorie(string $name = 'Werkzeuge'): int
    {
        return (int) $this->downloads->saveCategory(['name' => $name . ' ' . getmypid() . '-' . ++self::$nummer])['id'];
    }

    /** @param array<string, mixed> $eingabe */
    public function verbinden(string $pfad = '', array $eingabe = [], ?int $kategorie = null): int
    {
        return $this->dienst->connect($kategorie ?? $this->kategorie(), 'https://github.com/' . $this->repo . $pfad, $eingabe, 1)['id'];
    }

    /**
     * Auswählen und anlegen, bis der Auftrag fertig ist
     *
     * @param list<string> $pfade
     * @return array<string, int> Pfad => Download
     */
    public function anlegen(int $quelle, array $pfade, string $status = 'published'): array
    {
        $this->planer->select($quelle, $pfade);
        $this->planer->change($quelle, [], $status);
        $auftrag = $this->planer->start($quelle, 1);
        for ($i = 0; $i < 30 && in_array($auftrag['status'], ['pending', 'running'], true); $i++) {
            $auftrag = $this->planer->step($quelle, $auftrag['id'], 1);
        }
        if ($auftrag['errors'] !== []) {
            throw new RuntimeException(implode(' | ', $auftrag['errors']));
        }

        return $this->eintraege($quelle);
    }

    /** @return array<string, int> Pfad => Download */
    public function eintraege(int $quelle): array
    {
        return array_column(array_filter($this->quellen->items($quelle), static fn (array $item): bool => $item['download_id'] !== null), 'download_id', 'path');
    }

    /** @return array<string, string> Pfad => Zustand */
    public function zustaende(int $quelle): array
    {
        return array_column($this->quellen->items($quelle), 'state', 'path');
    }

    /** @param array<int, string> $uebernehmen */
    public function lauf(int $quelle, array $uebernehmen = []): array
    {
        return $this->abgleich()->run($quelle, 'manual', 1, $uebernehmen);
    }

    public function stunden(float $stunden): void
    {
        $this->zeit += $stunden * 3600;
    }

    /** @param array<string, mixed> $dateien */
    public function commit(array $dateien, string $datum = '2027-03-01T05:00:00Z', string $branch = 'main'): void
    {
        $this->hub->commit($this->repo, $branch, $dateien, $datum);
    }

    /** @return array<string, mixed> */
    public function voll(int $id): array
    {
        return (array) $this->downloads->getFull($id);
    }

    public function status(int $id): string
    {
        return (string) $this->db->get_var("SELECT status FROM {$this->db->getPrefix()}downloads_items WHERE id = ?", [$id]);
    }

    /** @return array<string, array<string, mixed>> Nummer => Version, die aktuelle zuerst */
    public function versionen(int $id): array
    {
        return array_column($this->downloads->repository()->versionsFor($id), null, 'version');
    }

    public function aktuell(int $id): string
    {
        return (string) ($this->downloads->repository()->currentVersion($id)['version'] ?? '');
    }

    /** @return list<string> Arten der Berichtszeilen zu einem Pfad */
    public static function arten(array $bericht, ?string $pfad = null): array
    {
        return array_values(array_column(array_filter($bericht['details'], static fn (array $zeile): bool => $pfad === null || ($zeile['path'] ?? '') === $pfad), 'type'));
    }

    /** @return list<string> offener Alarm mit genau diesem Schlüssel */
    public static function alarme(string $schluessel): array
    {
        $zustand = AlertService::instance()->state($schluessel);

        return $zustand !== null && empty($zustand['resolved_at']) ? [$schluessel] : [];
    }

    /**
     * Zweiter Prozess mit demselben nachgestellten GitHub und derselben Uhr; `$lauf` steht bereit.
     *
     * @return array{0: resource, 1: array<int, resource>}
     */
    public function daneben(string $code): array
    {
        $vorlage = ABSPATH . 'private/daneben-' . ++self::$nummer;
        file_put_contents($vorlage . '.ser', serialize($this->hub));
        file_put_contents($vorlage . '.php', "<?php\nrequire dirname(__DIR__) . '/config.php';\nrequire ABSPATH . 'core/autoload.php';\ndate_default_timezone_set('Europe/Berlin');\nrequire ABSPATH . 'includes/functions.php';\nrequire " . var_export(__FILE__, true)
            . ";\n\$lauf = new Lauf(" . var_export($this->repo, true) . ");\n\$lauf->hub = unserialize((string) file_get_contents(__DIR__ . '/" . basename($vorlage) . ".ser'));\n\$lauf->zeit = {$this->zeit};\n" . $code);
        $prozess = proc_open([PHP_BINARY, $vorlage . '.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $leitungen);

        return [$prozess, $leitungen];
    }

    /** @param array{0: resource, 1: array<int, resource>} $neben */
    public static function ende(array $neben): string
    {
        $ausgabe = (string) stream_get_contents($neben[1][1]);
        proc_close($neben[0]);

        return trim($ausgabe);
    }

    public static function grund(Closure $aufruf): string
    {
        try {
            $aufruf();
        } catch (GithubException | SourceException $e) {
            return $e->reason;
        }

        return '';
    }

    /** @return list<list<mixed>> Aufrufe des Hooks ab jetzt */
    public static function hoere(string $hook, array &$liste): void
    {
        Hooks::addAction($hook, static function (mixed ...$werte) use (&$liste): void {
            $liste[] = $werte;
        }, 10);
    }

    public static function gleich(mixed $soll, mixed $ist, string $text): void
    {
        self::$ergebnisse[] = [$soll === $ist, $text, $soll === $ist ? '' : 'erwartet ' . json_encode($soll, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ', bekommen ' . json_encode($ist, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    public static function wahr(bool $ist, string $text): void
    {
        self::gleich(true, $ist, $text);
    }

    public static function fertig(): void
    {
        echo '#JSON#', json_encode(self::$ergebnisse, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
