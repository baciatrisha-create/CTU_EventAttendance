<?php
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/notify.php';
$user = require_login();
$action = $_GET['action'] ?? 'list';


// =====================================
// HELPER: CHECK EVENT TARGET ELIGIBILITY
// =====================================

function isEligibleForEvent($user, $target)
{
    $userType = strtolower(trim($user['user_type'] ?? ''));
    $department = trim($user['department'] ?? '');
    $program = trim($user['program'] ?? '');

    if ($target === 'All Students') {
        return $userType === 'student';
    }

    if ($target === 'All Faculty') {
        return $userType === 'faculty';
    }

    if ($target === 'All Students and Faculty') {
        return in_array($userType, ['student', 'faculty'], true);
    }

    if (
        $target === 'Department of Education' ||
        $target === 'Department of Technology and Engineering'
    ) {
        return $department === $target &&
            in_array($userType, ['student', 'faculty'], true);
    }

    return $program === $target &&
        in_array($userType, ['student', 'faculty'], true);
}


// =====================================
// HELPER: GPS DISTANCE CALCULATION
// =====================================

function calculateDistance($lat1, $lon1, $lat2, $lon2)
{
    $earthRadius = 6371000;

    $lat1 = deg2rad($lat1);
    $lon1 = deg2rad($lon1);
    $lat2 = deg2rad($lat2);
    $lon2 = deg2rad($lon2);

    $differenceLat = $lat2 - $lat1;
    $differenceLon = $lon2 - $lon1;

    $a =
        sin($differenceLat / 2) ** 2 +
        cos($lat1) *
        cos($lat2) *
        sin($differenceLon / 2) ** 2;

    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

    return $earthRadius * $c;
}


// =====================================
// HELPER: ROTATING QR TOKEN
// =====================================

const QR_INTERVAL = 30; // seconds per QR code

function makeQrToken($secret, $eventId, $window)
{
    return hash_hmac('sha256', $eventId . '|' . $window, $secret);
}

function isValidQrToken($secret, $eventId, $token)
{
    $now = intdiv(time(), QR_INTERVAL);

    // Allow two older codes to cover slow GPS and networks.
    for ($age = 0; $age <= 2; $age++) {
        if (hash_equals(makeQrToken($secret, $eventId, $now - $age), $token)) {
            return true;
        }
    }

    return false;
}


// =====================================
// ADMIN: GET CURRENT QR TOKEN
// =====================================

if ($action === 'qr') {

    $eventId = (int)($_GET['event_id'] ?? 0);

    require_event_manager($eventId);

    // Create the event's secret the first time it is needed.
    $secret = bin2hex(random_bytes(32));

    $stmt = $conn->prepare(
        'UPDATE events SET qr_secret = ?
         WHERE event_id = ? AND qr_secret IS NULL'
    );
    $stmt->bind_param('si', $secret, $eventId);
    $stmt->execute();

    $stmt = $conn->prepare(
        'SELECT qr_secret, attendance_closed FROM events WHERE event_id = ?'
    );
    $stmt->bind_param('i', $eventId);
    $stmt->execute();
    $event = $stmt->get_result()->fetch_assoc();

    if (!$event) {
        respond(['success' => false, 'message' => 'Event not found.'], 404);
    }

    if ((int)$event['attendance_closed'] === 1) {
        respond(['success' => false, 'message' => 'Attendance is already closed.'], 409);
    }

    respond([
        'success' => true,
        'token' => makeQrToken($event['qr_secret'], $eventId, intdiv(time(), QR_INTERVAL)),
        'expires_in' => QR_INTERVAL - (time() % QR_INTERVAL)
    ]);
}


// =====================================
// CSRF PROTECTION
// =====================================

if (in_array($action, ['checkin', 'close'], true)) {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond([
            'success' => false,
            'message' => 'Invalid request method.'
        ], 405);
    }

    require_csrf();
}


// =====================================
// CHECK IN: TIME IN / TIME OUT
// WITH SERVER-SIDE GPS VERIFICATION
// =====================================

