<?php
require_once __DIR__ . '/../config/bootstrap.php';

$action = $_GET['action'] ?? '';

/*
|--------------------------------------------------------------------------
| CSRF TOKEN
|--------------------------------------------------------------------------
*/
if ($action === 'csrf') {

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        respond([
            'success' => false,
            'message' => 'Invalid request method.'
        ], 405);
    }

    respond([
        'success' => true,
        'csrf_token' => get_csrf_token()
    ]);
}

/*
|--------------------------------------------------------------------------
| PROTECT POST ACTIONS
|--------------------------------------------------------------------------
*/
$protectedActions = [
    'register',
    'login',
    'logout',
    'forgot_password',
    'reset_password',
    'update_phone'
];

if (in_array($action, $protectedActions, true)) {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond([
            'success' => false,
            'message' => 'Invalid request method.'
        ], 405);
    }

    require_csrf();
}

$data = input_json();

/*
|--------------------------------------------------------------------------
| REGISTER
|--------------------------------------------------------------------------
*/
if ($action === 'register') {

    $schoolId = trim($data['school_id'] ?? '');
    $name = trim($data['full_name'] ?? '');
    $email = strtolower(trim($data['email'] ?? ''));
    $password = (string)($data['password'] ?? '');

    $userType = strtolower(trim($data['user_type'] ?? 'student'));

    $department = trim($data['department'] ?? '');
    $program = trim($data['program'] ?? '');
    $year = trim($data['year_level'] ?? '');
    $section = trim($data['section'] ?? '');
    $phone = trim($data['phone'] ?? '');

    if ($phone !== '' && !preg_match('/^(09|\+639)\d{9}$/', $phone)) {
        respond([
            'success' => false,
            'message' => 'Enter a mobile number like 09171234567, or leave it blank.'
        ], 422);
    }

    if (!in_array($userType, ['student', 'faculty'], true)) {
        respond([
            'success' => false,
            'message' => 'Invalid user type.'
        ], 422);
    }

    if (
        !$schoolId ||
        !$name ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        strlen($password) < 8 ||
        !$department ||
        !$program ||
        ($userType === 'student' && (!$year || !$section))
    ) {
        respond([
            'success' => false,
            'message' => 'Please complete all required fields.'
        ], 422);
    }

    // Students must match the official master list (once it is imported).
    if ($userType === 'student') {
        $count = (int)$conn->query(
            'SELECT COUNT(*) n FROM student_masterlist'
        )->fetch_assoc()['n'];

        if ($count > 0) {
            $stmt = $conn->prepare(
                'SELECT last_name FROM student_masterlist WHERE school_id = ?'
            );
            $stmt->bind_param('s', $schoolId);
            $stmt->execute();
            $official = $stmt->get_result()->fetch_assoc();

            $pattern = $official
                ? '/(?<!\pL)' . preg_quote($official['last_name'], '/') . '(?!\pL)/iu'
                : '';

            if (!$official || !preg_match($pattern, $name)) {
                respond([
                    'success' => false,
                    'message' => 'Your Student ID and name do not match the official student list.'
                ], 422);
            }
        }
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    try {

        $stmt = $conn->prepare(
            "INSERT INTO users (
                school_id,
                full_name,
                email,
                password_hash,
                role,
                user_type,
                department,
                program,
                year_level,
                section,
                phone
            )
            VALUES (?, ?, ?, ?, 'user', ?, ?, ?, ?, ?, ?)"
        );

        $stmt->bind_param(
            'ssssssssss',
            $schoolId,
            $name,
            $email,
            $hash,
            $userType,
            $department,
            $program,
            $year,
            $section,
            $phone
        );

        $stmt->execute();

        respond([
            'success' => true,
            'message' => 'Account created. You can now log in.'
        ]);

    } catch (mysqli_sql_exception $e) {

        if ($e->getCode() === 1062) {
            respond([
                'success' => false,
                'message' => 'The ID or email is already registered.'
            ], 409);
        }

        error_log('Registration error: ' . $e->getMessage());

        respond([
            'success' => false,
            'message' => 'Could not create account.'
        ], 500);
    }
}

