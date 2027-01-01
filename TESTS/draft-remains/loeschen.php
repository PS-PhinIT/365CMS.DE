<?php
/** Teil von draft-remains: Eintrag endgültig gelöscht, während sein Fenster offen ist (A45-0-Z2-05). */

declare(strict_types=1);

$autor = (string) $site->login('autor', 'Autor-Live-2026!x');
foreach (['content_entry' => 'Eintrag', 'kb_entry' => 'Wissensdatenbank'] as $art => $name) {
    $eingaben = ['title' => "Lang getippt {$art}", 'slug' => '', 'content' => $json('Zwei Stunden Arbeit'), 'excerpt' => 'Neuer Auszug', 'custom_fields[hinweis]' => 'Neuer Hinweis']
        + ($art === 'kb_entry' ? ['keyword' => 'Neues Stichwort', 'synonyms' => 'Neues Synonym', 'content_details' => $json('Neue Einzelheiten')] : ['title_en' => 'Typed for long', 'content_en' => $json('Two hours of work')]);
    $weg = static function (int $id) use ($pdo, $tabellen, $art): void {
        $pdo->exec("DELETE FROM {$tabellen[$art]} WHERE id = {$id}");
        $pdo->exec("DELETE FROM cms_content_drafts WHERE entity_type = '{$art}' AND entity_id = {$id}");
    };
    $steht = static function (Fenster $f, string $weg) use ($eingaben, $art): void {
        T::check(!$f->erledigt && $f->status === 200, "{$weg}: Der Editor bleibt offen", $f->status . ' ' . $f->ziel);
        foreach ($eingaben as $feld => $wert) {
            $gezeigt = str_starts_with($feld, 'content') ? $f->wert($feld) . $f->wert($feld . '_original') : $f->wert($feld);
            T::check(str_starts_with($feld, 'content') ? str_contains($gezeigt, json_decode($wert, true)['blocks'][0]['data']['text']) : $gezeigt === $wert, "{$weg}: {$feld} steht noch im Formular", $gezeigt);
        }
        T::check(str_contains(html_entity_decode($f->html, ENT_QUOTES), 'Dieser Eintrag wurde inzwischen endgültig gelöscht. Deine Eingaben stehen noch im Formular'), "{$weg}: Die Meldung sagt, was geschah");
        T::same('0', $art === 'kb_entry' ? $f->wert('is_active') : ($f->wert('status') === 'draft' ? '0' : $f->wert('status')), "{$weg}: nicht veröffentlicht");
        T::check($f->wert($art === 'kb_entry' ? 'entry_id' : 'id') === '0' || $f->wert($art === 'kb_entry' ? 'entry_id' : 'id') === '', "{$weg}: ein neuer Eintrag");
    };
    foreach (['Aktualisieren' => false, 'Als Arbeitsfassung speichern' => false, 'Änderungen veröffentlichen' => true, 'Ja, verwerfen' => true] as $knopf => $mitFassung) {
        T::run("A45-0-Z2-05 {$name}: {$knopf}", static function () use ($art, $knopf, $mitFassung, $neu, $anna, $oeffne, $eingaben, $weg, $steht, $pdo, $tabellen, $json): void {
            $id = $neu($art);
            $f = $oeffne($art, $id, $anna);
            if ($mitFassung) {
                $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Erste Fassung']);
            }
            $weg($id);
            $davor = (int) $pdo->query("SELECT COUNT(*) FROM {$tabellen[$art]}")->fetchColumn();
            $steht($f->druecke($knopf, $eingaben), $knopf);
            T::same($davor, (int) $pdo->query("SELECT COUNT(*) FROM {$tabellen[$art]}")->fetchColumn(), 'nichts ungefragt angelegt');
            // Erneut speichern legt den Eintrag mit allen Eingaben an.
            $f->druecke('Speichern');
            $zeile = $pdo->query("SELECT * FROM {$tabellen[$art]} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            T::check($f->erledigt && $zeile['id'] > $id && $zeile['title'] === $eingaben['title'] && str_contains($zeile['content'], 'Zwei Stunden Arbeit') && str_contains((string) $zeile['custom_fields_json'], 'Neuer Hinweis'), 'Speichern legt ihn neu an', json_encode($zeile, JSON_UNESCAPED_UNICODE));
            T::same($art === 'kb_entry' ? '0' : 'draft', (string) ($zeile['is_active'] ?? $zeile['status']), 'nicht öffentlich');
            $pdo->exec("DELETE FROM {$tabellen[$art]} WHERE id = {$zeile['id']}");
        });
    }
}

T::run('A45-0-Z2-05: Konten ohne Recht am Eintrag', static function () use ($neu, $autor, $oeffne, $pdo, $site, $json): void {
    $eigen = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'autor'")->fetchColumn();
    $f = $oeffne('content_entry', $neu('content_entry', ['author_id' => $eigen, 'status' => 'draft']), $autor);
    $pdo->exec("DELETE FROM cms_content_entries WHERE id = {$f->id}");
    $f->druecke('Speichern', ['title' => 'Vom Autor']);
    T::check(!$f->erledigt && $f->wert('title') === 'Vom Autor', 'eigener Entwurf: Eingaben bleiben auch ohne Arbeitsfassung');
    // Ein fremder Eintrag ist nicht gelöscht; die Ablehnung verrät nichts und bietet kein Formular an.
    $f = $oeffne('content_entry', $neu('content_entry', ['author_id' => $eigen, 'status' => 'draft']), $autor);
    $pdo->exec("UPDATE cms_content_entries SET author_id = 1, title = 'Jetzt fremd' WHERE id = {$f->id}");
    $f->druecke('Speichern', ['title' => 'Untergeschoben']);
    T::check(!str_contains($f->html, 'endgültig gelöscht') && $pdo->query("SELECT title FROM cms_content_entries WHERE id = {$f->id}")->fetchColumn() === 'Jetzt fremd', 'fremder Eintrag: abgelehnt wie bisher');
});
