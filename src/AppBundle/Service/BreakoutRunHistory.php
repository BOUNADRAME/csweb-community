<?php

namespace AppBundle\Service;

use PDO;
use Psr\Log\LoggerInterface;

/**
 * History of breakout runs, one row per run that matters.
 *
 * Every breakout (scheduled, manual or webhook) is recorded here with its
 * outcome, the number of cases it wrote and a one-line summary or error.
 * Consecutive runs with nothing to process, or failing with the same error,
 * are folded into one row with a repeat count instead of one row each, and a
 * log file is kept only for runs that processed cases or failed: a
 * dictionary checked every 15 minutes no longer leaves ~100 files a day.
 *
 * Retention (BREAKOUT_LOG_RETENTION_DAYS, default 30): log files of
 * successful runs are kept that many days, those of failed runs three times
 * longer, and history rows six times longer.
 *
 * The table is created on first use; if it cannot be, runs still happen and
 * their logs are still written, only the history is missing.
 */
class BreakoutRunHistory {

    public const TABLE = 'cspro_breakout_runs';

    public const STATUS_OK     = 'ok';      // processed cases
    public const STATUS_IDLE   = 'idle';    // nothing to process
    public const STATUS_FAILED = 'failed';  // non-zero exit code or errors in the output

    public const DEFAULT_RETENTION_DAYS = 30;

    private static bool $tableReady = false;

    public function __construct(private PdoHelper $pdo, private LoggerInterface $logger) {
    }

