<?php
declare(strict_types=1);

/**
 * Prüfhilfe für Barrierefreiheit (4.5.4, V50-13): Bericht über die veröffentlichten Inhalte, Ausblenden, Lauf und Einstellung, dazu die
 * Angaben für die Karte im Editor. Geprüft wird in CMS\Services\Accessibility.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\AuditLogger;
use CMS\Database;
use CMS\Http\BulkAction;
use CMS\Http\ListPagination;
use CMS\Services\Accessibility\AccessibilityReportService;
use CMS\Services\Accessibility\AccessibilityRules;
use CMS\Services\Accessibility\AccessibilityScope;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\BatchJobService;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Links\LinkSources;
use CMS\Services\OptionStore;

final class AccessibilityModule
{
    public const ROUTE = '/admin/accessibility-report';
    public const CHECK_ROUTE = '/admin/accessibility-check';
    public const CSRF = 'admin_accessibility_report';
    /** Token der Karte im Editor und der Teilschritte des Laufs; beide laufen mehrmals ohne neue Seite. */
    public const CHECK_CSRF = 'admin_accessibility_check';
    public const CARD_ID = 'accessibilityCheck';
    public const STATES = ['open', 'ignored', 'unchecked', 'all'];

    private const PER_PAGE = 10;
    private const PER_CONTENT = 10;
    private const STEP_SECONDS = 3.0;
    private const RESTORE = 'restore';

    private readonly AccessibilityReportService $service;
    private readonly AccessibilityScope $scope;

    public function __construct()
    {
        $this->service = AccessibilityReportService::getInstance();
        $this->scope = self::scope();
    }

    /** Text aus der Sprachdatei, Bereich `accessibility.ui`. */
    public static function text(string $name, string|int ...$args): string
    {
        $text = (string) __('accessibility.ui.' . $name);

        return $args === [] ? $text : vsprintf($text, $args);
    }

    /** Text mit Anzahl, `<name>_one` oder `<name>_many`. */
    public static function count(string $name, int $count): string
    {
        return $count === 1 ? self::text($name . '_one') : self::text($name . '_many', $count);
    }

    public static function scope(): AccessibilityScope
    {
        return AccessibilityScope::forUser(static fn (string $right): bool => Auth::instance()->hasCapability($right), self::userId());
    }

    public static function userId(): int
    {
        return (int) (Auth::instance()->currentUser()->id ?? 0);
    }

    /** Darf das Konto den Bericht öffnen? Es sieht darin nur Inhalte, die es bearbeiten darf. */
    public static function canOpen(): bool
    {
        $auth = Auth::instance();

        return $auth->isLoggedIn() && ($auth->isAdmin() || DelegatedAdminAccess::routerAllows(DelegatedAdminAccess::ACCESSIBILITY_REPORT_PAGE)) && !self::scope()->isEmpty();
    }

    /** Ein Lauf prüft alle Inhalte der Website; starten können ihn nur Konten mit Adminrolle. */
    public static function canRun(): bool
    {
        return Auth::instance()->isAdmin();
    }

    public static function canConfigure(): bool
    {
        return Auth::instance()->isAdmin() && Auth::instance()->hasCapability('manage_settings');
    }

    /** @param string $type `post`, `page` oder Schlüssel eines Inhaltstyps */
    public static function checkUrl(string $type, int $id, string $locale): string
    {
        return self::CHECK_ROUTE . '?' . http_build_query(['type' => $type, 'id' => $id, 'locale' => $locale]);
    }

    /** „2 Fehler, 1 Hinweis.“ mit dem, was nicht geprüft oder ausgeblendet ist. @param array<string, mixed> $result Ergebnis von preview() */
    public static function resultText(array $result): string
    {
        $parts = [];
        if ($result['errors'] > 0) {
            $parts[] = self::count('errors', $result['errors']);
        }
        if ($result['hints'] > 0) {
            $parts[] = self::count('hints', $result['hints']);
        }
        $text = $parts === [] ? self::text('result_none') : implode(', ', $parts) . '.';
        if ($result['ignored'] > 0) {
            $text .= ' ' . self::count('ignored', $result['ignored']);
        }
        if ($result['unchecked'] > 0) {
            $text .= ' ' . self::count('unchecked', $result['unchecked']);
        }

        return $text . (!empty($result['truncated']) ? ' ' . self::text('truncated') : '');
    }

    /** Stelle eines Funds: „Block 3“ oder „Eigenes Feld“. @param array<string, mixed> $finding */
    public static function place(array $finding): string
    {
        return match (true) {
            $finding['field'] === 'custom_fields' => self::text('place_field'),
            $finding['block_index'] !== null => self::text('place_block', $finding['block_index'] + 1),
            default => '',
        };
    }

    public static function severityLabel(string $severity): string
    {
        return self::text($severity === AccessibilityRules::ERROR ? 'severity_error' : 'severity_hint');
    }

    public static function severityClass(string $severity): string
    {
        return $severity === AccessibilityRules::ERROR ? 'bg-red-lt' : 'bg-blue-lt';
    }

    // ── Bericht ────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $query @return array<string, mixed> */
    public function data(array $query): array
    {
        if (!$this->service->available()) {
            return ['ready' => false];
        }
        $filter = self::filter($query);
        $shown = ['search' => $filter['q']] + $filter;
        $pagination = ListPagination::resolve($this->service->contents($this->scope, $shown, 1)['total'], self::number($query, 'page'), self::PER_PAGE);
        $rows = $this->service->contents($this->scope, $shown, self::PER_PAGE, $pagination['offset'])['rows'];
        $people = [];
        foreach ($rows as &$row) {
            $found = array_values(array_filter($this->service->findings($row['check_id'], $filter['state'] === 'ignored' || $filter['state'] === 'all'), static fn (array $finding): bool => ($filter['state'] !== 'ignored' || $finding['ignored'])
                && ($filter['rule'] === '' || $finding['rule'] === $filter['rule'])
                && ($filter['severity'] === '' || $finding['severity'] === $filter['severity'])));
            $row['more'] = $filter['check'] > 0 ? 0 : max(0, count($found) - self::PER_CONTENT);
            $row['findings'] = $row['more'] > 0 ? array_slice($found, 0, self::PER_CONTENT) : $found;
            $row['url'] = self::editorUrl($row);
            foreach ($row['findings'] as $finding) {
                if ($finding['ignored_by'] !== null) {
                    $people[$finding['ignored_by']] = true;
                }
            }
        }
        unset($row);
        $job = $this->service->progress();

        return [
            'ready' => true,
            'enabled' => AccessibilityReportService::isEnabled(),
            'summary' => $this->service->summary($this->scope),
            'filter' => $filter,
            'query' => array_filter($filter, static fn (string|int $value, string $key): bool => $value !== '' && $value !== 0 && !($key === 'state' && $value === 'open'), ARRAY_FILTER_USE_BOTH),
            'rows' => $rows,
            'people' => $this->names(array_keys($people)),
            'pagination' => $pagination,
            'bulk' => self::bulkAction($filter['state']),
            'types' => array_combine(array_keys(AccessibilityReportService::TYPES), array_map(LinkSources::label(...), array_keys(AccessibilityReportService::TYPES))),
            'locales' => self::locales(),
            'job' => $job,
            'running' => $job !== null && in_array($job['status'], [BatchJobService::STATUS_PENDING, BatchJobService::STATUS_RUNNING], true),
        ];
    }

    /** @param array<string, mixed> $query @return array{type: string, locale: string, rule: string, severity: string, state: string, q: string, check: int} */
    private static function filter(array $query): array
    {
        $one = static fn (string $key, array $allowed, string $default = ''): string => in_array($query[$key] ?? null, $allowed, true) ? (string) $query[$key] : $default;
        $check = self::number($query, 'check');

        return [
            'type' => $one('type', array_keys(AccessibilityReportService::TYPES)),
            'locale' => $one('locale', array_keys(self::locales())),
            'rule' => $one('rule', array_keys(AccessibilityRules::SEVERITIES)),
            'severity' => $one('severity', [AccessibilityRules::ERROR, AccessibilityRules::HINT]),
            'state' => $one('state', self::STATES, $check > 0 ? 'all' : 'open'),
            'q' => is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 100) : '',
            'check' => $check,
        ];
    }

    /** @return array<string, string> */
    private static function locales(): array
    {
        $locales = [];
        foreach (['de', 'en', ...LocaleRegistry::additional()] as $locale) {
            $locales[$locale] = LocaleRegistry::label($locale);
        }

        return $locales;
    }

    /** Editor der Sprachfassung; bei Beiträgen, Seiten und Einträgen öffnet sich dort die Karte und prüft. @param array<string, mixed> $row */
    private static function editorUrl(array $row): string
    {
        $main = in_array($row['locale'], ['de', 'en'], true);
        if (!$main) {
            return Auth::instance()->hasCapability('manage_translations')
                ? '/admin/translations?' . http_build_query(['action' => 'edit', 'type' => $row['type'], 'locale' => $row['locale'], 'id' => $row['id']])
                : $row['edit_url'];
        }

        return match ($row['type']) {
            'post', 'page' => $row['edit_url'] . ($row['locale'] === 'en' ? '&lang=en' : '') . '#' . self::CARD_ID,
            'content_entry' => $row['edit_url'] . '#' . self::CARD_ID,
            default => $row['edit_url'],
        };
    }

    /** @param list<int> $ids @return array<int, string> */
    private function names(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $db = Database::instance();
        $names = [];
        foreach ($db->execute("SELECT id, display_name, username FROM {$db->getPrefix()}users WHERE id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids)->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $names[(int) $row['id']] = trim((string) $row['display_name']) ?: (string) $row['username'];
        }

        return $names;
    }

    // ── Aktionen ───────────────────────────────────────────────────────────

    private static function bulkAction(string $state): BulkAction
    {
        $actions = [];
        if ($state !== 'ignored') {
            foreach (AccessibilityRules::ignoreReasons() as $reason => $label) {
                $actions[$reason] = ['label' => self::text('hide_as', $label), 'done' => [self::text('hidden_one'), self::text('hidden_many')]];
            }
        }
        if ($state === 'ignored' || $state === 'all') {
            $actions[self::RESTORE] = ['label' => self::text('restore'), 'done' => [self::text('restored_one'), self::text('restored_many')]];
        }

        return new BulkAction('accessibilityBulk', $actions);
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    public function handlePost(array $post): array
    {
        $action = is_string($post['action'] ?? null) ? $post['action'] : '';
        $allowed = match ($action) {
            'run' => self::canRun(),
            'settings' => self::canConfigure(),
            default => self::canOpen(),
        };
        if (!$allowed) {
            return ['success' => false, 'error' => self::text('error_denied')];
        }
        if (!$this->service->available()) {
            return ['success' => false, 'error' => self::text('not_ready')];
        }

        return match ($action) {
            'bulk' => self::bulkAction('all')->handle($post, fn (string $id, string $key): array => $this->mark((int) $id, $key)),
            'run' => $this->run(),
            'settings' => $this->saveSettings(!empty($post['enabled'])),
            default => ['success' => false, 'error' => self::text('error_unknown')],
        };
    }

    /** @param string $action Grund des Ausblendens oder `restore` @return array<string, mixed> */
    public function mark(int $findingId, string $action): array
    {
        $done = $action === self::RESTORE ? $this->service->restore($findingId, $this->scope) : $this->service->ignore($findingId, $action, self::userId(), $this->scope);

        return $done ? ['success' => true, 'message' => self::text($action === self::RESTORE ? 'restored_one' : 'hidden_one')] : ['success' => false, 'error' => self::text('error_gone')];
    }

    /** @return array<string, mixed> */
    private function run(): array
    {
        $result = $this->service->runManually(self::userId() ?: null);
        if ($result['busy']) {
            return ['success' => true, 'message' => self::text('run_busy')];
        }
        if (!$result['success']) {
            return ['success' => false, 'error' => self::text('run_failed')];
        }

        return ['success' => true, 'message' => $result['done'] ? self::text('run_done') : self::text('run_partly', (int) $result['job']['processed'], (int) $result['job']['total'])];
    }

    /** Ein kurzer Teilschritt für die Fortschrittsanzeige. @return array<string, mixed> Antwort für admin-batch-runner.js */
    public function step(): array
    {
        $result = $this->service->runManually(self::userId() ?: null, self::STEP_SECONDS);
        if ($result['job'] !== null) {
            return ['success' => true, 'job' => $result['job']];
        }

        // Gerade prüft ein anderer Lauf: dessen Stand zeigen und wieder nachsehen.
        return $result['busy']
            ? ['success' => true, 'job' => ['status' => BatchJobService::STATUS_RUNNING, 'busy' => true] + ($this->service->progress() ?? ['id' => 0, 'total' => 0, 'processed' => 0, 'failed' => 0, 'percent' => 0, 'message' => '', 'errors' => []])]
            : ['success' => false, 'error' => self::text('run_failed')];
    }

    /** @return array<string, mixed> */
    private function saveSettings(bool $enabled): array
    {
        $db = Database::instance();
        $name = AccessibilityReportService::OPTION_ENABLED;
        $value = $enabled ? '1' : '0';
        if ((int) $db->get_var("SELECT COUNT(*) FROM {$db->getPrefix()}settings WHERE option_name = ?", [$name]) > 0) {
            $db->execute("UPDATE {$db->getPrefix()}settings SET option_value = ? WHERE option_name = ?", [$value, $name]);
        } else {
            $db->execute("INSERT INTO {$db->getPrefix()}settings (option_name, option_value) VALUES (?, ?)", [$name, $value]);
        }
        OptionStore::getInstance()->flush();
        AuditLogger::instance()->log(AuditLogger::CAT_SETTING, 'accessibility.settings.save', 'Prüfhilfe für Barrierefreiheit: selbsttätige Prüfung ' . ($enabled ? 'eingeschaltet' : 'ausgeschaltet'), 'setting', null, ['enabled' => $enabled]);

        return ['success' => true, 'message' => self::text($enabled ? 'enabled_on' : 'enabled_off')];
    }

    /** @param array<string, mixed> $values */
    private static function number(array $values, string $key): int
    {
        return is_string($values[$key] ?? null) && ctype_digit($values[$key]) && strlen($values[$key]) < 11 ? (int) $values[$key] : 0;
    }
}
