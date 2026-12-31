<?php
/**
 * Teil von content-drafts, läuft in der Testinstallation: zufällige Abläufe mit mehreren Editorfenstern zweier Personen an einem Inhalt,
 * mit Bearbeitungssperre und fremd geändertem Termin. Bei Inhalten mit Freigabe reichen sie ein und ziehen zurück, und eine dritte Person,
 * die selbst nichts schreibt, gibt frei oder zurück.
 *
 * Nach jedem Schritt gilt: Kein Fenster ersetzt, verwirft oder veröffentlicht einen Wert, den es nicht gezeigt hat; was es als gespeichert
 * meldet, steht auch da; eine Ablehnung ändert nichts; und wer alle Rückfragen einzeln beantwortet, kommt ans Ziel. Eine Einreichung
 * beginnt und endet nur durch die Schritte dafür, freigegeben wird genau der gezeigte Stand und nie von jemandem, der beteiligt war. Aufruf mit
 * $art (Inhaltstyp aus `Ablauf::ARTEN`), $start (Startwert), $anzahl (Abläufe) und $sekunden (Obergrenze); derselbe Startwert liefert
 * dieselben Abläufe. Ein weiterer Typ braucht nur einen Eintrag in `ARTEN` und seinen Helfer in `Fassung`.
 */

declare(strict_types=1);

use CMS\Services\Content\Drafts\ContentDraft;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\EditVersionGuard;

require __DIR__ . '/helfer.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

final class Ablauf
{
    /**
     * modul: Klasse mit `FIELDS` und `autosave()`, wenn der Editor die Sprachen trennt; texte: Felder je Sprache; gemeinsam: übrige Felder; version: was eine frühere Version mitbringt; termin: Spalte sowie
     * Tages- und Uhrzeitfeld eines Termins im Formular; auto: speichert der Editor automatisch? Eine Sprachfassung hat weder englische noch eigene Felder, keinen Termin und keine Bearbeitungssperre.
     */
    public const ARTEN = [
        'post' => ['modul' => PostsModule::class, 'tabelle' => 'cms_posts', 'texte' => ['title', 'excerpt'], 'gemeinsam' => ['meta_title', 'keywords'], 'version' => ['title', 'excerpt', 'meta_title'], 'termin' => ['published_at', 'publish_date', 'publish_time'], 'auto' => true],
        'page' => ['modul' => PagesModule::class, 'tabelle' => 'cms_pages', 'texte' => ['title', 'slug'], 'gemeinsam' => ['meta_title', 'keywords'], 'version' => ['title', 'meta_title'], 'termin' => ['planned_at', 'planned_date', 'planned_time'], 'auto' => false],
        'content_entry' => ['modul' => null, 'tabelle' => 'cms_content_entries', 'texte' => ['title', 'slug'], 'gemeinsam' => ['title_en', 'excerpt', 'excerpt_en'], 'version' => ['title', 'excerpt_en'], 'termin' => ['published_at', 'published_date', 'published_time'], 'auto' => false],
        'kb_entry' => ['modul' => null, 'tabelle' => 'cms_kb_entries', 'texte' => ['title', 'keyword'], 'gemeinsam' => ['excerpt', 'synonyms', 'tooltip_text'], 'version' => ['title', 'excerpt'], 'termin' => null, 'auto' => false],
        'post/fr' => self::SPRACHFASSUNG,
        'page/fr' => self::SPRACHFASSUNG,
        'content_entry/fr' => self::SPRACHFASSUNG,
        'kb_entry/en' => ['gemeinsam' => ['meta_title', 'meta_description', 'tooltip_text']] + self::SPRACHFASSUNG,
        'download/fr' => ['gemeinsam' => ['meta_title', 'meta_description']] + self::SPRACHFASSUNG,
    ];
    private const SPRACHFASSUNG = ['modul' => null, 'tabelle' => '', 'texte' => ['title', 'slug', 'excerpt'], 'gemeinsam' => ['meta_title', 'meta_description', 'og_title'], 'version' => ['title', 'excerpt', 'meta_title'], 'termin' => null, 'auto' => false];
    /** Fenster der prüfenden Person */
    private const PRUEFER = 9;
    private const EIGENE = ['hinweis', 'preis'];
    private const EINHEIT = ['hinweis' => 'custom_fields', 'preis' => 'custom_fields'];

    /** @var array<string, int> wie oft welcher Schritt wie ausging */
    public static array $zaehler = [];
    /** @var list<string> */
    public array $verlauf = [];
    /** @var array{modul: ?class-string, tabelle: string, texte: list<string>, gemeinsam: list<string>, version: list<string>, termin: ?list<string>, auto: bool} */
    private array $art;
    /** @var list<string> Felder, die in jeder Sprache des Fensters stehen */
    private array $gemeinsam;
    /** @var list<string> */
    private array $alle;
    private DraftKey $key;
    private DraftEditor $editor;
    /** @var array<int, array<string, mixed>> */
    private array $fenster = [];
    /** @var array<string, array<string, true>> Werte, die einmal veröffentlicht waren */
    private array $oeffentlich = [];
    /** @var array<int, array<string, string>> je Person, was sie zuletzt selbst gesichert hat */
    private array $gesichert = [];
    private int $tage = 100;
    private readonly bool $freigabe;
    /** Hat der laufende Schritt die Einreichung begonnen oder beendet? */
    private bool $eingereicht = false;
    private bool $beendet = false;

