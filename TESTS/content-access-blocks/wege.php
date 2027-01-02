<?php
/** Teil von content-access-blocks, läuft in der Testinstallation: Blockregeln auf allen Wegen, auf denen ein Text geschrieben wird. */

declare(strict_types=1);

use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Access\BlockRules;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\Exchange\ContentRowExchangeProvider;
use CMS\Services\PostRevisionService;
use CMS\Services\ReusableBlocks\ReusableBlockService;

require_once dirname(__DIR__) . '/content-drafts/helfer.php';

$db = Fassung::db();
$stufen = BLOCK_FREIGABE === 'stufen';
$db->execute("INSERT INTO cms_access_rules (name, created_at, updated_at) VALUES ('Nur Rolle', NOW(), NOW())");
$regel = (int) $db->lastInsertId();
$db->execute("INSERT INTO cms_access_rule_conditions (rule_id, kind, value) VALUES ({$regel}, 'role', 'editor')");
RuleFlags::recount($db);
$tune = ['cmsAccess' => ['rule' => $regel, 'mode' => 'only']];
$text = static fn (bool $mitRegel, string $zusatz = ''): string => (string) json_encode(['time' => 1, 'version' => '2.31.7', 'blocks' => [
    ['id' => 'offen00001', 'type' => 'paragraph', 'data' => ['text' => 'Offener Absatz' . $zusatz]],
    ['id' => 'geheim0001', 'type' => 'paragraph', 'data' => ['text' => 'Geheimer Absatz mit Zahlen']] + ($mitRegel ? ['tunes' => $tune] : []),
]], JSON_UNESCAPED_UNICODE);
$admin = (int) $db->get_var("SELECT id FROM cms_users WHERE username = 'admin'");
$neu = static fn (string $art, array $anders = []): DraftKey => Fassung::inhalt($art, $anders + ['author_id' => $admin, 'slug' => 'z-' . bin2hex(random_bytes(5)), 'slug_en' => null, 'title_en' => null, 'content' => $text(true), 'content_en' => null] + ($art === 'content_entry' ? [] : ['category_id' => null]));
$zahl = static fn (DraftKey $key): int => BlockRules::count((string) Fassung::zeile($key)['content']);
$drafts = ContentDraftService::getInstance();
// Konto => darf fremde veröffentlichte Inhalte lockern
$konten = ['simon' => false, 'petra' => !$stufen, 'vera' => true];

foreach (['post', 'page', 'content_entry'] as $art) {
    foreach ($konten as $konto => $darf) {
        // manage_content_notiz schließt das Veröffentlichen ein.
        $darf = $darf || ($art === 'content_entry' && $konto === 'simon' && !$stufen);
        Fassung::teil("{$art}, {$konto}", static function () use ($art, $konto, $darf, $neu, $text, $zahl, $drafts, $stufen): void {
            // Unveränderte Regel, geänderter Text: nichts hält das Speichern auf.
            $key = $neu($art);
            $nutzer = Fassung::als($konto);
            $antwort = $drafts->save($key, ['content' => $text(true, ' neu')], $nutzer);
            Fassung::pruefe($antwort['success'], 'Arbeitsfassung mit Blockregel gespeichert', $antwort);
            Fassung::gleich(1, BlockRules::count((string) (json_decode((string) Fassung::fassung($key)['fields_json'], true)['content'] ?? '')), 'die Regel steht in der Arbeitsfassung');

            // Lockern: Die Arbeitsfassung darf es enthalten, das Veröffentlichen prüft.
            $key = $neu($art);
            $antwort = $drafts->save($key, ['content' => $text(false)], $nutzer);
            Fassung::pruefe($antwort['success'] && $zahl($key) === 1, 'Lockern in der Arbeitsfassung ändert die Website nicht', $antwort);
            $antwort = $drafts->publish($key, $nutzer, (string) ($antwort['version'] ?? ''));
            if (!$darf) {
                Fassung::gleich([false, 1], [$antwort['success'], $zahl($key)], 'ohne Recht nicht veröffentlicht');
                if (!$stufen && $konto !== 'simon') {
                    Fassung::gleich(AccessChange::CODE_REFUSED, $antwort['code'] ?? '', 'Grund genannt');
                }
            } elseif (!$stufen) {
                Fassung::gleich([true, 0], [$antwort['success'], $zahl($key)], 'mit Recht veröffentlicht');
            }
        });
    }
}

