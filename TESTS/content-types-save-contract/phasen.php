<?php
/**
 * Die vier Phasen einzeln (4.5.0): `clean()` und `prepare()` schreiben nichts, `apply()` lässt sich in einer äußeren Transaktion
 * zurückrollen und löst keinen Hook aus, `announce()` holt ihn nach. Ausgabe: JSON mit einer Zeile je Prüfung.
 */

declare(strict_types=1);

require_once ABSPATH . 'includes/functions.php';

use CMS\Auth;
use CMS\Database;
use CMS\Hooks;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationMirror;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\Knowledgebase\Service\EntryEditorService;

$_SESSION = [];
$db = Database::instance();
$pdo = $db->getPdo();
(new ReflectionProperty(Auth::class, 'currentUser'))->setValue(Auth::instance(), $pdo->query("SELECT id, username, email, display_name, role, status FROM cms_users WHERE username = 'admin'")->fetch(PDO::FETCH_OBJ));

$hooks = [];
foreach (['cms_after_content_entry_save', 'cms_after_translation_save', 'cms_knowledgebase_entry_saved'] as $hook) {
    Hooks::addAction($hook, static function () use ($hook, &$hooks): void {
        $hooks[] = $hook;
    }, 5);
}
/** Prüfsumme je Tabelle; Protokolle und Zwischenspeicher zählen mit. */
$state = static function () use ($pdo): array {
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

    return array_column($pdo->query('CHECKSUM TABLE `' . implode('`, `', $tables) . '`')->fetchAll(PDO::FETCH_NUM), 1, 0);
};
$changed = static fn (array $before): array => array_keys(array_diff_assoc($state(), $before));
$result = [];
$phases = static function (string $name, Closure $clean, Closure $prepare, Closure $apply, Closure $announce) use (&$result, &$hooks, $state, $changed, $pdo): void {
    $before = $state();
    $hooks = [];
    $change = $clean();
    $result[$name]['clean'] = [$change['error'], $changed($before)];
    $change = $prepare($change);
    $result[$name]['prepare'] = [$changed($before), $hooks];
    $pdo->beginTransaction();
    $apply($change);
    $result[$name]['Transaktion besteht noch'] = $pdo->inTransaction();
    $result[$name]['in der Transaktion geschrieben'] = $changed($before) !== [];
    $pdo->rollBack();
    $result[$name]['zurückgerollt'] = [$changed($before), $hooks];
    $pdo->beginTransaction();
    $change = $apply($change);
    $pdo->commit();
    $result[$name]['Hooks vor announce'] = $hooks;
    $announce($change);
    $result[$name]['Hooks nach announce'] = $hooks;
};
$doc = static fn (string $text): string => (string) json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => $text]]]]);

$types = ContentTypeRepository::getInstance();
$type = $types->byKey('phase');
(new ReflectionMethod(\CMS\Services\FeatureHooks\ContentTypeHooks::class, 'registerWorkflow'))->invoke(null, $type);
$entries = ContentEntryService::getInstance();
$id = (int) $entries->save($type, 0, ['title' => 'Alt', 'slug' => 'alt', 'content' => $doc('alt'), 'status' => 'published', 'published_date' => '2024-05-06'], 1)['id'];
$row = static fn (): ?array => ContentEntryRepository::getInstance()->find($type, $id);
$post = ['title' => 'Neu', 'slug' => 'neu', 'content' => $doc('neu'), 'status' => 'published', 'published_date' => '2024-05-06'];
$entry = static fn (string $name, ?array $existing, array $input) => $phases(
    $name,
    static fn (): array => $entries->clean($type, $existing, $input, 1),
    static fn (array $change): array => $entries->prepare($type, $change),
    static fn (array $change): array => $entries->apply($type, $change),
    static fn (array $change): ?string => $entries->announce($type, $change)
);
$entry('Eintrag ändern', $row(), $post);
$entry('Eintrag anlegen', null, ['title' => 'Weiterer', 'content' => $doc('x'), 'status' => 'draft']);
$draft = $entries->clean($type, $row(), ['title' => 'Arbeitsfassung', 'slug' => 'neu', 'status' => 'draft', 'published_date' => '2030-01-01', 'custom_fields_present' => '1', 'custom_fields' => ['pflicht' => '']], 0, true);
$result['Eintrag, nur Felder'] = [$draft['error'], $draft['values']['title'] ?? null, $draft['values']['status'] ?? null, $draft['values']['published_at'] ?? null, $draft['downgraded'] ?? null];
$result['Eintrag, Felder von clean'] = array_values(array_diff(array_keys($draft['values'] ?? []), array_keys(ContentEntryService::fields($type))));

