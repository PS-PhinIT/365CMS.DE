<?php
/** Teil von list-views: die Listen wie im Browser ohne JavaScript bedienen. */

declare(strict_types=1);

$lade = static function (string $konto, string $adresse) use ($site, $jar): \Dom\HTMLDocument {
    $antwort = $site->request(explode('#', $adresse)[0], $jar($konto));
    for ($mal = 0; $mal < 3 && in_array($antwort['status'], [302, 303], true); $mal++) {
        $antwort = $site->request(explode('#', str_replace($site->base, '', $antwort['location']))[0], $jar($konto));
    }

    return \Dom\HTMLDocument::createFromString($antwort['body'] ?: '<p></p>', LIBXML_NOERROR);
};
$text = static fn (?\Dom\Element $element): string => trim((string) preg_replace('/\s+/u', ' ', (string) $element?->textContent));
/** Tabelle der Liste: die erste nach dem Bereich „Ansichten“. */
$tabelle = static fn (\Dom\HTMLDocument $seite): ?\Dom\Element => $seite->querySelector('#listViews')?->parentElement->querySelector('#listViews ~ * table, #listViews ~ table');
$koepfe = static fn (\Dom\HTMLDocument $seite): array => array_map($text, iterator_to_array($tabelle($seite)?->querySelectorAll('thead th') ?? []));
/** Nummern der Zeilen in ihrer Folge. */
$nummern = static function (\Dom\HTMLDocument $seite) use ($tabelle): array {
    $aus = [];
    foreach ($tabelle($seite)?->querySelectorAll('tbody tr') ?? [] as $zeile) {
        $aus[] = (int) ($zeile->querySelector('input[name="ids[]"], input[name="invoice_id"]')?->getAttribute('value') ?? 0);
    }

    return $aus;
};
/** Formular eines Knopfs abschicken wie ein Browser ohne JavaScript. */
$druecke = static function (string $konto, \Dom\HTMLDocument $seite, string|Closure $auswahl, array $eingaben = [], array $ohne = []) use ($site, $jar): array {
    $knopf = $auswahl instanceof Closure ? $auswahl($seite) : $seite->querySelector($auswahl);
    if (!T::check($knopf !== null, 'Knopf ist da: ' . ($auswahl instanceof Closure ? json_encode(array_slice(new ReflectionFunction($auswahl)->getStaticVariables(), 0, 2)) : $auswahl))) {
        return ['status' => 0, 'body' => '', 'location' => ''];
    }
    $form = $knopf->closest('form');
    $werte = $knopf->hasAttribute('name') ? [$knopf->getAttribute('name') => (string) $knopf->getAttribute('value')] : [];
    $felder = iterator_to_array($form->querySelectorAll('input, textarea, select'));
    if ($form->id !== '') {
        array_push($felder, ...$seite->querySelectorAll('[form="' . $form->id . '"]:is(input, select)'));
    }
    foreach ($felder as $feld) {
        $name = (string) $feld->getAttribute('name');
        if ($name === '' || in_array($name, $ohne, true) || (in_array($feld->getAttribute('type'), ['checkbox', 'radio'], true) && !$feld->hasAttribute('checked'))) {
            continue;
        }
        $wert = $feld->tagName === 'SELECT' ? (string) ($feld->querySelector('option[selected]') ?? $feld->querySelector('option'))?->getAttribute('value') : (string) $feld->getAttribute('value');
        if (str_ends_with($name, '[]')) {
            $werte[substr($name, 0, -2)][] = $wert;
        } else {
            $werte[$name] = $wert;
        }
    }
    $werte = $eingaben + $werte;
    $ziel = $form->getAttribute('action') ?: '/';

    return strtolower((string) $form->getAttribute('method')) === 'post'
        ? $site->request($ziel, $jar($konto), $werte)
        : $site->request($ziel . '?' . http_build_query($werte), $jar($konto)) + ['adresse' => $ziel . '?' . http_build_query($werte)];
};
/** Knopf „Absenden“ des Formulars einer Aktion, auf Wunsch für eine bestimmte Ansicht. */
$knopf = static fn (string $aktion, int $ansicht = 0): Closure => static function (\Dom\HTMLDocument $seite) use ($aktion, $ansicht): ?\Dom\Element {
    foreach ($seite->querySelectorAll('#listViews form') as $form) {
        if ($form->querySelector('input[name="action"]')?->getAttribute('value') === $aktion && ($ansicht === 0 || $form->querySelector('input[name="view"]')?->getAttribute('value') === (string) $ansicht)) {
            return $form->querySelector('button[type="submit"]:not([name="reset"])');
        }
    }

    return null;
};
$meldung = static fn (\Dom\HTMLDocument $seite): string => $text($seite->querySelector('#listViews .alert'));
$pfad = static fn (array $antwort): string => explode('#', str_replace($site->base, '', $antwort['location']))[0];
$neueste = static fn (string $konto = ''): int => (int) $pdo->query('SELECT MAX(id) FROM cms_admin_list_views')->fetchColumn();

