<?php
declare(strict_types=1);

/**
 * Zugriffsregeln für Themes und Plugins (4.6.1). Wer Beiträge, Seiten oder eigene Einträge selbst abfragt und Text daraus zeigt, gibt die
 * Zeilen durch diese Funktionen; sonst erscheint gesperrter Text.
 *
 *   $posts = cms_content_access_rows($db->get_results("SELECT p.* FROM {$p}posts p WHERE …"), 'post');
 *
 * Ohne Zugriffsregel auf der Website kommen dieselben Zeilen ohne Abfrage zurück. Der Filter `cms_content_access_decision` kann Inhalte
 * zusätzlich sperren, aber nicht öffnen. Beschreibung: DOC/core/CONTENT-ACCESS.md.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('cms_content_access')) {
/**
 * Was darf die angemeldete Person von diesem Inhalt lesen? `state` ist `full`, `teaser`, `login` oder `denied`.
 *
 * @param array<string,mixed>|object $row Zeile aus `posts`, `pages` oder `content_entries`; fehlende Angaben liest der Kern über `id` nach
 * @param string $type `post`, `page` oder Schlüssel eines Inhaltstyps
 */
function cms_content_access(array|object $row, string $type = 'post'): \CMS\Services\Access\AccessDecision {
    \CMS\Services\Access\ContentColumnWatch::handled([$row], $type);

    return \CMS\Services\Access\ContentAccess::decide($row, $type);
}
}

if (!function_exists('cms_content_access_rows')) {
/**
 * Zeilen für eine Liste oder Einzelansicht: Gesperrter Text, Feldwerte und daraus abgeleitete Angaben sind leer, `access_state` nennt den
 * Zustand. Verborgene Inhalte ohne Leserecht entfallen.
 *
 * @param array<array-key, array<string,mixed>|object> $rows
 * @return array<array-key, array<string,mixed>|object>
 */
function cms_content_access_rows(array $rows, string $type = 'post'): array {
    \CMS\Services\Access\ContentColumnWatch::handled($rows, $type);

    return \CMS\Services\Access\ContentAccess::redactRows($rows, $type);
}
}

if (!function_exists('cms_content_access_sql')) {
/**
 * SQL-Bedingung „der Text ist lesbar“ für die eigene Textsuche, ohne Platzhalter: `(… AND p.content LIKE ?)`. Ohne sie verrät ein Treffer
 * gesperrten Text.
 *
 * @param string $alias Alias der Tabelle in der Abfrage, '' = ohne
 */
function cms_content_access_sql(string $alias = 'p', string $type = 'post'): string {
    return \CMS\Services\Access\ContentColumnWatch::mark(\CMS\Services\Access\ContentAccess::fullTextSql($alias, $type));
}
}

if (!function_exists('cms_content_access_list_sql')) {
/**
 * SQL-Bedingung für Listen, ohne Platzhalter: öffentliche Inhalte wie `cms_post_publication_where()`, dazu verborgene mit Zugriffsregel,
 * die die angemeldete Person lesen darf. Die Zeilen danach durch `cms_content_access_rows()` geben. Nicht für gemeinsame Zwischenspeicher.
 *
 * @param string $alias Alias der Tabelle in der Abfrage, '' = ohne
 */
function cms_content_access_list_sql(string $alias = 'p', string $type = 'post'): string {
    return \CMS\Services\Access\ContentAccess::listSql($alias, $type);
}
}

if (!function_exists('cms_content_access_columns_sql')) {
/**
 * Spalten für das Urteil als Ergänzung einer eigenen Spaltenliste, mit führendem Komma: `"SELECT p.id, p.title" . cms_content_access_columns_sql()`.
 * Ohne sie liest `cms_content_access_rows()` die Angaben mit einer weiteren Abfrage nach. Leer ohne Zugriffsregeln.
 *
 * @param string $alias Alias der Tabelle in der Abfrage, '' = ohne
 */
function cms_content_access_columns_sql(string $alias = 'p', string $type = 'post'): string {
    return \CMS\Services\Access\ContentAccess::columnsSql($alias, $type);
}
}

if (!function_exists('cms_content_access_hidden')) {
/**
 * Nummern der verborgenen Inhalte, die `cms_content_access_list_sql()` für die angemeldete Person dazunimmt, die neuesten zuerst. Für
 * große Listen, die sie mit `UNION ALL` anfügen. Leer ohne Zugriffsregeln und für Gäste.
 *
 * @return list<int>
 */
function cms_content_access_hidden(string $type = 'post'): array {
    return \CMS\Services\Access\ContentAccess::readableHidden($type);
}
}

if (!function_exists('cms_content_access_notice')) {
/**
 * Hinweis an der Stelle des gesperrten Textes als fertiges HTML (escaped) oder `''`, wenn die Person alles lesen darf. Erwartet eine Zeile
 * aus `cms_content_access_rows()`.
 *
 * @param array<string,mixed>|object $row
 */
function cms_content_access_notice(array|object $row, ?string $locale = null): string {
    return \CMS\Services\Access\AccessNotice::html($row, $locale ?? \CMS\Services\Access\AccessText::requestLocale());
}
}

if (!function_exists('cms_content_access_badge')) {
/**
 * Kennzeichen „Für Mitglieder“ mit Schloss für Karten und Listen als fertiges HTML oder `''`, wenn die Person alles lesen darf. Erwartet
 * eine Zeile aus `cms_content_access_rows()`.
 *
 * @param array<string,mixed>|object $row
 */
function cms_content_access_badge(array|object $row, ?string $locale = null): string {
    return \CMS\Services\Access\AccessNotice::badge($row, $locale ?? \CMS\Services\Access\AccessText::requestLocale());
}
}
