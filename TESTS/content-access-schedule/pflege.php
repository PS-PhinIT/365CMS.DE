<?php
/** Karte, Sammelaktion, Rechte, Listen, Arbeitsfassung, Revision, Export und Import der Zeitangabe über die Formulare der Verwaltung (D46-50, K462-21). */

declare(strict_types=1);

$r->pdo->exec('DELETE FROM cms_pages WHERE access_rule_id IS NOT NULL');
$schreiben = ['content.editors', 'edit_all_posts', 'edit_own_posts', 'manage_pages', 'manage_translations', 'manage_content_rezept', 'edit_content_rezept'];
$r->konto('petra', 'redaktion_a', [...$schreiben, 'posts.publish', 'pages.publish']);
$r->konto('simon', 'redaktion_b', $schreiben);
$editoren = ['post' => ['/admin/posts?', 'postForm', 'posts'], 'page' => ['/admin/pages?', 'pageForm', 'pages'], 'rezept' => ['/admin/content-entries?type=rezept&', 'entryForm', 'content_entries']];
$weg = static fn (string $art, int $id): string => $editoren[$art][0] . ($id > 0 ? 'action=edit&id=' . $id : 'action=edit');
$speichern = static fn (string $konto, string $art, int $id, array $werte): array => $p->senden($konto, $weg($art, $id), $editoren[$art][1], $werte);
$angabe = static fn (string $art, int $id): array => array_map(static fn (mixed $wert): ?int => $wert === null ? null : (int) $wert, $r->pdo->query('SELECT access_rule_id, access_after_days, access_for_days FROM cms_' . $editoren[$art][2] . ' WHERE id = ' . $id)->fetch(PDO::FETCH_NUM) ?: []);
$setzen = static function (string $art, int $id, ?int $ab, ?int $fuer) use ($r, $p, $editoren): void {
    $r->pdo->prepare("UPDATE cms_{$editoren[$art][2]} SET access_after_days = ?, access_for_days = ? WHERE id = ?")->execute([$ab, $fuer, $id]);
    $p->merker();
};
$inhalt = static function (string $art, ?int $regel, array $werte = []) use ($r, $p, $editoren): int {
    $id = $art === 'rezept'
        ? $r->einfuegen('content_entries', $werte + ['content_type_id' => (int) $r->wert("SELECT id FROM cms_content_types WHERE slug = 'rezept'"), 'title' => 'Inhalt rezept', 'slug' => 'z-' . bin2hex(random_bytes(5)), 'content' => $r->dokument('Geheimwort'), 'status' => 'published', 'author_id' => $r->id['admin'], 'access_rule_id' => $regel, 'published_at' => '2026-01-01 10:00:00'])
        : $p->inhalt($art, 'admin', null, $regel, $werte);
    $p->merker();

    return $id;
};
$datum = static fn (int $in): string => date('d.m.Y', strtotime(date('Y-m-d') . ' 12:00:00 +' . $in . ' days'));

