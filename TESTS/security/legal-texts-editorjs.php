<?php
/**
 * Audit 4.2.0 (AP-17, Punkt 17.5, Nachtrag 13.12.2026): Rechtstexte unter `/admin/legal-sites` mit EditorJS.
 *
 * - Keine Vorlage (alle DACH-Profile, Firma und Privat, B2C und B2B, alle Website-Funktionen an und aus) enthält einen
 *   Prüf-, Profil-, Versions- oder Herkunftshinweis (früher „Technische Vorlage – bitte prüfen …“ und „DACH-Profil: …“).
 * - Bestands-HTML wird in EditorJS-Blöcke überführt; Überschriften, Absätze, Listen, Links und Fettschrift kommen über den
 *   Renderer unverändert an. Roh-HTML-, Einbettungs- und Bildblöcke werden für Rechtstexte verworfen, zu lange Texte abgelehnt.
 * - Speichern, Seite erzeugen, alle Seiten erzeugen und Vorlage speichern verlangen den Haken „Rechtstexte geprüft“;
 *   ohne ihn wird nichts geschrieben. Mit ihm landen EditorJS-JSON, `legal_<typ>_reviewed_at/_by` und ein Audit-Eintrag.
 * - Die einmalige Bereinigung entfernt den alten Absatz aus gespeicherten Texten und Seiten (HTML und JSON), sonst nichts.
 *
 * Ohne MariaDB: SQLite im Speicher als `CMS\Database`, Seiten in derselben Datenbank über eine schlanke `PageManager`-Attrappe,
 * angemeldeter Administrator im Speicher. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Services\EditorJsRenderer;
use CMS\Services\Legal\AccessibilityStatementService;
use CMS\Services\Legal\LegalTextContent;

/** Klartext eines HTML- oder EditorJS-Inhalts (über den Renderer). */
function legalTextPlain(string $content): string
{
    $html = str_contains(ltrim($content), '{') ? EditorJsRenderer::getInstance()->render($content) : $content;

    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '</p>', '</li>', '</h2>', '</h3>'], ' ', $html)), ENT_QUOTES, 'UTF-8')));
}

/** Verbotene Hinweise in einem ausgegebenen Rechtstext; leere Liste = in Ordnung. */
function legalTextForbiddenHints(string $plain): array
{
    $hits = [];
    foreach ([
        '/Technische\s+Vorlage/u', '/bitte\s+(fachlich\s+)?prüfen/iu', '/DACH-Profil/u', '/DACH-Basis/u', '/Skelett/u',
        '/Vorlage/u', '/Grundgerüst/u', '/Platzhalter/u', '/in Version\s+\d/u', '/20\d\d\.\d\d\.\d\d/u', '/Strukturhilfe/u',
        '/ersetzt keine (individuelle )?rechtliche Beratung/u', '/365\s*CMS/iu',
    ] as $pattern) {
        if (preg_match($pattern, $plain, $match) === 1) {
            $hits[] = $match[0];
        }
    }

    return $hits;
}

