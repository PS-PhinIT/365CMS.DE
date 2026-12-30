<?php
/** Teil von content-save-contract: Fälle für Seiten (PagesModule). Erwartet die Helfer aus faelle.php und faelle-beitraege.php. */

declare(strict_types=1);

use CMS\Hooks;

$seite = static function (array $anders = []) use ($text, $ms365): int {
    $n = Vertrag::naechste();

    return Vertrag::zeile('pages', $anders + [
        'title' => "Seite {$n}", 'title_en' => "Page {$n}", 'slug' => "seite-{$n}", 'slug_en' => "page-{$n}", 'content' => $text('Alter Text'), 'content_en' => $text('Old text'), 'excerpt' => 'Kurztext',
        'featured_image' => '/uploads/alt.png', 'status' => 'published', 'author_id' => Vertrag::$konten['admin'], 'category_id' => $ms365, 'hide_title' => 1, 'show_title_toc' => 0,
        'meta_title' => 'Alter Metatitel', 'meta_description' => 'Alte Beschreibung', 'page_template' => 'default', 'content_updated_at' => '2024-03-04 05:06:07',
        'published_at' => '2024-02-03 04:05:06', 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05',
    ]);
};
$seitenformular = static function (int $id, array $anders = []) use ($leereSeo): array {
    $page = $id > 0 ? (array) Vertrag::db()->get_row('SELECT * FROM cms_pages WHERE id = ?', [$id]) : [];
    $datum = static fn (string $spalte): array => empty($page[$spalte]) ? ['', ''] : explode(' ', substr((string) $page[$spalte], 0, 16));
    [$neuTag, $neuZeit] = $datum('content_updated_at');
    [$endeTag, $endeZeit] = $datum('expires_at');

    return $anders + [
        'id' => (string) $id, '_action' => 'save', 'editor_locale' => 'de',
        'title' => (string) ($page['title'] ?? ''), 'title_en' => (string) ($page['title_en'] ?? ''), 'slug' => (string) ($page['slug'] ?? ''), 'slug_en' => (string) ($page['slug_en'] ?? ''),
        'content' => (string) ($page['content'] ?? ''), 'content_en' => (string) ($page['content_en'] ?? ''), 'content_original' => (string) ($page['content'] ?? ''), 'content_en_original' => (string) ($page['content_en'] ?? ''),
        'status' => (string) ($page['status'] ?? 'draft'), 'category_id' => (string) ($page['category_id'] ?? 0), 'featured_image' => (string) ($page['featured_image'] ?? ''), 'featured_image_temp_path' => '',
        'hide_title' => (string) ($page['hide_title'] ?? 0), 'planned_date' => '', 'planned_time' => '', 'content_updated_date' => $neuTag, 'content_updated_time' => $neuZeit,
        'expires_date' => $endeTag, 'expires_time' => $endeZeit, 'review_due_date' => $datum('review_due_at')[0],
        'meta_title' => (string) ($page['meta_title'] ?? ''), 'meta_description' => (string) ($page['meta_description'] ?? ''), 'page_template' => (string) ($page['page_template'] ?? 'default'),
        'custom_fields_present' => '1', 'custom_fields' => ['preis' => '', 'hinweis' => ''],
    ] + $leereSeo;
};
$seiteSpeichern = static function (string $name, array $post, string $konto = 'admin') use ($seiten): void {
    $nutzer = Vertrag::als($konto);
    Vertrag::fall('seite/' . $name, static fn (): array => $seiten->save($post, $nutzer));
    Vertrag::als('admin');
};
$neueSeite = static fn (string $titel, array $anders = []): array => $seitenformular(0, $anders + ['title' => $titel, 'content' => $text('Neuer Text')]);

