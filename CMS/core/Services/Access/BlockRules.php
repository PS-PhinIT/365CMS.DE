<?php
/**
 * Blockregeln in der Redaktion (4.6.1): wer sie lockern darf (D46-50), was beim Wiederherstellen, Übersetzen und Umstellen des Formats zu
 * sagen ist und welche Dateien im gesperrten Text trotzdem öffentlich sind. Was die Website zeigt, entscheidet {@see ContentAccess}.
 *
 * Eine Blockregel gilt als gelockert, wenn derselbe Block danach für mehr Personen sichtbar ist. Derselbe Block heißt: gleiche Kennung,
 * gleicher Text oder ein Text, der im anderen steckt. So hilft es nicht, einen Block zu kopieren, zu teilen oder umzuwandeln.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Services\Content\Access\FieldGroups;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Translation\EditorJsTextMap;
use CMS\Services\Downloads\DownloadService;
use CMS\Services\Downloads\DownloadUsageService;
use CMS\Services\EditorJs\EditorJsBlockIdentity;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\Media\MediaPathNormalizer;
use CMS\Services\ReusableBlocks\ReusableBlockService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type Constraint array{rule: int, mode: string}
 * @phpstan-type Entry array{id: string, text: string, data: string, chain: list<Constraint>, own: bool, block: array<array-key, mixed>}
 */
final class BlockRules
{
    public const CODE_LOST = 'access_rules_lost';

    /** Kürzere Texte stecken zufällig in anderen. */
    private const MIN_PART = 12;

    private function __construct()
    {
    }

    public static function inUse(string ...$texts): bool
    {
        return array_any($texts, static fn (string $text): bool => str_contains($text, 'cmsAccess'));
    }

    /**
     * Was dagegen spricht, diese Texte zu speichern. Ohne Blockregel im bisherigen Text sofort null, ohne Abfrage.
     *
     * Geprüft wird D46-50 an Inhalten, die auf der Website stehen. Ein Text ohne Blöcke (HTML oder die Ersatzeingabe des Editors) nimmt
     * keine Blockregel mit: Stünde der geschützte Text darin, läsen ihn alle. Das lehnt die Prüfung immer ab, auch im Entwurf.
     *
     * @param RightsSubject $subject gespeicherter Inhalt
     * @param bool $live Der bisherige Text steht auf der Website oder erscheint zum Termin
     * @param array<string, string|null> $before Feld => bisheriger Text
     * @param array<string, string|null> $after Feld => neuer Text; fehlende Felder bleiben
     * @param int $userId 0 = das CMS selbst
     * @param string $locale Sprache einer Sprachfassung; leer: Deutsch, und Englisch bei Feldern mit `_en`
     * @return array{success: false, code: string, error: string}|null
     */
    public static function refusal(RightsSubject $subject, bool $live, array $before, array $after, int $userId, string $locale = ''): ?array
    {
        $loosened = [];
        foreach ($after as $field => $text) {
            $old = (string) ($before[$field] ?? '');
            if (!self::inUse($old) || $old === (string) $text || !self::isLoosened($old, (string) $text)) {
                continue;
            }
            if (!self::carriesRules((string) $text)) {
                return ['success' => false, 'code' => self::CODE_LOST, 'error' => AccessText::get('block.lost')];
            }
            $loosened[] = $locale !== '' ? $locale : FieldGroups::locale((string) $field);
        }
        if (!$live || array_all(array_unique($loosened), static fn (string $locale): bool => AccessChange::mayLoosen($userId, $subject, $locale))) {
            return null;
        }

        return ['success' => false, 'code' => AccessChange::CODE_REFUSED, 'error' => AccessText::get('block.loosen')];
    }

    /**
     * Wie refusal() für eine wiederverwendbare Vorlage. Sie gehört zu keinem Inhalt und wirkt überall sofort; es gilt das Recht an
     * Beiträgen, und sobald ein Typ Freigabestufen hat, das an den Zugriffsregeln.
     *
     * @param list<string> $before Texte beider Sprachen
     * @param list<string> $after
     * @return array{success: false, code: string, error: string}|null
     */
    public static function templateRefusal(array $before, array $after, int $userId): ?array
    {
        if (!self::inUse(...$before)) {
            return null;
        }
        $type = ApprovalStages::types()[0] ?? ContentWorkflow::TYPE_POST;

        return self::refusal(RightsSubject::draft($type, $userId), true, ['content' => $before[0] ?? '', 'content_en' => $before[1] ?? ''], ['content' => $after[0] ?? '', 'content_en' => $after[1] ?? ''], $userId);
    }

