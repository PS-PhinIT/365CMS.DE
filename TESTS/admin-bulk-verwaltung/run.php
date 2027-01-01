<?php
/**
 * Mehrfachauswahl (4.5.1) in den Verwaltungslisten: Schriften, Medien-Kategorien, Newsletter, Updates, Backups, Webhooks, Firewall,
 * AntiSpam, Bestellungen, Pakete, Cookies, Feeds und „Alle Sitzungen beenden“ bei Benutzern. Die Rückfrage vor dem Löschen in den
 * älteren Listen (Feeds, Benutzer, Kommentare) steht in loeschfrage.php.
 *
 * Wegwerf-Installation über HTTP, ohne JavaScript (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`). Den Baustein selbst prüft TESTS/admin-bulk.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/admin-bulk-verwaltung/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish('admin-bulk-verwaltung');
}

$site = LiveSite::start('adminbulkverw');
$pdo = $site->pdo();
$pdo->exec("SET SESSION sql_mode = ''");
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
T::check($admin !== '', 'Administration angemeldet');

$insert = static function (string $table, array $row) use ($pdo): string {
    $pdo->prepare('INSERT INTO cms_' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (string) $pdo->lastInsertId();
};
$column = static fn (string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
$get = static fn (string $path): string => $site->request($path, $admin)['body'];
/** Versteckte Felder eines Formulars, wie sie ein Browser mitschickt. @return array<string, mixed> */
$hidden = static function (string $html, string $form): array {
    $inner = preg_match('/<form[^>]+' . $form . '[^>]*>(.*?)<\/form>/s', $html, $m) === 1 ? $m[1] : '';
    preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $inner, $inputs, PREG_SET_ORDER);
    parse_str(implode('&', array_map(static fn (array $input): string => rawurlencode(html_entity_decode($input[1], ENT_QUOTES)) . '=' . rawurlencode(html_entity_decode($input[2], ENT_QUOTES)), $inputs)), $fields);

    return $fields;
};
$text = static fn (string $html): string => trim(html_entity_decode((string) preg_replace(['/<[^>]+>/', '/\s+/'], ' ', $html), ENT_QUOTES));
/** Leiste der Seite ausfüllen und absenden. */
$apply = static function (string $path, string $form, string $action, array $ids) use ($site, $admin, $get, $hidden): array {
    $html = $get($path);
    $target = preg_match('/<form[^>]+action="([^"]*)"[^>]+id="' . $form . '"/', $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES) : '';
    T::check($target !== '', $form . ': Leiste vorhanden');

    return $site->request($target ?: $path, $admin, ['bulk_action' => $action, 'ids' => $ids] + $hidden($html, 'id="' . $form . '"')) + ['target' => $target];
};
/** Rückfrage bestätigen. */
$confirm = static function (array $asked) use ($site, $admin, $hidden): array {
    $target = preg_match('/<form method="post" action="([^"]*)"[^>]+data-bulk-confirm/', $asked['body'], $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES) : '';

    return $site->request($target, $admin, $hidden($asked['body'], 'data-bulk-confirm'));
};
/** Seite nach der Weiterleitung, ab der Meldung als Text. */
$after = static function (array $response) use ($get, $text): string {
    $html = $response['location'] !== '' ? $get((string) preg_replace('#^https?://[^/]+#', '', $response['location'])) : '';

    return preg_match('/<div class="alert [^>]+>(.*)/s', $html, $m) === 1 ? mb_substr($text($m[1]), 0, 900) : 'keine Meldung (' . $response['status'] . ' ' . $response['location'] . ')';
};
/** Liste: Leiste einmal, Kästchen mit Namen, kein Formular im Formular, kein Kästchen ohne Leiste. */
$list = static function (string $path, string $form, int $open, int $locked, string $name) use ($get): string {
    $html = $get($path);
    T::same(1, substr_count($html, 'id="' . $form . '"'), $form . ': eine Leiste');
    preg_match_all('/<input class="form-check-input[^>]+name="ids\[\]"[^>]+form="' . $form . '"[^>]*>/', $html, $boxes);
    $disabled = count(array_filter($boxes[0], static fn (string $box): bool => str_contains($box, ' disabled')));
    T::same([$open, $locked], [count($boxes[0]) - $disabled, $disabled], $form . ': auswählbare und gesperrte Kästchen');
    T::check(str_contains($html, 'aria-label="' . $name . ' auswählen"'), $form . ': Name im aria-label', $boxes[0][0] ?? '');
    T::check(str_contains($html, 'js/admin-bulk'), $form . ': Skript geladen');
    preg_match('/<form[^>]+id="' . $form . '".*?<\/form>/s', $html, $bar);
    T::same(1, substr_count($bar[0] ?? '', '<form'), $form . ': kein Formular im Formular');
    $before = substr($html, 0, (int) strpos($html, 'id="' . $form . '"'));
    T::same(substr_count($before, '<form') - 1, substr_count($before, '</form>'), $form . ': Leiste steht in keinem anderen Formular');
    $form === '' ?: T::check(!str_contains($html, 'Undefined variable') && !str_contains($html, 'Fatal error'), $form . ': Seite ohne Fehler');

    return $html;
};

