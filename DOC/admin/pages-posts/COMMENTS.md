# 365CMS Projektdokumentation | Admin: Kommentare

> **Stand:** 2027-01-01 | **Version:** 4.5.1 | **Status:** Stable
> **Route:** `/admin/comments` | **Capabilities:** `comments.view`, `comments.moderate`, `comments.delete` | **CSRF-Aktion:** `admin_comments`

## English (summary)

Comment moderation lives at `/admin/comments` (`CMS/admin/comments.php` → `CMS/admin/modules/comments/CommentsModule.php` → `CMS/admin/views/comments/list.php`; persistence in `CMS/core/Services/CommentService.php`).

- Status tabs: `all`, `pending`, `approved`, `spam`, `trash`.
- Since 4.3.6 the list is paginated on the server: 50 per page (`per_page=100|200`), `page=<n>`, total from the tab counters or `CommentService::countComments()`.
- Filters: free text `q`, `author_scope` (`all|registered|guest|anonymous`), `link_scope` (`all|linked|orphaned`), `content_view` (`excerpt|full`).
- POST actions: `status`, `edit` (author name + content, requires `comments.moderate`; the frontend then shows “Bearbeitet vom Administrator”), `delete`, `bulk` (`approve|pending|spam|trash|delete`, max. 200 IDs), `empty_trash`. Since 4.5.1, `bulk` with `delete` and `empty_trash` only run with `bulk_confirmed=1`; without it the server shows a confirmation page first (the admin script asks in a dialog and sends the field).
- Frontend submissions go to `POST /comments/post` with a per-post CSRF token (`comment_<postId>`), are rate-limited and always start as `pending`; administrators receive an e-mail notification.

## Deutsch

### Überblick

| Bestandteil | Datei |
|---|---|
| Einstieg | `CMS/admin/comments.php` |
| Modul | `CMS/admin/modules/comments/CommentsModule.php` |
| View | `CMS/admin/views/comments/list.php` |
| Service | `CMS/core/Services/CommentService.php` |
| Frontend-Endpunkt | `PublicRouter::handleCommentPost()` → `POST /comments/post` |
| Spam-Schutz | `CMS/core/Services/AntispamService.php` ([../security/ANTISPAM.md](../security/ANTISPAM.md)) |

### Berechtigungen

| Capability | Erlaubt |
|---|---|
| `comments.view` | Liste ansehen |
| `comments.moderate` | Status ändern (freigeben, Spam, Papierkorb), Kommentare bearbeiten |
| `comments.delete` | Endgültig löschen, Papierkorb leeren |

### Oberfläche

- **Kennzahlenkarten:** Gesamt, Ausstehend, Freigegeben, Spam.
- **Status-Tabs:** Alle · Ausstehend · Freigegeben · Spam · Papierkorb (jeweils mit Zähler).
- **Filter:**
  - Suche `q` (Autor, E-Mail, Inhalt; max. Länge begrenzt, Steuerzeichen werden entfernt, `%`/`_` wörtlich)
  - Autorentyp `author_scope`: `registered` (Mitglied), `guest` (Gast), `anonymous` (Mitglied, das „anonym“ kommentiert hat)
  - Verknüpfung `link_scope`: `linked` (Beitrag existiert) oder `orphaned` (Beitrag gelöscht)
  - Darstellung `content_view`: `excerpt` (gekürzt) oder `full`
- Jede Zeile zeigt Autor mit Initialen-Avatar, E-Mail, Datum, Status-Badge und den Link zum Beitrag (sofern vorhanden).
- **Seiten (seit 4.3.6):** 50 Kommentare je Seite (`?per_page=100` oder `200`), Seitenleiste mit Gesamtzahl unter der Tabelle, `?page=<n>`; neueste zuerst, bei gleichem Zeitpunkt die höhere ID. Ohne Suche und Schnellfilter kommt die Gesamtzahl aus den Zählern der Reiter, sonst aus `CommentService::countComments()` mit denselben Bedingungen wie die Liste. Bis 4.3.5 zeigte die Liste fest die neuesten 200 Kommentare (rund 2,5 MB HTML); jetzt rund 230 KB je Seite.
- Die Aktionen einer Zeile stehen im Menü „Aktionen“; alle Zeilen teilen sich ein Formular (`#commentRowActionForm`, Aktion und ID aus `data-comment-*`), die Symbole kommen aus einem SVG-Sprite der Seite (`<use href="#cms-li-…">`). Löschen fragt vorher nach.
- Bearbeitete Kommentare tragen in der Liste den Hinweis „Bearbeitet vom Administrator · Datum“.

