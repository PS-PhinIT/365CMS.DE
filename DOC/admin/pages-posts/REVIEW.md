# 365CMS Projektdokumentation | Admin: Freigabe (Vier-Augen-Prinzip)

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** veröffentlicht
> **Routen:** `/admin/posts`, `/admin/pages` (Aktion `workflow`), `/preview/<token>` (öffentlich) | **Einstellung:** *Einstellungen → Beiträge & Sites → Standard beim Speichern*

## English (summary)

Posts and pages gain the status **`pending`** ("Zur Prüfung"). Publishing (status `published`, also scheduled, or `private`) requires `posts.publish` / `pages.publish`; admins hold every capability. The setting **"Veröffentlichung braucht eine zweite Person"** additionally forbids anyone, admins included, to publish content they authored or submitted: they can only submit it, and another account with the publish right approves it. Content that is already published stays published when edited. The rule is enforced on the server in `PostsModule::save()`, `PagesModule::save()` (also after the `cms_prepare_*_save_payload` filters), in autosave and in the bulk action "publish", which submits drafts the user may not publish. Reviewers approve (status `published`; a future date is kept, so the post is scheduled) or return the item with a mandatory comment (status `draft`). Every step is stored in `cms_content_workflow_events` and shown as a history in the editor; the other parties get an in-app notification and an email from the mail queue. The dashboard shows "Ausstehende Prüfungen", the menu entries *Beiträge* and *Seiten* carry the badges `content_pending_posts` / `content_pending_pages`, both lists have the filter "Zur Prüfung". Shareable preview links `/preview/<token>` show drafts without login (only the SHA-256 hash is stored, valid for 7 days, revocable, `noindex`, `no-store`, `Referrer-Policy: no-referrer`). Hooks: `cms_content_submitted`, `cms_content_approved`, `cms_content_returned`. Service: `CMS\Services\Content\ContentWorkflow`; status values: `ContentStatus`.

Since 4.5.0, changes to published, scheduled and private posts, pages and custom entries, and to each of their translations, can be reviewed as a working copy: submit, approve, return with a comment, withdraw. The public version stays unchanged until approval, which publishes the working copy in one step. The author of the content, the submitter and everyone who saved the working copy, even once by autosave, cannot approve it. Approval covers exactly the version shown in the editor. Preview links of a working copy end when it is published or discarded. The setting **"Änderungen an veröffentlichten Inhalten brauchen eine Freigabe"** (on for new installations, off after an update) makes this mandatory for accounts without the publish right: every way of saving then writes to the working copy or refuses the change and names the editor. Accounts with the publish right work as before.

Since 4.5.1, every content type can have up to five **approval stages** (*Einstellungen → Beiträge & Sites → Freigabestufen*), each with a name, roles and a minimum number of approvals. Nothing is published past open stages, not even by admins, imports, the calendar or bulk actions; admins may decide any stage, but each account only once per run. A change that counts restarts the run at stage 1. The last approval publishes, unless the content belongs to an open release. Admins can bypass open stages with a reason (emergency approval). Without stages everything works as in 4.5.0. Services: `CMS\Services\Content\Approval\ApprovalStages`, `ApprovalRunService`, `ApprovalInbox`.

## Deutsch

### Wann gilt was?

