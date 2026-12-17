<?php
// Called only from the authenticated workspace controller.
function fieldNow(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d H:i:s');
}

function fieldInstallers(PDO $pdo): array {
    $users = $pdo->query("SELECT id, name, role, enabled_modules FROM users WHERE account_status = 'active'
        AND role IN ('installer', 'technician', 'marketer_installer') ORDER BY name, id")->fetchAll(PDO::FETCH_ASSOC);
    return array_values(array_map(function ($u) {
        return ['id' => $u['id'], 'name' => $u['name']];
    }, array_filter($users, function ($u) { return userHasModule($u, 'app_jobs'); })));
}

function fieldSaveMachine(PDO $pdo, array $input): int {
    $id = (int)($input['id'] ?? 0);
    $installer = (int)($input['installer_id'] ?? 0);
    workspaceRequire(!$installer || in_array($installer, array_column(fieldInstallers($pdo), 'id')), 'Select an active installer.');
    $health = $input['health'] ?? '';
    workspaceRequire(in_array($health, ['healthy','service_due','faulty'], true), 'Choose a machine condition.');
    $pdo->beginTransaction();
    if ($id) {
        $change = workspaceQuery($pdo, 'UPDATE workspace_machines SET installer_id = ?, health = ?, version = version + 1 WHERE id = ? AND version = ?',
            [$installer ?: null, $health, $id, (int)($input['version'] ?? 0)]);
        workspaceRequire($change->rowCount() === 1, 'Machine changed. Refresh stock.', 409);
        $busy = workspaceQuery($pdo, "SELECT id FROM workspace_order_projects WHERE machine_id = ? AND status IN ('in_progress','paused','stopped','backorder')", [$id])->fetchColumn();
        workspaceRequire(!$busy, 'Finish the active project before changing this machine.', 409);
    } else {
        $name = workspaceText($input['name'] ?? '', 150, 'machine name', true);
        $serial = workspaceText($input['serial_no'] ?? '', 100, 'asset or serial number', true);
        workspaceRequire(!workspaceQuery($pdo, 'SELECT id FROM workspace_machines WHERE serial_no = ?', [$serial])->fetchColumn(), 'That machine is already registered.');
        workspaceQuery($pdo, 'INSERT INTO workspace_machines (name, serial_no, installer_id, health) VALUES (?, ?, ?, ?)',
            [$name, $serial, $installer ?: null, $health]);
        $id = (int)$pdo->lastInsertId();
    }
    $pdo->commit();
    return $id;
}

function fieldProjectDetails(PDO $pdo, int $id, int $owner, bool $jobs): array {
    $job = workspaceQuery($pdo, 'SELECT p.installer_id, u.name AS installer, p.version, p.machine_id, p.machine_health,
        m.name AS machine, m.serial_no FROM workspace_order_projects p LEFT JOIN users u ON u.id = p.installer_id
        LEFT JOIN workspace_machines m ON m.id = p.machine_id WHERE p.id = ?', [$id])->fetch();
    $job['can_work'] = $jobs && (!$job['installer_id'] || (int)$job['installer_id'] === $owner);
    $job['machines'] = $job['can_work'] ? workspaceQuery($pdo, "SELECT id, name, serial_no FROM workspace_machines
        WHERE installer_id = ? AND health != 'faulty' ORDER BY name", [$owner])->fetchAll() : [];
    $job['events'] = workspaceQuery($pdo, 'SELECT e.event_name, e.happened_at, e.notes, u.name FROM workspace_project_events e
        LEFT JOIN users u ON u.id = e.actor_id WHERE project_id = ? ORDER BY e.id', [$id])->fetchAll();
    $job['photos'] = workspaceQuery($pdo, 'SELECT id, stage, taken_at FROM workspace_project_photos WHERE project_id = ? ORDER BY id', [$id])->fetchAll();
    return $job;
}

function fieldProjectAction(PDO $pdo, int $id, array $input, int $owner): void {
    $states = [
        'accept' => [['planned'], 'accepted'],
        'start' => [['accepted','stopped'], 'in_progress'],
        'pause' => [['in_progress'], 'paused'],
        'resume' => [['paused','backorder'], 'in_progress'],
        'stop' => [['in_progress','paused'], 'stopped'],
        'backorder' => [['accepted','in_progress','paused','stopped'], 'backorder'],
        'finish' => [['in_progress','paused','stopped'], 'finished'],
        'done' => [['finished'], 'completed']
    ];
    $event = $input['event'] ?? '';
    $photo = in_array($event, ['before','after'], true);
    workspaceRequire($photo || isset($states[$event]), 'Choose a project action.');
    $notes = workspaceText($input['notes'] ?? '', 500, 'details of outstanding work or supplies', $event === 'backorder');
    $pdo->beginTransaction();
    $changed = workspaceQuery($pdo, "UPDATE workspace_order_projects SET version = version + 1
        WHERE id = ? AND version = ? AND status NOT IN ('cancelled','completed') AND (installer_id IS NULL OR installer_id = ?)",
        [$id, (int)($input['version'] ?? 0), $owner]);
    workspaceRequire($changed->rowCount() === 1, 'Project changed or claimed by another installer. Reopen it.', 409);
    $job = workspaceQuery($pdo, 'SELECT * FROM workspace_order_projects WHERE id = ?', [$id])->fetch();
    $now = fieldNow();
    $machine = $job['machine_id'];
    $health = $job['machine_health'];
    if ($photo) {
        workspaceRequire($job['installer_id'], 'Accept the project before uploading photos.');
        $jpeg = $input['jpeg'] ?? '';
        workspaceRequire(is_string($jpeg) && strlen($jpeg) <= 1900000, 'Photo is too large.');
        $bytes = base64_decode($jpeg, true);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        workspaceRequire($info && $info[2] === IMAGETYPE_JPEG && max($info[0], $info[1]) <= 1800, 'Choose a valid JPEG photo.');
        workspaceQuery($pdo, 'INSERT INTO workspace_project_photos (project_id, actor_id, stage, taken_at, jpeg) VALUES (?, ?, ?, ?, ?)',
            [$id, $owner, $event, $now, $jpeg]);
    } else {
        [$allowed, $status] = $states[$event];
        workspaceRequire(in_array($job['status'], $allowed, true), 'Action unavailable for this project status.', 409);
        if (!$machine && in_array($event, ['start','resume','finish'], true) && !empty($input['machine_id'])) {
            $machine = (int)$input['machine_id'];
            $assigned = workspaceQuery($pdo, "UPDATE workspace_machines SET version = version + 1 WHERE id = ? AND installer_id = ? AND health != 'faulty'", [$machine, $owner]);
            workspaceRequire($assigned->rowCount() === 1, 'Choose a working machine assigned to you.');
            workspaceRequire(!workspaceQuery($pdo, "SELECT id FROM workspace_order_projects WHERE machine_id = ?
                AND status IN ('in_progress','paused','stopped','backorder')", [$machine])->fetchColumn(), 'Machine already in use.');
        }
        if ($event === 'finish') {
            $health = $input['health'] ?? '';
            workspaceRequire(in_array($health, ['healthy','service_due','faulty'], true) || (!$machine && $health === 'not_used'), 'Report the machine condition.');
            if ($machine) workspaceQuery($pdo, 'UPDATE workspace_machines SET health = ?, version = version + 1 WHERE id = ?', [$health, $machine]);
            $notes = str_replace('_', ' ', $health) . ($notes ? ' · ' . $notes : '');
        }
        workspaceQuery($pdo, 'UPDATE workspace_order_projects SET installer_id = ?, status = ?, machine_id = ?, machine_health = ? WHERE id = ?',
            [$owner, $status, $machine, $health, $id]);
    }
    workspaceQuery($pdo, 'INSERT INTO workspace_project_events (project_id, actor_id, event_name, happened_at, notes) VALUES (?, ?, ?, ?, ?)',
        [$id, $owner, $event, $now, mb_substr($notes, 0, 500)]);
    $pdo->commit();
}

function fieldCancel(PDO $pdo, int $id, bool $order, array $input, int $owner): void {
    $reason = workspaceText($input['reason'] ?? '', 500, 'cancellation reason', true);
    $now = fieldNow();
    $pdo->beginTransaction();
    if ($order) {
        $change = workspaceQuery($pdo, "UPDATE workspace_orders SET status = 'cancelled', cancelled_at = ?, cancelled_by = ?,
            cancel_reason = ?, revision = revision + 1 WHERE id = ? AND revision = ? AND is_purchase = 0 AND status = 'confirmed'",
            [$now, $owner, $reason, $id, (int)($input['revision'] ?? 0)]);
        workspaceRequire($change->rowCount() === 1, 'Order changed. Reopen it.', 409);
        workspaceQuery($pdo, 'DELETE FROM workspace_order_unlocks WHERE order_id = ?', [$id]);
        workspaceQuery($pdo, "UPDATE workspace_order_projects SET status = 'cancelled', version = version + 1
            WHERE order_id = ? AND status NOT IN ('completed','cancelled')", [$id]);
    }
    $key = $order ? 'order_id' : 'id';
    $invoice = workspaceQuery($pdo, "UPDATE workspace_invoices SET cancelled_at = ?, cancelled_by = ?, cancel_reason = ?
        WHERE $key = ? AND cancelled_at IS NULL AND paid_cents = ?", [$now, $owner, $reason, $id, (int)($input['paid_cents'] ?? 0)]);
    $pending = $order && workspaceQuery($pdo, 'SELECT id FROM workspace_invoices WHERE order_id = ? AND cancelled_at IS NULL', [$id])->fetchColumn();
    workspaceRequire(!$pending && ($order || $invoice->rowCount() === 1), 'Invoice changed. Reopen it before cancelling.', 409);
    $pdo->commit();
}
