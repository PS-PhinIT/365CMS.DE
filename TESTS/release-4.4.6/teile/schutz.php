<?php
/**
 * Release 4.4.6, Schutz und Verlässlichkeit: Firewall, Spamschutz, Einstellungsformulare, Rollen- und Forenmatrix, Rollenverweise,
 * Mail-Warteschlange, Newsletter, Papierkorb, Auskunft, Cookie-Texte und Kontraste.
 */

declare(strict_types=1);

$repo = dirname(__DIR__, 3);

/** Kontrast zweier Farben `#rrggbb` nach WCAG. */
$contrast = static function (string $a, string $b): float {
    $luminance = static function (string $hex): float {
        $sum = 0.0;
        foreach ([[1, .2126], [3, .7152], [5, .0722]] as [$offset, $weight]) {
            $channel = hexdec(substr($hex, $offset, 2)) / 255;
            $sum += $weight * ($channel <= .04045 ? $channel / 12.92 : (($channel + .055) / 1.055) ** 2.4);
        }

        return $sum;
    };
    $values = [$luminance($a), $luminance($b)];

    return (max($values) + .05) / (min($values) + .05);
};

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());

    return;
}

$site = LiveSite::start('audit446schutz');
$jar = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$pdo = $site->pdo();
$value = static function (string $sql, array $params = []) use ($pdo): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
};
$option = static fn (string $name): string => (string) $value('SELECT option_value FROM cms_settings WHERE option_name = ?', [$name]);
$setOption = static function (string $name, string $stored) use ($pdo): void {
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)')->execute([$name, $stored]);
};
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare('INSERT INTO cms_' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$php = static fn (string $code): string => trim($site->runPhp('require_once ABSPATH . "assets/autoload.php"; require_once ABSPATH . "includes/functions.php"; ' . $code));

/** Felder des POST-Formulars mit diesem `action`-Wert, wie ein Browser sie sendet. */
$form = static function (string $html, string $action): array {
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xpath = new DOMXPath($document);
    $node = $xpath->query("//form[.//input[@name='action' and @value='$action']]")->item(0);
    $fields = [];
    foreach ($node === null ? [] : $xpath->query('.//input|.//select|.//textarea', $node) as $field) {
        $name = $field->getAttribute('name');
        $type = $field->nodeName === 'input' ? strtolower($field->getAttribute('type')) : $field->nodeName;
        if ($name === '' || $field->hasAttribute('disabled') || in_array($type, ['file', 'submit', 'button'], true)
            || (in_array($type, ['checkbox', 'radio'], true) && !$field->hasAttribute('checked'))) {
            continue;
        }
        $content = $field->getAttribute('value');
        if ($type === 'textarea') {
            $content = $field->textContent;
        } elseif ($type === 'select') {
            $selected = $xpath->query('.//option[@selected]', $field)->item(0) ?? $xpath->query('.//option', $field)->item(0);
            $content = $selected === null ? '' : $selected->getAttribute('value');
        }
        if (str_ends_with($name, '[]')) {
            $name = substr($name, 0, -2) . '[' . count(array_filter(array_keys($fields), static fn ($key): bool => str_starts_with((string) $key, substr($name, 0, -2) . '['))) . ']';
        }
        $fields[$name] = $content;
    }

    return $fields;
};
/** Formular absenden; liefert den Text der Meldung. */
$send = static function (string $path, array $post) use ($site, &$jar): string {
    $answer = $site->request($path, $jar, $post);
    if ($answer['location'] !== '') {
        $answer = $site->request((string) preg_replace('~^https?://[^/]+~', '', $answer['location']), $jar);
    }
    preg_match_all('/<div[^>]*class="[^"]*alert alert-(success|danger|warning|info)[^"]*"[^>]*>(.*?)<\/div>/s', $answer['body'], $alerts, PREG_SET_ORDER);

    return html_entity_decode((string) preg_replace('/\s+/', ' ', strip_tags(implode(' ', array_map(static fn (array $alert): string => $alert[1] . ':' . $alert[2], $alerts)))));
};
$save = static fn (string $path, string $action, array $changes): string => $send($path, array_replace($form($site->request($path, $jar)['body'], $action), $changes));

T::run('Firewall: Schreibweisen, Simulation, viele Regeln und die eigene Adresse', static function () use ($site, $jar, $pdo, $value, $setOption, $insert, $save, $php): void {
    $rule = static fn (string $type, string $content, string $mode = 'enforce'): int => $insert('firewall_rules', ['rule_type' => $type, 'value' => $content, 'rule_mode' => $mode, 'is_active' => 1]);
    $setOption('firewall_enabled', '1');
    $status = static fn (): int => $site->request('/', $site->newJar())['status'];

    $rule('block_range', '127.0.0.0/8', 'simulate');
    T::same(200, $status(), 'nur Simulation: Seite kommt');
    T::check((int) $value("SELECT COUNT(*) FROM cms_security_log WHERE action = 'simulated'") > 0, 'Simulationstreffer steht im Protokoll');
    $rule('block_ip', '127.0.0.1');
    T::same(403, $status(), 'scharfe Regel nach der Simulation sperrt');
    $pdo->exec('DELETE FROM cms_firewall_rules');

    $rule('block_ip', '::ffff:127.0.0.1');
    T::same(403, $status(), 'Sperre in IPv6-Schreibweise trifft die IPv4-Adresse');
    $rule('allow_ip', '::FFFF:127.0.0.1');
    T::same(200, $status(), 'Erlaubnis in anderer Schreibweise hat Vorrang');
    $pdo->exec('DELETE FROM cms_firewall_rules');

    $pdo->exec("INSERT INTO cms_firewall_rules (rule_type, value, rule_mode, is_active) VALUES " . implode(', ', array_map(static fn (int $i): string => "('block_ip', '10.9." . intdiv($i, 250) . '.' . $i % 250 . "', 'enforce', 1)", range(1, 520))));
    $rule('block_ip', '127.0.0.1');
    T::same(403, $status(), 'Regel nach 520 anderen wirkt');
    $pdo->exec('DELETE FROM cms_firewall_rules');

    $matches = json_decode($php('echo json_encode(array_map(static fn ($v) => CMS\Services\SecurityRuntimeService::ruleMatches("block_ip", $v, "2001:db8::1", "", ""), ["2001:DB8::1", "2001:0db8:0:0:0:0:0:1", "2001:db8::2"]));'), true);
    T::same([true, true, false], $matches, 'drei Schreibweisen einer IPv6-Adresse');

    foreach ([['block_ip', '127.0.0.1'], ['block_range', '127.0.0.0/8'], ['block_range', '0.0.0.0/0']] as [$type, $content]) {
        $message = $save('/admin/firewall', 'add_rule', ['rule_type' => $type, 'rule_value' => $content, 'rule_mode' => 'enforce']);
        T::check(str_contains($message, 'aussperren'), "Selbstsperre abgelehnt: $type $content", $message);
    }
    T::same(0, (int) $value('SELECT COUNT(*) FROM cms_firewall_rules'), 'keine Regel angelegt');
    $save('/admin/firewall', 'add_rule', ['rule_type' => 'block_ip', 'rule_value' => '2001:DB8:0:0::7', 'rule_mode' => 'enforce']);
    T::same('2001:db8::7', $value('SELECT value FROM cms_firewall_rules'), 'fremde Adresse angelegt, einheitlich geschrieben');
    $pdo->exec('DELETE FROM cms_firewall_rules');

    // Die Erlaubnisregel hält die Tür offen: Sie lässt sich erst entfernen, wenn keine scharfe Regel mehr trifft.
    $allow = $rule('allow_ip', '127.0.0.1');
    $block = $rule('block_range', '127.0.0.0/8');
    foreach (['toggle_rule', 'delete_rule'] as $action) {
        $message = $save('/admin/firewall', $action, ['id' => $allow]);
        T::check(str_contains($message, 'aussperren'), "Erlaubnisregel bleibt: $action", $message);
    }
    T::same(1, (int) $value('SELECT is_active FROM cms_firewall_rules WHERE id = ?', [$allow]), 'Erlaubnisregel gilt weiter');
    $setOption('firewall_enabled', '0');
    $pdo->exec("UPDATE cms_firewall_rules SET is_active = 0 WHERE id = $allow");
    $message = $save('/admin/firewall', 'save_settings', ['firewall_enabled' => '1']);
    T::check(str_contains($message, 'aussperren'), 'Einschalten der Firewall sperrt nicht aus', $message);
    $message = $save('/admin/firewall', 'apply_baseline_profile', ['baseline_profile' => 'production']);
    T::check(str_contains($message, 'aussperren'), 'Härtungsprofil sperrt nicht aus', $message);
    T::same('0', (string) $value("SELECT option_value FROM cms_settings WHERE option_name = 'firewall_enabled'"), 'Firewall bleibt aus');
    $pdo->exec("UPDATE cms_firewall_rules SET is_active = 1 WHERE id = $allow");
    $save('/admin/firewall', 'save_settings', ['firewall_enabled' => '1']);
    T::same('1', (string) $value("SELECT option_value FROM cms_settings WHERE option_name = 'firewall_enabled'"), 'mit Erlaubnisregel geht es');
    $save('/admin/firewall', 'delete_rule', ['id' => $block]);
    $save('/admin/firewall', 'delete_rule', ['id' => $allow]);
    T::same(0, (int) $value('SELECT COUNT(*) FROM cms_firewall_rules'), 'ohne scharfe Regel lässt sich auch die Erlaubnis löschen');
});

T::run('Spamschutz: Sperrliste kennt eine Adresse in jeder Schreibweise', static function () use ($insert, $php, $save, $value): void {
    $save('/admin/antispam', 'add_blacklist', ['type' => 'ip', 'value' => '2001:DB8::9', 'bl_type' => 'ip', 'bl_value' => '2001:DB8::9']);
    T::same('2001:db8::9', $value("SELECT value FROM cms_spam_blacklist WHERE type = 'ip'"), 'Eintrag wird einheitlich gespeichert');
});

T::run('Einstellungen: leere und unbrauchbare Angaben behalten den bisherigen Wert', static function () use ($site, $jar, $option, $setOption, $save, $send, $form, $php): void {
    $kept = static function (string $path, string $action, string $field, string $good, string $label, ?string $name = null) use ($option, $save): void {
        $save($path, $action, [$field => $good]);
        $before = $option($name ?? $field);
        T::check(str_ends_with($before, $good), "$field gespeichert", $before);
        foreach (['', 'abc'] as $bad) {
            $message = $save($path, $action, [$field => $bad]);
            T::same($before, $option($name ?? $field), "$field bleibt bei „{$bad}“");
            T::check(str_contains($message, $label), "Meldung nennt $label", $message);
        }
    };
    $kept('/admin/firewall', 'save_settings', 'firewall_rate_limit', '300', 'Rate');
    $kept('/admin/antispam', 'save_settings', 'antispam_min_time', '7', 'Mindestzeit');
    T::same('300', $option('firewall_rate_limit'), 'Rate-Limit steht noch auf 300');
    $kept('/admin/packages', 'save_package_settings', 'tax_rate', '7', 'Steuersatz');
    $kept('/admin/packages', 'save_package_settings', 'grace_period_days', '44', 'Kulanzzeit');
    $kept('/admin/invoices', 'settings', 'start_number', '2044', 'Startnummer', 'invoices.start_number');
    $kept('/admin/ai-settings', 'save_quotas', 'daily_requests_per_user', '33', 'Anfragen pro Nutzer', 'ai.quotas.daily_requests_per_user');
    $kept('/admin/seo-sitemap', 'save_sitemap_settings', 'pages_priority', '0.7', 'Pages Priority', 'seo_sitemap_pages_priority');

    // Übrige Seiten: gelesen wird das Feld im Formular, wie es der Admin danach sieht.
    foreach ([
        ['/admin/media?tab=settings', 'save_settings', ['max_upload_size' => '21', 'avif_speed' => '3', 'jpeg_quality' => '77', 'thumbnail_medium_h' => '222'], 'JPEG-Qualität'],
        ['/admin/ai-settings', 'save_logging', ['retention_days' => '61'], 'Aufbewahrung'],
        ['/admin/data-retention', 'save_comment_ips', ['comment_ip_days' => '20'], 'Frist in Tagen'],
        ['/admin/search-index?tab=settings', 'save_settings', ['stats_retention_days' => '20'], 'Aufbewahrung'],
        ['/admin/newsletter?section=settings', 'save_settings', ['confirm_expiry_days' => '21'], 'Unbestätigte Anmeldungen'],
        ['/admin/forms?tab=settings', 'save_settings', ['forms[retention_days]' => '0'], ''],
        ['/admin/downloads?tab=settings', 'save_settings', ['settings[max_size_mb]' => '21', 'settings[stats_retention_days]' => '27'], 'Rohdaten aufbewahren'],
        ['/admin/knowledgebase?section=settings', 'save_settings', ['max_links_per_page' => '13'], 'Max. Links'],
        ['/admin/landing-page?tab=content', 'save_content', ['posts_count' => '21'], 'Anzahl Beiträge'],
        ['/admin/landing-page?tab=design', 'save_design', ['card_border_radius' => '20'], 'Kartenradius'],
        ['/admin/invoices', 'settings', ['start_number' => '21'], 'Startnummer'],
        ['/admin/monitor-email-alerts', 'save_alert_settings', ['alerts_cooldown_minutes_error' => '25', 'alerts_backup_max_age_hours' => '21'], 'Sicherung höchstens alt'],
    ] as [$path, $action, $fields, $label]) {
        $save($path, $action, $fields);
        $shown = static fn (): array => array_intersect_key($form($site->request($path, $jar)['body'], $action), $fields);
        T::same($fields, $shown(), "$path: gespeichert");
        $message = $save($path, $action, array_fill_keys(array_keys($fields), ''));
        T::same($fields, $shown(), "$path: geleerte Zahlen behalten den Wert");
        if ($label === '') {
            continue;
        }
        T::check(str_contains($message, 'Nicht übernommen') && str_contains($message, $label), "$path: Meldung nennt $label", $message);
    }
    $errors = $php('echo implode(" ", CMS\Services\Forms\FormSettings::save(["retention_days" => ""] + CMS\Services\Forms\FormSettings::all())["errors"]);');
    T::check(str_contains($errors, 'Löschfrist'), 'Formulare: Hinweisliste nennt die Löschfrist', $errors);
    $policy = static function (string $length, string $history, string $age) use ($site, $jar, $send): string {
        preg_match('~<form[^>]*>(?:(?!</form>).)*name="form" value="password_policy".*?</form>~s', $site->request('/admin/settings?tab=security', $jar)['body'], $html);
        preg_match('/name="csrf_token" value="([^"]+)"/', $html[0] ?? '', $token);

        return $send('/admin/settings?tab=security', ['form' => 'password_policy', 'csrf_token' => $token[1] ?? '', 'require_digit' => '1', 'min_length' => $length, 'history' => $history, 'max_age_days' => $age]);
    };
    $policy('16', '7', '90');
    $message = $policy('', '', '');
    T::same(['16', '7', '90'], array_map(static fn (string $key): string => $option('password_policy.' . $key), ['min_length', 'history', 'max_age_days']), 'Passwortrichtlinie bleibt streng');
    T::check(str_contains($message, 'Mindestlänge'), 'Meldung nennt die Mindestlänge', $message);

    // Unbrauchbare Adressen: je Feld ein gültiger Wert, dann ein ungültiger; ein leeres Feld löscht weiterhin.
    foreach ([
        ['/admin/packages', 'save_package_settings', 'notification_email', 'gut@example.test', 'kaputt@@ x', 'Benachrichtigungs-E-Mail'],
        ['/admin/legal-sites', 'save_profile', 'legal_profile_website', 'https://gut.example/seite', 'htp:/ kaputt <>', 'Website'],
        ['/admin/legal-sites', 'save_profile', 'legal_profile_privacy_contact_email', 'schutz@example.test', 'kaputt@@ x', 'Datenschutz-E-Mail'],
    ] as [$path, $action, $field, $good, $bad, $label]) {
        $required = $path === '/admin/legal-sites' ? ['legal_profile_email' => 'pflicht@example.test', 'legal_profile_street' => 'Weg 1', 'legal_profile_postal_code' => '12345', 'legal_profile_city' => 'Ort', 'legal_profile_legal_form' => 'GmbH', 'legal_profile_company_name' => 'Firma', 'legal_profile_managing_director' => 'Eva Muster'] : [];
        $save($path, $action, [$field => $good] + $required);
        T::same($good, $option($field), "$field gespeichert");
        $message = $save($path, $action, [$field => $bad] + $required);
        T::same($good, $option($field), "$field bleibt nach unbrauchbarer Eingabe");
        T::check(str_contains($message, 'Nicht übernommen') && str_contains($message, $label), "Meldung nennt $label", $message);
        $save($path, $action, [$field => ''] + $required);
        T::same('', $option($field), "$field lässt sich leeren");
    }

    // Farben: Inhaltsverzeichnis und Mitglieder-Dashboard.
    $colors = 0;
    foreach (['/admin/table-of-contents', '/admin/member-dashboard-design'] as $path) {
        $fields = array_keys(array_filter($form($site->request($path, $jar)['body'], 'save'), static fn (string $content): bool => preg_match('/^#[0-9a-f]{6}$/i', $content) === 1));
        T::check($fields !== [], "$path hat Farbfelder");
        $save($path, 'save', array_fill_keys($fields, '#123456'));
        $message = $save($path, 'save', array_fill_keys($fields, 'rotx'));
        $now = $form($site->request($path, $jar)['body'], 'save');
        T::same([], array_filter($fields, static fn (string $field): bool => ($now[$field] ?? '') !== '#123456'), "$path: alle Farben bleiben");
        T::check(str_contains($message, 'Nicht übernommen'), "$path: Meldung nennt die Felder", $message);
    }
});


T::run('Rollenmatrix: nur geänderte Rechte, alter Tab und gekürztes Formular', static function () use ($site, $jar, $pdo, $value, $send, $form): void {
    $granted = static fn (string $role): int => (int) $value('SELECT COALESCE(SUM(granted), 0) FROM cms_role_permissions WHERE role = ?', [$role]);
    $page = static fn (): string => $site->request('/admin/roles', $jar)['body'];
    $send('/admin/roles', ['action' => 'reset_permissions', 'csrf_token' => LiveSite::csrfToken($page())]);
    $rows = (int) $value('SELECT COUNT(*) FROM cms_role_permissions');
    T::check($rows > 100, 'Standardrechte stehen als Zeilen');

    $oldTab = $form($page(), 'save_permissions');
    $send('/admin/roles', ['action' => 'add_role', 'role_slug' => 'redaktion', 'copy_role' => 'editor'] + $form($page(), 'add_role'));
    $before = $granted('redaktion');
    T::check($before > 5, 'neue Rolle hat Rechte');
    $send('/admin/roles', $oldTab);
    T::same($before, $granted('redaktion'), 'alter Tab nimmt der neuen Rolle nichts weg');

    // Mit JavaScript: nur die Änderungen in einem Feld.
    $token = ['csrf_token' => LiveSite::csrfToken($page()), 'action' => 'save_permissions'];
    $message = $send('/admin/roles', $token + ['matrix_changes' => json_encode([['redaktion', 'media.view', '0'], ['admin', 'media.view', '0'], ['weg', 'media.view', '1']])]);
    T::same(0, (int) $value("SELECT granted FROM cms_role_permissions WHERE role = 'redaktion' AND capability = 'media.view'"), 'Recht entzogen');
    T::same($before - 1, $granted('redaktion'), 'die übrigen Rechte bleiben');
    T::same(0, (int) $value("SELECT COUNT(*) FROM cms_role_permissions WHERE role = 'weg'"), 'gelöschte Rolle entsteht nicht neu');
    T::check(str_contains($message, 'nicht mehr gibt'), 'Meldung nennt übersprungene Rollen', $message);

    // Ohne JavaScript: vollständiges Formular.
    $post = $form($page(), 'save_permissions');
    T::check(isset($post['permissions[redaktion][posts.view]']) && !isset($post['permissions[admin][posts.view]']), 'Formular ohne Admin-Felder');
    unset($post['permissions[redaktion][posts.view]']);
    $send('/admin/roles', $post);
    T::same($before - 2, $granted('redaktion'), 'ohne JavaScript: genau ein Recht entzogen');

    // Mehr Felder als max_input_vars: PHP schneidet ab, das letzte Feld fehlt.
    $sum = (int) $value('SELECT SUM(granted) FROM cms_role_permissions');
    $post = $form($page(), 'save_permissions');
    unset($post['matrix_end']);
    $message = $send('/admin/roles', array_slice($post, 0, 40));
    T::check(str_contains($message, 'unvollständig'), 'gekürztes Formular wird abgelehnt', $message);
    T::same($sum, (int) $value('SELECT SUM(granted) FROM cms_role_permissions'), 'nichts verloren');
});

T::run('Rolle umbenennen und löschen: Verweise ziehen mit', static function () use ($site, $jar, $pdo, $value, $option, $setOption, $insert, $send, $form): void {
    $roles = static fn (array $post): string => $send('/admin/roles', $post + ['csrf_token' => LiveSite::csrfToken($site->request('/admin/roles', $jar)['body'])]);
    $roles(['action' => 'add_role', 'role_slug' => 'buchhaltung', 'copy_role' => 'member']);
    $site->createUser('berta', 'Berta-Passwort-2026!', 'buchhaltung', 'berta@example.test');
    $setOption('mfa_policy.enforced_roles', '["buchhaltung"]');
    $setOption('auth_entra.role_mapping', '[{"type":"role","value":"Fibu","role":"buchhaltung"},{"type":"role","value":"Red","role":"editor"}]');
    $setOption('auth_entra.default_role', 'buchhaltung');
    $setOption('member_default_role', 'buchhaltung');
    $setOption('ai.quotas.roles', 'json:{"buchhaltung":{"requests":5,"chars":500}}');
    $download = $insert('downloads_items', ['title' => 'Liste', 'slug' => 'liste', 'access_level' => 'roles', 'access_roles' => '["buchhaltung"]', 'status' => 'published']);
    $insert('custom_field_groups', ['name' => 'Intern', 'slug' => 'intern', 'target_types_json' => '["post"]', 'settings_json' => '{"locations":{"categories":[],"templates":[],"roles":["buchhaltung"]}}']);
    $state = static fn (): array => [
        $option('mfa_policy.enforced_roles'), json_decode($option('auth_entra.role_mapping'), true)[0]['role'] ?? '', $option('auth_entra.default_role'), $option('member_default_role'),
        $option('ai.quotas.roles'), $value('SELECT access_roles FROM cms_downloads_items WHERE id = ?', [$download]), json_decode((string) $value("SELECT settings_json FROM cms_custom_field_groups WHERE slug = 'intern'"), true)['locations']['roles'],
    ];

    $message = $roles(['action' => 'update_role', 'current_role' => 'buchhaltung', 'role_slug' => 'finanzen']);
    T::check(str_contains($message, 'aktualisiert'), 'umbenannt', $message);
    T::same(['["finanzen"]', 'finanzen', 'finanzen', 'finanzen', 'json:{"finanzen":{"requests":5,"chars":500}}', '["finanzen"]', ['finanzen']], $state(), 'alle Verweise nennen die neue Rolle');
    $berta = $site->login('berta', 'Berta-Passwort-2026!');
    T::check(str_contains($site->request('/member/profile', $berta)['location'], '/mfa-setup'), 'MFA-Zwang gilt für die umbenannte Rolle weiter');
    T::check((int) $value("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'users.role.references'") === 1, 'Änderung steht im Audit-Protokoll');

    $message = $roles(['action' => 'delete_role', 'role_slug' => 'finanzen', 'delete_role' => 'finanzen', 'fallback_role' => 'member']);
    T::check(str_contains($message, 'gelöscht') && str_contains($message, 'zweitem Faktor'), 'Löschen nennt den entfallenen MFA-Zwang', $message);
    T::same(['[]', 'editor', 'member', 'member', 'json:[]', null, ['admin']], $state(), 'Verweise auf die gelöschte Rolle sind weg');
    T::same('roles', $value('SELECT access_level FROM cms_downloads_items WHERE id = ?', [$download]), 'der Download bleibt gesperrt');
});

T::run('Forenmatrix: Rechte nicht gezeigter Rollen und gekürzte Formulare', static function () use ($site, $jar, $value, $setOption, $insert, $send, $save, $form): void {
    $setOption('core_modules.community', '1');
    $forum = $insert('community_forums', ['slug' => 'allgemein', 'title' => 'Allgemein']);
    $path = '/admin/community-permissions?forum_id=' . $forum;
    $insert('community_forum_permissions', ['forum_id' => $forum, 'subject_type' => 'role', 'subject_key' => 'editor', 'permissions_json' => '{"read":1}']);
    $oldTab = $form($site->request($path, $jar)['body'], 'save_permissions');
    T::check(count($oldTab) > 20, 'Formular gefunden', (string) count($oldTab));
    $insert('community_forum_permissions', ['forum_id' => $forum, 'subject_type' => 'role', 'subject_key' => 'spaeter', 'permissions_json' => '{"read":0}']);
    $of = static fn (string $role): string => (string) $value('SELECT permissions_json FROM cms_community_forum_permissions WHERE forum_id = ? AND subject_key = ?', [$forum, $role]);

    $message = $send('/admin/community-permissions', array_slice($oldTab, 0, 12));
    T::check(str_contains($message, 'unvollständig'), 'gekürztes Formular wird abgelehnt', $message);
    $oldTab['csrf_token'] = $form($site->request($path, $jar)['body'], 'save_permissions')['csrf_token'];
    T::same('{"read":1}', $of('editor'), 'gekürztes Formular ändert nichts');
    $oldTab['perm[role:author][read]'] = '0';
    $send('/admin/community-permissions', $oldTab);
    T::same(['{"read":1}', '{"read":0}', '{"read":0}'], [$of('editor'), $of('author'), $of('spaeter')], 'Änderung gespeichert, nicht gezeigte Rolle behalten');
    $post = array_filter($oldTab, static fn (string $name): bool => !str_starts_with($name, 'perm['), ARRAY_FILTER_USE_KEY);
    $post['matrix_changes'] = '[["role:editor","read","0"]]';
    $post['csrf_token'] = $form($site->request($path, $jar)['body'], 'save_permissions')['csrf_token'];
    $send('/admin/community-permissions', $post);
    T::same('{"read":0}', $of('editor'), 'mit JavaScript: einzelne Änderung');
    $save('/admin/community-settings', 'save_settings', ['s_topics_per_page' => '33']);
    $message = $save('/admin/community-settings', 'save_settings', ['s_topics_per_page' => '']);
    T::check(str_contains($message, 'Nicht übernommen') && $form($site->request('/admin/community-settings', $jar)['body'], 'save_settings')['s_topics_per_page'] === '33', 'geleertes Zahlenfeld behält den Wert', $message);
});


T::run('Matrix im Browser sendet nur die Änderungen', static function () use ($site, $value): void {
    $node = trim((string) shell_exec('command -v node 2>/dev/null'));
    exec(escapeshellarg($node !== '' ? $node : 'false') . ' -e ' . escapeshellarg("require('fs').accessSync(require('playwright').chromium.executablePath())") . ' 2>/dev/null', $lines, $missing);
    if ($missing !== 0) {
        T::info('Browserteil übersprungen: Node.js mit Playwright fehlt.');

        return;
    }
    $sum = (int) $value('SELECT SUM(granted) FROM cms_role_permissions');
    $output = [];
    exec(implode(' ', array_map('escapeshellarg', [$node, dirname(__DIR__) . '/matrix-browser.cjs', $site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD])) . ' 2>&1', $output, $code);
    T::same(0, $code, 'Browserlauf ohne Fehler: ' . implode(' ', $output));
    T::same('{"changes":"[[\"editor\",\"posts.view\",\"0\"]]","cells":0}', (string) end($output), 'gesendet wurde eine Änderung und keine einzelne Zelle');
    T::same($sum - 1, (int) $value('SELECT SUM(granted) FROM cms_role_permissions'), 'genau ein Recht entzogen');
});

T::run('Mail-Warteschlange: abgelehnter Absender hält Mails offen, ein fehlender Anhang nicht', static function () use ($site, $repo, $pdo, $value, $php): void {
    $answer = $site->dir . '/private/smtp-antwort';
    file_put_contents($answer, '250 Ok');
    $server = proc_open([PHP_BINARY, $repo . '/TESTS/release-4.4.4/smtp-reject.php', $answer], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $port = (int) fgets($pipes[1]);
    $config = $site->dir . '/config/app.php';
    $original = (string) file_get_contents($config);
    $code = (string) preg_replace("/^(?:defined\('SMTP_[A-Z_]+'\) \|\| )?define\('SMTP_[A-Z_]+',.*\);\R/m", '', $original);
    file_put_contents($config, (string) preg_replace('/declare\(strict_types=1\);\R/', "$0\ndefine('SMTP_HOST', '127.0.0.1');\ndefine('SMTP_PORT', $port);\ndefine('SMTP_USER', '');\ndefine('SMTP_PASS', '');\ndefine('SMTP_ENCRYPTION', '');\ndefine('SMTP_FROM_EMAIL', 'cms@example.test');\ndefine('SMTP_FROM_NAME', 'Test');\n", $code, 1));
    $run = static function (string $reply, array $jobs) use ($answer, $pdo, $php): array {
        file_put_contents($answer, $reply);
        $pdo->exec('DELETE FROM cms_mail_queue');
        $pdo->exec("DELETE FROM cms_settings WHERE option_name LIKE '%queue_rate_window%'");
        foreach ($jobs as $index => $job) {
            $pdo->prepare("INSERT INTO cms_mail_queue (recipient, subject, body, headers, content_type, source, status, available_at, created_at, attachment_path, error_category) VALUES (?, 'S', 'B', '[]', 'text/plain', 'test', 'pending', '2026-01-01', ?, ?, ?)")
                ->execute(["m$index@example.test", date('Y-m-d H:i:s', time() - ($job['age'] ?? 0)), $job['file'] ?? null, $job['category'] ?? null]);
        }
        $php('CMS\Services\MailQueueService::getInstance()->processDueJobs(10, "test", true);');

        return $pdo->query('SELECT status FROM cms_mail_queue ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    };
    try {
        foreach ([
            '553 5.7.1 <cms@example.test>: Sender address rejected: not owned by user web1',
            '550 5.7.60 SMTP; Client does not have permissions to send as this sender',
            '554 5.7.1 Service unavailable; Client host [192.0.2.1] blocked using blocklist',
        ] as $reply) {
            T::same(['pending', 'pending', 'pending'], $run($reply, [[], [], []]), 'bleiben offen: ' . substr($reply, 0, 60));
            T::same(0, (int) $value('SELECT MAX(attempts) FROM cms_mail_queue'), 'kein Versuch gezählt');
        }
        T::same(['failed', 'pending'], $run('553 5.7.1 Sender address rejected', [['age' => 4 * 86400, 'category' => 'configuration'], []]), 'nach drei Tagen wird aufgegeben, die nächste bleibt offen');
        T::same(['pending', 'pending'], $run('553 5.7.1 Sender address rejected', [['age' => 4 * 86400], []]), 'die erste Ablehnung gibt auch eine alte Mail nicht auf');
        T::same(['failed', 'failed'], $run('550 5.7.1 <info@tenant.example>: Mailbox not available', [[], []]), 'eine Empfängeradresse in der Antwort zählt nicht als Absenderfehler');
        T::same(['failed', 'failed'], $run('550 5.1.1 <m@example.test>: user unknown', [[], []]), 'unbekannter Empfänger ist weiter endgültig');
        T::same(['failed', 'failed'], $run('550 5.1.1 <m@example.test>: user unknown', [['file' => $site->dir . '/private/fehlt.pdf'], []]), 'fehlender Anhang hält den Lauf nicht an');
    } finally {
        proc_terminate($server);
        file_put_contents($config, $original);
        $pdo->exec('DELETE FROM cms_mail_queue');
    }
});

T::run('Newsletter: Abmelden, Löschen und Stoppen erreichen die Warteschlange', static function () use ($site, $jar, $pdo, $value, $php): void {
    $site->request('/admin/newsletter', $jar);
    $hooks = 'CMS\Services\FeatureHooks\NewsletterHooks::register(); ';
    $start = static fn (string $name): int => (int) $php($hooks . '$r = CMS\Services\Newsletter\NewsletterRepository::instance();
        for ($i = 1; $i <= 6; $i++) { $r->saveSubscriber(["email" => "p$i@example.test", "status" => "active", "locale" => "de"]); }
        $c = $r->saveCampaign(["name" => "' . $name . '", "subject" => "Ausgabe", "content_html" => "<p>Hallo</p>", "is_public" => 0]);
        CMS\Services\Newsletter\NewsletterDispatcher::start((int) $c["id"]); CMS\Services\Newsletter\NewsletterDispatcher::run(5); echo (int) $c["id"];');
    $queued = static fn (string $address): int => (int) $value("SELECT COUNT(*) FROM cms_mail_queue WHERE recipient = ? AND status = 'pending'", [$address]);

    $campaign = $start('Eins');
    T::same(5, (int) $value("SELECT COUNT(*) FROM cms_mail_queue WHERE status = 'pending'"), 'fünf Mails warten');
    T::same('sending', $value('SELECT status FROM cms_newsletter_campaigns WHERE id = ?', [$campaign]), 'Versand läuft noch');

    preg_match('~https?://[^/"]+(/newsletter/issue/[^"]+)~', (string) $value("SELECT body FROM cms_mail_queue WHERE recipient = 'p1@example.test'"), $match);
    $issue = html_entity_decode($match[1] ?? '');
    $answer = $site->request($issue);
    T::same(200, $answer['status'], 'Webansicht geht schon während des Versands');
    T::check(str_contains(strtolower(json_encode($answer['headers'])), 'noindex'), 'und steht auf noindex');
    T::same(404, $site->request((string) strtok($issue, '?'))['status'], 'ohne Empfänger-Token bleibt sie zu');

    $token = (string) $value("SELECT optin_token FROM cms_newsletter_subscribers WHERE email = 'p2@example.test'");
    $site->request('/newsletter/unsubscribe/' . $token, $site->newJar(), ['List-Unsubscribe' => 'One-Click']);
    T::same('unsubscribed', $value("SELECT status FROM cms_newsletter_subscribers WHERE email = 'p2@example.test'"), 'abgemeldet');
    T::same(0, $queued('p2@example.test'), 'die wartende Mail ist verworfen');
    T::same('skipped', $value("SELECT s.status FROM cms_newsletter_sends s JOIN cms_newsletter_subscribers a ON a.id = s.subscriber_id WHERE a.email = 'p2@example.test'"), 'Versandzeile gilt als übersprungen');
    T::same(4, (int) $value('SELECT sent_count FROM cms_newsletter_campaigns WHERE id = ?', [$campaign]), 'Zähler der Kampagne stimmt');

    $php($hooks . 'CMS\Hooks::doAction("dsgvo_delete_data", 0, "p3@example.test");');
    T::same(0, $queued('p3@example.test'), 'Löschen verwirft die wartende Mail');
    T::same(1, $queued('p1@example.test'), 'andere Mails bleiben');

    $php($hooks . 'CMS\Services\Newsletter\NewsletterDispatcher::cancel(' . $campaign . ');');
    T::same(0, (int) $value("SELECT COUNT(*) FROM cms_mail_queue WHERE status = 'pending' AND source LIKE 'newsletter%'"), 'Stoppen leert die Warteschlange der Kampagne');
    T::same('cancelled', $value('SELECT status FROM cms_newsletter_campaigns WHERE id = ?', [$campaign]), 'Kampagne gestoppt');

    // Stopp genau zwischen Einreihen und Buchen: Die Mail darf nicht liegen bleiben. Der Auslöser stellt den zweiten Prozess dar.
    $pdo->exec("CREATE TRIGGER stopp_probe AFTER INSERT ON cms_mail_queue FOR EACH ROW UPDATE cms_newsletter_sends SET status = 'skipped' WHERE status = 'queued'");
    try {
        $campaign = $start('Zwei');
    } finally {
        $pdo->exec('DROP TRIGGER stopp_probe');
    }
    T::same(0, (int) $value("SELECT COUNT(*) FROM cms_mail_queue WHERE status = 'pending' AND source LIKE 'newsletter%'"), 'gleichzeitiger Stopp: keine Mail bleibt zurück');
    T::same(0, (int) $value("SELECT COUNT(*) FROM cms_newsletter_sends WHERE campaign_id = ? AND status = 'sent'", [$campaign]), 'und keine gilt als gesendet');

    // Feed-Zusammenfassung und Forenbenachrichtigung.
    $site->createUser('anton', 'Anton-Passwort-2026!', 'member', 'anton@example.test');
    $id = (int) $value("SELECT id FROM cms_users WHERE username = 'anton'");
    foreach (['cms-feed-digest:' . $id, 'cms-feed-digest:9' . $id, 'community', 'system'] as $source) {
        $pdo->prepare("INSERT INTO cms_mail_queue (recipient, subject, body, source, status) VALUES ('anton@example.test', 'S', 'B', ?, 'pending')")->execute([$source]);
    }
    $php('CMS\Services\Feed\AggregatorRepository::getInstance()->deleteSubscription(' . $id . ');');
    T::same(3, $queued('anton@example.test'), 'Feed-Abo beendet: nur dessen Mail verworfen');
    $php('CMS\Services\UserService::getInstance()->deleteUser(' . $id . ', true);');
    T::same(0, (int) $value("SELECT COUNT(*) FROM cms_mail_queue WHERE recipient = 'anton@example.test' AND source = 'community'"), 'Konto gelöscht: Forenbenachrichtigung verworfen');
    $pdo->exec('DELETE FROM cms_mail_queue');
});

T::run('Newsletter-Import mit 1.200 Zeilen, Doppelten und ungültigen Adressen', static function () use ($site, $jar, $pdo, $value, $send, $php): void {
    $before = (int) $value('SELECT COUNT(*) FROM cms_newsletter_subscribers');
    $lines = array_map(static fn (int $i): string => "import$i@example.test;Vor$i;Nach$i;general", range(1, 1200));
    array_push($lines, 'IMPORT7@example.test;Doppelt;;', 'p1@example.test;Schon da;;', 'keine-adresse;;;');
    $token = LiveSite::csrfToken($site->request('/admin/newsletter?section=subscribers', $jar)['body'], 'import_subscribers');
    $token = $token !== '' ? $token : LiveSite::csrfToken($site->request('/admin/newsletter?section=subscribers', $jar)['body']);
    $message = $send('/admin/newsletter?section=subscribers', ['csrf_token' => $token, 'action' => 'import_subscribers', 'csv' => implode("\n", $lines), 'import_status' => 'active', 'segment' => 'general', 'consent_confirmed' => '1']);
    T::same($before + 1200, (int) $value('SELECT COUNT(*) FROM cms_newsletter_subscribers'), 'jede neue Adresse einmal: ' . $message);
    T::same('Vor7', $value("SELECT first_name FROM cms_newsletter_subscribers WHERE email = 'import7@example.test'"), 'die erste Zeile gilt');
    $transactions = (int) $php('$admin = ABSPATH . "admin/modules/newsletter/NewsletterModule.php"; require_once $admin;
        $module = (new ReflectionClass("NewsletterModule"))->newInstance(); $import = new ReflectionMethod($module, "importSubscribers");
        $db = CMS\Database::instance(); $count = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE \'Com_begin\'")->Value; $before = $count();
        $import->invoke($module, ["csv" => implode("\n", array_map(static fn (int $i): string => "import-b$i@example.test", range(1, 600))), "import_status" => "active", "consent_confirmed" => "1"]);
        echo $count() - $before;');
    T::same(600, (int) $value("SELECT COUNT(*) FROM cms_newsletter_subscribers WHERE email LIKE 'import-b%'"), 'zweiter Import vollständig');
    T::check($transactions === 2, 'zwei Transaktionen für 600 Zeilen', (string) $transactions);
    $pdo->exec("DELETE FROM cms_newsletter_subscribers WHERE email LIKE 'import%'");
});

T::run('Papierkorb: 300 Eingänge mit wenigen Zugriffen auf die Mail-Warteschlange', static function () use ($pdo, $value, $insert, $php): void {
    $formId = $insert('form_forms', ['form_key' => 'probe', 'title' => 'Probe', 'fields_json' => '[]', 'settings_json' => '{}']);
    $rows = implode(', ', array_map(static fn (int $i): string => "($formId, 'trash', 'new', NOW(), 'eva@example.test', '{}')", range(1, 300)));
    $pdo->exec("INSERT INTO cms_form_submissions (form_id, status, previous_status, trashed_at, sender_email, data_json) VALUES $rows");
    $pdo->exec("INSERT INTO cms_mail_queue (recipient, subject, body, source, status) SELECT 'admin@example.test', 'S', 'B', CONCAT('forms:', id), 'pending' FROM cms_form_submissions WHERE form_id = $formId");
    $deletes = (int) $php('CMS\Services\FeatureHooks\FormHooks::register(); CMS\Hooks::doAction("cms_init"); $db = CMS\Database::instance(); $count = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE \'Com_delete\'")->Value;
        $trash = CMS\Services\Trash\TrashService::getInstance(); $provider = $trash->provider("form_submission"); $before = $count();
        $trash->emptyTrash($provider, 1, true); echo $count() - $before;');
    T::same(0, (int) $value('SELECT COUNT(*) FROM cms_form_submissions WHERE form_id = ?', [$formId]), 'alle Eingänge gelöscht');
    T::same(0, (int) $value('SELECT COUNT(*) FROM cms_mail_queue'), 'keine Mail bleibt zurück');
    T::check($deletes >= 300 && $deletes <= 310, 'je Eingang ein Löschbefehl, die Mails blockweise', (string) $deletes);
});

T::run('Auskunft: Protokolle, Kürzungshinweis und alle Rechnungen', static function () use ($site, $pdo, $value, $insert, $php): void {
    $site->createUser('clara', 'Clara-Passwort-2026!', 'member', 'clara@example.test');
    $id = (int) $value("SELECT id FROM cms_users WHERE username = 'clara'");
    $insert('audit_log', ['user_id' => $id, 'category' => 'auth', 'action' => 'login', 'description' => 'Angemeldet', 'ip_address' => '192.0.2.1']);
    $insert('audit_log', ['user_id' => $id, 'category' => 'user', 'action' => 'user.update', 'description' => 'Konto von Dora geändert', 'ip_address' => '192.0.2.1']);
    $insert('security_log', ['user_id' => $id, 'action' => 'blocked', 'request_uri' => '/probe', 'ip_address' => '192.0.2.1']);
    $formId = (int) $value("SELECT id FROM cms_form_forms WHERE form_key = 'probe'");
    $pdo->exec("INSERT INTO cms_form_submissions (form_id, user_id, sender_email, data_json) SELECT $formId, $id, 'clara@example.test', '{}' FROM information_schema.columns LIMIT 1100");
    $pdo->exec("INSERT INTO cms_invoices (invoice_number, sequence_key, sequence_number, user_id, issued_at, currency, net_total, tax_total, gross_total, snapshot_json, pdf_path, pdf_sha256, created_at)
        SELECT CONCAT('P', n), 'probe', n, $id, NOW(), 'EUR', 1, 0, 1, '{}', 'x', '', NOW() FROM (SELECT ROW_NUMBER() OVER () AS n FROM information_schema.columns LIMIT 2100) numbers");
    $export = $php('echo json_encode(CMS\Services\UserDataExporter::collect(CMS\Database::instance()->getPdo(), "cms_", ' . $id . ', "clara@example.test"));');
    T::check(str_contains($export, 'Angemeldet') && str_contains($export, '\/probe'), 'Audit- und Sicherheitsprotokoll sind dabei', substr($export, 0, 300));
    T::check(!str_contains($export, 'Dora'), 'Beschreibungen über andere Personen nicht');
    T::same('1100', $php('echo count(CMS\Services\Forms\FormPrivacyService::collect(' . $id . ', "clara@example.test"));'), 'mehr als 1.000 Eingänge');
    T::same('2100', $php('echo count(CMS\Services\Payments\InvoiceService::getInstance()->exportForPrivacy(' . $id . ', "clara@example.test"));'), 'mehr als 2.000 Rechnungen');
    $pdo->exec("INSERT INTO cms_form_submissions (form_id, user_id, sender_email, data_json) SELECT $formId, $id, 'clara@example.test', '{}' FROM cms_form_submissions a JOIN (SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4) b LIMIT 4400");
    T::same('5000/1', $php('$cut = false; echo count(CMS\Services\Forms\FormPrivacyService::collect(' . $id . ', "clara@example.test", $cut)), "/", (int) $cut;'), 'darüber gekürzt, mit Hinweis');
    $pdo->exec('DELETE FROM cms_form_submissions');
    $pdo->exec("DELETE FROM cms_invoices WHERE sequence_key = 'probe'");
});

T::run('Cookie-Seite: Sprache, eigene Texte und ausgeschalteter Banner', static function () use ($site, $setOption): void {
    $page = static fn (string $path): string => (string) preg_replace('~<(script|style)\b.*?</\1>~s', '', $site->request($path)['body']);
    $setOption('cookie_consent_enabled', '0');
    $off = $page('/cookie-einstellungen');
    T::check(!str_contains($off, 'data-cms-consent-action') && str_contains($off, 'ausgeschaltet'), 'Banner aus: Hinweis statt Knöpfe ohne Wirkung');
    T::check(!str_contains($off, 'Noch keine Auswahl') && !str_contains($off, 'Noch nicht gewählt'), 'und kein Auswahlstatus');

    $setOption('cookie_consent_enabled', '1');
    T::check(str_contains($page('/cookie-einstellungen'), 'data-cms-consent-action'), 'Banner an: Knöpfe da');
    $en = $page('/en/cookie-einstellungen');
    T::check(str_contains($en, 'Essential services') && str_contains($en, 'Always active'), 'englische Seite ist englisch');
    foreach (['Immer aktiv', 'Notwendige', 'Auswahl speichern', 'Technisch'] as $german) {
        T::check(!str_contains($en, $german), "englische Seite ohne „{$german}“");
    }
    T::check(str_contains($page('/cookie-einstellungen'), 'Immer aktiv'), 'deutsche Seite bleibt deutsch');

    $setOption('cookie_banner_text', 'Eigener deutscher Hinweis');
    T::check(str_contains($site->request('/')['body'], 'Eigener deutscher Hinweis'), 'eigener Text auf deutschen Seiten');
    T::check(str_contains($site->request('/en')['body'], 'Eigener deutscher Hinweis'), 'ohne englische Fassung auch auf englischen');
    $setOption('cookie_banner_text_en', 'Own English notice');
    $home = $site->request('/en')['body'];
    T::check(str_contains($home, 'Own English notice') && !str_contains($home, 'Eigener deutscher Hinweis'), 'eigener englischer Text');
});

T::run('Kontraste, Beschriftungen und Übersetzung', static function () use ($site, $jar, $php, $contrast, $repo): void {
    [$cookie, $onboarding] = json_decode($php('$c = new ReflectionClassConstant("CMS\Services\CookieConsentService", "DEFAULT_PRIMARY_COLOR");
        echo json_encode([$c->getValue(), CMS\Services\FixedTextTranslator::translate("Profilbild hochladen")]);'), true) ?? ['#ffffff', ''];
    T::check($contrast($cookie, '#ffffff') >= 4.5, 'Cookie-Knopf: weiße Schrift lesbar', $cookie);
    T::same('Upload a profile picture', $onboarding, 'Onboarding-Schritt auf Englisch');
    preg_match_all("/'accent(?:_color)?'\s*=>\s*'(#[0-9a-f]{6})'/i", (string) file_get_contents($repo . '/CMS/core/Services/SiteTable/SiteTableTemplateRegistry.php'), $accents);
    T::check($accents[1] !== [], 'Hub-Akzente gefunden');
    // Rubrikmarken und Links: Akzent zur Hälfte mit Dunkelblau gemischt, auf Weiß.
    foreach (array_unique($accents[1]) as $accent) {
        $mixed = '#';
        foreach ([1, 3, 5] as $offset) {
            $mixed .= sprintf('%02x', intdiv((int) hexdec(substr($accent, $offset, 2)) + (int) hexdec(substr('#0f172a', $offset, 2)), 2));
        }
        T::check($contrast($mixed, '#ffffff') >= 4.5, "Hub-Akzent $accent als Text lesbar", $mixed);
    }

    $php('CMS\Services\BackupService::getInstance()->createDatabaseBackup();');
    $html = $site->request('/admin/backups', $jar)['body'];
    T::check(preg_match('/aria-label="Sicherung [^"]+ löschen"/', $html) === 1, 'Sicherungen: Löschknopf nennt die Sicherung');
    preg_match_all('/<button(?![^>]*aria-label)[^>]*>\s*<i\b[^>]*><\/i>\s*<\/button>/', $html, $unnamed);
    T::same([], $unnamed[0], 'Sicherungen: kein Symbolknopf ohne Namen');
});

// Die abgelehnten Mails oben schreiben erwartete Fehler in das Protokoll.
$errors = preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|\[ERROR\] \[(?!mail)/', explode("\n", $site->logs())) ?: [];
T::same('', trim(implode("\n", $errors)), 'Protokolle ohne Fehler');
