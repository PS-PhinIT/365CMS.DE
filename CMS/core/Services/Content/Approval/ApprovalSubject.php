<?php
/**
 * Was eine Freigabe prüft (4.5.1): ein eingereichter Inhalt, die Arbeitsfassung eines veröffentlichten oder eine Sprachfassung, die noch
 * nicht veröffentlicht ist. `waiting` sagt, ob sie gerade auf eine Prüfung wartet.
 *
 * @package CMSv2\Core\Services\Content\Approval
 */

declare(strict_types=1);

namespace CMS\Services\Content\Approval;

use CMS\Services\Content\Drafts\DraftKey;

if (!defined('ABSPATH')) {
    exit;
}

final readonly class ApprovalSubject
{
    public const CONTENT = 'content';
    public const DRAFT = 'draft';
    public const TRANSLATION = 'translation';

    /**
     * @param string $kind eine der Konstanten
     * @param string $type Typ aus ContentWorkflow
     * @param string $version aus {@see ApprovalFingerprint}
     * @param list<int> $editors Konten, die diesen Stand bearbeitet haben
     * @param string $publishAt Termin eines noch nicht veröffentlichten Inhalts
     * @param ReviewScope|null $scope Bereich der Prüfung (4.6.1); null ohne Bereichsregeln auf der Website
     */
    public function __construct(
        public string $kind,
        public string $type,
        public DraftKey $key,
        public string $version,
        public bool $waiting,
        public string $title,
        public int $authorId,
        public int $submittedBy,
        public string $submittedAt,
        public array $editors,
        public string $editUrl,
        public string $publishAt = '',
        public ?ReviewScope $scope = null,
    ) {
    }
}
