<?php

/*
 * To change this license header, choose License Headers in Project Properties.
 * To change this template file, choose Tools | Templates
 * and open the template in the editor.
 */

namespace AppBundle\CSPro;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Configuration;
use Psr\Log\LoggerInterface;
use AppBundle\CSPro\Dictionary\MySQLDictionarySchemaGenerator;
use AppBundle\CSPro\DictionaryHelper;
use AppBundle\CSPro\Dictionary\Dictionary;
use AppBundle\CSPro\Dictionary\Record;
use Doctrine\DBAL\Schema;
use AppBundle\Service\PdoHelper;
use AppBundle\CSPro\Data\DataSettings;
use AppBundle\CSPro\Data\MySQLQuestionnaireSerializer;

/**
 * Description of DictionarySchemaHelper
 *
 * @author savy
 */
class DictionarySchemaHelper {

    public const JOB_STATUS_NOT_STARTED = '0';
    public const JOB_STATUS_IN_PROCESS = '1';
    public const JOB_STATUS_COMPLETE = '2';
    // Job en échec. Nouvelle valeur : n'affecte pas les lectures existantes
    // (WHERE status = 2). resetInProcesssJobs() ne réinitialise QUE les jobs
    // IN_PROCESS, donc un job FAILED n'est PAS rejoué en boucle silencieuse —
    // il reste visible tant qu'un nouveau run ne le remplace pas.
    public const JOB_STATUS_FAILED = '3';

    private $conn;
    private $config;
    private $dictionary;
    private $connectionParams;
    private $initialized;

    /** Seconds to wait for the breakout target when opening a connection. */
    public const CONNECT_TIMEOUT = 10;

    public function __construct(private string $dictionaryName, private PdoHelper $pdo, private LoggerInterface $logger) {
        $this->initialized = false;
        $this->dictionary = null;
        $this->connectionParams = null;
        $this->conn = null;
        $this->config = null;
    }

    private function getConnectionParameters(): bool {
        $stm = "SELECT host_name, port, db_type, schema_name, schema_user_name, AES_DECRYPT(schema_password, '" . "cspro') as `password` FROM `cspro_dictionaries_schema` JOIN `cspro_dictionaries` ON dictionary_id = cspro_dictionaries.id WHERE cspro_dictionaries.dictionary_name = :dictName";
        $bind = ['dictName' => $this->dictionaryName];

        $result = $this->pdo->fetchOne($stm, $bind);

        if ($result) {
            $driver = DataSettings::resolveDriver($result['db_type'] ?? 'postgresql');
            // Resolve effective host/port via the connection mode (direct = use
            // host_name as-is, tunnel = rewrite to 127.0.0.1:tunnel-port).
            $resolved = \AppBundle\Service\BreakoutConnectionResolver::resolve($result);
            $this->connectionParams = [
                'dbname'   => $result['schema_name'],
                'user'     => $result['schema_user_name'],
                'password' => $result['password'],
                'host'     => $resolved['host'],
                'driver'   => $driver,
            ];
            if ($resolved['port'] !== null) {
                $this->connectionParams['port'] = $resolved['port'];
            }
            // Cap the connect attempt: an unreachable target (firewall dropping
            // packets) must fail in seconds, not hang the request for minutes.
            if ($driver !== 'pdo_sqlsrv') {
                $this->connectionParams['driverOptions'] = [\PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT];
            }
            // 4-byte characters (emoji) must reach MySQL intact.
            if ($driver === 'pdo_mysql') {
                $this->connectionParams['charset'] = 'utf8mb4';
            }
            return true;
        } else {
            $this->connectionParams = null;
            $this->logger->info('Database information not found for dictionary: ' . $this->dictionaryName);
            return false;
        }
    }

    public static function updateProcessCasesOptions(Dictionary $dictionary, $processCasesOptions) {
        //for each level 
        for ($iLevel = 0; $iLevel < (is_countable($dictionary->getLevels()) ? count($dictionary->getLevels()) : 0); $iLevel++) {
            $level = $dictionary->getLevels()[$iLevel];
            //level ids are always included they use the default value of true. No need to process
            for ($iRecord = 0; $iRecord < (is_countable($level->getRecords()) ? count($level->getRecords()) : 0); $iRecord++) {
                $record = $level->getRecords()[$iRecord];
                $isRecordIncluded = self::isRecordIncluded($record, $processCasesOptions);
                $record->includeInBlobBreakOut($isRecordIncluded);
                for ($iItem = 0; $iItem < (is_countable($record->getItems()) ? count($record->getItems()) : 0); $iItem++) {
                    $item = $record->getItems()[$iItem];
                    $isItemIncluded = self::isItemIncluded($item, $processCasesOptions, $isRecordIncluded);
                    $item->includeInBlobBreakOut($isItemIncluded);
                }
            }
        }
    }

