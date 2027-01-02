<?php
/** Teil von content-access-admin, läuft in der Testinstallation: Wege neben dem Editor, auf denen ein Inhalt offener werden kann. */

declare(strict_types=1);

use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Exchange\ContentRowExchangeProvider;
use CMS\Services\ContentTypes\ImportContext;

require_once dirname(__DIR__) . '/content-drafts/helfer.php';

$db = Fassung::db();
$stufen = ZUGRIFF_FREIGABE === 'stufen';
$db->execute("INSERT INTO cms_access_rules (name, created_at, updated_at) VALUES ('Nur Rolle', NOW(), NOW())");
$regel = (int) $db->lastInsertId();
$db->execute("INSERT INTO cms_access_rule_conditions (rule_id, kind, value) VALUES ({$regel}, 'role', 'editor')");
$kategorie = static function (string $name, ?int $regel) use ($db): int {
    $db->execute('INSERT INTO cms_post_categories (name, slug, access_rule_id) VALUES (?, ?, ?)', [$name, strtolower($name) . '-' . bin2hex(random_bytes(3)), $regel]);

    return (int) $db->lastInsertId();
};
$zu = $kategorie('Zu', $regel);
$auf = $kategorie('Auf', null);
RuleFlags::recount($db);
$admin = (int) $db->get_var("SELECT id FROM cms_users WHERE username = 'admin'");
$neu = static fn (string $art, int $kategorie, array $anders = []): DraftKey => Fassung::{$art === 'post' ? 'beitrag' : 'seite'}($anders + ['category_id' => $kategorie, 'author_id' => $admin, 'slug' => 'z-' . bin2hex(random_bytes(5)), 'slug_en' => null, 'content_en' => null, 'title_en' => null]);
$stand = static fn (DraftKey $key): int => (int) Fassung::zeile($key)['category_id'];
// Konto => darf fremde veröffentlichte Inhalte lockern
$konten = ['simon' => false, 'petra' => !$stufen, 'vera' => true];
$drafts = ContentDraftService::getInstance();

foreach (['post', 'page'] as $art) {
    $modul = $art === 'post' ? new PostsModule() : new PagesModule();
    foreach ($konten as $konto => $darf) {
        Fassung::teil("{$art}, {$konto}", static function () use ($art, $konto, $darf, $neu, $stand, $zu, $auf, $regel, $drafts, $stufen, $modul, $admin): void {
            // Arbeitsfassung mit anderer Kategorie: Speichern geht, das Veröffentlichen prüft.
            $key = $neu($art, $zu);
            $nutzer = Fassung::als($konto);
            $gespeichert = $drafts->save($key, ['category_id' => $auf, 'title' => 'Neuer Titel'], $nutzer);
            Fassung::pruefe($gespeichert['success'] && $stand($key) === $zu, 'Arbeitsfassung mit offener Kategorie gespeichert, Inhalt bleibt gesperrt', $gespeichert);
            $antwort = $drafts->publish($key, $nutzer, (string) $gespeichert['version']);
            if (!$stufen && $konto !== 'simon') {
                Fassung::gleich([$darf, $darf ? $auf : $zu], [$antwort['success'], $stand($key)], 'veröffentlichen prüft den Kategoriewechsel');
            } else {
                Fassung::gleich($zu, $stand($key), 'ohne Recht oder Freigabe nicht veröffentlicht');
            }
            // Dieselbe Arbeitsfassung ohne Wechsel bleibt möglich.
            $key = $neu($art, $zu);
            $gespeichert = $drafts->save($key, ['title' => 'Nur der Titel'], $nutzer);
            $antwort = $drafts->publish($key, $nutzer, (string) $gespeichert['version']);
            Fassung::gleich(!$stufen && $konto !== 'simon', $antwort['success'], 'ohne Kategoriewechsel wie bisher');

            // Paket: Was das Konto einzeln nicht darf, darf es auch dort nicht.
            $key = $neu($art, $zu);
            $drafts->save($key, ['category_id' => $auf], Fassung::als('admin'));
            $nutzer = Fassung::als($konto);
            $abgelehnt = $drafts->releaseRefusal($key, $nutzer);
            if ($konto !== 'simon') {
                Fassung::gleich(!$darf, $abgelehnt !== null, 'Paket: veröffentlichen');
                if (!$darf) {
                    Fassung::gleich('access_loosening', $abgelehnt['code'] ?? '', 'Paket: nennt den Grund');
                }
            }
            $zurueck = $drafts->revertRefusal($neu($art, $zu), ['category_id' => $auf], $nutzer);
            Fassung::gleich(!$darf, $zurueck !== null, 'Paket: Rücknahme auf eine offene Kategorie');

            // Sammelaktionen.
            $ids = [$neu($art, $zu, ['status' => 'draft'])->id, $neu($art, $auf, ['status' => 'draft'])->id];
            $antwort = $modul->bulkAction('set_category', $ids, ['bulk_category_ids' => [$auf], 'bulk_category_id' => $auf]);
            Fassung::gleich([$darf ? $auf : $zu, $auf], array_map(static fn (int $id): int => $stand(new DraftKey($art, $id)), $ids), 'Sammelaktion Kategorie');
            Fassung::gleich(!$darf, str_contains((string) json_encode($antwort, JSON_UNESCAPED_UNICODE), 'blieb unverändert: Mehr Personen hätten ihn lesen können'), 'Sammelaktion Kategorie nennt das Übersprungene');
            $ids = [$neu($art, $zu)->id, $neu($art, $auf)->id];
            $modul->bulkAction('set_access', $ids, ['access_rule' => '0']);
            $regeln = array_map(static fn (int $id): mixed => Fassung::zeile(new DraftKey($art, $id))['access_rule_id'], $ids);
            Fassung::gleich([$darf ? '0' : '', '0'], array_map(strval(...), $regeln), 'Sammelaktion Zugriff: öffentlich');
            $antwort = $modul->bulkAction('set_access', $ids, ['access_rule' => (string) $regel]);
            Fassung::gleich([(string) $regel, (string) $regel], array_map(static fn (int $id): string => (string) Fassung::zeile(new DraftKey($art, $id))['access_rule_id'], $ids), 'Sammelaktion Zugriff: verschärfen geht');

            // Austauschpaket (T461-86). Mit Freigabestufen ändert ein Import veröffentlichte Inhalte ohnehin nicht.
            $key = $neu($art, $zu, $stufen ? ['status' => 'draft'] : []);
            $satz = ['title' => 'Aus dem Paket', 'category_id' => 777, 'category_ids' => [777], 'id' => 9000 + $key->id] + Fassung::zeile($key);
            $kontext = new ImportContext('overwrite', $nutzer, authorMap: [$admin => $admin]);
            $kontext->map('category', 777, $auf);
            $ergebnis = (new ContentRowExchangeProvider($art))->import($satz, $kontext);
            Fassung::gleich($darf ? $auf : $zu, $stand($key), 'Import überschreibt die Kategorie nur mit dem Recht');
            Fassung::gleich(!$darf, $ergebnis->status === CMS\Services\ContentTypes\ImportResult::FAILED, 'Import meldet die Ablehnung: ' . json_encode(get_object_vars($ergebnis), JSON_UNESCAPED_UNICODE));
        });
    }
}

