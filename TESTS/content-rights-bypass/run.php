<?php
/**
 * content-rights-bypass: Bereichsregeln von außen angreifen (Release 4.6.1; S461-02, S461-06 bis S461-08, S461-12 bis S461-14). Sechs
 * Rollen schicken über HTTP Anfragen mit fremden Nummern, wie sie kein Formular der Verwaltung erzeugt, auf MariaDB oder MySQL.
 *
 * Für jeden Angriff gilt: Die Datenbank bleibt, wie sie ist, und eine fremde Nummer bekommt dieselbe Antwort wie eine, die es nicht gibt.
 *
 *   php TESTS/content-rights-bypass/run.php [-v]      nur mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-drafts/teile.php';
require_once dirname(__DIR__) . '/content-editors/helfer.php';
require_once __DIR__ . '/aufbau.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish();
}

[$r, $ids] = aufbau('umgehung');
T::info('Datenbank ' . $r->pdo->query('SELECT VERSION()')->fetchColumn());
$fehlt = 999999;
$tabellen = implode(', ', array_map(static fn (string $name): string => 'cms_' . $name, ['posts', 'pages', 'content_entries', 'post_revisions', 'page_revisions', 'content_drafts', 'content_translations', 'content_notes', 'content_approval_runs', 'content_releases', 'content_release_items', 'content_preview_links', 'post_categories', 'role_content_rules']));
$tabellen = implode(', ', array_filter(explode(', ', $tabellen), static fn (string $name): bool => $r->pdo->query("SHOW TABLES LIKE '{$name}'")->fetch() !== false));
$stand = static fn (): string => json_encode($r->pdo->query('CHECKSUM TABLE ' . $tabellen)->fetchAll(PDO::FETCH_ASSOC));

/** Token der Seite; das Formular für gespeicherte Ansichten hat ein eigenes. */
$token = static function (string $konto, string $seite) use ($r): string {
    static $schnittstelle = [];
    if (str_contains($seite, '-api')) {
        return $schnittstelle[$konto . $seite] ??= (string) (json_decode($r->holen($konto, $seite . '?action=token')['body'], true)['token'] ?? '');
    }
    $html = (string) preg_replace('~<form method="post" action="/admin/list-views".*?</form>~s', '', $r->holen($konto, $seite)['body']);

    return preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) === 1 ? html_entity_decode($m[1]) : '';
};
/** Meldungen einer Seite ohne den Hinweis auf den Wartungsmodus. */
$meldung = static function (string $html): string {
    preg_match_all('~<div[^>]*class="[^"]*\balert\b[^"]*"[^>]*>(.*?)</div>~s', (string) preg_replace('~<(script|style|svg|template)\b.*?</\1>~s', '', $html), $m);

    return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' / ', array_filter($m[1], static fn (string $text): bool => !str_contains($text, 'Wartungsmodus')))))));
};
/** Seite ohne alles, was sich bei jedem Aufruf ändert. */
$rumpf = static fn (string $html): string => (string) preg_replace(['~<(script|style)\b.*?</\1>~s', '/[0-9a-f]{32,}/', '/nonce="[^"]*"/', '/currentTimestamp&quot;:\d+/', '/draftKey&quot;:&quot;[0-9a-f]+/', '/\d\d:\d\d(:\d\d)?/'], '', $html);
$senden = static function (string $konto, string $seite, array $felder) use ($r, $token, $meldung, $rumpf): array {
    $zeichen = $token($konto, $seite);
    $zeichen !== '' || T::check(false, "Kein Token für {$konto} auf {$seite}");
    $antwort = $r->holen($konto, $seite, $felder + ['csrf_token' => $zeichen]);
    $inhalt = $antwort['body'];
    if ($antwort['location'] !== '') {
        $inhalt = $r->holen($konto, (string) preg_replace('~^https?://[^/]+~', '', $antwort['location']))['body'];
    }
    $html = str_contains($inhalt, '<html');

    return ['status' => $antwort['status'], 'ort' => $antwort['location'], 'meldung' => $html ? $meldung($inhalt) : $inhalt, 'rumpf' => $html && $antwort['location'] === '' ? $rumpf($inhalt) : ''];
};

// ── Fremde Nummern ──────────────────────────────────────────────────────────────────────────────────────────────

