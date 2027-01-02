<?php
declare(strict_types=1);

namespace CMS\Services\AdminLists;

use CMS\Auth;
use CMS\Database;
use CMS\Json;
use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Gespeicherte Ansichten der Verwaltungslisten und eigene Vorgaben (4.5.4). Eine Ansicht enthält nur Filter, Sortierung, Spalten und
 * Seitengröße; Rechte gibt sie keine. Bis zur ersten Ansicht oder Vorgabe stellt keine Liste eine zusätzliche Abfrage.
 */
final class ListViewService
{
    public const SHARE_CAPABILITY = 'lists.share';
    /** Autoload-Option: Es gibt Ansichten oder eigene Vorgaben. */
    public const USED_OPTION = 'admin_list_views_used';
    public const PREFS_KEY = 'admin_list_prefs';
    public const MAX_VIEWS = 30;
    public const MAX_NAME = 80;
    public const MAX_STATE = 8192;
    private const SITE = 1;

    private static ?self $instance = null;

    /** @var array<int, array<string, mixed>> */
    private array $prefs = [];

    private function __construct(private readonly Database $db)
    {
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self(Database::instance());
    }

    public static function canShare(): bool
    {
        return Auth::instance()->hasCapability(self::SHARE_CAPABILITY);
    }

    /** Tabelle da? Vor dem Datenbank-Update gibt es keine Ansichten. */
    public function available(): bool
    {
        return $this->db->tableExists($this->db->getPrefix() . 'admin_list_views');
    }

    public function used(): bool
    {
        return OptionStore::getInstance()->get(self::USED_OPTION) === '1';
    }

    /**
     * Eigene und geteilte Ansichten einer Liste, nach Name.
     *
     * @return array<int, array{id: int, name: string, shared: bool, own: bool, orphan: bool, state_json: string}>
     */
    public function views(ListDefinition $list, int $userId): array
    {
        if (!$this->available()) {
            return [];
        }
        $views = [];
        foreach ($this->db->get_results(
            "SELECT id, user_id, name, is_shared, state_json FROM {$this->db->getPrefix()}admin_list_views
             WHERE site_id = ? AND list_key = ? AND (user_id = ? OR is_shared = 1) ORDER BY name ASC, id ASC",
            [self::SITE, $list->key, $userId]
        ) ?: [] as $row) {
            $views[(int) $row->id] = [
                'id' => (int) $row->id, 'name' => (string) $row->name, 'shared' => (int) $row->is_shared === 1,
                'own' => $row->user_id !== null && (int) $row->user_id === $userId, 'orphan' => $row->user_id === null, 'state_json' => (string) $row->state_json,
            ];
        }

        return $views;
    }

    /**
     * @return array{success: bool, message: string, id?: int}
     */
    public function create(ListState $state, string $name, bool $shared, int $userId): array
    {
        $name = self::cleanName($name);
        $json = self::encode($state);
        if (!$this->available() || $userId <= 0) {
            return self::failure('error_unavailable');
        }
        if ($name === '') {
            return self::failure('error_name');
        }
        if ($json === null) {
            return self::failure('error_size');
        }
        if ($shared && !self::canShare()) {
            return self::failure('error_share');
        }
        if ($this->full($state->list, $shared, $userId)) {
            return self::failure('error_limit', self::MAX_VIEWS);
        }
        $now = date('Y-m-d H:i:s');
        try {
            $this->db->execute(
                "INSERT INTO {$this->db->getPrefix()}admin_list_views (site_id, user_id, list_key, name, is_shared, state_json, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [self::SITE, $userId, $state->list->key, $name, (int) $shared, $json, $now, $now]
            );
        } catch (\Throwable $e) {
            return self::duplicate($e);
        }
        $id = $this->db->insert_id();
        $this->markUsed();

        return ['success' => true, 'message' => ListRegistry::text('saved', $name), 'id' => $id];
    }

    /** @return array{success: bool, message: string} */
    public function update(ListState $state, int $id, int $userId): array
    {
        $json = self::encode($state);

        return $json === null ? self::failure('error_size') : $this->change($state->list, $id, $userId, ['state_json' => $json], 'updated');
    }

