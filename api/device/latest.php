<?php
// ============================================================
// File: api/device/latest.php — V4 (Accurate Time Check)
// ============================================================
session_start();
require_once __DIR__ . '/../_bootstrap.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') json_out(['success' => false, 'message' => 'GET only'], 405);
if (!isset($_SESSION['user_id'])) json_out(['success' => false, 'message' => 'Not logged in'], 401);

try {
    $stmt = $pdo->prepare("
        SELECT id, device_id, data_channel_id, data_read_key,
               COALESCE(alert_threshold_pct, 25.00) AS alert_threshold_pct
        FROM devices
        WHERE owner_id = ? AND status = 'registered'
        LIMIT 1
    ");
    $stmt->execute([(int)$_SESSION['user_id']]);
    $device = $stmt->fetch();

    if (!$device) {
        json_out(['success' => false, 'paired' => false, 'message' => 'No device paired']);
    }

    // Dynamic Tank Capacity
    $motoStmt = $pdo->prepare("SELECT tankCapacity FROM motorcycles WHERE userID = ? LIMIT 1");
    $motoStmt->execute([(int)$_SESSION['user_id']]);
    $motoTank = $motoStmt->fetchColumn();
    $tankLiters = $motoTank !== false ? (float)$motoTank : (float) db_setting($pdo, 'default_tank_liters', 4.2);

    // Fetch from ThingSpeak
    $url = 'https://api.thingspeak.com/channels/' . $device['data_channel_id']
         . '/fields/1/last.json?api_key=' . $device['data_read_key'];

    $context  = stream_context_create(['http' => ['timeout' => 3]]);
    $response = @file_get_contents($url, false, $context);

    $reading = null;
    if ($response) {
        $tsData = json_decode($response, true);
        if ($tsData && isset($tsData['field1'])) {
            $percent = max(0, min(100, (float)$tsData['field1']));
            $liters  = ($percent / 100) * $tankLiters;
            
            // Calculate seconds ago
            $secondsAgo = 9999;
            if (!empty($tsData['created_at'])) {
                $tsTime = strtotime($tsData['created_at']);
                $secondsAgo = max(0, time() - $tsTime);
            }

            $reading = [
                'fuelPercent' => $percent,
                'fuelLiters'  => $liters,
                'rawADC'      => null,
                'created_at'  => $tsData['created_at'] ?? null,
                'seconds_ago' => $secondsAgo 
            ];
        }
    }

    json_out([
        'success' => true,
        'paired'  => true,
        'device'  => [
            'deviceID'          => $device['device_id'],
            'tankLiters'        => $tankLiters,
            'lastSeen'          => date('Y-m-d H:i:s'),
            'alertThresholdPct' => (float)$device['alert_threshold_pct'],
        ],
        'reading' => $reading,
    ]);

} catch (Throwable $e) {
    error_log('api/device/latest.php: ' . $e->getMessage());
    json_out(['success' => false, 'message' => 'Failed to load reading'], 500);
}