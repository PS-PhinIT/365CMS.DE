<?php
/** Teil von content-access-admin: Statusfeld, Filter und Sammelaktion der Listen, Kategorien verschieben und löschen, Häkchen „Im Teaser zeigen“. */

declare(strict_types=1);

$listen = ['post' => '/admin/posts', 'page' => '/admin/pages', 'projekt' => '/admin/content-entries?type=projekt'];
$weiter = static fn (string $weg, string $abfrage): string => $weg . (str_contains($weg, '?') ? '&' : '?') . $abfrage;

T::run('Ohne Regel: weder Filter noch Sammelaktion noch Angabe', static function () use ($r, $p, $listen): void {
    $p->leeren();
    foreach ($listen as $art => $weg) {
        $p->inhalt($art, 'admin');
        $html = $r->holen('admin', $weg)['body'];
        T::check(!str_contains($html, 'name="access"') && !str_contains($html, 'set_access') && !str_contains($html, 'Zugriff: '), "{$art}: Liste wie bisher");
        T::same(200, $r->holen('admin', $weg . (str_contains($weg, '?') ? '&' : '?') . 'access=rules')['status'], "{$art}: Filterwert ohne Regeln schadet nicht");
    }
});

T::run('Statusfeld, Filter und Sammelaktion (K461-38)', static function () use ($r, $p, $listen, $weiter, $paket): void {
    foreach ($listen as $art => $weg) {
        $p->leeren();
        $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $paket]]);
        $andere = $p->anlegen('Angemeldete');
        $offen = $p->inhalt($art, 'admin', null, null, ['title' => 'Offener Inhalt']);
        $zu = $p->inhalt($art, 'admin', null, $regel, ['title' => 'Gesperrter Inhalt']);
        $waise = $p->inhalt($art, 'admin', null, 99999, ['title' => 'Verwaister Inhalt']);
        $seite = Regelpflege::text($r->holen('admin', $weg));
        Rollenpflege::enthaelt($seite, 'Zugriff: Nur Premium', "{$art}: Angabe im Statusfeld");
        Rollenpflege::enthaelt($seite, 'Zugriff: Gelöschte Regel', "{$art}: verwaiste Regel erkennbar");
        foreach (['public' => 'Offener', 'rules' => 'Gesperrter,Verwaister', (string) $regel => 'Gesperrter', (string) $andere => ''] as $wert => $namen) {
            $html = $r->holen('admin', $weiter($weg, 'access=' . $wert))['body'];
            $liste = implode(' ', array_map(static fn (Dom\Element $zeile): string => $zeile->textContent, iterator_to_array(Rollenpflege::dokument($html)->querySelectorAll('tbody tr'))));
            T::same($namen, implode(',', array_filter(['Offener', 'Gesperrter', 'Verwaister'], static fn (string $name): bool => str_contains($liste, $name . ' Inhalt'))), "{$art}: Filter {$wert}");
        }

        // Ohne Skript: Auswahl abschicken, Regel auf der Folgeseite wählen.
        $token = static function () use ($r, $weg): string {
            $liste = Rollenpflege::dokument($r->holen('admin', $weg)['body']);

            return (string) ($liste->querySelector('#bulkFormPosts input[name="csrf_token"], #bulkFormPages input[name="csrf_token"]') ?? $liste->querySelector('[name="bulk_action"]')->closest('form')->querySelector('input[name="csrf_token"]'))->getAttribute('value');
        };
        $ziel = (string) strtok($weg, '?');
        $wahl = $r->holen('admin', $ziel, ['action' => 'bulk', 'type' => 'projekt', 'bulk_action' => 'set_access', 'ids[0]' => (string) $offen, 'ids[1]' => (string) $zu, 'csrf_token' => $token()]);
        T::same(200, $wahl['status'], "{$art}: Auswahlseite");
        Rollenpflege::enthaelt($text = Regelpflege::text($wahl), '2 Inhalte gewählt.', "{$art}: nennt die Zahl");
        Rollenpflege::enthaelt($text, 'Nur Premium Lesen dürfen: Paket Premium.', "{$art}: Regeln mit Wirkung");
        T::same([null, $regel], [$p->regelVon($art, $offen), $p->regelVon($art, $zu)], "{$art}: noch nichts geändert");
        $antwort = $r->holen('admin', $ziel, Rollenpflege::eingaben($wahl['body'], 'accessAssign', ['access_rule' => (string) $andere]));
        Rollenpflege::enthaelt($p->folge('admin', $antwort), 'Zugriff geändert an 2 Inhalten: Angemeldete.', "{$art}: Meldung");
        T::same([$andere, $andere], [$p->regelVon($art, $offen), $p->regelVon($art, $zu)], "{$art}: gesetzt");
        $antwort = $r->holen('admin', $ziel, Rollenpflege::eingaben($r->holen('admin', $ziel, ['action' => 'bulk', 'type' => 'projekt', 'bulk_action' => 'set_access', 'ids[0]' => (string) $offen, 'csrf_token' => $token()])['body'], 'accessAssign', ['access_rule' => 'quatsch']));
        Rollenpflege::enthaelt($p->folge('admin', $antwort), 'Wähle eine Zugriffsregel.', "{$art}: ungültige Wahl");
        T::same($andere, $p->regelVon($art, $offen), "{$art}: bleibt");
    }
});

