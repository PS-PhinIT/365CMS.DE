<?php
/** Teil von download-github: gespeicherter Zugangsschlüssel in einer Testinstallation (T453-23; S454-05, S454-06) und das nachgestellte GitHub darin. */

declare(strict_types=1);

T::run('T453-23: Gespeicherter Zugangsschlüssel', static function (): void {
    $site = LiveSite::start('githubabruf');
    $hub = new NachgestelltesGithub();
    $hub->repo('anna/werkzeuge', ['id' => 42]);
    $hub->schluessel = ['ghp_gueltigerSchluessel1234567890'];
    $hub->einrichten($site);
    $php = static function (string $code) use ($site): mixed {
        $teile = explode('#JSON#', $site->runPhp("use CMS\\Services\\Downloads\\Github\\{GithubClient, GithubException, GithubText, GithubToken};\n"
            . "\$abruf = static function (): string { try { return GithubClient::configured()->repository('anna/werkzeuge', 42)['name']; } catch (GithubException \$e) { return \$e->reason . ': ' . \$e->getMessage(); } };\n"
            . $code . "\necho '#JSON#', json_encode(\$aus, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);"));
        T::same('', trim($teile[0]), 'keine Ausgaben oder Warnungen');

        return json_decode($teile[1] ?? 'null', true);
    };
    T::same(['none', 'anna/werkzeuge'], $php('$aus = [GithubToken::state(), $abruf()];'), 'ohne Schlüssel');
    T::same([['url' => 'https://api.github.com/repos/anna/werkzeuge', 'schluessel' => false]], $hub->protokoll($site), 'Protokoll der Testinstallation');
    T::same(['ready', 'anna/werkzeuge'], $php("GithubToken::save('ghp_gueltigerSchluessel1234567890'); \$aus = [GithubToken::state(), \$abruf()];"), 'mit Schlüssel');
    T::same([true], array_column($hub->protokoll($site), 'schluessel'), 'Schlüssel mitgeschickt');
    $wert = (string) $site->pdo()->query("SELECT option_value FROM cms_settings WHERE option_name = 'downloads_github.token'")->fetchColumn();
    T::check($wert !== '' && !str_contains($wert, 'ghp_'), 'verschlüsselt gespeichert');

    $site->pdo()->prepare("UPDATE cms_settings SET option_value = ? WHERE option_name = 'downloads_github.token'")->execute([substr($wert, 0, -6) . 'AAAAAA']);
    T::same(['unreadable', 'token_unreadable: ' . fehlertexte('de')['token_unreadable']], $php('$aus = [GithubToken::state(), $abruf()];'), 'nicht lesbar: abgelehnt mit Meldung');
    T::same([], $hub->protokoll($site), 'und nicht ohne Schlüssel abgefragt');
    T::same('token: ' . fehlertexte('de')['token'], $php("GithubToken::save('ghp_abgelaufen12345678901234'); \$aus = \$abruf();"), 'abgelaufen: abgelehnt mit Meldung');
    T::same(1, count($hub->protokoll($site)), 'nur ein Versuch');
    T::check(!str_contains($site->logs(), 'ghp_'), 'kein Schlüssel im Protokoll');

    T::same('Kurz & gut', $php('$aus = GithubText::readme("# T\n\nKurz &amp; *gut*");'), 'README-Auswertung findet ihre Bibliothek auch ohne Bootstrap');
    T::same('Ruhe bis ' . date('H:i', 1800000000), $php('date_default_timezone_set("Europe/Berlin"); $e = new GithubException("limit", [], 1800000000); $aus = "Ruhe bis " . substr(strrchr(rtrim($e->text("en"), "."), " "), 1);'), 'Meldung nennt die Uhrzeit');
    T::same([false, 200, true, ''], $php('$klein = CMS\\Http\\Client::getInstance()->get(SITE_URL . "/downloads", ["maxBytes" => 100, "allowPrivateHosts" => true, "timeout" => 30]); $aus = [$klein["success"], $klein["status"], $klein["tooLarge"] ?? false, $klein["body"]];'), 'Http\\Client kennzeichnet eine zu große Antwort');
    $site->stop();
});
