<?php
/**
 * content-drafts-editor: Arbeitsfassung im Beitragseditor (4.5.0) über echte Anfragen an eine frische Installation, ohne JavaScript.
 *
 * Der Helfer liest das ausgelieferte Formular und schickt es ab, wie es ein Browser täte: alle Felder in der Reihenfolge des Dokuments,
 * dazu die gedrückte Schaltfläche. Die Dienste darunter prüft content-drafts, die Bedienung mit JavaScript browser.cjs (braucht node mit playwright).
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

/** Ein geöffnetes Editorfenster. */
final class Fenster
{
    public static LiveSite $site;
    public string $html = '';
    public int $status = 0;
    public string $ziel = '';
    /** @var list<array{string, string}> Name und Wert in Dokumentreihenfolge */
    private array $felder = [];
    /** @var list<array{text: string, name: string, wert: string, stelle: int}> */
    public array $knoepfe = [];
    private string $api = '';

    public function __construct(public readonly int $id, public readonly string $jar, string $sprache = 'de')
    {
        $this->lies(self::$site->request("/admin/posts?action=edit&id={$id}" . ($sprache === 'en' ? '&lang=en' : ''), $jar));
    }

    /** @param array{status: int, body: string, location: string} $antwort */
    private function lies(array $antwort): void
    {
        [$this->status, $this->html, $this->ziel] = [$antwort['status'], $antwort['body'], $antwort['location']];
        if ($this->status !== 200) {
            return;
        }
        [$this->felder, $this->knoepfe] = [[], []];
        preg_match('/data-api-token="([^"]+)"/', $this->html, $treffer);
        $this->api = $treffer[1] ?? '';
        $dokument = \Dom\HTMLDocument::createFromString($this->html, LIBXML_NOERROR);
        $formular = $dokument->getElementById('postForm');
        foreach ($formular === null ? [] : $dokument->querySelectorAll('input, select, textarea, button') as $feld) {
            $gehoert = $feld->hasAttribute('form') ? $feld->getAttribute('form') === 'postForm' : $formular->contains($feld);
            if (!$gehoert || $feld->hasAttribute('disabled')) {
                continue;
            }
            $name = (string) $feld->getAttribute('name');
            $art = strtolower((string) $feld->getAttribute('type'));
            if ($feld->tagName === 'BUTTON') {
                if ($art !== 'button' && !$feld->hasAttribute('hidden')) {
                    $this->knoepfe[] = ['text' => trim((string) preg_replace('/\s+/', ' ', $feld->textContent)), 'name' => $name, 'wert' => (string) $feld->getAttribute('value'), 'stelle' => count($this->felder)];
                }
            } elseif ($name === '' || in_array($art, ['submit', 'file', 'button'], true) || (in_array($art, ['checkbox', 'radio'], true) && !$feld->hasAttribute('checked'))) {
                continue;
            } elseif ($feld->tagName === 'SELECT') {
                $gewaehlt = iterator_to_array($feld->querySelectorAll('option[selected]'));
                foreach ($gewaehlt !== [] || $feld->hasAttribute('multiple') ? $gewaehlt : [$feld->querySelector('option')] as $option) {
                    $this->felder[] = [$name, (string) ($option?->hasAttribute('value') ? $option->getAttribute('value') : $option?->textContent)];
                }
            } else {
                $this->felder[] = [$name, $feld->tagName === 'TEXTAREA' ? $feld->textContent : (string) ($feld->hasAttribute('value') ? $feld->getAttribute('value') : (in_array($art, ['checkbox', 'radio'], true) ? 'on' : ''))];
            }
        }
    }

    public function wert(string $name): string
    {
        foreach (array_reverse($this->felder) as [$feld, $wert]) {
            if ($feld === $name) {
                return $wert;
            }
        }

        return '';
    }

    /** Sichtbare Schaltflächen der Kopfzeile. @return list<string> */
    public function kopf(): array
    {
        return array_values(array_map(static fn (array $knopf): string => $knopf['text'], array_filter($this->knoepfe, static fn (array $knopf): bool => in_array($knopf['name'], ['', 'save_target', 'publish_intent'], true) && $knopf['stelle'] === 0)));
    }

    public function text(): string
    {
        $formular = explode('</form>', explode('id="postForm"', $this->html, 2)[1] ?? '', 2)[0];

        return html_entity_decode((string) preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', $formular))), ENT_QUOTES);
    }

    /** @param array<string, string> $eingaben @param list<string> $ohne */
    private function absenden(array $eingaben, ?array $knopf, array $ohne = []): string
    {
        $paare = $this->felder;
        if ($knopf !== null && $knopf['name'] !== '') {
            array_splice($paare, $knopf['stelle'], 0, [[$knopf['name'], $knopf['wert']]]);
        }
        $teile = [];
        foreach ($paare as [$name, $wert]) {
            if (!array_key_exists($name, $eingaben) && !in_array($name, $ohne, true)) {
                $teile[] = rawurlencode($name) . '=' . rawurlencode($wert);
            }
        }
        foreach ($eingaben as $name => $wert) {
            $teile[] = rawurlencode($name) . '=' . rawurlencode($wert);
        }

        return implode('&', $teile);
    }

    /** @param array<string, string> $eingaben @param list<string> $ohne */
    public function druecke(string $beschriftung, array $eingaben = [], array $ohne = []): self
    {
        $knopf = array_values(array_filter($this->knoepfe, static fn (array $knopf): bool => $knopf['text'] === $beschriftung))[0] ?? null;
        T::check($knopf !== null, 'Schaltfläche „' . $beschriftung . '“ ist da', implode(' | ', array_column($this->knoepfe, 'text')));
        parse_str($this->absenden($eingaben, $knopf, $ohne), $post);
        $this->lies(self::$site->request('/admin/posts', $this->jar, $post));
        if (in_array($this->status, [302, 303], true)) {
            $this->lies(self::$site->request($this->ziel, $this->jar));
        }

        return $this;
    }

    /** @param array<string, string> $eingaben @param list<string> $ohne @return array{status: int, data: array<string, mixed>} */
    public function autosave(array $eingaben = [], array $ohne = []): array
    {
        parse_str($this->absenden($eingaben, null, $ohne), $post);

        return $this->api('autosave', $post);
    }

    /** Antwort des automatischen Speicherns, wie content-draft.js sie in das Formular schreibt. @param array<string, mixed> $daten */
    public function uebernimm(array $daten): self
    {
        foreach ($this->felder as $nummer => [$name]) {
            if (in_array($name, ['draft_version', 'draft_read'], true) && isset($daten[$name])) {
                $this->felder[$nummer][1] = (string) $daten[$name];
            }
        }

        return $this;
    }

    /** @param array<string, mixed> $post @return array{status: int, data: array<string, mixed>} */
    public function api(string $aktion, array $post = []): array
    {
        $antwort = self::$site->request('/admin/post-editor-api', $this->jar, ['action' => $aktion, 'csrf_token' => $this->api] + $post + ['post_id' => (string) $this->id]);

        return ['status' => $antwort['status'], 'data' => json_decode($antwort['body'], true) ?: []];
    }
}

$site = Fenster::$site = LiveSite::start('fassungeditor');
$pdo = $site->pdo();
$site->request('/');
$anna = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$berndId = $site->createUser('bernd', 'Pruef-Kennwort-2!', 'admin');
$bernd = (string) $site->login('bernd', 'Pruef-Kennwort-2!');
// Der erste Aufruf der Liste legt die Standardkategorien an.
$site->request('/admin/posts', $anna);
$adminId = (int) $pdo->query("SELECT id FROM cms_users WHERE username = '" . LiveSite::ADMIN_USER . "'")->fetchColumn();
$pdo->exec("UPDATE cms_users SET display_name = 'Anna Beispiel' WHERE id = {$adminId}");
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
$pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json) VALUES (1000, 'Angaben', 'angaben', '[\"post\"]')");
$pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1000, 'Hinweis', 'hinweis', 'text'), (1000, 'Zahl', 'zahl', 'number')");

