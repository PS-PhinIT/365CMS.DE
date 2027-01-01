<?php
/**
 * Ein Inhalt oder eine Sprachfassung in einem Release-Paket (4.5.1). Geschrieben wird über dieselben Phasen wie beim einzelnen
 * Veröffentlichen; ein zweiter Weg zum Speichern entsteht nicht.
 *
 * `write()` und `lockRow()` laufen in der Transaktion des Pakets. Dort gilt: nur `Database::execute()`, keine Änderung am Schema, keine
 * Dateien, kein Netz, keine Hooks. Ein Deadlock muss beim Aufrufer ankommen.
 *
 * @package CMSv2\Core\Services\Content\Releases
 */

declare(strict_types=1);

namespace CMS\Services\Content\Releases;

use CMS\Services\Content\Drafts\DraftKey;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type ReleaseItem from ReleaseRepository
 * @phpstan-type Reason array{code: string, text: string}
 * @phpstan-type Address array{scope: string, locale: string, slug: string, current: string, path: string, new: bool}
 */
interface ReleasableContent
{
    public function key(): DraftKey;

    /** In der Transaktion, vor dem ersten Lesen: Zeile für andere Schreiber sperren. */
    public function lockRow(): void;

    /** @return array<string, mixed>|null null: fehlt oder liegt im Papierkorb */
    public function row(): ?array;

    /** Darf das Konto den Inhalt bearbeiten? @param array<string, mixed> $row @param (\Closure(string): bool)|null $can */
    public function canEdit(array $row, int $userId, ?\Closure $can = null): bool;

    /** Ist schon eine Fassung veröffentlicht, geplant oder privat? @param array<string, mixed> $row */
    public function isLive(array $row): bool;

    /**
     * Was gegen die Aktion spricht, soweit es nur diesen Inhalt betrifft. Schreibt nichts.
     *
     * @param array<string, mixed> $row
     * @param (\Closure(string): bool)|null $can Rechte des handelnden Kontos; ohne Angabe die des angemeldeten
     * @param int $at Zeitpunkt, zu dem das Paket erscheint
     * @return list<Reason>
     */
    public function refusals(array $row, string $action, int $userId, ?\Closure $can, int $at): array;

    /**
     * Felder, wie sie nach dem Paket dastehen.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function targetFields(array $row): array;

    /** @return list<string> Felder aus `targetFields()` mit Inhalt, in dem Links stehen können */
    public function documents(): array;

    /**
     * Öffentliche Adressen nach dem Paket.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $fields aus `targetFields()`; leer für die heutigen Adressen
     * @param int $at Zeitpunkt, zu dem das Paket erscheint
     * @return list<Address>
     */
    public function addresses(array $row, array $fields, int $at): array;

    /** Vor der Transaktion: Arbeitsfassung prüfen, Medien verschieben. @return string|null Grund, aus dem es nicht weitergeht */
    public function prepare(string $action, int $userId): ?string;

    /**
     * Aktion in der Transaktion ausführen.
     *
     * @param string $moment gemeinsamer Zeitpunkt des Pakets
     * @return array<string, mixed> Stand davor für die Rücknahme, ohne Konten
     */
    public function write(string $action, int $userId, string $moment): array;

    /**
     * Fingerabdruck der öffentlichen Felder samt Status und Veröffentlichungsdatum; daran erkennt die Rücknahme spätere Änderungen.
     * Der Autor gehört nicht dazu: Wird sein Konto gelöscht, bleibt das Paket zurücknehmbar. Zeiten zählen als Zeitpunkt, ein Wechsel der
     * Zeitzone ist keine Änderung.
     */
    public function version(): string;

    /** Fingerabdruck der Felder, die das Paket veröffentlichen würde. @param array<string, mixed> $row */
    public function targetVersion(array $row): string;

    /**
     * Folgeaktionen nach dem Commit, allein aus dem gespeicherten Stand. Darf nach einem Abbruch ein zweites Mal laufen.
     *
     * @param array<string, mixed> $before aus `write()`
     */
    public function announce(string $action, array $before, int $userId): void;

    /**
     * Was gegen die Rücknahme dieses Eintrags spricht. Schreibt nichts.
     *
     * @param array<string, mixed> $row
     * @param ReleaseItem $item mit dem Stand davor
     * @param (\Closure(string): bool)|null $can
     * @return list<Reason>
     */
    public function revertRefusals(array $row, array $item, int $userId, ?\Closure $can): array;

    /** Vor der Transaktion der Rücknahme. @param ReleaseItem $item @return string|null Grund, aus dem es nicht weitergeht */
    public function prepareRevert(array $item, int $userId): ?string;

    /**
     * Den Stand vor dem Paket in der Transaktion wiederherstellen.
     *
     * @param ReleaseItem $item
     * @return array<string, mixed> Angaben für `announceRevert()`; sie ersetzen den Stand davor
     */
    public function revert(array $item, int $userId, string $moment): array;

    /**
     * Folgeaktionen der Rücknahme nach dem Commit; der zurückgenommene Text wird zur Arbeitsfassung. Darf ein zweites Mal laufen.
     *
     * @param array<string, mixed> $before aus `revert()`
     */
    public function announceRevert(array $before, int $userId): void;

    public function editUrl(): string;
}
