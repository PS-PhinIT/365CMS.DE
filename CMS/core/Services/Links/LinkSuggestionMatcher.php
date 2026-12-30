<?php
/**
 * Findet in einem Text Stellen, die zu anderen Inhalten passen (4.4.2, V50-39). Reine Textarbeit ohne Datenbank.
 *
 * Verglichen werden Wortstämme: „Postfächer umziehen“ passt zum Titel „Postfach umziehen“. Es zählt die Stelle, nicht der ganze Text:
 * Alle Treffer eines Vorschlags liegen in demselben Absatz, und der vorgeschlagene Linktext steht wörtlich dort.
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

use CMS\Services\Content\Translation\EditorJsTextMap;
use CMS\VendorRegistry;

if (!defined('ABSPATH')) {
    exit;
}

final class LinkSuggestionMatcher
{
    public const int MIN_SCORE = 50;
    private const int KEYPHRASE = 100;
    private const int TITLE = 90;
    private const int MAX_PARTIAL = 80;
    private const int MAX_POSITIONS = 50;
    private const float MAX_SECONDS = 5.0;
    private const int MAX_ANCHOR_WORDS = 8;

    /** Sprache => Klasse des Stemmers und Datei der Stoppwörter in TNTSearch. */
    private const array LANGUAGES = [
        'de' => ['GermanStemmer', 'german'], 'en' => ['PorterStemmer', 'english'], 'fr' => ['FrenchStemmer', 'french'], 'it' => ['ItalianStemmer', 'italian'],
        'pl' => ['PolishStemmer', 'polish'], 'pt' => ['PortugueseStemmer', 'portuguese'], 'ru' => ['RussianStemmer', 'russian'], 'uk' => ['UkrainianStemmer', 'ukrainian'],
        'hr' => ['CroatianStemmer', 'croatian'],
    ];

    /** @var class-string|null */
    private readonly ?string $stemmer;
    /** @var array<string, true> */
    private readonly array $stopwords;
    /** @var array<array-key, array{phrase: list<string>, title: list<string>, words: array<string, true>}> */
    private array $candidates = [];
    /** @var array<string, int> Stamm => Anzahl der Kandidaten mit diesem Wort */
    private array $frequency = [];

    /** @param array<array-key, array{title: string, phrase?: string}> $candidates Kennung => Titel und Fokus-Keyphrase */
    public function __construct(string $locale, array $candidates)
    {
        VendorRegistry::instance()->loadPackage('assets-autoload');
        [$class, $file] = self::LANGUAGES[strtok(strtolower($locale), '-')] ?? ['', ''];
        $class = 'TeamTNT\\TNTSearch\\Stemmer\\' . $class;
        $this->stemmer = $file !== '' && class_exists($class) ? $class : null;
        $path = ABSPATH . 'assets/tntsearchsrc/Stopwords/' . $file . '.json';
        $words = $file !== '' && is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
        $this->stopwords = array_fill_keys(array_map(mb_strtolower(...), array_filter(is_array($words) ? $words : [], 'is_string')), true);

        foreach ($candidates as $id => $candidate) {
            // „Postfach umziehen: So geht es“ – als Wortfolge zählt der Teil vor dem Doppelpunkt.
            $head = preg_split('/\s*[:|–—?!]\s*|\s+-\s+/u', trim($candidate['title']), 2)[0] ?? '';
            $words = $this->keywords($this->tokens($candidate['title']));
            if ($words === []) {
                continue;
            }
            $this->candidates[$id] = ['phrase' => $this->phrase((string) ($candidate['phrase'] ?? '')), 'title' => $this->phrase($head), 'words' => $words];
            foreach ($words as $stem => $true) {
                $this->frequency[$stem] = ($this->frequency[$stem] ?? 0) + 1;
            }
        }
    }

    /**
     * Absätze eines gespeicherten Inhalts als reiner Text, ohne Überschriften, Programmcode und schon verlinkte Stellen.
     *
     * @return list<string>
     */
    public static function segments(string $content): array
    {
        $content = trim($content);
        if ($content === '') {
            return [];
        }
        $document = $content[0] === '{' ? json_decode($content, true, 64) : null;
        if (!is_array($document)) {
            return self::htmlSegments($content);
        }
        $segments = [];
        $document['blocks'] = array_values(array_filter(is_array($document['blocks'] ?? null) ? $document['blocks'] : [], static fn (mixed $block): bool => is_array($block) && !in_array($block['type'] ?? '', ['header', 'button', 'linkTool', 'embed', 'attaches'], true)));
        EditorJsTextMap::map($document, static function (string $text, bool $html) use (&$segments): string {
            array_push($segments, ...($html ? self::htmlSegments($text) : [trim($text)]));

            return $text;
        });

        return array_values(array_filter($segments, static fn (string $segment): bool => $segment !== ''));
    }

    /**
     * Beste Stelle je Kandidat, beste zuerst.
     *
     * @param list<string> $segments
     * @param list<array-key>|null $only nur diese Kandidaten
     * @return list<array{id: array-key, score: int, anchor: string, context: string}>
     */
    public function match(array $segments, ?array $only = null): array
    {
        $texts = [];
        $index = [];
        foreach ($segments as $number => $segment) {
            $texts[$number] = $this->tokens($segment);
            foreach ($texts[$number] as $position => [$stem]) {
                // Wiederholungen darüber hinaus bringen keine bessere Stelle, kosten aber je Kandidat Zeit.
                if (count($index[$stem][$number] ?? []) < self::MAX_POSITIONS) {
                    $index[$stem][$number][] = $position;
                }
            }
        }
        $found = [];
        $deadline = microtime(true) + self::MAX_SECONDS;
        foreach ($only !== null ? array_intersect_key($this->candidates, array_flip($only)) : $this->candidates as $id => $candidate) {
            if (microtime(true) > $deadline) {
                break;
            }
            $hit = null;
            foreach ([[$candidate['phrase'], self::KEYPHRASE], [$candidate['title'], self::TITLE]] as [$phrase, $score]) {
                $hit ??= $this->sequence($phrase, $score, $texts, $index);
            }
            $hit ??= $this->partial($candidate['words'], $texts, $index);
            if ($hit !== null) {
                [$number, $from, $to, $score] = $hit;
                $anchor = self::slice($segments[$number], $texts[$number], $from, $to);
                $found[] = ['id' => $id, 'score' => $score, 'anchor' => $anchor, 'context' => self::context($segments[$number], $texts[$number], $from, $to)];
            }
        }
        usort($found, static fn (array $a, array $b): int => [$b['score'], mb_strlen($b['anchor'])] <=> [$a['score'], mb_strlen($a['anchor'])]);

        return $found;
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /** @return list<string> */
    private static function htmlSegments(string $html): array
    {
        // Ein Zeichen, das kein Wort ist, trennt den Text vor und hinter einem Link: Die Stelle darf ihn nicht überspannen.
        $html = (string) preg_replace('#<(a|code|pre|kbd|h[1-6]|script|style)\b[^>]*>.*?</\1>#is', " \u{2063} ", $html);
        $parts = preg_split('#</?(?:p|div|li|ul|ol|br|td|th|tr|table|blockquote|figure|section|article)\b[^>]*>|\R{2,}|\x{2063}#iu', $html) ?: [];

        return array_values(array_filter(array_map(
            static fn (string $part): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($part), ENT_QUOTES | ENT_HTML5, 'UTF-8'))),
            $parts
        ), static fn (string $part): bool => $part !== ''));
    }

    /** @return list<array{0: string, 1: int, 2: int, 3: string}> Stamm, Beginn und Länge in Bytes, Wort klein */
    private function tokens(string $text): array
    {
        $tokens = [];
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $words, PREG_OFFSET_CAPTURE);
        foreach ($words[0] ?? [] as [$word, $offset]) {
            $lower = mb_strtolower($word);
            // Kennungen wie „M365“ oder „DKIM“ sind keine Wörter mit Endung.
            $plain = mb_strlen($lower) < 4 || preg_match('/\d/', $lower) === 1 || $this->stemmer === null;
            $tokens[] = [$plain ? $lower : (string) $this->stemmer::stem($lower), $offset, strlen($word), $lower];
        }

        return $tokens;
    }

    /** @param list<array{0: string, 1: int, 2: int, 3: string}> $tokens @return array<string, true> Stämme ohne Stoppwörter */
    private function keywords(array $tokens): array
    {
        $words = [];
        foreach ($tokens as [$stem, , , $lower]) {
            if (mb_strlen($lower) >= 2 && !isset($this->stopwords[$lower]) && preg_match('/^\d{1,3}$/', $lower) !== 1) {
                $words[$stem] = true;
            }
        }

        return $words;
    }

    /** @return list<string> Stämme in Reihenfolge; leer, wenn die Wortfolge zu lang oder zu beliebig ist */
    private function phrase(string $text): array
    {
        $tokens = $this->tokens($text);
        $words = $this->keywords($tokens);
        // Ein einzelnes kurzes Wort träfe überall.
        $enough = count($words) > 1 || (count($words) === 1 && mb_strlen((string) array_key_first($words)) >= 4);

        return $enough && count($tokens) <= self::MAX_ANCHOR_WORDS ? array_column($tokens, 0) : [];
    }

    /**
     * @param list<string> $phrase
     * @return array{0: int, 1: int, 2: int, 3: int}|null Absatz, erstes und letztes Wort, Wertung
     */
    private function sequence(array $phrase, int $score, array $texts, array $index): ?array
    {
        $length = count($phrase);
        foreach ($length > 0 ? ($index[$phrase[0]] ?? []) : [] as $number => $positions) {
            foreach ($positions as $from) {
                if (array_column(array_slice($texts[$number], $from, $length), 0) === $phrase) {
                    return [$number, $from, $from + $length - 1, $score];
                }
            }
        }

        return null;
    }

    /**
     * Ein Teil der Titelwörter in einem Absatz, seltene Wörter zählen mehr. Der Linktext ist die dichteste Stelle.
     *
     * @param array<string, true> $words
     * @return array{0: int, 1: int, 2: int, 3: int}|null
     */
    private function partial(array $words, array $texts, array $index): ?array
    {
        if (count($words) < 2) {
            return null;
        }
        $total = count($this->candidates);
        $weights = [];
        foreach ($words as $stem => $true) {
            $weights[(string) $stem] = log(1 + $total / ($this->frequency[$stem] ?? 1));
        }
        $segments = [];
        foreach ($weights as $stem => $weight) {
            foreach (array_keys($index[$stem] ?? []) as $number) {
                $segments[$number] = ($segments[$number] ?? 0) + $weight;
            }
        }
        if ($segments === []) {
            return null;
        }
        arsort($segments);
        $number = (int) array_key_first($segments);
        $score = (int) round(self::MAX_PARTIAL * $segments[$number] / array_sum($weights));
        $positions = [];
        foreach ($weights as $stem => $weight) {
            foreach ($index[$stem][$number] ?? [] as $position) {
                $positions[$position] = [(string) $stem, $weight];
            }
        }
        if ($score < self::MIN_SCORE || count(array_unique(array_column($positions, 0))) < 2) {
            return null;
        }
        ksort($positions);
        $best = null;
        $bestWeight = 0.0;
        $order = array_keys($positions);
        foreach ($order as $start => $from) {
            $seen = [];
            foreach (array_slice($order, $start) as $to) {
                // Höchstens zwei fremde Wörter zwischen zwei Treffern und kein Satzende dazwischen.
                if ($to - $from >= self::MAX_ANCHOR_WORDS || ($seen !== [] && $to - $last > 3)) {
                    break;
                }
                $last = $to;
                $seen[$positions[$to][0]] = $positions[$to][1];
                $weight = array_sum($seen) - ($to - $from) * 0.01;
                if ($weight > $bestWeight) {
                    [$best, $bestWeight] = [[$from, $to], $weight];
                }
            }
        }

        return $best !== null ? [$number, $best[0], $best[1], $score] : null;
    }

    /** @param list<array{0: string, 1: int, 2: int, 3: string}> $tokens */
    private static function slice(string $text, array $tokens, int $from, int $to): string
    {
        return substr($text, $tokens[$from][1], $tokens[$to][1] + $tokens[$to][2] - $tokens[$from][1]);
    }

    /** @param list<array{0: string, 1: int, 2: int, 3: string}> $tokens */
    private static function context(string $text, array $tokens, int $from, int $to): string
    {
        $first = max(0, $from - 8);
        $last = min(count($tokens) - 1, $to + 8);

        return ($first > 0 ? '… ' : '') . self::slice($text, $tokens, $first, $last) . ($last < count($tokens) - 1 ? ' …' : '');
    }
}
