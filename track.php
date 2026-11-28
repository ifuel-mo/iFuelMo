<?php
// ============================================================
// File: track.php — V4 (with Live Anomaly Detection)
// ============================================================
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/config/database.php';

// === TEST MODE ===
define('FUEL_TEST_MODE',        true);
define('FUEL_TEST_START_PCT',   90.00);
define('FUEL_TEST_PCT_PER_KM',  2.00);

// === GPS PLAUSIBILITY ===
define('MAX_SEGMENT_KM',  1.0);
define('MAX_SPEED_KMH',   100.0);
// =======================

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Not logged in']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'POST required']);
    exit;
}

$userId = (int)$_SESSION['user_id'];

$deviceId  = filter_input(INPUT_POST, 'device_id',        FILTER_VALIDATE_INT);
$fuelPctIn = filter_input(INPUT_POST, 'fuel_percentage',  FILTER_VALIDATE_FLOAT);
$gpsLat    = filter_input(INPUT_POST, 'gps_lat',          FILTER_VALIDATE_FLOAT);
$gpsLng    = filter_input(INPUT_POST, 'gps_lng',          FILTER_VALIDATE_FLOAT);

if (!$deviceId ||
    $gpsLat === null || $gpsLat === false ||
    $gpsLng === null || $gpsLng === false) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing or invalid fields']);
    exit;
}
if ($gpsLat < -90 || $gpsLat > 90 || $gpsLng < -180 || $gpsLng > 180) {
    http_response_code(400);
    echo json_encode(['error' => 'GPS out of range']);
    exit;
}

