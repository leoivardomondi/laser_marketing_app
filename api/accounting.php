<?php
/**
 * Accounting, Expenses & Profit/Loss (P&L) API
 * Role-based Access Levels:
 *  - full_admin  (App Admin) : Full P&L, Approve/Reject, Delete Approved, Manage Expense Types, Export
 *  - manager     (Manager)   : Full P&L, Approve/Reject, Add Expense Types, Export
 *  - submit_only (Field Staff): Submit field expense claims & view own claims only (no P&L visibility)
 *  - none        (Referrers / Unpermitted): 403 Access Denied
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/planning.php';

$pdo = Database::getConnection();
$action = $_GET['action'] ?? ($_POST['action'] ?? 'summary');
$authUser = requireAuth();

$accessLevel = getAccountingAccessLevel($authUser);
if ($accessLevel === 'none') {
    if ($action === 'export_csv') {
        http_response_code(403);
        die('Access Denied: You do not have permission to access Accounting & P&L.');
    }
    sendJsonResponse([
        'success' => false,
        'error' => 'Access Denied: Accounting & Expense module is not enabled for your account.'
    ], 403);
}

$canViewPnl = in_array($accessLevel, ['full_admin', 'manager']);
$canApprove = in_array($accessLevel, ['full_admin', 'manager']);
$canDeleteApproved = ($accessLevel === 'full_admin');
$canManageTypes = in_array($accessLevel, ['full_admin', 'manager']);
$canToggleTypes = ($accessLevel === 'full_admin');
$canExport = in_array($accessLevel, ['full_admin', 'manager']);

$permissions = [
    'access_level' => $accessLevel,
    'can_view_pnl' => $canViewPnl,
    'can_approve' => $canApprove,
    'can_delete_approved' => $canDeleteApproved,
    'can_manage_types' => $canManageTypes,
    'can_toggle_types' => $canToggleTypes,
    'can_export' => $canExport
];

// Read JSON input if sent via fetch POST
$rawInput = file_get_contents('php://input');
$jsonInput = !empty($rawInput) ? json_decode($rawInput, true) : [];
$requestData = array_merge($_POST, is_array($jsonInput) ? $jsonInput : []);

/**
 * Resolve date range from period parameter
 */
function resolveAccountingDateRange(string $period, ?string $customFrom = null, ?string $customTo = null): array {
    $today = date('Y-m-d');
    switch ($period) {
        case 'this_month':
            return [date('Y-m-01'), date('Y-m-t'), 'This Month (' . date('M Y') . ')'];
        case 'last_month':
            $first = date('Y-m-01', strtotime('first day of last month'));
            $last = date('Y-m-t', strtotime('last day of last month'));
            return [$first, $last, 'Last Month (' . date('M Y', strtotime($first)) . ')'];
        case 'this_quarter':
            $qMonth = (int)(floor((date('n') - 1) / 3) * 3 + 1);
            $first = date('Y') . '-' . str_pad((string)$qMonth, 2, '0', STR_PAD_LEFT) . '-01';
            $last = date('Y-m-t', strtotime($first . ' +2 months'));
            return [$first, $last, 'This Quarter (Q' . ceil(date('n') / 3) . ' ' . date('Y') . ')'];
        case 'this_year':
            return [date('Y-01-01'), date('Y-12-31'), 'This Year (' . date('Y') . ')'];
        case 'custom':
            $from = ($customFrom && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customFrom)) ? $customFrom : date('Y-m-01');
            $to = ($customTo && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customTo)) ? $customTo : $today;
            return [$from, $to, "$from to $to"];
        case 'all':
        default:
            return ['2000-01-01', '2099-12-31', 'All Time'];
    }
}

const EXPENSE_CATEGORY_GROUPS = [
    'cogs' => 'Direct Cost / COGS',
    'marketing' => 'Marketing & Field Ops',
    'payroll' => 'Staff & Allowances',
    'equipment' => 'Equipment & Maintenance',
    'operating' => 'General Operating (OpEx)',
    'capital' => 'Capital & Investment (Equity)'
];

/**
 * Normalize investment/capital share, product purchase & staff-paid reimbursement metadata
 */
