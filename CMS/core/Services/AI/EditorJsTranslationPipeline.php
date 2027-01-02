<?php
declare(strict_types=1);

namespace CMS\Services\AI;

use CMS\Services\Content\Translation\ContentTexts;

if (!defined('ABSPATH')) {
    exit;
}

final class EditorJsTranslationPipeline
{
    private static ?self $instance = null;
    private const int MAX_TRANSLATION_BATCH_CHARACTERS = 2400;
    /**
     * Audit 4.3.6 (AIHUB-08): kurze Segmente (Tabellenzellen, Listenpunkte) werden zu größeren Stapeln gebündelt; das
     * Zeichenbudget je Aufruf bleibt 2400. Vorher 12 Segmente je Aufruf: 200 Zellen ergaben 17 Batches.
     */
    private const int MAX_TRANSLATION_BATCH_SEGMENTS = 40;
    private const int MAX_SINGLE_SEGMENT_CHARACTERS = 8000;
    /** Obergrenze aller Provider-Aufrufe einer Übersetzung: höchstens das Dreifache der geplanten Batches (Wiederholungen). */
    private const int MAX_CALLS_PER_PLANNED_BATCH = 3;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $translationConfig
     * @return array<string, mixed>
     */
    public function translate(array $payload, AiProviderInterface $provider, array $translationConfig, array $promptTemplate = []): array
    {
        $editorData = is_array($payload['editor_data'] ?? null) ? $payload['editor_data'] : ['blocks' => []];
        $blocks = is_array($editorData['blocks'] ?? null) ? $editorData['blocks'] : [];
        $supportedBlockTypes = array_values(array_unique(array_filter(array_map('strval', (array) ($translationConfig['supported_block_types'] ?? [])))));
        $skipHtmlBlocks = !empty($translationConfig['skip_html_blocks']);
        $preserveUnsupportedBlocks = !empty($translationConfig['preserve_unsupported_blocks']);

        $meta = [
            'title' => trim((string) ($payload['title'] ?? '')),
            'excerpt' => trim((string) ($payload['excerpt'] ?? '')),
            'slug' => trim((string) ($payload['slug'] ?? '')),
        ];

        $segments = [];
        if ($meta['title'] !== '') {
            $segments[] = ['scope' => 'meta', 'key' => 'title', 'text' => $meta['title']];
        }
        if ($meta['excerpt'] !== '') {
            $segments[] = ['scope' => 'meta', 'key' => 'excerpt', 'text' => $meta['excerpt']];
        }

        $translatedBlockIndexes = [];
        $preservedBlockCount = 0;
        $droppedBlockCount = 0;
        $skippedBlockTypes = [];
        $translatedEditorData = ['blocks' => []];

        foreach ($blocks as $blockIndex => $block) {
            if (!is_array($block)) {
                continue;
            }

            $type = (string) ($block['type'] ?? '');
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];

            if ($type === '') {
                if ($preserveUnsupportedBlocks) {
                    $translatedEditorData['blocks'][] = $block;
                    $preservedBlockCount++;
                } else {
                    $droppedBlockCount++;
                }
                continue;
            }

            if (!in_array($type, $supportedBlockTypes, true) || ($skipHtmlBlocks && $type === 'raw')) {
                $skippedBlockTypes[$type] = $type;

                // Ein Akkordeon mit Zugriffsregel sperrt die folgenden Blöcke: Ohne es stünden sie offen da (4.6.1).
                if ($preserveUnsupportedBlocks || ($type === 'accordion' && isset($block['tunes']['cmsAccess']))) {
                    $translatedEditorData['blocks'][] = $block;
                    $preservedBlockCount++;
                } else {
                    $droppedBlockCount++;
                }

                continue;
            }

            $translatedBlockIndexes[$blockIndex] = true;
            $translatedEditorData['blocks'][] = $block;
            $targetBlockIndex = count($translatedEditorData['blocks']) - 1;
            $this->collectBlockSegments($segments, $type, $data, $targetBlockIndex);
        }

        $translationContext = [
            'content_type' => (string) ($payload['content_type'] ?? 'editorjs'),
            'source_locale' => (string) ($payload['source_locale'] ?? 'de'),
            'target_locale' => (string) ($payload['target_locale'] ?? 'en'),
            'prompt_template' => $promptTemplate,
            'glossary' => is_array($payload['glossary'] ?? null) ? $payload['glossary'] : [],
        ];
        [$translatedTexts, $translationBatchCount, $callStats] = $this->translateSegmentsInBatches($segments, $provider, $translationContext);

