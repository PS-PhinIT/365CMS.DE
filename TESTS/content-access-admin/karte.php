<?php
/** Teil von content-access-admin: Karte „Zugriff“ in den Editoren von Beitrag, Seite und Eintrag mit allen Lagen. */

declare(strict_types=1);

T::run('Lagen der Karte (T461-95)', static function () use ($r, $p, $karte, $paket): void {
    foreach (['post', 'page', 'projekt'] as $art) {
        $p->leeren();
        $id = $p->inhalt($art, 'petra', null, null, ['status' => 'published', 'excerpt' => ''] + ($art === 'page' ? ['excerpt' => null] : []));
        Rollenpflege::enthaelt($text = $karte('admin', $art, $id), 'Zugriff: Öffentlich', "{$art}: ohne Regel öffentlich");
        Rollenpflege::enthaelt($text, 'Regel anlegen', "{$art}: Verweis zum Anlegen");
        T::check(!str_contains($karte('petra', $art, $id), 'Regel anlegen'), "{$art}: ohne das Recht kein Verweis");
        $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $paket], 'notice_de' => 'Werde Mitglied.']);
        $r->pdo->exec('UPDATE cms_' . (['post' => 'posts', 'page' => 'pages'][$art] ?? 'content_entries') . " SET access_rule_id = {$regel} WHERE id = {$id}");
        $text = $karte('admin', $art, $id);
        foreach (['Zugriff: Nur Premium', 'Lesen dürfen: Paket Premium.', 'Gäste sehen Titel, Auszug und Bild.', 'Ohne Auszug zeigt der Teaser nur Titel und Bild.', 'Teaser ansehen', 'Werde Mitglied.'] as $teil) {
            Rollenpflege::enthaelt($text, $teil, "{$art}: {$teil}");
        }
        T::check(!str_contains($text, 'Geheimwort'), "{$art}: Teaser ohne geschützten Text");
        $r->pdo->exec('UPDATE cms_' . (['post' => 'posts', 'page' => 'pages'][$art] ?? 'content_entries') . " SET status = 'private' WHERE id = {$id}");
        Rollenpflege::enthaelt($text = $karte('admin', $art, $id), 'Ohne Zugang ist der Inhalt nicht auffindbar.', "{$art}: privat");
        T::check(!str_contains($text, 'Teaser ansehen'), "{$art}: privat ohne Teaser");
        $r->php("CMS\\Services\\Access\\AccessRuleRepository::getInstance()->setTypeDefault('{$art}', {$regel}, 1);");
        $r->pdo->exec('UPDATE cms_' . (['post' => 'posts', 'page' => 'pages'][$art] ?? 'content_entries') . " SET access_rule_id = NULL, status = 'published' WHERE id = {$id}");
        Rollenpflege::enthaelt($karte('admin', $art, $id), 'Zugriff: Vom Inhaltstyp: Nur Premium', "{$art}: geerbt vom Typ");
        Rollenpflege::enthaelt($karte('admin', $art, 0), 'Nur Premium', "{$art}: neuer Inhalt zeigt die Vorgabe");
        $r->pdo->exec('UPDATE cms_' . (['post' => 'posts', 'page' => 'pages'][$art] ?? 'content_entries') . " SET access_rule_id = 99999 WHERE id = {$id}");
        Rollenpflege::enthaelt($karte('admin', $art, $id), 'Die Regel gibt es nicht mehr.', "{$art}: fehlende Regel");
        if ($art !== 'projekt') {
            $kategorie = $r->einfuegen('post_categories', ['name' => 'Intern', 'slug' => 'intern', 'access_rule_id' => $regel]);
            $r->pdo->exec("UPDATE cms_{$art}s SET access_rule_id = NULL, category_id = {$kategorie} WHERE id = {$id}");
            Rollenpflege::enthaelt($karte('admin', $art, $id), 'Zugriff: Von Kategorie Intern: Nur Premium', "{$art}: geerbt von der Kategorie");
            if ($art === 'post') {
                $r->php("CMS\\Services\\Access\\AccessRuleRepository::getInstance()->setTypeDefault('post', null, 1);");
                $r->pdo->exec("UPDATE cms_posts SET category_id = NULL WHERE id = {$id}");
                $r->einfuegen('post_category_rel', ['post_id' => $id, 'category_id' => $kategorie]);
                $text = $karte('admin', $art, $id);
                Rollenpflege::enthaelt($text, 'Zugriff: Öffentlich', 'T461-66 eine Regel nur an der Zusatzkategorie sperrt nicht');
                Rollenpflege::enthaelt($text, 'Es zählt nur die Hauptkategorie, nicht die weiteren Kategorien.', 'T461-66 und die Karte sagt es');
            }
        }
    }
    $p->leeren();
    $p->anlegen('Nur Premium', ['plans' => [(string) $paket]]);
    $kontakt = $p->inhalt('page', 'petra', null, null, ['slug' => 'kontakt']);
    Rollenpflege::enthaelt($text = $karte('admin', 'page', $kontakt), 'Rechtstexte, Seiten der Anmeldung und die Kontaktseite bleiben öffentlich.', 'Ausnahme erklärt');
    T::check(!str_contains($text, 'Zugriffsregel '), 'Ausnahme ohne Auswahl');
    $r->pdo->exec("DELETE FROM cms_pages WHERE id = {$kontakt}");
});

T::run('Regel im Editor setzen, ohne Skript', static function () use ($r, $p, $speichern, $paket): void {
    foreach (['post', 'page', 'projekt'] as $art) {
        $p->leeren();
        $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $paket]]);
        $id = $p->inhalt($art, 'petra');
        $antwort = $speichern('petra', $art, $id, ['access_rule' => (string) $regel]);
        Rollenpflege::enthaelt($p->folge('petra', $antwort), 'Zugriff: Nur Premium.', "{$art}: Meldung nennt die Regel");
        T::same($regel, $p->regelVon($art, $id), "{$art}: gesetzt");
        T::same($r->id['petra'], $p->audit('assigned')['user_id'], "{$art}: im Protokoll");

        $speichern('petra', $art, $id, ['title' => 'Anderer Titel']);
        T::same($regel, $p->regelVon($art, $id), "{$art}: Speichern ohne Wahl lässt sie stehen");
        $antwort = $speichern('petra', $art, $id, ['access_rule' => '0', 'access_rule_loaded' => '']);
        Rollenpflege::enthaelt($p->folge('petra', $antwort), 'Jemand hat den Zugriff inzwischen geändert', "{$art}: veralteter Stand");
        T::same($regel, $p->regelVon($art, $id), "{$art}: bleibt");
        $antwort = $speichern('petra', $art, $id, ['access_rule' => '99999']);
        Rollenpflege::enthaelt($p->folge('petra', $antwort), 'Diese Regel gibt es nicht mehr.', "{$art}: unbekannte Regel");

        $neu = $speichern('petra', $art, 0, ['title' => 'Neuer Inhalt ' . $art, 'slug' => 'z-neu-' . $art, 'status' => 'draft', 'access_rule' => (string) $regel]);
        $nummer = (int) $r->wert('SELECT id FROM cms_' . (['post' => 'posts', 'page' => 'pages'][$art] ?? 'content_entries') . " WHERE slug = 'z-neu-{$art}'");
        T::check($nummer > 0, "{$art}: neuer Inhalt angelegt", $p->folge('petra', $neu));
        T::same($regel, $p->regelVon($art, $nummer), "{$art}: gleich mit Regel");
    }
});
