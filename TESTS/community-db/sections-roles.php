<?php
/**
 * Abschnitt `roles-tx` (4.2.X, 42X-01) für `TESTS/community-db/run.php`: Rollenrechte aus der Datenbank innerhalb einer Transaktion.
 *
 * Gefunden bei der Abnahme mit dem Theme `cms-phinit` auf MariaDB 10.11: Die übrigen Abschnitte setzen die Rechte der Rollen als
 * Closure ein (`CDB_ROLE_CAPS`); der Betrieb liest sie über `cms_load_role_capabilities()`, und diese rief bei jedem Aufruf
 * `cms_ensure_role_permissions_table()` mit `CREATE TABLE IF NOT EXISTS`. `CommunityAccess::can(fresh)` fragt in der Transaktion von
 * `TopicService::create()` Rechte ab, die in der Anfrage noch nicht zwischengespeichert waren. Unter MySQL/MariaDB beendet jede
 * CREATE-TABLE-Anweisung eine offene Transaktion (impliziter COMMIT): Die Sperren fielen weg, Thema und Beitrag wurden einzeln
 * festgeschrieben, `commit()` scheiterte mit „There is no active transaction“, und das Mitglied sah „Das hat leider nicht geklappt“,
 * obwohl das Thema (ohne Zählerstand) gespeichert war.
 *
 *   (1) `cms_ensure_role_permissions_table()` in einer offenen Transaktion: die Transaktion bleibt offen, ein Rollback nimmt zurück.
 *   (2) Ende-zu-Ende mit der echten Rechtequelle (`roles.php`, Standard-Closure von `CommunityAccess`): ein Mitglied legt ein Thema an,
 *       das Ergebnis ist ein Erfolg, Zähler stimmen, keine offene Transaktion bleibt zurück.
 *
 * Geladen von `run.php` (nutzt `cdbSection()`, `CdbWorld`, `cdbOpenForum()`, `cdbAudit()`).
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

use CMS\Database;
use CMS\Services\Community\Service\CommunityAccess;
use CMS\Services\Community\Service\TopicService;
use CMS\Services\Community\Support\Settings;

require_once ABSPATH . 'includes/functions/roles.php';

/** Setzt die gemeinsame `Database`-Instanz (die Rechtequelle `roles.php` liest über `Database::instance()`); gibt die vorige zurück. */
function cdbSwapDatabaseInstance(?Database $db): ?Database
{
    $property = new \ReflectionProperty(Database::class, 'instance');
    $previous = $property->getValue();
    $property->setValue(null, $db);

    return $previous;
}

cdbSection('roles-tx', 'Rollenrechte aus der Datenbank in einer Transaktion (42X-01): kein impliziter COMMIT durch CREATE TABLE', static function (): void {
    $w = new CdbWorld(['new_member_approval_posts' => 0]);
    $db = $w->db;
    $pdo = $db->getPdo();
    $previous = cdbSwapDatabaseInstance($db);
    try {
        // Tabelle anlegen wie Installation und Schema (außerhalb einer Transaktion), Rechte der Rolle `member` wie CommunityCapabilities.
        cms_ensure_role_permissions_table($db);
        foreach (CDB_ROLE_CAPS['member'] as $capability) {
            $db->execute('INSERT INTO cms_role_permissions (role, capability, granted) VALUES (?, ?, 1)', ['member', $capability]);
        }

        // (1) Prüfung direkt an der Funktion
        $forum = cdbOpenForum($db);
        $pdo->beginTransaction();
        $db->execute('UPDATE cms_community_forums SET topic_count = 99 WHERE id = ?', [$forum]);
        cms_ensure_role_permissions_table($db);
        $open = $pdo->inTransaction();
        if ($open) {
            $pdo->rollBack();
        }
        T::check($open, 'cms_ensure_role_permissions_table() in einer offenen Transaktion: die Transaktion bleibt offen (kein impliziter COMMIT)');
        T::same(0, (int) $w->forum($forum)['topic_count'], 'Rollback nimmt die Änderung vor dem Aufruf zurück');

        // (2) Ende-zu-Ende: echte Rechtequelle (Standard-Closure, kein CDB_ROLE_CAPS), frische Zwischenspeicher wie eine neue Anfrage
        $settings = Settings::fromArray(['new_member_approval_posts' => 0]);
        $clock = static fn (): int => cdbAt();
        $access = new CommunityAccess($db, $settings, null, static fn (): bool => true, $clock, static fn (int $userId): bool => true);
        $can = static fn (?int $userId, string $action, array $context) => $access->can($userId, $action, $context);
        $topics = new TopicService($db, $settings, $clock, $can, static function (): void {
        });
        $user = $db->user();
        $result = $topics->create($user, $forum, 'Erstes Thema mit Rechten aus der Datenbank', 'Ein Beitrag, dessen Rechte die Rolle liefert.');
        T::check(!empty($result['success']), 'Mitglied legt mit Rechten aus role_permissions ein Thema an: Erfolg', 'Ergebnis ' . json_encode($result));
        T::check(!$pdo->inTransaction(), 'danach keine offene Transaktion');
        T::same([1, 1], [$db->count('community_topics'), $db->count('community_posts')], 'genau ein Thema und ein Beitrag');
        T::same([], cdbAudit($db), 'Zähler stimmen mit der Neuberechnung überein');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        cdbSwapDatabaseInstance($previous);
        $db->dispose();
    }
});
