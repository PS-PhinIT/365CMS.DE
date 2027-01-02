<?php
/** Seite und Formulare der Zugriffsregeln: Token, Rechte, eingeschleuster Code, fremde Ziele. */

declare(strict_types=1);

T::run('S461-11 Jede Aktion verlangt Token und Recht', static function () use ($r, $p, $news): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Mitglieder');
    $bestand = static fn (): string => (string) json_encode([$r->pdo->query('SELECT * FROM cms_access_rules')->fetchAll(PDO::FETCH_ASSOC), $r->pdo->query('SELECT * FROM cms_access_rule_conditions')->fetchAll(PDO::FETCH_ASSOC), $r->pdo->query('SELECT id, access_rule_id FROM cms_post_categories')->fetchAll(PDO::FETCH_ASSOC), $r->pdo->query("SELECT option_name, option_value FROM cms_settings WHERE option_name LIKE 'content_access%'")->fetchAll(PDO::FETCH_ASSOC)]);
    // Die Liste der Beiträge legt beim ersten Aufruf ihre Standardkategorien an.
    $r->holen('petra', '/admin/posts');
    $vorher = $bestand();
    $html = $r->holen('admin', Regelpflege::SEITE . '?edit=' . $regel)['body'] . $r->holen('admin', Regelpflege::SEITE)['body'];
    preg_match_all('/name="action" value="([a-z_]+)"/', $html, $aktionen);
    $aktionen = array_unique([...$aktionen[1], 'save', 'delete', 'copy', 'assign', 'default']);
    T::check(count($aktionen) >= 5, 'Aktionen gefunden', implode(', ', $aktionen));
    $werte = static fn (string $aktion): array => ['action' => $aktion, 'id' => (string) $regel, 'rule_id' => (string) $regel, 'version' => '1', 'name' => 'Gekapert', 'logged_in' => '1', 'type' => 'category', 'category_id' => (string) $news, 'target' => (string) $news, 'access_rule' => (string) $regel, 'confirm' => '1', 'confirmed' => '1'];
    foreach ($aktionen as $aktion) {
        foreach (['admin' => 'falsch', 'regina' => '', 'petra' => 'falsch', 'otto' => 'falsch', '' => 'falsch'] as $konto => $token) {
            $r->holen((string) $konto, Regelpflege::SEITE, $werte($aktion) + ['csrf_token' => $token]);
        }
    }
    T::same($vorher, $bestand(), 'nichts geändert');
    // Gültiges Token einer anderen Seite.
    preg_match('/name="csrf_token" value="([^"]+)"/', $r->holen('petra', '/admin/posts')['body'], $fremd);
    foreach ($aktionen as $aktion) {
        $r->holen('petra', Regelpflege::SEITE, $werte($aktion) + ['csrf_token' => $fremd[1] ?? '']);
    }
    T::same([true, $vorher], [($fremd[1] ?? '') !== '', $bestand()], 'Token der Beiträge hilft ohne Recht nicht');
});

T::run('S461-49 Code in Name und Hinweistext bleibt Text', static function () use ($r, $p, $news): void {
    $p->leeren();
    $r->pdo->exec("DELETE FROM cms_post_categories");
    $boese = '<img src=x onerror=alert(1)>"\'</script><script>alert(2)</script>';
    $id = $p->anlegen($boese, ['logged_in' => '1', 'notice_de' => $boese, 'notice_en' => $boese]);
    $kategorie = $r->einfuegen('post_categories', ['name' => $boese, 'slug' => 'boese', 'access_rule_id' => $id]);
    $beitrag = $p->inhalt('post', 'admin', $kategorie, $id, ['title' => $boese]);
    $geerbt = $p->inhalt('post', 'admin', $kategorie);
    $seite = $p->inhalt('page', 'admin', $kategorie, $id);
    $slug = static fn (string $tabelle, int $nr): string => (string) $r->wert("SELECT slug FROM cms_{$tabelle} WHERE id = ?", [$nr]);
    $wege = [Regelpflege::SEITE, Regelpflege::SEITE . "?edit={$id}", Regelpflege::SEITE . "?view={$id}", "/admin/posts?action=edit&id={$beitrag}", "/admin/posts?action=edit&id={$geerbt}", "/admin/pages?action=edit&id={$seite}", '/admin/posts', "/admin/posts?access={$id}", '/admin/pages', '/admin/security-audit', '/admin/post-categories'];
    foreach ($wege as $weg) {
        ['status' => $status, 'body' => $html] = $r->holen('admin', $weg);
        T::same([200, false, false], [$status, str_contains($html, '<img src=x'), str_contains($html, '<script>alert(2)')], $weg);
    }
    $p->senden('admin', Regelpflege::SEITE . "?edit={$id}", 'accessRuleForm', ['logged_in' => '1', 'notice_de' => $boese . ' neu']);
    foreach (['/blog/' . $slug('posts', $beitrag), '/' . $slug('pages', $seite), '/en/blog/' . $slug('posts', $beitrag), '/blog'] as $weg) {
        $html = $r->holen('', $weg)['body'];
        T::same([false, false], [str_contains($html, '<img src=x'), str_contains($html, '<script>alert(2)')], 'Website ' . $weg);
    }
    $eintrag = $r->holen('admin', '/admin/posts?action=edit&id=' . $beitrag)['body'];
    preg_match('/data-editorjs-access-rules="([^"]*)"/', $eintrag, $daten);
    T::same($boese, json_decode(html_entity_decode($daten[1] ?? '', ENT_QUOTES), true)['rules'][0]['name'] ?? '', 'Regeln für das Blockmenü: unverändert im Attribut');
    $r->pdo->exec("DELETE FROM cms_post_categories");
});