    public function __construct(private readonly \Random\Randomizer $zufall, private readonly ?object $modul, private int $nutzer, string $art, string $slug, private int $nummer)
    {
        $this->art = self::ARTEN[$art];
        $fassung = explode('/', $art . '/')[1];
        $this->key = Fassung::inhalt($art, ['slug' => ($fassung !== '' ? $fassung . '-' : '') . $slug] + ($fassung !== '' ? [] : ['custom_fields_json' => '{"v":1,"fields":{"hinweis":"Alt","preis":1}}']));
        $this->gemeinsam = [...$this->art['gemeinsam'], ...($fassung !== '' ? [] : self::EIGENE)];
        $this->alle = [...$this->art['texte'], ...$this->gemeinsam, ...$this->englisch()];
        $this->editor = new DraftEditor();
        $provider = ContentDraftService::getInstance()->providerFor($this->key);
        $this->freigabe = $provider->workflowType((array) $provider->row($this->key)) !== '';
        $this->merkeOeffentlich();
    }

    /** @return list<string> */
    private function englisch(): array
    {
        return $this->art['modul'] === null ? [] : array_map(static fn (string $feld): string => $feld . '_en', $this->art['texte']);
    }

    public function laufe(): void
    {
        $anzahl = $this->zufall->getInt(2, 3);
        if ($this->treffer(60)) {
            $this->schritt('tippen', 0);
            $this->schritt('fassung', 0);
        }
        for ($i = 0; $i < $anzahl; $i++) {
            $this->oeffne($i);
        }
        $topf = [];
        foreach (['tippen' => 30, 'auto' => 14, 'verloren' => 3, 'fassung' => 13, 'raus' => 6, 'antwort' => 14, 'verwerfen' => 5, 'version' => 3, 'direkt' => 5, 'oeffnen' => 3, 'termin' => 4, 'einreichen' => 9, 'zurueckziehen' => 3, 'pruefen' => 5, 'freigeben' => 7, 'zurueckgeben' => 3, 'selbst' => 3] as $art => $gewicht) {
            $moeglich = match ($art) {
                'auto', 'verloren' => $this->art['auto'],
                'termin' => $this->art['termin'] !== null,
                'einreichen', 'zurueckziehen', 'pruefen', 'freigeben', 'zurueckgeben', 'selbst' => $this->freigabe,
                default => true,
            };
            array_push($topf, ...array_fill(0, $moeglich ? $gewicht : 0, $art));
        }
        for ($i = $this->zufall->getInt(10, 22); $i > 0; $i--) {
            $this->schritt($topf[$this->zufall->getInt(0, count($topf) - 1)], $this->zufall->getInt(0, $anzahl - 1));
        }
        // Wer jede Rückfrage einzeln beantwortet, muss jedes Fenster speichern können.
        for ($i = 0; $i < $anzahl; $i++) {
            $ziel = $this->treffer(50) ? 'draft' : 'publish';
            $this->setzeAn($i);
            for ($versuch = 0; !$this->schliesseAb($i, $ziel); $versuch++) {
                $this->pruefe($versuch < 16, "Fenster {$i} kommt aus den Rückfragen nicht heraus");
            }
        }
        // Was eingereicht ist, kann die prüfende Person aus einem frischen Fenster ohne Umweg freigeben.
        if ($this->freigabe) {
            $this->setzeAn(0);
            $this->oeffne(0);
            if ($this->speichere(0, 'submit', true) && $this->wartet()) {
                $this->setzeAn(self::PRUEFER);
                $this->oeffne(self::PRUEFER);
                $this->pruefe($this->entscheide(self::PRUEFER, 'approve'), 'frisch geöffnet und trotzdem nicht freigegeben');
            }
        }
    }

    /** Ein Klick auf dem Weg, das Fenster zu speichern oder zu veröffentlichen; true, wenn es erledigt ist. */
    private function schliesseAb(int $i, string $ziel): bool
    {
        if ($ziel === 'draft' || !$this->wartet()) {
            return $this->speichere($i, $ziel, true);
        }
        // Was eingereicht ist, zieht zurück, wer beteiligt war. Alle anderen geben es frei; haben sie selbst etwas eingegeben, kommt das zuerst in die Fassung.
        if ($this->beteiligt()) {
            $this->speichere($i, 'withdraw', true);

            return false;
        }

        return $this->entscheide($i, 'approve') || ($this->speichere($i, 'draft', true) && false);
    }

    private function schritt(string $art, int $i): void
    {
        [$davor, $this->eingereicht, $this->beendet] = [$this->wartet(), false, false];
        $this->fuehreAus($art, $i);
        if (Fassung::fassung($this->key) !== null) {
            $this->pruefe($davor || !$this->wartet() || $this->eingereicht, 'eingereicht, ohne dass es jemand wollte');
            $this->pruefe(!$davor || $this->wartet() || $this->beendet, 'Einreichung verschwunden');
        }
    }