$seiteSpeichern('neu nur mit Titel', ['title' => 'Nur ein Titel']);
$seiteSpeichern('neu vollständig', $neueSeite('Über <b>uns</b> & Größe', $seo + [
    'title_en' => 'About us', 'slug_en' => 'About Us', 'content_en' => $text('English'), 'status' => 'published', 'category_id' => (string) $teams, 'hide_title' => '1', 'show_title_toc' => '1',
    'featured_image' => '/uploads/neu.png', 'meta_title' => 'Metatitel', 'meta_description' => 'Meta <i>Text</i>', 'content_updated_date' => '2024-06-07', 'planned_date' => '2099-01-02', 'planned_time' => '03:04',
    'expires_date' => '2099-02-03', 'expires_time' => '04:05', 'review_due_date' => '2099-03-04', 'page_template' => 'test', 'page_meta' => ['untertitel' => 'Unter'], 'custom_fields' => ['preis' => '12.5', 'hinweis' => 'Text'],
]));
$seiteSpeichern('neu nur Englisch', $seitenformular(0, ['editor_locale' => 'en', 'title_en' => 'English page', 'content_en' => $text('English only')]));
$seiteSpeichern('neu einreichen', $neueSeite('Eingereicht', ['publish_intent' => 'submit', 'workflow_comment' => 'Bitte prüfen']));
$seiteSpeichern('neu veröffentlichen ohne Freigaberecht', $neueSeite('Vom Redakteur', ['status' => 'published']), 'redakteur');
$seiteSpeichern('neu unbekannter Status', $neueSeite('Status fremd', ['status' => 'trash', 'publish_intent' => 'publish']));
$temp = $bild('pages/temp/titelbild.png');
$tempText = $bild('pages/temp/im-text.png');
$seiteSpeichern('neu mit temporären Bildern', $neueSeite('Mit Bildern', ['featured_image' => '/uploads/' . $temp, 'featured_image_temp_path' => $temp, 'content' => $bildtext('/uploads/' . $tempText)]));
$temp = $bild('pages/temp/abgelehnt.png');
$seiteSpeichern('neu abgelehnt lässt Bilder liegen', $neueSeite('Abgelehnt', ['featured_image_temp_path' => $temp, 'content_updated_date' => 'kaputt']));

$seite(['slug' => 'seite-schon-da', 'slug_en' => 'page-already-there']);
foreach ([
    'Feld als Liste' => ['excerpt' => ['x']], 'unbekannte Vorlage' => ['page_template' => 'gibt-es-nicht'], 'Vorlagenangaben als Text' => ['page_meta' => 'x'], 'Vorlagenangabe ungültig' => ['page_template' => 'test', 'page_meta' => ['quelle' => 'ftp://x']],
    'ohne Titel' => ['title' => ''], 'Slug nur Sonderzeichen' => ['slug' => '!!!'], 'Kategorie fehlt' => ['category_id' => '99999'], 'Slug vergeben' => ['slug' => 'seite-schon-da'], 'Slug als englischer vergeben' => ['slug' => 'page-already-there'],
    'englischer Slug vergeben' => ['slug_en' => 'page-already-there'], 'Slug einer Übersicht' => ['slug' => 'projekte'], 'englischer Slug einer Übersicht' => ['slug_en' => 'projekte'], 'Slug einer Sprache' => ['slug' => 'fr'],
    'Aktualisierung ungültig' => ['content_updated_date' => '2024-02-31'], 'geplantes Datum ungültig' => ['planned_date' => 'morgen'], 'Ablauf ungültig' => ['expires_date' => '2024-13-01'], 'Wiedervorlage ungültig' => ['review_due_date' => 'x'],
    'Bildadresse zu lang' => ['og_image' => $lang], 'Ablauf vorbei' => ['status' => 'published', 'expires_date' => '2020-01-01'], 'eigenes Feld ungültig' => ['custom_fields' => ['preis' => 'viel']],
    'Pflichtfeld leer' => ['status' => 'pending', 'page_template' => 'pflicht', 'custom_fields' => ['pflicht' => '']],
    'mehrere Fehler zugleich' => ['title' => '', 'slug' => 'seite-schon-da', 'expires_date' => 'x', 'canonical_url' => $lang],
] as $name => $anders) {
    $seiteSpeichern('abgelehnt: ' . $name, $neueSeite('Seitenfehler ' . $name, $anders));
}
$seiteSpeichern('fehlende Seite', $seitenformular(0, ['id' => '99999', 'title' => 'Weg']));
$seitenPapierkorb = $seite(['status' => 'trash', 'trashed_at' => '2024-04-04 04:04:04']);
$seiteSpeichern('Seite im Papierkorb', $seitenformular($seitenPapierkorb));

