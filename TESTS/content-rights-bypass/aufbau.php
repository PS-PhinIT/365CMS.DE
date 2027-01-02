<?php
/** Installation mit sechs Rollen, deren Regeln sich nicht überschneiden, und dem Bestand aus `bestand.php`. */

declare(strict_types=1);

/** @return array{Redaktion, array<string, mixed>} Installation und Nummern der Inhalte */
function aufbau(string $name): array
{
    $r = new Redaktion($name);
    $r->pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute(['content_additional_locales', '["fr","it"]']);
    $r->pdo->exec("INSERT INTO cms_content_types (slug, label, route_prefix, settings_json) VALUES ('notiz', 'Notizen', 'notizen', '{\"singular\":\"Notiz\",\"content\":true,\"excerpt\":true,\"image\":true,\"archive\":true,\"search\":true}')");
    $news = $r->einfuegen('post_categories', ['name' => 'News', 'slug' => 'news']);
    $r->einfuegen('post_categories', ['name' => 'Lokales', 'slug' => 'lokales', 'parent_id' => $news]);
    $r->einfuegen('post_categories', ['name' => 'Technik', 'slug' => 'technik']);

    $beides = ['content.editors', 'edit_all_posts', 'delete_all_posts', 'manage_pages', 'posts.publish', 'pages.publish', 'manage_translations', 'manage_trash', 'view_editorial_calendar', 'content.review', 'content.releases', 'blocks.reusable'];
    $alles = 'view,create,edit,publish,trash,delete';
    // Konto => Rolle, Rechte, Regeln je Typ
    foreach ([
        'rita' => ['redaktion', $beides, []],
        'nina' => ['ressort', $beides, ['post' => ['actions' => $alles, 'category_mode' => 'selected'], 'page' => ['actions' => $alles, 'category_mode' => 'selected']]],
        'ueli' => ['uebersetzung', $beides, ['post' => $text = ['actions' => 'view,edit', 'locales_json' => '["en","fr"]', 'fields_json' => '["title","text","excerpt","slug"]'], 'page' => $text]],
        'sara' => ['seoteam', $beides, ['post' => $seo = ['actions' => 'view,edit,publish', 'fields_json' => '["seo","slug"]'], 'page' => $seo]],
        'emil' => ['eigene', $beides, ['post' => $eigene = ['actions' => 'view,create,edit,trash', 'own_only' => 1], 'page' => $eigene]],
        'anna' => ['leser', $beides, ['post' => ['actions' => 'view'], 'page' => ['actions' => 'view']]],
        'eva' => ['eventpflege', ['content.editors', 'edit_content_notiz', 'manage_content_notiz', 'notiz.publish', 'content.publish', 'manage_translations', 'manage_trash', 'view_editorial_calendar', 'content.review', 'content.releases'], ['notiz' => ['actions' => $alles, 'own_only' => 1]]],
    ] as $konto => [$rolle, $rechte, $regeln]) {
        $r->konto($konto, $rolle, $rechte);
        foreach ($regeln as $typ => $regel) {
            $id = $r->einfuegen('role_content_rules', $regel + ['role' => $rolle, 'content_type' => $typ, 'name' => "Regel {$rolle}", 'category_mode' => 'all', 'created_at' => '2027-01-01 10:00:00', 'updated_at' => '2027-01-01 10:00:00']);
            if (($regel['category_mode'] ?? '') === 'selected') {
                $r->einfuegen('role_content_rule_categories', ['rule_id' => $id, 'category_id' => $news]);
            }
        }
    }
    $r->php('CMS\\Services\\Content\\Access\\RuleFlags::recount(CMS\\Database::instance());');
    $ausgabe = $r->site->runPhp('require ' . var_export(__DIR__ . '/bestand.php', true) . ';');
    [$davor, $json] = explode('@@', $ausgabe) + ['', ''];
    $ids = json_decode($json, true);
    if (!is_array($ids) || trim($davor) !== '') {
        throw new RuntimeException('Bestand: ' . mb_substr($ausgabe, 0, 3000));
    }

    return [$r, $ids];
}