### Kommentar bearbeiten

Über *Aktionen → Bearbeiten* öffnet sich ein Dialog mit Autorname und Kommentartext. So lassen sich nachträglich sensible Angaben entfernen oder eigene Kommentare ergänzen.

- Der Text wird wie bei neuen Kommentaren mit dem Purifier-Profil `strict` bereinigt (max. 5000 Zeichen, nicht leer).
- Status und Erstellungsdatum bleiben unverändert; `edited_at` und `edited_by` werden gesetzt.
- Im Frontend erscheint unter dem Kommentar „Bearbeitet vom Administrator“ (Theme `cms-default`: `.comment-edited-note`).
- Ohne Änderung wird nichts gespeichert und nicht markiert („Keine Änderungen am Kommentar.“).
- Protokoll im Audit-Log: `comments.edit.completed` bzw. `comments.edit.failed`.

### Aktionen

| `action` | Parameter | Wirkung |
|---|---|---|
| `status` | `id`, `status` (`pending`, `approved`, `spam`, `trash`) | Status eines Kommentars ändern |
| `edit` | `id`, `author`, `content` | Autorname und Inhalt bearbeiten, Kennzeichnung „Bearbeitet vom Administrator“ |
| `delete` | `id` | Kommentar endgültig löschen |
| `bulk` | `bulk_action` (`approve`, `pending`, `spam`, `trash`, `delete`), `ids[]` | Sammelaktion, höchstens **200** IDs |
| `empty_trash` | – | Alle Kommentare im Papierkorb löschen |

Endgültiges Löschen per Sammelaktion und *Papierkorb leeren* fragen immer einmal nach: mit JavaScript in einem Fenster, ohne JavaScript seit
4.5.1 auf einer Zwischenseite mit Anzahl, Autor, Textanfang und Beitrag ([Mehrfachauswahl](../BULK-ACTIONS.md)). Der Papierkorb nennt dort die ersten
50 Kommentare. Filter, Seite und Anzahl je Seite bleiben erhalten. Ist ein Kommentar inzwischen verschwunden, löscht die Aktion die übrigen und sagt das.

Alle Aktionen werden mit Ergebnis (verarbeitet/fehlgeschlagen) im Audit-Log protokolliert (`comments.*`).

### Anzeige unter dem Beitrag (seit 4.3.6)

- Das Theme `cms-default` zeigt freigegebene Kommentare seitenweise, je Seite 50 (`CommentService::COMMENTS_PER_PAGE`), älteste zuerst. Die Überschrift nennt die Gesamtzahl.
- Die Seite steht im Parameter `cpage` (`/blog/<slug>?cpage=2#comments`; Seite 1 ohne Parameter). Ungültige Werte zeigen Seite 1, Werte hinter dem Ende die letzte Seite. Unter der Liste stehen „← Frühere Kommentare“ / „Weitere Kommentare →“ (`rel="prev"`/`rel="next"`) und „Seite X von Y“ (Sprachschlüssel `theme.comments.previous`, `theme.comments.more`, `theme.comments.page_info`, `theme.comments.pagination_aria`).
- Verweis auf einen einzelnen Kommentar: `/blog/<slug>?comment=<id>#comment-<id>`. Ohne `cpage` zeigt die Beitragsseite damit die Seite, auf der der Kommentar steht (`CommentService::pageForComment($postId, $commentId)`, gleiche Reihenfolge wie die Liste); ein nicht freigegebener oder fremder Kommentar zeigt Seite 1, ein ausdrückliches `cpage` hat Vorrang. Nur `#comment-<id>` trifft ab dem 51. Kommentar nicht mehr, weil der Anker auf Seite 1 fehlt. Der WordPress-Importer trägt Kommentare im Import-Bericht seit 4.3.6 mit dieser Adresse ein.
- Für eigene Themes: `CommentService::getApprovedPageForPost($postId, $seite, $jeSeite)` liefert `comments`, `total`, `page`, `pages`, `per_page`; `getApprovedForPost($postId, $limit, $offset)` und `countApprovedForPost($postId)` stehen einzeln bereit. Ohne Limit lädt `getApprovedForPost()` wie bisher alle Kommentare.

