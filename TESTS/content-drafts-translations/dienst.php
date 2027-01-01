<?php
/** Teil von content-drafts-translations, läuft in der Testinstallation: Arbeitsfassungen von Sprachfassungen auf der Ebene der Dienste. */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Content\Drafts\ContentDraftRepository;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\EnglishSeo;
use CMS\Services\Content\Drafts\TranslationDraftProvider;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\Translation\FeatureTranslation;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationMirror;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Media\Usage\DownloadReferenceExtractor;
use CMS\Services\Media\Usage\KnowledgebaseReferenceExtractor;
use CMS\Services\TranslationStatusService;

require dirname(__DIR__) . '/content-drafts/helfer.php';

$_SERVER['REQUEST_METHOD'] = 'POST';
$db = Fassung::db();
$admin = Fassung::als('admin');
$dienst = ContentDraftService::getInstance();
$tabelle = TranslationRepository::getInstance();
\CMS\Services\SEOService::getInstance();
\CMS\Services\RedirectService::getInstance();
/** Formular eines eben geöffneten Editors. */
$formular = static function (DraftKey $key, int $nutzer) use ($dienst): array {
    $stand = (new DraftEditor())->state($key, $nutzer) ?? throw new LogicException('Kein Editor');

    return ($stand['fields'] ?: $dienst->providerFor($key)->currentFields($key)) + ['type' => $key->type, 'id' => (string) $key->id, 'locale' => $key->locale, 'status' => 'published',
        'draft_version' => $stand['version'], 'draft_read' => $stand['read'], 'draft_controls' => $stand['controls'], 'edit_base_version' => $dienst->providerFor($key)->formVersion($key), 'edit_session' => bin2hex(random_bytes(16))];
};
$speichere = static fn (DraftKey $key, array $post): array => array_diff_key((new TranslationsModule())->save($key->type, $key->id, $key->locale, $post), ['runtime_context' => 1]);
$arten = ['post/fr', 'page/fr', 'content_entry/fr', 'kb_entry/en', 'kb_entry/fr', 'download/en', 'download/fr'];

Fassung::teil('Veröffentlichen wie direktes Speichern', static function () use ($db, $formular, $speichere, $arten, $tabelle): void {
    $hooks = [];
    Hooks::addAction(TranslationEditorService::SAVE_HOOK, static function (string $typ, int $id, string $sprache) use (&$hooks): void {
        $hooks[] = [$typ, $sprache];
    }, 10, 3);
    foreach ($arten as $art) {
        $ergebnis = [];
        foreach ([false, true] as $ueber) {
            $key = Fassung::inhalt($art, ['slug' => 'gleich-alt', 'title' => 'Ancien', 'content' => '']);
            $text = $key->type === 'kb_entry' ? 'section_content_notes' : 'content';
            $hooks = [];
            $post = ['title' => 'Nouveau', 'slug' => 'gleich-neu', $text => Fassung::text('Nouveau <b>gras</b>'), 'meta_title' => 'Titre', 'excerpt' => 'Extrait'] + $formular($key, 1);
            if ($ueber) {
                $antwort = $speichere($key, ['save_target' => 'draft'] + $post);
                Fassung::pruefe($antwort['success'] && Fassung::fassung($key) !== null && $hooks === [] && Fassung::zeile($key)['title'] !== 'Nouveau', "{$art}: die Fassung ändert nichts Öffentliches", $antwort);
                $antwort = $speichere($key, ['save_target' => 'publish'] + $formular($key, 1));
            } else {
                $antwort = $speichere($key, ['save_target' => 'publish'] + $post);
            }
            Fassung::pruefe($antwort['success'] && Fassung::fassung($key) === null, "{$art}: veröffentlicht" . ($ueber ? ' über die Fassung' : ''), $antwort);
            $ergebnis[] = [array_diff_key(Fassung::zeile($key), array_flip(['id', 'entity_id', 'created_at', 'updated_at', 'published_at', 'source_version'])), $hooks,
                array_column($tabelle->revisions($key->type, $key->id, $key->locale), 'title')];
            Fassung::pruefe(TranslationStatusService::matchesSource((string) Fassung::zeile($key)['source_version'], (array) TranslationEditorService::getInstance()->entity($key->type, $key->id)), "{$art}: gilt als aktuell");
            $weiter = (int) $db->get_var("SELECT COUNT(*) FROM cms_redirect_rules WHERE source_path LIKE '%gleich-alt%' AND target_url LIKE '%gleich-neu%'");
            $ergebnis[array_key_last($ergebnis)][] = $weiter > 0;
            $tabelle->delete($key->type, $key->id, $key->locale);
            $db->execute("DELETE FROM cms_redirect_rules WHERE source_path LIKE '%gleich-%'");
        }
        Fassung::gleich($ergebnis[0], $ergebnis[1], "{$art}: gleiche Zeile, Hooks, Versionen und Weiterleitung");
        Fassung::pruefe($ergebnis[1][0]['title'] === 'Nouveau' && $ergebnis[1][1] === [[$key->type, $key->locale]], "{$art}: genau einmal bekannt gegeben", $ergebnis[1][1]);
    }
});

