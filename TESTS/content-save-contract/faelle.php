<?php
/**
 * Teil von content-save-contract: führt die Fälle im Prozess der Testinstallation aus und gibt je Fall aus, was der Aufruf bewirkt hat
 * (Antwort, geänderte Zeilen aller Tabellen, verschobene Dateien, ausgelöste Hooks mit Speicherdaten).
 *
 * Aufgerufen von run.php über LiveSite::runPhp(); Ausgabe ist JSON zwischen zwei Markierungen.
 */

declare(strict_types=1);

use CMS\Auth;
use CMS\Database;
use CMS\Hooks;

\CMS\Bootstrap::instance();
require_once ABSPATH . 'admin/modules/posts/PostsModule.php';
require_once ABSPATH . 'admin/modules/pages/PagesModule.php';

final class Vertrag
{
    /** Jede Anfrage hinterlässt hier Spuren, die nichts mit dem Speichern zu tun haben. */
    private const LAUFENDES = ['cms_sessions', 'cms_page_views', 'cms_cron_runs', 'cms_performance_metrics'];

    /** @var array<string, mixed> */
    public static array $faelle = [];
    /** @var list<mixed> */
    private static array $ablauf = [];
    /** @var array<string, int> Name => ID */
    public static array $konten = [];
    private static int $nummer = 0;

    public static function db(): Database
    {
        return Database::instance();
    }

    public static function als(string $konto): int
    {
        $user = self::db()->get_row('SELECT * FROM cms_users WHERE id = ?', [self::$konten[$konto]]);
        (new ReflectionProperty(Auth::class, 'currentUser'))->setValue(Auth::instance(), $user);

        return self::$konten[$konto];
    }

