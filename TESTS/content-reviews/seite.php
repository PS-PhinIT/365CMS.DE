<?php
/** Teil von content-reviews: Listen, Ansicht, Entscheidungen und Notizen ohne JavaScript, mit Konten ohne Adminrolle. */

declare(strict_types=1);

const SEITE = '/admin/content-reviews';

$hole = static function (string $konto, string $adresse) use ($site, $jar): \Dom\HTMLDocument {
    $antwort = $site->request(explode('#', $adresse)[0], $jar($konto));
    for ($mal = 0; $mal < 3 && in_array($antwort['status'], [302, 303], true); $mal++) {
        $antwort = $site->request(explode('#', str_replace($site->base, '', $antwort['location']))[0], $jar($konto));
    }

    return \Dom\HTMLDocument::createFromString($antwort['body'] ?: '<p></p>', LIBXML_NOERROR);
};
$text = static fn (?\Dom\Element $element): string => trim((string) preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', (string) preg_replace('#<(script|style)\b.*?</\1>#s', '', (string) $element?->innerHTML)))));
/** Formular des Knopfs, abgeschickt wie ein Browser ohne JavaScript. @return array{status: int, body: string, location: string} */
$druecke = static function (string $konto, \Dom\HTMLDocument $seite, string $auswahl, array $eingaben = [], array $ohne = []) use ($site, $jar, $text): array {
    $knopf = $seite->querySelector($auswahl);
    if (!T::check($knopf !== null, "{$konto}: {$auswahl} ist da", mb_substr($text($seite->querySelector('main')), 0, 900))) {
        return ['status' => 0, 'body' => '', 'location' => ''];
    }
    $form = $knopf->closest('form');
    $werte = $knopf->hasAttribute('name') ? [$knopf->getAttribute('name') => (string) $knopf->getAttribute('value')] : [];
    foreach ($form->querySelectorAll('input, textarea, select') as $feld) {
        $name = (string) $feld->getAttribute('name');
        if ($name !== '' && !in_array($name, $ohne, true) && (!in_array($feld->getAttribute('type'), ['checkbox', 'radio'], true) || $feld->hasAttribute('checked'))) {
            $werte[$name] = $feld->tagName === 'TEXTAREA' ? $feld->textContent : ($feld->tagName === 'SELECT' ? (string) $feld->querySelector('option[selected]')?->getAttribute('value') : (string) $feld->getAttribute('value'));
        }
    }

    return $site->request($form->getAttribute('action'), $jar($konto), $eingaben + $werte);
};
$dom = static fn (array $antwort): \Dom\HTMLDocument => \Dom\HTMLDocument::createFromString($antwort['body'] ?: '<p></p>', LIBXML_NOERROR);
$knoepfe = static fn (\Dom\HTMLDocument $seite): array => array_map(static fn (\Dom\Element $knopf): string => (string) $knopf->getAttribute('value'), iterator_to_array($seite->querySelectorAll('[data-review-form] button[name="decision"]')));
$status = static fn (string $tabelle, int $id): string => (string) $pdo->query("SELECT status FROM cms_{$tabelle} WHERE id = {$id}")->fetchColumn();
/** Prüfsumme jeder Tabelle, in der Inhalte, Freigaben, Notizen und Mitteilungen stehen. */
$abdruck = static function () use ($pdo): array {
    $summen = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $tabelle) {
        if (!preg_match('/^cms_(sessions|settings|cache|login_attempts|performance|.*log|page_views|user_meta|users)/', $tabelle)) {
            $summen[$tabelle] = (string) $pdo->query("CHECKSUM TABLE {$tabelle}")->fetchColumn(1);
        }
    }

    return $summen;
};

T::run('Zugang', static function () use ($site, $jar, $hole, $text): void {
    foreach (['chef', 'blogger', 'autor', 'bernd'] as $konto) {
        T::same(200, $site->request(SEITE, $jar($konto))['status'], "{$konto}: Seite offen");
    }
    T::check(in_array($site->request(SEITE, $jar('fremd'))['status'], [302, 303], true), 'ohne content.review: nicht offen');
    T::check(in_array($site->request(SEITE, null)['status'], [302, 303], true), 'ohne Anmeldung: nicht offen');
    T::check(in_array($site->request('/admin/posts', $jar('chef'))['status'], [302, 303], true), 'der Beitragseditor bleibt zu');
    $menue = $hole('chef', SEITE)->querySelector('a[href$="/admin/content-reviews"]');
    T::check($menue !== null && str_contains($text($menue), 'Freigaben und Aufgaben'), 'steht im Menü', $text($menue));
});