// ── Sicherheit ──────────────────────────────────────────────────────────────

T::run('Firewall: schalten, Reihenfolge, löschen', static function () use ($insert, $list, $apply, $confirm, $after, $column, $site, $admin, $text): void {
    $a = $insert('firewall_rules', ['rule_type' => 'block_ip', 'rule_mode' => 'simulate', 'value' => '203.0.113.7', 'is_active' => 0]);
    $b = $insert('firewall_rules', ['rule_type' => 'block_ip', 'rule_mode' => 'enforce', 'value' => '203.0.113.8', 'is_active' => 1]);
    $c = $insert('firewall_rules', ['rule_type' => 'block_ua', 'rule_mode' => 'simulate', 'value' => 'BoeserBot', 'is_active' => 1]);
    $list('/admin/firewall', 'firewallBulk', 3, 0, 'IP blockieren 203.0.113.7');
    $message = $after($apply('/admin/firewall', 'firewallBulk', 'activate', [$a, $b, '999']));
    T::check(str_contains($message, 'Eine Regel aktiviert. 2 Einträge wurden nicht bearbeitet.') && str_contains($message, '203.0.113.8: Regel ist schon aktiv.') && str_contains($message, '999: Regel nicht gefunden.'), 'Teilergebnis mit Gründen', $message);
    T::same(['1', '1', '1'], array_map('strval', $column('SELECT is_active FROM cms_firewall_rules ORDER BY id')), 'aktive Regel nicht versehentlich ausgeschaltet');
    $after($apply('/admin/firewall', 'firewallBulk', 'deactivate', [$a, $b]));
    T::same(['0', '0', '1'], array_map('strval', $column('SELECT is_active FROM cms_firewall_rules ORDER BY id')), 'deaktiviert');
    $asked = $apply('/admin/firewall', 'firewallBulk', 'enforce', [$a, $c]);
    T::check(str_contains($text($asked['body']), '2 Regeln scharfschalten?'), 'scharfschalten fragt nach');
    T::same(['simulate', 'enforce', 'simulate'], $column('SELECT rule_mode FROM cms_firewall_rules ORDER BY id'), 'vorher unverändert');
    $message = $after($confirm($asked));
    T::check($column('SELECT rule_mode FROM cms_firewall_rules ORDER BY id') === ['enforce', 'enforce', 'enforce'], 'scharf', $message);
    $after($apply('/admin/firewall', 'firewallBulk', 'simulate', [$a]));
    T::same('simulate', $column('SELECT rule_mode FROM cms_firewall_rules ORDER BY id')[0], 'wieder Simulation');
    $asked = $apply('/admin/firewall', 'firewallBulk', 'delete', [$a, $b]);
    T::check(str_contains($text($asked['body']), '2 Regeln löschen?') && str_contains($asked['body'], '203.0.113.8'), 'löschen nennt Anzahl und Namen');
    T::same(3, count($column('SELECT id FROM cms_firewall_rules')), 'noch nichts gelöscht');
    T::check(str_contains($after($confirm($asked)), '2 Regeln gelöscht.'), 'gelöscht');
    T::same([$c], array_map('strval', $column('SELECT id FROM cms_firewall_rules')), 'nur die ausgewählten');
    $bad = $site->request('/admin/firewall', $admin, ['action' => 'bulk', 'bulk_action' => 'delete', 'bulk_confirmed' => '1', 'ids' => [$c], 'csrf_token' => 'falsch']);
    T::check($bad['status'] !== 200 && count($column('SELECT id FROM cms_firewall_rules')) === 1, 'ohne gültiges Token passiert nichts');
    T::check(count($column("SELECT id FROM cms_audit_log WHERE action LIKE 'firewall%'")) >= 5, 'je Regel ein Protokolleintrag');
});

