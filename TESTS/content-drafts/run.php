<?php
/**
 * content-drafts: Arbeitsfassungen veröffentlichter Beiträge auf der Ebene der Dienste (4.5.0) in einer frischen Installation.
 *
 * `dienst.php` prüft Speichern, Abgleich, Veröffentlichen, Rechte, Größe, Zeitzone und Medien in einem Prozess; dazu kommen hier echte
 * Gleichzeitigkeit und Abbrüche mit eigenen Prozessen, die Ausgabe der Website und eine Datenbank ohne die Tabelle. `ablaeufe.php` spielt
 * zufällige Abläufe mit mehreren Fenstern durch; CMS_TEST_SEED und CMS_TEST_RUNS wählen andere und mehr davon.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('arbeitsfassung');
$pdo = $site->pdo();
$wert = static function (string $sql, array $werte = []) use ($pdo): mixed {
    $abfrage = $pdo->prepare($sql);
    $abfrage->execute($werte);

    return $abfrage->fetchColumn();
};

T::run('Einstellung der Freigabepflicht', static function () use ($wert): void {
    T::same('1', (string) $wert("SELECT option_value FROM cms_settings WHERE option_name = 'setting_content_draft_required'"), 'Neuinstallation: an');
});
// Ab hier wie nach einem Update.
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
$site->createUser('redakteur', 'Redakteur-Live-2026!x', 'editor');
$site->createUser('autor', 'Autor-Live-2026!x', 'author');
foreach ([['editor', 'edit_all_posts', true], ['editor', 'posts.publish', true], ['editor', 'manage_pages', true], ['author', 'edit_own_posts', true], ['author', 'edit_all_posts', false], ['author', 'posts.publish', false]] as [$rolle, $recht, $erteilt]) {
    $site->grant($rolle, $recht, $erteilt);
}
$pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json) VALUES (1000, 'Angaben', 'angaben', '[\"post\",\"page\"]')");
$pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1000, 'Preis', 'preis', 'number'), (1000, 'Hinweis', 'hinweis', 'text')");

$ausgabe = $site->runPhp('require ' . var_export(__DIR__ . '/dienst.php', true) . ';');
$teile = explode('@@', $ausgabe);
$pruefungen = json_decode($teile[1] ?? '', true);
if (!T::check(is_array($pruefungen), 'Alle Teile laufen durch', mb_substr($ausgabe, 0, 3000))) {
    T::finish();
}
$abschnitte = [];
foreach ($pruefungen as [$abschnitt, $ok, $text, $detail]) {
    $abschnitte[$abschnitt][] = [$ok, $text, $detail];
}
foreach ($abschnitte as $abschnitt => $eintraege) {
    T::run($abschnitt, static function () use ($eintraege): void {
        foreach ($eintraege as [$ok, $text, $detail]) {
            T::check($ok, $text, $detail);
        }
    });
}
T::check(trim($teile[0]) === '', 'Keine PHP-Meldung', mb_substr($teile[0], 0, 2000));

foreach (['post' => 'Beiträge', 'page' => 'Seiten'] as $art => $name) {
    T::run('Zufällige Abläufe mit mehreren Fenstern: ' . $name, static function () use ($site, $art): void {
        $start = (int) (getenv('CMS_TEST_SEED') ?: 1);
        $anzahl = (int) (getenv('CMS_TEST_RUNS') ?: 100);
        $ausgabe = $site->runPhp("\$art = '{$art}'; \$start = {$start}; \$anzahl = {$anzahl}; \$sekunden = " . max(20, $anzahl / 5) . '; require ' . var_export(__DIR__ . '/ablaeufe.php', true) . ';');
        $teile = explode('@@', $ausgabe);
        $ergebnis = json_decode($teile[1] ?? '', true);
        if (!T::check(is_array($ergebnis) && trim($teile[0]) === '', 'Abläufe laufen durch, keine PHP-Meldung', mb_substr($ausgabe, 0, 3000))) {
            return;
        }
        T::info($ergebnis['laeufe'] . ' Abläufe in ' . $ergebnis['sekunden'] . ' s: ' . json_encode($ergebnis['zaehler'], JSON_UNESCAPED_UNICODE));
        T::same([], $ergebnis['funde'], 'nichts ungefragt ersetzt, verworfen oder veröffentlicht, keine Schleife');
        T::check($ergebnis['funde'] !== [] || $ergebnis['laeufe'] >= min(30, $anzahl) && count($ergebnis['zaehler']) >= 10, 'genug Abläufe und Ausgänge', json_encode($ergebnis['zaehler']));
    });
}

// ── Eigene Prozesse ─────────────────────────────────────────────────────────────────────────────────────────────

/** Startet den Code in $anzahl Prozessen zugleich; alle warten auf dieselbe Startzeit. @return list<string> */
$zugleich = static function (string $code, int $anzahl) use ($site): array {
    $start = microtime(true) + 2.0;
    $prozesse = [];
    foreach (range(1, $anzahl) as $nummer) {
        $datei = $site->dir . "/private/prozess-{$nummer}.php";
        file_put_contents($datei, "<?php\nrequire_once __DIR__ . '/live-prepend.php';\nrequire dirname(__DIR__) . '/config.php';\n"
            . "spl_autoload_register(static function (string \$class): void {\n    \$file = dirname(__DIR__) . '/core/' . str_replace('\\\\', '/', substr(\$class, 4)) . '.php';\n"
            . "    if (str_starts_with(\$class, 'CMS\\\\') && is_file(\$file)) {\n        require_once \$file;\n    }\n});\n"
            . 'require ' . var_export(__DIR__ . '/helfer.php', true) . ";\n\$nummer = {$nummer};\n\$dienst = \\CMS\\Services\\Content\\Drafts\\ContentDraftService::getInstance();\n\$dienst->provider('post')->fields();\n"
            . '$warten = static fn () => usleep((int) max(0, (' . $start . " - microtime(true)) * 1000000));\n" . $code);
        $prozesse[] = [proc_open([PHP_BINARY, $datei], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $rohre), $rohre[1]];
    }

    return array_map(static function (array $prozess): string {
        $text = (string) stream_get_contents($prozess[1]);
        fclose($prozess[1]);
        proc_close($prozess[0]);

        return trim($text);
    }, $prozesse);
};
$neu = static function (array $anders = []) use ($site): int {
    return (int) $site->runPhp('require ' . var_export(__DIR__ . '/helfer.php', true) . ';echo Fassung::beitrag(' . var_export($anders, true) . ')->id;');
};

