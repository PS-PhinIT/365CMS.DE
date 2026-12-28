<?php
declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'CMS' . DIRECTORY_SEPARATOR);

require ABSPATH . 'core/Services/AI/AiProviderInterface.php';
if (is_file(ABSPATH . 'core/Services/AI/AiCallBudget.php')) {
    require ABSPATH . 'core/Services/AI/AiCallBudget.php';
}
require ABSPATH . 'core/Services/AI/Providers/AbstractPromptingAiProvider.php';
require ABSPATH . 'core/Services/AI/EditorJsTranslationPipeline.php';

use CMS\Services\AI\AiProviderInterface;
use CMS\Services\AI\EditorJsTranslationPipeline;
use CMS\Services\AI\Providers\AbstractPromptingAiProvider;

final class IndexedEditorJsTranslationTestProvider extends AbstractPromptingAiProvider
{
    public function __construct()
    {
        parent::__construct('indexed-test', 'Indexed Test Provider', 'test-model');
    }

    public function complete(array $messages, array $options = []): string
    {
        return '';
    }

    public function translateBatch(array $segments, array $context = []): array
    {
        return $this->parseResponse(
            '{"translations":[{"index":1,"translation":"two"},{"index":0,"translation":"one"}]}',
            $segments
        );
    }

    /** @param list<string> $segments @return list<string> */
    public function parseResponse(string $response, array $segments): array
    {
        return $this->extractTranslationsFromResponse($response, $segments);
    }
}

final class EditorJsTranslationBatchTestProvider implements AiProviderInterface
{
    /** @var list<list<string>> */
    public array $batches = [];

    public function getSlug(): string
    {
        return 'test';
    }

    public function getLabel(): string
    {
        return 'Test Provider';
    }

    public function isMock(): bool
    {
        return true;
    }

    public function getDefaultModel(): string
    {
        return 'test-model';
    }

    public function complete(array $messages, array $options = []): string
    {
        return '';
    }

    public function translateBatch(array $segments, array $context = []): array
    {
        $this->batches[] = $segments;

        return array_map(static fn (string $segment): string => 'EN ' . $segment, $segments);
    }
}

/** @throws RuntimeException */
function aiEditorJsTranslationAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$provider = new EditorJsTranslationBatchTestProvider();
$indexedTranslations = (new IndexedEditorJsTranslationTestProvider())->translateBatch(['eins', 'zwei']);
aiEditorJsTranslationAssert($indexedTranslations === ['one', 'two'], 'Indexierte Live-Provider-Antworten müssen in Segmentreihenfolge übernommen werden.');
$oneBasedTranslations = (new IndexedEditorJsTranslationTestProvider())->parseResponse(
    '[{"index":2,"translation":"two"},{"index":1,"translation":"one"}]',
    ['eins', 'zwei']
);
aiEditorJsTranslationAssert($oneBasedTranslations === ['one', 'two'], '1-basierte indexierte Provider-Antworten müssen deterministisch normalisiert werden.');
$blocks = [];
for ($index = 0; $index < 5; $index++) {
    $blocks[] = [
        'type' => 'paragraph',
        'data' => ['text' => str_repeat((string) ($index + 1), 1000)],
    ];
}

$result = EditorJsTranslationPipeline::getInstance()->translate(
    [
        'title' => 'Langer Testartikel',
        'source_locale' => 'de',
        'target_locale' => 'en',
        'editor_data' => ['blocks' => $blocks],
    ],
    $provider,
    [
        'supported_block_types' => ['paragraph'],
        'preserve_unsupported_blocks' => true,
    ]
);

aiEditorJsTranslationAssert(count($provider->batches) === 3, 'Große Übersetzungen müssen in konservative Provider-Batches aufgeteilt werden.');
aiEditorJsTranslationAssert(($result['stats']['translation_batches'] ?? 0) === 3, 'Die Batch-Anzahl fehlt in den Übersetzungsstatistiken.');
aiEditorJsTranslationAssert(($result['stats']['translated_segments'] ?? 0) === 6, 'Alle Textsegmente einschließlich Titel müssen übersetzt werden.');
aiEditorJsTranslationAssert(($result['title'] ?? '') === 'EN Langer Testartikel', 'Der Titel wurde nicht aus dem ersten Batch übernommen.');

foreach ($provider->batches as $batch) {
    $characterCount = array_sum(array_map(
        static fn (string $text): int => function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text),
        $batch
    ));
    aiEditorJsTranslationAssert($characterCount <= 2400, 'Ein Übersetzungs-Batch überschreitet die sichere Zeichengrenze.');
}

