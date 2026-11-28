<?php
// File: api/stations.php
// GET → list all active stations with their current approved prices.
// Optional: ?lat=&lng= to add distance_km to each row.
// Optional: ?q=search to filter by name/brand/address.

session_start();
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $search = trim((string)($_GET['q'] ?? ''));
    $lat    = isset($_GET['lat']) && is_numeric($_GET['lat']) ? (float)$_GET['lat'] : null;
    $lng    = isset($_GET['lng']) && is_numeric($_GET['lng']) ? (float)$_GET['lng'] : null;

    $where = ["s.status = 'active'"];
    $params = [];
    if ($search !== '') {
        $where[] = "(s.name LIKE ? OR s.brand LIKE ? OR s.address LIKE ?)";
        $like = "%$search%";
        array_push($params, $like, $like, $like);
    }
    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $stmt = $pdo->prepare("
        SELECT s.id, s.name, s.brand, s.address, s.description,
               s.lat, s.lng, s.logo_path
        FROM stations s
        $whereSql
        ORDER BY s.name ASC
    ");
    $stmt->execute($params);
    $stations = $stmt->fetchAll();

    // Attach prices
    if (!empty($stations)) {
        $ids = array_column($stations, 'id');
        $in  = implode(',', array_fill(0, count($ids), '?'));
        
        // --- FIX: Added fp.fuel_type_id to the SELECT query ---
        $pStmt = $pdo->prepare("
            SELECT fp.station_id, fp.fuel_type_id, ft.key_name, ft.display_name,
                   fp.price, fp.updated_at
            FROM fuel_prices fp
            JOIN fuel_types ft ON ft.id = fp.fuel_type_id
            WHERE fp.station_id IN ($in)
            ORDER BY ft.sort_order
        ");
        $pStmt->execute($ids);
        $byStation = [];
        foreach ($pStmt->fetchAll() as $r) {
            $byStation[(int)$r['station_id']][] = [
                'fuel_type_id' => (int)$r['fuel_type_id'], // <--- FIX: Added this field
                'fuel'         => $r['key_name'],
                'label'        => $r['display_name'],
                'price'        => (float)$r['price'],
                'updated_at'   => $r['updated_at'],
            ];
        }
        foreach ($stations as &$s) {
            $s['prices']    = $byStation[(int)$s['id']] ?? [];
            $s['lat']       = (float)$s['lat'];
            $s['lng']       = (float)$s['lng'];
            $s['distance_km'] = null;
            if ($lat !== null && $lng !== null) {
                $R = 6371.0;
                $dLat = deg2rad($s['lat'] - $lat);
                $dLng = deg2rad($s['lng'] - $lng);
                $a = sin($dLat/2)**2 + cos(deg2rad($lat)) * cos(deg2rad($s['lat'])) * sin($dLng/2)**2;
                $s['distance_km'] = round($R * 2 * atan2(sqrt($a), sqrt(1-$a)), 3);
            }
        }
        unset($s);

        if ($lat !== null && $lng !== null) {
            usort($stations, fn($a, $b) => ($a['distance_km'] ?? PHP_FLOAT_MAX) <=> ($b['distance_km'] ?? PHP_FLOAT_MAX));
        }
    }

    echo json_encode(['success' => true, 'stations' => $stations]);
} catch (Throwable $e) {
    error_log('api/stations.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error']);
}