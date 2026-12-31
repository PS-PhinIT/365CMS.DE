<?php
/** Teil von content-save-contract, läuft in der Testinstallation: Prüfen schreibt nichts, Schreiben ist umkehrbar, Bekanntgeben kommt danach. */

declare(strict_types=1);

use CMS\Auth;
use CMS\Database;
use CMS\Hooks;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\PostRevisionService;
use CMS\Services\SEOService;

\CMS\Bootstrap::instance();
require_once ABSPATH . 'admin/modules/posts/PostsModule.php';
require_once ABSPATH . 'admin/modules/pages/PagesModule.php';

$db = Database::instance();
$pdo = $db->getPdo();
$alsKonto = static function (string $name) use ($db): int {
    $konto = $db->get_row('SELECT * FROM cms_users WHERE username = ?', [$name]);
    (new ReflectionProperty(Auth::class, 'currentUser'))->setValue(Auth::instance(), $konto);

    return (int) $konto->id;
};
$pruefungen = [];
$pruefe = static function (bool $ok, string $text, mixed $detail = '') use (&$pruefungen): void {
    $pruefungen[] = [$ok, $text, $ok ? '' : mb_substr(is_string($detail) ? $detail : (string) json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 1500)];
};
$nutzer = $alsKonto('admin');
$module = ['post' => new PostsModule(), 'page' => new PagesModule()];
$text = static fn (string $inhalt): string => (string) json_encode(['blocks' => [['id' => 'n1', 'type' => 'paragraph', 'data' => ['text' => $inhalt]]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$zeile = static fn (string $art, int $id): array => (array) $db->get_row("SELECT * FROM cms_{$art}s WHERE id = ?", [$id]);

/** Schreibende Anweisungen dieser Verbindung, ausgelöste Hooks und Dateien. */
$spuren = static function () use ($pdo): array {
    $befehle = [];
    foreach ($pdo->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_insert','Com_update','Com_delete','Com_replace','Com_insert_select','Com_update_multi','Com_delete_multi','Com_create_table','Com_alter_table')")->fetchAll(PDO::FETCH_KEY_PAIR) as $name => $anzahl) {
        $befehle[$name] = (int) $anzahl;
    }
    $dateien = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH . 'uploads', FilesystemIterator::SKIP_DOTS)) as $datei) {
        $dateien[] = $datei->getPathname();
    }
    sort($dateien);
    $hooks = array_filter((new ReflectionProperty(Hooks::class, 'firedActions'))->getValue(), static fn (string $hook): bool => preg_match('/save|status|copy/', $hook) === 1, ARRAY_FILTER_USE_KEY);

    return [$befehle, $dateien, $hooks];
};
$filter = 0;
foreach (['post', 'page'] as $art) {
    Hooks::addFilter("cms_prepare_{$art}_save_payload", static function (mixed $payload) use (&$filter): mixed {
        $filter++;

        return $payload;
    });
}

