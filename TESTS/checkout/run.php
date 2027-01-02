<?php
/**
 * Öffentlicher Checkout `orders.php` Ende zu Ende über HTTP (Audit 4.3.6, AP-436-02: RACE-01, ACCESS-07).
 *
 * Legt eine Wegwerf-Installation an (`TESTS/lib/LiveSite.php`: echter Installer, eingebauter PHP-Server ohne Router-Skript,
 * `orders.php` wird direkt ausgeliefert wie unter Apache) und prüft den echten Einstieg, nicht die Dienste:
 *  - Kassenseite: HTTP 200 mit Formular, CSRF-Token, Sitzungs-Cookie und Sicherheits-Headern, kein Fatal Error im Theme;
 *  - Gastbestellung: falsches Token wird abgewiesen, gültiges legt die Bestellung an und reiht die Bestätigung an den Kunden
 *    und die Kopie an ADMIN_EMAIL in die Mail-Warteschlange;
 *  - angemeldetes Mitglied: Bestellung mit `user_id`;
 *  - Bestätigungsmail: Kundenname nur aus Buchstaben, Leerzeichen, Bindestrich und Apostroph, gekürzt; höchstens drei
 *    Bestätigungen je Empfängeradresse und 24 Stunden (Groß-/Kleinschreibung gleich), die Bestellung selbst bleibt möglich;
 *  - Ratenlimit: fünf Bestellungen je IP und Stunde;
 *  - Wartungsmodus: GET und POST liefern für Besucher 503 ohne neue Bestellung, Admins öffnen das Formular weiter;
 *  - Adressvarianten desselben Postfachs („+…“, Anführungszeichen) zählen für die Grenze je Empfänger gemeinsam, Namen
 *    mit Buchstaben, die wie Satzzeichen aussehen („evilꓸcom“), ergeben keine Domain in der Anrede.
 *
 * Ohne Datenbank (CMS_TEST_DB_HOST/CMS_TEST_DB_USER) überspringt sich der HTTP-Teil mit Hinweis (Exit 0).
 *
 *   CMS_TEST_DB_HOST=127.0.0.1 CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… php TESTS/checkout/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Einbindung (Quelltext)', static function (): void {
    $orders = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/orders.php');
    $boot = strpos($orders, '\\CMS\\Bootstrap::instance();');
    T::check($boot !== false, 'orders.php startet den Bootstrap (Sitzung, Security::init, Hilfsfunktionen)');
    T::check($boot !== false && $boot > (int) strpos($orders, "require_once CORE_PATH . 'autoload.php';") && $boot < (int) strpos($orders, 'Database::instance();'), 'Bootstrap nach dem Autoloader und vor den Diensten');
    T::check($boot !== false && $boot > (int) strpos($orders, "cache/.update.lock"), 'Update-Sperre weiterhin vor Konfiguration und Bootstrap');
    T::check(str_contains($orders, "ini_set('session.gc_probability', '0');"), 'keine Sitzungsbereinigung mit PHP-Standardlebensdauer');
    T::check(str_contains($orders, 'InlineStyleRewriter::startBuffer('), 'Style-Rewriter für die CSP');
    $maintenance = strpos($orders, "\\CMS\\Router::maintenanceResponseFor('/order')");
    T::check($maintenance !== false && $boot !== false && $maintenance > $boot && $maintenance < (int) strpos($orders, 'Database::instance();')
        && $maintenance < (int) strpos($orders, "\$_SERVER['REQUEST_METHOD'] === 'POST'"), 'Wartungsweiche direkt nach dem Bootstrap, vor Diensten und Bestelllogik (RACE-01)');
});

/** Hilfsfunktionen ohne Abhängigkeiten aus orders.php laden (die Datei selbst startet den Bootstrap). */
function coLoadOrdersFunction(string $name): void
{
    if (function_exists($name)) {
        return;
    }
    $orders = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/orders.php');
    $start = strpos($orders, 'function ' . $name . '(');
    $end = $start === false ? false : strpos($orders, "\n}\n", $start);
    if ($start === false || $end === false) {
        throw new \RuntimeException('Funktion ' . $name . ' nicht in orders.php gefunden');
    }
    eval(substr($orders, $start, $end + 2 - $start));
}

