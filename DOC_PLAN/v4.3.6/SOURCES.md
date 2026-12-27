# 365CMS 4.3.6: Quellen

> **Stand:** 2026-12-27 | **Abrufdatum aller Webquellen:** 2026-12-27

**Hinweis:** Alles Rechtliche in diesem Ordner ist Information, keine Rechtsberatung. Urteile sind überwiegend aus
Kanzlei- und Fachberichten zusammengefasst, nicht aus den Volltexten. Die Google- und schema.org-Seiten konnten in
der Recherchesitzung nicht direkt abgerufen werden (Netzwerkfreigabe fehlte); die Aussagen stützen sich auf
Suchtreffer mit Auszügen der offiziellen Seiten. Auch bei der Prüfung am 27.12.2026 war `developers.google.com`
nicht erreichbar; keine Webquelle ist damit erneut bestätigt. Vor einer Übernahme in `DOC/` gegen die Live-Seiten
prüfen und in `DOC/` nur als Information mit Quelle formulieren.

## Google Search Central

| Quelle | Aussage für 4.3.6 |
|---|---|
| [Ausgehende Links eingrenzen](https://developers.google.com/search/docs/crawling-indexing/qualify-outbound-links) (DE: `?hl=de`) | `sponsored` für bezahlte Links, `ugc` für Nutzerinhalte, `nofollow` sonst; Werte kombinierbar; „follow“ ist kein Wert |
| [Evolving nofollow](https://developers.google.com/search/blog/2019/09/evolving-nofollow-new-ways-to-identify) (10.09.2019) | Werte sind Hinweise; `rel="ugc sponsored"` gültig; falsches `sponsored` hat geringe Folgen |
| [Spam-Richtlinien, Link-Spam](https://developers.google.com/search/docs/essentials/spam-policies) | gekaufte Links ohne `nofollow`/`sponsored` verstoßen gegen die Richtlinie |
| [Link tagging and link spam update](https://developers.google.com/search/blog/2021/07/link-tagging-and-link-spam-update) (07/2021) | Affiliate-Links mit `sponsored` kennzeichnen |
| [Site reputation abuse](https://developers.google.com/search/blog/2024/11/site-reputation-abuse) (11/2024) | Fremdinhalte offenlegen; korrekt gekennzeichnete Advertorials zulässig (laut Sekundärberichten) |
| [Google-News-Richtlinien](https://support.google.com/news/publisher-center/answer/6204050) | Sponsoring klar offenlegen; kein Ausschlussgebot für `news.xml`. Grundlage für die vorsichtige Voreinstellung in D436-17 |
| [Article structured data](https://developers.google.com/search/docs/appearance/structured-data/article) | keine Eigenschaft für gesponserte Inhalte, kein Rich Result |
| [Publication dates](https://developers.google.com/search/docs/appearance/publication-dates) | sichtbares Datum und `dateModified` müssen übereinstimmen |

## schema.org und HTML

| Quelle | Aussage |
|---|---|
| [schema.org/sponsor](https://schema.org/sponsor) | auf `CreativeWork`; Wert `Organization` oder `Person`; Grundlage für D436-15 |
| [WHATWG HTML, Link types](https://html.spec.whatwg.org/multipage/links.html) | `nofollow`, `noopener`, `noreferrer`, `external`, `author`, `bookmark`, `license`, `tag` sind HTML-Linktypen; `sponsored` und `ugc` stehen nicht im Standard, sondern gehen auf Google (2019) zurück (Registrierung als Erweiterung nicht verifiziert) |
| [HTMLPurifier `Attr.AllowedRel`](https://htmlpurifier.org/live/configdoc/plain.html#Attr.AllowedRel) | Standard leer, dann wird jedes `rel` entfernt |

## Recht Deutschland und EU (Information, keine Rechtsberatung)

| Quelle | Aussage |
|---|---|
| [UWG § 5a](https://www.gesetze-im-internet.de/uwg_2004/__5a.html) Abs. 4 | kommerziellen Zweck kenntlich machen; Gegenleistung wird vermutet. Letzte Änderung laut Sekundärquellen 12.05.2026, Wortlaut prüfen |
| [UWG Anhang Nr. 11](https://www.gesetze-im-internet.de/uwg_2004/anhang.html) | als Information getarnte Werbung stets unzulässig |
| [MStV § 22](https://www.gesetze-bayern.de/Content/Document/MStV-22) Abs. 1 | Werbung klar erkennbar und eindeutig getrennt |
| [DDG § 6](https://www.gesetze-im-internet.de/ddg/__6.html) Abs. 1 | kommerzielle Kommunikation erkennbar; Auftraggeber identifizierbar → Feld Sponsorname |
| [DSA Art. 26](https://dejure.org/gesetze/DSA/26.html) | gilt für Online-Plattformen; für redaktionelle CMS-Beiträge meist nicht einschlägig |
| BGH I ZR 2/11 „GOOD NEWS II“ (06.02.2014), [Bericht](https://www.ra-plutte.de/bgh-zu-bezahlten-redaktionellen-artikeln-sponsored-by-reicht-nicht) | „sponsored by“ reicht nicht; Grundlage für D436-07 |
| BGH I ZR 161/09 „Flappe“, [Volltext](https://rewis.io/urteile/urteil/xs6-01-07-2010-i-zr-16109/) | getarnte Werbung |
| BGH I ZR 90/20, 125/20, 126/20 (09.09.2021), [IHK Chemnitz](https://www.ihk.de/chemnitz/recht-und-steuern/rechtsinformationen/internetrecht/kennzeichnung-von-werbung-durch-influencer-5270264) | Kennzeichnung bei Gegenleistung; § 22 MStV vor § 5a UWG ([omsels.info](https://www.omsels.info/?page_id=11028)) |
| OLG München 29 U 2633/24 (30.10.2025), [Bericht](https://www.ra-plutte.de/olg-muenchen-werbekennzeichnung-online-teaser/), [Volltext](https://www.gesetze-bayern.de/Content/Document/Y-300-Z-GRURRS-B-2025-N-38058) | schon der Teaser muss als Werbung erkennbar sein; Grundlage für D436-08 |
| OLG Köln 6 W 102/20, LG Berlin II 102 O 27/24, [IT-Recht Kanzlei](https://www.it-recht-kanzlei.de/affiliate-links-korrekte-kennzeichnung.html) | Symbol am Affiliate-Link reicht nicht; Grundlage für D436-18 |
| OLG Hamburg 15 U 124/19 | Gegenposition: Produktvergleich mit Affiliate-Links nicht zwingend getarnte Werbung |
| [Medienanstalten, Leitfaden Online-Medien](https://www.die-medienanstalten.de/service/merkblaetter-und-leitfaeden/leitfaden-werbekennzeichnung-bei-online-medien/) | Kennzeichnung am Anfang; aktuelle Fassung nicht direkt gelesen |
| [Medienanstalten, Social-Media-Matrix 2020](https://www.blm.de/files/pdf2/leitfaden_medienanstalten_werbekennzeichnung_social_media_01-2020.pdf) | englische Begriffe auf deutschsprachigen Seiten nicht deutlich genug |
| [Presserat, Richtlinie 7.1](https://www.presserat.de/presse-nachrichten-details/leser-kann-werbung-nicht-erkennen.html) | zu kleine oder untergehende Kennzeichnung unzureichend |

## Barrierefreiheit

| Quelle | Aussage |
|---|---|
| [WCAG 2.2 SC 1.4.1 Use of Color](https://www.w3.org/WAI/WCAG22/Understanding/use-of-color.html) | Kennzeichnung als Text, nicht nur Farbe |
| [WCAG 2.2 SC 1.4.3 Contrast](https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html) | 4,5:1 für normalen Text |
| [WCAG 2.2 SC 1.4.13 Content on Hover or Focus](https://www.w3.org/WAI/WCAG22/Understanding/content-on-hover-or-focus.html) | schließbar, überfahrbar, dauerhaft |
| [WCAG 2.2 SC 2.1.1 Keyboard](https://www.w3.org/WAI/WCAG22/Understanding/keyboard.html) | alle Funktionen per Tastatur |

## Lokale Evidenz

### Editor und Sanitizer

Stand 4.3.4 (Commit `a71b8c789`), geprüft am 27.12.2026.

- `CMS/assets/js/editor-init.js` (URL-Prüfung `429-448`, Sanitizer `500-656`, Link-Teil `575-621`, Inline-Konfiguration
  `679-722`, CMS-Absatz und -Überschrift `2722, 2773`, `notifyToolChanged` `1904-1915`, `ButtonTool.sanitize`
  `4309-4311`, Tools `5505-5524`, LinkTool `5631-5637`, `createCmsEditor` `5829`, `onReady` `5952-5967`,
  `destroy` `6003ff.`)
- `CMS/assets/js/admin-content-editor.js` (`1700-1714`, `2778-2803`, `2863-2899`, `2949-3068`)
- `CMS/assets/js/admin-knowledgebase.js:87-96`
- `CMS/assets/editorjs/hyperlink.umd.js:663-672, 730, 883-887`; `editorjs.umd.js` (Editor.js 2.31.7, Core-Tool `link`
  mit Kürzel `CMD+K` und Regel `rel: "nofollow"`)
- `CMS/assets/dompurify/purify.min.js` (3.5.2, `rel` in der Attributliste), `CMS/assets/suneditor/` (3.4.3)
- `CMS/core/AssetInventory.php:83, 116, 165, 170, 316`, `CMS/THIRD-PARTY-NOTICES.md:107`
- `CMS/core/Services/EditorJs/EditorJsHtmlSanitizer.php:227-266, 429-449`
- `CMS/core/Services/EditorJs/EditorJsSanitizer.php:93, 225-244`
- `CMS/core/Services/EditorJs/EditorJsAssetService.php:41`
- `CMS/core/Services/EditorJsRenderer.php:702, 744, 755-762, 1102-1110, 1649-1652, 1710`
- `CMS/core/Services/PurifierService.php:190-200, 405-568`
- `CMS/core/Services/EditorService.php:186-216, 391-419`
- `CMS/core/Security.php:114-115, 307-334`, `CMS/assets/js/cms-csp-runtime.js:76-186`
- `CMS/config.php:30` (`CMS_MIN_PHP_VERSION` 8.4.1)

### Beiträge, Ausgabe, SEO

- `CMS/admin/views/posts/edit.php:189, 851-879`
- `CMS/admin/modules/posts/PostsModule.php:189, 822-877, 965, 1078-1092, 1150-1156, 1258, 1312, 1350-1403, 1574-1579,
  2784-2787, 3150-3164, 3238-3277`
- `CMS/admin/posts.php:388-394`, `CMS/member/profile.php:99`
- `CMS/core/SchemaManager.php:578, 586, 612-641`
- `CMS/core/Bootstrap.php:978-1005`, `CMS/core/Services/FeatureHooks/FeedHooks.php:41-46`,
  `CMS/core/Services/EditorialCalendarService.php:677`
- `CMS/core/Router.php:914-948, 1045-1069`, `CMS/core/Hooks.php:180-193`
- `CMS/core/Routing/ThemeRouter.php:1334-1346, 1392-1397`
- `CMS/core/Services/FeedService.php:24, 238, 261-299`
- `CMS/core/Services/SEO/SeoSchemaRenderer.php:17-30, 136-145, 172-188`
- `CMS/core/Services/SEO/SeoHeadRenderer.php:205-235`
- `CMS/core/Services/SEO/SeoSitemapService.php:480, 806-830`
- `CMS/core/Services/Exchange/ContentRowExchangeProvider.php:36-46, 246-256`
- `CMS/core/Services/ContentLanguageCopyService.php:66-92` (im Kern nicht aufgerufen)
- `CMS/core/Services/FeatureHooks/DownloadHooks.php:84-101` (Muster für Hooks)
- `CMS/core/AuditLogger.php:66-74`
- `CMS/themes/cms-default/functions.php:1429-1443, 2163-2212`, `style.css:24, 2037`, `blog-single.php:20-36, 108-109,
  125-132, 154-161, 207-208`
- `CMS/lang/de.yaml:2943-2952`, `CMS/lang/en.yaml:2946-2947`

### Tests

- `TESTS/run-all.php:11` (Suiten per `glob`)
- `TESTS/editorjs-blocks/run.php` (211 Prüfungen grün am 27.12.2026, PHP 8.5, MariaDB 10.11),
  `TESTS/editorjs-blocks/browser/`
- `TESTS/community-render/run.php` (hält die Purifier-Folge `nofollow noreferrer noopener ugc` fest; 535 grün)
- `TESTS/editorjs-csp/run.php`, `TESTS/editorjs-csp/browser/`
