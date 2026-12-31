<?php
/**
 * Fachglossar und XLIFF-Austausch (4.4.2, V50-44).
 *
 * Teil 1 (immer): Begriffe erkennen und sperren, XLIFF schreiben, lesen und Formatmarken zurücksetzen, abgelehnte Dateien.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation (`lib/LiveSite`): Glossar pflegen, Übersetzungsdienst,
 * Hin- und Rückweg für alle Arten von Inhalten, Rechte, Schutz öffentlicher Texte.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/translation-exchange/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Content\Translation\TranslationGlossary;
use CMS\Services\Content\Translation\XliffDocument;

T::$verbose = in_array('-v', $argv ?? [], true);

/** @return array{source: string, target: string, case: bool, note: string} */
function txRule(string $source, string $target, bool $case = false): array
{
    return ['source' => $source, 'target' => $target, 'case' => $case, 'note' => ''];
}

/** Übersetzung einsetzen: Zieltexte als Kopie der Quelle, jedes Wort durch `$callback` geändert. */
function txTranslate(string $xml, callable $callback, ?callable $skip = null): string
{
    $dom = new DOMDocument();
    $dom->loadXML($xml);
    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('x', XliffDocument::NAMESPACE);
    foreach ($xpath->query('//x:trans-unit') as $unit) {
        foreach (iterator_to_array($xpath->query('x:target', $unit)) as $old) {
            $unit->removeChild($old);
        }
        $source = $xpath->query('x:source', $unit)->item(0);
        if ($skip !== null && $skip($source->textContent)) {
            continue;
        }
        $target = $dom->createElementNS(XliffDocument::NAMESPACE, 'target');
        foreach ($source->childNodes as $child) {
            $target->appendChild($child instanceof DOMText ? $dom->createTextNode($callback($child->data)) : $child->cloneNode(true));
        }
        $unit->insertBefore($target, $source->nextSibling);
    }

    return (string) $dom->saveXML();
}

T::run('Begriffe erkennen', static function (): void {
    $mark = static fn (string $html, array $rules): string => TranslationGlossary::replace($html, $rules, static fn (string $target): string => '[' . $target . ']');
    $rules = [txRule('Mandant', 'tenant'), txRule('365CMS', '365CMS'), txRule('R&D', 'R&D'), txRule('IT', 'IT', true), txRule('Bedingter Zugriff', 'Conditional Access')];
    T::same('Der [tenant] und der [tenant].', $mark('Der Mandant und der mandant.', $rules), 'Groß- und Kleinschreibung egal');
    T::same('Mandanten, Mandantin, Untermandant', $mark('Mandanten, Mandantin, Untermandant', $rules), 'nur ganze Wörter');
    T::same('[365CMS]-Modul, [IT]? it?', $mark('365CMS-Modul, IT? it?', $rules), 'Bindestrich trennt, genaue Schreibweise');
    T::same('[R&amp;D] &amp; mehr', $mark('R&amp;D &amp; mehr', $rules), 'Sonderzeichen');
    T::same('<a href="/mandant" title="Mandant">[tenant]</a>', $mark('<a href="/mandant" title="Mandant">Mandant</a>', $rules), 'nicht in Tags');
    T::same('<span translate="no" data-cms-code="0">Mandant</span> [tenant]', $mark('<span translate="no" data-cms-code="0">Mandant</span> Mandant', $rules), 'nicht in gesperrten Stellen');
    T::same('[Conditional Access]', $mark("Bedingter\nZugriff", $rules), 'Zeilenumbruch im Begriff');
    T::same('[Zugriffsregel kurz]', $mark('Zugriff Regel', [txRule('Zugriff Regel', 'Zugriffsregel kurz'), txRule('Zugriff', 'access')]), 'längster Begriff zuerst');
    T::same('[&lt;b&gt;]', $mark('Fett', [txRule('Fett', '<b>')]), 'Ziel wird maskiert');
    $many = array_map(static fn (int $i): array => txRule('Begriff' . $i, 'term' . $i), range(1, 1000));
    $start = microtime(true);
    for ($i = 0; $i < 500; $i++) {
        $mark('Ein Absatz mit Begriff' . $i . ' und etwas mehr Text.', $many);
    }
    T::check(microtime(true) - $start < 2.0, '1.000 Begriffe in 500 Absätzen unter 2 s', sprintf('%.2f s', microtime(true) - $start));
});

T::run('Übersetzungsdienst: gesperrte Begriffe', static function (): void {
    $class = new ReflectionClass(CMS\Services\Content\Translation\MachineTranslationService::class);
    $codes = [];
    $safe = $class->getMethod('protect')->invokeArgs(null, ['Mandant in <code>Mandant</code>', &$codes]);
    $sent = $class->getMethod('protectTerms')->invokeArgs(null, [$safe, [txRule('Mandant', 'tenant')], &$codes]);
    T::same('<span translate="no" class="notranslate" data-cms-code="1">tenant</span> in <span translate="no" class="notranslate" data-cms-code="0">Mandant</span>', $sent, 'Ziel gesperrt, Code unberührt');
    T::same('The tenant in <code>Mandant</code>', $class->getMethod('restore')->invoke(null, 'The <span translate="no" class="notranslate" data-cms-code="1">Tenants</span> in <span class="notranslate" data-cms-code="0">x</span>', $codes), 'Änderungen des Anbieters verworfen');
});

