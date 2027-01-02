# 365CMS Projektdokumentation | Core: Hook-Referenz

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable

## English (summary)

`CMS\Hooks` (`CMS/core/Hooks.php`) is a WordPress-like action/filter registry. Callbacks are stored per tag and priority (lower runs first). WordPress-style wrappers (`add_action`, `do_action`, `add_filter`, `apply_filters`) live in `CMS/includes/functions/wordpress-compat.php`. `before_footer` and `body_end` fire at most once per request. This document lists the hooks fired by the core, the admin, the member area, the shipped theme and bundled plugins as of 4.3.x, with their arguments. New in 4.2.0 are role lifecycle hooks, the complete `cms_community_*` event set, additional `user_role_changed` sources, retention and captcha filters, importer extension points, and isolated action callbacks via `doActionIsolated()`. Community lifecycle actions fire after commit and carry only IDs and status values, except that the `cms_community_spam_check` filter receives title and text. New in 4.3.0 are the operations hooks `cms_cron_callback_failed`, `cms_cron_hook_finished`, `cms_cron_run_finished`, `cms_backup_failed`, `cms_schema_update_failed`, `cms_schema_updated`, `cms_update_core_checked`, `cms_update_install_failed`, `cms_update_installed`, `cms_webhook_endpoint_enabled`, `cms_webhook_endpoint_deleted` (they feed the alerts, `Alerts\Sources\EventSources`), the second argument `$type` of `cms_backup_created`, the filter `cms_cli_commands` for plugin console commands, the alert hooks `cms_alert_raised` (after each delivered alert) and `cms_alert_resolved`, and the filter `cms_alert_types` for plugin alert types, the importer filter `cms_importer_step_seconds` (time budget of one WXR import step); `plugin_deactivated` and `plugin_deleted` now also resolve the plugin's open alerts. New in 4.3.1 is the action `cms_backup_database_restored` (after the database import of a restore, before the files archive). Since 4.3.2 `cms_backup_created` no longer fires for the rollback snapshot taken before a restore. Since 4.3.4 every consumer of `user_role_changed` (all sources including `'sso'`, constant `UserService::ROLE_SOURCE_SSO`), `cms_sso_user_provisioned` and `cms_sso_login` runs isolated (`doActionIsolated()`): a failing consumer is logged (`user.service` resp. `sso`), later consumers still run and the Entra sign-in is no longer aborted. The new action `cms_retention_register_rules` lets late-registered retention rules (community, comment IPs, mail, telemetry) appear for the admin page, the daily cron and `retention:run` alike. Since 4.3.2 `user_sessions_revoked` also reports the initiator `'cli'` (`user:mfa-reset --end-sessions`) and `cms_data_retention_days` knows the area `lock_files`. Since 4.3.4 `plugin_installed` is no longer fired (its only trigger was the removed ZIP upload). New in 4.3.5 are the filters `cms_post_sponsorship` (the "Anzeige" label of a post when it is read), `cms_sponsored_badge_html` (HTML of the label badge or notice) and `cms_link_rel_policy` (additional `rel` tokens per link in posts, pages and feed full text, restricted to the `rel` allowlist). The action `hub_deleted` (since 4.0.0, `int $id`, after a hub site was deleted permanently from the trash; since 4.1.3 the core uses it to remove the hub site's media usages) is listed under content hooks. New in 4.3.6 are the filters `cms_editorjs_content_styles` (print `editorjs-content.css` in the `<head>` even without rendered Editor.js content), `cms_search_scan_time_limit_ms` and `cms_search_scan_concurrency` (time limit and parallel slots of the site search when it scans the tables without a search index), `cms_kb_linking_version_ttl` (seconds the knowledge base state for auto-linking stays cached) and the actions `cms_cron_ran_as_root` and `cms_cron_ran_as_user` (cron run as root raises and a later run as another user resolves the alert `cron.as_root`); since 4.3.6 `dsgvo_delete_data` also fires when an account is deleted permanently under *Users*, exactly once per deletion.

## Deutsch

### API

| Methode | Zweck |
|---|---|
| `Hooks::addAction(string $tag, callable $cb, int $priority = 10)` | Action registrieren |
| `Hooks::doAction(string $tag, ...$args)` | Action auslösen |
| `Hooks::didAction(string $tag): int` | wie oft im aktuellen Request ausgelöst |
| `Hooks::hasAction(string $tag, ?callable $cb = null, ?int $priority = null)` | Registrierung prüfen |
| `Hooks::removeAction(string $tag, callable $cb, int $priority = 10)` | entfernen (gleiche Priorität angeben) |
| `Hooks::addFilter(string $tag, callable $cb, int $priority = 10)` | Filter registrieren |
| `Hooks::applyFilters(string $tag, mixed $value, ...$args): mixed` | Wert durch die Filterkette reichen |
| `Hooks::removeFilter(string $tag, callable $cb, int $priority = 10)` | entfernen |
| `Hooks::getCallbacks(string $tag, string $type = 'filter'): array` | registrierte Callbacks eines Tags in Ausführungsreihenfolge (`'filter'` oder `'action'`), z. B. für Filterketten, die jeden Schritt einzeln prüfen (seit 4.2.0) |
| `Hooks::doActionIsolated(string $tag, ?callable $onError, ...$args)` | Action auslösen, jeder Verbraucher einzeln abgesichert: eine Ausnahme geht an `$onError` und hindert die übrigen nicht; zählt für `didAction()` wie `doAction()` (seit 4.2.0) |

Verhalten: Callbacks werden je Tag nach Priorität sortiert und in Registrierungsreihenfolge ausgeführt; Filter geben den (veränderten) Wert zurück. Sortiert wird nur, wenn eine neue Priorität hinzukommt, nicht bei jedem Auslösen. Registriert ein Callback während eines Laufs weitere Callbacks für denselben Tag, laufen diese noch im selben Lauf, wenn ihre Priorität höher (Zahl größer) ist als die gerade laufende; Callbacks gleicher oder niedrigerer Priorität laufen erst beim nächsten Auslösen. Während eines Laufs entfernte Callbacks einer späteren Priorität laufen im selben Lauf nicht mehr (bis 4.3.5 liefen sie noch). Das gilt für `doAction()`, `doActionIsolated()` und `applyFilters()` (seit 4.3.6; vorher liefen während eines Laufs ergänzte Callbacks nie im selben Lauf). `doAction()` und `applyFilters()` fangen keine Ausnahmen ab (nur `doActionIsolated()`). Callbacks sollten selbst fehlertolerant sein.

### Lebenszyklus & Routing

| Hook | Typ | Argumente | Ausgelöst in |
|---|---|---|---|
| `plugin_loaded` | Action | `$slug` | `PluginManager::loadPlugins()` je Plugin |
| `plugins_loaded` | Action | – | nach dem Laden aller Plugins |
| `theme_loaded` | Action | `$themeSlug` | `ThemeManager` |
| `cms_init` | Action | – | Ende `Bootstrap::initializeCore()` |
| `cms_init_<modus>` | Action | – | `cms_init_web`, `cms_init_admin`, `cms_init_api`, `cms_init_cli` |
| `cms_before_route` | Action | – | `Bootstrap::run()` |
| `register_routes` | Action | `Router $router` | vor dem Dispatch: eigene Routen mit `$router->addRoute()` |
| `cms_after_route` | Action | – | nach dem Dispatch |
| `cms_public_form_persistent_token` (`Router::PUBLIC_FORM_TOKEN_FILTER`) | Filter | `$current (null), $routingUri, $method` | globaler CSRF-Guard für öffentliche POSTs: Rückgabe `['action' => …, 'token' => …]` meldet ein Formular mit sessiongebundenem Persistent-Token an (ab 3.4.15, z. B. Favoriten eines Themes; seit 4.3.6 der einzige Weg, der feste Sonderweg `phinit_toggle_favorite` ist entfernt) |
| `cms_csrf_exempt_public_routes` (`Router::CSRF_EXEMPT_ROUTES_FILTER`) | Filter | `$routes` (Liste von `['path' => string, 'verify' => callable(string $uri, string $method): bool]`) | seit 4.3.6: öffentliche Plugin-Route ohne `form_guard`-Token; gilt nur für den exakten Pfad und nur, wenn der Prüfer des Plugins genau `true` liefert (Ausnahmen im Prüfer zählen als nicht bestanden). Ersetzt den früheren Sonderweg für das M365-Lizenz-Plugin |
| `cms_content_request_context` | Filter | `$context, $uri` | Sprachkontext der Anfrage |
| `cms_content_supported_locales` | Filter | `$locales` | unterstützte Inhaltssprachen (Standard `de`, `en`) |

### Theme-Ausgabe

| Hook | Typ | Argumente | Hinweis |
|---|---|---|---|
| `template_name` | Filter | `$template` | Template-Namen umleiten |
| `before_render` / `after_render` | Action | `$template` | um jedes Template |
| `before_header` / `after_header` | Action | – | um `header.php` |
| `head` | Action | – | im `<head>` (Theme `header.php`, Mitgliederbereich, Feed-Einbettung `views/feeds/embed.php`): CSS, Meta, Skripte mit Nonce. Der Core hängt hier u. a. die CSP-Runtime (DOMPurify, Trusted Types), `editorjs-content.css`, Analytics, Verifizierungs-Meta und die Assets der Editor.js-Blöcke (Zeitleiste, Vorfallsanzeige, Download) an; ein Theme ohne diesen Aufruf verliert sie |
| `body_start` | Action | – | direkt nach `<body>` (Theme `header.php`, Mitgliederbereich, Feed-Einbettung), z. B. für Skip-Links oder `<noscript>`-Hinweise |
| `page_title` | Filter | `$siteTitle` | Dokumenttitel im Theme |
| `before_footer` / `after_footer` | Action | – | um `footer.php` (`before_footer` einmal je Request) |
| `body_end` | Action | – | vor `</body>` (einmal je Request; Theme `footer.php` bzw. `ThemeManager`, Mitgliederbereich, Admin, Feed-Einbettung): Skripte wie Consent-Banner, Web Vitals, PhotoSwipe |
| `content_render` | Filter | `$html, $type, $id` | gerenderter Seiten-/Beitragsinhalt (`Router::prepareRenderableContent()`) |
| `cms_editorjs_content_styles` | Filter | `bool $load` | seit 4.3.6: `editorjs-content.css` im `<head>` auch ohne gerenderten Editor.js-Inhalt ausgeben (`true`). Standard: nur wenn die Anfrage Editor.js-Inhalt rendert; danach gerenderter Inhalt bekommt Datei und kritische Regeln über `body_end` |
| `register_menu_locations` | Filter | `$locations` | Menüpositionen ergänzen |
| `site_favicon_default` | Filter | `$relativePath` | Standard-Favicon |
| `local_font_slugs` | Filter | `$slugs` | lokal ausgelieferte Schriften |
| `cms_prefetch_blocked_segments` | Filter | `list<string> $segments` | 4.4.0: weitere Pfadteile, die Browser nicht vorab laden dürfen (`Http\PrefetchRequest`); die eingebauten Sperren lassen sich nicht aufheben |
| `cms_csp_prepare` | Action | – | vor dem Senden der CSP: zusätzliche Quellen mit `Security::allowCspSources()` |
| `main_nav` | Action | `string $context` (`'desktop'` \| `'mobile'`) | Das ausgelieferte Theme ruft den Hook im Desktop- und im mobilen Menü auf. Verbraucher hängen passendes Theme-Markup an; keine Rückgabe. Eigene Themes müssen den Hook an beiden Ausgabestellen selbst auslösen. |