Fassung::teil('Editor direkt', static function () use ($neu, $text, $zahl, $stufen): void {
    $modul = new PostsModule();
    $speichern = static function (DraftKey $key, string $inhalt, int $nutzer) use ($modul): array {
        $zeile = Fassung::zeile($key);

        return $modul->save(['id' => (string) $key->id, 'title' => $zeile['title'], 'slug' => $zeile['slug'], 'status' => $zeile['status'], 'content' => $inhalt, 'published_at' => $zeile['published_at']], $nutzer);
    };
    foreach (['petra' => !$stufen, 'vera' => true] as $konto => $darf) {
        $key = $neu('post');
        $nutzer = Fassung::als($konto);
        $antwort = $speichern($key, $text(false), $nutzer);
        // Mit Freigabestufen schreibt niemand direkt in einen veröffentlichten Beitrag.
        Fassung::gleich($darf && !$stufen ? 0 : 1, $zahl($key), "{$konto}: Regel am veröffentlichten Beitrag entfernen");
        $stufen || Fassung::gleich($darf, empty($antwort['error']), "{$konto}: Antwort passt dazu: " . ($antwort['error'] ?? ''));
    }
    $key = $neu('post', ['status' => 'draft', 'published_at' => null]);
    $nutzer = Fassung::als('petra');
    $speichern($key, $text(false), $nutzer);
    Fassung::gleich(0, $zahl($key), 'im Entwurf entfernt jeder Bearbeiter die Regel');
    $key = $neu('post', ['status' => 'draft', 'published_at' => null]);
    $antwort = $speichern($key, '<p>Offener Absatz</p><p>Geheimer Absatz mit Zahlen</p>', Fassung::als('admin'));
    Fassung::gleich([1, BlockRules::CODE_LOST], [$zahl($key), $antwort['code'] ?? ''], 'ein Wechsel zu HTML verliert die Regel nicht still');
});

Fassung::teil('Versionen', static function () use ($neu, $text, $zahl, $stufen, $db): void {
    $modul = new PostsModule();
    foreach (['petra' => !$stufen, 'vera' => true] as $konto => $darf) {
        $key = $neu('post', ['content' => $text(false)]);
        PostRevisionService::getInstance()->record($key->id, PostRevisionService::TYPE_MANUAL, 1);
        $alt = (int) $db->get_var('SELECT MAX(id) FROM cms_post_revisions WHERE post_id = ?', [$key->id]);
        $db->execute('UPDATE cms_posts SET content = ? WHERE id = ?', [$text(true), $key->id]);
        $antwort = $modul->restorePostRevision($key->id, $alt, Fassung::als($konto));
        if (!$stufen) {
            Fassung::pruefe(!empty($antwort['success']) && str_contains(($antwort['message'] ?? '') . ($antwort['notice'] ?? ''), 'Zugriffsregel'), "{$konto}: Wiederherstellen mit Hinweis auf fehlende Blockregeln", $antwort);
        }
        Fassung::pruefe($darf || $zahl($key) === 1, "{$konto}: ohne Recht bleibt die Regel auf der Website", $antwort);
    }
    // Umgekehrt bringt eine Version ihre Regeln mit.
    $key = $neu('post');
    PostRevisionService::getInstance()->record($key->id, PostRevisionService::TYPE_MANUAL, 1);
    $alt = (int) $db->get_var('SELECT MAX(id) FROM cms_post_revisions WHERE post_id = ?', [$key->id]);
    $db->execute('UPDATE cms_posts SET content = ?, status = ? WHERE id = ?', [$text(false), 'draft', $key->id]);
    $antwort = $modul->restorePostRevision($key->id, $alt, Fassung::als('admin'));
    $fassung = Fassung::fassung($key);
    Fassung::gleich(1, max($zahl($key), BlockRules::count((string) (json_decode((string) ($fassung['fields_json'] ?? ''), true)['content'] ?? ''))), 'eine Version mit Blockregel stellt sie wieder her');

    $key = $neu('content_entry');
    $nutzer = Fassung::als('admin');
    $dienst = ContentEntryService::getInstance();
    $zeile = Fassung::zeile($key);
    $stufen && $db->execute("UPDATE cms_content_entries SET status = 'draft' WHERE id = ?", [$key->id]);
    $dienst->save(Fassung::typ(), $key->id, ['title' => 'Neu', 'slug' => $zeile['slug'], 'status' => 'draft', 'content' => $text(false)], $nutzer);
    Fassung::gleich(0, $zahl($key), 'Eintrag: Regel entfernt');
    $alt = (int) $db->get_var('SELECT MIN(id) FROM cms_content_entry_revisions WHERE entry_id = ?', [$key->id]);
    $antwort = $alt > 0 ? $dienst->restoreRevision(Fassung::typ(), $key->id, $alt, $nutzer) : [];
    Fassung::pruefe($alt > 0 && !empty($antwort['success']), 'Eintrag: Version wiederhergestellt', $antwort);
});

