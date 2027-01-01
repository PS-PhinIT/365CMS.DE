<?php
/**
 * Broken Link Checker (4.4.0, V44-15): Links sammeln, Ziele prüfen, Befunde für den Adminbereich.
 *
 * Eigene Ziele prüft `InternalLinkResolver` ohne HTTP; das Ergebnis gilt sofort. Fremde Ziele prüft `ExternalLinkProbe` nur nach
 * Freigabe (Standard aus) und in kleinen Schritten; defekt heißt erst, was in mindestens 24 Stunden dreimal fehlschlug.
 *
 * Ein Inhalt, der sich nicht lesen lässt, hält den Durchgang nicht auf (4.5.1): Er wird übersprungen und steht mit Art und Nummer
 * im Stand, damit niemand das Ergebnis für vollständig hält.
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
    /** Dauerhaft umgezogen. Bei eigenen Zielen: Der Link führt nur über eine Weiterleitung ans Ziel, `final_url` nennt die heutige Adresse. */
    public const REDIRECT = 'redirect';
    /** Das eigene Ziel öffnet, aber die Adresse nennt eine falsche Sprache, einen falschen Archivpfad oder ein falsches Datum (4.5.1). */
    public const MISMATCH = 'mismatch';
    public const SUSPECT = 'suspect';
    public const BROKEN = 'broken';
    public const UNVERIFIABLE = 'unverifiable';

    /** Schalter der stündlichen Prüfung; hieß schon beim früheren Bericht so. */
    public const OPTION_ENABLED = 'seo_technical_broken_link_scan';
    public const OPTION_EXTERNAL = 'seo_link_check_external';

    public const FAILURES_UNTIL_BROKEN = 3;
    public const HOURS_UNTIL_BROKEN = 24;
    /** Grund eigener Ziele, bei denen das Nachschlagen selbst einen Fehler auslöste. */
    public const CHECK_FAILED = 'Prüfung fehlgeschlagen';

    private const SETTINGS_GROUP = 'seo_broken_links';
    private const STATE_KEY = 'state';
    private const CRON_SECONDS = 12.0;
    private const MANUAL_SECONDS = 20.0;
    /** Anteil eines Teillaufs für neue eigene Ziele, solange noch nicht alle Inhalte erfasst sind. */
    private const NEW_TARGETS_SHARE = 0.25;
    /** Stündliche Zeit für eigene Ziele, die außerhalb eines Durchgangs fällig sind. */
    private const DUE_SECONDS = 4.0;
    private const MAX_SKIPPED = 50;
    private const EXTERNAL_PER_RUN = 40;
    private const EXTERNAL_SECONDS = 25.0;
    /** Pause zwischen zwei Abrufen bei demselben Server. */
    public const HOST_GAP_SECONDS = 3.0;
    private const RECHECK_HOURS = [self::OK => 168, self::REDIRECT => 168, self::SUSPECT => 12, self::BROKEN => 24, self::UNVERIFIABLE => 336];

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly LinkSources $sources;
    private readonly string $targets;
    private readonly string $usages;
    private ?InternalLinkResolver $resolver = null;
    /** Beim letzten Erfassen gescheiterte Links eines Inhalts und der erste Grund. */
    private int $failedLinks = 0;
    private string $failedLinkReason = '';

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

    /**
     * Stündlicher Cron: angefangenen Durchgang fortsetzen, sonst täglich einen neuen beginnen; danach fällige eigene und fremde Ziele.
     * Die Schritte sind einzeln abgesichert: Scheitert einer, laufen die übrigen trotzdem.
     */
    public function runScheduled(): void
    {
        if (!self::isEnabled()) {
            return;
        }
        $this->locked(function (): void {
            $state = $this->state();
            if ($state['type'] !== '' || $state['finished_at'] === '' || strtotime($state['finished_at']) < time() - 23 * 3600) {
                $this->attempt(fn () => $this->continueRound(self::CRON_SECONDS));
            }
            $this->attempt(function (): void {
                $this->checkOwnTargets('(next_check_at IS NULL OR next_check_at <= ?)', [date('Y-m-d H:i:s')], microtime(true) + self::DUE_SECONDS);
                $this->noteRouteErrors();
            });
            if (self::isExternalEnabled()) {
                $this->attempt(fn () => $this->checkExternal(self::EXTERNAL_PER_RUN, self::EXTERNAL_SECONDS));
            }
        });
    }

    /** @return array{success: bool, type?: string, message?: string, error?: string} */
    public function runManually(): array
    {
        $done = false;
        $ran = $this->locked(function () use (&$done): void {
            $done = $this->continueRound(self::MANUAL_SECONDS);
        });
        if (!$ran) {
            return ['success' => false, 'error' => 'Es läuft schon eine Prüfung. Bitte in einer Minute noch einmal versuchen.'];
        }
        $state = $this->state();
        if (!$done) {
            return ['success' => true, 'message' => sprintf('Ein Teil der Inhalte ist geprüft (bisher %d). „Jetzt prüfen“ macht an dieser Stelle weiter%s.', array_sum($state['indexed']), self::isEnabled() ? ', sonst übernimmt der stündliche Cron den Rest' : '')];
        }

        $counts = $this->counts();
        $open = $this->openCounts();
        $skipped = $state['skipped_total'];
        $incomplete = $skipped > 0 || $open['failed'] > 0 || $state['route_errors'];
        $parts = [$skipped > 0 ? 'Der Durchgang ist fertig, aber nicht vollständig.' : 'Alle Inhalte sind geprüft.'];
        if ($counts[self::BROKEN] > 0) {
            $parts[] = $counts[self::BROKEN] === 1 ? 'Ein Ziel ist defekt.' : $counts[self::BROKEN] . ' Ziele sind defekt.';
        } elseif (!$incomplete) {
            $parts[] = 'Unter den eigenen Adressen ist kein defekter Link.';
        }
        if ($skipped > 0) {
            $parts[] = $skipped === 1 ? 'Ein Inhalt ließ sich nicht vollständig lesen, er steht unten auf der Seite.' : $skipped . ' Inhalte ließen sich nicht vollständig lesen, sie stehen unten auf der Seite.';
        }
        if ($open['failed'] > 0) {
            $parts[] = $open['failed'] === 1 ? 'Bei einem eigenen Ziel ist die Prüfung fehlgeschlagen.' : 'Bei ' . $open['failed'] . ' eigenen Zielen ist die Prüfung fehlgeschlagen.';
        }
        if ($state['route_errors']) {
            $parts[] = 'Ein Plugin ist beim Nachschlagen seiner Adressen ausgefallen.';
        }
        if (!self::isExternalEnabled()) {
            $parts[] = match ($open['new_external']) {
                0 => '',
                1 => 'Eine fremde Adresse ist nicht geprüft, weil der Abruf ausgeschaltet ist.',
                default => $open['new_external'] . ' fremde Adressen sind nicht geprüft, weil der Abruf ausgeschaltet ist.',
            };
        } else {
            $parts[] = self::isEnabled() ? 'Fremde Adressen prüft der Cron nach und nach.' : 'Fremde Adressen prüft der Cron erst, wenn auch die tägliche Prüfung eingeschaltet ist.';
        }
        if ($counts['ignored'] > 0) {
            $parts[] = $counts['ignored'] === 1 ? 'Ein Ziel ignorierst du.' : $counts['ignored'] . ' Ziele ignorierst du.';
        }

        return ['success' => true, 'message' => implode(' ', array_filter($parts))] + ($incomplete ? ['type' => 'warning'] : []);
    }

    /**
     * Setzt den Durchgang fort oder beginnt einen neuen.
     *
     * Der Stand wird je Block gespeichert, damit ein abgebrochener Prozess nicht von vorn beginnt. Nach einem Abbruch vermerkt der
     * nächste Lauf im betroffenen Block jeden Inhalt vor der Bearbeitung. Stirbt er wieder, ist der Schuldige bekannt und wird
     * übersprungen. Immer zu vermerken wäre teuer: Jedes Schreiben in `settings` verwirft den Zwischenspeicher aller Einstellungen.
     *
     * @return bool true = Durchgang abgeschlossen
     */
    public function continueRound(float $seconds): bool
    {
        $started = microtime(true);
        $deadline = $started + $seconds;
        $sourceDeadline = $started + $seconds * (1 - self::NEW_TARGETS_SHARE);
        $this->migrateIgnoredPaths();
        $types = array_keys(LinkSources::TYPES);
        $state = $this->state();
        if ($state['type'] === '' || !in_array($state['type'], $types, true)) {
            $state = [
                'type' => $types[0], 'after_id' => 0, 'started_at' => date('Y-m-d H:i:s'), 'round' => $state['round'] + 1,
                'open' => false, 'marked' => '', 'indexed' => [], 'skipped' => [], 'skipped_total' => 0, 'route_errors' => false,
            ] + $state;
            // Eigene Ziele jedes Mal neu bewerten: Eine Seite kann inzwischen erschienen oder gelöscht sein.
            $this->dueInternal();
        }
        $careful = $state['open'];

        for ($index = (int) array_search($state['type'], $types, true); $index < count($types); $index++) {
            $type = $types[$index];
            if ($type !== $state['type']) {
                $state['type'] = $type;
                $state['after_id'] = 0;
            }
            try {
                while (($ids = $this->sources->ids($type, $state['after_id'], 100)) !== []) {
                    $state['open'] = true;
                    $this->saveState($state);
                    foreach ($ids as $id) {
                        $crashed = $state['marked'] === $type . ':' . $id;
                        if ($careful && !$crashed) {
                            $state['marked'] = $type . ':' . $id;
                            $this->saveState($state);
                        }
                        if ($crashed) {
                            $state = $this->skip($state, $type, $id, 'Der Lauf ist bei diesem Inhalt zweimal abgebrochen, vermutlich fehlt Speicher oder Zeit.');
                        } else {
                            $state = $this->indexForRound($state, $type, $id);
                        }
                        $state['after_id'] = $id;
                        if (microtime(true) >= $sourceDeadline) {
                            $state = ['open' => false, 'marked' => ''] + $state;
                            $this->saveState($state);
                            // Neue eigene Ziele nicht bis zum letzten Inhalt liegen lassen: Der kann Tage entfernt sein.
                            $this->checkOwnTargets('checked_at IS NULL', [], $deadline);
                            $this->noteRouteErrors();

                            return false;
                        }
                    }
                    $careful = false;
                    $state = ['open' => false, 'marked' => ''] + $state;
                }
            } catch (\Throwable $e) {
                self::rethrowConnectionFailure($e);
                $state = $this->skip($state, $type, 0, $e->getMessage());
            }
            try {
                $this->sources->removeVanished($type);
            } catch (\Throwable $e) {
                self::rethrowConnectionFailure($e);
                Logger::instance()->withChannel('seo')->warning('Verwaiste Fundstellen konnten nicht entfernt werden.', ['type' => $type, 'exception' => $e->getMessage()]);
            }
        }

        // Alle Inhalte sind erfasst: Ein Abbruch ab hier soll nicht von vorn beginnen.
        $state = ['type' => $types[count($types) - 1], 'after_id' => PHP_INT_MAX, 'open' => false, 'marked' => ''] + $state;
        $this->saveState($state);
        $finished = $this->checkOwnTargets('(checked_at IS NULL OR next_check_at IS NULL)', [], $deadline);
        $state['route_errors'] = $state['route_errors'] || $this->hadRouteErrors();
        if (!$finished) {
            $this->saveState($state);

            return false;
        }
        $this->db->execute("DELETE t FROM {$this->targets} t LEFT JOIN {$this->usages} u ON u.target_id = t.id WHERE u.id IS NULL AND t.ignored_at IS NULL");
        $this->saveState([
            'type' => '', 'after_id' => 0, 'finished_at' => date('Y-m-d H:i:s'),
            'error' => $state['skipped_total'] === 0 ? null : $state['error'],
        ] + $state);

        return true;
    }

    /** Eigene Ziele beim nächsten stündlichen Lauf neu bewerten, etwa weil ein Inhalt erschienen oder verschwunden ist (4.5.1). */
    public function dueInternal(): void
    {
        $this->db->execute("UPDATE {$this->targets} SET next_check_at = NULL WHERE kind <> ? AND next_check_at IS NOT NULL", [LinkTarget::EXTERNAL]);
    }

    /** Links eines Inhalts neu erfassen, auch nach dem Speichern. */
    public function indexSource(string $type, int $id, bool $check = false): void
    {
        $this->failedLinks = 0;
        $this->failedLinkReason = '';
        $source = $this->sources->load($type, $id);
        if ($source === null) {
            $this->removeSource($type, $id);

            return;
        }

        $found = [];
        foreach ($source['parts'] as $part) {
            try {
                LinkSources::walk($part['value'], $part['mode'], function (string $url, string $text) use (&$found, $part): ?string {
                    try {
                        $target = self::target($url);
                    } catch (\Throwable $e) {
                        $this->linkFailed($e);

                        return null;
                    }
                    if ($target !== null) {
                        $key = $target->hash() . '|' . $part['locale'];
                        $found[$key] ??= ['target' => $target, 'locale' => $part['locale'], 'text' => '', 'count' => 0];
                        $found[$key]['count']++;
                        $found[$key]['text'] = $found[$key]['text'] !== '' ? $found[$key]['text'] : $text;
                    }

                    return null;
                });
            } catch (\Throwable $e) {
                $this->linkFailed($e);
            }
        }

        $now = date('Y-m-d H:i:s');
        $ids = [];
        $kept = [];
        foreach ($found as $entry) {
            $target = $entry['target'];
            $hash = $target->hash();
            // Je Link absichern: Eine Adresse, die sich nicht speichern lässt, darf die übrigen Links des Inhalts nicht mitreißen.
            try {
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
            } catch (\Throwable $e) {
                $this->linkFailed($e);
            }
        }
        if ($this->failedLinks > 0) {
            Logger::instance()->withChannel('seo')->warning('Links eines Inhalts konnten nicht erfasst werden.', ['type' => $type, 'id' => $id, 'links' => $this->failedLinks, 'exception' => $this->failedLinkReason]);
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
        // Die Adressen eines Profils gehören zur Person: Was nur dort stand, geht gleich mit und nicht erst nach dem nächsten Durchgang (4.5.1).
        $targets = $type === 'user_profile' ? ($this->db->get_col("SELECT target_id FROM {$this->usages} WHERE source_type = ? AND source_id = ?", [$type, $id]) ?: []) : [];
        $this->db->execute("DELETE FROM {$this->usages} WHERE source_type = ? AND source_id = ?", [$type, $id]);
        foreach ($targets as $targetId) {
            $this->db->execute("DELETE FROM {$this->targets} WHERE id = ? AND NOT EXISTS (SELECT 1 FROM {$this->usages} u WHERE u.target_id = {$this->targets}.id)", [(int) $targetId]);
        }
    }

    /** @return int Anzahl der abgerufenen Adressen */
    public function checkExternal(int $limit, float $seconds): int
    {
        $deadline = microtime(true) + $seconds;
        $rows = $this->dueExternal($limit, max(1, (int) ceil($seconds / self::HOST_GAP_SECONDS)));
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
            self::REDIRECT => $row['kind'] === LinkTarget::EXTERNAL ? 'Das Ziel ist erreichbar, aber dauerhaft umgezogen.' : 'Der Link führt nur über eine Weiterleitung ans Ziel. Heutige Adresse: ' . $row['final_url'],
            self::MISMATCH => 'Das Ziel öffnet, aber die Adresse stimmt nicht genau: ' . $row['reason'] . '.',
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
        $counts = [self::BROKEN => 0, self::SUSPECT => 0, self::REDIRECT => 0, self::MISMATCH => 0, self::UNVERIFIABLE => 0, self::OK => 0, self::NEW => 0, 'ignored' => 0, 'total' => 0];
        $rows = $this->db->execute("SELECT status, ignored_at IS NOT NULL AS ignored, COUNT(*) AS total FROM {$this->targets} t WHERE ignored_at IS NOT NULL OR EXISTS (SELECT 1 FROM {$this->usages} u WHERE u.target_id = t.id) GROUP BY status, ignored_at IS NOT NULL")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $counts[(int) $row['ignored'] === 1 ? 'ignored' : (string) $row['status']] += (int) $row['total'];
            $counts['total'] += (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Was einer Entwarnung entgegensteht (4.5.1), ohne ignorierte Ziele.
     *
     * @return array{new_own: int, new_external: int, failed: int} noch nicht geprüfte eigene und fremde Ziele, gescheiterte Prüfungen
     */
    public function openCounts(): array
    {
        $row = $this->db->execute(
            "SELECT SUM(kind <> ? AND status = ?) AS new_own, SUM(kind = ? AND status = ?) AS new_external, SUM(kind <> ? AND status = ? AND reason = ?) AS failed
             FROM {$this->targets} t WHERE ignored_at IS NULL AND status IN (?, ?) AND EXISTS (SELECT 1 FROM {$this->usages} u WHERE u.target_id = t.id)",
            [LinkTarget::EXTERNAL, self::NEW, LinkTarget::EXTERNAL, self::NEW, LinkTarget::EXTERNAL, self::UNVERIFIABLE, self::CHECK_FAILED, self::NEW, self::UNVERIFIABLE]
        )->fetch(\PDO::FETCH_ASSOC) ?: [];

        return ['new_own' => (int) ($row['new_own'] ?? 0), 'new_external' => (int) ($row['new_external'] ?? 0), 'failed' => (int) ($row['failed'] ?? 0)];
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

    /**
     * Stand des Durchgangs. `type` ist leer, wenn keiner läuft; `finished_at` nennt den letzten vollständigen.
     *
     * Seit 4.5.1 dazu: `beat_at` letztes Lebenszeichen, `open` Block in Arbeit (nach einem Absturz noch gesetzt), `marked` Inhalt in
     * Arbeit, `indexed` geprüfte Inhalte je Art, `skipped` übersprungene Inhalte (Nummer 0 = die ganze Art), `route_errors` ein Plugin
     * ist beim Nachschlagen der Routen ausgefallen, `error` letzter Fehler.
     *
     * @return array{type: string, after_id: int, started_at: string, finished_at: string, round: int, beat_at: string, open: bool, marked: string, indexed: array<string, int>, skipped: list<array{type: string, id: int, reason: string}>, skipped_total: int, route_errors: bool, error: array{at: string, message: string}|null}
     */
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
            'beat_at' => (string) ($stored['beat_at'] ?? $stored['started_at'] ?? ''),
            'open' => !empty($stored['open']),
            'marked' => (string) ($stored['marked'] ?? ''),
            'indexed' => array_map('intval', is_array($stored['indexed'] ?? null) ? $stored['indexed'] : []),
            'skipped' => is_array($stored['skipped'] ?? null) ? array_values($stored['skipped']) : [],
            'skipped_total' => (int) ($stored['skipped_total'] ?? 0),
            'route_errors' => !empty($stored['route_errors']),
            'error' => is_array($stored['error'] ?? null) ? ['at' => (string) ($stored['error']['at'] ?? ''), 'message' => (string) ($stored['error']['message'] ?? '')] : null,
        ];
    }

    /**
     * Neue Adresse, die die Prüfung für ein Ziel vorschlägt, '' ohne eindeutigen Vorschlag.
     *
     * @param array<string, mixed> $target Zeile aus `link_targets`
     */
    public static function suggestion(array $target): string
    {
        $statuses = $target['kind'] === LinkTarget::EXTERNAL ? [self::REDIRECT] : [self::REDIRECT, self::MISMATCH, self::BROKEN];

        return in_array($target['status'], $statuses, true) ? (string) $target['final_url'] : '';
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

    /**
     * Fällige fremde Ziele, je Server nur so viele, wie ein Lauf bei der Pause zwischen zwei Abrufen schafft. Sonst stünden hinter
     * einem oft verlinkten Server alle übrigen tagelang an. Bewusst ohne Fensterfunktion, MySQL 5.7 kennt keine.
     *
     * @return list<array<string, mixed>>
     */
    private function dueExternal(int $limit, int $perHost): array
    {
        $rows = [];
        $perHostCount = [];
        $crowded = [];
        for ($pass = 0; $pass < 20; $pass++) {
            $batch = $this->db->execute(
                "SELECT * FROM {$this->targets} t WHERE kind = ? AND ignored_at IS NULL AND (next_check_at IS NULL OR next_check_at <= ?)"
                . ($crowded !== [] ? ' AND host NOT IN (' . implode(',', array_fill(0, count($crowded), '?')) . ')' : '')
                . " AND EXISTS (SELECT 1 FROM {$this->usages} u WHERE u.target_id = t.id) ORDER BY next_check_at IS NOT NULL, next_check_at, id LIMIT 400",
                [LinkTarget::EXTERNAL, date('Y-m-d H:i:s'), ...$crowded]
            )->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            $before = count($crowded);
            foreach ($batch as $row) {
                $host = (string) $row['host'];
                if (isset($rows[$row['id']]) || ($perHostCount[$host] ?? 0) >= $perHost) {
                    continue;
                }
                $rows[$row['id']] = $row;
                $perHostCount[$host] = ($perHostCount[$host] ?? 0) + 1;
                if ($perHostCount[$host] === $perHost) {
                    $crowded[] = $host;
                }
            }
            if (count($batch) < 400 || count($perHostCount) >= $limit || count($crowded) === $before) {
                break;
            }
        }

        return array_values($rows);
    }

    /**
     * Eigene Ziele prüfen, die am längsten nicht geprüften zuerst. Auch bei abgelaufener Zeit kommt immer ein Stück voran.
     *
     * @param list<mixed> $params
     * @return bool true = nichts mehr offen
     */
    private function checkOwnTargets(string $condition, array $params, float $deadline): bool
    {
        $checked = 0;
        do {
            $rows = $this->db->execute("SELECT * FROM {$this->targets} WHERE kind <> ? AND {$condition} ORDER BY checked_at, id LIMIT 500", [LinkTarget::EXTERNAL, ...$params])->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            $saved = 0;
            foreach ($rows as $row) {
                $saved += $this->checkInternal($row) ? 1 : 0;
                if (++$checked >= 25 && microtime(true) >= $deadline) {
                    return false;
                }
            }
            // Lässt sich kein Ergebnis speichern, käme dieselbe Liste endlos wieder.
        } while ($saved > 0);

        return true;
    }

    /** @param array<string, mixed> $row */
    private function checkInternal(array $row): bool
    {
        $result = ['status' => self::BROKEN, 'reason' => 'Ungültige Adresse', 'final' => ''];
        try {
            $target = LinkTarget::parse((string) $row['url']);
            if ($target !== null) {
                $this->resolver ??= new InternalLinkResolver();
                $result = $this->resolver->check($target);
            }
        } catch (\Throwable $e) {
            self::rethrowConnectionFailure($e);
            Logger::instance()->withChannel('seo')->warning('Interner Link konnte nicht geprüft werden.', ['target' => (int) $row['id'], 'exception' => $e->getMessage()]);
            $result = ['status' => self::UNVERIFIABLE, 'reason' => self::CHECK_FAILED, 'final' => ''];
        }
        $now = date('Y-m-d H:i:s');

        return $this->db->update('link_targets', [
            'status' => $result['status'],
            'reason' => $result['reason'] !== '' ? mb_substr($result['reason'], 0, 190) : null,
            'final_url' => $result['final'] !== '' ? mb_substr($result['final'], 0, LinkTarget::MAX_LENGTH) : null,
            'first_failed_at' => $result['status'] === self::BROKEN ? ($row['first_failed_at'] ?? $now) : null,
            'checked_at' => $now,
            'next_check_at' => date('Y-m-d H:i:s', time() + 86400),
        ], ['id' => (int) $row['id']]);
    }

    private function hadRouteErrors(): bool
    {
        return $this->resolver?->hadRouteErrors() ?? false;
    }

    /** Ausfall eines Plugins beim Nachschlagen der Routen im Stand festhalten; der nächste Durchgang beginnt ohne ihn. */
    private function noteRouteErrors(): void
    {
        if ($this->hadRouteErrors() && !($state = $this->state())['route_errors']) {
            $this->saveState(['route_errors' => true] + $state, false);
        }
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function indexForRound(array $state, string $type, int $id): array
    {
        try {
            $this->indexSource($type, $id);
        } catch (\Throwable $e) {
            self::rethrowConnectionFailure($e);

            return $this->skip($state, $type, $id, $e->getMessage());
        }
        $state['indexed'][$type] = ($state['indexed'][$type] ?? 0) + 1;

        return $this->failedLinks > 0
            ? $this->skip($state, $type, $id, ($this->failedLinks === 1 ? 'Ein Link nicht erfasst: ' : $this->failedLinks . ' Links nicht erfasst: ') . $this->failedLinkReason, false)
            : $state;
    }

    /**
     * Übersprungenen Inhalt im Stand festhalten.
     *
     * @param array<string, mixed> $state
     * @param int $id 0 = die ganze Art
     * @return array<string, mixed>
     */
    private function skip(array $state, string $type, int $id, string $reason, bool $log = true): array
    {
        $reason = mb_substr(mb_scrub($reason, 'UTF-8'), 0, 300);
        if ($log) {
            Logger::instance()->withChannel('seo')->warning('Link-Prüfung: Inhalt übersprungen.', ['type' => $type, 'id' => $id, 'exception' => $reason]);
        }
        $state['skipped_total']++;
        if (count($state['skipped']) < self::MAX_SKIPPED) {
            $state['skipped'][] = ['type' => $type, 'id' => $id, 'reason' => $reason];
        }
        $state['error'] = ['at' => date('Y-m-d H:i:s'), 'message' => LinkSources::label($type) . ($id > 0 ? ' ' . $id : '') . ': ' . $reason];

        return $state;
    }

    private function linkFailed(\Throwable $e): void
    {
        self::rethrowConnectionFailure($e);
        $this->failedLinks++;
        $this->failedLinkReason = $this->failedLinkReason !== '' ? $this->failedLinkReason : mb_scrub($e->getMessage(), 'UTF-8');
    }

    /** Einen Schritt des Cron-Laufs absichern: Der Fehler steht danach im Protokoll und auf der Seite. */
    private function attempt(\Closure $step): void
    {
        try {
            $step();
        } catch (\Throwable $e) {
            self::rethrowConnectionFailure($e);
            Logger::instance()->withChannel('seo')->warning('Schritt der Link-Prüfung abgebrochen.', ['exception' => $e->getMessage()]);
            $this->saveState(['error' => ['at' => date('Y-m-d H:i:s'), 'message' => mb_substr(mb_scrub($e->getMessage(), 'UTF-8'), 0, 300)]] + $this->state(), false);
        }
    }

    /** Ohne Datenbank ist nicht der Inhalt schuld: Der Lauf bricht ab und setzt beim nächsten Mal hier fort. */
    private static function rethrowConnectionFailure(\Throwable $e): void
    {
        if (Database::isConnectionFailure($e)) {
            throw $e;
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
            // Je Eintrag: Ein unbrauchbarer Pfad darf weder die übrigen noch den Durchgang aufhalten.
            try {
                $target = self::target((string) (is_array($entry) ? ($entry['path'] ?? '') : $entry));
                if ($target !== null) {
                    $now = date('Y-m-d H:i:s');
                    $this->db->execute(
                        "INSERT INTO {$this->targets} (url_hash, kind, url, host, ignored_at, created_at) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE ignored_at = COALESCE(ignored_at, VALUES(ignored_at))",
                        [$target->hash(), $target->kind, $target->url, mb_substr($target->host, 0, 255), $now, $now]
                    );
                }
            } catch (\Throwable $e) {
                self::rethrowConnectionFailure($e);
                Logger::instance()->withChannel('seo')->warning('Eintrag der früheren Ignorierliste nicht übernommen.', ['exception' => $e->getMessage()]);
            }
        }
        $settings->forget(self::SETTINGS_GROUP, 'ignored_paths');
        $settings->forget(self::SETTINGS_GROUP, 'report');
    }

    /** @param array<string, mixed> $state */
    private function saveState(array $state, bool $beat = true): void
    {
        if ($beat) {
            $state['beat_at'] = date('Y-m-d H:i:s');
        }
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
