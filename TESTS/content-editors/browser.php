<?php
/** `browser.cjs` mit Playwright starten: Editor als Redakteurin ohne und mit Mediathek. */

declare(strict_types=1);

T::run('Bedienung im Browser', static function () use ($r): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    // Ein Beitrag mit Blöcken, die einen Knopf zur Mediathek haben, und einem Download, den die Redakteurin nicht einfügen dürfte.
    $inhalt = json_encode(['time' => 1, 'version' => '2.30', 'blocks' => [
        ['id' => 'absatz0001', 'type' => 'paragraph', 'data' => ['text' => 'Text im Browser']],
        ['id' => 'bild000001', 'type' => 'image', 'data' => ['file' => ['url' => ''], 'caption' => '']],
        ['id' => 'video00001', 'type' => 'video', 'data' => ['source' => 'file', 'file' => '']],
    ]]);
    $id = $r->inhalt('posts', 'Browser', 'rita', null, ['content' => $inhalt]);
    $r->inhalt('posts', 'Browser zwei', 'mara', null, ['content' => $inhalt]);
    putenv('CMS_EDITORS_PASSWORD=' . Redaktion::PASSWORT);
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $r->site->base, (string) $id, (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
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
    T::check(str_contains((string) $r->wert('SELECT content FROM cms_posts WHERE id = ?', [$id]), 'browser'), 'Bild aus dem Browser liegt beim Beitrag', (string) $r->wert('SELECT content FROM cms_posts WHERE id = ?', [$id]));
});
