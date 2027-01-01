<?php
/**
 * Teil von content-releases: Abbruch des Prozesses nach dem Commit (T451-52), Lauf ohne die Marken der Tabellenprüfung (T451-50) und zwei
 * Läufe zugleich. Jeder Lauf ist ein eigener Prozess.
 */

declare(strict_types=1);

$kopf = 'require ' . var_export(__DIR__ . '/helfer.php', true) . '; GestoertesPdo::setzeEin(); Pakete::hoere();';
/** @return mixed Ergebnis des Codes */
$php = static function (string $code) use ($site, $kopf): mixed {
    $ausgabe = $site->runPhp($kopf . " \$ergebnis = (static function () { {$code} })(); echo '@@' . json_encode(\$ergebnis, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';");
    $teile = explode('@@', $ausgabe);
    T::check(count($teile) === 3 && trim($teile[0]) === '', 'Prozess ohne PHP-Meldung', mb_substr($ausgabe, 0, 1500));

    return json_decode($teile[1] ?? '', true);
};
$nummer = 30000;
$paket = static function () use ($php, &$nummer): array {
    $nummer += 100;

    return $php("(new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, {$nummer}); \$inhalte = Pakete::vier(); return [Pakete::paket(\$inhalte), array_map(static fn (\$key) => \$key->id, \$inhalte)];");
};
$pdo = $site->pdo();
$offen = static fn (int $id): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_content_release_items WHERE release_id = {$id} AND announced_at IS NULL")->fetchColumn();
$nachholen = '$zahl = (new CMS\Services\Content\Releases\ReleaseRunner(CMS\Database::instance()))->catchUp(5); sort(Pakete::$ereignisse); return [$zahl, Pakete::$ereignisse];';
$soll = static function (int $id, array $ids, bool $anfang): array {
    $alle = [...($anfang ? ["cms_release_published:{$id}"] : []), "fassung:page:{$ids[1]}", "sprache:post:{$ids[3]}:fr", "status:notiz:{$ids[2]}:draft>published", "status:post:{$ids[0]}:draft>published"];
    sort($alle);

    return $alle;
};

T::run('T451-52 Abbruch zwischen Commit und Nacharbeit', static function () use ($site, $kopf, $php, $paket, $pdo, $offen, $nachholen, $soll): void {
    $pdo->exec("INSERT INTO cms_webhook_endpoints (name, url, events_json, secret_encrypted, is_active, created_at, updated_at) VALUES ('Test', 'https://example.com/hook', '[\"content.published\"]', '', 1, NOW(), NOW())");
    [$id, $ids] = $paket();
    $ausgabe = $site->runPhp($kopf . " GestoertesPdo::\$nachCommit = static function (): void { if (Pakete::status({$id}) === 'published') { exit('weg'); } }; Pakete::veroeffentliche({$id}); echo 'zu weit';");
    T::same('weg', $ausgabe, 'Prozess endet direkt nach dem Commit');
    T::same(['published', 4], [(string) $pdo->query("SELECT status FROM cms_content_releases WHERE id = {$id}")->fetchColumn(), $offen($id)], 'veröffentlicht, Folgeaktionen offen');
    T::same([1, $soll($id, $ids, true)], $php($nachholen), 'nachgeholt, jede genau einmal');
    T::same(0, $offen($id), 'nichts mehr offen');
    T::same([0, []], $php($nachholen), 'ein weiterer Lauf tut nichts');

    [$id, $ids] = $paket();
    // Mitten in der Nacharbeit: Zwei Einträge sind vermerkt, beim dritten endet der Prozess.
    $ausgabe = $site->runPhp($kopf . " CMS\\Hooks::addAction('cms_content_status_changed', static function (string \$typ): void { if (\$typ === 'notiz') { exit('weg'); } }, 1); Pakete::veroeffentliche({$id}); echo 'zu weit';");
    T::same(['weg', 2], [$ausgabe, $offen($id)], 'Abbruch beim dritten Eintrag');
    [$zahl, $ereignisse] = $php($nachholen);
    T::same([1, ["sprache:post:{$ids[3]}:fr", "status:notiz:{$ids[2]}:draft>published"]], [$zahl, $ereignisse], 'nur die beiden offenen laufen, je einmal');
    $nutzlast = $pdo->query("SELECT payload_json FROM cms_webhook_deliveries ORDER BY id DESC LIMIT 1")->fetchColumn();
    T::check(is_string($nutzlast) && preg_match('/release:' . $id . ':\d+/', $nutzlast) === 1, 'Webhook trägt die Kennung des Vorgangs', (string) $nutzlast);

    [$id] = $paket();
    $kaputt = "CMS\\Hooks::addAction('cms_content_status_changed', static function (): void { static \$mal = 0; if (\$mal++ === 0) { throw new RuntimeException('Plugin'); } }, 1);";
    $antwort = $php("{$kaputt} return [Pakete::veroeffentliche({$id})['success']];");
    T::same([true], $antwort, 'ein kaputtes Plugin ändert nichts am Ergebnis');
    $pdo->exec("UPDATE cms_content_release_items SET announced_at = NULL WHERE release_id = {$id}");
    $pdo->exec("UPDATE cms_content_releases SET announce_attempts = 5 WHERE id = {$id}");
    T::same([0, []], $php($nachholen), 'nach fünf Versuchen hört die Nacharbeit auf');
});

