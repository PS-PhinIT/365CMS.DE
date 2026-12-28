<?php
/**
 * 4.3.6 (REFS-13): Das Sicherheits-Audit bewertet den Spam-Schutz der integrierten Formulare (Formularmodul samt
 * Kontaktformular) statt eines Kontakt-Plugins, das seit 4.0 nicht mehr geladen wird. Ohne Datenbank: Formularliste und
 * AntiSpam-Einstellungen werden direkt übergeben, der Leser der aktiven Formulare bekommt einen Ersatz für FormService
 * (nur lesende Methoden; jeder andere Aufruf, etwa ensureContactForm(), bricht den Test ab). Wird von
 * TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('REFS-13: Sicherheits-Audit prüft die integrierten Formulare statt eines Kontakt-Plugins', static function (): void {
    require_once ABSPATH . 'includes/functions/escaping.php';
    require_once ABSPATH . 'admin/modules/security/SecurityAuditModule.php';

    $source = (string) file_get_contents(ABSPATH . 'admin/modules/security/SecurityAuditModule.php');
    T::check(!str_contains($source, 'CMS_Contact_Frontend') && !str_contains($source, 'CMS_CONTACT_PLUGIN_DIR'), 'keine Prüfung des nie geladenen Kontakt-Plugins mehr');

    $module = (new ReflectionClass(SecurityAuditModule::class))->newInstanceWithoutConstructor();
    $inspect = static fn (string $abspath, ?array $forms, ?Closure $reader = null): array => (new ReflectionMethod($module, 'inspectFormsAntispamRuntime'))->invoke($module, $abspath, $forms, $reader);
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
    T::check(str_contains($weakCheck['detail'], 'Schwach geschützt: Kontakt (Stufe niedrig: nur Honeypot), Newsletter (ohne Rate-Limit). Schutzstufe'), 'Warnung nennt die Formulare vollständig (nicht abgeschnitten)', $weakCheck['detail']);
    T::same('warning', $evaluate(true, ['ok' => true, 'active' => true, 'unknown' => true, 'weak' => [], 'detail' => ''], $enabled, true)['status'], 'Formulare nicht lesbar: Warnung');
    T::same('critical', $evaluate(false, $contact, $enabled, true)['status'], 'Kommentare nicht angebunden: kritisch');

    // Detailtext bei abgeschaltetem AntiSpam: die Formulare nutzen nur ihren eigenen Schutz, nicht die zentralen Regeln.
    T::check(!str_contains($falseOk['detail'], 'zentrale AntiSpam-Regeln') && !str_contains($falseOk['detail'], 'nutzen die zentrale'), 'AntiSpam aus: Detail behauptet keine zentralen AntiSpam-Regeln für die Formulare', $falseOk['detail']);
    T::check(str_contains($falseOk['detail'], '2 aktive Formulare mit eigenem Schutz (Honeypot, Mindestzeit 3 s, Rate-Limit; Captcha bei 1 mit Stufe hoch)'), 'AntiSpam aus: Detail nennt den eigenen Formularschutz', $falseOk['detail']);
    T::check(str_contains($ok['detail'], 'Kommentare und Formulare nutzen die zentrale AntiSpam-Auswertung'), 'AntiSpam an: zentrale Auswertung auch für die Formulare genannt', $ok['detail']);

    // Nachprüfung: Formulare mit Stufe niedrig prüft FormSpamGuard nur per Honeypot (keine Mindestzeit, kein Rate-Limit, keine
    // zentrale AntiSpam-Auswertung). Der Detailtext darf das nicht allen Formularen pauschal zuschreiben.
    $weakDetail = $weakCheck['detail'];
    T::check(!str_contains($weakDetail, 'mit eigenem Schutz (Honeypot, Mindestzeit'), 'Stufe niedrig dabei: kein pauschales „mit eigenem Schutz (Honeypot, Mindestzeit …, Rate-Limit)“ für alle Formulare', $weakDetail);
    T::check(str_starts_with($weakDetail, '3 aktive Formulare mit eigenem Schutz: Honeypot bei allen, Mindestzeit 3 s bei 2, Rate-Limit bei 1. Schwach geschützt:'), 'Detail nennt den Schutz je Formularzahl', $weakDetail);
    T::check(!str_contains($weakDetail, 'Kommentare und Formulare nutzen die zentrale'), 'Stufe niedrig dabei: keine zentrale Auswertung für alle Formulare behauptet', $weakDetail);
    $mixed = $evaluate(true, $inspect(ABSPATH, [$form('Kontakt', 'low'), $form('Rückruf')]), $enabled, true)['detail'];
    T::check(str_starts_with($mixed, '2 aktive Formulare mit eigenem Schutz: Honeypot bei allen, Mindestzeit 3 s bei 1, Rate-Limit bei 1.') && str_contains($mixed, 'Kommentare und Formulare ab Stufe standard nutzen die zentrale AntiSpam-Auswertung'), 'zentrale Auswertung nur für Formulare ab Stufe standard genannt', $mixed);
    $allLow = $evaluate(true, $inspect(ABSPATH, [$form('Kontakt', 'low'), $form('Umfrage', 'low')]), $enabled, true)['detail'];
    T::check(str_starts_with($allLow, '2 aktive Formulare mit eigenem Schutz: Honeypot bei allen, Mindestzeit 3 s bei 0, Rate-Limit bei 0.') && str_contains($allLow, 'Kommentare nutzen die zentrale AntiSpam-Auswertung') && !str_contains($allLow, 'Kommentare und Formulare'), 'nur Formulare mit Stufe niedrig: zentrale Auswertung nur für Kommentare', $allLow);
    T::same('1 aktives Formular mit eigenem Schutz: nur Honeypot. Schwach geschützt: Kontakt (Stufe niedrig: nur Honeypot). Schutzstufe unter Formulare → Einstellungen anheben.', $inspect(ABSPATH, [$form('Kontakt', 'low')])['detail'], 'ein Formular mit Stufe niedrig: nur Honeypot');
    T::same('1 aktives Formular mit eigenem Schutz: Honeypot, Mindestzeit 3 s, ohne Rate-Limit. Schwach geschützt: Newsletter (ohne Rate-Limit). Schutzstufe unter Formulare → Einstellungen anheben.', $inspect(ABSPATH, [$form('Newsletter', 'standard', 0)])['detail'], 'ein Formular ohne Rate-Limit: Honeypot und Mindestzeit, ohne Rate-Limit');

    // Lesepfad der aktiven Formulare (FormService::list() und findByKey(), ohne Schreibzugriff).
    $store = static fn (array $rows, bool $available = true): object => new class ($rows, $available) {
        /** @var list<array<string,mixed>> */
        public array $listFilters = [];

        public function __construct(private array $rows, private bool $available)
        {
        }

        public function isAvailable(): bool
        {
            return $this->available;
        }

        public function list(array $filter = [], int $offset = 0, int $limit = 200): array
        {
            $this->listFilters[] = $filter;

            return array_values(array_filter($this->rows, static fn (array $row): bool => $row['status'] === ($filter['status'] ?? $row['status'])));
        }

        public function findByKey(string $key): ?array
        {
            foreach ($this->rows as $row) {
                if ($row['form_key'] === $key) {
                    return $row;
                }
            }

            return null;
        }

        public function __call(string $name, array $arguments): never
        {
            throw new LogicException('Sicherheits-Audit darf FormService::' . $name . '() nicht aufrufen');
        }
    };
    $read = static fn (object $forms, string $contactKey = 'kontakt'): array
        => (new ReflectionMethod($module, 'readActiveFormsForAudit'))->invoke($module, $forms, $contactKey);
    $row = static fn (string $key, string $status = 'active', string $level = 'standard'): array
        => ['id' => 7, 'form_key' => $key, 'title' => ucfirst($key), 'status' => $status, 'settings' => ['antispam_level' => $level, 'rate_limit' => 5]];
    $keys = static fn (array $forms): array => array_map(static fn (array $form): string => (string) $form['form_key'], $forms);

    // Frische Installation: Tabelle leer, /kontakt ist trotzdem geroutet und legt das eingebaute Formular erst beim Aufruf an.
    $fresh = $store([]);
    $builtin = $read($fresh);
    T::same(['kontakt'], $keys($builtin), 'kein Formular angelegt, Kontaktformular eingebaut → aktiv');
    T::same([['status' => 'active']], $fresh->listFilters, 'liest nur aktive Formulare');
    T::same(['standard', 5, 'active'], [$builtin[0]['settings']['antispam_level'] ?? null, $builtin[0]['settings']['rate_limit'] ?? null, $builtin[0]['status']], 'eingebautes Kontaktformular mit Standardeinstellungen (Stufe standard, Rate-Limit 5)');
    $freshRuntime = $inspect(ABSPATH, null, static fn (): array => $read($store([])));
    T::same([true, true, false, []], [$freshRuntime['ok'], $freshRuntime['active'], $freshRuntime['unknown'], $freshRuntime['weak']], 'frische Installation: Kontaktformular aktiv, nicht schwach');
    $freshCheck = $evaluate(true, $freshRuntime, $disabled, false);
    T::same('warning', $freshCheck['status'], 'frische Installation, AntiSpam aus, Kommentare aus: Warnung statt OK (ohne vorherigen Aufruf von /kontakt)', $freshCheck['detail']);
    T::check(str_contains($freshCheck['detail'], '1 aktives Formular'), 'Warnung zählt das eingebaute Kontaktformular', $freshCheck['detail']);

    T::same(['kontakt'], $keys($read($store([$row('kontakt')]))), 'angelegtes Kontaktformular nicht doppelt gezählt');
    T::same([], $read($store([$row('kontakt', 'inactive')])), 'deaktiviertes Kontaktformular: /kontakt ohne Formular, nichts aktiv');
    T::same(['anfrage'], $keys($read($store([$row('anfrage')]), 'anfrage')), 'Kontaktformular per contact_form_key auf ein aktives Formular gelegt: kein eingebautes dazu');
    T::same(['newsletter', 'kontakt'], $keys($read($store([$row('newsletter'), $row('anfrage', 'inactive')]), 'anfrage')), 'gewähltes Formular inaktiv, kontakt fehlt: /kontakt legt das eingebaute an → aktiv');
    T::same([], $read($store([], false)), 'Formulartabelle fehlt: kein Formular');

    // Lesefehler: unbekannt → Warnung, auch bei abgeschaltetem AntiSpam und Kommentaren.
    $failing = $inspect(ABSPATH, null, static fn (): array => throw new RuntimeException('Tabelle gesperrt'));
    T::same([true, true, true], [$failing['ok'], $failing['active'], $failing['unknown']], 'Lesefehler: angebunden, als aktiv und unbekannt gewertet');
    T::same('warning', $evaluate(true, $failing, $disabled, false)['status'], 'Lesefehler, AntiSpam aus, Kommentare aus: Warnung');
    T::same('warning', $evaluate(true, $failing, $enabled, true)['status'], 'Lesefehler, AntiSpam an: Warnung');

    // Ohne Ersatz liest die Zeile über FormService samt eingebautem Kontaktformular (contact_form_key aus den Formular-Einstellungen).
    T::check(str_contains($source, "\$this->readActiveFormsForAudit(\n") && str_contains($source, "FormSettings::string('contact_form_key', \\CMS\\Services\\Forms\\FormService::CONTACT_FORM_KEY)")
        && str_contains($source, '\\CMS\\Services\\Forms\\FormService::getInstance(),'), 'Standardpfad: readActiveFormsForAudit() mit FormService und contact_form_key');
    T::check(preg_match('/function readActiveFormsForAudit\(.*?\n    \}/s', $source, $body) === 1 && !preg_match('/ensureContactForm|->(insert|save|create|update|query)\(/', $body[0]), 'Leser schreibt nicht (kein ensureContactForm())');

    $doc = (string) file_get_contents(dirname(ABSPATH) . '/DOC/admin/security/SECURITY-AUDIT.md');
    T::check(str_contains($doc, 'integrierten Formulare') && str_contains($doc, 'nur Honeypot'), 'SECURITY-AUDIT.md beschreibt die Prüfung der integrierten Formulare');
    T::check(str_contains($doc, 'Das eingebaute Kontaktformular (`/kontakt`, `/contact`) zählt dabei als aktiv, auch wenn es noch nicht angelegt ist'), 'SECURITY-AUDIT.md: eingebautes Kontaktformular zählt auch vor dem ersten Aufruf');
});
