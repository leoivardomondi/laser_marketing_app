<?php
/**
 * Sales, Bookings & Thermal Receipt API (Production)
 * - Bookings require a pasted M-Pesa confirmation message for M-Pesa payments
 * - Manager/Admin verifies authenticity and approves before a receipt is issued
 * - Installers upload a photo of the vehicle being tagged before completion
 * - Referrer M-Pesa numbers are searchable for commission payouts
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/email_alerts.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = Database::getConnection();
$action = $_GET['action'] ?? ($_POST['action'] ?? 'list');
$user = requireAuth();

// Read JSON input if sent via fetch POST
$rawInput = file_get_contents('php://input');
$jsonInput = !empty($rawInput) ? json_decode($rawInput, true) : [];
$requestData = array_merge($_POST, is_array($jsonInput) ? $jsonInput : []);

$priceExterior = floatval(Database::getSetting('pricing_exterior_only', 3000));
$priceTyres = floatval(Database::getSetting('pricing_tyres_addon', 1000));
$priceMirrors = floatval(Database::getSetting('pricing_mirrors_only', 1500));

$PARTS_CATALOG = [
    'full_exterior_package' => ['name' => 'FULL VEHICLE SECURITY MARKING (Exterior Only - Without Tyres)', 'price' => $priceExterior],
    'tyres_marking' => ['name' => 'Tyres Laser Marking / Serialization (Set of 4)', 'price' => $priceTyres],
    'side_mirrors' => ['name' => 'Side Mirrors (Left & Right Glasses)', 'price' => $priceMirrors],
    'windscreen' => ['name' => 'Front Windscreen Security Etch', 'price' => 800],
    'rear_glass' => ['name' => 'Rear Glass Screen', 'price' => 800],
    'quarter_windows' => ['name' => 'Quarter & Vent Windows (Set of 4)', 'price' => 1000],
    'headlights' => ['name' => 'Headlights (Left & Right Lens)', 'price' => 800],
    'tail_lights' => ['name' => 'Tail Lights & Indicators (Set)', 'price' => 800],
    'catalytic_converter' => ['name' => 'Catalytic Converter High-Heat Deep Etch', 'price' => 1500],
    'rims_wheels' => ['name' => 'Wheel Rims / Center Caps (Set of 4)', 'price' => 1000],
    'chassis_engine_plate' => ['name' => 'Engine Bay / Radiator Plate Mark', 'price' => 1000]
];

function salesNormalizePhone($phone) {
    $digits = preg_replace('/[^0-9]/', '', (string)$phone);
    return strlen($digits) >= 9 ? substr($digits, -9) : $digits;
}

/**
 * A booking starts as an editable QUOTATION.
 * Once payment is paid/approved OR the installer marks the job completed,
 * it permanently becomes a LOCKED SALES ORDER.
 */
function isBookingLockedSalesOrder(array $b): bool {
    $ordStatus = strtolower(trim((string)($b['order_status'] ?? '')));
    if ($ordStatus === 'cancelled') return false;
    $appStatus = strtolower(trim((string)($b['payment_approval_status'] ?? '')));
    $payStatus = strtolower(trim((string)($b['payment_status'] ?? '')));
    return ($appStatus === 'approved' || $payStatus === 'paid' || $ordStatus === 'completed');
}

function getBookingDocumentMeta(array $b): array {
    $appStatus = strtolower(trim((string)($b['payment_approval_status'] ?? '')));
    $payStatus = strtolower(trim((string)($b['payment_status'] ?? '')));
    $ordStatus = strtolower(trim((string)($b['order_status'] ?? '')));

    if ($ordStatus === 'cancelled') {
        return [
            'document_type' => 'cancelled',
            'is_locked_sales_order' => false,
            'is_cancelled' => true,
            'document_label' => 'CANCELLED',
            'lock_trigger' => 'Cancelled'
        ];
    }

    $isPaid = ($appStatus === 'approved' || $payStatus === 'paid');
    $isDone = ($ordStatus === 'completed');
    $isLocked = ($isPaid || $isDone);

    $trigger = '';
    if ($isPaid && $isDone) {
        $trigger = 'Paid & Completed';
    } elseif ($isPaid) {
        $trigger = 'Paid & Approved';
    } elseif ($isDone) {
        $trigger = 'Completed by Installer';
    }

    return [
        'document_type' => $isLocked ? 'sales_order' : 'quotation',
        'is_locked_sales_order' => $isLocked,
        'is_cancelled' => false,
        'document_label' => $isLocked ? 'SALES ORDER' : 'QUOTATION',
        'lock_trigger' => $trigger
    ];
}

/**
 * Normalize structured service items (supports adding catalog or custom services,
 * editing name/qty/unit_price, removing items, and backwards-compatible fallback from parts_tagged).
 */
function normalizeServiceItems($rawItems, array $partsTagged, array $partsCatalog, float $fallbackTotal = 0.0): array {
    if (is_string($rawItems) && trim($rawItems) !== '') {
        $decoded = json_decode($rawItems, true);
        if (is_array($decoded)) $rawItems = $decoded;
    }

    $items = [];
    if (is_array($rawItems) && count($rawItems) > 0) {
        foreach ($rawItems as $it) {
            if (!is_array($it)) continue;
            $name = trim((string)($it['name'] ?? ''));
            if ($name === '') continue;
            $qty = max(1, intval($it['qty'] ?? 1));
            $unitPrice = max(0.0, round(floatval($it['unit_price'] ?? 0), 2));
            $key = trim((string)($it['key'] ?? 'custom'));
            if ($key === '') $key = 'custom';
            $items[] = [
                'key' => $key,
                'name' => $name,
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'line_total' => round($qty * $unitPrice, 2)
            ];
        }
    }

    if (empty($items) && !empty($partsTagged)) {
        $catalogByName = [];
        foreach ($partsCatalog as $k => $c) {
            $catalogByName[strtolower(trim((string)$c['name']))] = ['key' => $k, 'name' => $c['name'], 'price' => (float)$c['price']];
        }
        foreach ($partsTagged as $label) {
            $lbl = trim((string)$label);
            if ($lbl === '') continue;
            $qty = 1;
            $cleanLbl = $lbl;
            if (preg_match('/^(.+?)\s*\(x(\d+)\)$/i', $lbl, $m)) {
                $cleanLbl = trim($m[1]);
                $qty = max(1, intval($m[2]));
            }
            $lookup = strtolower($cleanLbl);
            if (isset($partsCatalog[$cleanLbl])) {
                $cat = $partsCatalog[$cleanLbl];
                $price = (float)$cat['price'];
                $items[] = ['key' => $cleanLbl, 'name' => $cat['name'], 'qty' => $qty, 'unit_price' => $price, 'line_total' => round($qty * $price, 2)];
            } elseif (isset($catalogByName[$lookup])) {
                $cat = $catalogByName[$lookup];
                $price = (float)$cat['price'];
                $items[] = ['key' => $cat['key'], 'name' => $cat['name'], 'qty' => $qty, 'unit_price' => $price, 'line_total' => round($qty * $price, 2)];
            } else {
                $items[] = ['key' => 'custom', 'name' => $cleanLbl, 'qty' => $qty, 'unit_price' => 0.0, 'line_total' => 0.0];
            }
        }
        $sum = array_sum(array_column($items, 'line_total'));
        if ($sum <= 0 && $fallbackTotal > 0 && count($items) > 0) {
            $items[0]['unit_price'] = round($fallbackTotal / max(1, $items[0]['qty']), 2);
            $items[0]['line_total'] = round($fallbackTotal, 2);
        }
    }

    return $items;
}

function formatPartsTaggedFromItems(array $items): array {
    $out = [];
    foreach ($items as $it) {
        $q = max(1, intval($it['qty'] ?? 1));
        $out[] = $q > 1 ? ($it['name'] . ' (x' . $q . ')') : $it['name'];
    }
    return $out;
}

function summarizeServiceItemsForLog(array $items): string {
    $parts = [];
    foreach ($items as $it) {
        $q = max(1, intval($it['qty'] ?? 1));
        $p = number_format((float)($it['line_total'] ?? 0), 0);
        $parts[] = $it['name'] . ($q > 1 ? " x{$q}" : '') . " (KES {$p})";
    }
    return implode('; ', $parts);
}

function enrichBookingRow(array &$b, array $partsCatalog): void {
    $partsList = json_decode($b['parts_tagged'] ?? '[]', true) ?: [];
    $items = normalizeServiceItems($b['service_items'] ?? null, $partsList, $partsCatalog, (float)($b['total_amount'] ?? 0));
    $docMeta = getBookingDocumentMeta($b);
    $b['parts_tagged_list'] = !empty($partsList) ? $partsList : formatPartsTaggedFromItems($items);
    $b['service_items_list'] = $items;
    $b['document_type'] = $docMeta['document_type'];
    $b['is_locked_sales_order'] = $docMeta['is_locked_sales_order'];
    $b['is_cancelled'] = !empty($docMeta['is_cancelled']);
    $b['document_label'] = $docMeta['document_label'];
    $b['lock_trigger'] = $docMeta['lock_trigger'];
}

/**
 * Heuristic authenticity analysis of a pasted M-Pesa confirmation SMS.
 * Returns code, amount, score label, and list of checks for the approving manager.
 */
