<?php
/** Teil von content-drafts, läuft in der Testinstallation: der Dienst für Arbeitsfassungen an Beiträgen. */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ChangeSource;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftRepository;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\PostDraftProvider;

require __DIR__ . '/helfer.php';

$db = Fassung::db();
$dienst = ContentDraftService::getInstance();
$provider = $dienst->provider('post');
$admin = Fassung::als('admin');
$beitraege = new PostsModule();
\CMS\Services\RedirectService::getInstance(); // legt seine Tabellen beim ersten Gebrauch an
$hooks = static function (Closure $arbeit): array {
    $lesen = static fn (): array => (new ReflectionProperty(Hooks::class, 'firedActions'))->getValue();
    $vorher = $lesen();
    $arbeit();
    $neu = array_filter($lesen(), static fn (int $anzahl, string $hook): bool => $anzahl !== ($vorher[$hook] ?? 0) && preg_match('/draft|save|status|delete/', $hook) === 1, ARRAY_FILTER_USE_BOTH);

    foreach ($neu as $hook => $anzahl) {
        $neu[$hook] = $anzahl - ($vorher[$hook] ?? 0);
    }

    return $neu;
};
$audit = static fn (string $aktion, DraftKey $key): int => (int) $db->get_var('SELECT COUNT(*) FROM cms_audit_log WHERE action = ? AND entity_id = ?', [$aktion, $key->id]);

Fassung::teil('T450-10 anlegen, laden, ändern, verwerfen', static function () use ($dienst, $admin, $hooks, $audit, $db): void {
    $key = Fassung::beitrag();
    $vorher = Fassung::stand($key->id) + ['geaendert' => Fassung::zeile($key)['updated_at']];
    Fassung::gleich(null, $dienst->find($key), 'Ohne Änderung gibt es keine Fassung');
    $antwort = [];
    $ausgeloest = $hooks(static function () use (&$antwort, $dienst, $key, $admin): void {
        $antwort = $dienst->save($key, ['title' => ' Neuer <b>Titel</b> ', 'status' => 'draft', 'author_id' => 77, 'unbekannt' => 'x', 'tags' => 'Ganz neu'], $admin, 'de', Fassung::version($key));
    });
    Fassung::pruefe($antwort['success'] && $antwort['created'] && $antwort['conflicts'] === [], 'Fassung angelegt', $antwort);
    Fassung::gleich(['cms_content_draft_saved' => 1], $ausgeloest, 'Nur der eigene Hook läuft, keine Speicher-Hooks');
    Fassung::gleich($vorher, Fassung::stand($key->id) + ['geaendert' => Fassung::zeile($key)['updated_at']], 'Beitrag samt updated_at, SEO, Schlagwörtern und Versionen bleibt');
    Fassung::gleich('0', (string) $db->get_var("SELECT COUNT(*) FROM cms_post_tags WHERE name = 'Ganz neu'"), 'Ein neues Schlagwort entsteht erst beim Veröffentlichen');
    $fassung = $dienst->find($key);
    Fassung::pruefe($fassung !== null && $fassung->fields['title'] === 'Neuer Titel' && $fassung->base['title'] !== 'Neuer Titel' && !isset($fassung->fields['status'], $fassung->fields['author_id'], $fassung->fields['unbekannt']), 'Geladen: bereinigt, Ausgangsstand dabei, ohne Status und fremde Felder', $fassung?->fields);
    Fassung::gleich([[$admin], $admin, $admin, 'system', 'draft', $antwort['version']], [$fassung->editors, $fassung->createdBy, $fassung->updatedBy, $fassung->source, $fassung->status, $fassung->version], 'Bearbeiter, Quelle, Status und Version');
    Fassung::gleich(1, $audit('content.draft_saved', $key), 'Speichern steht im Audit');
    $autor = Fassung::als('redakteur');
    $zweite = $dienst->save($key, ['excerpt' => 'Neuer Auszug'], $autor, 'de', $fassung->version);
    Fassung::pruefe($zweite['success'] && !$zweite['created'] && $zweite['draft']->fields['title'] === 'Neuer Titel' && $zweite['draft']->fields['excerpt'] === 'Neuer Auszug', 'Ändern behält den Rest', $zweite);
    Fassung::gleich([[$admin, $autor], $admin, $autor], [$zweite['draft']->editors, $zweite['draft']->createdBy, $zweite['draft']->updatedBy], 'Zweites Konto kommt zu den Bearbeitern');
    Fassung::gleich([$key->id => ['status' => 'draft', 'updated_at' => $zweite['draft']->updatedAt, 'updated_by' => $autor]], $dienst->states('post', [$key->id, 999999, 0]), 'Kennzeichen für Listen');
    $falsch = $dienst->discard($key, $autor, $fassung->version);
    Fassung::pruefe($falsch['code'] === 'draft_changed' && Fassung::fassung($key) !== null, 'Verwerfen einer überholten Version lehnt ab', $falsch);
    $ausgeloest = $hooks(static fn () => $dienst->discard($key, $autor, $zweite['version']));
    Fassung::pruefe(Fassung::fassung($key) === null && $ausgeloest === ['cms_content_draft_deleted' => 1], 'Verworfen', $ausgeloest);
    Fassung::gleich($vorher['zeile'], Fassung::stand($key->id)['zeile'], 'Beitrag nach dem Verwerfen unverändert');
    Fassung::gleich('draft_missing', $dienst->discard($key, $autor)['code'], 'Zweimal verwerfen');
    Fassung::gleich('draft_discarded', (string) (ContentWorkflow::instance()->history('post', $key->id)[0]['action'] ?? ''), 'Verwerfen steht im Verlauf');
});

