<?php
/** „Rechte prüfen“: Jede Antwort der Seite stimmt mit dem überein, was beim Speichern wirklich passiert (T461-39). */

declare(strict_types=1);

$r->pdo->exec('DELETE FROM cms_role_content_rules');
$r->php('CMS\\Services\\Content\\Access\\RuleFlags::recount(CMS\\Database::instance());');
$r->pdo->exec('DELETE FROM cms_content_edit_locks');
$news = ['category_mode' => 'selected', 'category_ids' => [$kategorie['news']], 'include_children' => '1'];
$r->konto('petra', 'pruef_ressort', [...$alles, 'delete_all_posts', 'manage_trash']);
$p->anlegen('pruef_ressort', 'post', ['name' => 'Ressort', 'actions' => ['create', 'edit', 'publish', 'trash', 'delete']] + $news);
$p->anlegen('pruef_ressort', 'post', ['name' => 'Alles lesen', 'actions' => ['view']]);
$p->anlegen('pruef_ressort', 'page', ['name' => 'Seiten', 'actions' => ['create', 'edit', 'trash']] + $news);
$r->konto('ute', 'pruef_text', [...$alles, 'delete_all_posts']);
$p->anlegen('pruef_text', 'post', ['name' => 'Nur Text', 'actions' => ['create', 'edit'], 'locale_mode' => 'selected', 'locales' => ['de'], 'field_mode' => 'selected', 'fields' => ['title', 'text', 'tags', 'dates']] + $news);
$p->anlegen('pruef_text', 'page', ['name' => 'Englisch', 'actions' => ['edit'], 'locale_mode' => 'selected', 'locales' => ['en'], 'field_mode' => 'selected', 'fields' => ['title', 'text', 'seo']]);
$r->konto('max', 'pruef_wenig', ['content.editors', 'edit_own_posts']);

$werte = ['content' => $r->dokument('Text'), 'title_en' => 'English', 'content_en' => $r->dokument('Text'), 'meta_title' => 'Meta', 'meta_description' => str_repeat('Beschreibung ', 11), 'featured_image' => '/uploads/alt.jpg'];
$prüflinge = [];
foreach (['post' => 'posts', 'page' => 'pages'] as $art => $tabelle) {
    foreach (['news', 'technik'] as $name) {
        $prüflinge[] = [$art, $r->inhalt($tabelle, 'Prüfling ' . $art . ' ' . $name, 'sven', $kategorie[$name], ['slug_en' => 'pruefling-' . $art . '-' . $name] + ($art === 'post' ? ['excerpt' => 'Auszug'] : []) + $werte)];
    }
}

