<?php

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/../vendor/autoload.php';

function createMailer(): PHPMailer
{
    $mail = new PHPMailer(true);

    $mail->isSMTP();
    $mail->Host = 'smtp.gmail.com';
    $mail->SMTPAuth = true;

    $mail->Username = 'baciatrisha@gmail.com';
    $mail->Password = 'rlcvcsdykzpdnwio';

    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = 587;

    $mail->setFrom('baciatrisha@gmail.com', 'CTU_EventAttendance');
    $mail->isHTML(true);
    $mail->CharSet = 'UTF-8';

    return $mail;
}