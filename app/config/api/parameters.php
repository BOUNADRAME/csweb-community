<?php

include_once __DIR__ . '/../../../src/AppBundle/config.php';
include_once __DIR__ . '/../../../src/AppBundle/version.php';

$container->setParameter('database_port', 3306);
$container->setParameter('database_host', DBHOST);
$container->setParameter('database_name', DBNAME);
$container->setParameter('database_user', DBUSER);
$password = DBPASS;
$password = str_replace("%", "%%", $password); //escape % character if any in the password
$container->setParameter('database_password', $password);
$container->setParameter('cspro_rest_api_url', API_URL);
// Internal API URL for server-side calls (HttpHelper).
// Community layer: inside the Docker image the API is always served by the
// container's own Apache, at http://127.0.0.1/api/. The previous rule only
// removed the port of the public URL (https://example.org:8443/api/ became
// https://example.org/api/): every page then called the API through the
// public address, on another port, often answered by something else or
// not at all, and the pages showed "undefined" from time to time.
// CSWEB_INTERNAL_API_URL overrides it when needed.
$internalApiUrl = API_URL;
if (getenv('CSWEB_INTERNAL_API_URL')) {
    $internalApiUrl = rtrim(getenv('CSWEB_INTERNAL_API_URL'), '/') . '/';
} elseif (file_exists('/.dockerenv') || getenv('BREAKOUT_MODE') !== false) {
    $internalApiUrl = 'http://127.0.0.1/api/';
}
$container->setParameter('cspro_internal_api_url', $internalApiUrl);
$container->setParameter('csweb_api_files_folder', FILES_FOLDER);
$container->setParameter('csweb_api_default_timezone', DEFAULT_TIMEZONE);
$container->setParameter('csweb_max_script_execution_time', MAX_EXECUTION_TIME);
$container->setParameter('enable_oauth', ENABLE_OAUTH);

$container->setParameter('cspro_version', CSPRO_VERSION);
$container->setParameter('csweb_api_schema_version', SCHEMA_VERSION);
$container->setParameter('csweb_api_version', API_VERSION);

$container->setParameter('csweb_log_level', CSWEB_LOG_LEVEL);
switch (strtolower(CSWEB_LOG_LEVEL)) {
    case 'debug':
        $container->setParameter('csweb_db_log_level', Monolog\Logger::DEBUG);
        break;
    case 'error':
        $container->setParameter('csweb_db_log_level', Monolog\Logger::ERROR);
        break;
    case 'info':
        $container->setParameter('csweb_db_log_level', Monolog\Logger::INFO);
        break;
    case 'notice':
        $container->setParameter('csweb_db_log_level', Monolog\Logger::NOTICE);
        break;
    case 'warning':
        $container->setParameter('csweb_db_log_level', Monolog\Logger::WARNING);
        break;
    default: 
        $container->setParameter('csweb_db_log_level', Monolog\Logger::ERROR);
}
$container->setParameter('csweb_process_cases_log_level', CSWEB_PROCESS_CASES_LOG_LEVEL);


