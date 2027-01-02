<?php
/** Datenbankteil von accessibility-check: eingebunden von run.php, nutzt dessen Helfer. */

declare(strict_types=1);

/** @var Closure $json @var Closure $block @var Closure $text @var Closure $head @var Closure $picture */
$site = LiveSite::start('accessibilitycheck');
$pdo = $site->pdo();
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
$pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('content_additional_locales', '[\"fr\"]', 1)");
foreach (['posts', 'pages', 'content_entries', 'kb_entries', 'reusable_blocks', 'downloads_items'] as $table) {
    $pdo->exec("DELETE FROM cms_{$table}");
}
$insert = static function (string $table, array $row) use ($pdo): int {
    // Zeitspalten ohne Vorgabe füllen, damit die Fälle nur nennen, worauf es ankommt.
    $statement = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND DATA_TYPE IN ('datetime', 'timestamp') AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL");
    $statement->execute(['cms_' . $table]);
    $row += array_fill_keys($statement->fetchAll(PDO::FETCH_COLUMN), '2026-01-02 10:00:00');
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$admin = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'admin'")->fetchColumn();
$number = 0;
$post = static function (string $content, array $more = []) use ($insert, $admin, &$number): int {
    $number++;

    return $insert('posts', $more + ['title' => 'Beitrag ' . $number, 'slug' => 'beitrag-' . $number, 'content' => $content, 'status' => 'published', 'author_id' => $admin, 'published_at' => '2026-01-02 10:00:00', 'created_at' => '2026-01-02 10:00:00']);
};
/** Führt Code mit `$s` (Dienst), `$all` (alle Inhalte) aus und liefert dessen Rückgabe. */
$run = static function (string $code) use ($site): mixed {
    $output = $site->runPhp('\\CMS\\Bootstrap::instance(); $s = \\CMS\\Services\\Accessibility\\AccessibilityReportService::getInstance(); $all = \\CMS\\Services\\Accessibility\\AccessibilityScope::all(); '
        . 'echo "@@" . json_encode((static function () use ($s, $all) { ' . $code . ' })());');
    $parts = explode('@@', $output, 2);
    if (!isset($parts[1]) || trim($parts[0]) !== '') {
        T::check(false, 'Aufruf ohne Meldung', mb_substr($output, 0, 1500));
    }

    return json_decode($parts[1] ?? 'null', true);
};
$one = static function (string $sql, array $params = []) use ($pdo): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
};
$row = static function (string $type, int $id, string $locale = 'de') use ($pdo): array {
    $statement = $pdo->prepare('SELECT * FROM cms_accessibility_checks WHERE source_type = ? AND source_id = ? AND locale = ?');
    $statement->execute([$type, $id, $locale]);

    return $statement->fetch() ?: [];
};
$update = static fn (string $table, int $id, string $content) => $pdo->prepare("UPDATE cms_{$table} SET content = ? WHERE id = ?")->execute([$content, $id]);
$sofa = $picture('/uploads/sofa.jpg');
$table = $block('table', ['withHeadings' => false, 'content' => [['a', 'b']]]);