$kb = EntryEditorService::getInstance();
$term = ['title' => 'Begriff', 'keyword' => 'Begriff', 'content' => $doc('Text'), 'is_active' => '1', 'expires_date' => '2031-01-01', 'expires_time' => '', 'review_due_date' => ''];
$kbId = (int) $kb->save($term)['id'];
$entryPhases = [static fn (array $change): array => $kb->prepare($change), static fn (array $change): array => $kb->apply($change), static fn (array $change) => $kb->announce($change)];
$phases('Begriff ändern', static fn (): array => $kb->clean(['entry_id' => $kbId, 'title' => 'Begriff 2', 'expires_date' => '2032-01-01'] + $term), ...$entryPhases);
$phases('Begriff anlegen', static fn (): array => $kb->clean(['title' => 'Zweiter'] + $term), ...$entryPhases);
$draft = $kb->clean(['entry_id' => $kbId, 'title' => 'Arbeitsfassung', 'is_active' => '0', 'expires_date' => '2020-01-01'] + $term, true);
$result['Begriff, nur Felder'] = [$draft['error'], $draft['values']['title'] ?? null, $draft['values']['is_active'] ?? null, $draft['dates']['expires_at'] ?? null];
$result['Begriff, Felder von clean'] = array_values(array_diff([...array_keys($draft['values'] ?? []), ...array_keys($draft['dates'] ?? [])], array_keys(EntryEditorService::fields())));

$pdo->prepare("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at, title_en, slug_en, content_en) VALUES ('Kräuter', 'kraeuter', ?, 'published', 1, '2024-01-01', 'Herbs', 'herbs', ?)")->execute([$doc('Tee'), $doc('Tea')]);
$postId = (int) $pdo->lastInsertId();
$editor = TranslationEditorService::getInstance();
$languagePhases = [static fn (array $change): array => $editor->prepare($change), static fn (array $change): array => $editor->apply($change), static fn (array $change) => $editor->announce($change)];
$french = ['title' => 'Thé', 'slug' => 'infusion', 'content' => $doc('Thé'), 'status' => 'published'];
$phases('Fassung anlegen', static fn (): array => $editor->clean('post', $postId, 'fr', $french, 1), ...$languagePhases);
$phases('Fassung ändern', static fn (): array => $editor->clean('post', $postId, 'fr', ['title' => 'Thé vert', 'slug' => 'infusion-verte'] + $french, 1), ...$languagePhases);
// Der Spiegel der englischen Spalten fehlt noch: clean() darf ihn nicht anlegen.
$phases('Englische SEO-Angaben', static fn (): array => $editor->clean('post', $postId, 'en', ['meta' => ['meta_title' => 'Tea']], 1), ...$languagePhases);
$draft = $editor->clean('post', $postId, 'fr', ['title' => 'Brouillon', 'slug' => 'infusion-verte', 'content' => '', 'status' => 'draft'], 0, 'edit', null, true);
$result['Fassung, nur Felder'] = [$draft['error'], $draft['values']['title'] ?? null, $draft['values']['status'] ?? null];
$result['Fassung, Felder von clean'] = array_values(array_diff(array_keys($draft['values'] ?? []), array_keys(TranslationEditorService::fields('post', 'fr'))));

echo "\n===\n" . json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