    public static function isRecordIncluded(Record $record, $processCasesOptions): bool {
        //record is included if it is included or any of the items are included
        $includeOptions = isset($processCasesOptions['include']) ? $processCasesOptions['include'] : null;
        $excludeOptions = isset($processCasesOptions['exclude']) ? $processCasesOptions['exclude'] : null;
        //if the include options are not set or is empty  or name is found the include list set included to true
        $name = $record->getName();
        $isRecordincluded = false;
        if (!isset($includeOptions) || (isset($includeOptions) && ((count($includeOptions) === 0) || (array_search(strtoupper($name), array_map('strtoupper', $includeOptions)) !== false)))) {
            $isRecordincluded = true;
        }
        //if the name if found in the excluded list set the included flag to false
        if (isset($excludeOptions) && count($excludeOptions) > 0 && array_search(strtoupper($name), array_map('strtoupper', $excludeOptions)) !== false) {
            $isRecordincluded = false;
        }
        for ($iItem = 0; ($isRecordincluded === false) && $iItem < (is_countable($record->getItems()) ? count($record->getItems()) : 0); $iItem++) {
            $item = $record->getItems()[$iItem];
            if (DictionarySchemaHelper::isItemIncluded($item, $processCasesOptions, $isRecordincluded)) {
                $isRecordincluded = true;
            }
        }
        return $isRecordincluded;
    }

    //if record is included in processing then call with parentIncluded to true, so that the item is also included by default
    public static function isItemIncluded($item, $processCasesOptions, $recordIncluded = false): bool {
        $included = $recordIncluded;
        $name = $item->getName();
        $includeOptions = isset($processCasesOptions['include']) ? $processCasesOptions['include'] : null;
        $excludeOptions = isset($processCasesOptions['exclude']) ? $processCasesOptions['exclude'] : null;
        //if record is not included and include options is set then check if the item is included
        if (($included === false) && isset($includeOptions) && (count($includeOptions) > 0)) {
            $included = (array_search(strtoupper($name), array_map('strtoupper', $includeOptions)) !== false);
        }
        //if the name if found in the excluded list set the included flag to false
        if (isset($excludeOptions) && count($excludeOptions) > 0 && array_search(strtoupper($name), array_map('strtoupper', $excludeOptions)) !== false) {
            $included = false;
        }
        return $included;
    }

    public function initialize($checkDictionarySchema = false): bool {
//get the connection parameters
        /* Provide DBAL with some initial database infor */
        if ($this->initialized == true) { //allow init to be done only once to prevent gc
            return $this->initialized;
        }
        $this->config = new Configuration();
        try {
//load dictionary
            $dbConfigSettings = new DBConfigSettings($this->pdo, $this->logger);
            $serverDeviceId = $dbConfigSettings->getServerDeviceId(); //server name
            $dictionaryHelper = new DictionaryHelper($this->pdo, $this->logger, $serverDeviceId);
            $this->dictionary = $dictionaryHelper->loadDictionary($this->dictionaryName);

            /* Connect to the database */
            $this->initialized = $this->getConnectionParameters();
            if ($this->initialized == false) {
                return $this->initialized;
            }
            $this->conn = DriverManager::getConnection($this->connectionParams, $this->config);
            if ($checkDictionarySchema) {
                $this->convertTablesToUtf8mb4();
            }
            if ($checkDictionarySchema && !$this->IsValidSchema()) { //thread never should call using checkDictionarySchema as true
//drop all the tables that exist.
                $this->cleanDictionarySchema();
                $processCasesOptions = $this->getProcessCaseOptions();
                $this->createDictionarySchema($processCasesOptions);
            }
            // Auto-migration idempotente : ajoute error_message à _cspro_jobs sur
            // les déploiements créés avant cette colonne. Sans schema_version côté
            // cible, on détecte par introspection. Ne rebuild jamais le schéma.
            $this->ensureJobsErrorColumn();
        } catch (\Exception $e) {
            $strMsg = "Failed initializing database: " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
            $this->logger->error($strMsg, ["context" => (string) $e]);
            throw $e;
        }
        $this->initialized = true;
        return $this->initialized;
    }

    public function regenerateSchema(): bool {
        //get the connection parameters
        $this->config = new Configuration();
        try {
            // load dictionary
            $dbConfigSettings = new DBConfigSettings($this->pdo, $this->logger);
            $serverDeviceId = $dbConfigSettings->getServerDeviceId(); //server name
            $dictionaryHelper = new DictionaryHelper($this->pdo, $this->logger, $serverDeviceId);
            $this->dictionary = $dictionaryHelper->loadDictionary($this->dictionaryName);

            // connect to the database
            $this->initialized = $this->getConnectionParameters();
            if ($this->initialized == false) {
                return $this->initialized;
            }
            $this->conn = DriverManager::getConnection($this->connectionParams, $this->config);

            // drop all the tables that exist and recreate them
            $this->cleanDictionarySchema();
            $processCasesOptions = $this->getProcessCaseOptions();
            $this->createDictionarySchema($processCasesOptions);
        } catch (\Exception $e) {
            $strMsg = "Failed clearing database: " . $this->connectionParams['dbname'] . " for associated Dictionary: " . $this->dictionaryName;
            $this->logger->error($strMsg, ["context" => (string) $e]);
            throw $e;
        }
        $this->initialized = true;
        return $this->initialized;
    }