T::run('T454-25, T454-29 Durchgang über alle Inhalte', static function () use ($run, $post, $insert, $row, $one, $pdo, $json, $head, $text, $sofa, $table, $admin, $picture): void {
    $ids = [
        'live' => $post($json([$sofa, $table]), ['content_en' => $json([$text('<a href="/a">here</a>')])]),
        'draft' => $post($json([$sofa]), ['status' => 'draft']),
        'scheduled' => $post($json([$sofa]), ['published_at' => '2099-01-01 00:00:00']),
        'clean' => $post($json([$text('Alles gut')])),
        'trash' => $post($json([$sofa]), ['status' => 'trash']),
    ];
    foreach ([['fr', 'draft'], ['it', 'published']] as [$locale, $status]) {
        $insert('content_translations', ['site_id' => 1, 'entity_type' => 'post', 'entity_id' => $ids['live'], 'locale' => $locale, 'title' => 'T', 'slug' => 't-' . $locale, 'content_json' => $json([$sofa]), 'status' => $status]);
    }
    $page = $insert('pages', ['title' => 'Seite', 'slug' => 'seite-a', 'content' => '<h2>A</h2><h4>B</h4>', 'status' => 'published', 'author_id' => $admin, 'custom_fields_json' => (string) json_encode(['v' => 1, 'fields' => ['hinweis' => '<p><a href="/x">hier</a></p>', 'farbe' => 'rot']])]);
    $blockId = $insert('reusable_blocks', ['title' => 'Vorlage', 'content' => $json([$head('Tief', 5), $sofa]), 'status' => 'active']);
    $kb = $insert('kb_entries', ['keyword' => 'begriff', 'title' => 'Begriff', 'slug' => 'begriff', 'content' => '<p>x</p>', 'content_notes' => '<table><tr><td>a</td></tr></table>', 'is_active' => 1]);

    $result = $run('return $s->runManually();');
    T::same([true, false, true, 'done', 100, 0], [$result['success'], $result['busy'], $result['done'], $result['job']['status'], $result['job']['percent'], $result['job']['failed']], 'Durchgang fertig');
    T::same($result['job']['total'], $result['job']['processed'], 'alle Inhalte gezählt');
    T::same(['published', 2, 0], [$row('post', $ids['live'])['source_status'], (int) $row('post', $ids['live'])['error_count'], (int) $row('post', $ids['live'])['hint_count']], 'deutsche Fassung');
    T::same([0, 1], [(int) $row('post', $ids['live'], 'en')['error_count'], (int) $row('post', $ids['live'], 'en')['hint_count']], 'englische Fassung für sich');
    T::same([[], [], [], [], []], [$row('post', $ids['live'], 'fr'), $row('post', $ids['live'], 'it'), $row('post', $ids['draft']), $row('post', $ids['scheduled']), $row('post', $ids['trash'])], 'Entwurf einer Sprache, abgeschaltete Sprache, Entwurf, Termin in der Zukunft und Papierkorb zählen nicht');
    T::same([1, 1], [(int) $row('page', $page)['error_count'], (int) $row('page', $page)['hint_count']], 'Seite mit Ebenensprung und eigenem Feld');
    T::same('custom_fields', $one("SELECT field FROM cms_accessibility_findings WHERE check_id = ? AND rule_key = 'link-generic'", [$row('page', $page)['id']]), 'Fund nennt das Feld');
    T::same([1, 0], [(int) $row('reusable_block', $blockId)['error_count'], (int) $row('reusable_block', $blockId)['hint_count']], 'Vorlage: Ebene darüber unbekannt, Bild gemeldet');
    T::same(1, (int) $row('kb_entry', $kb)['error_count'], 'Glossareintrag mit allen Textfeldern');

    $summary = $run('return $s->summary($all);');
    T::same([6, 5, 5, 2, 0, 0], [$summary['contents'], $summary['affected'], $summary['errors'], $summary['hints'], $summary['ignored'], $summary['failed']], 'Übersicht zählt nur Veröffentlichtes');
    T::same(['image-alt-missing' => 2, 'link-generic' => 2, 'heading-skip' => 1, 'table-no-header' => 2], $summary['rules'], 'offene Funde je Regel');

    // Nach dem Speichern werden auch Entwürfe geprüft, damit der Editor Funde ausblenden kann; im Bericht erscheinen sie nicht.
    $run('return $s->checkSource("post", ' . $ids['live'] . ');');
    T::same('draft', $row('post', $ids['live'], 'fr')['source_status'] ?? '', 'Entwurfsfassung gespeichert');
    T::same([6, 5], array_values(array_intersect_key($run('return $s->summary($all);'), ['contents' => 1, 'errors' => 1])), 'Übersicht unverändert');
    T::same(['de', 'en', 'fr'], array_keys($run('return $s->checksOf("post", ' . $ids['live'] . ');')), 'alle Fassungen eines Inhalts abrufbar');

    // Wird der Beitrag zurückgezogen, folgt der Status auch ohne neue Prüfung.
    $pdo->exec("UPDATE cms_posts SET status = 'draft' WHERE id = {$ids['live']}");
    $run('return $s->runManually();');
    T::same(['draft', 'draft', 'draft'], [$row('post', $ids['live'])['source_status'], $row('post', $ids['live'], 'en')['source_status'], $row('post', $ids['live'], 'fr')['source_status']], 'Status je Sprachfassung nachgeführt');
    $pdo->exec("UPDATE cms_posts SET status = 'trash' WHERE id = {$ids['live']}");
    $run('return $s->runManually();');
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_accessibility_checks WHERE source_type = ? AND source_id = ?', ['post', $ids['live']]), 'Inhalte im Papierkorb verschwinden aus dem Bericht');
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_accessibility_findings f LEFT JOIN cms_accessibility_checks c ON c.id = f.check_id WHERE c.id IS NULL'), 'keine Funde ohne Inhalt');
});

