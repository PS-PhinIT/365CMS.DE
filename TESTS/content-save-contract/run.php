<?php
/**
 * content-save-contract: hält fest, was das Speichern von Beiträgen und Seiten bewirkt (4.5.0, Vorarbeit für Arbeitsfassungen).
 *
 * Über 250 Aufrufe (Speichern, automatisches Speichern, Versionen, Mitgliederbereich, Vorschau, Kalender) laufen in einer frischen
 * Installation. Verglichen werden Antwort, geänderte Zeilen aller Tabellen, verschobene Dateien, ausgelöste Hooks und ihre Daten mit
 * `erwartet.json`; dazu die Werte, die das Formular nach abgelehntem Speichern und nach dem Sprachwechsel zeigt. Der Stand stammt aus
 * dem Code vor der Aufteilung in Prüfen, Vorbereiten, Schreiben und Bekanntgeben.
 *
 * Bei gewollten Änderungen: `php TESTS/content-save-contract/run.php --write` und den Unterschied in `erwartet.json` prüfen.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once __DIR__ . '/formulare.php';

T::$verbose = in_array('-v', $argv ?? [], true);
const ERWARTET = __DIR__ . '/erwartet.json';

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('speichervertrag');
$pdo = $site->pdo();
// Verglichen wird mit 4.4.6, also der Stand nach einem Update: ohne die Freigabepflicht der Neuinstallationen (4.5.0).
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
// Fester Schlüssel: Von ihm hängen die Fingerabdrücke der Inhalte in `erwartet.json` ab.
$config = $site->dir . '/config/app.php';
file_put_contents($config, (string) preg_replace("/(define\\('NONCE_KEY',\\s*)'(?:[^'\\\\]|\\\\.)*'/", "$1'fester-schluessel-speichervertrag'", (string) file_get_contents($config), 1, $ersetzt));
T::same(1, $ersetzt, 'Konfiguration hat einen Schlüssel');

// Eigenes Theme-Verzeichnis: das mitgelieferte Theme kennt keine Vorlagen mit Zusatzfeldern.
$original = (string) realpath($site->dir . '/themes');
unlink($site->dir . '/themes');
mkdir($site->dir . '/themes/cms-default', 0755, true);
foreach (array_diff(scandir($original . '/cms-default') ?: [], ['.', '..', 'theme.json']) as $eintrag) {
    symlink($original . '/cms-default/' . $eintrag, $site->dir . '/themes/cms-default/' . $eintrag);
}
$felder = ['untertitel' => ['label' => 'Untertitel', 'type' => 'text'], 'punkte' => ['label' => 'Punkte', 'type' => 'array'], 'quelle' => ['label' => 'Quelle', 'type' => 'url'],
    'tag' => ['label' => 'Tag', 'type' => 'date'], 'art' => ['label' => 'Art', 'type' => 'select', 'options' => ['eins', 'zwei']]];
$vorlagen = static fn (string $datei): array => [['id' => 'default', 'label' => 'Standard', 'file' => $datei], ['id' => 'test', 'label' => 'Test', 'file' => $datei, 'meta_fields' => $felder], ['id' => 'pflicht', 'label' => 'Pflicht', 'file' => $datei]];
$manifest = (array) json_decode((string) file_get_contents($original . '/cms-default/theme.json'), true);
file_put_contents($site->dir . '/themes/cms-default/theme.json', json_encode(['post_templates' => $vorlagen('blog-single.php'), 'page_templates' => $vorlagen('page.php')] + $manifest, JSON_UNESCAPED_UNICODE));

// Feste Nummern, unabhängig davon, was die Installation mitbringt.
foreach ($pdo->query("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND EXTRA LIKE '%auto_increment%'")->fetchAll(PDO::FETCH_COLUMN) as $tabelle) {
    $pdo->exec("ALTER TABLE `{$tabelle}` AUTO_INCREMENT = 1000");
}
$site->createUser('redakteur', 'Redakteur-Live-2026!x', 'editor');
$site->createUser('autor', 'Autor-Live-2026!x', 'author');
foreach ([['editor', 'manage_pages', true], ['editor', 'edit_all_posts', true], ['editor', 'posts.publish', false], ['editor', 'pages.publish', false], ['author', 'edit_own_posts', true], ['author', 'edit_all_posts', false], ['author', 'posts.publish', false]] as [$rolle, $recht, $erteilt]) {
    $site->grant($rolle, $recht, $erteilt);
}
$pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('content_additional_locales', '[\"fr\"]', 1)");
$pdo->exec("INSERT INTO cms_content_types (slug, label, settings_json, route_prefix) VALUES ('projekte', 'Projekte', '{\"has_archive\":true}', 'projekte')");
$pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json, settings_json) VALUES (1000, 'Angaben', 'angaben', '[\"post\",\"page\"]', NULL),
    (1001, 'Pflicht', 'pflicht', '[\"post\",\"page\"]', '{\"locations\":{\"templates\":[\"pflicht\"]}}')");
$pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type, rules_json) VALUES (1000, 'Preis', 'preis', 'number', NULL), (1000, 'Hinweis', 'hinweis', 'text', NULL), (1001, 'Pflicht', 'pflicht', 'text', '{\"required\":true}')");
$pdo->exec("INSERT INTO cms_post_tags (name, slug) VALUES ('Neu eins', 'neu-eins')");

$ausgabe = $site->runPhp('require ' . var_export(__DIR__ . '/faelle.php', true) . ';');
$teile = explode('@@', $ausgabe);
$ist = json_decode($teile[1] ?? '', true);
if (!T::check(is_array($ist), 'Alle Fälle laufen durch', mb_substr($ausgabe, 0, 3000))) {
    T::finish();
}
T::check(trim($teile[0]) === '', 'Keine PHP-Meldung während der Fälle', mb_substr($teile[0], 0, 2000));

$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$ist['formulare'] = vertrag_formulare($site, $jar);

if (in_array('--write', $argv ?? [], true)) {
    // Ein Fall je Zeile: klein genug für das Repository und im Unterschied noch lesbar.
    $bereiche = [];
    foreach ($ist as $bereich => $eintraege) {
        $zeilen = array_map(static fn (string|int $name, mixed $wert): string => json_encode((string) $name, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ':' . json_encode($wert, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), array_keys($eintraege), $eintraege);
        $bereiche[] = json_encode($bereich) . ":{\n" . implode(",\n", $zeilen) . "\n}";
    }
    file_put_contents(ERWARTET, "{\n" . implode(",\n", $bereiche) . "\n}\n");
    echo 'geschrieben: ' . count($ist['faelle']) . ' Fälle, ' . count($ist['formulare']) . ' Formulare' . PHP_EOL;
    exit(0);
}

$soll = json_decode((string) file_get_contents(ERWARTET), true, 512, JSON_THROW_ON_ERROR);

/** Später hinzugekommene Tabellen und Spalten gehören nicht zum Vertrag; verschwundene schon. */
$zeilen = static function (array $zeilen) use ($soll): array {
    $gefiltert = [];
    foreach (array_intersect_key($zeilen, $soll['spalten']) as $tabelle => $eintraege) {
        foreach ($eintraege as $schluessel => $eintrag) {
            $eintrag = is_array($eintrag) ? array_intersect_key($eintrag, array_flip($soll['spalten'][$tabelle])) : $eintrag;
            if ($eintrag !== []) {
                $gefiltert[$tabelle][$schluessel] = $eintrag;
            }
        }
    }

    return $gefiltert;
};
/** @return list<string> */
$abweichungen = static function (mixed $soll, mixed $ist, string $pfad = '') use (&$abweichungen): array {
    if ($soll === $ist) {
        return [];
    }
    if (!is_array($soll) || !is_array($ist)) {
        return [$pfad . ': erwartet ' . T::export($soll) . ' | ist ' . T::export($ist)];
    }
    $liste = array_keys($soll) !== array_keys($ist) && array_diff_key($soll, $ist) === [] && array_diff_key($ist, $soll) === [] ? [$pfad . ': andere Reihenfolge'] : [];
    foreach ($soll + $ist as $schluessel => $egal) {
        array_push($liste, ...$abweichungen($soll[$schluessel] ?? '(fehlt)', $ist[$schluessel] ?? '(fehlt)', $pfad . '/' . $schluessel));
    }

    return $liste;
};

foreach (['faelle' => 'Speichern', 'formulare' => 'Formulare'] as $teil => $titel) {
    T::run($titel, static function () use ($soll, $ist, $teil, $zeilen, $abweichungen): void {
        T::same(array_keys($soll[$teil]), array_keys($ist[$teil]), 'Dieselben Fälle in derselben Reihenfolge');
        foreach ($soll[$teil] as $name => $erwartet) {
            $bekommen = $ist[$teil][$name] ?? [];
            if (isset($bekommen['zeilen'])) {
                $bekommen['zeilen'] = $zeilen($bekommen['zeilen']);
            }
            $unterschiede = $abweichungen($erwartet, $bekommen);
            T::check($unterschiede === [], $name, implode("\n        ", array_slice($unterschiede, 0, 12)));
        }
    });
}

require __DIR__ . '/phasen.php';

T::finish();
