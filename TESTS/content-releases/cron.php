<?php
/**
 * Teil von content-releases: Termine in eigenen Prozessen. Zwei Cron-Läufe zugleich (T451-59), geänderte Zeitzone (T451-61, T451-63) und
 * Abbruch der Rücknahme nach dem Commit. Nutzt `$php`, `$paket`, `$offen` und `$kopf` aus `abbruch.php`.
 */

declare(strict_types=1);

$zustand = static fn (int $id, string $spalte = 'status'): string => (string) $pdo->query("SELECT {$spalte} FROM cms_content_releases WHERE id = {$id}")->fetchColumn();

// Legt die mitgelieferten Kategorien an, falls dieser Teil allein läuft.
$php('new PostsModule(); return 1;');

T::run('T451-59 Zwei Cron-Läufe zugleich', static function () use ($site, $kopf, $php, $paket, $pdo, $offen, $zustand): void {
    $geruest = str_replace('echo file_get_contents(__FILE__);', '/*CODE*/', $site->runPhp('echo file_get_contents(__FILE__);'));
    $lena = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'lena'")->fetchColumn();
    foreach ([1, 2] as $runde) {
        [$id] = $paket();
        $php("Pakete::faellig({$id}, 'lena'); return 1;");
        $beginn = microtime(true) + 1.5;
        $laeufe = [];
        foreach ([0, 1] as $n) {
            $datei = "{$site->dir}/private/cron-{$n}.php";
            file_put_contents($datei, str_replace('/*CODE*/', "{$kopf} while (microtime(true) < {$beginn}) { usleep(200); } \$zahl = Pakete::cron(); echo '@@' . json_encode([\$zahl, count(Pakete::\$ereignisse)]) . '@@';", $geruest));
            $laeufe[] = [proc_open([PHP_BINARY, $datei], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $rohre), $rohre[1]];
        }
        $antworten = array_map(static function (array $lauf): mixed {
            $ausgabe = (string) stream_get_contents($lauf[1]);
            proc_close($lauf[0]);

            return json_decode(explode('@@', $ausgabe)[1] ?? '', true) ?? mb_substr($ausgabe, 0, 800);
        }, $laeufe);
        sort($antworten);
        T::same([[0, 0], [1, 5]], $antworten, "Runde {$runde}: einer veröffentlicht, der andere tut nichts");
        T::same(['published', '1', (string) $lena, 0], [$zustand($id), $zustand($id, 'attempts'), $zustand($id, 'published_by'), $offen($id)], "Runde {$runde}: einmal, im Namen der planenden Person");
    }
});

T::run('T451-51 Prozess endet während des Laufs', static function () use ($site, $kopf, $php, $paket, $zustand): void {
    [$id] = $paket();
    $php("Pakete::faellig({$id}); return 1;");
    foreach ([1, 2, 3] as $mal) {
        $ausgabe = $site->runPhp($kopf . " GestoertesPdo::\$vor = static function (GestoertesPdo \$pdo, string \$sql): void { if (str_contains(\$sql, 'UPDATE cms_posts')) { exit('weg'); } }; Pakete::cron(); echo 'zu weit';");
        T::same(['weg', 'scheduled', (string) $mal], [$ausgabe, $zustand($id), $zustand($id, 'attempts')], "Abbruch {$mal}: gezählt, nichts veröffentlicht");
    }
    T::same([1, 'failed', 'offen'], [...$php("return [Pakete::cron(), Pakete::status({$id})];"), $php("return Pakete::alarm({$id});")[0] ?? ''], 'der nächste Lauf gibt auf und meldet es');
});

T::run('T451-61 Zeitzone geändert', static function () use ($site, $php, $paket, $pdo, $zustand): void {
    $zone = (string) $php('return date_default_timezone_get();');
    $setze = static function (string $neu) use ($php, $pdo): string {
        // Umgerechnet wird beim nächsten Aufruf der Website.
        $pdo->prepare("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('timezone', ?, 1)")->execute([$neu]);

        return (string) $php('return date_default_timezone_get();');
    };
    [$erschienen, $ids] = $paket();
    $php("return Pakete::veroeffentliche({$erschienen})['success'];");
    [$id] = $paket();
    $soll = $php("Pakete::dienst()->schedule({$id}, '2030-07-01', '08:00', Fassung::als('admin')); return strtotime(Pakete::dienst()->find({$id})['scheduled_at']);");
    T::same('Pacific/Auckland', $setze('Pacific/Auckland'), 'Zeitzone umgestellt');
    T::same($soll, $php("return strtotime(Pakete::dienst()->find({$id})['scheduled_at']);"), 'derselbe Zeitpunkt in der neuen Ortszeit');
    T::check(!str_contains($zustand($id, 'scheduled_at'), '08:00:00'), 'gespeichert in der neuen Ortszeit', $zustand($id, 'scheduled_at'));
    T::same([0, true], $php("return [Pakete::cron(), CMS\\Services\\Content\\Releases\\ReleaseRepository::isDue(Pakete::dienst()->find({$id}), {$soll})];"), 'nicht vorher, aber genau dann');
    $antwort = $php("return Pakete::dienst()->revert({$erschienen}, Fassung::als('admin'));");
    T::same(true, $antwort['success'] ?? null, 'eine andere Zeitzone ist keine Änderung, die Rücknahme gelingt', json_encode($antwort, JSON_UNESCAPED_UNICODE));
    T::same($zone, $setze($zone), 'zurückgestellt');
    $pdo->exec("UPDATE cms_content_releases SET status = 'draft', scheduled_at = NULL WHERE id = {$id}");
});

T::run('T451-62 Abbruch der Rücknahme nach dem Commit', static function () use ($site, $kopf, $php, $paket, $offen, $zustand, $nachholen): void {
    [$id, $ids] = $paket();
    $php("return Pakete::veroeffentliche({$id})['success'];");
    $ausgabe = $site->runPhp($kopf . " GestoertesPdo::\$nachCommit = static function (): void { if (Pakete::status({$id}) === 'reverted') { exit('weg'); } }; Pakete::dienst()->revert({$id}, Fassung::als('admin')); echo 'zu weit';");
    T::same(['weg', 'reverted', 4], [$ausgabe, $zustand($id), $offen($id)], 'zurückgenommen, Folgeaktionen offen');
    [$zahl, $ereignisse] = $php($nachholen);
    T::same([1, ["cms_release_reverted:{$id}", "fassung:page:{$ids[1]}", "sprache:post:{$ids[3]}:fr", "status:notiz:{$ids[2]}:published>draft", "status:post:{$ids[0]}:published>draft"]], [$zahl, $ereignisse], 'nachgeholt, jede genau einmal');
    T::same([0, 'Neue Seite'], [$offen($id), $php("return CMS\\Services\\Content\\Drafts\\ContentDraftService::getInstance()->find(new CMS\\Services\\Content\\Drafts\\DraftKey('page', {$ids[1]}))?->fields['title'];")], 'der zurückgenommene Text ist Arbeitsfassung');
    T::same([0, []], $php($nachholen), 'ein weiterer Lauf tut nichts');
});