    /** Legt eine Zeile direkt an, damit der Ausgangsstand nicht vom geprüften Code abhängt. */
    public static function zeile(string $tabelle, array $werte): int
    {
        $db = self::db();
        $db->execute("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')', array_values($werte));

        return (int) $db->lastInsertId();
    }

    /** @param Closure(): mixed $aufruf */
    public static function fall(string $name, Closure $aufruf): void
    {
        if (isset(self::$faelle[$name])) {
            throw new LogicException('Fall doppelt: ' . $name);
        }
        $vorher = self::tabellen();
        $dateien = self::dateien();
        $hooks = (new ReflectionProperty(Hooks::class, 'firedActions'))->getValue();
        self::$ablauf = [];
        try {
            $antwort = $aufruf();
        } catch (Throwable $e) {
            $antwort = ['AUSNAHME' => $e::class . ': ' . $e->getMessage()];
        }
        $ausgeloest = [];
        foreach ((new ReflectionProperty(Hooks::class, 'firedActions'))->getValue() as $hook => $anzahl) {
            if ($anzahl !== ($hooks[$hook] ?? 0)) {
                $ausgeloest[$hook] = $anzahl - ($hooks[$hook] ?? 0);
            }
        }
        ksort($ausgeloest);
        self::$faelle[$name] = self::festschreiben([
            'antwort' => $antwort,
            'ablauf' => self::$ablauf,
            'hooks' => $ausgeloest,
            'zeilen' => self::unterschied($vorher, self::tabellen()),
            'dateien' => ['weg' => array_values(array_diff($dateien, self::dateien())), 'neu' => array_values(array_diff(self::dateien(), $dateien))],
        ]);
    }

    public static function beobachten(): void
    {
        foreach (['post', 'page'] as $art) {
            Hooks::addFilter("cms_prepare_{$art}_save_payload", static function (mixed $payload, mixed $post = [], mixed $id = 0, mixed $user = 0) use ($art): mixed {
                self::$ablauf[] = ["cms_prepare_{$art}_save_payload", $payload, $id, $user, self::kurz($post), self::db()->getPdo()->inTransaction()];

                return $payload;
            }, 1);
            Hooks::addAction("cms_after_{$art}_save", static function (mixed $id = 0, mixed $payload = [], mixed $post = []) use ($art): void {
                $vorbereitet = self::$ablauf[array_key_last(self::$ablauf) ?? 0][1] ?? null;
                $anders = is_array($vorbereitet) && is_array($payload)
                    ? ['weg' => array_keys(array_diff_key($vorbereitet, $payload)), 'anders' => array_filter($payload, static fn (mixed $wert, string $feld): bool => !array_key_exists($feld, $vorbereitet) || $wert !== $vorbereitet[$feld], ARRAY_FILTER_USE_BOTH)]
                    : $payload;
                self::$ablauf[] = ["cms_after_{$art}_save", $id, $anders, self::kurz($post), self::db()->getPdo()->inTransaction()];
            }, 1);
            Hooks::addAction("cms_after_{$art}_copy_de_to_en", static function (mixed ...$args) use ($art): void {
                self::$ablauf[] = ["cms_after_{$art}_copy_de_to_en", ...$args];
            }, 1);
        }
        Hooks::addAction('cms_content_status_changed', static function (mixed ...$args): void {
            self::$ablauf[] = ['cms_content_status_changed', ...$args];
        }, 1);
    }

    /** Formulardaten gehen unverändert an die Hooks; es genügt, eine Abweichung zu bemerken. */
    private static function kurz(mixed $post): string
    {
        if (is_array($post)) {
            // Die nächste Wiedervorlage zählt vom Tag des Laufs an.
            array_walk_recursive($post, static function (mixed &$wert): void {
                $tag = is_string($wert) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $wert) === 1 ? (int) strtotime($wert) - time() : 0;
                $wert = $tag > 0 && $tag < 370 * 86400 ? '<später>' : $wert;
            });
        }

        return is_array($post) ? count($post) . ':' . substr(hash('sha256', (string) json_encode($post)), 0, 12) : gettype($post);
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    private static function tabellen(): array
    {
        static $schluessel = [];
        $pdo = self::db()->getPdo();
        $alle = [];
        // Einige Tabellen entstehen erst beim ersten Gebrauch, deshalb jedes Mal neu nachsehen.
        foreach (array_diff($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), self::LAUFENDES) as $tabelle) {
            $spalten = $schluessel[$tabelle] ??= array_column($pdo->query("SHOW KEYS FROM `{$tabelle}` WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_ASSOC), 'Column_name');
            foreach ($pdo->query("SELECT * FROM `{$tabelle}`")->fetchAll(PDO::FETCH_ASSOC) as $zeile) {
                if ($tabelle === 'cms_settings') {
                    unset($zeile['id']); // Einstellungen werden ersetzt; die Nummer hängt vom Zeitpunkt ab.
                    $alle[$tabelle][$zeile['option_name']] = $zeile;
                    continue;
                }
                $alle[$tabelle][implode('|', array_map(static fn (string $spalte): string => (string) $zeile[$spalte], $spalten))] = $zeile;
            }
        }

        return $alle;
    }

    /** @return array<string, array<string, mixed>> Tabelle => Schlüssel => geänderte Spalten, neue Zeile ohne leere Spalten oder „gelöscht“ */
    private static function unterschied(array $vorher, array $nachher): array
    {
        $ergebnis = [];
        foreach (array_unique([...array_keys($vorher), ...array_keys($nachher)]) as $tabelle) {
            foreach (($vorher[$tabelle] ?? []) + ($nachher[$tabelle] ?? []) as $schluessel => $egal) {
                $alt = $vorher[$tabelle][$schluessel] ?? null;
                $neu = $nachher[$tabelle][$schluessel] ?? null;
                if ($alt === $neu) {
                    continue;
                }
                $eintrag = $neu === null ? 'gelöscht' : array_filter($neu, static fn (mixed $wert): bool => $wert !== null);
                if ($alt !== null && $neu !== null) {
                    // Ein Zeitpunkt dieses Laufs gegen einen anderen: ob die Sekunde umspringt, ist Zufall.
                    $eintrag = array_filter($neu, static fn (mixed $wert, string $spalte): bool => $wert !== $alt[$spalte] && ($wert === null || self::ohneZeit($wert) !== self::ohneZeit($alt[$spalte])), ARRAY_FILTER_USE_BOTH);
                }
                if (isset($eintrag['fingerprint']) && str_contains(implode("\n", $neu), SITE_URL)) {
                    $eintrag['fingerprint'] = '(enthält die Adresse)';
                }
                if ($eintrag !== []) {
                    $ergebnis[$tabelle][$schluessel] = $eintrag;
                }
            }
        }
        ksort($ergebnis);

        return $ergebnis;
    }

    /** @return list<string> */
    private static function dateien(): array
    {
        $liste = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH . 'uploads', FilesystemIterator::SKIP_DOTS)) as $datei) {
            $liste[] = substr($datei->getPathname(), strlen(ABSPATH));
        }
        sort($liste);