T::run('T451-43: Listen je Konto', static function () use ($hole, $text): void {
    $eintraege = static fn (string $konto, string $liste = ''): array => array_map(static fn (\Dom\Element $zeile): string => explode(':', $zeile->getAttribute('data-review-item'))[0], iterator_to_array($hole($konto, SEITE . $liste)->querySelectorAll('[data-review-item]')));
    T::same([['notiz', 'page', 'post'], ['post'], []], array_map(static function (string $konto) use ($eintraege): array {
        $typen = $eintraege($konto);
        sort($typen);

        return $typen;
    }, ['chef', 'blogger', 'autor']), 'Zu prüfen');
    T::same([0, 0, 3], [count($eintraege('chef', '?tab=submitted')), count($eintraege('blogger', '?tab=submitted')), count($eintraege('autor', '?tab=submitted'))], 'Von mir eingereicht');
    T::same([0, 1], [count($eintraege('chef', '?tab=tasks')), count($eintraege('blogger', '?tab=tasks'))], 'Meine Aufgaben');
    $seite = $hole('blogger', SEITE . '?tab=tasks');
    T::check(str_contains($text($seite->querySelector('[data-review-item]')), 'Bitte ansehen') && preg_match('~^/admin/content-reviews\?type=post&id=\d+#contentNote-\d+$~', (string) $seite->querySelector('[data-review-item] a')?->getAttribute('href')) === 1, 'Aufgabe führt auf diese Seite');
    T::same('1 offen', $text($seite->querySelector('[data-review-tab="tasks"] .badge')), 'Zähler am Reiter');
    T::check($seite->querySelector('[data-review-tab="tasks"]')->getAttribute('aria-current') === 'page', 'aktiver Reiter');
    T::check($hole('chef', SEITE . '?tab=mentions')->querySelector('[data-reviews-empty]') !== null, 'leere Liste mit Hinweis');
    T::same('page', $hole('chef', SEITE . '?tab=quatsch&page=99')->querySelector('[data-review-tab="review"]')?->getAttribute('aria-current'), 'unbekannter Reiter und zu hohe Seite');
});

T::run('Blättern', static function () use ($php, $hole, $pdo, $text): void {
    $ids = $php("\$ids = []; foreach (range(1, 27) as \$n) { \$ids[] = Stufen::eingereicht('post', 'autor', ['title' => \"Stapel {\$n}\"])->id; } return \$ids;");
    $erste = $hole('blogger', SEITE);
    $zweite = $hole('blogger', SEITE . '?page=2');
    T::same([25, 3, '28 offen'], [$erste->querySelectorAll('[data-review-item]')->length, $zweite->querySelectorAll('[data-review-item]')->length, $text($erste->querySelector('[data-review-tab="review"] .badge'))], '28 Beiträge auf zwei Seiten');
    T::check($erste->querySelector('a[rel="next"][href="/admin/content-reviews?page=2"]') !== null, 'Verweis auf die nächste Seite');
    $liste = implode(',', $ids);
    $pdo->exec("DELETE FROM cms_posts WHERE id IN ({$liste})");
    $pdo->exec("DELETE FROM cms_content_workflow_events WHERE content_type = 'post' AND content_id IN ({$liste})");
});

