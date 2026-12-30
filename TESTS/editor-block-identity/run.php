<?php
/**
 * Kennungen der Editor.js-Blöcke (4.5.0): Eine Kennung ordnet einem Block etwas zu, sie ist kein Inhalt.
 *
 * Teil 1: die Klasse, der Vergleich und die Prüfsumme der Versionen.
 * Teil 2 (`CMS_TEST_DB_*`): Speichern mit neuen Kennungen ergibt je Inhaltstyp keine Version und kein neues Änderungsdatum, echte
 *   Änderungen schon; Kopien und Austauschpakete enthalten keine Kennungen.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/editor-block-identity/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish();
}
$site = LiveSite::start('blockid');
$pdo = $site->pdo();

T::run('Klasse, Versionsvergleich und Ausgabe', static function () use ($site): void {
    $code = <<<'CODE'
require_once ABSPATH . 'includes/functions.php';
require_once ABSPATH . 'assets/htmlpurifier/HTMLPurifier.auto.php';
use CMS\Services\EditorJs\EditorJsBlockIdentity as Id;
$_SESSION = [];
$r = [];
$r['gültig'] = array_map(Id::isValid(...), ['abc123', 'a_b-c1', str_repeat('x', 32)]);
$r['ungültig'] = array_map(Id::isValid(...), ['abc12', str_repeat('x', 33), "abc123\n", 'abc 123', 'äbc123', '', null, 123456, ['abc123']]);

$text = static fn (string $value, mixed ...$id): array => $id + ['type' => 'paragraph', 'data' => ['text' => $value]];
$columns = static fn (string $a, string $b): array => ['id' => $a, 'type' => 'columns', 'data' => ['cols' => [['blocks' => [$text('links', id: $b)]], ['blocks' => [$text('rechts')]]]]];
$gallery = ['type' => 'imageGallery', 'data' => ['images' => [['id' => 'media-77', 'url' => '/uploads/a.jpg']]]];
$foreign = ['type' => 'fremd', 'data' => ['blocks' => [['id' => 'quelle-1', 'name' => 'x']]]];
$blocks = [$text('eins', id: 'gleich1'), $text('zwei', id: 'gleich1'), $text('drei', id: '<b>'), $text('vier'), $columns('spalte1', 'gleich1'), $gallery, $foreign, 'kein Block'];
$unique = Id::ensureUnique($blocks);
$ids = array_filter([...array_map(static fn (mixed $b): mixed => is_array($b) ? $b['id'] ?? null : null, $unique), $unique[4]['data']['cols'][0]['blocks'][0]['id'] ?? null]);
$r['eindeutig'] = [count($ids), count(array_unique($ids)), count(array_filter($ids, Id::isValid(...)))];
$r['erste bleibt'] = [$unique[0]['id'], $unique[4]['id']];
$r['verschachtelt ohne Kennung bleibt ohne'] = isset($unique[4]['data']['cols'][1]['blocks'][0]['id']);
$r['eigene id in Daten bleibt'] = [$unique[5]['data'] === $gallery['data'], $unique[6]['data'] === $foreign['data'], $unique[7]];
$r['nur Kennungen anders'] = Id::strip($unique) === Id::strip($blocks);
$r['zweiter Lauf ändert nichts'] = Id::ensureUnique($unique) === $unique;
$stripped = Id::strip($blocks);
$r['entfernt'] = [str_contains(json_encode($stripped), 'gleich1'), str_contains(json_encode($stripped), 'media-77'), str_contains(json_encode($stripped), 'quelle-1')];
$r['stripJson'] = [Id::stripJson('<p>alt</p>'), Id::stripJson(''), Id::stripJson('{"time":1,"blocks":[{"id":"abc123","type":"delimiter","data":[]}],"sections":{"content":1}}')];

$doc = static fn (array $blocks, array $more = []): string => json_encode($more + ['time' => 1, 'blocks' => $blocks, 'version' => '2.31.0']);
$stored = $doc([$text('eins', id: 'aaaaaa'), $columns('bbbbbb', 'cccccc')]);
$renamed = json_encode(['version' => '9', 'blocks' => [$text('eins', id: 'zzzzzz'), $columns('yyyyyy', 'xxxxxx')], 'time' => 99]);
$r['gleich'] = [Id::same($stored, $renamed), Id::same($stored, Id::stripJson($stored)), Id::same('', '')];
$r['anders'] = [
    Id::same($stored, $doc([$text('zwei', id: 'aaaaaa'), $columns('bbbbbb', 'cccccc')])), Id::same($stored, ''), Id::same('<p>a</p>', '<p>b</p>'),
    Id::same($doc([$text('a')], ['sections' => ['content' => 1]]), $doc([$text('a')], ['sections' => ['usage' => 1]])),
    Id::same($doc([$gallery]), str_replace('media-77', 'media-78', $doc([$gallery]))),
];
$r['nur Kennungen'] = [
    Id::onlyIdsDiffer(['title' => 'A', 'content' => $stored, 'n' => 1], ['title' => 'A', 'content' => $renamed, 'n' => '1'], ['content']),
    Id::onlyIdsDiffer(['title' => 'A', 'content' => $stored], ['title' => 'B', 'content' => $renamed], ['content']),
    Id::onlyIdsDiffer(['title' => 'A', 'content' => $stored], ['title' => 'A', 'content' => $stored], ['content']),
    Id::onlyIdsDiffer(['content' => null], ['content' => $stored], ['content']),
];
$hash = Id::textHash(...);
$r['Prüfsumme'] = [strlen($hash($text('Hallo Welt'))), $hash($text('Hallo Welt', id: 'aaaaaa')) === $hash($text(' Hallo&nbsp;<b>Welt</b> ', id: 'bbbbbb')), $hash($text('Hallo')) === $hash($text('Welt')),
    $hash($text('Hallo')) === $hash(['type' => 'header', 'data' => ['text' => 'Hallo', 'level' => 2]])];
$image = static fn (string $url): array => ['type' => 'image', 'data' => ['file' => ['url' => $url]]];
$r['Prüfsumme ohne Text'] = [$hash($image('/a.jpg')) === $hash($image('/a.jpg')), $hash($image('/a.jpg')) === $hash($image('/b.jpg')), $hash([]) !== ''];

$revisions = CMS\Services\PostRevisionService::getInstance();
$r['Fingerabdruck'] = [$revisions->computeFingerprint(['content' => $stored]) === $revisions->computeFingerprint(['content' => $renamed]),
    $revisions->computeFingerprint(['content' => $stored]) === $revisions->computeFingerprint(['content' => $doc([$text('neu')])])];
$diff = static fn (string $a, string $b): array => $revisions->diffEditorContent($a, $b)['stats'];
$r['Vergleich nur Kennungen'] = $diff($stored, $renamed);
$r['Vergleich geändert, Kennung gleich'] = $diff($doc([$text('eins', id: 'aaaaaa'), $text('zwei', id: 'bbbbbb')]), $doc([$text('eins', id: 'cccccc'), $text('zwei neu', id: 'bbbbbb')]));
$r['Vergleich doppelte Kennung'] = $diff($doc([$text('eins', id: 'aaaaaa'), $text('zwei', id: 'aaaaaa')]), $doc([$text('eins', id: 'aaaaaa'), $text('zwei', id: 'aaaaaa')]));

$all = [$text('Text <b>fett</b>', id: 'aaaaaa'), ['id' => 'bbbbbb', 'type' => 'header', 'data' => ['text' => 'Titel', 'level' => 2]], ['id' => 'cccccc', 'type' => 'list', 'data' => ['style' => 'ordered', 'items' => ['a', 'b']]],
    $columns('dddddd', 'eeeeee'), ['id' => 'ffffff', 'type' => 'accordion', 'data' => ['title' => 'Auf', 'items' => [['title' => 'Auf', 'content' => 'zu']]]], ['id' => 'gggggg', 'type' => 'table', 'data' => ['withHeadings' => true, 'content' => [['a', 'b'], ['c', 'd']]]],
    ['id' => 'hhhhhh', 'type' => 'code', 'data' => ['code' => 'echo 1;']], ['id' => 'iiiiii', 'type' => 'image', 'data' => ['file' => ['url' => '/uploads/a.jpg'], 'caption' => 'B']], ['id' => 'jjjjjj', 'type' => 'quote', 'data' => ['text' => 'Z', 'caption' => 'W']]];
$renderer = CMS\Services\EditorJsRenderer::getInstance();
$with = $renderer->render($doc($all));
$r['Ausgabe'] = [strlen($with) > 200, $with === $renderer->render(Id::stripJson($doc($all)))];
$r['Austausch'] = preg_match('/"id":"(aaaaaa|eeeeee)"/', (string) CMS\Services\Exchange\ExchangeSupport::editorJson($doc($all)));
$r['Übersetzungskopie'] = preg_match('/aaaaaa|eeeeee/', CMS\Services\Content\Translation\TranslationEditorService::withoutBlockIds($doc($all)));
foreach (['posts/PostsModule', 'pages/PagesModule'] as $file) {
    require_once ABSPATH . 'admin/modules/' . $file . '.php';
    $class = basename($file);
    $module = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    $r['Kopie ' . $class] = preg_match('/aaaaaa|eeeeee/', json_encode((new ReflectionMethod($class, 'removeEditorBlockIds'))->invoke($module, $all)));
}
echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
CODE;
    $output = $site->runPhp($code);
    $result = json_decode($output, true);
    T::check(is_array($result), 'Skript gelaufen', substr($output, 0, 800));
    $stats = static fn (int $same, int $changed = 0): array => ['added' => 0, 'removed' => 0, 'changed' => $changed, 'unchanged' => $same];
    foreach ([
        'gültig' => [true, true, true],
        'ungültig' => array_fill(0, 9, false),
        'eindeutig' => [8, 8, 8],
        'erste bleibt' => ['gleich1', 'spalte1'],
        'verschachtelt ohne Kennung bleibt ohne' => false,
        'eigene id in Daten bleibt' => [true, true, 'kein Block'],
        'nur Kennungen anders' => true,
        'zweiter Lauf ändert nichts' => true,
        'entfernt' => [false, true, true],
        'stripJson' => ['<p>alt</p>', '', '{"time":1,"blocks":[{"type":"delimiter","data":[]}],"sections":{"content":1}}'],
        'gleich' => [true, true, true],
        'anders' => [false, false, false, false, false],
        'nur Kennungen' => [true, false, false, false],
        'Prüfsumme' => [32, true, false, false],
        'Prüfsumme ohne Text' => [true, false, true],
        'Fingerabdruck' => [true, false],
        'Vergleich nur Kennungen' => $stats(2),
        'Vergleich geändert, Kennung gleich' => $stats(1, 1),
        'Vergleich doppelte Kennung' => $stats(2),
        'Ausgabe' => [true, true],
        'Austausch' => 0, 'Übersetzungskopie' => 0, 'Kopie PostsModule' => 0, 'Kopie PagesModule' => 0,
    ] as $case => $expected) {
        T::same($expected, $result[$case] ?? null, $case);
    }
});

$jar = $site->login('admin', LiveSite::ADMIN_PASSWORD);
$pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('content_additional_locales', '[\"fr\"]') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)");
$doc = static fn (string $text, string $seed, int $time): string => (string) json_encode(['time' => $time, 'blocks' => [
    ['id' => $seed . '-0001', 'type' => 'paragraph', 'data' => ['text' => $text, 'alignment' => 'left', 'spacing' => 'normal']],
    ['id' => $seed . '-0002', 'type' => 'header', 'data' => ['text' => 'Zwischentitel', 'level' => 2]],
], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE);

/** Formular öffnen und mit allen Feldern so abschicken, wie es der Browser täte. */
$submit = static function (string $url, string $marker, array $changes) use ($site, $jar): array {
    $document = Dom\HTMLDocument::createFromString($site->request($url, $jar)['body'], LIBXML_NOERROR);
    foreach ($document->querySelectorAll('form') as $form) {
        $fields = [...$form->querySelectorAll('[name]'), ...($form->id !== '' ? $document->querySelectorAll('[form="' . $form->id . '"][name]') : [])];
        $query = [];
        foreach ($fields as $field) {
            $tag = strtolower($field->tagName);
            $type = strtolower((string) $field->getAttribute('type'));
            if ($field->hasAttribute('disabled') || $tag === 'button' || in_array($type, ['submit', 'file'], true) || (in_array($type, ['checkbox', 'radio'], true) && !$field->hasAttribute('checked'))) {
                continue;
            }
            if ($tag === 'select') {
                $option = $field->querySelector('option[selected]') ?? $field->querySelector('option');
                $value = $option === null ? '' : ($option->hasAttribute('value') ? $option->getAttribute('value') : $option->textContent);
            } else {
                $value = $tag === 'textarea' ? $field->textContent : (string) ($field->hasAttribute('value') ? $field->getAttribute('value') : (in_array($type, ['checkbox', 'radio'], true) ? 'on' : ''));
            }
            $query[] = rawurlencode((string) $field->getAttribute('name')) . '=' . rawurlencode((string) $value);
        }
        parse_str(implode('&', $query), $values);
        if (!array_key_exists($marker, $values)) {
            continue;
        }

        return $site->request(strtok((string) $form->getAttribute('action'), '#') ?: $url, $jar, $changes + $values);
    }
    T::check(false, 'Formular gefunden: ' . $url);

    return ['status' => 0, 'body' => ''];
};

