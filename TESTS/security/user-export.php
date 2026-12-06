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

    foreach (UserDataExporter::SECTIONS as [$table, $columns, $userCondition, $emailCondition, $order]) {
        if ($table === $missing) {
            continue;
        }
        $extra = $secret[$table] ?? [];
        $owner = ['user_id'];
        if ($table === 'messages') {
            $owner = ['sender_id', 'recipient_id'];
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

T::run('AP-17 / 17.1: Selbstauskunft im Mitgliederbereich nutzt den Kern-Export vor dem Filter', static function (): void {
    $source = str_replace("\r\n", "\n", (string) file_get_contents(ABSPATH . 'core/Services/MemberService.php'));
    $start = strpos($source, 'public function exportUserData(');
    $collect = $start === false ? false : strpos($source, 'UserDataExporter::collect(', $start);
    $filter = $start === false ? false : strpos($source, "applyFilters('cms_member_export_data'", $start);
    T::check($collect !== false && $filter !== false && $collect < $filter, 'UserDataExporter::collect() läuft vor cms_member_export_data');
    T::check($collect !== false && str_contains(substr($source, $collect, 120), '$matchEmail'), 'nur mit der bestätigten Adresse (matchableEmail)');
});