T::run('Firewall: eigene Aussperrung verhindert die Reihenfolge nicht', static function () use ($insert, $apply, $confirm, $after, $column, $pdo): void {
    $pdo->exec('DELETE FROM cms_firewall_rules');
    $block = $insert('firewall_rules', ['rule_type' => 'block_ip', 'rule_mode' => 'enforce', 'value' => '127.0.0.1', 'is_active' => 0]);
    $message = $after($apply('/admin/firewall', 'firewallBulk', 'activate', [$block]));
    T::check(array_map('strval', $column('SELECT is_active FROM cms_firewall_rules')) === ['0'] && str_contains($message, 'nicht bearbeitet'), 'eigene Adresse bleibt geschützt', $message);
    $allow = $insert('firewall_rules', ['rule_type' => 'allow_ip', 'rule_mode' => 'enforce', 'value' => '127.0.0.1', 'is_active' => 0]);
    $message = $after($apply('/admin/firewall', 'firewallBulk', 'activate', [$block, $allow]));
    T::check(array_map('strval', $column('SELECT is_active FROM cms_firewall_rules ORDER BY id')) === ['1', '1'], 'Erlaubnis zuerst, dann die Sperre', $message);
    $message = $after($apply('/admin/firewall', 'firewallBulk', 'deactivate', [$allow, $block]));
    T::check(array_map('strval', $column('SELECT is_active FROM cms_firewall_rules ORDER BY id')) === ['0', '0'], 'beim Ausschalten umgekehrt', $message);
    $pdo->exec('DELETE FROM cms_firewall_rules');
});

T::run('AntiSpam: Blacklist löschen', static function () use ($insert, $list, $apply, $confirm, $after, $column, $pdo): void {
    $pdo->exec('DELETE FROM cms_spam_blacklist');
    $ids = [$insert('spam_blacklist', ['type' => 'word', 'value' => 'kasino']), $insert('spam_blacklist', ['type' => 'word', 'value' => 'kredit']), $insert('spam_blacklist', ['type' => 'word', 'value' => 'bleibt'])];
    $list('/admin/antispam', 'antispamBulk', 3, 0, 'kasino');
    $asked = $apply('/admin/antispam', 'antispamBulk', 'delete', [$ids[0], $ids[1], '999']);
    T::same(3, count($column('SELECT id FROM cms_spam_blacklist')), 'erst Rückfrage');
    $message = $after($confirm($asked));
    T::check(str_contains($message, '2 Blacklist-Einträge gelöscht.') && str_contains($message, '999: Diesen Eintrag gibt es nicht mehr.'), 'gelöscht, fehlender genannt', $message);
    T::same(['bleibt'], $column('SELECT value FROM cms_spam_blacklist'), 'nur die ausgewählten');
});

// ── Recht, Webhooks, Pakete, Bestellungen ───────────────────────────────────

T::run('Cookies: Pflicht bleibt, zugeordnete Kategorie bleibt', static function () use ($insert, $list, $apply, $confirm, $after, $column, $get, $pdo): void {
    $get('/admin/cookie-manager');
    $count = static fn (string $table, string $flag): array => array_map('intval', $pdo->query("SELECT SUM({$flag} <> 1), SUM({$flag} = 1) FROM cms_{$table}")->fetch(PDO::FETCH_NUM));
    $must = $insert('cookie_categories', ['name' => 'Pflicht', 'slug' => 'pflicht', 'is_required' => 1, 'is_active' => 1]);
    $free = $insert('cookie_categories', ['name' => 'Frei', 'slug' => 'frei', 'is_required' => 0, 'is_active' => 1]);
    $used = $insert('cookie_categories', ['name' => 'Belegt', 'slug' => 'belegt', 'is_required' => 0, 'is_active' => 1]);
    $one = $insert('cookie_services', ['name' => 'Karte', 'slug' => 'karte', 'category_slug' => 'belegt', 'is_essential' => 0, 'is_active' => 1]);
    $core = $insert('cookie_services', ['name' => 'Sitzung', 'slug' => 'sitzung', 'category_slug' => 'pflicht', 'is_essential' => 1, 'is_active' => 1]);
    $html = $list('/admin/cookie-manager', 'cookieCategoriesBulk', ...[...$count('cookie_categories', 'is_required'), 'Frei']);
    $list('/admin/cookie-manager', 'cookieServicesBulk', ...[...$count('cookie_services', 'is_essential'), 'Karte']);
    T::check(str_contains($html, 'Pflicht-Kategorien lassen sich nicht löschen.'), 'Sperrgrund steht da');
    $message = $after($confirm($apply('/admin/cookie-manager', 'cookieCategoriesBulk', 'delete', [$must, $free, $used])));
    T::check(str_contains($message, 'Eine Kategorie gelöscht. 2 Einträge wurden nicht bearbeitet.') && str_contains($message, 'Pflicht:') && str_contains($message, 'Belegt:'), 'Schutz gilt auch bei gefälschter Auswahl', $message);
    T::same(['belegt', 'pflicht'], $column("SELECT slug FROM cms_cookie_categories WHERE slug IN ('belegt', 'frei', 'pflicht') ORDER BY slug"), 'Kategorien');
    $message = $after($confirm($apply('/admin/cookie-manager', 'cookieServicesBulk', 'delete', [$one, $core])));
    T::check($column("SELECT slug FROM cms_cookie_services WHERE slug IN ('karte', 'sitzung')") === ['sitzung'], 'Services', $message);
});