$stored = $doc('Erster Text', 'alt', 1);
$plain = (string) json_encode(['blocks' => json_decode($stored, true)['blocks']], JSON_UNESCAPED_UNICODE);
$pdo->prepare("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at, title_en, slug_en, content_en) VALUES ('Beitrag', 'beitrag', ?, 'published', 1, '2024-01-01 00:00:00', 'Post', 'post-en', ?)")->execute([$stored, $stored]);
$post = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO cms_pages (title, slug, content, status, author_id, title_en, slug_en, content_en) VALUES ('Seite', 'seite-x', ?, 'published', 1, 'Page', 'page-x', ?)")->execute([$stored, $stored]);
$page = (int) $pdo->lastInsertId();
$site->runPhp("require_once ABSPATH . 'includes/functions.php'; CMS\\Services\\Content\\Types\\ContentTypeRepository::getInstance()->save(0, ['label' => 'Referenzen', 'key' => 'referenz', 'route_prefix' => 'referenzen', 'content' => '1', 'is_active' => '1']);");
$pdo->prepare("INSERT INTO cms_content_entries (content_type_id, title, slug, content, title_en, slug_en, content_en, status, author_id, published_at) SELECT id, 'Eintrag', 'eintrag', ?, 'Entry', 'entry', ?, 'published', 1, '2024-01-01 00:00:00' FROM cms_content_types WHERE slug = 'referenz'")->execute([$plain, $plain]);
$entry = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO cms_kb_entries (title, keyword, slug, content, is_active) VALUES ('Begriff', 'Begriff', 'begriff', ?, 1)")->execute([$plain]);
$term = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO cms_content_translations (site_id, entity_type, entity_id, scope_id, locale, slug, title, content_json, excerpt, status, method, created_at, updated_at, published_at) VALUES (1, 'post', ?, 0, 'fr', 'article', 'Article', ?, '', 'published', 'edit', '2020-01-01 00:00:00', '2020-01-01 00:00:00', '2020-01-01 00:00:00')")->execute([$post, $plain]);
$translation = (int) $pdo->lastInsertId();

