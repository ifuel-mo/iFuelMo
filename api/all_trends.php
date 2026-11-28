<?php
// File: api/all_trends.php
session_start();
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Login required']);
    exit;
}

try {
    // Fetch all active stations with their current cheapest price and trend
    $stmt = $pdo->query("
        SELECT s.id, s.name, s.brand,
               (SELECT MIN(price) FROM fuel_prices WHERE station_id = s.id) AS current_price,
               (SELECT ft.display_name FROM fuel_prices fp JOIN fuel_types ft ON ft.id = fp.fuel_type_id WHERE fp.station_id = s.id ORDER BY fp.price ASC LIMIT 1) AS fuel_name,
               t.trend, t.predicted_price
        FROM stations s
        LEFT JOIN fuel_price_trends t ON t.station_id = s.id
        WHERE s.status = 'active'
        ORDER BY s.name ASC
    ");
    $stations = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['success' => true, 'stations' => $stations]);

} catch (Throwable $e) {
    error_log('all_trends.php: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Database error']);
}