<?php
/**
 * Newsletter-Kampagnen aus Beiträgen (4.5.1).
 *
 * Teil 1 ohne Datenbank: Auswahl, Grenzen der Zeiträume samt Zeitumstellung und Monatswechsel, Platzhalter, Dokumentation.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation. Sichtbarkeit je Fall, Sprachen, Maskierung, jede Vorlage,
 * Anlegen über die Verwaltung ohne JavaScript, Aktualisieren beim Versand, zweiter Start, Datenbank neu und aktualisiert.
 *
 * Aufruf: php TESTS/newsletter-digest/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

$repo = dirname(__DIR__, 2);
define('ABSPATH', $repo . '/CMS/');
date_default_timezone_set('Europe/Berlin');
T::$verbose = in_array('-v', $argv ?? [], true);
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Newsletter\NewsletterDigest as Digest;

T::run('Auswahl wird geprüft und ergänzt', static function (): void {
    $config = Digest::normalize(['template' => 'hours72', 'period' => 'quatsch', 'cats' => '3,3,x,-1,7', 'tags' => ['5', [], 'a'], 'max' => '9999', 'sort' => 'DROP', 'from' => '2026-02-30', 'lang' => 'xx', 'images' => '0']);
    T::same(['hours72', 'hours72', [3, 7], [5], 200, 'newest', '', 'de', false], [$config['template'], $config['period'], $config['cats'], $config['tags'], $config['max'], $config['sort'], $config['from'], $config['lang'], $config['images']], 'Ungültiges fällt auf die Vorlage zurück');
    $config = Digest::normalize(['template' => 'custom', 'from' => '2026-03-10', 'to' => '2026-03-01']);
    T::same(['2026-03-01', '2026-03-10'], [$config['from'], $config['to']], 'vertauschte Tage');
    $month = Digest::normalize(['template' => 'month']);
    T::same(['last_month', true, 200], [$month['period'], $month['group'], $month['max']], 'Rückblick: nach Kategorie, alle Beiträge');
    T::same('days7', Digest::normalize(['template' => '../x'])['template'], 'unbekannte Vorlage');
    T::same(null, Digest::of(['digest_json' => '{"template":"x"}']), 'fremdes JSON ist keine Auswahl');
    T::same(null, Digest::of([]), 'Kampagne ohne Spalte');
});

T::run('Zeiträume', static function (): void {
    $period = static fn (string $name, string $now, array $more = [], ?string $last = null): array => array_values(Digest::period(['period' => $name] + $more + ['from' => '', 'to' => ''], (int) strtotime($now), $last) ?? []);
    T::same(['2026-06-09 12:00:01', '2026-06-10 12:00:00'], $period('hours24', '2026-06-10 12:00:00'), '24 Stunden');
    T::same(['2026-06-07 12:00:01', '2026-06-10 12:00:00'], $period('hours72', '2026-06-10 12:00:00'), '72 Stunden');
    T::same(['2026-06-03 12:00:01', '2026-06-10 12:00:00'], $period('days7', '2026-06-10 12:00:00'), 'eine Woche');
    // Umstellung am 29.03.2026 (23-Stunden-Tag) und am 25.10.2026 (25-Stunden-Tag).
    T::same('2026-03-28 11:00:01', $period('hours24', '2026-03-29 12:00:00')[0], 'Sommerzeit: 24 echte Stunden');
    T::same('2026-10-24 13:00:01', $period('hours24', '2026-10-25 12:00:00')[0], 'Winterzeit: 24 echte Stunden');
    T::same('2026-03-23 12:00:01', $period('days7', '2026-03-30 12:00:00')[0], 'eine Woche endet zur selben Uhrzeit');
    T::same(['2026-12-01 00:00:00', '2026-12-31 23:59:59'], $period('last_month', '2027-01-01 00:00:00'), 'Jahreswechsel');
    T::same(['2026-02-01 00:00:00', '2026-02-28 23:59:59'], $period('last_month', '2026-03-31 23:59:59'), 'am 31. nicht der falsche Monat');
    T::same(['2028-02-01 00:00:00', '2028-02-29 23:59:59'], $period('last_month', '2028-03-15 08:00:00'), 'Schaltjahr');
    T::same(['2026-05-01 08:00:01', '2026-05-09 10:00:00'], $period('since_last', '2026-05-09 10:00:00', [], '2026-05-01 08:00:00'), 'seit der letzten Kampagne');
    T::same([], $period('since_last', '2026-05-09 10:00:00'), 'noch nichts versendet');
    T::same(['2026-05-01 00:00:00', '2026-05-02 23:59:59'], $period('custom', '2026-05-09 10:00:00', ['from' => '2026-05-01', 'to' => '2026-05-02']), 'eigener Zeitraum, beide Tage ganz');
    // Aufeinanderfolgende Läufe: kein Beitrag doppelt, keiner verloren.
    T::same(strtotime($period('hours24', '2026-06-10 12:00:00')[1]) + 1, strtotime($period('hours24', '2026-06-11 12:00:00')[0]), 'nahtlos zum nächsten Tag');
});

T::run('Platzhalter und fremder Text', static function (): void {
    T::same('{ {email}} und { { {x}}}', Digest::inert("{{email}} und {{{x}}}"), 'geschweifte Klammern');
    T::same('{ {email}}', Digest::inert("{\u{200B}{email}}"), 'unsichtbares Zeichen dazwischen');
    T::same('{ {posts_end}}', Digest::inert('{{posts_end}}'), 'Markierung');
    T::same('a {{x}} 3 Mai', Digest::fill('a{{posts_start}} {{x}} {{ posts_count }} {{posts_period}}', ['count' => 3, 'label' => 'Mai']), 'Füllen');
    T::same('a {{posts_count}}', Digest::fill('a {{posts_count}}{{posts_end}}', null), 'ohne Auswahl fallen nur Markierungen weg');
    T::same('kurz', Digest::shorten('kurz', 10), 'kürzen');
    T::same('ein zwei…', Digest::shorten('ein zwei dreivier', 12), 'an der Wortgrenze');
});

T::run('Texte und Dokumentation', static function () use ($repo): void {
    $keys = static function (string $locale) use ($repo): array {
        preg_match_all('/^  "(newsletter\.(?:digest|error)\.[a-z0-9_]+)": "(.*)"$/m', (string) file_get_contents($repo . '/CMS/lang/' . $locale . '.yaml'), $found);

        return array_combine($found[1], $found[2]);
    };
    $de = $keys('de');
    $en = $keys('en');
    T::same(array_keys($de), array_keys($en), 'gleiche Schlüssel in beiden Sprachen');
    foreach ($de as $key => $text) {
        T::same(preg_match_all('/%[sd]/', $text), preg_match_all('/%[sd]/', $en[$key]), $key . ': gleiche Platzhalter');
    }
    foreach (Digest::TEMPLATES as $template) {
        T::check(isset($de['newsletter.digest.template_' . $template], $de['newsletter.digest.about_' . $template]), $template . ' hat Name und Beschreibung');
    }
    foreach (['period' => Digest::PERIODS, 'sort' => Digest::SORTS, 'mode' => Digest::MODES] as $prefix => $values) {
        foreach ($values as $value) {
            T::check(isset($de["newsletter.digest.{$prefix}_{$value}"]), "{$prefix} {$value}");
        }
    }
    $hooks = (string) file_get_contents($repo . '/DOC/core/HOOKS-REFERENCE.md');
    T::check(str_contains($hooks, '`cms_newsletter_digest_posts`') && str_contains($hooks, '`cms_newsletter_digest_html`'), 'Filter stehen in HOOKS-REFERENCE.md');
    T::check(str_contains((string) file_get_contents($repo . '/DOC/core/DATABASE-SCHEMA.md'), '`digest_json`'), 'DATABASE-SCHEMA.md nennt die Spalte');
    T::check(str_contains((string) file_get_contents($repo . '/DOC/admin/pages-posts/NEWSLETTER.md'), 'Kampagne aus Beiträgen'), 'Handbuch');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('nldigest');
$pdo = $site->pdo();
$run = static function (string $code) use ($site): mixed {
    $output = $site->runPhp("require_once dirname(__DIR__) . '/includes/functions.php';\nuse CMS\\Services\\Newsletter\\NewsletterDigest as D;\nuse CMS\\Services\\Newsletter\\NewsletterMailer as M;\nuse CMS\\Services\\Newsletter\\NewsletterRepository as R;\nuse CMS\\Services\\Newsletter\\NewsletterDispatcher as X;\n" . $code);
    $data = json_decode($output, true);
    T::check($data !== null || trim($output) === 'null', 'Aufruf in der Installation', mb_substr($output, 0, 1200));

    return $data;
};
$one = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();
$row = static fn (int $id): array => $pdo->query("SELECT * FROM cms_newsletter_campaigns WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC) ?: [];

$site->request('/');
$zone = (string) $run('echo json_encode(date_default_timezone_get());');
date_default_timezone_set($zone);
$ago = static fn (string $modify): string => date('Y-m-d H:i:s', (int) strtotime($modify));
$pdo->exec('DELETE FROM cms_posts');
$pdo->exec("INSERT INTO cms_post_categories (id, name, slug, parent_id, sort_order) VALUES (901, 'Technik', 't-technik', NULL, 2), (902, 'Netzwerk', 't-netzwerk', 901, 1), (903, 'Alltag', 't-alltag', NULL, 1)");
$pdo->exec("INSERT INTO cms_post_tags (id, name, slug, post_count) VALUES (901, 'Server', 't-server', 2), (902, 'Garten', 't-garten', 1)");
$author = (int) $one('SELECT MIN(id) FROM cms_users');
$en = ['title' => 'title_' . 'en', 'slug' => 'slug_' . 'en', 'content' => 'content_' . 'en', 'excerpt' => 'excerpt_' . 'en'];
$add = static function (int $id, string $title, array $fields = []) use ($pdo, $author, $ago): void {
    $fields += ['id' => $id, 'title' => $title, 'slug' => 'dg-' . $id, 'content' => '<p>Inhalt ' . $id . '</p>', 'excerpt' => 'Auszug ' . $id, 'status' => 'published', 'published_at' => $ago('-2 hours'), 'author_id' => $author];
    $pdo->prepare('INSERT INTO cms_posts (' . implode(', ', array_keys($fields)) . ') VALUES (' . implode(', ', array_fill(0, count($fields), '?')) . ')')->execute(array_values($fields));
};
$ids = static fn (array $config, string $more = ''): array => $run('$f = D::find(D::normalize(' . var_export($config, true) . ')' . $more . '); echo json_encode(array_column($f["posts"], "id"));');

T::run('Sichtbarkeit je Fall', static function () use ($add, $ago, $ids, $pdo): void {
    $add(1, 'Sichtbar');
    $add(2, 'Entwurf', ['status' => 'draft']);
    $add(3, 'Geplant', ['published_at' => $ago('+1 day')]);
    $add(4, 'Abgelaufen', ['expires_at' => $ago('-1 minute')]);
    $add(5, 'Läuft später ab', ['expires_at' => $ago('+1 day')]);
    $add(6, 'Papierkorb', ['status' => 'trash', 'trashed_at' => $ago('-1 minute')]);
    $add(7, 'Gelöscht, Status falsch', ['trashed_at' => $ago('-1 minute')]);
    $add(8, 'Privat', ['status' => 'private']);
    $pdo->exec("INSERT INTO cms_content_drafts (entity_type, entity_id, locale, format, title, fields_json, base_json, base_version, version, status, editors_json, created_at, updated_at) VALUES ('post', 1, '', 1, 'Arbeitstitel geheim', '{}', '{}', '', 1, 'draft', '[]', NOW(), NOW())");
    $found = $ids(['template' => 'hours24']);
    sort($found);
    T::same([1, 5], $found, 'nur was jeder Besucher sieht');
    $found = $ids(['template' => 'selected', 'ids' => '1,2,3,4,5,6,7,8']);
    sort($found);
    T::same([1, 5], $found, 'auch bei einzeln gewählten Beiträgen');
});

T::run('Vorlagen und Grenzen', static function () use ($add, $ago, $ids, $pdo, $run): void {
    $pdo->exec('DELETE FROM cms_posts');
    $add(11, 'Vor zwei Stunden', ['category_id' => 901, 'views' => 5]);
    $add(12, 'Vor 30 Stunden', ['published_at' => $ago('-30 hours'), 'category_id' => 902, 'views' => 50]);
    $add(13, 'Vor fünf Tagen', ['published_at' => $ago('-5 days'), 'category_id' => 903]);
    $add(14, 'Letzter Monat Anfang', ['published_at' => date('Y-m-d 00:00:00', (int) strtotime('first day of last month')), 'category_id' => 903, 'views' => 7]);
    $add(15, 'Letzter Monat Ende', ['published_at' => date('Y-m-d 23:59:59', (int) strtotime('last day of last month')), 'category_id' => 901, 'views' => 900]);
    $add(16, 'Vorletzter Monat', ['published_at' => date('Y-m-d H:i:s', (int) strtotime(date('Y-m-01', (int) strtotime('first day of last month'))) - 1), 'content_updated_at' => $ago('-1 day')]);
    $pdo->exec('INSERT INTO cms_post_category_rel (post_id, category_id) VALUES (13, 902)');
    $pdo->exec('INSERT INTO cms_post_tag_rel (post_id, tag_id) VALUES (11, 901), (13, 901), (13, 902)');
    $recent = static fn (array $list): array => array_values(array_intersect($list, [11, 12, 13]));
    T::same([11], array_values(array_diff($ids(['template' => 'hours24']), [15])), '24 Stunden');
    T::same([11, 12], $recent($ids(['template' => 'hours72'])), '72 Stunden');
    T::same([11, 12, 13], $recent($ids(['template' => 'days7'])), 'eine Woche, neueste zuerst');
    T::same([13, 12, 11], $recent($ids(['template' => 'days7', 'sort' => 'oldest'])), 'älteste zuerst');
    T::same([11, 12, 13], $recent($ids(['template' => 'category', 'cats' => [901, 903]])), 'mehrere Kategorien mit Unterkategorien');
    T::same([11], $recent($ids(['template' => 'category', 'cats' => [901], 'sub' => '0'])), 'ohne Unterkategorien');
    T::same([12, 13], $recent($ids(['template' => 'category', 'cats' => [902]])), 'auch weitere Kategorien eines Beitrags');
    T::same([11], $recent($ids(['template' => 'category', 'cats' => [901], 'period' => 'hours24'])), 'Kategorie in 24 Stunden');
    T::same([], $ids(['template' => 'category']), 'keine Kategorie gewählt: nichts statt alles');
    T::same([11, 13], $recent($ids(['template' => 'tag', 'tags' => [901]])), 'Schlagwort');
    T::same([13], $recent($ids(['template' => 'tag', 'tags' => [901], 'cats' => [902]])), 'Schlagwort in Kategorie');
    T::same([], $ids(['template' => 'tag']), 'kein Schlagwort gewählt');
    $month = $ids(['template' => 'month']);
    T::check(in_array(14, $month, true) && in_array(15, $month, true) && !in_array(16, $month, true) && !in_array(11, $month, true) === (date('Y-m', (int) strtotime('-2 hours')) === date('Y-m')), 'Kalendermonat von der ersten bis zur letzten Sekunde', json_encode($month));
    T::same([16], $ids(['template' => 'updated']), 'aktualisiert: nur früher erschienene');
    $popular = $ids(['template' => 'popular', 'period' => 'custom']);
    T::same([15, 12, 14, 11], $popular, 'meistgelesen nach Aufrufen, ohne Beiträge ohne Aufruf');
    T::same([13, 11], $ids(['template' => 'selected', 'ids' => [13, 11], 'sort' => 'oldest']), 'einzelne Beiträge');
    T::same([], $ids(['template' => 'selected']), 'nichts ausgewählt');
    T::same([11, 13], $recent($ids(['template' => 'days7', 'exclude' => [12]])), 'abgewählt');
    $limited = $run('$f = D::find(D::normalize(["template" => "custom", "max" => 2])); echo json_encode([count($f["posts"]), $f["total"]]);');
    T::same([2, 6], $limited, 'Höchstzahl, Gesamtzahl bleibt bekannt');
    T::same([], $ids(['template' => 'since_last']), 'noch keine Kampagne versendet');
    $pdo->exec("INSERT INTO cms_newsletter_campaigns (id, name, subject, status, started_at, segment_slug, locale) VALUES (500, 'a', 'a', 'sent', '" . $ago('-3 days') . "', '', ''), (501, 'b', 'b', 'sent', '" . $ago('-1 hour') . "', 'anderes', 'de')");
    T::same([11, 12], $recent($ids(['template' => 'since_last'], ', ["segment" => "", "locale" => "de"]')), 'seit dem letzten Versand an dieselben Empfänger');
    T::same([], $ids(['template' => 'since_last'], ', ["segment" => "anderes", "locale" => "de"]'), 'je Thema');
});

T::run('Inhalt, Maskierung und Bilder', static function () use ($add, $pdo, $run, $site): void {
    $pdo->exec('DELETE FROM cms_posts');
    @mkdir($site->dir . '/uploads/nltest', 0755, true);
    $image = imagecreatetruecolor(1200, 600);
    imagewebp($image, $site->dir . '/uploads/nltest/bild.webp');
    @mkdir($site->dir . '/uploads/member', 0755, true);
    imagejpeg($image, $site->dir . '/uploads/member/geheim.jpg');
    $pdo->exec("INSERT INTO cms_media (filename, filepath, filetype, alt_text, filesize) VALUES ('bild.webp', 'nltest/bild.webp', 'image/webp', 'Ein \"Testbild\"', 1)");
    $add(21, '<script>alert(1)</script> & {{email}} "Zitat"', ['excerpt' => "Auszug <b>fett</b> {{unsubscribe_url}} {\u{200B}{posts_end}}", 'featured_image' => '/uploads/nltest/bild.webp', 'category_id' => 901]);
    $add(22, 'Ohne Bild', ['excerpt' => '', 'content' => '<p>Anfang des Textes</p>', 'featured_image' => '/uploads/member/geheim.jpg']);
    $mail = $run('$c = D::normalize(["template" => "hours24"]); $f = D::find($c); $x = D::compose($c, $f); $r = ["id" => 1, "subject" => "S {{posts_count}}", "preview_text" => "P {{posts_period}}", "digest_json" => D::encode($c + ["count" => 2, "label" => "heute"])] + $x;
        $s = ["email" => "leser@example.test", "first_name" => "Lea", "optin_token" => "tok", "locale" => "de"];
        echo json_encode(["x" => $x, "mail" => M::renderCampaign($r, $s), "web" => M::renderWebVersion($r, null, "de"), "again" => R::html($x["content_html"]) === $x["content_html"], "warn" => error_get_last()]);');
    $html = $mail['mail']['html'];
    T::same('S 2', $mail['mail']['subject'], 'Platzhalter im Betreff');
    T::check(str_contains($html, 'P heute'), 'Platzhalter im Vorschautext');
    T::check(!str_contains($html, '<script') && str_contains($html, '&lt;script&gt;alert(1)'), 'Titel maskiert');
    T::same(0, substr_count($html, 'leser@example.test'), 'Platzhalter im Titel bleibt wirkungslos');
    T::same(1, substr_count($mail['x']['content_html'], '{{posts_end}}'), 'fremde Markierung beendet die Liste nicht');
    T::check(!str_contains($html, '{{posts_') && !str_contains($mail['web'], '{{posts_'), 'Markierungen erscheinen nicht');
    T::check(str_contains($html, 'Hallo Lea'), 'Anrede');
    T::check(preg_match('#<img[^>]+src="(https?://[^"]+/uploads/newsletter/[0-9a-f]{24}\.jpg|https?://[^"]+newsletter[^"]+\.jpg[^"]*)"#', $html, $src) === 1, 'Bild als JPEG mit ganzer Adresse', $html);
    T::check(str_contains($mail['x']['content_html'], 'width="560" height="280"') && str_contains($mail['x']['content_html'], 'alt="Ein &quot;Testbild&quot;"') || str_contains($mail['x']['content_html'], 'alt=\'Ein "Testbild"\''), 'Größe und Alternativtext', $mail['x']['content_html']);
    T::same(1, substr_count($mail['x']['content_html'], '<img'), 'Bild aus dem Mitgliederbereich fehlt');
    $file = glob($site->dir . '/uploads/newsletter/*.jpg') ?: [];
    T::same([1, 560, IMAGETYPE_JPEG], [count($file), getimagesize($file[0] ?? '')[0] ?? 0, getimagesize($file[0] ?? '')[2] ?? 0], 'eine Kopie, echtes JPEG, 560 Pixel');
    if ($src !== []) {
        $answer = $site->request((string) preg_replace('#^https?://[^/]+#', '', html_entity_decode($src[1])));
        T::same(200, $answer['status'] ?? null, 'Bild ist ohne Anmeldung abrufbar');
    }
    T::check(str_contains($html, 'Anfang des Textes'), 'ohne Auszug der Anfang des Textes');
    T::check(preg_match('#href="https?://[^"]+/[^"]*dg-22"#', $html) === 1, 'ganze Adresse des Beitrags');
    T::check($mail['again'], 'Inhalt übersteht erneutes Speichern unverändert');
    T::check(str_contains($mail['x']['content_text'], 'Ohne Bild') && str_contains($mail['x']['content_text'], 'dg-22') && !str_contains($mail['x']['content_text'], '{{email}}'), 'Textfassung');
    $titles = $run('$c = D::normalize(["template" => "month", "period" => "hours24", "mode" => "title"]); echo json_encode(D::compose($c, D::find($c))["content_html"]);');
    T::check(str_contains($titles, '<h2>Technik</h2>') && strpos($titles, '<h2>Technik') < strpos($titles, '<h2>Ohne Kategorie') && str_contains($titles, '<li>') && !str_contains($titles, '<img') && str_contains($titles, '2 Beiträge sind erschienen.'), 'Rückblick: Zahlen, Gruppen, nur Titel', $titles);
    $filtered = $run('\CMS\Hooks::addFilter("cms_newsletter_digest_posts", static fn ($p, $c) => [["title" => "Aus dem Filter {{email}}", "url" => "https://example.org/a"], ["title" => "ohne Adresse"]], 10, 2); \CMS\Hooks::addFilter("cms_newsletter_digest_html", static fn ($h, $p, $c) => $h . "<p>Zusatz</p><script>x</script>", 10, 3); $c = D::normalize(["template" => "hours24"]); $f = D::find($c); echo json_encode([count($f["posts"]), D::compose($c, $f)["content_html"]]);');
    T::check($filtered[0] === 1 && str_contains($filtered[1], 'Aus dem Filter { {email}}') && str_contains($filtered[1], 'Zusatz') && !str_contains($filtered[1], '<script'), 'Filter', json_encode($filtered));
});

T::run('Sprachen', static function () use ($add, $pdo, $ids, $run, $en): void {
    $pdo->exec('DELETE FROM cms_posts');
    $add(31, 'Nur deutsch');
    $add(32, 'Beides deutsch', [$en['title'] => 'Both english', $en['slug'] => 'both-english', $en['content'] => '<p>English body</p>', 'excerpt' => 'Deutscher Auszug']);
    if ($run('echo json_encode(D::languages());') !== ['de', 'en']) {
        T::info('Englisch ist in der Installation nicht aktiv.');

        return;
    }
    T::same([32], $ids(['template' => 'hours24', 'lang' => 'en']), 'englisch: nur Beiträge mit englischer Fassung');
    $post = $run('echo json_encode(D::find(D::normalize(["template" => "hours24", "lang" => "en"]))["posts"][0]);');
    T::same('Both english', $post['title'], 'Titel');
    T::check(str_contains($post['url'], '/en/') && str_contains($post['url'], 'both-english'), 'Adresse', $post['url']);
    T::same('English body', $post['excerpt'], 'kein deutscher Auszug unter englischem Titel');
    $both = $run('echo json_encode(array_column(D::find(D::normalize(["template" => "hours24", "lang" => "en", "other" => 1]))["posts"], "title", "id"));');
    ksort($both);
    T::same([31 => 'Nur deutsch', 32 => 'Both english'], $both, 'auf Wunsch auch Beiträge ohne Übersetzung');
    $text = $run('$c = D::normalize(["template" => "month", "period" => "hours24", "lang" => "en"]); $f = D::find($c); echo json_encode([D::compose($c, $f)["content_html"], D::suggest($c, $f)]);');
    T::check(str_contains($text[0], 'Hello {{first_name}}') && str_contains($text[0], '1 post was published.') && str_starts_with($text[1]['subject'], 'Review:'), 'Texte der Mail englisch', json_encode($text));
});

$jar = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
T::check($jar !== null, 'Anmeldung in der Verwaltung');
/** Felder des Formulars, wie ein Browser ohne JavaScript sie sendet. */
$fields = static function (string $html): array {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xpath = new DOMXPath($dom);
    $form = $xpath->query('//form[.//input[@name="options_hash"]]')->item(0);
    $pairs = [];
    foreach ($form !== null ? $xpath->query('.//input[@name]|.//select[@name]', $form) : [] as $node) {
        if ($node->nodeName === 'select') {
            $option = $xpath->query('.//option[@selected]', $node)->item(0) ?? $xpath->query('.//option', $node)->item(0);
            $pairs[] = [$node->getAttribute('name'), $option?->getAttribute('value') ?? ''];
        } elseif (!in_array($node->getAttribute('type'), ['checkbox', 'radio'], true) || $node->hasAttribute('checked')) {
            $pairs[] = [$node->getAttribute('name'), $node->getAttribute('value')];
        }
    }
    parse_str(implode('&', array_map(static fn (array $pair): string => rawurlencode($pair[0]) . '=' . rawurlencode($pair[1]), $pairs)), $post);

    return $post;
};
$location = static fn (array $answer): string => preg_match('/^location:\s*(\S+)/im', is_array($answer['headers'] ?? null) ? implode("\n", array_map(static fn ($k, $v): string => is_int($k) ? (string) $v : $k . ': ' . (is_array($v) ? implode(',', $v) : $v), array_keys($answer['headers']), $answer['headers'])) : (string) ($answer['headers'] ?? ''), $m) === 1 ? (string) preg_replace('/#.*$/', '', $m[1]) : '';