T::run('Gleicher Fund in mehreren eigenen Feldern', static function () use ($run, $insert, $row, $admin, $pdo): void {
    $felder = array_fill_keys(['eins', 'zwei', 'drei'], '<p><a href="/x">hier</a></p>');
    $seite = $insert('pages', ['title' => 'Felder', 'slug' => 'seite-felder', 'content' => '<p>Text</p>', 'status' => 'published', 'author_id' => $admin, 'custom_fields_json' => (string) json_encode(['v' => 1, 'fields' => $felder])]);
    $run('return $s->runManually();');
    $vorschau = $run('return $s->preview("page", ' . $seite . ', "de", ["custom_fields" => ' . var_export(array_values($felder), true) . ']);');
    T::same([3, 3, 3], [(int) $row('page', $seite)['hint_count'], $vorschau['hints'], count(array_unique(array_column($vorschau['findings'], 'id')))], 'Bericht und Editor zählen gleich, jeder Fund einzeln ausblendbar');
    $pdo->exec("DELETE FROM cms_pages WHERE id = {$seite}");
    $run('return $s->runManually();');
});

T::run('T454-26 Ausblenden', static function () use ($run, $post, $row, $one, $pdo, $update, $json, $text, $sofa, $table, $picture, $admin): void {
    $id = $post($json([$sofa, $table]));
    $run('return $s->checkSource("post", ' . $id . ');');
    $checkId = (int) $row('post', $id)['id'];
    $finding = (int) $one("SELECT id FROM cms_accessibility_findings WHERE check_id = ? AND rule_key = 'image-alt-missing'", [$checkId]);
    T::same([false, false, true], $run("return [\$s->ignore({$finding}, 'egal', {$admin}, \$all), \$s->ignore(999999, 'solved', {$admin}, \$all), \$s->ignore({$finding}, 'decorative', {$admin}, \$all)];"), 'nur mit bekanntem Grund und vorhandenem Fund');
    T::same([1, 'decorative', $admin], [(int) $row('post', $id)['error_count'], $one('SELECT ignore_reason FROM cms_accessibility_findings WHERE id = ?', [$finding]), (int) $one('SELECT ignored_by FROM cms_accessibility_findings WHERE id = ?', [$finding])], 'Zähler sinkt, Grund und Konto stehen dabei');

    $update('posts', $id, $json([$text('Neuer Anfang'), $table, $text('Mitte'), $sofa]));
    $run('return $s->checkSource("post", ' . $id . ');');
    T::same([$checkId, 1], [(int) $row('post', $id)['id'], (int) $row('post', $id)['error_count']], 'Block verschoben: bleibt ausgeblendet');
    T::same([$finding, 3], [(int) $one('SELECT id FROM cms_accessibility_findings WHERE check_id = ? AND ignored_at IS NOT NULL', [$checkId]), (int) $one('SELECT block_index FROM cms_accessibility_findings WHERE id = ?', [$finding])], 'mit neuer Blocknummer');

    $preview = static fn (array $blocks): array => $run('return $s->preview("post", ' . $id . ', "de", ["content" => ' . var_export($json($blocks), true) . ']);');
    $moved = $preview([$sofa, $text('ungespeichert'), $picture('/uploads/neu.jpg')]);
    T::same([1, 0, 1, [true, false], [$finding, null], ['decorative', '']], [$moved['errors'], $moved['hints'], $moved['ignored'], array_column($moved['findings'], 'ignored'), array_column($moved['findings'], 'id'), array_column($moved['findings'], 'ignore_reason')], 'T454-27 der Editor prüft sein Formular und kennt Ausgeblendetes');
    T::same(1, (int) $row('post', $id)['error_count'], 'T454-27 der Bericht bleibt beim veröffentlichten Stand');
    T::same([0, 0, null], [count($run('return $s->preview("post", 0, "de", ["content" => ""]);')['findings']), $run('return $s->preview("post", 0, "de", ["content" => ""]);')['ignored'], $run('return $s->preview("post", 0, "de", ["content" => "<h4>x</h4>"]);')['findings'][0]['id']], 'auch ohne gespeicherten Inhalt');

    $update('posts', $id, $json([$table, $picture('/uploads/anderes.jpg')]));
    $run('return $s->checkSource("post", ' . $id . ');');
    T::same([2, 0], [(int) $row('post', $id)['error_count'], (int) $one('SELECT COUNT(*) FROM cms_accessibility_findings WHERE check_id = ? AND ignored_at IS NOT NULL', [$checkId])], 'anderes Bild: der Hinweis erscheint wieder');

    $finding = (int) $one("SELECT id FROM cms_accessibility_findings WHERE check_id = ? AND rule_key = 'image-alt-missing'", [$checkId]);
    $run("return \$s->ignore({$finding}, 'solved', 0, \$all);");
    T::same([1, 2, true], $run("return [count(\$s->findings({$checkId})), count(\$s->findings({$checkId}, true)), \$s->restore({$finding}, \$all)];"), 'Liste mit und ohne Ausgeblendetes, wieder anzeigen');
    T::same(2, (int) $row('post', $id)['error_count'], 'zählt wieder');
    $pdo->exec("DELETE FROM cms_posts WHERE id = {$id}");
});

