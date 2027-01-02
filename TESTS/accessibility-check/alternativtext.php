<?php
/** Teil von accessibility-check: Das Feld `alt` von Bild und Karussell geht durch Editor, Arbeitsfassung, Versionen, Übersetzung und XLIFF. */

declare(strict_types=1);

/** @var Closure $json @var Closure $block @var Closure $text @var Closure $picture */
require_once dirname(__DIR__) . '/content-drafts-editor/fenster.php';

$site = Fenster::$site = LiveSite::start('alternativtext');
$pdo = $site->pdo();
$site->request('/');
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$site->request('/admin/posts', $jar);
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
$pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('content_additional_locales', '[\"fr\"]', 1)");
$admin = (int) $pdo->query("SELECT id FROM cms_users WHERE username = '" . LiveSite::ADMIN_USER . "'")->fetchColumn();
$inhalt = static fn (string $bild, string $karussell): string => $json([
    $block('image', ['file' => ['url' => '/uploads/sofa.jpg'], 'caption' => 'Unterschrift', 'alt' => $bild], 'bildblock1'),
    $block('carousel', [['url' => '/uploads/tisch.jpg', 'caption' => 'Der Tisch', 'alt' => $karussell], ['url' => '/uploads/stuhl.jpg', 'caption' => 'Nur Unterschrift']], 'karussell1'),
    $block('columns', ['cols' => [['blocks' => [$picture('/uploads/lampe.jpg', 'Die Lampe', $bild . ' in Spalte')]], ['blocks' => [$text('Daneben')]]]], 'spalten001'),
]);
/** @return array{mixed, mixed, mixed, bool} Bild, Karussell, Bild in der Spalte, und das zweite Karussellbild ohne eigenes Feld */
$alt = static function (?string $content): array {
    $b = json_decode((string) $content, true)['blocks'] ?? [];

    return [$b[0]['data']['alt'] ?? null, $b[1]['data'][0]['alt'] ?? null, $b[2]['data']['cols'][0]['blocks'][0]['data']['alt'] ?? null, isset($b[1]['data'][1]['alt'])];
};
$soll = static fn (string $bild, string $karussell): array => [$bild, $karussell, $bild . ' in Spalte', false];
$pdo->prepare("INSERT INTO cms_posts (title, slug, content, title_en, content_en, slug_en, status, author_id, published_at, created_at, updated_at) VALUES ('Möbel', 'moebel', ?, '', '', '', 'published', ?, '2026-01-02 10:00:00', '2026-01-02 10:00:00', '2026-01-02 10:00:00')")
    ->execute([$inhalt('Rotes Sofa', 'Runder Tisch'), $admin]);
$id = (int) $pdo->lastInsertId();
$feld = static fn (string $spalte): string => (string) $pdo->query("SELECT {$spalte} FROM cms_posts WHERE id = {$id}")->fetchColumn();
$ausgabe = static fn (): array => preg_match_all('/<img [^>]*src="[^"]*\/uploads\/(?:sofa|tisch|stuhl|lampe)\.jpg"[^>]*alt="([^"]*)"/', $site->request('/blog/moebel')['body'], $t) ? $t[1] : [];

