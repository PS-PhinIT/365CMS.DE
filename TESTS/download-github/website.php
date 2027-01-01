<?php
/**
 * Teil von download-github: verbundene Downloads auf der Website (T453-49, T453-62 bis T453-64, S454-18): Quelle, Art, Stand und Version in Übersicht,
 * Einzelseite und Blöcken, Zugriff, ausgeschaltete Download-Seite, Sprachen, eigene Vorlagen, Zahl der Abfragen und Browser.
 */

declare(strict_types=1);

$web = LiveSite::start('githubwebsite');
$webPdo = $web->pdo();

// Theme mit eigenen Vorlagen für 4.5.2. Vor dem ersten Aufruf: Der Server merkt sich aufgelöste Verknüpfungen.
$themes = $web->dir . '/themes';
$themeQuelle = (string) readlink($themes);
unlink($themes);
mkdir($themes);
foreach (['cms-default', 'eigenes-theme'] as $ziel) {
    exec('cp -r ' . escapeshellarg($themeQuelle . '/cms-default') . ' ' . escapeshellarg($themes . '/' . $ziel));
}
rename($themes . '/eigenes-theme/admin', $web->dir . '/private/ohne-verwaltung');
foreach (['/partials/download', '/downloads'] as $ordner) {
    is_dir($themes . '/eigenes-theme' . $ordner) || mkdir($themes . '/eigenes-theme' . $ordner, 0755, true);
}
copy(dirname(__DIR__) . '/download-images/vorlagen/featured.php', $themes . '/eigenes-theme/partials/download/featured.php');
copy(dirname(__DIR__) . '/download-images/vorlagen/single.php', $themes . '/eigenes-theme/downloads/single.php');

// Anweisungen je Aufruf laut Datenbank, nur mit der Kopfzeile X-Zaehle
file_put_contents($web->dir . '/private/live-prepend.php', <<<'PHP_CODE'
    if (isset($_SERVER['HTTP_X_ZAEHLE'])) {
        ignore_user_abort(true);
        register_shutdown_function(static function (): void {
            register_shutdown_function(static function (): void {
                $zahl = CMS\Database::instance()->getPdo()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
                file_put_contents(__DIR__ . '/anweisungen', (string) $zahl);
            });
        });
    }

    PHP_CODE, FILE_APPEND);