Fassung::teil('Felder hin und zurück', static function (): void {
    foreach (['post', 'kb_entry', 'download'] as $typ) {
        $key = Fassung::uebersetzung($typ);
        $stand = TranslationEditorService::snapshot(Fassung::zeile($key));
        $felder = TranslationDraftProvider::fromSnapshot($typ, $stand);
        Fassung::gleich($felder, TranslationDraftProvider::fromSnapshot($typ, TranslationDraftProvider::toInput($typ, $felder)), "{$typ}: nichts geht verloren");
        Fassung::gleich($felder, array_replace($felder, TranslationDraftProvider::fromForm($typ, ['title' => $felder['title'], 'content' => $stand['content'], 'meta' => $stand['meta']])), "{$typ}: Formular mit verbundenem Text");
    }
});

Fassung::teil('Nur veröffentlichte Fassungen, nur eingeschaltete Sprachen', static function () use ($dienst, $formular, $speichere, $tabelle, $admin): void {
    $key = Fassung::uebersetzung('post', 'fr', ['status' => 'draft']);
    Fassung::gleich(null, (new DraftEditor())->state($key, $admin), 'Entwurf: keine Oberfläche');
    $antwort = $speichere($key, ['save_target' => 'draft', 'title' => 'Direkt'] + ['content' => Fassung::text('x'), 'status' => 'draft']);
    Fassung::pruefe(!$antwort['success'] && Fassung::fassung($key) === null, 'Entwurf: „draft“ ohne Fassung wird abgelehnt', $antwort);
    $antwort = $speichere($key, ['title' => 'Direkt', 'content' => Fassung::text('x'), 'status' => 'draft']);
    Fassung::gleich([true, 'Direkt'], [$antwort['success'], Fassung::zeile($key)['title']], 'Entwurf: altes Formular speichert wie bisher');
    $deutsch = new DraftKey('post', $key->id, 'es');
    Fassung::gleich(null, (new DraftEditor())->state($deutsch, $admin), 'abgeschaltete Sprache');
    $papierkorb = Fassung::uebersetzung('post');
    Fassung::db()->execute("UPDATE cms_posts SET status = 'trash' WHERE id = ?", [$papierkorb->id]);
    Fassung::gleich(null, (new DraftEditor())->state($papierkorb, $admin), 'Papierkorb');
});

Fassung::teil('Rechte', static function () use ($formular, $speichere): void {
    $key = Fassung::uebersetzung('post');
    $autor = Fassung::als('autor');
    $post = $formular($key, $autor);
    $kontext = (new TranslationsModule())->editContext('post', $key->id, 'fr');
    $ansicht = (static function (array $kontext): string {
        [$data, $csrfToken] = [$kontext['data'], ''];
        extract($kontext['template_vars']);
        ob_start();
        require $kontext['view_file'];

        return (string) ob_get_clean();
    })($kontext);
    // Die Karte „Notizen“ (4.5.1) hat eigene Formulare zum Löschen; hier geht es um die Sprachfassung.
    $ansicht = (string) preg_replace('~<section[^>]*id="contentNotes-.*?</section>~s', '', $ansicht);
    Fassung::pruefe(str_contains($ansicht, 'name="save_target" value="draft" class="btn') && !str_contains($ansicht, 'name="save_target" value="publish"') && !str_contains($ansicht, 'value="delete"') && str_contains($ansicht, 'Ohne Freigaberecht speicherst du'),
        'Ansicht ohne Freigaberecht: nur die Arbeitsfassung, kein Löschen, mit Hinweis');
    $antwort = $speichere($key, ['save_target' => 'publish', 'title' => 'Ungefragt'] + $post);
    Fassung::pruefe(!$antwort['success'] && Fassung::zeile($key)['title'] !== 'Ungefragt', 'ohne Freigaberecht nicht direkt', $antwort);
    $antwort = $speichere($key, ['save_target' => 'draft', 'title' => 'Vorschlag'] + $post);
    Fassung::gleich([true, 'Vorschlag'], [$antwort['success'], json_decode(Fassung::fassung($key)['fields_json'] ?? '[]', true)['title'] ?? null], 'aber als Arbeitsfassung');
    $antwort = $speichere($key, ['save_target' => 'publish'] + $formular($key, $autor));
    Fassung::pruefe(!$antwort['success'] && Fassung::fassung($key) !== null && Fassung::zeile($key)['title'] !== 'Vorschlag', 'Fassung veröffentlichen auch nicht', $antwort);
    $antwort = (new TranslationsModule())->delete($key->type, $key->id, $key->locale, ['draft_version' => $formular($key, $autor)['draft_version']]);
    Fassung::pruefe(!$antwort['success'] && Fassung::fassung($key) !== null, 'und nicht löschen', $antwort);
    $redakteur = Fassung::als('redakteur');
    $antwort = $speichere($key, ['save_target' => 'publish'] + $formular($key, $redakteur));
    Fassung::gleich([true, 'Vorschlag'], [$antwort['success'], Fassung::zeile($key)['title']], 'mit Freigaberecht');
});

