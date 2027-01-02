# 365CMS Projektdokumentation | Admin: Bereiche und „Rechte prüfen“

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Routen:** `/admin/roles?tab=areas` (Regeln), `/admin/roles?tab=check` (Prüfseite) | **Recht:** Rolle `admin`

## English (summary)

Since 4.6.1 a role can be limited to parts of your content. Open *Users → Roles & permissions → Bereiche* and choose a role.

- **No rule:** the capabilities of the role apply to all content, as in 4.6.0.
- **With rules:** the role may only do what at least one rule allows. A rule covers one content type and sets categories, own or all content, actions, languages and writable fields. It never grants a capability the role lacks.
- **Templates** (department, translation, SEO) only fill in the form.
- **Deleting the last rule** asks first, because the role may then work on all content again.
- **Locked fields** stay visible in the editors, read-only and with a note. *Warum?* names the rule.
- **Rechte prüfen** shows every action and field group of a role or account for one item, with the reason.

Everything works without JavaScript.

## Deutsch

Eine Redakteurin soll nur das Ressort „News“ betreuen, eine Übersetzerin nur die englischen Texte? Dafür legst du unter *Benutzer → Rollen & Rechte → Bereiche* Regeln an.

### So gehst du vor

1. Gib der Rolle unter *Rechte* das passende Recht, etwa `edit_all_posts`, und für die Verwaltung `content.editors`. Fehlt ein Recht, steht das als Hinweis auf der Karte des Inhaltstyps, mit Verweis auf die Zeile der Matrix.
2. Öffne *Bereiche*, wähle die Rolle und klicke beim Inhaltstyp auf *Neue Regel*.
3. Fülle das Formular aus oder beginne mit einer Vorlage. Eine Vorlage speichert nichts.
4. Kontrolliere das Ergebnis unter *Rechte prüfen*.

Was eine Regel bewirkt und wo sie überall gilt, steht in [RBAC.md](RBAC.md#bereichsregeln-seit-461).

### Angaben einer Regel

| Angabe | Bedeutung |
|---|---|
| Name | So nennt das CMS die Regel, wenn es etwas ablehnt. Betroffene lesen ihn |
| Kategorien | alle oder ausgewählte, auf Wunsch mit Unterkategorien und mit Inhalten ohne Kategorie. Es zählt die Hauptkategorie. Eigene Inhaltstypen haben keine Kategorien |
| Inhalte | alle oder nur eigene |
| Aktionen | ansehen, anlegen, bearbeiten, veröffentlichen, in den Papierkorb, endgültig löschen |
| Sprachen | alle oder ausgewählte. Gemeinsame Angaben wie Kategorie und Bild zählen zu Deutsch |
| Felder | alle oder ausgewählte. Mit Häkchen schreibt die Rolle das Feld, ohne Häkchen liest sie es nur |

Hat jemand anders die Regel inzwischen geändert, speichert das CMS nichts. Deine Eingaben bleiben stehen, und ein Verweis öffnet den neuen Stand.

### Vorlagen

| Vorlage | Inhalt |
|---|---|
| Ressort | ausgewählte Kategorien mit Unterkategorien; alles außer endgültig löschen |
| Übersetzung | ansehen und bearbeiten, nur in einer anderen Sprache als Deutsch |
| SEO | ansehen und bearbeiten, nur Adresse und SEO-Angaben |

### Regel löschen

Jedes Löschen fragt nach. Bei der letzten Regel eines Inhaltstyps nennt die Seite die Folge: „Danach gilt wieder das Recht der Rolle: alle Beiträge.“ Soll die Rolle stattdessen gar nichts mehr dürfen, nimm ihr das Recht in der Matrix.

### Rolle kopieren, umbenennen, vergleichen

Eine neue Rolle übernimmt die Regeln ihrer Vorlage. Beim Umbenennen ziehen die Regeln mit, beim Löschen der Rolle entfallen sie. Der Rollenvergleich unter *Rechte* hat eine eigene Tabelle mit den Bereichen beider Rollen.

### Audit-Protokoll

| Eintrag | Wann |
|---|---|
| `users.role.area_rule_created` | Regel angelegt |
| `users.role.area_rule_changed` | Regel geändert, mit `before` und `after` |
| `users.role.area_rule_deleted` | Regel gelöscht, mit `before` |
| `users.role.area_rules_copied` | neue Rolle hat Regeln übernommen, mit `after` |
| `users.role.area_rules_removed` | Regeln sind mit der Rolle entfallen, mit `before` |

### Was Betroffene sehen

- **Im Editor** bleiben gesperrte Felder sichtbar und lesbar. Darunter steht „Für deine Rolle nur lesbar.“ mit *Warum?*. Das nennt die Regel und was sie erlaubt. Der Block-Editor zeigt gesperrten Text ohne Werkzeuge.
- **Bei der Kategorie** stehen nur die Kategorien des Bereichs zur Wahl. Eine weitere Kategorie außerhalb des Bereichs bleibt erhalten und wird genannt.
- **In den Listen** heißt es *Ansehen* statt *Bearbeiten*, wenn eine Regel nur das Lesen erlaubt. *Warum?* steht daneben.

Die Anzeige ist nur ein Hinweis. Entscheidend ist die Prüfung beim Speichern, auch wenn jemand das Formular verändert.

### Rechte prüfen

Wähle eine Rolle oder gib ein Konto an, dazu Inhaltstyp, Inhalt und Sprache. Als Inhalt gilt die Nummer, der Titel oder die Adresse. Die Seite zeigt für jede Aktion und jede Feldgruppe die Antwort mit Grund und Verweis auf die Regel oder die Matrix. Sie fragt dieselbe Entscheidung wie das Speichern und ändert nichts.

| Antwort | Bedeutung |
|---|---|
| ja | erlaubt |
| nein | Recht oder Regel fehlt |
| ja, aber | erlaubt, aber gerade aufgehalten: Papierkorb, fremde Bearbeitung, Release-Paket, Freigabestufe oder zweite Person |

Die Veröffentlichungs-Checkliste prüft den Inhalt und gehört nicht zu den Rechten. Sie kann das Veröffentlichen trotz „ja“ aufhalten.

### Technik

| Baustein | Aufgabe |
|---|---|
| `CMS/admin/modules/users/RoleAreasModule.php` | Karten, Formular, Löschen, Prüfseite, Zeilen für den Vergleich |
| `Services\Content\Access\RoleAreas`, `RuleSummary` | Sätze, Hinweise, Vorlagen, Kategoriebaum; eine Regel in Worten |
| `Services\Content\Access\RightsCheck` | alle Antworten für einen Inhalt |
| `Services\Content\Access\FieldLocks`, `CMS/assets/js/admin-field-locks.js` | gesperrte Felder in den Editoren |

Ohne Bereichsregel kostet der Feldschutz der Editoren keine Datenbankabfrage, und sie geben dieselbe Seite aus wie vorher.

## Verwandte Dokumente

[RBAC.md](RBAC.md) · [../../core/SERVICES.md](../../core/SERVICES.md) · [../pages-posts/POSTS.md](../pages-posts/POSTS.md)
