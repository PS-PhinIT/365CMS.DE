<?php
/** Wer was öffnet: Standardrollen wie in 4.6.0, Rollen mit `content.editors`, Menü, Startseite und jeder Link darin. */

declare(strict_types=1);

$seiten = ['posts', 'pages', 'editorial-calendar', 'translations', 'trash'];
$adressen = ['/admin', ...array_map(static fn (string $name): string => '/admin/' . $name, $seiten)];

T::run('T461-01 und T461-02: Standardrollen kommen in keine Seite der Redaktion', static function () use ($r, $adressen, $beitrag, $seite): void {
    foreach (['mitglied', 'autorin', 'editorin'] as $konto) {
        foreach ([...$adressen, '/admin/posts?action=edit', '/admin/posts?action=edit&id=' . $beitrag['news'], '/admin/pages?action=edit&id=' . $seite['news'], '/admin/post-editor-api?action=token', '/admin/link-suggestions', '/admin/editorial-calendar-api?action=events'] as $adresse) {
            $antwort = $r->holen($konto, $adresse);
            T::same([302, '/member/dashboard'], [$antwort['status'], (string) parse_url($antwort['location'], PHP_URL_PATH)], $konto . ' ' . $adresse);
        }
        T::check(!str_contains($r->holen($konto, '/member/dashboard')['body'], 'href="' . $r->site->base . '/admin"'), $konto . ': Mitgliederbereich ohne Link in die Verwaltung');
    }
    foreach ($adressen as $adresse) {
        $antwort = $r->holen('', $adresse);
        T::check($antwort['status'] === 302 && str_contains($antwort['location'], 'login'), 'ohne Anmeldung zur Anmeldeseite: ' . $adresse, $antwort['status'] . ' ' . $antwort['location']);
    }
});

T::run('T461-01: Den eigenen Entwurf sieht ein Konto auch ohne Recht zum Bearbeiten, wie in 4.6.0', static function () use ($r): void {
    $typ = $r->einfuegen('content_types', ['slug' => 'bericht', 'label' => 'Berichte', 'settings_json' => '{"v":1}', 'route_prefix' => 'berichte']);
    T::same('', trim($r->php('if (array_filter(["edit_own_posts", "edit_all_posts", "manage_pages"], static fn (string $recht): bool => !empty(cms_load_role_capabilities("member")[$recht]))) { echo "Recht vorhanden"; }')), 'die Rolle hat keines der Rechte');
    foreach (['mitglied' => 200, 'mara' => 404] as $autor => $soll) {
        $werte = ['status' => 'draft', 'content' => $r->dokument('Entwurfswort')];
        $r->inhalt('posts', "Entwurf Beitrag {$autor}", $autor, null, $werte);
        $r->inhalt('pages', "Entwurf Seite {$autor}", $autor, null, $werte);
        $r->einfuegen('content_entries', $werte + ['content_type_id' => $typ, 'title' => 'Entwurf Eintrag', 'slug' => "entwurf-eintrag-{$autor}", 'author_id' => $r->id[$autor]]);
        $beitrag = trim($r->php('echo parse_url(CMS\\Services\\PermalinkService::getInstance()->buildPostPathFromValues("entwurf-beitrag-' . $autor . '"), PHP_URL_PATH);'));
        foreach (['Beitrag' => $beitrag, 'Seite' => "/entwurf-seite-{$autor}", 'Eintrag' => "/berichte/entwurf-eintrag-{$autor}"] as $art => $weg) {
            $antwort = $r->holen('mitglied', $weg);
            T::same([$soll, $soll === 200], [$antwort['status'], str_contains($antwort['body'], 'Entwurfswort')], "{$art} von {$autor}, angesehen als Mitglied: {$weg}");
            T::same(404, $r->holen('', $weg)['status'], "{$art} von {$autor}, Gast");
        }
    }
});