try {
    $check = $pdo->prepare("
        SELECT id FROM devices
        WHERE id = ? AND owner_id = ? AND status = 'registered'
        LIMIT 1
    ");
    $check->execute([$deviceId, $userId]);
    if (!$check->fetch()) {
        http_response_code(403);
        echo json_encode(['error' => 'Device not found for this user']);
        exit;
    }

    $prevStmt = $pdo->prepare("
        SELECT gps_lat, gps_lng, fuel_percentage, created_at
        FROM trip_segments
        WHERE device_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    $prevStmt->execute([$deviceId]);
    $prev = $prevStmt->fetch(PDO::FETCH_ASSOC);

    $distanceKm = null;
    $dtHours    = null;
    $impliedSpeedKmh = null;

    if ($prev) {
        $R    = 6371.0;
        $lat1 = deg2rad((float)$prev['gps_lat']);
        $lat2 = deg2rad($gpsLat);
        $dLat = $lat2 - $lat1;
        $dLng = deg2rad($gpsLng - (float)$prev['gps_lng']);
        $a    = sin($dLat/2)**2 + cos($lat1)*cos($lat2)*sin($dLng/2)**2;
        $c    = 2 * atan2(sqrt($a), sqrt(1-$a));
        $distanceKm = $R * $c;

        $prevTs  = strtotime($prev['created_at']);
        $nowTs   = time();
        $dtHours = max(0.0001, ($nowTs - $prevTs) / 3600.0);
        $impliedSpeedKmh = $distanceKm / $dtHours;
    }

    // === GPS JUMP GUARD ===
    if ($distanceKm !== null) {
        if ($distanceKm > MAX_SEGMENT_KM) {
            echo json_encode(['status' => 'skipped', 'reason' => 'segment_too_long']);
            exit;
        }
        if ($impliedSpeedKmh !== null && $impliedSpeedKmh > MAX_SPEED_KMH) {
            echo json_encode(['status' => 'skipped', 'reason' => 'implausible_speed']);
            exit;
        }
    }
    // =======================

    // === FUEL source ===
    if (FUEL_TEST_MODE) {
        if ($prev) {
            $prevFuel = (float)$prev['fuel_percentage'];
            $drop     = ($distanceKm ?? 0) * FUEL_TEST_PCT_PER_KM;
            $fuelPct  = max(0, $prevFuel - $drop);
        } else {
            $fuelPct = FUEL_TEST_START_PCT;
        }
    } else {
        $fuelPct = ($fuelPctIn !== null && $fuelPctIn !== false) ? $fuelPctIn : null;
    }

    if ($fuelPct === null) {
        http_response_code(400);
        echo json_encode(['error' => 'No fuel value available']);
        exit;
    }

    $consumption = null;
    if ($prev && $distanceKm !== null && $distanceKm >= 0.005) {
        $fuelDrop = (float)$prev['fuel_percentage'] - $fuelPct;
        if ($fuelDrop > 0) {
            $consumption = min($fuelDrop / $distanceKm, 100.0);
        }
    }

    $insert = $pdo->prepare("
        INSERT INTO trip_segments
            (user_id, device_id, gps_lat, gps_lng,
             fuel_percentage, distance_km, consumption_pct_per_km)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $insert->execute([
        $userId,
        $deviceId,
        $gpsLat,
        $gpsLng,
        $fuelPct,
        $distanceKm !== null ? round($distanceKm, 4) : null,
        $consumption !== null ? round($consumption, 4) : null,
    ]);

    $newId = (int)$pdo->lastInsertId();

    // ============================================================
    // 🔔 LIVE ANOMALY DETECTION (Rolling Average)
    // ============================================================
    if ($consumption !== null && $consumption > 0) {
        try {
            // Get the average of the last 30 valid segments (excluding the one we just inserted)
            $baseStmt = $pdo->prepare("
                SELECT AVG(consumption_pct_per_km) AS avg_rate, COUNT(*) AS n
                FROM (
                    SELECT consumption_pct_per_km FROM trip_segments
                    WHERE device_id = ?
                      AND consumption_pct_per_km IS NOT NULL
                      AND distance_km >= 0.010
                      AND id != ?
                    ORDER BY id DESC LIMIT 30
                ) t
            ");
            $baseStmt->execute([$deviceId, $newId]);
            $base = $baseStmt->fetch(PDO::FETCH_ASSOC);
            
            $n = (int)$base['n'];
            $baseline = (float)$base['avg_rate'];

            // Only trigger if we have enough data (at least 5 segments) and a valid baseline
            if ($n >= 5 && $baseline > 0) {
                $deviationPct = (($consumption - $baseline) / $baseline) * 100.0;
                $absDev = abs($deviationPct);
                
                // Threshold: 30% deviation
                if ($absDev >= 30.0) {
                    $type  = $deviationPct > 0 ? 'CONSUMPTION_HIGH' : 'CONSUMPTION_LOW';
                    $dirW  = $deviationPct > 0 ? 'higher' : 'lower';
                    $title = $deviationPct > 0 ? 'Abnormal Fuel Consumption (High)' : 'Abnormal Fuel Consumption (Low)';
                    
                    $message = sprintf(
                        'Your recent trip used %.1f%% %s fuel per km than usual. Trip: %.2f%%/km. Average: %.2f%%/km over %d trips.',
                        $absDev, $dirW, $consumption, $baseline, $n
                    );

                    // Prevent spamming: Only 1 anomaly per 2 hours
                    $recentCheck = $pdo->prepare("
                        SELECT id FROM notifications 
                        WHERE user_id = ? AND type = ? AND created_at > NOW() - INTERVAL 2 HOUR
                        LIMIT 1
                    ");
                    $recentCheck->execute([$userId, $type]);
                    
                    if (!$recentCheck->fetch()) {
                        $ins = $pdo->prepare("
                            INSERT INTO notifications
                                (user_id, device_id, type, title, body, message, is_read)
                            VALUES (?, ?, ?, ?, ?, ?, 0)
                        ");
                        $ins->execute([$userId, $deviceId, $type, $title, $message, $message]);
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('Live anomaly check failed: ' . $e->getMessage());
        }
    }
    // ============================================================

    // Rolling summary for the response
    $sumStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS segments,
            COALESCE(SUM(distance_km), 0) AS total_km,
            COALESCE(AVG(consumption_pct_per_km), 0) AS avg_pct_per_km
        FROM (
            SELECT distance_km, consumption_pct_per_km
            FROM trip_segments
            WHERE device_id = ? AND distance_km IS NOT NULL
            ORDER BY id DESC LIMIT 20
        ) t
    ");
    $sumStmt->execute([$deviceId]);
    $summary = $sumStmt->fetch(PDO::FETCH_ASSOC);

    echo json_encode([
        'status'                 => 'ok',
        'id'                     => $newId,
        'fuel_percentage'        => round((float)$fuelPct, 2),
        'distance_km'            => $distanceKm !== null ? round($distanceKm, 4) : null,
        'consumption_pct_per_km' => $consumption !== null ? round($consumption, 4) : null,
        'recent_segments'        => (int)$summary['segments'],
        'recent_avg_pct_per_km'  => round((float)$summary['avg_pct_per_km'], 4),
    ]);

} catch (Throwable $e) {
    error_log('track.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Server error']);
}