T::run('Kategorien verschieben und löschen nennen die Zahl (S461-44)', static function () use ($r, $p, $paket): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $paket]]);
    $kategorie = static fn (string $name, ?int $eltern = null, ?int $zugriff = null, ?int $ersatz = null): int => $r->einfuegen('post_categories', ['name' => $name, 'slug' => strtolower($name) . bin2hex(random_bytes(3)), 'parent_id' => $eltern, 'access_rule_id' => $zugriff, 'replacement_category_id' => $ersatz]);
    $gibt = static fn (int $id): int => (int) $r->wert('SELECT COUNT(*) FROM cms_post_categories WHERE id = ?', [$id]);
    $offen = $kategorie('Offen');
    $zu = $kategorie('Zu', null, $regel);
    $kind = $kategorie('Kind', $zu);
    $p->inhalt('post', 'admin', $kind);
    $p->inhalt('page', 'admin', $kind);
    $seite = '/admin/post-categories';
    $token = static fn (): string => (string) Rollenpflege::dokument($r->holen('admin', $seite)['body'])->querySelector('input[name="csrf_token"]')->getAttribute('value');
    $senden = static fn (array $felder): array => $r->holen('admin', $seite, $felder + ['csrf_token' => $token()]);

    $frage = $senden(['action' => 'save_category', 'cat_id' => (string) $kind, 'cat_name' => 'Kind neu', 'cat_slug' => 'kind-neu', 'parent_id' => '0']);
    Rollenpflege::enthaelt(Regelpflege::text($frage), '2 Inhalte werden für mehr Personen lesbar.', 'verschieben fragt nach');
    T::same($zu, (int) $r->wert('SELECT parent_id FROM cms_post_categories WHERE id = ?', [$kind]), 'noch nicht verschoben');
    T::check($p->bestaetigen($frage, $seite)['status'] < 400, 'bestätigt');
    T::same(['Kind neu', null], $r->pdo->query("SELECT name, parent_id FROM cms_post_categories WHERE id = {$kind}")->fetch(PDO::FETCH_NUM), 'mit allen Eingaben gespeichert');
    T::check($senden(['action' => 'save_category', 'cat_id' => (string) $kind, 'cat_name' => 'Kind', 'cat_slug' => 'kind', 'parent_id' => (string) $zu])['status'] < 400 && $r->wert('SELECT parent_id FROM cms_post_categories WHERE id = ?', [$kind]) == $zu, 'strenger: ohne Rückfrage');

    $frage = $senden(['action' => 'delete_category', 'cat_id' => (string) $kind, 'replacement_category_id' => (string) $offen]);
    Rollenpflege::enthaelt(Regelpflege::text($frage), '2 Inhalte werden für mehr Personen lesbar.', 'löschen fragt nach');
    T::same(1, $gibt($kind), 'noch da');
    $p->bestaetigen($frage, $seite);
    T::same(0, $gibt($kind), 'nach der Bestätigung gelöscht');

    $ersatz = $kategorie('Ersatz', null, $regel);
    $p->inhalt('post', 'admin', $zu);
    $mit = $p->inhalt('page', 'admin', $zu);
    $antwort = $senden(['action' => 'delete_category', 'cat_id' => (string) $zu, 'replacement_category_id' => (string) $ersatz]);
    T::same([0, 302], [$gibt($zu), $antwort['status']], 'Ersatz mit derselben Regel: ohne Rückfrage');
    T::same($ersatz, (int) $r->wert('SELECT category_id FROM cms_pages WHERE id = ?', [$mit]), 'die Seite zieht mit um und behält die Regel');
    $nurSeite = $kategorie('NurSeite', null, $regel);
    $ohne = $p->inhalt('page', 'admin', $nurSeite);
    $frage = $senden(['action' => 'delete_category', 'cat_id' => (string) $nurSeite]);
    Rollenpflege::enthaelt(Regelpflege::text($frage), '1 Inhalt wird für mehr Personen lesbar.', 'Kategorie nur mit Seiten: fragt nach');
    $p->bestaetigen($frage, $seite);
    T::same([0, null], [$gibt($nurSeite), $r->wert('SELECT category_id FROM cms_pages WHERE id = ?', [$ohne])], 'ohne Ersatz bleibt keine Nummer einer gelöschten Kategorie');

    $a = $kategorie('A', null, $regel);
    $b = $kategorie('B', null, $regel);
    $p->inhalt('post', 'admin', $a);
    $p->inhalt('post', 'admin', $b);
    $frage = $senden(['action' => 'bulk_delete_categories', 'category_ids[0]' => (string) $a, 'category_ids[1]' => (string) $b, 'bulk_replacement_category_id' => (string) $offen]);
    Rollenpflege::enthaelt(Regelpflege::text($frage), '2 Inhalte werden', 'gesammelt löschen fragt nach');
    $p->bestaetigen($frage, $seite);
    T::same([0, 0], [$gibt($a), $gibt($b)], 'gesammelt gelöscht');

    // Kette: C geht an D, D an Offen.
    $d = $kategorie('D', null, $regel, $offen);
    $c = $kategorie('C', null, $regel, $d);
    $p->inhalt('post', 'admin', $c);
    $frage = $senden(['action' => 'delete_categories_with_replacement']);
    Rollenpflege::enthaelt(Regelpflege::text($frage), '1 Inhalt wird für mehr Personen lesbar.', 'hinterlegter Ersatz über eine Kette');
    $p->bestaetigen($frage, $seite);
    T::same([0, 0], [$gibt($c), $gibt($d)], 'beide gelöscht');
    $p->leeren();
});

