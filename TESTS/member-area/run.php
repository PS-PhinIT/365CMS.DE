<?php
/**
 * Mitgliederbereich (TODO-MEMBERDASHBOARD-V4, Paket 1/2, QA-02): Sanitizer, Sprachkatalog, Widget-Vertrag,
 * Layout-Einstellungen, Menübaum, CSRF-Token je Request (MD-04), Benachrichtigungen (MD-17/MD-18),
 * Favoriten (MD-16) sowie Quelltext-Prüfungen für Re-Auth, Landmarks und CSP. Ohne Datenbank: Die
 * Service-Tests nutzen eine SQLite-Attrappe im Speicher.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/member-area/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');
define('SITE_URL', 'https://cms.test');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once ABSPATH . 'member/includes/class-member-controller.php';

use CMS\Database;
use CMS\Member\MemberI18n;
use CMS\Member\MemberSanitizer;
use CMS\Member\PluginDashboardRegistry;
use CMS\MemberArea\MemberController;
use CMS\Services\MemberContentService;
use CMS\Services\MemberService;
use CMS\Services\MessageService;
use CMS\Services\NotificationService;

T::$verbose = in_array('-v', $argv ?? [], true);

/** Quelltext relativ zu CMS/. */
function memberSource(string $relative): string
{
    return (string) file_get_contents(ABSPATH . $relative);
}