T::run('KI-Auftrag', static function (): void {
    $provider = (new ReflectionClass(CMS\Services\AI\Providers\OllamaAiProvider::class))->newInstanceWithoutConstructor();
    $prompt = new ReflectionMethod(CMS\Services\AI\Providers\AbstractPromptingAiProvider::class, 'buildTranslationPrompt');
    $rules = [txRule('Mandant', 'tenant'), txRule('Rolle', 'role')];
    $system = $prompt->invoke($provider, ['Der <b>Mandant</b> hat Rollen.'], ['glossary' => $rules])['system'];
    T::check(str_contains($system, '{"Mandant":"tenant"}') && strpos($system, 'GLOSSARY') < strpos($system, 'MANDATORY_SECURITY_RULES'), 'nur vorkommende Begriffe, vor den Sicherheitsregeln');
    T::check(!str_contains($prompt->invoke($provider, ['Nichts'], ['glossary' => $rules])['system'], 'GLOSSARY'), 'ohne Treffer kein Abschnitt');
});

T::run('XLIFF: Hin- und Rückweg', static function (): void {
    $texts = [
        'Ein <b>fetter <i>Text</i></b> mit <a href="/x?a=1&amp;b=2">Link</a><br>und &amp; Zeichen.',
        'Code <code>rm -rf &lt;x&gt;</code> bleibt <!-- Hinweis --> <script>alert(1)</script>.',
        'Offen <b>ohne Ende und </i> ohne Anfang',
        "Umbruch\r\nund \u{1F600} Smiley",
    ];
    $units = array_map(static fn (string $text): array => ['id' => XliffDocument::unitId($text, true), 'name' => 'Text', 'source' => $text, 'html' => true, 'target' => '', 'state' => 'translated', 'note' => ''], $texts);
    $plain = "Nur <Text> & \x07Zeichen";
    $units[] = ['id' => XliffDocument::unitId($plain, false), 'name' => 'Titel', 'source' => $plain, 'html' => false, 'target' => 'Only <text>', 'state' => 'translated', 'note' => 'Glossar: a = b'];
    $xml = XliffDocument::write([['original' => '365cms:post:1', 'title' => 'Ä & <b>', 'units' => $units]], 'de', 'pt-BR', '365CMS');
    $check = new DOMDocument();
    T::check($check->loadXML($xml) && $check->documentElement->namespaceURI === XliffDocument::NAMESPACE, 'gültiges XML im Namensraum von XLIFF 1.2');
    T::check(str_contains($xml, '<bpt id="1">&lt;b&gt;</bpt>') && str_contains($xml, '<ept id="1">&lt;/b&gt;</ept>'), 'Tags als Formatmarken mit gleicher Nummer');
    $file = XliffDocument::read(txTranslate($xml, strtoupper(...)), 5, 50)[0];
    T::same(['365cms:post:1', 'pt-br', 5], [$file['original'], $file['locale'], count($file['targets'])], 'Kopf der Datei');
    $expected = ['EIN <b>FETTER <i>TEXT</i></b> MIT <a href="/x?a=1&amp;b=2">LINK</a><br>UND &amp; ZEICHEN.', 'CODE <code>rm -rf &lt;x&gt;</code> BLEIBT <!-- Hinweis --> <script>alert(1)</script>.', 'OFFEN <b>OHNE ENDE UND </i> OHNE ANFANG'];
    foreach ($expected as $i => $text) {
        T::same($text, XliffDocument::render($texts[$i], true, $file['targets'][$units[$i]['id']]), 'Text ' . ($i + 1));
    }
    T::same('NUR <TEXT> & ZEICHEN', XliffDocument::render($plain, false, $file['targets'][$units[4]['id']]), 'reiner Text ohne Steuerzeichen');
});