$aktuell = [];
foreach ($inhalte as $art => $id) {
    $modul = $module[$art];
    $aktuell[$art] = $modul->currentFields($id);
    $pruefe($modul->currentFields(999999) === null, "{$art}: keine Feldwerte ohne Inhalt");
    $felderliste = array_merge(...array_values($modul::FIELDS));
    $pruefe(array_diff($felderliste, array_keys($aktuell[$art])) === [] && array_diff(array_keys($aktuell[$art]), $felderliste) === [], "{$art}: Werte zu genau den Feldern der Liste", array_keys($aktuell[$art]));

    // Prüfen
    $eingabe = [
        'title' => 'Fassung <b>DE</b>', 'title_en' => 'Draft EN', 'slug' => 'fassung-' . $art, 'slug_en' => 'Draft ' . $art, 'content' => $text('Neu <script>alert(1)</script>'), 'content_en' => $text('New'), 'meta_title' => 'Fassungstitel',
        'og_title' => 'Fassung OG', 'category_id' => (int) $db->get_var("SELECT id FROM cms_post_categories WHERE slug = 'outlook'"), 'expires_date' => '2098-01-01', 'expires_time' => '00:00', 'featured_image' => '/uploads/fassung.png', 'custom_fields' => ['preis' => '7', 'hinweis' => 'Fassung'],
        'status' => 'draft', 'publish_date' => '2000-01-01', 'publish_intent' => 'publish', 'author_id' => 99, 'unbekannt' => 'x', 'treat_update_as_new' => '1',
    ] + ($art === 'post' ? ['tags' => 'Ganz neu ' . $art . ', Neu eins', 'additional_category_ids' => []] : ['hide_title' => '0']);
    SEOService::getInstance();
    $vorher = $spuren();
    $gespeichert = $zeile($art, $id);
    $geprueft = $modul->checkFields($id, $eingabe, $nutzer);
    $pruefe($geprueft['success'] === true, "{$art}: vollständige Feldmenge wird angenommen", $geprueft['error'] ?? '');
    $fehler = array_map(static fn (array $falsch): string => $modul->checkFields($id, $falsch, $nutzer)['error'] ?? 'angenommen', [
        'Titel' => ['title' => '', 'title_en' => ''], 'Liste' => ['title' => ['x']], 'Datum' => ['content_updated_date' => 'x'], 'Ablauf' => ['expires_date' => 'x'], 'Adresse' => ['canonical_url' => 'https://example.test/' . str_repeat('a', 500)],
        'Slug' => ['slug' => $art === 'post' ? 'schon-da' : 'seite-schon-da'], 'Feld' => ['custom_fields' => ['preis' => 'viel']],
    ]);
    $pruefe(!in_array('angenommen', $fehler, true) && count(array_unique($fehler)) === count($fehler), "{$art}: Fehler wie beim Speichern", $fehler);
    $pruefe(($modul->checkFields(999999, $eingabe, $nutzer)['success'] ?? true) === false, "{$art}: fehlender Inhalt wird abgelehnt");
    $modul->checkPublish($geprueft['save'], true);
    $vorschau = $modul->previewFields($id, $eingabe);
    $modul->formEditData($geprueft['fields'] + ['id' => $id], 'de', true);
    $pruefe($spuren() === $vorher && $filter === 0, "{$art}: Prüfen, Vorschau und Editordaten schreiben nichts und lösen nichts aus", [$vorher, $spuren()]);
    $pruefe($zeile($art, $id) === $gespeichert, "{$art}: Zeile bleibt beim Prüfen unverändert");

    $felder = $geprueft['fields'];
    $pruefe(array_diff(array_keys($felder), $felderliste) === [], "{$art}: Status, Autor, Termine und Unbekanntes gehören nicht zur Fassung", array_keys($felder));
    $pruefe($felder['title'] === 'Fassung DE' && $felder['slug_en'] === 'draft-' . $art, "{$art}: Feldwerte sind bereinigt", $felder);
    // Beiträge behalten den Text der Eingabe wie beim direkten Speichern; bereinigt wird die Ausgabe.
    $pruefe($art === 'post' ? $felder['content'] === $eingabe['content'] : !str_contains($felder['content'], '<script'), "{$art}: Inhalt", $felder['content']);
    $pruefe(!str_contains(\CMS\Services\EditorJsRenderer::getInstance()->render($felder['content']), '<script'), "{$art}: Ausgabe des Inhalts ist bereinigt");
    $pruefe($felder['og_title'] === 'Fassung OG' && $felder['canonical_url'] === $aktuell[$art]['canonical_url'], "{$art}: fehlende Felder kommen aus der Zeile", $felder);
    $noch = $modul->checkFields($id, $felder, $nutzer);
    $pruefe(($noch['fields'] ?? null) == $felder, "{$art}: noch einmal prüfen ändert nichts", $noch);
    $unveraendert = $modul->checkFields($id, [], $nutzer);
    $pruefe(($unveraendert['fields'] ?? null) == $aktuell[$art], "{$art}: ohne Eingabe bleibt der gespeicherte Stand", ['ist' => array_udiff_assoc($unveraendert['fields'] ?? [], $aktuell[$art], static fn (mixed $a, mixed $b): int => $a == $b ? 0 : 1)] + $unveraendert);
    $pruefe($vorschau !== null && $vorschau['title'] === 'Fassung DE' && $vorschau['title_en'] === 'Draft EN' && $vorschau['status'] === $gespeichert['status'] && $vorschau['published_at'] === $gespeichert['published_at'], "{$art}: Vorschau zeigt beide Sprachen und den gespeicherten Status", $vorschau);

    // Vorbereiten und Schreiben, in einer äußeren Transaktion zurückgerollt
    $save = $geprueft['save'];
    $pruefe($modul->prepareSave($save) === null && $filter === 1, "{$art}: Vorbereiten ruft den Speicherfilter genau einmal auf", $filter);
    $filter = 0;
    $tabellen = static fn (): array => [$zeile($art, $id), $db->get_results('SELECT * FROM cms_seo_meta ORDER BY id'), $db->get_results('SELECT * FROM cms_post_tag_rel ORDER BY post_id, tag_id'), $db->get_results('SELECT * FROM cms_post_category_rel ORDER BY id'), (int) $db->get_var('SELECT COUNT(*) FROM cms_page_revisions')];
    $stand = $tabellen();
    $vorher = $spuren();
    $pdo->beginTransaction();
    $modul->applySave($save);
    $offen = $pdo->inTransaction();
    $innen = $zeile($art, $id);
    $pdo->rollBack();
    $pruefe($offen && $innen['title'] === 'Fassung DE' && $innen['title_en'] === 'Draft EN', "{$art}: Schreiben läuft in der äußeren Transaktion", $innen);
    $pruefe($tabellen() == $stand, "{$art}: nach dem Zurückrollen ist nichts geschrieben");
    $pruefe($spuren()[1] === $vorher[1] && $spuren()[2] === $vorher[2], "{$art}: Schreiben löst keine Hooks aus und verschiebt keine Dateien");

    // Schreiben und Bekanntgeben
    $modul->applySave($save);
    $nachher = $zeile($art, $id);
    foreach (['status', 'author_id', 'published_at', 'created_at', 'planned_at'] as $spalte) {
        $pruefe($nachher[$spalte] === $gespeichert[$spalte], "{$art}: {$spalte} bleibt", [$gespeichert[$spalte], $nachher[$spalte]]);
    }
    $antwort = $modul->announceSave($save);
    $pruefe($antwort['success'] === true && $antwort['id'] === $id && Hooks::didAction("cms_after_{$art}_save") === ($vorher[2]["cms_after_{$art}_save"] ?? 0) + 1, "{$art}: Bekanntgeben meldet das Speichern einmal", $antwort);
    $pruefe((string) $zeile($art, $id)['expires_at'] === '2098-01-01 00:00:00', "{$art}: Ablaufdatum kommt mit dem Bekanntgeben", $zeile($art, $id)['expires_at']);
    $danach = $modul->currentFields($id);
    $verglichen = array_diff_key($danach, ['content' => 1, 'content_en' => 1]);
    $pruefe($verglichen == array_intersect_key($felder, $verglichen) && $danach['content'] === $felder['content'], "{$art}: gespeicherter Stand entspricht der geprüften Fassung", array_udiff_assoc($verglichen, $felder, static fn (mixed $a, mixed $b): int => $a == $b ? 0 : 1));

    // Formular: ein fehlendes Kästchen heißt „aus“, ein unvollständiges Formular lässt die SEO-Angaben stehen
    $formular = $modul->formFields(['title' => 'F', 'status' => 'draft', 'content' => 'Neu', 'content_original' => $text('Neu'), 'og_title' => 'X', 'sponsored_present' => '1']);
    $pruefe($formular['content'] === $text('Neu') && !isset($formular['og_title'], $formular['status']) && ($art === 'post' ? $formular['sponsored_enabled'] === '0' && $formular['additional_category_ids'] === [] : $formular['show_title_toc'] === '0'), "{$art}: Feldwerte aus dem Formular", $formular);
}

