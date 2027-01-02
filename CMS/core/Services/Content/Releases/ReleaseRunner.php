<?php
/**
 * Veröffentlicht ein Release-Paket in einer Transaktion und zu einem gemeinsamen Zeitpunkt (4.5.1).
 *
 * Ein Lauf: Sperren aller Inhalte belegen, prüfen, Lauf zählen, vorbereiten, in der Transaktion erneut prüfen und schreiben, nach dem
 * Commit die Folgeaktionen je Eintrag. Bricht der Lauf irgendwo ab, ist alles veröffentlicht oder nichts. Ab dem Commit steht fest,
 * welche Folgeaktionen noch fehlen; `catchUp()` holt sie nach.
 *
 * `runDue()` veröffentlicht im Cron das älteste fällige Paket mit den Rechten des Kontos, das den Termin gesetzt hat. `revert()` nimmt ein
 * veröffentlichtes Paket zurück, ebenfalls ganz oder gar nicht.
 *
 * @package CMSv2\Core\Services\Content\Releases
 */

declare(strict_types=1);

namespace CMS\Services\Content\Releases;

use CMS\AuditLogger;
use CMS\CacheManager;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\PageManager;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\CollaborationData;
use CMS\Services\Content\ContentLock;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\StaleContentException;
use CMS\Services\PostRevisionService;
use CMS\Services\RedirectService;
use CMS\Services\SEOService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type ReleaseItem from ReleaseRepository
 * @phpstan-import-type Report from ReleasePreflight
 */
final class ReleaseRunner
{
    public const PUBLISHED_ACTION = 'cms_release_published';
    public const FAILED_ACTION = 'cms_release_failed';
    public const REVERTED_ACTION = 'cms_release_reverted';

    public const WAIT_SECONDS = 20;
    /** Der Cron wartet nicht lange: Ist ein Inhalt belegt, versucht es der nächste Lauf. */
    private const CRON_WAIT_SECONDS = 2;
    /** So viele fällige Pakete sieht ein Lauf höchstens an, bis er eines veröffentlichen kann. */
    private const DUE_LIMIT = 10;
    /** So viele Läufe ohne Ergebnis, etwa nach einem Abbruch des Prozesses, dann gilt das Paket als fehlgeschlagen. */
    public const MAX_ATTEMPTS = 3;
    /** So oft läuft die Nacharbeit eines Pakets höchstens. */
    public const MAX_ANNOUNCEMENTS = 5;
    /** So oft bereitet ein Lauf neu vor, wenn jemand an der Speichersperre vorbei geschrieben hat. */
    private const ROUNDS = 3;

    private static string $operation = '';

    private readonly ReleaseRepository $releases;
    private readonly ReleasePreflight $preflight;

    public function __construct(private readonly Database $db)
    {
        $this->releases = new ReleaseRepository($db);
        $this->preflight = new ReleasePreflight($db);
    }

    /** Kennung der laufenden Folgeaktion, `release:<Paket>:<Eintrag>`; daran erkennen Empfänger eine Wiederholung. Sonst leer. */
    public static function operation(): string
    {
        return self::$operation;
    }

    /**
     * Paket jetzt veröffentlichen.
     *
     * @param int $userId handelndes Konto; beim Zeitplan das Konto, das den Termin gesetzt hat
     * @param (\Closure(string): bool)|null $can Rechte dieses Kontos; ohne Angabe die des angemeldeten
     * @return array<string, mixed> Antwort mit `success` und `message` oder `error`, `code` und `details`
     */
    public function run(int $releaseId, int $userId, ?\Closure $can = null, int $waitSeconds = self::WAIT_SECONDS): array
    {
        return $this->guarded($releaseId, $waitSeconds, fn (array $items): array => $this->locked($releaseId, $items, $userId, $can), 'failed');
    }

    /**
     * Unter den Sperren aller Inhalte.
     *
     * @param \Closure(list<ReleaseItem>): array<string, mixed> $work
     * @param string $failure Name der Meldung für einen unerwarteten Fehler
     * @return array<string, mixed>
     */
    private function guarded(int $releaseId, int $waitSeconds, \Closure $work, string $failure): array
    {
        try {
            $items = $this->releases->items($releaseId);

            return ContentLock::runMany($this->lockKeys($releaseId, $items), static fn (): array => $work($items), static fn (): array => ReleaseService::failure('busy'), $waitSeconds);
        } catch (\Throwable $e) {
            $this->log('Vorgang an einem Release-Paket abgebrochen.', $releaseId, $e);

            return ReleaseService::failure($failure);
        }
    }

