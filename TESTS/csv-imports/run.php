<?php
/**
 * CSV-Importe (Audit 4.2, AP-20.2 und NEW-AP20-1/-2, 4.3.4): Zeichensätze (UTF-8 mit/ohne BOM, UTF-16 mit BOM,
 * Windows-1252), Excel-Zeile `sep=`, Dubletten und Wiederholbarkeit der Importe für Weiterleitungen, SEO-Metadaten,
 * Newsletter-Empfänger und Wissensdatenbank-Pakete; dazu Weiterleitungen mit Umlauten in Quelle und Ziel.
 *
 * Die Prüfungen von `CsvExchange` laufen ohne Datenbank. Die übrigen Abschnitte brauchen MariaDB/MySQL
 * (`CMS_TEST_DB_HOST`, `CMS_TEST_DB_USER`, `CMS_TEST_DB_PASS`); ohne diese Variablen werden sie übersprungen.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/csv-imports/run.php [-v]
 */

declare(strict_types=1);

$siteDir = sys_get_temp_dir() . '/cms-csv-imports-' . getmypid();
@mkdir($siteDir . '/logs', 0775, true);
@mkdir($siteDir . '/uploads', 0775, true);
@mkdir($siteDir . '/kb-csv', 0775, true);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', $siteDir . '/logs/');
define('SITE_URL', 'https://cms.example.test');
define('UPLOAD_PATH', $siteDir . '/uploads/');
define('UPLOAD_URL', '/uploads');
ini_set('error_log', $siteDir . '/logs/php.log');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
require_once ABSPATH . 'includes/functions/translation.php';
require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/MariaDbTestDatabase.php';