$json = static fn (string ...$absaetze): string => (string) json_encode(['time' => 1, 'blocks' => array_map(
    static fn (string $text): array => ['id' => 'b' . substr(md5($text), 0, 9), 'type' => 'paragraph', 'data' => ['text' => $text]],
    $absaetze
), 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$kategorie = (int) $pdo->query("SELECT id FROM cms_post_categories WHERE slug = 'microsoft-365'")->fetchColumn();
$neu = static function (array $anders = []) use ($pdo, $json, $adminId, $kategorie): int {
    static $nummer = 0;
    $n = ++$nummer;
    $werte = $anders + [
        'title' => "Bestand {$n}", 'title_en' => "Existing {$n}", 'slug' => "bestand-{$n}", 'slug_en' => "existing-{$n}", 'content' => $json("Alter Text {$n}"), 'content_en' => $json("Old text {$n}"),
        'excerpt' => 'Alter Auszug', 'excerpt_en' => 'Old excerpt', 'featured_image' => '/uploads/alt.png', 'status' => 'published', 'author_id' => $adminId, 'category_id' => $kategorie, 'tags' => '',
        'meta_title' => 'Alter Metatitel', 'meta_description' => str_repeat('Beschreibung mit genug Zeichen. ', 4), 'post_template' => 'default', 'published_at' => '2024-02-03 04:05:06', 'updated_at' => '2024-01-02 03:04:05',
    ];
    $pdo->prepare('INSERT INTO cms_posts (' . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));
    $id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO cms_post_category_rel (post_id, category_id) VALUES ({$id}, {$kategorie})");

    return $id;
};
$zeile = static fn (int $id): array => $pdo->query("SELECT * FROM cms_posts WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC) ?: [];
$fassung = static function (int $id) use ($pdo): ?array {
    $zeile = $pdo->query("SELECT * FROM cms_content_drafts WHERE entity_type = 'post' AND entity_id = {$id}")->fetch(PDO::FETCH_ASSOC);

    // Die Inhalte als Feld; als Text machten sie jede Fehlermeldung unlesbar.
    return $zeile !== false ? ['felder' => json_decode((string) $zeile['fields_json'], true)] + array_diff_key($zeile, ['fields_json' => 1, 'base_json' => 1]) : null;
};
$frei = static fn () => $pdo->exec('UPDATE cms_content_edit_locks SET user_id = 0');

T::run('Schaltflächen je Zustand', static function () use ($neu, $anna, $fassung): void {
    $offen = new Fenster($neu(), $anna);
    T::same(['Aktualisieren', 'Als Arbeitsfassung speichern'], $offen->kopf(), 'veröffentlicht ohne Fassung');
    T::check(str_contains($offen->html, 'id="contentDraftPanel" aria-labelledby="contentDraftTitle" hidden'), 'Hinweis bleibt verborgen');

    $geplant = new Fenster($neu(['published_at' => date('Y-m-d H:i:s', time() + 864000)]), $anna);
    T::same(['Aktualisieren', 'Als Arbeitsfassung speichern'], array_slice($geplant->kopf(), 0, 2), 'geplant ohne Fassung');
    $privat = new Fenster($neu(['status' => 'private']), $anna);
    T::same(['Aktualisieren', 'Als Arbeitsfassung speichern'], array_slice($privat->kopf(), 0, 2), 'privat ohne Fassung');
    $entwurf = new Fenster($neu(['status' => 'draft']), $anna);
    T::same(['Speichern', 'Planen', 'Veröffentlichen'], $entwurf->kopf(), 'Entwurf wie bisher');
    T::check(!str_contains($entwurf->html, 'draft_version') && !str_contains($entwurf->html, 'contentDraftPanel'), 'Entwurf: nichts von Arbeitsfassungen');

    $geplant->druecke('Als Arbeitsfassung speichern', ['title' => 'Später']);
    T::same(['Änderungen übernehmen', 'Arbeitsfassung speichern', 'Planen', 'Veröffentlichen'], $geplant->kopf(), 'geplant mit Fassung');
    T::check(str_contains($geplant->text(), 'Der gespeicherte Beitrag bleibt unverändert, bis du die Änderungen übernimmst.') && !str_contains($geplant->text(), 'Besucher sehen'), 'geplant: kein Satz über Besucher');
    $privat->druecke('Als Arbeitsfassung speichern', ['title' => 'Intern']);
    T::same(['Änderungen übernehmen', 'Arbeitsfassung speichern', 'Planen', 'Veröffentlichen'], $privat->kopf(), 'privat mit Fassung');
    T::check(!str_contains($privat->text(), 'Besucher sehen'), 'privat: kein Satz über Besucher');
    $offen->druecke('Als Arbeitsfassung speichern', ['title' => 'Offen']);
    T::check(preg_match('/<a hidden[^>]*id="postPreviewButton"/', $offen->html) === 1 && str_contains($offen->text(), 'Veröffentlichte Fassung ansehen'), 'mit Fassung keine „Vorschau“, die etwas anderes zeigt als der Editor');
    T::check(str_contains($geplant->text(), 'Zum Termin erscheint die gespeicherte Fassung, nicht die Arbeitsfassung.'), 'Satz zum Termin');
    T::same('Später', $fassung($geplant->id)['felder']['title'], 'gespeichert');
});

T::run('Speichern, weiterarbeiten, veröffentlichen', static function () use ($neu, $anna, $fassung, $zeile, $json, $site, $pdo): void {
    $id = $neu();
    $vorher = $zeile($id);
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', [
        'title' => 'Neuer Titel', 'slug' => 'neuer-slug', 'content' => $json('Neuer Text'), 'tags' => 'Alpha, Beta', 'meta_title' => 'Neuer Metatitel', 'expires_date' => '2099-05-06', 'expires_time' => '07:08', 'review_due_date' => '2098-01-02',
        'og_title' => 'Neuer OG-Titel', 'custom_fields[hinweis]' => 'Neuer Hinweis',
    ]);
    T::check(str_contains($f->html, 'Arbeitsfassung gespeichert. Die veröffentlichte Fassung bleibt unverändert.'), 'Meldung');
    T::same($vorher, $zeile($id), 'Beitrag unverändert');
    T::same(['Änderungen veröffentlichen', 'Arbeitsfassung speichern'], $f->kopf(), 'Schaltflächen mit Fassung');
    T::check(preg_match('/Du bearbeitest die Arbeitsfassung\. Besucher sehen weiter die veröffentlichte Fassung\. Zuletzt gespeichert am \d\d\.\d\d\.\d{4} \d\d:\d\d von Anna Beispiel\./', $f->text()) === 1, 'Hinweis mit Datum und Name', $f->text());
    foreach (['title' => 'Neuer Titel', 'slug' => 'neuer-slug', 'meta_title' => 'Neuer Metatitel', 'expires_date' => '2099-05-06', 'expires_time' => '07:08', 'review_due_date' => '2098-01-02', 'og_title' => 'Neuer OG-Titel', 'custom_fields[hinweis]' => 'Neuer Hinweis', 'publish_date' => '2024-02-03', 'status' => 'published'] as $feld => $soll) {
        T::same($soll, $f->wert($feld), 'Editor zeigt die Fassung: ' . $feld);
    }
    T::check(str_contains($f->wert('content'), 'Neuer Text') && str_contains($f->wert('content_en'), 'Old text'), 'Texte beider Sprachen');
    T::check(str_contains($f->html, '/blog/' . $vorher['slug'] . '" target="_blank"') && !str_contains($f->html, '/blog/neuer-slug"'), 'Link führt zur veröffentlichten Adresse');
    T::check(str_contains($f->text(), 'Unterschiede ansehen') && str_contains($f->text(), '[Entfernt: Bestand ] [Hinzugefügt: Neuer ]'), 'Unterschiede ohne JavaScript lesbar');
    T::check(str_contains($f->text(), 'Diese Schlagwörter werden beim Veröffentlichen neu angelegt: Alpha, Beta.'), 'neue Schlagwörter genannt');
    T::check(str_contains($site->request('/blog/' . $vorher['slug'])['body'], $vorher['title']) && !str_contains($site->request('/blog/' . $vorher['slug'])['body'], 'Neuer Titel'), 'Besucher sehen die veröffentlichte Fassung');

    $f->druecke('Arbeitsfassung speichern', ['tags' => '']);
    T::same(['', ''], [$f->wert('tags'), $fassung($id)['felder']['tags']], 'entfernte Schlagwörter kommen nicht zurück');
    $f->druecke('Änderungen veröffentlichen', ['excerpt' => 'Neuer Auszug']);
    $nachher = $zeile($id);
    T::same(['Neuer Titel', 'neuer-slug', 'Neuer Auszug', 'published', $vorher['published_at'], null], [$nachher['title'], $nachher['slug'], $nachher['excerpt'], $nachher['status'], $nachher['published_at'], $fassung($id)], 'alles veröffentlicht, Fassung weg');
    T::same('2099-05-06 07:08:00', $nachher['expires_at'], 'Ablaufdatum');
    T::same(['Aktualisieren', 'Als Arbeitsfassung speichern'], $f->kopf(), 'wieder ohne Fassung');
    T::check((int) $pdo->query("SELECT COUNT(*) FROM cms_redirect_rules WHERE source_path LIKE '%" . $vorher['slug'] . "%'")->fetchColumn() > 0, 'Weiterleitung erst jetzt');

    $f->druecke('Als Arbeitsfassung speichern');
    T::check(str_contains($f->html, 'Keine Änderungen gegenüber der veröffentlichten Fassung.') && $fassung($id) === null, 'ohne Änderung keine Fassung');
    $f->druecke('Aktualisieren', ['title' => 'Sofort sichtbar']);
    T::same(['Sofort sichtbar', null], [$zeile($id)['title'], $fassung($id)], 'Direktes Aktualisieren wie bisher');
});