T::run('Rechte: nur Inhalte, die das Konto bearbeiten darf', static function () use ($site, $run, $post, $insert, $row, $one, $pdo, $json, $sofa, $admin): void {
    $author = $site->createUser('a11yautor', 'Autor-Live-2026!x', 'author');
    $pdo->exec("INSERT INTO cms_content_types (id, slug, label, settings_json, route_prefix, is_active) VALUES (901, 'projekte', 'Projekte', '{}', 'projekte', 1), (902, 'alt', 'Alt', '{}', 'alt', 0)");
    $own = $post($json([$sofa]), ['author_id' => $author]);
    $foreign = $post($json([$sofa]));
    $entry = $insert('content_entries', ['content_type_id' => 901, 'title' => 'Eintrag', 'slug' => 'eintrag', 'content' => $json([$sofa]), 'status' => 'published', 'author_id' => $author]);
    $hidden = $insert('content_entries', ['content_type_id' => 902, 'title' => 'Alt', 'slug' => 'alt-1', 'content' => $json([$sofa]), 'status' => 'published', 'author_id' => $author]);
    $run('foreach ([["post", ' . $own . '], ["post", ' . $foreign . '], ["content_entry", ' . $entry . '], ["content_entry", ' . $hidden . ']] as [$type, $id]) { $s->checkSource($type, $id); }');
    T::same(['published', 'hidden'], [$row('content_entry', $entry)['source_status'] ?? '', $row('content_entry', $hidden)['source_status'] ?? ''], 'Einträge abgeschalteter Inhaltstypen sind nicht öffentlich');
    $list = static fn (array $capabilities): array => array_map(static fn (array $entry): string => $entry['type'] . $entry['id'], $run('return $s->contents(\\CMS\\Services\\Accessibility\\AccessibilityScope::forUser(static fn (string $c): bool => in_array($c, ' . var_export($capabilities, true) . ', true), ' . $author . '), ["state" => "all"])["rows"];'));
    T::same([], $list([]), 'ohne Recht nichts');
    T::same(['post' . $own], $list(['edit_own_posts']), 'eigene Beiträge');
    T::same([true, true], [in_array('post' . $foreign, $list(['edit_all_posts']), true), !in_array('content_entry' . $entry, $list(['edit_all_posts']), true)], 'alle Beiträge, aber keine Einträge');
    T::same(['content_entry' . $entry], $list(['edit_content_projekte']), 'eigene Einträge');
    T::same(['content_entry' . $entry], $list(['manage_content_projekte']), 'Einträge verwalten');
    T::same('page', substr($list(['manage_pages'])[0] ?? '', 0, 4), 'Seiten');
    $finding = (int) $one('SELECT id FROM cms_accessibility_findings WHERE check_id = ?', [$row('post', $foreign)['id']]);
    T::same(false, $run("return \$s->ignore({$finding}, 'solved', {$author}, \\CMS\\Services\\Accessibility\\AccessibilityScope::forUser(static fn (string \$c): bool => \$c === 'edit_own_posts', {$author}));"), 'fremder Fund lässt sich nicht ausblenden');
    $filter = static fn (array $filter): array => $run('$r = $s->contents($all, ' . var_export($filter, true) . '); return [$r["total"], array_column($r["rows"], "id")];');
    T::same([1, [$entry]], $filter(['type' => 'content_entry']), 'Filter Art');
    T::same([1, [$foreign]], $filter(['search' => (string) $one('SELECT title FROM cms_posts WHERE id = ?', [$foreign])]), 'Filter Suche');
    T::same([0, []], $filter(['search' => '%']), 'Platzhalter suchen sich selbst');
    T::same(1, $filter(['rule' => 'table-no-header', 'type' => 'kb_entry'])[0], 'Filter Regel');
    T::same(1, $filter(['severity' => 'hint'])[0], 'Filter Gewicht');
    T::same(0, $filter(['state' => 'ignored'])[0], 'nur mit Ausgeblendetem');
    T::same([], array_diff(['check_id', 'type', 'type_label', 'id', 'locale', 'title', 'edit_url', 'errors', 'hints', 'ignored', 'unchecked_blocks', 'failed', 'checked_at'], array_keys($run('return $s->contents($all)["rows"][0];'))), 'Felder einer Zeile');
});

