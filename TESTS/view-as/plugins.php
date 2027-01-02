<?php
/** Hooks, Filter und Kacheln für Plugins; die ausgeschaltete Funktion kostet nichts. */

declare(strict_types=1);

/** @var Ansicht $a */

$probe = <<<'PHP_'
    use CMS\Hooks;
    foreach (['cms_view_as_started', 'cms_view_as_ended'] as $hook) {
        Hooks::addAction($hook, static function (mixed ...$werte) use ($hook): void {
            file_put_contents(ABSPATH . 'private/hooks.txt', $hook . ' ' . json_encode($werte) . "\n", FILE_APPEND);
            throw new RuntimeException('Plugin fällt aus');
        }, 10, 4);
    }
    Hooks::addFilter('cms_view_as_safe_routes', static fn (array $wege): array => [...$wege, '/stellen', '/member/plugin/lesend', '/admin/stellen', '/api/stellen', '/member/profile', 7]);
    Hooks::addAction('register_routes', static function (CMS\Router $router): void {
        $router->addRoute('GET', '/stellen', static function (): void { echo 'Stellen offen für ' . (CMS\Auth::getCurrentUser()->username ?? 'niemanden'); });
        $router->addRoute('GET', '/geheim', static function (): void { echo 'Plugin geheim'; });
        $router->addRoute('GET', '/admin/stellen', static function (): void { echo 'Plugin geheim'; });
        $router->addRoute('GET', '/kb', static function (): void { echo 'Plugin geheim'; });
        $router->addRoute('GET', '/schreibt', static function (): void { });
    });
    Hooks::addAction('member_dashboard_init', static function (CMS\Member\PluginDashboardRegistry $r): void {
        foreach (['lesend' => true, 'privat' => false] as $name => $offen) {
            $r->register(['plugin' => 'probe', 'slug' => $name, 'label' => 'Bereich ' . $name, 'render_callback' => static function () use ($name): void { echo 'Seite ' . $name; },
                'dashboard_widget' => ['title' => 'Kachel ' . $name, 'view_as_safe' => $offen, 'render_callback' => static fn (): string => '<p>Inhalt ' . $name . '</p>']]);
        }
    });
    Hooks::addFilter('member_dashboard_widgets', static fn (array $w): array => [...$w, ['title' => 'Filterkachel', 'html' => '<p>Filter privat</p>'], ['title' => 'Filterkachel', 'html' => '<p>Filter offen</p>', 'view_as_safe' => true]]);
    Hooks::addFilter('the_content', static function (mixed $inhalt): mixed {
        if (isset($_GET['schreiben'])) { CMS\Database::instance()->execute("UPDATE cms_users SET role = 'admin'"); }
        return $inhalt;
    });
    PHP_;
$a->plugin('probe', $probe);
$a->einfuegen('pages', ['title' => 'Pluginseite', 'slug' => 'pluginseite', 'content' => '<p>Text</p>', 'status' => 'published', 'author_id' => 1]);

T::run('Hooks: Beginn und Ende mit Angaben, ein Fehler im Plugin stört nicht', static function () use ($a): void {
    $id = $a->laufend();
    $a->beenden();
    $a->holen('/');
    T::same(['cms_view_as_started ' . json_encode([$id, 1, $a->mitglied]), 'cms_view_as_ended ' . json_encode([$id, 1, $a->mitglied, 'ended'])], file($a->site->dir . '/private/hooks.txt', FILE_IGNORE_NEW_LINES), 'jeder Hook genau einmal');
    T::same('[]', (string) ($a->wert("SELECT option_value FROM cms_settings WHERE option_name = 'plugins_paused'") ?: '[]'), 'Plugin läuft weiter');
});

T::run('Filter: nur gemeldete Seiten sind offen, gesperrte Bereiche bleiben es', static function () use ($a): void {
    T::same(200, $a->holen('/geheim')['status'], 'ohne Ansicht ist die Seite erreichbar');
    $a->laufend();
    T::same([200, 'Stellen offen für erika'], [$a->holen('/stellen')['status'], $a->holen('/stellen')['body']], 'gemeldet');
    T::same([200, true], [$a->holen('/member/plugin/lesend')['status'], str_contains($a->holen('/member/plugin/lesend')['body'], 'Seite lesend')], 'gemeldeter Bereich im Mitgliederbereich');
    foreach (['/geheim' => 'nicht gemeldet', '/admin/stellen' => 'Verwaltung trotz Meldung', '/member/plugin/privat' => 'Bereich nicht gemeldet', '/member/plugin/lesend/bearbeiten' => 'Unterseite nicht gemeldet', '/member/profile' => 'Seite des Kerns trotz Meldung', '/schreibt' => 'nicht gemeldet'] as $weg => $was) {
        $antwort = $a->holen($weg);
        T::check($antwort['status'] === 403 && !str_contains($antwort['body'], 'geheim') && !str_contains($antwort['body'], 'Seite privat'), $weg . ': ' . $was, (string) $antwort['status']);
        T::same('blocked', $a->letzterAufruf()['result'] ?? null, $weg . ': als gesperrt im Protokoll');
    }
    T::check(!str_contains($a->holen('/kb')['body'], 'Plugin geheim') , 'übernommene Adresse des Kerns öffnet kein Plugin');
    $a->beenden();
});

