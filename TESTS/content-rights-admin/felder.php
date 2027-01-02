<?php
/** Gesperrte Felder und „Warum?“ in Editoren und Listen, ohne Skript. Gespeichert wird genau das, was der Browser abschickt. */

declare(strict_types=1);

$r->pdo->exec('DELETE FROM cms_role_content_rules');
$r->php('CMS\\Services\\Content\\Access\\RuleFlags::recount(CMS\\Database::instance());');
T::run('T461-48 Ohne Regel keine zusätzliche Abfrage', static function () use ($r): void {
    $antwort = $r->php("require_once '" . dirname(__DIR__) . "/content-rights/helfer.php'; CMS\\Services\\Content\\Access\\RuleFlags::hasAreaRules(); \$schutz = 'x';
        \$zahl = Bereich::abfragen(static function () use (&\$schutz): void { \$schutz = [CMS\\Services\\Content\\Access\\FieldLocks::forEditor('post', 1), CMS\\Services\\Content\\Access\\FieldLocks::forEditor('page', 0)]; }); echo json_encode([\$zahl, \$schutz]);");
    T::same('[0,[null,null]]', trim($antwort), 'kein Schutz, keine Abfrage');
});
$r->pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json) VALUES (1000, 'Angaben', 'angaben', '[\"post\"]'), (1001, 'Technik', 'technik', '[\"post\"]')");
$r->pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1000, 'Hinweis', 'hinweis', 'text'), (1001, 'Modell', 'modell', 'text'), (1001, 'Aktiv', 'aktiv', 'bool')");
$p->anlegen('nachrichten', 'post', ['name' => 'Nachrichtentext', 'category_mode' => 'selected', 'category_ids' => [$kategorie['news']], 'include_children' => '1', 'actions' => ['create', 'edit', 'trash'], 'locale_mode' => 'selected', 'locales' => ['de'], 'field_mode' => 'selected', 'fields' => ['title', 'text', 'category', 'custom:angaben']]);
$p->anlegen('nachrichten', 'page', ['name' => 'Nur SEO', 'actions' => ['edit'], 'field_mode' => 'selected', 'fields' => ['seo']]);
$p->anlegen('nachrichten', 'projekt', ['name' => 'Eigene Projekte', 'scope' => 'own', 'actions' => ['create', 'edit'], 'field_mode' => 'selected', 'fields' => ['title', 'excerpt']]);
// „Ansehen“ gilt überall, „Bearbeiten“ nur im Bereich.
$p->anlegen('nachrichten', 'post', ['name' => 'Alles lesen', 'actions' => ['view']]);
$p->anlegen('nachrichten', 'projekt', ['name' => 'Alle Projekte lesen', 'actions' => ['view']]);
$text = $r->dokument('Erster Satz');
$werte = ['content' => $text, 'excerpt' => "\nAuszug", 'meta_title' => 'Meta', 'title_en' => 'English', 'slug_en' => 'english-', 'content_en' => $text];
$inhalte = [
    'post' => ['weg' => '/admin/posts', 'form' => 'postForm', 'tabelle' => 'posts', 'id' => $r->inhalt('posts', 'Aus der Region', 'sven', $kategorie['regional'], ['slug_en' => 'post-en', 'tags' => 'eins,zwei'] + $werte), 'fremd' => $r->inhalt('posts', 'Aus der Technik', 'sven', $kategorie['technik'], $werte), 'titel' => 'title', 'offen' => ['title', 'content', 'category_id']],
    'page' => ['weg' => '/admin/pages', 'form' => 'pageForm', 'tabelle' => 'pages', 'id' => $r->inhalt('pages', 'Startseite Technik', 'sven', $kategorie['technik'], ['slug_en' => 'page-en'] + array_diff_key($werte, ['excerpt' => 1])), 'fremd' => 0, 'titel' => 'meta_title', 'offen' => ['meta_title', 'meta_description', 'focus_keyphrase']],
    'projekt' => ['weg' => '/admin/content-entries?type=projekt', 'form' => 'entryForm', 'tabelle' => 'content_entries', 'id' => $r->einfuegen('content_entries', ['title' => 'Umbau', 'slug' => 'umbau', 'status' => 'draft', 'author_id' => $r->id['nina'], 'content_type_id' => $typ, 'slug_en' => 'entry-en', 'content' => $text, 'excerpt' => 'Kurz', 'title_en' => 'English']), 'fremd' => $r->einfuegen('content_entries', ['title' => 'Fremdes Projekt', 'slug' => 'fremd', 'status' => 'draft', 'author_id' => $r->id['sven'], 'content_type_id' => $typ]), 'titel' => 'title', 'offen' => ['title', 'excerpt']],
];
foreach ($inhalte as &$inhalt) {
    $inhalt['editor'] = $inhalt['weg'] . (str_contains($inhalt['weg'], '?') ? '&' : '?') . 'action=edit&id=' . $inhalt['id'];
}
unset($inhalt);
$zeile = static fn (array $inhalt): array => (array) $r->pdo->query('SELECT * FROM cms_' . $inhalt['tabelle'] . ' WHERE id = ' . $inhalt['id'])->fetch(PDO::FETCH_ASSOC);
$beweglich = array_flip(['updated_at', 'content_hash', 'revision', 'search_text', 'content_format']);