T::run('T454-10: Ohne Ansicht Spalten und Reihenfolge wie 4.5.3', static function () use ($lade, $koepfe, $nummern, $tabelle, $pdo): void {
    $immer = ['posts' => [['', 'Titel'], ['Aktionen']], 'pages' => [['', 'Titel'], ['Aktionen']], 'content-entries:notiz' => [['Auswahl', 'Titel'], []], 'users' => [['', 'Benutzer'], ['Aktionen']],
        'comments' => [['', 'Autor', 'Kommentar'], ['Aktionen']], 'orders' => [['', 'Bestellung'], ['Aktionen']], 'invoices' => [['Nummer'], ['Aktionen']]];
    $folge = ['posts' => 'posts ORDER BY created_at DESC, id DESC LIMIT 50', 'pages' => 'pages ORDER BY created_at DESC, id DESC LIMIT 50', 'content-entries:notiz' => 'content_entries ORDER BY updated_at DESC, id DESC LIMIT 50',
        'users' => 'users ORDER BY created_at DESC, id DESC LIMIT 25', 'comments' => 'comments ORDER BY post_date DESC, id DESC LIMIT 50', 'orders' => 'orders ORDER BY created_at DESC, id DESC LIMIT 50', 'invoices' => 'invoices ORDER BY issued_at DESC, id DESC LIMIT 50'];
    foreach (LISTEN as $liste => [$adresse, $spalten]) {
        $seite = $lade('admin', $adresse);
        T::same([...$immer[$liste][0], ...array_values($spalten), ...$immer[$liste][1]], $koepfe($seite), "{$liste}: Spalten");
        $soll = array_map(intval(...), $pdo->query("SELECT id FROM cms_{$folge[$liste]}")->fetchAll(PDO::FETCH_COLUMN));
        T::same($soll, $nummern($seite), "{$liste}: Reihenfolge und Seitengröße");
        $aktiv = $tabelle($seite)?->querySelectorAll('th[aria-sort]') ?? [];
        T::check(count($aktiv) <= 1, "{$liste}: höchstens ein Kopf nennt die Sortierung");
        T::same(null, $seite->querySelector('#listViews .alert, #listViews .list-views__changed'), "{$liste}: kein Hinweis");
    }
    // Autor nur bei mehreren Autoren auf der Seite, wie bisher.
    $pdo->exec('UPDATE cms_pages SET author_id = 1');
    T::check(!in_array('Autor', $koepfe($lade('admin', '/admin/pages')), true), 'Seiten: ein Autor, keine Spalte');
    T::check(in_array('Autor', $koepfe($lade('admin', '/admin/pages?cols=author')), true), 'Seiten: gewählt erscheint sie trotzdem');
});

T::run('Hinter der letzten Seite steht die letzte', static function () use ($lade, $nummern): void {
    foreach (LISTEN as $liste => [$adresse]) {
        $seiten = array_map(static fn (string $seite): array => $nummern($lade('admin', $adresse . (str_contains($adresse, '?') ? '&' : '?') . 'page=' . $seite)), [$liste === 'users' ? '5' : '3', '99999', '99999999999999999999']);
        T::check($seiten[0] !== [] && $seiten[0] === $seiten[1] && $seiten[0] === $seiten[2], "{$liste}: gleiche Zeilen", json_encode($seiten));
    }
});

T::run('Sortieren über Kopf und Auswahl', static function () use ($lade, $nummern, $tabelle, $druecke, $text, $pdo): void {
    $seite = $lade('admin', '/admin/posts?status=draft');
    $link = $tabelle($seite)->querySelector('th a');
    T::same('/admin/posts?status=draft&sort=title', $link?->getAttribute('href'), 'Titel: aufsteigend, Filter bleibt');
    $seite = $lade('admin', (string) $link?->getAttribute('href'));
    T::same(['ascending', '/admin/posts?status=draft&sort=-title'], [$tabelle($seite)->querySelector('th[aria-sort]')?->getAttribute('aria-sort'), $tabelle($seite)->querySelector('th a')?->getAttribute('href')], 'danach absteigend');
    T::same(array_map(intval(...), $pdo->query("SELECT id FROM cms_posts WHERE status = 'draft' ORDER BY title, id LIMIT 50")->fetchAll(PDO::FETCH_COLUMN)), $nummern($seite), 'Reihenfolge nach Titel');
    $antwort = $druecke('admin', $seite, '#listViews form[method="get"] button', ['sort' => '-updated']);
    T::same([200, '/admin/posts?sort=-updated&status=draft'], [$antwort['status'], $antwort['adresse']], 'Auswahl behält den Filter');
    $seite = $lade('admin', '/admin/orders?sort=amount&assignments_page=1');
    T::same('ascending', $tabelle($seite)->querySelector('th[aria-sort]')?->getAttribute('aria-sort'), 'Bestellungen nach Betrag');
    T::check(str_contains($text($seite->querySelector('#listViews')), 'Betrag, niedrigste zuerst'), 'Name der Sortierung');
});