$cases = [
    'Beitrag' => ["/admin/posts?action=edit&id={$post}", 'posts', $post, 'content', "cms_post_revisions WHERE post_id = {$post}", ['_action' => 'save']],
    'Beitrag, englisch' => ["/admin/posts?action=edit&id={$post}&editor_locale=en", 'posts', $post, 'content_en', "cms_post_revisions WHERE post_id = {$post}", ['_action' => 'save', 'editor_locale' => 'en']],
    'Seite' => ["/admin/pages?action=edit&id={$page}", 'pages', $page, 'content', "cms_page_revisions WHERE page_id = {$page}", ['action' => 'save']],
    'Eintrag' => ["/admin/content-entries?type=referenz&action=edit&id={$entry}", 'content_entries', $entry, 'content', "cms_content_entry_revisions WHERE entry_id = {$entry}", []],
    'Eintrag, englisch' => ["/admin/content-entries?type=referenz&action=edit&id={$entry}", 'content_entries', $entry, 'content_en', "cms_content_entry_revisions WHERE entry_id = {$entry}", []],
    'Wissensdatenbank' => ["/admin/knowledgebase?section=edit&id={$term}", 'kb_entries', $term, 'content', '', []],
    'Sprachfassung' => ["/admin/translations?action=edit&type=post&id={$post}&locale=fr", 'content_translations', $translation, 'content', "cms_content_translation_revisions WHERE entity_type = 'post' AND entity_id = {$post} AND locale = 'fr'", ['action' => 'save']],
];
foreach ($cases as $name => [$url, $table, $id, $field, $revisions, $extra]) {
    T::run($name . ': neue Kennungen sind keine Änderung', static function () use ($submit, $pdo, $doc, $url, $table, $id, $field, $revisions, $extra): void {
        $column = $table === 'content_translations' ? 'content_json' : $field;
        $row = static fn (): array => (array) $pdo->query("SELECT updated_at, {$column} AS content FROM cms_{$table} WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $versions = static fn (): int => $revisions !== '' ? (int) $pdo->query("SELECT COUNT(*) FROM {$revisions}")->fetchColumn() : 0;
        $texts = static fn (string $content): array => array_column(array_column((array) (json_decode($content, true)['blocks'] ?? []), 'data'), 'text');
        // Ausgangsstand als Version anlegen: Die erste Speicherung eines Bestands sichert ihn.
        $first = $submit($url, 'title', [$field => $doc('Ausgangstext', 'erst', 2)] + $extra);
        T::check(in_array($first['status'], [200, 302, 303], true) && $texts((string) $row()['content']) === ['Ausgangstext', 'Zwischentitel'], 'Ausgangstext gespeichert', $first['status'] . ' ' . substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($first['body']))), 0, 500));
        $pdo->exec("UPDATE cms_{$table} SET updated_at = '2020-01-01 00:00:00' WHERE id = {$id}");
        $before = $versions();
        $submit($url, 'title', [$field => $doc('Ausgangstext', 'neu', 3)] + $extra);
        T::same('2020-01-01 00:00:00', $row()['updated_at'], 'Änderungsdatum bleibt');
        T::same($before, $versions(), 'keine Version');

        $submit($url, 'title', [$field => $doc('Neuer Text', 'neu', 4)] + $extra);
        T::same(['Neuer Text', 'Zwischentitel'], $texts((string) $row()['content']), 'geänderter Text ist gespeichert');
        T::check($row()['updated_at'] !== '2020-01-01 00:00:00', 'geänderter Text: neues Änderungsdatum');
        T::check($revisions === '' || $versions() > $before, 'geänderter Text: neue Version');
    });
}

