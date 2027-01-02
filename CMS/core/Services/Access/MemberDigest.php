<?php
/**
 * Tägliche Sammelnachricht über neu freie Inhalte (4.6.2, K462-20). Ab Werk aus; Schalter in den Abo-Einstellungen.
 *
 * Gemeldet wird, was durch den Ablauf der Tage frei wurde: Gestern (oder beim letzten Lauf) war die Zeitangabe der Person noch zu, heute ist
 * sie offen. Inhalte ohne Wartezeit und solche, die schon frei waren, als sie erschienen, sind keine Meldung. Wer über seine Rolle oder als
 * Redaktion liest, bekommt nichts. Über frei oder gesperrt urteilt {@see ContentAccess} für jede Person einzeln, samt Filter.
 *
 * Genau einmal je Person und Tag: Der Stand des Laufs (Tag, letzte Kontonummer) steht in einer Zeile in `settings`. Jeder Block von Konten
 * schreibt Hinweise, Mails in der Warteschlange, den Vermerk je Person und den neuen Stand in einer Transaktion, und der Stand ändert sich
 * nur, wenn ihn niemand sonst geändert hat. Zwei Läufe zugleich oder ein Abbruch mittendrin melden also nichts doppelt und lassen niemanden
 * aus. Der stündliche Cron führt einen unfertigen Tag zu Ende. Stand der Cron still, kommt das Versäumte in einer Nachricht, höchstens
 * MAX_DAYS Tage zurück.
 *
 * Aufwand: Gefragt wird nach den Konten, deren Beginn zu einem der Inhalte passt, nicht nach jedem Konto mal jedem Inhalt.
 * Mitgliedschaften aus dem Filter `cms_membership_terms` zählen mit, lösen für sich allein aber keine Nachricht aus.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Json;
use CMS\Logger;
use CMS\Member\MemberI18n;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\CronRunnerService;
use CMS\Services\MailQueueService;
use CMS\Services\MemberService;
use CMS\Services\NotificationService;
use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

final class MemberDigest
{
    public const OPTION = 'member_contents_digest';
    public const MAIL_SOURCE = 'member-contents';
    public const NOTIFICATION_TYPE = 'content';
    public const UNSUBSCRIBE_PATH = '/cms-contents-unsubscribe/';
    /** So weit zurück holt ein Lauf Versäumtes nach. */
    public const MAX_DAYS = 14;

    /** Stand des Laufs: `{"done":"Y-m-d"}` oder `{"day":"Y-m-d","from":"Y-m-d","cursor":0}` */
    private const STATE = 'member_contents_digest_state';
    /** Vermerk je Konto in `user_meta`: Tag der letzten Nachricht und gemeldete Inhalte */
    private const META = 'contents_digest';
    private const REMEMBER = 300;
    private const BLOCK = 200;
    private const MAX_TITLES = 10;
    /** So viele Sekunden des Cron bleiben für den Rest des Laufs. */
    private const RESERVE = 5.0;

    private readonly string $prefix;

    public function __construct(private readonly Database $db)
    {
        $this->prefix = $db->getPrefix();
    }

    public static function isEnabled(): bool
    {
        return OptionStore::getInstance()->get(self::OPTION) === '1';
    }

    /** Stand verwerfen, beim Ein- und Ausschalten: Danach zählt nur, was ab dem nächsten Lauf frei wird. */
    public static function reset(): void
    {
        $db = Database::instance();
        $db->execute("DELETE FROM {$db->getPrefix()}settings WHERE option_name = ?", [self::STATE]);
    }

    /** Erster Tag, der noch nicht an alle gemeldet ist, oder '', wenn kein Lauf offen ist. */
    public static function openSince(): string
    {
        $db = Database::instance();
        $state = Json::decodeArray($db->get_var("SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = ?", [self::STATE]), []);

        return isset($state['day']) && is_string($state['from'] ?? null) ? $state['from'] : '';
    }

    /**
     * @param bool $start neuen Tag beginnen (Tageslauf); sonst nur einen unfertigen fortsetzen
     * @return int Zahl der Personen mit einer Nachricht
     */
    public function run(bool $start): int
    {
        if (!self::isEnabled() || !RuleFlags::hasAccessRules() || !RuleFlags::hasSchedules() || !$this->ready()) {
            return 0;
        }
        $state = $this->open($start);
        if ($state === null) {
            return 0;
        }
        $locale = MemberI18n::siteLocale();
        $contents = $this->byRule(MemberContents::scheduled($locale));
        $users = $contents === [] ? [] : $this->candidates($contents, $state['from'], $state['day']);
        $users = array_values(array_filter($users, static fn (int $id): bool => $id > $state['cursor']));
        $count = 0;
        foreach (array_chunk($users, self::BLOCK) as $block) {
            $left = CronRunnerService::remainingSeconds();
            if ($left !== null && $left < self::RESERVE) {
                return $count; // Der stündliche Lauf macht hier weiter.
            }
            $messages = $this->messages($block, $contents, $state);
            $next = ['cursor' => end($block)] + $state;
            $sent = Transaction::run($this->db, fn (): ?array => $this->advance($state, $next) ? $this->deliver($messages, $state['day'], $locale) : null);
            if ($sent === null) {
                return $count; // Ein anderer Lauf ist schon weiter, oder die Funktion wurde ausgeschaltet.
            }
            foreach ($sent['notifications'] as $userId => $id) {
                NotificationService::getInstance()->announceCreated($id, $userId, self::NOTIFICATION_TYPE);
            }
            $count += $sent['count'];
            $state = $next;
            Membership::flush();
        }
        $this->advance($state, ['done' => $state['day']]);

        return $count;
    }

    // ── Stand ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Den unfertigen Tag aufnehmen oder einen neuen beginnen.
     *
     * @return array{day: string, from: string, cursor: int}|null null = nichts zu tun
     */
    private function open(bool $start): ?array
    {
        $today = date('Y-m-d');
        $value = $this->db->get_var("SELECT option_value FROM {$this->prefix}settings WHERE option_name = ?", [self::STATE]);
        $state = Json::decodeArray($value, []);
        $date = static fn (mixed $value): string => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1 ? $value : '';
        $day = $date($state['day'] ?? null);
        $from = $date($state['from'] ?? null);
        if ($day !== '' && $from !== '' && $day >= $today) {
            return $day === $today ? ['day' => $day, 'from' => $from, 'cursor' => max(0, (int) ($state['cursor'] ?? 0))] : null;
        }
        if ($day === '' || $from === '') {
            $from = $date($state['done'] ?? null);
            if (!$start || $from >= $today) {
                return null;
            }
        }
        $back = static fn (int $days): string => gmdate('Y-m-d', (int) strtotime($today . ' UTC') - $days * 86400);
        $next = ['day' => $today, 'from' => $from === '' ? $back(1) : max($from, $back(self::MAX_DAYS)), 'cursor' => 0];
        if ($value === null) {
            $this->db->execute("INSERT IGNORE INTO {$this->prefix}settings (option_name, option_value, autoload) VALUES (?, '', 0)", [self::STATE]);
        }

        return $this->swap((string) $value, self::encode($next)) ? $next : null;
    }

    /**
     * @param array<string, string|int> $from
     * @param array<string, string|int> $to
     */
    private function advance(array $from, array $to): bool
    {
        return $this->swap(self::encode($from), self::encode($to));
    }

    private function swap(string $old, string $new): bool
    {
        return $this->db->execute("UPDATE {$this->prefix}settings SET option_value = ? WHERE option_name = ? AND option_value = ?", [$new, self::STATE, $old])->rowCount() === 1;
    }

    /** @param array<string, string|int> $state */
    private static function encode(array $state): string
    {
        ksort($state);

        return (string) json_encode($state);
    }

    /** Auf großen Tabellen kommen die Spalten von v38 erst mit dem Datenbank-Update. */
    private function ready(): bool
    {
        return $this->db->columnExists($this->prefix . 'user_subscriptions', 'access_since') && $this->db->columnExists($this->prefix . 'user_groups', 'plan_since');
    }

    // ── Auswahl ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param list<array<string, mixed>> $contents Ergebnis von MemberContents::scheduled()
     * @return array<int, array{rule: AccessRule, days: array<int, list<array<string, mixed>>>}> Regel => Tag der Freigabe => Inhalte
     */
    private function byRule(array $contents): array
    {
        $rules = [];
        foreach ($contents as $content) {
            $rules[$content['rule']->id]['rule'] ??= $content['rule'];
            $rules[$content['rule']->id]['days'][$content['schedule']->after][] = $content;
        }

        return $rules;
    }

    /**
     * Konten, für die zwischen `$from` und `$day` eine Wartezeit abgelaufen sein kann; lieber zu viele als zu wenige.
     *
     * @param array<int, array{rule: AccessRule, days: array<int, mixed>}> $rules
     * @return list<int> aufsteigend
     */
    private function candidates(array $rules, string $from, string $day): array
    {
        $plans = $groups = $account = [];
        foreach ($rules as ['rule' => $rule, 'days' => $days]) {
            foreach ($rule->conditions as $condition) {
                match ($condition['kind']) {
                    AccessRule::PLAN => $plans[$condition['value']] = ($plans[$condition['value']] ?? []) + $days,
                    AccessRule::GROUP => $groups[(int) $condition['value']] = ($groups[(int) $condition['value']] ?? []) + $days,
                    AccessRule::LOGGED_IN => $account += $days,
                    default => null,
                };
            }
        }
        $any = $plans[AccessRule::ANY_PLAN] ?? [];
        unset($plans[AccessRule::ANY_PLAN]);
        if ($any !== []) {
            // Je Paket eine Abfrage: So trägt der Index über Paket, Status und Beginn.
            $known = $this->db->get_col("SELECT DISTINCT plan_id FROM {$this->prefix}user_subscriptions UNION SELECT plan_id FROM {$this->prefix}user_groups WHERE plan_id IS NOT NULL") ?: [];
            foreach ($known as $id) {
                $plans[(int) $id] = ($plans[(int) $id] ?? []) + $any;
            }
        }
        $access = Membership::accessSql('us');
        $users = [];
        $add = function (string $sql) use (&$users): void {
            foreach ($this->db->get_col($sql) ?: [] as $id) {
                $users[(int) $id] = true;
            }
        };
        foreach ($plans as $plan => $days) {
            $plan = (int) $plan;
            $ranges = self::ranges(array_keys($days), $from, $day);
            $own = "SELECT us.user_id FROM {$this->prefix}user_subscriptions us WHERE us.plan_id = {$plan} AND {$access}";
            $add($own . ' AND ' . self::within('us.access_since', $ranges));
            // Abos von vor 4.6.2 ohne gespeicherten Beginn: Gibt es nur dieses eine, zählt sein Start, sonst die ganze Kette.
            $add("{$own} AND us.access_since IS NULL AND (" . self::within('us.start_date', $ranges)
                . " OR EXISTS (SELECT 1 FROM {$this->prefix}user_subscriptions o WHERE o.user_id = us.user_id AND o.id <> us.id))");
            $add("SELECT ugm.user_id FROM {$this->prefix}user_groups ug JOIN {$this->prefix}user_group_members ugm ON ugm.group_id = ug.id
                   WHERE ug.is_active = 1 AND ug.plan_id = {$plan} AND (" . self::within('ugm.joined_at', $ranges, 1) . ' OR ' . self::within('ug.plan_since', $ranges) . ')');
        }
        foreach ($groups as $group => $days) {
            $add("SELECT ugm.user_id FROM {$this->prefix}user_group_members ugm WHERE ugm.group_id = {$group} AND " . self::within('ugm.joined_at', self::ranges(array_keys($days), $from, $day), 1));
        }
        if ($account !== []) {
            $add("SELECT u.id FROM {$this->prefix}users u WHERE u.status = 'active' AND " . self::within('u.created_at', self::ranges(array_keys($account), $from, $day), 1));
        }
        $users = array_keys($users);
        sort($users);

        return $users;
    }

    /**
     * Tage, an denen eine Mitgliedschaft begonnen haben muss, damit eine dieser Wartezeiten nach `$from` und bis `$day` abläuft.
     *
     * @param list<int> $days
     * @return list<array{int, int}> erster und letzter Tag als Zeitstempel in UTC, zusammengefasst
     */
    private static function ranges(array $days, string $from, string $day): array
    {
        sort($days);
        $first = (int) strtotime($from . ' UTC') + 86400;
        $last = (int) strtotime($day . ' UTC');
        $ranges = [];
        foreach (array_reverse($days) as $after) {
            $range = [$first - $after * 86400, $last - $after * 86400];
            $previous = array_key_last($ranges);
            if ($previous !== null && $range[0] <= $ranges[$previous][1] + 86400) {
                $ranges[$previous][1] = $range[1];
            } else {
                $ranges[] = $range;
            }
        }

        return $ranges;
    }

    /**
     * @param list<array{int, int}> $ranges
     * @param int $slack Tage Spielraum für Spalten, die der Server in seiner Zeitzone führt
     */
    private static function within(string $column, array $ranges, int $slack = 0): string
    {
        $parts = array_map(static fn (array $range): string => sprintf(
            "(%1\$s >= '%2\$s 00:00:00' AND %1\$s < '%3\$s 00:00:00')",
            $column,
            gmdate('Y-m-d', $range[0] - $slack * 86400),
            gmdate('Y-m-d', $range[1] + (1 + $slack) * 86400)
        ), $ranges);

        return '(' . implode(' OR ', $parts) . ')';
    }

    // ── Urteil ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Was jede Person heute erfährt. Liest nur.
     *
     * @param list<int> $userIds
     * @param array<int, array{rule: AccessRule, days: array<int, list<array<string, mixed>>>}> $rules
     * @param array{day: string, from: string, cursor: int} $state
     * @return array<int, array{email: string, notify: bool, contents: list<array<string, mixed>>, known: list<string>}>
     */
    private function messages(array $userIds, array $rules, array $state): array
    {
        $in = implode(', ', $userIds);
        $users = $this->db->get_results("SELECT id, email, role FROM {$this->prefix}users WHERE id IN ({$in}) AND status = 'active'") ?: [];
        Membership::preload(array_map(static fn (object $user): int => (int) $user->id, $users));
        $found = [];
        foreach ($users as $user) {
            $contents = $this->opened((int) $user->id, (string) $user->role, $rules, $state);
            if ($contents !== []) {
                $found[(int) $user->id] = ['user' => $user, 'contents' => $contents];
            }
        }
        if ($found === []) {
            return [];
        }
        $meta = [];
        foreach ($this->db->get_results(
            "SELECT user_id, meta_key, meta_value FROM {$this->prefix}user_meta WHERE user_id IN (" . implode(', ', array_keys($found)) . ") AND meta_key IN ('notification_preferences', 'email_verified_at', ?)",
            [self::META]
        ) ?: [] as $row) {
            $meta[(int) $row->user_id][$row->meta_key] = (string) $row->meta_value;
        }
        $queue = MailQueueService::getInstance()->shouldQueue();
        $messages = [];
        foreach ($found as $id => ['user' => $user, 'contents' => $contents]) {
            $record = Json::decodeArray($meta[$id][self::META] ?? '', []);
            $known = array_values(array_filter((array) ($record['seen'] ?? []), is_string(...)));
            // Nach einer Pause oder einer geänderten Zeitangabe läuft derselbe Tag ein zweites Mal ab.
            $contents = array_values(array_filter($contents, static fn (array $content): bool => !in_array(self::key($content), $known, true)));
            if ($contents === [] || ($record['day'] ?? '') === $state['day']) {
                continue;
            }
            $preferences = MemberService::getInstance()->normalizeNotificationPreferences(Json::decodeArray($meta[$id]['notification_preferences'] ?? '', []));
            $mail = $queue && $preferences['email_notifications'] && $preferences['email_contents'] && ($meta[$id]['email_verified_at'] ?? '') !== '';
            if (!$mail && !$preferences['notify_contents']) {
                continue;
            }
            $messages[$id] = ['email' => $mail ? (string) $user->email : '', 'notify' => (bool) $preferences['notify_contents'], 'contents' => $contents, 'known' => $known];
        }

        return $messages;
    }

    /**
     * Inhalte, deren Zeitangabe für diese Person nach `from` abgelaufen ist und die sie jetzt lesen darf.
     *
     * @param array<int, array{rule: AccessRule, days: array<int, list<array<string, mixed>>>}> $rules
     * @param array{day: string, from: string, cursor: int} $state
     * @return list<array<string, mixed>>
     */
    private function opened(int $userId, string $role, array $rules, array $state): array
    {
        $now = $state['day'] . ' 12:00:00';
        $then = $state['from'] . ' 12:00:00';
        $span = MembershipClock::days($then, $now);
        $opened = [];
        try {
            foreach ($rules as ['rule' => $rule, 'days' => $days]) {
                $terms = $rule->metSince($userId, $role, static fn (): ?MembershipTerm => Membership::account($userId), static fn (): array => Membership::forUser($userId));
                if ($terms === true) {
                    continue; // Rollen lesen sofort.
                }
                foreach ($terms as $term) {
                    $day = $term->day($now);
                    for ($after = max(1, (int) $day - $span + 1); $day !== null && $after <= $day; $after++) {
                        foreach ($days[$after] ?? [] as $content) {
                            if ($content['schedule']->state($terms, $now)['open'] && !$content['schedule']->state($terms, $then)['open']) {
                                $opened[self::key($content)] = $content;
                            }
                        }
                    }
                }
            }
            if ($opened === []) {
                return [];
            }

            return ContentAccess::asUser($userId, $role, static function () use ($opened): array {
                $readable = [];
                foreach (array_unique(array_column($opened, 'type')) as $type) {
                    $own = array_filter($opened, static fn (array $content): bool => $content['type'] === $type);
                    foreach (ContentAccess::decideRows(array_column($own, 'row'), $type) as $index => $decision) {
                        // Eigene Inhalte und die der Redaktion waren nie gesperrt.
                        if ($decision->isFull() && $decision->reason === AccessDecision::CONDITION) {
                            $readable[] = array_values($own)[$index];
                        }
                    }
                }

                return $readable;
            });
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('access')->warning('Neu freie Inhalte eines Kontos nicht ermittelt, es bekommt heute keine Nachricht.', ['user_id' => $userId, 'exception' => $e::class]);

            return [];
        }
    }

    // ── Nachricht ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * In der Transaktion des Blocks; Fehler der Datenbank heben alles auf.
     *
     * @param array<int, array{email: string, notify: bool, contents: list<array<string, mixed>>, known: list<string>}> $messages
     * @return array{count: int, notifications: array<int, int>}
     */
    private function deliver(array $messages, string $day, string $locale): array
    {
        $base = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
        $site = defined('SITE_NAME') ? (string) SITE_NAME : '365CMS';
        $notifications = [];
        foreach ($messages as $userId => $message) {
            $contents = $message['contents'];
            $count = count($contents);
            $shown = array_slice($contents, 0, self::MAX_TITLES);
            $rest = $count - count($shown);
            $more = match (true) {
                $rest < 1 => [],
                $rest === 1 => [MemberI18n::t('member.contents_digest.more_one', [], $locale)],
                default => [MemberI18n::t('member.contents_digest.more', ['count' => $rest], $locale)],
            };
            if ($message['notify']) {
                $notice = NotificationService::getInstance()->notifyGrouped($userId, self::NOTIFICATION_TYPE, null, [
                    'title' => MemberI18n::t($count === 1 ? 'member.contents_digest.title_one' : 'member.contents_digest.title', ['count' => $count], $locale),
                    'message' => implode("\n", [...array_map(static fn (array $content): string => mb_strimwidth($content['title'], 0, 160, '…'), $shown), ...$more]),
                    'url' => '/member/contents',
                ]);
                if ($notice['id'] > 0) {
                    $notifications[$userId] = $notice['id'];
                }
            }
            if ($message['email'] !== '') {
                $unsubscribe = $base . self::UNSUBSCRIBE_PATH . self::token($userId);
                $list = array_map(static fn (array $content): string => '- ' . $content['title'] . ($content['url'] !== '' ? "\n  " . $base . $content['url'] : ''), $shown);
                MailQueueService::getInstance()->enqueuePlainStrict(
                    $message['email'],
                    MemberI18n::t('member.contents_digest.mail_subject', ['site' => $site], $locale),
                    MemberI18n::t('member.contents_digest.mail_body', ['site' => $site, 'list' => implode("\n", [...$list, ...$more]), 'url' => $base . '/member/contents', 'unsubscribe' => $unsubscribe], $locale),
                    ['List-Unsubscribe' => '<' . $unsubscribe . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click', 'Auto-Submitted' => 'auto-generated'],
                    self::MAIL_SOURCE
                );
            }
            $seen = array_slice([...$message['known'], ...array_map(self::key(...), $contents)], -self::REMEMBER);
            $this->db->execute(
                "INSERT INTO {$this->prefix}user_meta (user_id, meta_key, meta_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
                [$userId, self::META, (string) json_encode(['day' => $day, 'seen' => $seen])]
            );
        }

        return ['count' => count($messages), 'notifications' => $notifications];
    }

    /** @param array<string, mixed> $content */
    private static function key(array $content): string
    {
        return $content['type'] . ':' . (int) $content['row']->id;
    }

    // ── Abbestellen ─────────────────────────────────────────────────────────────────────────────────────────────

    /** Teil des Abmeldelinks: Konto und Signatur. Er meldet nur diese Mail ab und läuft nicht aus. */
    public static function token(int $userId): string
    {
        return $userId . '-' . PersonKey::sign('contents-digest.unsubscribe', (string) $userId);
    }

    /** Konto zu einem gültigen Abmeldelink oder 0. */
    public static function userOfToken(string $token): int
    {
        return preg_match('/^([1-9]\d{0,9})-[0-9a-f]{64}$/D', $token, $match) === 1 && hash_equals(self::token((int) $match[1]), $token) ? (int) $match[1] : 0;
    }

    /** E-Mails abbestellen und wartende verwerfen; der Hinweis im Mitgliederbereich bleibt. Ein gelöschtes Konto zählt als abbestellt. */
    public function unsubscribe(int $userId): void
    {
        $email = $this->db->get_var("SELECT email FROM {$this->prefix}users WHERE id = ?", [$userId]);
        if ($email === null) {
            return;
        }
        $service = MemberService::getInstance();
        $service->updateNotificationPreferences($userId, ['email_contents' => false] + $service->getNotificationPreferences($userId));
        MailQueueService::getInstance()->discardPending([self::MAIL_SOURCE], (string) $email);
    }
}
