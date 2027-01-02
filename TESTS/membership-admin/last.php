<?php
/** 50.000 Abos mit 500 Inhalten: Zeit und Abfragen der Sammelnachricht, zwei Läufe zugleich. Eingebunden von run.php in der Installation. */

declare(strict_types=1);

use CMS\Services\Access\MemberDigest;
use CMS\Services\OptionStore;

Zugriff::leeren();
foreach (['notifications', 'mail_queue', 'user_meta'] as $tabelle) {
    $db->execute("DELETE FROM cms_{$tabelle}");
}
$db->execute('DELETE FROM cms_users WHERE id > 1');
$db->execute("DELETE FROM cms_settings WHERE option_name LIKE 'member_contents_digest%'");
Zugriff::einfuegen('settings', ['option_name' => 'member_contents_digest', 'option_value' => '1', 'autoload' => 1]);
$regeln = [Zugriff::regel(['plan' => 42]), Zugriff::regel(['plan' => 43]), Zugriff::regel([['plan', '*']])];
foreach (range(1, 500) as $i) {
    Zugriff::inhalt(['title' => 'Lektion ' . $i, 'access_rule_id' => $regeln[$i % 3], 'access_after_days' => 1 + ($i * 7) % 365]);
}
$db->execute('CREATE TABLE ma_zahl (n INT PRIMARY KEY)');
$db->execute('INSERT INTO ma_zahl VALUES ' . implode(', ', array_map(static fn (int $n): string => "({$n})", range(0, 999))));
// Ein Viertel der Abos stammt von vor 4.6.2 und hat keinen gespeicherten Beginn.
$db->execute("INSERT INTO cms_users (id, username, email, password, display_name, role, status, created_at)
    SELECT 100000 + a.n * 1000 + b.n, CONCAT('last', a.n * 1000 + b.n), CONCAT('last', a.n * 1000 + b.n, '@example.test'), 'x', 'Last', 'member', 'active', '2024-01-01 10:00:00' FROM ma_zahl a JOIN ma_zahl b WHERE a.n < 50");
$db->execute("INSERT INTO cms_user_subscriptions (user_id, plan_id, status, start_date, access_since, created_at)
    SELECT id, 42 + id % 2, 'active', TIMESTAMP(CURDATE() - INTERVAL (id % 1000) DAY, '10:00:00'), IF(id % 4 = 0, NULL, TIMESTAMP(CURDATE() - INTERVAL (id % 1000) DAY, '10:00:00')), TIMESTAMP(CURDATE() - INTERVAL (id % 1000) DAY, '10:00:00') FROM cms_users WHERE id >= 100000");
$db->execute("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) SELECT id, 'email_verified_at', '2024-01-01 10:00:00' FROM cms_users WHERE id >= 100000");
$db->execute('DROP TABLE ma_zahl');
$db->getPdo()->query('ANALYZE TABLE cms_user_subscriptions, cms_users, cms_user_meta')->fetchAll();
Zugriff::merker();

// Zum Vergleich in der Datenbank gezählt: Wer hat heute einen Tag, an dem etwas frei wird?
$soll_zahl = (int) $db->get_var("SELECT COUNT(*) FROM cms_user_subscriptions us WHERE EXISTS (SELECT 1 FROM cms_posts p WHERE p.access_after_days = DATEDIFF(CURDATE(), us.start_date) AND p.access_rule_id IN ({$regeln[2]}, IF(us.plan_id = 42, {$regeln[0]}, {$regeln[1]})))");
$digest = new MemberDigest($db);
$gemeldet = 0;
$beginn = microtime(true);
$abfragen = Zugriff::abfragen(static function () use ($digest, &$gemeldet): void { $gemeldet = $digest->run(true); });
$dauer = microtime(true) - $beginn;
$soll([true, $soll_zahl], [$soll_zahl > 5000, $gemeldet], 'jede betroffene Person bekommt genau eine Nachricht');
$soll([$soll_zahl, $soll_zahl], [(int) $db->get_var('SELECT COUNT(DISTINCT user_id) FROM cms_notifications'), (int) $db->get_var('SELECT COUNT(*) FROM cms_mail_queue')], 'je ein Hinweis und eine E-Mail');
$soll(true, $dauer < 60 && $abfragen < 60 + 7 * (int) ceil($soll_zahl / 200), sprintf('%.1f s und %d lesende Abfragen für %d Nachrichten', $dauer, $abfragen, $soll_zahl));

// Ein Tag, an dem niemand betroffen ist
$db->execute("UPDATE cms_settings SET option_value = ? WHERE option_name = 'member_contents_digest_state'", [(string) json_encode(['done' => date('Y-m-d', strtotime('yesterday'))])]);
$db->execute('UPDATE cms_posts SET access_after_days = 3000 + id % 500');
Zugriff::merker();
$beginn = microtime(true);
$abfragen = Zugriff::abfragen(static function () use ($digest, &$gemeldet): void { $gemeldet = $digest->run(true); });
$soll([0, true], [$gemeldet, microtime(true) - $beginn < 3 && $abfragen < 40], sprintf('ohne Betroffene %.2f s und %d Abfragen', microtime(true) - $beginn, $abfragen));

// Sechs Abläufe zugleich
foreach (['notifications', 'mail_queue'] as $tabelle) {
    $db->execute("DELETE FROM cms_{$tabelle}");
}
$db->execute("DELETE FROM cms_user_meta WHERE meta_key = 'contents_digest'");
$db->execute("DELETE FROM cms_settings WHERE option_name = 'member_contents_digest_state'");
$db->execute('UPDATE cms_posts SET access_after_days = 1 + id % 120');
Zugriff::merker();
$skript = ABSPATH . 'private/ma-lauf.php';
file_put_contents($skript, "<?php\nrequire_once __DIR__ . '/live-prepend.php';\nrequire dirname(__DIR__) . '/config.php';\nspl_autoload_register(static function (string \$c): void { \$f = dirname(__DIR__) . '/core/' . str_replace('\\\\', '/', substr(\$c, 4)) . '.php'; if (str_starts_with(\$c, 'CMS\\\\') && is_file(\$f)) { require_once \$f; } });\nrequire_once ABSPATH . 'includes/functions.php';\necho (new CMS\\Services\\Access\\MemberDigest(CMS\\Database::instance()))->run((\$argv[1] ?? '') === 'tag');\n");
$prozesse = $rohre = [];
foreach (['tag', 'tag', 'tag', 'stunde', 'stunde', 'tag'] as $i => $art) {
    $prozesse[$i] = proc_open([PHP_BINARY, $skript, $art], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $rohre[$i]);
}
$summe = 0;
$ausgaben = [];
foreach ($prozesse as $i => $prozess) {
    $ausgaben[$i] = stream_get_contents($rohre[$i][1]);
    $summe += (int) $ausgaben[$i];
    proc_close($prozess);
}
// Was ein unterlegener Lauf liegen ließ, holt der stündliche nach.
OptionStore::getInstance()->flush();
$summe += $digest->run(false);
unlink($skript);
$zeile = $db->get_row('SELECT COUNT(*) AS alle, COUNT(DISTINCT user_id) AS personen FROM cms_notifications');
$betroffen = (int) $db->get_var("SELECT COUNT(*) FROM cms_user_subscriptions us WHERE EXISTS (SELECT 1 FROM cms_posts p WHERE p.access_after_days = DATEDIFF(CURDATE(), us.start_date) AND p.access_rule_id IN ({$regeln[2]}, IF(us.plan_id = 42, {$regeln[0]}, {$regeln[1]})))");
$soll([$betroffen, $betroffen, $betroffen, $betroffen], [$summe, (int) $zeile->alle, (int) $zeile->personen, (int) $db->get_var('SELECT COUNT(DISTINCT recipient) FROM cms_mail_queue')], 'sechs Läufe zugleich: jede Person genau einmal (' . implode(' + ', array_map(static fn (string $a): string => mb_substr($a, 0, 80), $ausgaben)) . ')');

Zugriff::antworte($results);
