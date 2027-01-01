<?php
/** Teil von content-releases: Pakete anlegen und veröffentlichen im Prozess der Testinstallation, mit einer Verbindung, die sich stören lässt. */

declare(strict_types=1);

use CMS\Database;
use CMS\Hooks;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Releases\ReleaseRunner;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\MailService;

require_once dirname(__DIR__) . '/approval-stages/helfer.php';

/** Anweisung, die sich vor der Ausführung stören lässt; dort meldet der Server auch einen Deadlock. */
final class GestoerteAnweisung extends PDOStatement
{
    private function __construct(private GestoertesPdo $pdo)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->pdo->merke($this->queryString);

        return parent::execute($params);
    }
}

/** Verbindung, die Anweisungen mitschreibt und an einer gewählten Stelle abbricht. */
final class GestoertesPdo extends PDO
{
    /** @var list<string> Anweisungen innerhalb der äußeren Transaktion */
    public static array $anweisungen = [];
    /** @var (Closure(self, string): void)|null vor jeder Anweisung in einer Transaktion */
    public static ?Closure $vor = null;
    /** @var (Closure(self): void)|null vor dem Commit */
    public static ?Closure $vorCommit = null;
    /** @var (Closure(self): void)|null nach dem Commit */
    public static ?Closure $nachCommit = null;

    public static function setzeEin(): void
    {
        $pdo = new self('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ, PDO::ATTR_EMULATE_PREPARES => false]);
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [GestoerteAnweisung::class, [$pdo]]);
        static $sitzung = null;
        $sitzung ??= Database::instance()->getPdo()->query('SELECT @@session.time_zone AS time_zone, @@session.sql_mode AS sql_mode')->fetch(PDO::FETCH_ASSOC);
        foreach ($sitzung as $name => $wert) {
            $pdo->exec("SET SESSION {$name} = " . $pdo->quote((string) $wert));
        }
        (new ReflectionProperty(Database::class, 'pdo'))->setValue(Database::instance(), $pdo);
    }

    public function merke(string $sql): void
    {
        if ($this->inTransaction()) {
            self::$anweisungen[] = $sql;
            if (self::$vor !== null) {
                (self::$vor)($this, $sql);
            }
        }
    }

    public function exec(string $statement): int|false
    {
        $this->merke($statement);

        return parent::exec($statement);
    }

    public function commit(): bool
    {
        $vor = self::$vorCommit;
        self::$vorCommit = null;
        if ($vor !== null) {
            $vor($this);
        }
        $ok = parent::commit();
        $nach = self::$nachCommit;
        if ($nach !== null) {
            $nach($this);
        }

        return $ok;
    }

    /** Verbindung von außen trennen, wie bei einem Neustart der Datenbank. */
    public function trenne(): void
    {
        $nummer = (int) $this->query('SELECT CONNECTION_ID()')->fetchColumn();
        (new PDO('mysql:host=' . DB_HOST, DB_USER, DB_PASS))->exec('KILL ' . $nummer);
        usleep(50_000);
    }

    /** Was der Server bei einem Deadlock tut: Die ganze Transaktion ist weg, die Anweisung meldet 1213. */
    public function deadlock(): never
    {
        parent::exec('ROLLBACK');
        $e = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        $e->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];
        throw $e;
    }
}

/** Nimmt Mails entgegen, statt sie zu versenden. */
final class StillePost extends MailService
{
    public function __construct()
    {
        (new ReflectionMethod(MailService::class, '__construct'))->invoke($this);
    }

    public function sendDetailed(string $to, string $subject, string $htmlBody, array $headers = []): array
    {
        return ['success' => true];
    }

    public function sendPlainDetailed(string $to, string $subject, string $plainBody, array $headers = []): array
    {
        return ['success' => true];
    }
}

final class Pakete
{
    /** @var list<string> Ereignisse seit `hoere()` */
    public static array $ereignisse = [];

    public static function dienst(): ReleaseService
    {
        return ReleaseService::getInstance();
    }

