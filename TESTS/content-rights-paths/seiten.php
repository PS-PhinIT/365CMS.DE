<?php
/** Teil von content-rights-paths: dieselben Mengen auf den Seiten der Verwaltung, in den Schnittstellen und auf der Website. */

declare(strict_types=1);

$config = $r->site->dir . '/config/app.php';
file_put_contents($config, preg_replace("/define\('JWT_SECRET',\s*''\)/", "define('JWT_SECRET', '" . bin2hex(random_bytes(24)) . "')", (string) file_get_contents($config), -1, $gesetzt));
T::same(1, $gesetzt, 'JWT_SECRET gesetzt');

$beitrag = $seite = [];
foreach (['news' => ['Offene Meldung', $news], 'technik' => ['Geheime Anleitung', $technik]] as $bereich => [$titel, $kategorie]) {
    foreach (['draft', 'published'] as $status) {
        $zusatz = ['status' => $status] + ($status === 'published' ? ['published_at' => '2026-01-01 10:00:00'] : []);
        $beitrag[$bereich][$status] = $r->inhalt('posts', "{$titel} {$status}", 'rita', $kategorie, $zusatz);
        $seite[$bereich][$status] = $r->inhalt('pages', "{$titel} Seite {$status}", 'rita', $kategorie, $zusatz);
    }
    $r->inhalt('posts', "{$titel} Papierkorb", 'rita', $kategorie, ['status' => 'trash', 'trashed_at' => '2026-12-01 10:00:00', 'previous_status' => 'draft']);
}
foreach (['post', 'page'] as $typ) {
    $r->regel('nachrichten', $typ, [$news], 'view,create,edit,publish,trash,delete');
    $r->regel('technikteam', $typ, [$technik], 'view,create,edit,publish,trash,delete');
}

T::run('T461-27 Seiten der Verwaltung zeigen nur den eigenen Bereich', static function () use ($r): void {
    foreach (['/admin' => false, '/admin/posts' => true, '/admin/posts?status=published' => true, '/admin/pages' => true, '/admin/editorial-calendar' => false, '/admin/translations' => true, '/admin/trash?type=post' => true, '/admin/content-reviews' => false,
        '/admin/content-releases' => false, '/admin/editorial-calendar-api?action=events&start=2025-12-28&end=2026-02-01&published=1' => true, '/admin/admin-ui?action=command_search&q=Anleitung' => false, '/admin/accessibility-report' => false] as $weg => $inhalt) {
        $antwort = $r->holen('nina', $weg);
        T::check($antwort['status'] === 200 && !str_contains($antwort['body'], 'Geheime Anleitung'), $weg . ': kein fremder Titel', (string) $antwort['status'] . ' ' . mb_substr($antwort['body'], 0, 200));
        T::check(!$inhalt || str_contains($antwort['body'], 'Offene Meldung'), $weg . ': eigene Inhalte da');
        T::check(!$inhalt || str_contains($r->holen('rita', $weg)['body'], 'Geheime Anleitung'), $weg . ': Rolle ohne Regel sieht alles');
    }
});

T::run('Werkzeuge der ganzen Website bleiben Administratoren vorbehalten (W15 bis W19, W23)', static function () use ($r): void {
    foreach (['/admin/import-export', '/admin/seo-meta', '/admin/seo-audit', '/admin/link-checker', '/admin/post-categories', '/admin/post-tags', '/admin/settings', '/admin/content-types', '/admin/custom-fields', '/admin/comments', '/admin/media', '/admin/content-changes', '/admin/site-tables'] as $weg) {
        $antwort = $r->holen('nina', $weg);
        T::check($antwort['status'] !== 200 && !str_contains($antwort['body'], 'Geheime'), $weg . ': öffnet sich nicht', (string) $antwort['status']);
    }
});

