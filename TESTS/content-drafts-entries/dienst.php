<?php
/** Teil von content-drafts-entries, läuft in der Testinstallation: Arbeitsfassungen eigener Einträge und der Wissensdatenbank auf der Ebene der Dienste. */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryRevisions;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\Knowledgebase\Repository\EntryRepository;

require dirname(__DIR__) . '/content-drafts/helfer.php';

$_SERVER['REQUEST_METHOD'] = 'POST';
$db = Fassung::db();
$admin = Fassung::als('admin');
$dienst = ContentDraftService::getInstance();
$typ = Fassung::typ();
\CMS\Services\RedirectService::getInstance();
$tokens = static fn (DraftKey $key, int $nutzer): array => (static fn (array $stand): array => ['draft_version' => $stand['version'], 'draft_read' => $stand['read'], 'draft_controls' => $stand['controls'], 'edit_base_version' => $dienst->providerFor($key)->formVersion($key), 'edit_session' => bin2hex(random_bytes(16))])((new DraftEditor())->state($key, $nutzer));
$tabelle = ['content_entry' => 'content_entries', 'kb_entry' => 'kb_entries'];
$beide = static function (Closure $pruefung): void {
    foreach (['content_entry' => 'Eintrag', 'kb_entry' => 'Wissensdatenbank'] as $art => $name) {
        $pruefung($art, $name);
    }
};