### Inhalte (Admin)

| Hook | Typ | Argumente |
|---|---|---|
| `cms_prepare_page_save_payload` | Filter | `$payload, $post, $id, $userId` |
| `cms_after_page_save` | Action | `$id, $payload, $post`; seit 4.4.6 beim Speichern im Editor einzeln abgesichert: Eine Ausnahme bricht die übrigen Callbacks nicht ab und macht das Speichern nicht ungeschehen, die Meldung nennt die gescheiterte Folgeaktion |
| `cms_after_page_copy_de_to_en` | Action | `$id, $payload, $userId` |
| `page_deleted` | Action | `$id` |
| `cms_prepare_post_save_payload` | Filter | `$payload, $post, $id, $userId` |
| `cms_after_post_save` | Action | `$id, $payload, $post`; seit 4.4.6 beim Speichern im Editor einzeln abgesichert: Eine Ausnahme bricht die übrigen Callbacks nicht ab und macht das Speichern nicht ungeschehen, die Meldung nennt die gescheiterte Folgeaktion |
| `cms_after_post_copy_de_to_en` | Action | `$id, $data, $userId` |
| `post_deleted` | Action | `$id` |
| `cms_prepare_hub_settings_payload` | Filter | `$settings, $post, $id` |
| `cms_prepare_hub_cards_payload` | Filter | `$cards, $post, $id` |
| `cms_after_hub_save` | Action | `$id, $settings, $cards, $post`; seit 4.5.1 auch nach Duplizieren und Import (dann `$post` leer) |
| `hub_deleted` | Action | `int $id`; seit 4.0.0: nach dem endgültigen Löschen einer Hub-Site aus dem Papierkorb (`HubSiteTrashProvider::DELETED_HOOK`); seit 4.1.3 entfernt der Core damit ihre Medienverwendungen (`MediaFeatureHooks`) |
| `cms_hub_templates_saved` | Action | –; seit 4.5.1: Vorlagen der Hub-Sites gespeichert oder gelöscht |
| `cms_after_site_table_save` | Action | `int $id`; seit 4.5.1: Tabelle angelegt, geändert, dupliziert oder importiert |
| `cms_site_table_deleted` | Action | `int $id`; seit 4.5.1: Tabelle gelöscht |
| `cms_menu_items_changed` | Action | `int $menuId`; seit 4.5.1: Punkte eines Menüs neu geschrieben oder mit dem Menü gelöscht. Ihre Zeilen haben danach neue IDs |
| `cms_landing_changed` | Action | –; seit 4.5.1: ein Baustein der Startseite angelegt, geändert oder gelöscht; je Schreibvorgang einmal |
| `cms_redirects_changed` | Action | `list<int> $ids`; seit 4.5.1: Weiterleitungen angelegt, geändert, umgeschaltet oder gelöscht, auch automatisch nach einer Slug-Änderung. Der CSV-Import meldet alle Regeln einmal am Ende. Nach einer Slug-Änderung kann die Aktion vor dem Commit feuern; wer die Regeln liest, tut das am Ende der Anfrage |
| `cms_after_term_save` | Action | `string $type` (`category`, `tag`), `int $id`; seit 4.5.1: Kategorie oder Schlagwort gespeichert, übersetzt oder importiert |
| `cms_term_deleted` | Action | `string $type` (`category`, `tag`), `int $id`; seit 4.5.1: Kategorie oder Schlagwort gelöscht |
| `cms_after_profile_save` | Action | `int $userId`; seit 4.5.1: Profil oder Sichtbarkeit des Profils gespeichert, Konto im Adminbereich geändert oder deaktiviert |
| `cms_content_submitted` | Action | `string $type, int $id, int $userId, string $comment`; Beitrag/Seite zur Prüfung eingereicht ([REVIEW.md](../admin/pages-posts/REVIEW.md)) |
| `cms_content_approved` | Action | `string $type, int $id, int $userId, string $comment`; eingereichter Inhalt freigegeben |
| `cms_reusable_block_saved` | Action | `int $blockId`; EditorJS Block Vorlage angelegt oder geändert ([BLOCK-TEMPLATES.md](../admin/pages-posts/BLOCK-TEMPLATES.md)) |
| `cms_reusable_block_deleted` | Action | `int $blockId`; Vorlage gelöscht |
| `cms_reusable_block_changed` | Action | `int $blockId, list<array{type,id}> $linked`; nach Änderung/Löschen, nachdem Cache geleert und die Speicher-Hooks der verknüpften Beiträge/Seiten ausgelöst wurden |
| `cms_content_expired` | Action | `string $type, int $id, string $action` (`draft`/`mark`); Inhalt abgelaufen (Cron stündlich) |
| `cms_content_review_due` | Action | `string $type, int $id`; Wiedervorlage fällig, einmal je Termin (Cron täglich) |
| `cms_content_returned` | Action | `string $type, int $id, int $userId, string $comment`; eingereichter Inhalt mit Begründung zurückgegeben |
| `cms_content_withdrawn` | Action | `string $type, int $id, int $userId, string $comment`; Einreichung zurückgezogen (seit 4.1.9; die Prüfenden werden benachrichtigt) |

### Lokalisierung, Hub-Sites, Tabellen

| Hook | Typ | Argumente |
|---|---|---|
| `cms_localized_<typ>_payload` | Filter | `$payload, $locale` (z. B. `cms_localized_page_payload`) |
| `cms_localized_content_payload` | Filter | `$settings, 'hub_settings', $locale, $context` |
| `cms_localized_hub_settings` | Filter | `$settings, $locale, $context` |
| `cms_localized_hub_cards` | Filter | `$cards, $locale, $context` |
| `cms_hub_template_profile` | Filter | `$profile, $templateKey, $locale, $table` |
| `site_table_interactive_config` | Filter | `$config, $settings, $rowCount` |

### Suche, SEO, Landingpage

