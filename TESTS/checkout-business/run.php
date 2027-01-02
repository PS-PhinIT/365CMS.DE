<?php
/**
 * Bestellablauf mit E-Rechnung (4.6.0, Paket B): „Ich bestelle als“, Firma, USt-IdNr., Referenz und XRechnung in `orders.php`.
 *
 *  - Teil 1 (immer): Muster der USt-IdNr. je Land, Prüfung der Eingaben, Ableitung bei Bestellungen ohne Kundentyp, Sprachtexte.
 *  - Teil 2 (mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER): Wegwerf-Installation über HTTP, also ohne JavaScript: E-Rechnung aus wie in 4.5.4
 *    (T460-03, nur Kasse), Pflichtfelder und gespeicherte Werte (T460-10), Meldungen am Feld (T460-11), Verlängerung (T460-12), Steuer
 *    und Preis unverändert (T460-82, S460-10, S460-11).
 *  - Teil 3 (zusätzlich node und Playwright): `browser.cjs` bei 390 und 1280 Pixeln, mit und ohne JavaScript, mit axe (CMS_TEST_AXE).
 *
 * `fixtures/` hält die Kasse von 4.5.4 fest. Neu schreiben: --kasse-454=<orders.php aus 4.5.4>.
 *
 *   CMS_TEST_DB_HOST=127.0.0.1 CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… php TESTS/checkout-business/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Payments\EInvoice\CountryCodes;
use CMS\Services\Payments\EInvoice\EInvoiceCustomer as Customer;

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('USt-IdNr.: Schreibweise und Muster je Land (D46-16)', static function (): void {
    T::same(
        ['DE123456789', 'ATU12345678', 'CHE123456789MWST', 'IE1+12345W', 'FRXX123456789', '', ''],
        array_map(Customer::normalizeVatId(...), [' de 123 456 789 ', "atu\u{00A0}1234 5678", 'CHE-123.456.789 MWST', 'IE1+12345W', "fr\u{2013}xx123456789", '  ', "\xff"]),
        'ohne Leerzeichen, Punkte und Striche, Großbuchstaben'
    );
    $patterns = (new ReflectionClassConstant(Customer::class, 'VAT_PATTERNS'))->getValue();
    $prefixes = array_map(static fn (string $code): string => $code === 'GR' ? 'EL' : $code, CountryCodes::EU);
    T::same([], array_diff($prefixes, array_keys($patterns)), 'jeder EU-Staat hat ein Muster');
    T::same([], array_keys(array_filter($patterns, static fn (array $entry, string $code): bool => !str_starts_with($entry[1], $code) || !Customer::isVatId($entry[1]) || Customer::normalizeVatId($entry[1]) !== $entry[1], ARRAY_FILTER_USE_BOTH)), 'jedes Beispiel passt zu seinem Muster');
    foreach (['DE023456789', 'DE12345678', 'DE1234567890', 'AT12345678', 'ATU1234567', 'NL123456789001', 'ES12345678', 'CHE12345678', 'GR123456789', 'US123456789', '123456789', 'DE', '', "DE123456789\n", 'ДЕ123456789'] as $wrong) {
        T::check(!Customer::isVatId($wrong), 'abgelehnt: ' . json_encode($wrong));
    }
    foreach (['ESB12345678', 'ES12345678Z', 'IE1234567W', 'IE1+12345W', 'LT123456789012', 'XIGD123', 'CHE123456789'] as $right) {
        T::check(Customer::isVatId($right), 'angenommen: ' . $right);
    }
    // Was der Bestellablauf annimmt, muss die E-Rechnung ausgeben können.
    $rules = new ReflectionMethod(\CMS\Services\Payments\EInvoice\EInvoiceRules::class, 'isVatId');
    T::same([], array_values(array_filter(array_column($patterns, 1), static fn (string $vat): bool => !$rules->invoke(null, $vat))), 'EInvoiceRules nimmt dieselben Nummern an');
});

T::run('Eingaben prüfen (S460-10)', static function (): void {
    $errors = static fn (array $input, string $country = 'DE', bool $offered = true): array => array_map(static fn (array $error): string => substr($error[0], strlen('checkout.einvoice.error.')), Customer::fromInput($input, $country, $offered)['errors']);
    $business = ['customer_type' => 'business', 'company' => 'Muster GmbH'];
    T::same([['customer_type' => 'type'], ['customer_type' => 'type'], ['customer_type' => 'type']], [$errors([]), $errors(['customer_type' => 'admin']), $errors(['customer_type' => 'Business'])], 'Kundentyp nur aus der Liste');
    T::same([['company' => 'company'], []], [$errors(['company' => ' '] + $business), $errors($business)], 'Firma Pflicht bei Unternehmen');
    T::same([['vat_id' => 'vat_format'], ['vat_id' => 'vat_prefix'], []], [$errors($business + ['vat_id' => 'DE1']), $errors($business + ['vat_id' => '123456789']), $errors($business + ['vat_id' => 'atu 12345678'])], 'USt-IdNr.');
    T::same([[], ['buyer_reference' => 'reference_length']], [$errors($business + ['buyer_reference' => str_repeat('ä', 100)]), $errors($business + ['buyer_reference' => str_repeat('ä', 101)])], 'Referenz bis 100 Zeichen');
    $wish = $business + ['xrechnung' => '1'];
    T::same(
        [['buyer_reference' => 'reference_required'], ['xrechnung' => 'xrechnung_country'], ['xrechnung' => 'xrechnung_off'], []],
        [$errors($wish), $errors($wish + ['buyer_reference' => 'A-1'], 'AT'), $errors($wish + ['buyer_reference' => 'A-1'], 'DE', false), $errors($wish + ['buyer_reference' => 'A-1'])],
        'XRechnung nur mit Referenz, Adresse in Deutschland und Erlaubnis'
    );
    T::same(
        ['company' => 'Muster GmbH', 'customer_type' => 'business', 'vat_id' => 'DE123456789', 'buyer_reference' => '04011000-12345-34', 'einvoice_format' => 'xrechnung'],
        Customer::fromInput(['customer_type' => 'business', 'company' => ' Muster GmbH ', 'vat_id' => 'de 123456789', 'buyer_reference' => ' 04011000-12345-34 ', 'xrechnung' => '1'], 'DE', true)['contact'],
        'vereinheitlichte Werte'
    );
    T::same(
        ['contact' => ['company' => '', 'customer_type' => 'private', 'vat_id' => '', 'buyer_reference' => '', 'einvoice_format' => ''], 'errors' => []],
        Customer::fromInput(['customer_type' => 'private', 'company' => 'X', 'vat_id' => 'falsch', 'buyer_reference' => str_repeat('x', 300), 'xrechnung' => '1'], 'DE', true),
        'Privatperson: Angaben zum Unternehmen zählen nicht'
    );
    T::same(
        [false, false, true, true, false, true],
        array_map(static fn (array $s): bool => Customer::offersXrechnung(['einvoice_mode' => $s[0], 'einvoice_allow_xrechnung' => $s[1], 'tax_mode' => $s[2]]), [
            ['off', '1', 'standard'], ['business', '0', 'standard'], ['business', '1', 'standard'], ['all', '1', 'standard'], ['business', '1', 'small_business'], ['all', '1', 'small_business'],
        ]),
        'Angebot folgt den Einstellungen'
    );
});

T::run('T460-12: Bestellung ohne Kundentyp (D46-08)', static function (): void {
    $of = static fn (array|object $order): array => array_slice(Customer::forOrder($order), 0, 2);
    $json = static fn (array $contact): string => (string) json_encode($contact);
    T::same(['type' => 'business', 'type_source' => 'derived'], $of(['company' => 'Muster GmbH', 'contact_data' => null]), 'Firma: Unternehmen');
    T::same(['type' => 'business', 'type_source' => 'derived'], $of(['company' => '', 'contact_data' => $json(['company' => 'Muster GmbH'])]), 'Firma nur in contact_data');
    T::same(['type' => 'private', 'type_source' => 'derived'], $of((object) ['company' => ' ', 'contact_data' => '{kaputt']), 'keine Firma: Privatperson, unlesbare Angaben stören nicht');
    T::same(['type' => 'private', 'type_source' => 'given'], $of(['company' => 'Muster GmbH', 'contact_data' => $json(['customer_type' => 'private'])]), 'eigene Angabe geht vor');
    T::same(['type' => 'business', 'type_source' => 'derived'], $of(['company' => 'Muster GmbH', 'contact_data' => $json(['customer_type' => ['x']])]), 'unbrauchbarer Kundentyp zählt nicht');
    T::same(
        ['type' => 'business', 'type_source' => 'given', 'vat_id' => 'DE123456789', 'buyer_reference' => 'A-1', 'einvoice_format' => 'xrechnung'],
        Customer::forOrder(['contact_data' => $json(['customer_type' => 'business', 'vat_id' => 'de 123456789', 'buyer_reference' => 'A-1', 'einvoice_format' => 'xrechnung'])]),
        'alle Angaben'
    );
    T::same(['', ''], array_values(array_intersect_key(Customer::forOrder(['contact_data' => $json(['vat_id' => ['x'], 'einvoice_format' => 'docx'])]), ['vat_id' => 1, 'einvoice_format' => 1])), 'fremde Werte entfallen');
});

T::run('Texte in beiden Sprachen', static function (): void {
    $keys = [];
    foreach (['de', 'en'] as $locale) {
        preg_match_all('/^  "(checkout\.einvoice\.[^"]+)": "(.*)"$/m', (string) file_get_contents(ABSPATH . 'lang/' . $locale . '.yaml'), $matches);
        $keys[$locale] = array_combine($matches[1], $matches[2]);
    }
    T::same(array_keys($keys['de']), array_keys($keys['en']), 'gleiche Schlüssel');
    $placeholders = static fn (array $texts): array => array_filter(array_map(static fn (string $text): string => preg_match_all('/\{\w+\}/', $text, $m) ? implode(',', $m[0]) : '', $texts));
    T::same($placeholders($keys['de']), $placeholders($keys['en']), 'gleiche Platzhalter');
    $source = file_get_contents(ABSPATH . 'orders.php') . file_get_contents(ABSPATH . 'core/Services/Payments/EInvoice/EInvoiceCustomer.php');
    preg_match_all("/'(checkout\\.einvoice\\.[a-z_.]*[a-z_])'/", $source, $used);
    $used = array_unique([...$used[1], ...array_map(static fn (string $type): string => 'checkout.einvoice.type.' . $type, Customer::TYPES)]);
    sort($used);
    $known = array_keys($keys['de']);
    sort($known);
    T::same($known, $used, 'jeder Text benutzt, keiner fehlt');
});

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish('checkout-business');
}

$site = LiveSite::start('checkoutbusiness');
$pdo = $site->pdo();
$pdo->exec("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly, price_yearly, is_active) VALUES (1, 'Profi', 'profi', 11.90, 119.00, 1)");

/** Rechnungseinstellungen setzen. */
$invoices = static function (array $values) use ($site): void {
    $output = $site->runPhp('CMS\Services\SettingsService::getInstance()->setMany("invoices", ' . var_export($values, true) . '); echo "ok";');
    if (!str_ends_with($output, 'ok')) {
        throw new \RuntimeException('Einstellungen nicht gespeichert: ' . $output);
    }
};
$option = static function (string $name, string $value) use ($site, $pdo): void {
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)')->execute([$name, $value]);
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
};
/** Formular laden und absenden; Antwort des POST. */
$order = static function (array $post, string $query = 'plan=1') use ($site, $pdo): string {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $jar = $site->newJar();
    $form = $site->request('/orders.php?' . $query, $jar)['body'];

    return $site->request('/orders.php?' . $query, $jar, $post + [
        'csrf_token' => LiveSite::csrfToken($form, 'checkout-form-section'), 'first_name' => 'Erika', 'last_name' => 'Muster', 'company' => '',
        'address' => 'Hauptstraße 1', 'zip' => '12345', 'city' => 'Musterstadt', 'country' => 'DE', 'email' => 'kasse@example.test', 'payment_method' => 'invoice',
    ])['body'];
};
$last = static fn (): array => $pdo->query('SELECT * FROM cms_orders ORDER BY id DESC LIMIT 1')->fetch() ?: [];
$count = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM cms_orders')->fetchColumn();
$placed = static fn (string $html): bool => str_contains($html, 'Vielen Dank für Ihre Bestellung');
/** Kasse ohne Token, Bestellnummer und das, was das Theme darum legt. */
$extract = static function (string $html): string {
    $start = strpos($html, '<div class="checkout-container');
    $end = strpos($html, '</article>', (int) $start);

    return (string) preg_replace(['/(name="csrf_token" value=")[^"]+/', '/BST\d{6}-\d+/'], ['$1TOKEN', 'BST000000-0000'], substr($html, (int) $start, (int) $end - (int) $start));
};
/** Meldung, auf die `aria-describedby` des Feldes zeigt. */
$fieldError = static function (string $html, string $selector): string {
    $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $field = $document->querySelector($selector);
    $texts = [];
    foreach (explode(' ', (string) $field?->getAttribute('aria-describedby')) as $id) {
        if (str_starts_with($id, 'checkout-error-')) {
            $texts[] = trim((string) $document->getElementById($id)?->textContent);
        }
    }

    return $field?->getAttribute('aria-invalid') === 'true' ? implode(' ', $texts) : '';
};