$id = $seite();
$seiteSpeichern('unverändert', $seitenformular($id));
$seiteSpeichern('Deutsch geändert, Englisch bleibt', $seitenformular($id, ['title' => 'Neu DE', 'content' => $text('Neuer Text'), 'title_en' => 'HIDDEN', 'slug_en' => 'hidden-page', 'content_en' => $text('HIDDEN'), 'hide_title' => '0', 'show_title_toc' => '1']));
$seiteSpeichern('Englisch geändert, Deutsch bleibt', $seitenformular($id, ['editor_locale' => 'en', 'title_en' => 'New EN', 'slug_en' => 'new-page', 'content_en' => $text('New text'), 'title' => 'VERSTECKT', 'slug' => 'versteckte-seite', 'content' => $text('VERSTECKT')]));
$seiteSpeichern('Slug geleert folgt dem Titel', $seitenformular($id, ['title' => 'Seitenslug aus dem Titel', 'slug' => '']));
$seiteSpeichern('Inhalt im Notfall-Editor gleich', $seitenformular($id, ['content' => 'Neuer Text']));
$seiteSpeichern('SEO-Karte ausgefüllt', $seitenformular($id, $seo));
$seiteSpeichern('SEO-Karte fehlt', $ohne($seitenformular($id, ['og_title' => 'geht verloren', 'meta_title' => 'geht verloren', 'meta_description' => 'geht verloren']), 'seo_form_complete'));
$seiteSpeichern('Vorlage mit Angaben', $seitenformular($id, ['page_template' => 'test', 'page_meta' => ['untertitel' => 'Unter', 'punkte' => "a\nb"]]));
$seiteSpeichern('Vorlage nicht im Formular', $ohne($seitenformular($id), 'page_template'));
$seiteSpeichern('Vorlage zurückgesetzt', $seitenformular($id, ['page_template' => 'default']));
$seiteSpeichern('eigene Felder', $seitenformular($id, ['custom_fields' => ['preis' => '3', 'hinweis' => 'H']]));
$seiteSpeichern('eigene Felder nicht im Formular', $ohne($seitenformular($id), 'custom_fields', 'custom_fields_present'));
$seiteSpeichern('Ablauf, Prüftermin und Kalender', $seitenformular($id, ['expires_date' => '2099-01-01', 'review_due_date' => '2099-02-02', 'planned_date' => '2099-03-03']));
$seiteSpeichern('als geprüft markiert', $seitenformular($id, ['review_done' => '1']));
$seiteSpeichern('Datumsfelder nicht im Formular', $ohne($seitenformular($id), 'expires_date', 'expires_time', 'review_due_date', 'planned_date', 'planned_time'));
$seiteSpeichern('Slug geändert, öffentlich', $seitenformular($id, ['slug' => 'seite-umgezogen']));
$seiteSpeichern('englischer Slug geändert, öffentlich', $seitenformular($id, ['editor_locale' => 'en', 'slug_en' => 'page-moved']));
$seiteSpeichern('Slug geändert, Entwurf', $seitenformular($seite(['status' => 'draft']), ['slug' => 'seitenentwurf-umgezogen']));
foreach (['draft' => ['published', 'pending'], 'pending' => ['draft', 'published', 'private'], 'private' => ['published'], 'published' => ['draft']] as $von => $ziele) {
    foreach ($ziele as $nach) {
        foreach (['admin', 'redakteur'] as $konto) {
            $seiteSpeichern("Status {$von} nach {$nach} ({$konto})", $seitenformular($seite(['status' => $von]), ['status' => $nach]), $konto);
        }
    }
}

