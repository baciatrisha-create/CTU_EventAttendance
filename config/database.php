<?php
declare(strict_types=1);

$host = 'localhost';
$dbname = 'ctu_eventattendance';
$username = 'root';
$password = ''; // Default XAMPP MySQL password is usually blank.

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
        $conn = new mysqli($host, $username, $password, $dbname);
    $conn->set_charset('utf8mb4');
    $conn->query("SET time_zone = '+08:00'");
} catch (mysqli_sql_exception $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Database connection failed. Check config/database.php.']);
    exit;
}