T::run('T451-50 Lauf ohne die Marken der Tabellenprüfung', static function () use ($site, $php, $paket): void {
    [$id] = $paket();
    $marken = glob($site->dir . '/cache/db_runtime_*') ?: [];
    T::check($marken !== [], 'es gibt Marken');
    array_map(unlink(...), $marken);
    [$erfolg, $schema, $zahl] = $php("GestoertesPdo::\$anweisungen = []; \$antwort = Pakete::veroeffentliche({$id}); return [\$antwort['success'], array_values(array_filter(GestoertesPdo::\$anweisungen, static fn (string \$sql): bool => preg_match('/^\\s*(CREATE|ALTER|DROP|RENAME|TRUNCATE|LOCK|SET\\s+(?!.*=.*\\?))/i', \$sql) === 1)), count(GestoertesPdo::\$anweisungen)];");
    T::same([true, []], [$erfolg, $schema], 'veröffentlicht, keine Schemaänderung in der Transaktion');
    T::check($zahl > 10, 'Anweisungen mitgelesen', (string) $zahl);
});

T::run('Zwei Läufe zugleich', static function () use ($site, $kopf, $paket, $pdo, $offen): void {
    $geruest = str_replace('echo file_get_contents(__FILE__);', '/*CODE*/', $site->runPhp('echo file_get_contents(__FILE__);'));
    foreach ([1, 2] as $runde) {
        [$id, $ids] = $paket();
        $beginn = microtime(true) + 1.5;
        $laeufe = [];
        foreach ([0, 1] as $n) {
            $datei = "{$site->dir}/private/zugleich-{$n}.php";
            file_put_contents($datei, str_replace('/*CODE*/', "{$kopf} while (microtime(true) < {$beginn}) { usleep(200); } \$antwort = Pakete::veroeffentliche({$id}); echo '@@' . json_encode([\$antwort['code'], count(Pakete::\$ereignisse)]) . '@@';", $geruest));
            $laeufe[] = [proc_open([PHP_BINARY, $datei], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $rohre), $rohre[1]];
        }
        $antworten = array_map(static function (array $lauf): mixed {
            $ausgabe = (string) stream_get_contents($lauf[1]);
            proc_close($lauf[0]);

            return json_decode(explode('@@', $ausgabe)[1] ?? '', true) ?? mb_substr($ausgabe, 0, 800);
        }, $laeufe);
        sort($antworten);
        T::same([['already_published', 0], ['published', 5]], $antworten, "Runde {$runde}: einer veröffentlicht, der andere sieht es");
        T::same([1, 0], [(int) $pdo->query("SELECT attempts FROM cms_content_releases WHERE id = {$id}")->fetchColumn(), $offen($id)], "Runde {$runde}: ein Lauf gezählt, nichts offen");
    }
});