/** Jede Anfrage braucht ein frisches Token. */
$token = static fn (): string => LiveSite::csrfToken($site->request('/admin/newsletter?section=digest&template=hours24', $jar)['body']);

T::run('Verwaltung ohne JavaScript', static function () use ($site, $jar, $pdo, $add, $ago, $fields, $location, $token, $one, $row): void {
    $pdo->exec('DELETE FROM cms_posts');
    $add(41, 'Erster Beitrag', ['category_id' => 901, 'views' => 3]);
    $add(42, 'Zweiter Beitrag', ['category_id' => 903]);
    $add(43, 'Dritter Beitrag', ['category_id' => 903, 'published_at' => $ago('-3 hours')]);
    foreach (['campaigns', 'campaign'] as $section) {
        $page = $site->request('/admin/newsletter?section=' . $section, $jar)['body'];
        foreach (['hours24', 'hours72', 'days7', 'category', 'tag', 'month', 'since_last', 'popular', 'selected', 'custom', 'announcement'] as $template) {
            T::check(str_contains($page, 'section=digest&amp;template=' . $template . '"'), $section . ' bietet ' . $template);
        }
        T::check(!str_contains($page, 'template=updated'), 'ohne aktualisierte Beiträge keine Vorlage dafür');
    }
    $start = '/admin/newsletter?section=digest&template=hours24';
    $answer = $site->request($start, $jar);
    T::same(200, $answer['status'], 'Auswahlseite');
    T::check(!preg_match('/ style="/', (string) preg_replace('#^.*?admin-newsletter-page#s', '', $answer['body'])), 'keine Style-Attribute');
    $form = $fields($answer['body']);
    T::same(['41', '42', '43'], array_values((static function (array $list): array { sort($list); return $list; })($form['posts'] ?? [])), 'alle Beiträge angekreuzt');
    $count = (int) $one('SELECT COUNT(*) FROM cms_newsletter_campaigns');

    // Abwählen und Betreff ändern, dann Vorschau
    $preview = $site->request($start, $jar, ['action' => 'preview_digest', 'posts' => ['41', '43'], 'subject' => 'Mein Betreff'] + $form);
    $target = $location($preview);
    T::check(str_contains($target, 'exclude=42') && !str_contains($target, 'Betreff'), 'Vorschau: Auswahl in der Adresse, Texte nicht', $target);
    $second = $fields($site->request($target, $jar)['body']);
    T::same(['41', '43'], $second['posts'] ?? [], 'abgewählt bleibt abgewählt');
    T::same('Mein Betreff', $second['subject'] ?? null, 'eigener Betreff bleibt');
    T::same($count, (int) $one('SELECT COUNT(*) FROM cms_newsletter_campaigns'), 'Vorschau legt nichts an');

    // Auswahl ändern und ohne Vorschau anlegen: erst zeigen
    $changed = $site->request($start, $jar, ['action' => 'create_digest', 'period' => 'hours72'] + $second);
    T::check(str_contains($location($changed), 'section=digest') && (int) $one('SELECT COUNT(*) FROM cms_newsletter_campaigns') === $count, 'geänderte Auswahl wird erst gezeigt');

    $created = $site->request($start, $jar, ['action' => 'create_digest', 'csrf_token' => $token()] + $second);
    preg_match('/id=(\d+)/', $location($created), $m);
    $campaign = $row((int) ($m[1] ?? 0));
    T::same(['draft', 'Mein Betreff', null], [$campaign['status'] ?? null, $campaign['subject'] ?? null, $campaign['scheduled_at'] ?? null], 'Entwurf, nicht geplant, nicht versendet');
    T::check(str_contains($campaign['content_html'], 'Erster Beitrag') && str_contains($campaign['content_html'], 'Dritter Beitrag') && !str_contains($campaign['content_html'], 'Zweiter Beitrag'), 'Inhalt');
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_newsletter_sends'), 'keine Versandzeile');
    T::check((int) $one("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'newsletter.campaign.digest'") === 1, 'Protokoll');

    // Ohne Token, ohne Anmeldung
    $site->request($start, $jar, ['action' => 'create_digest', 'csrf_token' => 'falsch'] + $second);
    $site->request($start, null, ['action' => 'create_digest'] + $second);
    T::same($count + 1, (int) $one('SELECT COUNT(*) FROM cms_newsletter_campaigns'), 'ohne Token oder Anmeldung entsteht nichts');

    // Leere Auswahl
    $form = $fields($site->request('/admin/newsletter?section=digest&template=category', $jar)['body']);
    $site->request('/admin/newsletter?section=digest&template=category', $jar, ['action' => 'create_digest'] + $form);
    T::same($count + 1, (int) $one('SELECT COUNT(*) FROM cms_newsletter_campaigns'), 'ohne Kategorie kein Entwurf');

    // Jede Vorlage lässt sich anlegen
    foreach (['hours72' => [], 'days7' => [], 'category' => ['cats' => '901'], 'tag' => ['tags' => '901'], 'month' => ['period' => 'hours24'], 'since_last' => [], 'popular' => [], 'selected' => ['ids' => '42'], 'custom' => ['from' => date('Y-m-d', strtotime('-1 day'))], 'announcement' => []] as $template => $query) {
        if ($template === 'tag') {
            $pdo->exec('INSERT INTO cms_post_tag_rel (post_id, tag_id) VALUES (42, 901)');
        }
        $url = '/admin/newsletter?' . http_build_query(['section' => 'digest', 'template' => $template] + $query);
        $form = $fields($site->request($url, $jar)['body']);
        $made = $site->request($url, $jar, ['action' => 'create_digest'] + $form);
        preg_match('/section=campaign&id=(\d+)/', $location($made), $m);
        $campaign = $row((int) ($m[1] ?? 0));
        T::check(($campaign['status'] ?? '') === 'draft' && $campaign['subject'] !== '' && ($campaign['digest_json'] !== null) === ($template !== 'announcement'), $template . ': Entwurf', json_encode([$location($made), $campaign, array_slice($form, 0, 12)], JSON_UNESCAPED_UNICODE));
        $view = $site->request('/admin/newsletter?section=campaign&id=' . ($m[1] ?? 0), $jar)['body'];
        T::same($template !== 'announcement', str_contains($view, 'name="digest_refresh"'), $template . ': Schalter auf der Kampagnenseite');
    }
});

