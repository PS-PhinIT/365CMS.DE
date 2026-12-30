<?php
/**
 * Kommentare: Zeilenumbrüche vom Formular bis zur Ausgabe. `PublicRouter::requestString()` entfernte alle Steuerzeichen
 * samt Umbruch, aus "Zeile 1\nZeile 2" wurde "Zeile 1Zeile 2".
 *
 * Durchläuft den echten Weg: `handleCommentPost()` → `CommentService` → `PurifierService` (Profil `strict`) → Freigabe und
 * Bearbeitung über `CommentsModule` → Template `blog-single.php` von cms-default. Datenbank ist SQLite im Speicher, die
 * Theme-Helfer (`meridian_*`) sind Platzhalter, weil nur der Kommentarbereich geprüft wird.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/comments/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('SITE_URL', 'https://example.test');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');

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
require_once ABSPATH . 'assets/htmlpurifier/HTMLPurifier.auto.php';
require_once ABSPATH . 'includes/functions/escaping.php';
require_once ABSPATH . 'includes/functions/translation.php';
require_once ABSPATH . 'admin/modules/comments/CommentsModule.php';

use CMS\Services\CommentService;
use CMS\Services\Forms\FormSpamGuard;
use CMS\Services\PurifierService;

T::$verbose = in_array('-v', $argv ?? [], true);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    T::info('pdo_sqlite fehlt: Suite übersprungen');
    T::finish();
}

function current_user_can(string $capability): bool { return $capability === 'comments.moderate'; }
function time_ago(string|int $datetime): string { return ''; }
function meridian_current_request_locale(): string { return 'de'; }
function meridian_t(string $key, array $params = []): string { return $key; }
function meridian_setting(string $section, string $key, mixed $default = null): mixed { return $default; }
function meridian_post_url(array|object $post): string { return SITE_URL . '/blog/test'; }
function meridian_archive_url(string $type = '', string $slug = ''): string { return SITE_URL . '/blog'; }
function meridian_format_date(string $date, bool $short = true): string { return $date; }
function meridian_author_initials(string $name): string { return 'X'; }
function meridian_reading_time(string $content): int { return 1; }
function meridian_show_author(): bool { return false; }
// Seit 4.3.5 gibt blog-single.php die Kennzeichnung „Anzeige“ aus; hier nicht gekennzeichnet (Suite sponsored-content prüft sie).
function meridian_post_sponsored_badge(array|object $post, string $context = 'list'): string { return ''; }
function meridian_post_sponsored_class(array|object $post): string { return ''; }
// Seit cms-default 1.2.0 (AP-436-13, THEME-15) kommt das Titelbild aus meridian_hero_picture(); Suite core-performance prüft es.
function meridian_hero_picture(?string $reference, string $sizes, int $fallbackWidth = 1600, int $fallbackHeight = 900, array $options = []): string { return ''; }
// Seit 4.3.6 (AP-436-12, CORE-04/THEME-11) verlinken die Brotkrumen über meridian_localized_url() (/en-Präfix).
function meridian_localized_url(string $path = '/', ?string $locale = null): string { return SITE_URL . $path; }
/** @return list<object> */
function meridian_get_related_posts(int $categoryId, int $excludeId, int $limit = 3): array { return []; }

final class CommentRedirect extends RuntimeException
{
}

final class CommentTestDatabase extends \CMS\Database
{
    public PDO $sqlite;