T::run('K462-21 Karte: Felder, Beispiel, speichern, entfernen', static function () use ($r, $p, $speichern, $angabe, $inhalt, $weg, $datum, $pakete): void {
    foreach (['post', 'page', 'rezept'] as $art) {
        $p->leeren();
        T::check(!str_contains($r->holen('admin', $weg($art, $inhalt($art, null)))['body'], 'contentAccessSchedule'), "{$art}: ohne Zugriffsregel auf der Website keine Zeitangabe");
        $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $pakete[1]]]);
        $id = $inhalt($art, $regel);
        $antwort = $speichern('petra', $art, $id, ['access_after' => '7', 'access_for' => '30']);
        Rollenpflege::enthaelt($p->folge('petra', $antwort), 'ab Tag 7, für 30 Tage', "{$art}: Meldung nennt die Angabe");
        T::same([$regel, 7, 30], $angabe($art, $id), "{$art}: gespeichert, Regel bleibt");
        $karte = Rollenpflege::dokument($r->holen('petra', $weg($art, $id))['body'])->querySelector('#contentAccessCard');
        $text = trim((string) preg_replace('/\s+/u', ' ', $karte->textContent));
        Rollenpflege::enthaelt($text, "Mitglied seit {$datum(0)}: frei ab {$datum(7)}, frei bis {$datum(36)}.", "{$art}: Beispiel ohne Skript");
        T::same(['7', '30'], [$karte->querySelector('#contentAccessAfter')->getAttribute('value'), $karte->querySelector('#contentAccessFor')->getAttribute('value')], "{$art}: Felder gefüllt");
        $eintrag = $p->audit('scheduled');
        T::same([$r->id['petra'], ''], [$eintrag['user_id'], implode(',', array_diff(['schedule_before', 'schedule_after'], array_keys($eintrag)))], "{$art}: im Protokoll mit vorher und nachher");
        $speichern('petra', $art, $id, ['title' => 'Anderer Titel']);
        T::same([$regel, 7, 30], $angabe($art, $id), "{$art}: Speichern ohne Wahl lässt sie stehen");
        foreach ([['-1', ''], ['7', '0'], ['4000', ''], ['x', ''], ['1.5', '3']] as [$ab, $fuer]) {
            $antwort = $speichern('petra', $art, $id, ['access_after' => $ab, 'access_for' => $fuer]);
            Rollenpflege::enthaelt($p->folge('petra', $antwort), 'Die Zeitangabe braucht ganze Zahlen', "{$art}: „{$ab}“ und „{$fuer}“ abgelehnt");
        }
        $antwort = $speichern('petra', $art, $id, ['access_after' => '9', 'access_after_loaded' => '1']);
        Rollenpflege::enthaelt($p->folge('petra', $antwort), 'Jemand hat den Zugriff inzwischen geändert', "{$art}: veralteter Stand");
        T::same([$regel, 7, 30], $angabe($art, $id), "{$art}: bleibt in allen Fällen");
        $speichern('petra', $art, $id, ['access_after' => '', 'access_for' => '']);
        T::same([$regel, null, null], $angabe($art, $id), "{$art}: leer entfernt sie");
        $speichern('petra', $art, 0, ['title' => 'Neuer Inhalt ' . $art, 'slug' => 'z-neu-' . $art, 'status' => 'draft', 'access_rule' => (string) $regel, 'access_after' => '14']);
        T::same([$regel, 14, null], $angabe($art, (int) $r->wert('SELECT id FROM cms_' . (['post' => 'posts', 'page' => 'pages'][$art] ?? 'content_entries') . " WHERE slug = 'z-neu-{$art}'")), "{$art}: neuer Inhalt gleich mit Regel und Angabe");
    }
});

T::run('S462-22 Hinweise der Karte', static function () use ($r, $p, $inhalt, $weg, $setzen): void {
    $p->leeren();
    $rollen = $p->anlegen('Nur Redaktion', ['roles' => ['editor']]);
    $text = static fn (int $id): string => trim((string) preg_replace('/\s+/u', ' ', Rollenpflege::dokument($r->holen('admin', $weg('post', $id))['body'])->querySelector('#contentAccessSchedule')->textContent));
    $id = $inhalt('post', $rollen);
    Rollenpflege::enthaelt($text($id), 'Rollen haben keinen Beginn, die Zeitangabe wirkt hier nicht.', 'Regel nur mit Rollen');
    $offen = $inhalt('post', null);
    $setzen('post', $offen, 5, null);
    Rollenpflege::enthaelt($text($offen), 'Ohne gültige Zugriffsregel wirkt die Zeitangabe nicht.', 'ohne Regel');
    Rollenpflege::enthaelt($text($id), 'Die Zeitangabe gilt ab dem Speichern für alle Mitglieder, auch für bestehende.', 'gilt sofort');
});

