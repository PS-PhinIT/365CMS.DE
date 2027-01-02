<?php
/**
 * Genutzte Testphasen gelöschter Konten (`trial_uses`, 4.6.2).
 *
 * Mit dem Konto gehen Kontonummer und Abo. Der Prüfwert des Postfachs (`Access\PersonKey`) bleibt für die eingestellte Zahl von Monaten,
 * damit niemand durch Löschen und neues Anlegen des Kontos noch einmal testet; danach leert ihn die Löschregel. 0 Monate: Er geht mit dem
 * Konto. Die Zeile selbst bleibt ohne Bezug zur Person.
 *
 * Die Frist zählt ab `closed_at`. Beim Löschen des Kontos steht dort dieser Zeitpunkt, auch wenn die Testphase länger vorbei ist.
 *
 * @package CMSv2\Core\Services\Retention
 */

declare(strict_types=1);

namespace CMS\Services\Retention;

use CMS\Database;
use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

final class PersonKeyRetention
{
    public const RULE = 'membership.person_key';
    public const OPTION = 'membership_person_key_months';
    public const DEFAULT_MONTHS = 12;
    public const MAX_MONTHS = 60;

    private const DUE = 'user_id IS NULL AND person_key IS NOT NULL AND COALESCE(closed_at, ends_at) <= ?';

    private function __construct()
    {
    }

    /** Monate nach der Löschung des Kontos, 0 = sofort. Ohne lesbaren Wert gilt die Vorgabe. */
    public static function months(): int
    {
        $months = trim((string) OptionStore::getInstance()->get(self::OPTION, (string) self::DEFAULT_MONTHS));

        return ctype_digit($months) ? min(self::MAX_MONTHS, (int) $months) : self::DEFAULT_MONTHS;
    }

    public static function rule(): RetentionRule
    {
        return new RetentionRule(
            self::RULE,
            RetentionRule::text('retention.rule.' . self::RULE, 'Testphasen gelöschter Konten'),
            RetentionRule::text('retention.rule.' . self::RULE . '_desc', 'Prüfwert der E-Mail-Adresse, der eine zweite Testphase verhindert. Die Frist zählt ab dem Löschen des Kontos.'),
            // 0 Tage hieße in der Übersicht „nie“; sofort heißt: spätestens im nächsten Tageslauf.
            static fn (): int => self::ready() ? max(1, self::months() * 30) : 0,
            static fn (): int => self::countDue(),
            static fn (): int => self::prune(),
            '/admin/packages',
            RetentionRule::ACTION_ANONYMIZE,
            static function (): string {
                $months = self::months();

                return $months === 0
                    ? RetentionRule::text('retention.limit.person_key_now', 'sofort')
                    : str_replace('{count}', (string) $months, RetentionRule::text('retention.limit.person_key_months' . ($months === 1 ? '_one' : ''), $months === 1 ? '1 Monat' : '{count} Monate'));
            }
        );
    }

    /** Konto endgültig gelöscht: Bezug zum Konto entfernen, der Prüfwert bleibt bis zum Ende der Frist. */
    public static function releaseUser(int $userId): int
    {
        return $userId > 0 && self::ready() ? self::release('user_id = ?', [$userId]) : 0;
    }

    /** Dasselbe für Konten, die es nicht mehr gibt, etwa nach einem abgebrochenen Löschen oder dem Einspielen einer älteren Sicherung. */
    public static function releaseRemovedAccounts(): int
    {
        $p = Database::instance()->getPrefix();

        return self::release("user_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM {$p}users u WHERE u.id = {$p}trial_uses.user_id)", []);
    }

    public static function countDue(): int
    {
        $db = Database::instance();

        return (int) $db->get_var("SELECT COUNT(*) FROM {$db->getPrefix()}trial_uses WHERE " . self::DUE, [self::cutoff()]);
    }

    public static function prune(): int
    {
        if (!self::ready()) {
            return 0;
        }
        self::releaseRemovedAccounts();
        $db = Database::instance();

        return $db->execute("UPDATE {$db->getPrefix()}trial_uses SET person_key = NULL WHERE " . self::DUE, [self::cutoff()])->rowCount();
    }

    /** @param list<int> $params */
    private static function release(string $condition, array $params): int
    {
        $db = Database::instance();
        $key = self::months() === 0 ? ', person_key = NULL' : '';

        return $db->execute(
            "UPDATE {$db->getPrefix()}trial_uses SET user_id = NULL, subscription_id = NULL, closed_at = ?{$key} WHERE {$condition}",
            [date('Y-m-d H:i:s'), ...$params]
        )->rowCount();
    }

    private static function cutoff(): string
    {
        // Am Monatsende nicht in den nächsten Monat rutschen: 29.02.2028 minus 12 Monate ist der 28.02.2027.
        $now = new \DateTimeImmutable();
        $first = $now->modify('first day of -' . self::months() . ' months');

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min((int) $now->format('j'), (int) $first->format('t')))->format('Y-m-d H:i:s');
    }

    /** Vor dem Datenbank-Update auf v38 fehlt die Tabelle. */
    private static function ready(): bool
    {
        $db = Database::instance();

        return $db->tableExists($db->getPrefix() . 'trial_uses');
    }
}