T::run('AP-17 / 17.5: keine Vorlage enthält einen Prüf- oder Herkunftshinweis (alle Profile, alle Bereiche)', static function (): void {
    require_once ABSPATH . 'includes/functions/wordpress-compat.php';
    require_once ABSPATH . 'admin/modules/legal/LegalSitesModule.php';
    $class = new ReflectionClass(\LegalSitesModule::class);
    $module = $class->newInstanceWithoutConstructor();
    T::check(!$class->hasMethod('buildTemplateNotice'), 'buildTemplateNotice() gibt es nicht mehr');

    $builders = ['imprint' => 'buildImprintTemplate', 'privacy' => 'buildPrivacyTemplate', 'terms' => 'buildTermsTemplate', 'revocation' => 'buildRevocationTemplate'];
    $toggles = ['legal_profile_has_cookies', 'legal_profile_has_contact_form', 'legal_profile_has_registration', 'legal_profile_has_comments', 'legal_profile_has_newsletter',
        'legal_profile_has_analytics', 'legal_profile_has_external_media', 'legal_profile_has_webfonts', 'legal_profile_has_shop', 'legal_profile_has_editorial_content'];
    $base = [
        'legal_profile_company_name' => 'Muster GmbH', 'legal_profile_legal_form' => 'GmbH', 'legal_profile_owner_name' => 'Erika Muster',
        'legal_profile_managing_director' => 'Max Muster', 'legal_profile_street' => 'Hauptstraße 1', 'legal_profile_postal_code' => '12345',
        'legal_profile_city' => 'Musterstadt', 'legal_profile_country' => 'Deutschland', 'legal_profile_email' => 'info@example.test',
        'legal_profile_phone' => '+49 123 456', 'legal_profile_website' => 'https://example.test', 'legal_profile_register_court' => 'AG Musterstadt',
        'legal_profile_register_number' => 'HRB 1', 'legal_profile_vat_id' => 'DE123456789', 'legal_profile_hosting_provider' => 'Host AG',
        'legal_profile_analytics_name' => 'Matomo', 'legal_profile_newsletter_provider' => 'Brevo', 'legal_profile_external_media_providers' => 'YouTube',
        'legal_profile_payment_providers' => 'PayPal', 'legal_profile_mstv_responsible_name' => 'Erika Muster', 'legal_profile_webfonts_source' => 'external',
        'legal_profile_webfonts_provider' => 'Google Fonts', 'legal_profile_additional_service_name' => 'Kalender', 'legal_profile_additional_service_provider' => 'Kal AG',
    ];

    $checked = 0;
    $failures = [];
    foreach (['dach_de', 'dach_at', 'dach_ch', 'dach_generic'] as $templateProfile) {
        foreach (['company', 'private'] as $entity) {
            foreach (['b2c', 'b2b', 'mixed'] as $scope) {
                foreach (['0', '1'] as $flag) {
                    foreach (['0', '1'] as $minimal) {
                        $profile = $base + ['legal_template_profile' => $templateProfile, 'legal_profile_entity_type' => $entity, 'legal_profile_terms_scope' => $scope,
                            'legal_profile_minimal_privacy_mode' => $minimal, 'legal_profile_service_start_notice' => $flag];
                        foreach ($toggles as $toggle) {
                            $profile[$toggle] = $flag;
                        }
                        foreach ($builders as $type => $method) {
                            $html = (string) $class->getMethod($method)->invoke($module, $profile);
                            $json = LegalTextContent::fromHtml($html);
                            foreach (['HTML' => legalTextPlain($html), 'EditorJS' => legalTextPlain($json)] as $format => $plain) {
                                $hits = legalTextForbiddenHints($plain);
                                if ($hits !== [] || $plain === '') {
                                    $failures[] = $templateProfile . '/' . $entity . '/' . $scope . '/' . $flag . '/' . $type . ' (' . $format . '): ' . ($plain === '' ? 'leer' : implode(', ', $hits));
                                }
                            }
                            $checked++;
                        }
                    }
                }
            }
        }
    }
    T::same([], array_slice($failures, 0, 5), $checked . ' Vorlagen ohne Prüf- und Herkunftshinweis');

    foreach (['de', 'en'] as $locale) {
        $fields = AccessibilityStatementService::normalize(['status' => 'partial', 'standard' => 'EN 301 549', 'issues_de' => 'PDF: nicht getaggt', 'created_at' => '2026-01-10',
            'feedback_email' => 'a11y@example.test', 'enforcement_name' => 'Schlichtungsstelle', 'enforcement_url' => 'https://schlichtung.example.test']);
        $html = AccessibilityStatementService::buildStatement($fields, ['provider' => 'Muster GmbH', 'website' => 'https://example.test'], $locale);
        T::same([], legalTextForbiddenHints(legalTextPlain(LegalTextContent::fromHtml($html))), 'Barrierefreiheitserklärung (' . $locale . ') ohne Hinweis');
    }

    // Der Profilhinweis bleibt im Admin (Auswahl des Profils), gelangt aber nicht mehr in den Text.
    $source = (string) file_get_contents(ABSPATH . 'admin/modules/legal/LegalSitesModule.php');
    $imprint = substr($source, (int) strpos($source, 'private function buildImprintTemplate'), 6000);
    T::check(!str_contains($imprint, "jurisdiction_note") && !str_contains($imprint, 'DACH-Profil'), 'Impressum nutzt jurisdiction_note nicht mehr');
    T::check(str_contains((string) file_get_contents(ABSPATH . 'admin/views/legal/sites.php'), "['jurisdiction_note']"), 'jurisdiction_note wird im Admin angezeigt');
});

