<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\Security\LoginLockoutService;

if (!defined('ABSPATH')) {
    exit;
}

/** `user:unlock` (4.3.0): Anmelde- und MFA-Sperren eines Kontos aufheben (`LoginLockoutService::clear()`). */
final class UserUnlockCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Anmeldesperre eines Kontos aufheben';
    }

    public function options(): array
    {
        return UserLookup::OPTION;
    }

    public function writes(): bool
    {
        return true;
    }

    public function auditCategory(): string
    {
        return 'security';
    }

    public function auditMetadata(RunResult $result): array
    {
        return UserLookup::auditMetadata($result);
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $user = UserLookup::fromInput($input);
        if ($user === null) {
            return RunResult::failure(RunResult::ERROR, 'user_not_found', 'Kein Konto zu --user gefunden.');
        }
        $removed = LoginLockoutService::clear((int) $user->id, (string) $user->username, (string) $user->email);

        return RunResult::ok(
            $removed > 0 ? 'Anmeldesperre für „' . (string) $user->username . '“ aufgehoben.' : 'Für „' . (string) $user->username . '“ bestand keine Anmeldesperre.',
            UserLookup::describe($user) + ['removed_attempts' => $removed]
        );
    }
}
