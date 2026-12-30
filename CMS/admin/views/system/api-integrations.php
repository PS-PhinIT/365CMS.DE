<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * API-Integrationen (4.4.0, V44-04): Schalter, Liste mit Status und Nutzung, Formulare. Geheimnisse zeigt nur die Erfolgsmeldung.
 *
 * @var array<string, mixed> $data
 * @var string $csrfToken
 * @var array|null $alert
 */

use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\PublicApi\ApiClient;
use CMS\Services\PublicApi\ApiClientService;
use CMS\Services\PublicApi\ApiRegistry;
use CMS\Services\PublicApi\ApiScopes;

$apiData = is_array($data ?? null) ? $data : [];
/** @var list<ApiClient> $apiClients */
$apiClients = (array) ($apiData['clients'] ?? []);
$apiUsage = (array) ($apiData['usage'] ?? []);
$apiEnabled = !empty($apiData['enabled']);
$apiE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$apiTime = static fn (int $time): string => $time > 0 ? date('d.m.Y H:i', $time) : 'nie';
$apiTypes = [];
foreach ((array) ($apiData['types'] ?? []) as $apiKey) {
    $apiTypes[$apiKey] = ['posts' => 'Beiträge', 'pages' => 'Seiten'][$apiKey] ?? (ContentTypeRepository::getInstance()->byKey((string) $apiKey)->label ?? $apiKey);
}
$apiLocales = [];
foreach ((array) ($apiData['locales'] ?? []) as $apiKey) {
    $apiLocales[$apiKey] = LocaleRegistry::label((string) $apiKey);
}
$apiFailures = [
    'wrong_secret' => 'falsches Geheimnis', 'wrong_kind' => 'falscher Anmeldeweg', 'revoked' => 'nach dem Widerruf benutzt', 'paused' => 'abgeschaltet',
    'expired' => 'abgelaufen', 'ip' => 'IP-Adresse nicht erlaubt',
];
$apiHidden = static fn (string $action, int $id = 0): string => '<input type="hidden" name="csrf_token" value="' . $apiE($csrfToken) . '"><input type="hidden" name="action" value="' . $apiE($action) . '">'
    . ($id > 0 ? '<input type="hidden" name="client" value="' . $id . '">' : '');

