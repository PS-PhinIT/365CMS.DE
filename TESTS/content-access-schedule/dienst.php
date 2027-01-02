<?php
/** Urteil, Schwärzen, Hinweis, Merker, Zahl der Abfragen und die Datenbank vor dem Update; je Prüfung ein Aufruf in der Installation. */

declare(strict_types=1);

$kopf = 'use CMS\Database; use CMS\Services\Access\{AccessDecision, AccessNotice, AccessRuleRepository, AccessSchedule, ContentAccess, MemberContents, Membership}; use CMS\Services\Content\Access\RuleFlags;
    [$k, $paket, $gruppe] = $argumente; $db = Database::instance(); Zugriff::leeren(); $db->execute("DELETE FROM cms_settings WHERE option_name = ?", [RuleFlags::SCHEDULES]); Zugriff::merker();
    $vor = static fn (int $tage, string $zeit = "10:00:00"): string => date("Y-m-d", strtotime(date("Y-m-d") . " 12:00:00 -" . $tage . " days")) . " " . $zeit;
    $zeigen = static fn (int $tage, string $form = "d.m.Y"): string => date($form, strtotime(date("Y-m-d") . " 12:00:00 +" . $tage . " days"));
    $abo = static fn (int $konto, int $paket, int $tage, string $zeit = "10:00:00"): int => Zugriff::abo($konto, $paket, ["start_date" => $vor($tage, $zeit), "access_since" => $vor($tage, $zeit)]);
    $gruppenbeitritt = static fn (int $konto, int $gruppe, int $tage): int => Zugriff::einfuegen("user_group_members", ["user_id" => $konto, "group_id" => $gruppe, "joined_at" => $vor($tage)]);
    $urteil = static function (int $id, string $tabelle = "posts"): array { $u = ContentAccess::decide(Zugriff::zeile($id, $tabelle), ["posts" => "post", "pages" => "page"][$tabelle] ?? "rezept"); return [$u->state, $u->reason, $u->opensAt, $u->closesAt]; };
    ';
$dienst = static fn (string $code): mixed => $lauf($kopf . $code, [['mona' => $r->id['mona'], 'nico' => $r->id['nico'], 'edda' => $r->id['edda']], $pakete, $gruppen]);

