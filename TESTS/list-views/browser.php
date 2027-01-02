<?php
/** Teil von list-views: `browser.cjs` mit Playwright starten. */

declare(strict_types=1);

T::run('T454-19: Bedienung im Browser bei 390 und 1280 Pixeln', static function () use ($site, $pdo): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $lang = 'Ausgesprochen langer Name mit Donaudampfschifffahrtsgesellschaftskapitänsmütze';
    $eintrag = $pdo->prepare("INSERT INTO cms_admin_list_views (site_id, user_id, list_key, name, is_shared, state_json, created_at, updated_at) VALUES (1, ?, ?, ?, ?, '{\"sort\":\"title\"}', NOW(), NOW())");
    foreach (array_keys(LISTEN) as $liste) {
        $eintrag->execute([1, $liste, $lang, 0]);
        $eintrag->execute([2, $liste, 'Vom Team', 1]);
    }
    putenv('CMS_LISTS_PASSWORD=' . LiveSite::ADMIN_PASSWORD);
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, (string) json_encode(array_map(static fn (array $liste): string => $liste[0], LISTEN)), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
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
});
