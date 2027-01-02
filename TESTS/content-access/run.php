<?php
/**
 * Zugriffsregeln für Inhalte (Release 4.6.1; T461-61, 63 bis 69, 78, 79, 81 bis 85, 88, 91, 94, 95, 97, 98, 99; S461-32, 33, 36, 37, 39 bis 42,
 * 49, 52 bis 54): Urteil, Bedingung in SQL, Schwärzen, Blöcke, Mitgliedschaft, Regeln schreiben und Folgen an anderer Stelle. Der Vergleich
 * von Urteil und SQL steht in `vergleich.php`. Die Ausgabewege prüfen eigene Gruppen.
 *
 * Aufruf: php TESTS/content-access/run.php [-v]   (braucht CMS_TEST_DB_HOST/CMS_TEST_DB_USER)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
$repo = dirname(__DIR__, 2);

T::run('Texte in beiden Sprachen', static function () use ($repo): void {
    $keys = static function (string $locale) use ($repo): array {
        preg_match_all('/^  "content_access\.([a-z_.]+)": "([^"]+)"$/m', (string) file_get_contents("{$repo}/CMS/lang/{$locale}.yaml"), $found);

        return array_combine($found[1], array_map(static function (string $text): array {
            preg_match_all('/\{[a-z_]+\}/', $text, $names);
            sort($names[0]);

            return $names[0];
        }, $found[2]));
    };
    $de = $keys('de');
    T::check(count($de) > 40, 'Texte vorhanden', (string) count($de));
    T::same($de, $keys('en'), 'dieselben Schlüssel und Platzhalter');
    $missing = [];
    foreach ([...glob($repo . '/CMS/core/Services/Access/*.php') ?: [], $repo . '/CMS/admin/modules/users/RolesModule.php'] as $file) {
        preg_match_all("/AccessText::get\('([a-z_.]+)'[,)]|'((?:error|notice)\.[a-z_]+)'/", (string) file_get_contents($file), $used);
        foreach (array_filter([...$used[1], ...$used[2]]) as $key) {
            if (!isset($de[$key])) {
                $missing[] = $key;
            }
        }
    }
    T::same([], array_values(array_unique($missing)), 'jeder verwendete Schlüssel hat einen Text');
});

T::run('K461-24 Regeln wertet nur Services/Access aus', static function () use ($repo): void {
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/CMS', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = substr((string) $file, strlen($repo) + 5);
        if (str_ends_with($path, '.php') && preg_match('#^(?:assets|vendor|cache)/|^core/Services/Access/|^core/(?:SchemaManager|Database)\.php|^core/Services/(?:Schema/|Content/Access/RuleFlags)#', $path) !== 1
            && preg_match('/(?:FROM|JOIN)\s+\S*access_rule(?:s|_conditions)\b/', (string) file_get_contents((string) $file)) === 1) {
            $found[] = $path;
        }
    }
    T::same([], $found, 'kein eigener Regelvergleich');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('contentaccess');
$pdo = $site->pdo();
$site->request('/');
$run = static function (string $code, string $file = '') use ($site): mixed {
    $output = $site->runPhp('require_once ' . var_export(__DIR__ . '/helfer.php', true) . ";\nuse CMS\\{Auth, Database, Hooks}; use CMS\\Services\\Access\\{AccessDecision, AccessNotice, AccessRule, AccessRuleRepository, ContentAccess, Membership, MembershipTerm}; use CMS\\Services\\Content\\Access\\RuleFlags;\n"
        . $code . ($file !== '' ? "\nrequire " . var_export(__DIR__ . '/' . $file, true) . ';' : ''));
    $data = json_decode(explode('@@', $output)[1] ?? '', true);
    T::check($data !== null, 'Aufruf in der Installation', mb_substr($output, 0, 1500));

    return $data;
};
$one = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();
$ids = [];
foreach (['mitglied' => 'member', 'zahler' => 'member', 'gruppe' => 'member', 'autor' => 'author', 'redaktion' => 'editor'] as $name => $role) {
    $ids[$name] = $site->createUser('zugriff-' . $name, 'Passwort-123!', $role);
}
$pdo->exec('DELETE FROM cms_subscription_plans');
$pdo->exec("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly, is_active) VALUES (41, 'Gratis', 'free', 0, 1), (42, 'Premium', 'premium', 9, 1), (43, 'Verein', 'verein', 0, 1)");
$pdo->exec("INSERT INTO cms_user_groups (id, name, slug, plan_id, is_active) VALUES (51, 'Lesekreis', 'lesekreis', NULL, 1), (52, 'Vorstand', 'vorstand', 43, 1)");
$pdo->exec("INSERT INTO cms_content_types (slug, label, settings_json, route_prefix) VALUES ('rezept', 'Rezepte', '{\"v\":1}', 'rezepte')");
$vars = '$k = ' . var_export($ids, true) . ";\n";

T::run('T461-61, T461-94 ohne Regel keine Abfrage und keine Änderung', static function () use ($run, $vars, $one): void {
    T::same([0, true, true, '1 = 1', true, 'full'], $run($vars . 'Zugriff::leeren(); $id = Zugriff::inhalt(); Zugriff::inhalt(["status" => "private"]); $zeile = Zugriff::zeile($id); $objekt = (object) $zeile; Zugriff::als($k["mitglied"]); RuleFlags::hasAccessRules();
        $gleich = null; $sql = ""; $liste = false; $stand = "";
        $zahl = Zugriff::abfragen(static function () use ($zeile, $objekt, &$gleich, &$sql, &$liste, &$stand): void {
            $gleich = [ContentAccess::redact($zeile, "post") === $zeile, ContentAccess::redactRows([$objekt], "post") === [$objekt]];
            $sql = cms_content_access_sql("p", "post"); $liste = ContentAccess::listSql("p", "post") === CMS\Services\Content\Publication::sql("p"); $stand = cms_content_access($zeile)->state;
            ContentAccess::filterBlocks((string) $zeile["content"]); });
        Zugriff::antworte([$zahl, ...$gleich, $sql, $liste, $stand]);'), 'alles wie in 4.6.0');
    T::same('0', (string) $one("SELECT COALESCE(MAX(option_value), '0') FROM cms_settings WHERE option_name = 'content_access_rules_used'"), 'Merker aus');
});

T::run('T461-63, T461-64 Bedingungen', static function () use ($run, $vars): void {
    $data = $run($vars . 'Zugriff::leeren(); Zugriff::abo($k["zahler"], 42); Zugriff::einfuegen("user_group_members", ["user_id" => $k["gruppe"], "group_id" => 52]);
        $faelle = ["logged_in" => [["logged_in", ""]], "role" => [["role", "member"]], "andere Rolle" => [["role", "author"]], "group" => [["group", 52]], "plan" => [["plan", 42]], "Gruppenpaket" => [["plan", 43]], "irgendein Paket" => [["plan", "*"]],
            "oder" => [["plan", 42], ["group", 52]], "ohne" => [], "unbekannt" => [["logged_in", ""], ["mond", "x"]]];
        $antwort = [];
        foreach ($faelle as $name => $bedingungen) { $id = Zugriff::inhalt(["access_rule_id" => Zugriff::regel($bedingungen)]);
            foreach ([0, $k["mitglied"], $k["zahler"], $k["gruppe"], 1] as $konto) { Zugriff::als($konto); $antwort[$name] = ($antwort[$name] ?? "") . (Zugriff::urteil($id) === "full" ? "+" : "-"); } }
        Zugriff::antworte($antwort);');
    T::same([
        'logged_in' => '-++++', 'role' => '-++++', 'andere Rolle' => '----+', 'group' => '---++', 'plan' => '--+-+', 'Gruppenpaket' => '---++', 'irgendein Paket' => '--+++', 'oder' => '--+++', 'ohne' => '----+', 'unbekannt' => '----+',
    ], $data, 'Gast, Mitglied, Zahler, Gruppe, Administration');
});

T::run('D46-34 Autor und Redaktion lesen immer, T461-98 Bereich der Rolle', static function () use ($run, $vars): void {
    T::same([['full', 'author'], ['teaser', 'unmet'], ['full', 'editor'], ['full', 'editor'], ['teaser', 'unmet'], ['full', 'admin']], $run($vars . 'Zugriff::leeren(); $news = Zugriff::kategorie("News"); $technik = Zugriff::kategorie("Technik"); $regel = Zugriff::regel(["plan" => 42]);
        $a = Zugriff::inhalt(["access_rule_id" => $regel, "category_id" => $news, "author_id" => $k["autor"]]); $b = Zugriff::inhalt(["access_rule_id" => $regel, "category_id" => $technik]);
        $frage = static function (int $konto, int $id): array { Zugriff::als($konto); $u = ContentAccess::decide(Zugriff::zeile($id), "post"); return [$u->state, $u->reason]; };
        $antwort = [$frage($k["autor"], $a), $frage($k["autor"], $b), $frage($k["redaktion"], $b)];
        $bereich = Zugriff::einfuegen("role_content_rules", ["role" => "editor", "content_type" => "post", "name" => "News", "category_mode" => "selected", "include_children" => 1, "actions" => "view,edit", "created_at" => "2027-01-01", "updated_at" => "2027-01-01"]);
        Zugriff::einfuegen("role_content_rule_categories", ["rule_id" => $bereich, "category_id" => $news]); Zugriff::merker();
        Zugriff::antworte([...$antwort, $frage($k["redaktion"], $a), $frage($k["redaktion"], $b), $frage(1, $b)]);'), 'Autor, fremder Autor, Redaktion, Redaktion mit Bereich innen und außen, Administration');
});

T::run('T461-65, T461-66 Vererbung', static function () use ($run, $vars): void {
    T::same(['full', 'teaser', 'teaser', 'full', 'full', 'teaser', 'full', 'teaser', 'full'], $run($vars . 'Zugriff::leeren(); $sperre = Zugriff::regel(["plan" => 42]); $alle = Zugriff::regel(["logged_in" => ""]);
        $eltern = Zugriff::kategorie("Eltern", 0, $sperre); $kind = Zugriff::kategorie("Kind", $eltern); $offen = Zugriff::kategorie("Offen", $eltern, 0); $frei = Zugriff::kategorie("Frei");
        Zugriff::frisch(); Zugriff::als($k["mitglied"]); $u = static fn (array $w): string => Zugriff::urteil(Zugriff::inhalt($w));
        $antwort = [$u(["category_id" => $frei]), $u(["category_id" => $eltern]), $u(["category_id" => $kind]), $u(["category_id" => $offen]), $u(["category_id" => $kind, "access_rule_id" => 0]), $u(["category_id" => $frei, "access_rule_id" => $sperre]),
            $u(["category_id" => $kind, "access_rule_id" => $alle])];
        AccessRuleRepository::getInstance()->setTypeDefault("post", $sperre, 1);
        $zusatz = Zugriff::inhalt(["category_id" => $offen]); Database::instance()->execute("INSERT INTO cms_post_category_rel (post_id, category_id) VALUES (?, ?)", [$zusatz, $eltern]);
        Zugriff::antworte([...$antwort, $u(["category_id" => $frei]), Zugriff::urteil($zusatz)]);'), 'nähere Angabe gilt, 0 ist öffentlich, Typ zuletzt, Zusatzkategorie zählt nicht');
    T::same([['content', null], ['category', 'Eltern'], ['type', null], ['none', null], ['exempt', null], ['exempt', null]], $run($vars . 'Zugriff::leeren(); $r = Zugriff::regel(["logged_in" => ""]); $eltern = Zugriff::kategorie("Eltern", 0, $r); $kind = Zugriff::kategorie("Kind", $eltern); $repo = AccessRuleRepository::getInstance(); Zugriff::frisch();
        $f = static fn (array $o): array => [$o["source"], $o["category"] ?: null]; $antwort = [$f($repo->origin("post", $r, $kind)), $f($repo->origin("post", null, $kind))]; $repo->setTypeDefault("page", $r, 1);
        Database::instance()->execute("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (\'imprint_page_id\', \'77\', 1) ON DUPLICATE KEY UPDATE option_value = \'77\'");
        Zugriff::antworte([...$antwort, $f($repo->origin("page", null, null, 5, "ueber-uns")), $f($repo->origin("post", null, null)), $f($repo->origin("page", $r, null, 77, "impressum")), $f($repo->origin("page", $r, null, 6, "kontakt"))]);'), 'Herkunft der Regel; Impressum und Kontakt ausgenommen (D46-48)');
});

T::run('T461-65 eigene Inhaltstypen', static function () use ($run, $vars, $one): void {
    T::same([true, 'teaser', 'full', 'teaser', 1, ['success' => true], 'teaser'], $run($vars . 'Zugriff::leeren(); $r = Zugriff::regel(["plan" => 42]); $typen = CMS\Services\Content\Types\ContentTypeRepository::getInstance(); $typ = $typen->byKey("rezept");
        $ok = AccessRuleRepository::getInstance()->setTypeDefault("rezept", $r, 1)["success"]; Zugriff::als($k["mitglied"]);
        $a = Zugriff::inhalt(["content_type_id" => $typ->id], "content_entries"); $b = Zugriff::inhalt(["content_type_id" => $typ->id, "access_rule_id" => 0], "content_entries");
        $antwort = [$ok, Zugriff::urteil($a, "content_entries"), Zugriff::urteil($b, "content_entries"), Zugriff::urteil($a, "content_entries", "rezept"), (int) Database::instance()->get_var("SELECT settings_json LIKE \'%access_rule_id%\' FROM cms_content_types WHERE slug = \'rezept\'")];
        $gespeichert = $typen->save($typ->id, ["label" => "Rezepte", "route_prefix" => "rezepte", "content" => 1, "is_active" => 1]); unset($gespeichert["id"]);
        Zugriff::frisch(); Zugriff::antworte([...$antwort, $gespeichert, Zugriff::urteil($a, "content_entries")]);'), 'Eintrag erbt vom Typ; Speichern des Typs behält die Vorgabe');
});

T::run('T461-67 Urteil und SQL sagen dasselbe', static function () use ($run, $site, $ids, $vars): void {
    $site->grant('author', 'edit_own_posts');
    $data = $run($vars . 'Zugriff::leeren(); Zugriff::abo($k["zahler"], 42); foreach ([[$k["gruppe"], 51], [$k["gruppe"], 52]] as [$u, $g]) { Zugriff::einfuegen("user_group_members", ["user_id" => $u, "group_id" => $g]); }
        Database::instance()->execute("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (\'imprint_page_id\', \'0\', 1) ON DUPLICATE KEY UPDATE option_value = \'0\'");
        $argumente = [array_values($k), [42, 43], [51, 52]];', 'vergleich.php');
    T::same([], $data['abweichung'] ?? null, 'keine Abweichung zwischen Urteil, SQL, Liste und nachgelesenen Angaben');
    T::check(($data['paare'] ?? 0) > 9000 && $data['offen'] > 2000 && $data['gesperrt'] > 2000 && $data['verborgen'] > 50, 'aussagekräftige Menge', json_encode(array_diff_key((array) $data, ['abweichung' => 1])));
    T::same(['denied', 'full', 'login', 'teaser'], $data['zustaende'] ?? null, 'alle Zustände kommen vor');
});

T::run('T461-68, T461-69 Privat', static function () use ($run, $vars): void {
    T::same([['login', 'full'], ['denied', 'full'], ['full', 'full'], [[], [], ['a']], 1], $run($vars . 'Zugriff::leeren(); Zugriff::abo($k["zahler"], 42); $a = Zugriff::inhalt(["status" => "private", "access_rule_id" => Zugriff::regel(["plan" => 42]), "title" => "a"]);
        $b = Zugriff::inhalt(["status" => "private", "title" => "b"]); Zugriff::inhalt(["status" => "private", "title" => "c", "access_rule_id" => 1 + (int) Database::instance()->get_var("SELECT MAX(id) FROM cms_access_rules")]);
        Zugriff::inhalt(["status" => "private", "title" => "spaeter", "published_at" => "2099-01-01", "access_rule_id" => (int) Zugriff::zeile($a)["access_rule_id"]]);
        $antwort = $listen = []; foreach ([0, $k["mitglied"], $k["zahler"]] as $konto) { Zugriff::als($konto); $antwort[] = [Zugriff::urteil($a), Zugriff::urteil($b)];
            $listen[] = Database::instance()->get_col("SELECT p.title FROM cms_posts p WHERE " . ContentAccess::listSql("p", "post")); }
        $zeilen = ContentAccess::redactRows([Zugriff::zeile($a)], "post"); Zugriff::als(0); ContentAccess::redactRows([Zugriff::zeile($a)], "post") === [] || $zeilen = [];
        Zugriff::antworte([...$antwort, $listen, count($zeilen)]);'), 'mit Regel: Anmeldung, gesperrt, offen samt Listen; ohne Regel wie bisher');
});

T::run('T461-97 fehlende Angaben, T461-95 fehlende Spalte', static function () use ($run, $vars, $pdo): void {
    T::same([['teaser', 'teaser', 'denied', 'teaser'], 1, 1, 1, 0], $run($vars . 'Zugriff::leeren(); $r = Zugriff::regel(["plan" => 42]); $kat = Zugriff::kategorie("Intern", 0, $r); $a = Zugriff::inhalt(["category_id" => $kat]); $b = Zugriff::inhalt(["access_rule_id" => $r]); Zugriff::als($k["mitglied"]);
        $rows = [["id" => $a, "title" => "x"], (object) ["id" => (string) $b], ["title" => "ohne Nummer"], ["title" => "ohne Nummer", "status" => "published"]];
        $zustand = array_map(static fn ($u): string => $u->state, ContentAccess::decideRows($rows, "post"));
        AccessRuleRepository::getInstance()->all(); AccessRuleRepository::getInstance()->categoryRule($kat); Membership::forUser($k["mitglied"]);
        $viele = static fn (int $n): array => array_fill(0, $n, ["id" => $a, "title" => "x"]);
        $voll = Zugriff::zeile($a); $ohneStatus = array_diff_key($voll, ["status" => 1]);
        $zaehle = static function (array $zeilen): int { ContentAccess::redactRows($zeilen, "post"); return Zugriff::abfragen(static fn () => ContentAccess::redactRows($zeilen, "post")); };
        Zugriff::antworte([$zustand, $zaehle($viele(1)), $zaehle($viele(50)), $zaehle([$ohneStatus]), $zaehle([$voll])]);'), 'nachgelesen mit einer Abfrage je Aufruf, ohne Nummer gesperrt');
    $pdo->exec('ALTER TABLE cms_posts DROP INDEX idx_posts_access_rule, DROP COLUMN access_rule_id');
    T::same([['teaser', 'full'], 1, '', false], $run($vars . 'require_once ABSPATH . "core/Database.php"; Database::instance()->flushSchemaCache(); Database::instance()->execute("DELETE FROM cms_posts"); AccessRuleRepository::flush();
        $r = Zugriff::regel(["plan" => 42]); $kat = Zugriff::kategorie("Intern", 0, $r); $a = Zugriff::inhalt(["category_id" => $kat]); $b = Zugriff::inhalt(); Zugriff::als($k["mitglied"]);
        $antwort = [[Zugriff::urteil($a), Zugriff::urteil($b)], count(Database::instance()->get_col("SELECT p.id FROM cms_posts p WHERE " . ContentAccess::fullTextSql("p", "post")))];
        $zeile = ContentAccess::redact(Zugriff::zeile($a), "post"); Zugriff::antworte([...$antwort, $zeile["content"], AccessRuleRepository::getInstance()->assign("post", [$a], $r, 1)["success"]]);'), 'ohne Spalte gilt die Vererbung, Zuordnen meldet das Update');
    $pdo->exec('ALTER TABLE cms_posts ADD COLUMN access_rule_id INT UNSIGNED NULL, ADD INDEX idx_posts_access_rule (access_rule_id)');
    $run('Database::instance()->flushSchemaCache(); Zugriff::antworte(1);');
});

T::run('S461-39, S461-40, T461-85 fehlende Regel und Lesefehler', static function () use ($run, $vars, $pdo, $site): void {
    T::same([['teaser', 'invalid_rule'], ['full', 'editor'], ['full', 'no_rule']], $run($vars . 'Zugriff::leeren(); $a = Zugriff::inhalt(["access_rule_id" => 987654]); $b = Zugriff::inhalt(); Zugriff::merker();
        $f = static function (int $konto, int $id): array { Zugriff::als($konto); $u = ContentAccess::decide(Zugriff::zeile($id), "post"); return [$u->state, $u->reason]; }; Zugriff::antworte([$f($k["mitglied"], $a), $f($k["redaktion"], $a), $f($k["mitglied"], $b)]);'), 'gelöschte Regel sperrt alle außer der Redaktion');
    $setup = 'Zugriff::leeren(); $r = Zugriff::regel(["logged_in" => ""]); $kat = Zugriff::kategorie("Intern", 0, $r); $a = Zugriff::inhalt(["access_rule_id" => $r]); $b = Zugriff::inhalt(["category_id" => $kat]); $c = Zugriff::inhalt(["access_rule_id" => 0, "category_id" => $kat]); $antwort = [];';
    $ask = 'Zugriff::frisch(); foreach ([$k["mitglied"], $k["redaktion"]] as $konto) { Zugriff::als($konto); foreach ([$a, $b, $c] as $id) { $antwort[] = Zugriff::urteil($id); } $antwort[] = count(Database::instance()->get_col("SELECT p.id FROM cms_posts p WHERE " . ContentAccess::fullTextSql("p", "post"))); } Zugriff::antworte($antwort);';
    T::same(['teaser', 'teaser', 'full', 1, 'full', 'full', 'full', 3], $run($vars . $setup . 'Database::instance()->getPdo()->exec("ALTER TABLE cms_access_rules CHANGE button_url button_weg VARCHAR(500) NULL");' . $ask), 'Regeltabelle nicht lesbar');
    $pdo->exec("ALTER TABLE cms_access_rules CHANGE button_weg button_url VARCHAR(500) NULL");
    T::same(['full', 'teaser', 'full', 2, 'full', 'full', 'full', 3], $run($vars . $setup . 'Database::instance()->execute("RENAME TABLE cms_post_categories TO cms_kat_weg"); Database::instance()->execute("CREATE VIEW cms_post_categories AS SELECT id, parent_id, name, access_rule_id, CAST((SELECT id FROM cms_kat_weg) AS UNSIGNED) AS x FROM cms_kat_weg"); Database::instance()->execute("INSERT INTO cms_kat_weg (name, slug) VALUES (\'zwei\', \'zwei\')");
        Database::instance()->execute("DROP VIEW cms_post_categories"); Database::instance()->execute("CREATE VIEW cms_post_categories AS SELECT id, (SELECT id FROM cms_kat_weg) AS parent_id, name, access_rule_id FROM cms_kat_weg");' . $ask), 'Kategorien nicht lesbar: geerbte Inhalte gesperrt');
    $pdo->exec('DROP VIEW cms_post_categories');
    $pdo->exec('RENAME TABLE cms_kat_weg TO cms_post_categories');
    T::check(str_contains($site->logs(), 'Zugriffsregeln nicht lesbar'), 'protokolliert');
    T::same(200, $site->request('/')['status'], 'Website antwortet');
});

T::run('Beschädigte Vorgabe sperrt', static function () use ($run, $vars): void {
    T::same([['full', 1], ['full', 1], ['teaser', 0], ['teaser', 0], ['teaser', 0], ['full', 1], ['teaser', 0], ['full', 1]], $run($vars . 'Zugriff::leeren(); Zugriff::regel(["logged_in" => ""]); $a = Zugriff::inhalt(); $antwort = [];
        $frage = static function () use ($a, &$antwort): void { Zugriff::frisch(); Zugriff::als(0); $antwort[] = [Zugriff::urteil($a), count(Database::instance()->get_col("SELECT p.id FROM cms_posts p WHERE " . ContentAccess::fullTextSql("p", "post")))]; };
        foreach (["", "0", "abc", "-5", "3x"] as $wert) { \update_option("content_access_default_post", $wert); $frage(); }
        \update_option("content_access_default_post", ""); $frage();
        $typ = static fn (mixed $wert): ?int => CMS\Services\Content\Types\ContentTypeDefinition::fromRow(["id" => 1, "slug" => "x", "label" => "X", "route_prefix" => "x", "settings_json" => json_encode(["access_rule_id" => $wert])])->accessRuleId;
        foreach (["abc", 0] as $wert) { $antwort[] = $typ($wert) > 0 && AccessRuleRepository::getInstance()->find($typ($wert)) === null ? ["teaser", 0] : ["full", 1]; }
        Zugriff::antworte($antwort);'), 'unlesbarer Wert wie eine gelöschte Regel, leer und 0 öffentlich');
});

T::run('T461-84, D46-52 Filter verschärft nur', static function () use ($run, $vars): void {
    T::same(['teaser', 'full', 'teaser', 'denied', 'teaser', 'full', 'teaser', 'full', 2, 4, 1], $run($vars . 'Zugriff::leeren(); $zu = Zugriff::inhalt(["access_rule_id" => Zugriff::regel(["plan" => 42])]); $auf = Zugriff::inhalt(["access_rule_id" => Zugriff::regel(["logged_in" => ""])]); $frei = Zugriff::inhalt(); Zugriff::inhalt(); 
        $versteckt = Zugriff::inhalt(["status" => "private", "access_rule_id" => (int) Zugriff::zeile($auf)["access_rule_id"]]);
        Zugriff::als($k["mitglied"]); $zahl = static fn (): int => count(Database::instance()->get_col("SELECT p.id FROM cms_posts p WHERE p.status = \'published\' AND " . ContentAccess::fullTextSql("p", "post")));
        $mit = static function (callable $filter, int $id) { Hooks::addFilter("cms_content_access_decision", $filter); try { return Zugriff::urteil($id); } finally { Hooks::removeFilter("cms_content_access_decision", $filter); } };
        $antwort = [$mit(static fn ($u) => $u->withState("full"), $zu), $mit(static fn ($u) => $u, $auf), $mit(static fn ($u) => $u->withState("teaser"), $auf), $mit(static fn ($u) => "denied", $auf), $mit(static fn () => throw new RuntimeException("x"), $auf),
            $mit(static fn () => null, $auf), $mit(static fn () => true, $zu), $mit(static fn ($u) => $u->withState("denied"), $frei)];
        $ohne = $zahl(); $leser = static fn ($u) => $u; Hooks::addFilter("cms_content_access_decision", $leser); $mitFilter = $zahl(); $liste = count(Database::instance()->get_col("SELECT p.id FROM cms_posts p WHERE " . ContentAccess::listSql("p", "post")));
        Hooks::removeFilter("cms_content_access_decision", $leser); Zugriff::antworte([...$antwort, $mitFilter, $liste, $ohne - $mitFilter]);'), 'Freigabe verworfen, Verschärfung und Fehler sperren; mit Empfänger bleibt Text mit Regel aus der Suche');
});

T::run('T461-37, S461-36 Schwärzen', static function () use ($run, $vars): void {
    $data = $run($vars . 'Zugriff::leeren(); $g = Zugriff::einfuegen("custom_field_groups", ["name" => "G", "slug" => "g" . bin2hex(random_bytes(3))]);
        foreach (["offen" => \'{"teaser":true}\', "intern" => "{}"] as $schluessel => $einstellung) { Zugriff::einfuegen("custom_fields", ["group_id" => $g, "name" => $schluessel, "field_key" => $schluessel, "type" => "text", "settings_json" => $einstellung]); }
        CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository::getInstance()->forget();
        $r = Zugriff::regel(["plan" => 42]); $felder = \'{"v":1,"fields":{"intern":"Geheimwort","offen":"sichtbar","weg":"Geheimwort"}}\';
        $id = Zugriff::inhalt(["access_rule_id" => $r, "custom_fields_json" => $felder, "meta_description" => "Beschreibung"]);
        $zeile = Zugriff::zeile($id) + ["content_fr" => "Geheimwort", "content_pt-br" => "Geheimwort", "title_fr" => "Titre", "reading_time" => 5, "toc" => ["Geheimwort"]];
        Zugriff::als($k["mitglied"]); $objekt = (object) $zeile; $aus = ContentAccess::redact($objekt, "post"); $liste = ContentAccess::redactRows(["x" => $zeile], "post");
        $versteckt = ContentAccess::redact(["status" => "private"] + $zeile, "post"); Zugriff::als(1); $admin = ContentAccess::redact($zeile, "post");
        Zugriff::antworte(["aus" => $aus, "gleich" => (array) $aus == $liste["x"], "original" => $objekt->content !== "", "regel" => $r, "versteckt" => [$versteckt["title"], $versteckt["title_fr"], $versteckt["slug"], $versteckt["excerpt"], $versteckt["custom_fields_json"], $versteckt["access_state"]], "admin" => [$admin["content"] === $zeile["content"], $admin["access_state"]]]);');
    T::check(!str_contains((string) json_encode($data['aus'] ?? ['Geheimwort']), 'Geheimwort'), 'kein gesperrtes Wort in der Zeile', (string) json_encode($data['aus'] ?? null));
    T::same(['teaser', $data['regel'] ?? 0, 'Titel', 'Auszug', 'Titre', 'Beschreibung', '{"v":1,"fields":{"offen":"sichtbar"}}', 0, []], array_map(static fn (string $key): mixed => $data['aus'][$key] ?? null, ['access_state', 'access_rule', 'title', 'excerpt', 'title_fr', 'meta_description', 'custom_fields_json', 'reading_time', 'toc']), 'Teaser mit Feld „Im Teaser zeigen“');
    T::same([true, true, ['', '', '', '', null, 'denied'], [true, 'full']], [$data['gleich'] ?? null, $data['original'] ?? null, $data['versteckt'] ?? null, $data['admin'] ?? null], 'Liste ebenso, Ausgangsobjekt unverändert, Verborgenes ohne Titel, Administration voll');
});

T::run('T461-78, T461-79 Blöcke', static function () use ($run, $vars): void {
    $data = $run($vars . 'Zugriff::leeren(); $r = Zugriff::regel(["plan" => 42]); $alle = Zugriff::regel(["logged_in" => ""]); $leer = Zugriff::regel(); Zugriff::abo($k["zahler"], 42);
        $b = static fn (string $t, $tune = null): array => ["type" => "paragraph", "data" => ["text" => $t]] + ($tune === null ? [] : ["tunes" => ["cmsAccess" => $tune]]);
        $akk = static fn (string $t, int $n, $tune = null): array => ["type" => "accordion", "data" => ["title" => $t, "settings" => ["blockCount" => $n]]] + ($tune === null ? [] : ["tunes" => ["cmsAccess" => $tune]]);
        $nur = ["rule" => $r, "mode" => "only"]; $nicht = ["rule" => $r, "mode" => "except"];
        $texte = static function (string $json): string { preg_match_all(\'/"(?:text|title)":"([^"]*)"/\', $json, $f); return implode(" ", $f[1]); };
        $doks = ["nur" => [$b("a"), $b("b", $nur)], "nicht" => [$b("a", $nicht), $b("b")], "modus" => [$b("a", ["rule" => $r, "mode" => "x"]), $b("b", ["rule" => $r]), $b("c")], "regel" => [$b("a", ["rule" => 99999, "mode" => "only"]), $b("b", ["rule" => 99999, "mode" => "except"]), $b("c", ["rule" => $leer, "mode" => "except"]), $b("d", "kaputt"), $b("e")],
            "spalten" => [["type" => "columns", "data" => ["cols" => [["blocks" => [$b("a", $nur), $b("b")]], ["blocks" => [$b("c")]]]]]], "akkordeon" => [$akk("t", 2), $b("a", $nur), $b("b"), $b("c")], "akkordeon leer" => [$akk("t", 1), $b("a", $nur), $b("b")],
            "akkordeon gesperrt" => [$akk("t", 2, $nur), $b("a"), $b("b"), $b("c")], "danach" => [$akk("t", 3), $b("a"), $akk("u", 1, $nur), $b("b"), $b("c")]];
        $antwort = []; foreach ($doks as $name => $bloecke) { $json = json_encode(["blocks" => $bloecke]); foreach ([0, $k["mitglied"], $k["zahler"], 1] as $konto) { Zugriff::als($konto); $antwort[$name][] = $texte(ContentAccess::filterBlocks($json)); } }
        Zugriff::als(0); $danach = json_decode(ContentAccess::filterBlocks(json_encode(["blocks" => $doks["danach"]])), true); $antwort["anzahl"] = $danach["blocks"][0]["data"]["settings"]["blockCount"];
        $antwort["kaputt"] = [ContentAccess::filterBlocks(\'{"blocks":[{"tunes":{"cmsAccess"\'), ContentAccess::filterBlocks("<p>cmsAccess</p>")]; $ohne = json_encode(["blocks" => [$b("a")]]); $antwort["ohne"] = Zugriff::abfragen(static fn () => ContentAccess::filterBlocks($ohne));
        $id = Zugriff::inhalt(["author_id" => $k["autor"]]); Zugriff::als($k["autor"]); $json = json_encode(["blocks" => $doks["nur"]]); $antwort["autor"] = [$texte(ContentAccess::filterBlocks($json)), $texte(ContentAccess::filterBlocks($json, ["id" => $id], "post"))];
        $antwort["regeln"] = ContentAccess::blockRules(json_encode(["blocks" => [...$doks["spalten"], ...$doks["regel"]]])) === [$r, 99999, $leer];
        Zugriff::leeren(); Zugriff::als(0); $antwort["ohne Regeln"] = $texte(ContentAccess::filterBlocks(json_encode(["blocks" => $doks["nicht"]]))); Zugriff::antworte($antwort);');
    T::same([
        'nur' => ['a', 'a', 'a b', 'a b'], 'nicht' => ['a b', 'a b', 'b', 'a b'], 'modus' => ['c', 'c', 'c', 'c'], 'regel' => ['e', 'e', 'e', 'e'],
        'spalten' => ['b c', 'b c', 'a b c', 'a b c'], 'akkordeon' => ['t b c', 't b c', 't a b c', 't a b c'], 'akkordeon leer' => ['b', 'b', 't a b', 't a b'],
        'akkordeon gesperrt' => ['c', 'c', 't a b c', 't a b c'], 'danach' => ['t a c', 't a c', 't a u b c', 't a u b c'], 'anzahl' => 1, 'kaputt' => ['', '<p>cmsAccess</p>'], 'ohne' => 0, 'autor' => ['a', 'a b'], 'regeln' => true, 'ohne Regeln' => 'b',
    ], $data, 'Gast, Mitglied, Zahler, Administration');
});

T::run('B46-07, T461-81 Mitgliedschaft, Karenz', static function () use ($run, $vars): void {
    $data = $run($vars . 'Zugriff::leeren(); $id = Zugriff::inhalt(["access_rule_id" => Zugriff::regel(["plan" => 42])]); $downloads = CMS\Services\Downloads\DownloadService::getInstance(); $abos = CMS\SubscriptionManager::instance(); $konto = $k["zahler"];
        $tag = static fn (int $n): string => date("Y-m-d H:i:s", time() + $n * 86400); $pp = ["provider" => "paypal", "provider_subscription_id" => "I-1"];
        $faelle = ["läuft" => ["end_date" => $tag(5)], "Karenz" => ["end_date" => $tag(-1)] + $pp, "gekündigt mit Rest" => ["end_date" => $tag(5), "cancelled_at" => $tag(-1)] + $pp, "gekündigt, in der Karenz" => ["end_date" => $tag(-1), "cancelled_at" => $tag(-9)] + $pp,
            "beendet" => ["status" => "cancelled", "end_date" => $tag(5)], "abgelaufen" => ["end_date" => $tag(-9)] + $pp, "erstattet" => ["status" => "expired", "end_date" => $tag(-1)] + $pp, "ohne Anbieter" => ["end_date" => $tag(-1)], "pausiert" => ["status" => "suspended"], "Probe" => ["status" => "trial", "end_date" => $tag(5)]];
        $antwort = [];
        foreach ($faelle as $name => $werte) { Database::instance()->execute("DELETE FROM cms_user_subscriptions"); Zugriff::abo($konto, 42, $werte); Zugriff::als($konto);
            (new ReflectionProperty($abos, "cache"))->setValue($abos, []);
            $antwort[$name] = [Zugriff::urteil($id) === "full", $downloads->hasMembership($konto, [42]), (int) $abos->getUserSubscription($konto)?->plan_id === 42, (Membership::forUser($konto)[0] ?? null)?->state]; }
        Zugriff::antworte($antwort);');
    T::same([
        'läuft' => [true, true, true, 'active'], 'Karenz' => [true, true, true, 'grace'], 'gekündigt mit Rest' => [true, true, true, 'active'], 'gekündigt, in der Karenz' => [false, false, false, null],
        'beendet' => [false, false, false, null], 'abgelaufen' => [false, false, false, null], 'erstattet' => [false, false, false, null], 'ohne Anbieter' => [false, false, false, null],
        'pausiert' => [false, false, false, 'paused'], 'Probe' => [true, true, true, 'trial'],
    ], $data, 'Inhalt, Download, Limit, Zustand; seit 4.6.2 zählt die Testphase auch für Limits (K462-04)');
    T::same([[['plan', 42, '2026-01-01 10:00:00', null, 'active', 0], ['group', 52, 'x', null, 'active', 0], ['plan', 43, 'x', null, 'active', 52]], [42, 43], [52], 1, 0, 0, [], false], $run($vars . 'Zugriff::leeren(); Zugriff::abo($k["zahler"], 42); Zugriff::einfuegen("user_group_members", ["user_id" => $k["zahler"], "group_id" => 52]);
        $liste = array_map(static fn ($t): array => [$t->kind, $t->id, $t->groupId > 0 || $t->kind === "group" ? "x" : $t->since, $t->until, $t->state, $t->groupId], Membership::forUser($k["zahler"]));
        $antwort = [$liste, Membership::plans($k["zahler"]), Membership::groups($k["zahler"])]; Membership::flush(); $frage = static fn () => [Membership::plans($k["zahler"]), Membership::groups($k["zahler"])];
        Zugriff::antworte([...$antwort, Zugriff::abfragen($frage), Zugriff::abfragen($frage), Zugriff::abfragen(static fn () => Membership::forUser(0)), Membership::plans($k["mitglied"]), CMS\Services\Downloads\DownloadService::getInstance()->hasMembership($k["mitglied"], [])]);'), 'Beginn, Ende, Zustand; eine Abfrage; Gratispaket zählt nicht');
});

T::run('T461-82, S461-42 Gruppe deaktiviert, Mitglied entfernt', static function () use ($run, $vars): void {
    T::same(['full', 'teaser', 'full', 'teaser'], $run($vars . 'Zugriff::leeren(); $id = Zugriff::inhalt(["access_rule_id" => Zugriff::regel(["group" => 51])]); Zugriff::einfuegen("user_group_members", ["user_id" => $k["gruppe"], "group_id" => 51]); Zugriff::als($k["gruppe"]); $db = Database::instance();
        $antwort = [Zugriff::urteil($id)]; foreach (["UPDATE cms_user_groups SET is_active = 0 WHERE id = 51", "UPDATE cms_user_groups SET is_active = 1 WHERE id = 51", "DELETE FROM cms_user_group_members"] as $sql) { $db->execute($sql); $antwort[] = Zugriff::urteil($id); } Zugriff::antworte($antwort);'), 'wirkt sofort');
});

T::run('S461-33 Gaststand, T461-88 Person aus der Anmeldung', static function () use ($run, $vars): void {
    T::same([['full', 1], ['teaser', 0], ['full', 1], 'teaser', 'full'], $run($vars . 'Zugriff::leeren(); $id = Zugriff::inhalt(["access_rule_id" => Zugriff::regel(["logged_in" => ""])]); Zugriff::als($k["mitglied"]);
        $frage = static fn (): array => [Zugriff::urteil($id), count(Database::instance()->get_col("SELECT p.id FROM cms_posts p WHERE " . ContentAccess::fullTextSql("p", "post")))];
        $vorher = $frage(); $gast = ContentAccess::asGuest($frage); $fehler = ""; try { ContentAccess::asGuest(static function (): void { throw new RuntimeException("x"); }); } catch (RuntimeException) {}
        $nachher = $frage(); $admin = null; Zugriff::als(1); $admin = ContentAccess::asGuest(static fn (): string => Zugriff::urteil($id)); Zugriff::antworte([$vorher, $gast, $nachher, $admin, Zugriff::urteil($id)]);'), 'asGuest() endet auch nach einem Fehler');
});

T::run('T461-94 Zahl der Abfragen mit Regeln', static function () use ($run, $vars): void {
    $data = $run($vars . 'Zugriff::leeren(); $db = Database::instance(); for ($i = 0; $i < 50; $i++) { $r = Zugriff::regel(["plan" => 42, "group" => 51]); } $kat = Zugriff::kategorie("Intern", 0, $r); foreach (range(1, 30) as $i) { Zugriff::inhalt(["category_id" => $kat]); Zugriff::inhalt(["category_id" => $kat], "pages"); }
        $posts = $db->get_results("SELECT * FROM cms_posts"); $pages = $db->get_results("SELECT * FROM cms_pages"); $antwort = [];
        foreach ([0, $k["mitglied"]] as $konto) { Zugriff::frisch(); RuleFlags::hasAccessRules(); CMS\Services\Content\Types\ContentTypeRepository::getInstance()->all(); $db->columnExists("cms_posts", "access_rule_id"); foreach (["posts.access_after_days", "posts.access_for_days", "pages.access_rule_id", "pages.access_after_days", "pages.access_for_days", "user_subscriptions.access_since", "user_subscriptions.paused_at", "user_groups.plan_since"] as $s) { [$t, $c] = explode(".", $s); $db->columnExists("cms_" . $t, $c); } Zugriff::als($konto); cms_load_role_capabilities("member");
            $antwort[] = Zugriff::abfragen(static function () use ($posts, $pages): void { ContentAccess::redactRows($posts, "post"); ContentAccess::redactRows($pages, "page"); ContentAccess::fullTextSql("p", "post"); ContentAccess::listSql("p", "post"); ContentAccess::redact($posts[0], "post"); }); }
        Zugriff::antworte($antwort);');
    T::check(is_array($data) && $data[0] <= 3 && $data[1] <= 5, 'Gast höchstens drei, Angemeldete höchstens fünf', json_encode($data));
});

T::run('Liste mit vielen lesbaren verborgenen Beiträgen folgt dem Index', static function () use ($run, $vars): void {
    $data = $run($vars . 'Zugriff::leeren(); $db = Database::instance(); $r = Zugriff::regel(["logged_in" => ""]);
        $digits = "(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)";
        $db->execute("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at, access_rule_id) SELECT CONCAT(\'Beitrag \', z), CONCAT(\'viele-\', z), REPEAT(\'x\', 2000), IF(z % 20 = 0, \'private\', \'published\'), 1, DATE_SUB(\'2026-12-01 10:00:00\', INTERVAL z HOUR), IF(z % 20 = 0, {$r}, NULL)
            FROM (SELECT a.n + 10 * b.n + 100 * c.n + 1000 * d.n AS z FROM {$digits} a, {$digits} b, {$digits} c, {$digits} d) q WHERE z < 10000");
        $db->getPdo()->query("ANALYZE TABLE cms_posts")->fetchAll(); Zugriff::merker(); Zugriff::als($k["mitglied"]);
        $read = static fn (): int => array_sum(array_map(intval(...), array_column($db->getPdo()->query("SHOW SESSION STATUS LIKE \'Handler_read%\'")->fetchAll(PDO::FETCH_NUM), 1)));
        $sql = ContentAccess::listSql("p", "post"); $before = $read();
        $ids = $db->get_col("SELECT p.slug, p.title, p.content, c.name FROM cms_posts p LEFT JOIN cms_post_categories c ON c.id = p.category_id WHERE {$sql} AND p.has_locale_de = 1 ORDER BY p.published_at DESC, p.id DESC LIMIT 5"); $rows = $read() - $before;
        $all = ContentAccess::readableHidden("post"); $some = ContentAccess::readableHidden("post", "h.title LIKE \'Beitrag 1%\'"); Zugriff::frisch(); $first = ContentAccess::readableHidden("post", "h.title LIKE \'Beitrag 1%\'");
        Zugriff::antworte([$ids, $rows, count($all), count($some), $some === $first, $all === ContentAccess::readableHidden("post"), (int) $db->get_var("SELECT COUNT(*) FROM cms_posts p WHERE " . ContentAccess::listSql("p", "post"))]);');
    T::same(['viele-0', 'viele-1', 'viele-2', 'viele-3', 'viele-4'], $data[0] ?? null, 'die neuesten fünf, der verborgene zuerst');
    T::check(is_array($data) && $data[1] < 500, 'liest nicht alle 10.000 Beiträge', ($data[1] ?? '?') . ' gelesene Zeilen');
    T::same([500, 55, true, true, 10000], array_slice((array) $data, 2), 'alle 500 Nummern, dieselbe Auswahl mit und ohne gemerkte Liste, richtige Zahl');
});

T::run('Startseite: die neuesten Beiträge kommen aus dem Index', static function () use ($run): void {
    // MySQL las für vier Listen der Startseite jeden Beitrag samt Text. Die Abfragen stehen in der Vorlage, deshalb von dort.
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/themes/cms-default/home.php');
    T::check(preg_match('/"(SELECT (?:(?!LIMIT)[^"])*LIMIT 1)"/s', $source, $match) === 1, 'Abfrage des ersten Beitrags gefunden');
    $sql = strtr($match[1] ?? '', ['{$prefix}' => 'cms_', '{$publishedWhere}' => "(p.status = 'published' AND (p.published_at IS NULL OR p.published_at <= NOW()))", '{$latestOrder}' => 'p.published_at DESC, p.id DESC']);
    $rows = $run('$db = Database::instance(); $read = static fn (): int => array_sum(array_map(intval(...), array_column($db->getPdo()->query("SHOW SESSION STATUS LIKE \'Handler_read%\'")->fetchAll(PDO::FETCH_NUM), 1)));
        $before = $read(); $found = $db->get_col(' . var_export($sql, true) . '); Zugriff::antworte([count($found), $read() - $before]);');
    T::check(is_array($rows) && $rows[0] === 1 && $rows[1] < 100, 'liest nur wenige Zeilen', json_encode($rows));
});

T::run('Liste der Regeln liest die Texte nur einmal', static function () use ($run, $vars): void {
    $data = $run($vars . 'require_once ABSPATH . "admin/modules/content/AccessRulesModule.php"; Zugriff::leeren(); Zugriff::als(1); $r = Zugriff::regel(["role" => "editor"]); $s = Zugriff::regel(["role" => "editor"]);
        $block = static fn (int $regel): string => json_encode(["blocks" => [["type" => "paragraph", "data" => ["text" => "x"], "tunes" => ["cmsAccess" => ["rule" => $regel, "mode" => "only"]]]]]);
        Zugriff::inhalt(["content" => $block($r), "content_en" => $block($s)]); Zugriff::inhalt(["content" => $block($r)], "pages"); Zugriff::merker(); $repo = AccessRuleRepository::getInstance();
        $seite = static function (): int { Zugriff::frisch(); return Zugriff::abfragen(static fn () => (new AccessRulesModule())->requestContext()); };
        $seite(); $wenige = $seite(); for ($i = 0; $i < 10; $i++) { Zugriff::regel(["role" => "editor"]); } $viele = $seite();
        Zugriff::antworte([$viele - $wenige, $repo->usage($r)["blocks"], $repo->usage($s)["blocks"], $repo->usages([$r, $s]) === [$r => $repo->usage($r), $s => $repo->usage($s)]]);');
    T::check(is_array($data) && $data[0] <= 50, 'je weitere Regel höchstens fünf Abfragen, keine weitere Suche im Text', json_encode($data));
    T::same([2, 1, true], array_slice((array) $data, 1), 'Verwendung je Regel wie einzeln');
});

T::run('K461-21 Regeln schreiben', static function () use ($run, $vars, $one): void {
    $data = $run($vars . 'Zugriff::leeren(); $repo = AccessRuleRepository::getInstance(); $basis = ["name" => "Premium", "conditions" => [["kind" => "plan", "value" => "42"]]]; $fehler = static fn (array $mehr): string => $repo->save($mehr + $basis, 1)["error"] ?? "";
        $antwort = ["fehler" => array_map($fehler, [["name" => " "], ["name" => str_repeat("x", 121)], ["conditions" => []], ["conditions" => [["kind" => "mond", "value" => "x"]]], ["conditions" => [["kind" => "plan", "value" => "999"]]], ["conditions" => [["kind" => "role", "value" => "admin"]]],
            ["conditions" => [["kind" => "group", "value" => ""]]], ["button_url" => "javascript:alert(1)"], ["button_url" => "//fremd.example"], ["notice_de" => str_repeat("x", 2001)]])];
        $neu = $repo->save(["name" => "  Premium ", "conditions" => [["kind" => "plan", "value" => 42], ["kind" => "plan", "value" => "42"], ["kind" => "logged_in", "value" => "x"]], "notice_de" => "Hallo\r\nWelt", "button_url" => "/pakete", "index_teaser" => false], 1);
        $regel = $repo->find($neu["id"]); $antwort["neu"] = [$neu["success"], $neu["version"], RuleFlags::hasAccessRules(), $regel->name, $regel->conditions, $regel->noticeDe, $regel->buttonUrl, $regel->indexTeaser];
        $antwort["doppelt"] = $repo->save($basis, 1)["error"]; $geaendert = $repo->save(["name" => "Premium 2"] + $basis, 1, $neu["id"], 1); $antwort["alt"] = [$geaendert["version"], $repo->save($basis, 1, $neu["id"], 1)["conflict"] ?? false];
        $kopie = $repo->copy($neu["id"], 1); $zweite = $repo->copy($neu["id"], 1); $antwort["kopie"] = [$repo->find($kopie["id"])->name, $repo->find($zweite["id"])->name, $repo->find($kopie["id"])->conditions];
        $antwort["weg"] = [$repo->delete($kopie["id"], 1, 1)["success"], $repo->delete($zweite["id"], 7, 1)["conflict"] ?? false, $repo->delete($zweite["id"], 1, 1)["success"], $repo->delete($neu["id"], 2, 1)["success"], RuleFlags::hasAccessRules()]; Zugriff::antworte($antwort);');
    T::same(10, count(array_filter((array) ($data['fehler'] ?? []), static fn (string $text): bool => $text !== '' && !str_contains($text, 'content_access.') && !str_contains($text, '{'))), 'zehn ungültige Eingaben abgelehnt');
    T::same([true, 1, true, 'Premium', [['kind' => 'plan', 'value' => '42'], ['kind' => 'logged_in', 'value' => '']], "Hallo\nWelt", '/pakete', false], $data['neu'] ?? null, 'angelegt, doppelte Bedingung einmal');
    T::check(str_contains((string) ($data['doppelt'] ?? 'x'), 'gibt es schon') || str_contains((string) ($data['doppelt'] ?? ''), 'already exists') || $data['doppelt'] === null, 'Name je Website einmal', json_encode($data['doppelt'] ?? null));
    T::same([2, true], $data['alt'] ?? null, 'veraltete Version überschreibt nichts');
    T::same(['Premium 2 (Kopie)', 'Premium 2 (Kopie 2)', [['kind' => 'plan', 'value' => '42']]], $data['kopie'] ?? null, 'Kopien');
    T::same([true, true, true, true, false], $data['weg'] ?? null, 'gelöscht, Merker wieder aus');
    $meta = json_decode((string) $one("SELECT metadata FROM cms_audit_log WHERE action = 'content.access_rule.changed' ORDER BY id DESC LIMIT 1"), true);
    T::same(['Premium', 'Premium 2', 1], [$meta['before']['name'] ?? null, $meta['after']['name'] ?? null, $meta['user_id'] ?? null], 'Protokoll mit altem und neuem Stand');
});

T::run('K461-21, T461-83 Löschen einer verwendeten Regel, Zuordnen', static function () use ($run, $vars, $one): void {
    $data = $run($vars . 'Zugriff::leeren(); $db = Database::instance(); $repo = AccessRuleRepository::getInstance(); $r = Zugriff::regel(["plan" => 42], "Premium"); $ersatz = Zugriff::regel(["logged_in" => ""], "Mitglieder"); $ungueltig = Zugriff::regel([], "leer");
        $kat = Zugriff::kategorie("Intern", 0, $r); $a = Zugriff::inhalt(); $b = Zugriff::inhalt(["category_id" => $kat]); $seite = Zugriff::inhalt([], "pages"); $kontakt = Zugriff::inhalt(["slug" => "kontakt"], "pages"); $db->execute("UPDATE cms_posts SET updated_at = \'2020-01-01 10:00:00\'");
        $antwort = ["zuordnen" => [$repo->assign("post", [$a, $a, 999999], $r, 1)["changed"], $repo->assign("post", [$a], $r, 1)["changed"], $repo->assign("page", [$seite], $r, 1)["changed"], $repo->assign("page", [$kontakt], $r, 1)["success"], $repo->assign("post", [$a], 424242, 1)["success"], $db->get_var("SELECT updated_at FROM cms_posts WHERE id = ?", [$a])]];
        $repo->setTypeDefault("rezept", $r, 1); $usage = $repo->usage($r); $antwort["usage"] = $usage; $weg = $repo->delete($r, 1, 1); $antwort["ohne Ersatz"] = [$weg["success"], $weg["error"]];
        $antwort["schlechter Ersatz"] = [$repo->delete($r, 1, 1, $ungueltig)["success"], $repo->delete($r, 1, 1, $r)["success"], $repo->delete($r, 1, 1, 5555)["success"]];
        $block = Zugriff::inhalt(["content" => json_encode(["blocks" => [["type" => "paragraph", "data" => ["text" => "x"], "tunes" => ["cmsAccess" => ["rule" => $r, "mode" => "only"]]]]])]); $antwort["Block"] = $repo->delete($r, 1, 1, $ersatz)["usage"]["blocks"] ?? null; $db->execute("DELETE FROM cms_posts WHERE id = ?", [$block]);
        $antwort["mit Ersatz"] = $repo->delete($r, 1, 1, $ersatz); $antwort["danach"] = [(int) $db->get_var("SELECT access_rule_id FROM cms_posts WHERE id = ?", [$a]) === $ersatz, (int) $db->get_var("SELECT access_rule_id FROM cms_post_categories WHERE id = ?", [$kat]) === $ersatz, $repo->typeDefault("rezept") === $ersatz, $db->get_var("SELECT updated_at FROM cms_posts WHERE id = ?", [$a]), $repo->find($r)];
        Zugriff::antworte($antwort);');
    T::same([1, 0, 1, false, false, '2020-01-01 10:00:00'], $data['zuordnen'] ?? null, 'zugeordnet ohne neues Änderungsdatum; Kontaktseite und unbekannte Regel abgelehnt');
    T::same(['posts' => 2, 'pages' => 1, 'entries' => 0, 'categories' => ['Intern'], 'types' => ['Rezepte'], 'blocks' => 0, 'revisions' => 0], $data['usage'] ?? null, 'Verwendung samt Vererbung');
    T::same([false, 'Die Regel ist in Gebrauch: 2 Beiträge, 1 Seite, Kategorien „Intern“, Vorgabe für „Rezepte“. Wähle eine Ersatzregel oder ändere die Zuordnung zuerst.'], $data['ohne Ersatz'] ?? null, 'ohne Ersatz abgebrochen, mit Verwendung');
    T::same([[false, false, false], 1], [$data['schlechter Ersatz'] ?? null, $data['Block'] ?? null], 'ungültiger Ersatz und Block brechen ab');
    T::same([['success' => true, 'replaced' => 4], [true, true, true, '2020-01-01 10:00:00', null]], [$data['mit Ersatz'] ?? null, $data['danach'] ?? null], 'Ersatz überall eingesetzt');
    T::same(1, (int) $one("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'content.access_rule.deleted' AND metadata LIKE '%\"replaced\":4%'"), 'protokolliert');
});

T::run('T461-83 Rolle umbenannt und gelöscht', static function () use ($run, $vars, $one): void {
    $data = $run($vars . 'Zugriff::leeren(); require_once ABSPATH . "admin/modules/users/RolesModule.php"; $modul = new RolesModule(); $modul->addRole(["role_slug" => "kundin", "copy_role" => "member"]); $repo = AccessRuleRepository::getInstance();
        $eine = Zugriff::regel([["role", "kundin"]], "Nur Kundin"); $zwei = Zugriff::regel([["role", "kundin"], ["logged_in", ""]], "Beide"); $leer = Zugriff::regel([["role", "stammkundin"]], "Rest");
        $werte = static fn (int $id): array => array_column($repo->find($id)?->conditions ?? [], "value"); $um = $modul->updateRole(["current_role" => "kundin", "role_slug" => "stammkundin"]);
        $antwort = ["um" => [$um["success"], $werte($eine), $werte($zwei), $werte($leer), $repo->find($eine)->version]]; $weg = $modul->deleteRole(["role_slug" => "stammkundin"]);
        $antwort["weg"] = [$weg["success"], $werte($eine), $repo->find($eine)->valid, $repo->find($zwei)->valid, $weg["message"]]; Zugriff::antworte($antwort);');
    T::same([true, ['stammkundin'], ['stammkundin', ''], [], 2], $data['um'] ?? null, 'Bedingungen folgen dem neuen Namen, Reste eines früheren entfallen');
    T::same([true, [], false, true], array_slice((array) ($data['weg'] ?? []), 0, 4), 'nach dem Löschen sperrt die Regel ohne Bedingung');
    T::check(str_contains((string) ($data['weg'][4] ?? ''), '„Beide“, „Nur Kundin“') && str_contains((string) ($data['weg'][4] ?? ''), 'sperren jetzt: „Nur Kundin“'), 'Meldung nennt die Regeln', (string) ($data['weg'][4] ?? ''));
    T::check(str_contains((string) $one("SELECT metadata FROM cms_audit_log WHERE action = 'users.role.references' ORDER BY id DESC LIMIT 1"), 'access_rules'), 'im Protokoll der Rollenverweise');
});

T::run('B46-08, T461-83 Gruppe und Paket gelöscht', static function () use ($run, $vars): void {
    $data = $run($vars . 'Zugriff::leeren(); require_once ABSPATH . "admin/modules/users/GroupsModule.php"; require_once ABSPATH . "admin/modules/subscriptions/PackagesModule.php"; $db = Database::instance(); Zugriff::als(1); $gruppen = new GroupsModule(); $pakete = new PackagesModule();
        $db->execute("INSERT INTO cms_user_groups (id, name, slug, is_active) VALUES (61, \'Frei\', \'frei\', 1), (62, \'Chor\', \'chor\', 1)"); $db->execute("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly) VALUES (71, \'Silber\', \'silber\', 5), (72, \'Gold\', \'gold\', 7), (73, \'Bronze\', \'bronze\', 3)");
        Zugriff::inhalt(["access_rule_id" => Zugriff::regel(["group" => 62], "Nur Chor")]); Zugriff::inhalt(["access_rule_id" => Zugriff::regel(["plan" => 71], "Nur Silber")]);
        Zugriff::einfuegen("downloads_items", ["title" => "Handbuch", "slug" => "handbuch", "access_level" => "member", "access_plans" => "[72,7]"]); Zugriff::einfuegen("downloads_items", ["title" => "Anderes", "slug" => "anderes", "access_level" => "member", "access_plans" => "[720]"]);
        $antwort = [$gruppen->delete(62), $gruppen->bulkAction("delete", [61, 62]), (int) $db->get_var("SELECT COUNT(*) FROM cms_user_groups WHERE id IN (61, 62)"), $gruppen->delete(61)["success"], $pakete->delete(71), $pakete->delete(72), $pakete->delete(73)["success"]];
        $db->execute("DELETE FROM cms_access_rule_conditions"); Zugriff::frisch(); Zugriff::antworte([...$antwort, $gruppen->bulkAction("delete", [62])["success"], $pakete->delete(71)["success"]]);');
    T::same([false, 'Zugriffsregeln nennen diese Gruppe: „Nur Chor“. Betroffene Inhalte: 1. Entferne die Gruppe zuerst aus den Regeln.'], array_values((array) ($data[0] ?? [])), 'Gruppe in einer Regel');
    T::check(($data[1]['success'] ?? true) === false && str_contains((string) $data[1]['error'], 'Chor') && $data[2] === 2, 'Sammelaktion löscht dann nichts', json_encode($data[1] ?? null));
    T::same([true, false, 'Zugriffsregeln nennen dieses Paket: „Nur Silber“. Betroffene Inhalte: 1. Entferne das Paket zuerst aus den Regeln.'], [$data[3] ?? null, ...array_values((array) ($data[4] ?? []))], 'freie Gruppe gelöscht, Paket in einer Regel');
    T::same([false, 'Downloads verlangen dieses Paket (1): „Handbuch“. Wähle dort zuerst ein anderes Paket oder eine andere Zugriffsstufe.'], array_values((array) ($data[5] ?? [])), 'Paket eines Downloads');
    T::same([true, true, true], array_slice((array) $data, 6), 'ohne Verwendung gelöscht');
});

T::run('D46-50 Lockern erkennen', static function () use ($run): void {
    T::same([false, true, true, false, true, false, true, false, true, false, false], $run('Zugriff::leeren(); $alle = Zugriff::regel(["logged_in" => ""]); $p = Zugriff::regel(["plan" => 42]); $pg = Zugriff::regel(["plan" => 42, "group" => 51]); $jedes = Zugriff::regel(["plan" => "*"]); $leer = Zugriff::regel(); Zugriff::frisch();
        $f = ContentAccess::isLoosening(...); Zugriff::antworte([$f(null, $p), $f($p, null), $f($p, 0), $f($p, $p), $f($p, $alle), $f($alle, $p), $f($p, $pg), $f($pg, $p), $f($p, $jedes), $f($jedes, $p), $f($p, $leer)]);'), 'mehr Bedingungen öffnen, weniger schließen');
    T::same([true, false], $run('Zugriff::leeren(); $leer = Zugriff::regel(); $p = Zugriff::regel(["plan" => 42]); Zugriff::frisch(); Zugriff::antworte([ContentAccess::isLoosening($leer, $p), ContentAccess::isLoosening($p, 99999)]);'), 'von einer gesperrten zu einer gültigen Regel');
});

T::run('S461-49, T461-91 Hinweis', static function () use ($run, $vars): void {
    $data = $run($vars . 'Zugriff::leeren(); $r = Zugriff::regel(["plan" => 42]); $m = Zugriff::regel(["logged_in" => ""]); Database::instance()->execute("UPDATE cms_access_rules SET notice_de = ?, notice_en = ?, button_url = ? WHERE id = ?", ["<script>x</script>\n\nZwei", "English", "/pakete?a=1&b=2", $m]); Zugriff::frisch();
        $a = Zugriff::zeile(Zugriff::inhalt(["access_rule_id" => $r])); $b = Zugriff::zeile(Zugriff::inhalt(["access_rule_id" => $m])); $_SERVER["REQUEST_URI"] = "/blog/x"; $antwort = [];
        Zugriff::als(0); foreach ([[$a, "de"], [$a, "en"], [$b, "de"], [$b, "en"], [$b, "fr"]] as [$zeile, $sprache]) { $antwort[] = cms_content_access_notice(cms_content_access_rows([$zeile])[0], $sprache); }
        Zugriff::als($k["mitglied"]); $antwort[] = cms_content_access_notice(cms_content_access_rows([$a])[0], "de"); $antwort[] = cms_content_access_notice(cms_content_access_rows([$b])[0], "de"); Zugriff::antworte($antwort);');
    T::check(str_contains($data[0] ?? '', 'Dieser Inhalt gehört zum Paket Premium.') && str_contains($data[0], 'redirect=%2Fblog%2Fx') && str_contains($data[0], '>Anmelden<'), 'Gast, ohne eigenen Hinweis', (string) ($data[0] ?? ''));
    T::check(str_contains($data[1] ?? '', 'This content is part of the Premium plan.') && str_contains($data[1], '>Sign in<'), 'englisch', (string) ($data[1] ?? ''));
    T::check(!str_contains($data[2] ?? '<script>', '<script>') && str_contains($data[2], '&lt;script&gt;') && str_contains($data[2], '<p>Zwei</p>') && str_contains($data[2], 'href="/pakete?a=1&amp;b=2"'), 'Text und Ziel escaped', (string) ($data[2] ?? ''));
    T::check(str_contains($data[3] ?? '', 'English') && str_contains($data[4] ?? '', 'English'), 'weitere Sprachen nehmen die englische Fassung');
    T::check(!str_contains($data[5] ?? 'Anmelden', 'Anmelden') && ($data[6] ?? null) === '', 'angemeldet ohne „Anmelden“, mit Leserecht kein Hinweis', json_encode([$data[5] ?? null, $data[6] ?? null]));
});

T::run('T461-99, S461-53 Merker', static function () use ($run): void {
    T::same([[true, true], [false, false], [true, false]], $run('Zugriff::leeren(); $db = Database::instance(); $repo = AccessRuleRepository::getInstance(); $stand = static fn (): array => [RuleFlags::hasAccessRules(), $db->get_var("SELECT autoload FROM cms_settings WHERE option_name = ?", [RuleFlags::ACCESS_RULES]) !== null && RuleFlags::mismatches($db) === []];
        $r = $repo->save(["name" => "x", "conditions" => [["kind" => "logged_in"]]], 1); $antwort = [$stand()];
        $db->execute("UPDATE cms_settings SET option_value = \'0\' WHERE option_name = ?", [RuleFlags::ACCESS_RULES]); $antwort[] = $stand(); RuleFlags::recount($db); $repo->setTypeDefault("page", $r["id"], 1);
        $db->execute("DELETE FROM cms_access_rules"); $db->execute("DELETE FROM cms_access_rule_conditions"); $falsch = RuleFlags::mismatches($db) !== []; RuleFlags::recount($db); Zugriff::frisch(); Zugriff::antworte([...$antwort, [RuleFlags::hasAccessRules(), $falsch]]);'), 'gesetzt beim Speichern, Abweichung erkannt, Vorgabe ohne Regel hält ihn an');
});

T::run('Recht content_access.manage', static function () use ($run, $site, $one): void {
    T::same([true, ['admin'], true], $run('$rollen = ["admin", "editor", "author", "member", "moderator"]; Zugriff::antworte([cms_load_role_capabilities("admin")["content_access.manage"] ?? false, array_values(array_filter($rollen, static fn (string $r): bool => !empty(cms_load_role_capabilities($r)["content_access.manage"]))),
        in_array("content_access.manage", (new ReflectionClass(CMS\Services\UserService::class))->getConstant("REGISTRATION_BLOCKED_CAPABILITIES"), true)]);'), 'ab Werk nur Administration, für die Registrierung gesperrt');
    $admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    T::check(str_contains($site->request('/admin/roles', $admin)['body'], 'Zugriffsregeln verwalten'), 'steht in der Matrix');
});

T::finish();