if ($action === 'checkin') {

    if ($user['role'] !== 'user') {
        respond([
            'success' => false,
            'message' => 'Only student and faculty accounts can check in.'
        ], 403);
    }

    $data = input_json();

    $eventId = filter_var(
        $data['event_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    $latitude = filter_var(
        $data['latitude'] ?? null,
        FILTER_VALIDATE_FLOAT
    );

    $longitude = filter_var(
        $data['longitude'] ?? null,
        FILTER_VALIDATE_FLOAT
    );

    if (!$eventId || $eventId < 1) {
        respond([
            'success' => false,
            'message' => 'A valid event is required.'
        ], 422);
    }

    if (
        $latitude === false ||
        $longitude === false ||
        $latitude === null ||
        $longitude === null ||
        !is_finite((float)$latitude) ||
        !is_finite((float)$longitude) ||
        abs((float)$latitude) > 90 ||
        abs((float)$longitude) > 180
    ) {
        respond([
            'success' => false,
            'message' => 'Valid GPS coordinates are required.'
        ], 422);
    }

    $userId = (int)$user['user_id'];
    $qrToken = is_string($data['qr_token'] ?? null) ? $data['qr_token'] : '';

    try {

        $conn->begin_transaction();

        // Lock event to prevent check-in and closing conflicts.
        $stmt = $conn->prepare(
            'SELECT
                event_id,
                title,
                event_date,
                target_group,
                attendance_closed,
                latitude,
                longitude,
                radius_meters,
                start_time,
                grace_minutes,
                qr_secret
             FROM events
             WHERE event_id = ?
             FOR UPDATE'
        );

        $stmt->bind_param('i', $eventId);
        $stmt->execute();

        $event = $stmt->get_result()->fetch_assoc();

        if (!$event) {
            $conn->rollback();

            respond([
                'success' => false,
                'message' => 'Event not found.'
            ], 404);
        }

        // Check event status.
        if ((int)$event['attendance_closed'] === 1) {
            $conn->rollback();

            respond([
                'success' => false,
                'message' => 'Attendance for this event is already closed.'
            ], 403);
        }

        // Check event date.
        if ($event['event_date'] !== date('Y-m-d')) {
            $conn->rollback();

            respond([
                'success' => false,
                'message' => 'Attendance can only be recorded on the event date.'
            ], 422);
        }

        // Check the rotating QR code.
        if (
            empty($event['qr_secret']) ||
            !isValidQrToken($event['qr_secret'], (int)$eventId, $qrToken)
        ) {
            $conn->rollback();

            respond([
                'success' => false,
                'message' => 'This QR code has expired. Scan the code currently on screen.'
            ], 403);
        }

        // Late if after the start time plus the grace period.
        $isLate = 0;

        if (!empty($event['start_time'])) {
            $deadline = strtotime($event['event_date'] . ' ' . $event['start_time'])
                + (int)$event['grace_minutes'] * 60;
            $isLate = time() > $deadline ? 1 : 0;
        }

        $timeInMessage = $isLate
            ? 'Time In recorded. You are marked LATE.'
            : 'Time In recorded successfully.';

        // Check target eligibility.
        if (!isEligibleForEvent($user, $event['target_group'])) {
            $conn->rollback();

            respond([
                'success' => false,
                'message' => 'This event is not intended for your account.'
            ], 403);
        }

        // GPS coordinates must exist in the event record.
        if (
            $event['latitude'] === null ||
            $event['longitude'] === null
        ) {
            $conn->rollback();

            respond([
                'success' => false,
                'message' => 'Event GPS location has not been configured.'
            ], 422);
        }

        // Validate saved event coordinates.
        $eventLatitude = (float)$event['latitude'];
        $eventLongitude = (float)$event['longitude'];
        $radius = (int)$event['radius_meters'];

        if (
            !is_finite($eventLatitude) ||
            !is_finite($eventLongitude) ||
            abs($eventLatitude) > 90 ||
            abs($eventLongitude) > 180 ||
            !in_array($radius, [50, 100, 150, 200], true)
        ) {
            $conn->rollback();

            respond([
                'success' => false,
                'message' => 'Event GPS settings are invalid.'
            ], 500);
        }

        // Calculate distance on the server.
        $distance = calculateDistance(
            $eventLatitude,
            $eventLongitude,
            (float)$latitude,
            (float)$longitude
        );

        if ($distance > $radius) {
            $conn->rollback();

            respond([
                'success' => false,
                'message' => 'You are outside the allowed attendance location.',
                'distance_meters' => (int)round($distance),
                'allowed_radius' => $radius
            ], 403);
        }

        // Lock existing attendance record.
        $stmt = $conn->prepare(
            'SELECT
                attendance_id,
                status,
                time_in,
                time_out
             FROM attendance
             WHERE event_id = ?
             AND user_id = ?
             FOR UPDATE'
        );

        $stmt->bind_param('ii', $eventId, $userId);
        $stmt->execute();

        $record = $stmt->get_result()->fetch_assoc();


        // FIRST SCAN: TIME IN

        if (!$record) {

            $stmt = $conn->prepare(
                "INSERT INTO attendance
                    (event_id, user_id, status, time_in, is_late)
                 VALUES (?, ?, 'Present', NOW(), ?)"
            );

            $stmt->bind_param('iii', $eventId, $userId, $isLate);
            $stmt->execute();

            $conn->commit();

            respondThenRun([
                'success' => true,
                'action' => 'time_in',
                'message' => $timeInMessage
            ], fn() => sendAttendanceConfirmation(
                $user, $event['title'], $isLate ? 'Time In recorded (LATE)' : 'Time In recorded'
            ));
        }

        // Do not modify Absent records.
        if ($record['status'] !== 'Present') {

            $conn->rollback();

            respond([
                'success' => false,
                'message' => 'Your attendance is marked Absent.'
            ], 403);
        }


        // EXISTING RECORD WITHOUT TIME IN

        if (empty($record['time_in'])) {

            $attendanceId = (int)$record['attendance_id'];

            $stmt = $conn->prepare(
                'UPDATE attendance
                 SET time_in = NOW(), is_late = ?
                 WHERE attendance_id = ?
                 AND time_in IS NULL'
            );

            $stmt->bind_param('ii', $isLate, $attendanceId);
            $stmt->execute();

            if ($stmt->affected_rows !== 1) {
                $conn->rollback();

                respond([
                    'success' => false,
                    'message' => 'Time In could not be recorded. Please try again.'
                ], 409);
            }

            $conn->commit();

            respondThenRun([
                'success' => true,
                'action' => 'time_in',
                'message' => $timeInMessage
            ], fn() => sendAttendanceConfirmation(
                $user, $event['title'], $isLate ? 'Time In recorded (LATE)' : 'Time In recorded'
            ));
        }


        // SECOND SCAN: TIME OUT

        if (empty($record['time_out'])) {

            $attendanceId = (int)$record['attendance_id'];

            $stmt = $conn->prepare(
                'UPDATE attendance
                 SET time_out = NOW()
                 WHERE attendance_id = ?
                 AND time_out IS NULL'
            );

            $stmt->bind_param('i', $attendanceId);
            $stmt->execute();

            if ($stmt->affected_rows !== 1) {
                $conn->rollback();

                respond([
                    'success' => false,
                    'message' => 'Time Out could not be recorded. Please try again.'
                ], 409);
            }

            $conn->commit();

            respondThenRun([
                'success' => true,
                'action' => 'time_out',
                'message' => 'Time Out recorded successfully.'
            ], fn() => sendAttendanceConfirmation(
                $user, $event['title'], 'Time Out recorded'
            ));
        }


        // THIRD SCAN: ALREADY COMPLETE

        $conn->rollback();

        respond([
            'success' => false,
            'message' => 'Time In and Time Out are already recorded.'
        ], 409);

    } catch (Throwable $e) {

        try {
            $conn->rollback();
        } catch (Throwable $rollbackError) {
            // Ignore rollback errors.
        }

        error_log($e->getMessage());

        if ((int)$e->getCode() === 1062) {
            respond([
                'success' => false,
                'message' => 'Attendance already exists. Please refresh and try again.'
            ], 409);
        }

        respond([
            'success' => false,
            'message' => 'Unable to record attendance. Please try again.'
        ], 500);
    }
}


// =====================================
// CLOSE ATTENDANCE
// AUTOMATICALLY MARK ABSENT
// =====================================

if ($action === 'close') {

    $data = input_json();

    $eventId = filter_var(
        $data['event_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$eventId || $eventId < 1) {
        respond([
            'success' => false,
            'message' => 'A valid event is required.'
        ], 422);
    }

    require_event_manager((int)$eventId);

    try {

        $conn->begin_transaction();

        $stmt = $conn->prepare(
            'SELECT event_id, target_group, attendance_closed
             FROM events
             WHERE event_id = ?
             FOR UPDATE'
        );

        $stmt->bind_param('i', $eventId);
        $stmt->execute();

        $event = $stmt->get_result()->fetch_assoc();

        if (!$event) {
            $conn->rollback();

            respond([
                'success' => false,
                'message' => 'Event not found.'
            ], 404);
        }

        if ((int)$event['attendance_closed'] === 1) {
            $conn->rollback();

            respond([
                'success' => false,
                'message' => 'Attendance is already closed.'
            ], 409);
        }

        $target = trim($event['target_group']);

        // Determine eligible user group.
        if ($target === 'All Students') {

            $sql = "
                INSERT INTO attendance
                    (event_id, user_id, status)
                SELECT ?, u.user_id, 'Absent'
                FROM users u
                WHERE u.role = 'user'
                AND LOWER(u.user_type) = 'student'
                AND NOT EXISTS (
                    SELECT 1
                    FROM attendance a
                    WHERE a.event_id = ?
                    AND a.user_id = u.user_id
                )
            ";

            $stmt = $conn->prepare($sql);
            $stmt->bind_param('ii', $eventId, $eventId);

        } elseif ($target === 'All Faculty') {

            $sql = "
                INSERT INTO attendance
                    (event_id, user_id, status)
                SELECT ?, u.user_id, 'Absent'
                FROM users u
                WHERE u.role = 'user'
                AND LOWER(u.user_type) = 'faculty'
                AND NOT EXISTS (
                    SELECT 1
                    FROM attendance a
                    WHERE a.event_id = ?
                    AND a.user_id = u.user_id
                )
            ";

            $stmt = $conn->prepare($sql);
            $stmt->bind_param('ii', $eventId, $eventId);

        } elseif ($target === 'All Students and Faculty') {

            $sql = "
                INSERT INTO attendance
                    (event_id, user_id, status)
                SELECT ?, u.user_id, 'Absent'
                FROM users u
                WHERE u.role = 'user'
                AND LOWER(u.user_type) IN ('student', 'faculty')
                AND NOT EXISTS (
                    SELECT 1
                    FROM attendance a
                    WHERE a.event_id = ?
                    AND a.user_id = u.user_id
                )
            ";

            $stmt = $conn->prepare($sql);
            $stmt->bind_param('ii', $eventId, $eventId);

        } elseif (
            $target === 'Department of Education' ||
            $target === 'Department of Technology and Engineering'
        ) {

            $sql = "
                INSERT INTO attendance
                    (event_id, user_id, status)
                SELECT ?, u.user_id, 'Absent'
                FROM users u
                WHERE u.role = 'user'
                AND u.department = ?
                AND LOWER(u.user_type) IN ('student', 'faculty')
                AND NOT EXISTS (
                    SELECT 1
                    FROM attendance a
                    WHERE a.event_id = ?
                    AND a.user_id = u.user_id
                )
            ";

            $stmt = $conn->prepare($sql);
            $stmt->bind_param('isi', $eventId, $target, $eventId);

        } else {

            $sql = "
                INSERT INTO attendance
                    (event_id, user_id, status)
                SELECT ?, u.user_id, 'Absent'
                FROM users u
                WHERE u.role = 'user'
                AND u.program = ?
                AND LOWER(u.user_type) IN ('student', 'faculty')
                AND NOT EXISTS (
                    SELECT 1
                    FROM attendance a
                    WHERE a.event_id = ?
                    AND a.user_id = u.user_id
                )
            ";

            $stmt = $conn->prepare($sql);
            $stmt->bind_param('isi', $eventId, $target, $eventId);
        }

        $stmt->execute();

        $absentCount = $stmt->affected_rows;

        // Mark event as closed.
        $stmt = $conn->prepare(
            'UPDATE events
             SET attendance_closed = 1,
                 attendance_closed_at = NOW()
             WHERE event_id = ?'
        );

        $stmt->bind_param('i', $eventId);
        $stmt->execute();

        $conn->commit();

        respond([
            'success' => true,
            'message' => 'Attendance closed successfully. Absent records generated.',
            'absent_count' => $absentCount
        ]);

    } catch (Throwable $e) {

        try {
            $conn->rollback();
        } catch (Throwable $rollbackError) {
            // Ignore rollback errors.
        }

        error_log($e->getMessage());

        respond([
            'success' => false,
            'message' => 'Unable to close attendance. Please check the server error log.'
        ], 500);
    }
}


// =====================================
// LIST ATTENDANCE RECORDS
// =====================================

if ($action === 'list' || $action === 'mine') {

    $sql = "
        SELECT
            a.attendance_id,
            a.event_id,
            u.user_id,
            u.school_id,
            u.full_name,
            u.email,
            u.department,
            u.program,
            u.year_level,
            u.section,
            u.user_type,
            e.title AS event_title,
            e.event_date,
            e.venue,
            a.status,
            a.attended_at,
            a.time_in,
            a.time_out,
            a.is_late
        FROM attendance a
        JOIN users u ON u.user_id = a.user_id
        JOIN events e ON e.event_id = a.event_id
    ";

    if ($user['role'] !== 'admin') {

        // Staff see their assigned events; users see their own records.
        $filter = is_staff($user)
            ? 'a.event_id IN (SELECT event_id FROM event_staff WHERE user_id = ?)'
            : 'a.user_id = ?';

        $sql .= "
            WHERE $filter
            ORDER BY e.event_date DESC, a.attendance_id DESC
        ";

        $stmt = $conn->prepare($sql);

        $userId = (int)$user['user_id'];

        $stmt->bind_param('i', $userId);
        $stmt->execute();

        $rows = $stmt
            ->get_result()
            ->fetch_all(MYSQLI_ASSOC);

    } else {

        $sql .= "
            ORDER BY e.event_date DESC, a.attendance_id DESC
        ";

        $rows = $conn
            ->query($sql)
            ->fetch_all(MYSQLI_ASSOC);
    }

    respond([
        'success' => true,
        'records' => $rows
    ]);
}


// =====================================
// UNKNOWN ACTION
// =====================================

respond([
    'success' => false,
    'message' => 'Unknown action.'
], 404);
