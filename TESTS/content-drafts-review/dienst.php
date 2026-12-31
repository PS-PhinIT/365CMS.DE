<?php
/** Teil von content-drafts-review, läuft in der Testinstallation: Freigabe der Arbeitsfassung auf der Ebene der Dienste. */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Content\ChangeSource;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Types\ContentTypeRepository;

require dirname(__DIR__) . '/content-drafts/helfer.php';

$_SERVER['REQUEST_METHOD'] = 'POST';
$db = Fassung::db();
$dienst = ContentDraftService::getInstance();
$ablauf = ContentWorkflow::instance();
Fassung::typ();
/** Fassung im Namen eines Kontos anlegen oder ändern; deren Version. */
$aendere = static function (DraftKey $key, string $konto, string $titel, bool $automatisch = false) use ($dienst): string {
    $nutzer = Fassung::als($konto);
    $antwort = $dienst->save($key, ['title' => $titel], $nutzer, $key->locale !== '' ? $key->locale : 'de', $dienst->find($key)?->version ?? Fassung::version($key), $automatisch);
    Fassung::pruefe($antwort['success'], $konto . ' speichert', $antwort);

    return (string) $antwort['version'];
};
$als = static fn (string $konto, Closure $schritt): mixed => $schritt(Fassung::als($konto));
$verlauf = static fn (string $typ, DraftKey $key): array => array_reverse(array_column($ablauf->history($typ, $key->id, 50, $key->locale), 'action'));
$arten = ['post' => 'post', 'page' => 'page', 'content_entry' => 'notiz', 'post/fr' => 'post', 'page/fr' => 'page', 'content_entry/it' => 'notiz'];
$autor = (int) $db->get_var("SELECT id FROM cms_users WHERE username = 'autor'");

Fassung::teil('Einreichen, zurückgeben, zurückziehen, freigeben', static function () use ($arten, $aendere, $als, $dienst, $verlauf, $db): void {
    $haken = [];
    foreach (['submitted', 'approved', 'returned', 'withdrawn'] as $schritt) {
        Hooks::addAction('cms_content_draft_' . $schritt, static function (string $typ, int $id, string $sprache, array $info) use (&$haken, $schritt): void {
            $haken[] = [$schritt, $typ, $id, $sprache, $info['user_id'], $info['version'] !== ''];
        }, 10, 4);
    }
    foreach ($arten as $art => $typ) {
        $haken = [];
        $key = Fassung::inhalt($art);
        $vorher = Fassung::zeile($key);
        $version = $aendere($key, 'clara', 'Zu prüfen');
        $clara = Fassung::als('clara');
        $antwort = $dienst->submit($key, $clara, $version, 'Bitte ansehen');
        Fassung::gleich([true, 'pending', $clara], [$antwort['success'], $dienst->find($key)?->status, $dienst->find($key)?->submittedBy], "{$art}: eingereicht");
        Fassung::pruefe($dienst->submit($key, $clara, $version)['success'] && count($haken) === 1, "{$art}: zweimal eingereicht zählt einmal", $haken);
        Fassung::gleich($vorher, Fassung::zeile($key), "{$art}: öffentlich unverändert");
        $bernd = Fassung::als('bernd');
        Fassung::pruefe(!$dienst->publish($key, $bernd, $version)['success'], "{$art}: Veröffentlichen am Ablauf vorbei geht nicht");
        Fassung::pruefe(!$dienst->withdraw($key, $bernd)['success'], "{$art}: wer prüft, zieht nicht zurück, sondern gibt zurück");
        Fassung::pruefe(!$dienst->returnToAuthor($key, $bernd, " \n ")['success'], "{$art}: Zurückgeben verlangt einen Kommentar");
        $antwort = $dienst->returnToAuthor($key, $bernd, 'Quelle fehlt');
        Fassung::gleich([true, 'draft', 'Zu prüfen'], [$antwort['success'], $dienst->find($key)?->status, $dienst->find($key)?->fields['title']], "{$art}: zurückgegeben, Text bleibt");
        Fassung::pruefe(!$als('bernd', static fn (int $nutzer): array => $dienst->approve($key, $nutzer, $version))['success'], "{$art}: ohne Einreichung keine Freigabe");
        $als('clara', static fn (int $nutzer): array => $dienst->submit($key, $nutzer, $version));
        $antwort = $als('clara', static fn (int $nutzer): array => $dienst->withdraw($key, $nutzer));
        Fassung::gleich([true, 'draft'], [$antwort['success'], $dienst->find($key)?->status], "{$art}: zurückgezogen");
        $als('clara', static fn (int $nutzer): array => $dienst->submit($key, $nutzer, $version));
        Fassung::gleich($vorher, Fassung::zeile($key), "{$art}: bis zur Freigabe unverändert");
        $antwort = $als('bernd', static fn (int $nutzer): array => $dienst->approve($key, $nutzer, $version, 'Passt'));
        Fassung::gleich([true, 'Zu prüfen', null], [$antwort['success'], Fassung::zeile($key)['title'], $dienst->find($key)], "{$art}: freigegeben ist veröffentlicht");
        $antwort = $als('bernd', static fn (int $nutzer): array => $dienst->approve($key, $nutzer, $version, 'Passt'));
        Fassung::pruefe(($antwort['code'] ?? '') === ContentDraftService::CODE_MISSING, "{$art}: zweite Freigabe derselben Fassung wird abgelehnt", $antwort);
        $soll = ['draft_submitted', 'draft_returned', 'draft_submitted', 'draft_withdrawn', 'draft_submitted', 'draft_approved'];
        Fassung::gleich($soll, array_values(array_intersect($verlauf($typ, $key), $soll)), "{$art}: Verlauf");
        Fassung::gleich(array_map(static fn (string $schritt): array => [substr($schritt, 6), $key->type, $key->id, $key->locale], $soll), array_map(static fn (array $eintrag): array => array_slice($eintrag, 0, 4), $haken), "{$art}: Hooks mit Inhalt und Sprache");
        Fassung::gleich($key->locale, (string) $db->get_var("SELECT locale FROM cms_content_workflow_events WHERE content_type = ? AND content_id = ? AND action = 'draft_approved'", [$typ, $key->id]), "{$art}: Ereignis mit Sprache");
    }
});

