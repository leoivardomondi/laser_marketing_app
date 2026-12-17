<?php
/**
 * Reports & Performance Dashboard API
 * Provides daily, weekly, monthly marketing & sales analytics,
 * timeline movements, marketer leaderboards, and CSV exports.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = Database::getConnection();
$action = $_GET['action'] ?? 'dashboard';
$authUser = requireAuth();

// Strict Access Control: Executive Dashboard, Route Timelines, and CSV Exports are restricted to Managers only
if (!isManagerRole($authUser)) {
    if ($action === 'export_csv') {
        http_response_code(403);
        die("Access Denied: Financial and operational CSV exports are restricted to Managers.");
    }
    sendJsonResponse([
        'success' => false,
        'error' => 'Access Denied: The executive operations dashboard and movement timeline are restricted to Managers only.'
    ], 403);
}

// -------------------------------------------------------------
// 1. LIVE PERFORMANCE DASHBOARD METRICS
// -------------------------------------------------------------
if ($action === 'dashboard') {
    $period = $_GET['period'] ?? 'all'; // 'today', 'week', 'month', 'all'
    $marketerId = intval($_GET['marketer_id'] ?? 0);

    $dateFilterPin = "1=1";
    $dateFilterSale = "1=1";

    $today = date('Y-m-d');
    $weekAgo = date('Y-m-d H:i:s', strtotime('-7 days'));
    $monthAgo = date('Y-m-d H:i:s', strtotime('-30 days'));

    if ($period === 'today') {
        $dateFilterPin = "DATE(p.created_at) = '$today'";
        $dateFilterSale = "DATE(s.created_at) = '$today'";
    } elseif ($period === 'week') {
        $dateFilterPin = "p.created_at >= '$weekAgo'";
        $dateFilterSale = "s.created_at >= '$weekAgo'";
    } elseif ($period === 'month') {
        $dateFilterPin = "p.created_at >= '$monthAgo'";
        $dateFilterSale = "s.created_at >= '$monthAgo'";
    }

    $marketerFilterPin = ($marketerId > 0) ? " AND p.marketer_id = $marketerId" : "";
    $marketerFilterSale = ($marketerId > 0) ? " AND s.marketer_id = $marketerId" : "";

    // Overall Counts (excluding cancelled entries)
    $stmt1 = $pdo->query("SELECT COUNT(*) as total_pins FROM pinned_locations p WHERE COALESCE(p.status, 'contacted') != 'cancelled' AND $dateFilterPin $marketerFilterPin");
    $totalPins = $stmt1->fetch()['total_pins'] ?? 0;

    $dateFilterRef = str_replace('p.', 'r.', $dateFilterPin);
    $marketerFilterRef = ($marketerId > 0) ? " AND r.marketer_id = $marketerId" : "";
    $totalReferrers = (int)$pdo->query("SELECT COUNT(*) FROM referrers r WHERE COALESCE(r.status, 'active') != 'cancelled' AND $dateFilterRef $marketerFilterRef")->fetchColumn();
    $totalAreas = (int)$pdo->query("
        SELECT COUNT(*) FROM (
            SELECT LOWER(TRIM(COALESCE(p.county,''))) || '|' || LOWER(TRIM(COALESCE(p.sub_county,''))) || '|' || LOWER(TRIM(COALESCE(p.area_ward,''))) AS area_key
            FROM pinned_locations p WHERE COALESCE(p.status, 'contacted') != 'cancelled' AND $dateFilterPin $marketerFilterPin
            UNION
            SELECT LOWER(TRIM(COALESCE(r.county,''))) || '|' || LOWER(TRIM(COALESCE(r.sub_county,''))) || '|' || LOWER(TRIM(COALESCE(r.area_name,''))) AS area_key
            FROM referrers r WHERE COALESCE(r.status, 'active') != 'cancelled' AND $dateFilterRef $marketerFilterRef
        ) WHERE area_key != '||'
    ")->fetchColumn();

    $stmt2 = $pdo->query("
        SELECT COUNT(*) as total_bookings,
               COALESCE(SUM(s.total_amount), 0) as gross_sales,
               COALESCE(SUM(CASE WHEN COALESCE(s.payment_approval_status, 'approved') = 'approved' THEN s.paid_amount ELSE 0 END), 0) as collected_revenue,
               COALESCE(SUM(s.commission_amount), 0) as total_commissions,
               COALESCE(SUM(COALESCE(s.marketer_commission_amount, 0)), 0) as total_marketer_commissions
        FROM sales_bookings s
        WHERE s.order_status != 'cancelled' AND $dateFilterSale $marketerFilterSale
    ");
    $salesMetrics = $stmt2->fetch();

    $stmt3 = $pdo->query("SELECT COUNT(*) as completed_vehicles FROM sales_bookings s WHERE s.order_status = 'completed' AND $dateFilterSale $marketerFilterSale");
    $completedVehicles = $stmt3->fetch()['completed_vehicles'] ?? 0;

    // Breakdown by Category (Car Wash vs Auto Garage vs Petrol Station)
    $stmtCat = $pdo->query("
        SELECT p.category, COUNT(*) as count 
        FROM pinned_locations p 
        WHERE COALESCE(p.status, 'contacted') != 'cancelled' AND $dateFilterPin $marketerFilterPin 
        GROUP BY p.category
    ");
    $categories = $stmtCat->fetchAll();

    // Marketer Leaderboard (Includes Areas Added, Referrers Recorded, Bookings, Revenue & 10% Commission Earned)
    $stmtLeaders = $pdo->query("
        SELECT u.id, u.name, u.phone,
               (SELECT COUNT(*) FROM (
                    SELECT LOWER(TRIM(COALESCE(p2.county,''))) || '|' || LOWER(TRIM(COALESCE(p2.sub_county,''))) || '|' || LOWER(TRIM(COALESCE(p2.area_ward,''))) AS ak
                    FROM pinned_locations p2 WHERE p2.marketer_id = u.id AND COALESCE(p2.status, 'contacted') != 'cancelled'
                    UNION
                    SELECT LOWER(TRIM(COALESCE(r2.county,''))) || '|' || LOWER(TRIM(COALESCE(r2.sub_county,''))) || '|' || LOWER(TRIM(COALESCE(r2.area_name,''))) AS ak
                    FROM referrers r2 WHERE r2.marketer_id = u.id AND COALESCE(r2.status, 'active') != 'cancelled'
                ) WHERE ak != '||') AS areas_count,
               (SELECT COUNT(*) FROM referrers r3 WHERE r3.marketer_id = u.id AND COALESCE(r3.status, 'active') != 'cancelled') AS referrers_count,
               (SELECT COUNT(*) FROM pinned_locations p3 WHERE p3.marketer_id = u.id AND COALESCE(p3.status, 'contacted') != 'cancelled') AS visits_count,
               (SELECT COUNT(*) FROM sales_bookings s2 WHERE s2.marketer_id = u.id AND s2.order_status != 'cancelled') AS bookings_count,
               (SELECT COALESCE(SUM(CASE WHEN COALESCE(s3.payment_approval_status, 'approved') = 'approved' THEN s3.paid_amount ELSE 0 END), 0) FROM sales_bookings s3 WHERE s3.marketer_id = u.id AND s3.order_status != 'cancelled') AS revenue_generated,
               (SELECT COALESCE(SUM(COALESCE(s4.marketer_commission_amount, 0)), 0) FROM sales_bookings s4 WHERE s4.attributed_marketer_id = u.id AND s4.order_status != 'cancelled') AS marketer_commission_earned
        FROM users u
        WHERE u.role IN ('marketer', 'marketer_installer', 'admin', 'manager')
        ORDER BY marketer_commission_earned DESC, referrers_count DESC, bookings_count DESC
    ");
    $leaderboard = $stmtLeaders->fetchAll();

    // Top Referring Partners (Which Car Wash / Garage generates the most clients)
    $stmtPartners = $pdo->query("
        SELECT p.id, p.business_name, p.category, p.county, p.sub_county, p.area_ward, p.phone,
               u.name as recorded_by_marketer,
               COUNT(CASE WHEN s.order_status != 'cancelled' THEN s.id END) as total_leads,
               SUM(CASE WHEN s.order_status = 'completed' THEN 1 ELSE 0 END) as completed_sales,
               COALESCE(SUM(CASE WHEN s.order_status != 'cancelled' THEN s.commission_amount ELSE 0 END), 0) as total_commission_accrued
        FROM pinned_locations p
        LEFT JOIN users u ON p.marketer_id = u.id
        LEFT JOIN sales_bookings s ON p.id = s.referral_partner_id
        WHERE COALESCE(p.status, 'contacted') != 'cancelled'
        GROUP BY p.id, p.business_name, p.category, p.county, p.sub_county, p.area_ward, p.phone, u.name
        ORDER BY total_leads DESC, completed_sales DESC
        LIMIT 10
    ");
    $topPartners = $stmtPartners->fetchAll();

    sendJsonResponse([
        'success' => true,
        'period' => $period,
        'metrics' => [
            'total_pins' => (int)$totalPins,
            'total_areas' => $totalAreas,
            'total_referrers' => $totalReferrers,
            'total_bookings' => (int)($salesMetrics['total_bookings'] ?? 0),
            'completed_vehicles' => (int)$completedVehicles,
            'gross_sales' => floatval($salesMetrics['gross_sales'] ?? 0),
            'collected_revenue' => floatval($salesMetrics['collected_revenue'] ?? 0),
            'total_commissions' => floatval($salesMetrics['total_commissions'] ?? 0),
            'total_marketer_commissions' => floatval($salesMetrics['total_marketer_commissions'] ?? 0),
        ],
        'categories' => $categories,
        'leaderboard' => $leaderboard,
        'top_partners' => $topPartners
    ]);
}

// -------------------------------------------------------------
// 2. TIMELINE MOVEMENT & ROUTE TRAIL
// -------------------------------------------------------------
if ($action === 'timeline') {
    $marketerId = intval($_GET['marketer_id'] ?? 0);
    $date = trim($_GET['date'] ?? date('Y-m-d'));

    $sql = "
        SELECT t.*, u.name as marketer_name 
        FROM marketer_timeline t
        LEFT JOIN users u ON t.marketer_id = u.id
        WHERE 1=1
    ";
    $params = [];

    if ($marketerId > 0) {
        $sql .= " AND t.marketer_id = ?";
        $params[] = $marketerId;
    }
    if (!empty($date)) {
        $sql .= " AND DATE(t.created_at) = ?";
        $params[] = $date;
    }

    $sql .= " ORDER BY t.created_at ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $crumbs = $stmt->fetchAll();

    sendJsonResponse([
        'success' => true,
        'marketer_id' => $marketerId,
        'date' => $date,
        'count' => count($crumbs),
        'timeline' => $crumbs
    ]);
}

// -------------------------------------------------------------
// 3. EXPORT REPORTS TO CSV (Instant Download)
// -------------------------------------------------------------
if ($action === 'export_csv') {
    $reportType = $_GET['type'] ?? 'marketing'; // 'marketing' or 'sales'
    $period = $_GET['period'] ?? 'all';

    $dateFilter = "1=1";
    $today = date('Y-m-d');
    $weekAgo = date('Y-m-d H:i:s', strtotime('-7 days'));
    $monthAgo = date('Y-m-d H:i:s', strtotime('-30 days'));

    if ($period === 'today') {
        $dateFilter = "DATE(created_at) = '$today'";
    } elseif ($period === 'week') {
        $dateFilter = "created_at >= '$weekAgo'";
    } elseif ($period === 'month') {
        $dateFilter = "created_at >= '$monthAgo'";
    }

    $filename = "LaserTag_{$reportType}_report_" . date('Y-m-d') . ".csv";
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $output = fopen('php://output', 'w');
    // Add UTF-8 BOM so Excel opens it properly with characters
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

    if ($reportType === 'marketing') {
        fputcsv($output, ['ID', 'Marketer', 'Business Name', 'Category', 'County', 'Sub-County', 'Area/Ward', 'Phone', 'Poster Placed', 'Poster Count', 'Commission Rate (KES)', 'Total Leads', 'Completed Sales', 'Date Pinned']);
        $stmt = $pdo->query("
            SELECT p.id, u.name as marketer_name, p.business_name, p.category, p.county, p.sub_county, p.area_ward, p.phone,
                   CASE WHEN p.poster_issued = 1 THEN 'Yes' ELSE 'No' END as poster_status,
                   p.poster_count, p.commission_agreed, p.leads_count, p.sales_count, p.created_at
            FROM pinned_locations p
            LEFT JOIN users u ON p.marketer_id = u.id
            WHERE $dateFilter
            ORDER BY p.id DESC
        ");
        while ($row = $stmt->fetch()) {
            fputcsv($output, array_values($row));
        }
    } else {
        fputcsv($output, ['Booking Ref', 'Marketer', 'Customer Name', 'Phone', 'Vehicle Reg', 'Make/Model', 'Referred By Partner', 'Total Amount', 'Paid Amount', 'Balance', 'Payment Status', 'Payment Method', 'Order Status', 'Date Created']);
        $stmt = $pdo->query("
            SELECT s.booking_ref, u.name as marketer_name, s.customer_name, s.customer_phone, s.vehicle_reg, s.vehicle_make_model,
                   COALESCE(p.business_name, 'Direct Client') as partner_name,
                   s.total_amount, s.paid_amount, s.balance_amount, s.payment_status, s.payment_method, s.order_status, s.created_at
            FROM sales_bookings s
            LEFT JOIN users u ON s.marketer_id = u.id
            LEFT JOIN pinned_locations p ON s.referral_partner_id = p.id
            WHERE $dateFilter
            ORDER BY s.id DESC
        ");
        while ($row = $stmt->fetch()) {
            fputcsv($output, array_values($row));
        }
    }

    fclose($output);
    exit;
}

sendJsonResponse(['success' => false, 'error' => 'Unknown action.'], 400);
