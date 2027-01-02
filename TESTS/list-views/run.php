<?php
/**
 * list-views: Ansichten, Sortierung, Spalten und Seitengröße der sieben Verwaltungslisten (4.5.4, V50-12; T454-10 bis T454-19).
 *
 * `dienst.php` prüft im Prozess der Installation Zuordnung, Abfragen, Sortierungen und gespeicherte Ansichten, `seite.php` bedient die Listen
 * ohne JavaScript, `browser.cjs` mit Playwright Breite, Tastatur und Barrierefreiheit bei 390 und 1280 Pixeln.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Texte in beiden Sprachen', static function (): void {
    $wurzel = dirname(__DIR__, 2) . '/CMS';
    $namen = [];
    foreach (['de', 'en'] as $sprache) {
        preg_match_all('/^  "list_views\.([a-z_]+)": "(.+)"$/m', (string) file_get_contents("{$wurzel}/lang/{$sprache}.yaml"), $treffer);
        $namen[$sprache] = array_combine($treffer[1], array_map(static fn (string $text): array => preg_match_all('/%[sd]/', $text, $platz) ? $platz[0] : [], $treffer[2]));
    }
    T::same($namen['de'], $namen['en'], 'gleiche Namen und Platzhalter');
    $quelle = implode('', array_map(file_get_contents(...), ["{$wurzel}/admin/list-views.php", "{$wurzel}/admin/views/partials/list-views.php", ...glob("{$wurzel}/core/Services/AdminLists/*.php")]));
    $fehlt = array_filter(array_keys($namen['de']), static fn (string $name): bool => !str_contains($quelle, "'" . preg_replace('/^order_/', '', $name) . "'"));
    T::same([], array_values($fehlt), 'kein Text ohne Verwendung');
    preg_match_all('/(?:lvT|ListRegistry::text|refuse\(\d+,|failure)\(? ?\'([a-z_]+)\'/', $quelle, $treffer);
    T::check(count($treffer[1]) > 40, 'Suche findet die Aufrufe', (string) count($treffer[1]));
    T::same([], array_values(array_diff(array_unique($treffer[1]), array_keys($namen['de']), ['order_'])), 'jeder benutzte Text ist da');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('listviews');
$pdo = $site->pdo();
const KENNWORT = 'Pruef-Kennwort-9!';
/** `bernd` ist ein zweiter Administrator, `redaktion` öffnet Einträge, `buchhaltung` Rechnungen, `autor` keine Liste. */
foreach (['bernd' => 'admin', 'redaktion' => 'editor', 'buchhaltung' => 'buchhaltung', 'autor' => 'author'] as $name => $rolle) {
    $site->createUser($name, KENNWORT, $rolle);
}
foreach (['editor' => ['edit_content_notiz', 'manage_content_notiz'], 'buchhaltung' => ['invoices.view']] as $rolle => $rechte) {
    foreach ($rechte as $recht) {
        $site->grant($rolle, $recht);
    }
}

/** Adressen und wählbare Spalten (Schlüssel => Tabellenkopf) der sieben Listen. */
const LISTEN = [
    'posts' => ['/admin/posts', ['slug' => 'Slug', 'category' => 'Kategorie', 'status' => 'Status', 'author' => 'Autor', 'updated' => 'Aktualisiert']],
    'pages' => ['/admin/pages', ['slug' => 'Slug', 'category' => 'Kategorie', 'status' => 'Status', 'author' => 'Autor', 'updated' => 'Aktualisiert']],
    'content-entries:notiz' => ['/admin/content-entries?type=notiz', ['status' => 'Status', 'author' => 'Autor', 'updated' => 'Geändert']],
    'users' => ['/admin/users', ['email' => 'E-Mail', 'role' => 'Rolle', 'groups' => 'Gruppen', 'support' => 'Support-Kontext', 'status' => 'Status', 'registered' => 'Registriert']],
    'comments' => ['/admin/comments', ['post' => 'Beitrag', 'status' => 'Status', 'date' => 'Datum']],
    'orders' => ['/admin/orders', ['customer' => 'Kunde', 'amount' => 'Betrag', 'status' => 'Status', 'payment' => 'Zahlung', 'date' => 'Datum']],
    'invoices' => ['/admin/invoices', ['date' => 'Datum', 'recipient' => 'Empfänger', 'gross' => 'Brutto', 'status' => 'Status']],
];

