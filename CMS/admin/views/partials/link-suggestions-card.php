<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Passende interne Links (4.4.2, V50-39). Das Skript `js/admin-link-suggestions.js` liest den Text aus dem Editor und setzt den Link dort.
 *
 * @var array{type: string, id: int, locale: string, editor: string, own_card?: string} $linkSuggestions `editor`: CSS-Auswahl des Bereichs mit dem Editor
 */

$lsPage = match ($linkSuggestions['type']) { 'post' => 'posts', 'page' => 'pages', default => '' };
if ((!\CMS\Auth::instance()->isAdmin() && !\CMS\Services\AdminMenu\DelegatedAdminAccess::opensEditor($lsPage)) || !\CMS\Services\CoreModuleService::getInstance()->isModuleEnabled('seo')) {
    return;
}
?>
<details class="card cms-edit-card <?= htmlspecialchars((string) ($linkSuggestions['own_card'] ?? 'w-100'), ENT_QUOTES) ?> cms-collapsible-card" data-link-suggestions
    data-type="<?= htmlspecialchars($linkSuggestions['type'], ENT_QUOTES) ?>" data-id="<?= (int) $linkSuggestions['id'] ?>" data-locale="<?= htmlspecialchars($linkSuggestions['locale'], ENT_QUOTES) ?>"
    data-editor="<?= htmlspecialchars($linkSuggestions['editor'], ENT_QUOTES) ?>" data-token="<?= htmlspecialchars(\CMS\Security::instance()->generateToken('admin_link_suggestions'), ENT_QUOTES) ?>">
    <summary class="card-header d-flex justify-content-between align-items-center cms-collapsible-card__summary">
        <h2 class="card-title mb-0">Passende interne Links</h2>
        <span class="cms-collapsible-card__chevron" aria-hidden="true"></span>
    </summary>
    <div class="card-body">
        <p class="text-secondary small mb-3">Sucht im Text nach Stellen, die zu anderen veröffentlichten Inhalten passen. Nicht gespeicherte Änderungen zählen mit.</p>
        <button type="button" class="btn btn-outline-primary btn-sm" data-link-suggestions-run>Vorschläge suchen</button>
        <p class="mt-3 mb-0" role="status" aria-live="polite" data-link-suggestions-status></p>
        <ul class="list-group list-group-flush" data-link-suggestions-list></ul>
    </div>
</details>
