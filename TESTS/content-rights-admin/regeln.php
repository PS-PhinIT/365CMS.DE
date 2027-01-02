<?php
/** Reiter „Bereiche“ ohne Skript: jede Aktion über die Formulare, die ein Browser bekommt. */

declare(strict_types=1);

T::run('Zugang: nur Administratoren, nur mit Token', static function () use ($r, $p): void {
    foreach (['areas', 'check'] as $reiter) {
        $antwort = $r->holen('nina', '/admin/roles?tab=' . $reiter);
        T::same([302, '/member/dashboard'], [$antwort['status'], $antwort['location']], $reiter . ' für andere Rollen zu');
    }
    $werte = ['action' => 'save_area_rule', 'role' => 'nachrichten', 'content_type' => 'post', 'name' => 'Fremd', 'actions' => ['view']];
    $r->holen('nina', '/admin/roles?tab=areas', $werte);
    $antwort = $r->holen('admin', '/admin/roles?tab=areas', ['csrf_token' => 'falsch'] + $werte);
    T::same([303, '/admin/roles?tab=areas'], [$antwort['status'], $antwort['location']], 'falsches Token abgelehnt');
    T::same(0, (int) $r->wert('SELECT COUNT(*) FROM cms_role_content_rules'), 'nichts gespeichert');
    $p::enthaelt($p::text($r->holen('admin', '/admin/roles?tab=areas')['body']), 'Sicherheitstoken ungültig', 'Meldung im Reiter');
});

T::run('Karten ohne Regel: Satz, Hinweise, Verweis auf die Matrix', static function () use ($r, $p): void {
    $seite = $r->holen('admin', '/admin/roles?tab=areas&role=nachrichten');
    T::same(200, $seite['status'], 'Reiter öffnet sich');
    $dokument = $p::dokument($seite['body']);
    T::same(['post', 'page', 'projekt'], array_map(static fn ($karte): string => $karte->getAttribute('data-area-type'), iterator_to_array($dokument->querySelectorAll('[data-area-type]'))), 'je Inhaltstyp eine Karte');
    T::same('Keine Einschränkung: Diese Rolle darf alle Beiträge bearbeiten.', trim($dokument->querySelector('[data-area-type="post"] [data-area-summary]')->textContent), 'Satz ohne Regel');
    T::same(null, $dokument->querySelector('[data-area-warnings]'), 'Rolle mit allen Rechten ohne Hinweis');
    $mitglied = $p::dokument($r->holen('admin', '/admin/roles?tab=areas&role=member')['body']);
    $p::enthaelt($mitglied->querySelector('[data-area-type="page"] [data-area-warnings]')->textContent, 'manage_pages', 'fehlendes Recht genannt');
    $ziel = $mitglied->querySelector('[data-area-type="page"] [data-area-warnings] a')->getAttribute('href');
    T::check($p::dokument($r->holen('admin', '/admin/roles')['body'])->getElementById(explode('#', $ziel)[1]) !== null, 'Verweis trifft die Zeile der Matrix', $ziel);
    $p::enthaelt($p::text($r->holen('admin', '/admin/roles?tab=areas&role=editor')['body']), 'Beiträge und Seiten in der Verwaltung öffnen', 'fehlender Zugang zur Verwaltung genannt');
    $p::enthaelt($p::text($r->holen('admin', '/admin/roles?tab=areas&role=admin')['body']), 'Administratoren dürfen alles. Regeln gelten für sie nicht.', 'Administrator');
});

