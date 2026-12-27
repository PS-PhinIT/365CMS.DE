<?php
/**
 * Audit 4.2.0 (AP-18, Punkt 18.2): Sicherungs- und Editor-Kopien (`.bak`, `.orig`, `.swp`, `index.php~` …) liefert der
 * Webserver nie aus. `~` fehlte in der Apache-Regel und im nginx-Beispiel; mit Apache 2.4 und mod_php gemessen
 * lieferte `/index.php~` den PHP-Quelltext. Prüft die Regel in `.htaccess` und beide nginx-Beispiele.
 * Ohne Datenbank. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('AP-18 / 18.2: Sicherungs- und Editor-Kopien sind in .htaccess und im nginx-Beispiel gesperrt', static function (): void {
    $blocked = ['index.php~', 'config.php~', 'includes/functions.php~', 'customizer.php.bak', 'INDEX.PHP.BAK', 'a.php.orig', 'a.php.old',
        'a.php.save', '.a.php.swp', 'a.php.swo', 'a.tmp', 'a.php.dist'];
    $allowed = ['index.php', 'assets/css/admin.css', 'themes/cms-default/style.css', 'uploads/2026/12/bild.webp', 'blog/beitrag'];

    $htaccess = (string) file_get_contents(ABSPATH . '.htaccess');
    T::check(preg_match('/^\s*RewriteRule\s+(\S*bak\|old\S*)\s+-\s+\[F,L,NC\]/m', $htaccess, $match) === 1, '.htaccess: Regel vorhanden');
    $rules = ['.htaccess' => '~' . str_replace('~', '\~', $match[1] ?? '^$') . '~i'];

    $doc = (string) file_get_contents(dirname(ABSPATH) . '/DOC/INSTALLATION.md');
    preg_match_all('/^location ~ (\S*bak\|old\S*) \{ return 403; \}/m', $doc, $nginx);
    T::same(2, count($nginx[1]), 'INSTALLATION.md: nginx-Regel in beiden Sprachfassungen');
    foreach ($nginx[1] as $i => $pattern) {
        // nginx „location ~“ ist groß-/kleinschreibungsabhängig; geprüft werden die kleingeschriebenen Namen
        $rules['nginx #' . ($i + 1)] = '~' . str_replace('~', '\~', $pattern) . '~';
    }

    foreach ($rules as $label => $regex) {
        foreach ($blocked as $path) {
            $subject = str_starts_with($label, 'nginx') ? '/' . strtolower($path) : $path;
            T::check(preg_match($regex, $subject) === 1, $label . ' sperrt ' . $path);
        }
        foreach ($allowed as $path) {
            T::check(preg_match($regex, str_starts_with($label, 'nginx') ? '/' . $path : $path) !== 1, $label . ' lässt ' . $path . ' durch');
        }
    }
});

T::run('Audit 4.3 F7-4: Arbeitsverzeichnisse der Datei-Wiederherstellung sind in .htaccess und im nginx-Beispiel gesperrt', static function (): void {
    $blocked = ['365cms_restore_stage_0123456789abcdef/uploads/member/7/a.pdf', '.365cms_restore_rollback_0123456789abcdef/uploads/2026/12/a.jpg',
        '365cms_restore_rollback_0123456789abcdef/plugins/x/x.php', '.365cms_restore_stage_0123456789abcdef/archive/uploads/a.jpg'];
    $allowed = ['uploads/2026/12/a.jpg', 'blog/365cms_restore_hilfe', 'index.php', 'themes/cms-default/style.css'];

    $htaccess = (string) file_get_contents(ABSPATH . '.htaccess');
    T::check(preg_match('/^\s*RewriteRule\s+(\S*365cms_restore\S*)\s+-\s+\[F,L,NC\]/m', $htaccess, $match) === 1, '.htaccess: Regel vorhanden');
    $rules = ['.htaccess' => '~' . str_replace('~', '\~', $match[1] ?? '^$') . '~i'];

    $doc = (string) file_get_contents(dirname(ABSPATH) . '/DOC/INSTALLATION.md');
    preg_match_all('/^location ~ (\S*365cms_restore\S*) \{ return 403; \}/m', $doc, $nginx);
    T::same(2, count($nginx[1]), 'INSTALLATION.md: nginx-Regel in beiden Sprachfassungen');
    foreach ($nginx[1] as $i => $pattern) {
        $rules['nginx #' . ($i + 1)] = '~' . str_replace('~', '\~', $pattern) . '~';
    }

    foreach ($rules as $label => $regex) {
        $nginxRule = str_starts_with($label, 'nginx');
        foreach ($blocked as $path) {
            T::check(preg_match($regex, $nginxRule ? '/' . $path : $path) === 1, $label . ' sperrt ' . $path);
        }
        foreach ($allowed as $path) {
            T::check(preg_match($regex, $nginxRule ? '/' . $path : $path) !== 1, $label . ' lässt ' . $path . ' durch');
        }
    }
});
