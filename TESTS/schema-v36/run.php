<?php
/**
 * Schema v36 (Release 4.6.0; T460-01, T460-02, T460-35): Spalten und Index der E-Rechnung an `invoices`, Einstellungen ab Werk,
 * Ländercodes, Auskunft, Sperrvermerk und Sicherung. Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER: Neuinstallation und Update eines v35-Stands
 * ergeben dieselbe Struktur, ein zweiter Lauf ändert nichts, vorhandene Rechnungen bleiben gleich, ohne die Spalten arbeitet die Rechnung
 * wie in 4.5.4, eine Sicherung von v35 lässt sich einspielen.
 *
 * Aufruf: php TESTS/schema-v36/run.php [-v]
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
use CMS\Services\Payments\EInvoice\CountryCodes;
use CMS\Services\Payments\InvoiceService;
use CMS\Services\Schema\SchemaV36;

T::$verbose = in_array('-v', $argv ?? [], true);
$queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
const V36_COLUMNS = ['einvoice_format', 'einvoice_version', 'xml_path', 'xml_sha256'];

T::run('Definitionen', static function () use ($queries): void {
    T::check(version_compare(substr(SchemaManager::SCHEMA_VERSION, 1), '36', '>='), 'Marke ist mindestens v36');
    T::same(SchemaManager::SCHEMA_VERSION, \CMS\MigrationManager::SCHEMA_VERSION, 'MigrationManager nennt dieselbe Marke');
    T::check(count($queries) >= 154, 'mindestens 154 Tabellen', (string) count($queries));
    T::same(['invoices' => V36_COLUMNS], array_map(array_keys(...), SchemaV36::COLUMNS), 'vier Spalten an den Rechnungen');
    $flat = static fn (string $sql): string => str_replace(' COLLATE=utf8mb4_unicode_ci', '', (string) preg_replace('/\s+/', ' ', $sql));
    foreach (['Datenbankschema' => $queries['invoices'], 'InvoiceService::schemaQueries()' => InvoiceService::schemaQueries('cms_')['invoices']] as $source => $sql) {
        preg_match_all('/^\s+([a-z0-9_]+) ([A-Z].*?),?$/m', $sql, $found);
        T::same(SchemaV36::COLUMNS['invoices'], array_slice(array_combine($found[1], $found[2]), -4), "{$source}: dieselben Definitionen am Ende der Spalten");
        T::check(str_contains($sql, 'KEY ' . SchemaV36::INDEX[0] . ' (' . SchemaV36::INDEX[1] . ')') && str_contains($sql, "COMMENT='" . SchemaV36::COMMENT . "'"), "{$source}: Index und Beschreibung");
    }
    T::same($flat($queries['invoices']), $flat(InvoiceService::schemaQueries('cms_')['invoices']), 'beide Anweisungen sind gleich');
    T::same(V36_COLUMNS, SchemaManager::REQUIRED_COLUMNS['invoices'], 'Integritätsprüfung kennt die Spalten');
    T::same([SchemaV36::INDEX[0] => explode(', ', SchemaV36::INDEX[1])], SchemaManager::REQUIRED_INDEXES['invoices'], 'und den Index');
});

T::run('Dokumentation', static function () use ($repo, $queries): void {
    $doc = (string) file_get_contents($repo . '/DOC/core/DATABASE-SCHEMA.md');
    T::check(str_contains($doc, 'The base schema (' . count($queries) . ' tables)') && str_contains($doc, '#### Schema v36 (4.6.0)'), 'DATABASE-SCHEMA.md nennt Tabellenzahl und v36');
    preg_match('/^\| `invoices` \|([^|]*)\|/m', $doc, $row);
    preg_match_all('/^\s+([a-z0-9_]+) [A-Z]/m', $queries['invoices'], $names);
    T::same(implode(', ', $names[1]), trim($row[1] ?? ''), 'Tabellenzeile nennt alle Spalten');
});

T::run('Einstellungen ab Werk', static function (): void {
    T::same(['off', '0', '', '', ''], array_map(static fn (string $key): string => InvoiceService::SETTING_DEFAULTS[$key], ['einvoice_mode', 'einvoice_allow_xrechnung', 'sender_country_code', 'sender_contact', 'sender_phone']), 'E-Rechnung aus, nichts vorbelegt');
    T::same(['off', 'business', 'all'], array_keys(InvoiceService::EINVOICE_MODES), 'drei Möglichkeiten');
});

T::run('T460-35 Ländercodes', static function (): void {
    T::same(['DE', 'DE', null, null], array_map(CountryCodes::code(...), ['Deutschland', 'DE', '', 'Atlantis']), 'Name, Code, leer, erfunden');
    T::same(['', '', CountryCodes::MISSING, CountryCodes::MISSING, CountryCodes::UNKNOWN, CountryCodes::UNKNOWN, CountryCodes::UNKNOWN],
        array_map(CountryCodes::problem(...), ['Deutschland', 'de', '', " \t", 'Atlantis', 'XX', "\xC3\x28"]), 'fehlt oder unbekannt, auch bei kaputter Kodierung');
    T::same(['DE', 'AT', 'AT', 'AT', 'CH', 'GB', 'GB', 'US', 'CZ', 'TR', 'BA', 'BA', 'DE', 'ES', 'BE', 'GR'], array_map(CountryCodes::code(...),
        [' de ', 'österreich', 'OESTERREICH', "\u{A0}Österreich ", 'Switzerland', 'UK', 'Großbritannien', 'USA', 'Czech Republic', 'Türkei', 'Bosnien und Herzegowina', 'Bosnia & Herzegovina', 'Bundesrepublik  Deutschland', 'España', 'België', 'Griechenland']), 'Schreibweisen');
    T::same([null, null, null, null], array_map(CountryCodes::code(...), ['Deutsch', 'DEU', 'Kosovo', "DE\u{200B}X"]), 'nichts wird geraten');
    T::same([249, 249, []], [count(CountryCodes::NAMES), count(CountryCodes::options()), array_values(array_filter(array_keys(CountryCodes::NAMES), static fn (string $code): bool => preg_match('/^[A-Z]{2}$/', $code) !== 1))], '249 vergebene Codes');
    $wrong = [];
    $owner = [];
    foreach (CountryCodes::NAMES as $code => $names) {
        foreach ([$code, ...$names] as $value) {
            if (CountryCodes::code($value) !== $code || isset($owner[mb_strtoupper($value)]) && $owner[mb_strtoupper($value)] !== $code) {
                $wrong[] = $value;
            }
            $owner[mb_strtoupper($value)] = $code;
        }
    }
    T::same([], $wrong, 'jeder Name führt zu seinem Code, keiner ist doppelt');
    $service = new ReflectionClass(InvoiceService::class);
    $differs = [];
    foreach ($service->getConstant('COUNTRY_ALIASES') as $name => $code) {
        if (CountryCodes::code($name) !== $code) {
            $differs[] = $name;
        }
    }
    T::same([], $differs, 'alle Namen, die InvoiceService schon kennt, ergeben denselben Code');
    $old = $service->getMethod('countryCode');
    T::same(['DE', 'XX', 'ATLANTIS', 'GRIECHENLAND'], array_map(static fn (string $value): string => $old->invoke(null, $value), ['', 'xx', 'Atlantis', 'Griechenland']), 'InvoiceService::countryCode() antwortet wie in 4.5.4');
    T::same([true, false, false, false], array_map(CountryCodes::isCode(...), ['AT', 'at', 'XX', '']), 'Auswahlfeld: nur der genaue Code');
    T::same([27, true, false, false], [count(CountryCodes::EU), CountryCodes::isEu('AT'), CountryCodes::isEu('CH'), CountryCodes::isEu('GB')], 'EU');
    T::same(['Österreich', 'Austria', ''], [CountryCodes::name('AT'), CountryCodes::name('AT', 'en'), CountryCodes::name('XX')], 'Namen');
    $options = array_keys(CountryCodes::options());
    T::check($options[0] === 'AF' && array_search('EG', $options, true) < array_search('BE', $options, true) && array_search('AT', $options, true) < array_search('PK', $options, true), 'Auswahl nach Namen sortiert, Umlaute bei ihrem Grundbuchstaben');
});
if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('schemav36');
$pdo = $site->pdo();
$one = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();
$run = static function (string $code) use ($site): mixed {
    $output = $site->runPhp("require_once dirname(__DIR__) . '/includes/functions.php'; ini_set('error_log', '/dev/null');\n" . $code);
    $data = json_decode($output, true);
    T::check($data !== null, 'Aufruf in der Installation', mb_substr($output, 0, 800));

    return $data;
};
/** Struktur der ganzen Datenbank, damit auch ungewollte Änderungen an anderen Tabellen auffallen. */
$structure = static function () use ($pdo, $site): array {
    $parts = [];
    foreach ([
        'SELECT CONCAT(TABLE_NAME, ".", COLUMN_NAME) AS name, ORDINAL_POSITION AS pos, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, EXTRA, COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION',
        'SELECT TABLE_NAME AS t, INDEX_NAME AS i, NON_UNIQUE AS n, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE ORDER BY 1, 2',
        'SELECT TABLE_NAME AS t, ENGINE AS e, TABLE_COLLATION AS c, TABLE_COMMENT AS k FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY 1',
        'SELECT TABLE_NAME AS t, CONSTRAINT_NAME AS k, REFERENCED_TABLE_NAME AS r, DELETE_RULE AS d FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? ORDER BY 1, 2',
    ] as $sql) {
        $read = $pdo->prepare($sql);
        $read->execute([$site->dbName]);
        $parts[] = $read->fetchAll();
    }

    return $parts;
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
/** Stand vor dem Datenbank-Update: `invoices` wie in v35. */
$drop = static function () use ($pdo): void {
    $pdo->exec('ALTER TABLE cms_invoices DROP INDEX ' . SchemaV36::INDEX[0] . ', DROP COLUMN ' . implode(', DROP COLUMN ', V36_COLUMNS) . ", COMMENT = 'Rechnungen und Storno-Rechnungen (unveränderlich, 10 Jahre)'");
};
$insert = static function (string $table, array $values) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$order = static function (array $values = []) use ($insert): int {
    static $count = 0;
    $count++;

    return $insert('orders', $values + ['order_number' => 'ORD-36-' . $count, 'user_id' => 1, 'amount' => '100.00', 'tax_amount' => '19.00', 'total_amount' => '119.00', 'currency' => 'EUR', 'status' => 'paid',
        'billing_cycle' => 'yearly', 'forename' => 'Erika', 'lastname' => 'Mustermann', 'company' => 'Beispiel AG', 'email' => 'erika@kunde.example', 'street' => 'Kundenweg 5', 'zip' => '10115', 'city' => 'Berlin', 'country' => 'DE', 'paid_at' => '2026-12-14 09:30:00']);
};
$create = static fn (int $order): mixed => $run('echo json_encode(CMS\Services\Payments\InvoiceService::getInstance()->createForOrder(' . $order . ', ["send_mail" => false]));');
foreach (['sender_name' => 'Muster Software GmbH', 'sender_street' => 'Hauptstraße 1', 'sender_zip' => '79098', 'sender_city' => 'Freiburg', 'sender_country' => 'Deutschland', 'tax_number' => '06/123/45678'] as $key => $value) {
    $insert('settings', ['option_name' => 'invoices.' . $key, 'option_value' => $value]);
}
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$settingsForm = ['action' => 'settings', 'number_format' => 'RE-{YYYY}-{NNNNN}', 'cancellation_format' => 'ST-{YYYY}-{NNNNN}', 'tax_mode' => 'standard', 'start_number' => '1', 'auto_create' => '1',
    'sender_name' => 'Muster Software GmbH', 'sender_street' => 'Hauptstraße 1', 'sender_zip' => '79098', 'sender_city' => 'Freiburg', 'sender_country' => 'Deutschland', 'sender_email' => 'rechnung@muster.example', 'tax_number' => '06/123/45678'];
$save = static function (array $fields) use ($site, $admin, $settingsForm): string {
    $page = $site->request('/admin/invoices', $admin);
    $site->request('/admin/invoices', $admin, $fields + $settingsForm + ['csrf_token' => LiveSite::csrfToken($page['body'], 'method="post" action="/admin/invoices"')]);

    return strip_tags($site->request('/admin/invoices', $admin)['body']);
};

T::run('T460-01 Neuinstallation und Update von v35, T460-81 vorhandene Rechnung', static function () use ($site, $pdo, $structure, $clearCache, $marker, $stored, $run, $one, $drop, $order, $create): void {
    $site->request('/');
    $fresh = $structure();
    T::same([SchemaManager::SCHEMA_VERSION, count(SchemaManager::getSchemaQueries('cms_', 'utf8mb4'))], [$stored(), count(array_intersect(array_column($fresh[2], 't'), array_map(static fn (string $table): string => 'cms_' . $table, array_keys(SchemaManager::getSchemaQueries('cms_', 'utf8mb4')))))], 'Neuinstallation: aktuelle Marke, alle Tabellen');

    $drop();
    $invoice = $create($order())['invoice'] ?? [];
    T::same('RE-' . date('Y') . '-00001', $invoice['invoice_number'] ?? null, 'Rechnung vor dem Update');
    $row = $pdo->query('SELECT * FROM cms_invoices')->fetch();
    $file = $site->dir . '/private/invoices/' . $row['pdf_path'];
    $hash = is_file($file) ? hash_file('sha256', $file) : '';
    $settings = $one('SELECT COUNT(*) FROM cms_settings');
    $marker('v35');
    $clearCache();
    T::same([200, 200], [$site->request('/')['status'], $site->request('/')['status']], 'die ersten Aufrufe nach dem Update laden');
    T::same($fresh, $structure(), 'Struktur nach dem Update wie bei der Neuinstallation, auch Reihenfolge, Index und Beschreibung');
    T::same(SchemaManager::SCHEMA_VERSION, $stored(), 'Marke gehoben');
    T::same([$settings, 0], [$one('SELECT COUNT(*) FROM cms_settings'), (int) $one("SELECT COUNT(*) FROM cms_settings WHERE option_name LIKE 'invoices.einvoice%'")], 'keine neuen Einstellungen in der Datenbank, es gelten die Vorgaben');
    T::same($row + array_fill_keys(V36_COLUMNS, null), $pdo->query('SELECT * FROM cms_invoices')->fetch(), 'vorhandene Rechnung unverändert, ohne Format und XML');
    T::same([$row['pdf_sha256'], $row['pdf_sha256']], [$hash, hash_file('sha256', $file)], 'PDF und Prüfsumme unverändert');

    $again = '$db = CMS\Database::instance(); $runs = [CMS\Services\Schema\SchemaV36::migrate($db, false), CMS\Services\Schema\SchemaV36::migrate($db, true)];
        $runner = new CMS\DatabaseUpdateRunner($db); $missing = $runner->missingSchemaElements(); $result = $runner->run(); $status = $runner->getStatus();
        echo json_encode([$runs, $missing, $result["success"], $status["schema_update_required"], $status["schema_missing"]]);';
    T::same([[[], []], [], true, false, []], $run($again), 'zweiter Lauf ändert nichts');
    T::same($fresh, $structure(), 'Struktur unverändert');

    $pdo->exec('ALTER TABLE cms_invoices DROP INDEX ' . SchemaV36::INDEX[0] . ', DROP COLUMN xml_sha256');
    $missing = $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->missingSchemaElements());');
    sort($missing);
    T::same(['column:invoices.xml_sha256', 'index:invoices.idx_invoices_einvoice'], $missing, 'Integritätsprüfung nennt genau, was fehlt');
    T::same(true, $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->run()["success"]);'), 'Datenbank-Update ohne Fehler');
    T::same($fresh, $structure(), 'danach vollständig');
});

