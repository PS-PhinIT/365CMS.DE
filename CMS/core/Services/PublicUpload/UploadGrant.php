<?php
declare(strict_types=1);

namespace CMS\Services\PublicUpload;

if (!defined('ABSPATH')) {
    exit;
}

/** Erlaubnis von UploadAccess für genau diese Anfrage (4.5.2). Nie speichern: Jedes Teilstück fragt neu. */
final readonly class UploadGrant
{
    /**
     * @param string $mode `login`, `password`, `invitation` oder `open`
     * @param string $owner Eigentümer laufender Uploads (Konto oder zufällige Kennung des Gasts)
     */
    public function __construct(
        public string $mode,
        public UploadLimits $limits,
        public string $owner,
        public int $userId = 0,
        public int $invitationId = 0,
        public bool $captchaRequired = false,
    ) {
    }

    /** Zugang, unter dem ein Upload begonnen hat. Die Fortsetzung verlangt denselben. */
    public function key(): string
    {
        return $this->mode . ($this->invitationId > 0 ? ':' . $this->invitationId : '');
    }
}
