<?php
/**
 * Formularvorlagen und Vorgänge im Betrieb: Jede Vorlage lässt sich anlegen, exportieren, importieren und absenden; Widerruf und
 * Kündigung erzeugen ohne Anmeldung einen Vorgang mit Bestätigung.
 *
 * Eingebunden von TESTS/forms/run.php.
 *
 * @var LiveSite $site
 * @var PDO $pdo
 */

declare(strict_types=1);

use CMS\Services\Forms\FormTemplates;

$site->runPhp('CMS\Services\SettingsService::getInstance()->set("mail", "queue_enabled", true);');
$pdo->exec('DELETE FROM cms_mail_queue');
$site->createUser('formadmin', 'Formular-Test-1', 'admin');
$adminJar = $site->login('formadmin', 'Formular-Test-1');
$tokenAt = static fn (string $path) => LiveSite::csrfToken($site->request($path, $adminJar)['body'], 'action="/admin/forms');
$formRow = static fn (string $key): array => $pdo->query('SELECT * FROM cms_form_forms WHERE form_key = ' . $pdo->quote($key))->fetch(PDO::FETCH_ASSOC) ?: [];

/** Pflichtfelder einer Formularseite ausfüllen (Feldnamen wie im HTML). */
$fill = static function (array $fields, array $overrides = []): array {
    $post = [];
    foreach ($fields as $field) {
        $name = $field['name'];
        if (array_key_exists($name, $overrides)) {
            if ($overrides[$name] !== null) {
                $post['fields[' . $name . ']'] = $overrides[$name];
            }
            continue;
        }
        $value = match ($field['type']) {
            'heading', 'paragraph', 'file', 'hidden' => null,
            'email' => 'ada@example.test',
            'tel' => '+49 30 1234567',
            'url' => 'https://example.test/seite',
            'date' => '2027-02-01',
            'number' => '1',
            'select', 'radio' => $field['options'][0]['value'],
            'checkbox', 'consent' => '1',
            default => 'Testangabe zu ' . $name . ' mit genug Zeichen',
        };
        if ($value !== null) {
            $post['fields[' . $name . ']'] = $value;
        }
    }

    return $post;
};
/** Formularseite öffnen: Sitzung und versteckte Felder. */
$open = static function (string $path) use ($site): array {
    $jar = $site->newJar();
    $body = $site->request($path, $jar)['body'];
    $hidden = [];
    foreach (['cms_form', '_token', '_locale', '_return'] as $name) {
        if (preg_match('/name="' . $name . '" value="([^"]*)"/', $body, $match) === 1) {
            $hidden[$name] = html_entity_decode($match[1]);
        }
    }
    if (preg_match('/name="(' . preg_quote(CMS\Services\Forms\FormSpamGuard::TIME_FIELD, '/') . ')" value="([^"]*)"/', $body, $match) === 1) {
        $hidden[$match[1]] = $match[2];
    }

    return ['jar' => $jar, 'body' => $body, 'hidden' => $hidden];
};
require_once ABSPATH . 'core/Services/Forms/FormSpamGuard.php';

$templates = array_values(array_diff(array_keys(FormTemplates::CATALOG), [FormTemplates::BLANK]));
$keys = [];

