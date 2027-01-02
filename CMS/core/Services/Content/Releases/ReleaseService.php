<?php
/**
 * Release-Pakete (V50-09, 4.5.1): mehrere Inhalte zusammen veröffentlichen oder zurückziehen.
 *
 * Dieser Dienst verwaltet die Pakete. Was gegen eine Veröffentlichung spricht, sagt ReleasePreflight; geschrieben wird in ReleaseRunner.
 * Solange ein Inhalt zu einem offenen Paket gehört, verweisen alle einzelnen Wege zum Veröffentlichen auf das Paket (`refusal()`).
 * Auf Websites ohne Pakete kostet diese Frage keine Abfrage.
 *
 * @package CMSv2\Core\Services\Content\Releases
 */

declare(strict_types=1);

namespace CMS\Services\Content\Releases;

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Approval\ContentReviews;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class ReleaseService
{
    public const ROUTE = '/admin/content-releases';
    public const CAPABILITY = 'content.releases';
    public const MAX_ITEMS = 100;
    public const TITLE_MAX = 160;
    public const DESCRIPTION_MAX = 2000;
    public const SCHEDULED_ACTION = 'cms_release_scheduled';
    /** Steht auf 1, seit es ein Paket gab. Davor fragt niemand die Tabellen ab. */
    public const USED_OPTION = 'content_releases_used';

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly ReleaseRepository $releases;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->releases = new ReleaseRepository($this->db);
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public static function canManage(): bool
    {
        return Auth::instance()->hasCapability(self::CAPABILITY) && DelegatedAdminAccess::canAccess('content-releases', self::CAPABILITY);
    }

    /** Bieten Listen und Editoren die Aufnahme an? Erst ab dem ersten Paket; angelegt wird es auf der Seite der Pakete. */
    public static function isOffered(): bool
    {
        return self::isUsed() && self::canManage();
    }

    /** Gab es auf dieser Website schon ein Paket? */
    public static function isUsed(): bool
    {
        return function_exists('get_option') && (string) get_option(self::USED_OPTION, '') === '1';
    }

    // ── Sperre für einzelnes Veröffentlichen ────────────────────────────────────────────────────────────────────

    /**
     * Offenes Paket, zu dem der Inhalt gehört.
     *
     * @param string $type Typ aus ContentWorkflow
     * @return array{id: int, title: string, status: string}|null
     */
    public function holding(string $type, int $id, string $locale = ''): ?array
    {
        return $this->holdingMany($type, [$id], $locale)[$id] ?? null;
    }

    /**
     * Wie `holding()` für mehrere Inhalte, in einer Abfrage.
     *
     * @param list<int> $ids
     * @return array<int, array{id: int, title: string, status: string}>
     */
    public function holdingMany(string $type, array $ids, string $locale = ''): array
    {
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));

        return $type === '' || $ids === [] || !self::isUsed() ? [] : $this->releases->openFor($type, $ids, $locale);
    }

    /** Grund, aus dem sich der Inhalt nicht einzeln veröffentlichen lässt; null ohne offenes Paket. */
    public function refusal(string $type, int $id, string $locale = ''): ?string
    {
        $release = $this->holding($type, $id, $locale);

        return $release !== null ? self::text('held', $release['title']) : null;
    }

    /**
     * Wie `refusal()` für einen Speichervorgang: Gefragt wird nur, wenn er den Inhalt veröffentlicht oder einen Termin ändert.
     *
     * @param string $from bisheriger Status
     * @param string|null $publishedFrom bisheriges Datum
     * @param string $to gewünschter Status
     * @param string|null $publishedTo gewünschtes Datum
     */
    public function saveRefusal(string $type, int $id, string $from, ?string $publishedFrom, string $to, ?string $publishedTo): ?string
    {
        if ($id <= 0 || !ContentStatus::isPublishing($to) || !self::isUsed()) {
            return null;
        }
        if (ContentStatus::isPublishing($from)) {
            $before = strtotime((string) $publishedFrom);
            if ($before === false || $before <= time() || $before === strtotime((string) $publishedTo)) {
                return null;
            }
        }

        return $this->refusal($type, $id);
    }

    /** Zusatz einer Sammelaktion, die Inhalte aus offenen Paketen ausgelassen hat. */
    public static function heldNote(int $count): string
    {
        return $count === 1 ? self::text('held_one') : self::text('held_many', $count);
    }

    // ── Pakete ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $id > 0 ? $this->releases->find($id) : null;
    }

    /** @return list<array<string, mixed>> Einträge mit Titel, Bezeichnung und Verweis auf den Editor; was das angemeldete Konto nach seinen Bereichsregeln nicht ansehen darf, fehlt (4.6.1), siehe `hidesItems()` */
    public function items(int $releaseId): array
    {
        $items = $this->releases->items($releaseId);
        $viewer = self::viewer();
        $titles = $this->releases->titles($items, $viewer);

        return array_map(static fn (array $item): array => $item + [
            'title' => $titles[$item['id']] ?? '',
            'label' => self::label($item['type'], $item['locale']),
            'edit_url' => self::editUrl($item['type'], $item['content_id'], $item['locale']),
        ], $viewer === null ? $items : array_values(array_filter($items, static fn (array $item): bool => isset($titles[$item['id']]))));
    }

    /** Das angemeldete Konto, wenn es nicht alle Inhalte sehen darf: mit Bereichsregeln oder `content.editors`. Ohne Konto handelt das CMS selbst. */
    private static function viewer(): ?RightsActor
    {
        $actor = RightsActor::current();

        return $actor->userId > 0 && (ContentRights::restrictsAny($actor) || DelegatedAdminAccess::isEditor()) ? $actor : null;
    }

    /**
     * Enthält das Paket Inhalte, die das angemeldete Konto nicht ansehen darf? Gelöschte zählen mit, sonst verriete die Antwort den
     * Unterschied. Ändern und veröffentlichen kann das Paket dann nur, wer alle sieht (4.6.1).
     */
    public function hidesItems(int $releaseId): bool
    {
        $viewer = self::viewer();
        $items = $viewer !== null ? $this->releases->items($releaseId) : [];

        return $items !== [] && count($this->releases->titles($items, $viewer)) < count($items);
    }

    /** @return array{success: false, code: string, error: string}|null */
    private function areaRefusal(int $releaseId): ?array
    {
        return $this->hidesItems($releaseId) ? self::failure('area_refused') : null;
    }

    /** Grund eines fehlgeschlagenen Pakets. Er kann Titel nennen, deshalb fehlt er Konten mit Bereichsregeln (4.6.1). @param array<string, mixed> $release */
    public static function lastError(array $release): string
    {
        return (string) ($release['last_error'] ?? '') === '' || ContentRights::restrictsAny(RightsActor::current()) ? '' : (string) $release['last_error'];
    }

    /**
     * Ausgewählte Inhalte mit Titel, für die Wahl des Pakets. Titel fremder Inhalte bleiben weg.
     *
     * @param list<array{type: string, id: int, locale: string}> $contents aus `parse()`
     * @return list<array{label: string, title: string, error: string}>
     */
    public function describe(array $contents, int $userId = 0): array
    {
        $described = [];
        foreach (array_slice($contents, 0, self::MAX_ITEMS) as $content) {
            $error = $this->addRefusal($content, $userId, null);
            $title = $error === null ? $this->releases->titles([['id' => 0, 'type' => $content['type'], 'content_id' => $content['id'], 'locale' => $content['locale']]])[0] ?? '' : '';
            $held = $error === null ? $this->holding($content['type'], $content['id'], $content['locale']) : null;
            $error ??= $held !== null ? self::text('hint_held', $held['title']) : null;
            $described[] = ['label' => self::label($content['type'], $content['locale']), 'title' => $title !== '' ? $title : '#' . $content['id'], 'error' => $error ?? ''];
        }

        return $described;
    }

    /**
     * Seite der Übersicht. `items` zählt nur Inhalte, die das angemeldete Konto ansehen darf; `hidden` sagt, ob es weitere gibt (4.6.1).
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function page(string $status, int $page): array
    {
        $result = $this->releases->page(in_array($status, ReleaseRepository::STATUSES, true) ? $status : '', $page);
        $viewer = self::viewer();
        if ($viewer === null) {
            return $result;
        }
        $items = $this->releases->itemsOf(array_column($result['items'], 'id'));
        $titles = $this->releases->titles($items, $viewer);
        $visible = array_count_values(array_column(array_filter($items, static fn (array $item): bool => isset($titles[$item['id']])), 'release_id'));
        $result['items'] = array_map(static fn (array $release): array => ['items' => $visible[$release['id']] ?? 0, 'hidden' => $release['items'] > ($visible[$release['id']] ?? 0)] + $release, $result['items']);

        return $result;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        return $this->releases->counts();
    }

    /** @return array<int, string> Pakete im Zustand „Entwurf“ */
    public function openDrafts(): array
    {
        return self::isUsed() ? $this->releases->drafts() : [];
    }

    /** @return array{success: bool, id?: int, message?: string, error?: string} */
    public function create(string $title, string $description, int $userId): array
    {
        [$title, $description] = self::clean($title, $description);
        if ($title === '') {
            return self::failure('title_missing');
        }
        if (!self::isUsed()) {
            update_option(self::USED_OPTION, '1');
        }
        $id = $this->releases->create($title, $description, $userId);
        $this->audit('content.release_created', 'Release-Paket angelegt', $id, $userId);

        return ['success' => true, 'id' => $id, 'message' => self::text('created')];
    }

    /** @return array{success: bool, message?: string, error?: string} */
    public function rename(int $id, string $title, string $description): array
    {
        [$title, $description] = self::clean($title, $description);
        if ($title === '') {
            return self::failure('title_missing');
        }
        if ($this->find($id) === null) {
            return self::failure('release_missing');
        }
        $refused = $this->areaRefusal($id);
        if ($refused !== null) {
            return $refused;
        }
        $this->releases->update($id, ['title' => $title, 'description' => $description !== '' ? $description : null]);

        return ['success' => true, 'message' => self::text('saved')];
    }

    /**
     * Paket löschen; die Inhalte bleiben, wie sie sind. Veröffentlichte Pakete bleiben als Nachweis und für die Rücknahme stehen.
     *
     * @return array{success: bool, message?: string, error?: string}
     */
    public function delete(int $id, int $userId): array
    {
        $refused = $this->areaRefusal($id);
        if ($refused !== null) {
            return $refused;
        }
        $deleted = Transaction::run($this->db, function () use ($id): bool {
            $release = $this->releases->find($id, true);
            if ($release === null || in_array($release['status'], [ReleaseRepository::PUBLISHED, ReleaseRepository::REVERTED], true)) {
                return false;
            }
            $this->releases->delete($id);

            return true;
        });
        if (!$deleted) {
            return self::failure($this->find($id) === null ? 'release_missing' : 'delete_published');
        }
        ReleaseAlerts::resolve($id);
        $this->audit('content.release_deleted', 'Release-Paket gelöscht', $id, $userId);

        return ['success' => true, 'message' => self::text('deleted')];
    }

    /**
     * Fehlgeschlagenes Paket wieder zum Entwurf machen.
     *
     * @return array{success: bool, message?: string, error?: string}
     */
    public function reopen(int $id, int $userId): array
    {
        $refused = $this->areaRefusal($id);
        if ($refused !== null) {
            return $refused;
        }
        try {
            $reopened = Transaction::run($this->db, function () use ($id): bool {
                if (($this->releases->find($id, true)['status'] ?? '') !== ReleaseRepository::FAILED) {
                    return false;
                }
                $this->releases->claimKeys($id);
                $this->releases->unplan($id);

                return $this->releases->update($id, ['status' => ReleaseRepository::DRAFT, 'attempts' => 0, 'scheduled_at' => null, 'scheduled_by' => null], [ReleaseRepository::FAILED]);
            });
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            foreach ($this->items($id) as $item) {
                $other = $this->holding($item['type'], $item['content_id'], $item['locale']);
                if ($other !== null) {
                    // Außerhalb des eigenen Bereichs steht hier kein Titel (4.6.1).
                    return self::failure('reopen_taken', (string) $item['title'] !== '' ? $item['title'] : '#' . $item['content_id'], $other['title']);
                }
            }

            return self::failure('busy');
        }
        if (!$reopened) {
            return self::failure('not_failed');
        }
        ReleaseAlerts::resolve($id);
        $this->audit('content.release_reopened', 'Release-Paket wieder geöffnet', $id, $userId);

        return ['success' => true, 'message' => self::text('reopened')];
    }

    // ── Einträge ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Inhalte aufnehmen. Was schon in diesem oder einem anderen offenen Paket steht, bleibt dort und steht in der Meldung.
     *
     * @param list<array{type: string, id: int, locale: string}> $contents aus `parse()`
     * @param (\Closure(string): bool)|null $can Rechte des handelnden Kontos; ohne Angabe die des angemeldeten
     * @return array{success: bool, type?: string, message?: string, error?: string, added?: int, details?: list<string>}
     */
    public function add(int $releaseId, array $contents, string $action, int $userId, ?\Closure $can = null): array
    {
        if ($contents === []) {
            return self::failure('nothing_selected');
        }
        $action = $action === ReleaseRepository::UNPUBLISH ? $action : ReleaseRepository::PUBLISH;
        $notes = $allowed = [];
        foreach ($contents as $content) {
            $error = $this->addRefusal($content, $userId, $can);
            $error === null ? $allowed[] = $content : $notes[] = $error;
        }
        $added = Transaction::run($this->db, function () use ($releaseId, $allowed, $action, &$notes): int|string {
            $before = $notes;
            $status = $this->releases->find($releaseId, true)['status'] ?? null;
            if ($status !== ReleaseRepository::DRAFT) {
                return $status === null ? 'release_missing' : 'not_editable';
            }
            $count = $this->releases->count($releaseId);
            if ($count + count($allowed) > self::MAX_ITEMS) {
                return 'too_many';
            }
            $added = 0;
            foreach ($allowed as $content) {
                if ($this->releases->add($releaseId, $content['type'], $content['id'], $content['locale'], $action, $count + $added)) {
                    $added++;
                } else {
                    $before[] = $content;
                }
            }
            if ($added > 0) {
                $this->releases->update($releaseId, []);
            }
            $notes = $before;

            return $added;
        });
        if (is_string($added)) {
            return self::failure($added, self::MAX_ITEMS);
        }
        $notes = array_map(fn (string|array $note): string => is_string($note) ? $note : $this->takenNote($note), $notes);
        if ($added === 0) {
            return ['success' => false, 'error' => self::text('added_none'), 'details' => $notes];
        }

        return ['success' => true, 'added' => $added, 'message' => $added === 1 ? self::text('added_one') : self::text('added_many', $added)]
            + ($notes !== [] ? ['type' => 'warning', 'details' => $notes] : []);
    }

    /** @param array{type: string, id: int, locale: string} $content */
    private function takenNote(array $content): string
    {
        $name = self::label($content['type'], $content['locale']) . ' ' . $content['id'];
        $release = $this->holding($content['type'], $content['id'], $content['locale']);

        return $release !== null ? self::text('taken', $name, $release['title']) : self::text('busy');
    }

    /**
     * Grund, aus dem dieses Konto den Inhalt nicht aufnehmen kann. Ob er sich veröffentlichen lässt, sagt erst die Prüfung des Pakets.
     *
     * @param array{type: string, id: int, locale: string} $content
     */
    private function addRefusal(array $content, int $userId, ?\Closure $can): ?string
    {
        $name = self::label($content['type'], $content['locale']) . ' ' . $content['id'];
        $entity = ContentWorkflow::isSupportedType($content['type']) ? ContentWorkflow::draftEntity($content['type']) : '';
        if ($entity === '' || ($content['locale'] !== '' && ($content['locale'] === 'en' || !TranslationRepository::storesLocale($entity, $content['locale'])))) {
            return self::text('not_supported', $name);
        }
        $item = AbstractReleasable::of($this->db, $content['type'], $content['id'], $content['locale']);
        $row = $item->row();
        if ($row === null) {
            return self::text('missing_named', $name);
        }

        if ($item->canEdit($row, $userId, $can)) {
            return null;
        }

        // Ob es einen Inhalt außerhalb des eigenen Bereichs gibt, sagt die Meldung nicht.
        return self::text(FieldGuard::restrictedActor($userId, $content['type']) === null ? 'no_edit_right' : 'missing_named', $name);
    }

    /** @param list<int> $itemIds Einträge; was das angemeldete Konto nicht ansehen darf, bleibt im Paket @return array{success: bool, message?: string, error?: string} */
    public function remove(int $releaseId, array $itemIds): array
    {
        $itemIds = self::viewer() === null ? $itemIds : array_values(array_intersect($itemIds, array_column($this->items($releaseId), 'id')));
        $removed = Transaction::run($this->db, function () use ($releaseId, $itemIds): int|string {
            $status = $this->releases->find($releaseId, true)['status'] ?? null;
            if ($status !== ReleaseRepository::DRAFT) {
                return $status === null ? 'release_missing' : 'not_editable';
            }
            $removed = $this->releases->remove($releaseId, $itemIds);
            if ($removed > 0) {
                $this->releases->update($releaseId, []);
            }

            return $removed;
        });
        if (is_string($removed)) {
            return self::failure($removed);
        }

        return $removed > 0 ? ['success' => true, 'message' => $removed === 1 ? self::text('removed_one') : self::text('removed_many', $removed)] : self::failure('nothing_selected');
    }

    /**
     * Inhalte aus einer Adresse oder einem Formular, `typ:nummer[:sprache]`, mit Komma getrennt.
     *
     * @return list<array{type: string, id: int, locale: string}>
     */
    public static function parse(string $value): array
    {
        preg_match_all('/(?<=^|,)([a-z][a-z0-9_-]{0,39}):([1-9][0-9]{0,9})(?::([a-z]{2,3}(?:-[a-z0-9]{2,6})?))?(?=,|$)/iD', substr($value, 0, 8000), $found, PREG_SET_ORDER);
        $contents = [];
        foreach ($found as $match) {
            $contents[strtolower($match[0])] = ['type' => $match[1], 'id' => (int) $match[2], 'locale' => $match[3] ?? ''];
        }

        return array_values($contents);
    }

    /**
     * Antwort einer Sammelaktion „In ein Release-Paket aufnehmen“: weiter zur Wahl des Pakets.
     *
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    public static function choose(string $type, array $ids): array
    {
        if (!self::canManage()) {
            return self::failure('no_manage');
        }
        $url = self::addUrl($type, array_slice($ids, 0, self::MAX_ITEMS));
        $message = count($ids) > self::MAX_ITEMS ? self::text('choose_limited', self::MAX_ITEMS) : self::text('choose');

        return ['success' => true, 'type' => 'info', 'message' => $message, 'redirect_path' => $url, '__redirect' => $url];
    }

    /** Adresse der Seite, auf der man die Inhalte in ein Paket aufnimmt. @param list<int> $ids */
    public static function addUrl(string $type, array $ids, string $locale = ''): string
    {
        return self::ROUTE . '?add=' . implode(',', array_map(static fn (int $id): string => $type . ':' . $id . ($locale !== '' ? ':' . $locale : ''), $ids));
    }

    // ── Veröffentlichen ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Prüfung für die Ansicht, mit den Rechten des Kontos.
     *
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed> wie `ReleasePreflight::check()`
     */
    public function check(int $releaseId, int $userId, ?\Closure $can = null, ?int $at = null): array
    {
        return (new ReleasePreflight($this->db))->check($this->releases->find($releaseId) ?? [], $this->releases->items($releaseId), $userId, $can, $at);
    }

    /**
     * Kennzeichen für das, was die Seite eines Pakets zeigt: Einträge, Aktionen und der Stand, der erscheinen würde.
     *
     * @param list<array<string, mixed>> $items aus `items()`
     */
    public function seen(array $items): string
    {
        return ContentDraftService::getInstance()->reading(fn (): string => hash('sha256', implode(',', array_map(function (array $item): string {
            $content = $item['action'] === ReleaseRepository::PUBLISH && ContentWorkflow::isSupportedType($item['type']) ? AbstractReleasable::of($this->db, $item['type'], $item['content_id'], $item['locale']) : null;
            $row = $content?->row();

            return $item['id'] . ':' . $item['action'] . ':' . ($row !== null ? $content->targetVersion($row) : '');
        }, $items))));
    }

    /**
     * Paket sofort veröffentlichen.
     *
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed> Antwort mit `success`; bei Gründen aus der Prüfung mit `details`
     */
    public function publish(int $releaseId, int $userId, ?\Closure $can = null): array
    {
        // KI, API und Import veröffentlichen nie, auch nicht mit Rechten eines Admins.
        return $this->areaRefusal($releaseId) ?? (PublishGate::instance()->sourceMayPublish() ? (new ReleaseRunner($this->db))->run($releaseId, $userId, $can) : self::failure('source_forbidden'));
    }

    // ── Zeitplan ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Zeitpunkt aus einem Formular in der Zeitzone der Website. Beginnt die Sommerzeit, fehlt eine Stunde; ein Termin darin ist ungültig.
     * Endet sie, gibt es eine Stunde zweimal; der Lauf meint dieselbe wie diese Prüfung.
     *
     * @return int|string Zeitstempel oder Name der Meldung
     */
    public static function moment(string $date, string $time): int|string
    {
        $value = trim($date) . ' ' . substr(trim($time), 0, 5);
        $moment = preg_match('/^[12]\d{3}-\d{2}-\d{2} \d{2}:\d{2}$/D', $value) === 1 ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value) : false;
        // Ein 31. Februar und 25 Uhr melden sich als Warnung; die fehlende Stunde ändert nur das Ergebnis.
        if ($moment === false || (\DateTimeImmutable::getLastErrors()['warning_count'] ?? 0) > 0) {
            return 'schedule_invalid';
        }

        return $moment->format('Y-m-d H:i') === $value ? $moment->getTimestamp() : 'schedule_gap';
    }

    /**
     * Paket planen oder einen Termin ändern. Geprüft wird mit dem Stand, den das Paket zu diesem Zeitpunkt hätte. Zum Termin gelten die
     * Rechte des Kontos, das ihn zuletzt gesetzt hat.
     *
     * @param string $date `JJJJ-MM-TT` in der Zeitzone der Website
     * @param string $time `HH:MM`
     * @param (\Closure(string): bool)|null $can Rechte des handelnden Kontos; ohne Angabe die des angemeldeten
     * @return array<string, mixed> Antwort mit `success`; bei Gründen aus der Prüfung mit `details`
     */
    public function schedule(int $id, string $date, string $time, int $userId, ?\Closure $can = null): array
    {
        if (!PublishGate::instance()->sourceMayPublish()) {
            return self::failure('source_forbidden');
        }
        $refused = $this->areaRefusal($id);
        if ($refused !== null) {
            return $refused;
        }
        $at = self::moment($date, $time);
        if (is_string($at) || $at <= time()) {
            return self::failure(is_string($at) ? $at : 'schedule_past');
        }
        $release = $this->find($id);
        $refusal = self::scheduleRefusal($release);
        if ($refusal !== null) {
            return self::failure($refusal);
        }
        $items = $this->releases->items($id);
        $report = (new ReleasePreflight($this->db))->check($release, $items, $userId, $can, $at);
        if (!$report['ok']) {
            return ['error' => self::text('schedule_blocked'), 'details' => ReleasePreflight::sentences($report, $this->releases->titles($items, RightsActor::forUser($userId, $can)))] + self::failure('blocked');
        }
        $versions = [];
        foreach ($items as $item) {
            $content = AbstractReleasable::of($this->db, $item['type'], $item['content_id'], $item['locale']);
            $versions[$item['id']] = $content->targetVersion($content->row() ?? []);
        }
        $value = date('Y-m-d H:i:s', $at);
        $error = Transaction::run($this->db, function () use ($id, $items, $versions, $value, $userId): ?string {
            $refusal = self::scheduleRefusal($this->releases->find($id, true));
            if ($refusal !== null) {
                return $refusal;
            }
            if (array_column($this->releases->items($id), 'id') !== array_column($items, 'id')) {
                return 'items_changed';
            }
            $this->releases->update($id, ['status' => ReleaseRepository::SCHEDULED, 'scheduled_at' => $value, 'scheduled_by' => $userId, 'attempts' => 0, 'last_error' => '']);
            foreach ($versions as $item => $version) {
                $this->releases->planned($item, $version);
            }

            return null;
        });
        if ($error !== null) {
            return self::failure($error);
        }
        $moved = $release['status'] === ReleaseRepository::SCHEDULED;
        $this->audit('content.release_scheduled', $moved ? 'Termin eines Release-Pakets geändert' : 'Release-Paket geplant', $id, $userId, ['scheduled_at' => $value]);
        Hooks::doActionIsolated(self::SCHEDULED_ACTION, static fn (\Throwable $e) => Logger::instance()->withChannel('content.releases')->warning('Ein Plugin konnte ein Ereignis der Release-Pakete nicht verarbeiten.', ['release' => $id, 'exception' => $e->getMessage()]),
            $id, ['user_id' => $userId, 'scheduled_at' => $value, 'previous' => $moved ? (string) $release['scheduled_at'] : '']);

        return ['success' => true, 'message' => self::text($moved ? 'rescheduled' : 'scheduled', date('d.m.Y H:i', $at))];
    }

    /** @param array<string, mixed>|null $release @return string|null Name der Meldung */
    private static function scheduleRefusal(?array $release): ?string
    {
        return match ($release['status'] ?? '') {
            '' => 'release_missing',
            ReleaseRepository::DRAFT, ReleaseRepository::SCHEDULED => null,
            ReleaseRepository::FAILED => 'is_failed',
            default => 'already_published',
        };
    }

    /** Termin aufheben; das Paket ist wieder ein Entwurf. @return array{success: bool, message?: string, error?: string} */
    public function unschedule(int $id, int $userId): array
    {
        $refused = $this->areaRefusal($id);
        if ($refused !== null) {
            return $refused;
        }
        $done = Transaction::run($this->db, function () use ($id): bool {
            if (($this->releases->find($id, true)['status'] ?? '') !== ReleaseRepository::SCHEDULED) {
                return false;
            }
            $this->releases->unplan($id);

            return $this->releases->update($id, ['status' => ReleaseRepository::DRAFT, 'attempts' => 0, 'scheduled_at' => null, 'scheduled_by' => null], [ReleaseRepository::SCHEDULED]);
        });
        if (!$done) {
            return self::failure('not_scheduled');
        }
        $this->audit('content.release_unscheduled', 'Termin eines Release-Pakets aufgehoben', $id, $userId);

        return ['success' => true, 'message' => self::text('unscheduled')];
    }

    /**
     * Geplante Pakete für den Redaktionskalender. Ohne Pakete keine Abfrage.
     *
     * @return list<array{id: int, title: string, scheduled_at: string, url: string}>
     */
    public static function calendar(string $from, string $until, int $limit = 200): array
    {
        return !self::isOffered() ? [] : array_map(
            static fn (array $release): array => $release + ['url' => self::ROUTE . '?id=' . $release['id']],
            self::getInstance()->releases->scheduledBetween($from, $until, $limit)
        );
    }

    // ── Rücknahme ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Prüfung der Rücknahme für die Ansicht; null, wenn das Paket nicht veröffentlicht oder die Frist vorbei ist.
     *
     * @param array<string, mixed> $release
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed>|null wie `ReleasePreflight::check()`
     */
    public function checkRevert(array $release, int $userId, ?\Closure $can = null): ?array
    {
        return ReleaseRunner::isRevertible($release) ? (new ReleaseRunner($this->db))->revertReport($release, $userId, $can) : null;
    }

    /**
     * Veröffentlichtes Paket zurücknehmen.
     *
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed> Antwort mit `success`; bei Gründen aus der Prüfung mit `details`
     */
    public function revert(int $id, int $userId, ?\Closure $can = null): array
    {
        return $this->areaRefusal($id) ?? (PublishGate::instance()->sourceMayPublish() ? (new ReleaseRunner($this->db))->revert($id, $userId, $can) : self::failure('source_forbidden'));
    }

    /** Offene Folgeaktionen noch einmal anstoßen. @return array<string, mixed> */
    public function retrySteps(int $id): array
    {
        $refused = $this->areaRefusal($id);
        if ($refused !== null) {
            return $refused;
        }
        $release = $this->find($id);

        return in_array($release['status'] ?? '', [ReleaseRepository::PUBLISHED, ReleaseRepository::REVERTED], true) ? (new ReleaseRunner($this->db))->retry($id) : self::failure('release_missing');
    }

    // ── Texte ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** Bezeichnung wie „Beitrag“ oder „Seite, Französisch“. */
    public static function label(string $type, string $locale = ''): string
    {
        return ContentWorkflow::typeLabel($type) . ($locale !== '' ? ', ' . LocaleRegistry::label($locale) : '');
    }

    /** Editor, ohne Zugang dazu die Seite „Freigaben und Aufgaben“, ohne beide leer. */
    private static function editUrl(string $type, int $id, string $locale): string
    {
        $editor = $locale === '' ? ContentWorkflow::editUrl($type, $id)
            : '/admin/translations?' . http_build_query(['action' => 'edit', 'type' => ContentWorkflow::draftEntity($type), 'id' => $id, 'locale' => $locale]);

        return ContentReviews::editorUrl($type, $locale, $editor) ?: (ContentReviews::canAccess() ? ContentReviews::url($type, $id, $locale) : '');
    }

    /** Text aus der Sprachdatei, Bereich `content_releases`. */
    public static function text(string $name, string|int ...$args): string
    {
        $text = (string) __('content_releases.' . $name);

        return $args !== [] ? vsprintf($text, $args) : $text;
    }

    /** @return array{success: false, code: string, error: string} */
    public static function failure(string $name, string|int ...$args): array
    {
        return ['success' => false, 'code' => $name, 'error' => self::text($name, ...$args)];
    }

    /** @return array{string, string} */
    private static function clean(string $title, string $description): array
    {
        return [
            mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags($title))), 0, self::TITLE_MAX),
            mb_substr(trim(str_replace(["\r\n", "\r"], "\n", strip_tags($description))), 0, self::DESCRIPTION_MAX),
        ];
    }

    /** @param array<string, mixed> $context */
    private function audit(string $action, string $description, int $id, int $userId, array $context = []): void
    {
        try {
            AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, $action, $description . '.', 'content_releases', $id, ['user_id' => $userId] + $context);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.releases')->warning('Protokolleintrag fehlgeschlagen.', ['exception' => $e::class]);
        }
    }
}