// Gründe gegen die Veröffentlichung nennt erst checkPublish(), nicht die Prüfung der Eingabe.
$db->execute("UPDATE cms_posts SET published_at = '2099-01-01 00:00:00' WHERE id = ?", [$inhalte['post']]);
$ohneBild = $module['post']->checkFields($inhalte['post'], ['featured_image' => ''], $nutzer);
$pruefe($ohneBild['success'] === true && str_contains((string) ($module['post']->checkPublish($ohneBild['save'], true)['error'] ?? ''), 'Checkliste'), 'Unvollständige Checkliste: Fassung ja, Veröffentlichung nein', $ohneBild['error'] ?? '');
$pflicht = $module['page']->checkFields($inhalte['page'], ['page_template' => 'pflicht', 'page_meta' => []], $nutzer);
$pruefe($pflicht['success'] === true && $module['page']->checkPublish($pflicht['save']) === null && str_contains((string) ($module['page']->checkPublish($pflicht['save'], true)['error'] ?? ''), 'Pflichtfeld'), 'Leeres Pflichtfeld: Fassung ja, Veröffentlichung nein', $pflicht['error'] ?? '');
$pruefe($module['post']->checkFields($inhalte['post'], ['custom_fields' => ['preis' => 'vie']], $nutzer, true)['success'] === true, 'Automatisches Speichern nimmt halb getippte Feldwerte hin');

// Eine Stelle für „darf an Freigegebenem ändern“
$ja = static fn (string $recht): bool => $recht === 'posts.publish';
$pruefe(ContentWorkflow::canChangePublished('post', 5, 5, $ja) && !ContentWorkflow::canChangePublished('page', 5, 5, $ja) && !ContentWorkflow::canChangePublished('post', 0, 5, $ja), 'canChangePublished(): Freigaberecht ohne zweite Person');
$redakteur = $alsKonto('redakteur');
$pruefe(!ContentWorkflow::canChangePublished('post', $redakteur, 1), 'canChangePublished(): ohne Angabe zählt das angemeldete Konto');

echo '@@', json_encode([
    'pruefungen' => $pruefungen, 'aktuell' => $aktuell, 'steuerfelder' => ContentFormFields::CONTROL,
    'felder' => array_map(static fn (object $modul): array => array_merge(...array_values($modul::FIELDS)), $module),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), '@@';