T::run('Verwerfen', static function () use ($neu, $anna, $fassung, $zeile): void {
    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Weg damit']);
    T::check(str_contains($f->text(), 'Arbeitsfassung verwerfen? Die veröffentlichte Fassung bleibt unverändert.'), 'Rückfrage ohne JavaScript');
    $titel = $zeile($id)['title'];
    $f->druecke('Ja, verwerfen');
    T::same([null, $titel, $titel], [$fassung($id), $zeile($id)['title'], $f->wert('title')], 'Fassung weg, Editor zeigt den Beitrag');
    T::check(str_contains($f->html, 'Arbeitsfassung verworfen.'), 'Meldung');

    // Ein zweites Fenster zeigt noch die verworfene Fassung: „Änderungen veröffentlichen“ fragt nach.
    $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Zweiter Versuch']);
    $zweites = new Fenster($id, $anna);
    $f->druecke('Ja, verwerfen');
    $zweites->druecke('Änderungen veröffentlichen');
    T::check($titel === $zeile($id)['title'] && str_contains($zweites->html, 'inzwischen verworfen oder veröffentlicht') && $zweites->wert('title') === 'Zweiter Versuch', 'verworfene Fassung wird nicht aus Versehen veröffentlicht');
    $zweites->druecke('Aktualisieren');
    T::check($titel === $zeile($id)['title'] && str_contains($zweites->html, 'draft_input_choice[title]'), 'auch der zweite Klick übernimmt nichts ohne Auswahl');
    $zweites->druecke('Aktualisieren', ['draft_input_choice[title]' => 'mine']);
    T::same(['Zweiter Versuch', null], [$zeile($id)['title'], $fassung($id)], 'mit Auswahl gilt die Eingabe');
});

T::run('T450-14: zwei Personen, Deutsch und Englisch', static function () use ($neu, $anna, $bernd, $fassung, $json, $frei, $berndId, $adminId): void {
    $id = $neu();
    $a = new Fenster($id, $anna);
    $frei();
    $b = new Fenster($id, $bernd, 'en');
    $frei();
    $a->druecke('Als Arbeitsfassung speichern', ['title' => 'Deutsch neu', 'content' => $json('Deutscher Text')]);
    T::same(200, $a->status, 'Anna speichert');
    $frei();
    $b->druecke('Als Arbeitsfassung speichern', ['title_en' => 'English new', 'content_en' => $json('English text')]);
    $f = $fassung($id);
    T::same(['Deutsch neu', 'English new'], [$f['felder']['title'], $f['felder']['title_en']], 'beide Texte stehen in der Fassung');
    T::check(str_contains($f['felder']['content'], 'Deutscher Text') && str_contains($f['felder']['content_en'], 'English text') && !str_contains($b->html, 'data-draft-question'), 'keine Rückfrage');
    T::same([$adminId, $berndId], array_map(intval(...), json_decode((string) $f['editors_json'], true)), 'alle Bearbeiter gemerkt');
});

T::run('T450-15: dieselbe Angabe', static function () use ($neu, $anna, $bernd, $fassung, $frei, $zeile): void {
    $id = $neu();
    $a = new Fenster($id, $anna);
    $frei();
    $b = new Fenster($id, $bernd);
    $frei();
    $a->druecke('Als Arbeitsfassung speichern', ['title' => 'Von Anna', 'excerpt' => 'Auszug Anna']);
    $frei();
    $auto = $b->autosave(['title' => 'Von Bernd']);
    T::same([409, 'draft_conflict'], [$auto['status'], $auto['data']['code'] ?? ''], 'Autosave meldet den Konflikt');
    $b->druecke('Als Arbeitsfassung speichern', ['title' => 'Von Bernd', 'excerpt' => 'Auszug Bernd', 'meta_title' => 'Meta Bernd']);
    T::same(['Von Anna', 'Von Bernd', 'Meta Bernd'], [$fassung($id)['felder']['title'], $b->wert('title'), $b->wert('meta_title')], 'nichts überschrieben, Eingaben im Editor');
    T::same(2, preg_match_all('/<legend class="cms-draft-choice__legend">([^<]+)/', $b->html, $felder), 'Frage nur zu den beiden Feldern: ' . implode(', ', $felder[1]));
    $b->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'mine', 'draft_input_choice[excerpt]' => 'theirs']);
    $felder = $fassung($id)['felder'];
    T::same(['Von Bernd', 'Auszug Anna', 'Meta Bernd'], [$felder['title'], $felder['excerpt'], $felder['meta_title']], 'Auswahl je Feld');
    T::check($zeile($id)['title'] !== 'Von Bernd', 'Beitrag unverändert');
});

T::run('Bearbeitungssperre', static function () use ($neu, $anna, $bernd, $fassung, $frei): void {
    $id = $neu();
    $frei();
    new Fenster($id, $anna);
    $b = new Fenster($id, $bernd);
    T::same([409, 'edit_conflict'], [($auto = $b->autosave(['title' => 'X']))['status'], $auto['data']['code'] ?? ''], 'Autosave schreibt nicht in den Inhalt einer anderen Person');
    $b->druecke('Als Arbeitsfassung speichern', ['title' => 'Übernommen']);
    T::check($fassung($id) === null && str_contains($b->html, 'data-edit-conflict'), 'angehalten');
    $b->druecke('Übernehmen und meine Fassung speichern');
    T::same(['Übernommen', ['Änderungen veröffentlichen', 'Arbeitsfassung speichern']], [$fassung($id)['felder']['title'] ?? '', $b->kopf()], '„Trotzdem speichern“ behält das Ziel Arbeitsfassung');
});