Fassung::teil('Seite', static function () use ($neu, $auf, $regel, $drafts, $stufen, $db): void {
    $key = $neu('page', $auf);
    AccessRuleRepository::getInstance()->assign('page', [$key->id], $regel, 1);
    $nutzer = Fassung::als('simon');
    $gespeichert = $drafts->save($key, ['slug' => 'kontakt'], $nutzer);
    $antwort = CMS\Services\Access\AccessChange::categoryRefusal($nutzer, 'page', $key->id, $auf, 'kontakt');
    Fassung::gleich('access_loosening', $antwort['code'] ?? '', 'Umbenennen in „kontakt“ öffnet die Seite und braucht das Recht');
});

Fassung::teil('Ohne Zugriffsregel', static function () use ($neu, $zu, $auf, $db): void {
    foreach (['access_rule_conditions', 'access_rules', 'posts', 'pages'] as $tabelle) {
        $db->execute("DELETE FROM cms_{$tabelle}");
    }
    $db->execute('UPDATE cms_post_categories SET access_rule_id = NULL');
    RuleFlags::recount($db);
    CMS\Services\OptionStore::getInstance()->flush();
    AccessRuleRepository::flush();
    $key = $neu('post', $zu);
    $nutzer = Fassung::als('simon');
    $zaehler = static fn (): int => (int) Fassung::db()->getPdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
    RuleFlags::hasAccessRules(); // Einstellungen geladen wie in jedem Aufruf
    $vorher = $zaehler();
    CMS\Services\Access\AccessChange::categoryRefusal($nutzer, 'post', $key->id, $auf);
    CMS\Services\Access\AccessChange::heldByCategory($nutzer, 'post', [$key->id], $auf);
    CMS\Services\Access\AccessSummary::listLabels('post', [['id' => 1]]);
    CMS\Services\Access\AccessSummary::filterOptions();
    Fassung::gleich(['', null], [CMS\Services\Access\AccessSummary::listColumn('p', 'post'), CMS\Services\Access\AccessSummary::filterSql('p', 'post', 'rules')], 'keine Spalte, kein Filter');
    Fassung::gleich(0, $zaehler() - $vorher, 'keine Abfrage (T461-61)');
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . '@@';