T::run('XLIFF: Formatmarken', static function (): void {
    $source = '<b>a</b> und <i>b</i>';
    $render = static function (string $target) use ($source): ?string {
        $xml = '<xliff version="1.2" xmlns="' . XliffDocument::NAMESPACE . '"><file original="x" target-language="fr"><body><trans-unit id="u"><target>' . $target . '</target></trans-unit></body></file></xliff>';

        return XliffDocument::render($source, true, XliffDocument::read($xml, 1, 1)[0]['targets']['u']);
    };
    $b = '<bpt id="1">x</bpt>%s<ept id="1">x</ept>';
    $i = '<bpt id="2">x</bpt>%s<ept id="2">x</ept>';
    T::same('<i>B</i> et <b>A</b>', $render(sprintf($i, 'B') . ' et ' . sprintf($b, 'A')), 'Reihenfolge darf wechseln, Inhalt der Marken zählt nicht');
    T::same('<b><i>x</i></b>', $render('<mrk mtype="seg">' . sprintf($b, sprintf($i, 'x')) . '</mrk>'), 'Segmente (mrk) und Verschachtelung');
    T::same('<b>&lt;script&gt;</b><i></i>', $render(sprintf($b, '&lt;script&gt;') . sprintf($i, '')), 'Markup aus der Datei wird Text');
    foreach (['fehlt' => 'a' . sprintf($i, 'b'), 'doppelt' => sprintf($b, 'a') . sprintf($b, 'a') . sprintf($i, 'b'), 'fremd' => sprintf($b, 'a') . sprintf($i, 'b') . '<ph id="9">&lt;img&gt;</ph>',
        'überkreuz' => '<bpt id="1"/><bpt id="2"/>a<ept id="1"/><ept id="2"/>', 'vertauscht' => '<ept id="1"/>a<bpt id="1"/>' . sprintf($i, 'b')] as $name => $target) {
        T::same(null, $render($target), 'abgelehnt: ' . $name);
    }
});

