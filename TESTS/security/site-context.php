<?php
/**
 * Audit 4.2.0 (AP-02.4, entschieden 13.12.2026): Der MultiSite-Kontext ist nur Darstellung, keine Daten- oder
 * Rechtetrennung. Die Entscheidung steht dort, wo Betreiber sie lesen, und das Schema bleibt ohne Site-Spalte in
 * Inhaltstabellen. Quelltext-Vertrag ohne Datenbank; eingebunden von TESTS/security/run.php.
 */

declare(strict_types=1);

T::run('AP-02.4: Site-Kontext ohne Datenisolation dokumentiert', static function (): void {
    $root = dirname(ABSPATH) . '/';
    $doc = (string) file_get_contents($root . 'DOC/admin/system-settings/MULTISITES.md');
    T::check(str_contains($doc, 'keine Sicherheitsgrenze'), 'MULTISITES.md: „keine Sicherheitsgrenze“ (Deutsch)');
    T::check(str_contains($doc, 'Not a security boundary'), 'MULTISITES.md: Englische Zusammenfassung nennt die Grenze');
    T::check(str_contains($doc, 'getrennte Installationen'), 'MULTISITES.md: Weg für getrennte Daten (eigene Installation)');

    $view = (string) file_get_contents(ABSPATH . 'admin/views/settings/multisites.php');
    T::check(str_contains($view, 'Keine Datentrennung'), 'Admin-Seite MultiSites erklärt: keine Datentrennung');

    $readme = (string) file_get_contents($root . 'README.md');
    T::check(str_contains($readme, 'no separation of data or rights') && str_contains($readme, 'keine Trennung von Daten oder Rechten'), 'README (EN/DE) beschreibt MultiSites als reine Darstellung');

    $klar = (string) file_get_contents($root . 'DOC_PLAN/KLARSTELLUNGEN.md');
    T::check(str_contains($klar, 'keine Sicherheitsgrenze'), 'KLARSTELLUNGEN §3 hält die Entscheidung fest');
});

T::run('AP-02.4: Inhaltstabellen ohne Site-Spalte (Entscheidung bleibt gültig)', static function (): void {
    $schema = (string) file_get_contents(ABSPATH . 'core/SchemaManager.php');
    $tables = [];
    if (preg_match_all('/CREATE TABLE IF NOT EXISTS \{\$p\}([a-z_]+)\s*\((.*?)\)\s*ENGINE/s', $schema, $m, PREG_SET_ORDER) > 0) {
        foreach ($m as $match) {
            if (preg_match('/^\s*site_(?:id|key)\s/m', $match[2]) === 1) {
                $tables[] = $match[1];
            }
        }
    }
    T::check(count($m ?? []) > 20, 'Tabellen im Schema gefunden (' . count($m ?? []) . ')');
    // Ausnahmen: das Layout der Admin-Seitenleiste je Site (Darstellung) und `content_translations` (4.4.0, V44-02), deren
    // eindeutiger Slug die Site von Anfang an enthält, sowie `content_drafts` (4.5.0) mit demselben Grund für den Schlüssel;
    // geschrieben wird dort nur die eine Site des CMS. Seit 4.5.1 (v32) auch Notizen, Freigaben und Release-Pakete, weil Stufen und
    // offene Durchläufe je Site eindeutig sind, seit 4.5.2 (v33) Einladungen und Einsendungen der Upload-Seite und seit 4.5.3 (v34)
    // Verbindungen zu GitHub, deren Ziel je Site und Kategorie eindeutig ist, seit 4.5.4 (v35) Listenansichten, deren Name je Site und
    // Konto eindeutig ist, seit 4.6.1 (v37) Zugriffsregeln und Bereichsregeln, deren Name je Site eindeutig ist.
    T::same(['admin_menu_layouts', 'content_translations', 'content_drafts', 'content_notes', 'content_approval_stages', 'content_approval_runs', 'content_releases', 'upload_invitations', 'upload_submissions', 'downloads_sources', 'admin_list_views', 'role_content_rules', 'access_rules'], $tables,
        'nur die genannten Tabellen tragen eine Site-Spalte');
});
