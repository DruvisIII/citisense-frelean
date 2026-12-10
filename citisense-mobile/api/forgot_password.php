<?php
require_once __DIR__ . '/password_reset_common.php';
reset_require_post();

$email = strtolower(trim((string)($_POST['email'] ?? '')));
$method = 'email';

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    reset_json(false, 'Please provide a valid email address.', [], 400);
}

// Every valid email gets this same reply, whether or not an account uses
// it, and also when no new code is sent (asked again within 60 seconds, too
// many requests, or the email could not be sent). Different replies would
// let anyone check which emails have a CitiSense account. The app shows
// the email that was typed, so a typo is easy to spot.
const RESET_NEUTRAL_REPLY =
    'If an account uses this email, we sent a 6-digit code to it. '
    . 'Check your inbox and spam folder.';

$stmt = $conn->prepare(
    'SELECT userID, firstName, email FROM users WHERE email = ? LIMIT 1'
);
$stmt->bind_param('s', $email);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    reset_json(true, RESET_NEUTRAL_REPLY);
}

$userID = (string)$user['userID'];

$active = reset_find_active_otp($conn, $userID, $method);

if ($active) {
    $created = strtotime((string)$active['created_at']);

    if ($created !== false && (time() - $created) < 60) {
        // The code sent moments ago is still valid.
        reset_json(true, RESET_NEUTRAL_REPLY);
    }
}

$stmt = $conn->prepare(
    "SELECT COUNT(*) AS total
     FROM password_reset_otps
     WHERE userID = ? AND method = ?
     AND created_at >= (NOW() - INTERVAL 1 HOUR)"
);
$stmt->bind_param('ss', $userID, $method);
$stmt->execute();
$count = (int)($stmt->get_result()->fetch_assoc()['total'] ?? 0);
$stmt->close();

if ($count >= 5) {
    error_log('CitiSense reset: code limit reached for ' . $userID);
    reset_json(true, RESET_NEUTRAL_REPLY);
}

$otp = (string)random_int(100000, 999999);
$otpHash = password_hash($otp, PASSWORD_DEFAULT);

$stmt = $conn->prepare(
    "UPDATE password_reset_otps
     SET expires_at = NOW()
     WHERE userID = ? AND method = ?
     AND verified_at IS NULL AND expires_at > NOW()"
);
$stmt->bind_param('ss', $userID, $method);
$stmt->execute();
$stmt->close();

$purpose = 'password_reset';
$destination = (string)$user['email'];

$stmt = $conn->prepare(
    "INSERT INTO password_reset_otps
     (userID, purpose, method, destination, otp_hash, expires_at)
     VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE))"
);
$stmt->bind_param(
    'sssss',
    $userID,
    $purpose,
    $method,
    $destination,
    $otpHash
);

if (!$stmt->execute()) {
    $stmt->close();
    error_log('CitiSense reset: could not save the code for ' . $userID);
    reset_json(true, RESET_NEUTRAL_REPLY);
}

$otpID = (int)$stmt->insert_id;
$stmt->close();

$sent = reset_send_email(
    (string)$user['email'],
    (string)$user['firstName'],
    $otp,
    $resetSecrets
);

if (!$sent) {
    $stmt = $conn->prepare(
        'DELETE FROM password_reset_otps WHERE id = ?'
    );
    $stmt->bind_param('i', $otpID);
    $stmt->execute();
    $stmt->close();

    error_log('CitiSense reset: could not email the code to ' . $userID);
    reset_json(true, RESET_NEUTRAL_REPLY);
}

reset_json(true, RESET_NEUTRAL_REPLY);