    private function fuehreAus(string $art, int $i): void
    {
        if ($art === 'termin') {
            // Kalender oder Sammelaktion
            Fassung::db()->execute("UPDATE {$this->art['tabelle']} SET {$this->art['termin'][0]} = ? WHERE id = ?", [$termin = $this->neuerTermin(), $this->key->id]);
            $this->verlauf[] = "direkt in der Zeile: Termin {$termin}";

            return;
        }
        if ($art === 'direkt') {
            // Import, Plugin oder ein anderer Weg an der Arbeitsfassung vorbei
            $felder = $this->key->locale !== '' ? $this->alle : [...$this->art['texte'], $this->art['gemeinsam'][0], $this->englisch()[0] ?? $this->art['gemeinsam'][1], ...self::EIGENE];
            $feld = $felder[$this->zufall->getInt(0, count($felder) - 1)];
            $wert = (string) ++$this->nummer;
            if ($this->key->locale !== '') {
                $zeile = Fassung::zeile($this->key);
                $zeile = array_replace_recursive(['scope_id' => $zeile['scope_id']] + TranslationEditorService::snapshot($zeile), in_array($feld, $this->art['texte'], true) ? [$feld => $wert] : ['meta' => [$feld => $wert]]);
                TranslationRepository::getInstance()->save($this->key->type, $this->key->id, $this->key->locale, $zeile);
            } elseif (isset(self::EINHEIT[$feld])) {
                $felder = [$feld => $feld === 'preis' ? (int) $wert : $wert] + (json_decode((string) Fassung::zeile($this->key)['custom_fields_json'], true)['fields'] ?? []);
                Fassung::db()->execute("UPDATE {$this->art['tabelle']} SET custom_fields_json = ? WHERE id = ?", [json_encode(['v' => 1, 'fields' => $felder]), $this->key->id]);
            } else {
                Fassung::db()->execute("UPDATE {$this->art['tabelle']} SET {$feld} = ? WHERE id = ?", [$wert, $this->key->id]);
            }
            $this->verlauf[] = "direkt in der Zeile: {$feld}={$wert}";
            $this->merkeOeffentlich();

            return;
        }
        $i = in_array($art, ['pruefen', 'freigeben', 'zurueckgeben'], true) ? self::PRUEFER : $i;
        $this->setzeAn($i, $this->treffer(15));
        if (in_array($art, ['oeffnen', 'pruefen'], true) || !isset($this->fenster[$i])) {
            $this->oeffne($i);
        }
        match ($art) {
            'oeffnen', 'pruefen' => null,
            'tippen' => $this->tippe($i),
            'auto', 'verloren' => $this->sichere($i, $art === 'verloren'),
            'fassung' => $this->speichere($i, 'draft', false),
            'raus' => $this->speichere($i, 'publish', false),
            'antwort' => $this->speichere($i, $this->treffer(70) ? 'draft' : 'publish', true),
            'verwerfen' => $this->verwerfe($i),
            'version' => $this->lade($i),
            'einreichen' => $this->speichere($i, 'submit', $this->treffer(50)),
            'zurueckziehen' => $this->speichere($i, 'withdraw', $this->treffer(50)),
            'freigeben' => $this->entscheide($i, 'approve'),
            'zurueckgeben' => $this->entscheide($i, 'return'),
            // Wer mitgeschrieben hat, versucht es auch einmal selbst.
            'selbst' => $this->entscheide($i, $this->treffer(70) ? 'approve' : 'return'),
        };
    }

    // ── Schritte ────────────────────────────────────────────────────────────────────────────────────────────────

    /** Die Person am Fenster $i ist dran, und niemand sonst bearbeitet den Beitrag; mit $gesperrt hat ihn gerade die andere übernommen. */
    private function setzeAn(int $i, bool $gesperrt = false): void
    {
        $konten = match ($i) {
            1 => ['redakteur', 'admin'],
            self::PRUEFER => ['pruefer', 'admin'],
            default => ['admin', 'redakteur'],
        };
        $andere = Fassung::als($konten[1]);
        $this->nutzer = Fassung::als($konten[0]);
        Fassung::db()->execute('UPDATE cms_content_edit_locks SET user_id = 0 WHERE content_type = ? AND content_id = ?', [$this->key->type, $this->key->id]);
        if ($gesperrt && $this->key->locale === '') {
            EditLockService::getInstance()->takeOver($this->key->type, $this->key->id, $andere);
            $this->verlauf[] = $konten[1] . ' übernimmt die Bearbeitung';
        }
    }

    private function neuerTermin(): string
    {
        return date('Y-m-d H:i:00', strtotime('2020-01-01') + ++$this->tage * 86400);
    }