/** Zahl der Anweisungen einer Seite, nach zwei Aufrufen zum Aufwärmen */
$anweisungen = static function (string $pfad) use ($web): int {
    $datei = $web->dir . '/private/anweisungen';
    for ($i = 0; $i < 3; $i++) {
        is_file($datei) && unlink($datei);
        $web->request($pfad, null, null, ['X-Zaehle: 1']);
        for ($warten = 0; $warten < 100 && !is_file($datei); $warten++) {
            usleep(20000);
        }
        usleep(20000);
    }

    return (int) @file_get_contents($datei);
};
$einfuegen = static function (string $tabelle, array $werte) use ($webPdo): int {
    $webPdo->prepare("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

    return (int) $webPdo->lastInsertId();
};
$einstellung = static function (array $werte) use ($web): void {
    $web->runPhp("require_once ABSPATH . 'includes/functions.php'; CMS\\Services\\Downloads\\DownloadSettings::getInstance()->save(" . var_export($werte, true) . ');');
};
/** Seite mit je einem Block */
$blockseite = static function (string $slug, array $bloecke) use ($einfuegen): void {
    $inhalt = [];
    foreach ($bloecke as $i => [$vorlage, $id, $version]) {
        $inhalt[] = ['id' => $slug . $i, 'type' => 'download', 'data' => ['downloadIds' => (array) $id, 'template' => $vorlage, 'version' => $version]];
    }
    $json = json_encode(['time' => 1, 'version' => '2.0', 'blocks' => $inhalt], JSON_THROW_ON_ERROR);
    $einfuegen('pages', ['title' => $slug, 'slug' => $slug, 'content' => $json, 'title_en' => $slug, 'slug_en' => $slug, 'content_en' => $json, 'status' => 'published', 'author_id' => 1]);
};
/** Ausschnitt der Übersicht zu einem Download */
$teaser = static function (string $seite, string $slug): string {
    preg_match_all('~<li class="cms-dl cms-dl--teaser.*?<div class="cms-dl__actions">~s', $seite, $treffer);

    return implode('', array_filter($treffer[0], static fn (string $zeile): bool => str_contains($zeile, '/downloads/' . $slug . '"')));
};
/** Strukturierte Daten eines Downloads */
$daten = static function (string $seite): array {
    preg_match_all('~<script type="application/ld\+json"[^>]*>(.*?)</script>~s', $seite, $treffer);
    foreach ($treffer[1] as $json) {
        $eintrag = (array) json_decode($json, true);
        if (in_array($eintrag['@type'] ?? '', ['SoftwareApplication', 'DigitalDocument'], true)) {
            return $eintrag;
        }
    }

    return [];
};
$text = static fn (string $html): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
$mitglied = (static function () use ($web): string {
    $web->createUser('mia', 'Website-Kennwort-7!mia', 'member');

    return (string) $web->login('mia', 'Website-Kennwort-7!mia');
})();

// Bestand ohne Verbindung: ein Link zu GitHub, von Hand angelegt
$hand = $einfuegen('downloads_items', ['title' => 'Von Hand', 'slug' => 'von-hand', 'summary' => 'Kurztext', 'description' => '', 'status' => 'published', 'access_level' => 'public', 'published_at' => date('Y-m-d H:i:s')]);
$einfuegen('downloads_versions', ['download_id' => $hand, 'version' => '1.0', 'status' => 'current', 'current_flag' => 1, 'external_url' => 'https://github.com/anna/werkzeuge', 'file_name' => '', 'release_date' => '2026-03-01']);
$blockseite('bestand', [['card', $hand, 'latest'], ['featured', $hand, 'latest'], ['compact', $hand, 'latest'], ['button', $hand, 'latest']]);
$thema = static function (string $name) use ($webPdo): string {
    $alt = (string) $webPdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'active_theme'")->fetchColumn();
    $webPdo->prepare("UPDATE cms_settings SET option_value = ? WHERE option_name = 'active_theme'")->execute([$name]);

    return $alt;
};
$eigeneVorlage = static function (string $slug) use ($web): array {
    return preg_match('~<div class="eigene-seite"><div class="eigene-vorlage">(.*?)</div>~s', $web->request('/downloads/' . $slug)['body'], $treffer) === 1 ? (array) json_decode(html_entity_decode($treffer[1], ENT_QUOTES | ENT_HTML5), true) : [];
};
$ohneWechsel = static fn (string $seite): string => (string) preg_replace(['~nonce="[^"]*"|nonce-[^\'"]+~', '~src=[A-Za-z0-9._%-]+~', '~(?:content|value|data-[a-z-]+)="[A-Za-z0-9+/=_.:-]{16,}"~', '~\d+(?:[.,]\d+)?\s?ms~'], '', $seite);
$seiten = ['/downloads', '/downloads/von-hand', '/bestand'];
$vorher = ['zahl' => array_map($anweisungen, $seiten), 'seite' => array_map(static fn (string $pfad): string => $ohneWechsel($web->request($pfad)['body']), $seiten)];
$aktiv = $thema('eigenes-theme');
$vorher['vorlage'] = $eigeneVorlage('von-hand');
$thema($aktiv);

// Verbundene Downloads über den Dienst anlegen
$anlage = $web->runPhp("date_default_timezone_set('Europe/Berlin');\nrequire ABSPATH . 'includes/functions.php';\nrequire " . var_export(__DIR__ . '/abgleich/lauf.php', true) . ';' . <<<'PHP_CODE'

    $lauf = new Lauf('anna/werkzeuge');
    $lauf->commit(['alpha/README.md' => 'Prüft Regeln.', 'docs/anleitung.pdf' => 'PDF', 'docs/LIESMICH' => 'Text', 'geheim/README.md' => 'Nur intern.', 'entwurf/a' => 'x', 'archiviert/a' => 'x', 'papierkorb/a' => 'x'], '2026-12-31T10:00:00Z');
    $sammlung = $lauf->verbinden();
    $alle = $lauf->anlegen($sammlung, ['alpha', 'docs/anleitung.pdf', 'docs/LIESMICH', 'geheim', 'archiviert', 'papierkorb']) + $lauf->anlegen($sammlung, ['entwurf'], 'draft');
    $lauf->ziele->detach($sammlung, [(int) array_column($lauf->quellen->items($sammlung), 'id', 'path')['docs/LIESMICH']], 1);
    $lauf->downloads->save(['status' => 'archived'], $alle['archiviert'], 1);
    $lauf->downloads->save(['status' => 'trash'], $alle['papierkorb'], 1);
    $lauf->commit(['alpha/README.md' => 'Prüft alle Regeln.', 'docs/anleitung.pdf' => 'PDF', 'docs/LIESMICH' => 'Text', 'geheim/README.md' => 'Nur intern.', 'entwurf/a' => 'x', 'archiviert/a' => 'x', 'papierkorb/a' => 'x'], '2027-01-01T10:00:00Z');
    $lauf->lauf($sammlung);
    $projekt = new Lauf('anna/projekt');
    $projekt->commit(['README.md' => 'x']);
    $texte = static fn (string $von, string $bis): string => "* Schneller von @anna in https://github.com/anna/projekt/pull/3\n* Näheres in anna/projekt und unter (www.github.com/anna/projekt)\n\n**Full Changelog**: https://github.com/anna/projekt/compare/{$von}...{$bis}";
    $projekt->hub->release('anna/projekt', 'v1.0', ['published_at' => '2026-11-01T10:00:00Z', 'body' => $texte('v0.9', 'v1.0')]);
    $verbindung = $projekt->verbinden('', ['kind' => 'project', 'target' => 'release']);
    $alle['projekt'] = $projekt->anlegen($verbindung, [''])[''];
    $projekt->hub->release('anna/projekt', 'v1.1', ['published_at' => '2026-12-01T10:00:00Z', 'body' => $texte('v1.0', 'v1.1')]);
    $projekt->lauf($verbindung);
    echo '#JSON#', json_encode(array_map(static fn (int $id): array => array_intersect_key($projekt->voll($id), ['id' => 1, 'slug' => 1, 'status' => 1, 'current_version' => 1]), $alle));
    PHP_CODE);
$eintraege = (array) json_decode(explode('#JSON#', $anlage, 2)[1] ?? '', true);
T::check(count($eintraege) === 8, 'verbundene Downloads angelegt', $anlage);
$id = array_column($eintraege, 'id', 'slug');
$slug = array_map(static fn (array $eintrag): string => $eintrag['slug'], $eintraege);
$alpha = $eintraege['alpha']['id'] ?? 0;
$geheim = $eintraege['geheim']['id'] ?? 0;
$projekt = $eintraege['projekt']['id'] ?? 0;
$pdf = $eintraege['docs/anleitung.pdf']['id'] ?? 0;
$webPdo->exec("UPDATE cms_downloads_items SET access_level = 'logged_in' WHERE id = {$geheim}");
$blockseite('gemischt', [['card', $alpha, 'latest'], ['featured', $alpha, 'latest'], ['compact', [$alpha, $pdf, $projekt], 'latest'], ['button', $alpha, 'latest']]);
$blockseite('geschuetzt', [['card', $geheim, 'latest'], ['featured', $geheim, 'latest'], ['compact', $geheim, 'latest'], ['button', $geheim, 'latest']]);
$blockseite('feste', [['card', $alpha, '2026-12-31'], ['card', $projekt, '1.0'], ['card', $alpha, '9.9']]);
$quelle = '<a class="cms-dl__link" href="https://github.com/anna/werkzeuge">anna/werkzeuge</a>';

T::run('T453-64 Bestand nach der ersten Verbindung unverändert', static function () use ($web, $vorher, $seiten, $ohneWechsel, $eigeneVorlage, $thema, $slug, $anweisungen): void {
    T::same($vorher['seite'][1], $ohneWechsel($web->request($seiten[1])['body']), 'Einzelseite eines eigenen Links zu GitHub: dieselbe Ausgabe');
    T::same($vorher['seite'][2], $ohneWechsel($web->request($seiten[2])['body']), 'Blöcke: dieselbe Ausgabe');
    T::check(!str_contains($vorher['seite'][1] . $vorher['seite'][2], 'cms-dl__source') && str_contains($vorher['seite'][2], '>Link<') && str_contains($vorher['seite'][2], '>Neu<'), 'ohne Quelle, mit „Link“ und „Neu“');
    T::same([$vorher['zahl'][1] + 1, $vorher['zahl'][2] + 4], [$anweisungen($seiten[1]), $anweisungen($seiten[2])], 'vorher keine, danach genau eine Abfrage je Einzelseite und je Block');
    $aktiv = $thema('eigenes-theme');
    T::same($vorher['vorlage'], $eigeneVorlage('von-hand'), 'eigene Vorlagen: dieselbe Ausgabe');
    $github = $eigeneVorlage($slug['alpha']);
    T::same(['alpha', 'Ordner', 'link', 'updated', 'Aktualisiert am 01.01.2027', '2027-01-01'], [$github['title'] ?? '', $github['ext_label'] ?? '', $github['ext'] ?? '', $github['badge'] ?? '', $github['badge_label'] ?? '', $github['version'] ?? ''], 'eigene Vorlagen zeigen auch verbundene Downloads');
    $thema($aktiv);
});

T::run('Quelle, Art, Stand und Version am Eintrag', static function () use ($web, $teaser, $daten, $text, $slug, $quelle): void {
    $liste = $web->request('/downloads')['body'];
    $zeile = $teaser($liste, $slug['alpha']);
    T::check(str_contains($zeile, '<p class="cms-dl__source">Quelle: GitHub, ' . $quelle . '</p>'), 'Übersicht: Quelle als normaler Link ohne nofollow', $zeile);
    T::check(str_contains($text($zeile), 'Ordner alpha') && str_contains($text($zeile), 'Version 2027-01-01 Aktualisiert am 01.01.2027 Quelle: GitHub, anna/werkzeuge'), 'Übersicht: Art, Version und Stand', $text($zeile));
    foreach (['docs/anleitung.pdf' => 'PDF', 'docs/LIESMICH' => 'Datei', 'projekt' => 'Projekt'] as $pfad => $art) {
        $zeile = $teaser($liste, $slug[$pfad]);
        T::check(str_contains($zeile, '<span class="cms-dl__type">' . $art . '</span>') && str_contains($zeile, 'cms-dl__source'), "Übersicht: {$pfad} heißt „{$art}“", $zeile);
    }
    T::check(str_contains($teaser($liste, 'von-hand'), '>Link<') && !str_contains($teaser($liste, 'von-hand'), 'cms-dl__source'), 'eigener Link bleibt „Link“ ohne Quelle');

    $seite = $web->request('/downloads/' . $slug['alpha'])['body'];
    T::check(str_contains($seite, $quelle) && str_contains($seite, '>Aktualisiert am 01.01.2027</span>') && !str_contains($seite, '>Neu</span>') && str_contains($seite, 'cms-dl__icon--folder'), 'Einzelseite: Quelle und „Aktualisiert am“ statt „Neu“');
    T::same(['SoftwareApplication', 'https://github.com/anna/werkzeuge', '2027-01-01'], [$daten($seite)['@type'] ?? '', $daten($seite)['isBasedOn'] ?? '', $daten($seite)['dateModified'] ?? ''], 'strukturierte Daten nennen die Quelle');
    T::same('DigitalDocument', $daten($web->request('/downloads/' . $slug['docs/anleitung.pdf'])['body'])['@type'] ?? '', 'PDF ist in den strukturierten Daten ein Dokument');
    $seite = $web->request('/downloads/' . $slug['projekt'])['body'];
    T::check(str_contains($seite, 'Version 1.1') && str_contains($seite, 'Version 1.0') && str_contains($seite, 'https://github.com/anna/projekt/compare/v1.0...v1.1') && str_contains($seite, 'href="https://github.com/anna/projekt">anna/projekt</a>'), 'Projekt: beide Releases, Änderungen vollständig');

    $bloecke = $web->request('/gemischt')['body'];
    preg_match('~<article class="cms-dl cms-dl--card.*?</article>~s', $bloecke, $karte);
    preg_match('~<section class="cms-dl cms-dl--featured.*?</section>~s', $bloecke, $kasten);
    preg_match('~<ul class="cms-dl cms-dl--compact.*?</div>~s', $bloecke, $kompakt);
    T::check(str_contains($karte[0] ?? '', $quelle) && str_contains($text($karte[0] ?? ''), 'Version 2027-01-01 Aktualisiert am 01.01.2027'), 'Karte', $karte[0] ?? '');
    T::check(str_contains($kasten[0] ?? '', $quelle) && str_contains($kasten[0] ?? '', 'cms-dl__badge--updated') && !str_contains($kasten[0] ?? '', 'cms-dl__badge--new'), 'Hervorgehoben');
    T::same(3, substr_count($kompakt[0] ?? '', '<span class="cms-dl__source">'), 'Kompakt: Quelle je Zeile');
    T::same(5, substr_count($bloecke, 'cms-dl__source'), '„Schaltfläche“ bleibt ohne Quelle');
    preg_match_all('~<a class="cms-dl__link" href="https://github\.com[^>]*>~', $bloecke . $liste, $links);
    T::same([], array_values(array_filter($links[0], static fn (string $link): bool => str_contains($link, 'rel='))), 'kein Verweis auf die Quelle trägt rel');
    T::check(str_contains($karte[0] ?? '', 'rel="nofollow"'), 'der Knopf zum Download bleibt, wie er ist');
});

T::run('Quelle nur, solange der Link in das Repository führt', static function () use ($web, $webPdo, $alpha, $slug, $teaser): void {
    $webPdo->exec("UPDATE cms_downloads_versions SET external_url = 'https://github.com/anna/werkzeuge-zwei/tree/main/alpha' WHERE download_id = {$alpha}");
    $zeile = $teaser($web->request('/downloads')['body'], $slug['alpha']);
    T::check($zeile !== '' && !str_contains($zeile, 'cms-dl__source') && str_contains($zeile, '>Link<'), 'eigener Link in ein anderes Repository: keine Quelle, wieder „Link“', $zeile);
    $webPdo->exec("UPDATE cms_downloads_versions SET external_url = 'https://github.com/anna/werkzeuge/tree/main/alpha' WHERE download_id = {$alpha}");
});

T::run('T453-63, S454-18: geschützte Downloads verraten ihre Quelle nicht', static function () use ($web, $webPdo, $mitglied, $slug, $geheim, $projekt, $teaser, $daten, $quelle): void {
    $nennt = static fn (string $html): bool => preg_match('~anna/|github~i', $html) === 1;
    $inhalt = static fn (string $html): string => preg_match('~<div class="cms-dl-single">.*</div>\s*~s', $html, $treffer) === 1 ? $treffer[0] : (string) preg_replace('~.*?(<(?:article|section|ul|div) class="cms-dl )~s', '$1', $html, 1);
    foreach (['Gast' => null, 'Mitglied' => $mitglied] as $wer => $konto) {
        $darf = $konto !== null;
        $seiten = ['Übersicht' => $teaser($web->request('/downloads', $konto)['body'], $slug['geheim']), 'Einzelseite' => $inhalt($web->request('/downloads/' . $slug['geheim'], $konto)['body']), 'Blöcke' => $inhalt($web->request('/geschuetzt', $konto)['body'])];
        foreach ($seiten as $ort => $html) {
            T::check($html !== '' && str_contains($html, 'geheim') && $nennt($html) === $darf && str_contains($html, $quelle) === $darf, "{$ort} als {$wer}" . ($darf ? ': mit Quelle' : ': ohne Namen und Link'));
        }
        T::check(str_contains($seiten['Übersicht'], '>Ordner<') && str_contains($seiten['Blöcke'], 'Aktualisiert am 31.12.2026') && !str_contains($seiten['Blöcke'], '>Neu<'), "{$wer} sieht Art und Stand");
        T::same($darf ? 'https://github.com/anna/werkzeuge' : null, $daten($seiten['Einzelseite'])['isBasedOn'] ?? null, "strukturierte Daten als {$wer}");
    }
    $webPdo->exec("UPDATE cms_downloads_items SET access_level = 'roles', access_roles = '[\"redaktion\"]' WHERE id = {$geheim}");
    $seite = $web->request('/downloads/' . $slug['geheim'], $mitglied)['body'] . $web->request('/geschuetzt', $mitglied)['body'] . $teaser($web->request('/downloads', $mitglied)['body'], $slug['geheim']);
    T::check(str_contains($seite, 'cms-dl__lock') && !$nennt($seite), 'Mitglied ohne passende Rolle: ohne Namen und Link');
    $webPdo->exec("UPDATE cms_downloads_items SET access_level = 'logged_in' WHERE id = {$geheim}");

    // Release-Texte von GitHub nennen das Repository fast immer.
    $webPdo->exec("UPDATE cms_downloads_items SET access_level = 'logged_in' WHERE id = {$projekt}");
    $seite = $web->request('/downloads/' . $slug['projekt']);
    T::check($seite['status'] === 200 && !$nennt($seite['body']), 'Änderungen der Releases ohne Adresse und Namen', preg_match('~.{80}(?:anna/|github).{80}~is', $seite['body'], $stelle) === 1 ? $stelle[0] : '');
    T::check(str_contains($seite['body'], '- Schneller von @anna in …') && str_contains($seite['body'], 'Näheres in … und unter (…)'), 'der übrige Text bleibt');
    T::check(str_contains($web->request('/downloads/' . $slug['projekt'], $mitglied)['body'], 'https://github.com/anna/projekt/pull/3'), 'mit Zugriff vollständig');
    T::same([], array_filter(['github', 'anna/projekt'], static fn (string $wort): bool => $teaser($web->request('/downloads?q=' . rawurlencode($wort))['body'], $slug['projekt']) !== ''), 'auch die Suche verrät die Quelle nicht');
    $webPdo->exec("UPDATE cms_downloads_items SET access_level = 'public' WHERE id = {$projekt}");
});

T::run('T453-49 Fester Stand im Block und alter Versionslink', static function () use ($web, $text, $slug, $alpha, $projekt): void {
    preg_match_all('~<article class="cms-dl cms-dl--card.*?</article>~s', $web->request('/feste')['body'], $karten);
    T::same(2, count($karten[0]), 'ein unbekannter Stand bleibt ausgeblendet');
    T::check(str_contains($text($karten[0][0] ?? ''), 'Version 2027-01-01') && preg_match('~/download/' . $slug['alpha'] . '[?"]~', $karten[0][0] ?? '') === 1, 'früherer Stand im Block führt zum heutigen', $karten[0][0] ?? '');
    T::check(str_contains($text($karten[0][1] ?? ''), 'Version 1.0') && preg_match('~/download/' . $slug['projekt'] . '/1\.0[?"]~', $karten[0][1] ?? '') === 1, 'ein Release bleibt fest');
    $antwort = $web->request('/download/' . $slug['alpha'] . '/2026-12-31');
    T::check($antwort['status'] === 200 && str_contains($antwort['body'], 'cms-dl-external'), 'alter Versionslink führt über die Hinweisseite weiter');
    $admin = (string) $web->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $treffer = (array) (json_decode($web->request("/admin/post-editor-api?action=download_search&ids={$alpha},{$projekt}", $admin)['body'], true)['items'] ?? []);
    $auswahl = array_column($treffer, 'versions', 'id');
    $folgt = array_column($treffer, 'moving', 'id');
    T::same([true, false], [$folgt[$alpha] ?? null, $folgt[$projekt] ?? null], 'und erfährt, ob ein früherer Stand dem heutigen folgt');
    T::same([[], ['1.1', '1.0']], [$auswahl[$alpha] ?? null, $auswahl[$projekt] ?? null], 'der Block bietet Releases als feste Version an, Stände nicht');
});

T::run('T453-62 Nur Veröffentlichtes in Übersicht, Suche und Sitemap', static function () use ($web, $slug): void {
    $sitemap = implode('', array_map(static fn (string $datei): string => $web->request($datei)['body'], preg_match_all('~<loc>[^<]*(/[^/<]+\.xml)</loc>~', $web->request('/sitemap.xml')['body'], $dateien) > 0 ? $dateien[1] : []));
    $liste = $web->request('/downloads')['body'];
    $en = $web->request('/en/downloads')['body'];
    foreach (['alpha' => true, 'entwurf' => false, 'archiviert' => false, 'papierkorb' => false] as $pfad => $da) {
        $adresse = '/downloads/' . $slug[$pfad];
        $suche = $web->request('/downloads?q=' . $pfad)['body'];
        T::same([$da, $da, $da, $da, $da ? 200 : 404], [str_contains($liste, $adresse . '"'), str_contains($en, $adresse . '"'), str_contains($suche, $adresse . '"'), str_contains($sitemap, $adresse . '</loc>'), $web->request($adresse)['status']], "{$pfad}: Übersicht, englische Übersicht, Suche, Sitemap, Einzelseite");
    }
});

T::run('Mehrsprachige Ausgabe', static function () use ($web, $einfuegen, $alpha, $slug, $teaser, $text, $quelle): void {
    $einfuegen('content_translations', ['entity_type' => 'download', 'entity_id' => $alpha, 'locale' => 'en', 'title' => 'Rule checker', 'slug' => 'rule-checker', 'status' => 'published', 'created_at' => '2026-12-31 08:00:00', 'updated_at' => '2026-12-31 08:00:00']);
    $zeile = $teaser($web->request('/en/downloads')['body'], 'rule-checker');
    T::check(str_contains($text($zeile), 'Folder Rule checker') && str_contains($text($zeile), 'Updated on 2027-01-01 Source: GitHub, anna/werkzeuge') && str_contains($zeile, $quelle), 'englische Übersicht', $text($zeile));
    $seite = $web->request('/en/downloads/rule-checker')['body'];
    T::check(str_contains($seite, 'Source: GitHub, ' . $quelle) && str_contains($seite, 'Updated on 2027-01-01') && str_contains($seite, 'hreflang="de"'), 'englische Einzelseite');
    $bloecke = $text($web->request('/en/gemischt')['body']);
    T::check(str_contains($bloecke, 'Rule checker') && str_contains($bloecke, 'Source: GitHub, anna/werkzeuge') && str_contains($bloecke, 'Project') && !str_contains($bloecke, 'Quelle:'), 'englische Blöcke');
    T::check(str_contains($web->request('/downloads', null, null, ['Host: alias.example.test'])['body'], 'href="https://github.com/anna/werkzeuge"'), 'Aliasdomain lässt den Verweis auf GitHub stehen');
});

T::run('Keine Abfrage je Eintrag und keine bei GitHub', static function () use ($web, $webPdo, $anweisungen, $alpha, $pdf, $projekt, $geheim): void {
    $hub = new NachgestelltesGithub();
    $hub->einrichten($web);
    $alle = $anweisungen('/downloads');
    $block = $anweisungen('/gemischt');
    $hub->protokoll($web);
    foreach (['/downloads', '/downloads?q=alpha', '/gemischt', '/feste', '/sitemap.xml'] as $pfad) {
        T::same(200, $web->request($pfad)['status'], $pfad . ' ohne Netz');
    }
    T::same([], $hub->protokoll($web), 'kein Seitenaufruf fragt GitHub ab');
    $webPdo->exec("UPDATE cms_settings SET option_value = '' WHERE option_name = 'downloads_sources_used'");
    T::check($alle > 5 && $block > 5, 'Anweisungen gezählt', "{$alle}, {$block}");
    T::same([1, 4], [$alle - $anweisungen('/downloads'), $block - $anweisungen('/gemischt')], 'eine Abfrage für die ganze Übersicht und eine je Block, auch mit drei Downloads');
    $webPdo->exec("UPDATE cms_settings SET option_value = '1' WHERE option_name = 'downloads_sources_used'");
});

T::run('T453-63 Download-Seite ausgeschaltet: Bild und Quelle nur im Block', static function () use ($web, $webPdo, $einstellung, $alpha, $quelle, $slug): void {
    mkdir($web->dir . '/uploads/quelle', 0755, true);
    $bild = imagecreatetruecolor(300, 200);
    imagepng($bild, $web->dir . '/uploads/quelle/alpha.png');
    $webPdo->exec("UPDATE cms_downloads_items SET cover_media = '/uploads/quelle/alpha.png' WHERE id = {$alpha}");
    $einstellung(['page_enabled' => false, 'show_card_images' => true]);
    $seite = $web->request('/gemischt')['body'];
    preg_match('~<article class="cms-dl cms-dl--card.*?</article>~s', $seite, $karte);
    preg_match('~<section class="cms-dl cms-dl--featured.*?</section>~s', $seite, $kasten);
    foreach (['Karte' => $karte[0] ?? '', 'Hervorgehoben' => $kasten[0] ?? ''] as $ort => $html) {
        T::check(str_contains($html, '/uploads/quelle/alpha.png') && str_contains($html, $quelle) && !str_contains($html, '/downloads/') && str_contains($html, '/download/' . $slug['alpha']), $ort . ': Bild und Quelle, kein Link zur Einzelseite', $html);
    }
    T::same([404, 404], [$web->request('/downloads')['status'], $web->request('/downloads/' . $slug['alpha'])['status']], 'Übersicht und Einzelseite aus');
    T::check(preg_match('~anna/|github~i', (string) preg_replace('~^.*?(<(?:article|section|ul|div) class="cms-dl )~s', '$1', $web->request('/geschuetzt')['body'])) === 0, 'geschützter Block nennt die Quelle auch hier nicht');
    $einstellung(['page_enabled' => true]);
});

T::run('Ausgabe im Browser bei 390 und 1280 Pixeln', static function () use ($web, $slug): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/website.cjs', $web->base, $slug['alpha'], $web->dir . '/private'])) . ' 2>&1', $zeilen, $code);
    foreach ($zeilen as $zeile) {
        $ergebnis = json_decode($zeile, true);
        if (is_array($ergebnis) && isset($ergebnis['label'])) {
            T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) ($ergebnis['detail'] ?? ''));
        } elseif (str_starts_with($zeile, 'axe-core fehlt')) {
            T::info($zeile);
        }
    }
    T::check($code === 0 && in_array('fertig', $zeilen, true), 'Ablauf vollständig', implode("\n", array_slice($zeilen, -15)));
});

T::run('Website ohne die neuen Tabellen', static function () use ($web, $webPdo, $slug): void {
    foreach (['runs', 'releases', 'items'] as $tabelle) {
        $webPdo->exec('DROP TABLE cms_downloads_source_' . $tabelle);
    }
    $webPdo->exec('DROP TABLE cms_downloads_sources');
    foreach (['/downloads', '/en/downloads', '/downloads/' . $slug['alpha'], '/gemischt', '/geschuetzt'] as $pfad) {
        $antwort = $web->request($pfad);
        T::same([200, false], [$antwort['status'], str_contains($antwort['body'], 'cms-dl__source')], $pfad);
    }
});
preg_match_all('/^.*PHP (?:Warning|Notice|Deprecated|Fatal).*$/mi', $web->logs(), $zeilen);
T::same([], $zeilen[0], 'keine Warnungen im Protokoll');
$web->stop();
