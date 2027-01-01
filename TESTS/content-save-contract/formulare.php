<?php
/** Teil von content-save-contract: Werte, die die Editoren zeigen – frisch geöffnet, nach abgelehntem Speichern und nach dem Sprachwechsel. */

declare(strict_types=1);

/** Felder eines Formulars wie im Browser; $marker ist der Name eines Felds, das nur in diesem Formular steht. @return array<string, mixed> */
function vertrag_formularfelder(string $html, string $marker = 'editor_locale'): array
{
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xpath = new DOMXPath($document);
    $form = $xpath->query("//form[.//*[@name='{$marker}']]")->item(0);
    if ($form === null) {
        return [];
    }
    $id = $form->getAttribute('id');
    $pairs = [];
    foreach ($xpath->query('.//input|.//select|.//textarea' . ($id !== '' ? "|//*[@form='{$id}']" : ''), $form) as $node) {
        $name = $node->getAttribute('name');
        $type = strtolower($node->getAttribute('type'));
        if ($name === '' || $node->hasAttribute('disabled') || in_array($type, ['submit', 'button', 'file'], true)
            || (in_array($type, ['checkbox', 'radio'], true) && !$node->hasAttribute('checked'))) {
            continue;
        }
        if ($node->nodeName === 'select') {
            $options = $xpath->query('.//option[@selected]', $node);
            $options = $options->length > 0 || $node->hasAttribute('multiple') ? $options : $xpath->query('(.//option)[1]', $node);
            foreach ($options as $option) {
                $pairs[] = rawurlencode($name) . '=' . rawurlencode($option->getAttribute('value'));
            }
            continue;
        }
        $pairs[] = rawurlencode($name) . '=' . rawurlencode($node->nodeName === 'textarea' ? $node->textContent : ($node->hasAttribute('value') ? $node->getAttribute('value') : 'on'));
    }
    parse_str(implode('&', $pairs), $fields);

    return $fields;
}

