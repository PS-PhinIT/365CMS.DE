<?php
/**
 * Mehrfachauswahl (4.5.1): Weiterleitungen, Tabellen, Hub-Sites und Templates, Blockvorlagen, eigene Felder, Formulare,
 * Wissensdatenbank, Download-Kategorien, Kommentare und Community. Eingebunden von run.php, über HTTP und ohne JavaScript.
 *
 * @var LiveSite $site
 * @var PDO $pdo
 * @var string $admin
 * @var Closure $get
 * @var Closure $follow
 * @var Closure $confirmFields
 */

declare(strict_types=1);

/** Formular absenden wie ein Browser: Adresse und versteckte Felder kommen aus der Seite. */
$send = static function (string $list, string $form, string $action, array $ids, array $fields = []) use ($site, $admin, $get): array {
    $html = $get($list);
    if (preg_match('/<form method="post" action="([^"]+)" id="' . $form . '"[^>]*>(.*?)<\/form>/s', $html, $m) !== 1) {
        return ['status' => 0, 'location' => '', 'body' => 'Leiste fehlt: ' . $list];
    }
    preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $m[2], $inputs, PREG_SET_ORDER);
    foreach ($inputs as $input) {
        $fields += [$input[1] => html_entity_decode($input[2], ENT_QUOTES)];
    }

    return $site->request(html_entity_decode($m[1]), $admin, ['bulk_action' => $action, 'ids' => array_map('strval', $ids)] + $fields);
};
/** Zwischenseite bestätigen. */
$confirm = static fn (array $asked, array $change = []): array => $site->request(
    preg_match('/<form method="post" action="([^"]+)"[^>]+data-bulk-confirm>/', $asked['body'], $m) === 1 ? html_entity_decode($m[1]) : '/fehlt',
    $admin,
    $change + $confirmFields($asked['body'])
);
$textOf = static fn (array $response): string => trim(html_entity_decode((string) preg_replace(['/<(script|style)\b.*?<\/\1>/s', '/<[^>]+>/', '/\s+/'], ' ', $response['body']), ENT_QUOTES));
$column = static fn (string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
$value = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();
$add = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
/** Was für jede Liste gleich ist. */
$listing = static function (string $list, string $form, array $ids) use ($get, $send, $follow): void {
    $html = $get($list);
    T::same(1, substr_count($html, 'id="' . $form . '"'), $list . ': eine Leiste');
    $missing = array_filter($ids, static fn (int|string $id): bool => preg_match('/name="ids\[\]" value="' . $id . '" form="' . $form . '"[^>]+aria-label="[^"]+ auswählen"/', $html) !== 1);
    T::same([], array_values($missing), $list . ': Kästchen mit Namen je Zeile');
    T::check(str_contains($html, 'js/admin-bulk') && str_contains($html, 'data-bulk-all="' . $form . '"'), $list . ': Skript und „Alle auswählen“');
    preg_match('/<form[^>]+id="' . $form . '".*?<\/form>/s', $html, $bar);
    T::same(1, substr_count($bar[0] ?? '', '<form'), $list . ': kein Formular im Formular');
    // Die Schutzstufen der Seite gelten für jede Aktion der Leiste, auch wenn die Rückfrage übersprungen wird.
    preg_match_all('/<option value="([^"]+)" data-max="(\d+)"/', $bar[0] ?? '', $options, PREG_SET_ORDER);
    foreach ($options as [, $action, $max]) {
        $message = $follow($send($list, $form, $action, $ids, ['bulk_confirmed' => '1', 'csrf_token' => str_repeat('0', 64)]));
        T::check(preg_match('/Sicherheits(token|prüfung)/u', $message) === 1, $list . ' ' . $action . ': falsches Token abgelehnt', $message);
        $message = $follow($send($list, $form, $action, $form === 'hubTemplatesBulk' ? array_map(static fn (int $i): string => 'p' . $i, range(1, $max + 1)) : range(4000000, 4000000 + (int) $max), ['bulk_confirmed' => '1']));
        T::check(str_contains($message, 'höchstens ' . $max . ' Einträge'), $list . ' ' . $action . ': Obergrenze', $message);
    }
    T::check($options !== [] && str_contains($follow($send($list, $form, 'unbekannt', $ids, ['bulk_confirmed' => '1'])), 'Unbekannte oder nicht erlaubte Aktion.'), $list . ': unbekannte Aktion abgelehnt');
};

// ── Weiterleitungen ─────────────────────────────────────────────────────────

T::run('Weiterleitungen', static function () use ($add, $listing, $send, $confirm, $follow, $textOf, $column, $value, $get, $site, $admin): void {
    $rule = static fn (string $from, string $to, int $active): int => $add('redirect_rules', ['source_path' => $from, 'target_url' => $to, 'is_active' => $active]);
    [$a, $b, $loop] = [$rule('/alt-a', '/neu-a', 1), $rule('/alt-b', '/neu-b', 0), $rule('/neu-a', '/alt-a', 0)];
    $list = '/admin/redirect-manager';
    $listing($list, 'redirectsBulk', [$a, $b, $loop]);
    $message = $follow($send($list, 'redirectsBulk', 'activate', [$a, $b, $loop, 4000000]));
    T::same([1, 1, 0], array_map(static fn (int $id): int => (int) $value("SELECT is_active FROM cms_redirect_rules WHERE id = {$id}"), [$a, $b, $loop]), 'aktiviert; was schon aktiv ist, bleibt aktiv, die Schleife bleibt pausiert');
    T::check(str_contains($message, 'Eine Weiterleitung aktiviert. 3 Einträge wurden nicht bearbeitet.') && str_contains($message, '/alt-a → /neu-a: Die Weiterleitung ist schon aktiv.')
        && str_contains($message, 'würde eine Schleife bilden') && str_contains($message, '4000000: Diese Weiterleitung gibt es nicht mehr.'), 'Gründe', $message);
    $follow($send($list, 'redirectsBulk', 'deactivate', [$a]));
    T::same(0, (int) $value("SELECT is_active FROM cms_redirect_rules WHERE id = {$a}"), 'deaktiviert');
    $asked = $send($list, 'redirectsBulk', 'delete', [$a, $b], ['list_query' => 'seite=2&prefill_source=%2Fx']);
    T::check(str_contains($textOf($asked), '2 Weiterleitungen löschen?') && str_contains($textOf($asked), '/alt-a → /neu-a') && count($column('SELECT id FROM cms_redirect_rules')) === 3, 'Rückfrage mit Anzahl und Namen, nichts gelöscht');
    $done = $confirm($asked);
    T::check(str_ends_with($done['location'], '/admin/redirect-manager?seite=2'), 'Seite bleibt, die Vorbelegung nicht', $done['location']);
    T::check(str_contains($follow($done), '2 Weiterleitungen gelöscht.') && $column('SELECT id FROM cms_redirect_rules') == [$loop], 'gelöscht');
    $site->request($list, $admin, ['csrf_token' => 'falsch', 'action' => 'bulk', 'bulk_action' => 'delete', 'bulk_confirmed' => '1', 'ids' => [(string) $loop]]);
    T::same(1, count($column('SELECT id FROM cms_redirect_rules')), 'falsches Token');
    T::check(!str_contains($get('/admin/not-found-monitor'), 'data-bulk'), '404-Monitor ohne Leiste: einzeln gibt es dort nur „Übernehmen“ mit eigenem Ziel');
});

// ── Tabellen, Hub-Sites, Templates ──────────────────────────────────────────

T::run('Tabellen', static function () use ($add, $listing, $send, $confirm, $follow, $textOf, $column, $value): void {
    $table = static fn (string $name, string $settings = '{}'): int => $add('site_tables', ['table_name' => $name, 'columns_json' => '[]', 'rows_json' => '[]', 'settings_json' => $settings]);
    [$a, $b, $hub] = [$table('Preise'), $table('Termine'), $table('Fremder Hub', '{"content_mode":"hub","hub_slug":"fremd"}')];
    $list = '/admin/site-tables?q=e';
    $listing($list, 'tablesBulk', [$a, $b]);
    T::check(str_contains($follow($send($list, 'tablesBulk', 'duplicate', [$a, $b])), '2 Tabellen dupliziert.'), 'dupliziert');
    $asked = $send($list, 'tablesBulk', 'delete', [$a, $b, $hub]);
    T::check(str_contains($textOf($asked), '3 Tabellen löschen?') && str_contains($textOf($asked), 'Preise') && !str_contains($textOf($asked), 'Fremder Hub'), 'Rückfrage');
    $done = $confirm($asked);
    $message = $follow($done);
    T::check(str_ends_with($done['location'], '/admin/site-tables?q=e') && str_contains($message, '2 Tabellen gelöscht.') && str_contains($message, $hub . ': Tabelle wurde nicht gefunden.'), 'Suche bleibt, Hub-Site abgelehnt', $done['location'] . ' ' . $message);
    T::same(['Fremder Hub', 'Preise (Kopie)', 'Termine (Kopie)'], $column('SELECT table_name FROM cms_site_tables ORDER BY table_name'), 'nur die gewählten');
});

T::run('Hub-Sites und Templates', static function () use ($add, $listing, $send, $confirm, $follow, $textOf, $value, $confirmFields, $column): void {
    $hub = static fn (string $name, string $template): int => $add('site_tables', ['table_name' => $name, 'columns_json' => '[]', 'rows_json' => '[]', 'settings_json' => json_encode(['content_mode' => 'hub', 'hub_slug' => strtolower($name), 'hub_template' => $template])]);
    [$a, $b] = [$hub('Nord', 'general-it'), $hub('Sued', 'general-it')];
    $list = '/admin/hub-sites';
    $listing($list, 'hubSitesBulk', [$a, $b]);
    $follow($send($list, 'hubSitesBulk', 'duplicate', [$a]));
    T::same(1, (int) $value("SELECT COUNT(*) FROM cms_site_tables WHERE table_name = 'Nord (Kopie)'"), 'dupliziert');
    $asked = $send($list . '?q=o', 'hubSitesBulk', 'trash', [$a, $b, 4000000]);
    T::check(str_contains($textOf($asked), '3 Hub-Sites in den Papierkorb legen?') && str_contains($textOf($asked), 'Nord') && str_contains($asked['body'], 'href="/admin/hub-sites?q=o"'), 'Rückfrage, Abbrechen mit Suche');
    $done = $confirm($asked);
    T::check(str_ends_with($done['location'], '/admin/hub-sites?q=o') && str_contains($follow($done), '2 Hub-Sites in den Papierkorb gelegt. Ein Eintrag wurde nicht bearbeitet.'), 'Teilergebnis', $done['location']);
    T::same(2, count($column("SELECT id FROM cms_site_tables WHERE id IN ({$a}, {$b}) AND trashed_at IS NOT NULL")), 'im Papierkorb, nicht gelöscht');

    $list = '/admin/hub-sites?action=templates';
    $listing($list, 'hubTemplatesBulk', ['general-it']);
    $done = $send($list, 'hubTemplatesBulk', 'duplicate', ['general-it', 'gibtesnicht']);
    T::check(str_ends_with($done['location'], '/admin/hub-sites?action=templates') && str_contains($follow($done), 'gibtesnicht: Template nicht gefunden.'), 'kopiert, zurück zu den Templates', $done['location']);
    $keys = array_keys(json_decode((string) $value("SELECT option_value FROM cms_settings WHERE option_name LIKE '%hub%template%' AND option_value LIKE '%(Kopie)%'"), true) ?: []);
    $copy = (string) (array_values(array_filter($keys, static fn (string $key): bool => str_ends_with($key, '-kopie')))[0] ?? '');
    $hub('Nutzer', $copy);
    $follow($send($list, 'hubTemplatesBulk', 'duplicate', [$copy]));
    $asked = $send($list, 'hubTemplatesBulk', 'delete', ['general-it', $copy, $copy . '-kopie']);
    T::same([$copy . '-kopie'], $confirmFields($asked['body'])['ids'] ?? [], 'nur Löschbares geht mit');
    T::check(str_contains($textOf($asked), 'Standard-Template und nicht löschbar.') && str_contains($textOf($asked), 'noch von Hub-Sites verwendet.') && str_contains($asked['body'], 'href="/admin/hub-sites?action=templates"'), 'Gründe');
    $done = $confirm($asked, ['ids' => ['general-it', $copy, $copy . '-kopie']]);
    $message = $follow($done);
    T::check(str_contains($message, 'Ein Template gelöscht. 2 Einträge wurden nicht bearbeitet.') && str_contains($message, 'Standard-Templates können nicht gelöscht werden.') && str_contains($message, 'wird noch von Hub-Sites verwendet'), 'untergeschobene lehnt das Löschen ab', $message);
});

// ── Blockvorlagen ───────────────────────────────────────────────────────────

T::run('Blockvorlagen', static function () use ($add, $listing, $send, $confirm, $follow, $textOf, $column, $site, $author): void {
    $site->runPhp('\\CMS\\Bootstrap::instance(); \\CMS\\Services\\ReusableBlocks\\ReusableBlockService::getInstance()->usages(1);');
    $block = static fn (string $title): int => $add('reusable_blocks', ['title' => $title, 'content' => '{"blocks":[{"type":"paragraph","data":{"text":"x"}}]}', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00']);
    [$free, $used, $late] = [$block('Frei'), $block('Benutzt'), $block('Nachzügler')];
    // Jede Verwendung steht auf einer eigenen Seite: Das Löschen einer Vorlage liest deren Seiten neu ein.
    $usage = static fn (int $id): int => $add('reusable_block_usage', ['block_id' => $id, 'content_type' => 'page',
        'content_id' => $add('pages', ['title' => 'Seite zu ' . $id, 'slug' => 'seite-zu-' . $id, 'content' => '', 'status' => 'draft', 'author_id' => $author])]);
    $usage($used);
    $list = '/admin/reusable-blocks?q=';
    $listing($list, 'blocksBulk', [$free, $used, $late]);
    T::check(str_contains($follow($send($list, 'blocksBulk', 'duplicate', [$free])), 'Eine Vorlage dupliziert.') && count($column('SELECT id FROM cms_reusable_blocks')) === 4, 'dupliziert');
    $asked = $send($list, 'blocksBulk', 'delete', [$free, $used, $late]);
    T::check(str_contains($textOf($asked), '3 Vorlagen löschen?') && str_contains($textOf($asked), 'Benutzt An einer Stelle verwendet. Seite: Seite zu ' . $used), 'Rückfrage nennt die Verwendungen', $textOf($asked));
    $usage($late);
    $message = $follow($confirm($asked));
    T::check(str_contains($message, '2 Vorlagen gelöscht.') && str_contains($message, 'Nachzügler: Die Vorlage wird an 1 Stelle(n) verwendet.'), 'neue Verwendung nach der Rückfrage: nicht gelöscht', $message);
    T::same([$late], array_map('intval', $column("SELECT id FROM cms_reusable_blocks WHERE id IN ({$free}, {$used}, {$late})")), 'Bestand');
});

// ── Eigene Felder ───────────────────────────────────────────────────────────

T::run('Eigene Felder', static function () use ($add, $listing, $send, $confirm, $follow, $textOf, $column): void {
    $group = static fn (string $name): int => $add('custom_field_groups', ['name' => $name, 'slug' => strtolower($name), 'target_types_json' => '["post"]']);
    $field = static fn (int $id, string $key, int $searchable = 0): int => $add('custom_fields', ['group_id' => $id, 'name' => 'Feld ' . $key, 'field_key' => $key, 'type' => 'text', 'is_searchable' => $searchable]);
    [$a, $b] = [$group('Technik'), $group('Leer')];
    [$one, $two, $three] = [$field($a, 'eins'), $field($a, 'zwei', 1), $field($a, 'drei')];
    $list = '/admin/custom-fields?action=group&id=' . $a;
    $listing($list, 'fieldsBulk', [$one, $two, $three]);
    $asked = $send($list, 'fieldsBulk', 'delete', [$one, $two]);
    T::check(str_contains($textOf($asked), '2 Felder löschen?') && str_contains($asked['body'], 'href="/admin/custom-fields?action=group&amp;id=' . $a . '"'), 'Rückfrage, Abbrechen zurück zur Gruppe');
    $done = $confirm($asked);
    $message = $follow($done);
    T::check(str_ends_with($done['location'], 'action=group&id=' . $a) && str_contains($message, '2 Felder gelöscht. Damit die Suche'), 'zurück zur Gruppe, Hinweis auf den Suchindex', $done['location'] . ' ' . $message);
    T::same([$three], array_map('intval', $column('SELECT id FROM cms_custom_fields')), 'nur die gewählten');
    $listing('/admin/custom-fields', 'fieldGroupsBulk', [$a, $b]);
    $asked = $send('/admin/custom-fields', 'fieldGroupsBulk', 'delete', [$a, $b]);
    T::check(str_contains($textOf($asked), 'Technik Felder: Feld drei') && str_contains($textOf($asked), 'Leer Ohne Felder.'), 'Rückfrage nennt die Felder');
    $follow($confirm($asked));
    T::same([[], []], [$column('SELECT id FROM cms_custom_field_groups'), $column('SELECT id FROM cms_custom_fields')], 'Gruppen samt Feldern gelöscht');
});

// ── Formulare ───────────────────────────────────────────────────────────────

T::run('Formulare', static function () use ($add, $listing, $send, $confirm, $follow, $textOf, $value, $get, $confirmFields): void {
    $form = static fn (string $key): int => $add('form_forms', ['form_key' => $key, 'title' => 'Formular ' . $key, 'status' => 'inactive', 'fields_json' => '[]', 'settings_json' => '{}']);
    [$a, $b] = [$form('anfrage'), $form('umfrage')];
    $get('/admin/forms');
    $builtin = (int) $value('SELECT id FROM cms_form_forms WHERE is_builtin = 1');
    $status = static fn (int $id): string => (string) $value("SELECT status FROM cms_form_forms WHERE id = {$id}");
    $listing('/admin/forms', 'formsBulk', [$a, $b, $builtin]);
    $done = $send('/admin/forms?status=inactive', 'formsBulk', 'activate', [$a, $b]);
    T::check(str_ends_with($done['location'], '?status=inactive') && str_contains($follow($done), '2 Formulare aktiviert.') && $status($a) === 'active', 'aktiviert, Filter bleibt', $done['location']);
    $follow($send('/admin/forms', 'formsBulk', 'deactivate', [$b]));
    T::same('inactive', $status($b), 'deaktiviert');
    $asked = $send('/admin/forms', 'formsBulk', 'trash', [$a, $b, $builtin]);
    T::check(str_contains($textOf($asked), '2 Formulare in den Papierkorb?') && str_contains($textOf($asked), 'Das eingebaute Kontaktformular kann nicht gelöscht werden.'), 'Rückfrage, eingebautes ausgelassen');
    T::check(str_contains($follow($confirm($asked, ['ids' => [(string) $a, (string) $b, (string) $builtin]])), '2 Formulare in den Papierkorb verschoben. Ein Eintrag wurde nicht bearbeitet.') && $status($builtin) !== 'trash', 'eingebautes auch untergeschoben nicht');
    T::check(!str_contains($get('/admin/forms?status=trash'), '<option value="activate"'), 'im Papierkorb nur Wiederherstellen und Löschen');
    $follow($send('/admin/forms?status=trash', 'formsBulk', 'restore', [$a]));
    T::same(['active', 'trash'], [$status($a), $status($b)], 'mit altem Status wiederhergestellt');
    $asked = $send('/admin/forms?status=trash', 'formsBulk', 'delete', [$a, $b]);
    T::check(($confirmFields($asked['body'])['ids'] ?? []) === [(string) $b] && str_contains($textOf($asked), 'Eingänge: 0') && str_contains($textOf($asked), 'Endgültig löschen lassen sich nur Formulare im Papierkorb.'), 'nur aus dem Papierkorb');
    $follow($confirm($asked));
    T::same(['active', ''], [$status($a), $status($b)], 'endgültig gelöscht');
});

// ── Wissensdatenbank ────────────────────────────────────────────────────────

T::run('Wissensdatenbank', static function () use ($add, $listing, $send, $confirm, $follow, $textOf, $column, $value): void {
    $category = static fn (string $name): int => $add('kb_categories', ['name' => $name, 'slug' => strtolower($name)]);
    [$net, $mail] = [$category('Netz'), $category('Post')];
    $entry = static fn (string $title, string $category): int => $add('kb_entries', ['title' => $title, 'keyword' => $title, 'slug' => strtolower($title), 'category' => $category]);
    [$a, $b, $c] = [$entry('Router', 'Netz'), $entry('Switch', 'Netz'), $entry('Spam', 'Post')];
    $list = '/admin/knowledgebase?section=entries&category=Netz';
    $listing($list, 'kbEntriesBulk', [$a, $b]);
    $asked = $send($list, 'kbEntriesBulk', 'trash', [$a, 4000000]);
    T::check(str_contains($textOf($asked), '2 Einträge in den Papierkorb legen?') && str_contains($textOf($asked), 'Router') && str_contains($asked['body'], 'href="/admin/knowledgebase?section=entries&amp;category=Netz"'), 'Rückfrage, Abbrechen mit Filter');
    $done = $confirm($asked);
    $message = $follow($done);
    T::check(str_ends_with($done['location'], '?section=entries&category=Netz') && str_contains($message, 'Einen Eintrag in den Papierkorb gelegt. Ein Eintrag wurde nicht bearbeitet.'), 'Filter bleibt, Teilergebnis', $done['location'] . ' ' . $message);
    T::same([$a], array_map('intval', $column('SELECT id FROM cms_kb_entries WHERE trashed_at IS NOT NULL')), 'im Papierkorb');
    $list = '/admin/knowledgebase?section=categories';
    $listing($list, 'kbCategoriesBulk', [$net, $mail]);
    $done = $confirm($send($list, 'kbCategoriesBulk', 'delete', [$net, $mail]));
    T::check(str_ends_with($done['location'], '?section=categories') && str_contains($follow($done), '2 Kategorien gelöscht.'), 'Kategorien gelöscht', $done['location']);
    T::same([0, 3], [(int) $value('SELECT COUNT(*) FROM cms_kb_entries WHERE category IS NOT NULL'), (int) $value('SELECT COUNT(*) FROM cms_kb_entries')], 'Einträge bleiben ohne Kategorie');
});

// ── Download-Kategorien ─────────────────────────────────────────────────────

T::run('Download-Kategorien', static function () use ($add, $listing, $send, $confirm, $follow, $textOf, $column): void {
    $term = static fn (string $name): int => $add('downloads_terms', ['term_type' => 'category', 'name' => $name, 'slug' => strtolower($name)]);
    [$a, $b, $c] = [$term('Treiber'), $term('Skripte'), $term('Bleibt')];
    $list = '/admin/downloads?tab=categories';
    $listing($list, 'downloadCategoriesBulk', [$a, $b, $c]);
    $asked = $send($list, 'downloadCategoriesBulk', 'delete', [$a, $b, 4000000]);
    T::check(str_contains($textOf($asked), '3 Kategorien löschen?') && str_contains($textOf($asked), 'Treiber') && str_contains($asked['body'], 'href="/admin/downloads?tab=categories"'), 'Rückfrage');
    $done = $confirm($asked);
    $message = $follow($done);
    T::check(str_ends_with($done['location'], '?tab=categories') && str_contains($message, '2 Kategorien gelöscht.') && str_contains($message, '4000000: '), 'Teilergebnis', $message);
    T::same([$c], array_map('intval', $column("SELECT id FROM cms_downloads_terms WHERE id IN ({$a}, {$b}, {$c})")), 'nur die gewählten');
});

// ── Kommentare und Community ────────────────────────────────────────────────

T::run('Kommentare: „Ausstehend“ auch gesammelt', static function () use ($add, $get, $site, $admin, $value, $first): void {
    $id = $add('comments', ['post_id' => $first, 'author' => 'Gast', 'author_email' => 'gast@example.org', 'content' => 'Hallo', 'status' => 'approved']);
    $html = $get('/admin/comments');
    T::check(str_contains($html, '<option value="pending">Ausstehend</option>'), 'Aktion angeboten');
    $site->request('/admin/comments', $admin, ['csrf_token' => LiveSite::csrfToken($html, 'page-body'), 'action' => 'bulk', 'bulk_action' => 'pending', 'ids' => [(string) $id]]);
    T::same('pending', $value("SELECT status FROM cms_comments WHERE id = {$id}"), 'zurückgestellt');
});

T::run('Community: Freigaben, Sperren, Ränge', static function () use ($add, $listing, $send, $confirm, $follow, $textOf, $column, $value, $site, $author): void {
    $site->runPhp("\\CMS\\Bootstrap::instance(); \\CMS\\Services\\SettingsService::getInstance()->setMany('core_modules', ['community' => true]);");
    $forum = $add('community_forums', ['title' => 'Allgemein', 'slug' => 'allgemein']);
    $topic = $add('community_topics', ['forum_id' => $forum, 'user_id' => $author, 'title' => 'Frage', 'slug' => 'frage', 'status' => 'published']);
    $post = static fn (): int => $add('community_posts', ['topic_id' => $topic, 'forum_id' => $forum, 'user_id' => $author, 'body' => 'Text', 'body_html' => '<p>Text</p>', 'status' => 'pending']);
    [$a, $b, $c] = [$post(), $post(), $post()];
    $listing('/admin/community-queue', 'communityQueueBulk', [$a, $b, $c]);
    $message = $follow($send('/admin/community-queue', 'communityQueueBulk', 'approve', [$a, $b, 4000000]));
    T::same([$c], array_map('intval', $column("SELECT id FROM cms_community_posts WHERE status = 'pending'")), 'freigegeben');
    T::check(str_contains($message, '2 Beiträge freigegeben.') && str_contains($message, 'Beitrag #4000000: '), 'Teilergebnis', $message);

    $member = $site->createUser('mitglied', 'Mitglied-2026!x');
    $ban = $add('community_bans', ['user_id' => $member, 'reason' => 'Werbung', 'starts_at' => '2026-01-01 00:00:00']);
    $listing('/admin/community-sanctions', 'communitySanctionsBulk', [$ban]);
    T::check(str_contains($follow($send('/admin/community-sanctions', 'communitySanctionsBulk', 'lift', [$ban])), 'Eine Sperre aufgehoben.') && $value("SELECT lifted_at FROM cms_community_bans WHERE id = {$ban}") !== null, 'Sperre aufgehoben');

    $ranks = [$add('community_ranks', ['title' => 'Neuling', 'min_posts' => 0]), $add('community_ranks', ['title' => 'Profi', 'min_posts' => 50])];
    $listing('/admin/community-ranks', 'communityRanksBulk', $ranks);
    $asked = $send('/admin/community-ranks', 'communityRanksBulk', 'delete', $ranks);
    T::check(str_contains($textOf($asked), '2 Ränge löschen?') && str_contains($textOf($asked), 'Neuling'), 'Rückfrage');
    $follow($confirm($asked));
    T::same([], $column('SELECT id FROM cms_community_ranks WHERE id IN (' . implode(', ', $ranks) . ')'), 'Ränge gelöscht');
});