T::run('D46-50 Lockern über die Zeitangabe braucht das Recht', static function () use ($r, $p, $speichern, $angabe, $inhalt, $setzen, $pakete): void {
    foreach (['', 'stufen'] as $freigabe) {
        $p->leeren();
        $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $pakete[1]]]);
        if ($freigabe !== '') {
            $r->php("CMS\\Services\\FeatureHooks\\Registry::register(); CMS\\Services\\Content\\Approval\\ApprovalStages::save('post', [['name' => 'Prüfung', 'roles' => ['admin'], 'min_approvals' => 1]], 1);");
        }
        // Von „ab 10, für 30“ aus: [ab, für, lockert]
        foreach ([['12', '28', false], ['10', '20', false], ['5', '30', true], ['10', '31', true], ['10', '', true], ['', '', true], ['20', '30', true], ['0', '5', true]] as [$ab, $fuer, $lockert]) {
            foreach (['simon' => false, 'petra' => $freigabe === '', 'admin' => true] as $konto => $darf) {
                $id = $inhalt('post', $regel);
                $setzen('post', $id, 10, 30);
                $antwort = $speichern($konto, 'post', $id, ['access_after' => $ab, 'access_for' => $fuer]);
                $soll = !$lockert || $darf ? [$regel, $ab === '' || $ab === '0' ? null : (int) $ab, $fuer === '' ? null : (int) $fuer] : [$regel, 10, 30];
                T::same($soll, $angabe('post', $id), ($freigabe ?: 'ohne Pflicht') . ", {$konto}: ab „{$ab}“, für „{$fuer}“", mb_substr($p->folge($konto, $antwort), 0, 300));
            }
        }
        // Strengere Regel, aber lockerere Zeit: Beides zusammen wird geprüft.
        $alle = $p->anlegen('Angemeldete' . $freigabe);
        $id = $inhalt('post', $alle);
        $setzen('post', $id, 10, null);
        $speichern('simon', 'post', $id, ['access_rule' => (string) $regel, 'access_after' => '']);
        T::same([$alle, 10, null], $angabe('post', $id), ($freigabe ?: 'ohne Pflicht') . ': engere Regel mit früherer Freigabe zählt als Lockern');
    }
    $r->php("CMS\\Services\\FeatureHooks\\Registry::register(); CMS\\Services\\Content\\Approval\\ApprovalStages::save('post', [], 1);");
});

T::run('Sammelaktion', static function () use ($r, $p, $angabe, $inhalt, $setzen, $pakete): void {
    foreach (['post' => '/admin/posts', 'page' => '/admin/pages', 'rezept' => '/admin/content-entries?type=rezept'] as $art => $liste) {
        $p->leeren();
        $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $pakete[1]]]);
        $ids = [$inhalt($art, $regel), $inhalt($art, null), $inhalt($art, $regel)];
        $setzen($art, $ids[2], 90, 5);
        $ziel = (string) strtok($liste, '?');
        $wahl = static function (string $konto, array $werte) use ($r, $p, $ziel, $liste, $ids): string {
            $seite = Rollenpflege::dokument($r->holen($konto, $liste)['body']);
            $token = (string) $seite->querySelector('[name="bulk_action"]')->closest('form')->querySelector('input[name="csrf_token"]')?->getAttribute('value') ?: (string) $seite->querySelector('#bulkFormPosts input[name="csrf_token"], #bulkFormPages input[name="csrf_token"]')->getAttribute('value');
            $seite = $r->holen($konto, $ziel, ['action' => 'bulk', 'type' => 'rezept', 'bulk_action' => 'set_access', 'ids[0]' => (string) $ids[0], 'ids[1]' => (string) $ids[1], 'ids[2]' => (string) $ids[2], 'csrf_token' => $token]);

            return $p->folge($konto, $r->holen($konto, $ziel, Rollenpflege::eingaben($seite['body'], 'accessAssign', $werte)));
        };
        $stand = static fn (): array => array_map(static fn (int $id): array => $angabe($art, $id), $ids);
        Rollenpflege::enthaelt($wahl('admin', ['access_rule' => 'keep', 'access_schedule_set' => '1', 'access_after' => '7']), 'Zugriff geändert an 3 Inhalten', "{$art}: nur die Zeitangabe");
        T::same([[$regel, 7, null], [null, 7, null], [$regel, 7, null]], $stand(), "{$art}: Regeln bleiben");
        $wahl('admin', ['access_rule' => (string) $regel]);
        T::same([[$regel, 7, null], [$regel, 7, null], [$regel, 7, null]], $stand(), "{$art}: nur die Regel, die Zeitangabe bleibt");
        Rollenpflege::enthaelt($wahl('admin', ['access_rule' => 'keep']), 'Wähle eine Regel oder gib eine Zeitangabe an.', "{$art}: nichts gewählt");
        Rollenpflege::enthaelt($wahl('admin', ['access_rule' => 'keep', 'access_schedule_set' => '1', 'access_for' => '0']), 'Die Zeitangabe braucht ganze Zahlen', "{$art}: ungültig");
        $wahl('admin', ['access_rule' => 'keep', 'access_after' => '8']);
        T::same([$regel, 8, null], $angabe($art, $ids[0]), "{$art}: ein ausgefülltes Feld zählt auch ohne Häkchen");
        if ($art !== 'rezept') {
            $text = $wahl('simon', ['access_rule' => 'keep', 'access_schedule_set' => '1']);
            T::same([[$regel, 8, null], [$regel, 8, null], [$regel, 8, null]], $stand(), "{$art}: ohne das Recht bleibt die Sperrzeit");
            Rollenpflege::enthaelt($text, 'Mehr Personen hätten', "{$art}: mit Grund");
        }
        $wahl('admin', ['access_rule' => 'keep', 'access_schedule_set' => '1']);
        T::same([[$regel, null, null], [$regel, null, null], [$regel, null, null]], $stand(), "{$art}: Häkchen mit leeren Feldern entfernt sie");
    }
});