    // ── Zeitplan ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Ältestes fälliges Paket veröffentlichen, höchstens eines je Aufruf. Wird an einem seiner Inhalte gerade gespeichert, kommt das
     * nächste an die Reihe; das belegte zählt keinen Versuch und bleibt geplant.
     *
     * @return int 1, wenn ein Paket veröffentlicht wurde oder fehlgeschlagen ist
     */
    public function runDue(): int
    {
        foreach ($this->releases->due(self::DUE_LIMIT, time()) as $id) {
            $result = $this->guarded($id, self::CRON_WAIT_SECONDS, fn (array $items): array => $this->scheduled($id, $items), 'failed');
            if (!in_array($result['code'] ?? '', ['busy', 'not_due'], true)) {
                return 1;
            }
        }

        return 0;
    }

    /**
     * Fälliges Paket unter den Sperren seiner Inhalte. Gezählt wird zuerst: Auch ein Lauf, der schon bei der Prüfung abbricht, hat einen
     * Versuch verbraucht.
     *
     * @param list<ReleaseItem> $items
     * @return array<string, mixed>
     */
    private function scheduled(int $releaseId, array $items): array
    {
        $release = $this->releases->find($releaseId);
        if (($release['status'] ?? '') !== ReleaseRepository::SCHEDULED || !ReleaseRepository::isDue($release, time())) {
            return ReleaseService::failure('not_due');
        }
        $planner = $release['scheduled_by'];
        if ($release['attempts'] >= self::MAX_ATTEMPTS) {
            return $this->fail($release, $planner, new ReleaseBlocked(ReleaseService::text('too_many_attempts')), $this->releases->titles($items));
        }
        if (!$this->releases->countAttempt($releaseId)) {
            return ReleaseService::failure('not_due');
        }
        // Rolle und Rechte von heute, nicht die vom Tag der Planung.
        $account = $this->db->get_row("SELECT role, status FROM {$this->db->getPrefix()}users WHERE id = ?", [$planner]);
        $role = (string) ($account->role ?? '');
        $refusal = match (true) {
            $account === null, ($account->status ?? '') !== 'active' => 'planner_inactive',
            !ApprovalStages::roleCan($role, ReleaseService::CAPABILITY) => 'planner_no_right',
            default => null,
        };
        if ($refusal !== null) {
            return $this->fail($release, $planner, new ReleaseBlocked(ReleaseService::text($refusal)), $this->releases->titles($items));
        }

        return CustomFieldService::actingAs($role, fn (): array => $this->locked($releaseId, $items, $planner, static fn (string $capability): bool => ApprovalStages::roleCan($role, $capability), true));
    }

    // ── Nachholen ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Pakete, deren Nacharbeit aufgehört hat: einmal Alarm auslösen.
     */
    public function reportGivenUp(): void
    {
        foreach ($this->releases->givenUp(10, self::MAX_ANNOUNCEMENTS) as $id) {
            $release = $this->releases->find($id);
            if ($release !== null && $this->releases->update($id, ['announce_attempts' => self::MAX_ANNOUNCEMENTS + 1, 'updated_at' => $release['updated_at']])) {
                ReleaseAlerts::stepsGivenUp($id, (string) $release['title']);
            }
        }
    }

    /** Aufgegebene Nacharbeit von Hand noch einmal anstoßen. @return array<string, mixed> */
    public function retry(int $releaseId): array
    {
        return $this->guarded($releaseId, self::WAIT_SECONDS, function () use ($releaseId): array {
            // Eins statt null: Das Ereignis des Pakets selbst ist schon gemeldet.
            $this->releases->update($releaseId, ['announce_attempts' => 1], [ReleaseRepository::PUBLISHED, ReleaseRepository::REVERTED]);
            $this->followUp($releaseId);
            if (array_any($this->releases->items($releaseId), static fn (array $item): bool => $item['announced_at'] === '')) {
                return ReleaseService::failure('steps_still_open');
            }
            ReleaseAlerts::resolve($releaseId);

            return ['success' => true, 'message' => ReleaseService::text('steps_done')];
        }, 'steps_still_open');
    }