T::run('Häkchen „Im Teaser zeigen“ bei eigenen Feldern', static function () use ($r, $p): void {
    $gruppe = (int) $r->php("\$g = CMS\\Services\\Content\\CustomFields\\CustomFieldDefinitionRepository::getInstance()->saveGroup(0, ['name' => 'Angaben', 'targets' => ['post'], 'is_active' => '1']); echo (int) (\$g['id'] ?? 0);");
    T::check($gruppe > 0, 'Feldgruppe angelegt');
    $feld = static fn (): array => (array) $r->pdo->query("SELECT * FROM cms_custom_fields WHERE field_key = 'dauer'")->fetch(PDO::FETCH_ASSOC);
    $seite = '/admin/custom-fields?action=field&group=' . $gruppe;
    $html = $r->holen('admin', $seite)['body'];
    $dokument = Rollenpflege::dokument($html);
    $formular = $dokument->querySelector('input[name="teaser"]')?->closest('form');
    T::check($formular !== null && str_contains($formular->textContent, 'Im Teaser zeigen'), 'Häkchen im Formular');
    $formular?->setAttribute('id', 'feldform');
    $senden = static function (Dom\HTMLDocument $dokument, array $werte) use ($r): array {
        return $r->holen('admin', '/admin/custom-fields', Rollenpflege::eingaben($dokument->saveHtml(), 'feldform', $werte));
    };
    $antwort = $senden($dokument, ['name' => 'Dauer', 'key' => 'dauer', 'type' => 'text', 'is_public' => '1', 'teaser' => '1']);
    T::same(true, json_decode((string) ($feld()['settings_json'] ?? ''), true)['teaser'] ?? null, 'gespeichert', $p->folge('admin', $antwort));
    $oeffnen = static function () use ($r, $feld): Dom\HTMLDocument {
        $dokument = Rollenpflege::dokument($r->holen('admin', '/admin/custom-fields?action=field&id=' . (int) $feld()['id'])['body']);
        $dokument->querySelector('input[name="teaser"]')?->closest('form')->setAttribute('id', 'feldform');

        return $dokument;
    };
    T::same('1', Rollenpflege::eingaben($oeffnen()->saveHtml(), 'feldform')['teaser'] ?? null, 'steht beim Bearbeiten wieder an');
    $senden($oeffnen(), ['placeholder' => 'zwei Stunden']);
    T::same(true, json_decode((string) $feld()['settings_json'], true)['teaser'] ?? null, 'anderes Speichern behält es');
    $senden($oeffnen(), ['teaser' => null]);
    T::check(!isset(json_decode((string) ($feld()['settings_json'] ?? ''), true)['teaser']), 'abgewählt');
});
