<?php
/**
 * Rückfrage vor dem Löschen in den Listen mit eigener Sammelaktion: Feed-Quellen, Feed-Artikel, Feed-Bereiche, Benutzer, Kommentare und
 * „Papierkorb leeren“. Teil 1 sendet die Formulare wie ein Browser ohne JavaScript, Teil 2 klickt im Browser mit und ohne JavaScript.
 *
 * Gehört zu run.php; $site, $admin und die Hilfen $insert, $column, $get, $hidden, $text, $confirm, $after kommen von dort.
 */

declare(strict_types=1);

/** Liste ausfüllen und absenden, ohne JavaScript: Felder aus dem HTML, Ziel aus `action` oder die Adresse der Seite. */
$send = static function (string $path, string $form, string $action, array $ids, array $change = [], ?string $jar = null) use ($site, $admin, $hidden): array {
    $html = $site->request($path, $jar ?? $admin)['body'];
    $tag = preg_match('/<form[^>]+id="' . $form . '"[^>]*>/', $html, $m) === 1 ? $m[0] : '';
    T::check($tag !== '' && str_contains($html, 'name="ids[]"') && preg_match('/form="' . $form . '"/', $html) === 1, $form . ': Formular und zugehörige Kästchen');
    $target = preg_match('/ action="([^"]*)"/', $tag, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES) : $path;

    return $site->request($target, $jar ?? $admin, $change + ['bulk_action' => $action, 'ids' => array_map('strval', $ids)] + $hidden($html, 'id="' . $form . '"'));
};
/** „Abbrechen“ oder „Zurück zur Liste“ der Zwischenseite. */
$cancel = static fn (array $asked): string => preg_match('/<a class="btn btn-outline-secondary" href="([^"]*)">(?:Abbrechen|Zurück zur Liste)/', $asked['body'], $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES) : '';
$query = static function (string $url): array {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $values);
    ksort($values);

    return $values;
};
$asks = static function (array $asked, string $title, array $names, string $label) use ($text): void {
    $page = $text($asked['body']);
    T::check($asked['status'] === 200 && str_contains($asked['body'], 'data-bulk-confirm') && str_contains($asked['body'], '</html>'), $label . ': Zwischenseite', $asked['status'] . ' ' . $asked['location']);
    T::check(str_contains($page, $title), $label . ': Anzahl', mb_substr($page, 0, 400));
    T::same([], array_values(array_filter($names, static fn (string $name): bool => !str_contains($page, $name))), $label . ': alle Namen');
    T::same(1, substr_count($asked['body'], '<h1'), $label . ': eine Hauptüberschrift');
};

/** Zwei Bereiche, je Aufruf frische Quellen und Artikel. @return array{cat: string, sources: list<string>, items: list<string>} */
$feeds = static function (int $sources = 3, int $items = 3) use ($insert, $site): array {
    $pdo = $site->pdo();
    foreach (['items', 'sources', 'categories'] as $table) {
        $pdo->exec('DELETE FROM cms_feeds_' . $table);
    }
    $made = ['cat' => $insert('feeds_categories', ['name' => 'Technik', 'slug' => 'technik']), 'sources' => [], 'items' => []];
    for ($i = 1; $i <= $sources; $i++) {
        $made['sources'][] = $insert('feeds_sources', ['category_id' => $made['cat'], 'name' => 'Quelle <' . $i . '>', 'feed_url' => 'https://example.com/' . $i . '.xml', 'is_active' => 1]);
    }
    for ($i = 1; $i <= $items; $i++) {
        $made['items'][] = $insert('feeds_items', ['source_id' => $made['sources'][0], 'category_id' => $made['cat'], 'guid' => 'g' . $i, 'title' => 'Meldung ' . $i, 'pub_date' => '2027-01-01 10:00:00']);
    }

    return $made;
};