    private function oeffne(int $i): void
    {
        $sprache = $this->fenster[$i]['sprache'] ?? ($this->englisch() !== [] && $i === 1 && $this->treffer(30) ? 'en' : 'de');
        $stand = $this->editor->state($this->key, $this->nutzer) ?? throw new LogicException('Kein Editor für diesen Inhalt');
        $felder = $stand['fields'] !== [] ? $stand['fields'] : ContentDraftService::getInstance()->providerFor($this->key)->currentFields($this->key);
        $zeigt = $this->werte($felder);
        $this->fenster[$i] = [
            'sprache' => $sprache, 'eigene' => [...($sprache === 'en' ? $this->englisch() : $this->art['texte']), ...$this->gemeinsam], 'felder' => $felder, 'zeigt' => $zeigt, 'basis' => $zeigt, 'stand' => $stand, 'antworten' => [], 'gefragt' => [], 'klick' => '', 'termin' => '', 'termine' => [$this->termin() => true],
            'gesehen' => array_map(static fn (string $wert): array => [$wert => true], $zeigt),
            'post' => ['id' => (string) $this->key->id, 'editor_locale' => $sprache, 'edit_session' => bin2hex($this->zufall->getBytes(8)), 'edit_base_version' => ContentDraftService::getInstance()->providerFor($this->key)->formVersion($this->key)]
                + ($this->key->locale !== '' ? ['type' => $this->key->type, 'locale' => $this->key->locale, 'status' => 'published'] : []),
        ];
        $this->uebernimm($i, $stand);
        $this->verlauf[] = "F{$i} ({$sprache}) öffnet";
    }

    private function tippe(int $i): void
    {
        if ($this->art['termin'] !== null && $this->treffer(12)) {
            $this->fenster[$i]['termin'] = $this->neuerTermin();
            $this->verlauf[] = "F{$i} tippt Termin=" . $this->fenster[$i]['termin'];

            return;
        }
        $eigene = $this->fenster[$i]['eigene'];
        $feld = $eigene[$this->zufall->getInt(0, $this->treffer(60) ? 1 : count($eigene) - 1)];
        // Meist Neues, manchmal zurück auf den veröffentlichten oder den zuletzt gelesenen Wert
        $wert = $this->treffer(80) ? (string) ++$this->nummer : ($this->treffer(50) ? $this->zeile()[$feld] : $this->fenster[$i]['basis'][$feld]);
        $this->fenster[$i]['zeigt'][$feld] = $wert;
        $this->fenster[$i]['gesehen'][$feld][$wert] = true;
        $this->verlauf[] = "F{$i} tippt {$feld}={$wert}";
    }

    private function sichere(int $i, bool $verloren): void
    {
        [$zeile, $wirksam] = [$this->zeile(), $this->wirksam()];
        $antwort = $this->modul->autosave($this->formular($i), $this->nutzer);
        $this->melde($i, $verloren ? 'Autosave, Antwort verloren' : 'Autosave', $antwort);
        $this->pruefeSchreiben($i, $zeile, $wirksam, $antwort, false, []);
        if ($antwort['success'] && !$verloren) {
            $this->fenster[$i]['stand'] = ['version' => $antwort['draft_version'], 'read' => $antwort['draft_read']] + $this->fenster[$i]['stand'];
            $this->fenster[$i]['basis'] = $this->fenster[$i]['zeigt'];
        }
    }

