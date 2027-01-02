<?php
/** Teil von content-access-admin: Regeln anlegen, ändern, kopieren, löschen, Vorgaben, Rückfragen, Rechte, Protokoll. */

declare(strict_types=1);

T::run('Seite ohne Regel, Menü und Rechte', static function () use ($r, $p): void {
    $p->leeren();
    $seite = $r->holen('admin', Regelpflege::SEITE);
    T::same(200, $seite['status'], 'Administrator öffnet die Seite');
    Rollenpflege::enthaelt($text = Regelpflege::text($seite), 'Noch keine Regel. Alle veröffentlichten Inhalte sind öffentlich.', 'sagt, dass alles öffentlich ist');
    T::check(!str_contains($text, 'Vorgaben'), 'ohne Regel keine Vorgaben');
    foreach (['logged_in', 'plan', 'group'] as $vorlage) {
        T::check(str_contains($seite['body'], '?new=' . $vorlage), "Vorlage {$vorlage}");
    }
    T::check(str_contains($r->holen('regina', Regelpflege::SEITE)['body'], 'Noch keine Regel'), 'Recht ohne Adminrolle genügt');
    T::check(Rollenpflege::dokument($r->holen('regina', Regelpflege::SEITE)['body'])->querySelector('a[href$="/admin/access-rules"]') !== null, 'und zeigt den Menüpunkt');
    foreach (['petra', ''] as $konto) {
        T::check(in_array($r->holen($konto, Regelpflege::SEITE)['status'], [302, 303, 403, 404], true), 'ohne das Recht geschlossen: ' . ($konto ?: 'Gast'));
    }
    $vorher = $r->wert('SELECT COUNT(*) FROM cms_access_rules');
    $r->holen('petra', Regelpflege::SEITE, ['action' => 'save', 'name' => 'Fremd', 'logged_in' => '1']);
    $r->holen('admin', Regelpflege::SEITE, ['action' => 'save', 'name' => 'Ohne Token', 'logged_in' => '1']);
    T::same($vorher, $r->wert('SELECT COUNT(*) FROM cms_access_rules'), 'weder ohne Recht noch ohne Token gespeichert');
    $palette = $r->holen('regina', '/admin/admin-ui?action=commands')['body'];
    T::check(str_contains(stripslashes($palette), '/admin/access-rules'), 'steht in der Befehlspalette', substr($palette, 0, 400));
});