T::run('Aktualisieren beim Versand, leere Liste, zweiter Start', static function () use ($site, $jar, $pdo, $add, $ago, $fields, $location, $token, $one, $row, $run): void {
    $pdo->exec("INSERT INTO cms_newsletter_subscribers (email, status, locale, optin_token, segment_slug) VALUES ('leser@example.test', 'active', 'de', '" . str_repeat('a', 48) . "', '')");
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('mail_queue_enabled', '1') ON DUPLICATE KEY UPDATE option_value = '1'");
    $pdo->exec('DELETE FROM cms_posts');
    $add(51, 'Alter Beitrag');
    $url = '/admin/newsletter?section=digest&template=hours24&period=hours24&refresh=1';
    $form = $fields($site->request($url, $jar)['body']);
    T::check(str_contains($form['preview_text'] ?? '', '{{posts_count}}'), 'Vorschlag mit Platzhalter');
    preg_match('/id=(\d+)/', $location($site->request($url, $jar, ['action' => 'create_digest', 'subject' => 'Neu: {{posts_count}}'] + $form)), $m);
    $id = (int) ($m[1] ?? 0);
    $campaign = $row($id);
    $save = static fn (array $more): array => $site->request('/admin/newsletter?section=campaign&id=' . $id, $jar, $more + ['csrf_token' => $token(), 'action' => 'save_campaign', 'id' => $id, 'name' => 'N', 'subject' => 'Neu: {{posts_count}}', 'preview_text' => 'Zeitraum {{posts_period}}', 'content_text' => $campaign['content_text'], 'digest_present' => 1]);
    $save(['content_html' => '<p>Von Hand davor</p>' . $campaign['content_html'] . '<p>Von Hand danach</p>', 'digest_refresh' => 1]);
    T::check(str_contains($row($id)['digest_json'], '"refresh":true'), 'Schalter gespeichert');

    // Geplant; bis zum Start ändert sich der Bestand.
    $pdo->exec("UPDATE cms_newsletter_campaigns SET status = 'scheduled', scheduled_at = NOW() - INTERVAL 1 MINUTE WHERE id = {$id}");
    $pdo->exec('DELETE FROM cms_posts');
    $result = $run('echo json_encode(X::run());');
    $empty = $row($id);
    T::same([0, 'draft', null, 0], [$result['started'], $empty['status'], $empty['scheduled_at'], (int) $one("SELECT COUNT(*) FROM cms_newsletter_sends WHERE campaign_id = {$id}")], 'ohne Beiträge geht nichts hinaus, zurück auf Entwurf');
    foreach (['campaigns', 'campaign&id=' . $id] as $section) {
        T::check(str_contains($site->request('/admin/newsletter?section=' . $section, $jar)['body'], 'Im gewählten Zeitraum gibt es keine passenden Beiträge'), 'Meldung in der Verwaltung: ' . $section);
    }
    T::same(0, $run('echo json_encode(X::run()["started"]);'), 'kein neuer Versuch');

    $add(52, 'Frischer Beitrag');
    $add(53, 'Noch einer');
    $pdo->exec("UPDATE cms_newsletter_campaigns SET status = 'scheduled', scheduled_at = NOW() - INTERVAL 1 MINUTE WHERE id = {$id}");
    T::same(1, $run('echo json_encode(X::run()["started"]);'), 'mit Beiträgen gestartet');
    $sent = $row($id);
    T::check(str_contains($sent['content_html'], 'Frischer Beitrag') && str_contains($sent['content_html'], 'Noch einer') && !str_contains($sent['content_html'], 'Alter Beitrag'), 'Liste vom Zeitpunkt des Versands');
    T::check(str_contains($sent['content_html'], 'Von Hand davor') && str_contains($sent['content_html'], 'Von Hand danach'), 'eigener Text bleibt');
    T::same(['Neu: 2', false], [$sent['subject'], str_contains($sent['preview_text'], '{{')], 'Betreff und Vorschautext eingefroren');
    T::check(!str_contains($sent['digest_json'], 'notice'), 'alte Meldung weg');
    $queued = (string) $one("SELECT body FROM cms_mail_queue WHERE recipient = 'leser@example.test' ORDER BY id DESC LIMIT 1");
    T::check($queued === '' || (str_contains($queued, 'Frischer Beitrag') && str_contains($queued, 'Von Hand danach')), 'Mail hat denselben Inhalt');

    // Eingefroren: Spätere Änderungen und ein zweiter Start ändern nichts.
    $pdo->exec("UPDATE cms_posts SET title = 'Umbenannt'");
    $pdo->exec("UPDATE cms_newsletter_campaigns SET is_public = 1, status = 'sent', sent_at = NOW() WHERE id = {$id}");
    $again = $run('echo json_encode(X::start(' . $id . '));');
    T::same([false, $sent['content_html'], $sent['started_at']], [$again['success'], $row($id)['content_html'], $row($id)['started_at']], 'zweiter Start abgewiesen');
    $issue = $site->request('/newsletter/issue/' . $id)['body'];
    T::check(str_contains($issue, 'Frischer Beitrag') && !str_contains($issue, 'Umbenannt') && !str_contains($issue, '{{posts'), 'Webansicht zeigt dieselbe Liste');
    T::check(str_contains($site->request('/newsletter/archive')['body'] . $site->request('/newsletter')['body'], 'Neu: 2'), 'Archiv zeigt den eingefrorenen Betreff');

    // Kopie: wieder mit Platzhaltern und Auswahl
    preg_match('/id=(\d+)/', $location($site->request('/admin/newsletter?section=campaign&id=' . $id, $jar, ['csrf_token' => $token(), 'action' => 'duplicate_campaign', 'id' => $id])), $m);
    $copy = $row((int) ($m[1] ?? 0));
    T::same(['draft', 'Neu: {{posts_count}}', 'Zeitraum {{posts_period}}', true], [$copy['status'] ?? null, $copy['subject'] ?? null, $copy['preview_text'] ?? null, str_contains((string) ($copy['digest_json'] ?? ''), '"refresh":true')], 'Kopie lässt sich wieder verwenden');
    $site->request('/admin/newsletter?section=campaign&id=' . $copy['id'], $jar, ['csrf_token' => $token(), 'action' => 'refresh_digest', 'id' => $copy['id']]);
    $copy = $row((int) $copy['id']);
    T::check(str_contains($copy['content_html'], 'Umbenannt') && str_contains($copy['content_html'], 'Von Hand davor') && $copy['status'] === 'draft', 'neu laden auf Knopfdruck');

    // Ohne Markierungen: Schalter aus, Inhalt bleibt
    $site->request('/admin/newsletter?section=campaign&id=' . $copy['id'], $jar, ['csrf_token' => $token(), 'action' => 'save_campaign', 'id' => $copy['id'], 'name' => 'N', 'subject' => 'S', 'content_html' => '<p>Ganz eigener Text</p>', 'digest_present' => 1, 'digest_refresh' => 1]);
    T::check(!str_contains($row((int) $copy['id'])['digest_json'], '"refresh":true'), 'ohne Markierungen keine Aktualisierung');
    T::same('<p>Ganz eigener Text</p>', $run('$c = D::freeze(["digest_json" => D::encode(["refresh" => true] + D::normalize(["template" => "hours24"])), "content_html" => "<p>Ganz eigener Text</p>"]); echo json_encode($c["content_html"] ?? "<p>Ganz eigener Text</p>");'), 'Versand lässt den Inhalt stehen');
});

