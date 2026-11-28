<?php
// File: api/admin/reports.php
require_once __DIR__ . '/../../includes/admin_helpers.php';
$adminId = require_admin();

$type = $_GET['type'] ?? '';
$start = $_GET['start'] ?? '';
$end = $_GET['end'] ?? '';

if (!$type) {
    die("Report type required.");
}

// Build date filter
$dateSql = "";
$params = [];
if ($start && $end) {
    $dateSql = " AND created_at >= ? AND created_at <= ?";
    $params = [$start . ' 00:00:00', $end . ' 23:59:59'];
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="report_' . $type . '_' . date('Ymd') . '.csv"');

$output = fopen('php://output', 'w');

try {
    if ($type === 'users') {
        fputcsv($output, ['ID', 'Name', 'Email', 'Role', 'Date Joined']);
        $sql = "SELECT id, name, email, role, created_at FROM users WHERE 1=1 $dateSql ORDER BY id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($output, $row);
        }
    } 
    elseif ($type === 'stations') {
        fputcsv($output, ['Station ID', 'Name', 'Brand', 'Address', 'Fuel Type', 'Current Price', 'Last Updated']);
        $sql = "
            SELECT s.id, s.name, s.brand, s.address, ft.display_name, fp.price, fp.updated_at
            FROM stations s
            LEFT JOIN fuel_prices fp ON fp.station_id = s.id
            LEFT JOIN fuel_types ft ON ft.id = fp.fuel_type_id
            WHERE s.status = 'active'
            ORDER BY s.name ASC, ft.sort_order ASC
        ";
        $stmt = $pdo->query($sql);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($output, $row);
        }
    }
    elseif ($type === 'requests') {
        fputcsv($output, ['Request ID', 'Date', 'User', 'Station', 'Fuel Type', 'Current Price', 'Suggested Price', 'Status', 'Decline Reason']);
        $sql = "
            SELECT r.id, r.created_at, u.name AS user_name, s.name AS station_name, 
                   ft.display_name AS fuel_name, r.current_price_at_submit, r.suggested_price, 
                   r.status, r.decline_reason
            FROM fuel_price_requests r
            JOIN users u ON u.id = r.user_id
            JOIN stations s ON s.id = r.station_id
            JOIN fuel_types ft ON ft.id = r.fuel_type_id
            WHERE 1=1 $dateSql
            ORDER BY r.id DESC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($output, $row);
        }
    }

    fclose($output);
    exit;
} catch (Throwable $e) {
    // If headers are sent, we can't output JSON, so just output the error in CSV format
    fputcsv($output, ['Error generating report', $e->getMessage()]);
    fclose($output);
    exit;
}