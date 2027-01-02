<?php
/** Hochladen im Editor: Ordner je Konto, fremde temporäre Dateien, Mediathek und Blöcke. */

declare(strict_types=1);

$bild = tempnam(sys_get_temp_dir(), 'cms-editors-') . '.png';
$malen = static function (int $farbe) use ($bild): void {
    $flaeche = imagecreatetruecolor(40, 30);
    imagefill($flaeche, 0, 0, $farbe);
    imagepng($flaeche, $bild);
};
$malen(0x336699);
register_shutdown_function(static function () use ($bild): void {
    @unlink($bild);
    @unlink(substr($bild, 0, -4));
});
$tokenVon = static fn (string $konto): string => $r->formular($konto, '/admin/posts?action=edit', 'postForm')['_medien'];
$hoch = static function (string $konto, string $aktion, string $typ, array $mehr = [], ?string $token = null) use ($r, $bild, $tokenVon): array {
    $datei = new CURLFile($bild, 'image/png', 'bild.png');
    $antwort = $r->holen($konto, '/api/media', ['action' => $aktion, 'content_type' => $typ, $aktion === 'upload_file' ? 'file' : 'image' => $datei] + $mehr, ['X-CSRF-Token: ' . ($token ?? $tokenVon($konto))]);

    T::check($antwort['status'] !== 200 || str_contains($antwort['body'], '"success":1'), $konto . ' ' . $aktion, $antwort['body']);

    return ['status' => $antwort['status']] + (json_decode($antwort['body'], true) ?? ['body' => $antwort['body']]);
};
$pfad = static function (array $antwort): string {
    $url = (string) ($antwort['file']['url'] ?? '');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $werte);

    return (string) ($werte['path'] ?? preg_replace('#^.*/uploads/#', '', $url));
};

T::run('Dateien landen im temporären Ordner des Kontos, das Ziel lässt sich nicht wählen', static function () use ($r, $hoch, $pfad, $malen): void {
    $eigener = '/temp/user-' . $r->id['rita'] . '/';
    foreach (['post' => 'articles', 'page' => 'pages'] as $typ => $ordner) {
        foreach (['upload_image', 'upload_featured', 'upload_file'] as $nummer => $aktion) {
            $malen(0x100000 * ($nummer + 1) + ($typ === 'post' ? 1 : 2));
            $antwort = $hoch('rita', $aktion, $typ, ['content_slug' => 'fremder-ordner', 'slug' => 'fremder-ordner', 'draft_key' => 'user-1', 'is_new' => '0']);
            T::check($antwort['status'] === 200 && str_starts_with($pfad($antwort), $ordner . $eigener), "{$aktion} {$typ}", json_encode($antwort) ?: '');
            T::check(is_file($r->site->dir . '/uploads/' . $pfad($antwort)), "{$aktion} {$typ}: Datei liegt dort");
            if ($aktion === 'upload_featured') {
                T::check(str_starts_with((string) $antwort['temp_path'], $ordner . $eigener) && $antwort['is_temp'] === true, 'Beitragsbild als temporär gemeldet');
            }
        }
    }
    foreach (['hub', 'events', ''] as $typ) {
        $antwort = $hoch('rita', 'upload_file', $typ);
        T::same(403, $antwort['status'], 'Datei für „' . $typ . '“ abgelehnt');
    }
    T::same(403, $hoch('theo', 'upload_featured', 'page')['status'], 'ohne Zugang zu Seiten kein Bild für Seiten');
    T::same(200, $hoch('theo', 'upload_featured', 'post')['status'], 'eigene Beiträge: Beitragsbild erlaubt');
});

T::run('Mediathek nur mit manage_media', static function () use ($r, $tokenVon): void {
    foreach (['rita' => 403, 'mara' => 200] as $konto => $status) {
        foreach (['list_images', 'list_files'] as $aktion) {
            $antwort = $r->holen($konto, '/api/media?action=' . $aktion, null, ['X-CSRF-Token: ' . $tokenVon($konto)]);
            T::same($status, $antwort['status'], "{$konto}: {$aktion}");
            T::same($status === 403, str_contains($antwort['body'], 'Medien verwalten'), "{$konto}: {$aktion} nennt das fehlende Recht");
        }
    }
    $ohne = $r->holen('rita', '/admin/posts?action=edit')['body'];
    $mit = $r->holen('mara', '/admin/posts?action=edit')['body'];
    T::check(str_contains($ohne, ' data-editorjs-no-library') && !str_contains($ohne, 'class="featured-picker__search"') && str_contains($ohne, 'class="featured-picker__upload"'), 'Editor ohne Mediathek, mit Hochladen');
    T::check(!str_contains($mit, ' data-editorjs-no-library') && str_contains($mit, 'class="featured-picker__search"'), 'mit Recht beides');
});

