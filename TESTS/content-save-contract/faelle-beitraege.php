<?php
/** Teil von content-save-contract: Fälle für Beiträge (PostsModule). Erwartet die Helfer aus faelle.php. */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\EditorialCalendarService;

$ms365 = $kategorie('microsoft-365');
$teams = $kategorie('microsoft-teams');
$outlook = $kategorie('outlook');

/** Gespeicherter Beitrag mit allen Angaben; alles außer den Überschreibungen ist in jedem Fall gleich. */
$beitrag = static function (array $anders = []) use ($text, $beschreibung, $ms365): int {
    $n = Vertrag::naechste();

    return Vertrag::zeile('posts', $anders + [
        'title' => "Bestand {$n}", 'title_en' => "Existing {$n}", 'slug' => "bestand-{$n}", 'slug_en' => "existing-{$n}", 'content' => $text('Alter Text'), 'content_en' => $text('Old text'),
        'excerpt' => 'Alter Auszug', 'excerpt_en' => 'Old excerpt', 'featured_image' => '/uploads/alt.png', 'status' => 'published', 'author_id' => Vertrag::$konten['admin'],
        'category_id' => $ms365, 'tags' => '', 'meta_title' => 'Alter Metatitel', 'meta_description' => $beschreibung, 'author_display_name' => 'Alte Autorin', 'author_display_url' => 'https://example.test/alt',
        'post_template' => 'default', 'published_at' => '2024-02-03 04:05:06', 'content_updated_at' => '2024-03-04 05:06:07', 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05',
    ]);
};