    /** @return array{success: bool, message: string} */
    public function rename(ListDefinition $list, int $id, string $name, int $userId): array
    {
        $name = self::cleanName($name);

        return $name === '' ? self::failure('error_name') : $this->change($list, $id, $userId, ['name' => $name], 'renamed');
    }

    /** @return array{success: bool, message: string} */
    public function share(ListDefinition $list, int $id, bool $shared, int $userId): array
    {
        if ($shared && !self::canShare()) {
            return self::failure('error_share');
        }
        if (!$this->owns($list, $id, $userId)) {
            return self::failure('error_not_found', null, true);
        }
        if ($this->full($list, $shared, $userId)) {
            return self::failure('error_limit', self::MAX_VIEWS);
        }
        $this->db->execute(
            "UPDATE {$this->db->getPrefix()}admin_list_views SET is_shared = ?, updated_at = ? WHERE id = ? AND site_id = ? AND list_key = ? AND user_id = ?",
            [(int) $shared, date('Y-m-d H:i:s'), $id, self::SITE, $list->key, $userId]
        );

        return ['success' => true, 'message' => ListRegistry::text($shared ? 'shared' : 'unshared')];
    }

    /** @return array{success: bool, message: string} */
    public function delete(ListDefinition $list, int $id, int $userId): array
    {
        [$where, $params] = $this->manageable($list, $id, $userId, true);
        if (!$this->available() || $this->db->execute("DELETE FROM {$this->db->getPrefix()}admin_list_views WHERE {$where}", $params)->rowCount() !== 1) {
            return self::failure('error_not_found', null, true);
        }
        if (($this->preferences($list, $userId)['view'] ?? null) === $id) {
            $this->savePreferences($list, $userId, ['view' => null], 'default_removed');
        }

        return ['success' => true, 'message' => ListRegistry::text('deleted')];
    }

    /**
     * Eigene Vorgaben einer Liste: Ansicht beim Öffnen, Spalten, Seitengröße. Ungeprüft; {@see ListStateResolver} prüft sie.
     *
     * @return array<string, mixed>
     */
    public function preferences(ListDefinition $list, int $userId): array
    {
        if ($userId <= 0 || !$this->used()) {
            return [];
        }
        $prefs = $this->allPreferences($userId)[$list->key] ?? null;

        return is_array($prefs) ? $prefs : [];
    }

    /**
     * @param array{view?: int|null, columns?: list<string>|null, per_page?: int|null} $changes null entfernt die Vorgabe
     * @return array{success: bool, message: string}
     */
    public function savePreferences(ListDefinition $list, int $userId, array $changes, string $message): array
    {
        if ($userId <= 0) {
            return self::failure('error_unavailable');
        }
        if (($changes['view'] ?? 0) > 0 && !isset($this->views($list, $userId)[$changes['view']])) {
            return self::failure('error_not_found', null, true);
        }
        $all = $this->allPreferences($userId);
        $own = array_filter($changes + (is_array($all[$list->key] ?? null) ? $all[$list->key] : []), static fn (mixed $value): bool => $value !== null);
        // Die zuletzt geänderte Liste steht hinten; wird der Eintrag zu lang, fallen die ältesten weg.
        unset($all[$list->key]);
        if ($own !== []) {
            $all[$list->key] = $own;
        }
        while (strlen($json = json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}') > self::MAX_STATE) {
            array_shift($all);
        }
        $this->db->execute(
            "INSERT INTO {$this->db->getPrefix()}user_meta (user_id, meta_key, meta_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
            [$userId, self::PREFS_KEY, $json]
        );
        $this->prefs[$userId] = $all;
        $this->markUsed();

        return ['success' => true, 'message' => ListRegistry::text($message)];
    }

    /** @return array<string, mixed> */
    private function allPreferences(int $userId): array
    {
        return $this->prefs[$userId] ??= Json::decodeArray(
            $this->db->get_var("SELECT meta_value FROM {$this->db->getPrefix()}user_meta WHERE user_id = ? AND meta_key = ?", [$userId, self::PREFS_KEY]), []
        );
    }