T::run('Ohne Regel und für Administratoren bleibt der Editor, wie er war', static function () use ($r, $p, $inhalte): void {
    foreach ($inhalte as $typ => $inhalt) {
        foreach (['admin', 'frei'] as $konto) {
            $seite = $r->holen($konto, $inhalt['editor'])['body'];
            T::check(str_contains($seite, 'id="' . $inhalt['form'] . '"'), $typ . ': Editor für ' . $konto);
            T::check(!preg_match('/data-cms-locked|cms-field-lock|admin-field-locks/', $seite), $typ . ': kein Schutz für ' . $konto);
        }
    }
});

T::run('Gesperrte Felder: lesbar, mit Hinweis und Grund; Speichern ändert nur die freien', static function () use ($r, $p, $inhalte, $zeile, $beweglich): void {
    foreach ($inhalte as $typ => $inhalt) {
        $antwort = $r->holen('nina', $inhalt['editor']);
        T::same(200, $antwort['status'], $typ . ': Editor offen');
        $dokument = $p::dokument($antwort['body']);
        $formular = $dokument->getElementById($inhalt['form']);
        foreach ($inhalt['offen'] as $name) {
            $feld = $formular->querySelector('[name="' . $name . '"]');
            T::check($feld !== null && !$feld->hasAttribute('data-cms-locked'), $typ . ': ' . $name . ' ist frei');
        }
        $gesperrt = iterator_to_array($formular->querySelectorAll('[data-cms-locked]'));
        T::check(count($gesperrt) >= 2, $typ . ': Felder gesperrt', (string) count($gesperrt));
        $ohne = [];
        foreach ($gesperrt as $feld) {
            if ($feld->getAttribute('type') !== 'hidden' && $dokument->getElementById((string) (static fn (array $w): string => end($w))(explode(' ', (string) $feld->getAttribute('aria-describedby')))) === null) {
                $ohne[] = $feld->getAttribute('name');
            }
        }
        T::same([], $ohne, $typ . ': jedes gesperrte Feld verweist auf seinen Hinweis');
        T::same(0, $formular->querySelectorAll('.cms-field-lock [style]')->length, $typ . ': kein Style-Attribut');
        $warum = trim((string) preg_replace('/\s+/u', ' ', $formular->querySelector('.cms-field-lock__why')->textContent));
        $p::enthaelt($warum, ['post' => 'Nachrichtentext', 'page' => 'Nur SEO', 'projekt' => 'Eigene Projekte'][$typ], $typ . ': Grund nennt die Regel');
        $ids = array_map(static fn ($e): string => $e->getAttribute('id'), iterator_to_array($dokument->querySelectorAll('[id]')));
        T::same([], array_values(array_unique(array_diff_assoc($ids, array_unique($ids)))), $typ . ': keine doppelte ID');

        // Unverändert speichern, danach das freie Feld ändern.
        $vorher = $zeile($inhalt);
        $r->pdo->exec('DELETE FROM cms_content_edit_locks');
        foreach ([[], [$inhalt['titel'] => 'Neu von Nina']] as $aenderung) {
            $post = $p::eingaben($r->holen('nina', $inhalt['editor'])['body'], $inhalt['form'], $aenderung + ['action' => 'save']);
            $antwort = $r->holen('nina', explode('?', $inhalt['weg'])[0], $post);
            T::check(in_array($antwort['status'], [302, 303], true), $typ . ': gespeichert', $antwort['status'] . ' ' . $p::text($p::dokument($antwort['body'])->querySelector('.alert-danger')?->innerHTML ?? ''));
            $danach = $r->holen('nina', $antwort['location'] !== '' ? $antwort['location'] : $inhalt['editor'])['body'];
            T::check(!str_contains($p::text($danach), 'Nicht geändert'), $typ . ': keine Meldung über Felder, die niemand geändert hat', substr($p::text($p::dokument($danach)->querySelector('.alert')?->innerHTML ?? ''), 0, 500));
            $jetzt = $zeile($inhalt);
            $anders = array_keys(array_filter($jetzt, static fn (mixed $wert, string $spalte): bool => !isset($beweglich[$spalte]) && $wert !== $vorher[$spalte], ARRAY_FILTER_USE_BOTH));
            T::same(array_keys($aenderung), $anders, $typ . ': ' . ($aenderung === [] ? 'unverändert gespeichert ändert nichts' : 'nur das freie Feld geändert'));
        }
        $r->holen('nina', explode('?', $inhalt['weg'])[0], $p::eingaben($r->holen('nina', $inhalt['editor'])['body'], $inhalt['form'], ['action' => 'save', 'slug' => 'untergeschoben']));
        T::same($vorher['slug'], $zeile($inhalt)['slug'], $typ . ': untergeschobener Wert wirkt nicht');
    }
});