    public function __construct()
    {
        $this->prefix = 'cms_';
        $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
        $this->sqlite->exec("CREATE TABLE cms_comments (id INTEGER PRIMARY KEY, post_id INTEGER, user_id INTEGER, author TEXT, author_email TEXT,
            author_ip TEXT, content TEXT, status TEXT, post_date TEXT DEFAULT CURRENT_TIMESTAMP, edited_at TEXT, edited_by INTEGER)");
        $this->sqlite->exec('CREATE TABLE cms_posts (id INTEGER PRIMARY KEY, title TEXT, slug TEXT, status TEXT, allow_comments INTEGER)');
        $this->sqlite->exec('CREATE TABLE cms_settings (option_name TEXT, option_value TEXT, autoload INTEGER)');
        $this->sqlite->exec('CREATE TABLE cms_spam_blacklist (id INTEGER PRIMARY KEY, type TEXT, value TEXT)');
        $this->sqlite->exec("CREATE TABLE cms_login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT DEFAULT '', ip_address TEXT, action TEXT, attempted_at TEXT)");
        $this->sqlite->exec("INSERT INTO cms_posts VALUES (42, 'Test', 'test', 'published', 1)");
    }

    public function prepare(string $sql): \PDOStatement|false
    {
        $sql = preg_replace('/\(NOW\(\) - INTERVAL (\d+) MINUTE\)/', "datetime('now', '-$1 minutes')", $sql) ?? $sql;
        // Rate-Limit-Einträge (login_attempts, RACE-02): Ortszeit von PHP wie Security::countDbRateLimitByIp().
        $sql = str_replace('NOW()', "'" . date('Y-m-d H:i:s') . "'", $sql);

        return $this->sqlite->prepare($sql);
    }

    public function execute(string $sql, array $params = []): \PDOStatement
    {
        if (str_contains($sql, 'audit_log')) {
            return $this->sqlite->query('SELECT 1');
        }
        $stmt = $this->prepare($sql);
        $stmt->execute(array_values($params));

        return $stmt;
    }

    public function lastInsertId(): int
    {
        return (int) $this->sqlite->lastInsertId();
    }

    public function insert(string $table, array $data): int|bool
    {
        if ($table !== 'comments') {
            return 1;
        }
        $this->execute('INSERT INTO cms_comments (' . implode(', ', array_keys($data)) . ') VALUES (' . implode(', ', array_fill(0, count($data), '?')) . ')', $data);

        return (int) $this->sqlite->lastInsertId();
    }

    public function update(string $table, array $data, array $where): bool
    {
        $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($data)));
        $this->execute("UPDATE cms_{$table} SET {$set} WHERE id = ?", [...array_values($data), $where['id']]);

        return true;
    }
}

$db = new CommentTestDatabase();
(new ReflectionProperty(\CMS\Database::class, 'instance'))->setValue(null, $db);
(new ReflectionProperty(\CMS\Auth::class, 'instance'))->setValue(null, (new ReflectionClass(\CMS\Auth::class))->newInstanceWithoutConstructor());

$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
$_SERVER['HTTP_REFERER'] = SITE_URL . '/blog/test';

$routerDouble = new class () extends \CMS\Router {
    public function __construct()
    {
    }

    public function redirect(string $url, int $status = 302): void
    {
        throw new CommentRedirect($url);
    }
};
$public = new \CMS\Routing\PublicRouter($routerDouble);

/** Formular abschicken; liefert den gespeicherten Kommentar oder null. */
$submit = static function (array $fields, bool $keepRateLimits = false) use ($public, $db): ?object {
    $db->sqlite->exec('DELETE FROM cms_comments');
    if (!$keepRateLimits) {
        // Jede Einsendung beginnt ohne belegte Kommentar-Plätze (RACE-02), wie die Kommentartabelle.
        $db->sqlite->exec('DELETE FROM cms_login_attempts');
    }
    $_SESSION = [];
    $token = FormSpamGuard::timestampToken(CommentService::START_TOKEN_PREFIX . '42', time() - 30);
    $_POST = $fields + ['post_id' => '42', 'csrf_token' => $token, 'comment_started_at' => $token, 'comment_hp' => '', 'url' => '',
        'author' => 'Leser', 'email' => 'leser@example.test'];
    try {
        $public->handleCommentPost();
    } catch (CommentRedirect) {
    }

    return $db->get_row('SELECT * FROM cms_comments LIMIT 1');
};

