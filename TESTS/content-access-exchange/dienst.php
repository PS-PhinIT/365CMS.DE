<?php
/** Teil von content-access-exchange, läuft in der Testinstallation. */

declare(strict_types=1);

use CMS\Database;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentTypes\ExchangeFilter;
use CMS\Services\Exchange\ContentExchangeService;

$db = Database::instance();
$results = [];
$section = static function (string $name, Closure $work) use (&$results): void {
    $checks = [];
    try {
        $work(static function (mixed $expected, mixed $actual, string $text) use (&$checks): void {
            $checks[] = [$expected, $actual, $text];
        });
    } catch (Throwable $e) {
        $checks[] = ['ohne Fehler', $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString(), 'Ausnahme'];
    }
    $results[] = [$name, $checks];
};
$user = static fn (string $name): int => (int) $db->get_var('SELECT id FROM cms_users WHERE username = ?', [$name]);
$admin = (int) $db->get_var("SELECT id FROM cms_users WHERE role = 'admin' ORDER BY id LIMIT 1");
Zugriff::als($admin);

const TYPES = ['access_rule', 'category', 'content_type', 'page', 'post', 'content_entry'];
/** Paket bauen; Pfad des Archivs. */
$export = static function (array $types = TYPES) use ($admin): string {
    $service = ContentExchangeService::getInstance();
    $job = $service->startExport($types, new ExchangeFilter(), $admin)['job'];
    do {
        $job = $service->stepExport((int) $job['id']);
    } while (in_array($job['status'], ['pending', 'running'], true));
    $copy = sys_get_temp_dir() . '/' . uniqid('paket', true) . '.zip';
    copy((string) $service->exportFile((string) $job['state']['file']), $copy);

    return $copy;
};
$records = static function (string $archive, string $type): array {
    $zip = new ZipArchive();
    $zip->open($archive);
    $lines = array_filter(explode("\n", (string) $zip->getFromName("data/{$type}.jsonl")));
    $zip->close();

    return array_map(static fn (string $line): array => json_decode($line, true), array_values($lines));
};
/** Paket einspielen; Meldungen des Berichts. */
$import = static function (string $archive, string $strategy = 'skip', array $types = [], int $by = 0) use ($admin): string {
    $service = ContentExchangeService::getInstance();
    $token = $service->stageArchive($archive)['token'];
    $job = $service->startImport($token, ['strategy' => $strategy, 'types' => $types], $by > 0 ? $by : $admin)['job'];
    do {
        $job = $service->stepImport((int) $job['id']);
    } while (in_array($job['status'], ['pending', 'running'], true));
    Zugriff::frisch();

    return json_encode([$job['errors'] ?? [], $job['state']['report'] ?? []], JSON_UNESCAPED_UNICODE);
};
/** Andere Website: keine Inhalte, neue Nummern. */
$other = static function () use ($db): void {
    Zugriff::leeren();
    $db->execute('DELETE FROM cms_content_types');
    $db->execute('DELETE FROM cms_subscription_plans');
    $db->execute('DELETE FROM cms_user_groups');
    foreach (['access_rules', 'post_categories', 'posts', 'pages', 'subscription_plans', 'user_groups'] as $table) {
        $next = 50 + (int) $db->get_var("SELECT COALESCE(MAX(AUTO_INCREMENT), 1) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_{$table}'");
        $db->execute("ALTER TABLE cms_{$table} AUTO_INCREMENT = {$next}");
    }
    Zugriff::frisch();
    // Der Typ der Quelle ist in diesem Prozess noch angemeldet.
    (new ReflectionProperty(CMS\Services\ContentTypes\ContentTypeRegistry::class, 'instance'))->setValue(null, null);
};
$row = static fn (string $slug, string $table = 'posts'): array => (array) $db->get_row("SELECT * FROM cms_{$table} WHERE slug = ?", [$slug]);
$ruleName = static fn (mixed $id): ?string => $id === null ? null : ((int) $id === 0 ? 'öffentlich' : (AccessRuleRepository::getInstance()->find((int) $id)->name ?? 'fehlt'));
$state = static function (string $slug, string $table = 'posts') use ($row, $ruleName): array {
    $found = $row($slug, $table);

    return $found === [] ? [] : [$found['status'], $ruleName($found['access_rule_id'])];
};
/** Regeln der Blöcke eines Textes als [Name oder 0, Modus]. */
$blocks = static function (string $json) use ($ruleName): array {
    $found = [];
    $visit = static function (mixed $node) use (&$visit, &$found, $ruleName): void {
        if (is_array($node)) {
            if (isset($node['tunes']['cmsAccess'])) {
                $tune = $node['tunes']['cmsAccess'];
                $found[] = [$tune['rule'] === 0 ? 0 : $ruleName($tune['rule']), $tune['mode']];
            }
            array_map($visit, array_values($node));
        }
    };
    $visit(json_decode($json, true));

    return $found;
};
$text = static function (array $tunes): string {
    return (string) json_encode(['blocks' => array_map(static fn (array $tune): array => ['type' => 'paragraph', 'data' => ['text' => 'Absatz'], 'tunes' => ['cmsAccess' => $tune]], $tunes)]);
};
$plan = static fn (string $name): int => Zugriff::einfuegen('subscription_plans', ['name' => $name, 'slug' => strtolower($name)]);
$group = static fn (string $name): int => Zugriff::einfuegen('user_groups', ['name' => $name, 'slug' => strtolower($name)]);
$newType = static fn () => ContentTypeRepository::getInstance()->save(0, ['key' => 'projekt', 'label' => 'Projekte', 'singular' => 'Projekt', 'route_prefix' => 'projekte', 'content' => '1', 'excerpt' => '1', 'image' => '1', 'archive' => '1', 'is_active' => '1']);