Fassung::teil('Wer nicht freigeben darf', static function () use ($arten, $aendere, $als, $dienst, $autor): void {
    foreach ($arten as $art => $typ) {
        $freigabe = static fn (string $konto, DraftKey $key): string => (string) ($als($konto, static fn (int $nutzer): array => $dienst->approve($key, $nutzer, (string) $dienst->find($key)?->version))['code'] ?? 'freigegeben');
        $key = Fassung::inhalt($art);
        $aendere($key, 'bernd', 'Einmal automatisch gespeichert', true);
        $version = $aendere($key, 'clara', 'Von Clara fertig geschrieben');
        $als('clara', static fn (int $nutzer): array => $dienst->submit($key, $nutzer, $version));
        Fassung::gleich('draft_forbidden', $freigabe('bernd', $key), "{$art}: Mitbearbeiter mit nur einem automatischen Speichern");
        Fassung::gleich('draft_forbidden', $freigabe('clara', $key), "{$art}: einreichende Person");
        Fassung::gleich('draft_forbidden', $freigabe('admin', $key), "{$art}: Autor des Inhalts");
        Fassung::gleich('draft_forbidden', $freigabe('autor', $key), "{$art}: Konto ohne Freigaberecht");
        Fassung::gleich('draft_forbidden', (string) ($als('bernd', static fn (int $nutzer): array => $dienst->returnToAuthor($key, $nutzer, 'Nein'))['code'] ?? ''), "{$art}: Mitbearbeiter gibt auch nicht zurück");
        Fassung::pruefe($als('bernd', static fn (int $nutzer): array => $dienst->withdraw($key, $nutzer))['success'], "{$art}: Mitbearbeiter zieht zurück");
        // Nur eingereicht, nichts geschrieben: zählt auch als beteiligt.
        $als('bernd', static fn (int $nutzer): array => $dienst->discard($key, $nutzer));
        $version = $aendere($key, 'clara', 'Von Clara');
        $als('bernd', static fn (int $nutzer): array => $dienst->submit($key, $nutzer, $version));
        Fassung::gleich('draft_forbidden', $freigabe('bernd', $key), "{$art}: eingereicht ohne eigene Änderung");
        Fassung::gleich('Von Clara', $dienst->find($key)?->fields['title'], "{$art}: Fassung unverändert");
    }
    $key = Fassung::beitrag(['author_id' => $autor]);
    $version = $aendere($key, 'autor', 'Vom Autor');
    $als('autor', static fn (int $nutzer): array => $dienst->submit($key, $nutzer, $version));
    Fassung::gleich('draft_forbidden', $als('autor', static fn (int $nutzer): array => $dienst->approve($key, $nutzer, $version))['code'] ?? '', 'Autor ohne Recht am eigenen Beitrag');
    foreach ([ChangeSource::AI, ChangeSource::API, ChangeSource::IMPORT] as $quelle) {
        $antwort = $als('bernd', static fn (int $nutzer): array => ChangeSource::during($quelle, static fn (): array => $dienst->approve($key, $nutzer, $version)));
        Fassung::gleich('draft_forbidden', $antwort['code'] ?? '', $quelle . ' gibt nichts frei');
    }
    Fassung::pruefe($als('redakteur', static fn (int $nutzer): array => $dienst->approve($key, $nutzer, $version))['success'], 'Redaktion mit Recht und unbeteiligt');
});

