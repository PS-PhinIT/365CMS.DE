<?php
/** Teil von approval-stages, läuft im Prozess der Testinstallation: Durchläufe, Entscheidungen, Ausnahmen und Verwaltung der Stufen. */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\Sources\ApprovalOverdueCheck;
use CMS\Services\Content\Approval\ApprovalInbox;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ChangeSource;
use CMS\Services\Content\CollaborationData;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\EditorialCalendarService;
use CMS\Services\Media\MediaReferenceRewriter;
use CMS\Services\RoleReferences;
use CMS\Services\SEOService;

require __DIR__ . '/helfer.php';

$db = Fassung::db();
$runs = ApprovalRunService::getInstance();
$fragen = static function (Closure $arbeit) use ($db): int {
    $stand = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value;
    $davor = $stand();
    $arbeit();

    return $stand() - $davor - 1;
};
$ereignisse = [];
foreach (['cms_content_stage_approved', 'cms_content_approval_restarted', 'cms_content_submitted', 'cms_content_approved', 'cms_content_returned'] as $hook) {
    Hooks::addAction($hook, static function (mixed ...$werte) use (&$ereignisse, $hook): void {
        $ereignisse[] = [substr($hook, 12), $werte[0], $werte[1]];
    }, 10, 4);
}
$post = static fn (string $konto): int => (int) $db->get_var('SELECT COUNT(*) FROM cms_notifications n JOIN cms_users u ON u.id = n.user_id WHERE u.username = ?', [$konto]);

Fassung::teil('T451-27 Ohne Stufen', static function () use ($db, $runs, $fragen): void {
    $key = Fassung::inhalt('post', ['status' => 'pending']);
    $nutzer = Fassung::als('admin');
    $runs->state('post', $key->id, $nutzer);
    Fassung::gleich(0, $fragen(static function () use ($runs, $key, $nutzer): void {
        $runs->afterEdit('post', $key->id, $nutzer);
        $runs->state('post', $key->id, $nutzer);
        $runs->close('post', $key->id, '', ApprovalRunService::WITHDRAWN);
        $runs->backfill();
        $runs->releaseRefusal('post', $key->id);
        PublishGate::instance()->hasStages('post');
        ApprovalStages::of('post');
    }), 'keine zusätzliche Abfrage');
    Fassung::pruefe(ContentWorkflow::instance()->approve('post', $key->id, Fassung::als('bernd'))['success'], 'die einfache Freigabe gilt weiter');
    Fassung::gleich(0, (int) $db->get_var('SELECT COUNT(*) FROM cms_content_approval_runs'), 'es entsteht kein Durchlauf');
});

Fassung::teil('Einrichtung', static function () use ($db): void {
    $fehler = static fn (array $stufen, string $typ = 'post'): string => (string) (ApprovalStages::save($typ, $stufen, 1)['error'] ?? '');
    Fassung::pruefe($fehler(Stufen::EINE, 'gibtesnicht') !== '', 'unbekannter Typ');
    Fassung::pruefe(str_contains($fehler([['name' => ' ', 'roles' => ['freigabe'], 'min_approvals' => 1]]), 'Namen'), 'Name fehlt');
    Fassung::pruefe(str_contains($fehler([['name' => 'A', 'roles' => [], 'min_approvals' => 1]]), 'Rolle'), 'Rolle fehlt');
    Fassung::pruefe(str_contains($fehler([['name' => 'A', 'roles' => ['erfunden'], 'min_approvals' => 1]]), 'Rolle'), 'unbekannte Rolle');
    Fassung::pruefe(str_contains($fehler([['name' => 'A', 'roles' => ['freigabe'], 'min_approvals' => 6]]), '5'), 'zu viele Freigaben');
    Fassung::pruefe($fehler(array_fill(0, 6, Stufen::EINE[0])) !== '', 'sechs Stufen');
    Fassung::gleich([], ApprovalStages::types(), 'nichts davon ist gespeichert');
    Stufen::richteEin([['name' => 'Recht', 'roles' => ['rechtspruefung'], 'min_approvals' => 1], ['name' => 'Viele', 'roles' => ['freigabe'], 'min_approvals' => 5]], 'post');
    $hinweise = ApprovalStages::warnings('post');
    Fassung::pruefe(count($hinweise) === 1 && str_contains($hinweise[0], 'Viele'), 'Warnung, wenn es zu wenige Konten gibt (Admins zählen mit)', $hinweise);
    $db->execute("UPDATE cms_users SET status = 'inactive' WHERE role = 'admin' OR username = 'chefzwei'");
    Stufen::richteEin(Stufen::EINE, 'post');
    $hinweise = ApprovalStages::warnings('post');
    $db->execute("UPDATE cms_users SET status = 'active'");
    Fassung::pruefe(count($hinweise) === 1 && str_contains($hinweise[0], 'nur ein einziges Konto'), 'Warnung bei nur einem möglichen Konto', $hinweise);
    Fassung::gleich(['post'], ApprovalStages::types(), 'die Einstellung nennt den Typ');
    $eintrag = $db->get_row("SELECT * FROM cms_audit_log WHERE action = 'content.approval_stages_changed' ORDER BY id DESC LIMIT 1");
    Fassung::pruefe(str_contains((string) json_encode($eintrag), 'rechtspruefung') && str_contains((string) json_encode($eintrag), 'min_approvals'), 'das Protokoll nennt alte und neue Stufen', $eintrag);
});

