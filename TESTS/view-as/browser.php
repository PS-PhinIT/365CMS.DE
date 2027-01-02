<?php
/** Bedienung im Browser bei 390 und 1280 Pixeln, mit Tastatur, axe und ohne JavaScript (T454-61, S452-31). */

declare(strict_types=1);

/** @var Ansicht $a */

T::run('T454-61: Start, Balken, Ende und Protokoll im Browser', static function () use ($a): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    // Ein Theme mit festem Kopf und ein langer Name ohne Leerzeichen: beides darf den Balken nicht stören.
    $a->plugin('festkopf', <<<'PHP_'
        CMS\Hooks::addFilter('cms_view_as_safe_routes', static fn (array $w): array => [...$w, '/fester-kopf']);
        CMS\Hooks::addAction('register_routes', static function (CMS\Router $router): void {
            $router->addRoute('GET', '/fester-kopf', static function (): void {
                echo '<!doctype html><html lang="de"><head><meta name="viewport" content="width=device-width"><title>Fester Kopf</title><style ' . CMS\Security::instance()->nonceAttr() . '>body{margin:0;padding-top:80px}header{position:fixed;top:0;left:0;right:0;height:80px;background:#fff;z-index:1000}section{display:none}button{display:none}p{color:red}</style></head>'
                    . '<body><header>Fester Kopf</header><main><h1>Seite</h1>' . str_repeat('<p>Text</p>', 80) . '</main></body></html>';
            });
        });
        PHP_);
    $a->pdo->exec("UPDATE cms_users SET display_name = 'Donaudampfschifffahrtsgesellschaftskapitaensmuetzenabzeichen' WHERE id = " . $a->mitglied);
    putenv('CMS_VIEW_AS_PASSWORD=' . LiveSite::ADMIN_PASSWORD);
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $a->site->base, LiveSite::ADMIN_USER, (string) $a->mitglied])) . ' 2>&1', $zeilen, $code);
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
    T::check($code === 0 && $fertig, 'Ablauf vollständig', implode("\n", array_slice($zeilen, -30)));
    $a->option('active_plugins', '[]');
    $a->pdo->exec("UPDATE cms_users SET display_name = 'Erika' WHERE id = " . $a->mitglied);
    $a->anmelden();
});
