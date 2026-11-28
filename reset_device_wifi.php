<?php
// File: reset_device_wifi.php
session_start();
header('Content-Type: application/json');
require_once 'config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request.']);
    exit;
}

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in.']);
    exit;
}

if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['device_csrf'] ?? '', $_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'message' => 'Security verification failed.']);
    exit;
}

try {
    $deviceId = $_POST['device_id'] ?? '';

    // Verify device ownership
    $stmt = $pdo->prepare("
        SELECT command_channel_id, command_write_key
        FROM devices
        WHERE id = :device_id AND owner_id = :owner_id AND status = 'registered'
        LIMIT 1
    ");
    $stmt->execute([':device_id' => $deviceId, ':owner_id' => $_SESSION['user_id']]);
    $device = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$device) {
        echo json_encode(['success' => false, 'message' => 'Device not found or does not belong to you.']);
        exit;
    }

    $channelId = $device['command_channel_id'];
    $writeKey  = $device['command_write_key'];

    if (empty($channelId) || empty($writeKey)) {
        echo json_encode(['success' => false, 'message' => 'Command channel credentials are missing.']);
        exit;
    }

    // Send command to ThingSpeak
    $url = "https://api.thingspeak.com/update";
    $postData = ['api_key' => $writeKey, 'field1' => 1];
    $options = [
        'http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content'       => http_build_query($postData),
            'timeout'       => 20,
            'ignore_errors' => true
        ]
    ];

    $response = @file_get_contents($url, false, stream_context_create($options));

    if ($response === false) {
        echo json_encode(['success' => false, 'message' => 'Connection error to ThingSpeak.']);
        exit;
    }

    $entryId = (int) trim($response);

    if ($entryId > 0) {
        echo json_encode(['success' => true, 'message' => 'WiFi Disconnect successfully.']);
    } else {
        echo json_encode(['success' => false, 'message' => 'ThingSpeak rejected the command. Check your Write API Key.']);
    }

} catch (Throwable $e) {
    error_log("Wi-Fi reset error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Server error while sending command.']);
}
?>