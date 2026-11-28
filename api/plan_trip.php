<?php
// ============================================================
// File: api/plan_trip.php
// Smart, Fuel-Aware Route Recommendation
// ============================================================
session_start();
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Login required']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$input = json_decode(file_get_contents('php://input'), true);
$routeCoords = $input['route'] ?? []; // Array of [lat, lng]
$detourRadiusKm = 0.15; // Strictly 150 meters off the route

if (empty($routeCoords) || count($routeCoords) < 2) {
    echo json_encode(['success' => false, 'message' => 'Invalid route data.']);
    exit;
}

try {
    // ============================================================
    // 1. GET SMART FUEL DATA (Live Fuel + ML Rate)
    // ============================================================
    
    // A. Get current fuel percentage from ThingSpeak
    $devStmt = $pdo->prepare("SELECT data_channel_id, data_read_key FROM devices WHERE owner_id = ? AND status = 'registered' LIMIT 1");
    $devStmt->execute([$userId]);
    $device = $devStmt->fetch(PDO::FETCH_ASSOC);
    
    $currentFuelPct = 100; // Fallback if device is offline
    if ($device) {
        $tsUrl = 'https://api.thingspeak.com/channels/' . $device['data_channel_id'] . '/fields/1/last.json?api_key=' . $device['data_read_key'];
        $ctx = stream_context_create(['http' => ['timeout' => 2]]);
        $tsRes = @file_get_contents($tsUrl, false, $ctx);
        if ($tsRes) {
            $tsData = json_decode($tsRes, true);
            if (isset($tsData['field1'])) {
                $currentFuelPct = max(0, min(100, (float)$tsData['field1']));
            }
        }
    }

    // B. Get ML predicted rate (or fallback to 0.025 L/km)
    $mlStmt = $pdo->prepare("SELECT predicted_consumption_rate FROM ml_predictions WHERE user_id = ? ORDER BY id DESC LIMIT 1");
    $mlStmt->execute([$userId]);
    $mlRate = $mlStmt->fetchColumn();
    $mlRate = $mlRate !== false ? (float)$mlRate : 0.025; 

    // C. Get Tank Capacity (from motorcycle or fallback to 4.2)
    $motoStmt = $pdo->prepare("SELECT tankCapacity FROM motorcycles WHERE userID = ? LIMIT 1");
    $motoStmt->execute([$userId]);
    $tankCapacity = $motoStmt->fetchColumn();
    $tankCapacity = $tankCapacity !== false ? (float)$tankCapacity : 4.2;

    // D. Calculate Safe Range (Keep 15% reserve fuel to avoid running dry)
    $currentLiters = ($currentFuelPct / 100) * $tankCapacity;
    $safeLiters = $currentLiters * 0.85; 
    $maxSafeRangeKm = $safeLiters / $mlRate; // Total distance we can safely travel

    // ============================================================
    // 2. FETCH AND FILTER STATIONS
    // ============================================================
    $stmt = $pdo->query("
        SELECT s.id, s.name, s.brand, s.lat, s.lng,
               (SELECT MIN(price) FROM fuel_prices WHERE station_id = s.id) AS cheapest_price,
               (SELECT ft.display_name FROM fuel_prices fp JOIN fuel_types ft ON ft.id = fp.fuel_type_id WHERE fp.station_id = s.id ORDER BY fp.price ASC LIMIT 1) AS fuel_name
        FROM stations s
        WHERE s.status = 'active'
    ");
    $stations = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stationsAlongRoute = [];
    $startPoint = $routeCoords[0];

    // Calculate cumulative distance along the route for accurate distance measurement
    $cumulativeDistances = [0];
    $totalDist = 0;
    for ($i = 0; $i < count($routeCoords) - 1; $i++) {
        $totalDist += haversine($routeCoords[$i][0], $routeCoords[$i][1], $routeCoords[$i+1][0], $routeCoords[$i+1][1]);
        $cumulativeDistances[] = $totalDist;
    }

    foreach ($stations as $station) {
        $routeData = getRouteDistanceAndProgress($station['lat'], $station['lng'], $routeCoords, $cumulativeDistances);
        
        // Only keep stations strictly on the route
        if ($routeData['detour_km'] <= $detourRadiusKm) {
            $distFromStart = $routeData['distance_from_start'];
            
            // Only keep stations we can actually reach with our current fuel
            if ($distFromStart <= $maxSafeRangeKm) {
                $station['distance_from_start'] = round($distFromStart, 2);
                $station['distance_from_route'] = round($routeData['detour_km'], 2);
                $stationsAlongRoute[] = $station;
            }
        }
    }

    // ============================================================
    // 3. RECOMMENDATIONS
    // ============================================================
    $nearestStation = null;
    $bestValueStation = null;

    if (!empty($stationsAlongRoute)) {
        // A. Nearest
        $nearestList = $stationsAlongRoute;
        usort($nearestList, function($a, $b) {
            return $a['distance_from_start'] <=> $b['distance_from_start'];
        });
        $nearestStation = $nearestList[0];

        // B. Best Value (Cheapest price)
        $bestValueList = $stationsAlongRoute;
        usort($bestValueList, function($a, $b) {
            return $a['cheapest_price'] <=> $b['cheapest_price'];
        });
        $bestValueStation = $bestValueList[0];
    }

    echo json_encode([
        'success' => true, 
        'smart_data' => [
            'current_fuel_pct' => round($currentFuelPct, 1),
            'max_safe_range_km' => round($maxSafeRangeKm, 1),
            'ml_rate_l_per_km' => round($mlRate, 5),
            'tank_liters' => $tankCapacity
        ],
        'nearest' => $nearestStation,
        'best_value' => $bestValueStation,
        'stations' => array_slice($stationsAlongRoute, 0, 15)
    ]);

} catch (Throwable $e) {
    error_log('plan_trip.php: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Database error']);
}

