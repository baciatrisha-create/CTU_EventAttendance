<?php

require_once __DIR__ . '/sms.php';

// Every confirmation text costs SMS credits, so it is off by default.
const SMS_CONFIRMATIONS = false;

/*
 * Sends the same plain-text email to each person.
 * Returns how many emails were sent.
 */
function sendEmails(array $recipients, string $subject, string $text): int
{
    $sent = 0;

    try {
        require_once __DIR__ . '/mail.php';

        $mailer = createMailer();

        if (
            empty($mailer->Username) ||
            empty($mailer->Password) ||
            $mailer->Username === 'YOUR_GMAIL@gmail.com' ||
            $mailer->Password === 'YOUR_16_CHARACTER_APP_PASSWORD'
        ) {
            error_log('Email skipped: SMTP credentials are not configured.');
            return 0;
        }

        $mailer->Timeout = 10;
        $mailer->SMTPKeepAlive = true;
        $mailer->isHTML(false);
        $mailer->Subject = $subject;

        foreach ($recipients as $person) {
            if (empty($person['email'])) {
                continue;
            }

            try {
                $mailer->clearAddresses();
                $mailer->addAddress($person['email'], $person['full_name']);
                $mailer->Body = 'Hello ' . $person['full_name'] . ",\n\n" . $text;
                $mailer->send();
                $sent++;
            } catch (Throwable $e) {
                error_log('Email error: ' . $e->getMessage());
            }
        }

        $mailer->smtpClose();

    } catch (Throwable $e) {
        error_log('Email setup error: ' . $e->getMessage());
    }

    return $sent;
}

// Users who belong to an event's target group.
function eventsGetRecipients($conn, $target)
{
    $sql = "SELECT full_name, email, phone FROM users WHERE role = 'user'";
    $value = null;

    if ($target === 'All Students') {
        $sql .= " AND user_type = 'student'";
    } elseif ($target === 'All Faculty') {
        $sql .= " AND user_type = 'faculty'";
    } elseif ($target === 'All Students and Faculty') {
        $sql .= " AND user_type IN ('student', 'faculty')";
    } elseif (
        $target === 'Department of Education' ||
        $target === 'Department of Technology and Engineering'
    ) {
        $sql .= ' AND department = ?';
        $value = $target;
    } else {
        // Specific program
        $sql .= " AND user_type = 'student' AND program = ?";
        $value = $target;
    }

    $stmt = $conn->prepare($sql);

    if ($value !== null) {
        $stmt->bind_param('s', $value);
    }

    $stmt->execute();

    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Confirms a Time In or Time Out to the person who scanned.
function sendAttendanceConfirmation(array $user, string $title, string $what): void
{
    $line = "$what for \"$title\" on " . date('M j, Y g:i A') . '.';

    sendEmails(
        [$user],
        'CTU Attendance Confirmation',
        "$line\n\nCTU Event Attendance"
    );

    if (SMS_CONFIRMATIONS && !empty($user['phone'])) {
        sendSms([$user['phone']], "CTU: $line");
    }
}

/*
 * Answers the browser first, then runs a slow task (such as sending email),
 * so the student does not wait after scanning.
 */
function respondThenRun(array $data, callable $task): never
{
    ignore_user_abort(true);
    session_write_close();

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $json = json_encode($data);

    http_response_code(200);
    header('Content-Encoding: none');
    header('Content-Length: ' . strlen($json));
    header('Connection: close');
    echo $json;
    flush();

    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }

    try {
        $task();
    } catch (Throwable $e) {
        error_log('Notification error: ' . $e->getMessage());
    }

    exit;
}