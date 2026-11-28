<?php
// ============================================================
// File: live_estimate.php
// Rolling fuel-consumption estimate (GPS-derived) — tank from settings
// ============================================================
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/config/database.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Not logged in']);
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
        http_response_code(404);
        echo json_encode(['error' => 'No registered device']);
        exit;
    }

    $devicePk   = (int)$device['id'];
    $tankLiters = (float) db_setting($pdo, 'default_tank_liters', 4.2);

    $sumStmt = $pdo->prepare("
        SELECT
            COUNT(*)                              AS segments,
            COALESCE(SUM(distance_km), 0)         AS total_km,
            COALESCE(AVG(consumption_pct_per_km),0) AS avg_pct_per_km
        FROM (
            SELECT distance_km, consumption_pct_per_km
            FROM trip_segments
            WHERE device_id = ?
              AND distance_km IS NOT NULL
            ORDER BY id DESC
            LIMIT 20
        ) t
    ");
    $sumStmt->execute([$devicePk]);
    $summary = $sumStmt->fetch(PDO::FETCH_ASSOC);

    $lastStmt = $pdo->prepare("
        SELECT fuel_percentage, created_at
        FROM trip_segments
        WHERE device_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    $lastStmt->execute([$devicePk]);
    $last = $lastStmt->fetch(PDO::FETCH_ASSOC);

    $avgPctPerKm = (float)$summary['avg_pct_per_km'];
    $currentFuel = $last ? (float)$last['fuel_percentage'] : null;
    $segments    = (int)$summary['segments'];
    $totalKm     = (float)$summary['total_km'];

    // km per 1% of tank
    $kmPer1Pct = ($avgPctPerKm > 0) ? (1.0 / $avgPctPerKm) : null;
    $rangeKm   = ($currentFuel !== null && $kmPer1Pct !== null)
                 ? ($currentFuel * $kmPer1Pct) : null;

    echo json_encode([
        'device_pk'          => $devicePk,
        'device_id'          => $device['device_id'],
        'tank_liters'        => $tankLiters,
        'segments'           => $segments,
        'total_tracked_km'   => round($totalKm, 3),
        'avg_pct_per_km'     => $avgPctPerKm > 0 ? round($avgPctPerKm, 4) : null,
        'km_per_1_percent'   => $kmPer1Pct !== null ? round($kmPer1Pct, 3) : null,
        'current_fuel_pct'   => $currentFuel !== null ? round($currentFuel, 2) : null,
        'estimated_range_km' => $rangeKm !== null ? round($rangeKm, 1) : null,
        'last_segment_at'    => $last['created_at'] ?? null,
    ]);

} catch (Throwable $e) {
    error_log('live_estimate.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Server error']);
}