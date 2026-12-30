<?php
declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\AuditLogger;
use CMS\Database;
use CMS\PlainText;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Fachglossar für Übersetzungen (4.4.2, V50-44): Begriffe, die immer gleich oder gar nicht übersetzt werden.
 *
 * Übersetzungsdienste bekommen den festgelegten Begriff als gesperrten Text, KI-Dienste eine Liste im Auftrag, Übersetzungsbüros
 * einen Hinweis in der XLIFF-Datei. Die Liste steht in einer Einstellung ohne Autoload: Sie wird nur beim Übersetzen geladen.
 */
final class TranslationGlossary
{
    public const int MAX_TERMS = 1000;
    public const int MAX_SOURCE = 120;
    public const int MAX_TARGET = 200;
    public const int MAX_NOTE = 500;
    private const string GROUP = 'translation.glossary';
    private const string KEY = 'terms';
    /**
     * Stellen, in denen ein Begriff kein Wort des Textes ist (4.4.6): Webadressen, E-Mail-Adressen, Domains und Shortcodes. Ohne
     * Satzzeichen am Ende; bei Domains entscheidet eine kleingeschriebene Schreibweise, ein Pfad oder eine gängige Endung, damit ein
     * fehlendes Leerzeichen nach dem Satzpunkt („Ende.Schulung“) keine Adresse ergibt.
     */
    private const string ADDRESS = '(?-i:'
        . '(?i:https?://|(?<![\p{L}\p{N}])www\.)' . self::ADDRESS_CHARACTER . '+(?<![.,;:!?)])'
        . '|(?<![\p{L}\p{N}._%+-])[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+'
        . '|(?<![\p{L}\p{N}_@.-])(?:'
            . '(?:[\p{L}\p{N}-]+\.)+[a-z]{2,}/(?:' . self::ADDRESS_CHARACTER . '*(?<![.,;:!?)]))?'
            . '|(?:[\p{Ll}\p{N}-]+\.)+[a-z]{2,}(?![\p{L}\p{N}_-])'
            . '|(?:[\p{L}\p{N}-]+\.)+(?:de|com|org|net|eu|at|ch|info|io|biz)(?![\p{L}\p{N}_-])'
        . ')'
        . '|\[/?[a-z][a-z0-9]*(?:[-_][a-z0-9]+)+\s*/?\]'
        . '|\[[a-z][a-z0-9_-]*(?:\s+[a-z][a-z0-9_-]*\s*=\s*(?:"[^"]*"|\'[^\']*\'|&quot;(?:(?!&quot;).)*&quot;|[^\s\]"\'&]+))+\s*/?\]'
        . ')';
    /** Ein Zeichen einer Adresse, auch in HTML: `&` und `&amp;` gehören dazu, `&nbsp;` oder `&quot;` beenden sie. */
    private const string ADDRESS_CHARACTER = '(?:[^\s<>"\'\[\]„“”»«&]|&(?!(?!amp;)\#?\w+;))';

    private static ?self $instance = null;

    /** @var array<string, array{source: string, case: bool, keep: bool, note: string, targets: array<string, string>}>|null */
    private ?array $terms = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    // ── Liste ───────────────────────────────────────────────────────────────

    /** @return array<string, array{source: string, case: bool, keep: bool, note: string, targets: array<string, string>}> Kennung => Begriff, nach Name */
    public function terms(): array
    {
        if ($this->terms !== null) {
            return $this->terms;
        }
        $terms = [];
        $stored = SettingsService::getInstance()->get(self::GROUP, self::KEY, []);
        foreach (is_array($stored) ? $stored : [] as $id => $term) {
            if (is_array($term) && is_string($term['source'] ?? null) && $term['source'] !== '') {
                $terms[(string) $id] = [
                    'source' => $term['source'],
                    'case' => !empty($term['case']),
                    'keep' => !empty($term['keep']),
                    'note' => (string) ($term['note'] ?? ''),
                    'targets' => array_filter(is_array($term['targets'] ?? null) ? $term['targets'] : [], static fn (mixed $value): bool => is_string($value) && $value !== ''),
                ];
            }
        }
        uasort($terms, static fn (array $a, array $b): int => strcmp(self::fold($a['source']), self::fold($b['source'])));

        return $this->terms = $terms;
    }

