<?php
/** Teil von draft-remains: Vorlagen in Downloads (A45-0-Z3-01) und Bilder in Arbeitsfassungen vor dem ersten Indexaufbau (A45-0-Z3-02). */

declare(strict_types=1);

use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\MediaUsageService;
use CMS\Services\ReusableBlocks\ReusableBlockService;

require dirname(__DIR__) . '/content-drafts/helfer.php';
require_once ABSPATH . 'admin/modules/media/MediaModule.php';
require_once ABSPATH . 'admin/modules/reusable-blocks/ReusableBlocksModule.php';

$_SERVER['REQUEST_METHOD'] = 'POST';
$db = Fassung::db();
$admin = Fassung::als('admin');
$dienst = ContentDraftService::getInstance();
$vorlagen = ReusableBlockService::getInstance();
Fassung::typ();

$vorlage = static fn (string $name): int => (int) ($vorlagen->save(0, $name, Fassung::text('Vorlagentext'), null, $admin)['id'] ?? 0);
$mit = static fn (int $id): string => (string) json_encode(['blocks' => [['type' => 'reusableBlock', 'data' => ['id' => $id]]]]);
$fundorte = static fn (int $id): array => array_map(static fn (array $fund): string => $fund['type'] . ':' . $fund['id'], $vorlagen->usages($id));

Fassung::teil('A45-0-Z3-01 Vorlagen in Downloads', static function () use ($db, $dienst, $vorlagen, $vorlage, $mit, $fundorte, $admin): void {
    $key = Fassung::inhalt('download/fr');
    $ort = ['download:' . $key->id];

    $inSprache = $vorlage('In der Sprachfassung');
    $zeile = Fassung::zeile($key);
    TranslationRepository::getInstance()->save('download', $key->id, 'fr', ['content' => $mit($inSprache), 'title' => $zeile['title'], 'slug' => $zeile['slug'], 'status' => 'published', 'method' => 'edit']);
    Fassung::gleich($ort, $fundorte($inSprache), 'Sprachfassung: Verwendet in');
    $fund = $vorlagen->usages($inSprache)[0] ?? [];
    Fassung::pruefe(str_starts_with((string) ($fund['title'] ?? ''), 'Datei ') && ($fund['label'] ?? '') === 'Download' && ($fund['edit_url'] ?? '') === '/admin/downloads?action=edit&id=' . $key->id, 'mit Titel und Link zum Editor', $fund);
    $frage = $vorlagen->delete($inSprache, false);
    Fassung::pruefe(!empty($frage['needs_confirmation']) && $vorlagen->find($inSprache) !== null, 'Löschen fragt nach', $frage);

    $inFassung = $vorlage('In der Arbeitsfassung');
    Fassung::pruefe($dienst->save($key, ['content' => $mit($inFassung)], $admin)['success'], 'Arbeitsfassung angelegt');
    Fassung::gleich($ort, $fundorte($inFassung), 'Arbeitsfassung: Verwendet in');
    $dienst->discard($key, $admin);
    Fassung::gleich([], $fundorte($inFassung), 'nach dem Verwerfen nicht mehr');
    Fassung::gleich($ort, $fundorte($inSprache), 'die veröffentlichte Sprachfassung zählt weiter');

    $imText = $vorlage('In der Beschreibung');
    $db->execute('UPDATE cms_downloads_items SET description = ? WHERE id = ?', [$mit($imText), $key->id]);
    \CMS\Hooks::doAction('cms_after_download_save', $key->id, []);
    Fassung::gleich($ort, $fundorte($imText), 'Beschreibung: nach dem Speichern des Downloads');

    // Bestand aus 4.5.0: Der Index ist aufgebaut, kennt aber keine Downloads.
    $beitrag = Fassung::beitrag(['content' => $mit($imText)]);
    $db->execute('DELETE FROM cms_reusable_block_usage');
    update_option('reusable_block_usage_rebuilt', '4.5.0');
    Fassung::gleich([...$ort], $fundorte($imText), 'nach dem Update beim Öffnen der Vorlage nachgetragen, das Übrige nicht noch einmal gelesen');
    Fassung::gleich('4.5.1', get_option('reusable_block_usage_rebuilt', ''), 'der Aufbau gilt als fertig');
    update_option('reusable_block_usage_rebuilt', '');
    Fassung::gleich([...$ort, 'post:' . $beitrag->id], $fundorte($imText), 'nach dem Update von 4.4 alles');
    Fassung::gleich($ort, $fundorte($inSprache), 'auch die Sprachfassung');

    $zeigen = static fn (): array => (new ReusableBlocksModule())->getEditData($inSprache) ?? [];
    Fassung::gleich([1, 0], [count($zeigen()['usages'] ?? []), $zeigen()['foreign_usages'] ?? -1], 'Verwaltung nennt den Download');
    Fassung::als('autor');
    Fassung::gleich([0, 1], [count($zeigen()['usages'] ?? []), $zeigen()['foreign_usages'] ?? -1], 'ohne Recht an Downloads nur die Anzahl');
    Fassung::als('admin');

    \CMS\Hooks::doAction('download_deleted', $key->id);
    Fassung::gleich([], $fundorte($inSprache), 'endgültig gelöscht: kein Fundort mehr');
});

Fassung::teil('A45-0-Z3-02 Bild nur in einer Arbeitsfassung, Index noch nicht aufgebaut', static function () use ($db, $dienst, $admin): void {
    Fassung::pruefe(!\CMS\Services\Media\MediaUsageIndex::getInstance()->isBuilt(), 'der Index ist nicht aufgebaut');
    $medien = new MediaModule();
    foreach (['post', 'page', 'content_entry', 'kb_entry', 'post/fr', 'content_entry/fr', 'kb_entry/en', 'download/fr'] as $art) {
        $bild = Fassung::datei('reste/' . strtr($art, '/_', '--') . '.jpg');
        $key = Fassung::inhalt($art);
        $dienst->save($key, [str_starts_with($art, 'kb_entry/') ? 'section_content' : 'content' => Fassung::bild('/uploads/' . $bild)], $admin);
        $funde = MediaUsageService::getInstance()->buildUsageMap([$bild])[$bild] ?? [];
        Fassung::gleich([$key->type . ':' . $key->id], array_values(array_unique(array_map(static fn (array $fund): string => $fund['content_type'] . ':' . $fund['content_id'], $funde))), "{$art}: gilt als verwendet");
        $antwort = $medien->deleteItem($bild, false);
        Fassung::pruefe(empty($antwort['success']) && count($antwort['needs_confirmation'][$bild] ?? []) === 1 && is_file(ABSPATH . 'uploads/' . $bild), "{$art}: Löschen fragt nach", $antwort);
        $dienst->discard($key, $admin);
        Fassung::pruefe(!empty($medien->deleteItem($bild, false)['success']) && !is_file(ABSPATH . 'uploads/' . $bild), "{$art}: nach dem Verwerfen ohne Rückfrage");
    }
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
