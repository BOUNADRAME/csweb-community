<?php

namespace AppBundle\Controller\ui;

use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Psr\Log\LoggerInterface;
use AppBundle\Service\HttpHelper;
use AppBundle\Service\PdoHelper;
use AppBundle\CSPro\Data\DataSettings;
use AppBundle\CSPro\Data\BreakoutScheduler;
use AppBundle\CSPro\CSProResponse;
use Cron\CronExpression;
use GuzzleHttp\Client;
use AppBundle\CSPro\FileManager;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Process\PhpExecutableFinder;

require_once __DIR__ . '/../../../../maps/server.php';

/**
 * Description of DataSettingsController
 *
 * @author savy
 */
class DataSettingsController extends AbstractController implements TokenAuthenticatedController {

    private $dataSettings;
    private $breakoutScheduler;
    private \AppBundle\Service\BreakoutRunHistory $runHistory;

    public function __construct(private HttpHelper $client, private PdoHelper $pdo, KernelInterface $kernel, private LoggerInterface $logger) {
        $this->kernel = $kernel;
    }

//override the setcontainer to get access to container parameters and initiailize the roles repository
    public function setContainer(?ContainerInterface $container): ?ContainerInterface {
        $this->dataSettings = new DataSettings($this->pdo, $this->logger);
        $this->breakoutScheduler = new BreakoutScheduler($this->pdo, $this->logger);
        $this->runHistory = new \AppBundle\Service\BreakoutRunHistory($this->pdo, $this->logger);
        return parent::setContainer($container);
    }

    #[Route('/dataSettings', name: 'dataSettings', methods: ['GET'])]
    public function viewDataSettingsAction(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        $dataSettings = $this->dataSettings->getDataSettings();
        return $this->render('dataSettings.twig', [
            'dataSettings'    => $dataSettings,
            'connectionMode'  => $this->getConnectionMode(),
            'tunnelInfo'      => $this->getTunnelInfo(),
        ]);
    }

    /**
     * @return string 'direct' | 'tunnel'
     */
    private function getConnectionMode(): string {
        $mode = strtolower((string) (getenv('BREAKOUT_CONNECTION_MODE') ?: 'direct'));
        return $mode === 'tunnel' ? 'tunnel' : 'direct';
    }

    /**
     * @return array{host:string, remoteHost:string, remotePort:int, localPort:int}|null
     */
    private function getTunnelInfo(): ?array {
        if ($this->getConnectionMode() !== 'tunnel') {
            return null;
        }
        return [
            'host'        => (string) (getenv('BREAKOUT_SSH_HOST') ?: ''),
            'remoteHost'  => (string) (getenv('BREAKOUT_TUNNEL_REMOTE_HOST') ?: '127.0.0.1'),
            'remotePort'  => (int) (getenv('BREAKOUT_TUNNEL_REMOTE_PORT') ?: 3306),
            'localPort'   => (int) (getenv('BREAKOUT_TUNNEL_LOCAL_PORT') ?: 13306),
        ];
    }

    #[Route('/getSettings', name: 'getSettings', methods: ['GET'])]
    public function getDataSettings(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
//get data settings
        $dataSettings = $this->dataSettings->getDataSettings();
        $this->logger->debug('data settings ' . print_r($dataSettings, true));
        return $this->render('dataSettings.twig', ['dataSettings' => $dataSettings]);
    }

    #[Route('/addSetting', name: 'addSetting', methods: ['POST'])]
    public function addDataSetting(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');

        $result = [];
        //get the json setting  info to add
        $body = $request->getContent();
        $dataSetting = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $label = $dataSetting['label'];
        $this->updateMetaDataInfo($dataSetting);
        try {
            $isValidMapURL = $this->checkMapURLConnection($dataSetting);
            $isAddded = $this->dataSettings->addDataSetting($dataSetting);

            if ($isAddded === true && $isValidMapURL === true) {
                //try connectint to the server 
                $result['description'] = "Added configuration for $label";
                $result['code'] = 200;
                $response = new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
            } else {
                $result['description'] = "Failed to add  configuration for $label";
                $result['code'] = 500;
                $response = new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
            }
        } catch (\Exception $e) {
            $errMsg = $e->getMessage();
            $pattern = "/(?<=SQLSTATE\[HY\d{3}\]\s\[\d{4}\]).*/";
            $match = preg_match($pattern, $errMsg, $matchStr);
            if ($match) {
                $errMsg = $matchStr[0];
            }
            $result['description'] = "Failed to add  configuration for $label. $errMsg";
            $result['code'] = 500;
            $response = new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
            $this->logger->error("Failed adding configuration", ["context" => (string) $e]);
            return $response;
        }
        $response->headers->set('Content-Length', strlen($response->getContent()));
        return $response;
    }