    /**
     * Folgeaktionen nachholen, die ein Abbruch nach dem Commit offen gelassen hat.
     *
     * @return int bearbeitete Pakete
     */
    public function catchUp(int $limit = 1): int
    {
        $done = 0;
        foreach ($this->releases->unannounced($limit, self::MAX_ANNOUNCEMENTS) as $id) {
            $done += ContentLock::runMany($this->lockKeys($id, $this->releases->items($id)), function () use ($id): int {
                $this->followUp($id);

                return 1;
            }, static fn (): int => 0, 0);
        }

        return $done;
    }

    /**
     * @param list<ReleaseItem> $items
     * @return list<string>
     */
    private function lockKeys(int $releaseId, array $items): array
    {
        return ['release:' . $releaseId, ...array_map(static fn (array $item): string => (new DraftKey(ContentWorkflow::draftEntity($item['type']), $item['content_id'], $item['locale']))->lockKey(), $items)];
    }

    // ── Veröffentlichen ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param list<ReleaseItem> $items
     * @param bool $due Lauf zum Termin: Niemand wartet auf die Antwort, ein Grund gegen das Paket lässt es fehlschlagen
     * @return array<string, mixed>
     */
    private function locked(int $releaseId, array $items, int $userId, ?\Closure $can, bool $due = false): array
    {
        $release = $this->releases->find($releaseId);
        if ($release === null || !in_array($release['status'], ReleaseRepository::OPEN, true)) {
            return ReleaseService::failure(match ($release['status'] ?? '') {
                '' => 'release_missing',
                ReleaseRepository::FAILED => 'is_failed',
                default => 'already_published',
            });
        }
        foreach ($items as $item) {
            // Schließt eine abgebrochene Veröffentlichung dieses Inhalts ab; in der Transaktion wäre es zu spät.
            if (ContentWorkflow::isSupportedType($item['type'])) {
                ContentDraftService::getInstance()->find(new DraftKey(ContentWorkflow::draftEntity($item['type']), $item['content_id'], $item['locale']));
            }
        }
        // Mit dem Termin liest den Grund auch, wer alles sieht; er steht am Paket und im Alarm.
        $titles = $this->releases->titles($items, $due ? null : RightsActor::forUser($userId, $can));
        $report = $this->preflight->check($release, $items, $userId, $can, due: $due);
        if (!$report['ok']) {
            // Wer auf den Knopf gedrückt hat, sieht die Gründe; Entwurf oder Termin bleiben.
            return $due ? $this->fail($release, $userId, new ReleaseBlocked(ReleaseService::text('blocked'), $report), $titles) : $this->refused($report, $titles);
        }
        if (!$due && $release['attempts'] >= self::MAX_ATTEMPTS) {
            return $this->fail($release, $userId, new ReleaseBlocked(ReleaseService::text('too_many_attempts')), $titles);
        }
        if (!$due && !$this->releases->countAttempt($releaseId)) {
            return ReleaseService::failure('already_published');
        }

        $started = microtime(true);
        try {
            $this->writeAll($release, $items, $userId, $can, $due);
        } catch (ReleaseReplanned) {
            return ReleaseService::failure('not_due');
        } catch (StaleContentException $e) {
            $this->log('Release-Paket nicht veröffentlicht, ein Inhalt ändert sich laufend.', $releaseId, $e);

            return ReleaseService::failure('busy');
        } catch (\Throwable $e) {
            // Geht die Verbindung beim Commit verloren, kann er trotzdem gelungen sein.
            if (!$this->hasStatus($releaseId, ReleaseRepository::PUBLISHED)) {
                if ($due && !$e instanceof \DomainException && $release['attempts'] < self::MAX_ATTEMPTS) {
                    // Ein technischer Fehler kann beim nächsten Lauf vorbei sein. Gegen einen fachlichen Grund hilft Warten nicht.
                    $this->log('Geplantes Release-Paket nicht veröffentlicht, der nächste Lauf versucht es erneut.', $releaseId, $e);

                    return ReleaseService::failure('failed');
                }

                return $this->fail($release, $userId, $e, $titles);
            }
        }
        $this->audit('content.release_published', $due ? 'Release-Paket zum Termin veröffentlicht' : 'Release-Paket veröffentlicht', $releaseId, $userId, ['items' => count($items), 'ms' => (int) ((microtime(true) - $started) * 1000)]);
        $this->followUp($releaseId);

        return ['success' => true, 'code' => 'published', 'message' => count($items) === 1 ? ReleaseService::text('published_one') : ReleaseService::text('published_many', count($items))];
    }