T::run('Eigene Felder nach Feldgruppe', static function () use ($r, $p, $inhalte): void {
    $r->pdo->exec('DELETE FROM cms_content_edit_locks');
    $seite = $r->holen('nina', $inhalte['post']['editor'])['body'];
    $feld = static fn (string $name) => $p::dokument($seite)->querySelector('#postForm [data-cf-field="' . $name . '"]');
    T::same([false, true, true], [$feld('hinweis')->hasAttribute('data-cms-field-locked'), $feld('modell')->hasAttribute('data-cms-field-locked'), $feld('aktiv')->hasAttribute('data-cms-field-locked')], 'nur die freie Gruppe ist beschreibbar');
    $r->holen('nina', '/admin/posts', array_replace_recursive($p::eingaben($seite, 'postForm', ['action' => 'save']), ['custom_fields' => ['hinweis' => 'Neu']]));
    $danach = $p::text($p::dokument($r->holen('nina', $inhalte['post']['editor'])['body'])->querySelector('.alert')?->innerHTML ?? '');
    T::check(str_contains($danach, 'Beitrag aktualisiert') && !str_contains($danach, 'Nicht geändert'), 'gespeichert ohne falsche Meldung', $danach);
    $p::enthaelt((string) $r->wert('SELECT custom_fields_json FROM cms_posts WHERE id = ?', [$inhalte['post']['id']]), 'Neu', 'freies Feld gespeichert');
    $pruefung = $p->pruefen(['account' => 'nina', 'type' => 'post', 'content' => $inhalte['post']['id']]);
    T::same(['yes', 'no'], [$pruefung['checkFields:custom:angaben'][0] ?? '', $pruefung['checkFields:custom:technik'][0] ?? ''], 'Prüfseite nennt beide Gruppen');
});

