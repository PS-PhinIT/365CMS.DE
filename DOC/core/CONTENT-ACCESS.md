# 365CMS Projektdokumentation | Core: Zugriffsregeln für Inhalte

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable

## English (summary)

An access rule (since 4.6.1) names who may read the full text of a post, page or custom entry: signed-in members, roles, groups or packages. `CMS\Services\Access\ContentAccess` is the only place that evaluates rules. Every output path asks `decide()`, passes its rows through `redact()` or `redactRows()`, adds `fullTextSql()` to text searches and runs blocks through `filterBlocks()`. Without any rule nothing changes and no query is sent. If in doubt, content is locked. The filter `cms_content_access_decision` can only tighten a decision. Themes and plugins use `cms_content_access()`, `cms_content_access_rows()`, `cms_content_access_sql()` and `cms_content_access_notice()`.

## Deutsch

### Welche Regel gilt

Inhalt, dann Hauptkategorie und ihre Eltern, dann Vorgabe des Inhaltstyps: Die erste Angabe gilt. `access_rule_id` ist `NULL` (erbt), `0` (öffentlich) oder die Nummer einer Regel. Zusätzliche Kategorien zählen nicht. Rechtstexte, Seiten der Anmeldung und die Kontaktseite bleiben immer öffentlich.

Eine erfüllte Bedingung genügt. Eine Regel ohne Bedingung, mit unbekannter Bedingung oder eine gelöschte Regel sperrt. Administration, Autor des Inhalts und Konten, die den Inhalt in der Verwaltung ansehen dürfen, lesen immer alles.

| Zustand | Wann | Ausgabe |
|---|---|---|
| `full` | Leserecht | ganzer Inhalt |
| `teaser` | veröffentlicht, kein Leserecht | Titel, Auszug, Bild, Hinweis |
| `login` | Status „Privat“ mit Regel, Gast | zur Anmeldung, in Listen nichts |
| `denied` | Status „Privat“ mit Regel, angemeldet, kein Leserecht | 403 ohne Titel, in Listen nichts |

„Privat“ ohne Regel bleibt Sache von `CMS\Routing\ContentVisibility`; Status und Termin prüft weiter `CMS\Services\Content\Publication`.

### Ausgabewege anschließen

| Weg | Aufruf |
|---|---|
| Einzelansicht | `ContentAccess::decide($row, $type)` nach `ContentVisibility::decide()` und vor Umleitung, SEO und Vorlage; bei `isHidden()` abbrechen, sonst `redact()` nach dem Einsetzen der Sprachfassung |
| Liste, Archiv, Feed | Abfrage mit `ContentAccess::listSql($alias, $type)` statt `Publication::sql($alias)`, danach `redactRows()` |
| Textsuche | `(titel LIKE ? OR (fullTextSql($alias, $type) AND text LIKE ?))`, danach `redactRows()` |
| Text mit Blöcken | `filterBlocks($json, $row, $type)` vor Inhaltsverzeichnis, Auszug und Renderer |
| Gemeinsamer Zwischenspeicher, Sitemap, Feed, Newsletter, öffentliche API | alles in `ContentAccess::asGuest(static fn () => …)` |
| Hinweis statt Text | `cms_content_access_notice($row)` auf der geschwärzten Zeile |

`$type` ist `post`, `page`, der Schlüssel eines Inhaltstyps oder `content_entry` für Einträge verschiedener Typen; ein unbekannter Typ ist gesperrt. Die Zeile braucht mindestens `id`. Fehlen `access_rule_id`, `category_id`, `content_type_id`, `author_id`, `slug` (Seiten) oder `status`, liest der Dienst sie für alle Zeilen in einer Abfrage nach. Liefere sie in Listen gleich mit.

`redact()` leert `content`, alle Sprachfassungen, abgeleitete Angaben wie Lesezeit und Inhaltsverzeichnis sowie eigene Felder ohne die Einstellung `teaser`. Wer aus dem Text selbst etwas ableitet, tut das danach. Auszug und Beschreibung schreibt die Redaktion, sie bleiben stehen. Die Zeile trägt danach `access_state` und `access_rule`.

