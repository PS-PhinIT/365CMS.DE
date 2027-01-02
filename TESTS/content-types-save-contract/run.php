<?php
/**
 * Speichern eigener Einträge, der Wissensdatenbank und der Sprachfassungen (4.5.0): Prüfen, vorbereiten, schreiben und
 * bekanntgeben sind getrennt, damit die Arbeitsfassung dieselben Regeln nutzt.
 *
 * Braucht `CMS_TEST_DB_*`. Geprüft wird: Gleiche Eingaben ergeben Zeile für Zeile dasselbe wie in 4.4.6 (`erwartet-4.4.6.json`,
 * erzeugt mit dem Code von 4.4.6 und `--write`), das Prüfen schreibt nichts, das Schreiben läuft in einer äußeren Transaktion, und
 * die Feldlisten der Arbeitsfassung decken jedes Feld der Formulare ab.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/content-types-save-contract/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

const EXPECTED = __DIR__ . '/erwartet-4.4.6.json';
/** Bewusst anders seit 4.5.0: Eine abgelehnte Eingabe gleicht den Spiegel der englischen Spalten nicht mehr nebenbei an. */
const CHANGED = ['sprache/Englisch ohne Freigaberecht' => ['geaendert' => []], 'sprache/Englisch fehlt' => ['geaendert' => []],
    // Seit 4.5.1 (A45-0-Z2-05): Wer einen gelöschten Eintrag speichert, bekommt keine Erfolgsmeldung mehr.
    'kb/gibt es nicht' => ['antwort' => ['success' => false, 'error' => 'Knowledgebase-Eintrag nicht gefunden.'], 'hooks' => []]];

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish();
}
$site = LiveSite::start('typensave');
$pdo = $site->pdo();
// Verglichen wird mit 4.4.6, also der Stand nach einem Update: ohne die Freigabepflicht der Neuinstallationen (4.5.0).
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
$site->createUser('autorin', 'Autorin-Passwort-123!', 'author');
$site->grant('author', 'manage_translations');
$site->grant('author', 'posts.publish', false);
$pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('content_additional_locales', '[\"fr\",\"it\"]') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)");

T::run('Gleiche Eingaben, gleiche Zeilen wie in 4.4.6', static function () use ($site, $argv): void {
    $output = $site->runPhp('ini_set("display_errors", "1"); error_reporting(E_ALL); require ' . var_export(__DIR__ . '/szenarien.php', true) . ';');
    [$noise, $json] = explode("\n===\n", $output, 2) + [1 => ''];
    T::same('', trim($noise), 'keine Meldungen');
    if (in_array('--write', $argv, true)) {
        file_put_contents(EXPECTED, str_replace($site->base, '<website>', $json) . "\n");
    }
    $expected = (array) json_decode((string) file_get_contents(EXPECTED), true);
    // Seit 4.5.1 bleiben die Kennungen der Blöcke im Text (`block-ids`). Der Vergleich nimmt sie heraus: Alles andere ist wie in 4.4.6.
    $withoutIds = static fn (string $json): array => (array) json_decode((string) preg_replace('~\\\\*"id\\\\*":\\\\*"block-[0-9]+\\\\*",~', '', $json), true);
    $actual = (array) json_decode(str_replace($site->base, '<website>', $json), true);
    T::check(str_contains((string) ($actual['eintrag/neu']['zeilen'][1]['content'] ?? ''), '"id":"block-0001"'), 'Kennungen der Blöcke gespeichert');
    $actual = $withoutIds(str_replace($site->base, '<website>', $json));
    $expected = $withoutIds((string) file_get_contents(EXPECTED));
    T::check(count($expected) > 60, 'Vergleichsstand vorhanden');
    T::same(array_keys($expected), array_keys($actual), 'alle Fälle gelaufen');
    foreach ($expected as $case => $result) {
        foreach ($result as $part => $value) {
            T::same(CHANGED[$case][$part] ?? $value, $actual[$case][$part] ?? null, $case . ': ' . $part);
        }
    }
});