T::run('T460-03: E-Rechnung aus, Kasse wie in 4.5.4', static function () use ($site, $order, $last, $extract, $argv): void {
    $option454 = array_values(array_filter($argv ?? [], static fn (string $arg): bool => str_starts_with($arg, '--kasse-454=')))[0] ?? '';
    $states = static function () use ($site, $order, $last, $extract): array {
        $pages = ['formular' => $extract($site->request('/orders.php?plan=1', $site->newJar())['body']), 'fehler' => $extract($order(['zip' => '', 'company' => 'Muster & Söhne']))];
        // Felder der E-Rechnung im POST dürfen ausgeschaltet nichts bewirken.
        $pages['danke'] = $extract($order(['company' => 'Muster & Söhne', 'customer_type' => 'business', 'vat_id' => 'DE123456789', 'buyer_reference' => 'A-1', 'xrechnung' => '1']));
        $row = $last();
        unset($row['id'], $row['order_number'], $row['created_at'], $row['updated_at']);
        // Spalten, die spätere Fassungen ergänzen, gehören nicht zum Vergleich.
        $known = json_decode((string) @file_get_contents(__DIR__ . '/fixtures/bestellung-454.txt'), true);
        $row = is_array($known) ? array_intersect_key($row, $known) : $row;
        $pages['bestellung'] = (string) json_encode($row, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

        return $pages;
    };
    if ($option454 !== '') {
        copy(substr($option454, strlen('--kasse-454=')), $site->dir . '/orders.php');
        foreach ($states() as $name => $content) {
            file_put_contents(__DIR__ . '/fixtures/' . $name . '-454.txt', $content);
        }
        echo 'Fixtures neu geschrieben' . PHP_EOL;
        exit(0); // orders.php aus 4.5.4 kann im Zwischenspeicher des Servers bleiben
    }
    foreach ($states() as $name => $content) {
        T::check(strlen($content) > 200, $name . ': Ausschnitt gefunden');
        $expected = (string) file_get_contents(__DIR__ . '/fixtures/' . $name . '-454.txt');
        // Einzige gewollte Abweichung (4.6.0): Die festen Spalten `1fr 350px` am Rahmen entfallen, weil dem Formular im Standard-Theme nur
        // rund 200 Pixel blieben. Felder, Werte, Reihenfolge und alle übrigen Stile bleiben; das prüft weiter der ganze Vergleich.
        $expected = str_replace('<div class="checkout-grid cms-s-f819741c6ac2">', '<div class="checkout-grid">', $expected, $columns);
        T::same(in_array($name, ['formular', 'fehler'], true) ? 1 : 0, $columns, $name . ': Rahmen der Spalten');
        T::same($expected, $content, $name . ': sonst Byte für Byte wie 4.5.4');
    }
    $page = $site->request('/orders.php?plan=1', $site->newJar())['body'];
    T::check(!str_contains($page, 'data-checkout-business') && !str_contains($page, 'checkout-fieldset') && !str_contains($page, 'customer_type'), 'weder Felder noch Skript oder Stile der E-Rechnung');
});

T::run('Spalten der E-Rechnung fehlen noch: Kasse wie ausgeschaltet', static function () use ($site, $pdo, $invoices): void {
    $invoices(['einvoice_mode' => 'all']);
    $columns = $pdo->query("SHOW CREATE TABLE cms_invoices")->fetch()['Create Table'];
    $pdo->exec('ALTER TABLE cms_invoices RENAME COLUMN xml_sha256 TO xml_sha256_weg');
    try {
        $page = $site->request('/orders.php?plan=1', $site->newJar());
        T::same([200, true, false], [$page['status'], str_contains($page['body'], 'Zahlungspflichtig bestellen'), str_contains($page['body'], 'customer_type')], 'HTTP 200, Formular ohne Kundentyp');
    } finally {
        $pdo->exec('ALTER TABLE cms_invoices RENAME COLUMN xml_sha256_weg TO xml_sha256');
    }
    T::same($columns, $pdo->query("SHOW CREATE TABLE cms_invoices")->fetch()['Create Table'], 'Tabelle wieder wie vorher');
});

/** Startet `browser.cjs` und übernimmt die Prüfungen; false ohne node oder Playwright. */
$browser = static function (string ...$arguments) use ($site, $pdo): bool {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ignored, $missing);
    if ($node === '' || $missing !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return false;
    }
    $pdo->exec('DELETE FROM cms_login_attempts');
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, ...$arguments])) . ' 2>&1', $lines, $code);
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

    return true;
};

