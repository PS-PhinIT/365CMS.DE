<?php
/** Bereichsregel „News“: fremde Nummern, Vorschau, Notizen, Knöpfe. */

declare(strict_types=1);

T::run('Ohne Regel: eigene und fremde Beiträge', static function () use ($r, $beitrag): void {
    T::check(str_contains($r->holen('theo', '/admin/posts?action=edit&id=' . $beitrag['theo'])['body'], 'value="Eigener"') || str_contains($r->holen('theo', '/admin/posts?action=edit&id=' . $beitrag['theo'])['body'], '>Eigener</textarea>'), 'eigener Beitrag im Editor');
    T::check(!str_contains($r->holen('theo', '/admin/posts?action=edit&id=' . $beitrag['news'])['body'], 'Meldung'), 'fremder Beitrag ohne Inhalt');
});

$r->regel('nachrichten', 'post', [$news], 'view,edit,publish');
$r->regel('nachrichten', 'page', [$news], 'view,edit');

T::run('T461-49: Editor mit fremder Nummer, Regel „News“', static function () use ($r, $beitrag, $seite): void {
    foreach (['posts' => [$beitrag, 'Meldung', 'Anleitung'], 'pages' => [$seite, 'Newsseite', 'Technikseite']] as $art => [$ids, $drin, $draussen]) {
        T::check(str_contains($r->holen('nina', "/admin/{$art}?action=edit&id={$ids['news']}")['body'], $drin), $art . ': Inhalt im Bereich öffnet sich');
        $fremd = $r->holen('nina', "/admin/{$art}?action=edit&id={$ids['technik']}");
        $fehlt = $r->holen('nina', "/admin/{$art}?action=edit&id=99999");
        $ziel = $fremd['location'] !== '' ? $r->holen('nina', (string) preg_replace('~^https?://[^/]+~', '', $fremd['location']))['body'] : $fremd['body'];
        T::check(!str_contains($fremd['body'], $draussen) && !str_contains($ziel, 'value="' . $draussen . '"'), $art . ': kein Titel von außerhalb');
        T::same([$fehlt['status'], $fehlt['location']], [$fremd['status'], $fremd['location']], $art . ': dieselbe Antwort wie bei einer Nummer, die es nicht gibt');
        T::check(str_contains($r->holen('rita', "/admin/{$art}?action=edit&id={$ids['technik']}")['body'], $draussen), $art . ': Rolle ohne Regel öffnet ihn weiter');
    }
});

T::run('Ohne „anlegen“ kein neuer Inhalt', static function () use ($r): void {
    foreach (['posts', 'pages'] as $art) {
        $antwort = $r->holen('nina', "/admin/{$art}?action=edit");
        T::check(in_array($antwort['status'], [302, 303], true) && str_ends_with($antwort['location'], '/admin/' . $art), $art . ': zurück zur Liste', $antwort['status'] . ' ' . $antwort['location']);
        $liste = $r->holen('nina', '/admin/' . $art)['body'];
        T::check(!str_contains($liste, 'action=edit"'), $art . ': keine Schaltfläche zum Anlegen');
    }
    T::check(!str_contains($r->holen('nina', '/admin')['body'], 'Neuer Beitrag'), 'Startseite ohne „Neuer Beitrag“');
});

T::run('Knöpfe nur für erlaubte Aktionen', static function () use ($r, $beitrag, $seite): void {
    $liste = $r->holen('nina', '/admin/posts')['body'];
    T::check(!str_contains($liste, 'data-bulk-action="trash"') && !str_contains($liste, 'value="delete_permanently"') && str_contains($liste, 'value="publish"'), 'Sammelaktionen ohne Papierkorb, mit Veröffentlichen');
    $seiten = $r->holen('nina', '/admin/pages')['body'];
    T::check(!str_contains($seiten, 'value="publish"') && !str_contains($seiten, 'data-bulk-action="trash"'), 'Seiten: weder Veröffentlichen noch Papierkorb');
    $editor = $r->holen('nina', '/admin/posts?action=edit&id=' . $beitrag['news'])['body'];
    T::check(!str_contains($editor, 'Beitrag löschen') && str_contains($editor, 'id="postPublishButton"'), 'Beitrag: kein Löschen, aber Veröffentlichen');
    $editor = $r->holen('nina', '/admin/pages?action=edit&id=' . $seite['news'])['body'];
    T::check(!str_contains($editor, '>Seite löschen<'), 'Seite: kein Löschen');
    T::check(str_contains($r->holen('rita', '/admin/posts?action=edit&id=' . $beitrag['news'])['body'], 'Beitrag löschen'), 'mit Recht steht der Knopf da');
});

