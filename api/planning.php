<?php
function planningTime($raw): DateTimeImmutable {
    $value = workspaceText($raw, 16, 'date and time', true);
    $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone('Africa/Nairobi'));
    workspaceRequire($time && $time->format('Y-m-d\TH:i') === $value, 'Choose a valid date and time.');
    return $time;
}

function saveFieldPlan(PDO $pdo, int $owner, int $id, array $input): int {
    $destination = workspaceText($input['destination'] ?? '', 150, 'destination', true);
    $notes = workspaceText($input['notes'] ?? '', 500, 'work notes');
    $start = planningTime($input['departure'] ?? '');
    $end = planningTime($input['return_home'] ?? '');
    workspaceRequire($end > $start, 'Return home must be after departure. For overnight work select the following date.');
    $mode = $input['lunch_mode'] ?? 'auto';
    workspaceRequire(in_array($mode, ['auto','include','none'], true), 'Select a lunch option.');
    // Each local calendar day contributes at most one lunch.
    $days = (int)$start->setTime(0,0)->diff($end->setTime(0,0))->days;
    $meals = max(0, $days + 1 - (int)($start->format('H:i') >= '14:00') - (int)($end->format('H:i') <= '12:00'));
    $lunch = ($mode === 'auto' ? $meals : (int)($mode === 'include')) * 10000;
    $legs = $input['legs'] ?? [];
    workspaceRequire(is_array($legs) && count($legs) <= 50, 'List up to 50 transport costs.');
    $total = 0;
    $items = [];
    foreach ($legs as $leg) {
        workspaceRequire(is_array($leg), 'Invalid transport item.');
        $label = workspaceText($leg['label'] ?? '', 150, 'transport description', true);
        $cents = workspaceUnits($leg['amount'] ?? '', 2, 'fare');
        $items[] = ['label'=>$label, 'cents'=>$cents];
        $total += $cents;
    }
    $values = [$destination, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'),
        json_encode($items, JSON_THROW_ON_ERROR), $total, $lunch, $mode, $notes];
    if ($id) {
        $stmt = workspaceQuery($pdo, 'UPDATE workspace_field_plans SET destination=?, departure=?, return_home=?, legs=?,
            transport_cents=?, lunch_cents=?, lunch_mode=?, notes=?, version=version+1
            WHERE id=? AND employee_id=? AND version=? AND cancelled_at IS NULL',
            array_merge($values, [$id, $owner, (int)($input['version'] ?? 0)]));
        workspaceRequire($stmt->rowCount() === 1, 'Only the owner can edit a current plan. Reopen it to check for changes.', 409);
        return $id;
    }
    workspaceQuery($pdo, 'INSERT INTO workspace_field_plans (destination, departure, return_home, legs, transport_cents,
        lunch_cents, lunch_mode, notes, employee_id) VALUES (?,?,?,?,?,?,?,?,?)', array_merge($values, [$owner]));
    return (int)$pdo->lastInsertId();
}

function parseOutgoingMpesaMessage(string $msg): array {
    $text = trim($msg);
    $code = '';
    if (preg_match('/\b([A-Z0-9]{10})\b\s+Confirmed/i', $text, $m)) {
        $code = strtoupper($m[1]);
    } elseif (preg_match('/\b([A-Z]{2}[A-Z0-9]{8})\b/', $text, $m)) {
        $code = strtoupper($m[1]);
    }
    $amount = 0.0;
    if (preg_match('/Ksh\s*([0-9,]+(?:\.[0-9]{1,2})?)/i', $text, $m)) {
        $amount = floatval(str_replace(',', '', $m[1]));
    }
    $txCost = 0.0;
    if (preg_match('/Transaction\s+cost[,:\s]*Ksh\s*([0-9,]+(?:\.[0-9]{1,2})?)/i', $text, $m)) {
        $txCost = floatval(str_replace(',', '', $m[1]));
    }
    $payee = '';
    if (preg_match('/(?:sent|paid)\s+to\s+(.+?)(?:\s+on\s+\d|\.\s+on\s+\d|\.\s*New\s+M-?PESA|$)/i', $text, $m)) {
        $payee = trim(preg_replace('/\s+/', ' ', $m[1]), " .");
    } elseif (preg_match('/Withdraw\s+Ksh[0-9,.]+\s+from\s+(.+?)(?:\s+New\s+M-?PESA|$)/i', $text, $m)) {
        $payee = trim(preg_replace('/\s+/', ' ', $m[1]), " .");
    }
    $date = '';
    if (preg_match('/\bon\s+(\d{1,2})\/(\d{1,2})\/(\d{2,4})\b/i', $text, $m)) {
        $yr = strlen($m[3]) === 2 ? ('20' . $m[3]) : $m[3];
        $date = sprintf('%04d-%02d-%02d', (int)$yr, (int)$m[2], (int)$m[1]);
    }
    return [
        'code' => $code,
        'amount' => $amount,
        'transaction_cost' => $txCost,
        'payee' => $payee,
        'date' => $date
    ];
}