T::run('T462-10 die Mitgliedschaft beginnt kurz vor und kurz nach Mitternacht', static function () use ($dienst): void {
    T::same([['full', 'teaser'], ['teaser', 'scheduled']], $dienst('$id = Zugriff::inhalt(["access_rule_id" => Zugriff::regel(["plan" => $paket[0]]), "access_after_days" => 7]); Zugriff::merker();
        $abo($k["mona"], $paket[0], 7, "23:59:59"); $abo($k["nico"], $paket[0], 6, "00:00:00"); Zugriff::als($k["mona"]); $a = $urteil($id)[0]; Zugriff::als($k["nico"]); $b = $urteil($id);
        Zugriff::antworte([[$a, $b[0]], [$b[0], $b[1]]]);'), 'sieben Kalendertage, nicht 168 Stunden');
    T::same([['full', 'teaser'], ['full', 'teaser']], $dienst('$id = Zugriff::inhalt(["access_rule_id" => Zugriff::regel(["plan" => $paket[0]]), "access_after_days" => 1]); Zugriff::merker(); $antwort = [];
        $jetzt = time(); $zonen = ["Etc/GMT-14", "Etc/GMT+12"]; date_default_timezone_set($zonen[0]); $heute = date("Y-m-d", $jetzt); date_default_timezone_set($zonen[1]); $gestern = date("Y-m-d", $jetzt);
        $beginn = $gestern . " 00:00:00"; Zugriff::abo($k["mona"], $paket[0], ["start_date" => $beginn, "access_since" => $beginn]);
        foreach ($zonen as $zone) { date_default_timezone_set($zone); Zugriff::frisch(); Zugriff::als($k["mona"]); $antwort[0][] = $urteil($id)[0]; $antwort[1][] = (int) $db->get_var("SELECT COUNT(*) FROM cms_posts p WHERE " . ContentAccess::fullTextSql("p", "post")) === 1 ? "full" : "teaser"; }
        Zugriff::antworte($antwort);'), 'der Tag wechselt in der Zeitzone der Website, für Urteil und Datenbank');
});

T::run('T462-12 „für 30 Tage“: letzter Tag offen, danach mit Datum gesperrt', static function () use ($dienst): void {
    [$offen, $zu, $texte] = $dienst('$id = Zugriff::inhalt(["access_rule_id" => Zugriff::regel(["plan" => $paket[0]]), "access_for_days" => 30]); Zugriff::merker(); $abo($k["mona"], $paket[0], 29); $abo($k["nico"], $paket[0], 30);
        Zugriff::als($k["mona"]); $a = $urteil($id); $zeile = ContentAccess::redact(Zugriff::zeile($id), "post"); $a[2] = $zeile[ContentAccess::KEY_CLOSES] === $zeigen(1, "Y-m-d"); $a[3] = $a[3] === $zeigen(1, "Y-m-d"); $a[] = str_contains($zeile["content"], Zugriff::WORT);
        Zugriff::als($k["nico"]); $b = $urteil($id); $b[3] = $b[3] === $zeigen(0, "Y-m-d"); $zeile = ContentAccess::redact(Zugriff::zeile($id), "post"); $b[] = str_contains(json_encode($zeile), Zugriff::WORT);
        $texte = []; foreach (["de", "en", "fr"] as $sprache) { $texte[] = [strip_tags(AccessNotice::html($zeile, $sprache)), strip_tags(AccessNotice::badge($zeile, $sprache))]; }
        $texte[] = str_contains(AccessNotice::html($zeile, "de"), "<a "); $texte[] = [$zeigen(-1), $zeigen(-1, "Y-m-d")]; Zugriff::antworte([$a, $b, $texte]);') ?? [[], [], []];
    T::same(['full', 'condition', true, true, true], $offen, 'am 30. Tag offen');
    T::same(['teaser', 'expired', '', true, false], $zu, 'am 31. Tag zu, kein Text in der Zeile');
    [$de, $iso] = $texte[4] ?? ['', ''];
    T::same([["Für dich war dieser Inhalt bis {$de} frei.", 'Nicht mehr frei'], ["This content was available to you until {$iso}.", 'No longer available']], array_slice($texte, 0, 2), 'Hinweis nennt den letzten offenen Tag');
    T::same([["Für dich war dieser Inhalt bis {$de} frei.", 'Nicht mehr frei'], false], array_slice($texte, 2, 2), 'weitere Sprachen wie bisher mit den deutschen Texten, kein Knopf zum Kauf');
});

T::run('T462-10 Hinweis mit Datum statt Kauf', static function () use ($dienst): void {
    $daten = $dienst('$r = Zugriff::regel(["plan" => $paket[0]]); $db->execute("UPDATE cms_access_rules SET notice_de = ?, button_url = ? WHERE id = ?", ["Kauf das Paket.", "/kaufen", $r]); Zugriff::frisch();
        $id = Zugriff::inhalt(["access_rule_id" => $r, "access_after_days" => 10]); Zugriff::merker(); $abo($k["mona"], $paket[0], 3); $antwort = [$zeigen(7)];
        foreach ([$k["mona"], $k["nico"], 0] as $konto) { Zugriff::als($konto); $zeile = ContentAccess::redact(Zugriff::zeile($id), "post"); $antwort[] = [trim(strip_tags(AccessNotice::html($zeile, "de"))), trim(strip_tags(AccessNotice::badge($zeile, "de"))), isset($zeile[ContentAccess::KEY_OPENS]), ContentAccess::isTeaserRow($zeile), str_contains(json_encode($zeile), Zugriff::WORT)]; }
        $db->execute("UPDATE cms_access_rule_conditions SET kind = ?, value = ?", ["group", $gruppe[0]]); Zugriff::einfuegen("user_group_members", ["user_id" => $k["mona"], "group_id" => $gruppe[0], "joined_at" => null]); Zugriff::frisch(); Zugriff::als($k["mona"]); $zeile = ContentAccess::redact(Zugriff::zeile($id), "post"); $antwort[] = [trim(strip_tags(AccessNotice::html($zeile, "de"))), trim(strip_tags(AccessNotice::badge($zeile, "de")))]; Zugriff::antworte($antwort);');
    T::same(["Für dich ab {$daten[0]}.", "Ab {$daten[0]}", true, true, false], $daten[1] ?? null, 'Mitglied vor dem Tag');
    T::check(str_contains($daten[2][0] ?? '', 'Kauf das Paket.') && array_slice($daten[2], 1) === ['Für Mitglieder', false, true, false], 'ohne Paket der Hinweis der Regel', json_encode($daten[2] ?? null, JSON_UNESCAPED_UNICODE));
    T::check(str_contains($daten[3][0] ?? '', 'Anmelden') && ($daten[3][2] ?? true) === false, 'Gäste erfahren nichts von der Zeitangabe', json_encode($daten[3] ?? null, JSON_UNESCAPED_UNICODE));
    T::same(['Dieser Inhalt ist für dich noch nicht frei.', 'Noch nicht frei'], $daten[4] ?? null, 'unbekannter Beginn ohne Datum');
});

T::run('T462-20 zwei Gruppen und ein Paket, T462-26 Rolle und Paket', static function () use ($dienst): void {
    T::same([['teaser', 'scheduled', true], ['full', 'condition'], ['full', 'condition'], ['full', 'condition'], ['teaser', 'scheduled', true]], $dienst('$r = Zugriff::regel([["group", $gruppe[0]], ["group", $gruppe[1]], ["plan", $paket[0]]]); $id = Zugriff::inhalt(["access_rule_id" => $r, "access_after_days" => 10]); Zugriff::merker();
        $gruppenbeitritt($k["mona"], $gruppe[0], 2); $gruppenbeitritt($k["mona"], $gruppe[1], 6); $abo($k["mona"], $paket[0], 4); Zugriff::als($k["mona"]); $u = $urteil($id); $antwort = [[$u[0], $u[1], $u[2] === $zeigen(4, "Y-m-d")]];
        $db->execute("UPDATE cms_user_subscriptions SET access_since = ?", [$vor(10)]); Zugriff::frisch(); Zugriff::als($k["mona"]); $antwort[] = array_slice($urteil($id), 0, 2);
        $s = Zugriff::regel([["role", "editor"], ["plan", $paket[0]]]); $b = Zugriff::inhalt(["access_rule_id" => $s, "access_after_days" => 300]); $c = Zugriff::inhalt(["access_rule_id" => $s, "access_for_days" => 1]); Zugriff::merker(); $abo($k["edda"], $paket[0], 5);
        $db->execute("UPDATE cms_users SET role = ? WHERE id = ?", ["lektorat", $k["edda"]]); $db->execute("UPDATE cms_access_rule_conditions SET value = ? WHERE kind = ?", ["lektorat", "role"]); Zugriff::frisch(); Zugriff::als($k["edda"]);
        $antwort[] = array_slice($urteil($b), 0, 2); $antwort[] = array_slice($urteil($c), 0, 2); $db->execute("UPDATE cms_users SET role = ? WHERE id = ?", ["editor", $k["edda"]]); Zugriff::als($k["mona"]); $db->execute("UPDATE cms_user_subscriptions SET access_since = ? WHERE user_id = ?", [$vor(0), $k["mona"]]); Zugriff::frisch(); Zugriff::als($k["mona"]); $u = $urteil($b); $antwort[] = [$u[0], $u[1], $u[2] === $zeigen(300, "Y-m-d")];
        Zugriff::antworte($antwort);'), 'früheste Freigabe; wer die Rolle hat, liest sofort');
});

T::run('T462-22 30 Beiträge, eine Regel, 30 Tage', static function () use ($dienst): void {
    T::same([range(1, 30), range(1, 30), range(1, 30), 1], $dienst('$r = Zugriff::regel(["plan" => $paket[0]]); $kat = Zugriff::kategorie("Kurs", 0, $r); foreach (range(1, 30) as $tag) { Zugriff::inhalt(["title" => "Lektion " . $tag, "slug" => "lektion-" . $tag, "category_id" => $kat, "access_after_days" => $tag - 1]); } Zugriff::merker(); $antwort = [[], [], []];
        foreach (range(0, 29) as $tag) { $db->execute("DELETE FROM cms_user_subscriptions"); $abo($k["mona"], $paket[0], $tag); Zugriff::frisch(); Zugriff::als($k["mona"]);
            $antwort[0][] = (int) $db->get_var("SELECT COUNT(*) FROM cms_posts p WHERE " . ContentAccess::fullTextSql("p", "post"));
            $antwort[1][] = count(array_filter(ContentAccess::decideRows($db->get_results("SELECT * FROM cms_posts"), "post"), static fn ($u): bool => $u->isFull())); $antwort[2][] = MemberContents::page(false, 1, "de")["total"]; }
        $antwort[] = count(AccessRuleRepository::getInstance()->all()); Zugriff::antworte($antwort);'), 'jeden Tag eine Lektion mehr, im Urteil, in der Datenbank und in „Deine Inhalte“');
});

T::run('T462-24 Block „nicht für dieses Paket“ vor der Freigabe', static function () use ($dienst): void {
    T::same([[false, false, true], [true, true, false], [true, false, false]], $dienst('$r = Zugriff::regel(["plan" => $paket[0]]); $block = static fn (string $text, ?string $art = null): array => ["type" => "paragraph", "data" => ["text" => $text]] + ($art === null ? [] : ["tunes" => ["cmsAccess" => ["rule" => $r, "mode" => $art]]]);
        $offen = Zugriff::inhalt(["content" => json_encode(["blocks" => [$block("Immer"), $block("NurMitPaket", "only"), $block("OhnePaket", "except")]])]); $zu = Zugriff::inhalt(["access_rule_id" => $r, "access_after_days" => 5, "content" => json_encode(["blocks" => [$block("Immer"), $block("OhnePaket", "except")]])]); Zugriff::merker(); $abo($k["mona"], $paket[0], 1); $antwort = [];
        Zugriff::als($k["mona"]); $zeile = ContentAccess::redact(Zugriff::zeile($zu), "post"); $antwort[] = [str_contains($zeile["content"], "Immer"), str_contains($zeile["content"], "OhnePaket"), str_contains(AccessNotice::html($zeile, "de"), $zeigen(4))];
        foreach ([$k["mona"], 0] as $konto) { Zugriff::als($konto); $text = ContentAccess::redact(Zugriff::zeile($offen), "post")["content"]; $antwort[] = [str_contains($text, "Immer"), str_contains($text, "NurMitPaket"), $konto > 0 && str_contains($text, "OhnePaket")]; }
        Zugriff::antworte($antwort);'), 'Blockregeln kennen keine Zeitangabe; die Seite nennt das Datum');
});

T::run('D46-54 Zeitangabe nachträglich, bestehende Mitglieder', static function () use ($dienst): void {
    T::same(['full', 'full', 'teaser', 'full', true, true], $dienst('$r = Zugriff::regel(["plan" => $paket[0]]); $id = Zugriff::inhalt(["access_rule_id" => $r]); $abo($k["mona"], $paket[0], 100); $abo($k["nico"], $paket[0], 2); Zugriff::frisch(); $regeln = AccessRuleRepository::getInstance();
        Zugriff::als($k["nico"]); $antwort = [$urteil($id)[0]]; $vorher = RuleFlags::hasSchedules(); $regeln->assign("post", [$id], false, 1, null, new AccessSchedule(30)); Zugriff::frisch();
        Zugriff::als($k["mona"]); $antwort[] = $urteil($id)[0]; Zugriff::als($k["nico"]); $antwort[] = $urteil($id)[0]; $regeln->assign("post", [$id], false, 1, null, new AccessSchedule()); Zugriff::frisch(); Zugriff::als($k["nico"]); $antwort[] = $urteil($id)[0];
        Zugriff::antworte([...$antwort, !$vorher, RuleFlags::mismatches($db) === []]);'), 'gilt sofort für alle, zählt ab dem Beginn der Mitgliedschaft, ist wieder abnehmbar');
});

T::run('S462-03 Zeitangabe ohne Regel, Autor, Administration, Filter', static function () use ($dienst): void {
    T::same([['full', 'no_rule'], ['full', 'author'], ['full', 'admin'], ['teaser', 'filter'], [0, 1]], $dienst('$ohne = Zugriff::inhalt(["access_after_days" => 5, "access_for_days" => 1]); $r = Zugriff::regel(["plan" => $paket[0]]); $id = Zugriff::inhalt(["access_rule_id" => $r, "access_after_days" => 50, "author_id" => $k["nico"]]); $frei = Zugriff::inhalt(["access_rule_id" => $r]); Zugriff::merker(); $abo($k["mona"], $paket[0], 3); $antwort = [];
        foreach ([[0, $ohne], [$k["nico"], $id], [1, $id]] as [$konto, $nummer]) { Zugriff::als($konto); $antwort[] = array_slice($urteil($nummer), 0, 2); }
        Zugriff::als($k["mona"]); $vorher = count(MemberContents::page(false, 1, "de")["items"]); CMS\Hooks::addFilter("cms_content_access_decision", static fn () => AccessDecision::TEASER); ContentAccess::flush(); $antwort[] = array_slice($urteil($frei), 0, 2); $antwort[] = [count(MemberContents::page(false, 1, "de")["items"]), $vorher]; Zugriff::antworte($antwort);'), 'wirkt nur mit Regel und nie gegen Autor und Administration; der Filter verschärft auch hier');
});

T::run('Zahl der Abfragen ohne und mit Zeitangabe', static function () use ($dienst): void {
    T::same([[2, [], []], 0, 0, 1, 0], $dienst('$r = Zugriff::regel(["logged_in" => ""]); foreach (range(1, 20) as $i) { Zugriff::inhalt(["access_rule_id" => $r]); } $zeilen = $db->get_results("SELECT * FROM cms_posts"); $antwort = [];
        $zaehle = static function () use (&$zeilen, $k, $db): int { Zugriff::frisch(); Zugriff::als($k["mona"]); RuleFlags::hasAccessRules(); AccessRuleRepository::getInstance()->all(); AccessRuleRepository::getInstance()->hasSchedule("post"); cms_load_role_capabilities("member");
            return Zugriff::abfragen(static function () use (&$zeilen): void { ContentAccess::redactRows($zeilen, "post"); ContentAccess::listSql("p", "post"); ContentAccess::fullTextSql("p", "post"); ContentAccess::columnsSql("p", "post"); }); };
        $antwort[] = [$zaehle(), (new ReflectionProperty(Membership::class, "terms"))->getValue(), (new ReflectionProperty(Membership::class, "accounts"))->getValue()]; Zugriff::leeren(); Zugriff::frisch(); $zeilen = []; RuleFlags::hasAccessRules(); $antwort[] = Zugriff::abfragen(static fn () => [ContentAccess::listSql("p", "post"), ContentAccess::columnsSql("p", "post"), ContentAccess::memberSql("p", "post", false)]); RuleFlags::hasAccessRules();
        $antwort[] = Zugriff::abfragen(static fn () => MemberContents::page(true, 1, "de")); $r = Zugriff::regel(["logged_in" => ""]); foreach (range(1, 20) as $i) { Zugriff::inhalt(["access_rule_id" => $r, "access_after_days" => $i]); } Zugriff::merker(); $zeilen = $db->get_results("SELECT * FROM cms_posts"); foreach (["user_subscriptions.access_since", "user_subscriptions.paused_at", "user_groups.plan_since"] as $s) { [$t, $c] = explode(".", $s); $db->columnExists("cms_" . $t, $c); }
        $antwort[] = min(1, $zaehle()); Zugriff::als(0); ContentAccess::redactRows($zeilen, "post"); $antwort[] = Zugriff::abfragen(static fn () => ContentAccess::redactRows($zeilen, "post")); Zugriff::antworte($antwort);'), '„angemeldet“ ohne Zeitangabe: die zwei Abfragen aus 4.6.1, keine Mitgliedschaft; ohne Regeln keine; Gäste keine weitere');
});

T::run('Datenbank vor dem Update', static function () use ($dienst, $r, $site): void {
    foreach (['posts', 'pages', 'content_entries'] as $tabelle) {
        $r->pdo->exec("ALTER TABLE cms_{$tabelle} DROP COLUMN access_after_days, DROP COLUMN access_for_days");
    }
    array_map(unlink(...), glob($site->dir . '/cache/db_runtime_exists_*') ?: []);
    $daten = $dienst('$r = Zugriff::regel(["plan" => $paket[0]]); $id = Zugriff::inhalt(["access_rule_id" => $r, "slug" => "vor-update"]); $abo($k["mona"], $paket[0], 1); Zugriff::frisch(); Zugriff::als($k["mona"]); $antwort = [$urteil($id)[0], count($db->get_col("SELECT p.id FROM cms_posts p WHERE " . ContentAccess::fullTextSql("p", "post"))), MemberContents::page(false, 1, "de")["total"], MemberContents::page(true, 1, "de")["total"]];
        $antwort[] = AccessRuleRepository::getInstance()->assign("post", [$id], false, 1, null, new AccessSchedule(5))["success"]; $antwort[] = AccessRuleRepository::getInstance()->assign("post", [$id], $r, 1)["success"]; $antwort[] = str_contains(ContentAccess::columnsSql("p", "post"), "after"); $antwort[] = CMS\Services\Access\AccessEditor::card("post", $id, 1)["schedule"]; $antwort[] = RuleFlags::mismatches($db); Zugriff::antworte($antwort);');
    T::same(['full', 1, 1, 0, false, true, false, null, []], $daten, 'Regeln gelten wie mit 4.6.1, die Karte zeigt keine Zeitangabe, Speichern meldet das Update');
    $seiten = [];
    foreach (['/blog/vor-update', '/member/contents', '/member/contents?view=upcoming', '/member/dashboard', '/'] as $weg) {
        $seiten[$weg] = $r->holen('mona', $weg)['status'];
    }
    foreach (['/admin/posts', '/admin/posts?action=new', '/admin/pages'] as $weg) {
        $seiten[$weg] = $r->holen('admin', $weg)['status'];
    }
    T::same([], array_filter($seiten, static fn (int $status): bool => $status >= 500), 'kein Fehler 500');
    foreach (['posts', 'pages', 'content_entries'] as $tabelle) {
        $r->pdo->exec("ALTER TABLE cms_{$tabelle} ADD COLUMN access_after_days SMALLINT UNSIGNED NULL, ADD COLUMN access_for_days SMALLINT UNSIGNED NULL");
    }
    array_map(unlink(...), glob($site->dir . '/cache/db_runtime_exists_*') ?: []);
});