/** Ein künftiger Termin an einer Seite stammt aus einem Import; der Editor kennt keinen. Freigeben heißt dort sofort (4.6.1). */
$kuenftig = ['published_at' => date('Y-m-d H:i:s', time() + 5 * 86400), 'expires_at' => date('Y-m-d H:i:s', time() + 2 * 86400)];
$erschienen = static function (DraftKey $key): array {
    $zeile = Fassung::zeile($key);

    return [$zeile['status'], $zeile['published_at'] <= date('Y-m-d H:i:s')];
};
Fassung::teil('Seite mit künftigem Termin, einfache Freigabe', static function () use ($kuenftig, $erschienen): void {
    $key = Fassung::inhalt('page', ['status' => 'pending'] + $kuenftig);
    $antwort = ContentWorkflow::instance()->approve('page', $key->id, Fassung::als('bernd'));
    Fassung::gleich([true, ['published', true]], [$antwort['success'], $erschienen($key)], 'sofort veröffentlicht, auch wenn sie vor dem alten Termin abläuft');
    $key = Fassung::inhalt('page', ['status' => 'pending', 'published_at' => '2026-02-03 04:05:06']);
    ContentWorkflow::instance()->approve('page', $key->id, Fassung::als('bernd'));
    Fassung::gleich('2026-02-03 04:05:06', Fassung::zeile($key)['published_at'], 'ein früherer Termin bleibt');
});
Fassung::teil('Redaktionskalender: Seite mit künftigem Termin', static function () use ($kuenftig): void {
    $key = Fassung::inhalt('page', ['status' => 'published', 'expires_at' => null] + $kuenftig);
    $alt = Fassung::inhalt('page', ['status' => 'published', 'published_at' => date('Y-m-d H:i:s', time() - 3600)]);
    $kalender = EditorialCalendarService::getInstance();
    $antwort = $kalender->getEvents(date('Y-m-d', time() - 86400), date('Y-m-d', time() + 8 * 86400), EditorialCalendarService::normalizeFilters(['published' => '1'], []));
    $art = static fn (int $id): array => array_values(array_map(static fn (array $e): array => [$e['kind'], $e['movable']], array_filter($antwort['events'], static fn (array $e): bool => $e['type'] === 'page' && $e['id'] === $id)));
    Fassung::gleich([['scheduled', false]], $art($key->id), 'geplant statt veröffentlicht, nicht verschiebbar');
    Fassung::gleich([['published', false]], $art($alt->id), 'erschienene Seite bleibt veröffentlicht');
    Fassung::pruefe(in_array(['page', $key->id], array_map(static fn (array $e): array => [$e['type'], (int) $e['id']], $kalender->getUpcoming(Fassung::als('admin'), true)), true), 'steht unter „Demnächst geplant“', $kalender->getUpcoming(Fassung::als('admin'), true));
    $antwort = $kalender->move('page', $key->id, date('Y-m-d', time() + 6 * 86400), false);
    Fassung::gleich([422, $kuenftig['published_at']], [$antwort['status'], Fassung::zeile($key)['published_at']], 'Verschieben abgelehnt, Termin unverändert');
});

Stufen::richteEin(Stufen::DREI);

Fassung::teil('Seite mit künftigem Termin, letzte Freigabestufe', static function () use ($kuenftig, $erschienen): void {
    $key = Stufen::eingereicht('page', 'autor', $kuenftig);
    foreach (['fach', 'fachzwei', 'recht', 'chef'] as $konto) {
        $antwort = Stufen::gibFrei($key, $konto);
        Fassung::pruefe($antwort['success'], "Freigabe {$konto}", $antwort);
    }
    Fassung::gleich(['published', true], $erschienen($key), 'sofort veröffentlicht');
});

foreach (['post', 'page', 'content_entry', 'post/fassung', 'page/fassung', 'content_entry/fassung', 'page/fr', 'post/fr/fassung'] as $fall) {
    Fassung::teil('T451-28 Drei Stufen: ' . $fall, static function () use ($fall, $runs, &$ereignisse): void {
        $art = str_replace('/fassung', '', $fall);
        if (str_ends_with($fall, '/fassung')) {
            $key = Fassung::inhalt($art, str_contains($art, '/') ? [] : ['author_id' => Fassung::als('autor')]);
            $ereignisse = [];
            Stufen::fassung($key, ['title' => 'Neuer Titel']);
        } elseif ($art === 'page/fr') {
            $key = Fassung::uebersetzung('page', 'fr', ['status' => 'draft', 'title' => 'Neuer Titel', 'updated_by' => Fassung::als('autor')]);
            $ereignisse = [];
            $antwort = $runs->submitTranslation('page', $key->id, 'fr', Fassung::als('autor'));
            Fassung::pruefe($antwort['success'], 'eingereicht', $antwort);
        } else {
            $ereignisse = [];
            $key = Stufen::eingereicht($art, 'autor', ['title' => 'Neuer Titel']);
        }
        $offen = static fn (): array => array_map(static fn (array $s): array => [$s['state'], count($s['approvals'])], Stufen::zustand($key, 'fach')['stages']);
        Fassung::gleich([['current', 0], ['open', 0], ['open', 0]], $offen(), 'die erste Stufe läuft');
        Fassung::gleich([false, true, true, false, false], array_map(static fn (string $k): bool => Stufen::zustand($key, $k)['can_approve'], ['autor', 'fach', 'fachzwei', 'recht', 'chef']), 'freigeben darf nur die erste Rolle');
        Fassung::pruefe(!Stufen::gibFrei($key, 'recht')['success'], 'eine spätere Rolle kommt nicht vor');
        Fassung::pruefe(!Stufen::gibFrei($key, 'autor')['success'], 'der Verfasser gibt nicht frei');
        $antwort = Stufen::gibFrei($key, 'fach');
        Fassung::pruefe($antwort['success'] && str_contains($antwort['message'], '1 von 2'), 'die erste von zwei Freigaben zählt', $antwort);
        Fassung::pruefe(!Stufen::gibFrei($key, 'fach')['success'], 'dasselbe Konto zählt nicht zweimal');
        Fassung::gleich([['current', 1], ['open', 0], ['open', 0]], $offen(), 'Zähler steht bei eins');
        $antwort = Stufen::gibFrei($key, 'fachzwei');
        Fassung::pruefe($antwort['success'] && str_contains($antwort['message'], 'Recht'), 'nach der zweiten geht es weiter', $antwort);
        Fassung::pruefe(Stufen::gibFrei($key, 'recht')['success'], 'zweite Stufe');
        Fassung::gleich([['done', 2], ['done', 1], ['current', 0]], $offen(), 'die letzte Stufe läuft');
        Fassung::pruefe(Fassung::zeile($key)['title'] !== 'Neuer Titel' || Fassung::zeile($key)['status'] !== 'published', 'noch nicht veröffentlicht');
        Fassung::pruefe(Stufen::zustand($key, 'chef')['last'], 'die Ansicht weiß, dass die nächste Freigabe veröffentlicht');
        $antwort = Stufen::gibFrei($key, 'chef');
        Fassung::pruefe($antwort['success'] && ($antwort['published'] ?? false), 'die letzte veröffentlicht', $antwort);
        Fassung::gleich(['Neuer Titel', 'published'], [Fassung::zeile($key)['title'], Fassung::zeile($key)['status']], 'der geprüfte Stand ist öffentlich');
        Fassung::gleich(null, Fassung::fassung($key), 'keine Arbeitsfassung bleibt übrig');
        Fassung::gleich(['published', null, 1], [Stufen::durchlauf($key)['status'], Stufen::durchlauf($key)['open_key'], Stufen::durchlaeufe($key)], 'ein Durchlauf, beendet');
        Fassung::gleich(4, count(array_filter(Stufen::verlauf($key), static fn (string $a): bool => $a === 'stage_approved')), 'vier Freigaben im Verlauf');
        Fassung::gleich(4, count(array_filter($ereignisse, static fn (array $e): bool => $e[0] === 'stage_approved')), 'vier Ereignisse für Plugins');
    });
}