T::run('T454-15: Ansicht anlegen, ändern, umbenennen, teilen und löschen', static function () use ($lade, $druecke, $knopf, $meldung, $pfad, $neueste, $text, $koepfe, $nummern, $tabelle, $pdo): void {
    $antwort = $druecke('admin', $lade('admin', '/admin/posts?status=draft&category=71&sort=title'), $knopf('columns'), ['cols' => ['status', 'author']]);
    T::same([303, '/admin/posts?status=draft&category=71&sort=title&cols=status%2Cauthor'], [$antwort['status'], $pfad($antwort)], 'Spalten gewählt');
    $seite = $lade('admin', $pfad($antwort));
    T::same(['', 'Titel', 'Status', 'Autor', 'Aktionen'], $koepfe($seite), 'nur gewählte Spalten, feste Folge');

    $antwort = $druecke('admin', $seite, $knopf('save'), ['name' => 'Entwürfe & <b>Erste</b>']);
    $id = $neueste();
    T::same([303, "/admin/posts?view={$id}"], [$antwort['status'], $pfad($antwort)], 'gespeichert, Liste zeigt die Ansicht');
    $seite = $lade('admin', $pfad($antwort));
    T::same(['Ansicht „Entwürfe & <b>Erste</b>“ gespeichert.', 'Ansichten: Entwürfe & <b>Erste</b>'], [$meldung($seite), $text($seite->querySelector('#listViews summary'))], 'Meldung und Name als Text');
    T::same(['', 'Titel', 'Status', 'Autor', 'Aktionen'], $koepfe($seite), 'Spalten der Ansicht');
    $soll = array_map(intval(...), $pdo->query("SELECT id FROM cms_posts WHERE status = 'draft' AND category_id = 71 ORDER BY title, id LIMIT 50")->fetchAll(PDO::FETCH_COLUMN));
    T::same($soll, $nummern($seite), 'Filter und Reihenfolge der Ansicht');
    T::same(null, $seite->querySelector('.list-views__changed'), 'noch nicht geändert');

    // Ein leerer Wert neben der Ansicht heißt „alle“; die Filterleiste schickt ihn mit.
    $antwort = $druecke('admin', $seite, '#postsFilterForm button[type="submit"]', ['status' => '']);
    $seite = $lade('admin', $antwort['adresse']);
    T::same((int) $pdo->query("SELECT COUNT(*) FROM cms_posts WHERE category_id = 71 AND status <> 'trash'")->fetchColumn(), (int) $seite->querySelector('[data-list-pagination]')?->getAttribute('data-total'), 'Filter der Ansicht abgewählt');
    T::same('Geändert', $text($seite->querySelector('.list-views__changed')), 'als geändert gekennzeichnet');
    $weiter = (string) $seite->querySelector('a[rel="next"]')?->getAttribute('href');
    T::same("/admin/posts?view={$id}&status=&page=2", $weiter, 'Seitenwechsel behält Ansicht und Abweichung');
    $gesamt = [...$nummern($seite), ...$nummern($lade('admin', $weiter))];
    T::same([60, 60], [count($gesamt), count(array_unique($gesamt))], 'beide Seiten zusammen vollständig');
    T::same("/admin/posts?view={$id}", $seite->querySelector('.list-views__changed ~ a')?->getAttribute('href'), 'Zurücksetzen');
    $antwort = $druecke('admin', $seite, $knopf('update', $id));
    T::same("/admin/posts?view={$id}", $pfad($antwort), 'Änderungen gespeichert');
    T::same(['category' => '71'], json_decode((string) $pdo->query("SELECT state_json FROM cms_admin_list_views WHERE id = {$id}")->fetchColumn(), true)['filters'], 'neuer Inhalt');

    $seite = $lade('admin', "/admin/posts?view={$id}&views=manage");
    $antwort = $druecke('admin', $seite, $knopf('rename', $id), ['name' => 'Kategorie Erste']);
    T::same("/admin/posts?view={$id}&views=manage", $pfad($antwort), 'zurück zur Verwaltung');
    $seite = $lade('admin', $pfad($antwort));
    T::same(['Ansicht umbenannt.', 'Kategorie Erste'], [$meldung($seite), $seite->querySelector("#listViewName-{$id}")?->getAttribute('value')], 'umbenannt');
    $druecke('admin', $seite, $knopf('share', $id));
    $fremd = $lade('bernd', "/admin/posts?view={$id}");
    T::check(str_contains($text($fremd->querySelector('#listViews')), 'Geteilte Ansichten Kategorie Erste'), 'der zweite Administrator sieht sie');
    T::same(['', 'Titel', 'Status', 'Autor', 'Aktionen'], $koepfe($fremd), 'und öffnet sie');
    T::same([null, null], [$knopf('rename', $id)($lade('bernd', '/admin/posts?views=manage')), $knopf('update', $id)($lade('bernd', "/admin/posts?view={$id}&status=draft"))], 'ändern darf er sie nicht');
    $druecke('admin', $lade('admin', '/admin/posts?views=manage'), $knopf('unshare', $id));
    T::check(str_contains($meldung($lade('bernd', "/admin/posts?view={$id}")), 'Diese Ansicht gibt es nicht.'), 'nicht mehr geteilt: Hinweis statt Fehler');

    $druecke('admin', $lade('admin', '/admin/posts?views=manage'), $knopf('default', $id));
    T::same(['', 'Titel', 'Status', 'Autor', 'Aktionen'], $koepfe($lade('admin', '/admin/posts')), 'öffnet zuerst');
    $seite = $lade('admin', '/admin/posts?view=0');
    T::same([50, 7], [count($nummern($seite)), count($koepfe($seite)) - 1], '„Alle (Standard)“ bleibt erreichbar');
    T::same('/admin/posts?view=0&sort=title', $tabelle($seite)->querySelector('th a')?->getAttribute('href'), 'Links bleiben bei der Vorgabe');
    T::same((int) $pdo->query("SELECT COUNT(*) FROM cms_posts WHERE status = 'draft'")->fetchColumn(), (int) $lade('admin', '/admin/posts?status=draft')->querySelector('[data-list-pagination]')?->getAttribute('data-total'), 'eine Adresse mit Filter gilt ohne die Ansicht');
    $antwort = $druecke('admin', $lade('admin', "/admin/posts?view={$id}&views=manage"), $knopf('delete', $id));
    T::same('/admin/posts?views=manage', $pfad($antwort), 'gelöscht, Adresse ohne die Ansicht');
    T::same('[]', $pdo->query("SELECT meta_value FROM cms_user_meta WHERE user_id = 1 AND meta_key = 'admin_list_prefs'")->fetchColumn(), 'auch als Vorgabe entfernt');
    T::same('Ansicht gelöscht.', $meldung($lade('admin', $pfad($antwort))), 'Meldung');
    T::same(8, count($koepfe($lade('admin', '/admin/posts'))), 'Liste öffnet wieder mit der Vorgabe');

    // Fehler bleiben am Formular stehen.
    $antwort = $druecke('admin', $lade('admin', '/admin/posts?status=draft'), $knopf('save'), ['name' => ' ']);
    $seite = $lade('admin', $pfad($antwort));
    T::same(['/admin/posts?status=draft', 'Gib der Ansicht einen Namen.', true], [$pfad($antwort), $meldung($seite), $seite->querySelector('#listViews details')->hasAttribute('open')], 'ohne Namen: Meldung, Menü offen, Filter bleibt');
});