$angriffe = static function (string $art, int $id): array {
    $werte = ['title' => 'Angriff', 'slug' => 'angriff', 'status' => 'draft', 'category_id' => '1'];
    $version = $id < 5 ? $id : $id - 1;
    if ($art === 'notiz') {
        $seite = '/admin/content-entries?type=notiz';
        $liste = ['speichern' => [$seite, ['type' => 'notiz', '_action' => 'save'] + $werte], 'ohne Typ speichern' => [$seite, ['_action' => 'restore_revision', 'revision_id' => '1']],
            'Fassung verwerfen' => [$seite, ['type' => 'notiz', '_action' => 'draft_discard', 'title' => 'Angriff']], 'freigeben' => [$seite, ['type' => 'notiz', '_action' => 'workflow', 'workflow_action' => 'approve']],
            'Papierkorb' => [$seite, ['type' => 'notiz', '_action' => 'bulk', 'bulk_action' => 'trash', 'ids[]' => '#']]];
    } else {
        $seite = '/admin/' . $art . 's';
        $liste = ['speichern' => [$seite, ['_action' => 'save'] + $werte], 'kopieren' => [$seite, ['_action' => 'copy_de_to_en']], 'Fassung verwerfen' => [$seite, ['_action' => 'draft_discard']],
            'Version laden' => [$seite, ['_action' => 'draft_revision:' . $version]], 'löschen' => [$seite, ['_action' => 'trash']], 'übernehmen' => [$seite, ['_action' => 'edit_takeover']], 'Sprache wechseln' => [$seite, ['_action' => 'switch_locale:en'] + $werte],
            'freigeben' => [$seite, ['_action' => 'workflow', 'workflow_action' => 'approve']], 'Sammelaktion' => [$seite, ['_action' => 'bulk', 'bulk_action' => 'publish', 'ids[]' => '#']],
            'Vorschau' => ['/admin/post-editor-api', ['action' => 'draft_preview', 'content_type' => $art, 'content_id' => '#', 'locale' => 'de']], 'Sperre' => ['/admin/post-editor-api', ['action' => 'lock_takeover', 'content_type' => $art, 'content_id' => '#', 'edit_session' => str_repeat('ab', 16)]]];
        foreach (['submit', 'approve', 'preview_link'] as $schritt) {
            $liste['Fassung: ' . $schritt] = [$seite, ['_action' => 'save', 'draft_workflow' => $schritt]];
            $liste['Fassung mit Version: ' . $schritt] = [$seite, ['_action' => 'save', 'draft_workflow' => $schritt, 'draft_version' => 'x']];
        }
        $liste['Kalender'] = ['/admin/editorial-calendar-api', ['action' => 'move', 'type' => $art, 'id' => '#', 'date' => '2027-05-05']];
        $liste['Übersetzung'] = ['/admin/translations', ['action' => 'save', 'type' => $art, 'id' => '#', 'locale' => 'fr', 'title' => 'Angriff']];
    }

    return array_map(static fn (array $angriff): array => [$angriff[0], ['id' => '#'] + $angriff[1]], $liste);
};
foreach (['nina' => ['post' => 'published', 'page' => 'pending'], 'emil' => ['page' => 'published'], 'eva' => ['notiz' => 'published']] as $konto => $arten) {
    foreach ($arten as $art => $status) {
        T::run("Fremde Nummer wie fehlende Nummer: {$konto}, {$art}", static function () use ($angriffe, $konto, $art, $status, $ids, $fehlt, $senden, $stand, $r): void {
            $fremd = (int) $ids['fremd'][$art === 'notiz' ? 'content_entry' : $art][$status];
            $r->pdo->exec('DELETE FROM cms_content_edit_locks');
            $vorher = $stand();
            foreach ($angriffe($art, $fremd) as $name => [$seite, $felder]) {
                $antworten = [];
                foreach ([$fremd, $fehlt] as $id) {
                    $antwort = $senden($konto, $seite, array_map(static fn (string $wert): string => $wert === '#' ? (string) $id : $wert, $felder));
                    $antworten[] = array_map(static fn (string|int $wert): string => str_replace((string) $fehlt, (string) $fremd, (string) $wert), $antwort);
                }
                [$a, $b] = $antworten;
                T::check((int) $a['status'] < 500, "{$name}: kein Serverfehler");
                T::same([$b['status'], $b['ort'], $b['meldung']], [$a['status'], $a['ort'], $a['meldung']], "{$name}: gleiche Meldung");
                T::check($a['rumpf'] === $b['rumpf'], "{$name}: gleiche Seite");
                T::check(!str_contains($a['meldung'] . $a['rumpf'], 'Geheimsache'), "{$name}: kein fremder Titel");
            }
            T::same($vorher, $stand(), 'Nichts geändert');
            T::same(0, (int) $r->wert('SELECT COUNT(*) FROM cms_content_edit_locks WHERE content_id = ?', [$fremd]), 'Keine Sperre auf dem fremden Inhalt');
        });
    }
}