T::run('AP-17 / 17.5: EditorJS-Inhalt der Rechtstexte (Bestands-HTML, Ausgabe, Grenzen, Hinweis-Bereinigung)', static function (): void {
    $legacy = '<h2>Impressum</h2><p><strong>Technische Vorlage – bitte prüfen:</strong> Die Vorlage „Impressum“ wurde aus dem Profil <em>Deutschland · DACH-Basis</em> in Version 2026.11.22 erzeugt. Sie ist ein überprüfbares Grundgerüst mit Platzhaltern und projektspezifischen Bausteinen und ersetzt keine individuelle rechtliche Beratung.</p>'
        . '<p>Angaben gemäß § 5 DDG</p><p><em>DACH-Profil:</em> Deutschland · DACH-Basis – Berücksichtigt deutsche Anbieterkennzeichnung nach § 5 DDG als technische Strukturhilfe.</p>'
        . '<p><strong>Muster GmbH</strong><br>Hauptstraße 1<br>12345 Musterstadt</p><h3>Kontakt</h3><p><strong>E-Mail:</strong> <a href="mailto:info@example.test">info@example.test</a></p>'
        . '<ul><li>Erster Punkt</li><li>Zweiter <em>Punkt</em></li></ul><ol><li>Eins</li></ol><h4>Klein</h4>';
    $converted = LegalTextContent::fromInput($legacy);
    T::check($converted['notice_removed'] && !$converted['too_long'], 'Bestands-HTML: früherer Hinweis erkannt und entfernt');
    $data = json_decode($converted['json'], true);
    T::check(is_array($data) && is_array($data['blocks'] ?? null), 'gespeichert wird EditorJS-JSON');
    T::same(['header', 'paragraph', 'paragraph', 'header', 'paragraph', 'list', 'list', 'header'], array_column($data['blocks'], 'type'), 'Blöcke in der Reihenfolge des HTML');
    $html = EditorJsRenderer::getInstance()->render($converted['json']);
    foreach (['<h2>Impressum</h2>', '<h3>Kontakt</h3>', '<h4>Klein</h4>', '<p>Angaben gemäß § 5 DDG</p>', '<strong>Muster GmbH</strong><br>Hauptstraße 1<br>12345 Musterstadt',
        '<a href="mailto:info@example.test">info@example.test</a>', '>Erster Punkt</li>', 'Zweiter <em>Punkt</em>', '<ol', '>Eins</li>'] as $needle) {
        T::check(str_contains($html, $needle), 'Ausgabe enthält ' . $needle);
    }
    T::same([], legalTextForbiddenHints(legalTextPlain($html)), 'Ausgabe ohne früheren Hinweis');

    // Wiederholte Überführung ändert nichts mehr (JSON bleibt JSON).
    T::same($converted['json'], LegalTextContent::fromInput($converted['json'])['json'], 'JSON → JSON stabil');

    // Seit 4.2.22 dieselben Blöcke wie bei Seiten (Abstand, Trenner, Spalten, Bild, Button …): sie bleiben erhalten und
    // werden wie Seiteninhalte bereinigt; verworfen und gemeldet werden nur Typen, die auch eine Seite nicht speichert.
    $mixed = json_encode(['blocks' => [
        ['type' => 'paragraph', 'data' => ['text' => 'Text <b onclick="x()">fett</b><script>alert(1)</script>']],
        ['type' => 'spacer', 'data' => ['height' => 80]],
        ['type' => 'delimiter', 'data' => ['style' => 'line', 'lineWidth' => 25, 'lineThickness' => 2]],
        ['type' => 'raw', 'data' => ['html' => '<p onclick="x()">roh</p><script>alert(2)</script>']],
        ['type' => 'image', 'data' => ['file' => ['url' => '/uploads/logo.png'], 'caption' => 'Logo']],
        ['type' => 'columns', 'data' => ['cols' => [['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Spalte <script>x</script>']]]]]]],
        ['type' => 'button', 'data' => ['text' => 'Kontakt', 'url' => '/kontakt']],
        ['type' => 'accordion', 'data' => ['title' => 'Mehr', 'content' => 'Inhalt']],
        ['type' => 'table', 'data' => ['content' => [['A', 'B']]]],
        ['type' => 'evilBlock', 'data' => ['html' => '<script>x</script>']],
    ]]);
    $result = LegalTextContent::fromInput((string) $mixed);
    $blocks = (array) (json_decode($result['json'], true)['blocks'] ?? []);
    T::same(['paragraph', 'spacer', 'delimiter', 'raw', 'image', 'columns', 'button', 'accordion', 'table'], array_column($blocks, 'type'), 'Layout-Blöcke wie bei Seiten bleiben erhalten');
    T::same(80, (int) ($blocks[1]['data']['height'] ?? 0), 'Abstand behält seine Höhe');
    T::same(['evilBlock'], $result['removed_types'], 'nur unbekannte Typen werden verworfen und gemeldet');
    T::same((new \CMS\Services\EditorJs\EditorJsSanitizer())->sanitize((string) json_encode(['blocks' => array_slice(json_decode((string) $mixed, true)['blocks'], 0, 9)])), $result['json'], 'gleiche Bereinigung wie bei Seiten');
    $rendered = EditorJsRenderer::getInstance()->render($result['json']);
    T::check(!str_contains($rendered, '<script') && !str_contains($rendered, 'onclick'), 'kein Skript, kein Ereignisattribut');
    T::check(str_contains($rendered, 'editorjs-spacer') && str_contains($rendered, 'data-height="80"'), 'Abstand wird ausgegeben');

    // Länge: zu lang wird abgelehnt, nicht abgeschnitten.
    $tooLong = LegalTextContent::fromInput('<p>' . str_repeat('a', LegalTextContent::MAX_LENGTH) . '</p>');
    T::check($tooLong['too_long'] && $tooLong['json'] === LegalTextContent::emptyJson(), 'zu langer Text: abgelehnt');
    $fits = LegalTextContent::fromInput('<p>' . str_repeat('a', 50000) . '</p>');
    T::check(!$fits['too_long'] && !LegalTextContent::isEmpty($fits['json']), '50 000 Zeichen passen');
    T::check(LegalTextContent::isEmpty('') && LegalTextContent::isEmpty('{"blocks":[]}') && !LegalTextContent::isEmpty('<p>x</p>'), 'isEmpty()');

    // Bereinigung im gespeicherten Format: HTML bleibt HTML, JSON bleibt JSON, alles andere unverändert.
    $html = '<h2>Datenschutzerklärung</h2><p><strong>Technische Vorlage – bitte prüfen:</strong> Dieses Datenschutzerklärung wurde aus dem Profil <em>X</em> in Version 2026.03.01 erzeugt. Es ist ein überprüfbares Grundgerüst.</p><p>Eigener Text über Technische Vorlagen.</p>';
    $strippedHtml = LegalTextContent::stripLegacyNotice($html);
    T::same(['content' => '<h2>Datenschutzerklärung</h2><p>Eigener Text über Technische Vorlagen.</p>', 'changed' => true], $strippedHtml, 'HTML: nur der Hinweis (auch alte Fassung „Dieses …“) entfällt');
    T::same(['content' => $strippedHtml['content'], 'changed' => false], LegalTextContent::stripLegacyNotice($strippedHtml['content']), 'HTML: zweiter Lauf ändert nichts');
    $json = (string) json_encode(['time' => 1, 'blocks' => [
        ['type' => 'header', 'data' => ['text' => 'AGB', 'level' => 2]],
        ['type' => 'paragraph', 'data' => ['text' => '<b>Technische Vorlage - bitte prüfen:</b> Die Vorlage „AGB-Skelett“ wurde …']],
        ['type' => 'paragraph', 'data' => ['text' => '§ 1 Geltungsbereich']],
    ], 'version' => '2.31.0']);
    $strippedJson = LegalTextContent::stripLegacyNotice($json);
    $decoded = json_decode($strippedJson['content'], true);
    T::check($strippedJson['changed'] && array_column($decoded['blocks'], 'type') === ['header', 'paragraph'] && $decoded['blocks'][1]['data']['text'] === '§ 1 Geltungsbereich' && $decoded['version'] === '2.31.0', 'JSON: nur der Hinweisblock entfällt');
    T::same(false, LegalTextContent::stripLegacyNotice($strippedJson['content'])['changed'], 'JSON: zweiter Lauf ändert nichts');
    T::same(false, LegalTextContent::stripLegacyNotice('<p>Keine Vorlage.</p>')['changed'], 'ohne Hinweis: unverändert');
});