T::run('Kategorien: Auswahl nur im Bereich, neuer Beitrag', static function () use ($r, $p, $inhalte, $kategorie): void {
    $wahl = static fn (string $html): array => array_map(static fn ($option): int => (int) $option->getAttribute('value'), iterator_to_array($p::dokument($html)->querySelectorAll('select[name="category_id"] option')));
    T::same([$kategorie['news'], $kategorie['regional']], $wahl($r->holen('nina', $inhalte['post']['editor'])['body']), 'vorhandener Beitrag');
    $neu = $r->holen('nina', '/admin/posts?action=edit');
    T::same([0, $kategorie['news'], $kategorie['regional']], $wahl($neu['body']), 'neuer Beitrag mit Aufforderung');
    $post = $p::eingaben($neu['body'], 'postForm', ['action' => 'save', 'title' => 'Ninas Meldung', 'content' => $r->dokument('Neu'), 'category_id' => (string) $kategorie['news']]);
    $antwort = $r->holen('nina', '/admin/posts', $post);
    $id = (int) $r->wert("SELECT id FROM cms_posts WHERE title = 'Ninas Meldung'");
    T::check($id > 0, 'angelegt', substr($p::text($r->holen('nina', $antwort['location'] ?: '/admin/posts')['body']), 0, 600));
    T::same($kategorie['news'], (int) $r->wert('SELECT category_id FROM cms_posts WHERE id = ?', [$id]), 'in der gewählten Kategorie');
});

T::run('Ansehen ohne Bearbeiten: „Warum?“ in den Listen', static function () use ($r, $p, $inhalte): void {
    foreach (['post' => '/admin/posts', 'projekt' => '/admin/content-entries?type=projekt'] as $typ => $weg) {
        $liste = $r->holen('nina', $weg)['body'];
        $gruende = array_map(static fn ($e): string => trim((string) preg_replace('/\s+/u', ' ', $e->textContent)), iterator_to_array($p::dokument($liste)->querySelectorAll('td .cms-field-lock__why')));
        T::same(1, count($gruende), $typ . ': nur an der gesperrten Zeile');
        $p::enthaelt($gruende[0] ?? '', $typ === 'post' ? 'Nachrichtentext' : 'Eigene Projekte', $typ . ': Grund nennt die Regel');
        T::check(!str_contains($r->holen('frei', $weg)['body'], 'cms-field-lock__why'), $typ . ': ohne Regel kein „Warum?“');
    }
    T::check(!str_contains($r->holen('nina', '/admin/content-entries?type=projekt')['body'], 'action=edit&amp;id=' . $inhalte['projekt']['fremd'] . '"'), 'fremdes Projekt ohne Link zum Bearbeiten');
});

T::run('Übersetzungen: Sprache und Felder', static function () use ($r, $p, $inhalte): void {
    $r->pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('content_additional_locales', '[\"fr\"]', 1) ON DUPLICATE KEY UPDATE option_value = '[\"fr\"]'");
    $weg = static fn (string $typ): string => '/admin/translations?action=edit&type=' . $typ . '&id=' . $inhalte[$typ]['id'] . '&locale=fr';
    $frei = $r->holen('frei', $weg('page'));
    T::check($frei['status'] === 200 && !str_contains($frei['body'], 'cms-field-lock'), 'ohne Regel ohne Schutz', $frei['status'] . $frei['location']);
    $dokument = $p::dokument($r->holen('nina', $weg('page'))['body']);
    $formular = $dokument->getElementById('translationForm');
    T::same([true, false], [$formular?->querySelector('[name="title"]')?->hasAttribute('data-cms-locked'), $formular?->querySelector('[name="meta[meta_title]"]')?->hasAttribute('data-cms-locked')], 'Seite: Titel gesperrt, SEO frei');
    $seite = $r->holen('nina', $weg('post'));
    T::check($seite['status'] !== 200 || $p::dokument($seite['body'])->querySelectorAll('#translationForm [data-cms-locked]')->length > 0, 'Beitrag: Französisch gehört nicht zum Bereich', (string) $seite['status']);
});