T::run('Feed-Quellen: Löschen fragt ohne JavaScript nach', static function () use ($feeds, $send, $asks, $cancel, $confirm, $after, $query, $column, $site, $admin, $hidden): void {
    $made = $feeds();
    $path = '/admin/settings?tab=feeds&section=sources&cat=' . $made['cat'] . '&status=active&q=Quelle';
    $list = ['cat' => $made['cat'], 'q' => 'Quelle', 'section' => 'sources', 'status' => 'active', 'tab' => 'feeds'];
    $count = static fn (): int => count($column('SELECT id FROM cms_feeds_sources'));
    $asked = $send($path, 'fdSourcesBulk', 'delete', [$made['sources'][0], $made['sources'][1]]);
    $asks($asked, '2 Quellen löschen?', ['Quelle <1>', 'Quelle <2>', 'Die Artikel dieser Quellen werden mitgelöscht.'], 'Quellen');
    T::same([3, 3], [$count(), count($column('SELECT id FROM cms_feeds_items'))], 'noch nichts gelöscht');
    T::same($list, $query($cancel($asked)), 'Abbrechen führt zur gefilterten Liste');
    $bad = $site->request('/admin/settings?tab=feeds&section=sources', $admin, ['csrf_token' => 'falsch'] + $hidden($asked['body'], 'data-bulk-confirm'));
    T::check($bad['status'] !== 200 && $count() === 3, 'Bestätigung ohne gültiges Token löscht nichts');
    $foreign = $site->request('/admin/settings?tab=feeds&section=sources', $admin, ['return' => 'https://example.net/'] + $hidden($send($path, 'fdSourcesBulk', 'deactivate', [])['body'], 'x') + ['action' => 'bulk_sources', 'csrf_token' => 'falsch']);
    T::check(!str_contains($foreign['location'], 'example.net'), 'fremde Rücksprungadresse wird ignoriert');

    $asked = $send($path, 'fdSourcesBulk', 'delete', [$made['sources'][0], $made['sources'][1]]);
    $site->pdo()->exec('DELETE FROM cms_feeds_sources WHERE id = ' . $made['sources'][1]);
    $response = $confirm($asked);
    T::same($list, $query($response['location']), 'Filter bleibt nach dem Bestätigen');
    $message = $after($response);
    T::check(str_contains($message, '1 Quellen samt Artikeln gelöscht. Einen Eintrag gab es nicht mehr.'), 'inzwischen verschwundene Quelle wird genannt', $message);
    T::same([[$made['sources'][2]], []], [array_map('strval', $column('SELECT id FROM cms_feeds_sources')), $column('SELECT id FROM cms_feeds_items')], 'nur die ausgewählten, samt Artikeln');

    $response = $send($path, 'fdSourcesBulk', 'deactivate', [$made['sources'][2]]);
    T::check($response['status'] === 303 && array_map('strval', $column('SELECT is_active FROM cms_feeds_sources')) === ['0'], 'Deaktivieren ohne Rückfrage');
    T::same($list, $query($response['location']), 'auch danach bleibt der Filter');
});

