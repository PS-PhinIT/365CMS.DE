<?php
/**
 * Audit 4.2.0 (AP-17, Punkt 17.1): Beim endgültigen Löschen eines Kontos gehen die Datensätze ohne Fremdschlüssel mit.
 * Läuft gegen SQLite im Speicher, ohne MariaDB. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Services\UserDataEraser;

T::run('AP-17 / 17.1: Konto-Löschung räumt Tabellen ohne Fremdschlüssel auf', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $prefix = 'cms_';
    $existing = array_slice(UserDataEraser::TABLES, 0, -1); // die letzte Tabelle fehlt absichtlich (Altinstallation)
    foreach ($existing as $table) {
        $pdo->exec("CREATE TABLE {$prefix}{$table} (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, note TEXT)");
        $pdo->exec("INSERT INTO {$prefix}{$table} (user_id, note) VALUES (7, 'weg'), (7, 'weg'), (8, 'bleibt')");
    }
    $pdo->exec("CREATE TABLE {$prefix}orders (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL)");
    $pdo->exec("INSERT INTO {$prefix}orders (user_id) VALUES (7)");

    $result = UserDataEraser::erase($pdo, $prefix, 7);

    foreach ($existing as $table) {
        T::same(2, $result[$table] ?? null, $table . ': beide Zeilen des Kontos gelöscht');
        T::same(['8'], array_map('strval', $pdo->query("SELECT user_id FROM {$prefix}{$table}")->fetchAll(PDO::FETCH_COLUMN)), $table . ': Zeilen anderer Konten bleiben');
    }
    T::check(!array_key_exists(UserDataEraser::TABLES[count(UserDataEraser::TABLES) - 1], $result), 'fehlende Tabelle bricht nicht ab und fehlt im Ergebnis');
    T::same('1', (string) $pdo->query("SELECT COUNT(*) FROM {$prefix}orders")->fetchColumn(), 'Bestellungen (Aufbewahrungspflicht) bleiben unberührt');
    T::same([], UserDataEraser::erase($pdo, $prefix, 0), 'Konto-ID 0 löscht nichts');
    T::same([], UserDataEraser::erase($pdo, "cms_'; DROP TABLE x; --", 7), 'unzulässiges Präfix löscht nichts');
});

T::run('Arbeitsfassungen (4.5.0): Konto-Löschung leert Bezüge und Bearbeiterliste, die Fassung bleibt', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    T::check(!array_key_exists('content_drafts', UserDataEraser::erase($pdo, 'cms_', 7)), 'ohne Tabelle (Update steht aus) kein Abbruch');
    $pdo->exec('CREATE TABLE cms_content_drafts (id INTEGER PRIMARY KEY, created_by INTEGER NULL, updated_by INTEGER NULL, submitted_by INTEGER NULL, editors_json TEXT NOT NULL)');
    $pdo->exec("INSERT INTO cms_content_drafts (created_by, updated_by, submitted_by, editors_json) VALUES (7, 8, 7, '[7,8,77]'), (8, 8, NULL, '[8,77]')");
    T::same(2, UserDataEraser::erase($pdo, 'cms_', 7)['content_drafts'] ?? null, 'zwei Felder geleert');
    T::same([[null, 8, null, '[8,77]'], [8, 8, null, '[8,77]']], $pdo->query('SELECT created_by, updated_by, submitted_by, editors_json FROM cms_content_drafts ORDER BY id')->fetchAll(PDO::FETCH_NUM), 'nur Konto 7 entfernt');
});

T::run('AP-17 / 17.1: UserService ruft die Bereinigung beim endgültigen Löschen auf', static function (): void {
    $source = str_replace("\r\n", "\n", (string) file_get_contents(ABSPATH . 'core/Services/UserService.php'));
    $start = strpos($source, 'public function deleteUser(');
    $hard = $start === false ? false : strpos($source, 'if ($hard_delete) {', $start);
    $erase = $hard === false ? false : strpos($source, 'UserDataEraser::erase(', $hard);
    $hook = $hard === false ? false : strpos($source, "Hooks::doAction('cms_user_deleted'", $hard);
    T::check($erase !== false && $hook !== false && $erase < $hook, 'Bereinigung läuft im Zweig „endgültig löschen“ vor dem Hook cms_user_deleted');
    $soft = $hard === false ? false : strpos($source, '} else {', (int) $hook);
    T::check($soft !== false && $erase < $soft, 'nicht im Zweig „deaktivieren“');
});

T::run('AP-17 / INFO-1: Kommentare gelöschter Konten verlieren Name, E-Mail, IP und Kontobezug, der Text bleibt', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE cms_comments (id INTEGER PRIMARY KEY, post_id INTEGER, user_id INTEGER NULL, author TEXT NOT NULL DEFAULT '', author_email TEXT NOT NULL DEFAULT '', author_ip TEXT DEFAULT '', content TEXT NOT NULL)");
    $pdo->exec("INSERT INTO cms_comments (id, post_id, user_id, author, author_email, author_ip, content) VALUES
        (1, 1, 7, 'Maria', 'maria@example.org', '203.0.113.7', 'Text Maria'),
        (2, 1, 8, 'Otto', 'otto@example.org', '203.0.113.8', 'Text Otto'),
        (3, 1, NULL, 'Gast Maria', 'Maria@Example.org', '203.0.113.9', 'Gasttext'),
        (4, 1, 9, 'Andere', 'maria@example.org', '203.0.113.10', 'Konto 9 mit gleicher Adresse'),
        (5, 1, NULL, 'Gast Otto', 'otto@example.org', '203.0.113.11', 'Gast Otto')");

    T::same(1, UserDataEraser::anonymizeComments($pdo, 'cms_', 7), 'nur das Konto: ein Kommentar geändert');
    $row = $pdo->query('SELECT user_id, author, author_email, author_ip, content FROM cms_comments WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    T::same([null, UserDataEraser::COMMENT_AUTHOR_PLACEHOLDER, '', '', 'Text Maria'], array_values($row), 'Kommentar des Kontos: Bezug, Name, E-Mail und IP entfernt, Text bleibt');
    T::same('Gast Maria', (string) $pdo->query('SELECT author FROM cms_comments WHERE id = 3')->fetchColumn(), 'ohne Adresse bleiben Gast-Kommentare unberührt');

    T::same(1, UserDataEraser::anonymizeComments($pdo, 'cms_', 0, 'maria@example.org'), 'Antrag nur mit Adresse: Gast-Kommentar mit derselben Adresse (Groß-/Kleinschreibung egal)');
    T::same(UserDataEraser::COMMENT_AUTHOR_PLACEHOLDER, (string) $pdo->query('SELECT author FROM cms_comments WHERE id = 3')->fetchColumn(), 'Gast-Kommentar anonymisiert');
    T::same(['9', 'Andere', 'maria@example.org'], array_map('strval', array_values($pdo->query('SELECT user_id, author, author_email FROM cms_comments WHERE id = 4')->fetch(PDO::FETCH_ASSOC))), 'Kommentar eines anderen Kontos mit gleicher Adresse bleibt');
    T::same(['Otto', 'Gast Otto'], $pdo->query('SELECT author FROM cms_comments WHERE id IN (2, 5) ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'fremde Kommentare bleiben');
    T::same(0, UserDataEraser::anonymizeComments($pdo, 'cms_', 0, 'keine-adresse'), 'ungültige Adresse ohne Konto ändert nichts');
    T::same(0, UserDataEraser::anonymizeComments($pdo, "cms_'; --", 8), 'unzulässiges Präfix ändert nichts');
    T::same(-1, UserDataEraser::anonymizeComments($pdo, 'fehlt_', 8), 'fehlende Tabelle: -1 statt Ausnahme');
    T::same(5, (int) $pdo->query('SELECT COUNT(*) FROM cms_comments')->fetchColumn(), 'keine Zeile gelöscht');

    $user = str_replace("\r\n", "\n", (string) file_get_contents(ABSPATH . 'core/Services/UserService.php'));
    $hard = strpos($user, 'if ($hard_delete) {');
    $anon = $hard === false ? false : strpos($user, 'UserDataEraser::anonymizeComments(', $hard);
    $soft = $hard === false ? false : strpos($user, '} else {', (int) strpos($user, "Hooks::doAction('cms_user_deleted'", $hard));
    T::check($anon !== false && $soft !== false && $anon < $soft, 'UserService: Anonymisierung im Zweig „endgültig löschen“');
    $module = (string) file_get_contents(ABSPATH . 'admin/modules/legal/DeletionRequestsModule.php');
    T::check(preg_match('/UserDataEraser::anonymizeComments\(\$this->db->getPdo\(\), \$this->prefix, \(int\) \(\$request->user_id \?\? 0\), \$matchEmail\)/', $module) === 1, 'Löschantrag: Konto und geprüfte Adresse');
});