T::run('Bestätigungsmail: Kennung je Postfach und Name ohne Satzzeichen-Buchstaben (ACCESS-07)', static function (): void {
    defined('ABSPATH') || define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
    require_once dirname(__DIR__, 2) . '/CMS/core/Security.php';
    coLoadOrdersFunction('cms_checkout_mail_name');
    $same = ['opfer@example.test', 'OPFER@Example.TEST', 'opfer+1@example.test', 'opfer+x+y@example.test', '"opfer"@example.test', '"op\\fer"@example.test', '"opfer+2"@example.test'];
    T::same(array_fill(0, count($same), 'opfer@example.test'), array_map(\CMS\Security::mailboxIdentifier(...), $same), 'Groß-/Kleinschreibung, Subadresse und Anführungszeichen: dieselbe Kennung');
    T::same(['jdoe@gmail.com', 'jdoe@gmail.com', 'j.doe@example.test', '+x@example.test', 'opfer@[127.0.0.1]'], array_map(\CMS\Security::mailboxIdentifier(...), ['J.Doe+news@GoogleMail.com', 'jdoe@gmail.com', 'j.doe@example.test', '+x@example.test', 'opfer@[127.0.0.1]']), 'Punkte nur bei Gmail, „+“ am Anfang bleibt, andere Domains unverändert');
    T::check(\CMS\Security::mailboxIdentifier('opfer@example.test') !== \CMS\Security::mailboxIdentifier('opfer2@example.test'), 'verschiedene Postfächer: verschiedene Kennungen');

    $cases = [
        'evilꓸcom ꓽ login' => 'evil com login',     // U+A4F8/U+A4FD (Lisu-Tonbuchstaben, \p{Lm})
        'evilˑcom' => 'evil com',                     // U+02D1 (\p{Lm})
        'evil․com' => 'evil com',                     // U+2024 (NFKC → „.“)
        'ｅｖｉｌ．ｃｏｍ' => 'evil com',               // Vollbreite (NFKC)
        'evilᐟcom' => '',                             // lateinisch + kanadische Silbenschrift (U+141F) in einem Wort
        'httpsꓽᐟᐟevil' => 'https',
        'Mаx Muster' => 'Muster',                     // kyrillisches „а“ im lateinischen Wort
        "Zoë Anne O'Brien-Müller" => "Zoë Anne O'Brien-Müller",
        'Hawaiʻi Kalani' => 'Hawai’i Kalani',
        'Иван Петров' => 'Иван Петров',
        '山田たろう' => '山田たろう',
        'Nguyễn Văn An' => 'Nguyễn Văn An',
        'สมชาย นั้น' => 'สมชาย นั้น',
    ];
    foreach ($cases as $input => $expected) {
        T::same($expected, cms_checkout_mail_name($input), 'Name ' . json_encode($input, JSON_UNESCAPED_UNICODE));
    }
    $zalgo = cms_checkout_mail_name('Max' . str_repeat("\u{0301}", 60) . 'imilian');
    T::check(preg_match('/\p{M}{4}/u', $zalgo) !== 1 && str_starts_with($zalgo, 'Ma') && str_ends_with($zalgo, 'imilian'), 'höchstens drei kombinierende Zeichen in Folge', $zalgo);
});

if (!LiveSite::configured()) {
    echo '  ' . LiveSite::skipNotice() . PHP_EOL;
    T::info(LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('checkout');
$site->pdo()->exec("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly, price_yearly, is_active) VALUES (1, 'Profi', 'profi', 11.90, 119.00, 1)");

/** @return array<string, string> */
function coOrderForm(string $token, string $email, string $lastName = 'Muster', string $firstName = 'Erika'): array
{
    return [
        'csrf_token' => $token,
        'first_name' => $firstName,
        'last_name' => $lastName,
        'company' => '',
        'address' => 'Hauptstraße 1',
        'zip' => '12345',
        'city' => 'Musterstadt',
        'country' => 'DE',
        'email' => $email,
        'phone' => '',
        'payment_method' => 'invoice',
    ];
}

/** CSRF-Token des Bestellformulars (nicht das des Abmelde-Formulars im Theme-Kopf). */
function coToken(string $html): string
{
    return LiveSite::csrfToken($html, 'class="checkout-form-section"'); // nicht die Regel im Kopf der Seite
}

/** Formular laden und absenden (eigene Sitzung je `$jar`); Antwort des POST. */
function coOrder(LiveSite $site, string $jar, string $email, string $lastName = 'Muster', string $firstName = 'Erika'): array
{
    $form = $site->request('/orders.php?plan=1', $jar);

    return $site->request('/orders.php?plan=1', $jar, coOrderForm(coToken($form['body']), $email, $lastName, $firstName));
}

/** Fehlermeldung der Kassenseite (für Fehlermeldungen der Suite). */
function coAlert(string $html): string
{
    return preg_match('/role="alert"[^>]*>(.*?)<\/div>/s', $html, $m) === 1 ? trim(strip_tags($m[1])) : 'Status-/Fehlertext nicht gefunden: ' . substr(strip_tags($html), -300);
}

function coCount(LiveSite $site, string $sql, array $params = []): int
{
    $statement = $site->pdo()->prepare($sql);
    $statement->execute($params);

    return (int) $statement->fetchColumn();
}

/** Ratenlimit des Checkouts je IP zurücksetzen (Abschnitte unabhängig voneinander). */
function coResetIpLimit(LiveSite $site): void
{
    $site->pdo()->exec("DELETE FROM cms_login_attempts WHERE action = 'checkout_order'");
}

/** Einstellung setzen und den Datei-Cache der Installation leeren (OptionStore/Einstellungen neu laden). */
function coSetOption(LiveSite $site, string $name, string $value): void
{
    $site->pdo()->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)')
        ->execute([$name, $value]);
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            @unlink($file);
        }
    }
}

