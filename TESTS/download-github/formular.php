<?php
/**
 * Seiten der Verwaltung wie ein Browser ohne JavaScript bedienen: Formular suchen, Felder übernehmen, einen Knopf drücken, der Weiterleitung folgen.
 */

declare(strict_types=1);

final class Formular
{
    public string $html = '';
    public string $adresse = '';
    private DOMXPath $suche;

    public function __construct(public readonly LiveSite $site, private readonly string $jar)
    {
    }

    public function oeffne(string $pfad): int
    {
        $pfad = str_replace($this->site->base, '', $pfad);
        $antwort = $this->site->request($pfad, $this->jar);
        for ($i = 0; $i < 3 && in_array($antwort['status'], [302, 303], true); $i++) {
            $pfad = str_replace($this->site->base, '', $antwort['location']);
            $antwort = $this->site->request($pfad, $this->jar);
        }
        $this->adresse = $pfad;
        $this->lies($antwort['body']);

        return $antwort['status'];
    }

    private function lies(string $html): void
    {
        $this->html = $html;
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8">' . ($html !== '' ? $html : '<html></html>'));
        libxml_clear_errors();
        $this->suche = new DOMXPath($dom);
    }

    /** @return list<DOMElement> */
    public function alle(string $xpath, ?DOMNode $in = null): array
    {
        return array_values(array_filter(iterator_to_array($this->suche->query($xpath, $in) ?: []), static fn (DOMNode $knoten): bool => $knoten instanceof DOMElement));
    }

    /** Text des ersten Treffers mit einfachen Leerzeichen */
    public function text(string $xpath): string
    {
        $treffer = $this->alle($xpath);

        return $treffer === [] ? '' : trim((string) preg_replace('/\s+/u', ' ', $treffer[0]->textContent));
    }

    /** Meldung nach einer Aktion, mit Einzelheiten */
    public function meldung(): string
    {
        return $this->text('//*[@id="cms-main"]//div[contains(@class, "alert") and not(@role="note") and not(@role="group") and not(contains(., "Wartungsmodus"))]');
    }

    /**
     * Formular mit `action` absenden.
     *
     * @param array<string, string|list<string>|null> $felder überschreibt, was im Formular steht; null lässt ein Feld weg
     * @param string $knopf `name` oder `name=wert` des Knopfes
     * @param string $bei weitere Bedingung als XPath am Formular
     */
    public function sende(string $aktion, array $felder = [], string $knopf = '', string $bei = ''): int
    {
        $formulare = $this->alle('//form[.//input[@name="action" and @value="' . $aktion . '"]]' . ($bei !== '' ? '[' . $bei . ']' : ''));
        if ($formulare === []) {
            throw new RuntimeException("Formular {$aktion} fehlt auf {$this->adresse}: " . $this->meldung());
        }
        $form = $formulare[0];
        $paare = [];
        foreach ($this->alle('.//input[@name] | .//select[@name] | .//textarea[@name]', $form) as $feld) {
            $art = $feld->nodeName === 'input' ? strtolower($feld->getAttribute('type')) : $feld->nodeName;
            if ($feld->hasAttribute('disabled') || in_array($art, ['submit', 'file', 'button'], true) || (in_array($art, ['checkbox', 'radio'], true) && !$feld->hasAttribute('checked'))) {
                continue;
            }
            if ($art === 'select') {
                $gewaehlt = $this->alle('.//option[@selected]', $feld) ?: ($feld->hasAttribute('multiple') ? [] : array_slice($this->alle('.//option', $feld), 0, 1));
                foreach ($gewaehlt as $option) {
                    $paare[] = [$feld->getAttribute('name'), $option->getAttribute('value')];
                }
                continue;
            }
            $paare[] = [$feld->getAttribute('name'), $art === 'textarea' ? $feld->textContent : ($feld->hasAttribute('value') ? $feld->getAttribute('value') : ($art === 'checkbox' ? 'on' : ''))];
        }
        if ($knopf !== '') {
            [$name, $wert] = explode('=', $knopf, 2) + [1 => null];
            $treffer = array_values(array_filter($this->alle('.//button[@name="' . $name . '"]', $form), static fn (DOMElement $b): bool => $wert === null || $b->getAttribute('value') === $wert));
            if ($treffer === [] || $treffer[0]->hasAttribute('disabled')) {
                throw new RuntimeException("Knopf {$knopf} fehlt auf {$this->adresse}");
            }
            $paare[] = [$name, $treffer[0]->getAttribute('value')];
        }
        foreach ($felder as $name => $wert) {
            $paare = array_values(array_filter($paare, static fn (array $paar): bool => $paar[0] !== (string) $name));
            foreach ($wert === null ? [] : (array) $wert as $einzeln) {
                $paare[] = [(string) $name, $einzeln];
            }
        }
        parse_str(implode('&', array_map(static fn (array $paar): string => rawurlencode($paar[0]) . '=' . rawurlencode((string) $paar[1]), $paare)), $post);
        $ziel = $form->getAttribute('action') !== '' ? explode('#', $form->getAttribute('action'))[0] : $this->adresse;
        $antwort = $this->site->request($ziel, $this->jar, $post);
        $status = $antwort['status'];
        if (in_array($status, [302, 303], true)) {
            $this->oeffne($antwort['location']);
        } elseif ($status === 200) {
            // Rückfragen sind die Antwort selbst.
            $this->lies($antwort['body']);
        } else {
            throw new RuntimeException("{$aktion}: Antwort {$status} " . substr(strip_tags($antwort['body']), 0, 300));
        }

        return $status;
    }
}