T::run('T450-18: veröffentlichte Fassung inzwischen geändert', static function () use ($neu, $anna, $pdo, $fassung, $zeile): void {
    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Titel der Fassung', 'excerpt' => 'Auszug der Fassung']);
    $pdo->exec("UPDATE cms_posts SET title = 'Titel live', meta_title = 'Meta live', views = views + 5 WHERE id = {$id}");
    $f = new Fenster($id, $anna);
    T::same(1, preg_match_all('/<legend class="cms-draft-choice__legend">([^<]+)/', $f->html, $felder), 'Frage nur zum Titel: ' . implode(', ', $felder[1]));
    T::same(['Titel der Fassung', 'Meta live'], [$f->wert('title'), $f->wert('meta_title')], 'Eingaben bleiben, das andere Feld ist still übernommen');
    $f->druecke('Änderungen veröffentlichen', ['excerpt' => 'Noch ein Auszug']);
    T::same(['Titel live', 'Noch ein Auszug'], [$zeile($id)['title'], $f->wert('excerpt')], 'ohne Auswahl wird nichts veröffentlicht, Eingaben bleiben');
    $f->druecke('Änderungen veröffentlichen', ['draft_choice[title]' => 'published']);
    T::same(['Titel live', 'Noch ein Auszug', 'Meta live', null], [$zeile($id)['title'], $zeile($id)['excerpt'], $zeile($id)['meta_title'], $fassung($id)], 'Auswahl und Veröffentlichen in einem Schritt');

    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Bleibt']);
    $pdo->exec("UPDATE cms_posts SET title = 'Titel live' WHERE id = {$id}");
    $f = new Fenster($id, $anna);
    $f->druecke('Auswahl speichern', ['draft_choice[title]' => 'draft']);
    T::check(!str_contains($f->html, 'data-draft-question') && $fassung($id)['felder']['title'] === 'Bleibt', 'Arbeitsfassung behalten');
});

T::run('T450-19: Autosave', static function () use ($neu, $anna, $bernd, $fassung, $zeile, $pdo, $frei): void {
    foreach (['veröffentlicht' => [], 'geplant' => ['published_at' => date('Y-m-d H:i:s', time() + 864000)], 'privat' => ['status' => 'private']] as $name => $anders) {
        $id = $neu($anders);
        $vorher = $zeile($id);
        $f = new Fenster($id, $anna);
        $ohne = $f->autosave();
        T::same([200, null, null], [$ohne['status'], $ohne['data']['draft'], $fassung($id)], $name . ': ohne Änderung keine Fassung');
        $mit = $f->autosave(['title' => 'Zwischenstand']);
        T::same(['draft', 'Zwischenstand'], [$mit['data']['mode'] ?? '', $fassung($id)['felder']['title'] ?? ''], $name . ': Zwischenstand in der Fassung');
        T::check(str_contains((string) ($mit['data']['draft']['info'] ?? ''), 'Du bearbeitest die Arbeitsfassung.'), $name . ': Hinweis für den Editor');
        T::same($vorher, $zeile($id), $name . ': Beitrag unverändert');
    }
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_post_revisions WHERE post_id = {$id}")->fetchColumn(), 'keine Revision');
    $stand = $fassung($id);
    $frei();
    $b = new Fenster($id, $bernd);
    $pdo->exec("UPDATE cms_content_drafts SET updated_at = '2024-01-01 00:00:00' WHERE entity_id = {$id}");
    $b->autosave();
    $danach = $fassung($id);
    T::same([$stand['version'], $stand['editors_json'], $stand['updated_by'], '2024-01-01 00:00:00'], [$danach['version'], $danach['editors_json'], $danach['updated_by'], $danach['updated_at']], 'ohne eigene Änderung bleiben Version, Bearbeiter und Datum');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'content.draft_saved' AND entity_id = {$id}")->fetchColumn(), 'Autosave ohne Protokolleintrag');

    // Nach dem Autosave „Aktualisieren“ in demselben Fenster: der ganze Text wird öffentlich.
    $id = $neu();
    $f = new Fenster($id, $anna);
    $f->uebernimm($f->autosave(['title' => 'Halb fertig'])['data']);
    $f->druecke('Aktualisieren', ['title' => 'Ganz fertig']);
    T::same(['Ganz fertig', null], [$zeile($id)['title'], $fassung($id)], 'Aktualisieren nach Autosave');
    $f = new Fenster($id, $anna);
    $f->autosave(['title' => 'Ohne Antwort']);
    $f->druecke('Aktualisieren', ['title' => 'Trotzdem fertig']);
    T::same(['Trotzdem fertig', null], [$zeile($id)['title'], $fassung($id)], 'auch wenn die Antwort des Autosaves verloren ging');
});

T::run('Fenster von vor dem Update', static function () use ($neu, $anna, $zeile, $fassung): void {
    $id = $neu();
    $f = new Fenster($id, $anna);
    $alt = $f->autosave(['title' => 'Alter Autosave'], ['draft_version']);
    T::same(['revision', null], [$alt['data']['mode'] ?? '', $fassung($id)], 'Autosave sichert weiter als Revision');
    $f->druecke('Aktualisieren', ['title' => 'Aus altem Fenster'], ['draft_version', 'save_target']);
    T::same('Aus altem Fenster', $zeile($id)['title'], 'speichert direkt');
});

T::run('Status und Termine neben der Fassung', static function () use ($neu, $anna, $zeile, $fassung): void {
    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Mit Termin', 'publish_date' => '2023-01-02']);
    T::check(str_contains($f->html, 'Status, Termine und Freigabeangaben gehören nicht zur Arbeitsfassung.') && $f->wert('publish_date') === '2024-02-03', 'Hinweis statt stiller Verlust');
    $f->druecke('Änderungen veröffentlichen', ['publish_date' => '2023-01-02', 'publish_time' => '03:04']);
    T::same(['Mit Termin', '2023-01-02 03:04', null], [$zeile($id)['title'], substr((string) $zeile($id)['published_at'], 0, 16), $fassung($id)], 'Inhalt und Termin zusammen');

    $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Zurück zum Entwurf']);
    $f->druecke('Änderungen veröffentlichen', ['status' => 'draft']);
    T::same(['Zurück zum Entwurf', 'draft', null], [$zeile($id)['title'], $zeile($id)['status'], $fassung($id)], 'zurückgezogen, Text übernommen');

    $id = $neu(['status' => 'private', 'featured_image' => '']);
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Checkliste fehlt']);
    $f->druecke('Änderungen übernehmen', ['status' => 'published', 'excerpt' => 'Eben getippt']);
    T::same(['private', 'Eben getippt', 'Eben getippt'], [$zeile($id)['status'], $f->wert('excerpt'), $fassung($id)['felder']['excerpt']], 'abgelehnt: Beitrag unverändert, Eingaben in Editor und Fassung');
    T::check(str_contains($f->html, 'Deine Eingaben sind in der Arbeitsfassung gespeichert.'), 'Meldung sagt, wo der Text ist');
});

