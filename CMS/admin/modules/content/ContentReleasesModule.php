<?php
declare(strict_types=1);

/**
 * Release-Pakete (4.5.1): Liste, ein Paket mit Prüfung, Wahl des Pakets und alle Aktionen.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Services\Content\Releases\ReleaseRepository;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\ContentEditPermission;

class ContentReleasesModule
{
    private ReleaseService $releases;
    private int $userId;

    public function __construct()
    {
        $this->releases = ReleaseService::getInstance();
        $this->userId = ContentEditPermission::currentUserId();
    }

    /** @return array<string, mixed> */
    public function requestContext(): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            return ['data' => []];
        }
        if (isset($_GET['id'])) {
            $release = $this->releases->find(self::number($_GET, 'id'));
            if ($release === null) {
                $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => ReleaseService::text('release_missing')];
                header('Location: ' . ReleaseService::ROUTE, true, 303);
                exit;
            }

            return $this->view('release', (string) $release['title'], $this->detail($release));
        }
        if (isset($_GET['add'])) {
            return $this->view('release-add', ReleaseService::text('add_title'), $this->addData(self::text($_GET, 'add')));
        }

        return ['data' => $this->listData($_GET)];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function view(string $name, string $title, array $data): array
    {
        return ['section' => $name, 'view_file' => dirname(__DIR__, 2) . '/views/content/' . $name . '.php', 'page_title' => $title, 'data' => $data];
    }

    /** @param array<string, mixed> $query @return array<string, mixed> */
    private function listData(array $query): array
    {
        $status = in_array($query['status'] ?? null, ReleaseRepository::STATUSES, true) ? (string) $query['status'] : '';

        return ['status' => $status, 'counts' => $this->releases->counts(), 'list' => $this->releases->page($status, max(1, self::number($query, 'page')))];
    }

    /** @param array<string, mixed> $release @return array<string, mixed> */
    private function detail(array $release): array
    {
        $items = $this->releases->items($release['id']);
        // Vor der Prüfung: Speichert dazwischen jemand, passt das Kennzeichen nicht mehr, und die Seite zeigt zuerst den neuen Stand.
        $seen = in_array($release['status'], ReleaseRepository::OPEN, true) ? $this->releases->seen($items) : '';

        // Inhalte außerhalb des Bereichs: Die Seite sagt nur, dass es weitere gibt, weder wie viele noch was ihnen fehlt (4.6.1).
        $hidden = $this->releases->hidesItems($release['id']);

        return [
            'release' => $release,
            'items' => $items,
            'hidden' => $hidden,
            // Bei veröffentlichten Paketen prüft sie die Rücknahme, solange die Frist läuft; bei fehlgeschlagenen zeigt sie, was noch im Weg steht.
            'report' => $hidden ? null : match ($release['status']) {
                ReleaseRepository::DRAFT, ReleaseRepository::FAILED => $this->releases->check($release['id'], $this->userId),
                ReleaseRepository::SCHEDULED => $this->releases->check($release['id'], $this->userId, null, max(time(), strtotime((string) $release['scheduled_at']) ?: 0)),
                default => $this->releases->checkRevert($release, $this->userId),
            },
            'seen' => $seen,
        ];
    }

    /** @return array<string, mixed> */
    private function addData(string $value): array
    {
        $contents = ReleaseService::parse($value);

        return ['add' => $value, 'contents' => $this->releases->describe($contents, $this->userId), 'drafts' => $this->releases->openDrafts()];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handlePost(array $post): array
    {
        $id = self::number($post, 'release_id');
        $back = ['__redirect' => $id > 0 ? ReleaseService::ROUTE . '?id=' . $id : ReleaseService::ROUTE];

        return match (self::text($post, 'action')) {
            'create' => $this->create($post),
            'rename' => $this->releases->rename($id, self::text($post, 'title'), self::text($post, 'description')) + $back,
            'add' => $this->add($post, $id),
            'remove' => $this->releases->remove($id, array_map(intval(...), array_filter(is_array($post['items'] ?? null) ? $post['items'] : [], is_numeric(...)))) + $back,
            'publish' => $this->publish($post, $id) + $back,
            'schedule' => $this->schedule($post, $id) + $back,
            'unschedule' => $this->releases->unschedule($id, $this->userId) + $back,
            'revert' => self::withoutDetails($this->releases->revert($id, $this->userId)) + $back,
            'retry' => $this->releases->retrySteps($id) + $back,
            'reopen' => $this->releases->reopen($id, $this->userId) + $back,
            'delete' => $this->delete($id) + $back,
            default => ['success' => false, 'error' => ReleaseService::text('unknown_action')] + $back,
        };
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function create(array $post): array
    {
        $result = $this->releases->create(self::text($post, 'title'), self::text($post, 'description'), $this->userId);

        return $result + ['__redirect' => $result['success'] ? ReleaseService::ROUTE . '?id=' . $result['id'] : ReleaseService::ROUTE];
    }

    /**
     * Inhalte aus einem Editor oder einer Liste aufnehmen, in ein vorhandenes oder ein neues Paket.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function add(array $post, int $id): array
    {
        $value = self::text($post, 'add');
        $contents = ReleaseService::parse($value);
        $back = ['__redirect' => ReleaseService::ROUTE . '?' . http_build_query(['add' => $value])];
        if ($contents === []) {
            return ReleaseService::failure('nothing_selected') + ['__redirect' => ReleaseService::ROUTE];
        }
        $created = $id === 0;
        if ($created) {
            $result = $this->releases->create(self::text($post, 'title'), '', $this->userId);
            if (!$result['success']) {
                return $result + $back;
            }
            $id = (int) $result['id'];
        }
        $result = $this->releases->add($id, $contents, self::text($post, 'content_action'), $this->userId);
        if ($created && !$result['success']) {
            // Ein leeres Paket, das niemand so wollte, bleibt nicht zurück.
            $this->releases->delete($id, $this->userId);

            return $result + $back;
        }

        return $result + ['__redirect' => ReleaseService::ROUTE . '?id=' . $id];
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function publish(array $post, int $id): array
    {
        // Veröffentlicht wird, was die Person gesehen hat. Kam inzwischen etwas dazu oder änderte sich ein Inhalt, sieht sie es zuerst.
        if (!hash_equals($this->releases->seen($this->releases->items($id)), self::text($post, 'seen'))) {
            return ReleaseService::failure('items_changed');
        }

        return self::withoutDetails($this->releases->publish($id, $this->userId));
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function schedule(array $post, int $id): array
    {
        if (!hash_equals($this->releases->seen($this->releases->items($id)), self::text($post, 'seen'))) {
            return ReleaseService::failure('items_changed');
        }

        // Gründe, die erst zum Termin gelten, etwa ein Ablaufdatum davor, stehen nicht auf der Seite. Deshalb bleiben sie in der Meldung.
        return $this->releases->schedule($id, self::text($post, 'date'), self::text($post, 'time'), $this->userId);
    }

    /**
     * Abgelehnt, weil die Prüfung nicht bestanden ist: Die Gründe stehen schon auf der Seite, am jeweiligen Inhalt.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function withoutDetails(array $result): array
    {
        return ($result['code'] ?? '') === 'blocked' ? array_diff_key($result, ['details' => 1]) : $result;
    }

    /** @return array<string, mixed> */
    private function delete(int $id): array
    {
        $result = $this->releases->delete($id, $this->userId);

        return $result['success'] ? $result + ['__redirect' => ReleaseService::ROUTE] : $result;
    }

    /** @param array<string, mixed> $source */
    private static function number(array $source, string $name): int
    {
        $value = self::text($source, $name);

        return ctype_digit($value) && strlen($value) < 11 ? (int) $value : 0;
    }

    /** @param array<string, mixed> $source */
    private static function text(array $source, string $name): string
    {
        return is_string($source[$name] ?? null) ? $source[$name] : '';
    }

    /** Gründe und Hinweise eines Eintrags aus der Prüfung. @param array<string, mixed>|null $report @return array{blocks: list<string>, warnings: list<string>} */
    public static function notes(?array $report, int $itemId): array
    {
        $item = $report['items'][$itemId] ?? [];

        return ['blocks' => array_column($item['blocks'] ?? [], 'text'), 'warnings' => array_column($item['warnings'] ?? [], 'text')];
    }
}