// ── Quelle ohne Regel ────────────────────────────────────────────────────────────────────────────────────────
$other();
Zugriff::inhalt(['slug' => 'offen', 'category_id' => Zugriff::kategorie('Technik')]);
$plain = $export();
$section('Ohne Zugriffsregel: Paket wie in 4.6.0', static function (Closure $same) use ($records, $plain, $import, $other, $state): void {
    $same([false, false], [array_key_exists('access', $records($plain, 'post')[0]), array_key_exists('access', $records($plain, 'category')[0])], 'keine Angabe zum Zugriff');
    $same([], $records($plain, 'access_rule'), 'keine Regeln');
    $other();
    $import($plain);
    $same(['published', null], $state('offen'), 'eingespielt');
});

// ── Quelle mit Regeln ────────────────────────────────────────────────────────────────────────────────────────
$other();
$newType();
$premium = Zugriff::regel(['plan' => $plan('Premium')], 'Nur Premium');
$team = Zugriff::regel([['group', $group('Team')], ['role', 'editor'], ['role', 'gibt-es-nirgends']], 'Team');
$typeDefault = Zugriff::regel(['logged_in' => ''], 'Angemeldete');
$category = Zugriff::kategorie('Intern', 0, $premium);
$child = Zugriff::kategorie('Unter', $category);
ContentTypeRepository::getInstance()->forget();
AccessRuleRepository::getInstance()->setTypeDefault('projekt', $typeDefault, $admin);
Zugriff::inhalt(['slug' => 'eigene', 'access_rule_id' => $team]);
Zugriff::inhalt(['slug' => 'geerbt', 'category_id' => $child]);
Zugriff::inhalt(['slug' => 'ausnahme', 'category_id' => $category, 'access_rule_id' => 0]);
Zugriff::inhalt(['slug' => 'frei']);
Zugriff::inhalt(['slug' => 'geloescht', 'access_rule_id' => 99999]);
Zugriff::inhalt(['slug' => 'seite', 'access_rule_id' => $premium], 'pages');
Zugriff::inhalt(['slug' => 'bloecke', 'content' => $text([['rule' => $premium, 'mode' => 'only'], ['rule' => $team, 'mode' => 'except'], ['rule' => 99999, 'mode' => 'except']])]);
$typeId = (int) $db->get_var("SELECT id FROM cms_content_types WHERE slug = 'projekt'");
Zugriff::inhalt(['slug' => 'eintrag', 'content_type_id' => $typeId], 'content_entries');
Zugriff::merker();
$full = $export();
$bySlug = static fn (string $type, string $slug): array => array_values(array_filter($records($full, $type), static fn (array $record): bool => $record['slug'] === $slug))[0];