T::run('T454-29 Etappen, Wiederaufnahme, zwei Läufe zugleich', static function () use ($run, $post, $row, $one, $pdo, $json, $sofa, $site, $text): void {
    $pdo->exec('DELETE FROM cms_accessibility_checks');
    $pdo->exec("DELETE FROM cms_batch_jobs");
    for ($i = 0; $i < 130; $i++) {
        $post($json([$text('Text'), $sofa]));
    }
    $first = $run('return $s->runManually(null, 0.1);');
    $checked = (int) $one('SELECT COUNT(*) FROM cms_accessibility_checks');
    T::same([true, false, 'running'], [$first['success'], $first['done'], $first['job']['status']], 'Zeit um: Teillauf endet sauber (' . $checked . ' geprüft)');
    T::check($checked > 0 && $checked < 130 && $first['job']['processed'] <= $checked + 20, 'ein Teil ist fertig');
    $again = $run('$jobs = []; do { $r = $s->runManually(null, 0.3); $jobs[] = $r["job"]["id"]; } while (!$r["done"] && count($jobs) < 100); return [$r["done"], array_unique($jobs), $r["job"]["processed"] === $r["job"]["total"]];');
    T::same([true, [$first['job']['id']], true], $again, 'weitere Läufe setzen denselben Auftrag fort');
    T::same(1, (int) $one("SELECT COUNT(*) FROM cms_batch_jobs WHERE job_type = 'accessibility_check'"), 'ein Auftrag');

    $pdo->exec('DELETE FROM cms_batch_jobs');
    $lock = (string) $run('return substr("365cms_a11y_" . hash("sha256", DB_NAME . "cms_"), 0, 60);');
    T::same(1, (int) $one('SELECT GET_LOCK(?, 0)', [$lock]), 'ein anderer Lauf ist unterwegs');
    T::same([false, true, false, null], array_values($run('return $s->runManually();')), 'der zweite meldet das und beginnt nichts');
    $one('SELECT RELEASE_LOCK(?)', [$lock]);
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_batch_jobs'), 'kein zweiter Auftrag');

    $before = (string) $one('SELECT MIN(checked_at) FROM cms_accessibility_checks');
    $pdo->exec("UPDATE cms_accessibility_checks SET checked_at = '" . date('Y-m-d H:i:s', time() - 3600) . "', seen_at = '2020-01-01 00:00:00'");
    $run('return $s->runManually();');
    T::same([0, 0], [(int) $one('SELECT COUNT(*) FROM cms_accessibility_checks WHERE checked_at > ?', [date('Y-m-d H:i:s', time() - 1800)]), (int) $one("SELECT COUNT(*) FROM cms_accessibility_checks WHERE seen_at < '2021-01-01'")], 'Unverändertes wird innerhalb eines Tages nur gesehen, nicht neu geprüft');
    $pdo->exec("UPDATE cms_accessibility_checks SET checked_at = '" . date('Y-m-d H:i:s', time() - 90000) . "'");
    $run('return $s->runManually();');
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_accessibility_checks WHERE checked_at < ?', [date('Y-m-d H:i:s', time() - 1800)]), 'nach einem Tag schon');
    unset($before);
});