T::run('Feed-Artikel: Löschen fragt ohne JavaScript nach', static function () use ($feeds, $send, $asks, $cancel, $confirm, $after, $query, $column, $site): void {
    $made = $feeds(1, 55);
    $path = '/admin/settings?tab=feeds&section=items&source=' . $made['sources'][0] . '&q=Meldung&page=2';
    $list = ['page' => '2', 'q' => 'Meldung', 'section' => 'items', 'source' => $made['sources'][0], 'tab' => 'feeds'];
    $asked = $send($path, 'fdItemsBulk', 'delete', [$made['items'][0], $made['items'][1], '999999']);
    $asks($asked, '2 Artikel löschen?', ['Meldung 1', 'Meldung 2', '#999999', 'Wird ausgelassen: Gibt es nicht mehr.'], 'Artikel');
    T::check(!str_contains($asked['body'], 'value="999999"'), 'was es nicht mehr gibt, geht nicht mit');
    T::same(55, count($column('SELECT id FROM cms_feeds_items')), 'noch nichts gelöscht');
    T::same($list, $query($cancel($asked)), 'Abbrechen: Filter und Seite bleiben');
    $response = $confirm($asked);
    T::same($list, $query($response['location']), 'Bestätigen: Filter und Seite bleiben');
    T::check(str_contains($after($response), '2 Artikel gelöscht.') && count($column('SELECT id FROM cms_feeds_items')) === 53, 'gelöscht');

    $asked = $send($path, 'fdItemsBulk', 'delete', [$made['items'][2]]);
    $asks($asked, 'Einen Artikel löschen?', ['Meldung 3'], 'ein Artikel');
    $site->pdo()->exec('DELETE FROM cms_feeds_items WHERE id = ' . $made['items'][2]);
    $message = $after($confirm($asked));
    T::check(str_contains($message, 'Die ausgewählten Einträge gibt es nicht mehr.'), 'alles inzwischen verschwunden', $message);
    $asked = $send($path, 'fdItemsBulk', 'delete', ['999999']);
    T::check(str_contains($asked['body'], 'Nichts zu tun') && !preg_match('/<button type="submit" class="btn btn-danger"/', $asked['body']) && $query($cancel($asked)) === $list, 'nichts übrig: nur zurück zur Liste');
    $response = $send($path, 'fdItemsBulk', 'hide', [$made['items'][3]]);
    T::check($response['status'] === 303 && count($column('SELECT id FROM cms_feeds_items WHERE is_hidden = 1')) === 1, 'Ausblenden ohne Rückfrage');
});

T::run('Feed-Bereiche: Löschen fragt ohne JavaScript nach', static function () use ($feeds, $send, $asks, $confirm, $after, $column): void {
    $made = $feeds(1, 1);
    $asked = $send('/admin/settings?tab=feeds&section=categories', 'fdCategoriesBulk', 'delete', [$made['cat']]);
    $asks($asked, 'Einen Bereich löschen?', ['Technik', 'Quellen und Artikel dieser Bereiche werden mitgelöscht.'], 'Bereiche');
    T::same([$made['cat']], array_map('strval', $column('SELECT id FROM cms_feeds_categories')), 'noch nichts gelöscht');
    T::check(str_contains($after($confirm($asked)), '1 Bereiche gelöscht.') && $column('SELECT id FROM cms_feeds_categories') === [], 'gelöscht');
});

