<?php

function initializeWorkspaceSchema(PDO $pdo, bool $sqlite): void {
    $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $engine = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_contacts (
        id $id,
        owner_id INT NOT NULL,
        kind VARCHAR(12) NOT NULL,
        name VARCHAR(150) NOT NULL,
        contact_person VARCHAR(150) NOT NULL DEFAULT '',
        email VARCHAR(191) NOT NULL DEFAULT '',
        phone VARCHAR(50) NOT NULL DEFAULT '',
        address VARCHAR(500) NOT NULL DEFAULT ''
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_products (
        id $id,
        kind VARCHAR(12) NOT NULL,
        name VARCHAR(150) NOT NULL,
        price_cents BIGINT NOT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_orders (
        id $id,
        owner_id INT NOT NULL,
        contact_id INT NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'draft',
        revision INT NOT NULL DEFAULT 1,
        total_cents BIGINT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        confirmed_at DATETIME NULL,
        FOREIGN KEY (contact_id) REFERENCES workspace_contacts(id)
    )$engine");
    // Absence of a grant locks both legacy and newly confirmed orders.
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_order_unlocks (
        order_id INT PRIMARY KEY,
        unlocked_by INT NOT NULL,
        unlocked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (order_id) REFERENCES workspace_orders(id)
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_order_lines (
        id $id,
        order_id INT NOT NULL,
        product_id INT NOT NULL,
        name VARCHAR(150) NOT NULL,
        kind VARCHAR(12) NOT NULL,
        quantity_units INT NOT NULL,
        price_cents BIGINT NOT NULL,
        subtotal_cents BIGINT NOT NULL,
        FOREIGN KEY (order_id) REFERENCES workspace_orders(id),
        FOREIGN KEY (product_id) REFERENCES workspace_products(id)
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_invoices (
        id $id,
        order_id INT NOT NULL UNIQUE,
        billing_details TEXT NOT NULL,
        total_cents BIGINT NOT NULL,
        paid_cents BIGINT NOT NULL DEFAULT 0,
        issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (order_id) REFERENCES workspace_orders(id)
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_invoice_payments (
        id $id,
        invoice_id INT NOT NULL,
        amount_cents BIGINT NOT NULL,
        method VARCHAR(20) NOT NULL,
        reference VARCHAR(100) NOT NULL,
        recorded_by INT NOT NULL,
        paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (invoice_id, reference),
        FOREIGN KEY (invoice_id) REFERENCES workspace_invoices(id)
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_order_projects (
        id $id,
        order_id INT NOT NULL,
        project_number INT NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'planned',
        UNIQUE (order_id, project_number),
        FOREIGN KEY (order_id) REFERENCES workspace_orders(id)
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_project_addition_lines (
        line_id INT PRIMARY KEY,
        project_id INT NOT NULL,
        FOREIGN KEY (line_id) REFERENCES workspace_order_lines(id),
        FOREIGN KEY (project_id) REFERENCES workspace_order_projects(id)
    )$engine");

    // Additive upgrades for both existing SQLite installations and cPanel MySQL.
    $columns = [
        'workspace_products' => ['trackable' => 'INT NOT NULL DEFAULT 0'],
        'workspace_orders' => ['is_purchase' => 'INT NOT NULL DEFAULT 0', 'billing_snapshot' => 'TEXT NULL',
            'received_at' => 'DATETIME NULL', 'cancelled_at' => 'DATETIME NULL',
            'cancelled_by' => 'INT NULL', 'cancel_reason' => 'VARCHAR(500) NULL'],
        'workspace_invoices' => ['cancelled_at' => 'DATETIME NULL', 'cancelled_by' => 'INT NULL',
            'cancel_reason' => 'VARCHAR(500) NULL'],
        'workspace_order_projects' => ['installer_id' => 'INT NULL', 'machine_id' => 'INT NULL',
            'machine_health' => 'VARCHAR(30) NULL', 'version' => 'INT NOT NULL DEFAULT 1'],
        'workspace_order_lines' => ['trackable' => 'INT NOT NULL DEFAULT 0'],
        'workspace_invoice_payments' => ['account_paid_to' => "VARCHAR(150) NOT NULL DEFAULT ''",
            'payee' => "VARCHAR(150) NOT NULL DEFAULT ''",
            'mpesa_message' => "TEXT NULL",
            'transaction_cost_cents' => 'INT NOT NULL DEFAULT 0']
    ];
    foreach ($columns as $table => $fields) {
        $existing = $sqlite
            ? array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC), 'name')
            : $pdo->query("SHOW COLUMNS FROM $table")->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_diff_key($fields, array_flip($existing)) as $field => $definition) {
            try {
                $pdo->exec("ALTER TABLE $table ADD COLUMN $field $definition");
            } catch (PDOException $e) {
                // Another first request can finish the same migration concurrently.
                if (stripos($e->getMessage(), 'duplicate column') === false) throw $e;
            }
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_expense_unlocks (
        expense_id INT PRIMARY KEY, unlocked_by INT NOT NULL, unlocked_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_machines (
        id $id, name VARCHAR(150) NOT NULL, serial_no VARCHAR(100) NOT NULL UNIQUE,
        installer_id INT NULL, health VARCHAR(30) NOT NULL DEFAULT 'healthy', version INT NOT NULL DEFAULT 1
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_project_events (
        id $id, project_id INT NOT NULL, actor_id INT NOT NULL, event_name VARCHAR(30) NOT NULL,
        happened_at DATETIME NOT NULL, notes VARCHAR(500) NULL,
        FOREIGN KEY (project_id) REFERENCES workspace_order_projects(id)
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_project_photos (
        id $id, project_id INT NOT NULL, actor_id INT NOT NULL, stage VARCHAR(10) NOT NULL,
        taken_at DATETIME NOT NULL, jpeg MEDIUMTEXT NOT NULL,
        FOREIGN KEY (project_id) REFERENCES workspace_order_projects(id)
    )$engine");

    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_field_plans (
        id $id, employee_id INT NOT NULL, destination VARCHAR(150) NOT NULL,
        departure DATETIME NOT NULL, return_home DATETIME NOT NULL, legs TEXT NOT NULL,
        transport_cents BIGINT NOT NULL, lunch_cents INT NOT NULL, lunch_mode VARCHAR(10) NOT NULL,
        notes VARCHAR(500) NULL, version INT NOT NULL DEFAULT 1, cancelled_at DATETIME NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_expense_funds (
        expense_id INT PRIMARY KEY, account_name VARCHAR(150) NOT NULL
    )$engine");

    // Holder 0 represents the storeroom. All other holders are employee IDs.
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_stock (
        product_id INT NOT NULL,
        holder_id INT NOT NULL,
        quantity_units BIGINT NOT NULL,
        PRIMARY KEY (product_id, holder_id),
        FOREIGN KEY (product_id) REFERENCES workspace_products(id)
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_stock_moves (
        id $id,
        product_id INT NOT NULL,
        order_id INT NULL,
        from_holder INT NULL,
        to_holder INT NOT NULL,
        quantity_units BIGINT NOT NULL,
        recorded_by INT NOT NULL,
        moved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (order_id) REFERENCES workspace_orders(id),
        FOREIGN KEY (product_id) REFERENCES workspace_products(id)
    )$engine");

    // Carry forward project IDs and statuses from installations with one project per order.
    $legacyTable = $sqlite
        ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'workspace_projects'"
        : "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'workspace_projects'";
    if ($pdo->query($legacyTable)->fetchColumn()) {
        $missing = ' FROM workspace_projects old_project
            LEFT JOIN workspace_order_projects new_project ON new_project.id = old_project.id
            WHERE new_project.id IS NULL';
        if ($pdo->query('SELECT 1' . $missing . ' LIMIT 1')->fetchColumn()) {
            $insert = $sqlite ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
            $pdo->exec("$insert INTO workspace_order_projects (id, order_id, project_number, status)
                SELECT old_project.id, old_project.order_id, 1, old_project.status" . $missing);
        }
    }
}