T::run('Viele Rechnungen: Spalten und Index erst im Datenbank-Update', static function () use ($site, $pdo, $run, $drop, $structure, $marker, $clearCache): void {
    $fresh = $structure();
    $drop();
    $digits = '(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
    $pdo->exec("INSERT INTO cms_invoices (invoice_number, sequence_key, sequence_number, issued_at, currency, net_total, tax_total, gross_total, snapshot_json, pdf_path, pdf_sha256, created_at)
        SELECT CONCAT('F-', a.n, b.n, c.n, d.n), 'F', CONCAT(a.n, b.n, c.n, d.n), '2026-01-01', 'EUR', 1, 0, 1, '{}', 'x', REPEAT('0', 64), '2026-01-01' FROM {$digits} a, {$digits} b, {$digits} c, {$digits} d LIMIT " . (CMS\Services\Schema\SchemaV29::REQUEST_ROW_LIMIT + 1));
    $marker('v35');
    $clearCache();
    $log = strlen($site->logs());
    T::same([200, 200], [$site->request('/')['status'], $site->request('/')['status']], 'die Website lädt');
    T::check(!preg_match('/invoices/', substr($site->logs(), $log)), 'ohne Fehler im Protokoll', substr($site->logs(), $log));
    $keys = array_map(static fn (string $column): string => 'invoices.' . $column, V36_COLUMNS);
    T::same([array_fill_keys($keys, 'deferred'), array_fill_keys([...$keys, 'invoices.' . SchemaV36::INDEX[0], 'invoices.comment'], 'done'), []],
        $run('$db = CMS\Database::instance(); echo json_encode([CMS\Services\Schema\SchemaV36::migrate($db, false), CMS\Services\Schema\SchemaV36::migrate($db, true), CMS\Services\Schema\SchemaV36::migrate($db, true)]);'), 'im Aufruf der Website aufgeschoben, im Update ergänzt');
    $pdo->exec("DELETE FROM cms_invoices WHERE sequence_key = 'F'");
    T::same($fresh, $structure(), 'vollständige Struktur');
});

T::run('T460-02 Spalten fehlen: Rechnung wie in 4.5.4, Einschalten abgelehnt', static function () use ($site, $pdo, $run, $one, $drop, $structure, $admin, $order, $create, $save): void {
    $pages = static fn (): array => array_map(static fn (array $call): array => [$call[0], $site->request(...$call)['status']], [['/'], ['/login'], ['/member/invoices', $admin], ['/admin/invoices', $admin], ['/admin/orders', $admin], ['/admin/data-requests', $admin]]);
    $before = $pages();
    $fresh = $structure(); // nach den Aufrufen: Manche Tabelle entsteht erst mit ihrer Seite.
    $drop();
    T::same($before, $pages(), 'Website und Verwaltung antworten wie mit den Spalten');
    T::same([], array_values(array_filter($before, static fn (array $page): bool => $page[1] >= 400)), 'und zwar ohne Fehler');
    $invoice = $create($order())['invoice'] ?? [];
    T::same(['', ''], [$invoice['einvoice_format'] ?? null, $invoice['xml_path'] ?? null], 'Rechnung entsteht als einfaches PDF');
    $id = (int) ($invoice['id'] ?? 0);
    T::check(str_starts_with($site->request('/admin/invoices?download=' . $id, $admin)['body'], '%PDF'), 'und lässt sich laden');
    $state = '$s = CMS\Services\Payments\InvoiceService::getInstance(); echo json_encode([$s->einvoiceAvailable(), $s->settings()["einvoice_mode"], isset($s->createCancellation(' . $id . ', "Test", 1, false)["invoice"]["id"]), $s->restrictForUser(0), count($s->exportForPrivacy(1, ""))]);';
    T::same([false, 'off', true, 0, 3], $run($state), 'Storno, Sperrvermerk und Auskunft arbeiten');
    T::check(str_contains($save(['einvoice_mode' => 'business']), 'erst nach dem Datenbank-Update'), 'Einschalten abgelehnt');
    T::same(0, (int) $one("SELECT COUNT(*) FROM cms_settings WHERE option_name = 'invoices.einvoice_mode' AND option_value <> 'off'"), 'nichts gespeichert');
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('invoices.einvoice_mode', 'all') ON DUPLICATE KEY UPDATE option_value = 'all'");
    T::same([false, 'off'], $run('$s = CMS\Services\Payments\InvoiceService::getInstance(); echo json_encode([$s->einvoiceAvailable(), $s->settings()["einvoice_mode"]]);'), 'auch eine gespeicherte Auswahl bleibt ohne Wirkung');
    T::same([true, [true, 'all']], [$run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->run()["success"]);'), $run('$s = CMS\Services\Payments\InvoiceService::getInstance(); echo json_encode([$s->einvoiceAvailable(), $s->settings()["einvoice_mode"]]);')], 'nach dem Datenbank-Update gilt sie');
    T::same($fresh, $structure(), 'wieder dieselbe Struktur');
});

T::run('Einstellungen speichern', static function () use ($run, $save): void {
    $read = '$s = CMS\Services\Payments\InvoiceService::getInstance(); $v = $s->settings(); echo json_encode([$v["einvoice_mode"], $v["einvoice_allow_xrechnung"], $v["sender_country_code"], $v["sender_contact"], $v["sender_phone"], $s->einvoiceSeller(), $s->seller()["data"]["phone"]]);';
    $save(['einvoice_mode' => 'business', 'einvoice_allow_xrechnung' => '1', 'sender_country_code' => '', 'sender_contact' => ' <b>Mia</b> Muster ', 'sender_phone' => '+49 761 123456']);
    T::same(['business', '1', '', 'Mia Muster', '+49 761 123456', ['country_code' => 'DE', 'contact_name' => 'Mia Muster'], '+49 761 123456'], $run($read), 'gespeichert; das Land kommt aus der Anschrift');
    $save([]);
    T::same(['business', '1', '', 'Mia Muster'], array_slice($run($read), 0, 4), 'ein Formular ohne diese Felder ändert sie nicht');
    T::check(str_contains($save(['einvoice_mode' => 'immer']), 'Unbekannte Auswahl') && str_contains($save(['sender_country_code' => 'Atlantis']), 'Land aus der Liste') && str_contains($save(['sender_country_code' => 'XX']), 'Land aus der Liste'), 'unbekannte Werte abgelehnt');
    $save(['einvoice_mode' => 'all', 'sender_country_code' => 'AT']);
    T::same(['all', '0', 'AT'], array_slice($run($read), 0, 3), 'Auswahl des Landes, XRechnung ohne Häkchen aus');
    T::same(['country_code' => 'AT', 'contact_name' => 'Mia Muster'], $run($read)[5], 'das gewählte Land geht vor');
    $save(['einvoice_mode' => 'off', 'sender_country_code' => '', 'sender_contact' => '', 'sender_phone' => '']);
});

T::run('T460-84 Hinweis in der Verwaltung: Reverse Charge ohne eigene USt-IdNr.', static function () use ($site, $admin, $order, $pdo): void {
    $page = static fn (): string => $site->request('/admin/invoices', $admin)['body'];
    T::check(!str_contains($page(), 'Reverse Charge ohne eigene USt-IdNr.'), 'ohne solche Rechnung kein Hinweis');
    $site->request('/admin/invoices', $admin, ['csrf_token' => LiveSite::csrfToken($page(), 'method="post" action="/admin/invoices"'), 'action' => 'create', 'customer_vat_id' => 'ATU12345678',
        'order_id' => (string) $order(['country' => 'AT', 'amount' => '100.00', 'tax_amount' => '0.00', 'total_amount' => '100.00'])]);
    $body = $page();
    T::check(str_contains($body, 'nennt keine eigene USt-IdNr.') && str_contains($body, 'Reverse Charge ohne eigene USt-IdNr.'), 'Rechnung entsteht, Meldung und Seite weisen darauf hin');
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('invoices.vat_id', 'DE123456789') ON DUPLICATE KEY UPDATE option_value = 'DE123456789'");
    T::check(!str_contains($page(), 'Reverse Charge ohne eigene USt-IdNr.'), 'mit eigener USt-IdNr. entfällt der Hinweis');
});

T::run('Auskunft und Sperrvermerk', static function () use ($pdo, $run, $site, $order, $create): void {
    $user = $site->createUser('v36-kunde', 'Passwort-123!');
    $contact = ['customer_type' => 'business', 'vat_id' => 'DE123456789', 'buyer_reference' => '04011000-12345-34'];
    $plain = (int) $create($order(['user_id' => $user]))['invoice']['id'];
    $electronic = (int) $create($order(['user_id' => $user, 'contact_data' => json_encode($contact)]))['invoice']['id'];
    $pdo->exec("UPDATE cms_invoices SET einvoice_format = 'zugferd', einvoice_version = '2.6', xml_path = '2026/RE-geheim.xml', xml_sha256 = REPEAT('a', 64) WHERE id = {$electronic}");
    $export = $run('echo json_encode([CMS\Services\Payments\InvoiceService::getInstance()->exportForPrivacy(' . $user . ', ""), CMS\Services\UserDataExporter::collect(CMS\Database::instance()->getPdo(), "cms_", ' . $user . ')]);');
    T::same([false, 'zugferd', '2.6', str_repeat('a', 64)], [isset($export[0][0]['einvoice_format']), $export[0][1]['einvoice_format'] ?? null, $export[0][1]['einvoice_version'] ?? null, $export[0][1]['xml_sha256'] ?? null], 'Format und Stand nur bei der E-Rechnung');
    T::check(!str_contains((string) json_encode($export), 'geheim') && !isset($export[0][0]['xml_path']), 'kein Speicherpfad');
    $contacts = array_values(array_filter(array_column($export[1]['orders'] ?? [], 'contact_data')));
    T::same([$contact], array_map(static fn (mixed $value): mixed => is_string($value) ? json_decode($value, true) : $value, $contacts), 'Kundentyp, USt-IdNr. und Referenz stehen bei der Bestellung');
    T::same(2, $run('echo json_encode(CMS\Services\Payments\InvoiceService::getInstance()->restrictForUser(' . $user . '));'), 'Löschung sperrt beide, auch die E-Rechnung');
    $row = $pdo->query("SELECT restricted_at, xml_path FROM cms_invoices WHERE id = {$electronic}")->fetch();
    T::check($row['restricted_at'] !== null && $row['xml_path'] === '2026/RE-geheim.xml' && $plain !== $electronic, 'das XML bleibt zugeordnet');
});

T::run('Sicherung: v36 vollständig, v35 eingespielt', static function () use ($site, $pdo, $run, $one, $drop, $structure, $clearCache, $marker, $stored, $order, $create): void {
    $fresh = $structure();
    T::check(in_array('invoices', $run('echo json_encode(CMS\Services\Backup\PrivateBackupAreas::all(CMS\Database::instance()));'), true), 'der Rechnungsordner samt XML gehört zur Vollsicherung');
    $backup = static fn (): string => (string) ($run('$r = CMS\Services\BackupService::getInstance()->createStandaloneDatabaseBackup(); echo json_encode($r["name"] ?? "");'));
    $restore = static fn (string $name): mixed => $run('echo json_encode(!empty(CMS\Services\BackupService::getInstance()->restoreBackup(' . var_export($name, true) . ')["success"]));');
    $rows = static fn (): array => $pdo->query('SELECT * FROM cms_invoices ORDER BY id')->fetchAll();
    $saved = $rows();
    $current = $backup();
    $pdo->exec("UPDATE cms_invoices SET einvoice_format = NULL, xml_path = 'falsch'");
    T::same([true, $saved], [$restore($current), $rows()], 'Sicherung von v36: Format, Stand und Pfad kommen zurück');

    $drop();
    $marker('v35');
    $old = $rows();
    $older = $backup();
    $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->run()["success"]);');
    $create($order());
    T::same(true, $restore($older), 'Sicherung von v35 eingespielt');
    $clearCache();
    T::same([200, 200], [$site->request('/')['status'], $site->request('/')['status']], 'die Website lädt');
    T::same([$fresh, SchemaManager::SCHEMA_VERSION], [$structure(), $stored()], 'danach vollständige Struktur und aktuelle Marke');
    T::same(array_map(static fn (array $row): array => $row + array_fill_keys(V36_COLUMNS, null), $old), $rows(), 'Rechnungen wie in der Sicherung, als einfache PDF');
    T::same([], $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->missingSchemaElements());'), 'nichts fehlt');
});

T::run('Update von v25 in einem Lauf', static function () use ($site, $structure, $clearCache, $marker, $stored, $drop): void {
    $fresh = $structure();
    $drop();
    $marker('v25');
    $clearCache();
    T::same(200, $site->request('/')['status'], 'die Website lädt');
    T::same([$fresh, SchemaManager::SCHEMA_VERSION], [$structure(), $stored()], 'vollständige Struktur und aktuelle Marke');
    T::check(preg_match('/PHP (Fatal error|Warning|Deprecated)|Uncaught/', $site->logs()) !== 1, 'Server-Protokoll ohne PHP-Fehler', substr($site->logs(), -1000));
});

$site->stop();
T::finish('schema-v36');
