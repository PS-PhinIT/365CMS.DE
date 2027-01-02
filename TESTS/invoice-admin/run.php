<?php
/**
 * E-Rechnung in der Verwaltung und im Mitgliederbereich (4.6.0, Paket O), in einer Wegwerf-Installation über HTTP und damit ohne JavaScript:
 * Karte „E-Rechnung“ mit Prüfung und Muster, Hinweis, Liste mit Format, Formular „Rechnung erstellen“, „Stornieren und neu ausstellen“,
 * Rechte und fremde Ansicht, der ganze Ablauf von der Bestellung bis zur neuen Rechnung. Dazu `browser.cjs` (node und Playwright) bei 390
 * und 1280 Pixeln mit axe (CMS_TEST_AXE).
 *
 *   CMS_TEST_DB_HOST=127.0.0.1 CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… php TESTS/invoice-admin/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish('invoice-admin');
}

const IA_PASSWORD = 'Passwort-123!';
const IA_SELLER = ['number_format' => 'RE-{YYYY}-{NNNNN}', 'cancellation_format' => 'ST-{YYYY}-{NNNNN}', 'tax_mode' => 'standard', 'start_number' => '1', 'sender_name' => 'Muster Software GmbH',
    'sender_street' => 'Hauptstraße 1', 'sender_zip' => '79098', 'sender_city' => 'Freiburg', 'sender_country' => 'Deutschland', 'sender_email' => 'rechnung@muster.example', 'tax_number' => '06/123/45678'];

$site = LiveSite::start('invoiceadmin');
$pdo = $site->pdo();
$pdo->exec("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly, price_yearly, is_active) VALUES (1, 'Profi', 'profi', 11.90, 119.00, 1)");
$mia = $site->createUser('mia', IA_PASSWORD, 'member', 'mia@kunde.example');
$ben = $site->createUser('ben', IA_PASSWORD);
$site->createUser('redaktion', IA_PASSWORD, 'editor');
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);

$page = static fn (string $query = '', ?string $jar = null): string => $site->request('/admin/invoices' . $query, $jar ?? $admin)['body'];
/** Sendet eine Aktion und liefert [Status, Ziel, Seite danach]. */
$post = static function (array $fields, ?string $jar = null, ?string $token = null) use ($site, $admin): array {
    $jar ??= $admin;
    $token ??= LiveSite::csrfToken($site->request('/admin/invoices', $jar)['body'], 'method="post" action="/admin/invoices"');
    $answer = $site->request('/admin/invoices', $jar, $fields + ['csrf_token' => $token]);
    $target = (string) ($answer['headers']['location'][0] ?? '');

    return [$answer['status'], $target, $target !== '' ? $site->request(str_replace($site->base, '', $target), $jar)['body'] : $answer['body']];
};
$text = static fn (string $html): string => html_entity_decode((string) preg_replace('/\s+/u', ' ', strip_tags($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$one = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();
$setting = static fn (string $key): string => (string) $one("SELECT option_value FROM cms_settings WHERE option_name = 'invoices.{$key}'");
$set = static function (array $values) use ($pdo): void {
    foreach ($values as $key => $value) {
        $pdo->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)')->execute(['invoices.' . $key, $value]);
    }
};
$order = static function (array $values = []) use ($pdo, $mia): int {
    static $count = 0;
    $row = $values + ['order_number' => 'ORD-A-' . ++$count, 'user_id' => $mia, 'plan_id' => 1, 'amount' => '100.00', 'tax_amount' => '19.00', 'total_amount' => '119.00', 'currency' => 'EUR', 'status' => 'paid', 'billing_cycle' => 'yearly',
        'forename' => 'Erika', 'lastname' => 'Mustermann', 'company' => 'Beispiel AG', 'email' => 'erika@kunde.example', 'street' => 'Kundenweg 5', 'zip' => '10115', 'city' => 'Berlin', 'country' => 'DE', 'paid_at' => '2026-12-14 09:30:00'];
    $pdo->prepare('INSERT INTO cms_orders (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$last = static fn (): array => $pdo->query('SELECT * FROM cms_invoices ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
$count = static fn (): int => (int) $one('SELECT COUNT(*) FROM cms_invoices');
$dom = static fn (string $html): \Dom\HTMLDocument => \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
/** Felder eines Formulars, wie der Browser sie ohne JavaScript schickt. */
$fields = static function (string $html, string $selector) use ($dom): array {
    $data = [];
    foreach ($dom($html)->querySelectorAll("{$selector} input[name], {$selector} select[name]") as $field) {
        $name = (string) $field->getAttribute('name');
        if ($field->hasAttribute('disabled') || (in_array($field->getAttribute('type'), ['checkbox', 'radio'], true) && !$field->hasAttribute('checked'))) {
            continue;
        }
        $value = $field->tagName === 'SELECT' ? (string) ($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') : (string) $field->getAttribute('value');
        preg_match('/^customer\[(\w+)\]$/', $name, $m) === 1 ? $data['customer'][$m[1]] = $value : $data[$name] = $value;
    }

    return $data;
};
/** curl braucht flache Namen. */
$flat = static function (array $data): array {
    foreach ($data['customer'] ?? [] as $key => $value) {
        $data["customer[{$key}]"] = $value;
    }
    unset($data['customer'], $data['csrf_token']);

    return $data;
};

T::run('Ausgeschaltet: Hinweis mit Fristen, Liste wie in 4.5.4', static function () use ($page, $post, $setting, $text, $order, $last): void {
    $html = $page();
    T::check(str_contains($html, 'E-Rechnungen sind ausgeschaltet.') && str_contains($text($html), '01.01.2027') && str_contains($html, 'doc=admin%2Fsubscription%2FE-INVOICES.md'), 'Hinweis nennt Fristen und Hilfe');
    T::check(!str_contains($html, 'id="invFormatFilter"') && !str_contains($html, '>Format</th>'), 'keine Spalte und kein Filter');
    T::check(str_contains($post(['action' => 'einvoice_hint'])[2], 'Hinweis ausgeblendet') && $setting('einvoice_hint_hidden') === '1' && !str_contains($page(), 'E-Rechnungen sind ausgeschaltet.'), 'Hinweis bleibt ausgeblendet');
    T::check(str_contains($page(), 'id="e-rechnung"') && !str_contains($page(), 'name="confirm_plain"'), 'die Karte bleibt');
});

T::run('Prüfung vor dem Einschalten', static function () use ($page, $post, $setting, $set, $text, $dom, $pdo): void {
    $fields = ['action' => 'einvoice_settings', 'einvoice_mode' => 'business', 'sender_country_code' => '', 'sender_contact' => 'Buchhaltung', 'sender_phone' => ''];
    [$status, , $html] = $post($fields);
    T::check($status === 303 && str_contains($html, 'Nicht gespeichert') && str_contains($text($html), 'Straße und Hausnummer fehlt (Karte „Einstellungen“)'), 'abgelehnt, mit Feld und Ort', mb_substr($text($html), 0, 2500));
    T::same(['', ''], [$setting('einvoice_mode'), $setting('sender_contact')], 'nichts gespeichert');
    $document = $dom($html);
    T::same(['business', 'Buchhaltung'], [$document->querySelector('#invEinvoiceMode option[selected]')?->getAttribute('value'), $document->querySelector('#invContact')?->getAttribute('value')], 'Eingaben bleiben ohne JavaScript stehen');
    $missing = [];
    foreach ($document->querySelectorAll('[aria-labelledby="invChecklist"] a') as $link) {
        $target = substr((string) $link->getAttribute('href'), 1);
        $missing[] = $document->getElementById($target) === null ? $target : '';
    }
    T::same([], array_values(array_filter($missing)), 'jede Angabe führt zu ihrem Feld');
    T::check($missing !== [], 'die Übersicht ist da');
    T::check(str_contains($post(['action' => 'einvoice_check'] + $fields)[2], 'Gespeichert wurde nichts.') && $setting('einvoice_mode') === '', '„Angaben prüfen“ speichert nichts');
    T::check(str_contains($post(['action' => 'settings', 'einvoice_mode' => 'business'] + array_slice(IA_SELLER, 0, 5))[2], 'Nicht gespeichert') && $setting('einvoice_mode') === '', 'auch das Formular „Einstellungen“ umgeht die Prüfung nicht');
    $set(IA_SELLER);
    T::check(str_contains($post(['action' => 'einvoice_check'] + $fields)[2], 'Alle Angaben sind da') && $setting('einvoice_mode') === '', 'vollständig geprüft, nicht gespeichert');
    $html = $post(['einvoice_allow_xrechnung' => '1'] + $fields)[2];
    T::check(str_contains($text($html), 'Telefon fehlt, nötig für XRechnung (Karte „E-Rechnung“)') && $setting('einvoice_mode') === '', 'XRechnung braucht ein Telefon');
    T::check(str_contains($post(['einvoice_mode' => 'immer'] + $fields)[2], 'Unbekannte Auswahl') && str_contains($post(['sender_country_code' => 'XX'] + $fields)[2], 'Land aus der Liste'), 'unbekannte Werte abgelehnt');
});

T::run('Muster ohne Nummer, Speicherung und Mail', static function () use ($site, $admin, $post, $count, $one, $set, $setting, $pdo): void {
    $set(['sender_contact' => 'Mia Muster', 'sender_phone' => '+49 761 123456', 'einvoice_allow_xrechnung' => '1']);
    $files = static fn (): array => [array_map(basename(...), glob($site->dir . '/private/invoices/*/*') ?: []), glob(sys_get_temp_dir() . '/cms-muster-*')];
    $state = static fn (): array => [$count(), $one('SELECT COUNT(*) FROM cms_mail_queue'), $pdo->query('SELECT * FROM cms_invoice_sequences')->fetchAll(PDO::FETCH_ASSOC), $files()];
    $before = $state();
    foreach (['zugferd' => ['application/pdf', 'inline', '%PDF'], 'zugferd-xml' => ['application/xml', 'attachment', '<?xml'], 'xrechnung' => ['application/xml', 'attachment', '<?xml']] as $sample => [$type, $disposition, $start]) {
        $answer = $site->request('/admin/invoices?sample=' . $sample, $admin);
        $header = static fn (string $name): string => implode(' ', $answer['headers'][$name] ?? []);
        T::same([200, true, true, 'nosniff', true, true], [$answer['status'], str_contains($header('content-type'), $type), str_starts_with($header('content-disposition'), $disposition), $header('x-content-type-options'), str_contains($header('cache-control'), 'no-store'), str_starts_with($answer['body'], $start)], $sample . ': Datei mit den richtigen Kopfzeilen', substr($answer['body'], 0, 300));
        if ($start === '<?xml') {
            T::check(str_contains($answer['body'], '>MUSTER<') && str_contains($answer['body'], 'Muster, keine Rechnung.') && !str_contains($answer['body'], 'RE-'), $sample . ': als Muster erkennbar, ohne Nummer');
        }
    }
    T::same($before, $state(), 'keine Rechnung, keine Nummer, keine Datei, keine Mail');
    T::same([303, 303], [$site->request('/admin/invoices?sample=exe', $admin)['status'], $site->request('/admin/invoices?sample[]=zugferd', $admin)['status']], 'unbekanntes Muster: zurück zur Seite');
    foreach (['small_business', 'reverse_charge', 'exempt'] as $mode) {
        $set(['tax_mode' => $mode, 'exempt_note' => 'Steuerfrei nach § 4 Nr. 21 UStG', 'vat_id' => $mode === 'reverse_charge' ? 'DE123456789' : '']);
        $answer = $site->request('/admin/invoices?sample=zugferd', $admin);
        T::check(str_starts_with($answer['body'], '%PDF'), 'Muster mit Steuermodus ' . $mode, $answer['status'] === 303 ? strip_tags($site->request('/admin/invoices', $admin)['body']) : '');
    }
    $set(['tax_mode' => 'standard', 'exempt_note' => '', 'vat_id' => '', 'einvoice_allow_xrechnung' => '0', 'sender_phone' => '']);
});

T::run('Ganzer Ablauf über HTTP: einschalten, bestellen, bezahlt, Rechnung, Abruf, Storno, neu ausstellen', static function () use ($site, $pdo, $admin, $page, $post, $fields, $flat, $last, $count, $one, $setting, $text, $mia): void {
    $form = $flat($fields($page(), '#e-rechnung'));
    $answer = $post(['einvoice_mode' => 'business', 'einvoice_allow_xrechnung' => '1', 'sender_contact' => 'Mia Muster', 'sender_phone' => '+49 761 123456'] + $form);
    T::check(str_contains($answer[2], 'Gespeichert. E-Rechnungen: ') && $setting('einvoice_mode') === 'business', 'eingeschaltet', mb_substr($text($answer[2]), 0, 1500));
    T::same(1, (int) $one("SELECT COUNT(*) FROM cms_audit_log WHERE action LIKE '%einvoice_settings%'"), 'im Audit-Protokoll');

    $jar = (string) $site->login('mia', IA_PASSWORD);
    $checkout = $site->request('/orders.php?plan=1', $jar)['body'];
    $done = $site->request('/orders.php?plan=1', $jar, ['csrf_token' => LiveSite::csrfToken($checkout, 'class="checkout-form-section"'), 'first_name' => 'Mia', 'last_name' => 'Kundin', 'customer_type' => 'business', 'company' => 'Kunde GmbH', 'vat_id' => '', 'buyer_reference' => 'B-77',
        'address' => 'Kundenweg 5', 'zip' => '10115', 'city' => 'Berlin', 'country' => 'DE', 'email' => 'mia@kunde.example', 'payment_method' => 'invoice'])['body'];
    T::check(str_contains($done, 'Vielen Dank für Ihre Bestellung'), 'bestellt', $text(substr($done, (int) strpos($done, '<div class="checkout-container'))));
    $id = (int) $one('SELECT MAX(id) FROM cms_orders');
    $orders = $site->request('/admin/orders', $admin)['body'];
    $paid = $site->request('/admin/orders', $admin, ['csrf_token' => LiveSite::csrfToken($orders, 'method="post" action="/admin/orders'), 'action' => 'update_status', 'id' => (string) $id, 'order_id' => (string) $id, 'status' => 'paid']);
    T::same(['paid', 303], [$one('SELECT status FROM cms_orders WHERE id = ' . $id), $paid['status']], 'in der Verwaltung als bezahlt markiert');
    if ($count() === 0) {
        $post(['action' => 'create', 'order_id' => (string) $id]);
    }
    $invoice = $last();
    T::same([1, 'zugferd', $id, $mia], [$count(), $invoice['einvoice_format'] ?? null, (int) ($invoice['order_id'] ?? 0), (int) ($invoice['user_id'] ?? 0)], 'eine E-Rechnung zur Bestellung');
    $html = $page();
    T::check(str_contains($html, '>ZUGFeRD</span>') && str_contains($html, '/admin/invoices?xml=' . $invoice['id'] . '"') && str_contains($html, 'id="invFormatFilter"'), 'Liste mit Format, XML und Filter');

    $member = $site->request('/member/subscription/invoices', $jar)['body'];
    T::check(str_contains($member, 'ZUGFeRD') && str_contains($member, '/member/invoices/' . $invoice['id'] . '/xml"') && str_contains($member, 'XML herunterladen'), 'Mitglied sieht Format und XML');
    T::check(str_starts_with($site->request('/member/invoices/' . $invoice['id'], $jar)['body'], '%PDF') && hash('sha256', $site->request('/member/invoices/' . $invoice['id'] . '/xml', $jar)['body']) === $invoice['xml_sha256'], 'PDF und XML lassen sich laden');
    $other = (string) $site->login('ben', IA_PASSWORD);
    T::same([404, 404, false], [$site->request('/member/invoices/' . $invoice['id'], $other)['status'], $site->request('/member/invoices/' . $invoice['id'] . '/xml', $other)['status'], str_contains($site->request('/member/invoices', $other)['body'], $invoice['invoice_number'])], 'fremdes Mitglied sieht nichts');

    $form = $page('?reissue=' . $invoice['id']);
    T::check(str_contains($text($form), 'Rechnung ' . $invoice['invoice_number'] . ' stornieren und neu ausstellen'), 'Formular zum Neuausstellen');
    $data = $fields($form, '#rechnung-angaben');
    T::same(['Kunde GmbH', 'Mia Kundin', 'business', 'B-77', ''], [$data['customer']['company'] ?? null, $data['customer']['name'] ?? null, $data['customer']['type'] ?? null, $data['customer']['buyer_reference'] ?? null, $data['tax_mode'] ?? null], 'vorbelegt');
    $broken = $data;
    $broken['customer']['country'] = '';
    $answer = $post($flat($broken));
    T::same([1, '/admin/invoices?reissue=' . $invoice['id'], true], [$count(), $answer[1], str_contains($answer[2], 'Nichts storniert')], 'fehlende Angabe: nichts storniert');
    $data['customer']['company'] = 'Neue Firma GmbH';
    $data['reason'] = 'Falsche Firma';
    $answer = $post($flat($data));
    $rows = $pdo->query('SELECT type, einvoice_format, snapshot_json, cancels_invoice_id FROM cms_invoices ORDER BY id')->fetchAll(PDO::FETCH_NUM);
    T::same([3, 'zugferd', 'zugferd', true, (int) $invoice['id']], [count($rows), $rows[1][1] ?? null, $rows[2][1] ?? null, str_contains((string) ($rows[2][2] ?? ''), 'Neue Firma GmbH'), (int) ($rows[1][3] ?? 0)], 'Storno und neue Rechnung mit geänderter Firma', mb_substr($text($answer[2]), 0, 1500));
    T::check(str_contains($answer[2], 'neu ausgestellt: ') && !str_contains($answer[1], 'reissue='), 'Meldung, Formular geschlossen', $answer[1]);
    T::same($invoice, $pdo->query('SELECT * FROM cms_invoices WHERE id = ' . (int) $invoice['id'])->fetch(PDO::FETCH_ASSOC), 'die alte Rechnung bleibt unverändert');
    T::same('Kunde GmbH', $one('SELECT company FROM cms_orders WHERE id = ' . $id), 'die Bestellung auch');
    $member = $site->request('/member/invoices', $jar)['body'];
    T::same(3, preg_match_all('#/member/invoices/\d+/xml"#', $member), 'Mitglied sieht Rechnung, Storno und neue Rechnung');
    T::check(str_contains($page('?reissue=' . $invoice['id']), 'lässt sich nicht neu ausstellen') && str_contains($page('?reissue=999'), 'lässt sich nicht neu ausstellen'), 'kein zweites Mal');
});

T::run('Formular „Rechnung erstellen“', static function () use ($page, $post, $fields, $flat, $order, $last, $count, $one, $text, $dom, $pdo): void {
    $large = ['amount' => '500.00', 'tax_amount' => '95.00', 'total_amount' => '595.00']; // kein Kleinbetrag, die Adresse ist Pflicht
    $id = $order($large);
    $before = $count();
    $answer = $post(['action' => 'prepare', 'order_id' => (string) $id, 'send_mail' => '']);
    T::same(['/admin/invoices?create=' . $id, $before], [$answer[1], $count()], '„Empfänger und Format ändern“ öffnet das Formular');
    $data = $fields($answer[2], '#rechnung-angaben');
    T::check(str_contains($text($answer[2]), 'Automatisch: ZUGFeRD, weil Geschäftskunde in Deutschland') && str_contains($text($answer[2]), 'abgeleitet'), 'Format mit Begründung, Kundentyp abgeleitet');

    $wrong = $data;
    $wrong['customer']['country'] = 'Atlantis';
    $wrong['customer']['zip'] = '';
    $answer = $post(['action' => 'preview'] + $flat($wrong));
    $document = $dom($answer[2]);
    $field = $document->getElementById('invCustomer_country');
    T::same([$before, 'Atlantis', 'true', true], [$count(), $field?->getAttribute('value'), $field?->getAttribute('aria-invalid'), str_contains((string) $document->getElementById('invCustomer_country_error')?->textContent, 'Land')], '„Prüfen“ erstellt nichts und meldet am Feld');
    T::check(str_contains((string) $field?->getAttribute('aria-describedby'), 'invCustomer_country_error') && $document->getElementById('invCustomer_zip')?->getAttribute('aria-invalid') === 'true', 'Meldung ist mit dem Feld verbunden', $text(substr($answer[2], (int) strpos($answer[2], 'page-body'), 9000)));
    T::check(str_contains($post($flat($wrong))[1], 'create=' . $id) && $count() === $before, 'unvollständig: keine Rechnung');
    T::check(str_contains($post(['action' => 'preview'] + $flat($data))[2], 'Die Angaben sind vollständig.') && $count() === $before, 'vollständig geprüft');

    $plain = ['invoice_format' => 'pdf'] + $data;
    T::check(str_contains($post($flat($plain))[2], 'Bitte bestätige') && $count() === $before, 'einfaches PDF nur mit Bestätigung');
    $post(['confirm_plain' => '1'] + $flat($plain));
    T::same([$before + 1, ''], [$count(), (string) $last()['einvoice_format']], 'mit Bestätigung entsteht ein einfaches PDF');
    T::same(1, (int) $one("SELECT COUNT(*) FROM cms_audit_log WHERE action LIKE '%plain_pdf%'"), 'im Audit-Protokoll');

    $second = $order(['order_number' => 'ORD-GLEICH']);
    $automatic = $order(['order_number' => 'ORD-GLEICH2']);
    $post($flat($fields($page('?create=' . $second), '#rechnung-angaben')));
    $a = json_decode($last()['snapshot_json'], true);
    $post(['action' => 'create', 'order_id' => (string) $automatic]);
    $b = json_decode($last()['snapshot_json'], true);
    foreach (['a', 'b'] as $name) {
        unset($$name['number'], $$name['order_number'], $$name['order']);
        $$name = str_replace('ORD-GLEICH2', 'ORD-GLEICH', (string) json_encode($$name));
    }
    T::same($b, $a, 'unverändertes Formular: dieselbe Rechnung wie das kurze Formular');

    $xrechnung = $fields($page('?create=' . $order()), '#rechnung-angaben');
    T::check(str_contains($post(['action' => 'preview', 'invoice_format' => 'xrechnung'] + $flat($xrechnung))[2], 'id="invCustomer_buyer_reference_error"'), 'XRechnung verlangt die Referenz');
    $xrechnung['customer']['buyer_reference'] = '04011000-12345-34';
    $post(['invoice_format' => 'xrechnung'] + $flat($xrechnung));
    T::same('xrechnung', $last()['einvoice_format'], 'als XRechnung erstellt');
    T::check(str_contains($post(['action' => 'create', 'invoice_format' => 'exe', 'order_id' => (string) $order()])[2], 'Unbekanntes Format'), 'unbekanntes Format abgelehnt');
    T::check(str_contains($page('?create=' . $id), 'gibt es schon die Rechnung') && str_contains($page('?create=' . $order(['status' => 'pending'])), 'nicht bezahlt') && str_contains($page('?create[]=1'), 'nicht bezahlt'), 'ohne passende Bestellung ein Hinweis statt des Formulars');

    $open = $order(['order_number' => 'ORD-LAND', 'country' => 'Atlantis']);
    T::check(str_contains($page(), 'href="/admin/invoices?create=' . $open . '">Angaben ergänzen'), 'fehlende Angaben führen zum Formular');
    $evil = $order(['order_number' => 'ORD-XSS', 'company' => '"><script>alert(1)</script>', 'city' => "'><img src=x onerror=alert(1)>"]);
    T::check(!str_contains($html = $page('?create=' . $evil), '<script>alert(1)') && !str_contains($html, '<img src=x'), 'Angaben aus der Bestellung maskiert');
});

T::run('Liste: Filter und Spalte', static function () use ($page, $pdo, $one, $post, $last, $order, $text): void {
    foreach (['pdf' => 'einvoice_format IS NULL', 'zugferd' => "einvoice_format = 'zugferd'", 'xrechnung' => "einvoice_format = 'xrechnung'"] as $filter => $where) {
        $numbers = $pdo->query('SELECT invoice_number FROM cms_invoices WHERE ' . $where . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $html = $page('?einvoice=' . $filter);
        preg_match_all('#/admin/invoices\?download=(\d+)"#', $html, $found);
        $ids = array_unique($found[1]);
        T::same([count($numbers), true], [count($ids), $numbers !== [] && str_contains($html, $numbers[0])], 'Filter ' . $filter);
    }
    T::check(!str_contains($page('?einvoice=exe'), 'value="exe"'), 'unbekannter Filter ohne Wirkung');
    $plain = (int) $one("SELECT id FROM cms_invoices WHERE einvoice_format IS NULL AND type = 'invoice' ORDER BY id LIMIT 1");
    T::check(str_contains($page(), 'name="as_zugferd"'), 'Storno eines PDF als ZUGFeRD wählbar');
    $post(['action' => 'cancel', 'invoice_id' => (string) $plain, 'reason' => 'Test', 'as_zugferd' => '1']);
    T::same(['zugferd', $plain], [$last()['einvoice_format'], (int) $last()['cancels_invoice_id']], 'Storno als ZUGFeRD');

    // T460-41: Zeichen, die der Schrift im PDF fehlen.
    $glyphHint = 'Im PDF steht „?“ für Zeichen, die der Schrift fehlen. Das XML enthält sie.';
    T::check(!str_contains($text($page()), $glyphHint), 'ohne solche Zeichen kein Hinweis');
    $post(['action' => 'create', 'order_id' => (string) $order(['order_number' => 'ORD-ZEICHEN', 'company' => '王小明 GmbH'])]);
    T::check($last()['einvoice_format'] === 'zugferd' && str_contains($text($page()), $glyphHint), 'fehlende Zeichen: Hinweis in der Liste');
});

T::run('Vorlage der Datenschutzerklärung nennt die neuen Angaben nur bei eingeschalteter E-Rechnung', static function () use ($site, $set): void {
    $privacy = static fn (): string => $site->runPhp("require_once dirname(__DIR__) . '/includes/functions.php'; ini_set('error_log', '/dev/null');\n"
        . "require_once dirname(__DIR__) . '/admin/modules/legal/LegalSitesModule.php';\n\$class = new ReflectionClass(LegalSitesModule::class);\n"
        . "\$defaults = ['legal_profile_has_shop' => '1'];\nforeach (['cookies', 'contact_form', 'registration', 'comments', 'newsletter', 'analytics', 'external_media', 'webfonts'] as \$name) { \$defaults['legal_profile_has_' . \$name] = '0'; }\n"
        . "echo \$class->getMethod('buildPrivacyTemplate')->invoke(\$class->newInstanceWithoutConstructor(), \$defaults);");
    $on = $privacy();
    T::check(str_contains($on, '11. Vertrags- und Zahlungsabwicklung') && str_contains($on, 'ob Sie als Unternehmen oder als Privatperson bestellen') && str_contains($on, 'USt-IdNr.') && str_contains($on, 'Leitweg-ID') && str_contains($on, 'XML-Datei'), 'eingeschaltet: Absatz zu den neuen Angaben', mb_substr(strip_tags($on), 0, 800));
    $set(['einvoice_mode' => 'off']);
    $off = $privacy();
    $set(['einvoice_mode' => 'business']);
    T::check(str_contains($off, '11. Vertrags- und Zahlungsabwicklung') && !str_contains($off, 'Leitweg-ID') && !str_contains($off, 'Privatperson'), 'ausgeschaltet: Text ohne den Absatz');
});

T::run('Rechte, CSRF und fremde Ansicht', static function () use ($site, $admin, $post, $page, $order, $count, $setting, $set, $pdo, $one, $mia, $text): void {
    $editor = (string) $site->login('redaktion', IA_PASSWORD);
    $site->grant('editor', 'invoices.view');
    $html = $page('', $editor);
    $open = $order();
    $before = $count();
    T::check(str_contains($html, 'id="e-rechnung"') === false && !str_contains($html, 'value="create"') && !str_contains($page('?create=' . $open, $editor), 'id="rechnung-angaben"'), 'nur lesen: keine Karte, kein Formular');
    // Der Leser hat kein Formular und damit keinen Token dieser Seite; die Rechte prüft ein Token einer Aktion, die er darf.
    $site->grant('editor', 'invoices.manage');
    $set(['einvoice_hint_hidden' => '0']);
    foreach (['einvoice_settings' => ['einvoice_mode' => 'off'], 'einvoice_check' => ['einvoice_mode' => 'business'], 'einvoice_hint' => [], 'settings' => ['einvoice_mode' => 'off']] as $action => $values) {
        T::check(str_contains($text($post(['action' => $action] + $values, $editor)[2]), 'manage_settings'), $action . ': ohne manage_settings abgelehnt');
    }
    T::same(['business', '0'], [$setting('einvoice_mode'), $setting('einvoice_hint_hidden')], 'Einstellungen unverändert');
    $sample = $site->request('/admin/invoices?sample=zugferd', $editor);
    T::same([303, false], [$sample['status'], str_contains($sample['body'], '%PDF')], 'kein Muster ohne manage_settings');
    T::check(str_contains($page('?create=' . $open, $editor), 'id="rechnung-angaben"'), 'mit invoices.manage das Formular');
    $token = LiveSite::csrfToken($page('', $editor), 'method="post" action="/admin/invoices"');
    $site->grant('editor', 'invoices.manage', false);
    foreach (['prepare', 'preview', 'create', 'reissue'] as $action) {
        T::check(str_contains($text($post(['action' => $action, 'order_id' => (string) $open, 'invoice_id' => (string) $one("SELECT MAX(id) FROM cms_invoices WHERE type = 'invoice'")], $editor, $token)[2]), 'invoices.manage'), $action . ': ohne invoices.manage abgelehnt');
    }
    foreach (['prepare', 'preview', 'create', 'reissue', 'einvoice_settings', 'einvoice_check', 'einvoice_hint'] as $action) {
        $post(['action' => $action, 'order_id' => (string) $open, 'einvoice_mode' => 'off'], null, 'falsch');
    }
    T::same([$before, 'business', '0'], [$count(), $setting('einvoice_mode'), $setting('einvoice_hint_hidden')], 'ohne gültigen Token geschieht nichts');
    $site->request('/admin/invoices?action=einvoice_hint', $admin);
    T::same('0', $setting('einvoice_hint_hidden'), 'GET ändert nichts');

    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('view_as_enabled', '1', 1) ON DUPLICATE KEY UPDATE option_value = '1'");
    $token = LiveSite::csrfToken($page(), 'method="post" action="/admin/invoices"');
    $edit = '/admin/users?action=edit&id=' . $mia;
    $site->request($edit, $admin, ['csrf_token' => LiveSite::csrfToken($site->request($edit, $admin)['body']), 'action' => 'view_as', 'id' => (string) $mia, 'view_as_reason' => 'Mitglied vermisst eine Rechnung', 'view_as_password' => LiveSite::ADMIN_PASSWORD]);
    T::same(1, (int) $one('SELECT COUNT(*) FROM cms_view_as_sessions WHERE ended_at IS NULL'), 'Ansicht läuft');
    foreach (['?sample=zugferd', '?sample=xrechnung', '?create=' . $open, '?reissue=1'] as $query) {
        T::same(403, $site->request('/admin/invoices' . $query, $admin)['status'], 'fremde Ansicht: ' . $query . ' gesperrt');
    }
    foreach (['preview', 'reissue', 'remove_files', 'einvoice_settings', 'einvoice_hint'] as $action) {
        T::same(403, $site->request('/admin/invoices', $admin, ['csrf_token' => $token, 'action' => $action, 'order_id' => (string) $open, 'einvoice_mode' => 'off'])['status'], 'fremde Ansicht: ' . $action . ' gesperrt');
    }
    T::same([$before, 'business'], [$count(), $setting('einvoice_mode')], 'nichts geändert');
    preg_match('/name="view_as_token" value="([0-9a-f]{64})"/', $site->request('/admin', $admin)['body'], $m);
    $site->request('/view-as/end', $admin, ['view_as_token' => $m[1] ?? '']);
});

T::run('Dateien ohne Rechnung: Anzeige, Rechte, Bestätigung, Audit', static function () use ($site, $pdo, $one, $page, $post, $text, $admin): void {
    T::check(!str_contains($page(), 'id="dateien-ohne-rechnung"'), 'ohne solche Dateien keine Karte');
    $folder = $site->dir . '/private/invoices/' . date('Y') . '/';
    $paths = [];
    foreach (['RE-2026-90001-0123abcd.pdf', 'RE-2026-90001-4567abcd.xml', 'RE-2026-90002-0123abcd.pdf', 'RE-2026-90003-0123abcd.pdf'] as $i => $name) {
        file_put_contents($folder . $name, 'x');
        touch($folder . $name, time() - ($i === 3 ? 60 : 7200));
        $paths[] = date('Y') . '/' . $name;
    }
    $invoice = (string) $one('SELECT pdf_path FROM cms_invoices ORDER BY id LIMIT 1');
    touch($site->dir . '/private/invoices/' . $invoice, time() - 7200);
    $html = $page();
    $card = (string) strstr($html, 'id="dateien-ohne-rechnung"');
    T::check(str_contains($card, 'Dateien ohne Rechnung: 3') && str_contains($card, 'RE-2026-90001-0123abcd.pdf') && !str_contains($card, 'RE-2026-90003') && !str_contains($card, basename($invoice)), 'Zahl und Namen, ohne neue Dateien und ohne Rechnungen');
    T::check(str_contains($text($html), 'ältere Sicherung der Datenbank') && str_contains($text($html), 'Bei 3 von 3 Dateien kennt die Datenbank auch die Nummer im Namen nicht.'), 'Warnung zur eingespielten Datenbank');
    T::check(!str_contains(substr($card, 0, (int) strpos($card, '</form>')), 'checked'), 'nichts vorgewählt');
    $there = static fn (): array => array_map(static fn (string $path): bool => is_file($site->dir . '/private/invoices/' . $path), [...$paths, $invoice]);
    $all = ['action' => 'remove_files', 'files[0]' => $paths[0], 'files[1]' => $invoice, 'files[2]' => $paths[3], 'files[3]' => '../../config.php', 'files[4]' => $paths[1]];

    $editor = (string) $site->login('redaktion', IA_PASSWORD);
    $site->grant('editor', 'invoices.manage');
    $token = LiveSite::csrfToken($page('', $editor), 'method="post" action="/admin/invoices"');
    $site->grant('editor', 'invoices.manage', false);
    $card = (string) strstr($page('', $editor), 'id="dateien-ohne-rechnung"');
    T::check(str_contains($card, 'RE-2026-90001-0123abcd.pdf') && !str_contains($card, 'name="files[]"') && !str_contains($card, 'Dateien entfernen'), 'nur lesen: Namen ohne Auswahl und Knopf');
    T::check(str_contains($text($post($all + ['confirm' => '1'], $editor, $token)[2]), 'invoices.manage'), 'ohne invoices.manage abgelehnt');
    $post($all + ['confirm' => '1'], null, 'falsch');
    T::check(str_contains($post($all)[2], 'Bitte bestätige'), 'ohne Bestätigung abgelehnt');
    T::check(str_contains($post(['action' => 'remove_files', 'confirm' => '1'])[2], 'mindestens eine Datei'), 'ohne Auswahl abgelehnt');
    $site->request('/admin/invoices?action=remove_files&confirm=1&files[]=' . $paths[0], $admin);
    T::same([true, true, true, true, true], $there(), 'alle Dateien noch da');

    $answer = $post($all + ['confirm' => '1']);
    T::check(str_contains($text($answer[2]), '2 Datei(en) ohne Rechnung entfernt. 3 blieben') && str_contains($answer[2], 'Dateien ohne Rechnung: 1'), 'Ergebnis genannt', mb_substr($text($answer[2]), 0, 1500));
    T::same([false, false, true, true, true], $there(), 'nur ausgewählte Dateien ohne Rechnung entfernt');
    $audit = $pdo->query("SELECT * FROM cms_audit_log WHERE action = 'invoices.remove_files'")->fetchAll(PDO::FETCH_ASSOC);
    T::check(count($audit) === 1 && str_contains(json_encode($audit), 'RE-2026-90001-0123abcd.pdf') && !str_contains(json_encode($audit), basename($invoice)), 'ein Audit-Eintrag mit den Namen', json_encode($audit));
    T::check(str_contains($post(['action' => 'remove_files', 'files[0]' => $invoice, 'confirm' => '1'])[2], 'Nichts entfernt.') && is_file($site->dir . '/private/invoices/' . $invoice), 'Datei einer Rechnung bleibt');
});

T::run('Eingeschaltet, aber Angaben fehlen', static function () use ($page, $post, $set, $setting, $text): void {
    $set(['sender_street' => '']);
    T::check(str_contains($page(), 'es fehlen aber Angaben') && str_contains($text($page()), 'Straße und Hausnummer fehlt'), 'Warnung über der Liste');
    $answer = $post(['action' => 'einvoice_settings', 'einvoice_mode' => 'business', 'einvoice_allow_xrechnung' => '1', 'sender_contact' => 'Buchhaltung', 'sender_phone' => '+49 761 123456', 'sender_country_code' => '']);
    T::check(str_contains($answer[2], 'Solange Angaben fehlen') && $setting('sender_contact') === 'Buchhaltung', 'Speichern geht, mit Hinweis');
    T::check(str_contains($post(['action' => 'einvoice_settings', 'einvoice_mode' => 'off'])[2], 'E-Rechnungen sind aus.'), 'Ausschalten geht immer');
    T::check(str_contains($page(), 'id="invFormatFilter"'), 'mit vorhandenen E-Rechnungen bleibt die Spalte');
    $set(['sender_street' => 'Hauptstraße 1']);
});

T::run('Ausgeschaltet: einzelne E-Rechnung, Übergangsweg', static function () use ($page, $post, $fields, $flat, $order, $last): void {
    $data = $fields($html = $page('?create=' . $order()), '#rechnung-angaben');
    T::check(str_contains($html, 'PDF, weil E-Rechnungen ausgeschaltet sind') && !str_contains($html, 'name="confirm_plain"'), 'Automatik ist PDF');
    $post($flat(['invoice_format' => 'zugferd'] + $data));
    T::same('zugferd', $last()['einvoice_format'], 'einzeln als ZUGFeRD erstellt');
});

T::run('Browser: 390 und 1280 Pixel, Tastatur, axe', static function () use ($site, $pdo, $order, $set): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ignored, $missing);
    if ($node === '' || $missing !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $set(['einvoice_hint_hidden' => '0']);
    $pdo->exec('DELETE FROM cms_login_attempts');
    $id = $order(['order_number' => 'ORD-BROWSER', 'country' => 'Atlantis']);
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD, (string) $id, 'mia', IA_PASSWORD])) . ' 2>&1', $lines, $code);
    $finished = false;
    foreach ($lines as $line) {
        $result = json_decode($line, true);
        if (is_array($result) && isset($result['label'])) {
            T::check($result['ok'] === true, $result['label'], (string) ($result['detail'] ?? ''));
        } elseif (str_starts_with($line, 'axe-core fehlt')) {
            T::info($line);
        }
        $finished = $finished || $line === 'fertig';
    }
    T::check($code === 0 && $finished, 'Ablauf vollständig', implode("\n", array_slice($lines, -25)));
});

T::run('Vor dem Datenbank-Update', static function () use ($site, $pdo, $admin, $page, $post, $setting, $text): void {
    $mode = $setting('einvoice_mode');
    $pdo->exec('ALTER TABLE cms_invoices DROP COLUMN xml_sha256');
    foreach (['', '?create=1', '?reissue=1', '?einvoice=zugferd', '?sample=zugferd'] as $query) {
        T::check($site->request('/admin/invoices' . $query, $admin)['status'] < 400, 'Seite antwortet: ' . ($query ?: 'Liste'));
    }
    T::check(str_contains($text($page()), 'erst nach dem Datenbank-Update') && str_contains($page(), 'name="einvoice_mode" aria-describedby="invEinvoiceModeHint" disabled'), 'Karte nennt das Datenbank-Update');
    T::check(str_contains($post(['action' => 'einvoice_settings', 'einvoice_mode' => 'business'])[2], 'erst nach dem Datenbank-Update') && $setting('einvoice_mode') === $mode, 'Einschalten abgelehnt');
    T::check($site->request('/member/invoices', (string) $site->login('mia', IA_PASSWORD))['status'] === 200, 'Mitgliederseite antwortet');
});

T::run('Server-Protokoll ohne PHP-Fehler', static function () use ($site): void {
    $log = $site->logs();
    T::check(preg_match('/PHP (Fatal error|Warning|Deprecated|Notice)|Uncaught/', $log) !== 1, 'keine Fatal Errors, Warnungen oder Hinweise', substr($log, -2500));
});

T::finish('invoice-admin');
