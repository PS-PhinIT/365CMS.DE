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
 *  - Ratenlimit: fünf Bestellungen je IP und Stunde.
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
    return LiveSite::csrfToken($html, 'checkout-form-section');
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

T::run('Server-Protokoll ohne PHP-Fehler', static function () use ($site): void {
    $log = $site->logs();
    T::check(preg_match('/PHP (Fatal error|Warning|Deprecated|Notice)|Uncaught/', $log) !== 1, 'keine Fatal Errors, Warnungen oder Hinweise', substr($log, -1500));
});

T::finish();