Fassung::teil('T450-11 Veröffentlichen wie direktes Speichern', static function () use ($dienst, $provider, $admin, $beitraege, $db): void {
    // Zweimal derselbe Beitrag unter derselben Nummer, damit auch Texte mit der Nummer gleich sind.
    $id = 700001;
    $anlegen = static function () use ($id, $db): DraftKey {
        foreach (['cms_posts' => 'id', 'cms_post_revisions' => 'post_id', 'cms_post_tag_rel' => 'post_id', 'cms_post_category_rel' => 'post_id', 'cms_content_workflow_events' => 'content_id'] as $tabelle => $spalte) {
            $db->execute("DELETE FROM {$tabelle} WHERE {$spalte} = ?", [$id]);
        }
        $db->execute("DELETE FROM cms_seo_meta WHERE content_type = 'post' AND content_id = ?", [$id]);

        return Fassung::beitrag(['title' => 'Vergleich', 'title_en' => 'Compare', 'slug' => 'vergleich', 'slug_en' => 'compare', 'content' => Fassung::text('Alt'), 'content_en' => Fassung::text('Old'),
            'post_meta_json' => '{"_cms":{"sponsored":{"label":"anzeige","sponsor_name":"Alt","sponsor_url":"","disclosure":"","set_by":1,"set_at":"2024-01-01T00:00:00+00:00"}}}', 'custom_fields_json' => '{"v":1,"fields":{"preis":3}}'], $id);
    };
    $eingaben = [
        'title' => 'Vergleich <i>neu</i>', 'slug' => 'Vergleich Neu', 'excerpt' => "Neuer\nAuszug", // Der Editorinhalt ist schon bereinigt: Das direkte Speichern verlässt sich auf die Ausgabe, die Fassung bereinigt beim Speichern.
        'content' => \CMS\Services\EditorJsService::getInstance()->sanitize(Fassung::text('Neu', 'Zweiter Absatz')), 'category_id' => (string) Fassung::kategorie('outlook'),
        'additional_category_ids' => [(string) Fassung::kategorie('microsoft-teams'), '99999'], 'tags' => 'Vergleichswort, Zweites', 'featured_image' => '/uploads/neu.png', 'featured_image_temp_path' => '',
        'author_display_name' => 'Gast <b>x</b>', 'author_display_url' => 'https://example.test/gast', 'post_template' => 'default', 'sponsored_present' => '1', 'sponsored_enabled' => '1', 'sponsored_label' => 'werbung',
        'sponsor_name' => 'Firma', 'sponsor_url' => 'https://example.test/f', 'sponsored_disclosure' => 'Hinweis', 'content_updated_date' => '2025-01-02', 'content_updated_time' => '', 'expires_date' => '2098-02-03', 'expires_time' => '04:05',
        'review_due_date' => '2098-01-01', 'custom_fields_present' => '1', 'custom_fields' => ['preis' => '12.5', 'hinweis' => ' Text '], 'meta_title' => 'Meta neu', 'meta_description' => str_repeat('Neue Beschreibung, lang genug. ', 5),
        'focus_keyphrase' => 'Wort <b>x</b>', 'keywords' => 'a, b', 'canonical_url' => 'https://example.test/kanonisch', 'robots_follow' => '1', 'og_title' => 'OG', 'og_description' => 'OG-Text', 'og_image' => '/uploads/og.png',
        'twitter_title' => 'T', 'twitter_description' => 'TT', 'twitter_image' => '', 'twitter_card' => 'summary', 'schema_type' => 'NewsArticle', 'sitemap_priority' => '0.7', 'sitemap_changefreq' => 'weekly', 'hreflang_group' => 'gruppe', 'seo_form_complete' => '1',
    ];
    $ablauf = [];
    Hooks::addFilter('cms_prepare_post_save_payload', static function (mixed $payload, mixed $post = [], mixed $nummer = 0, mixed $nutzer = 0) use (&$ablauf): mixed {
        $ablauf[] = ['filter', $payload, $nummer, $nutzer];

        return $payload;
    }, 1);
    Hooks::addAction('cms_after_post_save', static function (mixed $nummer = 0, mixed $payload = [], mixed $post = []) use (&$ablauf): void {
        $ablauf[] = ['gespeichert', $nummer, $payload, Fassung::db()->getPdo()->inTransaction()];
    }, 1);
    $zeitlos = static function (mixed $wert): mixed {
        $json = (string) json_encode($wert, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return json_decode((string) preg_replace('/20(?:2[6-9]|3\d)-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:\+\d\d:\d\d)?/', '<jetzt>', $json), true);
    };
    $messen = static function (Closure $speichern) use (&$ablauf, $db, $id, $zeitlos): array {
        $grenze = (int) $db->get_var('SELECT COALESCE(MAX(id), 0) FROM cms_audit_log');
        $weiter = (int) $db->get_var('SELECT COALESCE(MAX(id), 0) FROM cms_redirect_rules');
        $ablauf = [];
        $antwort = $speichern();

        return $zeitlos(['antwort' => array_diff_key($antwort, ['revision' => 1]), 'ablauf' => $ablauf] + Fassung::stand($id) + [
            'weiterleitungen' => array_map(static fn (object $zeile): array => array_diff_key((array) $zeile, array_flip(['id', 'created_at', 'updated_at'])), $db->get_results('SELECT * FROM cms_redirect_rules WHERE id > ? ORDER BY source_path', [$weiter])),
            'audit' => array_map(static fn (object $zeile): array => [(string) $zeile->action, (string) $zeile->description, (string) $zeile->metadata], $db->get_results("SELECT action, description, metadata FROM cms_audit_log WHERE id > ? AND action NOT LIKE 'content.draft%' ORDER BY id", [$grenze])),
        ]);
    };

    $anlegen();
    $direkt = $messen(static fn (): array => $beitraege->save($eingaben + ['id' => (string) $id, 'editor_locale' => 'de', 'status' => 'published', 'publish_date' => '2024-02-03', 'publish_time' => '04:05'], $admin));
    Fassung::pruefe($direkt['antwort']['success'] && $direkt['zeile']['title'] === 'Vergleich neu' && $direkt['weiterleitungen'] !== [] && $direkt['revisionen'] !== [] && $direkt['audit'] !== [] && str_contains((string) $direkt['zeile']['custom_fields_json'], '12.5'), 'Direktes Speichern hat überall Spuren hinterlassen', $direkt);
    $db->execute("DELETE FROM cms_redirect_rules WHERE source_path LIKE '%vergleich%' OR target_url LIKE '%vergleich%'");

    $key = $anlegen();
    $gespeichert = $dienst->save($key, $provider->formFields($eingaben), $admin, 'de', Fassung::version($key));
    Fassung::pruefe($gespeichert['success'] && $gespeichert['conflicts'] === [], 'Dieselben Eingaben als Fassung', $gespeichert);
    $dienst = ContentDraftService::getInstance();
    $ueber = $messen(static fn (): array => $dienst->publish($key, $admin, (string) $gespeichert['version']));
    foreach ($direkt as $bereich => $soll) {
        Fassung::gleich($soll, $ueber[$bereich], 'Gleich: ' . $bereich);
    }
    Fassung::gleich(null, Fassung::fassung($key), 'Fassung nach dem Veröffentlichen weg');
    Fassung::gleich(['draft_published'], array_column(ContentWorkflow::instance()->history('post', $id), 'action'), 'Verlauf nennt die Veröffentlichung');
    $db->execute("DELETE FROM cms_redirect_rules WHERE source_path LIKE '%vergleich%' OR target_url LIKE '%vergleich%'");
});

Fassung::teil('T450-13 ohne Unterschied', static function () use ($dienst, $provider, $admin, $hooks): void {
    $key = Fassung::beitrag(['tags' => 'Vergleichswort,Zweites']);
    $felder = $provider->currentFields($key);
    $felder['content'] = Fassung::neuGespeichert($felder['content']);
    $felder['excerpt'] .= "\r\n";
    $antwort = [];
    $ausgeloest = $hooks(static function () use (&$antwort, $dienst, $key, $felder, $admin): void {
        $antwort = $dienst->save($key, $felder, $admin, 'de', Fassung::version($key));
    });
    Fassung::pruefe($antwort['success'] && $antwort['code'] === 'draft_unchanged' && $antwort['message'] !== '' && Fassung::fassung($key) === null && $ausgeloest === [], 'Neue Zeitstempel und Kennungen sind keine Änderung: Meldung, keine Zeile', $antwort);
    $leer = Fassung::beitrag(['content_en' => '']);
    $antwort = $dienst->save($leer, ['content_en' => '{"time":1,"blocks":[],"version":"2"}'], $admin, 'en', Fassung::version($leer));
    Fassung::gleich('draft_unchanged', $antwort['code'] ?? '', 'Leerer Editor ist kein Inhalt');
    $antwort = $dienst->save($key, ['title' => 'Anders'], $admin, 'de', Fassung::version($key));
    $zurueck = $dienst->save($key, ['title' => $felder['title']], $admin, 'de', $antwort['version']);
    Fassung::pruefe(($zurueck['code'] ?? '') === 'draft_unchanged' && Fassung::fassung($key) === null, 'Zurück auf den veröffentlichten Stand entfernt die Fassung', $zurueck);
    $roh = $provider->currentFields($key)['content'];
    $antwort = $dienst->save($key, ['title' => 'Anders', 'content' => Fassung::neuGespeichert($roh)], $admin, 'de', Fassung::version($key));
    Fassung::gleich($roh, $antwort['draft']->fields['content'] ?? null, 'Neben einer echten Änderung bleibt unveränderter Text Zeichen für Zeichen stehen');
    $dienst->discard($key, $admin);
    // Autospeichern ohne Änderung an einer vorhandenen Fassung
    $erste = $dienst->save($key, ['title' => 'Anders'], $admin, 'de', Fassung::version($key));
    $vorher = Fassung::fassung($key);
    $redakteur = Fassung::als('redakteur');
    $ausgeloest = $hooks(static fn () => $dienst->save($key, ['title' => 'Anders', 'content' => $felder['content']], $redakteur, 'de', $erste['version'], true));
    Fassung::pruefe(Fassung::fassung($key) === $vorher && $ausgeloest === [], 'Automatisches Speichern ohne Änderung: Version, Bearbeiter und Datum bleiben', [$ausgeloest, Fassung::fassung($key)]);
});

Fassung::teil('T450-14 und T450-15 zwei Personen', static function () use ($dienst, $provider, $admin): void {
    $key = Fassung::beitrag();
    $geladen = Fassung::version($key);
    $felder = $provider->currentFields($key);
    $a = $dienst->save($key, ['title' => 'Deutsch neu', 'title_en' => 'von A nicht bearbeitet'] + $felder, $admin, 'de', $geladen);
    $redakteur = Fassung::als('redakteur');
    $b = $dienst->save($key, ['title_en' => 'English new', 'title' => 'von B nicht bearbeitet'] + $felder, $redakteur, 'en', $geladen);
    Fassung::pruefe($a['success'] && $b['success'], 'Deutsch und Englisch ohne Rückfrage', [$a, $b]);
    Fassung::gleich(['Deutsch neu', 'English new'], [$b['draft']->fields['title'], $b['draft']->fields['title_en']], 'Beide Texte sind da, die andere Sprache aus dem Formular zählt nicht');
    // Verschiedene gemeinsame Felder vom selben Stand
    $c = $dienst->save($key, ['meta_title' => 'Meta von B', 'title_en' => 'English new'] + $felder, $redakteur, 'en', $geladen);
    $d = $dienst->save($key, ['og_title' => 'OG von A', 'title' => 'Deutsch neu'] + $felder, $admin, 'de', $geladen);
    Fassung::pruefe($c['success'] && $d['success'] && $d['draft']->fields['meta_title'] === 'Meta von B' && $d['draft']->fields['og_title'] === 'OG von A', 'Verschiedene gemeinsame Felder: beide bleiben', [$c['error'] ?? '', $d['error'] ?? '']);

    // Dasselbe Feld
    $stand = $d['version'];
    $e = $dienst->save($key, ['title' => 'A zuerst'], $admin, 'de', $stand);
    $f = $dienst->save($key, ['title' => 'B danach', 'excerpt' => 'B-Auszug'], $redakteur, 'de', $stand);
    Fassung::pruefe(!$f['success'] && $f['code'] === 'draft_conflict' && $f['conflicts'] === ['title', 'excerpt'] && $f['version'] === $e['version'] && str_contains($f['error'], 'Titel'), 'Dasselbe Feld: Rückfrage; der überholte Zwischenstand ist nicht mehr bekannt, deshalb je Sprache', $f);
    Fassung::gleich('A zuerst', $dienst->find($key)->fields['title'], 'Bis zur Antwort bleibt der gespeicherte Stand');
    $g = $dienst->save($key, ['title' => 'B danach', 'excerpt' => 'B-Auszug'], $redakteur, 'de', $stand, false, $f['version']);
    Fassung::pruefe($g['success'] && $g['draft']->fields['title'] === 'B danach' && $g['draft']->fields['excerpt'] === 'B-Auszug', 'Nach der Rückfrage überschreiben', $g);
    $h = $dienst->save($key, ['title' => 'C'], $admin, 'de', $stand, false, $f['version']);
    Fassung::gleich('draft_conflict', $h['code'] ?? '', 'Eine Bestätigung gilt nur für die gezeigte Version');
    $i = $dienst->save($key, ['title' => 'Unbekannter Stand'], $admin, 'de', 'x.y.z');
    Fassung::pruefe(($i['code'] ?? '') === 'draft_conflict' && $i['conflicts'] === ['title'], 'Unbekannter Ausgangsstand: jeder Unterschied ist eine Rückfrage', $i);
    $j = $dienst->save($key, ['tags' => 'Nur Schlagwort'], $admin);
    Fassung::pruefe($j['success'] && $j['draft']->fields['title'] === 'B danach' && $j['draft']->fields['tags'] === 'Nur Schlagwort', 'Ohne Version zählen nur Änderungen am veröffentlichten Stand', $j);
});

Fassung::teil('T450-16 Status, Termin und Zähler zwischendurch', static function () use ($dienst, $admin, $beitraege, $db): void {
    foreach ([
        'verschobener Termin' => ["UPDATE cms_posts SET published_at = '2099-01-01 10:00:00', planned_at = '2099-01-01 10:00:00' WHERE id = ?", 'published'],
        'Sammelstatus' => ["UPDATE cms_posts SET status = 'private', updated_at = NOW() WHERE id = ?", 'private'],
        'Ablauf' => ["UPDATE cms_posts SET status = 'draft', expires_at = '2020-01-01 00:00:00', expiry_notified_at = NOW() WHERE id = ?", 'draft'],
        'Aufrufe' => ['UPDATE cms_posts SET views = views + 5, updated_at = NOW() WHERE id = ?', 'published'],
    ] as $fall => [$sql, $status]) {
        $key = Fassung::beitrag();
        $fassung = $dienst->save($key, ['title' => 'Neu ' . $fall], $admin, 'de', Fassung::version($key));
        $db->execute($sql, [$key->id]);
        $vorher = Fassung::zeile($key);
        if ($fall === 'Ablauf') {
            Fassung::pruefe($dienst->save($key, ['excerpt' => 'Weiter'], $admin, 'de', $fassung['version'])['success'], 'Fassung lässt sich nach dem Ablauf weiter bearbeiten');
            $fassung['version'] = $dienst->find($key)->version;
        }
        $antwort = $dienst->publish($key, $admin, $fassung['version']);
        $zeile = Fassung::zeile($key);
        Fassung::pruefe($antwort['success'] && $zeile['title'] === 'Neu ' . $fall && $zeile['status'] === $status && $zeile['published_at'] === $vorher['published_at'] && $zeile['views'] === $vorher['views'] && $zeile['expires_at'] === $vorher['expires_at'], $fall . ': keine Rückfrage, Status und Termin bleiben', [$antwort, $zeile['status'], $zeile['published_at'], $zeile['expires_at']]);
    }
    $key = Fassung::beitrag(['status' => 'draft']);
    Fassung::gleich('draft_unavailable', $dienst->save($key, ['title' => 'x'], $admin)['code'], 'Entwürfe haben keine Arbeitsfassung');
    $key = Fassung::beitrag();
    $fassung = $dienst->save($key, ['title' => 'Im Papierkorb'], $admin);
    $beitraege->trash($key->id);
    Fassung::pruefe(!$dienst->publish($key, $admin, $fassung['version'])['success'] && !$dienst->save($key, ['title' => 'y'], $admin)['success'] && Fassung::fassung($key) !== null, 'Papierkorb: weder speichern noch veröffentlichen, Fassung bleibt');
    $beitraege->restore($key->id);
    Fassung::pruefe($dienst->find($key)?->fields['title'] === 'Im Papierkorb', 'Nach dem Wiederherstellen ist sie wieder da');
});

Fassung::teil('T450-17 stiller Abgleich', static function () use ($dienst, $admin, $db): void {
    $key = Fassung::beitrag(['content_en' => Fassung::text('Siehe https://alt.test/seite')]);
    $fassung = $dienst->save($key, ['title' => 'Meine Änderung'], $admin, 'de', Fassung::version($key));
    // Link in Englisch ersetzt, SEO-Seite geändert, Kategorie umgehängt
    $db->execute('UPDATE cms_posts SET content_en = ?, category_id = ? WHERE id = ?', [Fassung::text('Siehe https://neu.test/seite'), Fassung::kategorie('outlook'), $key->id]);
    \CMS\Services\SEOService::getInstance()->saveContentMeta('post', $key->id, ['og_title' => 'Von der SEO-Seite']);
    $weiter = $dienst->save($key, ['excerpt' => 'Weiter'], $admin, 'de', $fassung['version']);
    Fassung::pruefe($weiter['success'] && $weiter['conflicts'] === [] && $weiter['draft']->fields['og_title'] === 'Von der SEO-Seite' && $weiter['draft']->base['og_title'] === 'Von der SEO-Seite', 'Beim nächsten Speichern übernimmt die Fassung die neuen Werte', $weiter);
    $db->execute("UPDATE cms_posts SET meta_title = 'Später geändert' WHERE id = ?", [$key->id]);
    $antwort = $dienst->publish($key, $admin, $weiter['version']);
    $zeile = Fassung::zeile($key);
    Fassung::pruefe($antwort['success'] && $zeile['title'] === 'Meine Änderung' && str_contains($zeile['content_en'], 'neu.test') && (int) $zeile['category_id'] === Fassung::kategorie('outlook') && $zeile['meta_title'] === 'Später geändert', 'Veröffentlichen behält fremde Änderungen an anderen Feldern', [$antwort, $zeile]);
    Fassung::gleich('Von der SEO-Seite', (string) $db->get_var("SELECT og_title FROM cms_seo_meta WHERE content_type = 'post' AND content_id = ?", [$key->id]), 'SEO-Angabe bleibt');

    // Kategorie gelöscht, die in der Fassung steht: klare Meldung statt eines halben Beitrags
    $db->execute("INSERT INTO cms_post_categories (name, slug) VALUES ('Vergänglich', 'vergaenglich')");
    $kategorie = (int) $db->lastInsertId();
    $key = Fassung::beitrag();
    $fassung = $dienst->save($key, ['category_id' => $kategorie], $admin, 'de', Fassung::version($key));
    $db->execute('DELETE FROM cms_post_categories WHERE id = ?', [$kategorie]);
    $vorher = Fassung::stand($key->id);
    $antwort = $dienst->publish($key, $admin, $fassung['version']);
    Fassung::pruefe(!$antwort['success'] && $antwort['error'] !== '' && Fassung::stand($key->id) === $vorher && Fassung::fassung($key) !== null, 'Gelöschte Kategorie in der Fassung: abgelehnt, nichts geändert', $antwort);
});

Fassung::teil('T450-18 beide Seiten ändern dasselbe Feld', static function () use ($dienst, $admin, $db): void {
    $key = Fassung::beitrag();
    $fassung = $dienst->save($key, ['title' => 'Aus der Fassung', 'excerpt' => 'Auszug der Fassung'], $admin, 'de', Fassung::version($key));
    $db->execute("UPDATE cms_posts SET title = 'Direkt geändert', meta_title = 'Nur öffentlich' WHERE id = ?", [$key->id]);
    $antwort = $dienst->publish($key, $admin, $fassung['version']);
    Fassung::pruefe(($antwort['code'] ?? '') === 'draft_conflict' && $antwort['conflicts'] === ['title'] && Fassung::zeile($key)['title'] === 'Direkt geändert', 'Veröffentlichen fragt nur nach diesem Feld', $antwort);
    $vergleich = $dienst->compare($key, $admin);
    Fassung::gleich(['title', 'excerpt'], array_keys($vergleich['units']), 'Vergleich zeigt nur Unterschiede');
    Fassung::pruefe($vergleich['units']['title']['conflict'] && !$vergleich['units']['excerpt']['conflict'] && $vergleich['units']['title']['published'] === ['title' => 'Direkt geändert'] && $vergleich['units']['title']['draft'] === ['title' => 'Aus der Fassung'] && $vergleich['units']['title']['label'] === 'Titel', 'Vergleich nennt beide Werte', $vergleich['units']);
    $gespeichert = $dienst->save($key, ['excerpt' => 'Weiter geschrieben'], $admin, 'de', $fassung['version']);
    Fassung::pruefe($gespeichert['success'] && $gespeichert['conflicts'] === ['title'], 'Speichern bleibt möglich und nennt den offenen Widerspruch', $gespeichert);
    // Eine Auswahl nennt die beiden Werte, zwischen denen gewählt wurde.
    $auswahl = static function (DraftKey $key, array $wahl) use ($dienst, $admin): array {
        $gezeigt = $dienst->compare($key, $admin)['units'];

        return array_combine(array_keys($wahl), array_map(static fn (string $feld, string $wert): array => [$wert, $gezeigt[$feld]['shown'] ?? ''], array_keys($wahl), $wahl));
    };
    $waehle = static fn (DraftKey $key, array $auswahl): array => $dienst->save($key, [], $admin, '', '', false, '', null, null, $auswahl);
    $alt = $auswahl($key, ['title' => 'draft']);
    $db->execute("UPDATE cms_posts SET title = 'Noch einmal direkt geändert' WHERE id = ?", [$key->id]);
    Fassung::gleich(['title'], $waehle($key, $alt)['conflicts'], 'Auswahl für einen anderen veröffentlichten Wert zählt nicht');
    $db->execute("UPDATE cms_posts SET title = 'Direkt geändert' WHERE id = ?", [$key->id]);
    $dienst->save($key, ['title' => 'Andere Fassung'], $admin, 'de', $dienst->compare($key, $admin)['version']);
    Fassung::pruefe($waehle($key, ['title' => ['published', $alt['title'][1]]])['conflicts'] === ['title'] && $dienst->find($key)->fields['title'] === 'Andere Fassung', 'Auswahl für einen anderen Wert der Fassung zählt nicht');
    $dienst->save($key, ['title' => 'Aus der Fassung'], $admin, 'de', $dienst->compare($key, $admin)['version']);
    $offen = $waehle($key, $auswahl($key, ['excerpt' => 'published', 'gibtesnicht' => 'draft', 'slug' => 'unfug']));
    Fassung::pruefe($offen['success'] && $offen['conflicts'] === ['title'] && $offen['draft']->fields['excerpt'] === 'Alter Auszug', 'Einzelnes Feld zurücknehmen, Widerspruch bleibt offen', $offen);
    $meine = $waehle($key, $auswahl($key, ['title' => 'draft']));
    Fassung::pruefe($meine['success'] && $meine['conflicts'] === [] && $meine['draft']->base['title'] === 'Direkt geändert', 'Eigener Wert gewählt', $meine);
    $antwort = $dienst->publish($key, $admin, $meine['version']);
    Fassung::pruefe($antwort['success'] && Fassung::zeile($key)['title'] === 'Aus der Fassung' && Fassung::zeile($key)['meta_title'] === 'Nur öffentlich', 'Danach veröffentlicht', $antwort);

    $key = Fassung::beitrag();
    $fassung = $dienst->save($key, ['title' => 'Aus der Fassung'], $admin, 'de', Fassung::version($key));
    $db->execute("UPDATE cms_posts SET title = 'Direkt geändert' WHERE id = ?", [$key->id]);
    $fremde = $waehle($key, $auswahl($key, ['title' => 'published']));
    Fassung::pruefe(($fremde['code'] ?? '') === 'draft_unchanged' && Fassung::fassung($key) === null, 'Veröffentlichten Wert gewählt: nichts mehr offen', $fremde);
    $fassung = $dienst->save($key, ['title' => 'Gleich'], $admin, 'de', Fassung::version($key));
    $db->execute("UPDATE cms_posts SET title = 'Gleich' WHERE id = ?", [$key->id]);
    Fassung::pruefe($dienst->find($key) === null && Fassung::fassung($key) === null, 'Laden entfernt eine Fassung ohne Unterschied');
});

Fassung::teil('T450-20 Slug', static function () use ($dienst, $admin, $db): void {
    $key = Fassung::beitrag(['slug' => 'alte-adresse', 'slug_en' => 'old-address']);
    $regeln = static fn (): int => (int) $db->get_var("SELECT COUNT(*) FROM cms_redirect_rules WHERE source_path LIKE '%alte-adresse%' OR source_path LIKE '%old-address%'");
    $a = $dienst->save($key, ['slug' => 'neue-adresse'], $admin, 'de', Fassung::version($key));
    $b = $dienst->save($key, ['slug_en' => 'new-address'], $admin, 'en', $a['version']);
    Fassung::pruefe($b['success'] && $regeln() === 0 && Fassung::zeile($key)['slug'] === 'alte-adresse', 'Weiterleitung und Adresse warten', $b);
    $antwort = $dienst->publish($key, $admin, $b['version']);
    Fassung::pruefe($antwort['success'] && Fassung::zeile($key)['slug'] === 'neue-adresse' && $regeln() >= 2, 'Nach dem Veröffentlichen: neue Adresse und Weiterleitung für beide Sprachen', [$antwort, $regeln()]);
    $belegt = Fassung::beitrag();
    $antwort = $dienst->save($belegt, ['slug' => 'neue-adresse'], $admin, 'de', Fassung::version($belegt));
    Fassung::pruefe(!$antwort['success'] && str_contains($antwort['error'], 'vergeben') && Fassung::fassung($belegt) === null, 'Belegter Slug wird beim Speichern abgelehnt', $antwort);
    $c = $dienst->save($belegt, ['slug' => 'spaeter-belegt'], $admin, 'de', Fassung::version($belegt));
    Fassung::beitrag(['slug' => 'spaeter-belegt']);
    $antwort = $dienst->publish($belegt, $admin, $c['version']);
    Fassung::pruefe(!$antwort['success'] && str_contains($antwort['error'], 'vergeben') && Fassung::fassung($belegt) !== null, 'Inzwischen belegter Slug wird beim Veröffentlichen abgelehnt, Fassung bleibt', $antwort);
});

Fassung::teil('T450-21 doppelt und abgebrochen', static function () use ($dienst, $admin, $hooks, $db): void {
    $key = Fassung::beitrag();
    $fassung = $dienst->save($key, ['title' => 'Einmal'], $admin, 'de', Fassung::version($key));
    $ausgeloest = $hooks(static function () use ($dienst, $key, $admin, $fassung): void {
        $dienst->publish($key, $admin, $fassung['version']);
        Fassung::gleich('draft_missing', $dienst->publish($key, $admin, $fassung['version'])['code'] ?? '', 'Zweite Anfrage findet nichts mehr');
    });
    Fassung::gleich([1, 1], [$ausgeloest['cms_after_post_save'] ?? 0, $ausgeloest['cms_content_draft_published'] ?? 0], 'Nur einmal veröffentlicht');
    Fassung::gleich('draft_changed', $dienst->publish(...(static function () use ($dienst, $admin): array {
        $key = Fassung::beitrag();
        $dienst->save($key, ['title' => 'Andere Version'], $admin);

        return [$key, $admin, ''];
    })())['code'], 'Ohne passende Version wird nichts veröffentlicht');

    // Schreiben scheitert mitten in der Transaktion
    $key = Fassung::beitrag();
    $fassung = $dienst->save($key, ['title' => 'Halb', 'tags' => 'Halbwort'], $admin, 'de', Fassung::version($key));
    // Eine Version des bisherigen Stands und neue Schlagwörter entstehen schon beim Vorbereiten, wie beim direkten Speichern.
    $geschrieben = static fn (): array => array_diff_key(Fassung::stand($key->id), ['revisionen' => 1]);
    $vorher = $geschrieben();
    $db->getPdo()->exec("CREATE TRIGGER fassung_stoert BEFORE UPDATE ON cms_content_drafts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'gestört'");
    $antwort = $dienst->publish($key, $admin, $fassung['version']);
    $db->getPdo()->exec('DROP TRIGGER fassung_stoert');
    Fassung::pruefe(!$antwort['success'] && $antwort['code'] === 'draft_failed' && $geschrieben() === $vorher && Fassung::fassung($key)['status'] === 'draft', 'Fehler beim Schreiben: alles bleibt, wie es war', $antwort);
    Fassung::pruefe($dienst->publish($key, $admin, $fassung['version'])['success'], 'Danach geht es');

    // Jemand schreibt an der Speichersperre vorbei, während die Fassung vorbereitet wird
    $key = Fassung::beitrag();
    $fassung = $dienst->save($key, ['title' => 'Überholt'], $admin, 'de', Fassung::version($key));
    $mal = 0;
    Hooks::addFilter('cms_prepare_post_save_payload', static function (mixed $payload, mixed $post = [], mixed $id = 0) use (&$mal, $key, $db): mixed {
        if ((int) $id === $key->id && $mal++ === 0) {
            $db->execute("UPDATE cms_posts SET excerpt = 'Dazwischen', status = 'private' WHERE id = ?", [$key->id]);
        }

        return $payload;
    }, 2);
    $antwort = $dienst->publish($key, $admin, $fassung['version']);
    $zeile = Fassung::zeile($key);
    Fassung::pruefe($antwort['success'] && $mal === 2 && $zeile['title'] === 'Überholt' && $zeile['excerpt'] === 'Dazwischen' && $zeile['status'] === 'private', 'Änderung zwischen Prüfen und Schreiben geht nicht verloren', [$antwort, $mal, $zeile['excerpt'], $zeile['status']]);
});

Fassung::teil('Gelesener Stand je Feld', static function () use ($dienst, $provider, $admin, $db): void {
    $gelesen = static fn (DraftKey $key): array => DraftFields::checksums($provider, $key, $dienst->find($key)?->fields ?? $provider->currentFields($key), $provider->currentFields($key));
    $key = Fassung::beitrag();
    $felder = $provider->currentFields($key);
    $alt = $gelesen($key);
    $a = $dienst->save($key, ['title' => 'Von A'], $admin, 'de', Fassung::version($key));
    $redakteur = Fassung::als('redakteur');
    $b = $dienst->save($key, ['meta_title' => 'Von B'] + $felder, $redakteur, 'de', 'x.y.z', false, '', null, $alt);
    Fassung::pruefe($b['success'] && $b['draft']->fields['title'] === 'Von A' && $b['draft']->fields['meta_title'] === 'Von B', 'Unverändert zurückgeschickte Felder überschreiben nichts und führen zu keiner Rückfrage', $b);
    Fassung::gleich([['title'], $alt['title'], true], [$b['unseen'], $b['read']['title'], $b['read']['meta_title'] !== $alt['meta_title']], 'Der fremde Titel gilt als ungesehen');
    $c = $dienst->save($key, ['meta_title' => 'Von B', 'excerpt' => 'Weiter'] + $felder, $redakteur, 'de', $b['version'], true, '', null, $b['read']);
    Fassung::pruefe($c['success'] && $c['draft']->fields['title'] === 'Von A', 'Auch beim nächsten Speichern desselben Fensters bleibt der fremde Titel', $c);
    $d = $dienst->save($key, ['title' => 'Auch B', 'meta_title' => 'Von B', 'excerpt' => 'Weiter'] + $felder, $redakteur, 'de', $c['version'], false, '', null, $c['read']);
    Fassung::gleich(['draft_conflict', ['title']], [$d['code'] ?? '', $d['conflicts'] ?? []], 'Rückfrage nur zum wirklich doppelt geänderten Feld');
    // Ohne eigene Änderung bleibt der gespeicherte Wert Zeichen für Zeichen stehen.
    $roh = $provider->currentFields($key)['content'];
    $e = $dienst->save($key, ['content' => Fassung::neuGespeichert($roh), 'keywords' => 'neu'], $admin, 'de', $a['version'], false, '', null, $gelesen($key));
    Fassung::gleich($roh, $e['draft']->fields['content'] ?? null, 'Kennungen und Zeit eines unveränderten Textes bleiben');
});

Fassung::teil('Gleichzeitige Umstellung von Medienadressen', static function () use ($dienst, $admin, $db): void {
    $key = Fassung::beitrag();
    $fassung = $dienst->save($key, ['content' => Fassung::text('Siehe /uploads/umzug-alt.png')], $admin, 'de', Fassung::version($key));
    $umstellen = static fn (string $wert): array => ['value' => str_replace('umzug-alt', 'umzug-neu', $wert), 'count' => substr_count($wert, 'umzug-alt'), 'leftover' => false];
    $repository = new ContentDraftRepository($db);
    $geladen = $dienst->find($key);
    $mal = 0;
    Hooks::addFilter('cms_prepare_post_save_payload', static function (mixed $payload, mixed $post = [], mixed $id = 0) use (&$mal, $key, $geladen, $repository, $umstellen): mixed {
        if ((int) $id === $key->id && $mal++ === 0) {
            $repository->rewriteTexts($geladen->id, $umstellen);
        }

        return $payload;
    }, 2);
    $antwort = $dienst->publish($key, $admin, $fassung['version']);
    Fassung::pruefe($antwort['success'] && $mal === 2 && str_contains(Fassung::zeile($key)['content'], 'umzug-neu'), 'Beim Veröffentlichen geht die neue Adresse nicht verloren', [$antwort, $mal]);
    $key = Fassung::beitrag();
    $dienst->save($key, ['content' => Fassung::text('Siehe /uploads/umzug-alt.png')], $admin, 'de', Fassung::version($key));
    $geladen = $dienst->find($key);
    $repository->rewriteTexts($geladen->id, $umstellen);
    Fassung::pruefe(!$repository->update($geladen, ['title' => 'Überholt', 'version' => 'a.b.c']) && !$repository->delete($geladen) && str_contains(Fassung::fassung($key)['fields_json'], 'umzug-neu'), 'Ein überholter Stand schreibt und löscht nichts');
});

Fassung::teil('Folgeaktionen fragen nach der Fassung', static function () use ($dienst, $admin): void {
    $key = Fassung::beitrag();
    $fassung = $dienst->save($key, ['title' => 'Mit Rückfrage im Hook'], $admin, 'de', Fassung::version($key));
    $lauf = [];
    Hooks::addAction('cms_after_post_save', static function (mixed $id = 0) use (&$lauf, $key, $dienst, $admin): void {
        if ((int) $id === $key->id && count($lauf) < 5) {
            $lauf[] = [$dienst->find($key), $dienst->save($key, ['title' => 'Aus dem Hook'], $admin)['success']];
        }
    }, 3);
    $antwort = $dienst->publish($key, $admin, $fassung['version']);
    Fassung::pruefe($antwort['success'] && $lauf === [[null, false]] && Fassung::fassung($key) === null, 'Sie laufen genau einmal', [$antwort, count($lauf)]);
    Fassung::gleich(['draft_published'], array_column(ContentWorkflow::instance()->history('post', $key->id), 'action'), 'Verlauf nennt die Veröffentlichung einmal');
});

Fassung::teil('Eigene Felder für eine andere Rolle', static function () use ($dienst, $beitraege, $admin, $db): void {
    $db->execute("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json, settings_json) VALUES (1001, 'Nur Verwaltung', 'nur-verwaltung', '[\"post\"]', ?)", ['{"locations":{"categories":[],"templates":[],"roles":["admin"]}}']);
    $db->execute("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1001, 'Intern', 'intern', 'text')");
    \CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository::getInstance()->forget();
    $key = Fassung::beitrag(['custom_fields_json' => '{"v":1,"fields":{"intern":"alt","hinweis":"Text"}}']);
    $editor = new DraftEditor();
    // Wie das Formular: gelesener Stand und Version stehen in versteckten Feldern.
    $formular = static function (int $nutzer) use ($editor, $key): array {
        $stand = $editor->state($key, $nutzer);

        return ['id' => (string) $key->id, 'editor_locale' => 'de', 'draft_version' => $stand['version'], 'draft_read' => $stand['read'], 'draft_controls' => $stand['controls'], 'custom_fields_present' => '1'];
    };
    $eigene = static fn (): array => $dienst->find($key)?->fields['custom_fields'] ?? [];
    $antwort = $beitraege->saveFromEditor(['save_target' => 'draft', 'custom_fields' => ['intern' => 'neu', 'hinweis' => 'Text']] + $formular($admin), $admin);
    Fassung::pruefe($antwort['success'] && ($eigene()['intern'] ?? '') === 'neu', 'Verwaltung ändert das interne Feld', $antwort);
    $db->execute('UPDATE cms_content_edit_locks SET user_id = 0');
    $redakteur = Fassung::als('redakteur');
    $antwort = $beitraege->saveFromEditor(['save_target' => 'draft', 'custom_fields' => ['intern' => 'untergeschoben', 'hinweis' => 'Redaktion']] + $formular($redakteur), $redakteur);
    Fassung::pruefe($antwort['success'] && [$eigene()['intern'] ?? '', $eigene()['hinweis'] ?? ''] === ['neu', 'Redaktion'], 'Die Redaktion setzt es weder zurück noch auf einen eigenen Wert', [$antwort, $eigene()]);
    $antwort = $beitraege->saveFromEditor(['save_target' => 'publish', 'custom_fields' => ['hinweis' => 'Redaktion']] + $formular($redakteur), $redakteur);
    $felder = json_decode((string) Fassung::zeile($key)['custom_fields_json'], true)['fields'] ?? [];
    ksort($felder);
    Fassung::pruefe($antwort['success'] && $felder === ['hinweis' => 'Redaktion', 'intern' => 'neu'], 'Veröffentlicht die Redaktion, gilt der Wert der Verwaltung', [$antwort, $felder]);
    $db->execute('DELETE FROM cms_custom_field_groups WHERE id = 1001');
    $db->execute('DELETE FROM cms_custom_fields WHERE group_id = 1001');
    \CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository::getInstance()->forget();
});

Fassung::teil('Rechte vor Sperre und Vergleich', static function () use ($dienst, $beitraege, $admin, $db): void {
    $key = Fassung::beitrag();
    $dienst->save($key, ['title' => 'Streng geheim'], $admin, 'de', Fassung::version($key));
    $vorher = Fassung::fassung($key);
    $autor = Fassung::als('autor');
    $editor = new DraftEditor();
    $eingabe = ['id' => (string) $key->id, 'editor_locale' => 'de', 'draft_version' => 'a.b.c', 'edit_version' => 'a.b.c', 'edit_session' => 'abcdef', 'title' => 'Fremd'];
    foreach ([
        'Speichern' => static fn (): array => $editor->save($key, ['save_target' => 'draft'] + $eingabe, $autor, static fn (): array => ['success' => true]),
        'Veröffentlichen' => static fn (): array => $editor->save($key, ['save_target' => 'publish'] + $eingabe, $autor, static fn (): array => ['success' => true]),
        'Autosave' => static fn (): array => $editor->autosave($key, $eingabe, $autor),
        'Verwerfen' => static fn (): array => $editor->discard($key, $eingabe, $autor),
        'Version laden' => static fn (): array => $editor->replace($key, $eingabe, ['title' => 'Fremd'], $autor),
    ] as $name => $versuch) {
        $antwort = $versuch();
        Fassung::pruefe(($antwort['code'] ?? '') === 'draft_forbidden' && !str_contains((string) json_encode($antwort), 'geheim'), $name . ': abgelehnt, ohne etwas zu verraten', $antwort);
        Fassung::gleich('0', (string) $db->get_var('SELECT COUNT(*) FROM cms_content_edit_locks WHERE content_id = ? AND user_id = ?', [$key->id, $autor]), $name . ': belegt keine Bearbeitungssperre');
    }
    Fassung::gleich([$vorher, null, null], [Fassung::fassung($key), $editor->state($key, $autor), $editor->fields($key, $autor)], 'Fassung unverändert und für dieses Konto unsichtbar');
});

Fassung::teil('T450-22 Größe', static function () use ($admin, $dienst): void {
    $klein = new ContentDraftService(null, null, 200000 + 65536);
    $key = Fassung::beitrag();
    $wort = static fn (int $laenge): string => Fassung::text(rtrim(chunk_split(str_repeat('a', $laenge), 60, ' ')));
    $passt = $klein->save($key, ['content' => $wort(180000)], $admin, 'de', Fassung::version($key));
    Fassung::pruefe($passt['success'], 'Knapp unter der Grenze gespeichert', $passt['error'] ?? '');
    $vorher = Fassung::fassung($key);
    $antwort = $klein->save($key, ['content' => $wort(200000)], $admin, 'de', $passt['version']);
    Fassung::pruefe(!$antwort['success'] && $antwort['code'] === 'draft_too_large' && $antwort['error'] !== '' && Fassung::fassung($key) === $vorher, 'Darüber: Meldung, alte Fassung bleibt', $antwort['error'] ?? '');
    $neu = Fassung::beitrag();
    Fassung::pruefe(($klein->save($neu, ['content' => $wort(200000)], $admin)['code'] ?? '') === 'draft_too_large' && Fassung::fassung($neu) === null, 'Auch beim Anlegen');
    // Dieselbe Rechnung mit der Grenze des Servers: Was der Dienst annimmt, nimmt die Datenbank.
    $grenze = (int) Fassung::db()->get_var('SELECT @@max_allowed_packet');
    $repository = new ContentDraftRepository(Fassung::db());
    Fassung::pruefe($repository->fits(str_repeat('a', 1000), '{}') && !$repository->fits(str_repeat('a', $grenze - 65000), '{}'), 'Grenze liegt unter max_allowed_packet');
    $gross = Fassung::beitrag();
    $antwort = $dienst->save($gross, ['content' => $wort((int) (min($grenze, 16777216) * 0.9))], $admin);
    Fassung::pruefe($antwort['success'] || $antwort['code'] === 'draft_too_large', 'Sehr großer Inhalt: gespeichert oder Meldung, kein Datenbankfehler', $antwort['error'] ?? '');
});

Fassung::teil('T450-23 Zeitzone', static function () use ($dienst, $admin, $db): void {
    $zone = date_default_timezone_get();
    try {
        date_default_timezone_set('Europe/Berlin');
        $key = Fassung::beitrag(['content_updated_at' => null]);
        $fassung = $dienst->save($key, ['expires_date' => '2097-07-01', 'expires_time' => '12:30', 'review_due_date' => '2097-06-01', 'content_updated_date' => '2025-01-02', 'content_updated_time' => ''], $admin, 'de', Fassung::version($key));
        $json = json_decode(Fassung::fassung($key)['fields_json'], true);
        Fassung::gleich(['2097-07-01T12:30:00+02:00', '2097-06-01T00:00:00+02:00', '2025-01-02T00:00:00+01:00'], [$json['expires_date'], $json['review_due_date'], $json['content_updated_date']], 'Zeitpunkte liegen mit Zonenabstand in der Fassung');
        date_default_timezone_set('UTC');
        $geladen = $dienst->find($key);
        Fassung::gleich(['2097-07-01', '10:30', '2025-01-01', '23:00'], [$geladen->fields['expires_date'], $geladen->fields['expires_time'], $geladen->fields['content_updated_date'], $geladen->fields['content_updated_time']], 'Nach dem Wechsel derselbe Zeitpunkt');
        $antwort = $dienst->publish($key, $admin, $geladen->version);
        Fassung::pruefe($antwort['success'] && Fassung::zeile($key)['expires_at'] === '2097-07-01 10:30:00' && Fassung::zeile($key)['content_updated_at'] === '2025-01-01 23:00:00', 'Auch in der Zeile', [$antwort, Fassung::zeile($key)['expires_at']]);
    } finally {
        date_default_timezone_set($zone);
    }
    $key = Fassung::beitrag();
    $antwort = $dienst->save($key, ['expires_date' => '2098-13-01'], $admin);
    Fassung::pruefe(!$antwort['success'] && str_contains($antwort['error'], 'Datum'), 'Ungültiges Datum wird abgelehnt', $antwort);
});

Fassung::teil('T450-24 temporäre Bilder', static function () use ($dienst, $admin, $db): void {
    $key = Fassung::beitrag(['slug' => 'mit-bild']);
    $titel = Fassung::datei('articles/temp/fassung-titel.png', 'a');
    $imText = Fassung::datei('articles/temp/fassung-text.png', 'b');
    $fassung = $dienst->save($key, ['featured_image' => '/uploads/' . $titel, 'featured_image_temp_path' => $titel, 'content' => Fassung::bild('/uploads/' . $imText)], $admin, 'de', Fassung::version($key));
    Fassung::pruefe($fassung['success'] && is_file(ABSPATH . 'uploads/' . $titel) && is_file(ABSPATH . 'uploads/' . $imText), 'Verwaltung: angenommen, Dateien bleiben, wo sie sind', $fassung['error'] ?? '');
    // Wer nicht hochladen darf, bearbeitet weiter und veröffentlicht: Geprüft wurde beim Eintragen.
    $redakteur = Fassung::als('redakteur');
    $weiter = $dienst->save($key, ['title' => 'Mit Bild', 'content' => $fassung['draft']->fields['content']], $redakteur, 'de', $fassung['version']);
    Fassung::pruefe($weiter['success'], 'Vorhandener Verweis bleibt beim Weiterbearbeiten erlaubt', $weiter['error'] ?? '');
    $antwort = $dienst->publish($key, $redakteur, $weiter['version']);
    $zeile = Fassung::zeile($key);
    Fassung::pruefe($antwort['success'] && !str_contains($zeile['featured_image'] . $zeile['content'], '/temp/') && !is_file(ABSPATH . 'uploads/' . $titel) && is_file(ABSPATH . ltrim((string) parse_url($zeile['featured_image'], PHP_URL_PATH), '/')), 'Nach dem Veröffentlichen am Ziel', [$antwort, $zeile['featured_image'], $zeile['content']]);

    // Auch in Blöcken, die der Server nicht kennt
    Fassung::als('admin');
    $imBlock = Fassung::datei('articles/temp/fassung-block.png', 'e');
    $key = Fassung::beitrag(['slug' => 'mit-block']);
    $fassung = $dienst->save($key, ['content' => (string) json_encode(['blocks' => [['type' => 'pluginblock', 'data' => ['tief' => ['bild' => '/uploads/' . $imBlock]]]]])], $admin);
    $antwort = $dienst->publish($key, $admin, $fassung['version']);
    Fassung::pruefe($antwort['success'] && str_contains(Fassung::zeile($key)['content'], 'pluginblock') && !str_contains(Fassung::zeile($key)['content'], 'temp') && !is_file(ABSPATH . 'uploads/' . $imBlock), 'Unbekannter Block: Datei wird verschoben, der Block bleibt', [$antwort, Fassung::zeile($key)['content']]);
    Fassung::als('redakteur');

    $fremd = Fassung::datei('articles/temp/fremd.png', 'c');
    $key = Fassung::beitrag();
    foreach (['featured_image_temp_path' => $fremd, 'featured_image' => '/uploads//articles/temp/fremd.png', 'content' => Fassung::bild(SITE_URL . '/uploads/articles/temp/fremd.png'), 'og_image' => '/media-file?path=articles%2Ftemp%2Ffremd.png'] as $feld => $wert) {
        $antwort = $dienst->save($key, [$feld => $wert], $redakteur);
        Fassung::pruefe(!$antwort['success'] && str_contains($antwort['error'], 'temporär'), 'Ohne Recht zum Hochladen abgelehnt: ' . $feld, $antwort);
    }
    $antwort = $dienst->save($key, ['content' => (string) json_encode(['blocks' => [['type' => 'pluginblock', 'data' => ['tief' => ['bild' => '/uploads/articles/temp/fremd.png']]]]])], $redakteur);
    Fassung::pruefe(!$antwort['success'] && str_contains($antwort['error'], 'temporär'), 'Ohne Recht zum Hochladen abgelehnt: in einem unbekannten Block', $antwort);
    Fassung::als('admin');
    $antwort = $dienst->save($key, ['featured_image' => '/uploads/pages/temp/seite.png'], $admin);
    Fassung::pruefe(!$antwort['success'] && Fassung::fassung($key) === null, 'Temporäre Datei eines anderen Bereichs abgelehnt', $antwort);

    // Dateien schon verschoben, dann scheitert das Schreiben: Die Fassung muss die neuen Orte kennen.
    $datei = Fassung::datei('articles/temp/fassung-abbruch.png', 'd');
    $key = Fassung::beitrag(['slug' => 'bild-abbruch']);
    $fassung = $dienst->save($key, ['featured_image' => '/uploads/' . $datei, 'featured_image_temp_path' => $datei], $admin);
    $db->getPdo()->exec("CREATE TRIGGER beitrag_stoert BEFORE UPDATE ON cms_posts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'gestört'");
    $antwort = $dienst->publish($key, $admin, $fassung['version']);
    $db->getPdo()->exec('DROP TRIGGER beitrag_stoert');
    $jetzt = $dienst->find($key);
    Fassung::pruefe(!$antwort['success'] && $jetzt !== null && !str_contains($jetzt->fields['featured_image'], '/temp/') && $jetzt->fields['featured_image_temp_path'] === '', 'Nach gescheitertem Schreiben zeigt die Fassung auf die verschobene Datei', [$antwort, $jetzt?->fields['featured_image']]);
    Fassung::pruefe($dienst->publish($key, $admin, $antwort['version'])['success'] && is_file(ABSPATH . ltrim((string) parse_url(Fassung::zeile($key)['featured_image'], PHP_URL_PATH), '/')), 'Zweiter Versuch mit der genannten Version gelingt');
});

Fassung::teil('Rechte, Freigabepflicht und Quelle', static function () use ($dienst, $admin, $db): void {
    $autor = Fassung::als('autor');
    $fremder = Fassung::beitrag();
    Fassung::gleich(['draft_forbidden', 'draft_forbidden', 'draft_forbidden'], [$dienst->save($fremder, ['title' => 'x'], $autor)['code'], $dienst->compare($fremder, $autor)['code'], $dienst->discard($fremder, $autor)['code']], 'Kein Zugriff auf fremde Beiträge');
    Fassung::gleich('draft_forbidden', $dienst->save($fremder, ['title' => 'x'], 0)['code'], 'Ohne Konto keine Fassung');
    $eigener = Fassung::beitrag(['author_id' => $autor]);
    $fassung = $dienst->save($eigener, ['title' => 'Vom Autor'], $autor);
    $gate = PublishGate::instance();
    $db->execute("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('setting_content_draft_required', '1', 1)");
    Fassung::pruefe($gate->isApprovalRequired('post') && $gate->isApprovalRequired('page') && !$gate->isApprovalRequired(''), 'Einstellung an: gilt für Beiträge und Seiten, nicht für Inhalte ohne Freigabe');
    $streng = new ContentDraftService(null, new PublishGate(static fn (string $typ): bool => $typ === 'post'));
    $antwort = $streng->publish($eigener, $autor, $fassung['version']);
    Fassung::pruefe($antwort['code'] === 'draft_forbidden' && Fassung::zeile($eigener)['title'] !== 'Vom Autor', 'Freigabepflicht: ohne Freigaberecht wird nicht veröffentlicht', $antwort);
    Fassung::gleich('draft_forbidden', $streng->publish($eigener, $admin, $fassung['version'], static fn (string $recht): bool => $recht !== 'posts.publish')['code'], 'Übergebene Rechte zählen statt der des angemeldeten Kontos');
    foreach ([ChangeSource::AI, ChangeSource::API, ChangeSource::IMPORT] as $quelle) {
        Fassung::als('admin');
        $antwort = ChangeSource::during($quelle, static fn (): array => $dienst->publish($eigener, $admin, $fassung['version']));
        Fassung::gleich('draft_forbidden', $antwort['code'] ?? '', 'Quelle veröffentlicht nie: ' . $quelle);
    }
    $ki = ChangeSource::during(ChangeSource::AI, static fn (): array => $dienst->save($eigener, ['excerpt' => 'Von der KI'], $admin));
    Fassung::pruefe($ki['success'] && $ki['draft']->source === 'ai' && $ki['draft']->fields['title'] === 'Vom Autor', 'KI ändert nur ihre Felder, Quelle steht an der Fassung', $ki);
    Fassung::pruefe($streng->publish($eigener, $admin, $ki['version'])['success'], 'Mit Freigaberecht geht es');
    Fassung::pruefe($gate->hasRight('post', $admin, $admin) && !$gate->hasRight('post', 0, $admin) && !$gate->hasRight('', $admin, $admin) && $gate->hasRight('', $admin, $admin, static fn (string $recht): bool => $recht === 'manage_kb', 'manage_kb'), 'Freigaberecht mit und ohne Freigabeablauf');
    $db->execute("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
});

Fassung::teil('Löschen, Reste und Medien', static function () use ($dienst, $admin, $beitraege, $db): void {
    $key = Fassung::beitrag();
    $dienst->save($key, ['title' => 'Wird gelöscht'], $admin);
    $beitraege->trash($key->id);
    $beitraege->deletePermanently($key->id, true);
    Fassung::pruefe(Fassung::zeile($key) === [] && Fassung::fassung($key) === null, 'Endgültiges Löschen nimmt die Fassung mit');
    $key = Fassung::beitrag();
    $bleibt = Fassung::beitrag();
    $dienst->save($key, ['title' => 'Verwaist'], $admin);
    $dienst->save($bleibt, ['title' => 'Alt, aber gültig'], $admin);
    $db->execute("UPDATE cms_content_drafts SET updated_at = '2001-01-01 00:00:00' WHERE entity_id = ?", [$bleibt->id]);
    $db->execute('DELETE FROM cms_posts WHERE id = ?', [$key->id]);
    Hooks::doAction('cms_cron_daily');
    Fassung::pruefe(Fassung::fassung($key) === null && Fassung::fassung($bleibt) !== null, 'Täglicher Lauf entfernt nur verwaiste Fassungen, alte bleiben');

    $bild = Fassung::datei('medien/nur-fassung.jpg');
    $key = Fassung::beitrag();
    $fassung = $dienst->save($key, ['content' => Fassung::bild('/uploads/' . $bild), 'og_image' => '/uploads/' . $bild], $admin);
    $suche = \CMS\Services\MediaUsageService::getInstance();
    Fassung::gleich([$key->id], array_values(array_unique(array_column($suche->buildUsageMap([$bild])[$bild] ?? [], 'content_id'))), 'Bild nur in der Fassung gilt als verwendet (Suche ohne Index)');
    $index = \CMS\Services\Media\MediaUsageIndex::getInstance();
    $index->reindexContent('post', $key->id);
    $zaehlen = static fn (): int => (int) $db->get_var("SELECT COUNT(*) FROM cms_media_usage WHERE content_type = 'post' AND content_id = ?", [$key->id]);
    $mit = $zaehlen();
    $umschreiber = new \CMS\Services\Media\MediaReferenceRewriter($db);
    $zeilen = $umschreiber->buildIndex();
    Fassung::pruefe(!isset($zeilen['protected']['nur-fassung.jpg']) && isset($zeilen['rows']['nur-fassung.jpg']), 'Konvertierung findet die Fassung', $zeilen['protected']['nur-fassung.jpg'] ?? '');
    $ergebnis = $umschreiber->rewrite($bild, 'medien/nur-fassung.webp', $zeilen['rows']['nur-fassung.jpg'] ?? []);
    $roh = Fassung::fassung($key);
    Fassung::pruefe($ergebnis['updated'] === 2 && $ergebnis['leftover'] === '' && in_array(['post', $key->id], $ergebnis['changed'], true) && !str_contains($roh['fields_json'], 'nur-fassung.jpg') && $roh['updated_at'] === $fassung['draft']->updatedAt, 'Verweise in der Fassung umgestellt', [$ergebnis, $roh['fields_json']]);
    $geladen = $dienst->find($key);
    Fassung::pruefe($geladen->readable && json_decode($geladen->fields['content'], true)['blocks'][0]['data']['file']['url'] === '/uploads/medien/nur-fassung.webp', 'Inhalt bleibt lesbares JSON', $geladen->fields['content']);
    $dienst->discard($key, $admin);
    Fassung::pruefe($mit > $zaehlen(), 'Nach dem Verwerfen zählt das Bild nicht mehr', [$mit, $zaehlen()]);
});

Fassung::teil('Blockvorlagen, Vorschau und Bereinigung', static function () use ($dienst, $provider, $admin, $db): void {
    $vorlagen = \CMS\Services\ReusableBlocks\ReusableBlockService::getInstance();
    $vorlage = (int) ($vorlagen->save(0, 'Hinweis', Fassung::text('Vorlagentext'), null, $admin)['id'] ?? 0);
    $block = static fn (int $id): string => (string) json_encode(['blocks' => [['type' => 'reusableBlock', 'data' => ['id' => $id]]]]);
    $key = Fassung::beitrag();
    $fassung = $dienst->save($key, ['content' => $block($vorlage)], $admin);
    Fassung::pruefe($vorlage > 0 && ($vorlagen->delete($vorlage, false)['needs_confirmation'] ?? false) === true, 'Vorlage nur in der Fassung: Löschen fragt nach', $fassung['error'] ?? '');
    $dienst->discard($key, $admin);
    Fassung::pruefe($vorlagen->delete($vorlage, false)['success'], 'Nach dem Verwerfen nicht mehr verwendet');

    $fassung = $dienst->save($key, ['title' => 'Vorschau', 'content' => Fassung::text('Gut <script>alert(1)</script><img src=x onerror=alert(1)>')], $admin);
    $dienst->save($key, ['title_en' => 'Preview'], $admin, 'en', $fassung['version']);
    $zeile = $provider->previewRow($key, $dienst->find($key)->fields);
    Fassung::pruefe($zeile['title'] === 'Vorschau' && $zeile['title_en'] === 'Preview' && $zeile['status'] === 'published' && (int) $zeile['id'] === $key->id, 'Vorschauzeile zeigt beide Sprachen der Fassung', $zeile);
    // Die Fassung enthält wie die Zeile den Text der Eingabe; bereinigt wird die Ausgabe.
    $ausgabe = \CMS\Services\EditorJsRenderer::getInstance()->render($zeile['content']);
    Fassung::pruefe(str_contains($ausgabe, 'Gut') && !str_contains($ausgabe, '<script') && !str_contains($ausgabe, 'onerror'), 'Skripte stehen nicht in der Ausgabe der Vorschau', $ausgabe);
    $unterschiede = (string) json_encode((new \CMS\Services\Content\Drafts\DraftEditor())->compare($key, $admin), JSON_UNESCAPED_SLASHES);
    Fassung::pruefe(str_contains($unterschiede, 'Gut') && !str_contains($unterschiede, '<script') && !str_contains($unterschiede, 'onerror'), 'und nicht im Vergleich', $unterschiede);
});

Fassung::teil('Beschädigt, neues Format, fremde Typen', static function () use ($dienst, $admin, $db): void {
    $key = Fassung::beitrag();
    $dienst->save($key, ['title' => 'Kaputt'], $admin);
    foreach (["fields_json = '{kaputt'", "fields_json = '{}', format = 9"] as $schaden) {
        $db->execute("UPDATE cms_content_drafts SET {$schaden} WHERE entity_id = ?", [$key->id]);
        Fassung::pruefe($dienst->find($key)?->readable === false && ($dienst->save($key, ['title' => 'x'], $admin)['code'] ?? '') === 'draft_invalid' && ($dienst->publish($key, $admin, 'x')['code'] ?? '') === 'draft_invalid', 'Nicht lesbar: weder überschreiben noch veröffentlichen (' . $schaden . ')');
    }
    Fassung::pruefe($dienst->discard($key, $admin)['success'], 'Verwerfen geht');
    $key = Fassung::beitrag();
    $dienst->save($key, ['title' => 'Älteres CMS'], $admin);
    $db->execute("UPDATE cms_content_drafts SET fields_json = JSON_REMOVE(fields_json, '$.og_title'), base_json = JSON_REMOVE(base_json, '$.og_title') WHERE entity_id = ?", [$key->id]);
    $db->execute("INSERT INTO cms_seo_meta (content_type, content_id, og_title) VALUES ('post', ?, 'Vorhanden')", [$key->id]);
    $antwort = $dienst->publish($key, $admin, (string) $dienst->find($key)?->version);
    Fassung::pruefe($antwort['success'] && (string) $db->get_var("SELECT og_title FROM cms_seo_meta WHERE content_type = 'post' AND content_id = ?", [$key->id]) === 'Vorhanden', 'Feld, das die Fassung noch nicht kennt, bleibt', $antwort);
    Fassung::gleich('draft_unavailable', $dienst->save(new DraftKey('page', 999999), ['title' => 'x'], $admin)['code'], 'Seite fehlt');
    foreach ([['unfug', 1, ''], ['post', 0, ''], ['post', 1, "x' OR 1"]] as [$typ, $id, $sprache]) {
        try {
            new DraftKey($typ, $id, $sprache);
            Fassung::pruefe(false, 'Ungültiger Schlüssel abgelehnt: ' . $typ);
        } catch (InvalidArgumentException) {
            Fassung::pruefe(true, 'Ungültiger Schlüssel abgelehnt: ' . $typ);
        }
    }
    Fassung::gleich('draft_unavailable', $dienst->save(new DraftKey('post', 999999), ['title' => 'x'], $admin)['code'], 'Beitrag fehlt');
});

require __DIR__ . '/anbindung.php';

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
