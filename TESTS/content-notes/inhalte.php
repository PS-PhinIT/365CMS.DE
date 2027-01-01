<?php
/** Teil von content-notes: Inhalte für Editor und Browser anlegen; gibt ihre Nummern als JSON aus. */

declare(strict_types=1);

require dirname(__DIR__) . '/content-drafts/helfer.php';

Fassung::als('admin');
$text = static fn (string ...$texte): string => (string) json_encode(['time' => 1, 'version' => '2.31.0', 'blocks' => array_map(static fn (string $text, string $id): array => ['id' => $id, 'type' => 'paragraph', 'data' => ['text' => $text]], $texte, array_slice(['absatz_eins', 'absatz_zwei', 'absatz_drei'], 0, count($texte)))], JSON_UNESCAPED_UNICODE);
$satz = ['Erster Absatz', 'Zweiter Absatz', 'Dritter Absatz'];
$nummer = bin2hex(random_bytes(3));
$beitrag = Fassung::beitrag(['slug' => "notizbeitrag-{$nummer}", 'content' => $text(...$satz), 'content_en' => $text('First paragraph', 'Second paragraph')]);
\CMS\Services\Content\Translation\TranslationRepository::getInstance()->save('post', $beitrag->id, 'fr', ['title' => 'Titre', 'slug' => "titre-{$nummer}", 'status' => 'published', 'content' => $text('Premier texte', 'Deuxième texte')]);
$seite = Fassung::seite(['slug' => "notizseite-{$nummer}", 'content' => $text(...$satz)]);
$eintrag = Fassung::eintrag(['slug' => "notizeintrag-{$nummer}", 'content' => $text(...$satz), 'content_en' => $text('First paragraph', 'Second paragraph')]);

echo json_encode([
    'beitrag' => $beitrag->id,
    'anderer' => Fassung::beitrag(['slug' => "anderer-{$nummer}", 'content' => $text(...$satz)])->id,
    'entwurf' => Fassung::beitrag(['slug' => "notizentwurf-{$nummer}", 'status' => 'draft', 'content' => $text(...$satz)])->id,
    // Aus älteren Versionen: Blöcke ohne Kennung
    'alt' => Fassung::beitrag(['slug' => "notizalt-{$nummer}", 'status' => 'draft', 'content' => (string) json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Alter Absatz']], ['type' => 'header', 'data' => ['text' => 'Alte Überschrift', 'level' => 2]], ['type' => 'paragraph', 'data' => ['text' => 'Alter Schluss']]]], JSON_UNESCAPED_UNICODE)])->id,
    // So speichert 4.5.0: vollständige Angaben, aber keine Kennungen
    'alt450' => Fassung::beitrag(['slug' => "notizalt450-{$nummer}", 'status' => 'draft', 'content' => (string) json_encode(['time' => 1, 'version' => '2.31.7', 'blocks' => array_map(static fn (string $text): array => ['type' => 'paragraph', 'data' => ['text' => $text, 'alignment' => 'left', 'spacing' => 'normal'], 'tunes' => ['alignmentTune' => ['alignment' => 'left']]], $satz)], JSON_UNESCAPED_UNICODE)])->id,
    'seite' => $seite->id,
    'eintrag' => $eintrag->id,
    'eintrag_autor' => Fassung::eintrag(['slug' => "autoreintrag-{$nummer}", 'content' => $text(...$satz), 'author_id' => (int) Fassung::db()->get_var("SELECT id FROM cms_users WHERE username = 'autor'")])->id,
    'slugs' => ["/blog/notizbeitrag-{$nummer}", "/notizseite-{$nummer}", "/notizen/notizeintrag-{$nummer}", '/blog', '/feed', '/sitemap.xml'],
    'bernd' => (int) Fassung::db()->get_var("SELECT id FROM cms_users WHERE username = 'bernd'"),
], JSON_UNESCAPED_SLASHES);