function analyzeMpesaMessage(string $msg, float $expectedAmount, PDO $pdo, int $excludeBookingId = 0, string $payeeName = '', string $payeePhone = ''): array {
    $checks = [];
    $points = 0;
    $text = trim($msg);

    // 1. Transaction code (10 uppercase alphanumerics at start, e.g. UB48KLM92Q)
    $code = null;
    if (preg_match('/\b([A-Z0-9]{10})\b\s+Confirmed/i', $text, $m)) {
        $code = strtoupper($m[1]);
        $points += 2;
        $checks[] = ['ok' => true, 'label' => "Transaction code found: $code"];
    } elseif (preg_match('/\b([A-Z]{2}[A-Z0-9]{8})\b/', $text, $m)) {
        $code = strtoupper($m[1]);
        $points += 1;
        $checks[] = ['ok' => true, 'label' => "Possible transaction code: $code (not followed by 'Confirmed')"];
    } else {
        $checks[] = ['ok' => false, 'label' => 'No valid 10-character M-Pesa transaction code found'];
    }

    // 2. "Confirmed" keyword
    if (stripos($text, 'confirmed') !== false) {
        $points += 1;
        $checks[] = ['ok' => true, 'label' => "Contains 'Confirmed'"];
    } else {
        $checks[] = ['ok' => false, 'label' => "Missing 'Confirmed' keyword"];
    }

    // 3. Amount
    $amount = null;
    if (preg_match('/Ksh\s?([0-9,]+(?:\.[0-9]{1,2})?)/i', $text, $m)) {
        $amount = floatval(str_replace(',', '', $m[1]));
        if ($expectedAmount > 0 && abs($amount - $expectedAmount) < 0.01) {
            $points += 2;
            $checks[] = ['ok' => true, 'label' => 'Amount KES ' . number_format($amount, 2) . ' matches amount paid'];
        } else {
            $checks[] = ['ok' => false, 'label' => 'Amount in message KES ' . number_format($amount, 2) . ' does not match amount paid KES ' . number_format($expectedAmount, 2)];
        }
    } else {
        $checks[] = ['ok' => false, 'label' => 'No Ksh amount found in message'];
    }

    // 4. Date / time
    if (preg_match('/\d{1,2}\/\d{1,2}\/\d{2,4}/', $text) && preg_match('/\d{1,2}:\d{2}\s?(AM|PM)?/i', $text)) {
        $points += 1;
        $checks[] = ['ok' => true, 'label' => 'Contains transaction date and time'];
    } else {
        $checks[] = ['ok' => false, 'label' => 'Missing transaction date/time'];
    }

    // 5. Incoming Pochi / M-Pesa sender wording ("received ... from <sender>")
    $hasReceivedFrom = (bool)preg_match('/received\s+.*?\bfrom\s+(.+?)(?:\s+on\s+\d|\.\s|$)/i', $text, $senderMatch);
    if ($hasReceivedFrom) {
        $points += 1;
        $senderSnippet = trim($senderMatch[1]);
        $checks[] = ['ok' => true, 'label' => 'Incoming M-Pesa confirmation — sender: ' . $senderSnippet];
    } elseif (preg_match('/(received|from|sent to|paid to)/i', $text)) {
        $points += 1;
        $checks[] = ['ok' => true, 'label' => 'Contains M-Pesa transfer wording'];
    } else {
        $checks[] = ['ok' => false, 'label' => "Missing 'You have received ... from ...' sender wording"];
    }

    // 6. Verify sender in message against recorded Payee Name / Payee M-Pesa Number
    $cleanTextDigits = preg_replace('/[^0-9]/', '', $text);
    $payeeKey = salesNormalizePhone($payeePhone);
    $phoneMatched = ($payeeKey !== '' && strlen($payeeKey) >= 9 && strpos($cleanTextDigits, $payeeKey) !== false);

    $nameMatched = false;
    $nameTokens = array_filter(preg_split('/\s+/', trim($payeeName)), function ($w) { return strlen($w) >= 3; });
    foreach ($nameTokens as $tok) {
        if (stripos($text, $tok) !== false) {
            $nameMatched = true;
            break;
        }
    }

    if ($payeeName !== '' || $payeeKey !== '') {
        if ($phoneMatched && $nameMatched) {
            $points += 1;
            $checks[] = ['ok' => true, 'label' => "Sender matches payee name & number ($payeeName / $payeePhone)"];
        } elseif ($phoneMatched || $nameMatched) {
            $points += 1;
            $checks[] = ['ok' => true, 'label' => 'Sender matches recorded payee (' . ($phoneMatched ? $payeePhone : $payeeName) . ')'];
        } else {
            $checks[] = ['ok' => false, 'label' => "Sender in message does not match payee ($payeeName / $payeePhone) — verify sender carefully"];
        }
    } elseif ($hasReceivedFrom) {
        $points += 1;
        $checks[] = ['ok' => true, 'label' => 'Sender details present in confirmation message'];
    }

    // 7. Duplicate code (fraud check)
    $duplicate = false;
    if ($code) {
        $d = $pdo->prepare("SELECT booking_ref FROM sales_bookings WHERE mpesa_code = ? AND id != ? AND order_status != 'cancelled' LIMIT 1");
        $d->execute([$code, $excludeBookingId]);
        $dup = $d->fetch();
        if ($dup) {
            $duplicate = true;
            $checks[] = ['ok' => false, 'label' => "DUPLICATE: code already used on booking {$dup['booking_ref']}"];
        } else {
            $points += 1;
            $checks[] = ['ok' => true, 'label' => 'Transaction code not used on any other booking'];
        }
    }

    if ($duplicate) {
        $score = 'duplicate';
    } elseif ($points >= 7) {
        $score = 'looks_authentic';
    } elseif ($points >= 4) {
        $score = 'needs_review';
    } else {
        $score = 'suspicious';
    }

    return ['code' => $code, 'amount' => $amount, 'score' => $score, 'points' => $points, 'checks' => $checks, 'duplicate' => $duplicate];
}

if ($action === 'parts_catalog') {
    sendJsonResponse(['success' => true, 'catalog' => $PARTS_CATALOG]);
}

// -------------------------------------------------------------
// ANALYZE M-PESA MESSAGE (preview before submitting / approving)
// -------------------------------------------------------------
if ($action === 'analyze_mpesa') {
    $msg = (string)($requestData['message'] ?? '');
    $amt = floatval($requestData['amount'] ?? 0);
    $bid = intval($requestData['booking_id'] ?? 0);
    $pName = trim((string)($requestData['payee_name'] ?? ''));
    $pPhone = trim((string)($requestData['payee_phone'] ?? ''));
    sendJsonResponse(['success' => true, 'analysis' => analyzeMpesaMessage($msg, $amt, $pdo, $bid, $pName, $pPhone)]);
}

