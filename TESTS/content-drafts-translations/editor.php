<?php
/** Teil von content-drafts-translations: die Seite „Übersetzungen“ über echte Anfragen, zwei Konten, ohne JavaScript. */

declare(strict_types=1);

$site->request('/');
$anna = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$site->createUser('bernd', 'Pruef-Kennwort-2!', 'admin');
$bernd = (string) $site->login('bernd', 'Pruef-Kennwort-2!');
$json = static fn (string ...$absaetze): string => (string) json_encode(['time' => 1, 'blocks' => array_map(static fn (string $text): array => ['id' => 'b' . substr(md5($text), 0, 9), 'type' => 'paragraph', 'data' => ['text' => $text]], $absaetze), 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$einfuegen = static function (string $tabelle, array $werte) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

    return (int) $pdo->lastInsertId();
};
/** Veröffentlichter Inhalt mit Sprachfassung. @return int Nummer des Inhalts */
$neu = static function (string $art = 'post/fr', array $anders = []) use ($einfuegen, $json): int {
    static $nummer = 0;
    $n = ++$nummer;
    [$typ, $sprache] = explode('/', $art);
    $id = match ($typ) {
        'post' => $einfuegen('posts', ['title' => "Netz {$n}", 'title_en' => "Net {$n}", 'slug' => "netz-{$n}", 'slug_en' => "net-{$n}", 'content' => $json("Deutscher Text {$n}"), 'content_en' => $json("English text {$n}"), 'status' => 'published', 'author_id' => 1, 'published_at' => '2024-02-03 04:05:06']),
        'kb_entry' => $einfuegen('kb_entries', ['title' => "Wort {$n}", 'keyword' => "Wort {$n}", 'slug' => "wort-{$n}", 'excerpt' => 'Kurz', 'is_active' => 1, 'content' => $json("Allgemein {$n}")]),
        'download' => $einfuegen('downloads_items', ['title' => "Werkzeug {$n}", 'slug' => "werkzeug-{$n}", 'summary' => 'Kurz', 'description' => $json("Lang {$n}"), 'status' => 'published', 'created_by' => 1]),
    };
    $einfuegen('content_translations', $anders + ['site_id' => 1, 'entity_type' => $typ, 'entity_id' => $id, 'locale' => $sprache, 'slug' => "reseau-{$n}", 'title' => "Reseau {$n}", 'content_json' => $json("Ancien texte {$n}"), 'excerpt' => 'Ancien extrait', 'status' => 'published', 'meta_json' => '{"meta_title":"Ancien titre"}', 'method' => 'edit', 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05']);

    return $id;
};
$zeile = static fn (int $id, string $art = 'post/fr'): array => $pdo->query(vsprintf("SELECT * FROM cms_content_translations WHERE entity_type = '%s' AND locale = '%s' AND entity_id = ", explode('/', $art)) . $id)->fetch(PDO::FETCH_ASSOC) ?: [];
$fassung = static function (int $id, string $art = 'post/fr') use ($pdo): ?array {
    $wert = $pdo->query(vsprintf("SELECT fields_json FROM cms_content_drafts WHERE entity_type = '%s' AND locale = '%s' AND entity_id = ", explode('/', $art)) . $id)->fetchColumn();

    return $wert !== false ? json_decode((string) $wert, true) : null;
};
$oeffne = static fn (int $id, string $jar, string $art = 'post/fr'): Fenster => new Fenster($id, $jar, 'fr', $art);

T::run('Schaltflächen je Zustand', static function () use ($neu, $anna, $oeffne): void {
    $offen = $oeffne($neu(), $anna);
    T::same(['Aktualisieren', 'Als Arbeitsfassung speichern'], $offen->kopf(), 'veröffentlicht ohne Fassung');
    T::check(str_contains($offen->html, 'id="contentDraftPanel" aria-labelledby="contentDraftTitle" hidden') && str_contains($offen->html, 'Ansehen'), 'Hinweis verborgen, „Ansehen“ da');
    $entwurf = $oeffne($neu('post/fr', ['status' => 'draft']), $anna);
    T::same(['Speichern'], $entwurf->kopf(), 'Entwurf wie bisher');
    T::check(!str_contains($entwurf->html, 'draft_version') && !str_contains($entwurf->html, 'contentDraftPanel') && !str_contains($entwurf->html, 'name="content_untouched"'), 'Entwurf: nichts von Arbeitsfassungen');
    $neue = Fenster::$site->request('/admin/translations?action=edit&type=post&id=' . $neu() . '&locale=it', $anna)['body'];
    T::check(str_contains($neue, 'translationForm') && !str_contains($neue, 'contentDraftPanel'), 'neue Sprachfassung wie bisher');
});

T::run('Speichern, vergleichen, veröffentlichen', static function () use ($neu, $anna, $oeffne, $zeile, $fassung, $site, $json): void {
    $id = $neu();
    $vorher = $zeile($id);
    $f = $oeffne($id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Nouveau titre', 'slug' => 'reseau-nouveau', 'excerpt' => 'Nouvel extrait', 'content' => $json('Nouveau texte'), 'meta[meta_title]' => 'Nouveau meta']);
    T::same($vorher, $zeile($id), 'veröffentlichte Fassung bleibt');
    T::same(['Nouveau titre', 'reseau-nouveau', 'Nouvel extrait', 'Nouveau meta'], array_map($f->wert(...), ['title', 'slug', 'excerpt', 'meta[meta_title]']), 'Editor zeigt die Arbeitsfassung');
    T::same(['Änderungen veröffentlichen', 'Arbeitsfassung speichern'], $f->kopf(), 'Schaltflächen');
    foreach (['Nouveau', 'Slug', 'reseau-nouveau', 'Nouvel extrait', 'Meta-Titel', 'texte'] as $text) {
        T::check(str_contains($f->text(), $text), 'Vergleich nennt ' . $text);
    }
    T::check(!str_contains($f->html, 'content_drafts.') && !str_contains($f->html, 'ti-external-link me-1" aria-hidden="true"></i>Ansehen'), 'keine Textschlüssel, „Ansehen“ ersetzt durch den Weg zur veröffentlichten Fassung');
    $alt = $vorher['slug'];
    T::check(str_contains($site->request('/fr/blog/' . $alt)['body'], 'Ancien texte') && !str_contains($site->request('/fr/blog/' . $alt)['body'], 'Nouveau'), 'Besucher sehen die veröffentlichte Fassung', (string) $site->request('/fr/blog/' . $alt)['status']);
    $dokument = \Dom\HTMLDocument::createFromString($f->html, LIBXML_NOERROR);
    $erster = null;
    foreach ($dokument->getElementById('translationForm')->querySelectorAll('button') as $knopf) {
        $erster ??= strtolower((string) $knopf->getAttribute('type')) === 'submit' ? $knopf->getAttribute('name') . '=' . $knopf->getAttribute('value') : null;
    }
    T::same('save_target=draft', $erster, 'Eingabetaste veröffentlicht nichts');
    $kennzeichen = static fn (): int => substr_count($site->request('/admin/translations?type=post', $anna)['body'], 'In Arbeitsfassung');
    $anzahl = $kennzeichen();
    T::check($anzahl > 0, 'Kennzeichen in der Übersicht');

    $f->druecke('Änderungen veröffentlichen');
    $z = $zeile($id);
    T::same(['Nouveau titre', 'reseau-nouveau', '{"meta_title":"Nouveau meta"}', null], [$z['title'], $z['slug'], $z['meta_json'], $fassung($id)], 'veröffentlicht, Fassung weg');
    T::check(str_contains($site->request('/fr/blog/reseau-nouveau')['body'], 'Nouveau texte'), 'Besucher sehen sie');
    $weiter = $site->request('/fr/blog/' . $alt);
    T::check(in_array($weiter['status'], [301, 302], true) && str_contains($weiter['location'], 'reseau-nouveau'), 'alte Adresse leitet weiter', $weiter['status'] . ' ' . $weiter['location']);
    T::same(['Aktualisieren', 'Als Arbeitsfassung speichern'], $f->kopf(), 'danach ohne Fassung');
    T::same($anzahl - 1, $kennzeichen(), 'Kennzeichen weg');
});

T::run('Direktes Speichern ohne Arbeitsfassung', static function () use ($neu, $anna, $oeffne, $zeile, $fassung): void {
    $id = $neu();
    $f = $oeffne($id, $anna)->druecke('Aktualisieren', ['title' => 'Direkt', 'content_untouched' => '1']);
    T::same(['Direkt', null], [$zeile($id)['title'], $fassung($id)], 'sofort veröffentlicht');
    T::check(str_contains((string) $zeile($id)['content_json'], 'Ancien texte'), 'Text unverändert');
    $f->druecke('Aktualisieren', ['status' => 'draft']);
    T::same(['draft', ['Speichern']], [$zeile($id)['status'], $f->kopf()], 'zurück auf Entwurf');
});

T::run('Ablehnung lässt alle Eingaben stehen', static function () use ($neu, $anna, $oeffne, $zeile, $fassung, $json): void {
    foreach (['Als Arbeitsfassung speichern', 'Aktualisieren'] as $knopf) {
        $id = $neu();
        $belegt = $zeile($neu())['slug'];
        $vorher = $zeile($id);
        $eingaben = ['title' => 'Getippt', 'slug' => $belegt, 'excerpt' => 'Getippter Auszug', 'content' => $json('Getippter Text'), 'meta[meta_title]' => 'Getippter Metatitel', 'meta[og_title]' => 'Getippter OG'];
        $f = $oeffne($id, $anna)->druecke($knopf, $eingaben);
        T::same([$vorher, null], [$zeile($id), $fassung($id)], "{$knopf}: nichts gespeichert");
        foreach ($eingaben as $feld => $wert) {
            T::check($feld === 'content' ? str_contains($f->wert($feld), 'Getippter Text') : $f->wert($feld) === $wert, "{$knopf}: {$feld} steht noch da", $f->wert($feld));
        }
        $f->druecke($knopf, ['slug' => 'frei-' . $id]);
        T::same(['Getippt', 'frei-' . $id], [($fassung($id) ?? $zeile($id))['title'], ($fassung($id) ?? $zeile($id))['slug']], "{$knopf}: korrigiert gespeichert");
        if ($fassung($id) !== null) {
            $f->druecke('Ja, verwerfen');
            T::same([null, $vorher['title']], [$fassung($id), $f->wert('title')], 'verworfen');
        }
    }
});

T::run('Zwei Personen', static function () use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung): void {
    $id = $neu();
    $a = $oeffne($id, $anna);
    $oeffne($id, $bernd)->druecke('Als Arbeitsfassung speichern', ['title' => 'Von Bernd', 'meta[meta_title]' => 'Bernds Metatitel']);
    $a->druecke('Als Arbeitsfassung speichern', ['title' => 'Von Anna', 'excerpt' => 'Annas Auszug']);
    T::same(['Von Bernd', 'Von Anna', 'Annas Auszug'], [$fassung($id)['title'], $a->wert('title'), $a->wert('excerpt')], 'nichts ersetzt, Annas Eingaben stehen noch');
    T::check(str_contains($a->text(), 'Bernd') && str_contains($a->html, 'draft_input_choice[title]'), 'Rückfrage zeigt beide Werte');
    $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'mine']);
    T::same(['Von Anna', 'Annas Auszug', 'Bernds Metatitel'], [$fassung($id)['title'], $fassung($id)['excerpt'], $fassung($id)['meta_title']], 'eine Antwort genügt, Bernds anderes Feld bleibt');

    $id = $neu();
    $a = $oeffne($id, $anna);
    $oeffne($id, $bernd)->druecke('Als Arbeitsfassung speichern', ['meta[meta_title]' => 'Bernds Fassung']);
    $a->druecke('Aktualisieren', ['title' => 'Annas Titel']);
    T::same(['{"meta_title":"Ancien titre"}', 'Bernds Fassung'], [$zeile($id)['meta_json'], $fassung($id)['meta_title'] ?? null], 'Bernds Stand wird nicht ungesehen veröffentlicht');
    T::check(str_contains($a->text(), 'Bernds') && $a->wert('title') === 'Annas Titel', 'Anna sieht ihn vorher');
    $a->druecke('Änderungen veröffentlichen');
    T::same(['Annas Titel', '{"meta_title":"Bernds Fassung"}', null], [$zeile($id)['title'], $zeile($id)['meta_json'], $fassung($id)], 'danach geht beides online');

    $id = $neu();
    $a = $oeffne($id, $anna);
    $oeffne($id, $bernd)->druecke('Aktualisieren', ['title' => 'Bernd direkt']);
    $a->druecke('Aktualisieren', ['title' => 'Anna direkt']);
    T::same(['Bernd direkt', 'Anna direkt'], [$zeile($id)['title'], $a->wert('title')], 'beide direkt: Frage statt Überschreiben');
    T::check(str_contains($a->html, 'data-edit-conflict'), 'mit Rückfrage wie in 4.4');
    $a->druecke('Trotzdem speichern');
    T::same('Anna direkt', $zeile($id)['title'], 'bestätigt');
});

T::run('Status auf beiden Seiten geändert', static function () use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung, $pdo): void {
    $id = $neu();
    $a = $oeffne($id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Fassung']);
    $oeffne($id, $bernd);
    $pdo->exec("UPDATE cms_content_translations SET status = 'draft' WHERE entity_type = 'post' AND entity_id = {$id}");
    $a->druecke('Änderungen veröffentlichen', ['title' => 'Fassung zwei']);
    for ($i = 0; $i < 3 && $fassung($id) !== null; $i++) {
        T::check($a->wert('title') === 'Fassung zwei', 'Eingabe steht noch');
        $knopf = array_values(array_intersect(array_column($a->knoepfe, 'text'), ['Trotzdem speichern', 'Übernehmen und meine Fassung speichern', 'Übernehmen und veröffentlichen', 'Änderungen veröffentlichen', 'Änderungen übernehmen', 'Speichern']))[0] ?? '';
        if ($knopf === '') {
            break;
        }
        $a->druecke($knopf);
    }
    T::same(['Fassung zwei', null], [$zeile($id)['title'], $fassung($id)], 'höchstens drei Schritte bis zum Ziel');
    T::check(!str_contains($a->html, 'Dieser Inhalt'), 'Meldungen nennen die Sprachfassung');
});

T::run('Verwerfen und frühere Version', static function () use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung): void {
    $id = $neu();
    $f = $oeffne($id, $anna);
    $slug = $zeile($id)['slug'];
    $f->druecke('Aktualisieren', ['title' => 'Zweiter', 'slug' => 'zweiter-' . $id]);
    T::check(str_contains($f->html, 'In die Arbeitsfassung laden') && !str_contains($f->html, 'value="restore"'), 'Version laden statt ersetzen');
    $laden = array_values(array_filter($f->knoepfe, static fn (array $knopf): bool => str_starts_with($knopf['wert'], 'draft_revision:')));
    T::same(1, count($laden), 'eine Version');
    $f->druecke($laden[0]['text']);
    T::check(str_starts_with((string) ($fassung($id)['title'] ?? ''), 'Reseau') && $zeile($id)['title'] === 'Zweiter', 'liegt in der Arbeitsfassung');
    T::check($fassung($id)['slug'] === 'zweiter-' . $id && str_contains($f->html, $slug), 'Slug bleibt, Hinweis nennt den alten');
    $b = $oeffne($id, $bernd);
    $f->druecke('Arbeitsfassung speichern', ['title' => 'Weiter']);
    $b->druecke('Ja, verwerfen');
    T::same('Weiter', $fassung($id)['title'] ?? null, 'nicht gezeigte Änderung wird nicht verworfen');
    T::check(str_contains($b->text(), 'Weiter'), 'aber gezeigt');
    $b->druecke('Ja, verwerfen');
    T::same(null, $fassung($id), 'dann schon');
});

