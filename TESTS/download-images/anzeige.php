<?php
/** Teil von download-images: Rangfolge Download-Bild, Kategoriebild, Symbol und Ausgabe auf der Website (T453-10, T453-11, T453-15, T453-64). */

declare(strict_types=1);

$kategorie = $bilder->einfuegen('downloads_terms', ['term_type' => 'category', 'name' => 'Werkzeuge', 'slug' => 'werkzeuge']);
$eigenes = $bilder->medium('2026/03/titel.png', 320, 200);
$mitBild = $bilder->download('Mit Bild', 'mit-bild', ['cover_media' => $eigenes, 'category_id' => $kategorie]);
$ohneBild = $bilder->download('Ohne Bild', 'ohne-bild', ['category_id' => $kategorie]);
$fremd = $bilder->download('Fremdes Bild', 'fremdes-bild', ['cover_media' => 'https://example.com/bild.png']);
$bloecke = [];
foreach ([$mitBild, $ohneBild, $fremd] as $nummer) {
    foreach (['card', 'featured', 'button', 'compact'] as $vorlage) {
        $bloecke[] = ['id' => $vorlage . $nummer, 'type' => 'download', 'data' => ['downloadIds' => [$nummer], 'template' => $vorlage, 'version' => 'latest']];
    }
}
$bilder->einfuegen('pages', ['title' => 'Material', 'slug' => 'material', 'content' => json_encode(['time' => 1, 'version' => '2.0', 'blocks' => $bloecke], JSON_THROW_ON_ERROR), 'status' => 'published', 'author_id' => 1]);
$basis = $site->base;

/** Ausschnitte einer Seite: Karten, hervorgehobene Kästen, Zeilen der Übersicht, je Download. */
$teile = static function (string $seite, string $muster): array {
    preg_match_all($muster, $seite, $treffer);

    return $treffer[0];
};
$karten = static fn (): array => $teile($site->request('/material')['body'], '~<article class="cms-dl cms-dl--card.*?</article>~s');
$kaesten = static fn (): array => $teile($site->request('/material')['body'], '~<section class="cms-dl cms-dl--featured.*?</section>~s');
$zeilen = static function () use ($site, $teile): array {
    $nach = [];
    foreach ($teile($site->request('/downloads')['body'], '~<li class="cms-dl cms-dl--teaser.*?<div class="cms-dl__actions">~s') as $zeile) {
        preg_match('~/downloads/([a-z-]+)"~', $zeile, $slug);
        $nach[$slug[1] ?? ''] = $zeile;
    }

    return $nach;
};
$og = static fn (string $seite): string => preg_match('~<meta property="og:image" content="([^"]*)"~', $seite, $treffer) === 1 ? $treffer[1] : '';
$symbol = 'class="cms-dl__icon cms-dl__icon--link"';

T::run('T453-10 Bestand nach dem Update: Ausgabe wie vorher', static function () use ($site, $bilder, $karten, $kaesten, $zeilen, $basis, $eigenes, $symbol, $fremd): void {
    $ausgaben = [...$karten(), ...array_values($zeilen())];
    T::same(6, count($ausgaben), 'drei Karten und drei Zeilen');
    foreach ($ausgaben as $stelle) {
        T::check(!str_contains($stelle, '<img') && str_contains($stelle, $symbol), 'Karten und Übersicht zeigen das Symbol');
    }
    $kasten = $kaesten();
    T::check(str_contains($kasten[0], '<img class="cms-dl-featured__cover" src="' . $basis . $eigenes . '" alt="" loading="lazy" decoding="async">'), 'eigenes Bild im hervorgehobenen Kasten, Auszeichnung unverändert', $kasten[0]);
    T::check(!str_contains($kasten[1] . $kasten[2], '<img') && str_contains($kasten[1], 'cms-dl__icon--large') && str_contains($kasten[2], 'cms-dl__icon--large'), 'ohne und mit fremdem Bild das Symbol');
    $einzeln = $site->request('/downloads/mit-bild')['body'];
    T::check(str_contains($einzeln, '<img class="cms-dl-featured__cover" src="') && !str_contains($einzeln, 'photoswipe') && !str_contains($einzeln, 'cms-dl-gallery'), 'Einzelseite ohne Galerie lädt PhotoSwipe nicht');
    T::same('', (string) $bilder->wert("SELECT COALESCE(MAX(option_value), '') FROM cms_settings WHERE option_name = 'downloads_images_used'"), 'kein Vermerk, also keine zusätzliche Abfrage');
    $seite = $site->request($bilder->bilderSeite($fremd), $bilder->admin)['body'];
    T::check(str_contains($seite, 'Dieses Bild liegt auf einem fremden Server und wird nicht angezeigt. Wähle ein eigenes Bild.'), 'Hinweis in der Verwaltung');
    T::check(str_contains($bilder->speichere($fremd, ['cover_media' => 'https://example.com/bild.png']), 'Gespeichert'), 'das bisherige fremde Bild bleibt erlaubt');
});

