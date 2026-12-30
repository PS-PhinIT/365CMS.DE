<?php
declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\AuditLogger;
use CMS\Services\Content\ChangeSource;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\SEOService;
use CMS\Services\TranslationStatusService;
use CMS\Version;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Inhalte als XLIFF an Übersetzungsbüros geben und die Übersetzungen wieder einlesen (4.4.2, V50-44).
 *
 * Eingelesen wird über dieselben Wege wie im Editor: mit Rechteprüfung, Bereinigung und Verlauf. Ohne ausdrückliche Wahl ändert ein
 * Import nichts, was Besucher schon sehen.
 */
final class XliffExchangeService
{
    public const int MAX_CONTENTS = 100;
    public const int MAX_BYTES = 20 * 1024 * 1024;
    public const string METHOD = 'xliff';
    private const int MAX_UNITS = 50_000;
    private const int IMPORT_SECONDS = 90;
    /** Übersetzbare SEO-Angaben aus `seo_meta`; Titel und Beschreibung stehen am Inhalt. */
    private const array SOCIAL_FIELDS = ['og_title', 'og_description', 'twitter_title', 'twitter_description'];

    private readonly TranslationEditorService $editor;
    private readonly TranslationRepository $repository;

    public function __construct()
    {
        $this->editor = TranslationEditorService::getInstance();
        $this->repository = TranslationRepository::getInstance();
    }

    /** Steht diese Fassung in den Spalten des Inhalts (Englisch bei Beiträgen, Seiten und Einträgen)? */
    public static function usesColumns(string $type, string $locale): bool
    {
        return $locale === 'en' && isset(TranslationRepository::TYPES[$type]) && !TranslationRepository::isTableOnly($type);
    }

    public static function supports(string $type, string $locale): bool
    {
        return self::usesColumns($type, $locale) || TranslationRepository::storesLocale($type, $locale);
    }

    // ── Ausgabe ─────────────────────────────────────────────────────────────

    /**
     * @param list<array{0: string, 1: int}> $contents Typ und ID; Inhalte ohne Recht oder ohne Text fallen weg
     * @return array{xml: string, count: int}
     */
    public function export(array $contents, string $locale): array
    {
        $rules = TranslationGlossary::getInstance()->rules($locale);
        $files = [];
        foreach (array_slice($contents, 0, self::MAX_CONTENTS) as [$type, $id]) {
            $entity = self::supports($type, $locale) && TranslationEditorService::canEdit($type, $id) ? $this->editor->entity($type, $id) : null;
            if ($entity === null) {
                continue;
            }
            $texts = $this->texts($type, $entity, $locale);
            $existing = $this->existing($type, $entity, $locale);
            $targets = $existing !== null ? $texts->pair(ContentTexts::fromSource($existing)) : [];
            $state = $existing !== null && TranslationStatusService::getInstance()->statusOf($type, $id, $locale) === 'current' ? 'translated' : 'needs-review-translation';
            $units = [];
            foreach ($texts->texts as $key => [$text, $html]) {
                $unitId = XliffDocument::unitId($text, $html);
                if (!isset($units[$unitId]) && ContentTexts::hasWords($text)) {
                    $units[$unitId] = [
                        'id' => $unitId,
                        'name' => is_int($key) ? 'Text ' . ($key + 1) : (['title' => 'Titel', 'excerpt' => 'Kurztext'][$key] ?? $key),
                        'source' => $text,
                        'html' => $html,
                        'target' => $targets[$key] ?? '',
                        'state' => $state,
                        'note' => self::note($rules, $text, $html),
                    ];
                }
            }
            if ($units !== []) {
                $files[] = ['original' => '365cms:' . $type . ':' . $id, 'title' => (string) $entity['title'], 'units' => array_values($units)];
            }
        }

        return [
            'xml' => $files !== [] ? XliffDocument::write($files, LocaleRegistry::SOURCE, LocaleRegistry::languageTag($locale), '365CMS ' . Version::CURRENT) : '',
            'count' => count($files),
        ];
    }

    /** @param list<array{source: string, target: string, case: bool, note: string}> $rules */
    private static function note(array $rules, string $text, bool $html): string
    {
        $matches = TranslationGlossary::matching($rules, $html ? html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $text);

        return $matches === [] ? '' : 'Glossar: ' . implode('; ', array_map(
            static fn (array $rule): string => $rule['source'] . ' = ' . $rule['target'] . ($rule['note'] !== '' ? ' (' . $rule['note'] . ')' : ''),
            $matches
        ));
    }

