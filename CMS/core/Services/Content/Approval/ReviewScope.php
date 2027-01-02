<?php
/**
 * Bereich einer Prüfung (4.6.1): Darf ein Konto nach seinen Bereichsregeln über diesen Inhalt entscheiden?
 *
 * Ein eingereichter Inhalt zählt zu Deutsch, eine weitere Sprachfassung zu ihrer Sprache. Bei einer Arbeitsfassung zählen die Sprachen,
 * die sie ändert, und bei der Freigabe auch die Kategorie, in die sie den Inhalt verschiebt. Freigeben verlangt dazu „bearbeiten“ in
 * irgendeiner Sprache: Ohne das öffnet niemand den Inhalt. Rollen, Stufen und Beteiligte prüfen die Aufrufer.
 *
 * @package CMSv2\Core\Services\Content\Approval
 */

declare(strict_types=1);

namespace CMS\Services\Content\Approval;

use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;

if (!defined('ABSPATH')) {
    exit;
}

final class ReviewScope
{
    /** @var array{locales: list<string>, category: int|null}|false|null false: noch nicht gelesen; null: nicht lesbar */
    private array|false|null $changes = false;

    /** @param (\Closure(): (array{locales: list<string>, category: int|null}|null))|null $read Änderungen einer Arbeitsfassung; erst bei Bedarf gelesen */
    private function __construct(private readonly RightsSubject $subject, private readonly string $locale, private readonly ?\Closure $read = null)
    {
    }

    /** Ein ganzer Inhalt oder mit `$locale` eine weitere Sprachfassung. */
    public static function content(RightsSubject $subject, string $locale = ''): self
    {
        return new self($subject, $locale !== '' ? $locale : ContentRights::MAIN_LOCALE);
    }

    /** @param \Closure(): (array{locales: list<string>, category: int|null}|null) $changes wie aus `ContentDraftService::reviewChanges()` */
    public static function draft(RightsSubject $subject, \Closure $changes): self
    {
        return new self($subject, '', $changes);
    }

    /**
     * Mehrere wartende Inhalte, wie aus `ContentWorkflow::pendingItems()`. Was die Arbeitsfassungen ändern, liest eine Abfrage für alle,
     * und nur wenn eine Regel danach fragt.
     *
     * @param array<array-key, array<string, mixed>> $items mit `type`, `id`, `author_id`, `category_id`, `draft` und `locale`
     * @return array<array-key, self>
     */
    public static function many(array $items): array
    {
        $keys = [];
        foreach ($items as $name => $item) {
            if ($item['draft'] && $item['locale'] === '') {
                $keys[$name] = new DraftKey(ContentWorkflow::draftEntity($item['type']), $item['id']);
            }
        }
        $changes = null;
        $scopes = [];
        foreach ($items as $name => $item) {
            $subject = self::subject($item);
            $key = $keys[$name] ?? null;
            $scopes[$name] = $key === null ? self::content($subject, $item['locale']) : self::draft($subject, static function () use ($key, $keys, &$changes): ?array {
                $changes ??= ContentDraftService::getInstance()->reviewChanges(array_values($keys));

                return $changes[(string) $key] ?? null;
            });
        }

        return $scopes;
    }

    /** @param array<string, mixed> $item */
    public static function subject(array $item): RightsSubject
    {
        return RightsSubject::ofRow($item['type'], array_intersect_key($item, ['id' => 1, 'author_id' => 1, 'category_id' => 1]));
    }

    /** @param string $action PUBLISH für die Freigabe, EDIT für eine Stufe davor */
    public function allows(RightsActor $actor, string $action = ContentRights::PUBLISH): bool
    {
        if (!RuleFlags::hasAreaRules() || !ContentRights::restricts($actor, $this->subject->type)) {
            return true;
        }
        if (!ContentRights::withinRules($actor, ContentRights::EDIT, $this->subject)->allowed) {
            return false;
        }
        $within = fn (string $locale): bool => ContentRights::withinRules($actor, $action, $this->subject, $locale)->allowed;
        if ($this->read === null) {
            return $within($this->locale);
        }
        $allowed = array_filter([ContentRights::MAIN_LOCALE, 'en'], $within);
        if ($allowed === []) {
            return false;
        }
        $changes = $this->changes !== false ? $this->changes : $this->changes = ($this->read)();
        if ($changes === null) {
            // Was eine unlesbare Fassung ändert, weiß niemand.
            return count($allowed) === 2;
        }

        return array_diff($changes['locales'] ?: [ContentRights::MAIN_LOCALE], $allowed) === []
            && ($changes['category'] === null || $action !== ContentRights::PUBLISH
                || ContentRights::withinRules($actor, $action, RightsSubject::draft($this->subject->type, $this->subject->authorId, $changes['category']))->allowed);
    }
}