/** Beitragsseite von cms-default rendern. */
$render = static function (): string {
    $post = (object) ['id' => 42, 'title' => 'Test', 'slug' => 'test', 'content' => '<p>Text</p>', 'allow_comments' => 1, 'tags' => []];
    $currentUser = null;
    ob_start();
    try {
        require ABSPATH . 'themes/cms-default/blog-single.php';
    } finally {
        $html = (string) ob_get_clean();
    }

    return $html;
};

// Seit 4.3.6 (THEME-05) trägt das Feld eine id für das Label vor name; die Reihenfolge der Attribute ist egal.
$textarea = static fn (string $html): ?string => preg_match('~<textarea\b[^>]*\bname="comment"[^>]*>(.*?)</textarea>~s', $html, $m) === 1 ? $m[1] : null;
$commentText = static fn (string $html): ?string => preg_match('~<div class="comment-text">(.*?)</div>~s', $html, $m) === 1 ? $m[1] : null;

T::run('Mehrzeiliger Kommentar: speichern, freigeben, in cms-default anzeigen', static function () use ($submit, $render, $commentText, $db): void {
    $comment = $submit(['comment' => "Zeile 1\r\nZeile 2\r\n\r\nZeile 4"]);
    T::same("Zeile 1\nZeile 2\n\nZeile 4", $comment->content ?? null, 'Umbrüche als "\n" gespeichert');
    T::same('pending', $comment->status ?? null, 'wartet auf Freigabe');
    T::same(null, $commentText($render()), 'vor der Freigabe nicht sichtbar');

    $result = (new CommentsModule())->updateStatus((int) ($comment->id ?? 0), 'approved');
    T::same(true, $result['success'] ?? null, 'Freigabe über CommentsModule');
    T::same("Zeile 1<br />\nZeile 2<br />\n<br />\nZeile 4", $commentText($render()), 'Theme zeigt die Umbrüche');
});

T::run('Eingaben nach einem Fehler: Umbrüche stehen im Formular', static function () use ($submit, $render, $textarea): void {
    T::same(null, $submit(['comment' => "Zeile 1\r\nZeile 2", 'csrf_token' => 'falsch']), 'ungültiges Token: nicht gespeichert');
    T::same("Zeile 1\nZeile 2", $textarea($render()), 'nach ungültigem Token');
    T::same(null, $submit(['comment' => "Zeile 1\r\nZeile 2", 'email' => 'keine-adresse']), 'ungültige E-Mail: nicht gespeichert');
    T::same("Zeile 1\nZeile 2", $textarea($render()), 'nach abgelehnter Eingabe');
});

T::run('Übrige Steuerzeichen, Tags und Längengrenze', static function () use ($submit): void {
    T::same("ab\ncd\ne", $submit(['comment' => "a\x00\x08\tb\nc\x0B\x0C\x1B\x7Fd\re"])->content ?? null, 'nur Umbrüche bleiben, einzelnes "\r" wird "\n"');
    T::same("fett\nx", $submit(['comment' => "<b\nclass=\"x\">fett</b>\n<script>x</script>"])->content ?? null, 'Tags werden weiter entfernt');
    T::same(null, $submit(['comment' => "\r\n \n\t"]), 'nur Leerraum: abgewiesen');
    T::same(null, $submit(['comment' => ['a', 'b']]), 'Array: abgewiesen');

    $exact = str_repeat("ä\r\n", 2499) . 'ab';
    T::same(str_replace("\r\n", "\n", $exact), $submit(['comment' => $exact])->content ?? null, '5000 Zeichen: Umbruch zählt als ein Zeichen');
    T::same(5000, mb_strlen((string) ($submit(['comment' => str_repeat("ä\r\n", 2499) . 'abcdef'])->content ?? '')), 'längere Eingaben enden bei 5000 Zeichen');
});

