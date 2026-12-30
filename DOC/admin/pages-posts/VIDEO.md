# Block „Video“

Kurzbeschreibung: Videos fremder Anbieter und eigene Dateien im Block Editor (seit 4.4.0).

## Einfügen

Den Block *Video* wählen oder eine Videoadresse in einen leeren Absatz einfügen. Bisherige `embed`-Blöcke bleiben lesbar und bearbeitbar;
Google Maps, CodePen und andere Inhalte ohne Video laufen weiter über *Embed*.

| Feld | Bedeutung |
|---|---|
| Adresse oder Einbettungscode | Adresse aus dem Browser oder dem Teilen-Dialog; aus einem Einbettungscode übernimmt das CMS nur das Ziel |
| Eigene Datei | MP4, WebM, OGG oder MOV aus der Mediathek oder per Upload |
| Start bei | `90`, `1:30` oder `1m30s`; geht der Startzeit in der Adresse vor |
| Format | 16:9, 9:16, 1:1 oder automatisch (Shorts, Reels und TikTok im Hochformat, eigene Dateien in ihren Maßen) |
| Titel | Beschreibung für Screenreader |
| Vorschaubild | nur aus der eigenen Mediathek; ein Bild des Anbieters lüde schon vor dem Klick |
| Untertitel | nur bei eigenen Dateien: bis zu zehn WebVTT-Dateien (`.vtt`) mit Sprache und Name |

## Anbieter

| Anbieter | Erkannte Adressen | Ausgabe |
|---|---|---|
| YouTube | Videos, Shorts, Live, Playlists | `youtube-nocookie.com` |
| Vimeo | Videos, auch nicht gelistete, Kanäle, Showcases | mit `dnt=1` |
| Dailymotion | Videos, `dai.ly` | `geo.dailymotion.com` |
| Twitch | Kanäle, Videos, Clips | ohne automatischen Start |
| Wistia | Medien | mit `doNotTrack` |
| Loom, TikTok, Facebook | Videos, bei Facebook auch Reels | Player des Anbieters |
| PeerTube | Videos und Playlists eingetragener Server | ohne P2P |
| Microsoft Stream (SharePoint) | Einbettungscode aus Microsoft 365 | nur mit Berechtigung in Microsoft 365 sichtbar |

PeerTube- und SharePoint-Server trägt ein Admin unter *Einstellungen → Performance → Einstellungen → Ladeverhalten* ein (`embed_peertube_hosts`,
`embed_sharepoint_hosts`, je Zeile einer). Kurzadressen wie `vm.tiktok.com` und `fb.watch` nennen das Video nicht; sie erscheinen als Link.
Dasselbe gilt für jede andere Adresse.

## Datenschutz

Vor dem Klick gibt es keine Verbindung zum Anbieter, auch nicht im Editor. Auf der Website steht ein Platzhalter; das Laden übernimmt
`js/cms-embed-consent.js` nach Klick oder Einwilligung ([COOKIES.md](../legal/COOKIES.md)). *Nur Link zum Anbieter*
([PERFORMANCE.md](../performance/PERFORMANCE.md)) macht aus fremden Videos einen Link; eigene Videos bleiben.

## Technik

| Teil | Datei |
|---|---|
| Anbieterkatalog: Erkennung, `frame-src`, Freigabeliste für den Browser, Dienste im Cookie-Manager | `CMS/core/Services/EditorJs/EmbedProviders.php` |
| Block: Bereinigung und Ausgabe | `CMS/core/Services/Video/VideoBlock.php`, angemeldet über `FeatureHooks/VideoHooks` |
| Editor-Tool | `CMS/assets/js/editor-blocks/video-block.js` |
| Darstellung | `CMS/assets/css/editorjs-content.css` |

Blockdaten: `source` (`url`, `file`), `url`, `start` (Sekunden), `file`, `ratio` (`auto`, `16:9`, `9:16`, `1:1`), `title`, `caption`,
`poster`, `tracks` (`url`, `lang`, `label`). Dateien, Vorschaubilder und Untertitel fremder Hosts entfernt der Server beim Speichern.
Einen weiteren Anbieter trägt man in `EmbedProviders::CATALOG`, `COOKIE_SERVICES` und `resolve()` ein.

Zurück zur [Übersicht](README.md)