    /**
     * Community layer: check a breakout target before saving it, so a wrong
     * port, password or Docker service name shows up here and not at the
     * first breakout.
     */
    #[Route('/dataSettings/testConnection', name: 'testConnection', methods: ['POST'])]
    public function testConnection(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        try {
            $body = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return new Response(json_encode(['ok' => false, 'message' => 'Invalid request.']), Response::HTTP_BAD_REQUEST, ['Content-Type' => 'application/json']);
        }
        $dbType = strtolower((string) ($body['dbType'] ?? 'postgresql'));
        if (!in_array($dbType, ['postgresql', 'mysql', 'sqlserver'], true)) {
            return new Response(json_encode(['ok' => false, 'message' => 'Invalid database type.']), Response::HTTP_BAD_REQUEST, ['Content-Type' => 'application/json']);
        }
        $port = trim((string) ($body['targetPort'] ?? ''));
        if ($port !== '' && (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535)) {
            return new Response(json_encode(['ok' => false, 'message' => 'Port must be between 1 and 65535.']), Response::HTTP_BAD_REQUEST, ['Content-Type' => 'application/json']);
        }
        $result = $this->dataSettings->testConnection([
            'targetHostName'   => trim((string) ($body['targetHostName'] ?? '')),
            'targetPort'       => $port,
            'dbType'           => $dbType,
            'targetSchemaName' => (string) ($body['targetSchemaName'] ?? ''),
            'dbUserName'       => trim((string) ($body['dbUserName'] ?? '')),
            'dbPassword'       => (string) ($body['dbPassword'] ?? ''),
        ]);
        return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK, ['Content-Type' => 'application/json']);
    }

    #[Route('/updateSetting', name: 'updateSetting', methods: ['PUT'])]
    public function updateDataSetting(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        $result = [];
        //get the json setting  info to add
        $body = $request->getContent();
        $dataSetting = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $label = $dataSetting['label'];
        $this->updateMetaDataInfo($dataSetting);
        try {
            $isValidMapURL = $this->checkMapURLConnection($dataSetting);
            $isAddded = $this->dataSettings->updateDataSetting($dataSetting);

            if ($isAddded === true && $isValidMapURL === true) {
                $result['description'] = "Updated configuration for $label";
                $result['code'] = 200;
                $response = new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
            } else {
                $result['description'] = "Failed to update configuration for $label";
                $result['code'] = 500;
                $response = new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
            }
        } catch (\Exception $e) {
            $errMsg = $e->getMessage();
            $pattern = "/(?<=SQLSTATE\[HY\d{3}\]\s\[\d{4}\]).*/";
            $match = preg_match($pattern, $errMsg, $matchStr);
            if ($match) {
                $errMsg = $matchStr[0];
            }
            $result['description'] = "Failed to update  configuration for $label. $errMsg";
            $result['code'] = 500;
            $response = new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
            $this->logger->error("Failed updating configuration", ["context" => (string) $e]);
            return $response;
        }
        $response->headers->set('Content-Length', strlen($response->getContent()));
        return $response;
    }

    function updateMetaDataInfo(&$dataSetting) {

        $enabled = null;
        $serviceType = null;
        if (($enabled = $dataSetting['mapInfo']['enabled'] ?? false) && ($serviceType = $dataSetting['mapInfo']['service']['name'] ?? '') === 'File') {
            //get the metadata update minZoom | maxZooom | add bounds | Url extension ?
            $mapServer = new \Server();
            $mapfolderPath = realpath($this->kernel->getProjectDir() . '/maps/');
            $mbtFile = $mapfolderPath . DIRECTORY_SEPARATOR . $dataSetting['mapInfo']['service']['filename'];
            $metaData = $mapServer->metadataFromMbtiles($mbtFile);
            //zoom information
            $minZoom = $metaData['minzoom'];
            $dataSetting['mapInfo']['service']['options']['minZoom'] = $metaData['minzoom'];
            $dataSetting['mapInfo']['service']['options']['maxZoom'] = $metaData['maxzoom'];
            //bounds
            $dataSetting['mapInfo']['service']['bounds'] = $metaData['bounds'];
        }
    }

    #[Route('/dataSettings/fileInfo', name: 'mapFileInfo', methods: ['GET'])]
            function getMapFileList(Request $request): CSProResponse {

        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        $mapfolderPath = realpath($this->kernel->getProjectDir() . '/maps');

        $mapFiles = glob($mapfolderPath . DIRECTORY_SEPARATOR . "*.mbtiles");
        foreach ($mapFiles as &$fileName) {
            $fileName = basename($fileName);
        }
        $response = new CSProResponse(json_encode($mapFiles, JSON_THROW_ON_ERROR));
        $response->headers->set('Content-Length', strlen($response->getContent()));
        return $response;
    }

    #[Route('/dataSettings/{fileName}/content', name: 'mapUpload', methods: ['PUT'], requirements: ['filePath' => '.+'])]
            function updateMapFileContent(Request $request, $fileName): CSProResponse {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');

        $fileManager = new FileManager();
        $fileManager->rootFolder = realpath($this->kernel->getProjectDir() . '/maps');
        $md5Content = $request->headers->get('Content-MD5');
        $contentLength = $request->headers->get('Content-Length');
        $content = $request->getContent();
        //var_dump($content);
        $response = null;
        if (!isset($md5Content) && isset($contentLength)) {
            $saveFile = $contentLength == strlen($content);
        } else {
            //echo 'generated md5 :' . md5($content);
            //echo '$md5Content :' .$md5Content;
            $saveFile = md5($content) === $md5Content;
        }

        if ($saveFile) {
            $invalidFileName = is_dir($fileManager->rootFolder . DIRECTORY_SEPARATOR . $fileName);
            if ($invalidFileName == true) {
                $response = new CSProResponse();
                $response->setError(400, 'file_save_error', 'Error writing file. Filename is a directory');
            } else {
                $fileInfo = $fileManager->putFile($fileName, $content);
                if (isset($fileInfo)) {
                    $response = new CSProResponse(json_encode($fileInfo, JSON_THROW_ON_ERROR));
                } else {
                    $this->logger->error('Internal error writing file' . $fileName);
                    $response = new CSProResponse();
                    $response->setError(500, 'file_save_error', 'Error writing file');
                }
            }
        } else {
            $response = new CSProResponse();
            $response->setError(403, 'file_save_failed', 'Unable to write to filePath. Content length or md5 does not match uploaded file contents or md5.');
        }
        $response->headers->set('Content-Length', strlen($response->getContent()));
        return $response;
    }

    #[Route('/dataSettings/{dictionaryId}', name: 'deleteSetting', methods: ['DELETE'])]
            function deleteSetting(Request $request, $dictionaryId): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');

        $result = [];
        try {
            $isDeleted = $this->dataSettings->deleteDataSetting($dictionaryId);

            if ($isDeleted) {
                $result['description'] = 'Deleted configuration. Dictionary Id: ' . $dictionaryId;
                if ($this->dataSettings->lastDeleteWarning) {
                    $result['description'] .= '. ' . $this->dataSettings->lastDeleteWarning;
                    $result['warning'] = $this->dataSettings->lastDeleteWarning;
                }
                $result['code'] = 200;
                $this->logger->debug($result['description']);
                $response = new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
            } else {
                $result['description'] = 'Failed deleting configuration. Dictionary Id: ' . $dictionaryId;
                $result['code'] = 500;
                $response = new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
            }
        } catch (\Exception) {
            $result['description'] = 'Failed deleting configuration. Dictionary Id: ' . $dictionaryId;
            $result['code'] = 500;
            $response = new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        $response->headers->set('Content-Length', strlen($response->getContent()));
        return $response;
    }

    #[Route('/scheduler/schedules', name: 'schedulerList', methods: ['GET'])]
    public function getSchedules(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        try {
            $schedules = $this->breakoutScheduler->getSchedules();
            $unscheduled = $this->breakoutScheduler->getUnscheduledDictionaries();
            $result = ['schedules' => $schedules, 'unscheduledDictionaries' => $unscheduled];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
        } catch (\Exception $e) {
            $result = ['description' => 'Failed to load schedules. ' . $e->getMessage(), 'code' => 500];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/scheduler/add', name: 'schedulerAdd', methods: ['POST'])]
    public function addSchedule(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        $result = [];
        try {
            $body = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $dictionaryId = (int) $body['dictionaryId'];
            $cronExpression = trim($body['cronExpression']);
            $enabled = (bool) ($body['enabled'] ?? false);

            if (!CronExpression::isValidExpression($cronExpression)) {
                $result = ['description' => 'Invalid cron expression: ' . $cronExpression, 'code' => 400];
                return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_BAD_REQUEST);
            }

            $this->breakoutScheduler->addSchedule($dictionaryId, $cronExpression, $enabled);
            $result = ['description' => 'Schedule added successfully', 'code' => 200];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
        } catch (\Exception $e) {
            $result = ['description' => 'Failed to add schedule. ' . $e->getMessage(), 'code' => 500];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/scheduler/update', name: 'schedulerUpdate', methods: ['PUT'])]
    public function updateSchedule(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        $result = [];
        try {
            $body = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $id = (int) $body['id'];
            $cronExpression = trim($body['cronExpression']);
            $enabled = (bool) ($body['enabled'] ?? false);

            if (!CronExpression::isValidExpression($cronExpression)) {
                $result = ['description' => 'Invalid cron expression: ' . $cronExpression, 'code' => 400];
                return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_BAD_REQUEST);
            }

            $this->breakoutScheduler->updateSchedule($id, $cronExpression, $enabled);
            $result = ['description' => 'Schedule updated successfully', 'code' => 200];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
        } catch (\Exception $e) {
            $result = ['description' => 'Failed to update schedule. ' . $e->getMessage(), 'code' => 500];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/scheduler/toggle', name: 'schedulerToggle', methods: ['PUT'])]
    public function toggleSchedule(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        $result = [];
        try {
            $body = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $id = (int) $body['id'];
            $this->breakoutScheduler->toggleSchedule($id);
            $result = ['description' => 'Schedule toggled successfully', 'code' => 200];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
        } catch (\Exception $e) {
            $result = ['description' => 'Failed to toggle schedule. ' . $e->getMessage(), 'code' => 500];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/scheduler/run-now', name: 'schedulerRunNow', methods: ['POST'])]
    public function runNowSchedule(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        $result = [];
        try {
            $body = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $id = (int) ($body['id'] ?? 0);
            $dictName = (string) ($body['dictName'] ?? '');

            // Validate dict name strictly: it is concatenated into a log file
            // path, and although escapeshellarg protects the exec call itself,
            // a name like "../../etc/passwd" would write the log outside
            // var/logs/breakout. Reject anything outside the CSPro identifier
            // charset.
            if (!preg_match('/^[A-Z0-9_]{1,64}$/', $dictName)) {
                $result = ['description' => 'Invalid dictName. Must match: ^[A-Z0-9_]{1,64}$', 'code' => 400];
                return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_BAD_REQUEST);
            }

            $phpBinary = (new PhpExecutableFinder())->find();
            $consolePath = realpath($this->kernel->getProjectDir() . '/bin/console');
            $logDir = $this->kernel->getProjectDir() . '/var/logs/breakout';
            if (!is_dir($logDir)) {
                mkdir($logDir, 0755, true);
            }

            $timestamp = date('Y-m-d_H-i-s');
            $logFileName = $dictName . '_manual_' . $timestamp . '.log';
            $logFilePath = $logDir . '/' . $logFileName;

            if ($id > 0) {
                // Community layer: run the schedule through csweb:scheduler-run so
                // its exit code and log are recorded when the breakout finishes.
                $shellCmd = sprintf(
                    '%s %s csweb:scheduler-run --id=%d --log-file=%s --env=%s > /dev/null 2>&1 &',
                    escapeshellarg($phpBinary),
                    escapeshellarg($consolePath),
                    $id,
                    escapeshellarg($logFileName),
                    escapeshellarg($this->kernel->getEnvironment())
                );
            } else {
                // Recorded in the run history like every other run.
                $shellCmd = sprintf(
                    '%s %s csweb:breakout-run %s --source=manual --env=%s > /dev/null 2>&1 &',
                    escapeshellarg($phpBinary),
                    escapeshellarg($consolePath),
                    escapeshellarg($dictName),
                    escapeshellarg($this->kernel->getEnvironment())
                );
            }

            exec($shellCmd);

            // Mark as running (exit_code -1 = in progress) only when the
            // request comes from a real schedule entry. Manual triggers from
            // the dashboard pass id=0 and skip the markRun call to avoid
            // creating phantom schedule rows.
            if ($id > 0) {
                $this->breakoutScheduler->markRun($id, -1, $logFileName);
            }

            $result = ['description' => "Breakout started for $dictName. Its result will appear in Breakout Logs.", 'code' => 200];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
        } catch (\Exception $e) {
            $this->logger->error('Failed to run breakout', ['context' => (string) $e]);
            $result = ['description' => 'Failed to run breakout.', 'code' => 500];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/scheduler/{id}', name: 'schedulerDelete', methods: ['DELETE'])]
    public function deleteSchedule(Request $request, $id): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        $result = [];
        try {
            $isDeleted = $this->breakoutScheduler->deleteSchedule((int) $id);
            if ($isDeleted) {
                $result = ['description' => 'Schedule deleted', 'code' => 200];
                return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
            } else {
                $result = ['description' => 'Schedule not found', 'code' => 404];
                return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_NOT_FOUND);
            }
        } catch (\Exception $e) {
            $result = ['description' => 'Failed to delete schedule. ' . $e->getMessage(), 'code' => 500];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/breakout/logs', name: 'breakoutLogsList', methods: ['GET'])]
    public function breakoutLogsList(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        try {
            $logDir = $this->kernel->getProjectDir() . '/var/logs/breakout';
            $dictFilter = (string) $request->query->get('dict', '');
            $includeIdle = $request->query->get('idle', '1') !== '0';
            $logs = [];
            $known = [];

            // Runs recorded in the history (8.0.16+): one row per run that
            // matters, repeated idle runs or identical failures folded.
            foreach ($this->runHistory->recent($dictFilter !== '' ? $dictFilter : null, 1000, $includeIdle) as $run) {
                $size = null;
                if ($run['log_file'] && is_file($logDir . '/' . basename($run['log_file']))) {
                    $size = filesize($logDir . '/' . basename($run['log_file']));
                    $known[$run['log_file']] = true;
                } else {
                    $run['log_file'] = null;
                }
                $logs[] = [
                    'runId'    => $run['id'],
                    'filename' => $run['log_file'],
                    'dictName' => $run['dictionary_name'],
                    'type'     => $run['source'],
                    'status'   => $run['status'],
                    'date'     => date('Y-m-d H:i:s', strtotime($run['ended_at'])),
                    'firstDate' => date('Y-m-d H:i:s', strtotime($run['started_at'])),
                    'repeat'   => $run['repeat_count'],
                    'cases'    => $run['cases_processed'],
                    'durationMs' => $run['duration_ms'],
                    'exitCode' => $run['exit_code'],
                    'summary'  => $run['summary'],
                    'size'     => $size,
                ];
            }

            // Log files written before the history existed (kept until the
            // retention removes them).
            if (is_dir($logDir)) {
                foreach (glob($logDir . '/*.log') ?: [] as $filePath) {
                    $filename = basename($filePath);
                    if (isset($known[$filename])) {
                        continue;
                    }
                    if (!preg_match('/^(.+?)_(?:(manual|api)_)?(\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2})\.log$/', $filename, $m)) {
                        continue;
                    }
                    if ($dictFilter !== '' && $dictFilter !== $m[1]) {
                        continue;
                    }
                    $head = (string) @file_get_contents($filePath, false, null, 0, 600);
                    $exit = preg_match('/^Exit code: (-?\d+)/m', $head, $em) ? (int) $em[1] : null;
                    $dateStr = preg_replace('/^(\d{4}-\d{2}-\d{2})_(\d{2})-(\d{2})-(\d{2})$/', '$1 $2:$3:$4', $m[3]);
                    $logs[] = [
                        'runId'    => null,
                        'filename' => $filename,
                        'dictName' => $m[1],
                        'type'     => $m[2] !== '' ? $m[2] : 'schedule',
                        'status'   => $exit === null ? 'unknown' : ($exit === 0 ? 'ok' : 'failed'),
                        'date'     => $dateStr,
                        'firstDate' => $dateStr,
                        'repeat'   => 1,
                        'cases'    => null,
                        'durationMs' => null,
                        'exitCode' => $exit,
                        'summary'  => 'Log written before the run history (8.0.16).',
                        'size'     => filesize($filePath),
                    ];
                }
            }

            usort($logs, fn($a, $b) => strcmp($b['date'], $a['date']));

            $dictionaries = [];
            foreach ($this->pdo->fetchAll('SELECT dictionary_name FROM cspro_dictionaries ORDER BY dictionary_name') as $r) {
                $dictionaries[] = $r['dictionary_name'];
            }

            $result = [
                'logs' => $logs,
                'dictionaries' => $dictionaries,
                'retentionDays' => \AppBundle\Service\BreakoutRunHistory::retentionDays(),
            ];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), Response::HTTP_OK);
        } catch (\Exception $e) {
            $this->logger->error('Failed to list breakout logs', ['context' => (string) $e]);
            $result = ['description' => 'Failed to list logs.', 'code' => 500];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/breakout/logs/delete', name: 'breakoutLogDelete', methods: ['DELETE'])]
    public function breakoutLogDelete(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        try {
            $body = json_decode($request->getContent(), true);
            $file = $body['file'] ?? '';
            $safe = basename($file);
            $logDir = $this->kernel->getProjectDir() . '/var/logs/breakout';
            $filePath = $logDir . '/' . $safe;

            if ($safe === '' || !file_exists($filePath)) {
                $result = ['description' => 'Log file not found.', 'code' => 404];
                return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_NOT_FOUND);
            }

            unlink($filePath);
            $this->runHistory->forgetLogFiles([$safe]);
            $result = ['description' => 'Log file "' . $safe . '" deleted.', 'code' => 200];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
        } catch (\Exception $e) {
            $result = ['description' => 'Failed to delete log. ' . $e->getMessage(), 'code' => 500];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/breakout/logs/delete-bulk', name: 'breakoutLogDeleteBulk', methods: ['POST'])]
    public function breakoutLogDeleteBulk(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        try {
            $body = json_decode($request->getContent(), true);
            $files = $body['files'] ?? [];
            $logDir = $this->kernel->getProjectDir() . '/var/logs/breakout';
            $deleted = 0;
            $failed = 0;

            $gone = [];
            foreach ($files as $file) {
                $safe = basename($file);
                $filePath = $logDir . '/' . $safe;
                if ($safe !== '' && file_exists($filePath)) {
                    if (unlink($filePath)) {
                        $gone[] = $safe;
                        $deleted++;
                    } else {
                        $failed++;
                    }
                } else {
                    $failed++;
                }
            }

            $this->runHistory->forgetLogFiles($gone);
            $result = [
                'deleted' => $deleted,
                'failed' => $failed,
                'description' => $deleted . ' log file(s) deleted.' . ($failed > 0 ? ' ' . $failed . ' failed.' : ''),
                'code' => 200,
            ];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
        } catch (\Exception $e) {
            $result = ['description' => 'Bulk delete failed. ' . $e->getMessage(), 'code' => 500];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/breakout/logs/purge-all', name: 'breakoutLogPurgeAll', methods: ['POST'])]
    public function breakoutLogPurgeAll(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        try {
            $body = json_decode($request->getContent(), true) ?: [];
            $dictFilter = isset($body['dict']) ? trim((string) $body['dict']) : '';
            $logDir = $this->kernel->getProjectDir() . '/var/logs/breakout';
            $deleted = 0;
            $failed = 0;

            if (is_dir($logDir)) {
                $files = glob($logDir . '/*.log') ?: [];
                foreach ($files as $filePath) {
                    $filename = basename($filePath);
                    if ($dictFilter !== '') {
                        if (!preg_match('/^(.+?)_(?:(?:manual|api)_)?\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}\.log$/', $filename, $m)
                            || $m[1] !== $dictFilter) {
                            continue;
                        }
                    }
                    if (@unlink($filePath)) {
                        $deleted++;
                    } else {
                        $failed++;
                    }
                }
            }

            // Purge also empties the run history of that scope.
            $this->runHistory->clear($logDir, $dictFilter !== '' ? $dictFilter : null);

            $scope = $dictFilter === '' ? 'all dictionaries' : 'dictionary "' . $dictFilter . '"';
            $result = [
                'deleted' => $deleted,
                'failed' => $failed,
                'description' => $deleted . ' log file(s) purged for ' . $scope . '.'
                    . ($failed > 0 ? ' ' . $failed . ' failed.' : ''),
                'code' => 200,
            ];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
        } catch (\Exception $e) {
            $result = ['description' => 'Purge failed. ' . $e->getMessage(), 'code' => 500];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/breakout/logs/content', name: 'breakoutLogContent', methods: ['GET'])]
    public function breakoutLogContent(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        $file = $request->query->get('file', '');
        $safe = basename($file);
        $logDir = $this->kernel->getProjectDir() . '/var/logs/breakout';
        $filePath = $logDir . '/' . $safe;

        if ($safe === '' || !file_exists($filePath)) {
            return new Response('Log file not found.', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain']);
        }

        $content = file_get_contents($filePath);
        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'inline; filename="' . $safe . '"',
        ]);
    }

    #[Route('/logs/app', name: 'appLogInfo', methods: ['GET'])]
    public function appLogInfo(Request $request): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        try {
            $logDir = $this->kernel->getProjectDir() . '/var/logs';
            $env = $this->kernel->getEnvironment();

            // Try env-specific file first (ui.dev.log), then generic (ui.log)
            $candidates = [
                $logDir . '/ui.' . $env . '.log',
                $logDir . '/ui.log',
            ];

            $logPath = null;
            foreach ($candidates as $c) {
                if (file_exists($c)) {
                    $logPath = $c;
                    break;
                }
            }

            if ($logPath === null) {
                $result = ['exists' => false];
                return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
            }

            $full = $request->query->get('full', '');
            $size = filesize($logPath);
            $lineCount = 0;
            $fh = fopen($logPath, 'r');
            if ($fh) {
                while (!feof($fh)) {
                    fgets($fh);
                    $lineCount++;
                }
                fclose($fh);
            }

            $result = [
                'exists' => true,
                'filename' => basename($logPath),
                'size' => $size,
                'lines' => $lineCount,
                'modified' => date('Y-m-d H:i:s', filemtime($logPath)),
            ];

            if ($full === '1') {
                $result['content'] = file_get_contents($logPath);
            }

            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
        } catch (\Exception $e) {
            $result = ['description' => 'Failed to read app log. ' . $e->getMessage(), 'code' => 500];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/logs/app', name: 'appLogDelete', methods: ['DELETE'])]
    public function appLogDelete(): Response {
        $this->denyAccessUnlessGranted('ROLE_SETTINGS_ALL');
        try {
            $logDir = $this->kernel->getProjectDir() . '/var/logs';
            $env = $this->kernel->getEnvironment();

            $candidates = [
                $logDir . '/ui.' . $env . '.log',
                $logDir . '/ui.log',
            ];

            $logPath = null;
            foreach ($candidates as $c) {
                if (file_exists($c)) {
                    $logPath = $c;
                    break;
                }
            }

            if ($logPath === null) {
                $result = ['description' => 'No application log file found.', 'code' => 404];
                return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_NOT_FOUND);
            }

            $filename = basename($logPath);
            if (!unlink($logPath)) {
                $result = ['description' => 'Failed to delete ' . $filename, 'code' => 500];
                return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            $result = ['description' => 'Application log ' . $filename . ' deleted successfully.', 'code' => 200];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_OK);
        } catch (\Exception $e) {
            $result = ['description' => 'Failed to delete app log. ' . $e->getMessage(), 'code' => 500];
            return new Response(json_encode($result, JSON_THROW_ON_ERROR), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    private function checkMapURLConnection($dataSetting): bool {
        $e = null;
        $flag = false;
        try {
            $client = new Client();
            $mapInfo = $dataSetting['mapInfo'];
            $this->logger->debug('mapInfo: ' . print_r($mapInfo, true));
            if ($mapInfo['enabled'] === false) {
                $flag = true; //no need for verification
            } else {
                if ($mapInfo['service']['keyRequired']) {//only need to check if a key is required
                    $mapURL = $mapInfo['service']['testUrl'];
                    $key = rtrim($mapInfo['service']['options']['accessToken']);
                    $mapURL = str_replace('{access_token}', $key, rtrim($mapURL));
                    $response = $client->request('GET', rtrim($mapURL), ['verify' => false]);
                } else {
                    return true;
                }
                if ($response->getStatusCode() != 200) {
                    throw new \Exception("Failed to contact map server $mapURL : error " . $response->getStatusCode());
                } else {
                    if (trim($mapInfo['service']['name']) === 'Mapbox') {
                        $serverResponse = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
                        if (isset($serverResponse['code']) && $serverResponse['code'] !== 'TokenValid') {
                            throw new \Exception("Failed to contact map server $mapURL : error " . $serverResponse['code']);
                        }
                    }
                    $flag = true;
                }
            }
        } catch (Exception) {
            throw new \Exception("Failed to contact map server $mapURL : " . $e->getMessage());
        }

        return $flag;
    }

}
