<?php
declare(strict_types=1);

// Teil von release-4.4.6: Freigabe. Geprüfter Stand, Ablaufdatum, unteilbares Speichern, SEO-Angaben, Übersetzungen, Slugs.

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());

    return;
}

$site = LiveSite::start('audit446freigabe');
$pdo = $site->pdo();
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$site->createUser('zweit', 'Zweit-Live-2026!x', 'admin');
$otherJar = (string) $site->login('zweit', 'Zweit-Live-2026!x');
$pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('content_additional_locales', '[\"fr\"]', 1)");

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
$pdo->exec("INSERT INTO cms_post_categories (name, slug) VALUES ('Alt', 'alt'), ('Neu', 'neu')");
$category = (int) $one("SELECT id FROM cms_post_categories WHERE slug = 'alt'");
/** Editor öffnen, Felder ändern, speichern. */
$save = static function (string $type, array $fields, string $query = '') use ($site, $jar, $form, $send): string {
    $path = '/admin/' . $type . 's?action=edit' . (isset($fields['id']) ? '&id=' . $fields['id'] : '') . $query;

    return $send($path, $jar, $fields + $form($site->request($path, $jar)['body'], 'canonical_url'));
};
$insert = static function (string $type, array $values) use ($pdo, $category): int {
    // Beiträge erfüllen die Veröffentlichungs-Checkliste.
    $values += $type === 'post' ? ['featured_image' => 'uploads/x.jpg', 'meta_description' => str_repeat('Beschreibung ', 10) . 'Ende', 'category_id' => $category] : [];
    $values += ['title' => 'Inhalt', 'slug' => 'inhalt-' . bin2hex(random_bytes(4)), 'content' => '', 'status' => 'draft', 'author_id' => 1, 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00'];
    $pdo->prepare("INSERT INTO cms_{$type}s (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$workflow = static fn (string $path, array $fields, string $jar): string => $send($path, $jar, $fields + ['workflow_action' => 'approve']);
$bulk = static function (string $type, array $ids, array $fields) use ($site, $jar, $send): string {
    $path = '/admin/' . $type . 's';

    return $send($path, $jar, $fields + ['csrf_token' => LiveSite::csrfToken($site->request($path, $jar)['body']), 'action' => 'bulk', 'bulk_ids' => implode(',', $ids), 'ids' => $ids]);
};
$expireCron = static fn (): string => $site->runPhp("require_once dirname(__DIR__) . '/includes/functions.php';\n" . '\CMS\Services\Content\ContentExpiryService::instance()->processExpired();');
/** Ein Schreibzugriff schlägt fehl, solange $work läuft. */
$failing = static function (string $trigger, callable $work) use ($pdo): mixed {
    $pdo->exec('CREATE TRIGGER cms_test_fail ' . $trigger . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Testfehler'");
    try {
        return $work();
    } finally {
        $pdo->exec('DROP TRIGGER cms_test_fail');
    }
};

$typeForm = $site->request('/admin/content-types?action=type', $jar)['body'];
$site->request('/admin/content-types', $jar, ['csrf_token' => LiveSite::csrfToken($typeForm, 'admin-content-types-page'), 'action' => 'save', 'id' => '0', 'label' => 'Projekte', 'singular' => 'Projekt',
    'key' => 'projekt', 'route_prefix' => 'projekte', 'content' => '1', 'excerpt' => '1', 'image' => '1', 'archive' => '1', 'is_active' => '1']);
$typeId = (int) $one("SELECT id FROM cms_content_types WHERE slug = 'projekt'");

T::run('Freigeben gilt nur für den geöffneten Stand', static function () use ($has, $site, $pdo, $jar, $otherJar, $form, $text, $one, $editor, $insert, $workflow, $save, $typeId): void {
    $pdo->exec("INSERT INTO cms_content_entries (content_type_id, title, slug, content, status, author_id, created_at, updated_at) VALUES ({$typeId}, 'Eintrag', 'eintrag', '', 'pending', 1, NOW(), NOW())");
    $entry = (int) $pdo->lastInsertId();
    foreach (['post' => $insert('post', ['status' => 'pending']), 'page' => $insert('page', ['status' => 'pending']), 'entry' => $entry] as $type => $id) {
        $table = $type === 'entry' ? 'cms_content_entries' : "cms_{$type}s";
        $path = $type === 'entry' ? "/admin/content-entries?type=projekt&action=edit&id={$id}" : "/admin/{$type}s?action=edit&id={$id}";
        $status = static fn (): string => (string) $one("SELECT status FROM {$table} WHERE id = {$id}");
        // Felder des Freigabeformulars: Es steht hinter dem Editorformular und trägt keinen Titel.
        $approval = static function (string $html) use ($form): array {
            return $form((string) preg_replace('/^.*?(<form[^>]*data-workflow-form)/s', '$1', $html), '_action');
        };
        $seen = $approval($site->request($path, $otherJar)['body']);
        T::check(($seen['edit_base_version'] ?? '') !== '', "{$type}: Freigabeformular nennt den geladenen Stand");
        foreach (['title' => 'Nachgeschoben', 'title_en' => 'Pushed later'] as $column => $value) {
            $pdo->prepare("UPDATE {$table} SET {$column} = ? WHERE id = {$id}")->execute([$value]);
            $answer = $workflow($path, $seen, $otherJar);
            T::same('pending', $status(), "{$type}: geänderter Stand ({$column}) wird nicht veröffentlicht");
            $has('seit dem Öffnen geändert', $text($answer), "{$type}: Meldung ({$column})");
            $seen = $approval($answer);
            $has($value, $answer, "{$type}: aktueller Stand wird gezeigt ({$column})");
        }
        $answer = $workflow($path, $seen, $otherJar);
        T::same('published', $status(), "{$type}: neuer Stand geht");
        $token = $approval($site->request($path, $otherJar)['body'])['csrf_token'] ?? '';
        $has('wartet nicht auf eine Prüfung', $text($workflow($path, ['csrf_token' => $token] + $seen, $otherJar)), "{$type}: zweiter Klick aus einem alten Fenster");
        // Ohne Angabe (ältere Formulare, Plugins) wie bisher
        $pdo->exec("UPDATE {$table} SET status = 'pending' WHERE id = {$id}");
        $workflow($path, array_diff_key($approval($site->request($path, $otherJar)['body']), ['edit_base_version' => 1]), $otherJar);
        T::same('published', $status(), "{$type}: ohne Angabe des Stands wie bisher");
    }
});

T::run('Abgelaufenes geht zurück auf Entwurf, auch nach erneuter Veröffentlichung', static function () use ($pdo, $one, $insert, $expireCron): void {
    $old = ['expires_at' => '2026-01-02 00:00:00', 'expiry_notified_at' => '2026-01-02 01:00:00'];
    $ids = ['post' => $insert('post', $old + ['status' => 'published', 'published_at' => '2026-01-01 00:00:00']), 'page' => $insert('page', $old + ['status' => 'published'])];
    $status = static fn (): array => array_map(static fn (string $type): string => (string) $one("SELECT status FROM cms_{$type}s WHERE id = {$ids[$type]}"), array_combine(array_keys($ids), array_keys($ids)));
    $pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('setting_content_expiry_action', 'mark', 1)");
    $expireCron();
    T::same(['post' => 'published', 'page' => 'published'], $status(), '„Nur Hinweis“: bleibt sichtbar');
    $pdo->exec("UPDATE cms_settings SET option_value = 'draft' WHERE option_name = 'setting_content_expiry_action'");
    $expireCron();
    T::same(['post' => 'draft', 'page' => 'draft'], $status(), '„Zurückstufen“ greift trotz früherer Meldung');
});

T::run('Veröffentlichen mit vergangenem Ablaufdatum wird abgelehnt', static function () use ($has, $site, $pdo, $jar, $otherJar, $form, $text, $one, $insert, $save, $bulk): void {
    $past = ['expires_at' => '2026-01-02 00:00:00'];
    foreach (['post', 'page'] as $type) {
        $status = static fn (int $id): string => (string) $one("SELECT status FROM cms_{$type}s WHERE id = {$id}");
        $id = $insert($type, $past + ['title' => 'Alt ' . $type]);
        $has('Ablaufdatum', $text($save($type, ['id' => $id, 'status' => 'published'])), "{$type}: Editor nennt das Ablaufdatum");
        T::same('draft', $status($id), "{$type}: Editor veröffentlicht nicht");
        $save($type, ['id' => $id, 'title' => 'Neu ' . $type]);
        T::same('Neu ' . $type, (string) $one("SELECT title FROM cms_{$type}s WHERE id = {$id}"), "{$type}: Entwurf lässt sich weiter speichern");
        $free = $insert($type, ['title' => 'Frei ' . $type]);
        $answer = $text($bulk($type, [$id, $free], ['bulk_action' => 'publish']));
        T::same(['draft', 'published'], [$status($id), $status($free)], "{$type}: Sammelaktion lässt nur den abgelaufenen aus");
        $has('Neu ' . $type, $answer, "{$type}: Meldung nennt ihn");
        $pdo->exec("UPDATE cms_{$type}s SET status = 'pending' WHERE id = {$id}");
        $html = $site->request("/admin/{$type}s?action=edit&id={$id}", $otherJar)['body'];
        $fields = $form((string) preg_replace('/^.*?(<form[^>]*id="' . $type . 'WorkflowForm")/s', '$1', $html), '_action');
        $answer = $site->request("/admin/{$type}s?action=edit&id={$id}", $otherJar, $fields + ['workflow_action' => 'approve']);
        T::same('pending', $status($id), "{$type}: Freigabe veröffentlicht nicht");
        $save($type, ['id' => $id, 'status' => 'published', 'expires_date' => '2099-01-01', 'expires_time' => '']);
        T::same('published', $status($id), "{$type}: mit neuem Datum geht es");
    }
    // Geplant: Ablauf vor dem Veröffentlichungstermin
    $id = $insert('post', ['title' => 'Geplant']);
    $save('post', ['id' => $id, 'status' => 'published', 'publish_date' => '2098-01-01', 'publish_time' => '08:00', 'expires_date' => '2097-01-01']);
    T::same('draft', (string) $one("SELECT status FROM cms_posts WHERE id = {$id}"), 'Ablauf vor dem Termin wird abgelehnt');
    $id = $insert('post', ['title' => 'Termin', 'status' => 'published', 'published_at' => date('Y-m-d 08:00:00', time() + 5 * 86400), 'expires_at' => date('Y-m-d 08:00:00', time() + 10 * 86400)]);
    $calendar = $site->request('/admin/editorial-calendar', $jar)['body'];
    preg_match('/"csrfToken":"([^"]+)"/', $calendar, $token);
    $move = static fn (int $days): array => $site->request('/admin/editorial-calendar-api', $jar, ['action' => 'move', 'csrf_token' => $token[1] ?? '', 'type' => 'post', 'id' => (string) $id, 'date' => date('Y-m-d', time() + $days * 86400)]);
    $before = $one("SELECT published_at FROM cms_posts WHERE id = {$id}");
    $has('abgelaufen', (string) (json_decode($move(12)['body'], true)['error'] ?? json_decode($move(12)['body'], true)['message'] ?? ''), 'Kalender: Meldung');
    T::same($before, $one("SELECT published_at FROM cms_posts WHERE id = {$id}"), 'Kalender: Termin nach dem Ablauf wird abgelehnt');
    $move(7);
    T::check($before !== $one("SELECT published_at FROM cms_posts WHERE id = {$id}"), 'Kalender: Termin vor dem Ablauf geht');
});

T::run('Speichern ist unteilbar', static function () use ($has, $site, $pdo, $jar, $row, $one, $text, $form, $send, $insert, $save, $bulk, $failing): void {
    $other = (int) $one("SELECT id FROM cms_post_categories WHERE slug = 'neu'");
    foreach (['post', 'page'] as $type) {
        $id = $insert($type, ['title' => 'Alter Stand']);
        $save($type, ['id' => $id, 'og_title' => 'Alt', 'robots_index' => '1'] + ($type === 'post' ? ['tags' => 'Alttag'] : []));
        $state = static fn (): array => $row("SELECT c.title, c.updated_at, s.og_title, s.robots_index FROM cms_{$type}s c JOIN cms_seo_meta s ON s.content_type = '{$type}' AND s.content_id = c.id WHERE c.id = {$id}")
            + ['tags' => $type === 'post' ? $pdo->query("SELECT t.name FROM cms_post_tag_rel r JOIN cms_post_tags t ON t.id = r.tag_id WHERE r.post_id = {$id}")->fetchAll(\PDO::FETCH_COLUMN) : []];
        $before = $state();
        $answer = $failing('BEFORE UPDATE ON cms_seo_meta', static fn (): string => $save($type, ['id' => $id, 'title' => 'Halb', 'og_title' => 'Neu'] + ($type === 'post' ? ['tags' => 'Neutag'] : [])));
        T::same($before, $state(), "{$type}: Fehler bei den SEO-Angaben lässt alles stehen");
        $has('konnte nicht gespeichert werden', $text($answer), "{$type}: Meldung sagt es");
        $count = (int) $one("SELECT COUNT(*) FROM cms_{$type}s");
        $failing('BEFORE INSERT ON cms_seo_meta', static fn (): string => $save($type, ['title' => 'Halb neu']));
        T::same($count, (int) $one("SELECT COUNT(*) FROM cms_{$type}s"), "{$type}: kein neuer Inhalt ohne SEO-Angaben");
        if ($type === 'post') {
            $failing('BEFORE INSERT ON cms_post_tag_rel', static fn (): string => $save($type, ['id' => $id, 'title' => 'Halb', 'tags' => 'Neutag']));
            T::same($before, $state(), 'post: Fehler bei den Schlagwörtern lässt alles stehen');
            $save('post', ['id' => $id, 'title' => 'Zweiter Stand', 'tags' => 'Zweittag']);
            $revision = (int) $one("SELECT id FROM cms_post_revisions WHERE post_id = {$id} AND title = 'Alter Stand' ORDER BY id DESC LIMIT 1");
            $second = $state();
            $path = "/admin/posts?action=edit&id={$id}";
            $token = json_decode($site->request('/admin/post-editor-api?action=token&post_id=' . $id, $jar)['body'], true)['token'] ?? '';
            $restore = static fn (): array => $site->request('/admin/post-editor-api', $jar, ['action' => 'restore', 'csrf_token' => $token, 'post_id' => (string) $id, 'revision_id' => (string) $revision]);
            $failing('BEFORE INSERT ON cms_post_tag_rel', $restore);
            T::same($second['title'], $state()['title'], 'post: gescheiterte Wiederherstellung lässt alles stehen');
            $failing('BEFORE INSERT ON cms_post_category_rel', static fn (): string => $bulk('post', [$id], ['bulk_action' => 'set_category', 'bulk_category_id' => (string) $other]));
            T::check((int) $one("SELECT category_id FROM cms_posts WHERE id = {$id}") !== $other, 'post: gescheiterte Sammelaktion lässt die Kategorie stehen');
        }
    }
    // Deadlock: Die Datenbank bricht den ersten Versuch ab, der zweite speichert.
    $id = $insert('post', ['title' => 'Verklemmt']);
    $save('post', ['id' => $id, 'og_title' => 'Alt']);
    $pdo->exec('CREATE TABLE cms_test_once (n INT) ENGINE=MyISAM');
    $pdo->exec("CREATE TRIGGER cms_test_fail BEFORE UPDATE ON cms_seo_meta FOR EACH ROW BEGIN IF (SELECT COUNT(*) FROM cms_test_once) = 0 THEN INSERT INTO cms_test_once VALUES (1); SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Deadlock'; END IF; END");
    try {
        $save('post', ['id' => $id, 'title' => 'Gelöst', 'og_title' => 'Neu']);
    } finally {
        $pdo->exec('DROP TRIGGER cms_test_fail');
    }
    T::same(['title' => 'Gelöst', 'og_title' => 'Neu'], $row("SELECT c.title, s.og_title FROM cms_posts c JOIN cms_seo_meta s ON s.content_type = 'post' AND s.content_id = c.id WHERE c.id = {$id}"), 'nach einem Deadlock speichert der zweite Versuch');
    T::same(1, (int) $one('SELECT COUNT(*) FROM cms_test_once'), 'der Deadlock kam vor');
    $pdo->exec('DROP TABLE cms_test_once');
});

T::run('Zu lange SEO-Adressen: Ablehnung mit Feld, noindex bleibt', static function () use ($has, $site, $pdo, $jar, $row, $text, $insert, $form, $send, $save): void {
    $long = 'https://example.test/' . str_repeat('a', 500);
    foreach (['post', 'page'] as $type) {
        $id = $insert($type, ['title' => 'Länge']);
        $save($type, ['id' => $id, 'canonical_url' => 'https://example.test/x', 'og_title' => 'OG'] + ['robots_index' => '0']);
        $pdo->exec("UPDATE cms_seo_meta SET robots_index = 0 WHERE content_type = '{$type}' AND content_id = {$id}");
        $state = static fn (): array => $row("SELECT c.title, s.canonical_url, s.og_title, s.og_image, s.robots_index FROM cms_{$type}s c JOIN cms_seo_meta s ON s.content_type = '{$type}' AND s.content_id = c.id WHERE c.id = {$id}");
        $before = $state();
        foreach (['canonical_url' => 'Canonical', 'og_image' => 'Social-Media-Bild', 'twitter_image' => 'Twitter/X'] as $field => $label) {
            $answer = $text($save($type, ['id' => $id, 'title' => 'Neu', $field => $long]));
            $has($label, mb_substr($answer, (int) mb_strpos($answer, 'ist zu lang') - 80, 160), "{$type}: Meldung nennt {$field}");
            T::same($before, $state(), "{$type}: {$field} zu lang, nichts gespeichert");
        }
    }
    $audit = $site->request('/admin/seo-audit', $jar)['body'];
    $answer = $text($send('/admin/seo-audit', $jar, ['meta_title' => 'Neu', 'canonical_url' => $long, 'content_type' => 'page', 'content_id' => (string) $id] + $form($audit, 'canonical_url')));
    $has('ist zu lang', $answer, 'SEO-Audit: Meldung');
    T::same($before, $state(), 'SEO-Audit: nichts gespeichert');
    T::same('', (string) $row("SELECT meta_title FROM cms_pages WHERE id = {$id}")['meta_title'], 'SEO-Audit: auch der Meta-Titel nicht');
});

T::run('Übersetzungen: Das ältere Fenster überschreibt nichts', static function () use ($has, $site, $pdo, $jar, $otherJar, $form, $send, $text, $one, $insert, $editor): void {
    $post = $insert('post', ['title' => 'Deutsch', 'content' => $editor('Text'), 'title_en' => 'English', 'content_en' => $editor('Text')]);
    $pdo->exec("INSERT INTO cms_post_tags (name, slug) VALUES ('Übersetzbar', 'uebersetzbar')");
    $tag = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO cms_site_tables (table_name, columns_json, rows_json, settings_json, created_at, updated_at) VALUES ('Hub', '[]', '[]', '{\"content_mode\":\"hub\",\"hub_slug\":\"hub\",\"hub_title\":\"Titel\",\"hub_hero_title\":\"Titel\"}', NOW(), NOW())");
    $hub = (int) $pdo->lastInsertId();
    $send('/admin/translations', $jar, ['source' => 'Mandant', 'note' => 'alt', 'targets' => ['fr' => 'client']] + $form($site->request('/admin/translations?action=glossary', $jar)['body'], 'source'));
    preg_match('/action=glossary&(?:amp;)?id=([^"#&]+)/', $site->request('/admin/translations?action=glossary', $jar)['body'], $term);
    $hubPath = "/admin/translations?action=hub&id={$hub}&locale=fr";
    preg_match('/name="texts\[([^\]]+)\]"/', $site->request($hubPath, $jar)['body'], $hubKey);
    $set = static fn (string $group, string $key, array $value): array => [$group => [$key => $value]];
    // Name => [Adresse, Feld nur in diesem Formular, Eingabe A, Eingabe B, Abfrage des Stands]
    $cases = [
        'neue Fassung' => ["/admin/translations?action=edit&type=post&id={$post}&locale=fr", 'title', ['title' => 'Titre A', 'excerpt' => 'de A'], ['title' => 'Titre B'], "SELECT title FROM cms_content_translations WHERE entity_type = 'post' AND entity_id = {$post} AND locale = 'fr'"],
        'Fassung' => ["/admin/translations?action=edit&type=post&id={$post}&locale=fr", 'title', ['title' => 'Titre A2'], ['title' => 'Titre B2'], "SELECT title FROM cms_content_translations WHERE entity_type = 'post' AND entity_id = {$post} AND locale = 'fr'"],
        'SEO Englisch' => ["/admin/translations?action=edit&type=post&id={$post}&locale=en", 'meta[meta_title]', ['meta' => ['meta_title' => 'Meta A']], ['meta' => ['meta_title' => 'Meta B']], "SELECT JSON_UNQUOTE(JSON_EXTRACT(meta_json, '$.meta_title')) FROM cms_content_translations WHERE entity_type = 'post' AND entity_id = {$post} AND locale = 'en'"],
        'Begriffe' => ['/admin/translations?action=terms&type=tag&locale=fr', "terms[{$tag}][name]", ['terms' => [$tag => ['name' => 'Begriff A']]], ['terms' => [$tag => ['name' => 'Begriff B']]], "SELECT title FROM cms_content_translations WHERE entity_type = 'tag' AND entity_id = {$tag} AND locale = 'fr'"],
        'Hub-Texte' => [$hubPath, 'texts[' . ($hubKey[1] ?? '') . ']', ['texts' => [$hubKey[1] ?? '' => 'Hub A']], ['texts' => [$hubKey[1] ?? '' => 'Hub B']], "SELECT JSON_UNQUOTE(JSON_EXTRACT(content_json, '$.\"" . ($hubKey[1] ?? '') . "\"')) FROM cms_content_translations WHERE entity_type LIKE 'hub%' AND entity_id = {$hub} AND locale = 'fr'"],
        'Glossar' => ['/admin/translations?action=glossary&id=' . ($term[1] ?? ''), 'source', ['note' => 'Hinweis A'], ['note' => 'Hinweis B'], "SELECT option_value FROM cms_settings WHERE option_value LIKE '%Mandant%'"],
    ];
    foreach ($cases as $name => [$path, $marker, $first, $second, $query]) {
        $value = static fn (array $input): string => (string) (array_values(is_array($v = reset($input)) ? (is_array(reset($v)) ? reset($v) : $v) : [$v])[0]);
        $stored = static fn (): string => (string) $one($query);
        $mine = $form($site->request($path, $otherJar)['body'], $marker);
        $theirs = $form($site->request($path, $jar)['body'], $marker);
        T::check(($mine['edit_base_version'] ?? '') !== '', $name . ': Formular trägt den geladenen Stand');
        $answer = $send('/admin/translations', $jar, array_replace_recursive($theirs, $first));
        T::check(!str_contains($text($answer), 'inzwischen an anderer Stelle geändert'), $name . ': erstes Fenster ohne Rückfrage', mb_substr((string) strstr($text($answer), 'Übersetzungen'), 0, 500));
        $has($value($first), $stored(), $name . ': erstes Fenster gespeichert');
        $rejected = $send('/admin/translations', $otherJar, array_replace_recursive($mine, $second));
        $has($value($first), $stored(), $name . ': zweites Fenster überschreibt nichts');
        $has('inzwischen an anderer Stelle geändert', $text($rejected), $name . ': Meldung');
        $again = $form($rejected, $marker);
        $has($value($second), (string) json_encode($again, JSON_UNESCAPED_UNICODE), $name . ': Eingaben bleiben im Formular');
        $again = $form($send('/admin/translations', $otherJar, $again), $marker);
        $has($value($first), $stored(), $name . ': erneutes Absenden ohne Bestätigung überschreibt weiter nichts');
        preg_match('/name="edit_conflict_confirm" value="([0-9a-f]+)"/', $rejected, $confirm);
        $send('/admin/translations', $otherJar, ['edit_conflict_confirm' => $confirm[1] ?? ''] + $again);
        $has($value($second), $stored(), $name . ': „Trotzdem speichern“ speichert');
    }
});

T::run('Alte Übersetzungsversion: gilt nach geändertem deutschem Text als veraltet', static function () use ($site, $pdo, $jar, $form, $send, $one, $insert, $editor): void {
    $id = $insert('post', ['title' => 'Quelle', 'content' => $editor('Text')]);
    $path = "/admin/translations?action=edit&type=post&id={$id}&locale=fr";
    $edit = static fn (string $title): string => $send('/admin/translations', $jar, ['title' => $title] + $form($site->request($path, $jar)['body'], 'title'));
    $restore = static function () use ($site, $path, $jar, $form, $send): string {
        return $send('/admin/translations', $jar, $form($site->request($path, $jar)['body'], 'revision_id'));
    };
    $outdated = static fn (): bool => str_contains($site->request($path, $jar)['body'], 'wurde nach dieser Übersetzung geändert');
    $edit('Un');
    $edit('Deux');
    $restore();
    T::same(['Un', false], [$one("SELECT title FROM cms_content_translations WHERE entity_type = 'post' AND entity_id = {$id} AND locale = 'fr'"), $outdated()], 'deutscher Text gleich: aktuell');
    $pdo->exec("UPDATE cms_posts SET title = 'Quelle geändert' WHERE id = {$id}");
    $edit('Trois');
    T::same(false, $outdated(), 'neu gespeichert: aktuell');
    $restore();
    T::same(true, $outdated(), 'Version von vor der Änderung: veraltet');
    $pdo->exec("UPDATE cms_content_translation_revisions SET snapshot_json = JSON_REMOVE(snapshot_json, '$.source_version') WHERE entity_id = {$id}");
    $restore();
    T::same(true, $outdated(), 'Version ohne Angabe: veraltet');
});

T::run('Englische SEO-Angaben überstehen geleerte Texte', static function () use ($site, $pdo, $one, $insert, $editor): void {
    $id = $insert('page', ['title' => 'Deutsch', 'title_en' => 'English', 'content_en' => $editor('Text')]);
    $sync = static fn (): string => $site->runPhp("\\CMS\\Services\\Content\\Translation\\TranslationMirror::getInstance()->sync('page', {$id});");
    $meta = static fn (): string => (string) $one("SELECT JSON_UNQUOTE(JSON_EXTRACT(meta_json, '$.meta_title')) FROM cms_content_translations WHERE entity_type = 'page' AND entity_id = {$id} AND locale = 'en'");
    $empty = static function (string $title) use ($pdo, $id, $editor, $sync): void {
        $pdo->prepare('UPDATE cms_pages SET title_en = ?, content_en = ? WHERE id = ?')->execute([$title, $title !== '' ? $editor('Text') : '', $id]);
        $sync();
    };
    $sync();
    $pdo->exec("UPDATE cms_content_translations SET meta_json = '{\"meta_title\":\"SEO title\"}' WHERE entity_type = 'page' AND entity_id = {$id} AND locale = 'en'");
    $empty('');
    T::same(0, (int) $one("SELECT COUNT(*) FROM cms_content_translations WHERE entity_type = 'page' AND entity_id = {$id} AND locale = 'en'"), 'geleerte Fassung ist weg');
    $empty('English again');
    T::same('SEO title', $meta(), 'neue Fassung hat die Angaben wieder');
    $pdo->exec("UPDATE cms_content_translations SET meta_json = NULL WHERE entity_type = 'page' AND entity_id = {$id} AND locale = 'en'");
    $empty('');
    $empty('Third');
    T::same('', $meta(), 'bewusst entfernte Angaben kommen nicht zurück');
});

T::run('Seiten: Weiterleitung nur, wenn die alte Adresse öffentlich war', static function () use ($one, $insert, $save): void {
    foreach (['draft' => 0, 'published' => 1] as $status => $expected) {
        $id = $insert('page', ['title' => 'Umzug', 'slug' => 'alt-' . $status, 'status' => $status]);
        $save('page', ['id' => $id, 'slug' => 'neu-' . $status]);
        T::same('neu-' . $status, (string) $one("SELECT slug FROM cms_pages WHERE id = {$id}"), "{$status}: Slug geändert");
        T::same($expected, (int) $one("SELECT COUNT(*) FROM cms_redirect_rules WHERE source_path = '/alt-{$status}'"), "{$status}: Weiterleitungen");
    }
});

T::run('Slug im Papierkorb: Die Meldung sagt, wo er steckt', static function () use ($has, $site, $pdo, $jar, $form, $send, $text, $insert, $editor, $save): void {
    $trashed = $insert('page', ['title' => 'Weg']);
    $live = $insert('page', ['title' => 'Da']);
    foreach ([$trashed => 'belegt', $live => 'offen'] as $id => $slug) {
        $send('/admin/translations', $jar, ['title' => 'Titre', 'slug' => $slug] + $form($site->request("/admin/translations?action=edit&type=page&id={$id}&locale=fr", $jar)['body'], 'title'));
    }
    $pdo->exec("UPDATE cms_pages SET status = 'trash', trashed_at = NOW(), trash_slug = slug, slug = '__trashed-{$trashed}' WHERE id = {$trashed}");
    $other = $insert('page', ['title' => 'Andere']);
    $translate = static fn (string $slug): string => $text($send('/admin/translations', $jar, ['title' => 'Autre', 'slug' => $slug] + $form($site->request("/admin/translations?action=edit&type=page&id={$other}&locale=fr", $jar)['body'], 'title')));
    $has('im Papierkorb', $translate('belegt'), 'Übersetzung: Hinweis auf den Papierkorb');
    $has('schon ein anderer Inhalt', $answer = $translate('offen'), 'Übersetzung: sonst wie bisher');
    T::check(!str_contains($answer, 'im Papierkorb. Lösche'), 'Übersetzung: ohne Hinweis bei sichtbaren Inhalten');
    $has('im Papierkorb. Lösche', $text($save('page', ['id' => $other, 'slug' => 'belegt'])), 'Editor: Hinweis auf den Papierkorb');
    $answer = $text($save('page', ['id' => $other, 'slug' => 'offen']));
    T::check(str_contains($answer, 'bereits vergeben') && !str_contains($answer, 'im Papierkorb. Lösche'), 'Editor: sonst wie bisher');
});

T::run('Revision wiederherstellen: Die Rückfrage nennt, was bleibt', static function () use ($has, $site, $jar, $text, $insert, $save): void {
    $id = $insert('post', ['title' => 'Rev']);
    $save('post', ['id' => $id, 'title' => 'Rev 2']);
    preg_match('/id="postRevisionRestoreConfirmText"[^>]*>([^<]+)/', $site->request("/admin/posts?action=edit&id={$id}", $jar)['body'], $confirm);
    $has('noindex', $confirm[1] ?? '', 'noindex steht in der Rückfrage');
});

T::run('Browser: Eigener Autosave hebt den geprüften Stand der eigenen Sprache an, nicht den der anderen', static function () use ($site, $insert): void {
    exec('node -e ' . escapeshellarg("require('playwright').chromium.executablePath()") . ' 2>&1', $ignored, $code);
    if ($code !== 0) {
        T::info('übersprungen: node mit playwright nicht gefunden (NODE_PATH)');

        return;
    }
    $id = $insert('post', ['title' => 'Deutsch', 'title_en' => 'English', 'status' => 'pending']);
    $output = (string) shell_exec('timeout 60 node ' . escapeshellarg(dirname(__DIR__) . '/freigabe-browser.cjs') . ' ' . escapeshellarg($site->base) . ' ' . escapeshellarg(LiveSite::ADMIN_USER) . ' ' . escapeshellarg(LiveSite::ADMIN_PASSWORD) . ' ' . $id . ' 2>&1');
    $result = json_decode((string) strstr($output, '{'), true);
    foreach (['de' => 1, 'en' => 0] as $locale => $foreign) {
        $expected = ['neu-de', 'neu-en', 'neu-gemeinsam'];
        $expected[$foreign] = $result[$locale]['loaded'][$foreign] ?? '?';
        T::same([$locale, $expected], [$result[$locale]['locale'] ?? null, $result[$locale]['now'] ?? mb_substr($output, 0, 600)], "Ansicht {$locale}");
    }
});

T::run('Wissensdatenbank: aktiv mit vergangenem Ablaufdatum wird abgelehnt', static function () use ($has, $site, $jar, $form, $send, $text, $one): void {
    $path = '/admin/knowledgebase?section=edit';
    $create = static fn (array $fields): string => $text($send($path, $jar, $fields + $form($site->request($path, $jar)['body'], 'keyword')));
    $has('Ablaufdatum', $create(['title' => 'Alt', 'keyword' => 'Alt', 'is_active' => '1', 'expires_date' => '2026-01-01']), 'Meldung');
    T::same(0, (int) $one("SELECT COUNT(*) FROM cms_kb_entries WHERE title = 'Alt' AND is_active = 1"), 'nicht aktiv gespeichert');
    $create(['title' => 'Alt', 'keyword' => 'Alt', 'is_active' => '0', 'expires_date' => '2026-01-01']);
    T::same(1, (int) $one("SELECT COUNT(*) FROM cms_kb_entries WHERE title = 'Alt' AND is_active = 0"), 'inaktiv geht es');
});

// Aufruf im Kern, angemeldet als erstes Konto; liefert den Rückgabewert.
$cms = static function (string $code) use ($site): mixed {
    $output = $site->runPhp("define('CMS_MODE', 'cron');\nrequire_once CORE_PATH . 'autoload.php';\nCMS\\Bootstrap::instance();\n"
        . "(new ReflectionProperty(CMS\\Auth::class, 'currentUser'))->setValue(CMS\\Auth::instance(), CMS\\Database::instance()->get_row('SELECT * FROM cms_users ORDER BY id LIMIT 1'));\n"
        . '$result = (static function (): mixed {' . $code . "})();\necho \"\\n@@\", json_encode(\$result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);");
    $position = strrpos($output, "\n@@");
    T::check($position !== false, 'Aufruf im Kern gelaufen', mb_substr($output, 0, 1500));

    return $position !== false ? json_decode(substr($output, $position + 3), true) : null;
};

T::run('Import: Ein gescheitertes Überschreiben meldet keinen Erfolg und lässt alles stehen', static function () use ($pdo, $row, $one, $cms, $insert, $failing, $category): void {
    foreach (['post', 'page'] as $type) {
        $id = $insert($type, ['title' => 'Ziel', 'slug' => 'import-ziel-' . $type]);
        $pdo->exec("INSERT INTO cms_seo_meta (content_type, content_id, og_title) VALUES ('{$type}', {$id}, 'Ziel-OG')");
        if ($type === 'post') {
            $pdo->exec("INSERT INTO cms_post_category_rel (post_id, category_id) VALUES ({$id}, {$category})");
        }
        $other = (int) $one("SELECT id FROM cms_post_categories WHERE slug = 'neu'");
        $import = "\$provider = CMS\\Services\\ContentTypes\\ContentTypeRegistry::getInstance()->exchangeProvider('{$type}');
            return \$provider->import(['id' => 9001, 'title' => 'Quelle', 'slug' => 'import-ziel-{$type}', 'content' => '', 'status' => 'draft', 'category_ids' => [{$other}], 'category_slugs' => [{$other} => 'neu'], 'seo' => ['og_title' => 'Quell-OG']],
                new CMS\\Services\\ContentTypes\\ImportContext('overwrite', 1))->status;";
        $state = static fn (): array => $row("SELECT c.title, s.og_title FROM cms_{$type}s c JOIN cms_seo_meta s ON s.content_type = '{$type}' AND s.content_id = c.id WHERE c.id = {$id}")
            + ['categories' => $pdo->query("SELECT category_id FROM cms_post_category_rel WHERE post_id = {$id}")->fetchAll(\PDO::FETCH_COLUMN)];
        $before = $state();
        T::same('failed', $failing("BEFORE UPDATE ON cms_{$type}s", static fn (): mixed => $cms($import)), "{$type}: gemeldet als gescheitert");
        T::same($before, $state(), "{$type}: Inhalt, Kategorien und SEO-Angaben unverändert");
        T::same('updated', $cms($import), "{$type}: ohne Fehler überschreibt er");
        T::same(['Quelle', 'Quell-OG'], [$state()['title'], $state()['og_title']], "{$type}: beides übernommen");
    }
});

T::run('SEO-CSV: Ein Deadlock verwirft den ganzen Import, gezählt wird nichts Verlorenes', static function () use ($pdo, $one, $cms, $insert): void {
    $ids = array_map(static fn (int $n): int => $insert('post', ['title' => 'CSV ' . $n, 'meta_title' => 'Alt']), [1, 2, 3]);
    $csv = "post_id;meta_title;og_title\n" . implode("\n", array_map(static fn (int $id): string => "{$id};Neu;OG", $ids));
    $import = 'return CMS\Services\SEO\PostSeoMetaCsvService::getInstance()->importFromCsv(' . var_export($csv, true) . ');';
    $pdo->exec("CREATE TRIGGER cms_test_fail BEFORE INSERT ON cms_seo_meta FOR EACH ROW BEGIN IF NEW.content_id = {$ids[1]} THEN SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Testfehler'; END IF; END");
    try {
        $result = $cms($import);
    } finally {
        $pdo->exec('DROP TRIGGER cms_test_fail');
    }
    T::same([false, 0], [$result['success'] ?? null, $result['summary']['updated'] ?? null], 'Ergebnis nennt keine gespeicherte Zeile');
    T::check(str_contains((string) ($result['error'] ?? ''), 'nichts geändert'), 'Meldung', (string) ($result['error'] ?? ''));
    T::same(3, (int) $one('SELECT COUNT(*) FROM cms_posts WHERE meta_title = \'Alt\' AND id IN (' . implode(',', $ids) . ')'), 'keine Zeile gespeichert');
    T::same(3, $cms($import)['summary']['updated'] ?? null, 'zweiter Versuch speichert alle');
});

T::run('Fehlerhafte Folgeaktion eines Plugins: gespeichert, aber mit Hinweis', static function () use ($one, $cms, $insert): void {
    foreach (['post' => 'Posts/PostsModule', 'page' => 'Pages/PagesModule'] as $type => $module) {
        $id = $insert($type, ['title' => 'Vorher']);
        [$folder, $class] = explode('/', $module);
        $result = $cms("require_once ABSPATH . 'admin/modules/" . strtolower($folder) . "/{$class}.php';
            CMS\\Hooks::addAction('cms_after_{$type}_save', static function (): void { throw new RuntimeException('Testfehler'); }, 1);
            return (new {$class}())->save(['id' => '{$id}', 'title' => 'Nachher', 'slug' => 'folge-{$type}', 'status' => 'draft', 'content' => '', 'expires_date' => '2099-02-03'], 1);");
        T::same(true, $result['success'] ?? null, "{$type}: gespeichert", (string) json_encode($result));
        T::check(str_contains((string) ($result['message'] ?? ''), 'Folgeaktion'), "{$type}: Meldung nennt die Folgeaktion", (string) ($result['message'] ?? ''));
        T::same('Nachher|2099-02-03 00:00:00', (string) $one("SELECT CONCAT(title, '|', expires_at) FROM cms_{$type}s WHERE id = {$id}"), "{$type}: übrige Folgeaktionen liefen");
    }
});

// Die simulierten Datenbankfehler oben stehen zu Recht im Protokoll.
$errors = preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|\[ERROR\]/', explode("\n", $site->logs())) ?: [];
T::same('', trim(implode("\n", preg_grep('/Testfehler/', $errors, PREG_GREP_INVERT) ?: [])), 'Protokolle ohne weitere Fehler');