    // ── Einlesen ────────────────────────────────────────────────────────────

    /**
     * @param bool $live auch Fassungen übernehmen, die sofort öffentlich sind
     * @param array<string, callable(int, array{title: string, content: string, excerpt: string}, int): array<string, mixed>> $columnWriters
     *        Typ => speichert die englischen Texte in den Spalten (Beiträge und Seiten, siehe die Admin-Module)
     * @return array{saved: int, messages: list<string>} übernommene Fassungen und Hinweise
     * @throws \InvalidArgumentException wenn die Datei nicht lesbar ist
     */
    public function import(string $xml, bool $live, array $columnWriters, int $userId): array
    {
        return ChangeSource::during(ChangeSource::IMPORT, fn (): array => $this->importFiles($xml, $live, $columnWriters, $userId));
    }

    /**
     * @param array<string, callable(int, array{title: string, content: string, excerpt: string}, int): array<string, mixed>> $columnWriters
     * @return array{saved: int, messages: list<string>}
     */
    private function importFiles(string $xml, bool $live, array $columnWriters, int $userId): array
    {
        $started = microtime(true);
        $saved = 0;
        $notice = '';
        // Gleiche Hinweise stehen einmal da: Meldung => Inhalte.
        $messages = [];
        $files = XliffDocument::read($xml, self::MAX_CONTENTS, self::MAX_UNITS);
        foreach ($files as $index => $file) {
            if (microtime(true) - $started > self::IMPORT_SECONDS) {
                $notice = sprintf('Die Zeit reichte für %d von %d Inhalten. Bitte die Datei mit den übrigen Inhalten noch einmal einlesen.', $index, count($files));
                break;
            }
            $label = mb_substr($file['original'], 0, 80);
            if (preg_match('/^365cms:([a-z_]{1,40}):(\d{1,10})$/', $file['original'], $match) !== 1) {
                $messages['Dieser Inhalt stammt nicht aus diesem CMS.'][] = '„' . $label . '“';
                continue;
            }
            [$type, $id] = [$match[1], (int) $match[2]];
            $locale = self::locale($file['locale']);
            if ($locale === '' || !self::supports($type, $locale)) {
                $messages[sprintf('Die Zielsprache „%s“ ist nicht eingeschaltet.', mb_substr($file['locale'], 0, 20))][] = '„' . $label . '“';
                continue;
            }
            $entity = TranslationEditorService::canEdit($type, $id) ? $this->editor->entity($type, $id) : null;
            if ($entity === null) {
                $messages['Diesen Inhalt gibt es nicht oder dir fehlt die Berechtigung.'][] = '„' . $label . '“';
                continue;
            }
            $result = $this->importContent($type, $id, $entity, $locale, $file['targets'], $live, $columnWriters, $userId);
            $label = sprintf('„%s“ (%s)', (string) $entity['title'] !== '' ? $entity['title'] : '#' . $id, LocaleRegistry::label($locale));
            if ($result['saved']) {
                $saved++;
            }
            if ($result['message'] !== '') {
                $messages[$result['message']][] = $label;
            }
        }
        AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, 'translations.xliff.import', 'XLIFF-Datei eingelesen.', 'content_translations', null, ['contents' => count($files), 'saved' => $saved, 'live' => $live, 'user_id' => $userId]);

        $lines = $notice !== '' ? [$notice] : [];
        foreach ($messages as $message => $labels) {
            $lines[] = implode(', ', array_slice($labels, 0, 5)) . (count($labels) > 5 ? sprintf(' und %d weitere', count($labels) - 5) : '') . ': ' . $message;
        }