T::run('Kassenseite über den echten Einstieg (RACE-01)', static function () use ($site): void {
    $jar = $site->newJar();
    $page = $site->request('/orders.php?plan=1', $jar);
    T::same(200, $page['status'], 'GET /orders.php?plan=1: HTTP 200');
    T::check(str_contains($page['body'], 'Bestellung abschließen') && str_contains($page['body'], 'Zahlungspflichtig bestellen'), 'Formular wird gerendert');
    T::check(str_contains($page['body'], '</html>'), 'Seite vollständig (Theme-Footer erreicht)', substr($page['body'], -300));
    T::check(coToken($page['body']) !== '', 'CSRF-Token im Formular');
    T::check(!str_contains($site->logs(), 'Call to undefined function'), 'kein Fatal Error (Hilfsfunktionen geladen)', substr($site->logs(), -800));
    $cookies = implode("\n", $page['headers']['set-cookie'] ?? []);
    T::check(preg_match('/^PHPSESSID=[^;]+;.*HttpOnly/mi', $cookies) === 1, 'Sitzungs-Cookie gesetzt (HttpOnly)', $cookies);
    T::check(isset($page['headers']['content-security-policy']) || isset($page['headers']['content-security-policy-report-only']), 'Content-Security-Policy gesetzt');
    T::check(isset($page['headers']['x-frame-options']) && isset($page['headers']['x-content-type-options']), 'X-Frame-Options und X-Content-Type-Options gesetzt');
    T::check(str_contains(strtolower(implode(',', $page['headers']['cache-control'] ?? [])), 'private'), 'Cache-Control: private');
    // Inline-Styles der Kassenseite laufen über den Style-Rewriter (CSP style-src-attr), wie bei Seiten über index.php.
    T::check(!str_contains($page['body'], 'class="checkout-container" style="'), 'style-Attribute in Klassen überführt (CSP)');

    $unknown = $site->request('/orders.php?plan=999', $site->newJar());
    T::check($unknown['status'] === 302 && str_ends_with(parse_url($unknown['location'], PHP_URL_PATH) ?: '', '/'), 'unbekannter Tarif: Weiterleitung', $unknown['status'] . ' ' . $unknown['location']);
});

