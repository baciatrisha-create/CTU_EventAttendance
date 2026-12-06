<?php
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/notify.php';
$user = require_login();
$action = $_GET['action'] ?? 'list';

/*
|--------------------------------------------------------------------------
| EVENT TARGET OPTIONS
|--------------------------------------------------------------------------
*/

function eventsValidateTarget($target) {
    $allowed = [
        'All Students',
        'All Faculty',
        'All Students and Faculty',
        'Department of Education',
        'Department of Technology and Engineering',
        'BSED-MATH',
        'BEED',
        'BTLED',
        'BSIT',
        'BIT-Automotive',
        'BIT-Electronic',
        'BIT-Computer Technology',
        'BSHM',
        'BSFI',
        'BSIE'
    ];

    return in_array($target, $allowed, true);
}

/*
|--------------------------------------------------------------------------
| VALIDATE GPS SETTINGS
|--------------------------------------------------------------------------
*/

function eventsValidateGps($data) {
    $latitude = $data['latitude'] ?? '';
    $longitude = $data['longitude'] ?? '';
    $radius = $data['radius_meters'] ?? 100;

    if (
        !is_scalar($latitude) ||
        !is_scalar($longitude) ||
        !is_scalar($radius) ||
        trim((string)$latitude) === '' ||
        trim((string)$longitude) === ''
    ) {
        respond([
            'success' => false,
            'message' => 'GPS latitude and longitude are required.'
        ], 422);
    }

    if (
        !is_numeric($latitude) ||
        !is_numeric($longitude) ||
        !is_numeric($radius)
    ) {
        respond([
            'success' => false,
            'message' => 'Invalid GPS settings.'
        ], 422);
    }

    $latitude = (float)$latitude;
    $longitude = (float)$longitude;
    $radius = (int)$radius;

    if (
        $latitude < -90 ||
        $latitude > 90 ||
        $longitude < -180 ||
        $longitude > 180
    ) {
        respond([
            'success' => false,
            'message' => 'Invalid GPS coordinates.'
        ], 422);
    }

    if (!in_array($radius, [50, 100, 150, 200], true)) {
        respond([
            'success' => false,
            'message' => 'Radius must be 50, 100, 150, or 200 meters.'
        ], 422);
    }

    return [
        $latitude,
        $longitude,
        $radius
    ];
}

/*
|--------------------------------------------------------------------------
| VALIDATE SCHEDULE
|--------------------------------------------------------------------------
*/

function eventsValidateSchedule($data) {
    $start = $data['start_time'] ?? '';
    $grace = filter_var($data['grace_minutes'] ?? 15, FILTER_VALIDATE_INT);

    if (
        !is_string($start) ||
        !preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $start) ||
        $grace === false ||
        $grace < 0 ||
        $grace > 120
    ) {
        respond([
            'success' => false,
            'message' => 'Enter a valid start time (HH:MM) and grace period (0-120 minutes).'
        ], 422);
    }

    return [$start, $grace];
}


/*
|--------------------------------------------------------------------------
| CSRF PROTECTION
|--------------------------------------------------------------------------
*/

if (in_array($action, ['create', 'update', 'delete'], true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond([
            'success' => false,
            'message' => 'Invalid request method.'
        ], 405);
    }

    require_csrf();
}

/*
|--------------------------------------------------------------------------
| LIST EVENTS
|--------------------------------------------------------------------------
*/

