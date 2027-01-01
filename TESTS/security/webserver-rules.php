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

/** Erste RewriteRule der .htaccess, deren Muster $needle enthält, als PCRE ohne Rücksicht auf Groß-/Kleinschreibung ([NC]). */
function webserverHtaccessRule(string $needle): ?string
{
    $htaccess = (string) file_get_contents(ABSPATH . '.htaccess');
    foreach (explode("\n", $htaccess) as $line) {
        if (preg_match('/^\s*RewriteRule\s+(\S+)\s+-\s+\[F,L,NC\]/', $line, $m) === 1 && str_contains($m[1], $needle)) {
            return '~' . str_replace('~', '\~', $m[1]) . '~i';
        }
    }

    return null;
}

/** @return list<string> Muster der nginx-Zeilen `location ~ … { return 403; }` bzw. `location = … { return 403; }` mit $needle (beide Sprachfassungen). */
function webserverNginxRules(string $needle): array
{
    $doc = (string) file_get_contents(dirname(ABSPATH) . '/DOC/INSTALLATION.md');
    preg_match_all('/^location (~|=) (\S+) \{ return 403; \}/m', $doc, $m, PREG_SET_ORDER);
    $rules = [];
    foreach ($m as $match) {
        if (str_contains($match[2], $needle)) {
            $rules[] = $match[1] === '=' ? '~^' . preg_quote($match[2], '~') . '$~' : '~' . str_replace('~', '\~', $match[2]) . '~';
        }
    }

    return $rules;
}

T::run('Audit 4.3.6 UPD-10: update.json des CMS-Root ist in .htaccess und im nginx-Beispiel gesperrt', static function (): void {
    $apache = webserverHtaccessRule('update\.json');
    T::check($apache !== null, '.htaccess: Regel für update.json vorhanden');
    T::check($apache !== null && preg_match($apache, 'update.json') === 1 && preg_match($apache, 'UPDATE.JSON') === 1, '.htaccess sperrt update.json im CMS-Root');
    foreach (['themes/cms-default/update.json', 'plugins/cms-importer/update.json', 'update.json.html'] as $path) {
        T::check($apache !== null && preg_match($apache, $path) !== 1, '.htaccess lässt ' . $path . ' durch');
    }
    $nginx = webserverNginxRules('update.json');
    T::same(2, count($nginx), 'INSTALLATION.md: nginx-Regel für /update.json in beiden Sprachfassungen');
    foreach ($nginx as $i => $regex) {
        T::check(preg_match($regex, '/update.json') === 1, 'nginx #' . ($i + 1) . ' sperrt /update.json');
        T::check(preg_match($regex, '/themes/cms-default/update.json') !== 1, 'nginx #' . ($i + 1) . ' lässt Theme-Manifest durch');
    }
});

T::run('Audit 4.3.6 FILES-08: Staging- und Rollback-Verzeichnisse laufender Updates sind in .htaccess und im nginx-Beispiel gesperrt', static function (): void {
    $blocked = ['plugins/365cms_upd_stage_0123456789abcdef/cms-importer/cms-importer.php', 'themes/365cms_upd_backup_0123456789abcdef/cms-default/functions.php',
        '365cms_upd_stage_0123456789abcdef/365CMS-4.3.6/index.php', 'plugins/365CMS_UPD_BACKUP_0123456789ABCDEF/x/x.php'];
    $allowed = ['plugins/cms-importer/cms-importer.php', 'blog/365cms_upd_hilfe', 'themes/cms-default/style.css', 'uploads/2026/12/a.jpg'];
    $rules = ['.htaccess' => webserverHtaccessRule('365cms_upd_')];
    T::check($rules['.htaccess'] !== null, '.htaccess: Regel vorhanden');
    $nginx = webserverNginxRules('365cms_upd_');
    T::same(2, count($nginx), 'INSTALLATION.md: nginx-Regel in beiden Sprachfassungen');
    foreach ($nginx as $i => $regex) {
        $rules['nginx #' . ($i + 1)] = $regex;
    }
    foreach ($rules as $label => $regex) {
        $nginxRule = str_starts_with($label, 'nginx');
        foreach ($blocked as $path) {
            // nginx-Regel ohne ~* (wie die Arbeitsverzeichnisse selbst nur Kleinbuchstaben); die Großschreibung prüft nur Apache ([NC]).
            if ($nginxRule && $path !== strtolower($path)) {
                continue;
            }
            T::check($regex !== null && preg_match($regex, $nginxRule ? '/' . $path : $path) === 1, $label . ' sperrt ' . $path);
        }
        foreach ($allowed as $path) {
            T::check($regex !== null && preg_match($regex, $nginxRule ? '/' . $path : $path) !== 1, $label . ' lässt ' . $path . ' durch');
        }
    }
    $service = (string) file_get_contents(ABSPATH . 'core/Services/UpdateService.php');
    T::check(preg_match('/UPDATE_WORKDIR_PATTERN = \'\/\^365cms_upd_\(stage\|backup\)_/', $service) === 1, 'Regel passt zum Namensschema UpdateService::UPDATE_WORKDIR_PATTERN');
});