    /** @param bool $antworten offene Rückfragen beantworten, höchstens eine neue je Klick */
    private function speichere(int $i, string $ziel, bool $antworten): bool
    {
        [$zeile, $wirksam] = [$this->zeile(), $this->wirksam()];
        $fenster = &$this->fenster[$i];
        $bestaetigt = $fenster['klick'] !== '' && ($antworten || $this->treffer(50)) ? ['edit_conflict_confirm' => $fenster['klick']] : [];
        $fenster['klick'] = '';
        $termin = $this->termin();
        $wahl = $fenster['stand']['conflicts'] ?? [];
        $offen = array_diff_key($fenster['stand']['input_conflicts'] ?? [], $fenster['antworten']);
        $gewaehlt = [];
        if ($antworten && $offen !== []) {
            $name = array_rand(array_slice($offen, $this->zufall->getInt(0, count($offen) - 1), 1));
            $fenster['antworten'][$name] = $this->treffer(50) ? 'mine' : 'theirs';
        } elseif ($antworten && $wahl !== []) {
            $name = array_keys($wahl)[$this->zufall->getInt(0, count($wahl) - 1)];
            $gewaehlt[$name] = $this->treffer(50) ? 'draft' : 'published';
        }
        $ablauf = in_array($ziel, ['submit', 'withdraw'], true);
        [$wartete, $beteiligt] = [$this->wartet(), $this->beteiligt()];
        $post = $bestaetigt + [$ablauf ? 'draft_workflow' : 'save_target' => $ziel, 'draft_input_choice' => $fenster['antworten'], 'draft_choice' => $gewaehlt] + $this->formular($i);
        $antwort = $ablauf ? $this->editor->workflow($this->key, $post, $this->nutzer) : Fassung::speichere($this->key, $post, $this->nutzer);
        $this->eingereicht = $this->eingereicht || ($ziel === 'submit' && $antwort['success']);
        $this->beendet = $this->beendet || ($ziel === 'withdraw' && $antwort['success']);
        $this->pruefe($ziel !== 'submit' || !$antwort['success'] || $this->wartet(), 'eingereicht gemeldet, aber nichts wartet');
        $this->pruefe($ziel !== 'withdraw' || !$antwort['success'] || ($wartete && !$this->wartet()), 'zurückgezogen gemeldet, aber die Prüfung läuft weiter');
        $this->pruefe($ziel !== 'publish' || !$wartete || !$antwort['success'] || $this->zeile() === $zeile, 'an der Prüfung vorbei veröffentlicht');
        // Zurückziehen sichert nur, was die Person getippt hat; ohne Eingaben gibt es dazu nichts zu melden.
        $gesichert = $ziel !== 'withdraw' || $this->wirksam() !== $wirksam;
        // Direktes Speichern ohne Bearbeitungssperre fragt wie bisher nach dem ganzen Stand.
        $veraltet = isset($antwort[EditVersionGuard::CONFLICT]);
        $antwort += $veraltet ? ['code' => 'veraltet'] : [];
        $this->melde($i, ['draft' => 'Arbeitsfassung', 'publish' => 'veröffentlichen', 'submit' => 'einreichen', 'withdraw' => 'zurückziehen'][$ziel] . ' ' . json_encode($fenster['antworten'] + $gewaehlt) . ($bestaetigt !== [] ? ' bestätigt' : ''), $antwort, $ziel === 'withdraw' && !$beteiligt ? ['draft_forbidden'] : []);
        if ($this->termin() !== $termin) {
            $this->pruefe($antwort['success'] && $ziel === 'publish' && $this->termin() === $fenster['termin'], "Termin {$termin} → " . $this->termin());
            $this->pruefe(isset($fenster['termine'][$termin]), "ungesehener Termin ersetzt: {$termin}");
        }
        $this->pruefe(!$antwort['success'] || $ziel !== 'publish' || in_array($fenster['termin'], ['', $this->termin()], true), 'veröffentlicht ohne den eigenen Termin');
        $this->pruefeSchreiben($i, $zeile, $wirksam, $gesichert ? $antwort : ['success' => false], $ziel === 'publish', $fenster['antworten'] + $gewaehlt);
        if ($antwort['success'] || !empty($antwort['draft_stored'])) {
            $gesehen = $fenster['gesehen'];
            $this->oeffne($i);
            foreach ($gesehen as $feld => $werte) {
                $this->fenster[$i]['gesehen'][$feld] += $werte;
            }

            return (bool) $antwort['success'];
        }
        $konflikt = $antwort['edit_conflict'] ?? ($veraltet ? ['reason' => 'changed'] : null);
        if (isset($antwort[EditVersionGuard::CONFLICT]) || ($konflikt !== null && $konflikt['reason'] === 'changed' && empty($konflikt['controls']))) {
            // Den Vergleich mit einer direkten Änderung prüft content-drafts-editor; hier lädt die Person neu.
            $this->oeffne($i);

            return false;
        }
        if ($konflikt !== null) {
            $fenster['klick'] = $konflikt['confirm'] ?? $konflikt['current_version'];
            $fenster['termine'] += empty($konflikt['controls']) ? [] : [$termin => true];
        }
        $this->uebernimm($i, $this->editor->state($this->key, $this->nutzer, $post, $antwort));

        return false;
    }

    /** Wartet die Arbeitsfassung auf eine Prüfung? */
    private function wartet(): bool
    {
        return (Fassung::fassung($this->key)['status'] ?? '') === ContentDraft::STATUS_PENDING;
    }

    /** War das Konto beteiligt: als Autor, mit einer Änderung oder beim Einreichen? */
    private function beteiligt(): bool
    {
        $fassung = Fassung::fassung($this->key) ?? [];
        $autor = Fassung::zeile($this->key->locale !== '' ? new DraftKey($this->key->type, $this->key->id) : $this->key)['author_id'] ?? 0;

        return in_array($this->nutzer, array_map(intval(...), [$autor, $fassung['submitted_by'] ?? 0, $fassung['created_by'] ?? 0, ...(json_decode($fassung['editors_json'] ?? '[]', true) ?: [])]), true);
    }