T::run('Vorlagen im Admin anlegen: zunächst inaktiv, mit Hinweis zu rechtlichen Texten', static function () use ($site, $adminJar, $tokenAt, $formRow, $templates, &$keys, $pdo): void {
    $page = $site->request('/admin/forms', $adminJar)['body'];
    T::check(str_contains($page, 'keine Rechtsberatung'), 'Hinweis steht an der Auswahl');
    $token = $tokenAt('/admin/forms');
    foreach ($templates as $template) {
        T::check(str_contains($page, '<option value="' . $template . '">'), $template . ': in der Auswahl');
        $definition = FormTemplates::definition($template);
        $key = $definition['form_key'] !== '' ? $definition['form_key'] : 'kontakt-vorlage';
        $response = $site->request('/admin/forms', $adminJar, ['csrf_token' => $token, 'action' => 'create', 'template' => $template, 'title' => '', 'form_key' => $definition['form_key'] === '' ? $key : '']);
        $row = $formRow($key);
        T::check(in_array($response['status'], [302, 303], true) && ($row['status'] ?? '') === 'inactive', $template . ': angelegt und inaktiv', $response['status'] . ' ' . json_encode($row['status'] ?? null));
        $after = $site->request($response['location'], $adminJar)['body'];
        T::same(FormTemplates::CATALOG[$template], str_contains($after, 'Rechtliche Vorlagen sind keine Rechtsberatung') , $template . ': Hinweis nur bei rechtlichen Vorlagen');
        T::same(404, $site->request('/contact/' . $key)['status'], $template . ': inaktiv nicht erreichbar');
        $keys[$template] = $key;
        $token = $tokenAt('/admin/forms');
    }
    T::check(!str_contains($site->request('/')['body'], 'Vertrag widerrufen'), 'ohne aktives Formular keine Schaltfläche');
});

