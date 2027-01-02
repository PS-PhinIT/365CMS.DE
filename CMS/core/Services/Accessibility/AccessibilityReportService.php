<?php
/**
 * Bericht des Prüfers für Barrierefreiheit (4.5.4, V50-13): Inhalte in Etappen prüfen, Ergebnisse und ausgeblendete Funde verwalten.
 *
 * Jede Sprachfassung eines Inhalts hat eine Zeile in `accessibility_checks` mit eigenem Status; in Zählern und Listen erscheinen nur
 * veröffentlichte. Der stündliche Cron prüft einmal am Tag alle Inhalte, in Schritten zu 50 und höchstens zehn Sekunden je Lauf.
 * Unveränderte Inhalte kommen frühestens nach 24 Stunden wieder an die Reihe. Nach dem Speichern prüft `AccessibilityHooks` sofort.
 *
 * Bricht ein Inhalt den Prozess ab, bleibt seine Zeile mit `rules_version = 0` stehen. Der nächste Lauf überspringt ihn einen Tag lang, statt
 * wieder daran zu scheitern.
 *
 * Solange die Tabellen fehlen (Schema v35), meldet `available()` false und alles andere bleibt ohne Wirkung.
 *
 * @package CMSv2\Core\Services\Accessibility
 */

declare(strict_types=1);

namespace CMS\Services\Accessibility;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\BatchJobService;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\CronRunnerService;
use CMS\Services\Links\LinkSources;
use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

final class AccessibilityReportService
{
    /** Schalter der Prüfung nach dem Speichern und im Cron; ohne Eintrag eingeschaltet. */
    public const OPTION_ENABLED = 'accessibility_check_enabled';
    public const JOB_TYPE = 'accessibility_check';

    public const PUBLISHED = 'published';
    /** Veröffentlicht, aber der Termin liegt in der Zukunft oder der Inhaltstyp ist abgeschaltet. */
    public const HIDDEN = 'hidden';

    /**
     * Geprüfte Arten, Schlüssel wie `LinkSources::TYPES`: Feld der Quelle => logischer Name. Alle Sprachen teilen sich den Namen, damit
     * Editor und Bericht denselben Fingerabdruck bilden.
     */
    public const TYPES = [
        'post' => self::CONTENT_FIELDS,
        'page' => self::CONTENT_FIELDS,
        'content_entry' => self::CONTENT_FIELDS,
        'reusable_block' => self::CONTENT_FIELDS,
        'kb_entry' => self::CONTENT_FIELDS + [
            'content_details' => 'content_details', 'content_benefits' => 'content_benefits', 'content_practice' => 'content_practice',
            'content_notes' => 'content_notes', 'content_license' => 'content_license', 'content_conclusion' => 'content_conclusion', 'content_links' => 'content_links',
        ],
        'download' => ['description' => 'content', 'content_json' => 'content', 'custom_fields_json' => 'custom_fields'],
    ];

    private const CONTENT_FIELDS = ['content' => 'content', 'content_json' => 'content', 'custom_fields_json' => 'custom_fields'];

    /** Hier steht der Titel als Hauptüberschrift direkt über dem Inhalt. */
    private const BELOW_TITLE = ['post', 'page', 'content_entry'];