    /** Ist ein Block mit Regel im neuen Text für mehr Personen sichtbar als vorher? */
    public static function isLoosened(string $before, string $after): bool
    {
        if (!self::inUse($before)) {
            return false;
        }
        $old = self::withTemplates(self::entries($before));
        $new = self::entries($after) ?? self::plain($after);
        if ($old === null || $new === []) {
            return false;
        }
        $ruled = array_filter($old, static fn (array $entry): bool => $entry['chain'] !== []);
        foreach ($new as $entry) {
            foreach ($ruled as $was) {
                if (!self::opens($was['chain'], $entry['chain'])) {
                    continue;
                }
                $empty = $was['text'] . $was['data'] === '' || $entry['text'] . $entry['data'] === '';
                if ($entry['id'] !== '' && $entry['id'] === $was['id'] && !$empty) {
                    return true;
                }
                $shared = self::shared($was, $entry);
                // Stand derselbe Inhalt schon vorher so offen da, ist er kein Geheimnis.
                if ($shared !== '' && !array_any($old, static fn (array $other): bool => str_contains($other['text'] . $other['data'], $shared) && !self::opens($other['chain'], $entry['chain']))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Zahl der Blöcke mit eigener Regel. */
    public static function count(string $json): int
    {
        return self::inUse($json) ? count(array_filter(self::entries($json) ?? [], static fn (array $entry): bool => $entry['own'])) : 0;
    }

    /**
     * Hinweis nach dem Wiederherstellen einer Version, die weniger Blockregeln hat als der Stand davor; sonst leer.
     *
     * @param array<string, mixed> $before Feld => Text vor dem Wiederherstellen
     * @param array<string, mixed> $after Feld => Text aus der Version
     */
    public static function restoreNotice(array $before, array $after): string
    {
        [$old, $new] = [0, 0];
        foreach ($after as $field => $text) {
            if (is_string($text)) {
                $old += self::count((string) (is_scalar($before[$field] ?? '') ? $before[$field] ?? '' : ''));
                $new += self::count($text);
            }
        }

        return $new < $old ? AccessText::get('block.restored_fewer', ['now' => $new, 'before' => $old]) : '';
    }

    /**
     * Wie viele Blöcke einer Sprachfassung andere Regeln haben als die Hauptfassung. Verglichen wird über die Blockkennung; haben die
     * Fassungen keine gemeinsamen Kennungen, zählt, welche Regeln wie oft vorkommen.
     */
    public static function differences(string $main, string $other): int
    {
        if (!self::inUse($main, $other)) {
            return 0;
        }
        $first = self::entries($main);
        $second = self::entries($other);
        if ($first === null || $second === null) {
            // Eine Fassung als HTML zeigt allen, was die andere nur manchen zeigt.
            return trim($main) === '' || trim($other) === '' ? 0 : max(self::count($main), self::count($other));
        }
        if ($first === [] || $second === []) {
            return 0;
        }
        $keyed = static fn (array $entries): array => array_column(array_filter($entries, static fn (array $entry): bool => $entry['id'] !== ''), null, 'id');
        [$a, $b] = [$keyed($first), $keyed($second)];
        $shared = array_intersect_key($a, $b);
        $different = count(array_filter($shared, static fn (array $entry): bool => self::signature($entry['chain']) !== self::signature($b[$entry['id']]['chain'])));

        // Blöcke, die es nur in einer Fassung gibt, und Fassungen ohne gemeinsame Kennungen.
        $counts = static function (array $entries) use ($shared): array {
            $rest = array_filter($entries, static fn (array $entry): bool => $entry['own'] && !isset($shared[$entry['id']]));

            return array_count_values(array_map(static fn (array $entry): string => self::signature($entry['chain']), $rest));
        };
        [$left, $right] = [$counts($first), $counts($second)];
        [$missing, $extra] = [0, 0];
        foreach ($left + $right as $signature => $_) {
            $missing += max(0, ($left[$signature] ?? 0) - ($right[$signature] ?? 0));
            $extra += max(0, ($right[$signature] ?? 0) - ($left[$signature] ?? 0));
        }

        // Ein Block mit anderer Regel fehlt in der einen und ist in der anderen zu viel; er zählt einmal.
        return $different + max($missing, $extra);
    }

    /**
     * Was im gesperrten Text trotzdem öffentlich ist: Dateien im Medienordner und Downloads ohne Zugriffsstufe (D46-42).
     *
     * @param bool $wholeText true: Eine Regel sperrt den ganzen Inhalt; sonst zählen nur Blöcke mit Regel
     * @return array{files: int, downloads: list<string>} Zahl der Dateien und Titel der Downloads
     */
    public static function publicFiles(string $content, bool $wholeText): array
    {
        $found = ['files' => 0, 'downloads' => []];
        if ($wholeText) {
            $document = self::document($content);
            $locked = $document !== null ? ['blocks' => $document] : $content;
        } else {
            $locked = ['blocks' => array_values(array_map(static fn (array $entry): array => $entry['block'], array_filter(self::entries($content) ?? [], static fn (array $entry): bool => $entry['chain'] !== [])))];
        }
        if ($locked === '' || $locked === ['blocks' => []]) {
            return $found;
        }
        $found['files'] = count(MediaPathNormalizer::forSite()->extract($locked));
        $ids = is_array($locked) ? DownloadUsageService::extractIds((string) json_encode($locked, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) : [];
        foreach ($ids !== [] ? DownloadService::getInstance()->getMany($ids) : [] as $item) {
            if (($item['access_level'] ?? '') === 'public') {
                $found['downloads'][] = (string) ($item['title'] ?? '');
            }
        }

        return $found;
    }

    /**
     * Hinweise der Editor-Prüfung: abweichende Sprachfassungen und öffentliche Dateien im gesperrten Text.
     *
     * @param array<string, string> $texts Sprache => Text, die Hauptfassung zuerst
     * @param bool $wholeText Der Inhalt selbst trägt oder erbt eine Regel
     * @param array<string, string> $labels Sprache => Bezeichnung
     * @return list<string>
     */
    public static function findings(array $texts, bool $wholeText, array $labels = []): array
    {
        if (!$wholeText && !self::inUse(...array_values($texts))) {
            return [];
        }
        $notes = [];
        $main = (string) reset($texts);
        $files = 0;
        $downloads = [];
        foreach ($texts as $locale => $text) {
            $count = $text === $main ? 0 : self::differences($main, $text);
            if ($count > 0) {
                $notes[] = AccessText::get($count === 1 ? 'block.deviates_one' : 'block.deviates', ['locale' => $labels[$locale] ?? strtoupper((string) $locale), 'count' => $count]);
            }
            $public = self::publicFiles($text, $wholeText);
            $files = max($files, $public['files']);
            $downloads = [...$downloads, ...$public['downloads']];
        }
        if ($files > 0) {
            $notes[] = AccessText::get($files === 1 ? 'block.files_one' : 'block.files', ['count' => $files]);
        }
        if ($downloads !== []) {
            $notes[] = AccessText::get('block.downloads', ['names' => AccessText::names(array_values(array_unique($downloads)))]);
        }

        return $notes;
    }

    /**
     * Angaben für das Blockmenü am Rahmen eines Editors. Leer, solange es weder Regeln noch Blockregeln im Text gibt.
     *
     * @param bool $assign false: Der Editor zeigt vorhandene Blockregeln, bietet aber keine neuen an
     */
    public static function editorAttributes(string $content, bool $assign = true): string
    {
        if (!self::inUse($content) && !RuleFlags::hasAccessRules()) {
            return '';
        }
        $texts = [];
        foreach (['menu', 'all', 'only', 'except', 'missing', 'title', 'rule', 'mode', 'mode_only', 'mode_except', 'apply', 'cancel', 'changed', 'removed', 'inside', 'contains', 'merge', 'hint', 'preserved'] as $name) {
            $texts[$name] = AccessText::get('editor.' . $name);
        }
        $rules = array_map(static fn (AccessRule $rule): array => ['id' => $rule->id, 'name' => $rule->name, 'valid' => $rule->valid], array_values(AccessRuleRepository::getInstance()->all()));

        return ' data-editorjs-access-rules="' . htmlspecialchars((string) json_encode(['rules' => $rules, 'assign' => $assign, 'texts' => $texts], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8') . '"';
    }

    /** Hinweis unter SunEditor und einfachem HTML-Feld: Blockregeln gibt es dort nicht. Leer ohne Zugriffsregeln. */
    public static function htmlEditorNotice(): string
    {
        return RuleFlags::hasAccessRules() ? AccessText::get('editor.html') : '';
    }

    // ── Vergleich ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Kann dieser Text Blockregeln tragen? HTML und die Ersatzeingabe des Editors können es nicht. */
    private static function carriesRules(string $text): bool
    {
        $document = json_decode($text, true);

        return is_array($document) && is_array($document['blocks'] ?? null) && ($document['version'] ?? '') !== 'cms-editor-fallback';
    }

    /**
     * Inhalt, den beide Blöcke zeigen; leer, wenn sie nichts gemeinsam haben.
     *
     * @param Entry $old
     * @param Entry $new
     */
    private static function shared(array $old, array $new): string
    {
        if ($old['text'] === '' || $new['text'] === '') {
            return $old['data'] === $new['data'] ? $old['data'] : '';
        }

        return match (true) {
            $old['text'] === $new['text'] => $old['text'],
            mb_strlen($new['text']) >= self::MIN_PART && str_contains($old['text'], $new['text']) => $new['text'],
            mb_strlen($old['text']) >= self::MIN_PART && str_contains($new['text'], $old['text']) => $old['text'],
            default => '',
        };
    }

    /**
     * Lässt die neue Kette jemanden zu, den die alte ausschließt?
     *
     * @param list<Constraint> $old
     * @param list<Constraint> $new
     */
    private static function opens(array $old, array $new): bool
    {
        // Eine fehlende oder ungültige Regel verbirgt den Block für alle.
        if (array_any($new, static fn (array $constraint): bool => self::rule($constraint) === null)) {
            return false;
        }

        return array_any($old, static fn (array $was): bool => !array_any($new, static fn (array $is): bool => self::covers($is, $was)));
    }

    /**
     * Schließt `$is` alle aus, die `$was` ausschließt?
     *
     * @param Constraint $is
     * @param Constraint $was
     */
    private static function covers(array $is, array $was): bool
    {
        if ($is === $was) {
            return true;
        }
        $from = self::rule($was);
        $to = self::rule($is);
        if ($from === null || $to === null || $is['mode'] !== $was['mode']) {
            return false;
        }

        return $is['mode'] === ContentAccess::MODE_ONLY
            ? !ContentAccess::admitsMore($from->conditions, $to->conditions)
            : !ContentAccess::admitsMore($to->conditions, $from->conditions);
    }

    /** @param Constraint $constraint */
    private static function rule(array $constraint): ?AccessRule
    {
        $rule = in_array($constraint['mode'], [ContentAccess::MODE_ONLY, ContentAccess::MODE_EXCEPT], true) ? AccessRuleRepository::getInstance()->find($constraint['rule']) : null;

        return $rule?->valid === true ? $rule : null;
    }

    /** @param list<Constraint> $chain */
    private static function signature(array $chain): string
    {
        $parts = array_map(static fn (array $constraint): string => $constraint['mode'] . ':' . $constraint['rule'], $chain);
        sort($parts);

        return implode('|', $parts);
    }

    // ── Blöcke lesen ────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<mixed>|null Blöcke eines Editor.js-Textes; null, wenn er keiner ist */
    private static function document(string $json): ?array
    {
        $document = json_decode($json, true);
        $blocks = is_array($document) ? $document['blocks'] ?? (array_is_list($document) ? $document : null) : null;

        return is_array($blocks) ? array_values($blocks) : null;
    }

    /**
     * Alle Blöcke mit ihren Regeln samt denen der Behälter, auch aus Spalten und Akkordeons.
     *
     * @return list<Entry>|null null, wenn der Text kein Editor.js-Dokument ist
     */
    private static function entries(string $json): ?array
    {
        $blocks = self::document($json);
        if ($blocks === null) {
            return null;
        }
        $entries = [];
        ContentAccess::walkBlocks($blocks, static function (array $block, array $tunes) use (&$entries): void {
            $entries[] = self::entry($block, $tunes);
        });

        return $entries;
    }

    /**
     * Dazu die Blöcke eingebundener Vorlagen hinter einer Regel: „In normale Blöcke umwandeln“ darf ihren Text nicht öffnen.
     *
     * @param list<Entry>|null $entries
     * @return list<Entry>|null
     */
    private static function withTemplates(?array $entries): ?array
    {
        foreach ($entries ?? [] as $entry) {
            $id = $entry['chain'] !== [] && EditorJsContentNormalizer::blockType($entry['block']) === ReusableBlockService::BLOCK_TYPE ? ReusableBlockService::normalizeId($entry['block']['data']['id'] ?? 0) : 0;
            $template = $id > 0 ? ReusableBlockService::getInstance()->find($id) : null;
            foreach ($template !== null ? ReusableBlockService::texts($template) : [] as $text) {
                foreach (self::entries($text) ?? [] as $inner) {
                    $entries[] = ['id' => '', 'chain' => [...$entry['chain'], ...$inner['chain']]] + $inner;
                }
            }
        }

        return $entries;
    }

    /**
     * @param array<array-key, mixed> $block
     * @param list<mixed> $tunes
     * @return Entry
     */
    private static function entry(array $block, array $tunes): array
    {
        $type = EditorJsContentNormalizer::blockType($block);
        $container = in_array($type, ['columns', 'accordion'], true);
        // Die Blöcke eines Behälters zählen selbst.
        $own = $container ? ['type' => $type, 'data' => array_intersect_key(is_array($block['data'] ?? null) ? $block['data'] : [], ['title' => 1])] : $block;
        $text = self::text($own);
        $data = is_array($own['data'] ?? null) ? $own['data'] : [];
        $trivial = $container || $data === [] || in_array($type, ['paragraph', 'header', 'list', 'quote', 'delimiter', 'spacer'], true);

        return [
            'id' => EditorJsBlockIdentity::isValid($block['id'] ?? null) ? $block['id'] : '',
            'text' => $text,
            'data' => $text === '' && !$trivial ? $type . "\0" . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : '',
            'chain' => array_map(self::constraint(...), $tunes),
            'own' => is_array($block['tunes'] ?? null) && array_key_exists('cmsAccess', $block['tunes']),
            'block' => $block,
        ];
    }

    /** @return Constraint */
    private static function constraint(mixed $tune): array
    {
        $tune = is_array($tune) ? $tune : [];

        return ['rule' => is_int($tune['rule'] ?? null) ? $tune['rule'] : 0, 'mode' => is_string($tune['mode'] ?? null) ? $tune['mode'] : ''];
    }

    /** @param array<array-key, mixed> $block */
    private static function text(array $block): string
    {
        $texts = [];
        EditorJsTextMap::map(['blocks' => [$block]], static function (string $text) use (&$texts): string {
            $texts[] = $text;

            return $text;
        });
        if ($texts === [] && is_string($block['data']['code'] ?? null)) {
            $texts[] = htmlspecialchars($block['data']['code'], ENT_NOQUOTES, 'UTF-8');
        }

        return self::normalize(implode(' ', $texts));
    }

    /** @return list<Entry> HTML oder reiner Text als ein Block ohne Regel */
    private static function plain(string $text): array
    {
        $text = self::normalize($text);

        return $text === '' ? [] : [['id' => '', 'text' => $text, 'data' => '', 'chain' => [], 'own' => false, 'block' => []]];
    }

    private static function normalize(string $html): string
    {
        $plain = html_entity_decode(strip_tags((string) preg_replace('#<(?:br|/p|/li|/h[1-6]|/div|/td|/th)\b[^>]*>#i', '$0 ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_strtolower(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $plain)));
    }
}