T::run('Ohne Regel bleiben die Meldungen', static function () use ($senden, $fehlt): void {
    T::check(str_contains($senden('rita', '/admin/pages', ['_action' => 'save', 'id' => (string) $fehlt, 'title' => 'Angriff', 'slug' => 'angriff', 'status' => 'draft'])['meldung'], 'Die Seite existiert nicht mehr. Bitte Liste neu laden.'), 'Fehlende Seite');
    T::check(str_contains($senden('rita', '/admin/posts', ['_action' => 'draft_discard', 'id' => (string) $fehlt])['meldung'], 'Diesen Inhalt gibt es nicht mehr.'), 'Fehlender Beitrag');
});

// ── Lesen ───────────────────────────────────────────────────────────────────────────────────────────────────────

T::run('Kein Titel fremder Inhalte beim Lesen', static function () use ($r, $ids, $fehlt): void {
    $fremd = (int) $ids['fremd']['post']['published'];
    foreach (['nina', 'emil', 'eva'] as $konto) {
        foreach (['/admin', '/admin/content-reviews', '/admin/trash?type=post', '/admin/trash?type=page', '/admin/trash?type=notiz', '/admin/translations?type=post', '/admin/translations?type=content_entry', '/admin/content-releases', '/admin/content-releases?id=' . $ids['paket'],
            '/admin/admin-ui?action=command_search&q=Geheimsache', '/admin/editorial-calendar-api?action=events&start=2027-02-28&end=2027-04-04&published=1', '/admin/translations?action=xliff&type=post&locale=fr&scope=all', "/admin/content-releases?add=post:{$fremd},page:{$fremd}",
            ...($konto === 'eva' ? ['/admin/content-entries?type=notiz'] : ['/admin/posts', '/admin/posts?status=trash', '/admin/pages'])] as $weg) {
            T::check(stripos($r->holen($konto, $weg)['body'], 'Geheimsache<') === false && !preg_match('/Geheimsache (?:post|page|content_entry|en|im|extrait)/', $r->holen($konto, $weg)['body']), "{$konto}: {$weg}");
        }
        if ($konto !== 'eva') {
            $antwort = static fn (int $id): string => str_replace((string) $id, '#', $r->holen($konto, "/admin/post-editor-api?action=draft_compare&content_type=post&content_id={$id}")['body']);
            T::same($antwort($fehlt), $antwort($fremd), "{$konto}: Vergleich der Arbeitsfassung");
        }
    }
});

// ── Pakete ──────────────────────────────────────────────────────────────────────────────────────────────────────

