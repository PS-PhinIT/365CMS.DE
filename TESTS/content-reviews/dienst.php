<?php
/** Teil von content-reviews, läuft in der Testinstallation: Adressen, Rechte, Zähler und Abfragen. */

declare(strict_types=1);

use CMS\Services\AdminMenu\BadgeProvider;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\ContentReviews;
use CMS\Services\Content\Notes\ContentNoteService;
use CMS\Services\DashboardService;

require dirname(__DIR__) . '/approval-stages/helfer.php';

$db = Fassung::db();
$abfragen = static function (Closure $was) use ($db): int {
    $stand = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value;
    $vorher = $stand();
    $was();

    return $stand() - $vorher - 1;
};

Fassung::teil('Adressen je Empfänger', static function (): void {
    $faelle = [
        '/admin/posts?action=edit&id=7' => '/admin/content-reviews?type=post&id=7',
        '/admin/posts?action=edit&id=7&lang=en#contentNote-12' => '/admin/content-reviews?type=post&id=7#contentNote-12',
        '/admin/pages?action=edit&id=8#contentNotes-de' => '/admin/content-reviews?type=page&id=8#contentNotes-de',
        '/admin/translations?action=edit&type=post&id=9&locale=fr' => '/admin/content-reviews?type=post&id=9&locale=fr',
        '/admin/translations?action=edit&type=content_entry&id=9&locale=fr#contentNote-3' => '/admin/content-reviews?type=content_entry&id=9&locale=fr#contentNote-3',
        // Den Editor eigener Inhaltstypen öffnen auch Konten ohne Adminrolle.
        '/admin/content-entries?action=edit&id=5' => '/admin/content-entries?action=edit&id=5',
        '/admin/settings?tab=general' => '/admin/settings?tab=general',
        '/admin/posts' => '/admin/posts',
    ];
    foreach ($faelle as $editor => $ziel) {
        Fassung::gleich($ziel, ContentReviews::urlFor('freigabe', $editor), "Prüfende: {$editor}");
        Fassung::gleich($editor, ContentReviews::urlFor('admin', $editor), "Admin: {$editor}");
        Fassung::gleich($editor, ContentReviews::urlFor('author', $editor), "ohne content.review: {$editor}");
    }
});

Fassung::teil('S451-18: Zugang je Konto', static function (): void {
    foreach (['chef' => true, 'blogger' => true, 'autor' => true, 'bernd' => true, 'fremd' => false] as $konto => $darf) {
        Fassung::als($konto);
        Fassung::gleich([$darf, $darf], [ContentReviews::canAccess(), $konto === 'bernd' || DelegatedAdminAccess::routerAllows('content-reviews')], $konto);
        Fassung::gleich(false, $konto !== 'bernd' && (DelegatedAdminAccess::routerAllows('posts') || DelegatedAdminAccess::routerAllows('pages') || DelegatedAdminAccess::routerAllows('translations')), "{$konto}: Editoren bleiben zu");
    }
});