T::run('Gleichzeitig: verschiedene Felder', static function () use ($zugleich, $neu, $wert): void {
    $id = $neu(['title' => 'Gleichzeitig', 'slug' => 'gleichzeitig']);
    $antworten = $zugleich('$key = new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . ');
        $nutzer = Fassung::als("admin");
        $version = Fassung::version($key);
        $feld = ["title", "excerpt", "meta_title", "og_title", "keywords"][$nummer - 1];
        $warten();
        echo json_encode($dienst->save($key, [$feld => "Prozess " . $nummer], $nutzer, "de", $version)["success"]);', 5);
    T::same(['true', 'true', 'true', 'true', 'true'], $antworten, 'Fünf Prozesse speichern, keiner scheitert');
    $felder = (array) json_decode((string) $wert('SELECT fields_json FROM cms_content_drafts WHERE entity_id = ?', [$id]), true);
    T::same(['Prozess 1', 'Prozess 2', 'Prozess 3', 'Prozess 4', 'Prozess 5'], [$felder['title'] ?? '', $felder['excerpt'] ?? '', $felder['meta_title'] ?? '', $felder['og_title'] ?? '', $felder['keywords'] ?? ''], 'Alle fünf Änderungen stehen in einer Fassung');
});

T::run('Gleichzeitig: dasselbe Feld', static function () use ($zugleich, $neu, $wert): void {
    $id = $neu(['title' => 'Wettlauf', 'slug' => 'wettlauf']);
    $antworten = $zugleich('$key = new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . ');
        $nutzer = Fassung::als("admin");
        $version = Fassung::version($key);
        $warten();
        echo $dienst->save($key, ["title" => "Prozess " . $nummer], $nutzer, "de", $version)["code"] ?? "gespeichert " . $nummer;', 4);
    sort($antworten);
    T::same(['draft_conflict', 'draft_conflict', 'draft_conflict'], array_slice($antworten, 0, 3), 'Einer gewinnt, die anderen bekommen eine Rückfrage');
    T::check(($antworten[3] ?? '') === 'gespeichert ' . substr((string) (json_decode((string) $wert('SELECT fields_json FROM cms_content_drafts WHERE entity_id = ?', [$id]), true)['title'] ?? ''), -1), 'Gespeichert ist der Text des Gewinners', implode(' | ', $antworten));
});