/** Felder für Anlegen und Ändern; `$client` null = neu. */
$apiFields = static function (?ApiClient $client) use ($apiE, $apiTypes, $apiLocales): void {
    $p = 'api' . ($client->id ?? 'New');
    $isKey = $client?->kind === ApiClient::KIND_KEY;
    $checks = static function (string $legend, string $name, array $options, array $selected, string $hint = '') use ($apiE, $p): void {
        foreach (array_diff($selected, array_map('strval', array_keys($options)), $name === 'scopes' ? $selected : []) as $gone) {
            $options[$gone] = 'Zurzeit abgeschaltet:';
        }
        ?>
        <fieldset class="col-12">
            <legend class="form-label"><?= $apiE($legend) ?></legend>
            <div class="row g-1">
                <?php foreach ($options as $value => $label): ?>
                    <div class="col-md-6"><label class="form-check">
                        <input type="checkbox" class="form-check-input" name="<?= $apiE($name) ?>[]" value="<?= $apiE($value) ?>"<?= in_array((string) $value, $selected, true) ? ' checked' : '' ?>>
                        <span class="form-check-label"><?= $apiE($label) ?> <code class="small"><?= $apiE($value) ?></code></span>
                    </label></div>
                <?php endforeach; ?>
            </div>
            <?php if ($hint !== ''): ?><div class="form-hint"><?= $apiE($hint) ?></div><?php endif; ?>
        </fieldset>
        <?php
    };
    ?>
    <div class="row g-3">
        <div class="col-md-6">
            <label class="form-label" for="<?= $p ?>Name">Name</label>
            <input type="text" class="form-control" id="<?= $p ?>Name" name="name" maxlength="100" required value="<?= $apiE($client->name ?? '') ?>">
        </div>
        <div class="col-md-6">
            <label class="form-label" for="<?= $p ?>Expires">Gültig bis einschließlich</label>
            <input type="date" class="form-control" id="<?= $p ?>Expires" name="expires_on" value="<?= $client !== null && $client->expiresAt > 0 ? date('Y-m-d', $client->expiresAt - 1) : '' ?>">
            <div class="form-hint">Leer: läuft nicht ab.</div>
        </div>
        <div class="col-12">
            <label class="form-label" for="<?= $p ?>Description">Beschreibung</label>
            <textarea class="form-control" id="<?= $p ?>Description" name="description" rows="2" maxlength="500"><?= $apiE($client->description ?? '') ?></textarea>
            <div class="form-hint">Wofür wird der Zugang gebraucht, wer ist Ansprechpartner?</div>
        </div>
        <?php $checks('Scopes', 'scopes', ApiScopes::READ, $client->scopes ?? [ApiScopes::CONTENT_READ]); ?>
        <?php if (!$isKey): ?>
            <?php $checks('Vorgemerkte Scopes', 'scopes', ApiScopes::RESERVED, $client->scopes ?? [], 'In dieser Version ohne Wirkung: Es gibt noch keine schreibenden Endpunkte. Feste Schlüssel dürfen nur lesen.'); ?>
        <?php endif; ?>
        <?php $checks('Inhaltstypen', 'types', $apiTypes, $client->types ?? [], 'Ohne Auswahl: alle, auch später angelegte.'); ?>
        <?php $checks('Sprachen', 'locales', $apiLocales, $client->locales ?? [], 'Ohne Auswahl: alle.'); ?>
        <div class="col-md-8">
            <label class="form-label" for="<?= $p ?>Ips">Erlaubte IP-Adressen oder Netze</label>
            <textarea class="form-control" id="<?= $p ?>Ips" name="allowed_ips" rows="2" placeholder="203.0.113.7, 2001:db8::/32"><?= $apiE(implode("\n", $client->allowedIps ?? [])) ?></textarea>
            <div class="form-hint">Leer: von überall.</div>
        </div>
        <div class="col-md-4">
            <label class="form-label" for="<?= $p ?>Rate">Anfragen je Minute</label>
            <input type="number" class="form-control" id="<?= $p ?>Rate" name="rate_limit" min="<?= ApiClientService::RATE_MIN ?>" max="<?= ApiClientService::RATE_MAX ?>" value="<?= $client->rateLimit ?? ApiClientService::RATE_DEFAULT ?>">
        </div>
        <?php if ($client !== null): ?>
            <div class="col-12"><label class="form-check">
                <input type="checkbox" class="form-check-input" name="is_active" value="1"<?= $client->status === ApiClient::ACTIVE ? ' checked' : '' ?>>
                <span class="form-check-label">Aktiv</span>
            </label></div>
        <?php endif; ?>
    </div>
    <?php
};
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="page-pretitle">System</div>
        <h1 class="page-title">API-Integrationen</h1>
    </div>
</div>

