<?php
declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Services\Content\Access\RightsText;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ChangeSource;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\EnglishSeo;
use CMS\Services\Content\Drafts\TranslationDraftProvider;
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
 * Import nichts, was Besucher schon sehen: Der Text geht dann in die Arbeitsfassung (4.5.0).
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
     * @return array{xml: string, count: int, locked: int} `locked`: Texte, die das Konto nach seinen Bereichsregeln nicht schreiben darf (4.6.1)
     */
    public function export(array $contents, string $locale): array
    {
        $rules = TranslationGlossary::getInstance()->rules($locale);
        $files = [];
        $locked = 0;
        $userId = (int) (Auth::instance()->currentUser()->id ?? 0);
        foreach (array_slice($contents, 0, self::MAX_CONTENTS) as [$type, $id]) {
            $entity = self::supports($type, $locale) && TranslationEditorService::canEdit($type, $id, locale: $locale) ? $this->editor->entity($type, $id) : null;
            if ($entity === null) {
                continue;
            }
            $texts = $this->texts($type, $entity, $locale);
            $existing = $this->existing($type, $entity, $locale);
            $targets = $existing !== null ? $texts->pair(ContentTexts::fromSource($existing)) : [];
            $state = $existing !== null && TranslationStatusService::getInstance()->statusOf($type, $id, $locale) === 'current' ? 'translated' : 'needs-review-translation';
            $units = [];
            $guard = $this->editor->guard($type, $entity, $locale, $userId);
            foreach ($texts->texts as $key => [$text, $html]) {
                if ($guard !== null && !$guard->writesGroup(self::group($key))) {
                    $locked += ContentTexts::hasWords($text) ? 1 : 0;
                    continue;
                }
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
            'locked' => $locked,
        ];
    }

    /** Feldgruppe einer Einheit (4.6.1): Titel, Kurztext, SEO-Angabe oder ein Stück des Textes. */
    private static function group(int|string $key): string
    {
        return match (true) {
            $key === 'title', $key === 'excerpt' => $key,
            str_starts_with((string) $key, 'meta.') => 'seo',
            default => 'text',
        };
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
     * @return array{saved: int, drafts: int, messages: list<string>} übernommene Fassungen, davon als Arbeitsfassung, und Hinweise
     * @throws \InvalidArgumentException wenn die Datei nicht lesbar ist
     */
    public function import(string $xml, bool $live, array $columnWriters, int $userId): array
    {
        return ChangeSource::during(ChangeSource::IMPORT, fn (): array => $this->importFiles($xml, $live, $columnWriters, $userId));
    }

    /**
     * @param array<string, callable(int, array{title: string, content: string, excerpt: string}, int): array<string, mixed>> $columnWriters
     * @return array{saved: int, drafts: int, messages: list<string>}
     */
    private function importFiles(string $xml, bool $live, array $columnWriters, int $userId): array
    {
        $started = microtime(true);
        $saved = 0;
        $drafts = 0;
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
            if ($entity !== null && !TranslationEditorService::canEdit($type, $id, locale: $locale)) {
                $messages[RightsText::get('xliff.locale', ['locale' => LocaleRegistry::label($locale)])][] = '„' . $label . '“';
                continue;
            }
            if ($entity === null) {
                $messages['Diesen Inhalt gibt es nicht oder dir fehlt die Berechtigung.'][] = '„' . $label . '“';
                continue;
            }
            $result = $this->importContent($type, $id, $entity, $locale, $file['targets'], $live, $columnWriters, $userId);
            $label = sprintf('„%s“ (%s)', (string) $entity['title'] !== '' ? $entity['title'] : '#' . $id, LocaleRegistry::label($locale));
            if ($result['saved']) {
                $saved++;
                $drafts += empty($result['draft']) ? 0 : 1;
            }
            if ($result['message'] !== '') {
                $messages[$result['message']][] = $label;
            }
        }
        AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, 'translations.xliff.import', 'XLIFF-Datei eingelesen.', 'content_translations', null, ['contents' => count($files), 'saved' => $saved, 'drafts' => $drafts, 'live' => $live, 'user_id' => $userId]);

        $lines = $notice !== '' ? [$notice] : [];
        foreach ($messages as $message => $labels) {
            $lines[] = implode(', ', array_slice($labels, 0, 5)) . (count($labels) > 5 ? sprintf(' und %d weitere', count($labels) - 5) : '') . ': ' . $message;
        }

        return ['saved' => $saved, 'drafts' => $drafts, 'messages' => $lines];
    }

    /**
     * @param array<string, mixed> $entity
     * @param array<string, \DOMElement> $targets
     * @param array<string, callable> $columnWriters
     * @return array{saved: bool, message: string, draft?: bool}
     */
    private function importContent(string $type, int $id, array $entity, string $locale, array $targets, bool $live, array $columnWriters, int $userId): array
    {
        $failed = static fn (string $message): array => ['saved' => false, 'message' => $message];
        $columns = self::usesColumns($type, $locale);
        $existing = $this->existing($type, $entity, $locale);
        $public = $columns ? !in_array((string) ($entity['status'] ?? ''), [ContentStatus::DRAFT, ContentStatus::PENDING], true) : ($existing['status'] ?? '') === TranslationRepository::PUBLISHED;
        // Freigabepflicht: Ohne Freigaberecht geht öffentlicher Text auch mit dieser Wahl in die Arbeitsfassung.
        $held = $public && $live && ContentDraftService::getInstance()->isHeld(new DraftKey($type, $id, $columns ? '' : $locale), $userId);
        $toDraft = $public && (!$live || $held);
        $into = [];
        if ($toDraft) {
            $into = $this->draftTarget($type, $id, $locale, $userId);
            if (isset($into['error'])) {
                return $failed($into['error']);
            }
            // Was schon in der Arbeitsfassung steht, zählt als bisherige Übersetzung.
            $existing = $into['existing'] ?? $existing;
        }
        // Auch ein eingereichter Text darf sich nicht unter der Prüfung ändern.
        if (!$toDraft && ($public || ($columns && ($entity['status'] ?? '') !== ContentStatus::DRAFT)) && !$this->editor->canPublish($type, $entity, $userId, locale: $locale)) {
            return $failed(ApprovalStages::isActive(TranslationEditorService::workflowType($type, $id)) ? ApprovalStages::text('import_waiting') : 'Nicht übernommen, dafür fehlt das Freigaberecht.');
        }

        $texts = $this->texts($type, $entity, $locale);
        $previous = $existing !== null ? ContentTexts::fromSource($existing) : null;
        $kept = $previous !== null ? $texts->pair($previous) : [];
        $wasCurrent = $previous !== null && empty($into['outdated']) && TranslationStatusService::getInstance()->statusOf($type, $id, $locale) === 'current';
        $translated = [];
        $missing = 0;
        $unchecked = 0;
        $gaps = 0;
        $broken = 0;
        $locked = [];
        $guard = $this->editor->guard($type, $entity, $locale, $userId);
        if ($guard !== null && $previous === null && !$guard->writesGroup('title')) {
            return $failed(RightsText::get('locked.title'));
        }
        foreach ($texts->texts as $key => [$text, $html]) {
            if (!ContentTexts::hasWords($text)) {
                continue;
            }
            $target = $targets[XliffDocument::unitId($text, $html)] ?? null;
            // 4.6.1: Was die Rolle nur lesen darf, bleibt; der Bericht nennt es, wenn die Datei dazu einen Text enthält.
            if ($guard !== null && !$guard->writesGroup(self::group($key))) {
                if ($target !== null) {
                    $locked[] = self::group($key);
                }
                continue;
            }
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
            if ($locked !== []) {
                return $failed(self::lockedNotice($locked));
            }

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
        if ($guard !== null) {
            $stored = ['title' => (string) ($existing['title'] ?? ''), 'excerpt' => (string) ($existing['excerpt'] ?? ''), 'content' => (string) ($existing['content'] ?? ''), 'meta' => (array) ($existing['source_meta'] ?? [])];
            ['meta' => $meta] = $values = $guard->keepLocked(['meta' => $meta] + $values, $stored, TranslationEditorService::RIGHT_GROUPS);
        }

        if ($toDraft) {
            $source = !$wasCurrent && $missing + $broken + $unchecked > 0 ? $into['source'] : '';
            ['error' => $error, 'withdrawn' => $withdrawn] = $this->saveDraft($into, $values, $meta, $source, $userId);

            return $error !== '' ? $failed($error) : ['saved' => true, 'draft' => true, 'message' => implode(' ', array_filter([
                self::gapNotice($missing, $broken, $unchecked),
                self::lockedNotice($locked),
                $missing + $broken + $unchecked > 0 ? 'Bitte vor dem Veröffentlichen prüfen.' : '',
                $withdrawn ? ContentDraftService::text('saved_withdrawn') : '',
                $held ? ContentDraftService::text('held') : '',
            ]))];
        }
        if ($columns) {
            $result = $type === 'content_entry' ? $this->saveEntry($id, $values, $userId)
                : (isset($columnWriters[$type]) ? $columnWriters[$type]($id, array_diff_key($values, ['meta' => 1]), $userId) : ['success' => false, 'error' => 'Dieser Bereich lässt sich nicht einlesen.']);
            if (!empty($result['success'])) {
                TranslationStatusService::getInstance()->markCurrent($type, $id, $locale, $userId, self::METHOD);
                if ($meta !== [] && ($guard === null || $guard->writesGroup('seo'))) {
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
            self::gapNotice($missing, $broken, $unchecked),
            self::lockedNotice($locked),
            $outdated ? 'Die Fassung bleibt „Veraltet“.' : '',
            $previous !== null && !$texts->sameStructure($previous) ? 'Die bisherige Fassung war anders aufgebaut und ist ersetzt.' : '',
            $public ? ContentDraftService::getInstance()->waitingNotice($type, $id) : '',
        ]))];
    }

    /** „2 Texte übersprungen, weil deine Rolle sie nur lesen darf: Text, SEO.“ @param list<string> $groups je Text seine Feldgruppe */
    private static function lockedNotice(array $groups): string
    {
        return $groups === [] ? '' : RightsText::get(count($groups) === 1 ? 'xliff.locked_one' : 'xliff.locked_many', [
            'count' => count($groups), 'fields' => implode(', ', array_map(RightsText::fieldGroup(...), array_values(array_unique($groups)))),
        ]);
    }

    private static function gapNotice(int $missing, int $broken, int $unchecked): string
    {
        return implode(' ', array_filter([
            $missing > 0 ? sprintf($missing === 1 ? '%d Text ohne Übersetzung.' : '%d Texte ohne Übersetzung.', $missing) : '',
            $broken > 0 ? sprintf($broken === 1 ? '%d Text nicht übernommen, weil Formatmarken fehlen.' : '%d Texte nicht übernommen, weil Formatmarken fehlen.', $broken) : '',
            $unchecked > 0 ? sprintf($unchecked === 1 ? '%d Text noch als „zu prüfen“ gekennzeichnet.' : '%d Texte noch als „zu prüfen“ gekennzeichnet.', $unchecked) : '',
        ]));
    }

    // ── Arbeitsfassung (4.5.0) ──────────────────────────────────────────────

    /**
     * Arbeitsfassung, in die eine öffentliche Sprachfassung eingelesen wird: Englisch in eigenen Spalten gehört zur Fassung des Inhalts,
     * jede andere Sprache hat ihre eigene.
     *
     * @return array{key: DraftKey, known: string, existing: array<string, mixed>|null, outdated: bool, source: string}|array{error: string}
     *         `existing`: Texte einer schon vorhandenen Fassung; `outdated`: Sie passt nicht zum deutschen Text; `source`: Stand, zu dem eine unvollständige Übersetzung gehört
     */
    private function draftTarget(string $type, int $id, string $locale, int $userId): array
    {
        $columns = self::usesColumns($type, $locale);
        $key = new DraftKey($type, $id, $columns ? '' : $locale);
        $drafts = ContentDraftService::getInstance();
        $row = $drafts->available() ? $drafts->providerFor($key)?->row($key) : null;
        $compared = $row !== null ? $drafts->compare($key, $userId) : ['success' => false, 'code' => ContentDraftService::CODE_UNAVAILABLE];
        $draft = $compared['draft'] ?? null;
        if ($draft === null && ($row === null || !$drafts->providerFor($key)?->supports($key, $row))) {
            return ['error' => 'Nicht übernommen, weil der Text sofort öffentlich wäre und hier keine Arbeitsfassung möglich ist. Zum Übernehmen die Option „Auch öffentliche Fassungen ersetzen“ wählen.'];
        }
        if ($draft === null) {
            return $compared['code'] === ContentDraftService::CODE_MISSING
                ? ['key' => $key, 'known' => '', 'existing' => null, 'outdated' => false, 'source' => (string) ($row['source_version'] ?? '') ?: TranslationDraftProvider::SOURCE_UNKNOWN]
                : ['error' => (string) $compared['error']];
        }
        $fields = $compared['fields'];
        if ($columns) {
            $text = static fn (string $field): string => (string) ($fields[DraftFields::english($field)] ?? '');
            $existing = ['title' => $text('title'), 'excerpt' => $text('excerpt'), 'content' => $text('content')];
            $existing = trim(implode('', $existing)) !== '' ? $existing + ['source_meta' => EnglishSeo::decode($fields[EnglishSeo::FIELD] ?? '')] : null;
        } else {
            $values = TranslationDraftProvider::toInput($type, $fields);
            $existing = array_diff_key($values, ['meta' => 1]) + ['status' => TranslationRepository::PUBLISHED, 'source_meta' => array_filter($values['meta'], static fn (string $value): bool => $value !== '')];
        }

        return [
            'key' => $key,
            // Eine Korrekturdatei darf ersetzen, was zuletzt selbst eingelesen wurde. Was seitdem jemand geschrieben hat, bleibt.
            'known' => $draft->source === ChangeSource::IMPORT ? $compared['version'] : '',
            'existing' => $existing,
            'outdated' => (string) ($fields[TranslationDraftProvider::SOURCE] ?? '') !== '',
            'source' => (string) ($fields[TranslationDraftProvider::SOURCE] ?? '') ?: ((string) ($row['source_version'] ?? '') ?: TranslationDraftProvider::SOURCE_UNKNOWN),
        ];
    }

    /**
     * @param array{key: DraftKey, known: string} $target aus `draftTarget()`
     * @param array{title: string, content: string, excerpt: string} $values
     * @param array<string, string> $meta
     * @return array{error: string, withdrawn: bool} Fehlermeldung, leer nach dem Speichern; `withdrawn`, wenn damit eine Einreichung zurückgezogen ist
     */
    private function saveDraft(array $target, array $values, array $meta, string $source, int $userId): array
    {
        $key = $target['key'];
        $drafts = ContentDraftService::getInstance();
        if ($key->locale === '') {
            $fields = [];
            foreach (['title', 'content', 'excerpt'] as $field) {
                $fields[DraftFields::english($field)] = (string) $values[$field];
            }
            $fields += $meta !== [] ? [EnglishSeo::FIELD => EnglishSeo::encode($meta)] : [];
        } else {
            $fields = array_diff_key(TranslationDraftProvider::fromSnapshot($key->type, ['meta' => $meta] + $values), ['slug' => 1]) + [TranslationDraftProvider::SOURCE => $source];
        }
        $result = $drafts->save($key, $fields, $userId, $key->locale === '' ? 'en' : '', $target['known']);

        return ['withdrawn' => !empty($result['withdrawn']), 'error' => match (true) {
            ($result['code'] ?? '') === ContentDraftService::CODE_CONFLICT => ContentDraftService::text('replace_filled', ContentDraftService::unitLabels($result['conflicts'], $key->type)),
            empty($result['success']) => 'Nicht übernommen. ' . ($result['error'] ?? 'Speichern fehlgeschlagen.'),
            $result['draft'] === null => 'Nicht übernommen, die veröffentlichte Fassung enthält schon genau diesen Text.',
            default => '',
        }];
    }

    /** @param array{title: string, content: string, excerpt: string} $values @return array<string, mixed> */
    private function saveEntry(int $id, array $values, int $userId): array
    {
        $repository = ContentEntryRepository::getInstance();
        $type = $repository->typeOf($id);
        $entry = $type !== null ? $repository->stored($type, $id) : null;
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
