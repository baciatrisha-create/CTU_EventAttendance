<?php
// Sends reminders for events happening tomorrow. Run once a day.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/notify.php';

$tomorrow = date('Y-m-d', strtotime('+1 day'));

$stmt = $conn->prepare(
    'SELECT event_id, title, venue, target_group, start_time
     FROM events
     WHERE event_date = ?
     AND attendance_closed = 0
     AND (reminded_for IS NULL OR reminded_for <> event_date)'
);
$stmt->bind_param('s', $tomorrow);
$stmt->execute();
$events = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

echo date('Y-m-d H:i') . ' Events to remind: ' . count($events) . PHP_EOL;

foreach ($events as $event) {
    $id = (int)$event['event_id'];
    $people = eventsGetRecipients($conn, $event['target_group']);

    $time = $event['start_time']
        ? ' at ' . date('g:i A', strtotime($event['start_time']))
        : '';

    $line = "Reminder: \"{$event['title']}\" is tomorrow ($tomorrow)$time, " .
        "venue: {$event['venue']}.";

    $emails = sendEmails(
        $people,
        'Reminder: ' . $event['title'],
        "$line\n\nCTU Event Attendance"
    );

    $texts = sendSms(array_column($people, 'phone'), "CTU $line");

    // If nothing was sent, leave the event unmarked so the next run retries.
    if ($people && $emails === 0 && $texts === 0) {
        echo "Event $id: nothing sent. Check config/mail.php and config/sms.php." . PHP_EOL;
        continue;
    }

    $mark = $conn->prepare(
        'UPDATE events SET reminded_for = event_date WHERE event_id = ?'
    );
    $mark->bind_param('i', $id);
    $mark->execute();

    echo "Event $id: $emails email(s), $texts text(s) sent." . PHP_EOL;
}