// -------------------------------------------------------------
// REFERRER COMMISSION & PERFORMANCE SUMMARY
// -------------------------------------------------------------
if ($action === 'referrals_summary') {
    $referrerId = (int)$user['id'];
    $phoneKey = salesNormalizePhone($user['phone'] ?? '');
    $phoneLike = $phoneKey !== '' ? '%' . $phoneKey : '__no_match__';

    $where = "(marketer_id = ? OR referrer_user_id = ? OR (referrer_mpesa IS NOT NULL AND referrer_mpesa LIKE ?))";
    $params = [$referrerId, $referrerId, $phoneLike];

    $stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total_referrals,
            SUM(CASE WHEN order_status = 'completed' THEN 1 ELSE 0 END) as completed_referrals,
            SUM(CASE WHEN order_status = 'completed' THEN commission_amount ELSE 0 END) as earned_commission,
            SUM(CASE WHEN order_status != 'completed' THEN commission_amount ELSE 0 END) as pending_commission,
            SUM(CASE WHEN commission_status = 'paid' THEN commission_amount ELSE 0 END) as paid_commission
        FROM sales_bookings WHERE $where
    ");
    $stmt->execute($params);
    $summary = $stmt->fetch() ?: [];

    $listStmt = $pdo->prepare("
        SELECT id, booking_ref, customer_name, customer_phone, vehicle_reg, vehicle_make_model,
               appointment_date, total_amount, commission_amount, commission_status, order_status,
               payment_approval_status, referrer_mpesa, created_at
        FROM sales_bookings WHERE $where
        ORDER BY id DESC LIMIT 50
    ");
    $listStmt->execute($params);

    sendJsonResponse([
        'success' => true,
        'summary' => [
            'total_referrals' => (int)($summary['total_referrals'] ?? 0),
            'completed_referrals' => (int)($summary['completed_referrals'] ?? 0),
            'earned_commission' => (float)($summary['earned_commission'] ?? 0),
            'pending_commission' => (float)($summary['pending_commission'] ?? 0),
            'paid_commission' => (float)($summary['paid_commission'] ?? 0)
        ],
        'referrals' => $listStmt->fetchAll() ?: []
    ]);
}

// -------------------------------------------------------------
// COMMISSION PAYOUT SEARCH BY M-PESA NUMBER (Manager / Admin)
// Shows who recorded the referrer/area, who keyed in the client,
// Referrer KES 200 (>=3k) & Marketer 10% commissions
// -------------------------------------------------------------
if ($action === 'commission_search') {
    if (!isManagerRole($user)) {
        sendJsonResponse(['success' => false, 'error' => 'Only Managers and Admin can search commission payouts.'], 403);
    }
    $q = trim($_GET['q'] ?? ($requestData['q'] ?? ''));
    $key = salesNormalizePhone($q);
    if (strlen($key) < 4) {
        sendJsonResponse(['success' => false, 'error' => 'Enter at least 4 digits of the M-Pesa number.'], 400);
    }
    $like = '%' . $key . '%';

    // Registered referrers in referrers directory
    $rStmt = $pdo->prepare("
        SELECT r.id, r.referrer_name, r.business_name, r.mpesa_number, r.county, r.sub_county, r.area_name,
               r.created_at, r.marketer_id, m.name AS recorded_by_marketer, m.phone AS recorded_by_phone
        FROM referrers r LEFT JOIN users m ON r.marketer_id = m.id
        WHERE REPLACE(REPLACE(REPLACE(r.mpesa_number, ' ', ''), '+', ''), '-', '') LIKE ?
    ");
    $rStmt->execute([$like]);
    $referrers = $rStmt->fetchAll();

    // Partner locations (areas/referrers) pinned by marketers with this M-Pesa number
    $pStmt = $pdo->prepare("
        SELECT p.id, p.business_name, p.category, p.contact_person, p.phone, p.county, p.sub_county, p.area_ward,
               p.commission_agreed, p.created_at, p.marketer_id, m.name AS pinned_by_marketer, m.phone AS pinned_by_phone
        FROM pinned_locations p LEFT JOIN users m ON p.marketer_id = m.id
        WHERE REPLACE(REPLACE(REPLACE(p.phone, ' ', ''), '+', ''), '-', '') LIKE ?
    ");
    $pStmt->execute([$like]);
    $partners = $pStmt->fetchAll();

    // Bookings credited to this referrer M-Pesa (direct entry, referrer table, or partner phone)
    $bStmt = $pdo->prepare("
        SELECT s.id, s.booking_ref, s.customer_name, s.customer_phone, s.vehicle_reg, s.total_amount, s.discount_amount,
               s.commission_amount, s.commission_status,
               COALESCE(s.marketer_commission_amount, 0) AS marketer_commission_amount,
               COALESCE(s.marketer_commission_status, 'pending') AS marketer_commission_status,
               s.order_status, s.payment_approval_status, s.referrer_mpesa, s.service_area, s.created_at,
               mk.name AS client_keyed_by, mk.phone AS client_keyed_by_phone,
               p.business_name AS partner_name,
               COALESCE(am.name, rm.name, pm.name) AS referrer_keyed_by,
               COALESCE(r.referrer_name, p.contact_person, p.business_name) AS referrer_name
        FROM sales_bookings s
        LEFT JOIN users mk ON s.marketer_id = mk.id
        LEFT JOIN users am ON s.attributed_marketer_id = am.id
        LEFT JOIN referrers r ON s.referrer_id = r.id
        LEFT JOIN users rm ON r.marketer_id = rm.id
        LEFT JOIN pinned_locations p ON s.referral_partner_id = p.id
        LEFT JOIN users pm ON p.marketer_id = pm.id
        WHERE REPLACE(REPLACE(REPLACE(COALESCE(s.referrer_mpesa, ''), ' ', ''), '+', ''), '-', '') LIKE ?
           OR REPLACE(REPLACE(REPLACE(COALESCE(p.phone, ''), ' ', ''), '+', ''), '-', '') LIKE ?
           OR REPLACE(REPLACE(REPLACE(COALESCE(r.mpesa_number, ''), ' ', ''), '+', ''), '-', '') LIKE ?
        ORDER BY s.id DESC
    ");
    $bStmt->execute([$like, $like, $like]);
    $bookings = $bStmt->fetchAll();

    $unpaidRef = 0.0;
    $unpaidMkt = 0.0;
    foreach ($bookings as $b) {
        $eligible = ($b['order_status'] === 'completed' && ($b['payment_approval_status'] ?? 'approved') === 'approved');
        if ($eligible && $b['commission_status'] !== 'paid' && (float)$b['commission_amount'] > 0) {
            $unpaidRef += (float)$b['commission_amount'];
        }
        if ($eligible && ($b['marketer_commission_status'] ?? 'pending') !== 'paid' && (float)$b['marketer_commission_amount'] > 0) {
            $unpaidMkt += (float)$b['marketer_commission_amount'];
        }
    }

    sendJsonResponse([
        'success' => true,
        'query' => $q,
        'referrers' => $referrers,
        'partners' => $partners,
        'bookings' => $bookings,
        'unpaid_commission' => $unpaidRef,
        'unpaid_marketer_commission' => $unpaidMkt
    ]);
}

if ($action === 'mark_commission_paid') {
    if (!isManagerRole($user)) {
        sendJsonResponse(['success' => false, 'error' => 'Only Managers and Admin can mark commissions as paid.'], 403);
    }
    $ids = $requestData['ids'] ?? [];
    $target = strtolower(trim($requestData['target'] ?? 'referrer'));
    if (!is_array($ids) || count($ids) === 0) {
        sendJsonResponse(['success' => false, 'error' => 'No bookings selected.'], 400);
    }
    $ids = array_values(array_filter(array_map('intval', $ids)));
    $ph = implode(',', array_fill(0, count($ids), '?'));
    if ($target === 'marketer') {
        $pdo->prepare("UPDATE sales_bookings SET marketer_commission_status = 'paid' WHERE id IN ($ph) AND order_status = 'completed'")->execute($ids);
        sendJsonResponse(['success' => true, 'message' => count($ids) . ' marketer 10% commission(s) marked as paid.']);
    } else {
        $pdo->prepare("UPDATE sales_bookings SET commission_status = 'paid' WHERE id IN ($ph) AND order_status = 'completed' AND commission_amount > 0")->execute($ids);
        sendJsonResponse(['success' => true, 'message' => count($ids) . ' referrer commission(s) marked as paid.']);
    }
}

// -------------------------------------------------------------
// LIST BOOKINGS & SALES
// -------------------------------------------------------------
if ($action === 'list') {
    $marketerId = intval($_GET['marketer_id'] ?? 0);
    $partnerId = intval($_GET['partner_id'] ?? 0);
    $status = $_GET['status'] ?? '';
    $approval = $_GET['approval'] ?? '';
    $period = $_GET['period'] ?? 'all';
    $search = trim($_GET['search'] ?? '');

    $sql = "
        SELECT s.*, 
               u.name as marketer_name, u.phone as marketer_phone,
               p.business_name as partner_name, p.category as partner_category, p.phone as partner_phone,
               p.latitude as partner_latitude, p.longitude as partner_longitude
        FROM sales_bookings s
        LEFT JOIN users u ON s.marketer_id = u.id
        LEFT JOIN pinned_locations p ON s.referral_partner_id = p.id
        WHERE 1=1
    ";
    $params = [];

    if (isReferrerRole($user)) {
        $pk = salesNormalizePhone($user['phone'] ?? '');
        $sql .= " AND (s.marketer_id = ? OR s.referrer_user_id = ? OR (s.referrer_mpesa IS NOT NULL AND s.referrer_mpesa LIKE ?))";
        $params[] = $user['id'];
        $params[] = $user['id'];
        $params[] = $pk !== '' ? '%' . $pk : '__no_match__';
    } elseif (isMarketerRole($user) && empty($_GET['all_marketers'])) {
        $sql .= " AND s.marketer_id = ?";
        $params[] = $user['id'];
    } elseif ($marketerId > 0) {
        $sql .= " AND s.marketer_id = ?";
        $params[] = $marketerId;
    }

    if ($partnerId > 0) {
        $sql .= " AND s.referral_partner_id = ?";
        $params[] = $partnerId;
    }
    if (!empty($status)) {
        $sql .= " AND s.order_status = ?";
        $params[] = $status;
    }
    if (!empty($approval)) {
        $sql .= " AND s.payment_approval_status = ?";
        $params[] = $approval;
    }
    if (!empty($search)) {
        $sql .= " AND (s.vehicle_reg LIKE ? OR s.customer_name LIKE ? OR s.customer_phone LIKE ? OR s.booking_ref LIKE ? OR s.referrer_mpesa LIKE ? OR s.mpesa_code LIKE ?)";
        $term = "%$search%";
        array_push($params, $term, $term, $term, $term, $term, $term);
    }

    if ($period === 'today') {
        $sql .= " AND DATE(s.created_at) = ?";
        $params[] = date('Y-m-d');
    } elseif ($period === 'week') {
        $sql .= " AND s.created_at >= ?";
        $params[] = date('Y-m-d H:i:s', strtotime('-7 days'));
    } elseif ($period === 'month') {
        $sql .= " AND s.created_at >= ?";
        $params[] = date('Y-m-d H:i:s', strtotime('-30 days'));
    }

    $sql .= " ORDER BY s.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $bookings = $stmt->fetchAll();

    foreach ($bookings as &$b) {
        enrichBookingRow($b, $PARTS_CATALOG);
        if (!isManagerRole($user)) {
            unset($b['mpesa_confirmation_message']);
        }
    }
    unset($b);

    sendJsonResponse(['success' => true, 'count' => count($bookings), 'bookings' => $bookings]);
}

// -------------------------------------------------------------
// PENDING PAYMENT APPROVALS QUEUE (Manager / Admin)
// -------------------------------------------------------------
if ($action === 'pending_approvals') {
    if (!isManagerRole($user)) {
        sendJsonResponse(['success' => false, 'error' => 'Only Managers and Admin can review payments.'], 403);
    }
    $stmt = $pdo->query("
        SELECT s.*, u.name as marketer_name, p.business_name as partner_name
        FROM sales_bookings s
        LEFT JOIN users u ON s.marketer_id = u.id
        LEFT JOIN pinned_locations p ON s.referral_partner_id = p.id
        WHERE s.payment_approval_status = 'pending_approval'
        ORDER BY s.id ASC
    ");
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $r['analysis'] = analyzeMpesaMessage(
            (string)($r['mpesa_confirmation_message'] ?? ''),
            (float)$r['paid_amount'],
            $pdo,
            (int)$r['id'],
            (string)($r['payee_name'] ?? $r['customer_name'] ?? ''),
            (string)($r['payee_phone'] ?? $r['customer_phone'] ?? '')
        );
    }
    unset($r);
    sendJsonResponse(['success' => true, 'count' => count($rows), 'bookings' => $rows]);
}

// -------------------------------------------------------------
// APPROVE / REJECT PAYMENT (Manager / Admin) -> unlocks receipt
// -------------------------------------------------------------
if ($action === 'approve_payment' || $action === 'reject_payment') {
    if (!isManagerRole($user)) {
        sendJsonResponse(['success' => false, 'error' => 'Only Managers and Admin can approve payments.'], 403);
    }
    $id = intval($requestData['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM sales_bookings WHERE id = ?");
    $stmt->execute([$id]);
    $bk = $stmt->fetch();
    if (!$bk) {
        sendJsonResponse(['success' => false, 'error' => 'Booking not found.'], 404);
    }

    if ($action === 'reject_payment') {
        $reason = trim($requestData['reason'] ?? 'M-Pesa confirmation could not be verified.');
        $pdo->prepare("
            UPDATE sales_bookings SET payment_approval_status = 'rejected', payment_status = 'rejected',
                payment_rejection_reason = ?, payment_approved_by = ?, payment_approved_by_name = ?, payment_approved_at = ?
            WHERE id = ?
        ")->execute([$reason, $user['id'], $user['name'], date('Y-m-d H:i:s'), $id]);
        sendJsonResponse(['success' => true, 'message' => "Payment for {$bk['booking_ref']} rejected."]);
    }

    if (($bk['payment_method'] ?? '') === 'mpesa') {
        $analysis = analyzeMpesaMessage((string)($bk['mpesa_confirmation_message'] ?? ''), (float)$bk['paid_amount'], $pdo, $id);
        if ($analysis['duplicate']) {
            sendJsonResponse(['success' => false, 'error' => 'Cannot approve: this M-Pesa transaction code is already used on another booking.'], 409);
        }
        if (empty($analysis['code'])) {
            sendJsonResponse(['success' => false, 'error' => 'Cannot approve: no valid M-Pesa transaction code found in the pasted message.'], 400);
        }
    }

    $net = (float)$bk['total_amount'] - (float)$bk['discount_amount'];
    $paid = (float)$bk['paid_amount'];
    $payStatus = ($paid >= $net && $net > 0) ? 'paid' : ($paid > 0 ? 'partial' : 'pending');

    $pdo->prepare("
        UPDATE sales_bookings SET payment_approval_status = 'approved', payment_status = ?,
            payment_rejection_reason = NULL, payment_approved_by = ?, payment_approved_by_name = ?, payment_approved_at = ?,
            order_status = CASE WHEN order_status = 'booked' THEN 'pending' ELSE order_status END,
            locked_at = COALESCE(locked_at, CURRENT_TIMESTAMP),
            locked_reason = COALESCE(locked_reason, 'payment_approved')
        WHERE id = ?
    ")->execute([$payStatus, $user['id'], $user['name'], date('Y-m-d H:i:s'), $id]);

    sendJsonResponse(['success' => true, 'message' => "Payment for {$bk['booking_ref']} approved. Quotation is now a LOCKED SALES ORDER and receipt is ready.", 'booking_id' => $id]);
}

// -------------------------------------------------------------
// REGISTER / UPDATE M-PESA PAYMENT ON A BOOKED ORDER
// Records payee name, payee M-Pesa number, amount & full M-Pesa SMS
// -------------------------------------------------------------
if ($action === 'register_payment' || $action === 'submit_mpesa_message') {
    $id = intval($requestData['id'] ?? ($requestData['booking_id'] ?? 0));
    $payeeName = trim((string)($requestData['payee_name'] ?? ''));
    $payeePhone = trim((string)($requestData['payee_phone'] ?? ''));
    $paidAmount = isset($requestData['paid_amount']) ? floatval($requestData['paid_amount']) : null;
    $msg = trim((string)($requestData['mpesa_confirmation_message'] ?? ''));

    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid booking ID.'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM sales_bookings WHERE id = ?");
    $stmt->execute([$id]);
    $bk = $stmt->fetch();
    if (!$bk) {
        sendJsonResponse(['success' => false, 'error' => 'Booking not found.'], 404);
    }
    if (($bk['payment_approval_status'] ?? '') === 'approved') {
        sendJsonResponse(['success' => false, 'error' => 'Payment for this booking is already approved.'], 400);
    }

    // Fallback to existing values if re-submitting SMS only
    if ($payeeName === '' && !empty($bk['payee_name'])) $payeeName = $bk['payee_name'];
    if ($payeePhone === '' && !empty($bk['payee_phone'])) $payeePhone = $bk['payee_phone'];
    if ($paidAmount === null || $paidAmount <= 0) {
        $paidAmount = (float)$bk['paid_amount'] > 0
            ? (float)$bk['paid_amount']
            : max(0, (float)$bk['total_amount'] - (float)$bk['discount_amount']);
    }

    if ($payeeName === '') {
        sendJsonResponse(['success' => false, 'error' => 'Payee name is required to register payment.'], 400);
    }
    if ($payeePhone === '' || strlen(preg_replace('/[^0-9]/', '', $payeePhone)) < 9) {
        sendJsonResponse(['success' => false, 'error' => 'A valid Payee M-Pesa number (e.g. 0712345678) is required.'], 400);
    }
    if ($paidAmount <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Payment amount must be greater than KES 0.'], 400);
    }
    if (strlen($msg) < 30) {
        sendJsonResponse(['success' => false, 'error' => 'Paste the FULL M-Pesa confirmation message sent to M-PESA Pochi La Biashara 0112831700 (LEOIVARD ONGULE).'], 400);
    }

    $analysis = analyzeMpesaMessage($msg, $paidAmount, $pdo, $id, $payeeName, $payeePhone);
    if ($analysis['duplicate']) {
        sendJsonResponse(['success' => false, 'error' => 'This M-Pesa transaction code has already been used on another booking.'], 409);
    }

    $net = max(0, (float)$bk['total_amount'] - (float)$bk['discount_amount']);
    $balance = max(0, $net - $paidAmount);

    // Log payment registration / change in audit log if editing existing payment data
    if (!empty($bk['mpesa_confirmation_message']) || (float)$bk['paid_amount'] > 0) {
        Database::logChange('payment', $id, $bk['booking_ref'], 'edit_payment', $user, $bk, [
            'payee_name' => $payeeName,
            'payee_phone' => $payeePhone,
            'paid_amount' => $paidAmount,
            'mpesa_code' => $analysis['code'] ?? '',
            'mpesa_confirmation_message' => $msg
        ], trim((string)($requestData['edit_reason'] ?? 'Updated M-Pesa payment details')));
    }

    $pdo->prepare("
        UPDATE sales_bookings
        SET payee_name = ?, payee_phone = ?, paid_amount = ?, balance_amount = ?,
            payment_method = 'mpesa', mpesa_confirmation_message = ?, mpesa_code = ?,
            mpesa_authenticity_score = ?, payment_approval_status = 'pending_approval',
            payment_status = 'pending_approval', payment_rejection_reason = NULL
        WHERE id = ?
    ")->execute([$payeeName, $payeePhone, $paidAmount, $balance, $msg, $analysis['code'], $analysis['score'], $id]);

    // Email Admin/Manager about pending M-Pesa payment approval
    EmailAlertService::alertPendingPaymentApproval([
        'id' => $id,
        'booking_ref' => $bk['booking_ref'],
        'vehicle_reg' => $bk['vehicle_reg'],
        'customer_name' => $bk['customer_name'],
        'customer_phone' => $bk['customer_phone'],
        'payee_name' => $payeeName,
        'payee_phone' => $payeePhone,
        'paid_amount' => $paidAmount,
        'mpesa_code' => $analysis['code'] ?? '',
        'mpesa_confirmation_message' => $msg
    ], $user, $analysis);

    sendJsonResponse([
        'success' => true,
        'message' => 'M-Pesa payment registered for ' . $bk['booking_ref'] . ' and sent for Manager approval. Receipt will unlock once approved.',
        'analysis' => $analysis
    ]);
}

// -------------------------------------------------------------
// RECORD NEW CLIENT & BOOKING (Payment NOT required at booking; M-Pesa ONLY)
// -------------------------------------------------------------
if ($action === 'create') {
    $authUser = $user;
    if (!canAccessSales($authUser)) {
        sendJsonResponse(['success' => false, 'error' => 'Access Restricted: Your account does not have Bookings & Sales access. Ask Admin to enable Bookings & Sales or assign Marketer + Installer access.'], 403);
    }

    $customerName = trim($requestData['customer_name'] ?? '');
    $customerPhone = trim($requestData['customer_phone'] ?? '');
    $customerEmail = trim($requestData['customer_email'] ?? '');
    $vehicleReg = strtoupper(trim($requestData['vehicle_reg'] ?? ''));
    $vehicleMakeModel = trim($requestData['vehicle_make_model'] ?? ''); // Optional
    $vehicleColor = trim($requestData['vehicle_color'] ?? '');
    $referralPartnerId = !empty($requestData['referral_partner_id']) ? intval($requestData['referral_partner_id']) : null;
    $referrerId = !empty($requestData['referrer_id']) ? intval($requestData['referrer_id']) : null;
    $referrerMpesa = trim($requestData['referrer_mpesa'] ?? '');
    $serviceArea = trim($requestData['service_area'] ?? '');
    $taggingLocationType = trim($requestData['tagging_location_type'] ?? 'partner_location');
    $appointmentDate = !empty($requestData['appointment_date']) ? $requestData['appointment_date'] : date('Y-m-d');
    $appointmentTime = !empty($requestData['appointment_time']) ? $requestData['appointment_time'] : date('H:i');

    $partsTagged = $requestData['parts_tagged'] ?? [];
    if (is_string($partsTagged)) {
        $partsTagged = json_decode($partsTagged, true) ?: [$partsTagged];
    }
    if (!is_array($partsTagged)) $partsTagged = [];

    $rawServiceItems = $requestData['service_items'] ?? null;
    $fallbackTotal = floatval($requestData['total_amount'] ?? 0);
    $serviceItems = normalizeServiceItems($rawServiceItems, $partsTagged, $PARTS_CATALOG, $fallbackTotal);
    if (empty($serviceItems)) {
        sendJsonResponse(['success' => false, 'error' => 'Select at least one service to include on the quotation.'], 400);
    }
    $partsTagged = formatPartsTaggedFromItems($serviceItems);
    $itemsSum = round(array_sum(array_column($serviceItems, 'line_total')), 2);

    $totalAmount = $itemsSum > 0 ? $itemsSum : $fallbackTotal;
    $discountAmount = max(0, floatval($requestData['discount_amount'] ?? 0));
    $paidAmount = max(0, floatval($requestData['paid_amount'] ?? 0));
    $balanceAmount = max(0, ($totalAmount - $discountAmount) - $paidAmount);
    $paymentMethod = 'mpesa'; // M-Pesa ONLY (Pochi La Biashara 0112831700 - LEOIVARD ONGULE)
    $payeeName = trim((string)($requestData['payee_name'] ?? ''));
    $payeePhone = trim((string)($requestData['payee_phone'] ?? ''));
    $mpesaMessage = trim((string)($requestData['mpesa_confirmation_message'] ?? ''));
    $notes = trim($requestData['notes'] ?? '');

    // Referrers booking for their own clients: credit their own M-Pesa
    if (isReferrerRole($authUser) && $referrerMpesa === '') {
        $referrerMpesa = $authUser['phone'] ?? '';
    }

    if (empty($customerName) || empty($customerPhone) || empty($vehicleReg)) {
        sendJsonResponse(['success' => false, 'error' => 'Customer name, phone, and vehicle registration are required.'], 400);
    }
    if ($referrerMpesa !== '' && strlen(preg_replace('/[^0-9]/', '', $referrerMpesa)) < 9) {
        sendJsonResponse(['success' => false, 'error' => 'Referrer M-Pesa number looks invalid (e.g. 0712345678).'], 400);
    }

    // Payment is optional at booking. If paying now, M-Pesa details + full SMS are required.
    $analysis = null;
    if ($paidAmount > 0) {
        if ($payeeName === '') {
            sendJsonResponse(['success' => false, 'error' => 'Payee name is required when registering a payment.'], 400);
        }
        if ($payeePhone === '' || strlen(preg_replace('/[^0-9]/', '', $payeePhone)) < 9) {
            sendJsonResponse(['success' => false, 'error' => 'A valid Payee M-Pesa number is required when registering a payment.'], 400);
        }
        if (strlen($mpesaMessage) < 30) {
            sendJsonResponse(['success' => false, 'error' => 'Paste the FULL M-Pesa confirmation message sent to M-PESA Pochi La Biashara 0112831700 (LEOIVARD ONGULE).'], 400);
        }
        $analysis = analyzeMpesaMessage($mpesaMessage, $paidAmount, $pdo, 0, $payeeName, $payeePhone);
        if ($analysis['duplicate']) {
            sendJsonResponse(['success' => false, 'error' => 'This M-Pesa transaction code has already been used on another booking.'], 409);
        }
    }

    $approvalStatus = $paidAmount > 0 ? 'pending_approval' : 'awaiting_payment';
    $paymentStatus = $paidAmount > 0 ? 'pending_approval' : 'pending';
    $orderStatus = 'booked';

    // -------------------------------------------------------------
    // COMMISSION ATTRIBUTION & CALCULATION:
    // 1. Referrer gets KES 200 for each referral of KES 3,000 and above (KES 0 below 3k)
    // 2. Marketer gets 10% for ANY service brought by a referrer they recorded or area they added
    // -------------------------------------------------------------
    $netServiceAmount = max(0, $totalAmount - $discountAmount);
    $attributedMarketerId = null;
    $partner = null;
    $referrerRow = null;

    // A. Resolve from explicit referrer_id
    if ($referrerId) {
        $rStmt = $pdo->prepare("SELECT * FROM referrers WHERE id = ? LIMIT 1");
        $rStmt->execute([$referrerId]);
        $referrerRow = $rStmt->fetch() ?: null;
        if ($referrerRow) {
            $attributedMarketerId = (int)$referrerRow['marketer_id'];
            if ($referrerMpesa === '') $referrerMpesa = $referrerRow['mpesa_number'];
            if (!$referralPartnerId && !empty($referrerRow['location_id'])) {
                $referralPartnerId = (int)$referrerRow['location_id'];
            }
            if ($serviceArea === '' && !empty($referrerRow['area_name'])) {
                $serviceArea = $referrerRow['area_name'];
            }
        }
    }

    // B. Resolve from selected partner/area location
    if ($referralPartnerId) {
        $pStmt = $pdo->prepare("SELECT id, marketer_id, business_name, category, area_ward, county, commission_agreed, phone FROM pinned_locations WHERE id = ?");
        $pStmt->execute([$referralPartnerId]);
        $partner = $pStmt->fetch() ?: null;
        if ($partner) {
            if (!$attributedMarketerId) $attributedMarketerId = (int)$partner['marketer_id'];
            if ($referrerMpesa === '') $referrerMpesa = $partner['phone'];
            if ($serviceArea === '' && !empty($partner['area_ward'])) $serviceArea = $partner['area_ward'];
            if (!$referrerId) {
                $rLink = $pdo->prepare("SELECT id FROM referrers WHERE location_id = ? LIMIT 1");
                $rLink->execute([$referralPartnerId]);
                $referrerId = $rLink->fetchColumn() ? (int)$rLink->fetchColumn() : null;
            }
            $pdo->prepare("UPDATE pinned_locations SET leads_count = leads_count + 1 WHERE id = ?")->execute([$referralPartnerId]);
        }
    }

    // C. Resolve from typed Referrer M-Pesa number (find who recorded that referrer!)
    if ($referrerMpesa !== '' && (!$attributedMarketerId || !$referrerId)) {
        $rk = salesNormalizePhone($referrerMpesa);
        if (strlen($rk) >= 9) {
            $rByPhone = $pdo->prepare("SELECT * FROM referrers WHERE REPLACE(REPLACE(REPLACE(mpesa_number, ' ', ''), '+', ''), '-', '') LIKE ? LIMIT 1");
            $rByPhone->execute(['%' . $rk]);
            $foundRef = $rByPhone->fetch();
            if ($foundRef) {
                if (!$referrerId) $referrerId = (int)$foundRef['id'];
                if (!$attributedMarketerId) $attributedMarketerId = (int)$foundRef['marketer_id'];
                if (!$referralPartnerId && !empty($foundRef['location_id'])) $referralPartnerId = (int)$foundRef['location_id'];
                if ($serviceArea === '' && !empty($foundRef['area_name'])) $serviceArea = $foundRef['area_name'];
            } else {
                $pByPhone = $pdo->prepare("SELECT id, marketer_id, area_ward FROM pinned_locations WHERE REPLACE(REPLACE(REPLACE(phone, ' ', ''), '+', ''), '-', '') LIKE ? LIMIT 1");
                $pByPhone->execute(['%' . $rk]);
                $foundPin = $pByPhone->fetch();
                if ($foundPin) {
                    if (!$referralPartnerId) $referralPartnerId = (int)$foundPin['id'];
                    if (!$attributedMarketerId) $attributedMarketerId = (int)$foundPin['marketer_id'];
                    if ($serviceArea === '' && !empty($foundPin['area_ward'])) $serviceArea = $foundPin['area_ward'];
                }
            }
        }
    }

    // D. Resolve from service_area if no partner/referrer was linked yet (marketer who added the area)
    if (!$attributedMarketerId && $serviceArea !== '') {
        $aStmt = $pdo->prepare("SELECT marketer_id FROM pinned_locations WHERE LOWER(TRIM(area_ward)) = LOWER(TRIM(?)) ORDER BY id ASC LIMIT 1");
        $aStmt->execute([$serviceArea]);
        $areaMkt = $aStmt->fetchColumn();
        if (!$areaMkt) {
            $aStmt2 = $pdo->prepare("SELECT marketer_id FROM referrers WHERE LOWER(TRIM(area_name)) = LOWER(TRIM(?)) ORDER BY id ASC LIMIT 1");
            $aStmt2->execute([$serviceArea]);
            $areaMkt = $aStmt2->fetchColumn();
        }
        if ($areaMkt) $attributedMarketerId = (int)$areaMkt;
    }

    // Rule 1: Referrer gets KES 200 ONLY when referral service >= KES 3,000
    $hasReferrer = ($referrerId !== null || $referralPartnerId !== null || $referrerMpesa !== '');
    $minForRef = defined('REFERRER_MIN_SERVICE_AMOUNT') ? (float)REFERRER_MIN_SERVICE_AMOUNT : 3000.0;
    $refFlatRate = defined('DEFAULT_COMMISSION_PER_CAR') ? (float)DEFAULT_COMMISSION_PER_CAR : 200.0;
    $commissionAmount = ($hasReferrer && $netServiceAmount >= $minForRef) ? $refFlatRate : 0.00;
    $commissionStatus = $commissionAmount > 0 ? 'pending' : 'not_eligible';

    // Rule 2: Originating Marketer gets 10% on ANY service from a referrer they recorded or area they added
    $marketerRate = defined('MARKETER_COMMISSION_RATE') ? (float)MARKETER_COMMISSION_RATE : 0.10;
    $marketerCommissionAmount = ($attributedMarketerId && $netServiceAmount > 0) ? round($netServiceAmount * $marketerRate, 2) : 0.00;
    $marketerCommissionStatus = $marketerCommissionAmount > 0 ? 'pending' : 'not_eligible';

    $bookingRef = 'LTG-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));

    $stmt = $pdo->prepare("
        INSERT INTO sales_bookings 
        (booking_ref, marketer_id, referral_partner_id, referrer_id, attributed_marketer_id, service_area, customer_name, customer_phone, customer_email, vehicle_reg, vehicle_make_model, vehicle_color, parts_tagged, service_items, tagging_location_type, appointment_date, appointment_time, total_amount, discount_amount, paid_amount, balance_amount, payment_status, payment_method, commission_amount, commission_status, marketer_commission_amount, marketer_commission_status, order_status, mpesa_confirmation_message, mpesa_code, mpesa_authenticity_score, payment_approval_status, referrer_mpesa, referrer_user_id, payee_name, payee_phone, notes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $bookingRef, $authUser['id'], $referralPartnerId, $referrerId, $attributedMarketerId,
        $serviceArea !== '' ? $serviceArea : null,
        $customerName, $customerPhone, $customerEmail,
        $vehicleReg, $vehicleMakeModel, $vehicleColor,
        json_encode($partsTagged, JSON_UNESCAPED_SLASHES),
        json_encode($serviceItems, JSON_UNESCAPED_SLASHES),
        $taggingLocationType, $appointmentDate, $appointmentTime, $totalAmount, $discountAmount, $paidAmount,
        $balanceAmount, $paymentStatus, $paymentMethod,
        $commissionAmount, $commissionStatus, $marketerCommissionAmount, $marketerCommissionStatus,
        $orderStatus,
        $mpesaMessage !== '' ? $mpesaMessage : null,
        $analysis['code'] ?? null,
        $analysis['score'] ?? null,
        $approvalStatus,
        $referrerMpesa !== '' ? $referrerMpesa : null,
        null,
        $payeeName !== '' ? $payeeName : null,
        $payeePhone !== '' ? $payeePhone : null,
        $notes
    ]);
    $bookingId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO marketer_timeline (marketer_id, latitude, longitude, activity_type, location_label) VALUES (?, ?, ?, 'sale_booked', ?)")
        ->execute([$authUser['id'], floatval($requestData['latitude'] ?? -1.286389), floatval($requestData['longitude'] ?? 36.817223), "Booked Quotation: $vehicleReg ($customerName)"]);

    $bookingData = [
        'id' => $bookingId, 'booking_ref' => $bookingRef, 'customer_name' => $customerName,
        'customer_phone' => $customerPhone, 'customer_email' => $customerEmail, 'vehicle_reg' => $vehicleReg,
        'vehicle_make_model' => $vehicleMakeModel, 'vehicle_color' => $vehicleColor, 'parts_tagged' => $partsTagged,
        'service_items_list' => $serviceItems, 'document_type' => 'quotation', 'is_locked_sales_order' => false,
        'appointment_date' => $appointmentDate, 'appointment_time' => $appointmentTime,
        'total_amount' => $totalAmount, 'discount_amount' => $discountAmount, 'paid_amount' => $paidAmount, 'balance_amount' => $balanceAmount,
        'payment_status' => $paymentStatus, 'payee_name' => $payeeName, 'payee_phone' => $payeePhone
    ];
    EmailAlertService::alertNewBooking($bookingData, $authUser, $partner);

    // If payment was submitted at booking time, also send Pending Approval email
    if ($paidAmount > 0 && $approvalStatus === 'pending_approval') {
        $bookingData['mpesa_code'] = $analysis['code'] ?? '';
        $bookingData['mpesa_confirmation_message'] = $mpesaMessage;
        EmailAlertService::alertPendingPaymentApproval($bookingData, $authUser, $analysis);
    }

    sendJsonResponse([
        'success' => true,
        'message' => $paidAmount > 0
            ? 'Quotation booked and M-Pesa payment submitted for Manager approval. You can download the Quotation now; it becomes a Locked Sales Order once approved or completed.'
            : 'Vehicle booked as a Quotation! You can download the Quotation slip now, add/edit/remove services, or register M-Pesa payment later.',
        'booking_id' => $bookingId,
        'booking_ref' => $bookingRef,
        'document_type' => 'quotation',
        'is_locked_sales_order' => false,
        'payment_approval_status' => $approvalStatus,
        'analysis' => $analysis,
        'booking' => $bookingData
    ]);
}

// -------------------------------------------------------------
// INSTALLER: UPLOAD PHOTO OF VEHICLE BEING TAGGED
// -------------------------------------------------------------
if ($action === 'upload_vehicle_photo') {
    if (!canAccessInstaller($user)) {
        sendJsonResponse(['success' => false, 'error' => 'Only staff with Installer / Jobs Queue access can upload tagged vehicle photos.'], 403);
    }
    $id = intval($_POST['id'] ?? 0);
    if ($id <= 0 || !isset($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
        sendJsonResponse(['success' => false, 'error' => 'Please take or choose a clear photo of the vehicle.'], 400);
    }
    $file = $_FILES['photo'];
    if ($file['size'] > 8 * 1024 * 1024) {
        sendJsonResponse(['success' => false, 'error' => 'Photo is too large (max 8MB).'], 400);
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $info = @getimagesize($file['tmp_name']);
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp']) || $info === false) {
        sendJsonResponse(['success' => false, 'error' => 'Only JPG, PNG or WEBP images are allowed.'], 400);
    }
    $dir = __DIR__ . '/../uploads/vehicles';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $filename = 'vehicle_' . $id . '_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $filename)) {
        sendJsonResponse(['success' => false, 'error' => 'Failed to save photo on server.'], 500);
    }
    $url = 'uploads/vehicles/' . $filename;
    $pdo->prepare("UPDATE sales_bookings SET vehicle_photo = ?, tagged_by = ?, tagged_by_name = ? WHERE id = ?")
        ->execute([$url, $user['id'], $user['name'], $id]);
    sendJsonResponse(['success' => true, 'message' => 'Vehicle photo uploaded.', 'photo_url' => $url]);
}

// -------------------------------------------------------------
// GET SINGLE BOOKING & THERMAL RECEIPT DATA (only after approval)
// -------------------------------------------------------------
if ($action === 'receipt' || $action === 'get') {
    $id = intval($_GET['id'] ?? 0);
    $ref = trim($_GET['ref'] ?? '');

    $base = "
        SELECT s.*, u.name as marketer_name, u.phone as marketer_phone,
               p.business_name as partner_name, p.category as partner_category, p.phone as partner_phone, p.county as partner_county
        FROM sales_bookings s
        LEFT JOIN users u ON s.marketer_id = u.id
        LEFT JOIN pinned_locations p ON s.referral_partner_id = p.id
    ";
    if ($id > 0) {
        $stmt = $pdo->prepare($base . " WHERE s.id = ?");
        $stmt->execute([$id]);
    } else {
        $stmt = $pdo->prepare($base . " WHERE s.booking_ref = ?");
        $stmt->execute([$ref]);
    }
    $booking = $stmt->fetch();
    if (!$booking) {
        sendJsonResponse(['success' => false, 'error' => 'Booking not found.'], 404);
    }

    enrichBookingRow($booking, $PARTS_CATALOG);
    if (!isManagerRole($user)) {
        unset($booking['mpesa_confirmation_message']);
    }

    $docLabel = $booking['document_label'];
    $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443)
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $apiDir = dirname($_SERVER['SCRIPT_NAME'] ?? '/api/sales.php');
    $basePath = rtrim(str_replace('\\', '/', dirname($apiDir)), '/');
    $verifyUrl = $scheme . '://' . $host . $basePath . '/verify.php?ref=' . rawurlencode($booking['booking_ref']);

    $receipt = [
        'document_type' => $booking['document_type'],
        'document_label' => $docLabel,
        'is_locked_sales_order' => $booking['is_locked_sales_order'],
        'lock_trigger' => $booking['lock_trigger'],
        'business' => [
            'name' => Database::getSetting('biz_name', APP_NAME),
            'tagline' => 'Vehicle Anti-Theft Permanent Laser Identification',
            'phone' => Database::getSetting('biz_phone', BIZ_PHONE),
            'email' => Database::getSetting('biz_email', BIZ_EMAIL),
            'location' => Database::getSetting('biz_location', BIZ_LOCATION),
            'footer_note' => Database::getSetting('receipt_footer', 'Authentic Laser Anti-Theft Marking. Verified in Kenya.')
        ],
        'booking' => $booking,
        'verify_url' => $verifyUrl,
        'qr_data' => $verifyUrl,
        'print_timestamp' => date('Y-m-d H:i:s')
    ];
    sendJsonResponse(['success' => true, 'receipt' => $receipt]);
}

// -------------------------------------------------------------
// UPDATE ORDER STATUS (Installer job flow). Payment status is
// controlled ONLY through approve_payment.
// -------------------------------------------------------------
if ($action === 'update_status') {
    $id = intval($requestData['id'] ?? 0);
    $orderStatus = $requestData['order_status'] ?? null;
    $validStatuses = ['booked', 'pending', 'in_progress', 'completed', 'cancelled'];

    if ($id <= 0 || !in_array($orderStatus, $validStatuses)) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid booking ID or status.'], 400);
    }
    if (isReferrerRole($user)) {
        sendJsonResponse(['success' => false, 'error' => 'Referrers cannot change job status.'], 403);
    }

    $stmt = $pdo->prepare("SELECT * FROM sales_bookings WHERE id = ?");
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        sendJsonResponse(['success' => false, 'error' => 'Booking not found.'], 404);
    }

    if ($orderStatus === 'completed') {
        if (empty($existing['vehicle_photo'])) {
            sendJsonResponse(['success' => false, 'error' => 'Upload a photo of the tagged vehicle before marking the job completed.'], 400);
        }
        $pdo->prepare("
            UPDATE sales_bookings
            SET order_status = 'completed',
                locked_at = COALESCE(locked_at, CURRENT_TIMESTAMP),
                locked_reason = COALESCE(locked_reason, 'installer_completed')
            WHERE id = ?
        ")->execute([$id]);

        if ($existing['order_status'] !== 'completed') {
            Database::logChange(
                'booking',
                $id,
                $existing['booking_ref'] . ' (' . $existing['vehicle_reg'] . ')',
                'lock_sales_order',
                $user,
                ['order_status' => $existing['order_status'], 'document_type' => isBookingLockedSalesOrder($existing) ? 'SALES ORDER' : 'QUOTATION'],
                ['order_status' => 'completed', 'document_type' => 'LOCKED SALES ORDER'],
                'Marked completed by installer'
            );
            if (!empty($existing['referral_partner_id'])) {
                $pdo->prepare("UPDATE pinned_locations SET sales_count = sales_count + 1 WHERE id = ?")->execute([$existing['referral_partner_id']]);
            }
        }
        sendJsonResponse(['success' => true, 'message' => 'Job marked COMPLETED. Quotation is now a LOCKED SALES ORDER.', 'is_locked_sales_order' => true]);
    }

    $pdo->prepare("UPDATE sales_bookings SET order_status = ? WHERE id = ?")->execute([$orderStatus, $id]);

    sendJsonResponse(['success' => true, 'message' => 'Job status updated to ' . strtoupper(str_replace('_', ' ', $orderStatus)) . '.']);
}

// -------------------------------------------------------------
// EDIT BOOKED CLIENT DETAILS (With Full Audit Change Log)
// -------------------------------------------------------------
if ($action === 'update_booking') {
    if (!canAccessSales($user)) {
        sendJsonResponse(['success' => false, 'error' => 'Access Restricted: You need Bookings & Sales access to edit booked client details.'], 403);
    }
    $id = intval($requestData['id'] ?? 0);
    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid booking ID.'], 400);
    }
    $stmt = $pdo->prepare("SELECT * FROM sales_bookings WHERE id = ?");
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        sendJsonResponse(['success' => false, 'error' => 'Booking not found.'], 404);
    }
    if (!isManagerRole($user) && (int)$existing['marketer_id'] !== (int)$user['id']) {
        sendJsonResponse(['success' => false, 'error' => 'Only Managers, Admin, or the marketer who created this booking can edit it.'], 403);
    }

    $isLockedSalesOrder = isBookingLockedSalesOrder($existing);
    $existingParts = json_decode($existing['parts_tagged'] ?? '[]', true) ?: [];
    $existingItems = normalizeServiceItems($existing['service_items'] ?? null, $existingParts, $PARTS_CATALOG, (float)$existing['total_amount']);
    $oldServicesSummary = summarizeServiceItemsForLog($existingItems);

    $customerName = trim((string)($requestData['customer_name'] ?? $existing['customer_name']));
    $customerPhone = trim((string)($requestData['customer_phone'] ?? $existing['customer_phone']));
    $customerEmail = trim((string)($requestData['customer_email'] ?? ($existing['customer_email'] ?? '')));
    $vehicleReg = strtoupper(trim((string)($requestData['vehicle_reg'] ?? $existing['vehicle_reg'])));
    $vehicleMakeModel = trim((string)($requestData['vehicle_make_model'] ?? ($existing['vehicle_make_model'] ?? '')));
    $vehicleColor = trim((string)($requestData['vehicle_color'] ?? ($existing['vehicle_color'] ?? '')));
    $appointmentDate = trim((string)($requestData['appointment_date'] ?? ($existing['appointment_date'] ?? '')));
    $appointmentTime = trim((string)($requestData['appointment_time'] ?? ($existing['appointment_time'] ?? '')));
    $discountAmount = isset($requestData['discount_amount']) ? max(0, floatval($requestData['discount_amount'])) : (float)$existing['discount_amount'];
    $referrerMpesa = trim((string)($requestData['referrer_mpesa'] ?? ($existing['referrer_mpesa'] ?? '')));
    $notes = trim((string)($requestData['notes'] ?? ($existing['notes'] ?? '')));
    $reason = trim((string)($requestData['edit_reason'] ?? ''));

    // Optional service_items update (add/edit/remove services on a quotation)
    $newItems = $existingItems;
    $newTotalAmount = (float)$existing['total_amount'];
    $servicesProvided = array_key_exists('service_items', $requestData) && $requestData['service_items'] !== null;
    if ($servicesProvided) {
        $parsedItems = normalizeServiceItems($requestData['service_items'], [], $PARTS_CATALOG, 0.0);
        if (empty($parsedItems)) {
            sendJsonResponse(['success' => false, 'error' => 'A quotation must have at least one service item.'], 400);
        }
        $newItems = $parsedItems;
        $newTotalAmount = round(array_sum(array_column($newItems, 'line_total')), 2);
    }
    $newServicesSummary = summarizeServiceItemsForLog($newItems);
    $servicesChanged = ($newServicesSummary !== $oldServicesSummary) || (abs($newTotalAmount - (float)$existing['total_amount']) > 0.009);
    $discountChanged = abs($discountAmount - (float)$existing['discount_amount']) > 0.009;
    $refChanged = ($referrerMpesa !== trim((string)($existing['referrer_mpesa'] ?? '')));

    // Locked Sales Order & Financial Lock Enforcement:
    // - Open QUOTATIONS allow adding/editing/removing services & adjusting discounts freely (with audit logging).
    // - LOCKED SALES ORDERS (paid/approved OR completed by installer) strictly lock services, totals, discounts & commission attribution
    //   unless App Admin unlocks financial records (and even then only Manager/Admin may edit locked financial/service lines).
    if ($isLockedSalesOrder && ($servicesChanged || $discountChanged || $refChanged)) {
        if (!Database::isFinancialEditingUnlocked()) {
            sendJsonResponse([
                'success' => false,
                'sales_order_locked' => true,
                'financial_locked' => true,
                'error' => 'This booking is a LOCKED SALES ORDER (paid or completed by installer). Services and financial amounts cannot be edited unless App Admin unlocks financial records.'
            ], 403);
        }
        if (!isManagerRole($user)) {
            sendJsonResponse([
                'success' => false,
                'sales_order_locked' => true,
                'error' => 'Only Manager or App Admin can modify services or amounts on a Locked Sales Order.'
            ], 403);
        }
    }

    if ($customerName === '' || $customerPhone === '' || $vehicleReg === '') {
        sendJsonResponse(['success' => false, 'error' => 'Client name, phone, and vehicle registration are required.'], 400);
    }

    $net = max(0, $newTotalAmount - $discountAmount);
    $balance = max(0, $net - (float)$existing['paid_amount']);
    $newPartsTagged = formatPartsTaggedFromItems($newItems);

    // Recompute referrer/marketer attribution if referrer_mpesa changed
    $referrerId = $existing['referrer_id'];
    $referralPartnerId = $existing['referral_partner_id'];
    $attributedMarketerId = $existing['attributed_marketer_id'];
    if ($referrerMpesa !== '' && $referrerMpesa !== ($existing['referrer_mpesa'] ?? '')) {
        $rk = salesNormalizePhone($referrerMpesa);
        if (strlen($rk) >= 9) {
            $rf = $pdo->prepare("SELECT id, marketer_id, location_id FROM referrers WHERE REPLACE(REPLACE(REPLACE(mpesa_number,' ',''),'+',''),'-','') LIKE ? LIMIT 1");
            $rf->execute(['%' . $rk]);
            $foundRef = $rf->fetch();
            if ($foundRef) {
                $referrerId = (int)$foundRef['id'];
                $attributedMarketerId = (int)$foundRef['marketer_id'];
                if (!empty($foundRef['location_id'])) $referralPartnerId = (int)$foundRef['location_id'];
            }
        }
    }
    $hasRef = (!empty($referrerId) || !empty($referralPartnerId) || $referrerMpesa !== '');
    $minForRef = defined('REFERRER_MIN_SERVICE_AMOUNT') ? (float)REFERRER_MIN_SERVICE_AMOUNT : 3000.0;
    $refFlatRate = defined('DEFAULT_COMMISSION_PER_CAR') ? (float)DEFAULT_COMMISSION_PER_CAR : 200.0;
    $commAmt = ($hasRef && $net >= $minForRef) ? $refFlatRate : 0.00;
    $mktRate = defined('MARKETER_COMMISSION_RATE') ? (float)MARKETER_COMMISSION_RATE : 0.10;
    $mktCommAmt = (!empty($attributedMarketerId) && $net > 0) ? round($net * $mktRate, 2) : 0.00;

    $oldForLog = $existing;
    $oldForLog['services'] = $oldServicesSummary;

    $newVals = [
        'customer_name' => $customerName,
        'customer_phone' => $customerPhone,
        'customer_email' => $customerEmail,
        'vehicle_reg' => $vehicleReg,
        'vehicle_make_model' => $vehicleMakeModel,
        'vehicle_color' => $vehicleColor,
        'appointment_date' => $appointmentDate,
        'appointment_time' => $appointmentTime,
        'services' => $newServicesSummary,
        'total_amount' => $newTotalAmount,
        'discount_amount' => $discountAmount,
        'balance_amount' => $balance,
        'referrer_mpesa' => $referrerMpesa,
        'commission_amount' => $commAmt,
        'marketer_commission_amount' => $mktCommAmt,
        'notes' => $notes
    ];

    $diffs = Database::logChange(
        'booking',
        $id,
        $existing['booking_ref'] . ' (' . $vehicleReg . ')',
        $isLockedSalesOrder ? 'edit_sales_order' : 'edit_quotation',
        $user,
        $oldForLog,
        $newVals,
        $reason
    );

    $pdo->prepare("
        UPDATE sales_bookings
        SET customer_name = ?, customer_phone = ?, customer_email = ?, vehicle_reg = ?, vehicle_make_model = ?,
            vehicle_color = ?, appointment_date = ?, appointment_time = ?,
            parts_tagged = ?, service_items = ?, total_amount = ?, discount_amount = ?, balance_amount = ?,
            referral_partner_id = ?, referrer_id = ?, attributed_marketer_id = ?, referrer_mpesa = ?,
            commission_amount = ?, marketer_commission_amount = ?, notes = ?
        WHERE id = ?
    ")->execute([
        $customerName, $customerPhone, $customerEmail, $vehicleReg, $vehicleMakeModel,
        $vehicleColor, $appointmentDate, $appointmentTime,
        json_encode($newPartsTagged, JSON_UNESCAPED_SLASHES),
        json_encode($newItems, JSON_UNESCAPED_SLASHES),
        $newTotalAmount, $discountAmount, $balance,
        $referralPartnerId, $referrerId, $attributedMarketerId, $referrerMpesa !== '' ? $referrerMpesa : null,
        $commAmt, $mktCommAmt, $notes, $id
    ]);

    sendJsonResponse([
        'success' => true,
        'message' => count($diffs) > 0
            ? ($isLockedSalesOrder ? 'Sales order' : 'Quotation') . ' updated and ' . count($diffs) . ' change(s) logged.'
            : 'No changes detected.',
        'is_locked_sales_order' => $isLockedSalesOrder,
        'total_amount' => $newTotalAmount,
        'balance_amount' => $balance,
        'service_items_list' => $newItems,
        'changes_count' => count($diffs),
        'changes' => $diffs
    ]);
}

// -------------------------------------------------------------
// EDIT PAYMENT DETAILS (Requires Admin Financial Unlock + Full Audit Log)
// -------------------------------------------------------------
if ($action === 'update_payment') {
    if (!Database::isFinancialEditingUnlocked()) {
        sendJsonResponse([
            'success' => false,
            'financial_locked' => true,
            'error' => 'Financial records are LOCKED. App Admin must unlock financial records before editing payments.'
        ], 403);
    }
    $id = intval($requestData['id'] ?? 0);
    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid booking ID.'], 400);
    }
    $stmt = $pdo->prepare("SELECT * FROM sales_bookings WHERE id = ?");
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        sendJsonResponse(['success' => false, 'error' => 'Booking not found.'], 404);
    }
    $alreadyApproved = (($existing['payment_approval_status'] ?? '') === 'approved');
    if ($alreadyApproved && !isManagerRole($user)) {
        sendJsonResponse(['success' => false, 'error' => 'Only Managers or Admin can edit an already approved payment.'], 403);
    }
    if (!isManagerRole($user) && (int)$existing['marketer_id'] !== (int)$user['id'] && !canAccessInstaller($user)) {
        sendJsonResponse(['success' => false, 'error' => 'You do not have permission to edit this payment.'], 403);
    }

    $payeeName = trim((string)($requestData['payee_name'] ?? ($existing['payee_name'] ?? '')));
    $payeePhone = trim((string)($requestData['payee_phone'] ?? ($existing['payee_phone'] ?? '')));
    $paidAmount = isset($requestData['paid_amount']) ? floatval($requestData['paid_amount']) : (float)$existing['paid_amount'];
    $msg = trim((string)($requestData['mpesa_confirmation_message'] ?? ($existing['mpesa_confirmation_message'] ?? '')));
    $reason = trim((string)($requestData['edit_reason'] ?? ''));

    if ($payeeName === '' || $payeePhone === '' || strlen(preg_replace('/[^0-9]/', '', $payeePhone)) < 9) {
        sendJsonResponse(['success' => false, 'error' => 'Payee name and valid Payee M-Pesa number are required.'], 400);
    }
    if ($paidAmount <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Payment amount must be greater than KES 0.'], 400);
    }
    if (strlen($msg) < 30) {
        sendJsonResponse(['success' => false, 'error' => 'Paste the FULL M-Pesa confirmation message.'], 400);
    }

    $analysis = analyzeMpesaMessage($msg, $paidAmount, $pdo, $id, $payeeName, $payeePhone);
    if ($analysis['duplicate']) {
        sendJsonResponse(['success' => false, 'error' => 'This M-Pesa transaction code has already been used on another booking.'], 409);
    }

    $net = max(0, (float)$existing['total_amount'] - (float)$existing['discount_amount']);
    $balance = max(0, $net - $paidAmount);

    // If edited by a non-manager or not yet approved, requires Manager approval
    $newApprovalStatus = ($alreadyApproved && isManagerRole($user)) ? 'approved' : 'pending_approval';
    $newPaymentStatus = ($newApprovalStatus === 'approved')
        ? (($paidAmount >= $net && $net > 0) ? 'paid' : 'partial')
        : 'pending_approval';

    $newVals = [
        'payee_name' => $payeeName,
        'payee_phone' => $payeePhone,
        'paid_amount' => $paidAmount,
        'balance_amount' => $balance,
        'mpesa_code' => $analysis['code'] ?? '',
        'mpesa_confirmation_message' => $msg,
        'payment_approval_status' => $newApprovalStatus
    ];

    $diffs = Database::logChange('payment', $id, $existing['booking_ref'] . ' (' . $existing['vehicle_reg'] . ')', 'edit_payment', $user, $existing, $newVals, $reason);

    $pdo->prepare("
        UPDATE sales_bookings
        SET payee_name = ?, payee_phone = ?, paid_amount = ?, balance_amount = ?,
            payment_method = 'mpesa', mpesa_confirmation_message = ?, mpesa_code = ?,
            mpesa_authenticity_score = ?, payment_approval_status = ?, payment_status = ?
        WHERE id = ?
    ")->execute([
        $payeeName, $payeePhone, $paidAmount, $balance,
        $msg, $analysis['code'], $analysis['score'], $newApprovalStatus, $newPaymentStatus, $id
    ]);

    if ($newApprovalStatus === 'pending_approval') {
        EmailAlertService::alertPendingPaymentApproval([
            'id' => $id,
            'booking_ref' => $existing['booking_ref'],
            'vehicle_reg' => $existing['vehicle_reg'],
            'customer_name' => $existing['customer_name'],
            'customer_phone' => $existing['customer_phone'],
            'payee_name' => $payeeName,
            'payee_phone' => $payeePhone,
            'paid_amount' => $paidAmount,
            'mpesa_code' => $analysis['code'] ?? '',
            'mpesa_confirmation_message' => $msg
        ], $user, $analysis);
    }

    sendJsonResponse([
        'success' => true,
        'message' => count($diffs) > 0
            ? 'Payment updated and ' . count($diffs) . ' change(s) logged.' . ($newApprovalStatus === 'pending_approval' ? ' Awaiting Manager approval.' : '')
            : 'No payment changes detected.',
        'changes_count' => count($diffs),
        'changes' => $diffs,
        'analysis' => $analysis
    ]);
}

// -------------------------------------------------------------
// CANCEL INVOICE / SALES ORDER / QUOTATION (Full Audit Log)
// -------------------------------------------------------------
if ($action === 'cancel_order') {
    $id = intval($requestData['id'] ?? 0);
    $reason = trim((string)($requestData['reason'] ?? ''));
    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid booking / invoice ID.'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM sales_bookings WHERE id = ?");
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        sendJsonResponse(['success' => false, 'error' => 'Invoice / booking not found.'], 404);
    }
    if (($existing['order_status'] ?? '') === 'cancelled') {
        sendJsonResponse(['success' => false, 'error' => 'This entry is already cancelled.'], 400);
    }

    $isLockedOrder = isBookingLockedSalesOrder($existing);
    if ($isLockedOrder) {
        if (!isManagerRole($user)) {
            sendJsonResponse(['success' => false, 'error' => 'Only Manager or App Admin can cancel a Locked Sales Order / Paid Invoice.'], 403);
        }
        if (!Database::isFinancialEditingUnlocked()) {
            sendJsonResponse([
                'success' => false,
                'financial_locked' => true,
                'error' => 'Financial records are LOCKED. App Admin must unlock financial records before cancelling a Paid Invoice or Locked Sales Order.'
            ], 403);
        }
    } elseif (!isManagerRole($user) && (int)$existing['marketer_id'] !== (int)$user['id']) {
        sendJsonResponse(['success' => false, 'error' => 'Only Manager, Admin, or the creator can cancel this quotation.'], 403);
    }

    $newPayStatus = ((float)$existing['paid_amount'] > 0 || ($existing['payment_approval_status'] ?? '') === 'approved') ? 'cancelled' : 'cancelled';
    $pdo->prepare("
        UPDATE sales_bookings
        SET order_status = 'cancelled',
            payment_status = ?,
            payment_approval_status = 'cancelled',
            commission_status = 'cancelled',
            marketer_commission_status = 'cancelled',
            cancelled_at = CURRENT_TIMESTAMP,
            cancelled_by = ?,
            cancelled_by_name = ?,
            cancel_reason = ?
        WHERE id = ?
    ")->execute([$newPayStatus, (int)$user['id'], $user['name'], $reason !== '' ? $reason : 'Cancelled by ' . $user['name'], $id]);

    Database::logChange(
        'booking',
        $id,
        $existing['booking_ref'] . ' (' . $existing['vehicle_reg'] . ')',
        'cancel_order',
        $user,
        [
            'order_status' => $existing['order_status'],
            'payment_approval_status' => $existing['payment_approval_status'] ?? '',
            'paid_amount' => $existing['paid_amount']
        ],
        [
            'order_status' => 'cancelled',
            'payment_approval_status' => 'cancelled',
            'paid_amount' => $existing['paid_amount']
        ],
        $reason !== '' ? $reason : ($isLockedOrder ? 'Cancelled Locked Sales Order / Invoice' : 'Cancelled Quotation')
    );

    sendJsonResponse([
        'success' => true,
        'message' => ($isLockedOrder ? 'Invoice / Sales Order ' : 'Quotation ') . $existing['booking_ref'] . ' has been CANCELLED and logged. You can still set it back to Quotation anytime.'
    ]);
}

// -------------------------------------------------------------
// SET BACK TO QUOTATION (From Cancelled OR Locked Sales Order)
// -------------------------------------------------------------
if ($action === 'reset_to_quotation') {
    $id = intval($requestData['id'] ?? 0);
    $reason = trim((string)($requestData['reason'] ?? ''));
    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid booking / invoice ID.'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM sales_bookings WHERE id = ?");
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        sendJsonResponse(['success' => false, 'error' => 'Invoice / booking not found.'], 404);
    }

    $isLockedOrder = isBookingLockedSalesOrder($existing);
    $hadApprovedPayment = (($existing['payment_approval_status'] ?? '') === 'approved' || (float)$existing['paid_amount'] > 0);
    $needsFinancialUnlock = ($isLockedOrder || $hadApprovedPayment);

    if ($needsFinancialUnlock) {
        if (!isManagerRole($user)) {
            sendJsonResponse(['success' => false, 'error' => 'Only Manager or App Admin can revert a Locked Sales Order or Paid Invoice back to Quotation.'], 403);
        }
        if (!Database::isFinancialEditingUnlocked()) {
            sendJsonResponse([
                'success' => false,
                'financial_locked' => true,
                'error' => 'Financial records are LOCKED. App Admin must unlock financial records before reverting a Locked Sales Order / Paid Invoice back to Quotation.'
            ], 403);
        }
    } elseif (!isManagerRole($user) && (int)$existing['marketer_id'] !== (int)$user['id']) {
        sendJsonResponse(['success' => false, 'error' => 'Only Manager, Admin, or the creator can reset this entry to Quotation.'], 403);
    }

    $net = max(0, (float)$existing['total_amount'] - (float)$existing['discount_amount']);
    $hasRef = (!empty($existing['referrer_id']) || !empty($existing['referral_partner_id']) || !empty($existing['referrer_mpesa']));
    $minForRef = defined('REFERRER_MIN_SERVICE_AMOUNT') ? (float)REFERRER_MIN_SERVICE_AMOUNT : 3000.0;
    $refFlatRate = defined('DEFAULT_COMMISSION_PER_CAR') ? (float)DEFAULT_COMMISSION_PER_CAR : 200.0;
    $commAmt = ($hasRef && $net >= $minForRef) ? $refFlatRate : 0.00;
    $commStatus = $commAmt > 0 ? 'pending' : 'not_eligible';
    $mktRate = defined('MARKETER_COMMISSION_RATE') ? (float)MARKETER_COMMISSION_RATE : 0.10;
    $mktCommAmt = (!empty($existing['attributed_marketer_id']) && $net > 0) ? round($net * $mktRate, 2) : 0.00;
    $mktCommStatus = $mktCommAmt > 0 ? 'pending' : 'not_eligible';

    // Reset back to a clean editable QUOTATION (unlocked, awaiting payment, services editable)
    $pdo->prepare("
        UPDATE sales_bookings
        SET order_status = 'booked',
            payment_status = 'pending',
            payment_approval_status = 'awaiting_payment',
            paid_amount = 0,
            balance_amount = ?,
            payee_name = NULL,
            payee_phone = NULL,
            mpesa_code = NULL,
            mpesa_confirmation_message = NULL,
            mpesa_authenticity_score = NULL,
            payment_approved_by = NULL,
            payment_approved_by_name = NULL,
            payment_approved_at = NULL,
            payment_rejection_reason = NULL,
            locked_at = NULL,
            locked_reason = NULL,
            cancelled_at = NULL,
            cancelled_by = NULL,
            cancelled_by_name = NULL,
            cancel_reason = NULL,
            commission_amount = ?,
            commission_status = ?,
            marketer_commission_amount = ?,
            marketer_commission_status = ?
        WHERE id = ?
    ")->execute([$net, $commAmt, $commStatus, $mktCommAmt, $mktCommStatus, $id]);

    Database::logChange(
        'booking',
        $id,
        $existing['booking_ref'] . ' (' . $existing['vehicle_reg'] . ')',
        'reset_to_quotation',
        $user,
        [
            'document_type' => strtoupper(getBookingDocumentMeta($existing)['document_label']),
            'order_status' => $existing['order_status'],
            'payment_approval_status' => $existing['payment_approval_status'] ?? '',
            'paid_amount' => $existing['paid_amount'],
            'mpesa_code' => $existing['mpesa_code'] ?? ''
        ],
        [
            'document_type' => 'QUOTATION',
            'order_status' => 'booked',
            'payment_approval_status' => 'awaiting_payment',
            'paid_amount' => 0,
            'mpesa_code' => ''
        ],
        $reason !== '' ? $reason : 'Reset back to editable Quotation'
    );

    sendJsonResponse([
        'success' => true,
        'message' => $existing['booking_ref'] . ' has been set back to an editable QUOTATION. Services can now be added, edited, or removed.'
    ]);
}

// -------------------------------------------------------------
// CANCEL PAYMENT (Clears payment on an Invoice / Booking while keeping the order)
// -------------------------------------------------------------
if ($action === 'cancel_payment') {
    $id = intval($requestData['id'] ?? 0);
    $reason = trim((string)($requestData['reason'] ?? ''));
    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid booking ID.'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM sales_bookings WHERE id = ?");
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        sendJsonResponse(['success' => false, 'error' => 'Booking not found.'], 404);
    }

    $hasPayment = ((float)$existing['paid_amount'] > 0 || !empty($existing['mpesa_confirmation_message']) || in_array($existing['payment_approval_status'] ?? '', ['approved', 'pending_approval']));
    if (!$hasPayment) {
        sendJsonResponse(['success' => false, 'error' => 'No active payment is recorded on this booking to cancel.'], 400);
    }

    $wasApproved = (($existing['payment_approval_status'] ?? '') === 'approved');
    if ($wasApproved) {
        if (!isManagerRole($user)) {
            sendJsonResponse(['success' => false, 'error' => 'Only Manager or App Admin can cancel an approved payment.'], 403);
        }
        if (!Database::isFinancialEditingUnlocked()) {
            sendJsonResponse([
                'success' => false,
                'financial_locked' => true,
                'error' => 'Financial records are LOCKED. App Admin must unlock financial records before cancelling an approved payment.'
            ], 403);
        }
    } elseif (!isManagerRole($user) && (int)$existing['marketer_id'] !== (int)$user['id']) {
        sendJsonResponse(['success' => false, 'error' => 'Only Manager, Admin, or the creator can cancel this pending payment.'], 403);
    }

    $net = max(0, (float)$existing['total_amount'] - (float)$existing['discount_amount']);
    $isDone = (($existing['order_status'] ?? '') === 'completed');
    $newOrderStatus = $isDone ? 'completed' : 'booked';
    $newLockedAt = $isDone ? ($existing['locked_at'] ?: date('Y-m-d H:i:s')) : null;
    $newLockedReason = $isDone ? 'installer_completed' : null;

    $pdo->prepare("
        UPDATE sales_bookings
        SET paid_amount = 0,
            balance_amount = ?,
            payment_status = 'cancelled',
            payment_approval_status = 'awaiting_payment',
            payee_name = NULL,
            payee_phone = NULL,
            mpesa_code = NULL,
            mpesa_confirmation_message = NULL,
            mpesa_authenticity_score = NULL,
            payment_approved_by = NULL,
            payment_approved_by_name = NULL,
            payment_approved_at = NULL,
            payment_rejection_reason = ?,
            order_status = ?,
            locked_at = ?,
            locked_reason = ?
        WHERE id = ?
    ")->execute([
        $net,
        $reason !== '' ? ('Payment cancelled: ' . $reason) : ('Payment cancelled by ' . $user['name']),
        $newOrderStatus,
        $newLockedAt,
        $newLockedReason,
        $id
    ]);

    Database::logChange(
        'payment',
        $id,
        $existing['booking_ref'] . ' (' . $existing['vehicle_reg'] . ')',
        'cancel_payment',
        $user,
        [
            'paid_amount' => $existing['paid_amount'],
            'payee_name' => $existing['payee_name'] ?? '',
            'payee_phone' => $existing['payee_phone'] ?? '',
            'mpesa_code' => $existing['mpesa_code'] ?? '',
            'payment_approval_status' => $existing['payment_approval_status'] ?? ''
        ],
        [
            'paid_amount' => 0,
            'payee_name' => '',
            'payee_phone' => '',
            'mpesa_code' => '',
            'payment_approval_status' => 'awaiting_payment (cancelled)'
        ],
        $reason !== '' ? $reason : 'Payment cancelled'
    );

    sendJsonResponse([
        'success' => true,
        'message' => 'Payment for ' . $existing['booking_ref'] . ' has been CANCELLED and logged.' . ($isDone ? ' Order remains a Locked Sales Order (Balance Due).' : ' Entry reverted to editable Quotation.')
    ]);
}

