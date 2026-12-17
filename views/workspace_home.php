<?php
if (!isset($hasInitMod)) {
    return;
}

$workspaceApps = [
    ['contacts', 'Contacts', 'People and businesses', 'indigo'],
    ['sales', 'Sales', 'Quotations and sales orders', 'blue'],
    ['invoices', 'Invoices', 'Customer and supplier invoices', 'teal'],
    ['projects', 'Projects', 'Installations, photos and work history', 'green'],
    ['purchases', 'Purchases', 'Supplier orders and receipts', 'amber'],
    ['stock', 'Stock', 'Machines and tracked goods', 'green'],
    ['expenses', 'Expenses', 'Business expenses and claims', 'rose'],
    ['plans', 'Field plans', 'Transport fares and lunch estimates', 'amber'],
    ['funds', 'Cash planning', 'Operational, reserve and daily probability', 'teal'],
    ['employees', 'Employees', 'Staff directory and account access', 'violet'],
    ['accounting', 'Accounting', 'Financial reports and ledger', 'slate'],
];
$workspaceTools = [
    ['app_map', 'map', 'Territory Map', 'map', 'blue'],
    ['app_pins', 'pin', 'Prospecting', 'map', 'indigo'],
    ['app_sales', 'sales', 'Vehicle Bookings', 'sales', 'teal'],
    ['app_jobs', 'jobs', 'Technician Jobs', 'jobs', 'amber'],
    ['app_receipts', 'receipt', 'Thermal Receipts', 'expenses', 'slate'],
    ['app_referrals', 'referrals', 'Referrals', 'contacts', 'violet'],
    ['app_dashboard', 'manager', 'Operations Reports', 'accounting', 'green'],
    ['app_admin', 'admin', 'Administration', 'jobs', 'slate'],
];
$workspaceIcons = [
    'contacts' => '<rect x="4" y="3" width="16" height="18" rx="3"/><circle cx="12" cy="9" r="2.5"/><path d="M8 17v-1a4 4 0 0 1 8 0v1M2 8h2m-2 8h2"/>',
    'sales' => '<path d="M3 4h2l3 11h10l3-8H6"/><circle cx="9" cy="20" r="1"/><circle cx="18" cy="20" r="1"/>',
    'invoices' => '<path d="M6 3h9l4 4v14H6zM14 3v5h5M9 12h7m-7 4h7"/>',
    'stock' => '<path d="M3 7l9-4 9 4v10l-9 4-9-4zM3 7l9 4 9-4M12 11v10M8 5l9 4"/>',
    'purchases' => '<rect x="4" y="7" width="16" height="14" rx="3"/><path d="M8 9V6a4 4 0 0 1 8 0v3m-7 6 2 2 4-4"/>',
    'expenses' => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6m-6 4h6m-6 4h3"/>',
    'plans' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    'funds' => '<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M7 12h.01M17 12h.01"/>',
    'employees' => '<circle cx="10" cy="8" r="3"/><path d="M3 20v-2a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v2M17 5a3 3 0 0 1 0 6m2 3a4 4 0 0 1 2 4v2"/>',
    'projects' => '<rect x="3" y="4" width="18" height="16" rx="3"/><path d="M3 9h18m-12 0v11m6-11v11"/>',
    'accounting' => '<rect x="4" y="3" width="16" height="18" rx="3"/><path d="M8 8h8m-8 5h2m4 0h2m-8 4h2m4 0h2"/>',
    'map' => '<path d="m3 6 6-3 6 3 6-3v15l-6 3-6-3-6 3zM9 3v15m6-12v15"/>',
    'jobs' => '<path d="m14 6 3 3 4-4a6 6 0 0 1-7 8l-7 7a2 2 0 0 1-3-3l7-7a6 6 0 0 1 7-7z"/>',
    'search' => '<circle cx="10.5" cy="10.5" r="5.5"/><path d="m15 15 4 4"/>',
    'plus' => '<path d="M12 5v14M5 12h14"/>',
    'arrow' => '<path d="M5 12h14m-6-6 6 6-6 6"/>',
];