<div class="page-body admin-redesign-page">
    <div class="container-xl admin-redesign-shell">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <?php if (empty($apiData['can_sign'])): ?>
            <div class="alert alert-warning" role="status">In der <code>config.php</code> fehlt ein Schlüssel mit mindestens 32 Zeichen (<code>JWT_SECRET</code>, sonst <code>AUTH_KEY</code>). Ohne ihn lassen sich keine Tokens ausstellen; feste Schlüssel funktionieren.</div>
        <?php endif; ?>

        <div class="row g-4">
            <div class="col-xl-7">
                <?php if ($apiClients === []): ?>
                    <div class="card mb-4"><div class="card-body"><p class="text-secondary mb-0">Noch keine Integration. Lege die erste mit dem Formular „Neue Integration“ an.</p></div></div>
                <?php endif; ?>
                <?php foreach ($apiClients as $apiClient): ?>
                    <?php
                    $apiId = $apiClient->id;
                    [$apiStatus, $apiBadge] = match ($apiClient->blockedReason()) {
                        'revoked' => ['Widerrufen', 'bg-red-lt text-red'],
                        'expired' => ['Abgelaufen', 'bg-yellow-lt text-yellow'],
                        'paused' => ['Abgeschaltet', 'bg-secondary-lt'],
                        default => ['Aktiv', 'bg-green-lt text-green'],
                    };
                    $apiRevoked = $apiClient->status === ApiClient::REVOKED;
                    ?>
                    <div class="card mb-4">
                        <div class="card-header">
                            <h2 class="card-title"><?= $apiE($apiClient->name) ?></h2>
                            <div class="card-actions"><span class="badge <?= $apiBadge ?>"><?= $apiStatus ?></span></div>
                        </div>
                        <div class="card-body">
                            <?php if ($apiClient->description !== ''): ?><p class="text-secondary"><?= nl2br($apiE($apiClient->description)) ?></p><?php endif; ?>
                            <dl class="row mb-0">
                                <dt class="col-sm-4">Client-ID</dt><dd class="col-sm-8"><code><?= $apiE($apiClient->clientId) ?></code></dd>
                                <dt class="col-sm-4">Anmeldung</dt><dd class="col-sm-8"><?= $apiClient->kind === ApiClient::KIND_KEY ? 'fester Schlüssel, nur lesend' : 'Client-ID und Geheimnis, kurzlebige Tokens' ?></dd>
                                <dt class="col-sm-4">Scopes</dt><dd class="col-sm-8"><?php foreach ($apiClient->scopes as $apiScope): ?><code class="me-1"><?= $apiE($apiScope) ?></code><?php endforeach; ?></dd>
                                <dt class="col-sm-4">Gültig bis</dt><dd class="col-sm-8"><?= $apiClient->expiresAt > 0 ? date('d.m.Y', $apiClient->expiresAt - 1) : 'ohne Ablauf' ?></dd>
                                <dt class="col-sm-4">Letzter Zugriff</dt><dd class="col-sm-8"><?= $apiTime($apiClient->lastUsedAt) ?></dd>
                                <?php if ($apiClient->lastFailedAt > 0): ?>
                                    <dt class="col-sm-4">Letzte Ablehnung</dt><dd class="col-sm-8"><?= $apiTime($apiClient->lastFailedAt) ?>, <?= $apiE($apiFailures[$apiClient->lastFailure] ?? $apiClient->lastFailure) ?></dd>
                                <?php endif; ?>
                                <dt class="col-sm-4">Letzte 30 Tage</dt><dd class="col-sm-8"><?= number_format((int) ($apiUsage[$apiId]['requests'] ?? 0), 0, ',', '.') ?> Anfragen, <?= number_format((int) ($apiUsage[$apiId]['rejected'] ?? 0), 0, ',', '.') ?> abgelehnt</dd>
                                <dt class="col-sm-4">Angelegt</dt><dd class="col-sm-8"><?= $apiTime($apiClient->createdAt) ?><?= $apiClient->rotatedAt > 0 ? ', Geheimnis erneuert ' . $apiTime($apiClient->rotatedAt) : '' ?><?= $apiRevoked ? ', widerrufen ' . $apiTime($apiClient->revokedAt) : '' ?></dd>
                            </dl>
                            <?php if (!$apiRevoked): ?>
                                <details class="mt-3">
                                    <summary>Bearbeiten</summary>
                                    <form method="post" action="/admin/api-integrations" class="mt-3">
                                        <?= $apiHidden('update', $apiId) ?>
                                        <?php $apiFields($apiClient); ?>
                                        <button type="submit" class="btn btn-primary mt-3">Speichern</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                        </div>
                        <div class="card-footer d-flex flex-wrap gap-2">
                            <?php foreach ($apiRevoked
                                ? ['delete' => ['Löschen', 'btn-outline-danger', 'Diese Integration samt Nutzungszahlen löschen? Eine weitere Verwendung fällt danach nicht mehr auf.']]
                                : [
                                    'rotate' => ['Geheimnis erneuern', 'btn-outline-secondary', 'Neues Geheimnis erzeugen? Das alte gilt sofort nicht mehr.'],
                                    'revoke' => ['Widerrufen', 'btn-outline-danger', 'Diese Integration endgültig widerrufen? Sie lässt sich nicht wieder einschalten.'],
                                ] as $apiAction => [$apiLabel, $apiClass, $apiConfirm]): ?>
                                <form method="post" action="/admin/api-integrations" data-confirm-message="<?= $apiE($apiConfirm) ?>" data-confirm-title="<?= $apiE($apiLabel) ?>" data-confirm-text="<?= $apiE($apiLabel) ?>">
                                    <?= $apiHidden($apiAction, $apiId) ?>
                                    <button type="submit" class="btn btn-sm <?= $apiClass ?>"><?= $apiE($apiLabel) ?><span class="visually-hidden">: <?= $apiE($apiClient->name) ?></span></button>
                                </form>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="col-xl-5">
                <form method="post" action="/admin/api-integrations" class="card mb-4">
                    <?= $apiHidden('settings') ?>
                    <div class="card-header"><h2 class="card-title">Verwaltete API</h2></div>
                    <div class="card-body">
                        <label class="form-check form-switch mb-2">
                            <input type="checkbox" class="form-check-input" name="enabled" value="1"<?= $apiEnabled ? ' checked' : '' ?>>
                            <span class="form-check-label">API eingeschaltet</span>
                        </label>
                        <p class="text-secondary mb-0">Integrationen lesen damit veröffentlichte Inhalte, ohne Konto auf dieser Website. Entwürfe, geplante und interne Inhalte bleiben verborgen. Ausgeschaltet gibt es die Adressen nicht.</p>
                    </div>
                    <div class="card-footer"><button type="submit" class="btn btn-primary">Speichern</button></div>
                </form>

                <form method="post" action="/admin/api-integrations" class="card mb-4">
                    <?= $apiHidden('create') ?>
                    <div class="card-header"><h2 class="card-title">Neue Integration</h2></div>
                    <div class="card-body">
                        <fieldset class="mb-3">
                            <legend class="form-label">Anmeldung</legend>
                            <label class="form-check">
                                <input type="radio" class="form-check-input" name="kind" value="<?= ApiClient::KIND_CLIENT ?>" checked>
                                <span class="form-check-label">Client-ID und Geheimnis (empfohlen)</span>
                                <span class="form-check-description">Tauscht das Geheimnis gegen Tokens, die 15 Minuten gelten.</span>
                            </label>
                            <label class="form-check">
                                <input type="radio" class="form-check-input" name="kind" value="<?= ApiClient::KIND_KEY ?>">
                                <span class="form-check-label">Fester Schlüssel</span>
                                <span class="form-check-description">Für einfache Werkzeuge, die keine Tokens abholen können. Nur lesend.</span>
                            </label>
                        </fieldset>
                        <?php $apiFields(null); ?>
                    </div>
                    <div class="card-footer"><button type="submit" class="btn btn-primary">Anlegen</button></div>
                </form>

                <div class="card">
                    <div class="card-header"><h2 class="card-title">Für Entwickler</h2></div>
                    <div class="card-body small">
                        <p>Token holen: <code>POST <?= $apiE(ApiRegistry::TOKEN_PATH) ?></code> mit <code>grant_type=client_credentials</code>, <code>client_id</code> und <code>client_secret</code>. Danach bei jeder Anfrage <code>Authorization: Bearer …</code> senden.</p>
                        <p>Ein fester Schlüssel kommt ohne Umweg in dieselbe Kopfzeile. Zugangsdaten in der Adresse lehnt die API ab.</p>
                        <p class="mb-0">Beschreibung aller Endpunkte (OpenAPI): <?php if ($apiEnabled): ?><a href="<?= $apiE(ApiRegistry::OPENAPI_PATH) ?>"><?= $apiE(ApiRegistry::OPENAPI_PATH) ?></a><?php else: ?><code><?= $apiE(ApiRegistry::OPENAPI_PATH) ?></code>, sobald die API eingeschaltet ist<?php endif; ?></p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
