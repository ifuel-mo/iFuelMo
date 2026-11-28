<?php
// File: api/admin/price_requests.php
require_once __DIR__ . '/../../includes/admin_helpers.php';
$adminId = require_admin();
require_once __DIR__ . '/../../includes/csrf.php';

$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        $status = in_array($_GET['status'] ?? '', ['pending','approved','declined'], true) ? $_GET['status'] : 'pending';
        $page  = (int)($_GET['page'] ?? 1);
        $limit = (int)($_GET['limit'] ?? 20);

        $sqlBase = "
            SELECT r.*, u.name AS user_name, u.email AS user_email,
                   s.name AS station_name, s.brand,
                   ft.display_name AS fuel_name
            FROM fuel_price_requests r
            JOIN users u       ON u.id = r.user_id
            JOIN stations s    ON s.id = r.station_id
            JOIN fuel_types ft ON ft.id = r.fuel_type_id
            WHERE r.status = ?
            ORDER BY r.created_at DESC
        ";
        $countSql = "SELECT COUNT(*) FROM fuel_price_requests WHERE status = ?";

        $pageData = pager($pdo, $countSql, $sqlBase, [$status], $page, $limit);
        admin_json(['success' => true] + $pageData);
    }

    if ($method === 'POST') {
        $b = body();
        $id = (int)($b['id'] ?? 0);
        $action = $_GET['action'] ?? '';

        if ($id <= 0) admin_json(['success' => false, 'message' => 'id required'], 422);

        $stmt = $pdo->prepare("SELECT * FROM fuel_price_requests WHERE id=? AND status='pending'");
        $stmt->execute([$id]);
        $req = $stmt->fetch();
        if (!$req) admin_json(['success' => false, 'message' => 'Request not found or already reviewed'], 404);

        if ($action === 'approve') {
            $pdo->beginTransaction();
            $cur = $pdo->prepare("SELECT price FROM fuel_prices WHERE station_id=? AND fuel_type_id=?");
            $cur->execute([$req['station_id'], $req['fuel_type_id']]);
            $oldPrice = $cur->fetchColumn();
            $oldPrice = $oldPrice !== false ? (float)$oldPrice : null;

            $pdo->prepare("
                INSERT INTO fuel_prices (station_id, fuel_type_id, price, updated_by)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE price = VALUES(price), updated_by = VALUES(updated_by)
            ")->execute([$req['station_id'], $req['fuel_type_id'], $req['suggested_price'], $adminId]);

            $pdo->prepare("
                INSERT INTO fuel_price_history
                    (station_id, fuel_type_id, old_price, new_price, changed_by, change_source, request_id)
                VALUES (?, ?, ?, ?, ?, 'request_approved', ?)
            ")->execute([$req['station_id'], $req['fuel_type_id'], $oldPrice, $req['suggested_price'], $adminId, $id]);

            $pdo->prepare("UPDATE fuel_price_requests SET status='approved', reviewed_by=?, reviewed_at=NOW() WHERE id=?")->execute([$adminId, $id]);
            
            // Notify User
            $notif = $pdo->prepare("
                INSERT INTO notifications (user_id, type, title, body, link)
                VALUES (?, 'request_approved', 'Price Suggestion Approved', 'Your price update was approved!', 'index.php')
            ");
            $notif->execute([$req['user_id']]);
            
            $pdo->commit();

            admin_json(['success' => true]);
        }

        if ($action === 'decline') {
            $reason = trim((string)($b['reason'] ?? ''));
            if ($reason === '') admin_json(['success' => false, 'message' => 'Reason required'], 422);

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE fuel_price_requests SET status='declined', reviewed_by=?, reviewed_at=NOW(), decline_reason=? WHERE id=?")->execute([$adminId, $reason, $id]);
            
            // Notify User
            $notif = $pdo->prepare("
                INSERT INTO notifications (user_id, type, title, body, link)
                VALUES (?, 'request_declined', 'Price Suggestion Declined', ?, 'index.php')
            ");
            $notif->execute([$req['user_id'], "Reason: " . $reason]);
            
            $pdo->commit();

            admin_json(['success' => true]);
        }

        admin_json(['success' => false, 'message' => 'Unknown action'], 400);
    }

    admin_json(['success' => false, 'message' => 'Method not allowed'], 405);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('admin/price_requests.php: ' . $e->getMessage());
    admin_json(['success' => false, 'message' => 'Database error: ' . $e->getMessage()], 500);
}