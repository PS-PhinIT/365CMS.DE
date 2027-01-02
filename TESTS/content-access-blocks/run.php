<?php
/**
 * Zugriffsregeln an Blöcken (Release 4.6.1; T461-78, T461-79, T461-80, T461-83, S461-45, K461-30, K461-40): Filter vor jeder Auswertung, Blockregel
 * nach Speichern, Import, Übersetzung und Wiederherstellen, Lockern nach D46-50, abweichende Sprachfassungen, öffentliche Dateien im
 * gesperrten Text und Verwendung in Arbeitsfassungen und Versionen. Blockmenü und Schloss: TESTS/editorjs-blocks/browser/access-rules.js.
 *
 * `vergleich.php` prüft das Erkennen gelockerter Blöcke, `wege.php` die Schreibwege; beide laufen in der Testinstallation. `browser.php` wählt
 * und speichert eine Blockregel in der Verwaltung.
 *
 * Aufruf: php TESTS/content-access-blocks/run.php [-v]   (braucht CMS_TEST_DB_HOST/CMS_TEST_DB_USER)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-access-admin/helfer.php';

T::$verbose = in_array('-v', $argv ?? [], true);
$wurzel = dirname(__DIR__, 2) . '/CMS/';

T::run('Blockmenü: Texte, Reihenfolge der Skripte, keine HTML-Strings', static function () use ($wurzel): void {
    $skript = (string) file_get_contents($wurzel . 'assets/js/editor-access-rules.js');
    $code = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $skript);
    foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', '.style.', 'localStorage', 'sessionStorage'] as $verboten) {
        T::check(!str_contains($code, $verboten), "ohne {$verboten}");
    }
    $laden = (string) file_get_contents($wurzel . 'core/Services/EditorJs/EditorJsAssetService.php');
    T::check(strpos($laden, 'js/editor-access-rules.js') !== false && strpos($laden, 'js/editor-access-rules.js') < strpos($laden, 'js/editor-init.js'), 'lädt vor editor-init.js');
    preg_match('/BlockRules.*?foreach \(\[([^\]]+)\] as \$name\)/s', (string) file_get_contents($wurzel . 'core/Services/Access/BlockRules.php'), $liste);
    preg_match_all("/'([a-z_]+)'/", $liste[1] ?? '', $namen);
    T::check(count($namen[1]) > 15, 'Texte für den Editor');
    foreach ($namen[1] as $name) {
        T::check(preg_match('/\b' . $name . ':/', $skript) === 1, "Ersatztext „{$name}“ im Skript");
        foreach (['de', 'en'] as $sprache) {
            T::check(str_contains((string) file_get_contents("{$wurzel}lang/{$sprache}.yaml"), '"content_access.editor.' . $name . '"'), "Text „{$name}“ ({$sprache})");
        }
    }
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$r = new Redaktion('contentaccessblocks');
$p = new Regelpflege($r);
$paket = $r->einfuegen('subscription_plans', ['name' => 'Premium', 'slug' => 'premium-test']);
$schreiben = ['content.editors', 'edit_all_posts', 'edit_own_posts', 'manage_pages', 'manage_translations', 'manage_content_notiz', 'edit_content_notiz'];
$r->konto('petra', 'redaktion_a', [...$schreiben, 'posts.publish', 'pages.publish']);
$r->konto('simon', 'redaktion_b', $schreiben);
$r->konto('vera', 'redaktion_c', [...$schreiben, 'posts.publish', 'pages.publish', 'content_access.manage']);
$r->konto('zora', 'kundin', []);
$r->konto('olaf', 'gastleser', []);
$r->einfuegen('user_subscriptions', ['user_id' => $r->id['zora'], 'plan_id' => $paket, 'status' => 'active', 'start_date' => '2026-01-01 10:00:00']);
$r->pdo->exec("DELETE FROM cms_settings WHERE option_name = 'content_additional_locales'");
$r->pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('content_additional_locales', '[\"fr\"]')");

/** Teil in der Installation; die Prüfungen kommen als Liste zurück. */
$teil = static function (string $datei, string $vorher = '', string $name = '') use ($r): void {
    $ausgabe = $r->php($vorher . ' require ' . var_export(__DIR__ . '/' . $datei, true) . ';');
    $ergebnisse = json_decode(explode('@@', $ausgabe)[1] ?? '', true);
    T::check(is_array($ergebnisse) && $ergebnisse !== [], "{$datei}: Ablauf vollständig", mb_substr($ausgabe, 0, 2000));
    foreach ($ergebnisse ?: [] as [$abschnitt, $ok, $text, $detail]) {
        T::check($ok, "{$name}{$abschnitt}: {$text}", $detail);
    }
};
/** '' ohne Pflicht, 'zweite' Person, 'stufen'. */
$freigeben = static function (string $freigabe) use ($r): void {
    $r->php("CMS\\Services\\FeatureHooks\\Registry::register(); update_option(CMS\\Services\\Content\\ContentWorkflow::SETTING_SECOND_PERSON, '" . ($freigabe === 'zweite' ? '1' : '0') . "');
        foreach (['post', 'page', 'notiz'] as \$t) { CMS\\Services\\Content\\Approval\\ApprovalStages::save(\$t, " . ($freigabe === 'stufen' ? "[['name' => 'Prüfung', 'roles' => ['admin'], 'min_approvals' => 1]]" : '[]') . ', 1); }');
};
$absatz = static fn (string $text, ?int $regel = null, string $modus = 'only'): array => ['id' => 'b' . substr(md5($text), 0, 9), 'type' => 'paragraph', 'data' => ['text' => $text]] + ($regel !== null ? ['tunes' => ['cmsAccess' => ['rule' => $regel, 'mode' => $modus]]] : []);
$dokument = static fn (array ...$bloecke): string => (string) json_encode(['time' => 1, 'version' => '2.31.7', 'blocks' => $bloecke], JSON_UNESCAPED_UNICODE);

T::run('Ohne Regel: keine Abfrage, keine Angabe am Editor', static function () use ($r): void {
    $ausgabe = $r->php('$text = \'{"blocks":[{"id":"a","type":"paragraph","data":{"text":"x"}}]}\'; use CMS\Services\Access\BlockRules; CMS\Services\Content\Access\RuleFlags::hasAccessRules();
        $s = CMS\Services\Content\Access\RightsSubject::ofRow("post", ["id" => 1, "author_id" => 1]); $db = CMS\Database::instance()->getPdo();
        $zahl = static fn (): int => (int) $db->query("SHOW SESSION STATUS LIKE \'Com_select\'")->fetch(PDO::FETCH_NUM)[1]; $vorher = $zahl();
        $e = [BlockRules::refusal($s, true, ["content" => $text], ["content" => ""], 5), BlockRules::editorAttributes($text), BlockRules::htmlEditorNotice(), BlockRules::findings(["de" => $text, "en" => ""], false), BlockRules::restoreNotice(["c" => $text], ["c" => ""])];
        echo "@@", json_encode([$e, $zahl() - $vorher]), "@@";');
    T::same([[null, '', '', [], ''], 0], json_decode(explode('@@', $ausgabe)[1] ?? '', true), 'alles leer, ohne Abfrage');
    foreach (['/admin/posts?action=edit', '/admin/pages?action=edit'] as $weg) {
        T::check(!str_contains($r->holen('admin', $weg)['body'], 'data-editorjs-access-rules'), "{$weg}: ohne Angabe");
    }
});

T::run('T461-78 Website: nur für, nicht für, Spalte, Akkordeon', static function () use ($r, $p, $paket, $absatz, $dokument): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $paket]]);
    $titel = static fn (string $text, ?int $nummer = null): array => ['type' => 'header', 'data' => ['text' => $text, 'level' => 2]] + $absatz($text, $nummer);
    $text = $dokument(
        $absatz('[cms_toc]'),
        $titel('Offentitel'),
        $titel('Titelzwei'),
        $titel('Titeldrei'),
        $titel('Titelvier'),
        $absatz('Offenwort'),
        $titel('Geheimtitel', $regel),
        $absatz('Blockwort', $regel),
        $absatz('Werbewort', $regel, 'except'),
        $absatz('Kaputtwort', 99999),
        ['id' => 'akk1', 'type' => 'accordion', 'data' => ['title' => 'Akkordeonwort', 'settings' => ['blockCount' => 2, 'defaultExpanded' => true]], 'tunes' => ['cmsAccess' => ['rule' => $regel, 'mode' => 'only']]],
        $absatz('Akkoinnen1'),
        $absatz('Akkoinnen2'),
        ['id' => 'akk2', 'type' => 'accordion', 'data' => ['title' => 'Zweitesakko', 'settings' => ['blockCount' => 1, 'defaultExpanded' => true]]],
        $absatz('Einzelinnen', $regel),
        $absatz('Dahinter'),
        ['id' => 'spa1', 'type' => 'columns', 'data' => ['cols' => [['blocks' => [$absatz('Spalteoffen'), $absatz('Spaltegeheim', $regel)]], ['blocks' => [$absatz('Spaltezwei')]]]]],
        ['id' => 'spa2', 'type' => 'columns', 'data' => ['cols' => [['blocks' => [$absatz('Ganzespalte')]]]], 'tunes' => ['cmsAccess' => ['rule' => $regel, 'mode' => 'only']]],
    );
    $id = $p->inhalt('post', 'admin', null, null, ['title' => 'Mit Blöcken', 'content' => $text, 'excerpt' => '']);
    $weg = (string) parse_url(trim($r->php('echo CMS\Services\PermalinkService::getInstance()->buildPostUrl((array) CMS\Database::instance()->get_row("SELECT * FROM cms_posts WHERE id = ' . $id . '"), "de");')), PHP_URL_PATH);
    $immer = ['Offentitel', 'Offenwort', 'Dahinter', 'Spalteoffen', 'Spaltezwei'];
    $nur = ['Geheimtitel', 'Blockwort', 'Akkordeonwort', 'Akkoinnen1', 'Akkoinnen2', 'Einzelinnen', 'Spaltegeheim', 'Ganzespalte', 'Zweitesakko'];
    // Ein Akkordeon, dessen Inhalt ganz gesperrt ist, entfällt. Ohne Regel dahinter sieht den Block niemand, auch die Redaktion nicht.
    $kopien = [];
    foreach (['olaf' => false, 'zora' => true, 'petra' => true] as $konto => $darf) {
        $seite = $r->holen($konto, $weg);
        T::same(200, $seite['status'], "{$konto}: Seite da");
        $gesehen = array_values(array_filter([...$immer, ...$nur, 'Werbewort', 'Kaputtwort'], static fn (string $wort): bool => str_contains($seite['body'], $wort)));
        T::same([...$immer, ...($darf ? $nur : []), ...($konto === 'zora' ? [] : ['Werbewort'])], $gesehen, "{$konto}: sieht genau seine Blöcke, auch im Quelltext");
        $kopien[$konto] = $seite['body'];
    }
    T::check(substr_count($kopien['olaf'], 'Offentitel') > 1 && substr_count($kopien['zora'], 'Geheimtitel') > 1, 'Inhaltsverzeichnis nennt nur, was im Text steht');
    // Auszug, Lesezeit und Suche rechnen mit dem gefilterten Text.
    $r->pdo->exec("UPDATE cms_posts SET content = " . $r->pdo->quote($dokument($absatz('Geheimauszug ' . str_repeat('Wort ', 2000), $regel), $absatz('Offenauszug'))) . " WHERE id = {$id}");
    foreach (['/blog', '/search?q=Geheimauszug', $weg] as $liste) {
        $ergebnis = $r->holen('olaf', $liste)['body'];
        T::check(!str_contains(str_replace(['q=Geheimauszug', 'value="Geheimauszug"', '„Geheimauszug“'], '', $ergebnis), 'Geheimauszug Wort'), "{$liste}: kein Wort aus dem gesperrten Block");
    }
    T::check(!preg_match('/\b(?:[5-9]|1\d)\s*Min/', $r->holen('olaf', $weg)['body']), 'Lesezeit zählt den gesperrten Block nicht');
});