    /**
     * Änderung an einer Ansicht. Ob das Konto sie ändern darf, steht im WHERE; sonst gilt sie als nicht vorhanden.
     *
     * @param array<string, string> $fields
     * @return array{success: bool, message: string}
     */
    private function change(ListDefinition $list, int $id, int $userId, array $fields, string $message): array
    {
        [$where, $params] = $this->manageable($list, $id, $userId, false);
        $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($fields)));
        try {
            // Gleiche Werte in derselben Sekunde ändern keine Zeile; dann entscheidet, ob es sie gibt.
            $found = $this->available() && ($this->db->execute(
                "UPDATE {$this->db->getPrefix()}admin_list_views SET {$set}, updated_at = ? WHERE {$where}",
                [...array_values($fields), date('Y-m-d H:i:s'), ...$params]
            )->rowCount() === 1 || $this->db->get_var("SELECT id FROM {$this->db->getPrefix()}admin_list_views WHERE {$where}", $params) !== null);
        } catch (\Throwable $e) {
            return self::duplicate($e);
        }

        return $found ? ['success' => true, 'message' => ListRegistry::text($message)] : self::failure('error_not_found', null, true);
    }

    /**
     * Eigene Ansichten; eine geteilte ändert nur, wer teilen darf, löschen geht immer. Geteilte ohne Konto (gelöschter Benutzer)
     * verwaltet, wer das Recht zum Teilen hat.
     *
     * @return array{string, list<int|string>}
     */
    private function manageable(ListDefinition $list, int $id, int $userId, bool $delete): array
    {
        $share = self::canShare();
        $owner = 'user_id = ?' . ($share || $delete ? '' : ' AND is_shared = 0');

        return ["id = ? AND site_id = ? AND list_key = ? AND (({$owner})" . ($share ? ' OR (user_id IS NULL AND is_shared = 1)' : '') . ')', [$id, self::SITE, $list->key, $userId]];
    }

    private function owns(ListDefinition $list, int $id, int $userId): bool
    {
        return $this->available() && $this->db->get_var(
            "SELECT id FROM {$this->db->getPrefix()}admin_list_views WHERE id = ? AND site_id = ? AND list_key = ? AND user_id = ?",
            [$id, self::SITE, $list->key, $userId]
        ) !== null;
    }

    private function full(ListDefinition $list, bool $shared, int $userId): bool
    {
        return (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->db->getPrefix()}admin_list_views WHERE site_id = ? AND list_key = ? AND is_shared = ?" . ($shared ? '' : ' AND user_id = ?'),
            [self::SITE, $list->key, (int) $shared, ...($shared ? [] : [$userId])]
        ) >= self::MAX_VIEWS;
    }

    private function markUsed(): void
    {
        if (!$this->used()) {
            $this->db->execute(
                "INSERT INTO {$this->db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, '1', 1) ON DUPLICATE KEY UPDATE option_value = '1', autoload = 1",
                [self::USED_OPTION]
            );
        }
    }

    private static function encode(ListState $state): ?string
    {
        $json = json_encode($state->stored(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return is_string($json) && strlen($json) <= self::MAX_STATE ? $json : null;
    }

    private static function cleanName(string $name): string
    {
        return mb_substr(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', mb_scrub($name, 'UTF-8'))), 0, self::MAX_NAME);
    }

    /** @return array{success: bool, message: string, missing?: bool} */
    private static function failure(string $text, ?int $number = null, bool $missing = false): array
    {
        return ['success' => false, 'message' => $number === null ? ListRegistry::text($text) : ListRegistry::text($text, $number)] + ($missing ? ['missing' => true] : []);
    }

    /** @return array{success: bool, message: string} */
    private static function duplicate(\Throwable $e): array
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException && (int) ($cause->errorInfo[1] ?? 0) === 1062) {
                return self::failure('error_duplicate');
            }
        }

        throw $e;
    }
}