T::run('Cron, Schalter und Hooks', static function () use ($run, $post, $row, $one, $pdo, $json, $sofa, $insert): void {
    $pdo->exec('DELETE FROM cms_batch_jobs');
    $pdo->exec('DELETE FROM cms_accessibility_checks');
    $cron = '\\CMS\\Hooks::doAction("cms_cron_hourly"); return true;';
    $pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('accessibility_check_enabled', '0', 1)");
    $run($cron);
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_accessibility_checks'), 'ausgeschaltet prüft der Cron nicht');
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'accessibility_check_enabled'");
    $run($cron);
    T::check((int) $one('SELECT COUNT(*) FROM cms_accessibility_checks') > 100, 'ohne Eintrag eingeschaltet');
    $jobs = (int) $one("SELECT COUNT(*) FROM cms_batch_jobs WHERE job_type = 'accessibility_check'");
    $run($cron);
    T::same([1, 1], [$jobs, (int) $one("SELECT COUNT(*) FROM cms_batch_jobs WHERE job_type = 'accessibility_check'")], 'ein Durchgang am Tag');
    $pdo->exec("UPDATE cms_batch_jobs SET finished_at = '" . date('Y-m-d H:i:s', time() - 84000) . "'");
    $run($cron);
    T::same(2, (int) $one("SELECT COUNT(*) FROM cms_batch_jobs WHERE job_type = 'accessibility_check'"), 'am nächsten Tag der nächste');

    $id = $post($json([$sofa]));
    $saved = $run('$seen = []; \\CMS\\Hooks::addAction("cms_accessibility_checked", static function (...$a) use (&$seen): void { $seen[] = $a; throw new RuntimeException("x"); }); '
        . '\\CMS\\Hooks::doAction("cms_after_post_save", ' . $id . '); \\CMS\\Hooks::doAction("cms_after_post_save", ' . $id . '); \\CMS\\Services\\FeatureHooks\\AccessibilityHooks::flush(); return $seen;');
    T::same([1, 'post', $id, 'de', 'published', 1, 0, 0, false, 'image-alt-missing'], [count($saved), $saved[0][0], $saved[0][1], $saved[0][2], $saved[0][3]['status'], $saved[0][3]['errors'], $saved[0][3]['hints'], $saved[0][3]['unchecked'], $saved[0][3]['truncated'], $saved[0][3]['findings'][0]['rule']], 'cms_accessibility_checked nach dem Speichern, einmal je Anfrage; ein werfender Listener stört nicht');
    T::same('Bild ohne Alternativtext', $saved[0][3]['findings'][0]['label'] ?? '', 'mit Text der Regel');
    $run('\\CMS\\Hooks::doAction("post_deleted", ' . $id . '); return true;');
    T::same([], $row('post', $id), 'Löschen räumt auf');
});