T::run('Liste nennt die Zeitangabe', static function () use ($r, $p, $inhalt, $setzen, $pakete): void {
    foreach (['post' => '/admin/posts', 'page' => '/admin/pages', 'rezept' => '/admin/content-entries?type=rezept'] as $art => $liste) {
        $p->leeren();
        $setzen($art, $inhalt($art, $p->anlegen('Nur Premium', ['plans' => [(string) $pakete[1]]])), 7, 30);
        Rollenpflege::enthaelt(Regelpflege::text($r->holen('admin', $liste)), 'Zugriff: Nur Premium, ab Tag 7, für 30 Tage', $art);
    }
});

T::run('Arbeitsfassung und Revision lassen die Zeitangabe stehen', static function () use ($r, $p, $inhalt, $setzen, $angabe, $pakete, $speichern, $weg): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $pakete[1]]]);
    foreach (['post', 'page'] as $art) {
        $id = $inhalt($art, $regel);
        $setzen($art, $id, 7, 30);
        $aus = $r->php("\$d = CMS\\Services\\Content\\Drafts\\ContentDraftService::getInstance(); \$k = new CMS\\Services\\Content\\Drafts\\DraftKey('{$art}', {$id}); (new ReflectionProperty(CMS\\Auth::class, 'currentUser'))->setValue(CMS\\Auth::instance(), CMS\\Database::instance()->get_row('SELECT * FROM cms_users WHERE id = 1'));
            \$s = \$d->save(\$k, ['title' => 'Aus der Arbeitsfassung'], 1); \$v = \$d->publish(\$k, 1, (string) \$s['version']); echo json_encode([\$s['success'], \$v['success']]);");
        T::same(['[true,true]', [$regel, 7, 30], 'Aus der Arbeitsfassung'], [trim($aus), $angabe($art, $id), $r->wert("SELECT title FROM cms_{$art}s WHERE id = {$id}")], "{$art}: Arbeitsfassung veröffentlicht");
    }
    $id = $inhalt('rezept', $regel);
    $setzen('rezept', $id, 7, null);
    $speichern('admin', 'rezept', $id, ['title' => 'Zweite Fassung']);
    $speichern('admin', 'rezept', $id, ['access_after' => '9']);
    $fassung = (int) $r->wert("SELECT MIN(id) FROM cms_content_entry_revisions WHERE entry_id = {$id}");
    $aus = $r->php("(new ReflectionProperty(CMS\\Auth::class, 'currentUser'))->setValue(CMS\\Auth::instance(), CMS\\Database::instance()->get_row('SELECT * FROM cms_users WHERE id = 1')); echo json_encode(CMS\\Services\\Content\\Types\\ContentEntryService::getInstance()->restoreRevision(CMS\\Services\\Content\\Types\\ContentTypeRepository::getInstance()->byKey('rezept'), {$id}, {$fassung}, 1)['success']);");
    T::same(['true', [$regel, 9, null]], [trim($aus), $angabe('rezept', $id)], 'Revision eines Eintrags holt keine alte Sperrzeit zurück');
});

