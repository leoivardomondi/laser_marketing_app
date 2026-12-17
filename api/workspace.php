<?php

require_once __DIR__ . '/db.php';

$user = requireAuth();
$pdo = Database::getConnection();
$owner = (int)$user['id'];
$manager = isManagerRole($user);
$sales = userHasModule($user, 'app_sales') && !isReferrerRole($user);
$jobs = userHasModule($user, 'app_jobs') && !isReferrerRole($user);
$finance = $manager && getAccountingAccessLevel($user) !== 'none';
$employees = $manager && userHasModule($user, 'app_dashboard');
$action = $_GET['action'] ?? '';

function workspaceQuery(PDO $pdo, string $sql, array $params = []): PDOStatement {
    $query = $pdo->prepare($sql);
    foreach ($params as $index => $value) {
        $query->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $query->execute();
    return $query;
}

function workspaceRequire(bool $condition, string $message, int $status = 422): void {
    if (!$condition) {
        throw new DomainException($message, $status);
    }
}

function workspaceText($value, int $limit, string $label, bool $required = false): string {
    $value = is_string($value) ? trim($value) : '';
    workspaceRequire((!$required || $value !== '') && mb_strlen($value) <= $limit, "Enter a valid $label (up to $limit characters).");
    return $value;
}

function workspaceUnits($value, int $precision, string $label): int {
    $value = is_scalar($value) ? (string)$value : '';
    workspaceRequire(preg_match('/^\d{1,7}(?:\.\d{1,' . $precision . '})?$/D', $value) === 1, "Enter a valid $label.");
    [$whole, $fraction] = array_pad(explode('.', $value), 2, '');
    return (int)($whole . str_pad($fraction, $precision, '0'));
}

function workspaceContact(PDO $pdo, int $id, int $owner, bool $manager): array {
    $row = workspaceQuery($pdo, 'SELECT * FROM workspace_contacts WHERE id = ?', [$id])->fetch();
    workspaceRequire($row && ($manager || (int)$row['owner_id'] === $owner), 'Contact not found.', 404);
    return $row;
}

function workspaceLineAmounts(array $line): array {
    $quantity = workspaceUnits($line['quantity'] ?? '', 3, 'quantity');
    workspaceRequire($quantity > 0 && $quantity <= 999999999, 'Quantity must be between 0.001 and 999999.999.');
    $price = workspaceUnits($line['price'] ?? '', 2, 'unit price');
    return [$quantity, $price, intdiv($quantity * $price + 500, 1000)];
}

function workspaceInsertOrderLines(PDO $pdo, int $orderId, array $lines, int $total, ?int $projectId = null): int {
    foreach ($lines as $line) {
        workspaceRequire(is_array($line), 'Invalid order line.');
        $product = workspaceQuery($pdo, 'SELECT * FROM workspace_products WHERE id = ?', [(int)($line['product_id'] ?? 0)])->fetch();
        workspaceRequire((bool)$product, 'Choose a product for each order line.');
        [$quantity, $price, $subtotal] = workspaceLineAmounts($line);
        $total += $subtotal;
        workspaceRequire($total <= 999999999999, 'The order total exceeds the supported amount.');
        workspaceQuery($pdo, 'INSERT INTO workspace_order_lines
            (order_id, product_id, name, kind, quantity_units, price_cents, subtotal_cents) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$orderId, $product['id'], $product['name'], $product['kind'], $quantity, $price, $subtotal]);
        if ($projectId !== null) {
            workspaceQuery($pdo, 'INSERT INTO workspace_project_addition_lines (line_id, project_id) VALUES (?, ?)',
                [(int)$pdo->lastInsertId(), $projectId]);
        }
    }
    return $total;
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    workspaceRequire(in_array($method, ['GET', 'POST'], true), 'Method not allowed.', 405);
    $input = [];
    if ($method === 'POST') {
        workspaceRequire(strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) === 'application/json', 'Send JSON data.', 415);
        $input = json_decode(file_get_contents('php://input'), true);
        workspaceRequire(is_array($input), 'Invalid JSON data.', 400);
    }
    $id = (int)($input['id'] ?? $_GET['id'] ?? 0);
    $result = [];
    $scope = $manager ? '' : ' AND o.owner_id = ?';
    $params = $manager ? [] : [$owner];
    $scopedOrders = ' FROM workspace_orders o JOIN workspace_contacts c ON c.id = o.contact_id ';
    $invoiceJoin = ' LEFT JOIN workspace_invoices i ON i.order_id = o.id ';
    $projectJoin = ' JOIN workspace_order_projects p ON p.order_id = o.id ';

    if ($method === 'GET') {
        switch ($action) {
            case 'contacts':
            case 'quote_options':
                workspaceRequire($sales, 'Sales access is required.', 403);
                $contacts = workspaceQuery($pdo, 'SELECT * FROM workspace_contacts'
                    . ($manager ? '' : ' WHERE owner_id = ?') . ' ORDER BY name, id', $params)->fetchAll();
                $result['contacts'] = $contacts;
                if ($action === 'quote_options') {
                    $result['products'] = $pdo->query('SELECT * FROM workspace_products ORDER BY name, id')->fetchAll();
                }
                break;
            case 'contact':
                workspaceRequire($sales, 'Sales access is required.', 403);
                $result['record'] = workspaceContact($pdo, $id, $owner, $manager);
                $result['orders'] = workspaceQuery($pdo, 'SELECT o.id, o.status, o.total_cents FROM workspace_orders o
                    WHERE o.contact_id = ?' . $scope . ' ORDER BY o.id DESC', array_merge([$id], $params))->fetchAll();
                break;
            case 'sales':
                workspaceRequire($sales, 'Sales access is required.', 403);
                $result['rows'] = workspaceQuery($pdo, 'SELECT o.*, c.name AS customer_name'
                    . $scopedOrders . ' WHERE 1 = 1' . $scope . ' ORDER BY o.id DESC', $params)->fetchAll();
                break;
            case 'invoices':
                workspaceRequire($sales || $finance, 'Invoice access is required.', 403);
                $result['rows'] = workspaceQuery($pdo, 'SELECT i.*, o.id AS order_id' . $scopedOrders . $invoiceJoin
                    . ' WHERE i.id IS NOT NULL' . $scope . ' ORDER BY i.id DESC', $params)->fetchAll();
                foreach ($result['rows'] as &$row) {
                    $row['customer_name'] = json_decode($row['billing_details'], true)['name'];
                    unset($row['billing_details']);
                }
                unset($row);
                break;
            case 'projects':
                workspaceRequire($sales || $jobs, 'Project access is required.', 403);
                $result['rows'] = workspaceQuery($pdo, 'SELECT p.*, i.billing_details'
                    . $scopedOrders . $invoiceJoin . $projectJoin . ' WHERE 1 = 1'
                    . ($jobs ? '' : $scope) . ' ORDER BY p.id DESC', $jobs ? [] : $params)->fetchAll();
                foreach ($result['rows'] as &$row) {
                    $row['customer_name'] = json_decode($row['billing_details'], true)['name'];
                    unset($row['billing_details']);
                }
                unset($row);
                break;
            case 'order':
            case 'invoice':
            case 'project':
                workspaceRequire($sales || ($action !== 'order' && ($action === 'invoice' ? $finance : $jobs)), 'Module access is required.', 403);
                $columns = ['order' => 'o.id', 'invoice' => 'i.id', 'project' => 'p.id'];
                $projectView = $action === 'project';
                $jobView = $projectView && $jobs;
                $pdo->beginTransaction();
                $row = workspaceQuery($pdo, 'SELECT o.*, c.name AS customer_name, i.id AS invoice_id,
                    i.billing_details, i.paid_cents, i.issued_at'
                    . ($projectView ? ', p.id AS project_id, p.status AS project_status, p.project_number' : '')
                    . $scopedOrders . $invoiceJoin . ($projectView ? $projectJoin : '') . ' WHERE ' . $columns[$action] . ' = ?'
                    . ($jobView ? '' : $scope), array_merge([$id], $jobView ? [] : $params))->fetch();
                workspaceRequire((bool)$row, 'Record not found.', 404);
                $canSeeOrder = $sales && ($manager || (int)$row['owner_id'] === $owner);
                $canSeeInvoice = $canSeeOrder || $finance;
                $billing = json_decode($row['billing_details'] ?? 'null', true);
                unset($row['billing_details']);
                if ($projectView) {
                    $original = (int)$row['project_number'] === 1;
                    $lines = workspaceQuery($pdo, 'SELECT l.name, l.kind, l.quantity_units FROM workspace_order_lines l
                        LEFT JOIN workspace_project_addition_lines a ON a.line_id = l.id WHERE l.order_id = ?'
                        . ($original ? " AND a.line_id IS NULL AND l.kind = 'service'" : ' AND a.project_id = ?')
                        . ' ORDER BY l.id', $original ? [$row['id']] : [$row['id'], $id])->fetchAll();
                    $row = [
                        'id' => $row['project_id'],
                        'order_id' => $canSeeOrder ? $row['id'] : null,
                        'invoice_id' => $canSeeInvoice ? $row['invoice_id'] : null,
                        'status' => $row['project_status'],
                        'project_number' => $row['project_number'],
                        'customer_name' => $billing['name'],
                        'can_update' => $jobs || $manager
                    ];
                } else {
                    $lines = workspaceQuery($pdo, 'SELECT l.*, p.project_number FROM workspace_order_lines l
                        LEFT JOIN workspace_project_addition_lines a ON a.line_id = l.id
                        LEFT JOIN workspace_order_projects p ON p.id = a.project_id
                        WHERE l.order_id = ? ORDER BY l.id', [$row['id']])->fetchAll();
                    if ($billing) {
                        $row['customer_name'] = $billing['name'];
                    }
                }
                $result = ['record' => $row, 'lines' => $lines, 'can_see_order' => $canSeeOrder];
                if ($action === 'order' && $row['status'] === 'confirmed') {
                    $result['unlocked'] = (bool)workspaceQuery($pdo,
                        'SELECT 1 FROM workspace_order_unlocks WHERE order_id = ?', [$id])->fetchColumn();
                    $result['can_manage_lock'] = isAdminRole($user);
                }
                if (!$projectView) {
                    $result['business'] = [
                        'name' => Database::getSetting('biz_name', APP_NAME),
                        'phone' => Database::getSetting('biz_phone', BIZ_PHONE),
                        'email' => Database::getSetting('biz_email', BIZ_EMAIL)
                    ];
                }
                if (!$projectView && ($canSeeOrder || $jobs)) {
                    $result['projects'] = workspaceQuery($pdo, 'SELECT id, project_number FROM workspace_order_projects
                        WHERE order_id = ? ORDER BY project_number', [$row['id']])->fetchAll();
                    $result['record']['project_id'] = $result['projects'][0]['id'] ?? null;
                }
                if ($action === 'order' && $row['status'] === 'draft') {
                    $result['billing'] = workspaceQuery($pdo, 'SELECT phone, email, address FROM workspace_contacts WHERE id = ?', [$row['contact_id']])->fetch();
                }
                if ($action === 'invoice') {
                    $result['billing'] = $billing;
                    $result['can_record_payment'] = $finance;
                    $result['payments'] = workspaceQuery($pdo, 'SELECT amount_cents, method, reference, paid_at
                        FROM workspace_invoice_payments WHERE invoice_id = ? ORDER BY id', [$id])->fetchAll();
                }
                $pdo->commit();
                break;
            case 'employees':
                workspaceRequire($employees, 'Management access is required.', 403);
                $result['rows'] = $pdo->query("SELECT id, name, email, phone, role, account_status
                    FROM users WHERE role NOT IN ('referrer', 'partner') ORDER BY name, id")->fetchAll();
                break;
            default:
                workspaceRequire(false, 'Unknown workspace action.', 404);
        }
    } else {
        switch ($action) {
            case 'save_contact':
                workspaceRequire($sales, 'Sales access is required.', 403);
                $kind = $input['kind'] ?? '';
                workspaceRequire(in_array($kind, ['personal', 'business'], true), 'Choose a contact type.');
                $email = workspaceText($input['email'] ?? '', 191, 'email');
                workspaceRequire($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) !== false, 'Enter a valid email address.');
                $values = [
                    $kind,
                    workspaceText($input['name'] ?? '', 150, 'name', true),
                    $kind === 'business' ? workspaceText($input['contact_person'] ?? '', 150, 'contact person') : '',
                    $email,
                    workspaceText($input['phone'] ?? '', 50, 'phone number'),
                    workspaceText($input['address'] ?? '', 500, 'address')
                ];
                if ($id) {
                    workspaceContact($pdo, $id, $owner, $manager);
                    workspaceQuery($pdo, 'UPDATE workspace_contacts SET kind = ?, name = ?, contact_person = ?,
                        email = ?, phone = ?, address = ? WHERE id = ?', array_merge($values, [$id]));
                } else {
                    workspaceQuery($pdo, 'INSERT INTO workspace_contacts (kind, name, contact_person, email, phone, address, owner_id)
                        VALUES (?, ?, ?, ?, ?, ?, ?)', array_merge($values, [$owner]));
                    $id = (int)$pdo->lastInsertId();
                }
                break;
            case 'create_product':
                workspaceRequire($sales, 'Sales access is required.', 403);
                $kind = $input['kind'] ?? '';
                workspaceRequire(in_array($kind, ['goods', 'service'], true), 'Choose goods or service.');
                $name = workspaceText($input['name'] ?? '', 150, 'product name', true);
                $price = workspaceUnits($input['price'] ?? '', 2, 'unit price');
                workspaceQuery($pdo, 'INSERT INTO workspace_products (kind, name, price_cents) VALUES (?, ?, ?)', [$kind, $name, $price]);
                $id = (int)$pdo->lastInsertId();
                $result['product'] = ['id' => $id, 'kind' => $kind, 'name' => $name, 'price_cents' => $price];
                break;
            case 'save_quote':
                workspaceRequire($sales, 'Sales access is required.', 403);
                $contactId = (int)($input['contact_id'] ?? 0);
                $contact = workspaceContact($pdo, $contactId, $owner, $manager);
                $lines = $input['lines'] ?? [];
                workspaceRequire(is_array($lines) && count($lines) <= 100, 'A quote can contain up to 100 lines.');
                $pdo->beginTransaction();
                if ($id) {
                    $updated = workspaceQuery($pdo, "UPDATE workspace_orders SET contact_id = ?, owner_id = ?, revision = revision + 1
                        WHERE id = ? AND status = 'draft' AND revision = ?" . ($manager ? '' : ' AND owner_id = ?'),
                        array_merge([$contactId, $contact['owner_id'], $id, (int)($input['revision'] ?? 0)], $params));
                    workspaceRequire($updated->rowCount() === 1, 'This quote changed or is unavailable. Reopen it before saving.', 409);
                    workspaceQuery($pdo, 'DELETE FROM workspace_order_lines WHERE order_id = ?', [$id]);
                } else {
                    workspaceQuery($pdo, 'INSERT INTO workspace_orders (owner_id, contact_id) VALUES (?, ?)', [$contact['owner_id'], $contactId]);
                    $id = (int)$pdo->lastInsertId();
                }
                $total = workspaceInsertOrderLines($pdo, $id, $lines, 0);
                workspaceQuery($pdo, 'UPDATE workspace_orders SET total_cents = ? WHERE id = ?', [$total, $id]);
                $pdo->commit();
                break;
            case 'confirm_quote':
                workspaceRequire($sales, 'Sales access is required.', 403);
                $pdo->beginTransaction();
                $updated = workspaceQuery($pdo, "UPDATE workspace_orders SET status = 'confirmed', confirmed_at = ?,
                    revision = revision + 1 WHERE id = ? AND status = 'draft' AND revision = ?"
                    . ($manager ? '' : ' AND owner_id = ?'),
                    array_merge([date('Y-m-d H:i:s'), $id, (int)($input['revision'] ?? 0)], $params));
                $order = workspaceQuery($pdo, 'SELECT o.*, i.id AS invoice_id' . $scopedOrders . $invoiceJoin
                    . ' WHERE o.id = ?' . $scope, array_merge([$id], $params))->fetch();
                workspaceRequire((bool)$order, 'Quote not found.', 404);
                if ($updated->rowCount() === 0) {
                    workspaceRequire((bool)$order['invoice_id'], 'The quote changed. Reopen it before confirming.', 409);
                } else {
                    $counts = workspaceQuery($pdo, "SELECT COUNT(*) AS line_count,
                        SUM(CASE WHEN kind = 'service' THEN 1 ELSE 0 END) AS service_count
                        FROM workspace_order_lines WHERE order_id = ?", [$id])->fetch();
                    workspaceRequire((int)$counts['line_count'] > 0, 'Add an order line before confirming.');
                    $contact = workspaceContact($pdo, (int)$order['contact_id'], $owner, $manager);
                    unset($contact['owner_id']);
                    workspaceQuery($pdo, 'INSERT INTO workspace_invoices (order_id, billing_details, total_cents, issued_at)
                        VALUES (?, ?, ?, ?)', [$id, json_encode($contact, JSON_THROW_ON_ERROR), $order['total_cents'], $order['confirmed_at']]);
                    if ((int)$counts['service_count'] > 0) {
                        workspaceQuery($pdo, 'INSERT INTO workspace_order_projects (order_id, project_number) VALUES (?, 1)', [$id]);
                    }
                }
                $pdo->commit();
                break;
            case 'unlock_order':
            case 'lock_order':
                workspaceRequire($sales && isAdminRole($user), 'Only an administrator can change the sales order lock.', 403);
                $pdo->beginTransaction();
                $updated = workspaceQuery($pdo, "UPDATE workspace_orders SET revision = revision + 1
                    WHERE id = ? AND status = 'confirmed' AND revision = ?", [$id, (int)($input['revision'] ?? 0)]);
                workspaceRequire($updated->rowCount() === 1, 'Reopen the sales order before changing its lock.', 409);
                workspaceQuery($pdo, 'DELETE FROM workspace_order_unlocks WHERE order_id = ?', [$id]);
                if ($action === 'unlock_order') {
                    workspaceQuery($pdo, 'INSERT INTO workspace_order_unlocks (order_id, unlocked_by) VALUES (?, ?)', [$id, $owner]);
                }
                $pdo->commit();
                break;
            case 'add_order_lines':
                workspaceRequire($sales, 'Sales access is required.', 403);
                $lines = $input['lines'] ?? [];
                $edits = $input['edits'] ?? [];
                workspaceRequire(is_array($lines) && is_array($edits) && ($lines || $edits) && count($lines) <= 100,
                    'Edit an item or add up to 100 lines.');
                $pdo->beginTransaction();
                $updated = workspaceQuery($pdo, "UPDATE workspace_orders SET revision = revision + 1
                    WHERE id = ? AND status = 'confirmed' AND revision = ?" . ($manager ? '' : ' AND owner_id = ?'),
                    array_merge([$id, (int)($input['revision'] ?? 0)], $params));
                workspaceRequire($updated->rowCount() === 1, 'This sales order changed or is unavailable. Reopen it before saving.', 409);
                // Consume one approval in the same transaction as the edits. Failed saves retain it.
                $grant = workspaceQuery($pdo, 'DELETE FROM workspace_order_unlocks WHERE order_id = ?', [$id]);
                workspaceRequire($grant->rowCount() === 1, 'An administrator must unlock this sales order first.', 403);
                foreach ($edits as $edit) {
                    workspaceRequire(is_array($edit), 'Invalid order line.');
                    $lineId = (int)($edit['line_id'] ?? 0);
                    workspaceRequire((bool)workspaceQuery($pdo, 'SELECT id FROM workspace_order_lines WHERE order_id = ? AND id = ?',
                        [$id, $lineId])->fetchColumn(), 'Item does not belong to this order.');
                    [$quantity, $price, $subtotal] = workspaceLineAmounts($edit);
                    workspaceRequire($subtotal <= 999999999999, 'The item exceeds the supported amount.');
                    workspaceQuery($pdo, 'UPDATE workspace_order_lines SET quantity_units = ?, price_cents = ?, subtotal_cents = ?
                        WHERE order_id = ? AND id = ?', [$quantity, $price, $subtotal, $id, $lineId]);
                }
                $total = (int)workspaceQuery($pdo, 'SELECT SUM(subtotal_cents) FROM workspace_order_lines WHERE order_id = ?', [$id])->fetchColumn();
                workspaceRequire($total <= 999999999999, 'The order total exceeds the supported amount.');
                if ($lines) {
                    $projectNumber = 1 + (int)workspaceQuery($pdo, 'SELECT COALESCE(MAX(project_number), 1)
                        FROM workspace_order_projects WHERE order_id = ?', [$id])->fetchColumn();
                    workspaceQuery($pdo, 'INSERT INTO workspace_order_projects (order_id, project_number) VALUES (?, ?)', [$id, $projectNumber]);
                    $projectId = (int)$pdo->lastInsertId();
                    $total = workspaceInsertOrderLines($pdo, $id, $lines, $total, $projectId);
                    $result['project_id'] = $projectId;
                    $result['project_number'] = $projectNumber;
                }
                $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
                $invoice = workspaceQuery($pdo, 'SELECT paid_cents FROM workspace_invoices WHERE order_id = ?' . $lock, [$id])->fetch();
                workspaceRequire((bool)$invoice, 'The sales order has no linked invoice.', 409);
                workspaceRequire($total >= (int)$invoice['paid_cents'], 'The order total cannot be lower than payments received.');
                workspaceQuery($pdo, 'UPDATE workspace_orders SET total_cents = ? WHERE id = ?', [$total, $id]);
                workspaceQuery($pdo, 'UPDATE workspace_invoices SET total_cents = ? WHERE order_id = ?', [$total, $id]);
                $pdo->commit();
                break;
            case 'update_project':
                workspaceRequire($jobs || ($manager && $sales), 'Project update access is required.', 403);
                $status = $input['status'] ?? '';
                workspaceRequire(in_array($status, ['planned', 'in_progress', 'completed'], true), 'Choose a project status.');
                workspaceRequire((bool)workspaceQuery($pdo, 'SELECT id FROM workspace_order_projects WHERE id = ?', [$id])->fetch(), 'Project not found.', 404);
                workspaceQuery($pdo, 'UPDATE workspace_order_projects SET status = ? WHERE id = ?', [$status, $id]);
                break;
            case 'record_payment':
                workspaceRequire($finance, 'Accounting management access is required.', 403);
                $amount = workspaceUnits($input['amount'] ?? '', 2, 'payment amount');
                $reference = workspaceText($input['reference'] ?? '', 100, 'payment reference', true);
                $paymentMethod = $input['method'] ?? '';
                workspaceRequire($amount > 0 && in_array($paymentMethod, ['Cash', 'M-Pesa', 'Bank', 'Other'], true), 'Enter a positive amount and a payment method.');
                $pdo->beginTransaction();
                $changed = workspaceQuery($pdo, 'UPDATE workspace_invoices SET paid_cents = paid_cents + ?
                    WHERE id = ? AND total_cents - paid_cents >= ?', [$amount, $id, $amount]);
                workspaceRequire($changed->rowCount() === 1, 'Invoice unavailable or the payment exceeds its balance.', 409);
                $duplicate = workspaceQuery($pdo, 'SELECT id FROM workspace_invoice_payments
                    WHERE invoice_id = ? AND reference = ?', [$id, $reference])->fetch();
                workspaceRequire(!$duplicate, 'This payment reference is already recorded for the invoice.', 409);
                workspaceQuery($pdo, 'INSERT INTO workspace_invoice_payments
                    (invoice_id, amount_cents, method, reference, recorded_by, paid_at) VALUES (?, ?, ?, ?, ?, ?)',
                    [$id, $amount, $paymentMethod, $reference, $owner, date('Y-m-d H:i:s')]);
                $pdo->commit();
                break;
            default:
                workspaceRequire(false, 'Unknown workspace action.', 404);
        }
        $result['id'] = $id;
    }

    sendJsonResponse(['success' => true] + $result);
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    sendJsonResponse(['success' => false, 'error' => $e->getMessage()], $e->getCode());
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Workspace request failed: ' . $e->getMessage());
    sendJsonResponse(['success' => false, 'error' => 'Unable to complete the workspace request.'], 500);
}