T::run('Gleichzeitig: veröffentlichen', static function () use ($zugleich, $neu, $wert, $site): void {
    $id = $neu(['title' => 'Doppelt', 'slug' => 'doppelt']);
    $version = trim($site->runPhp('require ' . var_export(__DIR__ . '/helfer.php', true) . ';echo \CMS\Services\Content\Drafts\ContentDraftService::getInstance()->save(new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . '), ["title" => "Doppelt neu", "slug" => "doppelt-neu"], Fassung::als("admin"))["version"];'));
    $antworten = $zugleich('$key = new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . ');
        $nutzer = Fassung::als("admin");
        \CMS\Hooks::addAction("cms_after_post_save", static function () { echo "[Hook]"; });
        $warten();
        $antwort = $nummer === 4 ? $dienst->find($key) : $dienst->publish($key, $nutzer, ' . var_export($version, true) . ');
        echo $nummer === 4 ? "gelesen" : ($antwort["success"] ? "veröffentlicht" : $antwort["code"]);', 4);
    sort($antworten);
    T::same(['[Hook]veröffentlicht', 'draft_missing', 'draft_missing', 'gelesen'], $antworten, 'Drei Anfragen, eine Veröffentlichung, jeder Hook einmal');
    T::same(['Doppelt neu', 0, 1], [$wert('SELECT title FROM cms_posts WHERE id = ?', [$id]), (int) $wert('SELECT COUNT(*) FROM cms_content_drafts WHERE entity_id = ?', [$id]), (int) $wert("SELECT COUNT(*) FROM cms_content_workflow_events WHERE content_id = ? AND action = 'draft_published'", [$id])], 'Zeile neu, Fassung weg, ein Eintrag im Verlauf');
});

T::run('Gleichzeitig: Veröffentlichen und direktes Speichern', static function () use ($zugleich, $neu, $wert, $site): void {
    $id = $neu(['title' => 'Mischung', 'slug' => 'mischung']);
    $version = trim($site->runPhp('require ' . var_export(__DIR__ . '/helfer.php', true) . ';echo \CMS\Services\Content\Drafts\ContentDraftService::getInstance()->save(new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . '), ["title" => "Aus der Fassung"], Fassung::als("admin"))["version"];'));
    // Zwei Prozesse schreiben an der Speichersperre vorbei, wie eine Sammelaktion.
    $antworten = $zugleich('$key = new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . ');
        $nutzer = Fassung::als("admin");
        $warten();
        if ($nummer === 1) {
            $antwort = $dienst->publish($key, $nutzer, ' . var_export($version, true) . ');
            echo $antwort["success"] ? "ok" : $antwort["error"];
        } else {
            for ($i = 0; $i < 15; $i++) {
                Fassung::db()->execute($nummer === 2 ? "UPDATE cms_posts SET views = views + 1 WHERE id = ?" : "UPDATE cms_posts SET meta_title = \"Sammelaktion\" WHERE id = ?", [$key->id]);
                usleep(3000);
            }
            echo "ok";
        }', 3);
    T::same(['ok', 'ok', 'ok'], $antworten, 'Alle Vorgänge gelingen');
    T::same(['Aus der Fassung', 'Sammelaktion', '15'], [(string) $wert('SELECT title FROM cms_posts WHERE id = ?', [$id]), (string) $wert('SELECT meta_title FROM cms_posts WHERE id = ?', [$id]), (string) $wert('SELECT views FROM cms_posts WHERE id = ?', [$id])], 'Keine Änderung geht verloren');
});