T::run('Zurückgezogen zwischen Anlegen und Versand, gleichzeitige Eingriffe', static function () use ($pdo, $add, $run, $row): void {
    $make = '$db = \CMS\Database::instance(); $make = static function (array $raw, string $status = "scheduled") use ($db): int { $c = D::normalize($raw); $f = D::find($c, ["segment" => "", "locale" => "de"]); $s = D::suggest($c, $f);
        $id = (int) R::instance()->saveCampaign($s + ["locale" => "de"] + D::compose($c, $f))["id"]; R::instance()->setCampaignDigest($id, D::encode($c + D::state($c, $f, $s["preview_text"])));
        $db->execute("UPDATE cms_newsletter_campaigns SET status = ?, scheduled_at = NOW() - INTERVAL 1 MINUTE WHERE id = ?", [$status, $id]); return $id; };
        $sends = static fn (int $id): int => (int) $db->get_var("SELECT COUNT(*) FROM cms_newsletter_sends WHERE campaign_id = ?", [$id]);';
    $reset = static function () use ($pdo, $add): void {
        $pdo->exec('DELETE FROM cms_posts');
        $add(61, 'Bleibt');
        $add(62, 'Geht wieder', ['slug' => 'geht-wieder-ä']);
    };
    foreach (["UPDATE cms_posts SET status = 'draft' WHERE id = 62", 'UPDATE cms_posts SET trashed_at = NOW() WHERE id = 62', 'UPDATE cms_posts SET expires_at = NOW() WHERE id = 62', 'DELETE FROM cms_posts WHERE id = 62'] as $sql) {
        $reset();
        $got = $run($make . '$id = $make(["template" => "hours24"]); $db->execute(' . var_export($sql, true) . '); $r = X::run(); $c = R::instance()->campaign($id); echo json_encode([$r["started"], $c["status"], $sends($id), D::of($c)["notice"]]);');
        T::same([0, 'draft', 0, 'newsletter.error.digest_withdrawn'], [$got[0], $got[1], $got[2], $got[3]['key'] ?? null], 'nichts geht hinaus: ' . $sql);
        T::same(str_starts_with($sql, 'DELETE') ? '#62' : 'Geht wieder', $got[3]['posts'] ?? null, 'Meldung nennt den Beitrag');
    }
    $reset();
    $got = $run($make . '$id = $make(["template" => "hours24"], "draft"); $db->execute("UPDATE cms_posts SET status = \'draft\' WHERE id = 62"); $c = R::instance()->campaign($id); $f = D::refresh($c); R::instance()->saveCampaign($f + $c, $id); R::instance()->setCampaignDigest($id, D::encode($f["digest"])); $c = R::instance()->campaign($id); echo json_encode([X::start($id)["success"], $c["preview_text"], str_contains($c["content_html"], "Geht wieder")]);');
    T::same([true, 'Bleibt', false], $got, 'neu geladen: Liste und Vorschautext ohne den Beitrag, Versand möglich');
    $reset();
    $got = $run($make . '$id = $make(["template" => "hours24"], "draft"); $db->execute("UPDATE cms_posts SET status = \'draft\' WHERE id = 62"); R::instance()->saveCampaign(["content_html" => "<p>Ohne Liste</p>"] + R::instance()->campaign($id), $id); $a = X::start($id)["success"]; R::instance()->saveCampaign(["preview_text" => "Eigener"] + R::instance()->campaign($id), $id); echo json_encode([$a, X::start($id)["success"]]);');
    T::same([false, true], $got, 'von Hand entfernt: erst wenn auch der Vorschautext ihn nicht mehr nennt');

    // Während der Start die Beiträge bestimmt, greift jemand anderes ein.
    $during = static fn (string $action): string => $make . '$id = $make(["template" => "hours24", "refresh" => 1]); $n = 0; \CMS\Hooks::addFilter("cms_newsletter_digest_posts", static function (array $posts) use ($id, &$n): array { if ($n++ === 0) { ' . $action . ' } return $posts; }, 10, 1); $r = X::run(); echo json_encode([$r["started"], R::instance()->campaign($id)["status"], $sends($id)]);';
    T::same([0, 'draft', 0], $run($during('X::cancel($id);')), 'gestoppt: es geht nichts hinaus');
    $won = $run($during('X::start($id);'));
    T::same([0, 'sent'], [$won[0], $won[1]], 'von Hand gestartet: bleibt gestartet, der Cron setzt sie nicht zurück');
    $won = $run($during('X::start($id); return [];'));
    T::same([0, 'sent'], [$won[0], $won[1]], 'auch wenn der Cron keine Beiträge findet');

    // Erschienen zwischen Anlegen und Versand: gehört in die nächste Ausgabe.
    $pdo->exec("DELETE FROM cms_newsletter_campaigns");
    $reset();
    $got = $run($make . '$id = $make(["template" => "hours24"], "draft"); sleep(2); $db->execute("INSERT INTO cms_posts (id, title, slug, content, status, published_at, author_id) VALUES (63, \'Dazwischen\', \'dg-63\', \'x\', \'published\', NOW(), 1)"); sleep(1); X::start($id); echo json_encode(array_column(D::find(D::normalize(["template" => "since_last"]), ["segment" => "", "locale" => "de"])["posts"], "id"));');
    T::same([63], $got, 'seit der letzten Kampagne: keine Lücke');
});

