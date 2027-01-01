<?php
/** Teil von download-github: Verbindungen und Abgleich in einer Testinstallation; die Abläufe stehen in `abgleich/`. */

declare(strict_types=1);

$abgleichSite = LiveSite::start('githubabgleich');

/** Einen Ablauf in der Testinstallation ausführen und seine Prüfungen übernehmen */
function ablauf(LiveSite $site, string $name): void
{
    $ausgabe = $site->runPhp("ini_set('display_errors', '1');\nset_exception_handler(static function (Throwable \$e): void { echo \$e; });\ndate_default_timezone_set('Europe/Berlin');\nrequire ABSPATH . 'includes/functions.php';\nrequire " . var_export(__DIR__ . '/abgleich/lauf.php', true) . ";\nrequire " . var_export(__DIR__ . '/abgleich/' . $name . '.php', true) . ';');
    [$vorher, $json] = explode('#JSON#', $ausgabe, 2) + ['', ''];
    T::same('', trim($vorher), $name . ': keine Warnungen oder Abbrüche');
    T::check($json !== '', $name . ': bis zum Ende gelaufen');
    foreach (json_decode($json, true) ?? [] as [$gut, $text, $mehr]) {
        T::check($gut, $text, $mehr);
    }
}

foreach ([
    'sammlung' => 'Sammlung: anlegen, abgleichen, umbenennen, Branch wechseln',
    'archiv' => 'Fehlende Einträge, Überschneidungen, gelöschte Verbindungen',
    'ausschluss' => 'Ausgeschlossene Ziele, zu lange Pfade, Aktionen während eines Laufs',
    'releases' => 'Projekte und Releases',
    'konflikte' => 'Editor, gleichzeitige Prozesse, Abbrüche, Cron',
] as $name => $titel) {
    T::run($titel, static fn () => ablauf($abgleichSite, $name));
}

T::run('Stündlicher Cron und Website vor dem Datenbank-Update', static function () use ($abgleichSite): void {
    $hub = new NachgestelltesGithub();
    $hub->repo('anna/cron', ['id' => 77, 'license' => 'MIT']);
    $hub->commit('anna/cron', 'main', ['a/README.md' => 'Eins']);
    $hub->einrichten($abgleichSite);
    $pdo = $abgleichSite->pdo();
    $pdo->exec("UPDATE cms_downloads_sources SET sync_interval = 'off', next_run_at = NULL");
    $vorspann = "require ABSPATH . 'includes/functions.php';\nuse CMS\\Services\\Downloads\\DownloadService;\nuse CMS\\Services\\Downloads\\Github\\{EntryPlanner, SourceService};\n";
    $id = (int) $abgleichSite->runPhp($vorspann . <<<'PHP_CODE'
        $dienst = new SourceService();
        $quelle = $dienst->connect((int) DownloadService::getInstance()->saveCategory(['name' => 'Cron'])['id'], 'https://github.com/anna/cron', ['sync_interval' => 'daily', 'confirmed' => 1], 1)['id'];
        $planer = new EntryPlanner($dienst);
        $planer->select($quelle, ['a']);
        $planer->change($quelle, ['a' => ['title' => 'Aus dem Cron', 'slug' => 'aus-dem-cron']], 'published');
        $planer->step($quelle, $planer->start($quelle, 1)['id'], 1);
        $dienst->repository()->updateSource($quelle, ['next_run_at' => '2020-01-01 00:00:00']);
        echo $quelle;
        PHP_CODE);
    T::check($id > 0, 'Verbindung mit täglichem Abgleich');
    $hub->commit('anna/cron', 'main', ['a/README.md' => 'Zwei'], '2026-12-31T12:00:00Z');
    $hub->einrichten($abgleichSite);
    file_put_contents($abgleichSite->dir . '/private/live-prepend.php', "defined('CMS_CRON_ALLOW_ROOT') || define('CMS_CRON_ALLOW_ROOT', true);\n", FILE_APPEND);
    $cron = static fn (): string => (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg($abgleichSite->dir . '/private/live-prepend.php') . ' ' . escapeshellarg($abgleichSite->dir . '/cron.php') . ' --task=hourly 2>&1');
    $ausgabe = $cron();
    $zeile = $pdo->query('SELECT mode, result, counts_json, user_id FROM cms_downloads_source_runs WHERE source_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    T::same(['mode' => 'cron', 'result' => 'success', 'counts_json' => '{"updated":1}', 'user_id' => null], $zeile ?: null, 'Stundenlauf gleicht die fällige Verbindung ab' . ($zeile ? '' : ': ' . $ausgabe));
    $cron();
    T::same(1, (int) $pdo->query('SELECT COUNT(*) FROM cms_downloads_source_runs WHERE source_id = ' . $id)->fetchColumn(), 'nächster Stundenlauf: noch nicht wieder fällig');
    $hub->protokoll($abgleichSite);
    $seite = $abgleichSite->request('/downloads/aus-dem-cron');
    T::same([200, true], [$seite['status'], str_contains($seite['body'], 'Zwei')], 'Einzelseite zeigt den neuen Kurztext');
    T::same([], $hub->protokoll($abgleichSite), 'Seitenaufrufe fragen GitHub nie ab');
    $alt = $abgleichSite->request('/download/aus-dem-cron/2020-01-01');
    T::same([200, true], [$alt['status'], str_contains($alt['body'], 'cms-dl-external')], 'T453-49: alter Versionslink führt zum heutigen Stand, hier über die Hinweisseite');

    foreach (['runs', 'releases', 'items'] as $tabelle) {
        $pdo->exec('DROP TABLE cms_downloads_source_' . $tabelle);
    }
    $pdo->exec('DROP TABLE cms_downloads_sources');
    T::same([200, 404], [$abgleichSite->request('/downloads/aus-dem-cron')['status'], $abgleichSite->request('/download/aus-dem-cron/2020-01-01')['status']], 'ohne Tabellen: Website wie bisher');
    T::same('[true,true,true,null,"unavailable"]', $abgleichSite->runPhp($vorspann . <<<'PHP_CODE'
        $d = DownloadService::getInstance();
        $item = $d->getBySlug('aus-dem-cron');
        CMS\Services\FeatureHooks\DownloadHooks::register();
        CMS\Hooks::doAction('cms_cron_hourly');
        $grund = '';
        try { (new SourceService())->find(1); } catch (CMS\Services\Downloads\Github\SourceException $e) { $grund = $e->reason; }
        $version = $d->repository()->currentVersion((int) $item['id']);
        echo json_encode([$d->save(['summary' => 'ohne'], (int) $item['id'], 1)['success'], $d->updateVersion((int) $version['id'], ['changelog' => 'x'], 1)['success'], $d->deleteCategory((int) $item['category_id']), $d->syncState($item), $grund]);
        PHP_CODE), 'ohne Tabellen: speichern, Kategorie löschen und Cron wie bisher');
});
$abgleichSite->stop();