T::run('Vor dem Datenbank-Update: keine Seite scheitert', static function () use ($site, $bilder, $mitBild): void {
    $spalten = ['downloads_items' => ['cover_texts_json TEXT NULL', "cover_source_url VARCHAR(500) NOT NULL DEFAULT ''"], 'downloads_terms' => ["image_media VARCHAR(500) NOT NULL DEFAULT ''"]];
    $bilder->pdo->exec('RENAME TABLE cms_downloads_images TO cms_weg_downloads_images');
    foreach ($spalten as $tabelle => $liste) {
        foreach ($liste as $spalte) {
            $bilder->pdo->exec("ALTER TABLE cms_{$tabelle} DROP COLUMN " . strtok($spalte, ' '));
        }
    }
    $leeren = static fn (): string => $site->runPhp("require_once ABSPATH . 'includes/functions.php'; CMS\\Database::instance()->flushSchemaCache();");
    $leeren();
    try {
        foreach (['/downloads', '/downloads/mit-bild', '/downloads/category/werkzeuge', '/material'] as $seite) {
            $antwort = $site->request($seite);
            T::check($antwort['status'] === 200 && str_contains($antwort['body'], 'Mit Bild'), $seite, (string) $antwort['status']);
        }
        $allgemein = $site->request('/admin/downloads?action=edit&id=' . $mitBild, $bilder->admin);
        T::check($allgemein['status'] === 200 && str_contains($allgemein['body'], 'name="cover_media"'), 'Feld steht bis dahin unter „Allgemein“');
        $abschnitt = $site->request($bilder->bilderSeite($mitBild), $bilder->admin);
        T::check($abschnitt['status'] === 200 && str_contains($abschnitt['body'], 'nach dem Datenbank-Update'), 'Abschnitt „Bilder“ erklärt sich');
        T::check(str_contains($bilder->sende('/admin/downloads?tab=categories', 'save_category', ['category_id' => '0', 'name' => 'Früh']), 'gespeichert'), 'Kategorie speichern');
        T::check(str_contains($bilder->sende('/admin/downloads?action=edit&id=' . $mitBild, 'save', ['id' => (string) $mitBild, 'section' => 'general', 'title' => 'Mit Bild', 'status' => 'published', 'cover_media' => '/uploads/2026/03/titel.png', 'category_id' => (string) $bilder->wert("SELECT id FROM cms_downloads_terms WHERE slug = 'werkzeuge'")]), 'Gespeichert'), 'Download speichern');
    } finally {
        $bilder->pdo->exec('RENAME TABLE cms_weg_downloads_images TO cms_downloads_images');
        foreach ($spalten as $tabelle => $liste) {
            foreach ($liste as $spalte) {
                $bilder->pdo->exec("ALTER TABLE cms_{$tabelle} ADD COLUMN {$spalte}");
            }
        }
        $leeren();
    }
});

T::run('T453-11 Rangfolge und Schalter „Bilder auf Karten“', static function () use ($site, $bilder, $karten, $kaesten, $zeilen, $basis, $eigenes, $symbol, $kategorie): void {
    $vonKategorie = $bilder->medium('kategorie.jpg', 200, 100);
    $meldung = $bilder->sende('/admin/downloads?tab=categories&edit=' . $kategorie, 'save_category', ['category_id' => (string) $kategorie, 'name' => 'Werkzeuge', 'image_media' => $vonKategorie]);
    T::check(str_contains($meldung, 'Die Kategorie wurde gespeichert.'), 'Kategoriebild gespeichert', $meldung);
    $kasten = $kaesten();
    T::check(str_contains($kasten[0], $basis . $eigenes) && str_contains($kasten[1], 'src="' . $basis . $vonKategorie . '" alt=""') && !str_contains($kasten[2], '<img'), 'hervorgehoben: eigenes Bild, Kategoriebild, Symbol');
    T::check(str_contains($site->request('/downloads/ohne-bild')['body'], $basis . $vonKategorie), 'Einzelseite zeigt das Kategoriebild');
    T::check(!str_contains(implode('', [...$karten(), ...array_values($zeilen())]), '<img'), 'Karten und Übersicht ohne den Schalter unverändert');

    $form = ['settings[page_enabled]' => '1', 'settings[page_visibility]' => 'public', 'settings[show_card_images]' => '1', 'settings[allowed_types][0]' => 'zip'];
    T::check($bilder->sende('/admin/downloads?tab=settings', 'save_settings', $form) !== '', 'Einstellungen gespeichert');
    T::check(preg_match('/name="settings\[show_card_images\]" value="1" checked/', $site->request('/admin/downloads?tab=settings', $bilder->admin)['body']) === 1, 'Schalter steht an');
    $karte = $karten();
    T::check(str_contains($karte[0], '<img class="cms-dl__thumb no-lightbox" src="' . $basis . $eigenes . '" alt=""') && !str_contains($karte[0], 'cms-dl__icon '), 'Karte mit eigenem Bild statt Symbol', $karte[0]);
    T::check(str_contains($karte[1], $basis . $vonKategorie) && str_contains($karte[2], $symbol) && !str_contains($karte[2], '<img'), 'Karten mit Kategoriebild und mit Symbol');
    $zeile = $zeilen();
    T::check(str_contains($zeile['mit-bild'], $eigenes) && str_contains($zeile['ohne-bild'], $vonKategorie) && str_contains($zeile['fremdes-bild'], $symbol), 'Übersicht ebenso');
    $rest = (string) preg_replace('~<article class="cms-dl cms-dl--card.*?</article>|<section class="cms-dl cms-dl--featured.*?</section>~s', '', $site->request('/material')['body']);
    T::check(str_contains($rest, 'cms-dl--button') && !str_contains($rest, 'titel.png') && !str_contains($rest, 'kategorie.jpg') && !str_contains($rest, 'example.com/bild'), '„Kompakt“ und „Schaltfläche“ bleiben ohne Bild');
    unset($form['settings[show_card_images]']);
    $bilder->sende('/admin/downloads?tab=settings', 'save_settings', $form);
    T::check(!str_contains(implode('', $karten()), '<img'), 'Schalter wieder aus');
});

