<?php
/** Teil von content-save-contract: Feldlisten gegen die echten Formulare und die Phasen Prüfen, Vorbereiten, Schreiben, Bekanntgeben. Erwartet $site, $jar. */

declare(strict_types=1);

$id = static fn (string $tabelle, string $slug): int => (int) $pdo->query("SELECT id FROM cms_{$tabelle} WHERE slug = " . $pdo->quote($slug))->fetchColumn();
$inhalte = ['post' => ['posts', $id('posts', 'formular-beitrag')], 'page' => ['pages', $id('pages', 'formular-seite')]];
// Werte, die es in den Auswahllisten gibt: Für alles andere zeigte das Formular den ersten Eintrag statt des gespeicherten.
$pdo->exec("UPDATE cms_seo_meta SET sitemap_changefreq = 'weekly', schema_type = IF(content_type = 'post', 'BlogPosting', 'Organization') WHERE schema_type = 'FAQPage'");
$formulare = array_map(static fn (array $inhalt): array => vertrag_formularfelder($site->request("/admin/{$inhalt[0]}?action=edit&id={$inhalt[1]}", $jar)['body']), $inhalte);
$ausgabe = $site->runPhp('$inhalte = ' . var_export(array_map(static fn (array $inhalt): int => $inhalt[1], $inhalte), true) . '; require ' . var_export(__DIR__ . '/phasen-pruefung.php', true) . ';');
$phasen = json_decode(explode('@@', $ausgabe)[1] ?? '', true);

T::run('Phasen', static function () use ($phasen, $ausgabe): void {
    T::check(is_array($phasen), 'Phasenprüfung läuft durch', mb_substr($ausgabe, 0, 3000));
    foreach ($phasen['pruefungen'] ?? [] as [$ok, $text, $detail]) {
        T::check($ok, $text, $detail);
    }
});

T::run('Feldlisten', static function () use ($site, $jar, $inhalte, $phasen, $formulare): void {
    foreach ($inhalte as $art => [$bereich, $nummer]) {
        $namen = [];
        foreach (["&id={$nummer}", "&id={$nummer}&lang=en", ''] as $zusatz) {
            $html = $site->request("/admin/{$bereich}?action=edit{$zusatz}", $jar)['body'];
            $document = new DOMDocument();
            @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
            $xpath = new DOMXPath($document);
            $form = $xpath->query("//form[.//*[@name='editor_locale']]")->item(0);
            foreach ($form instanceof DOMElement ? $xpath->query(".//*[@name and not(@form)]|//*[@name and @form='{$form->getAttribute('id')}']", $form) : [] as $node) {
                $namen[explode('[', $node->getAttribute('name'))[0]] = true;
            }
        }
        $felder = $phasen['felder'][$art] ?? [];
        T::same([], array_values(array_diff(array_keys($namen), $felder, $phasen['steuerfelder'] ?? [])), "{$art}: jedes Formularfeld ist Inhaltsfeld oder Steuerfeld");
        T::same([], array_values(array_diff($felder, array_keys($namen))), "{$art}: jedes Inhaltsfeld steht im Formular");
        T::same([], array_values(array_intersect($felder, $phasen['steuerfelder'] ?? [])), "{$art}: kein Feld steht in beiden Listen");

        // Gleiche Werte wie das geöffnete Formular; leere Kästchen und Mehrfachauswahlen schickt der Browser nicht mit.
        $formular = array_intersect_key($formulare[$art], array_flip($felder));
        $zeile = $phasen['aktuell'][$art] ?? [];
        foreach ($felder as $feld) {
            $erwartet = $formular[$feld] ?? null;
            $wert = $zeile[$feld] ?? null;
            $gleich = $erwartet === null ? in_array($wert, ['', '0', 0, [], null], true)
                : (is_array($erwartet) ? array_filter($erwartet, static fn (mixed $eintrag): bool => $eintrag !== '') == (is_array($wert) ? $wert : []) : (string) $erwartet === (is_scalar($wert) ? (string) $wert : ''));
            T::check($gleich, "{$art}: {$feld} aus der Zeile wie im Formular", T::export($erwartet) . ' | ' . T::export($wert));
        }
    }
});

T::run('Mitglieder-Entwurf ohne lesbare SEO-Angaben', static function () use ($site, $pdo, $inhalte): void {
    $nummer = $inhalte['post'][1];
    $pdo->exec('RENAME TABLE cms_seo_meta TO cms_seo_meta_weg');
    try {
        $antwort = $site->runPhp('\CMS\Bootstrap::instance(); require_once ABSPATH . "admin/modules/posts/PostsModule.php";
            (new ReflectionProperty(CMS\Auth::class, "currentUser"))->setValue(CMS\Auth::instance(), CMS\Database::instance()->get_row("SELECT * FROM cms_users WHERE id = 1"));
            CMS\Services\SEOService::getInstance(); CMS\Database::instance()->execute("DROP TABLE IF EXISTS cms_seo_meta");
            echo "@@", json_encode((new PostsModule())->saveMemberDraft(["id" => ' . $nummer . ', "title" => "Ohne SEO", "slug" => "ohne-seo", "content" => "Text", "status" => "draft"], 1));');
        T::same(true, json_decode(explode('@@', $antwort)[1] ?? '', true)['success'] ?? null, 'Speichern gelingt, die Angaben bleiben stehen', mb_substr($antwort, 0, 1000));
        T::same('Ohne SEO', $pdo->query("SELECT title FROM cms_posts WHERE id = {$nummer}")->fetchColumn(), 'Text ist gespeichert');
    } finally {
        $pdo->exec('DROP TABLE IF EXISTS cms_seo_meta');
        $pdo->exec('RENAME TABLE cms_seo_meta_weg TO cms_seo_meta');
    }
});