T::run('Vorlage, Anlegen, Wirkung in einem Satz, Fehler im Formular', static function () use ($r, $p, $gruppe, $paket): void {
    $p->leeren();
    $form = Rollenpflege::eingaben($r->holen('admin', Regelpflege::SEITE . '?new=plan')['body'], 'accessRuleForm');
    T::same(['Premium', [(string) $paket]], [$form['name'], $form['plans']], 'Vorlage „Ein Paket“ füllt das Formular');
    T::same([(string) $gruppe], Rollenpflege::eingaben($r->holen('admin', Regelpflege::SEITE . '?new=group')['body'], 'accessRuleForm')['groups'], 'Vorlage „Eine Gruppe“');
    T::same('1', Rollenpflege::eingaben($r->holen('admin', Regelpflege::SEITE . '?new=logged_in')['body'], 'accessRuleForm')['logged_in'], 'Vorlage „Angemeldete“');
    $id = $p->anlegen('Nur Premium', ['roles' => ['editor'], 'plans' => [(string) $paket], 'notice_de' => 'Bitte <b>Premium</b> wählen', 'button_url' => '/mitgliedschaft', 'index_teaser' => null]);
    $text = Regelpflege::text($r->holen('admin', Regelpflege::SEITE));
    T::check(preg_match('/Lesen dürfen: Rolle [^.]+ oder Paket Premium\./', $text) === 1, 'Wirkung in einem Satz', substr($text, 0, 900));
    Rollenpflege::enthaelt($text, 'Nicht in Gebrauch.', 'ohne Verwendung');
    T::same(['{"index_teaser":false}', '/mitgliedschaft'], $r->pdo->query("SELECT settings_json, button_url FROM cms_access_rules WHERE id = {$id}")->fetch(PDO::FETCH_NUM), 'übrige Angaben gespeichert');
    T::same($r->id['admin'], $p->audit('created')['user_id'], 'im Protokoll');

    foreach ([['name' => '', 'logged_in' => '1', 'Gib der Regel einen Namen'], ['name' => 'Leer', 'Wähle mindestens eine Bedingung'], ['name' => 'Nur Premium', 'logged_in' => '1', 'gibt es schon'], ['name' => 'Ziel', 'logged_in' => '1', 'button_url' => 'javascript:alert(1)', 'Das Ziel des Knopfs']] as $fall) {
        $meldung = array_pop($fall);
        $antwort = $p->senden('admin', Regelpflege::SEITE . '?new=empty', 'accessRuleForm', $fall + ['notice_en' => 'bleibt']);
        T::same(200, $antwort['status'], 'kein Speichern: ' . $meldung);
        Rollenpflege::enthaelt(Regelpflege::text($antwort), $meldung, 'Meldung');
        T::same('bleibt', Rollenpflege::eingaben($antwort['body'], 'accessRuleForm')['notice_en'] ?? null, 'Eingaben bleiben stehen');
    }
    $seite = Regelpflege::SEITE . '?rule=' . $id;
    $alt = $r->holen('admin', $seite)['body'];
    T::same(303, $p->senden('admin', $seite, 'accessRuleForm', ['name' => 'Premium neu'])['status'], 'geändert');
    $antwort = $r->holen('admin', Regelpflege::SEITE, Rollenpflege::eingaben($alt, 'accessRuleForm', ['name' => 'Überschrieben']));
    Rollenpflege::enthaelt(Regelpflege::text($antwort), 'Jemand hat die Regel inzwischen geändert', 'alter Stand überschreibt nichts');
    T::same('Premium neu', $r->wert('SELECT name FROM cms_access_rules WHERE id = ?', [$id]), 'Name bleibt');

    $antwort = $r->holen('admin', Regelpflege::SEITE, ['action' => 'copy', 'rule' => (string) $id, 'csrf_token' => Rollenpflege::eingaben($r->holen('admin', $seite)['body'], 'accessRuleForm')['csrf_token']]);
    Rollenpflege::enthaelt($p->folge('admin', $antwort), 'Regel kopiert', 'Kopie öffnet sich zum Anpassen');
    T::same(1, (int) $r->wert("SELECT COUNT(*) FROM cms_access_rules WHERE name = 'Premium neu (Kopie)'"), 'mit eigenem Namen');

    $r->pdo->exec("UPDATE cms_access_rule_conditions SET value = '99999' WHERE rule_id = {$id} AND kind = 'plan'");
    Rollenpflege::enthaelt(Regelpflege::text($r->holen('admin', $seite)), 'Die Regel nennt etwas, das es nicht mehr gibt: gelöschtes Paket 99999', 'verwaiste Bedingung genannt');
});