$jar = static function (string $konto) use ($site): string {
    static $jars = [];

    return $jars[$konto] ??= $site->login($konto, $konto === LiveSite::ADMIN_USER ? LiveSite::ADMIN_PASSWORD : KENNWORT) ?? throw new RuntimeException("Anmeldung {$konto}");
};
// Bestellungen und Rechnungen legen ihre Tabellen beim ersten Aufruf an.
foreach (['/admin/orders', '/admin/invoices'] as $adresse) {
    $site->request($adresse, $jar(LiveSite::ADMIN_USER));
}
$fill = static function (string $tabelle, int $anzahl, Closure $zeile) use ($pdo): void {
    for ($i = 1; $i <= $anzahl; $i++) {
        $werte = $zeile($i);
        $pdo->prepare("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));
    }
};
$pdo->exec("INSERT INTO cms_post_categories (id, name, slug) VALUES (71, 'Erste', 'erste'), (72, 'Zweite', 'zweite')");
if ($pdo->query("SELECT COUNT(*) FROM cms_content_types WHERE slug = 'notiz'")->fetchColumn() == 0) {
    $pdo->exec("INSERT INTO cms_content_types (slug, label, settings_json, route_prefix) VALUES ('notiz', 'Notizen', '{}', 'notizen')");
}
$typ = (int) $pdo->query("SELECT id FROM cms_content_types WHERE slug = 'notiz'")->fetchColumn();
foreach (['posts', 'pages', 'content_entries', 'comments', 'orders', 'invoices'] as $tabelle) {
    $pdo->exec("DELETE FROM cms_{$tabelle}");
}
// Viele gleiche Werte über die Seitengrenzen von 50 hinweg.
$zeit = static fn (int $i): string => sprintf('2026-01-%02d 10:00:00', 1 + intdiv($i - 1, 60));
$status = static fn (int $i): string => ['published', 'draft', 'private'][$i % 3];
$inhalt = static fn (int $i): array => ['title' => 'Titel ' . ($i % 4), 'slug' => 'eintrag-' . $i, 'content' => '', 'status' => $status($i), 'author_id' => 1 + $i % 2, 'created_at' => $zeit($i), 'updated_at' => $zeit(125 - $i)];
$fill('posts', 120, static fn (int $i): array => $inhalt($i) + ['category_id' => $i % 2 ? 71 : null]);
$fill('pages', 110, static fn (int $i): array => $inhalt($i) + ['category_id' => $i % 2 ? 71 : null]);
$fill('content_entries', 110, static fn (int $i): array => $inhalt($i) + ['content_type_id' => $typ]);
$fill('users', 110, static fn (int $i): array => ['username' => sprintf('konto%03d', $i), 'email' => "konto{$i}@example.test", 'password' => 'x', 'display_name' => 'Konto', 'role' => $i % 2 ? 'member' : 'author', 'status' => $i % 5 ? 'active' : 'inactive', 'created_at' => $zeit($i)]);
$beitrag = (int) $pdo->query('SELECT MIN(id) FROM cms_posts')->fetchColumn();
$fill('comments', 110, static fn (int $i): array => ['post_id' => $beitrag, 'author' => 'Gast', 'author_email' => "gast{$i}@example.test", 'content' => 'Kommentar ' . $i, 'status' => $i % 2 ? 'pending' : 'approved', 'post_date' => $zeit($i)]);
$fill('orders', 110, static fn (int $i): array => ['order_number' => 'B-' . $i, 'user_id' => 1, 'status' => $i % 2 ? 'pending' : 'paid', 'total_amount' => 10 * ($i % 3), 'created_at' => $zeit($i)]);
$fill('invoices', 110, static fn (int $i): array => ['invoice_number' => 'RE-' . ($i * 7 % 113), 'sequence_key' => 'x', 'sequence_number' => $i, 'issued_at' => $zeit($i), 'currency' => 'EUR', 'net_total' => 10, 'tax_total' => 0, 'gross_total' => 10 * ($i % 3), 'snapshot_json' => '{}', 'pdf_path' => '', 'pdf_sha256' => '', 'created_at' => $zeit($i)]);

/** PHP im Prozess der Installation, angemeldet als `$konto`; Ergebnis als Daten. */
$php = static function (string $konto, string $code) use ($site, $pdo): mixed {
    $nummer = (int) $pdo->query('SELECT id FROM cms_users WHERE username = ' . $pdo->quote($konto))->fetchColumn();
    $rolle = (string) $pdo->query("SELECT role FROM cms_users WHERE id = {$nummer}")->fetchColumn();
    // `use` steht nur außerhalb einer Funktion.
    preg_match_all('/^\s*use .+;$/m', $code, $importe);
    $code = str_replace($importe[0], '', $code);
    $ausgabe = $site->runPhp(implode("\n", $importe[0]) . "\nCMS\\Bootstrap::instance();\n(new ReflectionProperty(CMS\\Auth::class, 'currentUser'))->setValue(CMS\\Auth::instance(), CMS\\Database::instance()->get_row('SELECT * FROM cms_users WHERE id = {$nummer}'));\n"
        . "\$_SESSION['user_id'] = {$nummer};\n\$_SESSION['user_role'] = '{$rolle}';\n\$antwort = (static function (): mixed {\n{$code}\n})();\necho '@@' . json_encode(\$antwort, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . '@@';");
    [$davor, $json] = explode('@@', $ausgabe) + ['', ''];
    if (trim($davor) !== '' || $json === '') {
        throw new RuntimeException(mb_substr($ausgabe, 0, 2000));
    }

    return json_decode($json, true);
};

require __DIR__ . '/dienst.php';
require __DIR__ . '/seite.php';
require __DIR__ . '/browser.php';

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE|\[ERROR\]).*$/mi', $site->logs(), $zeilen);
T::same([], array_values(array_filter($zeilen[0], static fn (string $zeile): bool => !str_contains($zeile, 'RuntimeException: Plugin'))), 'keine Fehler im Protokoll');
$site->stop();
T::finish('list-views');