/** SQLite-Attrappe mit den Tabellen, die die Member-Services lesen und schreiben. */
function memberTestDatabase(): Database
{
    $db = new class () extends Database {
        public PDO $sqlite;

        public function __construct()
        {
            $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->sqlite->exec('CREATE TABLE cms_user_meta (user_id INTEGER, meta_key TEXT, meta_value TEXT, UNIQUE (user_id, meta_key))');
            $this->sqlite->exec("CREATE TABLE cms_notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, type TEXT DEFAULT 'system', title TEXT,
                message TEXT, url TEXT, group_key TEXT DEFAULT NULL, event_count INTEGER NOT NULL DEFAULT 1, is_read INTEGER NOT NULL DEFAULT 0, read_at TEXT,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
            $this->sqlite->exec("CREATE TABLE cms_posts (id INTEGER PRIMARY KEY, title TEXT, title_en TEXT, slug TEXT, slug_en TEXT, status TEXT,
                author_id INTEGER, published_at TEXT, created_at TEXT, trashed_at TEXT)");
            $this->sqlite->exec('CREATE TABLE cms_favorites (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, post_id INTEGER,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE (user_id, post_id))');
            $this->sqlite->exec("CREATE TABLE cms_comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, user_id INTEGER, content TEXT,
                status TEXT, post_date TEXT)");
            $this->sqlite->exec("CREATE TABLE cms_users (id INTEGER PRIMARY KEY, username TEXT, email TEXT, display_name TEXT, status TEXT DEFAULT 'active')");
            $this->sqlite->exec('CREATE TABLE cms_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, sender_id INTEGER, recipient_id INTEGER, subject TEXT, body TEXT,
                parent_id INTEGER DEFAULT NULL, is_read INTEGER NOT NULL DEFAULT 0, read_at TEXT DEFAULT NULL, deleted_by_sender INTEGER NOT NULL DEFAULT 0,
                deleted_by_recipient INTEGER NOT NULL DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        }

        public function execute(string $sql, array $params = []): \PDOStatement
        {
            $sql = str_replace(['INSERT IGNORE', 'NOW()'], ['INSERT OR IGNORE', "datetime('now')"], $sql);
            $sql = (string) preg_replace('/ON DUPLICATE KEY UPDATE meta_value = VALUES\(meta_value\)/', 'ON CONFLICT (user_id, meta_key) DO UPDATE SET meta_value = excluded.meta_value', $sql);
            $stmt = $this->sqlite->prepare($sql);
            $stmt->execute(array_values($params));

            return $stmt;
        }

        public function get_var(string $query, array $params = []): mixed
        {
            $value = $this->execute($query, $params)->fetchColumn();

            return $value === false ? null : $value;
        }

        public function get_results(string $query, array $params = []): array
        {
            return $this->execute($query, $params)->fetchAll(PDO::FETCH_OBJ);
        }

        public function get_row(string $query, array $params = []): ?object
        {
            return $this->execute($query, $params)->fetch(PDO::FETCH_OBJ) ?: null;
        }

        public function lastInsertId(): int
        {
            return (int) $this->sqlite->lastInsertId();
        }

        public function getPrefix(): string
        {
            return 'cms_';
        }
    };

    (new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db);
    foreach ([MemberService::class, NotificationService::class, MemberContentService::class, MessageService::class] as $class) {
        $service = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($class, 'db'))->setValue($service, $db);
        (new ReflectionProperty($class, 'prefix'))->setValue($service, 'cms_');
        (new ReflectionProperty($class, 'instance'))->setValue(null, $service);
    }

    return $db;
}

/** MemberController ohne Konstruktor (keine Auth-/DB-Abhängigkeiten) mit leerer Registry. */
function memberTestController(): MemberController
{
    $controller = (new ReflectionClass(MemberController::class))->newInstanceWithoutConstructor();
    $registry = (new ReflectionClass(PluginDashboardRegistry::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(MemberController::class, 'registry'))->setValue($controller, $registry);

    return $controller;
}

MemberI18n::reset('de', 'de');

T::run('Sanitizer: Farben, Links, Assets und Anker (MD-14)', static function (): void {
    T::same('#AABBCC', MemberSanitizer::color('#AABBCC'), 'gültige Hex-Farbe bleibt');
    T::same('#4f46e5', MemberSanitizer::color('red; background:url(x)'), 'ungültige Farbe → Standard');
    T::same('/member/profile', MemberSanitizer::link('/member/profile'), 'lokaler Pfad bleibt');
    T::same('/member/dashboard', MemberSanitizer::link('//evil.test/x'), 'protokollrelativer Link → Fallback');
    T::same('/member/dashboard', MemberSanitizer::link('javascript:alert(1)'), 'javascript: → Fallback');
    T::same('https://example.org/a', MemberSanitizer::link('https://example.org/a'), 'https-URL bleibt');
    T::same(null, MemberSanitizer::nullableLink(''), 'leerer Admin-Link → null');
    T::same('', MemberSanitizer::asset('C:\\logo.png'), 'Laufwerkspfad als Asset verworfen');
    T::same('newsletter-widget_1script', MemberSanitizer::anchor('newsletter-widget_1"><script>'), 'Anker auf [a-z0-9_-] reduziert');
    T::same('', MemberSanitizer::notificationUrl('data:text/html,x'), 'Benachrichtigungs-URL: data: verworfen');
    T::same('/member/messages?thread=3', MemberSanitizer::notificationUrl('/member/messages?thread=3'), 'Benachrichtigungs-URL: lokaler Pfad bleibt');
    T::same('Text', MemberSanitizer::text("<b>Text</b>\x07", 10), 'Text ohne Tags und Steuerzeichen');
    T::same('abc', MemberSanitizer::text('abcdef', 3), 'Text gekürzt');
});

T::run('Sanitizer: Profilfelder (MD-09)', static function (): void {
    T::same('1990-02-28', MemberSanitizer::birthDate('1990-02-28'), 'gültiges Geburtsdatum');
    T::same('', MemberSanitizer::birthDate('1990-02-30'), 'ungültiger Kalendertag');
    T::same('', MemberSanitizer::birthDate('28.02.1990'), 'falsches Format');
    T::same('', MemberSanitizer::birthDate(date('Y-m-d', strtotime('+2 days'))), 'Datum in der Zukunft');
    T::same('+49 (0)30 123-45', MemberSanitizer::phone('+49 (0)30 123-45'), 'Telefonnummer mit erlaubten Zeichen');
    T::same('', MemberSanitizer::phone('<script>'), 'Telefonnummer mit Fremdzeichen verworfen');
    T::same('weekly', MemberSanitizer::choice('weekly', MemberService::NOTIFICATION_FREQUENCIES, 'immediate'), 'erlaubte Frequenz');
    T::same('immediate', MemberSanitizer::choice('hourly', MemberService::NOTIFICATION_FREQUENCIES, 'immediate'), 'unbekannte Frequenz → Standard');
    T::same('', MemberSanitizer::profileUrl('ftp://example.org'), 'Profil-URL: ftp verworfen');
});

T::run('Sprachkatalog: jeder member.*-Schlüssel steht in de.yaml und en.yaml (MD-27)', static function (): void {
    $used = [];
    $files = array_merge(glob(ABSPATH . 'member/*.php') ?: [], glob(ABSPATH . 'member/*/*.php') ?: [], glob(ABSPATH . 'core/Member/*.php') ?: [],
        [ABSPATH . 'core/Services/MemberService.php', ABSPATH . 'core/Services/MemberContentService.php']);
    foreach ($files as $file) {
        preg_match_all("/'(member\\.[a-z0-9_.]+[a-z0-9_])'/", (string) file_get_contents($file), $matches);
        $used = array_merge($used, $matches[1]);
    }
    $dynamic = ['member.schluessel'];
    foreach (['notifications.frequency_' => MemberService::NOTIFICATION_FREQUENCIES, 'privacy.visibility_' => ['public', 'members', 'private'],
        'subscription.status_' => ['paid', 'pending', 'cancelled', 'refunded', 'failed']] as $prefix => $values) {
        foreach ($values as $value) {
            $used[] = 'member.' . $prefix . $value;
        }
    }
    $used = array_values(array_filter(array_diff(array_unique($used), $dynamic), static fn (string $key): bool => !str_ends_with($key, '_')));
    T::check(count($used) > 200, 'Templates nutzen member.*-Schlüssel', (string) count($used));

    $catalogs = [];
    foreach (['de', 'en'] as $locale) {
        preg_match_all('/^\s+"(member\.[A-Za-z0-9_.-]+)":\s*"((?:[^"\\\\]|\\\\.)*)"\s*$/m', memberSource('lang/' . $locale . '.yaml'), $matches);
        $catalogs[$locale] = array_combine($matches[1], $matches[2]);
        T::same([], array_values(array_diff($used, array_keys($catalogs[$locale]))), $locale . '.yaml enthält alle verwendeten Schlüssel');
    }
    T::same([], array_values(array_diff(array_keys($catalogs['de']), array_keys($catalogs['en']))), 'de.yaml und en.yaml haben dieselben member.*-Schlüssel');
    T::check(!in_array('', $catalogs['en'], true), 'en.yaml ohne leere Werte');
});

T::run('Sprachhelfer: Platzhalter, Sprache der Anfrage, Datumsformat', static function (): void {
    MemberI18n::reset('de', 'de');
    T::same('Willkommen zurück, Ada!', MemberI18n::t('member.dashboard.greeting_default', ['name' => 'Ada']), 'Deutsch mit Platzhalter');
    MemberI18n::reset('de', 'en');
    T::same('Welcome back, Ada!', MemberI18n::t('member.dashboard.greeting_default', ['name' => 'Ada']), 'Englisch über Katalog');
    T::same('en', MemberI18n::locale(), 'Sprache der Anfrage');
    T::same('member.unbekannt', MemberI18n::t('member.unbekannt'), 'unbekannter Schlüssel bleibt Schlüssel');
    MemberI18n::reset('de', 'de');
    T::same('05.03.2026 14:07', MemberI18n::formatDate('2026-03-05 14:07:00'), 'Datum de mit Uhrzeit');
    T::same('–', MemberI18n::formatDate('0000-00-00 00:00:00'), 'Nulldatum → –');
    T::same('vor 2 Std.', MemberI18n::relative((string) (time() - 7200)), 'relative Zeit');
    $header = memberSource('member/partials/header.php');
    T::check(str_contains($header, '<html lang="<?= $e($htmlLang) ?>">') && str_contains($header, '$htmlLang = MemberI18n::locale();'), '<html lang> aus der Sprache der Anfrage');
});

T::run('Widget-Vertrag: html und anchor aus der Registry (MD-20, NL-15)', static function (): void {
    $html = '<section class="card cms-nl-widget" id="newsletter"><h2>Newsletter</h2></section>';
    $widget = MemberController::sanitizeDashboardWidget([
        'plugin' => 'cms-newsletter', 'slug' => 'newsletter', 'title' => '<b>News</b>', 'html' => $html,
        'anchor' => 'news letter"<x>', 'badge' => 'Neu', 'admin_link' => '/admin/newsletter', 'color' => 'blue',
    ]);
    T::same($html, $widget['html'] ?? null, 'html wird unverändert durchgereicht');
    T::same('newsletterx', $widget['anchor'], 'anchor bereinigt');
    T::same('News', $widget['title'], 'Titel ohne Tags');
    T::same('Neu', $widget['badge'], 'badge übernommen');
    T::same('/admin/newsletter', $widget['admin_link'], 'admin_link übernommen');
    T::same('#4f46e5', $widget['color'], 'ungültige Farbe → Standard');
    T::check(!array_key_exists('html', MemberController::sanitizeDashboardWidget(['title' => 'A', 'html' => '  '])), 'leeres html entfällt');
    T::check(!array_key_exists('html', MemberController::sanitizeDashboardWidget(['title' => 'A', 'html' => ['x']])), 'html muss String sein');

    $dashboard = memberSource('member/dashboard.php');
    T::check(str_contains($dashboard, '<div class="member-widget member-widget--custom h-100">') && str_contains($dashboard, '<?= $widget[\'html\'] ?>'),
        'Dashboard gibt html ohne eigenes id-Attribut im Container aus');
    T::check(str_contains($dashboard, "\$widget['badge']") && str_contains($dashboard, "\$widget['admin_link']"), 'Kachel zeigt badge und admin_link');
    T::check(strpos($dashboard, '$controller->getDashboardData()') < strpos($dashboard, "include __DIR__ . '/partials/header.php'"),
        'Dashboard-Daten (inkl. Widget-Callbacks und deren Flash) vor header.php/alerts.php');
});

T::run('Layout-Einstellungen: section_order, dashboard_columns, widgets (MD-19)', static function (): void {
    T::same(['quick_start', 'plugins', 'stats', 'widgets'], MemberController::normalizeSectionOrder('plugins,stats,widgets'), 'Schnellstart vorne ergänzt');
    T::same(['quick_start', 'stats', 'widgets', 'plugins'], MemberController::normalizeSectionOrder('stats,foo,stats'), 'unbekannte und doppelte Werte entfallen');
    T::same('col-12', MemberController::widgetColumnClass(1), '1 Spalte');
    T::same('col-12 col-sm-6 col-xl-3', MemberController::widgetColumnClass(9), 'mehr als 4 → 4 Spalten');
    $dashboard = memberSource('member/dashboard.php');
    T::check(str_contains($dashboard, "\$widgetOn('quick_links')") && str_contains($dashboard, "\$widgetOn('statistics')"), 'Allowlist steuert Schnellzugriff und Kennzahlen');
    T::check(str_contains($dashboard, "foreach ((array) (\$layout['section_order'] ?? []) as \$section)"), 'Bereiche in gespeicherter Reihenfolge');
    $module = memberSource('admin/modules/member/MemberDashboardModule.php');
    T::check(str_contains($module, "array_key_exists('member_dashboard_widgets', \$settings)"), 'nie gespeicherte Allowlist = alle Kern-Widgets');
});

T::run('Menü: Gruppen, Priorität und Unterpunkte (MD-21)', static function (): void {
    $tree = memberTestController()->buildMenuTree([
        ['slug' => 'plugin_jobs', 'label' => 'Jobs', 'url' => '/member/plugin/jobs', 'category' => 'plugins', 'priority' => 20],
        ['slug' => 'admin', 'label' => 'Admin', 'url' => '/admin', 'category' => 'admin', 'priority' => 0],
        ['slug' => 'plugin_jobs-mine', 'label' => 'Meine Jobs', 'url' => '/member/plugin/jobs-mine', 'category' => 'plugins', 'parent_slug' => 'jobs'],
        ['slug' => 'plugin_alpha', 'label' => 'Alpha', 'url' => '/member/plugin/alpha', 'category' => 'plugins', 'priority' => 10],
        ['slug' => 'profile', 'label' => 'Profil', 'url' => '/member/profile', 'category' => 'core', 'priority' => 10],
        ['slug' => 'x', 'label' => 'Böse', 'url' => 'javascript:alert(1)', 'category' => 'core', 'priority' => 5],
    ], 'plugin_jobs-mine');
    T::same(['x', 'profile', 'plugin_alpha', 'plugin_jobs', 'admin'], array_column($tree, 'slug'), 'Reihenfolge: Gruppe, dann Priorität');
    T::same('#', $tree[0]['url'], 'unsicherer Menülink → #');
    $jobs = $tree[3];
    T::same(['plugin_jobs-mine'], array_column($jobs['children'], 'slug'), 'Unterpunkt über parent_slug');
    T::check(!empty($jobs['expanded']) && !empty($jobs['children'][0]['active']), 'aktiver Unterpunkt klappt Elterneintrag auf');
});

T::run('CSRF: ein Token je Aktion und Request (MD-04)', static function (): void {
    $_SESSION = [];
    $controller = memberTestController();
    $tokens = [];
    for ($i = 0; $i < 40; $i++) {
        $tokens[] = $controller->csrfToken('media_action');
    }
    T::same(1, count(array_unique($tokens)), '40 Formulare teilen sich ein Token');
    T::check(\CMS\Security::instance()->verifyToken($tokens[0], 'member_media_action'), 'Token der ersten Zeile bleibt gültig');
    T::check(!\CMS\Security::instance()->verifyToken($tokens[0], 'member_media_action'), 'Token ist danach verbraucht (Einmal-Token)');
    $media = memberSource('member/media.php');
    T::same(0, substr_count($media, "csrfToken('media_action')") - 1, 'media.php erzeugt das Token genau einmal');
});

T::run('Benachrichtigungen: anlegen, Einstellungen, gelesen markieren (MD-17, MD-18)', static function (): void {
    $db = memberTestDatabase();
    $service = NotificationService::getInstance();
    $first = $service->create(7, 'system', 'Willkommen', 'Hallo', '/member/profile');
    $second = $service->create(7, 'message', '<b>Neue Nachricht</b>', '', 'javascript:alert(1)');
    T::check($first > 0 && $second > $first, 'Benachrichtigungen angelegt');
    T::same(0, $service->create(7, 'spam', 'x'), 'unbekannter Typ abgelehnt');
    T::same(0, $service->create(7, 'event', ''), 'leerer Titel und Text abgelehnt');
    $row = $db->get_row('SELECT * FROM cms_notifications WHERE id = ?', [$second]);
    T::same(['Neue Nachricht', null], [$row->title ?? '', $row->url], 'Titel ohne Tags, unsichere URL verworfen');

    MemberService::getInstance()->updateNotificationPreferences(7, ['notify_messages' => false, 'notification_frequency' => 'hourly', 'evil' => 1]);
    MemberService::getInstance()->flushUserMetaCache();
    $prefs = MemberService::getInstance()->getNotificationPreferences(7);
    T::same([false, 'immediate', false], [$prefs['notify_messages'], $prefs['notification_frequency'], array_key_exists('evil', $prefs)], 'Einstellungen per Allowlist gespeichert');
    T::same(0, $service->create(7, 'message', 'Abbestellt'), 'abbestellter Typ wird nicht angelegt');
    T::check($service->create(7, 'system', 'System immer') > 0, 'Systemmeldung trotz Abbestellung');

    T::same(3, $service->countUnread(7), 'drei ungelesen');
    T::check($service->markRead(7, $first), 'eine als gelesen markiert');
    T::check(!$service->markRead(8, $second), 'fremde Benachrichtigung nicht markierbar');
    T::check(!$service->markRead(7, $first), 'bereits gelesene liefert false');
    T::same(2, $service->markAllRead(7), 'alle übrigen als gelesen markiert');
    T::same(0, $service->countUnread(7), 'keine ungelesen');
    $recent = $service->getRecent(7, 10);
    T::check(count($recent) === 3 && $recent[0]->is_read === true && is_string($recent[0]->created_at), 'getRecent liefert typisierte Objekte');
    T::same([], $service->getRecent(7, 10, true), 'unreadOnly liefert nur ungelesene');

    $page = memberSource('member/notifications.php');
    T::check(str_contains($page, 'notification_mark_read') && str_contains($page, 'notifications_mark_all_read') && str_contains($page, "csrfToken('notifications_read')"),
        'Seite bietet „gelesen“ und „alle gelesen“ mit CSRF-Token');
    T::check(str_contains(memberSource('member/includes/class-member-controller.php'), "verifyCsrf('notifications_read')"), 'Controller prüft das Token der Lese-Aktionen');
});

T::run('Favoriten: Titel, Permalink, merken und entfernen (MD-16)', static function (): void {
    $db = memberTestDatabase();
    $db->execute("INSERT INTO cms_posts (id, title, slug, status, author_id, published_at, created_at) VALUES
        (1, 'Erster Beitrag', 'erster-beitrag', 'published', 3, '2026-01-02 10:00:00', '2026-01-02 10:00:00'),
        (2, 'Entwurf', 'entwurf', 'draft', 3, NULL, '2026-01-03 10:00:00')");
    $service = MemberContentService::getInstance();
    T::check($service->toggleFavorite(5, 1), 'veröffentlichter Beitrag gemerkt');
    T::check(!$service->toggleFavorite(5, 2), 'Entwurf lässt sich nicht merken');
    $favorites = $service->getFavoritePosts(5);
    T::same(1, count($favorites), 'eine Favoritenzeile');
    T::same(['Erster Beitrag', '/blog/erster-beitrag', 1], [$favorites[0]['title'], $favorites[0]['url'], $favorites[0]['post_id']], 'Titel und Permalink aus posts');
    T::same(['favorites' => 1, 'comments' => 0, 'posts' => 0], $service->getContentStats(5), 'Zähler für Mitglied 5');
    T::same(1, $service->getContentStats(3)['posts'], 'Beitragszähler zählt nur veröffentlichte');
    T::check(!$service->toggleFavorite(5, 1), 'erneutes Umschalten entfernt');
    T::check(!$service->removeFavorite(5, 1), 'Entfernen ohne Eintrag liefert false');

    // Audit 4.3 QUER-04: geplanter Beitrag (published mit Datum in der Zukunft) ist nicht merkbar und erscheint nicht.
    $future = date('Y-m-d H:i:s', time() + 86400);
    $db->execute("INSERT INTO cms_posts (id, title, slug, status, author_id, published_at, created_at) VALUES (3, 'Sperrfrist', 'sperrfrist', 'published', 3, ?, ?)", [$future, $future]);
    T::check(!$service->toggleFavorite(5, 3), 'geplanter Beitrag lässt sich nicht merken');
    $db->execute('INSERT INTO cms_favorites (user_id, post_id) VALUES (5, 3)');
    T::same([], $service->getFavoritePosts(5), 'geplanter Beitrag erscheint nicht in der Merkliste (z. B. vor der Umplanung gemerkt)');
    T::same(0, $service->getContentStats(5)['favorites'], 'und zählt nicht');
    $db->execute('UPDATE cms_posts SET published_at = ? WHERE id = 3', [date('Y-m-d H:i:s', time() - 60)]);
    T::same(['Sperrfrist'], array_column($service->getFavoritePosts(5), 'title'), 'nach Erreichen des Datums sichtbar');
    $db->execute('DELETE FROM cms_favorites WHERE post_id = 3');

    $db->execute("INSERT INTO cms_comments (post_id, user_id, content, status, post_date) VALUES (1, 5, '<p>Guter <b>Beitrag</b></p>', 'approved', '2026-02-01 08:00:00'),
        (1, 5, 'Spam', 'spam', '2026-02-02 08:00:00')");
    $comments = $service->getRecentComments(5);
    T::same(1, count($comments), 'nur freigegebene/offene Kommentare');
    T::same(['Guter Beitrag', 'Erster Beitrag', '/blog/erster-beitrag'], [$comments[0]['content'], $comments[0]['post_title'], $comments[0]['post_url']], 'Kommentar mit Beitragstitel und Link');

    $controller = memberSource('member/includes/class-member-controller.php');
    T::check(str_contains($controller, "verifyCsrf('favorites_action')") && str_contains($controller, "Security::safeLocalPath((string)(\$_POST['return_to']"), 'Merken/Entfernen mit CSRF und lokalem Rücksprung');
});

T::run('Sicherheit: Re-Auth, Login-Weiterleitung, kein SQL im Controller (MD-01, MD-10, MD-11, MD-12)', static function (): void {
    $controller = memberSource('member/includes/class-member-controller.php');
    T::check(preg_match("/in_array\\(\\\$action, \\['totp_start', 'totp_disable', 'backup_generate', 'passkey_register', 'passkey_delete', 'sessions_revoke_all', 'sso_link', 'sso_unlink'\\], true\\)\\)\\s*\\{\\s*\\\$currentPassword = [^;]+;\\s*\\\$reauth/", $controller) === 1,
        'passkey_delete und SSO-Verknüpfen/-Trennen verlangen das aktuelle Passwort');
    // 4.1.0 (1c): Die frische Microsoft-Anmeldung ersetzt das Passwort nur beim Hinzufügen eines Faktors.
    T::check(str_contains($controller, "\$currentPassword === '' && in_array(\$action, ['totp_start', 'passkey_register'], true) && EntraSsoService::isFreshSsoSession(\$userId)"),
        'SSO-Re-Auth nur für totp_start und passkey_register');
    T::check(preg_match("/privacy_delete_request'\\) \\{.*?verifyCurrentPassword/s", $controller) === 1, 'Löschantrag verlangt das aktuelle Passwort');
    T::check(str_contains(memberSource('member/privacy.php'), 'name="current_password"'), 'Löschformular hat ein Passwortfeld');
    T::check(str_contains($controller, "CmsAuthPageService::getInstance()->getPublicPath('login'") && !str_contains($controller, "'Location: /login"), 'Login-Weiterleitung über CmsAuthPageService');
    T::check(preg_match('/\b(SELECT|INSERT INTO|UPDATE \{|DELETE FROM)\b/', $controller) !== 1, 'kein SQL im MemberController');
    T::check(!str_contains(memberSource('core/Routing/MemberRouter.php'), 'CMSv2'), 'MemberRouter ohne @package CMSv2');
});

T::run('Oberfläche: Landmarks, Meldungen, CSP (UI-01, UI-08, UI-16, UI-12)', static function (): void {
    $header = memberSource('member/partials/header.php');
    T::check(strpos($header, 'class="member-skip-link" href="#main-content"') < strpos($header, "doAction('body_start')"), 'Skip-Link als erstes Element im body');
    T::check(str_contains($header, '<main id="main-content"') && str_contains($header, '<h1 class="page-title'), 'main-Landmark und Seitentitel als h1');
    T::check(str_contains($header, '<button type="button" class="nav-link d-flex lh-1 text-reset p-0 member-user-toggle" data-bs-toggle="dropdown" aria-expanded="false"'), 'Benutzermenü als Button');
    T::check(str_contains(memberSource('member/partials/sidebar.php'), '<nav class="member-nav" aria-label='), 'Sidebar-Navigation als nav');
    $alerts = memberSource('member/partials/alerts.php');
    T::check(str_contains($alerts, "? 'alert' : 'status'") && str_contains($alerts, '<button type="button" class="btn-close"'), 'Erfolg mit role=status, Schließen als Button');
    T::check(!str_contains(memberSource('member/partials/footer.php'), '$inlineJs'), 'kein ungenutzter Inline-Script-Block');

    foreach (array_merge(glob(ABSPATH . 'member/*.php') ?: [], glob(ABSPATH . 'member/partials/*.php') ?: []) as $file) {
        $source = (string) file_get_contents($file);
        $name = substr($file, strlen(ABSPATH));
        if (in_array($name, ['member/plugin-section.php', 'member/partials/plugin-not-found.php'], true)) {
            continue;
        }
        T::check(preg_match('/\sstyle="/', $source) !== 1, $name . ': keine style-Attribute');
        T::check(preg_match('/\son[a-z]+="/', $source) !== 1, $name . ': keine on*-Handler');
    }
    foreach (array_merge([ABSPATH . 'assets/js/member-dashboard.js'], glob(ABSPATH . 'assets/js/member/*.js') ?: []) as $file) {
        T::check(!str_contains((string) file_get_contents($file), 'window.alert'), basename($file) . ': keine window.alert-Meldungen');
    }
    $css = memberSource('assets/css/member-dashboard.css');
    T::check(str_contains($css, 'prefers-reduced-motion') && str_contains($css, ':focus-visible') && !str_contains($css, 'filepond'), 'CSS: Fokus, reduzierte Bewegung, tote Regel entfernt');
    T::check(preg_match('/rgb\(99 102 241/', $css) !== 1 && !str_contains($css, 'max-width: 1024px'), 'CSS: keine festen Indigo-Werte, Bootstrap-Breakpoints');
});


T::run('Audit 4.3.6 AUTH-05: Passkey-Registrierungs-Challenge gilt höchstens fünf Minuten', static function (): void {
    $now = 1_800_000_000;
    $session = static fn (mixed $challenge, mixed $at): array => ['member_passkey_challenge' => $challenge, 'member_passkey_challenge_at' => $at];
    T::same(300, MemberController::PASSKEY_REGISTRATION_CHALLENGE_TTL, 'Gültigkeit wie die Login-Challenge (300 s)');
    T::same('abc', MemberController::passkeyRegistrationChallenge($session('abc', $now), $now), 'frisch ausgestellt: gültig');
    T::same('abc', MemberController::passkeyRegistrationChallenge($session('abc', $now - 300), $now), 'genau 300 s alt: gültig');
    T::same('', MemberController::passkeyRegistrationChallenge($session('abc', $now - 301), $now), '301 s alt: abgelaufen');
    T::same('', MemberController::passkeyRegistrationChallenge($session('abc', $now - 86400), $now), 'einen Tag alt (offener Tab): abgelaufen');
    T::same('', MemberController::passkeyRegistrationChallenge(['member_passkey_challenge' => 'abc'], $now), 'ohne Zeitstempel (Sitzung vor dem Update): abgelaufen');
    T::same('', MemberController::passkeyRegistrationChallenge($session('abc', $now + 60), $now), 'Zeitstempel in der Zukunft: abgelehnt');
    T::same('', MemberController::passkeyRegistrationChallenge($session('abc', (string) $now), $now), 'Zeitstempel kein int: abgelehnt');
    T::same('', MemberController::passkeyRegistrationChallenge($session('', $now), $now), 'leere Challenge: abgelehnt');

    // Einbindung: Ausstellen setzt den Zeitstempel, der Handler prüft über die Funktion und räumt beide Schlüssel ab.
    $source = (string) file_get_contents(ABSPATH . 'member/includes/class-member-controller.php');
    T::check(preg_match('/\$_SESSION\[\'member_passkey_challenge\'\] = [^;]+;\s*\$_SESSION\[\'member_passkey_challenge_at\'\] = time\(\);/', $source) === 1, 'Ausstellen speichert den Zeitpunkt');
    $use = strpos($source, '$challenge = self::passkeyRegistrationChallenge($_SESSION, time());');
    $process = strpos($source, 'WebAuthnAdapter::instance()->processRegistration(');
    T::check($use !== false && $process !== false && $use < $process, 'Registrierung prüft das Alter vor der Verarbeitung');
    T::check(substr_count($source, "unset(\$_SESSION['member_passkey_challenge'], \$_SESSION['member_passkey_challenge_at']);") >= 2, 'abgelaufene und verbrauchte Challenge werden entfernt');
    T::check(!str_contains($source, "(string)(\$_SESSION['member_passkey_challenge'] ?? '')"), 'kein ungeprüfter Zugriff auf die Challenge mehr');
});

/** Konten und Nachrichten für die Nachrichten-Tests (Audit 4.3.6, ACCESS-03/04). */
function memberMessageFixture(Database $db): void
{
    $db->execute("INSERT INTO cms_users (id, username, email, display_name, status) VALUES
        (1, 'mem1', 'mem1@example.test', 'Mitglied Eins', 'active'),
        (2, 'mem2', 'mem2@example.test', 'Anzeige Zwei', 'active'),
        (3, 'mem3', 'mem3@example.test', 'Mitglied Drei', 'active'),
        (4, 'geheimname', 'versteckt@example.test', 'Verdeckte Person', 'active'),
        (5, 'gesperrt', 'gesperrt@example.test', 'Gesperrt', 'inactive')");
    MemberService::getInstance()->updatePrivacySettings(4, ['profile_visibility' => 'private', 'show_email' => false]);
    MemberService::getInstance()->flushUserMetaCache();
}

T::run('Audit 4.3.6 ACCESS-04: Thread öffnen markiert die eigenen Nachrichten als gelesen', static function (): void {
    $db = memberTestDatabase();
    memberMessageFixture($db);
    $db->execute("INSERT INTO cms_messages (id, sender_id, recipient_id, subject, body, parent_id) VALUES
        (1, 2, 1, 'Hallo', 'Erste', NULL), (2, 1, 2, 'Hallo', 'Antwort', 1), (3, 2, 1, 'Hallo', 'Nochmal', 1), (4, 3, 1, 'Anderes', 'Fremder Thread', NULL)");
    $service = MessageService::getInstance();
    T::same(3, $service->getUnreadCount(1), 'vorher: drei ungelesen für mem1');
    T::same([], $service->getThread(1, 3), 'Unbeteiligter sieht den Thread nicht');
    T::same(3, $service->getUnreadCount(1), 'Aufruf durch Unbeteiligten markiert nichts');
    T::same(3, count($service->getThread(1, 1, false)), 'ohne Markieren: Verlauf geladen');
    T::same(3, $service->getUnreadCount(1), 'markRead=false lässt den Zähler stehen');
    T::same(3, count($service->getThread(1, 1)), 'Thread geöffnet');
    T::same(1, $service->getUnreadCount(1), 'nach dem Öffnen: nur der andere Thread ungelesen');
    $rows = $db->get_results('SELECT id, is_read, read_at FROM cms_messages ORDER BY id');
    T::same([1, 0, 1, 0], array_map(static fn (object $r): int => (int) $r->is_read, $rows), 'nur an mem1 gerichtete Nachrichten dieses Threads gelesen');
    T::check($rows[0]->read_at !== null && $rows[1]->read_at === null, 'read_at gesetzt');
    T::same(0, $service->markThreadRead(1, 1), 'erneutes Öffnen ändert nichts');
    T::check(!method_exists($service, 'getMessage'), 'ungenutztes getMessage() entfernt');
});

T::run('Audit 4.3.6 ACCESS-03: Empfänger nur per Benutzername, private Profile erst nach Kontakt (F8-9)', static function (): void {
    $db = memberTestDatabase();
    memberMessageFixture($db);
    $members = MemberService::getInstance();
    T::same(2, $members->resolveMessageRecipientId('mem2', 1), 'Benutzername wird aufgelöst');
    T::same(0, $members->resolveMessageRecipientId('mem2@example.test', 1), 'E-Mail-Adresse wird nicht aufgelöst');
    T::same(0, $members->resolveMessageRecipientId('Anzeige Zwei', 1), 'Anzeigename wird nicht aufgelöst');
    T::same(0, $members->resolveMessageRecipientId('2', 1), 'Konto-ID wird nicht aufgelöst');
    T::same(0, $members->resolveMessageRecipientId('versteckt@example.test', 1), 'E-Mail eines privaten Kontos: 0 wie unbekannt');
    T::same(0, $members->resolveMessageRecipientId('gibtsnicht@example.test', 1), 'unbekannte Adresse: 0');
    T::same(0, $members->resolveMessageRecipientId('geheimname', 1), 'privates Profil ohne vorherigen Kontakt: 0');
    T::same(0, $members->resolveMessageRecipientId('gesperrt', 1), 'inaktives Konto: 0');
    T::same(0, $members->resolveMessageRecipientId('mem1', 1), 'an sich selbst: 0');

    $db->execute("INSERT INTO cms_messages (sender_id, recipient_id, subject, body) VALUES (4, 1, 'Hallo', 'Ich schreibe zuerst')");
    T::check(MessageService::getInstance()->hasPriorContact(1, 4), 'vorheriger Kontakt erkannt');
    T::same(4, $members->resolveMessageRecipientId('geheimname', 1), 'privates Profil nach Kontakt erreichbar');
    T::same(0, $members->resolveMessageRecipientId('geheimname', 3), 'für andere ohne Kontakt weiterhin nicht');
    T::same(0, $members->resolveMessageRecipientId('geheimname'), 'ohne Absender nie');
    T::same(4, MessageService::getInstance()->getThreadPartner(1, 1), 'Antwort: Gesprächspartner aus dem Thread');
    T::same(null, MessageService::getInstance()->getThreadPartner(1, 3), 'Unbeteiligter hat keinen Gesprächspartner');

    $controller = memberSource('member/includes/class-member-controller.php');
    T::check(!str_contains($controller, 'ctype_digit($recipientInput)'), 'Controller nimmt keine rohe Konto-ID mehr an');
    T::check(str_contains($controller, "resolveMessageRecipientId(trim((string)(\$_POST['recipient'] ?? '')), \$userId)") && str_contains($controller, "getThreadPartner(\$parentId, \$userId)"),
        'neue Nachricht per Benutzername mit Absender, Antwort an den Gesprächspartner');
    T::check(!str_contains(memberSource('member/messages.php'), 'name="recipient" value='), 'Antwortformular sendet keinen Empfänger mit');
});

// ───────────────── Teil 2: Wegwerf-Installation (Audit 4.3.6, ACCESS-03/04/05) ─────────────────

require_once dirname(__DIR__) . '/lib/ThrowawaySite.php';
if (!ThrowawaySite::available()) {
    T::info(ThrowawaySite::skipNotice());
    T::finish();
}

$site = ThrowawaySite::create('ma', 'Admin-Mitglied-2026!x');
$pw = 'Mitglied-Passwort-2026!x';
$ids = [];
foreach ([['mem1', 'Mitglied Eins'], ['mem2', 'Mitglied Zwei'], ['mem3', 'Mitglied Drei'], ['geheimname', 'Verdeckte Person']] as [$name, $display]) {
    $ids[$name] = $site->addUser($name, ($name === 'geheimname' ? 'versteckt' : $name) . '@example.test', $pw, 'member', $display);
}
$site->pdo->prepare("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES (?, 'privacy_settings', ?)")
    ->execute([$ids['geheimname'], json_encode(['profile_visibility' => 'private', 'show_email' => false, 'show_activity' => false, 'public_profile_fields' => []])]);

/** Sendet als angemeldetes Konto eine Nachricht über das Formular; liefert Status, Ziel und die Meldung der Folgeseite. */
function memberSend(ThrowawaySite $site, string $jar, array $fields): array
{
    $page = $site->request('/member/messages', $jar);
    preg_match('/name="action" value="message_send">\s*<input type="hidden" name="csrf_token" value="([^"]+)"/', $page['body'], $m);
    $post = $site->request('/member/messages', $jar, ['action' => 'message_send', 'csrf_token' => $m[1] ?? ''] + $fields);
    preg_match('/^Location:\s*(\S+)/mi', $post['headers'], $loc);
    $next = $site->request((string) ($loc[1] ?? '/member/messages'), $jar);
    preg_match('/<div class="alert alert-(\w+)[^"]*member-flash"[^>]*>(.*?)<button/s', $next['body'], $flash);

    return ['status' => $post['status'], 'location' => (string) ($loc[1] ?? ''), 'flash' => trim(strip_tags((string) ($flash[2] ?? ''))), 'type' => (string) ($flash[1] ?? ''), 'page' => $next['body']];
}

function memberCount(ThrowawaySite $site, string $where, array $params = []): int
{
    $stmt = $site->pdo->prepare('SELECT COUNT(*) FROM cms_messages WHERE ' . $where);
    $stmt->execute($params);

    return (int) $stmt->fetchColumn();
}

T::run('E2E ACCESS-03: E-Mail, Konto-ID und private Profile ergeben dieselbe Rückmeldung, ohne Zustellung', static function () use ($site, $pw, $ids): void {
    $jar = $site->login('mem1', $pw);
    T::check($jar !== null, 'Anmeldung als mem1');
    if ($jar === null) {
        return;
    }
    $probes = [
        'E-Mail eines privaten Kontos' => 'versteckt@example.test',
        'unbekannte E-Mail' => 'gibtsnicht@example.test',
        'Konto-ID' => (string) $ids['mem2'],
        'Benutzername eines privaten Kontos ohne Kontakt' => 'geheimname',
        'unbekannter Benutzername' => 'niemand',
    ];
    $flashes = [];
    foreach ($probes as $label => $recipient) {
        $r = memberSend($site, $jar, ['recipient' => $recipient, 'subject' => 'Probe', 'body' => 'x']);
        T::same([303, '/member/messages'], [$r['status'], $r['location']], $label . ': Weiterleitung wie bei Erfolg');
        $flashes[$label] = $r['type'] . ':' . $r['flash'];
        T::check(!str_contains($r['page'], 'Verdeckte Person') && !str_contains($r['page'], 'geheimname'), $label . ': kein Anzeige- oder Benutzername des privaten Kontos in der Liste');
    }
    T::same(1, count(array_unique($flashes)), 'alle Proben: dieselbe Meldung', json_encode($flashes, JSON_UNESCAPED_UNICODE));
    T::check(str_starts_with((string) reset($flashes), 'success:') && str_contains((string) reset($flashes), 'sofern'), 'Meldung „gesendet, sofern …“', (string) reset($flashes));
    T::same(0, memberCount($site, 'sender_id = ?', [$ids['mem1']]), 'keine der Proben wurde zugestellt');

    $ok = memberSend($site, $jar, ['recipient' => 'mem2', 'subject' => 'Hallo', 'body' => 'Echte Nachricht']);
    T::same($flashes['unbekannte E-Mail'], $ok['type'] . ':' . $ok['flash'], 'erfolgreicher Versand: dieselbe Meldung');
    T::same(1, memberCount($site, 'sender_id = ? AND recipient_id = ?', [$ids['mem1'], $ids['mem2']]), 'Benutzername: zugestellt');

    // Vorheriger Kontakt: das private Konto schreibt zuerst, danach ist es für mem1 erreichbar.
    $secret = $site->login('geheimname', $pw);
    T::check($secret !== null, 'Anmeldung als privates Konto');
    memberSend($site, (string) $secret, ['recipient' => 'mem1', 'subject' => 'Kontakt', 'body' => 'Hallo mem1']);
    T::same(1, memberCount($site, 'sender_id = ? AND recipient_id = ?', [$ids['geheimname'], $ids['mem1']]), 'privates Konto schreibt mem1');
    memberSend($site, $jar, ['recipient' => 'geheimname', 'subject' => 'Antwort', 'body' => 'Neue Nachricht nach Kontakt']);
    T::same(1, memberCount($site, 'sender_id = ? AND recipient_id = ?', [$ids['mem1'], $ids['geheimname']]), 'nach vorherigem Kontakt zugestellt');

    // Antwort im Thread: ein untergeschobener Empfänger zählt nicht.
    $threadId = (int) $site->pdo->query('SELECT id FROM cms_messages WHERE sender_id = ' . $ids['geheimname'] . ' ORDER BY id LIMIT 1')->fetchColumn();
    $reply = memberSend($site, $jar, ['parent_id' => (string) $threadId, 'recipient' => (string) $ids['mem3'], 'subject' => 'Re', 'body' => 'Antwort im Thread']);
    T::same('/member/messages?thread=' . $threadId, $reply['location'], 'Antwort leitet in den Thread');
    T::same(0, memberCount($site, 'recipient_id = ?', [$ids['mem3']]), 'kein Versand an den untergeschobenen Empfänger');
    T::same(1, memberCount($site, 'sender_id = ? AND recipient_id = ? AND parent_id = ?', [$ids['mem1'], $ids['geheimname'], $threadId]), 'Antwort an den Gesprächspartner');
});

T::run('E2E ACCESS-04: Thread öffnen setzt gelesen, Zähler sinkt', static function () use ($site, $pw, $ids): void {
    $jar = $site->login('mem2', $pw);
    T::check($jar !== null, 'Anmeldung als mem2');
    $id = (int) $site->pdo->query('SELECT id FROM cms_messages WHERE recipient_id = ' . $ids['mem2'] . ' ORDER BY id LIMIT 1')->fetchColumn();
    T::check($id > 0, 'Nachricht an mem2 vorhanden');
    T::same(1, memberCount($site, 'recipient_id = ? AND is_read = 0', [$ids['mem2']]), 'vorher ungelesen');
    $page = $site->request('/member/messages?thread=' . $id, (string) $jar);
    T::check($page['status'] === 200 && str_contains($page['body'], 'Echte Nachricht'), 'Thread angezeigt', (string) $page['status']);
    T::same(0, memberCount($site, 'recipient_id = ? AND is_read = 0', [$ids['mem2']]), 'nachher gelesen (Zähler „ungelesene Nachrichten“ 0)');
    T::same(1, memberCount($site, 'id = ? AND read_at IS NOT NULL', [$id]), 'read_at gesetzt');
    T::same(2, memberCount($site, 'recipient_id = ? AND is_read = 0', [$ids['geheimname']]), 'Nachrichten an ein anderes Konto bleiben ungelesen, bis es den Thread öffnet');
});

T::run('E2E ACCESS-05: /api/v1/pages/<slug> ohne interne Spalten für Mitglieder', static function () use ($site, $pw): void {
    $site->pdo->prepare("INSERT INTO cms_pages (title, slug, content, status, author_id, page_meta_json, review_due_at, published_at, created_at, updated_at)
        VALUES ('Öffentlich', 'oeffentlich', '<p>Inhalt</p>', 'published', 1, '{\"geheim\":1}', NOW() + INTERVAL 30 DAY, NOW() - INTERVAL 1 HOUR, NOW(), NOW())")->execute();
    $jar = $site->login('mem3', $pw);
    T::check($jar !== null, 'Anmeldung als Mitglied');
    $r = $site->request('/api/v1/pages/oeffentlich', (string) $jar);
    T::same(200, $r['status'], 'HTTP 200');
    $data = (array) (json_decode($r['body'], true)['data'] ?? []);
    T::same('Öffentlich', $data['title'] ?? null, 'Titel geliefert');
    $internal = ['page_meta_json', 'author_id', 'category_id', 'planned_at', 'expires_at', 'review_due_at', 'expiry_notified_at', 'review_notified_at', 'previous_status', 'trash_slug', 'trash_slug_en', 'trashed_at', 'trashed_by', 'page_template'];
    T::same([], array_values(array_intersect($internal, array_keys($data))), 'keine internen Spalten', implode(',', array_keys($data)));
    $keys = array_keys($data);
    sort($keys);
    $expected = \CMS\Api::PUBLIC_PAGE_COLUMNS;
    sort($expected);
    T::same($expected, $keys, 'genau die öffentlichen Spalten');
    $searchKeys = array_keys(json_decode($site->request('/api/v1/pages?q=Inhalt', (string) $jar)['body'], true)['data'][0] ?? []);
    sort($searchKeys);
    T::same($searchKeys, $keys, 'Einzelabruf und Suche liefern dieselben Spalten');

    $admin = $site->login('admin', 'Admin-Mitglied-2026!x');
    $full = (array) (json_decode($site->request('/api/v1/pages/oeffentlich', (string) $admin)['body'], true)['data'] ?? []);
    T::check(array_key_exists('author_id', $full) && array_key_exists('page_meta_json', $full), 'Redaktion (manage_pages) erhält die vollständige Zeile');
});

T::finish();
