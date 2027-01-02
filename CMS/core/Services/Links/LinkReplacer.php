<?php
/**
 * Einen Link in allen Beiträgen, Seiten, Einträgen und Vorlagen ersetzen (4.4.0, V44-15), mit Vorschau und je Inhalt einer Revision.
 *
 * Arbeitsfassungen (4.5.0) ziehen mit, auch in Inhalten, die den Link veröffentlicht nicht mehr haben: Sonst brächte ihn die nächste
 * Veröffentlichung zurück. Ersetzt wird in der Fassung und in ihrem Ausgangsstand, damit der Abgleich darin keinen Widerspruch sieht.
 *
 * Tabellen, Hub-Sites, Menüs und Glossar haben keine Revisionen; dort ändert man den Link im jeweiligen Editor.
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\PageManager;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentLock;
use CMS\Services\Content\Drafts\ContentDraftRepository;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryRevisions;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\PostRevisionService;
use CMS\Services\ReusableBlocks\ReusableBlockService;

if (!defined('ABSPATH')) {
    exit;
}

final class LinkReplacer
{
    private readonly Database $db;
    private readonly LinkSources $sources;

    public function __construct(private readonly LinkCheckService $links, ?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->sources = new LinkSources($this->db);
    }

    /** Vollständige Adresse, Pfad dieser Website oder `mailto:` mit gültiger Mailadresse (4.5.1), sonst ''. */
    public static function cleanUrl(mixed $value): string
    {
        $url = is_string($value) ? trim($value) : '';
        if (preg_match('/^mailto:(.+)$/i', $url, $mail) === 1) {
            return filter_var($mail[1], FILTER_VALIDATE_EMAIL) !== false ? $url : '';
        }

        return strlen($url) <= LinkTarget::MAX_LENGTH && LinkTarget::parse($url) !== null ? TranslationEditorService::url($url) : '';
    }

    /**
     * @return array{total: int, rows: list<array{label: string, title: string, locale: string, edit_url: string, count: int}>, manual: list<array<string, mixed>>}
     */
    public function preview(int $targetId, string $newUrl): array
    {
        $rows = [];
        $manual = [];
        $total = 0;
        foreach ($this->sourcesOf($targetId) as [$type, $id, $usages]) {
            $changes = isset(LinkSources::REPLACEABLE[$type]) ? $this->changes($type, $id, $targetId, $newUrl) : [];
            foreach ($usages as $usage) {
                $count = (int) ($changes[$usage['locale']]['count'] ?? 0);
                if ($count > 0) {
                    $rows[] = ['label' => LinkSources::label($type), 'title' => (string) $usage['source_title'], 'locale' => (string) $usage['locale'], 'edit_url' => (string) $usage['edit_url'], 'count' => $count];
                    $total += $count;
                }
                if ($count < (int) $usage['occurrences']) {
                    $manual[] = $usage;
                }
            }
        }

        $hash = $this->hashOf($targetId);
        foreach ($this->drafts() as $draft) {
            $counts = [];
            foreach ($this->draftTexts($draft) as $field => $value) {
                $locale = $draft['locale'] !== '' ? $draft['locale'] : (DraftFields::isEnglish($field) ? 'en' : 'de');
                $counts[$locale] = ($counts[$locale] ?? 0) + $this->replaceIn($value, $hash, $newUrl)[1];
            }
            foreach (array_filter($counts) as $locale => $count) {
                $source = $this->sources->load($draft['type'], $draft['entity_id']);
                $rows[] = ['label' => sprintf('%s (Arbeitsfassung)', LinkSources::label($draft['type'])), 'title' => (string) ($source['title'] ?? ''), 'locale' => (string) $locale, 'edit_url' => (string) ($source['edit_url'] ?? ''), 'count' => $count];
                $total += $count;
            }
        }

        return ['total' => $total, 'rows' => $rows, 'manual' => $manual];
    }

    /** @return array{success: bool, message?: string, error?: string} */
    public function apply(int $targetId, string $newUrl, int $userId): array
    {
        $refused = ContentRights::siteWideRefusal($userId);
        if ($refused !== null) {
            return ['success' => false, 'error' => $refused];
        }
        $target = $this->links->find($targetId);
        $newUrl = self::cleanUrl($newUrl);
        if ($target === null) {
            return ['success' => false, 'error' => 'Diesen Link gibt es nicht mehr.'];
        }
        if ($newUrl === '') {
            return ['success' => false, 'error' => 'Bitte eine vollständige Adresse mit https:// oder einen Pfad dieser Website angeben.'];
        }
        if (LinkCheckService::target($newUrl)?->hash() === $target['url_hash']) {
            return ['success' => false, 'error' => 'Die neue Adresse ist dieselbe wie bisher.'];
        }

        $replaced = 0;
        $contents = 0;
        $failed = [];
        $held = 0;
        // Tote Links ersetzen darf auch ohne Freigabe, wer die Website verwaltet; der Vorgang steht im Protokoll.
        $manages = Auth::instance()->hasCapability('manage_settings');
        foreach ($this->sourcesOf($targetId) as [$type, $id, $usages]) {
            if (!isset(LinkSources::REPLACEABLE[$type])) {
                continue;
            }
            if (!$manages && $type !== 'reusable_block' && PublishGate::instance()->heldIds($type, [$id]) !== []) {
                $held++;
                continue;
            }
            // Dieselben Sperren wie Speichern und Veröffentlichen: Gelesen und geschrieben wird ohne fremde Änderung dazwischen.
            $locks = $type === 'reusable_block' ? [] : array_map(
                static fn (array $usage): string => (new DraftKey($type, $id, in_array($usage['locale'], ['', 'de', 'en'], true) ? '' : (string) $usage['locale']))->lockKey(),
                $usages
            );
            try {
                $count = ContentLock::runMany($locks, function () use ($type, $id, $targetId, $newUrl, $userId): int {
                    $changes = $this->changes($type, $id, $targetId, $newUrl);
                    if ($changes !== []) {
                        $this->store($type, $id, $changes, $userId);
                        $this->restartApproval($type, $id, $changes, $userId);
                    }

                    return array_sum(array_column($changes, 'count'));
                }, static fn (): never => throw new \RuntimeException('Der Inhalt wird gerade gespeichert.'));
                if ($count === 0) {
                    continue;
                }
                $replaced += $count;
                $contents++;
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('seo')->error('Link konnte nicht ersetzt werden.', ['type' => $type, 'id' => $id, 'exception' => $e->getMessage()]);
                $failed[] = (string) $usages[0]['source_title'];
            }
            $this->links->indexSource($type, $id, true);
        }
        [$drafts, $failedDrafts] = $this->replaceInDrafts($this->hashOf($targetId), $newUrl, $userId);
        array_push($failed, ...$failedDrafts);
        if ($contents + $drafts > 0) {
            AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, 'seo.links.replaced', 'Link in Inhalten ersetzt.', 'link', $targetId, ['from' => $target['url'], 'to' => $newUrl, 'contents' => $contents, 'links' => $replaced, 'drafts' => $drafts, 'user_id' => $userId]);
        }
        if ($held > 0 && $contents + $drafts === 0 && $failed === []) {
            return ['success' => false, 'error' => ContentDraftService::heldNote($held)];
        }
        if ($failed !== []) {
            return ['success' => false, 'error' => sprintf('In %d Inhalten ersetzt. Nicht gespeichert: %s.', $contents, implode(', ', array_slice($failed, 0, 5)))];
        }

        $draftNote = match ($drafts) {
            0 => '',
            1 => 'Auch in einer Arbeitsfassung ersetzt.',
            default => sprintf('Auch in %d Arbeitsfassungen ersetzt.', $drafts),
        };
        $draftNote = trim($draftNote . ' ' . ContentDraftService::heldNote($held));

        return match (true) {
            $contents + $drafts === 0 => ['success' => false, 'error' => 'In Beiträgen, Seiten, Einträgen und Vorlagen kommt dieser Link nicht mehr vor.'],
            $contents === 0 => ['success' => true, 'message' => $draftNote],
            default => ['success' => true, 'message' => trim(sprintf('%s in %s ersetzt. Die vorherige Fassung steht in den Revisionen.', $replaced === 1 ? 'Ein Link' : $replaced . ' Links', $contents === 1 ? 'einem Inhalt' : $contents . ' Inhalten') . ' ' . $draftNote)],
        };
    }

    /** @return list<array{0: string, 1: int, 2: list<array<string, mixed>>}> */
    private function sourcesOf(int $targetId): array
    {
        $grouped = [];
        foreach ($this->links->usages($targetId, 5000) as $usage) {
            $key = $usage['source_type'] . '|' . $usage['source_id'];
            $grouped[$key] ??= [(string) $usage['source_type'], (int) $usage['source_id'], []];
            $grouped[$key][2][] = $usage;
        }

        return array_values($grouped);
    }

    /** @return array<string, array{count: int, fields: array<string, string>}> je Sprache die geänderten Felder */
    private function changes(string $type, int $id, int $targetId, string $newUrl): array
    {
        $hash = $this->hashOf($targetId);
        $changes = [];
        foreach ($this->sources->load($type, $id)['parts'] ?? [] as $part) {
            if ($part['mode'] !== LinkWalker::CONTENT) {
                continue;
            }
            [$value, $count] = $this->replaceIn($part['value'], $hash, $newUrl);
            if ($count > 0) {
                $changes[$part['locale']] ??= ['count' => 0, 'fields' => []];
                $changes[$part['locale']]['count'] += $count;
                $changes[$part['locale']]['fields'][$part['field']] = $value;
            }
        }

        return $changes;
    }

    private function hashOf(int $targetId): string
    {
        return (string) ($this->links->find($targetId)['url_hash'] ?? '');
    }

    /** @return array{0: string, 1: int} neuer Text und Zahl der ersetzten Links */
    private function replaceIn(string $value, string $hash, string $newUrl): array
    {
        $count = 0;
        $staysOwn = LinkCheckService::target($newUrl)?->kind === LinkTarget::INTERNAL;
        $value = LinkSources::walk($value, LinkWalker::CONTENT, static function (string $url) use ($hash, $newUrl, $staysOwn, &$count): ?string {
            $target = $hash !== '' ? LinkCheckService::target($url) : null;
            if ($target === null || $target->hash() !== $hash) {
                return null;
            }
            $count++;
            [$address, $anchor] = explode('#', $url, 2) + [1 => ''];
            [$new, $newAnchor] = explode('#', $newUrl, 2) + [1 => ''];
            // Der Befund gilt für den Pfad. Die Abfrage des Links (`?betreff=x`) bleibt deshalb stehen, außer der Seitenzahl, die zum Ziel gehört (4.5.1).
            if ($staysOwn && $target->kind === LinkTarget::INTERNAL && !str_contains($new, '?')) {
                $query = explode('?', $address, 2)[1] ?? '';
                if (str_contains($target->url, '?')) {
                    $query = implode('&', array_filter(explode('&', $query), static fn (string $pair): bool => preg_match('/^(?:page|p)=/', $pair) !== 1));
                }
                $new .= $query !== '' ? '?' . $query : '';
            }
            $anchor = $newAnchor !== '' ? $newAnchor : $anchor;

            return $new . ($anchor !== '' ? '#' . $anchor : '');
        });

        return [$value, $count];
    }

    // ── Arbeitsfassungen (4.5.0) ────────────────────────────────────────────

    /** @return list<array{id: int, type: string, entity_id: int, locale: string}> Fassungen von Inhalten außerhalb des Papierkorbs */
    private function drafts(): array
    {
        if (!ContentDraftRepository::available($this->db)) {
            return [];
        }

        return array_values(array_filter(
            (new ContentDraftRepository($this->db))->listOf(array_values(array_diff(array_keys(LinkSources::REPLACEABLE), ['reusable_block']))),
            fn (array $draft): bool => $this->sources->load($draft['type'], $draft['entity_id']) !== null
        ));
    }

    /** @return list<string> Felder, in denen auch die veröffentlichte Fassung ersetzt wird */
    private static function draftFields(string $type, string $locale): array
    {
        return $locale !== '' ? ['content', 'excerpt'] : array_merge(...array_values(LinkSources::REPLACEABLE[$type]));
    }

    /** @param array{id: int, type: string, entity_id: int, locale: string} $draft @return array<string, string> Feld => Text */
    private function draftTexts(array $draft): array
    {
        $fields = json_decode((string) $this->db->get_var("SELECT fields_json FROM {$this->db->getPrefix()}" . ContentDraftRepository::TABLE . ' WHERE id = ?', [$draft['id']]), true);

        return array_filter(array_intersect_key(is_array($fields) ? $fields : [], array_flip(self::draftFields($draft['type'], $draft['locale']))), is_string(...));
    }

    /** @return array{0: int, 1: list<string>} geänderte Fassungen und Titel der Inhalte, bei denen es nicht ging */
    private function replaceInDrafts(string $hash, string $newUrl, int $userId): array
    {
        $changed = 0;
        $failed = [];
        $rewrite = function (string $value) use ($hash, $newUrl): array {
            [$new, $count] = $this->replaceIn($value, $hash, $newUrl);

            return ['value' => $new, 'count' => $count, 'leftover' => false];
        };
        foreach ($this->drafts() as $draft) {
            try {
                $result = ContentLock::run(
                    (new DraftKey($draft['type'], $draft['entity_id'], $draft['locale']))->lockKey(),
                    function () use ($draft, $rewrite, $userId): array {
                        // Die Medienumstellung schreibt ohne diese Sperre; kommt sie dazwischen, gilt der neue Stand.
                        for ($try = 1; $try <= 3; $try++) {
                            $result = (new ContentDraftRepository($this->db))->rewriteTexts($draft['id'], $rewrite, self::draftFields($draft['type'], $draft['locale']), $userId);
                            if (!$result['leftover']) {
                                break;
                            }
                        }

                        return $result;
                    },
                    static fn (): array => ['count' => 0, 'leftover' => true]
                );
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('seo')->error('Link konnte in einer Arbeitsfassung nicht ersetzt werden.', $draft + ['exception' => $e->getMessage()]);
                $result = ['count' => 0, 'leftover' => true];
            }
            $changed += $result['count'] > 0 ? 1 : 0;
            if ($result['leftover']) {
                $failed[] = sprintf('%s (Arbeitsfassung)', (string) ($this->sources->load($draft['type'], $draft['entity_id'])['title'] ?? '#' . $draft['entity_id']));
            }
        }

        return [$changed, $failed];
    }

    /** Ein eingereichter Inhalt mit neuem Link ist nicht mehr der geprüfte Stand (4.5.1). @param array<string, mixed> $changes */
    private function restartApproval(string $type, int $id, array $changes, int $userId): void
    {
        if ($type === 'reusable_block' || ApprovalStages::types() === []) {
            return;
        }
        $workflowType = TranslationEditorService::workflowType($type, $id);
        foreach (array_unique(array_map(static fn (int|string $locale): string => in_array($locale, ['de', 'en'], true) ? '' : (string) $locale, array_keys($changes))) as $locale) {
            ApprovalRunService::getInstance()->afterEdit($workflowType, $id, $userId, $locale);
        }
    }

    /** @param array<string, array{count: int, fields: array<string, string>}> $changes */
    private function store(string $type, int $id, array $changes, int $userId): void
    {
        $values = array_merge(...array_values(array_map(static fn (array $change): array => $change['fields'], array_intersect_key($changes, ['de' => 1, 'en' => 1]))) ?: [[]]);
        if ($values !== []) {
            match ($type) {
                'post' => $this->storePost($id, $values, $userId),
                'page' => $this->storePage($id, $values),
                'content_entry' => $this->storeEntry($id, $values, $userId),
                'reusable_block' => $this->storeBlock($id, $values, $userId),
            };
        }

        $repository = TranslationRepository::getInstance();
        foreach (array_diff_key($changes, ['de' => 1, 'en' => 1]) as $locale => $change) {
            $existing = $repository->find($type, $id, (string) $locale);
            if ($existing === null) {
                continue;
            }
            $repository->addRevision($type, $id, (string) $locale, TranslationEditorService::snapshot($existing), $userId);
            $fields = $change['fields'];
            $repository->save($type, $id, (string) $locale, [
                'scope_id' => $existing['scope_id'] ?? 0,
                'title' => $existing['title'],
                'slug' => $existing['slug'],
                'content' => $fields['content_json'] ?? $existing['content_json'],
                'excerpt' => $fields['excerpt'] ?? $existing['excerpt'],
                'status' => $existing['status'],
                'meta' => $existing['meta'],
                'source_locale' => $existing['source_locale'] ?? 'de',
                'source_version' => $existing['source_version'] ?? null,
                'method' => $existing['method'] ?? null,
                'updated_by' => $userId,
            ]);
            Hooks::doAction(TranslationEditorService::SAVE_HOOK, $type, $id, (string) $locale);
        }
    }

    /** @param array<string, string> $values */
    private function storePost(int $id, array $values, int $userId): void
    {
        $revisions = PostRevisionService::getInstance();
        if (!$revisions->captureBaseline($id, null, false)) {
            throw new \RuntimeException('Ausgangsfassung ließ sich nicht sichern.');
        }
        $this->update('posts', $id, $values);
        $revisions->record($id, PostRevisionService::TYPE_MANUAL, $userId);
        Hooks::doAction('cms_after_post_save', $id, $values, []);
    }

    /** @param array<string, string> $values */
    private function storePage(int $id, array $values): void
    {
        // Mit Freigabestufen lässt updatePage() niemanden durch; das Recht für diesen Vorgang hat apply() geprüft (4.5.1).
        if (!PublishGate::instance()->exempt(static fn (): bool => PageManager::instance()->updatePage($id, $values))) {
            throw new \RuntimeException('Seite wurde nicht gespeichert.');
        }
        Hooks::doAction('cms_after_page_save', $id, $values, []);
    }

    /** @param array<string, string> $values */
    private function storeEntry(int $id, array $values, int $userId): void
    {
        $repository = ContentEntryRepository::getInstance();
        $type = $repository->typeOf($id);
        $entry = $type !== null ? $repository->stored($type, $id) : null;
        if ($entry === null) {
            throw new \RuntimeException('Eintrag fehlt.');
        }
        $revisions = new ContentEntryRevisions($this->db);
        $revisions->record($entry, PostRevisionService::TYPE_BASELINE, $userId);
        $this->update('content_entries', $id, $values);
        $revisions->record($values + $entry, PostRevisionService::TYPE_MANUAL, $userId);
        Hooks::doAction(ContentEntryService::SAVE_HOOK, $id, $values, []);
    }

    /** @param array<string, string> $values */
    private function storeBlock(int $id, array $values, int $userId): void
    {
        $service = ReusableBlockService::getInstance();
        $block = $service->find($id);
        $result = $block === null ? ['success' => false] : $service->save($id, (string) $block['title'], $values['content'] ?? (string) $block['content'], $values['content_en'] ?? ($block['content_en'] ?? null), $userId);
        if (empty($result['success'])) {
            throw new \RuntimeException((string) ($result['error'] ?? 'Vorlage fehlt.'));
        }
    }

    /** @param array<string, string> $values */
    private function update(string $table, int $id, array $values): void
    {
        if (!$this->db->update($table, $values, ['id' => $id])) {
            throw new \RuntimeException('Datenbank hat die Änderung abgelehnt.');
        }
    }
}