| Situation | Ergebnis |
|---|---|
| Konto ohne `posts.publish` bzw. `pages.publish` wählt „Veröffentlichen“, „Planen“ oder „Privat“ | gespeichert wird **Zur Prüfung** (`pending`), Hinweis in der Meldung |
| Einstellung **„Veröffentlichung braucht eine zweite Person“** an, eigener Beitrag bzw. eigene Seite | wie oben: auch für Admins; freigeben muss ein anderes Konto mit Veröffentlichungsrecht |
| Einstellung an, fremder Inhalt, den man selbst eingereicht hat | ebenfalls keine Freigabe durch einen selbst (Autor **und** einreichende Person sind ausgeschlossen) |
| Inhalt ist bereits veröffentlicht oder privat | Bearbeiten bleibt ohne neue Prüfung möglich; der Status bleibt |
| Änderung an einem veröffentlichten Inhalt als Arbeitsfassung eingereicht (4.5.0) | Besucher sehen weiter die veröffentlichte Fassung, bis ein unbeteiligtes Konto mit Veröffentlichungsrecht freigibt, siehe [Änderungen prüfen lassen](#änderungen-prüfen-lassen) |
| Einstellung **„Änderungen an veröffentlichten Inhalten brauchen eine Freigabe“** an, Konto ohne Veröffentlichungsrecht ändert einen veröffentlichten, geplanten oder privaten Inhalt (4.5.0) | die Änderung kommt in die Arbeitsfassung, siehe [Freigabepflicht](#freigabepflicht-seit-450) |
| Zurück auf Entwurf, Einreichen | erlaubt; mit Freigabepflicht nimmt nur einen Inhalt offline, wer veröffentlichen darf |

Admins haben in 365CMS alle Rechte. Solange nur Admins den Admin-Bereich nutzen, wirkt das Vier-Augen-Prinzip deshalb **nur über die Einstellung**. Der Weg über die Rechte (`posts.publish`/`pages.publish`) greift automatisch, sobald andere Rollen Zugang zum Admin-Bereich erhalten.

### Ablauf im Editor

- **Kopfleiste (Beiträge):** Wer nicht selbst veröffentlichen darf, sieht statt „Planen“/„Veröffentlichen“ den Knopf **„Zur Prüfung einreichen“** (bzw. „Erneut einreichen“). Er speichert die Änderungen und reicht ein; ein eingetragenes Veröffentlichungsdatum bleibt für die Freigabe stehen.
- **Statusfeld:** neuer Wert „Zur Prüfung“; „Veröffentlicht“ und „Privat“ sind ohne Recht deaktiviert.
- **Bereich „Freigabe“** (Beiträge: Einstellungsspalte; Seiten: Karte „Veröffentlichung“): aktueller Status, Kommentarfeld, Knöpfe **Freigeben** und **Zurückgeben** (nur für Konten, die freigeben dürfen), **Kommentar senden**, Vorschau-Links und der **Verlauf** (Einreichen, Freigeben, Zurückgeben mit Begründung, Zurückziehen, Kommentare, Vorschau-Links; neueste zuerst).
- **Zurückgeben** verlangt eine Begründung und setzt den Status auf Entwurf. Zieht die Autorin eine Einreichung selbst zurück (Status „Entwurf“ speichern), steht „Einreichung zurückgezogen“ im Verlauf. Seit 4.1.9 löst das den Hook `cms_content_withdrawn` aus und benachrichtigt die Prüfenden (In-App und Mail), damit die Einreichung nicht weiter in ihrer Liste „Zur Prüfung“ erwartet wird.
- **Freigeben** setzt `published`; liegt das Datum in der Zukunft, ist der Beitrag danach geplant. Seiten erscheinen seit 4.6.1 mit der Freigabe sofort, ein künftiger Termin entfällt. Freigeben kann man auch über „Veröffentlichen“ in der Kopfleiste (speichert zusätzlich die Änderungen) oder über die Sammelaktion.
- **Geprüfter Stand (seit 4.4.6):** Der Knopf **Freigeben** gilt nur für die Fassung, die im Editor geöffnet wurde. Hat seitdem jemand etwas geändert, auch in der anderen Sprache, bleibt der Status, und der Editor zeigt den aktuellen Stand zum erneuten Prüfen. Die Sammelaktion „Veröffentlichen“ zeigt keinen Text und gibt deshalb den gespeicherten Stand frei; zu geänderten Vorlagen siehe [Freigabepflicht](#freigabepflicht-seit-450).
- **Ablaufdatum (seit 4.4.6):** Liegt es schon in der Vergangenheit oder vor dem Veröffentlichungsdatum, wird nicht freigegeben, siehe [POSTS.md](POSTS.md).

### Änderungen prüfen lassen

Seit 4.5.0 lässt sich auch eine Änderung an einem veröffentlichten, geplanten oder privaten Inhalt prüfen, bevor Besucher sie sehen. Grundlage ist die [Arbeitsfassung](POSTS.md#arbeitsfassung). Das gilt für Beiträge, Seiten, Einträge eigener Inhaltstypen und jede ihrer Sprachfassungen aus *Übersetzungen*; Deutsch und Englisch werden zusammen geprüft, jede weitere Sprache für sich. Die Schaltflächen stehen im Hinweis „Arbeitsfassung“ über dem Editor.

| Schaltfläche | Wer | Wirkung |
|---|---|---|
| **Zur Prüfung einreichen** | jedes Konto, das den Inhalt bearbeiten darf | speichert die Eingaben in der Arbeitsfassung und reicht sie ein, auf Wunsch mit Kommentar |
| **Freigeben und veröffentlichen** (bei geplanten und privaten Inhalten **Freigeben und übernehmen**) | Konto mit Veröffentlichungsrecht, das nicht beteiligt war | veröffentlicht die Arbeitsfassung; Status und Termine bleiben |
| **Zurückgeben** | wie Freigeben | verlangt einen Kommentar; die Arbeitsfassung bleibt zum Weiterarbeiten |
| **Einreichung zurückziehen** | Beteiligte | die Arbeitsfassung bleibt |

- **Beteiligt** sind der Autor des Inhalts, die einreichende Person und alle, die in der Arbeitsfassung etwas geändert haben, auch wenn nur einmal automatisch gespeichert wurde. Wer ohne eigene Eingabe speichert, zählt nicht, auch wenn der Editor dabei neuere Änderungen der veröffentlichten Fassung übernimmt. Beteiligte können nicht freigeben, unabhängig von der Einstellung zur zweiten Person und auch als Admin.
- **Geprüfter Stand:** Die Freigabe gilt genau für die Fassung, die der Editor zeigt. Wurde sie inzwischen geändert, zeigt er den jetzigen Stand; erst der nächste Klick gibt ihn frei. Eigene Eingaben gibt niemand versehentlich mit frei: Dann bleibt alles im Editor stehen, und du speicherst sie zuerst oder lädst neu.
- **Vergleich:** Er zeigt den Text in jeder Verschachtelung, Quelltext wörtlich. Dazu nennt er geänderte Linkziele, die Adressen von Bildern, Videos und Einbettungen sowie ausgetauschte Blockvorlagen, auch in Tabellen, Listen und formatierten eigenen Feldern. Alles Übrige steht als „Formatierung oder Einstellungen geändert“ da.
- Wurde dasselbe Feld auch in der veröffentlichten Fassung geändert, fragt der Editor nach. Beim Freigeben kann nur der Text der Arbeitsfassung gelten. Soll der veröffentlichte bleiben, gib die Änderung zurück.
- Solange die Änderung in Prüfung ist, lässt sie sich nicht an der Freigabe vorbei veröffentlichen, nur zurückziehen oder verwerfen. Speichert ein Konto ohne Veröffentlichungsrecht die Arbeitsfassung mit der Schaltfläche, ist die Einreichung zurückgezogen; die Meldung sagt es. Automatisches Speichern lässt sie stehen. Dasselbe gilt, wenn **Vorschau-Link anlegen** oder ein abgelehntes erneutes Einreichen dabei Eingaben speichert.
- Ist der Inhalt inzwischen nicht mehr veröffentlicht, etwa weil er abgelaufen ist, lässt sich die Änderung nicht freigeben, aber zurückgeben oder zurückziehen.
- Ist eine weitere Sprache abgeschaltet, zählen ihre eingereichten Änderungen nicht als wartend. Sie bleiben gespeichert und erscheinen nach dem Einschalten wieder. Beim Abschalten nennt die Meldung ihre Zahl.
- Der Vergleich nennt für eigene Felder einer anderen Rolle nur, dass es weitere Änderungen gibt, nicht Feld oder Wert.
- **Aktualisieren** wirkt weiter sofort, außer die [Freigabepflicht](#freigabepflicht-seit-450) gilt und das Konto darf nicht veröffentlichen.
- Wissensdatenbank und Downloads haben keine Freigabe; ihre Arbeitsfassung wird direkt veröffentlicht und das protokolliert.

### Freigabepflicht (seit 4.5.0)

Schalter: *Einstellungen → Beiträge & Sites → Standard beim Speichern → **Änderungen an veröffentlichten Inhalten brauchen eine Freigabe*** (`setting_content_draft_required`). Neuinstallationen schalten ihn ein, nach einem Update ist er aus. Er gilt für Beiträge, Seiten und eigene Einträge samt Sprachfassungen und nur für Konten **ohne** Veröffentlichungsrecht. Wer veröffentlichen darf, arbeitet wie bisher; Admins haben dieses Recht immer.

Ein Konto ohne dieses Recht sieht im Editor **Arbeitsfassung speichern** und **Zur Prüfung einreichen** statt „Aktualisieren“, dazu einen Hinweis. Fenster, die vor dem Einschalten offen waren, speichern ebenfalls in die Arbeitsfassung, und die Meldung sagt es. Außerhalb des Editors gilt:

| Weg | Ohne Veröffentlichungsrecht |
|---|---|
| Speichern, Version wiederherstellen, „DE nach EN kopieren“, englische SEO-Angaben, XLIFF auch mit „Auch öffentliche Fassungen ersetzen“ | kommt in die Arbeitsfassung |
| Speichern über `PostsModule`, `PagesModule`, `ContentEntryService` und `TranslationEditorService`, etwa aus einem Theme oder Plugin | kommt in die Arbeitsfassung, die Antwort enthält `held` |
| Sammelaktionen für Kategorie, Autorenname und „Als Entwurf“ | veröffentlichte Inhalte bleiben, die Meldung nennt ihre Zahl |
| SEO-Seiten, SEO-Angaben als CSV | abgelehnt mit Verweis auf den Editor |
| Import von Paketen und aus WordPress | neue Inhalte als Entwurf, veröffentlichte werden nicht ersetzt oder ergänzt |
| [Blockvorlagen](BLOCK-TEMPLATES.md) in veröffentlichten Inhalten, auch in solchen, die aus dem Papierkorb veröffentlicht zurückkämen | lassen sich weder ändern noch löschen; eine Kopie anlegen geht |
| `PageManager::updatePage()`, `EnglishTextWriter::update()`, `SEOService::saveContentMeta()` | ändern nichts: `false` beziehungsweise eine Ausnahme |

Ausgenommen sind Vorgänge der Verwaltung, die alle Inhalte betreffen: Links ersetzen (mit `manage_settings`), Rechtstexte, Korrektur importierter Slugs und Adresswechsel der Website, das Löschen von Kategorien und Schlagwörtern, Verweise nach dem Umbenennen von Medien sowie der Ablauf im Cron. Links, Rechtstexte und Adressen stehen im Audit-Log. Der Papierkorb folgt weiter dem Löschrecht.

**Blockvorlagen gehören zum geprüften Stand:** Ändert jemand eine Vorlage, während ein eingereichter Inhalt oder eine eingereichte Änderung mit ihr zur Freigabe geöffnet ist, veröffentlicht **Freigeben** noch nichts, sondern zeigt den jetzigen Stand. Das gilt auch für Vorlagen in Vorlagen. Bei jedem Inhalt, der noch nicht öffentlich ist, auch bei einem Entwurf, halten „Veröffentlichen“ und der Status „Privat“ im Editor einmal an, wenn ein anderes Konto eine seiner Vorlagen seit dem Öffnen geändert hat; ein zweiter Klick veröffentlicht den jetzigen Stand. Ändert sich dazwischen noch eine Vorlage, hält der Editor erneut an. Deine eigenen Änderungen an Vorlagen führen zu keiner Frage. Die Sammelaktion lässt solche Inhalte in der Prüfung, wenn eine Vorlage nach der Einreichung geändert oder gelöscht wurde, nennt ihre Zahl und verweist auf den Editor. Neue Vorlagen bekommen nie eine Nummer, die schon in einem Inhalt steht; diese Regel gilt auch ohne Freigabepflicht.

Ersetzt ein Konto Links in einem vorgeschlagenen Text, zählt es als beteiligt und kann diese Änderung nicht mehr freigeben.

**Nur ein Konto darf freigeben:** Eigene Änderungen veröffentlicht es wie bisher selbst. Hat es an einer eingereichten Änderung mitgearbeitet oder gehört ihm der Inhalt, kann es sie nicht freigeben. Gibt es niemanden sonst, bekommt es trotzdem die Mitteilung, und der Hinweis im Editor nennt den Weg: Einreichung zurückziehen, dann selbst veröffentlichen.

### Freigabestufen (seit 4.5.1)

*Einstellungen → Beiträge & Sites → Freigabestufen*: Je Inhaltstyp (Beiträge, Seiten, jeder eigene Typ) lassen sich bis zu fünf Stufen einrichten, etwa Fachprüfung, Recht, Freigabe. Jede hat einen Namen, die Rollen, die entscheiden, und die Zahl nötiger Freigaben (1 bis 5). Ohne Stufen bleibt alles wie in 4.5.0. Kann eine Stufe nur ein Konto entscheiden oder gibt es zu wenige Konten, warnt die Seite.

**Regeln**

- Die Stufen laufen nacheinander. Autor, einreichende Person und alle, die den Inhalt bearbeitet haben, geben nicht frei, unabhängig von der Einstellung zur zweiten Person. Als Bearbeiter zählt auch, wer nur automatisch gespeichert oder SEO-Angaben geändert hat.
- Autor ist, wer es beim Einreichen war, und wer es heute ist. Wer eine Blockvorlage ändert oder löscht oder den Inhalt per Import überschreibt, zählt ebenfalls als Bearbeiter. Macht ein Import aus einem eingereichten Inhalt einen Entwurf, endet der Durchlauf.
- Speichert jemand, während die letzte Freigabe den Inhalt veröffentlicht, wartet das Speichern und kommt danach in die Arbeitsfassung oder wird abgelehnt.
- Jedes Konto gibt in einem Durchlauf nur einmal frei. Admins können in jeder Stufe entscheiden, aber ebenfalls nur einmal.
- Die letzte Stufe braucht zusätzlich das Veröffentlichungsrecht. Ihre letzte Freigabe veröffentlicht den Inhalt oder die Arbeitsfassung. Gehört der Inhalt zu einem offenen Paket, wird er nur freigegeben; veröffentlicht wird er mit dem Paket.
- **Zurückgeben** geht in jeder Stufe und verlangt einen Grund. Nach dem erneuten Einreichen beginnt der Durchlauf bei Stufe 1.
- Scheitert nach der letzten Freigabe nur das Veröffentlichen, etwa an der Checkliste, bleibt die Freigabe gültig. **Jetzt veröffentlichen** holt es nach.
- Deutsch und Englisch werden zusammen geprüft, jede weitere Sprache für sich. Eine unveröffentlichte Sprachfassung reichst du im Editor der Übersetzung ein; sie bleibt dabei ein Entwurf.
- Einen veröffentlichten Inhalt ändert jedes Konto nur noch über die Arbeitsfassung, auch Admins. „Veröffentlichen“ im Editor und in der Sammelaktion reicht ein.

**Was den Durchlauf neu beginnt**

| Zählt als Änderung | Zählt nicht |
|---|---|
| Titel, Slug, Text, Auszug, Bilder, SEO-Angaben, Kategorien, Schlagwörter, Vorlage, Autorenname, eigene Felder, Veröffentlichungs- und Ablaufdatum, verwendete Blockvorlagen | Status, Zähler, „Geplantes Datum“ im Kalender, Wiedervorlage, Kennungen der Blöcke, Notizen, Bearbeitungssperren, Umwandlung von Bildern nach WebP oder AVIF |

Hat noch niemand freigegeben, läuft der Durchlauf mit dem neuen Stand weiter. Sonst endet er, die Beteiligten bekommen eine Mitteilung, und der Verlauf nennt den Neubeginn. Entscheidet jemand über einen Stand, den er nicht gesehen hat, zählt das nicht, und der Editor zeigt den jetzigen.

**Notfallfreigabe:** Admins mit dem Recht `content.approve_emergency` können offene Stufen überspringen. Die Begründung (mindestens 10 Zeichen) steht im Verlauf und im Audit-Log; Autor, einreichende Person und alle Admins bekommen eine Mitteilung.

**Stufen ändern:** Laufende Durchläufe behalten ihre Stufen. Beim Einschalten bekommen schon eingereichte Inhalte ihren Durchlauf in Blöcken, den Rest ergänzt der stündliche Cron; entscheiden lässt sich auch vorher. Beim Abschalten enden alle offenen Durchläufe, die Inhalte bleiben eingereicht und brauchen wieder eine Freigabe. Beides steht mit alten und neuen Stufen im Audit-Log. Wird eine Rolle umbenannt, gilt der neue Name auch in laufenden Durchläufen; die Stufe einer gelöschten Rolle entscheiden Admins.

**Ausgenommen** bleiben die Vorgänge der Verwaltung aus der [Freigabepflicht](#freigabepflicht-seit-450). Links ersetzen und Rechtstexte stehen im Audit-Log. Ein geplanter Beitrag lässt sich im Kalender mit Veröffentlichungsrecht verschieben, weil sein Text schon freigegeben ist.

**Überfällig:** Wartet eine Stufe länger als die eingestellten Tage (Vorgabe 3, 0 = aus), löst der stündliche Cron den Alarm `content.approval_overdue` aus, siehe [MONITORING.md](../system-settings/MONITORING.md).

**Grenzen:** Editoren für Beiträge, Seiten und Übersetzungen öffnen nur Admins. Prüfende mit anderen Rollen entscheiden dort über die Seite „Freigaben und Aufgaben“, bei eigenen Inhaltstypen auch im Editor. Wer einen Inhalt vor dem Einschalten der Stufen bearbeitet hat, ohne ihn verfasst oder eingereicht zu haben, ist nicht bekannt und zählt nicht als beteiligt. „Privat“ gibt es mit Stufen nicht, denn die letzte Freigabe veröffentlicht für alle. Der Editor speichert stattdessen einen Entwurf und sagt es. Inhalte, die schon privat sind, bleiben es. Was ein Plugin direkt in die Datenbank schreibt, prüft niemand; an einem eingereichten Inhalt fällt es bei der nächsten Entscheidung auf. `PageManager::createPage()` legt mit Stufen statt einer veröffentlichten Seite einen Entwurf an, `updatePage()` lehnt den Status „Veröffentlicht“ ab.

### Listen, Dashboard, Menü

- Filter **„Zur Prüfung“** und Zähler in den Listen *Beiträge* und *Seiten* (`?status=pending`).
- Sammelaktion **„Veröffentlichen“**: veröffentlicht, was das Konto freigeben darf; eigene Entwürfe werden stattdessen eingereicht, eingereichte Inhalte ohne Recht bleiben unverändert. Die Meldung nennt beide Zahlen.
- Dashboard-Karte **„Ausstehende Prüfungen“**: Titel, Typ, Autor, Einreichungszeitpunkt: nur Inhalte, die das angemeldete Konto freigeben dürfte.
- Badges an *Beiträge* (`content_pending_posts`) und *Seiten* (`content_pending_pages`) nach derselben Regel. Seit 4.3.6 ohne Obergrenze (vorher höchstens 200 je Typ); Karte und Badges lesen die wartenden Inhalte einmal je Request, ab 200 wartenden Inhalten eines Typs zählt die Datenbank.
- Seit 4.5.0 zählen eingereichte Änderungen an veröffentlichten Inhalten in Filter, Zählern, Badges und Dashboard-Karte mit. Listen, *Übersetzungen* und Kalender kennzeichnen sie mit **„Änderung in Prüfung“**; bei Sprachfassungen nennt die Karte die Sprache.
- Redaktionskalender: eingereichte Inhalte mit „Geplantem Datum“ bleiben sichtbar und verschiebbar.

### Benachrichtigungen

| Schritt | Empfänger | Weg |
|---|---|---|
| Eingereicht | alle aktiven Konten, die den Inhaltstyp freigeben dürften: ohne Autor und einreichende Person | In-App-Hinweis + Mail (Mail-Warteschlange, Quelle `content_workflow`) |
| Freigegeben, Zurückgegeben | Autor und einreichende Person: ohne die handelnde Person | wie oben |
| Mit Freigabestufen: eingereicht oder nächste Stufe erreicht (4.5.1) | Konten, die diese Stufe entscheiden können | wie oben |
| Mit Freigabestufen: Neubeginn nach einer Änderung, Notfallfreigabe (4.5.1) | Autor und einreichende Person, dazu die Prüfenden der ersten Stufe beziehungsweise alle Admins | wie oben |

Die Mail enthält Titel, Kommentar und den Link in den Editor. Für eingereichte Änderungen (4.5.0) gilt dasselbe; wer an der Arbeitsfassung mitgearbeitet hat, bekommt keine Bitte um Prüfung, außer nur Beteiligte dürften veröffentlichen.

### Vorschau-Link

- „Vorschau-Link erstellen“ im Bereich *Freigabe* (nicht für bereits öffentliche Inhalte und den Papierkorb). Der Link `https://<site>/preview/<token>` wird **nur einmal** in der Erfolgsmeldung angezeigt, gespeichert wird lediglich der SHA-256-Hash.
- Gültig 7 Tage; „Alle widerrufen“ entfernt sofort alle Links des Inhalts. Abgelaufene Einträge räumt `cms_cron_daily` auf. Landet der Inhalt im Papierkorb, liefert der Link 404.
- Ausgabe über dieselben Theme-Vorlagen (`blog-single`, `page`) mit `X-Robots-Tag: noindex, nofollow`, `Cache-Control: private, no-store` und `Referrer-Policy: no-referrer`. Unbekannte, abgelaufene und widerrufene Tokens liefern dieselbe 404-Seite. Aufrufe zählen seit 4.4.0 nicht mehr in der Statistik.
- Für den eigenen Blick beim Schreiben reicht die [Live-Vorschau](POSTS.md#live-vorschau), ohne Speichern und ohne Link.

**Vorschau der Arbeitsfassung (4.5.0):** Im Hinweis „Arbeitsfassung“ öffnet **Vorschau** die gespeicherte Arbeitsfassung in einem neuen Fenster, **Vorschau-Link anlegen** erzeugt einen Link zum Weitergeben. Es gibt sie für Beiträge, Seiten, eigene Einträge und deren Sprachfassungen, jeweils in der Sprache des Links (`/en/preview/<token>`, `/fr/preview/<token>`). Es gelten dieselben Regeln wie oben; außerdem endet der Link, sobald die Arbeitsfassung veröffentlicht oder verworfen ist, und gilt auch für eine spätere nicht. Links aus dem Bereich *Freigabe* zeigen nie die Arbeitsfassung.

### Rechte und Update

Mit 4.1.0 werden `posts.publish` und `pages.publish` erstmals geprüft. Damit niemand ausgesperrt wird, vergibt die Laufzeitprüfung des Schemas einmalig `posts.publish` und `pages.publish` an *Redakteur* sowie `posts.publish` an *Autor*, nur dort, wo für die Rolle noch kein Eintrag gespeichert ist. Ein bewusst entzogenes Recht bleibt entzogen. Soll ein Autor nicht selbst veröffentlichen, wird ihm `posts.publish` unter *Rollen & Rechte* (`/admin/roles`) entzogen.

### Grenzen

- Import (*Inhalte & Daten*) übernimmt den Status der Datei unverändert, außer die Freigabepflicht gilt für das Konto; „Als Entwurf importieren“ verhindert veröffentlichte Importe.
- Ohne [Freigabepflicht](#freigabepflicht-seit-450) brauchen Änderungen an bereits veröffentlichten Inhalten keine Freigabe; seit 4.5.0 kannst du sie freiwillig prüfen lassen. Was sich geändert hat, zeigen die Revisionen.
- Downloads, Wissensdatenbank und Newsletter haben keinen Freigabe-Ablauf.

### Technik

| Baustein | Aufgabe |
|---|---|
| `CMS\Services\Content\ContentStatus` | Statuswerte, Bezeichnungen, Badges, „ist Veröffentlichung?“ |
| `CMS\Services\Content\ContentWorkflow` | `canPublish()`, `resolveSaveStatus()`, `submit()`, `approve()`, `returnToAuthor()`, `addComment()`, `history()`, `pendingItems()`, Vorschau-Links, `migrateCapabilities()` |
| `CMS\Services\Content\Drafts\ContentDraftService` | `submit()`, `approve()`, `returnToAuthor()`, `withdraw()` für Arbeitsfassungen (4.5.0) |
| `CMS\Services\Content\Approval\PublishGate` | Freigaberecht und Freigabepflicht (4.5.0): `isActive()`, `holdsBack()`, `heldIds()`, `holdsNew()` |
| `CMS\Services\Content\Approval\ApprovalStages` | Freigabestufen je Typ (4.5.1): `isActive()`, `of()`, `save()`, `warnings()` |
| `CMS\Services\Content\Approval\ApprovalRunService` | Durchläufe (4.5.1): `state()`, `approve()`, `returnToAuthor()`, `emergency()`, `publishApproved()`, `afterEdit()`; für Pakete `isApproved()`, `releaseRefusal()`, `forRelease()` |
| `CMS\Services\Content\Approval\ApprovalInbox` | „Zu prüfen“, „Von mir eingereicht“ und Zähler, seitenweise (4.5.1) |
| `CMS\Services\Content\Approval\ContentReviews` | Seite `/admin/content-reviews`: Adressen je Rolle, Ansicht eines Inhalts, Zähler ([REVIEWS.md](REVIEWS.md), 4.5.1) |
| `FeatureHooks\ContentWorkflowHooks` | Badges, Aufräumen der Vorschau-Links |
| Tabellen | `cms_content_workflow_events`, `cms_content_preview_links` ([DATABASE-SCHEMA.md](../../core/DATABASE-SCHEMA.md)) |
| Hooks | `cms_content_submitted`, `cms_content_approved`, `cms_content_returned`, `cms_content_withdrawn`; für Arbeitsfassungen `cms_content_draft_submitted`, `_approved`, `_returned`, `_withdrawn`; für Freigabestufen `cms_content_stage_approved`, `cms_content_approval_restarted` ([HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)) |

### Verwandte Dokumente

[POSTS.md](POSTS.md) · [PAGES.md](PAGES.md) · [SETTINGS.md](SETTINGS.md) · [Spezifikation 3a](../../../DOC_PLAN/v4/4.1-03-CONTENT-WORKFLOWS.md)