    /**
     * Ein Objekt je Eintrag, samt den Diensten, die beim Schreiben gebraucht werden.
     *
     * @param list<ReleaseItem> $items
     * @return array<int, ReleasableContent>
     */
    private function contents(array $items): array
    {
        // Ihre Konstruktoren können Tabellen ergänzen. In der Transaktion beendete eine solche Anweisung sie vorzeitig.
        PostRevisionService::getInstance();
        PageManager::instance();
        RedirectService::getInstance();
        SEOService::getInstance();
        $contents = [];
        foreach ($items as $item) {
            $contents[$item['id']] = AbstractReleasable::of($this->db, $item['type'], $item['content_id'], $item['locale']);
        }

        return $contents;
    }

    /** @param array<string, mixed> $release @param list<ReleaseItem> $items */
    private function writeAll(array $release, array $items, int $userId, ?\Closure $can, bool $due): void
    {
        $contents = $this->contents($items);
        for ($round = 1; ; $round++) {
            foreach ($items as $item) {
                $error = $contents[$item['id']]->prepare($item['action'], $userId);
                if ($error !== null) {
                    throw new ReleaseBlocked($error);
                }
            }
            try {
                ContentDraftService::getInstance()->reading(fn () => Transaction::run($this->db, fn () => $this->write($release, $items, $contents, $userId, $can, $due)));

                return;
            } catch (StaleContentException $e) {
                // Jemand hat an der Speichersperre vorbei geschrieben: neu lesen und abgleichen.
                if ($round >= self::ROUNDS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * In der Transaktion. Zuerst alle Zeilen sperren, dann lesen: So sieht die Prüfung den letzten Stand.
     *
     * @param array<string, mixed> $checked Zeile des Pakets, wie der Lauf sie geprüft hat
     * @param list<ReleaseItem> $items
     * @param array<int, ReleasableContent> $contents
     */
    private function write(array $checked, array $items, array $contents, int $userId, ?\Closure $can, bool $due): void
    {
        $releaseId = $checked['id'];
        $release = $this->releases->find($releaseId, true);
        if (!in_array($release['status'] ?? '', ReleaseRepository::OPEN, true)) {
            throw new ReleaseBlocked(ReleaseService::text('already_published'));
        }
        // Inzwischen hat jemand den Termin verschoben oder aufgehoben: Dann gilt das.
        if (array_any(['status', 'scheduled_at', 'scheduled_by'], static fn (string $column): bool => $release[$column] !== $checked[$column])) {
            throw new ReleaseReplanned();
        }
        foreach ($contents as $content) {
            $content->lockRow();
        }
        if (array_column($this->releases->items($releaseId), 'id') !== array_column($items, 'id')) {
            throw new ReleaseBlocked(ReleaseService::text('items_changed'));
        }
        $report = $this->preflight->check($release, $items, $userId, $can, again: true, due: $due);
        if (!$report['ok']) {
            throw new ReleaseBlocked(ReleaseService::text('blocked'), $report);
        }
        $moment = date('Y-m-d H:i:s');
        $counts = [ReleaseRepository::PUBLISH => 0, ReleaseRepository::UNPUBLISH => 0];
        foreach ($items as $item) {
            $before = $contents[$item['id']]->write($item['action'], $userId, $moment);
            $this->releases->written($item['id'], $before, $contents[$item['id']]->version());
            $this->assertTransaction();
            $counts[$item['action']]++;
        }
        $this->releases->update($releaseId, [
            'status' => ReleaseRepository::PUBLISHED, 'published_at' => $moment, 'published_by' => $userId > 0 ? $userId : null, 'announce_attempts' => 0,
            'last_error' => '', 'result_json' => (string) json_encode(['published' => $counts[ReleaseRepository::PUBLISH], 'unpublished' => $counts[ReleaseRepository::UNPUBLISH]]),
        ]);
        $this->assertTransaction();
    }

    /**
     * Nach einem Deadlock ist die ganze Transaktion weg. Ginge der Fehler unterwegs verloren, schriebe alles Weitere einzeln. Gemeldet wird
     * es deshalb als Deadlock: `Transaction` beginnt dann von vorn.
     */
    private function assertTransaction(): void
    {
        if (!$this->db->getPdo()->inTransaction()) {
            $error = new \PDOException('Die Transaktion des Pakets wurde vorzeitig beendet.');
            $error->errorInfo = ['40001', 1213, 'transaction lost'];
            throw $error;
        }
    }

    // ── Rücknahme ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Veröffentlichtes Paket zurücknehmen: Jeder Inhalt steht danach öffentlich wie vor dem Paket, der zurückgenommene Text wird zur
     * Arbeitsfassung oder bleibt im Entwurf. Geht das bei einem Inhalt nicht, ändert sich keiner.
     *
     * @param (\Closure(string): bool)|null $can Rechte des handelnden Kontos; ohne Angabe die des angemeldeten
     * @return array<string, mixed> Antwort mit `success` und `message` oder `error`, `code` und `details`
     */
    public function revert(int $releaseId, int $userId, ?\Closure $can = null, int $waitSeconds = self::WAIT_SECONDS): array
    {
        return $this->guarded($releaseId, $waitSeconds, fn (array $items): array => $this->revertLocked($releaseId, $items, $userId, $can), 'revert_failed');
    }

    /** Was gegen die Rücknahme spricht. Schreibt nichts. @param array<string, mixed> $release @return Report */
    public function revertReport(array $release, int $userId, ?\Closure $can = null): array
    {
        return $this->preflight->revert($release, $this->releases->items($release['id']), $userId, $can);
    }

    /** Lässt sich das Paket noch zurücknehmen? Nach 30 Tagen löscht die Aufbewahrung den früheren Stand. @param array<string, mixed> $release */
    public static function isRevertible(array $release): bool
    {
        $published = strtotime((string) ($release['published_at'] ?? ''));

        return ($release['status'] ?? '') === ReleaseRepository::PUBLISHED && $published !== false && $published >= strtotime('-' . CollaborationData::UNDO_DAYS . ' days');
    }

    /**
     * @param list<ReleaseItem> $items
     * @return array<string, mixed>
     */
    private function revertLocked(int $releaseId, array $items, int $userId, ?\Closure $can): array
    {
        // Steht die Nacharbeit des Veröffentlichens noch aus, gehört sie vor die Rücknahme.
        $this->followUp($releaseId);
        $release = $this->releases->find($releaseId);
        $refusal = $this->revertRefusal($release);
        if ($refusal !== null) {
            return ReleaseService::failure($refusal);
        }
        $report = $this->preflight->revert($release, $items, $userId, $can);
        if (!$report['ok']) {
            return ['error' => ReleaseService::text('revert_blocked')] + $this->refused($report, $this->releases->titles($items, RightsActor::forUser($userId, $can)));
        }
        try {
            $contents = $this->contents($items);
            foreach ($items as $item) {
                $error = $contents[$item['id']]->prepareRevert($item, $userId);
                if ($error !== null) {
                    throw new ReleaseBlocked($error);
                }
            }
            ContentDraftService::getInstance()->reading(fn () => Transaction::run($this->db, fn () => $this->writeRevert($releaseId, $items, $contents, $userId, $can)));
        } catch (\Throwable $e) {
            // Wie beim Veröffentlichen: Die Antwort auf den Commit kann verloren gehen.
            if (!$this->hasStatus($releaseId, ReleaseRepository::REVERTED)) {
                $this->log('Release-Paket nicht zurückgenommen, nichts wurde geändert.', $releaseId, $e);

                return match (true) {
                    $e instanceof StaleContentException => ReleaseService::failure('busy'),
                    $e instanceof \DomainException => ['details' => [$e->getMessage()]] + ReleaseService::failure('revert_blocked'),
                    default => ReleaseService::failure('revert_failed'),
                };
            }
        }
        $this->audit('content.release_reverted', 'Release-Paket zurückgenommen', $releaseId, $userId, ['items' => count($items)]);
        $this->followUp($releaseId);

        return ['success' => true, 'code' => 'reverted', 'message' => ReleaseService::text('reverted')];
    }

    /** @param array<string, mixed>|null $release @return string|null Name der Meldung */
    private function revertRefusal(?array $release): ?string
    {
        return match (true) {
            $release === null => 'release_missing',
            $release['status'] !== ReleaseRepository::PUBLISHED => 'revert_not_published',
            !self::isRevertible($release) => 'revert_expired',
            default => null,
        };
    }

    /**
     * In der Transaktion, mit denselben Regeln wie `write()`.
     *
     * @param list<ReleaseItem> $items
     * @param array<int, ReleasableContent> $contents
     */
    private function writeRevert(int $releaseId, array $items, array $contents, int $userId, ?\Closure $can): void
    {
        $release = $this->releases->find($releaseId, true);
        $refusal = $this->revertRefusal($release);
        if ($refusal !== null) {
            throw new ReleaseBlocked(ReleaseService::text($refusal));
        }
        foreach ($contents as $content) {
            $content->lockRow();
        }
        $report = $this->preflight->revert($release, $items, $userId, $can, true);
        if (!$report['ok']) {
            throw new ReleaseBlocked(implode(' ', ReleasePreflight::sentences($report, $this->releases->titles($items, RightsActor::forUser($userId, $can)))));
        }
        $moment = date('Y-m-d H:i:s');
        foreach ($items as $item) {
            $this->releases->written($item['id'], $contents[$item['id']]->revert($item, $userId, $moment), $item['after_version']);
            $this->assertTransaction();
        }
        $this->releases->update($releaseId, ['status' => ReleaseRepository::REVERTED, 'reverted_at' => $moment, 'reverted_by' => $userId > 0 ? $userId : null, 'announce_attempts' => 0]);
        $this->assertTransaction();
    }

    // ── Nacharbeit ──────────────────────────────────────────────────────────────────────────────────────────────

    /** Unter den Sperren aller Inhalte. Jeder Eintrag bekommt seinen Vermerk, sobald seine Folgeaktionen fertig sind. */
    private function followUp(int $releaseId): void
    {
        $open = array_filter($this->releases->items($releaseId), static fn (array $item): bool => $item['announced_at'] === '');
        $release = $this->releases->find($releaseId);
        if ($open === [] || $release === null || !$this->releases->countAnnouncement($releaseId, self::MAX_ANNOUNCEMENTS)) {
            return;
        }
        $this->clearCache();
        $reverted = $release['status'] === ReleaseRepository::REVERTED;
        $userId = $release[$reverted ? 'reverted_by' : 'published_by'];
        if ($release['announce_attempts'] === 0) {
            $this->emit($reverted ? self::REVERTED_ACTION : self::PUBLISHED_ACTION, $releaseId, ['user_id' => $userId] + ($reverted ? ['reverted_at' => (string) $release['reverted_at']] : ['published_at' => (string) $release['published_at']]) + ['items' => count($open)]);
        }
        foreach ($open as $item) {
            self::$operation = 'release:' . $releaseId . ':' . $item['id'];
            try {
                $content = ContentWorkflow::isSupportedType($item['type']) ? AbstractReleasable::of($this->db, $item['type'], $item['content_id'], $item['locale']) : null;
                // Inzwischen gelöscht: Dann gibt es nichts mehr bekanntzugeben. Hooks von Plugins bekommen keine Ausnahme von der Freigabe.
                if ($content?->row() !== null) {
                    PublishGate::instance()->enforced(static fn () => $reverted ? $content->announceRevert($item['before'], $userId) : $content->announce($item['action'], $item['before'], $userId));
                }
                $this->releases->announced($item['id']);
                if ($reverted) {
                    $this->releases->forgetBefore($item['id']);
                }
            } catch (\Throwable $e) {
                $this->log('Folgeaktion eines Release-Pakets fehlgeschlagen, sie wird später wiederholt.', $releaseId, $e, ['item' => $item['id']]);
            } finally {
                self::$operation = '';
            }
        }
        $this->clearCache();
    }

    private function clearCache(): void
    {
        try {
            if ((string) get_option('perf_auto_clear_content_cache', '1') !== '0') {
                CacheManager::instance()->clear();
            }
        } catch (\Throwable $e) {
            $this->log('Cache konnte nach einem Release-Paket nicht geleert werden.', 0, $e);
        }
    }

    // ── Fehler ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $report @param array<int, string> $titles @return array<string, mixed> */
    private function refused(array $report, array $titles): array
    {
        return ['success' => false, 'code' => 'blocked', 'error' => ReleaseService::text('blocked'), 'details' => ReleasePreflight::sentences($report, $titles), 'report' => $report];
    }

    private function hasStatus(int $releaseId, string $status): bool
    {
        try {
            return ($this->releases->find($releaseId)['status'] ?? '') === $status;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Paket als fehlgeschlagen vermerken und seine Inhalte freigeben. Gelingt auch das nicht, etwa ohne Verbindung, bleibt der Lauf
     * gezählt und der Zustand, wie er war; der nächste Versuch beginnt von vorn.
     *
     * @param array<string, mixed> $release
     * @param array<int, string> $titles
     * @return array<string, mixed>
     */
    private function fail(array $release, int $userId, \Throwable $e, array $titles): array
    {
        $releaseId = $release['id'];
        $report = $e instanceof ReleaseBlocked ? $e->report : null;
        $planned = $release['status'] === ReleaseRepository::SCHEDULED;
        $details = $report !== null ? ReleasePreflight::sentences($report, $titles) : [$e instanceof \DomainException ? $e->getMessage() : ReleaseService::text('failed_internal')];
        $this->log('Release-Paket fehlgeschlagen, nichts wurde veröffentlicht.', $releaseId, $e);
        $failed = false;
        try {
            $failed = Transaction::run($this->db, function () use ($releaseId, $report, $details): bool {
                $failed = $this->releases->update($releaseId, [
                    'status' => ReleaseRepository::FAILED, 'last_error' => mb_substr(implode(' ', $details), 0, 500),
                    'result_json' => (string) json_encode(['blocked' => $report !== null ? ReleasePreflight::codes($report) : []], JSON_FORCE_OBJECT),
                ], ReleaseRepository::OPEN);
                if ($failed) {
                    $this->releases->releaseKeys($releaseId);
                }

                return $failed;
            });
        } catch (\Throwable $second) {
            $this->log('Der Fehler eines Release-Pakets konnte nicht vermerkt werden.', $releaseId, $second);
        }
        if ($failed) {
            $this->audit('content.release_failed', 'Release-Paket fehlgeschlagen', $releaseId, $userId, [], 'warning');
            $this->emit(self::FAILED_ACTION, $releaseId, ['user_id' => $userId, 'reasons' => $details, 'scheduled_at' => $planned ? (string) $release['scheduled_at'] : '']);
            if ($planned) {
                // Wer selbst veröffentlicht, sieht die Meldung auf der Seite. Zum Termin sieht niemand zu.
                ReleaseAlerts::failed($releaseId, (string) $release['title']);
            }
        }

        return ['success' => false, 'code' => 'failed', 'error' => ReleaseService::text('blocked'), 'details' => $details, 'failed' => $failed];
    }

    /** @param array<string, mixed> $info */
    private function emit(string $hook, int $releaseId, array $info): void
    {
        Hooks::doActionIsolated($hook, fn (\Throwable $e) => $this->log('Ein Plugin konnte ein Ereignis der Release-Pakete nicht verarbeiten.', $releaseId, $e), $releaseId, $info);
    }

    /** @param array<string, mixed> $context */
    private function audit(string $action, string $description, int $releaseId, int $userId, array $context = [], string $severity = 'info'): void
    {
        try {
            AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, $action, $description . '.', 'content_releases', $releaseId, ['user_id' => $userId] + $context, $severity);
        } catch (\Throwable) {
        }
    }

    /** @param array<string, mixed> $context */
    private function log(string $message, int $releaseId, \Throwable $e, array $context = []): void
    {
        Logger::instance()->withChannel('content.releases')->warning($message, ['release' => $releaseId, 'exception' => $e->getMessage()] + $context);
    }
}
