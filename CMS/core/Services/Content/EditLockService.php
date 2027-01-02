<?php
/**
 * Bearbeitungssperre und Konfliktprüfung für Beiträge und Seiten (4.4.0, V50-07).
 *
 * Zwei getrennte Schutzstufen:
 * - Die **Sperre** ist ein Hinweis mit Ablauf: Der Editor meldet sich alle 45 Sekunden, nach LOCK_TTL Sekunden ohne Meldung
 *   gilt der Inhalt als frei. Wer übernimmt, wird Inhaber; das andere Konto erfährt es bei der nächsten Meldung.
 * - Die **Version** entscheidet beim Speichern. Das Formular trägt den Fingerabdruck des geladenen Stands; weicht der
 *   gespeicherte ab, wird nichts überschrieben, sondern gefragt. Das gilt auch ohne Sperre, ohne JavaScript und für Änderungen aus
 *   Sammelaktionen, Kalender oder einem zweiten Fenster desselben Kontos.
 *
 * Prüfen und Schreiben laufen unter einer Datenbanksperre je Inhalt, damit zwei gleichzeitige Anfragen nicht beide „unverändert“ sehen.
 * Aufrufe ohne `edit_base_version` (Plugins, ältere Formulare) speichern wie bisher.
 *
 * @package CMSv2\Core\Services\Content
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Database;
use CMS\Logger;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\PostRevisionService;

if (!defined('ABSPATH')) {
    exit;
}

final class EditLockService
{
    public const TYPE_POST = 'post';
    public const TYPE_PAGE = 'page';
    /** Fassung aus `content_translations` (4.5.0): ohne Bearbeitungssperre, der Name steht nur in Meldungen. */
    public const TYPE_TRANSLATION = 'translation';

    public const FIELD_VERSION = 'edit_base_version';
    public const FIELD_SESSION = 'edit_session';
    public const FIELD_CONFIRM = 'edit_conflict_confirm';

    /** Drei verpasste Meldungen; Browser drosseln Zeitgeber in Hintergrundfenstern auf eine Minute. */
    public const LOCK_TTL = 150;
    public const PING_SECONDS = 45;
    private const KEEP_SECONDS = 604800;

    /** Spalten je Teil der Version: Sprachteile getrennt, damit DE und EN nebeneinander bearbeitet werden können. */
    private const COLUMNS = [
        self::TYPE_POST => [
            'de' => ['title', 'slug', 'content', 'excerpt'],
            'en' => ['title_en', 'slug_en', 'content_en', 'excerpt_en'],
            'shared' => ['status', 'category_id', 'featured_image', 'tags', 'meta_title', 'meta_description', 'author_id', 'author_display_name',
                'author_display_url', 'post_template', 'post_meta_json', 'custom_fields_json', 'published_at', 'content_updated_at', 'planned_at',
                'expires_at', 'review_due_at'],
        ],
        self::TYPE_PAGE => [
            'de' => ['title', 'slug', 'content'],
            'en' => ['title_en', 'slug_en', 'content_en'],
            'shared' => ['status', 'category_id', 'featured_image', 'meta_title', 'meta_description', 'author_id', 'hide_title', 'show_title_toc',
                'page_template', 'page_meta_json', 'custom_fields_json', 'published_at', 'content_updated_at', 'planned_at', 'expires_at', 'review_due_at'],
        ],
    ];

    private const SEO_COLUMNS = ['canonical_url', 'robots_index', 'robots_follow', 'og_title', 'og_description', 'og_image', 'twitter_card', 'twitter_title',
        'twitter_description', 'twitter_image', 'focus_keyphrase', 'keywords', 'schema_type', 'sitemap_priority', 'sitemap_changefreq', 'hreflang_group'];

    /** Felder der Gegenüberstellung (Spalte => Label); Sprachfelder nur für die bearbeitete Sprache. */
    private const COMPARE_FIELDS = [
        'title' => 'Titel', 'title_en' => 'Englischer Titel', 'slug' => 'Slug', 'slug_en' => 'Englischer Slug',
        'excerpt' => 'Kurzfassung', 'excerpt_en' => 'Englische Kurzfassung', 'meta_title' => 'Meta-Titel', 'meta_description' => 'Meta-Beschreibung',
        'featured_image' => 'Beitragsbild', 'tags' => 'Tags', 'author_display_name' => 'Autorenname im Artikel', 'author_display_url' => 'Website des Autors',
    ];

    /** Termine der Gegenüberstellung: Spalte => Anfang der Feldnamen im Formular und Text in `content_drafts` */
    private const COMPARE_DATES = [
        'published_at' => ['publish', 'control.publish_date'], 'planned_at' => ['planned', 'control.planned_date'], 'content_updated_at' => ['content_updated', 'field.content_updated'],
        'expires_at' => ['expires', 'field.expires'], 'review_due_at' => ['review_due', 'field.review_due_date'],
    ];

    private static ?self $instance = null;
    private Database $db;
    private string $prefix;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    public static function supports(string $type): bool
    {
        return isset(self::COLUMNS[$type]);
    }

    public static function newSession(): string
    {
        return bin2hex(random_bytes(16));
    }

    // ── Sperre ─────────────────────────────────────────────────────────────

    /**
     * Sperre belegen oder verlängern. Hält sie ein anderes Konto, bleibt sie dort.
     *
     * @return array{state:string,user_id:int,name:string,since:string} state: own | foreign | off (Tabelle fehlt noch)
     */
    public function acquire(string $type, int $id, int $userId): array
    {
        if (!self::supports($type) || $id <= 0 || $userId <= 0) {
            return $this->state('off');
        }

        $now = time();
        try {
            // locked_at zuerst: MySQL wertet die Zuweisungen von links nach rechts mit den schon geänderten Werten aus.
            $this->db->execute(
                "UPDATE {$this->prefix}content_edit_locks
                 SET locked_at = IF(user_id = ? AND heartbeat_at >= ?, locked_at, ?), user_id = ?, heartbeat_at = ?
                 WHERE content_type = ? AND content_id = ? AND (user_id IN (0, ?) OR heartbeat_at < ?)",
                [$userId, $now - self::LOCK_TTL, $now, $userId, $now, $type, $id, $userId, $now - self::LOCK_TTL]
            );
            $row = $this->row($type, $id);
            if ($row === null) {
                $this->db->execute(
                    "INSERT IGNORE INTO {$this->prefix}content_edit_locks (content_type, content_id, user_id, locked_at, heartbeat_at) VALUES (?, ?, ?, ?, ?)",
                    [$type, $id, $userId, $now, $now]
                );
                $this->db->execute("DELETE FROM {$this->prefix}content_edit_locks WHERE heartbeat_at < ? AND saved_at < ?", [$now - self::KEEP_SECONDS, $now - self::KEEP_SECONDS]);
                $row = $this->row($type, $id);
            }
        } catch (\Throwable $e) {
            return $this->unavailable($e);
        }

        return $this->describe($row, $userId);
    }

    /** Bearbeitung übernehmen: Das andere Konto behält seinen Text im Editor, kann ihn aber nicht mehr unbemerkt speichern. */
    public function takeOver(string $type, int $id, int $userId): array
    {
        if (!self::supports($type) || $id <= 0 || $userId <= 0) {
            return $this->state('off');
        }
        try {
            $now = time();
            $this->db->execute(
                "INSERT INTO {$this->prefix}content_edit_locks (content_type, content_id, user_id, locked_at, heartbeat_at) VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), locked_at = VALUES(locked_at), heartbeat_at = VALUES(heartbeat_at)",
                [$type, $id, $userId, $now, $now]
            );
        } catch (\Throwable $e) {
            return $this->unavailable($e);
        }

        return $this->describe($this->row($type, $id), $userId);
    }

    /** Eigene Sperre freigeben; wer zuletzt gespeichert hat, bleibt für die Konfliktmeldung stehen. */
    public function release(string $type, int $id, int $userId): void
    {
        if (!self::supports($type) || $id <= 0 || $userId <= 0) {
            return;
        }
        try {
            $this->db->execute("UPDATE {$this->prefix}content_edit_locks SET user_id = 0 WHERE content_type = ? AND content_id = ? AND user_id = ?", [$type, $id, $userId]);
        } catch (\Throwable $e) {
            $this->unavailable($e);
        }
    }

    /**
     * Fremde Sperren für die Listen.
     *
     * @param list<int> $ids
     * @return array<int,string> Inhalts-ID => Name
     */
    public function activeEditors(string $type, array $ids, int $exceptUserId = 0): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if (!self::supports($type) || $ids === []) {
            return [];
        }
        try {
            $rows = $this->db->get_results(
                "SELECT content_id, user_id FROM {$this->prefix}content_edit_locks
                 WHERE content_type = ? AND user_id NOT IN (0, ?) AND heartbeat_at >= ? AND content_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')',
                [$type, $exceptUserId, time() - self::LOCK_TTL, ...$ids]
            ) ?: [];
        } catch (\Throwable $e) {
            $this->unavailable($e);

            return [];
        }
        $editors = [];
        foreach ($rows as $row) {
            $editors[(int) $row->content_id] = $this->userName((int) $row->user_id);
        }

        return $editors;
    }

    /**
     * Angaben für die Editoransicht (views/partials/edit-guard.php).
     *
     * @param array<string,mixed>|null $post Formulardaten beim erneuten Anzeigen: Version und Sitzung bleiben die des geladenen Stands
     * @param array<string,mixed>|null $conflict `edit_conflict` aus guardedSave()
     * @param string $version vor den Inhaltsdaten gelesene Version: Speichert dazwischen jemand, meldet der Editor das, statt einen
     *                        alten Text mit neuer Version zu zeigen
     * @return array<string,mixed>
     */
    public function editorState(string $type, int $id, int $userId, ?array $post = null, ?array $conflict = null, string $version = ''): array
    {
        $version = $post !== null ? self::text($post, self::FIELD_VERSION) : $version;
        $session = $post !== null ? self::text($post, self::FIELD_SESSION) : '';
        // Ein abgelehntes Formular mit fremder Nummer verrät weder einen Stand noch eine Sperre und belegt auch keine (4.6.1).
        $hidden = $post !== null && in_array($type, [self::TYPE_POST, self::TYPE_PAGE], true) && FieldGuard::outOfReach($userId, $type, $id);

        return [
            'type' => $type,
            'id' => $id,
            'version' => $version !== '' || $hidden ? $version : $this->version($type, $id),
            'session' => preg_match('/^[a-f0-9]{32}$/', $session) === 1 ? $session : self::newSession(),
            'lock' => $hidden ? $this->state('off') : $this->acquire($type, $id, $userId),
            'conflict' => $conflict,
        ];
    }

    // ── Version ────────────────────────────────────────────────────────────

    /** Fingerabdruck des gespeicherten Stands („de.en.gemeinsam“); leer, wenn es den Inhalt nicht gibt. */
    public function version(string $type, int $id): string
    {
        $row = $this->storedRow($type, $id);

        return $row === null ? '' : implode('.', array_map(static fn (array $values): string => substr(EditVersionGuard::fingerprint($values, $type . ':' . $id), 0, 16), $this->versionParts($type, $row)));
    }

    /**
     * @param array<string,mixed> $row
     * @return list<array<string,mixed>> Werte je Teil der Version
     */
    private function versionParts(string $type, array $row): array
    {
        $parts = [];
        foreach (self::COLUMNS[$type] as $part => $columns) {
            $values = [];
            foreach ($columns as $column) {
                $values[$column] = (string) ($row[$column] ?? '');
            }
            if ($part === 'shared') {
                $values['seo'] = $row['_seo'];
                $values['categories'] = $row['_categories'];
            }
            $parts[] = $values;
        }

        return $parts;
    }

    /**
     * Version eines Fensters, das beim Update auf 4.5.0 schon offen war: Was seitdem gleich geblieben ist, bekommt den neuen Fingerabdruck.
     *
     * @return string jede andere Version unverändert
     */
    private function currentBase(string $type, int $id, string $base, string $current): string
    {
        $row = $base === '' || $base === $current ? null : $this->storedRow($type, $id);
        $custom = CustomFieldService::getInstance();
        // Enthält der Inhalt Werte, die das Konto nicht sehen darf, bestätigt niemand einen Fingerabdruck ohne Schlüssel; das Speichern fragt nach.
        if ($row === null || $custom->hiddenValues($custom->formValues($row['custom_fields_json'] ?? null)) !== []) {
            return $base;
        }
        [$known, $new] = [explode('.', $base), explode('.', $current)];
        foreach ($this->versionParts($type, $row) as $index => $values) {
            $previous = substr(hash('sha256', (string) json_encode($values, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 16);
            if ($previous === ($known[$index] ?? '')) {
                $known[$index] = $new[$index] ?? '';
            }
        }

        return implode('.', $known);
    }

    /** Hat sich etwas geändert, das ein Speichern in dieser Sprache überschreiben würde? Ohne bekannten Stand: nein. */
    public function changedSince(string $type, int $id, string $base, string $locale): bool
    {
        if ($base === '' || !self::supports($type)) {
            return false;
        }
        $current = $this->version($type, $id);

        return self::differs($this->currentBase($type, $id, $base, $current), $current, $locale);
    }

    /** Hat sich etwas geändert, das ein Speichern in dieser Sprache überschreiben würde? */
    public static function differs(string $base, string $current, string $locale): bool
    {
        $base = explode('.', $base);
        $current = explode('.', $current);
        if (count($base) !== 3 || count($current) !== 3) {
            return $base !== $current;
        }
        $own = $locale === 'en' ? 1 : 0;

        return $base[$own] !== $current[$own] || $base[2] !== $current[2];
    }

    /**
     * Meldung für den geöffneten Editor: Sperre verlängern und sagen, ob inzwischen gespeichert wurde.
     *
     * @return array{lock:array<string,mixed>,changed:bool,changed_by:string,changed_at:string,version:string}
     */
    public function ping(string $type, int $id, int $userId, string $baseVersion, string $session, string $locale): array
    {
        $lock = $this->acquire($type, $id, $userId);
        $current = $this->version($type, $id);
        $baseVersion = $this->currentBase($type, $id, $baseVersion, $current);
        $changed = $baseVersion !== '' && self::differs($baseVersion, $current, $locale) && !$this->savedBySession($type, $id, $session, $current);
        $who = $changed ? $this->lastSave($type, $id, $current) : ['name' => '', 'at' => ''];

        return ['lock' => $lock, 'changed' => $changed, 'changed_by' => $who['name'], 'changed_at' => $who['at'], 'version' => $current];
    }

    // ── Speichern ──────────────────────────────────────────────────────────

    /**
     * Führt $save nur aus, wenn dabei kein fremder Stand überschrieben wird.
     *
     * @param array<string,mixed> $post Formulardaten mit FIELD_VERSION, FIELD_SESSION und nach einer Rückfrage FIELD_CONFIRM
     * @param \Closure():array<string,mixed> $save
     * @param \Closure():void|null $beforeOverwrite sichert den fremden Stand vor einem bestätigten Überschreiben
     * @return array<string,mixed> Ergebnis von $save (mit `edit_version`) oder der Konflikt (`code` = edit_conflict)
     */
    public function guardedSave(string $type, array $post, int $userId, \Closure $save, ?\Closure $beforeOverwrite = null): array
    {
        $id = (int) (is_scalar($post['id'] ?? null) ? $post['id'] : 0);
        $base = self::text($post, self::FIELD_VERSION);
        if ($id <= 0 || $base === '' || !self::supports($type)) {
            return ApprovalRunService::exclusive([['type' => $type, 'id' => $id]], $save);
        }

        return ContentLock::run($type . $id, function () use ($type, $id, $post, $userId, $base, $save, $beforeOverwrite): array {
            $session = self::text($post, self::FIELD_SESSION);
            $locale = self::text($post, 'editor_locale') === 'en' ? 'en' : 'de';
            $current = $this->version($type, $id);
            if ($current === '') {
                return $save();
            }
            $changed = self::differs($this->currentBase($type, $id, $base, $current), $current, $locale) && !$this->savedBySession($type, $id, $session, $current);
            $row = $this->safeRow($type, $id);
            $lock = $this->describe($row, $userId);
            $confirm = self::text($post, self::FIELD_CONFIRM);
            // „+lock“ kommt aus draftConflict(): Genannt war nur die Sperre, nicht dass sich der Inhalt geändert hat.
            $confirmed = $confirm === $current || (!$changed && $confirm === $current . '+lock');

            if (($changed || $lock['state'] === 'foreign') && !$confirmed) {
                return $this->conflict($type, $id, $post, $locale, $current, $changed, $lock);
            }
            if ($confirmed) {
                if ($changed && $beforeOverwrite !== null) {
                    $beforeOverwrite();
                }
                $this->takeOver($type, $id, $userId);
            }

            $result = $save();
            if (!empty($result['success'])) {
                $result['edit_version'] = $this->version($type, $id);
                $this->rememberSave($type, $id, $userId, $session, $result['edit_version']);
            }

            return $result;
        });
    }

    /**
     * Rückfrage vor dem Schreiben einer Arbeitsfassung oder ihrem Veröffentlichen (4.5.0): Ein anderes Konto bearbeitet den Inhalt gerade,
     * oder Status und Termine haben sich auf beiden Seiten geändert. Texte sind hier kein Grund, die gleicht ContentDraftService ab.
     * Bestätigt ist nur, was die Rückfrage genannt hat.
     *
     * @param array<string,mixed> $post leer ohne Editorfenster; nach der Antwort mit FIELD_CONFIRM, dann geht die Bearbeitung auf dieses Konto über
     * @param list<array{label:string,stored:string,mine:string}> $controls strittige Angaben zu Status und Terminen
     * @param bool $saving false, wenn die abgelehnte Aktion die Eingaben gar nicht speichern sollte
     * @param string|null $version Version eines Inhalts ohne Bearbeitungssperre, etwa eines Eintrags; null bei Beiträgen und Seiten
     * @return array<string,mixed>|null der Konflikt wie bei guardedSave() oder null
     */
    public function draftConflict(string $type, int $id, array $post, int $userId, array $controls = [], bool $saving = true, ?string $version = null): ?array
    {
        // Ohne Editorfenster nur nachsehen: Eine Sperre bliebe stehen, bis sie abläuft, obwohl niemand etwas bearbeitet.
        $lock = match (true) {
            $version !== null => $this->state('off'),
            $post === [] => $this->describe($this->safeRow($type, $id), $userId),
            default => $this->acquire($type, $id, $userId),
        };
        $foreign = $lock['state'] === 'foreign';
        if (!$foreign && $controls === []) {
            return null;
        }
        $current = $version ?? $this->version($type, $id);
        $confirmed = explode('+', self::text($post, self::FIELD_CONFIRM));
        // Welche Angaben strittig sind und wie sie gespeichert stehen; die eigene Eingabe darf sich noch ändern.
        $shown = $controls === [] ? '' : substr(hash('sha256', serialize(array_map(static fn (array $control): array => [$control['label'], $control['stored']], $controls))), 0, 12);
        $isCurrent = array_shift($confirmed) === $current;
        if ($isCurrent && (!$foreign || $confirmed === [] || in_array('lock', $confirmed, true)) && ($controls === [] || in_array($shown, $confirmed, true))) {
            if ($foreign) {
                $this->takeOver($type, $id, $userId);
            }

            return null;
        }
        if ($controls === []) {
            $result = $this->conflict($type, $id, $post, '', $current, false, $lock);
            $result['edit_conflict']['confirm'] = $current . '+lock';
            if (!$saving) {
                $result['error'] = self::label('error.not_done', $lock['name'], self::nouns($type)[2]) . ($post !== [] ? ' ' . self::label('error.kept') : '');
            }

            return $result;
        }
        $diff = PostRevisionService::getInstance();
        $fields = array_map(static fn (array $control): array => ['label' => $control['label'], 'segments' => $diff->diffText($control['stored'], $control['mine'])], $controls);
        $result = $this->conflict($type, $id, $post, '', $current, true, $lock, ['fields' => $fields, 'content' => null]);
        // Bei einer Sprachfassung ist nicht die Zeile gemeint, die `offlineNotice()` kennt.
        $result['edit_conflict'] = ['confirm' => $current . '+' . $shown . ($foreign ? '+lock' : ''), 'controls' => true] + ($version !== null && self::supports($type) ? ['offline' => ''] : []) + $result['edit_conflict'];

        return $result;
    }

    /**
     * Die in draftConflict() bestätigten Angaben zu Status und Terminen, ohne die Bestätigung einer Sperre: Wer danach die Bearbeitung
     * übernimmt, ist noch nicht genannt worden.
     *
     * @param array<string,mixed> $post
     */
    public static function confirmedControls(array $post): string
    {
        return preg_match('/^[0-9a-f.]+\+[0-9a-f]{12}(?=\+|$)/', self::text($post, self::FIELD_CONFIRM), $match) === 1 ? $match[0] : '';
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed> $lock
     * @param array<string,mixed>|null $comparison schon bekannte Unterschiede, sonst die zwischen Zeile und Eingabe
     * @return array<string,mixed>
     */
    private function conflict(string $type, int $id, array $post, string $locale, string $current, bool $changed, array $lock, ?array $comparison = null): array
    {
        $who = $changed ? $this->lastSave($type, $id, $current) : ['name' => '', 'at' => ''];
        [$noun, $subject, $object] = self::nouns($type);
        $error = match (true) {
            !$changed => self::label('error.locked', $lock['name'], $object),
            $who['name'] !== '' => self::label('error.changed_by', $subject, $who['name']),
            default => self::label('error.changed', $subject),
        } . ' ' . self::label('error.kept');

        if ($changed && $lock['state'] === 'foreign') {
            $error .= ' ' . self::label('editing_now', $lock['name'], $object) . '.';
        }

        return [
            'success' => false,
            'code' => 'edit_conflict',
            'error' => $error,
            'edit_conflict' => [
                'reason' => $changed ? 'changed' : 'locked',
                'noun' => $noun,
                'changed_by' => $who['name'],
                'changed_at' => $who['at'],
                'lock' => $lock,
                'current_version' => $current,
                'comparison' => $changed ? ($comparison ?? $this->compare($type, $id, $post, $locale)) + ['complete' => true] : ['fields' => [], 'content' => null, 'complete' => true],
                // Beim Bestätigen gilt die Absicht weiter, und wer damit etwas offline nimmt, soll es vorher lesen (4.5.0).
            ] + array_filter(['intent' => self::text($post, 'publish_intent'), 'offline' => $changed ? $this->offlineNotice($type, $id, $post) : ''], static fn (string $value): bool => $value !== ''),
        ];
    }

    /** @return array{string, string, string} Bezeichnung des Inhalts: „Seite“, „Diese Seite“, „diese Seite“ */
    public static function nouns(string $type): array
    {
        $noun = match ($type) {
            self::TYPE_PAGE, self::TYPE_POST, self::TYPE_TRANSLATION => $type,
            'content_entry', 'kb_entry' => 'entry',
            default => 'content',
        };

        return [self::label('noun.' . $noun), self::label('noun.' . $noun . '_subject'), self::label('noun.' . $noun . '_object')];
    }

    /** Text der Sperre und der Rückfrage aus den Sprachdateien (`edit_guard.*`, 4.5.0). */
    public static function label(string $name, string ...$values): string
    {
        $text = (string) __('edit_guard.' . $name);

        return $values === [] ? $text : vsprintf($text, $values);
    }

    /**
     * Status, den dieses Formular setzen würde: „Veröffentlichen“, „Planen“ und „Einreichen“ gehen der Auswahl vor.
     *
     * @param array<string,mixed> $post
     */
    public static function targetStatus(array $post): string
    {
        return match (self::text($post, 'publish_intent')) {
            'publish', 'schedule' => ContentStatus::PUBLISHED,
            'submit' => ContentStatus::PENDING,
            default => self::text($post, 'status'),
        };
    }

    /**
     * Satz für die Rückfrage, wenn die eigene Fassung einen öffentlichen Inhalt offline nähme; sonst leer.
     *
     * @param array<string,mixed> $post
     */
    private function offlineNotice(string $type, int $id, array $post): string
    {
        $status = $type !== self::TYPE_TRANSLATION ? self::targetStatus($post) : '';
        $row = $status === '' || $status === ContentStatus::PUBLISHED ? null : ContentDraftService::getInstance()->providerFor($key = new DraftKey($type, $id))?->row($key);
        $publishedAt = strtotime((string) ($row['published_at'] ?? ''));

        return ($row['status'] ?? '') !== ContentStatus::PUBLISHED || ($publishedAt !== false && $publishedAt > time()) ? '' : ContentDraftService::text('offline_notice', ContentStatus::label($status));
    }

    /**
     * Gegenüberstellung: gespeicherter Stand → eigene Eingaben. „Meine Fassung speichern“ ersetzt alles davon; `complete` sagt, ob sie jede
     * Angabe nennt, sonst weist die Ansicht darauf hin.
     *
     * @param array<string,mixed> $post
     * @return array{fields:list<array{label:string,segments:list<array{op:string,text:string}>}>,content:array<string,mixed>|null,complete:bool}
     */
    private function compare(string $type, int $id, array $post, string $locale): array
    {
        $row = $this->storedRow($type, $id) ?? [];
        $diff = PostRevisionService::getInstance();
        $normalize = static fn (string $value): string => trim(str_replace("\r\n", "\n", $value));
        $fields = [];
        foreach (self::COMPARE_FIELDS as $column => $label) {
            $isEnglish = str_ends_with($column, '_en');
            $isLocalized = $isEnglish || in_array($column, self::COLUMNS[$type]['de'], true);
            if (!array_key_exists($column, $row) || !is_scalar($post[$column] ?? null) || ($isLocalized && $isEnglish !== ($locale === 'en'))) {
                continue;
            }
            $stored = $normalize((string) $row[$column]);
            $mine = $normalize((string) $post[$column]);
            if ($column === 'tags') {
                $order = static function (string $tags): string {
                    $list = array_filter(array_map('trim', explode(',', $tags)));
                    natcasesort($list);

                    return implode(', ', $list);
                };
                [$stored, $mine] = [$order($stored), $order($mine)];
            }
            if ($stored !== $mine) {
                $fields[] = ['label' => $column === 'featured_image' && $type === self::TYPE_PAGE ? 'Bild' : $label, 'segments' => $diff->diffText($stored, $mine)];
            }
        }

        $status = array_key_exists('status', $post) ? self::targetStatus($post) : '';
        if ($status !== '' && $status !== (string) ($row['status'] ?? '')) {
            $fields[] = ['label' => 'Status', 'segments' => $diff->diffText(ContentStatus::label((string) ($row['status'] ?? '')), ContentStatus::label($status))];
        }

        $customFields = CustomFieldService::getInstance();
        $storedJson = (string) ($row['custom_fields_json'] ?? '');
        foreach ($customFields->changes($type, $storedJson, (string) $customFields->applyInput($type, $post, $storedJson, false, true)['json']) as $change) {
            $fields[] = ['label' => $change['label'], 'segments' => $diff->diffText($change['before'], $change['after'])];
        }

        $settings = $this->compareSettings($type, $id, $post);
        array_push($fields, ...$this->compareDates($row, $post), ...$settings ?? []);

        $column = $locale === 'en' ? 'content_en' : 'content';
        $content = $diff->diffEditorContent((string) ($row[$column] ?? ''), is_scalar($post[$column] ?? null) ? (string) $post[$column] : '');
        $hasContentChanges = $content['stats']['added'] + $content['stats']['removed'] + $content['stats']['changed'] > 0;

        return ['fields' => $fields, 'content' => $hasContentChanges ? $content : null, 'complete' => $settings !== null];
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $post
     * @return list<array{label:string,segments:list<array{op:string,text:string}>}>
     */
    private function compareDates(array $row, array $post): array
    {
        $fields = [];
        foreach (self::COMPARE_DATES as $column => [$prefix, $label]) {
            $day = self::text($post, $prefix . '_date');
            // Ein leeres Veröffentlichungsdatum heißt „unverändert“.
            if (!array_key_exists($column, $row) || !array_key_exists($prefix . '_date', $post) || ($day === '' && $prefix === 'publish')) {
                continue;
            }
            $format = $prefix === 'review_due' ? 'd.m.Y' : 'd.m.Y H:i';
            $show = static function (string $day, string $time) use ($format): string {
                $moment = $day !== '' ? strtotime(trim($day . ' ' . $time)) : false;

                return $moment !== false ? date($format, $moment) : $day;
            };
            [$stored, $mine] = [$show(...ContentFormFields::splitDateTime($row[$column])), $show($day, self::text($post, $prefix . '_time'))];
            if ($stored !== $mine) {
                $fields[] = ['label' => ContentDraftService::text($label), 'segments' => PostRevisionService::getInstance()->diffText($stored, $mine)];
            }
        }

        return $fields;
    }

    /**
     * Übrige Einstellungen wie Kategorien und SEO-Angaben, soweit das Formular sie schickt.
     *
     * @param array<string,mixed> $post
     * @return list<array{label:string,segments:list<array{op:string,text:string}>}>|null null, wenn sich der Inhaltstyp nicht so weit vergleichen lässt
     */
    private function compareSettings(string $type, int $id, array $post): ?array
    {
        $provider = ContentDraftService::getInstance()->providerFor($key = new DraftKey($type, $id));
        $stored = $provider?->currentFields($key);
        if ($provider === null || $stored === null) {
            return null;
        }
        $input = $provider->formFields($post);
        $listed = self::COMPARE_FIELDS + ['custom_fields' => '', 'content_updated' => '', 'expires' => '', 'review_due_date' => ''];
        $fields = [];
        foreach (array_diff_key(DraftFields::units($provider), $listed) as $name => $unit) {
            $mine = DraftFields::pick($unit['fields'], $input, $stored);
            // `formFields()` ergänzt abgewählte Kästchen, die das Formular nicht mitschickt.
            // Ein Feld aus der Liste darf hier unter einem anderen Namen stehen, etwa das Bild einer Seite.
            if ($unit['group'] !== 'shared' || isset($listed[$unit['fields'][0]]) || array_intersect_key($input, array_flip($unit['fields'])) === [] || DraftFields::same($provider, $unit['fields'], $mine, $stored)) {
                continue;
            }
            $before = DraftFields::pick($unit['fields'], $stored, []);
            [$old, $new] = [$provider->describe($name, $before), $provider->describe($name, $mine, $before)];
            $fields[] = ['label' => ContentDraftService::unitLabel($name, $provider->type()), 'segments' => $old === $new ? [['op' => 'eq', 'text' => ContentDraftService::text('diff.formal')]] : PostRevisionService::getInstance()->diffText($old, $new)];
        }

        return $fields;
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    /** @return array<string,mixed>|null */
    private function storedRow(string $type, int $id): ?array
    {
        if (!self::supports($type) || $id <= 0) {
            return null;
        }
        $table = $type === self::TYPE_PAGE ? 'pages' : 'posts';
        $row = $this->db->get_row("SELECT * FROM {$this->prefix}{$table} WHERE id = ? LIMIT 1", [$id]);
        if (!$row) {
            return null;
        }
        $row = (array) $row;
        $seo = (array) ($this->db->get_row("SELECT * FROM {$this->prefix}seo_meta WHERE content_type = ? AND content_id = ? LIMIT 1", [$type, $id]) ?: []);
        $row['_seo'] = array_map(static fn (string $column): string => (string) ($seo[$column] ?? ''), self::SEO_COLUMNS);
        $row['_categories'] = $type === self::TYPE_POST
            ? array_map('intval', $this->db->get_col("SELECT category_id FROM {$this->prefix}post_category_rel WHERE post_id = ? ORDER BY category_id", [$id]) ?: [])
            : [];

        return $row;
    }

    private function row(string $type, int $id): ?object
    {
        $row = $this->db->get_row("SELECT * FROM {$this->prefix}content_edit_locks WHERE content_type = ? AND content_id = ? LIMIT 1", [$type, $id]);

        return is_object($row) ? $row : null;
    }

    private function safeRow(string $type, int $id): ?object
    {
        try {
            return $this->row($type, $id);
        } catch (\Throwable $e) {
            $this->unavailable($e);

            return null;
        }
    }

    /** Stammt der gespeicherte Stand aus demselben Editorfenster (z. B. einem Autosave, dessen Antwort abgebrochen wurde)? */
    private function savedBySession(string $type, int $id, string $session, string $current): bool
    {
        $row = $session !== '' ? $this->safeRow($type, $id) : null;

        return $row !== null && hash_equals((string) ($row->saved_session ?? ''), $session) && (string) ($row->saved_version ?? '') === $current;
    }

    private function rememberSave(string $type, int $id, int $userId, string $session, string $version): void
    {
        try {
            $now = time();
            $session = preg_match('/^[a-f0-9]{32}$/', $session) === 1 ? $session : '';
            $this->db->execute(
                "INSERT INTO {$this->prefix}content_edit_locks (content_type, content_id, user_id, locked_at, heartbeat_at, saved_by, saved_at, saved_version, saved_session)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE saved_by = VALUES(saved_by), saved_at = VALUES(saved_at), saved_version = VALUES(saved_version), saved_session = VALUES(saved_session)",
                [$type, $id, $userId, $now, $now, $userId, $now, $version, $session]
            );
        } catch (\Throwable $e) {
            $this->unavailable($e);
        }
    }

    /** @return array{name:string,at:string} leer, wenn der Stand nicht aus dem Editor stammt (Sammelaktion, Kalender, Import) */
    private function lastSave(string $type, int $id, string $current): array
    {
        $row = $this->safeRow($type, $id);
        if ($row === null || (string) ($row->saved_version ?? '') !== $current) {
            return ['name' => '', 'at' => ''];
        }

        return ['name' => $this->userName((int) $row->saved_by), 'at' => date('H:i', (int) $row->saved_at)];
    }

    /** @return array{state:string,user_id:int,name:string,since:string} */
    private function describe(?object $row, int $userId): array
    {
        if ($row === null || (int) $row->user_id === 0 || (int) $row->user_id === $userId || (int) $row->heartbeat_at < time() - self::LOCK_TTL) {
            return $this->state('own', $userId);
        }

        return $this->state('foreign', (int) $row->user_id, $this->userName((int) $row->user_id), date('H:i', (int) $row->locked_at));
    }

    /** @return array{state:string,user_id:int,name:string,since:string} */
    private function state(string $state, int $userId = 0, string $name = '', string $since = ''): array
    {
        return ['state' => $state, 'user_id' => $userId, 'name' => $name, 'since' => $since];
    }

    private function userName(int $userId): string
    {
        $row = $userId > 0 ? $this->db->get_row("SELECT display_name, username FROM {$this->prefix}users WHERE id = ? LIMIT 1", [$userId]) : null;
        $name = trim((string) ($row->display_name ?? '')) ?: trim((string) ($row->username ?? ''));

        return $name !== '' ? $name : 'Ein anderes Konto';
    }

    /** Ohne Tabelle (Datenbank-Update steht noch aus) arbeitet der Editor weiter; die Versionsprüfung braucht sie nicht. */
    private function unavailable(\Throwable $e): array
    {
        Logger::instance()->withChannel('admin.edit_lock')->warning('Bearbeitungssperre ist nicht verfügbar.', ['exception' => $e->getMessage()]);

        return $this->state('off');
    }

    /** @param array<string,mixed> $post */
    private static function text(array $post, string $field): string
    {
        return is_scalar($post[$field] ?? null) ? trim((string) $post[$field]) : '';
    }
}