Fassung::teil('T451-29 Admin: nur eine Stufe, Rückgabe, Notfall', static function () use ($runs, $db, $post): void {
    Stufen::richteEin([['name' => 'Eins', 'roles' => ['fachpruefung'], 'min_approvals' => 1], ...array_slice(Stufen::DREI, 1)], 'post');
    $key = Stufen::eingereicht('post');
    Fassung::pruefe(Stufen::gibFrei($key, 'admin')['success'], 'Stufe 1 entscheidet auch ein Admin');
    $antwort = Stufen::gibFrei($key, 'admin');
    Fassung::pruefe(!$antwort['success'] && str_contains($antwort['error'], 'nur einmal'), 'Stufe 2 nicht dasselbe Konto', $antwort);
    $sicht = Stufen::zustand($key, 'admin');
    Fassung::gleich([false, true, true], [$sicht['can_approve'], $sicht['can_return'], $sicht['can_emergency']], 'Rückgabe und Notfall bleiben');
    $admin = Fassung::als('admin');
    Fassung::pruefe(!$runs->returnToAuthor('post', $key->id, $admin, '  ')['success'], 'Rückgabe ohne Grund abgelehnt');
    Fassung::pruefe($runs->returnToAuthor('post', $key->id, $admin, 'Bitte Quelle ergänzen')['success'] && Fassung::zeile($key)['status'] === 'draft', 'Rückgabe mit Grund');
    Fassung::gleich('returned', Stufen::durchlauf($key)['status'], 'Durchlauf beendet');
    ContentWorkflow::instance()->submit('post', $key->id, Fassung::als('autor'));
    Fassung::gleich('1', (string) Stufen::durchlauf($key)['current_position'], 'neu eingereicht beginnt es bei Stufe 1');

    $stand = $runs->version('post', $key->id);
    Fassung::pruefe(!$runs->emergency('post', $key->id, Fassung::als('chef'), $stand, 'Dringende Korrektur nötig')['success'], 'Notfall nur für Admins');
    Fassung::pruefe(!Stufen::zustand($key, 'chef')['can_emergency'], 'andere sehen ihn nicht');
    $admin = Fassung::als('admin');
    Fassung::pruefe(str_contains($runs->emergency('post', $key->id, $admin, $stand, 'kurz')['error'], '10'), 'Begründung zu kurz');
    Fassung::pruefe(!$runs->emergency('post', $key->id, $admin, '', 'Dringende Korrektur nötig')['success'], 'ohne gesehenen Stand abgelehnt');
    $davor = [$post('autor'), $post('bernd')];
    $antwort = $runs->emergency('post', $key->id, $admin, $stand, 'Dringende Korrektur nötig');
    Fassung::pruefe($antwort['success'] && Fassung::zeile($key)['status'] === 'published', 'Notfall veröffentlicht', $antwort);
    Fassung::gleich([true, true], [$post('autor') > $davor[0], $post('bernd') > $davor[1]], 'Verfasser und andere Admins erfahren davon');
    Fassung::gleich('1', (string) Stufen::durchlauf($key)['is_emergency'], 'der Durchlauf ist gekennzeichnet');
    Fassung::pruefe(str_contains((string) json_encode($db->get_row("SELECT * FROM cms_audit_log WHERE action LIKE '%emergency%' ORDER BY id DESC LIMIT 1"), JSON_UNESCAPED_UNICODE), 'Dringende Korrektur'), 'das Protokoll nennt die Begründung');
    Fassung::pruefe(in_array('approval_emergency', Stufen::verlauf($key), true), 'auch der Verlauf');
    Stufen::richteEin(Stufen::DREI, 'post');
});

