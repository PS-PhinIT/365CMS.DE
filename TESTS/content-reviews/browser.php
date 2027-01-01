<?php
/** Teil von content-reviews: Inhalte für den Browserteil anlegen und `browser.cjs` starten. */

declare(strict_types=1);

T::run('Bedienung im Browser bei 390 und 1280 Pixeln', static function () use ($site, $pdo, $php): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $inhalte = $php(<<<'PHP'
        $lang = 'Ein ausgesprochen langer Titel mit Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichen';
        $fassung = Stufen::fassung(Fassung::beitrag(['content' => Fassung::text('Bleibt', 'Wird ersetzt')]), ['title' => $lang, 'content' => Fassung::text('Bleibt', 'Neuer zweiter Absatz')]);
        $dienst = CMS\Services\Content\Notes\ContentNoteService::getInstance();
        $chef = Fassung::als('chef');
        $notiz = $dienst->create($dienst->access->content('post', $fassung->id, 'de'), ['body' => "Bitte prüfen\nhttps://example.test/" . str_repeat('lang', 30), 'assignee' => $chef, 'mentions' => [$chef], 'due_on' => '2030-02-03'], Fassung::als('bernd'));

        return ['fassung' => $fassung->id, 'notiz' => $notiz['note_id'], 'seite' => Stufen::eingereicht('page', 'autor', ['title' => $lang . ' zwei'])->id];
    PHP);
    $pdo->exec("DELETE FROM cms_login_attempts WHERE action = 'content_note'");
    putenv('CMS_REVIEWS_PASSWORD=' . KENNWORT);
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, (string) json_encode($inhalte), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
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
