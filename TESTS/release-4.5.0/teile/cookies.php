<?php
/**
 * Cookie-Banner vor und nach dem ersten Öffnen der Cookie-Verwaltung: Die Tabellen entstehen erst dort.
 */

declare(strict_types=1);

$site = LiveSite::start('rel450cookies');
$exists = static fn (): bool => (int) $site->pdo()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '%cookie\\_categories'")->fetchColumn() > 0;

T::run('Cookie-Banner ohne Cookie-Verwaltung', static function () use ($site, $exists): void {
    $site->pdo()->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('cookie_consent_enabled', '1', 1)");
    T::same(false, $exists(), 'Tabelle fehlt noch');
    T::same(200, $site->request('/')['status'], 'Startseite');
    $config = (string) $site->runPhp("echo json_encode((new ReflectionMethod(CMS\\Services\\CookieConsentService::class, 'buildConsentConfiguration'))->invoke(CMS\\Services\\CookieConsentService::getInstance()));");
    T::same(['necessary', 'analytics', 'marketing', 'external_media'], array_keys((array) (json_decode($config, true)['categories'] ?? [])), 'Vorgabe der Kategorien');
    T::check(!str_contains($site->logs(), 'cookie_categories'), 'kein Eintrag im Fehlerprotokoll', substr($site->logs(), -400));
});

T::run('Nach dem Öffnen der Cookie-Verwaltung gelten sofort die gespeicherten Kategorien', static function () use ($site, $exists): void {
    $admin = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    T::same(200, $site->request('/admin/cookie-manager', $admin)['status'], 'Cookie-Verwaltung');
    T::same(true, $exists(), 'Tabelle angelegt');
    $site->pdo()->exec("UPDATE cms_cookie_categories SET name = 'Statistik mit Eigenname' WHERE slug = 'analytics'");
    $config = (string) $site->runPhp("echo json_encode((new ReflectionMethod(CMS\\Services\\CookieConsentService::class, 'buildConsentConfiguration'))->invoke(CMS\\Services\\CookieConsentService::getInstance()));");
    T::check(str_contains($config, 'Statistik mit Eigenname'), 'gespeicherter Name', substr($config, 0, 400));
});

$assertCleanLogs($site);