$eingriff = null;
Hooks::addFilter('cms_prepare_page_save_payload', static function (mixed $payload) use (&$eingriff): mixed {
    return is_array($eingriff) ? array_merge($payload, $eingriff) : ($eingriff === false ? 'kein Feld' : $payload);
}, 60);
$seitenfehler = false;
Hooks::addAction('cms_after_page_save', static function () use (&$seitenfehler): void {
    if ($seitenfehler) {
        throw new RuntimeException('Testfehler');
    }
}, 3);
foreach (['Werte ersetzt' => ['title' => 'Vom Filter', 'hide_title' => 0, 'status' => 'published'], 'fremder Status' => ['status' => 'trash'], 'kein Feld zurück' => false] as $name => $eingriff) {
    $seiteSpeichern('Filter: ' . $name, $seitenformular($seite(['status' => 'draft']), ['title' => 'Vor dem Filter']));
    $seiteSpeichern('Filter ohne Freigaberecht: ' . $name, $seitenformular($seite(['status' => 'draft']), ['title' => 'Vor dem Filter']), 'redakteur');
}
$eingriff = null;
$seitenfehler = true;
$seiteSpeichern('Folgeaktion scheitert', $seitenformular($seite(), ['title' => 'Trotz Fehler', 'expires_date' => '2099-01-01']));
$seitenfehler = false;
foreach (['cms_seo_meta', 'cms_page_revisions'] as $tabelle) {
    $db->getPdo()->exec("CREATE TRIGGER vertrag_sperre BEFORE INSERT ON {$tabelle} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Testfehler'");
    $seiteSpeichern("Datenbankfehler in {$tabelle}", $seitenformular($seite(), $seo + ['title' => 'Halb gespeichert']));
    $seiteSpeichern("Datenbankfehler in {$tabelle} beim Anlegen", $neueSeite('Neue Seite mit Fehler ' . $tabelle, $seo));
    $db->getPdo()->exec('DROP TRIGGER vertrag_sperre');
}

$id = $seite();
$seiteSpeichern('Stand veraltet', $seitenformular($id, ['title' => 'Konflikt', 'edit_base_version' => str_repeat('0', 32) . '.' . str_repeat('0', 32) . '.' . str_repeat('0', 32)]));
$seiteSpeichern('Stand aktuell', $seitenformular($id, ['title' => 'Kein Konflikt', 'edit_base_version' => \CMS\Services\Content\EditLockService::getInstance()->version('page', $id)]));
Vertrag::fall('seite/Kopie Deutsch nach Englisch', static fn (): array => $seiten->copyGermanToEnglish($id, 1));
Vertrag::fall('seite/Übersetzung', static fn (): array => $seiten->saveEnglishTexts($id, ['title' => 'T', 'content' => $text('Übersetzt'), 'excerpt' => ''], 1));

$seitenvorschau = static function (string $name, array $post) use ($seiten): void {
    Vertrag::fall('seitenvorschau/' . $name, static fn (): array => $seiten->previewRow($post, 1));
};
$seitenvorschau('neu', $neueSeite('Vorschau', ['title_en' => 'Preview', 'featured_image_temp_path' => 'pages/temp/x.png', 'page_template' => 'test', 'page_meta' => ['untertitel' => 'U']]));
$seitenvorschau('Deutsch', $seitenformular($id, ['title' => 'Vorschau DE', 'title_en' => 'HIDDEN', 'content_updated_date' => 'kaputt', 'custom_fields' => ['preis' => 'x', 'hinweis' => 'h'], 'show_title_toc' => '1']));
$seitenvorschau('Englisch ohne Vorlage im Formular', $ohne($seitenformular($id, ['editor_locale' => 'en', 'title_en' => 'Preview', 'title' => 'VERSTECKT', 'slug_en' => 'Pre View']), 'page_template'));
$seitenvorschau('unbekannte Vorlage', $seitenformular($id, ['page_template' => 'gibt-es-nicht']));
$seitenvorschau('Feld als Liste', $seitenformular($id, ['title' => ['x']]));
$seitenvorschau('fehlende Seite', $seitenformular(0, ['id' => '99999']));
$seitenvorschau('Papierkorb', $seitenformular($seitenPapierkorb));
