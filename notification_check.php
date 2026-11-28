<?php
// ============================================================
// File: notification_check.php
// Standalone endpoint — compares latest ML prediction to rolling
// avg of recent trips. Fires an anomaly notification.
// (Also exposed via api/notifications.php?action=check_anomaly)
// ============================================================
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/config/database.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit;
}

$userId = (int)$_SESSION['user_id'];

const BASELINE_TRIPS = 10;
const MIN_TRIPS      = 3;
const DEVIATION_PCT  = 25.0;

try {
    $devStmt = $pdo->prepare("
        SELECT id FROM devices
        WHERE owner_id = ? AND status = 'registered'
        LIMIT 1
    ");
    $devStmt->execute([$userId]);
    $device = $devStmt->fetch(PDO::FETCH_ASSOC);
    if (!$device) {
        echo json_encode(['success' => false, 'message' => 'No device']);
        exit;
    }
    $deviceId = (int)$device['id'];
    $tank     = (float) db_setting($pdo, 'default_tank_liters', 4.2);

    $mlStmt = $pdo->prepare("
        SELECT id, predicted_consumption_rate
        FROM ml_predictions
        WHERE user_id = ? AND device_id = ?
        ORDER BY id DESC LIMIT 1
    ");
    $mlStmt->execute([$userId, $deviceId]);
    $ml = $mlStmt->fetch(PDO::FETCH_ASSOC);
    if (!$ml) {
        echo json_encode(['success' => true, 'created' => 0, 'reason' => 'no_ml_prediction']);
        exit;
    }

    $baseStmt = $pdo->prepare("
        SELECT COUNT(*) AS n, COALESCE(AVG(consumption_pct_per_km), 0) AS avg_rate
        FROM (
            SELECT consumption_pct_per_km FROM trip_segments
            WHERE device_id = ?
              AND consumption_pct_per_km IS NOT NULL
              AND distance_km >= 0.010
            ORDER BY id DESC LIMIT ?
        ) t
    ");
    $baseStmt->execute([$deviceId, BASELINE_TRIPS * 20]);
    $base = $baseStmt->fetch(PDO::FETCH_ASSOC);

    $n                = (int)$base['n'];
    $baselinePctPerKm = (float)$base['avg_rate'];

    if ($n < MIN_TRIPS || $baselinePctPerKm <= 0) {
        echo json_encode([
            'success' => true, 'created' => 0,
            'reason'  => 'insufficient_baseline', 'n' => $n,
        ]);
        exit;
    }

    $mlPctPerKm   = ((float)$ml['predicted_consumption_rate'] / $tank) * 100.0;
    $deviationPct = (($mlPctPerKm - $baselinePctPerKm) / $baselinePctPerKm) * 100.0;
    $absDev       = abs($deviationPct);

    if ($absDev < DEVIATION_PCT) {
        echo json_encode([
            'success' => true, 'created' => 0,
            'reason' => 'within_threshold',
            'deviation_pct' => round($deviationPct, 1),
        ]);
        exit;
    }

    $type  = $deviationPct > 0 ? 'CONSUMPTION_HIGH' : 'CONSUMPTION_LOW';
    $dirW  = $deviationPct > 0 ? 'higher' : 'lower';
    $title = $deviationPct > 0 ? 'Fuel consumption increased' : 'Fuel consumption decreased';

    $message = sprintf(
        'Latest ML prediction is %.1f%% %s than your recent average. ' .
        'Predicted: %.4f L/km (~%.2f%%/km). Recent average: %.2f%%/km over %d segments.',
        $absDev, $dirW,
        (float)$ml['predicted_consumption_rate'], $mlPctPerKm,
        $baselinePctPerKm, $n
    );

    $anomalyKey  = 'ml_' . (int)$ml['id'];
    $contextJson = json_encode([
        'ml_prediction_id'        => (int)$ml['id'],
        'predicted_rate_l_per_km' => round((float)$ml['predicted_consumption_rate'], 5),
        'ml_pct_per_km'           => round($mlPctPerKm, 3),
        'baseline_pct_per_km'     => round($baselinePctPerKm, 3),
        'deviation_pct'           => round($deviationPct, 1),
        'baseline_segments'       => $n,
    ]);

    try {
        $ins = $pdo->prepare("
            INSERT INTO notifications
                (user_id, device_id, type, title, body, message, context_json, anomaly_key, is_read)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)
        ");
        $ins->execute([
            $userId, $deviceId, $type, $title, $message, $message,
            $contextJson, $anomalyKey,
        ]);
        $created = $ins->rowCount();
    } catch (PDOException $e) {
        $created = 0; // duplicate anomaly_key — already notified
    }

    echo json_encode([
        'success'             => true,
        'created'             => $created,
        'type'                => $type,
        'deviation_pct'       => round($deviationPct, 1),
        'baseline_pct_per_km' => round($baselinePctPerKm, 3),
        'ml_pct_per_km'       => round($mlPctPerKm, 3),
    ]);

} catch (Throwable $e) {
    error_log('notification_check.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error']);
}