T::run('Wissensdatenbank und Downloads', static function () use ($neu, $anna, $oeffne, $zeile, $fassung, $json, $site): void {
    foreach (['kb_entry/fr', 'kb_entry/en', 'download/fr', 'download/en'] as $art) {
        $id = $neu($art);
        $kb = str_starts_with($art, 'kb');
        $eingaben = ['title' => 'Nouveau', $kb ? 'section_content_notes' : 'content' => $json('Nouvelle note')] + ($kb ? ['meta[tooltip_text]' => 'Infobulle'] : []);
        $f = $oeffne($id, $anna, $art)->druecke('Als Arbeitsfassung speichern', $eingaben);
        T::check($zeile($id, $art)['title'] !== 'Nouveau' && ($fassung($id, $art)['title'] ?? '') === 'Nouveau', "{$art}: Arbeitsfassung", json_encode($fassung($id, $art)));
        T::check(str_contains($f->text(), $kb ? 'Hinweise & Best Practices' : 'Nouvelle') && !str_contains($f->html, 'content_drafts.'), "{$art}: Vergleich nennt den Bereich");
        [$typ] = explode('/', $art);
        T::check(str_contains($site->request("/admin/translations?type={$typ}", $anna)['body'], 'In Arbeitsfassung'), "{$art}: Kennzeichen");
        $f->druecke('Änderungen veröffentlichen');
        T::check($zeile($id, $art)['title'] === 'Nouveau' && str_contains((string) $zeile($id, $art)['content_json'], 'Nouvelle note') && $fassung($id, $art) === null, "{$art}: veröffentlicht");
        T::check(!$kb || str_contains((string) $zeile($id, $art)['content_json'], 'Ancien texte'), "{$art}: anderer Bereich bleibt");
    }
});