T::run('Webhooks: schalten, löschen', static function () use ($insert, $list, $apply, $confirm, $after, $column): void {
    $ids = [];
    foreach (['Eins' => 1, 'Zwei' => 0, 'Drei' => 1] as $name => $active) {
        $ids[] = $insert('webhook_endpoints', ['name' => $name, 'url' => 'https://93.184.216.34/' . strtolower($name), 'events_json' => '["user.registered"]', 'secret_encrypted' => 'x', 'is_active' => $active]);
    }
    $list('/admin/webhooks', 'webhooksBulk', 3, 0, 'Eins');
    $message = $after($apply('/admin/webhooks', 'webhooksBulk', 'activate', [$ids[0], $ids[1]]));
    T::check(str_contains($message, 'Ein Empfänger aktiviert.') && str_contains($message, 'Eins: Empfänger ist schon aktiv.'), 'aktivieren schaltet nicht um', $message);
    $after($apply('/admin/webhooks', 'webhooksBulk', 'deactivate', $ids));
    T::same(['0', '0', '0'], array_map('strval', $column('SELECT is_active FROM cms_webhook_endpoints')), 'alle aus');
    $asked = $apply('/admin/webhooks', 'webhooksBulk', 'delete', [$ids[0], $ids[2]]);
    T::same(3, count($column('SELECT id FROM cms_webhook_endpoints')), 'erst Rückfrage');
    $message = $after($confirm($asked));
    T::check($column('SELECT name FROM cms_webhook_endpoints') === ['Zwei'], 'gelöscht', $message);
});

T::run('Pakete: nur an und aus', static function () use ($insert, $list, $apply, $after, $column, $pdo): void {
    $pdo->exec('DELETE FROM cms_subscription_plans');
    $on = $insert('subscription_plans', ['name' => 'Klein', 'slug' => 'klein', 'is_active' => 1]);
    $off = $insert('subscription_plans', ['name' => 'Gross', 'slug' => 'gross', 'is_active' => 0]);
    $html = $list('/admin/packages', 'packagesBulk', 2, 0, 'Klein');
    preg_match('/id="packagesBulk".*?<\/form>/s', $html, $bar);
    T::check(!str_contains($bar[0] ?? '', 'value="delete"'), 'löschen wird nicht angeboten');
    $message = $after($apply('/admin/packages', 'packagesBulk', 'activate', [$on, $off]));
    T::check(str_contains($message, 'Ein Paket aktiviert.') && str_contains($message, 'Klein: Paket ist schon aktiv.'), 'Zielzustand statt Umschalten', $message);
    T::same(['1', '1'], array_map('strval', $column('SELECT is_active FROM cms_subscription_plans')), 'beide aktiv');
    T::check(str_contains($after($apply('/admin/packages', 'packagesBulk', 'delete', [$on])), 'Unbekannte oder nicht erlaubte Aktion.') && count($column('SELECT id FROM cms_subscription_plans')) === 2, 'löschen abgelehnt');
});