    /**
     * Neu aus der Datenbank: Die Einstellungen dieser Anfrage können vor der Änderung eines anderen Kontos geladen worden sein.
     *
     * @return array<string, array{source: string, case: bool, keep: bool, note: string, targets: array<string, string>}>
     */
    public function refresh(): array
    {
        \CMS\Services\OptionStore::getInstance()->flush();
        $this->terms = null;

        return $this->terms();
    }

    /**
     * Begriff anlegen (`$id` '') oder ändern.
     *
     * @param array<string, mixed> $input source, case, keep, note, targets (Sprache => Text)
     * @return array{success: bool, error?: string, message?: string}
     */
    public function save(string $id, array $input, int $userId): array
    {
        return $this->change(function (array $terms) use ($id, $input): array|string {
            if ($id !== '' && !isset($terms[$id])) {
                return 'Diesen Begriff gibt es nicht mehr.';
            }
            $term = self::clean($input, $terms[$id]['targets'] ?? []);
            if (is_string($term)) {
                return $term;
            }
            if (!in_array(self::find($terms, $term['source']), [null, $id], true)) {
                return sprintf('Den Begriff „%s“ gibt es schon.', $term['source']);
            }
            if ($id === '' && count($terms) >= self::MAX_TERMS) {
                return sprintf('Das Glossar fasst höchstens %d Begriffe.', self::MAX_TERMS);
            }
            $terms[$id !== '' ? $id : self::newId($terms)] = $term;

            return $terms;
        }, 'Begriff gespeichert.', $userId);
    }

    /** @return array{success: bool, error?: string, message?: string} */
    public function delete(string $id, int $userId): array
    {
        return $this->change(static function (array $terms) use ($id): array|string {
            if (!isset($terms[$id])) {
                return 'Diesen Begriff gibt es nicht mehr.';
            }
            unset($terms[$id]);

            return $terms;
        }, 'Begriff gelöscht.', $userId);
    }

    /**
     * Begriffe aus einer Tabelle übernehmen: vorhandene ändern, neue anlegen, nichts löschen. Bei einem Fehler bleibt alles, wie es ist.
     *
     * @param array<int, array<string, string>> $rows Zeile => source, case, keep, note und eine Spalte je Sprache
     * @return array{success: bool, error?: string, message?: string}
     */
    public function import(array $rows, int $userId): array
    {
        $added = 0;
        $changed = 0;
        $result = $this->change(static function (array $terms) use ($rows, &$added, &$changed): array|string {
            $ids = [];
            foreach ($terms as $id => $term) {
                $ids[self::fold($term['source'])] = $id;
            }
            foreach ($rows as $line => $row) {
                $id = $ids[self::fold(self::line($row['source'] ?? '', self::MAX_SOURCE))] ?? null;
                $before = $id !== null ? $terms[$id] : ['case' => false, 'keep' => false, 'note' => '', 'targets' => []];
                // Fehlende Spalten ändern nichts.
                $term = self::clean([
                    'source' => $row['source'] ?? '',
                    'case' => isset($row['case']) ? self::yes($row['case']) : $before['case'],
                    'keep' => isset($row['keep']) ? self::yes($row['keep']) : $before['keep'],
                    'note' => $row['note'] ?? $before['note'],
                    // Eine leere Zelle löscht keine Übersetzung.
                    'targets' => array_filter(array_intersect_key($row, array_flip(self::locales())), static fn (string $value): bool => trim($value) !== ''),
                ], $before['targets']);
                if (is_string($term)) {
                    return sprintf('Zeile %d: %s', $line, $term);
                }
                if ($id === null) {
                    $id = self::newId($terms);
                    $ids[self::fold($term['source'])] = $id;
                    $added++;
                } elseif ($term !== $terms[$id]) {
                    $changed++;
                }
                $terms[$id] = $term;
            }

            return count($terms) > self::MAX_TERMS ? sprintf('Das Glossar fasst höchstens %d Begriffe.', self::MAX_TERMS) : $terms;
        }, '', $userId);

        return $result['success'] ? ['success' => true, 'message' => sprintf('Glossar eingelesen: %d neu, %d geändert.', $added, $changed)] : $result;
    }

    /** @return list<string> Zielsprachen des Glossars */
    public static function locales(): array
    {
        return ['en', ...LocaleRegistry::additional()];
    }

    // ── Anwenden ────────────────────────────────────────────────────────────