$scenario = static function (string $file) use ($site): array {
    [$noise, $json] = explode("\n===\n", $site->runPhp('ini_set("display_errors", "1"); error_reporting(E_ALL); require ' . var_export(__DIR__ . '/' . $file, true) . ';'), 2) + [1 => ''];
    T::same('', trim($noise), 'keine Meldungen');

    return (array) json_decode($json, true);
};
$types = "CMS\\Services\\Content\\Types\\ContentTypeRepository::getInstance()";
$site->runPhp("require_once ABSPATH . 'includes/functions.php'; {$types}->save(0, ['label' => 'Phasen', 'singular' => 'Phase', 'key' => 'phase', 'route_prefix' => 'phasen', 'content' => '1', 'excerpt' => '1', 'image' => '1', 'archive' => '1', 'is_active' => '1']);");
$pdo->exec("INSERT INTO cms_custom_field_groups (name, slug, target_types_json, is_active) VALUES ('Phasen', 'phasen', '[\"phase\"]', 1)");
$pdo->exec('INSERT INTO cms_custom_fields (group_id, name, field_key, type, rules_json) VALUES (' . (int) $pdo->lastInsertId() . ", 'Pflicht', 'pflicht', 'text', '{\"required\":true}')");

T::run('Phasen: prüfen ohne Schreibzugriff, schreiben in einer äußeren Transaktion', static function () use ($scenario): void {
    $result = $scenario('phasen.php');
    foreach (['Eintrag ändern' => 'cms_after_content_entry_save', 'Eintrag anlegen' => 'cms_after_content_entry_save', 'Begriff ändern' => 'cms_knowledgebase_entry_saved',
        'Begriff anlegen' => 'cms_knowledgebase_entry_saved', 'Fassung anlegen' => 'cms_after_translation_save', 'Fassung ändern' => 'cms_after_translation_save',
        'Englische SEO-Angaben' => 'cms_after_translation_save'] as $case => $hook) {
        T::same([
            'clean' => [null, []], 'prepare' => [[], []], 'Transaktion besteht noch' => true, 'in der Transaktion geschrieben' => true,
            'zurückgerollt' => [[], []], 'Hooks vor announce' => [], 'Hooks nach announce' => [$hook],
        ], $result[$case] ?? null, $case);
    }
    T::same([null, 'Arbeitsfassung', 'published', '2024-05-06 00:00:00', false], $result['Eintrag, nur Felder'] ?? null, 'Arbeitsfassung eines Eintrags: Status und Termin bleiben, ein leeres Pflichtfeld stört noch nicht');
    T::same(['status', 'published_at'], $result['Eintrag, Felder von clean'] ?? null, 'Eintrag: Werte außerhalb der Feldliste');
    T::same([null, 'Arbeitsfassung', 1, '2020-01-01 00:00:00'], $result['Begriff, nur Felder'] ?? null, 'Arbeitsfassung eines Begriffs: „Aktiv“ bleibt');
    T::same(['is_active'], $result['Begriff, Felder von clean'] ?? null, 'Begriff: Werte außerhalb der Feldliste');
    T::same([null, 'Brouillon', 'published'], $result['Fassung, nur Felder'] ?? null, 'Arbeitsfassung einer Sprachfassung: Status bleibt, leerer Inhalt stört noch nicht');
    T::same(['scope_id', 'status', 'source_locale', 'source_version', 'method', 'updated_by'], $result['Fassung, Felder von clean'] ?? null, 'Sprachfassung: Werte außerhalb der Feldliste');
});

