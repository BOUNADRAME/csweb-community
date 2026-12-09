<?php
/**
 * CSPro Breakout Webhook
 *
 * Runs the breakout of a dictionary (`csweb:breakout-run <DICT> --source=api`)
 * and records it in the breakout history (Settings → Breakout Logs).
 * Secured by Bearer token authentication.
 *
 * Response data: dictionary, exitCode, status (ok | idle | failed),
 * casesProcessed, summary, output, stderr, durationMs, logFile.
 * 409 breakout_busy when a breakout of the dictionary is already running.
 *
 * Environment:
 *   - WEBHOOK_TOKEN_BREAKOUT: token of this webhook (recommended), or the shared
 *     BREAKOUT_WEBHOOK_TOKEN when WEBHOOK_TOKEN_BREAKOUT is not set
 *   - CSWEB_ROOT: path to CSWeb installation (default: /var/www/html)
 *   - BREAKOUT_WEBHOOK_VERBOSE=1: return full stdout/stderr (default: truncated to 4 KB)
 *
 * Usage:
 *   POST /breakout-webhook.php
 *   Authorization: Bearer <token>
 *   Content-Type: application/json
 *   Body: {"dictionary": "EVAL_PRODUCTEURS_USAID"}
 *
 * Response shape: { success, data, error }
 */

require_once __DIR__ . '/webhook_helper.php';

requireMethod(['POST']);
requireBearerToken('breakout');

// ---- Configuration ----
$cswebRoot   = getenv('CSWEB_ROOT') ?: '/var/www/html';
$maxExecTime = 300; // seconds
set_time_limit($maxExecTime + 10);

// ---- Parse and validate body ----
$body = readJsonBody();
if (!$body || empty($body['dictionary'])) {
    respondError('invalid_body', 'Missing "dictionary" in request body.', 400);
}

$dictionary = $body['dictionary'];
if (!preg_match('/^[A-Z0-9_]+$/', $dictionary)) {
    respondError('invalid_dictionary', 'Invalid dictionary name. Must match: ^[A-Z0-9_]+$.', 400);
}

// ---- Execute breakout command ----
// csweb:breakout-run runs csweb:process-cases-by-dict and records the run in
// the breakout history (Breakout Logs), with a log file when it is useful.
$startTime = microtime(true);
$command = sprintf(
    'php %s/bin/console csweb:breakout-run %s --source=api --json',
    escapeshellarg($cswebRoot),
    escapeshellarg($dictionary)
);

$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];

$process = proc_open($command, $descriptors, $pipes);

if (!is_resource($process)) {
    respondError('process_failed', 'Failed to start process.', 500);
}

fclose($pipes[0]);
$stdout = stream_get_contents($pipes[1]);
fclose($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[2]);

$exitCode = proc_close($process);
$durationMs = (int) ((microtime(true) - $startTime) * 1000);

// The command prints one JSON line with the result (last line of stdout).
$lines = preg_split('/\R/', trim($stdout));
$run = json_decode((string) end($lines), true);

if (is_array($run) && !empty($run['busy'])) {
    respondError('breakout_busy', 'A breakout of this dictionary is already running.', 409);
}
if (!is_array($run) || !isset($run['exit_code'])) {
    error_log('[breakout-webhook] unexpected output from csweb:breakout-run: ' . substr($stdout . $stderr, 0, 2000));
    respondError('process_failed', 'Breakout could not be run.', 500);
}

// ---- Truncate output unless VERBOSE mode is on ----
$verbose = getenv('BREAKOUT_WEBHOOK_VERBOSE') === '1';
$maxSnippet = 4096;
$truncate = function (string $s) use ($verbose, $maxSnippet): string {
    if ($verbose || strlen($s) <= $maxSnippet) {
        return $s;
    }
    return substr($s, -$maxSnippet) . "\n[... truncated, see logFile for full content]";
};

$payload = [
    'dictionary'     => $dictionary,
    'exitCode'       => (int) $run['exit_code'],
    'status'         => $run['status'],
    'casesProcessed' => $run['cases_processed'],
    'summary'        => $run['summary'],
    'output'         => $truncate(trim((string) $run['stdout'])),
    'stderr'         => $truncate(trim((string) $run['stderr'])),
    'durationMs'     => (int) $run['duration_ms'],
    'logFile'        => $run['log_file'],
];

if ($run['status'] !== 'failed') {
    respondSuccess($payload);
}

respondJson(500, false, $payload, [
    'code'    => 'breakout_failed',
    'message' => $run['summary'] ?: 'Breakout exited with non-zero code (' . $run['exit_code'] . ').',
]);
