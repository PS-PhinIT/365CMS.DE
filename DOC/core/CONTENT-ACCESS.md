# 365CMS Projektdokumentation | Core: Zugriffsregeln für Inhalte

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable

## English (summary)

An access rule (since 4.6.1) names who may read the full text of a post, page or custom entry: signed-in members, roles, groups or plans. `CMS\Services\Access\ContentAccess` is the only place that evaluates rules. Every output path asks `decide()`, passes its rows through `redact()` or `redactRows()`, adds `fullTextSql()` to text searches and runs blocks through `filterBlocks()`. Without any rule nothing changes and no query is sent. If in doubt, content is locked. The filter `cms_content_access_decision` can only tighten a decision. Themes and plugins use `cms_content_access()`, `cms_content_access_rows()`, `cms_content_access_sql()`, `cms_content_access_list_sql()`, `cms_content_access_notice()` and `cms_content_access_badge()`.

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
| Einzelansicht | `CMS\Routing\ContentGate::decide($row, $recht, $type)` vor Umleitung, SEO und Vorlage. Es verbindet `ContentVisibility::decide()` mit der Regel. `LOGIN`: zur Anmeldung, `FORBIDDEN`: `Router::renderAccessDenied()` (403 ohne Titel), sonst `redact()` nach dem Einsetzen der Sprachfassung |
| Liste eines Themes | Abfrage mit `cms_content_access_list_sql($alias)`, danach `cms_content_access_rows($rows)` |
| Liste, Archiv, Feed | Abfrage mit `ContentAccess::listSql($alias, $type)` statt `Publication::sql($alias)`, danach `redactRows()` |
| Treffer aus einem Index | `readableIds($ids, $type)` für Treffer, die allein der Text liefert |
| Nur eigene Texte für alle | `withoutRuledBlocks($json)`: ohne jeden Block mit Regel, für Index und gemeinsame Auszüge |
| Textsuche | `(titel LIKE ? OR (fullTextSql($alias, $type) AND text LIKE ?))`, danach `redactRows()` |
| Text mit Blöcken | `filterBlocks($json, $row, $type)` vor Inhaltsverzeichnis, Auszug und Renderer |
| Gemeinsamer Zwischenspeicher, Feed, Newsletter, öffentliche API | alles in `ContentAccess::asGuest(static fn () => …)` |
| Sitemap, Meldedienste | `indexedRows($rows, $type)`; mit Seitenzahl `indexedSql($alias, $type)` und danach `redactRows()` |
| Vorschau der Redaktion, Vorschau-Link | `Router::previewContent($content, $type, $row, $locale)`: zeigt alles und nennt die Regel in einem Hinweis, auf Wunsch die Ansicht eines Gastes oder einer Person mit Zugang; danach `AccessPreview::row($row, $type)` für die übrigen Angaben |
| Hinweis statt Text | `cms_content_access_notice($row)` auf der geschwärzten Zeile |
| Kennzeichen in Karten und Listen | `cms_content_access_badge($row)` auf der geschwärzten Zeile |
| Suchmaschinen | `isIndexedRow($row)`: `noindex`, wenn es `false` liefert; `isTeaserRow($row)`: Seite zeigt den Hinweis statt des Textes |

`$type` ist `post`, `page`, der Schlüssel eines Inhaltstyps oder `content_entry` für Einträge verschiedener Typen; ein unbekannter Typ ist gesperrt. Die Zeile braucht mindestens `id`. Fehlen `access_rule_id`, `category_id`, `content_type_id`, `author_id`, `slug` (Seiten) oder `status`, liest der Dienst sie für alle Zeilen in einer Abfrage nach. Liefere sie in Listen gleich mit: `"SELECT p.id, p.title" . ContentAccess::columnsSql('p', 'post')` ergänzt genau diese Spalten und bleibt ohne Regeln leer.

`redact()` leert `content`, alle Sprachfassungen, abgeleitete Angaben wie Lesezeit und Inhaltsverzeichnis sowie eigene Felder ohne die Einstellung `teaser`. Wer aus dem Text selbst etwas ableitet, tut das danach. Auszug und Beschreibung schreibt die Redaktion, sie bleiben stehen. Die Zeile trägt danach `access_state` und `access_rule`.

