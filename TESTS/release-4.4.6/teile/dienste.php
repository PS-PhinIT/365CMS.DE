<?php
declare(strict_types=1);

// Teil von release-4.4.6: Webhooks, Offsite-Sicherungen, Übersetzungsdienst und Glossar, Alarme, KI-Übersetzung.

$repo = dirname(__DIR__, 3);

T::run('KI-Übersetzung in eigenen Inhaltstypen: lange Texte, Störung, Fortsetzen', static function () use ($repo): void {
    $node = trim((string) shell_exec('command -v node'));
    if ($node === '') {
        T::info('Ohne Node.js übersprungen');

        return;
    }
    $play = static fn (array $case): array => json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(dirname(__DIR__) . '/dienste-ki.cjs') . ' '
        . escapeshellarg($repo . '/CMS/assets/js/admin-ai-assist.js') . ' ' . escapeshellarg((string) json_encode($case)) . ' 2>&1'), true) ?: [];

    $long = $play(['blocks' => 135, 'fail' => ['60' => 1]]);
    T::same([135, 'EN Absatz 1', 'Title', ['Absatz 60:2'], 2], [$long['rendered'] ?? null, $long['first'] ?? null, $long['title'] ?? null, $long['repeated'] ?? null, $long['sessions'] ?? null], '135 Blöcke in zwei Sitzungen, Block 60 wiederholt');
    $broken = $play(['blocks' => 20, 'fail' => ['7' => 2]]);
    T::check(($broken['rendered'] ?? null) === 0 && str_contains($broken['status'] ?? '', '7 von 21 Teilen sind fertig'), 'zweimal gescheitert: nichts eingesetzt, Stand genannt', T::export($broken));
    $again = $play(['blocks' => 20, 'fail' => ['7' => 2], 'clicks' => 2, 'edit' => 3, 'warn' => true]);
    T::same([20, 24, ['Absatz 7:3']], [$again['rendered'] ?? null, $again['requests'] ?? null, $again['repeated'] ?? null], 'neuer Klick: nur offene und geänderte Blöcke');
    T::check(str_contains($again['status'] ?? '', '21 Textstelle(n) kamen leer zurück.'), 'Hinweise der Blöcke zusammengezählt', T::export($again));
    foreach ([[['2' => 'delimiter', '3' => 'spacer'], ''], [['2' => 'delimiter', '3' => 'raw', '4' => 'raw'], ' Nicht übersetzt wurden Blöcke der Art: raw.']] as [$skip, $hint]) {
        T::same('Vorschlag eingesetzt. Bitte prüfen, gespeichert wird erst mit „Speichern“.' . $hint, $play(['blocks' => 5, 'skip' => $skip])['status'] ?? null, 'ausgelassene Blöcke: Hinweis nur, wenn Text darin stehen kann');
    }
    $quota = $play(['blocks' => 10, 'fail' => ['5' => 1], 'code' => 'not_retryable']);
    T::same([0, 6], [$quota['rendered'] ?? null, $quota['requests'] ?? null], 'Kontingent verbraucht: keine Wiederholung');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());

    return;
}

$site = LiveSite::start('audit446dienste');
$pdo = $site->pdo();
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
/** Führt Code in der Installation aus; `$out` dort sammelt Werte und kommt als Array zurück. */
$run = static function (string $code) use ($site): array {
    $output = $site->runPhp("\$out = [];\n\$db = CMS\\Database::instance();\n\$p = \$db->getPrefix();\n" . $code . "\necho \"\\n@@\", json_encode(\$out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);");
    $data = json_decode(explode("\n@@", $output, 2)[1] ?? '', true);
    if (!is_array($data)) {
        T::check(false, 'Skript läuft durch', $output);

        return [];
    }

    return $data;
};

$webhook = <<<'PHP'
    use CMS\Services\Webhooks\WebhookService as W;
    $db->execute("DELETE FROM {$p}webhook_deliveries"); $db->execute("DELETE FROM {$p}webhook_endpoints");
    $now = 1798700000; $status = ['a' => 200, 'b' => 200]; $sent = [];
    $hook = new W($db, fn (string $s): string => $s, fn (string $s): string => $s, function (string $url, array $h, string $body) use (&$status, &$sent): array {
        $to = basename($url); $sent[] = [$to, $body];
        return ['success' => $status[$to] < 300, 'status' => $status[$to], 'error' => ''];
    }, function () use (&$now): int { return $now; }, null, fn (): array => ['93.184.215.14']);
    $new = fn (string $name): int => (int) $hook->createEndpoint($name, 'https://hooks.example.com/' . $name, ['order.paid'], 1)['id'];
    $states = fn (): array => array_column(json_decode(json_encode($db->get_results("SELECT status, COUNT(*) n FROM {$p}webhook_deliveries GROUP BY status ORDER BY status")), true), 'n', 'status');