function haversine($lat1, $lon1, $lat2, $lon2) {
    $R = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat/2) * sin($dLat/2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon/2) * sin($dLon/2);
    return $R * 2 * atan2(sqrt($a), sqrt(1-$a));
}

// Calculates detour AND distance from start along the route
function getRouteDistanceAndProgress($lat, $lng, $route, $cumulativeDistances) {
    $minDistance = PHP_FLOAT_MAX;
    $distFromStart = 0;
    
    for ($i = 0; $i < count($route) - 1; $i += 5) {
        $p1 = $route[$i];
        $p2 = $route[$i + 1];
        
        $dist = distanceToSegment($lat, $lng, $p1[0], $p1[1], $p2[0], $p2[1]);
        if ($dist < $minDistance) {
            $minDistance = $dist;
            // Approximate distance from start (point index)
            $distFromStart = $cumulativeDistances[$i];
        }
    }
    return ['detour_km' => $minDistance, 'distance_from_start' => $distFromStart];
}

function distanceToSegment($pLat, $pLng, $lat1, $lng1, $lat2, $lng2) {
    $R = 6371;
    $toRad = function($d) { return $d * M_PI / 180; };

    $x = $toRad($pLng) * cos($toRad($pLat));
    $y = $toRad($pLat);
    $x1 = $toRad($lng1) * cos($toRad($lat1));
    $y1 = $toRad($lat1);
    $x2 = $toRad($lng2) * cos($toRad($lat2));
    $y2 = $toRad($lat2);
    
    $dx = $x2 - $x1;
    $dy = $y2 - $y1;
    
    if ($dx == 0 && $dy == 0) {
        return sqrt(pow($x - $x1, 2) + pow($y - $y1, 2)) * $R;
    }
    
    $t = (($x - $x1) * $dx + ($y - $y1) * $dy) / ($dx * $dx + $dy * $dy);
    $t = max(0, min(1, $t));
    
    $projX = $x1 + $t * $dx;
    $projY = $y1 + $t * $dy;
    
    return sqrt(pow($x - $projX, 2) + pow($y - $projY, 2)) * $R;
}