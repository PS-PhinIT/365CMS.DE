<?php
/**
 * Broken Link Checker (4.4.0, V44-15): Links sammeln, Ziele prüfen, Befunde für den Adminbereich.
 *
 * Eigene Ziele prüft `InternalLinkResolver` ohne HTTP; das Ergebnis gilt sofort. Fremde Ziele prüft `ExternalLinkProbe` nur nach
 * Freigabe (Standard aus) und in kleinen Schritten; defekt heißt erst, was in mindestens 24 Stunden dreimal fehlschlug.
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

use CMS\Database;
use CMS\Logger;
use CMS\Services\OptionStore;
use CMS\Services\SettingsService;
use CMS\Services\SiteTableService;

if (!defined('ABSPATH')) {
    exit;
}

final class LinkCheckService
{
    public const NEW = 'new';
    public const OK = 'ok';
    public const REDIRECT = 'redirect';
    public const SUSPECT = 'suspect';
    public const BROKEN = 'broken';
    public const UNVERIFIABLE = 'unverifiable';

    /** Schalter der stündlichen Prüfung; hieß schon beim früheren Bericht so. */
    public const OPTION_ENABLED = 'seo_technical_broken_link_scan';
    public const OPTION_EXTERNAL = 'seo_link_check_external';

    public const FAILURES_UNTIL_BROKEN = 3;
    public const HOURS_UNTIL_BROKEN = 24;

    private const SETTINGS_GROUP = 'seo_broken_links';
    private const STATE_KEY = 'state';
    private const CRON_SECONDS = 12.0;
    private const MANUAL_SECONDS = 20.0;
    private const EXTERNAL_PER_RUN = 40;
    private const EXTERNAL_SECONDS = 25.0;
    private const HOST_GAP_SECONDS = 3.0;
    private const RECHECK_HOURS = [self::OK => 168, self::REDIRECT => 168, self::SUSPECT => 12, self::BROKEN => 24, self::UNVERIFIABLE => 336];

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly LinkSources $sources;
    private readonly string $targets;
    private readonly string $usages;
    private ?InternalLinkResolver $resolver = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(?Database $db = null, private readonly ?ExternalLinkProbe $probe = null)
    {
        $this->db = $db ?? Database::instance();
        $this->sources = new LinkSources($this->db);
        $this->targets = $this->db->getPrefix() . 'link_targets';
        $this->usages = $this->db->getPrefix() . 'link_usages';
    }

    public static function isEnabled(): bool
    {
        return OptionStore::getInstance()->get(self::OPTION_ENABLED, '1') !== '0';
    }

    public static function isExternalEnabled(): bool
    {
        return OptionStore::getInstance()->get(self::OPTION_EXTERNAL, '0') === '1';
    }

    /** Stündlicher Cron: angefangenen Durchgang fortsetzen, sonst täglich einen neuen beginnen; danach fremde Ziele. */
    public function runScheduled(): void
    {
        if (!self::isEnabled()) {
            return;
        }
        $this->locked(function (): void {
            $state = $this->state();
            if ($state['type'] !== '' || $state['finished_at'] === '' || strtotime($state['finished_at']) < time() - 23 * 3600) {
                $this->continueRound(self::CRON_SECONDS);
            }
            if (self::isExternalEnabled()) {
                $this->checkExternal(self::EXTERNAL_PER_RUN, self::EXTERNAL_SECONDS);
            }
        });
    }

    /** @return array{success: bool, message?: string, error?: string} */
    public function runManually(): array
    {
        $done = false;
        $ran = $this->locked(function () use (&$done): void {
            $done = $this->continueRound(self::MANUAL_SECONDS);
        });
        if (!$ran) {
            return ['success' => false, 'error' => 'Es läuft schon eine Prüfung. Bitte in einer Minute noch einmal versuchen.'];
        }
        if (!$done) {
            return ['success' => true, 'message' => 'Ein Teil der Inhalte ist geprüft. „Jetzt prüfen“ macht an dieser Stelle weiter, sonst übernimmt der stündliche Cron den Rest.'];
        }
        $broken = $this->counts()[self::BROKEN];

        return ['success' => true, 'message' => 'Alle Inhalte sind geprüft. ' . match ($broken) {
            0 => 'Es gibt keine defekten Links.',
            1 => 'Ein Ziel ist defekt.',
            default => sprintf('%d Ziele sind defekt.', $broken),
        } . (self::isExternalEnabled() ? ' Fremde Adressen prüft der Cron nach und nach.' : '')];
    }

    /**
     * Setzt den Durchgang fort oder beginnt einen neuen.
     *
     * @return bool true = Durchgang abgeschlossen
     */
    public function continueRound(float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        $this->migrateIgnoredPaths();
        $types = array_keys(LinkSources::TYPES);
        $state = $this->state();
        if ($state['type'] === '' || !in_array($state['type'], $types, true)) {
            $state = ['type' => $types[0], 'after_id' => 0, 'started_at' => date('Y-m-d H:i:s'), 'round' => $state['round'] + 1] + $state;
            // Eigene Ziele jedes Mal neu bewerten: Eine Seite kann inzwischen erschienen oder gelöscht sein.
            $this->db->execute("UPDATE {$this->targets} SET next_check_at = NULL WHERE kind <> ?", [LinkTarget::EXTERNAL]);
        }

        for ($index = (int) array_search($state['type'], $types, true); $index < count($types); $index++) {
            if ($types[$index] !== $state['type']) {
                $state['type'] = $types[$index];
                $state['after_id'] = 0;
            }
            while (($ids = $this->sources->ids($state['type'], $state['after_id'], 100)) !== []) {
                foreach ($ids as $id) {
                    $this->indexSource($state['type'], $id);
                    $state['after_id'] = $id;
                    if (microtime(true) >= $deadline) {
                        $this->saveState($state);

                        return false;
                    }
                }
            }
            $this->removeVanishedSources($state['type']);
        }

        // Eigene Ziele zum Schluss: So sind alle Inhalte erfasst, bevor ein Urteil fällt.
        while (($rows = $this->db->execute("SELECT * FROM {$this->targets} WHERE kind <> ? AND (checked_at IS NULL OR next_check_at IS NULL) LIMIT 200", [LinkTarget::EXTERNAL])->fetchAll(\PDO::FETCH_ASSOC)) !== []) {
            foreach ($rows as $row) {
                $this->checkInternal($row);
            }
            if (microtime(true) >= $deadline) {
                $state['type'] = $types[count($types) - 1];
                $state['after_id'] = PHP_INT_MAX;
                $this->saveState($state);

                return false;
            }
        }
        $this->db->execute("DELETE t FROM {$this->targets} t LEFT JOIN {$this->usages} u ON u.target_id = t.id WHERE u.id IS NULL AND t.ignored_at IS NULL");
        $this->saveState(['type' => '', 'after_id' => 0, 'finished_at' => date('Y-m-d H:i:s')] + $state);

        return true;
    }

    /** Links eines Inhalts neu erfassen, auch nach dem Speichern. */
    public function indexSource(string $type, int $id, bool $check = false): void
    {
        $source = $this->sources->load($type, $id);
        if ($source === null) {
            $this->removeSource($type, $id);

            return;
        }

        $found = [];
        foreach ($source['parts'] as $part) {
            LinkSources::walk($part['value'], $part['mode'], static function (string $url, string $text) use (&$found, $part): ?string {
                $target = self::target($url);
                if ($target !== null) {
                    $key = $target->hash() . '|' . $part['locale'];
                    $found[$key] ??= ['target' => $target, 'locale' => $part['locale'], 'text' => '', 'count' => 0];
                    $found[$key]['count']++;
                    $found[$key]['text'] = $found[$key]['text'] !== '' ? $found[$key]['text'] : $text;
                }

                return null;
            });
        }

        $now = date('Y-m-d H:i:s');
        $ids = [];
        $kept = [];
        foreach ($found as $entry) {
            $target = $entry['target'];
            $hash = $target->hash();
            if (!isset($ids[$hash])) {
                $this->db->execute(
                    "INSERT INTO {$this->targets} (url_hash, kind, url, host, created_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
                    [$hash, $target->kind, $target->url, mb_substr($target->host, 0, 255), $now]
                );
                $ids[$hash] = (int) $this->db->lastInsertId();
            }
            $kept[] = $ids[$hash] . '|' . $entry['locale'];
            $this->db->execute(
                "INSERT INTO {$this->usages} (target_id, source_type, source_id, locale, source_title, source_status, edit_url, link_text, occurrences, seen_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE source_title = VALUES(source_title), source_status = VALUES(source_status), edit_url = VALUES(edit_url),
                    link_text = VALUES(link_text), occurrences = VALUES(occurrences), seen_at = VALUES(seen_at)",
                [$ids[$hash], $type, $id, $entry['locale'], $source['title'], $source['status'], $source['edit_url'], mb_substr($entry['text'], 0, 190), min(65535, $entry['count']), $now]
            );
        }
        $stale = [];
        foreach ($this->db->execute("SELECT id, target_id, locale FROM {$this->usages} WHERE source_type = ? AND source_id = ?", [$type, $id])->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!in_array($row['target_id'] . '|' . $row['locale'], $kept, true)) {
                $stale[] = (int) $row['id'];
            }
        }
        foreach (array_chunk($stale, 500) as $chunk) {
            $this->db->execute("DELETE FROM {$this->usages} WHERE id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk);
        }

        if ($check) {
            foreach ($ids as $targetId) {
                $row = $this->find($targetId);
                if ($row !== null && $row['kind'] !== LinkTarget::EXTERNAL) {
                    $this->checkInternal($row);
                }
            }
        }
    }

    public function removeSource(string $type, int $id): void
    {
        $this->db->execute("DELETE FROM {$this->usages} WHERE source_type = ? AND source_id = ?", [$type, $id]);
    }

    /** @return int Anzahl der abgerufenen Adressen */
    public function checkExternal(int $limit, float $seconds): int
    {
        $deadline = microtime(true) + $seconds;
        $rows = $this->db->execute(
            "SELECT * FROM {$this->targets} t WHERE kind = ? AND ignored_at IS NULL AND (next_check_at IS NULL OR next_check_at <= ?) AND EXISTS (SELECT 1 FROM {$this->usages} u WHERE u.target_id = t.id) ORDER BY next_check_at IS NOT NULL, next_check_at, id LIMIT 400",
            [LinkTarget::EXTERNAL, date('Y-m-d H:i:s')]
        )->fetchAll(\PDO::FETCH_ASSOC);
        $hosts = [];
        $checked = 0;
        while ($rows !== [] && $checked < $limit && microtime(true) < $deadline) {
            $next = null;
            foreach ($rows as $key => $row) {
                if (!isset($hosts[$row['host']]) || $hosts[$row['host']] <= microtime(true)) {
                    $next = $key;
                    break;
                }
            }
            if ($next === null) {
                // Alle fälligen Adressen liegen auf gerade besuchten Servern: warten, solange die Zeit reicht.
                $wait = min(array_intersect_key($hosts, array_flip(array_column($rows, 'host')))) - microtime(true);
                if (microtime(true) + $wait >= $deadline) {
                    break;
                }
                usleep((int) max(1000, $wait * 1_000_000));
                continue;
            }
            $row = $rows[$next];
            unset($rows[$next]);
            $status = $this->checkExternalTarget($row);
            $checked++;
            $hosts[$row['host']] = microtime(true) + self::HOST_GAP_SECONDS;
            if ($status === 429) {
                // Der Server bittet um Pause: seine übrigen Adressen erst morgen.
                $rows = array_filter($rows, static fn (array $other): bool => $other['host'] !== $row['host']);
                $this->db->execute("UPDATE {$this->targets} SET next_check_at = ? WHERE kind = ? AND host = ? AND (next_check_at IS NULL OR next_check_at < ?)", [$tomorrow = date('Y-m-d H:i:s', time() + 86400), LinkTarget::EXTERNAL, $row['host'], $tomorrow]);
            }
        }

        return $checked;
    }

    /** @return array{success: bool, message?: string, error?: string} */
    public function recheck(int $targetId): array
    {
        $row = $this->find($targetId);
        if ($row === null) {
            return ['success' => false, 'error' => 'Diesen Link gibt es nicht mehr.'];
        }
        if ($row['kind'] === LinkTarget::EXTERNAL) {
            if (!self::isExternalEnabled()) {
                return ['success' => false, 'error' => 'Die Prüfung fremder Adressen ist ausgeschaltet.'];
            }
            $this->checkExternalTarget($row);
        } else {
            $this->checkInternal($row);
        }
        $row = $this->find($targetId) ?? $row;

        return ['success' => true, 'message' => match ($row['status']) {
            self::OK => 'Das Ziel ist erreichbar.',
            self::REDIRECT => 'Das Ziel ist erreichbar, aber dauerhaft umgezogen.',
            self::UNVERIFIABLE => 'Das Ziel lässt sich nicht prüfen: ' . $row['reason'] . '.',
            self::SUSPECT => 'Das Ziel antwortet gerade nicht richtig (' . $row['reason'] . '). Als defekt gilt es erst nach drei Fehlschlägen in mindestens 24 Stunden.',
            default => 'Das Ziel ist weiterhin defekt: ' . $row['reason'] . '.',
        }];
    }

    /** @return array{success: bool, message?: string, error?: string} */
    public function setIgnored(int $targetId, bool $ignored): array
    {
        if ($this->find($targetId) === null) {
            return ['success' => false, 'error' => 'Diesen Link gibt es nicht mehr.'];
        }
        $this->db->execute("UPDATE {$this->targets} SET ignored_at = ? WHERE id = ?", [$ignored ? date('Y-m-d H:i:s') : null, $targetId]);

        return ['success' => true, 'message' => $ignored ? 'Das Ziel wird nicht mehr gemeldet.' : 'Das Ziel wird wieder geprüft und gemeldet.'];
    }

    /** @return array<string, mixed>|null */
    public function find(int $targetId): ?array
    {
        $row = $this->db->execute("SELECT * FROM {$this->targets} WHERE id = ?", [$targetId])->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function usages(int $targetId, int $limit = 500): array
    {
        return $this->db->execute("SELECT * FROM {$this->usages} WHERE target_id = ? ORDER BY source_type, source_title, locale LIMIT " . max(1, $limit), [$targetId])->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string, int> Anzahl der Ziele je Stand, dazu `ignored` und `total` */
    public function counts(): array
    {
        $counts = [self::BROKEN => 0, self::SUSPECT => 0, self::REDIRECT => 0, self::UNVERIFIABLE => 0, self::OK => 0, self::NEW => 0, 'ignored' => 0, 'total' => 0];
        $rows = $this->db->execute("SELECT status, ignored_at IS NOT NULL AS ignored, COUNT(*) AS total FROM {$this->targets} t WHERE ignored_at IS NOT NULL OR EXISTS (SELECT 1 FROM {$this->usages} u WHERE u.target_id = t.id) GROUP BY status, ignored_at IS NOT NULL")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $counts[(int) $row['ignored'] === 1 ? 'ignored' : (string) $row['status']] += (int) $row['total'];
            $counts['total'] += (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @param string $filter Stand oder `ignored`
     * @return list<array<string, mixed>> Ziele mit `usage_count` und bis zu drei `usages`
     */
    public function findings(string $filter, int $offset, int $limit): array
    {
        [$where, $params] = $filter === 'ignored'
            ? ['t.ignored_at IS NOT NULL', []]
            : ["t.ignored_at IS NULL AND t.status = ? AND EXISTS (SELECT 1 FROM {$this->usages} u WHERE u.target_id = t.id)", [$filter]];
        $rows = $this->db->execute(
            "SELECT t.*, (SELECT COUNT(*) FROM {$this->usages} u WHERE u.target_id = t.id) AS usage_count
             FROM {$this->targets} t WHERE {$where} ORDER BY t.kind = 'external', usage_count DESC, t.id LIMIT " . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset),
            $params
        )->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$row) {
            $row['usages'] = $this->usages((int) $row['id'], 3);
        }

        return $rows;
    }

    /** @return array{type: string, after_id: int, started_at: string, finished_at: string, round: int} */
    public function state(): array
    {
        $stored = SettingsService::getInstance()->get(self::SETTINGS_GROUP, self::STATE_KEY, []);
        $stored = is_array($stored) ? $stored : [];

        return [
            'type' => (string) ($stored['type'] ?? ''),
            'after_id' => (int) ($stored['after_id'] ?? 0),
            'started_at' => (string) ($stored['started_at'] ?? ''),
            'finished_at' => (string) ($stored['finished_at'] ?? ''),
            'round' => (int) ($stored['round'] ?? 0),
        ];
    }

    public static function target(string $url): ?LinkTarget
    {
        return LinkTarget::parse($url, static fn (string $host): bool => SiteTableService::getInstance()->isHubDomain($host));
    }

    /**
     * Stand eines fremden Ziels nach einem Abruf.
     *
     * @param array<string, mixed> $row bisheriger Stand
     * @param array{result: string, http: int, reason: string, final: string, moved: bool} $probe
     * @return array<string, mixed> neue Spaltenwerte
     */
    public static function externalState(array $row, array $probe, int $now): array
    {
        $failures = 0;
        $firstFailed = null;
        if ($probe['result'] === ExternalLinkProbe::FAILED) {
            $failures = min(65535, (int) ($row['fail_count'] ?? 0) + 1);
            $firstFailed = (string) ($row['first_failed_at'] ?? '') !== '' ? (string) $row['first_failed_at'] : date('Y-m-d H:i:s', $now);
            // Eine Minute Spielraum, weil der Cron nicht auf die Sekunde läuft.
            $status = $failures >= self::FAILURES_UNTIL_BROKEN && strtotime($firstFailed) <= $now - self::HOURS_UNTIL_BROKEN * 3600 + 60 ? self::BROKEN : self::SUSPECT;
        } else {
            $status = match (true) {
                $probe['result'] === ExternalLinkProbe::UNVERIFIABLE => self::UNVERIFIABLE,
                $probe['moved'] => self::REDIRECT,
                default => self::OK,
            };
        }

        return [
            'status' => $status,
            'http_status' => $probe['http'] > 0 ? $probe['http'] : null,
            'reason' => $probe['reason'] !== '' ? $probe['reason'] : null,
            'final_url' => $probe['final'] !== '' ? $probe['final'] : null,
            'fail_count' => $failures,
            'first_failed_at' => $firstFailed,
            'checked_at' => date('Y-m-d H:i:s', $now),
            'next_check_at' => date('Y-m-d H:i:s', $now + self::RECHECK_HOURS[$status] * 3600),
        ];
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $row */
    private function checkExternalTarget(array $row): int
    {
        $probe = ($this->probe ?? new ExternalLinkProbe())->check((string) $row['url']);
        $this->db->update('link_targets', self::externalState($row, $probe, time()), ['id' => (int) $row['id']]);

        return $probe['http'];
    }

    /** @param array<string, mixed> $row */
    private function checkInternal(array $row): void
    {
        $target = LinkTarget::parse((string) $row['url']);
        try {
            $this->resolver ??= new InternalLinkResolver();
            $problem = $target !== null ? $this->resolver->problem($target) : 'Ungültige Adresse';
            $status = $problem === '' ? self::OK : self::BROKEN;
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('seo')->warning('Interner Link konnte nicht geprüft werden.', ['target' => (int) $row['id'], 'exception' => $e->getMessage()]);
            [$problem, $status] = ['Prüfung fehlgeschlagen', self::UNVERIFIABLE];
        }
        $now = date('Y-m-d H:i:s');
        $this->db->update('link_targets', [
            'status' => $status,
            'reason' => $problem !== '' ? $problem : null,
            'first_failed_at' => $status === self::BROKEN ? ($row['first_failed_at'] ?? $now) : null,
            'checked_at' => $now,
            'next_check_at' => date('Y-m-d H:i:s', time() + 86400),
        ], ['id' => (int) $row['id']]);
    }

    /** Fundstellen von Inhalten entfernen, die es nicht mehr gibt oder die im Papierkorb liegen. */
    private function removeVanishedSources(string $type): void
    {
        [, $table, $condition] = LinkSources::TYPES[$type];
        if ($this->db->tableExists($this->db->getPrefix() . $table)) {
            $this->db->execute(
                "DELETE FROM {$this->usages} WHERE source_type = ? AND source_id NOT IN (SELECT id FROM {$this->db->getPrefix()}{$table} WHERE {$condition})",
                [$type]
            );
        }
    }

    /** Ignorierliste des früheren Berichts übernehmen; dessen gespeichertes Ergebnis entfällt. */
    private function migrateIgnoredPaths(): void
    {
        $settings = SettingsService::getInstance();
        $paths = $settings->get(self::SETTINGS_GROUP, 'ignored_paths', null);
        if (!is_array($paths)) {
            return;
        }
        foreach ($paths as $entry) {
            $target = self::target((string) (is_array($entry) ? ($entry['path'] ?? '') : $entry));
            if ($target !== null) {
                $now = date('Y-m-d H:i:s');
                $this->db->execute(
                    "INSERT INTO {$this->targets} (url_hash, kind, url, host, ignored_at, created_at) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE ignored_at = COALESCE(ignored_at, VALUES(ignored_at))",
                    [$target->hash(), $target->kind, $target->url, $target->host, $now, $now]
                );
            }
        }
        $settings->forget(self::SETTINGS_GROUP, 'ignored_paths');
        $settings->forget(self::SETTINGS_GROUP, 'report');
    }

    /** @param array<string, mixed> $state */
    private function saveState(array $state): void
    {
        SettingsService::getInstance()->set(self::SETTINGS_GROUP, self::STATE_KEY, $state);
    }

    /** Nur ein Lauf zur selben Zeit (Cron und „Jetzt prüfen“). */
    private function locked(\Closure $run): bool
    {
        $lock = substr('365cms_links_' . hash('sha256', DB_NAME . $this->db->getPrefix()), 0, 60);
        if ((int) $this->db->get_var('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            return false;
        }
        try {
            $run();
        } finally {
            $this->db->get_var('SELECT RELEASE_LOCK(?)', [$lock]);
        }

        return true;
    }
}