Fassung::teil('Löschen nimmt die Arbeitsfassung mit', static function () use ($db, $formular, $speichere, $admin, $arten, $tabelle): void {
    $anlegen = static function (string $art) use ($formular, $speichere, $admin): DraftKey {
        $key = Fassung::inhalt($art);
        $speichere($key, ['save_target' => 'draft', 'title' => 'Nur Fassung'] + $formular($key, $admin));
        Fassung::pruefe(Fassung::fassung($key) !== null, "{$art}: Ausgangslage");

        return $key;
    };
    $modul = new TranslationsModule();
    $key = $anlegen('post/fr');
    $antwort = $modul->delete('post', $key->id, 'fr');
    Fassung::pruefe(!$antwort['success'] && Fassung::fassung($key) !== null && Fassung::zeile($key) !== [], 'nicht gezeigte Fassung: erst prüfen', $antwort);
    $antwort = $modul->delete('post', $key->id, 'fr', ['draft_version' => 'veraltet']);
    Fassung::pruefe(!$antwort['success'], 'auch bei veralteter Angabe');
    $antwort = $modul->delete('post', $key->id, 'fr', ['draft_version' => $formular($key, $admin)['draft_version']]);
    Fassung::gleich([true, null, []], [$antwort['success'], Fassung::fassung($key), Fassung::zeile($key)], 'gezeigte Fassung');
    foreach (['post/fr' => 'post_deleted', 'page/fr' => 'page_deleted', 'content_entry/fr' => 'content_entry_deleted', 'download/fr' => 'download_deleted', 'kb_entry/fr' => 'cms_knowledgebase_entry_deleted'] as $art => $hook) {
        $key = $anlegen($art);
        Hooks::doAction($hook, $key->id);
        Fassung::gleich(null, Fassung::fassung($key), "{$art}: Inhalt endgültig gelöscht");
    }
    $key = $anlegen('download/fr');
    $andere = $anlegen('post/fr');
    $tabelle->deleteType('download');
    Fassung::pruefe(Fassung::fassung($key) === null && Fassung::fassung($andere) !== null, 'Bereich zurückgesetzt, andere bleiben');
    $db->execute("DELETE FROM cms_content_translations WHERE entity_type = 'post' AND entity_id = ?", [$andere->id]);
    (new ContentDraftRepository($db))->deleteOrphans();
    Fassung::gleich(null, Fassung::fassung($andere), 'Rest ohne Sprachfassung');
});

Fassung::teil('Medien aus der Arbeitsfassung', static function () use ($formular, $speichere, $admin): void {
    foreach (['download/fr' => DownloadReferenceExtractor::class, 'kb_entry/fr' => KnowledgebaseReferenceExtractor::class] as $art => $klasse) {
        $key = Fassung::inhalt($art);
        $feld = $key->type === 'kb_entry' ? 'section_content' : 'content';
        $antwort = $speichere($key, ['save_target' => 'draft', $feld => Fassung::bild('/uploads/nur-fassung.png')] + $formular($key, $admin));
        $gefunden = (string) json_encode((new $klasse(Fassung::db()))->load($key->id), JSON_UNESCAPED_SLASHES);
        Fassung::pruefe($antwort['success'] && str_contains($gefunden, 'nur-fassung.png'), "{$art}: Bild gilt als verwendet", [$antwort, $gefunden]);
    }
});