T::run('S451-18: kein Titel ohne Recht', static function () use ($php, $hole, $site, $jar, $text): void {
    $id = $php("return Stufen::eingereicht('page', 'autor', ['title' => 'Streng vertraulich'])->id;");
    $adresse = SEITE . "?type=page&id={$id}";
    T::check(str_contains($text($hole('chef', $adresse)->querySelector('h1')), 'Streng vertraulich'), 'mit Recht sichtbar');
    foreach ([$adresse, SEITE . '?type=page&id=999999'] as $ziel) {
        $seite = $hole('blogger', $ziel);
        T::check(!str_contains((string) $seite->documentElement->textContent, 'vertraulich') && str_contains($text($seite->querySelector('main')), 'Diesen Inhalt gibt es nicht, oder du darfst ihn nicht bearbeiten.'), 'ohne Recht dieselbe Antwort wie ohne Inhalt');
    }
    foreach (['blogger', 'fremd'] as $konto) {
        $antwort = $site->request("/preview/review?type=page&id={$id}", $jar($konto));
        T::check($antwort['status'] === 404 && !str_contains($antwort['body'], 'vertraulich'), "{$konto}: keine Vorschau", (string) $antwort['status']);
    }
    T::same(404, $site->request("/preview/review?type=page&id={$id}", null)['status'], 'ohne Anmeldung keine Vorschau');
    $antwort = $site->request($adresse, $jar('blogger'), ['type' => 'page', 'id' => (string) $id, 'decision' => 'approve', 'subject' => 'content', 'csrf_token' => $hole('blogger', SEITE . '?type=post&id=1')->querySelector('input[name="csrf_token"]')?->getAttribute('value') ?? '']);
    T::check(in_array($antwort['status'], [302, 303], true), 'ohne Recht keine Entscheidung');
    T::same('pending', $php("return Fassung::db()->get_var('SELECT status FROM cms_pages WHERE id = ?', [{$id}]);"), 'Seite wartet weiter');
});

T::run('S451-19: Vorschau', static function () use ($php, $hole, $site, $jar): void {
    $id = $php("return Stufen::eingereicht('post', 'autor', ['title' => 'Mit Vorschau', 'content' => Fassung::text('Gewöhnlicher Absatz')])->id;");
    $rahmen = iterator_to_array($hole('chef', SEITE . "?type=post&id={$id}")->querySelectorAll('iframe'));
    T::same([['allow-same-origin', "/preview/review?type=post&id={$id}"], ['allow-same-origin', "/en/preview/review?type=post&id={$id}"]], array_map(static fn (\Dom\Element $frame): array => [$frame->getAttribute('sandbox'), $frame->getAttribute('src')], $rahmen), 'je Sprache ein iframe ohne Skripte und Formulare');
    $kopf = [];
    $antwort = $site->request("/preview/review?type=post&id={$id}", $jar('chef'));
    $kopf = array_change_key_case($antwort['headers'] ?? []);
    $regel = json_encode($kopf['content-security-policy'] ?? '');
    T::check($antwort['status'] === 200 && str_contains($antwort['body'], 'Gewöhnlicher Absatz') && str_contains($antwort['body'], 'Mit Vorschau'), 'zeigt den Inhalt im Theme', (string) $antwort['status']);
    T::check(!preg_match('/<script(?![^>]*type="application\/ld\+json")/i', $antwort['body']), 'ohne Skripte');
    T::check(str_contains($regel, "script-src 'none'") && str_contains($regel, "form-action 'none'"), 'Richtlinie der Live-Vorschau', $regel);
    T::check(str_contains(json_encode($kopf['cache-control'] ?? ''), 'no-store') && str_contains(json_encode($kopf['x-robots-tag'] ?? ''), 'noindex'), 'nicht im Zwischenspeicher, nicht im Index');
    T::check(str_contains($site->request("/en/preview/review?type=post&id={$id}", $jar('chef'))['body'], 'Old text'), 'englische Vorschau');
});

