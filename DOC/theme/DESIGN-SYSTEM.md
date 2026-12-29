# 365CMS Projektdokumentation | Theme: Design-System

> **Stand:** 2026-12-29 | **Version:** 4.3.10 | **Referenz-Theme:** `cms-default` 1.2.0 („Meridian“)

## English (summary)

There are two visual systems: the **frontend theme** (here `cms-default`, a single `style.css` built on CSS custom properties that the theme customizer overrides at runtime) and the **admin/member UI** (Tabler with Tabler Icons plus `CMS/assets/css/admin*.css`, `member-dashboard.css`). Theme design tokens are declared in `:root` and rewritten by `MeridianCMSDefaultTheme::outputCustomStyles()` from customizer values; fonts come from the font manager (local files) or Google Fonts depending on `privacy_use_local_fonts`.

## Deutsch

### Design-Tokens von `cms-default` (`style.css`, `:root`)

| Gruppe | Variablen (Standard) |
|---|---|
| Text | `--ink` `#1a1a18`, `--ink-soft` `#3d3d3a`, `--ink-muted` `#6b6b65`, `--ink-ghost` `#6e6e68` (seit 4.2.14 dunkler, Kontrast mindestens 4,5:1) |
| Flächen | `--ground` `#f7f6f2` (warmes Off-White), `--surface` `#ffffff`, `--surface-tint` `#f2f1ec` |
| Linien | `--rule` `#e2e0d8`, `--rule-heavy` `#c8c6bc` (Schaltflächen, Schlagwörter, Seitenzahlen), `--input-border` `#8a887f` (Rahmen der Eingabefelder, 3,5:1 auf Weiß, 3,3:1 auf `--ground`, 3,1:1 auf `--surface-tint`) |
| Farbschema | `color-scheme: light`: das Theme hat nur ein helles Farbschema; Formularelemente und Bildlaufleisten bleiben auch bei dunklem System hell |
| Akzent | `--accent` `#c0862a` (Deep Amber), `--accent-text` `#8f5f15` (Akzent als Textfarbe, WCAG AA auf hellen Flächen), `--accent-light`, `--accent-mid`; zur Laufzeit zusätzlich `--accent-dark` |
| Code | `--code-bg` `#1e1e1c`, `--code-border` `#2e2e2a` |
| Tags | `--tag-bg` `#edece6`, `--tag-color` `#5a5a52` |
| Schrift | `--font-serif` Libre Baskerville, `--font-sans` DM Sans, `--font-mono` DM Mono |
| Layout | `--nav-h` 52px, `--max` 1140px (Seitenbreite), `--col` 680px (Textspalte), `--r` 3px (Radius), `--card-gap` |
| Schatten | `--shadow-sm`, `--shadow-md`, `--shadow-lg` |

Grundtypografie: 15 px, Zeilenhöhe 1,6, Sticky-Footer-Layout (`body` als Flex-Spalte).

Seit 4.3.6 gilt außerdem:

- `body` hat `overflow-wrap: anywhere`: Lange Wörter und Adressen brechen in jedem Text um, nicht nur in Titeln, also auch in Schlagwörtern, Kategorien, Autorennamen und Kommentaren von Besuchern (Name und Text). `anywhere` senkt auch die Mindestbreite eines Elements; dazu haben `.content-main`, `.sidebar`, `.comment-body`, `.author-box-info` und das letzte Glied der Brotkrumen `min-width: 0`. Ein langes Wort oder eine lange Adresse verbreitert damit bei 320 px weder Liste noch Sidebar noch Beitrag. Die Brotkrumen (`.breadcrumb-inner`) brechen in Zeilen um (`flex-wrap: wrap`), damit kurze Glieder wie „Startseite“ ganz bleiben. Eigene Flex-Zeilen mit kurzen Beschriftungen in Child-Themes brauchen dasselbe (`flex-wrap: wrap` oder `flex-shrink: 0`), sonst trennt der Browser sie bei Platzmangel mitten im Wort.
- Das Badge „UPDATE“ (`.meridian-update-badge`) steht in `--ink-soft` bei 0,7 rem (vorher `--ink-ghost` bei 0,56 rem, 4,26:1).
- Druckansicht (`@media print`): Sprunglink, Kopf, Kategorie-Leiste, Mobilmenü, Sidebar, Teilen-Knöpfe, Newsletter, verwandte Beiträge, Kommentarformular, Fuß, Cookie-Banner und „Nach oben“ sind ausgeblendet; schwarzer Text auf Weiß, Inhalt in voller Breite, das Ziel externer Links (`a[href^="http"]`) steht in Klammern hinter dem Linktext.

### Customizer → CSS-Variablen

`outputCustomStyles()` liest Werte über `ThemeCustomizer::get()` und gibt einen `:root`-Block mit Nonce aus:

