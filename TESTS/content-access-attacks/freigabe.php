<?php
/** Freigeben und Kalender: sofort veröffentlichen nur mit Recht, im eigenen Bereich und mit Token. */

declare(strict_types=1);

T::run('S461-07 S461-13 Freigeben einer Seite und Kalender', static function () use ($r, $p, $news, $technik, $bereich): void {
    $p->leeren();
    $r->php("update_option('content_approval_required', '0');");
    $bereich();
    $stand = static fn (string $art, int $id): array => (array) $r->pdo->query("SELECT status, published_at FROM cms_{$art}s WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
    foreach (['page' => '/admin/pages', 'post' => '/admin/posts'] as $art => $seite) {
        $neu = static fn (int $kategorie): int => $p->inhalt($art, 'admin', $kategorie, null, ['status' => 'pending', 'published_at' => '2031-05-05 10:00:00', 'featured_image' => '/uploads/bild.jpg', 'meta_description' => str_repeat('Beschreibung ', 11)]);
        $token = static fn (string $konto): string => preg_match('/name="csrf_token" value="([^"]+)"/', $r->holen($konto, $seite)['body'], $m) === 1 ? html_entity_decode($m[1]) : '';
        $frei = static fn (string $konto, int $id, ?string $mit = null): array => $r->holen($konto, $seite, ['_action' => 'workflow', 'action' => 'workflow', 'workflow_action' => 'approve', 'id' => (string) $id, 'csrf_token' => $mit ?? $token($konto)]);
        foreach (['simon' => $news, 'nina' => $technik, 'otto' => $news] as $konto => $kategorie) {
            $id = $neu($kategorie);
            $frei($konto, $id);
            T::same(['status' => 'pending', 'published_at' => '2031-05-05 10:00:00'], $stand($art, $id), "{$art}, {$konto}: nicht freigegeben");
        }
        $id = $neu($news);
        $frei('nina', $id, 'falsch');
        T::same('pending', $stand($art, $id)['status'], "{$art}, nina mit falschem Token");
        $frei('nina', $id);
        $danach = $stand($art, $id);
        T::same(['published', $art === 'page'], [$danach['status'], $danach['published_at'] < '2031'], "{$art}, nina im eigenen Bereich: " . ($art === 'page' ? 'die Seite erscheint sofort' : 'der Termin bleibt'));
    }

    $api = '/admin/editorial-calendar-api';
    $token = static fn (string $konto): string => (string) (json_decode($r->holen($konto, $api . '?action=token')['body'], true)['token'] ?? '');
    $ziehen = static fn (string $konto, string $art, int $id, string $tag, string $sofort = '1', ?string $mit = null): int => $r->holen($konto, $api, ['action' => 'move', 'type' => $art, 'id' => (string) $id, 'date' => $tag, 'publish_now' => $sofort, 'csrf_token' => $mit ?? $token($konto)])['status'];
    $geplant = static fn (int $kategorie): int => $p->inhalt('post', 'admin', $kategorie, null, ['published_at' => '2031-05-05 10:00:00', 'featured_image' => '/uploads/bild.jpg', 'meta_description' => str_repeat('Beschreibung ', 11)]);
    $heute = date('Y-m-d');
    foreach (['simon' => [$news, 403], 'nina' => [$technik, 404], 'otto' => [$news, 302], '' => [$news, 302]] as $konto => [$kategorie, $status]) {
        $id = $geplant($kategorie);
        $antwort = $ziehen((string) $konto, 'post', $id, '2026-12-01');
        T::same([true, '2031-05-05 10:00:00'], [$antwort === $status, $stand('post', $id)['published_at']], "Kalender, „{$konto}“: {$antwort}, nicht vorgezogen");
        T::same('2031-05-05 10:00:00', [$ziehen((string) $konto, 'post', $id, '2031-06-06', '0'), $stand('post', $id)['published_at']][1], "Kalender, „{$konto}“: auch nicht verschoben");
    }
    $id = $geplant($news);
    T::same([403, 409, 200], [$ziehen('nina', 'post', $id, '2026-12-01', '1', 'falsch'), $ziehen('nina', 'post', $id, '2026-12-01', '0'), $ziehen('nina', 'post', $id, '2026-12-01')], 'nina: falsches Token, Rückfrage, bestätigt');
    T::same(true, $stand('post', $id)['published_at'] < '2031', 'sofort veröffentlicht');
    foreach (['pending', 'draft'] as $zustand) {
        foreach (['page', 'post'] as $art) {
            $id = $p->inhalt($art, 'admin', $news, null, ['status' => $zustand, 'published_at' => null, 'planned_at' => '2031-05-05 10:00:00']);
            $antwort = $ziehen('petra', $art, $id, $heute);
            T::same($zustand, $stand($art, $id)['status'], "{$art} ({$zustand}): Ziehen mit „sofort“ veröffentlicht keinen Plan, {$antwort}");
        }
    }
    $seite = $p->inhalt('page', 'admin', $news, null, ['published_at' => '2031-05-05 10:00:00']);
    T::same([422, '2031-05-05 10:00:00'], [$ziehen('petra', 'page', $seite, '2026-12-01'), $stand('page', $seite)['published_at']], 'künftiger Termin einer Seite lässt sich nicht ziehen');
    foreach (['category', 'content_entry', '../post', ''] as $art) {
        T::same(400, $ziehen('admin', $art, $id, $heute), 'Typ ' . json_encode($art));
    }
});
