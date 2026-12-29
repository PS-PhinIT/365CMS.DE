<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Translation Helper: __()
 */
function __(string $text, string $domain = 'default'): string {
    return \CMS\Services\TranslationService::getInstance()->translate($text, $domain);
}

/**
 * Translation Helper: _e()
 */
function _e(string $text, string $domain = 'default'): void {
    echo __($text, $domain);
}

/**
 * Translation Helper: _x()
 */
function _x(string $text, string $context, string $domain = 'default'): string {
    return __($text, $domain);
}

/**
 * Translation Helper: _n()
 */
function _n(string $single, string $plural, int $number, string $domain = 'default'): string {
    return \CMS\Services\TranslationService::getInstance()->translatePlural($single, $plural, $number, $domain);
}

/**
 * Translation Helper: _ex()
 */
function _ex(string $text, string $context, string $domain = 'default'): void {
    echo _x($text, $context, $domain);
}

/**
 * Öffentlicher Autorenname für Beiträge ohne eigenen Autorennamen und ohne Anzeigenamen des Kontos (Audit 4.3.6, THEME-16):
 * „Redaktion“ bzw. „Editorial team“ (Sprachschlüssel `theme.post.default_author`). Der Login-Name erscheint nie öffentlich;
 * er ist die Hälfte der Anmeldedaten. Ohne `$locale` gilt die Sprache der Anfrage (`/en/…` → en).
 */
function cms_default_author_label(?string $locale = null): string {
    if ($locale === null && function_exists('cms_resolve_archive_locale')) {
        $locale = cms_resolve_archive_locale(null);
    }

    try {
        $label = trim(\CMS\Services\TranslationService::getInstance()->translate('theme.post.default_author', 'default', [], $locale));
    } catch (\Throwable) {
        $label = '';
    }

    if ($label === '' || $label === 'theme.post.default_author') {
        return !in_array($locale, [null, '', 'de'], true) ? 'Editorial team' : 'Redaktion';
    }

    return $label;
}

/**
 * SQL-Ausdruck für den öffentlichen Autornamen eines Beitrags: eigener Autorenname am Beitrag, sonst Anzeigename des Kontos,
 * sonst cms_default_author_label() – nie `users.username` (Audit 4.3.6, THEME-16). Aliase nur aus Buchstaben, Ziffern, `_`.
 */
function cms_post_author_name_sql(?string $locale = null, string $postAlias = 'p', string $userAlias = 'u'): string {
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $postAlias) !== 1 || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $userAlias) !== 1) {
        throw new \InvalidArgumentException('Ungültiger Tabellenalias.');
    }

    $label = cms_default_author_label($locale);
    // Text aus dem Sprachkatalog als SQL-Literal: ohne Backslash (dessen Bedeutung hängt von NO_BACKSLASH_ESCAPES ab), ' verdoppelt.
    $literal = "'" . str_replace(['\\', "'"], ['', "''"], $label) . "'";

    return "COALESCE(NULLIF({$postAlias}.author_display_name, ''), NULLIF({$userAlias}.display_name, ''), {$literal})";
}