T::run('T461-48: Abgewiesene Aufrufe anderer Seiten laden die Rechte der Rolle nicht', static function () use ($r): void {
    $laden = static fn (string $liste): string => trim($r->php('$auth = CMS\\Auth::instance(); (new ReflectionProperty($auth, "currentUser"))->setValue($auth, CMS\\Database::instance()->get_row("SELECT * FROM cms_users WHERE id = ?", [' . $r->id['autorin'] . ']));
        cms_flush_role_capability_cache(); $offen = array_filter(' . $liste . ', CMS\\Services\\AdminMenu\\DelegatedAdminAccess::routerAllows(...)); echo json_encode([array_values($offen), array_keys(cms_role_capability_memo())]);'));
    T::same('[[],[]]', $laden('["users", "settings", "backups", "comments", "downloads", "media", "updates", "roles", "seo-dashboard", "gibt-es-nicht"]'), 'keine Abfrage, kein Zugang');
    T::same('[[],["author"]]', $laden('["posts"]'), 'nur die Seiten der Redaktion fragen nach dem Recht');
});

T::run('Jedes Recht öffnet nur seine Seite', static function () use ($r, $adressen): void {
    $offen = static fn (string $konto): array => array_values(array_filter($adressen, static fn (string $adresse): bool => $r->holen($konto, $adresse)['status'] === 200));
    T::same($adressen, $offen('rita'), 'alle Rechte: alle Seiten');
    T::same(['/admin', '/admin/posts'], $offen('theo'), 'eigene Beiträge: nur Beiträge');
    T::same([], $offen('olga'), 'content.editors und posts.view allein öffnen nichts');
    T::same(['/admin', '/admin/posts'], $offen('mara'), 'ohne manage_pages keine Seiten');
});

T::run('Startseite, Menü und Seiten zeigen nur Ziele, die sich öffnen lassen', static function () use ($r, $beitrag, $seite): void {
    $start = $r->holen('rita', '/admin')['body'];
    preg_match_all('/data-start-item="([^"]+)"/', $start, $kacheln);
    foreach (['content.posts', 'content.pages', 'content.editorial-calendar', 'content.translations', 'content.trash'] as $id) {
        T::check(in_array($id, $kacheln[1], true), 'Kachel ' . $id);
    }
    T::check(str_contains($start, 'Neuer Beitrag') && str_contains($start, 'Neue Seite'), 'Startseite bietet das Anlegen an');
    T::check(str_contains($r->holen('rita', '/member/dashboard')['body'], '/admin"'), 'Mitgliederbereich führt in die Verwaltung');
    foreach (['rita' => ['/admin', '/admin/posts', '/admin/posts?action=edit&id=' . $beitrag['news'], '/admin/pages', '/admin/pages?action=edit&id=' . $seite['news'], '/admin/editorial-calendar', '/admin/translations', '/admin/trash', '/admin/accessibility-report'],
        'theo' => ['/admin', '/admin/posts', '/admin/posts?action=edit&id=' . $beitrag['theo']]] as $konto => $wege) {
        $ziele = [];
        foreach ($wege as $weg) {
            preg_match_all('~<a\b[^>]*\shref="(?:' . preg_quote($r->site->base, '~') . ')?(/admin(?:[/?][^"#]*)?)(?:#[^"]*)?"~', $r->holen($konto, $weg)['body'], $links);
            $ziele += array_fill_keys(array_map(html_entity_decode(...), $links[1]), $weg);
        }
        T::check(count($ziele) > 5, $konto . ': Links gefunden', (string) count($ziele));
        foreach ($ziele as $ziel => $von) {
            T::same(200, $r->holen($konto, (string) $ziel)['status'], "{$konto}: {$ziel} (Link auf {$von})");
        }
    }
});

T::run('Befehlspalette und Ansichten der Listen', static function () use ($r): void {
    $befehle = $r->holen('rita', '/admin/admin-ui?action=commands', null, ['Accept: application/json']);
    T::check($befehle['status'] === 200 && str_contains($befehle['body'], '/admin/posts') && !str_contains($befehle['body'], '/admin/settings') && !str_contains($befehle['body'], '/admin/users'), 'Palette nennt nur offene Seiten', substr($befehle['body'], 0, 300));
    $liste = $r->holen('rita', '/admin/posts')['body'];
    $token = LiveSite::csrfToken($liste, 'action="/admin/list-views"');
    T::check($token !== '', 'Leiste „Ansichten“ über der Liste');
    T::check($r->holen('olga', '/admin/list-views', ['csrf_token' => $token, 'list' => 'posts'])['status'] === 302, 'ohne offene Liste keine Ansichten');
});

T::run('Speichern als Redakteurin', static function () use ($r, $news): void {
    foreach (['posts' => 'postForm', 'pages' => 'pageForm'] as $art => $formular) {
        $felder = $r->formular('rita', "/admin/{$art}?action=edit", $formular);
        $antwort = $r->holen('rita', '/admin/' . $art, ['title' => 'Neu aus der Redaktion', 'slug' => 'neu-redaktion-' . $art, 'content' => $r->dokument('Erster Absatz'), 'status' => 'draft', 'category_id' => (string) $news] + $felder);
        $id = (int) $r->wert("SELECT id FROM cms_{$art} WHERE slug = ?", ['neu-redaktion-' . $art]);
        T::check($antwort['status'] === 303 || $antwort['status'] === 302, $art . ': gespeichert', (string) $antwort['status']);
        T::same($r->id['rita'], (int) $r->wert("SELECT author_id FROM cms_{$art} WHERE id = ?", [$id]), $art . ': Autorin ist das Konto');
        $felder = $r->formular('rita', "/admin/{$art}?action=edit&id={$id}", $formular);
        $r->holen('rita', '/admin/' . $art, ['title' => 'Geändert', 'slug' => 'neu-redaktion-' . $art, 'content' => $r->dokument('Zweiter Absatz'), 'status' => 'draft', 'category_id' => (string) $news] + $felder);
        T::same('Geändert', $r->wert("SELECT title FROM cms_{$art} WHERE id = ?", [$id]), $art . ': geändert');
        $r->holen('rita', '/admin/' . $art, ['_action' => 'delete', 'id' => (string) $id] + $r->formular('rita', "/admin/{$art}?action=edit&id={$id}", $formular));
        T::same('trash', $r->wert("SELECT status FROM cms_{$art} WHERE id = ?", [$id]), $art . ': im Papierkorb');
    }
});