T::run('S461-49 Ziel des Knopfes', static function () use ($r, $p): void {
    $p->leeren();
    foreach (['javascript:alert(1)', " java\tscript:alert(1)", 'JaVaScRiPt:alert(1)', 'data:text/html,x', 'vbscript:x', '//fremd.example/x', '/\\fremd.example', '\\\\fremd.example', "https://a.example/\"onclick=\"x", "http://a.example@b.example/\r\nSet-Cookie: x=1"] as $ziel) {
        $p->senden('admin', Regelpflege::SEITE . '?new=empty', 'accessRuleForm', ['name' => 'Ziel', 'logged_in' => '1', 'button_url' => $ziel]);
        $gespeichert = $r->wert("SELECT button_url FROM cms_access_rules WHERE name = 'Ziel'");
        T::check($gespeichert === false || preg_match('#^(https?://[a-z0-9.@-]+(/.*)?|/(?![/\\\\]).*)$#iD', (string) $gespeichert) === 1, 'nur http, https oder eigener Pfad: ' . json_encode($ziel), var_export($gespeichert, true));
        if ($gespeichert !== false) {
            $beitrag = $p->inhalt('post', 'admin', null, (int) $r->wert('SELECT id FROM cms_access_rules'));
            $html = $r->holen('', '/blog/' . $r->wert('SELECT slug FROM cms_posts WHERE id = ?', [$beitrag]))['body'];
            $attribute = Rollenpflege::dokument($html)->querySelector('.cms-access-notice__button--secondary')?->getAttributeNames();
            T::same(['class', 'href'], $attribute, 'kein weiteres Attribut am Knopf: ' . json_encode($ziel));
        }
        $r->pdo->exec('DELETE FROM cms_access_rules');
    }
    $id = $p->anlegen('Fremdes Ziel', ['logged_in' => '1', 'button_url' => 'https://shop.example/premium?a=1&b=2']);
    $beitrag = $p->inhalt('post', 'admin', null, $id);
    $html = $r->holen('', '/blog/' . $r->wert('SELECT slug FROM cms_posts WHERE id = ?', [$beitrag]))['body'];
    T::check(str_contains($html, 'href="https://shop.example/premium?a=1&amp;b=2"'), 'eine fremde Website ist ein gewolltes Ziel');
});

T::run('Anmeldung nach dem Hinweis leitet nur auf die eigene Website', static function () use ($r, $p): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Mitglieder');
    $slug = (string) $r->wert('SELECT slug FROM cms_posts WHERE id = ?', [$p->inhalt('post', 'admin', null, $regel)]);
    $html = $r->holen('', '/blog/' . $slug)['body'];
    T::same(1, preg_match('#class="cms-access-notice__button" href="(/[^"]*\?redirect=%2Fblog%2F' . $slug . ')"#', $html, $knopf), 'Ziel des Knopfes');
    $anmeldung = (string) strtok($knopf[1] ?? '/cms-login', '?');
    foreach (['//fremd.example', 'https://fremd.example/x', '/\\fremd.example', '\\\\fremd.example', '/%5Cfremd.example', "/\t/fremd.example", 'javascript:alert(1)', 'https:fremd.example', '/..//fremd.example', '///fremd.example'] as $ziel) {
        $antwort = $r->holen('otto', $anmeldung . '?redirect=' . rawurlencode($ziel));
        $wohin = (string) ($antwort['location'] ?? '');
        T::check(!str_contains($wohin, 'fremd.example') || (str_starts_with($wohin, '/') && !preg_match('#^/[/\\\\\t]#', $wohin)) || str_starts_with($wohin, $r->site->base . '/'), 'redirect=' . json_encode($ziel), $antwort['status'] . ' ' . $wohin);
        $formular = $r->holen('', $anmeldung . '?redirect=' . rawurlencode($ziel))['body'];
        preg_match('/name="redirect(?:_to)?" value="([^"]*)"/', $formular, $feld);
        $wert = html_entity_decode($feld[1] ?? '', ENT_QUOTES);
        T::check(preg_match('#^(?:$|/(?![/\\\\]))#', $wert) === 1, 'Formular übernimmt es nicht: ' . json_encode($ziel), $wert);
    }
});