T::run('Benutzer: dauerhaft löschen fragt ohne JavaScript nach', static function () use ($site, $admin, $send, $asks, $cancel, $confirm, $after, $query, $column, $hidden): void {
    $pdo = $site->pdo();
    $site->request('/admin/data-requests', $admin); // legt die Tabelle der Datenschutzanträge an, die das Löschen mitführt
    $own = (string) $pdo->query("SELECT id FROM cms_users WHERE username = '" . LiveSite::ADMIN_USER . "'")->fetchColumn();
    $ids = [];
    foreach (range(1, 30) as $i) {
        $ids[$i] = (string) $site->createUser(sprintf('frage%02d', $i), 'Sicher-Passwort-1');
    }
    $exists = static fn (string ...$list): array => array_map('strval', $column('SELECT id FROM cms_users WHERE id IN (' . implode(',', $list) . ') ORDER BY id'));
    $path = '/admin/users?role=member&status=active&q=frage&page=2';
    $list = ['page' => '2', 'q' => 'frage', 'role' => 'member', 'status' => 'active'];

    $asked = $send($path, 'bulkFormUsers', 'hard_delete', [$ids[1], $ids[2], $own, '999999']);
    $asks($asked, '2 Benutzerkonten dauerhaft löschen?', ['frage01', 'frage02@example.test', 'Das ist Dein eigenes Konto.', 'Dieses Konto gibt es nicht mehr.'], 'Benutzer');
    T::same([$own, $ids[1], $ids[2]], $exists($ids[1], $ids[2], $own), 'noch niemand gelöscht');
    T::check(!str_contains($asked['body'], 'name="ids[]" value="' . $own . '"'), 'eigenes Konto geht nicht mit');
    T::same($list, $query($cancel($asked)), 'Abbrechen: Filter und Seite bleiben');
    $pdo->exec('DELETE FROM cms_users WHERE id = ' . $ids[2]);
    $response = $confirm($asked);
    T::same($list, $query($response['location']), 'Bestätigen: Filter und Seite bleiben');
    $message = $after($response);
    T::check(str_contains($message, '1 Benutzer verarbeitet. Ein Konto gab es nicht mehr.') && $exists($ids[1], $ids[2], $own) === [$own], 'gelöscht, verschwundenes Konto genannt', $message);

    // Der Schutz gilt beim Bestätigen neu: eigenes Konto (hier zugleich der letzte Administrator) in die Zwischenseite geschmuggelt.
    $asked = $send($path, 'bulkFormUsers', 'hard_delete', [$ids[3]]);
    T::same(['1'], array_map('strval', $column("SELECT COUNT(*) FROM cms_users WHERE role = 'admin'")), 'es gibt nur einen Administrator');
    $message = $after($confirm(['body' => str_replace('name="ids[]" value="' . $ids[3] . '"', 'name="ids[]" value="' . $own . '"', $asked['body'])] + $asked));
    T::check(str_contains($message, 'eigene Benutzer darf nicht') && $exists($own, $ids[3]) === [$own, $ids[3]], 'eigenes Konto und letzter Administrator bleiben', $message);
    $asked = $send($path, 'bulkFormUsers', 'hard_delete', [$ids[3]]);
    $bad = $site->request('/admin/users', $admin, ['csrf_token' => 'falsch'] + $hidden($asked['body'], 'data-bulk-confirm'));
    T::check($bad['status'] !== 200 && $exists($ids[3]) === [$ids[3]], 'Bestätigung ohne gültiges Token löscht nichts');

    // Rechte fehlen beim Bestätigen: Das zweite Konto war beim Anzeigen noch Administrator.
    $second = (string) $site->createUser('zweiteradmin', 'Sicher-Passwort-1', 'admin');
    $jar = (string) $site->login('zweiteradmin', 'Sicher-Passwort-1');
    $asked = $send($path, 'bulkFormUsers', 'hard_delete', [$ids[3]], [], $jar);
    T::check(str_contains($asked['body'], 'data-bulk-confirm'), 'zweiter Administrator sieht die Rückfrage', $asked['status'] . ' ' . $asked['location']);
    $pdo->exec("UPDATE cms_users SET role = 'member' WHERE id = " . $second);
    $site->request('/admin/users', $jar, $hidden($asked['body'], 'data-bulk-confirm'));
    T::same([$ids[3]], $exists($ids[3]), 'ohne Recht wird beim Bestätigen nichts gelöscht');

    $response = $send($path, 'bulkFormUsers', 'deactivate', [$ids[3]]);
    T::check($response['status'] === 303 && $column('SELECT status FROM cms_users WHERE id = ' . $ids[3]) === ['inactive'] && $query($response['location']) === $list, 'Deaktivieren ohne Rückfrage, Filter bleibt');
    T::check(str_contains($after($send('/admin/users', 'bulkFormUsers', 'deactivate', [$ids[3], '999999'])), 'Mindestens ein ausgewählter Benutzer existiert nicht mehr.'), 'andere Aktionen bleiben bei ganz oder gar nicht');
});