T::run('Bestand mit Kennungen: gleicher Text ohne Kennungen ändert nichts', static function () use ($pdo, $submit, $cases, $doc): void {
    // Ab 4.5.1 speichern alle Typen Kennungen. Der Vergleich muss dann schon stimmen.
    foreach (['Eintrag', 'Wissensdatenbank', 'Sprachfassung'] as $name) {
        [$url, $table, $id, $field, $revisions, $extra] = $cases[$name];
        $column = $table === 'content_translations' ? 'content_json' : $field;
        $content = (string) $pdo->query("SELECT {$column} FROM cms_{$table} WHERE id = {$id}")->fetchColumn();
        $document = json_decode($content, true);
        foreach ($document['blocks'] as $index => $block) {
            $document['blocks'][$index] = ['id' => 'vorher-' . $index] + $block;
        }
        $pdo->prepare("UPDATE cms_{$table} SET {$column} = ?, updated_at = '2020-01-01 00:00:00' WHERE id = ?")->execute([json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
        $count = static fn (): int => $revisions !== '' ? (int) $pdo->query("SELECT COUNT(*) FROM {$revisions}")->fetchColumn() : 0;
        $before = $count();
        $submit($url, 'title', [$field => $doc('Neuer Text', 'spaeter', 5)] + $extra);
        T::same(['2020-01-01 00:00:00', $before], [$pdo->query("SELECT updated_at FROM cms_{$table} WHERE id = {$id}")->fetchColumn(), $count()], $name);
    }
});
T::run('Sprachfassung: SEO-Angaben zählen genau', static function () use ($submit, $pdo, $cases): void {
    [$url, , , , $revisions, $extra] = $cases['Sprachfassung'];
    $versions = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM {$revisions}")->fetchColumn();
    $title = static fn (string $value): array => $submit($url, 'title', ['meta' => ['meta_title' => $value, 'meta_description' => 'Text']] + $extra);
    $title('1000');
    $before = $versions();
    $title('1e3');
    T::same($before + 1, $versions(), 'ein Wert, der nur als Zahl gleich ist, ergibt eine Version');
    $title('1e3');
    T::same($before + 1, $versions(), 'dieselben Angaben nicht');
});
T::check(preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)[^\n]*/', $site->logs(), $warning) !== 1, 'keine Warnungen in den Protokollen', $warning[0] ?? '');
$site->stop();
T::finish();
