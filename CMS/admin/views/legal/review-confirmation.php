<?php
declare(strict_types=1);
if (!defined('ABSPATH')) exit;

/**
 * Pflicht-Haken „Rechtstexte geprüft“ vor jedem Speichern oder Veröffentlichen von Rechtstexten (Legal Sites).
 * Nie vorbelegt; die Prüfung erfolgt serverseitig (`LegalSitesModule::REVIEW_FIELD`).
 *
 * @var string $reviewId eindeutige ID des Kontrollkästchens
 * @var string $reviewHint optional abweichender Hilfetext
 */

$reviewId = (string) ($reviewId ?? 'legal-reviewed');
$reviewHint = trim((string) ($reviewHint ?? '')) !== ''
    ? (string) $reviewHint
    : 'Ich habe die Texte inhaltlich geprüft und an mein Angebot angepasst.';
$reviewEsc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<div class="legal-review-confirmation border rounded p-2 bg-white" data-legal-review>
    <label class="form-check mb-0" for="<?php echo $reviewEsc($reviewId); ?>">
        <input type="checkbox" class="form-check-input" id="<?php echo $reviewEsc($reviewId); ?>" name="legal_reviewed" value="1" aria-describedby="<?php echo $reviewEsc($reviewId); ?>-hint" data-legal-review-checkbox>
        <span class="form-check-label fw-semibold">Rechtstexte geprüft</span>
    </label>
    <div class="form-hint small ms-4" id="<?php echo $reviewEsc($reviewId); ?>-hint"><?php echo $reviewEsc($reviewHint); ?></div>
</div>