T::run('Löschen nennt die Arbeitsfassung', static function () use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung, $site): void {
    $loesche = static function (Fenster $f, string $jar, int $id) use ($site): string {
        $dokument = \Dom\HTMLDocument::createFromString($f->html, LIBXML_NOERROR);
        $formular = array_values(array_filter(iterator_to_array($dokument->querySelectorAll('form[data-confirm-message]')), static fn ($f): bool => $f->querySelector('[name="action"][value="delete"]') !== null))[0];
        $post = [];
        foreach ($formular->querySelectorAll('input[name]') as $feld) {
            $post[(string) $feld->getAttribute('name')] = (string) $feld->getAttribute('value');
        }
        $site->request('/admin/translations', $jar, $post);

        return (string) $formular->getAttribute('data-confirm-message');
    };
    $id = $neu();
    $a = $oeffne($id, $anna);
    $b = $oeffne($id, $bernd)->druecke('Als Arbeitsfassung speichern', ['title' => 'Bernd']);
    T::check(!str_contains($loesche($a, $anna, $id), 'Arbeitsfassung') && $zeile($id) !== [] && $fassung($id) !== null, 'nicht gezeigte Fassung wird nicht mit gelöscht');
    T::check(str_contains($site->request('/admin/translations?action=edit&type=post&locale=fr&id=' . $id, $anna)['body'], 'Nicht gelöscht'), 'mit Meldung');
    T::check(str_contains($loesche($b, $bernd, $id), 'Arbeitsfassung dieser Sprache'), 'Rückfrage nennt sie');
    T::same([[], null], [$zeile($id), $fassung($id)], 'beides weg');
});