foreach ($result['editor_data']['blocks'] ?? [] as $index => $block) {
    aiEditorJsTranslationAssert(
        ($block['data']['text'] ?? '') === 'EN ' . str_repeat((string) ($index + 1), 1000),
        'Block ' . $index . ' wurde nicht in der ursprünglichen Reihenfolge übernommen.'
    );
}

$longSegmentProvider = new EditorJsTranslationBatchTestProvider();
$longSegmentResult = EditorJsTranslationPipeline::getInstance()->translate(
    ['editor_data' => ['blocks' => [['type' => 'paragraph', 'data' => ['text' => str_repeat('y', 2401)]]]]],
    $longSegmentProvider,
    ['supported_block_types' => ['paragraph']]
);
aiEditorJsTranslationAssert(
    ($longSegmentResult['editor_data']['blocks'][0]['data']['text'] ?? '') === 'EN ' . str_repeat('y', 2401)
        && count($longSegmentProvider->batches) === 1,
    'Ein Einzelsegment über dem Batch-Limit muss allein übersetzt werden.'
);

// Einzelsegmente bis MAX_SINGLE_SEGMENT_CHARACTERS gehen allein an den Provider; erst darüber wird abgelehnt.
$maxSingleSegmentCharacters = (int) (new ReflectionClassConstant(EditorJsTranslationPipeline::class, 'MAX_SINGLE_SEGMENT_CHARACTERS'))->getValue();
$oversizedSegmentRejected = false;
try {
    EditorJsTranslationPipeline::getInstance()->translate(
        [
            'editor_data' => [
                'blocks' => [[
                    'type' => 'paragraph',
                    'data' => ['text' => str_repeat('x', $maxSingleSegmentCharacters + 1)],
                ]],
            ],
        ],
        new EditorJsTranslationBatchTestProvider(),
        ['supported_block_types' => ['paragraph']]
    );
} catch (InvalidArgumentException) {
    $oversizedSegmentRejected = true;
}
aiEditorJsTranslationAssert($oversizedSegmentRejected, 'Ein übergroßes einzelnes Übersetzungssegment wurde nicht abgelehnt.');

// Audit 4.3.6 (AIHUB-08): Ein Modell, das den Quelltext zurückgibt, löste vorher je Segment einen Einzel-Retry aus
// (300 Absätze: 25 Batches + 300 Einzelaufrufe). Jetzt: Stapel bis 40 Segmente, ein Wiederholungsaufruf je Batch,
// höchstens 3 × geplante Batches und höchstens 40 Aufrufe je Übersetzung.
final class EditorJsTranslationEchoTestProvider implements AiProviderInterface
{
    /** @var list<list<string>> */
    public array $batches = [];
    /** Anzahl der ersten Aufrufe, die mit einer unvollständigen Antwort scheitern (Halbierungspfad). */
    public int $failFirst = 0;

    public function getSlug(): string { return 'echo'; }
    public function getLabel(): string { return 'Echo'; }
    public function isMock(): bool { return true; }
    public function getDefaultModel(): string { return 'echo'; }
    public function complete(array $messages, array $options = []): string { return ''; }

    public function translateBatch(array $segments, array $context = []): array
    {
        $this->batches[] = $segments;
        if ($this->failFirst > 0) {
            --$this->failFirst;
            throw new RuntimeException('AI-Provider-Antwort verletzt den Übersetzungs-Batch-Vertrag (erwartet: ' . count($segments) . ', erhalten: 0).');
        }

        return array_values($segments);
    }
}