    /** Freigeben oder zurückgeben. @param string $schritt `approve` oder `return` */
    private function entscheide(int $i, string $schritt): bool
    {
        [$zeile, $wirksam, $fassung, $wartet, $beteiligt] = [$this->zeile(), $this->wirksam(), Fassung::fassung($this->key), $this->wartet(), $this->beteiligt()];
        $fenster = $this->fenster[$i];
        $begruendung = $schritt === 'return' && $this->treffer(20) ? ' ' : 'Bitte noch einmal ansehen';
        $post = ['draft_workflow' => $schritt, 'draft_comment' => $begruendung] + $this->formular($i);
        $antwort = $this->editor->workflow($this->key, $post, $this->nutzer);
        $this->melde($i, $schritt === 'approve' ? 'freigeben' : 'zurückgeben', $antwort, ['draft_forbidden', 'draft_invalid']);
        if ($antwort['success']) {
            $this->pruefe($wartet && !$beteiligt, 'entschieden, obwohl nichts wartet oder das Konto beteiligt war');
            $this->beendet = true;
        }
        if ($antwort['success'] && $schritt === 'approve') {
            $this->pruefe($wirksam === $fenster['zeigt'], 'freigegeben ist etwas anderes, als das Fenster zeigte: ' . json_encode(array_diff_assoc($wirksam, $fenster['zeigt'])));
            $this->pruefe($this->zeile() === $wirksam && Fassung::fassung($this->key) === null, 'veröffentlicht ist genau die geprüfte Fassung');
            $this->merkeOeffentlich();
        } else {
            $this->pruefe([$this->zeile(), $this->wirksam()] === [$zeile, $wirksam], 'Zurückgeben und Ablehnen ändern keinen Inhalt');
            $this->pruefe($this->wartet() === ($wartet && !$antwort['success']), 'der Stand der Prüfung passt zur Antwort');
            $this->pruefe($antwort['success'] || ($fassung['editors_json'] ?? null) === (Fassung::fassung($this->key)['editors_json'] ?? null), 'eine Ablehnung macht niemanden zum Mitbearbeiter');
            $this->pruefe(!$antwort['success'] || trim($begruendung) !== '', 'ohne Begründung zurückgegeben');
        }
        if ($antwort['success'] || !empty($antwort['draft_stored'])) {
            $this->oeffne($i);
        } else {
            $this->uebernimm($i, $this->editor->state($this->key, $this->nutzer, $post, $antwort));
            $this->zeigeVergleich($i, $antwort, $wirksam);
        }

        return $antwort['success'];
    }

    private function verwerfe(int $i): void
    {
        [$zeile, $wirksam] = [$this->zeile(), $this->wirksam()];
        $post = $this->formular($i);
        $antwort = $this->editor->discard($this->key, $post, $this->nutzer);
        $this->melde($i, 'verwerfen', $antwort);
        $this->pruefe($this->zeile() === $zeile, 'Verwerfen ändert die Zeile nicht');
        if ($antwort['success']) {
            foreach ($wirksam as $feld => $wert) {
                $this->pruefe($wert === $zeile[$feld] || isset($this->fenster[$i]['gesehen'][$feld][$wert]), "verworfen, obwohl nie gezeigt: {$feld}={$wert}");
            }
            $this->oeffne($i);

            return;
        }
        $this->pruefe($this->wirksam() === $wirksam, 'abgelehntes Verwerfen ändert nichts');
        // Wie die Editorseite: Das Formular steht nach jeder Ablehnung wieder da, den Vergleich zeigt es nur nach dieser.
        $this->uebernimm($i, $this->editor->state($this->key, $this->nutzer, $post, !empty($antwort['draft_compare']) ? $antwort : null));
        $this->zeigeVergleich($i, $antwort, $wirksam);
    }

    /** Nach manchen Ablehnungen steht der Vergleich mit der Arbeitsfassung offen im Editor. @param array<string, string> $wirksam */
    private function zeigeVergleich(int $i, array $antwort, array $wirksam): void
    {
        foreach (!empty($antwort['draft_compare']) ? $wirksam : [] as $feld => $wert) {
            $this->fenster[$i]['gesehen'][$feld][$wert] = true;
        }
    }

    /** Werte einer früheren Version in die Arbeitsfassung laden, auch die gerade veröffentlichten. */
    private function lade(int $i): void
    {
        [$zeile, $wirksam] = [$this->zeile(), $this->wirksam()];
        $version = [];
        foreach ($this->art['version'] as $feld) {
            $version[$feld] = $this->treffer(60) ? $zeile[$feld] : (string) array_rand($this->oeffentlich[$feld]);
        }
        $antwort = $this->editor->replace($this->key, $this->formular($i), $version, $this->nutzer);
        $this->melde($i, 'Version laden ' . json_encode($version), $antwort);
        $danach = $this->wirksam();
        $this->pruefe($this->zeile() === $zeile, 'Version laden ändert die Zeile nicht');
        foreach ($danach as $feld => $wert) {
            $this->pruefe($wert === $wirksam[$feld] || ($antwort['success'] && isset($this->fenster[$i]['gesehen'][$feld][$wirksam[$feld]])), "Version ersetzt Ungesehenes: {$feld}={$wirksam[$feld]}");
        }
        if ($antwort['success'] && ($antwort['draft'] !== null || $antwort['draft_removed'])) {
            $this->oeffne($i);
        } else {
            $this->pruefe($danach === $wirksam, 'ohne neuen Stand ist auch nichts geändert');
        }
    }