$workspaceSales = $hasInitMod('app_sales') && !isReferrerRole($initUser);
$workspaceFinance = $isAuthenticated && getAccountingAccessLevel($initUser) !== 'none';
$workspaceManager = isManagerRole($initUser);
$workspaceAccess = [
    'contacts' => $workspaceSales,
    'sales' => $workspaceSales,
    'invoices' => $workspaceSales || ($workspaceManager && $workspaceFinance),
    'projects' => $workspaceSales || ($hasInitMod('app_jobs') && !isReferrerRole($initUser)),
    'purchases' => $workspaceFinance,
    'stock' => $workspaceFinance && $workspaceManager,
    'expenses' => $workspaceFinance,
    'plans' => $isAuthenticated && !isReferrerRole($initUser),
    'funds' => $workspaceManager && $workspaceFinance,
    'employees' => $workspaceManager && $hasInitMod('app_dashboard'),
    'accounting' => $workspaceFinance,
];
$workspaceHasApps = in_array(true, $workspaceAccess, true);
$workspaceHasTools = count(array_filter(array_column($workspaceTools, 0), $hasInitMod)) > 0;
$workspaceIcon = static function (string $name, string $class = ''): string {
    return '<svg class="' . $class . '" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><use href="#workspace-icon-' . $name . '"/></svg>';
};
?>
<svg class="ws-icon-library" width="0" height="0" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">
  <?php foreach ($workspaceIcons as $key => $paths): ?>
    <symbol id="workspace-icon-<?= $key ?>" viewBox="0 0 24 24"><?= $paths ?></symbol>
  <?php endforeach; ?>
</svg>
<section id="view-home" class="view-section workspace workspace-home<?= $isAuthenticated ? '' : ' hidden' ?>">
  <header class="ws-hero">
    <div class="ws-hero-intro">
      <p id="workspace-greeting"><?= $isAuthenticated ? 'Welcome, ' . htmlspecialchars($initUser['name'], ENT_QUOTES, 'UTF-8') : '' ?></p>
      <h1>Workspace</h1>
    </div>
    <div class="ws-quick-actions" id="workspace-quick-actions" <?= $workspaceSales ? '' : 'hidden' ?>>
      <button type="button" class="ws-button ws-hero-primary" disabled onclick="Workspace.open('quote')">
        <?= $workspaceIcon('plus') ?> New quote
      </button>
      <button type="button" class="ws-button ws-hero-secondary" disabled onclick="Workspace.open('contact_edit')">
        <?= $workspaceIcon('contacts') ?> New contact
      </button>
    </div>
  </header>

  <p id="workspace-load-error" class="ws-empty" role="alert" hidden>Some dashboard files couldn’t load. Reload this page to try again.</p>
  <noscript><p class="ws-empty">Enable JavaScript to open your apps.</p></noscript>

  <div class="ws-home-toolbar" id="workspace-search-bar" <?= $workspaceHasApps || $workspaceHasTools ? '' : 'hidden' ?>>
    <label class="ws-home-search">
      <?= $workspaceIcon('search') ?>
      <input id="workspace-search" type="search" aria-label="Find an app" placeholder="Find an app" enterkeyhint="search" disabled oninput="Workspace.filterApps()">
    </label>
  </div>

  <div class="ws-home-content">
    <section id="workspace-apps" aria-labelledby="workspace-apps-title" <?= $workspaceHasApps ? '' : 'hidden' ?>>
      <h2 id="workspace-apps-title" class="ws-home-title">Apps</h2>
      <div class="ws-tiles">
        <?php foreach ($workspaceApps as [$key, $label, $description, $color]): ?>
          <button type="button" class="ws-tile" data-home-section="<?= $key ?>" <?= $workspaceAccess[$key] ? '' : 'hidden' ?> disabled onclick="Workspace.open('<?= $key ?>')">
            <span class="ws-tile-top">
              <span class="ws-icon ws-<?= $color ?>"><?= $workspaceIcon($key) ?></span>
              <?= $workspaceIcon('arrow', 'ws-launch-arrow') ?>
            </span>
            <strong><?= $label ?></strong>
            <span class="ws-muted"><?= $description ?></span>
          </button>
        <?php endforeach; ?>
      </div>
    </section>

    <section id="workspace-tools" class="ws-tools" aria-labelledby="workspace-tools-title" <?= $workspaceHasTools ? '' : 'hidden' ?>>
      <h2 id="workspace-tools-title" class="ws-home-title">Field tools</h2>
      <div class="ws-operations">
        <?php foreach ($workspaceTools as [$module, $view, $label, $icon, $color]): ?>
          <button type="button" class="ws-operation" data-home-module="<?= $module ?>" <?= $hasInitMod($module) ? '' : 'hidden' ?> disabled onclick="App.switchView('<?= $view ?>')">
            <span class="ws-icon ws-<?= $color ?>"><?= $workspaceIcon($icon) ?></span>
            <span><?= $label ?></span>
            <?= $workspaceIcon('arrow', 'ws-launch-arrow') ?>
          </button>
        <?php endforeach; ?>
      </div>
    </section>
  </div>
  <p id="workspace-no-apps" class="ws-empty" role="status" <?= $workspaceHasApps || $workspaceHasTools ? 'hidden' : '' ?>>Your account has no assigned apps.</p>
  <p id="workspace-no-matches" class="ws-empty" role="status" hidden>No apps match your search.</p>
</section>