    /**
     * Regeln einer Sprache, längste Begriffe zuerst.
     *
     * @return list<array{source: string, target: string, case: bool, note: string}>
     */
    public function rules(string $locale): array
    {
        $rules = [];
        foreach ($this->terms() as $term) {
            $target = $term['keep'] ? $term['source'] : ($term['targets'][$locale] ?? '');
            if ($target !== '') {
                $rules[] = ['source' => $term['source'], 'target' => $target, 'case' => $term['case'], 'note' => $term['note']];
            }
        }
        usort($rules, static fn (array $a, array $b): int => mb_strlen($b['source']) <=> mb_strlen($a['source']));

        return $rules;
    }

    /**
     * Regeln, deren Begriff in einem Text als ganzes Wort vorkommt. Adressen und Shortcodes zählen nicht (4.4.6), außer der Begriff
     * ist selbst die ganze Adresse oder enthält sie („Booking.com Partner“).
     *
     * @param list<array{source: string, target: string, case: bool, note: string}> $rules
     * @return list<array{source: string, target: string, case: bool, note: string}>
     */
    public static function matching(array $rules, string $plainText): array
    {
        $sources = [];
        foreach ($rules as $rule) {
            $sources[self::fold($rule['source'])] = true;
        }
        $keep = static fn (array $match): string => isset($sources[self::fold((string) preg_replace('/\s+/u', ' ', $match[0]))]) ? $match[0] : '|';
        $plainText = preg_replace_callback('#' . self::addresses(array_column($rules, 'case', 'source')) . '#su', $keep, $plainText) ?? $plainText;
        $folded = self::fold((string) preg_replace('/\s+/u', ' ', $plainText));

        return array_values(array_filter($rules, static fn (array $rule): bool => str_contains($folded, self::fold($rule['source']))
            && preg_match(self::pattern([$rule['source'] => $rule['case']]), $plainText) === 1));
    }

