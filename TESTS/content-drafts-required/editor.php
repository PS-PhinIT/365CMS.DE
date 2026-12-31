<?php
/** Teil von content-drafts-required: die Oberfläche mit einem Konto ohne Freigaberecht, über echte Anfragen und ohne JavaScript. */

declare(strict_types=1);

$pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('setting_content_draft_required', '1', 1)");
$site->request('/');
$anna = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$autor = (string) $site->login('autor', 'Autor-Live-2026!x');
$nutzer = static fn (string $name): int => (int) $pdo->query("SELECT id FROM cms_users WHERE username = '{$name}'")->fetchColumn();
$notiz = (int) $pdo->query("SELECT id FROM cms_content_types WHERE slug = 'notiz'")->fetchColumn();
$json = static fn (string $text): string => (string) json_encode(['time' => 1, 'blocks' => [['id' => 'b' . substr(md5($text), 0, 9), 'type' => 'paragraph', 'data' => ['text' => $text]]], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE);
$neu = static function (array $anders = []) use ($pdo, $json, $nutzer, $notiz): int {
    static $nummer = 0;
    $n = ++$nummer;
    $werte = $anders + ['title' => "Netz {$n}", 'slug' => "netz-{$n}", 'excerpt' => 'Alter Auszug', 'content' => $json("Alter Text {$n}"), 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05',
        'content_type_id' => $notiz, 'status' => 'published', 'author_id' => $nutzer('autor'), 'published_at' => '2024-02-03 04:05:06'];
    $pdo->prepare('INSERT INTO cms_content_entries (' . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

    return (int) $pdo->lastInsertId();
};
$zeile = static fn (int $id): array => $pdo->query("SELECT * FROM cms_content_entries WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
$fassung = static function (int $id) use ($pdo): ?array {
    $json = $pdo->query("SELECT fields_json FROM cms_content_drafts WHERE entity_type = 'content_entry' AND entity_id = {$id}")->fetchColumn();

    return $json !== false ? json_decode((string) $json, true) : null;
};
$oeffne = static fn (int $id, string $jar): Fenster => new Fenster($id, $jar, 'de', 'content_entry');
$schalte = static fn (bool $an) => $pdo->exec("UPDATE cms_settings SET option_value = '" . ($an ? 1 : 0) . "' WHERE option_name = 'setting_content_draft_required'");

T::run('Schaltflächen mit Pflicht', static function () use ($neu, $oeffne, $autor, $anna, $schalte): void {
    $f = $oeffne($neu(), $autor);
    T::same(['Arbeitsfassung speichern'], $f->kopf(), 'nur in die Arbeitsfassung');
    T::check(in_array('Zur Prüfung einreichen', array_column($f->knoepfe, 'text'), true) && !in_array('Aktualisieren', array_column($f->knoepfe, 'text'), true), 'einreichen statt aktualisieren', implode(' | ', array_column($f->knoepfe, 'text')));
    T::check(str_contains($f->text(), 'Änderungen brauchen eine Freigabe'), 'der Hinweis sagt, warum');
    T::same('draft', $f->standard['wert'] . ($f->standard['name'] === 'save_target' ? '' : '?'), 'Eingabetaste speichert die Arbeitsfassung');
    $f = $oeffne($neu(), $anna);
    T::check(in_array('Aktualisieren', $f->kopf(), true) && !str_contains($f->text(), 'brauchen eine Freigabe'), 'mit Freigaberecht wie bisher');
    $schalte(false);
    $f = $oeffne($neu(), $autor);
    T::check(in_array('Aktualisieren', $f->kopf(), true) && !str_contains($f->text(), 'brauchen eine Freigabe'), 'ohne Pflicht wie bisher');
    $schalte(true);
    T::same(['Speichern'], $oeffne($neu(['status' => 'draft']), $autor)->kopf(), 'Entwürfe wie bisher');
});

T::run('Ein Fenster, das vor dem Einschalten offen war', static function () use ($neu, $oeffne, $autor, $schalte, $zeile, $fassung, $json): void {
    $schalte(false);
    $id = $neu();
    $f = $oeffne($id, $autor);
    $alt = $oeffne($neu(), $autor);
    $schalte(true);
    $vorher = $zeile($id);
    $f->druecke('Aktualisieren', ['title' => 'Trotzdem', 'content' => $json('Neuer Text'), 'status' => 'draft']);
    T::same([$vorher, 'Trotzdem'], [$zeile($id), $fassung($id)['title'] ?? null], '„Aktualisieren“ landet in der Arbeitsfassung, auch mit geändertem Status');
    T::check(str_contains($f->html, 'Zur Prüfung einreichen') && str_contains($f->html, 'Änderungen an veröffentlichten Inhalten brauchen eine Freigabe') && str_contains(html_entity_decode($f->html), 'Deine Änderung daran ist nicht gespeichert'), 'Meldung nennt den nächsten Schritt und den Status');
    T::same('Trotzdem', $f->wert('title'), 'der Editor zeigt die Eingabe');
    // Ganz ohne die Angaben zur Arbeitsfassung, wie aus 4.4.
    $alt->druecke('Aktualisieren', ['title' => 'Aus 4.4'], ['draft_version', 'draft_read', 'draft_controls', 'save_target']);
    T::same(['Aus 4.4', true], [$fassung($alt->id)['title'] ?? null, $zeile($alt->id)['title'] !== 'Aus 4.4'], 'Formular ohne die neuen Felder ebenso');
});

T::run('Abgelehnt bleiben die Eingaben stehen', static function () use ($neu, $oeffne, $autor, $zeile, $fassung, $json, $pdo): void {
    foreach (['mit Angaben zur Fassung' => [], 'ohne sie' => ['draft_version', 'draft_read', 'draft_controls']] as $name => $ohne) {
        $belegt = $zeile($neu())['slug'];
        $id = $neu();
        $vorher = $zeile($id);
        $f = $oeffne($id, $autor)->druecke('Arbeitsfassung speichern', ['title' => 'Getippt', 'slug' => $belegt, 'content' => $json('Getippter Text'), 'excerpt' => 'Getippter Auszug'] + ($ohne !== [] ? ['save_target' => 'publish'] : []), $ohne);
        T::same([$vorher, null], [$zeile($id), $fassung($id)], "{$name}: nichts gespeichert");
        T::same(['Getippt', $belegt, 'Getippter Auszug'], [$f->wert('title'), $f->wert('slug'), $f->wert('excerpt')], "{$name}: Eingaben stehen noch da");
        T::check(str_contains($f->html, 'Getippter Text') && str_contains($f->text() . $f->html, 'gibt es bei'), "{$name}: Text und Grund auch");
        $f->druecke('Arbeitsfassung speichern', ['slug' => $belegt . '-neu']);
        if ($ohne !== []) {
            // Was das Fenster gelesen hat, weiß niemand: Der Editor fragt einmal nach.
            T::check(str_contains($f->html, 'draft_input_choice[title]') && $f->wert('title') === 'Getippt', 'Rückfrage, Eingaben stehen noch da');
            $f->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'mine', 'draft_input_choice[slug]' => 'mine', 'draft_input_choice[excerpt]' => 'mine', 'draft_input_choice[content]' => 'mine']);
        }
        T::same('Getippt', $fassung($id)['title'] ?? null, "{$name}: berichtigt gespeichert");
    }
});

T::run('Einreichen und freigeben', static function () use ($neu, $oeffne, $autor, $anna, $zeile, $fassung, $site): void {
    $id = $neu();
    $slug = $zeile($id)['slug'];
    $oeffne($id, $autor)->druecke('Zur Prüfung einreichen', ['title' => 'Zur Freigabe']);
    T::check($zeile($id)['title'] !== 'Zur Freigabe' && !str_contains($site->request('/notizen/' . $slug)['body'], 'Zur Freigabe'), 'bis zur Freigabe unverändert');
    $oeffne($id, $anna)->druecke('Freigeben und veröffentlichen');
    T::same(['Zur Freigabe', null], [$zeile($id)['title'], $fassung($id)], 'freigegeben');
});

T::run('Selbst gebaute Anfragen', static function () use ($neu, $oeffne, $autor, $zeile, $site, $pdo): void {
    $id = $neu();
    $vorher = $zeile($id);
    $f = $oeffne($id, $autor);
    $post = ['csrf_token' => $f->wert('csrf_token'), 'type' => 'notiz', 'id' => (string) $id, 'title' => 'Umgangen', 'slug' => $vorher['slug'], 'content' => $vorher['content'], 'status' => 'published'];
    foreach ([['action' => 'save'], ['action' => 'save', 'publish_intent' => 'publish'], ['action' => 'save', 'draft_version' => $f->wert('draft_version'), 'save_target' => 'publish'], ['action' => 'save', 'draft_workflow' => 'approve', 'draft_version' => $f->wert('draft_version')],
        ['action' => 'workflow', 'workflow_action' => 'approve'], ['action' => 'workflow', 'workflow_action' => 'submit'], ['action' => 'restore_revision', 'revision_id' => '1']] as $n => $mehr) {
        $post['csrf_token'] = $oeffne($id, $autor)->wert('csrf_token');
        $site->request('/admin/content-entries?type=notiz', $autor, $mehr + $post);
        T::same($vorher, $zeile($id), 'Anfrage ' . ($n + 1) . ' ändert nichts');
    }
});

T::run('Blockvorlage in veröffentlichten Inhalten', static function () use ($neu, $site, $autor, $anna, $pdo): void {
    $vorlage = static fn (string $jar, array $post): array => $site->request('/admin/reusable-blocks', $jar, $post + ['csrf_token' => LiveSite::csrfToken($site->request('/admin/reusable-blocks?action=edit', $jar)['body'])]);
    $text = static fn (string $t): string => (string) json_encode(['blocks' => [['id' => 'vorlage001', 'type' => 'paragraph', 'data' => ['text' => $t]]]]);
    $vorlage($anna, ['action' => 'save', 'block_id' => '0', 'title' => 'Fußzeile', 'content' => $text('Alter Baustein'), 'content_en' => '']);
    $id = (int) $pdo->query("SELECT id FROM cms_reusable_blocks WHERE title = 'Fußzeile'")->fetchColumn();
    $eintrag = $neu();
    $pdo->exec("INSERT INTO cms_reusable_block_usage (block_id, content_type, content_id) VALUES ({$id}, 'content_entry', {$eintrag})");
    $stand = static fn (): string => (string) $pdo->query("SELECT content FROM cms_reusable_blocks WHERE id = {$id}")->fetchColumn();
    $antwort = $vorlage($autor, ['action' => 'save', 'block_id' => (string) $id, 'title' => 'Getippter Name', 'content' => $text('Neuer Baustein'), 'content_en' => '']);
    T::check($id > 0 && str_contains($stand(), 'Alter Baustein'), 'ohne Freigaberecht bleibt die Vorlage');
    T::check(str_contains($antwort['body'], 'Getippter Name') && str_contains($antwort['body'], 'Neuer Baustein') && str_contains($antwort['body'], 'Lege eine Kopie der Vorlage an'), 'Eingaben und Ausweg stehen da', $antwort['status'] . ' ' . $antwort['location']);
    $vorlage($autor, ['action' => 'delete', 'block_id' => (string) $id, 'confirmed' => '1']);
    T::check(str_contains($stand(), 'Alter Baustein'), 'löschen auch nicht');
    $vorlage($autor, ['action' => 'duplicate', 'block_id' => (string) $id]);
    T::same(2, (int) $pdo->query("SELECT COUNT(*) FROM cms_reusable_blocks WHERE title LIKE '%Fußzeile%'")->fetchColumn(), 'eine Kopie anlegen geht');
    $vorlage($anna, ['action' => 'save', 'block_id' => (string) $id, 'title' => 'Fußzeile', 'content' => $text('Neuer Baustein'), 'content_en' => '']);
    T::check(str_contains($stand(), 'Neuer Baustein'), 'mit Freigaberecht wie bisher');
});

T::run('Einstellung', static function () use ($site, $anna, $pdo): void {
    $wert = static fn (): string => (string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'setting_content_draft_required'")->fetchColumn();
    $seite = static fn (): \Dom\HTMLDocument => \Dom\HTMLDocument::createFromString($site->request('/admin/settings?tab=content', $anna)['body'], LIBXML_NOERROR);
    $senden = static function (bool $an) use ($seite, $site, $anna): void {
        $feld = $seite()->querySelector('input[name=content_draft_required]');
        $formular = $feld?->closest('form');
        $post = [];
        foreach ($formular?->querySelectorAll('input, select, textarea') ?? [] as $eingabe) {
            $art = strtolower((string) $eingabe->getAttribute('type'));
            $name = (string) $eingabe->getAttribute('name');
            if ($name === '' || $name === 'content_draft_required' || in_array($art, ['submit', 'button', 'file'], true) || (in_array($art, ['checkbox', 'radio'], true) && !$eingabe->hasAttribute('checked'))) {
                continue;
            }
            $option = $eingabe->tagName === 'SELECT' ? ($eingabe->querySelector('option[selected]') ?? $eingabe->querySelector('option')) : null;
            $post[$name] = $option !== null ? (string) $option->getAttribute('value') : ($eingabe->tagName === 'TEXTAREA' ? $eingabe->textContent : (string) $eingabe->getAttribute('value'));
        }
        $site->request('/admin/settings?tab=content', $anna, ['action' => 'save'] + $post + ($an ? ['content_draft_required' => '1'] : []));
    };
    T::check($seite()->querySelector('input[name=content_draft_required][checked]') !== null, 'angehakt, wenn eingeschaltet');
    $senden(false);
    T::same('0', $wert(), 'abschalten');
    $senden(true);
    T::same('1', $wert(), 'einschalten');
});

T::run('Nur eine Person mit Freigaberecht, in der Oberfläche', static function () use ($neu, $oeffne, $autor, $anna, $zeile, $nutzer, $pdo): void {
    $pdo->exec("UPDATE cms_users SET status = 'inactive' WHERE username = 'bernd'");
    $id = $neu(['author_id' => $nutzer('autor')]);
    $oeffne($id, $anna)->druecke('Als Arbeitsfassung speichern', ['excerpt' => 'Von Anna']);
    $oeffne($id, $autor)->druecke('Zur Prüfung einreichen', ['title' => 'Zu zweit']);
    $f = $oeffne($id, $anna);
    T::check(str_contains($f->text(), 'außer dir darf sie niemand freigeben'), 'der Hinweis nennt den Ausweg', $f->text());
    $f->druecke('Einreichung zurückziehen')->druecke('Änderungen veröffentlichen');
    T::same(['Zu zweit', 'Von Anna'], [$zeile($id)['title'], $zeile($id)['excerpt']], 'zurückgezogen und veröffentlicht');
    $pdo->exec("UPDATE cms_users SET status = 'active' WHERE username = 'bernd'");
});
