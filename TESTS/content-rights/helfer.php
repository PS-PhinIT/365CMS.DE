<?php
/** Hilfen innerhalb der Installation (LiveSite::runPhp): Regeln, Inhalte, Rollen und gezählte Abfragen. */

declare(strict_types=1);

use CMS\Database;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\ContentRuleRepository;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\OptionStore;

require_once ABSPATH . 'includes/functions.php';
ini_set('error_log', '/dev/null');

final class Bereich
{
    public const ALLE = ['view', 'create', 'edit', 'publish', 'trash', 'delete'];

    /** Regel an der Prüfung vorbei in die Tabelle. */
    public static function regel(array $werte = [], array $kategorien = []): int
    {
        static $nummer = 0;
        $db = Database::instance();
        $werte += ['role' => 'editor', 'content_type' => 'post', 'name' => 'Regel ' . ++$nummer, 'category_mode' => 'selected', 'include_children' => 1, 'actions' => implode(',', self::ALLE),
            'created_at' => '2027-01-01 10:00:00', 'updated_at' => '2027-01-01 10:00:00'];
        $db->execute('INSERT INTO cms_role_content_rules (' . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')', array_values($werte));
        $id = (int) $db->getPdo()->lastInsertId();
        foreach ($kategorien as $kategorie) {
            $db->execute('INSERT INTO cms_role_content_rule_categories (rule_id, category_id) VALUES (?, ?)', [$id, $kategorie]);
        }
        self::merker();

        return $id;
    }

    public static function leeren(): void
    {
        $db = Database::instance();
        $db->execute('DELETE FROM cms_role_content_rule_categories');
        $db->execute('DELETE FROM cms_role_content_rules');
        self::merker();
    }

    public static function merker(): void
    {
        RuleFlags::recount(Database::instance());
        self::frisch();
    }

    /** Wie zu Beginn eines Aufrufs. */
    public static function frisch(): void
    {
        ContentRuleRepository::flush();
        OptionStore::getInstance()->flush();
    }

    public static function kategorie(string $name, int $eltern = 0): int
    {
        $db = Database::instance();
        $db->execute('INSERT INTO cms_post_categories (name, slug, parent_id) VALUES (?, ?, ?)', [$name, strtolower($name) . '-' . bin2hex(random_bytes(3)), $eltern > 0 ? $eltern : null]);

        return (int) $db->getPdo()->lastInsertId();
    }

    public static function beitrag(?int $kategorie = null, int $autor = 1, string $tabelle = 'posts', array $werte = []): int
    {
        $db = Database::instance();
        $werte += ['title' => 'Beitrag', 'slug' => 'b-' . bin2hex(random_bytes(6)), 'content' => '', 'status' => 'draft', 'author_id' => $autor]
            + ($tabelle === 'content_entries' ? [] : ['category_id' => $kategorie]);
        $db->execute("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')', array_values($werte));

        return (int) $db->getPdo()->lastInsertId();
    }

    public static function darf(string $rolle, string $aktion, int $id, int $konto = 0, ?string $sprache = null, ?string $feld = null, string $typ = 'post'): string
    {
        $antwort = ContentRights::decide(RightsActor::forRole($rolle, $konto), $aktion, RightsSubject::load($typ, $id) ?? throw new LogicException('Inhalt fehlt'), $sprache, $feld);

        return $antwort->allowed ? 'ja' : $antwort->reason;
    }

    /** Lesende Anweisungen, die `$arbeit` an den Server schickt. */
    public static function abfragen(Closure $arbeit): int
    {
        $stand = static fn (): int => (int) Database::instance()->getPdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
        $vorher = $stand();
        $arbeit();

        return $stand() - $vorher;
    }

    public static function antworte(mixed $wert): void
    {
        echo '@@' . json_encode($wert, JSON_UNESCAPED_UNICODE) . '@@';
    }
}
