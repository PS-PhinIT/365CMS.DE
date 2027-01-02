# 365CMS Projektdokumentation | Admin: Performance

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Routen:** `/admin/performance`, `-cache`, `-media`, `-database`, `-settings`, `-sessions` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_performance` | **Core-Modul:** `performance`

## English (summary)

All performance screens are rendered by `CMS/admin/performance-page.php` with the section module `CMS/admin/modules/seo/PerformanceModule.php` and views in `CMS/admin/views/performance/`. They cover file/APCu cache and OPcache, browser and HTML page cache, WebP conversion of existing media, database optimisation/repair, PHP sessions and session lifetimes. Destructive maintenance (cache cleanup, database maintenance, WebP conversion) creates a snapshot in `CMS/backups/performance-rollbacks/` that can be rolled back within one hour (`PerformanceSafetyNetService`).

## Deutsch

### Seiten und Aktionen

| Route | Bereich | Aktionen |
|---|---|---|
| `/admin/performance` | Übersicht: Cache-Status, OPcache, Datenbank, Medien, Sessions, letzte Wartungsereignisse | – |
| `/admin/performance-cache` | Cache-Verwaltung | `clear_all_cache`, `clear_file_cache`, `rollback_cache_cleanup`, `clear_opcache`, `warmup_opcache`, `save_cache_settings` |
| `/admin/performance-media` | Medien-Optimierung | `convert_media_to_webp`, `rollback_webp_conversion`, `repair_media_references`, `save_media_settings` |
| `/admin/performance-database` | Datenbank-Wartung | `prune_revisions`, `optimize_database`, `repair_tables`, `rollback_database_maintenance`, `save_retention_settings` |
| `/admin/performance-sessions` | Session-Verwaltung | `clear_expired_sessions`, `save_session_settings` |
| `/admin/performance-settings` | Alle Einstellungen gesammelt, Ladeverhalten | `save_settings`, `save_loading_settings`, `generate_critical_css`, `clear_critical_css` |

### Einstellungen

| Option | Standard | Bedeutung |
|---|---|---|
| `perf_page_cache` | an | Öffentliche Cache-Header (`Cache-Control: public, max-age=…`) für HTML-Seiten anonymer Besucher: nutzbar durch Browser, Reverse-Proxy oder CDN. Admin-, Member- und angemeldete Anfragen erhalten immer `private` |
| `perf_html_cache_ttl` | 300 s | `max-age` dieser HTML-Antworten; `0` = `no-cache` |
| `perf_browser_cache` | an | `Cache-Control`-Header für statische Dateien und Uploads |
| `perf_browser_cache_ttl` | 604800 (7 Tage) | wählbar: 3 Tage, 7 Tage, 31 Tage |
| `perf_auto_clear_content_cache` | an | Cache nach dem Speichern von Inhalten automatisch leeren |
| `perf_lazy_loading` | an | `loading="lazy"` für Bilder und eingebettete Rahmen. Seit 4.4.0 gilt der Schalter für die ganze öffentliche Seite, auch für Ausgaben von Themes und Plugins: aus entfernt die Angabe überall. Videos ohne Autoplay laden mit `preload="none"`, ohne Vorschaubild mit `preload="metadata"` |
| `perf_lazy_loading_eager_images` | 1 | Anzahl (0–5) der ersten Bilder am Seitenanfang, die sofort geladen werden (Schutz für Hero-/LCP-Bilder). Diese ersten Bilder des Editor.js-Inhalts laden mit `loading="eager" fetchpriority="high"` (Standard: nur das erste). Seit 4.3.6 lädt das Theme `cms-default` die Bilder im Inhalt verzögert, wenn ein Beitrag oder eine Seite ein Beitrags- bzw. Seitenbild als Hero zeigt; dann hat nur dieses Bild Vorrang |
| `perf_minify_css` / `perf_minify_js` | aus | Minifizierte Auslieferung über `AssetOptimizerService`; `perf_minify_css` seit 4.4.0 auch für die Stylesheets des Core. Dateien werden nicht zusammengefasst |
| `perf_webp_uploads` | an | WebP-Variante beim Upload; Spiegel von `auto_webp` der Medien-Einstellungen (`config/media-settings.json`). Seit 4.2.13 zeigt und speichert die Seite den Stand der Medien-Einstellungen; vorher konnte ein älterer Spiegelwert eine Änderung unter *Medien → Einstellungen* zurückschreiben |
| `perf_strip_exif` | an | Metadaten (EXIF, GPS, XMP, IPTC) beim Upload entfernen; entspricht `strip_exif` der Medien-Einstellungen. Erhaltene Originale werden ohne Bild-Neukodierung bereinigt; ICC und Ausrichtung bleiben. GD-EXIF-Lesen gilt nur für JPEG. Details: [../media/MEDIA.md](../media/MEDIA.md#metadaten-ausrichtung-und-transparenz) |
| `perf_critical_css` | aus | Kritisches CSS, siehe [Ladeverhalten](#ladeverhalten-440) |
| `perf_critical_css_themes` | leer | freigegebene fremde Themes (`cms-default` ist immer freigegeben) |
| `perf_critical_css_keep` | leer | Klassen, IDs und Elemente, die immer bleiben; `*` als Platzhalter |
| `perf_delay_js`, `perf_delay_js_timeout` | leer, 5 s | Teile von Skriptadressen, die erst nach einer Eingabe oder der Wartezeit laden |
| `perf_embeds_mode`, `perf_embeds_link_only` | `click`, leer | Einbettungen als Zwei-Klick (`click`) oder nur als Link (`link`); zweite Option: Anbieter, die immer nur Link sind |
| `embed_peertube_hosts`, `embed_sharepoint_hosts` | leer | eigene Videoserver, je Zeile einer; nur ihre Videos werden eingebettet (4.4.0) |
| `perf_prefetch` | aus | verlinkte Seiten vorab laden |
| `perf_retention_revisions` | 0 (aus) | Revisionen, die der tägliche Lauf je Inhalt behält: 20, 10 oder 5 |
| `perf_retention_cache` | aus | Cache-Dateien löschen, die seit mindestens einem Tag abgelaufen sind |
| `perf_session_timeout_admin` | 28800 s (8 h) | Session-Lebensdauer für Administratoren |
| `perf_session_timeout_member` | 2592000 s (30 Tage) | Session-Lebensdauer für Mitglieder |

### Ladeverhalten (4.4.0)

`Http\PublicPageOptimizer` bearbeitet die fertige öffentliche Seite, bevor sie gesendet wird. Admin und Mitgliederbereich bleiben unberührt.

- **Kritisches CSS:** Beim Aufruf durch nicht angemeldete Besucher merkt sich das CMS je Theme und Vorlage, welche Elemente, Klassen und IDs vorkommen (`cache/critical-css/pending/`). `Performance\CriticalCssService` erzeugt daraus im stündlichen Cron oder über „Jetzt erzeugen“ je Stylesheet eine Kurzfassung, nie im Aufruf selbst. Eine Regel entfällt nur, wenn jeder ihrer Selektoren etwas verlangt, das keine erfasste Seite enthält; unbekannte Schreibweisen bleiben. Die Kurzfassung steht als `<style data-cms-critical>` mit CSP-Nonce an der Stelle der Datei, die volle Datei lädt direkt dahinter.
- Enthält eine Seite etwas, das in der Kurzfassung fehlt, lädt das betroffene Stylesheet dort normal; der nächste Lauf nimmt es auf. Ändert sich eine CSS-Datei, gilt ihre alte Kurzfassung sofort nicht mehr. Stylesheets mit `media="print"`, `title` oder `disabled`, mit `@import` oder von fremden Servern bleiben unverändert.
- **Fremde Themes** brauchen eine Freigabe auf der Seite. Klassen, die erst ein Skript einfügt, gehören in „Immer behalten“.
- **Skripte verzögern:** je Zeile ein Teil der Adresse. Der Typ wird zu `text/cms-delayed`; geladen wird bei Zeigerbewegung, Taste, Berührung, Scrollen oder nach der Wartezeit. Skripte, die auf eine Einwilligung warten (`type="text/plain"`, `data-category`), sowie Cookie-Banner und Sicherheitsskripte sind ausgenommen.
- **Vorab laden:** Speculation Rules mit den Links der Seite (höchstens 150), geladen beim Verweilen auf dem Link. Nur für nicht angemeldete Besucher. `Http\PrefetchRequest::isSafePath()` schließt Admin, Konto, An- und Abmelden, Bestellung, Downloads, Newsletter-Links, Suche, API und Adressen mit Parametern aus; der Router lehnt einen Vorabruf solcher Adressen mit 503 ab. Weitere Pfadteile sperrt der Filter `cms_prefetch_blocked_segments`.
- Vorabrufe zählen nicht: Seitenaufrufe, Weiterleitungen, 404-Monitor, Downloads und Suchbegriffe überspringen sie, auch bei ausgeschalteter Option. Öffnet der Besucher die vorab geladene Seite, fehlt dieser Aufruf in der serverseitigen Statistik.

### Cache

- `CMS\CacheManager` arbeitet mit Dateicache in `CMS/cache/` und, falls verfügbar, **APCu** als schnellem L1-Cache. Seit 4.2.12 schreibt der Dateicache atomar (temporäre Datei, dann `rename()`); unter Last entstehen keine halb geschriebenen Einträge und keine falschen HMAC-Alarme mehr.
- `clear_all_cache` leert Datei- und APCu-Cache (`CacheManager::clearAll()`); `clear_file_cache` nur die Dateien in `CMS/cache/`.
- `CacheManager::clear()` (automatisch nach dem Speichern von Inhalten, Admin-Toolbar) und `clearAll()` löschen nur die eigenen Einträge (`<sha512>.cache`) und die APCu-Schlüssel mit Präfix `365cms:`. Schema- und Laufzeit-Flags (`db_*.flag`, `platform_ok_*.flag`), Sperrdateien und Einträge anderer Anwendungen im APCu-Pool bleiben erhalten. Zum erneuten Schema-Abgleich dient weiterhin `SchemaManager::clearFlag()`.
- `clear_opcache` setzt den PHP-OPcache zurück, `warmup_opcache` kompiliert die meistgenutzten Dateien vor (`OpcacheWarmupService`; wird nach Deployments auch automatisch angestoßen).
- Antwort-Header steuert `CacheManager::sendResponseHeaders()` (`public`/`private`, ETag/Last-Modified über `sendConditionalHeaders()`).
- ETag und Last-Modified öffentlicher Seiten und Hub-Sites enthalten neben `updated_at` die CMS-Version und die seitenweite Inhaltsversion (Option `site_content_version`, Unix-Zeit). Sie steigt nach jeder schreibenden Admin-Anfrage (Einstellungen, Menüs, Theme, Plugins), nach `CacheManager::clear()`/`clearAll()`, nach dem Speichern oder Löschen von Inhalten und bei geplanten Veröffentlichungen. Browser und CDNs bekommen danach kein 304 mit altem Seitenrahmen mehr. Fallen zwei Änderungen in dieselbe Sekunde, zählt die Version seit 4.6.1 um eins weiter. Liegt `If-None-Match` vor, entscheidet nur das ETag (auch mit Endung `-gzip`/`-br` von mod_deflate/mod_brotli).
- Seit 4.3.6 tragen auch Beiträge, die Startseite, `/blog` sowie Kategorie- und Schlagwortarchive ETag und Last-Modified und antworten auf `If-None-Match`/`If-Modified-Since` mit 304 ohne Inhalt. Beiträge berücksichtigen `updated_at` und `content_updated_at`; Listen die Inhaltsversion und den jüngsten bereits erreichten Veröffentlichungszeitpunkt (einmal je Minute aus der Datenbank, danach aus dem Cache). Die Validatoren wechseln spätestens alle 12 Stunden, weil Formular-Token im Kommentar- und Suchformular zeitlich begrenzt gelten. Angemeldete und personalisierte Anfragen bekommen keine Validatoren. Bei Listen gehört die Abfrage (Seite, Suchbegriff, Filter) zum ETag; ausgewertet wird eine bedingte Anfrage erst, wenn feststeht, dass Archiv und Seite existieren. Unbekannte Kategorien und Schlagwörter, Seiten jenseits der letzten sowie `/blog?category=…` mit unbekanntem Filter antworten deshalb auch auf `If-None-Match: *` oder ein `If-Modified-Since` in der Zukunft mit 404 (bzw. der Weiterleitung), nie mit 304.
- Öffentliche Antworten (`Cache-Control: public`) senden kein `Pragma: no-cache` mehr; Admin, Mitgliederbereich und private Antworten behalten es.
- Fehlerantworten (Status ab 400, etwa 404, 429 der Suche, 503) und vorübergehende Weiterleitungen (302, 303, 307, etwa der Login-Sprung privater Inhalte) sind immer `private, no-store`, ohne ETag und Last-Modified, auch wenn die Anfrage zunächst als öffentlich galt. Ein vorgeschalteter Cache speichert so weder eine Sperre noch eine Weiterleitung für alle Besucher.
- Der Aufrufzähler der Beiträge schreibt nicht mehr je Aufruf. `PostViewCounter` merkt Aufrufe in `cache/post-views.buffer` vor und schreibt sie höchstens einmal je Minute gesammelt mit einer Anweisung je 500 Beiträge; `updated_at` und damit ETags bleiben unverändert. Die Zahl im Admin liegt höchstens eine Minute plus die Zeit bis zum nächsten Beitragsaufruf zurück.
- `CacheManager::set()` legt auf beiden Ebenen (APCu und Datei) dieselbe JSON-Form ab: Objekte kommen als Arrays zurück, `1.0` bleibt eine Kommazahl. Eine TTL von 0 oder weniger löscht den Eintrag; ist ein Wert nicht als JSON darstellbar, meldet `set()` `false` und entfernt den alten Eintrag.
- Statische Bilder unter `uploads/` sind nicht mehr `immutable` (1 Tag, danach Revalidierung), weil „Datei ersetzen“ die URL beibehält. Eigene CSS/JS-Dateien unter `assets/` werden über `cms_asset_url()` versioniert und bleiben ein Jahr `immutable`.

### Medien-Optimierung

Seit 4.3.7 läuft die Konvertierung als Auftrag `media_webp` (`Media\WebpConversionService`): `convert_media_to_webp` nimmt alle offenen JPG-, PNG- und GIF-Bilder auf und verarbeitet sie in Batches (Standard 25, höchstens 200 Bilder je Batch) mit Fortschritt, Pause und Abbruch. Ohne geöffnete Seite setzt der stündliche Cron den Auftrag fort. Theme-, Plugin-, Mitglieder-, Formular- und Download-Ordner, versteckte Ordner und Dateien mit Leerzeichen oder Umlauten im Namen bleiben außen vor. „Dry-Run prüfen“ zeigt nur Zahlen.

| Kennzahl | Bedeutung |
|---|---|
| Konvertierbare Bilder | Bilder ohne aktuelle WebP-Fassung; sinkt mit jedem konvertierten Bild |
| Mit WebP-Fassung | Originale, neben denen eine WebP-Datei liegt, die nicht älter ist |
| Übersprungen | WebP wäre nicht kleiner, animiertes GIF, gleichnamiges Bild mit anderer Endung (`bild.jpg` neben `bild.png`), nicht lesbar oder zu groß. Gemerkt in `cache/performance-webp-skipped.json`, bis sich die Datei ändert oder „Übersprungene Bilder erneut versuchen“ gewählt ist |

- **Ohne „Originale ersetzen“** entsteht `bild.webp` neben `bild.jpg`; Inhalte bleiben unverändert, das CMS liefert die WebP-Fassung über `<picture>` aus.
- **Mit „Originale ersetzen“** wird das Original nach `cache/performance-webp-backups/` gesichert, `Media\MediaReferenceRewriter` stellt die Verweise in Beiträgen, Seiten, Revisionen, Hub-Sites, Downloads, Formularen, Bausteinen, Knowledgebase, SEO-Bildern, Landing-Bereichen und Theme-Einstellungen um, Alt-Text und Mediathek-Daten ziehen mit, danach wird das Original gelöscht. Wird das Bild anderswo verwendet (Einstellungen, Benutzerprofile, Newsletter, Plugins), bleibt das Original; der letzte Lauf nennt die Stelle. Feste Verweise in Theme- oder Plugin-Dateien erkennt das CMS nicht.
- `rollback_webp_conversion` rollt den letzten Lauf zurück, auch einen abgebrochenen und Läufe bis 4.3.6. Grundlage sind Kopf (`.json`) und Journal (`.jsonl`) unter `cache/performance-webp-manifests/`. Die Sicherungen belegen Speicherplatz, bis sie zurückgerollt oder von Hand gelöscht werden.
- **Verweise auf fehlende Bilder** (`repair_media_references`, seit 4.3.11): Bis 4.3.6 stellte „Originale ersetzen“ die englischen Fassungen und Revisionen nicht um; sie zeigten danach auf gelöschte Dateien. „Verweise prüfen“ zählt nur, „Verweise reparieren“ stellt auf die vorhandene Fassung um oder holt das Original aus der Sicherung zurück. Bilder ohne jede Fassung nennt die Meldung mit Fundstelle (höchstens 50, vollständig über `php cli.php media:repair-references --dry-run`). Der Lauf endet im Admin nach 20 Sekunden und lässt sich wiederholen. `/media-file` liefert die vorhandene Fassung auch ohne Reparatur; direkte Adressen unter `/uploads/` nicht.

Vor dem Kodieren wendet `ImageOrientation` alle acht EXIF-Werte auf JPEG-Pixel an; Drehungen und Spiegelungen werden damit auch in WebP/AVIF/Thumbnails korrekt. GD-Ausgaben setzen `imagesavealpha(true)`, sodass PNG-/WebP-/AVIF-Pfade transparente und halbtransparente Pixel behalten. `ext-exif` liest dabei ausschließlich JPEG-EXIF, nicht PNG-`eXIf` oder WebP-EXIF. Für Thumbnails und WebP mit Fortschrittsanzeige siehe auch den Verarbeitungsjob unter [../media/MEDIA.md](../media/MEDIA.md).

### Datenbank-Wartung

- **Revisionen:** Die Seite zählt die Revisionen von Beiträgen und Seiten und ihren Anteil an der Datenbank (bis 4.3.8 nur die der Seiten). `prune_revisions` behält je Inhalt die neuesten 20, 10 oder 5, löscht die älteren und baut beide Tabellen neu auf, damit der Platz frei wird. Beim Speichern gilt weiter die Grenze von 30 Revisionen.
- **Optimieren nur bei Bedarf:** Seit 4.3.9 baut `optimize_database` nur Tabellen neu auf, bei denen mindestens 8 MB und 10 % der Größe frei sind (MyISAM und Archive: jeder freie Platz). InnoDB hält in größeren Tabellen 4 bis 7 MB als Reserve; dieser Wert kommt nach jeder Optimierung wieder. Gibt es nichts zu tun, entsteht kein Backup. Alle Tabellen auf einmal optimiert weiterhin *Website-Zustand → Diagnose (Datenbank)*.
- `optimize_database` → `OPTIMIZE TABLE` für die vorgeschlagenen CMS-Tabellen (Präfix), `repair_tables` → `REPAIR TABLE` für unterstützte Engines. Seit 4.3.6 gilt das Präfix exakt: `_` im Präfix ist kein Platzhalter mehr, Tabellen einer zweiten Installation (`cms2_…`) oder einer anderen Anwendung in derselben Datenbank erscheinen weder in den Kennzahlen und der Wartungsvorschau noch in OPTIMIZE und REPAIR.
- Vorher wird ein Snapshot angelegt; `rollback_database_maintenance` stellt ihn innerhalb von **60 Minuten** wieder her. Das ersetzt die ganze Datenbank: Alles, was seit dem Snapshot gespeichert wurde, geht verloren. Das Backup bleibt danach unter *Backups*, bis es dort gelöscht wird.
- Bei laufenden Queue-Sperren (z. B. Mail-Queue, max. 15 Minuten alt) warnt die Seite vor Wartungsaktionen.
- Seit 4.3.4 laufen `optimize_database` und `repair_tables` unter der Betriebssperre `schema`, dieselbe wie Datenbank-Update, Wiederherstellung und die Diagnose-Aktionen. Die Sperre wird vor Vorschau und Snapshot genommen: Läuft ein Datenbank-Update oder eine Wiederherstellung, meldet die Aktion „… läuft bereits seit …“, legt kein Snapshot-Backup an und ändert nichts; später erneut ausführen. Ist die Sperrdatei nicht anlegbar, bricht sie mit Ursache und Abhilfe ab (`lock_unavailable`).

- **Regelmäßig bereinigen** (4.4.0, ab Werk aus): Die Regeln `revisions` und `cache_files` (`Retention\PerformanceRetention`) laufen täglich mit der [Datenaufbewahrung](../legal/DATA-RETENTION.md), ohne Backup davor.

### Sessions

`clear_expired_sessions` löscht abgelaufene Einträge aus `cms_sessions`. Die Laufzeiten wirken auf neue Anmeldungen (`Auth`).

### Kapazitätswarnungen

Cache, Medien und Datenbank warnen bei weniger als 1 GB freiem Speicher (kritisch < 512 MB) oder weniger als dem empfohlenen Puffer, ab 90 % Belegung (kritisch ab 95 %), wenn zugleich weniger als 20 GB frei sind, und bei laufenden Hintergrundjobs. Die Serverlast steht nur zur Information da und wird seit 4.3.9 nicht bewertet: Speicher und Last gelten für den ganzen Server, und auf gemeinsam genutzten Servern ist eine hohe Last normal. Den eigenen Speicherplatz zeigt das Kundencenter des Hosters.

### Verwandte Dokumente

[README.md](README.md) · [../media/MEDIA.md](../media/MEDIA.md) · [../diagnose/DIAGNOSE.md](../diagnose/DIAGNOSE.md) · [../../core/SERVICES.md](../../core/SERVICES.md)
