<?php
/**
 * Zeitangabe an Inhalten mit Zugriffsregel (Release 4.6.2, V50-21; K462-10 bis K462-21; T462-10, 12, 13, 20, 22, 23, 24, 26).
 *
 * Ohne Datenbank: lesen, rechnen und vergleichen der Angabe. Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER: `vergleich.php` Urteil und Bedingung in
 * der Datenbank für jeden Tag, `dienst.php` Urteil, Schwärzen, Hinweis, Zahl der Abfragen und Datenbank vor dem Update, `wege.php` alle
 * Ausgabewege und „Deine Inhalte“ über HTTP, `pflege.php` Karte, Sammelaktion, Rechte, Arbeitsfassung, Revision, Export und Import,
 * `browser.php` zwei Breiten mit axe.
 *
 * Aufruf: php TESTS/content-access-schedule/run.php [-v]      einzelne Teile: CONTENT_ACCESS_SCHEDULE_TEILE=vergleich,wege
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-access-admin/helfer.php';

T::$verbose = in_array('-v', $argv ?? [], true);
define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Access\AccessSchedule;
use CMS\Services\Access\MembershipTerm;

$beginn = static fn (?string $since, int $id = 1, ?string $pause = null): MembershipTerm => new MembershipTerm(MembershipTerm::PLAN, $id, $since, null, $pause !== null ? MembershipTerm::PAUSED : MembershipTerm::ACTIVE, pausedAt: $pause);

T::run('Angabe lesen', static function (): void {
    $lesen = static fn (mixed $ab, mixed $fuer): ?array => ($angabe = AccessSchedule::parse($ab, $fuer)) === null ? null : [$angabe->after, $angabe->for];
    T::same([[0, null], [0, null], [7, 30], [0, 1], [3650, 3650]], [$lesen('', ''), $lesen(null, null), $lesen(' 7 ', '30'), $lesen('0', '1'), $lesen('3650', '3650')], 'gültig');
    T::same(array_fill(0, 10, null), [$lesen('-1', ''), $lesen('3651', ''), $lesen('', '0'), $lesen('7.5', ''), $lesen('7 Tage', ''), $lesen(['7'], ''), $lesen('', '99999'), $lesen('1e3', ''), $lesen("7\n8", ''), $lesen('', '٣')], 'ungültig');
    T::same([['access_after_days' => null, 'access_for_days' => null], ['access_after_days' => 7, 'access_for_days' => 30]], [(new AccessSchedule())->columns(), (new AccessSchedule(7, 30))->columns()], 'Spalten');
    T::same([false, false, true, true], [AccessSchedule::ofRow([])->isSet(), AccessSchedule::ofRow(['access_after_days' => '0', 'access_for_days' => null])->isSet(), AccessSchedule::ofRow(['access_after_days' => '1'])->isSet(), AccessSchedule::ofRow(['access_for_days' => '0'])->isSet()], 'keine Angabe');
});

T::run('T462-10, T462-12 Tage und letzte Sekunde', static function () use ($beginn): void {
    $ab7 = new AccessSchedule(7);
    $fuer30 = new AccessSchedule(0, 30);
    T::same([false, true, true, false, false], [$ab7->isOpen(6), $ab7->isOpen(7), $ab7->isOpen(3000), $ab7->isOpen(null), $ab7->isOpen(-1)], 'ab Tag 7');
    T::same([true, true, false, false], [$fuer30->isOpen(0), $fuer30->isOpen(29), $fuer30->isOpen(30), $fuer30->isOpen(-1)], 'für 30 Tage');
    T::same([false, false], [(new AccessSchedule(0, 0))->isOpen(0), (new AccessSchedule(5, 0))->isOpen(5)], 'eine 0 in der Spalte öffnet nie');
    $abo = [$beginn('2027-03-01 23:59:59')];
    T::same([false, true], [$ab7->state($abo, '2027-03-07 23:59:59')['open'], $ab7->state($abo, '2027-03-08 00:00:00')['open']], 'sieben Kalendertage nach einem Abschluss kurz vor Mitternacht');
    T::same(['open' => false, 'opens' => '2027-03-08', 'closes' => ''], $ab7->state($abo, '2027-03-05 10:00:00'), 'nennt den Tag der Freigabe');
    T::same([['open' => true, 'opens' => '', 'closes' => '2027-03-31'], ['open' => false, 'opens' => '', 'closes' => '2027-03-31']], [$fuer30->state($abo, '2027-03-30 23:59:59'), $fuer30->state($abo, '2027-03-31 00:00:00')], 'letzter Tag offen, danach zu');
    T::same(['open' => false, 'opens' => '', 'closes' => ''], $ab7->state([$beginn(null)], '2027-03-31 00:00:00'), 'unbekannter Beginn: gesperrt ohne Datum');
    T::same(['open' => false, 'opens' => '2027-03-08', 'closes' => ''], $ab7->state([$beginn('2027-03-01 10:00:00', 1, '2027-03-04 10:00:00')], '2027-05-01 10:00:00'), 'in der Pause steht der Tag');
});

T::run('T462-20 mehrere Mitgliedschaften', static function () use ($beginn): void {
    $drei = [$beginn('2027-03-10 10:00:00', 1), $beginn('2027-03-04 10:00:00', 2), $beginn(null, 3)];
    T::same(['open' => false, 'opens' => '2027-03-11', 'closes' => ''], (new AccessSchedule(7))->state($drei, '2027-03-10 12:00:00'), 'die früheste Freigabe');
    T::same(true, (new AccessSchedule(7))->state($drei, '2027-03-11 00:00:00')['open'], 'eine offene genügt');
    $zwei = [$beginn('2027-03-01 10:00:00', 1), $beginn('2027-03-08 10:00:00', 2)];
    T::same(['open' => true, 'opens' => '', 'closes' => '2027-03-18'], (new AccessSchedule(0, 10))->state($zwei, '2027-03-05 10:00:00'), 'lückenlos anschließende Zeit zählt zum Ende');
    T::same(['open' => false, 'opens' => '2027-04-08', 'closes' => ''], (new AccessSchedule(7, 3))->state([$beginn('2027-03-01 10:00:00', 1), $beginn('2027-04-01 10:00:00', 2)], '2027-03-20 10:00:00'), 'abgelaufen, geht aber noch einmal auf');
});

T::run('D46-50 welche Angabe öffnet mehr', static function (): void {
    $angaben = [];
    foreach ([0, 1, 7, 8, 30] as $ab) {
        foreach ([null, 1, 7, 23, 30] as $fuer) {
            $angaben[] = new AccessSchedule($ab, $fuer);
        }
    }
    $falsch = [];
    foreach ($angaben as $von) {
        foreach ($angaben as $nach) {
            $mehr = false;
            for ($tag = 0; $tag <= 90 && !$mehr; $tag++) {
                $mehr = $nach->isOpen($tag) && !$von->isOpen($tag);
            }
            // Ohne Zeitangabe liest auch, wessen Beginn unbekannt ist.
            $mehr = $mehr || ($von->isSet() && !$nach->isSet());
            if ($mehr !== $nach->isLooserThan($von)) {
                $falsch[] = [[$von->after, $von->for], [$nach->after, $nach->for], $mehr];
            }
        }
    }
    T::same([], $falsch, 'stimmt mit dem Vergleich Tag für Tag überein');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$r = new Redaktion('contentaccessschedule');
$p = new Regelpflege($r);
$site = $r->site;
$r->php("CMS\\Services\\Content\\Types\\ContentTypeRepository::getInstance()->save(0, ['key' => 'rezept', 'label' => 'Rezepte', 'singular' => 'Rezept', 'route_prefix' => 'rezepte', 'content' => '1', 'excerpt' => '1', 'image' => '1', 'archive' => '1', 'search' => '1', 'sitemap' => '1', 'is_active' => '1']);");
$r->pdo->exec('DELETE FROM cms_subscription_plans');
$pakete = [$r->einfuegen('subscription_plans', ['name' => 'Basis', 'slug' => 'basis-test', 'price_monthly' => 5]), $r->einfuegen('subscription_plans', ['name' => 'Premium', 'slug' => 'premium-test', 'price_monthly' => 9])];
$gruppen = [$r->einfuegen('user_groups', ['name' => 'Kunden', 'slug' => 'kunden']), $r->einfuegen('user_groups', ['name' => 'Partner', 'slug' => 'partner'])];
foreach (['mona' => 'member', 'nico' => 'member', 'edda' => 'editor'] as $name => $rolle) {
    $r->konto($name, $rolle);
}
/** Datei oder Code in der Installation ausführen, `$argumente` steht bereit; die Antwort kommt als JSON zurück. */
$lauf = static function (string $code, array $argumente = []) use ($r): mixed {
    $ausgabe = $r->php('$argumente = json_decode(' . var_export(json_encode($argumente), true) . ", true);\n" . (str_ends_with($code, '.php') ? 'require ' . var_export(__DIR__ . '/' . $code, true) . ';' : 'require_once ' . var_export(dirname(__DIR__) . '/content-access/helfer.php', true) . ";\n" . $code));
    $daten = json_decode(explode('@@', $ausgabe)[1] ?? '', true);
    T::check($daten !== null, 'Aufruf in der Installation', mb_substr($ausgabe, 0, 1800));

    return $daten;
};
$teile = array_filter(explode(',', (string) getenv('CONTENT_ACCESS_SCHEDULE_TEILE')));
$konten = [$r->id['mona'], $r->id['nico'], $r->id['edda']];