T::run('Blöcke: Download nur mit Recht an Downloads', static function () use ($r): void {
    $ohne = $r->holen('rita', '/admin/posts?action=edit')['body'];
    $mit = $r->holen('mara', '/admin/posts?action=edit')['body'];
    T::check(str_contains($ohne, 'data-editorjs-no-insert="download"') && !str_contains($mit, 'data-editorjs-no-insert'), 'Kennzeichen am Editor');
    foreach (['form_choices', 'reusable_block_choices'] as $aktion) {
        T::same([200, 200, 302], [$r->holen('rita', '/admin/post-editor-api?action=' . $aktion)['status'], $r->holen('mara', '/admin/post-editor-api?action=' . $aktion)['status'], $r->holen('editorin', '/admin/post-editor-api?action=' . $aktion)['status']], $aktion);
    }
    T::same([403, 200], [$r->holen('rita', '/admin/post-editor-api?action=download_search')['status'], $r->holen('mara', '/admin/post-editor-api?action=download_search')['status']], 'Suche nach Downloads');
});

T::run('T461-44: temporäre Dateien gehören dem Konto', static function () use ($r, $hoch, $pfad, $malen): void {
    $speichern = static function (string $konto, string $art, string $slug, string $url, array $mehr = [], int $id = 0) use ($r): int {
        $felder = $r->formular($konto, "/admin/{$art}?action=edit" . ($id > 0 ? '&id=' . $id : ''), $art === 'posts' ? 'postForm' : 'pageForm');
        $r->holen($konto, '/admin/' . $art, $mehr + ['title' => 'Mit Bild', 'slug' => $slug, 'content' => $r->dokument('Text', $url), 'status' => 'draft', 'category_id' => '0'] + $felder);

        return (int) $r->wert("SELECT id FROM cms_{$art} WHERE slug = ?", [$slug]);
    };
    foreach (['posts' => ['post', 'articles'], 'pages' => ['page', 'pages']] as $art => [$typ, $ordner]) {
        $malen(random_int(1, 0xFFFFFF));
        $fremd = $hoch('robert', 'upload_image', $typ);
        $datei = $r->site->dir . '/uploads/' . $pfad($fremd);
        T::same(0, $speichern('rita', $art, 'fremd-' . $typ, $fremd['file']['url']), "{$art}: fremde Datei im Text abgelehnt");
        T::same(0, $speichern('rita', $art, 'fremd-bild-' . $typ, '', ['featured_image' => '/uploads/' . $pfad($fremd), 'featured_image_temp_path' => $pfad($fremd)]), "{$art}: fremde Datei als Beitragsbild abgelehnt");
        T::same(0, $speichern('rita', $art, 'fremd-pfad-' . $typ, '', ['featured_image' => '', 'featured_image_temp_path' => $pfad($fremd)]), "{$art}: fremde Datei nur als Pfad abgelehnt");
        foreach (['og_image', 'twitter_image'] as $feld) {
            T::same(0, $speichern('rita', $art, 'fremd-' . strtr($feld, '_', '-') . '-' . $typ, '', [$feld => $fremd['file']['url']]), "{$art}: fremde Datei in {$feld} abgelehnt");
        }
        T::check(is_file($datei), "{$art}: fremde Datei liegt noch an ihrem Platz");

        $malen(random_int(1, 0xFFFFFF));
        $eigen = $hoch('rita', 'upload_image', $typ);
        $malen(random_int(1, 0xFFFFFF));
        $titelbild = $hoch('rita', 'upload_featured', $typ);
        $id = $speichern('rita', $art, 'eigen-' . $typ, $eigen['file']['url'], ['featured_image' => $titelbild['file']['url'], 'featured_image_temp_path' => $titelbild['temp_path']]);
        $zeile = $r->pdo->query("SELECT content, featured_image FROM cms_{$art} WHERE id = {$id}")->fetch() ?: ['content' => '', 'featured_image' => ''];
        T::check($id > 0 && !str_contains(rawurldecode($zeile['content'] . $zeile['featured_image']), '/temp/') && str_contains(rawurldecode(str_replace('\/', '/', $zeile['content'])), $ordner . '/eigen-' . $typ . '/') && str_contains(rawurldecode($zeile['featured_image']), $ordner . '/eigen-' . $typ . '/'), "{$art}: eigene Dateien liegen beim Inhalt", json_encode($zeile) ?: '');
        T::check(!is_file($r->site->dir . '/uploads/' . $pfad($eigen)), "{$art}: temporäre Datei verschoben");

        // Was schon im gespeicherten Inhalt steht, sperrt das Konto danach nicht aus.
        $r->pdo->prepare("UPDATE cms_{$art} SET content = ? WHERE id = ?")->execute([$r->dokument('Text', $fremd['file']['url']), $id]);
        $speichern('rita', $art, 'eigen-' . $typ, $fremd['file']['url'], ['title' => 'Übernommen'], $id);
        T::same('Übernommen', $r->wert("SELECT title FROM cms_{$art} WHERE id = ?", [$id]), "{$art}: gespeicherter Verweis bleibt gültig");
        $r->pdo->prepare('UPDATE cms_seo_meta SET og_image = ? WHERE content_type = ? AND content_id = ?')->execute([$fremd['file']['url'], $typ, $id]);
        $speichern('rita', $art, 'eigen-' . $typ, '', ['title' => 'Mit Vorschaubild', 'og_image' => $fremd['file']['url']], $id);
        T::same(['Mit Vorschaubild', $fremd['file']['url']], [$r->wert("SELECT title FROM cms_{$art} WHERE id = ?", [$id]), $r->wert('SELECT og_image FROM cms_seo_meta WHERE content_type = ? AND content_id = ?', [$typ, $id])], "{$art}: gespeichertes Vorschaubild bleibt gültig");
    }
});

