<?php
/**
 * Database connection handler with automatic MySQL / SQLite fallback
 * Ensures instant plug-and-play on cPanel shared hosting or local testing.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/workspace_schema.php';

class Database {
    private static ?PDO $pdo = null;
    private static string $driver = 'sqlite';
    private static string $connectedMode = 'production';

    public static function getDataMode(): string {
        return function_exists('getActiveDataMode') ? getActiveDataMode() : 'production';
    }

    public static function getActiveSqlitePath(): string {
        if (self::getDataMode() === 'demo') {
            return defined('SQLITE_DEMO_DB_PATH') ? SQLITE_DEMO_DB_PATH : (__DIR__ . '/laser_marketing_demo.sqlite');
        }
        return defined('SQLITE_DB_PATH') ? SQLITE_DB_PATH : (__DIR__ . '/laser_marketing.sqlite');
    }

    public static function resetConnection(): void {
        self::$pdo = null;
    }

    public static function getConnection(): PDO {
        $activeMode = self::getDataMode();
        if (self::$pdo !== null && self::$connectedMode === $activeMode) {
            return self::$pdo;
        }
        self::$pdo = null;
        self::$connectedMode = $activeMode;

        $preferredDriver = defined('DB_DRIVER') ? DB_DRIVER : 'sqlite';

        // 1. Direct SQLite Connection (Active default per configuration)
        if ($preferredDriver === 'sqlite' || $activeMode === 'demo') {
            $sqlitePath = self::getActiveSqlitePath();
            try {
                self::$pdo = new PDO("sqlite:" . $sqlitePath);
                self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
                self::$driver = 'sqlite';

                // WAL mode for high-performance concurrent writes & foreign keys support
                self::$pdo->exec("PRAGMA journal_mode = WAL;");
                self::$pdo->exec("PRAGMA foreign_keys = ON;");
            } catch (PDOException $e) {
                throw new RuntimeException("Critical error: Unable to open SQLite database file ($sqlitePath). " . $e->getMessage(), 0, $e);
            }
        } else {
            // 2. MySQL connection with automatic SQLite fallback
            $mysqlConnected = false;
            if (defined('DB_HOST') && defined('DB_NAME') && defined('DB_USER')) {
                try {
                    $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4";
                    $options = [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => false,
                    ];
                    self::$pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
                    self::$driver = 'mysql';
                    $mysqlConnected = true;
                } catch (PDOException $e) {
                    $mysqlConnected = false;
                }
            }

            if (!$mysqlConnected) {
                $sqlitePath = self::getActiveSqlitePath();
                try {
                    self::$pdo = new PDO("sqlite:" . $sqlitePath);
                    self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                    self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
                    self::$driver = 'sqlite';
                    self::$pdo->exec("PRAGMA journal_mode = WAL;");
                } catch (PDOException $e) {
                    throw new RuntimeException("Critical error: Unable to initialize fallback SQLite database. " . $e->getMessage(), 0, $e);
                }
            }
        }

        self::initializeSchema();
        return self::$pdo;
    }

    public static function getDriver(): string {
        return self::$driver;
    }

    /**
     * Diagnostic Health Check for SQLite / Active Database
     * Returns live status, file permissions, ping latency, journal mode, table counts, and integrity.
     */
    public static function checkHealth(): array {
        $sqlitePath = self::getActiveSqlitePath();
        $driver = defined('DB_DRIVER') ? DB_DRIVER : 'sqlite';
        $fileExists = file_exists($sqlitePath);
        $fileSize = $fileExists ? (int)filesize($sqlitePath) : 0;
        $isReadable = $fileExists ? is_readable($sqlitePath) : false;
        $isWritable = $fileExists ? is_writable($sqlitePath) : false;
        $dirWritable = is_writable(dirname($sqlitePath));

        $health = [
            'status' => 'offline',
            'connected' => false,
            'driver' => $driver,
            'sqlite_file' => basename($sqlitePath),
            'sqlite_path' => $sqlitePath,
            'file_exists' => $fileExists,
            'file_size_bytes' => $fileSize,
            'file_size_formatted' => $fileSize > 0 ? round($fileSize / 1024, 2) . ' KB' : '0 KB',
            'is_readable' => $isReadable,
            'is_writable' => $isWritable,
            'dir_writable' => $dirWritable,
            'journal_mode' => 'N/A',
            'foreign_keys' => 'N/A',
            'integrity' => 'N/A',
            'latency_ms' => 0.0,
            'tables_count' => 0,
            'tables' => [],
            'table_counts' => [],
            'checked_at' => date('Y-m-d H:i:s'),
            'message' => 'Database connection not initialized'
        ];

        $start = microtime(true);
        try {
            if (self::$pdo === null) {
                self::getConnection();
            }
            $pdo = self::$pdo;

            // Ping query
            $ping = $pdo->query("SELECT 1")->fetchColumn();
            $health['latency_ms'] = round((microtime(true) - $start) * 1000, 2);

            if ($ping == 1) {
                $health['connected'] = true;
                $health['status'] = 'active';
                $health['message'] = 'SQLite database is active, healthy, and responsive.';

                if ($driver === 'sqlite') {
                    $journal = $pdo->query("PRAGMA journal_mode;")->fetchColumn();
                    $foreign = $pdo->query("PRAGMA foreign_keys;")->fetchColumn();
                    $integrity = $pdo->query("PRAGMA integrity_check;")->fetchColumn();

                    $health['journal_mode'] = strtoupper((string)$journal);
                    $health['foreign_keys'] = ($foreign == 1) ? 'ON' : 'OFF';
                    $health['integrity'] = (string)$integrity;

                    // Fetch all application tables
                    $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name ASC");
                    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
                    $health['tables'] = $tables;
                    $health['tables_count'] = count($tables);

                    $counts = [];
                    foreach ($tables as $tbl) {
                        try {
                            $counts[$tbl] = (int)$pdo->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
                        } catch (\Throwable $te) {
                            $counts[$tbl] = -1;
                        }
                    }
                    $health['table_counts'] = $counts;
                }
            }
        } catch (\Throwable $e) {
            $health['status'] = 'offline';
            $health['connected'] = false;
            $health['error'] = $e->getMessage();
            $health['message'] = 'Database connection error: ' . $e->getMessage();
        }

        return $health;
    }

    /**
     * Trigger explicit reconnection and schema verification
     */
    public static function forceReconnect(): array {
        self::$pdo = null;
        try {
            self::getConnection();
            self::initializeSchema();
            $health = self::checkHealth();
            $health['reconnected'] = true;
            $health['message'] = 'SQLite connection re-established, journal mode verified, and schema tables confirmed.';
            return $health;
        } catch (\Throwable $e) {
            $health = self::checkHealth();
            $health['reconnected'] = false;
            $health['error'] = $e->getMessage();
            $health['message'] = 'Failed to reconnect SQLite: ' . $e->getMessage();
            return $health;
        }
    }

    public static function getSetting(string $key, $default = null) {
        try {
            if (self::$pdo === null) {
                self::getConnection();
            }
            $stmt = self::$pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ?");
            $stmt->execute([$key]);
            $val = $stmt->fetchColumn();
            return ($val !== false && $val !== null) ? $val : $default;
        } catch (\Exception $e) {
            return $default;
        }
    }

    public static function setSetting(string $key, string $value): bool {
        try {
            if (self::$pdo === null) {
                self::getConnection();
            }
            if (self::$driver === 'sqlite') {
                $stmt = self::$pdo->prepare("
                    INSERT INTO app_settings (setting_key, setting_value, updated_at)
                    VALUES (?, ?, CURRENT_TIMESTAMP)
                    ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = CURRENT_TIMESTAMP
                ");
            } else {
                $stmt = self::$pdo->prepare("
                    INSERT INTO app_settings (setting_key, setting_value, updated_at)
                    VALUES (?, ?, CURRENT_TIMESTAMP)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP
                ");
            }
            return $stmt->execute([$key, $value]);
        } catch (\Exception $e) {
            return false;
        }
    }

    public static function getAllSettings(): array {
        try {
            if (self::$pdo === null) {
                self::getConnection();
            }
            $stmt = self::$pdo->query("SELECT setting_key, setting_value FROM app_settings");
            $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            return is_array($rows) ? $rows : [];
        } catch (\Exception $e) {
            return [];
        }
    }

    public static function isFinancialEditingUnlocked(): bool {
        return self::getSetting('financial_records_unlocked', '0') === '1';
    }

    public static function getFinancialLockState(): array {
        return [
            'unlocked' => self::isFinancialEditingUnlocked(),
            'unlocked_by' => (string)self::getSetting('financial_unlocked_by', ''),
            'unlocked_at' => (string)self::getSetting('financial_unlocked_at', ''),
            'reason' => (string)self::getSetting('financial_unlock_reason', '')
        ];
    }

    /**
     * Record field-level before/after audit diff in change_logs.
     * Only records fields whose value actually changed.
     */
    public static function logChange(
        string $entityType,
        int $entityId,
        string $entityRef,
        string $action,
        array $user,
        array $oldRow,
        array $newValues,
        string $reason = ''
    ): array {
        $diffs = [];
        foreach ($newValues as $field => $newVal) {
            $oldVal = $oldRow[$field] ?? null;
            $oldNorm = is_null($oldVal) ? '' : trim((string)$oldVal);
            $newNorm = is_null($newVal) ? '' : trim((string)$newVal);
            if ($oldNorm !== $newNorm) {
                $diffs[$field] = ['old' => $oldNorm, 'new' => $newNorm];
            }
        }
        if (empty($diffs)) {
            return [];
        }
        try {
            $pdo = self::getConnection();
            $stmt = $pdo->prepare("
                INSERT INTO change_logs (entity_type, entity_id, entity_ref, action, changed_by, changed_by_name, changed_by_role, changes_json, reason)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $entityType,
                $entityId,
                $entityRef,
                $action,
                (int)($user['id'] ?? 0),
                (string)($user['name'] ?? 'Staff'),
                (string)($user['actual_role'] ?? $user['role'] ?? ''),
                json_encode($diffs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                trim($reason) !== '' ? trim($reason) : null
            ]);
        } catch (\Throwable $e) {
            // Non-fatal
        }
        return $diffs;
    }

    /**
     * Initializes tables and ensures Super Admin is registered.
     * All sample data has been removed. Tables start clean.
     */
    public static function initializeSchema(): void {
        $pdo = self::$pdo;
        $isSqlite = (self::$driver === 'sqlite');

        $autoInc = $isSqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';

        // 0. App Settings Table (Dynamic Configuration)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS app_settings (
                setting_key VARCHAR(100) PRIMARY KEY,
                setting_value TEXT,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // 1. Users Table (With Modular App Permissions & Controlled Access)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS users (
                id $autoInc,
                name VARCHAR(150) NOT NULL,
                email VARCHAR(191) NOT NULL UNIQUE,
                phone VARCHAR(50),
                role VARCHAR(30) DEFAULT 'referrer',
                account_status VARCHAR(30) DEFAULT 'active',
                enabled_modules TEXT DEFAULT NULL,
                password_hash VARCHAR(255) NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Automatic Column Migrations for existing databases
        $userMigrations = [
            "ALTER TABLE users ADD COLUMN enabled_modules TEXT DEFAULT NULL;",
            "ALTER TABLE users ADD COLUMN account_status VARCHAR(30) DEFAULT 'active';",
            "ALTER TABLE users ADD COLUMN created_by INT DEFAULT NULL;",
            "ALTER TABLE users ADD COLUMN assigned_areas TEXT DEFAULT NULL;"
        ];
        foreach ($userMigrations as $sqlMig) {
            try { $pdo->exec($sqlMig); } catch (\Exception $e) {}
        }

        // 2. Counties and Subcounties Table (Geographic Administrative Hierarchy)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS counties (
                id $autoInc,
                county_name VARCHAR(100) NOT NULL,
                sub_county_name VARCHAR(100) NOT NULL,
                ward_area VARCHAR(100) DEFAULT NULL
            )
        ");

        // 3. Pinned Locations (Marketing field visits: Car wash, Garages, Filling stations)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS pinned_locations (
                id $autoInc,
                marketer_id INT NOT NULL,
                business_name VARCHAR(200) NOT NULL,
                category VARCHAR(50) NOT NULL,
                county VARCHAR(100) NOT NULL,
                sub_county VARCHAR(100) NOT NULL,
                area_ward VARCHAR(150),
                specific_address TEXT,
                latitude DECIMAL(10, 8) NOT NULL,
                longitude DECIMAL(11, 8) NOT NULL,
                contact_person VARCHAR(150),
                phone VARCHAR(50) NOT NULL,
                email VARCHAR(150),
                commission_agreed DECIMAL(10, 2) DEFAULT 200.00,
                poster_issued TINYINT(1) DEFAULT 0,
                poster_count INT DEFAULT 0,
                photo_url TEXT,
                notes TEXT,
                status VARCHAR(50) DEFAULT 'contacted',
                leads_count INT DEFAULT 0,
                sales_count INT DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // 4. Sales and Bookings Table (Laser tagging appointments & orders)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS sales_bookings (
                id $autoInc,
                booking_ref VARCHAR(50) NOT NULL UNIQUE,
                marketer_id INT NOT NULL,
                referral_partner_id INT DEFAULT NULL,
                customer_name VARCHAR(150) NOT NULL,
                customer_phone VARCHAR(50) NOT NULL,
                customer_email VARCHAR(150),
                vehicle_reg VARCHAR(30) NOT NULL,
                vehicle_make_model VARCHAR(100) DEFAULT '',
                vehicle_color VARCHAR(50),
                parts_tagged TEXT NOT NULL,
                tagging_location_type VARCHAR(50) DEFAULT 'mobile_visit',
                appointment_date DATE,
                appointment_time VARCHAR(20),
                total_amount DECIMAL(10, 2) NOT NULL,
                discount_amount DECIMAL(10, 2) DEFAULT 0.00,
                paid_amount DECIMAL(10, 2) DEFAULT 0.00,
                balance_amount DECIMAL(10, 2) DEFAULT 0.00,
                payment_status VARCHAR(30) DEFAULT 'pending',
                payment_method VARCHAR(50) DEFAULT 'mpesa',
                paystack_ref VARCHAR(100) DEFAULT NULL,
                commission_amount DECIMAL(10, 2) DEFAULT 0.00,
                commission_status VARCHAR(30) DEFAULT 'pending',
                order_status VARCHAR(30) DEFAULT 'booked',
                mpesa_confirmation_message TEXT DEFAULT NULL,
                mpesa_code VARCHAR(30) DEFAULT NULL,
                mpesa_authenticity_score VARCHAR(30) DEFAULT NULL,
                payment_approval_status VARCHAR(30) DEFAULT 'pending_approval',
                payment_approved_by INT DEFAULT NULL,
                payment_approved_by_name VARCHAR(150) DEFAULT NULL,
                payment_approved_at DATETIME DEFAULT NULL,
                payment_rejection_reason TEXT DEFAULT NULL,
                vehicle_photo TEXT DEFAULT NULL,
                tagged_by INT DEFAULT NULL,
                tagged_by_name VARCHAR(150) DEFAULT NULL,
                referrer_mpesa VARCHAR(50) DEFAULT NULL,
                referrer_user_id INT DEFAULT NULL,
                payee_name VARCHAR(150) DEFAULT NULL,
                payee_phone VARCHAR(50) DEFAULT NULL,
                referrer_id INT DEFAULT NULL,
                attributed_marketer_id INT DEFAULT NULL,
                marketer_commission_amount DECIMAL(10, 2) DEFAULT 0.00,
                marketer_commission_status VARCHAR(30) DEFAULT 'pending',
                service_area VARCHAR(200) DEFAULT NULL,
                notes TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // 4b. Referrers & Registered Areas Directory (Referrers do NOT log into the app)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS referrers (
                id $autoInc,
                marketer_id INT NOT NULL,
                location_id INT DEFAULT NULL,
                county VARCHAR(100) DEFAULT '',
                sub_county VARCHAR(100) DEFAULT '',
                area_name VARCHAR(150) DEFAULT '',
                business_name VARCHAR(200) DEFAULT '',
                referrer_name VARCHAR(150) NOT NULL,
                mpesa_number VARCHAR(50) NOT NULL,
                notes TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Automatic Column Migrations for sales_bookings on existing production databases
        $salesMigrations = [
            "ALTER TABLE sales_bookings ADD COLUMN mpesa_confirmation_message TEXT DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN mpesa_code VARCHAR(30) DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN mpesa_authenticity_score VARCHAR(30) DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN payment_approval_status VARCHAR(30) DEFAULT 'approved';",
            "ALTER TABLE sales_bookings ADD COLUMN payment_approved_by INT DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN payment_approved_by_name VARCHAR(150) DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN payment_approved_at DATETIME DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN payment_rejection_reason TEXT DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN vehicle_photo TEXT DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN tagged_by INT DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN tagged_by_name VARCHAR(150) DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN referrer_mpesa VARCHAR(50) DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN referrer_user_id INT DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN payee_name VARCHAR(150) DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN payee_phone VARCHAR(50) DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN referrer_id INT DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN attributed_marketer_id INT DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN marketer_commission_amount DECIMAL(10, 2) DEFAULT 0.00;",
            "ALTER TABLE sales_bookings ADD COLUMN marketer_commission_status VARCHAR(30) DEFAULT 'pending';",
            "ALTER TABLE sales_bookings ADD COLUMN service_area VARCHAR(200) DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN service_items TEXT DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN locked_at DATETIME DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN locked_reason VARCHAR(100) DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN cancelled_at DATETIME DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN cancelled_by INT DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN cancelled_by_name VARCHAR(150) DEFAULT NULL;",
            "ALTER TABLE sales_bookings ADD COLUMN cancel_reason TEXT DEFAULT NULL;"
        ];
        foreach ($salesMigrations as $sqlMig) {
            try { $pdo->exec($sqlMig); } catch (\Exception $e) {}
        }

        // Automatic Column Migrations for referrers (cancellation status support)
        $referrerMigrations = [
            "ALTER TABLE referrers ADD COLUMN status VARCHAR(30) DEFAULT 'active';",
            "ALTER TABLE referrers ADD COLUMN cancelled_at DATETIME DEFAULT NULL;",
            "ALTER TABLE referrers ADD COLUMN cancel_reason TEXT DEFAULT NULL;"
        ];
        foreach ($referrerMigrations as $sqlMig) {
            try { $pdo->exec($sqlMig); } catch (\Exception $e) {}
        }

        // Backfill referrers table from any existing pinned_locations not yet linked
        try {
            $pdo->exec("
                INSERT INTO referrers (marketer_id, location_id, county, sub_county, area_name, business_name, referrer_name, mpesa_number, notes, created_at)
                SELECT p.marketer_id, p.id, COALESCE(p.county, ''), COALESCE(p.sub_county, ''), COALESCE(p.area_ward, ''),
                       COALESCE(p.business_name, ''), COALESCE(NULLIF(TRIM(p.contact_person), ''), p.business_name),
                       p.phone, p.notes, p.created_at
                FROM pinned_locations p
                WHERE p.phone IS NOT NULL AND TRIM(p.phone) != ''
                  AND NOT EXISTS (SELECT 1 FROM referrers r WHERE r.location_id = p.id)
            ");
        } catch (\Exception $e) {}

        // 5. Marketer Timeline & Movement Logs (Breadcrumbs)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS marketer_timeline (
                id $autoInc,
                marketer_id INT NOT NULL,
                latitude DECIMAL(10, 8) NOT NULL,
                longitude DECIMAL(11, 8) NOT NULL,
                activity_type VARCHAR(50) DEFAULT 'ping',
                location_label VARCHAR(255),
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // 6. Ensure the configured production administrator exists.
        // Demo testing accounts are strictly removed from production.
        $adminEmail = SUPER_ADMIN_EMAIL;
        $adminPass = SUPER_ADMIN_DEFAULT_PASS;

        // Migrate legacy typo email if present and real admin email not yet created
        $chkRealAdmin = $pdo->prepare("SELECT id, password_hash, role, account_status FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1");
        $chkRealAdmin->execute([$adminEmail]);
        $realAdmin = $chkRealAdmin->fetch();

        if (!$realAdmin) {
            $adminHash = password_hash($adminPass, PASSWORD_BCRYPT);
            $chkLegacy = $pdo->prepare("SELECT id FROM users WHERE LOWER(email) = 'leovardomondi@flowcode.co.ke' LIMIT 1");
            $chkLegacy->execute();
            $legacyAdmin = $chkLegacy->fetch();
            if ($legacyAdmin) {
                $pdo->prepare("UPDATE users SET email = ?, role = 'admin', account_status = 'active', password_hash = ? WHERE id = ?")
                    ->execute([$adminEmail, $adminHash, $legacyAdmin['id']]);
            } else {
                $pdo->prepare("INSERT INTO users (name, email, phone, role, account_status, password_hash) VALUES (?, ?, ?, 'admin', 'active', ?)")
                    ->execute([SUPER_ADMIN_NAME, $adminEmail, '+254112831700', $adminHash]);
            }
        } else {
            // Keep the configured administrator active without resetting the password.
            if (($realAdmin['role'] ?? '') !== 'admin' || ($realAdmin['account_status'] ?? '') !== 'active') {
                $pdo->prepare("UPDATE users SET role = 'admin', account_status = 'active' WHERE id = ?")
                    ->execute([$realAdmin['id']]);
            }
            $pdo->prepare("UPDATE users SET phone = '+254112831700' WHERE id = ? AND (phone IS NULL OR phone = '' OR phone = '+254700000000' OR phone = '+254 700 000 000')")
                ->execute([$realAdmin['id']]);
        }

        // In PRODUCTION mode, remove legacy demo testing accounts if they exist
        if (self::getDataMode() === 'production') {
            $demoEmails = [
                'paul.okila@flowcode.co.ke',
                'joel.shiundu@flowcode.co.ke',
                'peter.installer@flowcode.co.ke',
                'kennedy.referrer@flowcode.co.ke',
                'leovardomondi@flowcode.co.ke'
            ];
            $placeholders = implode(',', array_fill(0, count($demoEmails), '?'));
            try {
                $pdo->prepare("DELETE FROM users WHERE LOWER(email) IN ($placeholders)")->execute($demoEmails);
            } catch (\Exception $e) {}
        }

        // 7. Seed Administrative County Structure
        $countiesData = [
            ['Nairobi', 'Westlands', 'Parklands / Highridge'],
            ['Nairobi', 'Westlands', 'Westlands Triangle / Mpaka Rd'],
            ['Nairobi', 'Starehe', 'Pangani / Ngara Auto Hub'],
            ['Nairobi', 'Kasarani', 'Roysambu / Zimmerman'],
            ['Nairobi', 'Langata', 'Karen / Galleria Hub'],
            ['Nairobi', 'Dagoretti North', 'Kilimani / Hurlingham'],
            ['Nairobi', 'Embakasi West', 'Umoja / Outer Ring Rd'],
            ['Kiambu', 'Thika Town', 'Section 9 / Workshop Area'],
            ['Kiambu', 'Ruiru', 'Kamiti Rd / Bypass Car Wash Row'],
            ['Kiambu', 'Kiambu Town', 'Ting\'ang\'a / Ndumberi'],
            ['Machakos', 'Athi River', 'Mlolongo Highway Hub'],
            ['Nakuru', 'Nakuru East', 'Commercial Area / Free Area'],
            ['Mombasa', 'Nyali', 'Links Road / City Mall Vicinity'],

            // Kisumu County Hubs
            ['Kisumu', 'Kisumu Central', 'Along Obote Road, Kisumu'],
            ['Kisumu', 'Kisumu Central', 'Kachok / Nairobi Rd (Mega City Area)'],
            ['Kisumu', 'Kisumu Central', 'Kisumu CBD / Oginga Odinga St'],
            ['Kisumu', 'Kisumu Central', 'Kondele Auto Spares & Garage Row'],
            ['Kisumu', 'Kisumu Central', 'Milimani / Aga Khan Rd'],
            ['Kisumu', 'Kisumu Central', 'Nyalenda / Ring Rd'],
            ['Kisumu', 'Kisumu Central', 'Railways / Industrial Area'],
            ['Kisumu', 'Kisumu East', 'Nyamasaria Highway Hub'],
            ['Kisumu', 'Kisumu East', 'Manyatta / Car Wash Row'],
            ['Kisumu', 'Kisumu East', 'Kolwa Central / Kibos Rd'],
            ['Kisumu', 'Kisumu West', 'Otonglo / Busia Rd Auto Hub'],
            ['Kisumu', 'Kisumu West', 'Kisian Junction'],
            ['Kisumu', 'Kisumu West', 'Ojolla / Daraja Mbili'],
            ['Kisumu', 'Seme', 'Kombewa Town / Bondo Rd'],
            ['Kisumu', 'Nyando', 'Ahero Junction / Kisumu-Nairobi Highway'],
            ['Kisumu', 'Nyando', 'Awasi Market'],
            ['Kisumu', 'Muhoroni', 'Muhoroni Town'],
            ['Kisumu', 'Muhoroni', 'Chemelil Hub'],
            ['Kisumu', 'Nyakach', 'Katito Junction'],
            ['Kisumu', 'Nyakach', 'Sondu Market / Border'],

            // Kakamega County Hubs
            ['Kakamega', 'Lurambi', 'Maziwa Road, Kakamega'],
            ['Kakamega', 'Lurambi', 'Kakamega CBD / Canon Awori St'],
            ['Kakamega', 'Lurambi', 'Sichirayi / Kisumu-Kakamega Rd Auto Hub'],
            ['Kakamega', 'Lurambi', 'Amalemba / Webuye Highway'],
            ['Kakamega', 'Lurambi', 'Bukhungu / Stadium Area'],
            ['Kakamega', 'Lurambi', 'Kefinco / Milimani'],
            ['Kakamega', 'Mumias West', 'Mumias CBD / Bus Park Row'],
            ['Kakamega', 'Mumias West', 'Ekero Junction / Auto Center'],
            ['Kakamega', 'Mumias West', 'Matawa'],
            ['Kakamega', 'Shinyalu', 'Khayega Highway Market'],
            ['Kakamega', 'Shinyalu', 'Shinyalu Center'],
            ['Kakamega', 'Ikolomani', 'Sigalagala Junction'],
            ['Kakamega', 'Ikolomani', 'Malinya Market'],
            ['Kakamega', 'Malava', 'Malava Town Center / Webuye Rd'],
            ['Kakamega', 'Malava', 'Butali Junction'],
            ['Kakamega', 'Lugari', 'Lumakanda / Eldoret Highway'],
            ['Kakamega', 'Lugari', 'Turbo Junction'],
            ['Kakamega', 'Likuyani', 'Matunda Center'],
            ['Kakamega', 'Likuyani', 'Kongoni'],
            ['Kakamega', 'Navakholo', 'Navakholo Town'],
            ['Kakamega', 'Butere', 'Butere Town Center'],
            ['Kakamega', 'Butere', 'Sabatia Market'],
            ['Kakamega', 'Matungu', 'Mayoni Junction'],
            ['Kakamega', 'Matungu', 'Koyonzo Market'],
            ['Kakamega', 'Khwisero', 'Khwisero Center'],
            ['Kakamega', 'Khwisero', 'Kisa Market'],
            ['Kakamega', 'Mumias East', 'Shianda Market'],
            ['Kakamega', 'Mumias East', 'Lusheya']
        ];

        $checkExist = $pdo->prepare("SELECT COUNT(*) FROM counties WHERE county_name = ? AND sub_county_name = ? AND ward_area = ?");
        $cInsert = $pdo->prepare("INSERT INTO counties (county_name, sub_county_name, ward_area) VALUES (?, ?, ?)");
        foreach ($countiesData as $c) {
            $checkExist->execute($c);
            if ($checkExist->fetchColumn() == 0) {
                $cInsert->execute($c);
            }
        }

        // 8. Seed Default App Settings (Dynamic, editable from Admin Area)
        $defaultSettings = [
            'mail_driver' => 'mail', // 'mail' (PHP mail()) or 'smtp' (Custom SMTP socket)
            'smtp_host' => 'mail.flowcode.co.ke',
            'smtp_port' => '465',
            'smtp_encryption' => 'ssl', // 'ssl', 'tls', or 'none'
            'smtp_username' => MANAGER_ALERT_EMAIL,
            'smtp_password' => '',
            'smtp_from_email' => MANAGER_ALERT_EMAIL,
            'smtp_from_name' => 'LaserTag Pro Kenya',
            'alert_email' => MANAGER_ALERT_EMAIL,
            'send_email_alerts' => SEND_EMAIL_ALERTS ? '1' : '0',
            'alert_on_pin' => '1',
            'alert_on_booking' => '1',
            'alert_on_job_done' => '1',
            'alert_on_signup' => '1',
            'alert_on_referrer' => '1',
            'alert_on_pending_approval' => '1',
            'financial_records_unlocked' => '0',
            'financial_unlocked_by' => '',
            'financial_unlocked_at' => '',
            'financial_unlock_reason' => '',
            'biz_name' => 'LaserTag Pro Kenya',
            'biz_phone' => '+254112831700',
            'biz_email' => 'leoivardomondi@flowcode.co.ke',
            'biz_location' => 'Maziwa Road, Kakamega & Along Obote Road, Kisumu',
            'pricing_exterior_only' => '3000',
            'pricing_tyres_addon' => '1000',
            'pricing_mirrors_only' => '1500',
            'default_commission' => '200',
            'paystack_public_key' => 'pk_test_sample_public_key_here',
            'paystack_secret_key' => 'sk_test_sample_secret_key_here',
            'receipt_footer' => 'Authentic Laser Anti-Theft Marking. Verified in Kenya.'
        ];

        $checkSetting = $pdo->prepare("SELECT COUNT(*) FROM app_settings WHERE setting_key = ?");
        $insertSetting = $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)");
        foreach ($defaultSettings as $sk => $sv) {
            $checkSetting->execute([$sk]);
            if ($checkSetting->fetchColumn() == 0) {
                $insertSetting->execute([$sk, $sv]);
            }
        }
        // Upgrade legacy placeholder contact phone & location if still untouched
        try {
            $pdo->exec("UPDATE app_settings SET setting_value = '+254112831700' WHERE setting_key = 'biz_phone' AND setting_value IN ('+254 700 000 000', '+254700000000', '')");
            $pdo->exec("UPDATE app_settings SET setting_value = 'Maziwa Road, Kakamega & Along Obote Road, Kisumu' WHERE setting_key = 'biz_location' AND setting_value IN ('Kisumu, Kakamega & Nairobi, Kenya', '')");
        } catch (\Exception $e) {}

        // 9. Accounting: Expense Types Catalog
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS expense_types (
                id $autoInc,
                name VARCHAR(120) NOT NULL UNIQUE,
                category_group VARCHAR(50) NOT NULL DEFAULT 'operating',
                description TEXT,
                is_active TINYINT(1) DEFAULT 1,
                created_by INT DEFAULT 1,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // 10. Accounting: Expense Ledger (Operating Expenses, Product Purchases, Capital/Investments & Staff Reimbursements)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS accounting_expenses (
                id $autoInc,
                expense_ref VARCHAR(50) NOT NULL UNIQUE,
                expense_type_id INT NOT NULL,
                expense_type_name VARCHAR(120) NOT NULL,
                category_group VARCHAR(50) NOT NULL DEFAULT 'operating',
                entry_kind VARCHAR(30) DEFAULT 'expense',
                is_capital_share TINYINT(1) DEFAULT 0,
                paid_by_type VARCHAR(40) DEFAULT 'company',
                paid_by_staff_id INT DEFAULT NULL,
                paid_by_staff_name VARCHAR(150) DEFAULT NULL,
                reimbursement_status VARCHAR(30) DEFAULT 'not_applicable',
                reimbursed_at DATETIME DEFAULT NULL,
                reimbursed_by_name VARCHAR(150) DEFAULT NULL,
                amount DECIMAL(12, 2) NOT NULL,
                expense_date DATE NOT NULL,
                payment_method VARCHAR(50) DEFAULT 'mpesa',
                reference_no VARCHAR(100),
                vendor_payee VARCHAR(150),
                description TEXT,
                status VARCHAR(30) DEFAULT 'approved',
                recorded_by INT NOT NULL,
                recorded_by_name VARCHAR(150),
                approved_by INT DEFAULT NULL,
                approved_by_name VARCHAR(150) DEFAULT NULL,
                approved_at DATETIME DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Automatic Column Migrations for accounting_expenses on existing production databases
        $expenseMigrations = [
            "ALTER TABLE accounting_expenses ADD COLUMN entry_kind VARCHAR(30) DEFAULT 'expense';",
            "ALTER TABLE accounting_expenses ADD COLUMN is_capital_share TINYINT(1) DEFAULT 0;",
            "ALTER TABLE accounting_expenses ADD COLUMN paid_by_type VARCHAR(40) DEFAULT 'company';",
            "ALTER TABLE accounting_expenses ADD COLUMN paid_by_staff_id INT DEFAULT NULL;",
            "ALTER TABLE accounting_expenses ADD COLUMN paid_by_staff_name VARCHAR(150) DEFAULT NULL;",
            "ALTER TABLE accounting_expenses ADD COLUMN reimbursement_status VARCHAR(30) DEFAULT 'not_applicable';",
            "ALTER TABLE accounting_expenses ADD COLUMN reimbursed_at DATETIME DEFAULT NULL;",
            "ALTER TABLE accounting_expenses ADD COLUMN reimbursed_by_name VARCHAR(150) DEFAULT NULL;",
            "ALTER TABLE accounting_expenses ADD COLUMN mpesa_message TEXT NULL;",
            "ALTER TABLE accounting_expenses ADD COLUMN transaction_cost REAL DEFAULT 0;"
        ];
        foreach ($expenseMigrations as $sqlMig) {
            try { $pdo->exec($sqlMig); } catch (\Exception $e) {}
        }

        // 10b. Audit Trail: Change Logs for Locations, Booked Clients & Payments
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS change_logs (
                id $autoInc,
                entity_type VARCHAR(30) NOT NULL,
                entity_id INT NOT NULL,
                entity_ref VARCHAR(150) DEFAULT '',
                action VARCHAR(50) NOT NULL,
                changed_by INT NOT NULL,
                changed_by_name VARCHAR(150) NOT NULL,
                changed_by_role VARCHAR(30) DEFAULT '',
                changes_json TEXT NOT NULL,
                reason TEXT DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Seed Default Expense Types (including Capital/Starting Investments & Product Purchases)
        $defaultExpenseTypes = [
            ['Starting Investment / Seed Capital', 'capital', 'Founder or partner starting capital injection and initial startup funding (counts toward shares)'],
            ['Capital / Equipment Investment', 'capital', 'Long-term business investment in machines, tools, or expansion contributing to equity shares'],
            ['Product & Stock Purchases', 'cogs', 'Purchases of laser equipment, marking supplies, merchandise, or resale products'],
            ['Laser Consumables & Stencils', 'cogs', 'Etching paste, laser tips, protective tape, cleaning alcohol & marking supplies'],
            ['Partner Referral Commissions', 'cogs', 'Direct commission payouts to car washes, garages & vehicle referrers'],
            ['Field Fuel & Transport', 'marketing', 'Fuel, boda boda & matatu transport for field marketing and mobile tagging visits'],
            ['Marketing Posters & Flyers', 'marketing', 'Printed promotional posters, banners, business cards & partner branding'],
            ['Technician & Staff Allowances', 'payroll', 'Installer job wages, marketer field stipends, lunch & staff salaries'],
            ['Airtime & Data Bundles', 'operating', 'Mobile internet bundles for GPS pinning, client calls & M-Pesa communication'],
            ['Office Rent & Utilities', 'operating', 'Workshop/office rent, electricity, water & broadband internet'],
            ['Laser Machine Maintenance', 'equipment', 'Laser engraver servicing, spare parts, power inverter & battery upkeep'],
            ['Licenses, Permits & Bank Fees', 'operating', 'County business permits, M-Pesa/Paystack charges & statutory fees'],
            ['Miscellaneous Operating Cost', 'operating', 'Other general day-to-day operational expenses']
        ];

        $chkType = $pdo->prepare("SELECT COUNT(*) FROM expense_types WHERE name = ?");
        $insType = $pdo->prepare("INSERT INTO expense_types (name, category_group, description, is_active, created_by) VALUES (?, ?, ?, 1, 1)");
        foreach ($defaultExpenseTypes as $et) {
            $chkType->execute([$et[0]]);
            if ($chkType->fetchColumn() == 0) {
                $insType->execute($et);
            }
        }

        initializeWorkspaceSchema($pdo, $isSqlite);

        // 11. Seed Rich Demo Dataset ONLY when connected to Demo SQLite DB
        if (self::getDataMode() === 'demo') {
            self::seedDemoDataset($pdo);
        }
    }

    /**
     * Populates the isolated Demo SQLite database (api/laser_marketing_demo.sqlite)
     * with realistic Kenyan field marketing, bookings, M-Pesa approvals & accounting data.
     * NEVER touches the production database.
     */
    public static function seedDemoDataset(PDO $pdo): void {
        $existingPins = (int)$pdo->query("SELECT COUNT(*) FROM pinned_locations")->fetchColumn();
        if ($existingPins > 0) {
            return; // Already seeded
        }

        // Demo operational staff inside Demo DB only (referrers do NOT have app login accounts)
        $demoUsers = [
            ['Mercy Wanjiku (Demo Manager)', 'demo.manager@flowcode.co.ke', '0722100200', 'manager', 'active'],
            ['Brian Ochieng (Demo Marketer)', 'demo.marketer1@flowcode.co.ke', '0711223344', 'marketer', 'active'],
            ['Faith Chebet (Demo Marketer)', 'demo.marketer2@flowcode.co.ke', '0720334455', 'marketer', 'active'],
            ['Samuel Mutua (Demo Installer)', 'demo.installer@flowcode.co.ke', '0733445566', 'installer', 'active']
        ];
        $demoHash = password_hash('Demo@2026', PASSWORD_BCRYPT);
        $chkU = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $insU = $pdo->prepare("INSERT INTO users (name, email, phone, role, account_status, password_hash) VALUES (?, ?, ?, ?, ?, ?)");
        $userIds = [];
        foreach ($demoUsers as $du) {
            $chkU->execute([$du[1]]);
            $row = $chkU->fetch();
            if ($row) {
                $userIds[$du[1]] = (int)$row['id'];
            } else {
                $insU->execute([$du[0], $du[1], $du[2], $du[3], $du[4], $demoHash]);
                $userIds[$du[1]] = (int)$pdo->lastInsertId();
            }
        }

        $m1 = $userIds['demo.marketer1@flowcode.co.ke'] ?? 1;
        $m2 = $userIds['demo.marketer2@flowcode.co.ke'] ?? 1;

        // Demo Pinned Locations (Areas & Referrer Partners with M-Pesa numbers)
        $demoPins = [
            [$m1, 'Mega City Spark Car Wash', 'car_wash', 'Kisumu', 'Kisumu Central', 'Kachok / Nairobi Rd', 'Opposite Mega City Mall', -0.1022, 34.7617, 'David Karanja', '0722556677', 200, 1, 3, 'High-traffic wash bay, 40+ vehicles daily.'],
            [$m1, 'Kondele Master Auto Garage', 'auto_garage', 'Kisumu', 'Kisumu Central', 'Kondele Auto Spares & Garage Row', 'Behind TotalEnergies Kondele', -0.0858, 34.7764, 'Joseph Oduor', '0715443322', 200, 1, 2, 'Busy bodyshop & suspension hub.'],
            [$m2, 'Westlands Premier Detailing', 'car_wash', 'Nairobi', 'Westlands', 'Westlands Triangle / Mpaka Rd', 'Mpaka Rd Courtyard', -1.2635, 36.8024, 'Grace Achieng', '0718667788', 200, 1, 4, 'Executive SUVs and corporate fleet clients.'],
            [$m2, 'Sichirayi Highway Service Bay', 'filling_station', 'Kakamega', 'Lurambi', 'Sichirayi / Kisumu-Kakamega Rd', 'Main Highway Bay', 0.2827, 34.7519, 'Patrick Wekesa', '0701998877', 200, 1, 2, 'Busy highway stopover for private vehicles.'],
            [$m1, 'Kilimani Auto Spa', 'car_wash', 'Nairobi', 'Dagoretti North', 'Kilimani / Hurlingham', 'Argwings Kodhek Rd', -1.2921, 36.7895, 'Beatrice Mwangi', '0790112233', 200, 1, 2, 'Strong weekend bookings.']
        ];
        $insPin = $pdo->prepare("
            INSERT INTO pinned_locations
            (marketer_id, business_name, category, county, sub_county, area_ward, specific_address, latitude, longitude, contact_person, phone, commission_agreed, poster_issued, poster_count, notes, status, leads_count, sales_count)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'partner_agreed', 2, 1)
        ");
        $insRef = $pdo->prepare("
            INSERT INTO referrers
            (marketer_id, location_id, county, sub_county, area_name, business_name, referrer_name, mpesa_number, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $pinIds = [];
        $refIds = [];
        foreach ($demoPins as $dp) {
            $insPin->execute($dp);
            $pid = (int)$pdo->lastInsertId();
            $pinIds[] = $pid;
            $insRef->execute([$dp[0], $pid, $dp[3], $dp[4], $dp[5], $dp[1], $dp[9], $dp[10], $dp[14]]);
            $refIds[] = (int)$pdo->lastInsertId();
        }
        // Add an extra individual referrer in an existing area (shows 5 areas, 6 referrers!)
        $insRef->execute([$m1, $pinIds[0], 'Kisumu', 'Kisumu Central', 'Kachok / Nairobi Rd', 'Mega City Spark Car Wash', 'Kevin Otieno (Wash Attendant)', '0723445566', 'Second referrer at Mega City wash bay']);

        // Demo Sales Bookings (KES 200 referrer commission on >=3k; 10% marketer commission on any service from their referrer/area)
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $demoBookings = [
            // 1. KES 4,000 (>=3k): Referrer KES 200, Marketer m1 10% = KES 400 (Pending M-Pesa Approval)
            [
                'LTG-DEMO-1001', $m1, $pinIds[0], $refIds[0], $m1, 'Kachok / Nairobi Rd', 'Kenneth Mwangi', '0724111222', 'kenneth@example.com',
                'KDM 458Y', 'Toyota Prado TXL', 'Pearl White',
                json_encode(['FULL VEHICLE SECURITY MARKING (Exterior Only - Without Tyres)', 'Tyres Laser Marking / Serialization (Set of 4)']),
                $today, '10:30', 4000, 0, 4000, 0, 'pending_approval', 'mpesa', 200, 'pending', 400, 'pending', 'in_progress',
                "UB48KLM92Q Confirmed. You have received Ksh4,000.00 from KENNETH MWANGI 0724111222 on " . date('j/n/y') . " at 10:28 AM. New M-PESA business balance is Ksh18,450.00.",
                'UB48KLM92Q', 'looks_authentic', 'pending_approval', null, null, null, '0722556677', 'Kenneth Mwangi', '0724111222', 'Demo booking awaiting manager M-Pesa verification'
            ],
            // 2. KES 3,000 (>=3k): Referrer KES 200, Marketer m2 10% = KES 300 (Approved & Completed)
            [
                'LTG-DEMO-1002', $m2, $pinIds[2], $refIds[2], $m2, 'Westlands Triangle / Mpaka Rd', 'Sharon Njeri', '0712333444', 'sharon@example.com',
                'KDN 812K', 'Subaru Forester XT', 'Metallic Silver',
                json_encode(['FULL VEHICLE SECURITY MARKING (Exterior Only - Without Tyres)']),
                $yesterday, '14:15', 3000, 0, 3000, 0, 'paid', 'mpesa', 200, 'paid', 300, 'paid', 'completed',
                "UB47XTR51P Confirmed. You have received Ksh3,000.00 from SHARON NJERI 0712333444 on " . date('j/n/y', strtotime('-1 day')) . " at 2:12 PM. New M-PESA business balance is Ksh9,200.00.",
                'UB47XTR51P', 'looks_authentic', 'approved', 1, SUPER_ADMIN_NAME, date('Y-m-d H:i:s', strtotime('-1 day')), '0718667788', 'Sharon Njeri', '0712333444', 'Approved & tagged at Westlands'
            ],
            // 3. KES 4,000 (>=3k): Client keyed by m2, Referrer recorded by m1 -> Referrer KES 200, Originating Marketer m1 gets 10% = KES 400!
            [
                'LTG-DEMO-1003', $m2, $pinIds[0], $refIds[0], $m1, 'Kachok / Nairobi Rd', 'Daniel Kiprotich', '0729888777', 'daniel@example.com',
                'KDJ 309M', 'Mazda CX-5', 'Soul Red',
                json_encode(['FULL VEHICLE SECURITY MARKING (Exterior Only - Without Tyres)', 'Side Mirrors (Left & Right Glasses)']),
                $today, '12:00', 4500, 500, 4000, 0, 'pending_approval', 'mpesa', 200, 'pending', 400, 'pending', 'booked',
                "UB48QWE77Z Confirmed. You have received Ksh4,000.00 from DANIEL KIPROTICH 0729888777 on " . date('j/n/y') . " at 11:55 AM. New M-PESA business balance is Ksh5,120.00.",
                'UB48QWE77Z', 'looks_authentic', 'pending_approval', null, null, null, '0722556677', 'Daniel Kiprotich', '0729888777', 'Referred by Mega City Spark Car Wash (referrer recorded by Brian, client keyed by Faith)'
            ],
            // 4. KES 1,500 (<3k): Referrer gets KES 0 (below 3k), Originating Marketer m2 STILL gets 10% = KES 150!
            [
                'LTG-DEMO-1004', $m1, $pinIds[3], $refIds[3], $m2, 'Sichirayi / Kisumu-Kakamega Rd', 'Esther Wambui', '0705444666', 'esther@example.com',
                'KDL 920T', 'Toyota Fielder Hybrid', 'Black',
                json_encode(['Side Mirrors (Left & Right Glasses)']),
                $today, '15:00', 1500, 0, 1500, 0, 'paid', 'mpesa', 0, 'not_eligible', 150, 'pending', 'pending',
                "UB48MNP33R Confirmed. You have received Ksh1,500.00 from ESTHER WAMBUI 0705444666 on " . date('j/n/y') . " at 1:40 PM. New M-PESA business balance is Ksh12,200.00.",
                'UB48MNP33R', 'looks_authentic', 'approved', 1, SUPER_ADMIN_NAME, date('Y-m-d H:i:s'), '0701998877', 'Esther Wambui', '0705444666', 'Below 3k (KES 0 referrer comm, 10% = KES 150 marketer comm)'
            ],
            // 5. Booked WITHOUT Payment Yet (KES 3,000 -> Referrer KES 200, Marketer m1 10% = KES 300)
            [
                'LTG-DEMO-1005', $m1, $pinIds[1], $refIds[1], $m1, 'Kondele Auto Spares & Garage Row', 'George Onyango', '0719222333', '',
                'KDP 114G', '', 'Silver',
                json_encode(['FULL VEHICLE SECURITY MARKING (Exterior Only - Without Tyres)']),
                $today, '16:30', 3000, 0, 0, 3000, 'pending', 'mpesa', 200, 'pending', 300, 'pending', 'booked',
                null, null, null, 'awaiting_payment', null, null, null, '0715443322', null, null, 'Booked without payment yet — register M-Pesa payment when client pays'
            ]
        ];

        $insBooking = $pdo->prepare("
            INSERT INTO sales_bookings
            (booking_ref, marketer_id, referral_partner_id, referrer_id, attributed_marketer_id, service_area, customer_name, customer_phone, customer_email,
             vehicle_reg, vehicle_make_model, vehicle_color, parts_tagged,
             appointment_date, appointment_time, total_amount, discount_amount, paid_amount, balance_amount,
             payment_status, payment_method, commission_amount, commission_status, marketer_commission_amount, marketer_commission_status, order_status,
             mpesa_confirmation_message, mpesa_code, mpesa_authenticity_score, payment_approval_status,
             payment_approved_by, payment_approved_by_name, payment_approved_at, referrer_mpesa, payee_name, payee_phone, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($demoBookings as $dbk) {
            $insBooking->execute($dbk);
        }

        // Demo Accounting Expenses
        $expTypes = $pdo->query("SELECT id, name, category_group FROM expense_types LIMIT 4")->fetchAll();
        if (!empty($expTypes)) {
            $insExp = $pdo->prepare("
                INSERT INTO accounting_expenses
                (expense_ref, expense_type_id, expense_type_name, category_group, amount, expense_date, payment_method, reference_no, vendor_payee, description, status, recorded_by, recorded_by_name, approved_by, approved_by_name, approved_at)
                VALUES (?, ?, ?, ?, ?, ?, 'mpesa', ?, ?, ?, 'approved', ?, ?, 1, ?, ?)
            ");
            $insExp->execute([
                'EXP-DEMO-001', $expTypes[0]['id'], $expTypes[0]['name'], $expTypes[0]['category_group'],
                2200, $yesterday, 'UB47EXP01A', 'Kisumu Laser Supplies', 'Demo etching paste & protective tape',
                $m1, 'Brian Ochieng (Demo Marketer)', SUPER_ADMIN_NAME, date('Y-m-d H:i:s')
            ]);
            if (isset($expTypes[2])) {
                $insExp->execute([
                    'EXP-DEMO-002', $expTypes[2]['id'], $expTypes[2]['name'], $expTypes[2]['category_group'],
                    1500, $today, 'UB48EXP02B', 'Shell Kisumu', 'Demo field fuel allowance',
                    $m2, 'Faith Chebet (Demo Marketer)', SUPER_ADMIN_NAME, date('Y-m-d H:i:s')
                ]);
            }
        }
    }
}
