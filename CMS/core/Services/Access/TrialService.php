<?php
/**
 * Testphase ohne Zahlungsmittel (4.6.2).
 *
 *   $trials->days($plan);                    // Testtage eines Pakets, 0 = keine
 *   $trials->check($userId, [$plan, …]);     // Paket => '' (darf testen) oder Grund
 *   $trials->start($userId, $planId);        // beginnt jetzt
 *   $trials->current($userId);               // laufende Testphase
 *   $trials->extend($subscriptionId, 7);     // Verwaltung
 *   $trials->runDaily();                     // Ende und Erinnerung
 *
 * Eine Testphase ist eine Zeile `trial` in `user_subscriptions` mit `end_date` und eine Zeile in `trial_uses`. Es gibt keine Bestellung,
 * keine Rechnung, keinen Anbieter und keinen Übergang in ein bezahltes Abo. Sie endet mit ihrem letzten Tag; den Zugang regelt allein
 * `end_date` (`Membership`), der Tageslauf räumt nur auf.
 *
 * Einmal je Person und Website: `trial_uses.user_id` und `trial_uses.person_key` (PersonKey) sind eindeutig. Von zwei gleichzeitigen
 * Anfragen gewinnt eine.
 *
 * Aufrufer prüfen CSRF und Recht. Meldungen stehen in den Sprachdateien, hier gibt es nur Gründe.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Member\MemberI18n;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\CoreModuleService;
use CMS\Services\EmailVerificationService;
use CMS\Services\MailQueueService;

if (!defined('ABSPATH')) {
    exit;
}

final class TrialService
{
    public const MAX_DAYS = 365;
    public const REMINDER_DAYS = 3;
    /** Wert der Spalte `mail_queue.source`. */
    public const MAIL_SOURCE = 'subscription_trial';

    /** Keine Testphase für dieses Paket oder Abos abgeschaltet. */
    public const UNAVAILABLE = 'unavailable';
    /** Die Adresse des Kontos ist nicht bestätigt. */
    public const UNVERIFIED = 'unverified';
    /** Diese Person hat schon getestet. */
    public const USED = 'used';
    /** Es läuft gerade eine Testphase. */
    public const RUNNING = 'running';
    /** Ein bezahltes Abo läuft oder ist pausiert. */
    public const PAID = 'paid';
    /** Dieses Paket hat oder hatte das Konto schon. */
    public const KNOWN = 'known';
    public const FAILED = 'failed';

    /** Gründe im Hook `cms_subscription_trial_ended`. */
    public const ENDED_EXPIRED = 'expired';
    public const ENDED_CONVERTED = 'converted';
    public const ENDED_EARLY = 'ended';

    private static ?self $instance = null;
    private readonly string $prefix;
    private int $failed = 0;

    public static function getInstance(): self
    {
        return self::$instance ??= new self(Database::instance());
    }

    public function __construct(private readonly Database $db)
    {
        $this->prefix = $db->getPrefix();
    }

    /**
     * Testtage, die dieses Paket anbietet. 0 bei abgeschaltetem Paket, ohne Preis und vor dem Datenbank-Update. Ohne Abfrage.
     *
     * @param array<string, mixed>|object $plan Zeile aus `subscription_plans`
     */
    public function days(array|object $plan): int
    {
        $plan = (array) $plan;
        $priced = (float) ($plan['price_monthly'] ?? 0) > 0 || (float) ($plan['price_yearly'] ?? 0) > 0;

        return $priced && (int) ($plan['is_active'] ?? 0) === 1 ? max(0, min(self::MAX_DAYS, (int) ($plan['trial_days'] ?? 0))) : 0;
    }

    /** Ende einer Testphase, die heute beginnt: Ende des Tages, `Y-m-d H:i:s` in Ortszeit. */
    public function endOf(int $days): string
    {
        return (new \DateTimeImmutable('today'))->modify('+' . $days . ' days')->format('Y-m-d') . ' 23:59:59';
    }

    /**
     * Darf das Konto diese Pakete testen? Pakete ohne Testtage fehlen in der Antwort; gibt es nur solche, läuft keine Abfrage.
     *
     * @param iterable<array<string, mixed>|object> $plans Zeilen aus `subscription_plans`
     * @return array<int, string> Nummer des Pakets => '' oder Grund
     */
    public function check(int $userId, iterable $plans): array
    {
        $result = [];
        $known = null;
        foreach ($plans as $plan) {
            if ($this->days($plan) > 0) {
                $planId = (int) ((array) $plan)['id'];
                $known ??= $this->facts($userId);
                $result[$planId] = $known['reason'] !== '' ? $known['reason'] : (in_array($planId, $known['plans'], true) ? self::KNOWN : '');
            }
        }

        return $result;
    }

    /**
     * Testphase beginnen.
     *
     * @return array{success: bool, error?: string, subscription_id?: int, ends_at?: string} `error` ist ein Grund (Konstanten)
     */
    public function start(int $userId, int $planId): array
    {
        try {
            $result = Transaction::run($this->db, function () use ($userId, $planId): array {
                // Zuerst sperren, dann lesen: Die zweite von zwei gleichzeitigen Anfragen sieht die Zeilen der ersten.
                $user = $this->db->get_row("SELECT email FROM {$this->prefix}users WHERE id = ? AND status = 'active' FOR UPDATE", [$userId]);
                $plan = $this->db->get_row("SELECT * FROM {$this->prefix}subscription_plans WHERE id = ?", [$planId]);
                $reason = $user === null || $plan === null ? self::UNAVAILABLE : ($this->check($userId, [$plan])[$planId] ?? self::UNAVAILABLE);
                if ($reason !== '') {
                    return ['success' => false, 'error' => $reason];
                }
                $now = date('Y-m-d H:i:s');
                $end = $this->endOf($this->days($plan));
                $since = MembershipClock::beginFor($userId, $planId, $now, true);
                // Die eindeutigen Schlüssel entscheiden, auch zwischen zwei Konten mit demselben Postfach.
                $this->db->execute(
                    "INSERT INTO {$this->prefix}trial_uses (person_key, user_id, plan_id, started_at, ends_at) VALUES (?, ?, ?, ?, ?)",
                    [PersonKey::forEmail((string) $user->email), $userId, $planId, $now, $end]
                );
                $useId = $this->db->lastInsertId();
                $this->db->execute(
                    "INSERT INTO {$this->prefix}user_subscriptions (user_id, plan_id, status, billing_cycle, start_date, end_date, access_since) VALUES (?, ?, 'trial', 'monthly', ?, ?, ?)",
                    [$userId, $planId, $now, $end, $since]
                );
                $subscriptionId = $this->db->lastInsertId();
                $this->db->execute("UPDATE {$this->prefix}trial_uses SET subscription_id = ? WHERE id = ?", [$subscriptionId, $useId]);

                return ['success' => true, 'subscription_id' => $subscriptionId, 'ends_at' => $end];
            });
        } catch (\Throwable $e) {
            if ($e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
                return ['success' => false, 'error' => self::USED];
            }
            $this->warn('Testphase konnte nicht beginnen.', $e, ['user_id' => $userId, 'plan_id' => $planId]);

            return ['success' => false, 'error' => self::FAILED];
        }
        if ($result['success']) {
            $this->audit('subscription.trial.started', 'Testphase begonnen, endet am ' . date('d.m.Y', (int) strtotime($result['ends_at'])) . '.', $result['subscription_id'], $userId, $planId);
            $this->event('cms_subscription_trial_started', $result['subscription_id'], $userId, $planId, $result['ends_at']);
        }

        return $result;
    }

    /**
     * Laufende Testphase des Kontos oder null.
     *
     * @return object|null `subscription_id`, `plan_id`, `plan_name`, `end_date`, `cancelled_at`
     */
    public function current(int $userId): ?object
    {
        if ($userId <= 0 || !$this->ready()) {
            return null;
        }

        return $this->db->get_row(
            "SELECT us.id AS subscription_id, us.plan_id, sp.name AS plan_name, us.end_date, us.cancelled_at
               FROM {$this->prefix}trial_uses t
               JOIN {$this->prefix}user_subscriptions us ON us.id = t.subscription_id AND us.user_id = t.user_id
               LEFT JOIN {$this->prefix}subscription_plans sp ON sp.id = us.plan_id
              WHERE t.user_id = ? AND us.status = 'trial' AND us.end_date > ?",
            [$userId, date('Y-m-d H:i:s')]
        );
    }

    /**
     * Laufende Testphase um Tage verlängern (Verwaltung). Die Erinnerung kommt danach noch einmal, mit dem neuen Datum. Eine Kündigung des
     * Mitglieds bleibt bestehen.
     *
     * @return array{success: bool, error?: string, user_id?: int, plan_id?: int, ends_at?: string} `error` ist eine fertige Meldung
     */
    public function extend(int $subscriptionId, int $days): array
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            return ['success' => false, 'error' => 'Trage 1 bis ' . self::MAX_DAYS . ' Tage ein.'];
        }
        $row = $this->db->get_row("SELECT * FROM {$this->prefix}user_subscriptions WHERE id = ?", [$subscriptionId]);
        if ($row === null || $row->status !== 'trial' || $row->end_date === null || $row->end_date <= date('Y-m-d H:i:s')) {
            return ['success' => false, 'error' => 'Hier läuft keine Testphase.'];
        }
        if ((string) $row->provider_subscription_id !== '') {
            return ['success' => false, 'error' => 'Diese Testphase gehört zu einem Abo beim Zahlungsanbieter. Sie lässt sich nur beenden.'];
        }
        $end = (new \DateTimeImmutable($row->end_date))->modify('+' . $days . ' days')->format('Y-m-d H:i:s');
        $done = Transaction::run($this->db, function () use ($subscriptionId, $row, $end): bool {
            // Bedingt: Ein Kauf oder ein zweiter Klick kann dazwischenkommen.
            if ($this->db->execute("UPDATE {$this->prefix}user_subscriptions SET end_date = ? WHERE id = ? AND status = 'trial' AND end_date = ?", [$end, $subscriptionId, $row->end_date])->rowCount() !== 1) {
                return false;
            }
            if ($this->ready()) {
                $this->db->execute("UPDATE {$this->prefix}trial_uses SET ends_at = ?, reminded_at = NULL WHERE subscription_id = ? AND closed_at IS NULL", [$end, $subscriptionId]);
            }

            return true;
        });
        if (!$done) {
            return ['success' => false, 'error' => 'Das Abo wurde inzwischen geändert. Lade die Seite neu.'];
        }
        $this->discardReminder((int) $row->user_id);

        return ['success' => true, 'user_id' => (int) $row->user_id, 'plan_id' => (int) $row->plan_id, 'ends_at' => $end];
    }

    /**
     * Nach dem Zuweisen eines anderen Pakets: offene Testphase des Kontos abschließen. Ihre Zeile in `user_subscriptions` hat der Aufrufer
     * schon beendet.
     *
     * @internal für SubscriptionManager::assignSubscription()
     */
    public function closeAfterAssignment(int $userId, int $planId): void
    {
        if (!$this->ready()) {
            return;
        }
        $row = $this->db->get_row("SELECT * FROM {$this->prefix}trial_uses WHERE user_id = ? AND closed_at IS NULL", [$userId]);
        if ($row === null) {
            return;
        }
        $paid = (int) $this->db->get_var("SELECT (COALESCE(price_monthly, 0) > 0 OR COALESCE(price_yearly, 0) > 0) FROM {$this->prefix}subscription_plans WHERE id = ?", [$planId]) === 1;
        $this->close($row, match (true) {
            $row->ends_at <= date('Y-m-d H:i:s') => self::ENDED_EXPIRED,
            $paid => self::ENDED_CONVERTED,
            default => self::ENDED_EARLY,
        });
    }

    /**
     * Nach dem sofortigen Beenden durch die Verwaltung.
     *
     * @internal für SubscriptionManager::endSubscription()
     */
    public function closeAfterEnd(int $subscriptionId): void
    {
        $row = $this->ready() ? $this->db->get_row("SELECT * FROM {$this->prefix}trial_uses WHERE subscription_id = ? AND closed_at IS NULL", [$subscriptionId]) : null;
        if ($row !== null) {
            $this->close($row, self::ENDED_EARLY);
        }
    }

    /**
     * Tageslauf: abgelaufene Testphasen auf `expired` setzen und Erinnerungen verschicken. Zwei Läufe zugleich tun nichts doppelt.
     *
     * @return array{expired: int, closed: int, reminded: int}
     */
    public function runDaily(): array
    {
        $this->failed = 0;
        $count = ['expired' => 0, 'closed' => 0, 'reminded' => 0];
        if (!$this->ready()) {
            return $count;
        }
        $now = date('Y-m-d H:i:s');
        // Auch Reste: Das Abo fehlt oder wurde an diesem Dienst vorbei geändert.
        $rows = $this->db->get_results(
            "SELECT t.*, us.status AS subscription_status FROM {$this->prefix}trial_uses t
               LEFT JOIN {$this->prefix}user_subscriptions us ON us.id = t.subscription_id AND us.user_id = t.user_id
              WHERE t.closed_at IS NULL AND t.with_payment = 0 AND (us.id IS NULL OR us.status <> 'trial' OR us.end_date <= ?) ORDER BY t.id",
            [$now]
        );
        foreach ($rows as $row) {
            try {
                $expired = $row->subscription_status === 'expired';
                if ($row->subscription_status === 'trial') {
                    $expired = $this->db->execute(
                        "UPDATE {$this->prefix}user_subscriptions SET status = 'expired' WHERE id = ? AND status = 'trial' AND end_date <= ?",
                        [(int) $row->subscription_id, $now]
                    )->rowCount() === 1;
                    if (!$expired) {
                        continue; // Eben verlängert, oder ein zweiter Lauf war schneller.
                    }
                }
                if ($this->close($row, $expired ? self::ENDED_EXPIRED : self::ENDED_EARLY)) {
                    $count[$expired ? 'expired' : 'closed']++;
                }
            } catch (\Throwable $e) {
                $this->failed++;
                $this->warn('Testphase konnte nicht abgeschlossen werden.', $e, ['subscription_id' => (int) $row->subscription_id]);
            }
        }

        // Gekündigte brauchen keine Erinnerung. Stand der Cron still, kommt sie bis zum Ende noch.
        $rows = $this->db->get_results(
            "SELECT t.id, t.started_at, us.id AS subscription_id, us.plan_id, us.end_date, sp.name AS plan_name, u.email FROM {$this->prefix}trial_uses t
               JOIN {$this->prefix}user_subscriptions us ON us.id = t.subscription_id AND us.user_id = t.user_id
               JOIN {$this->prefix}users u ON u.id = t.user_id
               LEFT JOIN {$this->prefix}subscription_plans sp ON sp.id = us.plan_id
              WHERE t.closed_at IS NULL AND t.with_payment = 0 AND t.reminded_at IS NULL AND us.status = 'trial' AND us.cancelled_at IS NULL
                AND us.end_date > ? AND us.end_date < ? AND u.status = 'active' ORDER BY t.id",
            [$now, (new \DateTimeImmutable('today'))->modify('+' . (self::REMINDER_DAYS + 1) . ' days')->format('Y-m-d H:i:s')]
        );
        foreach ($rows as $row) {
            // Kurze Testphasen: nicht am Tag des Beginns erinnern.
            if (substr((string) $row->started_at, 0, 10) >= date('Y-m-d')) {
                continue;
            }
            try {
                $count['reminded'] += (int) $this->remind($row);
            } catch (\Throwable $e) {
                $this->failed++;
                $this->warn('Erinnerung an das Ende einer Testphase nicht verschickt.', $e, ['subscription_id' => (int) $row->subscription_id]);
            }
        }

        return $count;
    }

    /** Fehler im letzten runDaily(), für Cron-Status und Alarm. */
    public function failures(): int
    {
        return $this->failed;
    }

    /** Hat auf dieser Website schon jemand getestet? */
    public function wasUsed(): bool
    {
        return $this->ready() && $this->db->get_var("SELECT id FROM {$this->prefix}trial_uses LIMIT 1") !== null;
    }

    /**
     * @return array{reason: string, plans: list<int>} Grund für alle Pakete oder '', dazu Pakete, die das Konto hat oder hatte
     */
    private function facts(int $userId): array
    {
        $refuse = static fn (string $reason): array => ['reason' => $reason, 'plans' => []];
        $modules = CoreModuleService::getInstance();
        if ($userId <= 0 || !$this->ready() || !$modules->isModuleEnabled('subscriptions') || !$modules->isModuleEnabled('subscription_ordering')) {
            return $refuse(self::UNAVAILABLE);
        }
        // Nur ein bestätigtes Postfach wird mit anderen verglichen; sonst ließe sich erfragen, ob eine fremde Adresse schon getestet hat.
        $key = PersonKey::forEmail(EmailVerificationService::getInstance()->matchableEmail($userId));
        $use = $this->db->get_row(
            "SELECT t.closed_at, us.end_date FROM {$this->prefix}trial_uses t
               LEFT JOIN {$this->prefix}user_subscriptions us ON us.id = t.subscription_id AND us.user_id = ? AND us.status = 'trial'
              WHERE t.user_id = ? OR (? <> '' AND t.person_key = ?) ORDER BY (t.user_id = ?) DESC LIMIT 1",
            [$userId, $userId, $key, $key, $userId]
        );
        if ($use !== null) {
            return $refuse($use->closed_at === null && $use->end_date !== null && $use->end_date > date('Y-m-d H:i:s') ? self::RUNNING : self::USED);
        }
        $plans = Membership::plans($userId);
        $rows = $this->db->get_results(
            "SELECT us.plan_id, us.status, " . Membership::accessSql('us') . " AS running,
                    (COALESCE(sp.price_monthly, 0) > 0 OR COALESCE(sp.price_yearly, 0) > 0) AS paid
               FROM {$this->prefix}user_subscriptions us JOIN {$this->prefix}subscription_plans sp ON sp.id = us.plan_id WHERE us.user_id = ?",
            [$userId]
        );
        foreach ($rows as $row) {
            if ($row->status === 'trial' && (int) $row->running === 1) {
                return $refuse(self::RUNNING);
            }
            if ((int) $row->paid === 1 && ((int) $row->running === 1 || $row->status === 'suspended')) {
                return $refuse(self::PAID);
            }
            $plans[] = (int) $row->plan_id;
        }

        return ['reason' => $key === '' ? self::UNVERIFIED : '', 'plans' => array_values(array_unique($plans))];
    }

    /** Zeile in `trial_uses` schließen; nur der Aufruf, der sie schließt, meldet das Ende. */
    private function close(object $use, string $reason): bool
    {
        $now = date('Y-m-d H:i:s');
        if ($this->db->execute(
            "UPDATE {$this->prefix}trial_uses SET closed_at = ?, converted_at = ? WHERE id = ? AND closed_at IS NULL",
            [$now, $reason === self::ENDED_CONVERTED ? $now : null, (int) $use->id]
        )->rowCount() !== 1) {
            return false;
        }
        if ($reason !== self::ENDED_EXPIRED) {
            $this->discardReminder((int) $use->user_id);
        }
        $this->event('cms_subscription_trial_ended', (int) $use->subscription_id, (int) $use->user_id, (int) $use->plan_id, $reason);

        return true;
    }

    private function remind(object $row): bool
    {
        $locale = MemberI18n::siteLocale();
        $base = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
        $member = CoreModuleService::getInstance()->isModuleEnabled('subscription_member_area');
        $values = [
            'plan' => (string) $row->plan_name,
            'date' => MemberI18n::formatDate((string) $row->end_date, false),
            'site' => defined('SITE_NAME') ? (string) SITE_NAME : '365CMS',
            'url' => $base . ($member ? '/member/subscription' : '/order?plan=' . (int) $row->plan_id),
        ];
        $subject = MemberI18n::t('member.subscription.trial_mail_subject', $values, $locale);
        $body = MemberI18n::t('member.subscription.trial_mail_body', $values, $locale);
        $claim = fn (): bool => $this->db->execute(
            "UPDATE {$this->prefix}trial_uses SET reminded_at = ? WHERE id = ? AND reminded_at IS NULL AND closed_at IS NULL",
            [date('Y-m-d H:i:s'), (int) $row->id]
        )->rowCount() === 1;
        $queue = MailQueueService::getInstance();
        if ($queue->shouldQueue()) {
            // Merker und Mail stehen zusammen in der Datenbank oder beide nicht.
            return Transaction::run($this->db, function () use ($claim, $queue, $row, $subject, $body): bool {
                if (!$claim()) {
                    return false;
                }
                if ($queue->enqueuePlainStrict((string) $row->email, $subject, $body, [], self::MAIL_SOURCE) === 0) {
                    throw new \RuntimeException('Adresse nicht angenommen.');
                }

                return true;
            });
        }
        if (!$claim()) {
            return false;
        }
        if (!\cms_mail((string) $row->email, $subject, $body, ['Content-Type' => 'text/plain; charset=UTF-8'])) {
            $this->db->execute("UPDATE {$this->prefix}trial_uses SET reminded_at = NULL WHERE id = ?", [(int) $row->id]);
            $this->failed++;

            return false;
        }

        return true;
    }

    /** Wartende Erinnerung verwerfen: Ihr Datum stimmt nicht mehr. */
    private function discardReminder(int $userId): void
    {
        try {
            $email = (string) $this->db->get_var("SELECT email FROM {$this->prefix}users WHERE id = ?", [$userId]);
            if ($email !== '') {
                MailQueueService::getInstance()->discardPending([self::MAIL_SOURCE], $email);
            }
        } catch (\Throwable $e) {
            $this->warn('Wartende Erinnerung an eine Testphase nicht verworfen.', $e, ['user_id' => $userId]);
        }
    }

    /** Gibt es die Tabelle schon? Vor dem Datenbank-Update auf v38 nicht. */
    private function ready(): bool
    {
        return $this->db->tableExists($this->prefix . 'trial_uses');
    }

    private function event(string $hook, mixed ...$values): void
    {
        try {
            Hooks::doAction($hook, ...$values);
        } catch (\Throwable $e) {
            $this->warn('Fehler in einer Erweiterung bei ' . $hook . '.', $e, []);
        }
    }

    private function audit(string $action, string $text, int $subscriptionId, int $userId, int $planId): void
    {
        AuditLogger::instance()->log(AuditLogger::CAT_SYSTEM, $action, $text, 'subscription', $subscriptionId, ['user_id' => $userId, 'plan_id' => $planId]);
    }

    /** @param array<string, int> $context */
    private function warn(string $message, \Throwable $e, array $context): void
    {
        // Nur die Art des Fehlers: Meldungen der Datenbank enthalten bei einem doppelten Schlüssel den Prüfwert.
        Logger::instance()->withChannel('subscriptions')->warning($message, $context + ['exception' => $e::class, 'code' => (string) $e->getCode()]);
    }
}