T::run('Export und Import', static function () use ($lauf, $pakete, $r): void {
    $daten = $lauf('use CMS\Services\ContentTypes\ImportContext; use CMS\Services\Access\{AccessExchange, AccessRuleRepository}; use CMS\Services\Content\Access\RuleFlags; CMS\Bootstrap::instance(); [$paket, $simon] = $argumente; $db = CMS\Database::instance(); Zugriff::leeren(); Zugriff::als(1);
        $r = Zugriff::regel(["plan" => $paket], "Nur Premium"); $id = Zugriff::inhalt(["slug" => "kurs", "access_rule_id" => $r, "access_after_days" => 7, "access_for_days" => 30]); $ohne = Zugriff::inhalt(["slug" => "ohne", "access_rule_id" => $r]); Zugriff::merker();
        $satz = static fn (int $id): array => AccessExchange::export("post", [["id" => $id] + Zugriff::zeile($id)])[0]; $export = [$satz($id)["access"], $satz($ohne)["access"]]; $paketsatz = $satz($id); $antwort = ["export" => array_map(static fn (array $a): array => [$a["after"], $a["for"]], $export)];
        $stand = static fn (string $slug): array => array_map(static fn ($w): mixed => $w, (array) $db->get_row("SELECT status, access_after_days AS a, access_for_days AS f FROM cms_posts WHERE slug = ?", [$slug])); $anbieter = new CMS\Services\Exchange\ContentRowExchangeProvider("post");
        $hole = static function (array $satz, int $konto, string $art = "overwrite") use ($anbieter, $r): CMS\Services\ContentTypes\ImportResult { Zugriff::als($konto); $k = new ImportContext($art, $konto, authorMap: [1 => 1]); $k->map("access_rule", $r, $r); $e = $anbieter->import($satz, $k); Zugriff::frisch(); return $e; };
        $db->execute("UPDATE cms_settings SET option_value = ? WHERE option_name = ?", ["0", RuleFlags::SCHEDULES]); $neu = $paketsatz; $neu["slug"] = "kurs-neu"; $neu["id"] = 9001; $hole($neu, 1, "skip"); $antwort["neu"] = $stand("kurs-neu"); $antwort["merker"] = RuleFlags::hasSchedules();
        $alt = $neu; unset($alt["access"]["after"], $alt["access"]["for"]); $hole($alt, 1); $antwort["altes Paket"] = $stand("kurs-neu"); $db->execute("UPDATE cms_posts SET status = ? WHERE slug = ?", ["published", "kurs-neu"]);
        $falsch = $neu; $falsch["slug"] = "falsch"; $falsch["id"] = 9002; $falsch["access"]["after"] = "bald"; $e = $hole($falsch, 1, "skip"); $antwort["ungültig"] = $stand("falsch"); $antwort["Hinweis"] = json_encode(get_object_vars($e), JSON_UNESCAPED_UNICODE);
        $frueher = $neu; $frueher["access"]["after"] = 1; $e = $hole($frueher, $simon); $antwort["ohne Recht"] = [$stand("kurs-neu")["a"], $e->status]; $hole($frueher, 1); $antwort["mit Recht"] = $stand("kurs-neu")["a"]; Zugriff::antworte($antwort);', [$pakete[0], $r->id['simon']]);
    T::same([[7, 30], [null, null]], $daten['export'] ?? null, 'Paket nennt die Tage');
    T::same([['7', '30'], true], [array_map(strval(...), array_values(array_slice($daten['neu'] ?? [], 1))), $daten['merker'] ?? null], 'eingespielt, Merker gesetzt');
    T::same(['7', '30'], array_map(strval(...), array_values(array_slice($daten['altes Paket'] ?? [], 1))), 'ein Paket ohne Angabe lässt sie stehen');
    T::check(($daten['ungültig']['status'] ?? '') === 'draft', 'ungültige Angabe: Entwurf', json_encode([$daten['ungültig'] ?? null, $daten['Hinweis'] ?? null], JSON_UNESCAPED_UNICODE));
    T::same([['7', 'failed'], '1'], [[(string) ($daten['ohne Recht'][0] ?? ''), $daten['ohne Recht'][1] ?? null], (string) ($daten['mit Recht'] ?? '')], 'frühere Freigabe nur mit dem Recht');
});

T::run('Live-Vorschau mit ungespeicherter Zeitangabe', static function () use ($r, $p, $inhalt, $pakete): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $pakete[1]]]);
    $id = $inhalt('post', $regel);
    $seite = $r->holen('admin', '/admin/posts?action=edit&id=' . $id)['body'];
    preg_match('/data-api-token="([^"]+)"/', $seite, $marke);
    $rufen = static fn (array $werte): string => $r->holen('admin', '/preview/live', $werte + ['csrf_token' => html_entity_decode($marke[1] ?? ''), 'content_type' => 'post', 'id' => (string) $id, 'editor_locale' => 'de'] + Rollenpflege::eingaben($seite, 'postForm'))['body'];
    Rollenpflege::enthaelt($rufen(['access_after' => '3', 'access_for' => '4']), 'Zeitangabe: ab Tag 3, für 4 Tage.', 'Balken nennt die Eingabe');
});
