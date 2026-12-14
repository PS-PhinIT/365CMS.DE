<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\AdminToolbarService;

if (!defined('ABSPATH')) {
    exit;
}

/** `cache:clear` (4.3.0): Seiten-Cache und optimierte Assets wie in der Admin-Toolbar, ohne OPcache. */
final class CacheClearCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Cache leeren (Seiten, optimierte Assets; OPcache: cache:opcache-reset)';
    }

    public function options(): array
    {
        return ['scope' => ['value' => true, 'choices' => ['all', 'pages', 'assets'], 'description' => 'Bereich, Standard all']];
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $scope = $input->option('scope', 'all');
        $result = AdminToolbarService::getInstance()->clearCache($scope, 0);
        $data = ['scope' => $scope, 'details' => $result['details']];

        return !empty($result['success'])
            ? RunResult::ok('Cache geleert (' . $scope . ').', $data)
            : RunResult::failure(RunResult::ERROR, 'cache_clear_failed', 'Der Cache ließ sich nicht vollständig leeren.', $data);
    }
}