`listSql()` nimmt höchstens 500 private Inhalte mit Regel dazu, die die Person lesen darf, die neuesten zuerst. Für Gäste ist es genau `Publication::sql()`.

### Website und Suche

`Router::prepareRenderableContent()` prüft Beitrag, Seite und eigenen Eintrag über die Nummer selbst und liefert ohne Leserecht nichts. Wer schon geprüft hat, übergibt `['access' => 'checked', 'access_row' => $row]` und spart die Abfrage.

Archive, Startseite und Suche nennen Teaser. Private Inhalte mit Regel sehen dort die Personen, die sie lesen dürfen; Seitenzahlen zählen sie mit. Die gespeicherten Zähler von Kategorien und Schlagwörtern bleiben der Stand für Gäste. Kommentare liefert und nimmt `CommentService` nur mit Leserecht an.

Der Suchindex führt Titel, Auszug und freie Felder getrennt vom Text (Aufbau 3). Ein Wort aus dem Text zählt nur mit Leserecht, geprüft bei der Suche. Eine geänderte Regel braucht deshalb keinen neuen Index. Ein Index von vor 4.6.1 bleibt sicher, denn jeden Treffer vergleicht die Suche noch mit dem lesbaren Text. Mit Zugriffsregeln empfiehlt der Reiter „Status“ trotzdem den Neuaufbau. Private Inhalte stehen in keinem Index, Berechtigte finden sie über den Vergleich der Texte. Wörter, die nur in Blöcken mit Regel stehen, findet niemand. Die Suche in einem Archiv überspringt den Text von Beiträgen mit solchen Blöcken ganz.

Die ältere API (`/api/v1/pages`) gibt den Stand für Gäste zurück, `access_state` nennt `full` oder `teaser`. Konten, die Seiten verwalten und ansehen dürfen, erhalten eine einzelne Seite weiter ganz.

### Hinweis, Kennzeichen und Gestaltung

Der Hinweis steht in `content` der Einzelansicht. Ein Theme braucht dafür keine eigene Vorlage.

| Person | Knöpfe |
|---|---|
| Gast | „Anmelden“ mit Rücksprung auf dieselbe Adresse, dazu das Ziel der Regel |
| angemeldet, Regel nennt ein Paket | „Pakete ansehen“: Ziel der Regel, sonst `/member/subscription`, solange der Abo-Bereich eingeschaltet ist |
| angemeldet, andere Regel | „Mehr erfahren“, wenn die Regel ein Ziel nennt |

Der Text kommt aus der Regel. Fehlt er, nennt der Hinweis das Paket oder „angemeldete Mitglieder“, sonst bleibt er allgemein. Weitere Sprachen zeigen Englisch.

`assets/css/content-access.css` gestaltet `.cms-access-notice` (Teile `__icon`, `__actions`, `__button`, `__button--secondary`, Vorschau `--preview`) und `.cms-access-badge` (`__icon`). Der Kern lädt die Datei über den Hook `head`, nur auf Websites mit Zugriffsregeln. Sie gibt keine Farben vor: Text und Rahmen folgen dem Theme, hell wie dunkel. Ein Theme setzt an beiden Klassen `--cms-access-bg`, am Hinweis dazu `--cms-access-border`, `--cms-access-button-bg` und `--cms-access-button-color`.

Kommentare zeigt ein Theme nur, wenn `access_state` leer oder `full` ist. `CommentService` liefert und nimmt sonst ohnehin keine an.

### Suchmaschinen

Ein Teaser trägt in den strukturierten Daten `isAccessibleForFree: false` und `hasPart` mit `WebPageElement` und `cssSelector: .cms-access-notice`. Die Angabe steht am Text (`Article`, `BlogPosting`, `NewsArticle`, `WebPage`). Nennt die Seite nur einen Termin, ein Produkt, einen Standort oder die Organisation, kommt dafür eine Angabe `WebPage` hinzu. Eine gesperrte Stelle gibt kein `JobPosting` aus. Inhalte ohne Regel und der ganze Text für Berechtigte bleiben ohne Kennzeichnung.

Nimmt die Regel Teaser aus Suchmaschinen heraus, trägt die Seite `noindex`. Das gilt auch für eine gelöschte Regel und für private Inhalte mit Regel. Die Seite 403 nennt weder Titel noch Canonical. Ein Theme, das seinen Kopf selbst baut, übernimmt `robots_index` und `teaser` aus `SEOService::getCurrentSeoPayload()`.