T::run('Leere und halb getippte eigene Felder', static function () use ($neu, $anna, $zeile, $fassung): void {
    $eigene = static fn (int $id): array => json_decode((string) $zeile($id)['custom_fields_json'], true)['fields'] ?? [];
    $id = $neu(['custom_fields_json' => '{"v":1,"fields":{"hinweis":"alt","zahl":5}}']);
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['custom_fields[hinweis]' => '', 'title' => 'Ohne Hinweis']);
    T::same('', $f->wert('custom_fields[hinweis]'), 'geleertes Feld bleibt im Editor leer');
    $f->druecke('Änderungen veröffentlichen');
    T::same(['zahl' => 5], $eigene($id), 'geleertes Feld ist nach dem Veröffentlichen weg');

    $f->druecke('Als Arbeitsfassung speichern', ['custom_fields[zahl]' => '77']);
    $auto = $f->autosave(['custom_fields[zahl]' => 'sieben', 'title' => 'Halb getippt']);
    T::same([200, 77, 'Halb getippt'], [$auto['status'], $fassung($id)['felder']['custom_fields']['zahl'] ?? null, $fassung($id)['felder']['title']], 'halb getippte Zahl lässt den Wert der Fassung stehen');
    $f->uebernimm($auto['data']);
    $f->druecke('Änderungen veröffentlichen', ['custom_fields[zahl]' => '78', 'title' => 'Halb getippt']);
    T::same(['zahl' => 78], $eigene($id), 'fertig getippt');
});

T::run('Status und Termine inzwischen geändert', static function () use ($neu, $anna, $pdo, $zeile, $fassung): void {
    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Text neu']);
    $pdo->exec("UPDATE cms_posts SET status = 'private', published_at = '2030-01-02 03:04:00', planned_at = '2031-05-06 07:08:00' WHERE id = {$id}");
    $f->druecke('Änderungen veröffentlichen');
    $z = $zeile($id);
    T::same(['Text neu', 'private', '2030-01-02 03:04:00', '2031-05-06 07:08:00', null], [$z['title'], $z['status'], $z['published_at'], $z['planned_at'], $fassung($id)], 'Veröffentlichen lässt zurückgezogenen Status und verschobene Termine stehen');

    // Beide haben denselben Termin geändert: Rückfrage wie beim direkten Speichern
    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Text neu']);
    $pdo->exec("UPDATE cms_posts SET published_at = '2023-01-02 03:04:00' WHERE id = {$id}");
    $f->druecke('Änderungen veröffentlichen', ['publish_date' => '2022-01-01', 'publish_time' => '10:00']);
    T::check($zeile($id)['published_at'] === '2023-01-02 03:04:00' && str_contains($f->html, 'data-edit-conflict'), 'derselbe Termin auf beiden Seiten: Rückfrage');
    $f->druecke('Meine Fassung speichern');
    T::same(['Text neu', '2022-01-01 10:00:00'], [$zeile($id)['title'], $zeile($id)['published_at']], 'nach der Antwort gilt die Eingabe');
});

T::run('Kein Zwischenstand öffentlich', static function () use ($neu, $anna, $pdo, $zeile, $fassung): void {
    $pdo->exec('CREATE TABLE pruef_spur (post_id INT, title VARCHAR(255), status VARCHAR(20), published_at DATETIME NULL)');
    $pdo->exec('CREATE TRIGGER pruef_spur_schreiben AFTER UPDATE ON cms_posts FOR EACH ROW INSERT INTO pruef_spur VALUES (NEW.id, NEW.title, NEW.status, NEW.published_at)');
    $oeffentlich = static fn (int $id, string $titel): int => (int) $pdo->query("SELECT COUNT(*) FROM pruef_spur WHERE post_id = {$id} AND title = " . $pdo->quote($titel) . " AND status = 'published' AND (published_at IS NULL OR published_at <= NOW())")->fetchColumn();
    try {
        $id = $neu();
        $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Erst später']);
        $f->druecke('Änderungen veröffentlichen', ['publish_date' => '2098-01-02', 'publish_time' => '03:04']);
        T::same(['Erst später', '2098-01-02 03:04:00', null, 0], [$zeile($id)['title'], $zeile($id)['published_at'], $fassung($id), $oeffentlich($id, 'Erst später')], 'Termin in der Zukunft: neuer Text und Termin in einem Schritt');
        $id = $neu();
        $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Zurückgezogen']);
        $f->druecke('Änderungen veröffentlichen', ['status' => 'draft']);
        T::same(['draft', 0], [$zeile($id)['status'], $oeffentlich($id, 'Zurückgezogen')], 'auf Entwurf gesetzt: neuer Text war nie öffentlich');
        $id = $neu(['published_at' => '2097-01-01 00:00:00']);
        $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Jetzt sofort']);
        $f->druecke('Veröffentlichen');
        T::same(['Jetzt sofort', null, true], [$zeile($id)['title'], $fassung($id), $zeile($id)['published_at'] <= date('Y-m-d H:i:s', time() + 86400)], 'geplanten Beitrag mit Fassung sofort veröffentlichen');
        $id = $neu(['published_at' => '2097-01-01 00:00:00']);
        $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Neuer Termin']);
        $f->druecke('Planen', ['publish_date' => '2096-02-03', 'publish_time' => '04:05']);
        T::same(['Neuer Termin', '2096-02-03 04:05:00', null, 0], [$zeile($id)['title'], $zeile($id)['published_at'], $fassung($id), $oeffentlich($id, 'Neuer Termin')], 'neu planen mit Fassung');
    } finally {
        $pdo->exec('DROP TRIGGER pruef_spur_schreiben');
        $pdo->exec('DROP TABLE pruef_spur');
    }
});

T::run('Ungesehene Änderungen werden nicht mit veröffentlicht', static function () use ($neu, $anna, $bernd, $zeile, $fassung, $frei): void {
    $id = $neu();
    $titel = $zeile($id)['title'];
    $b = new Fenster($id, $bernd);
    $frei();
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Annas Entwurf']);
    $frei();
    $b->druecke('Aktualisieren', ['excerpt' => 'Bernds Auszug']);
    T::same([$titel, 'Alter Auszug', 'Annas Entwurf', 'Bernds Auszug'], [$zeile($id)['title'], $zeile($id)['excerpt'], $fassung($id)['felder']['title'], $fassung($id)['felder']['excerpt']], 'nichts öffentlich, beides steht in der Fassung');
    T::check(str_contains($b->html, 'data-draft-compare open'), 'Vergleich ist aufgeklappt');
    T::check(str_contains($b->html, 'die dein Editor bisher nicht gezeigt hat: Titel.') && $b->wert('title') === 'Annas Entwurf', 'Meldung nennt das Feld, der Editor zeigt es');
    $b->druecke('Änderungen veröffentlichen');
    T::same(['Annas Entwurf', 'Bernds Auszug', null], [$zeile($id)['title'], $zeile($id)['excerpt'], $fassung($id)], 'jetzt gesehen und veröffentlicht');

    // Englisch zählt auch
    $id = $neu();
    $b = new Fenster($id, $bernd);
    $frei();
    (new Fenster($id, $anna, 'en'))->druecke('Als Arbeitsfassung speichern', ['title_en' => 'Not ready']);
    $frei();
    $b->druecke('Aktualisieren', ['excerpt' => 'Bernds Auszug']);
    T::check($zeile($id)['title_en'] !== 'Not ready' && str_contains($b->html, 'Titel (Englisch)'), 'halb fertiges Englisch bleibt zurück');
});