T::run('T451-43: Ansehen schreibt nichts', static function () use ($php, $site, $jar, $abdruck, $pdo): void {
    // Eine Arbeitsfassung ohne Unterschied räumt der Editor beim Öffnen auf; diese Seite lässt sie stehen.
    $adressen = $php(<<<'PHP'
        $adressen = [];
        foreach (['post', 'page', 'content_entry'] as $art) {
            $key = Stufen::fassung(Fassung::inhalt($art, $art === 'content_entry' ? ['author_id' => Fassung::als('autor')] : []), ['title' => 'Geändert']);
            $adressen[] = 'type=' . Stufen::typ($key) . '&id=' . $key->id;
        }
        $fr = Stufen::fassung(Fassung::inhalt('page/fr'), ['title' => 'Titre changé']);
        $adressen[] = 'type=page&locale=fr&id=' . $fr->id;
        $gleich = Fassung::beitrag(['title' => 'Vorher']);
        $nutzer = Fassung::als('autor');
        \CMS\Services\Content\Drafts\ContentDraftService::getInstance()->save($gleich, ['title' => 'Nachher'], $nutzer);
        Fassung::db()->execute('UPDATE cms_posts SET title = ? WHERE id = ?', ['Nachher', $gleich->id]);
        $adressen[] = 'type=post&id=' . $gleich->id;

        return $adressen;
    PHP);
    foreach (['bernd', 'chef'] as $konto) {
        $site->request(SEITE, $jar($konto));
    }
    usleep(300000);
    $vorher = $abdruck();
    foreach (['bernd', 'chef'] as $konto) {
        foreach (['', '?tab=submitted', '?tab=tasks&done=1', '?tab=mentions&done=1'] as $liste) {
            $site->request(SEITE . $liste, $jar($konto));
        }
        foreach ($adressen as $adresse) {
            T::same(200, $site->request(SEITE . '?' . $adresse, $jar($konto))['status'], "{$konto}: {$adresse}");
            T::same(200, $site->request('/preview/review?' . $adresse, $jar($konto))['status'], "{$konto}: Vorschau {$adresse}");
        }
    }
    usleep(300000);
    T::same([], array_keys(array_diff_assoc($abdruck(), $vorher)), 'keine Tabelle geändert');
});

T::run('Arbeitsfassung: Unterschiede sehen und freigeben', static function () use ($php, $hole, $druecke, $dom, $knoepfe, $text, $status): void {
    foreach (['post', 'page', 'content_entry', 'post/fr'] as $art) {
        $daten = $php("\$key = Stufen::fassung(Fassung::inhalt('{$art}', '{$art}' === 'content_entry' ? ['author_id' => Fassung::als('autor')] : []), ['title' => 'Neuer Titel', 'content' => Fassung::text('Neuer Absatz')]); return [Stufen::typ(\$key), \$key->id, \$key->locale];");
        $adresse = SEITE . '?' . http_build_query(['type' => $daten[0], 'id' => $daten[1]] + ($daten[2] !== '' ? ['locale' => $daten[2]] : []));
        $seite = $hole('chef', $adresse);
        $unterschied = $seite->querySelector('[data-review-diff]');
        T::check($unterschied !== null && str_contains((string) $unterschied->querySelector('ins')?->textContent, 'Neuer') && $unterschied->querySelector('del') !== null, "{$art}: Alt und Neu", $text($unterschied));
        T::same(['approve', 'return'], $knoepfe($seite), "{$art}: freigeben und zurückgeben");
        T::same([], $knoepfe($hole('autor', $adresse)), "{$art}: wer einreicht, entscheidet nicht");
        $ergebnis = $druecke('chef', $seite, 'button[value="approve"]', ['comment' => 'Passt']);
        T::check(in_array($ergebnis['status'], [302, 303], true) && str_ends_with($ergebnis['location'], SEITE), "{$art}: zurück zur Liste", $ergebnis['status'] . ' ' . $text($dom($ergebnis)->querySelector('.alert')));
        T::same(['Neuer Titel', null], $php("\$key = new CMS\\Services\\Content\\Drafts\\DraftKey('" . explode('/', $art)[0] . "', {$daten[1]}, '{$daten[2]}'); return [Fassung::zeile(\$key)['title'], Fassung::fassung(\$key)];"), "{$art}: veröffentlicht");
        T::check(str_contains($text($hole('chef', $adresse)->querySelector('.cms-workflow-history')), 'Passt'), "{$art}: Kommentar im Verlauf");
    }
});

