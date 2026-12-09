<?php

namespace AppBundle\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the breakout of one dictionary and records it: the single path used by
 * the scheduler, the dashboard's Run button and the breakout webhook, so every
 * run lands in the same history with the same log rules.
 */
class BreakoutRunner {

    public const SOURCES = ['schedule', 'manual', 'api'];

    public function __construct(
        private KernelInterface $kernel,
        private BreakoutRunHistory $history,
        private BreakoutStatusService $status,
        private LoggerInterface $logger
    ) {
    }

    /** Apply the log retention (at most once an hour). */
    public function purgeLogs(bool $force = false): ?array {
        try {
            return $this->history->purge($this->logDir(), $this->kernel->getProjectDir() . '/var/cache', $force);
        } catch (\Throwable $e) {
            $this->logger->warning('Breakout logs retention failed: ' . $e->getMessage());
            return null;
        }
    }

    public function logDir(): string {
        return $this->kernel->getProjectDir() . '/var/logs/breakout';
    }

    /**
     * @return array{dictionary:string, source:string, status:string, exit_code:int, duration_ms:int,
     *               cases_processed:?int, summary:string, log_file:?string, repeat_count:int,
     *               stdout:string, stderr:string}
     */
    public function run(string $dictionary, string $source, ?string $logFileName = null): array {
        if (!in_array($source, self::SOURCES, true)) {
            $source = 'manual';
        }
        $startedAt = time();
        $stamp = date('Y-m-d_H-i-s', $startedAt);
        $logFileName ??= $dictionary . '_' . ($source === 'schedule' ? '' : $source . '_') . $stamp . '.log';

        $before = null;
        try {
            $before = $this->status->storedProcessedCases($dictionary);
        } catch (\Throwable $e) {
        }

        $cmd = [
            (new PhpExecutableFinder())->find(),
            realpath($this->kernel->getProjectDir() . '/bin/console'),
            'csweb:process-cases-by-dict',
            $dictionary,
            '--env=' . $this->kernel->getEnvironment(),
        ];
        $t0 = microtime(true);
        // Wide terminal: the console must not wrap the error message box,
        // whose text becomes the run summary.
        $process = new Process($cmd, null, ['COLUMNS' => '1000']);
        $process->setTimeout(3600);
        $process->run();
        $durationMs = (int) round((microtime(true) - $t0) * 1000);
        $exitCode = (int) $process->getExitCode();
        $stdout = $process->getOutput();
        $stderr = $process->getErrorOutput();

        // Fresh counters for Breakout Health, and the number of cases this run wrote.
        $cases = null;
        try {
            $this->status->refreshMetrics([$dictionary]);
            $after = $this->status->storedProcessedCases($dictionary);
            if ($after !== null) {
                $cases = ($before !== null && $after >= $before) ? $after - $before : $after;
            }
        } catch (\Throwable $e) {
            $this->logger->warning("Breakout counters not refreshed for $dictionary: " . $e->getMessage());
        }

        $logContent = "Command: " . implode(' ', $cmd) . "\n"
            . "Source: $source\n"
            . "Started: $stamp\n"
            . "Duration: " . round($durationMs / 1000, 1) . " s\n"
            . "Exit code: $exitCode\n\n"
            . "--- STDOUT ---\n" . $stdout . "\n"
            . "--- STDERR ---\n" . $stderr . "\n";

        $row = $this->history->record(
            $dictionary, $source, $startedAt, $durationMs, $exitCode,
            $stdout, $stderr, $cases, $this->logDir(), $logFileName, $logContent
        );

        $this->purgeLogs();

        return [
            'dictionary'      => $dictionary,
            'source'          => $source,
            'status'          => $row['status'],
            'exit_code'       => $exitCode,
            'duration_ms'     => $durationMs,
            'cases_processed' => $row['cases_processed'],
            'summary'         => $row['summary'],
            'log_file'        => $row['log_file'],
            'repeat_count'    => $row['repeat_count'],
            'stdout'          => $stdout,
            'stderr'          => $stderr,
        ];
    }
}
