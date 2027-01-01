<?php
declare(strict_types=1);

namespace CMS\Services\PublicUpload;

if (!defined('ABSPATH')) {
    exit;
}

/** Grenzen einer Einsendung (4.5.2), Größen in Byte. */
final readonly class UploadLimits
{
    public int $fileBytes;

    public function __construct(int $fileBytes, public int $files, public int $submissionBytes, public int $perHour)
    {
        // Eine Datei kann nie größer sein als die ganze Einsendung.
        $this->fileBytes = min($fileBytes, $submissionBytes);
    }
}