    private function cleanDictionarySchema() {
        $failedTable = null;
        $isMySql = false;
        try {
            // Table NAMES only: listTables() also reads every column of every
            // table in the target database, and fails ("Unknown database type
            // _numeric requested") as soon as another application sharing that
            // database uses a type Doctrine does not map (PostgreSQL arrays,
            // PostGIS, enums...). Only this dictionary's tables are dropped.
            $tables = $this->conn->getSchemaManager()->listTableNames();
            if (count($tables) > 0) {
                // The DROP used to be hardcoded in PostgreSQL syntax
                // (DROP TABLE "x" CASCADE), so rebuilding the tables after a
                // dictionary change failed on MySQL and SQL Server. Quote for
                // the target platform; MySQL drops with key checks off,
                // PostgreSQL with CASCADE, SQL Server relies on drop order.
                $platform = $this->conn->getDatabasePlatform();
                $isMySql = $platform instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
                $supportsCascade = $platform instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform;
                if ($isMySql) {
                    $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
                }

                // Only this dictionary's own tables: several dictionaries can
                // share a target database.
                $dictionaryLabel = str_replace(" ", "_", str_replace("_DICT", "", $this->dictionary->getName()));
                $prefix = strtolower($dictionaryLabel) . "_";
                foreach ($tables as $table) {
                    $name = self::unquoteIdentifier(is_string($table) ? $table : $table->getName());
                    if (substr(strtolower($name), 0, strlen($prefix)) !== $prefix) {
                        continue;
                    }
                    $failedTable = $name;
                    $sql = 'DROP TABLE IF EXISTS ' . $platform->quoteIdentifier($name);
                    if ($supportsCascade) {
                        $sql .= ' CASCADE';
                    }
                    $this->conn->executeStatement($sql);
                }
                $failedTable = null;

                if ($isMySql) {
                    $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
                }
            }
        } catch (\Exception $e) {
            if ($isMySql) {
                try {
                    $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
                } catch (\Exception $ignored) {
                }
            }
            $strMsg = "Failed deleting tables from database: " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
            $this->logger->error($strMsg, array("context" => (string) $e));
            throw new \RuntimeException(sprintf(
                'The breakout tables of dictionary %s in database "%s" must be (re)created (first configuration, or the dictionary changed since its last breakout), but %s failed: %s',
                $this->dictionaryName,
                $this->connectionParams['dbname'] ?? '?',
                $failedTable !== null ? 'dropping table "' . $failedTable . '"' : 'listing its tables',
                self::shortError($e)
            ), 0, $e);
        }
    }

