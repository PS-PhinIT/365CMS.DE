<?php
/**
 * Audit 4.2.0 (AP-12, Punkt 12.5): Spam-Kommentare kamen trotz AntiSpam durch.
 * - AntiSpam war ab Werk aus (ohne gespeicherte Einstellung lief jede Einsendung ungeprüft durch).
 * - Die Mindestzeit galt nur, wenn der Bot `comment_started_at` selbst mitschickte; fehlte das Feld oder stand eine
 *   beliebige Zahl darin, entfiel die Prüfung. Jetzt zählt nur die signierte Startzeit.
 * - Als Spam markierte Kommentare sperren Absenderadresse und IP für neue Kommentare.
 * - Blacklist-Domains treffen auch verlinkte Rechner (samt Subdomains), Links ohne Schema (`www.`) zählen mit.
 * - Zweites, für Bots attraktives Lockfeld `url`.
 * Läuft gegen SQLite im Speicher, ohne MariaDB. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Services\AntispamService;
use CMS\Services\CommentService;
use CMS\Services\Forms\FormSpamGuard;

/** AntispamService auf SQLite; liefert [Dienst, PDO, protokollierte Gründe]. */
$commentSpamFixture = static function (): array {
    $db = new class () extends \CMS\Database {
        public PDO $sqlite;
        /** @var list<string> */
        public array $logged = [];

        public function __construct()
        {
            $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->sqlite->exec('CREATE TABLE cms_settings (option_name TEXT, option_value TEXT)');
            $this->sqlite->exec('CREATE TABLE cms_spam_blacklist (id INTEGER PRIMARY KEY, type TEXT, value TEXT)');
            $this->sqlite->exec('CREATE TABLE cms_comments (id INTEGER PRIMARY KEY, author_email TEXT, author_ip TEXT, status TEXT, post_date TEXT)');
        }

        public function execute(string $sql, array $params = []): \PDOStatement
        {
            $stmt = $this->sqlite->prepare($sql);
            $stmt->execute(array_values($params));

            return $stmt;
        }

        // Seit 4.3.6 (RACE-06) fragt AntispamService vorher, ob die Sperrliste existiert.
        public function tableExists(string $table): bool
        {
            return (int) $this->sqlite->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = " . $this->sqlite->quote($table))->fetchColumn() > 0;
        }

        public function insert(string $table, array $data): int|bool
        {
            if ($table === 'security_log') {
                $this->logged[] = (string) ($data['rule_matched'] ?? '');
            }

            return 1;
        }
    };

    $service = (new ReflectionClass(AntispamService::class))->newInstanceWithoutConstructor();
    \Closure::bind(function () use ($db): void {
        $this->db = $db;
        $this->prefix = 'cms_';
    }, $service, AntispamService::class)();

    return [$service, $db];
};

T::run('AP-12 / 12.5: AntiSpam ist ab Werk aktiv und die Mindestzeit lässt sich nicht weglassen', static function () use ($commentSpamFixture): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }
    [$service, $db] = $commentSpamFixture();
    T::same('1', $service->getSettings()['antispam_enabled'] ?? null, 'ohne gespeicherte Einstellung ist AntiSpam aktiv');

    $base = ['email' => 'leser@example.test', 'ip_address' => '198.51.100.7', 'author_name' => 'Leser', 'content' => 'Guter Beitrag, danke!',
        'user_agent' => 'Mozilla/5.0', 'source' => 'comment'];
    T::same(true, $service->evaluate($base + ['started_at' => 0, 'require_started_at' => true])['rejected'], 'Startzeit fehlt: abgewiesen');
    T::same('missing_timestamp', $service->evaluate($base + ['require_started_at' => true])['reason'], 'Grund missing_timestamp');
    T::same(true, $service->evaluate($base + ['started_at' => time() - 1, 'require_started_at' => true])['rejected'], 'zu schnell: abgewiesen');
    T::same(false, $service->evaluate($base + ['started_at' => time() - 20, 'require_started_at' => true])['rejected'], 'normale Einsendung geht durch');
    T::same(false, $service->evaluate($base)['rejected'], 'ohne require_started_at bleibt das bisherige Verhalten (eigene Formulare)');
    T::check(in_array('antispam:missing_timestamp', $db->logged, true), 'Abweisung steht im Sicherheitsprotokoll');

    $db->sqlite->exec("INSERT INTO cms_settings VALUES ('antispam_enabled', '0')");
    T::same(false, $service->evaluate($base + ['require_started_at' => true])['rejected'], 'ausdrücklich ausgeschaltet bleibt aus');
});