T::run('Spalten und Seitengröße merken', static function () use ($lade, $druecke, $knopf, $pfad, $koepfe, $nummern, $pdo): void {
    $antwort = $druecke('admin', $lade('admin', '/admin/users'), $knopf('columns'), ['cols' => ['email'], 'per_page' => '100', 'remember' => '1']);
    T::same('/admin/users', $pfad($antwort), 'Adresse bleibt kurz');
    $seite = $lade('admin', '/admin/users');
    T::same([['', 'Benutzer', 'E-Mail', 'Aktionen'], 100], [$koepfe($seite), count($nummern($seite))], 'gilt beim nächsten Aufruf');
    T::same('/admin/users?per_page=25', array_values(array_filter(array_map(static fn (\Dom\Element $link): string => (string) $link->getAttribute('href'), iterator_to_array($seite->querySelectorAll('[data-list-pagination] a'))), static fn (string $adresse): bool => str_contains($adresse, 'per_page=25')))[0] ?? '', 'andere Größe steht ausdrücklich in der Adresse');
    T::same(9, count($koepfe($lade('bernd', '/admin/users'))), 'andere Konten unverändert');
    $druecke('admin', $seite, '#listViews button[name="reset"]');
    $seite = $lade('admin', '/admin/users');
    T::same([9, 25], [count($koepfe($seite)), count($nummern($seite))], 'Standard stellt alles zurück');
    T::same('[]', $pdo->query("SELECT meta_value FROM cms_user_meta WHERE user_id = 1 AND meta_key = 'admin_list_prefs'")->fetchColumn(), 'nichts bleibt gespeichert');
});

