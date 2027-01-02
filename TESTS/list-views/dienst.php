<?php
/** Teil von list-views: Zuordnung, Abfragen, Sortierungen und gespeicherte Ansichten im Prozess der Installation. */

declare(strict_types=1);

T::run('T454-10: Ohne Ansicht keine zusätzliche Abfrage', static function () use ($php): void {
    $zahlen = $php('admin', <<<'PHP'
        use CMS\Services\AdminLists\{ListRegistry, ListStateResolver, ListViewService};
        $db = CMS\Database::instance();
        CMS\Services\OptionStore::getInstance()->get('site_name');
        CMS\Services\Content\Types\ContentTypeRepository::getInstance()->byKey('notiz');
        $frage = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value;
        $zahlen = [];
        foreach ([...ListRegistry::KEYS, 'content-entries:notiz'] as $liste) {
            foreach ([[], ['sort' => 'title', 'status' => 'draft', 'per_page' => '100', 'cols' => 'status,unbekannt'], ['view' => '0']] as $adresse) {
                $vorher = $frage();
                $stand = ListStateResolver::resolve(ListRegistry::get($liste), $adresse, 1);
                $zahlen[$liste][] = $frage() - $vorher - 1;
            }
        }

        return $zahlen + ['benutzt' => ListViewService::getInstance()->used()];
    PHP);
    foreach (LISTEN as $liste => $ignoriert) {
        T::same([0, 0, 0], $zahlen[$liste] ?? null, "{$liste}: keine Abfrage");
    }
    T::same(false, $zahlen['benutzt'], 'Merker fehlt nach der Installation');
});

T::run('Angaben der Adresse: nur Werte aus der Zuordnung', static function () use ($php): void {
    $werte = $php('admin', <<<'PHP'
        use CMS\Services\AdminLists\{ListRegistry, ListStateResolver};
        $posts = ListRegistry::get('posts');
        $ordnung = static fn (array $adresse, string $liste = 'posts'): string => ListStateResolver::resolve(ListRegistry::get($liste), $adresse, 1)->orderSql();
        $boese = ListStateResolver::resolve($posts, ['sort' => 'p.id; DROP TABLE x', 'status' => ['a'], 'category' => '1 OR 1=1', 'per_page' => '9999', 'cols' => "slug,x' OR 1", 'q' => str_repeat('ä', 300), 'view' => '-1'], 1);

        return [
            'vorgabe' => array_map(static fn (string $liste): string => $ordnung([], $liste), [...ListRegistry::KEYS, 'content-entries:notiz']),
            'titel' => [$ordnung(['sort' => 'title']), $ordnung(['sort' => '-title'])],
            'papierkorb' => [$ordnung(['sort' => 'title', 'status' => 'trash']), $ordnung(['status' => 'trash'], 'content-entries:notiz')],
            'boese' => [$boese->orderSql(), array_filter([$boese->filter('status'), $boese->filter('category')]), $boese->perPage, $boese->columns, mb_strlen($boese->filter('q'))],
            'unbekannt' => [$ordnung(['sort' => '--title']), $ordnung(['sort' => 'quatsch']), ListRegistry::get('quatsch'), ListRegistry::get('content-entries:fehlt'), ListRegistry::get('content-entries:')],
            'adresse' => [
                ListStateResolver::resolve($posts, [], 1)->url(),
                ListStateResolver::resolve($posts, ['status' => 'draft', 'per_page' => '50', 'sort' => '-created', 'sponsored' => '', 'category' => '0'], 1)->url(),
                ListStateResolver::resolve($posts, ['status' => 'draft'], 1)->url(['sort' => 'title', 'page' => 2]),
                ListStateResolver::resolve($posts, ['cols' => 'none'], 1)->url(),
            ],
        ];
    PHP);
    T::same(['p.created_at DESC, p.id DESC', 'p.created_at DESC, p.id DESC', 'u.created_at DESC, u.id DESC', 'c.post_date DESC, c.id DESC', 'o.created_at DESC, o.id DESC', 'issued_at DESC, id DESC', 'e.updated_at DESC, e.id DESC'], $werte['vorgabe'], 'T454-10: Vorgaben wie 4.5.3');
    T::same(['p.title ASC, p.id ASC', 'p.title DESC, p.id DESC'], $werte['titel'], 'Nummer als zweites Feld, gleiche Richtung');
    T::same(['p.trashed_at DESC, p.id DESC', 'e.trashed_at DESC, e.id DESC'], $werte['papierkorb'], 'T454-16: Papierkorb nach dem Löschen');
    T::same(['p.created_at DESC, p.id DESC', [], 50, ['slug'], 120], $werte['boese'], 'fremde Werte fallen weg');
    T::same(['p.created_at DESC, p.id DESC', 'p.created_at DESC, p.id DESC', null, null, null], $werte['unbekannt'], 'unbekannte Sortierung und Liste');
    T::same(['/admin/posts', '/admin/posts?status=draft', '/admin/posts?status=draft&sort=title&page=2', '/admin/posts?cols=none'], $werte['adresse'], 'Adressen nennen nur Abweichungen');
});

