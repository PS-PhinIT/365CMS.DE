<?php
/**
 * 4.3.6 (REFS-13): Das Sicherheits-Audit bewertet den Spam-Schutz der integrierten Formulare (Formularmodul samt
 * Kontaktformular) statt eines Kontakt-Plugins, das seit 4.0 nicht mehr geladen wird. Ohne Datenbank: Formularliste und
 * AntiSpam-Einstellungen werden direkt übergeben. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('REFS-13: Sicherheits-Audit prüft die integrierten Formulare statt eines Kontakt-Plugins', static function (): void {
    require_once ABSPATH . 'includes/functions/escaping.php';
    require_once ABSPATH . 'admin/modules/security/SecurityAuditModule.php';

    $source = (string) file_get_contents(ABSPATH . 'admin/modules/security/SecurityAuditModule.php');
    T::check(!str_contains($source, 'CMS_Contact_Frontend') && !str_contains($source, 'CMS_CONTACT_PLUGIN_DIR'), 'keine Prüfung des nie geladenen Kontakt-Plugins mehr');

    $module = (new ReflectionClass(SecurityAuditModule::class))->newInstanceWithoutConstructor();
    $inspect = static fn (string $abspath, ?array $forms): array => (new ReflectionMethod($module, 'inspectFormsAntispamRuntime'))->invoke($module, $abspath, $forms);
    $evaluate = static fn (bool $commentWired, array $forms, array $settings, bool $commentsEnabled): array
        => (new ReflectionMethod($module, 'evaluateAntispamCheck'))->invoke($module, $commentWired, $forms, $settings, $commentsEnabled);
    $form = static fn (string $title, string $level = 'standard', int $rateLimit = 5): array
        => ['id' => 1, 'form_key' => strtolower($title), 'title' => $title, 'status' => 'active', 'settings' => ['antispam_level' => $level, 'rate_limit' => $rateLimit]];

    // Verdrahtung des echten Codes: FormFrontendController → FormSpamGuard::check() → AntispamService::evaluate().
    $none = $inspect(ABSPATH, []);
    T::same([true, false, []], [$none['ok'], $none['active'], $none['weak']], 'ohne aktive Formulare: angebunden, nicht aktiv');
    $contact = $inspect(ABSPATH, [$form('Kontakt'), $form('Anfrage', 'high')]);
    T::same([true, true, []], [$contact['ok'], $contact['active'], $contact['weak']], 'Standard und hoch: nicht schwach');
    T::check(str_contains($contact['detail'], '2 aktive Formulare') && str_contains($contact['detail'], 'Captcha bei 1'), 'Detail nennt Zahl und Captcha-Formulare', $contact['detail']);
    $weak = $inspect(ABSPATH, [$form('Kontakt', 'low'), $form('Newsletter', 'standard', 0), $form('Rückruf')]);
    T::same(['Kontakt (Stufe niedrig: nur Honeypot)', 'Newsletter (ohne Rate-Limit)'], $weak['weak'], 'Stufe niedrig und Rate-Limit 0 gelten als schwach');

    $unwiredRoot = sys_get_temp_dir() . '/cms-audit-forms-' . bin2hex(random_bytes(4)) . '/';
    mkdir($unwiredRoot . 'core/Services/Forms', 0775, true);
    file_put_contents($unwiredRoot . 'core/Services/Forms/FormFrontendController.php', '<?php // ohne Spam-Prüfung');
    $unwired = $inspect($unwiredRoot, [$form('Kontakt')]);
    unlink($unwiredRoot . 'core/Services/Forms/FormFrontendController.php');
    rmdir($unwiredRoot . 'core/Services/Forms');
    rmdir($unwiredRoot . 'core/Services');
    rmdir($unwiredRoot . 'core');
    rmdir($unwiredRoot);
    T::same(false, $unwired['ok'], 'fehlende Anbindung der Formulare erkannt');
    T::same('critical', $evaluate(true, $unwired, [], true)['status'], 'fehlende Anbindung: kritisch');

    // Der frühere Fehlbefund: AntiSpam aus, Kommentare global aus, aber aktive Formulare nehmen Einsendungen an.
    $disabled = ['antispam_enabled' => '0'];
    $falseOk = $evaluate(true, $contact, $disabled, false);
    T::same('warning', $falseOk['status'], 'AntiSpam aus, Kommentare aus, Formulare aktiv: Warnung statt OK', $falseOk['detail']);
    T::check(str_contains($falseOk['detail'], 'Formulare werden ohne die zentralen Regeln'), 'Warnung nennt die Formulare');
    T::same('ok', $evaluate(true, $none, $disabled, false)['status'], 'AntiSpam aus, Kommentare aus, kein Formular aktiv: OK');
    T::same('warning', $evaluate(true, $none, $disabled, true)['status'], 'AntiSpam aus, Kommentare an: Warnung');

    $enabled = ['antispam_enabled' => '1', 'antispam_honeypot' => '1', 'antispam_min_time' => '3', 'antispam_block_empty_ua' => '1', 'antispam_max_links' => '2'];
    $ok = $evaluate(true, $contact, $enabled, true);
    T::same('ok', $ok['status'], 'AntiSpam an, Formulare ausreichend geschützt: OK', $ok['detail']);
    T::check(str_contains($ok['detail'], 'Honeypot, Mindestzeit 3 s, User-Agent-Prüfung, höchstens 2 Links, Blacklist') && str_contains($ok['detail'], '2 aktive Formulare'), 'OK nennt die aktiven Regeln und Formulare');
    $weakCheck = $evaluate(true, $weak, $enabled, true);
    T::same('warning', $weakCheck['status'], 'AntiSpam an, schwach geschütztes Formular: Warnung');
    T::check(str_contains($weakCheck['detail'], 'Kontakt (Stufe niedrig: nur Honeypot)'), 'Warnung nennt das Formular', $weakCheck['detail']);
    T::same('warning', $evaluate(true, ['ok' => true, 'active' => true, 'unknown' => true, 'weak' => [], 'detail' => ''], $enabled, true)['status'], 'Formulare nicht lesbar: Warnung');
    T::same('critical', $evaluate(false, $contact, $enabled, true)['status'], 'Kommentare nicht angebunden: kritisch');

    $doc = (string) file_get_contents(dirname(ABSPATH) . '/DOC/admin/security/SECURITY-AUDIT.md');
    T::check(str_contains($doc, 'integrierten Formulare') && str_contains($doc, 'nur Honeypot'), 'SECURITY-AUDIT.md beschreibt die Prüfung der integrierten Formulare');
});