function cashAccounts(): array {
    return json_decode(Database::getSetting('workspace_cash_accounts', '{}'), true) ?: [];
}

function spendingPlan(PDO $pdo): array {
    $today = new DateTimeImmutable('today', new DateTimeZone('Africa/Nairobi'));
    $from = $today->modify('-30 days')->format('Y-m-d');
    $until = $today->format('Y-m-d');
    $daily = workspaceQuery($pdo, "SELECT expense_date, ROUND(SUM(amount + COALESCE(transaction_cost, 0))*100) AS cents
        FROM accounting_expenses WHERE status='approved' AND COALESCE(entry_kind,'expense')='expense'
        AND COALESCE(is_capital_share,0)=0 AND category_group != 'capital' AND amount > 0
        AND expense_date >= ? AND expense_date < ? GROUP BY expense_date ORDER BY expense_date", [$from,$until])->fetchAll();
    $planned = workspaceQuery($pdo, 'SELECT COUNT(*) AS trips, COALESCE(SUM(transport_cents+lunch_cents),0) AS cents
        FROM workspace_field_plans WHERE cancelled_at IS NULL AND departure >= ? AND departure < ?',
        [$until, $today->modify('+7 days')->format('Y-m-d')])->fetch();
    $choices = $pdo->query("SELECT DISTINCT account_paid_to FROM workspace_invoice_payments p
        JOIN workspace_invoices i ON i.id=p.invoice_id JOIN workspace_orders o ON o.id=i.order_id
        WHERE o.is_purchase=0 AND i.cancelled_at IS NULL AND account_paid_to != '' ORDER BY account_paid_to")->fetchAll(PDO::FETCH_COLUMN);
    $stmtPreview = accountStatement($pdo, ['from' => '2000-01-01', 'to' => $today->format('Y-m-d')]);
    return ['accounts'=>cashAccounts(), 'choices'=>$choices, 'from'=>$from, 'through'=>$today->modify('-1 day')->format('Y-m-d'),
        'days'=>count($daily), 'cents'=>array_sum(array_column($daily,'cents')), 'planned'=>$planned,
        'account_balances'=>$stmtPreview['by_account'], 'account_summary'=>$stmtPreview['summary']];
}

function accountStatement(PDO $pdo, array $query = []): array {
    $tz = new DateTimeZone('Africa/Nairobi');
    $today = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
    $monthStart = (new DateTimeImmutable('first day of this month', $tz))->format('Y-m-d');

    $from = trim((string)($query['from'] ?? $monthStart));
    $to = trim((string)($query['to'] ?? $today));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = $monthStart;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to = $today;
    if ($from > $to) { $tmp = $from; $from = $to; $to = $tmp; }

    $accounts = cashAccounts();
    $opAcc = trim((string)($accounts['operational'] ?? ''));
    $resAcc = trim((string)($accounts['reserve'] ?? ''));

    $accountParam = trim((string)($query['account'] ?? ''));
    $resolvedAccount = $accountParam;
    $accountLabel = 'All Accounts';
    if ($accountParam === 'operational') {
        $resolvedAccount = $opAcc;
        $accountLabel = $opAcc !== '' ? "Operational ($opAcc)" : 'Operational Account';
    } elseif ($accountParam === 'reserve') {
        $resolvedAccount = $resAcc;
        $accountLabel = $resAcc !== '' ? "Reserve ($resAcc)" : 'Reserve Account';
    } elseif ($accountParam !== '') {
        $accountLabel = $accountParam;
    }
    $filterByAccount = ($resolvedAccount !== '');
    $acctLower = mb_strtolower($resolvedAccount);

    // 1. Individual Workspace Customer Invoices in date range
    $invRows = workspaceQuery($pdo, "
        SELECT i.id, i.order_id, i.billing_details, i.total_cents, i.paid_cents, i.issued_at, i.cancelled_at,
               c.name AS contact_name, c.phone AS contact_phone,
               (SELECT COALESCE(GROUP_CONCAT(DISTINCT NULLIF(TRIM(p.account_paid_to), '')), '')
                FROM workspace_invoice_payments p WHERE p.invoice_id = i.id) AS accounts_used,
               (SELECT COALESCE(GROUP_CONCAT(DISTINCT p.method), '')
                FROM workspace_invoice_payments p WHERE p.invoice_id = i.id) AS methods_used
        FROM workspace_invoices i
        JOIN workspace_orders o ON o.id = i.order_id
        LEFT JOIN workspace_contacts c ON c.id = o.contact_id
        WHERE o.is_purchase = 0
          AND i.cancelled_at IS NULL
          AND date(i.issued_at) >= ?
          AND date(i.issued_at) <= ?
        ORDER BY i.issued_at ASC, i.id ASC
    ", [$from, $to])->fetchAll();

    $invoices = [];
    foreach ($invRows as $ir) {
        $billing = json_decode((string)$ir['billing_details'], true) ?: [];
        $custName = trim((string)($billing['name'] ?? $ir['contact_name'] ?? 'Customer'));
        $custPhone = trim((string)($billing['phone'] ?? $ir['contact_phone'] ?? ''));
        $accts = trim((string)($ir['accounts_used'] ?? ''));
        if ($filterByAccount && mb_stripos($accts, $resolvedAccount) === false) {
            continue;
        }
        $tot = (int)$ir['total_cents'];
        $pd = (int)$ir['paid_cents'];
        $bal = max(0, $tot - $pd);
        $invoices[] = [
            'source' => 'workspace_invoice',
            'ref' => 'INV-' . str_pad((string)$ir['id'], 4, '0', STR_PAD_LEFT),
            'date' => substr((string)$ir['issued_at'], 0, 10),
            'customer' => $custName,
            'phone' => $custPhone,
            'status' => $bal <= 0 ? 'Paid' : ($pd > 0 ? 'Partial' : 'Unpaid'),
            'total_cents' => $tot,
            'paid_cents' => $pd,
            'balance_cents' => $bal,
            'account' => $accts !== '' ? $accts : 'Unassigned',
            'method' => trim((string)($ir['methods_used'] ?? ''))
        ];
    }

    // 2. Individual Vehicle Tagging Bookings / Sales Invoices in date range
    $bkRows = workspaceQuery($pdo, "
        SELECT id, booking_ref, customer_name, customer_phone, vehicle_reg,
               total_amount, discount_amount, paid_amount, balance_amount,
               payment_approval_status, order_status, mpesa_code,
               date(COALESCE(appointment_date, created_at)) AS sale_date
        FROM sales_bookings
        WHERE order_status != 'cancelled'
          AND date(COALESCE(appointment_date, created_at)) >= ?
          AND date(COALESCE(appointment_date, created_at)) <= ?
        ORDER BY sale_date ASC, id ASC
    ", [$from, $to])->fetchAll();

    foreach ($bkRows as $br) {
        $pochiAcct = 'M-Pesa Pochi 0112831700';
        if ($filterByAccount && mb_stripos($pochiAcct, $resolvedAccount) === false) {
            continue;
        }
        $netCents = max(0, (int)round(((float)$br['total_amount'] - (float)$br['discount_amount']) * 100));
        $isApproved = (($br['payment_approval_status'] ?? 'approved') === 'approved');
        $paidCents = $isApproved ? (int)round((float)$br['paid_amount'] * 100) : 0;
        $balCents = max(0, $netCents - $paidCents);
        $invoices[] = [
            'source' => 'sales_booking',
            'ref' => (string)$br['booking_ref'],
            'date' => (string)$br['sale_date'],
            'customer' => trim((string)$br['customer_name']) . (!empty($br['vehicle_reg']) ? ' (' . $br['vehicle_reg'] . ')' : ''),
            'phone' => (string)($br['customer_phone'] ?? ''),
            'status' => $balCents <= 0 && $paidCents > 0 ? 'Paid' : ($paidCents > 0 ? 'Partial' : 'Unpaid'),
            'total_cents' => $netCents,
            'paid_cents' => $paidCents,
            'balance_cents' => $balCents,
            'account' => $pochiAcct,
            'method' => !empty($br['mpesa_code']) ? ('M-Pesa ' . $br['mpesa_code']) : 'M-Pesa'
        ];
    }

    // 2b. Confirmed Workspace Sales Orders not yet invoiced
    if (!$filterByAccount) {
        $unbilledRows = workspaceQuery($pdo, "
            SELECT o.id, o.total_cents, o.created_at, c.name AS contact_name, c.phone AS contact_phone
            FROM workspace_orders o
            LEFT JOIN workspace_contacts c ON c.id = o.contact_id
            WHERE o.is_purchase = 0
              AND o.status = 'confirmed'
              AND o.id NOT IN (SELECT order_id FROM workspace_invoices WHERE cancelled_at IS NULL)
              AND date(o.created_at) >= ?
              AND date(o.created_at) <= ?
            ORDER BY o.created_at ASC, o.id ASC
        ", [$from, $to])->fetchAll();
        foreach ($unbilledRows as $ur) {
            $tot = (int)$ur['total_cents'];
            $invoices[] = [
                'source' => 'workspace_order',
                'ref' => 'SO-' . str_pad((string)$ur['id'], 5, '0', STR_PAD_LEFT),
                'date' => substr((string)$ur['created_at'], 0, 10),
                'customer' => trim((string)($ur['contact_name'] ?? 'Customer')),
                'phone' => trim((string)($ur['contact_phone'] ?? '')),
                'status' => 'Uninvoiced',
                'total_cents' => $tot,
                'paid_cents' => 0,
                'balance_cents' => $tot,
                'account' => 'Pending Invoice',
                'method' => 'Sales Order'
            ];
        }
    }

    // 3. Individual Money-In & Supplier Money-Out Payments in date range
    $payRows = workspaceQuery($pdo, "
        SELECT p.id, p.invoice_id, p.amount_cents, COALESCE(p.transaction_cost_cents, 0) AS transaction_cost_cents,
               p.method, p.reference, p.paid_at, p.account_paid_to, p.payee,
               o.is_purchase, i.billing_details, c.name AS contact_name
        FROM workspace_invoice_payments p
        JOIN workspace_invoices i ON i.id = p.invoice_id
        JOIN workspace_orders o ON o.id = i.order_id
        LEFT JOIN workspace_contacts c ON c.id = o.contact_id
        WHERE i.cancelled_at IS NULL
          AND date(p.paid_at) >= ?
          AND date(p.paid_at) <= ?
        ORDER BY p.paid_at ASC, p.id ASC
    ", [$from, $to])->fetchAll();

    $ledger = [];
    foreach ($payRows as $pr) {
        $acct = trim((string)($pr['account_paid_to'] ?? ''));
        if ($filterByAccount && mb_strtolower($acct) !== $acctLower) {
            continue;
        }
        $billing = json_decode((string)$pr['billing_details'], true) ?: [];
        $individual = trim((string)($billing['name'] ?? $pr['contact_name'] ?? $pr['payee'] ?? ''));
        $isPurchase = !empty($pr['is_purchase']);
        $amt = (int)$pr['amount_cents'];
        $txCents = $isPurchase ? (int)($pr['transaction_cost_cents'] ?? 0) : 0;
        $ledger[] = [
            'date' => substr((string)$pr['paid_at'], 0, 10),
            'sort_ts' => (string)$pr['paid_at'],
            'ref' => 'INV-' . str_pad((string)$pr['invoice_id'], 4, '0', STR_PAD_LEFT),
            'type' => $isPurchase ? 'Supplier Payment' : 'Invoice Payment',
            'individual' => $individual,
            'account' => $acct !== '' ? $acct : 'Unassigned',
            'method' => trim((string)$pr['method']) . (!empty($pr['reference']) ? ' · ' . $pr['reference'] : '') . ($txCents > 0 ? ' (incl. Fee KES ' . number_format($txCents / 100, 2) . ')' : ''),
            'credit_cents' => $isPurchase ? 0 : $amt,
            'debit_cents' => $isPurchase ? ($amt + $txCents) : 0
        ];
    }

    // Add approved Vehicle Booking payments to ledger
    foreach ($bkRows as $br) {
        $isApproved = (($br['payment_approval_status'] ?? 'approved') === 'approved');
        $paidCents = $isApproved ? (int)round((float)$br['paid_amount'] * 100) : 0;
        if ($paidCents <= 0) continue;
        $pochiAcct = 'M-Pesa Pochi 0112831700';
        if ($filterByAccount && mb_stripos($pochiAcct, $resolvedAccount) === false) {
            continue;
        }
        $ledger[] = [
            'date' => (string)$br['sale_date'],
            'sort_ts' => (string)$br['sale_date'] . ' 12:00:00',
            'ref' => (string)$br['booking_ref'],
            'type' => 'Tagging Sale Payment',
            'individual' => trim((string)$br['customer_name']) . (!empty($br['vehicle_reg']) ? ' (' . $br['vehicle_reg'] . ')' : ''),
            'account' => $pochiAcct,
            'method' => !empty($br['mpesa_code']) ? ('M-Pesa · ' . $br['mpesa_code']) : 'M-Pesa',
            'credit_cents' => $paidCents,
            'debit_cents' => 0
        ];
    }

    // 4. Individual Approved Expenses in date range
    $expRows = workspaceQuery($pdo, "
        SELECT e.id, e.expense_ref, e.expense_type_name, e.category_group, e.entry_kind,
               e.paid_by_type, e.paid_by_staff_name, e.reimbursement_status,
               e.amount, COALESCE(e.transaction_cost, 0) AS transaction_cost,
               e.expense_date, e.payment_method, e.reference_no, e.vendor_payee, e.description,
               COALESCE(f.account_name, '') AS account_name
        FROM accounting_expenses e
        LEFT JOIN workspace_expense_funds f ON f.expense_id = e.id
        WHERE e.status = 'approved'
          AND e.expense_date >= ?
          AND e.expense_date <= ?
        ORDER BY e.expense_date ASC, e.id ASC
    ", [$from, $to])->fetchAll();

    $expenses = [];
    foreach ($expRows as $er) {
        $acct = trim((string)($er['account_name'] ?? ''));
        if ($filterByAccount && mb_strtolower($acct) !== $acctLower) {
            continue;
        }
        $amtCents = (int)round((float)$er['amount'] * 100);
        $txCents = (int)round((float)($er['transaction_cost'] ?? 0) * 100);
        $totalExpCents = $amtCents + $txCents;
        $paidByType = (string)($er['paid_by_type'] ?? 'company');
        $staffName = trim((string)($er['paid_by_staff_name'] ?? ''));
        $vendor = trim((string)($er['vendor_payee'] ?? ''));
        $individual = $vendor !== '' ? $vendor : ($staffName !== '' ? $staffName : 'Company');
        if ($vendor !== '' && $staffName !== '' && $vendor !== $staffName) {
            $individual = $vendor . ' (Paid by ' . $staffName . ')';
        }
        $methodStr = strtoupper((string)($er['payment_method'] ?? 'MPESA')) . (!empty($er['reference_no']) ? ' · ' . $er['reference_no'] : '') . ($txCents > 0 ? ' (Fee: KES ' . number_format($txCents / 100, 2) . ')' : '');
        $expenses[] = [
            'id' => (int)$er['id'],
            'ref' => (string)$er['expense_ref'],
            'date' => (string)$er['expense_date'],
            'category' => (string)$er['expense_type_name'],
            'category_group' => (string)$er['category_group'],
            'entry_kind' => (string)($er['entry_kind'] ?? 'expense'),
            'paid_by_type' => $paidByType,
            'staff_name' => $staffName,
            'vendor' => $vendor,
            'individual' => $individual,
            'method' => $methodStr,
            'account' => $acct !== '' ? $acct : ($paidByType === 'staff_reimburse' ? 'Staff (To Reimburse)' : 'Unassigned'),
            'principal_cents' => $amtCents,
            'tx_cost_cents' => $txCents,
            'amount_cents' => $totalExpCents,
            'description' => (string)($er['description'] ?? '')
        ];

        $ledger[] = [
            'date' => (string)$er['expense_date'],
            'sort_ts' => (string)$er['expense_date'] . ' 23:59:59',
            'ref' => (string)$er['expense_ref'],
            'type' => ($er['entry_kind'] ?? 'expense') === 'investment' ? 'Capital / Investment' : (($er['entry_kind'] ?? 'expense') === 'product_purchase' ? 'Product Purchase' : 'Expense'),
            'individual' => $individual . ' — ' . (string)$er['expense_type_name'],
            'account' => $acct !== '' ? $acct : ($paidByType === 'staff_reimburse' ? 'Staff (To Reimburse)' : 'Unassigned'),
            'method' => $methodStr,
            'credit_cents' => 0,
            'debit_cents' => $totalExpCents
        ];
    }

    // Sort ledger chronologically & compute running balance
    usort($ledger, function ($a, $b) {
        return strcmp($a['sort_ts'], $b['sort_ts']);
    });
    $running = 0;
    $totalIn = 0;
    $totalOut = 0;
    $byAccountMap = [];
    foreach ($ledger as &$entry) {
        $c = (int)$entry['credit_cents'];
        $d = (int)$entry['debit_cents'];
        $totalIn += $c;
        $totalOut += $d;
        $running += ($c - $d);
        $entry['running_balance_cents'] = $running;
        unset($entry['sort_ts']);

        $accKey = $entry['account'] ?: 'Unassigned';
        if (!isset($byAccountMap[$accKey])) {
            $roleTag = '';
            if ($opAcc !== '' && mb_strtolower($accKey) === mb_strtolower($opAcc)) $roleTag = 'Operational';
            elseif ($resAcc !== '' && mb_strtolower($accKey) === mb_strtolower($resAcc)) $roleTag = 'Reserve';
            $byAccountMap[$accKey] = ['account_name' => $accKey, 'role_tag' => $roleTag, 'in_cents' => 0, 'out_cents' => 0, 'net_cents' => 0];
        }
        $byAccountMap[$accKey]['in_cents'] += $c;
        $byAccountMap[$accKey]['out_cents'] += $d;
        $byAccountMap[$accKey]['net_cents'] = $byAccountMap[$accKey]['in_cents'] - $byAccountMap[$accKey]['out_cents'];
    }
    unset($entry);

    $invTotal = array_sum(array_column($invoices, 'total_cents'));
    $invPaid = array_sum(array_column($invoices, 'paid_cents'));
    $invBalance = array_sum(array_column($invoices, 'balance_cents'));
    $expTotal = array_sum(array_column($expenses, 'amount_cents'));

    $choices = $pdo->query("SELECT DISTINCT account_paid_to FROM workspace_invoice_payments p
        JOIN workspace_invoices i ON i.id=p.invoice_id JOIN workspace_orders o ON o.id=i.order_id
        WHERE o.is_purchase=0 AND i.cancelled_at IS NULL AND account_paid_to != '' ORDER BY account_paid_to")->fetchAll(PDO::FETCH_COLUMN);
    $expChoices = $pdo->query("SELECT DISTINCT account_name FROM workspace_expense_funds WHERE account_name != '' ORDER BY account_name")->fetchAll(PDO::FETCH_COLUMN);
    $allChoices = array_values(array_unique(array_filter(array_merge([$opAcc, $resAcc], $choices ?: [], $expChoices ?: []))));

    return [
        'business' => [
            'name' => Database::getSetting('biz_name', APP_NAME),
            'phone' => Database::getSetting('biz_phone', BIZ_PHONE),
            'email' => Database::getSetting('biz_email', BIZ_EMAIL),
            'location' => Database::getSetting('biz_location', BIZ_LOCATION)
        ],
        'accounts' => $accounts,
        'choices' => $allChoices,
        'period' => [
            'from' => $from,
            'to' => $to,
            'account' => $accountParam,
            'account_label' => $accountLabel
        ],
        'summary' => [
            'total_in_cents' => $totalIn,
            'total_out_cents' => $totalOut,
            'net_cents' => $totalIn - $totalOut,
            'invoices_total_cents' => $invTotal,
            'invoices_paid_cents' => $invPaid,
            'invoices_balance_cents' => $invBalance,
            'expenses_total_cents' => $expTotal,
            'invoice_count' => count($invoices),
            'expense_count' => count($expenses),
            'entry_count' => count($ledger)
        ],
        'by_account' => array_values($byAccountMap),
        'invoices' => $invoices,
        'expenses' => $expenses,
        'ledger' => $ledger,
        'generated_at' => (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i')
    ];
}
