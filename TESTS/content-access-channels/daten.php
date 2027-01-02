<?php
/** Inhalte für run.php, läuft in der Installation. Mit `$regeln` tragen sie Zugriffsregeln, sonst sind sie alle öffentlich oder privat. */

declare(strict_types=1);

use CMS\Database;

/** @return array<string, int|string> Name => Nummer */
function kanal_daten(bool $regeln): array
{
    $db = Database::instance();
    foreach (['content_translations', 'site_tables', 'reusable_blocks', 'media_usage'] as $tabelle) {
        $db->execute("DELETE FROM cms_{$tabelle}");
    }
    $regel = $regeln ? Zugriff::regel(['plan' => 42]) : null;
    $ohne = $regeln ? Zugriff::regel(['plan' => 42]) : null;
    if ($ohne !== null) {
        $db->execute("UPDATE cms_access_rules SET settings_json = '{\"index_teaser\":false}' WHERE id = ?", [$ohne]);
    }
    $absatz = static fn (string $text, ?int $nur = null): array => ['id' => substr(md5($text), 0, 10), 'type' => 'paragraph', 'data' => ['text' => $text]] + ($nur !== null ? ['tunes' => ['cmsAccess' => ['rule' => $nur, 'mode' => 'only']]] : []);
    $bild = static fn (string $pfad, ?int $nur = null): array => ['id' => substr(md5($pfad), 0, 10), 'type' => 'image', 'data' => ['file' => ['url' => '/uploads/' . $pfad], 'caption' => 'Bild']] + ($nur !== null ? ['tunes' => ['cmsAccess' => ['rule' => $nur, 'mode' => 'only']]] : []);
    $text = static fn (array ...$bloecke): string => (string) json_encode(['time' => 1, 'version' => '2.30', 'blocks' => $bloecke], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $tabelle = static fn (string $name): int => Zugriff::einfuegen('site_tables', ['table_name' => $name, 'table_slug' => 't-' . bin2hex(random_bytes(4)), 'description' => '', 'columns_json' => '[{"label":"Spalte"}]', 'rows_json' => '[{"Spalte":"Wert"}]', 'settings_json' => '{"allow_export_csv":true}']);
    $frisch = date('Y-m-d H:i:s', time() - 3600);
    $ids = ['tabelle_gesperrt' => $tabelle('Gesperrt'), 'tabelle_block' => $tabelle('Block'), 'tabelle_offen' => $tabelle('Offen')];
    $ids['block'] = Zugriff::einfuegen('reusable_blocks', ['title' => 'Vorlage', 'content' => $text($absatz('Vorlagenwort'), $absatz('VorlagengeheimBlockwort', $regel)), 'status' => 'active', 'created_at' => $frisch, 'updated_at' => $frisch]);

    $geheim = $text($absatz(Zugriff::WORT . " [site-table id=\"{$ids['tabelle_gesperrt']}\"]"), $bild('2026/im-text.png'));
    $ids['offen'] = Zugriff::inhalt(['title' => 'Offener Titel', 'title_en' => 'Open title', 'slug' => 'offen', 'excerpt' => '', 'published_at' => $frisch,
        'content' => $text($absatz('Blockwort', $regel), $absatz("Offenwort [site-table id=\"{$ids['tabelle_offen']}\"]"), $absatz("Blockwort [site-table id=\"{$ids['tabelle_block']}\"]", $regel), $bild('2026/offen.png'), $bild('2026/block.png', $regel),
            ['id' => 'vorlage001', 'type' => 'reusableBlock', 'data' => ['blockId' => $ids['block'], 'id' => $ids['block']]]),
        'content_en' => $text($absatz('Blockwort', $regel), $absatz('Offenwort'))]);
    $ids['teaser'] = Zugriff::inhalt(['title' => 'Teasertitel', 'title_en' => 'Teaser title', 'slug' => 'teaser', 'excerpt' => '', 'content' => $geheim, 'content_en' => $geheim, 'featured_image' => '/uploads/2026/titel.png', 'published_at' => $frisch, 'access_rule_id' => $regel]);
    $ids['noindex'] = Zugriff::inhalt(['title' => 'Ohne Aufnahme', 'slug' => 'teaser-noindex', 'content' => $geheim, 'published_at' => $frisch, 'access_rule_id' => $ohne]);
    $ids['privat'] = Zugriff::inhalt(['title' => 'Privattitel', 'slug' => 'privat-regel', 'status' => 'private', 'published_at' => $frisch, 'access_rule_id' => $regel]);
    $ids['seite'] = Zugriff::inhalt(['title' => 'Seite mit Regel', 'slug' => 'seite-regel', 'excerpt' => '', 'access_rule_id' => $regel], 'pages');
    $ids['seite_noindex'] = Zugriff::inhalt(['title' => 'Seite ohne Aufnahme', 'slug' => 'seite-noindex', 'access_rule_id' => $ohne], 'pages');
    $ids['seite_frei'] = Zugriff::inhalt(['title' => 'Freie Seite', 'slug' => 'seite-frei', 'content' => $text($absatz('Offenwort')), 'content_en' => ''], 'pages');
    $typ = (int) $db->get_var("SELECT id FROM cms_content_types WHERE slug = 'rezept'");
    $ids['rezept_frei'] = Zugriff::inhalt(['content_type_id' => $typ, 'title' => 'Rezept', 'slug' => 'rezept-frei', 'content' => $text($absatz('Offenwort')), 'content_en' => ''], 'content_entries');
    $ids['rezept_regel'] = Zugriff::inhalt(['content_type_id' => $typ, 'title' => 'Rezept mit Regel', 'slug' => 'rezept-regel', 'access_rule_id' => $regel], 'content_entries');
    if ($regeln) {
        $ids['rezept_noindex'] = Zugriff::inhalt(['content_type_id' => $typ, 'title' => 'Rezept ohne Aufnahme', 'slug' => 'rezept-noindex', 'access_rule_id' => $ohne], 'content_entries');
    }
    foreach (['teaser' => ['titre-fr', 'Titre'], 'noindex' => ['noindex-fr', 'Sans index'], 'offen' => ['ouvert-fr', 'Ouvert']] as $name => [$slug, $titel]) {
        Zugriff::einfuegen('content_translations', ['entity_type' => 'post', 'entity_id' => $ids[$name], 'locale' => 'fr', 'slug' => $slug, 'title' => $titel, 'content_json' => $name === 'offen' ? $text($absatz('Blockwort', $regel), $absatz('Offenwort')) : $geheim,
            'excerpt' => '', 'status' => 'published', 'meta_json' => '{}', 'created_at' => $frisch, 'updated_at' => $frisch, 'published_at' => $frisch]);
    }
    foreach (['teaser' => ['2026/titel.png' => 'featured', '2026/im-text.png' => 'content'], 'offen' => ['2026/offen.png' => 'content', '2026/block.png' => 'content']] as $name => $dateien) {
        foreach ($dateien as $pfad => $ort) {
            Zugriff::einfuegen('media_usage', ['media_path' => $pfad, 'content_type' => 'post', 'content_id' => $ids[$name], 'context' => $ort, 'updated_at' => $frisch]);
        }
    }
    \update_option(CMS\Services\Media\MediaUsageIndex::OPTION_BUILT_AT, $frisch);
    Zugriff::merker();
    $ids['url_teaser'] = CMS\Services\PermalinkService::getInstance()->buildPostUrl(Zugriff::zeile($ids['teaser']), 'de');

    return $ids;
}