T::run('Alternativtext: Arbeitsfassung, Veröffentlichen und Versionen', static function () use ($id, $jar, $inhalt, $alt, $soll, $feld, $ausgabe, $pdo): void {
    T::same(['Rotes Sofa', 'Runder Tisch', '', 'Rotes Sofa in Spalte'], $ausgabe(), 'Website vorher');
    $f = (new Fenster($id, $jar))->druecke('Als Arbeitsfassung speichern', ['content' => $inhalt('Blaues Sofa', 'Eckiger "Tisch" & mehr')]);
    T::same($soll('Blaues Sofa', 'Eckiger "Tisch" & mehr'), $alt($f->wert('content')), 'der Editor zeigt die Arbeitsfassung');
    T::same([$soll('Rotes Sofa', 'Runder Tisch'), 'Rotes Sofa'], [$alt($feld('content')), $ausgabe()[0] ?? ''], 'veröffentlicht bleibt der alte Text');
    T::check(str_contains($f->text(), 'Blaues') && str_contains($f->text(), 'Rotes'), 'die Unterschiede nennen den Alternativtext');

    $f->druecke('Änderungen veröffentlichen');
    T::same($soll('Blaues Sofa', 'Eckiger "Tisch" & mehr'), $alt($feld('content')), 'veröffentlicht');
    T::same(['Blaues Sofa', 'Eckiger &quot;Tisch&quot; &amp; mehr', '', 'Blaues Sofa in Spalte'], $ausgabe(), 'Website danach, maskiert');

    $version = (string) $pdo->query("SELECT id FROM cms_post_revisions WHERE post_id = {$id} ORDER BY id LIMIT 1")->fetchColumn();
    $f = new Fenster($id, $jar);
    $antwort = $f->api('restore', ['revision_id' => $version, 'target' => 'draft', 'draft_version' => $f->wert('draft_version'), 'draft_read' => $f->wert('draft_read')]);
    T::same(200, $antwort['status'], 'alte Version als Arbeitsfassung', json_encode($antwort['data'], JSON_UNESCAPED_UNICODE));
    $f = new Fenster($id, $jar);
    T::same($soll('Rotes Sofa', 'Runder Tisch'), $alt($f->wert('content')), 'mit ihrem Alternativtext');
    $f->druecke('Änderungen veröffentlichen');
    T::same('Rotes Sofa', $ausgabe()[0] ?? '', 'und wieder auf der Website');
});

T::run('Alternativtext: Übersetzung, Export und Import', static function () use ($id, $site, $jar, $alt, $pdo): void {
    $xml = $site->request("/admin/translations?action=xliff&type=post&id={$id}&locale=fr", $jar)['body'];
    foreach (['Rotes Sofa', 'Runder Tisch', 'Rotes Sofa in Spalte'] as $quelle) {
        T::check(str_contains($xml, ">{$quelle}</source>"), "steht in der Datei: {$quelle}", mb_substr($xml, 0, 600));
    }
    $dokument = new DOMDocument();
    $dokument->loadXML($xml);
    foreach (iterator_to_array($dokument->getElementsByTagName('trans-unit')) as $einheit) {
        foreach (iterator_to_array($einheit->getElementsByTagName('target')) as $ziel) {
            $einheit->removeChild($ziel);
        }
        $quelle = $einheit->getElementsByTagName('source')->item(0);
        $ziel = $dokument->createElementNS((string) $quelle->namespaceURI, 'target');
        $ziel->appendChild($dokument->createTextNode('FR ' . $quelle->textContent));
        $einheit->insertBefore($ziel, $quelle->nextSibling);
    }
    $datei = (string) tempnam(sys_get_temp_dir(), 'alt');
    file_put_contents($datei, $dokument->saveXML());
    $token = LiveSite::csrfToken($site->request('/admin/translations', $jar)['body'], 'action="/admin/translations"');
    $site->request('/admin/translations', $jar, ['csrf_token' => $token, 'action' => 'import_xliff', 'xliff_file' => new CURLFile($datei, 'application/octet-stream', 'rueck.xlf')]);
    unlink($datei);
    $inhalt = (string) $pdo->query("SELECT content_json FROM cms_content_translations WHERE entity_type = 'post' AND entity_id = {$id} AND locale = 'fr'")->fetchColumn();
    T::same(['FR Rotes Sofa', 'FR Runder Tisch', 'FR Rotes Sofa in Spalte', false], $alt($inhalt), 'übersetzt zurück');
    T::same(['Unterschrift', 'Der Tisch'], array_map(static fn (string $wert): string => substr($wert, 3), [json_decode($inhalt, true)['blocks'][0]['data']['caption'] ?? '', json_decode($inhalt, true)['blocks'][1]['data'][0]['caption'] ?? '']), 'Unterschriften bleiben getrennt');
    T::same(['FR Rotes Sofa', 'FR Runder Tisch', 'FR Rotes Sofa in Spalte', false], $alt((new Fenster($id, $jar, 'de', 'post/fr'))->wert('content')), 'im Editor der Sprachfassung');
});