        foreach ($segments as $segmentIndex => $segment) {
            $translatedText = (string) ($translatedTexts[$segmentIndex] ?? ($segment['text'] ?? ''));
            $scope = (string) ($segment['scope'] ?? '');

            if ($scope === 'meta') {
                $metaKey = (string) ($segment['key'] ?? '');
                if ($metaKey !== '') {
                    $meta[$metaKey] = $translatedText;
                }
                continue;
            }

            $path = is_array($segment['path'] ?? null) ? $segment['path'] : [];
            if (!empty($segment['plain'])) {
                $text = trim(\CMS\PlainText::stripTags($translatedText));
                $translatedText = html_entity_decode($text !== '' ? $text : (string) $segment['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            if ($path !== []) {
                $this->setNestedValue($translatedEditorData, $path, $translatedText);
            }
        }

        $meta['slug'] = $this->buildLocalizedSlug($meta['title'], $meta['slug'], (string) ($payload['target_locale'] ?? 'en'));
        $editorJson = json_encode($translatedEditorData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"blocks":[]}';

        return [
            'title' => $meta['title'],
            'excerpt' => $meta['excerpt'],
            'slug' => $meta['slug'],
            'editor_data' => $translatedEditorData,
            'editor_json' => $editorJson,
            'warnings' => $segments === []
                ? ['Keine unterstützten Textsegmente für die Übersetzung gefunden. Nicht unterstützte Blöcke wurden unverändert übernommen.']
                : [
                    ...($callStats['unretried'] > 0
                        ? [sprintf('Die Obergrenze von %d Provider-Aufrufen für diese Übersetzung ist erreicht; %d Textsegment(e) wurden nicht erneut angefragt und können unübersetzt sein.', $callStats['limit'], $callStats['unretried'])]
                        : []),
                    // Beginnt mit der Zahl: Die Editoren zählen sie bei blockweiser Übersetzung zusammen.
                    ...($callStats['kept'] > 0 ? [sprintf('%d Textstelle(n) kamen leer zurück; dort steht weiter der Ausgangstext.', $callStats['kept'])] : []),
                ],
            'stats' => [
                'total_blocks' => count($blocks),
                'translated_blocks' => count($translatedBlockIndexes),
                'translated_segments' => count($segments),
                'translation_batches' => $translationBatchCount,
                'planned_batches' => $callStats['planned'],
                'provider_call_limit' => $callStats['limit'],
                'preserved_blocks' => $preservedBlockCount,
                'dropped_blocks' => $droppedBlockCount,
                'skipped_block_types' => array_values($skippedBlockTypes),
            ],
        ];
    }

    /**
     * Translates compact batches to avoid response token limits and long-running provider requests.
     *
     * Audit 4.3.6 (AIHUB-08): Die Batches werden vorab geplant. Alle Provider-Aufrufe der Übersetzung (Batches, Halbierung
     * nach unvollständiger Antwort, Wiederholung unübersetzter Segmente) sind auf das Dreifache der geplanten Batches und
     * auf das Aufrufbudget der Anfrage (AiCallBudget, höchstens 40) begrenzt. Braucht schon der Plan mehr Aufrufe, bricht
     * die Übersetzung ab, bevor ein Provider angefragt wird. Über QuotaAwareAiProvider werden die geplanten Aufrufe vor dem
     * Start gegen Provider- und Benutzerkontingent reserviert; nicht verbrauchte Reservierungen werden danach freigegeben.
     *
     * @param list<array<string, mixed>> $segments
     * @param array<string, mixed> $context
     * @return array{0:list<string>,1:int,2:array{planned:int,limit:int,unretried:int,kept:int}}
     */
    private function translateSegmentsInBatches(array $segments, AiProviderInterface $provider, array $context): array
    {
        if ($segments === []) {
            return [[], 0, ['planned' => 0, 'limit' => 0, 'unretried' => 0, 'kept' => 0]];
        }

        $batches = $this->planBatches($segments);
        $plannedBatches = count($batches);
        $available = AiCallBudget::MAX_CALLS_PER_OPERATION;
        if ($provider instanceof QuotaAwareAiProvider) {
            $available = min($available, $provider->getRemainingCalls());
        }

        if ($plannedBatches > $available) {
            throw new \InvalidArgumentException(sprintf(
                'Die Übersetzung bräuchte %d Provider-Aufrufe, erlaubt sind höchstens %d je Anfrage. Bitte den Inhalt in kleinere Blöcke aufteilen oder blockweise übersetzen.',
                $plannedBatches,
                $available
            ));
        }

        $state = [
            'calls' => 0,
            'limit' => min($available, self::MAX_CALLS_PER_PLANNED_BATCH * $plannedBatches),
            'unretried' => 0,
            // Leere Antworten, für die der Ausgangstext bleibt (4.4.6).
            'kept' => 0,
            // Noch nicht begonnene geplante Batches: ihre Aufrufe bleiben für sie reserviert, Wiederholungen nehmen sie nicht weg.
            'pending' => $plannedBatches,
        ];
        $translatedTexts = [];

        if ($provider instanceof QuotaAwareAiProvider) {
            $provider->reserveCalls($plannedBatches);
        }

        try {
            foreach ($batches as $batch) {
                $state['pending']--;
                foreach ($this->translateTextsWithRecovery($batch, $provider, $context, $state) as $translation) {
                    $translatedTexts[] = $translation;
                }
            }
        } finally {
            if ($provider instanceof QuotaAwareAiProvider) {
                $provider->releaseReservedCalls();
            }
        }

        return [$translatedTexts, $state['calls'], ['planned' => $plannedBatches, 'limit' => $state['limit'], 'unretried' => $state['unretried'], 'kept' => $state['kept']]];
    }

    /**
     * Bündelt die Segmente in Reihenfolge zu Batches (Zeichenbudget und Segmentzahl je Aufruf).
     *
     * @param list<array<string, mixed>> $segments
     * @return list<list<string>>
     */
    private function planBatches(array $segments): array
    {
        $batches = [];
        $batch = [];
        $batchCharacterCount = 0;

        foreach ($segments as $segment) {
            $text = (string) ($segment['text'] ?? '');
            $textCharacterCount = $this->countCharacters($text);
            if ($textCharacterCount > self::MAX_SINGLE_SEGMENT_CHARACTERS) {
                throw new \InvalidArgumentException('Ein einzelnes Editor.js-Textsegment überschreitet das sichere AI-Limit. Bitte den betreffenden Block in kleinere Absätze aufteilen.');
            }
            $wouldExceedCharacterLimit = $batch !== []
                && $batchCharacterCount + $textCharacterCount > self::MAX_TRANSLATION_BATCH_CHARACTERS;
            $wouldExceedSegmentLimit = count($batch) >= self::MAX_TRANSLATION_BATCH_SEGMENTS;

            if ($wouldExceedCharacterLimit || $wouldExceedSegmentLimit) {
                $batches[] = $batch;
                $batch = [];
                $batchCharacterCount = 0;
            }

            $batch[] = $text;
            $batchCharacterCount += $textCharacterCount;
        }

        if ($batch !== []) {
            $batches[] = $batch;
        }

        return $batches;
    }

    /**
     * @param list<string> $texts
     * @param array<string, mixed> $context
     * @param array{calls:int,limit:int,unretried:int,kept:int,pending:int} $state
     * @return list<string>
     */
    private function callProvider(array $texts, AiProviderInterface $provider, array $context, array &$state): array
    {
        if ($state['calls'] >= $state['limit']) {
            throw new \RuntimeException(sprintf('Die Obergrenze von %d Provider-Aufrufen für diese Übersetzung ist erreicht.', $state['limit']));
        }

        $state['calls']++;

        return $provider->translateBatch($texts, $context);
    }

    /**
     * Translates a batch and recovers from partial model failures: an incomplete/invalid batch response is
     * split into halves, and segments returned unchanged (still in source language) are retried together in
     * one further call per batch (AIHUB-08: vorher ein Aufruf je Segment). Recovery only runs while the call
     * limit of the translation allows it.
     *
     * @param list<string> $texts
     * @param array<string, mixed> $context
     * @param array{calls:int,limit:int,unretried:int,kept:int,pending:int} $state
     * @return list<string>
     */
    private function translateTextsWithRecovery(array $texts, AiProviderInterface $provider, array $context, array &$state): array
    {
        try {
            $translations = $this->callProvider($texts, $provider, $context, $state);
            if (count($translations) !== count($texts)) {
                throw new \RuntimeException('AI-Provider lieferte keine vollständige Übersetzungsantwort für einen Teilauftrag.');
            }
        } catch (\RuntimeException $e) {
            // Halbieren braucht mindestens zwei weitere Aufrufe innerhalb der Obergrenze.
            if (count($texts) <= 1 || !$this->isRecoverableBatchFailure($e) || $state['calls'] + 2 + $state['pending'] > $state['limit']) {
                throw $e;
            }

            $half = intdiv(count($texts), 2);

            return [
                ...$this->translateTextsWithRecovery(array_slice($texts, 0, $half), $provider, $context, $state),
                ...$this->translateTextsWithRecovery(array_slice($texts, $half), $provider, $context, $state),
            ];
        }

        $result = [];
        $untranslated = [];
        foreach (array_values($translations) as $index => $translation) {
            $translation = is_string($translation) ? $translation : '';
            $result[$index] = $translation;
            if (count($texts) > 1 && $this->looksUntranslated($texts[$index], $translation)) {
                $untranslated[] = $index;
            }
        }

        if ($untranslated !== []) {
            if ($state['calls'] + 1 + $state['pending'] > $state['limit']) {
                $state['unretried'] += count($untranslated);
            } else {
                $retrySources = array_map(static fn (int $index): string => $texts[$index], $untranslated);
                try {
                    $retried = $this->callProvider($retrySources, $provider, $context, $state);
                    if (count($retried) === count($retrySources)) {
                        foreach (array_values($retried) as $position => $translation) {
                            if (is_string($translation) && trim($translation) !== '') {
                                $result[$untranslated[$position]] = $translation;
                            }
                        }
                    }
                } catch (\RuntimeException $e) {
                    if (!$this->isRecoverableBatchFailure($e)) {
                        throw $e;
                    }
                }
            }
        }

        $output = [];
        foreach ($texts as $index => $source) {
            $translation = $result[$index] ?? '';
            $empty = trim($translation) === '';
            $output[] = $empty ? $source : $translation;
            $state['kept'] += $empty && ContentTexts::hasWords($source) ? 1 : 0;
        }

        return $output;
    }

    private function looksUntranslated(string $source, string $translation): bool
    {
        if (trim($translation) === '') {
            return true;
        }

        $plain = trim(strip_tags($source));
        if ($this->countCharacters($plain) < 20 || preg_match('/\p{L}{3,}/u', $plain) !== 1) {
            return false;
        }

        return trim(strip_tags($translation)) === $plain;
    }

    private function isRecoverableBatchFailure(\RuntimeException $e): bool
    {
        $message = function_exists('mb_strtolower') ? mb_strtolower($e->getMessage(), 'UTF-8') : strtolower($e->getMessage());

        return str_contains($message, 'übersetzungs-batch-vertrag')
            || str_contains($message, 'übersetzungsnutzlast')
            || str_contains($message, 'vollständige übersetzungsantwort')
            || str_contains($message, 'keine verwertbare antwort');
    }

    /**
     * @param array<int, array<string, mixed>> $segments
     * @param array<string, mixed> $data
     */
    private function collectBlockSegments(array &$segments, string $type, array $data, int $blockIndex): void
    {
        switch ($type) {
            case 'paragraph':
            case 'header':
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'text'], (string) ($data['text'] ?? ''));
                return;

            case 'quote':
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'text'], (string) ($data['text'] ?? ''));
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'caption'], (string) ($data['caption'] ?? ''));
                return;

            case 'image':
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'caption'], (string) ($data['caption'] ?? ''));
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'alt'], is_scalar($data['alt'] ?? null) ? (string) $data['alt'] : '', true);
                return;

            case 'table':
                foreach ((array) ($data['content'] ?? []) as $rowIndex => $row) {
                    if (!is_array($row)) {
                        continue;
                    }

                    foreach ($row as $cellIndex => $cell) {
                        $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'content', $rowIndex, $cellIndex], (string) $cell);
                    }
                }
                return;

            case 'attaches':
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'title'], (string) ($data['title'] ?? ''));
                return;

            case 'linkTool':
                if (is_array($data['meta'] ?? null)) {
                    $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'meta', 'title'], (string) ($data['meta']['title'] ?? ''));
                    $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'meta', 'description'], (string) ($data['meta']['description'] ?? ''));
                }
                return;

            case 'warning':
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'title'], (string) ($data['title'] ?? ''));
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'message'], (string) ($data['message'] ?? ''));
                return;

            case 'alert':
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'message'], (string) ($data['message'] ?? ''));
                return;

            case 'accordion':
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'title'], (string) ($data['title'] ?? ''));
                return;

            case 'imageGallery':
                foreach ((array) ($data['images'] ?? []) as $itemIndex => $item) {
                    if (!is_array($item)) {
                        continue;
                    }

                    $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'images', $itemIndex, 'caption'], (string) ($item['caption'] ?? ''));
                }
                return;

            case 'callout':
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'title'], (string) ($data['title'] ?? ''));
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'message'], (string) ($data['message'] ?? ''));
                return;

            case 'checklist':
                foreach ((array) ($data['items'] ?? []) as $itemIndex => $item) {
                    if (!is_array($item)) {
                        continue;
                    }

                    $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'items', $itemIndex, 'text'], (string) ($item['text'] ?? ''));
                }
                return;

            case 'list':
                $this->collectListItemSegments($segments, ['blocks', $blockIndex, 'data', 'items'], (array) ($data['items'] ?? []));
                return;

            case 'mediaText':
                foreach (['heading', 'alt'] as $field) {
                    $this->appendSegment($segments, ['blocks', $blockIndex, 'data', $field], (string) ($data[$field] ?? ''), true);
                }
                $this->appendSegment($segments, ['blocks', $blockIndex, 'data', 'text'], (string) ($data['text'] ?? ''));
                return;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $segments
     * @param array<int|string> $basePath
     * @param array<int, mixed> $items
     */
    private function collectListItemSegments(array &$segments, array $basePath, array $items): void
    {
        foreach ($items as $itemIndex => $item) {
            if (is_string($item)) {
                $this->appendSegment($segments, [...$basePath, $itemIndex], $item);
                continue;
            }

            if (!is_array($item)) {
                continue;
            }

            $contentKey = array_key_exists('content', $item) ? 'content' : 'text';
            $this->appendSegment($segments, [...$basePath, $itemIndex, $contentKey], (string) ($item[$contentKey] ?? ''));

            if (is_array($item['items'] ?? null)) {
                $this->collectListItemSegments($segments, [...$basePath, $itemIndex, 'items'], (array) $item['items']);
            }
        }
    }

    private function countCharacters(string $text): int
    {
        return function_exists('mb_strlen')
            ? mb_strlen($text, 'UTF-8')
            : strlen($text);
    }

    /**
     * @param array<int, array<string, mixed>> $segments
     * @param array<int|string> $path
     * @param bool $plain reiner Text ohne HTML (4.4.6): geht maskiert an den Anbieter und kommt ohne Tags zurück
     */
    private function appendSegment(array &$segments, array $path, string $text, bool $plain = false): void
    {
        if (trim($text) === '') {
            return;
        }

        $segments[] = [
            'scope' => 'block',
            'path' => $path,
            'text' => $plain ? htmlspecialchars($text, ENT_NOQUOTES | ENT_HTML5, 'UTF-8') : $text,
            'plain' => $plain,
        ];
    }

    /**
     * @param array<string, mixed> $subject
     * @param array<int|string> $path
     */
    private function setNestedValue(array &$subject, array $path, string $value): void
    {
        $reference = &$subject;
        $lastIndex = count($path) - 1;

        foreach ($path as $index => $key) {
            if ($index === $lastIndex) {
                $reference[$key] = $value;
                return;
            }

            if (!isset($reference[$key]) || !is_array($reference[$key])) {
                return;
            }

            $reference = &$reference[$key];
        }
    }

    private function buildLocalizedSlug(string $translatedTitle, string $sourceSlug, string $targetLocale): string
    {
        $candidate = trim($translatedTitle);
        $candidate = preg_replace('/^\[[A-Z0-9 _-]+\]\s*/u', '', $candidate) ?? $candidate;
        $candidate = strip_tags($candidate);

        if ($candidate === '') {
            $candidate = trim($sourceSlug);
        }

        if ($candidate === '') {
            $candidate = $targetLocale;
        }

        if (function_exists('iconv')) {
            $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $candidate);
            if (is_string($ascii) && trim($ascii) !== '') {
                $candidate = $ascii;
            }
        }

        $candidate = strtolower(trim($candidate));
        $candidate = preg_replace('/[^a-z0-9\-]+/', '-', $candidate) ?? $candidate;
        $candidate = preg_replace('/-+/', '-', $candidate) ?? $candidate;
        $candidate = trim($candidate, '-');

        if ($candidate === '') {
            $fallback = trim($sourceSlug);
            if ($fallback !== '' && !str_ends_with($fallback, '-' . $targetLocale)) {
                return $fallback . '-' . $targetLocale;
            }

            return $targetLocale;
        }

        return $candidate;
    }
}