<?php

namespace AppBundle\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpKernel\KernelInterface;
use AppBundle\Service\PdoHelper;
use AppBundle\CSPro\Data\BreakoutScheduler;
use AppBundle\Service\BreakoutRunner;
use AppBundle\Service\BreakoutStatusService;
use AppBundle\Service\SyncActivityService;
use Psr\Log\LoggerInterface;

class SchedulerRunCommand extends Command {

    protected static $defaultName = 'csweb:scheduler-run';
    use LockableTrait;

    public function __construct(private PdoHelper $pdo, private KernelInterface $kernel, private LoggerInterface $logger, private BreakoutStatusService $breakoutStatus, private BreakoutRunner $runner, private SyncActivityService $syncActivity) {
        parent::__construct();
    }

    protected function configure() {
        $this->setDescription('Run due breakout schedules (designed to be called every minute via crontab)');
        // Community layer: "Run now" runs one schedule through this command, so
        // the exit code and log file are recorded when the breakout ends
        // instead of staying at -1 (in progress) forever.
        $this->addOption('id', null, InputOption::VALUE_REQUIRED, 'Run this schedule now, even if it is not due');
        $this->addOption('log-file', null, InputOption::VALUE_REQUIRED, 'Log file name to write under var/logs/breakout (with --id)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $io = new SymfonyStyle($input, $output);

        $onlyId = $input->getOption('id') !== null ? (int) $input->getOption('id') : null;
        $forcedLog = $input->getOption('log-file');
        if ($forcedLog !== null && !preg_match('/^[A-Za-z0-9_.-]{1,128}\.log$/', (string) $forcedLog)) {
            $io->error('Invalid --log-file name.');
            return Command::FAILURE;
        }

        // A manual run takes its own lock so it neither waits for nor blocks
        // the every-minute cron pass.
        if (!$this->lock($onlyId !== null ? 'csweb-scheduler-run-' . $onlyId : null)) {
            $io->warning('The scheduler is already running in another process.');
            return Command::SUCCESS;
        }

        $scheduler = new BreakoutScheduler($this->pdo, $this->logger);
        if ($onlyId !== null) {
            $one = $scheduler->getScheduleById($onlyId);
            $dueSchedules = $one ? [$one] : [];
        } else {
            $dueSchedules = $scheduler->getDueSchedules();
        }

        if (empty($dueSchedules)) {
            $io->text('No schedules due.');
            $this->release();
            $this->runner->purgeLogs();
            $this->refreshStaleCounters($onlyId);
            $this->refreshSyncActivity($onlyId);
            return Command::SUCCESS;
        }

        // A schedule run on demand (dashboard Run button) counts as manual.
        $source = $onlyId !== null ? 'manual' : 'schedule';

        foreach ($dueSchedules as $schedule) {
            $dictName = $schedule['name'];
            $io->text("Running breakout for dictionary: $dictName");
            $this->logger->info("Scheduler: running breakout for $dictName");

            // Runs, records the run in the history, keeps a log file only when
            // useful, refreshes the Breakout Health counters.
            $r = $this->runner->run($dictName, $source, $forcedLog !== null ? (string) $forcedLog : null);

            $scheduler->markRun((int) $schedule['id'], $r['exit_code'], (string) ($r['log_file'] ?? ''));

            if ($r['status'] === 'failed') {
                $io->error("Breakout failed for $dictName (exit code: {$r['exit_code']}): {$r['summary']}");
            } else {
                $io->success("Breakout completed for $dictName: {$r['summary']}");
            }
        }

        $this->release();
        $this->refreshStaleCounters($onlyId);
        $this->refreshSyncActivity($onlyId);
        return Command::SUCCESS;
    }

    /**
     * Community layer: keeps the Sync Activity page up to date (indexes on
     * the sync history, then the synchronizations added since the last pass),
     * so the page itself has little or nothing left to read.
     */
    private function refreshSyncActivity(?int $onlyId): void {
        if ($onlyId !== null) {
            return;
        }
        try {
            $this->syncActivity->ensureHistoryIndexes(false);
            $this->syncActivity->refresh(20.0);
        } catch (\Throwable $e) {
            $this->logger->warning('Sync activity refresh failed: ' . $e->getMessage());
        }
    }

    /**
     * Keep the Breakout Health counters fresh on installs whose cron only
     * calls this command (shared hosting): recount when they are old. The
     * Docker image also runs csweb:breakout-metrics, so this is usually a no-op.
     */
    private function refreshStaleCounters(?int $onlyId): void {
        if ($onlyId !== null) {
            return;
        }
        try {
            if ($this->breakoutStatus->metricsInfo()['stale']) {
                $this->breakoutStatus->refreshMetrics();
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Scheduler: breakout counters not refreshed: ' . $e->getMessage());
        }
    }
}