T::run('Alte Fenster und fehlende Tabelle', static function () use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung, $site): void {
    $ohne = ['draft_version', 'draft_read', 'draft_controls', 'content_original', 'content_untouched'];
    $id = $neu();
    $oeffne($id, $anna)->druecke('Aktualisieren', ['title' => 'Altes Fenster', 'save_target' => ''], $ohne);
    T::same('Altes Fenster', $zeile($id)['title'], 'ohne die neuen Felder wie bisher');
    $a = $oeffne($id, $anna);
    $oeffne($id, $bernd)->druecke('Als Arbeitsfassung speichern', ['title' => 'Bernds Fassung']);
    $a->druecke('Aktualisieren', ['title' => 'Noch älter', 'save_target' => ''], $ohne);
    T::check(($fassung($id)['title'] ?? '') === 'Bernds Fassung' && ($a->wert('title') === 'Noch älter' || $zeile($id)['title'] === 'Noch älter'), 'Bernds Fassung bleibt, keine Eingabe verloren');
    $umbenennen = static fn (string $von, string $nach): string => $site->runPhp("\\CMS\\Database::instance()->query('RENAME TABLE {$von} TO {$nach}');");
    $umbenennen('cms_content_drafts', 'cms_content_drafts_weg');
    try {
        $f = $oeffne($id, $anna);
        T::same(['Speichern'], $f->kopf(), 'ohne Tabelle: Schaltflächen wie in 4.4');
        $f->druecke('Speichern', ['title' => 'Ohne Tabelle']);
        T::same('Ohne Tabelle', $zeile($id)['title'], 'Speichern geht');
        T::same(200, $site->request('/admin/translations', $anna)['status'], 'Übersicht auch');
    } finally {
        $umbenennen('cms_content_drafts_weg', 'cms_content_drafts');
    }
});

