<?php
// File: api/admin/save_scanned_station.php
require_once __DIR__ . '/../../includes/admin_helpers.php';
$adminId = require_admin();
require_once __DIR__ . '/../../includes/csrf.php';

try {
    // Check CSRF flexibly
    $sentToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    if (!empty($_SESSION['admin_csrf']) && !empty($sentToken)) {
        if (!hash_equals($_SESSION['admin_csrf'], $sentToken)) {
            admin_json(['success' => false, 'message' => 'CSRF token invalid.'], 419);
        }
    }

    $b = body();

    $name    = trim((string)($b['name'] ?? ''));
    $brand   = trim((string)($b['brand'] ?? ''));
    $address = trim((string)($b['address'] ?? ''));
    $lat     = (float)($b['lat'] ?? 0);
    $lng     = (float)($b['lng'] ?? 0);
    $prices  = $b['prices'] ?? []; // Array of fuel_type_id => price

    if ($name === '' || $lat == 0 || $lng == 0) {
        admin_json(['success' => false, 'message' => 'Name and location are required.'], 422);
    }

    $pdo->beginTransaction();

    // 1. Check if station already exists (by name + lat/lng to prevent duplicates)
    $chk = $pdo->prepare("SELECT id FROM stations WHERE name = ? AND lat = ? AND lng = ? LIMIT 1");
    $chk->execute([$name, $lat, $lng]);
    $existingId = $chk->fetchColumn();

    if ($existingId) {
        $stationId = (int)$existingId;
        // Update existing
        $pdo->prepare("UPDATE stations SET brand=?, address=? WHERE id=?")
            ->execute([$brand ?: null, $address ?: null, $stationId]);
    } else {
        // Create new
        $pdo->prepare("
            INSERT INTO stations (name, brand, address, lat, lng, status, created_by)
            VALUES (?, ?, ?, ?, ?, 'active', ?)
        ")->execute([$name, $brand ?: null, $address ?: null, $lat, $lng, $adminId]);
        $stationId = (int)$pdo->lastInsertId();
    }

    // 2. Save Prices
    $insPrice = $pdo->prepare("
        INSERT INTO fuel_prices (station_id, fuel_type_id, price, updated_by)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE price = VALUES(price), updated_by = VALUES(updated_by)
    ");
    
    $history = $pdo->prepare("
        INSERT INTO fuel_price_history (station_id, fuel_type_id, new_price, changed_by, change_source)
        VALUES (?, ?, ?, ?, 'admin_direct')
    ");

    foreach ($prices as $fuelId => $priceVal) {
        if (is_numeric($priceVal) && $priceVal > 0) {
            $insPrice->execute([$stationId, (int)$fuelId, (float)$priceVal, $adminId]);
            $history->execute([$stationId, (int)$fuelId, (float)$priceVal, $adminId]);
        }
    }

    $pdo->commit();
    admin_json(['success' => true, 'station_id' => $stationId]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('save_scanned_station: ' . $e->getMessage());
    admin_json(['success' => false, 'message' => 'Database error: ' . $e->getMessage()], 500);
}