T::run('Arbeitsfassung: zurückgeben, veralteter Stand und Konflikt', static function () use ($php, $hole, $druecke, $dom, $knoepfe, $text, $pdo): void {
    $id = $php("return Stufen::fassung(Fassung::beitrag(), ['title' => 'Zweiter Titel'])->id;");
    $adresse = SEITE . "?type=post&id={$id}";
    $alt = $hole('chef', $adresse);
    $php("\$d = CMS\\Services\\Content\\Drafts\\ContentDraftService::getInstance(); \$key = new CMS\\Services\\Content\\Drafts\\DraftKey('post', {$id}); \$n = Fassung::als('autor'); \$a = \$d->save(\$key, ['title' => 'Dritter Titel'], \$n, 'de', \$d->find(\$key)->version); \$d->submit(\$key, \$n, \$a['version']); return true;");
    $ergebnis = $dom($druecke('chef', $alt, 'button[value="approve"]', ['comment' => 'Mein Kommentar']));
    T::check($ergebnis->querySelector('.alert') !== null && $ergebnis->querySelector('#reviewComment')?->textContent === 'Mein Kommentar', 'nach dem Ansehen geändert: abgelehnt, Kommentar bleibt', $text($ergebnis->querySelector('main')));
    T::check(str_contains((string) $ergebnis->querySelector('[data-review-diff]')?->textContent, 'Dritter'), 'zeigt den Stand von jetzt');
    $ergebnis = $druecke('chef', $ergebnis, 'button[value="approve"]', [], ['draft_version']);
    T::check($ergebnis['status'] === 200 && str_contains($text($dom($ergebnis)->querySelector('main')), 'Dritter') && $pdo->query("SELECT title FROM cms_posts WHERE id = {$id}")->fetchColumn() !== 'Dritter Titel', 'ohne Angabe des Stands keine Freigabe');
    $ergebnis = $druecke('chef', $hole('chef', $adresse), 'button[value="return"]', ['comment' => 'Bitte kürzen']);
    T::check(in_array($ergebnis['status'], [302, 303], true), 'zurückgegeben', $text($dom($ergebnis)->querySelector('main')));
    $seite = $hole('autor', $adresse);
    T::check(str_contains($text($seite->querySelector('.cms-workflow-history')), 'Bitte kürzen') && $seite->querySelector('[data-review-form]') === null, 'Kommentar im Verlauf, nichts wartet mehr');
    T::same('Zurückgegeben', $text($hole('autor', SEITE . '?tab=submitted')->querySelector("[data-review-item=\"post:{$id}:\"] .badge.bg-orange-lt")), 'Stand unter „Von mir eingereicht“');

    $id = $php("\$key = Stufen::fassung(Fassung::beitrag(), ['title' => 'Titel der Fassung']); Fassung::db()->execute('UPDATE cms_posts SET title = ? WHERE id = ?', ['Anders veröffentlicht', \$key->id]); return \$key->id;");
    $seite = $hole('chef', SEITE . "?type=post&id={$id}");
    T::same(['return'], $knoepfe($seite), 'Konflikt mit der veröffentlichten Fassung: nur zurückgeben');
    T::check(str_contains($text($seite->querySelector('[data-review-reason]')), 'Titel'), 'nennt das Feld', $text($seite->querySelector('[data-review-reason]')));
    $ergebnis = $druecke('chef', $seite, 'button[value="return"]', ['comment' => 'Bitte abgleichen']);
    T::check(in_array($ergebnis['status'], [302, 303], true), 'zurückgeben geht', $text($dom($ergebnis)->querySelector('.alert')));
});

