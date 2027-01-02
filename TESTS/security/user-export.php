<?php
/**
 * Audit 4.2.0 (AP-17, Punkt 17.1): Die Selbstauskunft (`/member/privacy`) enthält auch die Kern-Tabellen ohne eigenen
 * Hook (Kommentare, Favoriten, Benachrichtigungen, Nachrichten, Bestellungen, Abos, Feed-Abos, Gruppen, SSO, Passkeys,
 * Sitzungen), nur die Daten des Kontos und keine Geheimnisse. Läuft gegen SQLite im Speicher, ohne MariaDB.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Services\UserDataExporter;

T::run('AP-17 / 17.1: Selbstauskunft sammelt die Kern-Tabellen des Kontos ohne Geheimnisse', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $prefix = 'cms_';
    // Geheime bzw. technische Spalten, die in der Tabelle stehen, aber nicht in die Auskunft gehören
    $secret = ['sessions' => ['id', 'payload'], 'passkey_credentials' => ['credential_id', 'public_key'], 'orders' => ['payment_ref', 'provider_checkout_id'],
        'user_subscriptions' => ['provider_subscription_id']];
    $missing = 'user_group_members'; // fehlt absichtlich (Altinstallation)
    // 4.5.1: content_notes liefert zwei Abschnitte (eigene Notizen, zugewiesene Aufgaben), die Tabelle entsteht einmal mit allen Spalten.
    $columnsOf = [];
    foreach (UserDataExporter::SECTIONS as [$table, $columns]) {
        $columnsOf[$table] = array_merge($columnsOf[$table] ?? [], $columns);
    }

    foreach (UserDataExporter::SECTIONS as [$table, $columns, $userCondition, $emailCondition, $order]) {
        if ($table === $missing || !isset($columnsOf[$table])) {
            continue;
        }
        $columns = $columnsOf[$table];
        unset($columnsOf[$table]);
        $extra = $secret[$table] ?? [];
        $owner = ['user_id'];
        if ($table === 'messages') {
            $owner = ['sender_id', 'recipient_id'];
        } elseif ($table === 'api_clients') {
            $owner = ['created_by'];
        } elseif ($table === 'content_drafts') {
            $owner = ['created_by', 'updated_by', 'submitted_by'];
            $extra = ['title', 'editors_json'];
        } elseif ($table === 'downloads_items') {
            $owner = ['created_by', 'updated_by', 'trashed_by'];
        } elseif ($table === 'downloads_versions') {
            $owner = ['created_by'];
        } elseif ($table === 'downloads_images') {
            $owner = ['created_by'];
            $extra = ['path'];
        } elseif ($table === 'downloads_sources') {
            $owner = ['created_by', 'publish_confirmed_by'];
            $extra = ['settings_json', 'repo_json'];
        } elseif ($table === 'downloads_source_runs') {
            $extra = ['details_json'];
        } elseif ($table === 'content_notes') {
            $owner = ['author_id', 'assignee_id'];
            $extra = ['excerpt'];
        } elseif ($table === 'content_approval_runs') {
            $owner = ['author_id', 'submitted_by'];
            $extra = ['editors_json'];
        } elseif ($table === 'content_releases') {
            $owner = ['created_by', 'scheduled_by', 'published_by', 'reverted_by'];
            $extra = ['last_error'];
        } elseif ($table === 'upload_invitations') {
            $owner = ['created_by'];
            $extra = ['token_hash', 'email'];
        } elseif ($table === 'view_as_sessions') {
            $owner = ['admin_id'];
            $extra = ['reason', 'admin_name', 'target_id'];
        } elseif ($table === 'upload_submissions') {
            $extra = ['consent_text_hash'];
        }
        $all = array_values(array_unique(array_merge(['id'], $columns, $extra, $owner, [$order])));
        $pdo->exec("CREATE TABLE {$prefix}{$table} (" . implode(', ', array_map(static fn (string $c): string => $c === 'id' ? 'id INTEGER PRIMARY KEY' : $c . ' TEXT', $all)) . ')');
        $insert = $pdo->prepare("INSERT INTO {$prefix}{$table} (" . implode(', ', $all) . ') VALUES (' . implode(', ', array_fill(0, count($all), '?')) . ')');
        // Zeilen: Konto 7 (zweimal), Konto 8, Gast mit der Adresse von Konto 7, Gast mit fremder Adresse
        foreach ([[7, 'eigen@example.test'], [7, 'eigen@example.test'], [8, 'fremd@example.test'], [null, 'eigen@example.test'], [null, 'gast@example.test']] as $i => [$user, $mail]) {
            $values = [];
            foreach ($all as $column) {
                $values[] = match (true) {
                    $column === 'id' => $i + 1,
                    in_array($column, $owner, true) => $user,
                    in_array($column, ['email', 'customer_email', 'author_email'], true) => $mail,
                    in_array($column, $extra, true) => 'GEHEIM-' . $column,
                    default => $column === $order ? (string) ($i + 1) : 'wert-' . ($user ?? 'gast'),
                };
            }
            $insert->execute($values);
        }
    }

    $export = UserDataExporter::collect($pdo, $prefix, 7);
    $json = (string) json_encode($export);
    foreach (UserDataExporter::SECTIONS as $section => [$table]) {
        if ($table === $missing) {
            T::check(!array_key_exists($section, $export), $section . ': fehlende Tabelle bricht nicht ab und fehlt');
            continue;
        }
        T::same(2, count($export[$section] ?? []), $section . ': beide Zeilen des Kontos, keine fremden');
    }
    T::check(!str_contains($json, 'GEHEIM-'), 'keine Sitzungs-ID, kein Sitzungsinhalt, keine Passkey-Schlüssel, keine Anbieter-Kennungen');
    T::check(!str_contains($json, 'wert-8') && !str_contains($json, 'fremd@example.test'), 'keine Daten anderer Konten');

    $withEmail = UserDataExporter::collect($pdo, $prefix, 7, 'eigen@example.test');
    T::same(3, count($withEmail['comments'] ?? []), 'Kommentare: mit bestätigter Adresse auch Gast-Kommentare dieser Adresse');
    T::same(3, count($withEmail['orders'] ?? []), 'Bestellungen: mit bestätigter Adresse auch Gast-Bestellungen dieser Adresse');
    T::same(2, count($withEmail['favorites'] ?? []), 'Favoriten: nur über das Konto');
    T::check(!str_contains((string) json_encode($withEmail), 'gast@example.test'), 'fremde Gast-Adressen bleiben draußen');

    $limited = UserDataExporter::collect($pdo, $prefix, 7, '', 1);
    T::same(1, count($limited['comments'] ?? []), 'Zeilengrenze je Abschnitt');
    T::check(in_array('comments', $limited['_truncated'] ?? [], true), 'gekürzte Abschnitte werden gekennzeichnet');

    T::same([], UserDataExporter::collect($pdo, $prefix, 0), 'Konto-ID 0 liefert nichts');
    T::same([], UserDataExporter::collect($pdo, "cms_'; DROP TABLE x; --", 7), 'unzulässiges Präfix liefert nichts');
});

T::run('Notizen, Freigaben und Pakete (4.5.1): eigene Texte ja, fremde nicht', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE cms_content_notes (id INTEGER PRIMARY KEY, content_type TEXT, content_id INTEGER, locale TEXT, excerpt TEXT, body TEXT, author_id INTEGER, assignee_id INTEGER, due_on TEXT, status TEXT, created_at TEXT, edited_at TEXT, resolved_at TEXT)');
    $pdo->exec('CREATE TABLE cms_content_note_mentions (id INTEGER PRIMARY KEY, note_id INTEGER, user_id INTEGER)');
    $pdo->exec('CREATE TABLE cms_content_approval_runs (id INTEGER PRIMARY KEY, content_type TEXT, content_id INTEGER, locale TEXT, status TEXT, author_id INTEGER, submitted_by INTEGER, editors_json TEXT, submitted_at TEXT, finished_at TEXT)');
    $pdo->exec('CREATE TABLE cms_content_approvals (id INTEGER PRIMARY KEY, run_id INTEGER, position INTEGER, stage_name TEXT, user_id INTEGER, decision TEXT, comment TEXT, created_at TEXT)');
    $pdo->exec("INSERT INTO cms_content_notes (content_type, content_id, locale, excerpt, body, author_id, assignee_id, status, created_at) VALUES ('post', 5, 'de', 'FREMD-auszug', 'Meine Notiz', 7, 8, 'open', 'T1'), ('page', 6, 'en', '', 'FREMD-notiz', 8, 7, 'open', 'T2'), ('post', 9, 'de', '', 'FREMD-egal', 8, 9, 'open', 'T3')");
    $pdo->exec('INSERT INTO cms_content_note_mentions (note_id, user_id) VALUES (3, 7), (3, 8)');
    $pdo->exec("INSERT INTO cms_content_approval_runs (content_type, content_id, locale, status, author_id, submitted_by, editors_json) VALUES ('post', 5, '', 'pending', 8, 8, '[8, 7]'), ('post', 6, '', 'pending', 8, 8, '[8,77]')");
    $pdo->exec("INSERT INTO cms_content_approvals (run_id, position, stage_name, user_id, decision, comment, created_at) VALUES (2, 1, 'Redaktion', 7, 'returned', 'Mein Grund', 'T4'), (2, 1, 'Redaktion', 8, 'approved', 'FREMD-grund', 'T5')");
    $export = UserDataExporter::collect($pdo, 'cms_', 7);
    T::same(['Meine Notiz'], array_column($export['content_notes'], 'body'), 'eigene Notiz mit Text');
    T::same([[6, false]], array_map(static fn (array $row): array => [(int) $row['content_id'], isset($row['body'])], $export['content_tasks']), 'zugewiesene Aufgabe ohne Text');
    T::same([[9, 'T3']], array_map(static fn (array $row): array => [(int) $row['content_id'], $row['created_at']], $export['content_mentions']), 'Erwähnung mit Inhalt und Zeitpunkt');
    T::same([5], array_map(intval(...), array_column($export['content_approval_runs'], 'content_id')), 'Durchlauf über die Bearbeiterliste, 77 ist nicht 7');
    T::same([[6, 'returned', 'Mein Grund']], array_map(static fn (array $row): array => [(int) $row['content_id'], $row['decision'], $row['comment']], $export['content_approvals']), 'eigene Entscheidung mit Inhalt');
    T::check(!str_contains((string) json_encode($export), 'FREMD-'), 'keine Texte anderer Personen und kein Auszug aus dem Inhalt');
    $limited = UserDataExporter::collect($pdo, 'cms_', 8, '', 1);
    T::check(in_array('content_notes', $limited['_truncated'] ?? [], true), 'Zeilengrenze gilt auch hier');
});

T::run('AP-17 / 17.1: Selbstauskunft im Mitgliederbereich nutzt den Kern-Export vor dem Filter', static function (): void {
    $source = str_replace("\r\n", "\n", (string) file_get_contents(ABSPATH . 'core/Services/MemberService.php'));
    $start = strpos($source, 'public function exportUserData(');
    $core = $start === false ? false : strpos($source, '$this->exportCoreUserData($userId)', $start);
    $filter = $start === false ? false : strpos($source, "applyFilters('cms_member_export_data'", $start);
    T::check($core !== false && $filter !== false && $core < $filter, 'Kern-Teil (exportCoreUserData) läuft vor cms_member_export_data');
    $coreStart = strpos($source, 'public function exportCoreUserData(');
    $collect = $coreStart === false ? false : strpos($source, 'UserDataExporter::collect(', $coreStart);
    T::check($collect !== false && str_contains(substr($source, $collect, 120), '$matchEmail'), 'UserDataExporter::collect() im Kern-Teil, nur mit der bestätigten Adresse (matchableEmail)');
});

T::run('AP-17 / INFO-3: Admin-Auskunft schreibt eine Kern-Datei, auch ohne Konto über die Adresse', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE cms_comments (id INTEGER PRIMARY KEY, user_id INTEGER, post_id INTEGER, author TEXT, author_email TEXT, author_ip TEXT, content TEXT, status TEXT, post_date TEXT, modified_at TEXT, edited_at TEXT)');
    $pdo->exec('CREATE TABLE cms_favorites (id INTEGER PRIMARY KEY, user_id INTEGER, post_id INTEGER, created_at TEXT)');
    $pdo->exec("INSERT INTO cms_comments (user_id, author_email, content) VALUES (NULL, 'gast@example.test', 'Gast'), (NULL, 'andere@example.test', 'Fremd')");
    $pdo->exec('INSERT INTO cms_favorites (user_id, post_id) VALUES (0, 1)');
    $guest = UserDataExporter::collect($pdo, 'cms_', 0, 'gast@example.test');
    T::same(['comments'], array_keys($guest), 'ohne Konto nur Abschnitte mit Adressbezug (Kommentare, Bestellungen)');
    T::same(1, count($guest['comments'] ?? []), 'nur die Kommentare dieser Adresse');
    T::same('ai_quota_usage', UserDataExporter::SECTIONS['ai_usage'][0] ?? null, 'KI-Nutzung (Zähler je Zeitraum und Anbieter) gehört zur Auskunft');

    T::same(null, \CMS\Services\AccountPrivacyExport::exportPath('../config/app.php'), 'Download: kein Pfad aus der Anfrage');
    T::same(null, \CMS\Services\AccountPrivacyExport::exportPath('account-20261207-101010-abcdef123456.json.php'), 'Download: nur exakter Dateiname');
    $module = (string) file_get_contents(ABSPATH . 'admin/modules/legal/PrivacyRequestsModule.php');
    T::check(str_contains($module, 'AccountPrivacyExport::handleExport('), 'Abschließen einer Auskunft schreibt die Kern-Datei');
    $entry = (string) file_get_contents(ABSPATH . 'admin/data-requests.php');
    T::check(str_contains($entry, 'cms_admin_data_requests_can_access() && is_string($_GET[\'account_export\'])'), 'Download nur mit Zugriff auf Auskunft & Löschen');
});