T::run('Anlegen und ändern: alle Angaben, Baum, Version, Audit-Protokoll', static function () use ($r, $p, $kategorie): void {
    $seite = $r->holen('admin', '/admin/roles?tab=areas&role=nachrichten&new=post');
    $dokument = $p::dokument($seite['body']);
    T::check($dokument->querySelector('.cms-rule-tree ul ul input[value="' . $kategorie['regional'] . '"]') !== null, 'Unterkategorie liegt in der Liste ihrer Kategorie');
    T::same(0, $dokument->querySelectorAll('#areaRuleForm [style]')->length, 'kein Style-Attribut');
    T::check($p::dokument($r->holen('admin', '/admin/roles?tab=areas&role=nachrichten&new=projekt')['body'])->querySelector('.cms-rule-tree') === null, 'Einträge ohne Kategorien');

    $id = $p->anlegen('nachrichten', 'post', ['name' => 'News', 'category_mode' => 'selected', 'category_ids' => [$kategorie['news']], 'include_children' => '1', 'include_uncategorized' => '1', 'scope' => 'own',
        'actions' => ['edit', 'publish'], 'locale_mode' => 'selected', 'locales' => ['de'], 'field_mode' => 'selected', 'fields' => ['title', 'text']]);
    $regel = $p->regel($id);
    T::same(['selected', '1', '1', '1', 'view,edit,publish', '["de"]', '["title","text"]', '1', [$kategorie['news']]],
        [$regel['category_mode'], (string) $regel['include_children'], (string) $regel['include_uncategorized'], (string) $regel['own_only'], $regel['actions'], str_replace(' ', '', $regel['locales_json']), str_replace(' ', '', $regel['fields_json']), (string) $regel['version'], $regel['kategorien']], 'Regel gespeichert');
    $eintrag = $p->protokoll('users.role.area_rule_created');
    T::same([$r->id['admin'], null, 'News', ['title', 'text']], [$eintrag['user_id'], $eintrag['before'] ?? null, $eintrag['after']['name'] ?? '', $eintrag['after']['fields'] ?? []], 'Anlegen steht im Protokoll');
    $karte = $p::text($p::dokument($r->holen('admin', '/admin/roles?tab=areas&role=nachrichten')['body'])->querySelector('[data-area-type="post"]')->innerHTML);
    $p::enthaelt($karte, '1 Regel: News (ansehen, bearbeiten, veröffentlichen; nur eigene; nur Deutsch; Felder: Titel, Text).', 'Kurzfassung');
    $p::enthaelt($karte, 'News mit Unterkategorien; Inhalte ohne Kategorie', 'Kategorien in Worten');

    // Alte Seite eines zweiten Administrators (T461-45)
    $alt = $r->holen('admin', '/admin/roles?tab=areas&rule=' . $id);
    $formular = $p::eingaben($alt['body'], 'areaRuleForm');
    T::same(['selected', [(string) $kategorie['news']], 'own', ['view', 'edit', 'publish'], ['de'], ['title', 'text'], '1'],
        [$formular['category_mode'], $formular['category_ids'], $formular['scope'], $formular['actions'], $formular['locales'], $formular['fields'], $formular['version']], 'Formular zeigt die gespeicherte Regel');
    T::same(303, $p->speichern('/admin/roles?tab=areas&rule=' . $id, ['name' => 'Nachrichten', 'scope' => 'all', 'field_mode' => 'all'])['status'], 'geändert');
    T::same(['Nachrichten', '0', null, '2'], [($regel = $p->regel($id))['name'], (string) $regel['own_only'], $regel['fields_json'], (string) $regel['version']], 'Änderung gespeichert, Version gestiegen');
    $eintrag = $p->protokoll('users.role.area_rule_changed');
    T::same(['News', 'Nachrichten', true, false], [$eintrag['before']['name'], $eintrag['after']['name'], $eintrag['before']['own_only'], $eintrag['after']['own_only']], 'vorher und nachher im Protokoll');

    $antwort = $r->holen('admin', '/admin/roles?tab=areas', ['name' => 'Überschrieben'] + $formular);
    T::same(200, $antwort['status'], 'veraltete Seite: Formular kommt zurück');
    $p::enthaelt($p::text($antwort['body']), 'Jemand hat die Regel inzwischen geändert', 'Konflikt genannt');
    T::same('Überschrieben', $p::eingaben($antwort['body'], 'areaRuleForm')['name'], 'Eingabe bleibt stehen');
    T::same('Nachrichten', $p->regel($id)['name'], 'nichts überschrieben');
    $nochmal = $r->holen('admin', '/admin/roles?tab=areas', $p::eingaben($antwort['body'], 'areaRuleForm'));
    T::same([200, 'Nachrichten'], [$nochmal['status'], $p->regel($id)['name']], 'auch das zweite Absenden überschreibt nichts');
    T::check($p::dokument($antwort['body'])->querySelector('.alert-danger a[href*="rule=' . $id . '"]') !== null, 'Verweis auf den neuen Stand');

    $antwort = $p->speichern('/admin/roles?tab=areas&role=nachrichten&new=post', ['name' => 'Leer', 'category_mode' => 'selected', 'category_ids' => null, 'actions' => ['view', 'edit']]);
    $p::enthaelt($p::text($antwort['body']), 'Wähle mindestens eine Kategorie', 'Fehler am Formular');
    T::same(['Leer', 'selected', ['view', 'edit']], array_values(array_intersect_key($p::eingaben($antwort['body'], 'areaRuleForm'), ['name' => 1, 'category_mode' => 1, 'actions' => 1])), 'Eingaben bleiben');
});