T::run('Gastbestellung: CSRF, Bestellung, Mail an Kunde (RACE-01)', static function () use ($site): void {
    coResetIpLimit($site);
    $jar = $site->newJar();
    $form = $site->request('/orders.php?plan=1', $jar);
    $bad = $site->request('/orders.php?plan=1', $jar, coOrderForm('falsch', 'kunde@example.test'));
    T::check(str_contains($bad['body'], 'Sicherheitsüberprüfung fehlgeschlagen'), 'falsches Token: Meldung');
    T::same(0, coCount($site, 'SELECT COUNT(*) FROM cms_orders'), 'falsches Token: keine Bestellung');
    $foreign = $site->request('/orders.php?plan=1', $site->newJar(), coOrderForm(coToken($form['body']), 'kunde@example.test'));
    T::check(str_contains($foreign['body'], 'Sicherheitsüberprüfung fehlgeschlagen'), 'Token einer anderen Sitzung: abgewiesen');

    $form = $site->request('/orders.php?plan=1', $jar);
    $ok = $site->request('/orders.php?plan=1', $jar, coOrderForm(coToken($form['body']), 'kunde@example.test'));
    T::same(200, $ok['status'], 'POST mit gültigem Token: HTTP 200');
    T::check(str_contains($ok['body'], 'Vielen Dank für Ihre Bestellung'), 'Erfolgsseite', coAlert($ok['body']));
    $order = $site->pdo()->query('SELECT * FROM cms_orders ORDER BY id DESC LIMIT 1')->fetch() ?: [];
    T::same(['pending', null, 'kunde@example.test', 'Erika Muster', 'invoice'], [$order['status'] ?? null, array_key_exists('user_id', $order) ? $order['user_id'] : 'x', $order['customer_email'] ?? null, $order['customer_name'] ?? null, $order['payment_method'] ?? null], 'Bestellung als Gast gespeichert');
    T::check(str_contains($ok['body'], (string) ($order['order_number'] ?? '#')), 'Bestellnummer auf der Erfolgsseite');
    T::check(str_contains($ok['body'], 'Bestätigung an'), 'Erfolgsseite meldet versendete Bestätigung');
    $mail = $site->pdo()->query("SELECT subject, body FROM cms_mail_queue WHERE recipient = 'kunde@example.test'")->fetchAll();
    T::same(1, count($mail), 'eine Bestätigung an den Kunden in der Warteschlange');
    T::check(str_starts_with((string) ($mail[0]['subject'] ?? ''), 'Ihre Bestellung ') && str_contains((string) ($mail[0]['body'] ?? ''), 'Guten Tag Erika Muster,'), 'Betreff und Anrede', (string) ($mail[0]['body'] ?? ''));
    T::same(1, coCount($site, "SELECT COUNT(*) FROM cms_mail_queue WHERE recipient = ? AND subject LIKE 'Neue Bestellung %'", [LiveSite::ADMIN_EMAIL]), 'Kopie an ADMIN_EMAIL');
});

T::run('Angemeldetes Mitglied bestellt (RACE-01)', static function () use ($site): void {
    coResetIpLimit($site);
    $userId = $site->createUser('kaeufer', 'Kaeufer-Passwort-2026!', 'member', 'kaeufer@example.test');
    $jar = $site->login('kaeufer', 'Kaeufer-Passwort-2026!');
    T::check($jar !== null, 'Mitglied angemeldet');
    if ($jar === null) {
        return;
    }
    $form = $site->request('/orders.php?plan=1', $jar);
    T::check(str_contains($form['body'], 'value="kaeufer@example.test"') && !str_contains($form['body'], 'Melden Sie sich an'), 'Formular erkennt die Anmeldung (E-Mail vorbelegt)');
    $ok = $site->request('/orders.php?plan=1', $jar, coOrderForm(coToken($form['body']), 'kaeufer@example.test'));
    T::check(str_contains($ok['body'], 'Vielen Dank für Ihre Bestellung'), 'Bestellung angenommen', coAlert($ok['body']));
    T::same($userId, coCount($site, "SELECT user_id FROM cms_orders WHERE customer_email = 'kaeufer@example.test'"), 'Bestellung mit user_id des Mitglieds');
});

