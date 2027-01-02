<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Seitenleiste der Admin-Listen (Audit 4.3.6, PERF-03): Bereich, Seitengröße und Seitenwechsel über die Adresse
 * (serverseitig, ohne JavaScript).
 *
 * Erwartet:
 *   $listPagination        array{page:int,pages:int,per_page:int,total:int} aus CMS\Http\ListPagination::resolve()
 *   $listPaginationUrl     Pfad der Liste, z. B. '/admin/posts'
 *   $listPaginationQuery   aktuelle Filter (ohne page), z. B. ['status' => 'draft']
 *   $listPaginationSizes   wählbare Seitengrößen (leer = keine Auswahl)
 *   $listPaginationLabel   Bezeichnung der Einträge für den Bereichstext, z. B. 'Beiträge'
 *   $listPaginationParam   optional: Name des Seitenparameters für eine zweite Liste auf derselben Seite (Standard `page`)
 *   $listPaginationAnchor  optional: Sprungziel der Liste ohne `#`
 *   $listPaginationDefaultSize  optional: Seitengröße ohne Angabe in der Adresse (Standard: die erste)
 * Die optionalen Angaben gelten nur für diesen Aufruf.
 */

$lpData = is_array($listPagination ?? null) ? $listPagination : [];
$lpPage = max(1, (int) ($lpData['page'] ?? 1));
$lpPages = max(1, (int) ($lpData['pages'] ?? 1));
$lpPerPage = max(1, (int) ($lpData['per_page'] ?? 50));
$lpTotal = max(0, (int) ($lpData['total'] ?? 0));
$lpBase = (string) ($listPaginationUrl ?? '');
$lpQuery = is_array($listPaginationQuery ?? null) ? $listPaginationQuery : [];
// Neben einer Ansicht (`view`, 4.5.4) heißt ein leerer Wert „ohne diesen Filter“ und bleibt stehen.
$lpQuery = array_filter($lpQuery, static fn (mixed $value): bool => isset($lpQuery['view']) || ($value !== '' && $value !== null && $value !== 0 && $value !== '0' && $value !== false));
$lpSizes = is_array($listPaginationSizes ?? null) ? array_values(array_map('intval', $listPaginationSizes)) : [];
$lpLabel = (string) ($listPaginationLabel ?? 'Einträge');
$lpDefaultSize = is_int($listPaginationDefaultSize ?? null) ? $listPaginationDefaultSize : ($lpSizes[0] ?? $lpPerPage);
$lpParam = is_string($listPaginationParam ?? null) && $listPaginationParam !== '' ? $listPaginationParam : 'page';
$lpAnchor = is_string($listPaginationAnchor ?? null) && $listPaginationAnchor !== '' ? '#' . $listPaginationAnchor : '';
unset($listPaginationParam, $listPaginationAnchor, $listPaginationDefaultSize);
$lpUrl = static function (int $page, ?int $perPage = null) use ($lpBase, $lpQuery, $lpPerPage, $lpDefaultSize, $lpParam, $lpAnchor): string {
    $query = $lpQuery;
    $size = $perPage ?? $lpPerPage;
    if ($size !== $lpDefaultSize) {
        $query['per_page'] = $size;
    }
    if ($page > 1) {
        $query[$lpParam] = $page;
    }

    return $lpBase . ($query !== [] ? '?' . http_build_query($query) : '') . $lpAnchor;
};
$lpFrom = $lpTotal === 0 ? 0 : ($lpPage - 1) * $lpPerPage + 1;
$lpTo = min($lpTotal, $lpPage * $lpPerPage);
$lpE = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<div class="card-footer d-flex flex-wrap align-items-center gap-2 content-listing-pagination" data-list-pagination data-page="<?php echo $lpPage; ?>" data-pages="<?php echo $lpPages; ?>" data-total="<?php echo $lpTotal; ?>">
<div class="text-secondary small"><?php echo $lpE(sprintf('%s–%s von %s %s', number_format($lpFrom, 0, ',', '.'), number_format($lpTo, 0, ',', '.'), number_format($lpTotal, 0, ',', '.'), $lpLabel)); ?> · <?php echo $lpE(sprintf('Seite %d von %d', $lpPage, $lpPages)); ?></div>
<?php if (count($lpSizes) > 1): ?>
<div class="small text-secondary d-flex align-items-center gap-1 ms-md-3">Pro Seite:
<?php foreach ($lpSizes as $lpSize): ?>
<?php if ($lpSize === $lpPerPage): ?><span class="fw-semibold text-body" aria-current="true"><?php echo $lpSize; ?></span><?php else: ?><a href="<?php echo $lpE($lpUrl(1, $lpSize)); ?>"><?php echo $lpSize; ?></a><?php endif; ?>
<?php endforeach; ?>
</div>
<?php endif; ?>
<?php if ($lpPages > 1): ?>
<nav class="ms-auto" aria-label="Seitennavigation"><ul class="pagination m-0">
<li class="page-item<?php echo $lpPage <= 1 ? ' disabled' : ''; ?>"><a class="page-link" rel="prev" href="<?php echo $lpE($lpUrl(max(1, $lpPage - 1))); ?>"<?php echo $lpPage <= 1 ? ' aria-disabled="true" tabindex="-1"' : ''; ?>>Zurück</a></li>
<?php foreach (\CMS\Http\ListPagination::window($lpPage, $lpPages) as $lpNumber): ?>
<?php if ($lpNumber === null): ?><li class="page-item disabled"><span class="page-link">…</span></li>
<?php elseif ($lpNumber === $lpPage): ?><li class="page-item active" aria-current="page"><span class="page-link"><?php echo $lpNumber; ?></span></li>
<?php else: ?><li class="page-item"><a class="page-link" href="<?php echo $lpE($lpUrl($lpNumber)); ?>"><?php echo $lpNumber; ?></a></li>
<?php endif; ?>
<?php endforeach; ?>
<li class="page-item<?php echo $lpPage >= $lpPages ? ' disabled' : ''; ?>"><a class="page-link" rel="next" href="<?php echo $lpE($lpUrl(min($lpPages, $lpPage + 1))); ?>"<?php echo $lpPage >= $lpPages ? ' aria-disabled="true" tabindex="-1"' : ''; ?>>Weiter</a></li>
</ul></nav>
<?php endif; ?>
</div>
