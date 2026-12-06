<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) &&
                   $_SERVER['HTTPS'] !== 'off'
    ]);

    session_start();
}

require_once __DIR__ . '/database.php';

// Generate a CSRF token for the current session.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Return the current CSRF token.
function get_csrf_token(): string {
    return $_SESSION['csrf_token'];
}

// Validate CSRF token on requests that modify data.

function require_csrf(): void {

    $sessionToken = $_SESSION['csrf_token'] ?? '';
    $requestToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

    if (
        !is_string($sessionToken) ||
        !is_string($requestToken) ||
        $sessionToken === '' ||
        $requestToken === '' ||
        !hash_equals($sessionToken, $requestToken)
    ) {
        respond([
            'success' => false,
            'message' => 'Security verification failed. Please refresh the page and try again.'
        ], 403);
    }
}


function respond(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function input_json(): array {
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : $_POST;
}

function require_login(): array {
    if (empty($_SESSION['user'])) {
        respond([
            'success' => false,
            'message' => 'Please log in first.'
        ], 401);
    }

    // Re-check the database so removed or changed accounts lose access.
    global $conn;

    $id = (int)$_SESSION['user']['user_id'];
    $stmt = $conn->prepare('SELECT role FROM users WHERE user_id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();

    if (!$row) {
        $_SESSION = [];
        respond([
            'success' => false,
            'message' => 'Please log in first.'
        ], 401);
    }

    $_SESSION['user']['role'] = $row['role'];

    return $_SESSION['user'];
}

function require_admin(): array {
    $user = require_login();

    if ($user['role'] !== 'admin') {
        respond([
            'success' => false,
            'message' => 'Administrator access required.'
        ], 403);
    }
    return $user;
}

function is_staff(array $user): bool {
    return in_array($user['role'], ['organizer', 'adviser'], true);
}

// Admins manage every event; organizers and advisers only assigned ones.
function require_event_manager(int $eventId): array {
    global $conn;

    $user = require_login();

    if ($user['role'] === 'admin') {
        return $user;
    }

    if (is_staff($user)) {
        $userId = (int)$user['user_id'];
        $stmt = $conn->prepare(
            'SELECT 1 FROM event_staff WHERE event_id = ? AND user_id = ?'
        );
        $stmt->bind_param('ii', $eventId, $userId);
        $stmt->execute();

        if ($stmt->get_result()->fetch_row()) {
            return $user;
        }
    }

    respond([
        'success' => false,
        'message' => 'You are not assigned to this event.'
    ], 403);
}