Fassung::teil('Nur die geprüfte Version', static function () use ($arten, $aendere, $als, $dienst): void {
    foreach ($arten as $art => $typ) {
        $key = Fassung::inhalt($art);
        $gesehen = $aendere($key, 'clara', 'Geprüfter Titel');
        $als('clara', static fn (int $nutzer): array => $dienst->submit($key, $nutzer, $gesehen));
        $neu = $aendere($key, 'clara', 'Nachträglich geändert', true);
        Fassung::gleich('pending', $dienst->find($key)?->status, "{$art}: automatisches Speichern lässt die Einreichung stehen");
        $antwort = $als('bernd', static fn (int $nutzer): array => $dienst->approve($key, $nutzer, $gesehen));
        Fassung::pruefe(!$antwort['success'] && Fassung::zeile($key)['title'] !== 'Nachträglich geändert' && $dienst->find($key)?->status === 'pending', "{$art}: alte Version wird nicht freigegeben", $antwort);
        Fassung::pruefe($als('bernd', static fn (int $nutzer): array => $dienst->approve($key, $nutzer, $neu))['success'], "{$art}: die neue nach erneutem Ansehen schon");
    }
});

Fassung::teil('Zähler und Verlauf je Typ und Sprache', static function () use ($db, $aendere, $als, $dienst, $ablauf): void {
    $db->execute('DELETE FROM cms_content_drafts');
    $typen = ContentTypeRepository::getInstance();
    $typen->save(0, ['label' => 'Termine', 'singular' => 'Termin', 'key' => 'termin', 'route_prefix' => 'termine', 'content' => '1', 'is_active' => '1']);
    $notiz = Fassung::eintrag();
    $termin = Fassung::eintrag(['content_type_id' => $typen->byKey('termin')->id]);
    $franz = Fassung::uebersetzung('content_entry', 'fr');
    $deutsch = new DraftKey('content_entry', $franz->id);
    foreach ([$notiz, $termin, $franz, $deutsch] as $key) {
        $version = $aendere($key, 'clara', 'Wartet');
        $als('clara', static fn (int $nutzer): array => $dienst->submit($key, $nutzer, $version, 'Für ' . $key->type . $key->locale));
    }
    $bernd = Fassung::als('bernd');
    Fassung::gleich([3, 1, 4], [$ablauf->pendingCount($bernd, null, 'notiz'), $ablauf->pendingCount($bernd, null, 'termin'), $ablauf->pendingCount($bernd)], 'Zähler: Notizen mit der französischen, Termine getrennt');
    Fassung::gleich(0, $ablauf->pendingCount(Fassung::als('clara')), 'wer beteiligt ist, bekommt nichts zu prüfen angezeigt');
    $liste = array_map(static fn (array $eintrag): string => $eintrag['type'] . ':' . $eintrag['id'] . ':' . ($eintrag['locale'] ?? '') . ':' . (empty($eintrag['draft']) ? 'nein' : 'ja'), $ablauf->pendingItems(20, Fassung::als('bernd')));
    sort($liste);
    $soll = ["notiz:{$notiz->id}::ja", "notiz:{$deutsch->id}::ja", "notiz:{$franz->id}:fr:ja", "termin:{$termin->id}::ja"];
    sort($soll);
    Fassung::gleich($soll, $liste, 'Liste der wartenden Änderungen');
    $kommentare = static fn (DraftKey $key): array => array_values(array_filter(array_column($ablauf->history('notiz', $key->id, 50, $key->locale), 'comment')));
    Fassung::gleich([['Für content_entry'], ['Für content_entryfr']], [$kommentare($deutsch), $kommentare($franz)], 'Verlauf je Sprache');
    $als('bernd', static fn (int $nutzer): array => $dienst->approve($franz, $nutzer, $dienst->find($franz)->version));
    Fassung::gleich(['pending', null, 2], [$dienst->find($deutsch)?->status, $dienst->find($franz), $ablauf->pendingCount($bernd, null, 'notiz')], 'freigegeben ist nur die französische');
});

