<?php
/** Teil von download-github: Regeln des Abgleichs ohne Datenbank – Einstellungen, Feldprüfung, Meldungen (T453-40, T453-48, T453-50). */

declare(strict_types=1);

use CMS\Services\Downloads\Github\{ReleaseMapper, SourceFields, SourceRepository, SourceSettings};

T::run('Einstellungen einer Verbindung', static function (): void {
    $vorgabe = SourceSettings::normalize([]);
    T::same(['report', 'apply', 'view', 'repository', 'page', [], '*.zip', false, ''], [$vorgabe['new_entries'], $vorgabe['updates'], $vorgabe['file_link'], $vorgabe['target'], $vorgabe['project_link'], $vorgabe['extensions'], $vorgabe['pattern'], $vorgabe['prereleases'], $vorgabe['access_level']], 'Vorgaben');
    $fremd = SourceSettings::normalize(['new_entries' => 'alles', 'updates' => ['x'], 'extensions' => '*.ZIP; .pdf,zip "b" tar.gz', 'pattern' => '../x', 'access_level' => 'geheim', 'project_link' => 'asset']);
    T::same(['report', 'apply', ['pdf', 'zip'], '*.zip', '', 'page'], [$fremd['new_entries'], $fremd['updates'], $fremd['extensions'], $fremd['pattern'], $fremd['access_level'], $fremd['project_link']], 'Unbekanntes fällt auf die Vorgabe zurück');
    T::check(SourceRepository::targetHash(1, 'main', 'folder', 'Tool') !== SourceRepository::targetHash(1, 'main', 'folder', 'tool'), 'Ziele unterscheiden Groß- und Kleinschreibung');
});

T::run('Feldprüfung', static function (): void {
    T::same(SourceFields::hash('tags', ['b', 'a', 'b']), SourceFields::hash('tags', ['a', 'b']), 'Schlagwörter zählen als Menge');
    $gemerkt = SourceFields::hashes(['summary' => 'alt', 'license' => 'MIT', 'tags' => ['a']]);
    T::same(['write' => ['summary'], 'kept' => ['license'], 'settled' => ['tags']], SourceFields::diff($gemerkt, ['summary' => 'alt', 'license' => '', 'tags' => ['neu']], ['summary' => 'neu', 'license' => 'GPL', 'tags' => ['neu']]), 'Abgleich: schreiben, behalten, erledigt');
    T::check(SourceFields::isOwn('summary', '', SourceFields::OWN) && SourceFields::isOwn('summary', 'x', null), 'ohne Prüfsumme gehört das Feld dem Betreiber');
    $offen = SourceFields::hashes(['a' => '1', 'b' => '1', 'c' => '1', 'd' => '1']);
    $ergebnis = SourceFields::edited($offen, ['a' => '2', 'b' => '1', 'c' => '2', 'd' => '2'], ['a' => '1', 'b' => '3', 'c' => '3', 'd' => '2']);
    T::same([['a', 'd'], ['c']], [$ergebnis['unchanged'], array_keys($ergebnis['conflicts'])], 'Editor: nur c haben beide verschieden geändert');
    T::same(['unchanged' => [], 'conflicts' => []], SourceFields::edited(['a' => 'kaputt'], ['a' => '1'], ['a' => '2']), 'ungültige Prüfsumme: speichern wie ohne');
});

T::run('Versionsnummern', static function (): void {
    T::same(['1.0', '2026-12-31', '2026-12-31-3'], [ReleaseMapper::number('v1.0'), ReleaseMapper::standNumber('2026-12-31', ['1.0']), ReleaseMapper::standNumber('2026-12-31', ['2026-12-31', '2026-12-31-2'])], 'Tag und Stand');
    T::same(50, strlen(ReleaseMapper::number(str_repeat('a', 80))), 'zu lange Tags haben genau 50 Zeichen');
    T::same(null, ReleaseMapper::freeNumber('V1.0', 5, ['1.0' => 0]), 'eigene Version behält ihre Nummer');
});

T::run('Meldungen', static function (): void {
    $gruende = [];
    foreach (glob(ABSPATH . 'core/Services/Downloads/Github/*.php') ?: [] as $datei) {
        preg_match_all("/new SourceException\('([a-z_]+)'/", (string) file_get_contents($datei), $treffer);
        $gruende = [...$gruende, ...$treffer[1]];
    }
    $gruende = array_diff(array_unique([...$gruende, 'link_too_long', 'link_domain', 'no_release', 'asset_matches', 'conflict']), ['link_']);
    foreach (['de', 'en'] as $sprache) {
        $texte = (string) file_get_contents(ABSPATH . 'lang/' . $sprache . '.yaml');
        T::same([], array_values(array_filter($gruende, static fn (string $grund): bool => !str_contains($texte, '"downloads.source.error.' . $grund . '": "'))), 'jeder Grund hat einen Text: ' . $sprache);
    }
    T::check(count($gruende) > 15, 'Gründe gefunden');
});
