<?php
/**
 * Gegenprobe von `TESTS/update-swap/signature.php` (42X-06, 4.2.9, signierte Core-Update-Pakete): `Security\UpdateSignatureVerifier`,
 * `Security\UpdateTrustAnchors` und die Prüfung vor dem Entpacken in `UpdateService`.
 *
 * Format wie `TESTS/community-mutants/catalog.php`: Name => [Datei relativ zu CMS/, Suchtext, Ersatz, Suite, needsDb, Regel, quick, env, requires].
 * Der Katalog liegt bewusst neben der Suite und nicht unter `community-mutants/` (dessen Gesamtkatalog ist auf 800 Mutanten begrenzt):
 * `TESTS/update-swap/signature.php` startet jede Mutante selbst über den Haken `TESTS/lib/Mutant.php` (`CMS_TEST_MUTANT_CATALOG`)
 * und erwartet Exit 1, wie `user-role-hook` mit seinen eigenen Mutanten.
 *
 * @package CMSv2\Core\Services\Security
 */

declare(strict_types=1);

return [
    'update-sig-enforce' => ['core/Services/Security/UpdateSignatureVerifier.php', "'accepted' => \$verified || \$this->mode !== self::MODE_ENFORCE,", "'accepted' => true,", 'update-swap', false, 'Im Modus enforce wird nur ein gültig signiertes Paket angenommen', true, [], ['sodium']],
    'update-sig-verify' => ['core/Services/Security/UpdateSignatureVerifier.php', "sodium_crypto_sign_verify_detached(\$raw, \$message, \$publicKey) ? self::STATUS_VALID", "true ? self::STATUS_VALID", 'update-swap', false, 'Die Ed25519-Signatur wird tatsächlich geprüft', true, [], ['sodium']],
    'update-sig-version-bound' => ['core/Services/Security/UpdateSignatureVerifier.php', ". 'version:' . \$version . \"\\n\"", ". 'version:' . \"\\n\"", 'update-swap', false, 'Die Version ist Teil der signierten Nachricht (keine Vertauschung)', false, [], ['sodium']],
    'update-sig-type-bound' => ['core/Services/Security/UpdateSignatureVerifier.php', ". 'type:' . \$type . \"\\n\"", ". 'type:' . \"\\n\"", 'update-swap', false, 'Der Pakettyp (update/full) ist Teil der signierten Nachricht', false, [], ['sodium']],
    'update-sig-revoked' => ['core/Services/Security/UpdateSignatureVerifier.php', "\$anchor['revoked'] => self::STATUS_REVOKED,", "false => self::STATUS_REVOKED,", 'update-swap', false, 'Ein widerrufener Schlüssel gilt nicht', false, [], ['sodium']],
    'update-sig-expired' => ['core/Services/Security/UpdateSignatureVerifier.php', "\$anchor['valid_until'] !== null && \$now > \$anchor['valid_until'] => self::STATUS_EXPIRED,", "false => self::STATUS_EXPIRED,", 'update-swap', false, 'Ein abgelaufener Schlüssel gilt nicht', false, [], ['sodium']],
    'update-sig-default-mode' => ['core/Services/Security/UpdateSignatureVerifier.php', "default => \$anchorsConfigured ? self::MODE_ENFORCE : self::MODE_UNCONFIGURED,", "default => self::MODE_UNCONFIGURED,", 'update-swap', false, 'Sobald ein Anker eingetragen ist, gilt ohne Angabe enforce', true, [], ['sodium']],
    'update-sig-config-revoke' => ['core/Services/Security/UpdateTrustAnchors.php', "\$anchors[\$keyId]['revoked'] = true;", "\$anchors[\$keyId]['revoked'] = false;", 'update-swap', false, 'config/app.php kann einen Code-Anker widerrufen', false, [], ['sodium']],
    'update-sig-config-replace' => ['core/Services/Security/UpdateTrustAnchors.php', "if (\$publicKey !== '' && !hash_equals(\$anchors[\$keyId]['public_key'], \$publicKey)) {", "if (false) {", 'update-swap', false, 'Ein abweichender Schlüssel gleicher Kennung aus config/app.php wird gemeldet und nicht übernommen', false, [], ['sodium']],
    'update-sig-gate-core-only' => ['core/Services/UpdateService.php', "if (\$type !== 'core') {\n            return ['rejected' => null, 'signature_verified' => false];", "if (true) {\n            return ['rejected' => null, 'signature_verified' => false];", 'update-swap', false, 'Der Updater prüft die Signatur jedes Core-Pakets', true, [], ['sodium']],
    'update-sig-gate-downgrade' => ['core/Services/UpdateService.php', "if (!version_compare(\$version, \$installedVersion, '>')) {", "if (false) {", 'update-swap', false, 'Ein echt signiertes, aber nicht neueres Core-Paket wird abgelehnt', false, [], ['sodium']],
    'update-sig-gate-reject' => ['core/Services/UpdateService.php', "if (!\$verdict['accepted']) {", "if (false) {", 'update-swap', false, 'Eine abgelehnte Signatur bricht die Installation ab', false, [], ['sodium']],
    'update-sig-gate-before-extract' => ['core/Services/UpdateService.php', "if (\$packageCheck['rejected'] !== null) {", "if (false) {", 'update-swap', false, 'downloadAndInstallUpdate() bricht vor dem Entpacken ab, wenn die Prüfung ablehnt', false, [], ['sodium']],
];