T::run('Rückfrage nur zu wirklich geänderten Feldern', static function () use ($neu, $anna, $bernd, $fassung, $frei): void {
    $id = $neu();
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Erste Fassung', 'excerpt' => 'Erster Auszug', 'keywords' => 'eins']);
    $frei();
    $b = new Fenster($id, $bernd);
    $frei();
    (new Fenster($id, $anna))->druecke('Arbeitsfassung speichern', ['title' => 'Zweite Fassung', 'excerpt' => 'Zweiter Auszug']);
    $frei();
    (new Fenster($id, $anna))->druecke('Arbeitsfassung speichern', ['keywords' => 'zwei']);
    $frei();
    $eingaben = ['excerpt' => 'Bernds Auszug', 'meta_title' => 'Bernds Metatitel'];
    $b->druecke('Arbeitsfassung speichern', $eingaben);
    preg_match_all('/<legend class="cms-draft-choice__legend">([^<]+)/', $b->html, $felder);
    T::same(['Auszug'], $felder[1], 'nur das doppelt geänderte Feld');
    T::check(preg_match('/name="draft_input_choice\[[^>]*checked/', $b->html) === 0, 'keine Vorauswahl');
    $b->druecke('Auswahl speichern');
    T::check($fassung($id)['felder']['excerpt'] === 'Zweiter Auszug' && str_contains($b->html, 'draft_input_choice[excerpt]'), 'ohne Auswahl wird nichts überschrieben');
    $b->druecke('Auswahl speichern', ['draft_input_choice[excerpt]' => 'mine']);
    $stand = $fassung($id)['felder'];
    T::same(['Zweite Fassung', 'Bernds Auszug', 'zwei', 'Bernds Metatitel'], [$stand['title'], $stand['excerpt'], $stand['keywords'], $stand['meta_title']], 'Auswahl gilt, Annas übrige Änderungen bleiben');

    // Ein Fenster, das nach einem Autosave weiterläuft, darf den fremden Wert auch beim nächsten Mal nicht zurückdrehen.
    $id = $neu();
    $b = new Fenster($id, $bernd);
    $frei();
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Annas Titel']);
    $frei();
    foreach (['eins', 'eins zwei'] as $auszug) {
        $auto = $b->autosave(['excerpt' => $auszug]);
        $b->uebernimm($auto['data']);
        T::same([200, 'Annas Titel', $auszug], [$auto['status'], $fassung($id)['felder']['title'], $fassung($id)['felder']['excerpt']], 'Autosave „' . $auszug . '“ behält Annas Titel');
    }
});

T::run('Verspätetes Autosave', static function () use ($neu, $anna, $fassung, $zeile): void {
    $id = $neu();
    $f = new Fenster($id, $anna);
    $f->uebernimm($f->autosave(['title' => 'Alt eins'])['data']);
    $verspaetet = clone $f;
    $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Fertig']);
    $auto = $verspaetet->autosave(['title' => 'Alt zwei']);
    T::same([409, 'Fertig'], [$auto['status'], $fassung($id)['felder']['title']], 'überschreibt das Gespeicherte nicht');
    $verspaetet = clone $f;
    $f->druecke('Änderungen veröffentlichen', ['title' => 'Öffentlich']);
    $auto = $verspaetet->autosave(['title' => 'Alt drei']);
    T::same([409, null, 'Öffentlich'], [$auto['status'], $fassung($id), $zeile($id)['title']], 'legt nach dem Veröffentlichen keine neue Fassung an');
    $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Verworfen']);
    $offen = clone $f;
    $f->druecke('Ja, verwerfen');
    $auto = $offen->autosave();
    T::same([409, 'draft_missing', null], [$auto['status'], $auto['data']['code'] ?? '', $fassung($id)], 'verworfene Fassung kommt nicht zurück');
});

T::run('Alte Beiträge ohne eigene Änderung', static function () use ($neu, $anna, $fassung, $zeile, $pdo, $json): void {
    foreach ([
        'Slug mit Großbuchstaben' => ['slug' => 'Alter_Slug'], 'Titel mit HTML' => ['title' => 'Alt <b>fett</b>'], 'englischer Titel mit Umbruch' => ['title_en' => "Two\nlines"], 'unbekannte Vorlage' => ['post_template' => 'gibt-es-nicht'],
        'keine Vorlage' => ['post_template' => null], 'fremde Autorenadresse' => ['author_display_url' => 'ftp://alt.example/x'],
        'HTML statt Blöcken' => ['content' => '<p>Alt <strong>importiert</strong></p>'],
    ] as $fall => $anders) {
        $id = $neu($anders);
        $vorher = $zeile($id);
        $f = new Fenster($id, $anna);
        $auto = $f->autosave();
        T::same([200, null, null], [$auto['status'], $auto['data']['draft'] ?? null, $fassung($id)], $fall . ': Autosave legt keine Fassung an');
        $f->druecke('Als Arbeitsfassung speichern', ['excerpt' => 'Neu']);
        T::check(!str_contains($f->html, 'cms-draft-choice') && preg_match_all('/<dt class="cms-revision-fields__label">([^<]+)/', $f->html, $felder) === 1 && $felder[1] === ['Auszug'], $fall . ': nur die eigene Änderung zählt', implode(', ', $felder[1]));
        T::same($vorher, $zeile($id), $fall . ': Beitrag unverändert');
    }
    // Der Editor hat den Text beim Laden umgeschrieben, ohne dass jemand getippt hat.
    $id = $neu(['content' => '<p>Alt importiert</p>']);
    $f = new Fenster($id, $anna);
    $umgeschrieben = ['content' => $json('Alt importiert'), 'content_untouched' => '1'];
    $f->uebernimm($f->autosave($umgeschrieben)['data']);
    T::same(null, $fassung($id), 'nur umgeschriebener Text ist keine Änderung');
    $f->uebernimm($f->autosave($umgeschrieben + ['title' => 'Kurz anders'])['data']);
    T::check($fassung($id) !== null && $fassung($id)['felder']['content'] === '<p>Alt importiert</p>', 'der gespeicherte Text bleibt, wie er ist');
    $f->autosave($umgeschrieben);
    T::same(null, $fassung($id), 'Titel hin und zurück: Fassung wieder weg');

    // Links ersetzt, während die Fassung offen ist: keine Rückfrage zum Text, den niemand bearbeitet hat
    $id = $neu(['content' => $json('Siehe https://alt.example/')]);
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Anderer Titel']);
    $pdo->prepare('UPDATE cms_posts SET content = ? WHERE id = ?')->execute([$json('Siehe https://neu.example/'), $id]);
    $f->druecke('Änderungen veröffentlichen');
    T::check($zeile($id)['title'] === 'Anderer Titel' && str_contains((string) $zeile($id)['content'], 'neu.example'), 'ersetzter Link bleibt ohne Rückfrage erhalten', (string) $zeile($id)['content']);

    // Geändert ist nur die Ausrichtung: Der Vergleich zeigt keinen leeren Abschnitt.
    $absatz = static fn (bool $mittig): string => (string) json_encode(['time' => 1, 'blocks' => [['id' => 'abs0000001', 'type' => 'paragraph', 'data' => ['text' => 'Gleicher Text'], 'tunes' => $mittig ? ['alignment' => ['alignment' => 'center']] : []]], 'version' => '2.31.0']);
    $id = $neu(['content' => $absatz(false)]);
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['content' => $absatz(true)]);
    T::check($fassung($id) !== null && str_contains($f->text(), 'Nur Formatierung oder Einstellungen geändert'), 'Unterschied ohne sichtbaren Text wird benannt', mb_substr($f->text(), 0, 900));
});

