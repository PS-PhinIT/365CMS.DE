<?php
/**
 * Landingpage ohne Altwerte (4.5.1).
 *
 * Teil 1 ohne Datenbank: Erkennung der früheren Vorgaben. `altbestand.json` enthält den Stand, den Installer und Verwaltung bis 4.5.0
 * gespeichert haben, und die überlieferten Texte der Fassungen davor.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation über HTTP, ohne JavaScript. Geprüft wird jedes Feld aller
 * Reiter: neu installiert, leer gespeichert, mit Altvorgaben nach dem Datenbank-Update und geleert.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/landing-clean/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
T::$verbose = in_array('-v', $argv ?? [], true);

spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Landing\LandingLegacyDefaults as Legacy;

$old = json_decode((string) file_get_contents(__DIR__ . '/altbestand.json'), true, flags: JSON_THROW_ON_ERROR);

T::run('Jede alte Vorgabe wird erkannt', static function () use ($old): void {
    $sorted = static function (array $fields): array {
        sort($fields);

        return $fields;
    };
    // Übrig bleiben dürfen nur leere Felder und die getrennt geprüften Farben.
    $filled = static fn (array $data): array => array_keys(array_filter($data, static fn (mixed $value): bool => $value !== '' && !is_array($value) && !is_bool($value)));
    foreach (['header', 'content', 'footer', 'design'] as $type) {
        T::same($sorted($filled($old[$type])), $sorted(Legacy::fields($type, $old[$type])), $type);
    }
    T::same($sorted(array_keys($old['header']['colors'])), $sorted(Legacy::fields('colors', $old['header']['colors'])), 'Farben');
    T::same(range(0, 17), Legacy::cards($old['cards']), 'alle 18 Karten');
    T::same([0], Legacy::cards([['icon' => ''] + $old['cards'][0]]), 'Karte ohne Symbol, wie die Verwaltung sie speicherte');
    foreach (['title', 'subtitle', 'description'] as $field) {
        foreach ($old['older'][$field] as $text) {
            T::same([$field], Legacy::fields('header', [$field => $text]), 'ältere Fassung: ' . $field);
        }
    }
    T::same(['content'], Legacy::fields('footer', ['content' => $old['older']['footer'][0]]), 'ältere Fassung: Fuß');
    T::same(['copyright'], Legacy::fields('footer', ['copyright' => $old['older']['copyright'][0]]), 'ältere Fassung: Copyright');
    $twelve = array_map(static fn (string $title): array => ['title' => $title, 'description' => 'x'], $old['older']['titles']);
    T::same(range(0, 11), Legacy::cards($twelve), 'zwölf Karten der 1.x-Reihe');
    T::same([], Legacy::cards(array_slice($twelve, 1)), 'aber nur als vollständiger Satz');
    T::same([0, 1, 2, 4, 5, 6, 7, 8, 9, 10, 11], Legacy::cards($twelve, [3]), 'bearbeitete Karte der 1.x-Reihe bleibt');
    foreach (['http://github.com/PS-easyIT/WordPress-365network/', 'https://www.github.com/ps-easyit/wordpress-365network'] as $url) {
        T::same(['github_url'], Legacy::fields('header', ['github_url' => $url]), $url);
    }
});

T::run('Eigene Werte bleiben', static function () use ($old): void {
    foreach ([
        ['header', ['title' => 'Meine Firma', 'subtitle' => 'Seit 1999', 'badge_text' => 'Neu', 'github_url' => 'https://github.com/example/projekt', 'github_text' => '💻 GitHub Projekt']],
        ['header', ['title' => $old['header']['title'] . '!', 'version' => '99.0.0', 'badge_text' => '99.0.0']],
        ['footer', ['content' => '<p>Eigener Text</p>', 'button_text' => 'Zum Login', 'button_url' => '/kontakt', 'copyright' => '© 2024 Meine Firma']],
        ['colors', ['hero_text' => '#fffffe', 'hero_border' => '']],
        ['design', ['card_border_radius' => 12, 'card_shadow' => 'lg', 'card_border_width' => '0']],
        ['content', ['content_type' => 'posts', 'posts_count' => 6, 'content_text' => '5']],
    ] as [$type, $data]) {
        T::same([], Legacy::fields($type, $data), $type . ': ' . json_encode($data, JSON_UNESCAPED_UNICODE));
    }
    $card = $old['cards'][3];
    T::same([], Legacy::cards([['title' => 'Eigener Titel'] + $card, ['description' => 'Eigener Text'] + $card, ['icon' => 'X'] + $card]), 'Karte mit einer eigenen Angabe');
});

T::run('Quelltext: keine alten Werte in Dienst, Installer und Ansicht', static function (): void {
    foreach (['core/Services/Landing/LandingDefaultsProvider.php', 'core/Services/Landing/LandingHeaderService.php', 'core/Services/Landing/LandingSectionProfileService.php', 'core/Services/LandingPageService.php',
        'install/InstallerService.php', 'install/InstallerController.php', 'install/views/site.php', 'admin/views/landing/page.php', 'admin/modules/landing/LandingPageModule.php', 'themes/cms-default/partials/home-landing.php'] as $file) {
        $source = (string) file_get_contents(ABSPATH . $file);
        T::check(preg_match('/IT Expert|WordPress-365network|modernes CMS|GitHub Projekt|Business-Module/u', $source) !== 1, $file);
    }
    $view = (string) file_get_contents(ABSPATH . 'admin/views/landing/page.php');
    T::check(!str_contains($view, 'placeholder') && !str_contains($view, 'style="') && !str_contains($view, 'type="color"'), 'Ansicht ohne Platzhalter, Style-Attribute und Farbfelder');
    T::check(preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $view) !== 1, 'Ansicht ohne Emojis');
});

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish();
}

$site = LiveSite::start('landing');
$pdo = $site->pdo();
$jar = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
T::check($jar !== null, 'Anmeldung');
$jar = (string) $jar;
const LANDING_TABS = ['header', 'content', 'footer', 'design', 'reset'];

$section = static fn (string $type): array => (array) json_decode((string) $pdo->query("SELECT data FROM cms_landing_sections WHERE type = '{$type}' ORDER BY id LIMIT 1")->fetchColumn(), true);
$cards = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_landing_sections WHERE type = 'feature'")->fetchColumn();
$option = static function (string $name) use ($pdo): ?string {
    $statement = $pdo->prepare('SELECT option_value FROM cms_settings WHERE option_name = ?');
    $statement->execute([$name]);
    $value = $statement->fetchColumn();

    return $value === false ? null : (string) $value;
};
$page = static fn (string $tab): string => $site->request('/admin/landing-page?tab=' . $tab, $jar)['body'];
$main = static function (string $html): \DOMXPath {
    $document = new \DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);

    return new \DOMXPath($document);
};
/** Felder im Inhaltsbereich: Name => Wert. Ausnahmen: versteckte Steuerfelder, Schalter und die Auswahl der Sammelaktion. */
$fields = static function (string $tab) use ($page, $main): array {
    $xpath = $main($page($tab));
    $found = [];
    foreach ($xpath->query('//*[contains(@class, "admin-redesign-page")]//*[self::input or self::textarea or self::select]') as $node) {
        $name = $node->getAttribute('name');
        $type = strtolower($node->getAttribute('type'));
        if ($type === 'hidden') {
            T::check(in_array($name, ['csrf_token', 'action', 'active_tab', 'feature_id', 'plugin_id', 'list_query'], true), "$tab: verstecktes Feld $name ist ein Steuerfeld");
            continue;
        }
        if ($type === 'checkbox') {
            T::check(in_array($name, ['show_footer', 'with_design', 'ids[]', ''], true), "$tab: $name ist ein Schalter");
            continue;
        }
        T::check(!$node->hasAttribute('placeholder'), "$tab: $name ohne Platzhalter");
        $value = match ($node->nodeName) {
            'textarea' => $node->textContent,
            'select' => (string) ($xpath->query('.//option[@selected]', $node)->item(0) ?? $xpath->query('.//option', $node)->item(0))?->getAttribute('value'),
            default => $node->getAttribute('value'),
        };
        $found[$name . ($found[$name] ?? null ? '#' : '')] = $value;
    }

    return $found;
};
$expected = [
    'header' => ['title', 'badge_text', 'subtitle', 'description', 'bg_image', 'buttons[0][text]', 'buttons[0][url]', 'buttons[1][text]', 'buttons[1][url]', 'buttons[2][text]', 'buttons[2][url]', 'buttons[3][text]', 'buttons[3][url]'],
    'content' => ['content_type', 'posts_count', 'content_text', 'title', 'icon', 'sort_order', 'description'],
    'footer' => ['footer_content', 'footer_button_text', 'footer_button_url', 'footer_copyright'],
    'design' => ['hero_gradient_start', 'hero_gradient_end', 'hero_text', 'hero_border', 'primary_button', 'feature_columns', 'card_icon_layout', 'card_shadow', 'card_border_width', 'card_border_radius',
        'features_bg', 'feature_card_bg', 'card_border_color', 'feature_card_hover', 'footer_bg', 'footer_text_color', 'button_border_radius'],
    'reset' => [],
];
$allEmpty = static function (string $label) use ($fields, $expected): void {
    foreach (LANDING_TABS as $tab) {
        T::same(array_fill_keys($expected[$tab], ''), $fields($tab), "$label: Reiter $tab, jedes Feld leer");
    }
};
$send = static function (string $tab, array $post) use ($site, $jar, $page): array {
    $answer = $site->request('/admin/landing-page?tab=' . $tab, $jar, ['csrf_token' => LiveSite::csrfToken($page($tab), 'admin-redesign-page')] + $post);
    $body = $answer['location'] !== '' ? $site->request($answer['location'], $jar)['body'] : $answer['body'];

    return ['body' => $body, 'message' => preg_match('/cms-admin-alert.*?<div class="w-100">\s*<div>(.*?)<\/div>/s', $body, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : ''];
};
$emptySave = static function () use ($send, $expected): void {
    foreach (['header', 'content', 'footer', 'design'] as $tab) {
        $post = ['action' => 'save_' . $tab, 'active_tab' => $tab] + ($tab === 'footer' ? ['show_footer' => '1'] : []);
        foreach ($expected[$tab] as $name) {
            if (preg_match('/^buttons\[(\d)\]\[(\w+)\]$/', $name, $match) === 1) {
                $post['buttons'][(int) $match[1]][$match[2]] = '';
            } elseif ($tab !== 'content' || in_array($name, ['content_type', 'posts_count', 'content_text'], true)) {
                $post[$name] = '';
            }
        }
        $result = $send($tab, $post);
        T::check(str_contains($result['message'], 'gespeichert') && !str_contains($result['message'], 'Nicht übernommen'), "$tab leer gespeichert", $result['message']);
    }
};
/** Gespeicherte Angaben außer Schaltern. */
$storedValues = static function () use ($section): array {
    $values = [];
    foreach (['header', 'content', 'footer', 'design'] as $type) {
        $data = $section($type);
        array_walk_recursive($data, static function (mixed $value, string|int $key) use (&$values, $type): void {
            if (!is_bool($value) && $value !== '' && $value !== null) {
                $values[] = "$type.$key=$value";
            }
        });
    }

    return $values;
};
$landingMode = static function (string $mode) use ($pdo): void {
    $pdo->exec("DELETE FROM cms_theme_customizations WHERE theme_slug = 'cms-default' AND setting_category = 'homepage' AND setting_key = 'homepage_mode'");
    $pdo->exec("INSERT INTO cms_theme_customizations (theme_slug, setting_category, setting_key, setting_value, user_id) VALUES ('cms-default', 'homepage', 'homepage_mode', '{$mode}', NULL)");
};
$home = static function (?string $jar = null) use ($site): string {
    $body = $site->request('/', $jar)['body'];

    return preg_match('/<main\b.*<\/main>/s', $body, $match) === 1 ? $match[0] : $body;
};
$update = static function () use ($site): array {
    $out = $site->runPhp('$runner = new CMS\DatabaseUpdateRunner(CMS\Database::instance()); echo "#" . json_encode($runner->run()) . "#";');

    return (array) json_decode(preg_match('/#(\{.*\})#/s', $out, $match) === 1 ? $match[1] : '', true) + ['raw' => $out];
};
$fill = static function (array $data) use ($pdo): void {
    $pdo->exec("DELETE FROM cms_landing_sections WHERE type IN ('header', 'content', 'footer', 'design', 'feature')");
    $insert = $pdo->prepare('INSERT INTO cms_landing_sections (type, data, sort_order) VALUES (?, ?, ?)');
    foreach (['header', 'content', 'footer', 'design'] as $type) {
        $insert->execute([$type, json_encode($data[$type]), 0]);
    }
    foreach ($data['cards'] as $index => $card) {
        $insert->execute(['feature', json_encode($card), $index + 1]);
    }
    $pdo->exec("DELETE FROM cms_settings WHERE option_name IN ('landing_legacy_removed', 'landing_content_backup')");
};

T::run('Neue Installation: nichts vorbelegt', static function () use ($allEmpty, $storedValues, $cards, $option, $section): void {
    T::same([[], 0], [$storedValues(), $cards()], 'keine gespeicherten Texte, Karten, Farben');
    T::check($option('landing_legacy_removed') !== null, 'das Update braucht hier nicht zu suchen');
    T::same(true, $section('footer')['show_footer'] ?? null, 'Schalter hat einen Zustand');
    $allEmpty('neu');
});

T::run('Leer speichern schreibt keine Vorgaben', static function () use ($emptySave, $allEmpty, $storedValues): void {
    $emptySave();
    T::same([], $storedValues(), 'weiter nichts gespeichert');
    $allEmpty('leer gespeichert');
});

T::run('Ausgabe bekommt trotzdem gültige Werte', static function () use ($site): void {
    $out = $site->runPhp('$s = CMS\Services\LandingPageService::getInstance(); echo "#" . json_encode([$s->getHeader(), $s->getDesign(), $s->getContentSettings(), $s->getFooter(), $s->getColors()]) . "#";');
    [$header, $design, $content, $footer, $colors] = json_decode(preg_match('/#(\[.*\])#/s', $out, $match) === 1 ? $match[1] : '[[],[],[],[],[]]', true);
    T::same('Live-Test', $header['title'] ?? null, 'Titel ist der Name der Website');
    foreach (['id', 'subtitle', 'badge_text', 'logo_position', 'header_layout', 'description', 'header_buttons', 'cta_text', 'cta_url', 'bg_image', 'github_url', 'github_text', 'gitlab_url', 'gitlab_text', 'version', 'logo', 'colors'] as $key) {
        T::check(array_key_exists($key, $header), 'Schlüssel bleibt: ' . $key);
    }
    T::same(['#1e293b', '#ffffff'], [$colors['hero_gradient_start'] ?? null, $header['colors']['hero_text'] ?? null], 'Standardfarben');
    T::same([18, 12, 'top', 'auto', '#0f172a', 'md'], array_map(static fn (string $key): mixed => $design[$key] ?? null, ['card_border_radius', 'button_border_radius', 'card_icon_layout', 'feature_columns', 'footer_bg', 'hero_padding']), 'Standardgestaltung');
    T::same(['features', 5, ''], [$content['content_type'] ?? null, $content['posts_count'] ?? null, $footer['button_text'] ?? null], 'Inhalt und Fuß');
});

T::run('Startseite mit leeren Werten', static function () use ($landingMode, $home, $page, $pdo, $jar): void {
    T::check(str_contains($page('header'), 'Deine Startseite zeigt gerade Beiträge'), 'Hinweis: nicht Startseite');
    $landingMode('landing');
    T::check(str_contains($page('header'), 'Die Landingpage ist deine Startseite'), 'Hinweis: Startseite');
    $pdo->exec("UPDATE cms_posts SET status = 'draft'");
    $body = $home();
    T::check(preg_match('/<h1[^>]*>\s*Live-Test\s*<\/h1>/', $body) === 1, 'Überschrift ist der Name der Website');
    foreach (['btn-hero', 'lp-footer-callout__', 'lp-feat-card__', 'lp-hero__actions', 'empty-state', 'lp-posts-section'] as $class) {
        T::check(!str_contains(preg_replace('~<style.*?</style>~s', '', $body) ?? '', $class), 'kein leerer Bereich: ' . $class);
    }
    T::check(str_contains($home($jar), 'Nur Administratoren') || str_contains($home($jar), 'sehen nur Administratoren'), 'Hinweis nur für Administratoren');
    $pdo->exec("INSERT INTO cms_posts (title, slug, content, excerpt, author_id, status, published_at, created_at) VALUES ('Erster Beitrag', 'erster-beitrag', 'Text', 'Auszug', 1, 'published', '2026-01-02 10:00:00', '2026-01-02 10:00:00')");
    T::check(str_contains($home(), 'Erster Beitrag'), 'ohne Karten die neuesten Beiträge');
});

T::run('Eigene Eingaben: speichern, anzeigen, ausgeben, wieder leeren', static function () use ($send, $fields, $home, $section, $cards, $pdo): void {
    $send('header', ['action' => 'save_header', 'title' => 'Blick & Co', 'subtitle' => 'Unterzeile', 'badge_text' => 'Neu', 'description' => '<p>Text</p>', 'bg_image' => '',
        'buttons' => [['text' => 'Kontakt', 'url' => '/kontakt'], ['text' => 'Ohne Ziel', 'url' => ''], ['text' => '', 'url' => ''], ['text' => 'Extern', 'url' => 'https://example.org/']]]);
    $form = $fields('header');
    T::same(['Blick & Co', 'Kontakt', '/kontakt', 'Ohne Ziel', 'Extern'], [$form['title'], $form['buttons[0][text]'], $form['buttons[0][url]'], $form['buttons[1][text]'], $form['buttons[2][text]']], 'Kopf im Formular');
    $body = $home();
    T::check(str_contains($body, 'Blick &amp; Co') && substr_count($body, 'class="btn-hero') === 2 && !str_contains($body, 'Ohne Ziel'), 'Kopf auf der Startseite, unvollständige Schaltfläche nicht');
    $result = $send('header', ['action' => 'save_header', 'buttons' => [['text' => 'Kontakt', 'url' => 'javascript:alert(1)']]]);
    T::check(str_contains($result['message'], 'Adresse der Schaltfläche 1') && $section('header')['header_buttons'][0]['url'] === '/kontakt', 'unbrauchbare Adresse: bisheriger Wert und Hinweis', $result['message']);
    T::same('Blick & Co', $section('header')['title'], 'nicht gesendete Felder bleiben');

    $send('design', ['action' => 'save_design', 'hero_text' => '#FFEEDD', 'card_border_radius' => '0', 'card_border_width' => '0', 'feature_columns' => '3', 'footer_bg' => '']);
    $form = $fields('design');
    T::same(['#ffeedd', '0', '0', '3', ''], [$form['hero_text'], $form['card_border_radius'], $form['card_border_width'], $form['feature_columns'], $form['footer_bg']], 'Gestaltung: nur Eigenes ist ausgefüllt');
    $result = $send('design', ['action' => 'save_design', 'hero_text' => 'rot', 'card_border_radius' => 'viel']);
    T::check(str_contains($result['message'], 'Schrift') && str_contains($result['message'], 'Runde Ecken') && $fields('design')['hero_text'] === '#ffeedd', 'unbrauchbare Werte: bisheriger bleibt', $result['message']);
    $send('design', ['action' => 'save_design', 'hero_text' => '', 'card_border_radius' => '', 'card_border_width' => '', 'feature_columns' => '']);
    T::same(array_fill_keys(array_keys($form), ''), $fields('design'), 'geleert ist wieder Standard');

    $send('content', ['action' => 'save_feature', 'title' => 'Karte & Eins', 'icon' => '🧭', 'description' => 'Zeile & Wert', 'sort_order' => '']);
    $send('content', ['action' => 'save_feature', 'title' => 'Zweite', 'icon' => '', 'description' => '', 'sort_order' => '']);
    T::same(['1', '2'], array_map(strval(...), $pdo->query("SELECT sort_order FROM cms_landing_sections WHERE type = 'feature' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN)), 'ohne Angabe ans Ende');
    $body = $home();
    T::check(str_contains($body, '🧭') && str_contains($body, 'Karte &amp; Eins') && str_contains($body, 'Zeile &amp; Wert') && !str_contains($body, '&amp;amp;') && !str_contains($body, 'Erster Beitrag'), 'Karten auf der Startseite, Beiträge nicht mehr');
    $id = (int) $pdo->query("SELECT MIN(id) FROM cms_landing_sections WHERE type = 'feature'")->fetchColumn();
    $send('content', ['action' => 'save_feature', 'feature_id' => (string) $id, 'title' => 'Karte & Eins', 'icon' => '🧭', 'description' => 'Zeile & Wert', 'sort_order' => '']);
    T::check(!str_contains($home(), '&amp;amp;') && (int) $pdo->query("SELECT sort_order FROM cms_landing_sections WHERE id = {$id}")->fetchColumn() === 1, 'erneut gespeichert: Text und Platz unverändert');
    $result = $send('content', ['action' => 'bulk', 'bulk_action' => 'delete', 'ids' => [(string) $id]]);
    T::check(str_contains($result['body'], 'Eine Karte löschen?') && $cards() === 2, 'Mehrfachauswahl fragt ohne JavaScript nach');
    $send('content', ['action' => 'bulk', 'bulk_action' => 'delete', 'bulk_confirmed' => '1', 'ids' => [(string) $id]]);
    T::same(1, $cards(), 'nach der Rückfrage gelöscht');

    $send('footer', ['action' => 'save_footer', 'show_footer' => '1', 'footer_content' => '<p>Fußtext</p>', 'footer_button_text' => 'Los', 'footer_button_url' => '', 'footer_copyright' => '© {year} Firma']);
    $body = $home();
    T::check(str_contains($body, 'Fußtext') && str_contains($body, '© ' . date('Y') . ' Firma') && !str_contains($body, '>Los<') && substr_count($body, 'class="btn-hero') === 1, 'Fuß ohne leere Schaltfläche');
});

T::run('Leeren sichert, entfernt alles und lässt sich einmal zurückholen', static function () use ($send, $page, $allEmpty, $storedValues, $cards, $section, $option, $home): void {
    $send('design', ['action' => 'save_design', 'hero_text' => '#123456']);
    $before = [$section('header'), $section('footer'), $cards()];
    T::check(str_contains($page('reset'), 'Landingpage leeren?') && str_contains($page('reset'), 'eine Karte'), 'Rückfrage nennt den Umfang');
    $send('reset', ['action' => 'clear']);
    T::same([['header.hero_text=#123456'], 0], [$storedValues(), $cards()], 'Inhalte weg, Gestaltung bleibt ohne Haken');
    T::check(str_contains($home(), 'Live-Test') && !str_contains($home(), 'Fußtext'), 'Startseite ohne Inhalte');
    $send('reset', ['action' => 'restore']);
    T::same($before, [$section('header'), $section('footer'), $cards()], 'zurückgeholt wie vorher');
    T::same(null, $option('landing_content_backup'), 'Sicherung verbraucht');
    T::check(!str_contains($page('reset'), 'Entferntes zurückholen'), 'kein zweites Mal');

    $send('reset', ['action' => 'clear', 'with_design' => '1']);
    T::same([], $storedValues(), 'mit Haken auch die Gestaltung');
    $allEmpty('geleert');
    $send('header', ['action' => 'save_header', 'title' => 'Inzwischen neu']);
    $result = $send('reset', ['action' => 'restore']);
    T::same(['Inzwischen neu', 'Unterzeile', '#123456'], [$section('header')['title'], $section('header')['subtitle'], $section('header')['colors']['hero_text']], 'Neues bleibt, Leeres wird gefüllt');
    T::check(str_contains($result['message'], 'Ein Feld war inzwischen neu ausgefüllt'), 'Meldung', $result['message']);
});

T::run('Früherer Projektlink: nach Leeren, Speichern und Zurückholen wieder im Formular', static function () use ($fill, $send, $fields): void {
    $fill(['header' => ['title' => 'Alt', 'github_url' => 'https://github.com/example/projekt', 'github_text' => 'Code'], 'content' => [], 'footer' => ['show_footer' => true], 'design' => [], 'cards' => []]);
    $send('reset', ['action' => 'clear']);
    $send('header', ['action' => 'save_header', 'title' => 'Neu', 'buttons' => [['text' => '', 'url' => '']]]);
    $send('reset', ['action' => 'restore']);
    $form = $fields('header');
    T::same(['Neu', 'Code', 'https://github.com/example/projekt'], [$form['title'], $form['buttons[0][text]'], $form['buttons[0][url]']], 'Link als Schaltfläche');
});

T::run('Gleichzeitig zurückgeholt: Karten kommen nur einmal', static function () use ($site, $send, $fill, $page, $jar, $cards): void {
    $fill(['header' => [], 'content' => [], 'footer' => ['show_footer' => true], 'design' => [], 'cards' => [['title' => 'A'], ['title' => 'B'], ['title' => 'C']]]);
    $second = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    for ($round = 0; $round < 4; $round++) {
        $send('reset', ['action' => 'clear']);
        $multi = curl_multi_init();
        foreach ([$jar => $page('reset'), $second => $site->request('/admin/landing-page?tab=reset', $second)['body']] as $cookies => $html) {
            $request = curl_init($site->base . '/admin/landing-page?tab=reset');
            curl_setopt_array($request, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $cookies, CURLOPT_USERAGENT => 'Mozilla/5.0 (X11; Linux x86_64) cms-live-site',
                CURLOPT_POSTFIELDS => http_build_query(['action' => 'restore', 'csrf_token' => LiveSite::csrfToken($html, 'admin-redesign-page')])]);
            curl_multi_add_handle($multi, $request);
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
        } while ($running > 0);
        T::same(3, $cards(), 'Runde ' . ($round + 1));
    }
});

T::run('Verschachtelte Angaben werden nicht als Text gespeichert', static function () use ($send, $storedValues, $fill, $cards): void {
    $fill(['header' => [], 'content' => [], 'footer' => ['show_footer' => true], 'design' => [], 'cards' => []]);
    $send('header', ['action' => 'save_header', 'title' => ['x'], 'description' => ['x'], 'bg_image' => ['x'], 'buttons' => [['text' => ['x'], 'url' => ['x']], 'x']]);
    $send('content', ['action' => 'save_content', 'content_type' => ['x'], 'content_text' => ['x'], 'posts_count' => ['x']]);
    $send('content', ['action' => 'save_feature', 'title' => ['x'], 'feature_id' => ['x']]);
    $send('footer', ['action' => 'save_footer', 'show_footer' => '1', 'footer_content' => ['x'], 'footer_button_text' => ['x'], 'footer_button_url' => ['x'], 'footer_copyright' => ['x']]);
    $send('design', ['action' => 'save_design', 'hero_text' => ['x'], 'card_border_radius' => ['x']]);
    T::same([[], 0], [$storedValues(), $cards()], 'nichts gespeichert');
});

T::run('Datenbank-Update entfernt Altvorgaben einmal', static function () use ($old, $fill, $update, $allEmpty, $emptySave, $storedValues, $cards, $section, $option, $send, $pdo, $home): void {
    $fill($old);
    $result = $update();
    T::same(true, $result['success'] ?? null, 'Update läuft', substr((string) $result['raw'], 0, 400));
    T::same([[], 0], [$storedValues(), $cards()], 'nichts davon übrig');
    $log = (string) $pdo->query("SELECT description FROM cms_audit_log WHERE action = 'landing.legacy.removed' ORDER BY id DESC LIMIT 1")->fetchColumn();
    T::check(preg_match('/^(\d+) alte Vorgaben/', $log, $match) === 1 && (int) $match[1] > 40, 'Protokoll nennt die Zahl', $log);
    T::same('0', (string) $pdo->query("SELECT autoload FROM cms_settings WHERE option_name = 'landing_content_backup'")->fetchColumn(), 'Sicherung ohne Autoload');
    $allEmpty('nach dem Update');
    $emptySave();
    $allEmpty('nach dem Update leer gespeichert');
    T::check(!str_contains($home(), '365CMS vereint'), 'Startseite ohne Werbetext');

    $send('reset', ['action' => 'restore']);
    T::same([$old['header']['title'], 18, $old['footer']['content']], [$section('header')['title'], $cards(), $section('footer')['content']], 'einmal zurückholen');
    $update();
    T::same([$old['header']['title'], 18], [$section('header')['title'], $cards()], 'zweites Update lässt Zurückgeholtes stehen');
});

T::run('Datenbank-Update lässt Eigenes stehen', static function () use ($old, $fill, $update, $storedValues, $cards, $fields, $pdo): void {
    $mixed = $old;
    $mixed['header']['title'] = 'Meine Firma';
    $mixed['header']['colors']['hero_text'] = '#eeeeee';
    $mixed['header']['gitlab_url'] = 'https://gitlab.example.org/team';
    $mixed['design']['card_shadow'] = 'lg';
    $mixed['cards'][4]['title'] = 'Eigene Karte';
    $mixed['content']['posts_count'] = 9;
    $fill($mixed);
    $update();
    $left = $storedValues();
    sort($left);
    T::same(['content.posts_count=9', 'design.card_shadow=lg', 'header.gitlab_text=🦊 GitLab Projekt', 'header.gitlab_url=https://gitlab.example.org/team', 'header.hero_text=#eeeeee', 'header.title=Meine Firma'], $left, 'nur Eigenes übrig');
    T::same(1, $cards(), 'eigene Karte bleibt');
    $form = $fields('header');
    T::same('https://gitlab.example.org/team', $form['buttons[0][url]'], 'früherer Link als Schaltfläche');
    // 1.x-Reihe: überliefert sind nur die Titel, deshalb bleibt eine später gespeicherte Karte stehen.
    $fill(['cards' => array_map(static fn (string $title): array => ['title' => $title, 'description' => 'Text'], $old['older']['titles'])] + $mixed);
    $pdo->exec("UPDATE cms_landing_sections SET created_at = '2024-01-01 10:00:00', updated_at = '2024-01-01 10:00:00' WHERE type = 'feature'");
    $pdo->exec("UPDATE cms_landing_sections SET updated_at = '2024-02-01 10:00:00' WHERE type = 'feature' AND sort_order = 4");
    $update();
    T::same(['4'], array_map(strval(...), $pdo->query("SELECT sort_order FROM cms_landing_sections WHERE type = 'feature'")->fetchAll(\PDO::FETCH_COLUMN)), '1.x-Reihe: nur die bearbeitete Karte bleibt');
    $pdo->exec("UPDATE cms_landing_sections SET data = '{kaputt' WHERE type = 'header'");
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'landing_legacy_removed'");
    $update();
    T::same('{kaputt', (string) $pdo->query("SELECT data FROM cms_landing_sections WHERE type = 'header'")->fetchColumn(), 'unlesbarer Abschnitt bleibt unangetastet');
});

T::run('Rechte und Fehlerprotokoll', static function () use ($site): void {
    $site->createUser('mitglied', 'Mitglied-Passwort-451!');
    $member = (string) $site->login('mitglied', 'Mitglied-Passwort-451!');
    T::check(!str_contains($site->request('/admin/landing-page', $member)['body'], 'landing-title'), 'ohne Recht keine Seite');
    $log = array_filter(explode("\n", $site->logs()), static fn (string $line): bool => preg_match('/Fatal|Uncaught|PHP (?:Warning|Deprecated|Notice)/', $line) === 1);
    T::same([], array_values($log), 'keine PHP-Fehler');
});

$site->stop();
T::finish();