T::run('T454-14: Suchbegriffe mit Personendaten werden nicht gespeichert', static function () use ($lade, $druecke, $knopf, $meldung, $pfad, $pdo, $text, $neueste): void {
    $hinweis = 'Der Suchbegriff wird in dieser Liste nicht gespeichert, weil er Personendaten enthalten kann.';
    foreach (['users' => '/admin/users?status=active&q=konto1@example.test', 'comments' => '/admin/comments?status=pending&q=gast1@example.test', 'invoices' => '/admin/invoices?sort=number&q=RE-1'] as $liste => $adresse) {
        $seite = $lade('admin', $adresse);
        T::same($hinweis, $text($seite->querySelector('#listViewsPrivate')), "{$liste}: Hinweis am Formular");
        $antwort = $druecke('admin', $seite, $knopf('save'), ['name' => 'Mit Suche']);
        T::check(str_ends_with($meldung($lade('admin', $pfad($antwort))), $hinweis), "{$liste}: Hinweis nach dem Speichern");
        $json = (string) $pdo->query('SELECT state_json FROM cms_admin_list_views WHERE id = ' . $neueste())->fetchColumn();
        T::check(!str_contains($json, 'example.test') && !str_contains($json, 'RE-1') && !isset(json_decode($json, true)['filters']['q']), "{$liste}: Begriff nicht gespeichert", $json);
    }
    $seite = $lade('admin', '/admin/orders?status=paid&q=person@example.test');
    $druecke('admin', $seite, $knopf('save'), ['name' => 'Bezahlt']);
    T::same(['status' => 'paid'], json_decode((string) $pdo->query('SELECT state_json FROM cms_admin_list_views WHERE id = ' . $neueste())->fetchColumn(), true)['filters'], 'Bestellungen: keine Suche, nichts gespeichert');
    $druecke('admin', $lade('admin', '/admin/posts?q=Titel'), $knopf('save'), ['name' => 'Suche']);
    T::same(['q' => 'Titel'], json_decode((string) $pdo->query('SELECT state_json FROM cms_admin_list_views WHERE id = ' . $neueste())->fetchColumn(), true)['filters'], 'Beiträge: Suchbegriff gehört dazu');
    $pdo->exec('DELETE FROM cms_admin_list_views');
});