/*
|--------------------------------------------------------------------------
| LOGIN
|--------------------------------------------------------------------------
*/
if ($action === 'login') {

    $email = strtolower(trim($data['email'] ?? ''));
    $password = (string)($data['password'] ?? '');
    $role = strtolower(trim($data['role'] ?? 'user'));
    $userType = strtolower(trim($data['user_type'] ?? ''));

    if (
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        $password === ''
    ) {
        respond([
            'success' => false,
            'message' => 'Please enter your email and password.'
        ], 422);
    }

    if (!in_array($role, ['user', 'admin'], true)) {
        respond([
            'success' => false,
            'message' => 'Invalid account type.'
        ], 422);
    }

    if (
        $userType !== '' &&
        !in_array($userType, ['student', 'faculty'], true)
    ) {
        respond([
            'success' => false,
            'message' => 'Invalid user type.'
        ], 422);
    }

    $stmt = $conn->prepare(
        'SELECT
            user_id,
            school_id,
            full_name,
            email,
            password_hash,
            role,
            user_type,
            department,
            program,
            year_level,
            section,
            profile_picture,
            phone,
            failed_login_attempts,
            locked_until,
            IF(
                locked_until > NOW(),
                TIMESTAMPDIFF(SECOND, NOW(), locked_until),
                0
            ) AS lock_seconds
         FROM users
         WHERE email = ?
         LIMIT 1'
    );

    $stmt->bind_param('s', $email);
    $stmt->execute();

    $user = $stmt->get_result()->fetch_assoc();

    if (!$user) {
        respond([
            'success' => false,
            'message' => 'Incorrect email, password, or account type.'
        ], 401);
    }

    // Check temporary account lock.
    if ((int)$user['lock_seconds'] > 0) {

        $minutes = (int)ceil($user['lock_seconds'] / 60);

        respond([
            'success' => false,
            'message' => "Too many failed attempts. Please try again in {$minutes} minute(s)."
        ], 429);
    }

    // Reset expired lockout.
    if (
        !empty($user['locked_until']) &&
        (int)$user['lock_seconds'] === 0
    ) {

        $reset = $conn->prepare(
            'UPDATE users
             SET failed_login_attempts = 0,
                 locked_until = NULL
             WHERE user_id = ?'
        );

        $reset->bind_param('i', $user['user_id']);
        $reset->execute();
    }

    // Verify password.
    if (!password_verify($password, $user['password_hash'])) {

        $failed = $conn->prepare(
            'UPDATE users
             SET
                failed_login_attempts = failed_login_attempts + 1,
                locked_until = CASE
                    WHEN failed_login_attempts + 1 >= 5
                    THEN DATE_ADD(NOW(), INTERVAL 15 MINUTE)
                    ELSE NULL
                END
             WHERE user_id = ?'
        );

        $failed->bind_param('i', $user['user_id']);
        $failed->execute();

        respond([
            'success' => false,
            'message' => 'Incorrect email, password, or account type.'
        ], 401);
    }

    // The "Admin" button is also used by organizers and advisers.
    $allowedRoles = $role === 'admin'
        ? ['admin', 'organizer', 'adviser']
        : ['user'];

    if (!in_array($user['role'], $allowedRoles, true)) {
        respond([
            'success' => false,
            'message' => 'Incorrect email, password, or account type.'
        ], 401);
    }

    // Check Student or Faculty selection when supplied.
    if (
        $role === 'user' &&
        $userType !== '' &&
        strtolower($user['user_type']) !== $userType
    ) {
        respond([
            'success' => false,
            'message' => 'The selected account type does not match your account.'
        ], 401);
    }

    // Reset failed attempts after successful login.
    $reset = $conn->prepare(
        'UPDATE users
         SET failed_login_attempts = 0,
             locked_until = NULL
         WHERE user_id = ?'
    );

    $reset->bind_param('i', $user['user_id']);
    $reset->execute();

    // Regenerate session ID.
    session_regenerate_id(true);

    unset(
        $user['password_hash'],
        $user['failed_login_attempts'],
        $user['locked_until'],
        $user['lock_seconds']
    );

    $_SESSION['user'] = $user;

    respond([
        'success' => true,
        'message' => 'Login successful.',
        'user' => $user
    ]);
}

/*
|--------------------------------------------------------------------------
| CURRENT USER
|--------------------------------------------------------------------------
*/
if ($action === 'me') {

    respond([
        'success' => true,
        'user' => $_SESSION['user'] ?? null
    ]);
}