// Jede Spalte steht in einer der beiden Listen: Eine neue verlangt eine Entscheidung. `access_rule_id` (v37, 4.6.1) hat ein eigenes Recht zum
// Lockern und gehört deshalb nicht zum freigegebenen Stand;
// die Zeitangabe dazu (v38, 4.6.2) ebenso.
$zaehlt = [
    'post' => ['posts', 'title title_en slug slug_en content content_en excerpt excerpt_en featured_image author_display_name author_display_url post_meta_json category_id meta_title meta_description published_at content_updated_at expires_at',
        'author_id views allow_comments created_at updated_at planned_at review_due_at expiry_notified_at review_notified_at previous_status trash_slug trash_slug_en trashed_at trashed_by access_rule_id access_after_days access_for_days', 'post_template tags custom_fields_json'],
    'page' => ['pages', 'title title_en slug slug_en content content_en hide_title show_title_toc featured_image page_meta_json category_id meta_title meta_description published_at content_updated_at expires_at',
        'author_id excerpt created_at updated_at planned_at review_due_at expiry_notified_at review_notified_at previous_status trash_slug trash_slug_en trashed_at trashed_by access_rule_id access_after_days access_for_days', 'page_template custom_fields_json'],
    'content_entry' => ['content_entries', 'title title_en slug slug_en content content_en excerpt excerpt_en featured_image published_at',
        'author_id content_type_id created_at updated_at previous_status trash_slug trash_slug_en trashed_at trashed_by access_rule_id access_after_days access_for_days', 'custom_fields_json'],
];
foreach ($zaehlt as $art => [$tabelle, $ja, $nein, $formular]) {
    Fassung::teil('T451-30 Was die Freigabe neu beginnt: ' . $art, static function () use ($art, $tabelle, $ja, $nein, $formular, $db, $runs): void {
        $key = Stufen::eingereicht($art);
        $typ = Stufen::typ($key);
        $stand = $runs->version($typ, $key->id);
        $spalten = [];
        foreach ($db->get_results("SHOW COLUMNS FROM cms_{$tabelle}") as $spalte) {
            if (preg_match('/(?:VIRTUAL|STORED|PERSISTENT) GENERATED/', (string) $spalte->Extra) !== 1 && !in_array($spalte->Field, ['id', 'status'], true)) {
                $spalten[$spalte->Field] = (string) $spalte->Type;
            }
        }
        $listen = explode(' ', "{$ja} {$nein} {$formular}");
        Fassung::gleich([[], []], [array_values(array_diff(array_keys($spalten), $listen)), array_values(array_diff($listen, array_keys($spalten)))], 'jede Spalte ist eingeordnet');
        foreach (['ja' => $ja, 'nein' => $nein] as $soll => $liste) {
            foreach (explode(' ', $liste) as $feld) {
                $alt = Fassung::zeile($key)[$feld];
                $art2 = $spalten[$feld] ?? '';
                $neu = match (true) {
                    $feld === 'content_type_id' => $alt,
                    preg_match('/datetime|timestamp/', $art2) === 1 => '2031-01-02 03:04:05',
                    str_contains($art2, 'int') => (int) $alt === 1 ? 2 : 1,
                    str_ends_with($feld, '_json') => '{"x":"1"}',
                    str_starts_with($feld, 'content') => Fassung::text('Ganz anders'),
                    default => 'anders',
                };
                if ($feld === 'hide_title' || $feld === 'show_title_toc') {
                    $neu = 1 - (int) $alt;
                }
                $db->execute("UPDATE cms_{$tabelle} SET {$feld} = ? WHERE id = ?", [$neu, $key->id]);
                Fassung::gleich($soll === 'ja', $runs->version($typ, $key->id) !== $stand, "{$feld} " . ($soll === 'ja' ? 'zählt' : 'zählt nicht'));
                $db->execute("UPDATE cms_{$tabelle} SET {$feld} = ? WHERE id = ?", [$alt, $key->id]);
            }
        }
        Fassung::gleich($stand, $runs->version($typ, $key->id), 'danach gilt wieder der alte Stand');
        $db->execute("UPDATE cms_{$tabelle} SET content = ? WHERE id = ?", [Fassung::neuGespeichert(Fassung::zeile($key)['content']), $key->id]);
        Fassung::gleich($stand, $runs->version($typ, $key->id), 'neue Block-Kennungen zählen nicht');
        if ($art !== 'content_entry') {
            EditorialCalendarService::getInstance()->savePlannedAt($art, $key->id, '2032-01-01 10:00:00');
            SEOService::getInstance()->saveContentMeta($art, $key->id, ['focus_keyphrase' => 'Neu']);
            Fassung::pruefe($runs->version($typ, $key->id) !== $stand, 'SEO-Angaben zählen, die Planung im Kalender nicht');
        }
    });
}

Fassung::teil('T451-30 Schlagwörter, Vorlage und Termin im Formular', static function () use ($runs, $db): void {
    $key = Stufen::eingereicht('post');
    Stufen::gibFrei($key, 'fach');
    $speichere = static function (array $mehr) use ($key): array {
        $felder = ContentDraftService::getInstance()->providerFor($key)->currentFields($key);

        return (new PostsModule())->save($mehr + ['id' => (string) $key->id, 'editor_locale' => 'de', 'status' => 'pending', 'publish_date' => '2024-02-03', 'publish_time' => '04:05'] + $felder, Fassung::als('autorin'));
    };
    $antwort = $speichere([]);
    Fassung::gleich([true, 1], [$antwort['success'], count(Stufen::zustand($key, 'fach')['stages'][0]['approvals'])], 'Speichern ohne Änderung lässt die Freigabe stehen');
    Fassung::pruefe(Stufen::zustand($key, 'autorin')['refusal'] === ApprovalStages::text('refused_role'), 'und macht niemanden zum Bearbeiter');
    $antwort = $speichere(['tags' => 'neues-schlagwort']);
    Fassung::gleich([0, 2, 'superseded'], [count(Stufen::zustand($key, 'fach')['stages'][0]['approvals']), Stufen::durchlaeufe($key), $db->get_var('SELECT MIN(status) FROM cms_content_approval_runs WHERE content_id = ? AND content_type = ? AND open_key IS NULL', [$key->id, 'post'])], 'ein neues Schlagwort beginnt bei Stufe 1');
    Fassung::pruefe(in_array('approval_restarted', Stufen::verlauf($key), true) && in_array('draft_edited', Stufen::verlauf($key), true), 'der Verlauf nennt Bearbeitung und Neubeginn', Stufen::verlauf($key));
});