T::run('AP-12 / 12.5: Links ohne Schema zählen, Blacklist-Domains treffen verlinkte Rechner', static function () use ($commentSpamFixture): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    [$service] = $commentSpamFixture();
    $ok = ['email' => 'leser@example.test', 'ip_address' => '198.51.100.7', 'author_name' => 'Leser', 'user_agent' => 'Mozilla/5.0',
        'started_at' => time() - 20, 'source' => 'comment'];
    T::same('max_links', $service->evaluate($ok + ['content' => 'www.a.test www.b.test www.c.test www.d.test'])['reason'], 'vier Links ohne Schema: Linklimit');
    T::same(false, $service->evaluate($ok + ['content' => 'https://www.a.test https://www.b.test http://c.test'])['rejected'], 'https://www. zählt einmal');
    T::same('max_links', $service->evaluate($ok + ['content' => '<a href="//a.test">a</a><a href="//b.test">b</a><a href="//c.test">c</a><a href="//d.test">d</a>'])['reason'], 'protokollrelative Links zählen');

    [$service2, $db2] = $commentSpamFixture();
    $db2->sqlite->exec("INSERT INTO cms_spam_blacklist (type, value) VALUES ('domain', 'spam.example')");
    foreach (['Hier kaufen: https://shop.spam.example/angebot', 'Hier: www.spam.example', '<a href="https://spam.example">x</a>', 'https://user@spam.example/x'] as $content) {
        T::same('blacklist', $service2->evaluate($ok + ['content' => $content])['reason'], 'Domain im Link: ' . $content);
    }
    T::same('blacklist', $service2->evaluate(['email' => 'bot@mail.spam.example', 'content' => 'Hallo'] + $ok)['reason'], 'Subdomain der Absenderadresse');
    T::same(false, $service2->evaluate($ok + ['content' => 'Siehe https://notspam.example und spam.example.org'])['rejected'], 'ähnliche Domains bleiben frei');
});

T::run('AP-12 / 12.5: Als Spam markierte Kommentare sperren Adresse und IP', static function () use ($commentSpamFixture): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    [$service, $db] = $commentSpamFixture();
    $ago = static fn (int $days): string => date('Y-m-d H:i:s', time() - $days * 86400);
    $insert = $db->sqlite->prepare('INSERT INTO cms_comments (author_email, author_ip, status, post_date) VALUES (?, ?, ?, ?)');
    $insert->execute(['Bot@Spam.test', '203.0.113.9', 'spam', $ago(3)]);
    $insert->execute(['alt@spam.test', '203.0.113.10', 'spam', $ago(40)]);
    $insert->execute(['frei@example.test', '198.51.100.20', 'approved', $ago(1)]);
    $insert->execute(['zurueck@example.test', '198.51.100.21', 'pending', $ago(1)]);

    $try = static fn (string $email, string $ip, string $source = 'comment'): string => (string) $service->evaluate([
        'email' => $email, 'ip_address' => $ip, 'author_name' => 'X', 'content' => 'Hallo', 'user_agent' => 'Mozilla/5.0',
        'started_at' => time() - 20, 'source' => $source,
    ])['reason'];

    T::same('known_spammer', $try('bot@spam.test', '192.0.2.1'), 'gleiche Adresse (Groß-/Kleinschreibung egal)');
    T::same('known_spammer', $try('neu@example.test', '203.0.113.9'), 'gleiche IP innerhalb von 14 Tagen');
    T::same('known_spammer', $try('alt@spam.test', '192.0.2.1'), 'Adresse bleibt 180 Tage gesperrt');
    T::same('', $try('neu@example.test', '203.0.113.10'), 'IP nach 14 Tagen wieder frei (wechselnde Adressen)');
    T::same('', $try('frei@example.test', '198.51.100.20'), 'freigegebene Kommentare sperren nicht');
    T::same('', $try('zurueck@example.test', '198.51.100.21'), 'aus „Spam“ herausgenommen: keine Sperre');
    T::same('', $try('bot@spam.test', '203.0.113.9', 'forms'), 'gilt nur für Kommentare');
});