/** Vollständiges Formular des Editors, wie es der Browser schickt: beide Sprachen, SEO-Karte, Datumsfelder. */
$formular = static function (int $id, array $anders = []) use ($text, $beschreibung, $ms365, $leereSeo): array {
    $post = $id > 0 ? (array) Vertrag::db()->get_row('SELECT * FROM cms_posts WHERE id = ?', [$id]) : [];
    $datum = static fn (string $spalte): array => empty($post[$spalte]) ? ['', ''] : explode(' ', substr((string) $post[$spalte], 0, 16));
    [$tag, $zeit] = $datum('published_at');
    [$neuTag, $neuZeit] = $datum('content_updated_at');
    [$endeTag, $endeZeit] = $datum('expires_at');

    return $anders + [
        'id' => (string) $id, '_action' => 'save', 'editor_locale' => 'de',
        'title' => (string) ($post['title'] ?? ''), 'title_en' => (string) ($post['title_en'] ?? ''), 'slug' => (string) ($post['slug'] ?? ''), 'slug_en' => (string) ($post['slug_en'] ?? ''),
        'content' => (string) ($post['content'] ?? ''), 'content_en' => (string) ($post['content_en'] ?? ''), 'content_original' => (string) ($post['content'] ?? ''), 'content_en_original' => (string) ($post['content_en'] ?? ''),
        'excerpt' => (string) ($post['excerpt'] ?? ''), 'excerpt_en' => (string) ($post['excerpt_en'] ?? ''), 'status' => (string) ($post['status'] ?? 'draft'),
        'category_id' => (string) ($post['category_id'] ?? 0), 'tags' => (string) ($post['tags'] ?? ''), 'featured_image' => (string) ($post['featured_image'] ?? ''), 'featured_image_temp_path' => '',
        'publish_date' => $tag, 'publish_time' => $zeit, 'planned_date' => '', 'planned_time' => '', 'content_updated_date' => $neuTag, 'content_updated_time' => $neuZeit,
        'expires_date' => $endeTag, 'expires_time' => $endeZeit, 'review_due_date' => $datum('review_due_at')[0],
        'meta_title' => (string) ($post['meta_title'] ?? ''), 'meta_description' => (string) ($post['meta_description'] ?? ''),
        'author_display_name' => (string) ($post['author_display_name'] ?? ''), 'author_display_url' => (string) ($post['author_display_url'] ?? ''),
        'post_template' => (string) ($post['post_template'] ?? 'default'), 'sponsored_present' => '1', 'sponsored_label' => 'anzeige', 'sponsor_name' => '', 'sponsor_url' => '', 'sponsored_disclosure' => '',
        'custom_fields_present' => '1', 'custom_fields' => ['preis' => '', 'hinweis' => ''],
    ] + $leereSeo;
};
$ohne = static fn (array $post, string ...$felder): array => array_diff_key($post, array_flip($felder));
$speichern = static function (string $name, array $post, string $konto = 'admin') use ($beitraege): void {
    $nutzer = Vertrag::als($konto);
    Vertrag::fall('beitrag/' . $name, static fn (): array => $beitraege->save($post, $nutzer));
    Vertrag::als('admin');
};
$neu = static fn (string $titel, array $anders = []): array => $formular(0, $anders + ['title' => $titel, 'content' => $text('Neuer Text')]);
$fertig = ['featured_image' => '/uploads/neu.png', 'meta_description' => $beschreibung, 'category_id' => (string) $ms365];
$bild = static function (string $pfad): string {
    $datei = ABSPATH . 'uploads/' . $pfad;
    if (!is_dir(dirname($datei))) {
        mkdir(dirname($datei), 0755, true);
    }
    file_put_contents($datei, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

    return $pfad;
};
$bildtext = static fn (string $adresse): string => (string) json_encode(['time' => 1700000000000, 'blocks' => [['id' => 'block-i1', 'type' => 'image', 'data' => ['file' => ['url' => $adresse], 'caption' => 'Bild']]], 'version' => '2.31.0'], JSON_UNESCAPED_SLASHES);

// ── Neue Beiträge ────────────────────────────────────────────────────────────────────────────────────────────────

$speichern('neu nur mit Titel', ['title' => 'Nur ein Titel']);
$speichern('neu vollständig', $neu('Äpfel & Öl: <b>Größe</b>' . "\n" . 'zweite Zeile', $fertig + $seo + [
    'title_en' => 'Apples', 'slug_en' => 'Apples & Oil', 'content_en' => $text('English text'), 'excerpt' => "Auszug <i>kursiv</i>\nZeile", 'excerpt_en' => 'Excerpt', 'status' => 'published',
    'publish_date' => '2024-05-06', 'publish_time' => '07:08', 'content_updated_date' => '2024-06-07', 'content_updated_time' => '', 'planned_date' => '2099-01-02', 'planned_time' => '03:04',
    'expires_date' => '2099-02-03', 'expires_time' => '04:05', 'review_due_date' => '2099-03-04', 'tags' => "Neu eins, Neu zwei,\nNeu eins", 'meta_title' => 'Metatitel',
    'additional_category_ids' => [(string) $teams, (string) $outlook, '99999'], 'author_display_name' => 'Gast <i>Autor</i>', 'author_display_url' => 'https://example.test/gast',
    'post_template' => 'test', 'post_meta' => ['untertitel' => 'Unter', 'punkte' => "a\nb\na", 'quelle' => 'https://example.test/q', 'tag' => '2024-01-01', 'art' => 'zwei', 'fremd' => 'x', '_cms' => 'x'],
    'sponsored_enabled' => '1', 'sponsored_label' => 'werbung', 'sponsor_name' => 'Firma', 'sponsor_url' => 'https://example.test/firma', 'sponsored_disclosure' => 'Hinweis',
    'custom_fields' => ['preis' => '12.5', 'hinweis' => 'Text'],
]));
$speichern('neu nur Englisch', $formular(0, ['editor_locale' => 'en', 'title_en' => 'English only', 'content_en' => $text('English only'), 'excerpt_en' => 'Short']));
$speichern('neu Englisch mit deutschem Rest', $formular(0, ['editor_locale' => 'en', 'title' => 'Deutsch dazu', 'title_en' => 'English too', 'slug_en' => 'english-too']));
$speichern('neu Schlagwörter als Liste', $neu('Liste', ['tags' => ['neu EINS', 'Dritter & Vierter']]));
$speichern('neu ohne Hauptkategorie', $neu('Nur weitere Kategorie', ['category_id' => '0', 'additional_category_ids' => [(string) $outlook]]));
$speichern('neu mit weiterer Kategorie als Text', $neu('Kategorie als Text', ['additional_category_ids' => (string) $teams]));
$speichern('neu veröffentlichen ohne Angaben', $neu('Unfertig', ['publish_intent' => 'publish']));
$speichern('neu veröffentlichen', $neu('Fertig', $fertig + ['publish_intent' => 'publish']));
$speichern('neu veröffentlichen mit künftigem Datum', $neu('Sofort trotz Datum', $fertig + ['publish_intent' => 'publish', 'publish_date' => '2099-01-01', 'publish_time' => '10:00']));
$speichern('neu planen', $neu('Geplant', $fertig + ['publish_intent' => 'schedule', 'publish_date' => '2099-01-01', 'publish_time' => '10:00']));
$speichern('neu planen in der Vergangenheit', $neu('Zu spät geplant', $fertig + ['publish_intent' => 'schedule', 'publish_date' => '2020-01-01']));
$speichern('neu einreichen', $neu('Eingereicht', ['publish_intent' => 'submit', 'workflow_comment' => 'Bitte <b>prüfen</b>']));
$speichern('neu privat ohne Freigaberecht', $neu('Privat vom Autor', ['status' => 'private']), 'autor');
$speichern('neu veröffentlichen ohne Freigaberecht', $neu('Vom Autor', $fertig + ['publish_intent' => 'publish']), 'autor');
$speichern('neu unbekannter Status', $neu('Status fremd', ['status' => 'trash']));

$temp = $bild('articles/temp/titelbild.png');
$tempText = $bild('articles/temp/im-text.png');
$speichern('neu mit temporären Bildern', $neu('Mit Bildern', ['featured_image' => '/uploads/' . $temp, 'featured_image_temp_path' => $temp, 'content' => $bildtext('/uploads/' . $tempText)]));
$temp = $bild('articles/temp/abgelehnt.png');
$speichern('neu abgelehnt lässt Bilder liegen', $neu('Abgelehnt', ['featured_image_temp_path' => $temp, 'publish_date' => 'kaputt']));

// ── Ablehnungen, in der Reihenfolge der Prüfung ──────────────────────────────────────────────────────────────────

$vorhanden = $beitrag(['slug' => 'schon-da', 'slug_en' => 'already-there']);
$lang = 'https://example.test/' . str_repeat('a', 500);
foreach ([
    'Feld als Liste' => ['excerpt' => ['x']], 'verschachtelte Vorlagenangabe' => ['post_meta' => ['untertitel' => ['x']]], 'ohne Titel' => ['title' => '  <b></b> '], 'Slug nur Sonderzeichen' => ['title' => '???', 'slug' => '!!!'],
    'Kategorie fehlt' => ['category_id' => '99999'], 'Slug vergeben' => ['slug' => 'schon-da'], 'Slug als englischer vergeben' => ['slug' => 'already-there'], 'englischer Slug vergeben' => ['slug_en' => 'already-there'],
    'Uhrzeit ohne Datum' => ['publish_time' => '10:00'], 'Aktualisierung ungültig' => ['content_updated_date' => '2024-02-31'], 'als neu ohne Datum' => ['treat_update_as_new' => '1'],
    'geplantes Datum ungültig' => ['planned_date' => 'morgen'], 'Ablauf ungültig' => ['expires_date' => '2024-13-01'], 'Ablaufzeit ohne Datum' => ['expires_time' => '10:00'], 'Wiedervorlage ungültig' => ['review_due_date' => 'x'],
    'Canonical zu lang' => ['canonical_url' => $lang], 'Sponsor-Adresse ungültig' => ['sponsored_enabled' => '1', 'sponsor_url' => 'javascript:alert(1)'],
    'Ablauf vorbei' => $fertig + ['status' => 'published', 'expires_date' => '2020-01-01'], 'eigenes Feld ungültig' => ['custom_fields' => ['preis' => 'viel']],
    'Pflichtfeld leer' => $fertig + ['status' => 'published', 'post_template' => 'pflicht', 'custom_fields' => ['pflicht' => '']],
    'mehrere Fehler zugleich' => ['title' => '', 'slug' => 'schon-da', 'publish_date' => 'kaputt', 'canonical_url' => $lang],
] as $name => $anders) {
    $speichern('abgelehnt: ' . $name, $neu('Fehlerfall ' . $name, $anders));
}
$speichern('fehlender Beitrag', $formular(0, ['id' => '99999', 'title' => 'Weg']));
$speichern('fremder Beitrag', $formular($vorhanden, ['title' => 'Fremd']), 'autor');
$papierkorb = $beitrag(['status' => 'trash', 'trashed_at' => '2024-04-04 04:04:04']);
$speichern('Beitrag im Papierkorb', $formular($papierkorb, ['title' => 'Aus dem Papierkorb']));

// ── Vorhandene Beiträge ──────────────────────────────────────────────────────────────────────────────────────────

$id = $beitrag();
$speichern('unverändert', $formular($id));
$speichern('unverändert noch einmal', $formular($id));
$speichern('Deutsch geändert, Englisch bleibt', $formular($id, ['title' => 'Neu DE', 'content' => $text('Neuer Text'), 'excerpt' => 'Neu', 'title_en' => 'HIDDEN', 'slug_en' => 'hidden', 'content_en' => $text('HIDDEN'), 'excerpt_en' => 'HIDDEN']));
$speichern('Englisch geändert, Deutsch bleibt', $formular($id, ['editor_locale' => 'en', 'title_en' => 'New EN', 'slug_en' => 'new-en', 'content_en' => $text('New text'), 'excerpt_en' => 'New', 'title' => 'VERSTECKT', 'slug' => 'versteckt', 'content' => $text('VERSTECKT'), 'excerpt' => 'VERSTECKT']));
$speichern('englischer Slug geleert', $formular($id, ['editor_locale' => 'en', 'slug_en' => '']));
$speichern('unbekannte Editorsprache', $formular($id, ['editor_locale' => 'fr', 'title' => 'Sprache fr']));
$speichern('Slug geleert folgt dem Titel', $formular($id, ['title' => 'Slug aus dem Titel', 'slug' => '']));
$speichern('Inhalt im Notfall-Editor gleich', $formular($id, ['content' => 'Neuer Text']));
$speichern('Inhalt im Notfall-Editor geändert', $formular($id, ['content' => 'Ganz anderer Text']));
$speichern('Inhalt mit altem Notfall-Format', $formular($id, ['content_original' => $text('gleich'), 'content' => (string) json_encode(['version' => 'cms-editor-fallback', 'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'gleich']]]])]));

$id = $beitrag();
$speichern('SEO-Karte ausgefüllt', $formular($id, $seo + ['meta_title' => 'Neuer Metatitel']));
$speichern('SEO-Karte fehlt', $ohne($formular($id, ['og_title' => 'geht verloren', 'meta_title' => 'geht verloren', 'canonical_url' => $lang]), 'seo_form_complete'));
$speichern('Meta-Beschreibung fehlt', $ohne($formular($id, $seo), 'meta_description'));
$speichern('SEO-Karte geleert', $formular($id));

$id = $beitrag();
$speichern('Kategorien und Schlagwörter', $formular($id, ['category_id' => (string) $teams, 'additional_category_ids' => [(string) $outlook, (string) $ms365], 'tags' => 'NEU ZWEI, Fünfter']));
$speichern('Kategorien und Schlagwörter entfernt', $formular($id, ['category_id' => '0', 'tags' => '']));

$id = $beitrag();
$speichern('Vorlage mit Angaben', $formular($id, ['post_template' => 'test', 'post_meta' => ['untertitel' => 'Unter', 'punkte' => "a\nb", 'art' => 'drei', 'quelle' => 'ftp://x', 'tag' => 'x']]));
$speichern('Vorlage bleibt ohne Angaben', $formular($id));
$speichern('unbekannte Vorlage', $formular($id, ['post_template' => 'gibt-es-nicht']));
$speichern('Autorangabe ungültig', $formular($id, ['author_display_name' => str_repeat('ä', 200), 'author_display_url' => 'ftp://example.test']));

$id = $beitrag();
$speichern('eigene Felder', $formular($id, ['custom_fields' => ['preis' => '3', 'hinweis' => 'H']]));
$speichern('eigene Felder nicht im Formular', $ohne($formular($id), 'custom_fields', 'custom_fields_present'));

$id = $beitrag();
$speichern('Kennzeichnung gesetzt', $formular($id, ['sponsored_enabled' => '1', 'sponsor_name' => 'Firma']));
$speichern('Kennzeichnung ohne Recht entfernt', $formular($id), 'redakteur');
$speichern('Kennzeichnung nicht im Formular', $ohne($formular($id), 'sponsored_present'));
$speichern('Kennzeichnung entfernt', $formular($id));

$id = $beitrag();
$speichern('Ablauf, Prüftermin und Kalender', $formular($id, ['expires_date' => '2099-01-01', 'review_due_date' => '2099-02-02', 'planned_date' => '2099-03-03']));
$speichern('als geprüft markiert', $formular($id, ['review_done' => '1']));
$speichern('Datumsfelder nicht im Formular', $ohne($formular($id), 'expires_date', 'expires_time', 'review_due_date', 'planned_date', 'planned_time'));
$speichern('Aktualisierung zählt als neu', $formular($id, ['content_updated_date' => '2024-08-09', 'content_updated_time' => '10:11', 'treat_update_as_new' => '1']));
$speichern('Veröffentlichungsdatum geleert', $formular($id, ['publish_date' => '', 'publish_time' => '']));

$id = $beitrag();
$speichern('Slug geändert, öffentlich', $formular($id, ['slug' => 'umgezogen', 'publish_date' => '2024-02-04']));
$speichern('englischer Slug geändert, öffentlich', $formular($id, ['editor_locale' => 'en', 'slug_en' => 'moved']));
$speichern('Slug geändert, Entwurf', $formular($beitrag(['status' => 'draft']), ['slug' => 'entwurf-umgezogen']));

// ── Status und Freigabe ──────────────────────────────────────────────────────────────────────────────────────────

foreach (['draft' => ['published', 'private', 'pending'], 'pending' => ['draft', 'published', 'private'], 'private' => ['published', 'draft'], 'published' => ['draft', 'private']] as $von => $ziele) {
    foreach ($ziele as $nach) {
        foreach (['admin', 'redakteur'] as $konto) {
            $speichern("Status {$von} nach {$nach} ({$konto})", $formular($beitrag(['status' => $von]), ['status' => $nach]), $konto);
        }
    }
}
$speichern('veröffentlicht, geändert ohne Freigaberecht', $formular($beitrag(), ['title' => 'Vom Redakteur']), 'redakteur');
$geplant = ['published_at' => '2099-05-06 07:08:09'];
$speichern('geplant, umgeplant', $formular($beitrag($geplant), ['publish_date' => '2099-06-07']));
$speichern('geplant, umgeplant ohne Freigaberecht', $formular($beitrag($geplant), ['publish_date' => '2024-06-07', 'publish_intent' => 'publish', 'treat_update_as_new' => '1']), 'redakteur');
$speichern('geplant, Bild entfernt', $formular($beitrag($geplant), ['featured_image' => '']));
$speichern('eingereicht vom Autor', $formular($beitrag(['status' => 'draft', 'author_id' => Vertrag::$konten['autor']]), ['publish_intent' => 'submit']), 'autor');

// ── Hooks und Fehler ─────────────────────────────────────────────────────────────────────────────────────────────

$eingriff = null;
Hooks::addFilter('cms_prepare_post_save_payload', static function (mixed $payload) use (&$eingriff): mixed {
    return is_array($eingriff) ? array_merge($payload, $eingriff) : ($eingriff === false ? 'kein Feld' : $payload);
}, 60);
$fehler = false;
Hooks::addAction('cms_after_post_save', static function () use (&$fehler): void {
    if ($fehler) {
        throw new RuntimeException('Testfehler');
    }
}, 3);
foreach (['Werte ersetzt' => ['title' => 'Vom Filter', 'slug' => 'vom-filter', 'category_id' => $outlook, 'post_meta_json' => null], 'Beschreibung geleert' => ['meta_description' => '', 'status' => 'published'],
    'fremder Status' => ['status' => 'trash'], 'kein Feld zurück' => false] as $name => $eingriff) {
    $speichern('Filter: ' . $name, $formular($beitrag(['status' => 'draft']), ['title' => 'Vor dem Filter']));
    $speichern('Filter ohne Freigaberecht: ' . $name, $formular($beitrag(['status' => 'draft']), ['title' => 'Vor dem Filter']), 'redakteur');
}
$eingriff = ['published_at' => null, 'category_id' => null];
$speichern('Filter beim Anlegen', $neu('Neu mit Filter', $fertig + ['status' => 'published', 'publish_date' => '2024-01-01']));
$eingriff = null;
$fehler = true;
$speichern('Folgeaktion scheitert', $formular($beitrag(), ['title' => 'Trotz Fehler', 'expires_date' => '2099-01-01']));
$speichern('Folgeaktion scheitert beim Anlegen', $neu('Neu trotz Fehler'));
$fehler = false;
foreach (['cms_seo_meta', 'cms_post_tag_rel', 'cms_post_revisions'] as $tabelle) {
    $db->getPdo()->exec("CREATE TRIGGER vertrag_sperre BEFORE INSERT ON {$tabelle} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Testfehler'");
    $speichern("Datenbankfehler in {$tabelle}", $formular($beitrag(), $seo + ['title' => 'Halb gespeichert', 'tags' => 'Rest ' . $tabelle]));
    $speichern("Datenbankfehler in {$tabelle} beim Anlegen", $neu('Neu mit Fehler ' . $tabelle, $seo + ['tags' => 'Neurest ' . $tabelle]));
    $db->getPdo()->exec('DROP TRIGGER vertrag_sperre');
}

// ── Gleichzeitiges Bearbeiten ────────────────────────────────────────────────────────────────────────────────────

$id = $beitrag();
$speichern('Stand veraltet', $formular($id, ['title' => 'Konflikt', 'edit_base_version' => str_repeat('0', 32) . '.' . str_repeat('0', 32) . '.' . str_repeat('0', 32)]));
$stand = \CMS\Services\Content\EditLockService::getInstance()->version('post', $id);
$speichern('Stand aktuell', $formular($id, ['title' => 'Kein Konflikt', 'edit_base_version' => $stand]));
$speichern('Stand veraltet, bestätigt', $formular($id, ['title' => 'Trotzdem', 'edit_base_version' => $stand, 'edit_conflict_confirm' => \CMS\Services\Content\EditLockService::getInstance()->version('post', $id)]));

// ── Automatisches Speichern ──────────────────────────────────────────────────────────────────────────────────────

$automatisch = static function (string $name, array $post, string $konto = 'admin') use ($beitraege): void {
    $nutzer = Vertrag::als($konto);
    Vertrag::fall('automatisch/' . $name, static fn (): array => $beitraege->autosave($post, $nutzer));
    Vertrag::als('admin');
};
$automatisch('neuer Beitrag', $neu('Noch nicht gespeichert'));
$automatisch('Feld als Liste', $formular($vorhanden, ['title' => ['x']]));
$automatisch('fremder Beitrag', $formular($vorhanden), 'autor');
$automatisch('Papierkorb', $formular($papierkorb));
$automatisch('fehlender Beitrag', $formular(0, ['id' => '99999']));
$id = $beitrag(['status' => 'draft']);
$temp = $bild('articles/temp/automatisch.png');
$automatisch('Entwurf', $formular($id, ['title' => 'Halb', 'slug' => 'halb', 'featured_image_temp_path' => $temp, 'featured_image' => '/uploads/' . $temp, 'publish_intent' => 'publish', 'tags' => 'Halb getippt',
    'expires_date' => '2020-01-01', 'custom_fields' => ['preis' => 'viel', 'hinweis' => 'bleibt'], 'content_original' => '']));
$automatisch('Entwurf nur neuer Zeitstempel', $formular($id, ['content' => $text('Alter Text', 'block-01', 1700000099999)]));
$automatisch('Entwurf ohne Titel', $formular($id, ['title' => '', 'title_en' => '']));
$automatisch('eingereicht', $formular($beitrag(['status' => 'pending']), ['title' => 'In Prüfung', 'status' => 'published']));
$id = $beitrag();
$automatisch('öffentlich', $formular($id, $seo + ['title' => 'Zwischenstand', 'slug' => 'zwischenstand', 'tags' => 'eins, zwei', 'category_id' => '0', 'additional_category_ids' => [(string) $teams], 'custom_fields' => ['preis' => 'x', 'hinweis' => 'neu']]));
$automatisch('öffentlich Englisch ohne SEO-Karte', $ohne($formular($id, ['editor_locale' => 'en', 'title_en' => 'Draft', 'slug_en' => '', 'meta_title' => 'nein']), 'seo_form_complete'));

// ── Versionen, Mitgliederbereich, Sprachkopie, Vorschau, Kalender ────────────────────────────────────────────────

$id = $beitrag(['tags' => 'Neu eins']);
$beitraege->save($formular($id, ['title' => 'Zweite Fassung', 'category_id' => (string) $teams, 'tags' => 'Neu zwei', 'content' => $text('Zweite Fassung'), 'additional_category_ids' => [(string) $outlook]] + $seo), 1);
$versionen = array_map(intval(...), array_column($db->get_results('SELECT id FROM cms_post_revisions WHERE post_id = ? ORDER BY id', [$id]), 'id'));
Vertrag::fall('version/erste Fassung', static fn (): array => $beitraege->restorePostRevision($id, $versionen[0], 1));
Vertrag::fall('version/unverändert', static fn (): array => $beitraege->restorePostRevision($id, $versionen[0], 1));
$db->execute('UPDATE cms_post_revisions SET category_id = 99999 WHERE id = ?', [$versionen[1]]);
Vertrag::fall('version/Kategorie gelöscht', static fn (): array => $beitraege->restorePostRevision($id, $versionen[1], 1));
Vertrag::fall('version/fehlt', static fn (): array => $beitraege->restorePostRevision($id, 99999, 1));
$db->execute('UPDATE cms_posts SET published_at = ? WHERE id = ?', ['2099-01-01 00:00:00', $id]);
$db->execute("UPDATE cms_post_revisions SET featured_image = '', title = 'Ohne Bild' WHERE id = ?", [$versionen[0]]);
Vertrag::fall('version/geplant ohne Bild', static fn (): array => $beitraege->restorePostRevision($id, $versionen[0], 1));

$id = $beitrag(['status' => 'draft']);
$beitraege->save($formular($id, $seo + ['post_template' => 'test', 'post_meta' => ['untertitel' => 'Unter', 'punkte' => "a\nb"], 'additional_category_ids' => [(string) $teams], 'sponsored_enabled' => '1', 'sponsor_name' => 'Firma']), 1);
$mitglied = ['id' => (string) $id, 'title' => 'Vom Mitglied', 'slug' => 'vom-mitglied', 'excerpt' => 'Kurz', 'content' => $text('Mitglied'), 'category_id' => (string) $outlook, 'featured_image' => '', 'tags' => 'Neu eins', 'status' => 'draft'];
Vertrag::fall('mitglied/Entwurf', static fn (): array => $beitraege->saveMemberDraft($mitglied + ['meta_title' => 'Vom Mitglied', 'meta_description' => 'Kurz', 'sponsored_present' => '1'], 1));
Vertrag::fall('mitglied/neu', static fn (): array => $beitraege->saveMemberDraft(['id' => '0', 'title' => 'Mitglied neu', 'slug' => '', 'sponsored_present' => '1', 'sponsored_enabled' => '1'], 1));
Vertrag::fall('mitglied/fehlt', static fn (): array => $beitraege->saveMemberDraft(['id' => '99999', 'title' => 'x'], 1));

$id = $beitrag();
Vertrag::fall('kopie/Deutsch nach Englisch', static fn (): array => $beitraege->copyGermanToEnglish($id, 1));
Vertrag::fall('kopie/Übersetzung', static fn (): array => $beitraege->saveEnglishTexts($id, ['title' => 'T <b>x</b>', 'content' => $text('Übersetzt'), 'excerpt' => 'E'], 1));

$vorschau = static function (string $name, array $post, string $konto = 'admin') use ($beitraege): void {
    $nutzer = Vertrag::als($konto);
    Vertrag::fall('vorschau/' . $name, static fn (): array => $beitraege->previewRow($post, $nutzer));
    Vertrag::als('admin');
};
$id = $beitrag(['post_meta_json' => '{"untertitel":"Alt","_cms":{"sponsored":{"v":1,"enabled":true,"label":"werbung","sponsor_name":"Alt","sponsor_url":"","disclosure":"","set_by":1,"set_at":""}}}', 'custom_fields_json' => null]);
$vorschau('neu', $neu("Vorschau\nneu", ['title_en' => 'New', 'content_en' => $text('EN'), 'featured_image_temp_path' => 'articles/temp/x.png', 'tags' => 'Neu eins, Ganz neu', 'publish_date' => '2099-01-01']));
$vorschau('neu ohne Titel', $formular(0));
$vorschau('Deutsch', $formular($id, ['title' => 'Vorschau DE', 'title_en' => 'HIDDEN', 'publish_date' => 'kaputt', 'content_updated_date' => 'kaputt', 'post_template' => 'test', 'post_meta' => ['untertitel' => 'Neu'], 'custom_fields' => ['preis' => 'x', 'hinweis' => 'h']]));
$vorschau('Englisch ohne Kennzeichnung im Formular', $ohne($formular($id, ['editor_locale' => 'en', 'title_en' => 'Preview', 'title' => 'VERSTECKT', 'slug_en' => 'Pre View']), 'sponsored_present'));
$vorschau('Feld als Liste', $formular($id, ['title' => ['x']]));
$vorschau('fremder Beitrag', $formular($id), 'autor');
$vorschau('fehlender Beitrag', $formular(0, ['id' => '99999']));
$vorschau('Papierkorb', $formular($papierkorb));

$verschieben = static function (string $name, int $id, string $tag, bool $sofort, string $konto = 'admin'): void {
    Vertrag::als($konto);
    Vertrag::fall('kalender/' . $name, static function () use ($id, $tag, $sofort): array {
        $antwort = EditorialCalendarService::getInstance()->move('post', $id, $tag, $sofort);
        if ($sofort) {
            unset($antwort['body']['event']['date'], $antwort['body']['event']['time'], $antwort['body']['event']['time_label']); // Tag und Uhrzeit des Laufs
        }

        return $antwort;
    });
    Vertrag::als('admin');
};
$id = $beitrag($geplant);
$verschieben('ohne Freigaberecht', $id, '2099-07-08', false, 'redakteur');
$verschieben('umplanen', $id, '2099-07-08', false);
$verschieben('sofort ohne Freigaberecht', $id, '2024-07-08', true, 'redakteur');
$verschieben('sofort nachfragen', $id, '2024-07-08', false);
$verschieben('sofort', $id, '2024-07-08', true);