T::run('Bestellungen: nur unkritische Status', static function () use ($insert, $list, $apply, $confirm, $after, $column, $text, $pdo): void {
    $ids = [];
    foreach (['pending', 'paid', 'refunded', 'failed', 'pending'] as $i => $status) {
        $ids[] = $insert('orders', ['order_number' => 'T-' . $i, 'status' => $status, 'created_at' => '2027-01-0' . ($i + 1) . ' 10:00:00', 'customer_email' => 'kunde' . $i . '@example.com']);
    }
    $html = $list('/admin/orders', 'ordersBulk', 3, 2, 'T-0');
    preg_match('/id="ordersBulk".*?<\/form>/s', $html, $bar);
    T::check(!preg_match('/value="(paid|refunded|delete)"/', $bar[0] ?? ''), 'keine Zahlung, Erstattung oder Löschung');
    foreach (['paid', 'refunded', 'delete'] as $action) {
        T::check(str_contains($after($apply('/admin/orders', 'ordersBulk', $action, [$ids[0]])), 'Unbekannte oder nicht erlaubte Aktion.'), $action . ' abgelehnt');
    }
    $asked = $apply('/admin/orders?status=pending', 'ordersBulk', 'cancelled', $ids);
    $page = $text($asked['body']);
    T::check(str_contains($page, '3 Bestellungen stornieren?') && str_contains($page, 'Wird ausgelassen: Ist bezahlt.') && str_contains($page, 'kunde1@example.com'), 'Rückfrage zeigt, was ausgelassen wird', $page);
    $response = $confirm($asked);
    T::check(str_contains($response['location'], 'status=pending'), 'Filter bleibt', $response['location']);
    T::check(str_contains($after($response), '3 Bestellungen storniert.'), 'storniert');
    T::same(['cancelled', 'paid', 'refunded', 'cancelled', 'cancelled'], $column('SELECT status FROM cms_orders ORDER BY id'), 'bezahlte und erstattete unberührt');
    $pdo->exec("UPDATE cms_orders SET status = 'pending' WHERE order_number = 'T-0'");
    $message = $after($confirm(['body' => str_replace('name="ids[]" value="' . $ids[0] . '"', 'name="ids[]" value="' . $ids[1] . '"', $apply('/admin/orders', 'ordersBulk', 'failed', [$ids[0]])['body'])] + $asked));
    T::check($column('SELECT status FROM cms_orders ORDER BY id')[1] === 'paid' && str_contains($message, 'T-1: Ist bezahlt.'), 'bezahlte auch mit gefälschter Bestätigung nicht', $message);
    $after($confirm($apply('/admin/orders', 'ordersBulk', 'failed', [$ids[0]])));
    T::same('failed', $column('SELECT status FROM cms_orders ORDER BY id')[0], 'als fehlgeschlagen markiert');
});

// ── Dateien ─────────────────────────────────────────────────────────────────

T::run('Backups löschen', static function () use ($site, $list, $apply, $confirm, $after): void {
    $root = $site->dir . '/backups/';
    foreach (['full_backup_2026-01-01_10-00-00', 'full_backup_2026-01-02_10-00-00', 'full_backup_2026-01-03_10-00-00'] as $i => $name) {
        mkdir($root . $name);
        file_put_contents($root . $name . '/manifest.json', json_encode(['name' => $name, 'type' => 'full', 'timestamp' => 1767261600 + $i, 'date' => '2026-01-0' . ($i + 1) . ' 10:00:00', 'size' => 10, 'status' => 'ok']));
    }
    mkdir($root . 'eigenes');
    $list('/admin/backups', 'backupsBulk', 3, 0, 'full_backup_2026-01-01_10-00-00');
    $asked = $apply('/admin/backups', 'backupsBulk', 'delete', ['full_backup_2026-01-01_10-00-00', 'full_backup_2026-01-02_10-00-00', 'eigenes']);
    T::check(is_dir($root . 'full_backup_2026-01-01_10-00-00'), 'erst Rückfrage');
    $message = $after($confirm($asked));
    T::check(str_contains($message, '2 Backups gelöscht.') && str_contains($message, 'eigenes:'), 'zwei gelöscht, fremder Ordner genannt', $message);
    T::check(is_dir($root . 'eigenes') && is_dir($root . 'full_backup_2026-01-03_10-00-00') && !is_dir($root . 'full_backup_2026-01-02_10-00-00'), 'nur erkannte Backups');
    foreach (['../uploads', '..', "x\nabc"] as $id) {
        T::check(str_contains($after($apply('/admin/backups', 'backupsBulk', 'delete', [$id])), 'Die Auswahl ist ungültig.'), 'Kennung abgelehnt: ' . json_encode($id));
    }
});

T::run('Schriften löschen', static function () use ($site, $insert, $list, $apply, $confirm, $after, $column): void {
    @mkdir($site->dir . '/uploads/fonts', 0755, true);
    $ids = [];
    foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
        $file = 'uploads/fonts/' . strtolower($name) . '.woff2';
        file_put_contents($site->dir . '/' . $file, 'wOF2');
        $ids[] = $insert('custom_fonts', ['name' => $name, 'slug' => strtolower($name), 'format' => 'woff2', 'file_path' => $file, 'source' => 'upload']);
    }
    $list('/admin/font-manager', 'fontsBulk', 3, 0, 'Alpha');
    $asked = $apply('/admin/font-manager', 'fontsBulk', 'delete', [$ids[0], $ids[1]]);
    T::same(3, count($column('SELECT id FROM cms_custom_fonts')), 'erst Rückfrage');
    $message = $after($confirm($asked));
    T::check($column('SELECT name FROM cms_custom_fonts') === ['Gamma'] && str_contains($message, '2 Schriften gelöscht.'), 'gelöscht', $message);
    T::check(!is_file($site->dir . '/uploads/fonts/alpha.woff2') && is_file($site->dir . '/uploads/fonts/gamma.woff2'), 'Dateien der gelöschten weg');
});

