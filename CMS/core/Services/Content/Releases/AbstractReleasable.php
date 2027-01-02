<?php
/**
 * Gemeinsames für Inhalte und Sprachfassungen in einem Release-Paket (4.5.1): alles, was über die Arbeitsfassung läuft.
 *
 * @package CMSv2\Core\Services\Content\Releases
 */

declare(strict_types=1);

namespace CMS\Services\Content\Releases;

use CMS\Database;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Approval\ApprovalFingerprint;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraft;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\DraftProvider;

if (!defined('ABSPATH')) {
    exit;
}

abstract class AbstractReleasable implements ReleasableContent
{
    protected readonly ContentDraftService $drafts;
    protected readonly DraftProvider $provider;
    /** @var array<string, mixed>|null Vorgang aus `prepareRelease()` */
    protected ?array $prepared = null;

    public function __construct(protected readonly Database $db, protected readonly string $type, protected readonly DraftKey $key)
    {
        $this->drafts = ContentDraftService::getInstance();
        $this->provider = $this->drafts->providerFor($key) ?? throw new \InvalidArgumentException('Dieser Inhalt passt in kein Paket.');
    }

    /** @param string $type Typ aus ContentWorkflow */
    public static function of(Database $db, string $type, int $id, string $locale = ''): ReleasableContent
    {
        $key = new DraftKey(ContentWorkflow::draftEntity($type), $id, $locale);

        return $locale === '' ? new ReleasableEntity($db, $type, $key) : new ReleasableTranslation($db, $type, $key);
    }

    public function key(): DraftKey
    {
        return $this->key;
    }

    public function editUrl(): string
    {
        return $this->provider->editUrl($this->key);
    }

    public function canEdit(array $row, int $userId, ?\Closure $can = null): bool
    {
        return $this->provider->canEdit($row, $userId, $can);
    }

    /** Bereichsregeln (4.6.1): Darf das Konto den Inhalt oder die Sprachfassung veröffentlichen? Gefragt ist die Rolle von heute. @param array<string, mixed> $row */
    protected function withinArea(array $row, int $userId): bool
    {
        return !RuleFlags::hasAreaRules()
            || FieldGuard::allows($userId, ContentRights::PUBLISH, ContentDraftService::subject($this->key, $row), $this->key->locale !== '' ? $this->key->locale : ContentRights::MAIN_LOCALE);
    }

    public function documents(): array
    {
        return $this->provider->documents();
    }

    public function version(): string
    {
        $row = $this->row();
        if ($row === null) {
            return '';
        }
        $published = strtotime((string) ($row['published_at'] ?? ''));

        return hash('sha256', implode('|', [DraftFields::version($this->provider, $this->key, $this->comparable($this->provider->currentFields($this->key) ?? [])), $row['status'] ?? '', $published ?: '']));
    }

    public function targetVersion(array $row): string
    {
        // Dasselbe, was eine Freigabe prüft: ohne den Prüftermin und bei Freigabepflicht mit dem Text eingebundener Vorlagen.
        return hash('sha256', ApprovalFingerprint::of($this->provider, $this->key, $this->comparable($this->targetFields($row))));
    }

