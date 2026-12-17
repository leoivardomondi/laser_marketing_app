<?php
/**
 * Authentication API (Production Controlled Access)
 * Handles Sign Up (Referrer with mandatory M-Pesa number & Admin approval),
 * Login, Logout, Profile, and Admin-Only Active Role Switching.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/email_alerts.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = Database::getConnection();
$action = $_GET['action'] ?? ($_POST['action'] ?? 'me');

// Read JSON input if sent via fetch POST
$rawInput = file_get_contents('php://input');
$jsonInput = !empty($rawInput) ? json_decode($rawInput, true) : [];
$requestData = array_merge($_POST, is_array($jsonInput) ? $jsonInput : []);

if ($action === 'register') {
    $name = trim($requestData['name'] ?? '');
    $email = strtolower(trim($requestData['email'] ?? ''));
    $phone = trim($requestData['phone'] ?? '');
    $password = $requestData['password'] ?? '';

    // Referrers do NOT have login access into the app.
    // Self-registration submits a Staff Access Request (default role: marketer) awaiting Admin approval.
    $role = 'marketer';

    if (empty($name) || empty($email) || empty($password)) {
        sendJsonResponse(['success' => false, 'error' => 'Name, email, and password are required.'], 400);
    }

    if (empty($phone) || strlen(preg_replace('/[^0-9]/', '', $phone)) < 9) {
        sendJsonResponse(['success' => false, 'error' => 'A valid M-Pesa / mobile phone number (e.g. 0712345678) is required.'], 400);
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        sendJsonResponse(['success' => false, 'error' => 'Please enter a valid email address.'], 400);
    }

    if (strlen($password) < 6) {
        sendJsonResponse(['success' => false, 'error' => 'Password must be at least 6 characters long.'], 400);
    }

    // Check if email already exists
    $check = $pdo->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(?)");
    $check->execute([$email]);
    if ($check->fetch()) {
        sendJsonResponse(['success' => false, 'error' => 'An account with this email already exists.'], 409);
    }

    $passwordHash = password_hash($password, PASSWORD_BCRYPT);
    $stmt = $pdo->prepare("INSERT INTO users (name, email, phone, role, account_status, password_hash) VALUES (?, ?, ?, ?, 'pending_approval', ?)");
    $stmt->execute([$name, $email, $phone, $role, $passwordHash]);

    $userId = (int)$pdo->lastInsertId();

    $newUser = [
        'id' => $userId,
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'role' => $role,
        'account_status' => 'pending_approval',
        'created_at' => date('Y-m-d H:i:s')
    ];

    // Send automated email alert to App Admin for approval
    EmailAlertService::alertNewUserRegistration($newUser);

    sendJsonResponse([
        'success' => true,
        'pending_approval' => true,
        'message' => 'Staff access request submitted! Your account is pending Admin approval before you can sign in.'
    ]);
}

if ($action === 'login') {
    $email = strtolower(trim($requestData['email'] ?? ''));
    $password = $requestData['password'] ?? '';

    if (empty($email) || empty($password)) {
        sendJsonResponse(['success' => false, 'error' => 'Email and password are required.'], 400);
    }

    // Always authenticate against Production DB first so login works cleanly
    $_SESSION['data_mode'] = 'production';
    Database::resetConnection();
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare("SELECT id, name, email, phone, role, account_status, enabled_modules, assigned_areas, password_hash FROM users WHERE LOWER(email) = LOWER(?)");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid email or password.'], 401);
    }

    // Referrers do NOT have login access into the app
    if (in_array(strtolower($user['role'] ?? ''), ['referrer', 'partner'])) {
        sendJsonResponse([
            'success' => false,
            'error' => 'Access Denied: Referrers do not have login access to this app. Referrers are registered by field staff and paid via M-Pesa.'
        ], 403);
    }

    $status = $user['account_status'] ?? 'active';
    if ($status === 'pending_approval') {
        sendJsonResponse(['success' => false, 'error' => 'Your account is awaiting Admin approval. Please contact the App Administrator to activate your access.'], 403);
    }
    if ($status === 'suspended' || $status === 'disabled') {
        sendJsonResponse(['success' => false, 'error' => 'Your account has been suspended. Please contact the App Administrator.'], 403);
    }

    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_phone'] = $user['phone'] ?? '';
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['actual_role'] = $user['role'];
    $_SESSION['user_enabled_modules'] = $user['enabled_modules'] ?? null;
    $_SESSION['user_assigned_areas'] = $user['assigned_areas'] ?? null;
    unset($_SESSION['impersonated_role']);

    // Default to production data mode on fresh login
    $_SESSION['data_mode'] = 'production';
    setcookie('lasertag_data_mode', 'production', [
        'expires' => time() + (86400 * 30),
        'path' => '/',
        'domain' => '',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'httponly' => false,
        'samesite' => 'Lax'
    ]);

    // Generate 30-day persistent auth token (saved login)
    $token = generateUserAuthToken((int)$user['id'], $user['password_hash']);
    setcookie('lasertag_auth_token', $token, [
        'expires' => time() + (86400 * 30),
        'path' => '/',
        'domain' => '',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    unset($user['password_hash']);
    $user['actual_role'] = $user['role'];
    $user['is_role_switched'] = false;
    $user['assigned_areas'] = parseAssignedAreas($user['assigned_areas'] ?? null);
    $user['effective_modules'] = getUserEffectiveModules($user);

    sendJsonResponse([
        'success' => true,
        'message' => 'Signed in successfully!',
        'token' => $token,
        'user' => $user,
        'data_mode' => getActiveDataMode(),
        'financial_lock' => Database::getFinancialLockState(),
        'available_modules' => AVAILABLE_MODULES
    ]);
}

if ($action === 'me') {
    $user = getBearerOrSessionUser();
    if (!$user) {
        sendJsonResponse(['success' => false, 'authenticated' => false]);
    }

    // Refresh persistent token
    $token = null;
    try {
        $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
        $stmt->execute([$user['id']]);
        $hash = $stmt->fetchColumn();
        if ($hash) {
            $token = generateUserAuthToken((int)$user['id'], $hash);
        }
    } catch (\Throwable $e) {}

    sendJsonResponse([
        'success' => true,
        'authenticated' => true,
        'token' => $token,
        'user' => $user,
        'data_mode' => getActiveDataMode(),
        'financial_lock' => Database::getFinancialLockState(),
        'available_modules' => AVAILABLE_MODULES
    ]);
}

if ($action === 'logout') {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    setcookie('lasertag_auth_token', '', [
        'expires' => time() - 42000,
        'path' => '/',
        'domain' => '',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    setcookie('lasertag_data_mode', 'production', [
        'expires' => time() - 42000,
        'path' => '/',
        'domain' => '',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'httponly' => false,
        'samesite' => 'Lax'
    ]);
    session_destroy();
    sendJsonResponse(['success' => true, 'message' => 'Logged out successfully.']);
}

// STRICTLY ADMIN-ONLY ACTIVE ROLE SWITCHER (Preview any operational role without fake accounts)
if ($action === 'switch_active_role' || $action === 'switch_demo_role') {
    $authUser = requireAuth();

    if (!isActualAdmin($authUser)) {
        sendJsonResponse([
            'success' => false,
            'error' => 'Access Denied: Only App Admin can switch active roles.'
        ], 403);
    }

    $validRoles = ['admin', 'manager', 'marketer', 'installer', 'marketer_installer'];
    $targetRole = strtolower(trim($requestData['role'] ?? 'admin'));
    if (!in_array($targetRole, $validRoles)) {
        sendJsonResponse(['success' => false, 'error' => 'Invalid target role. Referrers do not have app access.'], 400);
    }

    if ($targetRole === 'admin') {
        unset($_SESSION['impersonated_role']);
    } else {
        $_SESSION['impersonated_role'] = $targetRole;
    }

    $updatedUser = getBearerOrSessionUser();
    sendJsonResponse([
        'success' => true,
        'message' => 'Active role view switched to ' . strtoupper($targetRole),
        'user' => $updatedUser,
        'data_mode' => getActiveDataMode(),
        'available_modules' => AVAILABLE_MODULES
    ]);
}

sendJsonResponse(['success' => false, 'error' => 'Invalid action.'], 400);
