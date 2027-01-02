<?php
/** Innerhalb der Installation: jede Aktion und jede Feldgruppe als angemeldetes Konto wirklich ausführen, je an einer frischen Kopie. */

declare(strict_types=1);

use CMS\Database;

require_once dirname(__DIR__) . '/content-rights-fields/helfer.php';

final class Echt
{
    private const FELDER = [
        'title' => ['title', 'Neuer Titel'], 'slug' => ['slug', ''], 'text' => ['content', ''], 'excerpt' => ['excerpt', 'Neuer Auszug'], 'seo' => ['meta_title', 'Neue Meta'],
        'image' => ['featured_image', '/uploads/neu.jpg'], 'category' => ['category_id', ''], 'tags' => ['tags', 'neu'], 'byline' => ['author_display_name', 'Jemand'], 'sponsored' => ['sponsor_name', 'Firma'], 'dates' => ['expires_date', '2030-01-01'],
    ];

    /** @var list<string> Antworten des CMS, für die Fehlersuche */
    public static array $letzte = [];

    /** @return array<string, bool> wie `Rollenpflege::pruefen()`: ja oder nein */
    public static function alles(string $typ, int $vorlage, int $konto, string $sprache, int $ziel): array
    {
        $antworten = [];
        $modul = static fn (): object => Felder::modul($typ);
        $id = self::kopie($typ, $vorlage);
        $antworten['checkActions:view'] = str_contains((string) json_encode($modul()->getListData(), JSON_PARTIAL_OUTPUT_ON_ERROR), (string) Felder::zeile($id, $typ)['slug']);
        $antworten['checkActions:trash'] = ($modul()->trash($id)['success'] ?? false) === true && Felder::zeile($id, $typ)['status'] === 'trash';
        $antworten['trash:delete'] = ($modul()->deletePermanently($id, true)['success'] ?? false) === true && array_filter(Felder::zeile($id, $typ)) === [];
        if ($antworten['checkActions:trash'] === false) {
            // Ein Kollege legt ihn in den Papierkorb.
            $id = self::kopie($typ, $vorlage, 'trash');
            $antworten['trash:delete'] = ($modul()->deletePermanently($id, true)['success'] ?? false) === true;
        }
        $suffix = $sprache === 'en' ? '_en' : '';
        $id = self::kopie($typ, $vorlage);
        $antworten['checkActions:publish'] = self::speichern($typ, $id, $konto, $sprache, ['status' => 'published']) && Felder::zeile($id, $typ)['status'] === 'published';
        $neu = Felder::formular($vorlage, ['id' => '0', 'status' => 'draft', 'title' . $suffix => 'Neu ' . bin2hex(random_bytes(4)), 'slug' => '', 'slug_en' => ''], $typ, $sprache);
        $antworten['checkActions:create'] = ($modul()->save($neu, $konto)['success'] ?? false) === true;
        foreach (self::FELDER as $gruppe => [$feld, $wert]) {
            if ($gruppe === 'seo' && $sprache !== 'de') {
                continue; // Englische SEO-Angaben haben ihr eigenes Formular unter „Übersetzungen“.
            }
            $feld .= in_array($gruppe, ['title', 'slug', 'text', 'excerpt'], true) ? $suffix : '';
            $wert = match ($gruppe) {
                'text' => Felder::text('Neuer Text'),
                'category' => (string) $ziel,
                'slug' => 'neue-adresse-' . bin2hex(random_bytes(4)),
                default => $wert,
            };
            $id = self::kopie($typ, $vorlage);
            $vorher = Felder::modul($typ)->currentFields($id) ?? [];
            if (!array_key_exists($feld, $vorher)) {
                continue;
            }
            $gespeichert = self::speichern($typ, $id, $konto, $sprache, [$feld => $wert] + ($gruppe === 'sponsored' ? ['sponsored_enabled' => '1', 'sponsored_label' => 'anzeige'] : []));
            $antworten['checkFields:' . $gruppe] = $gespeichert && (Felder::modul($typ)->currentFields($id)[$feld] ?? null) != $vorher[$feld];
        }
        // „Bearbeiten“ heißt: Mindestens ein Feld dieser Sprache lässt sich ändern. Gemeinsame Felder zählen zu Deutsch.
        $antworten['checkActions:edit'] = array_any($antworten, static fn (bool $ja, string $frage): bool => $ja && str_starts_with($frage, 'checkFields:') && ($sprache === 'de' || in_array(substr($frage, 12), ['title', 'slug', 'text', 'excerpt'], true)));

        return $antworten;
    }

    private static function speichern(string $typ, int $id, int $konto, string $sprache, array $werte): bool
    {
        $ergebnis = Felder::modul($typ)->save(Felder::formular($id, $werte, $typ, $sprache), $konto);
        self::$letzte[] = implode(',', array_keys($werte)) . ': ' . ($ergebnis['message'] ?? $ergebnis['error'] ?? '');

        return ($ergebnis['success'] ?? false) === true;
    }

    private static function kopie(string $typ, int $vorlage, string $status = ''): int
    {
        $zeile = Felder::zeile($vorlage, $typ);
        $zufall = bin2hex(random_bytes(5));
        $zeile = array_diff_key($zeile, ['id' => 1], array_flip(Database::instance()->get_col("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_{$typ}s' AND EXTRA LIKE '%GENERATED%'")));
        $werte = ['slug' => 'kopie-' . $zufall, 'slug_en' => 'copy-' . $zufall] + ($status !== '' ? ['status' => $status] : []) + $zeile;
        $db = Database::instance();
        $db->execute('INSERT INTO cms_' . $typ . 's (`' . implode('`, `', array_keys($werte)) . '`) VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')', array_values($werte));

        return (int) $db->getPdo()->lastInsertId();
    }
}
