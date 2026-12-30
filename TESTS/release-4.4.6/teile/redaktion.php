<?php
declare(strict_types=1);

// Teil von release-4.4.6: Redaktion. Konfliktprüfung, Schlagwörter, Slugs, Zeitpunkte, SEO-Felder, Pflichtfelder, Zwischenmedien.

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());

    return;
}

$site = LiveSite::start('audit446redaktion');
$pdo = $site->pdo();
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$site->createUser('zweit', 'Zweit-Live-2026!x', 'admin');
$otherJar = (string) $site->login('zweit', 'Zweit-Live-2026!x');

$has = static fn (string $needle, string $haystack, string $message): bool => T::check(str_contains($haystack, $needle), $message, mb_substr($haystack, 0, 300));
$one = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();
$row = static fn (string $sql): array => $pdo->query($sql)->fetch(\PDO::FETCH_ASSOC) ?: [];
$editor = static fn (string $text): string => (string) json_encode(['blocks' => [['id' => 'b1', 'type' => 'paragraph', 'data' => ['text' => $text]]]], JSON_UNESCAPED_UNICODE);

/** Felder eines Formulars wie im Browser; $marker ist der Name eines Felds, das nur in diesem Formular steht. */
$form = static function (string $html, string $marker): array {
    $document = new \DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xpath = new \DOMXPath($document);
    $form = $xpath->query("//form[.//*[@name='{$marker}']]")->item(0);
    if ($form === null) {
        return [];
    }
    $id = $form->getAttribute('id');
    $pairs = [];
    foreach ($xpath->query(".//input|.//select|.//textarea" . ($id !== '' ? "|//*[@form='{$id}']" : ''), $form) as $node) {
        $name = $node->getAttribute('name');
        $type = strtolower($node->getAttribute('type'));
        if ($name === '' || $node->hasAttribute('disabled') || in_array($type, ['submit', 'button', 'file'], true)
            || (in_array($type, ['checkbox', 'radio'], true) && !$node->hasAttribute('checked'))) {
            continue;
        }
        if ($node->nodeName === 'select') {
            $options = $xpath->query('.//option[@selected]', $node);
            $options = $options->length > 0 || $node->hasAttribute('multiple') ? $options : $xpath->query('(.//option)[1]', $node);
            foreach ($options as $option) {
                $pairs[] = rawurlencode($name) . '=' . rawurlencode($option->getAttribute('value'));
            }
            continue;
        }
        $pairs[] = rawurlencode($name) . '=' . rawurlencode($node->nodeName === 'textarea' ? $node->textContent : ($node->hasAttribute('value') ? $node->getAttribute('value') : 'on'));
    }
    parse_str(implode('&', $pairs), $fields);

    return $fields;
};
/** Absenden und die Seite danach lesen (Weiterleitung folgen). */
$send = static function (string $path, string $jar, array $fields) use ($site): string {
    $answer = $site->request($path, $jar, $fields);

    return $answer['location'] !== '' ? $site->request((string) preg_replace('#^https?://[^/]+#', '', $answer['location']), $jar)['body'] : $answer['body'];
};
$text = static fn (string $html): string => html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($html))), ENT_QUOTES);
$post = static function (array $fields) use ($site, $jar, $form, $send, $editor): string {
    $path = '/admin/posts?action=edit' . (isset($fields['id']) ? '&id=' . $fields['id'] : '');

    return $send($path, $jar, $fields + ['content' => $editor('Text')] + $form($site->request($path, $jar)['body'], 'publish_date'));
};

$typeForm = $site->request('/admin/content-types?action=type', $jar)['body'];
$site->request('/admin/content-types', $jar, ['csrf_token' => LiveSite::csrfToken($typeForm, 'admin-content-types-page'), 'action' => 'save', 'id' => '0', 'label' => 'Projekte', 'singular' => 'Projekt',
    'key' => 'projekt', 'route_prefix' => 'projekte', 'content' => '1', 'excerpt' => '1', 'image' => '1', 'archive' => '1', 'is_active' => '1']);

