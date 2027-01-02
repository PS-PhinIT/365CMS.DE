<?php
/** Hilfen innerhalb der Installation (LiveSite::runPhp): Zugriffsregeln, Inhalte, Konten, angemeldete Person und gezählte Abfragen. */

declare(strict_types=1);

use CMS\Auth;
use CMS\Database;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Access\Membership;
use CMS\Services\Content\Access\ContentRuleRepository;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\OptionStore;

require_once ABSPATH . 'includes/functions.php';
ini_set('error_log', '/dev/null');
ini_set('display_errors', '1');

final class Zugriff
{
    public const WORT = 'Geheimwort';

    /** Regel an der Prüfung vorbei in die Tabelle. Bedingungen: `['plan' => 3]` oder `[['role', 'editor'], …]`. */
    public static function regel(array $bedingungen = [], string $name = ''): int
    {
        static $nummer = 0;
        $id = self::einfuegen('access_rules', ['name' => $name !== '' ? $name : 'Regel ' . ++$nummer . ' ' . bin2hex(random_bytes(3)), 'created_at' => '2027-01-01 10:00:00', 'updated_at' => '2027-01-01 10:00:00']);
        foreach ($bedingungen as $art => $wert) {
            [$art, $wert] = is_array($wert) ? $wert : [$art, $wert];
            self::einfuegen('access_rule_conditions', ['rule_id' => $id, 'kind' => $art, 'value' => (string) $wert]);
        }
        self::merker();

        return $id;
    }

    /** @param array<string, mixed> $werte */
    public static function einfuegen(string $tabelle, array $werte): int
    {
        $db = Database::instance();
        $db->execute("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')', array_values($werte));

        return (int) $db->getPdo()->lastInsertId();
    }

    /** Alle Regeln, Zuordnungen, Vorgaben und Inhalte weg. */
    public static function leeren(): void
    {
        $db = Database::instance();
        foreach (['access_rule_conditions', 'access_rules', 'role_content_rule_categories', 'role_content_rules', 'posts', 'pages', 'content_entries', 'post_categories', 'user_subscriptions', 'user_group_members'] as $tabelle) {
            $db->execute("DELETE FROM cms_{$tabelle}");
        }
        $db->execute("UPDATE cms_settings SET option_value = '' WHERE option_name LIKE 'content_access_default_%'");
        $db->execute("UPDATE cms_content_types SET settings_json = REPLACE(settings_json, 'access_rule_id', 'frueher')");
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
        OptionStore::getInstance()->flush();
        ContentRuleRepository::flush();
        AccessRuleRepository::flush();
        ContentAccess::flush();
        Membership::flush();
        ContentTypeRepository::getInstance()->forget();
    }

    public static function kategorie(string $name, int $eltern = 0, ?int $regel = null): int
    {
        return self::einfuegen('post_categories', ['name' => $name, 'slug' => strtolower($name) . '-' . bin2hex(random_bytes(4)), 'parent_id' => $eltern ?: null, 'access_rule_id' => $regel]);
    }

    /** @param array<string, mixed> $werte */
    public static function inhalt(array $werte = [], string $tabelle = 'posts'): int
    {
        $text = '{"blocks":[{"type":"paragraph","data":{"text":"' . self::WORT . '"}}]}';
        $werte += ['title' => 'Titel', 'slug' => 'i-' . bin2hex(random_bytes(6)), 'content' => $text, 'content_en' => $text, 'excerpt' => 'Auszug', 'status' => 'published', 'author_id' => 1, 'published_at' => '2026-01-01 10:00:00'];

        return self::einfuegen($tabelle, $werte);
    }

    public static function zeile(int $id, string $tabelle = 'posts'): array
    {
        return (array) Database::instance()->get_row("SELECT * FROM cms_{$tabelle} WHERE id = ?", [$id]);
    }

    /** Diese Person ist angemeldet; 0 = Gast. */
    public static function als(int $konto): void
    {
        $auth = Auth::instance();
        $person = $konto > 0 ? Database::instance()->get_row('SELECT * FROM cms_users WHERE id = ?', [$konto]) : null;
        (new ReflectionProperty(Auth::class, 'currentUser'))->setValue($auth, $person);
        ContentAccess::flush();
    }

    public static function urteil(int $id, string $tabelle = 'posts', ?string $typ = null): string
    {
        return ContentAccess::decide(self::zeile($id, $tabelle), $typ ?? ['posts' => 'post', 'pages' => 'page'][$tabelle] ?? 'content_entry')->state;
    }

    public static function abo(int $konto, int $paket, array $werte = []): int
    {
        return self::einfuegen('user_subscriptions', $werte + ['user_id' => $konto, 'plan_id' => $paket, 'status' => 'active', 'start_date' => '2026-01-01 10:00:00', 'end_date' => null]);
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