### Wege außerhalb der Website-Seiten

Bis auf die drei zuletzt genannten Wege gilt immer der Stand für Gäste, auch wenn jemand mit Zugang die Antwort auslöst.

| Weg | Inhalte mit Regel |
|---|---|
| Feed | Titel, Auszug, Bild; nie Text, auch nicht als Ersatz für einen leeren Auszug |
| Sitemap, News, IndexNow | Teaser genannt, außer die Regel nimmt Teaser aus Suchmaschinen heraus |
| `llms.txt` | fehlen |
| Öffentliche API | `access` ist `full` oder `teaser`; `content` ist leer, Felder nur mit „Im Teaser zeigen“, Medien nur das Beitragsbild. Ohne Regeln auf der Website fehlt die Angabe |
| Newsletter aus Beiträgen | Titel, Auszug, Bild |
| Tabellen aus Inhalten | Titel, Adresse, Auszug |
| Webhooks | unverändert, sie tragen nur Typ, Nummer und Konto |
| Wissensdatenbank | verwandte Beiträge ohne Text; ein Treffer im gesperrten Text zählt nicht |
| PDF | entfällt ohne Leserecht, es erscheint die Teaser-Seite |
| Export einer Tabelle | nur, wenn die Person einen Text lesen darf, in dem die Tabelle steht |

In wiederverwendbaren Blöcken gelten die Regeln der Vorlage und die des einbindenden Blocks.

### Blöcke

`tunes.cmsAccess` eines Blocks ist `{"rule": 3, "mode": "only"}` oder `"mode": "except"`. `filterBlocks()` entfernt Blöcke, die jemand nicht sehen darf, auch in Spalten und Akkordeons. Ein gesperrtes Akkordeon nimmt die Blöcke mit, die es umschließt. Fehlt die Regel oder ist der Modus unbekannt, entfällt der Block. Die Blockregel schützt Text, der für den ganzen Inhalt schon freigegeben ist; sie ersetzt keine Regel am Inhalt.

Im Editor wählt die Redaktion die Regel im Blockmenü unter „Sichtbar für“. Ein Schloss über dem Block nennt sie. Blockregeln gibt es in Beiträgen, Seiten, Einträgen, Übersetzungen und wiederverwendbaren Blöcken. Wissensdatenbank, Hub, Formulare und Downloads zeigen mitgebrachte Regeln und bieten keine neuen an. SunEditor und reines HTML kennen keine Blockregeln; der Editor sagt es unter dem Feld.

`EditorJsSanitizer` speichert nur `rule` und `mode`. Aus einer unlesbaren Angabe wird `{"rule": 0, "mode": "only"}`, der Block bleibt damit verborgen.

Wer einen Text mit Blockregeln schreibt, fragt `BlockRules`:

| Methode | Zweck |
|---|---|
| `refusal($subject, $live, $before, $after, $userId, $locale)` | Ablehnung, wenn ein Text mit Blockregeln zu HTML wird oder am veröffentlichten Inhalt (`$live`) ein Block mehr Personen offensteht und das Konto nicht lockern darf; sonst `null` |
| `templateRefusal($before, $after, $userId)` | dasselbe für wiederverwendbare Blöcke |
| `isLoosened($before, $after)` | vergleicht über Blockkennung und Text, auch in Spalten, Akkordeons und eingebundenen Vorlagen |
| `restoreNotice($before, $after)` | Hinweis, wenn eine wiederhergestellte Version weniger Blockregeln hat |
| `findings($texts, $wholeText, $labels)` | Hinweise der Prüfung im Editor: Sprachfassung mit anderen Blockregeln, öffentliche Dateien und Downloads im gesperrten Text |
| `editorAttributes($content, $assign)` | Angaben für das Blockmenü am Rahmen des Editors; leer ohne Zugriffsregeln |

Arbeitsfassungen speichert der Editor auch mit gelockerten Blöcken; geprüft wird beim Veröffentlichen. Dateien im Medienordner bleiben öffentlich, auch wenn der Block gesperrt ist. Vertrauliche Dateien gehören in einen Download mit Zugriffsstufe.

### Regeln schreiben

