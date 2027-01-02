<?php
/** `browser.cjs` mit Playwright starten: Reiter „Bereiche“ und „Rechte prüfen“ mit Tastatur, axe und zwei Breiten, gesperrte Felder mit Skript. */

declare(strict_types=1);

T::run('Bedienung im Browser', static function () use ($r, $p, $kategorie, $typ): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $r->pdo->exec('DELETE FROM cms_role_content_rules');
    $r->pdo->exec('DELETE FROM cms_content_edit_locks');
    $r->php('CMS\\Services\\Content\\Access\\RuleFlags::recount(CMS\\Database::instance());');
    $p->anlegen('seo_team', 'post', ['name' => 'Nur SEO', 'actions' => ['edit'], 'field_mode' => 'selected', 'fields' => ['seo', 'excerpt']]);
    $p->anlegen('seo_team', 'page', ['name' => 'Nur SEO', 'actions' => ['edit'], 'field_mode' => 'selected', 'fields' => ['seo']]);
    $p->anlegen('seo_team', 'projekt', ['name' => 'Nur Titel', 'actions' => ['edit'], 'field_mode' => 'selected', 'fields' => ['title']]);
    $p->anlegen('nachrichten', 'post', ['name' => 'Text in News', 'category_mode' => 'selected', 'category_ids' => [$kategorie['news']], 'actions' => ['edit'], 'field_mode' => 'selected', 'fields' => ['text']]);

    // Jeder Block, den der Editor kennt: Der gesperrte Editor muss sie alle schreibgeschützt zeigen.
    $inhalt = json_encode(['time' => 1, 'version' => '2.30', 'blocks' => [
        ['id' => 'absatz0001', 'type' => 'paragraph', 'data' => ['text' => 'Gesperrter Text']],
        ['id' => 'titel00001', 'type' => 'header', 'data' => ['text' => 'Überschrift', 'level' => 2]],
        ['id' => 'liste00001', 'type' => 'list', 'data' => ['style' => 'unordered', 'items' => ['Eins', 'Zwei']]],
        ['id' => 'bild000001', 'type' => 'image', 'data' => ['file' => ['url' => '/assets/images/fehlt.jpg'], 'caption' => 'Bild']],
        ['id' => 'tabelle001', 'type' => 'table', 'data' => ['withHeadings' => false, 'content' => [['a', 'b'], ['c', 'd']]]],
    ]], JSON_UNESCAPED_UNICODE);
    $ids = [
        'post' => $r->inhalt('posts', 'Gesperrter Beitrag', 'sven', $kategorie['news'], ['content' => $inhalt, 'excerpt' => 'Alter Auszug', 'meta_title' => 'Alte Meta', 'slug_en' => 'locked-post']),
        'page' => $r->inhalt('pages', 'Gesperrte Seite', 'sven', null, ['content' => $inhalt, 'slug_en' => 'locked-page']),
        'projekt' => $r->einfuegen('content_entries', ['title' => 'Gesperrter Eintrag', 'slug' => 'gesperrt', 'status' => 'draft', 'author_id' => $r->id['sven'], 'content_type_id' => $typ, 'content' => $inhalt]),
    ];
    $vorher = $r->pdo->query('SELECT * FROM cms_posts WHERE id = ' . $ids['post'])->fetch(PDO::FETCH_ASSOC);
    putenv('CMS_RIGHTS_PASSWORD=' . Redaktion::PASSWORT);
    putenv('CMS_RIGHTS_ADMIN=' . json_encode([LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD]));
    $teil = static function (string $name) use ($node, $r, $ids, $kategorie): void {
        $zeilen = [];
        exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $r->site->base, $name, (string) json_encode($ids + $kategorie), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
        $fertig = false;
        foreach ($zeilen as $zeile) {
            $ergebnis = json_decode($zeile, true);
            if (is_array($ergebnis) && isset($ergebnis['label'])) {
                T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) ($ergebnis['detail'] ?? ''));
            } else {
                $fertig = $fertig || $zeile === 'fertig';
                if (str_starts_with($zeile, 'axe-core fehlt')) {
                    T::info($zeile);
                }
            }
        }
        T::check($code === 0 && $fertig, 'Ablauf „' . $name . '“ vollständig', implode("\n", array_slice($zeilen, -30)));
    };
    $teil('regeln');
    $regel = $p->regel((int) $r->wert("SELECT id FROM cms_role_content_rules WHERE name = 'Mit der Tastatur'"));
    T::same([[$kategorie['regional']], 'view,create,edit,publish,trash'], [$regel['kategorien'] ?? null, $regel['actions'] ?? null], 'Regel aus dem Browser gespeichert');

    $teil('editoren');
    $nachher = $r->pdo->query('SELECT * FROM cms_posts WHERE id = ' . $ids['post'])->fetch(PDO::FETCH_ASSOC);
    T::same('Neue Meta', $nachher['meta_title'], 'freies Feld im Browser gespeichert');
    T::same($vorher['content'], $nachher['content'], 'gesperrter Text byteweise gleich');
    T::same([$vorher['title'], $vorher['slug'], $vorher['category_id'], $vorher['excerpt']], [$nachher['title'], $nachher['slug'], $nachher['category_id'], $nachher['excerpt']], 'übrige Felder gleich');

    T::same(['Neuer Eintrag', $inhalt], $r->pdo->query('SELECT title, content FROM cms_content_entries WHERE id = ' . $ids['projekt'])->fetch(PDO::FETCH_NUM), 'Eintrag: Titel gespeichert, gesperrter Text gleich');

    $r->pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('language', 'en', 1) ON DUPLICATE KEY UPDATE option_value = 'en'");
    $teil('englisch');
    $r->pdo->exec("UPDATE cms_settings SET option_value = 'de' WHERE option_name = 'language'");
});
