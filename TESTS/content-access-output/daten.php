<?php
/** Inhalte für run.php, läuft in der Installation. Mit `$regeln` tragen sie Zugriffsregeln, sonst sind dieselben Inhalte ohne Regel. */

declare(strict_types=1);

use CMS\Database;

/** @return array<string, int|string> Name => Nummer */
function ausgabe_daten(bool $regeln): array
{
    $db = Database::instance();
    foreach (['content_translations', 'comments', 'custom_fields', 'custom_field_groups', 'post_tag_rel', 'post_tags', 'post_category_rel'] as $tabelle) {
        $db->execute("DELETE FROM cms_{$tabelle}");
    }
    $regel = $regeln ? Zugriff::regel(['plan' => 42]) : null;
    $absatz = static fn (string $text, string $modus = ''): array => ['id' => substr(md5($text . $modus), 0, 10), 'type' => 'paragraph', 'data' => ['text' => $text]]
        + ($modus !== '' && $regel !== null ? ['tunes' => ['cmsAccess' => ['rule' => $regel, 'mode' => $modus]]] : []);
    $text = static fn (array ...$bloecke): string => (string) json_encode(['time' => 1, 'version' => '2.30', 'blocks' => $bloecke], JSON_UNESCAPED_UNICODE);
    $geheim = $text($absatz(Zugriff::WORT . ' im Text'));

    $gruppe = Zugriff::einfuegen('custom_field_groups', ['name' => 'Angaben', 'slug' => 'angaben', 'target_types_json' => '["post","page","rezept"]']);
    foreach (['feld_geheim' => '{}', 'feld_offen' => '{"teaser":true}'] as $schluessel => $einstellung) {
        Zugriff::einfuegen('custom_fields', ['group_id' => $gruppe, 'name' => $schluessel, 'field_key' => $schluessel, 'type' => 'text', 'settings_json' => $einstellung, 'is_searchable' => 1]);
    }
    CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository::getInstance()->forget();
    $felder = '{"v":1,"fields":{"feld_geheim":"Feldwort","feld_offen":"Teaserfeld"}}';

    $ids = ['regel' => (int) $regel, 'kategorie' => Zugriff::kategorie('Technik')];
    $db->execute("UPDATE cms_post_categories SET slug = 'technik' WHERE id = ?", [$ids['kategorie']]);
    $ids['tag'] = Zugriff::einfuegen('post_tags', ['name' => 'Merkmal', 'slug' => 'merkmal']);
    $beitrag = static function (array $werte) use (&$ids, $geheim): int {
        $id = Zugriff::inhalt($werte + ['title_en' => $werte['title'] . ' english', 'slug_en' => $werte['slug'] . '-en', 'content' => $geheim, 'content_en' => $geheim, 'excerpt' => '', 'category_id' => $ids['kategorie'], 'tags' => 'Merkmal', 'allow_comments' => 1]);
        Zugriff::einfuegen('post_tag_rel', ['post_id' => $id, 'tag_id' => $ids['tag']]);

        return $id;
    };
    $ids['offen'] = $beitrag(['title' => 'Offentitel', 'slug' => 'offen', 'published_at' => '2026-03-01 10:00:00',
        'content' => $text($absatz('Offenwort'), $absatz('Blockwort', 'only'), $absatz('Gegenwort', 'except')), 'content_en' => $text($absatz('Offenwort'), $absatz('Blockwort', 'only'))]);
    $ids['teaser'] = $beitrag(['title' => 'Teasertitel', 'slug' => 'teaser', 'published_at' => '2026-02-01 10:00:00', 'custom_fields_json' => $felder, 'access_rule_id' => $regel]);
    $ids['privat'] = $beitrag(['title' => 'Privattitel', 'slug' => 'privat-regel', 'status' => 'private', 'access_rule_id' => $regel]);
    $ids['privat_ohne'] = $beitrag(['title' => 'Altprivat', 'slug' => 'privat-alt', 'status' => 'private']);
    $ids['privat_geplant'] = $beitrag(['title' => 'Kommtnoch', 'slug' => 'privat-geplant', 'status' => 'private', 'published_at' => date('Y-m-d H:i:s', time() + 864000), 'access_rule_id' => $regel]);
    $ids['seite'] = Zugriff::inhalt(['title' => 'Seitentitel', 'title_en' => 'Pagetitle', 'slug' => 'seite-regel', 'slug_en' => 'page-rule', 'excerpt' => '', 'custom_fields_json' => $felder, 'access_rule_id' => $regel], 'pages');
    $ids['seite_privat'] = Zugriff::inhalt(['title' => 'Seiteprivat', 'title_en' => 'Pageprivate', 'slug' => 'seite-privat', 'slug_en' => 'page-private', 'excerpt' => '', 'status' => 'private', 'access_rule_id' => $regel], 'pages');
    $typ = (int) $db->get_var("SELECT id FROM cms_content_types WHERE slug = 'rezept'");
    $ids['rezept'] = Zugriff::inhalt(['content_type_id' => $typ, 'title' => 'Rezepttitel', 'slug' => 'rezept-regel', 'excerpt' => '', 'custom_fields_json' => $felder, 'access_rule_id' => $regel], 'content_entries');
    $ids['rezept_privat'] = Zugriff::inhalt(['content_type_id' => $typ, 'title' => 'Rezeptprivat', 'slug' => 'rezept-privat', 'excerpt' => '', 'status' => 'private', 'access_rule_id' => $regel], 'content_entries');
    $db->execute("INSERT INTO cms_content_translations (entity_type, entity_id, locale, slug, title, content_json, excerpt, status, meta_json, created_at, updated_at, published_at)
        VALUES ('post', ?, 'fr', 'titre-fr', 'Titre', ?, '', 'published', '{}', '2026-02-01 10:00:00', '2026-02-01 10:00:00', '2026-02-01 10:00:00')", [$ids['teaser'], $geheim]);
    foreach (['teaser', 'privat', 'offen'] as $name) {
        $ids['kommentar_' . $name] = Zugriff::einfuegen('comments', ['post_id' => $ids[$name], 'author' => 'Leserin', 'author_email' => 'leserin@example.test', 'content' => 'Kommentarwort', 'status' => 'approved']);
    }
    Zugriff::merker();
    foreach (['offen', 'teaser', 'privat', 'privat_ohne', 'privat_geplant'] as $name) {
        foreach (['de', 'en'] as $sprache) {
            $ids["url_{$name}_{$sprache}"] = (string) parse_url(CMS\Services\PermalinkService::getInstance()->buildPostUrl(Zugriff::zeile($ids[$name]), $sprache), PHP_URL_PATH);
        }
    }

    return $ids;
}

/** Dokumentindizes aller Typen neu aufbauen; `$format` 2 = Aufbau vor 4.6.1. */
function ausgabe_index(int $format = 3): int
{
    $suche = CMS\Services\SearchService::getInstance();
    $zahl = 0;
    foreach (CMS\Services\Search\SearchIndexService::getInstance()->providers() as $typ => $anbieter) {
        foreach (['de', 'en', 'fr'] as $sprache) {
            $suche->dropDocumentIndex($typ, $sprache);
            $suche->createDocumentIndex($typ, $sprache);
            if ($format === 2) {
                $datei = (new ReflectionProperty($suche, 'storagePath'))->getValue($suche) . $suche::documentIndexFile($typ, $sprache, true);
                (new PDO('sqlite:' . $datei))->exec("UPDATE info SET value = '2' WHERE key = 'cms_format'");
            }
            $zahl += $suche->writeDocuments($typ, $sprache, $anbieter->documents($sprache, 0, 200), true);
            $suche->activateDocumentIndex($typ, $sprache);
        }
    }

    return $zahl;
}

function ausgabe_index_weg(): void
{
    foreach (CMS\Services\SearchService::getInstance()->listDocumentIndices() as $index) {
        CMS\Services\SearchService::getInstance()->dropDocumentIndex((string) $index['type'], (string) $index['locale']);
    }
}