| Hook | Typ | Argumente | Hinweis |
|---|---|---|---|
| `search_results` | Filter | `$results, $query, $limit[, $context]` | Plugin-Treffer für `/search` (`$context` = `type`, `locale`, `source`); optionales Feld `date` für die Sortierung |
| `search_register_indices` | Action | `SearchService $service` | eigene TNTSearch-Indizes |
| `cms_search_scan_time_limit_ms` | Filter | `int $ms` | seit 4.3.6: Zeitlimit einer Abfrage der Seitensuche, wenn sie ohne Suchindex die Tabelle durchsucht (Standard 1500, `0` = ohne Limit) |
| `cms_search_scan_concurrency` | Filter | `int $slots` | seit 4.3.6: höchstens so viele Tabellendurchläufe der Seitensuche gleichzeitig (Standard 2, `0` = unbegrenzt); weitere Anfragen warten bis zu 2 s auf einen Platz und bekommen danach für diese Quelle keine Treffer (Warnung im Log-Kanal `search`) |
| `cms_cookie_entries` | Filter | `list<array> $entries, string $locale, string $state` | 4.5.2: eigene Cookies auf der Seite „Cookies und Dienste“ melden. Eintrag: `name` (Pflicht), `purpose`, `provider`, `duration`, `required` (bool, Vorgabe `true`), `storage` (`cookie`, `local`, `session`), `category` (Slug bei freiwilligen). Texte werden maskiert, falsche Typen verworfen; die Einträge des CMS bleiben unverändert |
| `cms_sitemap_entries` | Filter | `[]` | zusätzliche Sitemap-URLs (Plugin-Seiten) |
| `landing_page_plugins` | Filter | `[]` | Landingpage-Bausteine (`name`, `description`, `version`, `targets`) |
| `cms_post_sponsorship` | Filter | `?array $sponsorship, array\|object $row` | seit 4.3.5: Kennzeichnung „Anzeige“ eines Beitrags beim Lesen (`null` = nicht gekennzeichnet). Die Rückgabe wird normalisiert; Badge, Linkregel, JSON-LD, RSS und `news.xml` folgen ihr ([POSTS.md](../admin/pages-posts/POSTS.md#kennzeichnung-anzeige)) |
| `cms_sponsored_badge_html` | Filter | `string $html, array $sponsorship, array\|object $post, string $context, string $locale` | seit 4.3.5: HTML des Badges bzw. Hinweiskastens (`$context` = `list`, `card`, `single`, `compact`, `notice` …) aus `cms_post_sponsored_badge()` |
| `cms_custom_fields_html` | Filter | `string $html, array $values, array\|object $content, string $locale` | seit 4.4.0: Liste der eigenen Felder aus `cms_custom_fields_html()`; Rückgabe ist HTML und muss escaped sein ([CUSTOM-FIELDS.md](../admin/pages-posts/CUSTOM-FIELDS.md)) |
| `cms_content_access_decision` | Filter | `AccessDecision $decision, array\|object $row, string $type` | seit 4.6.1: Leserecht an einem Inhalt mit Zugriffsregel verschärfen. Rückgabe ist ein Urteil oder `teaser`, `login`, `denied`; ein lockereres Ergebnis zählt nicht, ein Fehler sperrt. Mit einem Empfänger lassen Textsuche und Listen Inhalte mit Regel weg ([CONTENT-ACCESS.md](CONTENT-ACCESS.md#filter)) |
| `cms_membership_terms` | Filter | `list<MembershipTerm> $terms, int $userId` | seit 4.6.2: Mitgliedschaften eines Kontos ergänzen oder entfernen, für Zugriffsregeln und Downloads. Limits lesen das Abo direkt und folgen dem Filter nicht. Einträge, die kein `CMS\Services\Access\MembershipTerm` sind, fallen weg; läuft einmal je Konto und Anfrage ([CONTENT-ACCESS.md](CONTENT-ACCESS.md#mitgliedschaft)) |
| `cms_content_field_groups` | Filter | `array $groups, string $type` | seit 4.6.1: ordnet Formularfelder eines Plugins einer Feldgruppe der [Bereichsregeln](../admin/users-groups/RBAC.md#feldschutz-beim-speichern) zu, als `Feldname => Gruppe`, zum Beispiel `['mein_untertitel' => 'excerpt']`. `$type` ist `post`, `page` oder der Schlüssel des eigenen Inhaltstyps. Gruppen: `title`, `slug`, `text`, `excerpt`, `image`, `seo`, `category`, `tags`, `template`, `byline`, `sponsored`, `dates`, `custom` und `custom:<Kürzel der Feldgruppe>`. Felder des Kerns lassen sich nicht umordnen. Ein Feld ohne Gruppe erreicht `cms_prepare_*_save_payload` und `cms_after_*_save` nicht, wenn die Rolle nur bestimmte Felder schreiben darf |
| `cms_link_rel_policy` | Filter | `list<string> $add, string $href, string $rel, LinkContext $context, bool $external` | seit 4.3.5: zusätzliche `rel`-Tokens je Link beim Ausgeben von Beiträgen, Seiten und Feed-Volltext. Nur Werte der `rel`-Allowlist werden übernommen, vorhandene lassen sich nicht entfernen |

### Eigene Inhaltstypen (seit 4.4.0)

| Hook | Typ | Argumente | Hinweis |
|---|---|---|---|
| `cms_register_workflow_types` | Action | keine | einmal je Request beim ersten Zugriff auf den Freigabe-Ablauf; weitere Typen mit `ContentWorkflow::registerType()` anmelden |
| `cms_prepare_content_entry_save_payload` | Filter | `array $values, string $type, array $post, int $id, int $userId` | Werte eines Eintrags vor dem Schreiben |
| `cms_after_content_entry_save` | Action | `int $id, array $values, array $post` | nach dem Speichern, auch durch Import, Freigabe, Papierkorb und Wiederherstellen (dann `$post` leer) |
| `content_entry_deleted` | Action | `int $id` | Eintrag endgültig gelöscht |
| `cms_content_type_saved`, `cms_content_type_deleted` | Action | `string $key, int $id` | Definition gespeichert bzw. gelöscht |
| `cms_after_translation_save` | Action | `string $type, int $id, string $locale` | Sprachfassung gespeichert, importiert oder gelöscht (`$type`: `post`, `page`, `content_entry`); Deutsch und Englisch melden weiter die Speicher-Hooks ihres Inhalts, Englisch hier nur bei SEO-Angaben |
| `cms_accessibility_checked` | Action | `string $type, int $id, string $locale, array $result` | Seit 4.5.4: Eine Sprachfassung ist auf Barrieren geprüft und das Ergebnis gespeichert (nach dem Speichern und im Durchgang, nicht bei der Prüfung im Editor und nicht, wenn sich nichts geändert hat). `$type`: `post`, `page`, `content_entry`, `reusable_block`, `kb_entry`, `download`. `$result`: `status` (`published` = öffentlich), `errors`, `hints` (beide einschließlich ausgeblendeter Funde), `unchecked` (nicht geprüfte Blöcke), `truncated`, `findings` (je Fund `rule`, `severity`, `label`, `help`, `locale`, `field`, `fingerprint`, `block_index`, `block_id`, `excerpt`) |
| `cms_ai_crawlers` | Filter | `array<string, array{operator: string, kind: string, note: string}> $crawlers` | KI-Crawler für *SEO → Sitemap & robots.txt*; Schlüssel ist der Name in der `robots.txt`, `kind` ist `training`, `search` oder `user` |
| `cms_translation_providers` | Filter | `list<TranslationProviderInterface> $providers` | Übersetzungsdienste; eigene Anbieter anhängen. Schlüssel, Zustimmung und Monatslimit verwaltet das CMS |
| `cms_translation_block_fields` | Filter | `array<string, list<string>> $fields` | übersetzbare Felder je Editor-Block, z. B. `'meinBlock' => ['title=', 'items.*.text']`; `=` am Ende steht für reinen Text |
| `cms_entry_schema` (`SEO\EntrySchema::FILTER`) | Filter | `array $data, string $typeKey, array $entry, string $locale` | 4.4.2: strukturierte Daten eines Eintrags aus eigenen Feldern, vor der Ausgabe als JSON-LD |
| `cms_link_is_reachable` (`Links\InternalLinkResolver::FILTER`) | Filter | `bool\|string $reachable (false), string $path, string $locale` | 4.4.0: `true` = ein Plugin liefert diese eigene Adresse aus, der Broken Link Checker meldet sie nicht. Seit 4.5.1 auch ein Text: Das Plugin kennt die Adresse und liefert sie nicht aus; der Text steht als Grund beim defekten Link. Wird mit dem vollen Pfad (Sprache leer) und danach mit dem Pfad ohne Sprachkürzel aufgerufen |
| `cms_menu_localized_target` | Filter | `string $target, string $path, string $locale` | Ziel eines internen Menülinks in einer anderen Sprache als Deutsch; `''` = keine Fassung, das deutsche Ziel bleibt. Plugins geben hier den Pfad ihrer eigenen Seite in der Sprache zurück |

### Plugins, Admin, Benutzer, Abos

| Hook | Typ | Argumente |
|---|---|---|
| `cms_admin_menu` | Action | keine (Menüs mit `add_menu_page()`/`add_submenu_page()` registrieren) |
| `cms_admin_commands` (`AdminMenu\CommandCatalog::FILTER`) | Filter | `array $commands (leer), array $context` (`user_id`, `locale`); seit 4.5.0: weitere Einträge der Befehlspalette (Strg+K). Je Eintrag `id` (Kleinbuchstaben, Ziffern, `. _ : -`), `label`, `url` und optional `group` (`actions` oder `pages`), `hint`, `icon` (Tabler-Name), `keywords`. Nur Adressen der eigenen Website, die das Konto öffnen darf; der Rest entfällt ([ADMIN-MENU.md](../admin/ADMIN-MENU.md#13-befehlspalette)) |
| `cms_admin_list_columns` (`AdminLists\ListRegistry::COLUMNS_FILTER`) | Filter | `array $columns (leer), string $list` (`posts`, `pages`, `users`, `comments`, `orders`, `invoices`, `content-entries:<typ>`); seit 4.5.4: wählbare Spalten für Admin-Listen, höchstens 20 je Liste. Je Spalte `label` und `values` (`fn(array $ids): array<int, string>`, ein Aufruf je Seite); Ausgabe als Text, ab Werk nicht sichtbar ([LIST-VIEWS.md](../admin/LIST-VIEWS.md#spalten-aus-plugins)) |
| `cms_plugin_admin_page_fallback` (`AdminRouter::PLUGIN_ADMIN_FALLBACK_FILTER`) | Filter | `null, $plugin, $page`; Rückgabe `['title' => …, 'callback' => callable]` für eine Plugin-Adminseite ohne Menüeintrag (seit 4.3.6, ersetzt die festen Fallbacks der M365-Plugins) |
| `cms_admin_menu_preferred_parents` | Filter | `$parents` (Menü-Slug ⇒ [Profil ⇒ Gruppen-ID]); **ohne Wirkung** seit „Aktive Plugins“ (nur Kompatibilität), ergänzt `cms_admin_menu_set_preferred_parent()` ([ADMIN-MENU.md](../admin/ADMIN-MENU.md#4-plugin-menüs-im-abschnitt-aktive-plugins)) |
| `admin_head` / `admin_body_end` | Action | keine (Admin-Layout) |
| `plugin_activated`, `plugin_deactivated`, `plugin_before_delete`, `plugin_deleted` | Action | `$slug`; seit 4.3.0 entwarnen `plugin_deactivated` und `plugin_deleted` die offenen Alarme der Quelle `plugin:<slug>`. Die automatische Deaktivierung beim Laden (Startdatei fehlt, Ladefehler) feuert `plugin_deactivated` nicht; die Alarme entwarnt der Core dort selbst (seit 4.3.2) |
| `cms_admin_oversized_post_message` | Filter | `string $message, int $limitBytes, string $path`; seit 4.4.6, Meldung in der Verwaltung, wenn eine Anfrage `post_max_size` überschreitet (reiner Text) |
| `cms_modules_updated` | Action | `array<string, bool> $effective`; seit 4.4.6, nach dem Speichern der Modulschalter (`CoreModuleService::updateModuleStates()`); der Core verwirft dabei die gespeicherten Sitemaps |
| `plugin_installed` | Action | – (wird seit 4.3.4 nicht mehr ausgelöst: der einzige Auslöser war der ungenutzte ZIP-Upload `PluginManager::installPlugin(array)`; der Marketplace löst ihn nie aus) |
| `user_registered` | Action | `$userId` |
| `user_email_verified` | Action | `$userId` (Adresse per Link aus `/cms-verify-email` bestätigt; seit 4.0.0) |
| `user_email_change_requested` | Action | `$userId, $newEmail, $initiator` (`'member'`/`'admin'`; Bestätigungslink an die neue Adresse verschickt, nicht wenn die Adresse einem anderen Konto gehört; seit 4.0.0) |
| `user_email_changed` | Action | `$userId, $previousEmail, $newEmail` (nach Bestätigung über `/cms-confirm-email-change` oder Admin-Änderung ohne Bestätigung; seit 4.0.0) |
| `guest_orders_assigned` | Action | `$userId, $count` (Gastbestellungen der bestätigten Adresse dem Konto zugeordnet; seit 4.0.0) |
| `user_sessions_revoked` | Action | `$userId, $initiator` (`'member'`/`'admin'`, seit 4.3.2 auch `'cli'` aus `user:mfa-reset --end-sessions`; alle Sitzungen und API-Tokens beendet, `Auth::revokeAllSessions()`; seit 4.0.0) |
| `cms_password_changed` | Action | `$userId, $source` (`'register'`, `'member'`, `'admin_create'`, `'admin_update'`, `'reset'`; nach jedem gespeicherten Passwort, `PasswordPolicyService::recordChange()`) |
| `cms_sso_login` | Action | `$userId, $provider` (`'entra'`), `$claims` (`tid`, `oid`, `name`, `email`, `roles`, `groups`, `amr`; nie Tokens); nach jeder SSO-Anmeldung mit fertiger Sitzung. Seit 4.3.4 läuft jeder Verbraucher einzeln abgesichert: ein Fehler wird auf Kanal `sso` protokolliert und ersetzt die Weiterleitung nicht durch die Fehlerseite |
| `cms_sso_user_provisioned` | Action | `$userId, $provider, $claims`; Konto bei der ersten SSO-Anmeldung angelegt, vor dem Abschluss der Sitzung. Seit 4.3.4 läuft jeder Verbraucher einzeln abgesichert (Fehler auf Kanal `sso`); ein fehlerhaftes Plugin bricht die erste Anmeldung nicht mehr ab |
| `user_role_changed` | Action | `int $userId, string $fromRole, string $toRole, string $source` | Nach jedem gespeicherten Rollenwechsel eines bestehenden Kontos, nie bei unveränderter Rolle (Vergleich ohne Groß-/Kleinschreibung), nicht bei neuen Konten. `$source`: `'sso'` = Rollen-Mapping der Entra-Anmeldung (`EntraSsoService`; seit 4.1.0, Konstante `UserService::ROLE_SOURCE_SSO` seit 4.3.4), `'admin_update'` = *Benutzer bearbeiten* (`UserService::updateUser()`), `'admin_bulk'` = Sammelaktion `change_role` (`UserService::bulkAction()`), `'role_renamed'` bzw. `'role_deleted'` = Rolle umbenennen bzw. löschen (`RolesModule`). Bei Rollenoperationen wird jede betroffene Konto-ID nach dem Commit einzeln gemeldet; läuft `RolesModule` ausnahmsweise in einer bereits geöffneten äußeren Transaktion, liegt der Hook bis zu deren Commit an. `$toRole` ist der neue Slug bzw. die wirksame Ersatzrolle. Die vier Quellen außer `'sso'` gelten seit 4.2.0; alle Werte sind Konstanten `UserService::ROLE_SOURCE_*`. Alle Quellen melden über `UserService::announceRoleChange()`. Jeder Verbraucher läuft einzeln abgesichert (`Hooks::doActionIsolated()`, seit 4.3.4, alle Quellen einschließlich `'sso'`): ein Fehler wird auf `user.service` protokolliert (`user_id`, `source`), ändert die gespeicherte Änderung nicht und hält spätere Verbraucher nicht auf; die Entra-Anmeldung wird dadurch nicht mehr abgebrochen. Seit 4.3.4 gilt auch für `'sso'`: keine Meldung, wenn sich nur die Schreibweise der Rolle ändert. |
| `cms_community_retention_days` | Filter | `array<string,int> $days` | Ändert die Fristen für `ip_hash`, `read_states`, `orphan_uploads`, `drafts`, `reports`, `moderation_log`, `warnings`, `bans` und `revisions` (4.2.0). `0` = nie; andere Werte werden auf 7 bis 3650 Tage begrenzt. `orphan_uploads` ist nur `0` oder `1` (feste Bereinigung nach 24 Stunden). Rückgabe: das (vollständige oder teilweise) Array. Fehlende bzw. nicht numerische Schlüssel behalten den Standard; die Regeln wirken auch bei abgeschaltetem Modul. Die Community hört außerdem auf `dsgvo_export_data`, `dsgvo_delete_data`, `cms_user_deleted` (idempotent) und `cms_member_export_data` (Schlüssel `community`) |
| `cms_captcha_providers` | Filter | `array<string,CaptchaProvider> $providers` | Ergänzt oder ersetzt die lokalen Verfahren `pow`, `image` und `math` des Core-Dienstes `Security\CaptchaService` (4.2.0). Jeder Array-Wert muss ein Objekt `CaptchaProvider` mit einer von `id()` gelieferten Kennung nach `[a-z][a-z0-9_]{0,19}` sein; die ursprünglichen Array-Schlüssel sind unerheblich, die Ausgabe wird unter `id()` neu indiziert. Ungültige Einträge entfallen und `math` bleibt immer erhalten. Ein nicht verfügbares Verfahren oder eines mit `requiresConsent() === true` wird nicht ausgewählt; `effectiveId()` fällt auf `math` zurück. Bei einer Filterausnahme gelten die Standardverfahren. |
| `cms_forms_captcha_provider` | Filter | `string $provider, string $formKey` | Je Formular der Antispam-Stufe „hoch“ das Verfahren wählen (4.2.0). Standard ist `pow`; zulässig ist jede über `cms_captcha_providers` bekannte Kennung. Leere oder nicht-textuelle Rückgaben lassen `pow` stehen; unbekannte, nicht verfügbare oder einwilligungspflichtige Verfahren fallen im Captcha-Dienst auf `math` zurück. Die Aufgabe ist an `forms.<formKey>` gebunden. |
| `cms_community_captcha_required` | Filter | `bool $required, int $userId, string $action` | Entscheidet, ob ein Mitglied für `create_topic` oder `reply` ein Captcha lösen muss (4.2.0). Der Filter läuft nach der Einstellung `captcha_mode` und darf nur verschärfen: ausschließlich die strikte Rückgabe `true` setzt `$required` auf `true`; `false` oder andere Werte ändern nichts. Im Fehlerfall bleibt die bisherige Entscheidung bestehen. Gäste (`userId < 1`) und andere Aktionsnamen verlassen den Dienst vorher mit `false`; gültige Moderationskonten können das Basisergebnis erleichtern, der Filter wird aber trotzdem aufgerufen. |
| `cms_role_renamed` | Action | `string $oldSlug, string $newSlug` | Einmal nach erfolgreichem Commit von `RolesModule::updateRole()`, nur bei tatsächlich geänderter, nicht-systemischer Rollenkennung (4.2.0). Läuft die Methode in einer bestehenden äußeren Transaktion, erfolgt die Meldung direkt danach, aber erst vor deren Commit. Reihenfolge: zuerst `user_role_changed` je betroffenem Konto, danach dieser Rollen-Hook. Jeder Verbraucher läuft einzeln abgesichert (`Hooks::doActionIsolated()`, seit 4.2.2): ein Verbraucherfehler wird geloggt (Kanal `admin.roles`), ändert den Erfolg nicht und hält spätere Verbraucher nicht auf. `FeatureHooks\CommunityHooks` schreibt Community-Rechte vom alten auf den neuen Slug um, auch bei abgeschaltetem Modul. |
| `cms_role_deleted` | Action | `string $slug, string $fallbackSlug` | Einmal nach erfolgreichem Commit von `RolesModule::deleteRole()` (4.2.0); auch hier liegt die Meldung bei einer äußeren Transaktion vor deren Commit. Zuerst meldet `user_role_changed` jedes umgehängte Konto, anschließend dieser Hook. `$fallbackSlug` ist die wirksame Ersatzrolle (`member`, falls die angeforderte ungültig oder nicht vorhanden ist). Verbraucherfehler werden je Verbraucher geloggt und halten spätere Verbraucher nicht auf (seit 4.2.2); `FeatureHooks\CommunityHooks` entfernt Rechtezeilen des gelöschten Slugs. |
| `cms_mfa_enforcement_required` | Filter | `$required` (bool), `$user`; kann den MFA-Zwang für ein Konto zusätzlich einschalten, für eine gewählte Rolle nicht aufheben |
| `cms_password_policy` | Filter | `$policy` (`min_length`, `require_uppercase`/`_lowercase`/`_digit`/`_special`, `max_age_days`, `history`); Ergebnis kann die Einstellungen nur verschärfen, nie abschwächen |
| `subscription_assigned` | Action | `$userId, $planId` |
| `dsgvo_export_data` | Action | `$userId, $email` (Auskunft abgeschlossen) |
| `dsgvo_delete_data` | Action | `$userId, $email` (unmittelbar vor der endgültigen Kontolöschung: Plugins löschen hier ihre Daten). Ausgelöst vom ausgeführten Löschantrag und seit 4.3.6 auch vom endgültigen Löschen unter *Benutzer* (`UserService::deleteUser($id, true)`), je Löschung genau einmal. `$email` ist nur die bestätigte Adresse (`EmailVerificationService::matchableEmail()`), sonst leer |
| `performance_cache_purged` | Action | `'all', $report` |
| `performance_cdn_purge_requested` | Action | `$payload` (CDN-Purge durch Plugin) |
| `cms_data_retention_days` | Filter | `$days`: Tage je Bereich (`page_views`, `core_web_vitals`, `not_found_logs`, `log_files`, `lock_files` (seit 4.3.2), `activity_log`, `audit_log`, `security_log`, `alert_state`, `view_as_sessions` (seit 4.5.4)); 0 = nicht löschen, sonst mindestens 7 Tage (Protokolle 90), höchstens 3650 (`DataRetentionService::getRetentionDays()`) |
| `cms_retention_register_rules` | Action | – | Seit 4.3.4 (`DataRetentionService::REGISTER_ACTION`): einmal je Prozess vor dem ersten Lesen oder Ausführen der Löschfristen (Übersicht, Trockenlauf, täglicher Lauf, `retention:run` auf der Konsole). Verbraucher melden hier ihre Regeln mit `DataRetentionService::registerRule()` an; gleiche Schlüssel ersetzen sich. Jeder Verbraucher läuft einzeln abgesichert, Fehler im Log-Kanal `retention`. Der Core meldet so Community, Kommentar-IPs, Mail und Feature-Telemetrie an (zusätzlich weiter an `cms_init_admin` und `cms_cron_daily`); seit 4.3.6 auch Newsletter, Downloads und Papierkorb, die ihre Regeln vorher bei jedem Seitenaufruf an `cms_init` anmeldeten |
| `cms_mail_retention_days` | Filter | `array{mail_queue:int, mail_log:int} $days` | Löschfristen der Mail-Warteschlange (Standard 30 Tage) und des Mail-Protokolls (Standard 90 Tage) für `MailRetention`; 0 = nicht löschen, sonst 7 bis 3650 Tage |
| `cms_feature_usage_retention_days` | Filter | `int $days` | Löschfrist der Nutzungsstatistik (`FeatureUsageService`, Standard 180 Tage); 0 = nie, sonst 7 bis 3650 Tage |
| `cms_view_as_started` | Action | `int $viewId, int $adminId, int $targetId`; seit 4.5.4: Ein Admin hat „Als Benutzer ansehen“ gestartet. Läuft noch mit seinem Konto, nach dem Eintrag in `view_as_sessions`. Ein Fehler im Plugin ändert nichts am Start |
| `cms_view_as_ended` | Action | `int $viewId, int $adminId, int $targetId, string $reason`; seit 4.5.4: Die Ansicht ist vorbei. `$reason` ist `ended` (Knopf), `expired` (15 Minuten), `replaced` (neue Ansicht desselben Admins), `disabled`, `rights`, `target` (Konto gesperrt, gelöscht oder mit neuen Rechten) oder `session` (Abmeldung oder beendete Sitzung). Endet die Anfrage vor dem Laden der Plugins, kommt der Hook bei der nächsten. Schließt erst der tägliche Cron eine verlassene Ansicht, kommt er nicht |
| `cms_view_as_safe_routes` | Filter | `list<string> $routes`; seit 4.5.4: Seiten eines Plugins, die in der Ansicht offen sein dürfen, als Muster wie bei `addRoute()` (`/stellen/:slug`) oder unter `/member/plugin/…`. Ohne Meldung sind sie gesperrt. Nur Seiten melden, die nichts ändern und keine privaten Daten zeigen. Kein Eintrag öffnet `/admin`, `/api`, Anmeldung, Exporte oder Bestellungen |
| `theme_customizer_save` | Action | `$themeSlug, $tab, $sections, $context` |
| `cms_register_content_type_providers` (`ContentTypeRegistry::REGISTER_ACTION`) | Action | `ContentTypeRegistry $registry`: Inhaltstyp-Provider für Papierkorb, Export/Import und Suchindex anmelden; einmal beim ersten Zugriff auf die Registry ausgelöst ([CONTENT-TYPE-PROVIDERS.md](CONTENT-TYPE-PROVIDERS.md)) |

### Member-Bereich

| Hook | Typ | Argumente |
|---|---|---|
| `member_head` | Action | `$pageKey, $user`: der Newsletter lädt hier `css/member-newsletter.css` für `dashboard` und `plugin_newsletter` |
| `body_start` | Action | –; wie im Theme direkt nach `<body>` (`member/partials/header.php`) |
| `member_body_end` | Action | `$pageKey` |
| `member_menu_items` | Filter | `$items`: Einträge dürfen `priority` und `parent_slug` tragen; das Ergebnis wird nach Kategorie (`core`, `content`, `account`, `plugins`, `admin`) und Priorität sortiert, Unterpunkte stehen in `children` |
| `member_dashboard_widgets` | Filter | `$widgets, $user, $settings`: Einträge dürfen `html` (fertig escaptes Markup, unverändert ausgegeben) und `anchor` (`[a-z0-9_-]`) tragen |
| `member_dashboard_init` | Action | `PluginDashboardRegistry $registry` |
| `member_plugin_section_head` | Action | `$section, $user, $params` |
| `cms_member_notification_created` | Action | `int $id, int $userId, string $type`: nach dem Anlegen durch `NotificationService::create()` |

**`PluginDashboardRegistry::register()`:**

- `dashboard_widget.render_callback` (`fn(object $user, array $context): string`, Kontext `slug`, `plugin`, `action_url`, `csrf_field`, `return_to`, `anchor`) liefert fertig escaptes Markup statt der Zählerkachel; `getDashboardWidgets()` setzt dann `html` und `anchor`. Wirft der Callback oder liefert er `''`, erscheint die Kachel. `dashboard_widget.anchor` (string) ist die HTML-id.
- `dashboard_widget.view_as_safe` (bool, seit 4.5.4): `true` zeigt die Kachel auch in „Als Benutzer ansehen“. Ohne die Angabe fehlt sie dort. Dasselbe gilt für Einträge aus `member_dashboard_widgets` (Schlüssel `view_as_safe`). Nur setzen, wenn die Kachel nichts Privates zeigt.
- `post_callback(object $user, array $params)` läuft vor jeder Ausgabe und gibt `['type', 'message', 'redirect'?, 'payload'?]` oder einen lokalen Pfad zurück; der Core setzt daraus eine Flash-Meldung und leitet mit 303 weiter (Post/Redirect/Get). Ausgaben ohne Rückgabewert werden einmal im Rahmen angezeigt.
- `csrf`: Standard `'core'` (Token-Aktion `member_plugin_<slug>`, ein Token je Bereich und Seitenaufruf); `'plugin'` nur ausdrücklich, mit Hinweis im Debug-Log.
- Routenparameter `:action`/`:id` kommen als `$params` an `render_callback` und `post_callback`, nicht mehr über `$_GET`.

**Theme-Vorlagen:**

| Datei im Theme | Ersetzt | Variablen |
|---|---|---|
| `member/widgets/newsletter.php` | `views/member/widgets/newsletter.php` | `$status` (aus `NewsletterMemberService::statusFor()`), `$csrfField`, `$actionUrl`, `$segments`, `$locales`, `$consentText`, `$notice`, `$returnTo` |
| `newsletter/page.php`, `newsletter/action.php`, `newsletter/issue.php` | `views/newsletter/…` | `$newsletter` mit `locale`, `title` und den Werten der Seite; seit 4.5.1 auch `layout`, `structure`, `class` |
| `member/partials/plugin-not-found.php` | `member/partials/plugin-not-found.php` | `$pluginErrorStatus` (403/404) |
| `auth/showcase.php` | `views/auth/partials/showcase.php` | `$showcase` (aus `CmsAuthPageService::getShowcase()`, Rohwerte), `$pageType` (`login`/`register`), `$showcaseMode` (`cms`/`legacy`); im Modus `cms` lädt die Loginseite kein Theme-CSS, Stile daher als `<style nonce>` mitliefern |
| `login.php`, `register.php` (Modus `legacy`) | – | zusätzlich `$showcase` |

`theme.json` kann unter `login_page.colors` Farben (`#rrggbb`) für die Core-Loginseite vorschlagen (Schlüssel wie `CmsAuthPageService::COLOR_SETTING_KEYS`); übernommen werden sie nur per Schaltfläche unter `/admin/cms-loginpage`.

### Formulare, Downloads, Knowledgebase, Newsletter, Medien

| Hook | Typ | Argumente | Hinweis |
|---|---|---|---|
| `cms_form_submitted` | Action | `int $submissionId`, `array $form`, `array $data` | nach dem Speichern eines Formulareingangs (`FormFrontendController`); Fehler in Callbacks werden protokolliert und brechen die Absendung nicht ab |
| `cms_form_case_received` | Action | `int $submissionId`, `string $type` (`withdrawal`, `cancellation`), `array $case` (`reference`, `match`, `order_id`, `order_number`, `subscription_id`, `plan`) | Widerruf oder Kündigung ist eingegangen und gespeichert; Bestellung und Abo bleiben unverändert. Seit 4.4.0 |
| `contact_submitted` | Action | `int $submissionId`, `int $formId`, `array $meta` | Kompatibilität zum früheren Plugin cms-contact; neue Erweiterungen nutzen `cms_form_submitted` |
| `cms_after_download_save` | Action | `int $id`, `array $item` | nach dem Speichern eines Downloads |
| `cms_download_trashed` | Action | `int $id` | Download in den Papierkorb verschoben |
| `download_deleted` | Action | `int $id` | Download endgültig gelöscht (Name wie im früheren Plugin) |
| `cms_download_category_saved` | Action | `int $id` | nach dem Speichern einer Download-Kategorie, auch wenn sich nur ihr Bild geändert hat. Seit 4.5.3 |
| `cms_download_category_deleted` | Action | `int $id` | Download-Kategorie gelöscht. Seit 4.5.3 |
| `cms_download_source_connected` | Action | `int $sourceId`, `array $source` | Kategorie oder Projekt mit GitHub verbunden. `$source` ist die gespeicherte Verbindung (`id`, `category_id`, `name` als `besitzer/repository`, `branch`, `kind`, `sub_path`, `settings`, …). Seit 4.5.3 |
| `cms_download_source_synced` | Action | `int $sourceId`, `array $report` | nach jedem Lauf des Abgleichs, auch nach einem fehlgeschlagenen. `$report`: `run_id`, `result` (`success`, `partial`, `question` oder der Grund des Fehlers), `counts`, `details` (je Zeile `type` und die betroffene Datei). Seit 4.5.3 |
| `cms_download_source_entry_created` | Action | `int $downloadId`, `int $sourceId`, `array $context` (wie beim Filter `cms_download_source_entry_input`) | ein Eintrag ist aus GitHub entstanden, nach dem Commit und nach `cms_after_download_save`. Seit 4.5.3 |
| `cms_download_source_entry_archived` | Action | `int $downloadId`, `int $sourceId` | der Abgleich hat einen Download archiviert, weil sein Ziel bei GitHub fehlt. Seit 4.5.3 |
| `cms_download_source_entry_input` | Filter | `array $input`, `array $context` (`source_id`, `repository`, `branch`, `kind`, `path`, `url`, `version`) | Felder eines neuen Downloads aus GitHub vor der üblichen Prüfung: `title`, `slug`, `summary`, `license`, `tags`, `category_id`, je nach Verbindung der Zugriff. Kategorie und Status legt immer die Verbindung fest. Geänderte Werte zählen als eigene Änderung, der Abgleich überschreibt sie nicht. Seit 4.5.3 |
| `cms_download_page_changed` | Action | `bool $enabled`, `string $visibility` (`public`, `members`) | Schalter oder Sichtbarkeit der öffentlichen Download-Seite geändert. Der Core leert darauf Seiten-Cache, Feeds und Sitemaps und prüft eigene Links neu. Seit 4.5.2 |
| `cms_download_access` | Filter | `string $state`, `array $item`, `?object $user` | Zugriffsentscheidung; erlaubt sind nur `granted`, `login`, `role`, `membership` (sonst gilt der ursprüngliche Wert) |
| `cms_knowledgebase_entry_saved` | Action | `int $id` | Knowledgebase-Eintrag angelegt, gespeichert oder aus dem Papierkorb geholt |
| `cms_knowledgebase_entry_trashed` | Action | `int $id` | Knowledgebase-Eintrag in den Papierkorb gelegt |
| `cms_knowledgebase_entry_deleted` | Action | `int $id` | Knowledgebase-Eintrag endgültig gelöscht |
| `cms_kb_linking_version_ttl` | Filter | `int $seconds` | seit 4.3.6: Sekunden, die der Stand der Knowledgebase-Einträge für die Auto-Verlinkung im Cache liegt (Standard 60, `0` = bei jeder Anfrage neu bestimmen). Schreibwege des Repositorys verwerfen ihn sofort |
| `cms_newsletter_subscribed` | Action | `int $subscriberId` | Newsletter-Abonnent aktiv (bestätigt, angelegt oder reaktiviert) |
| `cms_newsletter_unsubscribed` | Action | `int $subscriberId` | Abonnent abgemeldet |
| `cms_newsletter_subscriber_deleted` | Action | `int $subscriberId` | Abonnent endgültig gelöscht |
| `cms_newsletter_campaign_started` | Action | `int $campaignId` | Kampagnenversand gestartet |
| `cms_newsletter_campaign_sent` | Action | `int $campaignId` | alle Mails einer Kampagne verarbeitet |
| `cms_newsletter_digest_posts` | Filter | `array $posts`, `array $config` | Seit 4.5.1: Beiträge einer Kampagne aus Beiträgen, in der Vorschau, beim Anlegen und beim Aktualisieren. Je Beitrag u. a. `id`, `title`, `url`, `excerpt`, `image`, `image_alt`, `date`, `category`, `views`, `locale`; ohne Titel oder Webadresse fällt ein Eintrag weg. Die Sichtbarkeit ist schon geprüft; wer Beiträge hinzufügt, prüft sie selbst |
| `cms_newsletter_digest_html` | Filter | `string $html`, `array $posts`, `array $config` | Seit 4.5.1: HTML der Beitragsliste vor der Bereinigung (Profil `default`, keine Stile); die Textfassung ändert er nicht |
| `cms_newsletter_layouts` | Filter | `array $layouts` | Seit 4.5.1: Layouts für Seiten und Mails des Newsletters, Schlüssel => `label`, `description`, `structure` (`klar`, `magazin`, `kompakt`, `brief`, `kontrast`), `css` (lokaler Pfad), `mail` (Breite, Schriften, Farben). Ungültige Angaben fallen weg, „Klar“ bleibt immer |
| `cms_member_export_data` | Filter | `array $export`, `int $userId`, `string $email` | Selbstauskunft im Mitgliederbereich ergänzen (Formulare: `form_submissions`, Newsletter: `newsletter`) |
| `cms_register_media_reference_extractors` | Action | `MediaUsageIndex $index` → `$index->register(MediaReferenceExtractor)`; weitere Inhaltsarten für den Verwendungsnachweis | Verwendungsindex |
| `cms_after_form_save` | Action | `int $formId`; nach Anlegen oder Ändern eines Formulars, seit 4.5.1 auch nach Papierkorb und Wiederherstellen | Formulare |
| `cms_form_deleted` | Action | `int $formId`; nach endgültigem Löschen | Formulare |
| `cms_theme_customizer_saved` | Action | `string $theme, string $category, string $key`; nach jedem gespeicherten Theme-Wert | Theme |
| `cms_media_derivative_created` | Action | `string $path` (absolut), `string $format` (`'avif'`), `int $bytes`; nach jeder behaltenen AVIF-Fassung | Erzeugte Bildfassung |
| `cms_image_figcaption_credit` | Filter | `string $html`, `string $imageUrl`, `array $context` (`context` = image/gallery/carousel, `original_url`) | Credit-Zeile in Bildunterschriften; der Core hängt hier die Urheberangaben der Mediathek an |
| `cms_media_credit_line_enabled` | Filter | `bool $enabled`, `string $imageUrl`, `array $context` | Credit-Zeile je Bild ab- oder einschalten (z. B. im Theme) |
| `cms_after_site_search` | Action | `array $parsed`, `int $resultCount`, `string $locale`, `string $type` | nach einer Suche auf der Suchseite; speist die anonyme Suchbegriff-Statistik |

### Community (4.2.0)

Modul `community` (Kernmodul, standardmäßig aus). Die Namen stehen als Konstanten in `CMS\Services\Community\Support\Events`. Aktionen werden nach dem Commit über `Events::fire()` ausgelöst, nur bei einer Änderung; Systemaktionen tragen den Akteur `0`. Fehler in Callbacks werden protokolliert (Kanal `community`) und brechen den Vorgang nicht ab. Argumente sind IDs und Statuswerte, nie Inhalte. Ausnahme: der Filter `cms_community_spam_check` bekommt Titel und Text. Das Modul selbst hört auf `user_role_changed` und `user_email_verified` und verwirft dann den Rechte-Cache des Benutzers (`FeatureHooks\CommunityHooks`, nur bei aktivem Modul).

| Hook | Typ | Argumente | Hinweis |
|---|---|---|---|
| `cms_community_topic_created` | Action | `int $topicId`, `int $forumId`, `int $userId`, `string $status`, `int $firstPostId` | Thema samt erstem Beitrag gespeichert; `status` = `published` oder `pending` (Freigabepflicht). Auslöser: `TopicService::create` |
| `cms_community_topic_updated` | Action | `int $topicId`, `int $forumId`, `int $actorId`, `array $changed` | Thema geändert; `changed` nennt die geänderten Felder (z. B. `['title', 'slug']`). Auslöser: `PostService::edit` (Titel), `ModerationService` (schließen, öffnen, anheften, lösen, ankündigen, Ankündigung beenden, umbenennen) |
| `cms_community_topic_deleted` | Action | `int $topicId`, `int $forumId`, `int $actorId`, `string $mode` | Thema gelöscht; `mode` = `deleted` (weich, in den Papierkorb) oder `purged` (endgültig). Auslöser: `TopicService::delete` (`deleted`), `TopicTrashService::purge` (`purged`, auch beim Ablauf der Papierkorbfrist) |
| `cms_community_post_created` | Action | `int $postId`, `int $topicId`, `int $userId`, `string $status` | Antwort gespeichert; **nicht** für den Themenstart (den meldet `cms_community_topic_created`); `status` = `published` oder `pending`. Auslöser: `PostService::reply` |
| `cms_community_post_updated` | Action | `int $postId`, `int $topicId`, `int $editorId`, `int $revisionId` | Beitrag bearbeitet; `revisionId` = die im Bearbeitungsverlauf gespeicherte Fassung, `0`: nur die Anhänge geändert. Auslöser: `PostService::edit` |
| `cms_community_post_deleted` | Action | `int $postId`, `int $topicId`, `int $actorId`, `string $mode` | Beitrag gelöscht (`deleted`, später `purged`); der erste Beitrag wird nur zusammen mit dem Thema gelöscht. Auslöser: `PostService::delete` |
| `cms_community_can` | Filter | `AccessDecision $decision`, `int $userId`, `string $action`, `array $context` | letzter Schritt von `CommunityAccess::can()` (nur bei erlaubter Entscheidung; `$context` kommt nur aus Dienst- oder Controller-Code). Jeder Filter läuft einzeln und bekommt die Entscheidung, die der vorige übrig gelassen hat. Er darf eine Erlaubnis nur ablehnen oder verschärfen (wartend statt veröffentlicht, Platzhalter statt voll), nie erweitern oder eine Ablehnung aufheben: die erste Ablehnung steht fest und beendet die Kette (Grund `filter_denied`, bei `read` und `search` `not_found`); eine Ausnahme im Filter gilt als Ablehnung (fail-closed). Ungültige Rückgaben und Erweiterungen werden ignoriert und protokolliert |
| `cms_community_post_approved` | Action | `int $postId`, `int $topicId`, `int $moderatorId` | wartende Antwort freigegeben; für den ersten Beitrag eines Themas feuert `cms_community_topic_approved`. Auslöser: `ModerationService::approvePost` |
| `cms_community_post_rejected` | Action | `int $postId`, `int $topicId`, `int $moderatorId`, `int $logId` | Beitrag abgelehnt; den Grund liefert der Protokolleintrag `logId` (`community_moderation_log`). **Vertragsänderung** gegenüber der Vorankündigung (`string $reason`), der Hook wurde vorher nie ausgelöst. Auslöser: `ModerationService::rejectPost` |
| `cms_community_post_hidden` | Action | `int $postId`, `int $topicId`, `int $actorId`, `int $logId` | Beitrag ausgeblendet; Akteur `0` = automatisch (Meldeschwelle). Auslöser: `ModerationService::hidePost`, `systemAction(hide)` |
| `cms_community_post_restored` | Action | `int $postId`, `int $topicId`, `int $actorId`, `string $fromStatus` | Beitrag wiederhergestellt; `fromStatus` = Status davor. Auslöser: `ModerationService::restorePost`, `systemAction(restore)` |
| `cms_community_post_moved` | Action | `int $postId`, `int $fromTopicId`, `int $toTopicId`, `int $actorId` | Beitrag in ein anderes Thema verschoben; je Beitrag, aufsteigend nach ID. Auslöser: `ModerationService::movePosts` |
| `cms_community_topic_approved` | Action | `int $topicId`, `int $forumId`, `int $moderatorId`, `int $firstPostId` | wartendes Thema samt erstem Beitrag freigegeben. Auslöser: `ModerationService::approveTopic` |
| `cms_community_topic_rejected` | Action | `int $topicId`, `int $forumId`, `int $moderatorId`, `int $logId` | Thema abgelehnt, danach `deleted`; Grund im Protokolleintrag `logId`. Auslöser: `ModerationService::rejectTopic` |
| `cms_community_topic_hidden` | Action | `int $topicId`, `int $forumId`, `int $actorId`, `int $logId` | Thema ausgeblendet; Akteur `0` = automatisch (Meldeschwelle). Auslöser: `ModerationService::hideTopic`, `systemAction(hide)` |
| `cms_community_topic_restored` | Action | `int $topicId`, `int $forumId`, `int $actorId`, `string $status` | Thema wiederhergestellt; `status` = `published` oder `pending` (aus „versteckt“), beim Papierkorb der vorherige Status `published`, `hidden` oder `pending`. Auslöser: `ModerationService::restoreTopic`, `systemAction(restore)`, `TopicTrashService::restore` |
| `cms_community_topic_moved` | Action | `int $topicId`, `int $fromForumId`, `int $toForumId`, `int $actorId`, `int $stubTopicId` | Thema in ein anderes Forum verschoben; `stubTopicId` = Verweis-Thema im alten Forum, `0`: kein Verweis. Auslöser: `ModerationService::moveTopic` |
| `cms_community_solution_marked` | Action | `int $topicId`, `int $postId`, `int $actorId` | Antwort als Lösung markiert. Auslöser: `ModerationService::markSolution` |
| `cms_community_solution_unmarked` | Action | `int $topicId`, `int $postId`, `int $actorId` | Lösung aufgehoben, auch implizit beim Wechsel der Lösung, beim Ausblenden, Verschieben und `PostService::delete`. Auslöser: `ModerationService::unmarkSolution` und die genannten Abläufe |
| `cms_community_report_created` | Action | `int $reportId`, `string $targetType`, `int $targetId`, `int $reporterId` | Meldung angelegt; `targetType` = `post`, `topic` oder `user`; nicht beim Zusammenführen mit einer offenen Meldung. Auslöser: `ReportService::create` |
| `cms_community_report_resolved` | Action | `int $reportId`, `string $status`, `int $moderatorId` | Meldung erledigt, einmal je geschlossener Meldung; `status` = `valid`, `invalid` oder `resolved`. Die Rückmeldung an den Melder übernimmt der Listener des Moduls. Auslöser: `ReportService::resolve` |
| `cms_community_user_banned` | Action | `int $userId`, `int $banId`, `string $scope`, `int $actorId` | Community-Sperre verhängt; `scope` = `write` oder `full`; nicht bei einer gleichwertigen vorhandenen Sperre (`duplicate`). Dauer und Grund liest der Verbraucher über `BanRepository::find()`; den Sperrhinweis übernimmt der Listener des Moduls. Auslöser: `BanService::ban` |
| `cms_community_user_unbanned` | Action | `int $userId`, `int $banId`, `int $actorId` | Community-Sperre aufgehoben, nur bei einer Änderung. Auslöser: `BanService::lift` |
| `cms_community_reaction_changed` | Action | `int $postId`, `int $userId`, `string $reaction`, `string $previous` | Reaktion gesetzt, geändert oder entfernt; `''` = keine Reaktion (vorher bzw. nachher). Auslöser: `ReactionService::set`, `remove` |
| `cms_community_subscription_changed` | Action | `int $userId`, `string $targetType`, `int $targetId`, `string $mode` | Abo geändert; `mode` = `instant` oder `none` (P1-Modi, `SubscriptionService::P1_MODES`), `''`: Abo entfernt. `unsubscribeByToken` setzt `none`, das Auto-Abo `instant`. Auslöser: `SubscriptionService::subscribe`, `unsubscribe`, `unsubscribeByToken`, Auto-Abo |
| `cms_community_render_post` | Filter | `string $html`, `int $postId` | gereinigtes HTML eines Beitrags zur Anzeigezeit, nach der Zitat-Neutralisierung; je Betrachter, nicht gespeichert und nicht erneut gereinigt: Filter müssen selbst escapen. Eine Rückgabe, die kein Text ist, wird verworfen; die Vorschau ruft den Filter mit `postId` = `0`. Auslöser: `RenderService::present`, `preview` |
| `cms_community_spam_check` | Filter | `string $verdict`, `int $userId`, `string $action`, `array $input` | **Filterausnahme**: `$input` enthält Inhalte. `action` ist `create_topic`, `reply` oder `edit`; `$input` enthält `forum_id`, `topic_id`, `post_id`, `title`, `body`, `links`, `images` und `signals`. Läuft vor dem Speichern außerhalb der Transaktion, nur nach erlaubtem erstem `can()`. Gültige Ergebnisse sind `allow` oder `review`; nur Verschärfen ist erlaubt. Unbekannte Ergebnisse und ein `allow` nach einem bestehenden `review` werden ignoriert; eine Ausnahme verschärft auf `review`. Auslöser: `ContentGuard::screen` |
| `cms_community_notification_types` | Filter | `array $types` | Liste der Benachrichtigungstypen `community.*` (Typ → `{mail: bool, switchable: bool}`); eingebaute Typen sind nicht entfern- oder änderbar, zusätzliche Typen erhalten `mail = false`, eine Ausnahme ergibt die eingebaute Liste. Auslöser: `NotificationDispatcher::types()` |

Vorgesehen, in 4.2.0 nicht ausgelöst (P2): Name, Konstante und Signatur stehen fest, damit spätere Dienste und Plugins sich darauf verlassen können.

| Hook | Typ | Argumente | Hinweis |
|---|---|---|---|
| `cms_community_topic_merged` | Action | `int $sourceTopicId`, `int $targetTopicId`, `int $actorId`, `int $logId` | Themen zusammengeführt (P2) |
| `cms_community_topic_split` | Action | `int $sourceTopicId`, `int $newTopicId`, `int $actorId`, `int $logId` | Thema geteilt (P2; die Aktion `topic.split` gibt es in `CommunityAccess` bereits) |
| `cms_community_user_warned` | Action | `int $userId`, `int $warningId`, `int $actorId` | Verwarnung ausgesprochen (P2) |

### Cron

| Hook | Typ | Argumente |
|---|---|---|
| `cms_cron_mail_queue` | Action | `$context` |
| `cms_cron_hourly` | Action | –; jeder Listener läuft einzeln abgesichert: wirft einer, laufen die übrigen weiter, der Fehler steht im Log-Kanal `cron` und der Cron-Lauf gilt als fehlgeschlagen |
| `cms_cron_daily` | Action | –; Fehlerbehandlung wie `cms_cron_hourly` |
| `cms_cron_callback_failed` | Action | `string $hook, string $exceptionClass`; seit 4.3.0: ein Listener eines Cron-Hooks hat geworfen (ohne Meldungstext); ein werfender Listener dieses Hooks bricht den Cron-Lauf nicht ab |
| `cms_cron_hook_finished` | Action | `string $hook, int $failed`; seit 4.3.0: ein Cron-Hook ist durchgelaufen, `$failed` = Anzahl geworfener Listener (0 entwarnt `cron.callback_failed:<hook>`) |
| `cms_cron_run_finished` | Action | `string $task, bool $success`; seit 4.3.0: nach jedem Cron-Lauf, auch wenn der Status nicht gespeichert werden konnte |
| `cms_cron_ran_as_root` | Action | `string $task, string $source`; seit 4.3.6: der Cron-Lauf läuft als root (Alarm `cron.as_root`) |
| `cms_cron_ran_as_user` | Action | `string $user`; seit 4.3.6: erster Lauf als anderer Benutzer nach einem Lauf als root (entwarnt `cron.as_root`) |
| `cms_backup_created` | Action | `string $backupName, string $type` (`full` oder `database`; das zweite Argument seit 4.3.0); nach jedem erfolgreichen vollen oder Datenbank-Backup; nicht für den Rollback-Snapshot vor einer Wiederherstellung (seit 4.3.2) |
| `cms_backup_database_restored` | Action | `string $backupName, bool $withFiles` (seit 4.3.1); nach dem gelungenen Datenbank-Import einer Wiederherstellung, vor dem Datei-Archiv. Der Wartungsmodus von vorher gilt zu diesem Zeitpunkt wieder |
| `cms_backup_verified` | Action | `string $backupName`, `bool $passed`; seit 4.4.0: wöchentliche Prüfung einer geplanten Sicherung mit Probe-Wiederherstellung |
| `cms_backup_failed` | Action | `string $type` (`full` oder `database`), `string $errorCode` (z. B. `lock_unavailable`, seit 4.4.0 beim Zeitplan auch `disk_low` und `verify_failed`, sonst `failed`); seit 4.3.0: Backup gescheitert; eine belegte Sperre zählt nicht |
| `cms_schema_update_failed` | Action | `string $exceptionClass`; seit 4.3.0: Datenbank-Update gescheitert (Admin, `update.php`, Konsole) |
| `cms_schema_updated` | Action | `string $fromSchema, string $toSchema`; seit 4.3.0: Datenbank-Update gelungen (alle Wege) |
| `cms_update_core_checked` | Action | `array{current_version: string, latest_version: string, update_available: bool, critical: bool}`; seit 4.3.0: nach jeder frischen Prüfung auf Core-Updates (Marketplace oder GitHub), nicht für Ergebnisse aus dem Cache und nicht, wenn beide Quellen ausfallen |
| `cms_update_install_failed` | Action | `string $action` (Audit-Aktion, z. B. `updates.install.failed`, `updates.install.integrity_mismatch`), `string $type` (`core`, `plugin`, `theme`); seit 4.3.0: Installation eines Updates gescheitert; eine belegte Installationssperre zählt nicht |
| `cms_update_installed` | Action | `string $type, string $name, string $version`; seit 4.3.0: Update installiert |
| `cms_backup_offsite_uploaded` | Action | `string $backupName, int $bytes`; Offsite-Kopie erfolgreich |
| `cms_backup_offsite_failed` | Action | `string $backupName, string $error`; Offsite-Kopie fehlgeschlagen, Fehler ohne Zugangsdaten |
| `cms_content_status_changed` | Action | `string $type, int $id, string $from, string $to, int $userId`; jeder Statuswechsel von Beiträgen/Seiten beim Speichern, in der Freigabe und in Sammelaktionen |
| `cms_register_draft_providers` | Action | `ContentDraftService $drafts`; seit 4.5.0: einmal je Anfrage, weitere Inhaltstypen melden ihren `DraftProvider` mit `registerProvider()` an, am einfachsten eine Klasse auf Grundlage von `AbstractDraftProvider` |
| `cms_content_draft_saved` | Action | `string $type, int $id, string $locale, array $info`; seit 4.5.0: Arbeitsfassung angelegt oder geändert. `$locale` ist leer für Deutsch, Englisch und gemeinsame Angaben. `$info` enthält `created`, `autosave`, `user_id`, `version` und `source`, keine Texte. Die Speicher-Hooks des Inhalts (`cms_prepare_post_save_payload`, `cms_after_post_save`) laufen erst beim Veröffentlichen; eine Arbeitsfassung enthält nur Felder des Kerns, eigene Formularfelder eines Plugins nicht. Bei Freigabepflicht läuft dieser Hook statt der Speicher-Hooks auch dann, wenn ein Konto ohne Veröffentlichungsrecht über `PostsModule::save()`, `PagesModule::save()`, `ContentEntryService::save()` oder `TranslationEditorService::save()` einen veröffentlichten Inhalt speichert |
| `cms_content_draft_deleted` | Action | `string $type, int $id, string $locale, array $info`; seit 4.5.0: Arbeitsfassung ohne Veröffentlichung entfernt. `$info['reason']` ist `discarded` (verworfen) oder `unchanged` (kein Unterschied mehr), dazu `user_id` (0 beim Aufräumen) und `version`. Beim endgültigen Löschen des Inhalts läuft nur dessen Hook, z. B. `post_deleted` |
| `cms_content_draft_published` | Action | `string $type, int $id, string $locale, array $info`; seit 4.5.0: Arbeitsfassung veröffentlicht, nach den Speicher-Hooks des Inhalts; `$info` enthält `user_id` und `version` |
| `cms_content_draft_submitted` | Action | `string $type, int $id, string $locale, array $info`; seit 4.5.0: Arbeitsfassung zur Prüfung eingereicht. `$info` enthält `user_id`, `version` und `submitted_by`, keinen Kommentar |
| `cms_content_draft_approved` | Action | `string $type, int $id, string $locale, array $info`; seit 4.5.0: Arbeitsfassung freigegeben; läuft nach dem Veröffentlichen. `$info` enthält `user_id`, `version` und `submitted_by`, keinen Kommentar |
| `cms_content_draft_returned` | Action | `string $type, int $id, string $locale, array $info`; seit 4.5.0: Arbeitsfassung zurückgegeben. `$info` enthält `user_id`, `version` und `submitted_by`, keinen Kommentar |
| `cms_content_draft_withdrawn` | Action | `string $type, int $id, string $locale, array $info`; seit 4.5.0: Einreichung zurückgezogen, auch durch erneutes Speichern ohne Freigaberecht. `$info` enthält `user_id`, `version` und `submitted_by`, keinen Kommentar |
| `cms_content_stage_approved` | Action | `string $type, int $id, string $locale, array $info`; seit 4.5.1: eine Freigabe in einer Freigabestufe zählt. `$type` ist `post`, `page` oder der Schlüssel des eigenen Inhaltstyps, `$locale` ist leer für Deutsch und Englisch. `$info` enthält `run_id`, `position`, `stage`, `approvals`, `min_approvals`, `completed` (Stufe damit abgeschlossen) und `user_id`, keinen Kommentar. Veröffentlicht die letzte Freigabe, laufen danach die Hooks des Veröffentlichens |
| `cms_content_approval_restarted` | Action | `string $type, int $id, string $locale, array $info`; seit 4.5.1: Nach einer Änderung beginnt die Freigabe wieder bei Stufe 1. `$info` enthält `run_id`, `previous_run_id` und `user_id` (0 = das CMS selbst) |
| `cms_content_note_created` | Action | `int $noteId, string $type, int $contentId, string $locale, int $parentId`; seit 4.5.1: Notiz oder Antwort im Editor angelegt (`$parentId` 0 = Notiz). `$locale` ist `de`, `en` oder eine weitere Sprache. Der Text ist intern und wird nicht übergeben |
| `cms_content_note_resolved` | Action | `int $noteId, string $type, int $contentId, string $locale, int $userId`; seit 4.5.1: Notiz erledigt, `$userId` hat sie abgehakt. Wieder öffnen löst keinen Hook aus |
| `cms_release_published` | Action | `int $releaseId, array $info`; seit 4.5.1: ein Release-Paket ist erschienen, einmal je Paket nach dem Commit. `$info` enthält `user_id`, `published_at` und `items` (Anzahl). Die Hooks der einzelnen Inhalte folgen danach |
| `cms_public_upload_scan` | Filter | `string $result, string $path, array $file`; seit 4.5.2: prüft eine eingesandte Datei der Upload-Seite, bevor sie übernommen werden kann. Läuft nach dem Speichern je Datei, auch bei „Erneut prüfen“. `$result` ist `unchecked`, erwartet wird `clean`, `infected`, `pending` oder `error`; `pending` beantwortet das Plugin später mit `UploadRepository::setScanResult()`. `$file` enthält `file_id`, `name`, `mime`, `size` und `sha256`. Sobald ein Plugin den Filter nutzt, lassen sich nur Dateien mit `clean` übernehmen |
| `cms_public_upload_received` | Action | `int $submissionId, array $info`; seit 4.5.2: eine Einsendung ist gespeichert und geprüft. `$info` enthält `reference`, `access_mode` (`login`, `password`, `invitation`, `open`), `files` (Anzahl) und `bytes`, keine Angaben zur Person. Ein Fehler im Plugin ändert nichts an der Antwort |
| `cms_release_failed` | Action | `int $releaseId, array $info`; seit 4.5.1: ein Release-Paket ist fehlgeschlagen, nichts ist erschienen. `$info` enthält `user_id`, `reasons` (Texte) und `scheduled_at` (leer, wenn jemand von Hand veröffentlicht hat) |
| `cms_release_scheduled` | Action | `int $releaseId, array $info`; seit 4.5.1: ein Release-Paket hat einen Termin bekommen oder einen neuen. `$info` enthält `user_id`, `scheduled_at` und `previous` (bisheriger Termin oder leer), beide in der Zeitzone der Website |
| `cms_release_reverted` | Action | `int $releaseId, array $info`; seit 4.5.1: ein Release-Paket ist zurückgenommen, einmal je Paket nach dem Commit. `$info` enthält `user_id`, `reverted_at` und `items` (Anzahl). Die Hooks der einzelnen Inhalte folgen danach |
| `cms_release_preflight` | Filter | `array $reasons` (leer), `array $contents, int $releaseId, int $userId`; seit 4.5.1: Gründe gegen ein Release-Paket, bei jeder Prüfung und vor dem Schreiben. `$contents` ist eine Liste aus `item`, `type`, `id`, `locale` und `action` (`publish`, `unpublish`). Ergänze Einträge `['item' => $item, 'text' => '…']`, mit `item` 0 für das ganze Paket. Eine Ausnahme sperrt das Paket |
| `cms_webhook_event` | Filter | `array<string,string> $events`; weitere Webhook-Ereignisse `bereich.aktion => Bezeichnung` |
| `cms_payment_succeeded` | Action | `int $orderId, string $provider, array $event`; Bestellung per Anbieter-Webhook bezahlt; `$event['test_mode']` ist `true`, wenn der Testmodus der Zahlungen aktiv ist |
| `cms_payment_failed` | Action | `int $orderId` (bei fehlgeschlagener Abo-Verlängerung seit 4.1.9 die letzte Bestellung des Abos, nur ohne Vorlage 0), `string $provider, array $event` (bei Verlängerungen mit `renewal => true`, `subscription_row_id`) |
| `cms_subscription_renewed` | Action | `int $subscriptionRowId, int $userId, int $renewalOrderId, int $periodEnd, bool $testMode` |
| `cms_subscription_ended` | Action | `int $subscriptionRowId, int $userId, string $provider`; Abo beim Anbieter beendet |
| `cms_payment_refunded` | Action | `int $orderId, string $provider, array<string,mixed> $event` | Vollständige Erstattung oder Rückbuchung; nach Statuswechsel zu `refunded`, Storno-Rechnung und Beenden des zugehörigen Abos (`cms_subscription_ended` läuft vorher). Das normalisierte `$event` enthält die Anbieter-Ereignisdaten; Teilerstattungen lösen den Hook nicht aus. Seit 4.4.6 läuft er auch, wenn die Anbieter-Meldung für eine schon von Hand auf `refunded` oder `cancelled` gesetzte Bestellung fehlende Schritte nachholt. |
| `cms_subscription_renewal_unbilled` | Action | `int $subscriptionRowId, int $userId, string $provider, array $event`; Verlängerung verbucht, aber keine Folgebestellung/Rechnung möglich (keine bezahlte oder erstattete Vorlagebestellung; seit 4.1.9) |
| `cms_subscription_cancelled_by_member` | Action | `int $subscriptionRowId, int $userId`; Mitglied hat gekündigt, Zugang bis Periodenende (seit 4.1.7) |
| `cms_subscription_trial_started` | Action | `int $subscriptionRowId, int $userId, int $planId, string $endsAt`; eine Testphase hat begonnen, `$endsAt` in der Zeitzone der Website (seit 4.6.2). Kein Zahlungs-Hook: Eine Testphase löst weder `cms_payment_succeeded` noch `subscription_assigned` aus |
| `cms_subscription_trial_ended` | Action | `int $subscriptionRowId, int $userId, int $planId, string $reason`; eine Testphase ist vorbei, einmal je Testphase (seit 4.6.2). `$reason` ist `expired` (abgelaufen, meldet der Tageslauf), `converted` (ein bezahltes Paket hat sie ersetzt) oder `ended` (vorzeitig beendet oder durch ein Gratispaket ersetzt). Der Zugang endet unabhängig vom Hook mit `end_date`. Wird das Konto gelöscht, läuft der Hook nicht, dafür `cms_user_deleted` |
| `cms_subscription_ended` | Action | `int $subscriptionRowId, int $userId`; Admin hat das Abo unter *Bestellungen* sofort beendet (seit 4.4.4) |
| `cms_subscription_paused` | Action | `int $subscriptionRowId, int $userId`; die Verwaltung hat das Abo pausiert (seit 4.6.2) |
| `cms_subscription_resumed` | Action | `int $subscriptionRowId, int $userId`; ein pausiertes Abo läuft weiter, Beginn und Ende sind um die Dauer der Pause verschoben (seit 4.6.2) |
| `cms_subscription_begin_changed` | Action | `int $subscriptionRowId, int $userId, string $to, string $from`; die Verwaltung hat den Beginn der Mitgliedschaft geändert, beide Tage als `Y-m-d`, `$from` leer ohne bekannten Beginn (seit 4.6.2) |
| `cms_invoice_created` | Action | `int $invoiceId, string $type, int $orderId, int $userId`; nach dem Erstellen einer Rechnung (`invoice`) bzw. Storno-Rechnung (`cancellation`), PDF liegt vor |
| `cms_user_deleted` | Action | `int $userId`; nach dem endgültigen Löschen eines Kontos (`UserService::deleteUser(…, true)`), z. B. Sperrvermerk für Rechnungen |
| `cms_webhook_endpoint_disabled` | Action | `int $endpointId, string $reason`; Empfänger automatisch deaktiviert (410 oder 20 Fehlschläge) |
| `cms_webhook_endpoint_enabled` | Action | `int $endpointId`; seit 4.3.0: Empfänger beim Speichern (wieder) eingeschaltet |
| `cms_webhook_endpoint_deleted` | Action | `int $endpointId`; seit 4.3.0: Empfänger gelöscht |
| `cms_api_client_rejected` | Action | `int $clientId, string $reason`; 4.4.0: verwaltete API hat eine Integration abgelehnt (`revoked`, `expired`, `paused`, `ip`, `wrong_kind`; `wrong_secret` erst ab zehn Ablehnungen am Tag) oder eine IP-Adresse nach zu vielen Fehlversuchen gesperrt (`0`, `too_many_failures`) |
| `cms_api_client_changed` | Action | `int $clientId, string $action`; 4.4.0: Integration angelegt, geändert, erneuert, widerrufen oder gelöscht (`created`, `updated`, `rotated`, `revoked`, `deleted`) |
| `cms_cron_feeds` / `cms_cron_<name>` | Action | keine (über `cron.php --task=…`) |
| `cms_cli_commands` | Filter | `array<string, Command> $commands` (beginnt leer), `array<string, Command> $core` (vorhandene Befehle, nur zum Lesen); seit 4.3.0: Konsolenbefehle `<namensraum>:<aktion>` aus Plugins. Core-Namensräume, ungültige Namen und Werte ohne `CMS\Cli\Command` werden verworfen, seit 4.3.2 auch Befehle mit unbekanntem oder werfendem `preflightProfile()` ([CLI.md](CLI.md#erweiterung-durch-plugins)) |
| `cms_importer_content_reset` | Action | `string $scope` (seit 4.4.6) | Plugin `cms-importer`: nach erfolgreicher Bereinigung, nachdem Inhalte und abhängige Daten sowie Cache und Sitemaps behandelt wurden. `$scope` nennt den Umfang: `content` (Beiträge und Seiten), seit 4.4.6 auch `posts` und `pages`; nur bei `content` sind beide Bereiche leer. Verbraucherfehler brechen den bereits abgeschlossenen Reset nicht ab. |
| `cms_importer_step_seconds` | Filter | `float $seconds` | Plugin `cms-importer` (3.2.0, 365CMS 4.3.0): Zeitbudget eines Importschritts, Standard `20.0`, mindestens `1.0`. Nach Ablauf beginnt der Schritt keinen neuen Eintrag mehr (mindestens einer läuft immer); nach dem doppelten Budget bleiben weitere Bilder des laufenden Eintrags extern verlinkt. Den nächsten Schritt sendet die Oberfläche. Bleibt der Wert unter dem Timeout des Proxys (nginx: 60 s), endet kein Schritt mit 504. |
| `cms_importer_image_budget_seconds` | Filter | `float $seconds` | Plugin `cms-importer`: Zeitbudget des Bildlade-Schritts je Importlauf, Standard `120.0`. Der Wert wird als `float` ausgewertet; `0` oder ein negativer Wert deaktiviert die Zeitbudget-Prüfung. Er läuft je Prüfung gegen die seit Beginn vergangene Zeit; getrennt davon gilt je Remote-Bild ein Timeout von 10 Sekunden. |

### Alarme (seit 4.3.0)

| Hook | Typ | Argumente |
|---|---|---|
| `cms_alert_raised` | Action | `CMS\Services\Alerts\Alert $alert, AlertOutcome $outcome`; nach jeder Zustellung eines Alarms (auch der stündlichen Zusammenfassung), nicht für unterdrückte Wiederholungen. Titel, Text und Kontext sind bereits redigiert; `$alert->severity` ist die Schwere der offenen Phase. Für Chat-Dienste und eigene Kanäle |
| `cms_alert_resolved` | Action | `string $key`; nachdem ein offener Alarm entwarnt wurde, seit 4.3.3 auch beim Entwarnen von Hand (*Website-Zustand → Alarme*, `alerts:resolve`; der Hook läuft vor der Bestätigung von Hand, ein schon bestätigter Alarm bleibt bestätigt) |
| `cms_alert_types` | Filter | `array $types` (beginnt leer); seit 4.3.0: Alarmtypen der Plugins, je Eintrag `key` (`plugin:<slug>:<typ>`), `label`, optional `description`, `severity`, `thresholds` (bis zu fünf: `label`, `unit`, `default`, `min`, `max`). Einmal je Anfrage gelesen; ungültige Einträge werden verworfen ([PLUGIN-DEVELOPMENT.md](../plugins/PLUGIN-DEVELOPMENT.md)) |

Beide Hooks laufen einzeln abgesichert: ein werfender Callback stoppt die übrigen nicht (Log-Kanal `alerts`). Ein `raise()`, `resolve()` oder `flushSuppressed()` aus diesen Hooks (oder aus einem Kanal) wird verworfen. Die sofortige Webhook-Zustellung eines `critical`-Alarms läuft seit 4.3.2 erst nach dem Alarm und nach `cms_alert_raised`; schaltet sie einen Empfänger ab, löst `cms_webhook_endpoint_disabled` seinen Alarm deshalb aus.

Die Core-Quellen hängen an den Betriebs-Hooks oben (`Alerts\Sources\EventSources`, registriert über `FeatureHooks\AlertHooks`): `cms_cron_run_finished`, `cms_cron_ran_as_root`/`cms_cron_ran_as_user` (seit 4.3.6), `cms_cron_callback_failed`/`cms_cron_hook_finished`, `cms_backup_failed`/`cms_backup_created`, `cms_backup_offsite_failed`/`cms_backup_offsite_uploaded`, `cms_update_core_checked`, `cms_update_install_failed`/`cms_update_installed`, `cms_schema_update_failed`/`cms_schema_updated` und `cms_webhook_endpoint_disabled`/`cms_webhook_endpoint_enabled`/`cms_webhook_endpoint_deleted`. Schlüssel und Schwere je Quelle: [MONITORING.md](../admin/system-settings/MONITORING.md#quellen).

### Beispiele

```php
use CMS\Hooks;

// Eigene Route
Hooks::addAction('register_routes', static function (\CMS\Router $router): void {
    $router->addRoute('GET', '/status-seite', static function (): void {
        \CMS\ThemeManager::instance()->render('page', ['page' => ['title' => 'Status', 'content' => '<p>OK</p>']]);
    });
});

// Inhalt nachbearbeiten
Hooks::addFilter('content_render', static function (string $html, string $type, int $id): string {
    return $type === 'post' ? $html . '<p class="hinweis">Beitrag #' . $id . '</p>' : $html;
}, 20);

// Plugin-Treffer in der Suche
Hooks::addFilter('search_results', static function (array $results, string $query): array {
    $results[] = ['title' => 'Treffer', 'url' => '/mein-plugin/1', 'excerpt' => '…', 'type' => 'mein-plugin', 'date' => '2026-09-30'];
    return $results;
});
```

### Verwandte Dokumente

[ARCHITECTURE.md](ARCHITECTURE.md) · [CONTENT-TYPE-PROVIDERS.md](CONTENT-TYPE-PROVIDERS.md) · [../plugins/PLUGIN-DEVELOPMENT.md](../plugins/PLUGIN-DEVELOPMENT.md) · [../theme/THEME-DEVELOPMENT.md](../theme/THEME-DEVELOPMENT.md)
