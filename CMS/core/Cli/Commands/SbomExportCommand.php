<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\Security\SbomService;

if (!defined('ABSPATH')) {
    exit;
}

/** `sbom:export` (4.4.3, V50-61): Stückliste der mitgelieferten Bibliotheken als CycloneDX 1.6 ausgeben. */
final class SbomExportCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Stückliste der mitgelieferten Bibliotheken (SBOM, CycloneDX 1.6) ausgeben';
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $document = SbomService::document();
        foreach (explode("\n", rtrim(SbomService::json())) as $line) {
            $output->line($line);
        }

        // Im Textmodus ist STDOUT genau die Datei (`sbom:export > sbom.json`).
        return RunResult::ok('', !$output->isJson() ? [] : ['file' => SbomService::fileName(), 'components' => count($document['components']), 'sbom' => $document]);
    }
}