T::run('E-Rechnung aus: Breite des Formulars bei 390 bis 1600 Pixeln, auch mit Regeln eines Themes', static function () use ($browser): void {
    $browser('spalten');
});

$invoices(['einvoice_mode' => 'business', 'einvoice_allow_xrechnung' => '1', 'sender_name' => 'Beispiel GmbH', 'sender_street' => 'Weg 1', 'sender_zip' => '10115', 'sender_city' => 'Berlin', 'sender_country' => 'DE', 'tax_number' => '12/345/67890', 'send_mail' => '0']);

T::run('T460-10: Unternehmen und Privatperson ohne JavaScript', static function () use ($site, $order, $last, $placed, $fieldError): void {
    $page = $site->request('/orders.php?plan=1', $site->newJar())['body'];
    $document = \Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR);
    $names = [];
    foreach ($document->querySelectorAll('.checkout-form-section [name]') as $field) {
        $names[$field->getAttribute('name')] = $field->closest('[hidden]') === null && !$field->hasAttribute('disabled');
    }
    T::same(['csrf_token', 'customer_type', 'first_name', 'last_name', 'company', 'vat_id', 'buyer_reference', 'xrechnung', 'address', 'zip', 'city', 'country', 'email', 'payment_method'], array_keys($names), 'Felder und Reihenfolge');
    T::same([true], array_values(array_unique($names)), 'alle sichtbar und bedienbar');
    T::same(0, $document->querySelectorAll('[name="customer_type"][checked]')->length, 'nichts vorgewählt');
    T::same(0, $document->querySelectorAll('.checkout-fieldset [style]')->length, 'neue Felder ohne style-Attribut');
    $help = implode(' ', array_map(static fn (string $id): string => (string) $document->getElementById($id)?->textContent, array_filter(explode(' ', (string) $document->querySelector('[name="buyer_reference"]')?->getAttribute('aria-describedby')))));
    T::check(str_contains($help, 'Leitweg-ID') && str_contains($help, 'Bitte keine persönlichen Angaben.'), 'S460-18: Hilfe am Feld Referenz warnt vor persönlichen Angaben', $help);

    T::check($placed($order(['customer_type' => 'business', 'company' => 'Muster & Söhne GmbH', 'vat_id' => 'de 123 456 789', 'buyer_reference' => '04011000-12345-34', 'xrechnung' => '1'])), 'Unternehmen: bestellt');
    $row = $last();
    T::same(
        ['first_name' => 'Erika', 'last_name' => 'Muster', 'company' => 'Muster & Söhne GmbH', 'address' => 'Hauptstraße 1', 'zip' => '12345', 'city' => 'Musterstadt', 'country' => 'DE', 'email' => 'kasse@example.test', 'phone' => '',
            'customer_type' => 'business', 'vat_id' => 'DE123456789', 'buyer_reference' => '04011000-12345-34', 'einvoice_format' => 'xrechnung'],
        json_decode((string) $row['contact_data'], true),
        'Unternehmen: contact_data'
    );
    T::same('Muster & Söhne GmbH', $row['company'], 'Unternehmen: Firma in der Spalte');

    T::check($placed($order(['customer_type' => 'business', 'company' => 'Muster GmbH'])), 'Unternehmen nur mit Firma: bestellt');
    T::same(['business', '', '', ''], array_values(array_intersect_key(json_decode((string) $last()['contact_data'], true), array_flip(Customer::CONTACT_KEYS))), 'freiwillige Angaben leer gespeichert');

    T::check($placed($order(['customer_type' => 'private', 'company' => 'Soll nicht zählen', 'vat_id' => 'DE123456789', 'buyer_reference' => 'A-1', 'xrechnung' => '1'])), 'Privatperson: bestellt');
    $row = $last();
    T::same(['', 'private', '', '', ''], array_values(array_intersect_key(json_decode((string) $row['contact_data'], true), array_flip(['company', ...Customer::CONTACT_KEYS]))), 'Privatperson: Angaben zum Unternehmen nicht gespeichert');
    T::same('', $row['company'], 'Privatperson: keine Firma in der Spalte');
});