T::run('Paket mit Inhalten außerhalb des Bereichs', static function () use ($r, $ids, $senden, $stand): void {
    $paket = (int) $ids['paket'];
    $eintraege = $r->pdo->query("SELECT CONCAT(content_type, content_id), id FROM cms_content_release_items WHERE release_id = {$paket}")->fetchAll(PDO::FETCH_KEY_PAIR);
    $seite = "/admin/content-releases?id={$paket}";
    foreach (['nina' => 1, 'eva' => 0] as $konto => $eigene) {
        $html = $r->holen($konto, $seite)['body'];
        T::same($eigene, substr_count($html, 'data-release-item='), "{$konto}: nur eigene Einträge");
        T::check(str_contains($html, 'data-release-hidden') && str_contains($html, "Inhalte ({$eigene})") && !str_contains($html, '#' . $ids['fremd']['post']['published']), "{$konto}: weder Zahl noch Nummer fremder Inhalte");
        T::check(!str_contains($html, 'value="rename"') && !str_contains($html, 'value="delete"'), "{$konto}: keine Knöpfe zum Ändern");
        $vorher = $stand();
        foreach (['rename' => ['title' => 'Angriff'], 'remove' => ['items[]' => (string) $eintraege['post' . $ids['fremd']['post']['published']]], 'publish' => [], 'schedule' => ['date' => '2027-05-05', 'time' => '10:00'], 'unschedule' => [], 'revert' => [], 'retry' => [], 'reopen' => [], 'delete' => []] as $aktion => $felder) {
            $senden($konto, '/admin/content-releases', ['action' => $aktion, 'release_id' => (string) $paket] + $felder);
            T::same($vorher, $stand(), "{$konto}: {$aktion} ändert nichts");
        }
    }
    $liste = $r->holen('nina', '/admin/content-releases')['body'];
    T::check(str_contains($liste, 'und weitere außerhalb deines Bereichs') && !str_contains($liste, '<td>3'), 'Übersicht nennt keine Gesamtzahl');
    T::check(str_contains($r->holen('rita', $seite)['body'], 'Inhalte (3)'), 'Ohne Regel stehen alle Einträge da');
    $senden('nina', '/admin/content-releases', ['action' => 'remove', 'release_id' => (string) $paket, 'items[]' => (string) $eintraege['post' . $ids['eigen']['post']['published']]]);
    T::same(2, (int) $r->wert('SELECT COUNT(*) FROM cms_content_release_items WHERE release_id = ?', [$paket]), 'Der eigene Eintrag lässt sich herausnehmen');
    $senden('nina', '/admin/content-releases', ['action' => 'create', 'title' => 'Eigenes Paket']);
    $eigenes = (int) $r->wert("SELECT id FROM cms_content_releases WHERE title = 'Eigenes Paket'");
    $senden('nina', '/admin/content-releases', ['action' => 'rename', 'release_id' => (string) $eigenes, 'title' => 'Umbenannt']);
    T::same('Umbenannt', $r->wert('SELECT title FROM cms_content_releases WHERE id = ?', [$eigenes]), 'Ein Paket ohne fremde Inhalte bleibt änderbar');
});

// ── Regeln ändern sich, während ein Editor offen ist ────────────────────────────────────────────────────────────

T::run('Kategorie, Regel und Rolle ändern sich bei offenem Editor', static function () use ($r, $ids, $senden): void {
    $id = (int) $ids['eigen']['post']['draft'];
    $titel = static fn (): string => (string) $r->wert('SELECT title FROM cms_posts WHERE id = ?', [$id]);
    $vorher = $titel();
    $versuch = static function (string $name, string $hin, string $zurueck) use ($r, $id, $senden, $titel, $vorher): void {
        $formular = array_filter($r->formular('nina', "/admin/posts?action=edit&id={$id}", 'postForm'), static fn (string $feld): bool => !str_starts_with($feld, '_') && $feld !== 'csrf_token', ARRAY_FILTER_USE_KEY);
        $r->pdo->exec($hin);
        $antwort = $senden('nina', '/admin/posts', ['_action' => 'save', 'id' => (string) $id, 'title' => 'Angriff', 'slug' => 'angriff', 'status' => 'draft', 'category_id' => '1'] + $formular);
        T::check($antwort['status'] < 500 && $titel() === $vorher, "{$name}: nicht gespeichert");
        T::check(!str_contains($r->holen('nina', '/admin/posts')['body'], $vorher), "{$name}: nicht mehr in der Liste");
        $r->pdo->exec($zurueck);
    };
    $versuch('Andere Kategorie', "UPDATE cms_posts SET category_id = 3 WHERE id = {$id}", "UPDATE cms_posts SET category_id = 1 WHERE id = {$id}");
    $versuch('Kategorie der Regel gelöscht', 'DELETE c FROM cms_role_content_rule_categories c INNER JOIN cms_role_content_rules r ON r.id = c.rule_id WHERE r.role = \'ressort\'', "INSERT INTO cms_role_content_rule_categories (rule_id, category_id) SELECT id, 1 FROM cms_role_content_rules WHERE role = 'ressort'");
    foreach (['locales_json' => '{kaputt', 'fields_json' => '"title', 'actions' => 'unfug'] as $spalte => $wert) {
        $alt = (string) $r->wert("SELECT COALESCE({$spalte}, '') FROM cms_role_content_rules WHERE role = 'ressort' AND content_type = 'post'");
        $r->pdo->exec("UPDATE cms_role_content_rules SET {$spalte} = " . $r->pdo->quote($wert) . " WHERE role = 'ressort'");
        $antwort = $senden('nina', '/admin/posts', ['_action' => 'save', 'id' => (string) $id, 'title' => 'Angriff', 'slug' => 'angriff', 'status' => 'draft', 'category_id' => '1']);
        T::check($antwort['status'] < 500 && $titel() === $vorher, "{$spalte} unlesbar: nicht gespeichert");
        $r->pdo->exec("UPDATE cms_role_content_rules SET {$spalte} = " . ($alt === '' ? 'NULL' : $r->pdo->quote($alt)) . " WHERE role = 'ressort'");
    }
    $r->pdo->exec("UPDATE cms_roles SET display_name = 'Neuer Name' WHERE name = 'ressort'");
    T::check(!str_contains($r->holen('nina', '/admin/posts')['body'], 'Geheimsache'), 'Umbenannte Rolle: Die Regel gilt weiter');
    T::check(str_contains($r->holen('nina', '/admin/posts')['body'], $vorher), 'Umbenannte Rolle: Eigenes bleibt sichtbar');
});