T::run('Neuer Inhalt: freigeben und zurückgeben ohne Stufen', static function () use ($php, $hole, $druecke, $dom, $knoepfe, $text, $status, $site, $jar, $pdo): void {
    foreach (['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries'] as $art => $tabelle) {
        [$typ, $id, $zweite] = $php("\$key = Stufen::eingereicht('{$art}', 'autor', ['title' => 'Erstmals']); return [Stufen::typ(\$key), \$key->id, Stufen::eingereicht('{$art}')->id];");
        $adresse = SEITE . "?type={$typ}&id={$id}";
        $seite = $hole('chef', $adresse);
        $fenster = $hole('chef', $adresse);
        T::check(str_contains($text($seite->querySelector('[data-review-overview]')), 'Alter Text') && $seite->querySelector('[data-review-diff]') === null, "{$art}: Inhalt als Text");
        T::same(['approve', 'return'], $knoepfe($seite), "{$art}: Schaltflächen");
        $ergebnis = $druecke('chef', $seite, 'button[value="approve"]', ['comment' => 'Ohne Stand'], ['edit_base_version']);
        T::check($ergebnis['status'] === 200 && str_contains($text($dom($ergebnis)->querySelector('.alert')), 'Lade die Seite neu') && $status($tabelle, $id) === 'pending', "{$art}: ohne gesehenen Stand keine Freigabe", $ergebnis['status'] . $text($dom($ergebnis)->querySelector('.alert')));
        $pdo->exec("UPDATE cms_{$tabelle} SET title = 'Heimlich geändert', updated_at = NOW() + INTERVAL 1 MINUTE WHERE id = {$id}");
        $ergebnis = $druecke('chef', $fenster, 'button[value="approve"]', ['comment' => 'Alter Stand']);
        T::check($ergebnis['status'] === 200 && $status($tabelle, $id) === 'pending' && $dom($ergebnis)->querySelector('#reviewComment')?->textContent === 'Alter Stand', "{$art}: geänderter Stand wird nicht freigegeben, Kommentar bleibt", $ergebnis['status'] . ' ' . $status($tabelle, $id));
        $ergebnis = $druecke('chef', $dom($ergebnis), 'button[value="approve"]');
        T::check(in_array($ergebnis['status'], [302, 303], true) && $status($tabelle, $id) === 'published', "{$art}: freigegeben und veröffentlicht", $text($dom($ergebnis)->querySelector('.alert')));
        $ergebnis = $druecke('chef', $hole('chef', SEITE . "?type={$typ}&id={$zweite}"), 'button[value="return"]', ['comment' => 'Noch nicht']);
        T::check(in_array($ergebnis['status'], [302, 303], true) && $status($tabelle, $zweite) === 'draft', "{$art}: zurückgegeben", $status($tabelle, $zweite));
    }
    $id = $php("return Stufen::eingereicht('post')->id;");
    $antwort = $site->request(SEITE, $jar('chef'), ['type' => 'post', 'id' => (string) $id, 'decision' => 'approve', 'subject' => 'content', 'csrf_token' => 'falsch']);
    T::check($status('posts', $id) === 'pending', 'ohne gültiges Token keine Entscheidung', (string) $antwort['status']);
});

