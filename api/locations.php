<?php
/**
 * Locations & Marketing Visits API
 * Handles GPS pinning, duplicate detection using Lat/Long + Phone Numbers,
 * multi-location handling in 100m hubs, photo uploads, and visit logging.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/email_alerts.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = Database::getConnection();
$action = $_GET['action'] ?? ($_POST['action'] ?? 'list');
$user = requireAuth();

// Haversine formula calculation for distance in meters
function calculateHaversineDistance($lat1, $lon1, $lat2, $lon2) {
    $earthRadius = 6371000; // in meters
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLon / 2) * sin($dLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return $earthRadius * $c;
}

// Normalize phone number to last 9 digits for robust matching across +254 / 07 / 01 formats
function normalizePhone($phone) {
    $digits = preg_replace('/[^0-9]/', '', $phone);
    if (strlen($digits) >= 9) {
        return substr($digits, -9);
    }
    return $digits;
}

// -------------------------------------------------------------
// GET COUNTIES, SUB-COUNTIES & PINNED AREAS HIERARCHY
// Merges reference counties with actually pinned counties/areas & counts
// -------------------------------------------------------------
if ($action === 'counties') {
    $stmt = $pdo->query("SELECT county_name, sub_county_name, ward_area FROM counties ORDER BY county_name, sub_county_name");
    $rows = $stmt->fetchAll();

    $hierarchy = [];
    foreach ($rows as $r) {
        $c = trim((string)$r['county_name']);
        $sc = trim((string)$r['sub_county_name']);
        $w = trim((string)$r['ward_area']);
        if ($c === '') continue;
        if (!isset($hierarchy[$c])) {
            $hierarchy[$c] = [];
        }
        if ($sc !== '' && !isset($hierarchy[$c][$sc])) {
            $hierarchy[$c][$sc] = [];
        }
        if ($sc !== '' && $w !== '' && !in_array($w, $hierarchy[$c][$sc])) {
            $hierarchy[$c][$sc][] = $w;
        }
    }

    // Merge real pinned counties, sub-counties & areas and compute pin counts
    $countyCounts = [];
    $pinnedAreas = [];
    $pinStmt = $pdo->query("
        SELECT TRIM(COALESCE(county, '')) AS county,
               TRIM(COALESCE(sub_county, '')) AS sub_county,
               TRIM(COALESCE(area_ward, '')) AS area_ward,
               COUNT(*) AS pin_count
        FROM pinned_locations
        WHERE COALESCE(status, 'contacted') != 'cancelled'
        GROUP BY LOWER(TRIM(COALESCE(county, ''))), LOWER(TRIM(COALESCE(sub_county, ''))), LOWER(TRIM(COALESCE(area_ward, '')))
        ORDER BY pin_count DESC, county ASC, area_ward ASC
    ");
    foreach ($pinStmt->fetchAll() as $pr) {
        $c = $pr['county'];
        $sc = $pr['sub_county'];
        $w = $pr['area_ward'];
        $cnt = (int)$pr['pin_count'];
        if ($c !== '') {
            $countyCounts[$c] = ($countyCounts[$c] ?? 0) + $cnt;
            if (!isset($hierarchy[$c])) {
                $hierarchy[$c] = [];
            }
            if ($sc !== '') {
                if (!isset($hierarchy[$c][$sc])) {
                    $hierarchy[$c][$sc] = [];
                }
                if ($w !== '' && !in_array($w, $hierarchy[$c][$sc])) {
                    $hierarchy[$c][$sc][] = $w;
                }
            }
        }
        if ($w !== '') {
            $pinnedAreas[] = [
                'county' => $c,
                'sub_county' => $sc,
                'area_ward' => $w,
                'pin_count' => $cnt
            ];
        }
    }

    ksort($hierarchy);

    sendJsonResponse([
        'success' => true,
        'counties' => $hierarchy,
        'county_counts' => $countyCounts,
        'pinned_areas' => $pinnedAreas
    ]);
}

// -------------------------------------------------------------
// CHECK DUPLICATE PROSPECTING USING LAT/LON + PHONE NUMBERS
// Handles 100m clusters with multiple distinct locations
// -------------------------------------------------------------
if ($action === 'check_duplicate') {
    $lat = floatval($_GET['lat'] ?? 0);
    $lon = floatval($_GET['lon'] ?? 0);
    $phone = trim($_GET['phone'] ?? '');
    $name = trim($_GET['name'] ?? '');
    $cleanPhone = normalizePhone($phone);

    $hardDuplicates = [];
    $nearbyNeighbors = []; // Distinct businesses within 100m range

    // 1. Fetch all pins to compare coordinates and phones
    $stmt = $pdo->query("
        SELECT p.*, u.name as marketer_name 
        FROM pinned_locations p 
        LEFT JOIN users u ON p.marketer_id = u.id
        WHERE COALESCE(p.status, 'contacted') != 'cancelled'
    ");
    $allPins = $stmt->fetchAll();

    foreach ($allPins as $pin) {
        $pinPhoneClean = normalizePhone($pin['phone']);
        $dist = ($lat != 0 && $lon != 0) ? calculateHaversineDistance($lat, $lon, floatval($pin['latitude']), floatval($pin['longitude'])) : 999999;
        
        $isPhoneMatch = (!empty($cleanPhone) && !empty($pinPhoneClean) && $cleanPhone === $pinPhoneClean);
        $isWithin100m = ($dist <= 100);
        $isNameMatch = (!empty($name) && strlen($name) >= 3 && (stripos($pin['business_name'], $name) !== false || stripos($name, $pin['business_name']) !== false));

        // Case A: Exact or matching phone number anywhere
        if ($isPhoneMatch) {
            $hardDuplicates[] = [
                'type' => 'phone_match',
                'reason' => 'Phone number (' . $pin['phone'] . ') is already registered for "' . $pin['business_name'] . '" by ' . ($pin['marketer_name'] ?? 'Staff') . ' on ' . substr($pin['created_at'], 0, 10),
                'distance_meters' => round($dist),
                'location' => $pin
            ];
            continue;
        }

        // Case B: Within 100m range AND (name matches OR phone matches)
        if ($isWithin100m && $isNameMatch) {
            $hardDuplicates[] = [
                'type' => 'proximity_and_name_match',
                'reason' => 'Similar business name "' . $pin['business_name'] . '" already pinned ' . round($dist) . 'm away by ' . ($pin['marketer_name'] ?? 'Staff'),
                'distance_meters' => round($dist),
                'location' => $pin
            ];
            continue;
        }

        // Case C: Multiple distinct locations within 100m range (different phone & different name)
        // This is a legitimate neighbor business!
        if ($isWithin100m) {
            $nearbyNeighbors[] = [
                'id' => $pin['id'],
                'business_name' => $pin['business_name'],
                'category' => $pin['category'],
                'phone' => $pin['phone'],
                'distance_meters' => round($dist),
                'marketer_name' => $pin['marketer_name'] ?? 'Staff'
            ];
        }
    }

    sendJsonResponse([
        'success' => true,
        'has_duplicate' => count($hardDuplicates) > 0,
        'hard_duplicates' => $hardDuplicates,
        'nearby_neighbors_count' => count($nearbyNeighbors),
        'nearby_neighbors' => $nearbyNeighbors
    ]);
}

// -------------------------------------------------------------
// LIST LOCATIONS / PARTNERS
// -------------------------------------------------------------
if ($action === 'list') {
    $county = trim((string)($_GET['county'] ?? ''));
    $subCounty = trim((string)($_GET['sub_county'] ?? ''));
    $area = trim((string)($_GET['area'] ?? ($_GET['area_ward'] ?? '')));
    $category = trim((string)($_GET['category'] ?? ''));
    $marketerId = intval($_GET['marketer_id'] ?? 0);
    $search = trim((string)($_GET['search'] ?? ''));
    $period = $_GET['period'] ?? 'all'; // 'today', 'week', 'month', 'all'

    $sql = "
        SELECT p.*, u.name as marketer_name, u.phone as marketer_phone,
               (SELECT COUNT(*) FROM sales_bookings s WHERE s.referral_partner_id = p.id) as real_leads_count,
               (SELECT COUNT(*) FROM sales_bookings s WHERE s.referral_partner_id = p.id AND s.order_status = 'completed') as real_sales_count,
               (SELECT COALESCE(SUM(s.commission_amount), 0) FROM sales_bookings s WHERE s.referral_partner_id = p.id) as total_commissions_earned
        FROM pinned_locations p 
        LEFT JOIN users u ON p.marketer_id = u.id
        WHERE 1=1
    ";
    $params = [];

    // Filter by marketer if user is a marketer (or specified in manager view)
    if ($user && isMarketerRole($user) && empty($_GET['all_marketers'])) {
        $sql .= " AND p.marketer_id = ?";
        $params[] = $user['id'];
    } elseif ($marketerId > 0) {
        $sql .= " AND p.marketer_id = ?";
        $params[] = $marketerId;
    }

    if (empty($_GET['include_cancelled'])) {
        $sql .= " AND COALESCE(p.status, 'contacted') != 'cancelled'";
    }

    // Territory area restriction for non-managers with assigned_areas configured
    $userAssignedAreas = ($user && !isManagerRole($user)) ? parseAssignedAreas($user['assigned_areas'] ?? []) : [];
    if (!empty($userAssignedAreas)) {
        $areaPlaceholders = implode(',', array_fill(0, count($userAssignedAreas), 'LOWER(TRIM(?))'));
        $sql .= " AND (p.marketer_id = ? OR LOWER(TRIM(COALESCE(p.county, ''))) IN ($areaPlaceholders) OR LOWER(TRIM(COALESCE(p.sub_county, ''))) IN ($areaPlaceholders) OR LOWER(TRIM(COALESCE(p.area_ward, ''))) IN ($areaPlaceholders))";
        $params[] = (int)$user['id'];
        foreach ($userAssignedAreas as $aa) $params[] = $aa;
        foreach ($userAssignedAreas as $aa) $params[] = $aa;
        foreach ($userAssignedAreas as $aa) $params[] = $aa;
    }

    if ($county !== '') {
        $sql .= " AND LOWER(TRIM(COALESCE(p.county, ''))) = LOWER(TRIM(?))";
        $params[] = $county;
    }
    if ($subCounty !== '') {
        $sql .= " AND LOWER(TRIM(COALESCE(p.sub_county, ''))) = LOWER(TRIM(?))";
        $params[] = $subCounty;
    }
    if ($area !== '') {
        $sql .= " AND LOWER(TRIM(COALESCE(p.area_ward, ''))) = LOWER(TRIM(?))";
        $params[] = $area;
    }
    if ($category !== '') {
        $sql .= " AND p.category = ?";
        $params[] = $category;
    }
    if ($search !== '') {
        $sql .= " AND (p.business_name LIKE ? OR p.contact_person LIKE ? OR p.phone LIKE ? OR p.area_ward LIKE ? OR p.sub_county LIKE ? OR p.county LIKE ?)";
        $term = "%$search%";
        array_push($params, $term, $term, $term, $term, $term, $term);
    }

    if ($period === 'today') {
        $today = date('Y-m-d');
        $sql .= " AND DATE(p.created_at) = '$today'";
    } elseif ($period === 'week') {
        $weekAgo = date('Y-m-d H:i:s', strtotime('-7 days'));
        $sql .= " AND p.created_at >= '$weekAgo'";
    } elseif ($period === 'month') {
        $monthAgo = date('Y-m-d H:i:s', strtotime('-30 days'));
        $sql .= " AND p.created_at >= '$monthAgo'";
    }

    $sql .= " ORDER BY p.id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $locations = $stmt->fetchAll();

    sendJsonResponse([
        'success' => true,
        'count' => count($locations),
        'locations' => $locations
    ]);
}

// -------------------------------------------------------------
// CREATE / PIN NEW LOCATION
// -------------------------------------------------------------
if ($action === 'create') {
    $authUser = requireAuth();
    if (!canAccessMarketing($authUser)) {
        sendJsonResponse([
            'success' => false,
            'error' => 'Access Restricted: Your account does not have Field Prospecting / Marketing access. Ask Admin to enable it or assign Marketer + Installer access.'
        ], 403);
    }

    $businessName = trim($_POST['business_name'] ?? '');
    $category = trim($_POST['category'] ?? 'car_wash');
    $county = trim($_POST['county'] ?? '');
    $subCounty = trim($_POST['sub_county'] ?? '');
    $areaWard = trim($_POST['area_ward'] ?? '');
    $specificAddress = trim($_POST['specific_address'] ?? '');
    $latitude = floatval($_POST['latitude'] ?? 0);
    $longitude = floatval($_POST['longitude'] ?? 0);
    $contactPerson = trim($_POST['contact_person'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $commission = floatval($_POST['commission_agreed'] ?? DEFAULT_COMMISSION_PER_CAR);
    $posterIssued = !empty($_POST['poster_issued']) ? 1 : 0;
    $posterCount = intval($_POST['poster_count'] ?? ($posterIssued ? 1 : 0));
    $notes = trim($_POST['notes'] ?? '');
    $allowDuplicateOverride = !empty($_POST['override_duplicate']);

    if (empty($businessName) || empty($phone) || empty($county)) {
        sendJsonResponse(['success' => false, 'error' => 'Business name, county, and phone number are required.'], 400);
    }

    if (!userCanAccessArea($authUser, $county, $subCounty, $areaWard)) {
        $allowedList = implode(', ', parseAssignedAreas($authUser['assigned_areas'] ?? []));
        sendJsonResponse(['success' => false, 'error' => "Area Access Restricted: Your account is assigned to ({$allowedList}). Ask Admin to grant access to {$county}" . ($areaWard ? " / {$areaWard}" : '') . "."], 403);
    }

    if ($latitude == 0 || $longitude == 0) {
        sendJsonResponse(['success' => false, 'error' => 'Live GPS coordinates are required. Please tap "Use My Live Location" button.'], 400);
    }

    $cleanPhone = normalizePhone($phone);

    // Check duplicate unless explicitly overridden with justification
    if (!$allowDuplicateOverride) {
        // 1. Phone number check across whole database
        if (!empty($cleanPhone)) {
            $pStmt = $pdo->prepare("
                SELECT p.*, u.name as marketer_name 
                FROM pinned_locations p 
                LEFT JOIN users u ON p.marketer_id = u.id 
                WHERE p.phone LIKE ?
            ");
            $pStmt->execute(['%' . $cleanPhone]);
            $phoneMatch = $pStmt->fetch();
            if ($phoneMatch) {
                sendJsonResponse([
                    'success' => false,
                    'is_duplicate' => true,
                    'duplicate_reason' => 'DUPLICATE PHONE: The phone number ' . $phone . ' is already registered to "' . $phoneMatch['business_name'] . '" by marketer ' . ($phoneMatch['marketer_name'] ?? 'Staff') . ' on ' . substr($phoneMatch['created_at'], 0, 10) . '.',
                    'existing_id' => $phoneMatch['id']
                ], 409);
            }
        }

        // 2. Proximity + Phone / Name check (within 100 meters)
        // If there are multiple locations within 100m, they are ALLOWED as long as phone and name are distinct!
        $stmt = $pdo->query("SELECT p.*, u.name as marketer_name FROM pinned_locations p LEFT JOIN users u ON p.marketer_id = u.id");
        $existing = $stmt->fetchAll();
        foreach ($existing as $e) {
            $dist = calculateHaversineDistance($latitude, $longitude, floatval($e['latitude']), floatval($e['longitude']));
            if ($dist <= 100) {
                $ePhoneClean = normalizePhone($e['phone']);
                $samePhone = (!empty($cleanPhone) && !empty($ePhoneClean) && $cleanPhone === $ePhoneClean);
                $sameName = (stripos($e['business_name'], $businessName) !== false || stripos($businessName, $e['business_name']) !== false);

                if ($samePhone || $sameName) {
                    sendJsonResponse([
                        'success' => false,
                        'is_duplicate' => true,
                        'duplicate_reason' => 'DUPLICATE ESTABLISHMENT: "' . $e['business_name'] . '" is already pinned ' . round($dist) . 'm away with phone ' . $e['phone'] . ' by ' . ($e['marketer_name'] ?? 'Staff') . '.',
                        'existing_id' => $e['id']
                    ], 409);
                }
            }
        }
    }

    // Handle Photo Upload (Storefront / Poster photo)
    $photoUrl = null;
    if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['photo'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];

        if (in_array($ext, $allowedExts)) {
            $filename = 'visit_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $targetPath = __DIR__ . '/../uploads/' . $filename;
            if (move_uploaded_file($file['tmp_name'], $targetPath)) {
                $photoUrl = 'uploads/' . $filename;
            }
        }
    }

    // Insert into pinned_locations
    $stmt = $pdo->prepare("
        INSERT INTO pinned_locations 
        (marketer_id, business_name, category, county, sub_county, area_ward, specific_address, latitude, longitude, contact_person, phone, email, commission_agreed, poster_issued, poster_count, photo_url, notes, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $authUser['id'],
        $businessName,
        $category,
        $county,
        $subCounty,
        $areaWard,
        $specificAddress,
        $latitude,
        $longitude,
        $contactPerson,
        $phone,
        $email,
        $commission,
        $posterIssued,
        $posterCount,
        $photoUrl,
        $notes,
        'partner_agreed'
    ]);

    $newLocationId = (int)$pdo->lastInsertId();

    // Auto-record Referrer in the referrers directory linked to this Area & Location
    try {
        $refName = $contactPerson !== '' ? $contactPerson : $businessName;
        $refStmt = $pdo->prepare("
            INSERT INTO referrers (marketer_id, location_id, county, sub_county, area_name, business_name, referrer_name, mpesa_number, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $refStmt->execute([
            $authUser['id'], $newLocationId, $county, $subCounty, $areaWard, $businessName, $refName, $phone, $notes
        ]);
    } catch (\Exception $e) {}

    // Log to Marketer Movement Timeline
    $timelineStmt = $pdo->prepare("
        INSERT INTO marketer_timeline (marketer_id, latitude, longitude, activity_type, location_label)
        VALUES (?, ?, ?, 'pinned_visit', ?)
    ");
    $timelineStmt->execute([
        $authUser['id'],
        $latitude,
        $longitude,
        $businessName . " (" . ucfirst(str_replace('_', ' ', $category)) . ")"
    ]);

    // Send Email Alert to Manager
    $locationData = [
        'id' => $newLocationId,
        'business_name' => $businessName,
        'category' => $category,
        'county' => $county,
        'sub_county' => $subCounty,
        'area_ward' => $areaWard,
        'contact_person' => $contactPerson,
        'phone' => $phone,
        'commission_agreed' => $commission,
        'poster_issued' => $posterIssued,
        'poster_count' => $posterCount,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'notes' => $notes
    ];
    EmailAlertService::alertNewLocationPinned($locationData, $authUser);

    sendJsonResponse([
        'success' => true,
        'message' => 'New target partner pinned and recorded successfully!',
        'location_id' => $newLocationId,
        'location' => $locationData
    ]);
}

// -------------------------------------------------------------
// GET SINGLE LOCATION DETAILS
// -------------------------------------------------------------
if ($action === 'get') {
    $id = intval($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT p.*, u.name as marketer_name, u.phone as marketer_phone
        FROM pinned_locations p
        LEFT JOIN users u ON p.marketer_id = u.id
        WHERE p.id = ?
    ");
    $stmt->execute([$id]);
    $loc = $stmt->fetch();

    if (!$loc) {
        sendJsonResponse(['success' => false, 'error' => 'Location not found.'], 404);
    }

    // Get referrals/bookings from this partner
    $bStmt = $pdo->prepare("
        SELECT id, booking_ref, customer_name, customer_phone, vehicle_reg, vehicle_make_model, total_amount, paid_amount, payment_status, order_status, created_at 
        FROM sales_bookings 
        WHERE referral_partner_id = ? 
        ORDER BY id DESC
    ");
    $bStmt->execute([$id]);
    $loc['referrals'] = $bStmt->fetchAll();

    sendJsonResponse(['success' => true, 'location' => $loc]);
}

// -------------------------------------------------------------
// REGISTER AREA & REFERRER (Referrers do NOT have app login)
// -------------------------------------------------------------
if ($action === 'register_referrer') {
    if (!canAccessMarketing($user)) {
        sendJsonResponse(['success' => false, 'error' => 'Access Restricted: Your account does not have Areas & Referrers access.'], 403);
    }

    $rawInput = file_get_contents('php://input');
    $jsonInput = !empty($rawInput) ? json_decode($rawInput, true) : [];
    $data = array_merge($_POST, is_array($jsonInput) ? $jsonInput : []);

    $county = trim($data['county'] ?? '');
    $subCounty = trim($data['sub_county'] ?? '');
    $areaName = trim($data['area_name'] ?? '');
    $businessName = trim($data['business_name'] ?? '');
    $referrerName = trim($data['referrer_name'] ?? '');
    $mpesaNumber = trim($data['mpesa_number'] ?? '');
    $locationId = !empty($data['location_id']) ? intval($data['location_id']) : null;
    $notes = trim($data['notes'] ?? '');

    if ($referrerName === '' || $areaName === '' || $county === '') {
        sendJsonResponse(['success' => false, 'error' => 'County, Area name, and Referrer name are required.'], 400);
    }
    if (!userCanAccessArea($user, $county, $subCounty, $areaName)) {
        $allowedList = implode(', ', parseAssignedAreas($user['assigned_areas'] ?? []));
        sendJsonResponse(['success' => false, 'error' => "Area Access Restricted: Your account is assigned to ({$allowedList}). Ask Admin to grant access to {$county} / {$areaName}."], 403);
    }
    $cleanMpesa = normalizePhone($mpesaNumber);
    if (strlen($cleanMpesa) < 9) {
        sendJsonResponse(['success' => false, 'error' => 'A valid Referrer M-Pesa number (e.g. 0712345678) is required.'], 400);
    }

    // Prevent duplicate M-Pesa referrer registration
    $dupStmt = $pdo->prepare("
        SELECT r.referrer_name, r.area_name, u.name AS marketer_name
        FROM referrers r LEFT JOIN users u ON r.marketer_id = u.id
        WHERE COALESCE(r.status, 'active') != 'cancelled'
          AND REPLACE(REPLACE(REPLACE(r.mpesa_number, ' ', ''), '+', ''), '-', '') LIKE ?
        LIMIT 1
    ");
    $dupStmt->execute(['%' . $cleanMpesa]);
    $dup = $dupStmt->fetch();
    if ($dup) {
        sendJsonResponse([
            'success' => false,
            'error' => "M-Pesa number $mpesaNumber is already registered for referrer '{$dup['referrer_name']}' ({$dup['area_name']}) by " . ($dup['marketer_name'] ?? 'Staff') . '.'
        ], 409);
    }

    $ins = $pdo->prepare("
        INSERT INTO referrers (marketer_id, location_id, county, sub_county, area_name, business_name, referrer_name, mpesa_number, notes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $ins->execute([$user['id'], $locationId, $county, $subCounty, $areaName, $businessName, $referrerName, $mpesaNumber, $notes]);
    $newRefId = (int)$pdo->lastInsertId();

    // Send email notification for newly registered Referrer & Area
    EmailAlertService::alertNewReferrerRegistered([
        'id' => $newRefId,
        'referrer_name' => $referrerName,
        'mpesa_number' => $mpesaNumber,
        'business_name' => $businessName,
        'area_name' => $areaName,
        'sub_county' => $subCounty,
        'county' => $county
    ], $user);

    sendJsonResponse([
        'success' => true,
        'referrer_id' => $newRefId,
        'message' => "Area '$areaName' and Referrer '$referrerName' ($mpesaNumber) registered! Referrer earns KES 200 on services >= KES 3,000; you earn 10% on any service from this referrer or area."
    ]);
}

// -------------------------------------------------------------
// LIST RECORDED AREAS & REFERRERS (With Totals for Admin/Manager/Staff)
// -------------------------------------------------------------
if ($action === 'list_referrers') {
    $search = trim($_GET['search'] ?? '');
    $all = !empty($_GET['all']) || isManagerRole($user);

    $sql = "
        SELECT r.*,
               u.name AS marketer_name, u.phone AS marketer_phone,
               (SELECT COUNT(*) FROM sales_bookings s
                WHERE s.referrer_id = r.id
                   OR (r.location_id IS NOT NULL AND s.referral_partner_id = r.location_id)
                   OR REPLACE(REPLACE(REPLACE(COALESCE(s.referrer_mpesa,''), ' ', ''), '+', ''), '-', '') LIKE '%' || SUBSTR(REPLACE(REPLACE(REPLACE(r.mpesa_number,' ',''),'+',''),'-',''), -9)
               ) AS referrals_count,
               (SELECT COALESCE(SUM(s.commission_amount), 0) FROM sales_bookings s
                WHERE s.referrer_id = r.id
                   OR (r.location_id IS NOT NULL AND s.referral_partner_id = r.location_id)
                   OR REPLACE(REPLACE(REPLACE(COALESCE(s.referrer_mpesa,''), ' ', ''), '+', ''), '-', '') LIKE '%' || SUBSTR(REPLACE(REPLACE(REPLACE(r.mpesa_number,' ',''),'+',''),'-',''), -9)
               ) AS referrer_commission_total,
               (SELECT COALESCE(SUM(s.marketer_commission_amount), 0) FROM sales_bookings s
                WHERE s.referrer_id = r.id
                   OR (r.location_id IS NOT NULL AND s.referral_partner_id = r.location_id)
                   OR REPLACE(REPLACE(REPLACE(COALESCE(s.referrer_mpesa,''), ' ', ''), '+', ''), '-', '') LIKE '%' || SUBSTR(REPLACE(REPLACE(REPLACE(r.mpesa_number,' ',''),'+',''),'-',''), -9)
               ) AS marketer_commission_total
        FROM referrers r
        LEFT JOIN users u ON r.marketer_id = u.id
        WHERE 1=1
    ";
    $params = [];
    if (empty($_GET['include_cancelled'])) {
        $sql .= " AND COALESCE(r.status, 'active') != 'cancelled'";
    }
    if (!$all && isMarketerRole($user)) {
        $sql .= " AND r.marketer_id = ?";
        $params[] = $user['id'];
    }
    if ($search !== '') {
        $norm = normalizePhone($search);
        $sql .= " AND (r.referrer_name LIKE ? OR r.business_name LIKE ? OR r.area_name LIKE ? OR r.county LIKE ? OR r.mpesa_number LIKE ?" . ($norm !== '' ? " OR REPLACE(REPLACE(REPLACE(r.mpesa_number,' ',''),'+',''),'-','') LIKE ?" : "") . ")";
        $term = "%$search%";
        array_push($params, $term, $term, $term, $term, $term);
        if ($norm !== '') $params[] = '%' . $norm . '%';
    }
    $sql .= " ORDER BY r.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $referrers = $stmt->fetchAll();

    // Summary totals (distinct active areas & active referrers)
    $scopeWherePin = (!$all && isMarketerRole($user))
        ? ("WHERE COALESCE(status, 'contacted') != 'cancelled' AND marketer_id = " . (int)$user['id'])
        : "WHERE COALESCE(status, 'contacted') != 'cancelled'";
    $scopeWhereRef = (!$all && isMarketerRole($user))
        ? ("WHERE COALESCE(status, 'active') != 'cancelled' AND marketer_id = " . (int)$user['id'])
        : "WHERE COALESCE(status, 'active') != 'cancelled'";
    $areasCount = (int)$pdo->query("
        SELECT COUNT(*) FROM (
            SELECT LOWER(TRIM(COALESCE(county,''))) || '|' || LOWER(TRIM(COALESCE(sub_county,''))) || '|' || LOWER(TRIM(COALESCE(area_ward,''))) AS area_key FROM pinned_locations $scopeWherePin
            UNION
            SELECT LOWER(TRIM(COALESCE(county,''))) || '|' || LOWER(TRIM(COALESCE(sub_county,''))) || '|' || LOWER(TRIM(COALESCE(area_name,''))) AS area_key FROM referrers $scopeWhereRef
        ) WHERE area_key != '||'
    ")->fetchColumn();

    $refCommSql = (!$all && isMarketerRole($user))
        ? "SELECT COALESCE(SUM(commission_amount), 0) as ref_comm, COALESCE(SUM(marketer_commission_amount), 0) as mkt_comm FROM sales_bookings WHERE order_status != 'cancelled' AND attributed_marketer_id = " . (int)$user['id']
        : "SELECT COALESCE(SUM(commission_amount), 0) as ref_comm, COALESCE(SUM(marketer_commission_amount), 0) as mkt_comm FROM sales_bookings WHERE order_status != 'cancelled'";
    $commTotals = $pdo->query($refCommSql)->fetch() ?: [];

    $activeRefCount = count(array_filter($referrers, function ($r) {
        return ($r['status'] ?? 'active') !== 'cancelled';
    }));

    sendJsonResponse([
        'success' => true,
        'summary' => [
            'total_areas' => $areasCount,
            'total_referrers' => $activeRefCount,
            'total_referrer_commission' => (float)($commTotals['ref_comm'] ?? 0),
            'total_marketer_commission' => (float)($commTotals['mkt_comm'] ?? 0)
        ],
        'referrers' => $referrers
    ]);
}

// -------------------------------------------------------------
// EDIT PINNED LOCATION (With Full Audit Change Log)
// -------------------------------------------------------------
if ($action === 'update') {
    if (!canAccessMarketing($user)) {
        sendJsonResponse(['success' => false, 'error' => 'Access Restricted: Your account does not have permission to edit pinned locations.'], 403);
    }

    $rawInput = file_get_contents('php://input');
    $jsonInput = !empty($rawInput) ? json_decode($rawInput, true) : [];
    $data = array_merge($_POST, is_array($jsonInput) ? $jsonInput : []);

    $id = intval($data['id'] ?? 0);
    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid location ID.'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM pinned_locations WHERE id = ?");
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        sendJsonResponse(['success' => false, 'error' => 'Pinned location not found.'], 404);
    }

    if (!isManagerRole($user) && (int)$existing['marketer_id'] !== (int)$user['id']) {
        sendJsonResponse(['success' => false, 'error' => 'Only Managers, Admin, or the marketer who pinned this location can edit it.'], 403);
    }

    $newVals = [
        'business_name' => trim($data['business_name'] ?? $existing['business_name']),
        'category' => trim($data['category'] ?? $existing['category']),
        'county' => trim($data['county'] ?? $existing['county']),
        'sub_county' => trim($data['sub_county'] ?? $existing['sub_county']),
        'area_ward' => trim($data['area_ward'] ?? $existing['area_ward']),
        'specific_address' => trim($data['specific_address'] ?? ($existing['specific_address'] ?? '')),
        'contact_person' => trim($data['contact_person'] ?? ($existing['contact_person'] ?? '')),
        'phone' => trim($data['phone'] ?? $existing['phone']),
        'poster_issued' => isset($data['poster_issued']) ? (int)!empty($data['poster_issued']) : (int)$existing['poster_issued'],
        'poster_count' => isset($data['poster_count']) ? intval($data['poster_count']) : (int)$existing['poster_count'],
        'notes' => trim($data['notes'] ?? ($existing['notes'] ?? ''))
    ];
    $reason = trim($data['edit_reason'] ?? '');

    if ($newVals['business_name'] === '' || $newVals['phone'] === '' || $newVals['county'] === '') {
        sendJsonResponse(['success' => false, 'error' => 'Business name, county, and referrer M-Pesa phone are required.'], 400);
    }

    $diffs = Database::logChange('location', $id, $newVals['business_name'], 'edit_location', $user, $existing, $newVals, $reason);

    $upd = $pdo->prepare("
        UPDATE pinned_locations
        SET business_name = ?, category = ?, county = ?, sub_county = ?, area_ward = ?, specific_address = ?,
            contact_person = ?, phone = ?, poster_issued = ?, poster_count = ?, notes = ?
        WHERE id = ?
    ");
    $upd->execute([
        $newVals['business_name'], $newVals['category'], $newVals['county'], $newVals['sub_county'],
        $newVals['area_ward'], $newVals['specific_address'], $newVals['contact_person'], $newVals['phone'],
        $newVals['poster_issued'], $newVals['poster_count'], $newVals['notes'], $id
    ]);

    // Keep linked referrer record synchronized
    try {
        $refName = $newVals['contact_person'] !== '' ? $newVals['contact_person'] : $newVals['business_name'];
        $pdo->prepare("
            UPDATE referrers
            SET county = ?, sub_county = ?, area_name = ?, business_name = ?, referrer_name = ?, mpesa_number = ?, notes = ?
            WHERE location_id = ?
        ")->execute([
            $newVals['county'], $newVals['sub_county'], $newVals['area_ward'], $newVals['business_name'],
            $refName, $newVals['phone'], $newVals['notes'], $id
        ]);
    } catch (\Exception $e) {}

    sendJsonResponse([
        'success' => true,
        'message' => count($diffs) > 0
            ? 'Pinned location updated and ' . count($diffs) . ' change(s) logged.'
            : 'No changes detected.',
        'changes_count' => count($diffs),
        'changes' => $diffs
    ]);
}

// -------------------------------------------------------------
// CANCEL / RESTORE PINNED LOCATION ENTRY (With Full Audit Log)
// -------------------------------------------------------------
if ($action === 'cancel_location' || $action === 'restore_location') {
    if (!canAccessMarketing($user)) {
        sendJsonResponse(['success' => false, 'error' => 'Access Denied: You do not have permission to cancel or restore location entries.'], 403);
    }

    $rawInput = file_get_contents('php://input');
    $jsonInput = !empty($rawInput) ? json_decode($rawInput, true) : [];
    $data = array_merge($_POST, is_array($jsonInput) ? $jsonInput : []);

    $id = intval($data['id'] ?? 0);
    $reason = trim((string)($data['reason'] ?? ''));
    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid location ID.'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM pinned_locations WHERE id = ?");
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        sendJsonResponse(['success' => false, 'error' => 'Pinned location not found.'], 404);
    }
    if (!isManagerRole($user) && (int)$existing['marketer_id'] !== (int)$user['id']) {
        sendJsonResponse(['success' => false, 'error' => 'Only Manager, Admin, or the marketer who pinned this location can cancel/restore it.'], 403);
    }

    $isCancel = ($action === 'cancel_location');
    $newStatus = $isCancel ? 'cancelled' : 'contacted';

    $pdo->prepare("UPDATE pinned_locations SET status = ? WHERE id = ?")->execute([$newStatus, $id]);

    // Sync linked referrer entry status as well
    try {
        $pdo->prepare("UPDATE referrers SET status = ?, cancelled_at = ?, cancel_reason = ? WHERE location_id = ?")
            ->execute([$isCancel ? 'cancelled' : 'active', $isCancel ? date('Y-m-d H:i:s') : null, $isCancel ? $reason : null, $id]);
    } catch (\Exception $e) {}

    Database::logChange(
        'location',
        $id,
        $existing['business_name'],
        $action,
        $user,
        ['status' => $existing['status'] ?? 'contacted'],
        ['status' => $newStatus],
        $reason !== '' ? $reason : ($isCancel ? 'Pinned location cancelled' : 'Pinned location restored')
    );

    sendJsonResponse([
        'success' => true,
        'message' => $isCancel
            ? "Location entry '{$existing['business_name']}' has been CANCELLED and removed from the active map."
            : "Location entry '{$existing['business_name']}' has been RESTORED to active."
    ]);
}

// -------------------------------------------------------------
// CANCEL / RESTORE REFERRER ENTRY (With Full Audit Log)
// -------------------------------------------------------------
if ($action === 'cancel_referrer' || $action === 'restore_referrer') {
    if (!canAccessMarketing($user)) {
        sendJsonResponse(['success' => false, 'error' => 'Access Denied: You do not have permission to cancel or restore referrer entries.'], 403);
    }

    $rawInput = file_get_contents('php://input');
    $jsonInput = !empty($rawInput) ? json_decode($rawInput, true) : [];
    $data = array_merge($_POST, is_array($jsonInput) ? $jsonInput : []);

    $id = intval($data['id'] ?? 0);
    $reason = trim((string)($data['reason'] ?? ''));
    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid referrer ID.'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM referrers WHERE id = ?");
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        sendJsonResponse(['success' => false, 'error' => 'Referrer entry not found.'], 404);
    }
    if (!isManagerRole($user) && (int)$existing['marketer_id'] !== (int)$user['id']) {
        sendJsonResponse(['success' => false, 'error' => 'Only Manager, Admin, or the marketer who registered this referrer can cancel/restore it.'], 403);
    }

    $isCancel = ($action === 'cancel_referrer');
    $newStatus = $isCancel ? 'cancelled' : 'active';

    $pdo->prepare("UPDATE referrers SET status = ?, cancelled_at = ?, cancel_reason = ? WHERE id = ?")
        ->execute([$newStatus, $isCancel ? date('Y-m-d H:i:s') : null, $isCancel ? $reason : null, $id]);

    Database::logChange(
        'referrer',
        $id,
        $existing['referrer_name'] . ' (' . $existing['mpesa_number'] . ')',
        $action,
        $user,
        ['status' => $existing['status'] ?? 'active'],
        ['status' => $newStatus],
        $reason !== '' ? $reason : ($isCancel ? 'Referrer entry cancelled' : 'Referrer entry restored')
    );

    sendJsonResponse([
        'success' => true,
        'message' => $isCancel
            ? "Referrer entry '{$existing['referrer_name']}' has been CANCELLED."
            : "Referrer entry '{$existing['referrer_name']}' has been RESTORED."
    ]);
}

sendJsonResponse(['success' => false, 'error' => 'Unknown action.'], 400);