`listSql()` nimmt höchstens 500 private Inhalte mit Regel dazu, die die Person lesen darf, die neuesten zuerst. Für Gäste ist es genau `Publication::sql()`.

### Blöcke

`tunes.cmsAccess` eines Blocks ist `{"rule": 3, "mode": "only"}` oder `"mode": "except"`. `filterBlocks()` entfernt Blöcke, die jemand nicht sehen darf, auch in Spalten und Akkordeons. Ein gesperrtes Akkordeon nimmt die Blöcke mit, die es umschließt. Fehlt die Regel oder ist der Modus unbekannt, entfällt der Block. Die Blockregel schützt Text, der für den ganzen Inhalt schon freigegeben ist; sie ersetzt keine Regel am Inhalt.

### Regeln schreiben

`AccessRuleRepository` prüft die Eingaben, vergleicht die Version, hält den Merker aktuell und protokolliert alten und neuen Stand. Das Recht `content_access.manage`, das Recht am Inhalt und den CSRF-Token prüft der Aufrufer. Alle Methoden antworten mit `success` und bei Ablehnung `error`; `conflict` steht für eine veraltete Version.

| Methode | Zweck |
|---|---|
| `all()`, `find($id)` | Regeln lesen |
| `save($input, $userId, $id, $version)`, `copy($id, $userId)` | anlegen, ändern, kopieren |
| `usage($id)` | Inhalte samt Vererbung, Kategorien, Typvorgaben und Blöcke, die eine Regel nutzen |
| `delete($id, $version, $userId, $replacementId)` | löschen; eine verwendete Regel nur mit Ersatz, eine in Blöcken genannte gar nicht |
| `assign($type, $ids, $ruleId, $userId)` | Inhalten oder Kategorien (`category`) zuordnen; das Änderungsdatum bleibt |
| `setTypeDefault($type, $ruleId, $userId)` | Vorgabe eines Inhaltstyps |
| `origin($type, $ruleId, $categoryId, $id, $slug)` | wirksame Regel und ihre Herkunft für die Anzeige im Editor |
| `groupRefusal($id)`, `planRefusal($id)` | Grund, warum eine Gruppe oder ein Paket bleiben muss, sonst `null` |

`ContentAccess::isLoosening($vorher, $nachher)` erkennt, ob eine andere Regel mehr Personen zulässt.

### Mitgliedschaft

`Membership` ist die gemeinsame Antwort auf „welche Pakete und Gruppen hat dieses Konto“ für Inhalte und Downloads; Limits benutzen dieselbe Bedingung `Membership::runningSql()`. `forUser()` liefert Zeiträume mit Beginn, Ende und Zustand (`active`, `grace`, `trial`, `paused`). Die Karenz gilt nur für Abos eines Zahlungsanbieters, die niemand gekündigt hat. Das kostenlose Ersatzpaket ist keine Mitgliedschaft.

### Filter

`cms_content_access_decision` erhält `AccessDecision $decision, array|object $row, string $type` und gibt ein Urteil oder einen Zustand zurück:

```php
Hooks::addFilter('cms_content_access_decision', static function (AccessDecision $decision, array|object $row, string $type): AccessDecision {
    return meine_sperre($row) ? $decision->withState(AccessDecision::TEASER) : $decision;
});
```

Ein lockereres Ergebnis zählt nicht, ein Fehler sperrt. Der Filter läuft nur für Inhalte mit Regel und nicht für Administration, Autor und Redaktion. Er lässt sich nicht in SQL abbilden. Deshalb liefern Textsuche und Listen mit einem Empfänger keine Treffer im Text von Inhalten mit Regel und keine privaten Inhalte.

### Kosten

Ohne Regel keine Abfrage. Mit Regeln je Anfrage höchstens drei für Gäste und fünf für Angemeldete, unabhängig von der Länge der Liste, dazu eine je Aufruf mit unvollständigen Zeilen.

Verwandt: [HOOKS-REFERENCE.md](HOOKS-REFERENCE.md) · [SERVICES.md](SERVICES.md) · [../admin/users-groups/RBAC.md](../admin/users-groups/RBAC.md)