/** Seiten-Attrappe auf derselben SQLite-Datenbank wie das Modul. */
final class LegalTextsTestPages extends \CMS\PageManager
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function storedPage(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM cms_pages WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function storedPageBySlug(string $slug, string $locale = 'de'): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM cms_pages WHERE slug = ?');
        $statement->execute([$slug]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function createPage(string $title, string $content, string $status, int $authorId, int $hideTitle = 0): int
    {
        $this->pdo->prepare('INSERT INTO cms_pages (title, content, status, slug) VALUES (?, ?, ?, ?)')->execute([$title, $content, $status, 'neu-' . mt_rand()]);

        return (int) $this->pdo->lastInsertId();
    }

    public function updatePage(int $id, array $data): bool
    {
        foreach (['title', 'slug', 'content', 'content_en', 'status', 'title_en', 'slug_en'] as $field) {
            if (array_key_exists($field, $data)) {
                $this->pdo->prepare('UPDATE cms_pages SET ' . $field . ' = ? WHERE id = ?')->execute([(string) $data[$field], $id]);
            }
        }

        return $this->storedPage($id) !== null;
    }
}

T::run('AP-17 / 17.5: Speichern und Veröffentlichen nur mit „Rechtstexte geprüft“; JSON, Prüfvermerk, Audit-Log, Bereinigung', static function (): void {
    require_once ABSPATH . 'includes/functions/wordpress-compat.php';
    require_once ABSPATH . 'admin/modules/legal/LegalSitesModule.php';

    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'), 0);
    $pdo->sqliteCreateFunction('IF', static fn (mixed $condition, mixed $then, mixed $else): mixed => $condition ? $then : $else, 3);
    $pdo->exec('CREATE TABLE cms_settings (id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT UNIQUE, option_value TEXT, autoload INTEGER DEFAULT 1)');
    $pdo->exec('CREATE TABLE cms_pages (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, slug TEXT, content TEXT, content_en TEXT, title_en TEXT, slug_en TEXT, status TEXT, trashed_at TEXT)');
    $pdo->exec('CREATE TABLE cms_audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, category TEXT, action TEXT, entity_type TEXT, entity_id INTEGER,
        description TEXT, ip_address TEXT, user_agent TEXT, metadata TEXT, severity TEXT, created_at TEXT)');

    $dbRef = new ReflectionProperty(\CMS\Database::class, 'instance');
    $pageRef = new ReflectionProperty(\CMS\PageManager::class, 'instance');
    $authRef = new ReflectionProperty(\CMS\Auth::class, 'instance');
    $optionRef = new ReflectionProperty(\CMS\Services\OptionStore::class, 'instance');
    $saved = [$dbRef->getValue(), $pageRef->getValue(), $authRef->getValue(), $_SESSION ?? null, $optionRef->getValue()];

    $db = (new ReflectionClass(\CMS\Database::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(\CMS\Database::class, 'pdo'))->setValue($db, $pdo);
    $auth = (new ReflectionClass(\CMS\Auth::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(\CMS\Auth::class, 'currentUser'))->setValue($auth, (object) ['id' => 7, 'username' => 'pruefer', 'display_name' => 'Petra Prüfer', 'role' => 'admin']);
    $_SESSION = ['user_id' => 7];

    $setting = static function (string $name) use ($pdo): ?string {
        $statement = $pdo->prepare('SELECT option_value FROM cms_settings WHERE option_name = ?');
        $statement->execute([$name]);
        $value = $statement->fetchColumn();

        return $value === false ? null : (string) $value;
    };
    $audit = static fn (string $action): array => $pdo->query("SELECT * FROM cms_audit_log WHERE action = '" . $action . "' ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
    $page = static fn (int $id): array => (array) $pdo->query('SELECT * FROM cms_pages WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);

    try {
        $dbRef->setValue(null, $db);
        $pageRef->setValue(null, new LegalTextsTestPages($pdo));
        $authRef->setValue(null, $auth);
        $optionRef->setValue(null, null);
        $module = new \LegalSitesModule();
        $class = new ReflectionClass($module);

        // Bestand: Text mit altem Hinweis als HTML, eine Seite mit HTML-Hinweis, eine mit JSON-Hinweis, eine fremde Seite.
        $legacyHtml = '<h2>Impressum</h2><p><strong>Technische Vorlage – bitte prüfen:</strong> Die Vorlage „Impressum“ wurde aus dem Profil <em>Deutschland · DACH-Basis</em> in Version 2026.11.22 erzeugt. Sie ist ein überprüfbares Grundgerüst.</p><p>Angaben gemäß § 5 DDG</p><p><em>DACH-Profil:</em> Deutschland · DACH-Basis – Strukturhilfe.</p><ul><li>Punkt</li></ul>';
        $pdo->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?)')->execute(['legal_imprint', $legacyHtml]);
        $pdo->prepare('INSERT INTO cms_pages (title, slug, content, status) VALUES (?, ?, ?, ?)')->execute(['Impressum', 'impressum', $legacyHtml, 'published']);
        $jsonPage = (string) json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => '<b>Technische Vorlage – bitte prüfen:</b> Die Vorlage „AGB-Skelett“ wurde …']], ['type' => 'paragraph', 'data' => ['text' => '§ 1']]]], JSON_UNESCAPED_UNICODE);
        $pdo->prepare('INSERT INTO cms_pages (title, slug, content, status) VALUES (?, ?, ?, ?)')->execute(['AGB', 'agb', $jsonPage, 'published']);
        $pdo->prepare('INSERT INTO cms_pages (title, slug, content, status) VALUES (?, ?, ?, ?)')->execute(['Blog', 'blog', '<p>Technische Vorlagen sind praktisch.</p>', 'published']);

        $cleanup = $class->getMethod('cleanupLegacyNotices');
        $first = $cleanup->invoke($module);
        T::same(['legal_imprint'], $first['settings'], 'Bereinigung: gespeicherter Text');
        T::same([1, 2], array_column($first['pages'], 'id'), 'Bereinigung: beide Seiten mit Hinweis, nicht die fremde');
        T::same('<h2>Impressum</h2><p>Angaben gemäß § 5 DDG</p><ul><li>Punkt</li></ul>', $page(1)['content'], 'Seite (HTML): nur Hinweis und Profilzeile entfernt');
        T::same('§ 1', json_decode((string) $page(2)['content'], true)['blocks'][0]['data']['text'] ?? '', 'Seite (JSON): Hinweisblock entfernt');
        T::same('<p>Technische Vorlagen sind praktisch.</p>', $page(3)['content'], 'fremde Seite unverändert');
        T::same('<h2>Impressum</h2><p>Angaben gemäß § 5 DDG</p><ul><li>Punkt</li></ul>', $setting('legal_imprint'), 'gespeicherter Text bereinigt, Format bleibt bis zum nächsten Speichern');
        T::check(($setting('legal_template_notice_cleanup') ?? '') !== '' && count($audit('legal.notice.cleanup')) === 1, 'Markierung gesetzt, ein Audit-Eintrag');
        $pdo->prepare('UPDATE cms_pages SET content = ? WHERE id = 3')->execute(['<p><strong>Technische Vorlage – bitte prüfen:</strong> später zurückgespielt</p>']);
        T::same(['settings' => [], 'pages' => []], $cleanup->invoke($module), 'zweiter Aufruf: einmalig, nichts mehr zu tun');

        // Ohne Haken: nichts gespeichert, Fehler mit klarer Meldung.
        $editorJson = (string) json_encode(['time' => 1, 'version' => '2.31.0', 'blocks' => [
            ['type' => 'header', 'data' => ['text' => 'Impressum', 'level' => 2]],
            ['type' => 'paragraph', 'data' => ['text' => '<b>Muster GmbH</b><br>Hauptstraße 1']],
            ['type' => 'list', 'data' => ['style' => 'unordered', 'items' => [['content' => 'Eins', 'items' => []], ['content' => '<a href="mailto:a@example.test">a@example.test</a>', 'items' => []]]]],
        ]], JSON_UNESCAPED_UNICODE);
        $before = $setting('legal_imprint');
        foreach (['' => 'fehlt', '0' => '0', 'on' => 'on', 'true' => 'true'] as $value => $label) {
            $post = ['legal_imprint' => $editorJson, 'imprint_page_id' => '1', 'publish_type' => 'imprint'];
            if ($value !== '') {
                $post['legal_reviewed'] = $value;
            }
            $result = $module->save($post, 7);
            T::check(!$result['success'] && ($result['error_details']['code'] ?? '') === 'legal_sites_review_required' && str_contains((string) $result['error'], '„Rechtstexte geprüft“'), 'Speichern ohne Haken (' . $label . ') abgelehnt');
        }
        T::same($before, $setting('legal_imprint'), 'ohne Haken: Text unverändert');
        T::same(null, $setting('legal_imprint_reviewed_at'), 'ohne Haken: kein Prüfvermerk');
        foreach ([
            'create_page' => static fn (): array => $module->createOrUpdatePage('imprint', 7),
            'create_all_pages' => static fn (): array => $module->createOrUpdateAllPages(7),
            'generate' => static fn (): array => $module->generateTemplate('privacy'),
            'review_accessibility' => static fn (): array => $module->markAccessibilityReviewed(7),
            'save_accessibility' => static fn (): array => $module->saveAccessibility(['status' => 'partial'], 7),
        ] as $operation => $call) {
            $result = $call();
            T::same('legal_sites_review_required', $result['error_details']['code'] ?? '', $operation . ' ohne Haken abgelehnt');
        }
        T::same(null, $setting('legal_privacy'), 'Vorlage ohne Haken nicht gespeichert');
        T::same('impressum', $page(1)['slug'], 'Seite ohne Haken unverändert');
        T::same(0, count($audit('legal.texts.reviewed')), 'kein Prüfeintrag im Audit-Log');

        // Mit Haken: JSON gespeichert, Seite mit EditorJS-Inhalt, Prüfvermerk und Audit-Log.
        $result = $module->save(['legal_imprint' => $editorJson, 'imprint_page_id' => '1', 'publish_type' => 'imprint', 'legal_reviewed' => '1'], 7);
        T::check($result['success'] ?? false, 'Speichern mit Haken und Seite aktualisieren: ' . (string) ($result['error'] ?? $result['message'] ?? ''));
        $stored = (string) $setting('legal_imprint');
        T::same(['header', 'paragraph', 'list'], array_column((array) (json_decode($stored, true)['blocks'] ?? []), 'type'), 'gespeichert als EditorJS-JSON');
        T::same($stored, $page(1)['content'], 'Seite enthält denselben EditorJS-Inhalt');
        $rendered = \CMS\Services\EditorService::getInstance()->renderContent((string) $page(1)['content']);
        foreach (['<h2>Impressum</h2>', '<b>Muster GmbH</b><br>Hauptstraße 1', '<ul', '>Eins</li>', '<a href="mailto:a@example.test">a@example.test</a>'] as $needle) {
            T::check(str_contains($rendered, $needle), 'öffentliche Ausgabe enthält ' . $needle);
        }
        T::check(preg_match('/^\d{4}-\d\d-\d\dT/', (string) $setting('legal_imprint_reviewed_at')) === 1 && $setting('legal_imprint_reviewed_by') === 'pruefer', 'Prüfvermerk: Zeit und Benutzer');
        $reviewLog = $audit('legal.texts.reviewed');
        $meta = json_decode((string) ($reviewLog[0]['metadata'] ?? ''), true);
        T::check(count($reviewLog) === 1 && (int) $reviewLog[0]['user_id'] === 7 && ($meta['types'] ?? null) === ['imprint'] && ($meta['operation'] ?? '') === 'save_publish' && ($meta['user'] ?? '') === 'pruefer', 'Audit-Log: Benutzer, Bereich, Vorgang');
        $reviewMeta = $class->getMethod('getReviewMetadata')->invoke($module, ['legal_imprint_reviewed_at' => '2026-12-13T10:00:00+01:00', 'legal_imprint_reviewed_by' => 'pruefer']);
        T::same(['at' => '2026-12-13T10:00:00+01:00', 'by' => 'pruefer'], $reviewMeta['imprint'], 'Anzeige „geprüft am … von …“ aus den Settings');

        // Bestands-HTML aus dem Ersatzfeld wird beim Speichern zu Blöcken; alter Hinweis fällt weg.
        $result = $module->save(['legal_terms' => '<h2>AGB</h2><p><strong>Technische Vorlage – bitte prüfen:</strong> Die Vorlage …</p><p>§ 1 Geltung</p>', 'legal_reviewed' => '1'], 7);
        $terms = json_decode((string) $setting('legal_terms'), true);
        T::check(($result['success'] ?? false) && array_column($terms['blocks'] ?? [], 'type') === ['header', 'paragraph'] && in_array('AGB: früherer Vorlagen- und Prüfhinweis entfernt', $result['details'], true), 'Bestands-HTML gespeichert als Blöcke, Hinweis entfernt und gemeldet');

        // Zu lang: abgelehnt, nichts geschrieben.
        $result = $module->save(['legal_terms' => '<p>' . str_repeat('x', LegalTextContent::MAX_LENGTH) . '</p>', 'legal_reviewed' => '1'], 7);
        T::check(!$result['success'] && ($result['error_details']['code'] ?? '') === 'legal_sites_content_too_long' && json_decode((string) $setting('legal_terms'), true) == $terms, 'zu langer Text abgelehnt, alter Stand bleibt');

        // Leerer Bereich + „Speichern und Seite erstellen“: keine leere Seite, Hinweis auf die Vorlage.
        $result = $module->save(['legal_revocation' => '{"blocks":[]}', 'publish_type' => 'revocation', 'legal_reviewed' => '1'], 7);
        T::same('legal_page_empty_content', $result['error_details']['code'] ?? '', 'leerer Bereich wird nicht veröffentlicht');

        // Vorlage speichern und alle Seiten erzeugen: mit Haken, Seiten mit EditorJS-Inhalt ohne Hinweis.
        $pdo->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?)')->execute(['legal_profile_company_name', 'Muster GmbH']);
        $result = $module->generateTemplate('privacy', true);
        T::check(($result['success'] ?? false) && !LegalTextContent::isEmpty((string) $setting('legal_privacy')) && json_decode((string) $setting('legal_privacy'), true) !== null, 'Vorlage mit Haken als EditorJS gespeichert');
        $result = $module->createOrUpdateAllPages(7, true);
        T::check($result['success'] ?? false, 'alle Seiten mit Haken erzeugt: ' . (string) ($result['error'] ?? $result['message'] ?? ''));
        foreach (['imprint', 'privacy', 'terms', 'revocation'] as $type) {
            $pageId = (int) $setting($type . '_page_id');
            $content = (string) ($page($pageId)['content'] ?? '');
            T::check($pageId > 0 && is_array(json_decode($content, true)['blocks'] ?? null), $type . ': Seite mit EditorJS-Inhalt');
            T::same([], legalTextForbiddenHints(legalTextPlain($content)), $type . ': Seite ohne Prüf- und Herkunftshinweis');
            T::check(($setting('legal_' . $type . '_reviewed_by') ?? '') === 'pruefer', $type . ': Prüfvermerk gesetzt');
        }
        T::same($stored, $page(1)['content'], 'Impressum: gespeicherter (geprüfter) Text, nicht neu generiert');
        T::same('all', ($last = $audit('legal.texts.reviewed')) !== [] && (json_decode((string) end($last)['metadata'], true)['operation'] ?? '') === 'create_all_pages' ? 'all' : 'x', 'Audit-Log: alle Seiten erzeugt');

        // 4.2.22: „Bereich speichern“ (ohne „Seite aktualisieren“) übernimmt den Text in die zugeordnete Seite; Titel, Slug und Status
        // der Seite bleiben, wie der Betreiber sie gesetzt hat.
        $imprintPage = (int) $setting('imprint_page_id');
        $pdo->prepare('UPDATE cms_pages SET title = ?, slug = ? WHERE id = ?')->execute(['Mein Impressum', 'mein-impressum', $imprintPage]);
        $changedJson = (string) json_encode(['blocks' => [['type' => 'header', 'data' => ['text' => 'Impressum', 'level' => 2]], ['type' => 'paragraph', 'data' => ['text' => 'Neue Anschrift: Nebenstraße 2']]]], JSON_UNESCAPED_UNICODE);
        $result = $module->save(['legal_imprint' => $changedJson, 'imprint_page_id' => (string) $imprintPage, 'legal_reviewed' => '1'], 7);
        T::check($result['success'] ?? false, 'Bereich speichern mit zugeordneter Seite: ' . (string) ($result['error'] ?? $result['message'] ?? ''));
        T::same($setting('legal_imprint'), $page($imprintPage)['content'], 'zugeordnete Seite enthält den gespeicherten Text');
        T::check(str_contains((string) $page($imprintPage)['content'], 'Nebenstraße 2'), 'neuer Text auf der Seite');
        T::same(['Mein Impressum', 'mein-impressum', 'published'], [$page($imprintPage)['title'], $page($imprintPage)['slug'], $page($imprintPage)['status']], 'Titel, Slug und Status der Seite unverändert');
        T::check(in_array('Impressum: Seite „Mein Impressum“ aktualisiert', $result['details'] ?? [], true), 'Meldung nennt die aktualisierte Seite');
        T::same(1, count($audit('legal.page.content_sync')), 'Audit-Eintrag legal.page.content_sync');
        $result = $module->save(['legal_imprint' => $changedJson, 'imprint_page_id' => (string) $imprintPage, 'legal_reviewed' => '1'], 7);
        T::check(in_array('Impressum: Seite „Mein Impressum“ ist bereits aktuell', $result['details'] ?? [], true) && count($audit('legal.page.content_sync')) === 1, 'unveränderter Text: Seite nicht erneut geschrieben');
        // 4.2.22: Abstand, Trenner, Spalten, Bild und Button kommen beim Speichern unverändert in der zugeordneten Seite an.
        $layoutJson = (string) json_encode(['blocks' => [
            ['type' => 'paragraph', 'data' => ['text' => 'Oben']],
            ['type' => 'spacer', 'data' => ['height' => 120]],
            ['type' => 'delimiter', 'data' => ['style' => 'dash', 'lineWidth' => 50, 'lineThickness' => 3]],
            ['type' => 'columns', 'data' => ['cols' => [['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Spalte links']]]], ['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Spalte rechts']]]]]]],
            ['type' => 'image', 'data' => ['file' => ['url' => '/uploads/logo.png'], 'caption' => 'Logo']],
            ['type' => 'button', 'data' => ['text' => 'Kontakt', 'url' => '/kontakt']],
        ]], JSON_UNESCAPED_UNICODE);
        $result = $module->save(['legal_imprint' => $layoutJson, 'imprint_page_id' => (string) $imprintPage, 'legal_reviewed' => '1'], 7);
        $pageBlocks = (array) (json_decode((string) $page($imprintPage)['content'], true)['blocks'] ?? []);
        T::same(['paragraph', 'spacer', 'delimiter', 'columns', 'image', 'button'], array_column($pageBlocks, 'type'), 'Layout-Blöcke in der zugeordneten Seite');
        T::same(120, (int) ($pageBlocks[1]['data']['height'] ?? 0), 'Abstand mit seiner Höhe in der Seite');
        T::check(!array_filter($result['details'] ?? [], static fn ($d): bool => str_contains((string) $d, 'nicht erlaubte Blöcke')), 'keine Meldung „nicht erlaubte Blöcke entfernt“');
        $result = $module->save(['legal_imprint' => $editorJson, 'imprint_page_id' => '0', 'legal_reviewed' => '1'], 7);
        T::check(($result['success'] ?? false) && str_contains((string) $page($imprintPage)['content'], 'Spalte links'), 'Zuordnung entfernt: Seite wird nicht mehr geändert');
    } finally {
        $dbRef->setValue(null, $saved[0]);
        $pageRef->setValue(null, $saved[1]);
        $authRef->setValue(null, $saved[2]);
        $_SESSION = $saved[3] ?? [];
        $optionRef->setValue(null, $saved[4]);
    }
});