T::run('Gelöschte Kategorie, abgelaufener Inhalt', static function () use ($neu, $anna, $pdo, $zeile, $fassung, $kategorie): void {
    $pdo->exec("INSERT INTO cms_post_categories (name, slug) VALUES ('Kurzlebig', 'kurzlebig')");
    $weg = (int) $pdo->lastInsertId();
    $id = $neu();
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Mit Kategorie', 'additional_category_ids[]' => (string) $weg]);
    $pdo->exec("DELETE FROM cms_post_categories WHERE id = {$weg}");
    $f = new Fenster($id, $anna);
    T::check(str_contains($f->text(), "Diese Kategorien gibt es nicht mehr, sie fallen beim Veröffentlichen weg: {$weg}."), 'gelöschte Kategorie genannt', $f->text());

    $pdo->exec("UPDATE cms_posts SET status = 'draft', expires_at = NULL WHERE id = {$id}");
    $f = new Fenster($id, $anna);
    T::same(['Änderungen übernehmen', 'Arbeitsfassung speichern'], $f->kopf(), 'Schaltflächen nach Ablauf');
    T::same('Mit Kategorie', $f->wert('title'), 'Fassung ist noch da');
    $auto = $f->autosave(['excerpt' => 'Nach Ablauf']);
    T::same(['draft', 'Nach Ablauf'], [$auto['data']['mode'] ?? '', $fassung($id)['felder']['excerpt']], 'Autosave bleibt in der Fassung');
    $f->uebernimm($auto['data']);
    T::check(str_contains($f->text(), 'Beim Übernehmen gilt der Status, der im Editor steht.'), 'Hinweis nennt den Status, der dann gilt');
    $f->druecke('Änderungen übernehmen', ['excerpt' => 'Nach Ablauf']);
    T::same(['draft', 'Mit Kategorie', 'Nach Ablauf', (string) $kategorie, null], [$zeile($id)['status'], $zeile($id)['title'], $zeile($id)['excerpt'], (string) $zeile($id)['category_id'], $fassung($id)], 'übernommen, nichts öffentlich');
});