Fassung::teil('Fingerabdruck der Quelle', static function (): void {
    $spalten = static fn (string $kennung): string => (string) json_encode(['blocks' => [['id' => $kennung . '1', 'type' => 'columns', 'data' => ['cols' => [['blocks' => [['id' => $kennung . '2', 'type' => 'paragraph', 'data' => ['text' => 'Text']]]]]]]]]);
    $zeile = static fn (string $kennung, string $titel = 'T'): array => ['title' => $titel, 'content' => $spalten($kennung), 'excerpt' => ''];
    Fassung::gleich(TranslationStatusService::sourceHash($zeile('a')), TranslationStatusService::sourceHash($zeile('b')), 'neue Kennungen, auch verschachtelt, zählen nicht');
    Fassung::pruefe(TranslationStatusService::sourceHash($zeile('a')) !== TranslationStatusService::sourceHash($zeile('a', 'U')), 'neuer Text schon');
    $dokument = json_decode($spalten('a'), true);
    unset($dokument['blocks'][0]['id']);
    $alt = sha1("T\0" . json_encode($dokument['blocks'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\0");
    Fassung::pruefe(TranslationStatusService::matchesSource($alt, $zeile('a')) && !TranslationStatusService::matchesSource($alt, $zeile('a', 'U')), 'Werte aus 4.4 gelten weiter');
});

Fassung::teil('KI und „Übersetzung anlegen“ überschreiben nichts', static function () use ($formular, $speichere, $admin): void {
    $key = Fassung::uebersetzung('post');
    $speichere($key, ['save_target' => 'draft', 'title' => 'Bleibt'] + $formular($key, $admin));
    [$zeile, $fassung] = [Fassung::zeile($key), Fassung::fassung($key)];
    $modul = new TranslationsModule();
    $modul->createFromSource('post', $key->id, 'fr');
    $antwort = (new ReflectionMethod($modul, 'translateToDraft'))->invoke($modul, 'post', $key->id, 'fr');
    Fassung::pruefe(!$antwort['success'], 'KI-Entwurf abgelehnt', $antwort);
    Fassung::gleich([$zeile, $fassung], [Fassung::zeile($key), Fassung::fassung($key)], 'Zeile und Arbeitsfassung unverändert');
});

Fassung::teil('Wiederherstellen aus einem alten Fenster', static function () use ($formular, $speichere, $admin, $tabelle): void {
    $key = Fassung::uebersetzung('post', 'fr', ['title' => 'Erster']);
    $speichere($key, ['save_target' => 'publish', 'title' => 'Zweiter'] + $formular($key, $admin));
    $version = (int) $tabelle->revisions('post', $key->id, 'fr')[0]['id'];
    $modul = new TranslationsModule();
    $speichere($key, ['save_target' => 'draft', 'title' => 'Fremde Fassung'] + $formular($key, $admin));
    $fassung = Fassung::fassung($key);
    $antwort = $modul->restore('post', $key->id, 'fr', $version);
    Fassung::gleich([$fassung['fields_json'], 'Zweiter'], [Fassung::fassung($key)['fields_json'] ?? null, Fassung::zeile($key)['title']], 'bestehende Arbeitsfassung wird nicht ungesehen ersetzt');
    Fassung::pruefe(!$antwort['success'], 'mit Meldung', $antwort);
    (new DraftEditor())->discard($key, $formular($key, $admin), $admin);
    $antwort = $modul->restore('post', $key->id, 'fr', $version);
    Fassung::gleich([true, 'Erster'], [$antwort['success'], Fassung::zeile($key)['title']], 'ohne Arbeitsfassung wie in 4.4');
});

Fassung::teil('Abbruch nach dem Schreiben', static function () use ($dienst, $admin, $db): void {
    $key = Fassung::uebersetzung('post', 'fr', ['slug' => 'abbruch-alt']);
    $provider = $dienst->providerFor($key);
    $basis = $provider->currentFields($key);
    $change = $provider->clean($key, ['title' => 'Ecrit', 'slug' => 'abbruch-neu'] + $basis, $admin, [], false, ['status' => 'published']);
    $provider->prepare($change, static fn (): null => null);
    $provider->apply($change);
    $gerufen = 0;
    Hooks::addAction(TranslationEditorService::SAVE_HOOK, static function () use (&$gerufen): void {
        $gerufen++;
    });
    $wieder = $provider->resume($key, $change->fields, $basis, $admin);
    $antwort = $provider->announce($wieder);
    Fassung::pruefe($antwort['success'] && $gerufen === 1 && (int) $db->get_var("SELECT COUNT(*) FROM cms_redirect_rules WHERE source_path LIKE '%abbruch-alt%'") > 0, 'Bekanntgabe samt Weiterleitung nachgeholt', $antwort);
});

Fassung::teil('Unbekannte Blöcke', static function () use ($dienst, $admin, $arten, $speichere, $formular): void {
    $fremd = ['id' => 'fremd00001', 'type' => 'pluginKarte', 'data' => ['ort' => 'Lyon', 'tief' => ['a' => [1, 2]]]];
    $dokument = static fn (string $art, array ...$bloecke): string => str_starts_with($art, 'kb_entry')
        ? FeatureTranslation::join(['content_notes' => (string) json_encode(['blocks' => $bloecke], JSON_UNESCAPED_SLASHES)])
        : (string) json_encode(['time' => 1, 'blocks' => $bloecke, 'version' => '2.31.0'], JSON_UNESCAPED_SLASHES);
    $absatz = static fn (string $text): array => ['id' => 'b000000001', 'type' => 'paragraph', 'data' => ['text' => $text]];
    foreach ($arten as $art) {
        $key = Fassung::inhalt($art, ['content' => $dokument($art, $fremd, $absatz('Alt'))]);
        $feld = $key->type === 'kb_entry' ? 'section_content_notes' : 'content';
        $einzeln = static fn (array ...$bloecke): string => (string) json_encode(['time' => 1, 'blocks' => $bloecke, 'version' => '2.31.0'], JSON_UNESCAPED_SLASHES);
        $text = static fn (): string => (string) json_encode(Fassung::fassung($key), JSON_UNESCAPED_UNICODE);
        $antwort = $speichere($key, ['save_target' => 'draft', $feld => $einzeln($fremd, $absatz('Neu <script>alert(1)</script>'))] + $formular($key, $admin));
        $antwort = $speichere($key, ['save_target' => 'draft', $feld => $einzeln($fremd, $absatz('Neuer'), ['id' => 'neu0000001', 'type' => 'unterschieben', 'data' => ['x' => '1']])] + $formular($key, $admin));
        Fassung::pruefe($antwort['success'] && !str_contains($text(), 'unterschieben'), "{$art}: ein neuer unbekannter Block wird nicht angenommen", $text());
        $antwort = $speichere($key, ['save_target' => 'publish'] + $formular($key, $admin));
        $inhalt = (string) Fassung::zeile($key)['content_json'];
        $bloecke = json_decode($inhalt, true)['blocks'] ?? [];
        Fassung::gleich([true, $fremd['type'], $fremd['data'], 'Neuer'], [$antwort['success'], $bloecke[0]['type'] ?? '', $bloecke[0]['data'] ?? null, $bloecke[1]['data']['text'] ?? ''], "{$art}: fremder Block bleibt bis zur Veröffentlichung");
    }
});

Fassung::teil('Englische SEO-Angaben gehören zur Arbeitsfassung des Inhalts', static function () use ($dienst, $tabelle, $admin): void {
    foreach (['post', 'page', 'content_entry'] as $art) {
        $modul = new TranslationsModule();
        $key = Fassung::inhalt($art);
        $typ = $key->type;
        TranslationMirror::getInstance()->sync($typ, $key->id);
        $seite = static fn (): array => $modul->editContext($typ, $key->id, 'en')['data'];
        $meta = static fn (): array => $tabelle->find($typ, $key->id, 'en')['meta'] ?? [];
        $antwort = $modul->save($typ, $key->id, 'en', ['meta' => ['meta_title' => 'Direct'], 'edit_base_version' => $seite()['edit_version']]);
        Fassung::gleich([true, ['meta_title' => 'Direct']], [$antwort['success'], $meta()], "{$typ}: ohne Fassung sofort");
        $stand = (new DraftEditor())->state($key, $admin);
        $antwort = $dienst->save($key, ['title' => 'Nur Fassung'], $admin, 'de', $stand['version']);
        Fassung::pruefe($antwort['success'], "{$typ}: Ausgangslage", $antwort);
        Fassung::gleich([true, 'Direct'], [$seite()['seo_draft'], $seite()['values']['meta']['meta_title'] ?? null], "{$typ}: Seite nennt die Fassung");
        $geladen = $seite()['edit_version'];
        $antwort = $modul->save($typ, $key->id, 'en', ['meta' => ['meta_title' => 'Later', 'canonical_url' => 'https://example.test/x'], 'edit_base_version' => $geladen]);
        Fassung::gleich([true, ['meta_title' => 'Direct'], 'Later'], [$antwort['success'], $meta(), $seite()['values']['meta']['meta_title'] ?? null], "{$typ}: mit Fassung dorthin, veröffentlicht bleibt");
        $antwort = $modul->save($typ, $key->id, 'en', ['meta' => ['meta_title' => 'Veraltet'], 'edit_base_version' => $geladen]);
        Fassung::pruefe(!$antwort['success'] && ($antwort['runtime_context']['data']['values']['meta']['meta_title'] ?? '') === 'Veraltet' && $seite()['values']['meta']['meta_title'] === 'Later', "{$typ}: altes Fenster ersetzt nichts, Eingabe bleibt");
        $antwort = $modul->save($typ, $key->id, 'en', ['meta' => ['canonical_url' => 'kein link']]);
        Fassung::pruefe(!$antwort['success'], "{$typ}: ungültige Adresse abgelehnt");
        $stand = (new DraftEditor())->state($key, $admin);
        Fassung::pruefe(str_contains((string) json_encode($stand['comparison'], JSON_UNESCAPED_UNICODE), 'SEO-Angaben (Englisch)'), "{$typ}: Editor zeigt den Unterschied");
        $antwort = Fassung::speichere($key, ['id' => (string) $key->id, 'editor_locale' => 'de', 'save_target' => 'publish', 'draft_version' => $stand['version'], 'draft_read' => $stand['read'], 'draft_controls' => $stand['controls'],
            'edit_base_version' => $dienst->providerFor($key)->formVersion($key), 'edit_session' => bin2hex(random_bytes(8))] + (array) json_decode($stand['controls'], true) + $stand['fields'], $admin);
        Fassung::gleich([true, 'Later', 'Nur Fassung', null], [$antwort['success'], $meta()['meta_title'] ?? null, Fassung::zeile($key)['title'], Fassung::fassung($key)], "{$typ}: mit dem Inhalt veröffentlicht");
    }
    // Englisch bisher nur in der Arbeitsfassung
    $key = Fassung::beitrag(['title_en' => '', 'slug_en' => '', 'content_en' => '', 'excerpt_en' => '', 'slug' => 'nur-deutsch']);
    $modul = new TranslationsModule();
    Fassung::gleich(null, $modul->editContext('post', $key->id, 'en'), 'ohne englischen Text keine SEO-Seite');
    $antwort = $dienst->save($key, ['title_en' => 'Only draft', 'content_en' => Fassung::text('Draft text')], $admin, 'en', (new DraftEditor())->state($key, $admin)['version']);
    Fassung::pruefe($antwort['success'] && $modul->editContext('post', $key->id, 'en') !== null, 'mit englischem Text in der Arbeitsfassung schon', $antwort);
    $antwort = $modul->save('post', $key->id, 'en', ['meta' => ['meta_title' => 'Early']]);
    $stand = (new DraftEditor())->state($key, $admin);
    Fassung::pruefe($antwort['success'] && $tabelle->find('post', $key->id, 'en') === null, 'SEO-Angaben dort gespeichert', $antwort);
    $antwort = (new PostsModule())->saveFromEditor(['id' => (string) $key->id, 'editor_locale' => 'en', 'save_target' => 'publish', 'draft_version' => $stand['version'], 'draft_read' => $stand['read'], 'draft_controls' => $stand['controls'],
        'edit_base_version' => EditLockService::getInstance()->version('post', $key->id), 'edit_session' => bin2hex(random_bytes(8))] + (array) json_decode($stand['controls'], true) + $stand['fields'], $admin);
    Fassung::gleich([true, ['meta_title' => 'Early']], [$antwort['success'], $tabelle->find('post', $key->id, 'en')['meta'] ?? null], 'erscheinen mit der ersten englischen Fassung');
    Fassung::gleich('', EnglishSeo::encode(['meta_title' => ' ', 'fremd' => 'x']), 'leere und fremde Angaben fallen weg');
});

echo '@@', json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), '@@';