T::run('AP-17 / 17.5: Admin-Ansicht und Formulare (EditorJS statt HTML-Textarea, Pflicht-Haken, INFO-7)', static function (): void {
    $view = (string) file_get_contents(ABSPATH . 'admin/views/legal/sites.php');
    $entry = (string) file_get_contents(ABSPATH . 'admin/legal-sites.php');
    $script = (string) file_get_contents(ABSPATH . 'assets/js/admin-legal-sites.js');
    $partial = (string) file_get_contents(ABSPATH . 'admin/views/legal/review-confirmation.php');
    $card = (string) file_get_contents(ABSPATH . 'admin/views/legal/accessibility-card.php');

    T::check(!str_contains($view, '<textarea') && !str_contains($view, 'HTML bearbeiten') && !str_contains($view, 'data-legal-html-source'), 'keine HTML-Textarea mehr für Rechtstexte');
    T::check(str_contains($view, 'data-legal-editor') && str_contains($script, 'window.createCmsEditor(') && str_contains($entry, 'EditorJsService::getInstance()->getPageAssets()'), 'EditorJS über die vorhandene Factory und dieselben Bundles');
    T::check(!str_contains($script, '.innerHTML'), 'Skript schreibt kein innerHTML (Trusted Types)');
    // Im Browserlauf gefunden: requestSubmit() während des abgefangenen submit-Ereignisses verwirft der Browser ohne Meldung.
    T::check(preg_match('/saveEditorsInForm\(form\)\.then\(function \(\) \{\s*(?:\/\/[^\n]*\n\s*)*window\.setTimeout\(function \(\) \{\s*form\.dataset\.legalNativeSubmit = \'1\';\s*if \(submitter/', $script) === 1, 'erneutes Absenden nach dem Speichern der Editoren erst im nächsten Task (setTimeout)');
    T::check(str_contains($partial, '>Rechtstexte geprüft</span>') && str_contains($partial, 'Ich habe die Texte inhaltlich geprüft und an mein Angebot angepasst.') && !preg_match('/data-legal-review-checkbox[^>]*\bchecked\b/', $partial), 'Haken „Rechtstexte geprüft“ mit Hilfe, nicht vorbelegt');
    T::same(3, substr_count($view, "require __DIR__ . '/review-confirmation.php'"), 'Haken an „Alle speichern“, „Alle Seiten erzeugen“ und je Bereich (Schleife)');
    T::same(2, substr_count($card, "require __DIR__ . '/review-confirmation.php'"), 'Haken in der Karte Barrierefreiheit (Prüfung bestätigen, Speichern)');
    T::check(str_contains($view, 'name="publish_type"') && str_contains($view, 'js-legal-load-template') && !str_contains($view, 'name="action" value="generate"'), '„Aus Standardwerten generieren“ lädt nur in den Editor; Veröffentlichen über den Bereich');
    T::check(str_contains($view, 'geprüft am') && str_contains($view, 'data-legal-review-status'), 'Anzeige „geprüft am … von …“ je Bereich');
    T::check(str_contains($view, 'data-detected-value') && str_contains($view, 'data-legal-apply-detected') && str_contains($script, 'data-legal-apply-detected'), 'INFO-7: Vorschlag aus den Einstellungen mit Warnung, Übernahme nur ins Formular');
    T::check(str_contains($entry, "unset(\$payload[CMS_ADMIN_LEGAL_SITES_REVIEW_FIELD])") && str_contains($entry, "=== '1' ? '1' : ''"), 'Eintrag: Haken nur mit Wert 1, nicht in die gespeicherten Eingaben');
});
