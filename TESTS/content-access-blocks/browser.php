<?php
/** `browser.cjs` mit Playwright starten: Regel am Block in der echten Verwaltung wählen, speichern, neu laden, mit CSP und axe (T461-95, T461-96). */

declare(strict_types=1);

T::run('T461-96 Blockregel im Browser wählen und speichern', static function () use ($r, $p, $paket, $absatz, $dokument, $freigeben): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $p->leeren();
    $freigeben('');
    $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $paket]]);
    $wege = [];
    foreach (['post' => ['/admin/posts?action=edit&id=', 'postForm'], 'page' => ['/admin/pages?action=edit&id=', 'pageForm']] as $art => [$weg, $formular]) {
        $id = $p->inhalt($art, 'admin', null, null, ['status' => 'draft', 'content' => $dokument($absatz('Erster Absatz'), $absatz('Zweiter Absatz')), 'excerpt' => 'Auszug']);
        $wege[] = ['art' => $art, 'id' => $id, 'url' => $weg . $id, 'form' => $formular];
    }
    $r->pdo->exec('DELETE FROM cms_content_edit_locks');
    putenv('CMS_RIGHTS_ADMIN=' . json_encode([LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD]));
    $zeilen = [];
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $r->site->base, (string) json_encode($wege), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
    foreach ($zeilen as $zeile) {
        $ergebnis = json_decode($zeile, true);
        if (is_array($ergebnis) && isset($ergebnis['label'])) {
            T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) ($ergebnis['detail'] ?? ''));
        } elseif (str_starts_with($zeile, 'axe-core fehlt')) {
            T::info($zeile);
        }
    }
    T::check($code === 0 && in_array('fertig', $zeilen, true), 'Ablauf vollständig', implode("\n", array_slice($zeilen, -30)));
    foreach ($wege as $weg) {
        $text = json_decode((string) $r->wert('SELECT content FROM cms_' . $weg['art'] . 's WHERE id = ?', [$weg['id']]), true);
        T::same([null, ['rule' => $regel, 'mode' => 'except']], array_map(static fn (array $block): ?array => $block['tunes']['cmsAccess'] ?? null, $text['blocks'] ?? []), $weg['art'] . ': Regel steht am zweiten Block in der Datenbank');
    }
});
