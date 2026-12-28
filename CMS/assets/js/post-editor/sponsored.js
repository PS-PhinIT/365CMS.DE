/**
 * 365CMS Beitragseditor – Kennzeichnung „Anzeige“ (4.3.5, S-02/S-10).
 *
 * - Die Zusatzfelder (Kennzeichnung, Auftraggeber, Website, Hinweistext) erscheinen nur bei aktivem Kästchen
 *   „Gesponserter Beitrag (Anzeige)“; umgeschaltet wird das Attribut `hidden`, kein Inline-Style.
 * - Bei der Kennzeichnung „Gesponsert“ erscheint ein Hinweis, dass der Begriff auf deutschsprachigen Seiten oft nicht
 *   genügt.
 * - Redaktionshilfe: Enthält der Editor einen Link mit `rel="sponsored"` (Inline-Link, Linkbeziehung eines Buttons oder
 *   einer Link-Karte, `<a rel="sponsored">` im HTML eines HTML- oder Code-Blocks), der Beitrag ist aber nicht gekennzeichnet,
 *   zeigt die Checkliste den Hinweis „Beitrag als Anzeige kennzeichnen?“ (kein Pflichtpunkt). Dieselbe Prüfung macht
 *   der Server beim Laden (PostPublishChecklistService::containsSponsoredLinks()).
 *
 * Texte kommen aus dem Formular (Sprachdateien über `__()`); das Modul erzeugt keine eigenen Texte.
 */

// Inline-Links, Button (Kontrollkästchen „Linkbeziehung“) und Link-Karte (`data-cms-block-rel`, editor-init.js).
const SPONSORED_LINK_SELECTOR = 'a[rel~="sponsored" i], input[data-block-rel="sponsored"]:checked, [data-cms-block-rel~="sponsored"]';
// HTML als Text (HTML-Block „raw“, Code-Block): dieselbe Regel wie PostPublishChecklistService::valueHasSponsoredLink()
// für Stringwerte. Das raw-Tool zeigt HTML in einer <textarea>, dort entsteht kein <a>-Element (Audit 4.3.6, AJS-03).
const SPONSORED_HTML_PATTERN = /<a\b[^>]*\brel\s*=\s*(["'])[^"']*?(?<![\w-])sponsored(?![\w-])[^"']*\1/i;

export function htmlHasSponsoredLink(value) {
    const html = String(value || '');
    return html.toLowerCase().includes('sponsored') && SPONSORED_HTML_PATTERN.test(html);
}

export function initSponsored(form, { announce = null } = {}) {
    const group = form.querySelector('[data-sponsored-group]');
    const checkbox = document.getElementById('sponsoredEnabled');
    if (!group || !(checkbox instanceof HTMLInputElement)) {
        return null;
    }

    const details = group.querySelector('[data-sponsored-details]');
    const labelSelect = document.getElementById('sponsoredLabel');
    const warning = group.querySelector('[data-sponsored-warning]');
    const linkHint = document.querySelector('[data-sponsored-link-hint]');
    const jumpButton = linkHint ? linkHint.querySelector('[data-sponsored-jump]') : null;
    const holders = Array.from(document.querySelectorAll('.editorjs-holder'));

    function editorHasSponsoredLinks() {
        return holders.some((holder) => holder.querySelector(SPONSORED_LINK_SELECTOR) !== null
            || Array.from(holder.querySelectorAll('textarea')).some((field) => htmlHasSponsoredLink(field.value)));
    }

    function updateDetails() {
        if (details) {
            details.hidden = !checkbox.checked;
        }
    }

    function updateWarning() {
        if (warning && labelSelect instanceof HTMLSelectElement) {
            warning.hidden = labelSelect.value !== 'gesponsert';
        }
    }

    let hintTimer = 0;
    function updateLinkHint() {
        if (!linkHint) {
            return;
        }
        // Vor dem ersten Rendern des Editors gilt der Befund des Servers.
        const rendered = holders.some((holder) => holder.querySelector('.ce-block') !== null);
        const hasLinks = rendered ? editorHasSponsoredLinks() : !linkHint.hidden;
        const show = hasLinks && !checkbox.checked;
        if (linkHint.hidden === show) {
            linkHint.hidden = !show;
        }
    }

    function scheduleLinkHint() {
        window.clearTimeout(hintTimer);
        hintTimer = window.setTimeout(updateLinkHint, 250);
    }

    checkbox.addEventListener('change', () => {
        updateDetails();
        updateLinkHint();
    });
    if (labelSelect instanceof HTMLSelectElement) {
        labelSelect.addEventListener('change', updateWarning);
    }

    if (jumpButton instanceof HTMLButtonElement) {
        jumpButton.addEventListener('click', () => {
            const panel = checkbox.closest('details');
            if (panel instanceof HTMLDetailsElement && !panel.open) {
                panel.open = true;
            }
            checkbox.focus();
            checkbox.scrollIntoView({ block: 'center', behavior: 'smooth' });
            if (typeof announce === 'function') {
                announce(String(checkbox.closest('label')?.textContent || '').trim());
            }
        });
    }

    if ('MutationObserver' in window && holders.length > 0) {
        const observer = new MutationObserver(scheduleLinkHint);
        holders.forEach((holder) => observer.observe(holder, {
            subtree: true,
            childList: true,
            attributes: true,
            attributeFilter: ['rel', 'data-cms-block-rel'],
        }));
    }
    // Kontrollkästchen ändern nur die Eigenschaft `checked`, kein Attribut; Eingaben in Textfeldern (HTML-Block) nur `value`.
    holders.forEach((holder) => {
        holder.addEventListener('change', scheduleLinkHint);
        holder.addEventListener('input', scheduleLinkHint);
    });

    updateDetails();
    updateWarning();

    return { refresh: updateLinkHint };
}
