<?php
/**
 * Was der Dienst für Arbeitsfassungen über einen Inhaltstyp wissen muss (4.5.0). Der Provider speichert nicht auf eigenem Weg, sondern
 * führt die Phasen des Moduls aus, das den Inhalt auch direkt speichert.
 *
 * Reihenfolge beim Veröffentlichen: `clean()`, `check()`, `prepare()`, `apply()`, `announce()`. Nur `apply()` läuft in der Transaktion.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

if (!defined('ABSPATH')) {
    exit;
}

interface DraftProvider
{
    /** Typ aus `TranslationRepository::TYPES`. */
    public function type(): string;

    /**
     * Provider für genau diesen Inhalt. Meist derselbe; ein anderer, wenn Felder davon abhängen, etwa beim Eintrag eines Inhaltstyps oder
     * bei einer Fassung aus `content_translations`. `ContentDraftService` und `DraftEditor` arbeiten nur mit dem Ergebnis.
     */
    public function forKey(DraftKey $key): self;

    /**
     * Typ in ContentWorkflow; leer, wenn es für diesen Inhalt keine Freigabe gibt.
     *
     * @param array<string, mixed> $row
     */
    public function workflowType(array $row): string;

    /** @return array<string, list<string>> Gruppe (`de`, `en`, `shared`) => Felder */
    public function fields(): array;

    /**
     * Felder, die nur zusammen Sinn ergeben und deshalb gemeinsam verglichen und übernommen werden, z. B. Datum und Uhrzeit. Jedes
     * andere Feld steht für sich.
     *
     * @return array<string, list<string>> Name => Felder
     */
    public function units(): array;

    /** @return list<string> Einheiten, die nur neben anderen zählen: Weicht sonst nichts ab, ist die Fassung unverändert */
    public function accompanying(): array;

    /** @return list<string> Felder mit einem Editor.js-Dokument; die Oberfläche vergleicht sie blockweise */
    public function documents(): array;

    /** @return array<string, ?string> Datumsfeld => Uhrzeitfeld (null: nur Tag); diese Werte speichert die Fassung mit Zonenabstand */
    public function dates(): array;

    /** Wert eines Felds ohne Unterschiede, die keine Änderung sind, etwa die Reihenfolge der Schlagwörter. */
    public function comparable(string $field, mixed $value): mixed;

    /**
     * Lesbarer Wert einer Einheit für den Vergleich, reiner Text ohne HTML. Editor.js-Inhalte vergleicht `DraftEditor` blockweise.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed>|null $before Werte vor der Änderung. Unterscheiden sich Felder, die das angemeldete Konto nicht sehen
     *        darf, nennt der Text nur, dass es so ist
     */
    public function describe(string $unit, array $values, ?array $before = null): string;

    /**
     * Was beim Veröffentlichen anders ausfällt, als die Felder vermuten lassen: gelöschte Kategorien, neue Schlagwörter.
     *
     * @param array<string, mixed> $fields
     * @return list<string> Sätze für die Oberfläche
     */
    public function notes(array $fields): array;

    /**
     * Feldwerte aus einem abgeschickten Editorformular; weggelassene Kästchen bedeuten „aus“.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function formFields(array $post): array;

    /**
     * Eingaben um das ergänzen, was sie nicht nennen, etwa eigene Felder, die nur eine andere Rolle sieht.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    public function completeInput(array $input, array $current): array;

    /**
     * Vor dem Abgleich mit der veröffentlichten Fassung: Teile eines zusammengesetzten Felds, die nur dort geändert wurden, etwa ein
     * einzelnes eigenes Feld, in Fassung und Ausgangsstand nachziehen. Übrig bleibt, was die Fassung selbst geändert hat.
     *
     * @param array<string, mixed> $draft
     * @param array<string, mixed> $base
     * @param array<string, mixed> $published
     * @return array{array<string, mixed>, array<string, mixed>} Fassung und Ausgangsstand
     */
    public function carryOver(array $draft, array $base, array $published): array;

    /**
     * Status und Termine, wie das Formular sie zeigt. Sie stehen nicht in der Fassung.
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    public function controls(array $row): array;

    /**
     * Angaben aus `controls()`, die zusammengehören. Der Name ist zugleich die Bezeichnung `content_drafts.control.<Name>`; das erste Feld
     * entscheidet, ob das Formular die Angabe enthält.
     *
     * @return array<string, array{fields: list<string>, clearable: bool}> `clearable`: leer heißt „keins“ statt „unverändert“
     */
    public function controlUnits(): array;

    /** @return list<string> Angaben, die es nur im Formular gibt und die beim Veröffentlichen wirken, wenn etwas darin steht, z. B. `publish_intent` */
    public function controlActions(): array;

    /**
     * Lesbarer Wert einer Angabe aus `controlUnits()` für die Rückfrage.
     *
     * @param array<string, string> $values
     */
    public function describeControl(string $unit, array $values): string;

    /** @return array<string, mixed>|null veröffentlichte Zeile */
    public function row(DraftKey $key): ?array;

    /**
     * Ist hier eine neue Arbeitsfassung möglich? Ja, wenn die Fassung öffentlich, geplant oder privat ist.
     *
     * @param array<string, mixed> $row
     */
    public function supports(DraftKey $key, array $row): bool;

    /** @return array<string, mixed>|null veröffentlichter Stand aller Felder, frisch gelesen */
    public function currentFields(DraftKey $key): ?array;

    /** Version dieses Stands je Gruppe; ohne Status und Termine. */
    public function currentVersion(DraftKey $key): string;

    /**
     * Version der Zeile samt Status und Terminen; ändert sie sich, darf ein vorbereiteter Stand nicht mehr geschrieben werden. Ohne
     * Bearbeitungssperre (`EditLockService::supports()`) muss es derselbe Fingerabdruck sein, den das Formular als `edit_base_version`
     * trägt (`EditVersionGuard::fingerprint()`).
     */
    public function rowVersion(DraftKey $key): string;

    /**
     * Prüft und bereinigt eine vollständige Feldmenge, ohne zu schreiben. Prüft keine Kontorechte außer dem zum Hochladen.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $accepted bisherige Werte der Fassung: Temporäre Dateien darin hat schon jemand mit dem nötigen Recht
     *        eingetragen, und halb getippte Eingaben ändern sie beim automatischen Speichern nicht
     * @param array<string, string> $controls geänderte Angaben zu Status und Terminen, die mit veröffentlicht werden
     * @return DraftChange|array{success: false, error: string}
     */
    public function clean(DraftKey $key, array $fields, int $userId, array $accepted = [], bool $autosave = false, array $controls = []): DraftChange|array;

    /**
     * Zeile für die Vorschau. Prüft keine Kontorechte; das tut, wer sie ausgibt.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>|null
     */
    public function previewRow(DraftKey $key, array $fields, string $locale = 'de'): ?array;

    /**
     * @param array<string, mixed> $row
     * @param (\Closure(string): bool)|null $can Rechte des handelnden Kontos; ohne Angabe die des angemeldeten
     */
    public function canEdit(array $row, int $userId, ?\Closure $can = null): bool;

    /**
     * Darf das Konto die öffentliche Fassung ändern (PublishGate)?
     *
     * @param array<string, mixed> $row
     * @param (\Closure(string): bool)|null $can
     */
    public function canPublish(array $row, int $userId, ?\Closure $can = null): bool;

    /** @return array<string, mixed>|null Fehlerantwort mit dem Grund gegen eine Veröffentlichung, sonst null */
    public function check(DraftChange $change): ?array;

    /**
     * Vor der Transaktion: Dienste erzeugen, Medien verschieben, Schlagwörter anlegen.
     *
     * @param \Closure(array<string, mixed>): void $moved bekommt Felder mit neuen Medienadressen, sobald Dateien verschoben sind
     * @return array<string, mixed>|null Fehlerantwort oder null
     */
    public function prepare(DraftChange $change, \Closure $moved): ?array;

    /**
     * Schreibt nur in die Datenbank, auch in einer äußeren Transaktion.
     *
     * @throws StaleContentException wenn die Zeile nicht mehr `DraftChange::$rowVersion` entspricht
     */
    public function apply(DraftChange $change): void;

    /** Nach dem Commit: Weiterleitungen, Hooks, Revision, Cache. Darf ein zweites Mal laufen. @return array<string, mixed> Antwort des Speicherns */
    public function announce(DraftChange $change): array;

    /**
     * Vorgang nach einem Abbruch zwischen `apply()` und `announce()` wiederherstellen.
     *
     * @param array<string, mixed> $fields veröffentlichte Werte
     * @param array<string, mixed> $base Stand vor der Veröffentlichung
     */
    public function resume(DraftKey $key, array $fields, array $base, int $userId): ?DraftChange;

    public function editUrl(DraftKey $key): string;
}