Fassung::teil('Übersetzung', static function () use ($neu, $text, $stufen): void {
    $quelle = $neu('post', ['status' => 'draft', 'published_at' => null]);
    $dienst = TranslationEditorService::getInstance();
    $tabelle = TranslationRepository::getInstance();
    $admin = Fassung::als('admin');
    $antwort = $dienst->createFromSource('post', $quelle->id, 'fr', $admin);
    Fassung::pruefe(!empty($antwort['success']) && BlockRules::count((string) ($tabelle->find('post', $quelle->id, 'fr')['content_json'] ?? '')) === 1, 'aus der Quelle angelegt: Regel übernommen', $antwort);
    $kopie = (new PostsModule())->copyGermanToEnglish($quelle->id, $admin);
    Fassung::pruefe(BlockRules::count((string) Fassung::zeile($quelle)['content_en']) === 1 || BlockRules::count((string) (json_decode((string) (Fassung::fassung($quelle)['fields_json'] ?? ''), true)['content_en'] ?? '')) === 1, 'Kopie nach Englisch: Regel übernommen', $kopie);
    foreach (['petra' => !$stufen, 'vera' => true] as $konto => $darf) {
        $key = Fassung::uebersetzung('post', 'fr', ['content' => $text(true)]);
        $stand = static fn (): int => BlockRules::count((string) ($tabelle->find('post', $key->id, 'fr')['content_json'] ?? ''));
        $vorher = $stand();
        $antwort = $dienst->save('post', $key->id, 'fr', ['title' => 'Titre', 'slug' => 'z-' . bin2hex(random_bytes(4)), 'status' => 'published', 'content' => $text(false)], Fassung::als($konto));
        Fassung::pruefe($vorher === 1 && ($darf || $stand() === 1), "{$konto}: veröffentlichte Übersetzung nur mit Recht gelockert", [$vorher, $stand(), $antwort]);
        if ($darf && !$stufen && BLOCK_FREIGABE === '') {
            Fassung::gleich(0, $stand(), "{$konto}: mit Recht gelockert");
        }
    }
});

Fassung::teil('Austauschpaket', static function () use ($neu, $text, $zahl, $stufen, $admin): void {
    foreach (['petra' => !$stufen, 'vera' => true] as $konto => $darf) {
        foreach (['post', 'page'] as $art) {
            $key = $neu($art, $stufen ? ['status' => 'draft', 'published_at' => null] : []);
            $nutzer = Fassung::als($konto);
            $satz = ['title' => 'Aus dem Paket', 'id' => 9000 + $key->id, 'content' => $text(true, ' aus dem Paket')] + Fassung::zeile($key);
            (new ContentRowExchangeProvider($art))->import($satz, new ImportContext('overwrite', $nutzer, authorMap: [$admin => $admin]));
            Fassung::gleich(1, $zahl($key), "{$konto}, {$art}: Import behält die Blockregel");
            if (!$stufen) {
                (new ContentRowExchangeProvider($art))->import(['content' => $text(false)] + $satz, new ImportContext('overwrite', $nutzer, authorMap: [$admin => $admin]));
                Fassung::gleich($darf ? 0 : 1, $zahl($key), "{$konto}, {$art}: Import lockert nur mit Recht");
            }
        }
    }
});

