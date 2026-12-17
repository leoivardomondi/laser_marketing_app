<?php
/**
 * Application Configuration
 * Works seamlessly on cPanel Shared Hosting (Apache + PHP 7.4/8.x + MySQL)
 * Automatically falls back to SQLite if MySQL is not configured yet.
 */

// Error reporting (set to 0 for strict production)
error_reporting(E_ALL & ~E_NOTICE);
ini_set('display_errors', 0);

// Session & Auth Persistence Configuration (30-day lifetime for saved logins)
ini_set('session.gc_maxlifetime', 2592000); // 30 days in seconds
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 2592000, // 30 days
        'path' => '/',
        'domain' => '',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
}

// Generate a private, random value for each installation.
define('AUTH_SECRET', '');

// -------------------------------------------------------------
// 1. BUSINESS PROFILE & SETTINGS
// -------------------------------------------------------------
define('APP_NAME', 'LaserTag Pro Kenya');
define('APP_TAGLINE', 'Vehicle Anti-Theft Laser Engraving & Field Marketing Tracker');
define('CURRENCY', 'KES');
define('DEFAULT_COMMISSION_PER_CAR', 200); // KES 200 referrer commission for services KES 3,000 and above
define('REFERRER_MIN_SERVICE_AMOUNT', 3000); // Minimum service value (KES) for KES 200 referrer commission
define('MARKETER_COMMISSION_RATE', 0.10); // 10% marketer commission on any service from their recorded referrer or added area

// Business contact for receipts & notifications
define('BIZ_PHONE', '+254112831700');
define('BIZ_EMAIL', 'leoivardomondi@flowcode.co.ke');
define('BIZ_LOCATION', 'Maziwa Road, Kakamega & Along Obote Road, Kisumu');

// Official M-Pesa Pochi La Biashara Payment Details (M-Pesa ONLY)
define('MPESA_POCHI_NUMBER', '0112831700');
define('MPESA_POCHI_NAME', 'LEOIVARD ONGULE');

// Super Admin & Email Notification Settings
// Uses default public / cPanel mail server (standard PHP mail())
define('SUPER_ADMIN_NAME', 'Leoivard Ongule');
define('SUPER_ADMIN_EMAIL', 'admin@example.com');
define('SUPER_ADMIN_DEFAULT_PASS', '');
if (strlen(AUTH_SECRET) < 32 || strlen(SUPER_ADMIN_DEFAULT_PASS) < 12 || SUPER_ADMIN_EMAIL === 'admin@example.com') {
    http_response_code(503);
    exit('Complete the administrator and authentication settings in api/config.php.');
}
define('MANAGER_ALERT_EMAIL', 'manager@example.com');
define('SEND_EMAIL_ALERTS', false); // Active using default public mail server

// -------------------------------------------------------------
// 2. DATABASE CONFIGURATION (Active: SQLite File Storage)
// -------------------------------------------------------------
// Storing data in SQLite: zero configuration, instant persistence, no MySQL setup required.
// Change to 'mysql' in the future if switching to a dedicated cPanel MySQL database.
define('DB_DRIVER', 'sqlite'); // 'sqlite' (Active default) or 'mysql'
define('SQLITE_DB_PATH', __DIR__ . '/laser_marketing.sqlite');
define('SQLITE_DEMO_DB_PATH', __DIR__ . '/laser_marketing_demo.sqlite');

// Optional MySQL parameters (active only if DB_DRIVER is switched to 'mysql')
define('DB_HOST', 'localhost');
define('DB_NAME', 'laser_marketing_db'); // cPanel database name, e.g. 'cpaneluser_lasertag'
define('DB_USER', 'root');                // cPanel database username, e.g. 'cpaneluser_dbuser'
define('DB_PASS', '');                    // Database password
define('DB_PORT', '3306');