T::run('T461-32 Ältere API', static function () use ($r): void {
    $token = [];
    foreach (['nina', 'tina', 'rita'] as $konto) {
        $antwort = $r->holen($konto, '/api/v1/auth/token', [], ['Origin: ' . $r->site->base, 'Sec-Fetch-Site: same-origin']);
        $token[$konto] = (string) (json_decode($antwort['body'], true)['access_token'] ?? '');
        T::check($token[$konto] !== '', $konto . ': Token', $antwort['status'] . ' ' . mb_substr($antwort['body'], 0, 200));
    }
    $lies = static function (string $konto, string $slug, bool $jwt) use ($r, $token): array {
        $antwort = $jwt ? $r->site->request('/api/v1/pages/' . $slug, null, null, ['Authorization: Bearer ' . $token[$konto]]) : $r->holen($konto, '/api/v1/pages/' . $slug);

        return [$antwort['status'], $antwort['body']];
    };
    foreach ([false, true] as $jwt) {
        $wie = $jwt ? 'mit Token: ' : 'mit Sitzung: ';
        [$status, $text] = $lies('nina', 'geheime-anleitung-seite-draft', $jwt);
        T::same([404, $lies('nina', 'gibt-es-nicht', $jwt)[1]], [$status, $text], $wie . 'fremder Entwurf wie eine fehlende Seite');
        T::same(200, $lies('nina', 'offene-meldung-seite-draft', $jwt)[0], $wie . 'Entwurf im eigenen Bereich');
        T::same(200, $lies('rita', 'geheime-anleitung-seite-draft', $jwt)[0], $wie . 'Rolle ohne Regel');
        [$status, $text] = $lies('nina', 'geheime-anleitung-seite-published', $jwt);
        T::check($status === 200 && !str_contains($text, '"author_id"') && !str_contains($text, '"category_id"'), $wie . 'veröffentlichte fremde Seite nur mit öffentlichen Angaben', $text);
    }
});

T::run('T461-31 und T461-52 Vorschau auf der Website', static function () use ($r, $beitrag, $seite): void {
    foreach (['post' => ['posts', 'postForm', $beitrag], 'page' => ['pages', 'pageForm', $seite]] as $typ => [$art, $formular, $ids]) {
        T::same([200, 404], array_map(static fn (int $id): int => $r->holen('nina', "/preview/review?type={$typ}&id={$id}")['status'], [$ids['news']['draft'], $ids['technik']['draft']]), $typ . ': gespeicherter Entwurf im Bereich, außerhalb nicht gefunden');
        $token = $r->formular('nina', "/admin/{$art}?action=edit&id={$ids['news']['draft']}", $formular)['_schnittstelle'];
        $live = static fn (int $id): int => $r->holen('nina', '/preview/live', ['content_type' => $typ, 'id' => (string) $id, 'editor_locale' => 'de', 'csrf_token' => $token, 'title' => 'Frisch', 'slug' => 'x', 'content' => $r->dokument('Absatz'), 'status' => 'draft'])['status'];
        T::same([200, 404], [$live($ids['news']['draft']), $live($ids['technik']['draft'])], $typ . ': Live-Vorschau ebenso');
    }
    T::check(!str_contains($r->holen('nina', '/?s=Geheime')['body'], 'Geheime Anleitung draft'), 'Website zeigt Entwürfe ohnehin nicht');
});

T::run('T461-53 Prüfer für Barrierefreiheit', static function () use ($r, $beitrag): void {
    foreach ([['news', 'Offene Meldung published'], ['technik', 'Geheime Anleitung published']] as [$bereich, $titel]) {
        $pruefung = $r->einfuegen('accessibility_checks', ['source_type' => 'post', 'source_id' => $beitrag[$bereich]['published'], 'locale' => 'de', 'source_title' => $titel, 'source_status' => 'published', 'error_count' => 1, 'checked_at' => '2026-12-01 10:00:00', 'seen_at' => '2026-12-01 10:00:00']);
        $r->einfuegen('accessibility_findings', ['check_id' => $pruefung, 'rule_key' => 'image_alt', 'severity' => 'error', 'fingerprint' => sha1($titel), 'first_seen_at' => '2026-12-01 10:00:00']);
        T::check($pruefung > 0, $bereich . ' geprüft');
    }
    foreach (['nina' => [true, false], 'tina' => [false, true], 'rita' => [true, true]] as $konto => $soll) {
        $bericht = $r->holen($konto, '/admin/accessibility-report')['body'];
        T::same($soll, [str_contains($bericht, 'Offene Meldung published'), str_contains($bericht, 'Geheime Anleitung published')], $konto . ': Bericht folgt dem Bereich');
    }
});