`AccessRuleRepository` prüft die Eingaben, vergleicht die Version, hält den Merker aktuell und protokolliert alten und neuen Stand. Das Recht `content_access.manage`, das Recht am Inhalt und den CSRF-Token prüft der Aufrufer. Alle Methoden antworten mit `success` und bei Ablehnung `error`; `conflict` steht für eine veraltete Version.

| Methode | Zweck |
|---|---|
| `all()`, `find($id)` | Regeln lesen |
| `save($input, $userId, $id, $version)`, `copy($id, $userId)` | anlegen, ändern, kopieren |
| `usage($id)` | Inhalte samt Vererbung, Kategorien, Typvorgaben, Blöcke (auch in Arbeitsfassungen) und frühere Versionen, die eine Regel nutzen |
| `delete($id, $version, $userId, $replacementId)` | löschen; eine verwendete Regel nur mit Ersatz, eine in Blöcken genannte gar nicht. Frühere Versionen halten das Löschen nicht auf |
| `assign($type, $ids, $ruleId, $userId)` | Inhalten oder Kategorien (`category`) zuordnen; das Änderungsdatum bleibt |
| `setTypeDefault($type, $ruleId, $userId)` | Vorgabe eines Inhaltstyps |
| `origin($type, $ruleId, $categoryId, $id, $slug)` | wirksame Regel und ihre Herkunft für die Anzeige im Editor |
| `groupRefusal($id)`, `planRefusal($id)` | Grund, warum eine Gruppe oder ein Paket bleiben muss, sonst `null` |

`ContentAccess::isLoosening($vorher, $nachher)` erkennt, ob eine andere Regel mehr Personen zulässt.

### Lockern prüfen

