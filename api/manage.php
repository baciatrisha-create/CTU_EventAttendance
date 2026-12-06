<?php
require_once __DIR__ . '/../config/bootstrap.php';

$user = require_login();
$action = $_GET['action'] ?? 'overview';
$userId = (int)$user['user_id'];
$isAdmin = $user['role'] === 'admin';

if (!$isAdmin && !is_staff($user)) {
    respond(['success' => false, 'message' => 'Access denied.'], 403);
}

if ($action === 'overview') {

    $sql = 'SELECT event_id, title, event_date, attendance_closed FROM events';

    if (!$isAdmin) {
        $sql .= " WHERE event_id IN
                  (SELECT event_id FROM event_staff WHERE user_id = $userId)";
    }

    $out = [
        'success' => true,
        'role' => $user['role'],
        'my_id' => $userId,
        'events' => $conn->query($sql . ' ORDER BY event_date DESC')->fetch_all(MYSQLI_ASSOC)
    ];

    if ($isAdmin) {
        $out['staff'] = $conn->query(
            "SELECT user_id, full_name, email, role FROM users
             WHERE role <> 'user' ORDER BY role, full_name"
        )->fetch_all(MYSQLI_ASSOC);

        $out['assignments'] = $conn->query(
            'SELECT s.event_id, s.user_id, e.title, u.full_name
             FROM event_staff s
             JOIN events e ON e.event_id = s.event_id
             JOIN users u ON u.user_id = s.user_id
             ORDER BY e.event_date DESC'
        )->fetch_all(MYSQLI_ASSOC);

        $out['masterlist_count'] = (int)$conn->query(
            'SELECT COUNT(*) n FROM student_masterlist'
        )->fetch_assoc()['n'];
    }

    respond($out);
}

// Everything below changes data and is for administrators only.
require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'message' => 'Invalid request method.'], 405);
}

require_csrf();

$data = input_json();

if ($action === 'create_staff') {

    $schoolId = trim($data['school_id'] ?? '');
    $name = trim($data['full_name'] ?? '');
    $email = strtolower(trim($data['email'] ?? ''));
    $password = (string)($data['password'] ?? '');
    $role = $data['role'] ?? '';

    if (
        !$schoolId || !$name ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        strlen($password) < 8 ||
        !in_array($role, ['admin', 'organizer', 'adviser'], true)
    ) {
        respond(['success' => false, 'message' => 'Complete all fields (password: 8+ characters).'], 422);
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    try {
        $stmt = $conn->prepare(
            "INSERT INTO users
                (school_id, full_name, email, password_hash, role, department, program)
             VALUES (?, ?, ?, ?, ?, 'Administration', '-')"
        );
        $stmt->bind_param('sssss', $schoolId, $name, $email, $hash, $role);
        $stmt->execute();
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() === 1062) {
            respond(['success' => false, 'message' => 'The ID or email is already registered.'], 409);
        }
        throw $e;
    }

    respond(['success' => true, 'message' => 'Account created.']);
}

if ($action === 'delete_staff') {

    $id = (int)($data['user_id'] ?? 0);

    if ($id === $userId) {
        respond(['success' => false, 'message' => 'You cannot delete your own account.'], 422);
    }

    $stmt = $conn->prepare("DELETE FROM users WHERE user_id = ? AND role <> 'user'");
    $stmt->bind_param('i', $id);
    $stmt->execute();

    respond(['success' => true, 'message' => 'Account deleted.']);
}

if ($action === 'assign' || $action === 'unassign') {

    $eventId = (int)($data['event_id'] ?? 0);
    $staffId = (int)($data['user_id'] ?? 0);

    if ($action === 'assign') {
        // Only organizers and advisers can be assigned.
        $stmt = $conn->prepare(
            "INSERT IGNORE INTO event_staff (event_id, user_id)
             SELECT e.event_id, u.user_id FROM events e, users u
             WHERE e.event_id = ? AND u.user_id = ?
             AND u.role IN ('organizer', 'adviser')"
        );
    } else {
        $stmt = $conn->prepare('DELETE FROM event_staff WHERE event_id = ? AND user_id = ?');
    }

    $stmt->bind_param('ii', $eventId, $staffId);
    $stmt->execute();

    respond(['success' => true, 'message' => 'Assignment updated.']);
}

if ($action === 'import') {

    $lines = preg_split('/\r\n|\r|\n/', (string)($data['csv'] ?? ''));
    $stmt = $conn->prepare(
        'INSERT INTO student_masterlist (school_id, last_name) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE last_name = VALUES(last_name)'
    );
    $saved = 0;

    $conn->begin_transaction();

    foreach ($lines as $line) {
        $row = str_getcsv($line, ',', '"', '');
        $id = trim(str_replace("\xEF\xBB\xBF", '', (string)($row[0] ?? '')));
        $last = trim((string)($row[1] ?? ''));

        // Skip blank lines and the header row.
        if ($id === '' || $last === '' || strtolower($id) === 'school_id') {
            continue;
        }

        $stmt->bind_param('ss', $id, $last);
        $stmt->execute();
        $saved++;
    }

    $conn->commit();

    respond(['success' => true, 'message' => "$saved student(s) imported."]);
}

respond(['success' => false, 'message' => 'Unknown action.'], 404);