// -------------------------------------------------------------
// AUDIT CHANGE LOGS (Locations, Booked Clients & Payments)
// -------------------------------------------------------------
if ($action === 'change_logs') {
    $entityType = trim($_GET['entity_type'] ?? 'all');
    $entityId = intval($_GET['entity_id'] ?? 0);
    $limit = min(100, max(10, intval($_GET['limit'] ?? 50)));

    $where = ["1=1"];
    $params = [];
    if ($entityType !== '' && $entityType !== 'all') {
        if ($entityType === 'booking_or_payment') {
            $where[] = "entity_type IN ('booking', 'payment')";
        } else {
            $where[] = "entity_type = ?";
            $params[] = $entityType;
        }
    }
    if ($entityId > 0) {
        $where[] = "entity_id = ?";
        $params[] = $entityId;
    }

    $stmt = $pdo->prepare("
        SELECT * FROM change_logs
        WHERE " . implode(' AND ', $where) . "
        ORDER BY id DESC LIMIT $limit
    ");
    $stmt->execute($params);
    $logs = $stmt->fetchAll();
    foreach ($logs as &$l) {
        $l['changes'] = json_decode($l['changes_json'] ?? '{}', true) ?: [];
    }
    unset($l);

    sendJsonResponse(['success' => true, 'count' => count($logs), 'logs' => $logs]);
}

// -------------------------------------------------------------
// LIVE NOTIFICATIONS FEED (Powers Sound Alerts & Bell Badge)
// -------------------------------------------------------------
if ($action === 'notifications') {
    $alerts = [];
    $pendingPayments = 0;
    $pendingSignups = 0;

    if (isManagerRole($user)) {
        $ppRows = $pdo->query("
            SELECT id, booking_ref, vehicle_reg, customer_name, paid_amount, payee_name, created_at
            FROM sales_bookings WHERE payment_approval_status = 'pending_approval'
            ORDER BY id DESC LIMIT 10
        ")->fetchAll();
        $pendingPayments = count($ppRows);
        foreach ($ppRows as $r) {
            $alerts[] = [
                'uid' => 'pay_' . $r['id'] . '_' . $r['paid_amount'],
                'type' => 'pending_approval',
                'tone' => 'warning',
                'title' => 'Pending M-Pesa Approval',
                'body' => "{$r['vehicle_reg']} • KES " . number_format((float)$r['paid_amount']) . " from " . ($r['payee_name'] ?: $r['customer_name']),
                'created_at' => $r['created_at'],
                'view' => 'manager'
            ];
        }
    }

    if (isActualAdmin($user)) {
        $suRows = $pdo->query("
            SELECT id, name, email, phone, created_at
            FROM users WHERE account_status = 'pending_approval'
            ORDER BY id DESC LIMIT 10
        ")->fetchAll();
        $pendingSignups = count($suRows);
        foreach ($suRows as $u) {
            $alerts[] = [
                'uid' => 'signup_' . $u['id'],
                'type' => 'signup',
                'tone' => 'info',
                'title' => 'New Staff Access Request',
                'body' => "{$u['name']} ({$u['email']}) awaiting approval",
                'created_at' => $u['created_at'],
                'view' => 'admin'
            ];
        }
    }

    // Recent pinned locations (last 48h)
    $since = date('Y-m-d H:i:s', strtotime('-48 hours'));
    $locRows = $pdo->prepare("
        SELECT p.id, p.business_name, p.county, p.area_ward, u.name AS marketer_name, p.created_at
        FROM pinned_locations p LEFT JOIN users u ON p.marketer_id = u.id
        WHERE p.created_at >= ? ORDER BY p.id DESC LIMIT 5
    ");
    $locRows->execute([$since]);
    foreach ($locRows->fetchAll() as $l) {
        $alerts[] = [
            'uid' => 'loc_' . $l['id'],
            'type' => 'location',
            'tone' => 'success',
            'title' => 'New Location Pinned',
            'body' => "{$l['business_name']} ({$l['area_ward']}, {$l['county']}) by " . ($l['marketer_name'] ?: 'Staff'),
            'created_at' => $l['created_at'],
            'view' => 'map'
        ];
    }

    // Recent referrers (last 48h)
    $refRows = $pdo->prepare("
        SELECT r.id, r.referrer_name, r.mpesa_number, r.area_name, u.name AS marketer_name, r.created_at
        FROM referrers r LEFT JOIN users u ON r.marketer_id = u.id
        WHERE r.created_at >= ? ORDER BY r.id DESC LIMIT 5
    ");
    $refRows->execute([$since]);
    foreach ($refRows->fetchAll() as $rf) {
        $alerts[] = [
            'uid' => 'ref_' . $rf['id'],
            'type' => 'referrer',
            'tone' => 'info',
            'title' => 'New Referrer Recorded',
            'body' => "{$rf['referrer_name']} ({$rf['mpesa_number']}) in {$rf['area_name']}",
            'created_at' => $rf['created_at'],
            'view' => 'referrals'
        ];
    }

    // Recent audit edits (for Manager / Admin)
    if (isManagerRole($user)) {
        $edRows = $pdo->prepare("
            SELECT id, entity_type, entity_ref, changed_by_name, created_at
            FROM change_logs WHERE created_at >= ? ORDER BY id DESC LIMIT 5
        ");
        $edRows->execute([$since]);
        foreach ($edRows->fetchAll() as $ed) {
            $alerts[] = [
                'uid' => 'edit_' . $ed['id'],
                'type' => 'edit',
                'tone' => 'info',
                'title' => ucfirst($ed['entity_type']) . ' Edited',
                'body' => "{$ed['entity_ref']} updated by {$ed['changed_by_name']}",
                'created_at' => $ed['created_at'],
                'view' => 'manager'
            ];
        }
    }

    sendJsonResponse([
        'success' => true,
        'badge_count' => $pendingPayments + $pendingSignups,
        'pending_payments' => $pendingPayments,
        'pending_signups' => $pendingSignups,
        'alerts' => $alerts
    ]);
}

sendJsonResponse(['success' => false, 'error' => 'Unknown action.'], 400);