T::run('T450-21 Abbruch zwischen Schreiben und Löschen', static function () use ($neu, $wert, $site, $pdo): void {
    $helfer = 'require ' . var_export(__DIR__ . '/helfer.php', true) . ';$dienst = \CMS\Services\Content\Drafts\ContentDraftService::getInstance();$nutzer = Fassung::als("admin");';
    $abbrechen = static function (int $id) use ($site, $helfer): string {
        return trim($site->runPhp($helfer . '$key = new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . ');
            $version = $dienst->save($key, ["title" => "Abbruch neu", "slug" => "abbruch-neu-' . $id . '", "expires_date" => "2098-01-01", "expires_time" => "10:00", "review_due_date" => "2097-01-01", "sponsored_present" => "1", "sponsored_enabled" => "1", "sponsor_name" => "Firma"], $nutzer)["version"];
            \CMS\Hooks::addAction("cms_after_post_save", static function (): void { posix_kill(getmypid(), SIGKILL); }, 1);
            $dienst->publish($key, $nutzer, $version);
            echo "nicht abgebrochen";'));
    };
    if (!function_exists('posix_kill')) {
        T::info('Abbruch übersprungen: posix fehlt');

        return;
    }
    foreach (['Laden' => '$dienst->find($key);', 'nächstes Speichern' => '$dienst->save($key, ["excerpt" => "Danach"], $nutzer);', 'täglicher Lauf' => '\CMS\Hooks::doAction("cms_cron_daily");'] as $weg => $code) {
        $id = $neu(['slug' => 'abbruch-' . strlen($weg), 'custom_fields_json' => '{"v":1,"fields":{"hinweis":"Text"}}']);
        $alt = (string) $wert('SELECT slug FROM cms_posts WHERE id = ?', [$id]);
        T::check(!str_contains($abbrechen($id), 'nicht abgebrochen'), $weg . ': Prozess bricht ab');
        T::same(['Abbruch neu', 'publishing', '2098-01-01 10:00:00'], [$wert('SELECT title FROM cms_posts WHERE id = ?', [$id]), $wert('SELECT status FROM cms_content_drafts WHERE entity_id = ?', [$id]), $wert('SELECT expires_at FROM cms_posts WHERE id = ?', [$id])], $weg . ': Zeile samt Ablauf geschrieben, Folgeaktionen fehlen');
        // Das Feld verlangt inzwischen eine Zahl; der veröffentlichte Wert passt nicht mehr.
        $pdo->exec("UPDATE cms_custom_fields SET type = 'number' WHERE field_key = 'hinweis'");
        $ausgabe = trim($site->runPhp($helfer . '$key = new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . ');' . ($weg === 'nächstes Speichern' ? '\CMS\Database::instance()->execute("UPDATE cms_custom_fields SET type = \'text\' WHERE field_key = \'hinweis\'");' : '') . $code . 'echo json_encode($dienst->states("post", [' . $id . ']));'));
        T::same($weg === 'nächstes Speichern' ? 1 : 0, (int) $wert('SELECT COUNT(*) FROM cms_content_drafts WHERE entity_id = ?', [$id]), $weg . ': Rest aufgeräumt' . (str_starts_with($ausgabe, '[') || str_starts_with($ausgabe, '{') ? '' : ' (' . $ausgabe . ')'));
        T::same(['2098-01-01 10:00:00', '2097-01-01 00:00:00'], [$wert('SELECT expires_at FROM cms_posts WHERE id = ?', [$id]), $wert('SELECT review_due_at FROM cms_posts WHERE id = ?', [$id])], $weg . ': Ablauf und Prüftermin stehen');
        T::check((int) $wert('SELECT COUNT(*) FROM cms_redirect_rules WHERE source_path LIKE ?', ['%' . $alt]) > 0, $weg . ': Weiterleitung nachgeholt');
        T::same([1, 1, 1], [(int) $wert("SELECT COUNT(*) FROM cms_content_workflow_events WHERE content_id = ? AND action = 'draft_published'", [$id]), (int) $wert("SELECT COUNT(*) FROM cms_audit_log WHERE entity_id = ? AND action = 'content.draft_published'", [$id]), (int) $wert("SELECT COUNT(*) FROM cms_audit_log WHERE entity_id = ? AND action = 'post.sponsored_changed'", [$id])], $weg . ': Verlauf und Audit einmal');
        T::check((int) $wert('SELECT COUNT(*) FROM cms_post_revisions WHERE post_id = ? AND title = ?', [$id, 'Abbruch neu']) === 1, $weg . ': Version gespeichert');
        $pdo->exec("UPDATE cms_custom_fields SET type = 'text' WHERE field_key = 'hinweis'");
    }
    // Der Beitrag wurde nach dem Abbruch direkt geändert: Die alten Termine dürfen nicht mehr greifen.
    $id = $neu(['slug' => 'abbruch-direkt']);
    $abbrechen($id);
    $pdo->exec("UPDATE cms_posts SET title = 'Direkt danach', expires_at = '2096-01-01 00:00:00' WHERE id = {$id}");
    $site->runPhp($helfer . '$dienst->find(new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . '));');
    T::same(['Direkt danach', '2096-01-01 00:00:00', 0], [$wert('SELECT title FROM cms_posts WHERE id = ?', [$id]), $wert('SELECT expires_at FROM cms_posts WHERE id = ?', [$id]), (int) $wert('SELECT COUNT(*) FROM cms_content_drafts WHERE entity_id = ?', [$id])], 'Nach einer späteren Änderung wird nur aufgeräumt');
    // Eine spätere Änderung am Text darf Ablauf und Wiedervorlage der abgebrochenen Veröffentlichung nicht verschlucken.
    $id = $neu(['slug' => 'abbruch-text']);
    $abbrechen($id);
    $pdo->exec("UPDATE cms_posts SET excerpt = 'Später geändert' WHERE id = {$id}");
    $site->runPhp($helfer . '$dienst->find(new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . '));');
    T::same(['2098-01-01 10:00:00', '2097-01-01 00:00:00'], [$wert('SELECT expires_at FROM cms_posts WHERE id = ?', [$id]), $wert('SELECT review_due_at FROM cms_posts WHERE id = ?', [$id])], 'Ablauf und Prüftermin bleiben trotz späterer Änderung');
    T::same([0, 1, 1], [(int) $wert('SELECT COUNT(*) FROM cms_content_drafts WHERE entity_id = ?', [$id]), (int) $wert("SELECT COUNT(*) FROM cms_content_workflow_events WHERE content_id = ? AND action = 'draft_published'", [$id]), (int) $wert("SELECT COUNT(*) FROM cms_audit_log WHERE entity_id = ? AND action = 'content.draft_published'", [$id])], 'Veröffentlichung steht trotzdem in Verlauf und Audit');
    // Auch das Nachholen bricht ab: kein dritter Versuch, sonst käme niemand mehr an den Beitrag.
    $id = $neu(['slug' => 'abbruch-zweimal']);
    $abbrechen($id);
    $site->runPhp($helfer . '\CMS\Hooks::addAction("cms_after_post_save", static function (): void { posix_kill(getmypid(), SIGKILL); }, 1);$dienst->find(new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . '));');
    T::same('resuming', $wert('SELECT status FROM cms_content_drafts WHERE entity_id = ?', [$id]), 'Zweiter Abbruch ist vermerkt');
    $site->runPhp($helfer . '\CMS\Hooks::addAction("cms_after_post_save", static function (): void { posix_kill(getmypid(), SIGKILL); }, 1);$dienst->find(new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . '));');
    T::same(0, (int) $wert('SELECT COUNT(*) FROM cms_content_drafts WHERE entity_id = ?', [$id]), 'Danach wird nur noch aufgeräumt');
});

