<?php

namespace AppBundle\Service;

use AppBundle\CSPro\Dictionary\JsonDictionaryParser;
use AppBundle\CSPro\Dictionary\Parser as DictionaryTextParser;
use Psr\Log\LoggerInterface;

/**
 * Community layer: who synced, from which device, and when.
 *
 * CSWeb writes one row in cspro_sync_history for every synchronization of a
 * dictionary (account, device, dictionary, direction, time) but never shows
 * it. This service turns that history into a per-agent and per-device view
 * for field supervision, without any dependency on the breakout.
 *
 * To stay fast on large surveys, the history is read incrementally: only the
 * rows added since the previous pass (by revision, the primary key) are
 * aggregated into two small tables:
 *   - cspro_sync_activity_last : one row per account + device + dictionary
 *     (first and last sync, totals);
 *   - cspro_sync_activity_daily: the same per day, for the period counts.
 * The pages read those tables only. The pass runs from the page (short time
 * budget) and from the every-minute scheduler, under a MySQL named lock.
 *
 * Agent contact details come from the CSWeb account (cspro_users) and, when
 * the questionnaire has them, from the dictionary: the variables holding the
 * agent code, name, phone and supervisor are detected automatically (names,
 * labels, value sets, sample values) and can be corrected in the page. Only
 * the last case sent by each account + device is read.
 *
 * Every account that synchronized is listed; the tracked roles only decide
 * which accounts without any sync count as "never synced".
 *
 * Settings (status thresholds, tracked roles, dictionary variables, device
 * names) are kept in the database and edited in the page: no environment
 * variable.
 */
class SyncActivityService {

    public const STATUS_OK = 'ok';
    public const STATUS_LATE = 'late';
    public const STATUS_SILENT = 'silent';
    public const STATUS_NEVER = 'never';

    public const DEFAULT_LATE_MINUTES = 1440;     // 24 h
    public const DEFAULT_SILENT_MINUTES = 4320;   // 3 days
    public const ROLE_ADMINISTRATOR = 2;

    public const FIELD_ROLES = ['code', 'name', 'phone', 'supervisor'];

    private const T_SETTINGS = 'cspro_sync_activity_settings';
    private const T_LAST = 'cspro_sync_activity_last';
    private const T_DAILY = 'cspro_sync_activity_daily';
    private const T_CONTACTS = 'cspro_sync_activity_contacts';
    private const T_DEVICES = 'cspro_sync_activity_devices';
    private const T_DIRECTORY = 'cspro_sync_activity_directory';
    /** Share of a variable's values found in a directory to call it the agent code. */
    private const LINK_MIN_RATE = 0.6;
    private const LINK_SAMPLE = 200;
    private const LOCK = 'csweb_sync_activity';
    private const BATCH = 10000;
    private const SAMPLE_CASES = 20;
    /** History tables this size or smaller get their indexes from the page itself. */
    private const INLINE_INDEX_MAX_ROWS = 300000;

    private static bool $tablesReady = false;
    private static ?bool $indexesReady = null;
    private ?array $dictionaries = null;
    private array $dictCache = [];
    private ?array $settingsCache = null;

    public function __construct(private PdoHelper $pdo, private LoggerInterface $logger) {
    }

    // ------------------------------------------------------------------ setup