T::run('Englische SEO-Angaben mit Arbeitsfassung', static function () use ($neu, $anna, $oeffne, $pdo, $site): void {
    $id = $neu();
    $f = new Fenster($id, $anna, 'de', 'post/en');
    T::check($f->kopf() === ['Speichern'] && !str_contains($f->html, 'gehören dazu und erscheinen'), 'ohne Arbeitsfassung wie bisher', json_encode($f->kopf(), JSON_UNESCAPED_UNICODE));
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Nur Fassung']);
    $f = (new Fenster($id, $anna, 'de', 'post/en'));
    T::check(str_contains($f->html, 'gehören dazu und erscheinen'), 'Hinweis');
    $f->druecke('Speichern', ['meta[meta_title]' => 'English meta']);
    T::same([false, 'English meta'], [str_contains((string) $pdo->query("SELECT meta_json FROM cms_content_translations WHERE entity_type = 'post' AND locale = 'en' AND entity_id = {$id}")->fetchColumn(), 'English meta'), $f->wert('meta[meta_title]')], 'liegt in der Arbeitsfassung');
    $e = (new Fenster($id, $anna));
    T::check(str_contains($e->text(), 'SEO-Angaben (Englisch)') && str_contains($e->text(), 'English meta'), 'Editor zeigt sie');
    $e->druecke('Änderungen veröffentlichen');
    T::check(str_contains((string) $pdo->query("SELECT meta_json FROM cms_content_translations WHERE entity_type = 'post' AND locale = 'en' AND entity_id = {$id}")->fetchColumn(), 'English meta'), 'veröffentlicht');
});