T::run('Audit 4.3.6 UPD-01: Sicherungen der .htaccess (.htaccess.bak-<Version>) sind gesperrt', static function (): void {
    $apache = webserverHtaccessRule('\.ht');
    foreach (['.htaccess.bak-4.3.5', '.htaccess', '.htpasswd', 'themes/x/.htaccess.bak-1'] as $path) {
        T::check($apache !== null && preg_match($apache, $path) === 1, '.htaccess sperrt ' . $path);
    }
    foreach (['index.php', 'html/seite.html', 'blog/htaccess-tipps'] as $path) {
        T::check($apache !== null && preg_match($apache, $path) !== 1, '.htaccess lässt ' . $path . ' durch');
    }
    $nginx = webserverNginxRules('/\.(?!well-known/)');
    T::same(2, count($nginx), 'INSTALLATION.md: nginx sperrt versteckte Dateien in beiden Sprachfassungen');
    foreach ($nginx as $regex) {
        T::check(preg_match($regex, '/.htaccess.bak-4.3.5') === 1 && preg_match($regex, '/.well-known/acme-challenge/x') !== 1, 'nginx sperrt /.htaccess.bak-4.3.5, nicht /.well-known/');
    }
});

T::run('Audit 4.3.6 FILES-09: Apache setzt für statische Uploads dieselbe CSP ohne Skripte wie das nginx-Beispiel', static function (): void {
    $htaccess = (string) file_get_contents(ABSPATH . '.htaccess');
    $doc = (string) file_get_contents(dirname(ABSPATH) . '/DOC/INSTALLATION.md');
    T::check(preg_match('/add_header Content-Security-Policy "([^"]*)" always;/', $doc, $nginx) === 1, 'nginx-Beispiel: Upload-CSP gefunden');
    $policy = $nginx[1] ?? '';
    T::check(str_contains($policy, "script-src 'none'"), 'nginx-Upload-CSP ohne Skripte');
    $uploadLine = '';
    $globalLine = '';
    $liteSpeed = [];
    foreach (explode("\n", $htaccess) as $number => $line) {
        // Abschnitt für LiteSpeed (4.5.1): `set` mit `env=`, der letzte passende Wert gilt.
        if (preg_match('/^\s*Header always set Content-Security-Policy "([^"]*)"( env=CMS_UPLOAD_REQUEST)?\s*$/', $line, $m) === 1) {
            $liteSpeed[] = [$m[1], ($m[2] ?? '') !== ''];
            continue;
        }
        if (preg_match('/^\s*Header always setifempty Content-Security-Policy "([^"]*)" "expr=([^"]*)"\s*$/', $line, $m) === 1
            && str_contains($m[2], "reqenv('CMS_UPLOAD_REQUEST')")) {
            $uploadLine = $m[1];
            $uploadCondition = $m[2];
            $uploadAt = $number;
        }
        if (preg_match('/^\s*Header always setifempty Content-Security-Policy "(default-src \'self\'; script-src \'self\';[^"]*)"/', $line, $m) === 1) {
            $globalAt = $number;
            $globalLine = $m[1];
        }
    }
    T::same($policy, $uploadLine, '.htaccess: CSP für CMS_UPLOAD_REQUEST entspricht dem nginx-Beispiel');
    T::check(isset($uploadAt, $globalAt) && $uploadAt < $globalAt, '.htaccess: Upload-CSP steht vor dem allgemeinen Fallback (setifempty greift danach nicht mehr)');
    T::same([[$globalLine, false], [$policy, true]], $liteSpeed, '.htaccess: LiteSpeed setzt erst die allgemeine CSP, dann für Uploads dieselbe wie Apache und nginx');
    // Verifier 4.3.6 (07.6): Wie der allgemeine Fallback keine erzwungene CSP neben einer Report-Only-CSP des Core (Debug-Modus),
    // z. B. auf der 404-Seite für eine fehlende Datei unter uploads/.
    $uploadCondition ??= '';
    T::check(str_contains($uploadCondition, "reqenv('CMS_UPLOAD_REQUEST') == '1'") && str_contains($uploadCondition, "-z resp('Content-Security-Policy-Report-Only')"), '.htaccess: Upload-CSP nur für CMS_UPLOAD_REQUEST und nur ohne Report-Only-CSP der Antwort', $uploadCondition);
    T::check(preg_match('/SetEnvIfNoCase Request_URI "\(\^\|\/\)uploads\/" CMS_UPLOAD_REQUEST=1/', $htaccess) === 1, '.htaccess: CMS_UPLOAD_REQUEST für uploads/ gesetzt');
    T::check(!str_contains($doc, 'as `.htaccess` does on Apache.') && !str_contains($doc, 'wie die `.htaccess` unter Apache.'), 'INSTALLATION.md: keine falsche Gleichsetzung mehr');
});