T::run('T461-52: Live-Vorschau im Bereich erlaubt, außerhalb nicht gefunden', static function () use ($r, $beitrag, $seite): void {
    foreach (['post' => ['posts', 'postForm', $beitrag], 'page' => ['pages', 'pageForm', $seite]] as $typ => [$art, $formular, $ids]) {
        $token = $r->formular('nina', "/admin/{$art}?action=edit&id={$ids['news']}", $formular)['_schnittstelle'];
        T::check($token !== '', $typ . ': Token im Editor');
        $vorschau = static fn (string $konto, int $id, string $token): array => $r->holen($konto, '/preview/live', ['content_type' => $typ, 'id' => (string) $id, 'editor_locale' => 'de', 'csrf_token' => $token, 'title' => 'Ungespeichert', 'slug' => 'x', 'content' => $r->dokument('Frischer Absatz'), 'status' => 'draft']);
        $antwort = $vorschau('nina', $ids['news'], $token);
        T::check($antwort['status'] === 200 && str_contains($antwort['body'], 'Frischer Absatz'), $typ . ': Vorschau im Bereich', (string) $antwort['status']);
        $antwort = $vorschau('nina', $ids['technik'], $token);
        T::check($antwort['status'] === 404 && !str_contains($antwort['body'], 'Frischer Absatz'), $typ . ': außerhalb nicht gefunden', (string) $antwort['status']);
        T::check($vorschau('editorin', $ids['news'], $token)['status'] >= 400, $typ . ': ohne content.editors keine Vorschau');
    }
});

T::run('Notizen, Sperre und gespeicherte Vorschau folgen dem Bereich', static function () use ($r, $beitrag): void {
    $seite = $r->holen('nina', '/admin/posts?action=edit&id=' . $beitrag['news'])['body'];
    T::check(str_contains($seite, 'id="contentNotes-de"'), 'Karte „Notizen“ im Editor');
    $notiz = LiveSite::csrfToken($seite, 'id="contentNotes-de"');
    $sende = static fn (int $id): array => $r->holen('nina', '/admin/content-notes-api', ['csrf_token' => $notiz, 'action' => 'create', 'content_type' => 'post', 'content_id' => (string) $id, 'locale' => 'de', 'body' => 'Bitte prüfen', 'mode' => 'new'], ['Accept: application/json']);
    T::same([200, 404], [$sende($beitrag['news'])['status'], $sende($beitrag['technik'])['status']], 'Notiz im Bereich ja, außerhalb nicht gefunden');
    T::same(1, (int) $r->wert('SELECT COUNT(*) FROM cms_content_notes'), 'eine Notiz gespeichert');
    $token = $r->formular('nina', '/admin/posts?action=edit&id=' . $beitrag['news'], 'postForm')['_schnittstelle'];
    $sperre = static fn (int $id): int => $r->holen('nina', '/admin/post-editor-api', ['csrf_token' => $token, 'action' => 'lock_ping', 'content_type' => 'post', 'content_id' => (string) $id])['status'];
    T::same([200, 404], [$sperre($beitrag['news']), $sperre($beitrag['technik'])], 'Bearbeitungssperre');
    T::same([200, 404], [$r->holen('nina', '/preview/review?type=post&id=' . $beitrag['news'])['status'], $r->holen('nina', '/preview/review?type=post&id=' . $beitrag['technik'])['status']], 'gespeicherter Stand');
});
