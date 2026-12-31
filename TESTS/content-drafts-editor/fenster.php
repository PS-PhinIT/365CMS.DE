<?php
/** Teil von content-drafts-editor, auch für die anderen Editoren: ein Formular lesen und abschicken wie ein Browser ohne JavaScript. */

declare(strict_types=1);

/** Ein geöffnetes Editorfenster; ein weiterer Editor braucht nur einen Eintrag in `EDITOREN`. */
final class Fenster
{
    /** Ziel des Formulars, dessen Kennung und Adresse des Editors ohne ID; „post/fr“ und andere Arten mit Sprache öffnen den Editor der Sprachfassung */
    private const EDITOREN = [
        'post' => ['/admin/posts', 'postForm', '/admin/posts?action=edit&id='], 'page' => ['/admin/pages', 'pageForm', '/admin/pages?action=edit&id='],
        'content_entry' => ['/admin/content-entries?type=notiz', 'entryForm', '/admin/content-entries?type=notiz&action=edit&id='], 'kb_entry' => ['/admin/knowledgebase?section=edit', 'kbEntryForm', '/admin/knowledgebase?section=edit&id='],
    ];
    public static LiveSite $site;
    public string $html = '';
    public int $status = 0;
    public string $ziel = '';
    /** Führte die letzte Schaltfläche auf eine neue Seite, statt das Formular mit einer Meldung noch einmal zu zeigen? */
    public bool $erledigt = false;
    /** @var list<array{string, string}> Name und Wert in Dokumentreihenfolge */
    private array $felder = [];
    /** @var list<array{text: string, name: string, wert: string, stelle: int}> */
    public array $knoepfe = [];
    /** @var array{text: string, name: string, wert: string, stelle: int, gesperrt: bool}|null Erste Schaltfläche des Formulars, auch eine unsichtbare */
    public ?array $standard = null;
    private string $api = '';
    private string $seite;
    private string $formular;

    public function __construct(public readonly int $id, public readonly string $jar, string $sprache = 'de', public readonly string $art = 'post')
    {
        [$typ, $fassung] = explode('/', $art . '/');
        [$this->seite, $this->formular, $adresse] = $fassung !== '' ? ['/admin/translations', 'translationForm', "/admin/translations?action=edit&type={$typ}&locale={$fassung}&id="] : self::EDITOREN[$art];
        $this->lies(self::$site->request($adresse . $id . ($fassung === '' && $sprache === 'en' ? '&lang=en' : ''), $jar));
    }

    /** @param array{status: int, body: string, location: string} $antwort */
    private function lies(array $antwort): void
    {
        [$this->status, $this->html, $this->ziel] = [$antwort['status'], $antwort['body'], $antwort['location']];
        if ($this->status !== 200) {
            return;
        }
        [$this->felder, $this->knoepfe, $this->standard] = [[], [], null];
        preg_match('/data-api-token="([^"]+)"/', $this->html, $treffer);
        $this->api = $treffer[1] ?? '';
        $dokument = \Dom\HTMLDocument::createFromString($this->html, LIBXML_NOERROR);
        $formular = $dokument->getElementById($this->formular);
        foreach ($formular === null ? [] : $dokument->querySelectorAll('input, select, textarea, button') as $feld) {
            $gehoert = $feld->hasAttribute('form') ? $feld->getAttribute('form') === $this->formular : $formular->contains($feld);
            $name = (string) $feld->getAttribute('name');
            $art = strtolower((string) $feld->getAttribute('type'));
            if ($gehoert && $feld->tagName === 'BUTTON' && !in_array($art, ['button', 'reset'], true)) {
                $this->standard ??= ['text' => trim($feld->textContent), 'name' => $name, 'wert' => (string) $feld->getAttribute('value'), 'stelle' => count($this->felder), 'gesperrt' => $feld->hasAttribute('disabled')];
            }
            if (!$gehoert || $feld->hasAttribute('disabled')) {
                continue;
            }
            if ($feld->tagName === 'BUTTON') {
                if ($art !== 'button' && !$feld->hasAttribute('hidden') && $feld->getAttribute('aria-hidden') !== 'true') {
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

    /** Schaltflächen zum Speichern: bei Beiträgen die Kopfzeile, sonst die Karte „Aktionen“. @return list<string> */
    public function kopf(): array
    {
        return array_values(array_map(fn (array $knopf): string => $knopf['text'], array_filter($this->knoepfe, fn (array $knopf): bool => $this->art === 'post'
            ? in_array($knopf['name'], ['', 'save_target', 'publish_intent'], true) && $knopf['stelle'] === 0
            : ($knopf['name'] === 'save_target' && !in_array($knopf['text'], ['Auswahl übernehmen', 'Auswahl speichern'], true)) || $knopf['wert'] === 'save' || ($knopf['name'] === '' && $knopf['text'] === 'Speichern'))));
    }

    public function text(): string
    {
        $formular = explode('</form>', explode('id="' . $this->formular . '"', $this->html, 2)[1] ?? '', 2)[0];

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

        return $this->sende($eingaben, $knopf, $ohne);
    }

    /** Eingabetaste in einem Textfeld: Der Browser nimmt die erste Schaltfläche des Formulars; ist sie gesperrt, passiert nichts. @param array<string, string> $eingaben @param list<string> $ohne */
    public function eingabetaste(array $eingaben = [], array $ohne = []): self
    {
        return ($this->standard['gesperrt'] ?? false) ? $this : $this->sende($eingaben, $this->standard, $ohne);
    }

    /** @param array<string, string> $eingaben @param list<string> $ohne */
    private function sende(array $eingaben, ?array $knopf, array $ohne): self
    {
        parse_str($this->absenden($eingaben, $knopf, $ohne), $post);
        $this->lies(self::$site->request($this->seite, $this->jar, $post));
        $this->erledigt = in_array($this->status, [302, 303], true);
        if ($this->erledigt) {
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
