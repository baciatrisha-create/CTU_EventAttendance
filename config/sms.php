<?php

// Semaphore SMS (https://semaphore.co). Leave the key empty to turn SMS off.
const SMS_API_KEY = '';
const SMS_SENDER_NAME = ''; // Your approved sender name

function sendSms(array $numbers, string $message): int
{
    $numbers = array_values(array_unique(array_filter($numbers)));

    if (SMS_API_KEY === '' || !$numbers) {
        return 0;
    }

    $sent = 0;

    // Up to 1,000 numbers are allowed per request.
    foreach (array_chunk($numbers, 1000) as $group) {
        $fields = [
            'apikey' => SMS_API_KEY,
            'number' => implode(',', $group),
            'message' => $message
        ];

        if (SMS_SENDER_NAME !== '') {
            $fields['sendername'] = SMS_SENDER_NAME;
        }

        $curl = curl_init('https://api.semaphore.co/api/v4/messages');

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15
        ]);

        $response = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);

        if ($response === false || $status >= 400) {
            error_log("SMS failed (HTTP $status): " . (string)$response);
        } else {
            $sent += count($group);
        }
    }

    return $sent;
}