T::run('Bestätigungsmail: Kundenname bereinigt, Grenze je Empfänger (ACCESS-07)', static function () use ($site): void {
    coResetIpLimit($site);
    $phish = 'Ihre Zahlung ist fehlgeschlagen, bitte unter 0123 456789 anrufen: https://evil.example/pay?x=1 <b>jetzt</b>';
    $ok = coOrder($site, $site->newJar(), 'opfer@example.test', $phish, 'Max');
    T::check(str_contains($ok['body'], 'Vielen Dank für Ihre Bestellung'), 'Bestellung angenommen');
    $body = (string) $site->pdo()->query("SELECT body FROM cms_mail_queue WHERE recipient = 'opfer@example.test' ORDER BY id LIMIT 1")->fetchColumn();
    $salutation = strtok($body, "\n");
    T::check(str_starts_with((string) $salutation, 'Guten Tag Max '), 'Anrede mit Vorname', (string) $salutation);
    foreach (['0123', '456789', '.', ':', '<', '?', '/', ','] as $needle) {
        T::check(!str_contains(substr(rtrim((string) $salutation, ','), strlen('Guten Tag')), $needle), 'Anrede ohne ' . json_encode($needle), (string) $salutation);
    }
    T::check(mb_strlen((string) $salutation) <= mb_strlen('Guten Tag ,') + 60, 'Name in der Anrede gekürzt (höchstens 60 Zeichen)', (string) $salutation);
    T::check(!str_contains($body, 'evil.example') && !str_contains($body, '0123'), 'Mailtext ohne Telefonnummer und Adresse aus dem Formular');

    $legit = coOrder($site, $site->newJar(), 'zweite@example.test', "O'Brien-Müller", 'Zoë Anne');
    T::check(str_contains($legit['body'], 'Vielen Dank'), 'echter Name: Bestellung angenommen');
    T::same("Guten Tag Zoë Anne O'Brien-Müller,", strtok((string) $site->pdo()->query("SELECT body FROM cms_mail_queue WHERE recipient = 'zweite@example.test'")->fetchColumn(), "\n"), 'echte Namen mit Umlaut, Bindestrich und Apostroph bleiben');
    $nameOnly = coOrder($site, $site->newJar(), 'leer@example.test', '0123 4567', '');
    T::check(str_contains($nameOnly['body'], 'Vielen Dank'), 'Name ohne Buchstaben: Bestellung angenommen');
    T::same('Guten Tag,', strtok((string) $site->pdo()->query("SELECT body FROM cms_mail_queue WHERE recipient = 'leer@example.test'")->fetchColumn(), "\n"), 'Name ohne Buchstaben: Anrede ohne Namen');

    // Grenze je Empfängeradresse: die Bestätigung an opfer@ ging einmal; zwei weitere gehen noch, die vierte nicht.
    coResetIpLimit($site);
    coOrder($site, $site->newJar(), 'opfer@example.test');
    coOrder($site, $site->newJar(), 'Opfer@Example.test');
    T::same(3, coCount($site, "SELECT COUNT(*) FROM cms_mail_queue WHERE LOWER(recipient) = 'opfer@example.test'"), 'drei Bestätigungen an dieselbe Adresse');
    $before = coCount($site, 'SELECT COUNT(*) FROM cms_orders');
    $fourth = coOrder($site, $site->newJar(), 'OPFER@example.test');
    T::check(str_contains($fourth['body'], 'Vielen Dank für Ihre Bestellung'), 'vierte Bestellung an dieselbe Adresse: Bestellung angenommen');
    T::same($before + 1, coCount($site, 'SELECT COUNT(*) FROM cms_orders'), 'vierte Bestellung gespeichert');
    T::same(3, coCount($site, "SELECT COUNT(*) FROM cms_mail_queue WHERE LOWER(recipient) = 'opfer@example.test'"), 'vierte Bestätigung an dieselbe Adresse nicht versendet');
    T::check(str_contains($fourth['body'], 'konnte gerade nicht versendet werden'), 'Erfolgsseite nennt die fehlende Bestätigung');
    T::same(1, coCount($site, "SELECT COUNT(*) FROM cms_mail_queue WHERE recipient = ? AND BINARY body LIKE BINARY '%Kunde: OPFER@example.test%'", [LiveSite::ADMIN_EMAIL]), 'Kopie an ADMIN_EMAIL trotzdem (Bestellung ist eingegangen)');

    // Adressvarianten desselben Postfachs zählen mit (vorher: je Variante drei weitere Bestätigungen).
    coResetIpLimit($site);
    $customerMails = "SELECT COUNT(*) FROM cms_mail_queue WHERE recipient <> '" . LiveSite::ADMIN_EMAIL . "' AND LOWER(recipient) LIKE '%opfer%'";
    $before = coCount($site, 'SELECT COUNT(*) FROM cms_orders');
    foreach (['opfer+x@example.test', '"opfer"@example.test', 'Opfer+news@Example.test'] as $variant) {
        $result = coOrder($site, $site->newJar(), $variant);
        T::check(str_contains($result['body'], 'Vielen Dank für Ihre Bestellung') && str_contains($result['body'], 'konnte gerade nicht versendet werden'), 'Variante ' . $variant . ': Bestellung angenommen, keine Bestätigung', coAlert($result['body']));
    }
    T::same($before + 3, coCount($site, 'SELECT COUNT(*) FROM cms_orders'), 'Bestellungen der Varianten gespeichert');
    T::same(3, coCount($site, $customerMails), 'keine weitere Bestätigung an Varianten derselben Adresse (bleibt bei drei)');

    // Buchstaben, die wie Satzzeichen aussehen: keine Domain in der Anrede.
    coResetIpLimit($site);
    $lisu = coOrder($site, $site->newJar(), 'lisu@example.test', 'evilꓸcom ꓽ login', 'Max');
    T::check(str_contains($lisu['body'], 'Vielen Dank'), 'Name mit Lisu-Tonbuchstaben: Bestellung angenommen');
    T::same('Guten Tag Max evil com login,', strtok((string) $site->pdo()->query("SELECT body FROM cms_mail_queue WHERE recipient = 'lisu@example.test'")->fetchColumn(), "\n"), 'Anrede ohne „ꓸ“ und „ꓽ“');
});

