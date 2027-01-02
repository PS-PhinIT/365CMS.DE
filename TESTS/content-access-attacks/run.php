<?php
/**
 * content-access-attacks: Zugriffsregeln, Vorschau, Import, Freigabe und Kalender von außen angreifen (Release 4.6.1; S461-07, S461-11,
 * S461-14, S461-17, S461-19, S461-21, S461-43, S461-49, S461-50). Wegwerf-Installation über HTTP, auf MariaDB oder MySQL (nur mit
 * `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`).
 *
 *   php TESTS/content-access-attacks/run.php [-v]      einzelne Teile: CONTENT_ACCESS_ATTACKS_TEILE=vorschau,regeln
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-access-admin/helfer.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$r = new Redaktion('contentaccessattacks');
$p = new Regelpflege($r);
$news = $r->einfuegen('post_categories', ['name' => 'News', 'slug' => 'news']);
$technik = $r->einfuegen('post_categories', ['name' => 'Technik', 'slug' => 'technik']);
$schreiben = ['content.editors', 'edit_all_posts', 'edit_own_posts', 'manage_pages', 'manage_translations', 'manage_trash', 'view_editorial_calendar'];
// petra veröffentlicht, simon schreibt nur, nina veröffentlicht nur in News, regina verwaltet Regeln, otto ist Mitglied.
$r->konto('petra', 'redaktion_a', [...$schreiben, 'posts.publish', 'pages.publish']);
$r->konto('simon', 'redaktion_b', $schreiben);
$r->konto('nina', 'ressort', [...$schreiben, 'posts.publish', 'pages.publish', 'blocks.reusable']);
$r->konto('regina', 'regelteam', ['content_access.manage']);
$r->konto('otto', 'member');
$bereich = static function () use ($r, $news): void {
    foreach (['post', 'page'] as $typ) {
        $r->regel('ressort', $typ, [$news], 'view,create,edit,publish,trash,delete');
    }
};
/** Text mit einem freien Absatz und einem Absatz mit Regel. */
$text = static fn (?int $regel, string $modus = 'only'): string => (string) json_encode(['blocks' => [
    ['id' => 'absatz0001', 'type' => 'paragraph', 'data' => ['text' => 'Freier Absatz']],
    ['id' => 'absatz0002', 'type' => 'paragraph', 'data' => ['text' => 'Geheimer Absatz nur für Mitglieder']] + ($regel !== null ? ['tunes' => ['cmsAccess' => ['rule' => $regel, 'mode' => $modus]]] : []),
]], JSON_UNESCAPED_UNICODE);

$teile = array_filter(explode(',', (string) getenv('CONTENT_ACCESS_ATTACKS_TEILE'))) ?: ['vorschau', 'regeln', 'import', 'gleichzeitig', 'freigabe', 'bereich'];
foreach ($teile as $teil) {
    require __DIR__ . '/' . basename($teil) . '.php';
}
T::same('', $r->fehler(), 'keine Fehler im Protokoll');

T::finish();
