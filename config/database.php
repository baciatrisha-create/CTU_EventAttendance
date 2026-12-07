<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');

$readEnv = static function (string ...$names): ?string {
    foreach ($names as $name) {
        $value = getenv($name);

        if ($value !== false && $value !== '') {
            return $value;
        }
    }

    return null;
};

$host = $readEnv('MYSQLHOST', 'MYSQL_HOST');
$dbname = $readEnv('MYSQLDATABASE', 'MYSQL_DATABASE');
$username = $readEnv('MYSQLUSER', 'MYSQL_USER');
$password = $readEnv('MYSQLPASSWORD', 'MYSQL_PASSWORD');
$portValue = $readEnv('MYSQLPORT', 'MYSQL_PORT') ?? '3306';

$missingSettings = [];
foreach ([
    'MYSQLHOST' => $host,
    'MYSQLDATABASE' => $dbname,
    'MYSQLUSER' => $username,
    'MYSQLPASSWORD' => $password
] as $setting => $value) {
    if ($value === null) {
        $missingSettings[] = $setting;
    }
}

if (!ctype_digit($portValue) || (int)$portValue < 1 || (int)$portValue > 65535) {
    $missingSettings[] = 'MYSQLPORT';
}

if ($missingSettings) {
    error_log('DB configuration error: missing or invalid settings: ' . implode(', ', $missingSettings));
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Database configuration is incomplete.']);
    exit;
}

$port = (int)$portValue;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = mysqli_init();
    $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
    $conn->options(MYSQLI_INIT_COMMAND, "SET time_zone = '+08:00'");
    $conn->real_connect($host, $username, $password, $dbname, $port);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    error_log('DB connection error: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Database connection failed.']);
    exit;
}