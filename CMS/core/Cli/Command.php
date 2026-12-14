<?php
declare(strict_types=1);

namespace CMS\Cli;

use CMS\Ops\RunResult;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Ein Konsolenbefehl (4.3, W2.0). Der Name ist der Schlüssel, unter dem der Befehl registriert ist (`bereich:aktion`).
 *
 * Die {@see Application} prüft Optionen und Argumente gegen {@see options()} und {@see arguments()}, verlangt bei
 * {@see destructive()} eine Bestätigung, führt bei {@see preflightProfile()} die Vorprüfung aus und schreibt bei
 * {@see writes()} genau einen Audit-Eintrag. Eigene Befehle erben am einfachsten von {@see AbstractCommand}.
 */
interface Command
{
    /** Eine Zeile für die Befehlsübersicht. */
    public function description(): string;

    /**
     * Optionen des Befehls ohne die globalen Optionen.
     *
     * - `value`: `true` = nimmt einen Wert (`--name=wert` oder `--name wert`), sonst Schalter;
     * - `choices`: erlaubte Werte;
     * - `sensitive`: Wert erscheint nie im Audit;
     * - `required`: Pflicht (seit 4.3.0); fehlt sie oder ist der Wert leer, ist das ein Benutzungsfehler vor dem Laden
     *   des CMS;
     * - `description`: Text für die Hilfe.
     *
     * @return array<string, array{value?: bool, choices?: list<string>, sensitive?: bool, required?: bool, description?: string}>
     */
    public function options(): array;

    /**
     * Positionsargumente in Reihenfolge.
     *
     * @return array<string, array{required?: bool, description?: string}>
     */
    public function arguments(): array;

    /** Schreibender Befehl: Audit-Eintrag nach dem Lauf. */
    public function writes(): bool;

    /** Zerstörender Befehl: Bestätigung (`--yes` oder Rückfrage im Terminal). Gilt zugleich als schreibend. */
    public function destructive(): bool;

    /** Kategorie des Audit-Eintrags (`system`, `user`, `setting`, …). */
    public function auditCategory(): string;

    /** Profil der Vorprüfung (`Preflight::PROFILES`) oder null für keine. */
    public function preflightProfile(): ?string;

    public function execute(Input $input, Output $output): RunResult;
}
