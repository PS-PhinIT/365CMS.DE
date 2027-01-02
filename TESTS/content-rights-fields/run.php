<?php
/**
 * Feldschutz beim Speichern (Release 4.6.1; T461-11 bis T461-22, 41, 46, 48; S461-01 bis S461-05, S461-14): Was eine Bereichsregel nur
 * lesen lässt, bleibt gespeichert, im Formular, in der Arbeitsfassung, beim Wiederherstellen und beim Kopieren.
 *
 * Aufruf: php TESTS/content-rights-fields/run.php [-v]   (braucht CMS_TEST_DB_HOST/CMS_TEST_DB_USER)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('rightsfields');
$pdo = $site->pdo();
$site->request('/');
$editor = $site->createUser('felder-editor', 'Passwort-123!', 'editor');
$second = $site->createUser('felder-zweite', 'Passwort-123!', 'author');
$site->grant('author', 'edit_all_posts');
$site->grant('author', 'publish_posts');
$site->grant('author', 'manage_pages');
$site->grant('editor', 'content.editors');

$run = static function (string $code, string $role = 'editor', ?int $user = null) use ($site, $editor): array {
    $user ??= $editor;
    $output = $site->runPhp('require ' . var_export(__DIR__ . '/helfer.php', true) . ";\n"
        . "use CMS\\Database; use CMS\\Services\\Content\\Access\\{ContentRights, FieldGroups, FieldGuard, RightsSubject, RuleFlags}; use CMS\\Services\\Content\\Drafts\\{ContentDraftService, DraftEditor, DraftKey, EntryDraftProvider, PostDraftProvider, PageDraftProvider}; use CMS\\Services\\Content\\Types\\{ContentEntryService, ContentEntryRevisions, ContentTypeRepository};\n"
        . "CMS\\Bootstrap::instance();\n(new ReflectionProperty(CMS\\Auth::class, 'currentUser'))->setValue(CMS\\Auth::instance(), CMS\\Database::instance()->get_row('SELECT * FROM cms_users WHERE id = {$user}'));\n"
        . "\$_SESSION['user_id'] = {$user};\n\$_SESSION['user_role'] = '{$role}';\n\$ich = {$user};\n\$antwort = (static function () use (\$ich): array {\n{$code}\n})();\nBereich::antworte(\$antwort);");
    $data = json_decode(explode('@@', $output)[1] ?? '', true);
    T::check(is_array($data), 'Aufruf in der Installation', mb_substr($output, 0, 1500));

    return is_array($data) ? $data : [];
};
$has = static fn (array $result, string $key = 'message'): string => (string) ($result[$key] ?? json_encode($result, JSON_UNESCAPED_UNICODE));

$pdo->exec("INSERT INTO cms_post_categories (name, slug) VALUES ('News', 'news'), ('Technik', 'technik'), ('Recht', 'recht')");
$cat = $pdo->query('SELECT slug, id FROM cms_post_categories')->fetchAll(PDO::FETCH_KEY_PAIR);
[$news, $technik, $recht] = [(int) $cat['news'], (int) $cat['technik'], (int) $cat['recht']];
/** Regel für „News“, auf Wunsch mit Feldern, Sprachen und Aktionen. */
$rule = static fn (?string $fields = null, ?string $locales = null, string $actions = 'view,create,edit,publish', string $type = 'post', string $role = 'editor'): string => 'Bereich::leeren(); Bereich::regel(' . var_export(array_filter([
    'content_type' => $type, 'role' => $role, 'actions' => $actions, 'fields_json' => $fields, 'locales_json' => $locales, 'category_mode' => in_array($type, ['post', 'page'], true) ? 'selected' : 'all',
], static fn (mixed $value): bool => $value !== null), true) . ', ' . (in_array($type, ['post', 'page'], true) ? "[{$news}]" : '[]') . ");\n";
$post = static fn (array $values = []): string => '$id = Bereich::beitrag(' . $news . ', $ich, "posts", ' . var_export($values + ['title' => 'Alt', 'title_en' => 'Old', 'content' => '{"time":1,"blocks":[{"id":"b5d253cc3b5b","type":"paragraph","data":{"text":"Alter  Text"}}],"version":"2.0"}', 'meta_title' => 'Metatitel', 'meta_description' => 'Beschreibung', 'excerpt' => "Kurz \n"], true) . ");\n";