T::run('Thema mit Zahl als Schlüssel', static function () use ($site, $pdo): void {
    $pdo->exec("REPLACE INTO cms_newsletter_settings (setting_key, setting_value) VALUES ('segments', '365|Microsoft 365\nnews|Newsletter'), ('default_segment', '365'), ('show_segment_choice', '1')");
    $page = $site->request('/newsletter');
    T::check($page['status'] === 200 && str_contains($page['body'], '<option value="365" selected>Microsoft 365</option>'), 'Anmeldeseite');
});

T::run('Viele Beiträge', static function () use ($pdo, $run, $ago, $author): void {
    $pdo->exec('DELETE FROM cms_posts');
    $when = $ago('-1 hour');
    foreach (array_chunk(range(1000, 5999), 1000) as $chunk) {
        $pdo->exec("INSERT INTO cms_posts (id, title, slug, content, excerpt, status, published_at, author_id) VALUES " . implode(',', array_map(static fn (int $id): string => "({$id}, 'Beitrag {$id}', 'viel-{$id}', '<p>x</p>', '" . str_repeat('Langer Auszug ', 20) . "', 'published', '{$when}', {$author})", $chunk)));
    }
    $result = $run('$t = microtime(true); $c = D::normalize(["template" => "hours24", "max" => 200]); $f = D::find($c); $x = D::compose($c, $f); echo json_encode([count($f["posts"]), $f["total"], strlen($x["content_html"]), D::hasList($x["content_html"]), str_contains($x["content_html"], "Weitere Beiträge im Blog: 4800"), round(microtime(true) - $t, 2)]);');
    T::same([200, 5000, true, true], [$result[0], $result[1], $result[3], $result[4]], '200 von 5.000, Rest als Zahl', json_encode($result));
    T::check($result[2] < 180000, 'Inhalt unter der Grenze zum Kürzen (' . $result[2] . ' Zeichen)');
    T::check($result[5] < 5, 'zügig (' . $result[5] . ' s)');
});