register_shutdown_function(static function () use ($siteDir): void {
    if (!is_dir($siteDir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($siteDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($siteDir);
});

use CMS\Database;
use CMS\SchemaManager;
use CMS\Services\CsvExchange;
use CMS\Services\Knowledgebase\Service\StandardPackages;
use CMS\Services\RedirectService;
use CMS\Services\SEO\PostSeoMetaCsvService;
use CMS\Services\SEO\SeoMetaRepository;

T::$verbose = in_array('-v', $argv ?? [], true);
T::installErrorGuard();

const CSVI_ALIASES = ['source_path' => ['quelle'], 'target_url' => ['ziel'], 'notes' => ['notiz']];

/** UTF-8-Text als Windows-1252 (Excel „CSV (Trennzeichen-getrennt)“). */
function csviLatin1(string $utf8): string
{
    return mb_convert_encoding($utf8, 'Windows-1252', 'UTF-8');
}

T::run('CsvExchange: Zeichensätze und Excel-Zeile sep= (AP-20.2-a)', static function (): void {
    $expected = [2 => ['source_path' => '/über', 'target_url' => '/ziel', 'notes' => 'Grüße €']];
    $utf8 = "source_path;target_url;notes\n/über;/ziel;Grüße €\n";
    $tab = "source_path\ttarget_url\tnotes\r\n/über\t/ziel\tGrüße €\r\n";
    $cases = [
        'UTF-8' => $utf8,
        'UTF-8 mit BOM' => "\xEF\xBB\xBF" . $utf8,
        'Windows-1252' => csviLatin1($utf8),
        'UTF-16LE mit BOM (Excel „Unicode-Text“)' => "\xFF\xFE" . mb_convert_encoding($tab, 'UTF-16LE', 'UTF-8'),
        'UTF-16BE mit BOM' => "\xFE\xFF" . mb_convert_encoding($tab, 'UTF-16BE', 'UTF-8'),
        'Excel-Zeile sep=;' => "sep=;\n" . $utf8,
        'Excel-Zeile sep=, mit Kommas in der Kopfzeile' => "sep=,\r\nsource_path,target_url,notes\r\n/über,/ziel,Grüße €\r\n",
        'Excel-Zeile sep= vor Windows-1252' => csviLatin1("SEP=;\r\n" . $utf8),
    ];
    foreach ($cases as $label => $content) {
        try {
            T::same($expected, CsvExchange::parse($content, CSVI_ALIASES, ['source_path', 'target_url'], 10), $label);
        } catch (\InvalidArgumentException $e) {
            T::check(false, $label, $e->getMessage());
        }
    }

    T::same("a;b\n", CsvExchange::toUtf8("\xEF\xBB\xBFa;b\n"), 'toUtf8(): BOM wird entfernt');
    T::same('Grüße', CsvExchange::toUtf8(csviLatin1('Grüße')), 'toUtf8(): Windows-1252 wird umgewandelt');
    $thrown = false;
    try {
        CsvExchange::toUtf8("\xFF\xFEa");
    } catch (\InvalidArgumentException) {
        $thrown = true;
    }
    T::check($thrown, 'toUtf8(): abgeschnittenes UTF-16 wird mit Meldung abgewiesen');

    $content = "sep=;\nx";
    T::same(';', CsvExchange::stripSeparatorLine($content), 'stripSeparatorLine() liefert das Trennzeichen');
    T::same('x', $content, 'stripSeparatorLine() entfernt die Zeile');
    $content = "separator;x\n";
    T::same(null, CsvExchange::stripSeparatorLine($content), 'normale Kopfzeile bleibt stehen');
});

if (!MariaDbTestDatabase::configured()) {
    T::info('Datenbank-Abschnitte ' . MariaDbTestDatabase::skipNotice());
    T::finish();
}

$db = MariaDbTestDatabase::create();
$pdo = $db->getPdo();
foreach (SchemaManager::getSchemaQueries('cms_', 'utf8mb4') as $sql) {
    $pdo->exec($sql);
}
(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db);
$seoRepository = (new ReflectionClass(SeoMetaRepository::class))->newInstanceWithoutConstructor();
(function () use ($db): void {
    $this->db = $db;
    $this->prefix = 'cms_';
    $this->ensureSeoMetaTable();
})->call($seoRepository);
// redirect_rules legt der Service selbst an (runSchemaOnce mit Merker in CMS/cache); für die frische Datenbank direkt.
RedirectService::getInstance()->ensureTables();

/** @return array<string, array<string, mixed>> Regeln nach Quelle */
function csviRules(PDO $pdo): array
{
    $rules = [];
    foreach ($pdo->query('SELECT source_path, target_url, redirect_type, is_active, notes FROM cms_redirect_rules ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rules[(string) $row['source_path']] = $row;
    }

    return $rules;
}

T::run('Weiterleitungen: Windows-1252-Import ist wiederholbar (AP-20.2-a)', static function () use ($pdo): void {
    $svc = RedirectService::getInstance();
    $csv = csviLatin1("redirect_id;source_path;site_scope;target_url;redirect_type;is_active;notes\n"
        . ";/über-uns;;/ueber;301;ja;Umzug Größe\n"
        . ";/Straße;;/strasse;302;1;\n"
        . ";/über-uns;;/ueber;301;ja;Umzug Größe\n"
        . ";/a b;;/b;301;1;x\n");

    $first = $svc->importRedirectsFromCsv($csv);
    T::same(['created' => 3, 'updated' => 0, 'unchanged' => 1, 'skipped' => 0, 'failed' => 0], $first['summary'], 'Lauf 1: 3 angelegt, Dublette unverändert');
    $rules = csviRules($pdo);
    T::same('Umzug Größe', $rules['/über-uns']['notes'] ?? null, 'Umlaute aus Windows-1252 korrekt gespeichert');
    T::same(RedirectService::CSV_IMPORT_DEFAULT_NOTE, $rules['/Straße']['notes'] ?? null, 'leere Notiz: Standardnotiz');

    $second = $svc->importRedirectsFromCsv($csv);
    T::same(['created' => 0, 'updated' => 0, 'unchanged' => 4, 'skipped' => 0, 'failed' => 0], $second['summary'], 'Lauf 2 mit derselben Datei: alles unverändert');
    T::same(RedirectService::CSV_IMPORT_DEFAULT_NOTE, csviRules($pdo)['/Straße']['notes'] ?? null, 'Lauf 2: Standardnotiz bleibt stehen');

    $utf16 = "\xFF\xFE" . mb_convert_encoding("source_path\ttarget_url\tnotes\r\n/über-uns\t/ueber\tUmzug Größe\r\n", 'UTF-16LE', 'UTF-8');
    T::same(['created' => 0, 'updated' => 0, 'unchanged' => 1, 'skipped' => 0, 'failed' => 0], $svc->importRedirectsFromCsv($utf16)['summary'], 'UTF-16 (Excel „Unicode-Text“) wird gelesen');

    // Eine eigene Notiz löscht eine leere Zelle weiterhin (bisheriges Verhalten, nur die Standardnotiz bleibt).
    $svc->importRedirectsFromCsv("source_path;target_url;notes\n/eigene;/ziel;Meine Notiz\n");
    $result = $svc->importRedirectsFromCsv("source_path;target_url;notes\n/eigene;/ziel;\n");
    T::same(1, $result['summary']['updated'], 'eigene Notiz + leere Zelle: aktualisiert');
    T::same('', csviRules($pdo)['/eigene']['notes'] ?? null, 'eigene Notiz wird durch eine leere Zelle geleert');
});

T::run('Weiterleitungen: Quellen mit Umlauten und Leerzeichen greifen auch prozentkodiert (NEW-AP20-1)', static function () use ($pdo): void {
    $svc = RedirectService::getInstance();
    $pdo->exec("INSERT INTO cms_redirect_rules (source_path, site_scope, target_url, redirect_type, is_active, notes) VALUES ('/%C3%A4', '', '/ae', 301, 1, '')");
    $cases = [
        '/über-uns' => '/ueber',
        '/%C3%BCber-uns' => '/ueber',
        '/%c3%bcber-uns' => '/ueber',
        '/a b' => '/b',
        '/a%20b' => '/b',
        '/Stra%C3%9Fe' => '/strasse',
        '/%C3%A4' => '/ae',
        '/%c3%a4' => '/ae',
    ];
    foreach ($cases as $path => $target) {
        T::same($target, $svc->findRedirect($path, 'cms.example.test')['target_url'] ?? null, 'findRedirect(' . $path . ')');
    }
    T::same(null, $svc->findRedirect('/%FF%FE', 'cms.example.test'), 'ungültiges UTF-8 nach Dekodierung: keine Regel, kein Fehler');
    T::same(null, $svc->findRedirect('/a%00b', 'cms.example.test'), 'Steuerzeichen nach Dekodierung: keine Regel, kein Fehler');
});

T::run('Weiterleitungen: absolute Ziele mit Umlauten und IDN-Host (NEW-AP20-2)', static function () use ($pdo): void {
    $svc = RedirectService::getInstance();
    $form = static fn (string $source, string $target): array => $svc->saveRedirect([
        'source_path' => $source, 'target_kind' => 'manual', 'target_url_manual' => $target, 'redirect_type' => '301', 'is_active' => '1',
    ]);

    T::check(!empty($form('/formular-umlaut', 'https://example.org/über?q=ä')['success']), 'Formular: Ziel mit Umlauten wird angenommen');
    T::same('https://example.org/%C3%BCber?q=%C3%A4', csviRules($pdo)['/formular-umlaut']['target_url'] ?? null, 'Formular: Ziel kodiert, Query bleibt');
    T::check(!empty($form('/formular-idn', 'https://bücher.example/')['success']), 'Formular: IDN-Host wird angenommen');
    T::same('https://xn--bcher-kva.example/', csviRules($pdo)['/formular-idn']['target_url'] ?? null, 'Formular: IDN-Host als Punycode');

    $invalid = $form('/formular-kaputt', 'https://');
    T::check(empty($invalid['success']), 'Formular: „https://“ ohne Host wird abgewiesen');
    T::same('Die Ziel-URL ist ungültig.', $invalid['error'] ?? null, 'Formular: Meldung „ungültig“');
    T::check(!isset(csviRules($pdo)['/formular-kaputt']), 'Formular: keine Regel angelegt');

    $result = $svc->importRedirectsFromCsv(csviLatin1("source_path;target_url\n/csv-umlaut;https://example.org/ä?x=1&y=ü\n/csv-kaputt;https://\n"));
    T::same(['created' => 1, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 1], $result['summary'], 'CSV: gültiges Ziel angelegt, ungültiges als Fehler');
    $rules = csviRules($pdo);
    T::same('https://example.org/%C3%A4?x=1&y=%C3%BC', $rules['/csv-umlaut']['target_url'] ?? null, 'CSV: Ziel kodiert statt „/https://…“');
    T::check(!isset($rules['/csv-kaputt']), 'CSV: kein lokaler Pfad „/https:“ gespeichert');
    T::same(0, count(array_filter($rules, static fn (array $rule): bool => str_starts_with((string) $rule['target_url'], '/http'))), 'keine Regel mit Ziel „/http…“');
});

T::run('SEO-Metadaten: Windows-1252 und Wiederholung (AP-20.2-a, Absicherung)', static function () use ($pdo): void {
    $pdo->exec("INSERT INTO cms_posts (title, slug, content, status, author_id, created_at, updated_at) VALUES ('Größe', 'groesse', '', 'published', 1, NOW(), NOW()), ('Zwei', 'zwei', '', 'draft', 1, NOW(), NOW())");
    $svc = PostSeoMetaCsvService::getInstance();
    $csv = csviLatin1("slug;meta_title;meta_description;focus_keyphrase\ngroesse;Größe – Titel €;Beschreibung mit „Anführungszeichen“ … und ß;Größe\nzwei;=SUMME(1);-x;@y\n");

    T::same(['updated' => 2, 'unchanged' => 0, 'failed' => 0], $svc->importFromCsv($csv)['summary'] ?? null, 'Lauf 1: 2 aktualisiert');
    T::same(['updated' => 0, 'unchanged' => 2, 'failed' => 0], $svc->importFromCsv($csv)['summary'] ?? null, 'Lauf 2: 2 unverändert');
    $row = $pdo->query("SELECT meta_title, meta_description FROM cms_posts WHERE slug = 'groesse'")->fetch(PDO::FETCH_ASSOC);
    T::same(['meta_title' => 'Größe – Titel €', 'meta_description' => 'Beschreibung mit „Anführungszeichen“ … und ß'], $row, 'Werte korrekt in UTF-8');
    T::same('=SUMME(1)', $pdo->query("SELECT meta_title FROM cms_posts WHERE slug = 'zwei'")->fetchColumn(), 'Formel-ähnlicher Wert unverändert');
});

T::run('Newsletter-Empfänger: Zeichensätze, Zeilentrennung, Obergrenze, Wiederholung (AP-20.2-b)', static function () use ($pdo): void {
    require_once ABSPATH . 'admin/modules/newsletter/NewsletterModule.php';
    $module = new NewsletterModule();
    $import = new ReflectionMethod($module, 'importSubscribers');
    $run = static fn (string $csv): array => $import->invoke($module, ['csv' => $csv, 'consent_confirmed' => '1', 'import_status' => 'active']);
    $name = static fn (string $email): array => (array) $pdo->query('SELECT first_name, last_name FROM cms_newsletter_subscribers WHERE email = ' . $pdo->quote($email))->fetch(PDO::FETCH_ASSOC);
    $count = static fn (string $like): int => (int) $pdo->query('SELECT COUNT(*) FROM cms_newsletter_subscribers WHERE email LIKE ' . $pdo->quote($like))->fetchColumn();

    $latin1 = csviLatin1("email;first_name;last_name;segment\nanna@example.org;Jürgen;Müller;\nANNA@example.org;Doppelt;X;\n");
    $result = $run($latin1);
    T::check(!empty($result['success']), 'Windows-1252: Import erfolgreich', (string) ($result['error'] ?? ''));
    T::same(['first_name' => 'Jürgen', 'last_name' => 'Müller'], $name('anna@example.org'), 'Windows-1252: Umlaute in Vor- und Nachname');

    $result = $run("email;first_name;last_name\nbob@example.org;Zoë;Ångström\nola@example.org;Ola;Nordmann\nkasia@example.org;Kasia;Wąsowska\n");
    T::same(sprintf((string) __('newsletter.admin.import_done'), 3, 0, 0), $result['message'] ?? null, 'Å und ą (Byte 0x85) trennen keine Zeilen: 3 neu, 0 ungültig');
    T::same(['first_name' => 'Zoë', 'last_name' => 'Ångström'], $name('bob@example.org'), 'Nachname „Ångström“ vollständig');
    T::same(['first_name' => 'Kasia', 'last_name' => 'Wąsowska'], $name('kasia@example.org'), 'Nachname „Wąsowska“ vollständig');

    $result = $run("sep=;\r\nemail;first_name\r\ncarl@example.org;Carl\r\n");
    T::same(sprintf((string) __('newsletter.admin.import_done'), 1, 0, 0), $result['message'] ?? null, 'Excel-Zeile sep= zählt nicht als ungültig');

    $result = $run($latin1);
    T::same(sprintf((string) __('newsletter.admin.import_done'), 0, 2, 0), $result['message'] ?? null, 'zweiter Lauf: 0 neu');

    $big = "email\n";
    for ($i = 0; $i <= NewsletterModule::IMPORT_MAX_ROWS; $i++) {
        $big .= "u{$i}@example.net\n";
    }
    $result = $run($big);
    T::check(empty($result['success']), 'mehr als 20.000 Zeilen: abgewiesen');
    T::same(sprintf((string) __('newsletter.error.import_too_many_rows'), NewsletterModule::IMPORT_MAX_ROWS), $result['error'] ?? null, 'mehr als 20.000 Zeilen: Meldung statt stillem Kürzen');
    T::same(0, $count('u%@example.net'), 'mehr als 20.000 Zeilen: nichts angelegt');

    $exact = "email\n";
    for ($i = 0; $i < 3; $i++) {
        $exact .= "w{$i}@example.net\n";
    }
    T::check(!empty($run($exact)['success']), 'Kopfzeile zählt nicht zur Obergrenze (Gegenprobe mit kleiner Datei)');
});

T::run('Newsletter-Empfänger: Export unverändert wieder importierbar, Zuordnung über die Kopfzeile (CSV-01)', static function () use ($pdo): void {
    require_once ABSPATH . 'admin/modules/newsletter/NewsletterModule.php';
    $module = new NewsletterModule();
    $import = new ReflectionMethod($module, 'importSubscribers');
    $run = static fn (string $csv, string $mode = 'active'): array => $import->invoke($module, ['csv' => $csv, 'consent_confirmed' => '1', 'import_status' => $mode, 'segment' => 'general']);
    $rows = static fn (): array => $pdo->query("SELECT email, first_name, status, segment_slug, locale FROM cms_newsletter_subscribers WHERE email LIKE '%@csv01.test' ORDER BY email")->fetchAll(PDO::FETCH_ASSOC);

    // Versand abfangen (Bestätigungsmail für unbestätigte Zeilen), statt sendmail aufzurufen.
    $mails = new ArrayObject();
    $mailer = new class ($mails) extends \CMS\Services\MailService {
        public function __construct(private ArrayObject $mails)
        {
        }

        public function sendDetailed(string $to, string $subject, string $htmlBody, array $headers = []): array
        {
            $this->mails[] = $to;

            return ['success' => true];
        }
    };
    $mailInstance = new ReflectionProperty(\CMS\Services\MailService::class, 'instance');
    $previousMailer = $mailInstance->getValue();
    $mailInstance->setValue(null, $mailer);
    $pdo->exec("INSERT INTO cms_newsletter_settings (setting_key, setting_value) VALUES ('segments', 'general|Allgemein\nnews|Neuigkeiten\nangebote|Angebote') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    \CMS\Services\Newsletter\NewsletterSettings::reset();
    $repo = \CMS\Services\Newsletter\NewsletterRepository::instance();
    foreach ([
        ['a@csv01.test', 'Anna', 'active', 'news', 'de'],
        ['b@csv01.test', 'Ben', 'active', 'angebote', 'en'],
        ['c@csv01.test', 'Cem', 'unsubscribed', 'angebote', 'de'],
        ['d@csv01.test', 'Dora', 'bounced', 'news', 'de'],
        ['e@csv01.test', '=Eva', 'pending', 'news', 'en'],
    ] as [$email, $first, $status, $segment, $locale]) {
        T::check(!empty($repo->saveSubscriber(['email' => $email, 'first_name' => $first, 'last_name' => 'Muster', 'status' => $status, 'segment_slug' => $segment, 'locale' => $locale, 'source' => 'admin'])['success']), 'Testabonnent ' . $email);
    }
    $before = $rows();

    // Export wie exportSubscribers() (UTF-8 mit BOM, Kopf EXPORT_COLUMNS, Zellen exportCells()), alle Status.
    $out = fopen('php://memory', 'w+b');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, NewsletterModule::EXPORT_COLUMNS, ';', '"', '');
    foreach ($repo->listSubscribers(['search' => 'csv01.test'], 0, 5000) as $row) {
        fputcsv($out, NewsletterModule::exportCells($row), ';', '"', '');
    }
    rewind($out);
    $export = (string) stream_get_contents($out);
    fclose($out);
    T::check(str_contains($export, "email;first_name;last_name;status;segment;language;") && str_contains($export, "\t=Eva"), 'Export: Kopfzeile mit Status in Spalte 4, Formel-Schutz aktiv');

    // In eine leere Installation einlesen (Formular: „aktiv“).
    $pdo->exec("DELETE FROM cms_newsletter_subscribers WHERE email LIKE '%@csv01.test'");
    $result = $run($export);
    T::same(sprintf((string) __('newsletter.admin.import_done'), 5, 0, 0), $result['message'] ?? null, '5 neu, 0 übersprungen, Kopfzeile nicht als ungültig gezählt');
    T::same($before, $rows(), 'jeder Abonnent behält Thema, Sprache, Vorname und Status (abgemeldet und unzustellbar werden nicht reaktiviert)');
    T::same(['e@csv01.test'], $mails->getArrayCopy(), 'Bestätigungsmail nur an die unbestätigte Adresse, keine an abgemeldete oder unzustellbare');

    // Formular „unbestätigt“: aktive Zeilen der Datei werden unbestätigt, abgemeldete bleiben abgemeldet.
    $pdo->exec("DELETE FROM cms_newsletter_subscribers WHERE email LIKE '%@csv01.test'");
    $run($export, 'pending');
    T::same(['a@csv01.test' => 'pending', 'b@csv01.test' => 'pending', 'c@csv01.test' => 'unsubscribed', 'd@csv01.test' => 'bounced', 'e@csv01.test' => 'pending'], array_column($rows(), 'status', 'email'), 'Formular „unbestätigt“: aktive Zeilen werden unbestätigt, Abmeldungen bleiben');

    // Andere Reihenfolge und deutsche Spaltennamen; ohne Kopfzeile die bisherige Reihenfolge E-Mail;Vorname;Nachname;Thema.
    $pdo->exec("DELETE FROM cms_newsletter_subscribers WHERE email LIKE '%@csv01.test'");
    $run("Vorname;Thema;E-Mail;Sprache\nFrank;angebote;f@csv01.test;en\n");
    $run("g@csv01.test;Gina;Muster;news\n");
    T::same([
        ['email' => 'f@csv01.test', 'first_name' => 'Frank', 'status' => 'active', 'segment_slug' => 'angebote', 'locale' => 'en'],
        ['email' => 'g@csv01.test', 'first_name' => 'Gina', 'status' => 'active', 'segment_slug' => 'news', 'locale' => 'de'],
    ], $rows(), 'Kopfzeile in anderer Reihenfolge und ohne Kopfzeile');
    T::same(['email', 'first_name', 'last_name', 'status', 'segment', 'language'], array_values(NewsletterModule::importColumns(NewsletterModule::EXPORT_COLUMNS)), 'jede Exportspalte mit Bedeutung für den Import wird erkannt');
    T::same(null, NewsletterModule::importColumns(['x@example.org', 'Max']), 'Datenzeile ist keine Kopfzeile');
    T::same(null, NewsletterModule::importColumns(['Max', 'Muster', 'news']), 'Zeile ohne E-Mail-Spalte ist keine Kopfzeile');
    $pdo->exec("DELETE FROM cms_newsletter_subscribers WHERE email LIKE '%@csv01.test'");
    $mailInstance->setValue(null, $previousMailer);
});

T::run('Wissensdatenbank-Pakete: Windows-1252, Dubletten, Wiederholung (AP-20.2-c)', static function () use ($pdo, $siteDir): void {
    $dir = $siteDir . '/kb-csv';
    file_put_contents($dir . '/Latin_Glossar.csv', csviLatin1(
        "Titel;Priorität;Kurzbeschreibung;Synonyme;Langbeschreibung\r\n"
        . "Größenänderung;5;Änderung der Größe;Skalierung, Größe ändern;Ändert die Größe – schnell.\r\n"
        . "Übersicht2;7;Kurz;;Erster Text\r\n"
        . "Übersicht2;8;Doppelt;;Zweiter Text\r\n"
    ));
    $packages = StandardPackages::instance();
    (new ReflectionProperty(StandardPackages::class, 'csvDirectoryOverride'))->setValue($packages, $dir);
    try {
        $keys = array_column($packages->getPackages(), 'key', 'file_name');
        $key = (string) ($keys['Latin_Glossar.csv'] ?? '');
        T::check($key !== '', 'Paket aus dem Testverzeichnis gefunden');

        $first = $packages->importPackage($key);
        T::check(!empty($first['success']), 'Lauf 1 erfolgreich', (string) ($first['error'] ?? ''));
        T::check(str_contains((string) ($first['message'] ?? ''), sprintf((string) __('knowledgebase.admin.import_duplicates'), 1)), 'Meldung nennt 1 übersprungene Dublette', (string) ($first['message'] ?? ''));

        $row = $pdo->query("SELECT title, slug, priority, excerpt, synonyms, content FROM cms_kb_entries WHERE title LIKE 'Gr%'")->fetch(PDO::FETCH_ASSOC) ?: [];
        T::same('Größenänderung', $row['title'] ?? null, 'Titel in UTF-8');
        T::same('größenänderung', $row['slug'] ?? null, 'Slug mit Umlauten');
        T::same(5, (int) ($row['priority'] ?? 0), 'Spalte „Priorität“ erkannt');
        T::check(str_contains((string) ($row['content'] ?? ''), 'Ändert die Größe – schnell.'), 'Inhalt nicht leer und korrekt', (string) ($row['content'] ?? ''));
        T::check(str_contains((string) ($row['synonyms'] ?? ''), 'Größe ändern'), 'Synonyme in UTF-8');

        $duplicates = static fn (): array => $pdo->query("SELECT slug, excerpt, priority FROM cms_kb_entries WHERE slug LIKE 'übersicht2%' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        T::same([['slug' => 'übersicht2', 'excerpt' => 'Kurz', 'priority' => 7]], $duplicates(), 'Dublette: nur die erste Zeile, kein „-2“-Eintrag');

        $second = $packages->importPackage($key);
        T::check(!empty($second['success']), 'Lauf 2 erfolgreich');
        T::same([['slug' => 'übersicht2', 'excerpt' => 'Kurz', 'priority' => 7]], $duplicates(), 'Lauf 2: erster Eintrag nicht von der letzten Dublette überschrieben');
        T::same(2, (int) $pdo->query('SELECT COUNT(*) FROM cms_kb_entries')->fetchColumn(), 'Lauf 2: keine weiteren Einträge');

        // Vorlage mit BOM und Anführungszeichen (Spaltenübersicht im Import-Tab) bleibt lesbar.
        file_put_contents($dir . '/' . StandardPackages::TEMPLATE_FILE_NAME, "\xEF\xBB\xBF\"Titel\";\"Priorität\"\r\n\"A\";\"1\"\r\n");
        T::same(['Titel', 'Priorität'], $packages->templateColumns(), 'Spalten der Vorlage (UTF-8 mit BOM)');
        file_put_contents($dir . '/' . StandardPackages::TEMPLATE_FILE_NAME, csviLatin1("Titel;Priorität\r\nA;1\r\n"));
        T::same(['Titel', 'Priorität'], $packages->templateColumns(), 'Spalten der Vorlage (Windows-1252)');
    } finally {
        (new ReflectionProperty(StandardPackages::class, 'csvDirectoryOverride'))->setValue($packages, null);
    }
});

T::finish();
