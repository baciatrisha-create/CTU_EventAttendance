<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');

$isLocal  = getenv('MYSQLHOST') === false;
$host     = getenv('MYSQLHOST')     ?: ($isLocal ? 'mysql.railway.internal' : '');
$dbname   = getenv('MYSQL_DATABASE') ?: ($isLocal ? 'ctu_eventattendance' : '');
$username = getenv('MYSQLUSER')     ?: ($isLocal ? 'root' : '');
$password = getenv('MYSQLPASSWORD') ?: ($isLocal ? 'pqUEHLfYaXyRlfdmzKqHnmyEVOIGYWGn' : '');
$port     = (int)(getenv('MYSQLPORT') ?: 3306);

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