### Ablauf eines Frontend-Kommentars

1. Das Theme rendert das Formular mit CSRF-Token `comment_<postId>`.
2. `POST /comments/post` prüft Token, Länge (max. 5000 Zeichen) und Pflichtfelder. Im Kommentartext bleiben Zeilenumbrüche als `\n` erhalten (ein Umbruch zählt als ein Zeichen), übrige Steuerzeichen und HTML-Tags werden entfernt; Name und E-Mail sind einzeilig.
3. `CommentService::createPendingComment()` normalisiert Name, E-Mail und IP, prüft, ob der Beitrag kommentierbar ist (Status `published` und `allow_comments = 1`) und wendet ein **Flood-Limit** pro E-Mail/IP/Benutzer an (höchstens 5 Kommentare in 15 Minuten, `CommentService::MAX_COMMENTS_PER_WINDOW`/`FLOOD_WINDOW_MINUTES`). Seit 4.3.6 belegt jeder Kommentar vor dem Speichern einen Platz in `cms_login_attempts` (Aktion `comment`, je IP, IPv6 je /64, oder je E-Mail-Adresse) und zählt ihn mit; so kommen auch gleichzeitig gesendete Kommentare nicht über die Grenze (vorher bis zu 8 statt 5).
4. Angemeldete Mitglieder können „anonym“ kommentieren; angezeigt wird dann „Anonym“.
5. Der Kommentar wird mit Status `pending` gespeichert, Administratoren erhalten eine Benachrichtigungs-E-Mail mit Link zu `/admin/comments`.
6. Bei Fehlern werden die Formulardaten in der Session gehalten und der Besucher zurück auf `#comments` geleitet.

### Einstellungen

- Global: *Einstellungen → Allgemein → Kommentare aktiviert* (`comments_enabled`).
- Pro Beitrag: Option „Kommentare erlauben“ im Beitragseditor.
- Spam-Regeln (Honeypot, Blacklist, Linklimit usw.): [../security/ANTISPAM.md](../security/ANTISPAM.md). AntiSpam ist ab Werk an, auch wenn die Einstellungen nie gespeichert wurden (seit 4.2.12; ein gespeichertes „aus“ bleibt). Die Mindestzeit zählt nur die signierte Startzeit aus dem Formular; eigene Themes geben `comment_started_at` über `FormSpamGuard::timestampToken('comment-post|<id>')` aus, fehlt sie, wird der Kommentar abgewiesen.
- IP-Adressen in Kommentaren kürzt oder entfernt die Löschregel `comment_ips` nach einer einstellbaren Frist ([../legal/DATA-RETENTION.md](../legal/DATA-RETENTION.md)). Kommentare gelöschter Konten und Gast-Kommentare aus Löschanträgen behalten den Text, verlieren aber Name, E-Mail, IP und Kontobezug (Anzeige „Gelöschtes Konto“, [../legal/DELETION-REQUESTS.md](../legal/DELETION-REQUESTS.md)).
- **Als Spam markieren** wirkt nach vorn: Von derselben Absenderadresse nimmt das System 180 Tage, von derselben IP 14 Tage keine neuen Kommentare an (Sicherheits-Log `antispam:known_spammer`). Zurück auf „Ausstehend“ oder „Freigegeben“ hebt die Sperre auf. Löschen statt markieren lernt nichts.

### Datenmodell

Tabelle `cms_comments`: `id`, `post_id`, `user_id`, `author`, `author_email`, `author_ip`, `content`, `status` (ENUM `pending|approved|spam|trash`, Standard `pending`), `post_date`, `modified_at`, `edited_at` (Zeitpunkt der letzten Moderations-Bearbeitung, `NULL` = unbearbeitet), `edited_by` (Benutzer-ID). Details siehe [../../core/DATABASE-SCHEMA.md](../../core/DATABASE-SCHEMA.md).

### Verwandte Dokumente

[POSTS.md](POSTS.md) · [../security/ANTISPAM.md](../security/ANTISPAM.md) · [../legal/DSGVO.md](../legal/DSGVO.md)