// Die Übersicht der Übersetzungen öffnet nur die Administration; hier zählt das Recht je Schritt.
Fassung::teil('Ohne Freigaberecht einreichen', static function () use ($arten, $als, $dienst): void {
    $darf = static fn (string $recht): bool => !str_ends_with($recht, '.publish');
    foreach (array_keys($arten) as $art) {
        $key = Fassung::inhalt($art);
        $vorher = Fassung::zeile($key);
        $autor = Fassung::als('autor');
        $version = (string) $dienst->save($key, ['title' => 'Text ohne Freigaberecht'], $autor, 'de', Fassung::version($key), can: $darf)['version'];
        $antwort = $dienst->submit($key, $autor, $version, '', $darf);
        Fassung::pruefe($antwort['success'] && $dienst->find($key)?->status === 'pending', "{$art}: eingereicht", $antwort);
        Fassung::pruefe(!$dienst->approve($key, $autor, $version, '', $darf)['success'] && Fassung::zeile($key) === $vorher, "{$art}: aber nicht selbst freigegeben");
        $antwort = $als('bernd', static fn (int $nutzer): array => $dienst->approve($key, $nutzer, $version));
        Fassung::gleich([true, 'Text ohne Freigaberecht'], [$antwort['success'], Fassung::zeile($key)['title']], "{$art}: eine andere Person gibt frei");
    }
});

Fassung::teil('Wissensdatenbank und Downloads ohne Freigabe', static function () use ($db, $aendere, $als, $dienst): void {
    foreach (['kb_entry', 'kb_entry/fr', 'download/fr'] as $art) {
        $key = Fassung::inhalt($art);
        $version = $aendere($key, 'clara', 'Ohne Prüfung');
        foreach (['submit' => [$version], 'approve' => [$version], 'returnToAuthor' => ['Nein'], 'withdraw' => []] as $schritt => $weiter) {
            $antwort = $als('bernd', static fn (int $nutzer): array => $dienst->{$schritt}($key, $nutzer, ...$weiter));
            Fassung::pruefe(!$antwort['success'] && $dienst->find($key)?->status === 'draft', "{$art}: kein {$schritt}", $antwort);
        }
        Fassung::gleich(null, (new DraftEditor())->state($key, Fassung::als('bernd'))['review'], "{$art}: Editor zeigt keine Freigabe");
        $antwort = (new DraftEditor())->preview($key, 'de', Fassung::als('bernd'));
        Fassung::pruefe(!$antwort['success'] && !isset($antwort['url']), "{$art}: keine Vorschau", $antwort);
        $vorher = (int) $db->get_var("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'content.draft_published'");
        Fassung::pruefe($als('clara', static fn (int $nutzer): array => $dienst->publish($key, $nutzer, $version))['success'] && Fassung::zeile($key)['title'] === 'Ohne Prüfung', "{$art}: veröffentlicht");
        Fassung::gleich($vorher + 1, (int) $db->get_var("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'content.draft_published'"), "{$art}: im Protokoll");
    }
});

Fassung::teil('Verborgene eigene Felder', static function () use ($db, $als, $dienst): void {
    $db->execute("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json, settings_json) VALUES (1001, 'Intern', 'intern', '[\"post\"]', '{\"locations\":{\"roles\":[\"admin\"]}}')");
    $db->execute("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1001, 'Gehalt', 'gehalt', 'text')");
    CustomFieldDefinitionRepository::getInstance()->forget();
    $key = Fassung::beitrag(['custom_fields_json' => '{"v":1,"fields":{"gehalt":"geheim-1"}}']);
    $als('clara', static fn (int $nutzer): array => $dienst->save($key, ['title' => 'Mit internem Feld', 'custom_fields_present' => '1', 'custom_fields' => ['gehalt' => 'geheim-2']], $nutzer, 'de', Fassung::version($key)));
    $version = (string) $dienst->find($key)->version;
    $als('clara', static fn (int $nutzer): array => $dienst->submit($key, $nutzer, $version));
    $redakteur = Fassung::als('redakteur');
    $vergleich = (new DraftEditor())->compare($key, $redakteur);
    $sichtbar = (string) json_encode([array_diff_key((new DraftEditor())->state($key, $redakteur), ['fields' => 1]), $vergleich], JSON_UNESCAPED_UNICODE);
    Fassung::pruefe(!str_contains($sichtbar, 'geheim') && !str_contains($sichtbar, 'Gehalt'), 'Vergleich nennt weder Wert noch Feld', $sichtbar);
    Fassung::pruefe(str_contains($sichtbar, 'Weitere Felder geändert'), 'aber dass es weitere Änderungen gibt', $sichtbar);
    $antwort = $dienst->approve($key, $redakteur, $version);
    Fassung::pruefe($antwort['success'] && str_contains((string) Fassung::zeile($key)['custom_fields_json'], 'geheim-2'), 'freigegeben wird die ganze Fassung', $antwort);
    $db->execute('DELETE FROM cms_custom_fields WHERE group_id = 1001');
    $db->execute('DELETE FROM cms_custom_field_groups WHERE id = 1001');
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