T::run('Ratenlimit je IP: fünf Bestellungen je Stunde', static function () use ($site): void {
    coResetIpLimit($site);
    $before = coCount($site, 'SELECT COUNT(*) FROM cms_orders');
    for ($i = 1; $i <= 5; $i++) {
        $result = coOrder($site, $site->newJar(), 'limit' . $i . '@example.test');
        T::check(str_contains($result['body'], 'Vielen Dank'), 'Bestellung ' . $i . ' angenommen');
    }
    $blocked = coOrder($site, $site->newJar(), 'limit6@example.test');
    T::check(str_contains($blocked['body'], 'Zu viele Bestellversuche'), 'sechste Bestellung: Ratenlimit');
    T::same($before + 5, coCount($site, 'SELECT COUNT(*) FROM cms_orders'), 'genau fünf Bestellungen gespeichert');
    T::same(0, coCount($site, "SELECT COUNT(*) FROM cms_mail_queue WHERE recipient = 'limit6@example.test'"), 'keine Mail für die abgewiesene Bestellung');
});

T::run('Wartungsmodus gilt auch für orders.php (RACE-01)', static function () use ($site): void {
    coResetIpLimit($site);
    $jar = $site->newJar();
    $form = $site->request('/orders.php?plan=1', $jar);
    $token = coToken($form['body']);
    T::check($token !== '', 'Formular vor der Wartung geladen');
    $adminJar = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    T::check($adminJar !== null, 'Admin angemeldet');
    $ordersBefore = coCount($site, 'SELECT COUNT(*) FROM cms_orders');
    $mailsBefore = coCount($site, 'SELECT COUNT(*) FROM cms_mail_queue');

    coSetOption($site, 'maintenance_mode', '1');
    try {
        T::same(503, $site->request('/', $site->newJar())['status'], 'Startseite: 503 (Wartung aktiv)');
        $get = $site->request('/orders.php?plan=1', $site->newJar());
        T::same(503, $get['status'], 'GET /orders.php?plan=1: 503');
        T::check(!str_contains($get['body'], 'Zahlungspflichtig bestellen') && !str_contains($get['body'], 'checkout-form-section'), 'kein Bestellformular');
        T::check(str_contains($get['body'], 'gewartet') || str_contains($get['body'], 'Wartung'), 'Wartungsseite', substr(strip_tags($get['body']), 0, 300));
        T::same(['3600'], $get['headers']['retry-after'] ?? [], 'Retry-After wie im Router');
        T::check(str_contains(strtolower(implode(',', $get['headers']['cache-control'] ?? [])), 'no-store'), 'Cache-Control: no-store');
        $post = $site->request('/orders.php?plan=1', $jar, coOrderForm($token, 'wartung@example.test'));
        T::same(503, $post['status'], 'POST /orders.php?plan=1 mit gültigem Token: 503');
        T::same($ordersBefore, coCount($site, 'SELECT COUNT(*) FROM cms_orders'), 'keine Bestellung gespeichert');
        T::same($mailsBefore, coCount($site, 'SELECT COUNT(*) FROM cms_mail_queue'), 'keine Mail eingereiht');
        T::same(503, $site->request('/order?plan=1', $site->newJar())['status'], '/order über den Router: 503');
        if ($adminJar !== null) {
            $admin = $site->request('/orders.php?plan=1', $adminJar);
            T::same(200, $admin['status'], 'Admin: Kassenseite trotz Wartung HTTP 200');
            T::check(str_contains($admin['body'], 'Zahlungspflichtig bestellen'), 'Admin: Formular wird gerendert');
        }
    } finally {
        coSetOption($site, 'maintenance_mode', '0');
    }
    T::same(200, $site->request('/orders.php?plan=1', $site->newJar())['status'], 'Wartung aus: Kassenseite wieder HTTP 200');
});

T::run('Server-Protokoll ohne PHP-Fehler', static function () use ($site): void {
    $log = $site->logs();
    T::check(preg_match('/PHP (Fatal error|Warning|Deprecated|Notice)|Uncaught/', $log) !== 1, 'keine Fatal Errors, Warnungen oder Hinweise', substr($log, -1500));
});

T::finish();