if ($teile === [] || in_array('vergleich', $teile, true)) {
    T::run('T462-23 Urteil und Datenbank sagen für jeden Tag dasselbe', static function () use ($lauf, $konten, $pakete, $gruppen): void {
        $daten = $lauf('vergleich.php', [$konten, $pakete, $gruppen]);
        T::same([], $daten['abweichung'] ?? null, 'keine Abweichung');
        T::check(($daten['paare'] ?? 0) > 9000 && ($daten['offen'] ?? 0) > 2000 && ($daten['gesperrt'] ?? 0) > 2000, 'genug Fälle auf beiden Seiten', json_encode(array_diff_key((array) $daten, ['abweichung' => 1])));
        T::same([], array_values(array_diff(['condition', 'scheduled', 'expired', 'unmet', 'no_rule', 'author'], $daten['gruende'] ?? [])), 'jeder Grund kommt vor', json_encode($daten['gruende'] ?? []));
    });
}
foreach (['dienst', 'wege', 'pflege', 'browser'] as $teil) {
    if (($teile === [] || in_array($teil, $teile, true)) && is_file(__DIR__ . "/{$teil}.php")) {
        require __DIR__ . "/{$teil}.php";
    }
}
T::same('', $r->fehler(), 'keine Fehler im Protokoll der Website');
T::finish();