T::run('Feldlisten der Arbeitsfassung gegen die Formulare', static function () use ($site, $pdo): void {
    $jar = $site->login('admin', LiveSite::ADMIN_PASSWORD);
    $names = static function (string $url, string $marker) use ($site, $jar): array {
        $document = Dom\HTMLDocument::createFromString($site->request($url, $jar)['body'], LIBXML_NOERROR);
        foreach ($document->querySelectorAll('form') as $form) {
            $found = [];
            foreach ($form->querySelectorAll('[name]') as $field) {
                $found[(string) preg_replace('/\[.*$/', '', (string) $field->getAttribute('name'))] = true;
            }
            // Felder außerhalb des Formulars hängen über das Attribut `form` daran.
            foreach ($form->id !== '' ? $document->querySelectorAll('[form="' . $form->id . '"][name]') : [] as $field) {
                $found[(string) preg_replace('/\[.*$/', '', (string) $field->getAttribute('name'))] = true;
            }
            if (isset($found[$marker])) {
                ksort($found);

                return array_keys($found);
            }
        }

        return [];
    };
    $value = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
    $covers = static function (string $label, array $form, array $fields, array $formNames, array $other): void {
        $expected = array_merge(...array_values(array_map(static fn (string $field): array => (array) ($formNames[$field] ?? $field), array_keys($fields))));
        T::check($form !== [], $label . ': Formular gefunden');
        T::same([], array_values(array_diff($expected, $form)), $label . ': jedes Feld der Liste steht im Formular');
        T::same([], array_values(array_diff($form, $expected, $other)), $label . ': jedes Formularfeld ist eingeordnet');
        T::same([], array_values(array_diff($fields, ['de', 'en', 'shared'])), $label . ': nur bekannte Gruppen');
    };
    $meta = ['csrf_token', 'action', 'edit_base_version', 'edit_overwrite', 'edit_session'];
    $site->runPhp("require_once ABSPATH . 'includes/functions.php'; {$GLOBALS['types']}->save(0, ['label' => 'Schmal', 'key' => 'schmal', 'route_prefix' => 'schmal', 'is_active' => '1']);");
    $lists = (array) json_decode($site->runPhp("require_once ABSPATH . 'includes/functions.php'; \$t = {$GLOBALS['types']}; echo json_encode([
        'phase' => CMS\\Services\\Content\\Types\\ContentEntryService::fields(\$t->byKey('phase')), 'schmal' => CMS\\Services\\Content\\Types\\ContentEntryService::fields(\$t->byKey('schmal')),
        'kb' => CMS\\Services\\Knowledgebase\\Service\\EntryEditorService::fields(),
        'fr' => CMS\\Services\\Content\\Translation\\TranslationEditorService::fields('post', 'fr'), 'en' => CMS\\Services\\Content\\Translation\\TranslationEditorService::fields('post', 'en')]);"), true);

    // Arbeitsfassung (4.5.0): gelesener Stand, Ziel und je Editor-Text, ob ihn jemand bearbeitet hat
    $draftMeta = static fn (array $texts): array => ['_action', 'save_target', 'draft_version', 'draft_read', 'draft_controls', 'draft_workflow', 'draft_comment', ...array_merge(...array_map(static fn (string $text): array => [$text . '_original', $text . '_untouched'], $texts))];
    $custom = ['custom_fields_json' => ['custom_fields', 'custom_fields_present']];
    $entryMeta = [...$meta, 'type', 'id', 'status', 'published_date', 'published_time', 'featured_image_temp_path', 'workflow_comment', 'workflow_action', 'publish_intent', 'accessibility_token'];
    $covers('Eintrag', $names('/admin/content-entries?type=phase&action=edit&id=' . $value("SELECT MAX(e.id) FROM cms_content_entries e JOIN cms_content_types t ON t.id = e.content_type_id WHERE t.slug = 'phase'"), 'title'), $lists['phase'], $custom, [...$entryMeta, ...$draftMeta(['content', 'content_en'])]);
    T::same(['title', 'slug', 'title_en', 'slug_en', 'custom_fields_json'], array_keys($lists['schmal']), 'abgeschaltete Bereiche fehlen in der Liste');
    $covers('Eintrag ohne Bereiche', $names('/admin/content-entries?type=schmal&action=edit', 'title'), array_diff_key($lists['schmal'], ['custom_fields_json' => 1]), [], $entryMeta);
    $covers(
        'Wissensdatenbank',
        $names('/admin/knowledgebase?section=edit&id=' . $value('SELECT MAX(id) FROM cms_kb_entries'), 'keyword'),
        $lists['kb'],
        $custom + ['expires_at' => ['expires_date', 'expires_time'], 'review_due_at' => ['review_due_date']],
        [...$meta, 'entry_id', 'is_active', 'review_done', ...$draftMeta(array_values(array_filter(array_keys($lists['kb']), static fn (string $field): bool => str_starts_with($field, 'content'))))]
    );
    $post = $value("SELECT id FROM cms_posts WHERE slug = 'kraeuter'");
    $languageMeta = [...$meta, 'type', 'id', 'locale', 'status'];
    // Mit Arbeitsfassung (4.5.0): Stand, Einstellungen und Ziel; kein Feld der Fassung selbst
    $draftMeta = ['_action', 'save_target', 'draft_version', 'draft_read', 'draft_controls', 'draft_workflow', 'draft_comment', 'content_original', 'content_untouched'];
    $covers('Sprachfassung', $names("/admin/translations?action=edit&type=post&id={$post}&locale=fr", 'title'), $lists['fr'], [], [...$languageMeta, ...$draftMeta]);
    $covers('Englische SEO-Angaben', $names("/admin/translations?action=edit&type=post&id={$post}&locale=en", 'meta'), $lists['en'], [], $languageMeta);
});
$site->stop();
T::finish();