T::run('Kacheln: nur mit view_as_safe', static function () use ($a): void {
    $jar = (string) $a->site->login('erika', Ansicht::PASSWORT);
    $selbst = $a->holen('/member/dashboard', $jar)['body'];
    T::same([true, true, true, true], array_map(static fn (string $text): bool => str_contains($selbst, $text), ['Inhalt lesend', 'Inhalt privat', 'Filter offen', 'Filter privat']), 'das Mitglied sieht alle');
    $a->laufend();
    $ansicht = $a->holen('/member/dashboard')['body'];
    T::same([true, false, true, false], array_map(static fn (string $text): bool => str_contains($ansicht, $text), ['Inhalt lesend', 'Inhalt privat', 'Filter offen', 'Filter privat']), 'die Ansicht nur die gemeldeten');
    $a->beenden();
});

T::run('Ein Plugin, das schreiben will, endet auf der gesperrten Seite und wird nicht pausiert', static function () use ($a): void {
    $a->laufend();
    $antwort = $a->holen('/pluginseite?schreiben=1');
    T::check(in_array($antwort['status'], [200, 403], true), 'kein Fehler 500', (string) $antwort['status']);
    T::same('member', $a->wert('SELECT role FROM cms_users WHERE id = ?', [$a->mitglied]), 'nichts geschrieben');
    T::same('[]', (string) ($a->wert("SELECT option_value FROM cms_settings WHERE option_name = 'plugins_paused'") ?: '[]'), 'Plugin läuft weiter');
    // Fehlt die Datei eines aktiven Plugins, räumt erst die nächste normale Anfrage auf.
    $a->option('active_plugins', '["probe","fehlt"]');
    T::same(200, $a->holen('/')['status'], 'fehlendes Plugin: Seite geht');
    T::same('["probe","fehlt"]', $a->wert("SELECT option_value FROM cms_settings WHERE option_name = 'active_plugins'"), 'Liste unverändert');
    $a->beenden();
    $a->option('active_plugins', '[]');
});

T::run('Ausgeschaltet oder ohne laufende Ansicht: keine Abfrage mehr, keine Klasse geladen', static function () use ($a): void {
    // Zähler am Ende jeder Anfrage: Anweisungen laut Server und geladene Dateien der Funktion.
    file_put_contents($a->site->dir . '/private/live-prepend.php', <<<'PHP_'

        register_shutdown_function(static function (): void {
            if (!class_exists('CMS\Database', false)) { return; }
            $fragen = CMS\Database::instance()->getPdo()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
            $dateien = array_values(array_filter(get_included_files(), static fn (string $datei): bool => str_contains($datei, '/ViewAs/') || str_contains($datei, 'MemorySessionHandler') || str_contains($datei, 'ReadOnlyException')));
            file_put_contents(__DIR__ . '/zaehler.json', json_encode([(int) $fragen, count($dateien)]));
        });
        PHP_, FILE_APPEND);
    sleep(3); // OPcache sieht die geänderte Datei erst nach zwei Sekunden
    $messen = static function (string $weg, ?string $jar) use ($a): array {
        $datei = $a->site->dir . '/private/zaehler.json';
        $a->site->request($weg, $jar);
        @unlink($datei);
        $a->site->request($weg, $jar);
        for ($i = 0; $i < 50 && !is_file($datei); $i++) {
            usleep(10000);
        }

        return json_decode((string) file_get_contents($datei), true);
    };
    $staende = [];
    foreach (['0', '1'] as $an) {
        $a->option('view_as_enabled', $an);
        foreach (['/' => null, '/blog' => null, '/member/dashboard' => $a->admin] as $weg => $jar) {
            [$fragen, $dateien] = $messen($weg, $jar);
            $staende[$an][$weg] = $fragen;
            T::same(0, $dateien, $weg . ($an === '1' ? ' eingeschaltet' : ' ausgeschaltet') . ': nichts von der Funktion geladen');
        }
    }
    T::same($staende['0'], $staende['1'], 'gleich viele Anweisungen: ' . json_encode($staende['0']));
});
