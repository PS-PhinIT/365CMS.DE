/**
 * Meridian CMS Default – Theme JavaScript
 *
 * Vanilla ES2020+, kein jQuery, kein externes Framework.
 * Enthält: Suche (Sofortfilter), Mobile Navigation, Untermenüs, Header-Suche,
 *          Passwort-Toggle, Scroll-To-Top, Sprunglink und Anker.
 */

'use strict';

(function () {

    // ── Hilfsfunktionen ────────────────────────────────────────────────────

    /**
     * Einfacher Query-Selektor
     * @param {string} sel
     * @param {Element|Document} ctx
     * @returns {Element|null}
     */
    const $ = (sel, ctx = document) => ctx.querySelector(sel);
    const $$ = (sel, ctx = document) => Array.from(ctx.querySelectorAll(sel));

    // ── Suche: Typ und Sortierung sofort anwenden ──────────────────────────

    $$('[data-search-autosubmit]').forEach((select) => {
        select.addEventListener('change', () => {
            const form = select.form;
            if (!form) return;
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                form.submit();
            }
        });
    });

    // ── Mobile Navigation ──────────────────────────────────────────────────

    const navToggle       = $('#navToggle');
    const mobileNavPanel  = $('#mobileNavPanel');
    const mobileNavOverlay = $('#mobileNavOverlay');
    const mobileNavClose  = $('#mobileNavClose');

    // Solange das Menü offen ist, bleibt der Rest der Seite inert: sonst springt die Tabulatortaste in Links,
    // die hinter dem Menü liegen und verdeckt sind (WCAG 2.4.11, AP-14, Nachtrag 13.12.2026).
    let inertedSiblings = [];

    function setBackgroundInert(on) {
        if (on) {
            inertedSiblings = Array.prototype.filter.call(document.body.children, (el) => (
                el !== mobileNavPanel && el !== mobileNavOverlay && el.tagName !== 'SCRIPT' && !el.hasAttribute('inert')
            ));
            inertedSiblings.forEach((el) => el.setAttribute('inert', ''));
            return;
        }
        inertedSiblings.forEach((el) => el.removeAttribute('inert'));
        inertedSiblings = [];
    }

    function openMobileNav() {
        if (!mobileNavPanel) return;
        mobileNavPanel.removeAttribute('aria-hidden');
        mobileNavPanel.removeAttribute('inert');
        mobileNavPanel.classList.add('is-open');
        if (mobileNavOverlay) {
            mobileNavOverlay.removeAttribute('aria-hidden');
            mobileNavOverlay.classList.add('is-visible');
        }
        document.body.style.overflow = 'hidden';
        if (navToggle) navToggle.setAttribute('aria-expanded', 'true');
        setBackgroundInert(true);
        if (mobileNavClose) mobileNavClose.focus();
    }

    function closeMobileNav() {
        if (!mobileNavPanel) return;
        const wasOpen = mobileNavPanel.classList.contains('is-open');
        setBackgroundInert(false);
        if (wasOpen && navToggle && mobileNavPanel.contains(document.activeElement)) navToggle.focus();
        mobileNavPanel.setAttribute('aria-hidden', 'true');
        mobileNavPanel.setAttribute('inert', '');
        mobileNavPanel.classList.remove('is-open');
        if (mobileNavOverlay) {
            mobileNavOverlay.setAttribute('aria-hidden', 'true');
            mobileNavOverlay.classList.remove('is-visible');
        }
        document.body.style.overflow = '';
        if (navToggle) navToggle.setAttribute('aria-expanded', 'false');
    }

    if (navToggle)       navToggle.addEventListener('click', openMobileNav);
    if (mobileNavClose)  mobileNavClose.addEventListener('click', closeMobileNav);
    if (mobileNavOverlay) mobileNavOverlay.addEventListener('click', closeMobileNav);

    // ── Desktop-Untermenüs (.nav-group im Header) ──────────────────────────
    // Ohne Skript öffnet CSS das Untermenü bei Zeiger (:hover) und Tastaturfokus (:focus-within). Das Skript ergänzt den Zustand
    // für Screenreader (aria-haspopup, aria-expanded) und schließt das Untermenü mit Escape (Audit 4.3.6, THEME-23).

    const navGroups = $$('.nav-group');

    function setNavGroup(group, open) {
        const link = group.querySelector(':scope > a');
        if (link) link.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    navGroups.forEach((group) => {
        const link = group.querySelector(':scope > a');
        const dropdown = group.querySelector(':scope > .nav-dropdown');
        if (!link || !dropdown) return;

        link.setAttribute('aria-haspopup', 'true');
        link.setAttribute('aria-expanded', 'false');

        group.addEventListener('mouseenter', () => {
            group.classList.remove('is-dismissed');
            setNavGroup(group, true);
        });
        group.addEventListener('mouseleave', () => {
            if (!group.contains(document.activeElement) || group.classList.contains('is-dismissed')) setNavGroup(group, false);
        });
        group.addEventListener('focusin', () => {
            if (!group.classList.contains('is-dismissed')) setNavGroup(group, true);
        });
        group.addEventListener('focusout', (event) => {
            if (group.contains(event.relatedTarget)) return;
            group.classList.remove('is-dismissed');
            if (!group.matches(':hover')) setNavGroup(group, false);
        });
        group.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape' || group.classList.contains('is-dismissed')) return;
            group.classList.add('is-dismissed');
            setNavGroup(group, false);
            link.focus();
            // Escape gehört dem Untermenü: Suche und Mobilmenü bleiben unberührt.
            event.stopPropagation();
        });
    });

    // ── Escape: schließt nur, was offen ist ───────────────────────────────
    // Ohne diese Prüfung holte Escape den Fokus aus jedem Formularfeld in den Suchknopf (Audit 4.3.6, THEME-04).

    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        if (mobileNavPanel && mobileNavPanel.classList.contains('is-open')) {
            closeMobileNav();
            return;
        }
        if (headerSearch && headerSearch.classList.contains('is-open')) {
            closeSearch();
        }
    });

    // ── Suche (Header Search Bar) ──────────────────────────────────────────

    const searchToggle = $('#searchToggle');
    const headerSearch = $('#headerSearch');
    const searchClose  = $('#searchClose');

    function openSearch() {
        if (!headerSearch) return;
        headerSearch.removeAttribute('aria-hidden');
        headerSearch.classList.add('is-open');
        if (searchToggle) searchToggle.setAttribute('aria-expanded', 'true');
        const input = $('input[type="search"]', headerSearch);
        if (input) setTimeout(() => input.focus(), 50);
    }

    function closeSearch(restoreFocus = true) {
        if (!headerSearch || !headerSearch.classList.contains('is-open')) return;
        // Den Fokus nur zurückholen, wenn er in der Suche war; Escape im Kommentarfeld bei noch offener Suche lässt ihn im Feld.
        const focusInside = headerSearch.contains(document.activeElement);
        headerSearch.setAttribute('aria-hidden', 'true');
        headerSearch.classList.remove('is-open');
        if (searchToggle) {
            searchToggle.setAttribute('aria-expanded', 'false');
            if (restoreFocus && focusInside) searchToggle.focus();
        }
    }

    if (searchToggle) {
        searchToggle.addEventListener('click', () => {
            if (headerSearch && headerSearch.classList.contains('is-open')) {
                closeSearch();
            } else {
                openSearch();
            }
        });
    }
    if (searchClose)  searchClose.addEventListener('click', () => closeSearch());
    if (headerSearch) {
        headerSearch.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') closeSearch();
        });
    }

    // ── Passwort-Toggle ────────────────────────────────────────────────────

    $$('.form-password-toggle').forEach((btn) => {
        btn.addEventListener('click', () => {
            const wrap  = btn.closest('.form-control-wrap--password');
            const input = wrap ? $('input', wrap) : null;
            if (!input) return;
            const isText = input.type === 'text';
            input.type = isText ? 'password' : 'text';
            // Audit 4.3.6 (THEME-27): Beschriftungen in der Seitensprache aus data-label-show/-hide der Vorlage.
            const label = isText ? btn.dataset.labelShow : btn.dataset.labelHide;
            if (label) btn.setAttribute('aria-label', label);
        });
    });

    // ── Scroll-To-Top ──────────────────────────────────────────────────────

    const scrollTopBtn = $('#scrollTop');

    if (scrollTopBtn) {
        window.addEventListener('scroll', () => {
            if (window.scrollY > 400) {
                scrollTopBtn.classList.add('is-visible');
            } else {
                scrollTopBtn.classList.remove('is-visible');
            }
        }, { passive: true });

        scrollTopBtn.addEventListener('click', () => {
            window.scrollTo({ top: 0, behavior: prefersReducedMotion() ? 'auto' : 'smooth' });
        });
    }

    // ── Sprunglink und Anker ───────────────────────────────────────────────
    // Scrollt unter den fixierten Header, verschiebt den Fokus auf das Ziel (sonst führt der nächste Tab zurück in den Header,
    // WCAG 2.4.1) und setzt den Hash. Weiches Scrollen nur ohne reduzierte Bewegung: CSS scroll-behavior wirkt nicht auf ein
    // im Skript gesetztes behavior (Audit 4.3.6, THEME-03).

    const siteHeader = $('.site-header');

    function prefersReducedMotion() {
        return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }

    function headerOffset() {
        if (!siteHeader) return 16;
        const position = window.getComputedStyle(siteHeader).position;
        return position === 'fixed' || position === 'sticky' ? siteHeader.offsetHeight + 16 : 16;
    }

    $$('a[href^="#"]').forEach((anchor) => {
        anchor.addEventListener('click', (e) => {
            let targetId = anchor.getAttribute('href').slice(1);
            if (!targetId) return;
            try {
                targetId = decodeURIComponent(targetId);
            } catch {
                return;
            }
            const target = document.getElementById(targetId);
            if (!target) return;
            e.preventDefault();
            const top = target.getBoundingClientRect().top + window.scrollY - headerOffset();
            window.scrollTo({ top: Math.max(0, top), behavior: prefersReducedMotion() ? 'auto' : 'smooth' });
            if (!target.hasAttribute('tabindex') && !target.matches('a[href], button, input, select, textarea, summary')) {
                target.setAttribute('tabindex', '-1');
            }
            target.focus({ preventScroll: true });
            if (window.history && typeof window.history.replaceState === 'function') {
                window.history.replaceState(window.history.state, '', '#' + encodeURIComponent(targetId));
            }
        });
    });

})();