        return $liste;
    }

    /** Zeitpunkte des Laufs und die Adresse der Installation durch feste Werte ersetzen, auch in Texten und JSON. */
    private static function ohneZeit(mixed $wert): mixed
    {
        if (is_int($wert)) {
            return abs($wert - time()) < 900 ? '<jetzt>' : $wert;
        }
        if (!is_string($wert)) {
            return $wert;
        }
        $ersetzen = static function (int $zeit, string $text): string {
            $abstand = $zeit - time();

            return abs($abstand) < 900 ? '<jetzt>' : ($abstand > 0 && $abstand < 370 * 86400 ? '<später>' : $text);
        };
        $wert = (string) preg_replace('/\benc:v\d:[\w:-]+/', '<verschlüsselt>', $wert);
        // MySQL 8 nennt vor dem Schlüssel die Tabelle, MariaDB nicht.
        $wert = (string) preg_replace("/(Duplicate entry '[^']*' for key ')\w+\./", '$1', $wert);
        $wert = str_replace([SITE_URL, str_replace('/', '\\/', SITE_URL)], '<adresse>', $wert);
        $wert = (string) preg_replace_callback('/\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:[+-]\d{2}:\d{2}|Z)?|\d{2}\.\d{2}\.\d{4},? \d{2}:\d{2}/', static fn (array $treffer): string
            => $ersetzen((int) strtotime(str_replace(',', '', $treffer[0])), $treffer[0]), $wert);

        return (string) preg_replace_callback('/\b1[789]\d{8}\b/', static fn (array $treffer): string => $ersetzen((int) $treffer[0], $treffer[0]), $wert);
    }

    private static function festschreiben(mixed $wert): mixed
    {
        if (is_object($wert)) {
            $wert = (array) $wert;
        }
        if (is_array($wert)) {
            return array_map(self::festschreiben(...), $wert);
        }
        $wert = self::ohneZeit($wert);

        return is_string($wert) && mb_strlen($wert) > 180 ? mb_substr($wert, 0, 120) . '… #' . substr(hash('sha256', $wert), 0, 12) : $wert;
    }

    public static function naechste(): int
    {
        return ++self::$nummer;
    }
}

$db = Database::instance();
foreach ($db->get_results('SELECT id, username FROM cms_users') as $konto) {
    Vertrag::$konten[$konto->username] = (int) $konto->id;
}
$kategorie = static fn (string $slug): int => (int) $db->get_var('SELECT id FROM cms_post_categories WHERE slug = ?', [$slug]);
$text = static fn (string $inhalt, string $id = 'block-01', int $zeit = 1700000000000): string => (string) json_encode(
    ['time' => $zeit, 'blocks' => [['id' => $id, 'type' => 'paragraph', 'data' => ['text' => $inhalt]]], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE
);
$beschreibung = str_repeat('Beschreibung für Suchmaschinen. ', 4) . 'Ende.';

Vertrag::als('admin');
$beitraege = new PostsModule();
$seiten = new PagesModule();
Vertrag::beobachten();

$seo = ['focus_keyphrase' => 'Fokus', 'keywords' => 'eins, zwei', 'canonical_url' => 'https://example.test/kanonisch', 'robots_index' => '0', 'robots_follow' => '1',
    'og_title' => 'OG <b>Titel</b>', 'og_description' => 'OG Text', 'og_image' => '/uploads/og.png', 'twitter_title' => 'X Titel', 'twitter_description' => 'X Text', 'twitter_image' => '',
    'twitter_card' => 'summary', 'schema_type' => 'BlogPosting', 'sitemap_priority' => '0.7', 'sitemap_changefreq' => 'weekly', 'hreflang_group' => 'gruppe-1', 'seo_form_complete' => '1'];
$leereSeo = ['focus_keyphrase' => '', 'keywords' => '', 'canonical_url' => '', 'robots_index' => '1', 'robots_follow' => '1', 'og_title' => '', 'og_description' => '', 'og_image' => '',
    'twitter_title' => '', 'twitter_description' => '', 'twitter_image' => '', 'twitter_card' => 'summary_large_image', 'schema_type' => '', 'sitemap_priority' => '', 'sitemap_changefreq' => '',
    'hreflang_group' => '', 'seo_form_complete' => '1'];

require __DIR__ . '/faelle-beitraege.php';
require __DIR__ . '/faelle-seiten.php';

echo '@@', json_encode(['faelle' => Vertrag::$faelle, 'spalten' => array_map(
    static fn (string $tabelle): array => $db->getPdo()->query("SHOW COLUMNS FROM `{$tabelle}`")->fetchAll(PDO::FETCH_COLUMN),
    array_combine($tabellen = $db->getPdo()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), $tabellen)
)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), '@@';
