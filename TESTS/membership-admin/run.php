<?php
/**
 * Mitgliedschaften verwalten und neu freie Inhalte melden (Release 4.6.2; K462-15, K462-18, K462-20, K462-21; T462-14, 18, 19, 25).
 *
 * In einer Installation: `dienst.php` Pause, Beginn und Webhooks während der Pause, `sammel.php` tägliche Sammelnachricht, `last.php`
 * 50.000 Abos mit 500 Inhalten, `wege.php` Verwaltung, Mitgliederbereich und Abmeldelink über HTTP samt gleichzeitigen Aktionen und dem Stand
 * vor dem Datenbank-Update, `browser.php` zwei Breiten mit axe, Tastatur und ohne Skript.
 *
 * Aufruf: CMS_TEST_DB_HOST=… CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… php TESTS/membership-admin/run.php [-v]
 * Einzelne Teile: MEMBERSHIP_ADMIN_TEILE=dienst,sammel
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
$repo = dirname(__DIR__, 2);
$teile = array_filter(explode(',', (string) getenv('MEMBERSHIP_ADMIN_TEILE')));
$teil = static fn (string $name): bool => $teile === [] || in_array($name, $teile, true);

T::run('Texte und Dokumentation', static function () use ($repo): void {
    $texte = [];
    foreach (['de', 'en'] as $sprache) {
        preg_match_all('/^  "(member\.(?:contents_digest|subscription\.paused|notifications\.pref\.(?:email|notify)_contents)[^"]*)": "(.*)"$/m', (string) file_get_contents($repo . '/CMS/lang/' . $sprache . '.yaml'), $m);
        $texte[$sprache] = array_combine($m[1], $m[2]);
    }
    T::check(count($texte['de']) >= 18, 'Texte vorhanden');
    T::same(array_keys($texte['de']), array_keys($texte['en']), 'dieselben Schlüssel in beiden Sprachen');
    $platz = static fn (array $alle): array => array_map(static function (string $text): array {
        preg_match_all('/\{\w+\}/', $text, $m);
        sort($m[0]);

        return $m[0];
    }, $alle);
    T::same($platz($texte['de']), $platz($texte['en']), 'dieselben Platzhalter');
    $fest = (string) file_get_contents($repo . '/CMS/core/Services/FixedTextTranslator.php');
    preg_match_all("/'((?:Das Abo|Die Testphase|Kein aktives|Dieses Paket hat|Die Kündigung)[^']*)'/", (string) strstr((string) strstr((string) file_get_contents($repo . '/CMS/core/Services/Payments/PaymentService.php'), 'function cancelMemberSubscription'), '// ── Admin', true), $m);
    T::same([], array_values(array_filter($m[1], static fn (string $text): bool => !str_contains($fest, "'{$text}' =>"))), 'Meldungen zur Kündigung gibt es auf Englisch');
    T::check(str_contains((string) file_get_contents($repo . '/DOC/core/HOOKS-REFERENCE.md'), '`cms_subscription_begin_changed`'), 'Hook dokumentiert');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

const MA_PASS = 'Passwort-123!';

$site = LiveSite::start('membership-admin');
$pdo = $site->pdo();
$site->request('/');
$pdo->exec('DELETE FROM cms_subscription_plans');
$pdo->exec("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly, price_yearly, is_active, sort_order, trial_days) VALUES (41, 'Gratis', 'free', 0, 0, 1, 1, 0), (42, 'Silber', 'silber', 9, 90, 1, 2, 0), (43, 'Gold', 'gold', 19, 190, 1, 3, 14)");
$pdo->exec("INSERT INTO cms_user_groups (id, name, slug, plan_id, is_active) VALUES (51, 'Team', 'team', 42, 1)");

$section = static function (string $label, string $datei) use ($site): void {
    $ausgabe = $site->runPhp('require ' . var_export(__DIR__ . '/vorbereiten.php', true) . ";\nrequire " . var_export(__DIR__ . '/' . $datei, true) . ';');
    $ergebnis = json_decode(explode('@@', $ausgabe)[1] ?? '', true);
    T::run($label, static function () use ($ergebnis, $ausgabe): void {
        T::check(is_array($ergebnis) && $ergebnis !== [], 'Skript läuft durch', mb_substr($ausgabe, -1500));
        foreach ($ergebnis ?: [] as [$soll, $ist, $text]) {
            T::same($soll, $ist, $text);
        }
    });
};
if ($teil('dienst')) {
    $section('Pause, Beginn und Webhooks', 'dienst.php');
}
if ($teil('sammel')) {
    $section('Sammelnachricht', 'sammel.php');
}
if ($teil('last')) {
    $section('50.000 Abos und 500 Inhalte', 'last.php');
}
$site->runPhp('require ' . var_export(dirname(__DIR__) . '/content-access/helfer.php', true) . '; Zugriff::leeren(); Zugriff::merker();');
foreach (['browser', 'wege'] as $name) {
    if ($teil($name)) {
        require __DIR__ . '/' . $name . '.php';
    }
}

T::run('Keine Fehler im Protokoll', static function () use ($site): void {
    T::same(0, preg_match_all('/PHP (?:Fatal|Warning|Deprecated|Notice)/', $site->logs()), 'kein PHP-Fehler', substr($site->logs(), -1500));
});

$site->stop();
T::finish('membership-admin');