T::run('Englische Verwaltung', static function () use ($neu, $anna, $oeffne, $pdo, $site): void {
    $sprache = static function (string $wert) use ($pdo, $site): void {
        $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('language', '{$wert}', 1) ON DUPLICATE KEY UPDATE option_value = '{$wert}'");
        array_map(unlink(...), glob($site->dir . '/cache/*.cache') ?: []);
    };
    $sprache('en');
    try {
        $f = $oeffne($neu('kb_entry/fr'), $anna, 'kb_entry/fr');
        T::same(['Update', 'Save as working copy'], $f->kopf(), 'Schaltflächen');
        $f->druecke('Save as working copy', ['title' => 'Second', 'section_content_links' => '{"blocks":[{"type":"paragraph","data":{"text":"Lien"}}]}', 'meta[tooltip_text]' => 'Infobulle']);
        $hinweis = explode('</section>', explode('id="contentDraftPanel"', $f->html)[1] ?? '')[0];
        T::check(str_contains($hinweis, 'Further reading') && str_contains($hinweis, 'Tooltip text') && !str_contains($hinweis, 'Arbeitsfassung') && !str_contains($f->html, 'content_drafts.'), 'Feldnamen übersetzt, keine Textschlüssel', strip_tags($hinweis));
    } finally {
        $sprache('de');
    }
});

T::run('Bedienung im Browser', static function () use ($neu, $site): void {
    $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
    if ($node === '' || trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) !== 'ok') {
        T::info('Browserteil übersprungen: node mit playwright nicht verfügbar');

        return;
    }
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD, (string) $neu(), (string) $neu('post/fr', ['content_json' => '<p>Ancien <b>importe</b></p><h2>Chapitre</h2>']), (string) $neu('kb_entry/fr'), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
    foreach ($zeilen as $zeile) {
        $ergebnis = json_decode($zeile, true);
        if (isset($ergebnis['label'])) {
            T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) $ergebnis['detail']);
        }
    }
    T::check($code === 0 && in_array('fertig', $zeilen, true), 'Ablauf vollständig', implode("\n", array_slice($zeilen, -8)));
});

T::check(preg_match('/(?:PHP (?:Fatal|Warning|Notice|Deprecated)|Uncaught).*/', $site->logs(), $treffer) !== 1, 'keine PHP-Meldung in den Protokollen', $treffer[0] ?? '');
