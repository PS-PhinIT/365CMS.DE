<?php
declare(strict_types=1);

namespace CMS\Services\Landing;

use CMS\Json;
use CMS\Logger;

if (!defined('ABSPATH')) {
    exit;
}

final class LandingFeatureService
{
    public function __construct(
        private readonly LandingRepository $repository,
        private readonly LandingSanitizer $sanitizer,
        private readonly LandingDefaultsProvider $defaults,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getFeatures(): array
    {
        try {
            $results = $this->repository->getSectionsByType('feature');
            $features = [];
            foreach ($results as $row) {
                $data = Json::decodeArray($row['data'] ?? null, []);
                $data = is_array($data) ? $data : [];
                $features[] = [
                    'id' => (int)($row['id'] ?? 0),
                    'icon' => $data['icon'] ?? '',
                    'title' => $data['title'] ?? '',
                    'description' => $data['description'] ?? '',
                    'sort_order' => (int)($row['sort_order'] ?? 0),
                ];
            }

            return $features;
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('landing')->warning('Landing feature list could not be loaded.', [
                'exception' => $e,
            ]);
            return $this->defaults->getDefaultFeatures();
        }
    }

    public function saveFeature(?int $id, array $data): int
    {
        $payload = [
            'icon' => $this->sanitizer->sanitizePlainText((string)($data['icon'] ?? ''), 16),
            'title' => $this->sanitizer->sanitizePlainText((string)($data['title'] ?? ''), 80),
            'description' => $this->sanitizer->normalizeHtml($data['description'] ?? ''),
        ];

        try {
            // Ohne Angabe ans Ende.
            $order = trim((string)($data['sort_order'] ?? ''));
            $sortOrder = max(1, min(999, $order !== '' ? (int)$order : $this->repository->nextCardOrder()));

            return $this->repository->saveFeature($id, $payload, $sortOrder);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('landing')->warning('Landing feature could not be saved.', [
                'feature_id' => $id,
                'exception' => $e,
            ]);
            return 0;
        }
    }

    public function deleteFeature(int $id): bool
    {
        return $this->repository->deleteFeature($id);
    }
}