Fassung::teil('T451-43: Inhalte nur mit Recht', static function (): void {
    $inhalte = ['post' => Stufen::eingereicht('post'), 'page' => Stufen::eingereicht('page'), 'notiz' => Stufen::eingereicht('content_entry')];
    $fr = Fassung::inhalt('post/fr');
    $papierkorb = Fassung::beitrag(['status' => 'trash']);
    foreach (['chef' => ['post', 'page', 'notiz', 'fr'], 'blogger' => ['post'], 'autor' => ['post', 'page', 'notiz', 'fr'], 'bernd' => ['post', 'page', 'notiz', 'fr']] as $konto => $sichtbar) {
        $nutzer = Fassung::als($konto);
        $gefunden = array_keys(array_filter($inhalte, static fn ($key, string $typ): bool => ContentReviews::find($typ, $key->id, '', $nutzer) !== null, ARRAY_FILTER_USE_BOTH));
        if (ContentReviews::find('post', $fr->id, 'fr', $nutzer) !== null) {
            $gefunden[] = 'fr';
        }
        Fassung::gleich($sichtbar, $gefunden, $konto);
        Fassung::gleich(null, ContentReviews::find('post', $papierkorb->id, '', $nutzer), "{$konto}: nichts aus dem Papierkorb");
    }
    $chef = Fassung::als('chef');
    $eintrag = $inhalte['notiz']->id;
    Fassung::gleich('notiz', ContentReviews::find('content_entry', $eintrag, '', $chef)['type'] ?? null, 'content_entry findet den Typ');
    Fassung::gleich([null, null, null, null, null], [ContentReviews::find('page', $inhalte['post']->id + 90000, '', $chef), ContentReviews::find('notiz', 0, '', $chef), ContentReviews::find('unbekannt', $eintrag, '', $chef), ContentReviews::find('post', $inhalte['post']->id, 'fr', $chef), ContentReviews::find('post', $inhalte['post']->id, 'xx', $chef)], 'Unbekanntes gibt es nicht');
    Fassung::gleich(null, ContentReviews::find('post', $inhalte['post']->id, '', 0), 'ohne Anmeldung nichts');
});

Fassung::teil('Zähler und Dashboard ohne eingerichtete Funktionen', static function () use ($abfragen): void {
    $admin = Fassung::als('bernd');
    ApprovalStages::types();
    Fassung::gleich(0, ContentReviews::waiting($admin), 'zählt nichts');
    Fassung::gleich(0, $abfragen(static fn () => ContentReviews::waiting($admin)), 'keine Abfrage');
    $zaehler = (new BadgeProvider())->counts(['content_reviews', 'content_pending_posts', 'content_pending_pages']);
    Fassung::gleich([0, 1, 1], array_values($zaehler), 'Beiträge und Seiten zählen wie bisher');
    Fassung::gleich('1 Beitrag wartet auf Prüfung, 1 Seite wartet auf Prüfung', BadgeProvider::format($zaehler)['sr'], 'Gruppe wie bisher');
    $karten = DashboardService::getInstance()->getEditorialWidgets($admin, true);
    Fassung::gleich([3, 3, [], 0, '/admin/content-reviews'], [count($karten['pending_reviews']), $karten['pending_total'], $karten['tasks'], $karten['tasks_total'], $karten['reviews_url']], 'Dashboard: alles, was wartet, keine Aufgaben');
});

Fassung::teil('Zähler mit Notizen und Stufen', static function (): void {
    $chef = Fassung::als('chef');
    $blogger = Fassung::als('blogger');
    $admin = Fassung::als('bernd');
    $notizen = ContentNoteService::getInstance();
    $beitrag = Fassung::beitrag(['title' => 'Mit Aufgabe']);
    $antwort = $notizen->create($notizen->access->content('post', $beitrag->id, 'de'), ['body' => 'Bitte ansehen', 'assignee' => $blogger], $admin);
    Fassung::gleich(true, $antwort['success'], 'Aufgabe angelegt');
    foreach (['blogger' => [1 + 1, $blogger], 'chef' => [3, $chef], 'autor' => [0, 0]] as $konto => [$soll]) {
        Fassung::gleich($soll, ContentReviews::waiting(Fassung::als($konto)), "{$konto}: Freigaben und Aufgaben");
    }
    $zaehler = (new BadgeProvider())->counts(['content_reviews', 'content_pending_posts', 'content_pending_pages']);
    Fassung::als('chef');
    $zaehler = (new BadgeProvider())->counts(['content_reviews', 'content_pending_posts', 'content_pending_pages']);
    Fassung::gleich(['label' => '3', 'sr' => '3 Freigaben und Aufgaben warten auf dich', 'count' => 3], BadgeProvider::format($zaehler), 'Gruppe zählt nichts doppelt');
    Fassung::als('blogger');
    $karten = DashboardService::getInstance()->getEditorialWidgets($blogger, true);
    Fassung::gleich(['Mit Aufgabe'], array_column($karten['tasks'], 'title'), 'Dashboard nennt die Aufgabe');
});

Stufen::ausgabe();