    public function ensureTable(): bool {
        if (self::$tableReady) {
            return true;
        }
        try {
            $this->pdo->exec("
                CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                  `id`              bigint unsigned NOT NULL AUTO_INCREMENT,
                  `dictionary_name` varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL,
                  `source`          varchar(16)  COLLATE utf8mb4_unicode_ci NOT NULL,
                  `status`          varchar(16)  COLLATE utf8mb4_unicode_ci NOT NULL,
                  `started_at`      int unsigned NOT NULL,
                  `ended_at`        int unsigned NOT NULL,
                  `duration_ms`     int unsigned NOT NULL DEFAULT 0,
                  `exit_code`       int NOT NULL DEFAULT 0,
                  `cases_processed` int unsigned NULL DEFAULT NULL,
                  `repeat_count`    int unsigned NOT NULL DEFAULT 1,
                  `summary`         varchar(1000) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
                  `log_file`        varchar(255) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
                  PRIMARY KEY (`id`),
                  KEY `dict_time` (`dictionary_name`, `ended_at`),
                  KEY `ended_at` (`ended_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            self::$tableReady = true;
        } catch (\Throwable $e) {
            $this->logger->warning('Breakout run history unavailable: ' . $e->getMessage());
        }
        return self::$tableReady;
    }

    public static function retentionDays(): int {
        $days = (int) (getenv('BREAKOUT_LOG_RETENTION_DAYS') ?: ($_ENV['BREAKOUT_LOG_RETENTION_DAYS'] ?? 0));
        return $days > 0 ? $days : self::DEFAULT_RETENTION_DAYS;
    }

    /**
     * Read the outcome of a breakout from its exit code and output.
     *
     * @return array{status:string, summary:string, jobs:?int}
     */
    public static function analyse(int $exitCode, string $stdout, string $stderr): array {
        $error = self::extractError($stderr);
        $jobs = null;
        if (preg_match('/Summary: \S+ - (\d+) job\(s\) processed/', $stdout, $m)) {
            $jobs = (int) $m[1];
        }
        $idle = (bool) preg_match('/already up to date, nothing to process/', $stdout);

        if ($exitCode !== 0 || $error !== null) {
            $summary = $error ?? ('Breakout exited with code ' . $exitCode . '.');
            return ['status' => self::STATUS_FAILED, 'summary' => $summary, 'jobs' => $jobs];
        }
        if ($idle || $jobs === 0) {
            return ['status' => self::STATUS_IDLE, 'summary' => 'Up to date, nothing to process.', 'jobs' => 0];
        }
        return ['status' => self::STATUS_OK, 'summary' => '', 'jobs' => $jobs];
    }

    /**
     * The readable error of a failed run: the message of the outermost
     * exception printed by the console ("In File.php line N:" block), or the
     * first "ERROR [app] ..." log line.
     */
    public static function extractError(string $stderr): ?string {
        if (trim($stderr) === '') {
            return null;
        }
        $lines = preg_split('/\R/', $stderr);
        foreach ($lines as $i => $line) {
            if (preg_match('/^In \S+ line \d+:\s*$/', trim($line))) {
                $parts = [];
                for ($j = $i + 1; $j < count($lines); $j++) {
                    $t = trim($lines[$j]);
                    if ($t === '' && $parts) {
                        break;
                    }
                    if ($t !== '' && !preg_match('/^\[[^\]]+\]$/', $t)) {
                        $parts[] = $t;
                    }
                }
                if ($parts) {
                    return self::clip(preg_replace('/\s+/', ' ', implode(' ', $parts)));
                }
            }
        }
        foreach ($lines as $line) {
            if (preg_match('/\bERROR\s+\[[^\]]+\]\s+(.*?)(?:\s+\["context"|\s*$)/', $line, $m)) {
                return self::clip(trim($m[1]));
            }
        }
        return null;
    }

    private static function clip(string $s): string {
        return mb_strlen($s) > 1000 ? mb_substr($s, 0, 997) . '…' : $s;
    }

    /**
     * Record a run. Writes $logContent to $logDir/$logFileName only when the
     * run processed cases or failed. Folds the run into the previous row of
     * the dictionary when both are idle, or both failed with the same error.
     *
     * @return array<string,mixed> the stored row
     */
    public function record(
        string $dictionary,
        string $source,
        int $startedAt,
        int $durationMs,
        int $exitCode,
        string $stdout,
        string $stderr,
        ?int $casesProcessed,
        string $logDir,
        string $logFileName,
        string $logContent
    ): array {
        $a = self::analyse($exitCode, $stdout, $stderr);
        $status = $a['status'];
        $summary = $a['summary'];
        if ($status === self::STATUS_OK) {
            $summary = $casesProcessed !== null
                ? $casesProcessed . ' case' . ($casesProcessed === 1 ? '' : 's') . ' written to the breakout database.'
                : ($a['jobs'] !== null ? $a['jobs'] . ' job(s) processed.' : 'Completed.');
        }
        if ($status === self::STATUS_IDLE) {
            $casesProcessed = 0;
        }

        $keepLog = $status !== self::STATUS_IDLE;
        $logFile = null;
        if ($keepLog) {
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0755, true);
            }
            if (@file_put_contents($logDir . '/' . $logFileName, $logContent) !== false) {
                $logFile = $logFileName;
            }
        }

        $row = [
            'dictionary_name' => $dictionary,
            'source'          => $source,
            'status'          => $status,
            'started_at'      => $startedAt,
            'ended_at'        => $startedAt + intdiv($durationMs, 1000),
            'duration_ms'     => $durationMs,
            'exit_code'       => $exitCode,
            'cases_processed' => $casesProcessed,
            'repeat_count'    => 1,
            'summary'         => $summary,
            'log_file'        => $logFile,
        ];
        if (!$this->ensureTable()) {
            return $row;
        }

        try {
            $prev = $this->pdo->fetchOne(
                'SELECT * FROM `' . self::TABLE . '` WHERE dictionary_name = :d ORDER BY id DESC LIMIT 1',
                ['d' => $dictionary]
            );
            $fold = $prev
                && $status !== self::STATUS_OK
                && $prev['status'] === $status
                && $prev['summary'] === $summary;
            if ($fold) {
                // Keep only the latest log of a repeated failure.
                $newLog = $logFile ?? $prev['log_file'];
                if ($logFile !== null && !empty($prev['log_file']) && $prev['log_file'] !== $logFile) {
                    @unlink($logDir . '/' . basename($prev['log_file']));
                }
                $this->pdo->perform(
                    'UPDATE `' . self::TABLE . '` SET ended_at = :e, duration_ms = :ms, exit_code = :x, source = :s,'
                    . ' repeat_count = repeat_count + 1, log_file = :l WHERE id = :id',
                    ['e' => $row['ended_at'], 'ms' => $durationMs, 'x' => $exitCode, 's' => $source, 'l' => $newLog, 'id' => $prev['id']]
                );
                $row['id'] = (int) $prev['id'];
                $row['started_at'] = (int) $prev['started_at'];
                $row['repeat_count'] = (int) $prev['repeat_count'] + 1;
                $row['log_file'] = $newLog;
                return $row;
            }
            $this->pdo->perform(
                'INSERT INTO `' . self::TABLE . '` (dictionary_name, source, status, started_at, ended_at, duration_ms,'
                . ' exit_code, cases_processed, repeat_count, summary, log_file)'
                . ' VALUES (:d, :src, :st, :sa, :ea, :ms, :x, :c, 1, :sum, :l)',
                [
                    'd' => $dictionary, 'src' => $source, 'st' => $status, 'sa' => $startedAt,
                    'ea' => $row['ended_at'], 'ms' => $durationMs, 'x' => $exitCode,
                    'c' => $casesProcessed, 'sum' => $summary, 'l' => $logFile,
                ]
            );
            $row['id'] = (int) $this->pdo->lastInsertId();
        } catch (\Throwable $e) {
            $this->logger->warning("Breakout run of $dictionary not recorded: " . $e->getMessage());
        }
        return $row;
    }

    /**
     * Most recent runs, newest first.
     *
     * @return list<array<string,mixed>>
     */
    public function recent(?string $dictionary = null, int $limit = 500, bool $includeIdle = true): array {
        if (!$this->ensureTable()) {
            return [];
        }
        $where = [];
        $bind = [];
        if ($dictionary !== null && $dictionary !== '') {
            $where[] = 'dictionary_name = :d';
            $bind['d'] = $dictionary;
        }
        if (!$includeIdle) {
            $where[] = "status <> 'idle'";
        }
        $sql = 'SELECT * FROM `' . self::TABLE . '`' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY ended_at DESC, id DESC LIMIT ' . max(1, min($limit, 5000));
        try {
            return array_map([self::class, 'normalise'], $this->pdo->fetchAll($sql, $bind));
        } catch (\Throwable $e) {
            $this->logger->warning('Breakout run history unreadable: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Last $n runs of each dictionary, newest first.
     *
     * @param string[] $dictionaries
     * @return array<string, list<array<string,mixed>>>
     */
    public function lastRunsByDictionary(array $dictionaries, int $n = 5): array {
        if (!$dictionaries || !$this->ensureTable()) {
            return [];
        }
        $out = [];
        try {
            $ph = implode(',', array_fill(0, count($dictionaries), '?'));
            // Newest first per dictionary; the per-dictionary cap is applied in PHP
            // (n is small and the index on (dictionary_name, ended_at) keeps this cheap).
            $sth = $this->pdo->prepare(
                'SELECT * FROM `' . self::TABLE . '` WHERE dictionary_name IN (' . $ph . ')'
                . ' AND ended_at >= ? ORDER BY dictionary_name, ended_at DESC, id DESC'
            );
            $sth->execute(array_merge(array_values($dictionaries), [time() - 30 * 86400]));
            foreach ($sth->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $d = $r['dictionary_name'];
                if (count($out[$d] ?? []) < $n) {
                    $out[$d][] = self::normalise($r);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Breakout run history unreadable: ' . $e->getMessage());
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public static function normalise(array $r): array {
        return [
            'id'              => (int) $r['id'],
            'dictionary_name' => $r['dictionary_name'],
            'source'          => $r['source'],
            'status'          => $r['status'],
            'started_at'      => date('c', (int) $r['started_at']),
            'ended_at'        => date('c', (int) $r['ended_at']),
            'duration_ms'     => (int) $r['duration_ms'],
            'exit_code'       => (int) $r['exit_code'],
            'cases_processed' => $r['cases_processed'] !== null ? (int) $r['cases_processed'] : null,
            'repeat_count'    => (int) $r['repeat_count'],
            'summary'         => $r['summary'],
            'log_file'        => $r['log_file'],
        ];
    }

    /** Delete the history rows (and their log files) of one dictionary, or all. */
    public function clear(string $logDir, ?string $dictionary = null): void {
        if (!$this->ensureTable()) {
            return;
        }
        try {
            $sql = 'DELETE FROM `' . self::TABLE . '`' . ($dictionary ? ' WHERE dictionary_name = :d' : '');
            $this->pdo->perform($sql, $dictionary ? ['d' => $dictionary] : []);
        } catch (\Throwable $e) {
            $this->logger->warning('Breakout run history not cleared: ' . $e->getMessage());
        }
    }

    /** Forget the log file of history rows whose file was deleted by hand. */
    public function forgetLogFiles(array $fileNames): void {
        if (!$fileNames || !$this->ensureTable()) {
            return;
        }
        try {
            $ph = implode(',', array_fill(0, count($fileNames), '?'));
            $sth = $this->pdo->prepare('UPDATE `' . self::TABLE . '` SET log_file = NULL WHERE log_file IN (' . $ph . ')');
            $sth->execute(array_values($fileNames));
        } catch (\Throwable $e) {
            $this->logger->warning('Breakout run history not updated: ' . $e->getMessage());
        }
    }

    /**
     * Apply the retention. At most once an hour (marker file in $markerDir).
     * Also deletes old-style log files of runs that had nothing to process.
     *
     * @return array{files_deleted:int, rows_deleted:int}|null null when skipped
     */
    public function purge(string $logDir, string $markerDir, bool $force = false): ?array {
        $marker = rtrim($markerDir, '/') . '/breakout-logs-purge.marker';
        if (!$force && is_file($marker) && filemtime($marker) > time() - 3600) {
            return null;
        }
        @touch($marker);

        $days = self::retentionDays();
        $now = time();
        $okLimit = $now - $days * 86400;
        $failedLimit = $now - 3 * $days * 86400;
        $rowsLimit = $now - 6 * $days * 86400;

        // Log files of recent failed runs are kept longer.
        $keepFailed = [];
        if ($this->ensureTable()) {
            try {
                $sth = $this->pdo->prepare('SELECT log_file FROM `' . self::TABLE . "` WHERE status = 'failed' AND log_file IS NOT NULL AND ended_at >= ?");
                $sth->execute([$failedLimit]);
                foreach ($sth->fetchAll(PDO::FETCH_COLUMN) as $f) {
                    $keepFailed[$f] = true;
                }
            } catch (\Throwable $e) {
            }
        }

        $deleted = [];
        foreach (glob($logDir . '/*.log') ?: [] as $path) {
            $name = basename($path);
            $mtime = (int) @filemtime($path);
            $remove = false;
            if ($mtime < $failedLimit) {
                $remove = true;
            } elseif ($mtime < $okLimit && !isset($keepFailed[$name])) {
                $remove = true;
            } elseif (@filesize($path) < 8192 && self::isIdleLegacyLog($path)) {
                // Written before the run history existed: an idle run's log.
                $remove = true;
            }
            if ($remove && @unlink($path)) {
                $deleted[] = $name;
            }
        }
        $this->forgetLogFiles($deleted);

        $rows = 0;
        if ($this->ensureTable()) {
            try {
                $sth = $this->pdo->prepare('DELETE FROM `' . self::TABLE . '` WHERE ended_at < ?');
                $sth->execute([$rowsLimit]);
                $rows = $sth->rowCount();
            } catch (\Throwable $e) {
            }
        }
        if ($deleted || $rows) {
            $this->logger->info(sprintf('Breakout logs retention: %d file(s) and %d history row(s) deleted', count($deleted), $rows));
        }
        return ['files_deleted' => count($deleted), 'rows_deleted' => $rows];
    }

    private static function isIdleLegacyLog(string $path): bool {
        $c = @file_get_contents($path, false, null, 0, 8192);
        return $c !== false
            && preg_match('/^Exit code: 0$/m', $c)
            && str_contains($c, 'already up to date, nothing to process')
            && !preg_match('/\bERROR\b/', $c);
    }
}
