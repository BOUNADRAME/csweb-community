<?php

namespace App\Controller\ui;

use App\Security\ReportsVoter;
use App\Security\SettingsVoter;
use App\Service\SyncActivityService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Community layer: Sync Activity page. Who synced, from which device and
 * when, with a colour status per agent and per device. Reads the CSWeb
 * synchronization history only: no breakout needed.
 *
 * Viewing needs the Reports permission (like Sync Report); changing the
 * thresholds, the agent variables or a device name needs the Settings one.
 */
class SyncActivityController extends AbstractController implements TokenAuthenticatedController {

    private const STATUS_ORDER = ['ok' => 0, 'late' => 1, 'silent' => 2, 'never' => 3];

    public function __construct(private SyncActivityService $activity, private LoggerInterface $logger) {
    }

    #[Route('/sync-activity', name: 'syncActivity', methods: ['GET'])]
    public function viewPage(): Response {
        $this->denyAccessUnlessGranted(ReportsVoter::REPORTS_READ);
        return $this->render('syncActivity.twig', ['canEdit' => $this->isGranted(SettingsVoter::SETTINGS_WRITE)]);
    }

    /**
     * Rows of one view (agents, devices, journal), paged, with the status
     * counters. Also aggregates the synchronizations added since the last
     * call (short time budget; the scheduler does the rest).
     */
    #[Route('/sync-activity/data', name: 'syncActivityData', methods: ['GET'])]
    public function data(Request $request): Response {
        $this->denyAccessUnlessGranted(ReportsVoter::REPORTS_READ);
        try {
            $view = $this->view($request);
            $filters = $this->filters($request);
            $start = max(0, (int) $request->query->get('start', 0));
            $length = (int) $request->query->get('length', 25);
            $length = $length < 0 ? 5000 : min(5000, $length);
            $dir = strtolower((string) $request->query->get('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

            if ($view === 'journal') {
                $j = $this->activity->journal($filters, $start, max(1, $length), $dir);
                return $this->json([
                    'rows' => $j['rows'], 'total' => $j['total'], 'totalCapped' => $j['total_capped'],
                    'now' => $j['now'],
                ]);
            }

            $this->activity->ensureHistoryIndexes(true);
            $state = $this->activity->refresh(1.0);
            $built = $this->activity->build($view, $filters);
            $rows = $built['rows'];
            $this->sortRows($rows, (string) $request->query->get('sort', 'status'), $dir);
            $total = count($rows);
            $page = $length === 0 ? [] : array_slice($rows, $start, $length);
            foreach ($page as &$r) {
                unset($r['search']);
            }
            unset($r);
            return $this->json([
                'rows' => $page,
                'total' => $total,
                'counters' => $built['counters'],
                'now' => $built['now'],
                'thresholds' => ['late_minutes' => $built['settings']['late_minutes'], 'silent_minutes' => $built['settings']['silent_minutes']],
                'pending' => $state['pending'],
            ]);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['message' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            $this->logger->error('Sync activity: failed building the view', ['context' => (string) $e]);
            return $this->json(['message' => 'Failed reading the synchronization history: ' . $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /** CSV of the current view and filters (all rows), for Excel. */
    #[Route('/sync-activity/export', name: 'syncActivityExport', methods: ['GET'])]
    public function export(Request $request): Response {
        $this->denyAccessUnlessGranted(ReportsVoter::REPORTS_READ);
        $view = $this->view($request);
        $filters = $this->filters($request);
        $dir = strtolower((string) $request->query->get('dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $activity = $this->activity;
        $sort = (string) $request->query->get('sort', 'status');

        $response = new StreamedResponse(function () use ($view, $filters, $dir, $sort, $activity) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM: Excel opens accents correctly
            $put = fn(array $row) => fputcsv($out, array_map(fn($v) => $v === null ? '' : (string) $v, $row), ';');
            $fmt = fn($ts) => $ts ? date('Y-m-d H:i', (int) $ts) : '';
            if ($view === 'journal') {
                $put(['Date', 'Account', 'Full name', 'Device', 'Device name', 'Dictionary', 'Direction', 'Cases']);
                for ($offset = 0; $offset < 100000; $offset += 2000) {
                    $j = $activity->journal($filters, $offset, 2000, $dir);
                    foreach ($j['rows'] as $r) {
                        $put([$fmt($r['time']), $r['username'], $r['full_name'], $r['device'], $r['device_label'], $r['dictionary'], $r['direction'], $r['cases']]);
                    }
                    if (count($j['rows']) < 2000) {
                        break;
                    }
                }
            } else {
                $built = $activity->build($view, $filters);
                $rows = $built['rows'];
                $this->sortRows($rows, $sort, $dir);
                $statusLabel = ['ok' => 'Up to date', 'late' => 'Late', 'silent' => 'Silent', 'never' => 'Never synced'];
                if ($view === 'devices') {
                    $put(['Status', 'Device', 'Device name', 'Last sync', 'Last account', 'Last agent', 'Agent phone', 'Accounts',
                          'Declared code', 'Declared name', 'Declared phone', 'Declared supervisor', 'Dictionaries', 'Syncs (period)', 'Cases (period)']);
                    foreach ($rows as $r) {
                        $d = $r['declared'] ?? [];
                        $put([$statusLabel[$r['status']], $r['device'], $r['label'], $fmt($r['last_time']), $r['last_user'], $r['last_user_name'], $r['last_user_phone'],
                              implode(', ', $r['users']), $d['code'] ?? '', $d['name'] ?? '', $d['phone'] ?? '', $d['supervisor'] ?? '',
                              implode(', ', $r['dictionaries']), $r['syncs'], $r['cases']]);
                    }
                } else {
                    $put(['Status', 'Agent', 'Agent code', 'Phone', 'Profile', 'Unit', 'Assigned tablet', 'Supervisor', 'Project', 'Account(s)', 'Email', 'Role',
                          'Last sync', 'Last device', 'Device name', 'Devices', 'Dictionaries', 'Syncs (period)', 'Cases (period)', 'Shared account']);
                    foreach ($rows as $r) {
                        $d = $r['declared'] ?? [];
                        $put([$statusLabel[$r['status']], $r['full_name'], $d['code'] ?? '', $r['phone'] ?? ($d['phone'] ?? ''), $d['profile'] ?? '', $d['unit'] ?? '',
                              $d['tablet'] ?? '', $d['supervisor'] ?? '', $r['directory_label'] ?? '', $r['username'], $r['email'], $r['role'], $fmt($r['last_time']),
                              $r['last_device'], $r['last_device_label'], count($r['devices']), implode(', ', $r['dictionaries']), $r['syncs'], $r['cases'],
                              $r['shared_account'] ? 'yes' : '']);
                    }
                }
            }
            fclose($out);
        });
        $name = 'sync-activity-' . $view . '-' . date('Ymd-Hi') . '.csv';
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $name . '"');
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }

    /** Thresholds, tracked roles, dictionaries and roles. */
    #[Route('/sync-activity/settings', name: 'syncActivitySettings', methods: ['GET'])]
    public function settings(): Response {
        $this->denyAccessUnlessGranted(ReportsVoter::REPORTS_READ);
        try {
            $s = $this->activity->getSettings();
            return $this->json([
                'settings' => $s,
                'roles' => $this->activity->roles(),
                'dictionaries' => array_values($this->activity->dictionaries()),
                'projects' => $this->activity->projects(),
                'canEdit' => $this->isGranted(SettingsVoter::SETTINGS_WRITE),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Sync activity: failed reading settings', ['context' => (string) $e]);
            return $this->json(['message' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/sync-activity/settings', name: 'syncActivitySaveSettings', methods: ['POST'])]
    public function saveSettings(Request $request): Response {
        $this->denyAccessUnlessGranted(SettingsVoter::SETTINGS_WRITE);
        try {
            $b = $this->body($request);
            $roles = $b['tracked_roles'] ?? null;
            $this->activity->saveSettings((int) ($b['late_minutes'] ?? 0), (int) ($b['silent_minutes'] ?? 0), is_array($roles) ? $roles : null);
            return $this->json(['ok' => true, 'settings' => $this->activity->getSettings()]);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['message' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            $this->logger->error('Sync activity: failed saving settings', ['context' => (string) $e]);
            return $this->json(['message' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /** Variables of a dictionary that can hold the agent details. */
    #[Route('/sync-activity/fields', name: 'syncActivityFields', methods: ['GET'])]
    public function fields(Request $request): Response {
        $this->denyAccessUnlessGranted(SettingsVoter::SETTINGS_WRITE);
        try {
            return $this->json($this->activity->fieldsPanel((int) $request->query->get('dictionary', 0)));
        } catch (\Throwable $e) {
            $this->logger->error('Sync activity: failed reading dictionary variables', ['context' => (string) $e]);
            return $this->json(['message' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/sync-activity/fields', name: 'syncActivitySaveFields', methods: ['POST'])]
    public function saveFields(Request $request): Response {
        $this->denyAccessUnlessGranted(SettingsVoter::SETTINGS_WRITE);
        try {
            $b = $this->body($request);
            $dict = (int) ($b['dictionary'] ?? 0);
            if (!empty($b['reset'])) {
                $this->activity->resetFields($dict);
            } else {
                $this->activity->saveFields($dict, is_array($b['fields'] ?? null) ? $b['fields'] : []);
            }
            return $this->json(['ok' => true] + $this->activity->fieldsPanel($dict));
        } catch (\InvalidArgumentException $e) {
            return $this->json(['message' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            $this->logger->error('Sync activity: failed saving dictionary variables', ['context' => (string) $e]);
            return $this->json(['message' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /** Project of a data dictionary: automatic, none, or a directory and its agent code variable. */
    #[Route('/sync-activity/link', name: 'syncActivityLink', methods: ['POST'])]
    public function saveLink(Request $request): Response {
        $this->denyAccessUnlessGranted(SettingsVoter::SETTINGS_WRITE);
        try {
            $b = $this->body($request);
            $auto = ($b['mode'] ?? 'auto') === 'auto';
            $dir = isset($b['directory']) && $b['directory'] !== '' && $b['directory'] !== null ? (int) $b['directory'] : null;
            $this->activity->saveLink((int) ($b['dictionary'] ?? 0), $auto, $dir, isset($b['item']) ? (string) $b['item'] : null);
            $this->activity->refresh(3.0);
            return $this->json(['ok' => true, 'projects' => $this->activity->projects()]);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['message' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            $this->logger->error('Sync activity: failed saving the project link', ['context' => (string) $e]);
            return $this->json(['message' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/sync-activity/device-label', name: 'syncActivityDeviceLabel', methods: ['POST'])]
    public function deviceLabel(Request $request): Response {
        $this->denyAccessUnlessGranted(SettingsVoter::SETTINGS_WRITE);
        try {
            $b = $this->body($request);
            $this->activity->setDeviceLabel((string) ($b['device'] ?? ''), (string) ($b['label'] ?? ''));
            return $this->json(['ok' => true]);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['message' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            $this->logger->error('Sync activity: failed saving device name', ['context' => (string) $e]);
            return $this->json(['message' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    // ---------------------------------------------------------------- helpers

    private function view(Request $request): string {
        $view = (string) $request->query->get('view', 'agents');
        if (!in_array($view, ['agents', 'devices', 'journal'], true)) {
            throw new \InvalidArgumentException('Unknown view.');
        }
        return $view;
    }

    private function filters(Request $request): array {
        $q = $request->query;
        $period = (string) $q->get('period', '7d');
        $status = (string) $q->get('status', '');
        return [
            'dictionary' => $q->get('dictionary') !== null && $q->get('dictionary') !== '' ? (int) $q->get('dictionary') : null,
            'project' => $q->get('project') !== null && $q->get('project') !== '' ? (int) $q->get('project') : null,
            'period' => in_array($period, ['today', '7d', '30d', 'all'], true) ? $period : '7d',
            'status' => isset(self::STATUS_ORDER[$status]) ? $status : null,
            'role' => $q->get('role') !== null && $q->get('role') !== '' ? (int) $q->get('role') : null,
            'q' => mb_substr(trim((string) $q->get('q', '')), 0, 100),
            'username' => mb_substr(trim((string) $q->get('username', '')), 0, 128),
            'device' => mb_substr(trim((string) $q->get('device', '')), 0, 64),
            'direction' => (string) $q->get('direction', ''),
        ];
    }

    private function sortRows(array &$rows, string $sort, string $dir): void {
        $key = match ($sort) {
            'name' => fn($r) => mb_strtolower(($r['full_name'] ?? '') !== '' ? $r['full_name'] : ($r['username'] ?? $r['label'] ?? $r['device'] ?? '')),
            'device' => fn($r) => mb_strtolower(($r['label'] ?? '') !== '' ? $r['label'] : ($r['device'] ?? '')),
            'last' => fn($r) => $r['last_time'] ?? -1,
            'syncs' => fn($r) => $r['syncs'] ?? 0,
            'cases' => fn($r) => $r['cases'] ?? 0,
            'devices' => fn($r) => isset($r['devices']) ? count($r['devices']) : count($r['users'] ?? []),
            // Most urgent first, then the oldest sync first.
            default => fn($r) => [self::STATUS_ORDER[$r['status']] ?? 9, -($r['last_time'] ?? 0)],
        };
        // Descending status: never, silent, late, up to date; oldest sync first.
        $mul = $dir === 'asc' ? 1 : -1;
        usort($rows, fn($a, $b) => $mul * ($key($a) <=> $key($b)));
    }

    private function body(Request $request): array {
        try {
            $b = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Invalid request.');
        }
        if (!is_array($b)) {
            throw new \InvalidArgumentException('Invalid request.');
        }
        return $b;
    }

    /**
     * JSON without the serializer, tolerant to invalid UTF-8 in case data
     * (a label or a value saved in another encoding must not turn the answer
     * into an HTTP 500).
     */
    protected function json($data, int $status = 200, array $headers = [], array $context = []): \Symfony\Component\HttpFoundation\JsonResponse {
        $response = \Symfony\Component\HttpFoundation\JsonResponse::fromJsonString(
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            $status, $headers);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
