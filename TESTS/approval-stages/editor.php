<?php
/** Teil von approval-stages: Einstellungen, Editoren und Übersetzungen ohne JavaScript bedienen. */

declare(strict_types=1);

/** Eine Seite der Verwaltung: Schaltflächen finden und ihr Formular abschicken wie ein Browser. */
final class Seite
{
    public int $status = 0;
    public string $html = '';
    private \Dom\HTMLDocument $dokument;

    public function __construct(private readonly LiveSite $site, private readonly string $jar, private string $adresse)
    {
        $this->lies($site->request($adresse, $jar));
    }

    /** @param array{status: int, body: string, location: string} $antwort */
    private function lies(array $antwort): void
    {
        [$this->status, $this->html] = [$antwort['status'], $antwort['body']];
        $this->dokument = \Dom\HTMLDocument::createFromString($this->html !== '' ? $this->html : '<p></p>', LIBXML_NOERROR);
    }

    public function text(): string
    {
        $inhalt = $this->dokument->querySelector('.page-wrapper, main') ?? $this->dokument->body;

        return trim((string) preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', (string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $inhalt->innerHTML)))));
    }

    /** @return list<string> Zustand der Stufen und Schaltflächen darunter */
    public function fortschritt(): array
    {
        $bereich = $this->dokument->querySelector('[data-approval-progress]');
        $werte = [];
        foreach ($bereich?->querySelectorAll('[data-approval-stage], button') ?? [] as $element) {
            $werte[] = (string) ($element->getAttribute('data-approval-stage') ?? $element->getAttribute('value'));
        }

        return $werte;
    }

    /** @param array<string, string|null> $eingaben null entfernt ein Feld */
    public function druecke(string $auswahl, array $eingaben = []): self
    {
        $knopf = $this->dokument->querySelector($auswahl);
        if (!T::check($knopf !== null, "Schaltfläche {$auswahl} ist da", mb_substr($this->text(), 0, 600))) {
            return $this;
        }
        $formular = $knopf->hasAttribute('form') ? $this->dokument->getElementById($knopf->getAttribute('form')) : $knopf->closest('form');
        $teile = $knopf->getAttribute('name') ? [[$knopf->getAttribute('name'), (string) $knopf->getAttribute('value')]] : [];
        foreach ($this->dokument->querySelectorAll('input, select, textarea') as $feld) {
            $name = (string) $feld->getAttribute('name');
            $art = strtolower((string) $feld->getAttribute('type'));
            $gehoert = $feld->hasAttribute('form') ? $feld->getAttribute('form') === $formular->id : $formular->contains($feld);
            if (!$gehoert || $name === '' || $feld->hasAttribute('disabled') || array_key_exists($name, $eingaben) || in_array($art, ['submit', 'button', 'file'], true) || (in_array($art, ['checkbox', 'radio'], true) && !$feld->hasAttribute('checked'))) {
                continue;
            }
            if ($feld->tagName === 'SELECT') {
                $option = $feld->querySelector('option[selected]') ?? ($feld->hasAttribute('multiple') ? null : $feld->querySelector('option'));
                if ($option !== null) {
                    $teile[] = [$name, (string) ($option->getAttribute('value') ?? $option->textContent)];
                }
                continue;
            }
            $teile[] = [$name, $feld->tagName === 'TEXTAREA' ? $feld->textContent : (string) ($feld->getAttribute('value') ?? 'on')];
        }
        foreach (array_filter($eingaben, is_string(...)) as $name => $wert) {
            $teile[] = [$name, $wert];
        }
        parse_str(implode('&', array_map(static fn (array $teil): string => rawurlencode($teil[0]) . '=' . rawurlencode($teil[1]), $teile)), $post);
        $ziel = (string) $formular->getAttribute('action') ?: $this->adresse;
        $ziel = str_starts_with($ziel, 'http') ? (string) parse_url($ziel, PHP_URL_PATH) . (($frage = parse_url($ziel, PHP_URL_QUERY)) ? '?' . $frage : '') : $ziel;
        $antwort = $this->site->request($ziel, $this->jar, $post);
        if (in_array($antwort['status'], [302, 303], true)) {
            $antwort = $this->site->request(str_replace($this->site->base, '', $antwort['location']), $this->jar);
        }
        $this->lies($antwort);

        return $this;
    }
}

$jar = [];
foreach (['admin' => null, 'bernd' => 1, 'autor' => 1, 'fach' => 1, 'recht' => 1, 'chef' => 1, 'verwalter' => 1] as $konto => $eigen) {
    $jar[$konto] = $eigen === null ? null : $site->login($konto, 'Stufen-Kennwort-7!' . $konto);
}
$kopf = 'require ' . var_export(__DIR__ . '/helfer.php', true) . "; (new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, random_int(20000, 900000)); ";
$lege = static fn (string $code): int => (int) explode('@@', $site->runPhp($kopf . "\$key = {$code}; echo '@@' . \$key->id . '@@';"))[1];
$wert = static fn (string $sql): string => (string) $site->pdo()->query($sql)->fetchColumn();

T::run('Einstellungen: Stufen einrichten', static function () use ($site, $jar, $kopf, $wert): void {
    $site->runPhp($kopf . 'Stufen::richteEin([]);');
    $seite = new Seite($site, $jar['bernd'], '/admin/settings?tab=content');
    T::same(200, $seite->status, 'Reiter öffnet sich');
    T::check(str_contains($seite->text(), 'Freigabestufen'), 'der Bereich ist da');
    $formular = '#approvalStagesPost button[type=submit]';
    $seite->druecke($formular, ['stages[1][name]' => 'Fachprüfung <b>', 'stages[1][min_approvals]' => '1']);
    T::check(str_contains($seite->text(), 'Rolle') && str_contains($seite->html, 'value="Fachprüfung &lt;b&gt;"'), 'Fehler: die Eingaben stehen noch da, maskiert', mb_substr($seite->text(), 0, 400));
    T::same('0', $wert('SELECT COUNT(*) FROM cms_content_approval_stages'), 'gespeichert ist nichts');
    $seite->druecke($formular, ['stages[1][name]' => 'Fachprüfung', 'stages[1][roles][]' => 'fachpruefung', 'stages[1][min_approvals]' => '1', 'stages[2][name]' => 'Freigabe', 'stages[2][roles][]' => 'freigabe', 'stages[2][min_approvals]' => '1']);
    T::same('2', $wert("SELECT COUNT(*) FROM cms_content_approval_stages WHERE content_type = 'post'"), 'zwei Stufen gespeichert');
    T::check(preg_match('/<details[^>]*id="approvalStagesPost"[^>]*>.*?bg-green-lt/s', $seite->html) === 1, 'die Ansicht zeigt sie als eingeschaltet');
    foreach (['approvalStagesPage', 'approvalStagesNotiz'] as $art) {
        $seite->druecke("#{$art} button[type=submit]", ['stages[1][name]' => 'Fachprüfung', 'stages[1][roles][]' => 'fachpruefung', 'stages[1][min_approvals]' => '1', 'stages[2][name]' => 'Freigabe', 'stages[2][roles][]' => 'freigabe', 'stages[2][min_approvals]' => '1']);
    }
    T::same('6', $wert('SELECT COUNT(*) FROM cms_content_approval_stages'), 'auch für Seiten und den eigenen Typ');
    // Ohne Token und ohne Recht.
    $site->request('/admin/settings?tab=content', $jar['bernd'], ['tab' => 'content', 'action' => 'save_approval_stages', 'approval_type' => 'post', 'csrf_token' => 'falsch']);
    T::same('6', $wert('SELECT COUNT(*) FROM cms_content_approval_stages'), 'ohne gültiges Token ändert sich nichts');
    $fremd = $site->request('/admin/settings?tab=content', $jar['autor'], ['tab' => 'content', 'action' => 'save_approval_stages', 'approval_type' => 'post']);
    T::check($fremd['status'] !== 200 && $wert('SELECT COUNT(*) FROM cms_content_approval_stages') === '6', 'ohne das Recht an den Einstellungen auch nicht', (string) $fremd['status']);
    $seite = new Seite($site, $jar['bernd'], '/admin/settings?tab=content');
    $seite->druecke('button.btn-primary[name=action][value=save]', ['content_approval_overdue_days' => '5']);
    T::same(['5', '6'], [$wert("SELECT option_value FROM cms_settings WHERE option_name = 'setting_content_approval_overdue_days'"), $wert('SELECT COUNT(*) FROM cms_content_approval_stages')], 'die Tage bis zum Alarm stehen im großen Formular, die Stufen bleiben dabei');
});

T::run('Editor: Beitrag', static function () use ($site, $jar, $lege, $wert): void {
    $id = $lege("Stufen::eingereicht('post', 'autor', ['title' => 'Im Editor'])");
    $seite = new Seite($site, $jar['bernd'], "/admin/posts?action=edit&id={$id}");
    T::same(['current', 'open', 'approve', 'return', 'emergency'], $seite->fortschritt(), 'Fortschritt und Schaltflächen');
    T::check(!str_contains($seite->html, 'style="') || preg_match('/data-approval-progress.*?<\/div>\s*<\/div>/s', $seite->html, $t) !== 1 || !str_contains($t[0], 'style='), 'ohne Style-Attribute');
    $seite->druecke('[name=workflow_action][value=return]');
    T::same('pending', $wert("SELECT status FROM cms_posts WHERE id = {$id}"), 'Rückgabe ohne Grund geht nicht');
    $seite = new Seite($site, $jar['bernd'], "/admin/posts?action=edit&id={$id}");
    $seite->druecke('[name=workflow_action][value=approve]');
    T::check(str_contains($seite->text(), 'Stufe 2') && $seite->fortschritt()[0] === 'done', 'erste Stufe frei', implode(',', $seite->fortschritt()));
    T::check(!in_array('approve', $seite->fortschritt(), true) && in_array('emergency', $seite->fortschritt(), true), 'dasselbe Konto entscheidet keine zweite', implode(',', $seite->fortschritt()));
    $site->pdo()->exec("UPDATE cms_posts SET title = 'Dazwischen' WHERE id = {$id}");
    $seite->druecke('[name=workflow_action][value=emergency]', ['workflow_comment' => 'Der Termin ist schon morgen']);
    T::same('pending', $wert("SELECT status FROM cms_posts WHERE id = {$id}"), 'nach einer Änderung gilt auch die Notfallfreigabe nicht für den alten Stand');
    T::check(str_contains($seite->text(), 'Der Inhalt wurde seit dem Öffnen geändert'), 'die Meldung nennt den Grund', mb_substr($seite->text(), 0, 500));
    $seite->druecke('[name=workflow_action][value=emergency]', ['workflow_comment' => 'Der Termin ist schon morgen']);
    T::same('published', $wert("SELECT status FROM cms_posts WHERE id = {$id}"), 'mit dem heutigen Stand veröffentlicht sie');
    // Die einfache Freigabe ohne den gesehenen Stand, wie aus einem Fenster von vor dem Einrichten.
    $id = $lege("Stufen::eingereicht('post')");
    $seite = new Seite($site, $jar['bernd'], "/admin/posts?action=edit&id={$id}");
    $seite->druecke('[name=workflow_action][value=approve]', ['approval_version' => null]);
    T::same('0', $wert("SELECT COUNT(*) FROM cms_content_approvals a JOIN cms_content_approval_runs r ON r.id = a.run_id WHERE r.content_type = 'post' AND r.content_id = {$id}"), 'ohne Stand zählt nichts');
});

T::run('Editor: Arbeitsfassung einer Seite', static function () use ($site, $jar, $lege, $wert): void {
    $id = $lege("Stufen::fassung(Fassung::inhalt('page'), ['title' => 'Neue Fassung'])");
    $seite = new Seite($site, $jar['bernd'], "/admin/pages?action=edit&id={$id}");
    T::same(['current', 'open'], array_slice($seite->fortschritt(), 0, 2), 'Fortschritt steht bei der Arbeitsfassung');
    $seite->druecke('[data-approval-progress] button[value$=approve]');
    T::same(['done', 'current'], array_slice($seite->fortschritt(), 0, 2), 'erste Stufe frei');
    T::check($wert("SELECT title FROM cms_pages WHERE id = {$id}") !== 'Neue Fassung', 'öffentlich ist noch der alte Stand');
    $site->runPhp('require ' . var_export(__DIR__ . '/helfer.php', true) . "; Stufen::gibFrei(new CMS\\Services\\Content\\Drafts\\DraftKey('page', {$id}), 'chef');");
    T::same('Neue Fassung', $wert("SELECT title FROM cms_pages WHERE id = {$id}"), 'nach der letzten Stufe der neue');
});

T::run('Editor: Eintrag mit den Rollen der Stufen', static function () use ($site, $jar, $lege, $wert): void {
    $id = $lege("Stufen::eingereicht('content_entry')");
    $adresse = "/admin/content-entries?type=notiz&action=edit&id={$id}";
    $fach = new Seite($site, $jar['fach'], $adresse);
    T::same(['current', 'open', 'approve', 'return'], $fach->fortschritt(), 'die erste Rolle sieht ihre Schaltflächen, keinen Notfall');
    T::same(['current', 'open', 'return'], (new Seite($site, $jar['chef'], $adresse))->fortschritt(), 'die zweite kann zurückgeben, aber noch nicht freigeben');
    $fach->druecke('[data-approval-progress] button[value$=approve]');
    $chef = new Seite($site, $jar['chef'], $adresse);
    T::check(str_contains($chef->text(), 'Freigeben und veröffentlichen'), 'die letzte Schaltfläche sagt, dass sie veröffentlicht');
    $chef->druecke('[data-approval-progress] button[value$=approve]');
    T::same('published', $wert("SELECT status FROM cms_content_entries WHERE id = {$id}"), 'veröffentlicht');
});

// Beiträge, Seiten und Übersetzungen öffnen nur Admins: Hier entscheiden drei von ihnen.
foreach (['dora', 'otto'] as $konto) {
    $site->createUser($konto, 'Stufen-Kennwort-7!' . $konto, 'admin');
    $jar[$konto] = $site->login($konto, 'Stufen-Kennwort-7!' . $konto);
}
T::run('Editor: Sprachfassung', static function () use ($site, $jar, $lege, $wert): void {
    $id = $lege("Fassung::uebersetzung('page', 'fr', ['status' => 'draft', 'title' => 'Nouveau', 'updated_by' => Fassung::als('bernd')])");
    $adresse = "/admin/translations?action=edit&type=page&locale=fr&id={$id}";
    $stand = static fn (): string => $wert("SELECT status FROM cms_content_translations WHERE entity_type = 'page' AND entity_id = {$id} AND locale = 'fr'");
    $verfasser = new Seite($site, $jar['bernd'], $adresse);
    $verfasser->druecke('[name=approval_submit]');
    T::same(['draft', '1'], [$stand(), $wert("SELECT COUNT(*) FROM cms_content_approval_runs WHERE content_id = {$id} AND locale = 'fr' AND open_key IS NOT NULL")], 'eingereicht, der Status bleibt Entwurf');
    $dora = new Seite($site, $jar['dora'], $adresse);
    $dora->druecke('[name=approval_step][value=return]', ['approval_comment' => '']);
    T::same('1', $wert("SELECT COUNT(*) FROM cms_content_approval_runs WHERE content_id = {$id} AND locale = 'fr' AND open_key IS NOT NULL"), 'Rückgabe ohne Grund geht nicht');
    (new Seite($site, $jar['dora'], $adresse))->druecke('[name=approval_step][value=approve]');
    (new Seite($site, $jar['otto'], $adresse))->druecke('[name=approval_step][value=approve]');
    T::same('published', $stand(), 'nach beiden Stufen veröffentlicht');
});

T::run('„Privat“ wird mit Stufen zum Entwurf, nie zur öffentlichen Fassung', static function () use ($site, $jar, $kopf, $lege, $wert): void {
    foreach ([
        'post' => ['cms_posts', '/admin/posts?action=edit&id=%d', '#postForm button[type=submit]:not([name]), button#postSaveButton'],
        'page' => ['cms_pages', '/admin/pages?action=edit&id=%d', 'button[name=_action][value=save]'],
        'content_entry' => ['cms_content_entries', '/admin/content-entries?type=notiz&action=edit&id=%d', '.card button.btn-primary.w-100[type=submit]'],
    ] as $art => [$tabelle, $adresse, $knopf]) {
        $id = $lege("Stufen::eingereicht('{$art}')");
        $seite = new Seite($site, $jar['bernd'], sprintf($adresse, $id));
        $seite->druecke($knopf, ['status' => 'private']);
        T::same('draft', $wert("SELECT status FROM {$tabelle} WHERE id = {$id}"), "{$art}: eingereicht und auf „Privat“ gestellt");
        T::check(str_contains($seite->text(), 'Als Entwurf gespeichert, nicht als „Privat“'), "{$art}: die Meldung sagt es", mb_substr($seite->text(), 0, 400));
        T::same('0', $wert("SELECT COUNT(*) FROM cms_content_approval_runs WHERE content_type <> '' AND content_id = {$id} AND open_key IS NOT NULL AND content_type = '" . ($art === 'content_entry' ? 'notiz' : $art) . "'"), "{$art}: kein offener Durchlauf");
    }
});

T::run('Ohne Stufen sieht niemand etwas davon', static function () use ($site, $jar, $kopf, $lege): void {
    $site->runPhp($kopf . 'Stufen::richteEin([]);');
    $id = $lege("Stufen::eingereicht('post')");
    $seite = new Seite($site, $jar['bernd'], "/admin/posts?action=edit&id={$id}");
    T::check($seite->fortschritt() === [] && !str_contains($seite->html, 'approval_version') && str_contains($seite->text(), 'Freigeben'), 'der Editor zeigt die Freigabe wie in 4.5.0');
});