PHP;

T::run('Webhooks: Eine kurze Störung verwirft keine Zustellung', static function () use ($run, $webhook): void {
    foreach ([503, 429, 404, 0] as $code) {
        $data = $run($webhook . '$id = $new("a"); for ($i = 0; $i < 25; $i++) { $hook->dispatch("order.paid", ["order_id" => $i]); }
            $status["a"] = ' . $code . '; $out[] = $hook->deliverDue();
            for ($i = 0; $i < 30; $i++) { $now += 60; $hook->deliverDue(); }
            $out[] = $hook->endpoint($id)["is_active"]; $status["a"] = 200;
            for ($i = 0; $i < 4; $i++) { $now += 43200; $hook->deliverDue(); } $out[] = $states(); $out[] = $hook->endpoint($id)["consecutive_failures"];');
        T::same([['delivered' => 0, 'failed' => 1, 'dead' => 0], true, ['delivered' => 25], 0], $data, "Status {$code}: ein Versuch je Lauf, nach 30 Läufen noch aktiv, alle 25 kommen an");
    }
});

T::run('Webhooks: Dauerhafte Störung schaltet ab, 410 sofort', static function () use ($run, $webhook): void {
    $data = $run($webhook . '$id = $new("a"); $status["a"] = 500; for ($i = 0; $i < 40; $i++) { $hook->dispatch("order.paid", ["order_id" => $i]); }
        $start = $now; while ($now < $start + 86340) { $hook->deliverDue(); $now += 300; } $out[] = [$hook->endpoint($id)["is_active"], $hook->endpoint($id)["consecutive_failures"] >= 20];
        $hook->dispatch("order.paid", ["order_id" => 99]); $now = $start + 86460; $hook->deliverDue(); $out[] = $hook->endpoint($id)["is_active"];
        $hook->updateEndpoint($id, "a", "https://hooks.example.com/a", ["order.paid"], true);
        for ($i = 0; $i < 25; $i++) { $hook->dispatch("order.paid", ["order_id" => $i]); $hook->deliverDue(); $now += 60; } $out[] = $hook->endpoint($id)["is_active"];
        $status["a"] = 410; $hook->dispatch("order.paid", []); $now += 86400; $hook->deliverDue(); $out[] = $hook->endpoint($id)["is_active"];');
    T::same([[true, true], false, true, false], $data, 'aktiv bis 24 Stunden, danach aus; nach dem Wiedereinschalten neue Frist; 410 sofort');
    $data = $run($webhook . '$new("a"); for ($i = 0; $i < 8; $i++) { $hook->dispatch("order.paid", []); } $new("b"); $hook->dispatch("order.paid", ["order_id" => 7]);
        $db->execute("UPDATE {$p}webhook_endpoints SET consecutive_failures = 1"); $status["a"] = 500; $out = $hook->deliverDue(5);');
    T::same(['delivered' => 1, 'failed' => 1, 'dead' => 0], $data, 'Rückstau eines gestörten Empfängers verdeckt keinen anderen');
});

T::run('Webhooks: Fehlschläge aus der Zeit vor dem Update', static function () use ($run, $webhook): void {
    $data = $run($webhook . '$id = $new("a"); $hook->dispatch("order.paid", []); $hook->deliverDue(); $db->execute("UPDATE {$p}webhook_endpoints SET consecutive_failures = 19, updated_at = \'2026-01-01 00:00:00\'");
        $now += 7200; $status["a"] = 503; $hook->dispatch("order.paid", []); $hook->deliverDue(); $out[] = $hook->endpoint($id)["is_active"];
        $now += 86400; $hook->deliverDue(); $out[] = $hook->endpoint($id)["is_active"];');
    T::same([true, false], $data, 'gelungene Zustellung vor zwei Stunden: noch aktiv; nach mehr als 24 Stunden aus');
});

T::run('Webhooks: ungültiges UTF-8', static function () use ($run, $webhook): void {
    $data = $run($webhook . '$new("a"); $out[] = $hook->dispatch("order.paid", ["stadt" => "K\xF6ln"]); $out[] = $hook->dispatch("order.paid", ["summe" => INF]); $hook->deliverDue();
        $out[] = count($sent); $out[] = json_decode($sent[0][1], true)["data"]["stadt"];');
    T::same([1, 0, 1, "K\u{FFFD}ln"], $data, 'Ersatzzeichen statt leerem Aufruf; nicht darstellbare Daten werden nicht eingereiht');
});

$offsite = <<<'PHP'
    use CMS\Services\Backup\OffsiteBackupService as O; use CMS\Services\Backup\S3Client; use CMS\Services\Backup\S3Config;
    $db->execute("DELETE FROM {$p}backup_offsite_uploads");
    $root = sys_get_temp_dir() . '/cms446-' . bin2hex(random_bytes(6)) . '/'; mkdir($root, 0700);
    $objects = []; $rule = fn (string $method, string $key): ?string => null; $hooks = [];
    CMS\Hooks::addAction('cms_backup_offsite_failed', function (string $name, string $error) use (&$hooks): void { $hooks[] = $error; });
    $transport = function (string $method, string $url, array $headers, ?string $body) use (&$objects, &$rule): array {
        $key = substr(rawurldecode((string) parse_url($url, PHP_URL_PATH)), strlen('/eimer/')); parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $ok = fn (string $body = '', array $h = []): array => ['success' => true, 'status' => 200, 'headers' => $h, 'body' => $body];
        $verdict = $rule($method, $key);
        if ($verdict === 'fail') { return ['success' => false, 'status' => 403, 'headers' => [], 'body' => '']; }
        if ($method === 'PUT') { $objects[$key] = strlen((string) $body) - ($verdict === 'cut' ? 5 : 0); return $ok(); }
        if ($method === 'DELETE') { unset($objects[$key]); return $ok(); }
        if ($method === 'HEAD') { return isset($objects[$key]) ? $ok('', $verdict === 'nosize' ? [] : ['content-length' => (string) $objects[$key]]) : ['success' => false, 'status' => 404, 'headers' => [], 'body' => '']; }
        $xml = ''; foreach ($objects as $name => $size) { if (str_starts_with($name, $query['prefix'] ?? '')) { $xml .= "<Contents><Key>{$name}</Key>" . ($verdict === 'nosize' ? '' : "<Size>{$size}</Size>") . '<LastModified>2026-12-28T00:00:00.000Z</LastModified></Contents>'; } }
        return $ok('<ListBucketResult>' . $xml . '<IsTruncated>false</IsTruncated></ListBucketResult>');
    };
    $settings = ['enabled' => '1', 'endpoint' => 's3.example.test', 'region' => 'eu', 'bucket' => 'eimer', 'prefix' => 'cms', 'access_key' => 'AK', 'secret_key' => 'SK', 'path_style' => '1', 'part_size_mb' => '5', 'keep_last' => '3', 'keep_days' => '0'];
    $clock = 1798700000;
    $o = new O($db, $root, function () use (&$settings): array { return $settings; }, fn (S3Config $c): S3Client => new S3Client($c, $transport, fn (): int => 1798700000), function () use (&$clock): int { return $clock++; });
    $name = fn (int $day): string => sprintf('full_backup_2026-12-%02d_02-00-00', $day);
    $make = function (int $day) use ($root, $name): string { mkdir($root . $name($day)); foreach (['database.sql.gz.enc', 'files.zip.enc'] as $f) { file_put_contents($root . $name($day) . '/' . $f, "CMSENC2\0" . str_repeat('x', 50)); }
        file_put_contents($root . $name($day) . '/manifest.json', '{"encryption":{"format":"x"}}'); return $name($day); };
    $drop = function (int $day) use ($root, $name): void { array_map('unlink', glob($root . $name($day) . '/*')); rmdir($root . $name($day)); };
    $bucket = function () use (&$objects): array { $days = []; foreach ($objects as $key => $size) { $days[(int) substr($key, 24, 2)][] = basename($key); } ksort($days); return array_map('count', $days); };
    $row = fn (int $day): array => array_values((array) $db->get_row("SELECT status, attempts FROM {$p}backup_offsite_uploads WHERE backup_name = ?", [$name($day)]));
    $clean = function () use ($root): void { foreach (glob($root . '*/*') as $f) { unlink($f); } foreach (glob($root . '*') as $d) { is_dir($d) ? rmdir($d) : unlink($d); } is_file($root . '.htaccess') && unlink($root . '.htaccess'); rmdir($root); };
PHP;

T::run('Offsite: Reste gescheiterter Uploads verdrängen keine gute Kopie', static function () use ($run, $offsite): void {
    $data = $run($offsite . 'foreach ([20, 21, 22] as $d) { $o->handleBackupCreated($make($d)); }
        $rule = fn ($m, $k) => $m === "PUT" && str_contains($k, "files.zip") ? "fail" : null; foreach ([23, 24, 25] as $d) { $o->handleBackupCreated($make($d)); }
        $o->retryPending(); $out[] = $bucket(); $o->retryPending(); $out[] = $bucket(); $out[] = $row(24); $rule = fn ($m, $k) => null; $o->handleBackupCreated($make(26)); $out[] = $bucket(); $clean();');
    T::same([['20' => 3, '21' => 3, '22' => 3, '23' => 1, '24' => 1, '25' => 1], ['20' => 3, '21' => 3, '22' => 3], ['failed', '3'], ['21' => 3, '22' => 3, '26' => 3]],
        array_map(static fn (array $value): array => array_is_list($value) ? array_map('strval', $value) : $value, $data), 'alle vollständigen bleiben; Reste erst nach drei Versuchen gelöscht, Stand bleibt „fehlgeschlagen“');
    $data = $run($offsite . 'foreach ([20, 21, 22] as $d) { $o->handleBackupCreated($make($d)); } $rule = fn ($m, $k) => $m === "PUT" ? "fail" : null;
        for ($i = 0; $i < 3; $i++) { $o->uploadBackup($name(22)); } $o->applyRetention(); $out[] = $bucket(); $out[] = $row(22)[0];
        $settings["keep_days"] = "1"; $settings["keep_last"] = "0"; $clock += 90 * 86400; $o->applyRetention(); $out[] = $bucket(); $clean();');
    T::same([['20' => 3, '21' => 3, '22' => 3], 'failed', ['21' => 3, '22' => 3]], $data, 'gescheiterter neuer Upload löscht die frühere Kopie nicht; zuletzt hochgeladene und neueste vollständige bleiben immer');
});

T::run('Offsite: lokal gelöschte Sicherung, gekürzte Datei', static function () use ($run, $offsite): void {
    $data = $run($offsite . 'file_put_contents($root . ".htaccess", ""); $make(20); $rule = fn ($m, $k) => $m === "PUT" ? "fail" : null; $o->uploadBackup($make(21)); $o->uploadBackup($name(20)); $drop(21); $rule = fn ($m, $k) => null; $hooks = [];
        for ($i = 0; $i < 4; $i++) { $o->retryPending(); } $out[] = $hooks; $out[] = (int) $row(21)[1];
        $rule = fn ($m, $k) => $m === "PUT" ? "fail" : null; $o->uploadBackup($make(22)); $drop(22); $drop(20); $hooks = []; $o->retryPending(); $out[] = (int) $row(22)[1]; for ($i = 0; $i < 4; $i++) { $o->retryPending(); } $out[] = count($hooks); $clean();');
    T::same([['Backup nicht gefunden.'], 3, 2, 2], $data, 'eine Meldung, dann kein Versuch mehr; ganz ohne lokale Sicherungen nicht sofort aufgegeben');
    $data = $run($offsite . '$o->uploadBackup($make(20)); $rule = fn ($m, $k) => $m === "PUT" && str_contains($k, "database") ? "cut" : null; $r = $o->uploadBackup($name(20)); $out[] = $r["error"] ?? ""; $out[] = $row(20)[0]; $out[] = $bucket();
        $rule = fn ($m, $k) => $m === "GET" || $m === "HEAD" ? "nosize" : null; $out[] = $o->uploadBackup($name(20))["success"]; $rule = fn ($m, $k) => $m === "GET" ? "fail" : null; $out[] = $o->uploadBackup($name(20))["success"]; $clean();');
    T::same(['database.sql.gz.enc: unvollständig gespeichert (53 von 58 Byte).', 'failed', ['20' => 2], true, true], $data, 'Abweichung mit Dateiname gemeldet, beschädigte Kopie gilt nicht als vollständig; unbekannte Größe und fehlendes Listenrecht schaden nicht');
});

T::run('Offsite: abgebrochene und halb gelöschte Kopien, Netzstörung, nicht lesbare Datei', static function () use ($run, $offsite): void {
    $data = $run($offsite . '$o->uploadBackup($make(24)); $o->uploadBackup($make(20)); unset($objects["cms/" . $name(20) . "/manifest.json"]); $db->execute("UPDATE {$p}backup_offsite_uploads SET status = \'pending\', attempts = 3 WHERE backup_name = ?", [$name(20)]);
        $o->applyRetention(); $out[] = $bucket(); $clock += 8 * 86400; $o->applyRetention(); $out[] = $bucket(); $clean();');
    T::same([['20' => 2, '24' => 3], ['24' => 3]], $data, 'ausstehender Upload mit verbrauchten Versuchen: Reste nach sieben Tagen gelöscht');
    foreach (['database', 'manifest'] as $file) {
        $data = $run($offsite . '$settings["keep_last"] = "1"; foreach ([20, 21] as $d) { $o->uploadBackup($make($d)); } $rule = fn ($m, $k) => $m === "DELETE" && str_contains($k, "' . $file . '") ? "fail" : null;
            $o->applyRetention(); $out[] = $row(20)[0]; $rule = fn ($m, $k) => null; $o->applyRetention(); $out[] = $bucket(); $out[] = $row(20)[0]; $clean();');
        T::same(['uploaded', ['21' => 3], 'deleted'], $data, "Löschen scheitert bei {$file}: Der nächste Lauf räumt den Rest ab");
    }
    $data = $run($offsite . '$o->uploadBackup($make(20)); $list = $transport; $transport = function (string $m, string $url, array $h, ?string $b) use ($list): array { $r = $list($m, $url, $h, $b); if ($m === "GET") { $r["body"] = "<ListBucketResult><IsTruncated>false</IsTruncated></ListBucketResult>"; } return $r; };
        $o = new O($db, $root, fn (): array => $settings, fn (S3Config $c): S3Client => new S3Client($c, $transport, fn (): int => 1798700000));
        $rule = fn ($m, $k) => $m === "HEAD" && !str_contains($k, "manifest") ? "fail" : null; $out[] = $o->uploadBackup($name(20))["success"]; $out[] = $bucket(); $clean();');
    T::same([true, ['20' => 3]], $data, 'Prüfung nicht möglich: Kopie samt Manifest bleibt');
    $data = $run($offsite . '$make(20); chmod($root, 0755); chmod($root . $name(20), 0755); chmod($root . $name(20) . "/database.sql.gz.enc", 0); $root0 = function_exists("posix_geteuid") && posix_geteuid() === 0; $root0 && posix_seteuid(65534);
        $r = $o->backupFiles($name(20)); $root0 && posix_seteuid(0); $out[] = $r["error"]; $out[] = $r["attempts"] ?? null; $clean();');
    T::same(['Datei „database.sql.gz.enc“ ist nicht lesbar.', 1], $data, 'nicht lesbare Datei zählt nur einen Versuch');
});

$translate = <<<'PHP'
    use CMS\Services\Content\Translation\MachineTranslationService as M; use CMS\Services\Content\Translation\TranslationGlossary as G; use CMS\Services\Content\Translation\Provider\TranslationProviderException as X;
    final class Dienst implements CMS\Services\Content\Translation\Provider\TranslationProviderInterface { public static array $sent = []; public static int $failAt = 0; public static bool $billed = false;
        public function slug(): string { return 'test'; } public function label(): string { return 'Test'; }
        public function translate(array $texts, string $source, string $target, string $apiKey): array { self::$sent[] = array_sum(array_map(mb_strlen(...), $texts)); if (count(self::$sent) === self::$failAt) { throw new X('Überlastet.', self::$billed); } return $texts; } }
    CMS\Hooks::addFilter('cms_translation_providers', fn (array $all): array => [...$all, new Dienst()]);
    $db->execute("DELETE FROM {$p}ai_quota_usage"); $m = M::getInstance(); $m->saveSettings(['provider' => 'test', 'allow_external' => 1, 'keys' => ['test' => 'geheim12345'], 'limit' => '100000']);
    $try = function (array $texts) use ($m): string { Dienst::$sent = []; try { return $m->translate($texts, 'en') === array_column($texts, 0) ? 'ok' : 'anders'; } catch (X $e) { return $e->getMessage(); } };
    $long = []; for ($i = 0; $i < 60; $i++) { $long[] = [str_repeat("Wort {$i} ", 140), true]; } $all = array_sum(array_map(fn (array $t): int => mb_strlen($t[0]), $long));
PHP;

T::run('Übersetzungsdienst: abgebrochener langer Text', static function () use ($run, $translate): void {
    $data = $run($translate . 'Dienst::$failAt = 3; $out[] = $try($long); $first = Dienst::$sent; $out[] = $m->used("test") === $first[0] + $first[1]; $out[] = (int) $db->get_var("SELECT request_count FROM {$p}ai_quota_usage");
        Dienst::$failAt = 0; $out[] = $try($long); $out[] = array_sum(Dienst::$sent) === $all - $first[0] - $first[1]; $out[] = $m->used("test") === $all; $out[] = $try($long); $out[] = array_sum(Dienst::$sent);');
    T::same(['Überlastet. Die fertigen Teile bleiben eine Stunde lang gespeichert, ein neuer Versuch setzt dort fort.', true, 3, 'ok', true, true], array_slice($data, 0, 6), 'fertige Stapel nicht noch einmal gesendet und gezählt');
    T::check(str_contains((string) ($data[6] ?? ''), 'reicht für diesen Text nicht mehr') && ($data[7] ?? null) === 0, 'Restlimit zu klein: nichts gesendet, vorher aber auch nichts behalten', T::export($data));
    $data = $run($translate . 'Dienst::$failAt = 1; Dienst::$billed = true; $out[] = $try($long); $out[] = $m->used("test") === Dienst::$sent[0];
        $files = implode("", array_map("file_get_contents", glob(ABSPATH . "cache/*.cache"))); preg_match_all("/:([A-Za-z0-9+\/=]{40,})/", $files, $parts); $out[] = str_contains(implode("", array_map("base64_decode", $parts[1])), "Wort 1");');
    T::same(['Überlastet.', true, false], $data, 'erster Stapel gescheitert, aber berechnet: nur er zählt; kein Klartext im Cache');
    $data = $run($translate . '$db->execute("INSERT INTO {$p}ai_quota_usage (scope_name, period_key, user_id, provider_id, request_count, character_count, updated_at) VALUES (\'translation_monthly\', ?, 0, \'test\', 1, 60000, NOW())", [gmdate("Y-m")]);
        $out[] = $try($long); $out[] = Dienst::$sent; $out[] = $m->used("test"); $out[] = number_format($all, 0, ",", ".");');
    T::check(str_contains((string) ($data[0] ?? ''), ($data[3] ?? 'x') . ' kämen dazu') && ($data[1] ?? null) === [] && ($data[2] ?? null) === 60000, 'Limit reicht nicht für alles: 0 Anfragen, nichts verbraucht, Gesamtzahl genannt', T::export($data));
});

T::run('Fachglossar: Adressen und Shortcodes bleiben', static function () use ($run, $translate): void {
    $cases = [
        'Anmeldung unter https://example.de/schulung/2026.' => null,
        'Siehe (https://example.de/schulung?a=1&amp;b=schulung), Schulung' => 'Siehe (https://example.de/schulung?a=1&amp;b=schulung), Training',
        '<a href="https://example.de/schulung/">www.example.de/Schulung/</a>' => null,
        'Mail an schulung@example.de&nbsp;Schulung' => 'Mail an schulung@example.de&nbsp;Training',
        'https://example.de/x&nbsp;Schulung &quot;https://example.de&quot; Schulung' => 'https://example.de/x&nbsp;Training &quot;https://example.de&quot; Training',
        'schulung.example.de und Schulung.de oder Example.de/Schulung' => null,
        'Bitte [site-table id="4" name="schulung"] und [kontakt thema=&quot;Schulung heute&quot;] beachten' => null,
        '[it-schulung] und [Schulung] und [schulung]' => '[it-schulung] und [Training] und [Training]',
        'Das Ende.Schulung beginnt. Schulung/Kurs, Schulung-Plan' => 'Das Ende.Training beginnt. Training/Kurs, Training-Plan',
        'Mit node.js und Node.js arbeiten' => 'Mit Node.js und Node.js arbeiten',
        'Als Booking.com  Partner bei Booking.com, booking.com Partner' => 'Als Booking.com partner programme bei Booking.com, booking.com Partner',
        'https://node.js/schulung node.js/schulung' => null,
    ];
    $data = $run($translate . '$g = G::getInstance(); foreach ([["Schulung", "Training"], ["Node.js", "Node.js"], ["Booking.com Partner", "Booking.com partner programme", 1]] as $t) { $g->save("", ["source" => $t[0], "targets" => ["en" => $t[1]]] + (isset($t[2]) ? ["case" => 1] : []), 1); }
        $cases = json_decode(' . var_export(json_encode(array_keys($cases)), true) . ', true); foreach ($cases as $case) { $out[] = $m->translate([[$case, true]], "en")[0]; }
        $out[] = $m->translate([["Kontakt: schulung@example.de", false]], "en")[0]; $out[] = array_column(G::matching($g->rules("en"), "https://example.de/schulung und a@schulung.de"), "source"); $out[] = array_column(G::matching($g->rules("en"), "Zur Schulung: https://example.de/schulung, node.js"), "source");');
    foreach (array_keys($cases) as $index => $case) {
        T::same($cases[$case] ?? $case, $data[$index] ?? null, $case);
    }
    T::same(['Kontakt: schulung@example.de', [], ['Schulung', 'Node.js']], array_slice($data, count($cases)), 'reiner Text; Hinweise nur zu Begriffen im Text');
});

$alerts = <<<'PHP'
    use CMS\Services\Alerts\{Alert, AlertChannel, AlertDelivery, AlertService as A, AlertSettings, Channels\MailChannel};
    final class Kanal implements AlertChannel { public array $ok = []; public array $log = []; public function __construct(private string $name) {} public function name(): string { return $this->name; } public function wants(AlertDelivery $d, AlertSettings $s): bool { return true; }
        public function deliver(AlertDelivery $d, AlertSettings $s): bool { $ok = array_shift($this->ok) ?? true; $this->log[] = $d->alert->key . ($ok ? '' : '!'); return $ok; } }
    $db->execute("DELETE FROM {$p}alert_state"); $db->execute("DELETE FROM {$p}audit_log WHERE action LIKE 'alerts.%'"); $db->execute("DELETE FROM {$p}settings WHERE option_name LIKE 'alerts.mail_budget%'");
    $now = 1798700000; $mail = new Kanal('mail'); $notice = new Kanal('admin_notice'); $a = new A($db, new AlertSettings($db), [$notice, $mail], function () use (&$now): int { return $now; });
    $alert = new Alert('backup.failed:full', 'backup', 'error', 'Sicherung fehlgeschlagen', 'x');
PHP;

T::run('Alarme: gescheiterte Mail einmal nachholen', static function () use ($run, $alerts, $site, $jar): void {
    $data = $run($alerts . '$mail->ok = [false]; $a->raise($alert); $out[] = [$a->state($alert->key)["last_channels"], $a->state($alert->key)["mail_failed"]]; foreach ([3600, 3600, 86400] as $s) { $now += $s; $a->flushSuppressed(); }
        $out[] = [$mail->log, $notice->log, $a->state($alert->key)["last_channels"], $a->state($alert->key)["mail_failed"]];');
    T::same([['admin_notice', true], [['backup.failed:full!', 'backup.failed:full'], ['backup.failed:full'], 'admin_notice,mail', false]], $data, 'genau eine Nachsendung, nur per Mail');
    $data = $run($alerts . '$mail->ok = [false, false]; $a->raise($alert); for ($i = 0; $i < 4; $i++) { $now += 3600; $a->flushSuppressed(); } $out[] = $mail->log;
        $a->raise(new Alert("cron.stale", "cron", "error", "Cron", "x")); $mail->ok = [false]; $a->raise(new Alert("disk.low", "system", "error", "Platte", "x")); $a->resolve("disk.low"); $mail->log = []; $now += 3600; $a->flushSuppressed(); $out[] = $mail->log;');
    T::same([['backup.failed:full!', 'backup.failed:full!'], []], $data, 'kein dritter Versuch; entwarnte Alarme nicht nachholen');
    T::check(str_contains($site->request('/admin/monitor-email-alerts', $jar)['body'], 'Mail nicht zugestellt'), 'Hinweis auf der Alarmseite');
    $data = $run($alerts . '$db->execute("INSERT INTO {$p}settings (option_name, option_value, autoload) VALUES (\'alerts.max_mails_per_hour\', \'1\', 0) ON DUPLICATE KEY UPDATE option_value = \'1\'");
        $mail->ok = [false]; $a->raise($alert); $a->raise(new Alert("disk.low", "system", "error", "Platte", "x")); $a->flushSuppressed(); $out[] = $mail->log; $now += 3600; $a->flushSuppressed(); $out[] = $mail->log;
        $out[] = (string) $db->get_var("SELECT option_value FROM {$p}settings WHERE option_name = \'alerts.mail_budget_dropped\'"); $db->execute("DELETE FROM {$p}settings WHERE option_name = \'alerts.max_mails_per_hour\'");');
    T::same([['backup.failed:full!'], ['backup.failed:full!', 'backup.failed:full'], gmdate('Y-m-d H', 1798700000) . '|1'], $data, 'Budget gilt auch beim Nachholen; über dem Budget Verworfenes wird nicht nachgeholt');
});

T::run('Alarme: Protokoll und abgeschaltete Warteschlange', static function () use ($run, $alerts): void {
    $data = $run($alerts . '$notice->ok = [false]; $mail->ok = [false]; $a->raise($alert);
        $row = $db->get_row("SELECT description, metadata FROM {$p}audit_log WHERE action = \'alerts.raised\' ORDER BY id DESC LIMIT 1"); $meta = json_decode($row->metadata, true); $out[] = [$row->description, $meta["alert"] ?? null, $meta["failed_channels"] ?? null];
        $db->execute("INSERT INTO {$p}settings (option_name, option_value, autoload) VALUES (\'monitor_alert_email\', \'ops@example.test\', 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)");
        foreach ([true, false] as $enabled) { $ways = []; $c = new MailChannel(function () use (&$ways): bool { $ways[] = "direkt"; return false; }, function () use (&$ways): bool { $ways[] = "schlange"; return true; }, fn (): bool => $enabled, "S", "https://s.example");
            $out[] = [$c->deliver(new AlertDelivery(AlertDelivery::RAISED, $alert, "2026-12-30 00:00:00", 1, 0), new AlertSettings($db)), $ways]; }');
    T::same([['Alarm nicht zugestellt: Sicherung fehlgeschlagen', 'backup.failed:full', ['admin_notice', 'mail']], [true, ['direkt', 'schlange']], [false, ['direkt']]], $data, 'Schlüssel lesbar, Kanäle genannt; eine abgeschaltete Warteschlange gilt nicht als Versand');
});

T::run('KI-Übersetzung: Bild-Text-Block, leere Antworten', static function () use ($run): void {
    $data = $run('use CMS\Services\AI\EditorJsTranslationPipeline as E; use CMS\Services\Content\Translation\EditorJsTextMap as Map;
        $answer = fn (string $t): string => "<b>EN</b> " . $t; $provider = new class ($answer) implements CMS\Services\AI\AiProviderInterface { public function __construct(public \Closure $fn) {}
            public function getSlug(): string { return "x"; } public function getLabel(): string { return "x"; } public function isMock(): bool { return true; } public function getDefaultModel(): string { return ""; } public function complete(array $messages, array $options = []): string { return ""; } public function translateBatch(array $texts, array $context = []): array { return array_map($this->fn, $texts); } };
        $types = CMS\Services\AI\AiSettingsService::getInstance()->getConfiguration()["translation"]["supported_block_types"]; $config = ["supported_block_types" => $types, "preserve_unsupported_blocks" => true];
        $go = fn (array $blocks): array => E::getInstance()->translate(["title" => "", "editor_data" => ["blocks" => $blocks]], $provider, $config);
        $media = ["type" => "mediaText", "data" => ["heading" => "A & B <3", "alt" => "Das Bild", "text" => "Der Text", "imageUrl" => "/x.jpg"]]; $r = $go([$media]); $out[] = $r["editor_data"]["blocks"][0]["data"]; $out[] = $r["warnings"];
        $samples = ["linkTool" => ["meta" => ["title" => "Wort", "description" => "Wort"]], "imageGallery" => ["images" => [["caption" => "Wort"]]], "checklist" => ["items" => [["text" => "Wort"]]], "list" => ["items" => [["content" => "Wort", "items" => [["content" => "Wort"]]]]], "table" => ["content" => [["Wort", "Wort"]]]];
        $missing = []; foreach ($types as $type) { $data = $samples[$type] ?? array_fill_keys(["text", "caption", "title", "message", "heading", "alt"], "Wort"); $done = $go([["type" => $type, "data" => $data]])["editor_data"];
            Map::map($done, function (string $text) use (&$missing, $type): string { if (!str_contains($text, "EN")) { $missing[] = $type; } return $text; }); } $out[] = [count($types) > 10, $missing];
        $provider->fn = fn (string $t): string => ""; $r = $go([$media, ["type" => "table", "data" => ["content" => [["12", "Zelle"]]]]]); $out[] = $r["editor_data"]["blocks"][0]["data"]["heading"]; $out[] = $r["warnings"];
        $provider->fn = fn (string $t): string => "<br>"; $out[] = $go([$media])["editor_data"]["blocks"][0]["data"]["heading"];');
    T::same(['heading' => 'EN A & B <3', 'alt' => 'EN Das Bild', 'text' => '<b>EN</b> Der Text', 'imageUrl' => '/x.jpg'], $data[0] ?? null, 'Überschrift und Alternativtext als reiner Text');
    T::same([[], [true, []], 'A & B <3', ['3 Textstelle(n) kamen leer zurück; dort steht weiter der Ausgangstext.'], 'A & B <3'], array_slice($data, 1), 'jedes Textfeld der unterstützten Blöcke übersetzt; leere Antwort mit Zahl gemeldet, Zahlen ausgenommen');
});

$assertCleanLogs($site);
