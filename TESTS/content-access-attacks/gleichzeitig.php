<?php
/** Zwei Anfragen zur selben Zeit: Regel löschen, zuordnen, ersetzen; Regel wechselt zwischen Prüfung und Speichern. */

declare(strict_types=1);

T::run('S461-14 Eine strengere Regel, die während des Speicherns kommt, bleibt', static function () use ($r, $p): void {
    $p->leeren();
    $mild = $p->anlegen('Mild');
    $streng = $p->anlegen('Streng', ['roles' => ['editor']]);
    $helfer = 'require_once ' . var_export(dirname(__DIR__) . '/content-access/helfer.php', true) . '; CMS\\Bootstrap::instance(); Zugriff::als(%d);';
    foreach (['post' => 'posts', 'page' => 'pages'] as $art => $tabelle) {
        foreach (['simon' => [$streng, false], 'petra' => [$mild, true]] as $konto => [$erwartet, $erfolg]) {
            $id = $p->inhalt($art, 'admin');
            // Die Regel kommt nach dem Lesen der Zeile und vor dem Zuordnen.
            $aus = $r->php(sprintf($helfer, $r->id[$konto]) . "
                \$e = CMS\\Services\\Access\\AccessEditor::save('{$art}', {$id}, ['access_rule' => '{$mild}', 'access_rule_loaded' => ''], {$r->id[$konto]}, static fn (array \$form): array => ['success' => true, 'message' => 'Gespeichert.'],
                    static function (): bool { CMS\\Database::instance()->execute('UPDATE cms_{$tabelle} SET access_rule_id = {$streng} WHERE id = {$id}'); return true; });
                echo '@@', json_encode([\$e['success'], \$e['error'] ?? '']), '@@';");
            $antwort = json_decode(explode('@@', $aus)[1] ?? '', true) ?? [$aus, ''];
            T::same([$erfolg, $erwartet], [$antwort[0], $p->regelVon($art, $id)], "{$art}, {$konto}: " . ($erfolg ? 'darf lockern, die eigene Wahl gilt' : 'darf nicht lockern, die strengere Regel bleibt: ' . $antwort[1]));
        }
    }
});

T::run('Löschen, zuordnen und ersetzen zugleich', static function () use ($r, $p, $news): void {
    /** @param list<string> $codes @return list<mixed> Antworten der Prozesse, die zur selben Zeit beginnen */
    $zugleich = static function (array $codes) use ($r): array {
        $geruest = str_replace('echo file_get_contents(__FILE__);', '/*CODE*/', $r->php('echo file_get_contents(__FILE__);'));
        $beginn = microtime(true) + 0.6;
        $laeufe = [];
        foreach ($codes as $nummer => $code) {
            $datei = "{$r->site->dir}/private/zugleich-{$nummer}.php";
            file_put_contents($datei, str_replace('/*CODE*/', "CMS\\Bootstrap::instance(); \$regeln = CMS\\Services\\Access\\AccessRuleRepository::getInstance(); while (microtime(true) < {$beginn}) { usleep(100); } try { \$e = {$code}; } catch (Throwable \$t) { \$e = ['success' => false, 'ausnahme' => \$t->getMessage()]; } echo '@@' . json_encode(\$e) . '@@';", $geruest));
            $laeufe[] = [proc_open([PHP_BINARY, $datei], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $rohre), $rohre[1]];
        }

        return array_map(static function (array $lauf): array {
            $ausgabe = (string) stream_get_contents($lauf[1]);
            proc_close($lauf[0]);

            return json_decode(explode('@@', $ausgabe)[1] ?? '', true) ?? ['ausnahme' => mb_substr($ausgabe, 0, 500)];
        }, $laeufe);
    };
    $waisen = static fn (): int => array_sum(array_map(static fn (string $t): int => (int) $r->wert("SELECT COUNT(*) FROM cms_{$t} WHERE access_rule_id > 0 AND access_rule_id NOT IN (SELECT id FROM cms_access_rules)"), ['posts', 'pages', 'content_entries', 'post_categories']))
        + (int) $r->wert('SELECT COUNT(*) FROM cms_access_rule_conditions WHERE rule_id NOT IN (SELECT id FROM cms_access_rules)');
    $regel = static fn (string $name): int => (int) $r->php("echo (int) (CMS\\Services\\Access\\AccessRuleRepository::getInstance()->save(['name' => '{$name}', 'conditions' => [['kind' => 'logged_in', 'value' => '']]], 1)['id'] ?? 0);");
    $p->leeren();
    $beitrag = $p->inhalt('post', 'admin');
    for ($runde = 1; $runde <= 4; $runde++) {
        $r->pdo->exec('UPDATE cms_posts SET access_rule_id = NULL');
        $id = $regel("Eins {$runde}");
        $antworten = $zugleich(array_fill(0, 2, "\$regeln->delete({$id}, 1, 1)"));
        T::same([1, [], 0], [count(array_filter(array_column($antworten, 'success'))), array_column($antworten, 'ausnahme'), $waisen()], "Runde {$runde}: zweimal löschen, einmal Erfolg, keine Ausnahme");
        T::same(1, (int) $r->wert("SELECT COUNT(*) FROM cms_audit_log WHERE action LIKE '%access%deleted' AND entity_id = ?", [$id]), 'ein Eintrag im Audit-Protokoll');

        $id = $regel("Zwei {$runde}");
        $antworten = $zugleich(["\$regeln->delete({$id}, 1, 1)", "\$regeln->assign('post', [{$beitrag}], {$id}, 1)"]);
        T::same([1, [], 0], [count(array_filter(array_column($antworten, 'success'))), array_column($antworten, 'ausnahme'), $waisen()], 'löschen und zuordnen: nur eines gelingt, kein Verweis ins Leere');

        [$alt, $neu] = [$regel("Alt {$runde}"), $regel("Neu {$runde}")];
        $r->pdo->exec("UPDATE cms_posts SET access_rule_id = {$alt}");
        $antworten = $zugleich(["\$regeln->delete({$alt}, 1, 1, {$neu})", "\$regeln->delete({$neu}, 1, 1)", "\$regeln->assign('category', [{$news}], {$alt}, 1)"]);
        T::same([[], 0, true], [array_column($antworten, 'ausnahme'), $waisen(), $p->regelVon('post', $beitrag) > 0], 'ersetzen, Ersatz löschen und zuordnen: der Beitrag behält eine Regel, ' . json_encode(array_column($antworten, 'success')));
        $r->pdo->exec('UPDATE cms_post_categories SET access_rule_id = NULL');
    }
    $r->php('CMS\\Services\\Content\\Access\\RuleFlags::recount(CMS\\Database::instance());');
    T::same(true, in_array((string) $r->wert("SELECT option_value FROM cms_settings WHERE option_name = 'content_access_rules_used'"), ['1'], true), 'Merker stimmt danach');
});