// -------------------------------------------------------------
// 3. PAYSTACK / M-PESA CONFIGURATION
// -------------------------------------------------------------
// Get your API keys from Paystack Dashboard (Settings -> API Keys & Webhooks)
// Test keys start with pk_test_ and sk_test_
// Live keys start with pk_live_ and sk_live_
define('PAYSTACK_PUBLIC_KEY', 'pk_test_sample_public_key_here');
define('PAYSTACK_SECRET_KEY', 'sk_test_sample_secret_key_here');
define('PAYSTACK_CALLBACK_URL', 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/api/paystack.php?action=verify');

// -------------------------------------------------------------
// 4. HELPER FUNCTIONS
// -------------------------------------------------------------
function sendJsonResponse($data, $statusCode = 200) {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function sanitizeInput($data) {
    if (is_array($data)) {
        return array_map('sanitizeInput', $data);
    }
    return htmlspecialchars(trim((string)$data), ENT_QUOTES, 'UTF-8');
}

/**
 * Generate a secure, tamper-proof persistent auth token (saved login)
 */
function generateUserAuthToken(int $userId, string $passwordHash): string {
    $payload = $userId . ':' . hash_hmac('sha256', $userId . ':' . $passwordHash, AUTH_SECRET);
    return base64_encode($payload);
}

/**
 * Verify a persistent auth token and return the user ID if valid
 */
function verifyUserAuthToken(string $token): ?int {
    $decoded = base64_decode($token, true);
    if (!$decoded || strpos($decoded, ':') === false) {
        return null;
    }
    [$userIdStr, $hmac] = explode(':', $decoded, 2);
    $userId = (int)$userIdStr;
    if ($userId <= 0) {
        return null;
    }

    try {
        require_once __DIR__ . '/db.php';
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT id, password_hash FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        $expectedHmac = hash_hmac('sha256', $userId . ':' . $row['password_hash'], AUTH_SECRET);
        if (hash_equals($expectedHmac, $hmac)) {
            return $userId;
        }
    } catch (\Throwable $e) {
        return null;
    }

    return null;
}

function parseAssignedAreas($raw): array {
    if (is_array($raw)) {
        $arr = $raw;
    } elseif (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        $arr = is_array($decoded) ? $decoded : [];
    } else {
        $arr = [];
    }
    $clean = [];
    $seen = [];
    foreach ($arr as $item) {
        $val = trim((string)$item);
        if ($val === '') continue;
        $k = strtolower($val);
        if (!isset($seen[$k])) {
            $seen[$k] = true;
            $clean[] = $val;
        }
    }
    return $clean;
}

function getBearerOrSessionUser() {
    // 1. Check active PHP session (refresh role, modules, assigned_areas & status live from DB)
    if (!empty($_SESSION['user_id'])) {
        $sessId = (int)$_SESSION['user_id'];
        $freshRow = null;
        try {
            require_once __DIR__ . '/db.php';
            $pdo = Database::getConnection();
            $st = $pdo->prepare("SELECT id, name, email, phone, role, enabled_modules, assigned_areas, account_status FROM users WHERE id = ? LIMIT 1");
            $st->execute([$sessId]);
            $freshRow = $st->fetch() ?: null;
        } catch (\Throwable $e) {
            $freshRow = null;
        }

        if ($freshRow) {
            if (($freshRow['account_status'] ?? 'active') !== 'active' || in_array($freshRow['role'], ['referrer', 'partner'])) {
                $_SESSION = [];
                return null;
            }
            $_SESSION['user_name'] = $freshRow['name'];
            $_SESSION['user_email'] = $freshRow['email'];
            $_SESSION['user_phone'] = $freshRow['phone'] ?? '';
            $_SESSION['user_role'] = $freshRow['role'];
            $_SESSION['actual_role'] = $freshRow['role'];
            $_SESSION['user_enabled_modules'] = $freshRow['enabled_modules'] ?? null;
            $_SESSION['user_assigned_areas'] = $freshRow['assigned_areas'] ?? null;
        }

        $actualRole = $_SESSION['actual_role'] ?? ($_SESSION['user_role'] ?? 'marketer');
        // Referrers do not have login access into the app
        if (in_array($actualRole, ['referrer', 'partner'])) {
            return null;
        }
        $effectiveRole = ($actualRole === 'admin' && !empty($_SESSION['impersonated_role']) && !in_array($_SESSION['impersonated_role'], ['referrer', 'partner']))
            ? $_SESSION['impersonated_role']
            : $actualRole;

        $u = [
            'id' => $sessId,
            'name' => $_SESSION['user_name'] ?? '',
            'email' => $_SESSION['user_email'] ?? '',
            'phone' => $_SESSION['user_phone'] ?? '',
            'role' => $effectiveRole,
            'actual_role' => $actualRole,
            'is_role_switched' => ($actualRole === 'admin' && $effectiveRole !== 'admin'),
            'enabled_modules' => ($actualRole === 'admin' && $effectiveRole !== 'admin') ? null : ($_SESSION['user_enabled_modules'] ?? null),
            'assigned_areas' => ($actualRole === 'admin' && $effectiveRole !== 'admin') ? [] : parseAssignedAreas($_SESSION['user_assigned_areas'] ?? null)
        ];
        $u['effective_modules'] = getUserEffectiveModules($u);
        return $u;
    }

    // 2. Check Bearer Authorization Header or Persistent Cookie (Saved Login)
    $token = null;
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (!empty($authHeader) && preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
        $token = trim($matches[1]);
    } elseif (!empty($_COOKIE['lasertag_auth_token'])) {
        $token = trim($_COOKIE['lasertag_auth_token']);
    }

    if ($token) {
        $userId = verifyUserAuthToken($token);
        if ($userId) {
            try {
                require_once __DIR__ . '/db.php';
                $pdo = Database::getConnection();
                $stmt = $pdo->prepare("SELECT id, name, email, phone, role, enabled_modules, assigned_areas, account_status FROM users WHERE id = ? LIMIT 1");
                $stmt->execute([$userId]);
                $user = $stmt->fetch();
                if ($user && ($user['account_status'] ?? 'active') === 'active' && !in_array($user['role'], ['referrer', 'partner'])) {
                    $actualRole = $user['role'];
                    $_SESSION['user_id'] = (int)$user['id'];
                    $_SESSION['user_name'] = $user['name'];
                    $_SESSION['user_email'] = $user['email'];
                    $_SESSION['user_phone'] = $user['phone'] ?? '';
                    $_SESSION['user_role'] = $actualRole;
                    $_SESSION['actual_role'] = $actualRole;
                    $_SESSION['user_enabled_modules'] = $user['enabled_modules'] ?? null;
                    $_SESSION['user_assigned_areas'] = $user['assigned_areas'] ?? null;

                    $effectiveRole = ($actualRole === 'admin' && !empty($_SESSION['impersonated_role']) && !in_array($_SESSION['impersonated_role'], ['referrer', 'partner']))
                        ? $_SESSION['impersonated_role']
                        : $actualRole;
                    $user['actual_role'] = $actualRole;
                    $user['role'] = $effectiveRole;
                    $user['is_role_switched'] = ($actualRole === 'admin' && $effectiveRole !== 'admin');
                    if ($user['is_role_switched']) {
                        $user['enabled_modules'] = null;
                        $user['assigned_areas'] = [];
                    } else {
                        $user['assigned_areas'] = parseAssignedAreas($user['assigned_areas'] ?? null);
                    }
                    $user['effective_modules'] = getUserEffectiveModules($user);
                    return $user;
                }
            } catch (\Throwable $e) {
                // fall through
            }
        }
    }

    return null;
}

function isActualAdmin($user): bool {
    if (!$user) return false;
    return (($user['actual_role'] ?? $user['role'] ?? '') === 'admin');
}

function getActiveDataMode(): string {
    $isAdminSession = (($_SESSION['actual_role'] ?? $_SESSION['user_role'] ?? '') === 'admin');
    if (!$isAdminSession) {
        return 'production';
    }
    $mode = $_SESSION['data_mode'] ?? ($_COOKIE['lasertag_data_mode'] ?? 'production');
    return ($mode === 'demo') ? 'demo' : 'production';
}

function requireAuth() {
    $user = getBearerOrSessionUser();
    if (!$user) {
        sendJsonResponse([
            'success' => false,
            'authenticated' => false,
            'error' => 'Authentication required. Please sign up or sign in with your email to start using the app.'
        ], 401);
    }
    return $user;
}

function isAdminRole($user) {
    return $user && ($user['role'] === 'admin');
}

function isManagerRole($user) {
    return $user && in_array($user['role'], ['admin', 'manager']);
}

function isMarketerRole($user) {
    return $user && in_array($user['role'], ['marketer', 'sales', 'marketer_installer']);
}

function isInstallerRole($user) {
    return $user && in_array($user['role'], ['installer', 'technician', 'marketer_installer']);
}

function isReferrerRole($user) {
    return $user && in_array($user['role'], ['referrer', 'partner']);
}

/**
 * Module-aware capability checks:
 * Allows a user to be a Marketer, an Installer, OR BOTH (either via role='marketer_installer'
 * or via Admin granting specific modules in Manage User Access).
 */
function canAccessMarketing($user): bool {
    if (!$user) return false;
    return isManagerRole($user)
        || userHasModule($user, 'app_pins')
        || userHasModule($user, 'app_referrals')
        || in_array($user['role'] ?? '', ['marketer', 'sales', 'marketer_installer']);
}

function canAccessSales($user): bool {
    if (!$user) return false;
    return isManagerRole($user)
        || userHasModule($user, 'app_sales')
        || in_array($user['role'] ?? '', ['marketer', 'sales', 'marketer_installer']);
}

function canAccessInstaller($user): bool {
    if (!$user) return false;
    return isManagerRole($user)
        || userHasModule($user, 'app_jobs')
        || in_array($user['role'] ?? '', ['installer', 'technician', 'marketer_installer']);
}

/**
 * Territory Area Access check:
 * - Managers & Admins always have access to all areas.
 * - Staff with empty assigned_areas have unrestricted access to all areas.
 * - Staff with assigned_areas can work in any matching county, sub-county, or area/ward.
 */
function userCanAccessArea(array $user, string $county = '', string $subCounty = '', string $areaWard = ''): bool {
    if (isManagerRole($user)) return true;
    $assigned = parseAssignedAreas($user['assigned_areas'] ?? []);
    if (empty($assigned)) return true;

    $assignedLower = array_map('strtolower', $assigned);
    foreach ([$county, $subCounty, $areaWard] as $val) {
        $v = strtolower(trim((string)$val));
        if ($v !== '' && in_array($v, $assignedLower, true)) {
            return true;
        }
    }
    return false;
}

// -------------------------------------------------------------
// MODULAR APP / MODULE ARCHITECTURE (Feature Activation)
// -------------------------------------------------------------
const AVAILABLE_MODULES = [
    'app_map' => [
        'key' => 'app_map',
        'name' => 'Territory Map Explorer',
        'category' => 'Field Operations',
        'description' => 'Interactive OpenStreetMap, county & sub-county automotive hub filter, live GPS coordinate locator.',
        'icon' => 'map',
        'view' => 'map',
        'badge' => 'GIS / GPS',
        'color' => '#0284c7'
    ],
    'app_pins' => [
        'key' => 'app_pins',
        'name' => 'Field Prospecting & Pins',
        'category' => 'Field Operations',
        'description' => 'Pin partner visits (car washes, garages, petrol stations), photo upload & 100m duplicate prevention.',
        'icon' => 'pin',
        'view' => 'pin',
        'badge' => 'Prospecting',
        'color' => '#d97706'
    ],
    'app_sales' => [
        'key' => 'app_sales',
        'name' => 'Bookings & Tagging Sales',
        'category' => 'Commerce',
        'description' => 'Client vehicle tagging booking, dynamic pricing calculator, partner referral commission attribution.',
        'icon' => 'sales',
        'view' => 'sales',
        'badge' => 'Revenue',
        'color' => '#0d9488'
    ],
    'app_jobs' => [
        'key' => 'app_jobs',
        'name' => 'Technician Jobs Queue',
        'category' => 'Technical',
        'description' => 'Installer work queue, 1-tap customer phone call, 1-tap Google Maps turn-by-turn GPS route & job completion.',
        'icon' => 'jobs',
        'view' => 'jobs',
        'badge' => 'Execution',
        'color' => '#16a34a'
    ],
    'app_receipts' => [
        'key' => 'app_receipts',
        'name' => 'Thermal Mini-Receipts',
        'category' => 'Commerce',
        'description' => '58mm and 80mm ESC/POS Bluetooth thermal printing with dynamic anti-counterfeit QR verification.',
        'icon' => 'receipt',
        'view' => 'receipt',
        'badge' => 'Printing',
        'color' => '#475569'
    ],
    'app_referrals' => [
        'key' => 'app_referrals',
        'name' => 'Areas, Referrers & Commissions',
        'category' => 'Field Network',
        'description' => 'Register areas & referrers (with M-Pesa numbers), track KES 200 referrer payouts (>=3k) & 10% marketer commissions.',
        'icon' => 'referrals',
        'view' => 'referrals',
        'badge' => 'Network',
        'color' => '#4f46e5'
    ],
    'app_dashboard' => [
        'key' => 'app_dashboard',
        'name' => 'Operations Live Dashboard',
        'category' => 'Management',
        'description' => 'Real-time KPIs, marketer GPS movement route trails, partner leaderboard & raw CSV accounting exports.',
        'icon' => 'dashboard',
        'view' => 'manager',
        'badge' => 'Executive',
        'color' => '#2563eb'
    ],
    'app_accounting' => [
        'key' => 'app_accounting',
        'name' => 'Accounting, Expenses & P&L',
        'category' => 'Finance',
        'description' => 'Profit & Loss dashboard, expense recording, custom expense types, approval workflows & role-based financial access.',
        'icon' => 'accounting',
        'view' => 'accounting',
        'badge' => 'Finance / P&L',
        'color' => '#059669'
    ],
    'app_admin' => [
        'key' => 'app_admin',
        'name' => 'Administration & Settings',
        'category' => 'System',
        'description' => 'Dynamic SMTP email configuration, pricing catalog, staff roles, per-user module management & database backups.',
        'icon' => 'admin',
        'view' => 'admin',
        'badge' => 'System Root',
        'color' => '#0f172a'
    ]
];

function getDefaultRoleModules(string $role): array {
    switch ($role) {
        case 'admin':
            return ['app_map', 'app_pins', 'app_sales', 'app_jobs', 'app_receipts', 'app_referrals', 'app_dashboard', 'app_accounting', 'app_admin'];
        case 'manager':
            return ['app_map', 'app_pins', 'app_sales', 'app_jobs', 'app_receipts', 'app_referrals', 'app_dashboard', 'app_accounting'];
        case 'marketer':
        case 'sales':
            return ['app_map', 'app_pins', 'app_sales', 'app_receipts', 'app_referrals', 'app_accounting'];
        case 'installer':
        case 'technician':
            return ['app_jobs', 'app_receipts'];
        case 'marketer_installer':
            return ['app_map', 'app_pins', 'app_sales', 'app_jobs', 'app_receipts', 'app_referrals', 'app_accounting'];
        case 'referrer':
        case 'partner':
        default:
            return [];
    }
}

/**
 * Granular Accounting & P&L Access Levels:
 * - 'full_admin' : Full P&L, Approve/Reject, Delete Approved, Manage Expense Types, Export
 * - 'manager'    : Full P&L, Approve/Reject, Add Expense Types, Export (cannot delete approved records)
 * - 'submit_only': Submit own field expenses & view own claim status only (no P&L visibility)
 * - 'none'       : No access
 */
function getAccountingAccessLevel(array $user): string {
    if (!userHasModule($user, 'app_accounting')) {
        return 'none';
    }
    $role = $user['role'] ?? 'referrer';
    if ($role === 'admin') {
        return 'full_admin';
    }
    if ($role === 'manager') {
        return 'manager';
    }
    if (in_array($role, ['marketer', 'sales', 'installer', 'technician', 'marketer_installer'])) {
        return 'submit_only';
    }
    return 'none';
}

function getUserEffectiveModules(array $user): array {
    if (!empty($user['enabled_modules'])) {
        $decoded = is_array($user['enabled_modules']) ? $user['enabled_modules'] : json_decode($user['enabled_modules'], true);
        if (is_array($decoded) && count($decoded) > 0) {
            return array_values(array_unique($decoded));
        }
    }
    return getDefaultRoleModules($user['role'] ?? 'referrer');
}

function userHasModule(array $user, string $moduleKey): bool {
    // Admin role always has access to all modules
    if (($user['role'] ?? '') === 'admin') {
        return true;
    }
    $effective = getUserEffectiveModules($user);
    return in_array($moduleKey, $effective);
}
