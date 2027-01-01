<?php
/**
 * Schema v32 (Release 4.5.1): Tabellen für Notizen, Freigabestufen und Release-Pakete, ihre Rechte, Auskunft und Löschung.
 * Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER: Neuinstallation und Update eines v31-Stands ergeben dieselbe Struktur, ein zweiter Lauf ändert
 * nichts, fehlende Spalten werden gemeldet und ergänzt; dazu Papierkorb, Sprachfassungen, Inhaltstypen, Konten, Rollen, Aufbewahrung und
 * Bildpfade gegen echte Zeilen.
 *
 * Aufruf: php TESTS/schema-v32/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

$repo = dirname(__DIR__, 2);
define('ABSPATH', $repo . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\SchemaManager;
use CMS\Services\Content\Approval\ApprovalSettings;
use CMS\Services\Content\CollaborationData;
use CMS\Services\SiteTimeZone;

T::$verbose = in_array('-v', $argv ?? [], true);
$queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
const V32_TABLES = ['content_notes', 'content_note_mentions', 'content_approval_stages', 'content_approval_runs', 'content_approvals', 'content_releases', 'content_release_items'];
const V32_RIGHTS = ['content.review', 'content.releases', 'content.approve_emergency'];

T::run('Definitionen', static function () use ($queries): void {
    T::check(version_compare(substr(SchemaManager::SCHEMA_VERSION, 1), '32', '>='), 'Marke ist mindestens v32');
    T::same(SchemaManager::SCHEMA_VERSION, \CMS\MigrationManager::SCHEMA_VERSION, 'MigrationManager nennt dieselbe Marke');
    T::same(V32_TABLES, SchemaManager::FEATURE_TABLES_V32, 'sieben neue Tabellen');
    T::same(V32_TABLES, array_slice(array_keys($queries), 134, 7), 'Definitionen stehen hinter den 134 Tabellen bis v31');
    foreach (V32_TABLES as $table) {
        $sql = $queries[$table];
        preg_match_all('/^\s+([a-z_]+) [A-Z]/m', $sql, $names);
        T::same(SchemaManager::REQUIRED_COLUMNS[$table], $names[1], "{$table}: Integritätsprüfung kennt alle Spalten");
        T::check(str_contains($sql, 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4') && !preg_match('/FOREIGN\s+KEY|\bJSON\b(?!_)|ENUM/i', $sql), "{$table}: InnoDB, utf8mb4, ohne Fremdschlüssel, JSON- und ENUM-Spalten");
        preg_match_all('/^\s+KEY ([a-z_]+) \(([^)]+)\)/m', $sql, $keys);
        T::same(array_combine($keys[1], array_map(static fn (string $list): array => explode(', ', $list), $keys[2])), SchemaManager::REQUIRED_INDEXES[$table] ?? [], "{$table}: Integritätsprüfung kennt alle gewöhnlichen Indizes");
        preg_match_all('/^\s+([a-z_]+) (?:DATETIME|TIMESTAMP)\b/m', $sql, $times);
        $local = SiteTimeZone::LOCAL_COLUMNS[$table] ?? [];
        sort($times[1]);
        T::same($times[1], $local, "{$table}: alle Zeitspalten in SiteTimeZone::LOCAL_COLUMNS");
    }
});

T::run('Eindeutige Schlüssel, Vorgaben und Löschregel ohne Datenbank', static function (): void {
    $key = CollaborationData::openKey('post', 5, 'fr');
    T::check(preg_match('/^[0-9a-f]{64}$/', $key) === 1, 'openKey(): 64 Hex-Zeichen');
    $keys = [$key, CollaborationData::openKey('post', 5), CollaborationData::openKey('page', 5, 'fr'), CollaborationData::openKey('post', 51, 'fr'), CollaborationData::openKey('post', 5, 'fr', 2)];
    T::same(5, count(array_unique($keys)), 'Typ, Nummer, Sprache und Site unterscheiden');
    T::same($key, CollaborationData::openKey('post', 5, 'fr'), 'gleich bei jedem Aufruf');
    T::same([3, 3], [ApprovalSettings::DEFAULT_OVERDUE_DAYS, ApprovalSettings::overdueDays()], 'ohne gespeicherten Wert drei Tage');
    $rule = CollaborationData::undoRule();
    T::same([30, true], [$rule->days(), $rule->key === 'content.release_undo'], 'Löschregel content.release_undo mit 30 Tagen');
});

T::run('Dokumentation', static function () use ($repo, $queries): void {
    $doc = (string) file_get_contents($repo . '/DOC/core/DATABASE-SCHEMA.md');
    T::check(str_contains($doc, 'The base schema (' . count($queries) . ' tables)'), 'DATABASE-SCHEMA.md nennt die Tabellenzahl');
    T::check(str_contains($doc, '#### Schema v32 (4.5.1)'), 'Schema-Verlauf nennt v32');
    foreach (V32_TABLES as $table) {
        preg_match('/^\| `' . $table . '` \|(.*)\|$/m', $doc, $row);
        $cells = array_map('trim', explode('|', $row[1] ?? ''));
        T::same([implode(', ', SchemaManager::REQUIRED_COLUMNS[$table]), 'v32'], [$cells[0] ?? null, $cells[2] ?? null], "Tabellenzeile {$table}");
    }
    $rbac = (string) file_get_contents($repo . '/DOC/admin/users-groups/RBAC.md');
    T::same([], array_values(array_filter(V32_RIGHTS, static fn (string $right): bool => !str_contains($rbac, '`' . $right . '`'))), 'RBAC.md nennt die drei Rechte');
    T::check(str_contains((string) file_get_contents($repo . '/DOC/admin/legal/DATA-RETENTION.md'), '`' . CollaborationData::UNDO_RULE_KEY . '`'), 'DATA-RETENTION.md nennt die Löschregel');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('schemav32');
$pdo = $site->pdo();
$all = static fn (string $sql): array => $pdo->query($sql)->fetchAll(\PDO::FETCH_NUM);
$one = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();
$run = static function (string $code) use ($site): mixed {
    $output = $site->runPhp("require_once dirname(__DIR__) . '/includes/functions.php';\n" . $code);
    $data = json_decode($output, true);
    T::check($data !== null, 'Aufruf in der Installation', mb_substr($output, 0, 800));

    return $data;
};
/** Struktur der ganzen Datenbank, damit auch ungewollte Änderungen an anderen Tabellen auffallen. */
$structure = static function () use ($pdo, $site): array {
    $columns = $pdo->prepare('SELECT CONCAT(TABLE_NAME, ".", COLUMN_NAME) AS name, ORDINAL_POSITION AS pos, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, EXTRA, COLUMN_COMMENT
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION');
    $columns->execute([$site->dbName]);
    $indexes = $pdo->prepare('SELECT TABLE_NAME AS t, INDEX_NAME AS i, NON_UNIQUE AS n, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE ORDER BY 1, 2');
    $indexes->execute([$site->dbName]);
    $tables = $pdo->prepare('SELECT TABLE_NAME AS t, ENGINE AS e, TABLE_COLLATION AS c, TABLE_COMMENT AS k FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY 1');
    $tables->execute([$site->dbName]);

    return [array_column($columns->fetchAll(), null, 'name'), $indexes->fetchAll(), $tables->fetchAll()];
};
$clearCache = static function () use ($site): void {
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
};
$marker = static fn (string $version): int|false => $pdo->exec("UPDATE cms_settings SET option_value = '{$version}' WHERE option_name = 'db_schema_version'");
$stored = static fn (): mixed => $one("SELECT option_value FROM cms_settings WHERE option_name = 'db_schema_version'");

T::run('Neuinstallation und Update von v31', static function () use ($site, $pdo, $all, $structure, $clearCache, $marker, $stored, $run): void {
    $site->request('/');
    $fresh = $structure();
    T::same(SchemaManager::SCHEMA_VERSION, $stored(), 'Neuinstallation: aktuelle Marke');
    T::same([], array_values(array_filter(V32_TABLES, static fn (string $table): bool => !isset($fresh[0]["cms_{$table}.id"]))), 'Neuinstallation: alle Tabellen vorhanden');
    T::same([], $all('SELECT id FROM cms_content_approval_stages'), 'keine Freigabestufen ab Werk');

    foreach (V32_TABLES as $table) {
        $pdo->exec("DROP TABLE cms_{$table}");
    }
    $marker('v31');
    $clearCache();
    T::same(200, $site->request('/')['status'], 'erster Aufruf nach dem Update lädt');
    T::same($fresh, $structure(), 'Struktur nach dem Update wie bei der Neuinstallation, auch Reihenfolge und Schlüssel');
    T::same(SchemaManager::SCHEMA_VERSION, $stored(), 'Marke gehoben');

    $again = '$db = CMS\Database::instance(); $runs = [CMS\Services\Schema\SchemaV32::migrate($db, false), CMS\Services\Schema\SchemaV32::migrate($db, true)];
        $runner = new CMS\DatabaseUpdateRunner($db); $missing = $runner->missingSchemaElements(); $result = $runner->run(); $status = $runner->getStatus();
        echo json_encode([$runs, $missing, $result["success"], $status["schema_update_required"], $status["schema_missing"]]);';
    T::same([[[], []], [], true, false, []], $run($again), 'zweiter Lauf ändert nichts');
    T::same($fresh, $structure(), 'Struktur unverändert');

    // Datenbank-Update steht noch aus: Schon das Verbinden legt fehlende Tabellen an, deshalb fehlen sie hier erst danach.
    $clearCache();
    $before = $run('$db = CMS\Database::instance(); foreach (CMS\SchemaManager::FEATURE_TABLES_V32 as $table) { $db->getPdo()->exec("DROP TABLE cms_{$table}"); }
        $out = [CMS\Services\Content\CollaborationData::deleteContent($db, "post", 1), CMS\Services\Content\CollaborationData::deleteOrphans($db),
        CMS\Services\Content\CollaborationData::countUndoDue($db), CMS\Services\Content\CollaborationData::pruneUndo($db), CMS\Services\UserDataEraser::eraseRemovedAccounts($db->getPdo(), $db->getPrefix()),
        array_intersect_key(CMS\Services\UserDataExporter::collect($db->getPdo(), $db->getPrefix(), 1), ["content_notes" => 1, "content_mentions" => 1, "content_approvals" => 1, "content_releases" => 1])];
        $out[] = (new CMS\DatabaseUpdateRunner($db))->missingSchemaElements(); echo json_encode($out);');
    T::same([[], 0, 0, 0, [], []], array_slice($before, 0, 6), 'ohne Tabellen: Löschen, Tageslauf und Auskunft laufen weiter');
    T::same(V32_TABLES, array_values(array_unique(array_filter(array_map(static fn (string $element): string => explode('.', explode(':', $element)[1] ?? '')[0], $before[6])))), 'Integritätsprüfung meldet genau die fehlenden Tabellen');

    T::same(true, $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->run()["success"]);'), 'Datenbank-Update legt sie an');
    T::same($fresh, $structure(), 'wieder dieselbe Struktur');

    // Unvollständige Tabelle: eine Spalte am Anfang, in der Mitte und am Ende fehlen.
    $pdo->exec('ALTER TABLE cms_content_release_items DROP COLUMN after_version');
    $pdo->exec('ALTER TABLE cms_content_notes DROP COLUMN block_id, DROP COLUMN updated_at');
    $pdo->exec('ALTER TABLE cms_content_notes DROP INDEX idx_content_note_due');
    $missing = $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->missingSchemaElements());');
    T::same([], array_values(array_diff(['column:content_notes.block_id', 'column:content_notes.updated_at', 'column:content_release_items.after_version'], $missing)), 'fehlende Spalten werden gemeldet', implode(', ', $missing));
    T::same(4, count($missing), 'dazu der fehlende Index, sonst nichts', implode(', ', $missing));
    T::same(true, $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->run()["success"]);'), 'Datenbank-Update ohne Fehler');
    T::same($fresh, $structure(), 'danach vollständig, Spalten an ihrer Stelle');

    // Spaltennamen mit Ziffern, hier an einer Tabelle von v33
    $pdo->exec('ALTER TABLE cms_upload_files DROP COLUMN sha256');
    T::same([['upload_files.sha256' => 'done'], [], []], $run('$db = CMS\Database::instance(); $add = static fn (): array => CMS\Services\Schema\SchemaV32::addMissingColumns($db, ["upload_files"], true); echo json_encode([$add(), $add(), (new CMS\DatabaseUpdateRunner($db))->missingSchemaElements()]);'), 'auch eine Spalte mit Ziffern im Namen wird ergänzt');
    T::same($fresh, $structure(), 'an ihrer Stelle');
});

T::run('Update von v25: alle Tabellen in einem Lauf', static function () use ($site, $pdo, $structure, $clearCache, $marker, $stored): void {
    $fresh = $structure();
    foreach ([...V32_TABLES, ...SchemaManager::FEATURE_TABLES_V31, ...SchemaManager::FEATURE_TABLES_V30] as $table) {
        $pdo->exec("DROP TABLE IF EXISTS cms_{$table}");
    }
    $marker('v25');
    $clearCache();
    T::same(200, $site->request('/')['status'], 'die Website lädt');
    T::same([$fresh, SchemaManager::SCHEMA_VERSION], [$structure(), $stored()], 'vollständige Struktur und aktuelle Marke');
});

T::run('Eindeutige Schlüssel der Datenbank', static function () use ($pdo, $one): void {
    $refused = static function (string $sql) use ($pdo): bool {
        try {
            $pdo->exec($sql);

            return false;
        } catch (\PDOException $e) {
            return (int) ($e->errorInfo[1] ?? 0) === 1062;
        }
    };
    $open = CollaborationData::openKey('post', 1);
    $runSql = static fn (string $key): string => "INSERT INTO cms_content_approval_runs (content_type, content_id, stages_json, editors_json, stage_since, submitted_at, open_key) VALUES ('post', 1, '[]', '[]', NOW(), NOW(), {$key})";
    $pdo->exec($runSql("'{$open}'"));
    T::check($refused($runSql("'{$open}'")), 'ein zweiter offener Durchlauf wird abgewiesen');
    $pdo->exec($runSql('NULL'));
    $pdo->exec($runSql('NULL'));
    T::same(3, (int) $one('SELECT COUNT(*) FROM cms_content_approval_runs'), 'beliebig viele abgeschlossene Durchläufe');
    $decision = static fn (string $key, string $value): string => "INSERT INTO cms_content_approvals (run_id, position, user_id, approval_key, decision, created_at) VALUES (1, 1, 1, {$key}, '{$value}', NOW())";
    $pdo->exec($decision('1', 'approved'));
    T::check($refused($decision('1', 'approved')), 'je Durchlauf höchstens eine Freigabe je Person');
    $pdo->exec($decision('NULL', 'returned'));
    $pdo->exec("INSERT INTO cms_content_release_items (release_id, content_type, content_id, open_key) VALUES (1, 'post', 1, '{$open}')");
    T::check($refused("INSERT INTO cms_content_release_items (release_id, content_type, content_id, open_key) VALUES (2, 'post', 1, '{$open}')"), 'ein Inhalt steht in höchstens einem offenen Paket');
    T::check($refused("INSERT INTO cms_content_release_items (release_id, content_type, content_id) VALUES (1, 'post', 1)"), 'und in einem Paket nur einmal');
    $stage = "INSERT INTO cms_content_approval_stages (content_type, position, name, roles_json, created_at, updated_at) VALUES ('post', 1, 'Redaktion', '[]', NOW(), NOW())";
    $pdo->exec($stage);
    T::check($refused($stage), 'je Typ jede Stufe nur einmal');
    foreach (V32_TABLES as $table) {
        $pdo->exec("TRUNCATE TABLE cms_{$table}");
    }
});

/** Legt zu einem Inhalt Notiz mit Erwähnung, Durchlauf mit Entscheidung und je einen Eintrag in Entwurf und veröffentlichtem Paket an. */
$seed = static function (string $type, int $id, string $locale) use ($pdo): void {
    $pdo->prepare("INSERT INTO cms_content_notes (content_type, content_id, locale, body, created_at, updated_at) VALUES (?, ?, ?, 'Notiz', NOW(), NOW())")->execute([$type, $id, $locale === '' ? 'de' : $locale]);
    $pdo->exec('INSERT INTO cms_content_note_mentions (note_id, user_id) VALUES (' . $pdo->lastInsertId() . ', 1)');
    $pdo->prepare("INSERT INTO cms_content_approval_runs (content_type, content_id, locale, stages_json, editors_json, stage_since, submitted_at) VALUES (?, ?, ?, '[]', '[1]', NOW(), NOW())")->execute([$type, $id, $locale]);
    $pdo->exec('INSERT INTO cms_content_approvals (run_id, position, decision, created_at) VALUES (' . $pdo->lastInsertId() . ", 1, 'approved', NOW())");
    foreach (['draft', 'published'] as $status) {
        $pdo->exec("INSERT INTO cms_content_releases (title, status, published_at, created_at, updated_at) VALUES ('Paket', '{$status}', NOW(), NOW(), NOW())");
        $pdo->prepare("INSERT INTO cms_content_release_items (release_id, content_type, content_id, locale, before_json) VALUES (?, ?, ?, ?, '{\"title\":\"Alt\"}')")->execute([$pdo->lastInsertId(), $type, $id, $locale]);
    }
};
/** @return array{int, int, int, int, int, int} Notizen, Erwähnungen, Durchläufe, Entscheidungen, Paketeinträge, davon mit früherem Stand */
$left = static fn (): array => array_map(static fn (string $from): int => (int) $pdo->query("SELECT COUNT(*) FROM {$from}")->fetchColumn(), [
    'cms_content_notes', 'cms_content_note_mentions', 'cms_content_approval_runs', 'cms_content_approvals', 'cms_content_release_items', 'cms_content_release_items WHERE before_json IS NOT NULL',
]);
$reset = static function () use ($pdo): void {
    foreach (V32_TABLES as $table) {
        $pdo->exec("TRUNCATE TABLE cms_{$table}");
    }
};

T::run('Endgültiges Löschen von Inhalten, Sprachfassungen und Inhaltstypen', static function () use ($pdo, $run, $seed, $left, $reset, $one): void {
    $type = $run('$types = CMS\Services\Content\Types\ContentTypeRepository::getInstance(); $saved = $types->save(0, ["label" => "Termine", "key" => "termin", "is_active" => 1]); echo json_encode($saved);');
    T::same(true, $type['success'] ?? null, 'Inhaltstyp angelegt', (string) json_encode($type));
    $typeId = (int) $type['id'];
    $pdo->exec("INSERT INTO cms_posts (id, title, slug, content, status, author_id, trashed_at) VALUES (900, 'Weg', 'weg', '{}', 'trash', 1, NOW()), (901, 'Bleibt', 'bleibt', '{}', 'draft', 1, NULL)");
    $pdo->exec("INSERT INTO cms_pages (id, title, slug, content, status, author_id, trashed_at) VALUES (900, 'Weg', 'weg-seite', '{}', 'trash', 1, NOW())");
    $pdo->exec("INSERT INTO cms_content_entries (id, content_type_id, title, slug, status, trashed_at, created_at, updated_at) VALUES (900, {$typeId}, 'Weg', 'weg', 'trash', NOW(), NOW(), NOW())");
    foreach (['post' => 'new CMS\Services\Trash\PostTrashProvider()', 'page' => 'new CMS\Services\Trash\PageTrashProvider()',
        'termin' => 'new CMS\Services\Trash\EntryTrashProvider(CMS\Services\Content\Types\ContentTypeRepository::getInstance()->byKey("termin"))'] as $key => $provider) {
        $reset();
        $seed($key, 900, '');
        $seed($key, 900, 'fr');
        $seed('post', 901, '');
        $result = $run('$result = (' . $provider . ')->deletePermanently(900, 1, true); echo json_encode([$result->ok, $result->message]);');
        T::same(true, $result[0] ?? null, "{$key}: endgültig gelöscht", (string) json_encode($result));
        T::same([1, 1, 1, 1, 4, 2], $left(), "{$key}: Notizen, Durchläufe und offene Paketeinträge weg, Nachweis im veröffentlichten Paket bleibt ohne früheren Stand, anderer Inhalt unberührt");
    }

    $reset();
    $seed('post', 901, '');
    $seed('post', 901, 'en');
    $seed('post', 901, 'fr');
    $pdo->exec("INSERT INTO cms_content_translations (entity_type, entity_id, locale, slug, title, content_json, excerpt, status, created_at, updated_at) VALUES ('post', 901, 'fr', 'reste', 'Reste', '{}', '', 'draft', NOW(), NOW())");
    $run('$repository = CMS\Services\Content\Translation\TranslationRepository::getInstance(); $repository->delete("post", 901, "fr"); $repository->delete("post", 901, "en"); echo json_encode(true);');
    T::same([2, 2, 2, 2, 5, 4], $left(), 'Sprachfassung gelöscht: nur ihre Zeilen gehen; leeres Englisch (Spiegel) nimmt keine Notizen mit');

    $reset();
    $pdo->exec("INSERT INTO cms_content_approval_stages (content_type, position, name, roles_json, created_at, updated_at) VALUES ('termin', 1, 'Eins', '[\"editor\"]', NOW(), NOW()), ('post', 1, 'Eins', '[\"editor\"]', NOW(), NOW())");
    $deleted = $run('CMS\Services\FeatureHooks\ContentDraftHooks::register(); echo json_encode(CMS\Services\Content\Types\ContentTypeRepository::getInstance()->delete(' . $typeId . '));');
    T::same([true, 'post'], [$deleted['success'] ?? null, $one('SELECT GROUP_CONCAT(content_type) FROM cms_content_approval_stages')], 'mit dem Inhaltstyp gehen seine Freigabestufen');
});

T::run('Tageslauf: verwaiste Zeilen und Reste gelöschter Konten', static function () use ($pdo, $run, $seed, $left, $reset, $all, $one, $site): void {
    $reset();
    $seed('post', 901, '');
    $seed('post', 77777, '');
    $seed('post', 901, 'nl');
    $seed('unbekannt', 5, '');
    $pdo->exec('INSERT INTO cms_content_note_mentions (note_id, user_id) VALUES (99999, 1)');
    $pdo->exec('INSERT INTO cms_content_notes (content_type, content_id, locale, body, author_id, created_at, updated_at) VALUES (\'post\', 901, \'en\', \'Von früher\', 88888, NOW(), NOW())');
    $adminId = (int) $one("SELECT MIN(id) FROM cms_users WHERE role = 'admin'");
    $editorId = $site->createUser('v32-editor', 'Passwort-123!', 'editor');
    $pdo->exec("INSERT INTO cms_content_releases (title, status, scheduled_at, scheduled_by, created_by, created_at, updated_at) VALUES ('Herbst', 'scheduled', NOW() + INTERVAL 1 DAY, 88888, {$editorId}, NOW(), NOW()), ('Winter', 'scheduled', NOW() + INTERVAL 1 DAY, 88888, 88888, NOW(), NOW()), ('Gültig', 'scheduled', NOW() + INTERVAL 1 DAY, {$adminId}, {$adminId}, NOW(), NOW())");
    $daily = 'CMS\Services\FeatureHooks\ContentDraftHooks::register(); CMS\Hooks::doAction("cms_cron_daily"); echo json_encode(true);';
    $run($daily);
    T::same([['post', 901, 'de'], ['unbekannt', 5, 'de'], ['post', 901, 'en']], $all('SELECT content_type, content_id, locale FROM cms_content_notes ORDER BY id'), 'Notizen ohne Inhalt oder Sprachfassung entfernt; nicht angemeldeter Typ und Englisch bleiben');
    T::same([2, 2, 2], array_slice($left(), 1, 3), 'samt Erwähnungen, Durchläufen und Entscheidungen');
    T::same(null, $one("SELECT author_id FROM cms_content_notes WHERE locale = 'en'"), 'Nummer eines gelöschten Kontos geleert');
    T::same([['Gültig', 'scheduled'], ['Herbst', 'draft'], ['Winter', 'draft']], $all("SELECT title, status FROM cms_content_releases WHERE title <> 'Paket' ORDER BY title"), 'geplante Pakete des gelöschten Kontos auf Entwurf');
    T::same([[$editorId, 'Herbst'], [$adminId, 'Winter']], array_map(static fn (array $row): array => [(int) $row[0], str_contains($row[1], 'Herbst') ? 'Herbst' : 'Winter'], $all("SELECT user_id, title FROM cms_notifications WHERE url = '/admin/content-releases' ORDER BY id")), 'Mitteilung an den Ersteller, sonst an die Admins');
    $run($daily);
    T::same(2, (int) $one("SELECT COUNT(*) FROM cms_notifications WHERE url = '/admin/content-releases'"), 'zweiter Lauf meldet nichts');
});

T::run('Rücknahme-Daten nach 30 Tagen, Bildpfade und Rollen', static function () use ($pdo, $run, $reset, $all, $one): void {
    $reset();
    foreach ([31 => 'published', 29 => 'published', 40 => 'reverted'] as $days => $status) {
        $pdo->exec("INSERT INTO cms_content_releases (title, status, published_at, created_at, updated_at) VALUES ('Alt {$days}', '{$status}', NOW() - INTERVAL {$days} DAY, NOW(), NOW())");
        $pdo->exec("INSERT INTO cms_content_release_items (release_id, content_type, content_id, before_json) VALUES ({$pdo->lastInsertId()}, 'post', 901, '{}')");
    }
    $pdo->exec("INSERT INTO cms_content_releases (title, status, created_at, updated_at) VALUES ('Gescheitert', 'failed', NOW() - INTERVAL 90 DAY, NOW())");
    $pdo->exec("INSERT INTO cms_content_release_items (release_id, content_type, content_id, before_json) VALUES ({$pdo->lastInsertId()}, 'post', 901, '{}')");
    $counts = $run('CMS\Services\FeatureHooks\SystemFeatureHooks::register(); $service = CMS\Services\DataRetentionService::getInstance(); $rules = [];
        foreach ($service->getRules() as $rule) { $rule = is_object($rule) ? $rule : null; if ($rule?->key === "content.release_undo") { $rules[] = [$rule->label, $rule->days(), $rule->countDue(), $rule->prune(), $rule->countDue()]; } }
        echo json_encode($rules);');
    T::same([['Rücknahme von Release-Paketen', 30, 2, 2, 0]], $counts, 'Regel angemeldet, zwei fällig, danach keine');
    T::same([[2], [4]], $all('SELECT id FROM cms_content_release_items WHERE before_json IS NOT NULL ORDER BY id'), 'jüngere Pakete und nie veröffentlichte behalten den Stand, alle Einträge bleiben');

    $reset();
    $content = json_encode(['blocks' => [['type' => 'image', 'data' => ['file' => ['url' => '/uploads/2026/foto.jpg']]]]]);
    $before = ['title' => 'Alt', 'content' => $content, 'featured_image' => 'uploads/2026/foto.jpg', 'note' => 'nicht foto.jpg', 'n' => 5, 'leer' => null];
    $pdo->exec("INSERT INTO cms_content_release_items (release_id, content_type, content_id) VALUES (1, 'post', 901)");
    $pdo->prepare('UPDATE cms_content_release_items SET before_json = ?')->execute([json_encode($before, JSON_UNESCAPED_SLASHES)]);
    $pdo->exec("INSERT INTO cms_content_notes (content_type, content_id, body, created_at, updated_at) VALUES ('post', 901, 'Bitte foto.jpg tauschen', NOW(), NOW())");
    $moved = $run('$rewriter = new CMS\Services\Media\MediaReferenceRewriter(CMS\Database::instance()); $index = $rewriter->buildIndex();
        echo json_encode([$index["rows"]["foto.jpg"] ?? [], $index["protected"]["foto.jpg"] ?? null, $rewriter->rewrite("2026/foto.jpg", "2026/foto.webp", [["content_release_items", 1]])]);');
    T::same([[['content_release_items', 1]], null], [$moved[0], $moved[1]], 'Bildindex kennt den früheren Stand; ein Dateiname in einer Notiz schützt kein Bild');
    T::same([2, ''], [$moved[2]['updated'], $moved[2]['leftover']], 'zwei Verweise umgestellt, keiner übrig', (string) json_encode($moved[2]));
    $after = json_decode((string) $one('SELECT before_json FROM cms_content_release_items'), true);
    T::same('/uploads/2026/foto.webp', json_decode($after['content'], true)['blocks'][0]['data']['file']['url'], 'Pfad im Editor-Inhalt (JSON in JSON)');
    T::same(['featured_image' => 'uploads/2026/foto.webp'] + array_diff_key($before, ['content' => 1]), array_replace(['featured_image' => $after['featured_image']], array_diff_key($after, ['content' => 1])), 'Beitragsbild umgestellt, der Rest unverändert');

    $stages = '[{"position":1,"name":"Texte äöü","roles":["redaktion","editor"],"min_approvals":1},{"position":2,"name":"Recht","roles":["redaktion"],"min_approvals":1}]';
    $pdo->exec("INSERT INTO cms_content_approval_stages (content_type, position, name, roles_json, created_at, updated_at) VALUES ('page', 1, 'A', '[\"redaktion\",\"editor\"]', NOW(), NOW()), ('page', 2, 'B', '[\"redaktion\"]', NOW(), NOW()), ('page', 3, 'C', '[\"redaktion_extra\"]', NOW(), NOW())");
    $insert = $pdo->prepare("INSERT INTO cms_content_approval_runs (content_type, content_id, status, stages_json, editors_json, stage_since, submitted_at) VALUES ('page', 1, ?, ?, '[]', NOW(), NOW())");
    $insert->execute(['pending', $stages]);
    $insert->execute(['approved', $stages]);
    $areas = $run('echo json_encode([CMS\Services\RoleReferences::replace("redaktion", "verlag"), CMS\Services\RoleReferences::replace("gibt_es_nicht", "x")]);');
    T::same([['approval_stages'], []], $areas, 'Umbenennen nennt den Bereich');
    T::same([['["verlag","editor"]'], ['["verlag"]'], ['["redaktion_extra"]']], $all("SELECT roles_json FROM cms_content_approval_stages WHERE content_type = 'page' ORDER BY position"), 'Stufen folgen der Rolle, ähnliche Namen bleiben');
    $runs = array_map(static fn (array $row): array => json_decode($row[0], true), $all('SELECT stages_json FROM cms_content_approval_runs ORDER BY id'));
    T::same([['verlag', 'editor'], ['verlag'], 'Texte äöü', ['redaktion', 'editor']], [$runs[0][0]['roles'], $runs[0][1]['roles'], $runs[0][0]['name'], $runs[1][0]['roles']], 'offener Durchlauf folgt, abgeschlossener bleibt Nachweis');
    $run('echo json_encode(CMS\Services\RoleReferences::replace("verlag", ""));');
    T::same([['["editor"]'], ['["admin"]'], ['["redaktion_extra"]']], $all("SELECT roles_json FROM cms_content_approval_stages WHERE content_type = 'page' ORDER BY position"), 'gelöschte Rolle entfällt; war sie die einzige, entscheiden Admins');
    T::same([['editor'], ['admin']], array_column(json_decode((string) $one('SELECT stages_json FROM cms_content_approval_runs ORDER BY id LIMIT 1'), true), 'roles'), 'auch im offenen Durchlauf');
});

T::run('Rechte: Vorgaben, Rollenverwaltung, Registrierung, Vorgabe der Tage', static function () use ($site, $run): void {
    $rights = var_export(V32_RIGHTS, true);
    $granted = $run('$out = []; foreach (cms_get_default_role_definitions() as $role => $definition) { $out[$role] = array_values(array_filter(' . $rights . ', static fn (string $right): bool => !empty($definition["capabilities"][$right]))); } echo json_encode(array_filter($out));');
    T::same(['admin' => V32_RIGHTS, 'editor' => ['content.review', 'content.releases']], $granted, 'Admin alle, Editor ohne Notfallfreigabe, sonst niemand');
    // Bestand nach einem Update: gespeicherte Matrix ohne die neuen Rechte.
    $site->grant('editor', 'pages.view');
    $loaded = $run('$rights = cms_load_role_capabilities("editor"); echo json_encode(array_map(static fn (string $right): bool => !empty($rights[$right]), ' . $rights . '));');
    T::same([true, true, false], $loaded, 'gespeicherte Matrix ohne die Rechte: Vorgaben gelten');
    $site->createUser('v32-admin', 'Passwort-123!', 'admin');
    $jar = $site->login('v32-admin', 'Passwort-123!');
    $page = $site->request('/admin/roles', $jar);
    $missing = array_values(array_filter([...V32_RIGHTS, 'Freigaben und Aufgaben öffnen', 'Release-Pakete verwalten', 'Notfallfreigabe', 'Überspringt offene Freigabestufen mit Begründung.'], static fn (string $text): bool => !str_contains($page['body'], $text)));
    T::same([200, []], [$page['status'], $missing], 'Rollenverwaltung zeigt Rechte mit Bezeichnung und Erläuterung');

    $days = $run('$out = []; foreach ([null, "0", "7", "-1", "abc", "9999"] as $value) { if ($value !== null) { update_option(CMS\Services\Content\Approval\ApprovalSettings::SETTING_OVERDUE_DAYS, $value); } $out[] = CMS\Services\Content\Approval\ApprovalSettings::overdueDays(); } echo json_encode($out);');
    T::same([3, 0, 7, 3, 3, 365], $days, 'Tage bis zum Alarm: Vorgabe 3, 0 schaltet ab, ungültige Werte gelten als Vorgabe, höchstens ein Jahr');
});

T::finish();
