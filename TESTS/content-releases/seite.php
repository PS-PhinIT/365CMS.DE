<?php
/** Teil von content-releases: Verwaltungsseiten, Editoren und Listen ohne JavaScript, mit Konten mit und ohne Adminrolle. */

declare(strict_types=1);

const SEITE = '/admin/content-releases';

$jar = static function (string $konto) use ($site): string {
    static $jars = [];

    return $jars[$konto] ??= $site->login($konto, $konto === LiveSite::ADMIN_USER ? LiveSite::ADMIN_PASSWORD : 'Pakete-Kennwort-7!' . $konto) ?? throw new RuntimeException("Anmeldung {$konto}");
};
$dom = static fn (array $antwort): \Dom\HTMLDocument => \Dom\HTMLDocument::createFromString($antwort['body'] ?: '<p></p>', LIBXML_NOERROR);
/** Antwort, Weiterleitungen gefolgt wie im Browser. */
$folge = static function (string $konto, array $antwort) use ($site, $jar, $dom): \Dom\HTMLDocument {
    for ($mal = 0; $mal < 4 && in_array($antwort['status'], [302, 303], true); $mal++) {
        $antwort = $site->request(explode('#', str_replace($site->base, '', $antwort['location']))[0], $jar($konto));
    }

    return $dom($antwort);
};
$hole = static fn (string $konto, string $adresse): \Dom\HTMLDocument => $folge($konto, $site->request(explode('#', $adresse)[0], $jar($konto)));
$text = static fn (?\Dom\Element $element): string => trim((string) preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', (string) preg_replace('#<(script|style)\b.*?</\1>#s', '', (string) $element?->innerHTML)))));
/** Felder eines Formulars, wie ein Browser sie ohne Eingaben abschickt. @return array<string, string> */
$werte = static function (\Dom\Element $form): array {
    $werte = [];
    foreach ($form->querySelectorAll('input, textarea, select') as $feld) {
        $name = (string) $feld->getAttribute('name');
        if ($name !== '' && !str_ends_with($name, '[]') && (!in_array($feld->getAttribute('type'), ['checkbox', 'radio'], true) || $feld->hasAttribute('checked'))) {
            $werte[$name] = match ($feld->tagName) {
                'TEXTAREA' => $feld->textContent,
                'SELECT' => (string) ($feld->querySelector('option[selected]') ?? $feld->querySelector('option'))?->getAttribute('value'),
                default => (string) $feld->getAttribute('value'),
            };
        }
    }

    return $werte;
};
/** Formular mit diesem Feld `action` abschicken und der Antwort folgen. */
$sende = static function (string $konto, \Dom\HTMLDocument $seite, string $aktion, array $eingaben = []) use ($site, $jar, $folge, $werte, $text): \Dom\HTMLDocument {
    $form = $seite->querySelector("main form input[name=\"action\"][value=\"{$aktion}\"]")?->closest('form');
    if (!T::check($form !== null, "{$konto}: Formular „{$aktion}“ ist da", mb_substr($text($seite->querySelector('main')), 0, 900))) {
        return $seite;
    }

    return $folge($konto, $site->request($form->getAttribute('action'), $jar($konto), $eingaben + $werte($form)));
};
$marke = static fn (\Dom\HTMLDocument $seite): string => (string) $seite->querySelector('main input[name="csrf_token"]')?->getAttribute('value');
$meldung = static fn (\Dom\HTMLDocument $seite): string => implode(' | ', array_map($text, iterator_to_array($seite->querySelectorAll('main .alert'))));
$eine = static fn (string $sql): string => (string) $pdo->query($sql)->fetchColumn();
$neu = static function (string $code) use ($php, &$nummer): mixed {
    $nummer += 100;

    return $php("(new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, {$nummer}); Fassung::als('admin'); {$code}");
};

T::run('Zugang', static function () use ($site, $jar, $hole, $text): void {
    foreach (['planer', LiveSite::ADMIN_USER] as $konto) {
        T::same(200, $site->request(SEITE, $jar($konto))['status'], "{$konto}: Seite offen");
    }
    foreach (['chef', 'autor', 'fremd'] as $konto) {
        T::check(in_array($site->request(SEITE, $jar($konto))['status'], [302, 303], true), "{$konto}: ohne content.releases nicht offen");
        T::check(in_array($site->request(SEITE, $jar($konto), ['action' => 'create', 'title' => 'Fremdes Paket'])['status'], [302, 303, 403], true), "{$konto}: kein Anlegen");
    }
    T::check(in_array($site->request(SEITE, null)['status'], [302, 303], true), 'ohne Anmeldung nicht offen');
    T::check(str_contains($text($hole('planer', SEITE)->querySelector('a[href$="/admin/content-releases"]')), 'Release-Pakete'), 'steht im Menü');
});

T::run('Ohne Pakete kein Wort davon', static function () use ($pdo, $hole, $neu): void {
    $id = $neu("return Fassung::inhalt('post', ['status' => 'draft'])->id;");
    $pdo->exec("UPDATE cms_settings SET option_name = 'content_releases_geparkt' WHERE option_name = 'content_releases_used'");
    foreach (["/admin/posts?action=edit&id={$id}", '/admin/posts', '/admin/pages'] as $adresse) {
        $seite = $hole(LiveSite::ADMIN_USER, $adresse);
        T::check($seite->querySelector('main') !== null && $seite->querySelector('[data-release-hint], [data-release-add], option[value="add_to_release"]') === null, "{$adresse}: unverändert");
    }
    $pdo->exec("UPDATE cms_settings SET option_name = 'content_releases_used' WHERE option_name = 'content_releases_geparkt'");
});

T::run('Anlegen, ändern, löschen', static function () use ($site, $jar, $hole, $sende, $meldung, $text, $eine, $marke): void {
    $anzahl = static fn (): int => (int) $eine('SELECT COUNT(*) FROM cms_content_releases');
    $davor = $anzahl();
    foreach ([[], ['csrf_token' => 'falsch']] as $feld) {
        $site->request(SEITE, $jar('planer'), ['action' => 'create', 'title' => 'Ohne Schlüssel'] + $feld);
    }
    T::same($davor, $anzahl(), 'ohne gültigen Schlüssel entsteht nichts');
    $seite = $sende('planer', $hole('planer', SEITE), 'create', ['title' => '   ']);
    T::same($davor, $anzahl(), 'ohne Namen entsteht nichts');
    T::check($meldung($seite) !== '', 'mit Meldung');
    $seite = $sende('planer', $hole('planer', SEITE), 'create', ['title' => 'Winter & "<b>24</b>"', 'description' => "Erste Zeile\nZweite"]);
    T::same('Winter & "24"', trim($seite->querySelector('main h1')->textContent), 'Seite des Pakets, Name maskiert, ohne Auszeichnung');
    T::check($seite->querySelector('[data-release-empty]') !== null && $seite->querySelector('[data-release-publish]') === null, 'leer: kein Knopf zum Veröffentlichen');
    $seite = $sende('planer', $seite, 'rename', ['title' => 'Winteraktion']);
    T::same('Winteraktion', $text($seite->querySelector('main h1')), 'umbenannt');
    T::same(['planer', 'draft'], [$eine("SELECT u.username FROM cms_content_releases r JOIN cms_users u ON u.id = r.created_by WHERE r.title = 'Winteraktion'"), $eine("SELECT status FROM cms_content_releases WHERE title = 'Winteraktion'")], 'Ersteller und Zustand');
    $seite = $sende('planer', $seite, 'delete');
    T::check($seite->querySelector('[data-release-create]') !== null && $anzahl() === $davor, 'gelöscht, zurück zur Liste');
    T::check(str_contains($meldung($hole('planer', SEITE . '?id=999999')), 'gibt es nicht'), 'unbekanntes Paket');
    T::same([], array_values(array_filter(array_map(static fn (string $liste): int => $hole('planer', SEITE . $liste)->querySelectorAll('main h1')->length, ['?status=failed', '?status=quatsch', '?page=99', '?status[]=x', '?id[]=1', '?add[]=x', '?add=quatsch']), static fn (int $n): bool => $n !== 1)), 'jede Adresse zeigt eine Seite');
});

T::run('Aufnehmen aus Editoren und Listen', static function () use ($site, $jar, $hole, $folge, $sende, $meldung, $text, $eine, $neu, $marke, $pdo): void {
    $admin = LiveSite::ADMIN_USER;
    [$beitrag, $zweiter, $seiteId, $eintrag, $sprache] = $neu("return [Fassung::inhalt('post', ['status' => 'draft', 'title' => 'Aus dem Editor'])->id, Fassung::inhalt('post', ['status' => 'draft', 'title' => 'Aus der Liste'])->id, Fassung::inhalt('page', ['title' => 'Verschwindet'])->id, Fassung::inhalt('content_entry', ['status' => 'draft'])->id, Fassung::inhalt('post/fr', ['status' => 'draft'])->id];");
    $verweis = $hole($admin, "/admin/posts?action=edit&id={$beitrag}")->querySelector('[data-release-add]');
    T::same("/admin/content-releases?add=post:{$beitrag}", $verweis?->getAttribute('href'), 'Verweis im Beitragseditor');
    $wahl = $hole($admin, (string) $verweis?->getAttribute('href'));
    T::check(str_contains($text($wahl->querySelector('main')), 'Aus dem Editor'), 'Wahl zeigt den Inhalt');
    $paket = $sende($admin, $wahl, 'add', ['release_id' => '0', 'title' => 'Aus Editoren', 'content_action' => 'publish']);
    $id = (int) $eine("SELECT id FROM cms_content_releases WHERE title = 'Aus Editoren'");
    T::check($id > 0 && $paket->querySelectorAll('[data-release-item]')->length === 1, 'neues Paket mit einem Inhalt', $meldung($paket));
    $editor = $hole($admin, "/admin/posts?action=edit&id={$beitrag}");
    T::check(str_contains($text($editor->querySelector('[data-release-hint]')), 'Aus Editoren') && $editor->querySelector("[data-release-hint] a[href=\"/admin/content-releases?id={$id}\"]") !== null, 'Editor verweist auf das Paket', $text($editor->querySelector('[data-release-hint]')));

    $liste = $hole($admin, '/admin/posts');
    T::check($liste->querySelector('#bulkActionPosts option[value="add_to_release"]') !== null, 'Sammelaktion bei den Beiträgen');
    $marke = (string) $liste->querySelector('#bulkFormPosts input[name="csrf_token"]')?->getAttribute('value');
    $wahl = $folge($admin, $site->request('/admin/posts', $jar($admin), ['csrf_token' => $marke, 'action' => 'bulk', 'bulk_action' => 'add_to_release', 'ids' => [$beitrag, $zweiter]]));
    T::check(str_contains($text($wahl->querySelector('main')), 'Aus der Liste') && $wahl->querySelectorAll('main li.list-group-item .text-danger')->length === 1, 'Sammelaktion führt zur Wahl; was schon in einem Paket steht, ist benannt');
    $sende($admin, $wahl, 'add', ['release_id' => (string) $id, 'content_action' => 'publish']);

    $liste = $hole($admin, '/admin/pages');
    $marke = (string) $liste->querySelector('main form input[name="bulk_action"], main form select[name="bulk_action"]')?->closest('form')->querySelector('input[name="csrf_token"]')?->getAttribute('value');
    $wahl = $folge($admin, $site->request('/admin/pages', $jar($admin), ['csrf_token' => $marke, 'action' => 'bulk', 'bulk_action' => 'add_to_release', 'ids' => [$seiteId], 'bulk_ids' => (string) $seiteId]));
    $sende($admin, $wahl, 'add', ['release_id' => (string) $id, 'content_action' => 'unpublish']);

    $liste = $hole($admin, '/admin/content-entries?type=notiz');
    $knopf = $liste->querySelector('button[value="add_to_release"]');
    if (T::check($knopf !== null, 'Knopf in der Liste der Einträge')) {
        $form = $knopf->closest('form');
        $wahl = $folge($admin, $site->request($form->getAttribute('action'), $jar($admin), ['csrf_token' => $form->querySelector('input[name="csrf_token"]')->getAttribute('value'), 'action' => 'bulk', 'type' => 'notiz', 'bulk_action' => 'add_to_release', 'ids' => [$eintrag]]));
        $sende($admin, $wahl, 'add', ['release_id' => (string) $id, 'content_action' => 'publish']);
    }
    $verweis = $hole($admin, "/admin/translations?action=edit&type=post&id={$sprache}&locale=fr")->querySelector('[data-release-add]');
    T::same("/admin/content-releases?add=post:{$sprache}:fr", $verweis?->getAttribute('href'), 'Verweis in der Übersetzung');
    $paket = $sende($admin, $hole($admin, (string) $verweis?->getAttribute('href')), 'add', ['release_id' => (string) $id, 'content_action' => 'publish']);
    T::same(5, $paket->querySelectorAll('[data-release-item]')->length, 'fünf Inhalte', $text($paket->querySelector('main')));

    $leer = (int) $eine('SELECT COUNT(*) FROM cms_content_releases');
    $wahl = $hole($admin, SEITE . "?add=post:{$beitrag}");
    T::check($wahl->querySelector('[data-release-add-form]') === null, 'nur Gesperrtes: kein Formular');
    $antwort = $folge($admin, $site->request(SEITE, $jar($admin), ['csrf_token' => $paket->querySelector('main input[name="csrf_token"]')->getAttribute('value'), 'action' => 'add', 'add' => "post:{$beitrag}", 'release_id' => '0', 'title' => 'Bleibt leer', 'content_action' => 'publish']));
    T::same([$leer, true], [(int) $eine('SELECT COUNT(*) FROM cms_content_releases'), $meldung($antwort) !== ''], 'scheitert die Aufnahme, bleibt kein leeres Paket zurück');
});

T::run('Prüfen und veröffentlichen', static function () use ($site, $jar, $hole, $sende, $meldung, $text, $eine, $neu, $pdo): void {
    $admin = LiveSite::ADMIN_USER;
    $id = (int) $eine("SELECT id FROM cms_content_releases WHERE title = 'Aus Editoren'");
    $fremd = $hole('planer', SEITE . "?id={$id}");
    T::check($fremd->querySelector('[data-release-check="blocked"]') !== null && $fremd->querySelectorAll('[data-release-block]')->length > 0 && $fremd->querySelector('[data-release-publish]') === null, 'ohne Recht an den Inhalten: Gründe statt Knopf');
    T::same(['/admin/content-entries'], array_map(static fn (\Dom\Element $a): string => strtok((string) $a->getAttribute('href'), '?'), iterator_to_array($fremd->querySelectorAll('[data-release-item] a'))), 'Verweise nur auf Editoren, die das Konto öffnen darf');
    $site->grant('planung', 'content.review', true);
    $ziele = array_map(static fn (\Dom\Element $a): string => (string) $a->getAttribute('href'), iterator_to_array($hole('planer', SEITE . "?id={$id}")->querySelectorAll('[data-release-item] a')));
    // Den fremden Eintrag darf das Konto nicht bearbeiten; die Liste der Einträge sagt es.
    T::same([200, 200, 200, 303, 200], array_map(static fn (string $ziel): int => $site->request($ziel, $jar('planer'))['status'], $ziele), 'mit content.review führen Beiträge, Seiten und Übersetzungen auf die Arbeitsseite');
    $vorher = $eine("SELECT CONCAT(attempts, status, updated_at) FROM cms_content_releases WHERE id = {$id}");
    $seite = $hole($admin, SEITE . "?id={$id}");
    T::same($vorher, $eine("SELECT CONCAT(attempts, status, updated_at) FROM cms_content_releases WHERE id = {$id}"), 'Ansehen ändert nichts');
    T::check($seite->querySelector('[data-release-check="ok"]') !== null, 'alles bereit', $meldung($seite) . $text($seite->querySelector('main table')));
    // Inzwischen nimmt jemand einen Inhalt heraus: Die alte Seite veröffentlicht nicht.
    $eintrag = (int) $eine("SELECT MIN(id) FROM cms_content_release_items WHERE release_id = {$id}");
    $neuer = $sende($admin, $hole($admin, SEITE . "?id={$id}"), 'remove', ['items' => [(string) $eintrag]]);
    T::same(4, $neuer->querySelectorAll('[data-release-item]')->length, 'ein Inhalt entfernt');
    T::check(str_contains($meldung($sende($admin, $seite, 'publish')), 'geändert') && $eine("SELECT status FROM cms_content_releases WHERE id = {$id}") === 'draft', 'veralteter Stand: abgelehnt');
    $site->request(SEITE, $jar($admin), ['action' => 'publish', 'release_id' => (string) $id, 'seen' => 'x']);
    T::same('draft', $eine("SELECT status FROM cms_content_releases WHERE id = {$id}"), 'ohne Schlüssel: nichts');
    $fertig = $sende($admin, $neuer, 'publish');
    T::check($fertig->querySelector('[data-release-status="published"]') !== null, 'veröffentlicht', $meldung($fertig));
    T::same(['published', 1], [$eine("SELECT status FROM cms_content_releases WHERE id = {$id}"), (int) $eine("SELECT COUNT(DISTINCT updated_at) FROM cms_posts WHERE title = 'Aus der Liste' AND status = 'published'")], 'Inhalt öffentlich');
    T::same('draft', $eine("SELECT status FROM cms_pages WHERE title = 'Verschwindet' ORDER BY id DESC LIMIT 1"), 'Seite zurückgezogen');
    $slug = $eine("SELECT slug FROM cms_posts WHERE title = 'Aus der Liste' ORDER BY id DESC LIMIT 1");
    T::same([200, 404], [$site->request('/blog/' . $slug, null)['status'], $site->request('/' . $eine("SELECT slug FROM cms_pages WHERE title = 'Verschwindet' ORDER BY id DESC LIMIT 1"), null)['status']], 'öffentlich erreichbar und verschwunden');
    T::same(['revert'], array_map(static fn (\Dom\Element $knopf): string => (string) $knopf->closest('form')?->querySelector('input[name="action"]')?->getAttribute('value'), iterator_to_array($fertig->querySelectorAll('main button[type="submit"]'))), 'ein veröffentlichtes Paket lässt sich nur noch zurücknehmen');
    T::check($hole($admin, SEITE . '?status=published')->querySelector("[data-release=\"{$id}\"]") !== null && $hole($admin, SEITE . '?status=draft')->querySelector("[data-release=\"{$id}\"]") === null, 'Filter der Liste');

    // Ein Inhalt ändert sich, während die Seite offen ist: Erst kommt der neue Stand, auch bei einer Arbeitsfassung.
    [$offenesPaket, $entwurf, $seitenId] = $neu("\$a = Fassung::inhalt('post', ['status' => 'draft']); \$b = Pakete::fassung(Fassung::inhalt('page'), 'Gesehen'); return [Pakete::paket([\$a, \$b], 'publish', 'Offene Seite'), \$a->id, \$b->id];");
    foreach (["UPDATE cms_posts SET title = 'Nie gesehen' WHERE id = {$entwurf}", "UPDATE cms_content_drafts SET fields_json = REPLACE(fields_json, 'Gesehen', 'Nie gesehen') WHERE entity_type = 'page' AND entity_id = {$seitenId}"] as $aendern) {
        foreach (['publish' => [], 'schedule' => ['date' => date('Y-m-d', time() + 86400), 'time' => '12:00']] as $aktion => $eingaben) {
            $seite = $hole($admin, SEITE . "?id={$offenesPaket}");
            $pdo->exec($aendern);
            T::check(str_contains($meldung($sende($admin, $seite, $aktion, $eingaben)), 'inzwischen geändert') && $eine("SELECT status FROM cms_content_releases WHERE id = {$offenesPaket}") === 'draft', "{$aktion}: Inhalt nach dem Öffnen geändert, zuerst zeigen");
            $pdo->exec("UPDATE cms_posts SET title = 'Vorher' WHERE id = {$entwurf}");
            $pdo->exec("UPDATE cms_content_drafts SET fields_json = REPLACE(fields_json, 'Nie gesehen', 'Gesehen') WHERE entity_type = 'page' AND entity_id = {$seitenId}");
        }
    }

    $fehl = (int) $neu("\$id = Pakete::paket([Fassung::inhalt('post', ['status' => 'draft'])], 'publish', 'Gescheitert'); Fassung::db()->execute(\"UPDATE cms_content_releases SET status = 'failed', last_error = 'Der Grund von damals.' WHERE id = ?\", [\$id]); Fassung::db()->execute('UPDATE cms_content_release_items SET open_key = NULL WHERE release_id = ?', [\$id]); return \$id;");
    $seite = $hole($admin, SEITE . "?id={$fehl}");
    T::check(str_contains($meldung($seite), 'Der Grund von damals.') && $seite->querySelector('[data-release-publish]') === null, 'fehlgeschlagen: Grund, kein Veröffentlichen');
    $seite = $sende($admin, $seite, 'reopen');
    T::check($seite->querySelector('[data-release-status="draft"]') !== null && $seite->querySelector('[data-release-publish]') !== null, 'wieder geöffnet und bereit', $meldung($seite));
});

T::run('Editor lehnt ab und nennt das Paket', static function () use ($site, $jar, $hole, $folge, $werte, $meldung, $neu, $eine): void {
    $admin = LiveSite::ADMIN_USER;
    $beitrag = $neu("\$key = Fassung::inhalt('post', ['status' => 'draft', 'title' => 'Gehalten']); Pakete::paket([\$key], 'publish', 'Sommerpaket'); return \$key->id;");
    $editor = $hole($admin, "/admin/posts?action=edit&id={$beitrag}");
    $form = $editor->querySelector('form#postForm, form[data-post-editor], main form input[name="title"]');
    $form = $form?->tagName === 'FORM' ? $form : $form?->closest('form');
    if (T::check($form !== null, 'Formular des Editors')) {
        $antwort = $folge($admin, $site->request('/admin/posts', $jar($admin), ['status' => 'published', 'publish_intent' => 'publish', 'action' => 'save', 'id' => (string) $beitrag] + $werte($form)));
        T::check(str_contains($meldung($antwort), 'Sommerpaket'), 'Meldung nennt das Paket', $meldung($antwort));
    }
    T::same('draft', $eine("SELECT status FROM cms_posts WHERE id = {$beitrag}"), 'bleibt Entwurf');
});

T::run('Zeitplan auf der Seite und im Redaktionskalender', static function () use ($site, $jar, $hole, $sende, $meldung, $text, $eine, $neu, $pdo): void {
    $admin = LiveSite::ADMIN_USER;
    $leer = (int) $neu("return Pakete::paket([], 'publish', 'Leer');");
    T::same(null, $hole($admin, SEITE . "?id={$leer}")->querySelector('[data-release-schedule]'), 'ohne Inhalte kein Zeitplan');
    $id = (int) $neu("return Pakete::paket([Fassung::inhalt('post', ['status' => 'draft', 'published_at' => null])], 'publish', 'Termin <b>1</b>');");
    $seite = $hole($admin, SEITE . "?id={$id}");
    T::check(str_contains($text($seite->querySelector('[data-release-schedule]')), 'beim nächsten freien Cron-Lauf nach diesem Zeitpunkt'), 'Hinweis auf den Cron');
    $morgen = date('Y-m-d', time() + 86400);
    $antwort = $sende($admin, $seite, 'schedule', ['date' => '2020-01-01', 'time' => '10:00']);
    T::check(str_contains($meldung($antwort), 'Vergangenheit') && $eine("SELECT status FROM cms_content_releases WHERE id = {$id}") === 'draft', 'Vergangenheit abgelehnt', $meldung($antwort));
    $antwort = $sende($admin, $antwort, 'schedule', ['date' => $morgen, 'time' => '10:00', 'seen' => 'x']);
    T::check(str_contains($meldung($antwort), 'geändert') && $eine("SELECT status FROM cms_content_releases WHERE id = {$id}") === 'draft', 'veralteter Stand abgelehnt', $meldung($antwort));
    $site->request(SEITE, $jar($admin), ['action' => 'schedule', 'release_id' => (string) $id, 'date' => $morgen, 'time' => '10:00']);
    T::same('draft', $eine("SELECT status FROM cms_content_releases WHERE id = {$id}"), 'ohne Schlüssel: nichts');
    $seite = $sende($admin, $hole($admin, SEITE . "?id={$id}"), 'schedule', ['date' => $morgen, 'time' => '10:00']);
    $beitrag = (int) $eine("SELECT content_id FROM cms_content_release_items WHERE release_id = {$id}");
    $hinweis = static fn (): string => $text($hole($admin, "/admin/posts?action=edit&id={$beitrag}")->querySelector('[data-release-hint]'));
    T::check(str_contains($hinweis(), 'neu geplant werden'), 'Editor sagt, was eine Änderung bedeutet', $hinweis());
    T::check($seite->querySelector('[data-release-status="scheduled"]') !== null && str_contains($text($seite->querySelector('main')), date('d.m.Y', strtotime($morgen)) . ' 10:00'), 'geplant, mit Termin', $meldung($seite));
    T::same([$morgen, '10:00'], [$seite->querySelector('#releaseDate')?->getAttribute('value'), $seite->querySelector('#releaseTime')?->getAttribute('value')], 'Termin steht im Formular');
    T::check($seite->querySelector('input[name="items[]"]') === null && $seite->querySelector('[data-release-publish]') !== null, 'Auswahl gesperrt, Veröffentlichen von Hand möglich');
    T::check(str_contains($text($hole($admin, SEITE)->querySelector("[data-release=\"{$id}\"]")), date('d.m.Y', strtotime($morgen))), 'Termin in der Liste');

    $kalender = static function (string $konto, string $filter = '') use ($site, $jar, $morgen): array {
        $antwort = $site->request('/admin/editorial-calendar-api?action=events&start=' . date('Y-m-d', strtotime($morgen . ' -2 days')) . '&end=' . date('Y-m-d', strtotime($morgen . ' +2 days')) . $filter, $jar($konto));
        $daten = json_decode($antwort['body'], true);
        $liste = $daten['events'] ?? $daten['data']['events'] ?? null;
        T::check(is_array($liste), "{$konto}: Kalender antwortet", mb_substr($antwort['status'] . $antwort['body'], 0, 400));

        return array_values(array_filter($liste ?? [], static fn (array $eintrag): bool => $eintrag['type'] === 'release'));
    };
    $eintraege = $kalender($admin);
    T::same([["release-{$id}", 'Termin 1', $morgen, '10:00', false, SEITE . "?id={$id}"]], array_map(static fn (array $e): array => [$e['uid'], $e['title'], $e['date'], $e['time'], $e['movable'], str_replace($site->base, '', $e['edit_url'])], $eintraege), 'im Redaktionskalender, nicht verschiebbar');
    T::same([], $kalender($admin, '&type=post'), 'ein Filter für Inhalte blendet Pakete aus');
    T::check($hole($admin, '/admin/editorial-calendar')->querySelector('.cms-ecal__legend-item .ti-packages') !== null, 'Legende');

    $seite = $sende($admin, $seite, 'schedule', ['date' => $morgen, 'time' => '11:15']);
    T::check(str_ends_with($eine("SELECT scheduled_at FROM cms_content_releases WHERE id = {$id}"), '11:15:00'), 'Termin geändert', $meldung($seite));
    $seite = $sende($admin, $seite, 'unschedule');
    T::check($seite->querySelector('[data-release-status="draft"]') !== null, 'Termin aufgehoben', $meldung($seite));
    T::check($hinweis() !== '' && !str_contains($hinweis(), 'neu geplant'), 'ohne Termin nicht mehr', $hinweis());
    T::same([], $kalender($admin), 'nicht mehr im Kalender');
});

T::run('Rücknahme auf der Seite', static function () use ($site, $jar, $hole, $sende, $meldung, $text, $eine, $neu, $pdo): void {
    $admin = LiveSite::ADMIN_USER;
    [$id, $beitrag] = $neu("\$key = Pakete::fassung(Fassung::inhalt('post'), 'Neuer Stand'); \$id = Pakete::paket([\$key]); Pakete::veroeffentliche(\$id); return [\$id, \$key->id];");
    $seite = $hole($admin, SEITE . "?id={$id}");
    T::same('ok', $seite->querySelector('[data-release-revert]')?->getAttribute('data-release-revert'), 'Rücknahme angeboten');
    $site->request(SEITE, $jar($admin), ['action' => 'revert', 'release_id' => (string) $id]);
    T::same('published', $eine("SELECT status FROM cms_content_releases WHERE id = {$id}"), 'ohne Schlüssel: nichts');
    $pdo->exec("UPDATE cms_posts SET title = 'Von Hand' WHERE id = {$beitrag}");
    $gesperrt = $hole($admin, SEITE . "?id={$id}");
    T::check($gesperrt->querySelector('[data-release-revert="blocked"]') !== null && $gesperrt->querySelector('input[value="revert"]') === null && str_contains($text($gesperrt->querySelector('[data-release-item]')), 'Seit dem Paket geändert'), 'geändert: Grund statt Knopf');
    $antwort = $sende($admin, $seite, 'revert');
    T::check(str_contains($meldung($antwort), 'Nichts wurde geändert') && $eine("SELECT title FROM cms_posts WHERE id = {$beitrag}") === 'Von Hand', 'alte Seite: abgelehnt', $meldung($antwort));
    $pdo->exec("UPDATE cms_posts SET title = 'Neuer Stand' WHERE id = {$beitrag}");
    $seite = $sende($admin, $hole($admin, SEITE . "?id={$id}"), 'revert');
    T::check($seite->querySelector('[data-release-status="reverted"]') !== null && str_contains($text($seite->querySelector('main')), 'zurückgenommen am'), 'zurückgenommen', $meldung($seite));
    T::same([0, '1'], [$seite->querySelectorAll('main button[type="submit"]')->length, $eine("SELECT COUNT(*) FROM cms_content_drafts WHERE entity_type = 'post' AND entity_id = {$beitrag} AND fields_json LIKE '%Neuer Stand%'")], 'keine Knöpfe mehr, Text als Arbeitsfassung');
    T::check($hole($admin, SEITE . '?status=reverted')->querySelector("[data-release=\"{$id}\"]") !== null, 'Filter der Liste');

    $pdo->exec("UPDATE cms_content_releases SET status = 'published', published_at = NOW() - INTERVAL 31 DAY WHERE id = {$id}");
    T::same('expired', $hole($admin, SEITE . "?id={$id}")->querySelector('[data-release-revert]')?->getAttribute('data-release-revert'), 'nach der Frist nur der Hinweis');
    $pdo->exec("UPDATE cms_content_releases SET announce_attempts = 6 WHERE id = {$id}");
    $pdo->exec("UPDATE cms_content_release_items SET announced_at = NULL WHERE release_id = {$id}");
    $seite = $hole($admin, SEITE . "?id={$id}");
    T::check(str_contains($text($seite->querySelector('[data-release-steps]')), 'mehrmals gescheitert'), 'aufgegebene Folgeaktionen genannt');
    $seite = $sende($admin, $seite, 'retry');
    T::check($seite->querySelector('[data-release-steps]') === null && $eine("SELECT COUNT(*) FROM cms_content_release_items WHERE release_id = {$id} AND announced_at IS NULL") === '0', 'erneut versucht und erledigt', $meldung($seite));
});