/** @return list<string> */
$comments = static function (int $count, string $status) use ($insert, $site): array {
    $site->pdo()->exec('DELETE FROM cms_comments');

    return array_map(static fn (int $i): string => $insert('comments', ['post_id' => 1, 'author' => 'Autorin ' . $i, 'author_email' => 'a' . $i . '@example.com', 'content' => 'Text <b>' . $i . '</b> zum Beitrag', 'status' => $status, 'post_date' => '2027-01-01 10:00:00']), range(1, $count));
};

T::run('Kommentare: endgültig löschen fragt ohne JavaScript nach', static function () use ($site, $admin, $comments, $send, $asks, $cancel, $confirm, $after, $query, $column, $hidden): void {
    $ids = $comments(30, 'spam');
    $count = static fn (): int => count($column('SELECT id FROM cms_comments'));
    $path = '/admin/comments?status=spam&q=Autorin&per_page=20&page=2&content_view=full';
    $list = ['content_view' => 'full', 'page' => '2', 'per_page' => '20', 'q' => 'Autorin', 'status' => 'spam'];
    $asked = $send($path, 'bulkForm', 'delete', [$ids[0], $ids[1], $ids[2], '999999']);
    $asks($asked, '3 Kommentare endgültig löschen?', ['Autorin 1', 'zum Beitrag', 'Diesen Kommentar gibt es nicht mehr.'], 'Kommentare');
    T::same(30, $count(), 'noch nichts gelöscht');
    T::same($list, $query($cancel($asked)), 'Abbrechen: Filter, Seite und Anzahl bleiben');
    $site->pdo()->exec('DELETE FROM cms_comments WHERE id = ' . $ids[1]);
    $response = $confirm($asked);
    T::same($list, $query($response['location']), 'Bestätigen: Filter, Seite und Anzahl bleiben');
    $message = $after($response);
    T::check(str_contains($message, '2 Kommentar(e) gelöscht. Einen Kommentar gab es nicht mehr.') && $count() === 27, 'gelöscht, verschwundener genannt', $message);

    $asked = $send($path, 'bulkForm', 'delete', [$ids[3]]);
    $bad = $site->request('/admin/comments', $admin, ['csrf_token' => 'falsch'] + $hidden($asked['body'], 'data-bulk-confirm'));
    T::check($bad['status'] !== 200 && $count() === 27, 'Bestätigung ohne gültiges Token löscht nichts');
    $response = $send($path, 'bulkForm', 'trash', [$ids[3]]);
    T::check($response['status'] === 303 && $column('SELECT status FROM cms_comments WHERE id = ' . $ids[3]) === ['trash'] && $query($response['location']) === $list, 'Papierkorb ohne Rückfrage, Filter bleibt');
    $many = $send($path, 'bulkForm', 'delete', range(1, 201));
    T::check(str_contains($after($many), 'Zu viele Kommentare ausgewählt.') && $count() === 27, 'Obergrenze gilt vor der Rückfrage');
});

T::run('Kommentare: Papierkorb leeren fragt ohne JavaScript nach', static function () use ($site, $admin, $comments, $get, $hidden, $asks, $cancel, $confirm, $after, $column): void {
    $comments(52, 'trash');
    $path = '/admin/comments?status=trash';
    $empty = static fn (): array => $site->request('/admin/comments', $admin, $hidden($get($path), 'id="emptyTrashForm"'));
    $asked = $empty();
    $asks($asked, 'Papierkorb leeren und 52 Kommentare endgültig löschen?', ['Autorin 52', 'Dazu kommen 2 weitere Kommentare.'], 'Papierkorb');
    T::same(52, count($column('SELECT id FROM cms_comments')), 'noch nichts gelöscht');
    T::same($path, $cancel($asked), 'Abbrechen führt in den Papierkorb');
    $response = $confirm($asked);
    T::check(str_contains($response['location'], 'status=trash') && str_contains($after($response), '52 Kommentar(e) endgültig gelöscht.') && $column('SELECT id FROM cms_comments') === [], 'geleert');
    $comments(1, 'trash');
    $asked = $empty();
    $site->pdo()->exec('DELETE FROM cms_comments');
    T::check(str_contains($after($confirm($asked)), 'Der Papierkorb ist bereits leer.'), 'inzwischen leer');
});