T::run('Angaben am Editor', static function () use ($r, $p, $paket, $absatz, $dokument): void {
    $p->leeren();
    $regel = $p->anlegen('Nur "Premium" <b>', ['plans' => [(string) $paket]]);
    $id = $p->inhalt('post', 'admin', null, null, ['content' => $dokument($absatz('Text', $regel))]);
    $seite = Rollenpflege::dokument($r->holen('petra', '/admin/posts?action=edit&id=' . $id)['body']);
    $angabe = json_decode((string) $seite->querySelector('#editorjs_wrap')?->getAttribute('data-editorjs-access-rules'), true);
    T::same([[['id' => $regel, 'name' => 'Nur "Premium" <b>', 'valid' => true]], true], [$angabe['rules'] ?? null, $angabe['assign'] ?? null], 'Beitrag: Regeln mit Namen');
    T::same([], array_filter((array) ($angabe['texts'] ?? ['leer' => '']), static fn (string $text): bool => $text === '' || str_contains($text, 'content_access.')), 'alle Texte übersetzt');
    $id = $p->inhalt('page', 'admin', null, null, ['content' => $dokument($absatz('Text', $regel))]);
    foreach (['neue Seite' => '', 'vorhandene Seite' => '&id=' . $id] as $name => $nummer) {
        T::check(str_contains($r->holen('petra', '/admin/pages?action=edit' . $nummer)['body'], 'data-editorjs-access-rules'), "{$name}: Blockregeln stehen zur Wahl");
    }
    $eintrag = $r->holen('admin', '/admin/reusable-blocks?action=edit')['body'];
    T::check(!str_contains($eintrag, 'editorjs-holder') || str_contains($eintrag, 'data-editorjs-access-rules'), 'Vorlagen: ebenso');
    foreach (['suneditor' => true, 'editorjs' => false] as $editor => $soll) {
        $ausgabe = $r->php('update_option("setting_editor_type", "' . $editor . '"); CMS\Services\OptionStore::getInstance()->flush(); CMS\Bootstrap::instance(); echo CMS\Services\EditorService::getInstance()->render("text", "<p>x</p>");');
        T::same($soll, str_contains($ausgabe, 'In diesem Editor gibt es keine Zugriffsregeln für einzelne Blöcke'), "{$editor}: " . ($soll ? 'nennt, dass es keine Blockregeln gibt' : 'kein Hinweis'));
    }
});