T::run('Vorlagen füllen nur das Formular', static function () use ($r, $p): void {
    $vorher = (int) $r->wert('SELECT COUNT(*) FROM cms_role_content_rules');
    $vorlage = static fn (string $name, string $typ = 'post'): array => $p::eingaben($r->holen('admin', '/admin/roles?tab=areas&role=seo_team&new=' . $typ . '&template=' . $name)['body'], 'areaRuleForm');
    T::same(['Ressort', 'selected', ['view', 'create', 'edit', 'publish', 'trash']], [($f = $vorlage('department'))['name'], $f['category_mode'], $f['actions']], 'Ressort');
    T::same(['Übersetzung', ['view', 'edit'], 'selected', ['en']], [($f = $vorlage('translation'))['name'], $f['actions'], $f['locale_mode'], $f['locales']], 'Übersetzung');
    T::same(['SEO', ['view', 'edit'], ['slug', 'seo']], [($f = $vorlage('seo'))['name'], $f['actions'], $f['fields']], 'SEO');
    T::same('', $vorlage('department', 'projekt')['name'], 'Ressort gibt es nur mit Kategorien');
    T::same($vorher, (int) $r->wert('SELECT COUNT(*) FROM cms_role_content_rules'), 'nichts gespeichert');
});

T::run('Vergleich, Kopie, Umbenennen und Löschen einer Rolle (T461-35)', static function () use ($r, $p): void {
    $zeile = static fn (string $body): string => $p::text(iterator_to_array($p::dokument($body)->querySelectorAll('#roleAreaComparison tbody tr'))[0]->innerHTML);
    $text = $zeile($r->holen('admin', '/admin/roles?compare_from=nachrichten&compare_to=ohne_regel')['body']);
    $p::enthaelt($text, '1 Regel: Nachrichten (', 'Regeln der ersten Rolle');
    $p::enthaelt($text, 'Keine Einschränkung', 'zweite Rolle ohne Regel');
    $matrix = $r->holen('admin', '/admin/roles')['body'];
    $p::enthaelt($p::dokument($matrix)->getElementById('recht-delete_all_posts')->textContent, 'keine Wirkung', 'Hinweis an delete_all_posts');
    $senden = static function (array $werte) use ($r, $p): void {
        $r->holen('admin', '/admin/roles', ['csrf_token' => LiveSite::csrfToken($r->holen('admin', '/admin/roles')['body'], 'data-cms-matrix')] + $werte);
        $meldung = $p::dokument($r->holen('admin', '/admin/roles')['body'])->querySelector('.alert');
        T::check($meldung?->classList->contains('alert-success') === true, $werte['action'] . ' ' . $werte['role_slug'] . ' gelungen', $p::text((string) $meldung?->innerHTML));
    };
    $namen = static fn (string $rolle): array => $r->pdo->query('SELECT name FROM cms_role_content_rules WHERE role = ' . $r->pdo->quote($rolle) . ' ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);

    $senden(['action' => 'add_role', 'role_slug' => 'kopie', 'copy_role' => 'nachrichten']);
    T::same(['Nachrichten'], $namen('kopie'), 'Kopie mit Regeln');
    $eintrag = $p->protokoll('users.role.area_rules_copied');
    T::same(['nachrichten', 'kopie', 'Nachrichten'], [$eintrag['from'] ?? '', $eintrag['to'] ?? '', $eintrag['after'][0]['name'] ?? ''], 'Kopie im Protokoll');
    $senden(['action' => 'update_role', 'current_role' => 'kopie', 'role_slug' => 'umbenannt']);
    T::same([[], ['Nachrichten']], [$namen('kopie'), $namen('umbenannt')], 'Regeln ziehen mit um');
    $p::enthaelt($p::text($r->holen('admin', '/admin/roles?tab=areas&role=umbenannt')['body']), 'Nachrichten', 'Reiter zeigt sie unter dem neuen Namen');
    $senden(['action' => 'delete_role', 'role_slug' => 'umbenannt', 'fallback_role' => 'member']);
    T::same([], $namen('umbenannt'), 'mit der Rolle gelöscht');
    T::same('Nachrichten', $p->protokoll('users.role.area_rules_removed')['before'][0]['name'] ?? '', 'gelöschte Regeln im Protokoll');
    $senden(['action' => 'add_role', 'role_slug' => 'umbenannt', 'copy_role' => 'member']);
    T::same([], $namen('umbenannt'), 'neue Rolle mit altem Namen ohne Regeln');
});

T::run('Löschen fragt nach, die letzte Regel ausdrücklich', static function () use ($r, $p): void {
    $zweite = $p->anlegen('nachrichten', 'post', ['name' => 'Zweite', 'actions' => ['view']]);
    $erste = (int) $r->wert("SELECT id FROM cms_role_content_rules WHERE role = 'nachrichten' AND name = 'Nachrichten'");
    $frage = $r->holen('admin', '/admin/roles?tab=areas&role=nachrichten&delete=' . $zweite);
    $p::enthaelt($p::text($frage['body']), 'Die übrigen Regeln gelten weiter', 'andere Regeln bleiben');
    T::same(2, (int) $r->wert("SELECT COUNT(*) FROM cms_role_content_rules WHERE role = 'nachrichten'"), 'der Aufruf allein löscht nichts');
    $alt = $p::eingaben($frage['body'], 'areaRuleDelete');
    T::same(303, $p->speichern('/admin/roles?tab=areas&rule=' . $zweite, ['name' => 'Anders'])['status'], 'zwischendurch geändert');
    $r->holen('admin', '/admin/roles?tab=areas', $alt);
    $p::enthaelt($p::text($r->holen('admin', '/admin/roles?tab=areas&role=nachrichten')['body']), 'Jemand hat die Regel inzwischen geändert', 'veraltete Rückfrage löscht nichts');
    T::same('Anders', $p->regel($zweite)['name'] ?? '', 'Regel noch da');
    foreach ([[$zweite, false], [$erste, true]] as [$id, $letzte]) {
        $frage = $r->holen('admin', '/admin/roles?tab=areas&role=nachrichten&delete=' . $id);
        T::same($letzte, str_contains($p::text($frage['body']), 'Danach gilt wieder das Recht der Rolle: alle Beiträge.'), $letzte ? 'letzte Regel: Folge genannt' : 'keine Warnung bei weiteren Regeln');
        $antwort = $r->holen('admin', '/admin/roles?tab=areas', $p::eingaben($frage['body'], 'areaRuleDelete'));
        T::same([303, '/admin/roles?tab=areas&role=nachrichten'], [$antwort['status'], $antwort['location']], 'gelöscht, zurück zur Rolle');
        $danach = $p::text($r->holen('admin', $antwort['location'])['body']);
        T::same($letzte, str_contains($danach, 'Regel gelöscht. Danach gilt wieder das Recht der Rolle: alle Beiträge.'), 'Erfolgsmeldung nennt die Folge ' . ($letzte ? 'mit' : 'nicht'));
    }
    $eintrag = $p->protokoll('users.role.area_rule_deleted');
    T::same(['Nachrichten', null], [$eintrag['before']['name'] ?? '', $eintrag['after'] ?? null], 'Löschen im Protokoll');
    T::same(200, $r->holen('admin', '/admin/roles?tab=areas&role=nachrichten&delete=' . $erste)['status'], 'alte Adresse zeigt die Karten');
});

T::run('Kaputte Regel und wirkungslose Regel sind erkennbar', static function () use ($r, $p, $kategorie): void {
    $id = $p->anlegen('seo_team', 'page', ['name' => 'Nur Technik', 'category_mode' => 'selected', 'category_ids' => [$kategorie['technik']], 'actions' => ['view', 'edit']]);
    $karte = static fn (): string => $p::text($p::dokument($r->holen('admin', '/admin/roles?tab=areas&role=seo_team')['body'])->querySelector('[data-area-type="page"]')->innerHTML);
    $r->pdo->exec('DELETE FROM cms_role_content_rule_categories WHERE rule_id = ' . $id);
    $p::enthaelt($karte(), 'Die Regel „Nur Technik“ deckt keinen Inhalt ab.', 'ohne Kategorie');
    $r->pdo->exec("UPDATE cms_role_content_rules SET fields_json = '{kaputt' WHERE id = " . $id);
    $p::enthaelt($karte(), 'lässt sich nicht lesen und sperrt alles', 'nicht lesbar');
    T::same(200, $r->holen('admin', '/admin/roles?tab=areas&rule=' . $id)['status'], 'Formular öffnet sich trotzdem');
    $r->holen('admin', '/admin/roles?tab=areas', $p::eingaben($r->holen('admin', '/admin/roles?tab=areas&delete=' . $id)['body'], 'areaRuleDelete'));
    T::same(0, (int) $r->wert('SELECT COUNT(*) FROM cms_role_content_rules WHERE id = ' . $id), 'und lässt sich löschen');
});
