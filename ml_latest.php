<?php
// ============================================================
// File: ml_latest.php
// Returns the latest ML prediction for the logged-in user's device.
// Used by dashboard.js and recommend.js.
// ============================================================
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/config/database.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['available' => false, 'error' => 'Not logged in']);
    exit;
}

$userId = (int)$_SESSION['user_id'];

try {
    $devStmt = $pdo->prepare("
        SELECT id, device_id FROM devices
        WHERE owner_id = ? AND status = 'registered'
        LIMIT 1
    ");
    $devStmt->execute([$userId]);
    $device = $devStmt->fetch(PDO::FETCH_ASSOC);

    if (!$device) {
        echo json_encode(['available' => false, 'reason' => 'no_device']);
        exit;
    }

    $stmt = $pdo->prepare("
        SELECT id, predicted_consumption_rate, current_fuel_liters,
               estimated_range_km, model_name, data_source, created_at
        FROM ml_predictions
        WHERE user_id = ? AND device_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$userId, (int)$device['id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        echo json_encode(['available' => false, 'reason' => 'no_prediction']);
        exit;
    }

    echo json_encode([
        'available'                  => true,
        'id'                         => (int)$row['id'],
        'predicted_consumption_rate' => (float)$row['predicted_consumption_rate'],
        'current_fuel_liters'        => (float)$row['current_fuel_liters'],
        'estimated_range_km'         => (float)$row['estimated_range_km'],
        'model_name'                 => $row['model_name'],
        'data_source'                => $row['data_source'],
        'created_at'                 => $row['created_at'],
    ]);

} catch (Throwable $e) {
    error_log('ml_latest.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['available' => false, 'error' => 'Server error']);
}