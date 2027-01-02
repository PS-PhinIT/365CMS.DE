<?php
/** Hilfen innerhalb der Installation (LiveSite::runPhp): Formulare wie aus dem Editor, mit dem angemeldeten Konto gespeichert. */

declare(strict_types=1);

use CMS\Database;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\EditLockService;
use CMS\Services\SEOService;

require_once dirname(__DIR__) . '/content-rights/helfer.php';
require_once ABSPATH . 'admin/modules/posts/PostsModule.php';
require_once ABSPATH . 'admin/modules/pages/PagesModule.php';

final class Felder
{
    public static function text(string $text): string
    {
        return (string) json_encode(['time' => 1, 'blocks' => [['id' => 'b5d253cc3b5b', 'type' => 'paragraph', 'data' => ['text' => $text]]], 'version' => '2.0'], JSON_UNESCAPED_UNICODE);
    }

    public static function modul(string $typ = 'post'): PostsModule|PagesModule
    {
        return $typ === 'post' ? new PostsModule() : new PagesModule();
    }

    /** Was der Browser für den gespeicherten Inhalt schickt. */
    public static function formular(int $id, array $werte = [], string $typ = 'post', string $sprache = 'de'): array
    {
        $felder = self::modul($typ)->currentFields($id) ?? [];
        $andere = $sprache === 'de' ? ['title_en', 'slug_en', 'content_en', 'excerpt_en'] : ['title', 'slug', 'content', 'excerpt'];
        $zeile = self::zeile($id, $typ);

        return array_replace(array_diff_key($felder, array_flip($andere)), ['id' => (string) $id, 'editor_locale' => $sprache, 'status' => $zeile['status'], SEOService::FORM_COMPLETE_FIELD => '1']
            + ($typ === 'post' ? ['publish_date' => '', 'publish_time' => ''] : []), $werte);
    }

    /** @return array<string, mixed> */
    public static function zeile(int $id, string $typ = 'post'): array
    {
        $tabelle = ['post' => 'posts', 'page' => 'pages'][$typ] ?? 'content_entries';

        return (array) Database::instance()->get_row("SELECT * FROM cms_{$tabelle} WHERE id = ?", [$id]);
    }

    public static function versionen(int $id, string $typ = 'post'): int
    {
        [$tabelle, $spalte] = ['post' => ['post_revisions', 'post_id'], 'page' => ['page_revisions', 'page_id']][$typ] ?? ['content_entry_revisions', 'entry_id'];

        return (int) Database::instance()->get_var("SELECT COUNT(*) FROM cms_{$tabelle} WHERE {$spalte} = ?", [$id]);
    }

    /** Arbeitsfassung als Feldwerte, null ohne Fassung. */
    public static function fassung(int $id, string $typ = 'post'): ?array
    {
        return ContentDraftService::getInstance()->find(new DraftKey($typ, $id))?->fields;
    }

    /** Stand des Editors, den jede Aktion mitschickt. */
    public static function stand(int $id, int $konto, string $typ = 'post'): array
    {
        $stand = (new DraftEditor())->state(new DraftKey($typ, $id), $konto);

        return ['draft_version' => $stand['version'], 'draft_read' => $stand['read'], 'draft_controls' => $stand['controls'], 'edit_base_version' => EditLockService::getInstance()->version($typ, $id), 'edit_session' => bin2hex(random_bytes(8))];
    }

    /** Zeitpunkt weit zurück, damit ein geändertes `updated_at` auffällt. */
    public static function alt(int $id, string $typ = 'post'): void
    {
        $tabelle = ['post' => 'posts', 'page' => 'pages'][$typ] ?? 'content_entries';
        Database::instance()->execute("UPDATE cms_{$tabelle} SET updated_at = '2026-01-01 10:00:00' WHERE id = ?", [$id]);
    }
}