        return ['saved' => $saved, 'messages' => $lines];
    }

    /**
     * @param array<string, mixed> $entity
     * @param array<string, \DOMElement> $targets
     * @param array<string, callable> $columnWriters
     * @return array{saved: bool, message: string}
     */
    private function importContent(string $type, int $id, array $entity, string $locale, array $targets, bool $live, array $columnWriters, int $userId): array
    {
        $failed = static fn (string $message): array => ['saved' => false, 'message' => $message];
        $columns = self::usesColumns($type, $locale);
        $existing = $this->existing($type, $entity, $locale);
        $public = $columns ? !in_array((string) ($entity['status'] ?? ''), [ContentStatus::DRAFT, ContentStatus::PENDING], true) : ($existing['status'] ?? '') === TranslationRepository::PUBLISHED;
        if ($public && !$live) {
            return $failed('Nicht übernommen, weil der Text sofort öffentlich wäre. Zum Übernehmen die Option „Auch öffentliche Fassungen ersetzen“ wählen.');
        }
        // Auch ein eingereichter Text darf sich nicht unter der Prüfung ändern.
        if (($public || ($columns && ($entity['status'] ?? '') !== ContentStatus::DRAFT)) && !$this->editor->canPublish($type, $entity, $userId)) {
            return $failed('Nicht übernommen, dafür fehlt das Freigaberecht.');
        }

        $texts = $this->texts($type, $entity, $locale);
        $previous = $existing !== null ? ContentTexts::fromSource($existing) : null;
        $kept = $previous !== null ? $texts->pair($previous) : [];
        $wasCurrent = $previous !== null && TranslationStatusService::getInstance()->statusOf($type, $id, $locale) === 'current';
        $translated = [];
        $missing = 0;
        $unchecked = 0;
        $gaps = 0;
        $broken = 0;
        foreach ($texts->texts as $key => [$text, $html]) {
            if (!ContentTexts::hasWords($text)) {
                continue;
            }
            $target = $targets[XliffDocument::unitId($text, $html)] ?? null;
            $value = $target !== null ? XliffDocument::render($text, $html, $target) : null;
            // Die bisherige Übersetzung kam ungeprüft zurück: Sie kann zu einem älteren deutschen Text gehören.
            if ($value !== null && $target->getAttribute('state') === 'needs-review-translation' && self::plain($value) === self::plain($kept[$key] ?? '')) {
                $unchecked++;
                continue;
            }
            if ($value !== null) {
                $translated[$key] = $value;
                continue;
            }
            $target !== null ? $broken++ : $missing++;
            if (!isset($kept[$key]) && $key !== 'excerpt' && !str_starts_with((string) $key, 'meta.')) {
                $gaps++;
            }
        }
        if ($translated === [] && $unchecked > 0) {
            return $failed('Nicht übernommen, die Datei enthält nur die bisherigen, noch als „zu prüfen“ gekennzeichneten Übersetzungen.');
        }
        if ($translated === []) {
            return $failed($broken > 0 ? 'Nicht übernommen, in allen Texten fehlen Formatmarken.' : 'Nicht übernommen, die Datei enthält keine Übersetzung zum heutigen deutschen Text.');
        }
        // Lücken füllte der deutsche Text. Das geht nur in einem neuen Entwurf.
        if ($gaps > 0 && ($previous !== null || $public)) {
            return $failed(sprintf($gaps === 1 ? 'Nicht übernommen, %d Text wäre deutsch geblieben. Bitte die Datei neu ausgeben und vollständig übersetzen lassen.'
                : 'Nicht übernommen, %d Texte wären deutsch geblieben. Bitte die Datei neu ausgeben und vollständig übersetzen lassen.', $gaps));
        }
        $complete = $translated + $kept;
        $values = $texts->build($complete + ($previous !== null || $public ? ['excerpt' => ''] : []));
        if ($values['content'] === '' && $previous !== null) {
            $values['content'] = (string) $existing['content'];
        }
        // Zusätzliche Angaben ohne Übersetzung bleiben leer statt deutsch; nicht ausgetauschte Angaben (Canonical, Bilder) bleiben.
        $meta = array_filter($values['meta'] ?? [], static fn (string $field): bool => isset($complete['meta.' . $field]), ARRAY_FILTER_USE_KEY)
            + (is_array($existing['source_meta'] ?? null) ? $existing['source_meta'] : []);

        if ($columns) {
            $result = $type === 'content_entry' ? $this->saveEntry($id, $values, $userId)
                : (isset($columnWriters[$type]) ? $columnWriters[$type]($id, array_diff_key($values, ['meta' => 1]), $userId) : ['success' => false, 'error' => 'Dieser Bereich lässt sich nicht einlesen.']);
            if (!empty($result['success'])) {
                TranslationStatusService::getInstance()->markCurrent($type, $id, $locale, $userId, self::METHOD);
                if ($meta !== []) {
                    $result = $this->editor->save($type, $id, $locale, ['meta' => $meta], $userId, self::METHOD);
                }
            }
        } else {
            $result = $this->editor->save($type, $id, $locale, ['slug' => (string) ($existing['slug'] ?? ''), 'status' => (string) ($existing['status'] ?? TranslationRepository::DRAFT), 'meta' => $meta] + $values, $userId, self::METHOD);
        }
        if (empty($result['success'])) {
            return $failed((string) ($result['error'] ?? 'Speichern fehlgeschlagen.'));
        }
        $outdated = !$wasCurrent && $missing + $broken + $unchecked > 0;
        if ($outdated) {
            TranslationStatusService::getInstance()->markOutdated($type, $id, $locale);
        }

        return ['saved' => true, 'message' => implode(' ', array_filter([
            $missing > 0 ? sprintf($missing === 1 ? '%d Text ohne Übersetzung.' : '%d Texte ohne Übersetzung.', $missing) : '',
            $broken > 0 ? sprintf($broken === 1 ? '%d Text nicht übernommen, weil Formatmarken fehlen.' : '%d Texte nicht übernommen, weil Formatmarken fehlen.', $broken) : '',
            $unchecked > 0 ? sprintf($unchecked === 1 ? '%d Text noch als „zu prüfen“ gekennzeichnet.' : '%d Texte noch als „zu prüfen“ gekennzeichnet.', $unchecked) : '',
            $outdated ? 'Die Fassung bleibt „Veraltet“.' : '',
            $previous !== null && !$texts->sameStructure($previous) ? 'Die bisherige Fassung war anders aufgebaut und ist ersetzt.' : '',
        ]))];
    }

    /** @param array{title: string, content: string, excerpt: string} $values @return array<string, mixed> */
    private function saveEntry(int $id, array $values, int $userId): array
    {
        $repository = ContentEntryRepository::getInstance();
        $type = $repository->typeOf($id);
        $entry = $type !== null ? $repository->find($type, $id) : null;
        if ($type === null || $entry === null) {
            return ['success' => false, 'error' => 'Diesen Eintrag gibt es nicht mehr.'];
        }
        $published = strtotime((string) ($entry['published_at'] ?? ''));

        return ContentEntryService::getInstance()->save($type, $id, [
            'title' => (string) $entry['title'],
            'slug' => (string) $entry['slug'],
            'slug_en' => (string) ($entry['slug_en'] ?? ''),
            'status' => (string) $entry['status'],
            'published_date' => $published !== false ? date('Y-m-d', $published) : '',
            'published_time' => $published !== false ? date('H:i', $published) : '',
            'title_en' => $values['title'],
            'content_en' => $values['content'],
            'excerpt_en' => $values['excerpt'],
        ], $userId);
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $entity */
    private function texts(string $type, array $entity, string $locale): ContentTexts
    {
        if (!isset($entity['source_meta']) && in_array($type, ['post', 'page'], true)) {
            $entity['source_meta'] = ['meta_title' => (string) ($entity['meta_title'] ?? ''), 'meta_description' => (string) ($entity['meta_description'] ?? '')]
                + array_intersect_key(SEOService::getInstance()->getContentMeta($type, (int) $entity['id']), array_flip(self::SOCIAL_FIELDS));
        }
        if ($type === 'page' && self::usesColumns($type, $locale)) {
            // Seiten führen keinen englischen Kurztext.
            $entity['excerpt'] = '';
        }

        return ContentTexts::fromSource($entity);
    }

    /**
     * Vorhandene Fassung in der Form von `ContentTexts::fromSource()`, dazu `slug` und `status`.
     *
     * @param array<string, mixed> $entity
     * @return array<string, mixed>|null
     */
    private function existing(string $type, array $entity, string $locale): ?array
    {
        $row = $this->repository->find($type, (int) $entity['id'], $locale);
        $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
        if (self::usesColumns($type, $locale)) {
            $values = ['title' => (string) ($entity['title_en'] ?? ''), 'excerpt' => (string) ($entity['excerpt_en'] ?? ''), 'content' => (string) ($entity['content_en'] ?? '')];

            return trim(implode('', $values)) !== '' ? $values + ['source_meta' => $meta] : null;
        }

        return $row !== null ? [
            'title' => (string) $row['title'], 'excerpt' => (string) $row['excerpt'], 'content' => (string) $row['content_json'],
            'slug' => (string) ($row['slug'] ?? ''), 'status' => (string) $row['status'], 'source_meta' => $meta,
        ] : null;
    }

    /** Zielsprache der Datei; manche Programme ergänzen eine Region (`fr-FR`). */
    private static function locale(string $tag): string
    {
        $locales = TranslationGlossary::locales();

        return in_array($tag, $locales, true) ? $tag : (in_array($short = explode('-', $tag)[0], $locales, true) ? $short : '');
    }
}
