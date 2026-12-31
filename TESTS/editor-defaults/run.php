<?php
/**
 * editor-defaults: Voreinstellungen für den Block-Editor (4.5.0).
 *
 * Erster Teil ohne Datenbank (Domains, Normalisierung), danach echte Anfragen an eine frische Installation: Formular, Speichern,
 * Zurücksetzen, Ausgabe auf der Website. Das Verhalten im Editor prüft browser.cjs (braucht node mit playwright).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/editor-defaults/run.php [-v]
 */

declare(strict_types=1);

use CMS\Services\EditorJs\EditorDefaults;

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
require ABSPATH . 'core/Services/EditorJs/EditorDefaults.php';

T::run('Domains: tolerante Eingabe, Umlaute, Unbrauchbares', static function (): void {
    foreach ([
        'https://www.Shop.example/produkt?tag=1#x' => 'shop.example',
        'shop.example' => 'shop.example',
        '  //shop.example:8443/pfad ' => 'shop.example',
        '*.shop.example' => 'shop.example',
        'shop.example.' => 'shop.example',
        'go.shop.example' => 'go.shop.example',
        'bücher.example' => 'xn--bcher-kva.example',
        'https://www.bücher.example/liste' => 'xn--bcher-kva.example',
        '192.0.2.10' => '192.0.2.10',
        'localhost' => '',
        'kein host' => '',
        'name@shop.example' => '',
        'javascript:alert(1)' => '',
        '"><script>.example' => '',
        '-shop.example' => '',
        '1.2.3' => '',
        '' => '',
    ] as $input => $expected) {
        T::same($expected, EditorDefaults::normalizeDomain((string) $input), 'Domain aus „' . $input . '“');
    }
    T::same([['a.example', 'b.example'], ['falsch']], EditorDefaults::parseList("a.example,\r\n\r\nhttps://A.example/x\nb.example;\nfalsch"), 'Liste: Leerzeilen, Trennzeichen, Dubletten, falsche Zeile');
    T::same("bücher.example\nshop.example", EditorDefaults::listText(['xn--bcher-kva.example', 'shop.example']), 'Anzeige mit Umlaut');
});