Fassung::teil('S451-08 Entscheidung über einen alten Stand', static function () use ($runs, $db): void {
    $key = Stufen::eingereicht('page');
    $alt = $runs->version('page', $key->id);
    Fassung::pruefe(Stufen::gibFrei($key, 'fach', $alt)['success'], 'erste Freigabe');
    // Am Dienst vorbei geändert, etwa von einem Plugin: Auch das fällt bei der Entscheidung auf.
    $db->execute("UPDATE cms_pages SET title = 'Untergeschoben' WHERE id = ?", [$key->id]);
    $antwort = Stufen::gibFrei($key, 'fachzwei', $alt);
    Fassung::pruefe(!$antwort['success'] && $antwort['error'] === 'Der Inhalt wurde nach der Prüfung geändert. Die Freigabe beginnt wieder bei Stufe 1.', 'abgelehnt mit dem vereinbarten Satz', $antwort);
    Fassung::gleich([0, 'pending'], [count(Stufen::zustand($key, 'fach')['stages'][0]['approvals']), Fassung::zeile($key)['status']], 'keine alte Freigabe zählt weiter');
    Fassung::pruefe(!Stufen::gibFrei($key, 'fach', '')['success'] && !Stufen::gibFrei($key, 'fach', str_repeat('a', 32))['success'], 'ohne oder mit erfundenem Stand abgelehnt');
});

Fassung::teil('T451-31 Wer mitgeschrieben hat, gibt nicht frei', static function () use ($runs): void {
    $key = Fassung::inhalt('post', ['status' => 'draft', 'author_id' => Fassung::als('autor')]);
    $felder = ContentDraftService::getInstance()->providerFor($key)->currentFields($key);
    $antwort = (new PostsModule())->autosave(['title' => 'Automatisch', 'id' => (string) $key->id, 'editor_locale' => 'de', 'status' => 'draft'] + $felder, Fassung::als('fach'));
    Fassung::pruefe($antwort['success'] && Fassung::zeile($key)['title'] === 'Automatisch', 'nur automatisch gespeichert', $antwort);
    Fassung::als('recht');
    SEOService::getInstance()->saveContentMeta('post', $key->id, ['focus_keyphrase' => 'Neu']);
    $antwort = (new PostsModule())->bulkAction('set_author_display_name', [$key->id], ['bulk_author_display_name' => 'Redaktion']);
    ContentWorkflow::instance()->submit('post', $key->id, Fassung::als('autor'));
    foreach (['fach' => 'Autospeichern', 'recht' => 'SEO-Angaben'] as $konto => $weg) {
        Fassung::gleich(ApprovalStages::text('refused_involved'), Stufen::zustand($key, $konto)['refusal'], "{$weg}: das Konto darf nicht freigeben");
        Fassung::pruefe(!Stufen::gibFrei($key, $konto)['success'], "{$weg}: auch nicht mit einer selbst gebauten Anfrage");
    }
    Fassung::pruefe(Stufen::gibFrei($key, 'fachzwei')['success'], 'wer nichts geändert hat, schon');
    Fassung::pruefe(Stufen::zustand($key, 'admin')['stuck'] === false, 'ein Admin kann einspringen');
    // Arbeitsfassung: Jeder, der darin gespeichert hat, ist beteiligt.
    $seite = Fassung::inhalt('page');
    ContentDraftService::getInstance()->save($seite, ['title' => 'Von Fach'], Fassung::als('fach'));
    Stufen::fassung($seite, ['meta_title' => 'Von Autor']);
    Fassung::pruefe(!Stufen::gibFrei($seite, 'fach')['success'] && Stufen::gibFrei($seite, 'fachzwei')['success'], 'dasselbe in der Arbeitsfassung');
});

Fassung::teil('T451-32 Deutsch und Französisch getrennt', static function () use ($runs): void {
    $seite = Fassung::inhalt('page', ['author_id' => Fassung::als('autor')]);
    $fr = Fassung::uebersetzung('page', 'fr', [], $seite->id);
    Stufen::fassung($seite, ['title' => 'Deutsch neu'], 'autor');
    Stufen::fassung($fr, ['title' => 'Français neuf'], 'autorin');
    Fassung::pruefe(Stufen::gibFrei($seite, 'fach')['success'], 'deutsche Freigabe');
    Fassung::gleich([1, 0], [count(Stufen::zustand($seite, 'fach')['stages'][0]['approvals']), count(Stufen::zustand($fr, 'fach')['stages'][0]['approvals'])], 'zählt nur für Deutsch');
    Fassung::gleich([Fassung::als('autor'), Fassung::als('autorin')], [Stufen::zustand($seite, 'chef')['submitted_by'], Stufen::zustand($fr, 'chef')['submitted_by']], 'je eigene Einreichende');
    foreach (['fach', 'fachzwei', 'recht', 'chef'] as $konto) {
        $antwort = Stufen::gibFrei($fr, $konto);
    }
    Fassung::gleich(['Français neuf', false], [Fassung::zeile($fr)['title'], Fassung::zeile($seite)['title'] === 'Deutsch neu'], 'Französisch erscheint, Deutsch wartet weiter');
    Fassung::pruefe(Stufen::zustand($seite, 'fach') !== null, 'der deutsche Durchlauf läuft weiter');
});

Fassung::teil('T451-33 Umgewandelte Bilder zwischen zwei Stufen', static function () use ($runs, $db): void {
    Fassung::datei('stufen/foto.png');
    foreach (['Entwurf', 'Arbeitsfassung'] as $fall) {
        $inhalt = Fassung::bild('/uploads/stufen/foto.png');
        $key = $fall === 'Entwurf' ? Stufen::eingereicht('post', 'autor', ['content' => $inhalt]) : Stufen::fassung(Fassung::inhalt('post'), ['content' => $inhalt]);
        Stufen::gibFrei($key, 'fach');
        $davor = $runs->version('post', $key->id);
        $umsteller = new MediaReferenceRewriter($db);
        $umsteller->rewrite('stufen/foto.png', 'stufen/foto.webp', $umsteller->buildIndex()['rows']['foto.png'] ?? []);
        $text = $fall === 'Entwurf' ? Fassung::zeile($key)['content'] : (string) Fassung::fassung($key)['fields_json'];
        Fassung::pruefe(str_contains($text, 'foto.webp') && $runs->version('post', $key->id) !== $davor, "{$fall}: der Pfad ist umgestellt", $text);
        Fassung::gleich([1, 1], [count(Stufen::zustand($key, 'fach')['stages'][0]['approvals']), Stufen::durchlaeufe($key)], "{$fall}: der Durchlauf läuft weiter");
        $antwort = Stufen::gibFrei($key, 'fachzwei');
        Fassung::pruefe($antwort['success'], "{$fall}: die zweite Freigabe zählt dazu", $antwort);
        // Was schon vor der Umstellung nicht mehr der geprüfte Stand war, wird durch sie nicht wieder gültig.
        if ($fall === 'Entwurf') {
            $db->execute("UPDATE cms_posts SET title = 'Untergeschoben', content = ? WHERE id = ?", [$inhalt, $key->id]);
            $umsteller->rewrite('stufen/foto.png', 'stufen/foto.webp', $umsteller->buildIndex()['rows']['foto.png'] ?? []);
            Fassung::gleich(0, count(Stufen::zustand($key, 'recht')['stages'][0]['approvals']), 'eine fremde Änderung bleibt ein Neubeginn');
        }
    }
});

