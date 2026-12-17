<?php
/**
 * App Settings & Dynamic Administration API
 * RESTRICTED EXCLUSIVELY TO APP ADMIN.
 * Managers and field staff are strictly denied access (403 Forbidden).
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/email_alerts.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = Database::getConnection();
$action = $_GET['action'] ?? ($_POST['action'] ?? 'status');
$authUser = requireAuth();

// Strict Access Enforcement: Only App Admin has access to administration & settings
if (!isActualAdmin($authUser)) {
    sendJsonResponse([
        'success' => false,
        'error' => 'Access Denied: App administration, mail settings, and user management are restricted exclusively to App Admin.'
    ], 403);
}

// Read JSON input if sent via fetch POST
$rawInput = file_get_contents('php://input');
$jsonInput = !empty($rawInput) ? json_decode($rawInput, true) : [];
$requestData = array_merge($_POST, is_array($jsonInput) ? $jsonInput : []);

// -------------------------------------------------------------
// 0. TOGGLE DATA MODE (PRODUCTION vs DEMO DATA) - ADMIN ONLY
// -------------------------------------------------------------
if ($action === 'set_data_mode') {
    $mode = strtolower(trim($requestData['mode'] ?? 'production'));
    if (!in_array($mode, ['production', 'demo'])) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid data mode. Use production or demo.'], 400);
    }

    $_SESSION['data_mode'] = $mode;
    setcookie('lasertag_data_mode', $mode, [
        'expires' => time() + (86400 * 30),
        'path' => '/',
        'domain' => '',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'httponly' => false,
        'samesite' => 'Lax'
    ]);

    Database::resetConnection();
    $pdo = Database::getConnection();

    $pinsCount = (int)$pdo->query("SELECT COUNT(*) FROM pinned_locations")->fetchColumn();
    $salesCount = (int)$pdo->query("SELECT COUNT(*) FROM sales_bookings")->fetchColumn();
    $usersCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

    sendJsonResponse([
        'success' => true,
        'data_mode' => $mode,
        'sqlite_file' => basename(Database::getActiveSqlitePath()),
        'message' => $mode === 'demo'
            ? 'Switched to DEMO DATA mode (isolated demo database). Production data is untouched.'
            : 'Switched back to PRODUCTION DATA mode (live database).',
        'stats' => [
            'users' => $usersCount,
            'pins' => $pinsCount,
            'bookings' => $salesCount
        ]
    ]);
}

if ($action === 'reset_demo_data') {
    $demoPath = defined('SQLITE_DEMO_DB_PATH') ? SQLITE_DEMO_DB_PATH : (__DIR__ . '/laser_marketing_demo.sqlite');
    Database::resetConnection();
    foreach ([$demoPath, $demoPath . '-wal', $demoPath . '-shm'] as $f) {
        if (file_exists($f)) {
            @unlink($f);
        }
    }
    $prevMode = $_SESSION['data_mode'] ?? 'production';
    $_SESSION['data_mode'] = 'demo';
    Database::getConnection();
    $_SESSION['data_mode'] = $prevMode;
    Database::resetConnection();

    sendJsonResponse([
        'success' => true,
        'message' => 'Demo dataset has been reset and freshly re-seeded.'
    ]);
}

// -------------------------------------------------------------
// 0b. ADMIN-ONLY: UNLOCK / RE-LOCK FINANCIAL RECORDS FOR EDITING
// -------------------------------------------------------------
if ($action === 'set_financial_lock') {
    $unlock = !empty($requestData['unlocked']) && $requestData['unlocked'] !== '0' && $requestData['unlocked'] !== 'false';
    $reason = trim((string)($requestData['reason'] ?? ''));

    $oldState = Database::getFinancialLockState();
    $now = date('Y-m-d H:i:s');

    if ($unlock) {
        Database::setSetting('financial_records_unlocked', '1');
        Database::setSetting('financial_unlocked_by', $authUser['name']);
        Database::setSetting('financial_unlocked_at', $now);
        Database::setSetting('financial_unlock_reason', $reason !== '' ? $reason : 'Admin unlocked financial records for editing');
    } else {
        Database::setSetting('financial_records_unlocked', '0');
        Database::setSetting('financial_unlock_reason', $reason);
    }

    Database::logChange(
        'financial_lock',
        0,
        'Financial Records Lock',
        $unlock ? 'unlock_financial_records' : 'lock_financial_records',
        $authUser,
        ['financial_records_unlocked' => $oldState['unlocked'] ? 'UNLOCKED' : 'LOCKED'],
        ['financial_records_unlocked' => $unlock ? 'UNLOCKED' : 'LOCKED'],
        $reason !== '' ? $reason : ($unlock ? 'Unlocked by Admin' : 'Re-locked by Admin')
    );

    sendJsonResponse([
        'success' => true,
        'financial_lock' => Database::getFinancialLockState(),
        'message' => $unlock
            ? 'Financial records UNLOCKED for editing. Remember to re-lock when done. All edits are logged.'
            : 'Financial records are now LOCKED against editing.'
    ]);
}

// -------------------------------------------------------------
// 1. GET SYSTEM STATUS & ALL APP SETTINGS
// -------------------------------------------------------------
if ($action === 'status' || $action === 'get_settings') {
    $sqlitePath = Database::getActiveSqlitePath();
    $dbSize = file_exists($sqlitePath) ? round(filesize($sqlitePath) / 1024, 2) . ' KB' : 'N/A';

    $usersCount = $pdo->query("SELECT COUNT(*) FROM users WHERE role NOT IN ('referrer', 'partner')")->fetchColumn();
    $pinsCount = $pdo->query("SELECT COUNT(*) FROM pinned_locations")->fetchColumn();
    $referrersCount = $pdo->query("SELECT COUNT(*) FROM referrers")->fetchColumn();
    $areasCount = $pdo->query("
        SELECT COUNT(*) FROM (
            SELECT LOWER(TRIM(COALESCE(county,''))) || '|' || LOWER(TRIM(COALESCE(sub_county,''))) || '|' || LOWER(TRIM(COALESCE(area_ward,''))) AS area_key FROM pinned_locations
            UNION
            SELECT LOWER(TRIM(COALESCE(county,''))) || '|' || LOWER(TRIM(COALESCE(sub_county,''))) || '|' || LOWER(TRIM(COALESCE(area_name,''))) AS area_key FROM referrers
        ) WHERE area_key != '||'
    ")->fetchColumn();
    $salesCount = $pdo->query("SELECT COUNT(*) FROM sales_bookings")->fetchColumn();
    $revenue = $pdo->query("SELECT COALESCE(SUM(paid_amount), 0) FROM sales_bookings WHERE payment_approval_status = 'approved' OR payment_approval_status IS NULL")->fetchColumn();

    $settings = Database::getAllSettings();
    $dbHealth = Database::checkHealth();

    // Mask password for security
    if (!empty($settings['smtp_password'])) {
        $settings['smtp_password_masked'] = '••••••••••••';
    } else {
        $settings['smtp_password_masked'] = '';
    }

    sendJsonResponse([
        'success' => true,
        'data_mode' => Database::getDataMode(),
        'settings' => $settings,
        'db_health' => $dbHealth,
        'system' => [
            'app_name' => APP_NAME,
            'app_admin' => SUPER_ADMIN_NAME,
            'admin_email' => SUPER_ADMIN_EMAIL,
            'data_mode' => Database::getDataMode(),
            'php_version' => phpversion(),
            'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? 'Apache/cPanel',
            'db_driver' => Database::getDriver(),
            'sqlite_file' => basename($sqlitePath),
            'sqlite_size' => $dbSize,
            'wal_mode' => $dbHealth['journal_mode'] ?? 'WAL',
            'db_status' => $dbHealth['status'] ?? 'unknown',
            'stats' => [
                'users' => (int)$usersCount,
                'pins' => (int)$pinsCount,
                'areas' => (int)$areasCount,
                'referrers' => (int)$referrersCount,
                'bookings' => (int)$salesCount,
                'revenue' => (float)$revenue
            ]
        ]
    ]);
}

// -------------------------------------------------------------
// 1b. DEDICATED DATABASE HEALTH CHECK
// -------------------------------------------------------------
if ($action === 'db_status') {
    $health = Database::checkHealth();
    sendJsonResponse([
        'success' => true,
        'health' => $health
    ]);
}

// -------------------------------------------------------------
// 1c. RECONNECT & RE-INITIALIZE SQLITE DATABASE
// -------------------------------------------------------------
if ($action === 'reconnect_db') {
    $health = Database::forceReconnect();
    sendJsonResponse([
        'success' => $health['connected'] ?? false,
        'message' => $health['message'] ?? 'Database reconnected.',
        'health' => $health
    ]);
}

// -------------------------------------------------------------
// 2. SAVE DYNAMIC APP SETTINGS
// -------------------------------------------------------------
if ($action === 'save_settings') {
    $allowedKeys = [
        'mail_driver', 'smtp_host', 'smtp_port', 'smtp_encryption',
        'smtp_username', 'smtp_from_email', 'smtp_from_name',
        'alert_email', 'send_email_alerts', 'alert_on_pin',
        'alert_on_booking', 'alert_on_job_done', 'alert_on_signup',
        'alert_on_referrer', 'alert_on_pending_approval',
        'biz_name', 'biz_phone', 'biz_email', 'biz_location',
        'pricing_exterior_only', 'pricing_tyres_addon', 'pricing_mirrors_only',
        'default_commission', 'receipt_footer', 'paystack_public_key', 'paystack_secret_key'
    ];

    $saved = 0;
    foreach ($allowedKeys as $key) {
        if (isset($requestData[$key])) {
            Database::setSetting($key, (string)$requestData[$key]);
            $saved++;
        }
    }

    // Handle password separately so an empty field doesn't overwrite an existing password
    if (!empty($requestData['smtp_password'])) {
        Database::setSetting('smtp_password', (string)$requestData['smtp_password']);
        $saved++;
    }

    sendJsonResponse([
        'success' => true,
        'message' => "Successfully updated $saved dynamic application settings.",
        'settings' => Database::getAllSettings()
    ]);
}

// -------------------------------------------------------------
// 3. TEST SMTP / EMAIL SERVER WITH LIVE DIAGNOSTICS
// -------------------------------------------------------------
if ($action === 'test_smtp' || $action === 'test_email') {
    $recipient = trim($requestData['recipient'] ?? Database::getSetting('alert_email', SUPER_ADMIN_EMAIL));
    if (empty($recipient) || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        $recipient = SUPER_ADMIN_EMAIL;
    }

    // Allow overriding config with live test parameters from the form
    $overrideConfig = null;
    if (!empty($requestData['mail_driver'])) {
        $overrideConfig = [
            'mail_driver' => $requestData['mail_driver'],
            'host' => trim($requestData['smtp_host'] ?? Database::getSetting('smtp_host', 'localhost')),
            'port' => intval($requestData['smtp_port'] ?? Database::getSetting('smtp_port', 465)),
            'encryption' => strtolower(trim($requestData['smtp_encryption'] ?? Database::getSetting('smtp_encryption', 'ssl'))),
            'username' => trim($requestData['smtp_username'] ?? Database::getSetting('smtp_username', '')),
            'password' => !empty($requestData['smtp_password']) ? $requestData['smtp_password'] : Database::getSetting('smtp_password', ''),
            'from_email' => trim($requestData['smtp_from_email'] ?? Database::getSetting('smtp_from_email', SUPER_ADMIN_EMAIL)),
            'from_name' => trim($requestData['smtp_from_name'] ?? Database::getSetting('smtp_from_name', APP_NAME))
        ];
    }

    $diagnostics = [];
    $sent = EmailAlertService::testMail($recipient, $overrideConfig, $diagnostics);

    sendJsonResponse([
        'success' => true,
        'sent' => $sent,
        'recipient' => $recipient,
        'diagnostics' => $diagnostics,
        'message' => $sent 
            ? "Test email successfully delivered to $recipient." 
            : "Test email dispatch failed. Review socket diagnostics below."
    ]);
}

// -------------------------------------------------------------
// 4. RETRIEVE RECENT EMAIL ACTIVITY LOGS
// -------------------------------------------------------------
if ($action === 'email_logs') {
    $logs = EmailAlertService::getRecentLogs(30);
    sendJsonResponse([
        'success' => true,
        'logs' => $logs
    ]);
}

// -------------------------------------------------------------
// 5. LIST OPERATIONAL USERS (With Modular Effective Permissions & Assigned Areas)
// -------------------------------------------------------------
if (in_array($action, ['create_user', 'update_user_status', 'update_user_access', 'delete_user'], true)) {
    if (!isAdminRole($authUser) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJsonResponse(['success'=>false, 'error'=>'Switch to the administrator account to manage users.'], 403);
    }
    if (isset($requestData['modules']) && (!is_array($requestData['modules']) || !$requestData['modules']
        || array_diff($requestData['modules'], array_keys(AVAILABLE_MODULES)))) {
        sendJsonResponse(['success'=>false, 'error'=>'Select at least one valid app, or archive the employee.'], 400);
    }
    $targetId = (int)($requestData['user_id'] ?? 0);
    if ($targetId && $action === 'delete_user') {
        $busy = $pdo->prepare("SELECT 1 FROM workspace_machines WHERE installer_id = ?
            UNION ALL SELECT 1 FROM workspace_stock WHERE holder_id = ? AND quantity_units > 0
            UNION ALL SELECT 1 FROM workspace_order_projects WHERE installer_id = ? AND status NOT IN ('completed','cancelled')");
        $busy->execute([$targetId, $targetId, $targetId]);
        if ($busy->fetchColumn()) {
            sendJsonResponse(['success'=>false, 'error'=>'Reassign stock and machines and close active projects before deleting the account. Archive it to block sign-in immediately.'], 409);
        }
    }
}

if ($action === 'users') {
    $stmt = $pdo->query("SELECT id, name, email, phone, role, account_status, enabled_modules, assigned_areas, created_at FROM users ORDER BY id ASC");
    $users = $stmt->fetchAll();
    foreach ($users as &$u) {
        $u['account_status'] = $u['account_status'] ?? 'active';
        $u['assigned_areas'] = parseAssignedAreas($u['assigned_areas'] ?? null);
        $u['effective_modules'] = getUserEffectiveModules($u);
    }
    unset($u);
    sendJsonResponse([
        'success' => true,
        'users' => $users,
        'available_modules' => AVAILABLE_MODULES
    ]);
}

// -------------------------------------------------------------
// 6. CREATE NEW USER (Pre-approved by Admin)
// -------------------------------------------------------------
if ($action === 'create_user') {
    $name = trim($requestData['name'] ?? '');
    $email = strtolower(trim($requestData['email'] ?? ''));
    $phone = trim($requestData['phone'] ?? '');
    $validRoles = ['marketer', 'sales', 'technician', 'installer', 'marketer_installer', 'manager', 'admin'];
    $role = in_array($requestData['role'] ?? '', $validRoles) ? $requestData['role'] : 'marketer';
    $password = $requestData['password'] ?? '';
    $customModules = isset($requestData['modules']) && is_array($requestData['modules']) ? json_encode(array_values($requestData['modules'])) : null;
    $assignedAreas = parseAssignedAreas($requestData['assigned_areas'] ?? []);
    $assignedAreasJson = !empty($assignedAreas) ? json_encode($assignedAreas, JSON_UNESCAPED_UNICODE) : null;

    if (empty($name) || empty($email) || strlen($password) < 6) {
        sendJsonResponse(['success' => false, 'error' => 'Name, email, and a password (min 6 characters) are required.'], 400);
    }

    $chk = $pdo->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(?)");
    $chk->execute([$email]);
    if ($chk->fetch()) {
        sendJsonResponse(['success' => false, 'error' => 'A user with this email already exists.'], 409);
    }

    $hash = password_hash($password, PASSWORD_BCRYPT);
    $ins = $pdo->prepare("INSERT INTO users (name, email, phone, role, account_status, enabled_modules, assigned_areas, created_by, password_hash) VALUES (?, ?, ?, ?, 'active', ?, ?, ?, ?)");
    $ins->execute([$name, $email, $phone, $role, $customModules, $assignedAreasJson, $authUser['id'], $hash]);

    $roleLabel = ($role === 'marketer_installer') ? 'MARKETER + INSTALLER' : strtoupper($role);
    sendJsonResponse([
        'success' => true,
        'id' => (int)$pdo->lastInsertId(),
        'message' => "User '$name' added and activated with role: $roleLabel."
    ]);
}

// -------------------------------------------------------------
// 6b. CONTROLLED ACCESS: APPROVE / SUSPEND USER ACCOUNT
// -------------------------------------------------------------
if ($action === 'update_user_status') {
    $userId = intval($requestData['user_id'] ?? 0);
    $newStatus = strtolower(trim($requestData['account_status'] ?? 'active'));
    $validStatuses = ['active', 'pending_approval', 'suspended'];

    if ($userId <= 0 || !in_array($newStatus, $validStatuses)) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid user ID or account status.'], 400);
    }

    $chk = $pdo->prepare("SELECT id, name, email, role, account_status FROM users WHERE id = ?");
    $chk->execute([$userId]);
    $target = $chk->fetch();
    if (!$target) {
        sendJsonResponse(['success' => false, 'error' => 'User account not found.'], 404);
    }

    if (($userId === 1 || $userId === (int)$authUser['id'] || strtolower($target['email']) === strtolower(SUPER_ADMIN_EMAIL)) && $newStatus !== 'active') {
        sendJsonResponse(['success' => false, 'error' => 'Root Super Admin account cannot be suspended.'], 403);
    }

    $pdo->prepare("UPDATE users SET account_status = ? WHERE id = ?")->execute([$newStatus, $userId]);
    Database::logChange('user', $userId, $target['name'] . ' (' . $target['email'] . ')', 'update_user_status', $authUser,
        ['account_status' => $target['account_status'] ?? 'active'], ['account_status' => $newStatus], 'Admin updated account status');

    sendJsonResponse([
        'success' => true,
        'message' => "Account status for '{$target['name']}' updated to " . strtoupper(str_replace('_', ' ', $newStatus)) . "."
    ]);
}

// -------------------------------------------------------------
// 7. ADMIN ROLE CHANGER: Update User Role (Marketer / Installer / Both / Manager / Admin)
// -------------------------------------------------------------
if ($action === 'update_user_role') {
    $userId = intval($requestData['user_id'] ?? 0);
    $newRole = strtolower(trim($requestData['role'] ?? ''));
    $validRoles = ['marketer', 'sales', 'technician', 'installer', 'marketer_installer', 'manager', 'admin'];

    if ($userId <= 0 || !in_array($newRole, $validRoles)) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid user ID or staff role. Referrers do not have app access.'], 400);
    }

    $chk = $pdo->prepare("SELECT id, name, email, role, enabled_modules, assigned_areas FROM users WHERE id = ?");
    $chk->execute([$userId]);
    $user = $chk->fetch();

    if (!$user) {
        sendJsonResponse(['success' => false, 'error' => 'User account not found.'], 404);
    }

    // Safety check: protect Root Super Admin Leoivard Ongule from demotion
    if (($userId === 1 || strtolower($user['email']) === strtolower(SUPER_ADMIN_EMAIL)) && $newRole !== 'admin') {
        sendJsonResponse(['success' => false, 'error' => 'Root Super Admin Leoivard Ongule role cannot be demoted.'], 403);
    }

    // Reset enabled_modules to NULL on role switch so the new role's default app areas apply cleanly
    // (unless caller explicitly requested keep_modules=1)
    $keepModules = !empty($requestData['keep_modules']);
    if ($keepModules) {
        $pdo->prepare("UPDATE users SET role = ? WHERE id = ?")->execute([$newRole, $userId]);
    } else {
        $pdo->prepare("UPDATE users SET role = ?, enabled_modules = NULL WHERE id = ?")->execute([$newRole, $userId]);
        $user['enabled_modules'] = null;
    }

    Database::logChange('user', $userId, $user['name'] . ' (' . $user['email'] . ')', 'update_user_role', $authUser,
        ['role' => $user['role']], ['role' => $newRole], 'Admin changed staff role');

    $user['role'] = $newRole;
    $effective = getUserEffectiveModules($user);
    $roleLabel = ($newRole === 'marketer_installer') ? 'MARKETER + INSTALLER' : strtoupper($newRole);

    sendJsonResponse([
        'success' => true,
        'message' => "Role for '{$user['name']}' updated to {$roleLabel} (" . count($effective) . " app areas active).",
        'user' => [
            'id' => $userId,
            'name' => $user['name'],
            'email' => $user['email'],
            'role' => $newRole,
            'assigned_areas' => parseAssignedAreas($user['assigned_areas'] ?? null),
            'effective_modules' => $effective
        ]
    ]);
}

// -------------------------------------------------------------
// 8. FULL ADMIN USER ACCESS MANAGER (Profile, Role, App Areas/Modules & Territory Areas)
// -------------------------------------------------------------
if ($action === 'update_user_access') {
    $userId = intval($requestData['user_id'] ?? 0);
    if ($userId <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid user ID.'], 400);
    }

    $chk = $pdo->prepare("SELECT id, name, email, phone, role, account_status, enabled_modules, assigned_areas FROM users WHERE id = ?");
    $chk->execute([$userId]);
    $existing = $chk->fetch();
    if (!$existing) {
        sendJsonResponse(['success' => false, 'error' => 'User account not found.'], 404);
    }

    $isRootAdmin = ($userId === 1 || strtolower($existing['email']) === strtolower(SUPER_ADMIN_EMAIL));

    $name = trim((string)($requestData['name'] ?? $existing['name']));
    $phone = trim((string)($requestData['phone'] ?? ($existing['phone'] ?? '')));
    $validRoles = ['marketer', 'sales', 'technician', 'installer', 'marketer_installer', 'manager', 'admin'];
    $role = isset($requestData['role']) && in_array(strtolower(trim($requestData['role'])), $validRoles)
        ? strtolower(trim($requestData['role']))
        : $existing['role'];
    $validStatuses = ['active', 'pending_approval', 'suspended'];
    $status = isset($requestData['account_status']) && in_array(strtolower(trim($requestData['account_status'])), $validStatuses)
        ? strtolower(trim($requestData['account_status']))
        : ($existing['account_status'] ?? 'active');

    if ($name === '') {
        sendJsonResponse(['success' => false, 'error' => 'User name cannot be empty.'], 400);
    }
    if ($isRootAdmin) {
        $role = 'admin';
        $status = 'active';
    }

    if ($userId === (int)$authUser['id'] && ($status !== 'active' || $role !== 'admin')) {
        sendJsonResponse(['success'=>false, 'error'=>'You cannot remove your own administrator access.'], 403);
    }
    $email = strtolower(trim((string)($requestData['email'] ?? $existing['email'])));
    if ($isRootAdmin && $email !== strtolower($existing['email'])) {
        sendJsonResponse(['success'=>false, 'error'=>'The root sign-in email is configured separately.'], 403);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
        sendJsonResponse(['success'=>false, 'error'=>'Enter a valid email address.'], 400);
    }
    $other = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = ? AND id != ?');
    $other->execute([$email, $userId]);
    if ($other->fetchColumn()) sendJsonResponse(['success'=>false,'error'=>'That sign-in email is already in use.'],409);

    // Sanitize App Areas / Modules
    $validKeys = array_keys(AVAILABLE_MODULES);
    $modules = isset($requestData['modules']) && is_array($requestData['modules'])
        ? array_values(array_unique(array_filter($requestData['modules'], function ($m) use ($validKeys) { return in_array($m, $validKeys); })))
        : getUserEffectiveModules($existing);
    if ($isRootAdmin && !in_array('app_admin', $modules)) {
        $modules[] = 'app_admin';
    }
    $jsonModules = json_encode($modules);

    // Sanitize Territory Areas (Counties / Areas / Wards)
    $assignedAreas = array_key_exists('assigned_areas', $requestData)
        ? parseAssignedAreas($requestData['assigned_areas'])
        : parseAssignedAreas($existing['assigned_areas'] ?? null);
    if ($role === 'admin' || $role === 'manager') {
        // Admin and Manager always retain access to all areas
        $assignedAreas = [];
    }
    $jsonAreas = !empty($assignedAreas) ? json_encode($assignedAreas, JSON_UNESCAPED_UNICODE) : null;

    // Optional Password Reset
    $newPass = (string)($requestData['new_password'] ?? '');
    if ($newPass !== '' && strlen($newPass) < 6) {
        sendJsonResponse(['success' => false, 'error' => 'New password must be at least 6 characters long.'], 400);
    }

    if ($newPass !== '') {
        $hash = password_hash($newPass, PASSWORD_BCRYPT);
        $pdo->prepare("UPDATE users SET name = ?, email = ?, phone = ?, role = ?, account_status = ?, enabled_modules = ?, assigned_areas = ?, password_hash = ? WHERE id = ?")
            ->execute([$name, $email, $phone, $role, $status, $jsonModules, $jsonAreas, $hash, $userId]);
    } else {
        $pdo->prepare("UPDATE users SET name = ?, email = ?, phone = ?, role = ?, account_status = ?, enabled_modules = ?, assigned_areas = ? WHERE id = ?")
            ->execute([$name, $email, $phone, $role, $status, $jsonModules, $jsonAreas, $userId]);
    }

    $oldAreasStr = implode(', ', parseAssignedAreas($existing['assigned_areas'] ?? null)) ?: 'All Areas';
    $newAreasStr = implode(', ', $assignedAreas) ?: 'All Areas';
    $oldModsStr = implode(', ', getUserEffectiveModules($existing));
    $newModsStr = implode(', ', $modules);

    Database::logChange(
        'user',
        $userId,
        $name . ' (' . $existing['email'] . ')',
        'update_user_access',
        $authUser,
        [
            'name' => $existing['name'],
            'email' => $existing['email'],
            'phone' => $existing['phone'] ?? '',
            'role' => $existing['role'],
            'account_status' => $existing['account_status'] ?? 'active',
            'app_areas' => $oldModsStr,
            'territory_areas' => $oldAreasStr
        ],
        [
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'role' => $role,
            'account_status' => $status,
            'app_areas' => $newModsStr,
            'territory_areas' => $newAreasStr
        ],
        $newPass !== '' ? 'Admin updated user access & reset password' : 'Admin updated user access & areas'
    );

    sendJsonResponse([
        'success' => true,
        'message' => "Access updated for '{$name}': " . count($modules) . " app area(s) & " . (empty($assignedAreas) ? 'All Territory Areas' : count($assignedAreas) . ' assigned area(s)') . ".",
        'user' => [
            'id' => $userId,
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'role' => $role,
            'account_status' => $status,
            'enabled_modules' => $modules,
            'effective_modules' => $modules,
            'assigned_areas' => $assignedAreas
        ]
    ]);
}

// -------------------------------------------------------------
// 8b. MODULAR APP MANAGER: Activate / Deactivate Modules Per User (Backwards Compatible)
// -------------------------------------------------------------
if ($action === 'update_user_modules') {
    $userId = intval($requestData['user_id'] ?? 0);
    $modules = $requestData['modules'] ?? [];

    if ($userId <= 0 || !is_array($modules)) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid user ID or module payload.'], 400);
    }

    // Filter to only recognized module keys
    $validKeys = array_keys(AVAILABLE_MODULES);
    $sanitized = [];
    foreach ($modules as $m) {
        if (in_array($m, $validKeys)) {
            $sanitized[] = $m;
        }
    }
    $sanitized = array_values(array_unique($sanitized));

    $chk = $pdo->prepare("SELECT id, name, email, role FROM users WHERE id = ?");
    $chk->execute([$userId]);
    $user = $chk->fetch();

    if (!$user) {
        sendJsonResponse(['success' => false, 'error' => 'User not found.'], 404);
    }

    // Root admin must always retain app_admin
    $isRootAdmin = ($userId === 1 || strtolower($user['email']) === strtolower(SUPER_ADMIN_EMAIL));
    if ($isRootAdmin && !in_array('app_admin', $sanitized)) {
        $sanitized[] = 'app_admin';
    }

    $jsonModules = json_encode($sanitized);
    $upd = $pdo->prepare("UPDATE users SET enabled_modules = ? WHERE id = ?");
    $upd->execute([$jsonModules, $userId]);

    sendJsonResponse([
        'success' => true,
        'message' => "Modules updated for '{$user['name']}': " . count($sanitized) . " apps active.",
        'enabled_modules' => $sanitized
    ]);
}

// -------------------------------------------------------------
// 8c. DELETE USER ACCOUNT (Non-Root, Non-Self Only)
// -------------------------------------------------------------
if ($action === 'delete_user') {
    $userId = intval($requestData['user_id'] ?? 0);
    if ($userId <= 0) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid user ID.'], 400);
    }
    if ($userId === (int)$authUser['id']) {
        sendJsonResponse(['success' => false, 'error' => 'You cannot delete your own active Admin account.'], 403);
    }
    $chk = $pdo->prepare("SELECT id, name, email, role FROM users WHERE id = ?");
    $chk->execute([$userId]);
    $target = $chk->fetch();
    if (!$target) {
        sendJsonResponse(['success' => false, 'error' => 'User account not found.'], 404);
    }
    if ($userId === 1 || strtolower($target['email']) === strtolower(SUPER_ADMIN_EMAIL)) {
        sendJsonResponse(['success' => false, 'error' => 'Root Super Admin account cannot be deleted.'], 403);
    }

    $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
    Database::logChange('user', $userId, $target['name'] . ' (' . $target['email'] . ')', 'delete_user', $authUser,
        ['account_status' => 'active', 'role' => $target['role']], ['account_status' => 'deleted', 'role' => ''], 'Admin deleted user account');

    sendJsonResponse([
        'success' => true,
        'message' => "User account '{$target['name']}' ({$target['email']}) deleted."
    ]);
}

// -------------------------------------------------------------
// 9. DOWNLOAD SQLITE BACKUP
// -------------------------------------------------------------
if ($action === 'backup_db') {
    $sqlitePath = Database::getActiveSqlitePath();
    if (!file_exists($sqlitePath)) {
        die("SQLite database file not found.");
    }

    $modeLabel = Database::getDataMode();
    $filename = "laser_marketing_{$modeLabel}_backup_" . date('Y-m-d_His') . ".sqlite";
    header('Content-Type: application/x-sqlite3');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($sqlitePath));
    readfile($sqlitePath);
    exit;
}

sendJsonResponse(['success' => false, 'error' => 'Invalid action.'], 400);
