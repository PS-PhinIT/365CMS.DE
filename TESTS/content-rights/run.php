<?php
/**
 * Bereichsregeln der Rollen (Release 4.6.1; T461-03 bis T461-10, 34 bis 38, 40, 43, 45, 48, 50, 53; S461-09, 10, 11, 15, 53): Entscheidung,
 * SQL-Umfang, Repository, vorhandene Methoden und Folgen an anderer Stelle. Der Vergleich von ContentRights und RightsScope steht in
 * `vergleich.php`.
 *
 * Aufruf: php TESTS/content-rights/run.php [-v]   (braucht CMS_TEST_DB_HOST/CMS_TEST_DB_USER)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
$repo = dirname(__DIR__, 2);

T::run('Texte in beiden Sprachen', static function () use ($repo): void {
    $keys = static function (string $locale) use ($repo): array {
        preg_match_all('/^  "(content_rights\.[a-z_.:]+|admin\.roles\.reset_keeps_rules)": "([^"]+)"$/m', (string) file_get_contents("{$repo}/CMS/lang/{$locale}.yaml"), $found);

        return array_combine($found[1], array_map(static function (string $text): array {
            preg_match_all('/\{[a-z_]+\}/', $text, $names);
            sort($names[0]);

            return $names[0];
        }, $found[2]));
    };
    $de = $keys('de');
    $en = $keys('en');
    ksort($de);
    ksort($en);
    T::check(count($de) > 50, 'Texte vorhanden', (string) count($de));
    T::same($de, $en, 'dieselben Schlüssel und Platzhalter');
    $missing = [];
    foreach (glob($repo . '/CMS/core/Services/Content/Access/*.php') ?: [] as $file) {
        preg_match_all("/RightsText::get\('([a-z_.]+)'|'(error\.[a-z_]+)'/", (string) file_get_contents($file), $used);
        foreach (array_filter([...$used[1], ...$used[2]]) as $key) {
            // Ein zusammengesetzter Schlüssel endet mit einem Punkt; dann gibt es Texte mit diesem Anfang.
            if (str_ends_with($key, '.') ? array_filter(array_keys($de), static fn (string $name): bool => str_starts_with($name, 'content_rights.' . $key)) === [] : !isset($de['content_rights.' . $key])) {
                $missing[] = $key;
            }
        }
    }
    T::same([], array_values(array_unique($missing)), 'jeder verwendete Schlüssel hat einen Text');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('contentrights');
$pdo = $site->pdo();
$site->request('/');
$run = static function (string $code) use ($site): mixed {
    $output = $site->runPhp('require ' . var_export(__DIR__ . '/helfer.php', true) . ";\nuse CMS\\Database; use CMS\\Services\\Content\\Access\\{ContentRights, ContentRuleRepository, RightsActor, RightsDecision, RightsScope, RightsSubject, RuleFlags};\n" . $code);
    $data = json_decode(explode('@@', $output)[1] ?? '', true);
    T::check($data !== null, 'Aufruf in der Installation', mb_substr($output, 0, 1200));

    return $data;
};
$one = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();
$editor = $site->createUser('rechte-editor', 'Passwort-123!', 'editor');
$author = $site->createUser('rechte-autor', 'Passwort-123!', 'author');
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);

T::run('T461-03 bis T461-10 Entscheidung', static function () use ($run): void {
    $base = '$news = Bereich::kategorie("News"); $region = Bereich::kategorie("Region", $news); $stadt = Bereich::kategorie("Stadt", $region); $technik = Bereich::kategorie("Technik");
        $b = ["news" => Bereich::beitrag($news, 7), "stadt" => Bereich::beitrag($stadt, 7), "technik" => Bereich::beitrag($technik, 8), "ohne" => Bereich::beitrag(null, 7)]; Bereich::frisch();
        $alle = static fn (string $rolle, string $aktion, int $konto = 0, ?string $sprache = null, ?string $feld = null): array => array_map(static fn (int $id): string => Bereich::darf($rolle, $aktion, $id, $konto, $sprache, $feld), array_values($b));';
    T::same([['ja', 'ja', 'ja', 'ja'], ['capability', 'capability', 'capability', 'capability'], ['ja', 'ja', 'capability', 'ja']], $run($base . 'Bereich::antworte([$alle("editor", "edit"), $alle("member", "edit"), $alle("author", "edit", 7)]);'), 'ohne Regel gilt das Recht wie bisher');
    T::same([['ja', 'ja', 'ja', 'ja'], ['area', 'area', 'area', 'no_category']], $run($base . 'Bereich::regel(["role" => "admin", "actions" => "view"], []); Bereich::regel([], []);
        Bereich::antworte([$alle("admin", "delete", 1), $alle("editor", "view")]);'), 'T461-03 Regel für Administratoren ohne Wirkung, leere Auswahl deckt nichts ab');
    T::same(['capability', 'capability', 'capability', 'capability'], $run($base . 'Bereich::leeren(); Bereich::regel(["role" => "member", "category_mode" => "all"]); Bereich::antworte($alle("member", "edit", 7));'), 'T461-04 eine Regel ersetzt kein Recht');
    T::same([['ja', 'ja', 'area', 'no_category'], ['ja', 'area', 'area', 'no_category'], ['ja', 'area', 'area', 'ja']], $run($base . '
        $antwort = []; Bereich::leeren(); Bereich::regel([], [$news]); $antwort[] = $alle("editor", "edit");
        Bereich::leeren(); Bereich::regel(["include_children" => 0], [$news]); $antwort[] = $alle("editor", "edit");
        Bereich::leeren(); Bereich::regel(["include_children" => 0, "include_uncategorized" => 1], [$news]); $antwort[] = $alle("editor", "edit"); Bereich::antworte($antwort);'), 'T461-05, T461-06, T461-10 Unterkategorien und „ohne Kategorie“');
    T::same([true, ['field', 'field', 'ja', 'no_category']], $run($base . '
        $lauf = static function (bool $tausch) use ($alle, $news, $technik): array { Bereich::leeren(); $a = [["fields_json" => \'["title"]\'], [$news]]; $z = [[], [$technik]];
            foreach ($tausch ? [$z, $a] : [$a, $z] as $regel) { Bereich::regel(...$regel); } $antwort = []; foreach (Bereich::ALLE as $aktion) { foreach (["title", "text"] as $feld) { $antwort[] = $alle("editor", $aktion, 0, "de", $feld); } } return $antwort; };
        $eins = $lauf(false); $zwei = $lauf(true); Bereich::antworte([$eins === $zwei, $alle("editor", "edit", 0, "de", "text")]);'), 'T461-07, T461-08 Reihenfolge ohne Wirkung, Regeln mischen sich nicht');
    T::same([['ja', 'ja', 'own_only', 'ja'], ['own_only', 'own_only', 'own_only', 'own_only']], $run($base . 'Bereich::leeren(); Bereich::regel(["category_mode" => "all", "own_only" => 1]);
        Bereich::antworte([$alle("editor", "view", 7), $alle("editor", "view", 0)]);'), 'T461-09 „Nur eigene“ geht vor „alle bearbeiten“');
    T::same([['action', 'ja', 'ja'], ['locale', 'ja', 'ja'], ['ja', 'locale', 'ja']], $run($base . 'Bereich::leeren(); Bereich::regel(["actions" => "edit", "locales_json" => \'["de","en"]\'], [$news]);
        $d = static fn (string $aktion, ?string $sprache = null): string => Bereich::darf("editor", $aktion, $b["news"], 0, $sprache);
        Bereich::antworte([[$d("publish"), $d("view"), $d("edit")], [$d("edit", "fr"), $d("edit", "en"), $d("view", "fr")], [$d("edit", ""), $d("edit", "*"), $d("edit", "de")]]);'), 'T461-50 „bearbeiten“ schließt „ansehen“ ein; Sprache begrenzt nur das Schreiben');
    T::same([['title', 'custom'], ['title'], null, [], null], $run($base . 'Bereich::leeren(); Bereich::regel(["fields_json" => \'["title","custom"]\', "locales_json" => \'["de"]\'], [$news]); Bereich::regel(["fields_json" => \'["title"]\', "locales_json" => \'["en"]\'], [$news]); Bereich::regel([], [$technik]);
        $w = static fn (string $rolle, string $was, string $sprache = "de"): ?array => ContentRights::writableFields(RightsActor::forRole($rolle), RightsSubject::load("post", $b[$was]), $sprache);
        Bereich::antworte([$w("editor", "news"), $w("editor", "news", "en"), $w("editor", "technik"), $w("editor", "ohne"), $w("admin", "ohne")]);'), 'änderbare Feldgruppen je Sprache');
    T::same([true, true, false, 'target', 'ja', 'ja'], $run($base . 'Bereich::leeren(); Bereich::regel(["actions" => "create,edit"], [$news]);
        $e = RightsActor::forRole("editor", 7); $neu = static fn (?int $kategorie): RightsDecision => ContentRights::decide($e, "create", RightsSubject::draft("post", 7, $kategorie));
        Bereich::antworte([ContentRights::restricts($e, "post"), ContentRights::restrictsAny($e), ContentRights::restricts($e, "page"), $neu($technik)->reason, $neu($stadt)->allowed ? "ja" : "nein", ContentRights::decide(RightsActor::system(), "delete", RightsSubject::load("post", $b["ohne"]))->allowed ? "ja" : "nein"]);'), 'neuer Inhalt nach Zielkategorie, der Kern darf alles');
    T::same([['area', 'area'], [true, true]], $run($base . 'Bereich::leeren(); $id = Bereich::regel(["name" => "Ressort <News>"], [$news]); $grund = ContentRights::decide(RightsActor::forRole("editor"), "edit", RightsSubject::load("post", $b["technik"]));
        $ohne = ContentRights::decide(RightsActor::forRole("editor"), "edit", RightsSubject::ofRow("post", ["id" => $b["technik"]]));
        Bereich::antworte([[$grund->reason, $ohne->reason], [$grund->ruleId === $id, str_contains($grund->text(), "News") && !str_contains($grund->text(), "{")]]);'), 'Grund als Satz; eine Zeile ohne Kategorie wird nachgelesen');
});

T::run('S461-09 T461-37 Beschädigte Regeln sperren', static function () use ($run, $pdo): void {
    $base = 'Bereich::leeren(); $id = Bereich::beitrag(null); ';
    foreach (['category_mode' => 'alles', 'locales_json' => '{', 'fields_json' => '"title"', 'actions' => 'lesen'] as $column => $value) {
        T::same([false, true, true], $run($base . 'Bereich::regel(["category_mode" => "all", ' . var_export($column, true) . ' => ' . var_export($value, true) . ']); $e = RightsActor::forRole("editor");
            Bereich::antworte([Bereich::darf("editor", "view", $id) === "ja", ContentRights::restricts($e, "post"), RightsScope::forType($e, "view", "post")->isEmpty()]);'), "{$column} nicht lesbar: nichts erlaubt, Regel zählt");
    }
    T::same(['ja', 'ja'], $run($base . 'Bereich::regel(["category_mode" => "alles"]); Bereich::regel(["category_mode" => "all"]); Bereich::antworte([Bereich::darf("editor", "view", $id), Bereich::darf("admin", "view", $id)]);'), 'eine zweite, lesbare Regel gilt weiter');
    $run($base . 'Bereich::regel(["category_mode" => "all"]); Bereich::antworte(true);');
    $state = '$id = (int) Database::instance()->get_var("SELECT MAX(id) FROM cms_posts"); $e = RightsActor::forRole("editor");
        Bereich::antworte([Bereich::darf("editor", "view", $id), RightsScope::forType($e, "view", "post")->isEmpty(), Bereich::darf("admin", "view", $id)]);';
    $pdo->exec('ALTER TABLE cms_role_content_rules CHANGE role role_x VARCHAR(50) NOT NULL');
    T::same([['unavailable', true, 'ja']], [$run($state)], 'Lesefehler: für alle außer Administratoren gesperrt');
    $pdo->exec('ALTER TABLE cms_role_content_rules CHANGE role_x role VARCHAR(50) NOT NULL');
    $pdo->exec('RENAME TABLE cms_role_content_rules TO cms_role_content_rules_weg');
    T::same([['ja', false, 'ja']], [$run($state)], 'Tabelle fehlt: wie in 4.6.0');
    T::same([0, 0, 0, 'ok', ['success' => false, 'error' => true]], $run('$r = ContentRuleRepository::getInstance(); $s = $r->save(["role" => "editor", "content_type" => "post", "name" => "X", "actions" => ["view"]], 1); $s["error"] = ($s["error"] ?? "") !== "";
        Bereich::antworte([$r->copyRole("editor", "neu"), $r->renameRole("editor", "neu"), $r->deleteRole("editor"), $r->deleteCategory(1) === 0 ? "ok" : "", $s]);'), 'Folgen und Speichern enden ohne Fehler');
    $pdo->exec('RENAME TABLE cms_role_content_rules_weg TO cms_role_content_rules');
});

T::run('T461-38 Entscheidung und SQL-Umfang sagen dasselbe', static function () use ($site, $run): void {
    $created = $run('Bereich::leeren(); Bereich::antworte(CMS\Services\Content\Types\ContentTypeRepository::getInstance()->save(0, ["key" => "vergleich", "label" => "Vergleich", "singular" => "Vergleich", "route_prefix" => "vergleich", "is_active" => 1]));');
    T::same(true, $created['success'] ?? null, 'Inhaltstyp angelegt', );
    $result = json_decode(explode('@@', $output = $site->runPhp('require ' . var_export(__DIR__ . '/vergleich.php', true) . ';'))[1] ?? '', true);
    T::check(is_array($result), 'Vergleich lief durch', mb_substr($output, 0, 1500));
    T::same([], $result['abweichung'] ?? null, 'keine Abweichung');
    T::check(($result['paare'] ?? 0) >= 20000, 'mindestens 20.000 Paare', (string) ($result['paare'] ?? 0));
    T::check(($result['erlaubt'] ?? 0) > 3000 && count($result['teilweise'] ?? []) === 3 && min($result["teilweise"]) >= 10, 'mit genug erlaubten und geteilten Umfängen', json_encode([$result['erlaubt'] ?? 0, $result['teilweise'] ?? []]));
    T::same([], array_diff(['capability', 'area', 'no_category', 'own_only', 'action', 'locale', 'field', 'unavailable'], array_keys($result['gruende'] ?? [])), 'jeder Grund kommt vor');
});

T::run('T461-48 S461-53 Abfragen', static function () use ($run): void {
    $code = '$news = Bereich::kategorie("News"); $ids = [Bereich::beitrag($news), Bereich::beitrag(null)]; $zeilen = Database::instance()->get_results("SELECT * FROM cms_posts");
        $zaehle = static function (string $rolle) use ($zeilen): int { Bereich::frisch(); OptionStoreVor(); return Bereich::abfragen(static function () use ($zeilen, $rolle): void { $wer = RightsActor::forRole($rolle, 5, static fn (): bool => true);
            foreach ($zeilen as $zeile) { foreach (Bereich::ALLE as $aktion) { ContentRights::decide($wer, $aktion, RightsSubject::ofRow("post", $zeile), "de", "title"); } }
            foreach (["post", "page"] as $typ) { RightsScope::forType($wer, "view", $typ); ContentRights::restricts($wer, $typ); } ContentRights::restrictsAny($wer); }); };
        function OptionStoreVor(): void { CMS\Services\OptionStore::getInstance()->get("site_name"); }';
    T::same([0, 0, 0], $run('Bereich::leeren(); ' . $code . ' $ohne = $zaehle("editor"); Bereich::regel(["role" => "author"], [$news]); $admin = $zaehle("admin"); Bereich::leeren(); Bereich::antworte([$ohne, $admin, $zaehle("editor")]);'), 'ohne Regeln und für Administratoren keine Abfrage');
    $counts = $run($code . 'Bereich::regel([], [$news]); Bereich::regel(["content_type" => "page", "category_mode" => "all"]); Bereich::antworte([$zaehle("editor"), count($zeilen)]);');
    T::check($counts[0] >= 1 && $counts[0] <= 3, 'mit Regeln höchstens drei, unabhängig von der Zahl der Inhalte', json_encode($counts));
});

T::run('Repository: prüfen, speichern, T461-45 gleichzeitig ändern', static function () use ($run, $one): void {
    $run('Bereich::leeren(); Bereich::antworte(true);');
    $save = 'Bereich::leeren(); $r = ContentRuleRepository::getInstance(); $news = Bereich::kategorie("News"); $basis = ["role" => "editor", "content_type" => "post", "name" => "News", "category_mode" => "selected", "category_ids" => [$news], "include_children" => true, "actions" => ["edit"]]; ';
    $result = $run($save . '$a = $r->save($basis, 1); $regel = $r->find($a["id"]); $b = $r->save(["name" => "Neu", "role" => "author"] + $basis, 1, $a["id"], 1); $c = $r->save($basis, 1, $a["id"], 1); $d = $r->delete($a["id"], 1, 1); $stand = $r->find($a["id"]);
        $merker = RuleFlags::hasAreaRules(); $e = $r->delete($a["id"], 2, 1); Bereich::antworte([[$a["success"], $a["version"], $regel->actions, $regel->categoryIds === [$news]], [$b["success"], $b["version"]], [$c["success"], $c["conflict"], $c["error"] !== ""], [$d["success"], $d["conflict"]],
        [$stand->name, $stand->role, $merker], [$e["success"], $e["last"], RuleFlags::hasAreaRules(), $r->find($a["id"])], $r->save($basis, 1, $a["id"], 2)["conflict"] ?? null]);');
    T::same([[true, 1, ['view', 'edit'], true], [true, 2], [false, true, true], [false, true], ['Neu', 'editor', true], [true, true, false, null], true], $result, 'anlegen, ändern, zweite Änderung mit altem Stand abgelehnt, löschen');
    T::same(3, (int) $one("SELECT COUNT(DISTINCT action) FROM cms_audit_log WHERE action LIKE 'users.role.area\\_rule\\_%'"), 'angelegt, geändert und gelöscht stehen im Protokoll');

    $refused = $run($save . '$versuch = static fn (array $x): string|bool => ($a = $r->save($x + $basis, 1))["success"] ? true : $a["error"]; $r->save($basis, 1);
        Bereich::antworte([$versuch([]), ...array_map($versuch, [["role" => "admin"], ["role" => "gibtsnicht"], ["content_type" => "nichts"], ["name" => " "], ["actions" => []], ["actions" => ["edit", "alles"]], ["category_mode" => "viele"], ["category_ids" => []],
            ["category_ids" => [999999]], ["category_ids" => range(1, 201)], ["locales" => ["xx"]], ["locales" => []], ["fields" => ["passwort"]], ["fields" => []], ["fields" => ["text"], "actions" => ["create"]], ["locales" => ["en"], "actions" => ["create"]]])]);');
    T::same([], array_values(array_filter($refused, static fn (string|bool $error): bool => $error === true || $error === '' || str_contains($error, 'content_rights.') || str_contains($error, '{'))), 'jede falsche Eingabe wird mit einem Satz abgelehnt');
    T::same([50, 50], $run($save . '$ok = 0; foreach (range(1, 51) as $n) { $ok += (int) $r->save(["name" => "N" . $n] + $basis, 1)["success"]; } $zahl = count($r->forRole("editor")); Bereich::leeren(); Bereich::antworte([$ok, $zahl]);'), 'höchstens 50 Regeln je Rolle');
    T::same([1, 0, false], $run($save . '$db = Database::instance(); $db->getPdo()->beginTransaction(); $r->save($basis, 1); $drin = count($r->all()); $db->getPdo()->rollBack(); Bereich::frisch(); Bereich::antworte([$drin, count($r->all()), RuleFlags::hasAreaRules()]);'), 'in einer verworfenen Transaktion bleibt auch der Merker aus');
});

T::run('T461-34 Kategorie löschen und verschieben', static function () use ($site, $admin, $run, $pdo, $one): void {
    [$news, $region, $sport, $rule, $post] = $run('Bereich::leeren(); $news = Bereich::kategorie("News"); $region = Bereich::kategorie("Region", $news); $sport = Bereich::kategorie("Sport"); $r = Bereich::regel(["role" => "editor"], [$news]); Bereich::antworte([$news, $region, $sport, $r, Bereich::beitrag($news)]);');
    T::same([['editor'], ['editor'], null, ['editor'], [], ['editor']], $run('$r = ContentRuleRepository::getInstance(); $k = $r->rolesByCategory();
        Bereich::antworte([$k[' . $news . '] ?? null, $k[' . $region . '] ?? null, $k[' . $sport . '] ?? null, $r->rolesChangedByMove(' . $region . ', 0), $r->rolesChangedByMove(' . $news . ', ' . $sport . '), $r->rolesChangedByMove(' . $sport . ', ' . $region . ')]);'), 'betroffene Rollen je Kategorie und Umzug');
    $page = $site->request('/admin/post-categories?edit=' . $region, $admin)['body'];
    T::check(str_contains($page, 'Im Bereich der Rollen: Editor') && preg_match('/data-area-note="Diese Kategorie gehört zum Bereich der Rollen: Editor\./', $page) === 1, 'Liste und Rückfrage beim Löschen nennen die Rolle');
    T::check(preg_match('/<option value="0" data-area-note="Mit der übergeordneten Kategorie[^"]*Editor[^"]*">Keine/', $page) === 1 && preg_match('/<option value="' . $news . '" selected>/', $page) === 1, 'Rückfrage beim Verschieben nennt sie, der jetzige Ort nicht');
    T::check(!str_contains($page, 'content_rights.') && !preg_match('/data-area-note="[^"]*\{(?!roles\})/', $page), 'Texte aufgelöst');
    $send = static fn (array $fields): array => $site->request('/admin/post-categories', $admin, $fields + ['csrf_token' => LiveSite::csrfToken($site->request('/admin/post-categories', $admin)['body'], 'data-taxonomy-form')]);
    $send(['action' => 'delete_category', 'cat_id' => $news, 'replacement_category_id' => $sport]);
    T::same([0, 0, 1, $sport], [(int) $one("SELECT COUNT(*) FROM cms_post_categories WHERE id = {$news}"), (int) $one("SELECT COUNT(*) FROM cms_role_content_rule_categories WHERE category_id = {$news}"), (int) $one("SELECT COUNT(*) FROM cms_role_content_rules WHERE id = {$rule}"), (int) $one("SELECT category_id FROM cms_posts WHERE id = {$post}")], 'Zuordnung weg, Regel bleibt, Beitrag umgezogen');
    T::same(['area', 'no_category', 'area'], $run('Bereich::antworte([Bereich::darf("editor", "view", ' . $post . '), Bereich::darf("editor", "view", Bereich::beitrag(null)), Bereich::darf("editor", "view", Bereich::beitrag(' . $region . '))]);'), 'die Regel deckt nichts mehr ab');
    $run('Bereich::leeren(); Bereich::antworte(true);');
    T::check(!str_contains($site->request('/admin/post-categories', $admin)['body'], 'data-area'), 'ohne Regeln sieht die Seite aus wie vorher');
});

T::run('T461-35 Rolle kopieren, umbenennen, löschen und neu anlegen', static function () use ($site, $admin, $run, $pdo, $one): void {
    $run('Bereich::leeren(); $k = Bereich::kategorie("News"); Bereich::regel(["name" => "A", "fields_json" => \'["title"]\'], [$k]); Bereich::regel(["name" => "B", "content_type" => "page", "category_mode" => "all"]); Bereich::antworte(true);');
    $send = static function (array $fields) use ($site, $admin): string {
        $site->request('/admin/roles', $admin, $fields + ['csrf_token' => LiveSite::csrfToken($site->request('/admin/roles', $admin)['body'], 'method="post"')]);

        return strip_tags($site->request('/admin/roles', $admin)['body']);
    };
    $rules = static fn (string $role): array => $pdo->query("SELECT r.name, r.content_type, r.fields_json, COUNT(c.category_id) AS n FROM cms_role_content_rules r LEFT JOIN cms_role_content_rule_categories c ON c.rule_id = r.id WHERE r.role = '{$role}' GROUP BY r.id, r.name, r.content_type, r.fields_json ORDER BY r.name")->fetchAll(PDO::FETCH_NUM);
    $expected = [['A', 'post', '["title"]', 1], ['B', 'page', null, 0]];
    $send(['action' => 'add_role', 'role_slug' => 'ressort', 'copy_role' => 'editor']);
    T::same([$expected, $expected], [$rules('ressort'), $rules('editor')], 'neue Rolle mit den Regeln der Vorlage');
    $send(['action' => 'update_role', 'current_role' => 'ressort', 'role_slug' => 'ressort-news']);
    T::same([[], $expected], [$rules('ressort'), $rules('ressort-news')], 'umbenannt: Regeln ziehen mit');
    $text = $send(['action' => 'reset_permissions']);
    T::check(str_contains($text, 'Die Regeln unter „Bereiche“ sind geblieben.') && $rules('editor') === $expected, 'Zurücksetzen lässt die Regeln stehen und sagt es');
    $send(['action' => 'delete_role', 'role_slug' => 'ressort-news', 'fallback_role' => 'member']);
    $send(['action' => 'add_role', 'role_slug' => 'ressort-news', 'copy_role' => 'member']);
    T::same([[], $expected, 1], [$rules('ressort-news'), $rules('editor'), (int) $one("SELECT COUNT(DISTINCT role) FROM cms_role_permissions WHERE role = 'ressort-news'")], 'gelöscht und neu angelegt: keine alten Regeln');
    T::check(str_contains($site->request('/admin/roles', $admin)['body'], 'Beiträge und Seiten in der Verwaltung öffnen'), 'Recht content.editors steht in der Matrix');
    $run('Bereich::leeren(); Bereich::antworte(true);');
    T::check(!str_contains($send(['action' => 'reset_permissions']), 'Bereiche“ sind geblieben'), 'ohne Regeln die bisherige Meldung');
});

T::run('T461-36 Inhaltstyp löschen', static function () use ($run): void {
    T::same([1, 0, 0, true], $run('$types = CMS\Services\Content\Types\ContentTypeRepository::getInstance(); CMS\Services\FeatureHooks\ContentTypeHooks::register(); $angaben = ["key" => "termin", "label" => "Termine", "singular" => "Termin", "route_prefix" => "termine", "is_active" => 1];
        $id = $types->save(0, $angaben)["id"]; Bereich::regel(["content_type" => "termin", "category_mode" => "all"]); Bereich::regel(["category_mode" => "all"]); $r = ContentRuleRepository::getInstance(); $zahl = static fn (): int => count($r->rulesFor("editor", "termin") ?? []);
        $vorher = $zahl(); $types->delete($id); $danach = $zahl(); $types->save(0, $angaben); $neu = $zahl(); $andere = count($r->rulesFor("editor", "post")) === 1; Bereich::leeren(); Bereich::antworte([$vorher, $danach, $neu, $andere]);'), 'Regeln des Typs entfallen, andere bleiben, der neue Typ erbt nichts');
});

T::run('T461-40 S461-15 ContentEditPermission::canEdit()', static function () use ($run, $repo, $editor, $author): void {
    $ask = 'use CMS\Services\ContentEditPermission as P; $ja = static fn (string $recht): bool => true; $eigen = static fn (string $recht): bool => $recht === "edit_own_posts"; $news = Bereich::kategorie("News"); $drin = Bereich::beitrag($news, ' . $author . '); $raus = Bereich::beitrag(null, ' . $author . ');
        $s = static fn (int $id): RightsSubject => RightsSubject::load("post", $id);';
    $use = static fn (string $code): string => 'eval(' . var_export($code, true) . ');';
    $call = 'Bereich::antworte([P::canEdit("post", 0, 0, $ja), P::canEdit("post", ' . $author . ', ' . $author . ', $eigen), P::canEdit("post", 1, ' . $editor . ', $ja), P::canEdit("post", 1, ' . $editor . ', $ja, $s($drin)), P::canEdit("post", 1, ' . $editor . ', $ja, $s($raus)), P::canEdit("page", 1, ' . $editor . ', $ja)]);';
    $prefix = 'use CMS\Services\Content\Access\{RightsSubject}; use CMS\Services\ContentEditPermission as P; ';
    $ask = str_replace('use CMS\Services\ContentEditPermission as P; ', '', $ask);
    T::same([true, true, true, true, true, true], $run($use($prefix . $ask . ' Bereich::leeren(); ' . $call)), 'ohne Regel wie bisher, auch mit Konto 0');
    T::same([false, true, false, true, false, true], $run($use($prefix . $ask . ' Bereich::leeren(); Bereich::regel([], [$news]); ' . $call)), 'mit Regel: Konto 0 und fehlender Inhalt nein, sonst der Bereich; andere Rollen und Typen wie bisher');
    $run('Bereich::leeren(); Bereich::antworte(true);');
    $code = 'define("ABSPATH", ' . var_export($repo . '/CMS/', true) . '); spl_autoload_register(static function (string $c): void { $f = ABSPATH . "core/" . str_replace("\\\\", "/", substr($c, 4)) . ".php"; if (is_file($f)) { require $f; } });
        echo json_encode([CMS\Services\ContentEditPermission::canEdit("post", 0, 0, static fn (string $r): bool => true), CMS\Services\ContentEditPermission::canEdit("post", 2, 3, static fn (string $r): bool => $r === "edit_own_posts")]);';
    T::same('[true,false]', (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1'), 'ohne Datenbank antwortet die Methode weiter');
});

T::run('T461-53 Notizen, Freigabestufen, Prüfer für Barrierefreiheit, Vorschau', static function () use ($run, $site, $pdo, $editor, $author): void {
    $base = '$editor = ' . $editor . '; $autor = ' . $author . '; $news = Bereich::kategorie("News"); $drin = Bereich::beitrag($news, $autor); $raus = Bereich::beitrag(null, $autor); $mein = Bereich::beitrag(null, $editor);
        $zugriff = CMS\Services\Content\Notes\ContentNoteService::getInstance()->access; $inhalt = static fn (int $id): array => $zugriff->content("post", $id, "de"); $s = static fn (int $id): RightsSubject => RightsSubject::load("post", $id);';
    $notes = ' $stufe = static fn (?int $id): int => $zugriff->level("editor", "post", "de", $id === null ? null : $s($id));
        $leser = static fn (int $id): array => array_keys($zugriff->readers([$editor, $autor], $inhalt($id))); Bereich::antworte([array_map($stufe, [null, $drin, $raus, $mein]), $leser($drin), $leser($raus), $zugriff->canOpen("editor", $editor, "post", "de", $editor, $s($mein)), $zugriff->canOpen("editor", $editor, "post", "de", $editor)]);';
    T::same([[2, 2, 2, 2], [$editor, $author], [$editor, $author], true, true], $run($base . 'Bereich::leeren();' . $notes), 'Notizen ohne Regel: alle');
    T::same([[2, 2, 0, 0], [$editor, $author], [$author], false, false], $run($base . 'Bereich::leeren(); Bereich::regel([], [$news]);' . $notes), 'mit Regel: nur der Bereich');
    T::same([[1, 1, 1, 1], [$author], [$author], true, false], $run($base . 'Bereich::leeren(); Bereich::regel(["category_mode" => "all", "own_only" => 1]);' . $notes), '„Nur eigene“: nur der Autor');
    $tasks = ' $zeit = date("Y-m-d H:i:s"); foreach ([$drin, $raus] as $id) { Database::instance()->execute("INSERT INTO cms_content_notes (content_type, content_id, locale, body, author_id, assignee_id, status, created_at, updated_at) VALUES (\'post\', ?, \'de\', \'x\', 1, ?, \'open\', ?, ?)", [$id, $editor, $zeit, $zeit]); }
        $aufgaben = CMS\Services\Content\Notes\ContentNoteService::getInstance()->tasksFor($editor); $ids = array_column($aufgaben["items"], "content_id"); Database::instance()->execute("DELETE FROM cms_content_notes"); Bereich::antworte([in_array($drin, $ids, true), in_array($raus, $ids, true), $aufgaben["total"]]);';
    T::same([[true, true, 2], [true, false, 1]], [$run($base . 'Bereich::leeren();' . $tasks), $run($base . 'Bereich::leeren(); Bereich::regel([], [$news]);' . $tasks)], 'Aufgaben auf der Arbeitsseite');

    $stages = ' $stufe = static fn (bool $letzte, ?int $id = null, string $sprache = ""): bool => CMS\Services\Content\Approval\ApprovalStages::roleDecides("post", "editor", ["editor"], $letzte, $sprache, $id === null ? null : $s($id));
        Bereich::antworte([$stufe(false), $stufe(true), $stufe(false, $drin), $stufe(true, $drin), $stufe(false, $raus)]);';
    T::same([true, true, true, true, true], $run($base . 'Bereich::leeren();' . $stages), 'Freigabestufe ohne Regel');
    T::same([true, false, true, false, false], $run($base . 'Bereich::leeren(); Bereich::regel(["actions" => "edit"], [$news]);' . $stages), 'mit Regel: „bearbeiten“ für die Stufe, „veröffentlichen“ für die letzte, nur im Bereich');

    $audit = ' $db = Database::instance(); $seite = Bereich::beitrag(null, 1, "pages"); $zeit = date("Y-m-d H:i:s"); $n = 0; $ziele = ["drin" => ["post", $drin], "raus" => ["post", $raus], "seite" => ["page", $seite], "baustein" => ["reusable_block", 77]];
        foreach ($ziele as [$art, $id]) { $db->execute("INSERT INTO cms_accessibility_checks (source_type, source_id, locale, source_title, source_status, content_hash, rules_version, checked_at, seen_at) VALUES (?, ?, \'de\', \'x\', \'draft\', REPEAT(\'0\', 40), 1, ?, ?)", [$art, $id, $zeit, $zeit]); }
        $umfang = CMS\Services\Accessibility\AccessibilityScope::forUser(static fn (string $recht): bool => in_array($recht, ["edit_all_posts", "manage_pages"], true), $editor, $db); $gesehen = [];
        foreach ($ziele as $name => [$art, $id]) { if ($db->get_var("SELECT c.id FROM cms_accessibility_checks c WHERE c.source_type = ? AND c.source_id = ? AND ({$umfang->sql})", [$art, $id, ...$umfang->params]) !== null) { $gesehen[] = $name; } } $db->execute("DELETE FROM cms_accessibility_checks"); Bereich::antworte($gesehen);';
    T::same([['drin', 'raus', 'seite'], ['drin', 'seite']], [$run($base . 'Bereich::leeren();' . $audit), $run($base . 'Bereich::leeren(); Bereich::regel([], [$news]);' . $audit)], 'Prüfer für Barrierefreiheit');

    [$inside, $outside] = $run($base . 'Bereich::leeren(); foreach ([[$drin, "vorschau-drin"], [$raus, "vorschau-raus"]] as [$id, $slug]) { Database::instance()->execute("UPDATE cms_posts SET slug = ? WHERE id = ?", [$slug, $id]); } Bereich::regel([], [$news]); Bereich::antworte([$drin, $raus]);');
    $jar = (string) $site->login('rechte-editor', 'Passwort-123!');
    $own = (string) $site->login('rechte-autor', 'Passwort-123!');
    $view = static fn (string $slug, string $who): int => $site->request(json_decode(explode('@@', $site->runPhp('require ' . var_export(__DIR__ . '/helfer.php', true) . '; Bereich::antworte((string) parse_url(CMS\Services\PermalinkService::getInstance()->buildPostPathFromValues("' . $slug . '"), PHP_URL_PATH));'))[1] ?? '"/"', true), $who)['status'];
    T::same([200, 404, 200, 200], [$view('vorschau-drin', $jar), $view('vorschau-raus', $jar), $view('vorschau-raus', $own), $inside !== $outside ? 200 : 0], 'Vorschau auf der Website: Editor nur im Bereich, Autor wie bisher');
    $run('Bereich::leeren(); Bereich::antworte(true);');
    T::same(200, $view('vorschau-raus', $jar), 'ohne Regel sieht der Editor beide');
});

T::run('T461-43 content.editors und die Registrierung', static function () use ($run, $site, $pdo): void {
    $roles = static fn (): mixed => $run('Bereich::antworte(array_keys(CMS\Services\UserService::getInstance()->getRegistrationRoleOptions()));');
    $site->grant('kundschaft', 'read');
    T::check(in_array('kundschaft', $roles(), true), 'eigene Rolle wählbar', json_encode($roles()));
    $site->grant('kundschaft', 'content.editors');
    T::check(!in_array('kundschaft', $roles(), true), 'mit content.editors nicht mehr');
    $pdo->exec("DELETE FROM cms_role_permissions WHERE role = 'kundschaft'");
});

T::run('Protokoll', static function () use ($site): void {
    T::check(preg_match('/PHP (Fatal error|Warning|Deprecated)|Uncaught/', $site->logs()) !== 1, 'ohne PHP-Fehler', substr($site->logs(), -1500));
});

$site->stop();
T::finish('content-rights');