Fassung::teil('T451-34 Rollen', static function () use ($runs, $db): void {
    $key = Stufen::eingereicht('post');
    $wartet = Stufen::eingereicht('page');
    $db->execute("UPDATE cms_content_approval_runs SET status = 'approved' WHERE content_type = 'page' AND content_id = ? AND open_key IS NOT NULL", [$wartet->id]);
    $db->execute("UPDATE cms_users SET role = 'fachteam' WHERE role = 'fachpruefung'");
    $db->execute("UPDATE cms_role_permissions SET role = 'fachteam' WHERE role = 'fachpruefung'");
    cms_load_role_capabilities('fachteam', true);
    RoleReferences::replace('fachpruefung', 'fachteam');
    RoleReferences::flush();
    Fassung::gleich(['fachteam'], ApprovalStages::of('post')[0]['roles'], 'umbenannt in den Stufen');
    Fassung::pruefe(Stufen::gibFrei($key, 'fach')['success'], 'und im laufenden Durchlauf');
    Fassung::pruefe(str_contains(Stufen::durchlauf($wartet)['stages_json'], 'fachteam'), 'auch in einem freigegebenen, der noch auf das Veröffentlichen wartet');
    $db->execute("UPDATE cms_users SET role = 'editor' WHERE username = 'fachzwei'");
    Fassung::pruefe(!Stufen::gibFrei($key, 'fachzwei')['success'], 'wer die Rolle verloren hat, entscheidet nicht mehr');
    $db->execute("UPDATE cms_users SET role = 'fachteam', status = 'inactive' WHERE username = 'fachzwei'");
    Fassung::pruefe(!Stufen::gibFrei($key, 'fachzwei')['success'], 'ein gesperrtes Konto auch nicht');
    $db->execute("UPDATE cms_users SET status = 'active' WHERE username = 'fachzwei'");
    RoleReferences::replace('fachteam', '');
    RoleReferences::flush();
    Fassung::gleich(['admin'], ApprovalStages::of('post')[0]['roles'], 'gelöschte Rolle: die Stufe entscheiden Admins');
    Fassung::pruefe(!Stufen::gibFrei($key, 'fachzwei')['success'] && Stufen::gibFrei($key, 'admin')['success'], 'auch im laufenden Durchlauf');
    $db->execute("UPDATE cms_users SET role = 'fachpruefung' WHERE role = 'fachteam'");
    $db->execute("UPDATE cms_role_permissions SET role = 'fachpruefung' WHERE role = 'fachteam'");
    cms_load_role_capabilities('fachpruefung', true);
    Stufen::richteEin(Stufen::DREI);
});

Fassung::teil('S451-09 Letzte Stufe braucht das Recht zum Veröffentlichen', static function () use ($runs): void {
    Stufen::richteEin([['name' => 'Ohne Recht', 'roles' => ['rechtspruefung', 'freigabe'], 'min_approvals' => 1]], 'page');
    $key = Stufen::eingereicht('page');
    Fassung::gleich([false, true], [Stufen::zustand($key, 'recht')['can_approve'], Stufen::zustand($key, 'chef')['can_approve']], 'nur mit Freigaberecht');
    foreach ([ChangeSource::API, ChangeSource::IMPORT, ChangeSource::AI] as $quelle) {
        $antwort = ChangeSource::during($quelle, static fn (): array => Stufen::gibFrei($key, 'admin'));
        Fassung::pruefe(!$antwort['success'] && Fassung::zeile($key)['status'] === 'pending', "Quelle {$quelle} entscheidet nie", $antwort);
    }
    Stufen::richteEin(Stufen::DREI, 'page');
});

Fassung::teil('Zurückziehen durch Speichern', static function (): void {
    $key = Stufen::eingereicht('post');
    Stufen::gibFrei($key, 'fach');
    $felder = ContentDraftService::getInstance()->providerFor($key)->currentFields($key);
    $antwort = (new PostsModule())->save(['id' => (string) $key->id, 'editor_locale' => 'de', 'status' => 'draft'] + $felder, Fassung::als('autor'));
    Fassung::gleich([true, 'draft', 'withdrawn', null], [$antwort['success'], Fassung::zeile($key)['status'], Stufen::durchlauf($key)['status'], Stufen::durchlauf($key)['open_key']], 'der Durchlauf endet mit „zurückgezogen“');
    $fassung = Stufen::fassung(Fassung::inhalt('page'), ['title' => 'Neu']);
    Fassung::pruefe(ContentDraftService::getInstance()->withdraw($fassung, Fassung::als('autor'))['success'] && Stufen::durchlauf($fassung)['status'] === 'withdrawn', 'ebenso bei der Arbeitsfassung');
});

