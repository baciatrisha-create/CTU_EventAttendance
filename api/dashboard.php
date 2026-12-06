<?php
require_once __DIR__ . '/../config/bootstrap.php';

require_admin();

// Existing dashboard statistics
$upcoming = (int)$conn->query(
    "SELECT COUNT(*) n
     FROM events
     WHERE event_date >= CURDATE()"
)->fetch_assoc()['n'];

$total = (int)$conn->query(
    "SELECT COUNT(*) n FROM attendance"
)->fetch_assoc()['n'];

$present = (int)$conn->query(
    "SELECT COUNT(*) n
     FROM attendance
     WHERE status = 'Present'"
)->fetch_assoc()['n'];

$absent = (int)$conn->query(
    "SELECT COUNT(*) n
     FROM attendance
     WHERE status = 'Absent'"
)->fetch_assoc()['n'];

// Attendance summary for each event
$result = $conn->query(
    "SELECT
        e.event_id,
        e.title,
        e.event_date,
        e.venue,
        COUNT(a.attendance_id) AS total_records,
        SUM(CASE WHEN a.status = 'Present'
            THEN 1 ELSE 0 END) AS present_count,
        SUM(CASE WHEN a.status = 'Absent'
            THEN 1 ELSE 0 END) AS absent_count
     FROM events e
     LEFT JOIN attendance a
        ON e.event_id = a.event_id
     GROUP BY
        e.event_id,
        e.title,
        e.event_date,
        e.venue
     ORDER BY e.event_date DESC"
);

$eventSummary = $result->fetch_all(MYSQLI_ASSOC);
// Trends use closed events only, because Absent records
// are created when attendance is closed.
function trendBy($conn, string $group, string $extra = ''): array
{
    // $group and $extra are fixed text written below, never user input.
    return $conn->query(
        "SELECT
            $group AS label,
            SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS present_count,
            SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS absent_count,
            SUM(CASE WHEN a.status = 'Present' AND a.is_late = 1
                THEN 1 ELSE 0 END) AS late_count
         FROM attendance a
         JOIN users u ON u.user_id = a.user_id
         JOIN events e ON e.event_id = a.event_id
         WHERE e.attendance_closed = 1 $extra
         GROUP BY $group
         ORDER BY label"
    )->fetch_all(MYSQLI_ASSOC);
}

$trends = [
    'month' => trendBy($conn, "DATE_FORMAT(e.event_date, '%Y-%m')"),
    'department' => trendBy($conn, "COALESCE(NULLIF(u.department, ''), 'Not set')"),
    'program' => trendBy($conn, "COALESCE(NULLIF(u.program, ''), 'Not set')"),
    'year_level' => trendBy(
        $conn,
        "COALESCE(NULLIF(u.year_level, ''), 'Not set')",
        "AND u.user_type = 'student'"
    )
];

respond([
    'success' => true,
    'stats' => [
        'upcoming' => $upcoming,
        'total' => $total,
        'present' => $present,
        'absent' => $absent
    ],
    'event_summary' => $eventSummary,
    'trends' => $trends
]);