T::run('Einzeilige Felder verlieren Umbrüche weiterhin', static function () use ($submit): void {
    $comment = $submit(['author' => "Max\r\nBcc: x", 'email' => "leser@\r\nexample.test", 'comment' => 'Text']);
    T::same('MaxBcc: x', $comment->author ?? null, 'author');
    T::same('leser@example.test', $comment->author_email ?? null, 'email');

    $submit(['author' => "Max\nMuster", 'email' => "a\r\nb", 'comment' => 'Text']);
    $values = $_SESSION['comment_form_state'][42]['values'] ?? [];
    T::same(['MaxMuster', 'ab'], [$values['author'] ?? null, $values['email'] ?? null], 'author und email in den Formularwerten');

    $token = FormSpamGuard::timestampToken(CommentService::START_TOKEN_PREFIX . '42', time() - 30);
    T::check($submit(['csrf_token' => substr($token, 0, 5) . "\r\n" . substr($token, 5), 'comment' => 'Text']) !== null, 'csrf_token');
});

T::run('Bearbeiten im Admin (CommentsModule)', static function () use ($submit, $db): void {
    $comment = $submit(['comment' => "Zeile 1\r\nZeile 2"]);
    $id = (int) ($comment->id ?? 0);
    $row = static fn (): ?object => $db->get_row('SELECT content, edited_at FROM cms_comments WHERE id = ?', [$id]);
    $purifier = PurifierService::getInstance();
    $available = new ReflectionProperty(PurifierService::class, 'available');
    T::same(true, $purifier->isAvailable(), 'HTMLPurifier ist geladen');

    // Zweiter Dienst ohne HTMLPurifier: Fallback-Sanitierung lässt "\r\n" stehen.
    $fallback = (new ReflectionClass(PurifierService::class))->newInstanceWithoutConstructor();
    $available->setValue($fallback, false);
    $instance = new ReflectionProperty(PurifierService::class, 'instance');

    foreach (['HTMLPurifier' => $purifier, 'Fallback' => $fallback] as $name => $service) {
        $instance->setValue(null, $service);
        $db->sqlite->exec("UPDATE cms_comments SET content = 'Zeile 1\nZeile 2', edited_at = NULL");
        (new CommentsModule())->edit($id, 'Leser', "Zeile 1\r\nZeile 2");
        T::same(null, $row()?->edited_at, $name . ': unverändert abgeschickt (Browser sendet "\r\n") gilt nicht als bearbeitet');

        $result = (new CommentsModule())->edit($id, 'Leser', "Zeile 1\r\n\r\nZeile <b>3</b>");
        T::same(true, $result['success'] ?? null, $name . ': gespeichert');
        // Seit 4.3.10 sind Kommentare Klartext: Das Theme gab Tags schon immer escapt aus, `<b>` stand dort wörtlich im Text.
        T::same("Zeile 1\n\nZeile 3", $row()?->content, $name . ': Umbrüche bleiben erhalten, Tags entfallen');
    }
    $instance->setValue(null, $purifier);
});