    /** Termine als Zeitpunkt in UTC. @param array<string, mixed> $fields @return array<string, mixed> */
    private function comparable(array $fields): array
    {
        foreach (DraftFields::pack($this->provider->dates(), $fields) as $name => $value) {
            if (array_key_exists($name, $this->provider->dates()) && is_string($value) && str_contains($value, 'T')) {
                $fields[$name] = (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i');
                $time = $this->provider->dates()[$name];
                if ($time !== null) {
                    $fields[$time] = '';
                }
            }
        }

        return $fields;
    }

    public function targetFields(array $row): array
    {
        $draft = $this->isLive($row) ? $this->draft() : null;

        return $draft !== null ? $this->drafts->mergedFields($this->key, $this->provider, $draft) : $this->provider->currentFields($this->key) ?? [];
    }

    public function prepare(string $action, int $userId): ?string
    {
        $this->prepared = null;
        $row = $action === ReleaseRepository::PUBLISH ? $this->row() : null;
        if ($row === null || !$this->isLive($row)) {
            return null;
        }
        $ready = PublishGate::instance()->exempt(fn (): array => $this->drafts->prepareRelease($this->key, $userId));
        if (isset($ready['success'])) {
            return $ready['success'] ? ReleaseService::text('nothing') : (string) ($ready['error'] ?? '');
        }
        $this->prepared = $ready;

        return null;
    }

    public function write(string $action, int $userId, string $moment): array
    {
        $row = $this->row() ?? throw new ReleaseBlocked(ReleaseService::text('missing'));
        $before = ['status' => (string) ($row['status'] ?? ''), 'published_at' => $row['published_at'] ?? null, 'updated_at' => $row['updated_at'] ?? null, 'zone' => date_default_timezone_get()] + $this->origin($row);
        if ($action === ReleaseRepository::UNPUBLISH) {
            $this->withdraw($before['status'], $userId, $moment);

            return $before;
        }

        // Prüft die Freigabe ein letztes Mal und beendet den Durchlauf in derselben Transaktion.
        return ApprovalRunService::getInstance()->forRelease($this->type, $this->key->id, $this->key->locale, function () use ($row, $before, $userId, $moment): array {
            if (!$this->isLive($row)) {
                $this->publishStored($before['status'], $userId, $moment);

                return $before;
            }
            $fields = $this->drafts->writeRelease($this->prepared ?? throw new ReleaseBlocked(ReleaseService::text('changed')), $userId);
            $this->stamp($moment);

            return $before + ['draft' => true, 'fields' => json_decode($fields, true)];
        });
    }

    // ── Rücknahme ───────────────────────────────────────────────────────────────────────────────────────────────

    public function revertRefusals(array $row, array $item, int $userId, ?\Closure $can): array
    {
        $before = $item['before'];
        $reasons = [];
        if (!$this->mayWithdraw($row, $userId, $can)) {
            $reasons[] = self::reason(ReleasePreflight::RIGHT, ReleaseService::text('revert_no_right'));
        }
        if ($before === [] || $item['after_version'] === '') {
            return [...$reasons, self::reason(ReleasePreflight::MISSING, ReleaseService::text('revert_gone'))];
        }
        $held = ReleaseService::getInstance()->holding($this->type, $this->key->id, $this->key->locale);
        if ($held !== null) {
            $reasons[] = self::reason(ReleasePreflight::CONFLICT, ReleaseService::text('revert_held', $held['title']));
        }
        if ($this->version() !== $item['after_version']) {
            return [...$reasons, self::reason(ReleasePreflight::CONFLICT, ReleaseService::text('revert_changed'))];
        }
        if ($item['action'] === ReleaseRepository::UNPUBLISH) {
            $error = PublishGate::instance()->exempt(fn (): ?string => $this->returnRefusal($before, $userId));

            return $error !== null ? [...$reasons, self::reason(ReleasePreflight::INVALID, $error)] : $reasons;
        }
        // Dort läge sonst der zurückgenommene Text. Eine neuere Fassung geht vor.
        if ($this->drafts->find($this->key, $this->provider) !== null) {
            return [...$reasons, self::reason(ReleasePreflight::CONFLICT, ReleaseService::text('revert_draft'))];
        }
        if (!empty($before['draft'])) {
            $error = PublishGate::instance()->exempt(fn (): ?array => $this->drafts->revertRefusal($this->key, (array) $before['fields'], $userId));
            if ($error !== null) {
                $reasons[] = self::reason(ReleasePreflight::INVALID, ReleaseService::text('revert_invalid', (string) ($error['error'] ?? '')));
            }
        }

        return $reasons;
    }

    public function prepareRevert(array $item, int $userId): ?string
    {
        $this->prepared = null;
        if (empty($item['before']['draft'])) {
            return null;
        }
        $ready = PublishGate::instance()->exempt(fn (): array => $this->drafts->prepareRevert($this->key, (array) $item['before']['fields'], $userId));
        if (isset($ready['success'])) {
            return (string) ($ready['error'] ?? '');
        }
        $this->prepared = $ready;

        return null;
    }

    public function revert(array $item, int $userId, string $moment): array
    {
        $row = $this->row() ?? throw new ReleaseBlocked(ReleaseService::text('missing'));
        $before = $item['before'];

        return PublishGate::instance()->exempt(function () use ($row, $item, $before, $userId, $moment): array {
            $done = $this->restore($row, $item, $userId, $moment);
            $this->restoreOrigin($before);

            return $done;
        });
    }

    /** @param array<string, mixed> $row @param ReleaseItem $item @return array<string, mixed> */
    private function restore(array $row, array $item, int $userId, string $moment): array
    {
        $before = $item['before'];
        if (!empty($before['draft'])) {
            // Neuer und alter Text tauschen die Plätze: Bis die Arbeitsfassung angelegt ist, steht der neue hier.
            $fields = $this->drafts->writeRevert($this->prepared ?? throw new ReleaseBlocked(ReleaseService::text('changed')), $userId);
            $this->stamp($moment);

            return ['draft' => true, 'fields' => json_decode($fields, true)];
        }
        $from = (string) ($row['status'] ?? '');
        $published = self::localTime($before);
        if ($item['action'] === ReleaseRepository::UNPUBLISH) {
            $this->bringBack($from, (string) $before['status'], $published, $userId, $moment);

            return ['from' => $from, 'to' => (string) $before['status']];
        }
        // Eingereicht war der Stand vor dem Paket. Nach der Rücknahme beginnt die Prüfung neu.
        $this->takeBack($from, $published, $userId, $moment);

        return ['from' => $from, 'to' => ContentStatus::DRAFT];
    }

    public function announceRevert(array $before, int $userId): void
    {
        if (empty($before['draft'])) {
            $this->announceStatus((string) ($before['from'] ?? ''), (string) ($before['to'] ?? ''), $userId, ReleaseService::text('revert_comment'));

            return;
        }
        // Schließt das Zurückschreiben ab und gibt es bekannt; danach ist Platz für den zurückgenommenen Text.
        $this->drafts->find($this->key);
        $this->drafts->keepReverted($this->key, (array) ($before['fields'] ?? []), $userId);
    }

    /** Veröffentlichungsdatum von damals in der heutigen Zeitzone. @param array<string, mixed> $before */
    private static function localTime(array $before): ?string
    {
        $value = (string) ($before['published_at'] ?? '');
        if ($value === '') {
            return null;
        }
        $zone = (string) ($before['zone'] ?? date_default_timezone_get());

        return (new \DateTimeImmutable($value, new \DateTimeZone($zone)))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    /** Angaben zur Zeile, die jedes Speichern neu setzt und die Rücknahme wiederherstellt. @param array<string, mixed> $row @return array<string, mixed> */
    protected function origin(array $row): array
    {
        return [];
    }

    /** @param array<string, mixed> $before */
    protected function restoreOrigin(array $before): void
    {
    }

    /** Darf das Konto die öffentliche Fassung ersetzen oder zurückziehen? @param array<string, mixed> $row */
    abstract protected function mayWithdraw(array $row, int $userId, ?\Closure $can): bool;

    /** Grund, aus dem ein zurückgezogener Inhalt nicht wieder erscheinen kann. @param array<string, mixed> $before */
    abstract protected function returnRefusal(array $before, int $userId): ?string;

    /** Zurückgezogenen Inhalt wieder veröffentlichen. */
    abstract protected function bringBack(string $from, string $to, ?string $published, int $userId, string $moment): void;

    /** Mit dem Paket erschienenen Inhalt wieder zum Entwurf machen. */
    abstract protected function takeBack(string $from, ?string $published, int $userId, string $moment): void;

    /** Hooks, Verlauf und Versionen zu einem Statuswechsel. */
    abstract protected function announceStatus(string $from, string $to, int $userId, string $comment = ''): void;

    /** Arbeitsfassung, die das Paket veröffentlichen würde. */
    protected function draft(): ?ContentDraft
    {
        $draft = $this->drafts->find($this->key, $this->provider);

        return $draft !== null && $draft->readable && !$draft->isFinished() ? $draft : null;
    }

    /** @return array{code: string, text: string} */
    protected static function reason(string $code, string $text): array
    {
        return ['code' => $code, 'text' => $text];
    }

    /**
     * Gründe gegen das Veröffentlichen der Arbeitsfassung eines öffentlichen Inhalts.
     *
     * @return list<array{code: string, text: string}>
     */
    protected function draftRefusals(int $userId, ?\Closure $can): array
    {
        $error = $this->drafts->releaseRefusal($this->key, $userId, $can);
        $code = (string) ($error['code'] ?? '');
        if ($code === ContentDraftService::CODE_UNCHANGED) {
            return [self::reason(ReleasePreflight::NOTHING, ReleaseService::text('nothing'))];
        }
        $reasons = $error === null ? [] : [self::reason(match ($code) {
            ContentDraftService::CODE_FORBIDDEN, ContentDraftService::CODE_REVIEW => ReleasePreflight::RIGHT,
            ContentDraftService::CODE_CONFLICT => ReleasePreflight::CONFLICT,
            default => ReleasePreflight::INVALID,
        }, (string) ($error['error'] ?? ''))];

        return [...$reasons, ...$this->approvalRefusals()];
    }

    /** @return list<array{code: string, text: string}> */
    protected function approvalRefusals(): array
    {
        $refusal = ApprovalRunService::getInstance()->releaseRefusal($this->type, $this->key->id, $this->key->locale);

        return $refusal !== null ? [self::reason(ReleasePreflight::APPROVAL, $refusal)] : [];
    }

    /** Noch nicht veröffentlichten Stand veröffentlichen. */
    abstract protected function publishStored(string $from, int $userId, string $moment): void;

    abstract protected function withdraw(string $from, int $userId, string $moment): void;

    /** Gemeinsames Änderungsdatum für einen Inhalt, der schon öffentlich war; sein Veröffentlichungsdatum bleibt. */
    abstract protected function stamp(string $moment): void;
}