T::run('T454-13: Rechte und fremde Ansichten', static function () use ($site, $jar, $lade, $druecke, $knopf, $meldung, $pfad, $pdo, $text, $neueste): void {
    $druecke('admin', $lade('admin', '/admin/posts?status=draft'), $knopf('save'), ['name' => 'Privat von admin']);
    $privat = $neueste();
    $druecke('admin', $lade('admin', '/admin/posts?status=draft'), $knopf('save'), ['name' => 'Geteilt von admin', 'share' => '1']);
    $geteilt = $neueste();
    $seite = $lade('bernd', "/admin/posts?view={$privat}");
    T::check(!str_contains($text($seite->querySelector('#cms-main') ?? $seite->body), 'Privat von admin'), 'fremde private Ansicht: Name nicht sichtbar');
    $token = (string) $seite->querySelector('#listViews input[name="csrf_token"]')?->getAttribute('value');
    $abdruck = static fn (): array => $pdo->query('SELECT * FROM cms_admin_list_views ORDER BY id')->fetchAll();
    $vorher = $abdruck();
    foreach ([$privat, $geteilt] as $id) {
        foreach (['update' => [], 'rename' => ['name' => 'Übernommen'], 'share' => [], 'unshare' => [], 'delete' => []] as $aktion => $werte) {
            T::same(404, $site->request('/admin/list-views', $jar('bernd'), $werte + ['csrf_token' => $token, 'list' => 'posts', 'query' => '', 'action' => $aktion, 'view' => (string) $id])['status'], "fremde Ansicht {$aktion}: 404");
        }
    }
    T::same(404, $site->request('/admin/list-views', $jar('bernd'), ['csrf_token' => $token, 'list' => 'posts', 'action' => 'default', 'view' => (string) $privat])['status'], 'fremde private Ansicht nicht als Vorgabe');
    T::same($vorher, $abdruck(), 'nichts geändert');
    // Die Ansicht einer Liste gilt nicht in einer anderen.
    T::same(404, $site->request('/admin/list-views', $jar('admin'), ['csrf_token' => (string) $lade('admin', '/admin/posts')->querySelector('#listViews input[name="csrf_token"]')?->getAttribute('value'), 'list' => 'pages', 'action' => 'delete', 'view' => (string) $privat])['status'], 'andere Liste: 404');

    T::same([403, 405], [$site->request('/admin/list-views', $jar('bernd'), ['csrf_token' => 'falsch', 'list' => 'posts', 'action' => 'save', 'name' => 'x'])['status'], $site->request('/admin/list-views?action=delete&view=' . $geteilt, $jar('bernd'))['status']], 'ohne Token 403, GET 405');
    T::check(in_array($site->request('/admin/list-views', $jar('autor'), ['list' => 'posts'])['status'], [302, 303, 403, 404], true), 'Konto ohne Liste: kein Zugang');
    T::check(in_array($site->request('/admin/list-views', null, ['list' => 'posts'])['status'], [302, 303, 403], true), 'ohne Anmeldung: kein Zugang');

    // Delegierte Rollen: nur ihre Liste, teilen nur mit Recht.
    foreach (['redaktion' => '/admin/content-entries?type=notiz', 'buchhaltung' => '/admin/invoices'] as $konto => $adresse) {
        $seite = $lade($konto, $adresse);
        T::same(null, $seite->querySelector('#listViews input[name="share"]'), "{$konto}: kein Teilen ohne Recht");
        $antwort = $druecke($konto, $seite, $knopf('save'), ['name' => 'Eigene', 'share' => '1']);
        T::same('Zum Teilen fehlt dir das Recht.', $meldung($lade($konto, $pfad($antwort))), "{$konto}: untergeschobenes Teilen abgelehnt");
        $antwort = $druecke($konto, $lade($konto, $adresse), $knopf('save'), ['name' => 'Eigene']);
        T::same(303, $antwort['status'], "{$konto}: eigene Ansicht gespeichert");
        T::check(str_contains($pfad($antwort), 'view=' . $neueste()), "{$konto}: Liste zeigt sie", $pfad($antwort));
        $token = (string) $seite->querySelector('#listViews input[name="csrf_token"]')?->getAttribute('value');
        foreach (['posts', 'users', $konto === 'redaktion' ? 'invoices' : 'content-entries:notiz', 'gibtesnicht'] as $liste) {
            T::same(404, $site->request('/admin/list-views', $jar($konto), ['csrf_token' => $token, 'list' => $liste, 'action' => 'save', 'name' => 'Fremd'])['status'], "{$konto}: {$liste} bleibt zu");
        }
    }
    T::same('Datum', $text($lade('buchhaltung', '/admin/invoices')->querySelector('th[aria-sort] a')), 'Rechnungen für die Buchhaltung offen');

    // Recht erteilt: teilen; Recht entzogen: eigene geteilte Ansicht nicht mehr ändern, wohl aber zurückziehen und löschen.
    $site->grant('editor', 'lists.share');
    $seite = $lade('redaktion', '/admin/content-entries?type=notiz&status=draft');
    $druecke('redaktion', $seite, $knopf('save'), ['name' => 'Fürs Team', 'share' => '1']);
    $team = $neueste();
    T::same(1, (int) $pdo->query("SELECT is_shared FROM cms_admin_list_views WHERE id = {$team}")->fetchColumn(), 'mit lists.share geteilt');
    $site->grant('editor', 'lists.share', false);
    $seite = $lade('redaktion', '/admin/content-entries?type=notiz&views=manage');
    T::same([false, true, true], [$knopf('rename', $team)($seite) !== null, $knopf('unshare', $team)($seite) !== null, $knopf('delete', $team)($seite) !== null], 'ohne Recht: zurückziehen und löschen ja, umbenennen nein');
    T::same(404, $site->request('/admin/list-views', $jar('redaktion'), ['csrf_token' => (string) $seite->querySelector('#listViews input[name="csrf_token"]')?->getAttribute('value'), 'list' => 'content-entries:notiz', 'action' => 'rename', 'view' => (string) $team, 'name' => 'Neu'])['status'], 'auch nicht direkt');

    // Geteilte Ansicht ohne Konto: verwaltet, wer teilen darf.
    $pdo->exec("UPDATE cms_admin_list_views SET user_id = NULL WHERE id = {$team}");
    T::same(null, $knopf('delete', $team)($lade('redaktion', '/admin/content-entries?type=notiz&views=manage')), 'ohne Recht nicht löschbar');
    $seite = $lade('bernd', '/admin/content-entries?type=notiz&views=manage');
    T::check(str_contains($text($seite->querySelector('.list-views__manage')), 'geteilt, Konto gelöscht'), 'als verwaist gekennzeichnet');
    $druecke('bernd', $seite, $knopf('delete', $team));
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_admin_list_views WHERE id = {$team}")->fetchColumn(), 'mit Recht gelöscht');
    $pdo->exec('DELETE FROM cms_admin_list_views');
});

T::run('Suche nach „0“', static function () use ($lade, $nummern, $pdo): void {
    $soll = array_map(intval(...), $pdo->query("SELECT id FROM cms_comments WHERE content LIKE '%0%' OR author_email LIKE '%0%' ORDER BY post_date DESC, id DESC LIMIT 50")->fetchAll(PDO::FETCH_COLUMN));
    T::same($soll, $nummern($lade('admin', '/admin/comments?q=0')), 'Kommentare: die Suche gilt wie in 4.5.3');
});