T::run('Zwei Fenster: Das ältere überschreibt nichts, „Trotzdem speichern“ geht nach Rückfrage', static function () use ($has, $site, $pdo, $jar, $otherJar, $form, $send, $text, $one, $editor): void {
    // Name => [Neu, Bearbeiten, Feld nur in diesem Formular, Feld A, Feld B, Tabelle, weitere Felder]
    $cases = [
        'Tabelle' => ['/admin/site-tables?action=edit', 'rows_json', 'description', 'table_name', 'site_tables', []],
        'Hub-Site' => ['/admin/hub-sites?action=edit', 'cards_json', 'description', 'site_name', 'site_tables', []],
        'Wissensdatenbank' => ['/admin/knowledgebase?section=edit', 'keyword', 'excerpt', 'title', 'kb_entries', ['keyword' => 'Begriff']],
        'Vorlage' => ['/admin/reusable-blocks?action=edit', 'content', 'content', 'title', 'reusable_blocks', []],
        'Eintrag' => ['/admin/content-entries?type=projekt&action=edit', 'slug', 'excerpt', 'title', 'content_entries', []],
    ];
    foreach ($cases as $name => [$path, $marker, $fieldA, $fieldB, $table, $extra]) {
        $new = $form($site->request($path, $jar)['body'], $marker);
        T::check($new !== [], $name . ': Formular gefunden');
        $changed = $fieldA === 'content' ? $editor('ÄNDERUNG VON A') : 'ÄNDERUNG VON A';
        $send($path, $jar, $extra + [$fieldB => 'Start ' . $name, $fieldA => $fieldA === 'content' ? $editor('alt') : 'alt'] + $new);
        $id = (int) $one("SELECT MAX(id) FROM cms_{$table}");
        $edit = $path . '&id=' . $id;
        $mine = $form($site->request($edit, $otherJar)['body'], $marker);
        $theirs = $form($site->request($edit, $jar)['body'], $marker);
        T::check(($mine['edit_base_version'] ?? '') !== '', $name . ': Formular trägt den geladenen Stand');
        $stored = static fn (): string => (string) json_encode($pdo->query("SELECT * FROM cms_{$table} WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);

        $send($edit, $jar, [$fieldA => $changed] + $theirs);
        $has('ÄNDERUNG VON A', $stored(), $name . ': erstes Fenster gespeichert');
        $rejected = $send($edit, $otherJar, [$fieldB => 'Name von B'] + $mine);
        T::check(str_contains($stored(), 'ÄNDERUNG VON A') && !str_contains($stored(), 'Name von B'), $name . ': zweites Fenster überschreibt nichts');
        $has('inzwischen an anderer Stelle geändert', $text($rejected), $name . ': Meldung');
        $again = $form($rejected, $marker);
        T::same('Name von B', $again[$fieldB] ?? null, $name . ': Eingaben bleiben im Formular');
        T::check(preg_match('/name="edit_conflict_confirm" value="([0-9a-f]+)"/', $rejected, $confirm) === 1, $name . ': Rückfrage mit Schaltfläche');

        $again = $form($send($edit, $otherJar, $again), $marker);
        T::check(!str_contains($stored(), 'Name von B'), $name . ': erneutes Absenden ohne Bestätigung überschreibt weiter nichts');
        $send($edit, $otherJar, ['edit_conflict_confirm' => $confirm[1] ?? ''] + $again);
        $has('Name von B', $stored(), $name . ': „Trotzdem speichern“ speichert');
    }
});

T::run('Geladener Stand bei Feldern einer anderen Rolle und bei Fenstern von vor 4.5.0', static function () use ($site, $pdo, $jar, $otherJar, $form, $send, $text, $one): void {
    $pdo->exec("INSERT INTO cms_custom_field_groups (name, slug, target_types_json, settings_json) VALUES ('Nur Redaktion', 'nur-redaktion', '[\"kb_entry\",\"projekt\"]', '{\"locations\":{\"categories\":[],\"templates\":[],\"roles\":[\"editor\"]}}')");
    $pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES ({$pdo->lastInsertId()}, 'Gehalt', 'gehalt', 'text')");
    // Fingerabdruck, wie ihn Fenster vor 4.5.0 tragen: ohne Schlüssel und damit nachrechenbar
    $previous = static fn (string $table, int $id): string => $site->runPhp(match ($table) {
        'kb_entries' => 'require_once ABSPATH . "admin/modules/knowledgebase/KnowledgebaseModule.php"; $entry = (array) CMS\Database::instance()->get_row("SELECT * FROM cms_kb_entries WHERE id = ?", [' . $id . ']);
            $values = array_diff_key($entry, array_flip(["id", "created_at", "updated_at", "expiry_notified_at", "review_notified_at"]));',
        default => 'require_once ABSPATH . "admin/modules/content-types/ContentEntriesModule.php"; $entry = (array) CMS\Database::instance()->get_row("SELECT * FROM cms_content_entries WHERE id = ?", [' . $id . ']);
            $values = array_map(static fn (string $column): mixed => $entry[$column] ?? null, [...(new ReflectionClassConstant(ContentEntriesModule::class, "FORM_FIELDS"))->getValue(), "author_id", "custom_fields_json", "published_at"]);',
    } . 'echo substr(hash("sha256", (string) json_encode(array_map(static fn (mixed $value): string => (string) $value, $values), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 32);');
    foreach (['Wissensdatenbank' => ['/admin/knowledgebase?section=edit', 'keyword', 'kb_entries'], 'Eintrag' => ['/admin/content-entries?type=projekt&action=edit', 'slug', 'content_entries']] as $name => [$path, $marker, $table]) {
        $id = (int) $one("SELECT MAX(id) FROM cms_{$table}");
        $edit = $path . '&id=' . $id;
        $title = static fn (): string => (string) $one("SELECT title FROM cms_{$table} WHERE id = {$id}");
        $open = $form($site->request($edit, $jar)['body'], $marker);
        $old = $previous($table, $id);
        T::check($open['edit_base_version'] !== $old, $name . ': Stand im Formular lässt sich nicht nachrechnen');
        $send($edit, $jar, ['title' => 'Aus altem Fenster', 'edit_base_version' => $old] + $open);
        T::same('Aus altem Fenster', $title(), $name . ': Fenster von vor dem Update speichert ohne Rückfrage');

        $open = $form($site->request($edit, $jar)['body'], $marker);
        $old = $previous($table, $id);
        $send($edit, $otherJar, ['title' => 'Vom anderen Fenster'] + $form($site->request($edit, $otherJar)['body'], $marker));
        $send($edit, $jar, ['title' => 'Überholt', 'edit_base_version' => $old] + $open);
        T::same('Vom anderen Fenster', $title(), $name . ': überholt ist es trotzdem');

        $pdo->exec("UPDATE cms_{$table} SET custom_fields_json = '{\"v\":1,\"fields\":{\"gehalt\":\"4711\"}}' WHERE id = {$id}");
        $open = $form($site->request($edit, $jar)['body'], $marker);
        $rejected = $send($edit, $jar, ['title' => 'Geraten', 'edit_base_version' => $previous($table, $id)] + $open);
        T::check($title() === 'Vom anderen Fenster' && str_contains($text($rejected), 'inzwischen an anderer Stelle geändert'), $name . ': mit verborgenem Wert fragt das alte Fenster nach', $title());
    }
});

T::run('Zwei Fenster bei Menüs und Hub-Vorlagen', static function () use ($has, $site, $pdo, $jar, $otherJar, $form, $send, $text, $one): void {
    $items = static fn (string ...$titles): string => (string) json_encode(array_map(static fn (string $title): array => ['id' => 'n' . $title, 'title' => $title, 'url' => '/' . strtolower($title), 'target' => '_self', 'parent_id' => 0], $titles));
    $send('/admin/menu-editor', $jar, ['menu_name' => 'Hauptmenü'] + $form($site->request('/admin/menu-editor', $jar)['body'], 'menu_name'));
    $menu = (int) $one('SELECT MAX(id) FROM cms_menus');
    $path = '/admin/menu-editor?menu=' . $menu;
    $first = $form($site->request($path, $jar)['body'], 'items');
    $second = $form($site->request($path, $otherJar)['body'], 'items');
    $titles = static fn (): array => $pdo->query("SELECT title FROM cms_menu_items WHERE menu_id = {$menu} ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    $send('/admin/menu-editor', $jar, ['items' => $items('Start', 'VonA')] + $first);
    $rejected = $send('/admin/menu-editor', $otherJar, ['items' => $items('Start', 'VonB')] + $second);
    T::same(['Start', 'VonA'], $titles(), 'Menü: Einträge des ersten Fensters bleiben');
    $has('inzwischen an anderer Stelle geändert', $text($rejected), 'Menü: Meldung');
    $has('VonB', $rejected, 'Menü: Eingaben bleiben im Formular');
    preg_match('/name="edit_conflict_confirm" value="([0-9a-f]+)"/', $rejected, $confirm);
    $send('/admin/menu-editor', $otherJar, ['edit_conflict_confirm' => $confirm[1] ?? '', 'items' => $items('Start', 'VonB')] + $form($rejected, 'items'));
    T::same(['Start', 'VonB'], $titles(), 'Menü: „Trotzdem speichern“ speichert');

    $list = $site->request('/admin/hub-sites?action=templates', $jar)['body'];
    T::check(preg_match('/action=template-edit&(?:amp;)?key=([a-z0-9-]+)/', $list, $key) === 1, 'Hub-Vorlage gefunden');
    $path = '/admin/hub-sites?action=template-edit&key=' . ($key[1] ?? '');
    $first = $form($site->request($path, $jar)['body'], 'template_label');
    $second = $form($site->request($path, $otherJar)['body'], 'template_label');
    $send($path, $jar, ['template_summary' => 'Kurztext von A'] + $first);
    $rejected = $send($path, $otherJar, ['template_label' => 'Name von B'] + $second);
    $has('inzwischen an anderer Stelle geändert', $text($rejected), 'Hub-Vorlage: Meldung');
    $now = $form($site->request($path, $jar)['body'], 'template_label');
    T::same(['Kurztext von A', $first['template_label'] ?? null], [$now['template_summary'] ?? null, $now['template_label'] ?? null], 'Hub-Vorlage: Stand des ersten Fensters bleibt');
    T::same('Name von B', $form($rejected, 'template_label')['template_label'] ?? null, 'Hub-Vorlage: Eingaben bleiben im Formular');
    preg_match('/name="edit_conflict_confirm" value="([0-9a-f]+)"/', $rejected, $confirm);
    $send($path, $otherJar, ['edit_conflict_confirm' => $confirm[1] ?? ''] + $form($rejected, 'template_label'));
    T::same('Name von B', $form($site->request($path, $jar)['body'], 'template_label')['template_label'] ?? null, 'Hub-Vorlage: „Trotzdem speichern“ speichert');
});

T::run('Tabellenzelle über der Grenze: Ablehnung mit Ort, nichts gekürzt', static function () use ($has, $site, $jar, $form, $send, $text, $one): void {
    $path = '/admin/site-tables?action=edit';
    $fields = $form($site->request($path, $jar)['body'], 'rows_json');
    $table = static fn (int $length): array => ['table_name' => 'Zellen', 'columns_json' => json_encode([['label' => 'Thema'], ['label' => 'Text']]), 'rows_json' => json_encode([['Thema' => 'a', 'Text' => 'b'], ['Thema' => 'c', 'Text' => str_repeat('ä', $length)]])];
    $answer = $send($path, $jar, $table(5001) + $fields);
    $has('Zeile 2, Spalte „Text“', $text($answer), 'Meldung nennt die Zelle');
    T::same(0, (int) $one("SELECT COUNT(*) FROM cms_site_tables WHERE table_name = 'Zellen'"), 'nichts gespeichert');
    $has(str_repeat('ä', 5001), json_decode($form($answer, 'rows_json')['rows_json'] ?? '[]', true)[1]['Text'] ?? '', 'Eingabe steht ungekürzt im Formular');
    $send($path, $jar, $table(5000) + $form($answer, 'rows_json'));
    T::same(5000, mb_strlen(json_decode((string) $one("SELECT rows_json FROM cms_site_tables WHERE table_name = 'Zellen'"), true)[1]['Text'] ?? ''), '5.000 Zeichen gehen');
});

T::run('Menü umbenennen: Theme-Abgleich legt kein zweites an und verschiebt keine Position', static function () use ($site, $pdo, $jar): void {
    $site->request('/admin/menu-editor', $jar);
    $before = $pdo->query('SELECT id, location FROM cms_menus ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR);
    $id = (int) $pdo->query("SELECT id FROM cms_menus WHERE location <> '' ORDER BY id LIMIT 1")->fetchColumn();
    T::check($id > 0, 'Menü mit Position vorhanden');
    $pdo->exec("UPDATE cms_menus SET name = 'Umbenannt' WHERE id = {$id}");
    $site->request('/admin/menu-editor', $jar);
    T::same($before, $pdo->query('SELECT id, location FROM cms_menus ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR), 'Menüs und Positionen unverändert');
    T::same('Umbenannt', $pdo->query("SELECT name FROM cms_menus WHERE id = {$id}")->fetchColumn(), 'Name bleibt');
});

T::run('Schlagwörter C, C#, C++, .NET, NET bleiben getrennt, Schreibweisen fallen zusammen', static function () use ($site, $pdo, $jar, $post, $form): void {
    $tagsOf = static fn (string $title): array => $pdo->query('SELECT t.name FROM cms_posts p JOIN cms_post_tag_rel r ON r.post_id = p.id JOIN cms_post_tags t ON t.id = r.tag_id WHERE p.title = ' . $pdo->quote($title) . ' ORDER BY t.id')->fetchAll(\PDO::FETCH_COLUMN);
    $post(['title' => 'T1', 'tags' => 'C, .NET, SharePoint, Azure AD', 'status' => 'draft']);
    $post(['title' => 'T2', 'tags' => 'C#, NET, sharepoint', 'status' => 'draft']);
    $post(['title' => 'T3', 'tags' => 'C++, Azure-AD', 'status' => 'draft']);
    $post(['title' => 'T4', 'tags' => 'C, c, C#, C++', 'status' => 'draft']);
    T::same(
        ['C' => 'c', '.NET' => 'net', 'SharePoint' => 'sharepoint', 'Azure AD' => 'azure-ad', 'C#' => 'c-sharp', 'NET' => 'net-2', 'C++' => 'c-plus-plus'],
        $pdo->query('SELECT name, slug FROM cms_post_tags ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR),
        'ein Schlagwort je Begriff, keines umbenannt'
    );
    T::same([['C', '.NET', 'SharePoint', 'Azure AD'], ['SharePoint', 'C#', 'NET'], ['Azure AD', 'C++'], ['C', 'C#', 'C++']], array_map($tagsOf, ['T1', 'T2', 'T3', 'T4']), 'Zuordnung je Beitrag');
    T::same('C#, NET, SharePoint', $pdo->query("SELECT tags FROM cms_posts WHERE title = 'T2'")->fetchColumn(), 'Textspalte nennt dieselben Namen');

    $id = (int) $pdo->query("SELECT id FROM cms_posts WHERE title = 'T4'")->fetchColumn();
    $post(['id' => $id]);
    T::same(['C', 'C#', 'C++'], $tagsOf('T4'), 'unverändertes Speichern behält alle drei');

    $post(['title' => 'T6', 'tags' => '#SharePoint, #Azure AD', 'status' => 'draft']);
    T::same(['SharePoint', 'Azure AD'], $tagsOf('T6'), 'Hashtag-Schreibweise trifft das vorhandene Schlagwort');

    // Slug-Kollision mit einer englischen Adresse
    $pdo->exec("UPDATE cms_post_tags SET slug_en = 'go' WHERE slug = 'sharepoint'");
    $post(['title' => 'T5', 'tags' => 'Go', 'status' => 'draft']);
    T::same('go-2', $pdo->query("SELECT slug FROM cms_post_tags WHERE name = 'Go'")->fetchColumn(), 'englischer Slug zählt mit');

    $localized = json_decode($site->runPhp(<<<'PHP'
        $repository = (new \ReflectionClass(\CMS\Routing\ThemeArchiveRepository::class))->newInstanceWithoutConstructor();
        $tags = \CMS\Services\Content\PostTags::parse('C#, C, F#, .NET');
        echo json_encode($repository->localizeTagNames($tags, 'de'));
        PHP), true);
    T::same(['.NET' => 'net', 'C' => 'c', 'C#' => 'c-sharp', 'F#' => 'f'], array_column((array) $localized, 'slug', 'name'), 'Live-Vorschau: richtige Adressen');

    // Übernahme aus der Textspalte (Update) ordnet genauso zu.
    $pdo->exec("INSERT INTO cms_posts (title, slug, content, status, author_id, tags, created_at) VALUES ('Alt', 'alt', '', 'draft', 1, 'C++, sharepoint, F#, Rust', NOW())");
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'schema_v29_legacy_tags'");
    $site->runPhp('\CMS\Services\Schema\SchemaV29::migrateLegacyTags(\CMS\Database::instance());');
    T::same(['SharePoint', 'C++', 'F#', 'Rust'], $tagsOf('Alt'), 'Übernahme aus der Textspalte');
});

T::run('Hub-Site neben gleichnamiger Tabelle: nächster freier Slug', static function () use ($site, $pdo, $row, $jar, $form, $send, $text): void {
    $table = $form($site->request('/admin/site-tables?action=edit', $jar)['body'], 'rows_json');
    $send('/admin/site-tables?action=edit', $jar, ['table_name' => 'Azure'] + $table);
    $hub = $form($site->request('/admin/hub-sites?action=edit', $jar)['body'], 'cards_json');
    $send('/admin/hub-sites?action=edit', $jar, ['site_name' => 'Azure'] + $hub);
    $rows = $pdo->query("SELECT table_slug, JSON_UNQUOTE(JSON_EXTRACT(settings_json, '$.content_mode')) FROM cms_site_tables WHERE table_name = 'Azure' ORDER BY id")->fetchAll(\PDO::FETCH_KEY_PAIR);
    T::same(['azure', 'azure-2'], array_keys($rows), 'Anlegen gelingt');
    T::same('hub', $rows['azure-2'] ?? null, 'die zweite Zeile ist die Hub-Site');

    // Papierkorb: Den Slug hat inzwischen eine Tabelle.
    $pdo->exec("UPDATE cms_site_tables SET trashed_at = NOW(), table_slug = 'azure-2-trash' WHERE table_slug = 'azure-2'");
    $pdo->exec("UPDATE cms_site_tables SET table_slug = 'azure-2' WHERE table_slug = 'azure'");
    $hubId = (int) $pdo->query("SELECT id FROM cms_site_tables WHERE table_slug = 'azure-2-trash'")->fetchColumn();
    $pdo->exec("UPDATE cms_site_tables SET settings_json = JSON_SET(settings_json, '$.hub_slug', 'azure-2') WHERE id = {$hubId}");
    $site->runPhp('require_once ABSPATH . "includes/functions.php"; (new \CMS\Services\Trash\HubSiteTrashProvider())->restore(' . $hubId . ', 1);');
    $restored = $row("SELECT trashed_at, table_slug FROM cms_site_tables WHERE id = {$hubId}");
    T::check($restored['trashed_at'] === null && $restored['table_slug'] !== 'azure-2', 'Wiederherstellen weicht auf einen freien Slug aus', (string) json_encode($restored));
    $pdo->exec("UPDATE cms_site_tables SET table_slug = 'azure' WHERE table_slug = 'azure-2'");

    // Import „überschreiben“: Eine Hub-Site ersetzt keine Tabelle.
    $result = $site->runPhp(<<<'PHP'
        require_once ABSPATH . 'includes/functions.php';
        $context = new \CMS\Services\ContentTypes\ImportContext(\CMS\Services\ContentTypes\ImportContext::STRATEGY_OVERWRITE, 1);
        $result = (new \CMS\Services\Exchange\HubSiteExchangeProvider())->import(['id' => 1, 'table_name' => 'Import', 'table_slug' => 'azure', 'settings_json' => '{"content_mode":"hub"}'], $context);
        echo $result->status;
        PHP);
    T::same(['renamed', 'Azure'], [trim($result), $pdo->query("SELECT table_name FROM cms_site_tables WHERE table_slug = 'azure'")->fetchColumn()], 'Import legt neu an');
});

T::run('Unverändertes Speichern behält die Sekunden, „Als neu behandeln“ setzt neu', static function () use ($site, $pdo, $jar, $row, $post, $form, $send): void {
    $post(['title' => 'Sekunden', 'status' => 'draft']);
    $id = (int) $pdo->query("SELECT id FROM cms_posts WHERE title = 'Sekunden'")->fetchColumn();
    $pdo->exec("UPDATE cms_posts SET published_at = '2026-01-02 08:15:42', content_updated_at = '2026-02-03 09:16:43' WHERE id = {$id}");
    $post(['id' => $id, 'title' => 'Sekunden neu']);
    $dates = static fn (): array => array_values($row("SELECT title, published_at, content_updated_at FROM cms_posts WHERE id = {$id}"));
    T::same(['Sekunden neu', '2026-01-02 08:15:42', '2026-02-03 09:16:43'], $dates(), 'Beitrag: beide Zeitpunkte bleiben');
    $post(['id' => $id, 'publish_time' => '08:16']);
    T::same('2026-01-02 08:16:00', $dates()[1], 'Beitrag: geänderte Uhrzeit gilt');
    $pdo->exec("UPDATE cms_posts SET status = 'published' WHERE id = {$id}");
    $post(['id' => $id, 'treat_update_as_new' => '1', 'content_updated_date' => '2026-03-04', 'content_updated_time' => '10:00']);
    T::same('2026-03-04 10:00:00', $dates()[1], 'Beitrag: „Als neu behandeln“ übernimmt das Aktualisierungsdatum');

    $pdo->exec("INSERT INTO cms_pages (title, slug, content, status, author_id, content_updated_at, created_at) VALUES ('Zeit', 'zeit', '', 'draft', 1, '2026-02-03 09:16:43', NOW())");
    $page = (int) $pdo->lastInsertId();
    $path = '/admin/pages?action=edit&id=' . $page;
    $send($path, $jar, ['title' => 'Zeit neu'] + $form($site->request($path, $jar)['body'], 'content_updated_date'));
    T::same(['title' => 'Zeit neu', 'content_updated_at' => '2026-02-03 09:16:43'], $row("SELECT title, content_updated_at FROM cms_pages WHERE id = {$page}"), 'Seite: Zeitpunkt bleibt');
});

T::run('Zusatzsprache: Seiteneditor vollständig, SEO-Angaben bleiben', static function () use ($site, $pdo, $jar, $row, $post, $form, $send, $text): void {
    $pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('content_additional_locales', '[\"fr\"]', 1)");
    $seo = ['canonical_url' => 'https://example.test/x', 'og_title' => 'OG', 'focus_keyphrase' => 'Fokus', 'robots_index' => 0];
    $pdo->exec("INSERT INTO cms_pages (title, slug, content, status, author_id, meta_title, meta_description, created_at) VALUES ('Noindex', 'noindex', '', 'published', 1, 'Metatitel', 'Metatext', NOW())");
    $ids = ['page' => (int) $pdo->lastInsertId()];
    $post(['title' => 'SEO-Beitrag', 'status' => 'draft']);
    $ids['post'] = (int) $pdo->query("SELECT id FROM cms_posts WHERE title = 'SEO-Beitrag'")->fetchColumn();
    $pdo->exec("UPDATE cms_posts SET meta_title = 'Metatitel', meta_description = 'Metatext' WHERE id = {$ids['post']}");
    foreach ($ids as $type => $id) {
        $pdo->exec("DELETE FROM cms_seo_meta WHERE content_type = '{$type}' AND content_id = {$id}");
        $pdo->prepare("INSERT INTO cms_seo_meta (content_type, content_id, canonical_url, og_title, focus_keyphrase, robots_index) VALUES ('{$type}', {$id}, ?, ?, ?, ?)")->execute(array_values($seo));
        $stored = static fn (): array => $row("SELECT meta_title, meta_description, canonical_url, og_title, focus_keyphrase, robots_index FROM cms_{$type}s c JOIN cms_seo_meta s ON s.content_type = '{$type}' AND s.content_id = c.id WHERE c.id = {$id}");
        $expected = ['meta_title' => 'Metatitel', 'meta_description' => 'Metatext'] + $seo;
        foreach (['', '&lang=en'] as $lang) {
            $path = "/admin/{$type}s?action=edit&id={$id}{$lang}";
            $body = $site->request($path, $jar)['body'];
            T::check(str_contains($body, '</html>') && str_contains($body, 'locale=fr'), "{$path}: vollständig, mit Französisch");
            $fields = $form($body, 'canonical_url');
            $send($path, $jar, $fields);
            T::same($expected, $stored(), "{$path}: unverändertes Speichern behält alles");
        }
        // Abgebrochene Ansicht: Die SEO-Karte fehlt im Formular.
        $torn = array_diff_key(['title_en' => 'Unvollständig ' . $type] + $form($site->request($path, $jar)['body'], 'canonical_url'), array_flip(['meta_title', 'meta_description', 'canonical_url', 'og_title', 'focus_keyphrase', 'robots_index', 'robots_follow', 'seo_form_complete']));
        $answer = html_entity_decode($send($path, $jar, $torn), ENT_QUOTES);
        T::same($expected, $stored(), "{$type}: unvollständiges Formular löscht nichts");
        T::same('Unvollständig ' . $type, $pdo->query("SELECT title_en FROM cms_{$type}s WHERE id = {$id}")->fetchColumn(), "{$type}: Titel aus dem unvollständigen Formular gespeichert");
        T::check(str_contains($answer, 'SEO-Angaben wurden nicht übernommen'), "{$type}: Meldung nennt die nicht übernommenen Angaben");
        if ($type === 'post') {
            // Abbruch zwischen SEO-Karte und Meta-Beschreibung, die im Beitragseditor weiter unten steht
            $send($path, $jar, array_diff_key($form($site->request($path, $jar)['body'], 'canonical_url'), ['meta_description' => 1]));
            T::same($expected, $stored(), 'post: Abbruch hinter der SEO-Karte lässt die Meta-Beschreibung stehen');
        }
        $send($path, $jar, ['og_title' => 'Neu', 'meta_title' => ''] + $form($site->request($path, $jar)['body'], 'canonical_url'));
        T::same(['', 'Neu'], [$stored()['meta_title'], $stored()['og_title']], "{$type}: geänderte Angaben gelten");
    }
});

T::run('Entwurf ohne Editorformular (saveMemberDraft): Meta-Angaben folgen Titel und Auszug, SEO-Angaben bleiben', static function () use ($site, $pdo): void {
    $pdo->exec("INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id, meta_title, meta_description, created_at) VALUES ('Alter Titel', 'mitglied', '', 'Alter Auszug', 'draft', 1, 'Alter Titel', 'Eigene Beschreibung', NOW())");
    $id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO cms_seo_meta (content_type, content_id, og_title, robots_index) VALUES ('post', {$id}, 'OG', 0)");
    $site->runPhp(<<<PHP
        (new \ReflectionProperty(\CMS\Auth::class, 'currentUser'))->setValue(\CMS\Auth::instance(), (object) ['id' => 1, 'role' => 'admin']);
        require_once ABSPATH . 'includes/functions.php';
        require_once ABSPATH . 'admin/modules/posts/PostsModule.php';
        (new PostsModule())->saveMemberDraft(['id' => {$id}, 'title' => 'Neuer Titel', 'slug' => 'mitglied', 'excerpt' => 'Neuer Auszug', 'content' => '', 'status' => 'draft', 'meta_title' => 'Neuer Titel', 'meta_description' => 'Neuer Auszug'], 1);
        PHP);
    T::same(
        ['title' => 'Neuer Titel', 'meta_title' => 'Neuer Titel', 'meta_description' => 'Eigene Beschreibung', 'og_title' => 'OG', 'robots_index' => 0],
        $pdo->query("SELECT title, meta_title, meta_description, og_title, robots_index FROM cms_posts p JOIN cms_seo_meta s ON s.content_type = 'post' AND s.content_id = p.id WHERE p.id = {$id}")->fetch(\PDO::FETCH_ASSOC),
        'gespeichert'
    );
});

T::run('Version wiederherstellen: Hinweis auf nicht erfasste Angaben nur, wenn es welche gibt', static function () use ($has, $site, $pdo, $jar, $post): void {
    $post(['title' => 'Version', 'slug' => 'version', 'status' => 'draft']);
    $id = (int) $pdo->query("SELECT id FROM cms_posts WHERE slug = 'version'")->fetchColumn();
    $revision = (int) $pdo->query("SELECT MIN(id) FROM cms_post_revisions WHERE post_id = {$id}")->fetchColumn();
    $restore = static function () use ($site, $jar, $id, $revision): string {
        $page = $site->request('/admin/posts?action=edit&id=' . $id, $jar)['body'];
        preg_match('/data-api-token="([^"]+)"/', $page, $token);
        $answer = $site->request('/admin/post-editor-api', $jar, ['action' => 'restore', 'post_id' => $id, 'revision_id' => $revision, 'csrf_token' => $token[1] ?? '']);
        $site->request('/admin/posts', $jar);

        return (string) (json_decode($answer['body'], true)['message'] ?? $answer['body']);
    };
    $post(['id' => $id, 'title' => 'Version zwei']);
    $message = $restore();
    T::check(str_contains($message, 'wiederhergestellt') && !str_contains($message, 'Unverändert'), 'ohne weitere Angaben kein Hinweis', $message);
    $post(['id' => $id, 'title' => 'Version drei', 'og_title' => 'Sozial']);
    $has('Unverändert auf dem aktuellen Stand: Angaben für Suchmaschinen und soziale Netze.', $restore(), 'Hinweis nennt die SEO-Angaben');
});

T::run('Pflichtfeld: Einreichen und Freigeben ohne Formular lehnen ab und nennen den Inhalt', static function () use ($site, $pdo, $jar): void {
    $pdo->exec("INSERT INTO cms_pages (title, slug, content, status, author_id, created_at) VALUES ('Unvollständig', 'unvoll', '', 'draft', 1, NOW()), ('Vollständig', 'voll', '', 'draft', 1, NOW())");
    $id = (int) $pdo->lastInsertId();
    $admin = static function (array $fields) use ($site, $jar): void {
        $page = $site->request('/admin/custom-fields?action=group', $jar)['body'];
        $site->request('/admin/custom-fields', $jar, ['csrf_token' => LiveSite::csrfToken($page, 'admin-custom-fields-page'), 'id' => '0', 'is_active' => '1'] + $fields);
    };
    $admin(['action' => 'save_group', 'name' => 'Angaben', 'targets' => ['page'], 'display' => 'after_content']);
    $admin(['action' => 'save_field', 'group_id' => (string) $pdo->query('SELECT MAX(id) FROM cms_custom_field_groups')->fetchColumn(), 'name' => 'Quelle', 'key' => 'quelle', 'type' => 'text', 'required' => '1']);
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_custom_fields WHERE field_key = 'quelle'")->fetchColumn(), 'Pflichtfeld angelegt');
    $answer = json_decode($site->runPhp(<<<PHP
        \$_SESSION = ['user_id' => 1, 'user_role' => 'admin'];
        \\CMS\\Database::instance()->execute("UPDATE cms_pages SET custom_fields_json = '{\\"v\\":1,\\"fields\\":{\\"quelle\\":\\"Handbuch\\"}}' WHERE id = ?", [{$id} + 1]);
        \$workflow = \\CMS\\Services\\Content\\ContentWorkflow::instance();
        \$skipped = null;
        \$count = \$workflow->submitMany('page', [{$id}, {$id} + 1], 1, \$skipped);
        \\CMS\\Database::instance()->execute("UPDATE cms_pages SET status = 'pending' WHERE id = ?", [{$id}]);
        echo json_encode([null, \$count, array_values(\$skipped), \$workflow->approve('page', {$id}, 1, '', static fn (): bool => true)]);
        PHP), true);
    T::same([1, ['Unvollständig']], [$answer[1] ?? null, $answer[2] ?? null], 'Sammelaktion reicht nur den vollständigen Inhalt ein', (string) json_encode($answer, JSON_UNESCAPED_UNICODE));
    T::same('Bitte das Pflichtfeld „Quelle“ ausfüllen.', $answer[3]['error'] ?? null, 'Freigabe abgelehnt');
    T::same(['pending', 'pending'], $pdo->query("SELECT status FROM cms_pages WHERE id IN ({$id}, {$id} + 1)")->fetchAll(\PDO::FETCH_COLUMN), 'nichts veröffentlicht');
});

T::run('Einträge eigener Typen: Zwischenmedien anderer bleiben liegen, Sammelaktion nennt Übergangene', static function () use ($has, $site, $pdo, $jar, $form, $send, $text, $editor): void {
    foreach (['manage_admin', 'edit_content_projekt'] as $capability) {
        $site->grant('author', $capability);
    }
    $authorId = $site->createUser('autorin', 'Autorin-Live-2026!x', 'author');
    $author = (string) $site->login('autorin', 'Autorin-Live-2026!x');
    $temp = $site->dir . '/uploads/pages/temp';
    $files = ['a.png', 'b.png', 'c.png', 'ordner/d.png'];
    $reset = static function () use ($temp, $files): void {
        @mkdir($temp . '/ordner', 0775, true);
        foreach ($files as $file) {
            file_put_contents($temp . '/' . $file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        }
    };
    $left = static fn (): array => array_values(array_filter($files, static fn (string $file): bool => is_file($temp . '/' . $file)));
    $image = static fn (string $path): string => (string) json_encode(['blocks' => [['id' => 'i', 'type' => 'image', 'data' => ['file' => ['url' => '/uploads/pages/temp/' . $path]]]]]);
    $path = '/admin/content-entries?type=projekt&action=edit';
    $attempts = [
        ['featured_image' => '/uploads/pages/temp/a.png', 'featured_image_temp_path' => 'pages/temp/a.png'],
        ['featured_image' => '/uploads/pages/temp/b.png'],
        ['content' => $image('c.png')],
        ['featured_image' => '/uploads/pages/temp/ordner', 'featured_image_temp_path' => 'pages/temp/ordner'],
        ['featured_image' => '/uploads/pages/temp/ordner'],
        ['content' => $image('ordner')],
    ];
    foreach (['Autorin' => $author, 'Administrator' => $jar] as $who => $session) {
        $reset();
        foreach ($attempts as $number => $attempt) {
            $send($path, $session, $attempt + ['title' => "{$who} {$number}", 'status' => 'draft'] + $form($site->request($path, $session)['body'], 'slug'));
        }
        T::same(6, (int) $pdo->query("SELECT COUNT(*) FROM cms_content_entries WHERE title LIKE '{$who} %'")->fetchColumn(), $who . ': alle Einträge gespeichert');
        T::same($who === 'Autorin' ? $files : ['ordner/d.png'], $left(), $who . ': ' . ($who === 'Autorin' ? 'keine Datei bewegt' : 'eigene Dateien bewegt, Ordner nicht'));
    }

    $list = '/admin/content-entries?type=projekt';
    $own = (int) $pdo->query("SELECT MIN(id) FROM cms_content_entries WHERE author_id = {$authorId}")->fetchColumn();
    $foreign = (int) $pdo->query("SELECT MIN(id) FROM cms_content_entries WHERE author_id <> {$authorId}")->fetchColumn();
    $fields = $form($site->request($list, $author)['body'], 'bulk_action');
    $answer = $text($send($list, $author, ['bulk_action' => 'trash', 'ids' => [$own, $foreign]] + $fields));
    $has('1 Eintrag übergangen: keine Berechtigung.', $answer, 'Meldung nennt übergangene Einträge');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_content_entries WHERE id IN ({$own}, {$foreign}) AND status = 'trash'")->fetchColumn(), 'nur der eigene liegt im Papierkorb');
});

T::run('Klassischer Editor: gespeichertes HTML ohne Skripte, mit Formatierung', static function () use ($has, $site): void {
    $html = '<h2>Titel</h2><p><s>alt</s> <strong>fett</strong></p><table><tbody><tr><td>Zelle</td></tr></tbody></table><hr><img src="/uploads/x.png" alt="Bild">';
    $bad = '<img src=x onerror=alert(1)><img src="y" onerror="alert(\'1\')"><a href=javascript:alert(1)>a</a><a href=\'javascript:alert(1)\'>b</a><script>alert(2)</script>';
    $clean = $site->runPhp('require_once ABSPATH . "includes/functions.php"; update_option("setting_editor_type", "suneditor"); echo \CMS\Services\EditorService::getInstance()->sanitize(' . var_export($html . $bad, true) . '); update_option("setting_editor_type", "editorjs");');
    T::check(preg_match('/onerror|javascript:|<script/i', $clean) === 0, 'nichts Ausführbares', $clean);
    foreach (['<h2>Titel</h2>', '<del>alt</del>', '<strong>fett</strong>', '<td>Zelle</td>', '<hr', 'src="/uploads/x.png"'] as $part) {
        $has($part, $clean, 'erhalten: ' . $part);
    }
});

T::run('Browser: Hub-Site speichern, Bilddialog, Beschriftungen, frühes Speichern', static function () use ($site, $pdo): void {
    exec('node -e ' . escapeshellarg("require('playwright').chromium.executablePath()") . ' 2>&1', $ignored, $code);
    if ($code !== 0) {
        T::info('übersprungen: node mit playwright nicht gefunden (NODE_PATH)');

        return;
    }
    $page = (int) $pdo->query("SELECT id FROM cms_pages WHERE slug = 'zeit'")->fetchColumn();
    $hub = (int) $pdo->query("SELECT MIN(id) FROM cms_site_tables WHERE trashed_at IS NULL AND JSON_EXTRACT(settings_json, '$.content_mode') = 'hub'")->fetchColumn();
    $output = (string) shell_exec('timeout 110 node ' . escapeshellarg(dirname(__DIR__) . '/redaktion-browser.cjs') . ' ' . escapeshellarg($site->base) . ' ' . escapeshellarg(LiveSite::ADMIN_USER) . ' ' . escapeshellarg(LiveSite::ADMIN_PASSWORD) . ' ' . $page . ' ' . $hub . ' 2>&1');
    $result = json_decode((string) strstr($output, '{'), true);
    T::check(is_array($result) && ($result['steps'] ?? []) !== [], 'Browser lief durch', mb_substr($output, 0, 600));
    foreach ($result['steps'] ?? [] as $step) {
        T::check($step['ok'], $step['name'], (string) $step['detail']);
    }
    T::same(2, (int) $pdo->query("SELECT COUNT(*) FROM cms_site_tables WHERE table_name IN ('Hub per Klick', 'Hub per Enter')")->fetchColumn(), 'beide Hub-Sites stehen in der Datenbank');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_kb_entries WHERE title = 'Früh gespeichert'")->fetchColumn(), 'sofort gespeicherter Eintrag steht in der Datenbank');
});

$assertCleanLogs($site);