    /**
     * Begriffe in einem HTML-Text ersetzen, nicht in Tags, gesperrten Stellen (`data-cms-code`), Adressen und Shortcodes.
     *
     * @param list<array{source: string, target: string, case: bool, note: string}> $rules
     * @param callable(string): string $replace bekommt den festgelegten Begriff als HTML-Text
     */
    public static function replace(string $html, array $rules, callable $replace): string
    {
        $rules = self::matching($rules, html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($rules === []) {
            return $html;
        }
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
        $sources = [];
        $exact = [];
        $folded = [];
        foreach ($rules as $rule) {
            $source = $escape($rule['source']);
            $sources[$source] = $rule['case'];
            $exact[$source] = $escape($rule['target']);
            if (!$rule['case']) {
                $folded[self::fold($source)] ??= $escape($rule['target']);
            }
        }
        $pattern = self::pattern($sources);
        $parts = preg_split('#(<span\b[^>]*\bdata-cms-code="\d+"[^>]*>.*?</span>|<[a-z/!][^>]*>|' . self::addresses($sources) . ')#isu', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts !== false ? $parts : [] as $index => $part) {
            // Ungerade Stücke bleiben, außer sie sind selbst ein Begriff, etwa „node.js“.
            if ($part !== '' && ($index % 2 === 0 || ($part[0] !== '<' && preg_match($pattern, $part, $whole) === 1 && $whole[0] === $part))) {
                $parts[$index] = preg_replace_callback($pattern, static function (array $match) use ($replace, $exact, $folded): string {
                    $found = (string) preg_replace('/\s+/u', ' ', $match[0]);

                    return $replace($exact[$found] ?? $folded[self::fold($found)] ?? $found);
                }, $part) ?? $part;
            }
        }

        return $parts !== false ? implode('', $parts) : $html;
    }

    /**
     * Muster für Adressen, davor Begriffe, die eine Adresse nur enthalten: Sie blieben sonst zerteilt und ohne Treffer.
     *
     * @param array<string, bool> $sources
     */
    private static function addresses(array $sources): string
    {
        $longer = array_filter(
            $sources,
            static fn (string|int $source): bool => preg_match('#' . self::ADDRESS . '#su', (string) $source, $match) === 1 && $match[0] !== (string) $source,
            ARRAY_FILTER_USE_KEY
        );

        return ($longer !== [] ? '(?-i:' . self::words($longer) . ')|' : '') . self::ADDRESS;
    }

    /** @param array<string, bool> $sources Begriff => Schreibweise genau beachten; Reihenfolge = Vorrang */
    private static function pattern(array $sources): string
    {
        return '/' . self::words($sources) . '/u';
    }

    /** @param array<string, bool> $sources */
    private static function words(array $sources): string
    {
        $alternatives = [];
        foreach ($sources as $source => $case) {
            $quoted = str_replace(' ', '\s+', preg_quote((string) $source, '/'));
            $alternatives[] = $case ? $quoted : '(?i:' . $quoted . ')';
        }

        return '(?<![\p{L}\p{N}_&])(?:' . implode('|', $alternatives) . ')(?![\p{L}\p{N}_])';
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /**
     * Liste unter einer Sperre neu lesen, ändern und speichern: Zwei gleichzeitige Änderungen überschreiben sich nicht.
     *
     * @param callable(array<string, array<string, mixed>>): (array<string, array<string, mixed>>|string) $change neue Liste oder Fehlertext
     * @return array{success: bool, error?: string, message?: string}
     */
    private function change(callable $change, string $message, int $userId): array
    {
        $db = Database::instance();
        $lock = substr('365cms_glossary_' . hash('sha256', DB_NAME . $db->getPrefix()), 0, 60);
        if ((int) $db->get_var('SELECT GET_LOCK(?, 5)', [$lock]) !== 1) {
            return ['success' => false, 'error' => 'Das Glossar wird gerade geändert. Bitte erneut versuchen.'];
        }
        try {
            $terms = $change($this->refresh());
            if (is_string($terms)) {
                return ['success' => false, 'error' => $terms];
            }
            $this->terms = null;
            if (!SettingsService::getInstance()->set(self::GROUP, self::KEY, $terms)) {
                return ['success' => false, 'error' => 'Speichern fehlgeschlagen. Bitte erneut versuchen.'];
            }
        } finally {
            $db->get_var('SELECT RELEASE_LOCK(?)', [$lock]);
        }
        AuditLogger::instance()->log(AuditLogger::CAT_SETTING, 'translations.glossary', 'Fachglossar geändert.', 'settings', null, ['terms' => count($terms), 'user_id' => $userId]);

        return ['success' => true, 'message' => $message];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $targets gespeicherte Übersetzungen; abgeschaltete Sprachen und nicht gesendete Felder bleiben
     * @return array{source: string, case: bool, keep: bool, note: string, targets: array<string, string>}|string
     */
    private static function clean(array $input, array $targets): array|string
    {
        $source = self::line($input['source'] ?? '', self::MAX_SOURCE + 1);
        if (mb_strlen($source) > self::MAX_SOURCE || mb_strlen($source) < 2 || preg_match('/[\p{L}\p{N}]/u', $source) !== 1) {
            return sprintf('Bitte einen Begriff mit 2 bis %d Zeichen angeben.', self::MAX_SOURCE);
        }
        foreach (self::locales() as $locale) {
            if (is_string($input['targets'][$locale] ?? null)) {
                $targets[$locale] = self::line($input['targets'][$locale], self::MAX_TARGET);
            }
        }
        $targets = array_filter($targets, static fn (string $value): bool => $value !== '');
        ksort($targets);
        if (empty($input['keep']) && $targets === []) {
            return sprintf('Bitte für „%s“ eine Übersetzung eintragen oder „Nicht übersetzen“ wählen.', $source);
        }

        return ['source' => $source, 'case' => !empty($input['case']), 'keep' => !empty($input['keep']), 'note' => self::line($input['note'] ?? '', self::MAX_NOTE), 'targets' => $targets];
    }

    private static function line(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim((string) preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', PlainText::stripTags($value))), 0, $max) : '';
    }

    private static function yes(string $value): bool
    {
        return in_array(self::fold(trim($value)), ['1', 'ja', 'j', 'yes', 'y', 'x', 'true', 'wahr'], true);
    }

    private static function fold(string $value): string
    {
        return mb_strtolower($value, 'UTF-8');
    }

    /** @param array<string, array<string, mixed>> $terms */
    private static function find(array $terms, string $source): ?string
    {
        foreach ($terms as $id => $term) {
            if (self::fold($term['source']) === self::fold($source)) {
                return (string) $id;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $terms */
    private static function newId(array $terms): string
    {
        do {
            // Beginnt mit einem Buchstaben: PHP macht aus reinen Ziffern sonst eine Zahl als Schlüssel.
            $id = 't' . bin2hex(random_bytes(5));
        } while (isset($terms[$id]));

        return $id;
    }
}