T::run('Rückfrage: Zahl der Inhalte, die für mehr Personen lesbar werden (K461-22)', static function () use ($r, $p, $paket): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $paket]]);
    $andere = $p->anlegen('Angemeldete');
    $p->inhalt('post', 'petra', null, $regel);
    $p->inhalt('page', 'petra', null, $regel, ['status' => 'private']);
    $p->inhalt('projekt', 'petra', null, $regel);
    $p->inhalt('post', 'petra', null, $regel, ['status' => 'draft']);
    $p->inhalt('post', 'petra', null, $regel, ['status' => 'trash']);
    Rollenpflege::enthaelt(Regelpflege::text($r->holen('admin', Regelpflege::SEITE)), 'In Gebrauch: 2 Beiträge, 1 Seite, 1 Eintrag.', 'Liste nennt die Verwendung');
    $seite = Regelpflege::SEITE . '?rule=' . $regel;
    $frage = $p->senden('admin', $seite, 'accessRuleForm', ['logged_in' => '1', 'notice_de' => "Zeile \"eins\"\nZeile zwei"]);
    Rollenpflege::enthaelt(Regelpflege::text($frage), '3 Inhalte werden für mehr Personen lesbar.', 'Zahl ohne Entwurf und Papierkorb');
    T::same(1, (int) $r->wert('SELECT COUNT(*) FROM cms_access_rule_conditions WHERE rule_id = ?', [$regel]), 'noch nichts gespeichert');
    $p->inhalt('post', 'petra', null, $regel);
    $zweite = $p->bestaetigen($frage);
    Rollenpflege::enthaelt(Regelpflege::text($zweite), '4 Inhalte werden', 'andere Zahl: noch einmal fragen');
    T::same(303, $p->bestaetigen($zweite)['status'], 'bestätigt');
    T::same([2, "Zeile \"eins\"\nZeile zwei"], [(int) $r->wert('SELECT COUNT(*) FROM cms_access_rule_conditions WHERE rule_id = ?', [$regel]), str_replace("\r", '', (string) $r->wert('SELECT notice_de FROM cms_access_rules WHERE id = ?', [$regel]))], 'mit allen Eingaben gespeichert');
    T::same(303, $p->senden('admin', $seite, 'accessRuleForm', ['logged_in' => null])['status'], 'strenger: ohne Rückfrage');
    T::same(303, $p->senden('admin', $seite, 'accessRuleForm', ['name' => 'Neuer Name'])['status'], 'nur der Name: ohne Rückfrage');

    // Löschen mit Ersatzregel.
    $loeschen = Regelpflege::SEITE . '?delete=' . $regel;
    Rollenpflege::enthaelt($text = Regelpflege::text($r->holen('admin', $loeschen)), 'In Gebrauch:', 'nennt die Stellen');
    Rollenpflege::enthaelt($text, 'Angemeldete: Lesen dürfen: alle Angemeldeten.', 'Ersatzregel mit Wirkung');
    Rollenpflege::enthaelt(Regelpflege::text($p->senden('admin', $loeschen, 'accessRuleDelete')), 'Wähle eine Ersatzregel', 'ohne Ersatz abgelehnt');
    $frage = $p->senden('admin', $loeschen, 'accessRuleDelete', ['replacement' => (string) $andere]);
    Rollenpflege::enthaelt(Regelpflege::text($frage), '4 Inhalte werden für mehr Personen lesbar.', 'Ersatz öffnet: Rückfrage');
    $antwort = $p->bestaetigen($frage);
    Rollenpflege::enthaelt($p->folge('admin', $antwort), 'gelöscht und ersetzt', 'gelöscht');
    T::same([0, 6], [(int) $r->wert('SELECT COUNT(*) FROM cms_access_rules WHERE id = ?', [$regel]), (int) $r->wert("SELECT (SELECT COUNT(*) FROM cms_posts WHERE access_rule_id = {$andere}) + (SELECT COUNT(*) FROM cms_pages WHERE access_rule_id = {$andere}) + (SELECT COUNT(*) FROM cms_content_entries WHERE access_rule_id = {$andere})")], 'überall ersetzt, auch im Papierkorb');

    // Ein Block nennt die Regel.
    $regel = $p->anlegen('Blockregel', ['plans' => [(string) $paket]]);
    $block = json_encode(['blocks' => [['id' => 'a', 'type' => 'paragraph', 'data' => ['text' => 'x'], 'tunes' => ['cmsAccess' => ['rule' => $regel, 'mode' => 'only']]]]]);
    $p->inhalt('post', 'petra', null, null, ['content' => $block]);
    $nutzung = (int) json_decode($r->php("echo json_encode(CMS\\Services\\Access\\AccessRuleRepository::getInstance()->usage({$regel})['blocks']);"), true);
    if ($nutzung > 0) {
        Rollenpflege::enthaelt(Regelpflege::text($p->senden('admin', Regelpflege::SEITE . '?rule=' . $regel, 'accessRuleForm', ['logged_in' => '1'])), 'Außerdem nennen Blöcke in 1 Text diese Regel', 'Blöcke genannt');
        T::check(!str_contains($r->holen('admin', Regelpflege::SEITE . '?delete=' . $regel)['body'], 'btn btn-danger'), 'Löschen nicht angeboten');
    }
    T::same(1, $nutzung, 'Block zählt als Verwendung');
});