    // ── Prüfen ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, string> $zeile vorher
     * @param array<string, string> $wirksam vorher
     * @param array<string, mixed> $antwort
     * @param array<string, string> $wahl
     */
    private function pruefeSchreiben(int $i, array $zeile, array $wirksam, array $antwort, bool $veroeffentlichen, array $wahl): void
    {
        [$neueZeile, $neu] = [$this->zeile(), $this->wirksam()];
        $fenster = $this->fenster[$i];
        $gespeichert = $antwort['success'] || !empty($antwort['draft_stored']);
        foreach ($this->alle as $feld) {
            $eigen = in_array($feld, $fenster['eigene'], true);
            $zeigt = $fenster['zeigt'][$feld];
            $antwortet = $wahl[self::EINHEIT[$feld] ?? $feld] ?? '';
            if ($neueZeile[$feld] !== $zeile[$feld]) {
                $this->pruefe($veroeffentlichen && $antwort['success'], "Zeile geändert: {$feld} {$zeile[$feld]} → {$neueZeile[$feld]}");
                $this->pruefe(isset($fenster['gesehen'][$feld][$neueZeile[$feld]]), "ungesehen veröffentlicht: {$feld}={$neueZeile[$feld]}");
            }
            if ($neu[$feld] !== $wirksam[$feld]) {
                $this->pruefe($gespeichert, "Ablehnung ändert {$feld}");
                $this->pruefe(isset($fenster['gesehen'][$feld][$wirksam[$feld]]), "Fremdes ersetzt: {$feld} {$wirksam[$feld]} → {$neu[$feld]}");
                $this->pruefe(($eigen && $neu[$feld] === $zeigt) || ($antwortet === 'published' && $neu[$feld] === $zeile[$feld]), "unerwarteter Wert: {$feld} {$wirksam[$feld]} → {$neu[$feld]}");
            }
            if ($gespeichert && $eigen && $neu[$feld] !== $zeigt) {
                $this->pruefe($antwortet !== 'mine', "Antwort „meine“ gegeben, aber {$feld}={$zeigt} ist nicht gespeichert");
                $this->pruefe($antwortet !== 'theirs' || $zeigt === ($fenster['gefragt'][$feld] ?? null), "nach der Frage getippt und verworfen: {$feld}={$zeigt}");
                $this->pruefe($antwortet !== 'published' || $zeigt === $fenster['basis'][$feld], "neu getippt und verworfen: {$feld}={$zeigt}");
            }
            // Gemeldet ist „gespeichert“: Eine eigene Eingabe gilt dann, auch eine früher gesicherte. Ein nur gelesener Wert
            // darf einem neueren der Arbeitsfassung weichen, der vor dem Veröffentlichen noch gezeigt wird, aber nicht unbemerkt dem veröffentlichten.
            if ($gespeichert && $eigen && $neu[$feld] !== $zeigt && !in_array($antwortet, ['theirs', 'published'], true)) {
                $neuer = $neu[$feld] !== $zeile[$feld] && !($veroeffentlichen && $antwort['success']);
                $this->pruefe($zeigt === $fenster['basis'][$feld] && (($neuer && ($this->gesichert[$this->nutzer][$feld] ?? null) !== $zeigt) || isset($this->oeffentlich[$feld][$zeigt])), "gespeichert gemeldet, aber {$feld}={$zeigt} steht nirgends");
            }
        }
        if ($veroeffentlichen && $antwort['success']) {
            $this->pruefe($neu === $neueZeile && Fassung::fassung($this->key) === null, 'nach dem Veröffentlichen gibt es keine Arbeitsfassung');
        }
        $this->merkeOeffentlich();
        // Eine Einheit zählt als Ganzes; bei eigenen Feldern lässt sich der einzelne Wert nicht zuordnen.
        foreach ($gespeichert ? array_diff_assoc(array_diff_key($neu, self::EINHEIT), $wirksam) : [] as $feld => $wert) {
            $this->gesichert[$this->nutzer][$feld] = $wert;
        }
    }

    private function pruefe(bool $ok, string $text): void
    {
        if (!$ok) {
            throw new DomainException($text);
        }
    }

    /** @param list<string> $erwartet Ablehnungen, die bei diesem Schritt vorkommen dürfen */
    private function melde(int $i, string $was, array $antwort, array $erwartet = []): void
    {
        $ausgang = $antwort['success'] ? 'ja' : (string) ($antwort['code'] ?? (isset($antwort[EditVersionGuard::CONFLICT]) ? 'geändert' : 'abgelehnt'));
        $this->verlauf[] = "F{$i} {$was} → {$ausgang}" . ($antwort['success'] ? '' : ': ' . ($antwort['error'] ?? ''));
        $art = strtok($was, ' ,') . ' ' . $ausgang;
        self::$zaehler[$art] = (self::$zaehler[$art] ?? 0) + 1;
        $this->pruefe(!in_array($ausgang, array_diff(['draft_failed', 'draft_invalid', 'draft_forbidden', 'draft_unavailable', 'abgelehnt'], $erwartet), true), 'unerwartete Ablehnung');
    }