// Audit 4.3.6 (PERF-07): Die Beitragsseite lud alle freigegebenen Kommentare auf einmal (3.000 Kommentare = 2 MB HTML). Jetzt 50 je
// Seite über ?cpage=N, die Gesamtzahl wird getrennt gezählt; Seitenzahlen außerhalb werden auf die erste bzw. letzte Seite begrenzt.
T::run('Kommentare seitenweise unter dem Beitrag (PERF-07)', static function () use ($render, $db): void {
    $db->sqlite->exec('DELETE FROM cms_comments');
    $insert = $db->sqlite->prepare("INSERT INTO cms_comments (id, post_id, author, content, status, post_date) VALUES (?, 42, ?, ?, ?, ?)");
    for ($i = 1; $i <= 120; $i++) {
        $insert->execute([$i, 'Leser ' . $i, 'Kommentar ' . $i, 'approved', date('Y-m-d H:i:s', 1767225600 + $i * 60)]);
    }
    $insert->execute([121, 'Wartend', 'nicht freigegeben', 'pending', date('Y-m-d H:i:s', 1767225600)]);
    $ids = static function (string $html): array {
        preg_match_all('~<article class="comment-item" id="comment-(\d+)"~', $html, $m);

        return array_map('intval', $m[1]);
    };

    $_GET = [];
    $html = $render();
    T::same(range(1, 50), $ids($html), 'erste Seite: die 50 ältesten Kommentare');
    T::check(str_contains($html, '(120)'), 'Überschrift nennt alle 120 freigegebenen Kommentare');
    T::check(str_contains($html, SITE_URL . '/blog/test?cpage=2#comments') && !str_contains($html, 'rel="prev"'), 'Verweis auf Seite 2, keiner zurück');

    $_GET = ['cpage' => '2'];
    $html = $render();
    T::same(range(51, 100), $ids($html), 'Seite 2: Kommentare 51 bis 100');
    T::check(str_contains($html, SITE_URL . '/blog/test#comments') && str_contains($html, 'cpage=3#comments'), 'Seite 2: zurück zur ersten Seite (ohne cpage) und weiter zu Seite 3');

    $_GET = ['cpage' => '3'];
    T::same(range(101, 120), $ids($render()), 'Seite 3: der Rest');
    $_GET = ['cpage' => '99'];
    T::same(range(101, 120), $ids($render()), 'Seitenzahl über dem Ende: letzte Seite');
    foreach (['0', '-4', 'abc', ['x']] as $value) {
        $_GET = ['cpage' => $value];
        T::same(range(1, 50), $ids($render()), 'ungültige Seitenzahl ' . json_encode($value) . ': erste Seite');
    }
    $_GET = [];

    $service = CommentService::getInstance();
    T::same(120, count($service->getApprovedForPost(42)), 'getApprovedForPost() ohne Grenze liefert weiter alle (Themes ohne Seitenaufteilung)');
    T::same(120, $service->countApprovedForPost(42), 'countApprovedForPost() zählt nur freigegebene');
    $page = $service->getApprovedPageForPost(42, 3, 50);
    T::same([3, 3, 120, 50], [$page['page'], $page['pages'], $page['total'], $page['per_page']], 'getApprovedPageForPost(): Seite, Seiten, Gesamtzahl, je Seite');
    T::same([], $service->getApprovedPageForPost(7)['comments'], 'Beitrag ohne Kommentare: leere Liste');

    // Sprung zu einem Kommentar (Import-Bericht, Verweise): ?comment=<id> zeigt die Seite, auf der er steht.
    $db->sqlite->exec("UPDATE cms_comments SET post_date = (SELECT post_date FROM cms_comments WHERE id = 50) WHERE id = 51");
    T::same([1, 1, 2, 2, 3], [$service->pageForComment(42, 1), $service->pageForComment(42, 50), $service->pageForComment(42, 51), $service->pageForComment(42, 100), $service->pageForComment(42, 120)], 'pageForComment(): Position 1–50 Seite 1, 51 (gleiche Zeit wie 50, höhere ID) Seite 2, 120 Seite 3');
    T::same([0, 0, 0], [$service->pageForComment(42, 121), $service->pageForComment(7, 51), $service->pageForComment(42, 999)], 'pageForComment(): nicht freigegeben, anderer Beitrag, unbekannt → 0');
    T::same(3, $service->pageForComment(42, 51, 25), 'pageForComment(): eigene Seitengröße');
    $_GET = ['comment' => '51'];
    $html = $render();
    T::same(range(51, 100), $ids($html), '?comment=51: Seite 2 mit dem Kommentar');
    T::check(str_contains($html, 'id="comment-51"'), '?comment=51: Anker #comment-51 auf der Seite');
    $_GET = ['comment' => '121'];
    T::same(range(1, 50), $ids($render()), '?comment= eines nicht freigegebenen Kommentars: Seite 1');
    $_GET = ['comment' => '75', 'cpage' => '3'];
    T::same(range(101, 120), $ids($render()), 'ausdrückliches ?cpage= hat Vorrang vor ?comment=');
    $_GET = [];
    $db->sqlite->exec('DELETE FROM cms_comments');
});

