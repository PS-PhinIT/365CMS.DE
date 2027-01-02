<?php
/** Hilfen innerhalb der Installation: Regeln für „News“ und „Technik“, Inhalte beider Bereiche, angemeldete Konten. */

declare(strict_types=1);

use CMS\Services\Content\Drafts\DraftKey;

require_once dirname(__DIR__) . '/content-releases/helfer.php';
require_once dirname(__DIR__) . '/content-rights/helfer.php';

final class Wege
{
    public const ALLES = 'view,create,edit,publish,trash,delete';

    /** Regeln für `nachrichten` an News und für `technikteam` an Technik; `$anders` ändert die der Nachrichten. */
    public static function regeln(array $anders = [], array $typen = ['post', 'page']): void
    {
        Bereich::leeren();
        foreach ($typen as $typ) {
            Bereich::regel($anders + ['role' => 'nachrichten', 'content_type' => $typ, 'actions' => self::ALLES], [Fassung::kategorie('news')]);
            Bereich::regel(['role' => 'technikteam', 'content_type' => $typ, 'actions' => self::ALLES], [Fassung::kategorie('technik')]);
        }
        self::frisch();
    }

    /** Wie ein neuer Aufruf: Was Dienste sich je Aufruf merken, ist weg. */
    public static function frisch(): void
    {
        Bereich::frisch();
        (new ReflectionProperty(CMS\Services\Content\ContentWorkflow::class, 'instance'))->setValue(null, null);
    }

    /** Angemeldetes Konto, auch in der Sitzung. */
    public static function als(string $konto): int
    {
        $id = Fassung::als($konto);
        $_SESSION['user_id'] = $id;
        $_SESSION['user_role'] = (string) Fassung::db()->get_var('SELECT role FROM cms_users WHERE id = ?', [$id]);
        self::frisch();

        return $id;
    }

    /** @return list<DraftKey> */
    public static function beitraege(string $bereich, int $anzahl, array $werte = []): array
    {
        return array_map(static fn (int $nummer): DraftKey => Fassung::beitrag($werte + ['title' => ucfirst($bereich) . '-Beitrag ' . $nummer, 'category_id' => Fassung::kategorie($bereich)]), range(1, $anzahl));
    }

    public static function spalte(DraftKey $key, string $spalte, string $tabelle = 'posts'): mixed
    {
        return Fassung::db()->get_var("SELECT {$spalte} FROM cms_{$tabelle} WHERE id = ?", [$key->id]);
    }

    /** Alles, was die Antwort zeigt. */
    public static function text(array $antwort): string
    {
        return (string) json_encode($antwort, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function leereInhalte(): void
    {
        foreach (['posts', 'pages', 'content_entries', 'content_drafts', 'content_notes', 'content_translations', 'content_approval_runs', 'content_releases', 'content_release_items', 'mail_queue', 'notifications'] as $tabelle) {
            Fassung::db()->execute("DELETE FROM cms_{$tabelle}");
        }
    }
}
