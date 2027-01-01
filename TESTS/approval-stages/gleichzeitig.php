<?php
/**
 * Teil von approval-stages: zwei Prozesse geben im selben Augenblick die letzte Stufe frei (T451-35, S451-10), und jemand ändert den
 * Inhalt, während die letzte Freigabe ihn veröffentlicht.
 */

declare(strict_types=1);

T::run('T451-35 Zwei gleichzeitige Entscheidungen', static function () use ($site): void {
    $kopf = 'require ' . var_export(__DIR__ . '/helfer.php', true) . ';';
    /** @return list<array<string, mixed>> Antworten zweier Prozesse, die zur selben Zeit beginnen */
    $zugleich = static function (string $code, string $a, string $b) use ($site, $kopf): array {
        $geruest = str_replace('echo file_get_contents(__FILE__);', '/*CODE*/', $site->runPhp('echo file_get_contents(__FILE__);'));
        $beginn = microtime(true) + 1.5;
        $laeufe = [];
        foreach ([$a, $b] as $nummer => $konto) {
            $datei = "{$site->dir}/private/zugleich-{$nummer}.php";
            file_put_contents($datei, str_replace('/*CODE*/', "{$kopf} \$konto = '{$konto}'; while (microtime(true) < {$beginn}) { usleep(200); } {$code}", $geruest));
            $laeufe[] = [proc_open([PHP_BINARY, $datei], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $rohre), $rohre[1]];
        }

        return array_map(static function (array $lauf): array {
            $ausgabe = (string) stream_get_contents($lauf[1]);
            proc_close($lauf[0]);

            return json_decode(explode('@@', $ausgabe)[1] ?? '', true) ?? ['ausgabe' => mb_substr($ausgabe, 0, 800)];
        }, $laeufe);
    };
    foreach (['post' => 'Entwurf', 'page' => 'Arbeitsfassung'] as $typ => $fall) {
        for ($runde = 1; $runde <= 3; $runde++) {
            $ausgabe = $site->runPhp($kopf . "(new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, " . (9000 + $runde * 10) . "); Stufen::richteEin(Stufen::EINE); \$key = "
                . ($typ === 'post' ? "Stufen::eingereicht('post', 'autor', ['title' => 'Zugleich'])" : "Stufen::fassung(Fassung::inhalt('page'), ['title' => 'Zugleich'])")
                . "; echo '@@' . \$key->id . '|' . CMS\\Services\\Content\\Approval\\ApprovalRunService::getInstance()->version('{$typ}', \$key->id) . '@@';");
            [$id, $stand] = explode('|', explode('@@', $ausgabe)[1] ?? '|');
            $antworten = $zugleich("\$antwort = Stufen::gibFrei(new CMS\\Services\\Content\\Drafts\\DraftKey('{$typ}', {$id}), \$konto, '{$stand}'); unset(\$antwort['draft']); echo '@@' . json_encode(\$antwort) . '@@';", 'chef', 'chefzwei');
            T::same([false, true], (static function (array $a): array {
                sort($a);

                return $a;
            })(array_map(static fn (array $a): bool => (bool) ($a['success'] ?? false), $antworten)), "{$fall}: genau eine zählt", json_encode($antworten, JSON_UNESCAPED_UNICODE));
            $tabelle = $typ . 's';
            $zahl = static fn (string $sql): string => (string) $site->pdo()->query($sql)->fetchColumn();
            T::same(['1', '1', '1'], [
                $zahl("SELECT COUNT(*) FROM cms_{$tabelle} WHERE id = {$id} AND status = 'published' AND title = 'Zugleich'"),
                $zahl("SELECT COUNT(*) FROM cms_content_approvals a JOIN cms_content_approval_runs r ON r.id = a.run_id WHERE r.content_type = '{$typ}' AND r.content_id = {$id} AND r.status = 'published'"),
                $zahl("SELECT COUNT(*) FROM cms_content_workflow_events WHERE content_type = '{$typ}' AND content_id = {$id} AND action IN ('approved', 'draft_approved')"),
            ], "{$fall}: einmal veröffentlicht, eine Freigabe, ein Mal „Freigegeben“ im Verlauf");
        }
    }
    // Dasselbe Konto in zwei Fenstern: Die Tabelle lässt eine zweite Freigabe im selben Durchlauf nicht zu.
    $ausgabe = $site->runPhp($kopf . "(new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, 9100); Stufen::richteEin(Stufen::DREI); \$key = Stufen::eingereicht('post'); echo '@@' . \$key->id . '|' . CMS\\Services\\Content\\Approval\\ApprovalRunService::getInstance()->version('post', \$key->id) . '@@';");
    [$id, $stand] = explode('|', explode('@@', $ausgabe)[1] ?? '|');
    $zugleich("\$antwort = Stufen::gibFrei(new CMS\\Services\\Content\\Drafts\\DraftKey('post', {$id}), \$konto, '{$stand}'); echo '@@' . json_encode(\$antwort) . '@@';", 'fach', 'fach');
    T::same('1', (string) $site->pdo()->query("SELECT COUNT(*) FROM cms_content_approvals a JOIN cms_content_approval_runs r ON r.id = a.run_id WHERE r.content_type = 'post' AND r.content_id = {$id}")->fetchColumn(), 'dasselbe Konto zweimal zugleich zählt einmal');
    $lauf = (int) $site->pdo()->query('SELECT run_id FROM cms_content_approvals ORDER BY id DESC LIMIT 1')->fetchColumn();
    try {
        $site->pdo()->exec("INSERT INTO cms_content_approvals (run_id, position, user_id, decision, approval_key, created_at) SELECT run_id, position, user_id, decision, approval_key, created_at FROM cms_content_approvals WHERE run_id = {$lauf} LIMIT 1");
        T::check(false, 'auch die Datenbank lehnt die zweite Zeile ab');
    } catch (PDOException $e) {
        T::check(str_contains($e->getMessage(), '1062'), 'auch die Datenbank lehnt die zweite Zeile ab', $e->getMessage());
    }
});