// Audit 4.3.6 (PERF-03, PERF-13): Die Moderationsliste las fest die neuesten 200 Kommentare (ältere waren unerreichbar) und
// renderte je Aktion ein Formular und ein Inline-SVG. Jetzt seitenweise (Standard 50) mit Gesamtzahl, Zählung mit denselben
// Bedingungen wie die Liste.
T::run('Moderationsliste seitenweise: Gesamtzahl, Seite 2, letzte Seite, Filter (Audit 4.3.6 PERF-03)', static function () use ($db): void {
    $db->sqlite->exec('DELETE FROM cms_comments');
    // Spalten, die die Moderationsliste für den Beitragslink liest.
    $db->sqlite->exec('ALTER TABLE cms_posts ADD COLUMN published_at TEXT');
    $db->sqlite->exec('ALTER TABLE cms_posts ADD COLUMN created_at TEXT');
    $db->sqlite->exec("INSERT INTO cms_posts (id, title, slug, status, allow_comments) VALUES (43, 'Zweiter Beitrag', 'zweiter', 'published', 1)");
    for ($i = 1; $i <= 260; $i++) {
        $status = $i % 52 === 0 ? 'spam' : ($i % 3 === 0 ? 'pending' : 'approved');
        // Je zwei Kommentare mit gleichem Zeitpunkt: die ID entscheidet (stabile Seiten).
        $date = date('Y-m-d H:i:s', strtotime('2026-12-01 00:00:00') + intdiv($i, 2) * 60);
        $db->execute('INSERT INTO cms_comments (id, post_id, user_id, author, author_email, content, status, post_date) VALUES (?, ?, NULL, ?, ?, ?, ?, ?)',
            [$i, $i % 2 === 0 ? 42 : 43, 'Gast ' . $i, 'gast' . $i . '@example.test', $i % 10 === 0 ? 'Stichwort Kommentar ' . $i : 'Kommentar ' . $i, $status, $date]);
    }
    $visible = 260 - 5;
    $ids = static fn (array $data): array => array_map(static fn (array $c): int => (int) $c['id'], $data['comments']);
    $module = new CommentsModule();
    $_GET = [];
    $first = $module->getListData('all', []);
    T::same(['page' => 1, 'pages' => 6, 'per_page' => 50, 'total' => $visible], array_intersect_key($first['pagination'] ?? [], array_flip(['page', 'pages', 'per_page', 'total'])), 'Seite 1: 50 je Seite, 255 ohne Spam');
    T::same(50, count($first['comments']), 'Seite 1: 50 Kommentare');
    T::same(array_slice(array_values(array_filter(range(260, 1, -1), static fn (int $i): bool => $i % 52 !== 0)), 0, 50), $ids($first), 'Seite 1: neueste zuerst, bei gleichem Zeitpunkt höhere ID zuerst');
    $_GET = ['page' => '2'];
    $second = $module->getListData('all', []);
    T::check(array_intersect($ids($first), $ids($second)) === [] && count($second['comments']) === 50, 'Seite 2: 50 andere Kommentare');
    $_GET = ['page' => '6'];
    $last = $module->getListData('all', []);
    T::check(in_array(1, $ids($last), true) && count($last['comments']) === 5, 'letzte Seite: die 5 ältesten, darunter #1');
    $_GET = ['page' => '1e20'];
    T::same(6, $module->getListData('all', [])['pagination']['page'] ?? null, '?page=1e20: letzte Seite statt Float-Offset');
    $_GET = ['per_page' => '200', 'page' => '2'];
    $wide = $module->getListData('all', []);
    T::same([200, 55], [$wide['pagination']['per_page'] ?? 0, count($wide['comments'])], 'per_page=200: Seite 2 mit dem Rest');
    $_GET = ['per_page' => '7'];
    T::same(50, $module->getListData('all', [])['pagination']['per_page'] ?? 0, 'unbekannte Seitengröße: Standard 50');
    $_GET = [];
    $pending = $module->getListData('pending', []);
    $pendingTotal = (int) $db->get_var("SELECT COUNT(*) FROM cms_comments WHERE status = 'pending'");
    T::same($pendingTotal, $pending['pagination']['total'] ?? null, 'Reiter „Ausstehend“: Gesamtzahl aus dem Zähler');
    $search = $module->getListData('all', ['query' => 'Stichwort']);
    T::same(25, $search['pagination']['total'] ?? null, 'Suche: Gesamtzahl mit denselben Bedingungen wie die Liste (25, ohne Spam)');
    T::same(25, CommentService::getInstance()->countComments('all', ['query' => 'Stichwort']), 'countComments(): Suche');
    $db->sqlite->exec('DELETE FROM cms_posts WHERE id = 43');
    $orphaned = (int) $db->get_var("SELECT COUNT(*) FROM cms_comments WHERE status <> 'spam' AND post_id = 43");
    T::same($orphaned, CommentService::getInstance()->countComments('all', ['link_scope' => 'orphaned']), 'countComments(): verwaiste Kommentare über den Beitrags-Join');
    T::same($orphaned, $module->getListData('all', ['link_scope' => 'orphaned'])['pagination']['total'] ?? null, 'Liste „verwaist“: Gesamtzahl');
});