T::run('T454-11: Jede Sortierung zeigt jede Zeile genau einmal', static function () use ($php, $pdo): void {
    $listen = $php('admin', <<<'PHP'
        use CMS\Services\AdminLists\ListRegistry;
        require_once ABSPATH . 'admin/modules/posts/PostsModule.php';
        require_once ABSPATH . 'admin/modules/pages/PagesModule.php';
        require_once ABSPATH . 'admin/modules/users/UsersModule.php';
        require_once ABSPATH . 'admin/modules/comments/CommentsModule.php';
        require_once ABSPATH . 'admin/modules/subscriptions/OrdersModule.php';
        $typ = CMS\Services\Content\Types\ContentTypeRepository::getInstance()->byKey('notiz');
        $seite = [
            'posts' => static fn (): array => (new PostsModule())->getListData()['posts'],
            'pages' => static fn (): array => (new PagesModule())->getListData()['pages'],
            'users' => static fn (): array => (new UsersModule())->getListData()['users'],
            'comments' => static fn (): array => (new CommentsModule())->getListData()['comments'],
            'orders' => static fn (): array => (new OrdersModule())->getData('', (int) $_GET['page'], 50, 1, $_GET['sort'])->toArray()['orders'],
            'invoices' => static fn (): array => CMS\Services\Payments\InvoiceService::getInstance()->listInvoices([], 50, 50 * ((int) $_GET['page'] - 1), $_GET['sort']),
            'content-entries:notiz' => static fn (): array => CMS\Services\Content\Types\ContentEntryRepository::getInstance()->adminList($typ, [], (int) $_GET['page'], 50, $_GET['sort'])['items'],
        ];
        $listen = [];
        foreach ($seite as $liste => $hole) {
            foreach (array_keys(ListRegistry::get($liste)->sorts) as $feld) {
                foreach ([$feld, '-' . $feld] as $sort) {
                    for ($nummer = 1; $nummer <= 3; $nummer++) {
                        $_GET = ['sort' => $sort, 'page' => (string) $nummer, 'per_page' => '50'];
                        $listen[$liste][$sort] = [...$listen[$liste][$sort] ?? [], ...array_map(intval(...), array_column($hole(), 'id'))];
                    }
                }
            }
        }

        return $listen;
    PHP);
    $ordnung = [
        'posts' => ['posts', ['created' => 'created_at', 'updated' => 'updated_at', 'title' => 'title', 'status' => 'status']],
        'pages' => ['pages', ['created' => 'created_at', 'updated' => 'updated_at', 'title' => 'title', 'status' => 'status']],
        'content-entries:notiz' => ['content_entries', ['updated' => 'updated_at', 'title' => 'title', 'status' => 'status']],
        'users' => ['users', ['registered' => 'created_at', 'name' => 'username', 'email' => 'email', 'role' => 'role', 'status' => 'status']],
        'comments' => ['comments', ['date' => 'post_date']],
        'orders' => ['orders', ['created' => 'created_at', 'amount' => 'total_amount', 'status' => 'status']],
        'invoices' => ['invoices', ['date' => 'issued_at', 'number' => 'invoice_number', 'gross' => 'gross_total']],
    ];
    foreach ($ordnung as $liste => [$tabelle, $felder]) {
        foreach ($felder as $schluessel => $spalte) {
            foreach (['' => 'ASC', '-' => 'DESC'] as $minus => $richtung) {
                $alle = array_map(intval(...), $pdo->query("SELECT id FROM cms_{$tabelle} ORDER BY {$spalte} {$richtung}, id {$richtung}")->fetchAll(PDO::FETCH_COLUMN));
                T::same($alle, $listen[$liste][$minus . $schluessel] ?? null, "{$liste} {$minus}{$schluessel}: drei Seiten, vollständig und in Folge");
            }
        }
    }
});