T::run('Administratoren verwenden jede Datei, Mitglieder bleiben bei ihren Wegen', static function () use ($r, $hoch, $pfad): void {
    $antwort = $hoch('admin', 'upload_image', 'post', ['content_slug' => 'mein-ordner']);
    T::check(str_starts_with($pfad($antwort), 'articles/mein-ordner/'), 'Administration wählt den Ordner wie bisher', json_encode($antwort) ?: '');
    $fremd = $hoch('rita', 'upload_image', 'post');
    $felder = $r->formular('admin', '/admin/posts?action=edit', 'postForm');
    $r->holen('admin', '/admin/posts', ['title' => 'Admin', 'slug' => 'admin-mit-bild', 'content' => $r->dokument('Text', $fremd['file']['url']), 'status' => 'draft', 'category_id' => '0'] + $felder);
    T::check((int) $r->wert("SELECT id FROM cms_posts WHERE slug = 'admin-mit-bild'") > 0, 'Administration übernimmt eine fremde Datei');
    T::same(403, $hoch('editorin', 'upload_featured', 'post', [], 'x')['status'], 'ohne content.editors wie in 4.6.0 abgelehnt');
});

T::run('T461-44: Arbeitsfassung eines veröffentlichten Beitrags', static function () use ($r, $hoch): void {
    require_once dirname(__DIR__) . '/content-drafts-editor/fenster.php';
    Fenster::$site = $r->site;
    $id = $r->inhalt('posts', 'Veröffentlicht', 'rita', null, ['content' => $r->dokument('Text'), 'status' => 'published', 'published_at' => '2026-01-01 10:00:00']);
    $fremd = $hoch('robert', 'upload_image', 'post')['file']['url'];
    $eigen = $hoch('rita', 'upload_image', 'post')['file']['url'];
    $antwort = (new Fenster($id, $r->jar['rita']))->autosave(['content' => $r->dokument('Neu', $fremd)])['data'];
    T::check(($antwort['success'] ?? null) === false && str_contains((string) ($antwort['error'] ?? ''), 'temporäre Datei'), 'fremde Datei abgelehnt', json_encode($antwort, JSON_UNESCAPED_UNICODE) ?: '');
    $antwort = (new Fenster($id, $r->jar['rita']))->autosave(['content' => $r->dokument('Neu', $eigen)])['data'];
    T::check(($antwort['success'] ?? null) === true, 'eigene Datei angenommen', json_encode($antwort, JSON_UNESCAPED_UNICODE) ?: '');
});