T::run('T454-15: Neben einer Startansicht bleibt die Liste ohne Ansicht erreichbar', static function () use ($site, $jar, $lade, $druecke, $knopf, $nummern, $neueste, $pfad, $pdo): void {
    $druecke('admin', $lade('admin', '/admin/posts?status=draft&sort=title'), $knopf('save'), ['name' => 'Start']);
    $start = $neueste();
    $druecke('admin', $lade('admin', '/admin/posts?views=manage'), $knopf('default', $start));
    $ansicht = static fn (string $adresse): array => [count($nummern($seite = $lade('admin', $adresse))), $seite->querySelector('.list-views__list a[aria-current]')?->textContent];
    T::same('Start', $ansicht('/admin/posts')[1], 'Startansicht beim Öffnen');
    $seite = $lade('admin', '/admin/posts?sort=title');
    $kopf = (string) $seite->querySelector('#postsListingTable th[aria-sort] a')?->getAttribute('href');
    T::check(str_contains($kopf, 'view=0'), 'Links der Liste ohne Ansicht bleiben bei ihr', $kopf);
    $seite = $lade('admin', '/admin/posts?per_page=100');
    $klein = '';
    foreach ($seite->querySelectorAll('a[href^="/admin/posts"]') as $link) {
        $klein = trim($link->textContent) === '50' ? (string) $link->getAttribute('href') : $klein;
    }
    T::same([50, 'Alle (Standard)'], $klein === '' ? 'kein Link' : $ansicht($klein), 'zurück zur ersten Seitengröße zeigt alle Beiträge, nicht die Startansicht');

    // Mehrfachauswahl in der Startansicht, deren Name nicht in der Adresse steht.
    $seite = $lade('admin', '/admin/posts');
    $felder = ['csrf_token' => (string) $seite->querySelector('#bulkFormPosts input[name="csrf_token"]')?->getAttribute('value'), 'action' => 'bulk', 'bulk_action' => 'draft', 'list_status' => 'draft', 'ids' => [$nummern($seite)[0]], 'list_query' => (string) $seite->querySelector('#bulkFormPosts input[name="list_query"]')?->getAttribute('value')];
    T::same('Start', $ansicht($pfad($site->request('/admin/posts', $jar('admin'), $felder)))[1], 'nach einer Aktion steht sie wieder da');

    // Bestellungen: Ansicht und Filter bleiben nach einer Aktion, auch wenn die Startansicht einen anderen Status zeigt.
    $druecke('admin', $lade('admin', '/admin/orders?status=paid&sort=amount'), $knopf('save'), ['name' => 'Bezahlt']);
    $start = $neueste();
    $druecke('admin', $lade('admin', '/admin/orders?views=manage'), $knopf('default', $start));
    $stand = static fn (\Dom\HTMLDocument $seite): array => [trim((string) $seite->querySelector('.card .d-flex > a.btn-sm.btn-primary')?->textContent), $seite->querySelector('.list-views__list a[aria-current]')?->textContent];
    T::same(['Bezahlt', 'Bezahlt'], $stand($lade('admin', '/admin/orders')), 'Bestellungen: Startansicht mit Filter');
    foreach (['Statuswechsel' => 'input[value="update_status"]', 'Mehrfachauswahl' => '[data-bulk] input[name="action"]'] as $was => $auswahl) {
        foreach (['', "?view={$start}&status=pending", '?view=0&status=pending'] as $abfrage) {
            $seite = $lade('admin', "/admin/orders{$abfrage}");
            $form = $seite->querySelector($auswahl)?->closest('form');
            if ($form === null && $abfrage === '') {
                continue; // Bezahlte Bestellungen lassen sich nicht gesammelt ändern.
            }
            $felder = ['ids' => ['0']];
            foreach ($form?->querySelectorAll('input[type="hidden"]') ?? [] as $feld) {
                $felder[$feld->getAttribute('name')] = (string) $feld->getAttribute('value');
            }
            $ziel = $pfad($site->request($form?->getAttribute('action') ?: "/admin/orders{$abfrage}", $jar('admin'), $felder));
            T::same($stand($seite), $stand($lade('admin', $ziel)), "Bestellungen, {$was} bei „{$abfrage}“: gleicher Filter und gleiche Ansicht ({$ziel})");
        }
    }
    $pdo->exec('DELETE FROM cms_admin_list_views');
    $pdo->exec("DELETE FROM cms_user_meta WHERE meta_key = 'admin_list_prefs'");
});