T::run('Verweise in Mitteilungen und Mails', static function () use ($php, $pdo, $site, $jar): void {
    $pdo->exec('DELETE FROM cms_notifications');
    $pdo->exec('DELETE FROM cms_mail_queue');
    $id = $php("return Stufen::eingereicht('post', 'autor', ['title' => 'Mit Mitteilung'])->id;");
    $links = $pdo->query('SELECT u.username, n.url FROM cms_notifications n JOIN cms_users u ON u.id = n.user_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    T::same([SEITE . "?type=post&id={$id}", SEITE . "?type=post&id={$id}", "/admin/posts?action=edit&id={$id}"], [$links['chef'] ?? null, $links['blogger'] ?? null, $links['bernd'] ?? null], 'Prüfende auf diese Seite, Admins in den Editor');
    $mails = $pdo->query("SELECT recipient, body FROM cms_mail_queue WHERE recipient IN ('chef@example.test', 'bernd@example.test')")->fetchAll(PDO::FETCH_KEY_PAIR);
    T::check(str_contains($mails['chef@example.test'] ?? '', SEITE . '?type=post') && str_contains($mails['bernd@example.test'] ?? '', '/admin/posts?action=edit'), 'Mails ebenso', (string) json_encode($mails));
    T::same(200, $site->request($links['chef'], $jar('chef'))['status'], 'der Verweis öffnet den Inhalt');
});

T::run('Notizen lesen, beantworten und erledigen', static function () use ($php, $hole, $druecke, $text, $pdo, $jar, $site): void {
    $pdo->exec('DELETE FROM cms_notifications');
    [$id, $notiz] = $php(<<<'PHP'
        $beitrag = Fassung::beitrag(['title' => 'Mit Notiz']);
        $dienst = CMS\Services\Content\Notes\ContentNoteService::getInstance();
        $chef = Fassung::als('chef');
        $antwort = $dienst->create($dienst->access->content('post', $beitrag->id, 'de'), ['body' => 'Stimmt die Zahl im ersten Absatz?', 'assignee' => $chef, 'mentions' => [$chef], 'notify' => true], Fassung::als('bernd'));

        return [$beitrag->id, $antwort['note_id']];
    PHP);
    $link = (string) $pdo->query('SELECT url FROM cms_notifications')->fetchColumn();
    T::same(SEITE . "?type=post&id={$id}#contentNote-{$notiz}", $link, 'Mitteilung führt zur Notiz auf dieser Seite');
    $seite = $hole('chef', $link);
    $karte = $seite->getElementById("contentNote-{$notiz}");
    T::check(str_contains($text($karte), 'Stimmt die Zahl im ersten Absatz?'), 'Text der Notiz ist zu lesen');
    T::check($seite->getElementById('contentNotes-de') !== null && $seite->getElementById('contentNotes-en') !== null, 'Notizen beider Sprachen');
    $antworten = $karte?->querySelector('a[data-note-open="reply"]');
    T::check($antworten !== null && str_starts_with($antworten->getAttribute('href'), SEITE), 'Antworten ohne JavaScript bleibt auf der Seite', (string) $antworten?->getAttribute('href'));
    $formular = $hole('chef', (string) $antworten?->getAttribute('href'));
    $ergebnis = $druecke('chef', $formular, '#contentNotes-de [data-notes-composer] [data-notes-submit]', ['body' => 'Ja, geprüft']);
    T::check(in_array($ergebnis['status'], [302, 303], true) && str_contains($ergebnis['location'], SEITE . "?type=post&id={$id}#contentNote-"), 'zurück auf diese Seite', $ergebnis['status'] . ' ' . $ergebnis['location']);
    T::check(str_contains($text($hole('chef', $link)->getElementById("contentNote-{$notiz}")), 'Ja, geprüft'), 'Antwort steht unter der Notiz');
    $ergebnis = $druecke('chef', $hole('chef', $link), "#contentNote-{$notiz} [data-note-form=\"resolve\"] button");
    T::check(str_contains($ergebnis['location'], SEITE), 'erledigt, zurück auf diese Seite', $ergebnis['location']);
    T::same('done', $pdo->query("SELECT status FROM cms_content_notes WHERE id = {$notiz}")->fetchColumn(), 'Notiz ist erledigt');
    T::same([0, 1], [$hole('chef', SEITE . '?tab=tasks')->querySelectorAll('[data-review-item]')->length, $hole('chef', SEITE . '?tab=tasks&done=1')->querySelectorAll('[data-review-item]')->length], 'unter „Meine Aufgaben“ nur noch bei den erledigten');
    $seite = $hole('bernd', "/admin/posts?action=edit&id={$id}");
    T::check($seite->querySelector('#contentNotes-de input[name="return"]') === null, 'im Editor bleibt es beim Editor');
});

T::run('Mit Freigabestufen', static function () use ($php, $hole, $druecke, $dom, $knoepfe, $text, $status, $pdo): void {
    $php("Stufen::richteEin([['name' => 'Fachprüfung', 'roles' => ['freigabe'], 'min_approvals' => 2]]); return true;");
    foreach (['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries'] as $art => $tabelle) {
        [$typ, $id] = $php("\$key = Stufen::eingereicht('{$art}'); return [Stufen::typ(\$key), \$key->id];");
        $adresse = SEITE . "?type={$typ}&id={$id}";
        $seite = $hole('chef', $adresse);
        T::check(str_contains($text($seite->querySelector('[data-approval-progress]')), 'Fachprüfung') && $knoepfe($seite) === ['approve', 'return'], "{$art}: Stufe und Schaltflächen", json_encode($knoepfe($seite)));
        T::same([], $knoepfe($hole('autor', $adresse)), "{$art}: nichts für die einreichende Person");
        $pdo->exec("UPDATE cms_{$tabelle} SET title = 'Anders' WHERE id = {$id}");
        $ergebnis = $druecke('chef', $seite, 'button[value="approve"]');
        T::check($ergebnis['status'] === 200 && (int) $pdo->query("SELECT COUNT(*) FROM cms_content_approval_runs WHERE content_id = {$id} AND content_type = '{$typ}'")->fetchColumn() >= 1 && $status($tabelle, $id) === 'pending', "{$art}: anderer Stand zählt nicht", (string) $ergebnis['status']);
        $ergebnis = $druecke('chef', $dom($ergebnis), 'button[value="approve"]');
        T::check(in_array($ergebnis['status'], [302, 303], true) && $status($tabelle, $id) === 'pending', "{$art}: eine von zwei Freigaben", $text($dom($ergebnis)->querySelector('.alert')));
        T::check($hole('chef', SEITE)->querySelector("[data-review-item=\"{$typ}:{$id}:\"]") === null && $hole('chefzwei', SEITE)->querySelector("[data-review-item=\"{$typ}:{$id}:\"]") !== null, "{$art}: wartet nur noch auf die zweite Person");
        $ergebnis = $druecke('chefzwei', $hole('chefzwei', $adresse), 'button[value="approve"]');
        T::check(in_array($ergebnis['status'], [302, 303], true) && $status($tabelle, $id) === 'published', "{$art}: veröffentlicht", $text($dom($ergebnis)->querySelector('.alert')));
    }
    $ids = $php(<<<'PHP'
        $ids = [Stufen::fassung(Fassung::beitrag(), ['title' => 'Gestufte Fassung'])->id];
        foreach ([1, 2] as $mal) {
            $key = Fassung::inhalt('post/fr', ['status' => 'draft', 'title' => 'Nouveau titre']);
            $antwort = CMS\Services\Content\Approval\ApprovalRunService::getInstance()->submitTranslation('post', $key->id, 'fr', Fassung::als('autor'));
            if (!$antwort['success']) {
                throw new RuntimeException($antwort['error']);
            }
            $ids[] = $key->id;
        }

        return $ids;
    PHP);
    foreach (['chef', 'chefzwei'] as $konto) {
        $ergebnis = $druecke($konto, $hole($konto, SEITE . "?type=post&id={$ids[0]}"), 'button[value="approve"]');
        T::check(in_array($ergebnis['status'], [302, 303], true), "Arbeitsfassung: {$konto} gibt frei", $text($dom($ergebnis)->querySelector('.alert')));
        $ergebnis = $druecke($konto, $hole($konto, SEITE . "?type=post&locale=fr&id={$ids[1]}"), 'button[value="approve"]');
        T::check(in_array($ergebnis['status'], [302, 303], true), "Sprachfassung: {$konto} gibt frei", $text($dom($ergebnis)->querySelector('.alert')));
    }
    T::same(['Gestufte Fassung', 'published'], [$pdo->query("SELECT title FROM cms_posts WHERE id = {$ids[0]}")->fetchColumn(), $pdo->query("SELECT status FROM cms_content_translations WHERE entity_type = 'post' AND locale = 'fr' AND entity_id = {$ids[1]}")->fetchColumn()], 'beides veröffentlicht');
    $seite = $hole('chef', SEITE . "?type=post&locale=fr&id={$ids[2]}");
    T::check(str_contains($text($seite->querySelector('h1')), 'Nouveau titre') && $seite->getElementById('contentNotes-fr') !== null && $seite->getElementById('contentNotes-de') === null, 'Sprachfassung mit ihren Notizen');
    T::check(in_array($druecke('chef', $seite, 'button[value="return"]', ['comment' => 'Encore'])['status'], [302, 303], true) && str_contains($text($hole('autor', SEITE . "?type=post&locale=fr&id={$ids[2]}")->querySelector('.cms-workflow-history')), 'Encore'), 'Sprachfassung zurückgegeben');
    $id = $php("return Stufen::eingereicht('post')->id;");
    T::check(in_array('emergency', $knoepfe($hole('bernd', SEITE . "?type=post&id={$id}")), true), 'Notfallfreigabe nur für Admins');
    $ergebnis = $druecke('bernd', $hole('bernd', SEITE . "?type=post&id={$id}"), 'button[value="emergency"]', ['comment' => '']);
    T::check($ergebnis['status'] === 200 && $status('posts', $id) === 'pending', 'ohne Begründung keine Notfallfreigabe');
    $ergebnis = $druecke('bernd', $dom($ergebnis), 'button[value="emergency"]', ['comment' => 'Sicherheitshinweis muss sofort raus']);
    T::check(in_array($ergebnis['status'], [302, 303], true) && $status('posts', $id) === 'published', 'mit Begründung veröffentlicht', $text($dom($ergebnis)->querySelector('.alert')));
});
