<?php
/** Jede Schicht der Schreibsperre für sich (T454-40), die Suche mit Zeitlimit (T454-41) und der Neuaufbau der Verbindung (T454-42). */

declare(strict_types=1);

/** @var Ansicht $a */

T::run('Erlaubte und gesperrte Anweisungen', static function () use ($a): void {
    $lesen = [
        'SELECT 1', ' select * from cms_users', '(SELECT 1) UNION (SELECT 2)', 'SHOW TABLES', 'DESCRIBE cms_users', 'DESC cms_users', 'EXPLAIN SELECT 1', "SET NAMES utf8mb4", "SET time_zone = '+02:00'",
        'SET STATEMENT max_statement_time=1.000 FOR SELECT 1', 'SELECT /*+ MAX_EXECUTION_TIME(100) */ 1', "SELECT 'INSERT INTO x'",
    ];
    $schreiben = [
        "INSERT INTO cms_users (username) VALUES ('x')", 'UPDATE cms_users SET role = 1', 'DELETE FROM cms_users', 'REPLACE INTO cms_users (id) VALUES (1)', 'TRUNCATE TABLE cms_users', 'CREATE TABLE x (id INT)',
        'CREATE TEMPORARY TABLE x (id INT)', 'ALTER TABLE cms_users ADD x INT', 'DROP TABLE cms_users', 'RENAME TABLE cms_users TO x', 'CALL irgendwas()', "LOAD DATA INFILE 'x' INTO TABLE cms_users", 'LOCK TABLES cms_users WRITE',
        'SET GLOBAL read_only = 0', 'SET SESSION TRANSACTION READ WRITE', 'SET STATEMENT max_statement_time=1 FOR DELETE FROM cms_users', "SELECT 1 INTO OUTFILE '/tmp/x'", 'SELECT 1 INTO @a', '/* x */ DELETE FROM cms_users',
        "/*!50000 DELETE FROM cms_users */", '-- x' . "\n" . 'DELETE FROM cms_users', 'WITH x AS (SELECT 1) DELETE FROM cms_users', 'EXPLAIN ANALYZE DELETE FROM cms_users', 'OPTIMIZE TABLE cms_users', 'GRANT ALL ON *.* TO x', '', 'START TRANSACTION READ WRITE',
    ];
    $ergebnis = $a->php('melde(array_map(CMS\Http\ReadOnlyMode::allows(...), json_decode(' . var_export(json_encode([...$lesen, ...$schreiben]), true) . ')));');
    foreach ([...$lesen, ...$schreiben] as $i => $sql) {
        T::same($i < count($lesen), $ergebnis[$i] ?? null, str_replace("\n", ' ', $sql) ?: 'leere Anweisung');
    }
});