    public const STEP_SIZE = 50;
    public const CRON_SECONDS = 10.0;
    public const MANUAL_SECONDS = 20.0;
    private const RECHECK_SECONDS = 86400;
    /** Etwas weniger als ein Tag, damit der tägliche Durchgang nicht jeden Tag eine Stunde später beginnt. */
    private const ROUND_SECONDS = 82800;
    private const MAX_ROWS = 200;

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly LinkSources $sources;
    private readonly string $checks;
    private readonly string $findings;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->sources = new LinkSources($this->db);
        $this->checks = $this->db->getPrefix() . 'accessibility_checks';
        $this->findings = $this->db->getPrefix() . 'accessibility_findings';
    }

    public static function isEnabled(): bool
    {
        return OptionStore::getInstance()->get(self::OPTION_ENABLED, '1') !== '0';
    }

    /** Gibt es die Tabellen schon? Vor dem Datenbank-Update auf Schema v35 nicht. */
    public function available(): bool
    {
        return $this->db->tableExists($this->checks) && $this->db->tableExists($this->findings);
    }

    // ── Durchgang ────────────────────────────────────────────────────────────────────────────────────────────────

    /** Stündlicher Cron: angefangenen Durchgang fortsetzen, sonst einmal am Tag einen neuen beginnen. */
    public function runScheduled(): void
    {
        if (!self::isEnabled() || !$this->available()) {
            return;
        }
        $jobs = BatchJobService::getInstance();
        if ($jobs->findActive(self::JOB_TYPE) === null) {
            $latest = $jobs->latest(self::JOB_TYPE);
            $finished = $latest !== null && $latest['status'] === BatchJobService::STATUS_DONE ? strtotime((string) $latest['finished_at']) : false;
            if ($finished !== false && $finished > time() - self::ROUND_SECONDS) {
                return;
            }
        }
        $remaining = CronRunnerService::remainingSeconds();
        $seconds = $remaining === null ? self::CRON_SECONDS : min(self::CRON_SECONDS, $remaining - 2.0);
        if ($seconds >= 1.0) {
            $this->continueRound($seconds);
        }
    }

    /**
     * „Jetzt prüfen“: höchstens 20 Sekunden; ein weiterer Aufruf macht an derselben Stelle weiter.
     *
     * @return array{success: bool, busy: bool, done: bool, job: array<string, mixed>|null} `job` wie BatchJobService::toPublic()
     */
    public function runManually(?int $userId = null, float $seconds = self::MANUAL_SECONDS): array
    {
        if (!$this->available()) {
            return ['success' => false, 'busy' => false, 'done' => false, 'job' => null];
        }
        $job = $this->continueRound(max(0.1, min(self::MANUAL_SECONDS, $seconds)), $userId);
        $jobs = BatchJobService::getInstance();

        return [
            'success' => $job !== null && $job['status'] !== BatchJobService::STATUS_FAILED,
            'busy' => $job === null,
            'done' => ($job['status'] ?? '') === BatchJobService::STATUS_DONE,
            'job' => $job !== null ? $jobs->toPublic($job) : null,
        ];
    }

    /**
     * Stand des laufenden oder letzten Durchgangs.
     *
     * @return array<string, mixed>|null wie BatchJobService::toPublic()
     */
    public function progress(): ?array
    {
        $jobs = BatchJobService::getInstance();
        $job = $jobs->latest(self::JOB_TYPE);

        return $job !== null ? $jobs->toPublic($job) : null;
    }

    /** @return array<string, mixed>|null Auftrag nach diesem Teillauf; null, wenn gerade ein anderer Lauf prüft */
    private function continueRound(float $seconds, ?int $userId = null): ?array
    {
        $deadline = microtime(true) + $seconds;
        $lock = substr('365cms_a11y_' . hash('sha256', DB_NAME . $this->db->getPrefix()), 0, 60);
        if ((int) $this->db->get_var('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            return null;
        }
        try {
            $jobs = BatchJobService::getInstance();
            $types = array_keys(self::TYPES);
            $job = $jobs->start(self::JOB_TYPE, '', $this->countSources(), ['type' => $types[0], 'after_id' => 0], $userId)['job'];
            do {
                $job = $jobs->step((int) $job['id'], fn (array $current): array => $this->step($current, $deadline));
                if (!empty($job['busy'])) {
                    // Die Sperre eines abgebrochenen Schritts gilt noch.
                    return null;
                }
            } while (in_array($job['status'], [BatchJobService::STATUS_PENDING, BatchJobService::STATUS_RUNNING], true) && microtime(true) < $deadline);

            return $job;
        } finally {
            $this->db->get_var('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * Ein Schritt: höchstens 50 Inhalte einer Art.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function step(array $job, float $deadline): array
    {
        $types = array_keys(self::TYPES);
        $type = (string) ($job['state']['type'] ?? '');
        $position = array_search($type, $types, true);
        if ($position === false) {
            [$position, $type] = [0, $types[0]];
        }
        $afterId = max(0, (int) ($job['state']['after_id'] ?? 0));
        $result = ['processed' => 0, 'failed' => 0, 'errors' => [], 'done' => false];
        $ids = $this->sources->ids($type, $afterId, self::STEP_SIZE);
        foreach ($ids as $id) {
            try {
                $failed = $this->checkSource($type, $id, false, true)['failed'] > 0;
            } catch (\Throwable $e) {
                if (Database::isConnectionFailure($e)) {
                    throw $e;
                }
                $failed = true;
                Logger::instance()->withChannel('accessibility')->warning('Ein Inhalt ließ sich nicht auf Barrieren prüfen.', ['type' => $type, 'id' => $id, 'exception' => $e->getMessage()]);
            }
            $afterId = $id;
            $result['processed']++;
            if ($failed) {
                $result['failed']++;
                $result['errors'][] = LinkSources::label($type) . ' ' . $id . ' ließ sich nicht prüfen.';
            }
            if (microtime(true) >= $deadline) {
                break;
            }
        }
        if (count($ids) < self::STEP_SIZE && ($ids === [] || $afterId === end($ids))) {
            $this->removeVanished($type);
            $afterId = 0;
            if (isset($types[$position + 1])) {
                $type = $types[$position + 1];
            } else {
                $this->db->execute("DELETE FROM {$this->checks} WHERE source_type NOT IN (" . implode(', ', array_fill(0, count($types), '?')) . ')', $types);
                $result['done'] = true;
            }
        }
        $result['state'] = ['type' => $type, 'after_id' => $afterId];

        return $result;
    }

    private function countSources(): int
    {
        $total = 0;
        foreach (array_keys(self::TYPES) as $type) {
            [, $table, $condition] = LinkSources::TYPES[$type];
            if ($this->db->tableExists($this->db->getPrefix() . $table)) {
                $total += (int) $this->db->get_var('SELECT COUNT(*) FROM ' . $this->db->getPrefix() . $table . ' WHERE ' . $condition);
            }
        }

        return $total;
    }

    private function removeVanished(string $type): void
    {
        [, $table, $condition] = LinkSources::TYPES[$type];
        $table = $this->db->getPrefix() . $table;
        if ($this->db->tableExists($table)) {
            $this->db->execute("DELETE FROM {$this->checks} WHERE source_type = ? AND source_id NOT IN (SELECT id FROM {$table} WHERE {$condition})", [$type]);
        }
    }

    // ── Einzelner Inhalt ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Alle Sprachfassungen eines Inhalts prüfen und das Ergebnis speichern.
     *
     * @param bool $force auch unveränderte Fassungen neu prüfen
     * @param bool $publishedOnly nur Veröffentlichtes prüfen; bei anderen Fassungen wird nur der Status nachgeführt
     * @return array{checked: int, unchanged: int, failed: int}
     */
    public function checkSource(string $type, int $id, bool $force = false, bool $publishedOnly = false): array
    {
        $count = ['checked' => 0, 'unchanged' => 0, 'failed' => 0];
        if (!isset(self::TYPES[$type]) || $id <= 0 || !$this->available()) {
            return $count;
        }
        $source = $this->sources->load($type, $id);
        if ($source === null) {
            $this->removeSource($type, $id);

            return $count;
        }
        $known = [];
        foreach ($this->db->execute("SELECT * FROM {$this->checks} WHERE source_type = ? AND source_id = ?", [$type, $id])->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $known[(string) $row['locale']] = $row;
        }
        foreach ($this->versions($type, $id, $source) as $locale => $version) {
            $locale = (string) $locale;
            $row = $known[$locale] ?? null;
            unset($known[$locale]);
            $now = date('Y-m-d H:i:s');
            $hash = sha1((string) json_encode($version['fields'], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
            $recent = $row !== null && $row['content_hash'] === $hash && strtotime((string) $row['checked_at']) > time() - self::RECHECK_SECONDS;
            $broken = $recent && (int) $row['rules_version'] === 0;
            $skip = $publishedOnly && $version['status'] !== self::PUBLISHED;
            if ($skip && $row === null) {
                continue;
            }
            if ($skip || (!$force && ($broken || ($recent && (int) $row['rules_version'] === AccessibilityRules::VERSION)))) {
                $this->db->execute(
                    "UPDATE {$this->checks} SET source_title = ?, source_status = ?, seen_at = ? WHERE id = ?",
                    [$source['title'], $version['status'], $now, (int) $row['id']]
                );
                $count[$broken && !$skip ? 'failed' : 'unchanged']++;

                continue;
            }
            // Erst vormerken: Stirbt der Prozess an diesem Inhalt, steht hier Version 0.
            $this->db->execute(
                "INSERT INTO {$this->checks} (source_type, source_id, locale, source_title, source_status, content_hash, rules_version, checked_at, seen_at)
                 VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)
                 ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), source_title = VALUES(source_title), source_status = VALUES(source_status),
                    content_hash = VALUES(content_hash), rules_version = 0, checked_at = VALUES(checked_at), seen_at = VALUES(seen_at)",
                [$type, $id, $locale, $source['title'], $version['status'], $hash, $now, $now]
            );
            $checkId = (int) $this->db->lastInsertId();
            $result = $this->evaluate($type, $locale, $version['fields']);
            $this->store($checkId, $result);
            $count['checked']++;
            try {
                Hooks::doAction('cms_accessibility_checked', $type, $id, $locale, [
                    'status' => $version['status'],
                    'errors' => $result->errors(),
                    'hints' => $result->hints(),
                    'unchecked' => $result->uncheckedBlocks(),
                    'truncated' => $result->truncated,
                    'findings' => array_map(static fn (Finding $finding): array => $finding->toArray(), $result->findings),
                ]);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('accessibility')->warning('Ein Hook nach der Prüfung auf Barrieren schlug fehl.', ['type' => $type, 'id' => $id, 'exception' => $e->getMessage()]);
            }
        }
        foreach ($known as $row) {
            $this->db->execute("DELETE FROM {$this->checks} WHERE id = ?", [(int) $row['id']]);
        }

        return $count;
    }

    /** Ergebnis eines gelöschten Inhalts entfernen. */
    public function removeSource(string $type, int $id): void
    {
        if ($this->available()) {
            $this->db->execute("DELETE FROM {$this->checks} WHERE source_type = ? AND source_id = ?", [$type, $id]);
        }
    }

    /**
     * Ungespeicherten Stand prüfen, etwa aus dem Editor. Gespeichert wird nichts; was für diesen Inhalt schon bekannt ist, trägt seine
     * Nummer und den Grund, aus dem es ausgeblendet ist.
     *
     * @param int $id 0 = noch nicht gespeicherter Inhalt
     * @param array<string, string|list<string>> $fields logischer Name aus TYPES => Inhalt
     * @return array{errors: int, hints: int, ignored: int, unchecked: int, unchecked_types: array<string, int>, truncated: bool, findings: list<array<string, mixed>>}
     */
    public function preview(string $type, int $id, string $locale, array $fields): array
    {
        $values = [];
        foreach ($fields as $field => $contents) {
            foreach ((array) $contents as $content) {
                $values[] = [$field, $content];
            }
        }
        $result = $this->evaluate($type, $locale, $values);
        $known = [];
        if ($id > 0 && $this->available()) {
            foreach ($this->db->execute(
                "SELECT f.id, f.fingerprint, f.ignored_at, f.ignore_reason FROM {$this->findings} f INNER JOIN {$this->checks} c ON c.id = f.check_id WHERE c.source_type = ? AND c.source_id = ? AND c.locale = ?",
                [$type, $id, $locale]
            )->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $known[(string) $row['fingerprint']] = $row;
            }
        }
        $findings = [];
        $ignored = [AccessibilityRules::ERROR => 0, AccessibilityRules::HINT => 0];
        foreach ($result->findings as $finding) {
            $row = $known[$finding->fingerprint] ?? null;
            $isIgnored = $row !== null && $row['ignored_at'] !== null;
            if ($isIgnored) {
                $ignored[$finding->severity()]++;
            }
            $findings[] = $finding->toArray() + ['id' => $row !== null ? (int) $row['id'] : null, 'ignored' => $isIgnored, 'ignore_reason' => $isIgnored ? (string) $row['ignore_reason'] : ''];
        }

        return [
            'errors' => $result->errors() - $ignored[AccessibilityRules::ERROR],
            'hints' => $result->hints() - $ignored[AccessibilityRules::HINT],
            'ignored' => array_sum($ignored),
            'unchecked' => $result->uncheckedBlocks(),
            'unchecked_types' => $result->unchecked,
            'truncated' => $result->truncated,
            'findings' => $findings,
        ];
    }

    /** @param list<array{string, string}> $fields Name und Inhalt */
    private function evaluate(string $type, string $locale, array $fields): CheckResult
    {
        $checker = new AccessibilityChecker();
        $result = new CheckResult();
        foreach ($fields as [$field, $content]) {
            $level = $field === 'content' && in_array($type, self::BELOW_TITLE, true) ? 1 : 0;
            // Eigene Felder und die deutsche Beschreibung eines Downloads gibt die Website als fertiges HTML aus.
            $isHtml = $field === 'custom_fields' || ($type === 'download' && $locale === 'de');
            $result = $result->with($isHtml ? $checker->checkHtml($content, $locale, $field, $level) : $checker->check($content, $locale, $field, $level));
        }

        return $result;
    }

    private function store(int $checkId, CheckResult $result): void
    {
        $now = date('Y-m-d H:i:s');
        foreach (array_chunk($result->findings, 50) as $chunk) {
            $params = [];
            foreach ($chunk as $finding) {
                array_push($params, $checkId, $finding->rule, $finding->severity(), $finding->fingerprint, $finding->field, $finding->blockIndex, $finding->excerpt, $now);
            }
            $this->db->execute(
                "INSERT INTO {$this->findings} (check_id, rule_key, severity, fingerprint, field, block_index, excerpt, first_seen_at) VALUES "
                . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?)'))
                . ' ON DUPLICATE KEY UPDATE severity = VALUES(severity), block_index = VALUES(block_index), excerpt = VALUES(excerpt)',
                $params
            );
        }
        $prints = array_map(static fn (Finding $finding): string => $finding->fingerprint, $result->findings);
        $this->db->execute(
            "DELETE FROM {$this->findings} WHERE check_id = ?" . ($prints !== [] ? ' AND fingerprint NOT IN (' . implode(', ', array_fill(0, count($prints), '?')) . ')' : ''),
            [$checkId, ...$prints]
        );
        $this->db->execute("UPDATE {$this->checks} SET rules_version = ?, unchecked_blocks = ? WHERE id = ?", [AccessibilityRules::VERSION, $result->uncheckedBlocks(), $checkId]);
        $this->recount($checkId);
    }

    /** Zähler ohne die ausgeblendeten Funde. */
    private function recount(int $checkId): void
    {
        $this->db->execute(
            "UPDATE {$this->checks} SET
                error_count = (SELECT COUNT(*) FROM {$this->findings} f WHERE f.check_id = ? AND f.severity = ? AND f.ignored_at IS NULL),
                hint_count = (SELECT COUNT(*) FROM {$this->findings} f WHERE f.check_id = ? AND f.severity = ? AND f.ignored_at IS NULL)
             WHERE id = ?",
            [$checkId, AccessibilityRules::ERROR, $checkId, AccessibilityRules::HINT, $checkId]
        );
    }

    /**
     * Sprachfassungen mit Status und Feldern. Weitere Sprachen sind nur öffentlich, wenn auch der Inhalt selbst es ist; abgeschaltete
     * Sprachen zählen nicht.
     *
     * @param array{title: string, status: string, edit_url: string, parts: list<array<string, string>>} $source
     * @return array<string, array{status: string, fields: list<array{string, string}>}>
     */
    private function versions(string $type, int $id, array $source): array
    {
        $status = $type === 'reusable_block' && $source['status'] === 'active' ? self::PUBLISHED : $source['status'];
        if ($status === self::PUBLISHED && !$this->isVisible($type, $id)) {
            $status = self::HIDDEN;
        }
        $versions = [];
        foreach ($source['parts'] as $part) {
            // Die englischen Spalten heißen wie die deutschen mit der Sprache am Ende.
            $field = self::TYPES[$type][(string) preg_replace('/_en$/', '', $part['field'])] ?? null;
            $locale = $part['locale'] !== '' ? $part['locale'] : 'de';
            // Eigene Felder zählen nur, soweit sie formatierten Text enthalten.
            if ($field === null || ($field === 'custom_fields' && !str_contains($part['value'], '<'))
                || !in_array($locale, ['de', 'en', ...LocaleRegistry::additional()], true)) {
                continue;
            }
            $own = $part['status'] ?? self::PUBLISHED;
            $versions[$locale] ??= ['status' => $status === self::PUBLISHED ? $own : $status, 'fields' => []];
            $versions[$locale]['fields'][] = [$field, $part['value']];
        }

        return $versions;
    }

    /** Zeigt die Website einen veröffentlichten Inhalt schon und noch? */
    private function isVisible(string $type, int $id): bool
    {
        $prefix = $this->db->getPrefix();
        $sql = match ($type) {
            'post' => "SELECT COUNT(*) FROM {$prefix}posts p WHERE p.id = ? AND (p.published_at IS NULL OR p.published_at <= ?)",
            'content_entry' => "SELECT COUNT(*) FROM {$prefix}content_entries e INNER JOIN {$prefix}content_types t ON t.id = e.content_type_id AND t.is_active = 1 WHERE e.id = ? AND (e.published_at IS NULL OR e.published_at <= ?)",
            default => '',
        };

        return $sql === '' || (int) $this->db->get_var($sql, [$id, date('Y-m-d H:i:s')]) > 0;
    }

    // ── Auswertung ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Zähler der veröffentlichten Fassungen.
     *
     * @return array{contents: int, affected: int, errors: int, hints: int, ignored: int, unchecked_blocks: int, failed: int, last_checked: string, rules: array<string, int>}
     *         `affected` = Fassungen mit offenen Funden, `failed` = nicht prüfbare Fassungen, `rules` = offene Funde je Regel
     */
    public function summary(AccessibilityScope $scope): array
    {
        $empty = ['contents' => 0, 'affected' => 0, 'errors' => 0, 'hints' => 0, 'ignored' => 0, 'unchecked_blocks' => 0, 'failed' => 0, 'last_checked' => '', 'rules' => []];
        if ($scope->isEmpty() || !$this->available()) {
            return $empty;
        }
        $params = [self::PUBLISHED, ...$scope->params];
        $row = $this->db->execute(
            "SELECT COUNT(*) AS contents, SUM(c.error_count + c.hint_count > 0) AS affected, SUM(c.error_count) AS errors, SUM(c.hint_count) AS hints,
                    SUM(c.unchecked_blocks) AS unchecked_blocks, SUM(c.rules_version = 0) AS failed, MAX(c.checked_at) AS last_checked
             FROM {$this->checks} c WHERE c.source_status = ? AND {$scope->sql}",
            $params
        )->fetch(\PDO::FETCH_ASSOC) ?: [];
        $summary = $empty;
        foreach (['contents', 'affected', 'errors', 'hints', 'unchecked_blocks', 'failed'] as $key) {
            $summary[$key] = (int) ($row[$key] ?? 0);
        }
        $summary['last_checked'] = (string) ($row['last_checked'] ?? '');
        foreach ($this->db->execute(
            "SELECT f.rule_key, SUM(f.ignored_at IS NULL) AS open_count, SUM(f.ignored_at IS NOT NULL) AS ignored_count
             FROM {$this->findings} f INNER JOIN {$this->checks} c ON c.id = f.check_id WHERE c.source_status = ? AND {$scope->sql} GROUP BY f.rule_key",
            $params
        )->fetchAll(\PDO::FETCH_ASSOC) as $rule) {
            $summary['ignored'] += (int) $rule['ignored_count'];
            if ((int) $rule['open_count'] > 0) {
                $summary['rules'][(string) $rule['rule_key']] = (int) $rule['open_count'];
            }
        }
        $summary['rules'] = array_intersect_key(array_replace(AccessibilityRules::SEVERITIES, $summary['rules']), $summary['rules']);

        return $summary;
    }

    /**
     * Veröffentlichte Fassungen, die meisten Fehler zuerst.
     *
     * @param array{type?: string, locale?: string, rule?: string, severity?: string, search?: string, state?: string, check?: int} $filter `check` = nur diese Fassung; `state`:
     *        `open` (Standard) = mit offenen Funden, `ignored` = mit ausgeblendeten, `unchecked` = mit nicht geprüften Blöcken oder nicht prüfbar, `all`
     * @return array{total: int, rows: list<array{check_id: int, type: string, type_label: string, id: int, locale: string, title: string, edit_url: string, errors: int, hints: int, ignored: int, unchecked_blocks: int, failed: bool, checked_at: string}>}
     */
    public function contents(AccessibilityScope $scope, array $filter = [], int $limit = 50, int $offset = 0): array
    {
        if ($scope->isEmpty() || !$this->available()) {
            return ['total' => 0, 'rows' => []];
        }
        $where = ['c.source_status = ?', $scope->sql];
        $params = [self::PUBLISHED, ...$scope->params];
        foreach (['type' => 'c.source_type', 'locale' => 'c.locale'] as $key => $column) {
            if (($filter[$key] ?? '') !== '') {
                $where[] = $column . ' = ?';
                $params[] = (string) $filter[$key];
            }
        }
        if (($filter['check'] ?? 0) > 0) {
            $where[] = 'c.id = ?';
            $params[] = (int) $filter['check'];
        }
        if (trim($filter['search'] ?? '') !== '') {
            $where[] = 'c.source_title LIKE ?';
            $params[] = '%' . addcslashes(trim($filter['search']), '%_\\') . '%';
        }
        $state = $filter['state'] ?? 'open';
        $finding = [];
        $findingParams = [];
        foreach (['rule' => 'f.rule_key', 'severity' => 'f.severity'] as $key => $column) {
            if (($filter[$key] ?? '') !== '') {
                $finding[] = $column . ' = ?';
                $findingParams[] = (string) $filter[$key];
            }
        }
        if ($state === 'unchecked') {
            $where[] = '(c.unchecked_blocks > 0 OR c.rules_version = 0)';
        } elseif ($state !== 'all') {
            $finding[] = $state === 'ignored' ? 'f.ignored_at IS NOT NULL' : 'f.ignored_at IS NULL';
        }
        if ($finding !== []) {
            $where[] = "EXISTS (SELECT 1 FROM {$this->findings} f WHERE f.check_id = c.id AND " . implode(' AND ', $finding) . ')';
            $params = [...$params, ...$findingParams];
        }
        $condition = implode(' AND ', $where);
        $limit = max(1, min(self::MAX_ROWS, $limit));
        $offset = max(0, $offset);
        $rows = [];
        foreach ($this->db->execute(
            "SELECT c.*, (SELECT COUNT(*) FROM {$this->findings} i WHERE i.check_id = c.id AND i.ignored_at IS NOT NULL) AS ignored_count
             FROM {$this->checks} c WHERE {$condition} ORDER BY c.error_count DESC, c.hint_count DESC, c.id DESC LIMIT {$limit} OFFSET {$offset}",
            $params
        )->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = self::contentRow($row);
        }

        return ['total' => (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->checks} c WHERE {$condition}", $params), 'rows' => $rows];
    }

    /**
     * Funde einer Fassung in der Reihenfolge des Inhalts.
     *
     * @return list<array{id: int, rule: string, severity: string, label: string, help: string, field: string, block_index: ?int, excerpt: string, first_seen_at: string, ignored: bool, ignored_at: string, ignored_by: ?int, ignore_reason: string}>
     */
    public function findings(int $checkId, bool $withIgnored = false): array
    {
        if (!$this->available()) {
            return [];
        }
        $list = [];
        foreach ($this->db->execute(
            "SELECT * FROM {$this->findings} WHERE check_id = ?" . ($withIgnored ? '' : ' AND ignored_at IS NULL') . ' ORDER BY block_index IS NULL, block_index, id',
            [$checkId]
        )->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $list[] = [
                'id' => (int) $row['id'],
                'rule' => (string) $row['rule_key'],
                'severity' => (string) $row['severity'],
                'label' => AccessibilityRules::label((string) $row['rule_key']),
                'help' => AccessibilityRules::help((string) $row['rule_key']),
                'field' => (string) $row['field'],
                'block_index' => $row['block_index'] !== null ? (int) $row['block_index'] : null,
                'excerpt' => (string) $row['excerpt'],
                'first_seen_at' => (string) $row['first_seen_at'],
                'ignored' => $row['ignored_at'] !== null,
                'ignored_at' => (string) ($row['ignored_at'] ?? ''),
                'ignored_by' => $row['ignored_by'] !== null ? (int) $row['ignored_by'] : null,
                'ignore_reason' => (string) $row['ignore_reason'],
            ];
        }

        return $list;
    }

    /** Alle Ergebnisse eines Inhalts, auch von Entwürfen, je Sprache. @return array<string, array<string, mixed>> Zeile wie in contents(), dazu `status` */
    public function checksOf(string $type, int $id): array
    {
        $rows = [];
        if ($this->available()) {
            foreach ($this->db->execute(
                "SELECT c.*, (SELECT COUNT(*) FROM {$this->findings} i WHERE i.check_id = c.id AND i.ignored_at IS NOT NULL) AS ignored_count FROM {$this->checks} c WHERE c.source_type = ? AND c.source_id = ? ORDER BY c.locale",
                [$type, $id]
            )->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $rows[(string) $row['locale']] = self::contentRow($row) + ['status' => (string) $row['source_status']];
            }
        }

        return $rows;
    }

    // ── Ausblenden ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Fund ausblenden. Er bleibt es, solange die Stelle dieselbe ist, auch wenn der Block umzieht.
     *
     * @param AccessibilityScope $scope Ein Fund in einem Inhalt außerhalb davon gilt als nicht vorhanden
     * @param string $reason einer aus AccessibilityRules::IGNORE_REASONS
     */
    public function ignore(int $findingId, string $reason, int $userId, AccessibilityScope $scope): bool
    {
        if (!in_array($reason, AccessibilityRules::IGNORE_REASONS, true)) {
            return false;
        }

        return $this->mark($findingId, $scope, date('Y-m-d H:i:s'), $userId > 0 ? $userId : null, $reason);
    }

    /** Ausgeblendeten Fund wieder anzeigen. */
    public function restore(int $findingId, AccessibilityScope $scope): bool
    {
        return $this->mark($findingId, $scope, null, null, '');
    }

    private function mark(int $findingId, AccessibilityScope $scope, ?string $at, ?int $userId, string $reason): bool
    {
        if ($scope->isEmpty() || !$this->available()) {
            return false;
        }
        $checkId = (int) $this->db->get_var(
            "SELECT c.id FROM {$this->findings} f INNER JOIN {$this->checks} c ON c.id = f.check_id WHERE f.id = ? AND {$scope->sql}",
            [$findingId, ...$scope->params]
        );
        if ($checkId <= 0) {
            return false;
        }
        $this->db->execute("UPDATE {$this->findings} SET ignored_at = ?, ignored_by = ?, ignore_reason = ? WHERE id = ?", [$at, $userId, $reason, $findingId]);
        $this->recount($checkId);

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{check_id: int, type: string, type_label: string, id: int, locale: string, title: string, edit_url: string, errors: int, hints: int, ignored: int, unchecked_blocks: int, failed: bool, checked_at: string}
     */
    private static function contentRow(array $row): array
    {
        return [
            'check_id' => (int) $row['id'],
            'type' => (string) $row['source_type'],
            'type_label' => LinkSources::label((string) $row['source_type']),
            'id' => (int) $row['source_id'],
            'locale' => (string) $row['locale'],
            'title' => (string) $row['source_title'],
            'edit_url' => LinkSources::editUrl((string) $row['source_type'], (int) $row['source_id']),
            'errors' => (int) $row['error_count'],
            'hints' => (int) $row['hint_count'],
            'ignored' => (int) $row['ignored_count'],
            'unchecked_blocks' => (int) $row['unchecked_blocks'],
            'failed' => (int) $row['rules_version'] === 0,
            'checked_at' => (string) $row['checked_at'],
        ];
    }
}
