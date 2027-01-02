<?php
/** Inhalte für run.php, läuft in der Installation. Ohne `$regeln` sind es dieselben Inhalte ohne Regel. */

declare(strict_types=1);

use CMS\Database;
use CMS\Services\SEO\EntrySchema;

/** @return array<string, int|string> */
function thema_daten(bool $regeln): array
{
    $db = Database::instance();
    $db->execute('DELETE FROM cms_content_translations');
    $db->execute("DELETE FROM cms_seo_meta WHERE content_type IN ('post', 'page')");
    $db->execute('DELETE FROM cms_content_types');
    $gruppe = Zugriff::einfuegen('user_groups', ['name' => 'Verein ' . bin2hex(random_bytes(3)), 'slug' => 'verein-' . bin2hex(random_bytes(3))]);
    $regel = static function (array $bedingungen, array $werte = []) use ($regeln, $db): ?int {
        if (!$regeln) {
            return null;
        }
        $id = Zugriff::regel($bedingungen);
        foreach ($werte as $spalte => $wert) {
            $db->execute("UPDATE cms_access_rules SET {$spalte} = ? WHERE id = ?", [$wert, $id]);
        }

        return $id;
    };
    $paket = $regel(['plan' => 42]);
    $stumm = $regel(['plan' => 42], ['settings_json' => '{"index_teaser":false}']);
    $kategorie = Zugriff::kategorie('Technik');
    $db->execute("UPDATE cms_post_categories SET slug = 'technik' WHERE id = ?", [$kategorie]);

    $ids = [];
    $tag = 1;
    $beitrag = static function (string $name, string $titel, ?int $regel, array $mehr = []) use (&$ids, &$tag, $kategorie): void {
        $slug = str_replace('_', '-', $name);
        $ids[$name] = Zugriff::inhalt($mehr + ['title' => $titel, 'title_en' => $titel . ' english', 'slug' => $slug, 'slug_en' => $slug . '-en', 'excerpt' => 'Auszug zu ' . $titel, 'category_id' => $kategorie,
            'access_rule_id' => $regel, 'published_at' => sprintf('2026-02-%02d 10:00:00', $tag++)]);
        foreach (['', 'en'] as $sprache) {
            $ids["url_{$name}" . ($sprache !== '' ? '_en' : '')] = (string) parse_url(CMS\Services\PermalinkService::getInstance()->buildPostUrl(Zugriff::zeile($ids[$name]), $sprache ?: 'de'), PHP_URL_PATH);
        }
    };
    $beitrag('weg', 'Themaweg', $regeln ? 987654 : null);
    $beitrag('gruppe', 'Themagruppe', $regel(['group' => $gruppe]));
    $beitrag('gruppe_ziel', 'Themagruppeziel', $regel(['group' => $gruppe], ['button_url' => 'https://example.test/verein']));
    $beitrag('jedes_paket', 'Themajedes', $regel(['plan' => '*']));
    $beitrag('paket_ziel', 'Themaziel', $regel(['plan' => 42], ['button_url' => '/pakete?a=1&b=2', 'notice_de' => "Mit Paket <i>Premium</i> liest du weiter.\n\nZweiter Absatz & mehr", 'notice_en' => 'With Premium you can read on.']));
    $beitrag('angemeldet', 'Themaangemeldet', $regel(['logged_in' => '']));
    $beitrag('noindex', 'Themastumm', $stumm);
    $beitrag('nachricht', 'Themanachricht', $paket);
    $beitrag('offen', 'Themaoffen', null);
    $beitrag('paket', 'Themapaket', $paket);
    $seite = static fn (string $slug, string $titel, ?int $regel, array $mehr = []): int => Zugriff::inhalt($mehr + ['title' => $titel, 'title_en' => $titel . ' english', 'slug' => $slug, 'slug_en' => $slug . '-en', 'access_rule_id' => $regel], 'pages');
    $seite('seite', 'Themaseite', $paket);
    $seite('seite-noindex', 'Themaseitestumm', $stumm);
    $seite('verborgen', 'Geheimseite', $paket, ['status' => $regeln ? 'private' : 'draft', 'title_en' => 'Secretpage', 'slug_en' => 'hidden', 'excerpt' => 'Geheimauszug', 'meta_description' => 'Geheimauszug']);
    $firma = $seite('firma', 'Themafirma', $paket);
    foreach ([['post', $ids['nachricht'], 'NewsArticle'], ['page', $firma, 'Organization']] as [$typ, $id, $schema]) {
        Zugriff::einfuegen('seo_meta', ['content_type' => $typ, 'content_id' => $id, 'schema_type' => $schema]);
    }
    foreach (['termin' => ['termine', 'Event', ['locality' => 'Ort']], 'stelle' => ['stellen', 'JobPosting', ['locality' => 'Ort', 'country' => 'DE', 'street' => 'Weg 1', 'postalCode' => '12345']]] as $schluessel => [$pfad, $art, $fest]) {
        $typen[$schluessel] = Zugriff::einfuegen('content_types', ['slug' => $schluessel, 'label' => ucfirst($pfad), 'route_prefix' => $pfad,
            'settings_json' => (string) json_encode(['v' => 1, 'schema' => EntrySchema::normalize(['type' => $art, 'fixed' => $fest, 'map' => $art === 'Event' ? ['startDate' => 'beginn'] : []])])]);
    }
    $felder = Zugriff::einfuegen('custom_field_groups', ['name' => 'Termin', 'slug' => 'termin-' . bin2hex(random_bytes(3)), 'target_types_json' => '["termin"]']);
    $db->execute("DELETE FROM cms_custom_fields WHERE field_key = 'beginn'");
    Zugriff::einfuegen('custom_fields', ['group_id' => $felder, 'name' => 'Beginn', 'field_key' => 'beginn', 'type' => 'date', 'settings_json' => '{"teaser":true}']);
    CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository::getInstance()->forget();
    $eintrag = static fn (string $typ, string $slug, ?int $regel, string $status = 'published'): int => Zugriff::inhalt(['content_type_id' => $typen[$typ], 'title' => 'Thema ' . $slug, 'slug' => $slug, 'status' => $status,
        'custom_fields_json' => $typ === 'termin' ? '{"v":1,"fields":{"beginn":"2027-03-01"}}' : null, 'access_rule_id' => $regel], 'content_entries');
    $eintrag('termin', 'termin', $paket);
    $eintrag('termin', 'termin-noindex', $stumm);
    $eintrag('termin', 'termin-privat', $paket, $regeln ? 'private' : 'draft');
    $eintrag('stelle', 'stelle', $paket);
    $db->execute("INSERT INTO cms_content_translations (entity_type, entity_id, locale, slug, title, content_json, excerpt, status, meta_json, created_at, updated_at, published_at)
        VALUES ('post', ?, 'fr', 'paquet', 'Paquet', '{\"blocks\":[{\"type\":\"paragraph\",\"data\":{\"text\":\"Geheimwort\"}}]}', 'Extrait', 'published', '{}', '2026-02-01 10:00:00', '2026-02-01 10:00:00', '2026-02-01 10:00:00')", [$ids['paket']]);
    Zugriff::merker();

    return $ids;
}