T::run('T460-11: Meldung am Feld, Eingaben bleiben', static function () use ($order, $count, $fieldError, $invoices, $site): void {
    $before = $count();
    $company = ['customer_type' => 'business', 'company' => 'Muster GmbH'];
    $radio = 'fieldset[role="radiogroup"]';
    foreach ([['customer_type' => 'admin'], ['customer_type' => ''], ['customer_type' => ['business']], []] as $post) {
        T::same('Bitte wählen Sie, ob Sie als Unternehmen oder als Privatperson bestellen.', $fieldError($order($post), $radio), 'Kundentyp ' . json_encode($post));
    }
    $html = $order(['customer_type' => 'business', 'company' => ' ', 'vat_id' => 'DE12<b>"', 'buyer_reference' => str_repeat('R', 101), 'xrechnung' => '1', 'zip' => '', 'city' => 'Ort & "Teil"', 'country' => 'DE', 'email' => 'keine-adresse']);
    T::same(
        ['Bitte geben Sie Ihre Firma an.', 'Diese USt-IdNr. ist nicht richtig geschrieben. So sieht sie für dieses Land aus: DE123456789.', 'Die Referenz darf höchstens 100 Zeichen lang sein.', 'Bitte füllen Sie dieses Feld aus.', 'Bitte geben Sie eine gültige E-Mail-Adresse ein.', ''],
        array_map(static fn (string $name): string => $fieldError($html, '[name="' . $name . '"]'), ['company', 'vat_id', 'buyer_reference', 'zip', 'email', 'city']),
        'alle Fehler auf einmal, je am Feld'
    );
    $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $value = static fn (string $name): ?string => $document->querySelector('[name="' . $name . '"]')?->getAttribute('value');
    T::same(['DE12<b>"', str_repeat('R', 101), 'Ort & "Teil"', 'keine-adresse', 'Hauptstraße 1'], array_map($value, ['vat_id', 'buyer_reference', 'city', 'email', 'address']), 'Eingaben bleiben unverändert stehen');
    T::same(['business', true], [$document->querySelector('[name="customer_type"][checked]')?->getAttribute('value'), $document->querySelector('[name="xrechnung"]')?->hasAttribute('checked')], 'Auswahl bleibt');
    T::same('Bitte prüfen Sie die markierten Felder.', trim((string) $document->querySelector('.checkout-container [role="alert"]')?->textContent), 'Hinweis über dem Formular');
    $ids = array_map(static fn ($node): string => $node->getAttribute('id'), iterator_to_array($document->querySelectorAll('.checkout-container [id]')));
    T::same($ids, array_values(array_unique($ids)), 'keine doppelte ID');

    T::same('Bitte beginnen Sie mit dem Länderkürzel, zum Beispiel DE123456789. Möglich sind Nummern aus der EU, Nordirland und der Schweiz.', $fieldError($order($company + ['vat_id' => '123456789']), '[name="vat_id"]'), 'USt-IdNr. ohne Länderkürzel');
    T::same('Für eine XRechnung brauchen wir Ihre Referenz, bei Behörden die Leitweg-ID.', $fieldError($order($company + ['xrechnung' => '1']), '[name="buyer_reference"]'), 'XRechnung ohne Referenz');
    T::check(str_starts_with($fieldError($order($company + ['xrechnung' => '1', 'buyer_reference' => 'A-1', 'country' => 'AT']), '[name="xrechnung"]'), 'Eine XRechnung gibt es nur mit Rechnungsadresse in Deutschland.'), 'XRechnung nach Österreich');
    T::check(!str_contains($order(['customer_type' => 'private', 'last_name' => '', 'company' => 'X']), 'checkout-error-company'), 'Privatperson: keine Meldung zur Firma');

    $invoices(['einvoice_allow_xrechnung' => '0']);
    T::check(!str_contains($site->request('/orders.php?plan=1', $site->newJar())['body'], 'name="xrechnung"'), 'ohne Erlaubnis kein Wunsch XRechnung');
    T::check(str_contains($order($company + ['xrechnung' => '1', 'buyer_reference' => 'A-1']), 'Eine XRechnung ist gerade nicht möglich.'), 'eingeschmuggelter Wunsch: abgelehnt mit Meldung');
    $invoices(['einvoice_allow_xrechnung' => '1']);
    T::same($before, $count(), 'keine Bestellung gespeichert');
});