T::run('T454-16 und T454-17: Papierkorb und Mehrfachauswahl mit Ansicht', static function () use ($site, $jar, $lade, $druecke, $knopf, $pfad, $neueste, $nummern, $tabelle, $text, $pdo): void {
    $ids = array_map(intval(...), $pdo->query('SELECT id FROM cms_posts ORDER BY id LIMIT 3')->fetchAll(PDO::FETCH_COLUMN));
    foreach ($ids as $i => $id) {
        $pdo->exec("UPDATE cms_posts SET previous_status = 'draft', status = 'trash', trashed_at = '2026-02-0" . [2, 3, 1][$i] . " 08:00:00' WHERE id = {$id}");
    }
    $druecke('admin', $lade('admin', '/admin/posts?status=trash&sort=title'), $knopf('save'), ['name' => 'Papierkorb']);
    $ansicht = $neueste();
    $seite = $lade('admin', "/admin/posts?view={$ansicht}");
    T::same([$ids[1], $ids[0], $ids[2]], $nummern($seite), 'zuletzt gelöschte zuerst');
    T::same([null, null], [$tabelle($seite)->querySelector('th a'), $seite->querySelector('#listViews form[method="get"]')], 'keine andere Sortierung angeboten');
    $felder = ['csrf_token' => (string) $seite->querySelector('#bulkFormPosts input[name="csrf_token"]')?->getAttribute('value'), 'action' => 'bulk', 'bulk_action' => 'restore', 'list_status' => 'trash', 'ids' => [$ids[0], $ids[2]], 'list_query' => "?view={$ansicht}"];
    $antwort = $site->request('/admin/posts', $jar('admin'), $felder);
    T::same([['draft', 'trash', 'draft'], "view={$ansicht}"], [$pdo->query('SELECT status FROM cms_posts WHERE id IN (' . implode(',', $ids) . ') ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), str_contains($pfad($antwort), "view={$ansicht}") ? "view={$ansicht}" : $pfad($antwort)], 'nur ausgewählte wiederhergestellt, Ansicht bleibt');
    T::same([$ids[1]], $nummern($lade('admin', $pfad($antwort))), 'Liste danach');

    // Abgewählter Filter bleibt nach einer Aktion abgewählt.
    $antwort = $site->request('/admin/posts', $jar('admin'), ['csrf_token' => (string) $lade('admin', "/admin/posts?view={$ansicht}&status=")->querySelector('#bulkFormPosts input[name="csrf_token"]')?->getAttribute('value'), 'action' => 'bulk', 'bulk_action' => 'draft', 'list_status' => '', 'ids' => [$ids[0]], 'list_query' => "?view={$ansicht}&status="]);
    T::same("/admin/posts?view={$ansicht}&status=", $pfad($antwort), 'leerer Wert neben der Ansicht bleibt stehen');

    // Eigene Einträge: Mehrfachauswahl ganz ohne JavaScript.
    $adresse = '/admin/content-entries?type=notiz&sort=title&cols=none';
    $seite = $lade('admin', $adresse);
    $eintraege = array_slice($nummern($seite), 0, 2);
    $druecke('admin', $seite, 'button[name="bulk_action"][value="trash"]', ['ids' => $eintraege]);
    sort($eintraege);
    T::same($eintraege, array_map(intval(...), $pdo->query("SELECT id FROM cms_content_entries WHERE status = 'trash' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)), 'Einträge: genau die angekreuzten im Papierkorb');
    $pdo->exec('UPDATE cms_content_entries SET trashed_at = ' . $pdo->quote('2026-02-05 08:00:00') . " WHERE id = {$eintraege[0]}");
    T::same([$eintraege[1], $eintraege[0]], $nummern($lade('admin', '/admin/content-entries?type=notiz&status=trash&sort=title')), 'Einträge: Papierkorb nach dem Löschen');
    $pdo->exec('DELETE FROM cms_admin_list_views');
});

T::run('Eigene Vorgaben in Selbstauskunft und Löschung', static function () use ($site, $jar, $lade, $druecke, $knopf, $php, $pdo): void {
    $konto = $site->createUser('vorgaben', KENNWORT, 'admin');
    $site->request('/admin/data-requests', $jar('admin')); // legt die Tabelle der Anträge an
    $druecke('vorgaben', $lade('vorgaben', '/admin/posts'), $knopf('columns'), ['cols' => ['status'], 'remember' => '1']);
    $auskunft = $php('admin', "return CMS\\Services\\MemberService::getInstance()->exportCoreUserData({$konto})['meta']['admin_list_prefs'] ?? null;");
    T::same(['posts' => ['columns' => ['status']]], json_decode((string) $auskunft, true), 'Auskunft nennt die gemerkten Spalten');
    $php('admin', "return CMS\\Services\\UserService::getInstance()->deleteUser({$konto}, true) === true;");
    T::same([0, 0], [(int) $pdo->query("SELECT COUNT(*) FROM cms_users WHERE id = {$konto}")->fetchColumn(), (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE user_id = {$konto}")->fetchColumn()], 'mit dem Konto gelöscht');
});

T::run('T454-18: Vor dem Datenbank-Update', static function () use ($site, $jar, $lade, $pdo, $koepfe): void {
    $pdo->exec('RENAME TABLE cms_admin_list_views TO cms_admin_list_views_weg');
    // Nur den gemerkten Stand der Tabellen verwerfen; ohne die Schema-Datei legte der nächste Aufruf die Tabelle selbst an.
    $leeren = static fn (): array => array_map(unlink(...), glob($site->dir . '/cache/db_runtime_exists_*.flag') ?: []);
    $leeren();
    foreach (LISTEN as $liste => [$adresse, $spalten]) {
        $antwort = $site->request($adresse . (str_contains($adresse, '?') ? '&' : '?') . 'view=5', $jar('admin'));
        T::check($antwort['status'] === 200 && str_contains($antwort['body'], 'id="listViews"'), "{$liste}: öffnet ohne die Tabelle", (string) $antwort['status']);
    }
    $seite = $lade('admin', '/admin/posts');
    T::same([null, 8], [$seite->querySelector('#listViewsName'), count($koepfe($seite))], 'Speichern wird nicht angeboten, Sortierung und Spalten gehen');
    $pdo->exec('RENAME TABLE cms_admin_list_views_weg TO cms_admin_list_views');
    $leeren();
});