Fassung::teil('Checkliste und Ablauf', static function () use ($runs, $db): void {
    Stufen::richteEin(Stufen::EINE, 'post');
    $key = Stufen::eingereicht('post', 'autor');
    $db->execute("UPDATE cms_posts SET expires_at = '2024-05-05 10:00:00' WHERE id = ?", [$key->id]);
    $antwort = Stufen::gibFrei($key, 'chef');
    Fassung::pruefe(!$antwort['success'] && Fassung::zeile($key)['status'] === 'pending', 'ein abgelaufener Inhalt erscheint nicht', $antwort);
    Stufen::richteEin(Stufen::DREI, 'post');
});

Fassung::teil('Paket: freigegeben, aber nicht veröffentlicht', static function () use ($runs, $db): void {
    Stufen::richteEin(Stufen::EINE);
    foreach (['post', 'page/fassung'] as $fall) {
        $key = $fall === 'post' ? Stufen::eingereicht('post') : Stufen::fassung(Fassung::inhalt('page'), ['title' => 'Aus dem Paket']);
        $typ = Stufen::typ($key);
        $db->execute("INSERT INTO cms_content_releases (site_id, title, status, created_at, updated_at) VALUES (1, 'Herbst', 'draft', NOW(), NOW())");
        $paket = (int) $db->lastInsertId();
        $db->execute("INSERT INTO cms_content_release_items (release_id, content_type, content_id, locale, open_key) VALUES (?, ?, ?, '', ?)", [$paket, $typ, $key->id, CollaborationData::openKey($typ, $key->id, '')]);
        Fassung::gleich('Herbst', Stufen::zustand($key, 'chef')['release']['title'] ?? null, "{$fall}: die Ansicht nennt das Paket");
        $zeile = Fassung::zeile($key);
        $antwort = Stufen::gibFrei($key, 'chef');
        Fassung::pruefe($antwort['success'] && $antwort['published'] === false && str_contains($antwort['message'], 'Herbst'), "{$fall}: nur freigegeben", $antwort);
        Fassung::gleich([$zeile, true, null], [Fassung::zeile($key), $runs->isApproved($typ, $key->id), $runs->releaseRefusal($typ, $key->id)], "{$fall}: nichts ist veröffentlicht, das Paket darf");
        Fassung::pruefe(!$runs->publishApproved($typ, $key->id, Fassung::als('chef'), $runs->version($typ, $key->id))['success'], "{$fall}: nicht am Paket vorbei");
        $db->execute('UPDATE cms_content_release_items SET open_key = NULL WHERE release_id = ?', [$paket]);
        Fassung::gleich([false, true], [Stufen::zustand($key, 'fach')['can_publish'], Stufen::zustand($key, 'chef')['can_publish']], "{$fall}: aus dem Paket genommen kann es die letzte Stufe veröffentlichen");
        $antwort = $runs->publishApproved($typ, $key->id, Fassung::als('chef'), $runs->version($typ, $key->id));
        Fassung::pruefe($antwort['success'] && Fassung::zeile($key)['status'] === 'published' && Stufen::durchlauf($key)['status'] === 'published', "{$fall}: „Jetzt veröffentlichen“", $antwort);
    }
    Stufen::richteEin(Stufen::DREI);
});

Fassung::teil('T451-43 Abfragen für die Arbeitsseite', static function () use ($runs, $db): void {
    $inbox = new ApprovalInbox();
    $key = Stufen::eingereicht('page', 'autor', ['title' => 'Nur mit Recht']);
    $finde = static fn (array $liste, DraftKey $k): array => array_values(array_filter($liste['items'], static fn (array $e): bool => $e['type'] === Stufen::typ($k) && $e['id'] === $k->id));
    $zahl = static fn (): array => array_map(static fn (string $t): int => (int) $db->get_var("SELECT COUNT(*) FROM cms_{$t}"), ['content_approval_runs', 'content_approvals', 'content_workflow_events', 'notifications', 'audit_log']);
    $davor = $zahl();
    Fassung::gleich([1, 0, 0, 1], array_map(static fn (string $k): int => count($finde($inbox->toReview(Fassung::als($k), 1, 500), $key)), ['fach', 'recht', 'autor', 'admin']), '„Zu prüfen“ zeigt nur, was das Konto jetzt entscheiden darf');
    $eigene = $finde($inbox->submittedBy(Fassung::als('autor'), 1, 500), $key);
    Fassung::gleich(['waiting', 1, 3], [$eigene[0]['state'] ?? '', $eigene[0]['stage']['position'] ?? 0, $eigene[0]['stage']['count'] ?? 0], '„Von mir eingereicht“ nennt den Stand');
    Fassung::pruefe($finde($inbox->submittedBy(Fassung::als('fach'), 1, 500), $key) === [], 'aber nur eigene');
    $seite = $inbox->toReview(Fassung::als('admin'), 99, 2);
    Fassung::pruefe(count($seite['items']) <= 2 && $seite['page'] === $seite['pages'], 'seitenweise, eine zu hohe Seite wird die letzte');
    $zaehler = $inbox->counts(Fassung::als('fach'));
    Fassung::gleich($inbox->toReview(Fassung::als('fach'))['total'], $zaehler['to_review'], 'der Zähler passt zur Liste');
    Stufen::zustand($key, 'fach');
    Fassung::gleich($davor, $zahl(), 'Ansehen schreibt nichts');
    $db->execute("UPDATE cms_role_permissions SET granted = 0 WHERE role = 'editor' AND capability = 'manage_pages'");
    cms_load_role_capabilities('editor', true);
    $eigene = $finde($inbox->submittedBy(Fassung::als('autor'), 1, 500), $key);
    Fassung::gleich([false, '', ''], [$eigene[0]['visible'], $eigene[0]['title'], $eigene[0]['edit_url']], 'ohne Recht weder Titel noch Link');
    $db->execute("UPDATE cms_role_permissions SET granted = 1 WHERE role = 'editor' AND capability = 'manage_pages'");
    cms_load_role_capabilities('editor', true);
});

