<?php
/**
 * Public Quotation & Sales Order Verification Page
 * Opened when scanning the QR code on any Thermal Quotation Slip or Locked Sales Order Receipt.
 */
require_once __DIR__ . '/api/config.php';
require_once __DIR__ . '/api/db.php';

$ref = strtoupper(trim((string)($_GET['ref'] ?? '')));
$booking = null;
$isDemoRecord = false;
$biz = [
    'name' => APP_NAME,
    'phone' => BIZ_PHONE,
    'email' => BIZ_EMAIL,
    'location' => BIZ_LOCATION
];

if ($ref !== '') {
    // 1. Check Production DB first
    try {
        $_SESSION['data_mode'] = 'production';
        Database::resetConnection();
        $pdo = Database::getConnection();
        $biz['name'] = Database::getSetting('biz_name', APP_NAME);
        $biz['phone'] = Database::getSetting('biz_phone', BIZ_PHONE);
        $biz['email'] = Database::getSetting('biz_email', BIZ_EMAIL);
        $biz['location'] = Database::getSetting('biz_location', BIZ_LOCATION);

        $stmt = $pdo->prepare("
            SELECT s.id, s.booking_ref, s.customer_name, s.vehicle_reg, s.vehicle_make_model, s.vehicle_color,
                   s.parts_tagged, s.service_items, s.total_amount, s.discount_amount, s.paid_amount, s.balance_amount,
                   s.payment_status, s.payment_approval_status, s.order_status, s.mpesa_code,
                   s.payment_approved_by_name, s.payment_approved_at, s.tagged_by_name, s.vehicle_photo,
                   s.locked_at, s.locked_reason, s.cancel_reason, s.created_at,
                   u.name AS marketer_name
            FROM sales_bookings s
            LEFT JOIN users u ON s.marketer_id = u.id
            WHERE UPPER(TRIM(s.booking_ref)) = ?
            LIMIT 1
        ");
        $stmt->execute([$ref]);
        $booking = $stmt->fetch() ?: null;
    } catch (\Throwable $e) {
        $booking = null;
    }

    // 2. Fallback check Demo DB (if Admin is testing QR codes in Demo Data mode)
    if (!$booking && defined('SQLITE_DEMO_DB_PATH') && file_exists(SQLITE_DEMO_DB_PATH)) {
        try {
            $demoPdo = new PDO('sqlite:' . SQLITE_DEMO_DB_PATH);
            $demoPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $demoPdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $stmt = $demoPdo->prepare("
                SELECT s.id, s.booking_ref, s.customer_name, s.vehicle_reg, s.vehicle_make_model, s.vehicle_color,
                       s.parts_tagged, s.service_items, s.total_amount, s.discount_amount, s.paid_amount, s.balance_amount,
                       s.payment_status, s.payment_approval_status, s.order_status, s.mpesa_code,
                       s.payment_approved_by_name, s.payment_approved_at, s.tagged_by_name, s.vehicle_photo,
                       s.locked_at, s.locked_reason, s.cancel_reason, s.created_at,
                       u.name AS marketer_name
                FROM sales_bookings s
                LEFT JOIN users u ON s.marketer_id = u.id
                WHERE UPPER(TRIM(s.booking_ref)) = ?
                LIMIT 1
            ");
            $stmt->execute([$ref]);
            $booking = $stmt->fetch() ?: null;
            if ($booking) $isDemoRecord = true;
        } catch (\Throwable $e) {}
    }
}

$esc = function ($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
};

$docState = 'not_found';
$services = [];
$subtotal = 0.0;
$discount = 0.0;
$netTotal = 0.0;
$paid = 0.0;
$balance = 0.0;

if ($booking) {
    $ordStatus = strtolower(trim((string)($booking['order_status'] ?? '')));
    $appStatus = strtolower(trim((string)($booking['payment_approval_status'] ?? '')));
    $payStatus = strtolower(trim((string)($booking['payment_status'] ?? '')));

    if ($ordStatus === 'cancelled') {
        $docState = 'cancelled';
    } elseif ($appStatus === 'approved' || $payStatus === 'paid' || $ordStatus === 'completed') {
        $docState = 'sales_order';
    } else {
        $docState = 'quotation';
    }

    $rawItems = json_decode($booking['service_items'] ?? '[]', true);
    if (is_array($rawItems) && count($rawItems) > 0) {
        $services = $rawItems;
    } else {
        $parts = json_decode($booking['parts_tagged'] ?? '[]', true) ?: [];
        foreach ($parts as $p) {
            $services[] = ['name' => (string)$p, 'qty' => 1, 'line_total' => 0];
        }
    }

    $subtotal = (float)($booking['total_amount'] ?? 0);
    $discount = (float)($booking['discount_amount'] ?? 0);
    $netTotal = max(0, $subtotal - $discount);
    $paid = (float)($booking['paid_amount'] ?? 0);
    $balance = max(0, $netTotal - $paid);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Verify Document - <?php echo $esc($biz['name']); ?></title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-100 text-slate-900 min-h-screen flex flex-col items-center justify-center p-4">
  <div class="w-full max-w-md bg-white border border-slate-300 rounded-xl shadow-lg overflow-hidden">
    <!-- Brand Header -->
    <div class="bg-slate-900 text-white px-5 py-4 text-center">
      <div class="text-base font-extrabold tracking-wide"><?php echo $esc($biz['name']); ?></div>
      <div class="text-[11px] text-slate-300 mt-0.5">Official Quotation &amp; Sales Order Verification</div>
    </div>

    <div class="p-5 space-y-4">
      <!-- Lookup Form -->
      <form method="get" class="flex gap-2">
        <input type="text" name="ref" value="<?php echo $esc($ref); ?>" placeholder="Enter Ref # (e.g. LTG-20261207-XXXX)" class="flex-1 border border-slate-300 rounded-lg px-3 py-2 text-xs font-mono uppercase focus:outline-none focus:border-sky-600">
        <button type="submit" class="bg-sky-700 hover:bg-sky-800 text-white text-xs font-bold px-4 py-2 rounded-lg cursor-pointer">Verify</button>
      </form>

      <?php if ($ref === ''): ?>
        <div class="text-center py-6 text-xs text-slate-500">
          Scan any QR code on a LaserTag Pro Quotation Slip or Sales Order Receipt, or enter the reference number above.
        </div>
      <?php elseif (!$booking): ?>
        <div class="rounded-lg border border-rose-300 bg-rose-50 p-4 text-center">
          <div class="text-sm font-extrabold text-rose-800 uppercase">Record Not Found</div>
          <p class="text-xs text-rose-700 mt-1">No Quotation or Sales Order matches reference <strong class="font-mono"><?php echo $esc($ref); ?></strong>.</p>
        </div>
      <?php else: ?>
        <?php if ($isDemoRecord): ?>
          <div class="rounded border border-amber-300 bg-amber-50 px-3 py-1.5 text-[11px] font-bold text-amber-900 text-center uppercase">
            Demo Dataset Preview Record
          </div>
        <?php endif; ?>

        <!-- Verification Status Banner -->
        <?php if ($docState === 'sales_order'): ?>
          <div class="rounded-lg border-2 border-emerald-600 bg-emerald-50 p-3.5 text-center">
            <div class="text-xs font-extrabold text-emerald-900 uppercase tracking-wider">&#10003; Verified Locked Sales Order</div>
            <div class="text-[11px] text-emerald-800 mt-0.5">Authentic LaserTag Pro Vehicle Security Record</div>
          </div>
        <?php elseif ($docState === 'quotation'): ?>
          <div class="rounded-lg border-2 border-indigo-500 bg-indigo-50 p-3.5 text-center">
            <div class="text-xs font-extrabold text-indigo-900 uppercase tracking-wider">Authentic Quotation (Open / Editable)</div>
            <div class="text-[11px] text-indigo-800 mt-0.5">Not a final receipt &mdash; becomes a Locked Sales Order once paid or completed.</div>
          </div>
        <?php else: ?>
          <div class="rounded-lg border-2 border-rose-600 bg-rose-50 p-3.5 text-center">
            <div class="text-xs font-extrabold text-rose-900 uppercase tracking-wider">&#10007; Cancelled / Void Document</div>
            <div class="text-[11px] text-rose-800 mt-0.5"><?php echo $esc($booking['cancel_reason'] ?: 'This entry has been cancelled and is no longer valid.'); ?></div>
          </div>
        <?php endif; ?>

        <!-- Vehicle & Ref Highlight -->
        <div class="bg-slate-50 border border-slate-200 rounded-lg p-3 text-center">
          <div class="text-[10px] uppercase font-bold text-slate-500">Vehicle Registration</div>
          <div class="text-xl font-black font-mono tracking-widest text-slate-900 mt-0.5"><?php echo $esc($booking['vehicle_reg']); ?></div>
          <?php if (!empty($booking['vehicle_make_model']) || !empty($booking['vehicle_color'])): ?>
            <div class="text-xs text-slate-600 mt-0.5">
              <?php echo $esc(trim(($booking['vehicle_make_model'] ?? '') . (!empty($booking['vehicle_color']) ? ' (' . $booking['vehicle_color'] . ')' : ''))); ?>
            </div>
          <?php endif; ?>
          <div class="text-[11px] font-mono text-slate-500 mt-1">Ref: <strong class="text-slate-800"><?php echo $esc($booking['booking_ref']); ?></strong> &bull; <?php echo $esc($booking['created_at']); ?></div>
        </div>

        <!-- Client & Services -->
        <div class="text-xs space-y-2 border-t border-slate-200 pt-3">
          <div class="flex justify-between">
            <span class="text-slate-500">Client Name:</span>
            <strong class="text-slate-900"><?php echo $esc($booking['customer_name']); ?></strong>
          </div>
          <div class="flex justify-between">
            <span class="text-slate-500">Order Status:</span>
            <strong class="uppercase text-slate-900"><?php echo $esc(str_replace('_', ' ', $booking['order_status'])); ?></strong>
          </div>
          <?php if (!empty($booking['mpesa_code'])): ?>
            <div class="flex justify-between">
              <span class="text-slate-500">M-Pesa Code:</span>
              <strong class="font-mono text-emerald-700"><?php echo $esc($booking['mpesa_code']); ?></strong>
            </div>
          <?php endif; ?>
          <?php if (!empty($booking['payment_approved_by_name'])): ?>
            <div class="flex justify-between">
              <span class="text-slate-500">Verified By:</span>
              <strong class="text-slate-900"><?php echo $esc($booking['payment_approved_by_name']); ?></strong>
            </div>
          <?php endif; ?>
          <?php if (!empty($booking['tagged_by_name'])): ?>
            <div class="flex justify-between">
              <span class="text-slate-500">Installer:</span>
              <strong class="text-slate-900"><?php echo $esc($booking['tagged_by_name']); ?></strong>
            </div>
          <?php endif; ?>
        </div>

        <!-- Itemized Services -->
        <div class="border-t border-slate-200 pt-3">
          <div class="text-[11px] font-bold uppercase text-slate-500 mb-1.5">Services / Parts</div>
          <div class="space-y-1 text-xs">
            <?php foreach ($services as $it): ?>
              <?php
                $q = max(1, (int)($it['qty'] ?? 1));
                $lt = (float)($it['line_total'] ?? 0);
              ?>
              <div class="flex justify-between gap-2">
                <span class="text-slate-800">&bull; <?php echo $esc($it['name'] ?? ''); ?><?php echo $q > 1 ? " (x$q)" : ''; ?></span>
                <span class="font-mono font-semibold text-slate-900 whitespace-nowrap"><?php echo $lt > 0 ? 'KES ' . number_format($lt, 0) : 'INCL.'; ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

        <!-- Totals -->
        <div class="border-t border-dashed border-slate-300 pt-3 space-y-1 text-xs">
          <div class="flex justify-between">
            <span class="text-slate-600">Subtotal:</span>
            <span class="font-mono">KES <?php echo number_format($subtotal, 0); ?></span>
          </div>
          <?php if ($discount > 0): ?>
            <div class="flex justify-between text-rose-700">
              <span>Discount:</span>
              <span class="font-mono">- KES <?php echo number_format($discount, 0); ?></span>
            </div>
          <?php endif; ?>
          <div class="flex justify-between font-bold text-sm text-slate-900 pt-1">
            <span><?php echo $docState === 'quotation' ? 'Quoted Total:' : 'Order Total:'; ?></span>
            <span class="font-mono">KES <?php echo number_format($netTotal, 0); ?></span>
          </div>
          <div class="flex justify-between text-emerald-700 font-semibold">
            <span>Paid (M-Pesa Pochi):</span>
            <span class="font-mono">KES <?php echo number_format($paid, 0); ?></span>
          </div>
          <div class="flex justify-between font-bold <?php echo $balance > 0 ? 'text-amber-700' : 'text-emerald-700'; ?>">
            <span>Balance Due:</span>
            <span class="font-mono">KES <?php echo number_format($balance, 0); ?></span>
          </div>
        </div>

        <?php if ($docState !== 'cancelled' && $balance > 0): ?>
          <div class="rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-xs text-emerald-950">
            <div class="font-bold uppercase text-[10px] text-emerald-800">Pay via M-Pesa Pochi La Biashara ONLY</div>
            <div class="font-mono font-black text-base text-emerald-900 mt-0.5"><?php echo $esc(MPESA_POCHI_NUMBER); ?></div>
            <div class="font-bold text-slate-900">Name: <?php echo $esc(MPESA_POCHI_NAME); ?></div>
          </div>
        <?php endif; ?>

        <?php if (!empty($booking['vehicle_photo']) && file_exists(__DIR__ . '/' . $booking['vehicle_photo'])): ?>
          <div class="border-t border-slate-200 pt-3">
            <div class="text-[11px] font-bold uppercase text-slate-500 mb-1.5">Tagged Vehicle Photo</div>
            <img src="<?php echo $esc($booking['vehicle_photo']); ?>" alt="Tagged Vehicle" class="w-full h-44 object-cover rounded-lg border border-slate-200">
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </div>

    <div class="bg-slate-50 border-t border-slate-200 px-5 py-3 text-center text-[11px] text-slate-500">
      <div><strong><?php echo $esc($biz['name']); ?></strong> &bull; Tel: <a href="tel:<?php echo $esc($biz['phone']); ?>" class="text-sky-700 font-semibold"><?php echo $esc($biz['phone']); ?></a></div>
      <div class="mt-0.5"><?php echo $esc($biz['location']); ?></div>
    </div>
  </div>
</body>
</html>