$section('Paket nennt Regeln beim Namen', static function (Closure $same) use ($records, $full, $bySlug, $premium, $team): void {
    $same(['own' => $team, 'effective' => $team, 'after' => null, 'for' => null, 'names' => [$team => 'Team']], $bySlug('post', 'eigene')['access'], 'eigene Regel');
    $same(['own' => null, 'effective' => $premium, 'after' => null, 'for' => null, 'names' => [$premium => 'Nur Premium']], $bySlug('post', 'geerbt')['access'], 'geerbt über die Oberkategorie');
    $same(['own' => 0, 'effective' => 0, 'after' => null, 'for' => null, 'names' => []], $bySlug('post', 'ausnahme')['access'], 'öffentliche Ausnahme');
    $same([$premium => 'Nur Premium', $team => 'Team'], $bySlug('post', 'bloecke')['access']['names'], 'Regeln der Blöcke');
    $same(['Nur Premium', 'Team', 'Angemeldete'], array_column($records($full, 'access_rule'), 'name'), 'drei Regeln');
    $same([['kind' => 'plan', 'value' => 'premium', 'name' => 'Premium']], $records($full, 'access_rule')[0]['conditions'], 'Paket mit Kennung statt Nummer');
});

$section('Andere Website mit denselben Paketen und Gruppen', static function (Closure $same) use ($other, $plan, $group, $import, $full, $state, $row, $blocks, $ruleName, $db): void {
    $other();
    $newPlan = $plan('Premium');
    $newGroup = $group('Team');
    $report = $import($full);
    $rules = [];
    foreach (AccessRuleRepository::getInstance()->all() as $rule) {
        $rules[$rule->name] = array_map(static fn (array $c): string => $c['kind'] . ':' . $c['value'], $rule->conditions);
        sort($rules[$rule->name]);
    }
    ksort($rules);
    $same(['Angemeldete' => ['logged_in:'], 'Nur Premium' => ['plan:' . $newPlan], 'Team' => ['group:' . $newGroup, 'role:editor']], $rules, 'Regeln mit hiesigen Nummern, unbekannte Rolle entfällt');
    $same(true, str_contains($report, 'gibt-es-nirgends'), 'Hinweis auf die entfallene Bedingung');
    $same([['published', 'Team'], ['published', null], ['published', 'öffentlich'], ['published', null], ['published', 'Nur Premium'], ['published', null]],
        [$state('eigene'), $state('geerbt'), $state('ausnahme'), $state('frei'), $state('seite', 'pages'), $state('eintrag', 'content_entries')], 'Angaben an den Inhalten');
    $same(['Nur Premium', null], [$ruleName($db->get_var("SELECT access_rule_id FROM cms_post_categories WHERE name = 'Intern'")), $ruleName($db->get_var("SELECT access_rule_id FROM cms_post_categories WHERE name = 'Unter'"))], 'Vorgabe der Kategorie');
    $same('Angemeldete', $ruleName(AccessRuleRepository::getInstance()->typeDefault('projekt')), 'Vorgabe des Inhaltstyps');
    $same([['Nur Premium', 'only'], ['Team', 'except'], [0, 'only']], $blocks((string) $row('bloecke')['content']), 'T461-80 Blockregeln umgestellt, unbekannte verborgen');
    $same(['draft', null], $state('geloescht'), 'in der Quelle gelöschte Regel: Entwurf');
    Zugriff::als(0);
    $same(['teaser', 'teaser', 'full', 'full', 'teaser'], [Zugriff::urteil((int) $row('eigene')['id']), Zugriff::urteil((int) $row('geerbt')['id']), Zugriff::urteil((int) $row('ausnahme')['id']), Zugriff::urteil((int) $row('frei')['id']), Zugriff::urteil((int) $row('seite', 'pages')['id'], 'pages')], 'Urteil für Gäste');
});
Zugriff::als($admin);

$section('K461-37 Regel fehlt: Entwurf und Hinweis', static function (Closure $same) use ($other, $import, $full, $state, $blocks, $row, $db): void {
    $other();
    $report = $import($full, 'skip', ['category', 'content_type', 'page', 'post', 'content_entry']);
    $same([['draft', null], ['draft', null], ['draft', null], ['draft', null], ['published', null]], [$state('eigene'), $state('geerbt'), $state('seite', 'pages'), $state('eintrag', 'content_entries'), $state('frei')], 'nur Inhalte mit Regel werden Entwurf');
    $same(['published', 'öffentlich'], $state('ausnahme'), 'ausdrücklich öffentlich bleibt öffentlich');
    $same([[0, 'only'], [0, 'only'], [0, 'only']], $blocks((string) $row('bloecke')['content']), 'Blöcke für alle verborgen');
    $same([true, true, true], [str_contains($report, 'Die Zugriffsregel „Nur Premium“ gibt es hier nicht. Der Inhalt ist Entwurf'), str_contains($report, 'Blöcke mit Regeln, die es hier nicht gibt'), str_contains($report, 'Die Vorgabe wurde nicht übernommen')], 'Hinweise im Bericht');
    $other();
    Zugriff::regel(['logged_in' => ''], 'nur premium');
    $import($full, 'skip', ['post']);
    $same(['published', 'nur premium'], $state('geerbt'), 'ohne Kategorie im Paket bekommt der Inhalt die geerbte Regel selbst, gefunden am Namen');
    $other();
    $db->execute("UPDATE cms_posts SET status = 'published'");
    Zugriff::inhalt(['slug' => 'eigene']);
    $import($full, 'overwrite', ['post']);
    $same(['draft', null], $state('eigene'), 'überschriebener Inhalt ohne Regel geht offline');
});

