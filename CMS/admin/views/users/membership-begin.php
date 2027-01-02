<?php
declare(strict_types=1);

/**
 * Karte „Beginn der Mitgliedschaft“ am Benutzerkonto (4.6.2). Ohne JavaScript bedienbar; geprüft wird in UsersModule::changeMembershipBegin().
 *
 * @var array<string, mixed> $data
 * @var string $csrfToken
 * @var int $userId
 * @var string $usersAdminPath
 */

use CMS\Services\Access\AccessSchedule;
use CMS\Services\Access\MembershipTerm;

if (!defined('ABSPATH')) {
    exit;
}

$mbE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$mbBegins = $data['membershipBegins'];
// Nach einer Ablehnung bleiben die Eingaben stehen, auch ohne JavaScript.
$mbSent = [];
foreach (is_array($rejectedInput ?? null) ? $rejectedInput : [] as $mbField) {
    $mbSent[(string) ($mbField[0] ?? '')] = (string) ($mbField[1] ?? '');
}
?>
<div class="card mt-3" id="membership-begin">
    <div class="card-header"><h2 class="card-title">Beginn der Mitgliedschaft</h2></div>
    <div class="card-body pb-0"><p class="text-secondary">Er zählt für Inhalte, die erst ab einem bestimmten Tag frei sind. Laufzeit und Preis hängen nicht daran.</p></div>
    <div class="table-responsive">
        <table class="table card-table table-vcenter">
            <thead>
                <tr><th scope="col">Mitgliedschaft</th><th scope="col">Beginn</th><th scope="col">Tag</th></tr>
            </thead>
            <tbody>
                <?php foreach ($mbBegins as $mbBegin): ?>
                    <tr>
                        <td>
                            <?= $mbE($mbBegin['label']) ?>
                            <?php if ($mbBegin['state'] === MembershipTerm::PAUSED): ?>
                                <span class="badge bg-secondary-lt ms-1">Pausiert<?= $mbBegin['paused_at'] !== '' ? ' seit ' . $mbE(AccessSchedule::date($mbBegin['paused_at'])) : '' ?></span>
                            <?php elseif ($mbBegin['state'] === MembershipTerm::TRIAL): ?>
                                <span class="badge bg-secondary-lt ms-1">Testphase</span>
                            <?php endif; ?>
                        </td>
                        <td><?= $mbBegin['since'] !== '' ? $mbE(AccessSchedule::date($mbBegin['since'])) : 'unbekannt' ?></td>
                        <td><?= $mbBegin['day'] !== null ? (int) $mbBegin['day'] : '–' ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php foreach ($mbBegins as $mbBegin): ?>
        <?php if ((int) $mbBegin['subscription_id'] < 1) { continue; } ?>
        <?php $mbId = (int) $mbBegin['subscription_id']; ?>
        <form method="post" action="<?= $mbE($usersAdminPath) ?>?action=edit&amp;id=<?= $userId ?>" class="card-body border-top" data-membership-begin>
            <input type="hidden" name="csrf_token" value="<?= $mbE($csrfToken) ?>">
            <input type="hidden" name="action" value="change_begin">
            <input type="hidden" name="id" value="<?= $userId ?>">
            <input type="hidden" name="subscription_id" value="<?= $mbId ?>">
            <input type="hidden" name="begin_expected[<?= $mbId ?>]" value="<?= $mbE($mbBegin['since']) ?>">
            <fieldset>
                <legend class="h4"><?= $mbE($mbBegin['label']) ?>: Beginn ändern</legend>
                <div class="row g-3">
                    <div class="col-sm-4 col-xl-3">
                        <label class="form-label required" for="beginDate<?= $mbId ?>">Neuer Beginn</label>
                        <input type="date" class="form-control" id="beginDate<?= $mbId ?>" name="begin_date[<?= $mbId ?>]" required max="<?= $mbE($mbBegin['paused_at'] !== '' ? $mbBegin['paused_at'] : date('Y-m-d')) ?>" value="<?= $mbE($mbSent["begin_date[{$mbId}]"] ?? $mbBegin['since']) ?>">
                    </div>
                    <div class="col-sm-8 col-xl-9">
                        <label class="form-label required" for="beginReason<?= $mbId ?>">Begründung</label>
                        <textarea class="form-control" id="beginReason<?= $mbId ?>" name="begin_reason[<?= $mbId ?>]" rows="2" required minlength="<?= UsersModule::BEGIN_REASON_MIN ?>" maxlength="<?= UsersModule::BEGIN_REASON_MAX ?>" aria-describedby="beginReasonHint<?= $mbId ?>"><?= $mbE($mbSent["begin_reason[{$mbId}]"] ?? '') ?></textarea>
                        <div class="form-hint" id="beginReasonHint<?= $mbId ?>">Steht im Audit-Log.</div>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary mt-3">Beginn ändern</button>
            </fieldset>
        </form>
    <?php endforeach; ?>
    <?php if (array_any($mbBegins, static fn (array $begin): bool => $begin['subscription_id'] < 1)): ?>
        <div class="card-footer text-secondary small">Bei Gruppen zählt der Beitritt, bei Paketen über eine Gruppe der spätere Zeitpunkt aus Beitritt und Zuordnung, sonst die Registrierung. Diese Daten lassen sich hier nicht ändern.</div>
    <?php endif; ?>
</div>