| Customizer (Bereich → Schlüssel) | Variable / Wirkung |
|---|---|
| `colors → accent_color`, `accent_dark_color` | `--accent`, `--accent-dark`, abgeleitet `--accent-light`, `--accent-mid` |
| `colors → ink_color`, `ink_soft_color`, `ink_muted_color` | `--ink`, `--ink-soft`, `--ink-muted` (+ abgeleitet `--ink-ghost`) |
| `colors → ground_color`, `surface_color`, `surface_tint_color`, `rule_color` | Flächen und Linien; `ground_color` ist seit 4.3.6 auch die Farbe von `<meta name="theme-color">` |
| `colors → rule_heavy_color` | `--rule-heavy` (seit 4.3.6 eigener Wert; vorher gab die Laufzeit hier `--rule` aus) |
| `colors → input_border_color` | `--input-border` für `.form-control`, `.form-field input/textarea`; wird abgedunkelt, bis er gegen `--surface`, `--ground` und `--surface-tint` (Kommentarformular, Suchkopf der Suchseite) mindestens 3:1 erreicht (seit 4.3.6) |
| `colors → header_bg_color`, `header_stripe_color`, `link_color`, `link_hover_color`, `category_bar_bg`, `category_bar_text` | Header, Links, Kategorie-Leiste |
| `footer → footer_bg_color`, `footer_text_color`, `footer_accent_color` | Footer |
| `layout → max_width`, `post_col_width`, `border_radius`, `card_gap`, `sticky_header` | `--max`, `--col`, `--r`, `--card-gap`, Sticky-Verhalten |
| `typography → font_size_base`, `line_height`, `heading_weight`, `font_family_body`, `font_family_heading`, `letter_spacing_headings`, `h1_size` … | Schriftgrößen, -familien, Gewichte |

### Schriften

- Standard: Libre Baskerville (Überschriften), DM Sans (Text), DM Mono (Code).
- Mit `privacy_use_local_fonts = 1` werden lokal installierte Schriften aus `uploads/fonts/` verwendet ([../admin/themes-design/FONTS.md](../admin/themes-design/FONTS.md)); sonst Google Fonts mit Preconnect.

### Admin- und Mitglieder-Oberfläche

- **Tabler** (`CMS/assets/tabler/`) mit **Tabler Icons** (`CMS/assets/tabler-icons/`, Klassen `ti ti-<name>`).
- Eigene Styles: `CMS/assets/css/admin*.css` (u. a. `admin-plugins.css` für ein einheitliches Plugin-Design), `member-dashboard.css`, `editorjs-content.css` (Inhaltsdarstellung), `hub-sites.css`, `cms-cookie-consent.css`, `cms-mfa.css`.
- Mitglieder-Dashboard-Farben (Primär, Akzent, Hintergrund, Karten, Text, Rahmen) werden im Admin unter *Mitglieder-Dashboard → Design* gesetzt.
- Login-Seiten der CMS-Loginseite haben ein eigenes, konfigurierbares Farbschema ([../admin/themes-design/CMS-LOGINPAGE.md](../admin/themes-design/CMS-LOGINPAGE.md)).
- Das Theme-Stylesheet wird über den Hook `head` auch im Mitgliederbereich geladen. Seit 4.3.4 setzt `member-dashboard.css` die Regeln für Beitragskarten dort zurück (`body.member-shell`): Absätze in Karten werden nicht mehr auf drei Zeilen gekürzt, Karten schneiden keinen Inhalt ab (`overflow: visible`), der Kartenfuß ist keine Flexzeile mehr (`text-end` wirkt wieder). Karten mit langen Hinweisen werden dadurch höher. Ein Theme, das im Mitgliederbereich bewusst kürzen will, braucht eine eigene Klasse mit höherer Spezifität.

### Gestaltungsregeln

1. Farben, Abstände, Radien ausschließlich über Variablen: dann greifen Customizer-Änderungen überall.
2. Kontraste mindestens WCAG AA (Text 4,5:1 auf `--ground`/`--surface`), Fokusrahmen und Formularränder mindestens 3:1 (WCAG 1.4.11); `cms-default` erfüllt das für Text und Fokusrahmen seit 4.2.14, für die Rahmen der Eingabefelder seit 4.3.6 (`--input-border`, vorher 1,3:1). Den Seitenfuß gestaltet `cms-default` nur über `.site-footer`, nicht über das Element `footer`, damit Fußzeilen in Inhalten (z. B. Community-Beiträge) ihre eigenen Farben behalten.
3. Keine Inline-`style`-Attribute (CSP ohne `'unsafe-inline'`); der Core schreibt sie nur in vollständigen HTML-Seiten in Nonce-Klassen um, nicht in AJAX-Antworten oder per JavaScript gesetzt ([THEME-DEVELOPMENT.md §5](THEME-DEVELOPMENT.md#5-sicherheit--csp)).
4. Responsiv: Breakpoint des mobilen Menüs bei 720 px.
5. Textabstände (WCAG 1.4.12): Zeilenhöhe 1,5, Buchstabenabstand 0,12 em, Wortabstand 0,16 em und Absatzabstand 2 em dürfen keinen Text abschneiden oder überdecken. Admin und Mitgliederbereich kürzen deshalb seit 4.3.4 keine Beschriftungen mehr mit „…“, wo der volle Text sonst fehlt: Einträge der Mitglieder-Navigation, Name der aktuellen Seite in der Admin-Topbar und die Begrüßungszeile des Dashboards brechen um; im Seitenkopf des Admins rutschen Aktionsbuttons unter den Titel, statt ihn zu überdecken; Buttons in Karten brechen bei schmalen Fenstern (unter 576 px) um, seit 4.3.5 auch auf Admin-Seiten ohne `.page-body` (etwa die KI-Übersetzung); im Menü-Editor rutscht „Bearbeiten“ in der Karte „Theme-Positionen“ unter den Positionsnamen, wenn die Breite nicht reicht. Bewusst einzeilig bleiben Abzeichen (`.badge`), Datentabellen in ihrem Bildlauf, die übergeordneten Stufen der Topbar (Links mit vollem Ziel) und die Teaser der Startseite (Volltext im verlinkten Beitrag).

### Verwandte Dokumente

[COMPONENTS.md](COMPONENTS.md) · [THEME-DEVELOPMENT.md](THEME-DEVELOPMENT.md) · [../admin/themes-design/CUSTOMIZER.md](../admin/themes-design/CUSTOMIZER.md) · [../assets/css/README.md](../assets/css/README.md)
