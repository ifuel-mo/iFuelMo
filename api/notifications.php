<?php
// ============================================================
// File: api/notifications.php — V4
// GET  → list user notifications
// POST → { action: 'mark_read' [, id] }
// POST → ?action=check_anomaly   (merged from V2 notification_check.php)
// ============================================================
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/admin_helpers.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Login required']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

try {

    // ---------- ANOMALY CHECK ----------
    if ($action === 'check_anomaly' && $method === 'POST') {
        $B_T = 10; $MIN_T = 3; $DEV = 25.0;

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

        $mlStmt = $pdo->prepare("
            SELECT id, predicted_consumption_rate FROM ml_predictions
            WHERE user_id = ? AND device_id = ?
            ORDER BY id DESC LIMIT 1
        ");
        $mlStmt->execute([$userId, $deviceId]);
        $ml = $mlStmt->fetch(PDO::FETCH_ASSOC);
        if (!$ml) {
            echo json_encode(['success' => true, 'created' => 0, 'reason' => 'no_ml_prediction']);
            exit;
        }

        $tank = (float) db_setting($pdo, 'default_tank_liters', 4.2);

        $baseStmt = $pdo->prepare("
            SELECT COUNT(*) AS n, COALESCE(AVG(consumption_pct_per_km),0) AS avg_rate
            FROM (
                SELECT consumption_pct_per_km FROM trip_segments
                WHERE device_id = ?
                  AND consumption_pct_per_km IS NOT NULL
                  AND distance_km >= 0.010
                ORDER BY id DESC LIMIT ?
            ) t
        ");
        $baseStmt->execute([$deviceId, $B_T * 20]);
        $base = $baseStmt->fetch(PDO::FETCH_ASSOC);
        $n = (int)$base['n'];
        $baselinePctPerKm = (float)$base['avg_rate'];

        if ($n < $MIN_T || $baselinePctPerKm <= 0) {
            echo json_encode(['success' => true, 'created' => 0, 'reason' => 'insufficient_baseline', 'n' => $n]);
            exit;
        }

        $mlPctPerKm  = ((float)$ml['predicted_consumption_rate'] / $tank) * 100.0;
        $deviationPct = (($mlPctPerKm - $baselinePctPerKm) / $baselinePctPerKm) * 100.0;
        $absDev       = abs($deviationPct);

        if ($absDev < $DEV) {
            echo json_encode([
                'success' => true, 'created' => 0,
                'reason'  => 'within_threshold',
                'deviation_pct' => round($deviationPct, 1),
            ]);
            exit;
        }

        $type  = $deviationPct > 0 ? 'CONSUMPTION_HIGH' : 'CONSUMPTION_LOW';
        $dirW  = $deviationPct > 0 ? 'higher' : 'lower';
        $title = $deviationPct > 0 ? 'Fuel consumption increased' : 'Fuel consumption decreased';
        $msg   = sprintf(
            'Latest ML prediction is %.1f%% %s than your recent average. Predicted: %.4f L/km (~%.2f%%/km). Recent average: %.2f%%/km over %d segments.',
            $absDev, $dirW,
            (float)$ml['predicted_consumption_rate'], $mlPctPerKm,
            $baselinePctPerKm, $n
        );

        $anomalyKey = 'ml_' . (int)$ml['id'];
        $context    = [
            'ml_prediction_id'        => (int)$ml['id'],
            'predicted_rate_l_per_km' => round((float)$ml['predicted_consumption_rate'], 5),
            'ml_pct_per_km'           => round($mlPctPerKm, 3),
            'baseline_pct_per_km'     => round($baselinePctPerKm, 3),
            'deviation_pct'           => round($deviationPct, 1),
            'baseline_segments'       => $n,
        ];

        try {
            $ins = $pdo->prepare("
                INSERT INTO notifications
                    (user_id, device_id, type, title, body, message, context_json, anomaly_key, is_read)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)
            ");
            $ins->execute([
                $userId, $deviceId, $type, $title, $msg, $msg,
                json_encode($context, JSON_UNESCAPED_UNICODE), $anomalyKey
            ]);
            $created = $ins->rowCount();
        } catch (PDOException $e) {
            $created = 0; // duplicate key — already notified
        }

        echo json_encode([
            'success'             => true,
            'created'             => $created,
            'type'                => $type,
            'deviation_pct'       => round($deviationPct, 1),
            'baseline_pct_per_km' => round($baselinePctPerKm, 3),
            'ml_pct_per_km'       => round($mlPctPerKm, 3),
        ]);
        exit;
    }

    // ---------- LIST ----------
    if ($method === 'GET') {
        $stmt = $pdo->prepare("
            SELECT id, device_id, type, title, body, message, link, context_json, is_read, created_at
            FROM notifications
            WHERE user_id = ?
            ORDER BY id DESC
            LIMIT 30
        ");
        $stmt->execute([$userId]);
        $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
        $unreadStmt->execute([$userId]);
        $unreadCount = (int)$unreadStmt->fetchColumn();

        echo json_encode([
            'success'       => true,
            'notifications' => $notifications,
            'unread_count'  => $unreadCount,
        ]);
        exit;
    }

    // ---------- MARK READ ----------
    if ($method === 'POST') {
        $input  = json_decode(file_get_contents('php://input'), true) ?: [];
        $act    = $input['action'] ?? '';

        if ($act === 'mark_read') {
            if (!empty($input['id'])) {
                $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
                $stmt->execute([(int)$input['id'], $userId]);
            } else {
                $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?");
                $stmt->execute([$userId]);
            }
            echo json_encode(['success' => true]);
            exit;
        }
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);

} catch (Throwable $e) {
    error_log('api/notifications.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error']);
}