$section('Regel schon da: überspringen, überschreiben, umbenennen', static function (Closure $same) use ($other, $plan, $group, $import, $full, $state): void {
    $rules = static fn (): array => array_map(static fn ($rule): string => $rule->name . ' ' . implode(',', array_column($rule->conditions, 'kind')), array_values(AccessRuleRepository::getInstance()->all()));
    $other();
    $plan('Premium');
    $own = Zugriff::regel([['role', 'editor']], 'Nur Premium');
    $import($full, 'skip', ['access_rule', 'page']);
    $same([true, 'Nur Premium'], [in_array('Nur Premium role', $rules(), true), $state('seite', 'pages')[1]], 'überspringen: hiesige Regel gilt');
    $report = $import($full, 'overwrite', ['access_rule']);
    $same([true, true], [in_array('Nur Premium role', $rules(), true), str_contains($report, 'würde mehr Personen zulassen')], 'überschreiben: in Gebrauch und lockerer, also abgelehnt');
    CMS\Database::instance()->execute('DELETE FROM cms_pages');
    $import($full, 'overwrite', ['access_rule']);
    $same(true, in_array('Nur Premium plan', $rules(), true), 'überschreiben: ohne Verwendung');
    $import($full, 'rename', ['access_rule', 'page']);
    $same([true, 'Nur Premium 2'], [in_array('Nur Premium 2 plan', $rules(), true), $state('seite', 'pages')[1]], 'umbenennen: Inhalte folgen der neuen Regel');
});

$section('T461-86 Import lockert nicht ohne Recht', static function (Closure $same) use ($other, $import, $full, $state, $user, $admin, $db, $ruleName): void {
    $writer = $user('schreiber');
    $prepare = static function (): void {
        $rule = Zugriff::regel([['role', 'editor']], 'Streng');
        Zugriff::regel(['logged_in' => ''], 'Nur Premium');
        Zugriff::inhalt(['slug' => 'ausnahme', 'access_rule_id' => $rule, 'status' => 'draft']);
        Zugriff::merker();
    };
    $other();
    $prepare();
    Zugriff::als($writer);
    $report = $import($full, 'overwrite', ['post'], $writer);
    $same(['Streng', true], [$state('ausnahme')[1], str_contains($report, 'Der Zugriff blieb wie bisher') || str_contains($report, 'veröffentlichen')], 'ohne Veröffentlichungsrecht bleibt die Regel');
    Zugriff::als($admin);
    $other();
    $prepare();
    $import($full, 'overwrite', ['post']);
    $same('öffentlich', $state('ausnahme')[1], 'mit Recht übernommen');
    $other();
    Zugriff::als($writer);
    $refused = (new CMS\Services\Exchange\AccessRuleExchangeProvider())->import(['id' => 1, 'name' => 'X', 'conditions' => [['kind' => 'logged_in', 'value' => '']]], new CMS\Services\ContentTypes\ImportContext('skip', $writer));
    $same(['failed', 0], [$refused->status, count(AccessRuleRepository::getInstance()->all())], 'Regeln spielt nur ein, wer sie verwaltet');
    Zugriff::als($admin);

    // Kategorie: eine andere Oberkategorie nähme vorhandenen Inhalten die Regel.
    $other();
    $strict = Zugriff::kategorie('Streng', 0, Zugriff::regel([['role', 'editor']], 'Streng'));
    $child = Zugriff::kategorie('Unter', $strict);
    $slug = (string) $db->get_var("SELECT slug FROM cms_post_categories WHERE id = {$child}");
    Zugriff::inhalt(['slug' => 'drin', 'category_id' => $child]);
    $provider = new CMS\Services\Exchange\TaxonomyExchangeProvider('category');
    $result = $provider->import(['id' => 7, 'name' => 'Unter neu', 'slug' => $slug, 'parent_id' => 0, 'access' => ['own' => 0, 'effective' => 0, 'names' => []]], new CMS\Services\ContentTypes\ImportContext('overwrite', $admin));
    $after = (array) $db->get_row("SELECT name, parent_id, access_rule_id FROM cms_post_categories WHERE id = {$child}");
    $same(['updated', 'Unter neu', $strict, null], [$result->status, $after['name'], (int) $after['parent_id'], $ruleName($after['access_rule_id'])], 'Oberkategorie und Vorgabe bleiben, der Rest wird übernommen');
    $same(true, str_contains($result->notice, 'Oberkategorie') && str_contains($result->notice, 'Vorgabe'), 'Hinweis');
});