T::run('T461-41 Jedes Formularfeld und jede Spalte hat eine Gruppe oder Aktion', static function () use ($run): void {
    $result = $run('$offen = [];
        foreach (["post" => new PostDraftProvider(Database::instance()), "page" => new PageDraftProvider(Database::instance())] as $typ => $anbieter) {
            $karte = FieldGroups::map($typ);
            foreach ([...array_merge(...array_values($anbieter->fields())), ...array_merge(...array_column($anbieter->controlUnits(), "fields")), ...$anbieter->controlActions()] as $feld) { if (!isset($karte[$feld])) { $offen[] = "$typ.$feld"; } }
        }
        $karte = FieldGroups::map("faq-eintrag");
        foreach (array_merge(array_diff(array_keys(ContentEntryService::FIELDS), ["custom_fields_json"]), ["published_date", "published_time", "status", "featured_image_temp_path", "custom_fields", "seo_en", "meta_title", "og_image", "source_state"]) as $feld) { if (!isset($karte[$feld])) { $offen[] = "eintrag.$feld"; } }
        $system = [];
        foreach (["posts", "pages", "content_entries"] as $tabelle) { foreach (Database::instance()->get_col("SHOW COLUMNS FROM cms_$tabelle") as $spalte) { if (FieldGroups::column($spalte) === FieldGroups::SYSTEM) { $system[$spalte] = 1; } } }
        ksort($system); return [$offen, array_keys($system)];');
    T::same([], $result[0] ?? null, 'kein Feld ohne Gruppe');
    T::same(['author_id', 'content_type_id', 'created_at', 'expiry_notified_at', 'has_locale_de', 'has_locale_en', 'id', 'previous_status', 'review_notified_at', 'trash_slug', 'trash_slug_en', 'trashed_at', 'trashed_by', 'updated_at', 'views'], $result[1] ?? null, 'nur diese Spalten schreibt allein das CMS; eine neue Spalte gehört in FieldGroups::COLUMNS');
    $result = $run('\CMS\Hooks::addFilter(FieldGroups::FILTER, static fn (array $felder, string $typ): array => ["title" => "seo", "meine_notiz" => "tags", "falsch" => "gibtsnicht"] + $felder + ["zweites" => "custom:extra"]);
        $karte = FieldGroups::map("post"); return [$karte["title"], $karte["meine_notiz"] ?? "-", $karte["zweites"] ?? "-", $karte["falsch"] ?? "-"];');
    T::same(['title', 'tags', 'custom:extra', '-'], $result, 'der Filter ordnet eigene Felder zu, Felder des Kerns und falsche Gruppen nicht');
});

T::run('T461-48 Ohne Regel keine Abfrage und kein Schutz', static function () use ($run, $post): void {
    $result = $run($post() . '$zeile = Felder::zeile($id); FieldGuard::of($ich, RightsSubject::ofRow("post", $zeile)); Bereich::frisch(); RuleFlags::hasAreaRules(); $guard = "";
        $zahl = Bereich::abfragen(static function () use ($ich, $zeile, $id, &$guard): void { $guard = FieldGuard::of($ich, RightsSubject::ofRow("post", $zeile)); FieldGuard::targetRefusal($ich, "post", 1, 1, 2, "published"); FieldGuard::allows($ich, "edit", RightsSubject::ofRow("post", $zeile));
            ContentDraftService::getInstance()->heldByRules(new DraftKey("post", $id), $ich); });
        $gleich = Felder::modul()->save(Felder::formular($id, ["title" => "Neu", "meta_title" => "Neu Meta"]), $ich);
        return [$zahl, $guard, $gleich["message"], Felder::zeile($id)["meta_title"]];');
    T::same([0, null, 'Beitrag aktualisiert.', 'Neu Meta'], $result, 'wie in 4.6.0');
    $result = $run('Bereich::regel(["role" => "author"], []); ' . $post() . 'return [FieldGuard::of($ich, RightsSubject::ofRow("post", Felder::zeile($id)))];');
    T::same([null], $result, 'Regeln einer anderen Rolle schützen nichts');
});

T::run('T461-11, T461-12, T461-13 Kategorien', static function () use ($run, $rule, $post, $technik, $recht, $news, $has): void {
    $result = $run($rule() . $post() . "\$antwort = Felder::modul()->save(Felder::formular(\$id, ['title' => 'Neu', 'category_id' => '{$technik}']), \$ich); return [\$antwort, Felder::zeile(\$id), Felder::versionen(\$id)];");
    T::same('target', $result[0]['code'] ?? null, 'T461-11 Wechsel in eine fremde Kategorie abgelehnt');
    T::check(str_contains($has($result[0], 'error'), 'Technik'), 'die Meldung nennt die Kategorie', $has($result[0], 'error'));
    T::same(['Alt', $news, 0], [$result[1]['title'], (int) $result[1]['category_id'], $result[2]], 'nichts geschrieben');
    $result = $run($rule() . "\$id = Bereich::beitrag({$technik}, \$ich, 'posts', ['title' => 'Fremd']); \$antwort = Felder::modul()->save(Felder::formular(\$id, ['title' => 'Neu', 'category_id' => '{$news}']), \$ich); return [\$antwort['success'], Felder::zeile(\$id)['title']];");
    T::same([false, 'Fremd'], $result, 'T461-12 fremder Beitrag mit gefälschter Kategorie abgelehnt');
    $result = $run($rule() . $post() . "Database::instance()->execute('INSERT INTO cms_post_category_rel (post_id, category_id) VALUES (?, ?), (?, ?)', [\$id, {$news}, \$id, {$technik}]);
        \$antwort = Felder::modul()->save(Felder::formular(\$id, ['title' => 'Neu', 'additional_category_ids' => ['{$recht}']]), \$ich); return [\$antwort['message'] ?? \$antwort, Felder::modul()->currentFields(\$id)['additional_category_ids'], Felder::zeile(\$id)['title']];");
    T::same([[$technik], 'Neu'], array_slice($result, 1), 'T461-13 fremde Zusatzkategorie bleibt, neue fremde kommt nicht dazu');
    T::check(str_contains((string) json_encode($result[0], JSON_UNESCAPED_UNICODE), 'Kategorie'), 'der Hinweis nennt es', (string) json_encode($result[0], JSON_UNESCAPED_UNICODE));
    $result = $run($rule() . $post() . "\\CMS\\Hooks::addFilter('cms_prepare_post_save_payload', static fn (array \$werte): array => ['category_id' => {$technik}] + \$werte);
        \$antwort = Felder::modul()->save(Felder::formular(\$id, ['title' => 'Neu']), \$ich); return [\$antwort['code'] ?? '', Felder::zeile(\$id)['title']];");
    T::same(['target', 'Alt'], $result, 'S461-03 auch ein Filter verschiebt nicht aus dem Bereich');
    $result = $run($rule() . "\$antwort = Felder::modul()->save(['title' => 'Neu', 'content' => '', 'status' => 'draft', 'category_id' => '{$technik}'], \$ich); \$ohne = Felder::modul()->save(['title' => 'Neu', 'content' => '', 'status' => 'draft'], \$ich);
        \$gut = Felder::modul()->save(['title' => 'Ganz neu', 'content' => '', 'status' => 'draft', 'category_id' => '{$news}'], \$ich); return [\$antwort['code'] ?? '', \$ohne['code'] ?? '', \$gut['success'], Felder::zeile((int) (\$gut['id'] ?? 0))['slug'] ?? ''];");
    T::same(['target', 'target', true, 'ganz-neu'], $result, 'neue Beiträge nur im eigenen Bereich');
});

T::run('T461-14 Nur Englisch', static function () use ($run, $rule, $post, $has): void {
    $result = $run($rule(null, '["en"]') . $post() . '$vorher = Felder::zeile($id); $antwort = Felder::modul()->save(Felder::formular($id, ["title_en" => "New", "content_en" => Felder::text("English")], sprache: "en"), $ich); $nachher = Felder::zeile($id);
        $deutsch = Felder::modul()->save(Felder::formular($id, ["title" => "Anders", "content" => Felder::text("Anders")]), $ich); $zeile = Felder::zeile($id);
        $felder = array_flip(["title", "slug", "content", "excerpt", "meta_title", "category_id", "tags", "featured_image", "published_at"]);
        return [$antwort, array_intersect_key($vorher, $felder) === array_intersect_key($nachher, $felder), $nachher["title_en"], $deutsch, array_intersect_key($vorher, $felder) === array_intersect_key($zeile, $felder)];');
    T::same([true, true, 'New'], [$result[0]['success'] ?? null, $result[1], $result[2]], 'Englisch gespeichert, Deutsch Byte für Byte gleich');
    T::check(!str_contains($has($result[0]), 'Nicht geändert'), 'ohne Abweichung kein Hinweis', $has($result[0]));
    T::same(true, $result[4], 'deutsche Eingaben ändern nichts');
    T::check(str_contains($has($result[3]), 'Titel (Deutsch), Text (Deutsch)'), 'der Hinweis nennt Felder und Sprache', $has($result[3]));
});

$locked = '["title","text","excerpt","category","slug"]';
T::run('T461-15 bis T461-18 Gesperrte Felder', static function () use ($run, $rule, $post, $locked, $has): void {
    $result = $run($rule($locked) . $post(['tags' => '']) . '$modul = Felder::modul(); $mit = $modul->save(Felder::formular($id, ["title" => "Neu", "meta_title" => "Anders", "og_title" => "Anders"]), $ich); $a = Felder::zeile($id); $seo = \CMS\Services\SEOService::getInstance()->getContentMeta("post", $id);
        $ohne = $modul->save(Felder::formular($id, ["title" => "Neuer"]), $ich); $b = Felder::zeile($id);
        $form = Felder::formular($id, ["title" => "Noch neuer"]); unset($form["meta_title"], $form["meta_description"], $form["tags"], $form["featured_image"], $form["post_template"], $form["author_display_name"]); $fehlt = $modul->save($form, $ich); $c = Felder::zeile($id);
        return [$mit, $a["title"], $a["meta_title"], $seo["og_title"] ?? "", $ohne, $b["title"], $b["meta_title"], $fehlt, $c["title"], $c["meta_title"], $c["meta_description"], $c["excerpt"]];');
    T::same(['Neu', 'Metatitel', ''], [$result[1], $result[2], $result[3]], 'T461-15 SEO bleibt, der Titel nicht (T461-17)');
    T::same('Beitrag aktualisiert. Nicht geändert, weil deine Rolle sie nur lesen darf: SEO.', $has($result[0]), 'der Hinweis nennt SEO');
    T::same(['Beitrag aktualisiert.', 'Neuer', 'Metatitel'], [$has($result[4]), $result[5], $result[6]], 'ohne Abweichung kein Hinweis');
    T::same(['Beitrag aktualisiert.', 'Noch neuer', 'Metatitel', 'Beschreibung', "Kurz"], [$has($result[7]), $result[8], $result[9], $result[10], trim((string) $result[11])], 'T461-16 fehlende gesperrte Felder bleiben');
    $result = $run($rule($locked) . $post(['excerpt' => 'Kurz']) . 'Felder::alt($id); $vorher = Felder::versionen($id); $zeile = Felder::zeile($id);
        $antwort = Felder::modul()->save(Felder::formular($id, ["meta_title" => "Anders", "author_display_name" => "Jemand", "expires_date" => "2031-01-01"]), $ich); return [$antwort, Felder::versionen($id) - $vorher, Felder::zeile($id) === $zeile];');
    T::same([0, true], [$result[1], $result[2]], 'T461-18 nur Gesperrtes geändert: keine Version, Zeile samt updated_at gleich');
    T::check(str_contains($has($result[0]), 'SEO, Autorenzeile, Termine'), 'Reihenfolge der Gruppen', $has($result[0]));
    $result = $run($rule('["seo"]') . $post(['content' => 'Nur <b>HTML</b>  von früher', 'title' => 'Zwei  Leerzeichen', 'tags' => 'x , y']) . '$vorher = Felder::zeile($id); $antwort = Felder::modul()->save(Felder::formular($id, ["title" => "Weg", "slug" => "weg", "content" => Felder::text("Weg"), "meta_title" => "Darf"]), $ich); $zeile = Felder::zeile($id);
        $gleich = array_diff_key($zeile, ["meta_title" => 1, "updated_at" => 1]) === array_diff_key($vorher, ["meta_title" => 1, "updated_at" => 1]); return [$antwort, $gleich, $zeile["meta_title"]];');
    T::same([true, 'Darf'], [$result[1], $result[2]], 'gesperrte Spalten bleiben Byte für Byte gleich, auch wenn die Bereinigung sie ändern würde');
    $result = $run($rule($locked) . $post() . '$form = Felder::formular($id, ["title" => "Neu", "fremdes_feld" => "x"]); $gesehen = null; \CMS\Hooks::addAction("cms_after_post_save", static function (int $id, array $werte, array $post) use (&$gesehen): void { $gesehen = $post; }, 5, 3);
        Felder::modul()->save($form, $ich); return [isset($gesehen["title"]), isset($gesehen["fremdes_feld"])];');
    T::same([true, false], $result, 'ein Feld ohne Gruppe erreicht auch den Hook nicht');
});

T::run('Status und Termin gehören zu „veröffentlichen“', static function () use ($run, $rule, $post, $has): void {
    $result = $run($rule(null, null, 'view,create,edit') . $post() . '$modul = Felder::modul(); $antwort = $modul->save(Felder::formular($id, ["title" => "Neu", "publish_intent" => "publish", "publish_date" => "2026-01-02", "publish_time" => "10:00"]), $ich); $zeile = Felder::zeile($id);
        $plan = $modul->save(Felder::formular($id, ["status" => "draft", "publish_intent" => "schedule", "publish_date" => "", "publish_time" => ""]), $ich); return [$antwort, $zeile["status"], $zeile["published_at"], $plan["success"], Felder::zeile($id)["status"]];');
    T::same(['pending', false, true, 'pending'], [$result[1], $result[2] === '2026-01-02 10:00:00', $result[3], $result[4]], 'eingereicht statt veröffentlicht, ohne den eingetragenen Termin');
    T::check(str_contains($has($result[0]), 'Veröffentlichungsdatum'), 'der Hinweis nennt den Termin', $has($result[0]));
    $result = $run($rule(null, null, 'view,create,edit') . $post(['status' => 'published', 'published_at' => '2026-01-01 08:00:07']) . '$antwort = Felder::modul()->save(Felder::formular($id, ["title" => "Neu"]), $ich); return [$antwort["held"] ?? false, Felder::zeile($id)["title"], Felder::fassung($id)["title"] ?? ""];');
    T::same([true, 'Alt', 'Neu'], $result, 'bei einem öffentlichen Beitrag entsteht eine Arbeitsfassung');
});

T::run('T461-19, T461-20 Gemeinsame Arbeitsfassung', static function () use ($run, $rule, $post, $locked, $editor, $second, $has): void {
    $site = $run($rule('["seo"]', null, 'view,create,edit,publish', 'post', 'author') . str_replace('Bereich::leeren(); ', '', $rule($locked)) . $post(['status' => 'published', 'published_at' => '2026-01-01 08:00:00']) . '
        $drafts = ContentDraftService::getInstance(); $key = new DraftKey("post", $id); $version = $drafts->providerFor($key); $v = \CMS\Services\Content\Drafts\DraftFields::version($version, $key, $version->currentFields($key));
        $antwort = $drafts->save($key, ["title" => "Titel von eins", "meta_title" => "Verboten"], $ich, "de", $v); return [$id, $antwort["success"], $antwort["message"] ?? $antwort, Felder::fassung($id)];');
    $id = (int) $site[0];
    T::same(['Titel von eins', 'Metatitel'], [$site[3]['title'] ?? '', $site[3]['meta_title'] ?? ''], 'gesperrtes Feld kommt nicht in die Fassung');
    T::check(str_contains((string) json_encode($site[2], JSON_UNESCAPED_UNICODE), 'nur lesen darf: SEO.'), 'mit Hinweis', (string) json_encode($site[2], JSON_UNESCAPED_UNICODE));
    $result = $run("\$id = {$id};" . '$drafts = ContentDraftService::getInstance(); $key = new DraftKey("post", $id); $v = $drafts->find($key)->version; $antwort = $drafts->save($key, ["title" => "Verboten", "meta_title" => "Meta von zwei"], $ich, "de", $v);
        $weg = $drafts->discard($key, $ich, $drafts->find($key)->version); return [$antwort["success"], Felder::fassung($id), $weg, Felder::fassung($id) !== null];', 'author', $second);
    T::same(['Titel von eins', 'Meta von zwei'], [$result[1]['title'] ?? '', $result[1]['meta_title'] ?? ''], 'T461-19 beide Änderungen stehen in der Fassung');
    T::same([false, true], [$result[2]['success'] ?? null, $result[3]], 'T461-20 Verwerfen mit fremden Änderungen abgelehnt');
    T::check(str_contains($has($result[2], 'error'), 'Titel'), 'die Meldung nennt das Feld', $has($result[2], 'error'));
    $result = $run("\$id = {$id};" . '$drafts = ContentDraftService::getInstance(); $key = new DraftKey("post", $id); $antwort = $drafts->publish($key, $ich, $drafts->find($key)->version); $zeile = Felder::zeile($id); return [$antwort["success"], $zeile["title"], $zeile["meta_title"]];');
    T::same([true, 'Titel von eins', 'Meta von zwei'], $result, 'veröffentlichen verlangt kein Schreibrecht je Feld');
});

T::run('Arbeitsfassung: veröffentlichen, Kategorie und Widersprüche', static function () use ($run, $rule, $post, $technik, $locked, $has): void {
    $public = ['status' => 'published', 'published_at' => '2026-01-01 08:00:00'];
    $save = '$drafts = ContentDraftService::getInstance(); $key = new DraftKey("post", $id); $p = $drafts->providerFor($key); $version = static fn (): string => $drafts->find($key)?->version ?? \CMS\Services\Content\Drafts\DraftFields::version($p, $key, $p->currentFields($key));';
    $result = $run($rule() . $post($public) . $save . "\$antwort = \$drafts->save(\$key, ['title' => 'Neu', 'category_id' => '{$technik}'], \$ich, 'de', \$version()); return [\$antwort['code'] ?? '', Felder::fassung(\$id)];");
    T::same(['target', null], $result, 'fremde Kategorie kommt nicht in die Arbeitsfassung');
    $result = $run($rule(null, null, 'view,edit') . str_replace('Bereich::leeren(); ', '', $rule(null, '["en"]')) . $post($public) . $save . '$drafts->save($key, ["title_en" => "New"], $ich, "en", $version()); $en = $drafts->publish($key, $ich, $version()); $a = Felder::zeile($id)["title_en"];
        $drafts->save($key, ["title" => "Neu"], $ich, "de", $version()); $de = $drafts->publish($key, $ich, $version()); return [$en["success"], $a, $de, Felder::zeile($id)["title"], $drafts->heldByRules($key, $ich)];');
    T::same([true, 'New', 'Alt', 'some'], [$result[0], $result[1], $result[3], $result[4]], 'nur Änderungen der erlaubten Sprache erscheinen');
    T::check(str_contains($has($result[2], 'error'), 'Deutsch'), 'die Meldung nennt die Sprache', $has($result[2], 'error'));
    $result = $run($rule($locked) . $post($public) . $save . 'Bereich::leeren(); $drafts->save($key, ["title" => "Mein Titel", "meta_title" => "Fassung"], $ich, "de", $version());
        Database::instance()->execute("UPDATE cms_posts SET meta_title = ? WHERE id = ?", ["Veröffentlicht", $id]); ' . $rule($locked) . '$frage = $drafts->save($key, ["title" => "Mein Titel 2"], $ich, "de", $version()); return [$frage, Felder::fassung($id)];');
    T::same([true, 'Veröffentlicht', 'Mein Titel 2'], [$result[0]['success'] ?? null, $result[1]['meta_title'] ?? '', $result[1]['title'] ?? ''], 'im Widerspruch gilt bei gesperrten Feldern der veröffentlichte Wert, ohne Rückfrage');
    T::check(str_contains($has($result[0]), 'veröffentlichte Wert') && str_contains($has($result[0]), 'Meta'), 'die Meldung sagt es', $has($result[0]));
});

T::run('T461-21 Version wiederherstellen', static function () use ($run, $rule, $post, $technik, $news, $locked, $has): void {
    $setup = 'Bereich::leeren(); ' . $post() . "\$modul = Felder::modul(); \$modul->save(Felder::formular(\$id, ['title' => 'Damals', 'meta_title' => 'Damals Meta', 'category_id' => '{$technik}']), \$ich); \$alt = (int) Database::instance()->get_var('SELECT MAX(id) FROM cms_post_revisions WHERE post_id = ?', [\$id]);
        \$modul->save(Felder::formular(\$id, ['title' => 'Heute', 'meta_title' => 'Heute Meta', 'category_id' => '{$news}']), \$ich); ";
    $result = $run($setup . $rule($locked) . '$antwort = Felder::modul()->restorePostRevision($id, $alt, $ich); return [$antwort, Felder::zeile($id)];');
    T::same(['Damals', 'Heute Meta', $news], [$result[1]['title'] ?? '', $result[1]['meta_title'] ?? '', (int) ($result[1]['category_id'] ?? 0)], 'nur erlaubte Felder, die Kategorie bleibt');
    T::check(str_contains($has($result[0]), 'SEO, Kategorie.'), 'der Hinweis nennt den Rest', $has($result[0]));
    $result = $run($setup . "Database::instance()->execute(\"UPDATE cms_posts SET status = 'published', published_at = '2026-01-01 08:00:00' WHERE id = ?\", [\$id]); " . $rule($locked) . '$antwort = Felder::modul()->loadRevisionIntoDraft($id, $alt, $ich, Felder::stand($id, $ich)); $fassung = Felder::fassung($id); return [$antwort, $fassung];');
    T::same(['Damals', 'Heute Meta', $news], [$result[1]['title'] ?? '', $result[1]['meta_title'] ?? '', (int) ($result[1]['category_id'] ?? 0)], 'ebenso in der Arbeitsfassung');
    T::check(str_contains(implode(' ', $result[0]['details'] ?? []), 'SEO, Kategorie.'), 'mit Hinweis', (string) json_encode($result[0], JSON_UNESCAPED_UNICODE));
});

T::run('T461-22 Deutsch nach Englisch', static function () use ($run, $rule, $post, $news, $has): void {
    foreach (['post' => $rule(null, '["de"]') . $post(), 'page' => $rule(null, '["de"]', type: 'page') . "\$id = Bereich::beitrag({$news}, \$ich, 'pages', ['title' => 'Alt', 'content' => Felder::text('Alt')]);"] as $type => $setup) {
        $result = $run($setup . "\$vorher = Felder::zeile(\$id, '{$type}'); \$antwort = Felder::modul('{$type}')->copyGermanToEnglish(\$id, \$ich); return [\$antwort, Felder::zeile(\$id, '{$type}') === \$vorher];");
        T::same([false, true], [$result[0]['success'] ?? null, $result[1] ?? null], "{$type}: ohne Englisch abgelehnt");
        T::check(str_contains($has($result[0], 'error'), 'Titel'), 'die Meldung nennt die Felder', $has($result[0], 'error'));
    }
});

T::run('T461-46 Regel geändert, während der Editor offen ist', static function () use ($run, $rule, $post, $locked, $recht, $has): void {
    $result = $run('Bereich::leeren(); ' . $post() . '$form = Felder::formular($id, ["title" => "Neu", "meta_title" => "Anders"]); ' . $rule($locked) . '$a = Felder::modul()->save($form, $ich); $zeile = Felder::zeile($id);'
        . "Bereich::leeren(); Bereich::regel([], [{$recht}]); \$b = Felder::modul()->save(\$form, \$ich); return [\$a, \$zeile['meta_title'], \$b['success'], Felder::zeile(\$id)['title']];");
    T::same(['Metatitel', false, 'Neu'], array_slice($result, 1), 'das nächste Speichern prüft die neue Regel');
});

T::run('Automatisches Speichern und Konflikt', static function () use ($run, $rule, $post, $locked): void {
    $result = $run($rule($locked) . $post() . '$antwort = Felder::modul()->autosave(Felder::formular($id, ["title" => "Auto", "meta_title" => "Anders"]), $ich); $zeile = Felder::zeile($id); return [$antwort["success"], $zeile["title"], $zeile["meta_title"]];');
    T::same([true, 'Auto', 'Metatitel'], $result, 'automatisches Speichern lässt Gesperrtes stehen');
    $result = $run($rule($locked) . $post() . '$sperren = \CMS\Services\Content\EditLockService::getInstance(); $form = Felder::formular($id, ["edit_base_version" => $sperren->version("post", $id)]);
        Database::instance()->execute("UPDATE cms_posts SET meta_title = ?, tags = ? WHERE id = ?", ["Von anderen", "", $id]); $antwort = Felder::modul()->save($form, $ich); $frage = Felder::modul()->save(["title" => "Meiner"] + $form, $ich);
        return [$antwort["success"], Felder::zeile($id)["meta_title"], $frage["code"] ?? ""];');
    T::same([true, 'Von anderen', 'edit_conflict'], $result, 'keine Rückfrage, wenn sich nur Gesperrtes geändert hat');
});

T::run('Mitgliederformular eines Plugins und Version einer Seite', static function () use ($run, $rule, $post, $locked, $news, $technik, $has): void {
    $result = $run($rule('["text"]') . $post() . "\$a = Felder::modul()->saveMemberDraft(['id' => (string) \$id, 'title' => 'Weg', 'content' => Felder::text('Neu'), 'status' => 'draft', 'category_id' => '{$news}'], \$ich); \$z = Felder::zeile(\$id);
        \$b = Felder::modul()->saveMemberDraft(['id' => (string) \$id, 'title' => 'Weg', 'content' => Felder::text('Fremd'), 'status' => 'draft', 'category_id' => '{$technik}'], \$ich); return [\$a, \$z['title'], str_contains(\$z['content'], 'Neu'), \$z['meta_title'], (int) Felder::zeile(\$id)['category_id']];");
    T::same(['Alt', true, 'Metatitel', $news], array_slice($result, 1), 'saveMemberDraft() schützt dieselben Felder');
    T::check(str_contains($has($result[0]), 'Titel'), 'mit Hinweis', $has($result[0]));
    $result = $run('Bereich::leeren(); ' . "\$id = Bereich::beitrag({$news}, \$ich, 'pages', ['title' => 'Damals', 'content' => Felder::text('Damals')]); \$modul = Felder::modul('page');
        \$modul->save(Felder::formular(\$id, ['title' => 'Heute', 'content' => Felder::text('Heute')], 'page'), \$ich); \$alt = (int) Database::instance()->get_var('SELECT MIN(id) FROM cms_page_revisions WHERE page_id = ?', [\$id]);
        Database::instance()->execute(\"UPDATE cms_pages SET status = 'published', published_at = '2026-01-01 08:00:00' WHERE id = ?\", [\$id]); " . $rule('["text"]', type: 'page') . '$antwort = $modul->loadRevisionIntoDraft($id, $alt, $ich, Felder::stand($id, $ich, "page")); $f = Felder::fassung($id, "page"); return [$antwort, $f["title"] ?? "", str_contains($f["content"] ?? "", "Damals")];');
    T::same(['Heute', true], array_slice($result, 1), 'aus der Version einer Seite kommt nur Erlaubtes');
    T::check(str_contains(implode(' ', $result[0]['details'] ?? []), 'nur lesen darf: Titel.'), 'mit Hinweis', (string) json_encode($result[0], JSON_UNESCAPED_UNICODE));
});

T::run('Seiten', static function () use ($run, $rule, $locked, $news, $technik, $has): void {
    $page = "\$id = Bereich::beitrag({$news}, \$ich, 'pages', ['title' => 'Alt  Seite', 'content' => Felder::text('Alt'), 'hide_title' => 1, 'meta_title' => 'Meta', 'page_template' => 'page-gibtsnicht']);\n";
    $result = $run($rule('["text"]', type: 'page') . $page . '$antwort = Felder::modul("page")->save(Felder::formular($id, ["title" => "Weg", "content" => Felder::text("Neu"), "meta_title" => "Weg"], "page"), $ich); return [$antwort, Felder::zeile($id, "page")];');
    T::same([true, 'Alt  Seite', 1, 'Meta', 'page-gibtsnicht', true], [$result[0]['success'] ?? $result[0], $result[1]['title'], (int) $result[1]['hide_title'], $result[1]['meta_title'], $result[1]['page_template'], str_contains($result[1]['content'], 'Neu')], 'gesperrte Spalten bleiben, auch eine Vorlage, die das Theme nicht kennt');
    T::check(str_contains($has($result[0]), 'Titel, SEO.'), 'Hinweis', $has($result[0]));
    $result = $run($rule('["text"]', type: 'page') . $page . 'Felder::alt($id, "page"); $vorher = Felder::zeile($id, "page"); $v = Felder::versionen($id, "page"); $antwort = Felder::modul("page")->save(Felder::formular($id, ["title" => "Weg"], "page"), $ich); return [$antwort["success"], $vorher === Felder::zeile($id, "page"), Felder::versionen($id, "page") - $v];');
    T::same([true, true, 0], $result, 'T461-18 nur Gesperrtes geändert: nichts geschrieben');
    $result = $run($rule(type: 'page') . "\$id = Bereich::beitrag({$technik}, \$ich, 'pages', ['title' => 'Fremd']); \$modul = Felder::modul('page'); \$a = \$modul->save(Felder::formular(\$id, ['title' => 'Neu', 'category_id' => '{$news}'], 'page'), \$ich); \$b = \$modul->copyGermanToEnglish(\$id, \$ich); \$c = \$modul->previewRow(Felder::formular(\$id, [], 'page'), \$ich);
        {$page} \$d = \$modul->save(Felder::formular(\$id, ['category_id' => '{$technik}', 'page_template' => ''], 'page'), \$ich); return [\$a['success'], \$b['success'], isset(\$c['error']), \$d['code'] ?? \$d];");
    T::same([false, false, true, 'target'], $result, 'fremde Seiten und fremde Zielkategorie abgelehnt');
});

T::run('Eigene Einträge', static function () use ($run, $site, $has): void {
    $pdo = $site->pdo();
    $setup = '$typ = ContentTypeRepository::getInstance()->byKey("termin"); $db = Database::instance();';
    $pdo->exec("INSERT INTO cms_content_types (slug, label, route_prefix) VALUES ('termin', 'Termine', 'termine')");
    $site->grant('editor', 'manage_content_termin');
    $entry = $setup . '$id = Bereich::beitrag(null, $ich, "content_entries", ["content_type_id" => $typ->id, "title" => "Alt  Eintrag", "title_en" => "Old", "excerpt" => "Kurz", "content" => Felder::text("Alt")]); $dienst = ContentEntryService::getInstance(); $form = static fn (array $w = []): array => $w + array_map(strval(...), array_intersect_key(Felder::zeile($id, "termin"), array_flip(["title", "title_en", "slug", "slug_en", "content", "content_en", "excerpt", "excerpt_en", "featured_image", "status"])));';
    $rule = static fn (string $fields, string $actions = 'view,create,edit,publish'): string => 'Bereich::leeren(); Bereich::regel(["content_type" => "termin", "category_mode" => "all", "actions" => "' . $actions . '", "fields_json" => ' . var_export($fields, true) . ']);';
    $result = $run($entry . $rule('["text"]') . '$antwort = $dienst->save($typ, $id, $form(["title" => "Weg", "content" => Felder::text("Neu")]), $ich); $z = Felder::zeile($id, "termin"); return [$antwort, $z["title"], str_contains($z["content"], "Neu")];');
    T::same(['Alt  Eintrag', true], array_slice($result, 1), 'gesperrter Titel bleibt');
    T::same('Eintrag gespeichert. Nicht geändert, weil deine Rolle sie nur lesen darf: Titel.', $has($result[0]), 'mit Hinweis');
    $result = $run($entry . $rule('["text"]') . 'Felder::alt($id, "termin"); $vorher = Felder::zeile($id, "termin"); $v = Felder::versionen($id, "termin"); $antwort = $dienst->save($typ, $id, $form(["title" => "Weg"]), $ich); $neu = $dienst->save($typ, 0, ["title" => "Neu"], $ich);
        return [$antwort["success"], Felder::zeile($id, "termin") === $vorher, Felder::versionen($id, "termin") - $v, $neu["code"] ?? $neu];');
    T::same([true, true, 0, 'field'], $result, 'nur Gesperrtes geändert: nichts geschrieben; ohne Titel kein neuer Eintrag');
    $result = $run($entry . 'Bereich::leeren(); $dienst->save($typ, $id, $form(["title" => "Damals", "excerpt" => "Damals", "slug" => "damals"]), $ich); $alt = (int) $db->get_var("SELECT MAX(id) FROM cms_content_entry_revisions WHERE entry_id = ?", [$id]); $dienst->save($typ, $id, $form(["title" => "Heute", "excerpt" => "Heute", "slug" => "heute"]), $ich);'
        . $rule('["title"]') . '$antwort = $dienst->restoreRevision($typ, $id, $alt, $ich); $z = Felder::zeile($id, "termin"); return [$antwort, $z["title"], $z["excerpt"], $z["slug"]];');
    T::same(['Damals', 'Heute', 'heute'], array_slice($result, 1), 'T461-21 wiederhergestellt wird nur Erlaubtes');
    T::check(str_contains($has($result[0]), 'Adresse (Slug), Auszug'), 'mit Hinweis', $has($result[0]));
    $result = $run($entry . $rule('["title"]', 'view') . '$a = $dienst->save($typ, $id, $form(["title" => "Neu"]), $ich); $b = $dienst->save($typ, 0, ["title" => "Neu"], $ich); return [$a["success"], $b["success"], Felder::zeile($id, "termin")["title"]];');
    T::same([false, false, 'Alt  Eintrag'], $result, 'ohne „bearbeiten“ und „anlegen“ abgelehnt');
    $result = $run($entry . $rule('["title"]', 'view,edit') . '$db->execute("UPDATE cms_content_entries SET status = \'published\', published_at = \'2026-01-01 08:00:00\' WHERE id = ?", [$id]); $a = $dienst->save($typ, $id, $form(["title" => "Neu", "excerpt" => "Weg"]), $ich); return [$a, Felder::zeile($id, "termin")["title"], Felder::fassung($id, "content_entry")];');
    T::same([true, 'Alt  Eintrag', 'Neu', 'Kurz'], [$result[0]['held'] ?? null, $result[1], $result[2]['title'] ?? '', $result[2]['excerpt'] ?? ''], 'ohne „veröffentlichen“ in die Arbeitsfassung');
});

T::run('Eigene Felder je Gruppe', static function () use ($run, $rule, $post, $pdo, $has): void {
    $pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json) VALUES (1000, 'Angaben', 'angaben', '[\"post\"]'), (1001, 'Technik', 'technik', '[\"post\"]')");
    $pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1000, 'Hinweis', 'hinweis', 'text'), (1001, 'Modell', 'modell', 'text')");
    $setup = 'Bereich::leeren(); ' . $post() . '$modul = Felder::modul(); $felder = static fn (string $a, string $b): array => ["custom_fields" => ["hinweis" => $a, "modell" => $b]]; $werte = static function () use ($id): array { $json = json_decode((string) Felder::zeile($id)["custom_fields_json"], true); return [$json["fields"]["hinweis"] ?? $json["values"]["hinweis"] ?? $json["hinweis"] ?? $json, $json["fields"]["modell"] ?? $json["values"]["modell"] ?? $json["modell"] ?? null]; };
        $modul->save(Felder::formular($id, $felder("A1", "M1")), $ich); $alt = (int) Database::instance()->get_var("SELECT MAX(id) FROM cms_post_revisions WHERE post_id = ?", [$id]); $modul->save(Felder::formular($id, $felder("A2", "M2")), $ich);';
    $result = $run($setup . $rule('["title","custom:angaben"]') . '$antwort = $modul->save(Felder::formular($id, $felder("A3", "M3")), $ich); $a = $werte(); $fehlt = $modul->save(Felder::formular($id, ["title" => "Neu"]), $ich); $zurueck = $modul->restorePostRevision($id, $alt, $ich); return [$antwort, $a, $fehlt["message"], $zurueck, $werte()];');
    T::same(['A3', 'M2'], $result[1], 'nur die erlaubte Feldgruppe');
    T::check(str_contains($has($result[0]), 'nur lesen darf: Eigene Felder (technik).'), 'der Hinweis nennt die Gruppe', $has($result[0]));
    T::same(['A1', 'M2'], $result[4], 'auch beim Wiederherstellen');
    $result = $run($setup . $rule('["title"]') . '$antwort = $modul->save(Felder::formular($id, $felder("A3", "M3")), $ich); return [$antwort, $werte()];');
    T::same(['A2', 'M2'], $result[1], 'ohne eine Gruppe bleiben alle');
    T::check(str_contains($has($result[0]), 'nur lesen darf: Eigene Felder.'), 'Hinweis ohne Namen', $has($result[0]));
});

T::run('Im Browser: Speichern und Ablehnung', static function () use ($run, $rule, $post, $site, $technik, $locked, $pdo): void {
    $id = (int) $run($rule($locked) . $post() . 'return [$id];')[0];
    $jar = (string) $site->login('felder-editor', 'Passwort-123!');
    $path = '/admin/posts?action=edit&id=' . $id;
    $send = static function (array $values) use ($site, $jar, $path, $id): string {
        $page = $site->request($path, $jar)['body'];
        $fields = ['csrf_token' => LiveSite::csrfToken($page, 'id="postForm"'), 'action' => 'save', 'id' => (string) $id, 'editor_locale' => 'de', 'status' => 'draft', 'seo_form_complete' => '1'] + $values;
        $answer = $site->request('/admin/posts', $jar, $fields);

        return html_entity_decode($answer['body'] . $site->request($path, $jar)['body'], ENT_QUOTES);
    };
    $body = $send(['title' => 'Aus dem Browser', 'meta_title' => 'Anders', 'category_id' => '1', 'content' => '{"time":1,"blocks":[],"version":"2.0"}']);
    T::same(['Aus dem Browser', 'Metatitel'], $pdo->query("SELECT title, meta_title FROM cms_posts WHERE id = {$id}")->fetch(PDO::FETCH_NUM), 'gespeichert ohne SEO');
    T::check(str_contains($body, 'nur lesen darf: SEO.'), 'der Hinweis erscheint', preg_match('/.{200}nur lesen darf.{300}/su', $body, $m) === 1 ? $m[0] : mb_substr(strip_tags($body), 0, 1500));
    $body = $send(['title' => 'Bleibt im Formular', 'category_id' => (string) $technik, 'content' => '{"time":1,"blocks":[],"version":"2.0"}']);
    T::same('Aus dem Browser', $pdo->query("SELECT title FROM cms_posts WHERE id = {$id}")->fetchColumn(), 'Wechsel abgelehnt');
    T::check(str_contains($body, 'Bleibt im Formular'), 'T461-46 die Eingabe bleibt im Formular');
});

T::finish();