$echoBlocks = [];
for ($index = 0; $index < 300; $index++) {
    $echoBlocks[] = ['type' => 'paragraph', 'data' => ['text' => 'Absatz Nummer ' . $index . ' mit deutschem Text']];
}
$echoProvider = new EditorJsTranslationEchoTestProvider();
$echoResult = EditorJsTranslationPipeline::getInstance()->translate(
    ['editor_data' => ['blocks' => $echoBlocks]],
    $echoProvider,
    ['supported_block_types' => ['paragraph']]
);
$echoPlanned = (int) ($echoResult['stats']['planned_batches'] ?? 0);
$echoCalls = count($echoProvider->batches);
aiEditorJsTranslationAssert($echoPlanned > 0 && $echoPlanned <= 10, '300 kurze Absätze müssen zu wenigen Stapeln gebündelt werden (geplant: ' . $echoPlanned . ').');
aiEditorJsTranslationAssert($echoCalls <= min(40, 3 * $echoPlanned), '300 Absätze mit Echo-Antwort lösten ' . $echoCalls . ' Provider-Aufrufe aus (Grenze ' . min(40, 3 * $echoPlanned) . ').');
aiEditorJsTranslationAssert($echoCalls === 2 * $echoPlanned, 'Unübersetzte Segmente müssen je Batch genau einmal gemeinsam wiederholt werden (Aufrufe: ' . $echoCalls . ').');
$retryBatches = array_slice($echoProvider->batches, 1, 1);
aiEditorJsTranslationAssert(count($retryBatches[0] ?? []) > 1, 'Die Wiederholung unübersetzter Segmente muss als ein Aufruf je Batch erfolgen, nicht je Segment.');
aiEditorJsTranslationAssert(($echoResult['stats']['translation_batches'] ?? 0) === $echoCalls, 'Die Statistik muss jeden Provider-Aufruf zählen.');
aiEditorJsTranslationAssert(($echoResult['editor_data']['blocks'][299]['data']['text'] ?? '') === 'Absatz Nummer 299 mit deutschem Text', 'Unverändert zurückgegebene Segmente müssen erhalten bleiben.');

// Plan über 40 Aufrufe: Abbruch vor dem ersten Provider-Aufruf.
$tinyRows = [];
for ($row = 0; $row < 500; $row++) {
    $tinyRows[] = ['a' . $row, 'b' . $row, 'c' . $row, 'd' . $row];
}
$tinyProvider = new EditorJsTranslationEchoTestProvider();
$tooManyCallsRejected = false;
try {
    EditorJsTranslationPipeline::getInstance()->translate(
        ['editor_data' => ['blocks' => [['type' => 'table', 'data' => ['content' => $tinyRows]]]]],
        $tinyProvider,
        ['supported_block_types' => ['table']]
    );
} catch (InvalidArgumentException $e) {
    $tooManyCallsRejected = str_contains($e->getMessage(), 'Provider-Aufrufe');
}
aiEditorJsTranslationAssert($tooManyCallsRejected && $tinyProvider->batches === [], 'Eine Übersetzung mit mehr als 40 geplanten Aufrufen muss vor dem ersten Provider-Aufruf abgelehnt werden (Aufrufe: ' . count($tinyProvider->batches) . ').');

// Halbieren nach unvollständiger Antwort bleibt innerhalb der Grenze und lässt den späteren Batches ihre Aufrufe.
$splitProvider = new EditorJsTranslationEchoTestProvider();
$splitProvider->failFirst = 100;
$splitBlocks = [];
for ($index = 0; $index < 80; $index++) {
    $splitBlocks[] = ['type' => 'paragraph', 'data' => ['text' => 'Kurz ' . $index]];
}
$splitFailed = false;
try {
    EditorJsTranslationPipeline::getInstance()->translate(['editor_data' => ['blocks' => $splitBlocks]], $splitProvider, ['supported_block_types' => ['paragraph']]);
} catch (RuntimeException) {
    $splitFailed = true;
}
aiEditorJsTranslationAssert($splitFailed && count($splitProvider->batches) <= 6, 'Dauerhaft unvollständige Antworten dürfen höchstens 3 × geplante Batches auslösen (Aufrufe: ' . count($splitProvider->batches) . ').');

$recoverProvider = new EditorJsTranslationEchoTestProvider();
$recoverProvider->failFirst = 1;
$recoverResult = EditorJsTranslationPipeline::getInstance()->translate(['editor_data' => ['blocks' => $splitBlocks]], $recoverProvider, ['supported_block_types' => ['paragraph']]);
aiEditorJsTranslationAssert(
    count($recoverProvider->batches) === 4 && ($recoverResult['editor_data']['blocks'][79]['data']['text'] ?? '') === 'Kurz 79',
    'Nach einer unvollständigen Antwort muss der Batch halbiert und der zweite Batch trotzdem übersetzt werden (Aufrufe: ' . count($recoverProvider->batches) . ').'
);

$executionServiceSource = (string) file_get_contents(ABSPATH . 'core/Services/AI/AiExecutionService.php');
aiEditorJsTranslationAssert(str_contains($executionServiceSource, 'übersetzungs-batch-vertrag'), 'Ungültige Übersetzungsbatches lösen keinen zentralen Retry-/Fallback-Pfad aus.');

echo "AI EditorJS translation batching tests passed.\n";