T::run('Medien-Kategorien löschen', static function () use ($site, $list, $apply, $confirm, $after, $get, $admin): void {
    foreach (['Urlaub', 'Messe'] as $name) {
        $site->request('/admin/media?tab=categories', $admin, ['action' => 'add_category', 'name' => $name, 'slug' => strtolower($name), 'category_name' => $name, 'category_slug' => strtolower($name), 'csrf_token' => LiveSite::csrfToken($get('/admin/media?tab=categories'), 'page-body')]);
    }
    $html = $get('/admin/media?tab=categories');
    $locked = substr_count($html, 'System-Kategorien lassen sich nicht löschen.') / 2;
    $list('/admin/media?tab=categories', 'mediaCategoriesBulk', 2, (int) $locked, 'Urlaub');
    $asked = $apply('/admin/media?tab=categories', 'mediaCategoriesBulk', 'delete', ['urlaub', 'themes']);
    T::check(str_contains($asked['body'], '2 Kategorien löschen?') && str_contains($asked['body'], 'href="/admin/media?tab=categories"'), 'Rückfrage, Abbrechen führt zur Liste');
    $response = $confirm($asked);
    $message = $after($response);
    T::check(str_contains($response['location'], 'tab=categories') && str_contains($message, 'Eine Kategorie gelöscht.') && str_contains($message, 'themes'), 'System-Kategorie bleibt', $message);
    $html = $get('/admin/media?tab=categories');
    T::check(!str_contains($html, 'value="urlaub"') && str_contains($html, 'value="messe"'), 'nur die ausgewählte');
});

// ── Newsletter, Feeds ───────────────────────────────────────────────────────

T::run('Newsletter: Kampagnen und Vorlagen', static function () use ($insert, $list, $apply, $confirm, $after, $column, $text): void {
    $ids = [];
    foreach (['draft', 'scheduled', 'sending', 'sent'] as $status) {
        $ids[$status] = $insert('newsletter_campaigns', ['name' => 'Ausgabe ' . $status, 'subject' => 'Betreff', 'status' => $status, 'content_html' => '<p>x</p>']);
    }
    $list('/admin/newsletter?section=campaigns', 'nlCampaignsBulk', 4, 0, 'Ausgabe draft');
    $asked = $apply('/admin/newsletter?section=campaigns', 'nlCampaignsBulk', 'cancel', [$ids['draft'], $ids['scheduled']]);
    T::check(str_contains($text($asked['body']), 'Versand einer Kampagne stoppen?') && str_contains($text($asked['body']), 'Wird ausgelassen:'), 'Entwurf hat keinen Versand');
    $response = $confirm($asked);
    T::check(str_contains($response['location'], 'section=campaigns'), 'zurück zur Liste', $response['location']);
    T::same('draft', $column("SELECT status FROM cms_newsletter_campaigns WHERE name = 'Ausgabe scheduled'")[0], 'Versand gestoppt');
    $message = $after($confirm($apply('/admin/newsletter?section=campaigns', 'nlCampaignsBulk', 'delete', [$ids['draft'], $ids['sending'], $ids['sent']])));
    T::check(str_contains($message, '2 Kampagnen gelöscht.'), 'gelöscht', $message);
    T::same(['Ausgabe scheduled', 'Ausgabe sending'], $column('SELECT name FROM cms_newsletter_campaigns ORDER BY id'), 'laufender Versand bleibt');
    $one = $insert('newsletter_templates', ['name' => 'Weg', 'subject' => 's', 'status' => 'active', 'content_html' => '<p>v</p>']);
    $insert('newsletter_templates', ['name' => 'Bleibt', 'subject' => 's', 'status' => 'active', 'content_html' => '<p>v</p>']);
    $list('/admin/newsletter?section=templates', 'nlTemplatesBulk', (int) $column('SELECT COUNT(*) FROM cms_newsletter_templates')[0], 0, 'Weg');
    $message = $after($confirm($apply('/admin/newsletter?section=templates', 'nlTemplatesBulk', 'delete', [$one])));
    T::check(str_contains($message, 'Eine Vorlage gelöscht.') && !in_array('Weg', $column('SELECT name FROM cms_newsletter_templates'), true), 'Vorlage gelöscht', $message);
});

