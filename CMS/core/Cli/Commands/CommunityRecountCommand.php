<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\UsageException;
use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;
use CMS\Ops\RunResult;
use CMS\Services\AdminNoticeService;
use CMS\Services\Community\Service\CounterRecount;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `community:recount` (4.3.0, W4.6): Antworten-, Beitrags- und Reaktionszähler der Community aus den Inhalten neu berechnen
 * (`CounterRecount`), unter der Sperre `community-recount` und neben dem laufenden Betrieb. `--dry-run` zeigt nur die Abweichungen,
 * `--forum` beschränkt den Lauf auf ein Forum (ohne Unterforen) und die Mitglieder mit Inhalten darin. Ein vollständiger schreibender
 * Lauf beendet den Hinweis „Community-Zähler neu berechnen“ und leert den Cache der Systemhinweise (Audit 4.3 F7-8).
 */
final class CommunityRecountCommand extends AbstractCommand
{
    /** @var \Closure(): CounterRecount|null */
    private ?\Closure $factory;

    /** @param \Closure(): CounterRecount|null $factory nur für Tests */
    public function __construct(?\Closure $factory = null)
    {
        $this->factory = $factory;
    }

    public function description(): string
    {
        return 'Community-Zähler (Antworten, Beiträge, Reaktionen) neu berechnen';
    }

    public function options(): array
    {
        return [
            'forum' => ['value' => true, 'description' => 'nur dieses Forum (ID, ohne Unterforen)'],
            'dry-run' => ['description' => 'nur Abweichungen zeigen, nichts ändern'],
        ];
    }

    public function writes(): bool
    {
        return true;
    }

    public function auditMetadata(RunResult $result): array
    {
        $data = $result->data;
        $meta = [];
        if (isset($data['changed']) && is_array($data['changed'])) {
            foreach ($data['changed'] as $kind => $count) {
                $meta['changed_' . $kind] = (int) $count;
            }
        }
        if (isset($data['forum']) && is_int($data['forum'])) {
            $meta['forum'] = $data['forum'];
        }

        return $meta;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $forum = $input->option('forum');
        if ($forum !== null && preg_match('/^[1-9][0-9]{0,9}\z/', $forum) !== 1) {
            throw new UsageException('invalid_value', '--forum erwartet die ID eines Forums (positive Zahl).');
        }
        $dryRun = $input->flag('dry-run');
        $service = $this->factory !== null ? ($this->factory)() : new CounterRecount();
        try {
            $report = $service->run($forum === null ? null : (int) $forum, $dryRun);
        } catch (\InvalidArgumentException $e) {
            throw new UsageException('invalid_value', 'Forum ' . (int) $forum . ' gibt es nicht (--forum).');
        } catch (JobLockException $e) {
            // Audit 4.3 OPS-01 (4.3.3): Sperrdatei nicht anlegbar ist Exit 1 lock_unavailable mit Ursache, nicht `exception`.
            return RunResult::failure(RunResult::ERROR, JobLockException::CODE, 'Die Sperrdatei für die Neuberechnung konnte nicht angelegt werden. ' . $e->advice());
        }
        if ($report === null) {
            return RunResult::failure(RunResult::BUSY, 'lock_active', JobLock::busyMessage(CounterRecount::LOCK, 'Die Neuberechnung der Community-Zähler'));
        }

        // Audit 4.3 F7-8: Der Systemhinweis liegt bis zu fünf Minuten im Cache; nach dem vollständigen Lauf sofort verwerfen.
        if (!$dryRun && $forum === null) {
            try {
                AdminNoticeService::getInstance()->clearCache();
            } catch (\Throwable) {
            }
        }

        $changed = array_sum($report['changed']);
        $scope = $report['checked']['topics'] . ' Themen, ' . $report['checked']['forums'] . ' Foren und ' . $report['checked']['members'] . ' Mitglieder';
        $what = sprintf('%d Themen, %d Beiträge, %d Foren und %d Mitglieder', $report['changed']['topics'], $report['changed']['posts'], $report['changed']['forums'], $report['changed']['members']);
        if ($dryRun) {
            $message = $changed === 0 ? 'Trockenlauf: ' . $scope . ' geprüft, alle Zähler stimmen.' : 'Trockenlauf: Abweichungen bei ' . $what . '; nichts geändert.';
        } else {
            $message = $changed === 0 ? $scope . ' geprüft, alle Zähler stimmten.' : 'Korrigiert: ' . $what . ' (' . $scope . ' geprüft).';
        }

        return RunResult::ok($message, $report);
    }
}
