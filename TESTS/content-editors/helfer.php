<?php
/** Wegwerf-Installation mit mehreren Rollen für `content.editors`. */

declare(strict_types=1);

final class Redaktion
{
    public const PASSWORT = 'Redaktion-2027!x';

    public readonly LiveSite $site;
    public readonly PDO $pdo;
    /** @var array<string, string> Konto => Cookie-Datei */
    public array $jar = [];
    /** @var array<string, int> Konto => ID */
    public array $id = [];

    public function __construct(string $name)
    {
        $this->site = LiveSite::start($name);
        $this->pdo = $this->site->pdo();
        $this->pdo->exec("SET SESSION sql_mode = ''");
        $this->jar['admin'] = (string) $this->site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
        $this->id['admin'] = (int) $this->pdo->query("SELECT id FROM cms_users WHERE role = 'admin'")->fetchColumn();
    }

    /** @param list<string> $rechte zusätzlich zu den Rechten der Rolle */
    public function konto(string $name, string $rolle, array $rechte = []): void
    {
        foreach ($rechte as $recht) {
            $this->site->grant($rolle, $recht);
        }
        $this->id[$name] = $this->site->createUser($name, self::PASSWORT, $rolle);
        $this->jar[$name] = (string) $this->site->login($name, self::PASSWORT);
        T::check($this->jar[$name] !== '', $name . ' angemeldet');
    }

    /** @param array<string, string>|null $post */
    public function holen(string $konto, string $weg, ?array $post = null, array $kopf = []): array
    {
        return $this->site->request($weg, $konto === '' ? null : $this->jar[$konto], $post, $kopf);
    }

    public function einfuegen(string $tabelle, array $werte): int
    {
        $this->pdo->prepare('INSERT INTO cms_' . $tabelle . ' (' . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $werte */
    public function inhalt(string $tabelle, string $titel, string $autor, ?int $kategorie = null, array $werte = []): int
    {
        return $this->einfuegen($tabelle, $werte + ['title' => $titel, 'slug' => strtolower((string) preg_replace('/\W+/', '-', $titel)), 'content' => '', 'status' => 'draft', 'author_id' => $this->id[$autor], 'category_id' => $kategorie]);
    }

    /** Bereichsregel einer Rolle; Kategorien leer: alle. */
    public function regel(string $rolle, string $typ, array $kategorien, string $aktionen, string $felder = ''): void
    {
        $this->pdo->prepare('INSERT INTO cms_role_content_rules (role, content_type, name, category_mode, include_children, actions' . ($felder !== '' ? ', field_groups' : '') . ', created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?'
            . ($felder !== '' ? ', ?' : '') . ", '2027-01-01 10:00:00', '2027-01-01 10:00:00')")
            ->execute(array_values(array_filter([$rolle, $typ, 'Regel ' . $typ . count($kategorien), $kategorien !== [] ? 'selected' : 'all', $aktionen, $felder], static fn (string $wert): bool => $wert !== '')));
        $id = (int) $this->pdo->lastInsertId();
        foreach ($kategorien as $kategorie) {
            $this->einfuegen('role_content_rule_categories', ['rule_id' => $id, 'category_id' => $kategorie]);
        }
        $this->php('CMS\\Services\\Content\\Access\\RuleFlags::recount(CMS\\Database::instance());');
    }

    public function php(string $code): string
    {
        return $this->site->runPhp("require_once ABSPATH . 'includes/functions.php';\n" . $code);
    }

    public function wert(string $sql, array $werte = []): mixed
    {
        $abfrage = $this->pdo->prepare($sql);
        $abfrage->execute($werte);

        return $abfrage->fetchColumn();
    }

    /** Versteckte Felder eines Editors, wie ihn der Browser absendet. @return array<string, string> */
    public function formular(string $konto, string $weg, string $id): array
    {
        $seite = $this->holen($konto, $weg)['body'];
        $form = explode('</form>', explode('id="' . $id . '"', $seite, 2)[1] ?? '', 2)[0];
        preg_match_all('/<input type="hidden" name="([a-z_]+)"(?: id="[^"]*")? value="([^"]*)"/', $form, $felder);

        return array_map(static fn (string $wert): string => html_entity_decode($wert, ENT_QUOTES), array_combine($felder[1], $felder[2]))
            + ['_schnittstelle' => preg_match('/data-api-token="([^"]+)"/', $seite, $m) === 1 ? $m[1] : '', '_medien' => preg_match('/"csrfToken":"([^"]+)"/', html_entity_decode($seite, ENT_QUOTES), $m) === 1 ? $m[1] : ''];
    }

    public function dokument(string $text, string $bild = ''): string
    {
        $bloecke = [['id' => 'absatz0001', 'type' => 'paragraph', 'data' => ['text' => $text]]];
        if ($bild !== '') {
            $bloecke[] = ['id' => 'bild000001', 'type' => 'image', 'data' => ['file' => ['url' => $bild], 'caption' => 'Bild', 'alt' => 'Bild']];
        }

        return (string) json_encode(['time' => 1, 'version' => '2.30', 'blocks' => $bloecke], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Eigene Zeilen im Protokoll, die auf einen Fehler im Kern deuten. */
    public function fehler(): string
    {
        preg_match_all('/^.*(?:PHP (?:Fatal|Warning|Notice|Deprecated)|CMS Fatal Error|Uncaught).*$/m', $this->site->logs(), $treffer);

        return implode("\n", array_slice(array_unique($treffer[0]), 0, 8));
    }
}