T::run('Vorlagen überstehen Export und Import', static function () use ($site, &$keys, $formRow): void {
    $before = array_map($formRow, $keys);
    $output = $site->runPhp('$p = new CMS\Services\Forms\FormContentProvider();
        $batch = $p->exportBatch(CMS\Services\ContentTypes\ExchangeFilter::fromArray([]), 0, 100);
        $records = json_decode(json_encode($batch->records), true);
        CMS\Database::instance()->execute("DELETE FROM cms_form_forms WHERE is_builtin = 0");
        $done = 0;
        foreach ($records as $record) { if (empty($record["is_builtin"]) && $record["form_key"] !== "kontakt") { $done += $p->import($record, new CMS\Services\ContentTypes\ImportContext("skip", 1, false, [], "", ["upload_url" => "/uploads"]))->status === "created" ? 1 : 0; } }
        echo $done;');
    T::same((string) count($keys), trim($output), 'alle Formulare importiert');
    foreach ($keys as $template => $key) {
        $after = $formRow($key);
        T::same([$before[$template]['fields_json'], $before[$template]['settings_json']], [$after['fields_json'] ?? null, $after['settings_json'] ?? null], $template . ': Felder, Regeln und Einstellungen unverändert');
    }
});

$pdo->exec("INSERT INTO cms_subscription_plans (id, name, slug) VALUES (77, 'Paket Plus', 'paket-plus')");
$customer = $site->createUser('kundin', 'Formular-Test-2', 'member', 'kundin@example.test');
$pdo->exec("INSERT INTO cms_orders (order_number, user_id, plan_id, customer_email, status) VALUES ('BST-4711', {$customer}, 77, 'kundin@example.test', 'paid')");
$pdo->exec("INSERT INTO cms_user_subscriptions (user_id, plan_id, status, start_date) VALUES ({$customer}, 77, 'active', NOW())");

$pdf = $site->dir . '/unterlagen.pdf';
file_put_contents($pdf, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");

T::run('Jede Vorlage lässt sich ohne Anmeldung absenden', static function () use ($site, $pdo, &$keys, $open, $fill, $formRow, $pdf): void {
    $output = $site->runPhp('$s = CMS\Services\Forms\FormService::getInstance(); foreach ($s->list([], 0, 100) as $f) { $s->update((int) $f["id"], ["status" => "active"]); } echo "ok";');
    T::same('ok', trim($output), 'Formulare eingeschaltet');
    $pages = array_map(static fn (string $key): array => $open('/contact/' . $key), $keys);
    // Mindestzeit des Spamschutzes, einmal für alle Seiten.
    sleep(4);
    foreach ($keys as $template => $key) {
        $row = $formRow($key);
        $fields = json_decode($row['fields_json'], true);
        $post = $fill($fields, $template === 'withdrawal' || $template === 'cancellation' ? ['reference' => 'BST-4711', 'email' => 'kundin@example.test'] : []);
        if ($template === 'application') {
            $post['fields[documents][]'] = new CURLFile($pdf, 'application/pdf', 'unterlagen.pdf');
        }
        $response = $site->request('/contact/' . $key, $pages[$template]['jar'], $pages[$template]['hidden'] + $post);
        $after = $site->request('/contact/' . $key, $pages[$template]['jar'])['body'];
        $id = (int) $pdo->query('SELECT id FROM cms_form_submissions WHERE form_id = ' . (int) $row['id'])->fetchColumn();
        T::check($response['status'] === 303 && str_contains($after, 'cms-form__notice--success') && $id > 0, $template . ': gesendet und gespeichert', $response['status'] . ' ' . (preg_match('/<div class="cms-form__notice.*?<\/div>/s', $after, $m) ? strip_tags($m[0]) : ''));
        $mails = $pdo->query("SELECT recipient, body FROM cms_mail_queue WHERE source = 'forms:{$id}'")->fetchAll(PDO::FETCH_KEY_PAIR);
        T::check(count($mails) >= 1, $template . ': Benachrichtigung in der Warteschlange', implode(', ', array_keys($mails)));
        T::check(preg_match('/\{[a-z_]+(?::[a-z_]+)?\}/', implode(' ', $mails)) !== 1, $template . ': keine offenen Platzhalter', implode("\n", $mails));
    }
    $stored = json_decode((string) $pdo->query('SELECT data_json FROM cms_form_submissions WHERE form_id = ' . (int) $formRow($keys['callback'])['id'])->fetchColumn(), true);
    T::check(!in_array('date', array_column($stored, 'name'), true) && in_array('phone', array_column($stored, 'name'), true), 'Rückruf: ausgeblendetes Feld „Wunschtermin“ ist nicht gespeichert');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_form_submission_files")->fetchColumn(), 'Bewerbung: Unterlagen abgelegt');
});

T::run('Widerruf und Kündigung: Vorgang, Bestätigung, Verknüpfung', static function () use ($site, $pdo, $adminJar, &$keys, $formRow): void {
    foreach (['withdrawal' => ['W', 'Vertrag widerrufen', 'Widerruf bestätigen'], 'cancellation' => ['K', 'Verträge hier kündigen', 'jetzt kündigen']] as $type => [$letter, $link, $button]) {
        foreach (['/', '/contact'] as $path) {
            T::check(preg_match('~<a href="[^"]*/contact/' . $keys[$type] . '"[^>]*>' . $link . '</a>~', $site->request($path)['body']) === 1, "{$type}: Schaltfläche „{$link}“ auf {$path}");
        }
        T::check(str_contains($site->request('/contact/' . $keys[$type])['body'], '>' . $button . '</button>'), $type . ': Bestätigungsschaltfläche');
        $row = $pdo->query('SELECT * FROM cms_form_submissions WHERE form_id = ' . (int) $formRow($keys[$type])['id'])->fetch(PDO::FETCH_ASSOC);
        $case = json_decode($row['meta_json'], true)['case'];
        T::same(['verified', 'BST-4711', 'Paket Plus'], [$case['match'], $case['order_number'], $case['plan']], $type . ': Bestellung und Paket gefunden');
        $number = $letter . '-' . date('Ymd', strtotime($row['created_at'])) . '-' . $row['id'];
        $mail = $pdo->query("SELECT subject, body FROM cms_mail_queue WHERE source = 'forms:{$row['id']}' AND recipient = 'kundin@example.test'")->fetch(PDO::FETCH_ASSOC);
        T::check($mail && str_contains($mail['subject'], $number) && str_contains($mail['body'], date('d.m.Y', strtotime($row['created_at'])) . ' um ' . date('H:i:s', strtotime($row['created_at']))) && str_contains($mail['body'], 'BST-4711'), $type . ': Bestätigung mit Nummer, Datum, Uhrzeit und Inhalt', json_encode($mail, JSON_UNESCAPED_UNICODE));
        $detail = $site->request('/admin/form-submissions?view=' . $row['id'], $adminJar)['body'];
        T::check(str_contains($detail, $number) && str_contains($detail, 'E-Mail-Adresse oder Konto passt'), $type . ': Vorgang in der Detailansicht');
    }
    T::same('active', $pdo->query('SELECT status FROM cms_user_subscriptions WHERE plan_id = 77')->fetchColumn(), 'das Abo ändert sich nicht von selbst');
});

T::run('Vorgang mit fremder Nummer: öffentlich kein Unterschied, Hinweis nur im Admin', static function () use ($site, $pdo, &$keys, $open, $fill, $formRow): void {
    $row = $formRow($keys['withdrawal']);
    $pages = [$open('/contact/widerruf?ref=BST-4711'), $open('/contact/widerruf')];
    T::check(str_contains($pages[0]['body'], 'value="BST-4711"'), 'Nummer aus dem Link vorbelegt');
    sleep(4);
    $texts = [];
    foreach (['BST-4711', 'GIBT-ES-NICHT'] as $index => $number) {
        $post = $fill(json_decode($row['fields_json'], true), ['reference' => $number, 'email' => "fremd{$index}@example.test"]);
        $site->request('/contact/widerruf', $pages[$index]['jar'], $pages[$index]['hidden'] + $post);
        $body = $site->request($pages[$index]['hidden']['_return'], $pages[$index]['jar'])['body'];
        preg_match('/<div class="cms-form__notice.*?<\/div>/s', $body, $match);
        $texts[] = preg_replace(['/W-\d+-\d+/', '/\d\d:\d\d:\d\d/', '/' . $number . '/', '/fremd\d/'], '#', strip_tags($match[0] ?? ''));
    }
    T::check(str_contains($texts[0], 'Vorgangsnummer') && str_contains($texts[0], 'auch per E-Mail'), 'Bestätigung steht auf der Seite', $texts[0]);
    $trap = $open('/contact/widerruf');
    $site->request('/contact/widerruf', $trap['jar'], $trap['hidden'] + ['website_url' => 'x'] + $fill(json_decode($row['fields_json'], true), ['email' => 'falle@example.test']));
    $body = $site->request('/contact/widerruf', $trap['jar'])['body'];
    T::check(str_contains($body, 'Noch nicht gesendet') && !str_contains($body, 'cms-form__notice--success'), 'ausgefülltes Fallenfeld täuscht keinen Eingang vor');
    T::same($texts[0], $texts[1], 'gleiche Rückmeldung, ob es die Bestellung gibt oder nicht');
    $matches = array_map(static fn (string $json): string => json_decode($json, true)['case']['match'], $pdo->query('SELECT meta_json FROM cms_form_submissions WHERE form_id = ' . (int) $row['id'] . ' ORDER BY id DESC LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
    T::same(['none', 'number'], $matches, 'Admin erkennt den Unterschied');
});

T::run('Vorgänge: Schaltfläche, Mitgliederbereich, Abschalten', static function () use ($site, $pdo, $customer, &$keys): void {
    $jar = $site->login('kundin', 'Formular-Test-2');
    $page = $site->request('/member/subscription', $jar)['body'];
    T::check(str_contains($page, '/contact/widerruf?ref=BST-4711') && str_contains($page, '/contact/kuendigung?ref=BST-4711'), 'Bestellungen verlinken beide Funktionen');
    T::check(str_contains($site->request('/en/')['body'], 'Withdraw from contract'), 'englische Seiten beschriften englisch');
    $output = $site->runPhp('ob_start(); CMS\Services\Forms\FormCases::printFallbackLinks(); $a = ob_get_clean(); ob_start(); CMS\Services\Forms\FormCases::printFallbackLinks(); $b = ob_get_clean(); echo substr_count($a, "<a "), "|", $b;');
    T::same('2|', trim($output), 'Themes ohne eigene Ausgabe: Schaltflächen einmal am Seitenende');
    $site->runPhp('$s = CMS\Services\Forms\FormService::getInstance(); $s->update((int) $s->findByKey("widerruf")["id"], ["status" => "inactive"]); $s->trash((int) $s->findByKey("kuendigung")["id"], 0);');
    $home = $site->request('/')['body'];
    T::check(!str_contains($home, 'Vertrag widerrufen') && !str_contains($home, 'Verträge hier kündigen'), 'inaktiv oder im Papierkorb: keine Schaltfläche');
});

T::run('Baukasten speichert Regeln, Empfänger und Mailtext; Warnungen nennen Fehler', static function () use ($site, $pdo, $adminJar, $tokenAt, $formRow, &$keys): void {
    $row = $formRow($keys['support']);
    $url = '/admin/forms?action=edit&id=' . $row['id'];
    $edit = $site->request($url, $adminJar)['body'];
    T::check(preg_match('~id="cmsFormBuilderConfig">(.*?)</script>~s', $edit, $match) === 1 && ($config = json_decode($match[1], true)) !== null, 'Baukasten-Daten');
    T::same(8, count($config['conditionOperators']), 'Vergleiche der Regeln');
    T::same([], array_filter($config['i18n'], static fn (string $text): bool => str_starts_with($text, 'forms.')), 'alle Texte übersetzt');
    $response = $site->request($url, $adminJar, [
        'csrf_token' => $tokenAt($url), 'action' => 'save', 'id' => $row['id'], 'title' => 'Support', 'status' => 'active', 'form_key' => 'support',
        'fields_json' => json_encode($config['fields']),
        'settings' => [
            'notify' => '1', 'store_submissions' => '1', 'mail_html' => '1', 'antispam_level' => 'low', 'rate_limit' => '0',
            'notification_body' => ['de' => "Neu: {field:topic}\n{fields}\n{vertippt}", 'en' => ''],
            'routing_field' => 'topic', 'routing_rules' => "fehler = technik@example.test\nfalsch = x@example.test\nfrage = keine-adresse",
        ],
    ]);
    $after = html_entity_decode($site->request($response['location'], $adminJar)['body']);
    T::check(str_contains($after, '{vertippt}') && str_contains($after, 'Unbekannte Platzhalter'), 'Warnung zum Platzhalter');
    T::check(str_contains($after, 'falsch = x@example.test · frage = keine-adresse'), 'Warnung zu den ungültigen Zeilen');
    T::same($row['fields_json'], $formRow('support')['fields_json'], 'Felder und Regeln überstehen das Speichern');
});

T::run('Stufe „niedrig“ mit Datei-Feld: Grenzwert, HTML-Mail an die gewählte Adresse', static function () use ($site, $pdo, $open, $fill, $formRow): void {
    $row = $formRow('support');
    $pdo->exec("DELETE FROM cms_login_attempts WHERE action = 'form_{$row['id']}'");
    $page = $open('/contact/support');
    T::check(str_contains($page['body'], 'js/field-conditions') && str_contains($page['body'], 'data-conditions='), 'Regel-Skript auf der Seite');
    T::check(!str_contains($site->request('/contact/bewerbung')['body'], 'js/field-conditions') && !str_contains($site->request('/contact')['body'], 'js/field-conditions'), 'ohne Regeln kein Skript');
    $statuses = [];
    foreach (range(1, 6) as $attempt) {
        $result = $site->request('/api/contact/support/submit', $page['jar'], $page['hidden'] + $fill(json_decode($row['fields_json'], true), ['email' => "limit{$attempt}@example.test"]));
        $statuses[] = $result['status'];
        $token = json_decode($result['body'], true)['token'] ?? null;
        $page = $open('/contact/support');
    }
    T::same([200, 200, 200, 200, 200, 422], $statuses, 'die sechste Absendung wird abgewiesen, obwohl kein Grenzwert eingetragen ist');
    $mail = $pdo->query("SELECT content_type, body FROM cms_mail_queue WHERE recipient = 'technik@example.test' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    T::check($mail && $mail['content_type'] === 'html' && str_contains($mail['body'], 'Neu: Etwas funktioniert nicht') && str_contains($mail['body'], '<table') && !str_contains($mail['body'], 'vertippt'), 'eigener Text als HTML an die Adresse der Regel', json_encode($mail));
});

T::run('Keine Fehler im Protokoll', static function () use ($site): void {
    preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)).*$/m', $site->logs(), $matches);
    // Die zu großen Absendungen aus dem ersten Teil meldet PHP selbst.
    T::same([], array_values(array_unique(array_filter($matches[0], static fn (string $line): bool => !str_contains($line, 'POST Content-Length')))), 'keine PHP-Warnungen');
});