T::run('Feeds: Digests und Abos', static function () use ($site, $insert, $list, $apply, $confirm, $after, $column): void {
    $a = $insert('feeds_digests', ['name' => 'Morgens', 'email' => 'a@example.com', 'category_ids' => '[]', 'frequency' => 1, 'language' => 'de', 'is_active' => 1]);
    $insert('feeds_digests', ['name' => 'Abends', 'email' => 'b@example.com', 'category_ids' => '[]', 'frequency' => 1, 'language' => 'de', 'is_active' => 1]);
    $path = '/admin/settings?tab=feeds&section=digests';
    $list($path, 'fdDigestsBulk', 2, 0, 'Morgens');
    $asked = $apply($path, 'fdDigestsBulk', 'delete', [$a, '999']);
    T::check(str_contains($asked['body'], '2 Digests löschen?') && count($column('SELECT id FROM cms_feeds_digests')) === 2, 'erst Rückfrage');
    $response = $confirm($asked);
    $message = $after($response);
    T::check(str_contains($response['location'], 'section=digests') && str_contains($message, 'Ein Digest gelöscht.') && str_contains($message, '999:'), 'gelöscht, fehlender genannt', $message);
    T::same(['Abends'], $column('SELECT name FROM cms_feeds_digests'), 'nur der ausgewählte');
    $user = (string) $site->createUser('feedabo', 'Sicher-Passwort-1');
    $insert('feeds_subscriptions', ['user_id' => $user, 'source_ids' => '[]', 'is_active' => 1]);
    $path = '/admin/settings?tab=feeds&section=subscriptions';
    $name = (string) $column('SELECT COALESCE(NULLIF(TRIM(display_name), \'\'), username) FROM cms_users WHERE id = ' . $user)[0];
    $list($path, 'fdSubscriptionsBulk', 1, 0, $name);
    $message = $after($confirm($apply($path, 'fdSubscriptionsBulk', 'delete', [$user])));
    T::check($column('SELECT id FROM cms_feeds_subscriptions') === [] && str_contains($message, 'Ein Abo gelöscht.'), 'Abo gelöscht', $message);
});

// ── Updates, Sitzungen ──────────────────────────────────────────────────────

T::run('Updates: nacheinander, Sperren, Rückfrage', static function () use ($site, $get): void {
    $out = $site->runPhp(<<<'PHP'
$_SESSION = [];
require ABSPATH . 'admin/modules/system/UpdatesModule.php';
$module = new UpdatesModule();
$row = static fn (string $name, array $more = []): array => $more + ['name' => $name, 'current_version' => '1.0', 'new_version' => '1.1', 'install_supported' => true, 'download_url' => '', 'sha256' => ''];
(new ReflectionProperty($module, 'pluginData'))->setValue($module, ['eins' => $row('Eins'), 'zwei' => $row('Zwei'), 'hand' => $row('Von Hand', ['install_supported' => false])]);
(new ReflectionProperty($module, 'coreData'))->setValue($module, ['update_available' => false]);
(new ReflectionProperty($module, 'themeData'))->setValue($module, ['update_available' => false]);
$post = ['action' => 'bulk_plugins', 'bulk_action' => 'install', 'ids' => ['eins', 'zwei', 'hand', 'fremd']];
$asked = $module->bulkPluginUpdates($post);
$done = $module->bulkPluginUpdates($post + ['bulk_confirmed' => '1']);
$bad = $module->bulkPluginUpdates(['bulk_action' => 'install', 'bulk_confirmed' => '1', 'ids' => ['../core']]);
$many = $module->bulkPluginUpdates(['bulk_action' => 'install', 'bulk_confirmed' => '1', 'ids' => array_map(static fn (int $i): string => 'p' . $i, range(1, 11))]);
$single = $module->installPluginUpdate('eins');
define('CMS_ADMIN_SYSTEM_VIEW', true);
$data = $module->getData();
$csrfToken = 'x';
ob_start();
require ABSPATH . 'admin/views/system/updates.php';
$html = (string) ob_get_clean();
echo 'JSON' . json_encode([$asked['runtime_context']['template_vars']['bulkConfirm'], $done, $bad, $many, $single, $html], JSON_UNESCAPED_UNICODE);
PHP);
    $data = json_decode(substr($out, (int) strpos($out, 'JSON') + 4), true);
    T::check(is_array($data), 'Ausgabe lesbar', substr($out, 0, 1500));
    [$asked, $done, $bad, $many, $single, $html] = $data ?? [[], [], [], [], [], ''];
    T::check(substr_count($html, 'id="updatesPluginsBulk"') === 1 && substr_count($html, 'name="ids[]"') === 3 && str_contains($html, 'Von Hand ist nicht auswählbar: Für dieses Plugin ist nur ein manueller'), 'Liste: Leiste, Kästchen, Sperrgrund', preg_match('/<input[^>]+ids.*/', $html, $box) === 1 ? $box[0] : substr($html, 0, 300));
    $skips = array_column($asked['rows'] ?? [], 'skip', 'id');
    T::check(($asked['rows'][0]['cells'] ?? []) === ['Eins', '1.0', '1.1'] && ($skips['hand'] ?? '') !== '' && ($skips['fremd'] ?? '') !== '', 'Rückfrage mit Versionen und Ausgelassenem', json_encode($asked, JSON_UNESCAPED_UNICODE));
    T::check(empty($done['success']) && count($done['details'] ?? []) === 4 && ($done['details'][0] ?? '') === 'Eins: ' . ($single['error'] ?? '?'), 'je Plugin derselbe Grund wie beim einzelnen Knopf', json_encode([$done, $single], JSON_UNESCAPED_UNICODE));
    T::check(empty($bad['success']) && empty($many['success']), 'Kennung und Obergrenze');
    T::check(str_contains($get('/admin/updates'), 'js/admin-bulk'), 'Seite lädt das Skript');
});