T::run('Manipulierte Auswahl, doppelt abgeschickt, Konto inzwischen ohne Recht', static function () use ($site, $admin, $feeds, $comments, $send, $hidden, $column): void {
    $pdo = $site->pdo();
    $lists = [
        'Quellen' => ['/admin/settings?tab=feeds&section=sources', 'fdSourcesBulk', 'delete', 'cms_feeds_sources', static fn (): array => $feeds()['sources']],
        'Artikel' => ['/admin/settings?tab=feeds&section=items', 'fdItemsBulk', 'delete', 'cms_feeds_items', static fn (): array => $feeds()['items']],
        'Benutzer' => ['/admin/users?q=manipuliert', 'bulkFormUsers', 'hard_delete', 'cms_users', static fn (): array => array_map(static fn (int $i): string => (string) $site->createUser('manipuliert' . $i . bin2hex(random_bytes(3)), 'Sicher-Passwort-1'), [1, 2, 3])],
        'Kommentare' => ['/admin/comments?status=spam', 'bulkForm', 'delete', 'cms_comments', static fn (): array => $comments(3, 'spam')],
    ];
    foreach ($lists as $label => [$path, $form, $action, $table, $make]) {
        $count = static fn (): int => count($column('SELECT id FROM ' . $table));
        $ids = $make();
        // Kennung 1 und 100 gibt es; aus „1 OR 1=1“, „1e2“ und einem Feld im Feld darf keine davon werden.
        foreach ([1 => $ids[1], 100 => $ids[2]] as $fixed => $old) {
            if ((int) $pdo->query('SELECT COUNT(*) FROM ' . $table . ' WHERE id = ' . $fixed)->fetchColumn() === 0) {
                $pdo->exec('UPDATE ' . $table . ' SET id = ' . $fixed . ' WHERE id = ' . $old);
            }
        }
        $before = $count();
        $html = $site->request($path, $admin)['body'];
        foreach ([[], ['1 OR 1=1'], ['1e2'], ['1.5'], ['-1'], ['0'], ['99999999999999999999'], [['1']], '1'] as $value) {
            $response = $site->request($path, $admin, ['bulk_action' => $action, 'ids' => $value, 'bulk_confirmed' => '1', 'csrf_token' => LiveSite::csrfToken($site->request($path, $admin)['body'], 'id="' . $form . '"')] + $hidden($html, 'id="' . $form . '"'));
            T::same([303, $before], [$response['status'], $count()], $label . ': nichts gelöscht bei ' . json_encode($value));
        }
        foreach ([['1'], 'true', '2'] as $value) {
            T::check(str_contains($send($path, $form, $action, [$ids[0]], ['bulk_confirmed' => $value])['body'], 'data-bulk-confirm') && $count() === $before, $label . ': nur genau „1“ gilt als bestätigt, nicht ' . json_encode($value));
        }

        $fields = $hidden($send($path, $form, $action, [$ids[0]])['body'], 'data-bulk-confirm');
        $site->request($path, $site->newJar(), $fields);
        T::same($before, $count(), $label . ': ohne Anmeldung nichts gelöscht');
        $site->request($path, $admin, $fields);
        $again = $site->request($path, $admin, $fields);
        T::same([$before - 1, 303], [$count(), $again['status']], $label . ': doppelt abgeschickt wirkt einmal');

        $name = 'kurzadmin' . bin2hex(random_bytes(3));
        $helper = (string) $site->createUser($name, 'Sicher-Passwort-1', 'admin');
        $jar = (string) $site->login($name, 'Sicher-Passwort-1');
        $left = $make();
        $fields = $hidden($send($path, $form, $action, [$left[0]], [], $jar)['body'], 'data-bulk-confirm');
        T::same([$left[0]], $fields['ids'] ?? null, $label . ': zweites Konto sieht die Rückfrage');
        $pdo->exec('DELETE FROM cms_users WHERE id = ' . $helper);
        $site->request($path, $jar, $fields);
        T::same(1, count($column('SELECT id FROM ' . $table . ' WHERE id = ' . $left[0])), $label . ': inzwischen gelöschtes Konto löscht nichts mehr');
    }
});