T::run('T461-39 Antworten der Seite wie beim echten Speichern', static function () use ($r, $p, $kategorie, $prüflinge): void {
    $verglichen = 0;
    foreach (['petra' => 'pruef_ressort', 'ute' => 'pruef_text', 'max' => 'pruef_wenig', 'frei' => 'ohne_regel'] as $konto => $rolle) {
        foreach ($prüflinge as [$art, $id]) {
            foreach (['de', 'en'] as $sprache) {
                $name = $konto . ' ' . $art . ' ' . $id . ' ' . $sprache;
                $seite = $p->pruefen(['role' => 'editor', 'account' => $konto, 'type' => $art, 'content' => $id, 'locale' => $sprache]);
                T::check(count($seite) > 10, $name . ': Seite antwortet', (string) count($seite));
                T::same('later', $seite['checkActions:delete'][0] === 'yes' ? 'yes' : ($seite['checkActions:delete'][0] === 'no' ? 'later' : $seite['checkActions:delete'][0]), $name . ': endgültig löschen erst aus dem Papierkorb');
                $r->pdo->exec('UPDATE cms_' . $art . "s SET status = 'trash' WHERE id = " . $id);
                $seite['trash:delete'] = $p->pruefen(['account' => $konto, 'type' => $art, 'content' => $id, 'locale' => $sprache])['checkActions:delete'] ?? ['?', ''];
                $r->pdo->exec('UPDATE cms_' . $art . "s SET status = 'draft' WHERE id = " . $id);
                $ausgabe = $r->php("require_once '" . __DIR__ . "/echt.php'; CMS\\Bootstrap::instance(); (new ReflectionProperty(CMS\\Auth::class, 'currentUser'))->setValue(CMS\\Auth::instance(), CMS\\Database::instance()->get_row('SELECT * FROM cms_users WHERE id = {$r->id[$konto]}'));
                    \$_SESSION['user_id'] = {$r->id[$konto]}; \$_SESSION['user_role'] = '{$rolle}'; Bereich::antworte([Echt::alles('{$art}', {$id}, {$r->id[$konto]}, '{$sprache}', {$kategorie['regional']}), Echt::\$letzte]);");
                [$echt, $meldungen] = (array) json_decode(explode('@@', $ausgabe)[1] ?? '', true) + [null, []];
                T::check(is_array($echt), $name . ': Aufruf', 'Ausgabe: ' . substr($ausgabe, 0, 800));
                // Ohne das Recht am Typ öffnet sich schon die Seite nicht; die Module verlassen sich darauf.
                $offen = $r->holen($konto, '/admin/' . $art . 's')['status'] === 200;
                foreach ($echt ?? [] as $frage => $ja) {
                    $antwort = $seite[$frage] ?? ['fehlt', ''];
                    T::check(($ja && $offen) === ($antwort[0] === 'yes'), $name . ': ' . $frage, 'Seite: ' . implode(', ', $antwort) . ' | wirklich: ' . ($ja ? 'ja' : 'nein') . ' | ' . implode(' | ', $meldungen));
                    ++$verglichen;
                }
            }
        }
    }
    T::check($verglichen > 200, 'viele Fragen verglichen', (string) $verglichen);
});

T::run('Rolle, Konto, Auswahl und Fehler', static function () use ($r, $p, $prüflinge, $kategorie): void {
    [$art, $id] = $prüflinge[0];
    $rolle = $p->pruefen(['role' => 'pruef_ressort', 'type' => $art, 'content' => $id]);
    T::same($p->pruefen(['account' => 'petra', 'type' => $art, 'content' => $id]), $rolle, 'Rolle wie ein Konto der Rolle');
    T::same(['no', 'yes'], [$p->pruefen(['role' => 'pruef_wenig', 'type' => $art, 'content' => $id])['checkActions:edit'][0], $p->pruefen(['role' => 'pruef_wenig', 'own' => '1', 'type' => $art, 'content' => $id])['checkActions:edit'][0]], 'eigene Inhalte getrennt');
    T::same('editor_closed', $p->pruefen(['role' => 'editor', 'type' => $art, 'content' => $id])['checkActions:edit'][1], 'ohne content.editors geschlossen');
    $text = static fn (array $frage): string => $p::text($r->holen('admin', '/admin/roles?' . http_build_query(['tab' => 'check'] + $frage))['body']);
    $seite = $text(['account' => 'ute', 'type' => 'post', 'content' => $prüflinge[1][1]]);
    $p::enthaelt($seite, 'Technik', 'Grund nennt die fremde Kategorie');
    $p::enthaelt($text(['role' => 'pruef_ressort', 'type' => 'post', 'content' => 'Prüfling post']), 'Prüfling post technik', 'mehrere Treffer zur Wahl');
    T::same(1, count(array_unique(array_column($p->pruefen(['role' => 'admin', 'type' => $art, 'content' => $id]), 0))) <=> 0, 'Administratoren');
    foreach ([['account' => 'gibtesnicht', 'content' => (string) $id], ['content' => ''], ['content' => '999999'], ['content' => 'kein treffer xyz'], ['content' => ['a'], 'account' => ['b']]] as $frage) {
        $antwort = $r->holen('admin', '/admin/roles?' . http_build_query(['tab' => 'check', 'type' => 'post'] + $frage));
        T::same([200, 1], [$antwort['status'], $p::dokument($antwort['body'])->querySelectorAll('.page-body .alert-warning[role="alert"]')->length], 'Meldung für ' . json_encode($frage));
    }
    $r->pdo->exec("INSERT INTO cms_content_edit_locks (content_type, content_id, user_id, locked_at, heartbeat_at) VALUES ('post', {$id}, {$r->id['sven']}, NOW(), NOW()) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), heartbeat_at = NOW()");
    T::same('later', $p->pruefen(['account' => 'petra', 'type' => $art, 'content' => $id])['checkActions:edit'][0], 'fremde Bearbeitungssperre genannt');
    $r->pdo->exec('DELETE FROM cms_content_edit_locks');
    $vorher = $r->wert('SELECT COUNT(*) FROM cms_audit_log');
    $p->pruefen(['account' => 'petra', 'type' => $art, 'content' => $id]);
    T::same($vorher, $r->wert('SELECT COUNT(*) FROM cms_audit_log'), 'die Seite liest nur');
});