/** @return array<string, array<string, mixed>> Fall => sichtbare Feldwerte */
function vertrag_formulare(LiveSite $site, string $jar): array
{
    $pdo = $site->pdo();
    $text = static fn (string $inhalt): string => (string) json_encode(['time' => 1700000000000, 'blocks' => [['id' => 'block-01', 'type' => 'paragraph', 'data' => ['text' => $inhalt]]], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE);
    $anlegen = static function (string $tabelle, array $werte) use ($pdo): int {
        $pdo->prepare("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

        return (int) $pdo->lastInsertId();
    };
    $gemeinsam = ['title' => 'Formular', 'title_en' => 'Form', 'content' => $text('Deutsch'), 'content_en' => $text('English'), 'excerpt' => 'Auszug', 'featured_image' => '/uploads/bild.png', 'status' => 'published',
        'author_id' => 1, 'category_id' => 0, 'meta_title' => 'Metatitel', 'meta_description' => 'Metatext', 'published_at' => '2024-02-03 04:05:00', 'content_updated_at' => '2024-03-04 05:06:00',
        'planned_at' => '2099-01-02 03:04:00', 'expires_at' => '2099-02-03 04:05:00', 'review_due_at' => '2099-03-04 00:00:00', 'custom_fields_json' => '{"v":1,"fields":{"preis":4,"hinweis":"Bestand"}}'];
    $beitrag = $anlegen('posts', $gemeinsam + ['slug' => 'formular-beitrag', 'slug_en' => 'form-post', 'excerpt_en' => 'Excerpt', 'author_display_name' => 'Gast', 'author_display_url' => 'https://example.test/gast', 'post_template' => 'test',
        'post_meta_json' => '{"untertitel":"Unter","punkte":["a","b"],"_cms":{"sponsored":{"v":1,"enabled":true,"label":"werbung","sponsor_name":"Firma","sponsor_url":"https://example.test/f","disclosure":"Hinweis","set_by":1,"set_at":""}}}']);
    $seite = $anlegen('pages', $gemeinsam + ['slug' => 'formular-seite', 'slug_en' => 'form-page', 'hide_title' => 1, 'show_title_toc' => 1, 'page_template' => 'test', 'page_meta_json' => '{"untertitel":"Unter"}']);
    $pdo->prepare('INSERT INTO cms_post_tag_rel (post_id, tag_id) VALUES (?, (SELECT id FROM cms_post_tags WHERE slug = ?))')->execute([$beitrag, 'neu-eins']);
    foreach (['post' => $beitrag, 'page' => $seite] as $art => $id) {
        $anlegen('seo_meta', ['content_type' => $art, 'content_id' => $id, 'focus_keyphrase' => 'Fokus', 'canonical_url' => 'https://example.test/k', 'robots_index' => 0, 'robots_follow' => 1, 'og_title' => 'OG', 'twitter_card' => 'summary', 'schema_type' => 'FAQPage']);
    }

    $ergebnis = [];
    $merken = static function (string $name, string $html) use (&$ergebnis): array {
        $felder = vertrag_formularfelder($html);
        T::check($felder !== [], 'Formular gefunden: ' . $name);
        $ohne = preg_grep('/token|^edit_|_original$|^_action$/', array_keys($felder)) ?: [];
        $ergebnis[$name] = array_diff_key($felder, array_flip($ohne));
        ksort($ergebnis[$name]);

        return $felder;
    };
    foreach (['posts' => $beitrag, 'pages' => $seite] as $bereich => $id) {
        foreach (['de', 'en'] as $sprache) {
            $adresse = "/admin/{$bereich}?action=edit&id={$id}" . ($sprache === 'en' ? '&lang=en' : '');
            $felder = $merken("{$bereich}/{$sprache}/geöffnet", $site->request($adresse, $jar)['body']);
            $geaendert = [
                'title' => 'Eingabe <b>DE</b>', 'title_en' => 'Input EN', 'slug' => 'eingabe-de', 'slug_en' => 'input-en', 'content' => $text('Eingabe'), 'content_en' => $text('Input'), 'excerpt' => 'Eingabe', 'excerpt_en' => 'Input',
                'status' => 'draft', 'tags' => 'Halb, Fertig', 'meta_title' => 'Eingabe Meta', 'og_title' => 'Eingabe OG', 'robots_index' => '1', 'robots_follow' => '0', 'publish_date' => '2024-09-09', 'publish_time' => '', 'planned_date' => 'morgen',
                'content_updated_date' => '2024-10-10', 'content_updated_time' => '11:12', 'expires_date' => '2099-12-12', 'review_due_date' => '', 'treat_update_as_new' => '1', 'sponsor_url' => 'keine Adresse', 'sponsor_name' => 'Neu',
                'author_display_name' => 'Neu', 'custom_fields' => ['preis' => 'viel', 'hinweis' => 'Neu'], 'featured_image' => '', 'hide_title' => '0',
            ];
            unset($felder['show_title_toc']);
            $felder = array_intersect_key($geaendert, $felder + ['treat_update_as_new' => 1]) + $felder;
            $ziel = $sprache === 'de' ? 'en' : 'de';
            $felder = $merken("{$bereich}/{$sprache}/Sprachwechsel", $site->request($adresse, $jar, ['_action' => 'switch_locale:' . $ziel] + $felder)['body']) + ['_action' => 'save'];
            $merken("{$bereich}/{$ziel}/abgelehnt", $site->request($adresse, $jar, ['_action' => 'save'] + $felder)['body']);
        }
        $leer = $merken("{$bereich}/neu/geöffnet", $site->request("/admin/{$bereich}?action=edit", $jar)['body']);
        $merken("{$bereich}/neu/abgelehnt", $site->request("/admin/{$bereich}?action=edit", $jar, ['_action' => 'save', 'title' => 'Neu', 'slug' => 'neu-abgelehnt', 'content' => $text('Neu'), 'planned_date' => 'morgen'] + $leer)['body']);
    }

    return $ergebnis;
}