T::run('T454-40: Jede Schicht hält allein', static function () use ($a): void {
    $vorher = $a->tabellen();
    $ergebnis = $a->php(<<<'PHP'
        use CMS\Database;
        use CMS\Http\ReadOnlyMode;
        $db = Database::instance();
        $fang = static function (Closure $tun): string {
            try { $wert = $tun(); return is_bool($wert) ? ($wert ? 'true' : 'false') : get_debug_type($wert); } catch (Throwable $e) { return $e instanceof PDOException ? 'PDO ' . ($e->errorInfo[1] ?? $e->getCode()) : substr(strrchr('\\' . $e::class, '\\'), 1); }
        };
        $sql = "INSERT INTO cms_settings (option_name, option_value) VALUES ('schicht', '1')";
        $erg = [];
        // Ohne Sperre: alles bleibt beim Alten.
        $erg['vorher'] = $fang(static fn () => $db->insert('settings', ['option_name' => 'schicht_vorher', 'option_value' => '1']) > 0);
        $db->delete('settings', ['option_name' => 'schicht_vorher']);
        // Fachcode: wirkt, bevor die Datenbank überhaupt gefragt wird.
        ReadOnlyMode::enable();
        $erg['guard'] = $fang(static fn () => ReadOnlyMode::guard('Probe'));
        $erg['mail'] = $fang(static fn () => CMS\Services\MailService::getInstance()->sendDetailed('x@example.test', 'x', 'x')['success']);
        $erg['abruf'] = $fang(static fn () => CMS\Http\Client::getInstance()->get('https://example.test/')['success']);
        $erg['hinweis'] = CMS\Services\NotificationService::getInstance()->create(1, 'x', 'x', 'x');
        // Datenbankklasse und Verbindung.
        $db->enterReadOnlyMode();
        $pdo = $db->getPdo();
        foreach ([
            'insert' => static fn () => $db->insert('settings', ['option_name' => 'schicht', 'option_value' => '1']),
            'update' => static fn () => $db->update('settings', ['option_value' => 'x'], ['option_name' => 'site_title']),
            'delete' => static fn () => $db->delete('settings', ['option_name' => 'site_title']),
            'execute' => static fn () => $db->execute($sql),
            'prepare' => static fn () => $db->prepare($sql),
            'query' => static fn () => $db->query($sql),
            'get_row' => static fn () => $db->get_row($sql),
            'get_var' => static fn () => $db->get_var($sql),
            'get_results' => static fn () => $db->get_results($sql),
            'pdo_exec' => static fn () => $pdo->exec($sql),
            'pdo_query' => static fn () => $pdo->query($sql),
            'pdo_prepare' => static fn () => $pdo->prepare($sql),
            'pdo_wieder_schreibend' => static fn () => $pdo->exec('SET SESSION TRANSACTION READ WRITE'),
        ] as $name => $tun) { $erg[$name] = $fang($tun); }
        // Nur der Server: an beiden Prüfungen vorbei, einzeln, in einer Transaktion und als Strukturänderung.
        $roh = new ReflectionMethod(PDO::class, 'exec');
        $erg['server'] = $fang(static fn () => $roh->invoke($pdo, $sql));
        $pdo->beginTransaction();
        $erg['server_transaktion'] = $fang(static fn () => $roh->invoke($pdo, $sql));
        $erg['lesen_in_transaktion'] = (int) $db->get_var('SELECT COUNT(*) FROM cms_users') > 0;
        $pdo->rollBack();
        $erg['lesen'] = (int) $db->get_var('SELECT COUNT(*) FROM cms_users') > 0;
        // T454-42: getrennte Verbindung, neue Verbindung: weiter nur lesend.
        $alt = (int) $db->get_var('SELECT CONNECTION_ID()');
        (new ReflectionMethod($db, 'connect'))->invoke($db);
        $neu = $db->getPdo();
        $erg['neu_verbunden'] = (int) $db->get_var('SELECT CONNECTION_ID()') !== $alt;
        $erg['neu_klasse'] = $fang(static fn () => $db->execute($sql));
        $erg['neu_pdo'] = $fang(static fn () => $neu->exec($sql));
        $erg['neu_server'] = $fang(static fn () => $roh->invoke($neu, $sql));
        // Nebenwege ohne Datenbank.
        $cache = CMS\CacheManager::instance();
        $erg['cache'] = [$cache->set('schicht', 1), $cache->delete('schicht'), $cache->clear()];
        $erg['schema_einmal'] = false;
        $db->runSchemaOnce('probe', __FILE__, static function () use (&$erg): void { $erg['schema_einmal'] = true; });
        melde($erg);
        PHP);
    T::same('true', $ergebnis['vorher'] ?? null, 'ohne Sperre schreibt die Klasse');
    T::same(['ReadOnlyException', 'false', 'false', 0], [$ergebnis['guard'] ?? null, $ergebnis['mail'] ?? null, $ergebnis['abruf'] ?? null, $ergebnis['hinweis'] ?? null], 'Fachcode: guard(), Mail, Abruf nach außen, Benachrichtigung');
    foreach (['insert', 'update', 'delete'] as $name) {
        T::same('false', $ergebnis[$name] ?? null, 'Datenbankklasse: ' . $name . '()');
    }
    foreach (['execute', 'prepare', 'query'] as $name) {
        T::same('ReadOnlyException', $ergebnis[$name] ?? null, 'Datenbankklasse: ' . $name . '()');
    }
    foreach (['get_row', 'get_var', 'get_results'] as $name) {
        T::check(in_array($ergebnis[$name] ?? '', ['ReadOnlyException', 'null', 'array'], true), 'Datenbankklasse: ' . $name . '()', (string) ($ergebnis[$name] ?? ''));
    }
    foreach (['pdo_exec', 'pdo_query', 'pdo_prepare', 'pdo_wieder_schreibend', 'neu_klasse', 'neu_pdo'] as $name) {
        T::same('ReadOnlyException', $ergebnis[$name] ?? null, 'Verbindung: ' . $name);
    }
    foreach (['server', 'server_transaktion', 'neu_server'] as $name) {
        T::same('PDO 1792', $ergebnis[$name] ?? null, 'Server lehnt allein ab: ' . $name);
    }
    T::same([true, true, true], [$ergebnis['lesen'] ?? null, $ergebnis['lesen_in_transaktion'] ?? null, $ergebnis['neu_verbunden'] ?? null], 'Lesen geht weiter, auch nach dem Neuaufbau');
    T::same([[false, false, false], false], [$ergebnis['cache'] ?? null, $ergebnis['schema_einmal'] ?? null], 'Zwischenspeicher und Schemaläufe ruhen');
    T::same([], Ansicht::unterschiede($vorher, $a->tabellen()), 'keine Tabelle geändert');
});

T::run('T454-41: Suche mit Zeitlimit und ohne Index läuft in der Ansicht', static function () use ($a): void {
    $a->einfuegen('pages', ['title' => 'Zugluft im Serverraum', 'slug' => 'zugluft', 'content' => 'Zugluft stört die Messung.', 'status' => 'published', 'author_id' => 1]);
    $vorher = (int) $a->wert('SELECT COUNT(*) FROM cms_search_queries');
    $a->laufend();
    $antwort = $a->holen('/search?q=Zugluft');
    T::same(200, $antwort['status'], 'Suche antwortet');
    T::check(str_contains($antwort['body'], 'Zugluft im Serverraum'), 'Treffer gefunden');
    T::same($vorher, (int) $a->wert('SELECT COUNT(*) FROM cms_search_queries'), 'Suchbegriff nicht gespeichert');
    T::same(['method' => 'GET', 'path' => '/search', 'result' => 'allowed'], $a->letzterAufruf(), 'Begriff steht nicht im Protokoll');
    $a->beenden();
});