T::run('Editor-Prüfung: abweichende Fassungen und öffentliche Dateien (T461-80, K461-40)', static function () use ($r, $p, $paket, $absatz, $dokument): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $paket]]);
    $offen = $r->einfuegen('downloads_items', ['title' => 'Preisliste', 'slug' => 'preisliste', 'status' => 'published', 'access_level' => 'public', 'created_by' => 1]);
    $zu = $r->einfuegen('downloads_items', ['title' => 'Vertrag', 'slug' => 'vertrag', 'status' => 'published', 'access_level' => 'logged_in', 'created_by' => 1]);
    $laden = static fn (int $nummer, ?int $mit): array => ['id' => 'd' . $nummer, 'type' => 'download', 'data' => ['downloadIds' => [$nummer], 'template' => 'card']] + ($mit !== null ? ['tunes' => ['cmsAccess' => ['rule' => $mit, 'mode' => 'only']]] : []);
    $bild = ['id' => 'bild1', 'type' => 'image', 'data' => ['file' => ['url' => '/uploads/plan.png'], 'caption' => ''], 'tunes' => ['cmsAccess' => ['rule' => $regel, 'mode' => 'only']]];
    $de = $dokument($absatz('Geheim', $regel), $bild, $laden($offen, $regel), $laden($zu, $regel));
    $id = $p->inhalt('post', 'admin', null, null, ['content' => $de, 'content_en' => $dokument($absatz('Geheim'), $bild, $laden($offen, $regel), $laden($zu, $regel))]);
    $r->einfuegen('content_translations', ['entity_type' => 'post', 'entity_id' => $id, 'locale' => 'fr', 'slug' => 'z-fr', 'title' => 'FR', 'content_json' => $dokument($absatz('Autre')), 'excerpt' => '', 'status' => 'published', 'meta_json' => '{}', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00']);
    $pruefen = static function (int $nummer, array $werte = []) use ($r): array {
        $html = $r->holen('petra', '/admin/posts?action=edit&id=' . $nummer)['body'];
        $knopf = Rollenpflege::dokument($html)->querySelector('[data-accessibility-check]');
        $seite = Rollenpflege::dokument($r->holen('petra', (string) $knopf?->getAttribute('formaction'), Rollenpflege::eingaben($html, 'postForm', ['accessibility_token' => (string) $knopf?->getAttribute('value')] + $werte))['body']);

        return array_map(static fn (Dom\Element $punkt): string => trim($punkt->textContent), iterator_to_array($seite->querySelectorAll('[data-accessibility-access] li')));
    };
    $hinweise = implode("\n", $pruefen($id));
    foreach (['Englisch: Ein Block hat eine andere Zugriffsregel', 'Französisch: 4 Blöcke haben', 'steht eine Datei', 'Preisliste'] as $teil) {
        Rollenpflege::enthaelt($hinweise, $teil, "nennt „{$teil}“");
    }
    T::check(!str_contains($hinweise, 'Vertrag'), 'ein Download mit Zugriffsstufe zählt nicht');
    $ohne = $p->inhalt('post', 'admin', null, null, ['content' => $dokument(array_diff_key($bild, ['tunes' => 1]))]);
    T::same([], $pruefen($ohne), 'ohne Regel kein Hinweis');
    Rollenpflege::enthaelt(implode("\n", $pruefen($ohne, ['access_rule' => (string) $regel])), 'steht eine Datei', 'eine gerade gewählte Regel am Inhalt zählt schon');
    $r->pdo->exec("UPDATE cms_posts SET access_rule_id = {$regel} WHERE id = {$ohne}");
    Rollenpflege::enthaelt(implode("\n", $pruefen($ohne)), 'steht eine Datei', 'gesperrter Inhalt: Datei im Text');
});

T::run('Gelockerte Blöcke erkennen', static function () use ($p, $teil): void {
    $p->leeren();
    $teil('vergleich.php');
});

T::run('T461-79, T461-80, T461-83 Schreibwege je ohne Pflicht, mit Pflicht, mit Stufen', static function () use ($r, $p, $teil, $freigeben): void {
    foreach (['', 'zweite', 'stufen'] as $freigabe) {
        $p->leeren();
        $r->pdo->exec('DELETE FROM cms_reusable_blocks');
        $r->php('require ' . var_export(dirname(__DIR__) . '/content-drafts/helfer.php', true) . '; Fassung::typ();');
        $freigeben($freigabe);
        $teil('wege.php', 'define("BLOCK_FREIGABE", "' . $freigabe . '");', ($freigabe ?: 'ohne Pflicht') . ', ');
    }
});

require __DIR__ . '/browser.php';

T::same('', $r->fehler(), 'keine Fehler im Protokoll');
T::finish();