function normalizeExpenseCapitalFields(array $req, array $expType, array $authUser, PDO $pdo, ?array $existing = null): array {
    $validKinds = ['expense', 'investment', 'product_purchase'];
    $defaultKind = (($expType['category_group'] ?? '') === 'capital') ? 'investment' : ($existing['entry_kind'] ?? 'expense');
    $entryKind = strtolower(trim((string)($req['entry_kind'] ?? $defaultKind)));
    if (!in_array($entryKind, $validKinds)) $entryKind = 'expense';

    $validPaidBy = ['company', 'staff_reimburse', 'staff_capital'];
    $defaultPaidBy = $existing['paid_by_type'] ?? ($entryKind === 'investment' ? 'staff_capital' : 'company');
    $paidByType = strtolower(trim((string)($req['paid_by_type'] ?? $defaultPaidBy)));
    if (!in_array($paidByType, $validPaidBy)) $paidByType = 'company';

    // Determine whether this entry takes part in realizing equity shares
    $rawCapFlag = $req['is_capital_share'] ?? ($existing['is_capital_share'] ?? 0);
    $explicitCap = ($rawCapFlag === true || $rawCapFlag === 1 || $rawCapFlag === '1' || $rawCapFlag === 'true');
    $isCapitalShare = ($entryKind === 'investment' || $paidByType === 'staff_capital' || ($expType['category_group'] ?? '') === 'capital' || $explicitCap) ? 1 : 0;

    // Resolve Staff Who Paid (registered staff ID or custom staff/investor name)
    $staffId = isset($req['paid_by_staff_id']) && intval($req['paid_by_staff_id']) > 0
        ? intval($req['paid_by_staff_id'])
        : null;
    $staffName = trim((string)($req['paid_by_staff_name'] ?? ''));

    if ($staffId !== null) {
        $uStmt = $pdo->prepare("SELECT id, name FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$staffId]);
        $uRow = $uStmt->fetch();
        if ($uRow) {
            $staffName = $uRow['name'];
        } else {
            $staffId = null;
        }
    }

    if ($paidByType !== 'company' && $staffName === '') {
        // Default to existing staff or current submitting staff member
        if ($existing && !empty($existing['paid_by_staff_name'])) {
            $staffId = !empty($existing['paid_by_staff_id']) ? (int)$existing['paid_by_staff_id'] : null;
            $staffName = $existing['paid_by_staff_name'];
        } else {
            $staffId = (int)$authUser['id'];
            $staffName = (string)$authUser['name'];
        }
    }

    // Reimbursement lifecycle
    if ($paidByType === 'staff_reimburse') {
        $prevReimb = $existing['reimbursement_status'] ?? 'unreimbursed';
        $reimbStatus = in_array($prevReimb, ['unreimbursed', 'reimbursed']) ? $prevReimb : 'unreimbursed';
    } else {
        $reimbStatus = 'not_applicable';
    }

    return [
        'entry_kind' => $entryKind,
        'is_capital_share' => $isCapitalShare,
        'paid_by_type' => $paidByType,
        'paid_by_staff_id' => $staffId,
        'paid_by_staff_name' => $staffName !== '' ? $staffName : null,
        'reimbursement_status' => $reimbStatus
    ];
}

// -------------------------------------------------------------
// 1. SUMMARY: P&L DASHBOARD, EXPENSE LEDGER & EXPENSE TYPES
// -------------------------------------------------------------
// One expense approval never unlocks other financial records.
function expenseUnlocked(PDO $pdo, int $id): bool {
    $stmt = $pdo->prepare('SELECT 1 FROM workspace_expense_unlocks WHERE expense_id = ?');
    $stmt->execute([$id]);
    return (bool)$stmt->fetchColumn();
}

function consumeExpenseUnlock(PDO $pdo, int $id): void {
    $remove = $pdo->prepare('DELETE FROM workspace_expense_unlocks WHERE expense_id = ?');
    $remove->execute([$id]);
    if (!$remove->rowCount() && !Database::isFinancialEditingUnlocked()) {
        $pdo->rollBack();
        sendJsonResponse(['success' => false, 'error' => 'An admin must unlock this expense first.'], 403);
    }
}

if ($action === 'expenses') {
    $stmt = $pdo->prepare("SELECT e.*, u.unlocked_by, f.account_name FROM accounting_expenses e
        LEFT JOIN workspace_expense_funds f ON f.expense_id = e.id
        LEFT JOIN workspace_expense_unlocks u ON u.expense_id = e.id
        WHERE COALESCE(e.entry_kind, 'expense') = 'expense'" . ($canApprove ? '' : ' AND e.recorded_by = ?') .
        ' ORDER BY e.expense_date DESC, e.id DESC');
    $stmt->execute($canApprove ? [] : [(int)$authUser['id']]);
    sendJsonResponse(['success' => true, 'rows' => $stmt->fetchAll(), 'today' => date('Y-m-d'),
        'types' => $pdo->query("SELECT id, name, is_active FROM expense_types WHERE category_group != 'capital' ORDER BY name")->fetchAll(),
        'staff' => $canApprove ? $pdo->query("SELECT id, name FROM users WHERE role NOT IN ('referrer','partner') ORDER BY name")->fetchAll() : [],
        'accounts' => $canApprove ? cashAccounts() : [], 'can_approve' => $canApprove, 'admin' => $accessLevel === 'full_admin',
        'global_unlock' => $canApprove && Database::isFinancialEditingUnlocked()]);
}

if (in_array($action, ['unlock_expense', 'lock_expense'], true)) {
    if ($accessLevel !== 'full_admin' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJsonResponse(['success' => false, 'error' => 'Only the admin can change an expense lock.'], 403);
    }
    $id = (int)($requestData['id'] ?? 0);
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM workspace_expense_unlocks WHERE expense_id = ?')->execute([$id]);
    if ($action === 'unlock_expense') {
        $stmt = $pdo->prepare("INSERT INTO workspace_expense_unlocks (expense_id, unlocked_by)
            SELECT id, ? FROM accounting_expenses WHERE id = ? AND entry_kind = 'expense' AND status != 'cancelled'");
        $stmt->execute([$authUser['id'], $id]);
        if (!$stmt->rowCount()) {
            $pdo->rollBack();
            sendJsonResponse(['success' => false, 'error' => 'Expense unavailable.'], 409);
        }
    }
    $pdo->commit();
    sendJsonResponse(['success' => true]);
}

if ($action === 'summary') {
    $period = $_GET['period'] ?? 'this_month';
    $fromParam = $_GET['from'] ?? null;
    $toParam = $_GET['to'] ?? null;
    $statusFilter = $_GET['status'] ?? '';
    $typeFilter = intval($_GET['expense_type_id'] ?? 0);
    $fundingFilter = trim((string)($_GET['funding'] ?? ''));

    [$dateFrom, $dateTo, $periodLabel] = resolveAccountingDateRange($period, $fromParam, $toParam);

    // Fetch Staff List for "Staff Who Paid" dropdown
    $staffStmt = $pdo->query("SELECT id, name, role, phone FROM users WHERE role NOT IN ('referrer', 'partner') AND COALESCE(account_status, 'active') != 'suspended' ORDER BY name ASC");
    $staffList = $staffStmt->fetchAll() ?: [];

    // Fetch Expense Types
    if ($canManageTypes) {
        $typesStmt = $pdo->query("SELECT * FROM expense_types ORDER BY is_active DESC, category_group ASC, name ASC");
    } else {
        $typesStmt = $pdo->query("SELECT * FROM expense_types WHERE is_active = 1 ORDER BY category_group ASC, name ASC");
    }
    $expenseTypes = $typesStmt->fetchAll();

    // Fetch Expenses (Scoped by Access Level)
    $expWhere = ["expense_date >= ?", "expense_date <= ?"];
    $expParams = [$dateFrom, $dateTo];

    if (!$canViewPnl) {
        // submit_only staff ONLY see their own submitted expenses or entries they paid for
        $expWhere[] = "(recorded_by = ? OR paid_by_staff_id = ?)";
        $expParams[] = (int)$authUser['id'];
        $expParams[] = (int)$authUser['id'];
    }
    if (!empty($statusFilter) && in_array($statusFilter, ['pending', 'approved', 'rejected', 'cancelled'])) {
        $expWhere[] = "status = ?";
        $expParams[] = $statusFilter;
    }
    if ($typeFilter > 0) {
        $expWhere[] = "expense_type_id = ?";
        $expParams[] = $typeFilter;
    }
    if ($fundingFilter === 'company') {
        $expWhere[] = "COALESCE(paid_by_type, 'company') = 'company'";
    } elseif ($fundingFilter === 'staff_reimburse') {
        $expWhere[] = "paid_by_type = 'staff_reimburse'";
    } elseif ($fundingFilter === 'unreimbursed') {
        $expWhere[] = "paid_by_type = 'staff_reimburse' AND COALESCE(reimbursement_status, 'unreimbursed') = 'unreimbursed' AND status != 'cancelled'";
    } elseif ($fundingFilter === 'staff_capital' || $fundingFilter === 'capital') {
        $expWhere[] = "(COALESCE(is_capital_share, 0) = 1 OR COALESCE(entry_kind, 'expense') = 'investment' OR paid_by_type = 'staff_capital' OR category_group = 'capital')";
    } elseif ($fundingFilter === 'product_purchase') {
        $expWhere[] = "entry_kind = 'product_purchase'";
    } elseif ($fundingFilter === 'operating_expense') {
        $expWhere[] = "COALESCE(entry_kind, 'expense') = 'expense'";
    }

    $expSql = "SELECT * FROM accounting_expenses WHERE " . implode(' AND ', $expWhere) . " ORDER BY expense_date DESC, id DESC LIMIT 250";
    $expStmt = $pdo->prepare($expSql);
    $expStmt->execute($expParams);
    $expenses = $expStmt->fetchAll();

    // Own summary stats for submit_only staff
    $myStats = null;
    if (!$canViewPnl) {
        $ms = $pdo->prepare("
            SELECT
                COUNT(*) AS total_claims,
                COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END), 0) AS approved_total,
                COALESCE(SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END), 0) AS pending_total,
                COALESCE(SUM(CASE WHEN status = 'rejected' THEN amount ELSE 0 END), 0) AS rejected_total
            FROM accounting_expenses
            WHERE recorded_by = ? AND expense_date >= ? AND expense_date <= ?
        ");
        $ms->execute([(int)$authUser['id'], $dateFrom, $dateTo]);
        $myStats = $ms->fetch();
    }

    // Full Profit & Loss Computation (STRICTLY Admin & Manager only)
    $pnl = null;
    if ($canViewPnl) {
        // A. Revenue from sales_bookings in date range (by created_at date or appointment_date)
        $revStmt = $pdo->prepare("
            SELECT
                COUNT(*) AS total_bookings,
                COALESCE(SUM(total_amount), 0) AS gross_billed_revenue,
                COALESCE(SUM(CASE WHEN COALESCE(payment_approval_status, 'approved') = 'approved' THEN paid_amount ELSE 0 END), 0) AS collected_revenue,
                COALESCE(SUM(balance_amount), 0) AS unpaid_receivables,
                COALESCE(SUM(discount_amount), 0) AS total_discounts,
                COALESCE(SUM(commission_amount), 0) AS booking_commissions,
                COALESCE(SUM(CASE WHEN commission_status = 'paid' THEN commission_amount ELSE 0 END), 0) AS paid_commissions
            FROM sales_bookings
            WHERE order_status != 'cancelled'
              AND date(COALESCE(appointment_date, created_at)) >= ?
              AND date(COALESCE(appointment_date, created_at)) <= ?
        ");
        $revStmt->execute([$dateFrom, $dateTo]);
        $rev = $revStmt->fetch();

        $invoiceStmt = $pdo->prepare('SELECT COUNT(*) AS invoice_count, COALESCE(SUM(total_cents), 0) AS billed_cents,
            COALESCE(SUM(total_cents - paid_cents), 0) AS due_cents FROM workspace_invoices WHERE cancelled_at IS NULL AND order_id IN (SELECT id FROM workspace_orders WHERE is_purchase = 0) AND DATE(issued_at) BETWEEN ? AND ?');
        $invoiceStmt->execute([$dateFrom, $dateTo]);
        $invoiced = $invoiceStmt->fetch();

        $invoicePayments = $pdo->prepare('SELECT COALESCE(SUM(amount_cents), 0)
            FROM workspace_invoice_payments WHERE invoice_id IN (
                SELECT i.id FROM workspace_invoices i JOIN workspace_orders o ON o.id = i.order_id WHERE o.is_purchase = 0 AND i.cancelled_at IS NULL
            ) AND DATE(paid_at) BETWEEN ? AND ?');
        $invoicePayments->execute([$dateFrom, $dateTo]);

        $unbilledOrderStmt = $pdo->prepare("SELECT COUNT(*) AS order_count, COALESCE(SUM(total_cents), 0) AS order_cents
            FROM workspace_orders
            WHERE is_purchase = 0
              AND status = 'confirmed'
              AND id NOT IN (SELECT order_id FROM workspace_invoices WHERE cancelled_at IS NULL)
              AND DATE(created_at) BETWEEN ? AND ?");
        $unbilledOrderStmt->execute([$dateFrom, $dateTo]);
        $unbilledOrders = $unbilledOrderStmt->fetch();

        $grossBilled = (float)($rev['gross_billed_revenue'] ?? 0) + ((float)$invoiced['billed_cents'] + (float)($unbilledOrders['order_cents'] ?? 0)) / 100;
        $collectedRev = (float)($rev['collected_revenue'] ?? 0) + (float)$invoicePayments->fetchColumn() / 100;
        $receivables = (float)($rev['unpaid_receivables'] ?? 0) + ((float)$invoiced['due_cents'] + (float)($unbilledOrders['order_cents'] ?? 0)) / 100;
        $bookingCommissions = (float)($rev['booking_commissions'] ?? 0);

        // B. Approved & Pending Operating Expenses in date range (excludes Capital/Equity injections from P&L expenses)
        $isOpCond = "(COALESCE(is_capital_share, 0) = 0 AND COALESCE(entry_kind, 'expense') != 'investment' AND category_group != 'capital')";
        $expAggStmt = $pdo->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN status = 'approved' AND $isOpCond THEN amount ELSE 0 END), 0) AS total_approved_expenses,
                COALESCE(SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END), 0) AS total_pending_expenses,
                COUNT(CASE WHEN status = 'pending' THEN 1 END) AS pending_count,
                COALESCE(SUM(CASE WHEN status = 'approved' AND $isOpCond AND category_group = 'cogs' THEN amount ELSE 0 END), 0) AS cogs_expenses,
                COALESCE(SUM(CASE WHEN status = 'approved' AND $isOpCond AND category_group = 'marketing' THEN amount ELSE 0 END), 0) AS marketing_expenses,
                COALESCE(SUM(CASE WHEN status = 'approved' AND $isOpCond AND category_group = 'payroll' THEN amount ELSE 0 END), 0) AS payroll_expenses,
                COALESCE(SUM(CASE WHEN status = 'approved' AND $isOpCond AND category_group = 'equipment' THEN amount ELSE 0 END), 0) AS equipment_expenses,
                COALESCE(SUM(CASE WHEN status = 'approved' AND $isOpCond AND category_group = 'operating' THEN amount ELSE 0 END), 0) AS operating_expenses,
                COALESCE(SUM(CASE WHEN status = 'approved' AND $isOpCond THEN COALESCE(transaction_cost, 0) ELSE 0 END), 0) AS expense_tx_charges,
                COALESCE(SUM(CASE WHEN status = 'approved' AND NOT $isOpCond THEN amount ELSE 0 END), 0) AS period_capital_investments
            FROM accounting_expenses
            WHERE expense_date >= ? AND expense_date <= ?
        ");
        $expAggStmt->execute([$dateFrom, $dateTo]);
        $expAgg = $expAggStmt->fetch();

        $purchTxStmt = $pdo->prepare("SELECT COUNT(CASE WHEN COALESCE(p.transaction_cost_cents, 0) > 0 THEN 1 END) AS tx_count,
            COALESCE(SUM(COALESCE(p.transaction_cost_cents, 0)), 0) AS tx_cents
            FROM workspace_invoice_payments p
            JOIN workspace_invoices i ON i.id = p.invoice_id
            JOIN workspace_orders o ON o.id = i.order_id
            WHERE o.is_purchase = 1 AND i.cancelled_at IS NULL AND DATE(p.paid_at) BETWEEN ? AND ?");
        $purchTxStmt->execute([$dateFrom, $dateTo]);
        $purchTx = $purchTxStmt->fetch();

        $txCharges = (float)($expAgg['expense_tx_charges'] ?? 0) + ((float)($purchTx['tx_cents'] ?? 0) / 100);
        $totalApprovedExp = (float)($expAgg['total_approved_expenses'] ?? 0) + $txCharges;
        $totalPendingExp = (float)($expAgg['total_pending_expenses'] ?? 0);
        $pendingCount = (int)($expAgg['pending_count'] ?? 0);
        $periodCapitalInv = (float)($expAgg['period_capital_investments'] ?? 0);

        $cogsExp = (float)($expAgg['cogs_expenses'] ?? 0);
        $marketingExp = (float)($expAgg['marketing_expenses'] ?? 0);
        $payrollExp = (float)($expAgg['payroll_expenses'] ?? 0);
        $equipmentExp = (float)($expAgg['equipment_expenses'] ?? 0);
        $operatingExp = (float)($expAgg['operating_expenses'] ?? 0) + $txCharges;

        // P&L Calculations (Cash Collected basis)
        $grossProfit = $collectedRev - $cogsExp;
        $totalOpex = $marketingExp + $payrollExp + $equipmentExp + $operatingExp;
        $netProfit = $collectedRev - $totalApprovedExp;
        $netProfitAfterCommissions = $collectedRev - $totalApprovedExp - $bookingCommissions;
        $grossMarginPct = ($collectedRev > 0) ? round(($grossProfit / $collectedRev) * 100, 1) : 0.0;
        $netMarginPct = ($collectedRev > 0) ? round(($netProfit / $collectedRev) * 100, 1) : 0.0;

        // C. Breakdown by Expense Type
        $byTypeStmt = $pdo->prepare("
            SELECT expense_type_name, category_group, COUNT(*) AS entry_count, COALESCE(SUM(amount), 0) AS total_amount
            FROM accounting_expenses
            WHERE status = 'approved' AND $isOpCond AND expense_date >= ? AND expense_date <= ?
            GROUP BY expense_type_name, category_group
            ORDER BY total_amount DESC
        ");
        $byTypeStmt->execute([$dateFrom, $dateTo]);
        $byType = $byTypeStmt->fetchAll();
        if ($txCharges > 0) {
            $byType[] = [
                'expense_type_name' => 'M-Pesa & Transaction Charges',
                'category_group' => 'operating',
                'entry_count' => (int)($purchTx['tx_count'] ?? 0) + (int)$pdo->query("SELECT COUNT(*) FROM accounting_expenses WHERE status = 'approved' AND COALESCE(transaction_cost, 0) > 0 AND expense_date >= '$dateFrom' AND expense_date <= '$dateTo'")->fetchColumn(),
                'total_amount' => $txCharges
            ];
            usort($byType, fn($a, $b) => ((float)$b['total_amount'] <=> (float)$a['total_amount']));
        }

        // D. 6-Month P&L Trend (always last 6 calendar months)
        $monthlyTrend = [];
        for ($i = 5; $i >= 0; $i--) {
            $mStart = date('Y-m-01', strtotime("-$i months"));
            $mEnd = date('Y-m-t', strtotime("-$i months"));
            $mLabel = date('M Y', strtotime($mStart));

            $mRevStmt = $pdo->prepare("
                SELECT COALESCE(SUM(paid_amount), 0)
                FROM sales_bookings
                WHERE order_status != 'cancelled'
                  AND COALESCE(payment_approval_status, 'approved') = 'approved'
                  AND date(COALESCE(appointment_date, created_at)) >= ?
                  AND date(COALESCE(appointment_date, created_at)) <= ?
            ");
            $mRevStmt->execute([$mStart, $mEnd]);
            $mRev = (float)$mRevStmt->fetchColumn();
            $invoicePayments->execute([$mStart, $mEnd]);
            $mRev += (float)$invoicePayments->fetchColumn() / 100;

            $mExpStmt = $pdo->prepare("
                SELECT COALESCE(SUM(amount + COALESCE(transaction_cost, 0)), 0)
                FROM accounting_expenses
                WHERE status = 'approved' AND $isOpCond AND expense_date >= ? AND expense_date <= ?
            ");
            $mExpStmt->execute([$mStart, $mEnd]);
            $mExp = (float)$mExpStmt->fetchColumn();
            $purchTxStmt->execute([$mStart, $mEnd]);
            $mPurchTx = $purchTxStmt->fetch();
            $mExp += ((float)($mPurchTx['tx_cents'] ?? 0) / 100);

            $monthlyTrend[] = [
                'month' => $mLabel,
                'revenue' => $mRev,
                'expenses' => $mExp,
                'net_profit' => $mRev - $mExp
            ];
        }

        // E. CAPITAL & EQUITY SHARES REALIZATION (Cumulative across all approved capital/investment entries)
        $capCond = "(COALESCE(is_capital_share, 0) = 1 OR COALESCE(entry_kind, 'expense') = 'investment' OR COALESCE(paid_by_type, 'company') = 'staff_capital' OR category_group = 'capital')";
        $capTotals = $pdo->query("
            SELECT
                COALESCE(SUM(CASE WHEN status = 'approved' AND $capCond THEN amount ELSE 0 END), 0) AS total_capital_pool,
                COALESCE(SUM(CASE WHEN status = 'approved' AND COALESCE(entry_kind, 'expense') = 'investment' THEN amount ELSE 0 END), 0) AS starting_investments_total,
                COALESCE(SUM(CASE WHEN status = 'approved' AND COALESCE(entry_kind, 'expense') = 'product_purchase' THEN amount ELSE 0 END), 0) AS product_purchases_total,
                COALESCE(SUM(CASE WHEN status = 'approved' AND COALESCE(entry_kind, 'expense') = 'product_purchase' AND $capCond THEN amount ELSE 0 END), 0) AS product_purchases_capital
            FROM accounting_expenses
        ")->fetch() ?: [];

        $capTotals['product_purchases_total'] += (float)$pdo->query(
            'SELECT COALESCE(SUM(total_cents), 0) FROM workspace_orders WHERE is_purchase = 1 AND received_at IS NOT NULL'
        )->fetchColumn() / 100;
        $totalCapitalPool = (float)($capTotals['total_capital_pool'] ?? 0);
        $shRows = $pdo->query("
            SELECT
                COALESCE(NULLIF(TRIM(paid_by_staff_name), ''), recorded_by_name, 'Company / Unassigned') AS contributor_name,
                MAX(paid_by_staff_id) AS staff_id,
                COUNT(*) AS entries_count,
                COALESCE(SUM(amount), 0) AS capital_amount,
                COALESCE(SUM(CASE WHEN COALESCE(entry_kind, 'expense') = 'investment' THEN amount ELSE 0 END), 0) AS starting_investment_amt,
                COALESCE(SUM(CASE WHEN COALESCE(entry_kind, 'expense') = 'product_purchase' THEN amount ELSE 0 END), 0) AS product_purchase_amt
            FROM accounting_expenses
            WHERE status = 'approved' AND $capCond
            GROUP BY LOWER(COALESCE(NULLIF(TRIM(paid_by_staff_name), ''), recorded_by_name, 'Company / Unassigned'))
            ORDER BY capital_amount DESC
        ")->fetchAll() ?: [];

        $shareholders = [];
        foreach ($shRows as $sr) {
            $amt = (float)$sr['capital_amount'];
            $pct = ($totalCapitalPool > 0) ? round(($amt / $totalCapitalPool) * 100, 2) : 0.0;
            $realizedShare = ($netProfit > 0 && $pct > 0) ? round($netProfit * ($pct / 100), 2) : 0.0;
            $shareholders[] = [
                'contributor_name' => $sr['contributor_name'],
                'staff_id' => $sr['staff_id'] ? (int)$sr['staff_id'] : null,
                'entries_count' => (int)$sr['entries_count'],
                'capital_amount' => $amt,
                'starting_investment_amt' => (float)$sr['starting_investment_amt'],
                'product_purchase_amt' => (float)$sr['product_purchase_amt'],
                'share_pct' => $pct,
                'realized_profit_share' => $realizedShare
            ];
        }

        // F. STAFF REIMBURSEMENTS SUMMARY (All approved staff-paid-to-reimburse entries)
        $reimbTotals = $pdo->query("
            SELECT
                COALESCE(SUM(CASE WHEN status = 'approved' AND paid_by_type = 'staff_reimburse' AND COALESCE(reimbursement_status, 'unreimbursed') = 'unreimbursed' THEN amount ELSE 0 END), 0) AS total_owed,
                COUNT(CASE WHEN status = 'approved' AND paid_by_type = 'staff_reimburse' AND COALESCE(reimbursement_status, 'unreimbursed') = 'unreimbursed' THEN 1 END) AS unreimbursed_count,
                COALESCE(SUM(CASE WHEN status = 'approved' AND paid_by_type = 'staff_reimburse' AND reimbursement_status = 'reimbursed' THEN amount ELSE 0 END), 0) AS total_reimbursed
            FROM accounting_expenses
        ")->fetch() ?: [];

        $reimbByStaff = $pdo->query("
            SELECT
                COALESCE(NULLIF(TRIM(paid_by_staff_name), ''), recorded_by_name, 'Staff') AS staff_name,
                MAX(paid_by_staff_id) AS staff_id,
                COUNT(CASE WHEN COALESCE(reimbursement_status, 'unreimbursed') = 'unreimbursed' THEN 1 END) AS unreimbursed_count,
                COALESCE(SUM(CASE WHEN COALESCE(reimbursement_status, 'unreimbursed') = 'unreimbursed' THEN amount ELSE 0 END), 0) AS owed_amount,
                COALESCE(SUM(CASE WHEN reimbursement_status = 'reimbursed' THEN amount ELSE 0 END), 0) AS reimbursed_amount
            FROM accounting_expenses
            WHERE status = 'approved' AND paid_by_type = 'staff_reimburse'
            GROUP BY LOWER(COALESCE(NULLIF(TRIM(paid_by_staff_name), ''), recorded_by_name, 'Staff'))
            ORDER BY owed_amount DESC, reimbursed_amount DESC
        ")->fetchAll() ?: [];

        $pnl = [
            'period_label' => $periodLabel,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'total_bookings' => (int)($rev['total_bookings'] ?? 0),
            'total_invoices' => (int)$invoiced['invoice_count'],
            'total_unbilled_orders' => (int)($unbilledOrders['order_count'] ?? 0),
            'gross_billed_revenue' => $grossBilled,
            'collected_revenue' => $collectedRev,
            'unpaid_receivables' => $receivables,
            'booking_commissions' => $bookingCommissions,
            'cogs_expenses' => $cogsExp,
            'gross_profit' => $grossProfit,
            'gross_margin_pct' => $grossMarginPct,
            'marketing_expenses' => $marketingExp,
            'payroll_expenses' => $payrollExp,
            'equipment_expenses' => $equipmentExp,
            'operating_expenses' => $operatingExp,
            'transaction_charges' => $txCharges,
            'total_opex' => $totalOpex,
            'total_approved_expenses' => $totalApprovedExp,
            'total_pending_expenses' => $totalPendingExp,
            'pending_count' => $pendingCount,
            'period_capital_investments' => $periodCapitalInv,
            'net_profit' => $netProfit,
            'net_profit_after_commissions' => $netProfitAfterCommissions,
            'net_margin_pct' => $netMarginPct,
            'is_profitable' => ($netProfit >= 0),
            'breakdown_by_type' => $byType,
            'monthly_trend' => $monthlyTrend,
            'capital_summary' => [
                'total_capital_pool' => $totalCapitalPool,
                'starting_investments_total' => (float)($capTotals['starting_investments_total'] ?? 0),
                'product_purchases_total' => (float)($capTotals['product_purchases_total'] ?? 0),
                'product_purchases_capital' => (float)($capTotals['product_purchases_capital'] ?? 0),
                'shareholders' => $shareholders
            ],
            'reimbursements_summary' => [
                'total_owed' => (float)($reimbTotals['total_owed'] ?? 0),
                'unreimbursed_count' => (int)($reimbTotals['unreimbursed_count'] ?? 0),
                'total_reimbursed' => (float)($reimbTotals['total_reimbursed'] ?? 0),
                'by_staff' => $reimbByStaff
            ]
        ];
    }

    sendJsonResponse([
        'success' => true,
        'permissions' => $permissions,
        'financial_lock' => Database::getFinancialLockState(),
        'category_groups' => EXPENSE_CATEGORY_GROUPS,
        'staff_list' => $staffList,
        'period' => $period,
        'period_label' => $periodLabel,
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'expense_types' => $expenseTypes,
        'expenses' => $expenses,
        'my_stats' => $myStats,
        'pnl' => $pnl
    ]);
}

// -------------------------------------------------------------
// 2. RECORD NEW EXPENSE
// -------------------------------------------------------------
function saveExpenseAccount(PDO $pdo, int $id, array $data, bool $canApprove): void {
    if (!$canApprove || !array_key_exists('account_name', $data)) return;
    $account = trim((string)$data['account_name']);
    $pdo->prepare('DELETE FROM workspace_expense_funds WHERE expense_id = ?')->execute([$id]);
    if ($account !== '' && ($data['paid_by_type'] ?? 'company') === 'company') {
        $pdo->prepare('INSERT INTO workspace_expense_funds (expense_id,account_name) VALUES (?,?)')->execute([$id, mb_substr($account,0,150)]);
    }
}

if ($action === 'create_expense') {
    $typeId = intval($requestData['expense_type_id'] ?? 0);
    $amount = floatval($requestData['amount'] ?? 0);
    $expenseDate = trim($requestData['expense_date'] ?? date('Y-m-d'));
    $paymentMethod = trim($requestData['payment_method'] ?? 'mpesa');
    $referenceNo = trim($requestData['reference_no'] ?? '');
    $vendorPayee = trim($requestData['vendor_payee'] ?? '');
    $description = trim($requestData['description'] ?? '');
    $mpesaMessage = trim((string)($requestData['mpesa_message'] ?? ''));
    $txCost = isset($requestData['transaction_cost']) && $requestData['transaction_cost'] !== ''
        ? max(0.0, floatval($requestData['transaction_cost'])) : null;

    if ($mpesaMessage !== '') {
        $parsedMpesa = parseOutgoingMpesaMessage($mpesaMessage);
        if ($amount <= 0 && $parsedMpesa['amount'] > 0) $amount = $parsedMpesa['amount'];
        if ($txCost === null) $txCost = $parsedMpesa['transaction_cost'];
        if ($referenceNo === '' && $parsedMpesa['code'] !== '') $referenceNo = $parsedMpesa['code'];
        if ($vendorPayee === '' && $parsedMpesa['payee'] !== '') $vendorPayee = $parsedMpesa['payee'];
    }
    $txCost = $txCost ?? 0.0;

    if (strtolower($paymentMethod) === 'mpesa' && $mpesaMessage === '') {
        sendJsonResponse(['success' => false, 'error' => 'Please paste the M-Pesa confirmation message so amount used and transaction charges are recorded.'], 400);
    }

    if ($typeId <= 0 || $amount <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Please select an expense type and enter an amount greater than 0.'], 400);
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expenseDate)) {
        $expenseDate = date('Y-m-d');
    }

    // Lookup expense type
    $tStmt = $pdo->prepare("SELECT id, name, category_group, is_active FROM expense_types WHERE id = ?");
    $tStmt->execute([$typeId]);
    $expType = $tStmt->fetch();
    if (!$expType) {
        sendJsonResponse(['success' => false, 'error' => 'Selected expense type does not exist.'], 404);
    }
    if (!$expType['is_active']) {
        sendJsonResponse(['success' => false, 'error' => 'Selected expense type is deactivated.'], 400);
    }

    $capFields = normalizeExpenseCapitalFields($requestData, $expType, $authUser, $pdo);
    $refPrefix = $capFields['entry_kind'] === 'investment' ? 'CAP-' : ($capFields['entry_kind'] === 'product_purchase' ? 'PUR-' : 'EXP-');
    $expenseRef = $refPrefix . date('Ymd') . '-' . strtoupper(substr(md5(uniqid('', true)), 0, 4));

    // Access level approval logic: Admin & Manager auto-approve; field staff submit as pending
    if ($canApprove) {
        $status = 'approved';
        $approvedBy = (int)$authUser['id'];
        $approvedByName = $authUser['name'];
        $approvedAt = date('Y-m-d H:i:s');
    } else {
        $status = 'pending';
        $approvedBy = null;
        $approvedByName = null;
        $approvedAt = null;
    }

    $pdo->beginTransaction();
    $ins = $pdo->prepare("
        INSERT INTO accounting_expenses (
            expense_ref, expense_type_id, expense_type_name, category_group,
            entry_kind, is_capital_share, paid_by_type, paid_by_staff_id, paid_by_staff_name, reimbursement_status,
            amount, transaction_cost, mpesa_message, expense_date, payment_method, reference_no, vendor_payee,
            description, status, recorded_by, recorded_by_name,
            approved_by, approved_by_name, approved_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $ins->execute([
        $expenseRef, $expType['id'], $expType['name'], $expType['category_group'],
        $capFields['entry_kind'], $capFields['is_capital_share'], $capFields['paid_by_type'],
        $capFields['paid_by_staff_id'], $capFields['paid_by_staff_name'], $capFields['reimbursement_status'],
        $amount, $txCost, $mpesaMessage, $expenseDate, $paymentMethod, $referenceNo, $vendorPayee,
        $description, $status, (int)$authUser['id'], $authUser['name'],
        $approvedBy, $approvedByName, $approvedAt
    ]);

    $expenseId = (int)$pdo->lastInsertId();
    saveExpenseAccount($pdo, $expenseId, $requestData, $canApprove);
    $pdo->commit();
    $kindLabel = $capFields['is_capital_share'] ? 'Capital / Investment entry' : ($capFields['entry_kind'] === 'product_purchase' ? 'Product Purchase' : 'Expense');
    $msg = ($status === 'approved')
        ? "{$kindLabel} {$expenseRef} (KES " . number_format($amount, 2) . ") recorded" . ($capFields['is_capital_share'] ? ' and credited toward Capital & Shares.' : ' and posted to P&L.')
        : "{$kindLabel} {$expenseRef} (KES " . number_format($amount, 2) . ") submitted as PENDING for Manager/Admin approval.";

    sendJsonResponse([
        'success' => true,
        'message' => $msg,
        'expense_ref' => $expenseRef,
        'id' => $expenseId,
        'status' => $status
    ]);
}

// -------------------------------------------------------------
// 3. APPROVE OR REJECT EXPENSE (Admin & Manager Only)
// -------------------------------------------------------------
if ($action === 'update_expense_status') {
    if (!$canApprove) {
        sendJsonResponse(['success' => false, 'error' => 'Access Denied: Only Manager or App Admin can approve or reject expenses.'], 403);
    }

    $id = intval($requestData['id'] ?? 0);
    $newStatus = trim($requestData['status'] ?? '');

    if ($id <= 0 || !in_array($newStatus, ['approved', 'rejected', 'pending'])) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid expense ID or status.'], 400);
    }

    $upd = $pdo->prepare("
        UPDATE accounting_expenses
        SET status = ?, approved_by = ?, approved_by_name = ?, approved_at = CURRENT_TIMESTAMP
        WHERE id = ? AND status = 'pending'
    ");
    $upd->execute([$newStatus, (int)$authUser['id'], $authUser['name'], $id]);
    if (!$upd->rowCount()) {
        sendJsonResponse(['success' => false, 'error' => 'Only pending expenses can be reviewed.'], 409);
    }

    sendJsonResponse([
        'success' => true,
        'message' => 'Expense status updated to ' . strtoupper($newStatus) . '.'
    ]);
}

// -------------------------------------------------------------
// 3b. EDIT EXPENSE RECORD (Requires Admin Financial Unlock + Audit Log)
// -------------------------------------------------------------
if ($action === 'update_expense') {
    if (!$canApprove) {
        sendJsonResponse(['success' => false, 'error' => 'Access Denied: Only Manager or App Admin can edit expense records.'], 403);
    }
    if (!Database::isFinancialEditingUnlocked() && !expenseUnlocked($pdo, (int)($requestData['id'] ?? 0))) {
        sendJsonResponse([
            'success' => false,
            'financial_locked' => true,
            'error' => 'Financial records are LOCKED. App Admin must unlock financial records before editing expenses.'
        ], 403);
    }

    $id = intval($requestData['id'] ?? 0);
    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid expense ID.'], 400);
    }

    $chk = $pdo->prepare("SELECT * FROM accounting_expenses WHERE id = ?");
    $chk->execute([$id]);
    $existing = $chk->fetch();
    if (!$existing) {
        sendJsonResponse(['success' => false, 'error' => 'Expense record not found.'], 404);
    }

    $expenseTypeId = intval($requestData['expense_type_id'] ?? $existing['expense_type_id']);
    $amount = floatval($requestData['amount'] ?? $existing['amount']);
    $expenseDate = trim((string)($requestData['expense_date'] ?? $existing['expense_date']));
    $paymentMethod = trim((string)($requestData['payment_method'] ?? $existing['payment_method']));
    $referenceNo = trim((string)($requestData['reference_no'] ?? ($existing['reference_no'] ?? '')));
    $vendorPayee = trim((string)($requestData['vendor_payee'] ?? ($existing['vendor_payee'] ?? '')));
    $description = trim((string)($requestData['description'] ?? ($existing['description'] ?? '')));
    $reason = trim((string)($requestData['edit_reason'] ?? ''));

    if ($amount <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Expense amount must be greater than KES 0.'], 400);
    }

    $tStmt = $pdo->prepare("SELECT id, name, category_group FROM expense_types WHERE id = ?");
    $tStmt->execute([$expenseTypeId]);
    $expType = $tStmt->fetch();
    if (!$expType) {
        sendJsonResponse(['success' => false, 'error' => 'Selected expense type does not exist.'], 404);
    }

    $capFields = normalizeExpenseCapitalFields($requestData, $expType, $authUser, $pdo, $existing);
    $mpesaMessage = array_key_exists('mpesa_message', $requestData)
        ? trim((string)$requestData['mpesa_message'])
        : (string)($existing['mpesa_message'] ?? '');
    $txCost = array_key_exists('transaction_cost', $requestData) && $requestData['transaction_cost'] !== ''
        ? max(0.0, floatval($requestData['transaction_cost']))
        : (float)($existing['transaction_cost'] ?? 0);
    if ($mpesaMessage !== '' && (!array_key_exists('transaction_cost', $requestData) || $requestData['transaction_cost'] === '')) {
        $parsedMpesa = parseOutgoingMpesaMessage($mpesaMessage);
        if ($parsedMpesa['transaction_cost'] > 0) $txCost = $parsedMpesa['transaction_cost'];
    }

    $newVals = [
        'expense_type_name' => $expType['name'],
        'category_group' => $expType['category_group'],
        'entry_kind' => $capFields['entry_kind'],
        'is_capital_share' => $capFields['is_capital_share'],
        'paid_by_type' => $capFields['paid_by_type'],
        'paid_by_staff_name' => $capFields['paid_by_staff_name'] ?? '',
        'reimbursement_status' => $capFields['reimbursement_status'],
        'amount' => $amount,
        'transaction_cost' => $txCost,
        'mpesa_message' => $mpesaMessage,
        'expense_date' => $expenseDate,
        'payment_method' => $paymentMethod,
        'reference_no' => $referenceNo,
        'vendor_payee' => $vendorPayee,
        'description' => $description
    ];

    $pdo->beginTransaction();
    consumeExpenseUnlock($pdo, $id);
    $active = $pdo->prepare("SELECT id FROM accounting_expenses WHERE id = ? AND status != 'cancelled'" .
        ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
    $active->execute([$id]);
    if (!$active->fetchColumn()) {
        $pdo->rollBack();
        sendJsonResponse(['success' => false, 'error' => 'Cancelled expenses cannot be edited.'], 409);
    }
    $diffs = Database::logChange('expense', $id, $existing['expense_ref'], 'edit_expense', $authUser, $existing, $newVals, $reason);

    $pdo->prepare("
        UPDATE accounting_expenses
        SET expense_type_id = ?, expense_type_name = ?, category_group = ?,
            entry_kind = ?, is_capital_share = ?, paid_by_type = ?, paid_by_staff_id = ?, paid_by_staff_name = ?, reimbursement_status = ?,
            amount = ?, transaction_cost = ?, mpesa_message = ?, expense_date = ?, payment_method = ?, reference_no = ?, vendor_payee = ?, description = ?
        WHERE id = ?
    ")->execute([
        $expType['id'], $expType['name'], $expType['category_group'],
        $capFields['entry_kind'], $capFields['is_capital_share'], $capFields['paid_by_type'],
        $capFields['paid_by_staff_id'], $capFields['paid_by_staff_name'], $capFields['reimbursement_status'],
        $amount, $txCost, $mpesaMessage, $expenseDate, $paymentMethod, $referenceNo, $vendorPayee, $description, $id
    ]);
    saveExpenseAccount($pdo, $id, $requestData, $canApprove);
    $pdo->commit();

    sendJsonResponse([
        'success' => true,
        'message' => count($diffs) > 0
            ? "Expense {$existing['expense_ref']} updated and " . count($diffs) . " change(s) logged."
            : 'No changes detected.',
        'changes_count' => count($diffs)
    ]);
}

// -------------------------------------------------------------
// 3c. CANCEL / RESTORE EXPENSE ENTRY (With Financial Lock & Audit Log)
// -------------------------------------------------------------
if ($action === 'cancel_expense' || $action === 'restore_expense') {
    $id = intval($requestData['id'] ?? 0);
    $reason = trim((string)($requestData['reason'] ?? ''));
    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid expense ID.'], 400);
    }

    $chk = $pdo->prepare("SELECT * FROM accounting_expenses WHERE id = ?");
    $chk->execute([$id]);
    $row = $chk->fetch();
    if (!$row) {
        sendJsonResponse(['success' => false, 'error' => 'Expense record not found.'], 404);
    }

    $isCancel = ($action === 'cancel_expense');
    $newStatus = $isCancel ? 'cancelled' : 'pending';

    if ($isCancel && $row['status'] === 'approved') {
        if (!$canApprove) {
            sendJsonResponse(['success' => false, 'error' => 'Only Manager or App Admin can cancel an approved expense.'], 403);
        }
        if (!Database::isFinancialEditingUnlocked() && !expenseUnlocked($pdo, (int)($requestData['id'] ?? 0))) {
            sendJsonResponse([
                'success' => false,
                'financial_locked' => true,
                'error' => 'Financial records are LOCKED. App Admin must unlock financial records before cancelling an approved expense.'
            ], 403);
        }
    } elseif (!$canApprove && (int)$row['recorded_by'] !== (int)$authUser['id']) {
        sendJsonResponse(['success' => false, 'error' => 'Access Denied: You can only cancel or restore your own expense entries.'], 403);
    }

    if ($isCancel === ($row['status'] === 'cancelled')) {
        sendJsonResponse(['success' => false, 'error' => 'Expense status changed. Reload it.'], 409);
    }
    $pdo->beginTransaction();
    if ($isCancel && $row['status'] === 'approved') consumeExpenseUnlock($pdo, $id);
    else $pdo->prepare('DELETE FROM workspace_expense_unlocks WHERE expense_id = ?')->execute([$id]);
    $change = $pdo->prepare("UPDATE accounting_expenses SET status = ? WHERE id = ? AND status = ?");
    $change->execute([$newStatus, $id, $row['status']]);
    if (!$change->rowCount()) {
        $pdo->rollBack();
        sendJsonResponse(['success' => false, 'error' => 'Reload this expense before continuing.'], 409);
    }
    $pdo->commit();

    Database::logChange(
        'expense',
        $id,
        $row['expense_ref'] . ' (' . $row['expense_type_name'] . ')',
        $action,
        $authUser,
        ['status' => $row['status'], 'amount' => $row['amount']],
        ['status' => $newStatus, 'amount' => $row['amount']],
        $reason !== '' ? $reason : ($isCancel ? 'Expense entry cancelled' : 'Expense restored to pending')
    );

    sendJsonResponse([
        'success' => true,
        'message' => $isCancel
            ? "Expense {$row['expense_ref']} has been CANCELLED and removed from P&L totals."
            : "Expense {$row['expense_ref']} restored to PENDING."
    ]);
}

// -------------------------------------------------------------
// 3d. MARK STAFF-PAID EXPENSE AS REIMBURSED BY COMPANY (Manager / Admin)
// -------------------------------------------------------------
if ($action === 'mark_reimbursed') {
    if (!$canApprove) {
        sendJsonResponse(['success' => false, 'error' => 'Access Denied: Only Manager or App Admin can mark staff expenses as reimbursed.'], 403);
    }
    $id = intval($requestData['id'] ?? 0);
    $newReimb = strtolower(trim((string)($requestData['reimbursement_status'] ?? 'reimbursed')));
    $reason = trim((string)($requestData['reason'] ?? ''));

    if ($id <= 0 || !in_array($newReimb, ['reimbursed', 'unreimbursed'])) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid expense ID or reimbursement status.'], 400);
    }

    $chk = $pdo->prepare("SELECT * FROM accounting_expenses WHERE id = ?");
    $chk->execute([$id]);
    $row = $chk->fetch();
    if (!$row) {
        sendJsonResponse(['success' => false, 'error' => 'Expense record not found.'], 404);
    }
    if (($row['paid_by_type'] ?? 'company') !== 'staff_reimburse') {
        sendJsonResponse(['success' => false, 'error' => 'Only Staff-Paid (To Be Reimbursed) expenses can be marked reimbursed.'], 400);
    }
    if ($newReimb === 'unreimbursed' && !Database::isFinancialEditingUnlocked()) {
        sendJsonResponse([
            'success' => false,
            'financial_locked' => true,
            'error' => 'Financial records are LOCKED. App Admin must unlock financial records before reversing a reimbursement.'
        ], 403);
    }

    $pdo->prepare("
        UPDATE accounting_expenses
        SET reimbursement_status = ?,
            reimbursed_at = ?,
            reimbursed_by_name = ?
        WHERE id = ?
    ")->execute([
        $newReimb,
        $newReimb === 'reimbursed' ? date('Y-m-d H:i:s') : null,
        $newReimb === 'reimbursed' ? $authUser['name'] : null,
        $id
    ]);

    Database::logChange(
        'expense',
        $id,
        $row['expense_ref'] . ' (' . ($row['paid_by_staff_name'] ?? 'Staff') . ')',
        'mark_reimbursed',
        $authUser,
        ['reimbursement_status' => $row['reimbursement_status'] ?? 'unreimbursed'],
        ['reimbursement_status' => $newReimb],
        $reason !== '' ? $reason : ($newReimb === 'reimbursed' ? 'Reimbursed to staff by company' : 'Reimbursement reversed')
    );

    sendJsonResponse([
        'success' => true,
        'message' => $newReimb === 'reimbursed'
            ? "Expense {$row['expense_ref']} marked as REIMBURSED to " . ($row['paid_by_staff_name'] ?: 'Staff') . "."
            : "Reimbursement for {$row['expense_ref']} reverted to UNREIMBURSED."
    ]);
}

// -------------------------------------------------------------
// 4. DELETE EXPENSE (Strict Access Level & Financial Lock Enforcement)
// -------------------------------------------------------------
if ($action === 'delete_expense') {
    $id = intval($requestData['id'] ?? 0);
    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid expense ID.'], 400);
    }

    $chk = $pdo->prepare("SELECT id, status, recorded_by, expense_ref, amount FROM accounting_expenses WHERE id = ?");
    $chk->execute([$id]);
    $row = $chk->fetch();

    if (!$row) {
        sendJsonResponse(['success' => false, 'error' => 'Expense record not found.'], 404);
    }

    if ($row['status'] === 'approved' && !Database::isFinancialEditingUnlocked()) {
        sendJsonResponse([
            'success' => false,
            'financial_locked' => true,
            'error' => 'Financial records are LOCKED. App Admin must unlock financial records before deleting approved expenses.'
        ], 403);
    }

    if ($accessLevel === 'submit_only') {
        if ((int)$row['recorded_by'] !== (int)$authUser['id'] || $row['status'] !== 'pending') {
            sendJsonResponse(['success' => false, 'error' => 'Access Denied: You can only delete your own pending expense claims.'], 403);
        }
    } elseif ($accessLevel === 'manager') {
        if ($row['status'] === 'approved') {
            sendJsonResponse(['success' => false, 'error' => 'Audit Lock: Only App Admin Leoivard Ongule can delete approved accounting records.'], 403);
        }
    }

    $del = $pdo->prepare("DELETE FROM accounting_expenses WHERE id = ?");
    $del->execute([$id]);

    sendJsonResponse([
        'success' => true,
        'message' => "Expense {$row['expense_ref']} deleted."
    ]);
}

// -------------------------------------------------------------
// 5. CREATE CUSTOM EXPENSE TYPE (Admin & Manager Only)
// -------------------------------------------------------------
if ($action === 'create_expense_type') {
    if (!$canManageTypes) {
        sendJsonResponse(['success' => false, 'error' => 'Access Denied: Only Manager or App Admin can create expense types.'], 403);
    }

    $name = trim($requestData['name'] ?? '');
    $categoryGroup = trim($requestData['category_group'] ?? 'operating');
    $description = trim($requestData['description'] ?? '');

    if (empty($name)) {
        sendJsonResponse(['success' => false, 'error' => 'Expense type name is required.'], 400);
    }
    if (!array_key_exists($categoryGroup, EXPENSE_CATEGORY_GROUPS)) {
        $categoryGroup = 'operating';
    }

    $chk = $pdo->prepare("SELECT id FROM expense_types WHERE LOWER(name) = LOWER(?)");
    $chk->execute([$name]);
    if ($chk->fetch()) {
        sendJsonResponse(['success' => false, 'error' => "Expense type '{$name}' already exists."], 409);
    }

    $ins = $pdo->prepare("INSERT INTO expense_types (name, category_group, description, is_active, created_by) VALUES (?, ?, ?, 1, ?)");
    $ins->execute([$name, $categoryGroup, $description, (int)$authUser['id']]);

    sendJsonResponse([
        'success' => true,
        'message' => "Expense type '{$name}' created successfully."
    ]);
}

// -------------------------------------------------------------
// 6. ACTIVATE / DEACTIVATE EXPENSE TYPE (App Admin Only)
// -------------------------------------------------------------
if ($action === 'toggle_expense_type') {
    if (!$canToggleTypes) {
        sendJsonResponse(['success' => false, 'error' => 'Access Denied: Only App Admin can activate or deactivate expense types.'], 403);
    }

    $id = intval($requestData['id'] ?? 0);
    $isActive = intval($requestData['is_active'] ?? 1) ? 1 : 0;

    if ($id <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid expense type ID.'], 400);
    }

    $upd = $pdo->prepare("UPDATE expense_types SET is_active = ? WHERE id = ?");
    $upd->execute([$isActive, $id]);

    sendJsonResponse([
        'success' => true,
        'message' => $isActive ? 'Expense type activated.' : 'Expense type deactivated.'
    ]);
}

// -------------------------------------------------------------
// 7. EXPORT P&L AND EXPENSE LEDGER CSV (Admin & Manager Only)
// -------------------------------------------------------------
if ($action === 'export_csv') {
    if (!$canExport) {
        http_response_code(403);
        die('Access Denied: Only Manager or App Admin can export financial reports.');
    }

    $period = $_GET['period'] ?? 'this_month';
    [$dateFrom, $dateTo, $periodLabel] = resolveAccountingDateRange($period, $_GET['from'] ?? null, $_GET['to'] ?? null);

    $stmt = $pdo->prepare("
        SELECT expense_date, expense_ref, expense_type_name, category_group, entry_kind, is_capital_share, paid_by_type, paid_by_staff_name, reimbursement_status, vendor_payee, payment_method, reference_no, amount, status, recorded_by_name, approved_by_name, description
        FROM accounting_expenses
        WHERE expense_date >= ? AND expense_date <= ?
        ORDER BY expense_date DESC, id DESC
    ");
    $stmt->execute([$dateFrom, $dateTo]);
    $rows = $stmt->fetchAll();

    $filename = 'lasertag_accounting_expenses_' . $period . '_' . date('Ymd') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    fputcsv($out, ['LaserTag Pro Kenya - Accounting, Capital & Expense Ledger', $periodLabel]);
    fputcsv($out, []);
    fputcsv($out, ['Date', 'Ref', 'Expense Type', 'Category Group', 'Entry Kind', 'Counts Toward Shares', 'Paid By', 'Staff Who Paid', 'Reimbursement', 'Vendor/Payee', 'Payment Method', 'M-Pesa/Ref No', 'Amount (KES)', 'Status', 'Recorded By', 'Approved By', 'Notes']);

    foreach ($rows as $r) {
        $paidByLabel = ($r['paid_by_type'] === 'staff_reimburse') ? 'Staff Paid (To Reimburse)' : (($r['paid_by_type'] === 'staff_capital') ? 'Staff Capital / Shares' : 'Company Paid');
        fputcsv($out, [
            $r['expense_date'],
            $r['expense_ref'],
            $r['expense_type_name'],
            EXPENSE_CATEGORY_GROUPS[$r['category_group']] ?? $r['category_group'],
            strtoupper($r['entry_kind'] ?? 'expense'),
            !empty($r['is_capital_share']) ? 'YES' : 'NO',
            $paidByLabel,
            $r['paid_by_staff_name'] ?? '',
            strtoupper($r['reimbursement_status'] ?? 'not_applicable'),
            $r['vendor_payee'],
            strtoupper($r['payment_method']),
            $r['reference_no'],
            number_format((float)$r['amount'], 2, '.', ''),
            strtoupper($r['status']),
            $r['recorded_by_name'],
            $r['approved_by_name'],
            $r['description']
        ]);
    }
    fclose($out);
    exit;
}

sendJsonResponse(['success' => false, 'error' => 'Invalid accounting action.'], 400);