T::run('Updates: Rückfrage auf der Seite', static function () use ($site, $admin, $get, $confirm, $after): void {
    $asked = $site->request('/admin/updates', $admin, ['action' => 'bulk_plugins', 'bulk_action' => 'install', 'ids' => ['fremd'], 'csrf_token' => LiveSite::csrfToken($get('/admin/updates'), 'page-header')]);
    T::check($asked['status'] === 200 && str_contains($asked['body'], 'Nichts zu tun') && str_contains($asked['body'], 'Kein Update für dieses Plugin verfügbar.') && str_contains($asked['body'], '</html>'), 'ohne Update nichts zu bestätigen', $asked['status'] . ' ' . $asked['location']);
    $sent = $site->request('/admin/updates', $admin, ['action' => 'bulk_plugins', 'bulk_action' => 'install', 'bulk_confirmed' => '1', 'ids' => ['fremd'], 'csrf_token' => LiveSite::csrfToken($get('/admin/updates'), 'page-header')]);
    T::check(str_contains($after($sent), 'fremd: Kein Update für dieses Plugin verfügbar.'), 'Meldung nennt den Grund', $after($sent));
});

T::run('Benutzer: alle Sitzungen beenden', static function () use ($site, $admin, $get, $after): void {
    $users = [];
    foreach (['sitzung1', 'sitzung2'] as $name) {
        $id = (string) $site->createUser($name, 'Sicher-Passwort-1');
        $users[$id] = (string) $site->login($name, 'Sicher-Passwort-1');
        T::check($users[$id] !== '' && ($state = $site->request('/member/dashboard', $users[$id]))['status'] === 200, $name . ' angemeldet', $state['status'] . ' ' . $state['location']);
    }
    $send = static fn (array $ids): array => $site->request('/admin/users', $admin, ['action' => 'bulk', 'bulk_action' => 'revoke_sessions', 'ids' => $ids, 'csrf_token' => LiveSite::csrfToken($get('/admin/users'), 'page-body')]);
    $own = (string) $site->pdo()->query("SELECT id FROM cms_users WHERE username = '" . LiveSite::ADMIN_USER . "'")->fetchColumn();
    T::check(str_contains($after($send([$own, ...array_map('strval', array_keys($users))])), 'eigene Benutzer'), 'eigenes Konto ausgenommen');
    $message = $after($send(array_map('strval', array_keys($users))));
    T::check(str_contains($message, 'von 2 Personen beendet.'), 'Meldung', $message);
    foreach ($users as $jar) {
        T::check($site->request('/member/dashboard', $jar)['status'] !== 200, 'abgemeldet');
    }
    T::check($site->request('/admin/users', $admin)['status'] === 200, 'eigene Sitzung bleibt');
});

require __DIR__ . '/loeschfrage.php';

T::same([], array_values(preg_grep('/Fatal|Uncaught|PHP (?:Warning|Deprecated|Notice)|SQLSTATE/', explode("\n", $site->logs())) ?: []), 'keine PHP-Fehler');
$site->stop();
T::finish('admin-bulk-verwaltung');
