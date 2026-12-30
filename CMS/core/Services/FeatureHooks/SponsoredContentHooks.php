<?php
/**
 * Hooks der Kennzeichnung „Gesponsert / Anzeige“ (4.3.5, S-01/S-03).
 *
 * Speichern: Filter `cms_prepare_post_save_payload` (Priorität 40). `PostsModule::save()` baut `post_meta_json` aus den
 * Vorlagenfeldern neu (ohne Vorlagenfelder `null`); dieser Hook führt den reservierten Block `_cms` danach wieder
 * zusammen:
 * - Formular mit `sponsored_present=1`: Zustand aus den Feldern (`SponsoredContentService::normalizeInput()`);
 *   `set_by`/`set_at` setzt der Server, nur wenn sich sichtbare Angaben ändern.
 * - Ohne `sponsored_present` (Mitglieder-Entwurf, Plugins, Importe über `save()`): `_cms` aus der gespeicherten Zeile
 *   bleibt unverändert erhalten.
 * Ist der Beitrag nicht gekennzeichnet und gab es keinen `_cms`-Block, bleibt `post_meta_json` unangetastet.
 *
 * Rechte (S-03, D435-14): Setzen und Ändern mit Bearbeitungsrecht (prüft `PostsModule::save()`). Entfernen bei einem
 * veröffentlichten Beitrag (Status `published`, auch geplant) nur mit Veröffentlichungsrecht
 * (`ContentWorkflow::canChangePublished`, ohne Vier-Augen-Regel); sonst bleibt der alte Zustand und `consumeNotice()` liefert
 * eine Meldung für die Speicherantwort.
 *
 * Nachweis (S-03, D435-13): Jede Änderung (an, aus, Kennzeichnung, Sponsor, Hinweistext) schreibt nach erfolgreichem
 * Speichern (`cms_after_post_save`) einen Audit-Eintrag `post.sponsored_changed` (Kategorie `content`) mit altem und
 * neuem Zustand. Der Inhaltsaustausch schreibt denselben Eintrag über `recordChange()` mit `source = import`.
 * Revisionen enthalten die Kennzeichnung nicht (`post_revisions` hat kein `post_meta_json`).
 *
 * @package CMSv2\Core\Services\FeatureHooks
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\SponsoredContentService;

if (!defined('ABSPATH')) {
    exit;
}

final class SponsoredContentHooks
{
    public const SAVE_PRIORITY = 40;
    public const AUDIT_ACTION = 'post.sponsored_changed';

    /** @var array{id:int,old:?array,new:?array,present:bool,error:?string,denied:bool,notice:?string}|null */
    private static ?array $lastDecision = null;

    /** @var array{id:int,old:?array,new:?array,user_id:int}|null Änderung, die nach erfolgreichem Speichern protokolliert wird */
    private static ?array $pendingAudit = null;

    /** @var (\Closure(string): bool)|null Capability-Abfrage des handelnden Kontos (Standard: `Auth`) */
    private static ?\Closure $capabilityResolver = null;

    public static function register(): void
    {
        Hooks::addFilter('cms_prepare_post_save_payload', [self::class, 'filterSavePayload'], self::SAVE_PRIORITY);
        Hooks::addAction('cms_after_post_save', static function (mixed $id = 0): void {
            SponsoredContentService::getInstance()->forgetCache('post', (int) $id);
        }, 5);
        Hooks::addAction('cms_after_post_save', [self::class, 'auditAfterSave'], 20);
    }

    /**
     * Capability-Abfrage ersetzen (Konsole, Tests); `null` stellt `Auth::hasCapability()` wieder her.
     *
     * @param (callable(string): bool)|null $resolver
     */
    public static function setCapabilityResolver(?callable $resolver): void
    {
        self::$capabilityResolver = $resolver !== null ? \Closure::fromCallable($resolver) : null;
    }

    /**
     * @param mixed $payload Speicher-Payload aus `PostsModule::save()`
     * @param mixed $post    Rohdaten des Formulars
     */
    public static function filterSavePayload(mixed $payload = [], mixed $post = [], mixed $id = 0, mixed $userId = 0): mixed
    {
        self::$pendingAudit = null;
        if (!is_array($payload) || !array_key_exists('post_meta_json', $payload)) {
            return $payload;
        }

        try {
            $service = SponsoredContentService::getInstance();
            $postId = (int) $id;
            $stored = $postId > 0 ? self::loadStoredRow($postId) : null;
            $storedJson = $stored['post_meta_json'] ?? null;
            $old = $service->fromMetaJson($storedJson);
            $input = $service->normalizeInput(is_array($post) ? $post : []);

            $new = $old;
            $denied = false;
            $notice = null;
            if ($input['present']) {
                $new = $input['value'];
                if ($new === null && $old !== null && ($stored['status'] ?? '') === 'published'
                    && !self::mayRemove((int) $userId, (int) ($stored['author_id'] ?? 0))) {
                    // D435-14: Eine Kennzeichnung verschwindet nicht still.
                    $new = $old;
                    $denied = true;
                    $notice = self::translate(
                        'posts.sponsored.removal_denied',
                        'Die Kennzeichnung „Anzeige“ bleibt bestehen: Bei veröffentlichten Beiträgen darf sie nur entfernen, wer Beiträge veröffentlichen darf.'
                    );
                } elseif ($new !== null) {
                    if ($old !== null && $service->sameDisclosure($old, $new)) {
                        $new['set_by'] = $old['set_by'];
                        $new['set_at'] = $old['set_at'];
                    } else {
                        $new['set_by'] = max(0, (int) $userId);
                        $new['set_at'] = date(DATE_ATOM);
                    }
                }
            }

            self::$lastDecision = [
                'id' => $postId,
                'old' => $old,
                'new' => $new,
                'present' => $input['present'],
                'error' => $input['error'],
                'denied' => $denied,
                'notice' => $notice,
            ];
            if (!$service->sameDisclosure($old, $new)) {
                self::$pendingAudit = ['id' => $postId, 'old' => $old, 'new' => $new, 'user_id' => max(0, (int) $userId)];
            }

            $templateJson = is_string($payload['post_meta_json']) ? $payload['post_meta_json'] : null;
            $hasReserved = $service->carryReservedNamespace(null, $storedJson) !== null;
            if ($new === null && !$hasReserved) {
                return $payload;
            }

            $merged = $service->carryReservedNamespace($templateJson, $storedJson);
            $payload['post_meta_json'] = $service->mergeIntoMetaJson($merged, $new);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('core.sponsored')->warning('Kennzeichnung „Anzeige“ konnte nicht übernommen werden.', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }

        return $payload;
    }

    /**
     * Audit-Eintrag nach erfolgreichem Speichern (`cms_after_post_save`). Läuft nur für den Speichervorgang, dessen
     * Filter die Änderung vorgemerkt hat (Bulk-Aktionen schicken kein `post_meta_json` und schreiben nichts).
     */
    public static function auditAfterSave(mixed $id = 0, mixed $payload = [], mixed $post = []): void
    {
        $pending = self::$pendingAudit;
        if ($pending === null || !is_array($payload) || !array_key_exists('post_meta_json', $payload)) {
            return;
        }
        $postId = (int) $id;
        if ($postId <= 0 || ($pending['id'] !== 0 && $pending['id'] !== $postId)) {
            return;
        }
        self::$pendingAudit = null;

        self::recordChange($postId, $pending['old'], $pending['new'], $pending['user_id']);
    }

    /**
     * Audit-Eintrag `post.sponsored_changed` für eine gespeicherte Änderung schreiben (Speichern im Editor über
     * `auditAfterSave()`, Inhaltsaustausch direkt). Ohne sichtbare Änderung (`sameDisclosure`) entsteht kein Eintrag.
     * `$source` (z. B. `import`) landet in den Metadaten, wenn gesetzt.
     *
     * @param array<string,mixed>|null $old
     * @param array<string,mixed>|null $new
     */
    public static function recordChange(int $postId, ?array $old, ?array $new, int $userId, string $source = ''): void
    {
        if ($postId <= 0 || SponsoredContentService::getInstance()->sameDisclosure($old, $new)) {
            return;
        }
        $change = $old === null ? 'enabled' : ($new === null ? 'removed' : 'changed');
        $description = match ($change) {
            'enabled' => sprintf('Beitrag #%d als Anzeige gekennzeichnet', $postId),
            'removed' => sprintf('Kennzeichnung „Anzeige“ von Beitrag #%d entfernt', $postId),
            default => sprintf('Kennzeichnung „Anzeige“ von Beitrag #%d geändert', $postId),
        };

        try {
            AuditLogger::instance()->log(
                AuditLogger::CAT_CONTENT,
                self::AUDIT_ACTION,
                $description,
                'post',
                $postId,
                [
                    'change' => $change,
                    'old' => self::auditState($old),
                    'new' => self::auditState($new),
                    'user_id' => max(0, $userId),
                ] + ($source !== '' ? ['source' => $source] : []),
                $change === 'removed' ? 'warning' : 'info'
            );
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('core.sponsored')->warning('Audit-Eintrag zur Kennzeichnung „Anzeige“ fehlgeschlagen.', [
                'post_id' => $postId,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Ergebnis des letzten Speicherfilters (alt/neu, ob die Formulargruppe mitgeschickt wurde, Fehler der Sponsor-URL,
     * abgelehntes Entfernen samt Meldung).
     *
     * @return array{id:int,old:?array,new:?array,present:bool,error:?string,denied:bool,notice:?string}|null
     */
    public static function lastDecision(): ?array
    {
        return self::$lastDecision;
    }

    /**
     * Meldung des letzten Speicherfilters für Beitrag `$id` einmalig abholen (z. B. „Entfernen abgelehnt“); ein Filterlauf
     * für einen neuen Beitrag (ID 0) passt zu jeder ID. `null`, wenn es nichts zu melden gibt.
     */
    public static function consumeNotice(int $id): ?string
    {
        $decision = self::$lastDecision;
        if ($decision === null || $decision['notice'] === null || ($decision['id'] !== 0 && $decision['id'] !== $id)) {
            return null;
        }
        self::$lastDecision['notice'] = null;

        return $decision['notice'];
    }

    /** Darf `$userId` die Kennzeichnung eines veröffentlichten Beitrags von `$authorId` entfernen? */
    public static function mayRemove(int $userId, int $authorId): bool
    {
        $resolver = self::$capabilityResolver ?? static function (string $capability): bool {
            try {
                return Auth::instance()->hasCapability($capability);
            } catch (\Throwable) {
                return false;
            }
        };

        return ContentWorkflow::canChangePublished(ContentWorkflow::TYPE_POST, $userId, $authorId, $resolver);
    }

    /**
     * @param array<string,mixed>|null $state
     * @return array<string,string>|null
     */
    private static function auditState(?array $state): ?array
    {
        if ($state === null) {
            return null;
        }

        return [
            'label' => (string) ($state['label'] ?? ''),
            'sponsor_name' => (string) ($state['sponsor_name'] ?? ''),
            'sponsor_url' => (string) ($state['sponsor_url'] ?? ''),
            'disclosure' => (string) ($state['disclosure'] ?? ''),
        ];
    }

    /** @return array{post_meta_json:?string,status:string,author_id:int}|null */
    private static function loadStoredRow(int $id): ?array
    {
        $db = Database::instance();
        $row = $db->get_row("SELECT post_meta_json, status, author_id FROM {$db->getPrefix()}posts WHERE id = ? LIMIT 1", [$id]);
        if ($row === null) {
            return null;
        }
        $row = (array) $row;

        return [
            'post_meta_json' => is_string($row['post_meta_json'] ?? null) ? $row['post_meta_json'] : null,
            'status' => (string) ($row['status'] ?? ''),
            'author_id' => (int) ($row['author_id'] ?? 0),
        ];
    }

    private static function translate(string $key, string $fallback): string
    {
        try {
            $text = \CMS\Services\TranslationService::getInstance()->translate($key);

            return $text !== '' && $text !== $key ? $text : $fallback;
        } catch (\Throwable) {
            return $fallback;
        }
    }
}