T::run('Abgebrochener Inhalt wird übersprungen', static function () use ($run, $post, $row, $pdo, $json, $sofa): void {
    $id = $post($json([$sofa]));
    $run('return $s->checkSource("post", ' . $id . ');');
    // So steht die Zeile da, wenn der Prozess mitten in der Prüfung stirbt.
    $pdo->exec("UPDATE cms_accessibility_checks SET rules_version = 0 WHERE source_type = 'post' AND source_id = {$id}");
    T::same(['checked' => 0, 'unchanged' => 0, 'failed' => 1], $run('return $s->checkSource("post", ' . $id . ');'), 'der nächste Lauf fasst ihn nicht an');
    T::same(1, $run('return $s->summary($all)["failed"];'), 'die Übersicht nennt ihn');
    T::same([$id], $run('return array_column($s->contents($all, ["state" => "unchecked"])["rows"], "id");'), 'und die Liste zeigt ihn');
    $pdo->exec("UPDATE cms_posts SET content = '" . $json([]) . "' WHERE id = {$id}");
    T::same(1, $run('return $s->checkSource("post", ' . $id . ');')['checked'], 'nach einer Änderung wieder');
    T::same(1, $run('return $s->checkSource("post", ' . $id . ', true);')['checked'], 'oder ausdrücklich');
});

T::run('SEO-Auswertung zählt mit demselben Kern', static function () use ($run, $json, $sofa, $picture): void {
    $content = $json([$sofa, $picture('/uploads/b.jpg', 'Ein Sofa')]);
    T::same([1, '1 Bilder ohne Alt-Text'], $run('$a = \\CMS\\Services\\SeoAnalysisService::getInstance()->analyze(["title" => "T", "content" => ' . var_export($content, true) . ']); $m = array_values(array_filter($a["rules"], static fn (array $r): bool => $r["key"] === "image_alt"))[0]; return [$a["stats"]["missing_alt_texts"], $m["message"]];'), 'Bilder in Blöcken zählen mit');
});

T::run('Vor dem Datenbank-Update', static function () use ($site, $run, $post, $pdo, $json, $sofa): void {
    $pdo->exec('DROP TABLE cms_accessibility_findings, cms_accessibility_checks');
    $site->runPhp('\\CMS\\Bootstrap::instance(); \\CMS\\CacheManager::instance()->clearAll();');
    $id = $post($json([$sofa]));
    $result = $run('\\CMS\\Hooks::doAction("cms_after_post_save", ' . $id . '); \\CMS\\Services\\FeatureHooks\\AccessibilityHooks::flush(); $s->runScheduled(); $s->removeSource("post", ' . $id . '); '
        . 'return [$s->available(), $s->runManually()["success"], $s->summary($all)["contents"], $s->contents($all)["total"], $s->findings(1), $s->checksOf("post", 1), $s->ignore(1, "solved", 1, $all), $s->preview("post", ' . $id . ', "de", ["content" => ' . var_export($json([$sofa]), true) . '])["errors"]];');
    T::same([false, false, 0, 0, [], [], false, 1], $result, 'ohne Tabellen bleibt alles ruhig, nur die Prüfung im Editor geht');
    T::same(200, $site->request('/')['status'], 'die Website antwortet');
});