    /** Paket mit Inhalten; eine Aktion gilt für alle. @param list<DraftKey> $inhalte */
    public static function paket(array $inhalte, string $aktion = 'publish', string $name = 'Herbstaktion'): int
    {
        $id = (int) (self::dienst()->create($name, '', 1)['id'] ?? 0);
        self::nimm($id, $inhalte, $aktion);

        return $id;
    }

    /** @param list<DraftKey> $inhalte @return array<string, mixed> */
    public static function nimm(int $id, array $inhalte, string $aktion = 'publish'): array
    {
        return self::dienst()->add($id, array_map(static fn (DraftKey $key): array => ['type' => Stufen::typ($key), 'id' => $key->id, 'locale' => $key->locale], $inhalte), $aktion, CMS\Services\ContentEditPermission::currentUserId());
    }

    /** @return array<string, mixed> */
    public static function veroeffentliche(int $id, string $konto = 'admin'): array
    {
        return self::dienst()->publish($id, Fassung::als($konto));
    }

    /** Gründe der Prüfung: `block:grund` und `hinweis:grund`, je Eintrag in der Reihenfolge des Pakets, allgemeine zuletzt. @return list<string> */
    public static function gruende(int $id, string $konto = 'admin'): array
    {
        $bericht = self::dienst()->check($id, Fassung::als($konto));
        $gruende = [];
        foreach ($bericht['items'] as $eintrag) {
            array_push($gruende, ...array_map(static fn (array $grund): string => 'block:' . $grund['code'], $eintrag['blocks']), ...array_map(static fn (array $grund): string => 'hinweis:' . $grund['code'], $eintrag['warnings']));
        }

        return [...$gruende, ...array_map(static fn (array $grund): string => 'paket:' . $grund['code'], $bericht['general'])];
    }

