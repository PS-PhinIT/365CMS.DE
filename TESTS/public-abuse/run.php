<?php
/**
 * Missbrauch ohne Anmeldung (HTTP, echte Installation): gefälschter Host hinter einem Proxy, Suchfelder außerhalb von
 * `/search`, Mails an fremde Postfächer und Rückschlüsse auf Anmeldenamen.
 *
 * Braucht `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER` (LiveSite).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/public-abuse/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('abuse');
$pdo = $site->pdo();
$pdo->exec("INSERT INTO cms_post_categories (id, name, slug) VALUES (77, 'Test', 'test')");
$pdo->exec("INSERT INTO cms_post_tags (id, name, slug) VALUES (77, 'Marke', 'marke')");
$pdo->exec("INSERT INTO cms_posts (id, title, slug, content, excerpt, author_id, category_id, status, published_at, created_at)
    VALUES (77, 'Fundstück', 'fundstueck', '<p>Text</p>', '', 1, 77, 'published', NOW() - INTERVAL 1 DAY, NOW())");
$pdo->exec('INSERT INTO cms_post_tag_rel (post_id, tag_id) VALUES (77, 77)');

T::run('X-Forwarded-Host: der Host-Header geht vor, die www-Variante wird nicht übernommen', static function () use ($site): void {
    $hosts = $site->runPhp(<<<'PHP'
        require_once dirname(__DIR__) . '/includes/functions.php';
        $site = parse_url(SITE_URL, PHP_URL_HOST);
        update_option('security_trusted_proxies', 'private');
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
        \CMS\Services\TrustedProxyService::reset();
        $out = ['proxy' => cms_runtime_request_via_trusted_proxy(), 'site' => $site];
        foreach (['besucher' => [SITE_URL, 'www.' . $site], 'intern' => ['http://backend', 'www.' . $site], 'fremd' => ['http://backend', 'evil.example']] as $name => [$host, $forwarded]) {
            $_SERVER['HTTP_HOST'] = substr($host, 7);
            $_SERVER['HTTP_X_FORWARDED_HOST'] = $forwarded;
            $out[$name] = explode(':', cms_runtime_host())[0];
        }
        echo '@@' . json_encode($out);
        PHP);
    $result = json_decode((string) substr((string) strstr($hosts, '@@'), 2), true) ?: [];
    T::same(true, $result['proxy'] ?? null, 'die Anfrage gilt als über einen vertrauenswürdigen Proxy gekommen', $hosts);
    foreach (['besucher', 'intern', 'fremd'] as $name) {
        T::same($result['site'] ?? '-', $result[$name] ?? null, $name . ': es bleibt der Host aus SITE_URL');
    }
});

T::run('Archivsuche: findet weiter, zählt aber zum Kontingent der Suche', static function () use ($site, $pdo): void {
    foreach (['/category/test', '/tag/marke'] as $path) {
        // Der Beitrag steht auch in Seitenleiste oder Fußbereich: mit Treffer kommt er öfter vor.
        $count = static fn (string $query): int => substr_count($site->request($path . '?q=' . $query)['body'], 'Fundstück');
        T::check($count('Fund') > $count('gibtesnicht'), $path . ': Treffer erscheint nur beim passenden Begriff');
    }
    for ($i = 0; $i < 30; $i++) {
        $site->request('/category/test?q=x' . $i);
    }
    foreach (['/category/test', '/tag/marke', '/search', '/kb', '/glossar', '/downloads'] as $path) {
        $open = $site->request($path);
        $limited = $site->request($path . '?q=zuviel');
        if ($open['status'] === 404) {
            T::info($path . ' ist in der Testinstallation nicht aktiv');
            continue;
        }
        T::same(200, $open['status'], $path . ': ohne Suchbegriff erreichbar');
        T::same(429, $limited['status'], $path . ': Suche gesperrt');
        T::check(str_contains($limited['body'], 'Zu viele Suchanfragen') && str_contains(implode(' ', $limited['headers']['cache-control'] ?? []), 'no-store'), $path . ': Hinweis, nicht zwischengespeichert');
    }
    $pdo->exec("DELETE FROM cms_login_attempts WHERE action = 'site_search'");
});

T::run('Bestätigungsmails: Unteradressen zählen zum selben Postfach', static function () use ($site): void {
    $out = $site->runPhp(<<<'PHP'
        require_once dirname(__DIR__) . '/includes/functions.php';
        $form = $news = 0;
        $repo = \CMS\Services\Newsletter\NewsletterRepository::instance();
        $db = \CMS\Database::instance();
        for ($i = 0; $i < 8; $i++) {
            $form += (int) \CMS\Services\Forms\FormSpamGuard::claimConfirmation("opfer+x{$i}@example.org");
            $db->execute("INSERT INTO {$db->getPrefix()}newsletter_subscribers (email, status, optin_token) VALUES (?, 'pending', ?)", ["opfer+n{$i}@example.org", 'token' . $i]);
            \CMS\Services\Newsletter\NewsletterMailer::sendConfirmation($repo->subscriber((int) $db->getPdo()->lastInsertId()));
        }
        $news = (int) $db->get_var("SELECT COUNT(*) FROM {$db->getPrefix()}login_attempts WHERE action = 'newsletter_confirm'");
        $other = (int) \CMS\Services\Forms\FormSpamGuard::claimConfirmation('andere@example.org');
        echo '@@' . json_encode([$form <= 3, $form > 0, $news, $other]);
        PHP);
    T::same([true, true, 5, 1], json_decode((string) substr((string) strstr($out, '@@'), 2), true), 'Formular und Newsletter begrenzt, andere Adressen nicht', substr($out, -600));
});

T::run('Anmeldename und Admin-Adresse sind anonym nicht ermittelbar', static function () use ($site, $pdo): void {
    $login = (string) $pdo->query('SELECT username FROM cms_users WHERE id = 1')->fetchColumn();
    T::same(200, $site->request('/author/user-1')['status'], 'Profil über die Nummer');
    T::same($site->request('/author/gibtesnicht')['status'], $site->request('/author/' . $login)['status'], 'vorhandener und erfundener Name antworten gleich');
    $adminMail = trim($site->runPhp('echo ADMIN_EMAIL;'));
    T::check($adminMail !== '', 'Admin-Adresse bekannt');
    foreach (['/', '/blog/fundstueck', '/author/user-1'] as $path) {
        T::check(!str_contains($site->request($path)['body'], $adminMail), $path . ': ohne Admin-Adresse');
    }
    $site->runPhp("require_once dirname(__DIR__) . '/includes/functions.php'; update_option('contact_email', 'kontakt@example.org');");
    T::check(str_contains($site->request('/.well-known/security.txt')['body'], 'kontakt@example.org'), 'security.txt nennt die Kontaktadresse');
});

T::run('WordPress-Import: fremde Kommentare und Beiträge landen nicht bei gleichnamigen Mitgliedern', static function () use ($site, $pdo): void {
    $member = $site->createUser('fremd', 'Mitglied-Passwort-1!');
    $pdo->exec("UPDATE cms_users SET display_name = 'Erika Beispiel', email = 'erika@example.org' WHERE id = {$member}");
    $pdo->exec("DELETE FROM cms_user_meta WHERE user_id = {$member} AND meta_key = 'email_verified_at'");
    $resolve = static function () use ($site): array {
        $out = $site->runPhp(<<<'PHP'
            require_once dirname(__DIR__) . '/includes/functions.php';
            foreach (glob(dirname(__DIR__) . '/plugins/cms-importer/includes/trait-*.php') as $file) {
                require_once $file;
            }
            require_once dirname(__DIR__) . '/plugins/cms-importer/includes/class-importer.php';
            $service = (new ReflectionClass('CMS_Importer_Service'))->newInstanceWithoutConstructor();
            $call = static fn (string $name, mixed $value): mixed => (new ReflectionMethod($service, $name))->invoke($service, \CMS\Database::instance(), 'cms_', $value);
            echo '@@' . json_encode([
                $call('resolve_comment_user_id', ['author' => 'Erika Beispiel', 'author_email' => 'andere@example.org']),
                $call('resolve_comment_user_id', ['author' => 'x', 'author_email' => 'erika@example.org']),
                $call('resolve_author_id', 'fremd'),
                $call('resolve_author_id', 'admin'),
            ]);
            PHP);

        return json_decode((string) substr((string) strstr($out, '@@'), 2), true) ?? [$out];
    };
    T::same([null, null, 0, 1], $resolve(), 'weder Name noch unbestätigte Adresse genügen; Admin wird gefunden');
    $pdo->exec("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES ({$member}, 'email_verified_at', NOW())");
    T::same([null, $member, 0, 1], $resolve(), 'bestätigte Adresse: Kommentar zugeordnet');
});

T::run('Newsletter-Anmeldung: Bestätigungsmail auch beim Versand nach der Antwort', static function () use ($site, $pdo): void {
    $jar = $site->newJar();
    $form = $site->request('/newsletter', $jar)['body'];
    $response = $site->request('/newsletter/subscribe', $jar, ['csrf_token' => LiveSite::csrfToken($form, 'newsletter/subscribe'), 'email' => 'neu@example.org', 'consent' => '1']);
    T::check(str_contains($response['location'], 'check-inbox'), 'Anmeldung angenommen', $response['status'] . ' ' . $response['location']);
    $sent = null;
    for ($i = 0; $i < 30 && $sent === null; $i++) {
        usleep(100_000);
        $sent = $pdo->query("SELECT 1 FROM cms_login_attempts WHERE action = 'newsletter_confirm' AND username = 'neu@example.org'")->fetchColumn() ?: null;
    }
    T::check($sent !== null, 'der Versand wurde angestoßen');
});

T::finish();