/*
|--------------------------------------------------------------------------
| LOGOUT
|--------------------------------------------------------------------------
*/
if ($action === 'logout') {

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {

        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();

    respond([
        'success' => true,
        'message' => 'Logged out.'
    ]);
}

/*
|--------------------------------------------------------------------------
| FORGOT PASSWORD
|--------------------------------------------------------------------------
*/
if ($action === 'forgot_password') {

    $email = strtolower(trim($data['email'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond([
            'success' => false,
            'message' => 'Please enter a valid email address.'
        ], 422);
    }

    $message = 'If this email is registered, a password reset link will be sent.';

    $stmt = $conn->prepare(
        'SELECT user_id, full_name
         FROM users
         WHERE email = ?
         LIMIT 1'
    );

    $stmt->bind_param('s', $email);
    $stmt->execute();

    $account = $stmt->get_result()->fetch_assoc();

    if ($account) {

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $expiresAt = date('Y-m-d H:i:s', time() + 1800);

        $conn->begin_transaction();

        try {

            // Remove previous unused reset requests.
            $delete = $conn->prepare(
                'DELETE FROM password_resets
                 WHERE email = ?
                 AND used_at IS NULL'
            );

            $delete->bind_param('s', $email);
            $delete->execute();

            // Save new reset token.
            $insert = $conn->prepare(
                'INSERT INTO password_resets
                    (email, token_hash, expires_at)
                 VALUES (?, ?, ?)'
            );

            $insert->bind_param(
                'sss',
                $email,
                $tokenHash,
                $expiresAt
            );

            $insert->execute();

            $conn->commit();

        } catch (Throwable $e) {

            $conn->rollback();

            error_log(
                'Password reset request error: ' . $e->getMessage()
            );

            respond([
                'success' => false,
                'message' => 'Unable to process the request right now.'
            ], 500);
        }

        // Local reset page URL.
        $resetLink = 'http://localhost/CTU_EventAttendance/reset-password.html?token='
            . urlencode($token);

        try {

            require_once __DIR__ . '/../config/mail.php';

            $mail = createMailer();

            $mail->addAddress(
                $email,
                $account['full_name']
            );

            $mail->Subject = 'CTU Event Attendance - Password Reset';

            $mail->Body = '
                <p>Hello ' . htmlspecialchars($account['full_name']) . ',</p>
                <p>You requested to reset your CTU Event Attendance password.</p>
                <p>
                    <a href="' . htmlspecialchars($resetLink) . '">
                        Reset Password
                    </a>
                </p>
                <p>This link expires in 30 minutes.</p>
                <p>If you did not request this, you can ignore this email.</p>
            ';

            $mail->AltBody =
                "Reset your password using this link: $resetLink\n" .
                "The link expires in 30 minutes.";

            $mail->send();

        } catch (Throwable $e) {

            error_log(
                'Password reset email error: ' . $e->getMessage()
            );

            // Remove token if email sending fails.
            $remove = $conn->prepare(
                'DELETE FROM password_resets
                 WHERE token_hash = ?'
            );

            $remove->bind_param('s', $tokenHash);
            $remove->execute();
        }
    }

    respond([
        'success' => true,
        'message' => $message
    ]);
}

/*
|--------------------------------------------------------------------------
| RESET PASSWORD
|--------------------------------------------------------------------------
*/
if ($action === 'reset_password') {

    $token = (string)($data['token'] ?? '');
    $password = (string)($data['password'] ?? '');

    if (!preg_match('/^[a-f0-9]{64}$/', $token) || strlen($password) < 8) {
        respond([
            'success' => false,
            'message' => 'Invalid link, or password is shorter than 8 characters.'
        ], 422);
    }

    $tokenHash = hash('sha256', $token);

    $conn->begin_transaction();

    $stmt = $conn->prepare(
        'SELECT email FROM password_resets
         WHERE token_hash = ?
         AND used_at IS NULL
         AND expires_at > NOW()
         LIMIT 1
         FOR UPDATE'
    );
    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $reset = $stmt->get_result()->fetch_assoc();

    if (!$reset) {
        $conn->rollback();
        respond([
            'success' => false,
            'message' => 'This reset link is invalid or has expired.'
        ], 400);
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    $update = $conn->prepare(
        'UPDATE users
         SET password_hash = ?, failed_login_attempts = 0, locked_until = NULL
         WHERE email = ?'
    );
    $update->bind_param('ss', $hash, $reset['email']);
    $update->execute();

    $used = $conn->prepare(
        'UPDATE password_resets SET used_at = NOW() WHERE token_hash = ?'
    );
    $used->bind_param('s', $tokenHash);
    $used->execute();

    $conn->commit();

    respond([
        'success' => true,
        'message' => 'Password changed. You can now log in.'
    ]);
}

/*
|--------------------------------------------------------------------------
| UPDATE MOBILE NUMBER
|--------------------------------------------------------------------------
*/
if ($action === 'update_phone') {

    $user = require_login();
    $phone = trim($data['phone'] ?? '');

    if ($phone !== '' && !preg_match('/^(09|\+639)\d{9}$/', $phone)) {
        respond([
            'success' => false,
            'message' => 'Enter a mobile number like 09171234567, or leave it blank.'
        ], 422);
    }

    $userId = (int)$user['user_id'];
    $stmt = $conn->prepare('UPDATE users SET phone = ? WHERE user_id = ?');
    $stmt->bind_param('si', $phone, $userId);
    $stmt->execute();

    $_SESSION['user']['phone'] = $phone;

    respond(['success' => true, 'message' => 'Mobile number saved.']);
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