T::run('Vorgaben an Kategorie und Inhaltstyp (K461-21)', static function () use ($r, $p, $paket): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $paket]]);
    $offen = $p->anlegen('Angemeldete');
    $eltern = $r->einfuegen('post_categories', ['name' => 'Intern', 'slug' => 'intern']);
    $kind = $r->einfuegen('post_categories', ['name' => 'Technik', 'slug' => 'technik', 'parent_id' => $eltern]);
    $p->inhalt('post', 'petra', $eltern);
    $p->inhalt('post', 'petra', $kind);
    $p->inhalt('page', 'petra', $kind);
    $p->inhalt('post', 'petra', $kind, $offen);
    $p->inhalt('post', 'petra');
    $seite = Regelpflege::SEITE . '?category=' . $eltern;
    Rollenpflege::enthaelt(Regelpflege::text($r->holen('admin', $seite)), '3 Inhalte ohne eigene Angabe sind betroffen.', 'Zahl mit Unterkategorien, ohne eigene Angaben');
    $antwort = $p->senden('admin', $seite, 'accessDefault', ['access_rule' => (string) $regel]);
    Rollenpflege::enthaelt($p->folge('admin', $antwort), 'Für 3 Inhalte gilt jetzt ein anderer Zugriff.', 'verschärft ohne Rückfrage');
    T::same($regel, $p->regelVon('category', $eltern), 'gespeichert');
    T::same(1, (int) $r->wert("SELECT COUNT(*) FROM cms_post_categories WHERE slug = 'intern' AND access_rule_id = {$regel}"), 'an der Kategorie');
    Rollenpflege::enthaelt(Regelpflege::text($r->holen('admin', Regelpflege::SEITE)), 'Intern: Nur Premium', 'Liste der Vorgaben');
    Rollenpflege::enthaelt(Regelpflege::text($r->holen('admin', '/admin/post-categories')), 'Zugriff: Nur Premium', 'Kategorienliste zeigt sie');
    $frage = $p->senden('admin', $seite, 'accessDefault', ['access_rule' => '']);
    Rollenpflege::enthaelt(Regelpflege::text($frage), '3 Inhalte werden für mehr Personen lesbar.', 'lockern fragt nach');
    T::same($regel, $p->regelVon('category', $eltern), 'noch unverändert');
    T::same(303, $p->bestaetigen($frage)['status'], 'bestätigt');
    T::same(null, $p->regelVon('category', $eltern), 'erbt wieder');

    foreach (['post' => 3, 'page' => 1, 'projekt' => 0] as $typ => $zahl) {
        $seite = Regelpflege::SEITE . '?type=' . $typ;
        $nummer = (int) $r->php("echo CMS\\Services\\Access\\AccessImpact::inheritingType('{$typ}');");
        T::check($nummer >= $zahl, "{$typ}: Zahl der erbenden Inhalte", (string) $nummer);
        T::same(303, $p->senden('admin', $seite, 'accessDefault', ['access_rule' => (string) $regel])['status'], "{$typ}: Vorgabe gesetzt");
        T::same((string) $regel, $r->php("echo CMS\\Services\\Access\\AccessRuleRepository::getInstance()->typeDefault('{$typ}');"), "{$typ}: gespeichert");
    }
    T::same($r->id['admin'], $p->audit('default')['user_id'], 'im Protokoll');
    $frage = $p->senden('admin', Regelpflege::SEITE . '?type=post', 'accessDefault', ['access_rule' => '']);
    Rollenpflege::enthaelt(Regelpflege::text($frage), '3 Inhalte werden für mehr Personen lesbar.', 'Typ lockern fragt nach');
    Rollenpflege::enthaelt(Regelpflege::text($r->holen('admin', '/admin/content-types?action=type&id=' . (int) $r->wert("SELECT id FROM cms_content_types WHERE slug = 'projekt'"))), 'Vorgabe für „Projekte“: Nur Premium', 'Inhaltstyp verweist auf die Vorgabe');
    foreach (['?rule=99999', '?delete=99999', '?category=99999', '?type=gibtesnicht'] as $weg) {
        T::same(303, $r->holen('admin', Regelpflege::SEITE . $weg)['status'], 'unbekannt: zurück zur Liste ' . $weg);
    }
    $p->leeren();
});

T::run('Audit-Protokoll zeigt vorher und nachher', static function () use ($r): void {
    $id = $r->einfuegen('audit_log', ['user_id' => $r->id['admin'], 'category' => 'security', 'action' => 'content.access_rule.changed', 'entity_type' => 'access_rule', 'description' => 'Zugriffsregel geändert: Probe', 'severity' => 'warning', 'created_at' => '2030-01-01 00:00:00',
        'metadata' => json_encode(['before' => ['name' => 'Alt <b>', 'index_teaser' => true, 'notice_de' => 'gleich'], 'after' => ['name' => 'Neu', 'index_teaser' => false, 'notice_de' => 'gleich']])]);
    $r->einfuegen('audit_log', ['user_id' => $r->id['admin'], 'category' => 'security', 'action' => 'content.access_rule.assigned', 'entity_type' => 'post', 'description' => 'Zugeordnet', 'severity' => 'warning', 'created_at' => '2030-01-01 00:00:01', 'metadata' => '{"before":null,"after":7}']);
    $zeile = static function (string $aktion) use ($r): array {
        foreach (Rollenpflege::dokument($r->holen('admin', '/admin/security-audit')['body'])->querySelectorAll('tr') as $tr) {
            if (str_contains((string) $tr->textContent, $aktion) && str_contains((string) $tr->textContent, '2030-')) {
                return array_map(static fn ($dl): string => trim((string) preg_replace('/\s+/u', ' ', $dl->textContent)), iterator_to_array($tr->querySelectorAll('details dl')));
            }
        }

        return [];
    };
    T::same(['name Vorher: Alt <b> Nachher: Neu', 'index_teaser Vorher: ja Nachher: nein'], $zeile('access_rule.changed'), 'je geänderter Angabe eine Zeile, Gleiches fehlt');
    T::same(['Vorher: – Nachher: 7'], $zeile('access_rule.assigned'), 'einfacher Wert ohne Namen');
    T::check($id > 0, 'Eintrag angelegt');
});