T::run('T450-12 Website zeigt nur die veröffentlichte Fassung', static function () use ($site, $neu, $wert): void {
    $id = $neu(['title' => 'Sichtbarwort alt', 'slug' => 'sichtbar', 'title_en' => 'Visibleword old', 'slug_en' => 'visible', 'content' => '{"blocks":[{"type":"paragraph","data":{"text":"Oeffentlichwort"}}]}', 'published_at' => date('Y-m-d H:i:s', time() - 3600)]);
    $helfer = 'require ' . var_export(__DIR__ . '/helfer.php', true) . ';$dienst = \CMS\Services\Content\Drafts\ContentDraftService::getInstance();$key = new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . ');$nutzer = Fassung::als("admin");';
    $version = trim($site->runPhp($helfer . '$dienst->provider("post")->fields();\CMS\Hooks::doAction("cms_after_post_save", ' . $id . ', [], []);
        $a = $dienst->save($key, ["title" => "Geheimwort Titel", "slug" => "geheimwort", "excerpt" => "Geheimwort Auszug", "content" => Fassung::text("Geheimwort Text"), "meta_title" => "Geheimwort Meta", "og_title" => "Geheimwort OG", "tags" => "Geheimwort"], $nutzer);
        echo $dienst->save($key, ["title_en" => "Geheimwort EN", "content_en" => Fassung::text("Geheimwort EN")], $nutzer, "en", $a["version"])["version"];'));
    $wege = ['/', '/blog', '/en/blog', '/search?q=Geheimwort', '/feed', '/sitemap.xml', '/sitemap-posts.xml', '/api/v1/posts', '/api/v1/posts/' . $id, '/archive', '/tag/geheimwort'];
    $adresse = '';
    foreach (['/blog/sichtbar', '/sichtbar', '/' . date('Y/m/d') . '/sichtbar', '/' . date('Y/m') . '/sichtbar'] as $kandidat) {
        if (str_contains($site->request($kandidat)['body'], 'Oeffentlichwort')) {
            $adresse = $kandidat;
            break;
        }
    }
    T::check($adresse !== '', 'Beitrag ist erreichbar');
    $gefunden = 0;
    foreach ([$adresse, ...$wege] as $weg) {
        $antwort = $site->request($weg);
        $koerper = str_ireplace(['q=Geheimwort', 'value="Geheimwort"'], '', $antwort['body']);
        $gefunden += str_contains($koerper, 'Sichtbarwort') ? 1 : 0;
        T::check(preg_match('/Geheimwort (?:Titel|Auszug|Text|Meta|OG|EN)/', $koerper) !== 1, 'Nichts aus der Fassung: ' . $weg, 'Status ' . $antwort['status']);
    }
    T::check($gefunden >= 2, 'Der alte Text steht auf mehreren Seiten', (string) $gefunden);
    T::check(!str_contains($site->request(str_replace('sichtbar', 'geheimwort', $adresse))['body'], 'Geheimwort Titel'), 'Neue Adresse führt noch nirgends hin');
    $site->runPhp($helfer . '$dienst->publish($key, $nutzer, ' . var_export($version, true) . ');');
    T::check(str_contains($site->request(str_replace('sichtbar', 'geheimwort', $adresse))['body'], 'Geheimwort Text'), 'Nach dem Veröffentlichen steht der neue Text online');
    T::check(str_contains($site->request('/search?q=Geheimwort')['body'], 'Geheimwort Titel'), 'und in der Suche');
});

T::run('Ohne Tabelle wie in 4.4', static function () use ($site, $pdo, $neu, $wert): void {
    $id = $neu(['slug' => 'ohne-tabelle']);
    $pdo->exec('RENAME TABLE cms_content_drafts TO cms_content_drafts_weg');
    $antwort = json_decode($site->runPhp('require ' . var_export(__DIR__ . '/helfer.php', true) . ';
        $dienst = \CMS\Services\Content\Drafts\ContentDraftService::getInstance();
        $key = new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . ');
        $nutzer = Fassung::als("admin");
        $modul = new PostsModule();
        echo json_encode([$dienst->available(), $dienst->find($key), $dienst->states("post", [$key->id]), $dienst->save($key, ["title" => "x"], $nutzer)["code"], $dienst->publish($key, $nutzer, "x")["code"], $dienst->maintain(),
            $modul->save(["id" => (string) $key->id, "title" => "Direkt", "slug" => "ohne-tabelle", "status" => "published", "category_id" => (string) Fassung::kategorie("outlook")], $nutzer)["success"], $modul->trash($key->id)["success"], $modul->deletePermanently($key->id, true)["success"]]);'), true);
    T::same([false, null, [], 'draft_unavailable', 'draft_unavailable', ['resumed' => 0, 'orphans' => 0], true, true, true], $antwort, 'Dienst meldet sich ab, Speichern und Löschen gehen');
    $pdo->exec('RENAME TABLE cms_content_drafts_weg TO cms_content_drafts');
});

T::check(!preg_match('/PHP (?:Fatal|Warning|Notice|Deprecated)/', $site->logs()), 'Keine PHP-Meldung im Protokoll', implode("\n", array_slice(preg_grep('/PHP (?:Fatal|Warning|Notice|Deprecated)/', explode("\n", $site->logs())) ?: [], 0, 5)));
T::finish();