T::run('Frühere Version in die Arbeitsfassung laden', static function () use ($neu, $anna, $pdo, $zeile, $fassung, $json): void {
    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Aktualisieren', ['title' => 'Zweiter Stand', 'content' => $json('Zweiter Text')]);
    $alt = $pdo->query("SELECT id, title FROM cms_post_revisions WHERE post_id = {$id} ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Dritter Stand', 'keywords' => 'bleibt']);
    $antwort = $f->api('restore', ['revision_id' => (string) $alt['id'], 'target' => 'draft', 'draft_version' => $f->wert('draft_version'), 'draft_read' => $f->wert('draft_read')]);
    T::same([200, $alt['title'], 'Zweiter Stand', 'bleibt'], [$antwort['status'], $fassung($id)['felder']['title'] ?? '', $zeile($id)['title'], $fassung($id)['felder']['keywords'] ?? ''], 'Version ersetzt die Texte der Fassung, der Beitrag bleibt');
    $f = new Fenster($id, $anna);
    T::check(str_contains($f->html, 'in die Arbeitsfassung geladen. Die veröffentlichte Fassung bleibt unverändert.'), 'Meldung nach dem Neuladen');
    T::check(str_contains($f->html, 'id="postRevisionDraftButton"') && str_contains($f->html, 'id="postRevisionRestoreButton"'), 'beide Schaltflächen im Vergleich');
    T::check(preg_match('/<noscript>(?:(?!<\/noscript>).)*name="_action" value="draft_revision:' . $alt['id'] . '"/s', $f->html) === 1, 'ohne JavaScript in der Liste');
    $vergleich = Fenster::$site->request('/admin/post-editor-api?action=draft_compare&post_id=' . $id, $anna);
    T::check($vergleich['status'] === 200 && str_contains($vergleich['body'], '"has_changes":true'), 'Vergleich für den Editor');
});

T::run('Englisch: kopieren und Sprachwechsel', static function () use ($neu, $anna, $zeile, $fassung, $json): void {
    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Frisch', 'content' => $json('Frischer Text')]);
    $en = new Fenster($id, $anna, 'en');
    T::same(['Frisch', $zeile($id)['title_en']], [$en->wert('title'), $en->wert('title_en')], 'englische Ansicht zeigt die Fassung');
    $kopieren = array_values(array_filter($en->knoepfe, static fn (array $knopf): bool => $knopf['wert'] === 'copy_de_to_en'))[0]['text'] ?? '';
    if ($kopieren !== '') {
        $en->druecke($kopieren);
        T::same('Frisch', $fassung($id)['felder']['title_en'], 'DE nach EN kopiert in der Fassung');
        T::check($zeile($id)['title_en'] !== 'Frisch', 'nichts öffentlich');
    }
});

T::run('Liste', static function () use ($neu, $anna, $site, $pdo): void {
    $ohne = $neu(['title' => 'Liste ohne']);
    $mit = $neu(['title' => 'Liste mit']);
    (new Fenster($mit, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Liste neu']);
    $html = $site->request('/admin/posts?search=Liste', $anna)['body'];
    $abschnitt = static fn (int $id): string => explode('</tr>', explode('data-edit-url="/admin/posts?action=edit&id=' . $id . '"', $html, 2)[1] ?? '', 2)[0];
    T::check(str_contains($abschnitt($mit), '>Arbeitsfassung</span>') && str_contains($abschnitt($mit), 'Liste mit'), 'Zusatz beim Status');
    T::check($abschnitt($ohne) !== '' && !str_contains($abschnitt($ohne), 'Arbeitsfassung'), 'ohne Fassung kein Zusatz');
});

T::run('T450-22: Größe', static function () use ($neu, $anna, $fassung): void {
    $gross = static fn (int $bytes): string => (string) json_encode(['time' => 1, 'blocks' => array_map(static fn (int $n): array => ['id' => 'g' . $n, 'type' => 'paragraph', 'data' => ['text' => $n . str_repeat(' Wort', 10000)]], range(1, max(1, intdiv($bytes, 50000)))), 'version' => '2.31.0']);
    // Nur diese Installation rechnet mit einer kleinen Grenze; die Einstellung der Datenbank gilt auch für andere.
    $vorspann = Fenster::$site->dir . '/private/live-prepend.php';
    $bisher = (string) file_get_contents($vorspann);
    file_put_contents($vorspann, $bisher . <<<'PHP'

spl_autoload_register(static function (string $klasse): void {
    if ($klasse === 'CMS\Services\Content\Drafts\ContentDraftService') {
        require_once ABSPATH . 'core/Services/Content/Drafts/ContentDraftService.php';
        (new ReflectionProperty($klasse, 'instance'))->setValue(null, new $klasse(null, null, 4194304));
    }
}, true, true);
PHP);
    try {
        $id = $neu();
        $f = new Fenster($id, $anna);
        $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Knapp darunter', 'content' => $gross(1500000)]);
        T::same('Knapp darunter', $fassung($id)['felder']['title'] ?? null, 'große Fassung gespeichert', mb_substr($f->text(), 0, 600));

        $id = $neu();
        $f = new Fenster($id, $anna);
        $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Zu groß', 'content' => $gross(5000000)]);
        T::check($fassung($id) === null && $f->status === 200 && str_contains($f->html, 'Die Arbeitsfassung ist zu groß für die Datenbank.'), 'klare Meldung statt Fehlerseite', mb_substr($f->text(), 0, 600));
        T::check($f->wert('title') === 'Zu groß' && strlen($f->wert('content')) > 4000000, 'Formular bleibt gefüllt');
    } finally {
        file_put_contents($vorspann, $bisher);
    }
});

T::run('T450-25: Skript in Titel und Block', static function () use ($neu, $anna, $bernd, $json, $pdo, $fassung, $frei): void {
    $boese = '<script>alert(1)</script><img src=x onerror=alert(2)>';
    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Titel ' . $boese, 'content' => $json('Text ' . $boese), 'excerpt' => $boese, 'keywords' => '"><script>alert(3)</script>']);
    // Auch, wenn schädlicher Text an der Bereinigung vorbei in die Tabelle kommt.
    $felder = $fassung($id)['felder'];
    $felder = array_replace($felder, ['title' => 'Titel ' . $boese, 'content' => $json('Text ' . $boese), 'excerpt' => $boese]);
    $pdo->prepare('UPDATE cms_content_drafts SET fields_json = ? WHERE entity_id = ?')->execute([json_encode($felder), $id]);
    $pdo->prepare('UPDATE cms_posts SET title = ? WHERE id = ?')->execute(['Live <script>alert(4)</script>', $id]);
    $f = new Fenster($id, $anna);
    T::check(str_contains($f->html, 'data-draft-question') && !preg_match('/<script>alert|<img src=x|onerror=alert\(2\)>(?!&)/', $f->html), 'Editor, Vergleich und Rückfrage geben nichts davon als HTML aus');
    $frei();
    $b = (new Fenster($id, $bernd))->druecke('Arbeitsfassung speichern', ['title' => 'B ' . $boese, 'draft_read' => 'title:000000000000']);
    T::check(str_contains($b->html, 'draft_input_choice[title]') && !str_contains($b->html, '<script>alert'), 'Rückfrage zu Eingaben ebenso');
    $vorschau = Fenster::$site->request('/admin/post-editor-api?action=draft_compare&post_id=' . $id, $anna);
    T::check(str_starts_with($vorschau['headers']['content-type'][0] ?? '', 'application/json'), 'Vergleich ist JSON');
});

require __DIR__ . '/fremde-staende.php';
require __DIR__ . '/mehrere-fenster.php';
require __DIR__ . '/rueckfragen.php';
require __DIR__ . '/zu-zweit.php';
require __DIR__ . '/stehende-eingaben.php';

T::run('Rechte', static function () use ($neu, $anna, $site, $zeile, $fassung): void {
    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Geheim']);
    $site->createUser('gast', 'Pruef-Kennwort-3!', 'member');
    $gast = (string) $site->login('gast', 'Pruef-Kennwort-3!');
    $antwort = $site->request('/admin/post-editor-api?action=draft_compare&post_id=' . $id, $gast);
    T::check($antwort['status'] !== 200 && !str_contains($antwort['body'], 'Geheim'), 'Mitglied sieht keinen Vergleich');
    $antwort = $site->request('/admin/post-editor-api?action=draft_compare&post_id=' . $id);
    T::check($antwort['status'] !== 200 && !str_contains($antwort['body'], 'Geheim'), 'ohne Anmeldung ebenso');
    $ohneToken = $site->request('/admin/posts', $anna, ['_action' => 'draft_discard', 'id' => (string) $id]);
    T::check($fassung($id) !== null, 'Verwerfen nur mit Token', (string) $ohneToken['status']);
});

T::run('Ohne die Tabelle', static function () use ($neu, $anna, $pdo, $zeile): void {
    $id = $neu();
    // Über die Anwendung, damit auch der gemerkte Stand des Schemas stimmt.
    $umbenennen = static fn (string $von, string $nach): string => Fenster::$site->runPhp("\\CMS\\Database::instance()->query('RENAME TABLE {$von} TO {$nach}');");
    $umbenennen('cms_content_drafts', 'cms_content_drafts_weg');
    try {
        $f = new Fenster($id, $anna);
        T::same(['Aktualisieren'], $f->kopf(), 'Editor wie in 4.4');
        T::same('revision', $f->autosave(['title' => 'Zwischenstand'])['data']['mode'] ?? '', 'Autosave als Revision');
        $f->druecke('Aktualisieren', ['title' => 'Ohne Tabelle']);
        T::same('Ohne Tabelle', $zeile($id)['title'], 'speichert direkt');
        T::same(200, Fenster::$site->request('/admin/posts', $anna)['status'], 'Liste');
    } finally {
        $umbenennen('cms_content_drafts_weg', 'cms_content_drafts');
    }
});

T::run('Englische Verwaltung', static function () use ($neu, $anna, $pdo, $site): void {
    $sprache = static function (string $wert) use ($pdo, $site): void {
        $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('language', '{$wert}', 1) ON DUPLICATE KEY UPDATE option_value = '{$wert}'");
        array_map(unlink(...), glob($site->dir . '/cache/*.cache') ?: []);
    };
    $id = $neu();
    $sprache('en');
    try {
        $f = new Fenster($id, $anna);
        T::same(['Update', 'Save as working copy'], $f->kopf(), 'ohne Fassung');
        $f->druecke($f->kopf()[1], ['title' => 'English admin']);
        T::same(['Publish changes', 'Save working copy'], $f->kopf(), 'mit Fassung');
        T::check(!str_contains(explode('</section>', explode('id="contentDraftPanel"', $f->html)[1] ?? '')[0], 'Arbeitsfassung'), 'Hinweis ohne deutsche Reste');
        preg_match('/<button[^>]*id="postRevisionDraftButton"[^>]*>/', $f->html, $knopf);
        preg_match_all('/data-(confirm-text|confirm-unsaved|confirm-cancel|confirm-label|loading)="([^"]*)"/', $knopf[0] ?? '', $texte);
        T::same(['The texts of this version replace the texts of the working copy. The published version stays unchanged. These changes in the working copy may be lost: Title.', 'Unsaved changes in the editor are lost.', 'Cancel', 'Loading version …', 'Yes, load'],
            array_values(array_replace(array_flip(['confirm-text', 'confirm-unsaved', 'confirm-cancel', 'loading', 'confirm-label']), array_combine($texte[1], $texte[2]))), 'Rückfrage beim Laden einer Version ganz auf Englisch');
        $f->druecke('Publish changes');
        $version = (string) $pdo->query("SELECT MIN(id) FROM cms_post_revisions WHERE post_id = {$id}")->fetchColumn();
        $antwort = $f->api('restore', ['revision_id' => $version, 'target' => 'draft', 'draft_version' => $f->wert('draft_version'), 'draft_read' => $f->wert('draft_read')]);
        T::check(preg_match('/^Version from \d\d\.\d\d\.\d{4} \d\d:\d\d loaded into the working copy\./', (string) ($antwort['data']['message'] ?? '')) === 1, 'Meldung ohne „Uhr“', json_encode($antwort['data']));
    } finally {
        $sprache('de');
    }
});

T::run('Bedienung im Browser', static function () use ($neu, $anna, $bernd, $pdo, $site): void {
    $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
    $probe = $node !== '' ? trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) : '';
    if ($probe !== 'ok') {
        T::info('Browserteil übersprungen: node mit playwright nicht verfügbar');

        return;
    }
    $konflikt = $neu();
    (new Fenster($konflikt, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Titel der Fassung']);
    $pdo->exec("UPDATE cms_posts SET title = 'Titel live' WHERE id = {$konflikt}");
    $gesperrt = $neu();
    new Fenster($gesperrt, $bernd);
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD, (string) $neu(), (string) $neu(), (string) $konflikt, (string) $neu(['content' => '<p>Alt <b>importiert</b></p><h2>Kapitel</h2><ul><li>Eins</li></ul>', 'post_template' => null]), (string) $gesperrt, (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
    $fertig = false;
    foreach ($zeilen as $zeile) {
        $ergebnis = json_decode($zeile, true);
        if (is_array($ergebnis) && isset($ergebnis['label'])) {
            T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) ($ergebnis['detail'] ?? ''));
        } elseif (is_array($ergebnis) && isset($ergebnis['info'])) {
            T::info($ergebnis['info']);
        } else {
            $fertig = $fertig || $zeile === 'fertig';
        }
    }
    T::check($code === 0 && $fertig, 'Ablauf vollständig', implode("\n", array_slice($zeilen, -8)));
});

$meldungen = array_filter(explode("\n", $site->logs()), static fn (string $zeile): bool => preg_match('/PHP (Warning|Notice|Deprecated|Fatal)|Uncaught/', $zeile) === 1);
T::check($meldungen === [], 'Keine PHP-Meldung', implode("\n", array_slice($meldungen, 0, 5)));

T::finish();