T::run('S460-10, S460-11: Preis und Steuer unverändert', static function () use ($order, $last, $pdo, $option, $placed): void {
    $amounts = static function (array $post) use ($order, $last): array {
        $order($post + ['amount' => '0.01', 'total_amount' => '0.01', 'tax_mode' => 'reverse_charge', 'einvoice_format' => 'zugferd']);

        return array_values(array_intersect_key($last(), array_flip(['amount', 'tax_amount', 'total_amount', 'status'])));
    };
    $expected = ['10.00', '1.90', '11.90', 'pending'];
    T::same($expected, $amounts(['customer_type' => 'private']), 'Privatperson');
    T::same($expected, $amounts(['customer_type' => 'business', 'company' => 'Muster GmbH', 'vat_id' => 'ATU12345678', 'country' => 'AT']), 'Unternehmen in Österreich mit USt-IdNr.');
    T::same('', json_decode((string) $last()['contact_data'], true)['einvoice_format'], 'Format aus dem POST zählt nicht');
});

T::run('T460-82: Befreiung bleibt bei USt-IdNr. aus dem Bestellablauf', static function () use ($site, $order, $last, $pdo, $option, $invoices): void {
    $option('tax_rate', '0');
    $invoices(['exempt_note' => 'Steuerfreie Leistung nach § 4 Nr. 21 UStG', 'einvoice_mode' => 'business']);
    $order(['customer_type' => 'business', 'company' => 'Muster GmbH', 'vat_id' => 'ATU12345678', 'country' => 'AT']);
    $id = (int) $last()['id'];
    $pdo->exec("UPDATE cms_orders SET status = 'paid', paid_at = NOW() WHERE id = {$id}");
    $output = $site->runPhp('require_once ABSPATH . "assets/autoload.php"; $i = CMS\Services\Payments\InvoiceService::getInstance()->createForOrder(' . $id . '); echo "#" . json_encode([$i["error"] ?? "", $i["invoice"]["tax_mode"] ?? "", $i["invoice"]["snapshot"]["tax_note"] ?? "", $i["invoice"]["snapshot"]["customer"]["vat_id"] ?? ""]) . "#";');
    T::same(['', 'standard', 'Steuerfreie Leistung nach § 4 Nr. 21 UStG', 'ATU12345678'], json_decode(explode('#', $output)[1] ?? '', true), 'kein Reverse Charge', $output);
    $option('tax_rate', '19');
    $invoices(['exempt_note' => '']);
});