    // ── Hilfen ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** Angaben des neu gezeigten Formulars übernehmen; Rückfragen zeigen beide Werte. @param array<string, mixed> $stand */
    private function uebernimm(int $i, array $stand): void
    {
        $fenster = &$this->fenster[$i];
        $fenster['stand'] = $stand;
        $fenster['antworten'] = array_filter(array_map(static fn (array $frage): string => $frage['choice'] ?? '', $stand['input_conflicts']));
        [$zeile, $wirksam] = [$this->zeile(), $this->wirksam()];
        foreach ($this->alle as $feld) {
            $einheit = self::EINHEIT[$feld] ?? $feld;
            if (isset($stand['input_conflicts'][$einheit]) || isset($stand['conflicts'][$einheit])) {
                $fenster['gesehen'][$feld] += [$wirksam[$feld] => true, $zeile[$feld] => true];
            }
            if (isset($stand['input_conflicts'][$einheit])) {
                $fenster['gefragt'][$feld] = $fenster['zeigt'][$feld];
            }
        }
    }

    /** @return array<string, mixed> alle Felder, wie das Formular sie schickt */
    private function formular(int $i): array
    {
        $fenster = $this->fenster[$i];
        $post = $fenster['post'] + $fenster['stand']['fields'] + $fenster['felder'];
        foreach ($fenster['eigene'] as $feld) {
            if (isset(self::EINHEIT[$feld])) {
                $post['custom_fields'][$feld] = $fenster['zeigt'][$feld];
            } else {
                $post[$feld] = $fenster['zeigt'][$feld];
            }
        }
        // Die Texte der anderen Sprache hat ein Fenster nicht im Formular.
        $fremd = $this->art['modul'] === null ? [] : array_filter(array_keys($post), fn (string $feld): bool => in_array($feld, $this->art['modul']::FIELDS[$fenster['sprache'] === 'en' ? 'de' : 'en'], true));
        $stand = $fenster['stand'];
        if ($fenster['termin'] !== '') {
            $post = [$this->art['termin'][1] => substr($fenster['termin'], 0, 10), $this->art['termin'][2] => substr($fenster['termin'], 11, 5)] + $post;
        }

        return array_diff_key($post, array_flip($fremd)) + (array) json_decode($stand['controls'], true) + ['custom_fields_present' => '1', 'draft_version' => $stand['version'], 'draft_read' => $stand['read'],
            'draft_controls' => $stand['controls'], 'draft_confirm' => $stand['confirm'], 'draft_input_shown' => $stand['input_shown'], 'edit_conflict_confirm' => $stand['settings_confirm'], 'draft_choice_shown' => $stand['shown'], 'draft_compared' => $stand['compared'] ?? ''];
    }

    /** @return array<string, string> */
    private function werte(array $felder): array
    {
        $felder += (array) ($felder['custom_fields'] ?? []);

        return array_combine($this->alle, array_map(static fn (string $feld): string => trim((string) ($felder[$feld] ?? '')), $this->alle));
    }

    /** @return array<string, string> veröffentlichter Stand */
    private function zeile(): array
    {
        return $this->werte((array) ContentDraftService::getInstance()->providerFor($this->key)->currentFields($this->key));
    }

    /** @return array<string, string> was nach dem Veröffentlichen gälte */
    private function wirksam(): array
    {
        $vergleich = ContentDraftService::getInstance()->compare($this->key, $this->nutzer);

        return $vergleich['success'] ? $this->werte($vergleich['fields']) : $this->zeile();
    }

    private function termin(): string
    {
        return $this->art['termin'] === null ? '' : (string) Fassung::db()->get_var("SELECT {$this->art['termin'][0]} FROM {$this->art['tabelle']} WHERE id = ?", [$this->key->id]);
    }

    private function merkeOeffentlich(): void
    {
        foreach ($this->zeile() as $feld => $wert) {
            $this->oeffentlich[$feld][$wert] = true;
        }
    }

    private function treffer(int $prozent): bool
    {
        return $this->zufall->getInt(1, 100) <= $prozent;
    }
}

Fassung::db()->execute("INSERT IGNORE INTO cms_users (username, email, password, display_name, role, status) VALUES ('pruefer', 'pruefer@example.test', '', 'Prüferin', 'admin', 'active')");
$nutzer = Fassung::als('admin');
$klasse = Ablauf::ARTEN[$art]['modul'];
$modul = $klasse !== null ? new $klasse() : null;
$beginn = microtime(true);
$funde = [];
for ($nummer = 0; $nummer < $anzahl && microtime(true) - $beginn < $sekunden && count($funde) < 3; $nummer++) {
    $ablauf = new Ablauf(new \Random\Randomizer(new \Random\Engine\Mt19937($start * 100000 + $nummer)), $modul, $nutzer, $art, "ablauf-{$start}-{$nummer}", ($nummer + 1) * 1000);
    try {
        $ablauf->laufe();
    } catch (Throwable $e) {
        $funde[] = "Startwert {$start}, Ablauf {$nummer}: " . ($e instanceof DomainException ? '' : $e::class . ' ' . $e->getFile() . ':' . $e->getLine() . ' ') . $e->getMessage() . "\n    " . implode("\n    ", $ablauf->verlauf);
    }
}
ksort(Ablauf::$zaehler);
echo '@@', json_encode(['laeufe' => $nummer, 'sekunden' => round(microtime(true) - $beginn, 1), 'funde' => $funde, 'zaehler' => Ablauf::$zaehler], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '@@';
