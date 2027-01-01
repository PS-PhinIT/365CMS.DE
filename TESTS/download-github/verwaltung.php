<?php
/** Teil von download-github: Verwaltung des Abgleichs über echtes HTTP, ohne JavaScript (T453-30 bis -32, -35, -46 bis -48, -60), und im Browser. */

declare(strict_types=1);

require_once __DIR__ . '/formular.php';
require_once dirname(__DIR__) . '/download-images/helfer.php';

/** Ablauf einer Verwaltungsprüfung: eine Kategorie und ein Repository je Abschnitt */
final class Verwaltung
{
    public const TAB = '/admin/downloads?tab=connections';
    public readonly Formular $admin;
    public readonly NachgestelltesGithub $hub;
    public readonly PDO $pdo;

    public function __construct(public readonly LiveSite $site)
    {
        $this->pdo = $site->pdo();
        $this->hub = new NachgestelltesGithub();
        // Vor dem ersten Aufruf: Der Webserver merkt sich den Vorspann für kurze Zeit.
        $this->hub->einrichten($site);
        $this->admin = new Formular($site, (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD));
        $site->createUser('dora', 'Abgleich-Kennwort-7!dora', 'editor');
        $site->grant('editor', 'manage_downloads');
        $site->grant('editor', 'media.upload', false);
    }

    public function kategorie(string $name): int
    {
        $this->admin->oeffne('/admin/downloads?tab=categories');
        $this->admin->sende('save_category', ['name' => $name]);

        return (int) $this->wert("SELECT id FROM cms_downloads_terms WHERE term_type = 'category' AND name = ?", [$name]);
    }

    /** @param array<string, string|array<string, string>> $dateien */
    public function github(string $repo, array $dateien, string $datum = '2026-12-31T10:00:00Z', array $felder = []): void
    {
        $this->hub->repo($repo, $felder + ['license' => 'MIT']);
        $this->hub->commit($repo, 'main', $dateien, $datum);
        $this->hub->einrichten($this->site);
    }

    /** Über das Formular verbinden; Nummer der Verbindung */
    public function verbinden(int $kategorie, string $adresse, array $felder = []): int
    {
        $this->admin->oeffne(self::TAB . '&action=connect&category=' . $kategorie);
        $this->admin->sende('source_connect', $felder + ['address' => $adresse]);

        return (int) $this->wert('SELECT MAX(id) FROM cms_downloads_sources');
    }

    /** Auswählen und ohne weitere Angaben anlegen; Pfad => Nummer */
    public function anlegen(int $quelle, array $pfade, string $status = 'published'): array
    {
        foreach ($pfade as $pfad) {
            $ordner = str_contains($pfad, '/') ? dirname($pfad) : '';
            $this->auswahl($quelle, $ordner);
            $this->admin->sende('source_select', ['paths[]' => [...$this->gewaehlt(), $pfad]]);
        }
        $this->auswahl($quelle);
        $this->admin->sende('source_select', [], 'next');
        $this->admin->sende('source_preview', ['status' => $status], 'create');

        return $this->eintraege($quelle);
    }

    public function auswahl(int $quelle, string $ordner = '', string $mehr = ''): int
    {
        return $this->admin->oeffne(self::TAB . "&source={$quelle}&step=select&folder=" . rawurlencode($ordner) . $mehr);
    }

    /** @return list<string> angekreuzte Pfade der offenen Seite */
    public function gewaehlt(): array
    {
        return array_map(static fn (DOMElement $feld): string => $feld->getAttribute('value'), $this->admin->alle('//input[@name="paths[]" and @checked]'));
    }

    public function eintraege(int $quelle): array
    {
        return array_column($this->zeilen('SELECT path, download_id FROM cms_downloads_source_items WHERE source_id = ? AND download_id IS NOT NULL ORDER BY path', [$quelle]), 'download_id', 'path');
    }

    public function zustaende(int $quelle): array
    {
        return array_column($this->zeilen('SELECT path, state FROM cms_downloads_source_items WHERE source_id = ? ORDER BY path', [$quelle]), 'state', 'path');
    }

    public function detail(int $quelle, string $mehr = ''): int
    {
        return $this->admin->oeffne(self::TAB . "&source={$quelle}{$mehr}");
    }

    /** „Jetzt abgleichen“; Text des Berichts */
    public function abgleich(int $quelle): string
    {
        $this->detail($quelle);
        $this->admin->sende('source_sync');

        return $this->admin->text('//*[@id="cms-main"]');
    }

    /** Sammelaktion auf Pfade der Verbindung, mit Rückfrage */
    public function sammel(int $quelle, string $aktion, array $pfade): string
    {
        $ids = array_map(fn (string $pfad): string => (string) $this->wert('SELECT id FROM cms_downloads_source_items WHERE source_id = ? AND path = ?', [$quelle, $pfad]), $pfade);
        $this->detail($quelle);
        $this->admin->sende('source_items', ['ids[]' => $ids, 'bulk_action' => $aktion]);

        return $this->admin->meldung();
    }

    public function editor(int $id, string $abschnitt = 'general', string $mehr = ''): int
    {
        return $this->admin->oeffne("/admin/downloads?action=edit&id={$id}&section={$abschnitt}{$mehr}");
    }

    public function eintrag(int $id): array
    {
        return $this->zeilen('SELECT * FROM cms_downloads_items WHERE id = ?', [$id])[0] ?? [];
    }

    public function stunden(int $stunden): void
    {
        $this->pdo->exec("UPDATE cms_downloads_source_items SET missing_since = missing_since - INTERVAL {$stunden} HOUR WHERE missing_since IS NOT NULL");
    }

    public function zeilen(string $sql, array $werte = []): array
    {
        $abfrage = $this->pdo->prepare($sql);
        $abfrage->execute($werte);

        return $abfrage->fetchAll();
    }

    public function wert(string $sql, array $werte = []): mixed
    {
        return array_values($this->zeilen($sql, $werte)[0] ?? [null])[0];
    }
}

$verwaltung = new Verwaltung(LiveSite::start('githubverwaltung'));
require __DIR__ . '/verwaltung/verbinden.php';
require __DIR__ . '/verwaltung/abgleichen.php';
require __DIR__ . '/verwaltung/editor.php';
require __DIR__ . '/verwaltung/browser.php';
T::run('Nichts im Protokoll', static function () use ($verwaltung): void {
    preg_match_all('/PHP (?:Warning|Notice|Deprecated|Fatal error)[^\n]*/', $verwaltung->site->logs(), $treffer);
    T::same([], array_values(array_unique($treffer[0])), 'keine Warnungen während der Aufrufe');
});
$verwaltung->site->stop();