T::run('Im Browser: eine Rückfrage, mit und ohne JavaScript', static function () use ($site, $feeds, $comments, $column): void {
    $root = trim((string) shell_exec('npm root -g 2>/dev/null'));
    $run = static function (string $list, string $mode, string $path, string $form, string $action, array $ids) use ($site, $root): array {
        $command = 'NODE_PATH=' . escapeshellarg($root) . ' node ' . escapeshellarg(__DIR__ . '/loeschfrage.cjs');
        foreach ([$site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD, $mode, $path, $form, $action, implode(',', $ids), $list] as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }
        $output = trim((string) shell_exec($command . ' 2>&1'));
        $result = json_decode((string) substr((string) strrchr("\n" . $output, "\n"), 1), true);

        return is_array($result) ? $result : ['abort' => mb_substr($output, 0, 1500)];
    };
    $cases = [
        'quellen' => static function () use ($feeds): array {
            $made = $feeds();

            return ['/admin/settings?tab=feeds&section=sources&q=Quelle', 'fdSourcesBulk', 'delete', array_slice($made['sources'], 0, 2), 'cms_feeds_sources'];
        },
        'artikel' => static function () use ($feeds): array {
            $made = $feeds();

            return ['/admin/settings?tab=feeds&section=items&q=Meldung', 'fdItemsBulk', 'delete', array_slice($made['items'], 0, 2), 'cms_feeds_items'];
        },
        'benutzer' => static function () use ($site): array {
            static $n = 0;
            $n++;

            return ['/admin/users?q=klick', 'bulkFormUsers', 'hard_delete', [(string) $site->createUser('klick' . $n . 'a', 'Sicher-Passwort-1'), (string) $site->createUser('klick' . $n . 'b', 'Sicher-Passwort-1')], 'cms_users'];
        },
        'kommentare' => static fn (): array => ['/admin/comments?status=spam', 'bulkForm', 'delete', array_slice($comments(3, 'spam'), 0, 2), 'cms_comments'],
        'papierkorb' => static fn (): array => ['/admin/comments?status=trash', 'emptyTrashForm', '', $comments(2, 'trash'), 'cms_comments'],
    ];
    foreach ($cases as $name => $make) {
        foreach (['js' => [1, 0], 'ohne-js' => [0, 1]] as $mode => $expected) {
            [$path, $form, $action, $ids, $table] = $make();
            $left = static fn (): int => count($column('SELECT id FROM ' . $table . ' WHERE id IN (' . implode(',', $ids) . ')'));
            $result = $run($name, $mode . '-abbrechen', $path, $form, $action, $ids);
            if (str_contains((string) ($result['abort'] ?? ''), "Cannot find module 'playwright'")) {
                T::info('Browserteil übersprungen: node mit Playwright (Chromium) fehlt.');

                return;
            }
            T::same([$expected, [], 2], [$result['asked'] ?? $result, $result['errors'] ?? null, $left()], "{$name}, {$mode}: eine Rückfrage, Abbrechen löscht nichts");
            $result = $run($name, $mode . '-bestaetigen', $path, $form, $action, $ids);
            T::same([$expected, [], 0], [$result['asked'] ?? $result, $result['errors'] ?? null, $left()], "{$name}, {$mode}: eine Rückfrage, Bestätigen löscht");
            T::check(str_ends_with((string) ($result['url'] ?? ''), $path), "{$name}, {$mode}: zurück auf derselben Liste", (string) ($result['url'] ?? ''));
        }
    }
});