// ── Dateien ─────────────────────────────────────────────────────────────────────────────────────────────────────

T::run('Temporäre Dateien und XLIFF', static function () use ($r, $ids, $senden, $token): void {
    $id = (int) $ids['eigen']['post']['draft'];
    $fremd = "articles/temp/user-{$r->id['rita']}/geheim.png";
    $datei = $r->site->dir . '/uploads/' . $fremd;
    is_dir(dirname($datei)) || mkdir(dirname($datei), 0755, true);
    file_put_contents($datei, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $antwort = $senden('nina', '/admin/posts', ['_action' => 'save', 'id' => (string) $id, 'title' => 'Mit Datei', 'slug' => 'mit-datei', 'status' => 'draft', 'category_id' => '1', 'featured_image_temp_path' => $fremd]);
    T::check(is_file($datei) && $r->wert('SELECT title FROM cms_posts WHERE id = ?', [$id]) !== 'Mit Datei', 'Die Datei eines anderen Kontos bleibt liegen: ' . $antwort['meldung']);

    $nummer = (int) $ids['fremd']['post']['published'];
    $xliff = $r->holen('admin', "/admin/translations?action=xliff&type=post&id={$nummer}&locale=fr")['body'];
    T::check(str_contains($xliff, 'Geheimsache'), 'Die Administration exportiert den Inhalt');
    $import = $r->site->dir . '/angriff.xlf';
    file_put_contents($import, (string) preg_replace('~(<source[^>]*>)(.*?)</source>(\s*<target[^>]*>.*?</target>)?~s', '$1$2</source><target>Angriff</target>', $xliff));
    $vorher = $r->wert("SELECT title FROM cms_content_translations WHERE entity_type = 'post' AND entity_id = ? AND locale = 'fr'", [$nummer]);
    $kanal = curl_init($r->site->base . '/admin/translations');
    curl_setopt_array($kanal, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $r->jar['nina'], CURLOPT_COOKIEJAR => $r->jar['nina'], CURLOPT_USERAGENT => 'Mozilla/5.0 (X11; Linux x86_64) cms-live-site',
        CURLOPT_POSTFIELDS => ['csrf_token' => $token('nina', '/admin/translations'), 'action' => 'import_xliff', 'live' => '1', 'xliff_file' => new CURLFile($import, 'application/xml', 'angriff.xlf')]]);
    curl_exec($kanal);
    T::check(curl_getinfo($kanal, CURLINFO_RESPONSE_CODE) < 400, 'Der Import wird angenommen');
    T::same($vorher, $r->wert("SELECT title FROM cms_content_translations WHERE entity_type = 'post' AND entity_id = ? AND locale = 'fr'", [$nummer]), 'Er ändert keinen fremden Inhalt');
});

T::run('Keine Fehler im Protokoll', static function () use ($r): void {
    T::same('', $r->fehler(), 'PHP-Meldungen und abgebrochene Aufrufe');
});

T::finish('content-rights-bypass');
