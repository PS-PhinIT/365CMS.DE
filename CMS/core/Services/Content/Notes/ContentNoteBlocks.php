<?php
/**
 * Blöcke der obersten Ebene, an denen Notizen hängen (4.5.1): Text eines Inhalts lesen, Blöcke benennen und wiederfinden.
 *
 * Maßgeblich ist der Stand, den der Editor zeigt: die Arbeitsfassung, sonst der gespeicherte Text. Inhalte im HTML-Format haben keine
 * Blöcke; ihre Notizen gelten für den ganzen Inhalt.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Notes;

use CMS\Database;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftRepository;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Translation\EditorJsTextMap;
use CMS\Services\Content\Translation\EnglishTextReader;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\EditorJs\EditorJsBlockIdentity;
use CMS\Services\PostRevisionService;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentNoteBlocks
{
    private const TABLES = ['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries'];

    private function __construct()
    {
    }

    /**
     * Blöcke eines gespeicherten Textes, jeder mit Kennung; null bei HTML.
     *
     * @param bool $complete false: Blöcke aus älteren Versionen bleiben ohne Kennung
     * @return list<array<string, mixed>>|null
     */
    public static function fromText(string $content, bool $complete = true): ?array
    {
        if (trim($content) === '') {
            return [];
        }
        $document = json_decode($content, true);
        if (!is_array($document) || !is_array($document['blocks'] ?? null)) {
            return null;
        }

        return array_values(array_filter(EditorJsBlockIdentity::ensureUnique($document['blocks'], $complete), is_array(...)));
    }

    /**
     * Blöcke eines Inhalts aus der Datenbank.
     *
     * @param bool $complete siehe `fromText()`
     * @return list<array<string, mixed>>|null
     */
    public static function stored(Database $db, string $type, int $id, string $locale, bool $complete = true): ?array
    {
        return self::fromText(self::storedText($db, ContentWorkflow::draftEntity($type), $id, $locale), $complete);
    }

    private static function storedText(Database $db, string $entity, int $id, string $locale): string
    {
        $main = in_array($locale, ContentNoteAccess::MAIN_LOCALES, true);
        if (ContentDraftRepository::available($db)) {
            $draft = new ContentDraftRepository($db)->find(new DraftKey($entity, $id, $main ? '' : $locale));
            $text = $draft !== null && $draft->readable ? $draft->fields['content' . ($locale === 'en' ? '_en' : '')] ?? null : null;
            if (is_string($text)) {
                return $text;
            }
        }
        if (!$main) {
            return (string) (TranslationRepository::getInstance()->find($entity, $id, $locale)['content_json'] ?? '');
        }

        return $locale === 'en'
            ? (string) (EnglishTextReader::stored($entity, $id, ['content'])['english']['content'] ?? '')
            : (string) $db->get_var("SELECT content FROM {$db->getPrefix()}" . self::TABLES[$entity] . ' WHERE id = ?', [$id]);
    }

    /**
     * Angaben, mit denen eine Notiz ihren Block wiederfindet.
     *
     * @param array<string, mixed> $block
     * @return array{block_id: string, block_type: string, block_hash: string, excerpt: string}
     */
    public static function anchor(array $block): array
    {
        return [
            'block_id' => (string) $block['id'],
            'block_type' => mb_substr(is_string($block['type'] ?? null) ? $block['type'] : '', 0, 40),
            'block_hash' => EditorJsBlockIdentity::textHash($block),
            'excerpt' => self::excerpt($block),
        ];
    }

    /** Anfang des lesbaren Textes eines Blocks. @param array<string, mixed> $block */
    public static function excerpt(array $block): string
    {
        $texts = [];
        EditorJsTextMap::map(['blocks' => [$block]], static function (string $text) use (&$texts): string {
            $texts[] = html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />'], ' ', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return $text;
        });

        return mb_substr(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', mb_scrub(implode(' ', $texts)))), 0, ContentNoteService::EXCERPT_MAX);
    }

    /** Ein Block aus dem offenen Editor; null, wenn die Angaben nicht stimmen. @return array<string, mixed>|null */
    public static function fromEditor(string $json): ?array
    {
        $block = strlen($json) <= ContentNoteService::BLOCK_JSON_MAX ? json_decode($json, true, 64) : null;

        return is_array($block) && EditorJsBlockIdentity::isValid($block['id'] ?? null) && is_array($block['data'] ?? null)
            && is_string($block['type'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,40}$/D', $block['type']) === 1
            ? ['id' => $block['id'], 'type' => $block['type'], 'data' => $block['data']] : null;
    }

    /** „3. Absatz“, mit Text „3. Absatz: So beginnt …“ */
    public static function label(int $position, string $type, string $excerpt = ''): string
    {
        $label = ($position + 1) . '. ' . PostRevisionService::blockTypeLabel($type);

        return $excerpt !== '' ? $label . ': ' . mb_strimwidth($excerpt, 0, 60, '…') : $label;
    }
}