Fassung::teil('S451-20 Alarm bei überfälligen Stufen', static function () use ($db): void {
    $alarme = AlertService::instance();
    $pruefung = new ApprovalOverdueCheck($db);
    $db->execute("UPDATE cms_content_approval_runs SET stage_since = NOW() WHERE open_key IS NOT NULL");
    Fassung::gleich('resolved', $pruefung->run($alarme)[ApprovalOverdueCheck::KEY], 'nichts überfällig');
    $key = Stufen::eingereicht('page', 'autor', ['title' => 'Wartet lange', 'content' => Fassung::text('Geheimer Text')]);
    $db->execute('UPDATE cms_content_approval_runs SET stage_since = ? WHERE content_id = ? AND content_type = ?', [date('Y-m-d H:i:s', time() - 4 * 86400), $key->id, 'page']);
    Fassung::gleich('raised', $pruefung->run($alarme)[ApprovalOverdueCheck::KEY], 'nach drei Tagen');
    $zeile = (string) json_encode($db->get_row('SELECT * FROM cms_alert_state WHERE alert_key = ?', [ApprovalOverdueCheck::KEY]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    Fassung::pruefe(str_contains($zeile, 'Wartet lange') && str_contains($zeile, (string) $key->id) && str_contains($zeile, '/admin/pages') && !str_contains($zeile, 'Geheimer'), 'nennt Titel, Nummer und Link, keinen Text', $zeile);
    (new PagesModule())->trash($key->id);
    Fassung::gleich('resolved', $pruefung->run($alarme)[ApprovalOverdueCheck::KEY], 'im Papierkorb wartet niemand');
    (new PagesModule())->restore($key->id);
    $db->execute("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('setting_content_approval_overdue_days', '0', 1)");
    CMS\Services\OptionStore::getInstance()->flush();
    Fassung::gleich('skipped', $pruefung->run($alarme)[ApprovalOverdueCheck::KEY], '0 schaltet ab');
    $db->execute("DELETE FROM cms_settings WHERE option_name = 'setting_content_approval_overdue_days'");
    CMS\Services\OptionStore::getInstance()->flush();
});

Fassung::teil('T451-38 Einschalten mit 500 eingereichten Inhalten, Abschalten', static function () use ($db, $runs): void {
    Stufen::richteEin([]);
    Fassung::gleich(0, (int) $db->get_var('SELECT COUNT(*) FROM cms_content_approval_runs WHERE open_key IS NOT NULL'), 'vorher ist nichts offen');
    $db->execute("UPDATE cms_pages SET status = 'draft' WHERE status = 'pending'");
    $db->execute('DELETE FROM cms_content_drafts');
    $autor = Fassung::als('autor');
    $eingaben = $werte = [];
    for ($n = 1; $n <= 500; $n++) {
        $werte[] = '(?, ?, ?, ?, ?)';
        array_push($eingaben, "Menge {$n}", "menge-{$n}", '{}', 'pending', $autor);
    }
    $db->execute('INSERT INTO cms_pages (title, slug, content, status, author_id) VALUES ' . implode(',', $werte), $eingaben);
    $key = new DraftKey('page', (int) $db->get_var("SELECT id FROM cms_pages WHERE slug = 'menge-500'"));
    $start = microtime(true);
    Stufen::richteEin(Stufen::DREI, 'page');
    $offen = static fn (): int => (int) $db->get_var("SELECT COUNT(*) FROM cms_content_approval_runs WHERE content_type = 'page' AND open_key IS NOT NULL");
    Fassung::gleich(ApprovalRunService::BLOCK, $offen(), 'beim Speichern entsteht ein Block');
    $antwort = [Stufen::zustand($key, 'fach'), Stufen::gibFrei($key, 'fach')];
    Fassung::pruefe($antwort[0]['can_approve'] && $antwort[1]['success'], 'auch ohne Durchlauf lässt sich schon entscheiden', $antwort);
    Hooks::doAction('cms_cron_hourly');
    Hooks::doAction('cms_cron_hourly');
    Fassung::gleich([500, 1], [$offen(), Stufen::durchlaeufe($key)], 'der stündliche Lauf ergänzt den Rest, jeden nur einmal');
    Hooks::doAction('cms_cron_hourly');
    Fassung::gleich(500, $offen(), 'danach kommt nichts dazu');
    Fassung::pruefe(microtime(true) - $start < 20, 'in vertretbarer Zeit', (string) (microtime(true) - $start));
    $antwort = Stufen::richteEin([], 'page');
    Fassung::pruefe(str_contains($antwort['message'], '500') && $offen() === 0, 'Abschalten beendet alle', $antwort);
    Fassung::gleich('superseded', Stufen::durchlauf($key)['status'], 'Status der beendeten');
    $eintrag = (string) json_encode($db->get_row("SELECT * FROM cms_audit_log WHERE action = 'content.approval_stages_disabled' ORDER BY id DESC LIMIT 1"), JSON_UNESCAPED_UNICODE);
    Fassung::pruefe(str_contains($eintrag, 'Fachprüfung') || str_contains($eintrag, 'fachpruefung'), 'das Protokoll nennt die alten Stufen', $eintrag);
    Fassung::pruefe(ContentWorkflow::instance()->approve('page', $key->id, Fassung::als('chef'))['success'], 'danach genügt wieder eine Freigabe');
    $db->execute("DELETE FROM cms_pages WHERE slug LIKE 'menge-%'");
});

Fassung::teil('Gelöschter Inhaltstyp', static function () use ($db): void {
    Stufen::richteEin(Stufen::EINE, 'notiz', 'post');
    $rechte = $db->get_results("SELECT * FROM cms_role_permissions WHERE capability LIKE '%\_content\_notiz'");
    Hooks::doAction('cms_content_type_deleted', 'notiz', 1);
    Fassung::gleich([['post'], 0], [ApprovalStages::types(), (int) $db->get_var("SELECT COUNT(*) FROM cms_content_approval_stages WHERE content_type = 'notiz'")], 'verliert seine Stufen');
    foreach ($rechte as $recht) {
        $db->execute('REPLACE INTO cms_role_permissions (role, capability, granted) VALUES (?, ?, ?)', [$recht->role, $recht->capability, $recht->granted]);
    }
    Stufen::richteEin([], 'post');
});

Stufen::ausgabe();