T::run('T454-12: Veraltete und veränderte Ansichten', static function () use ($php, $pdo): void {
    $pdo->exec("INSERT INTO cms_admin_list_views (id, site_id, user_id, list_key, name, is_shared, state_json, created_at, updated_at) VALUES
        (901, 1, 1, 'posts', 'Kategorie weg', 0, '{\"filters\":{\"category\":\"999\",\"status\":\"draft\"},\"sort\":\"title\"}', NOW(), NOW()),
        (902, 1, 1, 'posts', 'Verändert', 0, '{\"filters\":{\"status\":\"x'' OR 1=1\",\"fremd\":\"1\",\"q\":[1]},\"sort\":\"p.id\",\"per_page\":7,\"columns\":[\"slug\",\"unbekannt\",{}]}', NOW(), NOW()),
        (903, 1, 1, 'posts', 'Kaputt', 0, '{nicht lesbar', NOW(), NOW()),
        (904, 1, 1, 'users', 'Suche untergeschoben', 0, '{\"filters\":{\"q\":\"person@example.test\",\"role\":\"gibtesnicht\"}}', NOW(), NOW()),
        (905, 1, 1, 'posts', 'Felder falsch', 0, '{\"filters\":\"x\",\"sort\":[],\"per_page\":{},\"columns\":\"slug\"}', NOW(), NOW())");
    $staende = $php('admin', <<<'PHP'
        use CMS\Services\AdminLists\{ListRegistry, ListStateResolver};
        $aus = [];
        foreach ([901 => 'posts', 902 => 'posts', 903 => 'posts', 904 => 'users', 905 => 'posts', 906 => 'posts'] as $id => $liste) {
            $stand = ListStateResolver::resolve(ListRegistry::get($liste), ['view' => (string) $id], 1);
            $aus[$id] = [array_filter($stand->filters), $stand->sort, $stand->perPage, $stand->columns, $stand->notices, $stand->changed()];
        }

        return $aus;
    PHP);
    T::same([['status' => 'draft'], 'title', 50, null, ['Die Kategorie dieser Ansicht gibt es nicht mehr. Du siehst die Liste ohne diesen Filter.'], false], $staende[901], 'gelöschte Kategorie: Hinweis, übriger Filter bleibt');
    $hinweis = ['Einige Angaben dieser Ansicht gelten nicht mehr und wurden weggelassen.'];
    T::same([[], '-created', 50, ['slug'], $hinweis, false], $staende[902], 'veränderter Zustand: nur gültige Angaben');
    T::same([[], '-created', 50, null, $hinweis, false], $staende[903], 'unlesbarer Zustand: Vorgabe');
    T::same([[], '-registered', 25, null, ['Einen Filterwert dieser Ansicht gibt es nicht mehr. Du siehst die Liste ohne diesen Filter.', ...$hinweis], false], $staende[904], 'untergeschobener Suchbegriff und unbekannte Rolle fallen weg');
    T::same([[], '-created', 50, null, $hinweis, false], $staende[905], 'falsche Datentypen: Vorgabe');
    T::same([[], '-created', 50, null, ['Diese Ansicht gibt es nicht. Du siehst die Liste ohne Ansicht.'], false], $staende[906], 'unbekannte Ansicht');
    $pdo->exec('DELETE FROM cms_admin_list_views');
});

T::run('Speichern: Grenzen, Namen, Inhalt', static function () use ($php, $pdo): void {
    $ergebnis = $php('admin', <<<'PHP'
        use CMS\Services\AdminLists\{ListRegistry, ListStateResolver, ListViewService};
        $dienst = ListViewService::getInstance();
        $posts = ListRegistry::get('posts');
        $stand = ListStateResolver::resolve($posts, ['status' => 'draft', 'sort' => 'title', 'cols' => 'status,slug', 'per_page' => '100', 'fremd' => 'x'], 1);
        $aus = [$dienst->create($stand, "  Meine\n Ansicht\u{200B} " . str_repeat('ü', 100), false, 1)];
        $aus[] = $dienst->create($stand, "  Meine\n Ansicht\u{200B} " . str_repeat('ü', 100), false, 1);
        $aus[] = $dienst->create($stand, " \n ", false, 1);
        for ($i = 2; $i <= 31; $i++) {
            $letzte = $dienst->create($stand, 'Nummer ' . $i, false, 1);
        }
        $aus[] = $letzte;
        $aus[] = $dienst->create($stand, 'Geteilt geht noch', true, 1);
        // Viele Spalten aus Plugins: über 8 KB lehnt der Dienst ab.
        $gross = new CMS\Services\AdminLists\ListState($posts, $stand->filters, 'title', 50, array_fill(0, 400, str_repeat('a', 40)));
        $aus[] = $dienst->create($gross, 'Zu groß', true, 1);

        return $aus;
    PHP);
    T::same([true, false, false, false, true, false], array_column($ergebnis, 'success'), 'Erfolg je Versuch', json_encode($ergebnis, JSON_UNESCAPED_UNICODE));
    T::same(['Eine Ansicht mit diesem Namen hast du schon.', 'Gib der Ansicht einen Namen.', 'Mehr als 30 Ansichten sind hier nicht möglich. Lösche zuerst eine.', 'Die Ansicht ist zu groß. Kürze den Suchbegriff oder wähle weniger Spalten.'], [$ergebnis[1]['message'], $ergebnis[2]['message'], $ergebnis[3]['message'], $ergebnis[5]['message']], 'Meldungen');
    $zeile = $pdo->query('SELECT * FROM cms_admin_list_views ORDER BY id LIMIT 1')->fetch();
    T::same([80, true], [mb_strlen($zeile['name']), str_starts_with($zeile['name'], 'Meine Ansicht ü')], 'Name auf 80 Zeichen, Steuerzeichen entfernt', $zeile['name']);
    T::same(['filters' => ['status' => 'draft'], 'sort' => 'title', 'per_page' => 100, 'columns' => ['slug', 'status']], json_decode($zeile['state_json'], true), 'nur bekannte Angaben, Spalten in fester Folge');
    T::same('1', $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'admin_list_views_used' AND autoload = 1")->fetchColumn(), 'Merker gesetzt');
    $pdo->exec('DELETE FROM cms_admin_list_views');
});

T::run('Spalten aus Plugins', static function () use ($php): void {
    $aus = $php('admin', <<<'PHP'
        use CMS\Services\AdminLists\{ListRegistry, ListState, ListStateResolver};
        $aufrufe = [];
        CMS\Hooks::addFilter('cms_admin_list_columns', static function (array $spalten, string $liste) use (&$aufrufe): array {
            return $liste !== 'posts' ? $spalten : $spalten + [
                'worte' => ['label' => 'Wörter', 'values' => static function (array $ids) use (&$aufrufe): array { $aufrufe[] = $ids; return [$ids[0] => '<b>12</b>']; }],
                'kaputt' => ['label' => 'Kaputt', 'values' => static fn (array $ids): array => throw new RuntimeException('Plugin')],
                'slug' => ['label' => 'Ersetzt', 'values' => static fn (): array => []],
                'Böse Spalte' => ['label' => 'X', 'values' => static fn (): array => []],
                'ohne' => ['label' => 'Ohne'],
            ];
        }, 10);
        $liste = ListRegistry::get('posts');
        $stand = ListStateResolver::resolve($liste, ['cols' => 'worte,slug,ohne'], 1);
        $extra = $stand->extraColumns([5, '7']);
        $kaputt = ListStateResolver::resolve($liste, ['cols' => 'kaputt'], 1)->extraColumns([5]);

        return [array_keys(ListRegistry::extraColumns($liste)), $stand->columns, ListState::extraHeaders($extra), ListState::extraCells($extra, 5), ListState::extraCells($extra, 7), $aufrufe, ListState::extraCells($kaputt, 5), ListStateResolver::resolve($liste, [], 1)->extraColumns([5]), count($aufrufe)];
    PHP);
    T::same([['worte', 'kaputt'], ['slug', 'worte']], [$aus[0], $aus[1]], 'nur gültige Spalten, keine eigene ersetzt');
    T::same(['<th scope="col" class="text-nowrap">Wörter</th>', '<td class="text-secondary">&lt;b&gt;12&lt;/b&gt;</td>', '<td class="text-secondary">–</td>'], [$aus[2], $aus[3], $aus[4]], 'Werte als Text');
    T::same([[[5, 7]], '<td class="text-secondary">–</td>', [], 1], [$aus[5], $aus[6], $aus[7], $aus[8]], 'ein Aufruf je Seite, Fehler im Plugin bleibt ohne Folgen, ungewählt ohne Aufruf');
});