T::run('XLIFF: abgelehnte Dateien', static function (): void {
    $error = static function (string $xml, int $files = 1, int $units = 1): string {
        try {
            XliffDocument::read($xml, $files, $units);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return '';
    };
    $file = '<file original="x" target-language="fr"><body><trans-unit id="a"/><trans-unit id="b"/></body></file>';
    foreach ([
        ['<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><xliff version="1.2">&e;</xliff>', 'DOCTYPE', 'externe Entität'],
        [mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE x []><xliff version="1.2"/>', 'UTF-16LE'), 'UTF-8', 'DOCTYPE in UTF-16'],
        ['<?xml version="1.0" encoding="UTF-7"?><xliff version="1.2"/>', 'UTF-8', 'andere Kodierung im Kopf'],
        ['<xliff version="1.2">', 'keine lesbare', 'abgeschnitten'],
        ['<html/>', 'keine lesbare', 'anderes XML'],
        ['<xliff version="2.0"/>', 'XLIFF 1.2', 'Version 2'],
        ['<xliff version="1.2"/>', 'keine Texte', 'leer'],
        ['<xliff version="1.2">' . $file . $file . '</xliff>', 'mehr als 1', 'zu viele Inhalte'],
        ['<xliff version="1.2">' . $file . '</xliff>', 'mehr als 1 Texte', 'zu viele Texte'],
    ] as [$xml, $needle, $name]) {
        T::check(str_contains($error($xml), $needle), $name, $error($xml));
    }
});

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish('translation-exchange');
}

$site = LiveSite::start('translationexchange');
$pdo = $site->pdo();
if (is_link($site->dir . '/plugins')) {
    unlink($site->dir . '/plugins');
}
$plugin = $site->dir . '/plugins/test-uebersetzer';
mkdir($plugin, 0777, true);
file_put_contents($plugin . '/test-uebersetzer.php', <<<'PHP'
<?php
/**
 * Plugin Name: Test-Übersetzer
 * Version: 1.0.0
 */
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }
\CMS\Hooks::addFilter('cms_translation_providers', static function (array $providers): array {
    $providers[] = new class implements \CMS\Services\Content\Translation\Provider\TranslationProviderInterface {
        public function slug(): string { return 'test'; }
        public function label(): string { return 'Testdienst'; }
        public function translate(array $texts, string $source, string $target, string $apiKey): array {
            file_put_contents(__DIR__ . '/calls.log', json_encode($texts, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
            return array_map(strtoupper(...), $texts);
        }
    };
    return $providers;
});
PHP);
$pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('active_plugins', '[\"test-uebersetzer\"]', 1)");
$site->createUser('chef', 'Chef-Passwort-123!', 'admin');
$chef = (string) $site->login('chef', 'Chef-Passwort-123!');
$temp = [];
$upload = static function (string $content, string $name) use (&$temp): CURLFile {
    $temp[] = $file = (string) tempnam(sys_get_temp_dir(), 'tx');
    file_put_contents($file, $content);

    return new CURLFile($file, 'application/octet-stream', $name);
};
$action = static function (array $post, ?string $jar = null) use ($site, $chef): string {
    $jar ??= $chef;
    $token = LiveSite::csrfToken($site->request('/admin/translations', $jar)['body'], 'action="/admin/translations"');
    $response = $site->request('/admin/translations', $jar, ['csrf_token' => $token] + $post);
    if ($response['location'] !== '') {
        $response = $site->request((string) preg_replace('#^https?://[^/]+#', '', $response['location']), $jar);
    }

    return html_entity_decode($response['body']);
};
$terms = static fn (): array => (array) json_decode((string) preg_replace('/^[^{\[]*/', '', (string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name LIKE '%glossary%'")->fetchColumn()), true);
$json = static fn (string ...$texts): string => (string) json_encode(['blocks' => array_map(static fn (string $text, int $i): array => ['id' => 'b' . $i, 'type' => 'paragraph', 'data' => ['text' => $text]], $texts, array_keys($texts))], JSON_UNESCAPED_UNICODE);
$insert = static function (string $table, array $values) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$row = static fn (string $type, int $id, string $locale): array => $pdo->query("SELECT * FROM cms_content_translations WHERE entity_type = '{$type}' AND entity_id = {$id} AND locale = '{$locale}'")->fetch(PDO::FETCH_ASSOC) ?: [];
$export = static fn (array $query, ?string $jar = null): array => $site->request('/admin/translations?' . http_build_query(['action' => 'xliff'] + $query), $jar ?? $chef);
$import = static fn (string $xml, array $post = [], ?string $jar = null): string => $action(['action' => 'import_xliff', 'xliff_file' => $upload($xml, 'rueck.xlf')] + $post, $jar);
$draft = static function (string $type, int $id, string $locale) use ($pdo): ?array {
    $row = $pdo->query("SELECT fields_json, source FROM cms_content_drafts WHERE entity_type = '{$type}' AND entity_id = {$id} AND locale = '{$locale}'")->fetch(PDO::FETCH_ASSOC);

    return $row !== false ? json_decode($row['fields_json'], true) + ['quelle' => $row['source']] : null;
};
$texts = static fn (string $content): array => array_map(static fn (array $block): string => (string) ($block['data']['text'] ?? ''), json_decode($content, true)['blocks'] ?? []);
$action(['action' => 'save_locales', 'locales' => ['fr', 'pt-br']]);

T::run('Glossar pflegen', static function () use ($action, $terms, $site, $chef, $upload): void {
    $page = $action(['action' => 'save_glossary', 'term' => '', 'source' => ' Mandant ', 'note' => 'Microsoft 365', 'targets' => ['en' => 'tenant', 'fr' => 'locataire', 'xx' => 'x']]);
    T::check(str_contains($page, 'Begriff gespeichert.') && str_contains($page, 'locataire'), 'angelegt');
    $id = (string) array_key_first($terms());
    T::same(['source' => 'Mandant', 'case' => false, 'keep' => false, 'note' => 'Microsoft 365', 'targets' => ['en' => 'tenant', 'fr' => 'locataire']], $terms()[$id] ?? null, 'gespeichert, unbekannte Sprache nicht');
    $page = $action(['action' => 'save_glossary', 'term' => '', 'source' => 'mandant', 'targets' => ['en' => 'client']]);
    T::check(str_contains($page, 'gibt es schon') && str_contains($page, 'value="client"'), 'doppelt abgelehnt, Eingabe bleibt');
    T::check(str_contains($action(['action' => 'save_glossary', 'term' => '', 'source' => 'Rolle']), 'eine Übersetzung eintragen'), 'ohne Übersetzung abgelehnt');
    $action(['action' => 'save_glossary', 'term' => '', 'source' => '365CMS', 'keep' => '1', 'case' => '1']);
    $csv = $site->request('/admin/translations?action=glossary&export=csv', $chef)['body'];
    T::check(str_contains($csv, 'begriff;nicht_uebersetzen;schreibweise_beachten;hinweis;en;fr;pt-br') && str_contains($csv, '365CMS;ja;ja;') && str_contains($csv, 'Mandant;;;'), 'CSV-Ausgabe', $csv);
    $page = $action(['action' => 'import_glossary', 'glossary_csv' => $upload("begriff;en;pt-br;fr\nMandant;tenant;locatário;\nRolle;role;;\n", 'g.csv')]);
    T::check(str_contains($page, '1 neu, 1 geändert'), 'CSV eingelesen');
    T::same(['en' => 'tenant', 'fr' => 'locataire', 'pt-br' => 'locatário'], $terms()[$id]['targets'] ?? null, 'leere Zelle löscht nichts');
    T::same('Microsoft 365', $terms()[$id]['note'] ?? null, 'Hinweis bleibt');
    $before = $terms();
    T::check(str_contains($action(['action' => 'import_glossary', 'glossary_csv' => $upload("begriff;en\nNeu;new\nx;y\n", 'g.csv')]), 'Zeile 3'), 'Fehler mit Zeile');
    T::same($before, $terms(), 'bei Fehler nichts geändert');
    $role = (string) array_key_first(array_filter($terms(), static fn (array $term): bool => $term['source'] === 'Rolle'));
    $action(['action' => 'delete_glossary', 'term' => $role]);
    T::same(2, count($terms()), 'gelöscht');
    T::check(str_contains($action(['action' => 'delete_glossary', 'term' => 'weg']), 'gibt es nicht mehr'), 'unbekannter Begriff');
    $page = $site->request('/admin/translations?action=glossary&q=locataire', $chef)['body'];
    T::check(str_contains($page, '>Mandant<') && !str_contains($page, '>365CMS</span>'), 'Suche');
});

$post = $insert('posts', ['title' => 'Mandant einrichten', 'slug' => 'mandant', 'excerpt' => "Kurz\nzwei", 'status' => 'draft', 'author_id' => 1, 'meta_title' => 'SEO Titel', 'meta_description' => 'SEO Text',
    'content' => $json('Der <strong>Mandant</strong> in 365CMS', '12 : 34', 'Mit <a href="/ziel?a=1&amp;b=2">Link</a>', 'Mandant')]);

T::run('Übersetzungsdienst mit Glossar', static function () use ($action, $row, $post, $plugin, $texts): void {
    $action(['action' => 'save_service', 'provider' => 'test', 'keys' => ['test' => 'schluessel-123'], 'limit' => '100000', 'allow_external' => '1']);
    T::check(str_contains($action(['action' => 'translate', 'type' => 'post', 'id' => $post, 'locale' => 'fr']), 'Entwurf übersetzt'), 'übersetzt');
    $fr = $row('post', $post, 'fr');
    T::same(['locataire EINRICHTEN', ['DER <strong>locataire</strong> IN 365CMS', '12 : 34', 'MIT <a href="/ziel?a=1&amp;b=2">LINK</a>', 'locataire']], [$fr['title'] ?? '', array_map(static fn (string $t): string => str_ireplace(['<strong>', '</strong>', '<a href="/ziel?a=1&amp;b=2">', '</a>'], ['<strong>', '</strong>', '<a href="/ziel?a=1&amp;b=2">', '</a>'], $t), $texts((string) ($fr['content_json'] ?? '')))], 'Begriffe stehen fest');
    $sent = json_decode((string) file($plugin . '/calls.log')[0], true);
    T::check(!in_array('Mandant', $sent, true) && !in_array('<span translate="no" class="notranslate" data-cms-code="0">locataire</span>', $sent, true), 'Text nur aus dem Begriff wird nicht gesendet');
});

T::run('XLIFF: Entwurf in weiterer Sprache', static function () use ($action, $export, $import, $row, $post, $texts, $site, $chef): void {
    $file = $export(['type' => 'post', 'id' => $post, 'locale' => 'pt-br']);
    T::check($file['status'] === 200 && str_starts_with($file['body'], '<?xml'), 'Datei');
    T::check(str_contains($file['body'], 'target-language="pt-BR"') && str_contains($file['body'], 'Glossar: Mandant = locatário (Microsoft 365)') && str_contains($file['body'], 'SEO Text') && !str_contains($file['body'], '12 : 34'), 'Sprache, Glossar, SEO-Angaben, keine Zahlen');
    $page = $import(txTranslate($file['body'], static fn (string $text): string => mb_strtoupper($text)));
    T::check(str_contains($page, 'Eine Übersetzung übernommen.'), 'Meldung');
    $pt = $row('post', $post, 'pt-br');
    T::same(['MANDANT EINRICHTEN', 'draft', 'xliff', "KURZ\nZWEI"], [$pt['title'] ?? '', $pt['status'] ?? '', $pt['method'] ?? '', $pt['excerpt'] ?? ''], 'Entwurf');
    T::same(['DER <strong>MANDANT</strong> IN 365CMS', '12 : 34', 'MIT <a href="/ziel?a=1&amp;b=2">LINK</a>', 'MANDANT'], $texts((string) ($pt['content_json'] ?? '')), 'Blöcke');
    T::same(['meta_title' => 'SEO TITEL', 'meta_description' => 'SEO TEXT'], json_decode((string) ($pt['meta_json'] ?? ''), true), 'SEO-Angaben');
    $again = $export(['type' => 'post', 'id' => $post, 'locale' => 'pt-br'])['body'];
    T::check(str_contains($again, '<target state="translated">MANDANT EINRICHTEN</target>'), 'vorhandene Übersetzung steht in der nächsten Datei');
    $edit = html_entity_decode($site->request('/admin/translations?action=edit&type=post&id=' . $post . '&locale=fr', $chef)['body']);
    T::check(str_contains($edit, 'Fachbegriffe in diesem Text (2)') && str_contains($edit, 'action=xliff&type=post'), 'Editor zeigt Begriffe und Datei');
});

T::run('XLIFF: geänderte Quelle und kaputte Marken', static function () use ($pdo, $export, $import, $row, $post, $texts, $json): void {
    $file = $export(['type' => 'post', 'id' => $post, 'locale' => 'pt-br'])['body'];
    $pdo->prepare('UPDATE cms_posts SET content = ? WHERE id = ?')->execute([$json('Der <strong>Mandant</strong> in 365CMS', '12 : 34', 'Ganz neu', 'Mandant'), $post]);
    $xml = str_replace('<bpt id="1">&lt;strong&gt;</bpt>', '', txTranslate($file, static fn (string $text): string => 'Z' . $text));
    $page = $import($xml);
    T::check(str_contains($page, '1 Text ohne Übersetzung. 1 Text nicht übernommen, weil Formatmarken fehlen.'), 'Hinweise');
    T::same(['DER <strong>MANDANT</strong> IN 365CMS', 'ZMandant'], array_values(array_intersect_key($texts((string) ($row('post', $post, 'pt-br')['content_json'] ?? '')), [0 => 1, 3 => 1])), 'bisherige Übersetzung bleibt, Rest übernommen');
    $before = $row('post', $post, 'pt-br');
    T::check(str_contains($import(str_replace('365cms:post:' . $post, '365cms:post:999999', $file)), 'Diesen Inhalt gibt es nicht'), 'unbekannter Inhalt');
    T::check(str_contains($import(str_replace('365cms:post:', 'anders:', $file)), 'stammt nicht aus diesem CMS'), 'fremde Datei');
    T::check(str_contains($import(str_replace('target-language="pt-BR"', 'target-language="it-IT"', $file)), 'nicht eingeschaltet'), 'Sprache aus');
    T::check(str_contains($import('<!DOCTYPE x><xliff version="1.2"/>'), 'DOCTYPE'), 'DOCTYPE');
    T::same($before, $row('post', $post, 'pt-br'), 'nichts geändert');
});

T::run('XLIFF: öffentliche Fassungen', static function () use ($pdo, $export, $import, $row, $post, $draft): void {
    $pdo->exec("UPDATE cms_content_translations SET status = 'published', published_at = NOW() WHERE entity_type = 'post' AND entity_id = {$post} AND locale = 'pt-br'");
    $xml = txTranslate($export(['type' => 'post', 'id' => $post, 'locale' => 'pt-br'])['body'], static fn (string $text): string => 'P' . $text);
    $before = $row('post', $post, 'pt-br');
    T::check(str_contains($import($xml), 'Eine Übersetzung übernommen. Sie steht in der Arbeitsfassung. Besucher sehen weiter den bisherigen Text'), 'ohne Zustimmung in die Arbeitsfassung (4.5.0)');
    T::same($before, $row('post', $post, 'pt-br'), 'öffentlich unverändert');
    T::same(['PMandant einrichten', 'import', null], [$draft('post', $post, 'pt-br')['title'] ?? null, $draft('post', $post, 'pt-br')['quelle'] ?? null, $draft('post', $post, '')], 'eigene Fassung der Sprache, Quelle Import');
    T::check(str_contains($import(str_replace('>PMandant', '>QMandant', $xml), ['live' => '1']), 'Dazu gibt es eine Arbeitsfassung.'), 'Hinweis auf die wartende Fassung');
    T::same(['QMandant einrichten', 'published'], [$row('post', $post, 'pt-br')['title'], $row('post', $post, 'pt-br')['status']], 'mit Zustimmung ersetzt, bleibt veröffentlicht');
    T::check((int) $pdo->query("SELECT COUNT(*) FROM cms_content_translation_revisions WHERE entity_type = 'post' AND entity_id = {$post}")->fetchColumn() >= 2, 'Versionen gesichert');
});

$page = $insert('pages', ['title' => 'Über uns', 'slug' => 'ueber-uns', 'excerpt' => 'Kurz', 'content' => $json('Seite <b>eins</b>'), 'status' => 'published', 'author_id' => 1, 'published_at' => '2026-01-01 10:00:00']);
$type = $insert('content_types', ['slug' => 'referenzen', 'label' => 'Referenzen', 'settings_json' => '{}', 'route_prefix' => 'referenzen']);
$entry = $insert('content_entries', ['content_type_id' => $type, 'title' => 'Referenz eins', 'slug' => 'eins', 'excerpt' => 'Kurz gesagt', 'content' => $json('Eintrag <b>eins</b>'), 'status' => 'published', 'author_id' => 1, 'published_at' => '2026-01-01 10:00:17']);

T::run('XLIFF: Englisch in den Spalten', static function () use ($pdo, $export, $import, $row, $post, $page, $entry, $texts, $site, $draft): void {
    $column = static fn (string $table, int $id): array => $pdo->query("SELECT * FROM cms_{$table} WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
    $upper = static fn (string $xml): string => txTranslate($xml, static fn (string $text): string => 'E' . $text);
    $result = $import($upper($export(['type' => 'post', 'id' => $post, 'locale' => 'en'])['body']));
    T::check(str_contains($result, 'Eine Übersetzung übernommen.'), 'Beitrag im Entwurf ohne Zustimmung');
    $saved = $column('posts', $post);
    T::same(['EMandant einrichten', "EKurz\nzwei", 'draft', 'Mandant einrichten'], [$saved['title_en'], $saved['excerpt_en'], $saved['status'], $saved['title']], 'Beitrag');
    T::same('EDer <strong>EMandant</strong>E in 365CMS', $texts((string) $saved['content_en'])[0], 'Blöcke');
    T::same('ESEO Titel', json_decode((string) $row('post', $post, 'en')['meta_json'], true)['meta_title'] ?? null, 'SEO-Angaben');
    T::check((int) $pdo->query("SELECT COUNT(*) FROM cms_post_revisions WHERE post_id = {$post}")->fetchColumn() >= 1, 'Version des Beitrags');

    foreach (['page' => ['pages', $page], 'content_entry' => ['content_entries', $entry]] as $type => [$table, $id]) {
        $xml = $upper($export(['type' => $type, 'id' => $id, 'locale' => 'en'])['body']);
        $before = $column($table, $id);
        T::check(str_contains($import($xml), 'Sie steht in der Arbeitsfassung.') && $column($table, $id) === $before, $type . ': veröffentlicht, ohne Zustimmung in die Arbeitsfassung (4.5.0)');
        T::same(['E' . $before['title'], $before['title'], 'import'], [$draft($type, $id, '')['title_en'] ?? null, $draft($type, $id, '')['title'] ?? null, $draft($type, $id, '')['quelle'] ?? null], $type . ': englischer Text in der Fassung des Inhalts');
        T::check(str_contains($import($xml, ['live' => '1']), 'Eine Übersetzung übernommen.'), $type . ': übernommen');
        $after = $column($table, $id);
        T::same('E' . $before['title'], $after['title_en'], $type . ': Titel');
        T::check(str_contains((string) $after['content_en'], 'eins'), $type . ': Inhalt');
        $changed = array_keys(array_filter($after, static fn (mixed $value, string $name): bool => $value !== $before[$name], ARRAY_FILTER_USE_BOTH));
        T::same([], array_values(array_diff($changed, ['title_en', 'content_en', 'excerpt_en', 'updated_at'])), $type . ': sonst unverändert');
    }
    T::same(200, $site->request('/en/ueber-uns')['status'], 'englische Seite erreichbar');
    T::check(str_contains($site->request('/en/ueber-uns')['body'], 'EÜber uns'), 'und übersetzt');
});

T::run('XLIFF: unvollständige und ungeprüfte Übersetzungen', static function () use ($pdo, $export, $import, $page, $entry, $row, $json, $insert, $texts, $site, $chef): void {
    $status = static fn (string $type, int $id, string $locale): bool => $type === 'page' || $type === 'content_entry'
        ? $pdo->query("SELECT source_hash FROM cms_translation_sync WHERE content_type = '{$type}' AND content_id = {$id} AND locale = 'en'")->fetchColumn() === str_repeat('0', 40)
        : $row($type, $id, $locale)['source_version'] === str_repeat('0', 40);
    foreach (['page' => ['pages', $page], 'content_entry' => ['content_entries', $entry]] as $type => [$table, $id]) {
        $read = static fn (): array => $pdo->query("SELECT title_en, content_en, content FROM cms_{$table} WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $set = static fn (string $content) => $pdo->prepare("UPDATE cms_{$table} SET content = ? WHERE id = ?")->execute([$content, $id]);
        $old = $export(['type' => $type, 'id' => $id, 'locale' => 'en'])['body'];
        $german = $read()['content'];
        // Nach der Ausgabe kommt ein Absatz dazu: Nichts darf deutsch in die englische Fassung geraten.
        $set($json($texts($german)[0], 'Neuer deutscher Absatz'));
        $before = $read();
        T::check(str_contains($import(txTranslate($old, static fn (string $t): string => 'N' . $t), ['live' => '1']), 'wäre deutsch geblieben'), $type . ': Lücke abgelehnt');
        T::same($before, $read(), $type . ': unverändert');
        // Geänderter Satz, unbearbeitet zurück: bleibt veraltet.
        $set($json('Preis <b>zwanzig</b> Euro'));
        $file = $export(['type' => $type, 'id' => $id, 'locale' => 'en'])['body'];
        T::check(str_contains($file, 'needs-review-translation'), $type . ': alte Übersetzung gekennzeichnet');
        T::check(str_contains($import($file, ['live' => '1']), 'nur die bisherigen'), $type . ': unbearbeitete Datei abgelehnt');
        $one = str_replace('<target state="needs-review-translation">E', '<target state="translated">T', $file, $count);
        $one = (string) preg_replace('/<target state="translated">T(?!.*<target state="translated">T)/s', '<target state="needs-review-translation">E', $one);
        $answer = $import($one, ['live' => '1']);
        T::check($count >= 2 && str_contains($answer, 'zu prüfen') && str_contains($answer, 'bleibt „Veraltet“') && $status($type, $id, 'en'), $type . ': teilweise geprüft bleibt veraltet');
        $import(txTranslate($export(['type' => $type, 'id' => $id, 'locale' => 'en'])['body'], static fn (string $t): string => 'F' . $t), ['live' => '1']);
        T::check(!$status($type, $id, 'en') && $texts((string) $read()['content_en']) === ['FPreis <b>Fzwanzig</b>F Euro'], $type . ': vollständig ist aktuell');
    }
    // Neuer Entwurf mit Lücke: erlaubt, aber nicht aktuell.
    $new = $insert('posts', ['title' => 'Lücke', 'slug' => 'luecke', 'content' => $json('Erster Absatz', 'Zweiter Absatz'), 'status' => 'published', 'author_id' => 1, 'published_at' => '2026-01-01 10:00:00']);
    $file = $export(['type' => 'post', 'id' => $new, 'locale' => 'fr'])['body'];
    $answer = $import(txTranslate($file, static fn (string $t): string => 'F' . $t, static fn (string $t): bool => $t === 'Zweiter Absatz'));
    T::same([['FErster Absatz', 'Zweiter Absatz'], 'draft', true], [$texts((string) $row('post', $new, 'fr')['content_json']), $row('post', $new, 'fr')['status'], $status('post', $new, 'fr')], 'neuer Entwurf mit Lücke bleibt veraltet');
    T::check(str_contains($answer, '1 Text ohne Übersetzung.'), 'Lücke gemeldet');
    $pdo->exec("DELETE FROM cms_posts WHERE id = {$new}");
});

T::run('XLIFF: Downloads und Wissensdatenbank', static function () use ($insert, $export, $import, $row, $pdo): void {
    $category = $insert('downloads_items', ['title' => 'Werkzeug', 'slug' => 'werkzeug', 'summary' => 'Kurz', 'description' => (string) json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Lang']]]]), 'status' => 'published', 'created_by' => 1]);
    $kb = $insert('kb_entries', ['title' => 'Exchange', 'keyword' => 'Exchange', 'slug' => 'exchange', 'excerpt' => 'Kurz', 'tooltip_text' => 'Hinweistext', 'is_active' => 1, 'content' => (string) json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Allgemein']]]])]);
    foreach (['download' => $category, 'kb_entry' => $kb] as $type => $id) {
        $xml = txTranslate($export(['type' => $type, 'id' => $id, 'locale' => 'en'])['body'], static fn (string $text): string => 'E' . $text);
        T::check(str_contains($import($xml), 'Eine Übersetzung übernommen.'), $type . ' übernommen');
        T::same('draft', $row($type, $id, 'en')['status'] ?? null, $type . ' als Entwurf');
    }
    T::check(str_contains((string) $row('kb_entry', $kb, 'en')['meta_json'], 'EHinweistext') && str_contains((string) $row('kb_entry', $kb, 'en')['content_json'], 'EAllgemein'), 'Hinweistext und Bereiche');
});

T::run('Auswahl und Rechte', static function () use ($site, $export, $import, $insert, $json, $action, $terms, $row): void {
    $draft = $insert('posts', ['title' => 'Ohne Fassung', 'slug' => 'ohne-fassung', 'content' => $json('Text'), 'status' => 'draft', 'author_id' => 1]);
    $file = $export(['type' => 'post', 'locale' => 'fr', 'scope' => 'open'])['body'];
    T::check(str_contains($file, '365cms:post:' . $draft . '"') && substr_count($file, '<file ') === 2, 'fehlende und veraltete');
    T::same(1, substr_count($export(['type' => 'post', 'locale' => 'fr', 'scope' => 'all', 'q' => 'ohne'])['body'], '<file '), 'Titelfilter');
    T::check($export(['type' => 'post', 'locale' => 'it'])['location'] !== '', 'abgeschaltete Sprache: zurück zur Übersicht');

    $site->createUser('redaktion', 'Redaktion-Passwort-123!', 'editor');
    foreach (['access_admin', 'manage_translations', 'edit_all_posts'] as $capability) {
        $site->grant('editor', $capability, $capability !== 'edit_all_posts');
    }
    $jar = (string) $site->login('redaktion', 'Redaktion-Passwort-123!');
    $before = [$terms(), $row('post', $draft, 'fr')];
    T::check(!str_starts_with($export(['type' => 'post', 'id' => $draft, 'locale' => 'fr'], $jar)['body'], '<?xml'), 'ohne Recht am Beitrag keine Datei');
    $import(txTranslate($file, strtoupper(...)), ['live' => '1'], $jar);
    $site->grant('editor', 'manage_translations', false);
    $action(['action' => 'save_glossary', 'term' => '', 'source' => 'Fremd', 'keep' => '1'], (string) $site->login('redaktion', 'Redaktion-Passwort-123!'));
    T::same($before, [$terms(), $row('post', $draft, 'fr')], 'ohne Recht keine Änderung');
    $response = $site->request('/admin/translations', $jar, ['action' => 'delete_glossary', 'term' => (string) array_key_first($terms()), 'csrf_token' => 'falsch']);
    T::same($before[0], $terms(), 'ohne Token keine Änderung');
});

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE|\[ERROR\]|schluessel-123).*$/mi', $site->logs(), $lines);
T::same([], $lines[0], 'keine Fehler im Protokoll');
$site->stop();
array_map('unlink', array_filter($temp, 'is_file'));
T::finish('translation-exchange');