if ($action === 'list') {
    $result = $conn->query(
        'SELECT
            event_id,
            title,
            event_date,
            venue,
            target_group,
            attendance_closed,
            attendance_closed_at,
            latitude,
            longitude,
            radius_meters,
            start_time,
            grace_minutes
         FROM events
         ORDER BY event_date ASC'
    );

    $rows = $result->fetch_all(MYSQLI_ASSOC);

    // Mark which events this account may manage.
    $assigned = [];

    if (is_staff($user)) {
        $userId = (int)$user['user_id'];
        $stmt = $conn->prepare('SELECT event_id FROM event_staff WHERE user_id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $assigned = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'event_id');
    }

    foreach ($rows as &$row) {
        $row['can_manage'] =
            $user['role'] === 'admin' || in_array($row['event_id'], $assigned);
    }
    unset($row);

    respond([
        'success' => true,
        'events' => $rows
    ]);
}

/*
|--------------------------------------------------------------------------
| CREATE EVENT
|--------------------------------------------------------------------------
*/

if ($action === 'create') {
    require_admin();

    $data = input_json();

    $title = trim($data['title'] ?? '');
    $date = $data['event_date'] ?? '';
    $venue = trim($data['venue'] ?? '');
    $target = trim($data['target_group'] ?? '');

    if (
        !$title ||
        !$date ||
        !$venue ||
        !$target
    ) {
        respond([
            'success' => false,
            'message' => 'Complete all event details.'
        ], 422);
    }

    if (!eventsValidateTarget($target)) {
        respond([
            'success' => false,
            'message' => 'Invalid event target group.'
        ], 422);
    }

    $dt = DateTime::createFromFormat('Y-m-d', $date);

    if (
        !$dt ||
        $dt->format('Y-m-d') !== $date
    ) {
        respond([
            'success' => false,
            'message' => 'Enter a valid event date.'
        ], 422);
    }

    [$latitude, $longitude, $radius] =
        eventsValidateGps($data);

    [$startTime, $grace] = eventsValidateSchedule($data);

    $createdBy = (int)$user['user_id'];

    $stmt = $conn->prepare(
        'INSERT INTO events
         (
            title,
            event_date,
            venue,
            target_group,
            created_by,
            latitude,
            longitude,
            radius_meters,
            start_time,
            grace_minutes
         )
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    $stmt->bind_param(
        'ssssiddisi',
        $title,
        $date,
        $venue,
        $target,
        $createdBy,
        $latitude,
        $longitude,
        $radius,
        $startTime,
        $grace
    );

    $stmt->execute();

    $eventId = $conn->insert_id;

    /*
    |--------------------------------------------------------------------------
    | SMS NOTIFICATIONS
    |--------------------------------------------------------------------------
    */

    try {
        require_once __DIR__ . '/../config/sms.php';

        sendSms(
            array_column(eventsGetRecipients($conn, $target), 'phone'),
            "CTU new event: $title on $date at $venue."
        );
    } catch (Throwable $smsError) {
        error_log('Event SMS error: ' . $smsError->getMessage());
    }

    /*
    |--------------------------------------------------------------------------
    | EMAIL NOTIFICATIONS
    |--------------------------------------------------------------------------
    */

    try {
        $recipients = eventsGetRecipients($conn, $target);

        require_once __DIR__ . '/../config/mail.php';

        $mailer = createMailer();

        if (
            !empty($mailer->Username) &&
            !empty($mailer->Password) &&
            $mailer->Username !== 'YOUR_GMAIL@gmail.com' &&
            $mailer->Password !== 'YOUR_16_CHARACTER_APP_PASSWORD'
        ) {
            $mailer->isHTML(true);

            foreach ($recipients as $recipient) {
                if (empty($recipient['email'])) {
                    continue;
                }

                $mailer->clearAddresses();

                $mailer->addAddress(
                    $recipient['email'],
                    $recipient['full_name']
                );

                $safeName = htmlspecialchars(
                    $recipient['full_name'],
                    ENT_QUOTES,
                    'UTF-8'
                );

                $safeTitle = htmlspecialchars(
                    $title,
                    ENT_QUOTES,
                    'UTF-8'
                );

                $safeDate = htmlspecialchars(
                    $date,
                    ENT_QUOTES,
                    'UTF-8'
                );

                $safeVenue = htmlspecialchars(
                    $venue,
                    ENT_QUOTES,
                    'UTF-8'
                );

                $safeTarget = htmlspecialchars(
                    $target,
                    ENT_QUOTES,
                    'UTF-8'
                );

                $mailer->Subject =
                    'New CTU Campus Event: ' . $title;

                $mailer->Body =
                    '<h2>New Campus Event</h2>' .
                    '<p>Hello ' . $safeName . ',</p>' .
                    '<p>A new event has been posted for CTU-Daanbantayan Campus.</p>' .
                    '<p><strong>Event:</strong> ' . $safeTitle . '</p>' .
                    '<p><strong>Date:</strong> ' . $safeDate . '</p>' .
                    '<p><strong>Venue:</strong> ' . $safeVenue . '</p>' .
                    '<p><strong>Target Group:</strong> ' . $safeTarget . '</p>';

                $mailer->AltBody =
                    "New CTU Campus Event\n" .
                    "Event: $title\n" .
                    "Date: $date\n" .
                    "Venue: $venue\n" .
                    "Target Group: $target";

                $mailer->send();
            }
        } else {
            error_log(
                'Event email notification skipped: SMTP credentials are not configured.'
            );
        }

    } catch (Throwable $emailError) {
        error_log(
            'Event email notification error: ' .
            $emailError->getMessage()
        );
    }

    respond([
        'success' => true,
        'message' => 'Event saved successfully.',
        'event_id' => $eventId
    ]);
}

/*
|--------------------------------------------------------------------------
| UPDATE EVENT
|--------------------------------------------------------------------------
*/

if ($action === 'update') {
    require_admin();

    $data = input_json();

    $id = (int)($data['event_id'] ?? 0);
    $title = trim($data['title'] ?? '');
    $date = $data['event_date'] ?? '';
    $venue = trim($data['venue'] ?? '');
    $target = trim($data['target_group'] ?? '');

    if (
        !$id ||
        !$title ||
        !$date ||
        !$venue ||
        !$target
    ) {
        respond([
            'success' => false,
            'message' => 'Complete all event details.'
        ], 422);
    }

    if (!eventsValidateTarget($target)) {
        respond([
            'success' => false,
            'message' => 'Invalid event target group.'
        ], 422);
    }

    $dt = DateTime::createFromFormat('Y-m-d', $date);

    if (
        !$dt ||
        $dt->format('Y-m-d') !== $date
    ) {
        respond([
            'success' => false,
            'message' => 'Enter a valid event date.'
        ], 422);
    }

    [$latitude, $longitude, $radius] =
        eventsValidateGps($data);

    [$startTime, $grace] = eventsValidateSchedule($data);

    $stmt = $conn->prepare(
        'UPDATE events
         SET
            title = ?,
            event_date = ?,
            venue = ?,
            target_group = ?,
            latitude = ?,
            longitude = ?,
            radius_meters = ?,
            start_time = ?,
            grace_minutes = ?
         WHERE event_id = ?'
    );

    $stmt->bind_param(
        'ssssddisii',
        $title,
        $date,
        $venue,
        $target,
        $latitude,
        $longitude,
        $radius,
        $startTime,
        $grace,
        $id
    );

    $stmt->execute();

    if ($stmt->affected_rows === 0) {
        $check = $conn->prepare(
            'SELECT event_id FROM events WHERE event_id = ?'
        );

        $check->bind_param('i', $id);
        $check->execute();

        if (!$check->get_result()->fetch_assoc()) {
            respond([
                'success' => false,
                'message' => 'Event not found.'
            ], 404);
        }
    }

    respond([
        'success' => true,
        'message' => 'Event updated successfully.'
    ]);
}

/*
|--------------------------------------------------------------------------
| DELETE EVENT
|--------------------------------------------------------------------------
*/

if ($action === 'delete') {
    require_admin();

    $data = input_json();

    $id = (int)($data['event_id'] ?? 0);

    if (!$id) {
        respond([
            'success' => false,
            'message' => 'Invalid event ID.'
        ], 422);
    }

    $stmt = $conn->prepare(
        'DELETE FROM events WHERE event_id = ?'
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();

    if ($stmt->affected_rows === 0) {
        respond([
            'success' => false,
            'message' => 'Event not found.'
        ], 404);
    }

    respond([
        'success' => true,
        'message' => 'Event deleted successfully.'
    ]);
}

/*
|--------------------------------------------------------------------------
| UNKNOWN ACTION
|--------------------------------------------------------------------------
*/

respond([
    'success' => false,
    'message' => 'Unknown action.'
], 404);