T::run('AP-12 / 12.5: Kommentare: nur signierte Startzeit, Lockfeld url', static function () use ($commentSpamFixture): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    [$service] = $commentSpamFixture();
    $instance = new ReflectionProperty(AntispamService::class, 'instance');
    $previous = $instance->getValue();
    $instance->setValue(null, $service);
    $comments = (new ReflectionClass(CommentService::class))->newInstanceWithoutConstructor();
    $check = new ReflectionMethod(CommentService::class, 'isRejectedByAntispam');
    $postBackup = $_POST;
    $uaBackup = $_SERVER['HTTP_USER_AGENT'] ?? null;
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';

    try {
        $rejected = static function (array $post) use ($comments, $check): bool {
            $_POST = $post;

            return (bool) $check->invoke($comments, 42, 'leser@example.test', '198.51.100.7', 'Leser', 'Guter Beitrag, danke!');
        };
        $signed = FormSpamGuard::timestampToken(CommentService::START_TOKEN_PREFIX . '42', time() - 30);
        T::check(!$rejected(['comment_started_at' => $signed, 'comment_hp' => '', 'url' => '']), 'Formular aus dem Theme geht durch');
        T::check($rejected([]), 'direkter POST ohne Felder: abgewiesen');
        T::check($rejected(['comment_started_at' => (string) (time() - 600)]), 'frei gesetzte Zahl zählt nicht');
        T::check($rejected(['comment_started_at' => FormSpamGuard::timestampToken(CommentService::START_TOKEN_PREFIX . '43', time() - 30)]), 'Startzeit eines anderen Beitrags');
        T::check($rejected(['comment_started_at' => FormSpamGuard::timestampToken(CommentService::START_TOKEN_PREFIX . '42', time())]), 'signiert, aber zu schnell');
        T::check(!$rejected(['csrf_token' => $signed]), 'anonymes Formular-Token dient als Startzeit (ältere Themes)');
        T::check($rejected(['comment_started_at' => $signed, 'url' => 'https://spam.example']), 'Lockfeld url ausgefüllt');
        T::check($rejected(['comment_started_at' => $signed, 'comment_hp' => 'x']), 'Lockfeld comment_hp ausgefüllt');
        T::check($rejected(['comment_started_at' => $signed, 'url' => ['x']]), 'Lockfeld als Array');
    } finally {
        $_POST = $postBackup;
        if ($uaBackup === null) {
            unset($_SERVER['HTTP_USER_AGENT']);
        } else {
            $_SERVER['HTTP_USER_AGENT'] = $uaBackup;
        }
        $instance->setValue(null, $previous);
    }

    $theme = (string) file_get_contents(ABSPATH . 'themes/cms-default/blog-single.php');
    T::check(str_contains($theme, 'name="url"') && str_contains($theme, 'name="comment_hp"'), 'Theme: beide Lockfelder');
    T::check(str_contains($theme, "timestampToken('comment-post|'") && str_contains($theme, 'name="comment_started_at" value="<?php echo htmlspecialchars($commentStartedAt'), 'Theme: signierte Startzeit');
});

T::run('AP-12 / 12.5: Community behält ihre eigene Linkgrenze (skip_link_limit)', static function () use ($commentSpamFixture): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    [$service] = $commentSpamFixture();
    // So wie ContentGuard den Text übergibt: Schemata entfernt, Hosts angehängt
    $context = ['content' => "Links: www.a.test www.b.test www.c.test www.d.test\nwww.a.test", 'email' => 'mitglied@example.test', 'ip_address' => '198.51.100.7',
        'author_name' => 'Mitglied', 'user_agent' => 'Mozilla/5.0', 'source' => 'community', 'honeypot_value' => '', 'started_at' => 0];
    T::same(false, $service->evaluate($context + ['skip_link_limit' => true])['rejected'], 'mit skip_link_limit keine Core-Linkgrenze');
    T::same('max_links', $service->evaluate($context)['reason'], 'ohne Flag greift die Linkgrenze');
});