$section('T461-86 Import öffnet keine gesperrten Blöcke ohne Recht', static function (Closure $same) use ($other, $newType, $user, $admin, $db, $text): void {
    $writer = $user('schreiber');
    $required = CMS\Services\Content\Approval\PublishGate::SETTING_DRAFT_REQUIRED;
    $before = (string) get_option($required, '0');
    // Ohne Freigabepflicht ersetzt ein Import Veröffentlichtes auch ohne das Recht zu veröffentlichen.
    update_option($required, '0');
    try {
        $other();
        $newType();
        ContentTypeRepository::getInstance()->forget();
        $type = (int) $db->get_var("SELECT id FROM cms_content_types WHERE slug = 'projekt'");
        $rule = Zugriff::regel([['role', 'editor']], 'Streng');
        $ruled = static fn (?int $id): string => (string) json_encode(['blocks' => [['id' => 'x', 'type' => 'paragraph', 'data' => ['text' => 'Dieser Absatz ist nur für die Redaktion gedacht.']] + ($id ? ['tunes' => ['cmsAccess' => ['rule' => $id, 'mode' => 'only']]] : [])]]);
        foreach (['posts' => 'post', 'pages' => 'page', 'content_entries' => 'content_entry'] as $table => $kind) {
            $provider = $kind === 'content_entry' ? new CMS\Services\Exchange\ContentEntryExchangeProvider() : new CMS\Services\Exchange\ContentRowExchangeProvider($kind);
            $id = Zugriff::inhalt(['slug' => 'mit-block', 'content' => $ruled($rule), 'content_en' => $ruled($rule)] + ($kind === 'content_entry' ? ['content_type_id' => $type] : []), $table);
            CMS\Services\Content\Translation\TranslationRepository::getInstance()->save($kind, $id, 'fr', ['title' => 'Titre', 'content' => $ruled($rule), 'status' => 'published', 'method' => 'manual']);
            $french = static fn (): bool => str_contains((string) $db->get_var("SELECT content_json FROM cms_content_translations WHERE entity_type = ? AND entity_id = ? AND locale = 'fr'", [$kind, $id]), 'cmsAccess');
            $stored = static fn (string $field): bool => str_contains((string) Zugriff::zeile($id, $table)[$field], 'cmsAccess');
            $run = static function (int $by, array $values) use ($provider, $id, $table): CMS\Services\ContentTypes\ImportResult {
                Zugriff::merker();
                Zugriff::als($by);

                return $provider->import($values + ['id' => 900, 'content_type' => 'projekt'] + Zugriff::zeile($id, $table), new CMS\Services\ContentTypes\ImportContext('overwrite', $by, authorMap: [1 => 1]));
            };
            if ($kind !== 'content_entry') {
                $result = $run($writer, ['content' => $ruled(null)]);
                $same(['failed', true], [$result->status, $stored('content')], $kind . ': ohne Recht bleibt der Text mit Blockregel');
                $same(['failed', true], [$run($writer, ['content_en' => $ruled(null)])->status, $stored('content_en')], $kind . ': ebenso die englische Fassung');
                $result = $run($writer, ['title' => 'Neuer Titel', 'translations' => [['locale' => 'fr', 'title' => 'Titre', 'content' => $ruled(null), 'status' => 'published']]]);
                $same(['updated', 'Neuer Titel', true, true], [$result->status, Zugriff::zeile($id, $table)['title'], $french(), str_contains($result->notice, 'FR: ')], $kind . ': Sprachfassung bleibt, der Rest wird übernommen, Hinweis im Bericht');
            }
            $result = $run($admin, ['content' => $ruled(null), 'content_en' => $ruled(null), 'translations' => [['locale' => 'fr', 'title' => 'Titre', 'content' => $ruled(null), 'status' => 'published']]]);
            $same(['updated', false, false, false, ''], [$result->status, $stored('content'), $stored('content_en'), $french(), $result->notice], $kind . ': mit Recht übernommen');
        }
    } finally {
        Zugriff::als($admin);
        update_option($required, $before);
    }
});

Zugriff::antworte($results);
