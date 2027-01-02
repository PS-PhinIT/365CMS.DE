<?php
declare(strict_types=1);

// Teil von release-4.4.6: Wechselwirkungen – eigener Mail-Absender, früher bezahlte Bestellungen, Passwortabfrage bei Verzeichnisausfall,
// Medien-API mit Umlauten, englische Forenlisten, Zahlenfelder der Landing Page, Farben des klassischen Editors.

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());

    return;
}

$site = LiveSite::start('audit446nachtrag');
$pdo = $site->pdo();
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$value = static function (string $sql, array $params = []) use ($pdo): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
};
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare('INSERT INTO cms_' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$php = static fn (string $code): string => $site->runPhp('require_once ABSPATH . "assets/autoload.php"; require_once ABSPATH . "includes/functions.php"; ' . $code);

T::run('Landing Page: Zahlenfelder werden gespeichert, geleerte gelten als Standard', static function () use ($site, $admin, $value): void {
    $stored = static fn (string $type): array => (array) json_decode((string) $value('SELECT data FROM cms_landing_sections WHERE type = ?', [$type]), true);
    $save = static function (string $tab, array $post) use ($site, $admin): string {
        $form = $site->request('/admin/landing-page?tab=' . $tab, $admin)['body'];
        $answer = $site->request('/admin/landing-page?tab=' . $tab, $admin, ['csrf_token' => LiveSite::csrfToken($form)] + $post + ['action' => 'save_' . $tab]);

        return $answer['location'] !== '' ? $site->request('/admin/landing-page?tab=' . $tab, $admin)['body'] : $answer['body'];
    };
    $page = $save('content', ['content_type' => 'posts', 'content_text' => 'Text', 'posts_count' => '12']);
    T::same(12, $stored('content')['posts_count'] ?? null, 'Anzahl Beiträge gespeichert');
    T::check(preg_match('/name="posts_count"[^>]*value="12"/', $page) === 1, 'und im Formular');
    $page = $save('content', ['content_type' => 'text', 'content_text' => 'Neuer Text', 'posts_count' => '']);
    T::same(['', 'text'], [$stored('content')['posts_count'] ?? null, $stored('content')['content_type'] ?? null], 'geleert: kein eigener Wert, übrige Felder gespeichert');
    T::check(preg_match('/name="posts_count"[^>]*value=""/', $page) === 1, 'und im Formular leer');
    $save('content', ['content_type' => 'text', 'posts_count' => '12']);
    $save('content', ['content_type' => 'text', 'content_text' => 'Neuer Text']);
    T::same(12, $stored('content')['posts_count'] ?? null, 'Feld fehlt: bisheriger Wert');
    $save('content', ['content_type' => 'text', 'posts_count' => '999']);
    T::same(50, $stored('content')['posts_count'] ?? null, 'höchstens 50');

    $save('design', ['card_border_radius' => '33', 'button_border_radius' => '7', 'hero_text' => '#ffffff']);
    T::same([33, 7], [$stored('design')['card_border_radius'] ?? null, $stored('design')['button_border_radius'] ?? null], 'beide Radien gespeichert');
    $save('design', ['card_border_radius' => '', 'button_border_radius' => '0', 'hero_text' => '#ffffff']);
    T::same(['', 0], [$stored('design')['card_border_radius'] ?? null, $stored('design')['button_border_radius'] ?? null], 'geleert ist Standard, 0 gilt');

    // Reihenfolge einer Kachel: dieselbe Prüfung, eigener Weg.
    $save('content', ['action' => 'save_feature', 'title' => 'Kachel', 'icon' => 'x', 'description' => 'y', 'sort_order' => '17']);
    T::check((int) $value("SELECT COUNT(*) FROM cms_landing_sections WHERE type = 'feature' AND sort_order = 17") === 1, 'Kachel: Reihenfolge gespeichert');
});

T::run('Mail-Warteschlange: abgelehnte eigene Absenderadresse hält nur ihre Mails auf', static function () use ($site, $pdo, $value, $php): void {
    $server = proc_open([PHP_BINARY, dirname(__DIR__) . '/smtp-absender.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $port = (int) fgets($pipes[1]);
    $config = $site->dir . '/config/app.php';
    $original = (string) file_get_contents($config);
    $code = (string) preg_replace("/^(?:defined\('SMTP_[A-Z_]+'\) \|\| )?define\('SMTP_[A-Z_]+',.*\);\R/m", '', $original);
    file_put_contents($config, (string) preg_replace('/declare\(strict_types=1\);\R/', "$0\ndefine('SMTP_HOST', '127.0.0.1');\ndefine('SMTP_PORT', $port);\ndefine('SMTP_USER', '');\ndefine('SMTP_PASS', '');\ndefine('SMTP_ENCRYPTION', '');\ndefine('SMTP_FROM_EMAIL', 'cms@example.test');\ndefine('SMTP_FROM_NAME', 'Test');\n", $code, 1));
    $add = static function (string $recipient, string $source, int $minutes, string $from = '') use ($pdo): void {
        $at = date('Y-m-d H:i:s', time() - $minutes * 60);
        $pdo->prepare("INSERT INTO cms_mail_queue (recipient, subject, body, headers, content_type, source, status, available_at, created_at) VALUES (?, 'S', 'B', ?, 'plain', ?, 'pending', ?, ?)")
            ->execute([$recipient, (string) json_encode((object) ($from !== '' ? ['From' => $from] : [])), $source, $at, $at]);
    };
    $run = static function (int $limit) use ($pdo, $php): array {
        $pdo->exec("DELETE FROM cms_settings WHERE option_name LIKE '%queue_rate_window%'");
        preg_match('/#(.*)#/s', $php('echo "#" . json_encode(CMS\Services\MailQueueService::getInstance()->processDueJobs(' . $limit . ', "test", true)) . "#";'), $match);

        return (array) json_decode($match[1] ?? '', true);
    };
    $state = static fn (string $source): array => $pdo->query("SELECT status, COUNT(*) FROM cms_mail_queue WHERE source = '{$source}' GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
    try {
        $pdo->exec('DELETE FROM cms_mail_queue');
        for ($i = 0; $i < 12; $i++) {
            $add("team{$i}@example.test", 'forms', 60, '"Formular" <formulare@example.test>');
        }
        $add('extern@example.test', 'forms-ok', 50, 'andere@example.test');
        $add('mitglied@example.test', 'system', 5);
        $add('abo1@example.test', 'newsletter:1', 30);
        $add('abo2@example.test', 'newsletter:2', 30);
        $summary = $run(6);
        T::same([['sent' => 1], ['sent' => 1], ['sent' => 1], ['sent' => 1]], [$state('system'), $state('forms-ok'), $state('newsletter:1'), $state('newsletter:2')], 'alle übrigen Mails gehen im selben Lauf hinaus');
        T::same([12], array_values($state('forms')), 'Formular-Mails bleiben offen');
        T::same(['pending', 0], [(string) $value("SELECT MAX(status) FROM cms_mail_queue WHERE source = 'forms'"), (int) $value("SELECT MAX(attempts) FROM cms_mail_queue WHERE source = 'forms'")], 'ohne gezählten Versuch');
        T::same([true, false, 5], [!empty($summary['sender_refused']), !empty($summary['transport_misconfigured']), $summary['claimed'] ?? null], 'nur eine Formular-Mail versucht, Lauf nicht als gestört gemeldet');
        T::check(str_contains((string) ($summary['message'] ?? ''), 'eigene Absenderadresse'), 'Meldung nennt den Grund');

        // Nur der Empfänger ist gesperrt: Die übrigen Mails desselben Absenders kommen in den nächsten Läufen an die Reihe.
        $pdo->exec('DELETE FROM cms_mail_queue');
        $add('gesperrt@relay.test', 'forms', 60, 'andere@example.test');
        $add('gut@example.test', 'forms', 59, 'andere@example.test');
        $run(6);
        $pdo->exec('UPDATE cms_mail_queue SET available_at = available_at - INTERVAL 10 MINUTE');
        $run(6);
        T::same(['gut@example.test'], $pdo->query("SELECT recipient FROM cms_mail_queue WHERE status = 'sent'")->fetchAll(PDO::FETCH_COLUMN), 'zweiter Lauf beginnt mit der anderen Mail');

        // Mehrere gesperrte Empfänger vor der zustellbaren Mail: Sie darf nicht hinter deren Wiederholungen verhungern.
        $pdo->exec('DELETE FROM cms_mail_queue');
        foreach (['gesperrt1@relay.test', 'gesperrt2@relay.test', 'gut@example.test'] as $index => $recipient) {
            $add($recipient, 'forms', 60 - $index, 'andere@example.test');
        }
        for ($i = 0; $i < 4; $i++) {
            $run(6);
            $pdo->exec('UPDATE cms_mail_queue SET available_at = available_at - INTERVAL 10 MINUTE');
        }
        T::same(['gut@example.test'], $pdo->query("SELECT recipient FROM cms_mail_queue WHERE status = 'sent'")->fetchAll(PDO::FETCH_COLUMN), 'auch hinter mehreren gesperrten Empfängern kommt sie an die Reihe');

        // Falsche Zugangsdaten sagen nichts über die einzelne Mail: Nach der Korrektur geht sie weiter vor dem Massenversand hinaus.
        $pdo->exec('DELETE FROM cms_mail_queue');
        $add('abo@example.test', 'newsletter:4', 30);
        $add('mitglied@example.test', 'system', 5);
        $pdo->exec("UPDATE cms_mail_queue SET error_category = 'configuration', last_attempt_at = NOW(), last_error = 'Expected response code \"235\" but got code \"535\", with message \"535 5.7.8 Error\".' WHERE source = 'system'");
        $run(1);
        T::same([['sent' => 1], ['pending' => 1]], [$state('system'), $state('newsletter:4')], 'nach falschen Zugangsdaten bleibt der Vorrang vor dem Newsletter');

        // Standard-Absender: Der Lauf endet weiter, aber die abgelehnte Mail steht danach hinten.
        $pdo->exec('DELETE FROM cms_mail_queue');
        $add('gesperrt@relay.test', 'system', 60);
        $add('abo@example.test', 'newsletter:3', 30);
        T::check(!empty($run(6)['transport_misconfigured']), 'Standard-Absender: Lauf endet mit Hinweis');
        T::same(['pending' => 1], $state('newsletter:3'), 'nichts weiter versucht');
        $pdo->exec('UPDATE cms_mail_queue SET available_at = available_at - INTERVAL 10 MINUTE');
        $run(6);
        T::same([['sent' => 1], ['pending' => 1]], [$state('newsletter:3'), $state('system')], 'einzelne gesperrte Domain blockiert die nächsten Läufe nicht');
    } finally {
        proc_terminate($server);
        file_put_contents($config, $original);
        $pdo->exec('DELETE FROM cms_mail_queue');
    }
});

T::run('Früher bezahlte Bestellungen ohne Zahlungszeit gelten nach dem Stornieren nicht als unbezahlt', static function () use ($site, $admin, $insert, $value, $php): void {
    $user = $site->createUser('altkunde', 'Sehr-Langes-Kennwort-1!');
    $order = static function (string $status, array $row = []) use ($insert, $user): int {
        static $number = 0;

        return $insert('orders', $row + ['order_number' => 'ALT-' . ++$number, 'user_id' => $user, 'plan_id' => 901, 'amount' => '10', 'tax_amount' => '0', 'total_amount' => '10', 'status' => $status,
            'email' => 'altkunde@example.test', 'customer_email' => 'altkunde@example.test', 'payment_method' => 'invoice', 'created_at' => '2025-03-01 10:00:00', 'updated_at' => '2025-03-01 10:00:00']);
    };
    $change = static function (int $id, string $status) use ($site, $admin): void {
        $site->request('/admin/orders', $admin, ['csrf_token' => LiveSite::pageToken($site->request('/admin/orders', $admin)['body']), 'action' => 'update_status', 'id' => $id, 'status' => $status]);
    };
    $paid = $order('paid');
    $completed = $order('completed');
    $never = $order('pending');
    foreach ([$paid, $completed, $never] as $id) {
        $change($id, 'cancelled');
    }
    // Vergleich in der Website: `created_at` ist ein TIMESTAMP und hängt von der Sitzungszone ab.
    T::check(str_contains($php('echo "#", CMS\Database::instance()->get_var("SELECT GROUP_CONCAT(CONCAT(status, paid_at = created_at) ORDER BY id) FROM cms_orders WHERE id IN (' . $paid . ', ' . $completed . ')"), "#";'), '#cancelled1,cancelled1#'), 'Bestelldatum beim Stornieren als Zahlungszeit nachgetragen, auch aus dem alten Status „completed“');
    T::same(null, $value('SELECT paid_at FROM cms_orders WHERE id = ?', [$never]), 'nie bezahlt: keine Zahlungszeit');

    $today = $order('pending');
    $change($today, 'paid');
    $at = (string) $value('SELECT paid_at FROM cms_orders WHERE id = ?', [$today]);
    $change($today, 'cancelled');
    T::same([true, $at], [str_starts_with($at, date('Y-')) && $at > '2026-01-01', (string) $value('SELECT paid_at FROM cms_orders WHERE id = ?', [$today])], 'von Hand bezahlt: Zeit der Zahlung, bleibt beim Stornieren');

    // Vor dem Update storniert: Nur das Audit-Log kennt die Zahlung.
    $earlier = $order('cancelled');
    $insert('audit_log', ['category' => 'system', 'action' => 'order.status.updated', 'entity_type' => 'order', 'entity_id' => $earlier, 'metadata' => '{"from_status":"paid","to_status":"cancelled","order_number":"A***"}']);
    T::check(str_contains($php('CMS\Services\OptionStore::getInstance(); update_option("order_unpaid_retention_days", "30"); echo "#" . CMS\Services\Payments\UnpaidOrders::countDue() . "/" . CMS\Services\Payments\UnpaidOrders::countOpen(' . $user . ', "") . "/" . CMS\Services\Payments\UnpaidOrders::eraseForUser(' . $user . ', "altkunde@example.test") . "#";'), '/1/1#'), 'nur die nie bezahlte gilt als offen und wird gelöscht');
    T::same([1, 1, 0, 1], array_map(static fn (int $id): int => (int) $value('SELECT COUNT(*) FROM cms_orders WHERE id = ?', [$id]), [$paid, $completed, $never, $earlier]), 'Belege echter Zahlungen bleiben');
    $php('update_option("order_unpaid_retention_days", "0");');
});

T::run('Medien-API: Umlaute, Leerzeichen und Pluszeichen in der Adresse', static function () use ($pdo, $insert, $php): void {
    $pdo->exec("REPLACE INTO cms_settings (option_name, option_value) VALUES ('content_additional_locales', '[\"fr\"]')");
    $dates = ['status' => 'published', 'author_id' => 1, 'published_at' => '2026-01-02 10:00:00', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-02 10:00:00'];
    $image = static fn (string $url, int $flags = 0): string => (string) json_encode(['blocks' => [['type' => 'image', 'data' => ['file' => ['url' => $url]]]]], $flags);
    $urls = [
        'nt/Bücher 2026/Bild A.jpg' => $image('/uploads/nt/B%C3%BCcher%202026/Bild%20A.jpg'),
        'nt/Kontrolle 1.jpg' => $image('/media-file?path=nt%2FKontrolle+1.jpg'),
        'nt/Maß+Zahl.jpg' => $image('/media-file?path=nt%2FMa%C3%9F%2BZahl.jpg'),
        'nt/Grün-roh.jpg' => $image('/uploads/nt/Grün-roh.jpg'),
        'nt/Grun-roh.jpg' => $image('/uploads/nt/Grun-roh.jpg'),
    ];
    $ids = [];
    foreach (array_values($urls) as $index => $content) {
        $ids[] = $insert('posts', ['title' => "NT{$index}", 'slug' => "nt-{$index}", 'content' => $content] + $dates);
    }
    $mixed = $insert('posts', ['title' => 'NTM', 'slug' => 'nt-m', 'content' => $image('/uploads/nt/sichtbar.jpg'), 'excerpt' => '<img src="/uploads/nt/K%C3%BCche.jpg">'] + $dates);
    $draft = $insert('posts', ['title' => 'NTD', 'slug' => 'nt-d', 'content' => $image('/uploads/nt/Entw%C3%BCrfe.jpg'), 'status' => 'draft'] + $dates);
    $insert('content_translations', ['entity_type' => 'post', 'entity_id' => $mixed, 'locale' => 'fr', 'status' => 'published', 'title' => 'x', 'content_json' => $image('/uploads/nt/Fran%C3%A7ais.jpg'), 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00']);
    $all = implode(',', [...$ids, $mixed, $draft]);
    preg_match('/#(.*)#/s', $php('$index = CMS\Services\Media\MediaUsageIndex::getInstance(); foreach ([' . $all . '] as $id) { $index->reindexContent("post", $id); }
        update_option("media_usage_index_built_at", date("Y-m-d H:i:s"));
        $reader = new CMS\Services\PublicApi\ApiMediaReader(); $sources = [CMS\Services\PublicApi\ApiContentSource::find("posts")]; $out = [];
        foreach ([' . $all . '] as $id) { $out[] = array_column($reader->page($sources, ["de"], $id, 1, 50)["data"], "path"); }
        $out[] = array_column($reader->page($sources, ["de", "fr"], ' . $mixed . ', 1, 50)["data"], "path");
        $page = $reader->page($sources, ["de"], null, 1, 100); $out[] = [$page["total"], count($page["data"])]; $out[] = array_column($page["data"], "path");
        echo "#" . json_encode($out) . "#";'), $match);
    $result = (array) json_decode($match[1] ?? '', true);
    foreach (array_keys($urls) as $index => $path) {
        T::same([$path], $result[$index] ?? null, 'gelistet: ' . $path);
    }
    T::same(['nt/sichtbar.jpg'], $result[5] ?? null, 'Datei nur im Auszug und in einer nicht erlaubten Sprache bleibt draußen');
    T::same([], $result[6] ?? null, 'Entwurf bleibt draußen');
    T::same(['nt/Français.jpg', 'nt/sichtbar.jpg'], $result[7] ?? null, 'erlaubte Sprache: auch deren Bild');
    T::same([$result[8][0] ?? null, []], [$result[8][1] ?? null, array_values(array_diff(array_keys($urls), (array) ($result[9] ?? [])))], 'Gesamtliste vollständig, Anzahl stimmt');
});

T::run('Klassischer Editor: Farben, Ausrichtung und Zeilenhöhe bleiben, anderes CSS nicht', static function () use ($php): void {
    $html = '<p style="text-align:center;margin-left:25px;line-height:1.5;position:fixed">Mitte <span style="color:#ff0000;background-color:#ffe400;font-size:99px">rot</span></p>'
        . '<p><span style="background:url(javascript:alert(1));color:expression(alert(1))">böse</span></p>';
    preg_match('/#A(.*)#B(.*)#C(.*)#D/s', $php('update_option("setting_editor_type", "suneditor"); $editor = CMS\Services\EditorService::getInstance(); $clean = $editor->sanitize(' . var_export($html, true) . ');
        echo "#A", $clean, "#B", $editor->renderContent($clean), "#C", CMS\Services\PurifierService::getInstance()->purify(' . var_export($html, true) . '), "#D"; update_option("setting_editor_type", "editorjs");'), $match);
    $clean = str_replace(' ', '', $match[1] ?? '');
    foreach (['color:#ff0000', 'background-color:#ffe400', 'text-align:center', 'line-height:1.5', 'margin-left:25px'] as $part) {
        T::check(str_contains($clean, $part), 'gespeichert: ' . $part, $match[1] ?? '');
    }
    T::check(preg_match('/position|font-size|url\(|expression|javascript/i', $clean) === 0, 'sonst kein CSS', $match[1] ?? '');
    T::check(str_contains($match[2] ?? '', 'color: #ff0000'), 'Schriftfarbe in der Ausgabe', $match[2] ?? '');
    T::check(($match[3] ?? '') !== '' && !str_contains($match[3], 'style='), 'Standardprofil weiter ohne style');
});

T::run('Forum: Überschrift und Seitentitel der Listen in der Sprache der Adresse', static function () use ($site, $php): void {
    $php('$modules = CMS\Services\CoreModuleService::getInstance(); $states = []; foreach ($modules->getKnownModuleSlugs() as $slug) { $states[$slug] = $modules->isModuleEnabled($slug); } $states["community"] = true; $modules->updateModuleStates($states);');
    $jar = $site->newJar();
    $read = static function (string $path) use ($site, $jar): array {
        $page = $site->request($path, $jar);
        preg_match('~<title>(.*?)</title>~s', $page['body'], $title);
        preg_match('~<h1>(.*?)</h1>~s', $page['body'], $heading);

        return [$page['status'], html_entity_decode($heading[1] ?? ''), str_contains(html_entity_decode($title[1] ?? ''), ($heading[1] ?? '-') . ' – Community')];
    };
    foreach (['/en/forum/new' => 'New topics', '/en/forum/active' => 'Active topics', '/en/forum/unanswered' => 'Unanswered topics', '/en/forum/search?q=netz' => 'Search',
        '/forum/neu' => 'Neue Themen', '/forum/aktiv' => 'Aktive Themen', '/forum/unbeantwortet' => 'Unbeantwortete Themen', '/forum/suche?q=netz' => 'Suche'] as $path => $heading) {
        T::same([200, $heading, true], $read($path), $path);
    }
});

T::run('Passwortabfrage bei nicht erreichbarem Verzeichnis: lokales Admin-Passwort nicht unbegrenzt probierbar', static function () use ($site, $pdo, $value): void {
    if (!extension_loaded('ldap')) {
        T::info('ohne PHP-Erweiterung ldap übersprungen');

        return;
    }
    $password = 'Lokal-Notfall-2026!';
    foreach (['chef' => 'admin', 'redaktion' => 'editor'] as $name => $role) {
        $pdo->exec("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES (" . $site->createUser($name, $password, $role) . ", 'ldap_dn', 'uid={$name},dc=example,dc=test')");
    }
    $config = $site->dir . '/config/app.php';
    $before = (string) file_get_contents($config);
    $constants = ['LDAP_HOST' => '127.0.0.1', 'LDAP_PORT' => 9, 'LDAP_BASE_DN' => 'dc=example,dc=test', 'LDAP_USERNAME' => 'cn=admin,dc=example,dc=test', 'LDAP_PASSWORD' => 'x', 'LDAP_USE_SSL' => false, 'LDAP_USE_TLS' => false, 'LDAP_TIMEOUT' => 1];
    file_put_contents($config, (string) preg_replace('/^declare\(strict_types=1\);$/m', '$0' . "\nforeach (" . var_export($constants, true) . ' as $ldapName => $ldapValue) { define($ldapName, $ldapValue); }', $before, 1));
    sleep(3); // OPcache des Servers prüft Dateien alle zwei Sekunden
    $text = static fn (string $html): string => html_entity_decode(strip_tags($html));
    $try = static function (string $jar, string $password) use ($site, $text): string {
        $page = $site->request('/member/security', $jar)['body'];
        $token = preg_match('/name="action" value="sessions_revoke_all">\s*<input type="hidden" name="csrf_token" value="([^"]+)"/', $page, $m) === 1 ? $m[1] : '';
        $site->request('/member/security', $jar, ['action' => 'sessions_revoke_all', 'csrf_token' => $token, 'current_password' => $password]);

        return $text($site->request('/member/security', $jar)['body']);
    };
    $attempts = static fn (): int => (int) $value("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'reauth'");
    $audits = static fn (): int => (int) $value("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'reauth_failed'");
    try {
        $jar = (string) $site->login('chef', $password);
        T::check(str_contains($try($jar, "Falsch-0000!\0"), 'Bitte das aktuelle Passwort eingeben.'), 'Nullbyte: abgewiesen, bevor das Verzeichnis gefragt wird');
        T::check(str_contains($try($jar, $password . "\0"), 'Bitte das aktuelle Passwort eingeben.'), 'auch beim richtigen Passwort');
        for ($i = 1; $i <= 10; $i++) {
            $answer = $try($jar, "Falsch-{$i}-2026!");
        }
        T::check(str_contains($answer, 'gerade nicht erreichbar'), 'Meldung nennt weiter den Ausfall');
        T::same([10, 10], [$attempts(), $audits()], 'jeder Versuch gezählt und protokolliert');
        T::check(str_contains($try($jar, $password), 'Zu viele Fehlversuche'), 'danach gesperrt, auch mit dem richtigen Passwort');

        $pdo->exec('DELETE FROM cms_login_attempts');
        T::check(str_contains($try((string) $site->login('redaktion', $password), 'Verzeichnis-Passwort'), 'gerade nicht erreichbar'), 'reines Firmenkonto: Ausfall gemeldet');
        T::same(0, $attempts(), 'und nicht gezählt');
    } finally {
        file_put_contents($config, $before);
    }
});

$errors = preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|\[ERROR\]/', explode("\n", $site->logs())) ?: [];
// Die Ablehnungen des Mail-Servers sind beabsichtigt und werden als Fehler protokolliert.
$errors = array_filter($errors, static fn (string $line): bool => preg_match('/\[mail(\.queue)?\] (.*(send as this sender|Relay access denied|Mail-Queue-Batch abgebrochen))/', $line) !== 1);
T::same('', trim(implode("\n", $errors)), 'Protokolle ohne unerwartete Fehler');
