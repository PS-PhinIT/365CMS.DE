<?php
/** Vorschau-Links und `access_view`: ohne Recht, abgelaufen, widerrufen, mit fremden Werten. */

declare(strict_types=1);

T::run('S461-50 Vorschau-Link: abgelaufen, widerrufen, verändert', static function () use ($r, $p, $news): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Mitglieder');
    foreach (['post', 'page'] as $art) {
        $id = $p->inhalt($art, 'admin', null, $regel, ['status' => 'draft']);
        $link = static fn (): string => basename((string) parse_url($r->php("echo CMS\\Services\\Content\\ContentWorkflow::instance()->createPreviewLink('{$art}', {$id}, 1)['url'];"), PHP_URL_PATH));
        $lage = static fn (string $token, string $konto = ''): array => array_map(static function (string $ansicht) use ($r, $token, $konto, $art): array {
            $antwort = $r->holen($konto, "/preview/{$token}" . ($ansicht !== '' ? "?access_view={$ansicht}" : ''));

            return [$antwort['status'], str_contains($antwort['body'], 'Geheimwort') || str_contains($antwort['body'], 'Inhalt ' . $art)];
        }, ['', 'editor', 'guest', 'member']);
        $token = $link();
        $offen = $r->holen('', "/preview/{$token}");
        T::same([200, true], [$offen['status'], str_contains($offen['body'], 'Geheimwort') && str_contains($offen['body'], 'durch eine Zugriffsregel gesperrt')], "{$art}: gültiger Link zeigt den Text mit dem Hinweis auf die Regel");
        T::same([true, true], [str_contains(strtolower(json_encode($offen['headers'])), 'no-store'), str_contains(strtolower(json_encode($offen['headers'])), 'noindex')], "{$art}: weder Zwischenspeicher noch Suchmaschine");
        $zu = array_fill(0, 4, [404, false]);
        T::same($zu, $lage(substr($token, 0, -1) . ($token[-1] === 'a' ? 'b' : 'a')), "{$art}: verändertes Token");
        $r->pdo->exec("UPDATE cms_content_preview_links SET expires_at = '2020-01-01 00:00:00'");
        T::same([$zu, $zu], [$lage($token), $lage($token, 'otto')], "{$art}: abgelaufen");
        $token = $link();
        $r->php("CMS\\Services\\Content\\ContentWorkflow::instance()->revokePreviewLinks('{$art}', {$id}, 1);");
        T::same($zu, $lage($token), "{$art}: widerrufen");
        $erster = $link();
        $andere = $p->inhalt($art, 'admin', null, $regel, ['title' => 'Andere Sache', 'content' => $r->dokument('Fremdwort'), 'status' => 'draft']);
        $mit = $r->holen('', "/preview/{$erster}?id={$andere}&type={$art}&access_view=editor&access_rule=0")['body'];
        T::same([true, false], [str_contains($mit, 'Geheimwort'), str_contains($mit, 'Fremdwort')], "{$art}: Der Link gilt nur für seinen Inhalt");
        $r->pdo->exec('UPDATE cms_' . $art . "s SET status = 'trash' WHERE id = {$id}");
        T::same($zu, $lage($erster), "{$art}: Inhalt im Papierkorb");
    }
});

T::run('S461-19 S461-21 `access_view` ist kein Recht', static function () use ($r, $p, $news, $technik, $bereich): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Redaktion', ['roles' => ['editor']]);
    $bereich();
    foreach (['post' => 'posts', 'page' => 'pages'] as $art => $weg) {
        $drin = $p->inhalt($art, 'admin', $news, $regel, ['status' => 'draft']);
        $draussen = $p->inhalt($art, 'admin', $technik, $regel, ['status' => 'draft']);
        $slug = (string) $r->wert("SELECT slug FROM cms_{$weg} WHERE id = ?", [$p->inhalt($art, 'admin', null, $regel)]);
        foreach (['editor', 'guest', 'member'] as $ansicht) {
            T::same([404, 404, 404, 200], [
                $r->holen('', "/preview/review?type={$art}&id={$drin}&access_view={$ansicht}")['status'],
                $r->holen('otto', "/preview/review?type={$art}&id={$drin}&access_view={$ansicht}")['status'],
                $r->holen('nina', "/preview/review?type={$art}&id={$draussen}&access_view={$ansicht}")['status'],
                $r->holen('nina', "/preview/review?type={$art}&id={$drin}&access_view={$ansicht}")['status'],
            ], "{$art}, {$ansicht}: Gast, Mitglied, fremder Bereich, eigener Bereich");
            foreach (['', 'otto'] as $konto) {
                $seite = $r->holen($konto, '/' . ($art === 'post' ? 'blog/' : '') . $slug . "?access_view={$ansicht}&access_rule=0")['body'];
                T::same(false, str_contains($seite, 'Geheimwort') || str_contains($seite, 'cms-access-notice--preview'), "{$art}, {$ansicht}: auf der Website ohne Wirkung");
            }
        }
        $felder = ['content_type' => $art, 'id' => (string) $draussen, 'title' => 'X', 'slug' => 'x', 'content' => $r->dokument('Eigener Text'), 'editor_locale' => 'de', 'access_view' => 'editor', 'access_rule' => '0'];
        $antworten = [];
        foreach (['', 'otto', 'nina'] as $konto) {
            $antwort = $r->holen($konto, '/preview/live', $felder + ['csrf_token' => 'falsch']);
            $antworten[] = [$antwort['status'] >= 400, str_contains($antwort['body'], 'Geheimwort') || str_contains($antwort['body'], 'Eigener Text')];
        }
        T::same([[true, false], [true, false], [true, false]], $antworten, "{$art}: Live-Vorschau ohne Recht oder Token");
    }
});