T::run('RACE-02: Platz je IP (IPv6 je /64) in login_attempts wird vor dem INSERT belegt und mitgezählt', static function () use ($submit, $db): void {
    $db->sqlite->exec('DELETE FROM cms_login_attempts');
    $rows = static fn (string $ip): int => (int) $db->get_var("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'comment' AND ip_address = ?", [$ip]);
    $asClient = static function (string $ip) use ($submit): ?object {
        $_SERVER['REMOTE_ADDR'] = $ip;
        \CMS\Services\TrustedProxyService::reset();

        return $submit(['comment' => 'Text', 'email' => 'race-' . md5($ip) . '@example.test'], true);
    };
    try {
        // Fünf parallele Anfragen derselben IP haben ihren Platz schon belegt, ihr INSERT in comments steht noch aus.
        $now = date('Y-m-d H:i:s');
        for ($i = 0; $i < 5; $i++) {
            $db->execute('INSERT INTO cms_login_attempts (username, ip_address, action, attempted_at) VALUES (?, ?, ?, ?)', ['', '198.51.100.99', CommentService::RATE_LIMIT_ACTION, $now]);
        }
        T::same(null, $asClient('198.51.100.99'), 'sechste Anfrage derselben IP: abgelehnt, obwohl comments noch leer ist (früher gespeichert)');
        T::same(5, $rows('198.51.100.99'), 'abgelehnter Versuch nimmt seinen Platz zurück');

        T::check($asClient('198.51.100.98') !== null, 'andere IP: gespeichert');
        T::same(1, $rows('198.51.100.98'), 'gespeicherter Kommentar belegt genau einen Platz');

        // IPv6: belegte Plätze aus demselben /64 zählen gemeinsam (AUTH-04).
        for ($i = 0; $i < 5; $i++) {
            $db->execute('INSERT INTO cms_login_attempts (username, ip_address, action, attempted_at) VALUES (?, ?, ?, ?)', ['', '2001:db8:5:6::', CommentService::RATE_LIMIT_ACTION, $now]);
        }
        T::same(null, $asClient('2001:db8:5:6::abcd'), 'IPv6 aus demselben /64: abgelehnt');
        T::check($asClient('2001:db8:5:7::abcd') !== null, 'IPv6 aus einem anderen /64: gespeichert');
    } finally {
        $_SERVER['REMOTE_ADDR'] = '198.51.100.7';
        \CMS\Services\TrustedProxyService::reset();
    }
});

T::finish();