T::run('T451-36 Ändern, während die letzte Freigabe läuft', static function () use ($site): void {
    $kopf = 'require ' . var_export(__DIR__ . '/helfer.php', true) . ';';
    $laufzeit = 'CMS\\Services\\Content\\Drafts\\ContentDraftService::getInstance()->providerFor($key)->currentFields($key)';
    $formular = "['id' => (string) \$key->id, 'title' => 'Ungeprüft', 'editor_locale' => 'de', 'status' => 'pending', 'publish_date' => '', 'publish_time' => ''] + {$laufzeit}";
    // Ohne `edit_base_version` oder `save_base_version` im Formular, wie es eine selbst gebaute Anfrage schickt.
    $wege = [
        'Beitrag speichern' => ['post', "(new PostsModule())->save({$formular}, \$nutzer)"],
        'Seite speichern' => ['page', "(new PagesModule())->save({$formular}, \$nutzer)"],
        'Eintrag speichern' => ['content_entry', "CMS\\Services\\Content\\Types\\ContentEntryService::getInstance()->save(Fassung::typ(), \$key->id, {$formular}, \$nutzer)"],
        'Sammelaktion' => ['post', "(new PostsModule())->bulkAction('set_author_display_name', [\$key->id], ['bulk_author_display_name' => 'Ungeprüft'])"],
        'englischer Text' => ['post', "(new PostsModule())->saveEnglishTexts(\$key->id, ['title' => 'Ungeprüft', 'content' => Fassung::text('Ungeprüft'), 'excerpt' => ''], \$nutzer)"],
        'PageManager' => ['page', "CMS\\PageManager::instance()->updatePage(\$key->id, ['title' => 'Ungeprüft'])"],
        'SEO-Angaben' => ['post', "CMS\\Services\\SEOService::getInstance()->saveContentMeta('post', \$key->id, ['focus_keyphrase' => 'Ungeprüft'])"],
        'Plugin' => ['post', "CMS\\Services\\Content\\Translation\\EnglishTextWriter::update('post', \$key->id, ['title' => 'Ungeprüft'])"],
    ];
    $nummer = 9200;
    foreach ($wege as $weg => [$art, $aufruf]) {
        $ausgabe = $site->runPhp($kopf . "(new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, " . ($nummer += 10) . "); Stufen::richteEin(Stufen::EINE); \$key = Stufen::eingereicht('{$art}'); echo '@@' . \$key->id . '@@' . \$key->lockKey() . '@@';");
        [, $id, $sperre] = explode('@@', $ausgabe) + ['', '0', ''];
        $tabelle = ['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries'][$art];
        $datei = "{$site->dir}/private/waehrend.php";
        $geruest = str_replace('echo file_get_contents(__FILE__);', '/*CODE*/', $site->runPhp('echo file_get_contents(__FILE__);'));
        file_put_contents($datei, str_replace('/*CODE*/', "{$kopf} \$key = new CMS\\Services\\Content\\Drafts\\DraftKey('{$art}', {$id}); \$nutzer = Fassung::als('autor'); echo 'bereit' . PHP_EOL; try { \$antwort = {$aufruf}; } catch (RuntimeException) { } echo 'fertig';", $geruest));
        // Die Freigabe hält die Sperre und veröffentlicht, während die andere Anfrage schon läuft.
        $name = $site->runPhp("echo '@@' . CMS\\Services\\Content\\ContentLock::name('{$sperre}') . '@@';");
        $site->pdo()->prepare('SELECT GET_LOCK(?, 5)')->execute([$name = explode('@@', $name)[1] ?? '']);
        $lauf = proc_open([PHP_BINARY, $datei], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $rohre);
        $zeile = (string) fgets($rohre[1]);
        usleep(400_000);
        $site->pdo()->exec("UPDATE cms_{$tabelle} SET status = 'published' WHERE id = {$id}");
        $vorher = $site->pdo()->query("SELECT * FROM cms_{$tabelle} WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $site->pdo()->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        $rest = $zeile . stream_get_contents($rohre[1]);
        proc_close($lauf);
        $nachher = $site->pdo()->query("SELECT * FROM cms_{$tabelle} WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $seo = (int) $site->pdo()->query("SELECT COUNT(*) FROM cms_seo_meta WHERE content_type = '{$art}' AND content_id = {$id} AND focus_keyphrase = 'Ungeprüft'")->fetchColumn();
        T::check(str_contains($rest, 'fertig'), "{$weg}: läuft durch", mb_substr($rest, 0, 600));
        T::check(!str_contains((string) json_encode($vorher, JSON_UNESCAPED_UNICODE), 'Ungeprüft') && $vorher === $nachher && $seo === 0, "{$weg}: wartet und ändert den veröffentlichten Inhalt nicht", json_encode([$vorher['title'], $nachher['title'], $nachher['status'], $seo], JSON_UNESCAPED_UNICODE));
    }
});