Fassung::teil('Wiederverwendbare Blöcke', static function () use ($neu, $text, $stufen, $regel, $db, $tune): void {
    $dienst = new ReusableBlockService();
    foreach (['simon' => false, 'petra' => !$stufen, 'vera' => true] as $konto => $darf) {
        $nummer = (int) ($dienst->save(0, 'Vorlage ' . $konto, $text(true), null, Fassung::als('admin'))['id'] ?? 0);
        $antwort = $dienst->save($nummer, 'Vorlage ' . $konto, $text(false), null, Fassung::als($konto));
        $stand = BlockRules::count((string) $db->get_var('SELECT content FROM cms_reusable_blocks WHERE id = ?', [$nummer]));
        Fassung::gleich([$darf ? 0 : 1, $darf], [$stand, !empty($antwort['success'])], "{$konto}: Regel in der Vorlage entfernen");
    }
    // Der Vorlagen-Block trägt eine Regel: Seine Blöcke einzeln und ohne sie einzufügen, lockert.
    $nummer = (int) ($dienst->save(0, 'Offene Vorlage', $text(false), null, Fassung::als('admin'))['id'] ?? 0);
    $mit = (string) json_encode(['blocks' => [['id' => 'vorlage001', 'type' => 'reusableBlock', 'data' => ['id' => $nummer], 'tunes' => $tune]]]);
    $db->execute("UPDATE cms_reusable_blocks SET updated_at = updated_at WHERE id = ?", [$nummer]);
    Fassung::gleich(true, BlockRules::isLoosened($mit, $text(false)), 'umgewandelte Vorlage ohne Regel ist gelockert');
    Fassung::gleich(false, BlockRules::isLoosened($mit, (string) json_encode(['blocks' => array_map(static fn (array $block): array => ['tunes' => $tune] + $block, json_decode($text(false), true)['blocks'])])), 'mit Regel an jedem Block nicht');
});

Fassung::teil('Verwendung', static function () use ($neu, $text, $regel, $drafts, $db): void {
    foreach (['cms_content_drafts', 'cms_posts', 'cms_post_revisions', 'cms_page_revisions', 'cms_content_entries', 'cms_content_entry_revisions', 'cms_content_translations', 'cms_content_translation_revisions', 'cms_reusable_blocks', 'cms_reusable_block_revisions'] as $tabelle) {
        $db->execute("DELETE FROM {$tabelle}");
    }
    $db->execute("DELETE FROM cms_pages WHERE slug LIKE 'z-%'");
    $regeln = AccessRuleRepository::getInstance();
    $key = $neu('post', ['content' => $text(false)]);
    $stand = static fn (): array => array_intersect_key($regeln->usage($regel), ['blocks' => 1, 'revisions' => 1]);
    Fassung::gleich(['blocks' => 0, 'revisions' => 0], $stand(), 'nirgends verwendet');
    $drafts->save($key, ['content' => $text(true)], Fassung::als('admin'));
    Fassung::gleich(['blocks' => 1, 'revisions' => 0], $stand(), 'in einer Arbeitsfassung');
    Fassung::gleich(false, $regeln->delete($regel, 1, 1)['success'], 'eine Arbeitsfassung hält das Löschen auf');
    $db->execute('DELETE FROM cms_content_drafts');
    $db->execute('UPDATE cms_posts SET content = ? WHERE id = ?', [$text(true), $key->id]);
    PostRevisionService::getInstance()->record($key->id, PostRevisionService::TYPE_MANUAL, 1);
    $db->execute('UPDATE cms_posts SET content = ? WHERE id = ?', [$text(false), $key->id]);
    Fassung::gleich(['blocks' => 0, 'revisions' => 1], $stand(), 'in einer früheren Version');
    Fassung::gleich(true, $regeln->delete($regel, 1, 1)['success'], 'Versionen halten das Löschen nicht auf');
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . '@@';