Fassung::teil('Veröffentlichen wie direktes Speichern', static function () use ($db, $dienst, $admin, $beide, $tabelle): void {
    $ablauf = [];
    foreach (['cms_after_content_entry_save', 'cms_knowledgebase_entry_saved', 'cms_content_status_changed'] as $haken) {
        Hooks::addAction($haken, static function (mixed ...$werte) use (&$ablauf, $haken): void {
            $ablauf[] = [$haken, count($werte)];
        }, 10, 6);
    }
    EntryRepository::instance()->saveCategory(['category_name' => 'Grundlagen']);
    $kategorie = (string) (EntryRepository::instance()->getCategories()[0]['category'] ?? '');
    $eingaben = [
        'content_entry' => ['title' => 'Vergleich neu', 'slug' => 'vergleich-neu', 'title_en' => 'Compare new', 'slug_en' => 'compare-new', 'content' => Fassung::text('Neu <b>fett</b>', 'Zweiter Absatz'), 'content_en' => Fassung::text('New text'), 'excerpt' => 'Neuer Auszug', 'excerpt_en' => 'New excerpt',
            'featured_image' => '/uploads/neu.png', 'featured_image_temp_path' => '', 'custom_fields_present' => '1', 'custom_fields' => ['preis' => '12,5', 'hinweis' => 'Neu']],
        'kb_entry' => ['title' => 'Vergleich neu', 'keyword' => 'Vergleichswort', 'slug' => 'vergleich-neu', 'category' => $kategorie, 'excerpt' => 'Neuer Auszug', 'content' => Fassung::text('Neu <b>fett</b>'), 'content_details' => Fassung::text('Neue Details'), 'content_links' => '', 'tooltip_text' => 'Neuer Tooltip', 'synonyms' => "eins\nzwei",
            'priority' => '7', 'is_case_sensitive' => '1', 'is_whole_word' => '0', 'max_links_per_page' => '3', 'expires_date' => '2098-01-01', 'expires_time' => '10:00', 'review_due_date' => '2097-01-01', 'custom_fields_present' => '1', 'custom_fields' => ['preis' => '12,5', 'hinweis' => 'Neu']],
    ];
    $beide(static function (string $art, string $name) use ($db, $dienst, $admin, $eingaben, $tabelle, &$ablauf): void {
        $id = 5000;
        $anlegen = static function () use ($db, $art, $tabelle, $id): DraftKey {
            $db->execute("DELETE FROM cms_{$tabelle[$art]} WHERE id = ?", [$id]);
            $db->execute('DELETE FROM cms_content_entry_revisions WHERE entry_id = ?', [$id]);
            $db->execute("DELETE FROM cms_redirect_rules WHERE source_path LIKE '%vergleich%' OR target_url LIKE '%vergleich%'");

            return Fassung::inhalt($art, ['id' => $id, 'title' => 'Vergleich', 'slug' => 'vergleich', 'content' => Fassung::text('Alt'), 'custom_fields_json' => '{"v":1,"fields":{"preis":1,"hinweis":"Alt"}}'] + ($art === 'kb_entry' ? ['keyword' => 'Alt', 'content_details' => Fassung::text('Alt'), 'content_links' => Fassung::text('Alter Link')] : ['title_en' => 'Compare', 'content_en' => Fassung::text('Old')]));
        };
        $ohne = static fn (?object $zeile, string ...$spalten): array => array_diff_key((array) $zeile, array_flip($spalten));
        $messen = static function (Closure $speichern) use (&$ablauf, $db, $id, $ohne, $art, $tabelle): array {
            $grenze = (int) $db->get_var('SELECT COALESCE(MAX(id), 0) FROM cms_audit_log');
            $ablauf = [];
            $antwort = $speichern();

            $werte = ['antwort' => array_intersect_key($antwort, ['success' => 1, 'message' => 1, 'id' => 1]), 'ablauf' => $ablauf, 'zeile' => $ohne($db->get_row("SELECT * FROM cms_{$tabelle[$art]} WHERE id = ?", [$id]), 'updated_at'),
                'versionen' => array_map(static fn (object $zeile): array => $ohne($zeile, 'id', 'created_at'), $db->get_results('SELECT * FROM cms_content_entry_revisions WHERE entry_id = ? ORDER BY id', [$id])),
                'weiterleitungen' => array_map(static fn (object $zeile): array => [$zeile->source_path, $zeile->target_url], $db->get_results("SELECT * FROM cms_redirect_rules WHERE source_path LIKE '%vergleich%' ORDER BY source_path")),
                'audit' => array_map(static fn (object $zeile): array => [(string) $zeile->action, (string) $zeile->description, (string) $zeile->metadata], $db->get_results("SELECT action, description, metadata FROM cms_audit_log WHERE id > ? AND action NOT LIKE 'content.draft%' ORDER BY id", [$grenze]))];

            return json_decode((string) preg_replace('/20(?:2[6-9]|3\d)-\d\d-\d\d[T ]\d\d:\d\d:\d\d/', '<jetzt>', (string) json_encode($werte, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), true);
        };
        $key = $anlegen();
        $status = $art === 'content_entry' ? ['status' => 'published', 'published_date' => '2024-02-03', 'published_time' => '04:05'] : ['is_active' => '1'];
        $direkt = $messen(static fn (): array => Fassung::speichere($key, $eingaben[$art] + $status, $admin));
        Fassung::pruefe($direkt['antwort']['success'] && $direkt['zeile']['title'] === 'Vergleich neu' && $direkt['zeile']['slug'] === 'vergleich-neu' && str_contains((string) $direkt['zeile']['custom_fields_json'], '12.5') && $direkt['ablauf'] !== [], "{$name}: direktes Speichern hat Spuren hinterlassen", $direkt);
        $key = $anlegen();
        $vorher = Fassung::zeile($key);
        $gespeichert = $dienst->save($key, $dienst->providerFor($key)->formFields($eingaben[$art]), $admin, 'de', Fassung::version($key));
        Fassung::pruefe($gespeichert['success'] && $gespeichert['conflicts'] === [], "{$name}: dieselben Eingaben als Fassung", $gespeichert['error'] ?? '');
        Fassung::gleich($vorher, Fassung::zeile($key), "{$name}: bis dahin bleibt alles, wie es war");
        $ueber = $messen(static fn (): array => $dienst->publish($key, $admin, (string) $gespeichert['version']));
        foreach ($direkt as $bereich => $soll) {
            Fassung::gleich($soll, $ueber[$bereich], "{$name}: gleich ist {$bereich}");
        }
        Fassung::gleich(null, Fassung::fassung($key), "{$name}: Fassung nach dem Veröffentlichen weg");
        $verlauf = $art === 'content_entry' ? array_column(ContentWorkflow::instance()->history('notiz', $id), 'action') : [];
        Fassung::gleich($art === 'content_entry' ? ['draft_published'] : [], $verlauf, "{$name}: Verlauf");
        Fassung::gleich(1, (int) $db->get_var("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'content.draft_published' AND entity_id = ? AND entity_type = ?", [$id, $art]), "{$name}: Veröffentlichung steht im Audit");
        $dienst->save($key, ['title' => 'Wird verworfen'], $admin, 'de', Fassung::version($key));
        $dienst->discard($key, $admin);
        Fassung::pruefe((int) $db->get_var("SELECT COUNT(*) FROM cms_audit_log WHERE action LIKE 'content.draft_discard%' AND entity_id = ? AND entity_type = ?", [$id, $art]) === 1 && Fassung::fassung($key) === null, "{$name}: Verwerfen auch");
    });
    Fassung::gleich(0, (int) $db->get_var("SELECT COUNT(*) FROM cms_content_workflow_events WHERE content_type IN ('kb_entry', '')"), 'Wissensdatenbank: kein Eintrag im Freigabeverlauf');
});

Fassung::teil('Ohne Unterschied', static function () use ($dienst, $admin): void {
    $key = Fassung::eintrag(['custom_fields_json' => '{"v":1,"fields":{"hinweis":"Alt"}}', 'content' => '<p>Alt <b>importiert</b></p><h2>Kapitel</h2>']);
    $felder = $dienst->providerFor($key)->currentFields($key);
    // So liefert die Ansicht älteren Text aus, und so kommt er vom Editor zurück.
    $felder['content'] = Fassung::neuGespeichert((string) json_encode(\CMS\Services\EditorJs\EditorJsContentNormalizer::normalize($felder['content']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $felder['content_en'] = Fassung::neuGespeichert($felder['content_en']);
    $antwort = $dienst->save($key, $felder, $admin, 'de', Fassung::version($key));
    Fassung::pruefe($antwort['success'] && $antwort['code'] === 'draft_unchanged' && Fassung::fassung($key) === null, 'Eintrag: nur geöffnet und gespeichert, keine Fassung', array_diff_key($antwort, ['fields' => 1]));
    $key = Fassung::begriff(['content' => '<p>Alt</p>', 'priority' => 100]);
    $felder = $dienst->providerFor($key)->currentFields($key);
    $felder['content'] = Fassung::neuGespeichert((string) json_encode(\CMS\Services\EditorJs\EditorJsContentNormalizer::normalize($felder['content'])));
    $antwort = $dienst->save($key, $felder, $admin, 'de', Fassung::version($key));
    Fassung::pruefe($antwort['success'] && $antwort['code'] === 'draft_unchanged' && Fassung::fassung($key) === null, 'Wissensdatenbank genauso', array_diff_key($antwort, ['fields' => 1]));
});

Fassung::teil('Unbekannte Blöcke und Bereinigung', static function () use ($dienst, $admin, $beide): void {
    $beide(static function (string $art, string $name) use ($dienst, $admin): void {
        $fremd = ['id' => 'fremd00001', 'type' => 'pluginKarte', 'data' => ['ort' => 'Berlin', 'tief' => ['a' => [1, 2]]]];
        $dokument = static fn (array ...$bloecke): string => (string) json_encode(['time' => 1, 'blocks' => $bloecke, 'version' => '2.31.0'], JSON_UNESCAPED_SLASHES);
        $absatz = static fn (string $text): array => ['id' => 'b000000001', 'type' => 'paragraph', 'data' => ['text' => $text]];
        $key = Fassung::inhalt($art, ['content' => $dokument($fremd, $absatz('Alt'))]);
        $antwort = $dienst->save($key, ['content' => $dokument($fremd, $absatz('Neu <script>alert(1)</script>'))], $admin, 'de', Fassung::version($key));
        $dienst->publish($key, $admin, (string) $antwort['version']);
        $bloecke = json_decode((string) Fassung::zeile($key)['content'], true)['blocks'] ?? [];
        Fassung::gleich([$fremd['type'], $fremd['data']], [$bloecke[0]['type'] ?? '', $bloecke[0]['data'] ?? null], "{$name}: fremder Block bleibt");
        Fassung::pruefe(!str_contains((string) Fassung::zeile($key)['content'], '<script'), "{$name}: Schadcode nicht", Fassung::zeile($key)['content']);
        $antwort = $dienst->save($key, ['content' => $dokument(['id' => 'neu0000001', 'type' => 'unterschieben', 'data' => ['x' => '<script>']])], $admin, 'de', Fassung::version($key));
        Fassung::pruefe(!str_contains((string) json_encode(Fassung::fassung($key)), 'unterschieben'), "{$name}: ein neuer unbekannter Block wird nicht angenommen", $antwort['code'] ?? '');
    });
});

Fassung::teil('Eigene Felder für eine andere Rolle', static function () use ($dienst, $admin, $db): void {
    $db->execute("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json, settings_json) VALUES (1001, 'Intern', 'intern', '[\"notiz\"]', '{\"locations\":{\"roles\":[\"admin\"]}}')");
    $db->execute("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1001, 'Gehalt', 'gehalt', 'text')");
    CustomFieldDefinitionRepository::getInstance()->forget();
    $key = Fassung::eintrag(['custom_fields_json' => '{"v":1,"fields":{"hinweis":"Alt","gehalt":"geheim-1"}}']);
    $dienst->save($key, ['custom_fields_present' => '1', 'custom_fields' => ['hinweis' => 'Alt', 'gehalt' => 'geheim-2']], $admin, 'de', Fassung::version($key));
    $redakteur = Fassung::als('redakteur');
    $editor = new DraftEditor();
    $sichtbar = json_encode([array_diff_key($editor->state($key, $redakteur), ['fields' => 1]), $editor->compare($key, $redakteur)], JSON_UNESCAPED_UNICODE);
    Fassung::pruefe(!str_contains($sichtbar, 'geheim'), 'Vergleich, Rückfragen und Prüfsummen nennen den Wert nicht', $sichtbar);
    $antwort = $dienst->save($key, $dienst->providerFor($key)->formFields(['custom_fields_present' => '1', 'custom_fields' => ['hinweis' => 'Neu', 'gehalt' => 'untergeschoben']]), $redakteur, 'de', $dienst->find($key)->version);
    $dienst->publish($key, Fassung::als('admin'), (string) $antwort['version']);
    Fassung::gleich(['gehalt' => 'geheim-2', 'hinweis' => 'Neu'], json_decode((string) Fassung::zeile($key)['custom_fields_json'], true)['fields'] ?? [], 'Der Wert der Fassung bleibt, ein untergeschobener zählt nicht');
    $db->execute('DELETE FROM cms_custom_fields WHERE group_id = 1001');
    $db->execute('DELETE FROM cms_custom_field_groups WHERE id = 1001');
    CustomFieldDefinitionRepository::getInstance()->forget();
});

Fassung::teil('Version laden', static function () use ($dienst, $admin, $typ, $tokens): void {
    $key = Fassung::eintrag(['custom_fields_json' => '{"v":1,"fields":{"hinweis":"Alt"}}']);
    $alt = Fassung::zeile($key);
    Fassung::speichere($key, ['title' => 'Zweite', 'slug' => 'zweite-fassung', 'title_en' => 'Second', 'slug_en' => $alt['slug_en'], 'content' => Fassung::text('Zweiter Text'), 'content_en' => $alt['content_en'], 'excerpt' => 'Zwei', 'excerpt_en' => 'Two', 'featured_image' => '', 'status' => 'published', 'published_date' => '2024-02-03', 'published_time' => '04:05', 'custom_fields_present' => '1', 'custom_fields' => ['hinweis' => 'Zwei', 'preis' => '2']], $admin);
    $versionen = Fassung::db()->get_col('SELECT id FROM cms_content_entry_revisions WHERE entry_id = ? ORDER BY id', [$key->id]);
    $laden = static fn (DraftKey $key, int $version, int $nutzer): array => (new ContentEntriesModule($typ, $nutzer))->handlePost(['_action' => 'draft_revision:' . $version, 'id' => (string) $key->id] + $tokens($key, $nutzer));
    $antwort = $laden($key, (int) $versionen[0], $admin);
    $felder = $dienst->find($key)?->fields ?? [];
    Fassung::pruefe($antwort['success'] && str_contains($antwort['message'], 'Arbeitsfassung'), 'geladen', array_diff_key($antwort, ['runtime_context' => 1]));
    Fassung::pruefe(str_contains($felder['content'] ?? '', 'Alter Text') && !str_contains($felder['content'], 'Zweiter'), 'Inhalt der Version', $felder['content'] ?? '');
    Fassung::gleich([$alt['title'], $alt['title_en'], $alt['excerpt'], $alt['featured_image'], 'Alt', ''], [$felder['title'] ?? '', $felder['title_en'] ?? '', $felder['excerpt'] ?? '', $felder['featured_image'] ?? '', $felder['custom_fields']['hinweis'] ?? '', (string) ($felder['custom_fields']['preis'] ?? '')], 'Texte beider Sprachen, Bild und eigene Felder der Version');
    Fassung::gleich(['zweite-fassung', 'Zweite'], [$felder['slug'] ?? '', Fassung::zeile($key)['title']], 'Slug und veröffentlichter Eintrag bleiben');
    $fremd = Fassung::eintrag();
    Fassung::pruefe(!$laden($fremd, (int) $versionen[0], $admin)['success'] && Fassung::fassung($fremd) === null, 'Version eines anderen Eintrags wird abgelehnt');
});

Fassung::teil('Rechte je Inhaltstyp', static function () use ($dienst, $db, $admin, $tokens, $typ): void {
    $ablehnung = static function (DraftKey $key, int $nutzer, string $wer) use ($dienst): void {
        $vorher = Fassung::fassung($key);
        foreach (['Speichern' => $dienst->save($key, ['title' => 'x'], $nutzer), 'Vergleichen' => $dienst->compare($key, $nutzer), 'Verwerfen' => $dienst->discard($key, $nutzer), 'Veröffentlichen' => $dienst->publish($key, $nutzer, 'x'), 'Version laden' => (new DraftEditor())->replace($key, [], ['title' => 'x'], $nutzer)] as $name => $antwort) {
            Fassung::pruefe(($antwort['code'] ?? '') === 'draft_forbidden' && !str_contains((string) json_encode($antwort), 'geheim'), "{$wer}: {$name} abgelehnt, ohne etwas zu verraten", $antwort);
        }
        Fassung::gleich([$vorher, null], [Fassung::fassung($key), (new DraftEditor())->state($key, $nutzer)], "{$wer}: Fassung unverändert und unsichtbar");
    };
    $autor = Fassung::als('autor');
    Fassung::als('admin');
    foreach ([Fassung::eintrag(), Fassung::begriff()] as $key) {
        $dienst->save($key, ['title' => 'Streng geheim'], $admin);
        Fassung::als('autor');
        $ablehnung($key, $autor, 'Autor, fremder ' . ($key->type === 'kb_entry' ? 'Begriff' : 'Eintrag'));
        Fassung::als('admin');
    }
    // Eigener Eintrag: Fassung ja, veröffentlichen nein.
    $eigen = Fassung::eintrag(['author_id' => $autor]);
    Fassung::als('autor');
    $antwort = $dienst->save($eigen, ['title' => 'Vom Autor'], $autor, 'de', Fassung::version($eigen));
    $streng = new ContentDraftService(null, new PublishGate(static fn (string $art): bool => $art === 'notiz'));
    $abgelehnt = $streng->publish($eigen, $autor, (string) $antwort['version']);
    Fassung::pruefe($antwort['success'] && $abgelehnt['code'] === 'draft_forbidden' && Fassung::zeile($eigen)['title'] !== 'Vom Autor', 'Autor, eigener Eintrag: Mit Freigabepflicht nur die Fassung', $abgelehnt);
    $antwort = $dienst->publish($eigen, $autor, (string) $antwort['version']);
    Fassung::gleich([true, 'Vom Autor', 'published'], [$antwort['success'], Fassung::zeile($eigen)['title'], Fassung::zeile($eigen)['status']], 'ohne sie wie beim direkten Speichern');
    // Delegierte Rolle: Recht nur für einen anderen Typ.
    $redakteur = Fassung::als('redakteur');
    $anderer = ContentTypeRepository::getInstance();
    $anderer->save(0, ['label' => 'Akten', 'singular' => 'Akte', 'key' => 'akte', 'route_prefix' => 'akten', 'is_active' => '1']);
    $akte = Fassung::eintrag(['content_type_id' => $anderer->byKey('akte')->id]);
    Fassung::als('admin');
    $dienst->save($akte, ['title' => 'Akte geheim'], $admin);
    Fassung::als('redakteur');
    $ablehnung($akte, $redakteur, 'Redakteur, anderer Typ');
    Fassung::pruefe((new DraftEditor())->state($eigen, $redakteur) !== null, 'Redakteur: sein Typ geht');
    $felder = $dienst->providerFor($akte)->fields()['shared'];
    Fassung::pruefe(!array_intersect(['content', 'excerpt', 'featured_image'], $felder), 'Felder richten sich nach den Bereichen des Typs', $felder);
    Fassung::als('admin');
    foreach ([Fassung::eintrag(['status' => 'draft']), Fassung::eintrag(['status' => 'trash']), Fassung::begriff(['is_active' => 0]), Fassung::begriff(['trashed_at' => '2024-01-01 00:00:00'])] as $key) {
        Fassung::gleich(null, (new DraftEditor())->state($key, $admin), 'Entwürfe, inaktive Begriffe und Papierkorb haben keine Fassung');
    }
});

Fassung::teil('Geplante Einträge und Freigabe', static function () use ($dienst, $admin, $typ, $db): void {
    $autor = Fassung::als('autor');
    $key = Fassung::eintrag(['author_id' => $autor, 'published_at' => '2098-01-01 00:00:00']);
    $antwort = $dienst->save($key, ['title' => 'Geplant neu'], $autor, 'de', Fassung::version($key));
    Fassung::pruefe(!$dienst->publish($key, $autor, (string) $antwort['version'])['success'], 'Freigegebenes ändert der Autor nicht');
    Fassung::als('admin');
    Fassung::pruefe($dienst->publish($key, $admin, (string) $antwort['version'])['success'] && Fassung::zeile($key)['title'] === 'Geplant neu' && Fassung::zeile($key)['published_at'] === '2098-01-01 00:00:00', 'Die Redaktion schon, der Termin bleibt');
    $key = Fassung::eintrag();
    $dienst->save($key, ['title' => 'Offene Fassung'], $admin);
    $db->execute("UPDATE cms_content_entries SET status = 'pending' WHERE id = ?", [$key->id]);
    $antwort = (new ContentEntriesModule($typ, $admin))->handlePost(['action' => 'workflow', 'workflow_action' => 'approve', 'id' => (string) $key->id]);
    Fassung::pruefe(!$antwort['success'] && str_contains((string) $antwort['error'], 'Arbeitsfassung') && Fassung::zeile($key)['status'] === 'pending', 'Mit offener Fassung wird nichts freigegeben', $antwort);
});

Fassung::teil('Wissensdatenbank: Pflichtangaben und Kategorie', static function () use ($dienst, $admin, $db): void {
    $key = Fassung::begriff();
    $antwort = $dienst->save($key, ['keyword' => ''], $admin, 'de', Fassung::version($key));
    Fassung::pruefe(!$antwort['success'] || !$dienst->publish($key, $admin, (string) $antwort['version'])['success'], 'Ohne Begriff wird nichts veröffentlicht', $antwort['error'] ?? '');
    Fassung::pruefe(Fassung::zeile($key)['keyword'] !== '', 'der alte bleibt');
    $key = Fassung::begriff();
    EntryRepository::instance()->saveCategory(['category_name' => 'Kurzlebig']);
    $antwort = $dienst->save($key, ['category' => 'Kurzlebig', 'title' => 'Mit Kategorie'], $admin, 'de', Fassung::version($key));
    Fassung::pruefe($antwort['success'], 'Kategorie in der Fassung', $antwort['error'] ?? '');
    $db->execute("DELETE FROM cms_kb_categories WHERE name = 'Kurzlebig'");
    Fassung::pruefe(str_contains(implode(' ', (new DraftEditor())->state($key, $admin)['notes']), 'Kurzlebig'), 'Gelöschte Kategorie: Hinweis im Editor');
    $antwort = $dienst->publish($key, $admin, $dienst->find($key)->version);
    Fassung::pruefe($antwort['success'] && Fassung::zeile($key)['title'] === 'Mit Kategorie' && (string) Fassung::zeile($key)['category'] === '', 'Veröffentlichen geht ohne sie', $antwort['error'] ?? '');
    $erste = Fassung::begriff(['slug' => 'belegt']);
    $zweite = Fassung::begriff();
    $antwort = $dienst->save($zweite, ['slug' => 'belegt'], $admin, 'de', Fassung::version($zweite));
    if ($antwort['success']) {
        $dienst->publish($zweite, $admin, (string) $antwort['version']);
    }
    Fassung::pruefe(Fassung::zeile($erste)['slug'] === 'belegt' && Fassung::zeile($zweite)['slug'] !== 'belegt', 'Ein vergebener Slug bleibt beim anderen Eintrag');
});

Fassung::teil('Löschen, Medien und Blockvorlagen', static function () use ($dienst, $admin, $db, $beide, $tabelle): void {
    $beide(static function (string $art, string $name) use ($dienst, $admin, $db, $tabelle): void {
        [$key, $bleibt] = [Fassung::inhalt($art), Fassung::inhalt($art)];
        $dienst->save($key, ['title' => 'Verwaist'], $admin);
        $dienst->save($bleibt, ['title' => 'Bleibt'], $admin);
        $db->execute("DELETE FROM cms_{$tabelle[$art]} WHERE id = ?", [$key->id]);
        Hooks::doAction('cms_cron_daily');
        Fassung::pruefe(Fassung::fassung($key) === null && Fassung::fassung($bleibt) !== null, "{$name}: täglicher Lauf entfernt nur verwaiste");

        $bild = Fassung::datei("medien/nur-{$art}.jpg");
        $key = Fassung::inhalt($art);
        $dienst->save($key, ['content' => Fassung::bild('/uploads/' . $bild)], $admin);
        \CMS\Services\Media\MediaUsageIndex::getInstance()->reindexContent($art, $key->id);
        $zaehlen = static fn (): int => (int) $db->get_var('SELECT COUNT(*) FROM cms_media_usage WHERE content_type = ? AND content_id = ? AND media_path = ?', [$art, $key->id, $bild]);
        Fassung::pruefe($zaehlen() > 0, "{$name}: Bild nur in der Fassung gilt als verwendet");
        $dienst->discard($key, $admin);
        Fassung::gleich(0, $zaehlen(), "{$name}: nach dem Verwerfen nicht mehr");
    });
    // Endgültig löschen
    $key = Fassung::eintrag();
    $dienst->save($key, ['title' => 'Wird gelöscht'], $admin);
    $papier = new \CMS\Services\Trash\EntryTrashProvider(Fassung::typ());
    $db->execute("UPDATE cms_content_entries SET status = 'trash', previous_status = 'published', trashed_at = NOW() WHERE id = ?", [$key->id]);
    Fassung::pruefe(Fassung::fassung($key) !== null, 'Eintrag: im Papierkorb bleibt die Fassung');
    $papier->deletePermanently($key->id, $admin, true);
    Fassung::pruefe(Fassung::zeile($key) === [] && Fassung::fassung($key) === null, 'Eintrag: endgültiges Löschen nimmt sie mit');
    $key = Fassung::begriff();
    $dienst->save($key, ['title' => 'Wird gelöscht'], $admin);
    EntryRepository::instance()->trashEntry($key->id, $admin);
    Fassung::pruefe(Fassung::fassung($key) !== null, 'Wissensdatenbank: im Papierkorb bleibt die Fassung');
    EntryRepository::instance()->deleteEntry($key->id);
    Fassung::pruefe(Fassung::zeile($key) === [] && Fassung::fassung($key) === null, 'Wissensdatenbank: endgültiges Löschen nimmt sie mit');

    $temp = [Fassung::datei('pages/temp/kopf.png', 'a'), Fassung::datei('pages/temp/text.png', 'b')];
    $key = Fassung::eintrag(['slug' => 'eintrag-mit-bild']);
    $fassung = $dienst->save($key, ['featured_image' => '/uploads/' . $temp[0], 'featured_image_temp_path' => $temp[0], 'content' => Fassung::bild('/uploads/' . $temp[1])], $admin, 'de', Fassung::version($key));
    Fassung::pruefe($fassung['success'] && is_file(ABSPATH . 'uploads/' . $temp[0]), 'Temporäre Bilder bleiben liegen, solange nichts veröffentlicht ist', $fassung['error'] ?? '');
    $antwort = $dienst->publish($key, $admin, (string) $fassung['version']);
    $zeile = Fassung::zeile($key);
    Fassung::pruefe($antwort['success'] && !str_contains($zeile['featured_image'] . $zeile['content'], '/temp/') && !is_file(ABSPATH . 'uploads/' . $temp[0]), 'Veröffentlichen räumt sie auf', [$antwort, $zeile['featured_image'], $zeile['content']]);
    $fremd = Fassung::datei('pages/temp/fremd.png', 'c');
    $autor = Fassung::als('autor');
    $eigen = Fassung::eintrag(['author_id' => $autor]);
    $antwort = $dienst->save($eigen, ['content' => Fassung::bild('/uploads/' . $fremd)], $autor, 'de', Fassung::version($eigen));
    Fassung::pruefe(!$antwort['success'] && Fassung::fassung($eigen) === null, 'Wer nichts hochladen darf, verweist auf keine fremde temporäre Datei', $antwort);
    Fassung::als('admin');

    $vorlagen = \CMS\Services\ReusableBlocks\ReusableBlockService::getInstance();
    $vorlage = (int) ($vorlagen->save(0, 'Hinweis', Fassung::text('Vorlagentext'), null, $admin)['id'] ?? 0);
    $dienst->save($key, ['content' => (string) json_encode(['blocks' => [['type' => 'reusableBlock', 'data' => ['id' => $vorlage]]]])], $admin);
    Fassung::pruefe($vorlage > 0 && ($vorlagen->delete($vorlage, false)['needs_confirmation'] ?? false) === true, 'Blockvorlage nur in der Fassung: Löschen fragt nach');
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