Wer Inhalte neben dem Editor ändert, fragt `AccessChange`. Strenger machen braucht das Bearbeitungsrecht, lockern das Recht zu veröffentlichen, mit Freigabestufen `content_access.manage`. Die Regel am Inhalt gilt für alle Sprachen; wer nach seiner [Bereichsregel](../admin/users-groups/RBAC.md#bereichsregeln-seit-461) kein Deutsch bearbeiten darf, ändert sie nicht. Das gilt in jedem Status, auch für Entwürfe. Nummer 0 als Konto heißt: Das CMS handelt selbst.

| Aufruf | Wann |
|---|---|
| `assignRefusal($userId, $type, $row, $ruleId)` | vor dem Setzen einer Regel am Inhalt; `$row` aus `row($type, $id)` |
| `categoryRefusal($userId, $type, $id, $categoryId, $slug)` | vor dem Wechsel der Hauptkategorie, bei Seiten auch der Adresse |
| `heldByCategory($userId, $type, $ids, $categoryId)` | dasselbe für viele Inhalte, mit einer Abfrage |
| `assign($type, $ids, $ruleId, $userId)` | Regel setzen und das Recht dabei an der gesperrten Zeile prüfen; eine Ablehnung ändert nichts |
| `assignMany($type, $ids, $ruleId, $userId)` | Regel an mehreren Inhalten setzen, Unerlaubtes überspringen und nennen |
| `AccessEditor::save($type, $id, $post, $userId, $save, $mayEdit)` | Speichern eines Editors samt Karte „Zugriff“ |
| `AccessEditor::applyNew($type, $id, $post, $userId)` | in der Transaktion, die einen Inhalt anlegt; wirft `AccessRefused` |
| `AccessImpact::ofRule()`, `ofReplacement()`, `ofCategoryRule()`, `ofCategoryParent()`, `ofCategoryDeletion()`, `ofTypeDefault()` | Zahl der betroffenen (`affected`) und der offener werdenden Inhalte (`opened`) vor einer Änderung an Regeln oder Vorgaben |

Ablehnungen tragen den Code `access_loosening`. Ohne Zugriffsregel auf der Website kosten die Prüfungen keine Abfrage.

### Mitgliedschaft

`Membership` ist die gemeinsame Antwort auf „welche Pakete und Gruppen hat dieses Konto“ für Inhalte und Downloads; Limits benutzen dieselbe Bedingung `Membership::runningSql()`. `forUser()` liefert Zeiträume mit Beginn, Ende und Zustand (`active`, `grace`, `trial`, `paused`). Die Karenz gilt nur für Abos eines Zahlungsanbieters, die niemand gekündigt hat. Das kostenlose Ersatzpaket ist keine Mitgliedschaft.

### Themes und Plugins

| Helfer | Aufgabe |
|---|---|
| `cms_content_access($zeile, $type)` | Urteil für eine Zeile |
| `cms_content_access_rows($zeilen, $type)` | Zeilen ohne gesperrten Text |
| `cms_content_access_sql($alias, $type)` | SQL-Bedingung: Text lesbar; für die Suche im Text |
| `cms_content_access_list_sql($alias, $type)` | SQL-Bedingung: darf in der Liste stehen |
| `cms_content_access_columns_sql($alias, $type)` | Spalten für das Urteil mit führendem Komma; spart die Abfrage zum Nachlesen |
| `cms_content_access_hidden($type)` | Nummern der verborgenen Inhalte, die die Liste dazunimmt |
| `cms_content_access_notice($zeile, $locale)`, `cms_content_access_badge($zeile, $locale)` | Hinweis und Kennzeichen |

Ohne Helfer zeigt eine Liste gesperrten Text:

```php
$p = $db->getPrefix();
$rows = $db->fetchAll("SELECT p.id, p.slug, p.title, p.excerpt, p.content FROM {$p}posts p WHERE " . cms_content_access_list_sql('p') . ' ORDER BY p.published_at DESC LIMIT 5');
$rows = cms_content_access_rows($rows);
```

Gehe beide Schritte in derselben Funktion oder Vorlage und lies `id` mit. Ein Auszug aus `content` entsteht erst danach. Lege Ergebnisse mit Text nicht für alle Besucher in einen gemeinsamen Zwischenspeicher, außer sie stammen aus `ContentAccess::asGuest()`. Braucht ein Theme oder Plugin auch ältere Versionen von 365CMS, prüft es vorher mit `function_exists()`.

#### Lesedienste des Kerns

Diese Methoden sind für Themes und Plugins. Sie liefern die Zeile schon für die angemeldete Person, wie nach `ContentAccess::redact()`:

| Für Themes und Plugins | Nur für den Kern, mit dem ganzen Text |
|---|---|
| `PageManager::getPage()`, `getPageBySlug()`, `getRevisions()` | `storedPage()`, `storedPageBySlug()`, `storedRevisions()` |
| `ContentEntryRepository::find()`, `findBySlug()`, `listPublic()` | `stored()`, `storedBySlug()`, `storedPublic()` |
| `EnglishTextReader::find()`, `match()` | `stored()` |

Ohne Regeln sind beide Wege gleich. `getRevisions()` ist leer, wenn die Person die Seite nicht ganz lesen darf. In der Verwaltung bekommt ein Konto mit Leserecht alle Blöcke, auch solche, die ihm auf der Website fehlen.

Liest eine Erweiterung so eine Zeile und schreibt sie mit `PageManager::updatePage()` oder `EnglishTextWriter::update()` zurück, bleibt der gesperrte Text erhalten. Fehlen im neuen Text Blöcke, die das Konto nicht sehen darf, liefern beide `false`.

`localizePost()`, `localizePage()` und `localizeEntry()` setzen die Sprachfassung mit ganzem Text ein. Gib die Zeilen danach durch `cms_content_access_rows()`.

#### Wächter

`ContentColumnWatch` findet Abfragen, die `content`, eine Sprachfassung davon oder `custom_fields_json` lesen, auch über `*`, und deren Zeilen niemand prüft. Dazu kommen Suchen im Text ohne `cms_content_access_sql()`. Er arbeitet auf der Website, sobald es eine Zugriffsregel gibt, und hält nichts auf. Auch ein direkter Aufruf der Methoden für den Kern zählt. Jede Fundstelle steht unter `/admin/access-rules` und je Tag einmal im Protokollkanal `content.access`, mit Datei und Zeile, ohne Abfragetext und Werte. Nach 30 Tagen ohne Treffer verschwindet sie.

Nicht erkannt werden:

- Seiten, die niemand aufruft
- Abfragen über `Database::getPdo()` oder `Database::getConnection()`
- Texte, die ein Plugin in eigenen Tabellen, Dateien oder in einem Zwischenspeicher hält
- Zeilen, die zwar geprüft, danach aber ungeprüft an anderer Stelle ausgegeben werden

Eine Meldung heißt nicht, dass die Erweiterung den Text zeigt. Liest sie ihn nur, um etwas zu zählen, lies nur die nötigen Spalten.

### Vorschau

`AccessPreview` wertet `access_view` aus: `editor` (Vorgabe), `guest` oder `member`. Der Gast sieht den Stand nach der Veröffentlichung, die Person mit Zugang erfüllt jede gültige Regel. In der Live-Vorschau zählt die Auswahl der Karte „Zugriff“ vor dem Speichern. Das Recht an der Vorschau ändert der Parameter nicht, und ohne Zugriffsregel hat er keine Wirkung.

### Export und Import

`AccessExchange` gibt jedem Datensatz `access` mit: die eigene und die wirksame Regel sowie die Namen aller genannten Regeln. Beim Import zählt der Name. Der Typ `access_rule` überträgt die Regeln selbst, Gruppen und Pakete über ihre Adresse. Ein Importanbieter für Inhalte ruft auf:

| Aufruf | Zweck |
|---|---|
| `AccessExchange::forContent($type, $record, $context, $row)` | `values` (Spalte `access_rule_id`), `draft` (als Entwurf anlegen) und `notice` |
| `AccessExchange::blockRefusal($type, $stored, $values, $context)` | Ablehnung, wenn der Text des Pakets im überschriebenen Inhalt gesperrte Blöcke öffnet und das Konto nicht lockern darf, oder wenn er keine Blockregeln tragen kann; sonst `null` |
| `AccessExchange::applyDefault($kind, $target, $record, $context)` | Vorgabe einer Kategorie oder eines Inhaltstyps; liefert einen Hinweis |

Sprachfassungen prüft `TranslationExchange::import()` selbst und liefert einen Hinweis, wenn eine beim alten Stand blieb. Regeln an Blöcken ordnet `ContentExchangeService` für jeden Typ zu. Eine unbekannte Regel wird zu `{"rule": 0, "mode": "only"}`.

### Neue Ausgabewege im Kern

Die Testgruppe `content-access-guard` meldet Regelvergleiche außerhalb von `Services/Access` und öffentliche Abfragen, die keinem geprüften Ausgabeweg zugeordnet sind. Trage eine neue Abfrage dort ein und ergänze einen Testfall.

### Filter

`cms_content_access_decision` erhält `AccessDecision $decision, array|object $row, string $type` und gibt ein Urteil oder einen Zustand zurück:

```php
Hooks::addFilter('cms_content_access_decision', static function (AccessDecision $decision, array|object $row, string $type): AccessDecision {
    return meine_sperre($row) ? $decision->withState(AccessDecision::TEASER) : $decision;
});
```

Ein lockereres Ergebnis zählt nicht, ein Fehler sperrt. Der Filter läuft nur für Inhalte mit Regel und nicht für Administration, Autor und Redaktion. Er lässt sich nicht in SQL abbilden. Deshalb liefern Textsuche und Listen mit einem Empfänger keine Treffer im Text von Inhalten mit Regel und keine privaten Inhalte.

### Kosten

Ohne Regel keine Abfrage. Mit Regeln je Seitenaufruf höchstens drei für Gäste und fünf für Angemeldete, unabhängig von der Länge der Liste:

- Regeln
- Kategorien
- Pakete und Gruppen
- Rechte der Rolle
- verborgene Inhalte, die die Person lesen darf

Die Administration braucht auf Listen zwei: Kategorien und verborgene Inhalte. Dazu kommen:

- zwei für die Definition der Felder, wenn ein gesperrter Inhalt Feldwerte hat
- eine je Aufruf mit Zeilen ohne die Spalten aus `cms_content_access_columns_sql()`
- in der Suche je durchsuchter Art eine für verborgene Inhalte

`listSql()` verbindet beide Status mit `CASE`, damit eine nach `published_at` sortierte Liste dem Index folgt. Andere Reihenfolgen sortieren für Personen mit verborgenen Inhalten alle Beiträge. Frage große Listen dieser Art je Status ab und füge sie mit `UNION ALL` zusammen; die Nummern liefert `cms_content_access_hidden()`.

Verwandt: [../admin/pages-posts/ACCESS-RULES.md](../admin/pages-posts/ACCESS-RULES.md) · [HOOKS-REFERENCE.md](HOOKS-REFERENCE.md) · [SERVICES.md](SERVICES.md) · [../admin/users-groups/RBAC.md](../admin/users-groups/RBAC.md)