T::run('Datenbank: neu und aktualisiert gleich', static function () use ($site, $pdo, $run): void {
    $columns = static fn (): array => $pdo->query("SELECT COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '{$site->dbName}' AND TABLE_NAME = 'cms_newsletter_campaigns' ORDER BY ORDINAL_POSITION")->fetchAll(\PDO::FETCH_NUM);
    $fresh = $columns();
    T::check(in_array('digest_json', array_column($fresh, 0), true), 'Neuinstallation hat die Spalte');
    $pdo->exec('ALTER TABLE cms_newsletter_campaigns DROP COLUMN digest_json');
    $pdo->exec("UPDATE cms_settings SET option_value = 'v31' WHERE option_name = 'db_schema_version'");
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
    $run('\CMS\Services\Newsletter\NewsletterInstaller::install(); echo json_encode(true);');
    T::same($fresh, $columns(), 'Update ergibt dieselbe Tabelle');
    $run('\CMS\Services\Newsletter\NewsletterInstaller::install(); echo json_encode(true);');
    T::same($fresh, $columns(), 'zweiter Lauf ändert nichts');
});

T::same('', trim(implode("\n", array_filter(explode("\n", $site->logs()), static fn (string $line): bool => preg_match('/PHP (?:Warning|Notice|Deprecated|Fatal)|Uncaught/', $line) === 1))), 'keine PHP-Meldungen');
$site->stop();
T::finish();