T::run('Gespeicherte Werte: Unbrauchbares wird Werkseinstellung', static function (): void {
    $factory = EditorDefaults::factory();
    T::same($factory, EditorDefaults::normalize([]), 'leer = Werkseinstellung');
    T::same(['follow', true, true, 'theme'], [$factory['editor_link_rel'], $factory['editor_link_new_tab'], $factory['editor_ugc_nofollow'], $factory['editor_block_gap']], 'Folgen, neuer Tab, Forum mit nofollow, Abstand vom Theme');
    T::same($factory, EditorDefaults::normalize(['editor_link_rel' => 'noopener"><x', 'editor_spacer_height' => 41, 'editor_ugc_nofollow' => 'nein', 'editor_link_sponsored_domains' => ['x', 5, null], 'fremd' => 1]), 'fremde Werte verworfen');
    T::same('', EditorDefaults::encode($factory), 'Werkseinstellung wird leer gespeichert');
    $many = EditorDefaults::normalize(['editor_link_untrusted_domains' => array_map(static fn (int $i): string => "d{$i}.example", range(1, 250))]);
    T::same(EditorDefaults::MAX_DOMAINS, count($many['editor_link_untrusted_domains']), 'höchstens 200 Domains');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('editdef');
$pdo = $site->pdo();
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$tab = '/admin/settings?tab=content';

/** Felder des Einstellungsformulars, wie ein Browser ohne JavaScript sie sendet. */
$fields = static function (string $html): array {
    $form = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form:has([name="tab"])');
    $values = [];
    foreach ($form === null ? [] : $form->querySelectorAll('input[name], select[name], textarea[name]') as $field) {
        $name = (string) $field->getAttribute('name');
        if ($field->tagName === 'SELECT') {
            $values[$name] = (string) ($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value');
        } elseif ($field->tagName === 'TEXTAREA') {
            $values[$name] = $field->textContent;
        } elseif (!in_array($field->getAttribute('type'), ['checkbox', 'radio'], true) || $field->hasAttribute('checked')) {
            $values[$name] = (string) $field->getAttribute('value');
        }
    }

    return $values;
};
$save = static function (array $changes, array $remove = [], string $action = 'save') use ($site, $admin, $tab, $fields): string {
    $post = array_diff_key(array_merge($fields($site->request($tab, $admin)['body']), $changes, ['action' => $action]), array_fill_keys($remove, true));
    $answer = $site->request('/admin/settings', $admin, $post);
    T::same(302, $answer['status'], 'Speichern leitet weiter');

    return $site->request($tab, $admin)['body'];
};
$stored = static function () use ($pdo): ?array {
    $value = $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'setting_editor_defaults'")->fetchColumn();

    return $value === false ? null : (array) json_decode((string) $value, true);
};
$setting = static fn (string $name): mixed => $pdo->query('SELECT option_value FROM cms_settings WHERE option_name = ' . $pdo->quote($name))->fetchColumn();
$area = static fn (string $html): ?\Dom\Element => \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById('settingsEditorDefaults');

T::run('Formular: sichtbar beim Block-Editor, Werkseinstellung, kein Attribut im Editor', static function () use ($site, $admin, $tab, $area, $fields, $stored): void {
    $page = $site->request($tab, $admin);
    T::same(200, $page['status'], 'Seite lädt');
    $node = $area($page['body']);
    T::check($node !== null && !$node->hasAttribute('hidden'), 'Bereich sichtbar');
    T::check(!str_contains((string) $node?->innerHTML, 'admin.settings.'), 'alle Texte übersetzt');
    T::check(preg_match('/\sstyle="/', (string) $node?->innerHTML) === 0, 'keine style-Attribute');
    foreach (['Interne Links', 'Redaktionelle externe Links', 'Bezahlte Beiträge', 'Kommentare, Forenbeiträge', 'nicht vertraust'] as $text) {
        T::check(str_contains((string) $node?->textContent, $text), 'Hilfe nennt: ' . $text);
    }
    $values = $fields($page['body']);
    T::same(['follow', '1', '1', 'theme', '40', '2', false], [$values['editor_link_rel'] ?? '', $values['editor_link_new_tab'] ?? '', $values['editor_ugc_nofollow'] ?? '', $values['editor_block_gap'] ?? '', $values['editor_spacer_height'] ?? '', $values['editor_heading_level'] ?? '', isset($values['editor_table_headings'])], 'Werkseinstellung vorausgewählt');
    T::same(null, $stored(), 'noch nichts gespeichert');
    foreach (['/admin/posts?action=edit', '/admin/pages?action=edit'] as $path) {
        T::check(!str_contains($site->request($path, $admin)['body'], 'data-cms-editor-defaults'), $path . ': Editor ohne Zusatzangaben');
    }
    foreach (['de', 'en'] as $language) {
        $texts = (string) file_get_contents(ABSPATH . 'lang/' . $language . '.yaml');
        preg_match_all('/"(admin\.settings\.editor_defaults\.[a-z_.]+)":/', $texts, $keys);
        $all[$language] = $keys[1];
    }
    T::same($all['de'], $all['en'], 'gleiche Textschlüssel in beiden Sprachen');
});

T::run('Speichern: Domains bereinigt, Werte geprüft, alle Editoren bekommen die Vorgaben', static function () use ($site, $admin, $save, $stored, $fields, $setting): void {
    $page = $save([
        'editor_link_rel' => 'ugc',
        'editor_link_sponsored_domains' => "https://www.Partner.example/kampagne\nbücher.example\npartner.example",
        'editor_link_untrusted_domains' => 'fragwuerdig.example',
        'editor_block_gap' => 'wide',
        'editor_heading_level' => '3',
        'editor_table_headings' => '1',
    ], ['editor_link_new_tab']);
    T::check(str_contains($page, 'Einstellungen für Beiträge &amp; Sites gespeichert.'), 'Erfolgsmeldung');
    $values = (array) $stored();
    T::same(['partner.example', 'xn--bcher-kva.example'], $values['editor_link_sponsored_domains'] ?? null, 'bezahlte Domains');
    T::same(['ugc', false, 'wide', '3', true, ['fragwuerdig.example']], [$values['editor_link_rel'] ?? '', $values['editor_link_new_tab'] ?? null, $values['editor_block_gap'] ?? '', $values['editor_heading_level'] ?? '', $values['editor_table_headings'] ?? null, $values['editor_link_untrusted_domains'] ?? null], 'übrige Werte');
    T::same("partner.example\nbücher.example", str_replace("\r\n", "\n", $fields($page)['editor_link_sponsored_domains']), 'Umlaut im Feld lesbar');

    foreach (['/admin/posts?action=edit', '/admin/pages?action=edit', '/admin/knowledgebase?section=edit', '/admin/reusable-blocks?action=edit', '/admin/hub-sites?action=edit', '/admin/legal-sites', '/member/profile'] as $path) {
        $body = $site->request($path, $admin)['body'];
        if (!str_contains($body, 'editor-init')) {
            T::info($path . ' ohne Block-Editor in dieser Installation');
            continue;
        }
        $found = preg_match('/ data-cms-editor-defaults="([^"]+)"/', $body, $match) === 1 ? json_decode(html_entity_decode($match[1], ENT_QUOTES), true) : null;
        T::same(['ugc', false, 'wide', ['level' => 3], ['withHeadings' => true]], [$found['rel'] ?? null, $found['newTab'] ?? null, $found['gap'] ?? null, $found['blocks']['header'] ?? null, $found['blocks']['table'] ?? null], $path . ': Vorgaben ausgeliefert');
    }
});

T::run('Ungültiges: nichts gespeichert, Eingaben bleiben stehen', static function () use ($save, $stored, $fields, $area): void {
    $before = $stored();
    $page = $save(['editor_link_untrusted_domains' => "gut.example\nkein host\n<b>x</b>", 'editor_block_gap' => 'tight']);
    T::check(str_contains($page, 'Nichts wurde gespeichert') && str_contains($page, 'keine gültige Domain: kein host, &lt;b&gt;x&lt;/b&gt;'), 'Meldung nennt die Zeilen maskiert');
    T::same($before, $stored(), 'gespeicherte Vorgaben unverändert');
    $values = $fields($page);
    T::check(str_contains($values['editor_link_untrusted_domains'], 'kein host') && $values['editor_block_gap'] === 'tight', 'Eingaben stehen noch');
    T::same('true', $area($page)?->querySelector('[name="editor_link_untrusted_domains"]')?->getAttribute('aria-invalid'), 'Feld markiert');
    $page = $save(['editor_link_sponsored_domains' => implode("\n", array_map(static fn (int $i): string => "d{$i}.example", range(1, 201)))]);
    T::check(str_contains($page, 'höchstens 200 Domains'), '201 Domains abgelehnt');
    $page = $save(['editor_list_style' => 'erfunden']);
    T::check(str_contains($page, 'unbekannte Auswahl'), 'fremde Auswahl abgelehnt');
    T::same($before, $stored(), 'weiter unverändert');
});

T::run('Klassischer Editor: Bereich ausgeblendet, Werte bleiben; Tab „Allgemein“ ändert nichts', static function () use ($site, $admin, $save, $stored, $area, $setting, $fields): void {
    $before = $stored();
    $page = $save(['editor_type' => 'suneditor', 'post_permalink_preset' => 'slug', 'post_default_status' => 'published']);
    T::check($area($page)?->hasAttribute('hidden') === true, 'ohne JavaScript nach gespeichertem Wert ausgeblendet');
    T::same($before, $stored(), 'Vorgaben erhalten');
    $general = $site->request('/admin/settings?tab=general', $admin)['body'];
    $answer = $site->request('/admin/settings', $admin, ['action' => 'save'] + $fields($general));
    T::same(302, $answer['status'], '„Allgemein“ gespeichert');
    T::check(str_contains($site->request('/admin/settings?tab=general', $admin)['body'], 'Einstellungen gespeichert.'), 'mit Erfolg');
    T::same($before, $stored(), 'Vorgaben nach „Allgemein“ unverändert');
    T::same(['suneditor', '/%postname%', 'published'], [$setting('setting_editor_type'), $setting('setting_post_permalink_structure'), $setting('setting_post_default_status')], 'Editorwahl, URL-Struktur und Standardstatus nach „Allgemein“ unverändert');
    $save(['editor_type' => 'editorjs', 'post_permalink_preset' => 'blog', 'post_default_status' => 'draft']);
    T::same($before, $stored(), 'Vorgaben nach dem Zurückschalten unverändert');
    // Ein Formular ohne diesen Bereich lässt die Vorgaben stehen.
    $save([], ['editor_defaults_form', 'editor_link_rel', 'editor_link_sponsored_domains']);
    T::same($before, $stored(), 'ohne Kennung unverändert');
});

T::run('Schutz: ohne Token und ohne Recht nichts', static function () use ($site, $admin, $tab, $fields, $stored): void {
    $before = $stored();
    $post = ['action' => 'reset_editor_defaults'] + $fields($site->request($tab, $admin)['body']);
    $site->request('/admin/settings', $admin, ['csrf_token' => 'falsch'] + $post);
    T::same($before, $stored(), 'falsches Token: nicht zurückgesetzt');
    $site->createUser('mitglied', 'Pruef-Kennwort-1!');
    $member = $site->login('mitglied', 'Pruef-Kennwort-1!');
    T::check($member !== null, 'Mitglied angemeldet');
    $answer = $site->request('/admin/settings', $member, $post);
    T::check($answer['status'] !== 200 && $stored() === $before, 'Mitglied: nicht zurückgesetzt');
});

$blocks = json_encode(['time' => 1, 'version' => '2.31.7', 'blocks' => [
    ['id' => 'a', 'type' => 'paragraph', 'data' => ['text' => 'Eins <a href="https://partner.example/alt" target="_blank" rel="noopener noreferrer">Altlink</a>']],
    ['id' => 'b', 'type' => 'header', 'data' => ['text' => 'Kapitel', 'level' => 2]],
    ['id' => 'c', 'type' => 'paragraph', 'data' => ['text' => 'Mit eigenem Abstand', 'spacing' => 'loose']],
    ['id' => 'd', 'type' => 'spacer', 'data' => ['height' => 60, 'preset' => '60px']],
    ['id' => 'e', 'type' => 'button', 'data' => ['url' => 'https://partner.example/k', 'text' => 'Knopf', 'align' => 'left', 'color' => 'primary', 'size' => 'medium']],
    ['id' => 'f', 'type' => 'paragraph', 'data' => ['text' => 'Schluss']],
]], JSON_UNESCAPED_UNICODE);
$pdo->prepare("INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id, published_at, created_at, updated_at) VALUES ('Alt', 'alter-beitrag', ?, 'Kurz', 'published', 1, NOW() - INTERVAL 1 HOUR, NOW(), NOW())")->execute([$blocks]);
$postId = (int) $pdo->lastInsertId();

T::run('Zurücksetzen; Website ohne Vorgabe unverändert, mit Vorgabe nur Klassen zusätzlich', static function () use ($site, $admin, $blocks, $save, $stored, $setting): void {
    $page = $save([], [], 'reset_editor_defaults');
    T::check(str_contains($page, 'Voreinstellungen für den Block-Editor zurückgesetzt.'), 'Meldung');
    T::same(null, $stored(), 'Eintrag entfernt');
    T::same('editorjs', $setting('setting_editor_type'), 'Editorwahl bleibt');
    $text = static fn (string $html): string => (string) preg_replace('/ nonce="[^"]*"/', '', preg_match('#<div class="editorjs-block.*Schluss</p></div>#s', $html, $m) === 1 ? $m[0] : '');
    $factory = $text($site->request('/blog/alter-beitrag')['body']);
    T::check($factory !== '' && !str_contains($factory, 'cms-block-gap'), 'Werkseinstellung: keine Klasse');
    $save(['editor_block_gap' => 'tight']);
    $tight = $text($site->request('/blog/alter-beitrag')['body']);
    T::same(6, substr_count($tight, ' cms-block-gap--tight"'), 'jeder Block mit Klasse');
    T::same($factory, str_replace(' cms-block-gap--tight', '', $tight), 'sonst gleiche Ausgabe');
    $editor = $site->request('/admin/posts?action=edit', $admin)['body'];
    preg_match('/data-api-token="([^"]+)"/', $editor, $token);
    $preview = $site->request('/preview/live', $admin, ['csrf_token' => $token[1] ?? '', 'content_type' => 'post', 'title' => 'Vorschau', 'content' => $blocks]);
    T::same(6, substr_count($preview['body'], ' cms-block-gap--tight"'), 'Live-Vorschau: gleiche Klassen');
    $save(['editor_block_gap' => 'theme']);
    T::same($factory, $text($site->request('/blog/alter-beitrag')['body']), 'zurück auf „Vorgabe des Themes“');
    T::same([], array_values(array_filter((array) $stored())), 'Werkseinstellung leer gespeichert');
});

T::run('Abstand auch in Vorlagen, Spalten und Akkordeons; Ziel von Button und Link-Karte', static function () use ($site, $save, $pdo): void {
    $doc = static fn (array $blocks): string => (string) json_encode(['blocks' => $blocks], JSON_UNESCAPED_UNICODE);
    $alert = static fn (string $text): array => ['type' => 'alert', 'data' => ['type' => 'info', 'message' => $text]];
    $template = $pdo->prepare("INSERT INTO cms_reusable_blocks (title, content, status, created_at, updated_at) VALUES (?, ?, 'active', NOW(), NOW())");
    $template->execute(['Innen', $doc([$alert('v3'), $alert('v4')])]);
    $inner = (int) $pdo->lastInsertId();
    $template->execute(['Außen', $doc([$alert('v1'), $alert('v2'), ['type' => 'reusableBlock', 'data' => ['id' => $inner]]])]);
    $content = $doc([
        $alert('d1'),
        ['type' => 'reusableBlock', 'data' => ['id' => (int) $pdo->lastInsertId()]],
        ['type' => 'columns', 'data' => ['cols' => [['blocks' => [$alert('s1'), $alert('s2')]]]]],
        ['type' => 'accordion', 'data' => ['title' => 'Mehr', 'settings' => ['blockCount' => 2]]],
        $alert('a1'),
        $alert('a2'),
    ]);
    $links = $doc([
        ['type' => 'button', 'data' => ['url' => 'https://partner.example/b', 'text' => 'Alt']],
        ['type' => 'button', 'data' => ['url' => 'https://partner.example/s', 'text' => 'Neu', 'rel' => 'sponsored', 'target' => '_self']],
        ['type' => 'button', 'data' => ['url' => 'https://partner.example/x', 'text' => 'Fremd', 'target' => '"><b>']],
        ['type' => 'linkTool', 'data' => ['link' => 'https://partner.example/k', 'meta' => ['title' => 'Alt']]],
        ['type' => 'linkTool', 'data' => ['link' => 'https://partner.example/t', 'meta' => ['title' => 'Neu'], 'target' => '_self']],
    ]);
    $pdo->prepare("INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id, published_at, created_at, updated_at) VALUES ('Ebenen', 'ebenen', ?, 'Kurz', 'published', 1, NOW() - INTERVAL 1 HOUR, NOW(), NOW())")->execute([$content]);
    $page = static fn (): string => preg_match('#<div class="editorjs-block.*a2</div></div></div></details></div>#s', $site->request('/blog/ebenen')['body'], $m) === 1 ? $m[0] : '';
    $plain = $page();
    foreach (['d1', 'v2', 'v4', 's2', 'a2'] as $text) {
        T::check(str_contains($plain, '>' . $text . '<'), 'ausgegeben: ' . $text);
    }
    T::check(!str_contains($plain, 'cms-block-gap'), 'Vorgabe des Themes: keine Klasse');
    $save(['editor_block_gap' => 'tight']);
    $tight = $page();
    $missing = [];
    $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>' . $tight . '</body>', LIBXML_NOERROR);
    foreach ($document->querySelectorAll('.editorjs-block, .cms-reusable-block') as $node) {
        if (!$node->classList->contains('cms-block-gap--tight')) {
            $missing[] = trim($node->textContent);
        }
    }
    T::same([], $missing === [] && $tight !== '' ? [] : ['fehlt', ...$missing], 'jeder Block mit Klasse, auch in verschachtelter Vorlage, Spalte und Akkordeon');
    T::same($plain, str_replace([' cms-block-gap--tight', ' class="cms-block-gap--tight"'], '', $tight), 'sonst gleiche Ausgabe');
    $save(['editor_block_gap' => 'theme']);

    // Button auf die eigene Website: früher beim Speichern verworfen, der Button fehlte ohne Hinweis.
    $urls = ['/kontakt', '/preise?a=1&b=2#plan', '#anmelden', '/', 'https://example.com/x', 'mailto:a@example.com', '//fremd.example/x', '/\\fremd.example', '\\\\fremd.example', 'javascript:alert(1)', '/a"onclick=x', "/a\tb", 'kontakt'];
    $code = 'require_once ABSPATH . "includes/functions.php"; require_once ABSPATH . "assets/autoload.php";'
        . ' $r = []; foreach (' . var_export($urls, true) . ' as $u) { $s = (new CMS\\Services\\EditorJs\\EditorJsSanitizer())->sanitize(json_encode(["blocks" => [["type" => "button", "data" => ["url" => $u, "text" => "Knopf"]]]]));'
        . ' $n = CMS\\Services\\EditorJs\\EditorJsContentNormalizer::normalize($s); $html = CMS\\Services\\EditorJsRenderer::getInstance()->render(["blocks" => [["type" => "button", "data" => ["url" => $u, "text" => "Knopf"]]]]);'
        . ' $r[] = [$n["blocks"][0]["data"]["url"] ?? "", preg_match("~href=\"([^\"]*)\"~", $html, $m) === 1 ? html_entity_decode($m[1]) : ""]; } echo "@@", json_encode($r);';
    $expected = array_map(static fn (string $url): array => [$url, $url], array_slice($urls, 0, 6));
    T::same([...$expected, ...array_fill(0, 7, ['', ''])], json_decode(explode('@@', $site->runPhp($code), 2)[1] ?? '', true), 'Button: eigene Wege bleiben, fremde ohne Schema und Skripte nicht');

    $code = 'require_once ABSPATH . "includes/functions.php"; require_once ABSPATH . "assets/autoload.php";'
        . ' $saved = CMS\\Services\\EditorJs\\EditorJsContentNormalizer::normalize((new CMS\\Services\\EditorJs\\EditorJsSanitizer())->sanitize(' . var_export($links, true) . '));'
        . ' echo "#", json_encode([$saved["blocks"], CMS\\Services\\EditorJsRenderer::getInstance()->render($saved)]);';
    [$saved, $html] = (array) json_decode(explode('#', $site->runPhp($code), 2)[1] ?? '', true) + [[], ''];
    T::same([null, '_self', null, null, '_self'], array_map(static fn (array $block): ?string => $block['data']['target'] ?? null, $saved), 'gespeichert wird nur _self');
    preg_match_all('#href="([^"]+)"([^>]*)>#', $html, $match, PREG_SET_ORDER);
    T::same([
        'https://partner.example/b' => ' target="_blank" rel="noopener noreferrer"',
        'https://partner.example/s' => ' target="_self" rel="sponsored"',
        'https://partner.example/x' => ' target="_blank" rel="noopener noreferrer"',
        'https://partner.example/k' => ' target="_blank" rel="noopener noreferrer"',
        'https://partner.example/t' => ' target="_self"',
    ], array_column($match, 2, 1), 'ohne Feld wie bisher in neuem Tab, mit _self im selben Tab');
});

T::run('Forum: ugc immer, nofollow nach Schalter, Gespeichertes bleibt', static function () use ($site, $save, $pdo): void {
    $code = <<<'PHP'
        require_once ABSPATH . 'includes/functions.php';
        require_once ABSPATH . 'assets/autoload.php';
        use CMS\Services\Community\Service\{ProfileService, RenderService};
        use CMS\Services\Community\Support\ContentRenderer;
        $render = RenderService::instance()->render('[Ziel](https://fremd.example/a) und [eigen](/kontakt)');
        $row = ['id' => 0, 'body' => 'x', 'body_html' => $render['html'], 'rendered_version' => ContentRenderer::VERSION];
        $shown = RenderService::instance()->presentRow(null, $row, 'de');
        CMS\Database::instance()->execute("INSERT INTO cms_community_user_stats (user_id, signature, signature_html, updated_at) VALUES (1, 'x', ?, NOW()) ON DUPLICATE KEY UPDATE signature_html = VALUES(signature_html)", [ProfileService::signatureHtml('https://fremd.example/s')]);
        echo '#', json_encode([$render['html'], $shown, ProfileService::instance()->signatures([1])[1] ?? '', CMS\Services\Content\UgcLinkPolicy::apply('<a href="/x" rel="nofollow">x</a>')]);
        PHP;
    $run = static fn (): array => (array) json_decode(explode('#', $site->runPhp($code), 2)[1] ?? '', true);
    $rel = static fn (string $html): array => preg_match('#fremd\.example/.".*?rel="([^"]*)"#', $html, $m) === 1 || preg_match('#<a rel="([^"]*)"#', $html, $m) === 1 ? array_values(array_intersect(['nofollow', 'ugc'], explode(' ', $m[1]))) : ['kein Link'];
    $on = $run();
    T::same([['nofollow', 'ugc'], ['nofollow', 'ugc'], ['nofollow', 'ugc']], array_map($rel, array_slice($on, 0, 3)), 'Vorgabe: nofollow und ugc', );
    $save([], ['editor_ugc_nofollow']);
    $off = $run();
    T::same([['nofollow', 'ugc'], ['ugc'], ['ugc']], array_map($rel, array_slice($off, 0, 3)), 'Schalter aus: gespeichert unverändert, ausgegeben nur ugc');
    T::same('<a href="/x" rel="nofollow">x</a>', $off[3] ?? '', 'Links ohne ugc unberührt');
    $save(['editor_ugc_nofollow' => '1']);
    T::same($on, $run(), 'Schalter an: wieder wie zuvor');
});

T::run('Gekennzeichnete Beiträge: Neuinstallation nur sponsored, ohne gespeicherten Wert wie bisher', static function () use ($site, $pdo, $setting): void {
    T::same('0', $setting('seo_sponsored_add_nofollow'), 'Neuinstallation: Schalter aus');
    $tokens = static fn (): string => trim($site->runPhp("echo implode(' ', CMS\\Services\\Content\\SponsoredLinkPolicy::addNofollow() ? ['sponsored', 'nofollow'] : ['sponsored']);"));
    T::same('sponsored', $tokens(), 'nur sponsored');
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'seo_sponsored_add_nofollow'");
    T::same('sponsored nofollow', $tokens(), 'bestehende Website ohne gespeicherten Wert: sponsored und nofollow');
});

T::run('Browser: Vorauswahl im Editor, Bestand unverändert', static function () use ($site, $postId, $save, $pdo, $blocks): void {
    $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
    $probe = $node !== '' ? trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) : '';
    if ($probe !== 'ok') {
        T::info('Browserteil übersprungen: node mit playwright nicht verfügbar');

        return;
    }
    $save([], [], 'reset_editor_defaults');
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD, (string) $postId, (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $lines, $code);
    $done = false;
    foreach ($lines as $line) {
        $result = json_decode($line, true);
        if (is_array($result) && isset($result['label'])) {
            T::check($result['ok'] === true, $result['label'], (string) ($result['detail'] ?? ''));
        } else {
            $done = $done || $line === 'fertig';
        }
    }
    T::check($code === 0 && $done, 'Ablauf vollständig', implode("\n", array_slice($lines, -8)));
    $after = json_decode((string) $pdo->query("SELECT content FROM cms_posts WHERE id = {$postId}")->fetchColumn(), true);
    $data = static fn (array $content): array => array_map(static fn (array $block): array => [$block['type'], $block['data']['text'] ?? '', $block['data']['rel'] ?? '', $block['data']['level'] ?? '', $block['data']['height'] ?? '', $block['data']['color'] ?? ''], $content['blocks'] ?? []);
    T::same($data((array) json_decode($blocks, true)), $data((array) $after), 'alter Beitrag nach Öffnen und Speichern mit neuen Vorgaben: Links, Beziehungen und Blöcke gleich');
});

$messages = array_filter(explode("\n", $site->logs()), static fn (string $line): bool => preg_match('/PHP (Warning|Notice|Deprecated|Fatal)|Uncaught/', $line) === 1);
T::check($messages === [], 'Keine PHP-Meldung', implode("\n", array_slice($messages, 0, 5)));

T::finish();
