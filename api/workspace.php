<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/field_work.php';
require_once __DIR__ . '/planning.php';

$user = requireAuth();
$pdo = Database::getConnection();
$owner = (int)$user['id'];
$manager = isManagerRole($user);
$sales = userHasModule($user, 'app_sales') && !isReferrerRole($user);
$jobs = userHasModule($user, 'app_jobs') && !isReferrerRole($user);
$purchasing = getAccountingAccessLevel($user) !== 'none';
$finance = $manager && $purchasing;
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
            (order_id, product_id, name, kind, quantity_units, price_cents, subtotal_cents, trackable) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$orderId, $product['id'], $product['name'], $product['kind'], $quantity, $price, $subtotal,
                $product['kind'] === 'goods' && (!empty($product['trackable']) || !empty($line['trackable'])) ? 1 : 0]);
        if ($projectId !== null) {
            workspaceQuery($pdo, 'INSERT INTO workspace_project_addition_lines (line_id, project_id) VALUES (?, ?)',
                [(int)$pdo->lastInsertId(), $projectId]);
        }
    }
    return $total;
}

function workspaceEmployees(PDO $pdo): array {
    return $pdo->query("SELECT id, name, role FROM users WHERE account_status = 'active'
        AND role NOT IN ('referrer', 'partner') ORDER BY name, id")->fetchAll();
}

function workspaceMoveStock(PDO $pdo, int $product, ?int $from, int $to, int $units, int $owner, ?int $order = null): void {
    workspaceRequire($units > 0 && $to >= 0 && $from !== $to, 'Choose a different destination and a positive quantity.');
    if ($to) {
        workspaceRequire((bool)workspaceQuery($pdo, "SELECT id FROM users WHERE id = ? AND account_status = 'active'
            AND role NOT IN ('referrer', 'partner')", [$to])->fetchColumn(), 'Choose an active employee.');
    }
    if ($from !== null) {
        $updated = workspaceQuery($pdo, 'UPDATE workspace_stock SET quantity_units = quantity_units - ?
            WHERE product_id = ? AND holder_id = ? AND quantity_units >= ?', [$units, $product, $from, $units]);
        workspaceRequire($updated->rowCount() === 1, 'Not enough stock at this location. Refresh the stock list.', 409);
    }
    $upsert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? ' ON CONFLICT(product_id, holder_id) DO UPDATE SET quantity_units = quantity_units + excluded.quantity_units'
        : ' ON DUPLICATE KEY UPDATE quantity_units = quantity_units + VALUES(quantity_units)';
    workspaceQuery($pdo, 'INSERT INTO workspace_stock (product_id, holder_id, quantity_units) VALUES (?, ?, ?)' . $upsert,
        [$product, $to, $units]);
    workspaceQuery($pdo, 'INSERT INTO workspace_stock_moves (product_id, order_id, from_holder, to_holder, quantity_units, recorded_by)
        VALUES (?, ?, ?, ?, ?, ?)', [$product, $order, $from, $to, $units, $owner]);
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
            case 'plans':
                workspaceRequire(!isReferrerRole($user), 'Staff access required.', 403);
                $result['rows'] = workspaceQuery($pdo, 'SELECT p.*, u.name AS employee FROM workspace_field_plans p
                    LEFT JOIN users u ON u.id = p.employee_id WHERE 1=1' . ($employees ? '' : ' AND p.employee_id = ?') .
                    ' ORDER BY p.departure DESC, p.id DESC', $employees ? [] : [$owner])->fetchAll();
                foreach ($result['rows'] as &$row) $row['legs'] = json_decode($row['legs'], true);
                unset($row);
                $result['today'] = substr(fieldNow(), 0, 10);
                break;
            case 'funds':
                workspaceRequire($finance, 'Accounting management access required.', 403);
                $result = spendingPlan($pdo);
                break;
            case 'statement':
                workspaceRequire($finance && $manager, 'Manager or Admin accounting access required.', 403);
                $result = accountStatement($pdo, $_GET);
                break;
            case 'project_photo':
                workspaceRequire($sales || $jobs, 'Project access required.', 403);
                $photo = workspaceQuery($pdo, 'SELECT f.jpeg FROM workspace_project_photos f
                    JOIN workspace_order_projects p ON p.id = f.project_id JOIN workspace_orders o ON o.id = p.order_id
                    WHERE f.id = ?' . ($jobs ? ' AND (p.installer_id = ? OR ? = 1 OR o.owner_id = ?)' : $scope),
                    array_merge([$id], $jobs ? [$owner, (int)$manager, $sales ? $owner : -1] : $params))->fetchColumn();
                workspaceRequire((bool)$photo, 'Photo unavailable.', 404);
                header('Cache-Control: private, no-store');
                $result['jpeg'] = $photo;
                break;
            case 'stock':
                workspaceRequire($finance, 'Stock management access is required.', 403);
                $result['employees'] = workspaceEmployees($pdo);
                $result['installers'] = fieldInstallers($pdo);
                $result['machines'] = $pdo->query('SELECT m.*, u.name AS installer FROM workspace_machines m
                    LEFT JOIN users u ON u.id = m.installer_id ORDER BY m.name, m.serial_no')->fetchAll();
                $result['rows'] = $pdo->query('SELECT s.*, p.name, u.name AS employee FROM workspace_stock s
                    JOIN workspace_products p ON p.id = s.product_id LEFT JOIN users u ON u.id = s.holder_id
                    WHERE s.quantity_units > 0 ORDER BY p.name, s.product_id, s.holder_id')->fetchAll();
                break;
            case 'purchase_options':
            case 'contacts':
            case 'quote_options':
                workspaceRequire($action === 'purchase_options' ? $purchasing : $sales, 'Access required.', 403);
                $contacts = workspaceQuery($pdo, 'SELECT * FROM workspace_contacts'
                    . ($manager ? '' : ' WHERE owner_id = ?') . ' ORDER BY name, id', $params)->fetchAll();
                $result['contacts'] = $contacts;
                if ($action !== 'contacts') {
                    $result['products'] = $pdo->query('SELECT * FROM workspace_products ORDER BY name, id')->fetchAll();
                }
                break;
            case 'contact':
                workspaceRequire($sales, 'Sales access is required.', 403);
                $result['record'] = workspaceContact($pdo, $id, $owner, $manager);
                $result['orders'] = workspaceQuery($pdo, 'SELECT o.id, o.status, o.total_cents FROM workspace_orders o
                    WHERE o.is_purchase = 0 AND o.contact_id = ?' . $scope . ' ORDER BY o.id DESC', array_merge([$id], $params))->fetchAll();
                break;
            case 'purchases':
            case 'sales':
                $purchase = $action === 'purchases';
                workspaceRequire($purchase ? $purchasing : $sales, 'Order access is required.', 403);
                $result['rows'] = workspaceQuery($pdo, 'SELECT o.id, o.status, o.total_cents, o.is_purchase, o.received_at, c.name AS customer_name'
                    . $scopedOrders . ' WHERE o.is_purchase = ' . (int)$purchase . $scope . ' ORDER BY o.id DESC', $params)->fetchAll();
                break;
            case 'invoices':
                workspaceRequire($sales || $finance, 'Invoice access is required.', 403);
                $result['rows'] = workspaceQuery($pdo, 'SELECT i.*, o.id AS order_id, o.is_purchase' . $scopedOrders . $invoiceJoin
                    . ' WHERE i.id IS NOT NULL' . ($finance ? '' : ' AND o.is_purchase = 0') . $scope . ' ORDER BY i.id DESC', $params)->fetchAll();
                foreach ($result['rows'] as &$row) {
                    $row['customer_name'] = json_decode($row['billing_details'], true)['name'];
                    unset($row['billing_details']);
                }
                unset($row);
                break;
            case 'projects':
                workspaceRequire($sales || $jobs, 'Project access is required.', 403);
                $result['rows'] = workspaceQuery($pdo, 'SELECT p.*, u.name AS installer, COALESCE(i.billing_details, o.billing_snapshot) AS billing_details'
                    . $scopedOrders . $invoiceJoin . $projectJoin . ' LEFT JOIN users u ON u.id = p.installer_id WHERE 1 = 1'
                    . ($jobs && !$manager ? ' AND (p.installer_id IS NULL OR p.installer_id = ? OR o.owner_id = ?)' : $scope)
                    . ' ORDER BY p.id DESC', $jobs && !$manager ? [$owner, $sales ? $owner : -1] : $params)->fetchAll();
                foreach ($result['rows'] as &$row) {
                    $row['customer_name'] = json_decode($row['billing_details'], true)['name'];
                    unset($row['billing_details']);
                }
                unset($row);
                break;
            case 'purchase':
            case 'order':
            case 'invoice':
            case 'project':
                workspaceRequire($action === 'purchase' ? $purchasing : ($sales || ($action === 'invoice' && $finance) || ($action === 'project' && $jobs)), 'Module access is required.', 403);
                $columns = ['purchase' => 'o.id', 'order' => 'o.id', 'invoice' => 'i.id', 'project' => 'p.id'];
                $projectView = $action === 'project';
                $jobView = $projectView && $jobs;
                $pdo->beginTransaction();
                $row = workspaceQuery($pdo, 'SELECT o.*, c.name AS customer_name, i.id AS invoice_id,
                    i.cancelled_at AS invoice_cancelled_at, i.cancel_reason AS invoice_cancel_reason,
                    i.billing_details, i.paid_cents, i.issued_at'
                    . ($projectView ? ', p.id AS project_id, p.status AS project_status, p.project_number' : '')
                    . $scopedOrders . $invoiceJoin . ($projectView ? $projectJoin : '') . ' WHERE ' . $columns[$action] . ' = ?'
                    . ($jobView ? '' : $scope), array_merge([$id], $jobView ? [] : $params))->fetch();
                workspaceRequire((bool)$row, 'Record not found.', 404);
                $purchase = (bool)$row['is_purchase'];
                workspaceRequire($action === 'invoice' ? (!$purchase || $finance) : ($purchase === ($action === 'purchase')), 'Order unavailable.', 403);
                $canSeeOrder = ($purchase ? $purchasing : $sales) && ($manager || (int)$row['owner_id'] === $owner);
                $canSeeInvoice = $canSeeOrder || $finance;
                $billing = json_decode($row['billing_details'] ?? $row['billing_snapshot'] ?? 'null', true);
                unset($row['billing_details'], $row['billing_snapshot']);
                if ($projectView) {
                    $original = (int)$row['project_number'] === 1;
                    $lines = workspaceQuery($pdo, 'SELECT l.name, l.kind, l.quantity_units FROM workspace_order_lines l
                        LEFT JOIN workspace_project_addition_lines a ON a.line_id = l.id WHERE l.order_id = ?'
                        . ($original ? " AND a.line_id IS NULL" : ' AND a.project_id = ?')
                        . ' ORDER BY l.id', $original ? [$row['id']] : [$row['id'], $id])->fetchAll();
                    $row = [
                        'id' => $row['project_id'],
                        'order_id' => $canSeeOrder ? $row['id'] : null,
                        'invoice_id' => $canSeeInvoice ? $row['invoice_id'] : null,
                        'status' => $row['project_status'],
                        'project_number' => $row['project_number'],
                        'customer_name' => $billing['name'],
                        'confirmed_at' => $row['confirmed_at']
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
                if ($projectView) {
                    $result['work'] = fieldProjectDetails($pdo, $id, $owner, $jobs);
                    $assigned = (int)$result['work']['installer_id'];
                    workspaceRequire(!$assigned || $manager || $canSeeOrder || $assigned === $owner, 'Assigned to another installer.', 403);
                    if (!$manager && !$canSeeOrder && $assigned !== $owner) $result['work']['photos'] = [];
                    if ($assigned === $owner || $manager || $canSeeOrder) {
                        $result['billing'] = ['phone' => $billing['phone'] ?? '', 'address' => $billing['address'] ?? ''];
                    }
                }
                if ($action === 'purchase') {
                    if ($billing) $result['billing'] = $billing;
                    $result['can_manage_purchase'] = $finance;
                    if ($finance && $row['status'] === 'confirmed' && !$row['received_at']) {
                        $result['employees'] = workspaceEmployees($pdo);
                    }
                }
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
                if (in_array($action, ['order', 'purchase'], true) && $row['status'] === 'draft') {
                    $result['billing'] = workspaceQuery($pdo, 'SELECT phone, email, address FROM workspace_contacts WHERE id = ?', [$row['contact_id']])->fetch();
                }
                if ($action === 'invoice') {
                    $result['billing'] = $billing;
                    if ($finance && !$purchase) $result['accounts'] = cashAccounts();
                    $result['can_record_payment'] = $finance && !$row['invoice_cancelled_at'];
                    $result['today'] = date('Y-m-d');
                    $result['payments'] = workspaceQuery($pdo, 'SELECT amount_cents, method, reference, paid_at, account_paid_to, payee
                        FROM workspace_invoice_payments WHERE invoice_id = ? ORDER BY id', [$id])->fetchAll();
                }
                $pdo->commit();
                break;
            case 'employee':
                workspaceRequire($employees, 'Management access required.', 403);
                $record = $id ? workspaceQuery($pdo, "SELECT id,name,email,phone,role,account_status,enabled_modules,assigned_areas,created_at
                    FROM users WHERE id=? AND role NOT IN ('referrer','partner')", [$id])->fetch() : null;
                workspaceRequire(!$id || $record, 'Employee not found.', 404);
                if ($record) {
                    $record['modules'] = $record['role'] === 'admin' ? array_keys(AVAILABLE_MODULES) : getUserEffectiveModules($record);
                    $record['areas'] = parseAssignedAreas($record['assigned_areas']);
                    $record['root'] = $id === 1 || strcasecmp($record['email'], SUPER_ADMIN_EMAIL) === 0;
                    unset($record['enabled_modules'], $record['assigned_areas']);
                }
                $result['can_manage'] = isAdminRole($user) && isActualAdmin($user);
                $result['record'] = $record;
                $result['catalog'] = AVAILABLE_MODULES;
                foreach (['installer','technician','sales','marketer','marketer_installer','manager','admin'] as $role) {
                    $result['defaults'][$role] = getDefaultRoleModules($role);
                }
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
            case 'save_plan':
                workspaceRequire(!isReferrerRole($user), 'Staff access required.', 403);
                $id = saveFieldPlan($pdo, $owner, $id, $input);
                break;
            case 'cancel_plan':
                workspaceRequire(!isReferrerRole($user), 'Staff access required.', 403);
                $changed = workspaceQuery($pdo, 'UPDATE workspace_field_plans SET cancelled_at=?, version=version+1
                    WHERE id=? AND employee_id=? AND version=? AND cancelled_at IS NULL',
                    [fieldNow(), $id, $owner, (int)($input['version'] ?? 0)]);
                workspaceRequire($changed->rowCount() === 1, 'Plan changed or unavailable.', 409);
                break;
            case 'save_funds':
                workspaceRequire($finance && isAdminRole($user), 'Only administrators can choose accounts.', 403);
                $operational = workspaceText($input['operational'] ?? '', 150, 'operational account', true);
                $reserve = workspaceText($input['reserve'] ?? '', 150, 'reserve account', true);
                workspaceRequire(mb_strtolower($operational) !== mb_strtolower($reserve), 'Choose two different accounts.');
                $accounts = ['operational'=>$operational, 'reserve'=>$reserve];
                $old = cashAccounts();
                workspaceRequire(Database::setSetting('workspace_cash_accounts', json_encode($accounts, JSON_THROW_ON_ERROR)), 'Could not save accounts.', 500);
                Database::logChange('accounts', 0, 'Cash accounts', 'save_funds', $user, $old, $accounts);
                break;
            case 'save_machine':
                workspaceRequire($finance, 'Stock management access required.', 403);
                $id = fieldSaveMachine($pdo, $input);
                break;
            case 'cancel_invoice':
            case 'cancel_order':
                workspaceRequire(isAdminRole($user) && ($action === 'cancel_order' ? $sales : $finance), 'Only an admin can cancel this document.', 403);
                fieldCancel($pdo, $id, $action === 'cancel_order', $input, $owner);
                break;
            case 'save_contact':
                workspaceRequire($sales || ($purchasing && !$id), 'Sales access is required.', 403);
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
                workspaceRequire($sales || $purchasing, 'Sales access is required.', 403);
                $kind = $input['kind'] ?? '';
                workspaceRequire(in_array($kind, ['goods', 'service'], true), 'Choose goods or service.');
                $name = workspaceText($input['name'] ?? '', 150, 'product name', true);
                $price = workspaceUnits($input['price'] ?? '', 2, 'unit price');
                $trackable = $kind === 'goods' && !empty($input['trackable']) ? 1 : 0;
                workspaceQuery($pdo, 'INSERT INTO workspace_products (kind, name, price_cents, trackable) VALUES (?, ?, ?, ?)', [$kind, $name, $price, $trackable]);
                $id = (int)$pdo->lastInsertId();
                $result['product'] = ['id' => $id, 'kind' => $kind, 'name' => $name, 'price_cents' => $price, 'trackable' => $trackable];
                break;
            case 'save_purchase':
            case 'save_quote':
                $purchase = $action === 'save_purchase';
                workspaceRequire($purchase ? $purchasing : $sales, 'Order access is required.', 403);
                $contactId = (int)($input['contact_id'] ?? 0);
                $contact = workspaceContact($pdo, $contactId, $owner, $manager);
                $lines = $input['lines'] ?? [];
                workspaceRequire(is_array($lines) && count($lines) <= 100, 'An order can contain up to 100 lines.');
                $pdo->beginTransaction();
                if ($id && $purchase) {
                    $updated = workspaceQuery($pdo, "UPDATE workspace_orders SET contact_id = ?, revision = revision + 1
                        WHERE id = ? AND is_purchase = 1 AND received_at IS NULL AND revision = ?
                        AND (status = 'draft' OR (status = 'confirmed' AND contact_id = ? AND ? = 1))"
                        . ($manager ? '' : ' AND owner_id = ?'),
                        array_merge([$contactId, $id, (int)($input['revision'] ?? 0), $contactId, (int)$finance], $params));
                    workspaceRequire($updated->rowCount() === 1, 'Purchase changed, received or not editable. Reopen it.', 409);
                    workspaceQuery($pdo, 'DELETE FROM workspace_order_lines WHERE order_id = ?', [$id]);
                } elseif ($id) {
                    $updated = workspaceQuery($pdo, "UPDATE workspace_orders SET contact_id = ?, owner_id = ?, revision = revision + 1
                        WHERE id = ? AND is_purchase = 0 AND status = 'draft' AND revision = ?" . ($manager ? '' : ' AND owner_id = ?'),
                        array_merge([$contactId, $contact['owner_id'], $id, (int)($input['revision'] ?? 0)], $params));
                    workspaceRequire($updated->rowCount() === 1, 'This quote changed or is unavailable. Reopen it before saving.', 409);
                    workspaceQuery($pdo, 'DELETE FROM workspace_order_lines WHERE order_id = ?', [$id]);
                } else {
                    workspaceQuery($pdo, 'INSERT INTO workspace_orders (owner_id, contact_id, is_purchase) VALUES (?, ?, ?)', [$purchase ? $owner : $contact['owner_id'], $contactId, (int)$purchase]);
                    $id = (int)$pdo->lastInsertId();
                }
                $total = workspaceInsertOrderLines($pdo, $id, $lines, 0);
                if ($purchase) {
                    $status = workspaceQuery($pdo, 'SELECT status FROM workspace_orders WHERE id = ?', [$id])->fetchColumn();
                    workspaceRequire($lines || $status === 'draft', 'Keep at least one purchase line.');
                    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
                    $invoice = workspaceQuery($pdo, 'SELECT paid_cents, cancelled_at FROM workspace_invoices WHERE order_id = ?' . $lock, [$id])->fetch();
                    workspaceRequire(empty($invoice['cancelled_at']), 'This invoice has been cancelled. Its original lines are preserved.');
                    workspaceRequire(!$invoice || $total >= (int)$invoice['paid_cents'], 'The total cannot be less than payments made.');
                    workspaceQuery($pdo, 'UPDATE workspace_invoices SET total_cents = ? WHERE order_id = ?', [$total, $id]);
                }
                workspaceQuery($pdo, 'UPDATE workspace_orders SET total_cents = ? WHERE id = ?', [$total, $id]);
                $pdo->commit();
                break;
            case 'confirm_purchase':
            case 'confirm_quote':
                $purchase = $action === 'confirm_purchase';
                workspaceRequire($purchase ? $finance : $sales, 'Confirmation access is required.', 403);
                $pdo->beginTransaction();
                $updated = workspaceQuery($pdo, "UPDATE workspace_orders SET status = 'confirmed', confirmed_at = ?,
                    revision = revision + 1 WHERE id = ? AND is_purchase = ? AND status = 'draft' AND revision = ?"
                    . ($manager ? '' : ' AND owner_id = ?'),
                    array_merge([fieldNow(), $id, (int)$purchase, (int)($input['revision'] ?? 0)], $params));
                workspaceRequire($updated->rowCount() === 1, 'The order changed. Reopen it before confirming.', 409);
                $hasItems = workspaceQuery($pdo, 'SELECT 1 FROM workspace_order_lines WHERE order_id = ? LIMIT 1', [$id])->fetchColumn();
                workspaceRequire((bool)$hasItems, 'Add an order line before confirming.');
                $contactId = workspaceQuery($pdo, 'SELECT contact_id FROM workspace_orders WHERE id = ?', [$id])->fetchColumn();
                $contact = workspaceContact($pdo, (int)$contactId, $owner, $manager);
                unset($contact['owner_id']);
                workspaceQuery($pdo, 'UPDATE workspace_orders SET billing_snapshot = ? WHERE id = ?',
                    [json_encode($contact, JSON_THROW_ON_ERROR), $id]);
                if (!$purchase) {
                    workspaceQuery($pdo, 'INSERT INTO workspace_order_projects (order_id, project_number) VALUES (?, 1)', [$id]);
                }
                $pdo->commit();
                break;
            case 'create_invoice':
                $pdo->beginTransaction();
                $updated = workspaceQuery($pdo, "UPDATE workspace_orders SET revision = revision + 1
                    WHERE id = ? AND status = 'confirmed' AND revision = ?" . ($manager ? '' : ' AND owner_id = ?'),
                    array_merge([$id, (int)($input['revision'] ?? 0)], $params));
                workspaceRequire($updated->rowCount() === 1, 'Reopen the confirmed order before invoicing.', 409);
                $order = workspaceQuery($pdo, 'SELECT * FROM workspace_orders WHERE id = ?', [$id])->fetch();
                workspaceRequire($order['is_purchase'] ? $finance : $sales, 'Invoice access required.', 403);
                workspaceRequire(!workspaceQuery($pdo, 'SELECT id FROM workspace_invoices WHERE order_id = ?', [$id])->fetchColumn(),
                    'This order already has an invoice.', 409);
                workspaceQuery($pdo, 'INSERT INTO workspace_invoices (order_id, billing_details, total_cents, issued_at)
                    VALUES (?, ?, ?, ?)', [$id, $order['billing_snapshot'], $order['total_cents'], date('Y-m-d H:i:s')]);
                $id = (int)$pdo->lastInsertId();
                $pdo->commit();
                break;
            case 'receive_purchase':
                workspaceRequire($finance, 'Stock management access is required.', 403);
                $pdo->beginTransaction();
                $updated = workspaceQuery($pdo, "UPDATE workspace_orders SET received_at = ?, revision = revision + 1
                    WHERE id = ? AND is_purchase = 1 AND status = 'confirmed' AND received_at IS NULL AND revision = ?",
                    [date('Y-m-d H:i:s'), $id, (int)($input['revision'] ?? 0)]);
                workspaceRequire($updated->rowCount() === 1, 'Purchase already received or changed. Reopen it.', 409);
                $items = workspaceQuery($pdo, "SELECT product_id, SUM(quantity_units) AS units FROM workspace_order_lines
                    WHERE order_id = ? AND kind = 'goods' AND trackable = 1 GROUP BY product_id ORDER BY product_id", [$id])->fetchAll();
                foreach ($items as $item) {
                    workspaceQuery($pdo, "UPDATE workspace_products SET trackable = 1 WHERE id = ? AND kind = 'goods'", [$item['product_id']]);
                    workspaceMoveStock($pdo, (int)$item['product_id'], null, (int)($input['holder_id'] ?? 0), (int)$item['units'], $owner, $id);
                }
                $pdo->commit();
                break;
            case 'transfer_stock':
                workspaceRequire($finance, 'Stock management access is required.', 403);
                $pdo->beginTransaction();
                workspaceMoveStock($pdo, (int)($input['product_id'] ?? 0), (int)($input['from_holder'] ?? -1),
                    (int)($input['holder_id'] ?? -1), workspaceUnits($input['quantity'] ?? '', 3, 'quantity'), $owner);
                $pdo->commit();
                break;
            case 'unlock_order':
            case 'lock_order':
                workspaceRequire($sales && isAdminRole($user), 'Only an administrator can change the sales order lock.', 403);
                $pdo->beginTransaction();
                $updated = workspaceQuery($pdo, "UPDATE workspace_orders SET revision = revision + 1
                    WHERE id = ? AND is_purchase = 0 AND status = 'confirmed' AND revision = ?", [$id, (int)($input['revision'] ?? 0)]);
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
                    WHERE id = ? AND is_purchase = 0 AND status = 'confirmed' AND revision = ?" . ($manager ? '' : ' AND owner_id = ?'),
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
                $invoice = workspaceQuery($pdo, 'SELECT paid_cents, cancelled_at FROM workspace_invoices WHERE order_id = ?' . $lock, [$id])->fetch();
                workspaceRequire(empty($invoice['cancelled_at']), 'This invoice has been cancelled. Its original lines are preserved.');
                workspaceRequire(!$invoice || $total >= (int)$invoice['paid_cents'], 'The order total cannot be lower than payments received.');
                workspaceQuery($pdo, 'UPDATE workspace_orders SET total_cents = ? WHERE id = ?', [$total, $id]);
                workspaceQuery($pdo, 'UPDATE workspace_invoices SET total_cents = ? WHERE order_id = ?', [$total, $id]);
                $pdo->commit();
                break;
            case 'update_project':
                workspaceRequire($jobs, 'Installer access required.', 403);
                fieldProjectAction($pdo, $id, $input, $owner);
                break;
            case 'record_payment':
                workspaceRequire($finance, 'Accounting management access is required.', 403);
                $invOrder = workspaceQuery($pdo, 'SELECT o.is_purchase FROM workspace_invoices i JOIN workspace_orders o ON o.id = i.order_id WHERE i.id = ?', [$id])->fetch();
                $isPurchaseInv = !empty($invOrder['is_purchase']);
                $mpesaMessage = trim((string)($input['mpesa_message'] ?? ''));
                $parsedMpesa = $mpesaMessage !== '' ? parseOutgoingMpesaMessage($mpesaMessage) : null;
                $rawAmount = trim((string)($input['amount'] ?? ''));
                if ($rawAmount === '' && $parsedMpesa && $parsedMpesa['amount'] > 0) {
                    $rawAmount = (string)$parsedMpesa['amount'];
                }
                $amount = workspaceUnits($rawAmount, 2, 'payment amount');
                $rawRef = trim((string)($input['reference'] ?? ''));
                if ($rawRef === '' && $parsedMpesa && $parsedMpesa['code'] !== '') {
                    $rawRef = $parsedMpesa['code'];
                }
                $reference = workspaceText($rawRef, 100, 'payment reference', true);
                $account = workspaceText($input['account_paid_to'] ?? '', 150, 'account paid to', true);
                $payee = workspaceText($input['payee'] ?? '', 150, 'payee', true);
                $paymentDate = workspaceText($input['payment_date'] ?? date('Y-m-d'), 10, 'payment date', true);
                $parsed = DateTime::createFromFormat('!Y-m-d', $paymentDate);
                workspaceRequire($parsed && $parsed->format('Y-m-d') === $paymentDate && $paymentDate <= date('Y-m-d'), 'Choose a valid payment date up to today.');
                $paymentMethod = $input['method'] ?? '';
                workspaceRequire($amount > 0 && in_array($paymentMethod, ['Cash', 'M-Pesa', 'Bank', 'Other'], true), 'Enter a positive amount and a payment method.');
                if ($isPurchaseInv && $paymentMethod === 'M-Pesa') {
                    workspaceRequire($mpesaMessage !== '', 'Please paste the M-Pesa confirmation message so amount used and transaction charges are recorded.');
                }
                $rawTxCost = trim((string)($input['transaction_cost'] ?? ''));
                if ($rawTxCost === '' && $parsedMpesa) {
                    $rawTxCost = (string)$parsedMpesa['transaction_cost'];
                }
                $txCostCents = $rawTxCost !== '' ? max(0, (int)round(floatval($rawTxCost) * 100)) : 0;
                $pdo->beginTransaction();
                $changed = workspaceQuery($pdo, 'UPDATE workspace_invoices SET paid_cents = paid_cents + ?
                    WHERE id = ? AND cancelled_at IS NULL AND total_cents - paid_cents >= ?', [$amount, $id, $amount]);
                workspaceRequire($changed->rowCount() === 1, 'Invoice unavailable or the payment exceeds its balance.', 409);
                $duplicate = workspaceQuery($pdo, 'SELECT id FROM workspace_invoice_payments
                    WHERE invoice_id = ? AND reference = ?', [$id, $reference])->fetch();
                workspaceRequire(!$duplicate, 'This payment reference is already recorded for the invoice.', 409);
                workspaceQuery($pdo, 'INSERT INTO workspace_invoice_payments
                    (invoice_id, amount_cents, transaction_cost_cents, mpesa_message, method, reference, recorded_by, paid_at, account_paid_to, payee) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$id, $amount, $txCostCents, $mpesaMessage, $paymentMethod, $reference, $owner, $paymentDate . date(' H:i:s'), $account, $payee]);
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