    /**
     * Community layer: tables created before the utf8mb4 fix are in MySQL's
     * 3-byte "utf8", so an emoji typed on a tablet stops the breakout with
     * "1366 Incorrect string value". Convert this dictionary's tables once;
     * tables already in utf8mb4 are left alone, so later runs cost one query.
     */
    private function convertTablesToUtf8mb4(): void {
        $platform = $this->conn->getDatabasePlatform();
        if (!$platform instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform) {
            return;
        }
        $prefix = strtolower(str_replace(" ", "_", str_replace("_DICT", "", $this->dictionaryName))) . '_';
        try {
            $rows = $this->conn->fetchAllAssociative(
                "SELECT TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
            );
        } catch (\Exception $e) {
            $this->logger->warning('Could not check the character set of the breakout tables of ' . $this->dictionaryName . ': ' . $e->getMessage());
            return;
        }
        foreach ($rows as $row) {
            $name = $row['TABLE_NAME'];
            $collation = (string) $row['TABLE_COLLATION'];
            if (substr(strtolower($name), 0, strlen($prefix)) !== $prefix || stripos($collation, 'utf8mb4') === 0) {
                continue;
            }
            try {
                $this->conn->executeStatement('ALTER TABLE ' . $platform->quoteIdentifier($name)
                    . ' CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                $this->logger->info("Breakout table $name converted from $collation to utf8mb4");
            } catch (\Exception $e) {
                throw new \RuntimeException(sprintf(
                    'Table "%s" of dictionary %s in database "%s" must be converted to utf8mb4 to accept emoji and other 4-byte characters, but the conversion failed: %s',
                    $name, $this->dictionaryName, $this->connectionParams['dbname'] ?? '?', self::shortError($e)
                ), 0, $e);
            }
        }
    }

    /**
     * Doctrine returns names that need quoting already quoted on PostgreSQL
     * ("praps2_entretien_level-1"); bring them back to the bare name so the
     * prefix test and quoteIdentifier() work on every platform.
     */
    private static function unquoteIdentifier(string $name): string {
        $n = strlen($name);
        if ($n >= 2) {
            $f = $name[0];
            $l = $name[$n - 1];
            if (($f === '"' && $l === '"') || ($f === '`' && $l === '`')) {
                return str_replace($f . $f, $f, substr($name, 1, -1));
            }
            if ($f === '[' && $l === ']') {
                return str_replace(']]', ']', substr($name, 1, -1));
            }
        }
        return $name;
    }

    /** First line of the database error, without the driver prefixes. */
    private static function shortError(\Throwable $e): string {
        $root = $e;
        while ($root->getPrevious() !== null) {
            $root = $root->getPrevious();
        }
        $msg = trim(strtok($root->getMessage(), "\n"));
        return mb_strlen($msg) > 300 ? mb_substr($msg, 0, 300) . '…' : $msg;
    }



    // private function cleanDictionarySchema() {
    //     try {
    //         $tables = $this->conn->getSchemaManager()->listTables();
    //         // var_dump($tables); die;
    //         if (count($tables) > 0) {

    //             $dictionaryLabel = str_replace(" ", "_", str_replace("_DICT", "", $this->dictionary->getName()));
    //             $mystring = strtolower($dictionaryLabel)."_";
    //             $this->conn->prepare("SET FOREIGN_KEY_CHECKS = 0;")->execute();
    //             foreach ($tables as $table) {
    //                 if(substr($table->getName(), 0, strlen($mystring)) === $mystring){

    //                     $sql = 'DROP TABLE ' . MySQLDictionarySchemaGenerator::quoteString($table->getName());

    //                     // $this->conn->prepare('ALTER TABLE "' . $table->getName().'" DISABLE TRIGGER ALL;')->execute();
    //                     $this->conn->prepare($sql)->execute();
    //                     // $this->conn->prepare('ALTER TABLE "' . $table->getName().'" ENABLE TRIGGER ALL;')->execute();

    //                 }
    //             }
    //             $this->conn->prepare("SET FOREIGN_KEY_CHECKS = 1;")->execute();
    //         }
    //     } catch (\Exception $e) {
    //         $strMsg = "Failed deleting tables from database: " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
    //         $this->logger->error($strMsg, array("context" => (string) $e));
    //         throw $e;
    //     }
    // }


    // private function createDictionarySchema($processCasesOptions) {

    //     $bind = [];
    //     try {
    //         $dictionarySchema = new MySQLDictionarySchemaGenerator($this->logger);
    //         $processCasesOptions = $this->getProcessCaseOptions();
    //         $schema = $dictionarySchema->generateDictionary($this->dictionary, $processCasesOptions);
    //         $dictionarySQL = $schema->toSql($this->conn->getDatabasePlatform());
    //         $dictionarySQL = implode(";" . PHP_EOL, $dictionarySQL);
    //         $this->logger->debug("writing schema SQL " . $dictionarySQL);

    //         $this->conn->prepare($dictionarySQL)->execute();

    //         //insert into cspro_meta dictionary information
    //         $dictionaryVersion = $this->dictionary->getVersion();
    //         $stm = "SELECT modified_time, `dictionary_full_content` FROM `cspro_dictionaries` "
    //                 . " WHERE  `dictionary_name` = '" . $this->dictionaryName . "'";
    //         $result = $this->pdo->fetchOne($stm);
    //         if ($result) {
    //             $stm = "INSERT INTO `cspro_meta`(`cspro_version`, `dictionary`, `source_modified_time`) "
    //                     . "VALUES (:version, :dictionary, :source_modified_time)";
    //             $bind['version'] = $dictionaryVersion;
    //             $bind['dictionary'] = $result['dictionary_full_content'];
    //             $bind['source_modified_time'] = $result['modified_time'];
    //             $stmt = $this->conn->executeUpdate($stm, $bind);
    //         }
    //     } catch (\Exception $e) {
    //         $strMsg = "Failed generating tables in database: " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
    //         $this->logger->error($strMsg, ["context" => (string) $e]);
    //         throw $e;
    //     }
    // }


    private function createDictionarySchema($processCasesOptions) {

        $bind = [];
        try {
            $dictionarySchema = new MySQLDictionarySchemaGenerator($this->logger);
            $processCasesOptions = $this->getProcessCaseOptions();
            $schema = $dictionarySchema->generateDictionary($this->dictionary, $processCasesOptions);
            $dictionarySQL = $schema->toSql($this->conn->getDatabasePlatform());
            $explodedDictionarySQL = implode(";" . PHP_EOL, $dictionarySQL);
            $this->logger->debug("writing schema SQL " . $explodedDictionarySQL);

            foreach($dictionarySQL AS $oneDictionarySQL){
                $this->conn->prepare($oneDictionarySQL)->execute();
            }

            //insert into cspro_meta dictionary information
            $dictionaryVersion = $this->dictionary->getVersion();

            //Récupération du label du dictionnaire concerné par les insertions dans la table labeldictionnaire_cspro_meta
            $dictionaryLabel = str_replace(" ", "_", str_replace("_DICT", "", $this->dictionary->getName()));

            $stm = "SELECT modified_time, `dictionary_full_content` FROM `cspro_dictionaries` "
                    . " WHERE  `dictionary_name` = '" . $this->dictionaryName . "'";
            $result = $this->pdo->fetchOne($stm);
            if ($result) {
                $stm = "INSERT INTO ".strtolower($dictionaryLabel)."_cspro_meta(cspro_version, dictionary, source_modified_time) "
                . "VALUES (:version, :dictionary, :source_modified_time)";
                $bind['version'] = $dictionaryVersion;
                $bind['dictionary'] = $result['dictionary_full_content'];
                $bind['source_modified_time'] = $result['modified_time'];
                $stmt = $this->conn->executeUpdate($stm, $bind);
            }
        } catch (\Exception $e) {
            $strMsg = "Failed generating tables in database: " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
            $this->logger->error($strMsg, ["context" => (string) $e]);
            throw $e;
        }
    }


    public function getProcessCaseOptions(): array {
        $result = Array();
        $dataSettings = new DataSettings($this->pdo, $this->logger);
        $dataSetting = $dataSettings->getDataSetting($this->dictionary->getName(), false);
        $additionalConfig = isset($dataSetting['additionalConfig']) ? json_decode($dataSetting['additionalConfig'], true, 512, JSON_THROW_ON_ERROR) : null;
        if (isset($additionalConfig['processCasesOptions'])) {
            $result = $additionalConfig['processCasesOptions'];
        }
        return $result;
    }

    public function tableExists($table) {
        try {
            $result = $this->conn->executeQuery("SELECT 1 FROM {$table} LIMIT 1");
        } catch (\Exception) {
            return false;
        }
        // ALW - By default PDO will not throw exceptions, so check result also.
        return $result !== false;
    }

    // public function IsValidSchema(): bool {
    //     $bind = [];
    //     //check the time stamp of dictionary in the meta table with the original dictionary timestamp.
    //     $isValid = false;
    //     try {
    //         if (!$this->tableExists("`cspro_meta`")) {
    //             return $isValid;
    //         }
    //         $stm = "SELECT source_modified_time FROM `cspro_meta` ";
    //         $stmt = $this->conn->executeQuery($stm);
    //         $result = $stmt->fetch();
    //         if ($result) {
    //             $stm = "SELECT count(*) FROM `cspro_dictionaries` "
    //                     . " WHERE  `dictionary_name` = :dictionaryName and `modified_time` = :source_modified_time";
    //             $bind['dictionaryName'] = $this->dictionaryName;
    //             $bind['source_modified_time'] = $result['source_modified_time'];

    //             $result = (int) $this->pdo->fetchValue($stm, $bind);
    //             $isValid = ($result === 1) ? true : false;
    //         }
    //     } catch (\Exception $e) {
    //         $strMsg = "Failed validating schema  " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
    //         $this->logger->error($strMsg, ["context" => (string) $e]);
    //         throw $e;
    //     }
    //     $this->logger->debug('The schema valid flag is ' . $isValid);
    //     return $isValid;
    // }

    public function IsValidSchema(): bool {
        $bind = [];
        //check the time stamp of dictionary in the meta table with the original dictionary timestamp.
        $isValid = false;

        //Récupération du label du dictionnaire concerné par les insertions dans la table labeldictionnaire_cspro_meta
        $dictionaryLabel = str_replace(" ", "_", str_replace("_DICT", "", $this->dictionary->getName()));

        try {
            if (!$this->tableExists( "".strtolower($dictionaryLabel)."_cspro_meta")) {
                return $isValid;
            }
            $stm = "SELECT source_modified_time FROM ".strtolower($dictionaryLabel)."_cspro_meta ";
            $stmt = $this->conn->executeQuery($stm);
            $result = $stmt->fetch();
            if ($result) {
                $stm = "SELECT count(*) FROM `cspro_dictionaries` "
                        . " WHERE  `dictionary_name` = :dictionaryName and `modified_time` = :source_modified_time";
                $bind['dictionaryName'] = $this->dictionaryName;
                $bind['source_modified_time'] = $result['source_modified_time'];

                $result = (int) $this->pdo->fetchValue($stm, $bind);
                $isValid = ($result === 1) ? true : false;
            }
        } catch (\Exception $e) {
            $strMsg = "Failed validating schema  " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
            $this->logger->error($strMsg, ["context" => (string) $e]);
            throw $e;
        }
        $this->logger->debug('The schema valid flag is ' . $isValid);
        return $isValid;
    }


    //reset in process jobs to not started at the start of the long process to be picked up again
    // public function resetInProcesssJobs(): int {
    //     $bind = [];
    //     try {
    //         $stm = "UPDATE `cspro_jobs` SET `status`= :status WHERE `status` = :in_process_jobs";
    //         $bind['status'] = self::JOB_STATUS_NOT_STARTED;
    //         $bind['in_process_jobs'] = self::JOB_STATUS_IN_PROCESS;
    //         $count = $this->conn->executeUpdate($stm, $bind);
    //     } catch (\Exception $e) {
    //         $strMsg = "Failed resetting jobs in schema  " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
    //         $this->logger->error($strMsg, ["context" => (string) $e]);
    //         throw $e;
    //     }
    //     return $count;
    // }


    public function resetInProcesssJobs(): int {
        $bind = [];
        //Récupération du label du dictionnaire concerné par les insertions dans la table labeldictionnaire_cspro_jobs
        $dictionaryLabel = str_replace(" ", "_", str_replace("_DICT", "", $this->dictionary->getName()));

        try {
            // Réinitialise IN_PROCESS **et FAILED** vers NOT_STARTED pour qu'ils
            // soient rejoués au prochain run. Sur master, un chunk échoué restait
            // IN_PROCESS et était donc retenté ; avec le nouveau statut FAILED il
            // faut préserver EXACTEMENT cette sémantique de retry, sinon un échec
            // transitoire (deadlock, timeout) devient une perte définitive de cas
            // (createJob avance le watermark au-delà du chunk jamais retraité).
            // Le marqueur FAILED reste donc visible seulement jusqu'au run suivant.
            $stm = "UPDATE ".strtolower($dictionaryLabel)."_cspro_jobs SET status= :status WHERE status IN (:in_process_jobs, :failed_jobs)";
            $bind['status'] = self::JOB_STATUS_NOT_STARTED;
            $bind['in_process_jobs'] = self::JOB_STATUS_IN_PROCESS;
            $bind['failed_jobs'] = self::JOB_STATUS_FAILED;
            $count = $this->conn->executeUpdate($stm, $bind);
        } catch (\Exception $e) {
            $strMsg = "Failed resetting jobs in schema  " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
            $this->logger->error($strMsg, ["context" => (string) $e]);
            throw $e;
        }
        return $count;
    }

    /**
     * Marque un job en échec dans la table <label>_cspro_jobs de la base CIBLE :
     * status = JOB_STATUS_FAILED et error_message = message lisible.
     *
     * - Portable (MySQL/PostgreSQL/SQL Server) : identifiants quotés via la
     *   plateforme DBAL de la connexion cible, jamais en dur.
     * - Best-effort : si l'écriture échoue (colonne absente sur un très vieux
     *   déploiement où la migration n'a pas pu s'appliquer, connexion coupée…),
     *   on logue en warning et on n'interrompt rien — le message reste dans les
     *   logs. Ne doit pas masquer l'erreur d'origine.
     *
     * @return bool true si le statut a été persisté, false sinon.
     */
    public function markJobFailed($jobId, string $errorMessage): bool {
        // Garde : initialize() peut échouer AVANT que $this->dictionary/$this->conn
        // soient définis (dictionnaire introuvable, params de connexion invalides).
        // Sans ce garde, null->getName()/null->getDatabasePlatform() lèverait un
        // \Error NON attrapé par le catch \Exception ci-dessous ni par le worker
        // -> fatal. On dégrade proprement : l'échec reste loggué, juste non persisté.
        if (empty($jobId) || $this->dictionary === null || $this->conn === null) {
            return false;
        }
        try {
            $dictionaryLabel = strtolower(str_replace(" ", "_", str_replace("_DICT", "", $this->dictionary->getName())));
            $platform = $this->conn->getDatabasePlatform();
            $qi = fn(string $id): string => $platform->quoteIdentifier($id);

            $stm = 'UPDATE ' . $qi($dictionaryLabel . '_cspro_jobs')
                 . ' SET ' . $qi('status') . ' = :status, ' . $qi('error_message') . ' = :errorMessage'
                 . ' WHERE ' . $qi('id') . ' = :id';
            $this->conn->executeStatement($stm, [
                'status'       => self::JOB_STATUS_FAILED,
                'errorMessage' => $errorMessage,
                'id'           => $jobId,
            ]);
            return true;
        } catch (\Throwable $e) {
            // \Throwable (pas seulement \Exception) : ne jamais laisser le
            // marquage d'échec provoquer un fatal qui masquerait l'erreur réelle.
            $this->logger->warning(
                "Could not persist FAILED status for JobID $jobId, Dictionary: " . $this->dictionaryName,
                ["context" => (string) $e]
            );
            return false;
        }
    }

    /**
     * Migration idempotente et portable : garantit que la table
     * <label>_cspro_jobs de la base CIBLE possède la colonne `error_message`
     * (ajoutée pour tracer les échecs de breakout). Les déploiements créés avant
     * cette colonne ne l'ont pas ; on l'ajoute à la volée.
     *
     * - Portable MySQL / PostgreSQL / SQL Server : le DDL ALTER est généré par la
     *   plateforme DBAL de la connexion cible (aucun DDL codé en dur).
     * - Idempotent : on introspecte les colonnes existantes avant tout ALTER.
     * - Non bloquant : si la table n'existe pas encore (tout premier run, avant
     *   création du schéma) ou si l'ALTER échoue, on logue en warning et on
     *   continue — cette migration ne doit JAMAIS empêcher un breakout.
     * - Ne reconstruit jamais le schéma (pas de drop) : IsValidSchema() ne
     *   regarde pas les colonnes, donc ajouter celle-ci n'entraîne aucun rebuild.
     */
    private function ensureJobsErrorColumn(): void {
        try {
            $dictionaryLabel = strtolower(str_replace(" ", "_", str_replace("_DICT", "", $this->dictionary->getName())));
            $tableName = $dictionaryLabel . '_cspro_jobs';

            // getSchemaManager() : conservé pour cohérence avec le reste de la
            // classe (cf. cleanDictionarySchema ligne ~211) et compatible DBAL 3.x.
            $schemaManager = $this->conn->getSchemaManager();

            // Chemin rapide (cas nominal : déjà migré) : ne lire QUE les colonnes
            // (1 requête) plutôt que listTableDetails (colonnes + FK + index).
            // ensureJobsErrorColumn tourne à chaque run de worker, sur chaque
            // thread — on garde ce chemin le plus léger possible.
            try {
                $existingColumns = $schemaManager->listTableColumns($tableName);
            } catch (\Throwable $notFound) {
                // Table pas encore créée : la définition du schéma inclut déjà la
                // colonne, rien à migrer.
                return;
            }
            foreach ($existingColumns as $col) {
                if (strtolower($col->getName()) === 'error_message') {
                    return; // déjà présente : idempotent, aucun autre appel DBAL.
                }
            }

            // Colonne absente (rare, une seule fois par déploiement). On charge la
            // table complète comme fromTable pour getAlterTableSQL (évite une
            // dépréciation DBAL et fiabilise le DDL généré selon la plateforme).
            $fromTable = $schemaManager->listTableDetails($tableName);

            // Génère l'ALTER TABLE ... ADD error_message via la plateforme cible.
            $platform = $this->conn->getDatabasePlatform();
            $tableDiff = new \Doctrine\DBAL\Schema\TableDiff(
                $tableName,
                [
                    'error_message' => new \Doctrine\DBAL\Schema\Column(
                        'error_message',
                        \Doctrine\DBAL\Types\Type::getType('text'),
                        ['notnull' => false, 'default' => null]
                    ),
                ],
                [], [], [], [], [],
                $fromTable
            );
            foreach ($platform->getAlterTableSQL($tableDiff) as $sql) {
                $this->conn->executeStatement($sql);
            }
            $this->logger->info("Added error_message column to $tableName (breakout failure tracking migration).");
        } catch (\Exception $e) {
            // Non bloquant : le breakout doit tourner même si la migration échoue.
            $this->logger->warning(
                "Could not ensure error_message column on cspro_jobs for Dictionary: " . $this->dictionaryName,
                ["context" => (string) $e]
            );
        }
    }


//     public function processNextJob($maxCasesPerChunk): int {
//         $bind = [];
//         $jobId = 0;
// //find a job that is not being processed and update its status to processing 
//         try {
//             $stm = "SELECT `id` FROM `cspro_jobs` "
//                     . " WHERE  `status` = " . self::JOB_STATUS_NOT_STARTED . " ORDER BY `id`  LIMIT 1 ";
//             $stmt = $this->conn->prepare($stm);
//             $resultSet = $stmt->execute();
//             $result = $resultSet->fetchAllAssociative();
//             $jobId = (is_countable($result) ? count($result) : 0) > 0 ? $result[0]['id'] : $this->createJob($maxCasesPerChunk);
//             if ($jobId) {
//                 $stm = "UPDATE `cspro_jobs` SET `status`= :status WHERE `id` = :id";
//                 $bind['status'] = self::JOB_STATUS_IN_PROCESS;
//                 $bind['id'] = $jobId;
//                 $this->conn->executeUpdate($stm, $bind);
//             }
//         } catch (\Exception $e) {
//             $strMsg = "Failed getting next job from database:  " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
//             $this->logger->error($strMsg, ["context" => (string) $e]);
//             throw $e;
//         }
//         return $jobId;
//     }


public function processNextJob($maxCasesPerChunk): int {
    //Récupération du label du dictionnaire concerné par les insertions dans la table labeldictionnaire_cspro_jobs
    $dictionaryLabel = str_replace(" ", "_", str_replace("_DICT", "", $this->dictionary->getName()));

    $bind = [];
    $jobId = 0;
    // Community layer: claim (or create) the next job under an exclusive lock.
    //
    // The breakout runs several worker processes per dictionary (--threads,
    // 3 by default). Reading the next NOT_STARTED job, or creating one from the
    // last job's watermark, and then marking it IN_PROCESS were separate steps:
    // two workers in that gap could take the same job, or create two jobs over
    // the same case range, and write the same cases twice into the target.
    //
    // The workers are always spawned on the same host by one runner (itself
    // guarded by LockableTrait), so an flock() on a per-target, per-dictionary
    // file serialises the claim on every engine (MySQL, PostgreSQL, SQL Server)
    // without a database-specific lock clause. The lock is held only for the
    // claim, never while cases are processed.
    $lockHandle = $this->acquireJobClaimLock($dictionaryLabel);
    try {
        $stm = "SELECT id FROM ".strtolower($dictionaryLabel)."_cspro_jobs "
        . " WHERE  status = " . self::JOB_STATUS_NOT_STARTED . " ORDER BY id  LIMIT 1 ";

        $stmt = $this->conn->prepare($stm);
        $resultSet = $stmt->execute();
        $result = $resultSet->fetchAllAssociative();
        $jobId = (is_countable($result) ? count($result) : 0) > 0 ? $result[0]['id'] : $this->createJob($maxCasesPerChunk);
        if ($jobId) {
            $stm = "UPDATE ".strtolower($dictionaryLabel)."_cspro_jobs SET status= :status WHERE id = :id";
            $bind['status'] = self::JOB_STATUS_IN_PROCESS;
            $bind['id'] = $jobId;
            $this->conn->executeUpdate($stm, $bind);
        }
    } catch (\Exception $e) {
        $strMsg = "Failed getting next job from database:  " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
        $this->logger->error($strMsg, ["context" => (string) $e]);
        throw $e;
    } finally {
        $this->releaseJobClaimLock($lockHandle);
    }
    return $jobId;
}

/**
 * Exclusive, blocking lock shared by the breakout workers of one dictionary
 * on one target database. Returns null (no lock) if the lock file cannot be
 * opened, so a read-only temp directory degrades to the previous behaviour
 * instead of stopping the breakout.
 *
 * @return resource|null
 */
private function acquireJobClaimLock(string $dictionaryLabel) {
    $key = md5(($this->connectionParams['host'] ?? '') . '|' . ($this->connectionParams['port'] ?? '')
            . '|' . ($this->connectionParams['dbname'] ?? '') . '|' . strtolower($dictionaryLabel));
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'csweb-breakout-claim-' . $key . '.lock';
    $handle = @fopen($file, 'c');
    if ($handle === false) {
        $this->logger->warning('Breakout job claim lock unavailable, continuing without it: ' . $file);
        return null;
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        $this->logger->warning('Breakout job claim lock could not be acquired, continuing without it: ' . $file);
        return null;
    }
    return $handle;
}

/** @param resource|null $handle */
private function releaseJobClaimLock($handle): void {
    if (is_resource($handle)) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}



//     public function createJob($maxCasesPerChunk): int {
//         $bind = [];
//         //if a job already exists - get the endCaseId and endRevision if there are no cases at this revision 
// //SELECT the most recent job and get the endCaseId and endRevision 
//         $jobId = 0;
//         $stm = "SELECT `id`, `start_caseid`, `start_revision`, `end_caseid`, `end_revision`, `cases_processed`, `status` FROM `cspro_jobs` "
//                 . "ORDER BY `id` DESC LIMIT 1 ";

//         try {
//             $stmt = $this->conn->prepare($stm);
//             $resultSet = $stmt->execute();
//             $result = $resultSet->fetchAllAssociative();
//             $endRevision = 0;
//             $endCaseId = 0;
//             if ($result) {
//                 $endRevision = $result[0]['end_revision'];
//                 $endCaseId = $result[0]['end_caseid'];
//             }
// //select cases from the source cases  table  where revision = end_revision  end_revision id > end_caseid 
//             $stm = "SELECT `id`, `revision` FROM " . $this->dictionaryName . " WHERE revision = :endRevision and `id` > :endCaseId  "
//                     . " UNION "
//                     . "SELECT `id`, `revision` FROM " . $this->dictionaryName . " WHERE revision > :endRevision "
//                     . "ORDER BY `revision`, `id` LIMIT :limit";

//             $limit = $maxCasesPerChunk;
//             $stmt = $this->pdo->prepare($stm);
//             $stmt->bindParam(':limit', $limit, \PDO::PARAM_INT);
//             $stmt->bindParam(':endCaseId', $endCaseId, \PDO::PARAM_INT);
//             $stmt->bindParam(':endRevision', $endRevision, \PDO::PARAM_INT);

//             $stmt->execute();
//             $result = $stmt->fetchAll();
//             if ($result) {
//                 unset($bind);
//                 $bind['startCaseId'] = $result[0]['id'];
//                 $bind['startRevision'] = $result[0]['revision'];
//                 $bind['endCaseId'] = $result[count($result) - 1]['id'];
//                 $bind['endRevision'] = $result[count($result) - 1]['revision'];
//                 $bind['cases_to_process'] = count($result);
//                 $stm = "INSERT INTO `cspro_jobs`(`start_caseid`, `start_revision`, `end_caseid`, `end_revision` ,`cases_to_process`) "
//                         . "VALUES (:startCaseId, :startRevision, :endCaseId, :endRevision, :cases_to_process)";
//                 $stmt = $this->conn->executeUpdate($stm, $bind);
//                 $jobId = $this->conn->lastInsertId();
//             }
//             return $jobId;
//         } catch (\Exception $e) {
//             $strMsg = "Failed creating job in database:  " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
//             $this->logger->error($strMsg, ["context" => (string) $e]);
//             throw $e;
//         }
//     }


public function createJob($maxCasesPerChunk): int {
    //Récupération du label du dictionnaire concerné par les requetes sur la table labeldictionnaire_cspro_jobs
    $dictionaryLabel = str_replace(" ", "_", str_replace("_DICT", "", $this->dictionary->getName()));

    $bind = [];
    //if a job already exists - get the endCaseId and endRevision if there are no cases at this revision 
    //SELECT the most recent job and get the endCaseId and endRevision 
    $jobId = 0;

    $stm = "SELECT id, start_caseid, start_revision, end_caseid, end_revision, cases_processed, status FROM ".strtolower($dictionaryLabel)."_cspro_jobs "
            . "ORDER BY id DESC LIMIT 1 ";
    try {
        $stmt = $this->conn->prepare($stm);
        $resultSet = $stmt->execute();
        $result = $resultSet->fetchAllAssociative();
        $endRevision = 0;
        $endCaseId = 0;
        if ($result) {
            $endRevision = $result[0]['end_revision'];
            $endCaseId = $result[0]['end_caseid'];
        }
    //select cases from the source cases  table  where revision = end_revision  end_revision id > end_caseid 
        $stm = "SELECT `id`, `revision` FROM " . $this->dictionaryName . " WHERE revision = :endRevision and `id` > :endCaseId  "
                . " UNION "
                . "SELECT `id`, `revision` FROM " . $this->dictionaryName . " WHERE revision > :endRevision "
                . "ORDER BY `revision`, `id` LIMIT :limit";

        $limit = $maxCasesPerChunk;
        $stmt = $this->pdo->prepare($stm);
        $stmt->bindParam(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindParam(':endCaseId', $endCaseId, \PDO::PARAM_INT);
        $stmt->bindParam(':endRevision', $endRevision, \PDO::PARAM_INT);

        $stmt->execute();
        $result = $stmt->fetchAll();
        if ($result) {
            unset($bind);
            $bind['startCaseId'] = $result[0]['id'];
            $bind['startRevision'] = $result[0]['revision'];
            $bind['endCaseId'] = $result[count($result) - 1]['id'];
            $bind['endRevision'] = $result[count($result) - 1]['revision'];
            $bind['cases_to_process'] = count($result);
            $stm = "INSERT INTO ".strtolower($dictionaryLabel)."_cspro_jobs(start_caseid, start_revision, end_caseid, end_revision ,cases_to_process) "
            . "VALUES (:startCaseId, :startRevision, :endCaseId, :endRevision, :cases_to_process)";
            $stmt = $this->conn->executeUpdate($stm, $bind);
            $jobId = $this->conn->lastInsertId();
        }
        return $jobId;
    } catch (\Exception $e) {
        $strMsg = "Failed creating job in database:  " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
        $this->logger->error($strMsg, ["context" => (string) $e]);
        throw $e;
    }
}


    public function blobBreakOut($jobId, $processCasesOptions) {
        //$dictionary, PdoHelper $sourceDB, $targetDB, $jobID 
        //select cases from sourceDB and generate insertSQL to insert/update the case 
        try {
            $questionnaireSerializer = new MySQLQuestionnaireSerializer($this->dictionary, $jobId, $this->pdo, $this->conn, $this->logger);
            $questionnaireSerializer->serializeQuestionnaries($processCasesOptions);
        } catch (\Exception $e) {
            $strMsg = "Failed processing questionnaires for JobId: " . $jobId . " in database:  " . $this->connectionParams['dbname'] . " while processsing Dictionary: " . $this->dictionaryName;
            $this->logger->error($strMsg, ["context" => (string) $e]);
            throw new \Exception($strMsg, 0, $e);
        }
    }

}