T::run('T453-15 Teilen-Vorschau mit und ohne Sprachfassung', static function () use ($site, $bilder, $og, $basis, $eigenes, $mitBild): void {
    $vorher = $site->request('/downloads/fremdes-bild')['body'];
    T::check(!str_contains($og($vorher), 'example.com') && !str_contains($og($vorher), '/uploads/'), 'fremdes Bild nie in der Vorschau', $og($vorher));
    $seite = $site->request('/downloads/mit-bild')['body'];
    T::same($basis . $eigenes, $og($seite), 'ohne Sprachfassung: Download-Bild');
    T::check(preg_match('~<title>[^<]*Mit Bild~', $seite) === 1 && preg_match('~property="og:title" content="[^"]*Mit Bild~', $seite) === 1 && str_contains($seite, 'content="Kurztext Mit Bild"'), 'Titel und Beschreibung bleiben');
    T::same($basis . '/uploads/kategorie.jpg', $og($site->request('/downloads/ohne-bild')['body']), 'sonst das Kategoriebild');
    $bilder->einfuegen('content_translations', ['entity_type' => 'download', 'entity_id' => $mitBild, 'locale' => 'en', 'title' => 'With image', 'slug' => 'with-image', 'status' => 'published', 'created_at' => '2026-03-01 08:00:00', 'updated_at' => '2026-03-01 08:00:00']);
    foreach (['/downloads/mit-bild', '/en/downloads/with-image'] as $adresse) {
        $seite = $site->request($adresse)['body'];
        T::same($basis . $eigenes, $og($seite), $adresse);
        T::check(str_contains($seite, 'hreflang="en"'), $adresse . ' mit hreflang');
    }
    preg_match_all('~<script type="application/ld\+json"[^>]*>(.*?)</script>~s', $site->request('/downloads/mit-bild')['body'], $daten);
    $programm = array_values(array_filter(array_map(static fn (string $json): array => (array) json_decode($json, true), $daten[1]), static fn (array $eintrag): bool => ($eintrag['@type'] ?? '') === 'SoftwareApplication'));
    T::same($basis . $eigenes, $programm[0]['image'] ?? null, 'Bild in den strukturierten Daten');
    $alias = $site->request('/downloads/mit-bild', null, null, ['Host: alias.example.test']);
    T::same(200, $alias['status'], 'Aliasdomain');
});

T::run('T453-64 Theme mit eigenen Vorlagen für 4.5.2', static function () use ($site, $bilder, $mitBild): void {
    $aktiv = (string) $bilder->wert("SELECT option_value FROM cms_settings WHERE option_name = 'active_theme'");
    $bilder->pdo->exec("UPDATE cms_settings SET option_value = 'eigenes-theme' WHERE option_name = 'active_theme'");
    $lies = static function () use ($site): string {
        return preg_match('~<div class="eigene-seite"><div class="eigene-vorlage">(.*?)</div>~s', $site->request('/downloads/mit-bild')['body'], $treffer) === 1 ? $treffer[1] : 'fehlt';
    };
    $vorher = $lies();
    T::check(str_contains($vorher, 'titel.png'), 'eigene Vorlage wird benutzt', mb_substr($vorher, 0, 300));
    $bild = $bilder->einfuegen('downloads_images', ['download_id' => $mitBild, 'path' => '/uploads/kategorie.jpg', 'width' => 200, 'height' => 100, 'sort_order' => 1]);
    $bilder->einstellung('show_card_images', '1');
    T::same($vorher, $lies(), 'mit Screenshot und Schalter: dieselbe Ausgabe, kein Fehler');
    $bilder->einstellung('show_card_images', '0');
    $bilder->pdo->exec('DELETE FROM cms_downloads_images WHERE id = ' . $bild);
    $bilder->pdo->prepare("UPDATE cms_settings SET option_value = ? WHERE option_name = 'active_theme'")->execute([$aktiv]);
});