    /** Paket auf einen Termin legen, der schon erreicht ist; planen lässt sich nur die Zukunft. */
    public static function faellig(int $id, string $konto = 'admin', int $vor = 60): int
    {
        $antwort = self::dienst()->schedule($id, date('Y-m-d', time() + 86400), '12:00', Fassung::als($konto));
        if (!$antwort['success']) {
            throw new RuntimeException($antwort['error'] . ' ' . implode(' ', $antwort['details'] ?? []));
        }
        Fassung::db()->execute('UPDATE cms_content_releases SET scheduled_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - $vor), $id]);

        return $id;
    }

    /** Ein Cron-Lauf: niemand ist angemeldet. */
    public static function cron(): int
    {
        (new ReflectionProperty(CMS\Auth::class, 'currentUser'))->setValue(CMS\Auth::instance(), null);
        $_SESSION = [];

        return CMS\Services\Content\ChangeSource::during(CMS\Services\Content\ChangeSource::SYSTEM, static fn (): int => (new ReleaseRunner(Fassung::db()))->runDue());
    }

    /** @return array{0: string, 1: string}|null `offen` oder `erledigt` und der Text des Alarms zu einem Paket */
    public static function alarm(int $id): ?array
    {
        $zeile = Fassung::db()->get_row('SELECT * FROM cms_alert_state WHERE alert_key = ?', ['content.release_failed:' . $id]);

        return $zeile === null ? null : [$zeile->resolved_at === null ? 'offen' : 'erledigt', $zeile->title . ' ' . $zeile->message];
    }

    public static function status(int $id): string
    {
        return (string) (self::dienst()->find($id)['status'] ?? '');
    }

    /** @return array<string, mixed> Status und Zeiten eines Inhalts */
    public static function zeile(DraftKey $key): array
    {
        return array_intersect_key(Fassung::zeile($key), ['status' => 1, 'title' => 1, 'published_at' => 1, 'updated_at' => 1]);
    }

    /** Alles, was das Veröffentlichen an einem Inhalt ändert: Zeile, Arbeitsfassung, Schlagwörter, Weiterleitungen, Anzahl der Versionen. @return array<string, mixed> */
    public static function stand(DraftKey $key): array
    {
        $versionen = $key->locale !== '' ? self::zahl('SELECT COUNT(*) FROM cms_content_translation_revisions WHERE entity_type = ? AND entity_id = ? AND locale = ?', [$key->type, $key->id, $key->locale])
            // Bei Beiträgen sichert schon die Vorbereitung den veröffentlichten Stand.
            : self::zahl(['post' => 'SELECT 0 * ?', 'page' => 'SELECT COUNT(*) FROM cms_page_revisions WHERE page_id = ?', 'content_entry' => 'SELECT COUNT(*) FROM cms_content_entry_revisions WHERE entry_id = ?'][$key->type], [$key->id]);

        return ['zeile' => Fassung::zeile($key), 'fassung' => Fassung::fassung($key), 'versionen' => $versionen, 'umfeld' => $key->type === 'post' ? [self::zahl('SELECT COUNT(*) FROM cms_post_tag_rel WHERE post_id = ?', [$key->id]), self::zahl('SELECT COUNT(*) FROM cms_redirect_rules')] : []];
    }

    /** Arbeitsfassung eines veröffentlichten Inhalts mit einem neuen Titel. */
    public static function fassung(DraftKey $key, string $titel, string $konto = 'admin', array $felder = []): DraftKey
    {
        $antwort = ContentDraftService::getInstance()->save($key, ['title' => $titel] + $felder, Fassung::als($konto));
        if (!$antwort['success']) {
            throw new RuntimeException((string) $antwort['error']);
        }

        return $key;
    }

    /** Vier Inhalte, von jeder Art einer: Entwurf, Arbeitsfassung, eingereichter Eintrag, unveröffentlichte Sprachfassung. @return list<DraftKey> */
    public static function vier(): array
    {
        return [
            Fassung::inhalt('post', ['status' => 'draft', 'published_at' => null]),
            self::fassung(Fassung::inhalt('page'), 'Neue Seite'),
            Fassung::inhalt('content_entry', ['status' => 'draft', 'published_at' => null]),
            Fassung::inhalt('post/fr', ['status' => TranslationRepository::DRAFT]),
        ];
    }

    /** Ereignisse mitschreiben, die andere Teile des Systems und Plugins erreichen. */
    public static function hoere(): void
    {
        self::$ereignisse = [];
        static $laeuft = false;
        if ($laeuft) {
            return;
        }
        $laeuft = true;
        (new ReflectionProperty(MailService::class, 'instance'))->setValue(null, new StillePost());
        Hooks::addAction('cms_content_status_changed', static function (mixed $typ, mixed $id, mixed $von, mixed $nach): void {
            self::$ereignisse[] = "status:{$typ}:{$id}:{$von}>{$nach}";
        });
        Hooks::addAction('cms_content_draft_published', static function (mixed $typ, mixed $id): void {
            self::$ereignisse[] = "fassung:{$typ}:{$id}";
        });
        Hooks::addAction('cms_after_translation_save', static function (mixed $typ, mixed $id, mixed $sprache): void {
            self::$ereignisse[] = "sprache:{$typ}:{$id}:{$sprache}";
        });
        foreach ([ReleaseRunner::PUBLISHED_ACTION, ReleaseRunner::FAILED_ACTION, ReleaseRunner::REVERTED_ACTION, ReleaseService::SCHEDULED_ACTION] as $hook) {
            Hooks::addAction($hook, static function (mixed $id) use ($hook): void {
                self::$ereignisse[] = "{$hook}:{$id}";
            });
        }
    }

    public static function zahl(string $sql, array $werte = []): int
    {
        return (int) Fassung::db()->get_var($sql, $werte);
    }

    /** @return list<string> */
    public static function verlauf(DraftKey $key): array
    {
        return array_reverse(array_column(ContentWorkflow::instance()->history(Stufen::typ($key), $key->id, 50, $key->locale), 'action'));
    }
}
