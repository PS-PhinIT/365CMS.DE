<?php
/** Teil von content-drafts-environment: XLIFF und Linkprüfung über echte Anfragen. */

declare(strict_types=1);

$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$bernd = (string) $site->login('bernd', 'Pruef-Kennwort-2!');
$mitglied = (string) $site->login('mitglied', 'Mitglied-Live-2026!x');
$text = static fn (string ...$absaetze): string => (string) json_encode(['blocks' => array_map(static fn (string $t, int $i): array => ['id' => 'x' . $i, 'type' => 'paragraph', 'data' => ['text' => $t]], $absaetze, array_keys($absaetze))], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$eintragen = static function (string $tabelle, array $werte) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

    return (int) $pdo->lastInsertId();
};
$beitrag = static fn (string $slug, array $mehr = []): int => $eintragen('posts', $mehr + ['title' => 'Titel ' . $slug, 'slug' => $slug, 'excerpt' => 'Auszug', 'content' => $text('Erster Absatz', 'Zweiter Absatz'), 'status' => 'published', 'author_id' => 1, 'published_at' => '2026-01-02 10:00:00', 'updated_at' => '2026-01-02 10:00:00']);
$zeile = static fn (int $id): array => $pdo->query("SELECT * FROM cms_posts WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
$sprachzeile = static fn (int $id, string $sprache): array => $pdo->query("SELECT * FROM cms_content_translations WHERE entity_type = 'post' AND entity_id = {$id} AND locale = '{$sprache}'")->fetch(PDO::FETCH_ASSOC) ?: [];
$fassung = static function (int $id, string $sprache = '') use ($pdo): ?array {
    $zeile = $pdo->query("SELECT * FROM cms_content_drafts WHERE entity_type = 'post' AND entity_id = {$id} AND locale = '{$sprache}'")->fetch(PDO::FETCH_ASSOC);

    return $zeile ? json_decode($zeile['fields_json'], true) + ['quelle' => $zeile['source'], 'konto' => (int) $zeile['updated_by']] : null;
};
$dateien = [];
/** Datei holen, übersetzen und wieder einlesen. */
$runde = static function (int $id, string $sprache, string $vorsilbe, string $jar, array $mehr = [], ?callable $aendern = null) use ($site, &$dateien): string {
    $xml = $site->request("/admin/translations?action=xliff&type=post&id={$id}&locale={$sprache}", $jar)['body'];
    $dom = new DOMDocument();
    if (!@$dom->loadXML($xml)) {
        return 'keine Datei';
    }
    foreach (iterator_to_array($dom->getElementsByTagName('trans-unit')) as $einheit) {
        foreach (iterator_to_array($einheit->getElementsByTagName('target')) as $alt) {
            $einheit->removeChild($alt);
        }
        $quelle = $einheit->getElementsByTagName('source')->item(0);
        if ($aendern !== null && !$aendern($quelle->textContent)) {
            continue;
        }
        $einheit->appendChild($dom->createElementNS($dom->documentElement->namespaceURI, 'target'))->textContent = $vorsilbe . $quelle->textContent;
    }
    $dateien[] = $datei = (string) tempnam(sys_get_temp_dir(), 'cms-umfeld');
    file_put_contents($datei, $dom->saveXML());
    $seite = $site->request('/admin/translations', $jar)['body'];
    $antwort = $site->request('/admin/translations', $jar, ['csrf_token' => LiveSite::csrfToken($seite, 'action="/admin/translations"'), 'action' => 'import_xliff', 'xliff_file' => new CURLFile($datei, 'application/octet-stream', 'rueck.xlf')] + $mehr);

    return html_entity_decode($antwort['location'] !== '' ? $site->request((string) preg_replace('#^https?://[^/]+#', '', $antwort['location']), $jar)['body'] : $antwort['body']);
};

T::run('T450-64 XLIFF Englisch', static function () use ($site, $beitrag, $runde, $zeile, $fassung, $bernd, $admin): void {
    $id = $beitrag('xliff-en', ['title_en' => 'Old title', 'slug_en' => 'xliff-en', 'content_en' => '{"blocks":[]}']);
    $vorher = $zeile($id);
    $seite = $runde($id, 'en', 'EN ', $bernd);
    T::check(str_contains($seite, 'Eine Übersetzung übernommen. Sie steht in der Arbeitsfassung.'), 'Meldung');
    T::same($vorher, $zeile($id), 'öffentlicher Beitrag unverändert, auch updated_at');
    $neu = $fassung($id);
    T::same(['EN Titel xliff-en', 'Titel xliff-en', 'import', null], [$neu['title_en'] ?? null, $neu['title'] ?? null, $neu['quelle'] ?? null, $fassung($id, 'en')], 'Englisch steht in der Fassung des Inhalts, Quelle Import');
    T::check(str_contains($site->request('/en/blog/xliff-en')['body'], 'Old title') && !str_contains($site->request('/en/blog/xliff-en')['body'], 'EN Titel'), 'Besucher sehen den bisherigen Text');
    $runde($id, 'en', 'NEU ', $bernd);
    T::same('NEU Titel xliff-en', $fassung($id)['title_en'] ?? null, 'eine Korrekturdatei ersetzt den eigenen Import');
    $seite = $runde($id, 'en', 'LIVE ', $admin, ['live' => '1']);
    T::same(['LIVE Titel xliff-en', 'NEU Titel xliff-en'], [$zeile($id)['title_en'], $fassung($id)['title_en'] ?? null], 'mit der Wahl öffentlich, die Fassung bleibt');
    T::check(str_contains($seite, 'Dazu gibt es eine Arbeitsfassung.'), 'und die Meldung nennt sie');
});

T::run('T450-64 XLIFF Französisch, vorhandene Fassung', static function () use ($pdo, $beitrag, $eintragen, $runde, $sprachzeile, $zeile, $fassung, $bernd, $text): void {
    $id = $beitrag('xliff-fr');
    $eintragen('content_translations', ['entity_type' => 'post', 'entity_id' => $id, 'locale' => 'fr', 'slug' => 'xliff-fr', 'title' => 'Ancien', 'excerpt' => 'Vieux', 'content_json' => $text('Un', 'Deux'), 'meta_json' => '[]', 'status' => 'published', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01', 'published_at' => '2026-01-01']);
    $vorher = [$zeile($id), $sprachzeile($id, 'fr')];
    $runde($id, 'fr', 'FR ', $bernd);
    T::same($vorher, [$zeile($id), $sprachzeile($id, 'fr')], 'öffentlich unverändert');
    T::same(['FR Titel xliff-fr', 'import', null], [$fassung($id, 'fr')['title'] ?? null, $fassung($id, 'fr')['quelle'] ?? null, $fassung($id)], 'eigene Fassung der Sprache, die des Inhalts entsteht nicht');

    // Danach schreibt jemand im Editor weiter.
    $pdo->exec("UPDATE cms_content_drafts SET fields_json = JSON_SET(fields_json, '$.title', 'Von Hand'), source = 'editor', version = 'hand', updated_by = 1 WHERE entity_type = 'post' AND entity_id = {$id} AND locale = 'fr'");
    $stand = $fassung($id, 'fr');
    $seite = $runde($id, 'fr', 'ZWEI ', $bernd);
    T::same($stand, $fassung($id, 'fr'), 'Handarbeit in der Fassung wird nicht überschrieben');
    T::check(str_contains($seite, 'Keine Übersetzung übernommen.') && str_contains($seite, 'Titel'), 'Meldung nennt die Felder');

    $luecke = $runde($beitrag('xliff-luecke', ['title_en' => 'Gap', 'content_en' => '{"blocks":[]}']), 'en', 'EN ', $bernd, [], static fn (string $quelle): bool => $quelle !== 'Zweiter Absatz');
    T::check(str_contains($luecke, 'Keine Übersetzung übernommen.'), 'ein deutscher Rest kommt nicht in die Arbeitsfassung einer öffentlichen Übersetzung');
});

T::run('Links ersetzen in der Verwaltung', static function () use ($site, $pdo, $beitrag, $fassung, $zeile, $text, $admin, $mitglied): void {
    $link = $text('Siehe <a href="/altes-ziel">hier</a>');
    $id = $beitrag('link-umfeld', ['content' => $link]);
    $felder = json_encode(['title' => 'Titel link-umfeld', 'content' => $text('Neu <a href="/altes-ziel">hier</a>')], JSON_UNESCAPED_UNICODE);
    $pdo->prepare("INSERT INTO cms_content_drafts (entity_type, entity_id, locale, status, fields_json, base_json, version, format, editors_json, created_by, updated_by, source, created_at, updated_at) VALUES ('post', ?, '', 'draft', ?, ?, 'start', 1, '[1]', 1, 1, 'editor', NOW(), NOW())")
        ->execute([$id, $felder, json_encode(['title' => 'Titel link-umfeld', 'content' => $link], JSON_UNESCAPED_UNICODE)]);
    $site->runPhp("CMS\\Services\\Links\\LinkCheckService::getInstance()->indexSource('post', {$id}, true);");
    $ziel = (int) $pdo->query("SELECT id FROM cms_link_targets WHERE url = '/altes-ziel'")->fetchColumn();
    $seite = $site->request("/admin/seo-broken-links?link={$ziel}&new_url=/neues-ziel", $admin)['body'];
    T::check($ziel > 0 && str_contains($seite, 'Beitrag (Arbeitsfassung)') && str_contains($seite, '2 Links ersetzen'), 'Vorschau zeigt die Arbeitsfassung als eigene Zeile');
    $daten = ['csrf_token' => LiveSite::csrfToken($seite, 'admin-section-toolbar__actions'), 'action' => 'replace_link', 'target_id' => (string) $ziel, 'new_url' => '/neues-ziel'];
    $site->request('/admin/seo-broken-links', $mitglied, $daten);
    T::check(str_contains($fassung($id)['content'], '/altes-ziel') && str_contains($zeile($id)['content'], '/altes-ziel'), 'ohne Recht ändert sich nichts');
    $antwort = $site->request('/admin/seo-broken-links', $admin, $daten);
    $seite = $antwort['location'] !== '' ? $site->request((string) preg_replace('#^https?://[^/]+#', '', $antwort['location']), $admin)['body'] : $antwort['body'];
    T::check(str_contains($seite, 'Auch in einer Arbeitsfassung ersetzt.'), 'Meldung');
    T::check(str_contains($fassung($id)['content'], '/neues-ziel') && str_contains($zeile($id)['content'], '/neues-ziel') && str_contains($fassung($id)['content'], 'Neu '), 'beide ersetzt, der neue Text bleibt');
});

array_map(unlink(...), array_filter($dateien, is_file(...)));