T::run('T460-12: Verlängerung mit und ohne Kundentyp', static function () use ($site, $pdo, $order, $last): void {
    $user = $site->createUser('verlaengerung', 'Verlaengerung-2026!x', 'member');
    $renew = static function (array $contact, string $company) use ($site, $pdo, $order, $last, $user): array {
        static $run = 0;
        $run++;
        $order(['customer_type' => 'private']);
        $id = (int) $last()['id'];
        $pdo->prepare("UPDATE cms_orders SET user_id = ?, status = 'paid', provider = 'stripe', payment_method = 'stripe', paid_at = '2026-01-10 10:00:00', company = ?, contact_data = ? WHERE id = ?")
            ->execute([$user, $company, json_encode($contact), $id]);
        $pdo->exec("INSERT INTO cms_user_subscriptions (user_id, plan_id, status, billing_cycle, start_date, provider, provider_subscription_id) VALUES ({$user}, 1, 'active', 'monthly', '2026-01-10 10:00:00', 'stripe', 'sub_b_{$run}')");
        $output = $site->runPhp('require_once ABSPATH . "assets/autoload.php";
            $service = new CMS\Services\Payments\PaymentService(null, new CMS\Services\Payments\PaymentSettings(["test_mode" => "0", "stripe_enabled" => "1", "recurring" => "1", "stripe_secret_live" => "sk_live_abcdefghijklmnop", "stripe_webhook_secret_live" => "whsec_abcdefghijklmnop"]));
            $body = json_encode(["id" => "evt_b_' . $run . '", "type" => "invoice.paid", "livemode" => true, "data" => ["object" => ["id" => "in_b_' . $run . '", "billing_reason" => "subscription_cycle", "subscription" => "sub_b_' . $run . '", "amount_paid" => 1190, "currency" => "eur"]]]);
            $time = time();
            echo json_encode($service->handleWebhook("stripe", ["stripe-signature" => "t={$time},v1=" . hash_hmac("sha256", "{$time}.{$body}", "whsec_abcdefghijklmnop")], $body));');
        $renewal = $pdo->query("SELECT * FROM cms_orders WHERE payment_ref = 'in_b_{$run}'")->fetch() ?: [];
        T::check($renewal !== [] && (int) $renewal['id'] !== $id, 'Folgebestellung angelegt', $output);
        $pdo->exec("DELETE FROM cms_orders WHERE user_id = {$user}");
        $pdo->exec("DELETE FROM cms_user_subscriptions WHERE user_id = {$user}");

        return Customer::forOrder($renewal);
    };
    T::same(
        ['type' => 'business', 'type_source' => 'given', 'vat_id' => 'DE123456789', 'buyer_reference' => 'A-1', 'einvoice_format' => 'xrechnung'],
        $renew(['customer_type' => 'business', 'vat_id' => 'DE123456789', 'buyer_reference' => 'A-1', 'einvoice_format' => 'xrechnung'], 'Muster GmbH'),
        'Angaben übernommen'
    );
    T::same(['business', 'derived'], array_slice(array_values($renew(['last_name' => 'Muster'], 'Muster GmbH')), 0, 2), 'alte Bestellung mit Firma: abgeleitet Unternehmen');
    T::same(['private', 'derived'], array_slice(array_values($renew(['last_name' => 'Muster'], '')), 0, 2), 'alte Bestellung ohne Firma: abgeleitet Privatperson');
});

T::run('Englisch: Website in englischer Sprache', static function () use ($order, $option, $fieldError): void {
    $option('language', 'en');
    $html = $order(['customer_type' => 'business', 'vat_id' => 'DE1']);
    T::check(str_contains($html, 'I am ordering as') && str_contains($html, 'Reference for your invoice') && !str_contains($html, 'checkout.einvoice.'), 'Beschriftungen');
    T::same(['Please enter your company.', 'This VAT ID is not written correctly. For this country it looks like this: DE123456789.'], [$fieldError($html, '[name="company"]'), $fieldError($html, '[name="vat_id"]')], 'Meldungen');
    $option('language', 'de');
});

T::run('Browser: 390 und 1280 Pixel, mit und ohne JavaScript, axe', static function () use ($browser, $pdo): void {
    $pdo->exec('DELETE FROM cms_orders');
    if (!$browser()) {
        return;
    }
    $saved = array_map(static fn (array $row): array => array_values(array_intersect_key(json_decode((string) $row['contact_data'], true), array_flip(['company', ...Customer::CONTACT_KEYS]))), $pdo->query('SELECT contact_data FROM cms_orders ORDER BY id')->fetchAll());
    T::same([
        ['Muster GmbH', 'business', 'DE123456789', '04011000-12345-34', 'xrechnung'],
        ['', 'private', '', '', ''],
        ['Muster GmbH', 'business', 'ATU12345678', '', ''],
        ['', 'private', '', '', ''],
    ], $saved, 'gespeicherte Angaben: mit JavaScript Unternehmen und Privatperson, ohne JavaScript ebenso');
});

T::run('Server-Protokoll ohne PHP-Fehler', static function () use ($site): void {
    $log = $site->logs();
    T::check(preg_match('/PHP (Fatal error|Warning|Deprecated|Notice)|Uncaught/', $log) !== 1, 'keine Fatal Errors, Warnungen oder Hinweise', substr($log, -1500));
});

T::finish('checkout-business');