    public function ensureTables(): bool {
        if (self::$tablesReady) {
            return true;
        }
        $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        try {
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS `" . self::T_SETTINGS . "` (
                `name`  varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
                `value` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
                PRIMARY KEY (`name`)) $opts");
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS `" . self::T_LAST . "` (
                `username`          varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL,
                `device`            varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL,
                `dictionary_id`     int unsigned NOT NULL,
                `first_time`        int unsigned NOT NULL,
                `last_time`         int unsigned NOT NULL,
                `last_revision`     int unsigned NOT NULL,
                `last_put_revision` int unsigned NOT NULL DEFAULT 0,
                `syncs`             int unsigned NOT NULL DEFAULT 0,
                `cases`             int unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`username`, `device`, `dictionary_id`),
                KEY `device` (`device`),
                KEY `last_time` (`last_time`)) $opts");
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS `" . self::T_DAILY . "` (
                `day`           date NOT NULL,
                `username`      varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL,
                `device`        varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL,
                `dictionary_id` int unsigned NOT NULL,
                `syncs`         int unsigned NOT NULL DEFAULT 0,
                `cases`         int unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`day`, `username`, `device`, `dictionary_id`)) $opts");
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS `" . self::T_CONTACTS . "` (
                `username`      varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL,
                `device`        varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL,
                `dictionary_id` int unsigned NOT NULL,
                `revision`      int unsigned NOT NULL,
                `code`          varchar(255) COLLATE utf8mb4_unicode_ci NULL,
                `name`          varchar(255) COLLATE utf8mb4_unicode_ci NULL,
                `phone`         varchar(255) COLLATE utf8mb4_unicode_ci NULL,
                `supervisor`    varchar(255) COLLATE utf8mb4_unicode_ci NULL,
                PRIMARY KEY (`username`, `device`, `dictionary_id`)) $opts");
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS `" . self::T_DIRECTORY . "` (
                `dictionary_id` int unsigned NOT NULL,
                `code`          varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
                `raw_code`      varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
                `name`          varchar(255) COLLATE utf8mb4_unicode_ci NULL,
                `phone`         varchar(255) COLLATE utf8mb4_unicode_ci NULL,
                `supervisor`    varchar(255) COLLATE utf8mb4_unicode_ci NULL,
                `profile`       varchar(255) COLLATE utf8mb4_unicode_ci NULL,
                `unit`          varchar(255) COLLATE utf8mb4_unicode_ci NULL,
                `tablet`        varchar(255) COLLATE utf8mb4_unicode_ci NULL,
                PRIMARY KEY (`dictionary_id`, `code`)) $opts");
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS `" . self::T_DEVICES . "` (
                `device`        varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL,
                `label`         varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
                `modified_time` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`device`)) $opts");
            self::$tablesReady = true;
        } catch (\Throwable $e) {
            $this->logger->error('Sync activity tables unavailable: ' . $e->getMessage());
        }
        return self::$tablesReady;
    }

    /**
     * Indexes on cspro_sync_history (account, device, time). They also speed
     * up CSWeb's own "last sync of this device" lookup done at every sync.
     * Built online (no lock on the synchronizations). From a page request
     * they are only built on small tables; the scheduler builds them always.
     *
     * @return bool true when all indexes exist
     */
    public function ensureHistoryIndexes(bool $fromPage = true): bool {
        if (self::$indexesReady === true) {
            return true;
        }
        $wanted = [
            'csweb_sh_user_time'   => '`username`, `created_time`',
            'csweb_sh_device_time' => '`device`, `created_time`',
            'csweb_sh_time'        => '`created_time`',
        ];
        try {
            $have = $this->pdo->fetchCol(
                "SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cspro_sync_history'");
            $missing = array_diff_key($wanted, array_flip($have));
            if (!$missing) {
                return self::$indexesReady = true;
            }
            if ($fromPage) {
                $rows = (int) $this->pdo->fetchValue(
                    "SELECT TABLE_ROWS FROM information_schema.TABLES
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cspro_sync_history'");
                if ($rows > self::INLINE_INDEX_MAX_ROWS) {
                    return false;
                }
            }
            $parts = [];
            foreach ($missing as $name => $cols) {
                $parts[] = "ADD INDEX `$name` ($cols)";
            }
            $sql = 'ALTER TABLE `cspro_sync_history` ' . implode(', ', $parts);
            try {
                $this->pdo->exec($sql . ', ALGORITHM=INPLACE, LOCK=NONE');
            } catch (\Throwable $e) {
                // Older servers without online DDL options.
                $this->pdo->exec($sql);
            }
            $this->logger->info('Sync activity: indexes added to cspro_sync_history: ' . implode(', ', array_keys($missing)));
            return self::$indexesReady = true;
        } catch (\Throwable $e) {
            $this->logger->warning('Sync activity: could not add indexes to cspro_sync_history: ' . $e->getMessage());
            return false;
        }
    }

    // --------------------------------------------------------------- settings

    private function settingsAll(): array {
        if ($this->settingsCache === null) {
            $this->settingsCache = [];
            foreach ($this->pdo->fetchAll('SELECT `name`, `value` FROM `' . self::T_SETTINGS . '`') as $row) {
                $this->settingsCache[$row['name']] = json_decode($row['value'], true);
            }
        }
        return $this->settingsCache;
    }

    private function getSetting(string $name, $default = null) {
        $all = $this->settingsAll();
        return array_key_exists($name, $all) && $all[$name] !== null ? $all[$name] : $default;
    }

    private function putSetting(string $name, $value): void {
        $this->pdo->perform(
            'INSERT INTO `' . self::T_SETTINGS . '` (`name`, `value`) VALUES (:n, :v)
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
            ['n' => $name, 'v' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
        $this->settingsCache = null;
    }

    /** @return array{late_minutes:int, silent_minutes:int, tracked_roles:int[], tracked_roles_default:bool} */
    public function getSettings(): array {
        $this->ensureTables();
        $t = $this->getSetting('thresholds', []);
        $late = max(1, (int) ($t['late_minutes'] ?? self::DEFAULT_LATE_MINUTES));
        $silent = max($late + 1, (int) ($t['silent_minutes'] ?? self::DEFAULT_SILENT_MINUTES));
        $roles = $this->getSetting('tracked_roles');
        $default = !is_array($roles);
        if ($default) {
            // Every role except the technical ones (Administrator, and
            // Developer on 8.1): those accounts are not field agents.
            $roles = [];
            foreach ($this->pdo->fetchAll('SELECT `id`, `name` FROM `cspro_roles`') as $r) {
                if ((int) $r['id'] !== self::ROLE_ADMINISTRATOR && !in_array(strtolower(trim((string) $r['name'])), ['administrator', 'developer'], true)) {
                    $roles[] = (int) $r['id'];
                }
            }
        }
        return [
            'late_minutes' => $late,
            'silent_minutes' => $silent,
            'tracked_roles' => array_map('intval', $roles),
            'tracked_roles_default' => $default,
        ];
    }

    public function saveSettings(int $lateMinutes, int $silentMinutes, ?array $trackedRoles): void {
        $this->ensureTables();
        if ($lateMinutes < 1 || $lateMinutes > 525600) {
            throw new \InvalidArgumentException('"Late after" must be between 1 minute and 365 days.');
        }
        if ($silentMinutes <= $lateMinutes || $silentMinutes > 525600) {
            throw new \InvalidArgumentException('"Silent after" must be longer than "Late after" (and at most 365 days).');
        }
        $this->putSetting('thresholds', ['late_minutes' => $lateMinutes, 'silent_minutes' => $silentMinutes]);
        $this->putSetting('tracked_roles', $trackedRoles === null ? null : array_values(array_unique(array_map('intval', $trackedRoles))));
    }

    public function setDeviceLabel(string $device, string $label): void {
        $this->ensureTables();
        $device = trim($device);
        $label = trim(preg_replace('/\s+/u', ' ', $label));
        if ($device === '' || strlen($device) > 64) {
            throw new \InvalidArgumentException('Invalid device.');
        }
        if (mb_strlen($label) > 255) {
            throw new \InvalidArgumentException('The device name is limited to 255 characters.');
        }
        if ($label === '') {
            $this->pdo->perform('DELETE FROM `' . self::T_DEVICES . '` WHERE `device` = :d', ['d' => $device]);
        } else {
            $this->pdo->perform('INSERT INTO `' . self::T_DEVICES . '` (`device`, `label`) VALUES (:d, :l)
                                 ON DUPLICATE KEY UPDATE `label` = VALUES(`label`)', ['d' => $device, 'l' => $label]);
        }
    }

    // ----------------------------------------------------------- dictionaries

    /** @return array<int, array{id:int, name:string, label:string}> */
    public function dictionaries(): array {
        if ($this->dictionaries === null) {
            // 8.0 names the column dictionary_name, 8.1 names it name.
            $col = $this->pdo->fetchValue("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cspro_dictionaries'
                  AND COLUMN_NAME IN ('dictionary_name', 'name') ORDER BY COLUMN_NAME = 'dictionary_name' DESC LIMIT 1") ?: 'dictionary_name';
            $this->dictionaries = [];
            foreach ($this->pdo->fetchAll("SELECT `id`, `$col` AS name, `dictionary_label` AS label FROM `cspro_dictionaries` ORDER BY `dictionary_label`") as $r) {
                $this->dictionaries[(int) $r['id']] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'label' => (string) $r['label']];
            }
        }
        return $this->dictionaries;
    }

    private function dictTable(int $dictId): ?string {
        $name = $this->dictionaries()[$dictId]['name'] ?? null;
        return ($name !== null && preg_match('/^[A-Za-z0-9_]+$/', $name)) ? $name : null;
    }

    /** Parsed dictionary and a hash of its definition (null when unreadable). */
    private function loadDictionary(int $dictId): ?array {
        if (array_key_exists($dictId, $this->dictCache)) {
            return $this->dictCache[$dictId];
        }
        $this->dictCache[$dictId] = null;
        try {
            $text = $this->pdo->fetchValue('SELECT `dictionary_full_content` FROM `cspro_dictionaries` WHERE `id` = :id', ['id' => $dictId]);
            if (is_string($text) && $text !== '') {
                $parser = JsonDictionaryParser::isValidJSON($text) ? new JsonDictionaryParser() : new DictionaryTextParser();
                $this->dictCache[$dictId] = ['dict' => $parser->parseDictionary($text), 'hash' => md5($text)];
            }
        } catch (\Throwable $e) {
            $this->logger->warning("Sync activity: dictionary $dictId could not be read: " . $e->getMessage());
        }
        return $this->dictCache[$dictId];
    }

    // ---------------------------------------------------- incremental refresh

    /**
     * Aggregates the synchronizations added since the previous pass, then
     * reads the agent details of the accounts and devices that sent cases.
     *
     * @return array{caught_up:bool, pending:int, busy:bool}
     */
    public function refresh(float $budgetSeconds = 2.0): array {
        $started = microtime(true);
        $state = ['caught_up' => true, 'pending' => 0, 'busy' => false];
        if (!$this->ensureTables()) {
            return $state;
        }
        if ((int) $this->pdo->fetchValue("SELECT GET_LOCK('" . self::LOCK . "', 0)") !== 1) {
            $state['busy'] = true;
            $state['pending'] = $this->pendingRows();
            $state['caught_up'] = $state['pending'] === 0;
            return $state;
        }
        try {
            $last = (int) $this->getSetting('last_revision', 0);
            $max = (int) $this->pdo->fetchValue('SELECT COALESCE(MAX(`revision`), 0) FROM `cspro_sync_history`');
            if ($max < $last) {
                // History emptied or restored from an older backup: start over.
                $this->resetAggregates();
                $last = 0;
            }
            while ($last < $max && (microtime(true) - $started) < $budgetSeconds) {
                $last = $this->aggregateBatch($last);
            }
            if ((microtime(true) - $started) < $budgetSeconds) {
                $this->refreshDirectories();
                $this->refreshLinks($started, $budgetSeconds);
            }
            if ((microtime(true) - $started) < $budgetSeconds) {
                // Agent details are secondary: at most half of the time budget.
                $this->refreshContacts(microtime(true), max(0.2, ($budgetSeconds - (microtime(true) - $started)) / 2));
            }
            $state['pending'] = $max > $last ? (int) $this->pdo->fetchValue(
                'SELECT COUNT(*) FROM `cspro_sync_history` WHERE `revision` > :r', ['r' => $last]) : 0;
            $state['caught_up'] = $state['pending'] === 0;
        } catch (\Throwable $e) {
            $this->logger->error('Sync activity refresh failed: ' . $e->getMessage(), ['context' => (string) $e]);
        } finally {
            $this->pdo->fetchValue("SELECT RELEASE_LOCK('" . self::LOCK . "')");
        }
        return $state;
    }

    private function pendingRows(): int {
        $last = (int) $this->getSetting('last_revision', 0);
        return (int) $this->pdo->fetchValue('SELECT COUNT(*) FROM `cspro_sync_history` WHERE `revision` > :r', ['r' => $last]);
    }

    private function resetAggregates(): void {
        foreach ([self::T_LAST, self::T_DAILY, self::T_CONTACTS] as $t) {
            $this->pdo->exec("DELETE FROM `$t`");
        }
        $this->putSetting('last_revision', 0);
    }

    /** Aggregates up to BATCH history rows after $after; returns the new position. */
    private function aggregateBatch(int $after): int {
        $rows = $this->pdo->fetchAll(
            'SELECT `revision`, COALESCE(`username`, \'\') AS username, `device`, `dictionary_id`, `direction`,
                    UNIX_TIMESTAMP(`created_time`) AS ts, DATE(`created_time`) AS day
               FROM `cspro_sync_history` WHERE `revision` > :r ORDER BY `revision` LIMIT ' . self::BATCH,
            ['r' => $after]);
        if (!$rows) {
            return $after;
        }
        $newLast = (int) end($rows)['revision'];

        // Cases written by each synchronization: a case keeps the revision of
        // the synchronization that sent it last.
        $byDict = [];
        foreach ($rows as $r) {
            $d = (int) $r['dictionary_id'];
            $rev = (int) $r['revision'];
            $byDict[$d] = [min($byDict[$d][0] ?? PHP_INT_MAX, $rev), max($byDict[$d][1] ?? 0, $rev)];
        }
        $cases = [];
        foreach ($byDict as $d => [$lo, $hi]) {
            $table = $this->dictTable($d);
            if ($table === null) {
                continue;
            }
            try {
                foreach ($this->pdo->fetchAll("SELECT `revision`, COUNT(*) AS n FROM `$table`
                        WHERE `revision` BETWEEN :lo AND :hi GROUP BY `revision`", ['lo' => $lo, 'hi' => $hi]) as $c) {
                    $cases[(int) $c['revision']] = (int) $c['n'];
                }
            } catch (\Throwable $e) {
                // Dictionary table missing: no case counts for it.
            }
        }

        $last = [];
        $daily = [];
        foreach ($rows as $r) {
            $rev = (int) $r['revision'];
            $n = $cases[$rev] ?? 0;
            $ts = (int) $r['ts'];
            $k = $r['username'] . "\0" . $r['device'] . "\0" . $r['dictionary_id'];
            if (!isset($last[$k])) {
                $last[$k] = [$r['username'], $r['device'], (int) $r['dictionary_id'], $ts, $ts, $rev, 0, 0, 0];
            }
            $l = &$last[$k];
            $l[3] = min($l[3], $ts);
            $l[4] = max($l[4], $ts);
            $l[5] = max($l[5], $rev);
            if ($n > 0) {
                $l[6] = max($l[6], $rev);
            }
            $l[7]++;
            $l[8] += $n;
            unset($l);
            $dk = $r['day'] . "\0" . $k;
            $daily[$dk] ??= [$r['day'], $r['username'], $r['device'], (int) $r['dictionary_id'], 0, 0];
            $daily[$dk][4]++;
            $daily[$dk][5] += $n;
        }

        $this->pdo->beginTransaction();
        try {
            foreach (array_chunk(array_values($last), 500) as $chunk) {
                $this->pdo->perform('INSERT INTO `' . self::T_LAST . '`
                    (`username`, `device`, `dictionary_id`, `first_time`, `last_time`, `last_revision`, `last_put_revision`, `syncs`, `cases`)
                    VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?)')) . '
                    ON DUPLICATE KEY UPDATE
                      `first_time` = LEAST(`first_time`, VALUES(`first_time`)),
                      `last_time` = GREATEST(`last_time`, VALUES(`last_time`)),
                      `last_revision` = GREATEST(`last_revision`, VALUES(`last_revision`)),
                      `last_put_revision` = GREATEST(`last_put_revision`, VALUES(`last_put_revision`)),
                      `syncs` = `syncs` + VALUES(`syncs`),
                      `cases` = `cases` + VALUES(`cases`)', array_merge(...$chunk));
            }
            foreach (array_chunk(array_values($daily), 500) as $chunk) {
                $this->pdo->perform('INSERT INTO `' . self::T_DAILY . '`
                    (`day`, `username`, `device`, `dictionary_id`, `syncs`, `cases`)
                    VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?)')) . '
                    ON DUPLICATE KEY UPDATE `syncs` = `syncs` + VALUES(`syncs`), `cases` = `cases` + VALUES(`cases`)',
                    array_merge(...$chunk));
            }
            $this->pdo->perform('INSERT INTO `' . self::T_SETTINGS . '` (`name`, `value`) VALUES (\'last_revision\', :v)
                ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', ['v' => (string) $newLast]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $this->settingsCache = null;
        return $newLast;
    }

    /** Reads the agent details of the last case sent by each account + device. */
    private function refreshContacts(float $started, float $budget): void {
        $mappings = [];
        $links = [];
        $todo = $this->pdo->fetchAll('SELECT l.`username`, l.`device`, l.`dictionary_id`, l.`last_put_revision`
              FROM `' . self::T_LAST . '` l
              LEFT JOIN `' . self::T_CONTACTS . '` c
                ON c.`username` = l.`username` AND c.`device` = l.`device` AND c.`dictionary_id` = l.`dictionary_id`
             WHERE l.`last_put_revision` > 0 AND (c.`revision` IS NULL OR c.`revision` < l.`last_put_revision`)
             ORDER BY l.`last_time` DESC LIMIT 2000');
        foreach ($todo as $row) {
            if ((microtime(true) - $started) >= $budget) {
                return;
            }
            $dictId = (int) $row['dictionary_id'];
            $mappings[$dictId] ??= $this->effectiveFields($dictId);
            $links[$dictId] ??= $this->linkOf($dictId);
            $values = ['code' => null, 'name' => null, 'phone' => null, 'supervisor' => null];
            $fields = $mappings[$dictId]['fields'] ?? [];
            $linkItem = $links[$dictId]['item'] ?? null;
            if ($links[$dictId]['directory'] === $dictId) {
                // A directory's cases describe agents, not who sent them (often
                // an administrator loading the list): nothing to read.
                $fields = [];
                $linkItem = null;
            }
            if (array_filter($fields) || $linkItem !== null) {
                $case = $this->readCaseAtRevision($dictId, (int) $row['last_put_revision']);
                if ($case !== null) {
                    $values = $this->extractAgentValues($dictId, $case, $fields);
                    // The variable whose values are the codes of the project's
                    // directory is the agent code, whatever its name.
                    if ($linkItem !== null) {
                        $cand = $this->candidateItems($this->loadDictionary($dictId)['dict'])[$linkItem] ?? null;
                        $v = $cand !== null ? self::valueIn($case, $cand) : null;
                        if ($v !== null) {
                            $values['code'] = $v;
                        }
                    }
                }
            }
            $this->pdo->perform('INSERT INTO `' . self::T_CONTACTS . '`
                (`username`, `device`, `dictionary_id`, `revision`, `code`, `name`, `phone`, `supervisor`)
                VALUES (:u, :d, :i, :r, :code, :name, :phone, :sup)
                ON DUPLICATE KEY UPDATE `revision` = VALUES(`revision`), `code` = VALUES(`code`), `name` = VALUES(`name`),
                                        `phone` = VALUES(`phone`), `supervisor` = VALUES(`supervisor`)', [
                'u' => $row['username'], 'd' => $row['device'], 'i' => $dictId, 'r' => (int) $row['last_put_revision'],
                'code' => $this->clip($values['code']), 'name' => $this->clip($values['name']),
                'phone' => $this->clip($values['phone']), 'sup' => $this->clip($values['supervisor']),
            ]);
        }
    }

    private function clip($v): ?string {
        if ($v === null) {
            return null;
        }
        $v = trim((string) $v);
        return $v === '' ? null : mb_substr($v, 0, 255);
    }

    /** Decoded JSON questionnaire of one case written at $revision, or null. */
    private function readCaseAtRevision(int $dictId, int $revision): ?array {
        $table = $this->dictTable($dictId);
        if ($table === null) {
            return null;
        }
        try {
            $blob = $this->pdo->fetchValue("SELECT `questionnaire` FROM `$table` WHERE `revision` = :r AND `deleted` = 0 LIMIT 1", ['r' => $revision]);
            return $blob === false || $blob === null ? null : $this->decodeQuestionnaire($blob);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function decodeQuestionnaire($blob): ?array {
        $text = @gzuncompress(substr((string) $blob, 4));
        if ($text === false) {
            return null;
        }
        $json = json_decode($text, true);
        return is_array($json) ? $json : null;
    }

    /** @return array[] decoded questionnaires of the latest cases of a dictionary */
    private function sampleCases(int $dictId, int $n = self::SAMPLE_CASES): array {
        $table = $this->dictTable($dictId);
        if ($table === null) {
            return [];
        }
        try {
            $out = [];
            foreach ($this->pdo->fetchCol("SELECT `questionnaire` FROM `$table` WHERE `deleted` = 0 ORDER BY `revision` DESC LIMIT " . (int) $n) as $blob) {
                $q = $this->decodeQuestionnaire($blob);
                if ($q !== null) {
                    $out[] = $q;
                }
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    // ------------------------------------------------- agent variable mapping

    /**
     * Items that can identify the agent: id items and items of records that
     * occur once per case, not repeated. Keyed by upper-case item name.
     *
     * @return array<string, array{item:object, record:?string, id:bool, label:string, position:int}>
     */
    private function candidateItems(object $dict): array {
        $out = [];
        $levels = $dict->getLevels();
        if (!$levels) {
            return $out;
        }
        $level = $levels[0];
        $pos = 0;
        foreach ($level->getIdItems() ?? [] as $item) {
            $out[strtoupper($item->getName())] = ['item' => $item, 'record' => null, 'id' => true, 'repeated' => false, 'label' => self::utf8((string) $item->getLabel()), 'position' => $pos++];
        }
        // Records that occur once first; then records allowed to repeat (a
        // registry record declared with several occurrences but filled once):
        // their first occurrence is read.
        $records = $level->getRecords() ?? [];
        usort($records, fn($a, $b) => ((int) $a->getMaxRecords() === 1 ? 0 : 1) <=> ((int) $b->getMaxRecords() === 1 ? 0 : 1));
        foreach ($records as $record) {
            $repeated = (int) $record->getMaxRecords() !== 1;
            foreach ($record->getItems() ?? [] as $item) {
                if ((int) $item->getOccurrences() > 1) {
                    continue;
                }
                $out[strtoupper($item->getName())] ??= ['item' => $item, 'record' => strtoupper($record->getName()), 'id' => false,
                    'repeated' => $repeated, 'label' => self::utf8((string) $item->getLabel()), 'position' => $pos++];
            }
        }
        return $out;
    }

    /** Valid UTF-8 (labels or values saved in Windows-1252 are converted). */
    private static function utf8(string $s): string {
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }

    private static function norm(string $s): string {
        $s = mb_strtoupper($s, 'UTF-8');
        $s = strtr($s, ['É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Î' => 'I', 'Ï' => 'I',
            'Ô' => 'O', 'Ö' => 'O', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ç' => 'C', 'Ã' => 'A', 'Õ' => 'O', 'Á' => 'A', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);
        return preg_replace('/[^A-Z0-9]+/', ' ', $s);
    }

    /** Words of an item name (ENQ_NOM2 → ENQ NOM) and of its label. */
    private static function tokens(string $name, string $label): array {
        $n = self::norm(preg_replace('/([a-z])([A-Z])/', '$1 $2', $name));
        $n = preg_replace('/(\d+)/', ' ', $n);
        $words = array_filter(explode(' ', $n . ' ' . self::norm($label)));
        return array_values(array_unique($words));
    }

    private const W_AGENT = ['ENQ', 'ENQUETEUR', 'ENQUETEURS', 'ENQUETRICE', 'AGENT', 'AGT', 'AR', 'RECENSEUR', 'RECENSEURS', 'RECENSEMENT_AGENT',
        'INTERVIEWER', 'INTERV', 'INTVW', 'ENUMERATOR', 'ENUM', 'OPERATEUR', 'OPERATOR', 'COLLECTEUR', 'ENTREVISTADOR', 'ENTREVISTADORA',
        'RECENSEADOR', 'INQUIRIDOR', 'ENCUESTADOR', 'INT', 'ENQR', 'EMPADRONADOR',
        // Login dictionaries of CSPro applications: USER_LOGIN, USER_NAME, USER_PHONE…
        'USER', 'USERS', 'USR', 'UTILISATEUR', 'UTILISATEURS', 'LOGIN', 'USAGER', 'AGENTS'];
    private const W_SUPERVISOR = ['SUP', 'SUPERV', 'SUPERVISEUR', 'SUPERVISEURE', 'SUPERVISOR', 'SUPERVISORA', 'CHEF', 'CE', 'CONTROLEUR',
        'CONTROLLER', 'CONTROLADOR', 'TEAMLEADER', 'TL', 'LEADER', 'CHEFEQUIPE'];
    private const W_NAME = ['NOM', 'NAME', 'NOME', 'PRENOM', 'PRENOMS', 'FULLNAME'];
    private const W_CODE = ['CODE', 'COD', 'CODIGO', 'ID', 'IDENT', 'IDENTIFIANT', 'NUM', 'NUMERO', 'NO', 'MATRICULE', 'N', 'LOGIN'];
    /**
     * Never the agent's code, name or phone: passwords, counts, types,
     * dates, places, e-mail, and other people (trainer, household head,
     * respondent).
     */
    private const W_EXCLUDE = ['PASS', 'PASSE', 'PASSWORD', 'PWD', 'MDP', 'PIN', 'SECRET',
        'NBRE', 'NOMBRE', 'NB', 'NBR', 'TOTAL', 'COUNT', 'EFFECTIF',
        'TYPE', 'STATUT', 'STATUS', 'ETAT', 'DATE', 'HEURE', 'TIME', 'LAST', 'DERNIERE', 'CONNEXION', 'CONNECT', 'LASTCONNECT',
        'ZONE', 'REGION', 'DEPARTMENT', 'DEPARTEMENT', 'COMMUNE', 'INFO', 'EMAIL', 'MAIL', 'ADRESSE', 'ADDRESS',
        'FORMATEUR', 'TRAINER', 'MENAGE', 'HOUSEHOLD', 'REPONDANT', 'RESPONDENT', 'ENQUETE', 'CM',
        'ACCES', 'ACCESS', 'TABLETTE', 'TABLET', 'DEVICE', 'APPAREIL', 'FORMATION', 'SYNCHRO', 'SYNC', 'ACTIF', 'ACTIVE',
        'PAYS', 'COUNTRY', 'UTE', 'SITE', 'PROFIL', 'PROFILE', 'ROLE'];
    private const W_PHONE = ['TEL', 'TELEPHONE', 'TELEFONE', 'TELEFONO', 'PHONE', 'PORTABLE', 'CELL', 'CELLULAR', 'MOBILE', 'GSM', 'CONTACT', 'CEL'];

    private static function has(array $tokens, array $words): bool {
        return (bool) array_intersect($tokens, $words);
    }

    /** Label phrases that name the agent even when no single word does. */
    private static function labelMentionsAgent(string $label): bool {
        $l = self::norm($label);
        return (bool) preg_match('/\b(AGENT RECENSEUR|AGENT ENQUETEUR|NOM DE L ENQUETEUR|CODE ENQUETEUR|INTERVIEWER|ENUMERATOR)\b/', $l);
    }

    private static function labelMentionsSupervisor(string $label): bool {
        return (bool) preg_match('/\b(CHEF D EQUIPE|CHEF EQUIPE|TEAM LEADER|SUPERVIS)/', self::norm($label));
    }

    /** Value of an item in a decoded questionnaire (case-insensitive keys). */
    private static function valueIn(array $case, array $cand): ?string {
        $name = strtoupper($cand['item']->getName());
        $scope = $cand['record'] === null ? ($case['id'] ?? $case['ID'] ?? null) : self::ci($case, $cand['record']);
        if (!is_array($scope)) {
            return null;
        }
        if (array_is_list($scope)) {
            $scope = $scope[0] ?? null;
            if (!is_array($scope)) {
                return null;
            }
        }
        $v = self::ci($scope, $name);
        if (is_array($v)) {
            $v = $v[0] ?? null;
        }
        if ($v === null || is_array($v)) {
            return null;
        }
        $v = trim(self::utf8((string) $v));
        return $v === '' ? null : $v;
    }

    private static function ci(array $a, string $key) {
        if (array_key_exists($key, $a)) {
            return $a[$key];
        }
        foreach ($a as $k => $v) {
            if (is_string($k) && strcasecmp($k, $key) === 0) {
                return $v;
            }
        }
        return null;
    }

    /**
     * Value sets and values as objects. Some dictionaries (converted from
     * older versions) carry them as plain arrays: those are skipped rather
     * than stopping the whole refresh.
     */
    private static function valueSetsOf(object $item): array {
        try {
            return array_values(array_filter((array) ($item->getValueSets() ?? []), 'is_object'));
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function valuesOf(object $vs): array {
        try {
            return array_values(array_filter((array) ($vs->getValues() ?? []), fn($v) => is_object($v) && method_exists($v, 'getValuePairs')));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Label of $value in the item's value set, if any. */
    private static function valueLabel(object $item, string $value): ?string {
        foreach (self::valueSetsOf($item) as $vs) {
            foreach (self::valuesOf($vs) as $val) {
                foreach ($val->getValuePairs() ?? [] as $pair) {
                    if (!is_object($pair)) {
                        continue;
                    }
                    $from = trim((string) $pair->getFrom());
                    $to = trim((string) $pair->getTo());
                    if ($from === '') {
                        continue;
                    }
                    $match = $to === '' ? ($from === $value || (is_numeric($from) && is_numeric($value) && (float) $from === (float) $value))
                        : (is_numeric($value) && (float) $value >= (float) $from && (float) $value <= (float) $to);
                    if ($match) {
                        $label = trim((string) $val->getLabel());
                        return $label === '' ? null : $label;
                    }
                }
            }
        }
        return null;
    }

    /** Number of values of the item's first value set that carry a label. */
    private static function labelledValues(object $item): int {
        $sets = self::valueSetsOf($item);
        if (!$sets) {
            return 0;
        }
        $n = 0;
        foreach (self::valuesOf(reset($sets)) as $val) {
            if (trim((string) $val->getLabel()) !== '' && !$val->getSpecial()) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Automatic detection: scores each candidate item for each role from its
     * name, label, place in the dictionary, value set and sample values.
     *
     * @return array<string, array{item:?string, score:int, reason:string}>
     */
    public function detectFields(int $dictId): array {
        $result = array_fill_keys(self::FIELD_ROLES, ['item' => null, 'score' => 0, 'reason' => '']);
        $loaded = $this->loadDictionary($dictId);
        if ($loaded === null) {
            return $result;
        }
        try {
            $cands = $this->candidateItems($loaded['dict']);
        } catch (\Throwable $e) {
            $this->logger->warning("Sync activity: variables of dictionary $dictId could not be listed: " . $e->getMessage());
            return $result;
        }
        $samples = $this->sampleCases($dictId);
        // A dictionary whose name or label is about agents / users (a registry
        // such as PRAPS2_UTILISATEURS "agents et superviseurs"): its code and
        // name variables are the agent's even without "agent" in their names.
        $dict = $loaded['dict'];
        $dictTokens = self::tokens((string) $dict->getName(), self::utf8((string) $dict->getLabel()));
        $registry = self::has($dictTokens, self::W_AGENT);
        foreach ($cands as $name => $c) {
          try {
            $t = self::tokens($name, $c['label']);
            $agent = self::has($t, self::W_AGENT) || self::labelMentionsAgent($c['label']) || $registry;
            $sup = self::has($t, self::W_SUPERVISOR) || self::labelMentionsSupervisor($c['label']);
            $isName = self::has($t, self::W_NAME);
            $isCode = self::has($t, self::W_CODE);
            $isPhone = self::has($t, self::W_PHONE);
            if (self::has($t, self::W_EXCLUDE)) {
                continue;
            }
            $alpha = $c['item']->isAlpha();
            $labelled = self::labelledValues($c['item']);

            $values = [];
            foreach ($samples as $s) {
                $v = self::valueIn($s, $c);
                if ($v !== null) {
                    $values[] = $v;
                }
            }
            $filled = count($values);
            $phoneLike = $filled ? count(array_filter($values, fn($v) => preg_match('/^\+?[\d\s.\-()]{8,20}$/', $v) && strlen(preg_replace('/\D/', '', $v)) >= 8 && strlen(preg_replace('/\D/', '', $v)) <= 15)) / $filled : 0;
            $textLike = $filled ? count(array_filter($values, fn($v) => preg_match('/\p{L}{2,}/u', $v))) / $filled : 0;
            $distinct = $filled ? count(array_unique($values)) / $filled : 1;
            $bonus = ($c['id'] ? 2 : 0) + ($filled ? 1 : 0) - (!empty($c['repeated']) ? 1 : 0);

            // Agent / supervisor phone: never a respondent's phone.
            if ($isPhone && ($agent || $sup) && !$sup) {
                $score = 10 + $bonus + ($phoneLike >= 0.6 ? 5 : ($filled ? -6 : 0));
                $this->keepBest($result, 'phone', $name, $score, 'name/label + phone-like values');
            }
            if ($agent && !$sup && $isName && !$isPhone) {
                $score = 10 + $bonus + ($alpha ? 3 : -4) + ($textLike >= 0.6 ? 3 : ($filled ? -4 : 0));
                $this->keepBest($result, 'name', $name, $score, 'name/label mention the agent name');
            }
            if ($agent && !$sup && !$isPhone && (!$isName || $isCode)) {
                $score = 9 + $bonus + ($isCode ? 2 : 0) + ($labelled >= 3 ? 3 : 0) + ($filled && $distinct < 1 ? 1 : 0) + ($alpha && $textLike >= 0.6 ? -3 : 0);
                $this->keepBest($result, 'code', $name, $score, $labelled >= 3 ? 'agent code with a value set of names' : 'name/label mention the agent code');
            }
            if ($sup && !$isPhone) {
                $score = 9 + $bonus + ($isName ? 2 : 0) + ($labelled >= 3 ? 2 : 0);
                $this->keepBest($result, 'supervisor', $name, $score, 'name/label mention the supervisor / team leader');
            }
          } catch (\Throwable $e) {
            $this->logger->warning("Sync activity: variable $name of dictionary $dictId skipped: " . $e->getMessage());
          }
        }
        foreach ($result as $role => $r) {
            if ($r['score'] < 10) {
                $result[$role] = ['item' => null, 'score' => 0, 'reason' => ''];
            }
        }
        return $result;
    }

    private function keepBest(array &$result, string $role, string $item, int $score, string $reason): void {
        if ($score > $result[$role]['score']) {
            $result[$role] = ['item' => $item, 'score' => $score, 'reason' => $reason];
        }
    }

    /**
     * Variables used for a dictionary: the validated ones when an
     * administrator confirmed them, else the detected ones. Detection is
     * re-run when the dictionary changes; validated choices are kept as long
     * as the variable still exists.
     *
     * @return array{fields: array<string,?string>, validated:bool, detected: array<string,?string>}
     */
    /**
     * Version of the detection rules. A detection saved by older rules is
     * redone after an update, so improvements reach existing servers.
     */
    private const DETECTION_RULES = 2;

    public function effectiveFields(int $dictId): array {
        $loaded = $this->loadDictionary($dictId);
        $none = array_fill_keys(self::FIELD_ROLES, null);
        if ($loaded === null) {
            return ['fields' => $none, 'validated' => false, 'detected' => $none];
        }
        $key = 'fields:' . $dictId;
        $saved = $this->getSetting($key, []);
        if (($saved['hash'] ?? null) !== $loaded['hash'] || !isset($saved['detected']) || ($saved['rules'] ?? 1) !== self::DETECTION_RULES) {
            $detected = array_map(fn($r) => $r['item'], $this->detectFields($dictId));
            $cands = $this->candidateItems($loaded['dict']);
            $validated = [];
            foreach (($saved['validated_fields'] ?? []) as $role => $item) {
                $validated[$role] = ($item !== null && isset($cands[strtoupper($item)])) ? strtoupper($item) : null;
            }
            $saved = ['hash' => $loaded['hash'], 'rules' => self::DETECTION_RULES, 'detected' => $detected,
                      'validated' => (bool) ($saved['validated'] ?? false) && $validated, 'validated_fields' => $validated];
            $this->putSetting($key, $saved);
            $this->pdo->perform('DELETE FROM `' . self::T_CONTACTS . '` WHERE `dictionary_id` = :d', ['d' => $dictId]);
        }
        $fields = $saved['validated'] ? array_merge($none, $saved['validated_fields']) : array_merge($none, $saved['detected']);
        return ['fields' => $fields, 'validated' => (bool) $saved['validated'], 'detected' => array_merge($none, $saved['detected'])];
    }

    /** Variables chosen by an administrator (null values: none). */
    public function saveFields(int $dictId, array $fields): void {
        $loaded = $this->loadDictionary($dictId);
        if ($loaded === null) {
            throw new \InvalidArgumentException('Unknown dictionary.');
        }
        $cands = $this->candidateItems($loaded['dict']);
        $clean = [];
        foreach (self::FIELD_ROLES as $role) {
            $item = isset($fields[$role]) && $fields[$role] !== '' ? strtoupper((string) $fields[$role]) : null;
            if ($item !== null && !isset($cands[$item])) {
                throw new \InvalidArgumentException("Variable $item is not a single-occurrence item of this dictionary.");
            }
            $clean[$role] = $item;
        }
        $this->effectiveFields($dictId);
        $key = 'fields:' . $dictId;
        $saved = $this->getSetting($key, []);
        $saved['validated'] = true;
        $saved['validated_fields'] = $clean;
        $this->putSetting($key, $saved);
        $this->pdo->perform('DELETE FROM `' . self::T_CONTACTS . '` WHERE `dictionary_id` = :d', ['d' => $dictId]);
    }

    /** Back to automatic detection for a dictionary. */
    public function resetFields(int $dictId): void {
        $key = 'fields:' . $dictId;
        $saved = $this->getSetting($key, []);
        $saved['validated'] = false;
        $saved['validated_fields'] = [];
        unset($saved['detected']); // detect again with the current values
        $this->putSetting($key, $saved);
        $this->pdo->perform('DELETE FROM `' . self::T_CONTACTS . '` WHERE `dictionary_id` = :d', ['d' => $dictId]);
    }

    /**
     * For the settings panel: candidate variables with label and an example
     * value, plus the current choice per role.
     */
    public function fieldsPanel(int $dictId): array {
        $loaded = $this->loadDictionary($dictId);
        if ($loaded === null) {
            return ['candidates' => [], 'fields' => array_fill_keys(self::FIELD_ROLES, null), 'validated' => false, 'detected' => array_fill_keys(self::FIELD_ROLES, null)];
        }
        $samples = $this->sampleCases($dictId, 5);
        $cands = [];
        foreach ($this->candidateItems($loaded['dict']) as $name => $c) {
            $example = null;
            foreach ($samples as $s) {
                $example = self::valueIn($s, $c);
                if ($example !== null) {
                    $lbl = self::valueLabel($c['item'], $example);
                    $example = $lbl !== null ? "$example = $lbl" : $example;
                    break;
                }
            }
            $cands[] = ['name' => $name, 'label' => $c['label'], 'id' => $c['id'], 'example' => $example !== null ? mb_substr($example, 0, 80) : null];
        }
        $eff = $this->effectiveFields($dictId);
        return ['candidates' => $cands] + $eff;
    }

    /** Agent details read from one case with the given variables. */
    private function extractAgentValues(int $dictId, array $case, array $fields): array {
        $out = array_fill_keys(self::FIELD_ROLES, null);
        $loaded = $this->loadDictionary($dictId);
        if ($loaded === null) {
            return $out;
        }
        $cands = $this->candidateItems($loaded['dict']);
        foreach ($fields as $role => $item) {
            if ($item === null || !isset($cands[$item])) {
                continue;
            }
            $v = self::valueIn($case, $cands[$item]);
            if ($v === null) {
                continue;
            }
            $label = self::valueLabel($cands[$item]['item'], $v);
            if ($role === 'code') {
                $out['code'] = $v;
                $codeLabel = $label;
            } elseif ($role === 'supervisor') {
                $out['supervisor'] = $label ?? $v;
            } else {
                $out[$role] = $role === 'name' ? ($label ?? $v) : $v;
            }
        }
        // No name in the case: the label of the agent code in its value set.
        if ($out['name'] === null && isset($codeLabel)) {
            $out['name'] = $codeLabel;
        }
        return $out;
    }

    // ------------------------------------------------------------ projects

    /** Code as compared between dictionaries: trimmed, numbers without leading zeros. */
    private static function normCode(string $v): string {
        $v = mb_strtolower(trim($v));
        if ($v !== '' && ctype_digit($v)) {
            $v = ltrim($v, '0');
            return $v === '' ? '0' : $v;
        }
        return $v;
    }

    /**
     * A directory dictionary describes the agents: each case is an agent, its
     * code is a case id item and it has a name variable (PRAPS2_UTILISATEURS,
     * a login dictionary…). Returns [code item, fields] or null.
     */
    private function directorySpec(int $dictId): ?array {
        $loaded = $this->loadDictionary($dictId);
        if ($loaded === null) {
            return null;
        }
        $eff = $this->effectiveFields($dictId);
        $cands = $this->candidateItems($loaded['dict']);
        $code = $eff['fields']['code'] ?? null;
        if ($code === null || !isset($cands[$code]) || !$cands[$code]['id'] || ($eff['fields']['name'] ?? null) === null) {
            return null;
        }
        // One case per agent: the code is the whole case id, or the
        // dictionary is named for agents / users. A survey whose case id
        // contains the agent code among other ids is not a directory.
        $dict = $loaded['dict'];
        $idCount = count(array_filter($cands, fn($c) => $c['id']));
        $named = self::has(self::tokens((string) $dict->getName(), self::utf8((string) $dict->getLabel())), self::W_AGENT);
        if ($idCount !== 1 && !$named) {
            return null;
        }
        // Extra details shown with the agent: profile, territorial unit, tablet.
        $extra = ['profile' => null, 'unit' => null, 'tablet' => null];
        foreach ($cands as $name => $c) {
            $t = self::tokens($name, $c['label']);
            if ($extra['profile'] === null && self::has($t, ['PROFIL', 'PROFILE', 'ROLE', 'FONCTION', 'POSTE'])) {
                $extra['profile'] = $name;
            } elseif ($extra['unit'] === null && self::has($t, ['UTE', 'SITE', 'ZONE', 'REGION', 'DEPARTEMENT', 'DEPARTMENT', 'COMMUNE', 'DISTRICT', 'CERCLE', 'PROVINCE'])) {
                $extra['unit'] = $name;
            } elseif ($extra['tablet'] === null && self::has($t, ['TABLETTE', 'TABLET', 'DEVICE', 'APPAREIL'])) {
                $extra['tablet'] = $name;
            }
        }
        return ['code' => $code, 'fields' => $eff['fields'], 'extra' => $extra];
    }

    /** Ids of the directory dictionaries of this server. */
    public function directories(): array {
        $out = [];
        foreach (array_keys($this->dictionaries()) as $id) {
            if ($this->directorySpec($id) !== null) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** Re-reads a directory when its cases changed (revision). */
    private function refreshDirectories(): void {
        $known = $this->directories();
        foreach ($known as $dirId) {
            $table = $this->dictTable($dirId);
            if ($table === null) {
                continue;
            }
            try {
                $rev = (int) $this->pdo->fetchValue("SELECT COALESCE(MAX(`revision`), 0) + COUNT(*) FROM `$table`");
            } catch (\Throwable $e) {
                continue;
            }
            $spec = $this->directorySpec($dirId);
            $stamp = $rev . ':' . md5(json_encode($spec));
            if ($this->getSetting('dir_stamp:' . $dirId) === $stamp) {
                continue;
            }
            try {
                $this->readDirectory($dirId, $table, $spec, $stamp);
            } catch (\Throwable $e) {
                $this->logger->warning("Sync activity: agents directory $dirId could not be read: " . $e->getMessage());
            }
        }
        // Directories that are no longer directories.
        $ids = $known ? implode(',', array_map('intval', $known)) : '0';
        $this->pdo->exec('DELETE FROM `' . self::T_DIRECTORY . "` WHERE `dictionary_id` NOT IN ($ids)");
    }

    private function readDirectory(int $dirId, string $table, array $spec, string $stamp): void {
            $cands = $this->candidateItems($this->loadDictionary($dirId)['dict']);
            $rows = [];
            foreach ($this->pdo->fetchCol("SELECT `questionnaire` FROM `$table` WHERE `deleted` = 0 LIMIT 100000") as $blob) {
                $case = $this->decodeQuestionnaire($blob);
                if ($case === null) {
                    continue;
                }
                $raw = self::valueIn($case, $cands[$spec['code']]);
                if ($raw === null) {
                    continue;
                }
                $v = $this->extractAgentValues($dirId, $case, array_merge($spec['fields'], ['code' => null]));
                $x = [];
                foreach ($spec['extra'] as $k => $item) {
                    try {
                        $val = $item !== null ? self::valueIn($case, $cands[$item]) : null;
                        $x[$k] = $val !== null ? (self::valueLabel($cands[$item]['item'], $val) ?? $val) : null;
                    } catch (\Throwable $e) {
                        $x[$k] = null;
                    }
                }
                $rows[self::normCode($raw)] = [$dirId, mb_substr(self::normCode($raw), 0, 191), $this->clip($raw), $this->clip($v['name']),
                    $this->clip($v['phone']), $this->clip($v['supervisor']), $this->clip($x['profile']), $this->clip($x['unit']), $this->clip($x['tablet'])];
            }
            $this->pdo->beginTransaction();
            try {
                $this->pdo->perform('DELETE FROM `' . self::T_DIRECTORY . '` WHERE `dictionary_id` = :d', ['d' => $dirId]);
                foreach (array_chunk(array_values($rows), 500) as $chunk) {
                    $this->pdo->perform('INSERT INTO `' . self::T_DIRECTORY . '`
                        (`dictionary_id`, `code`, `raw_code`, `name`, `phone`, `supervisor`, `profile`, `unit`, `tablet`) VALUES '
                        . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?)')), array_merge(...$chunk));
                }
                $this->pdo->commit();
            } catch (\Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            }
            $this->putSetting('dir_stamp:' . $dirId, $stamp);
    }

    /** First word of a dictionary name: PRAPS2 for PRAPS2_ENTRETIEN_DICT. */
    private static function namePrefix(string $name): string {
        $parts = preg_split('/[_\-]+/', strtoupper($name));
        return $parts[0] ?? '';
    }

    /**
     * Finds, for a data dictionary, the directory of its project and the
     * variable holding the agent code, from the values: the variable whose
     * recent values are found in a directory's codes. Name prefix and shared
     * devices break ties. Kept until the dictionary or a directory changes.
     */
    private function refreshLinks(float $started, float $budget): void {
        $dirs = $this->directories();
        $dirCodes = [];
        $dirStamp = '';
        foreach ($dirs as $d) {
            $dirStamp .= $d . '=' . $this->getSetting('dir_stamp:' . $d, '') . ';';
        }
        foreach (array_keys($this->dictionaries()) as $dictId) {
            if ((microtime(true) - $started) >= $budget) {
                return;
            }
            $loaded = $this->loadDictionary($dictId);
            if ($loaded === null) {
                continue;
            }
            $manual = $this->getSetting('link_manual:' . $dictId);
            $stamp = md5($loaded['hash'] . '|' . $dirStamp . '|' . json_encode($manual));
            $saved = $this->getSetting('link:' . $dictId);
            if (($saved['stamp'] ?? null) === $stamp) {
                continue;
            }
            $link = ['directory' => null, 'item' => null, 'rate' => 0, 'manual' => false, 'stamp' => $stamp, 'candidates' => []];
            if (in_array($dictId, $dirs, true)) {
                // A directory is its own project.
                $link['directory'] = $dictId;
                $link['item'] = $this->directorySpec($dictId)['code'];
                $link['rate'] = 1;
            } elseif (is_array($manual) && array_key_exists('directory', $manual)) {
                $link['manual'] = true;
                $link['directory'] = $manual['directory'] !== null ? (int) $manual['directory'] : null;
                $link['item'] = $manual['item'] ?? null;
            } elseif ($dirs) {
                $cands = $this->candidateItems($loaded['dict']);
                $samples = $this->sampleCases($dictId, self::LINK_SAMPLE);
                $values = [];
                foreach ($cands as $name => $c) {
                    foreach ($samples as $case) {
                        $v = self::valueIn($case, $c);
                        if ($v !== null) {
                            $values[$name][] = self::normCode($v);
                        }
                    }
                }
                $prefix = self::namePrefix($this->dictionaries()[$dictId]['name']);
                $best = null;
                foreach ($dirs as $d) {
                    $dirCodes[$d] ??= array_flip($this->pdo->fetchCol('SELECT `code` FROM `' . self::T_DIRECTORY . '` WHERE `dictionary_id` = :d', ['d' => $d]));
                    if (!$dirCodes[$d]) {
                        continue;
                    }
                    $tie = (self::namePrefix($this->dictionaries()[$d]['name']) === $prefix ? 0.05 : 0) + $this->sharedDevices($dictId, $d) * 0.05;
                    foreach ($values as $name => $vals) {
                        if (count($vals) < min(5, count($samples))) {
                            continue;
                        }
                        $distinct = array_unique($vals);
                        // A constant value (a country code…) says nothing.
                        if (count($distinct) < 2 && count($samples) > 3) {
                            continue;
                        }
                        $hits = count(array_filter($vals, fn($v) => isset($dirCodes[$d][$v])));
                        $rate = $hits / count($vals);
                        $link['candidates'][] = ['directory' => $d, 'item' => $name, 'rate' => round($rate, 3)];
                        $score = $rate + $tie + ($cands[$name]['id'] ? 0.01 : 0);
                        if ($rate >= self::LINK_MIN_RATE && ($best === null || $score > $best[0])) {
                            $best = [$score, $d, $name, $rate];
                        }
                    }
                }
                if ($best !== null) {
                    [, $link['directory'], $link['item'], $link['rate']] = $best;
                }
                usort($link['candidates'], fn($a, $b) => $b['rate'] <=> $a['rate']);
                $link['candidates'] = array_slice($link['candidates'], 0, 10);
            }
            if (($saved['directory'] ?? null) !== $link['directory'] || ($saved['item'] ?? null) !== $link['item']) {
                $this->pdo->perform('DELETE FROM `' . self::T_CONTACTS . '` WHERE `dictionary_id` = :d', ['d' => $dictId]);
            }
            $this->putSetting('link:' . $dictId, $link);
        }
    }

    /** Share (0–1) of the devices of $dictId that also synced $dirId. */
    private function sharedDevices(int $dictId, int $dirId): float {
        $row = $this->pdo->fetchOne('SELECT COUNT(DISTINCT a.`device`) AS n,
                COUNT(DISTINCT CASE WHEN b.`device` IS NOT NULL THEN a.`device` END) AS shared
              FROM `' . self::T_LAST . '` a
              LEFT JOIN `' . self::T_LAST . '` b ON b.`device` = a.`device` AND b.`dictionary_id` = :dir
             WHERE a.`dictionary_id` = :dict', ['dict' => $dictId, 'dir' => $dirId]);
        return $row && (int) $row['n'] > 0 ? (int) $row['shared'] / (int) $row['n'] : 0.0;
    }

    /** @return array{directory:?int, item:?string, rate:float, manual:bool} */
    public function linkOf(int $dictId): array {
        $l = $this->getSetting('link:' . $dictId, []);
        return ['directory' => isset($l['directory']) ? (int) $l['directory'] : null, 'item' => $l['item'] ?? null,
                'rate' => (float) ($l['rate'] ?? 0), 'manual' => (bool) ($l['manual'] ?? false), 'candidates' => $l['candidates'] ?? []];
    }

    /** Project link chosen by an administrator ($directory null: none); reset when $auto. */
    public function saveLink(int $dictId, bool $auto, ?int $directory, ?string $item): void {
        $this->ensureTables();
        if ($auto) {
            $this->putSetting('link_manual:' . $dictId, null);
            return;
        }
        if ($directory !== null && !in_array($directory, $this->directories(), true)) {
            throw new \InvalidArgumentException('This dictionary is not an agents directory.');
        }
        $loaded = $this->loadDictionary($dictId);
        $item = $item !== null && $item !== '' ? strtoupper($item) : null;
        if ($directory !== null && ($loaded === null || $item === null || !isset($this->candidateItems($loaded['dict'])[$item]))) {
            throw new \InvalidArgumentException('Choose the variable that holds the agent code.');
        }
        $this->putSetting('link_manual:' . $dictId, ['directory' => $directory, 'item' => $directory !== null ? $item : null]);
    }

    /** Projects: each directory with its data dictionaries, for the settings panel and the filter. */
    public function projects(): array {
        $dicts = $this->dictionaries();
        $out = [];
        foreach ($this->directories() as $d) {
            $out[$d] = ['directory' => $d, 'label' => $dicts[$d]['label'] ?: $dicts[$d]['name'], 'name' => $dicts[$d]['name'],
                        'agents' => (int) $this->pdo->fetchValue('SELECT COUNT(*) FROM `' . self::T_DIRECTORY . '` WHERE `dictionary_id` = :d', ['d' => $d]),
                        'dictionaries' => []];
        }
        $unlinked = [];
        foreach ($dicts as $id => $d) {
            if (isset($out[$id])) {
                continue;
            }
            $l = $this->linkOf($id);
            $entry = ['id' => $id, 'label' => $d['label'] ?: $d['name'], 'name' => $d['name'], 'item' => $l['item'], 'rate' => $l['rate'], 'manual' => $l['manual'],
                      'candidates' => $l['candidates']];
            if ($l['directory'] !== null && isset($out[$l['directory']])) {
                $out[$l['directory']]['dictionaries'][] = $entry;
            } else {
                $unlinked[] = $entry;
            }
        }
        return ['projects' => array_values($out), 'unlinked' => $unlinked];
    }

    /** Directory entries, keyed by directory id then normalized code. */
    private function directoryIndex(): array {
        $idx = [];
        foreach ($this->pdo->fetchAll('SELECT * FROM `' . self::T_DIRECTORY . '`') as $r) {
            $idx[(int) $r['dictionary_id']][$r['code']] = $r;
        }
        return $idx;
    }

    // ------------------------------------------------------------------ views

    /**
     * Status of a last sync time against the thresholds.
     */
    public static function statusOf(?int $lastTime, int $now, array $settings): string {
        if ($lastTime === null) {
            return self::STATUS_NEVER;
        }
        $age = max(0, $now - $lastTime) / 60;
        if ($age < $settings['late_minutes']) {
            return self::STATUS_OK;
        }
        return $age < $settings['silent_minutes'] ? self::STATUS_LATE : self::STATUS_SILENT;
    }

    /** Start of the period, as a Y-m-d day, or null for all time. */
    private static function periodStart(string $period): ?string {
        return match ($period) {
            'today' => date('Y-m-d'),
            '7d' => date('Y-m-d', strtotime('-6 days')),
            '30d' => date('Y-m-d', strtotime('-29 days')),
            default => null,
        };
    }

    /**
     * Rows for the Agents and Devices views, filtered and sorted. Small data
     * (one row per account / device): built in PHP from the aggregate tables.
     *
     * @param array{dictionary?:?int, period?:string, status?:?string, role?:?int, q?:string} $filters
     * @return array{rows: array[], counters: array<string,int>, now:int, settings:array}
     */
    public function build(string $view, array $filters): array {
        $this->ensureTables();
        $settings = $this->getSettings();
        $now = (int) $this->pdo->fetchValue('SELECT UNIX_TIMESTAMP()');
        $from = self::periodStart((string) ($filters['period'] ?? '7d'));
        $dicts = $this->dictionaries();

        // Dictionaries in scope: the dictionary filter, the project filter.
        $allowed = null;
        if (!empty($filters['dictionary'])) {
            $allowed = [(int) $filters['dictionary']];
        }
        $project = !empty($filters['project']) ? (int) $filters['project'] : null;
        $links = [];
        foreach (array_keys($dicts) as $id) {
            $links[$id] = $this->linkOf($id);
        }
        if ($project !== null) {
            $inProject = array_values(array_filter(array_keys($dicts), fn($id) => $id === $project || $links[$id]['directory'] === $project));
            $allowed = $allowed === null ? $inProject : array_values(array_intersect($allowed, $inProject));
        }
        $in = $allowed === null ? null : ($allowed ? implode(',', array_map('intval', $allowed)) : '0');

        $last = $this->pdo->fetchAll('SELECT `username`, `device`, `dictionary_id`, `first_time`, `last_time`, `syncs`, `cases` FROM `' . self::T_LAST . '`'
            . ($in !== null ? " WHERE `dictionary_id` IN ($in)" : ''));
        $periodRows = [];
        if ($from === null) {
            // All time: the totals are already in the per-device table.
            foreach ($last as $l) {
                $k = $l['username'] . "\0" . $l['device'];
                $periodRows[$k] = [($periodRows[$k][0] ?? 0) + (int) $l['syncs'], ($periodRows[$k][1] ?? 0) + (int) $l['cases']];
            }
        } else {
            foreach ($this->pdo->fetchAll('SELECT `username`, `device`, SUM(`syncs`) AS s, SUM(`cases`) AS c FROM `' . self::T_DAILY . '`'
                    . ' WHERE `day` >= :from' . ($in !== null ? " AND `dictionary_id` IN ($in)" : '') . ' GROUP BY `username`, `device`', ['from' => $from]) as $p) {
                $periodRows[$p['username'] . "\0" . $p['device']] = [(int) $p['s'], (int) $p['c']];
            }
        }

        // Agent of each account + device: the code read in the last case sent,
        // completed from the directory of the dictionary's project.
        $dirIdx = $this->directoryIndex();
        $tablets = [];
        foreach ($dirIdx as $d => $entries) {
            foreach ($entries as $e) {
                if ($e['tablet'] !== null && $e['tablet'] !== '') {
                    $tablets[$d][mb_strtolower(trim($e['tablet']))] = $e;
                }
            }
        }
        $withDirectory = function (array $c, ?array $e, int $dir): array {
            if ($e === null) {
                return $c;
            }
            $c['directory'] = $dir;
            $c['dir_code'] = $e['code'];
            $c['code'] = $c['code'] ?? $e['raw_code'];
            foreach (['name', 'phone', 'supervisor'] as $f) {
                if (($c[$f] ?? null) === null || $c[$f] === '') {
                    $c[$f] = $e[$f];
                }
            }
            $c['profile'] = $e['profile'];
            $c['unit'] = $e['unit'];
            $c['tablet'] = $e['tablet'];
            return $c;
        };
        $contacts = [];
        foreach ($this->pdo->fetchAll('SELECT `username`, `device`, `dictionary_id`, `revision`, `code`, `name`, `phone`, `supervisor` FROM `' . self::T_CONTACTS . '`'
                . ($in !== null ? " WHERE `dictionary_id` IN ($in)" : '')) as $c) {
            if ($c['code'] === null && $c['name'] === null && $c['phone'] === null && $c['supervisor'] === null) {
                continue;
            }
            $dir = $links[(int) $c['dictionary_id']]['directory'] ?? null;
            if ($dir !== null && $c['code'] !== null) {
                $c = $withDirectory($c, $dirIdx[$dir][self::normCode($c['code'])] ?? null, $dir);
            }
            $k = $c['username'] . "\0" . $c['device'];
            if (!isset($contacts[$k]) || (int) $c['revision'] > (int) $contacts[$k]['revision']) {
                $contacts[$k] = $c;
            }
        }
        // No code in the cases (receive only, or no code variable): the CSWeb
        // account or the tablet may be in the project's directory.
        foreach ($last as $l) {
            $k = $l['username'] . "\0" . $l['device'];
            if (isset($contacts[$k])) {
                continue;
            }
            $dir = $links[(int) $l['dictionary_id']]['directory'] ?? null;
            if ($dir === null) {
                continue;
            }
            $e = $dirIdx[$dir][self::normCode((string) $l['username'])] ?? ($tablets[$dir][mb_strtolower($l['device'])] ?? null);
            if ($e !== null) {
                $contacts[$k] = $withDirectory(['username' => $l['username'], 'device' => $l['device'], 'dictionary_id' => $l['dictionary_id'],
                    'revision' => 0, 'code' => null, 'name' => null, 'phone' => null, 'supervisor' => null], $e, $dir);
            }
        }

        $labels = $this->pdo->fetchPairs('SELECT `device`, `label` FROM `' . self::T_DEVICES . '`');
        $users = [];
        foreach ($this->pdo->fetchAll('SELECT u.`username`, u.`first_name`, u.`last_name`, u.`phone`, u.`email`, u.`role`, r.`name` AS role_name
                                          FROM `cspro_users` u LEFT JOIN `cspro_roles` r ON r.`id` = u.`role`') as $u) {
            $users[$u['username']] = $u;
        }

        // Directory agents without any sync are listed too (all projects, or
        // the filtered one), except with a dictionary filter.
        $absentFrom = [];
        if (empty($filters['dictionary'])) {
            $absentFrom = $project !== null ? (isset($dirIdx[$project]) ? [$project] : []) : array_keys($dirIdx);
        }

        $rows = $view === 'devices'
            ? $this->buildDevices($last, $periodRows, $contacts, $labels, $users, $dicts, $now, $settings)
            : $this->buildAgents($last, $periodRows, $contacts, $labels, $users, $dicts, $now, $settings,
                                 empty($filters['dictionary']) && $project === null, $dirIdx, $absentFrom);

        // Counters before the status / text filters, after the dictionary and role filters.
        $role = isset($filters['role']) && $filters['role'] !== '' && $filters['role'] !== null ? (int) $filters['role'] : null;
        if ($role !== null) {
            $rows = array_values(array_filter($rows, fn($r) => $r['role_id'] === $role));
        }
        $counters = array_fill_keys([self::STATUS_OK, self::STATUS_LATE, self::STATUS_SILENT, self::STATUS_NEVER], 0);
        foreach ($rows as $r) {
            $counters[$r['status']]++;
        }
        $status = $filters['status'] ?? null;
        if ($status) {
            $rows = array_values(array_filter($rows, fn($r) => $r['status'] === $status));
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $needle = mb_strtolower($q);
            $rows = array_values(array_filter($rows, fn($r) => str_contains($r['search'], $needle)));
        }
        return ['rows' => $rows, 'counters' => $counters, 'now' => $now, 'settings' => $settings];
    }

    private static function fullName(?array $u): string {
        if (!$u) {
            return '';
        }
        return trim(trim((string) $u['first_name']) . ' ' . trim((string) $u['last_name']));
    }

    /**
     * One row per agent. When the questionnaire declares who the agent is
     * (code or name), the agent is that person, even if several tablets share
     * one CSWeb account (common: one "cspro" account for every tablet). Else
     * the agent is the CSWeb account.
     */
    private function buildAgents(array $last, array $period, array $contacts, array $labels, array $users, array $dicts, int $now, array $settings,
                                 bool $withNever, array $dirIdx = [], array $absentFrom = []): array {
        $tracked = array_flip($settings['tracked_roles']);
        $agents = [];
        $identitiesByAccount = [];
        $syncedAccounts = [];
        $identity = function (?array $info): ?string {
            // An agent of a project directory: the same person across the
            // project's dictionaries, accounts and tablets.
            if ($info !== null && isset($info['directory'], $info['dir_code'])) {
                return 'dir:' . $info['directory'] . ':' . $info['dir_code'];
            }
            $code = $info !== null ? trim((string) $info['code']) : '';
            $name = $info !== null ? trim((string) $info['name']) : '';
            if ($code === '' && $name === '') {
                return null;
            }
            return 'agent:' . ($code !== '' ? 'c:' . mb_strtolower($code) : 'n:' . mb_strtolower($name));
        };
        foreach ($last as $l) {
            $key = $identity($contacts[$l['username'] . "\0" . $l['device']] ?? null);
            if ($key !== null) {
                $identitiesByAccount[$l['username']][$key] = true;
            }
        }
        foreach ($last as $l) {
            $acc = $l['username'];
            $dev = $l['device'];
            $syncedAccounts[$acc] = true;
            $info = $contacts[$acc . "\0" . $dev] ?? null;
            $key = $identity($info);
            if ($key === null) {
                // No case sent from this device (receive only): the account's
                // agent when the account belongs to a single agent.
                $ids = array_keys($identitiesByAccount[$acc] ?? []);
                $key = count($ids) === 1 ? $ids[0] : 'account:' . $acc;
            }
            $a = &$agents[$key];
            $a ??= ['accounts' => [], 'devices' => [], 'dicts' => [], 'last_time' => 0, 'first_time' => PHP_INT_MAX,
                    'last_device' => null, 'last_account' => $acc, 'info' => null, 'info_rev' => -1, 'pairs' => []];
            $a['accounts'][$acc] = true;
            $a['devices'][$dev] = max($a['devices'][$dev] ?? 0, (int) $l['last_time']);
            $a['pairs'][$acc . "\0" . $dev] = true;
            $a['dicts'][(int) $l['dictionary_id']] = true;
            if ((int) $l['last_time'] >= $a['last_time']) {
                $a['last_time'] = (int) $l['last_time'];
                $a['last_device'] = $dev;
                $a['last_account'] = $acc;
            }
            $a['first_time'] = min($a['first_time'], (int) $l['first_time']);
            if ($info !== null && (int) $info['revision'] > $a['info_rev']) {
                $a['info'] = $info;
                $a['info_rev'] = (int) $info['revision'];
            }
            unset($a);
        }
        // Accounts without any sync: listed for the tracked roles only.
        if ($withNever) {
            foreach ($users as $acc => $u) {
                if (!isset($syncedAccounts[$acc]) && isset($tracked[(int) $u['role']])) {
                    $agents['account:' . $acc] = null;
                }
            }
        }
        // Directory agents who never sent anything.
        foreach ($absentFrom as $dir) {
            foreach ($dirIdx[$dir] ?? [] as $code => $e) {
                $agents['dir:' . $dir . ':' . $code] ??= ['absent' => $e, 'directory' => $dir];
            }
        }
        $rows = [];
        foreach ($agents as $key => $a) {
            if (isset($a['absent'])) {
                $e = $a['absent'];
                $info = ['code' => $e['raw_code'], 'name' => $e['name'], 'phone' => $e['phone'], 'supervisor' => $e['supervisor'],
                         'profile' => $e['profile'], 'unit' => $e['unit'], 'tablet' => $e['tablet']];
                $row = [
                    'key' => $key, 'declared_agent' => true, 'directory' => $a['directory'], 'directory_label' => $dicts[$a['directory']]['label'] ?? null,
                    'username' => '', 'accounts' => [], 'full_name' => $e['name'] ?: 'Agent ' . $e['raw_code'],
                    'phone' => null, 'email' => null, 'role_id' => null, 'role' => null, 'account_missing' => false,
                    'status' => self::STATUS_NEVER, 'last_time' => null, 'first_time' => null, 'last_device' => null, 'last_device_label' => null,
                    'devices' => [], 'dictionaries' => [], 'syncs' => 0, 'cases' => 0, 'declared' => $info,
                    'shared_account' => false, 'shared_with' => 0,
                ];
                $row['search'] = mb_strtolower(implode(' ', array_filter([$e['raw_code'], $e['name'], $e['phone'], $e['supervisor'], $e['profile'], $e['unit'], $e['tablet'], $row['directory_label']])));
                $rows[] = $row;
                continue;
            }
            $isDeclared = str_starts_with($key, 'agent:') || str_starts_with($key, 'dir:');
            $accounts = $a !== null ? array_keys($a['accounts']) : [substr($key, 8)];
            $mainAccount = $a['last_account'] ?? $accounts[0];
            $u = $users[$mainAccount] ?? null;
            $syncs = 0;
            $cases = 0;
            $devices = [];
            if ($a !== null) {
                foreach (array_keys($a['pairs']) as $pair) {
                    [$s, $c] = $period[$pair] ?? [0, 0];
                    $syncs += $s;
                    $cases += $c;
                }
                arsort($a['devices']);
                foreach ($a['devices'] as $dev => $t) {
                    $devices[] = ['id' => $dev, 'label' => $labels[$dev] ?? null, 'last_time' => $t];
                }
            }
            $info = $a['info'] ?? null;
            // Several agents declared behind one account: the account is shared.
            $sharedWith = 0;
            foreach ($accounts as $acc) {
                $sharedWith = max($sharedWith, count($identitiesByAccount[$acc] ?? []));
            }
            $accountShared = $sharedWith > 1;
            $lastTime = $a['last_time'] ?? null;
            if ($isDeclared) {
                $fullName = $info['name'] ?? null;
                $fullName = ($fullName !== null && $fullName !== '') ? $fullName : 'Agent ' . ($info['code'] ?? '');
                // The account's own phone only when the account is this agent's alone.
                $phone = $info['phone'] ?? null;
                if (($phone === null || $phone === '') && !$accountShared && count($accounts) === 1) {
                    $phone = $u['phone'] ?? null;
                }
                $email = !$accountShared && count($accounts) === 1 ? ($u['email'] ?? null) : null;
            } else {
                $fullName = self::fullName($u);
                $phone = $u['phone'] ?? null;
                $email = $u['email'] ?? null;
            }
            $row = [
                'key' => $key,
                'declared_agent' => $isDeclared,
                'username' => implode(', ', $accounts),
                'accounts' => $accounts,
                'full_name' => $fullName,
                'phone' => $phone,
                'email' => $email,
                'role_id' => $u !== null ? (int) $u['role'] : null,
                'role' => $u['role_name'] ?? null,
                'account_missing' => !$isDeclared && $u === null,
                'status' => self::statusOf($lastTime, $now, $settings),
                'last_time' => $lastTime,
                'first_time' => $a !== null ? $a['first_time'] : null,
                'last_device' => $a['last_device'] ?? null,
                'last_device_label' => $a !== null ? ($labels[$a['last_device']] ?? null) : null,
                'devices' => $devices,
                'dictionaries' => $a !== null ? array_values(array_map(fn($id) => $dicts[$id]['label'] ?? ('#' . $id), array_keys($a['dicts']))) : [],
                'syncs' => $syncs,
                'cases' => $cases,
                'declared' => $info !== null ? ['code' => $info['code'], 'name' => $info['name'], 'phone' => $info['phone'], 'supervisor' => $info['supervisor'],
                                                'profile' => $info['profile'] ?? null, 'unit' => $info['unit'] ?? null, 'tablet' => $info['tablet'] ?? null] : null,
                'directory' => $info['directory'] ?? null,
                'directory_label' => isset($info['directory']) ? ($dicts[$info['directory']]['label'] ?? null) : null,
                'shared_account' => $accountShared,
                'shared_with' => $sharedWith,
            ];
            $row['search'] = mb_strtolower(implode(' ', array_filter([
                $row['username'], $row['full_name'], $row['phone'], $row['email'], $row['role'], self::fullName($u),
                $info['code'] ?? null, $info['name'] ?? null, $info['phone'] ?? null, $info['supervisor'] ?? null,
                $info['profile'] ?? null, $info['unit'] ?? null, $info['tablet'] ?? null, $row['directory_label'],
                implode(' ', array_column($devices, 'id')), implode(' ', array_filter(array_column($devices, 'label'))),
                implode(' ', $row['dictionaries']),
            ])));
            $rows[] = $row;
        }
        return $rows;
    }

    private function buildDevices(array $last, array $period, array $contacts, array $labels, array $users, array $dicts, int $now, array $settings): array {
        $devices = [];
        foreach ($last as $l) {
            $d = &$devices[$l['device']];
            $d ??= ['users' => [], 'dicts' => [], 'last_time' => 0, 'last_user' => null, 'first_time' => PHP_INT_MAX];
            $d['users'][$l['username']] = max($d['users'][$l['username']] ?? 0, (int) $l['last_time']);
            $d['dicts'][(int) $l['dictionary_id']] = true;
            if ((int) $l['last_time'] >= $d['last_time']) {
                $d['last_time'] = (int) $l['last_time'];
                $d['last_user'] = $l['username'];
            }
            $d['first_time'] = min($d['first_time'], (int) $l['first_time']);
            unset($d);
        }
        $rows = [];
        foreach ($devices as $dev => $d) {
            arsort($d['users']);
            $syncs = 0;
            $cases = 0;
            foreach (array_keys($d['users']) as $u) {
                [$s, $c] = $period[$u . "\0" . $dev] ?? [0, 0];
                $syncs += $s;
                $cases += $c;
            }
            $lu = $users[$d['last_user']] ?? null;
            $info = $contacts[$d['last_user'] . "\0" . $dev] ?? null;
            $row = [
                'device' => $dev,
                'label' => $labels[$dev] ?? null,
                'status' => self::statusOf($d['last_time'], $now, $settings),
                'last_time' => $d['last_time'],
                'first_time' => $d['first_time'],
                'last_user' => $d['last_user'],
                'last_user_name' => self::fullName($lu),
                'last_user_phone' => $lu['phone'] ?? null,
                'role_id' => $lu !== null ? (int) $lu['role'] : null,
                'users' => array_keys($d['users']),
                'shared_device' => count($d['users']) > 1,
                'dictionaries' => array_values(array_map(fn($id) => $dicts[$id]['label'] ?? ('#' . $id), array_keys($d['dicts']))),
                'syncs' => $syncs,
                'cases' => $cases,
                'declared' => $info !== null ? ['code' => $info['code'], 'name' => $info['name'], 'phone' => $info['phone'], 'supervisor' => $info['supervisor'],
                                                'profile' => $info['profile'] ?? null, 'unit' => $info['unit'] ?? null, 'tablet' => $info['tablet'] ?? null] : null,
            ];
            $row['search'] = mb_strtolower(implode(' ', array_filter([
                $dev, $row['label'], implode(' ', $row['users']), $row['last_user_name'], $row['last_user_phone'],
                $info['code'] ?? null, $info['name'] ?? null, $info['phone'] ?? null, $info['supervisor'] ?? null,
                implode(' ', $row['dictionaries']),
            ])));
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Journal: the synchronizations themselves, newest first, paged in SQL.
     *
     * @return array{rows: array[], total:int, total_capped:bool, now:int}
     */
    public function journal(array $filters, int $offset, int $limit, string $dir = 'desc'): array {
        $this->ensureTables();
        $where = [];
        $bind = [];
        if (!empty($filters['dictionary'])) {
            $where[] = 'h.`dictionary_id` = :dict';
            $bind['dict'] = (int) $filters['dictionary'];
        }
        if (!empty($filters['username'])) {
            $where[] = 'h.`username` = :user';
            $bind['user'] = (string) $filters['username'];
        }
        if (!empty($filters['device'])) {
            $where[] = 'h.`device` = :device';
            $bind['device'] = (string) $filters['device'];
        }
        if (!empty($filters['direction']) && in_array($filters['direction'], ['put', 'get', 'both'], true)) {
            $where[] = 'h.`direction` = :direction';
            $bind['direction'] = $filters['direction'];
        }
        $from = self::periodStart((string) ($filters['period'] ?? '7d'));
        if ($from !== null) {
            $where[] = 'h.`created_time` >= :from';
            $bind['from'] = $from . ' 00:00:00';
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(h.`username` LIKE :q OR h.`device` LIKE :q)';
            $bind['q'] = '%' . addcslashes($q, '%_\\') . '%';
        }
        $sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $cap = 100000;
        $total = (int) $this->pdo->fetchValue("SELECT COUNT(*) FROM (SELECT 1 FROM `cspro_sync_history` h$sqlWhere LIMIT $cap) t", $bind);
        $order = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
        $rows = $this->pdo->fetchAll("SELECT h.`revision`, COALESCE(h.`username`, '') AS username, h.`device`, h.`dictionary_id`, h.`direction`, h.`universe`,
                UNIX_TIMESTAMP(h.`created_time`) AS ts
              FROM `cspro_sync_history` h$sqlWhere ORDER BY h.`revision` $order LIMIT " . max(0, $offset) . ', ' . max(1, min(5000, $limit)), $bind);

        // Cases written by the synchronizations of this page.
        $byDict = [];
        foreach ($rows as $r) {
            $byDict[(int) $r['dictionary_id']][] = (int) $r['revision'];
        }
        $cases = [];
        foreach ($byDict as $d => $revs) {
            $table = $this->dictTable($d);
            if ($table === null) {
                continue;
            }
            try {
                foreach ($this->pdo->fetchAll("SELECT `revision`, COUNT(*) AS n FROM `$table` WHERE `revision` IN (" . implode(',', $revs) . ') GROUP BY `revision`') as $c) {
                    $cases[(int) $c['revision']] = (int) $c['n'];
                }
            } catch (\Throwable $e) {
            }
        }
        $labels = $rows ? $this->pdo->fetchPairs('SELECT `device`, `label` FROM `' . self::T_DEVICES . '`') : [];
        $users = $rows ? $this->pdo->fetchAssoc('SELECT `username`, `first_name`, `last_name` FROM `cspro_users`') : [];
        $dicts = $this->dictionaries();
        $out = [];
        foreach ($rows as $r) {
            $u = $users[$r['username']] ?? null;
            $out[] = [
                'revision' => (int) $r['revision'],
                'time' => (int) $r['ts'],
                'username' => $r['username'],
                'full_name' => self::fullName($u),
                'device' => $r['device'],
                'device_label' => $labels[$r['device']] ?? null,
                'dictionary' => $dicts[(int) $r['dictionary_id']]['label'] ?? ('#' . $r['dictionary_id']),
                'direction' => $r['direction'],
                'universe' => $r['universe'],
                'cases' => $cases[(int) $r['revision']] ?? 0,
            ];
        }
        return ['rows' => $out, 'total' => $total, 'total_capped' => $total >= $cap,
                'now' => (int) $this->pdo->fetchValue('SELECT UNIX_TIMESTAMP()')];
    }

    /** Roles, for the role filter and the tracked roles setting. */
    public function roles(): array {
        return array_map(fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
            $this->pdo->fetchAll('SELECT `id`, `name` FROM `cspro_roles` ORDER BY `name`'));
    }

    /** True once every synchronization has been aggregated. */
    public function isCaughtUp(): bool {
        return $this->pendingRows() === 0;
    }
}
