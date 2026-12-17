<?php
require_once __DIR__ . '/api/config.php';
$assetVersion = '3.43';
$initUser = getBearerOrSessionUser();
$isAuthenticated = ($initUser !== null);
$hasInitMod = function ($modKey) use ($initUser, $isAuthenticated) {
    return $isAuthenticated && userHasModule($initUser, $modKey);
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>LaserTag Pro - Marketing & Vehicle Tagging Operations</title>
  
  <!-- High-Resolution Favicons -->
  <link rel="icon" type="image/svg+xml" href="assets/icons/favicon.svg">
  <link rel="shortcut icon" href="favicon.svg" type="image/svg+xml">
  <link rel="apple-touch-icon" href="assets/icons/icon-192.png">

  <!-- PWA & Mobile Web Meta -->
  <link rel="manifest" href="manifest.json">
  <meta name="theme-color" content="#0284c7">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="default">
  <meta name="apple-mobile-web-app-title" content="LaserTag Pro">

  <!-- Tailwind CSS via CDN -->
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    if (window.tailwind) tailwind.config = {
      theme: {
        extend: {
          fontFamily: {
            sans: ['-apple-system', 'BlinkMacSystemFont', '"Segoe UI"', 'Roboto', 'Helvetica', 'Arial', 'sans-serif'],
          }
        }
      }
    }
  </script>

  <!-- Leaflet CSS & JS for OpenStreetMap -->
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin=""/>
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>

  <!-- QRCode.js for Small Thermal Mini-Receipts -->
  <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>

  <!-- Clean Enterprise Stylesheet with Cachebuster -->
  <link id="app-stylesheet" rel="stylesheet" href="assets/css/app.css?v=<?php echo $assetVersion; ?>">

  <!-- CRITICAL INLINE STYLES: Prevents SVG black fill bug & mobile cache clashes -->
  <style>
    .workspace [hidden], .view-section.hidden, body > .hidden { display: none !important; }
    .ws-icon-library { position: absolute; overflow: hidden; }
    /* Strict SVG Reset */
    svg {
      fill: none !important;
      stroke: currentColor;
    }
    .btn svg,
    .bottom-nav-item svg {
      fill: none !important;
      stroke: currentColor !important;
      stroke-width: 2 !important;
      stroke-linecap: round;
      stroke-linejoin: round;
      display: inline-block;
      vertical-align: middle;
      flex-shrink: 0;
    }

    /* Keep fixed navigation inside the viewport. */
    html, body {
      overflow-x: clip;
    }

    /* Fixed Clean Bottom Bar (Overriding any dark cache) */
    .bottom-nav {
      background-color: #ffffff !important;
      border-top: 1px solid #e2e8f0 !important;
      box-shadow: 0 -1px 3px rgba(0, 0, 0, 0.05) !important;
    }
    .bottom-nav-item {
      color: #64748b !important;
      background: none !important;
    }
    .bottom-nav-item.active {
      color: #0284c7 !important;
      font-weight: 700 !important;
    }
    .bottom-nav-item svg {
      width: 22px !important;
      height: 22px !important;
      margin-bottom: 2px !important;
    }

    /* Strict Hiding for unpermitted bottom navigation items */
    .bottom-nav-item.hidden,
    .bottom-nav-item[hidden],
    .bottom-nav-item[style*="display: none"],
    .bottom-nav-item[style*="display:none"] {
      display: none !important;
      visibility: hidden !important;
      width: 0 !important;
      height: 0 !important;
      flex: 0 0 0 !important;
      padding: 0 !important;
      margin: 0 !important;
      pointer-events: none !important;
    }

    /* Button Touch Targets (44px+) & Sizing Standards */
    .btn {
      min-height: 44px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      white-space: nowrap;
      box-sizing: border-box;
    }
    .btn-sm {
      min-height: 36px;
      padding: 6px 10px;
    }
    .btn-md {
      min-height: 44px;
      padding: 8px 14px;
    }
    .btn-lg {
      min-height: 48px;
    }
  </style>
</head>
<body class="bg-slate-50 text-slate-900 min-h-screen">

  <!-- ========================================================
       TOP HEADER (Space-managed, zero horizontal scrolling)
       ======================================================== -->
  <header class="app-header no-print bg-white border-b border-slate-200 sticky top-0 z-50 w-full">
    <div class="app-header-inner mx-auto flex items-center justify-between gap-1.5 w-full">
      <div class="app-brand-wrap">
        <a href="index.php" onclick="if (typeof Workspace !== 'undefined' && App.currentUser) { event.preventDefault(); Workspace.home(); }" title="LaserTag Pro home" class="app-brand">
          <img src="assets/icons/favicon.svg" alt="" width="34" height="34">
          <span>LaserTag Pro</span>
        </a>
      </div>

      <div class="app-header-actions">
        <button type="button" id="btn-refresh-app" aria-label="Refresh app" title="Refresh app" onclick="typeof App === 'undefined' || !App.refreshWindow ? window.location.reload() : App.refreshWindow(this)">
          <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M20 10a8.2 8.2 0 1 0-.8 6M20 4v6h-6"/>
          </svg>
          <span>Refresh</span>
        </button>
        <!-- App Launcher Button -->
        <button type="button" onclick="Workspace.home()" aria-label="All apps" title="All apps" class="header-apps-button w-8 h-8 rounded border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700 flex items-center justify-center shrink-0 cursor-pointer transition">
          <svg class="w-4 h-4 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24">
            <rect x="3" y="3" width="5" height="5" rx="1"></rect>
            <rect x="10" y="3" width="5" height="5" rx="1"></rect>
            <rect x="17" y="3" width="5" height="5" rx="1"></rect>
            <rect x="3" y="10" width="5" height="5" rx="1"></rect>
            <rect x="10" y="10" width="5" height="5" rx="1"></rect>
            <rect x="17" y="10" width="5" height="5" rx="1"></rect>
            <rect x="3" y="17" width="5" height="5" rx="1"></rect>
            <rect x="10" y="17" width="5" height="5" rx="1"></rect>
            <rect x="17" y="17" width="5" height="5" rx="1"></rect>
          </svg>
        </button>

        <div id="gps-status-pill" class="hidden md:flex text-xs px-2 py-1 rounded border border-emerald-200 bg-emerald-50 text-emerald-800 items-center gap-1.5 font-medium whitespace-nowrap shrink-0">
          <span class="w-2 h-2 rounded-full bg-emerald-600 inline-block shrink-0"></span>
          <span>GPS Active</span>
        </div>

        <!-- Sound Notifications Toggle & Live Notifications Bell (Authenticated) -->
        <button type="button" id="btn-sound-toggle" onclick="App.toggleSound()" title="Toggle Notification Sound" class="<?php echo $isAuthenticated ? 'flex' : 'hidden'; ?> w-8 h-8 rounded border border-slate-200 bg-slate-50 hover:bg-slate-100 text-emerald-700 items-center justify-center shrink-0 cursor-pointer transition">
          <svg id="sound-icon-on" class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon><path d="M19.07 4.93a10 10 0 0 1 0 14.14"></path><path d="M15.54 8.46a5 5 0 0 1 0 7.07"></path></svg>
          <svg id="sound-icon-off" class="hidden w-4 h-4 stroke-slate-400 stroke-2 fill-none" viewBox="0 0 24 24"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon><line x1="23" y1="9" x2="17" y2="15"></line><line x1="17" y1="9" x2="23" y2="15"></line></svg>
        </button>

        <button type="button" id="btn-notifications-bell" onclick="App.openNotificationsModal()" title="Live Notifications" class="<?php echo $isAuthenticated ? 'flex' : 'hidden'; ?> relative w-8 h-8 rounded border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700 items-center justify-center shrink-0 cursor-pointer transition">
          <svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
          <span id="notif-bell-badge" class="hidden absolute -top-1 -right-1 min-w-[16px] h-4 px-1 rounded-full bg-rose-600 text-white text-[9px] font-bold flex items-center justify-center">0</span>
        </button>

        <!-- Authenticated User Profile Button -->
        <button type="button" onclick="App.openProfileModal()" id="btn-user-profile" title="Click Profile for Account, Modules & Admin Settings" class="<?php echo $isAuthenticated ? 'flex' : 'hidden'; ?> h-8 text-xs px-2 py-0.5 rounded border border-slate-200 bg-slate-100 hover:bg-slate-200 font-semibold text-slate-800 items-center gap-1.5 shrink-0 cursor-pointer transition max-w-[155px]">
          <span id="user-avatar-initial" class="w-5 h-5 rounded-full bg-slate-900 text-white text-[9px] flex items-center justify-center font-bold shrink-0">
            <?php echo $isAuthenticated ? strtoupper(substr($initUser['name'] ?? 'U', 0, 1)) : 'U'; ?>
          </span>
          <span id="user-name-display" class="truncate max-w-[55px] sm:max-w-[80px]">
            <?php echo $isAuthenticated ? htmlspecialchars(explode(' ', $initUser['name'] ?? 'User')[0]) : ''; ?>
          </span>
          <span id="user-role-badge" class="text-[9px] bg-slate-800 text-white px-1.5 py-0.5 rounded font-bold uppercase shrink-0 truncate max-w-[62px]">
            <?php echo $isAuthenticated ? htmlspecialchars($initUser['role'] ?? '') : ''; ?>
          </span>
        </button>

        <!-- Guest Auth Buttons (shown when signed out) -->
        <div id="header-guest-auth" class="<?php echo $isAuthenticated ? 'hidden' : 'flex'; ?> items-center gap-1 shrink-0">
          <button type="button" onclick="App.showAuthMode('login')" class="btn btn-secondary btn-sm text-xs h-8 py-0 px-2 shrink-0">
            Sign In
          </button>
          <button type="button" onclick="App.showAuthMode('register')" class="btn btn-primary btn-sm text-xs h-8 py-0 px-2 shrink-0">
            Sign Up
          </button>
        </div>
      </div>
    </div>
  </header>

  <!-- Demo Data Mode Banner (Admin only, visible when demo dataset is active) -->
  <div id="demo-mode-banner" class="no-print hidden bg-amber-400 text-amber-950 text-[11px] font-bold text-center py-1 px-2 sticky z-40">
    DEMO DATA MODE &mdash; you are viewing sample records. Production data is untouched.
    <button type="button" onclick="App.setDataMode('production')" class="underline ml-1 cursor-pointer">Switch to Production</button>
  </div>

  <!-- MAIN APP CONTAINER -->
  <main class="app-container">

    <!-- ========================================================
         VIEW AUTH: MANDATORY SIGN UP & SIGN IN GATEWAY
         "users must sign up with their emails to start using the app, log in is saved"
         ======================================================== -->
    <section id="view-auth" class="view-section <?php echo $isAuthenticated ? 'hidden' : ''; ?> max-w-md mx-auto py-4 px-2">
      <div class="card p-5 sm:p-6 shadow-xl border border-slate-200 bg-white rounded-xl">
        <!-- App Brand Header -->
        <div class="text-center pb-4 mb-4 border-b border-slate-100">
          <div class="w-14 h-14 mx-auto rounded-xl bg-slate-900 flex items-center justify-center shadow-md mb-2.5 border border-slate-700">
            <svg class="w-8 h-8" viewBox="0 0 64 64">
              <path d="M32 4 L54 13 V28 C54 44 44 54 32 60 C20 54 10 44 10 28 V13 Z" fill="#0284c7" stroke="#ffffff" stroke-width="2"/>
              <circle cx="32" cy="30" r="10" fill="none" stroke="#38bdf8" stroke-width="2.5"/>
              <circle cx="32" cy="30" r="3" fill="#38bdf8"/>
            </svg>
          </div>
          <h1 class="text-lg font-black text-slate-900 tracking-tight">LaserTag Pro Kenya</h1>
          <p class="text-xs text-slate-500 mt-0.5">Vehicle Anti-Theft Laser Engraving & Field Operations</p>
          <div class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-semibold bg-sky-50 text-sky-800 border border-sky-200 mt-2">
            <span class="w-1.5 h-1.5 rounded-full bg-sky-600"></span>
            <span>Controlled access &mdash; sign in with your approved account</span>
          </div>
        </div>

        <!-- Auth Mode Toggle Tabs (Sign In default for controlled production access) -->
        <div class="grid grid-cols-2 p-1 bg-slate-100 rounded-lg mb-5 text-xs font-semibold">
          <button type="button" id="tab-auth-login" onclick="App.showAuthMode('login')" class="py-2 rounded-md transition text-center cursor-pointer bg-white text-slate-900 shadow-sm font-bold">
            Sign In
          </button>
          <button type="button" id="tab-auth-register" onclick="App.showAuthMode('register')" class="py-2 rounded-md transition text-center cursor-pointer text-slate-600 hover:text-slate-900">
            Request Access
          </button>
        </div>

        <!-- FORM 1: SIGN UP WITH EMAIL (Requires Admin approval) -->
        <form id="auth-gate-register-form" onsubmit="App.submitGateRegister(event)" class="space-y-3.5 hidden">
          <div class="p-2.5 bg-sky-50 border border-sky-100 rounded text-[11px] text-sky-900 leading-snug flex items-start gap-2">
            <svg class="w-4 h-4 stroke-sky-700 stroke-2 fill-none shrink-0 mt-0.5" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>
            <div>
              <strong>Staff Access Only:</strong> Referrers do <strong>not</strong> have login access into this app. New staff requests require <strong>Admin approval</strong> before signing in.
            </div>
          </div>

          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Full Name</label>
            <input type="text" id="gate-reg-name" required placeholder="e.g. Wilson Otieno" class="form-control text-xs h-10">
          </div>

          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Email Address <span class="text-rose-500">*</span></label>
            <input type="email" id="gate-reg-email" required placeholder="e.g. wilson@flowcode.co.ke" class="form-control text-xs h-10">
            <p class="text-[10px] text-slate-500 mt-0.5">Used for authentication, notifications & commission statements</p>
          </div>

          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">M-Pesa Number (for commission payouts) <span class="text-rose-500">*</span></label>
            <input type="tel" id="gate-reg-phone" required pattern="[0-9+ ]{9,15}" placeholder="e.g. 0712 345 678" class="form-control text-xs h-10">
          </div>

          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Create Password <span class="text-rose-500">*</span></label>
            <div class="relative">
              <input type="password" id="gate-reg-password" required minlength="6" placeholder="At least 6 characters" class="form-control text-xs h-10 pr-9">
              <button type="button" onclick="App.togglePasswordVisibility('gate-reg-password')" class="absolute right-2 top-2.5 text-slate-400 hover:text-slate-600">
                <svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
              </button>
            </div>
          </div>

          <div class="flex items-center gap-2 pt-1 text-xs text-slate-600">
            <input type="checkbox" id="gate-reg-remember" checked class="rounded border-slate-300 text-sky-600 focus:ring-sky-500 w-4 h-4 cursor-pointer">
            <label for="gate-reg-remember" class="cursor-pointer text-[11px] font-medium">Save login automatically on this device</label>
          </div>

          <div class="pt-2">
            <button type="submit" id="btn-gate-register" class="btn btn-primary btn-block btn-lg w-full text-xs font-bold py-3 flex items-center justify-center gap-2">
              <span>Request Staff Access &rarr;</span>
            </button>
          </div>
        </form>

        <!-- FORM 2: SIGN IN WITH EMAIL (Default view for controlled production access) -->
        <form id="auth-gate-login-form" onsubmit="App.submitGateLogin(event)" class="space-y-3.5">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Email Address</label>
            <input type="email" id="gate-login-email" required placeholder="e.g. yourname@flowcode.co.ke" class="form-control text-xs h-10">
          </div>

          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Password</label>
            <div class="relative">
              <input type="password" id="gate-login-password" required placeholder="Enter account password" class="form-control text-xs h-10 pr-9">
              <button type="button" onclick="App.togglePasswordVisibility('gate-login-password')" class="absolute right-2 top-2.5 text-slate-400 hover:text-slate-600">
                <svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
              </button>
            </div>
          </div>

          <div class="flex items-center justify-between text-xs text-slate-600 pt-1">
            <label class="flex items-center gap-2 cursor-pointer text-[11px] font-medium">
              <input type="checkbox" id="gate-login-remember" checked class="rounded border-slate-300 text-sky-600 focus:ring-sky-500 w-4 h-4 cursor-pointer">
              <span>Save login on this device</span>
            </label>
          </div>

          <div class="pt-2">
            <button type="submit" id="btn-gate-login" class="btn btn-primary btn-block btn-lg w-full text-xs font-bold py-3 flex items-center justify-center gap-2">
              <span>Sign In to App &rarr;</span>
            </button>
          </div>
        </form>
      </div>
    </section>

    <!-- ========================================================
         VIEW 1: MAP & FIELD PROSPECTING EXPLORER
         ======================================================== -->
    <?php require __DIR__ . '/views/workspace_home.php'; ?>
    <section id="view-workspace" class="view-section hidden workspace"></section>

    <section id="view-map" class="view-section hidden">
      <!-- Search & Filters Card -->
      <div class="card p-4 mb-4">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5 mb-3">
          <div>
            <label class="block text-[11px] font-semibold text-slate-600 mb-1">County</label>
            <select id="map-filter-county" class="form-control text-xs">
              <option value="">All Counties</option>
            </select>
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Sub-County</label>
            <select id="map-filter-subcounty" class="form-control text-xs" disabled>
              <option value="">All Sub-Counties</option>
            </select>
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Area / Ward</label>
            <select id="map-filter-area" class="form-control text-xs">
              <option value="">All Marked Areas</option>
            </select>
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Partner Category</label>
            <select id="map-filter-category" class="form-control text-xs">
              <option value="">All Partner Categories</option>
              <option value="car_wash">Car Wash &amp; Detailing</option>
              <option value="auto_garage">Auto Garages &amp; Mechanics</option>
              <option value="filling_station">Petrol / Filling Stations</option>
              <option value="spare_parts">Auto Spare Parts</option>
            </select>
          </div>
        </div>

        <div class="flex flex-col sm:flex-row sm:items-center justify-between pt-2.5 border-t border-slate-100 gap-2">
          <div class="flex items-center gap-2 flex-1 min-w-0">
            <input type="text" id="map-filter-search" placeholder="Search area, road, or business name..." class="form-control text-xs flex-1">
            <button type="button" id="btn-clear-map-filters" onclick="App.clearMapFilters()" class="hidden btn btn-secondary btn-sm text-[11px] shrink-0 whitespace-nowrap">Clear</button>
          </div>
          <div class="flex items-center gap-1.5 shrink-0">
            <button type="button" id="btn-fit-all-pins" onclick="App.fitMapToMarkers()" class="btn btn-primary btn-sm text-[11px] shrink-0 whitespace-nowrap">
              <span>Show All Pins</span>
            </button>
            <button type="button" id="btn-locate-me" class="btn btn-secondary btn-sm text-[11px] shrink-0 whitespace-nowrap">
              <svg class="w-4 h-4 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24">
                <circle cx="12" cy="12" r="7"></circle>
                <line x1="12" y1="2" x2="12" y2="5"></line>
                <line x1="12" y1="19" x2="12" y2="22"></line>
                <line x1="2" y1="12" x2="5" y2="12"></line>
                <line x1="19" y1="12" x2="22" y2="12"></line>
              </svg>
              <span>My GPS</span>
            </button>
          </div>
        </div>
      </div>

      <!-- Map Display Container -->
      <div class="card p-0 overflow-hidden mb-4 border border-slate-300">
        <div id="map-pins-summary-bar" class="bg-slate-50 border-b border-slate-200 px-3.5 py-2 flex items-center justify-between gap-2 text-xs">
          <span id="map-pins-summary-text" class="font-semibold text-slate-700">Loading marked pins...</span>
          <span class="text-[11px] text-slate-500 hidden sm:inline">Tap any pin for details &bull; Tap map to pick GPS</span>
        </div>
        <div id="map"></div>
        <div class="bg-white border-t border-slate-200 px-4 py-2 flex flex-wrap gap-4 text-xs text-slate-600">
          <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-full bg-sky-600 inline-block"></span> Car Wash</span>
          <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-full bg-orange-600 inline-block"></span> Garage</span>
          <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-full bg-emerald-600 inline-block"></span> Petrol Station</span>
          <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-full bg-purple-600 inline-block"></span> Spares</span>
        </div>
      </div>

      <!-- Action Buttons Row (Touch Targets 48px) -->
      <div id="map-action-buttons-row" class="grid grid-cols-2 gap-3 mb-6">
        <button type="button" id="map-action-btn-pin" onclick="App.switchView('pin')" class="btn btn-primary btn-block btn-lg">
          <svg class="w-5 h-5 stroke-white stroke-2 fill-none shrink-0" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7z"></path><circle cx="12" cy="9" r="2.5"></circle></svg>
          <span class="text-xs sm:text-sm font-semibold">Pin Marketing Visit</span>
        </button>
        <button type="button" id="map-action-btn-sales" onclick="App.switchView('sales')" class="btn btn-success btn-block btn-lg">
          <svg class="w-5 h-5 stroke-white stroke-2 fill-none shrink-0" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
          <span class="text-xs sm:text-sm font-semibold">Book Vehicle Tagging</span>
        </button>
      </div>

      <!-- Pinned Partner Locations Feed -->
      <div class="card p-4">
        <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
          <div class="flex items-center gap-2">
            <h3 class="font-bold text-xs uppercase tracking-wide text-slate-700">Marked Partner Locations</h3>
            <span id="locations-feed-count" class="text-[10px] font-bold bg-sky-100 text-sky-800 border border-sky-200 px-2 py-0.5 rounded-full">0 pins</span>
          </div>
          <div class="flex items-center gap-3">
            <label class="inline-flex items-center gap-1.5 text-[11px] text-slate-600 cursor-pointer">
              <input type="checkbox" id="map-show-cancelled" onchange="App.loadLocations()" class="rounded border-slate-300 text-rose-600 focus:ring-0">
              <span>Show Cancelled</span>
            </label>
            <button type="button" onclick="App.loadLocations()" class="text-xs text-sky-700 font-semibold hover:underline">Refresh</button>
          </div>
        </div>
        <div id="locations-feed-container" class="space-y-3">
          <div class="text-center py-6 text-slate-400 text-xs">Loading target partner locations...</div>
        </div>
      </div>
    </section>


    <!-- ========================================================
         VIEW 2: PIN NEW MARKETING VISIT (FIELD RECORDER)
         ======================================================== -->
    <section id="view-pin" class="view-section hidden">
      <div class="card p-6">
        <div class="pb-4 mb-4 border-b border-slate-200 flex items-center justify-between">
          <div>
            <h2 class="font-bold text-base text-slate-900">Record Marketing Visit</h2>
            <p class="text-xs text-slate-500 mt-0.5">Prospect partner: Car wash, auto garage, or filling station</p>
          </div>
          <button type="button" onclick="App.requestLiveLocation()" class="btn btn-secondary btn-sm">
            <svg class="w-4 h-4 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><polyline points="23 4 23 10 17 10"></polyline><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path></svg>
            <span>Refresh GPS</span>
          </button>
        </div>

        <!-- Dynamic Duplicate / 100m Cluster Warning Box -->
        <div id="duplicate-alert-box" class="hidden"></div>

        <form id="pin-location-form" enctype="multipart/form-data">
          <!-- GPS Coordinates Status Box -->
          <div class="bg-slate-50 border border-slate-200 rounded p-3 mb-4 flex items-center justify-between">
            <div>
              <div class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide">Live GPS Coordinates</div>
              <div id="coords-badge-display" class="font-mono text-xs font-semibold text-slate-900 mt-0.5">
                -1.264500, 36.804200 (Device GPS)
              </div>
            </div>
            <input type="hidden" id="pin-lat" name="latitude" value="-1.264500">
            <input type="hidden" id="pin-lon" name="longitude" value="36.804200">
            <button type="button" onclick="App.requestLiveLocation()" class="btn btn-secondary btn-sm">
              Update Coordinates
            </button>
          </div>

          <!-- Business Category -->
          <div class="form-group">
            <label class="form-label" for="pin-category">Target Business Type *</label>
            <select name="category" id="pin-category" required class="form-control">
              <option value="car_wash">Car Wash / Detailing Bay (Interacts with car owners)</option>
              <option value="auto_garage">Auto Garage & Mechanics (Service, repair, bodywork)</option>
              <option value="filling_station">Petrol Station / Service Island</option>
              <option value="spare_parts">Auto Spare Parts & Accessories Shop</option>
              <option value="other">Other Automotive Partner</option>
            </select>
            <div class="form-help">Select the automotive business model of this referral partner.</div>
          </div>

          <!-- Business Name -->
          <div class="form-group">
            <label class="form-label" for="pin-business-name">Business Name *</label>
            <input type="text" name="business_name" id="pin-business-name" value="" placeholder="e.g. Apex Auto Wash & Detailing" required class="form-control">
          </div>

          <!-- County Hierarchy -->
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">
            <div>
              <label class="form-label" for="pin-county">County *</label>
              <select name="county" id="pin-county" required class="form-control">
                <option value="">-- Select County --</option>
              </select>
            </div>
            <div>
              <label class="form-label" for="pin-sub-county">Sub-County *</label>
              <select name="sub_county" id="pin-sub-county" required class="form-control">
                <option value="">-- Select County first --</option>
              </select>
            </div>
          </div>

          <div class="form-group">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-2">
              <div>
                <label class="form-label" for="pin-ward-select">Area / Hub Preset</label>
                <select id="pin-ward-select" class="form-control text-xs">
                  <option value="">-- Select Sub-County first --</option>
                </select>
              </div>
              <div>
                <label class="form-label" for="pin-ward">Specific Landmark / Address *</label>
                <input type="text" name="area_ward" id="pin-ward" value="" placeholder="e.g. Near Mega City / Nairobi Road Row" required class="form-control">
              </div>
            </div>
            <div class="form-help">Select a common hub from the preset or type the exact physical spot to help technicians find the garage or car wash.</div>
          </div>

          <!-- Contact Person & Phone -->
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">
            <div>
              <label class="form-label" for="pin-contact-person">Contact Person (Manager / Owner)</label>
              <input type="text" name="contact_person" id="pin-contact-person" value="" placeholder="e.g. David Karanja" class="form-control">
            </div>
            <div>
              <label class="form-label" for="pin-phone">Referrer M-Pesa Number *</label>
              <input type="tel" name="phone" id="pin-phone" value="" placeholder="e.g. 0722 123 456" required class="form-control">
              <div class="form-help">Commission is paid to this M-Pesa number. Searchable during payouts.</div>
            </div>
          </div>

          <!-- Agreed Referral Commission -->
          <div class="bg-slate-50 border border-slate-200 rounded p-4 mb-4">
            <div class="flex items-center justify-between mb-2">
              <label class="form-label mb-0" for="pin-commission">Referrer Commission Rate (KES)</label>
              <span class="text-xs text-slate-500">KES 200 per referral of KES 3,000+</span>
            </div>
            <div class="flex items-center gap-2">
              <span class="font-bold text-sm text-slate-500">KES</span>
              <input type="number" name="commission_agreed" id="pin-commission" value="200" step="50" min="0" readonly class="form-control font-semibold text-slate-900 bg-slate-100 w-28">
              <span class="text-[11px] text-emerald-800 font-semibold">Marketer earns 10% on any service from this referrer or area</span>
            </div>
          </div>

          <!-- Poster Placement Verification -->
          <div class="bg-slate-50 border border-slate-200 rounded p-4 mb-4 flex items-center justify-between">
            <div>
              <div class="font-semibold text-sm text-slate-900">Marketing Poster / Banner Pasted?</div>
              <div class="text-xs text-slate-500">Check if promotional material was left on-site</div>
            </div>
            <div class="flex items-center gap-3">
              <label class="flex items-center gap-1.5 cursor-pointer text-xs font-semibold text-slate-700">
                <input type="checkbox" name="poster_issued" id="pin-poster-issued" value="1" checked class="rounded border-slate-300 text-sky-600 focus:ring-0">
                <span>Yes</span>
              </label>
              <input type="number" name="poster_count" id="pin-poster-count" value="2" min="1" max="10" class="form-control w-16 text-center text-xs py-1">
            </div>
          </div>

          <!-- Photo Upload (Storefront / Poster) -->
          <div class="form-group">
            <label class="form-label">Photo of Storefront / Poster Placement</label>
            <div class="flex items-center gap-3">
              <label class="btn btn-secondary btn-md cursor-pointer">
                <svg class="w-4 h-4 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path><circle cx="12" cy="13" r="4"></circle></svg>
                <span>Upload Storefront Photo</span>
                <input type="file" name="photo" id="pin-photo" accept="image/*" capture="camera" class="hidden">
              </label>
              <img id="photo-preview-img" src="" alt="Thumbnail" class="hidden w-12 h-12 object-cover rounded border border-slate-300">
            </div>
            <div class="form-help">Take a clear picture of the car wash or garage storefront for operational verification.</div>
          </div>

          <!-- Notes -->
          <div class="form-group">
            <label class="form-label" for="pin-notes">Marketer Field Observations</label>
            <textarea name="notes" id="pin-notes" rows="2" class="form-control" placeholder="e.g. Spoke with manager David. Highly receptive. Wash bay sees approx 35 personal cars per day.">Spoke with manager David. Highly receptive. Wash bay sees approx 35 personal cars per day.</textarea>
          </div>

          <!-- Submission Feedback -->
          <div id="pin-form-message" class="hidden"></div>

          <!-- Submit Button (48px Height) -->
          <button type="submit" id="btn-submit-pin" class="btn btn-primary btn-block btn-lg mt-4">
            <svg class="w-4 h-4 stroke-white stroke-2 fill-none" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7z"></path><circle cx="12" cy="9" r="2.5"></circle></svg>
            <span>Save & Pin Location</span>
          </button>
        </form>
      </div>
    </section>


    <!-- ========================================================
         VIEW 3: BOOK VEHICLE LASER TAGGING / RECORD SALE
         ======================================================== -->
    <section id="view-sales" class="view-section hidden">
      <button type="button" id="workspace-sales-link" onclick="Workspace.open('sales')" class="btn btn-secondary btn-sm mb-3 hidden">
        Open Quotes &amp; Sales Orders
      </button>
      <div class="card p-6">
        <div class="pb-4 mb-4 border-b border-slate-200">
          <h2 class="font-bold text-base text-slate-900">Book Vehicle Laser Tagging</h2>
          <p class="text-xs text-slate-500 mt-0.5">Record client vehicle details, select parts to engrave, and process payment</p>
        </div>

        <form id="sales-booking-form">
          <!-- Referring Partner / Referrer Selection -->
          <div class="bg-slate-50 border border-slate-200 rounded p-4 mb-4">
            <label class="form-label" for="sale-referrer-select">Registered Referrer (Optional)</label>
            <select name="referrer_id" id="sale-referrer-select" onchange="App.onBookingReferrerSelect()" class="form-control text-xs mb-2.5">
              <option value="">-- Select Recorded Referrer (or pick Partner / type M-Pesa below) --</option>
            </select>

            <label class="form-label" for="sale-referral-partner">Referring Area / Partner Location</label>
            <select name="referral_partner_id" id="sale-referral-partner" onchange="App.onBookingPartnerSelect()" class="form-control text-xs">
              <option value="">-- Direct Client (No Referral Partner) --</option>
            </select>
            <div class="form-help">Select the car wash, garage, or area that brought this client. Referrer earns KES 200 on KES 3,000+; the marketer who recorded the referrer/area earns 10% on any service.</div>
            <div class="mt-3">
              <label class="form-label" for="sale-referrer-mpesa">Referrer M-Pesa Number</label>
              <input type="tel" name="referrer_mpesa" id="sale-referrer-mpesa" placeholder="e.g. 0712 345 678 (leave blank if direct client)" class="form-control text-xs font-mono">
              <div class="form-help">Used to search &amp; pay referrer commission via M-Pesa. Auto-filled when selecting a referrer/partner.</div>
            </div>
            <div id="sale-commission-preview" class="mt-2.5 p-2 rounded bg-indigo-50 border border-indigo-200 text-[11px] text-indigo-900">
              <strong>Commission Rule:</strong> Referrer gets <strong>KES 200</strong> on services &ge; KES 3,000 &bull; Marketer gets <strong>10%</strong> on any service from their recorded referrer or added area.
            </div>
          </div>

          <!-- Vehicle Registration Number -->
          <div class="form-group">
            <label class="form-label" for="sale-vehicle-reg">Vehicle Registration Number *</label>
            <input type="text" name="vehicle_reg" id="sale-vehicle-reg" value="" placeholder="e.g. KDM 458Y" required class="form-control uppercase font-mono font-bold text-base tracking-wider text-slate-900">
            <div class="form-help">Enter the exact registration number to be laser engraved on all car parts.</div>
          </div>

          <!-- Make, Model & Color -->
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">
            <div>
              <label class="form-label">Make &amp; Model (Optional)</label>
              <input type="text" name="vehicle_make_model" value="" placeholder="e.g. Toyota Prado TXL (optional)" class="form-control">
            </div>
            <div>
              <label class="form-label">Vehicle Color</label>
              <input type="text" name="vehicle_color" value="" placeholder="e.g. Pearl White" class="form-control">
            </div>
          </div>

          <!-- Customer Name & Phone -->
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">
            <div>
              <label class="form-label">Client Name *</label>
              <input type="text" name="customer_name" value="" placeholder="e.g. Brian Kiprop" required class="form-control">
            </div>
            <div>
              <label class="form-label">Client Phone Number *</label>
              <input type="tel" name="customer_phone" value="" placeholder="e.g. 0720 555 888" required class="form-control">
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">Client Email (For digital receipt & warranty)</label>
            <input type="email" name="customer_email" value="" placeholder="e.g. client@gmail.com" class="form-control">
          </div>

          <!-- Parts To Laser Tag Checklist -->
          <div class="form-group">
            <div class="flex items-center justify-between mb-2">
              <label class="form-label mb-0">Select Car Parts To Laser Tag *</label>
              <span class="text-xs text-slate-500 font-medium">Multi-select applicable parts</span>
            </div>
            <div id="parts-checklist-container" class="space-y-2 max-h-56 overflow-y-auto pr-1">
              <!-- Rendered via JS -->
            </div>
          </div>

          <!-- Appointment Date & Time -->
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">
            <div>
              <label class="form-label">Appointment Date</label>
              <input type="date" name="appointment_date" value="<?php echo date('Y-m-d'); ?>" class="form-control">
            </div>
            <div>
              <label class="form-label">Appointment Time</label>
              <input type="time" name="appointment_time" value="<?php echo date('H:i'); ?>" class="form-control">
            </div>
          </div>

          <!-- Pricing & Official M-Pesa Pochi La Biashara Details -->
          <div class="bg-slate-50 border border-slate-200 rounded p-4 mb-4">
            <div class="flex items-center justify-between pb-3 border-b border-slate-200 mb-3">
              <span class="font-bold text-sm text-slate-700">Calculated Total:</span>
              <span id="sale-total-display" class="font-mono text-base font-bold text-slate-900">KES 0</span>
              <input type="hidden" name="total_amount" id="sale-total-amount" value="0">
            </div>

            <div class="mb-3">
              <label class="text-xs text-slate-600 block mb-1">Discount (KES)</label>
              <input type="number" name="discount_amount" id="sale-discount" value="0" min="0" class="form-control text-xs font-mono">
            </div>

            <!-- Official M-Pesa Pochi La Biashara Payment Banner (Always Visible) -->
            <div class="bg-emerald-50 border border-emerald-300 rounded-lg p-3 mb-3 text-xs text-emerald-950">
              <div class="flex items-center justify-between gap-2 mb-1">
                <span class="font-extrabold uppercase tracking-wide text-emerald-900">Official Payment Details &mdash; M-PESA ONLY</span>
                <span class="text-[10px] font-bold bg-emerald-700 text-white px-2 py-0.5 rounded uppercase">Pochi La Biashara</span>
              </div>
              <div class="bg-white border border-emerald-200 rounded p-2.5 my-2 flex items-center justify-between gap-2">
                <div>
                  <div class="text-[10px] uppercase text-slate-500 font-semibold">M-PESA POCHI LA BIASHARA NUMBER</div>
                  <div class="font-mono font-black text-base text-emerald-800 tracking-wider">0112831700</div>
                  <div class="text-xs font-bold text-slate-900 mt-0.5">Name: LEOIVARD ONGULE</div>
                </div>
                <button type="button" onclick="App.copyPochiNumber(this)" class="btn btn-secondary btn-sm text-[11px] shrink-0">Copy Number</button>
              </div>
              <div class="text-[11px] text-emerald-900 leading-snug">
                <strong>Cash Payment Rule:</strong> Payment method is <strong>M-Pesa ONLY</strong>. If a client pays in cash, deposit the cash into M-Pesa and send it to <strong>M-PESA POCHI LA BIASHARA: 0112831700 (LEOIVARD ONGULE)</strong>, then paste the full M-Pesa confirmation message to register the payment.
              </div>
            </div>

            <!-- Optional Pay Now Toggle (Booking does NOT require payment) -->
            <label class="flex items-center gap-2.5 p-2.5 rounded border border-slate-300 bg-white cursor-pointer mb-2">
              <input type="checkbox" id="sale-pay-now-toggle" onchange="App.toggleBookNowPayment()" class="w-4 h-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500 cursor-pointer">
              <div class="text-xs">
                <div class="font-bold text-slate-900">Register M-Pesa Payment Now (Optional)</div>
                <div class="text-[11px] text-slate-500">Leave unchecked to book now and register M-Pesa payment later.</div>
              </div>
            </label>

            <input type="hidden" name="payment_method" id="sale-payment-method" value="mpesa">

            <!-- Collapsible Payment Registration Fields (Hidden by default so booking doesn't require payment) -->
            <div id="sale-payment-fields-wrapper" class="hidden mt-3 pt-3 border-t border-slate-200 space-y-3">
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label class="text-xs font-semibold text-slate-700 block mb-1">Payee Name *</label>
                  <input type="text" name="payee_name" id="sale-payee-name" placeholder="Name of person who paid via M-Pesa" class="form-control text-xs">
                </div>
                <div>
                  <label class="text-xs font-semibold text-slate-700 block mb-1">Payee M-Pesa Number *</label>
                  <input type="tel" name="payee_phone" id="sale-payee-phone" placeholder="e.g. 0712 345 678" class="form-control text-xs font-mono">
                </div>
              </div>

              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label class="text-xs font-semibold text-slate-700 block mb-1">Amount Paid (KES) *</label>
                  <input type="number" name="paid_amount" id="sale-paid-amount" value="0" min="0" class="form-control text-xs font-mono font-bold">
                </div>
                <div>
                  <label class="text-xs font-semibold text-slate-700 block mb-1">Payment Method</label>
                  <input type="text" readonly value="M-Pesa ONLY (Pochi: 0112831700)" class="form-control text-xs font-semibold bg-emerald-50 text-emerald-900 border-emerald-200">
                </div>
              </div>

              <div id="mpesa-message-box">
                <label class="form-label" for="sale-mpesa-message">Full M-Pesa Confirmation Message *</label>
                <textarea name="mpesa_confirmation_message" id="sale-mpesa-message" rows="4" class="form-control text-xs font-mono" placeholder="Paste the full M-Pesa received SMS showing sender, e.g. UB48KLM92Q Confirmed. You have received Ksh3,000.00 from BRIAN KIPROP 0712345678 on 28/11/26 at 3:45 PM. New M-PESA business balance is ..."></textarea>
                <div class="form-help">Payment is only fully registered after a manager verifies this message and approves it. The receipt is ready after approval.</div>
                <div id="mpesa-analysis-preview"></div>
              </div>
            </div>
          </div>

          <div id="sale-form-message" class="hidden"></div>

          <!-- Submit Button (48px Height) -->
          <button type="submit" id="btn-submit-sale" class="btn btn-success btn-block btn-lg mt-4">
            <svg class="w-4 h-4 stroke-white stroke-2 fill-none" viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"></polyline></svg>
            <span id="btn-submit-sale-label">Book Vehicle Order</span>
          </button>
        </form>
      </div>

      <!-- Booked Quotations & Sales Orders Section -->
      <div class="card p-4 mt-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-3 mb-3 border-b border-slate-200">
          <div>
            <h3 class="font-bold text-sm text-slate-900">Quotations &amp; Locked Sales Orders</h3>
            <p class="text-[11px] text-slate-500">Download/edit Quotations (add, edit, or remove services) before payment or job completion. Once paid or marked done by installer, it becomes a Locked Sales Order.</p>
          </div>
          <div class="flex items-center gap-2">
            <input type="text" id="booked-orders-search" placeholder="Search reg, client, ref..." class="form-control text-xs w-44">
            <button type="button" onclick="App.loadBookedOrders()" class="btn btn-secondary btn-sm shrink-0">Refresh</button>
          </div>
        </div>
        <div id="booked-orders-list" class="space-y-2.5">
          <div class="text-center py-6 text-slate-400 text-xs">Loading booked quotations &amp; orders...</div>
        </div>
      </div>
    </section>


    <!-- ========================================================
         VIEW 3B: INSTALLER JOBS QUEUE (Field Technical Tagging)
         ======================================================== -->
    <section id="view-jobs" class="view-section hidden">
      <button type="button" class="btn btn-primary mb-3" onclick="Workspace.open('projects')">Open installation projects</button>
      <div class="card p-4 mb-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
          <h2 class="font-bold text-base text-slate-900">Vehicle Tagging Work Queue</h2>
          <p class="text-xs text-slate-500">Scheduled installations, technical tagging & receipt handover</p>
        </div>
        <div class="flex items-center gap-2">
          <select id="jobs-status-filter" onchange="App.loadJobsQueue()" class="form-control text-xs w-36">
            <option value="all" selected>All Jobs</option>
            <option value="booked">Booked</option>
            <option value="pending">Pending / Queued</option>
            <option value="in_progress">In Progress</option>
            <option value="completed">Completed</option>
          </select>
          <button type="button" onclick="App.loadJobsQueue()" class="btn btn-secondary btn-sm">Refresh</button>
        </div>
      </div>

      <!-- Quick Search by Reg Number -->
      <div class="card p-3 mb-4">
        <input type="text" id="jobs-search-input" placeholder="Search by Vehicle Reg (e.g. KDM 458Y) or Client Phone..." class="form-control text-xs uppercase font-mono">
      </div>

      <!-- Jobs List Container -->
      <div id="installer-jobs-container" class="space-y-3">
        <div class="text-center py-8 text-slate-400 text-xs">Loading vehicle installation jobs...</div>
      </div>
    </section>


    <!-- ========================================================
         VIEW 4: THERMAL MINI-RECEIPT (58mm / 80mm ESC/POS)
         ======================================================== -->
    <section id="view-receipt" class="view-section hidden">
      <div class="no-print card p-4 mb-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
          <div class="flex items-center gap-2 flex-wrap">
            <h2 id="receipt-view-title" class="font-bold text-sm text-slate-900">Thermal Quotation / Sales Order</h2>
            <span id="receipt-view-doc-badge" class="hidden text-[10px] font-bold uppercase px-2 py-0.5 rounded border"></span>
          </div>
          <p class="text-xs text-slate-500 mt-0.5">Same 58mm / 80mm thermal receipt size for Quotations and Locked Sales Orders</p>
        </div>
        <div class="flex flex-wrap gap-2">
          <button type="button" id="btn-download-receipt" onclick="App.downloadThermalReceipt()" class="btn btn-success btn-sm">
            <svg class="w-4 h-4 stroke-white stroke-2 fill-none" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
            <span id="btn-download-receipt-label">Download Slip</span>
          </button>
          <button type="button" id="btn-print-receipt" class="btn btn-primary btn-sm">
            <svg class="w-4 h-4 stroke-white stroke-2 fill-none" viewBox="0 0 24 24"><polyline points="6 9 6 2 18 2 18 9"></polyline><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect></svg>
            <span id="btn-print-receipt-label">Print</span>
          </button>
          <button type="button" id="btn-receipt-send" class="hidden btn btn-success btn-sm">Send via WhatsApp</button>
          <button type="button" id="btn-receipt-edit-quotation" class="hidden btn btn-secondary btn-sm">
            Edit Quotation
          </button>
          <button type="button" id="btn-receipt-register-payment" class="hidden btn btn-secondary btn-sm">
            Register M-Pesa Payment
          </button>
          <button type="button" id="btn-receipt-reset-quotation" class="hidden btn btn-secondary btn-sm text-indigo-700 border-indigo-200">
            Set Back to Quotation
          </button>
          <button type="button" id="btn-receipt-cancel-payment" class="hidden btn btn-secondary btn-sm text-amber-800 border-amber-300">
            Cancel Payment
          </button>
          <button type="button" id="btn-receipt-cancel-order" class="hidden btn btn-secondary btn-sm text-rose-700 border-rose-200">
            Cancel Invoice
          </button>
          <button type="button" id="btn-receipt-new-booking" onclick="App.switchView('sales')" class="btn btn-secondary btn-sm">
            + New Booking
          </button>
        </div>
      </div>

      <div id="thermal-receipt-box">
        <div class="card p-8 text-center text-slate-400 text-sm">
          No active Quotation or Sales Order selected. Book a vehicle or open any record from Quotations &amp; Sales Orders.
        </div>
      </div>
    </section>


    <!-- ========================================================
         VIEW: AREAS, REFERRERS & COMMISSIONS DIRECTORY (app_referrals)
         Note: Referrers do NOT log into the app; staff register them here
         ======================================================== -->
    <section id="view-referrals" class="view-section hidden">
      <!-- Overview Header -->
      <div class="card p-4 mb-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-indigo-200 bg-indigo-50/40">
        <div>
          <div class="flex items-center gap-2">
            <h2 class="font-bold text-base text-slate-900">Areas &amp; Referrers Directory</h2>
            <span class="text-[10px] bg-indigo-700 text-white px-2 py-0.5 rounded font-bold uppercase">Staff Only</span>
          </div>
          <p class="text-xs text-slate-600 mt-0.5">Referrers do not log into the app. Register areas &amp; referrers here: Referrer gets <strong>KES 200</strong> (&ge; KES 3,000) &bull; Marketer gets <strong>10%</strong> on any service.</p>
        </div>
        <button type="button" id="btn-refer-vehicle-now" onclick="App.openNewReferralForm()" class="btn btn-primary btn-sm shrink-0">
          <svg class="w-4 h-4 stroke-white stroke-2 fill-none" viewBox="0 0 24 24"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
          <span>Book Referred Vehicle</span>
        </button>
      </div>

      <!-- Areas & Referrers Metric Boxes -->
      <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 mb-4">
        <div class="bg-white border border-slate-200 rounded p-4 text-center">
          <div class="text-[11px] font-semibold text-slate-500 uppercase">Areas Recorded</div>
          <div id="ref-metric-areas" class="text-2xl font-bold text-slate-900 font-mono mt-1">0</div>
        </div>
        <div class="bg-white border border-slate-200 rounded p-4 text-center">
          <div class="text-[11px] font-semibold text-slate-500 uppercase">Referrers Recorded</div>
          <div id="ref-metric-referrers" class="text-2xl font-bold text-indigo-700 font-mono mt-1">0</div>
        </div>
        <div class="bg-white border border-slate-200 rounded p-4 text-center">
          <div class="text-[11px] font-semibold text-slate-500 uppercase">Referrer Comm. (200)</div>
          <div id="ref-metric-earned" class="text-base font-bold text-emerald-700 font-mono mt-2">KES 0</div>
        </div>
        <div class="bg-white border border-slate-200 rounded p-4 text-center">
          <div class="text-[11px] font-semibold text-slate-500 uppercase">Marketer Comm. (10%)</div>
          <div id="ref-metric-mkt-earned" class="text-base font-bold text-sky-700 font-mono mt-2">KES 0</div>
        </div>
      </div>

      <!-- Register New Area & Referrer Form -->
      <div class="card p-4 mb-4">
        <div class="pb-3 mb-3 border-b border-slate-200">
          <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Register New Area &amp; Referrer</h3>
          <p class="text-[11px] text-slate-500">Any future service brought by this referrer or area automatically earns you 10% marketer commission</p>
        </div>

        <form id="register-referrer-form" onsubmit="App.submitRegisterReferrer(event)" class="space-y-3">
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">County *</label>
              <select id="ref-reg-county" required onchange="App.populateRefSubCounties(this.value)" class="form-control text-xs">
                <option value="">-- Select County --</option>
              </select>
            </div>
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Sub-County</label>
              <select id="ref-reg-subcounty" class="form-control text-xs">
                <option value="">-- Select County first --</option>
              </select>
            </div>
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Area / Hub Name *</label>
              <input type="text" id="ref-reg-area" required placeholder="e.g. Kondele Auto Hub" class="form-control text-xs">
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Referrer Full Name *</label>
              <input type="text" id="ref-reg-name" required placeholder="e.g. David Karanja" class="form-control text-xs">
            </div>
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Referrer M-Pesa Number *</label>
              <input type="tel" id="ref-reg-mpesa" required placeholder="e.g. 0722 556 677" class="form-control text-xs font-mono">
            </div>
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Car Wash / Garage (Optional)</label>
              <input type="text" id="ref-reg-biz" placeholder="e.g. Mega City Car Wash" class="form-control text-xs">
            </div>
          </div>

          <button type="submit" id="btn-submit-referrer" class="btn btn-primary btn-sm">
            + Register Area &amp; Referrer
          </button>
        </form>
      </div>

      <!-- Recorded Areas & Referrers Directory Table -->
      <div class="card p-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-3 mb-3 border-b border-slate-200">
          <div>
            <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Recorded Areas &amp; Referrers</h3>
            <p class="text-[11px] text-slate-500">Search by referrer M-Pesa number, name, or area</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <label class="inline-flex items-center gap-1.5 text-[11px] text-slate-600 cursor-pointer">
              <input type="checkbox" id="ref-show-cancelled" onchange="App.loadReferralsPortal()" class="rounded border-slate-300 text-rose-600 focus:ring-0">
              <span>Show Cancelled</span>
            </label>
            <input type="text" id="referrers-dir-search" placeholder="Search M-Pesa, name, area..." class="form-control text-xs w-44">
            <button type="button" onclick="App.loadReferralsPortal()" class="text-xs text-sky-700 font-semibold hover:underline shrink-0">Refresh</button>
          </div>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full text-left text-xs border-collapse">
            <thead>
              <tr class="border-b border-slate-200 text-slate-500 uppercase text-[10px] bg-slate-50">
                <th class="p-2">Referrer &amp; M-Pesa</th>
                <th class="p-2">Area / County</th>
                <th class="p-2">Recorded By</th>
                <th class="p-2 text-center">Refs</th>
                <th class="p-2 text-right">Ref / Mkt Comm.</th>
                <th class="p-2 text-right">Action</th>
              </tr>
            </thead>
            <tbody id="referrals-table-body">
              <tr><td colspan="5" class="p-4 text-center text-slate-400">Loading recorded areas &amp; referrers...</td></tr>
            </tbody>
          </table>
        </div>
      </div>
    </section>


    <!-- ========================================================
         VIEW 5: MANAGER PERFORMANCE DASHBOARD & TIMELINE
         ======================================================== -->
    <section id="view-manager" class="view-section hidden">
      <div class="card p-4 mb-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
          <h2 class="font-bold text-base text-slate-900">Operations Live Dashboard</h2>
          <p class="text-xs text-slate-500">Performance tracking across marketers and partner networks</p>
        </div>
        <div class="flex items-center gap-2">
          <span class="text-xs font-semibold text-slate-600">Period:</span>
          <select id="mgr-period-filter" onchange="App.loadDashboardData()" class="form-control text-xs w-36">
            <option value="all">All Time</option>
            <option value="today">Today</option>
            <option value="week">Past 7 Days</option>
            <option value="month">This Month</option>
          </select>
        </div>
      </div>

      <!-- Financial Records Edit Lock Banner (Admin unlocks financial records for editing) -->
      <div class="fin-lock-banner card p-3 mb-4 flex flex-col sm:flex-row sm:items-center justify-between gap-2 border border-slate-300 bg-slate-50">
        <div class="flex items-center gap-2.5 text-xs">
          <span class="fin-lock-icon w-7 h-7 rounded bg-slate-200 text-slate-700 flex items-center justify-center shrink-0">
            <svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
          </span>
          <div>
            <div class="fin-lock-title font-bold text-slate-900">Financial Records: LOCKED</div>
            <div class="fin-lock-desc text-[11px] text-slate-500">Payments, discounts &amp; expenses cannot be edited until App Admin unlocks financial records.</div>
          </div>
        </div>
        <div class="fin-lock-admin-actions hidden shrink-0">
          <button type="button" onclick="App.toggleFinancialLock()" class="fin-lock-toggle-btn btn btn-primary btn-sm text-[11px]">Unlock Financial Records</button>
        </div>
      </div>

      <!-- Payment Approvals Queue (Manager / Admin) -->
      <div id="payment-approvals-card" class="card p-4 mb-4 border border-amber-300 bg-amber-50/30" style="display:none">
        <div class="flex items-center justify-between pb-3 mb-3 border-b border-amber-200">
          <div>
            <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">M-Pesa Payment Approvals <span id="pending-approvals-count" class="ml-1 text-[10px] bg-amber-600 text-white px-1.5 py-0.5 rounded">0</span></h3>
            <p class="text-[11px] text-slate-500">Check each pasted confirmation message. Approve only authentic payments &mdash; the receipt unlocks after approval.</p>
          </div>
          <button type="button" onclick="App.loadPendingApprovals()" class="text-xs text-sky-700 font-semibold hover:underline">Refresh</button>
        </div>
        <div id="payment-approvals-container" class="space-y-3"></div>
      </div>

      <!-- Commission Payout Search by M-Pesa (Manager / Admin) -->
      <div id="commission-search-card" class="card p-4 mb-4" style="display:none">
        <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900 mb-1">Commission Payout Search</h3>
        <p class="text-[11px] text-slate-500 mb-2">Search a referrer's M-Pesa number to see their bookings, which marketer keyed in the referrer and which keyed in each client.</p>
        <div class="flex gap-2 mb-3">
          <input type="tel" id="commission-search-input" placeholder="e.g. 0722556677" class="form-control text-xs font-mono">
          <button type="button" onclick="App.searchCommission()" class="btn btn-primary btn-sm shrink-0">Search</button>
        </div>
        <div id="commission-search-results"></div>
      </div>

      <!-- 6 Operational Metric Boxes (Includes Areas Recorded & Referrers Recorded) -->
      <div class="grid grid-cols-2 sm:grid-cols-3 gap-3 mb-4">
        <div class="bg-white border border-slate-200 rounded p-4 text-center">
          <div class="text-xs font-medium text-slate-500 uppercase">Areas Recorded</div>
          <div id="metric-total-areas" class="text-2xl font-bold text-indigo-700 font-mono mt-1">0</div>
          <div class="text-[10px] text-slate-400 mt-0.5"><span id="metric-total-pins">0</span> pinned locations</div>
        </div>
        <div class="bg-white border border-slate-200 rounded p-4 text-center">
          <div class="text-xs font-medium text-slate-500 uppercase">Referrers Recorded</div>
          <div id="metric-total-referrers" class="text-2xl font-bold text-violet-700 font-mono mt-1">0</div>
          <div class="text-[10px] text-slate-400 mt-0.5">M-Pesa commission directory</div>
        </div>
        <div class="bg-white border border-slate-200 rounded p-4 text-center">
          <div class="text-xs font-medium text-slate-500 uppercase">Total Bookings</div>
          <div id="metric-total-bookings" class="text-2xl font-bold text-sky-700 font-mono mt-1">0</div>
        </div>
        <div class="bg-white border border-slate-200 rounded p-4 text-center">
          <div class="text-xs font-medium text-slate-500 uppercase">Tagged Cars</div>
          <div id="metric-completed-vehicles" class="text-2xl font-bold text-emerald-700 font-mono mt-1">0</div>
        </div>
        <div class="bg-white border border-slate-200 rounded p-4 text-center col-span-2 sm:col-span-2">
          <div class="text-xs font-medium text-slate-500 uppercase">Approved Collected Revenue</div>
          <div id="metric-revenue" class="text-xl font-bold text-slate-900 font-mono mt-1">KES 0</div>
        </div>
      </div>

      <!-- Dual Commissions Card: Referrers (KES 200 on >=3k) & Marketers (10%) -->
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">
        <div class="card p-4 bg-slate-50">
          <div class="text-xs font-semibold text-slate-500 uppercase">Referrer Commissions</div>
          <div id="metric-commissions" class="text-lg font-bold text-slate-900 font-mono mt-0.5">KES 0</div>
          <div class="text-[11px] text-slate-500 mt-0.5">KES 200 per referral of KES 3,000 and above</div>
        </div>
        <div class="card p-4 bg-sky-50/50 border-sky-200">
          <div class="text-xs font-semibold text-sky-800 uppercase">Marketer 10% Commissions</div>
          <div id="metric-marketer-commissions" class="text-lg font-bold text-sky-900 font-mono mt-0.5">KES 0</div>
          <div class="text-[11px] text-sky-700 mt-0.5">10% on any service from a referrer or area they added</div>
        </div>
      </div>

      <!-- Timeline & Route Trail Filter -->
      <div class="card p-4 mb-4">
        <h3 class="font-bold text-xs uppercase tracking-wide text-slate-700 mb-2">Marketer Movement Route & Timeline</h3>
        <p class="text-xs text-slate-500 mb-3">Inspect chronological breadcrumb trail and stops visited by a marketer on any day.</p>
        <div class="flex flex-col sm:flex-row gap-2 mb-3">
          <select id="mgr-timeline-marketer" class="form-control text-xs sm:flex-1">
            <option value="1">Leoivard Ongule (Super Admin)</option>
            <option value="0">All Field Marketers</option>
          </select>
          <input type="date" id="mgr-timeline-date" value="<?php echo date('Y-m-d'); ?>" class="form-control text-xs sm:w-44">
        </div>
        <button type="button" onclick="App.loadMarketerTimelineTrail()" class="btn btn-secondary btn-block btn-md">
          <svg class="w-4 h-4 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><polygon points="1 6 1 22 8 18 16 22 23 18 23 2 16 6 8 2 1 6"></polygon><line x1="8" y1="2" x2="8" y2="18"></line><line x1="16" y1="6" x2="16" y2="22"></line></svg>
          <span>Plot Route Trail on Map</span>
        </button>
      </div>

      <!-- Marketer Performance Leaderboard -->
      <div class="card p-4 mb-4">
        <div class="pb-3 mb-3 border-b border-slate-200">
          <h3 class="font-bold text-xs uppercase tracking-wide text-slate-700">Marketer Performance Leaderboard</h3>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full text-left text-xs border-collapse">
            <thead>
              <tr class="border-b border-slate-200 text-slate-500 uppercase text-[11px] bg-slate-50">
                <th class="p-2.5">Rank</th>
                <th class="p-2.5">Marketer</th>
                <th class="p-2.5 text-center">Areas</th>
                <th class="p-2.5 text-center">Referrers</th>
                <th class="p-2.5 text-center">Bookings</th>
                <th class="p-2.5 text-right">Revenue</th>
                <th class="p-2.5 text-right">10% Comm.</th>
              </tr>
            </thead>
            <tbody id="marketer-leaderboard-body">
              <!-- Rendered via JS -->
            </tbody>
          </table>
        </div>
      </div>

      <!-- Top Referring Partners -->
      <div class="card p-4 mb-4">
        <div class="pb-3 mb-3 border-b border-slate-200">
          <h3 class="font-bold text-xs uppercase tracking-wide text-slate-700">Top Referring Partner Locations</h3>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full text-left text-xs border-collapse">
            <thead>
              <tr class="border-b border-slate-200 text-slate-500 uppercase text-[11px] bg-slate-50">
                <th class="p-2.5">Partner</th>
                <th class="p-2.5">Category</th>
                <th class="p-2.5">County</th>
                <th class="p-2.5 text-center">Leads</th>
                <th class="p-2.5 text-center">Tagged</th>
                <th class="p-2.5 text-right">Commission</th>
              </tr>
            </thead>
            <tbody id="top-partners-table-body">
              <!-- Rendered via JS -->
            </tbody>
          </table>
        </div>
      </div>

      <!-- 1-Click CSV Exports -->
      <div class="card p-4 flex flex-col sm:flex-row items-center justify-between gap-3">
        <div>
          <div class="font-bold text-xs text-slate-900">Export Standard Reports</div>
          <div class="text-xs text-slate-500">Download formatted CSV files for accounting & operations</div>
        </div>
        <div class="flex gap-2">
          <a href="api/reports.php?action=export_csv&type=marketing" class="btn btn-secondary btn-sm">
            <svg class="w-4 h-4 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
            <span>Marketing CSV</span>
          </a>
          <a href="api/reports.php?action=export_csv&type=sales" class="btn btn-secondary btn-sm">
            <svg class="w-4 h-4 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
            <span>Sales CSV</span>
          </a>
        </div>
      </div>

      <!-- Audit Trail: Recent Edit & Change Logs (Manager / Admin) -->
      <div id="dashboard-change-logs-card" class="card p-4 mt-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-3 mb-3 border-b border-slate-200">
          <div>
            <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Audit &amp; Change Logs (Locations, Clients &amp; Payments)</h3>
            <p class="text-[11px] text-slate-500">Full history of every edit made to pinned locations, booked clients, and M-Pesa payments</p>
          </div>
          <div class="flex items-center gap-2">
            <select id="dash-logs-filter" onchange="App.loadDashboardChangeLogs()" class="form-control text-xs w-40">
              <option value="all">All Edits</option>
              <option value="location">Locations</option>
              <option value="booking">Booked Clients</option>
              <option value="payment">Payments</option>
              <option value="expense">Expenses</option>
              <option value="referrer">Referrers</option>
              <option value="financial_lock">Financial Locks</option>
              <option value="user">User Access &amp; Roles</option>
            </select>
            <button type="button" onclick="App.loadDashboardChangeLogs()" class="btn btn-secondary btn-sm shrink-0">Refresh</button>
          </div>
        </div>
        <div id="dashboard-change-logs-body" class="space-y-2 max-h-80 overflow-y-auto pr-1">
          <div class="text-center py-4 text-slate-400 text-xs">Loading change logs...</div>
        </div>
      </div>

      <!-- App Administration & Mail Settings (Exclusive to App Admin Leoivard Ongule) -->
      <div id="admin-settings-card" class="card p-4 mt-4 border border-slate-300">
        <div class="pb-3 mb-3 border-b border-slate-200 flex items-center justify-between">
          <div>
            <div class="flex items-center gap-2">
              <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">App Administration & Mail Settings</h3>
              <span class="text-[10px] bg-slate-800 text-white px-1.5 py-0.5 rounded font-bold uppercase">App Admin Only</span>
            </div>
            <p class="text-[11px] text-slate-500 mt-0.5">System controls, public mail server, and staff management (Leoivard Ongule)</p>
          </div>
          <button type="button" onclick="App.loadAdminSettings()" class="text-xs text-sky-700 font-semibold hover:underline">Refresh</button>
        </div>

        <!-- 1. Mail Server Settings -->
        <div class="bg-slate-50 border border-slate-200 rounded p-3 mb-3 text-xs">
          <div class="font-bold text-slate-900 mb-1 flex items-center justify-between">
            <span>Public Mail Server (Default PHP mail())</span>
            <span class="text-emerald-700 font-semibold">Active</span>
          </div>
          <div class="text-slate-600 space-y-1 mb-2">
            <div>Alert Recipient: <strong class="text-slate-900 font-mono">leoivardomondi@flowcode.co.ke</strong></div>
            <div>Triggers: Automated notifications on newly pinned partner visits and completed vehicle bookings.</div>
          </div>
          <button type="button" onclick="App.sendTestEmail()" id="btn-test-mail" class="btn btn-secondary btn-sm">
            <svg class="w-3.5 h-3.5 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
            <span>Send Test Email Ping to Leoivard</span>
          </button>
        </div>

        <!-- 2. SQLite Database File Controls & Live Health -->
        <div class="bg-slate-50 border border-slate-200 rounded p-3 mb-3 text-xs">
          <div class="font-bold text-slate-900 mb-1 flex items-center justify-between">
            <span>Database Storage</span>
            <span class="font-mono text-slate-700 font-semibold" id="admin-db-status">Checking SQLite...</span>
          </div>
          <div class="text-slate-600 mb-2">Active storage file: <code class="font-mono text-slate-900">api/laser_marketing.sqlite</code></div>
          <div class="flex flex-wrap items-center gap-2">
            <button type="button" onclick="App.checkDbStatus(true)" class="btn btn-secondary btn-sm">
              <svg class="w-3.5 h-3.5 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline></svg>
              <span>Ping Database</span>
            </button>
            <button type="button" onclick="App.reconnectDatabase()" class="btn btn-secondary btn-sm">
              <svg class="w-3.5 h-3.5 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><polyline points="1 4 1 10 7 10"></polyline><polyline points="23 20 23 14 17 14"></polyline><path d="M20.49 9A9 9 0 0 0 5.64 5.64L1 10m22 4l-4.64 4.36A9 9 0 0 1 3.51 15"></path></svg>
              <span>Reconnect SQLite</span>
            </button>
            <a href="api/admin.php?action=backup_db" class="btn btn-secondary btn-sm">
              <svg class="w-3.5 h-3.5 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
              <span>Download Backup</span>
            </a>
          </div>
        </div>

        <!-- 3. Operational Staff & Users List -->
        <div>
          <div class="font-bold text-xs text-slate-900 mb-2 uppercase tracking-wide">Operational Staff Accounts</div>
          <div class="overflow-x-auto">
            <table class="w-full text-left text-xs border-collapse">
              <thead>
                <tr class="border-b border-slate-200 text-slate-500 uppercase text-[10px] bg-slate-50">
                  <th class="p-2">Name</th>
                  <th class="p-2">Role</th>
                  <th class="p-2">Email</th>
                  <th class="p-2">Phone</th>
                </tr>
              </thead>
              <tbody id="admin-users-table-body">
                <!-- Rendered dynamically -->
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </section>

    <!-- ========================================================
         VIEW 6: APP SETTINGS & DYNAMIC ADMINISTRATION
         (Exclusive to Super Admin: Leoivard Ongule)
         ======================================================== -->
    <section id="view-admin" class="view-section hidden">
      <!-- Admin Header Card -->
      <div class="card p-4 mb-4 border border-slate-300">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div>
            <div class="flex items-center gap-2">
              <h2 class="font-bold text-base text-slate-900">App Administration & Settings</h2>
              <span class="text-[10px] bg-slate-900 text-white px-2 py-0.5 rounded font-bold uppercase">Super Admin Area</span>
            </div>
            <p class="text-xs text-slate-500 mt-0.5">Dynamic control center: SMTP mail, pricing catalog, staff roles & database</p>
          </div>
          <button type="button" id="btn-admin-back-dashboard" onclick="App.switchView('manager')" class="btn btn-secondary btn-sm self-start sm:self-auto">
            <svg class="w-4 h-4 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
            <span>Back to Dashboard</span>
          </button>
        </div>

        <!-- Live Database Quick Status Bar -->
        <div class="mt-3 pt-3 border-t border-slate-200 flex flex-wrap items-center justify-between gap-2">
          <div class="flex items-center gap-2">
            <span class="text-xs font-semibold text-slate-600">Database Engine:</span>
            <span id="admin-header-db-pill" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded text-xs font-bold bg-slate-100 text-slate-700 border border-slate-300">
              <span class="w-2 h-2 rounded-full bg-slate-400"></span> Checking SQLite...
            </span>
          </div>
          <div class="flex items-center gap-2">
            <button type="button" onclick="App.checkDbStatus(true)" class="btn btn-secondary btn-sm" title="Ping database connection">
              <svg class="w-3.5 h-3.5 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline></svg>
              <span>Test DB</span>
            </button>
            <button type="button" onclick="App.reconnectDatabase()" class="btn btn-secondary btn-sm" title="Trigger SQLite Reconnect">
              <svg class="w-3.5 h-3.5 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><polyline points="1 4 1 10 7 10"></polyline><polyline points="23 20 23 14 17 14"></polyline><path d="M20.49 9A9 9 0 0 0 5.64 5.64L1 10m22 4l-4.64 4.36A9 9 0 0 1 3.51 15"></path></svg>
              <span>Reconnect</span>
            </button>
          </div>
        </div>
      </div>

      <!-- Admin Subtab Navigation (Scrollable on small mobile screens) -->
      <div class="flex items-center gap-1.5 overflow-x-auto pb-2 mb-4 no-scrollbar text-xs font-semibold">
        <button type="button" onclick="App.switchAdminSubTab('smtp')" id="admin-subtab-smtp" class="px-3.5 py-2 rounded border border-sky-600 bg-sky-50 text-sky-800 whitespace-nowrap transition cursor-pointer">
          Email & SMTP Server
        </button>
        <button type="button" onclick="App.switchAdminSubTab('pricing')" id="admin-subtab-pricing" class="px-3.5 py-2 rounded border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 whitespace-nowrap transition cursor-pointer">
          Dynamic Pricing
        </button>
        <button type="button" onclick="App.switchAdminSubTab('biz')" id="admin-subtab-biz" class="px-3.5 py-2 rounded border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 whitespace-nowrap transition cursor-pointer">
          Business Profile
        </button>
        <button type="button" onclick="App.switchAdminSubTab('users')" id="admin-subtab-users" class="px-3.5 py-2 rounded border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 whitespace-nowrap transition cursor-pointer">
          Staff Accounts
        </button>
        <button type="button" onclick="App.switchAdminSubTab('system')" id="admin-subtab-system" class="px-3.5 py-2 rounded border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 whitespace-nowrap transition cursor-pointer">
          Database & Logs
        </button>
      </div>

      <!-- SUBPANEL 1: EMAIL & SMTP SETTINGS -->
      <div id="admin-panel-smtp" class="admin-panel space-y-4">
        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200 flex items-center justify-between">
            <div>
              <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Email Dispatch Subsystem</h3>
              <p class="text-[11px] text-slate-500">Configure public PHP mail() or custom authenticated SMTP server</p>
            </div>
            <span class="text-xs font-semibold text-emerald-700 bg-emerald-50 border border-emerald-200 px-2 py-0.5 rounded">Real-Time Config</span>
          </div>

          <!-- Driver Selection Radio Cards -->
          <div class="mb-4">
            <label class="block text-xs font-semibold text-slate-700 mb-2">Mail Delivery Driver</label>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
              <label class="p-3 rounded border border-slate-300 bg-white hover:border-slate-400 cursor-pointer flex items-start gap-2.5">
                <input type="radio" name="admin_mail_driver" value="mail" id="driver-mail" onchange="App.toggleMailDriver('mail')" class="mt-0.5 text-sky-600 focus:ring-0">
                <div>
                  <div class="font-bold text-xs text-slate-900">Standard Public Host Mail (Default PHP mail())</div>
                  <div class="text-[11px] text-slate-500 mt-0.5">Zero configuration required. Uses server's native sendmail / exim MTA.</div>
                </div>
              </label>

              <label class="p-3 rounded border border-slate-300 bg-white hover:border-slate-400 cursor-pointer flex items-start gap-2.5">
                <input type="radio" name="admin_mail_driver" value="smtp" id="driver-smtp" onchange="App.toggleMailDriver('smtp')" class="mt-0.5 text-sky-600 focus:ring-0">
                <div>
                  <div class="font-bold text-xs text-slate-900">Authenticated SMTP Server</div>
                  <div class="text-[11px] text-slate-500 mt-0.5">Connect via host/port with username and password (cPanel webmail, Gmail, SendGrid, etc.).</div>
                </div>
              </label>
            </div>
          </div>

          <!-- SMTP Host & Connection Fields -->
          <div id="smtp-fields-container" class="space-y-3 bg-slate-50 border border-slate-200 rounded p-3 mb-4">
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <div class="sm:col-span-2">
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">SMTP Host Server</label>
                <input type="text" id="setting-smtp-host" placeholder="e.g. mail.flowcode.co.ke" class="form-control text-xs">
              </div>
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Port</label>
                <input type="number" id="setting-smtp-port" placeholder="465" class="form-control text-xs">
              </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Encryption Protocol</label>
                <select id="setting-smtp-encryption" class="form-control text-xs">
                  <option value="ssl">SSL / TLS (Typically Port 465)</option>
                  <option value="tls">STARTTLS (Typically Port 587)</option>
                  <option value="none">Plain / None (Port 25)</option>
                </select>
              </div>
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">SMTP Username</label>
                <input type="text" id="setting-smtp-username" placeholder="e.g. leoivardomondi@flowcode.co.ke" class="form-control text-xs">
              </div>
            </div>

            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">SMTP Password</label>
              <div class="relative">
                <input type="password" id="setting-smtp-password" placeholder="Enter password (leave blank to keep existing)" class="form-control text-xs pr-16">
                <button type="button" onclick="App.togglePasswordVisibility('setting-smtp-password')" class="absolute right-2 top-2 text-xs font-semibold text-slate-600 hover:text-slate-900 cursor-pointer">Show</button>
              </div>
            </div>
          </div>

          <!-- Sender Identity & Notification Addresses -->
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">From Sender Email</label>
              <input type="email" id="setting-smtp-from-email" placeholder="leoivardomondi@flowcode.co.ke" class="form-control text-xs">
            </div>
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">From Sender Name</label>
              <input type="text" id="setting-smtp-from-name" placeholder="LaserTag Pro Kenya" class="form-control text-xs">
            </div>
          </div>

          <div class="mb-4">
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Admin Alert Recipient Email</label>
            <input type="email" id="setting-alert-email" placeholder="leoivardomondi@flowcode.co.ke" class="form-control text-xs">
            <p class="text-[11px] text-slate-500 mt-1">Instant notification recipient for newly pinned locations and sales bookings.</p>
          </div>

          <!-- Alert Triggers Toggles -->
          <div class="bg-slate-50 border border-slate-200 rounded p-3 mb-4 space-y-2">
            <div class="font-bold text-xs text-slate-900 mb-1">Automated Notification Triggers</div>
            <label class="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
              <input type="checkbox" id="setting-send-alerts" class="rounded text-sky-600 focus:ring-0">
              <span>Enable instant email dispatch</span>
            </label>
            <label class="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
              <input type="checkbox" id="setting-alert-signup" class="rounded text-sky-600 focus:ring-0">
              <span>Send email on new staff sign-up / access request</span>
            </label>
            <label class="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
              <input type="checkbox" id="setting-alert-pin" class="rounded text-sky-600 focus:ring-0">
              <span>Send email on each newly pinned location</span>
            </label>
            <label class="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
              <input type="checkbox" id="setting-alert-referrer" class="rounded text-sky-600 focus:ring-0">
              <span>Send email on each newly registered referrer &amp; area</span>
            </label>
            <label class="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
              <input type="checkbox" id="setting-alert-pending" class="rounded text-sky-600 focus:ring-0">
              <span>Send email on pending M-Pesa payment approvals</span>
            </label>
            <label class="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
              <input type="checkbox" id="setting-alert-booking" class="rounded text-sky-600 focus:ring-0">
              <span>Send email on each new client vehicle tagging booking</span>
            </label>
          </div>

          <button type="button" onclick="App.saveEmailSettings()" id="btn-save-email-settings" class="btn btn-primary btn-md w-full sm:w-auto">
            <svg class="w-4 h-4 stroke-white stroke-2 fill-none" viewBox="0 0 24 24"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
            <span>Save Email & SMTP Settings</span>
          </button>
        </div>

        <!-- Live SMTP Socket Diagnostic Console -->
        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200 flex items-center justify-between">
            <div>
              <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Live SMTP Diagnostic & Handshake Tester</h3>
              <p class="text-[11px] text-slate-500">Test socket stream, TLS negotiation, and remote mail server response</p>
            </div>
            <span class="text-xs font-semibold text-sky-700 bg-sky-50 border border-sky-200 px-2 py-0.5 rounded">Diagnostic Tool</span>
          </div>

          <div class="flex flex-col sm:flex-row gap-2.5 items-stretch sm:items-end mb-3">
            <div class="flex-1">
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Send Test Verification Ping To</label>
              <input type="email" id="smtp-test-recipient" value="leoivardomondi@flowcode.co.ke" class="form-control text-xs">
            </div>
            <button type="button" onclick="App.runSmtpTest()" id="btn-run-smtp-test" class="btn btn-secondary btn-md shrink-0">
              <svg class="w-4 h-4 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>
              <span>Test Connection & Send Ping</span>
            </button>
          </div>

          <!-- Real-Time Handshake Terminal Console -->
          <div id="smtp-test-console" class="hidden p-3.5 bg-slate-950 text-emerald-400 font-mono text-[11px] rounded leading-relaxed overflow-x-auto max-h-60 whitespace-pre-wrap border border-slate-800 shadow-inner">
            <!-- Populated dynamically with server handshake transcript -->
          </div>
        </div>
      </div>

      <!-- SUBPANEL 2: DYNAMIC PRICING -->
      <div id="admin-panel-pricing" class="admin-panel hidden space-y-4">
        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200">
            <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Vehicle Laser Tagging Pricing Catalog</h3>
            <p class="text-[11px] text-slate-500">All booking calculators, sales forms, and 58mm/80mm thermal receipts use these dynamic rates</p>
          </div>

          <div class="space-y-3.5 mb-4">
            <div>
              <label class="block text-xs font-bold text-slate-900 mb-0.5">FULL VEHICLE SECURITY MARKING (Exterior Only - Without Tyres)</label>
              <div class="text-[11px] text-slate-500 mb-1.5">Flagship comprehensive package: Front windscreen, rear glass screen, 4 quarter glasses, 2 side mirrors, headlights and taillights.</div>
              <div class="flex items-center gap-2">
                <span class="text-xs font-semibold text-slate-500">KES</span>
                <input type="number" id="setting-price-exterior" value="3000" class="form-control text-sm font-bold w-48">
              </div>
            </div>

            <div class="pt-3 border-t border-slate-100">
              <label class="block text-xs font-bold text-slate-900 mb-0.5">Tyres Laser Marking / Serialization (Set of 4)</label>
              <div class="text-[11px] text-slate-500 mb-1.5">Add-on service for deep permanent sidewall identification.</div>
              <div class="flex items-center gap-2">
                <span class="text-xs font-semibold text-slate-500">KES</span>
                <input type="number" id="setting-price-tyres" value="1000" class="form-control text-sm font-bold w-48">
              </div>
            </div>

            <div class="pt-3 border-t border-slate-100">
              <label class="block text-xs font-bold text-slate-900 mb-0.5">Side Mirrors Only (Left & Right Glasses)</label>
              <div class="text-[11px] text-slate-500 mb-1.5">Standalone replacement security etch.</div>
              <div class="flex items-center gap-2">
                <span class="text-xs font-semibold text-slate-500">KES</span>
                <input type="number" id="setting-price-mirrors" value="1500" class="form-control text-sm font-bold w-48">
              </div>
            </div>

            <div class="pt-3 border-t border-slate-100">
              <label class="block text-xs font-bold text-slate-900 mb-0.5">Default Partner Referral Commission</label>
              <div class="text-[11px] text-slate-500 mb-1.5">Commission earned per vehicle by car wash attendants, garages, or filling station partners.</div>
              <div class="flex items-center gap-2">
                <span class="text-xs font-semibold text-slate-500">KES</span>
                <input type="number" id="setting-default-comm" value="300" class="form-control text-sm font-bold w-48">
              </div>
            </div>
          </div>

          <button type="button" onclick="App.savePricingSettings()" id="btn-save-pricing" class="btn btn-primary btn-md">
            <svg class="w-4 h-4 stroke-white stroke-2 fill-none" viewBox="0 0 24 24"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
            <span>Save Dynamic Pricing</span>
          </button>
        </div>
      </div>

      <!-- SUBPANEL 3: BUSINESS PROFILE -->
      <div id="admin-panel-biz" class="admin-panel hidden space-y-4">
        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200">
            <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Business Profile & Receipts</h3>
            <p class="text-[11px] text-slate-500">Information displayed on client receipts, booking confirmations, and customer emails</p>
          </div>

          <div class="space-y-3 mb-4">
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Company / Trading Name</label>
              <input type="text" id="setting-biz-name" value="LaserTag Pro Kenya" class="form-control text-xs">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Customer Care Phone</label>
                <input type="text" id="setting-biz-phone" value="+254112831700" class="form-control text-xs">
              </div>
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Official Support Email</label>
                <input type="email" id="setting-biz-email" value="leoivardomondi@flowcode.co.ke" class="form-control text-xs">
              </div>
            </div>

            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Operational Coverage Summary</label>
              <input type="text" id="setting-biz-location" value="Maziwa Road, Kakamega & Along Obote Road, Kisumu" class="form-control text-xs">
            </div>

            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Thermal Receipt Footer Note</label>
              <textarea id="setting-receipt-footer" rows="2" class="form-control text-xs">Authentic Laser Anti-Theft Marking. Verified in Kenya.</textarea>
            </div>
          </div>

          <button type="button" onclick="App.saveBusinessSettings()" id="btn-save-biz" class="btn btn-primary btn-md">
            <svg class="w-4 h-4 stroke-white stroke-2 fill-none" viewBox="0 0 24 24"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
            <span>Save Business Profile</span>
          </button>
        </div>
      </div>

      <!-- SUBPANEL 4: STAFF ACCOUNTS -->
      <div id="admin-panel-users" class="admin-panel hidden space-y-4">
        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200 flex items-center justify-between">
            <div>
              <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Operational Staff Accounts</h3>
              <p class="text-[11px] text-slate-500">Manage field staff roles, access privileges, and credentials</p>
            </div>
            <button type="button" onclick="App.loadFullAdminSettings()" class="text-xs text-sky-700 font-semibold hover:underline">Refresh</button>
          </div>

          <!-- Existing Staff Table -->
          <div class="overflow-x-auto mb-5">
            <table class="w-full text-left text-xs border-collapse">
              <thead>
                <tr class="border-b border-slate-200 text-slate-500 uppercase text-[10px] bg-slate-50">
                  <th class="p-2">Name &amp; Contact</th>
                  <th class="p-2">Role &amp; Territory Areas</th>
                  <th class="p-2">Quick Role Change</th>
                  <th class="p-2">Manage Access &amp; Areas</th>
                </tr>
              </thead>
              <tbody id="admin-full-users-tbody">
                <!-- Dynamically rendered -->
              </tbody>
            </table>
          </div>

          <!-- Add Staff Form -->
          <div class="bg-slate-50 border border-slate-200 rounded p-4">
            <div class="font-bold text-xs text-slate-900 mb-2">Register New Staff / User Account</div>
            <form id="admin-add-staff-form" onsubmit="App.createStaffAccount(event)" class="space-y-3">
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label class="block text-[11px] font-semibold text-slate-700 mb-1">Full Name</label>
                  <input type="text" id="staff-new-name" required placeholder="e.g. John Kamau" class="form-control text-xs">
                </div>
                <div>
                  <label class="block text-[11px] font-semibold text-slate-700 mb-1">Email Address</label>
                  <input type="email" id="staff-new-email" required placeholder="john@flowcode.co.ke" class="form-control text-xs">
                </div>
              </div>

              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label class="block text-[11px] font-semibold text-slate-700 mb-1">Phone / M-Pesa Number</label>
                  <input type="text" id="staff-new-phone" placeholder="07XXXXXXXX" class="form-control text-xs">
                </div>
                <div>
                  <label class="block text-[11px] font-semibold text-slate-700 mb-1">Assigned Role</label>
                  <select id="staff-new-role" class="form-control text-xs">
                    <option value="marketer" selected>Marketer (Field Prospecting, Areas &amp; Referrers)</option>
                    <option value="installer">Installer (Technical Jobs Queue)</option>
                    <option value="marketer_installer">Marketer + Installer (Access to Both)</option>
                    <option value="manager">Manager (Operations Dashboard &amp; Approvals)</option>
                    <option value="admin">App Admin (Full Access)</option>
                  </select>
                </div>
                <div>
                  <label class="block text-[11px] font-semibold text-slate-700 mb-1">Initial Password</label>
                  <input type="password" id="staff-new-pass" required minlength="6" placeholder="Min 6 characters" class="form-control text-xs">
                </div>
              </div>

              <button type="submit" class="btn btn-secondary btn-sm mt-1">
                + Create User Account
              </button>
            </form>
          </div>
        </div>
      </div>

      <!-- SUBPANEL 5: SYSTEM & LOGS -->
      <div id="admin-panel-system" class="admin-panel hidden space-y-4">
        <!-- Database Health & Live Control Console -->
        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
              <div class="flex items-center gap-2">
                <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">SQLite Database Health & Diagnostics</h3>
                <span id="admin-db-status-badge" class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-xs font-bold bg-slate-100 text-slate-700 border border-slate-300">
                  <span class="w-2 h-2 rounded-full bg-slate-400"></span> Checking...
                </span>
              </div>
              <p class="text-[11px] text-slate-500">Live storage verification, WAL mode, query ping latency and explicit reconnection</p>
            </div>
            <div class="flex items-center gap-2 self-start sm:self-auto">
              <button type="button" onclick="App.checkDbStatus(true)" id="btn-test-db-connection" class="btn btn-secondary btn-sm">
                <svg class="w-3.5 h-3.5 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline></svg>
                <span>Test Connection</span>
              </button>
              <button type="button" onclick="App.reconnectDatabase()" id="btn-reconnect-db" class="btn btn-primary btn-sm bg-sky-700 hover:bg-sky-800 text-white">
                <svg class="w-3.5 h-3.5 stroke-white stroke-2 fill-none" viewBox="0 0 24 24"><polyline points="1 4 1 10 7 10"></polyline><polyline points="23 20 23 14 17 14"></polyline><path d="M20.49 9A9 9 0 0 0 5.64 5.64L1 10m22 4l-4.64 4.36A9 9 0 0 1 3.51 15"></path></svg>
                <span>Reconnect SQLite</span>
              </button>
            </div>
          </div>

          <!-- 4-Box Metric Diagnostic Grid -->
          <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 mb-4">
            <div class="p-3 bg-slate-50 border border-slate-200 rounded">
              <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider">Live Status</div>
              <div id="admin-db-stat-status" class="text-sm font-bold text-slate-900 mt-0.5">Checking...</div>
              <div id="admin-db-stat-ping" class="text-[10px] text-slate-500 font-mono mt-0.5">Ping: -- ms</div>
            </div>
            <div class="p-3 bg-slate-50 border border-slate-200 rounded">
              <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider">Driver & Mode</div>
              <div id="admin-db-stat-journal" class="text-sm font-bold text-slate-900 mt-0.5">SQLite 3</div>
              <div id="admin-db-stat-fk" class="text-[10px] text-slate-500 font-mono mt-0.5">WAL | FK: ON</div>
            </div>
            <div class="p-3 bg-slate-50 border border-slate-200 rounded">
              <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider">File & Size</div>
              <div id="admin-db-stat-size" class="text-sm font-bold text-slate-900 mt-0.5">-- KB</div>
              <div id="admin-db-stat-perm" class="text-[10px] text-slate-500 font-mono mt-0.5">Read/Write OK</div>
            </div>
            <div class="p-3 bg-slate-50 border border-slate-200 rounded">
              <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider">Schema & Integrity</div>
              <div id="admin-db-stat-tables" class="text-sm font-bold text-slate-900 mt-0.5">-- Tables</div>
              <div id="admin-db-stat-integrity" class="text-[10px] text-slate-500 font-mono mt-0.5">Integrity: OK</div>
            </div>
          </div>

          <!-- Table Records Breakdown -->
          <div class="mb-4">
            <div class="text-[11px] font-bold uppercase text-slate-700 tracking-wide mb-1.5 flex items-center justify-between">
              <span>Database Table Structure & Record Counts</span>
              <span id="admin-db-total-tables-label" class="text-[10px] font-normal text-slate-500">Auto-verified</span>
            </div>
            <div id="admin-db-tables-list" class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs">
              <div class="p-2 bg-white border border-slate-200 rounded text-slate-400">Loading tables...</div>
            </div>
          </div>

          <!-- Database File Path & Security Info -->
          <div class="bg-slate-50 border border-slate-200 rounded p-3 text-xs space-y-1.5 mb-4">
            <div class="flex flex-col sm:flex-row sm:justify-between gap-1">
              <span class="text-slate-500">Database Storage Path:</span>
              <code id="admin-db-stat-path" class="text-slate-900 font-mono text-[11px]">api/laser_marketing.sqlite</code>
            </div>
            <div class="flex flex-col sm:flex-row sm:justify-between gap-1 border-t border-slate-200 pt-1.5">
              <span class="text-slate-500">Directory Permissions:</span>
              <span id="admin-db-stat-dir" class="text-emerald-700 font-semibold">Writable (Permits SQLite WAL journaling)</span>
            </div>
            <div class="flex flex-col sm:flex-row sm:justify-between gap-1 border-t border-slate-200 pt-1.5">
              <span class="text-slate-500">Direct HTTP Download Security:</span>
              <span class="text-emerald-700 font-semibold">Protected via api/.htaccess (Deny from all)</span>
            </div>
          </div>

          <!-- Action Buttons -->
          <div class="flex flex-wrap items-center gap-2 mb-4">
            <a href="api/admin.php?action=backup_db" class="btn btn-secondary btn-sm inline-flex">
              <svg class="w-4 h-4 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
              <span>Download SQLite Database Backup (.sqlite)</span>
            </a>
          </div>

          <!-- Diagnostic Handshake Console -->
          <div>
            <div class="text-[11px] font-bold uppercase text-slate-700 tracking-wide mb-1.5 flex items-center justify-between">
              <span>Connection Handshake & Integrity Log</span>
              <button type="button" onclick="App.checkDbStatus(false)" class="text-[11px] text-sky-700 font-semibold hover:underline">Re-check</button>
            </div>
            <div id="admin-db-diagnostic-console" class="p-3 bg-slate-900 text-emerald-400 font-mono text-[11px] rounded leading-relaxed overflow-x-auto max-h-48 whitespace-pre-wrap border border-slate-800">
Waiting for database diagnostic handshake...
            </div>
          </div>
        </div>

        <!-- Recent Email Logs -->
        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200 flex items-center justify-between">
            <div>
              <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Recent Email & Alert Activity Logs</h3>
              <p class="text-[11px] text-slate-500">Historical notifications logged to logs/email_alerts.log</p>
            </div>
            <button type="button" onclick="App.loadEmailLogs()" class="text-xs text-sky-700 font-semibold hover:underline">Refresh Logs</button>
          </div>

          <div id="admin-email-logs-container" class="p-3 bg-slate-900 text-slate-300 font-mono text-[11px] rounded leading-relaxed overflow-x-auto max-h-56 whitespace-pre-wrap border border-slate-800">
            Loading activity logs...
          </div>
        </div>
      </div>
    </section>

    <!-- ========================================================
         VIEW 7: ACCOUNTING, EXPENSES & PROFIT / LOSS (P&L) DASHBOARD
         (Role-Based Access Levels: Admin Full, Manager P&L, Staff Submit-Only)
         ======================================================== -->
    <section id="view-accounting" class="view-section hidden">
      <!-- Accounting Header & Controls Card -->
      <div class="card p-4 mb-4 border border-slate-300">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div>
            <div class="flex flex-wrap items-center gap-2">
              <h2 id="acc-view-title" class="font-bold text-base text-slate-900">Accounting &amp; Profit / Loss</h2>
              <span id="acc-access-level-badge" class="text-[10px] bg-emerald-700 text-white px-2 py-0.5 rounded font-bold uppercase">Loading Access...</span>
            </div>
            <p id="acc-header-subtitle" class="text-xs text-slate-500 mt-0.5">Expense tracking, categories &amp; real-time financial statement</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <select id="acc-period-select" onchange="App.loadAccountingData()" class="form-control text-xs h-9 w-auto py-1 px-2.5">
              <option value="this_month" selected>This Month</option>
              <option value="last_month">Last Month</option>
              <option value="this_quarter">This Quarter</option>
              <option value="this_year">This Year</option>
              <option value="all">All Time</option>
            </select>
            <button type="button" onclick="App.loadAccountingData()" class="btn btn-secondary btn-sm">
              <svg class="w-3.5 h-3.5 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><polyline points="23 4 23 10 17 10"></polyline><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path></svg>
              <span>Refresh</span>
            </button>
            <button type="button" id="workspace-invoices-link" onclick="Workspace.open('invoices')" class="btn btn-secondary btn-sm hidden">
              Invoices
            </button>
            <button type="button" onclick="Workspace.open('expenses')" class="btn btn-secondary btn-sm">Expenses</button>
            <button type="button" id="btn-acc-export-csv" onclick="App.exportAccountingCsv()" class="hidden btn btn-secondary btn-sm">
              <svg class="w-3.5 h-3.5 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
              <span>Export CSV</span>
            </button>
            <button type="button" onclick="Workspace.open('statement')" class="btn btn-primary btn-sm">
              <span>Statement PDF</span>
            </button>
          </div>
        </div>
      </div>

      <!-- Financial Records Lock Banner (Accounting & P&L) -->
      <div class="fin-lock-banner card p-3 mb-4 flex flex-col sm:flex-row sm:items-center justify-between gap-2 border border-slate-300 bg-slate-50">
        <div class="flex items-center gap-2.5 text-xs">
          <span class="fin-lock-icon w-7 h-7 rounded bg-slate-200 text-slate-700 flex items-center justify-center shrink-0">
            <svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
          </span>
          <div>
            <div class="fin-lock-title font-bold text-slate-900">Financial Records: LOCKED</div>
            <div class="fin-lock-desc text-[11px] text-slate-500">App Admin must unlock financial records before editing payments or expenses.</div>
          </div>
        </div>
        <div class="fin-lock-admin-actions hidden shrink-0">
          <button type="button" onclick="App.toggleFinancialLock()" class="fin-lock-toggle-btn btn btn-primary btn-sm text-[11px]">Unlock Financial Records</button>
        </div>
      </div>

      <!-- Accounting Subtab Navigation -->
      <div class="flex items-center gap-1.5 overflow-x-auto pb-2 mb-4 no-scrollbar text-xs font-semibold">
        <button type="button" onclick="App.switchAccountingSubTab('pnl')" id="acc-subtab-pnl" class="px-3.5 py-2 rounded border border-emerald-600 bg-emerald-50 text-emerald-800 whitespace-nowrap transition cursor-pointer font-bold">
          Profit &amp; Loss (P&amp;L)
        </button>
        <button type="button" onclick="App.switchAccountingSubTab('record')" id="acc-subtab-record" class="px-3.5 py-2 rounded border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 whitespace-nowrap transition cursor-pointer">
          + Record Expense / Capital
        </button>
        <button type="button" onclick="App.switchAccountingSubTab('ledger')" id="acc-subtab-ledger" class="px-3.5 py-2 rounded border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 whitespace-nowrap transition cursor-pointer">
          Expense Ledger
        </button>
        <button type="button" onclick="App.switchAccountingSubTab('capital')" id="acc-subtab-capital" class="px-3.5 py-2 rounded border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 whitespace-nowrap transition cursor-pointer">
          Capital &amp; Shares
        </button>
        <button type="button" onclick="App.switchAccountingSubTab('types')" id="acc-subtab-types" class="px-3.5 py-2 rounded border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 whitespace-nowrap transition cursor-pointer">
          Expense Types
        </button>
      </div>

      <!-- SUBPANEL 1: PROFIT & LOSS (P&L) DASHBOARD (Admin & Manager Only) -->
      <div id="acc-panel-pnl" class="acc-panel space-y-4">
        <!-- Pending Approval Alert Banner -->
        <div id="acc-pending-banner" class="hidden p-3 rounded border border-amber-300 bg-amber-50 flex flex-wrap items-center justify-between gap-2 text-xs">
          <div class="text-amber-900">
            <strong id="acc-pending-count-text">0 pending expenses</strong> awaiting Manager/Admin approval before posting to P&amp;L.
          </div>
          <button type="button" onclick="App.filterPendingExpenses()" class="btn btn-secondary btn-sm text-amber-900 border-amber-300 bg-white">
            Review Pending
          </button>
        </div>

        <!-- 4 Financial KPI Cards -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
          <div class="card p-3.5 border-l-4 border-l-sky-600">
            <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider">Collected Revenue</div>
            <div id="pnl-kpi-revenue" class="text-lg font-black text-slate-900 font-mono mt-1">KES 0</div>
            <div id="pnl-kpi-billed" class="text-[10px] text-slate-500 mt-0.5">Billed: KES 0</div>
          </div>
          <div class="card p-3.5 border-l-4 border-l-rose-600">
            <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider">Approved Expenses</div>
            <div id="pnl-kpi-expenses" class="text-lg font-black text-rose-700 font-mono mt-1">KES 0</div>
            <div id="pnl-kpi-pending" class="text-[10px] text-slate-500 mt-0.5">Pending: KES 0</div>
          </div>
          <div id="pnl-kpi-net-card" class="card p-3.5 border-l-4 border-l-emerald-600">
            <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider">Net Profit / (Loss)</div>
            <div id="pnl-kpi-net" class="text-lg font-black text-emerald-700 font-mono mt-1">KES 0</div>
            <div id="pnl-kpi-status" class="text-[10px] font-semibold text-emerald-700 mt-0.5">Profitable</div>
          </div>
          <div class="card p-3.5 border-l-4 border-l-indigo-600">
            <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider">Net Profit Margin</div>
            <div id="pnl-kpi-margin" class="text-lg font-black text-indigo-700 font-mono mt-1">0.0%</div>
            <div id="pnl-kpi-gross-margin" class="text-[10px] text-slate-500 mt-0.5">Gross Margin: 0.0%</div>
          </div>
        </div>

        <!-- Formal Profit & Loss Statement Card -->
        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200 flex items-center justify-between">
            <div>
              <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Profit &amp; Loss Statement (Income Statement)</h3>
              <p id="pnl-statement-period" class="text-[11px] text-slate-500">Cash collected vs. approved business expenses</p>
            </div>
            <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200">KES</span>
          </div>

          <div class="overflow-x-auto">
            <table class="w-full text-xs border-collapse">
              <tbody id="pnl-statement-tbody" class="divide-y divide-slate-100">
                <tr><td class="py-3 text-slate-400 text-center" colspan="2">Loading financial statement...</td></tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Expense Breakdown by Type + 6-Month P&L Trend -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <div class="card p-4">
            <div class="pb-2.5 mb-3 border-b border-slate-200">
              <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Expenses by Type</h3>
              <p class="text-[11px] text-slate-500">Share of approved spending per expense category</p>
            </div>
            <div id="pnl-breakdown-by-type" class="space-y-2.5 text-xs">
              <div class="text-slate-400 text-center py-4">No approved expenses in this period.</div>
            </div>
          </div>

          <div class="card p-4">
            <div class="pb-2.5 mb-3 border-b border-slate-200">
              <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">6-Month P&amp;L Trend</h3>
              <p class="text-[11px] text-slate-500">Monthly cash revenue vs. approved expenses</p>
            </div>
            <div class="overflow-x-auto">
              <table class="w-full text-xs border-collapse">
                <thead>
                  <tr class="border-b border-slate-200 text-slate-500 uppercase text-[10px] bg-slate-50">
                    <th class="p-2 text-left">Month</th>
                    <th class="p-2 text-right">Revenue</th>
                    <th class="p-2 text-right">Expenses</th>
                    <th class="p-2 text-right">Net P/L</th>
                  </tr>
                </thead>
                <tbody id="pnl-monthly-trend-tbody" class="divide-y divide-slate-100 font-mono">
                  <tr><td colspan="4" class="p-3 text-center text-slate-400">Loading trend...</td></tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>

      <!-- SUBPANEL 2: RECORD NEW EXPENSE / CAPITAL INVESTMENT / PRODUCT PURCHASE -->
      <div id="acc-panel-record" class="acc-panel hidden space-y-4">
        <div class="card p-4 max-w-2xl">
          <div class="pb-3 mb-3 border-b border-slate-200">
            <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Record Expense, Starting Investment or Product Purchase</h3>
            <p class="text-[11px] text-slate-500">Log company expenses, staff-paid expenses (to be reimbursed), starting investments, product purchases &amp; capital that realizes equity shares</p>
          </div>

          <div id="acc-staff-submit-notice" class="hidden p-2.5 mb-3 bg-amber-50 border border-amber-200 rounded text-[11px] text-amber-900">
            <strong>Approval Workflow:</strong> Entries you submit are recorded as <strong>Pending</strong> until reviewed and approved by a Manager or App Admin.
          </div>

          <form id="accounting-expense-form" onsubmit="App.submitExpenseForm(event)" class="space-y-3">
            <!-- Entry Classification & Who Paid -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 p-3 rounded-lg bg-slate-50 border border-slate-200">
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Entry Classification <span class="text-rose-500">*</span></label>
                <select id="exp-entry-kind" onchange="App.onExpenseKindOrFundingChange()" class="form-control text-xs font-semibold">
                  <option value="expense">Business / Operating Expense</option>
                  <option value="investment">Starting Investment / Capital (Realizes Shares)</option>
                  <option value="product_purchase">Product / Equipment / Stock Purchase</option>
                </select>
              </div>
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Paid By / Funding Source <span class="text-rose-500">*</span></label>
                <select id="exp-paid-by-type" onchange="App.onExpenseKindOrFundingChange()" class="form-control text-xs font-semibold">
                  <option value="company">Paid by Company</option>
                  <option value="staff_reimburse">Staff Paid &mdash; To Be Reimbursed by Company</option>
                  <option value="staff_capital">Staff Paid &mdash; Investment / Capital (Counts Toward Shares)</option>
                </select>
              </div>

              <div id="exp-staff-payer-wrapper" class="sm:col-span-2 grid grid-cols-1 sm:grid-cols-2 gap-2.5 pt-2 border-t border-slate-200">
                <div>
                  <label class="block text-[11px] font-semibold text-slate-700 mb-1">Staff Who Paid</label>
                  <select id="exp-paid-by-staff-id" class="form-control text-xs">
                    <option value="">-- Select Staff Member --</option>
                  </select>
                </div>
                <div>
                  <label class="block text-[11px] font-semibold text-slate-700 mb-1">Or Custom Staff / Investor Name</label>
                  <input type="text" id="exp-paid-by-staff-custom" placeholder="Optional if not in staff list" class="form-control text-xs">
                </div>
              </div>

              <div class="sm:col-span-2 pt-1">
                <label class="inline-flex items-center gap-2 text-xs font-semibold text-indigo-900 cursor-pointer">
                  <input type="checkbox" id="exp-is-capital-share" class="rounded border-indigo-400 text-indigo-600 focus:ring-0">
                  <span>Counts as Investment / Capital toward realizing Equity Shares</span>
                </label>
                <div class="text-[10px] text-slate-500 mt-0.5">Checked entries build the contributor's equity share % in <strong>Capital &amp; Shares</strong> (without distorting operating expenses in P&amp;L).</div>
              </div>
            </div>

            <div class="p-3 rounded-lg bg-emerald-50/70 border border-emerald-200 space-y-2">
              <div class="flex items-center justify-between gap-2">
                <label class="block text-[11px] font-bold text-emerald-900">M-Pesa Confirmation Message <span id="exp-mpesa-req" class="text-rose-500">*</span></label>
                <span id="exp-mpesa-parsed" class="text-[10px] font-mono text-emerald-700"></span>
              </div>
              <textarea id="exp-mpesa-msg" rows="2" oninput="App.onExpenseMpesaInput('record')" placeholder="Paste full M-Pesa SMS here — auto-fills amount used, transaction charge, code &amp; payee..." class="form-control text-xs font-mono"></textarea>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Expense / Investment Category <span class="text-rose-500">*</span></label>
                <select id="exp-type-id" required class="form-control text-xs">
                  <option value="">Select Category...</option>
                </select>
              </div>
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Amount Used (KES) <span class="text-rose-500">*</span></label>
                <input type="number" id="exp-amount" required min="1" step="0.01" placeholder="e.g. 15000" class="form-control text-xs font-mono">
              </div>
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Transaction Charge (KES)</label>
                <input type="number" id="exp-tx-cost" min="0" step="0.01" value="0" placeholder="e.g. 23" class="form-control text-xs font-mono">
              </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Expense Date <span class="text-rose-500">*</span></label>
                <input type="date" id="exp-date" required value="<?php echo date('Y-m-d'); ?>" class="form-control text-xs">
              </div>
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Payment Method</label>
                <select id="exp-payment-method" class="form-control text-xs">
                  <option value="mpesa">M-Pesa</option>
                  <option value="cash">Cash</option>
                  <option value="petty_cash">Petty Cash</option>
                  <option value="bank">Bank Transfer</option>
                </select>
              </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Vendor / Payee</label>
                <input type="text" id="exp-vendor" placeholder="e.g. Total Petrol Station / Print Shop" class="form-control text-xs">
              </div>
              <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">M-Pesa Code / Receipt No</label>
                <input type="text" id="exp-ref-no" placeholder="e.g. UJ84K29L0P or RCPT-104" class="form-control text-xs font-mono">
              </div>
            </div>

            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Description / Notes</label>
              <textarea id="exp-description" rows="2" placeholder="Briefly describe what this expense paid for..." class="form-control text-xs"></textarea>
            </div>

            <div class="pt-1">
              <button type="submit" id="btn-submit-expense" class="btn btn-primary btn-md w-full sm:w-auto">
                <svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                <span>Save Expense</span>
              </button>
            </div>
          </form>
        </div>
      </div>

      <!-- SUBPANEL 3: EXPENSE LEDGER -->
      <div id="acc-panel-ledger" class="acc-panel hidden space-y-4">
        <!-- Submit-only Staff Own Claims Summary -->
        <div id="acc-my-claims-summary" class="hidden grid grid-cols-3 gap-2">
          <div class="card p-3">
            <div class="text-[10px] uppercase font-bold text-slate-500">Approved</div>
            <div id="acc-my-approved" class="text-sm font-black text-emerald-700 font-mono mt-0.5">KES 0</div>
          </div>
          <div class="card p-3">
            <div class="text-[10px] uppercase font-bold text-slate-500">Pending</div>
            <div id="acc-my-pending" class="text-sm font-black text-amber-700 font-mono mt-0.5">KES 0</div>
          </div>
          <div class="card p-3">
            <div class="text-[10px] uppercase font-bold text-slate-500">Rejected</div>
            <div id="acc-my-rejected" class="text-sm font-black text-rose-700 font-mono mt-0.5">KES 0</div>
          </div>
        </div>

        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
              <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Expense Ledger</h3>
              <p id="acc-ledger-subtitle" class="text-[11px] text-slate-500">Itemized expense history &amp; approval controls</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <select id="acc-filter-status" onchange="App.loadAccountingData()" class="form-control text-xs h-9 w-auto py-1 px-2">
                <option value="">All Statuses</option>
                <option value="approved">Approved</option>
                <option value="pending">Pending Approval</option>
                <option value="rejected">Rejected</option>
                <option value="cancelled">Cancelled</option>
              </select>
              <select id="acc-filter-funding" onchange="App.loadAccountingData()" class="form-control text-xs h-9 w-auto py-1 px-2">
                <option value="">All Funding &amp; Types</option>
                <option value="company">Paid by Company</option>
                <option value="staff_reimburse">Staff Paid (To Reimburse)</option>
                <option value="unreimbursed">Unreimbursed Staff Claims</option>
                <option value="capital">Capital / Shares Investments</option>
                <option value="product_purchase">Product Purchases</option>
                <option value="operating_expense">Business Expenses</option>
              </select>
              <select id="acc-filter-type" onchange="App.loadAccountingData()" class="form-control text-xs h-9 w-auto py-1 px-2 max-w-[180px]">
                <option value="">All Categories</option>
              </select>
            </div>
          </div>

          <div id="acc-expenses-list" class="space-y-2.5 text-xs">
            <div class="text-slate-400 text-center py-6">Loading expense ledger...</div>
          </div>
        </div>
      </div>

      <!-- SUBPANEL 3B: CAPITAL, INVESTMENTS, EQUITY SHARES & STAFF REIMBURSEMENTS (Admin & Manager Only) -->
      <div id="acc-panel-capital" class="acc-panel hidden space-y-4">
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
          <div class="card p-3.5 border-l-4 border-l-indigo-600">
            <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider">Total Capital Pool (Shares)</div>
            <div id="cap-kpi-total-pool" class="text-lg font-black text-indigo-800 font-mono mt-1">KES 0</div>
            <div class="text-[10px] text-slate-500 mt-0.5">Basis for equity share %</div>
          </div>
          <div class="card p-3.5 border-l-4 border-l-emerald-600">
            <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider">Starting Investments</div>
            <div id="cap-kpi-starting" class="text-lg font-black text-emerald-700 font-mono mt-1">KES 0</div>
            <div class="text-[10px] text-slate-500 mt-0.5">Seed &amp; capital injections</div>
          </div>
          <div class="card p-3.5 border-l-4 border-l-sky-600">
            <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider">Product Purchases</div>
            <div id="cap-kpi-products" class="text-lg font-black text-sky-700 font-mono mt-1">KES 0</div>
            <div id="cap-kpi-products-cap" class="text-[10px] text-slate-500 mt-0.5">In Shares: KES 0</div>
          </div>
          <div class="card p-3.5 border-l-4 border-l-amber-500">
            <div class="text-[10px] uppercase font-bold text-slate-500 tracking-wider">Owed to Staff (Reimburse)</div>
            <div id="cap-kpi-reimb-owed" class="text-lg font-black text-amber-700 font-mono mt-1">KES 0</div>
            <div id="cap-kpi-reimb-paid" class="text-[10px] text-slate-500 mt-0.5">Reimbursed: KES 0</div>
          </div>
        </div>

        <!-- Equity Shareholding & Profit Realization -->
        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
              <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Capital Contributions &amp; Equity Shares Realization</h3>
              <p class="text-[11px] text-slate-500">Share % is automatically calculated from approved starting investments &amp; capital contributions per staff / investor</p>
            </div>
            <div class="flex flex-wrap gap-1.5">
              <button type="button" onclick="App.openRecordCapitalShortcut('investment')" class="btn btn-primary btn-sm text-[11px]">+ Add Starting Investment</button>
              <button type="button" onclick="App.openRecordCapitalShortcut('product_purchase')" class="btn btn-secondary btn-sm text-[11px]">+ Add Product Purchase</button>
            </div>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-xs border-collapse">
              <thead>
                <tr class="border-b border-slate-200 text-slate-500 uppercase text-[10px] bg-slate-50">
                  <th class="p-2 text-left">Staff / Investor</th>
                  <th class="p-2 text-center">Entries</th>
                  <th class="p-2 text-right">Capital Contributed</th>
                  <th class="p-2 text-left">Equity Share %</th>
                  <th class="p-2 text-right">Realized Profit Share</th>
                </tr>
              </thead>
              <tbody id="acc-shareholders-tbody" class="divide-y divide-slate-100">
                <tr><td colspan="5" class="p-4 text-center text-slate-400">No capital investments recorded yet.</td></tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Staff Reimbursements Payable -->
        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
              <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Staff Reimbursements Payable (Paid by Staff &rarr; Owed by Company)</h3>
              <p class="text-[11px] text-slate-500">Tracks expenses paid out-of-pocket by staff that need to be reimbursed by the company</p>
            </div>
            <button type="button" onclick="App.filterUnreimbursedLedger()" class="btn btn-secondary btn-sm text-[11px]">View Unreimbursed in Ledger</button>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-xs border-collapse">
              <thead>
                <tr class="border-b border-slate-200 text-slate-500 uppercase text-[10px] bg-slate-50">
                  <th class="p-2 text-left">Staff Member</th>
                  <th class="p-2 text-center">Pending Claims</th>
                  <th class="p-2 text-right">Owed by Company</th>
                  <th class="p-2 text-right">Already Reimbursed</th>
                </tr>
              </thead>
              <tbody id="acc-reimbursements-tbody" class="divide-y divide-slate-100">
                <tr><td colspan="4" class="p-4 text-center text-slate-400">No staff reimbursement claims recorded yet.</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- SUBPANEL 4: EXPENSE TYPES MANAGEMENT (Admin & Manager Only) -->
      <div id="acc-panel-types" class="acc-panel hidden space-y-4">
        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200">
            <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Add New Expense Type</h3>
            <p class="text-[11px] text-slate-500">Define custom expense categories mapped to Profit &amp; Loss groups</p>
          </div>

          <form id="accounting-type-form" onsubmit="App.submitExpenseType(event)" class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Expense Type Name <span class="text-rose-500">*</span></label>
              <input type="text" id="new-exp-type-name" required placeholder="e.g. Vehicle Insurance" class="form-control text-xs">
            </div>
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">P&amp;L Category Group</label>
              <select id="new-exp-type-group" class="form-control text-xs">
                <option value="cogs">Direct Cost / COGS</option>
                <option value="marketing">Marketing &amp; Field Ops</option>
                <option value="payroll">Staff &amp; Allowances</option>
                <option value="equipment">Equipment &amp; Maintenance</option>
                <option value="operating" selected>General Operating (OpEx)</option>
                <option value="capital">Capital &amp; Investment (Equity)</option>
              </select>
            </div>
            <div>
              <button type="submit" id="btn-add-exp-type" class="btn btn-primary btn-md w-full">
                + Add Expense Type
              </button>
            </div>
            <div class="sm:col-span-3">
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Description (Optional)</label>
              <input type="text" id="new-exp-type-desc" placeholder="Short description of what expenses belong in this category" class="form-control text-xs">
            </div>
          </form>
        </div>

        <div class="card p-4">
          <div class="pb-3 mb-3 border-b border-slate-200">
            <h3 class="font-bold text-xs uppercase tracking-wide text-slate-900">Configured Expense Types</h3>
            <p class="text-[11px] text-slate-500">Active categories available when recording expenses</p>
          </div>
          <div id="acc-types-list" class="divide-y divide-slate-200 text-xs">
            <div class="py-4 text-center text-slate-400">Loading expense types...</div>
          </div>
        </div>
      </div>
    </section>
  </main>


  <!-- ========================================================
       PAYSTACK M-PESA STK PUSH MODAL (Clean, standard dialog)
       ======================================================== -->
  <div id="mpesa-prompt-modal" class="hidden fixed inset-0 z-[2000] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-sm w-full p-6 text-center shadow-md">
      <div class="w-12 h-12 mx-auto rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 flex items-center justify-center mb-3">
        <svg class="w-6 h-6 stroke-emerald-700 stroke-2 fill-none" viewBox="0 0 24 24"><rect x="5" y="2" width="14" height="20" rx="2" ry="2"></rect><line x1="12" y1="18" x2="12.01" y2="18"></line></svg>
      </div>
      <h3 class="font-bold text-base text-slate-900">M-Pesa Payment Prompt</h3>
      <p class="text-xs text-slate-500 mt-1">Prompting client handset via Safaricom Daraja / Paystack</p>

      <div class="bg-slate-50 border border-slate-200 rounded p-3 my-4 text-xs text-left">
        <div class="flex justify-between py-1">
          <span class="text-slate-500">Phone Number:</span>
          <strong id="mpesa-modal-phone" class="text-slate-900 font-mono">0722123456</strong>
        </div>
        <div class="flex justify-between py-1 border-t border-slate-200">
          <span class="text-slate-500">Amount Payable:</span>
          <strong id="mpesa-modal-amount" class="text-slate-900 font-mono">KES 4,500</strong>
        </div>
      </div>

      <div id="mpesa-modal-status" class="text-xs text-slate-700 py-2 font-medium">
        Waiting for customer to enter PIN on mobile phone...
      </div>

      <div class="mt-4 pt-3 border-t border-slate-200">
        <button type="button" onclick="document.getElementById('mpesa-prompt-modal').classList.add('hidden')" class="btn btn-secondary btn-block btn-md">
          Dismiss Dialog
        </button>
      </div>
    </div>
  </div>


  <!-- ========================================================
       USER PROFILE & ADMIN ACCESS MODAL
       (Triggered by clicking User Profile button in Header)
       ======================================================== -->
  <div id="profile-modal" class="hidden fixed inset-0 z-[2000] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-sm w-full p-5 text-left shadow-xl">
      <!-- Modal Header -->
      <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
        <div>
          <h3 class="font-bold text-sm text-slate-900">User Profile & Account</h3>
          <p class="text-[11px] text-slate-500">Field operations session identity</p>
        </div>
        <button type="button" onclick="App.closeProfileModal()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none cursor-pointer">&times;</button>
      </div>

      <!-- Current User Profile Card -->
      <div class="bg-slate-50 border border-slate-200 rounded p-3.5 mb-3.5 flex items-center gap-3">
        <div id="profile-modal-avatar" class="w-11 h-11 rounded-full bg-slate-900 text-white flex items-center justify-center font-bold text-sm shrink-0 shadow-sm">
          LO
        </div>
        <div class="min-w-0 flex-1">
          <div class="flex items-center gap-1.5 flex-wrap">
            <span id="profile-modal-name" class="font-bold text-xs text-slate-900 truncate">Leoivard Ongule</span>
            <span id="profile-modal-role-badge" class="text-[10px] bg-slate-900 text-white px-1.5 py-0.5 rounded font-bold uppercase shrink-0">App Admin</span>
          </div>
          <div id="profile-modal-email" class="text-[11px] text-slate-600 truncate mt-0.5">leoivardomondi@flowcode.co.ke</div>
          <div id="profile-modal-phone" class="text-[10px] text-slate-500 font-mono mt-0.5">+254112831700</div>
        </div>
      </div>

      <!-- ADMIN AREA ACTION (Visible strictly to App Admin Leoivard Ongule) -->
      <div id="profile-admin-access-block" class="mb-3.5">
        <button type="button" onclick="App.openAdminArea()" class="w-full p-3 rounded bg-slate-900 hover:bg-slate-800 text-white flex items-center justify-between text-left transition shadow cursor-pointer">
          <div class="flex items-center gap-2.5">
            <div class="w-7 h-7 rounded bg-sky-500 text-white flex items-center justify-center shrink-0">
              <svg class="w-4 h-4 fill-none stroke-current stroke-2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
            </div>
            <div>
              <div class="font-bold text-xs text-white">App Administration Area</div>
              <div class="text-[10px] text-slate-300">Configure SMTP, pricing catalog, staff & database</div>
            </div>
          </div>
          <span class="text-[10px] font-bold bg-sky-600 text-white px-2 py-0.5 rounded uppercase">Open &rarr;</span>
        </button>
      </div>

      <!-- ADMIN-ONLY TOOLS: Active Role Switcher & Data Mode -->
      <div id="profile-admin-tools" class="pt-2 border-t border-slate-200 mb-3" style="display:none">
        <div class="flex items-center justify-between mb-1.5">
          <div class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide">Data Mode (Admin Only)</div>
          <span id="profile-data-mode-label" class="text-[10px] font-bold px-2 py-0.5 rounded">PRODUCTION DATA</span>
        </div>
        <div class="grid grid-cols-2 gap-1.5 mb-1.5">
          <button type="button" id="btn-mode-production" onclick="App.setDataMode('production')" class="p-2 rounded border text-[11px] font-bold cursor-pointer">Production Data</button>
          <button type="button" id="btn-mode-demo" onclick="App.setDataMode('demo')" class="p-2 rounded border text-[11px] font-bold cursor-pointer">Demo Data</button>
        </div>
        <button type="button" onclick="App.resetDemoData()" class="text-[10px] text-slate-500 hover:underline mb-3 cursor-pointer">Reset demo dataset</button>

        <div class="flex items-center justify-between mb-1.5">
          <div class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide">Financial Records Edit Lock</div>
          <span id="profile-fin-lock-label" class="text-[10px] font-bold px-2 py-0.5 rounded bg-slate-200 text-slate-800">LOCKED</span>
        </div>
        <button type="button" onclick="App.toggleFinancialLock()" class="fin-lock-toggle-btn w-full p-2 mb-3 rounded border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 text-[11px] font-bold cursor-pointer">Unlock Financial Records</button>

        <div class="flex items-center justify-between mb-1.5">
          <div class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide">Switch Active Role (Admin Only)</div>
          <span id="profile-active-role-label" class="text-[10px] font-bold text-sky-800">ADMIN</span>
        </div>
        <div class="grid grid-cols-2 gap-1.5">
          <button type="button" data-role="admin" onclick="App.switchRoleAccount('admin')" class="role-switch-btn p-2 rounded border text-[11px] font-semibold cursor-pointer">Admin</button>
          <button type="button" data-role="manager" onclick="App.switchRoleAccount('manager')" class="role-switch-btn p-2 rounded border text-[11px] font-semibold cursor-pointer">Manager</button>
          <button type="button" data-role="marketer" onclick="App.switchRoleAccount('marketer')" class="role-switch-btn p-2 rounded border text-[11px] font-semibold cursor-pointer">Marketer</button>
          <button type="button" data-role="installer" onclick="App.switchRoleAccount('installer')" class="role-switch-btn p-2 rounded border text-[11px] font-semibold cursor-pointer">Installer</button>
          <button type="button" data-role="marketer_installer" onclick="App.switchRoleAccount('marketer_installer')" class="role-switch-btn col-span-2 p-2 rounded border text-[11px] font-semibold cursor-pointer">Marketer + Installer (Both)</button>
        </div>
        <p class="text-[10px] text-slate-400 mt-1">Previews staff views using your own admin account. Referrers do not have app access.</p>
      </div>

      <div class="pt-2 border-t border-slate-200">
        <button type="button" onclick="App.openAppsLauncher(); App.closeProfileModal();" class="w-full py-2 px-3 rounded border border-slate-300 bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-semibold flex items-center justify-center gap-2 transition cursor-pointer mb-3">
          <svg class="w-4 h-4 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24">
            <rect x="3" y="3" width="5" height="5" rx="1"></rect>
            <rect x="10" y="3" width="5" height="5" rx="1"></rect>
            <rect x="17" y="3" width="5" height="5" rx="1"></rect>
            <rect x="3" y="10" width="5" height="5" rx="1"></rect>
            <rect x="10" y="10" width="5" height="5" rx="1"></rect>
            <rect x="17" y="10" width="5" height="5" rx="1"></rect>
            <rect x="3" y="17" width="5" height="5" rx="1"></rect>
            <rect x="10" y="17" width="5" height="5" rx="1"></rect>
            <rect x="17" y="17" width="5" height="5" rx="1"></rect>
          </svg>
          <span>Open Apps Launcher</span>
        </button>
      </div>

      <div class="flex items-center gap-2">
        <button type="button" onclick="App.closeProfileModal()" class="btn btn-secondary flex-1 btn-md">
          Close
        </button>
        <button type="button" onclick="App.signOut()" class="btn btn-secondary text-rose-700 hover:bg-rose-50 border-rose-200 btn-md shrink-0">
          Sign Out
        </button>
      </div>
    </div>
  </div>


  <!-- ========================================================
       SIGN IN MODAL
       ======================================================== -->
  <div id="auth-login-modal" class="hidden fixed inset-0 z-[2100] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-sm w-full p-5 text-left shadow-2xl">
      <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
        <div>
          <h3 class="font-bold text-sm text-slate-900">Sign In to LaserTag Pro</h3>
          <p class="text-[11px] text-slate-500">Access active modules & field operations</p>
        </div>
        <button type="button" onclick="App.closeSignInModal()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none cursor-pointer">&times;</button>
      </div>

      <form id="auth-login-form" onsubmit="App.submitLogin(event)" class="space-y-3 mb-3">
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Email Address</label>
          <input type="email" id="login-email" required placeholder="you@example.com" class="form-control text-xs">
        </div>

        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Password</label>
          <input type="password" id="login-password" required placeholder="Enter account password" class="form-control text-xs">
        </div>

        <button type="submit" id="btn-submit-login" class="btn btn-primary btn-block btn-md">
          <span>Sign In &rarr;</span>
        </button>
      </form>

      <div class="mt-3 pt-2.5 border-t border-slate-200 text-center">
        <span class="text-[11px] text-slate-500">Don't have an account? </span>
        <a href="javascript:void(0)" onclick="App.openRegisterModal(); App.closeSignInModal();" class="text-[11px] font-bold text-sky-700 hover:underline">
          Request Referrer Access &rarr;
        </a>
      </div>
    </div>
  </div>


  <!-- ========================================================
       APPS & MODULES LAUNCHER MODAL
       ======================================================== -->
  <div id="apps-launcher-modal" class="hidden fixed inset-0 z-[2000] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-xl w-full p-5 text-left shadow-2xl flex flex-col max-h-[90vh]">
      <!-- Modal Header -->
      <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
        <div class="flex items-center gap-2.5">
          <div class="w-8 h-8 rounded bg-slate-900 text-sky-400 flex items-center justify-center shrink-0">
            <svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24">
              <rect x="3" y="3" width="5" height="5" rx="1"></rect>
              <rect x="10" y="3" width="5" height="5" rx="1"></rect>
              <rect x="17" y="3" width="5" height="5" rx="1"></rect>
              <rect x="3" y="10" width="5" height="5" rx="1"></rect>
              <rect x="10" y="10" width="5" height="5" rx="1"></rect>
              <rect x="17" y="10" width="5" height="5" rx="1"></rect>
              <rect x="3" y="17" width="5" height="5" rx="1"></rect>
              <rect x="10" y="17" width="5" height="5" rx="1"></rect>
              <rect x="17" y="17" width="5" height="5" rx="1"></rect>
            </svg>
          </div>
          <div>
            <h3 class="font-bold text-sm text-slate-900">LaserTag Pro Apps & Modules</h3>
            <p class="text-[11px] text-slate-500">Application drawer for field operations</p>
          </div>
        </div>
        <button type="button" onclick="App.closeAppsLauncher()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none cursor-pointer">&times;</button>
      </div>

      <!-- Apps Grid Container -->
      <div id="apps-launcher-grid" class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 overflow-y-auto pr-1 flex-1 py-1">
        <!-- Rendered dynamically by App.renderAppsLauncher() -->
      </div>

      <!-- Launcher Footer -->
      <div id="apps-launcher-admin-footer" class="pt-3 mt-3 border-t border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div class="text-[11px] text-slate-500 truncate">
          Current User: <strong id="apps-launcher-username" class="text-slate-900">Leoivard Ongule</strong>
        </div>
        <div class="flex items-center gap-2 self-end sm:self-auto">
          <button type="button" onclick="App.openAdminArea(); App.switchAdminSubTab('users'); App.closeAppsLauncher();" id="btn-launcher-admin-config" class="btn btn-secondary btn-sm text-[11px] py-1 px-2.5">
            <span>Configure User Apps &rarr;</span>
          </button>
          <button type="button" onclick="App.closeAppsLauncher()" class="btn btn-primary btn-sm text-[11px] py-1 px-3">
            <span>Close</span>
          </button>
        </div>
      </div>
    </div>
  </div>


  <!-- ========================================================
       ADMIN USER ACCESS, ROLES & MULTIPLE AREAS MANAGER MODAL
       ======================================================== -->
  <div id="user-modules-modal" class="hidden fixed inset-0 z-[2200] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-2xl w-full p-5 text-left shadow-2xl flex flex-col max-h-[92vh]">
      <!-- Header -->
      <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
        <div>
          <div class="flex items-center gap-2">
            <h3 class="font-bold text-sm text-slate-900">Manage User Access, Roles &amp; Areas</h3>
          </div>
          <p class="text-[11px] text-slate-500">Switch roles (Marketer, Installer, or Both), add/remove app areas, and assign multiple territory areas</p>
        </div>
        <button type="button" onclick="App.closeUserModulesModal()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none cursor-pointer">&times;</button>
      </div>

      <!-- Scrollable Body -->
      <div class="overflow-y-auto pr-1 flex-1 space-y-4">
        <!-- Selected User Info & Account Details -->
        <div class="bg-slate-50 border border-slate-200 rounded-lg p-3 space-y-2.5">
          <div class="flex items-center justify-between gap-2">
            <div>
              <div class="font-bold text-xs text-slate-900" id="mod-modal-user-name">Staff Member</div>
              <div class="text-[11px] text-slate-500 font-mono" id="mod-modal-user-email">email@flowcode.co.ke</div>
            </div>
            <div id="mod-modal-user-role-badge"></div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 pt-2 border-t border-slate-200">
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Full Name</label>
              <input type="text" id="mod-edit-name" class="form-control text-xs">
            </div>
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Phone / M-Pesa</label>
              <input type="tel" id="mod-edit-phone" class="form-control text-xs font-mono">
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Staff Role</label>
              <select id="mod-edit-role" onchange="App.onModalRoleSelectChange(this.value)" class="form-control text-xs">
                <option value="marketer">Marketer</option>
                <option value="installer">Installer</option>
                <option value="marketer_installer">Marketer + Installer (Both)</option>
                <option value="manager">Manager</option>
                <option value="admin">App Admin</option>
              </select>
            </div>
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Account Status</label>
              <select id="mod-edit-status" class="form-control text-xs">
                <option value="active">Active</option>
                <option value="pending_approval">Pending Approval</option>
                <option value="suspended">Suspended</option>
              </select>
            </div>
            <div>
              <label class="block text-[11px] font-semibold text-slate-700 mb-1">Reset Password (Optional)</label>
              <input type="password" id="mod-edit-password" placeholder="Leave blank to keep" minlength="6" class="form-control text-xs">
            </div>
          </div>

          <!-- One-Click Role Presets -->
          <div class="pt-2 border-t border-slate-200">
            <div class="text-[10px] font-bold uppercase text-slate-500 mb-1.5">Quick Role &amp; App Presets</div>
            <div class="flex flex-wrap gap-1.5">
              <button type="button" onclick="App.applyUserAccessPreset('marketer')" class="btn btn-secondary btn-sm text-[11px] py-1 px-2.5">Marketer Only</button>
              <button type="button" onclick="App.applyUserAccessPreset('installer')" class="btn btn-secondary btn-sm text-[11px] py-1 px-2.5">Installer Only</button>
              <button type="button" onclick="App.applyUserAccessPreset('marketer_installer')" class="btn btn-primary btn-sm text-[11px] py-1 px-2.5">Both (Marketer + Installer)</button>
              <button type="button" onclick="App.applyUserAccessPreset('manager')" class="btn btn-secondary btn-sm text-[11px] py-1 px-2.5">Manager</button>
            </div>
          </div>
        </div>

        <!-- Section 2: App Areas / Modules -->
        <div class="border border-slate-200 rounded-lg p-3">
          <div class="flex items-center justify-between mb-2 text-xs">
            <span class="text-slate-800 font-bold text-[11px] uppercase tracking-wide" id="mod-modal-modules-heading">App Areas &amp; Modules (9)</span>
            <div class="flex items-center gap-2 text-[11px]">
              <button type="button" onclick="App.toggleAllModuleCheckboxes(true)" class="text-sky-700 hover:underline cursor-pointer">Select All</button>
              <span class="text-slate-300">|</span>
              <button type="button" onclick="App.toggleAllModuleCheckboxes(false)" class="text-slate-500 hover:underline cursor-pointer">Clear All</button>
              <span class="text-slate-300">|</span>
              <button type="button" onclick="App.resetModulesToRoleDefault()" class="text-indigo-700 hover:underline cursor-pointer">Role Default</button>
            </div>
          </div>
          <div id="user-modules-checkboxes-container" class="grid grid-cols-1 sm:grid-cols-2 gap-2">
            <!-- Rendered dynamically -->
          </div>
        </div>

        <!-- Section 3: Multiple Territory Areas / Counties Access -->
        <div id="mod-territory-areas-section" class="border border-slate-200 rounded-lg p-3 bg-slate-50/60">
          <div class="flex items-center justify-between gap-2 mb-1.5">
            <div>
              <span class="text-slate-800 font-bold text-[11px] uppercase tracking-wide">Assigned Territory Areas / Counties</span>
              <p class="text-[11px] text-slate-500">Add or remove multiple counties/areas this user can access. Leave empty for unrestricted access to all areas.</p>
            </div>
            <button type="button" onclick="App.clearUserAssignedAreas()" class="btn btn-secondary btn-sm text-[11px] py-1 px-2 shrink-0">Allow All Areas</button>
          </div>

          <div id="mod-assigned-areas-pills" class="flex flex-wrap gap-1.5 my-2 min-h-[28px]">
            <!-- Dynamic removable area pills -->
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-2 border-t border-slate-200">
            <div class="flex gap-1.5">
              <select id="mod-area-picker" class="form-control text-xs flex-1">
                <option value="">-- Select County or Marked Area --</option>
              </select>
              <button type="button" onclick="App.addSelectedAreaToUserModal()" class="btn btn-primary btn-sm text-[11px] shrink-0">+ Add</button>
            </div>
            <div class="flex gap-1.5">
              <input type="text" id="mod-custom-area-input" placeholder="Or type custom area/town..." class="form-control text-xs flex-1">
              <button type="button" onclick="App.addCustomAreaToUserModal()" class="btn btn-secondary btn-sm text-[11px] shrink-0">+ Add Area</button>
            </div>
          </div>
        </div>
      </div>

      <!-- Modal Footer -->
      <div class="pt-3 mt-3 border-t border-slate-200 flex items-center justify-end gap-2">
        <button type="button" onclick="App.closeUserModulesModal()" class="btn btn-secondary btn-sm">
          Cancel
        </button>
        <button type="button" onclick="App.saveUserModules()" id="btn-save-user-modules" class="btn btn-primary btn-sm">
          <svg class="w-4 h-4 stroke-white stroke-2 fill-none" viewBox="0 0 24 24"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
          <span>Save User Access &amp; Areas</span>
        </button>
      </div>
    </div>
  </div>


  <!-- ========================================================
       REGISTER M-PESA PAYMENT ON BOOKED ORDER MODAL (M-Pesa ONLY)
       ======================================================== -->
  <div id="register-payment-modal" class="hidden fixed inset-0 z-[2150] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-md w-full p-5 text-left shadow-2xl max-h-[92vh] overflow-y-auto">
      <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
        <div>
          <h3 class="font-bold text-sm text-slate-900">Register M-Pesa Payment</h3>
          <p id="reg-pay-booking-subtitle" class="text-[11px] text-slate-500">Booking details</p>
        </div>
        <button type="button" onclick="App.closeRegisterPaymentModal()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none cursor-pointer">&times;</button>
      </div>

      <!-- Official M-Pesa Pochi La Biashara Details -->
      <div class="bg-emerald-50 border border-emerald-300 rounded-lg p-3 mb-3.5 text-xs text-emerald-950">
        <div class="flex items-center justify-between gap-2 mb-1">
          <span class="font-extrabold uppercase tracking-wide text-emerald-900 text-[11px]">M-PESA ONLY &mdash; Pochi La Biashara</span>
          <button type="button" onclick="App.copyPochiNumber(this)" class="text-[10px] font-bold bg-white border border-emerald-300 text-emerald-800 px-2 py-0.5 rounded hover:bg-emerald-100 cursor-pointer">Copy 0112831700</button>
        </div>
        <div class="font-mono font-black text-base text-emerald-800 tracking-wider">0112831700</div>
        <div class="text-xs font-bold text-slate-900">Name: LEOIVARD ONGULE</div>
        <div class="text-[11px] text-emerald-900 mt-1.5 leading-snug">
          <strong>Cash Paid?</strong> Deposit the cash to M-Pesa and send it to <strong>M-PESA POCHI LA BIASHARA: 0112831700 (LEOIVARD ONGULE)</strong>, then paste the full M-Pesa confirmation SMS below.
        </div>
      </div>

      <form id="register-payment-form" onsubmit="App.submitRegisterPayment(event)" class="space-y-3">
        <input type="hidden" id="reg-pay-booking-id" value="">

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Payee Name *</label>
            <input type="text" id="reg-pay-name" required placeholder="e.g. Brian Kiprop" class="form-control text-xs">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Payee M-Pesa Number *</label>
            <input type="tel" id="reg-pay-phone" required placeholder="e.g. 0712 345 678" class="form-control text-xs font-mono">
          </div>
        </div>

        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Amount Paid (KES) *</label>
            <input type="number" id="reg-pay-amount" required min="1" step="1" class="form-control text-xs font-mono font-bold">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Payment Method</label>
            <input type="text" readonly value="M-Pesa ONLY" class="form-control text-xs font-bold bg-emerald-50 text-emerald-900 border-emerald-200">
          </div>
        </div>

        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Full M-Pesa Confirmation Message *</label>
          <textarea id="reg-pay-message" required rows="4" class="form-control text-xs font-mono" placeholder="Paste the FULL M-Pesa confirmation SMS showing sender, e.g. UB48KLM92Q Confirmed. You have received Ksh3,000.00 from BRIAN KIPROP 0712345678 on 28/11/26 at 3:45 PM..."></textarea>
          <div id="reg-pay-analysis"></div>
        </div>

        <div class="flex items-center gap-2 pt-1">
          <button type="button" onclick="App.closeRegisterPaymentModal()" class="btn btn-secondary btn-md flex-1">Cancel</button>
          <button type="submit" id="btn-submit-reg-payment" class="btn btn-success btn-md flex-1">Submit for Approval</button>
        </div>
      </form>
    </div>
  </div>

  <!-- ========================================================
       NEW USER SIGN-UP MODAL (DEFAULT ROLE: REFERRER)
       (Admin receives instant email alert on registration)
       ======================================================== -->
  <div id="register-modal" class="hidden fixed inset-0 z-[2100] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-sm w-full p-5 text-left shadow-2xl">
      <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
        <div>
          <h3 class="font-bold text-sm text-slate-900">Staff Access Request</h3>
          <p class="text-[11px] text-slate-500">Request a field staff account (Admin approval required)</p>
        </div>
        <button type="button" onclick="App.closeRegisterModal()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none cursor-pointer">&times;</button>
      </div>

      <div class="p-2.5 mb-3 bg-amber-50 border border-amber-200 rounded text-[11px] text-amber-900 leading-snug">
        <strong>Staff Only:</strong> Referrers do <strong>not</strong> have login access into this app. New staff requests must be <strong>approved by App Admin</strong> before signing in.
      </div>

      <form id="public-register-form" onsubmit="App.submitPublicRegistration(event)" class="space-y-3">
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Your Full Name</label>
          <input type="text" id="reg-name" required placeholder="e.g. Wilson Otieno" class="form-control text-xs">
        </div>

        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Email Address</label>
          <input type="email" id="reg-email" required placeholder="e.g. wilson@gmail.com" class="form-control text-xs">
        </div>

        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">M-Pesa Number (for commission payouts) *</label>
          <input type="tel" id="reg-phone" required pattern="[0-9+ ]{9,15}" placeholder="e.g. 0722123456" class="form-control text-xs">
        </div>

        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Create Password (Min 6 characters)</label>
          <input type="password" id="reg-password" required minlength="6" placeholder="Choose a secure password" class="form-control text-xs">
        </div>

        <div class="pt-2">
          <button type="submit" id="btn-submit-register" class="btn btn-primary btn-block btn-md">
            <span>Submit Staff Access Request &rarr;</span>
          </button>
        </div>
      </form>

      <div class="mt-3 pt-2.5 border-t border-slate-200 text-center">
        <span class="text-[11px] text-slate-500">Already have an account? </span>
        <a href="javascript:void(0)" onclick="App.openSignInModal(); App.closeRegisterModal();" class="text-[11px] font-bold text-sky-700 hover:underline cursor-pointer">
          Sign In &rarr;
        </a>
      </div>
    </div>
  </div>


  <!-- ========================================================
       BOTTOM APP NAVIGATION (Standard solid white bar)
       Hidden for guests/unauthenticated visitors until signed in
       ======================================================== -->
  <nav id="bottom-app-nav" aria-label="Main navigation" class="bottom-nav no-print <?php echo !$isAuthenticated ? 'hidden' : ''; ?>" <?php echo !$isAuthenticated ? 'style="display:none !important;"' : ''; ?>>
    <button type="button" class="bottom-nav-item" data-view="home" data-mobile-dock>
      <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
      <span>Apps</span>
    </button>
    <button type="button" id="nav-sales-tab" class="bottom-nav-item <?php echo $hasInitMod('app_sales') ? '' : 'hidden'; ?>" <?php echo $hasInitMod('app_sales') ? '' : 'hidden style="display:none !important;"'; ?> data-view="sales" data-mobile-dock>
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4h2l3 11h10l3-8H6"/><circle cx="9" cy="20" r="1"/><circle cx="18" cy="20" r="1"/></svg>
      <span>Sales</span>
    </button>
    <button type="button" id="nav-invoices-tab" class="bottom-nav-item hidden" data-view="invoices" data-mobile-dock hidden>
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h9l4 4v14H6zM14 3v5h5M9 12h7m-7 4h7"/></svg>
      <span>Invoices</span>
    </button>
    <button type="button" id="nav-projects-tab" class="bottom-nav-item hidden" data-view="projects" data-mobile-dock hidden>
      <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="3"/><path d="M3 9h18m-12 0v11m6-11v11"/></svg>
      <span>Projects</span>
    </button>
    <button type="button" id="nav-map-tab" class="bottom-nav-item <?php echo $hasInitMod('app_map') ? '' : 'hidden'; ?>" <?php echo $hasInitMod('app_map') ? '' : 'hidden style="display:none !important;"'; ?> data-view="map" data-mobile-dock>
      <svg class="w-5 h-5 fill-none stroke-current stroke-2" viewBox="0 0 24 24"><polygon points="1 6 1 22 8 18 16 22 23 18 23 2 16 6 8 2 1 6"></polygon><line x1="8" y1="2" x2="8" y2="18"></line><line x1="16" y1="6" x2="16" y2="22"></line></svg>
      <span>Map</span>
    </button>

    <button type="button" id="nav-pin-tab" class="bottom-nav-item <?php echo $hasInitMod('app_pins') ? '' : 'hidden'; ?>" <?php echo $hasInitMod('app_pins') ? '' : 'hidden style="display:none !important;"'; ?> data-view="pin">
      <svg class="w-5 h-5 fill-none stroke-current stroke-2" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7z"></path><circle cx="12" cy="9" r="2.5"></circle></svg>
      <span>Pin Visit</span>
    </button>

    <button type="button" id="nav-jobs-tab" class="bottom-nav-item <?php echo $hasInitMod('app_jobs') ? '' : 'hidden'; ?>" <?php echo $hasInitMod('app_jobs') ? '' : 'hidden style="display:none !important;"'; ?> data-view="jobs" data-mobile-dock>
      <svg class="w-5 h-5 fill-none stroke-current stroke-2" viewBox="0 0 24 24"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"></path></svg>
      <span>Jobs</span>
    </button>

    <button type="button" id="nav-referrals-tab" class="bottom-nav-item <?php echo $hasInitMod('app_referrals') ? '' : 'hidden'; ?>" <?php echo $hasInitMod('app_referrals') ? '' : 'hidden style="display:none !important;"'; ?> data-view="referrals">
      <svg class="w-5 h-5 fill-none stroke-current stroke-2" viewBox="0 0 24 24"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
      <span>Referrals</span>
    </button>

    <button type="button" id="nav-receipt-tab" class="bottom-nav-item <?php echo $hasInitMod('app_receipts') ? '' : 'hidden'; ?>" <?php echo $hasInitMod('app_receipts') ? '' : 'hidden style="display:none !important;"'; ?> data-view="receipt">
      <svg class="w-5 h-5 fill-none stroke-current stroke-2" viewBox="0 0 24 24"><polyline points="6 9 6 2 18 2 18 9"></polyline><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect></svg>
      <span>Receipt</span>
    </button>

    <button type="button" id="nav-manager-tab" class="bottom-nav-item <?php echo $hasInitMod('app_dashboard') ? '' : 'hidden'; ?>" <?php echo $hasInitMod('app_dashboard') ? '' : 'hidden style="display:none !important;"'; ?> data-view="manager">
      <svg class="w-5 h-5 fill-none stroke-current stroke-2" viewBox="0 0 24 24"><line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line></svg>
      <span>Dashboard</span>
    </button>

    <button type="button" id="nav-accounting-tab" class="bottom-nav-item <?php echo $hasInitMod('app_accounting') ? '' : 'hidden'; ?>" <?php echo $hasInitMod('app_accounting') ? '' : 'hidden style="display:none !important;"'; ?> data-view="accounting">
      <svg class="w-5 h-5 fill-none stroke-current stroke-2" viewBox="0 0 24 24"><line x1="12" y1="1" x2="12" y2="23"></line><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path></svg>
      <span>Accounts</span>
    </button>
  </nav>

  <!-- ========================================================
       EDIT PINNED LOCATION MODAL (Logs All Changes)
       ======================================================== -->
  <div id="edit-location-modal" class="hidden fixed inset-0 z-[2150] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-md w-full p-5 text-left shadow-2xl max-h-[92vh] overflow-y-auto">
      <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
        <div>
          <h3 class="font-bold text-sm text-slate-900">Edit Pinned Location</h3>
          <p class="text-[11px] text-slate-500">All field changes are permanently saved to the audit log</p>
        </div>
        <button type="button" onclick="App.closeEditLocationModal()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none cursor-pointer">&times;</button>
      </div>
      <form id="edit-location-form" onsubmit="App.submitEditLocation(event)" class="space-y-2.5">
        <input type="hidden" id="edit-loc-id">
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Business Name *</label>
          <input type="text" id="edit-loc-name" required class="form-control text-xs">
        </div>
        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Category</label>
            <select id="edit-loc-category" class="form-control text-xs">
              <option value="car_wash">Car Wash</option>
              <option value="auto_garage">Auto Garage</option>
              <option value="filling_station">Filling Station</option>
              <option value="spare_parts">Spare Parts</option>
              <option value="other">Other</option>
            </select>
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">County *</label>
            <input type="text" id="edit-loc-county" required class="form-control text-xs">
          </div>
        </div>
        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Sub-County</label>
            <input type="text" id="edit-loc-subcounty" class="form-control text-xs">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Area / Landmark</label>
            <input type="text" id="edit-loc-area" class="form-control text-xs">
          </div>
        </div>
        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Contact / Referrer Name</label>
            <input type="text" id="edit-loc-contact" class="form-control text-xs">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Referrer M-Pesa Number *</label>
            <input type="tel" id="edit-loc-phone" required class="form-control text-xs font-mono">
          </div>
        </div>
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Notes</label>
          <textarea id="edit-loc-notes" rows="2" class="form-control text-xs"></textarea>
        </div>
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Reason for Edit (Logged)</label>
          <input type="text" id="edit-loc-reason" placeholder="e.g. Updated referrer M-Pesa number" class="form-control text-xs">
        </div>
        <div class="flex gap-2 pt-2">
          <button type="button" onclick="App.closeEditLocationModal()" class="btn btn-secondary btn-md flex-1">Cancel</button>
          <button type="submit" id="btn-save-edit-loc" class="btn btn-primary btn-md flex-1">Save &amp; Log Changes</button>
        </div>
      </form>
    </div>
  </div>

  <!-- ========================================================
       EDIT QUOTATION / BOOKING & SERVICES MODAL (Logs All Changes)
       ======================================================== -->
  <div id="edit-booking-modal" class="hidden fixed inset-0 z-[2150] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-xl w-full p-5 text-left shadow-2xl max-h-[92vh] overflow-y-auto">
      <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
        <div>
          <h3 id="edit-bk-modal-title" class="font-bold text-sm text-slate-900">Edit Quotation &amp; Services</h3>
          <p id="edit-bk-subtitle" class="text-[11px] text-slate-500">All edits are logged to audit trail</p>
        </div>
        <button type="button" onclick="App.closeEditBookingModal()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none cursor-pointer">&times;</button>
      </div>

      <div id="edit-bk-lock-banner" class="hidden rounded-lg p-2.5 mb-3 text-xs border"></div>

      <form id="edit-booking-form" onsubmit="App.submitEditBooking(event)" class="space-y-3">
        <input type="hidden" id="edit-bk-id">
        <input type="hidden" id="edit-bk-is-locked" value="0">

        <!-- Quotation Services Editor (Add / Edit / Remove Services) -->
        <div id="edit-bk-services-section" class="border border-slate-200 rounded-lg p-3 bg-slate-50">
          <div class="flex items-center justify-between gap-2 mb-2">
            <span class="text-xs font-bold text-slate-900 uppercase tracking-wide">Services on Document</span>
            <span id="edit-bk-services-badge" class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-indigo-100 text-indigo-800 border border-indigo-200">Editable Quotation</span>
          </div>

          <div id="edit-bk-services-list" class="space-y-2 mb-2.5">
            <!-- Dynamic line items rendered by JS -->
          </div>

          <div id="edit-bk-add-service-controls" class="pt-2 border-t border-slate-200 flex flex-col sm:flex-row gap-2">
            <select id="edit-bk-catalog-select" class="form-control text-xs flex-1">
              <option value="">-- Choose service from catalog --</option>
            </select>
            <div class="flex gap-1.5 shrink-0">
              <button type="button" onclick="App.addCatalogServiceToEditModal()" class="btn btn-primary btn-sm text-[11px]">+ Add Service</button>
              <button type="button" onclick="App.addCustomServiceToEditModal()" class="btn btn-secondary btn-sm text-[11px]">+ Custom</button>
            </div>
          </div>

          <div class="mt-2.5 pt-2 border-t border-slate-200 grid grid-cols-3 gap-2 text-[11px]">
            <div class="bg-white rounded border border-slate-200 p-2">
              <div class="text-slate-500">Subtotal</div>
              <div id="edit-bk-subtotal-display" class="font-mono font-bold text-slate-900">KES 0</div>
            </div>
            <div class="bg-white rounded border border-slate-200 p-2">
              <div class="text-slate-500">Net Total</div>
              <div id="edit-bk-net-display" class="font-mono font-bold text-emerald-700">KES 0</div>
            </div>
            <div class="bg-white rounded border border-slate-200 p-2">
              <div class="text-slate-500">Balance Due</div>
              <div id="edit-bk-balance-display" class="font-mono font-bold text-amber-700">KES 0</div>
            </div>
          </div>
        </div>

        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Client Name *</label>
            <input type="text" id="edit-bk-name" required class="form-control text-xs">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Client Phone *</label>
            <input type="tel" id="edit-bk-phone" required class="form-control text-xs font-mono">
          </div>
        </div>
        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Vehicle Reg *</label>
            <input type="text" id="edit-bk-reg" required class="form-control text-xs font-mono uppercase">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Make &amp; Model (Optional)</label>
            <input type="text" id="edit-bk-model" class="form-control text-xs">
          </div>
        </div>
        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Vehicle Color</label>
            <input type="text" id="edit-bk-color" class="form-control text-xs">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Referrer M-Pesa Number</label>
            <input type="tel" id="edit-bk-ref-mpesa" class="form-control text-xs font-mono">
          </div>
        </div>
        <div class="grid grid-cols-3 gap-2">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Date</label>
            <input type="date" id="edit-bk-date" class="form-control text-xs">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Time</label>
            <input type="time" id="edit-bk-time" class="form-control text-xs">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Discount (KES)</label>
            <input type="number" id="edit-bk-discount" min="0" oninput="App.recalcEditBookingTotals()" class="form-control text-xs font-mono">
          </div>
        </div>
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Notes</label>
          <textarea id="edit-bk-notes" rows="2" class="form-control text-xs"></textarea>
        </div>
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Reason for Edit (Logged)</label>
          <input type="text" id="edit-bk-reason" placeholder="e.g. Added Tyres Laser Marking to quotation / updated client phone" class="form-control text-xs">
        </div>
        <div class="flex gap-2 pt-2">
          <button type="button" onclick="App.closeEditBookingModal()" class="btn btn-secondary btn-md flex-1">Cancel</button>
          <button type="submit" id="btn-save-edit-bk" class="btn btn-primary btn-md flex-1">Save &amp; Log Changes</button>
        </div>
      </form>
    </div>
  </div>

  <!-- ========================================================
       EDIT PAYMENT MODAL (M-Pesa ONLY, Logs All Changes)
       ======================================================== -->
  <div id="edit-payment-modal" class="hidden fixed inset-0 z-[2150] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-md w-full p-5 text-left shadow-2xl max-h-[92vh] overflow-y-auto">
      <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
        <div>
          <h3 class="font-bold text-sm text-slate-900">Edit M-Pesa Payment</h3>
          <p id="edit-pay-subtitle" class="text-[11px] text-slate-500">All payment edits are logged in the audit trail</p>
        </div>
        <button type="button" onclick="App.closeEditPaymentModal()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none cursor-pointer">&times;</button>
      </div>
      <div class="bg-emerald-50 border border-emerald-200 rounded p-2.5 mb-3 text-[11px] text-emerald-950">
        <strong>M-PESA POCHI LA BIASHARA:</strong> <span class="font-mono font-bold">0112831700</span> &mdash; <strong>LEOIVARD ONGULE</strong> (M-Pesa ONLY)
      </div>
      <form id="edit-payment-form" onsubmit="App.submitEditPayment(event)" class="space-y-2.5">
        <input type="hidden" id="edit-pay-id">
        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Payee Name *</label>
            <input type="text" id="edit-pay-name" required class="form-control text-xs">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Payee M-Pesa Number *</label>
            <input type="tel" id="edit-pay-phone" required class="form-control text-xs font-mono">
          </div>
        </div>
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Amount Paid (KES) *</label>
          <input type="number" id="edit-pay-amount" required min="1" class="form-control text-xs font-mono font-bold">
        </div>
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Full M-Pesa Confirmation Message *</label>
          <textarea id="edit-pay-message" required rows="4" class="form-control text-xs font-mono" placeholder="Paste the FULL M-Pesa confirmation SMS showing sender..."></textarea>
        </div>
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Reason for Payment Edit (Logged) *</label>
          <input type="text" id="edit-pay-reason" required placeholder="e.g. Corrected amount or replaced wrong SMS" class="form-control text-xs">
        </div>
        <div class="flex gap-2 pt-2">
          <button type="button" onclick="App.closeEditPaymentModal()" class="btn btn-secondary btn-md flex-1">Cancel</button>
          <button type="submit" id="btn-save-edit-pay" class="btn btn-primary btn-md flex-1">Save &amp; Log Payment</button>
        </div>
      </form>
    </div>
  </div>

  <!-- ========================================================
       EDIT EXPENSE MODAL (Requires Admin Financial Unlock + Audit Log)
       ======================================================== -->
  <div id="edit-expense-modal" class="hidden fixed inset-0 z-[2150] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-md w-full p-5 text-left shadow-2xl max-h-[92vh] overflow-y-auto">
      <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
        <div>
          <h3 class="font-bold text-sm text-slate-900">Edit Expense Record</h3>
          <p id="edit-exp-subtitle" class="text-[11px] text-slate-500">All financial edits are recorded in the audit log</p>
        </div>
        <button type="button" onclick="App.closeEditExpenseModal()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none cursor-pointer">&times;</button>
      </div>
      <form id="edit-expense-form" onsubmit="App.submitEditExpense(event)" class="space-y-2.5">
        <input type="hidden" id="edit-exp-id">
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Expense / Investment Category *</label>
          <select id="edit-exp-type" required class="form-control text-xs"></select>
        </div>
        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Entry Classification</label>
            <select id="edit-exp-entry-kind" class="form-control text-xs">
              <option value="expense">Business Expense</option>
              <option value="investment">Starting Investment / Capital</option>
              <option value="product_purchase">Product / Stock Purchase</option>
            </select>
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Paid By</label>
            <select id="edit-exp-paid-by-type" class="form-control text-xs">
              <option value="company">Paid by Company</option>
              <option value="staff_reimburse">Staff Paid (To Reimburse)</option>
              <option value="staff_capital">Staff Paid (Capital / Shares)</option>
            </select>
          </div>
        </div>
        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Staff Who Paid</label>
            <select id="edit-exp-staff-id" class="form-control text-xs">
              <option value="">-- Select Staff --</option>
            </select>
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Or Custom Name</label>
            <input type="text" id="edit-exp-staff-custom" placeholder="Optional" class="form-control text-xs">
          </div>
        </div>
        <label class="inline-flex items-center gap-2 text-xs font-semibold text-indigo-900 cursor-pointer">
          <input type="checkbox" id="edit-exp-is-capital" class="rounded border-indigo-400 text-indigo-600 focus:ring-0">
          <span>Counts toward Equity / Capital Shares</span>
        </label>
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">M-Pesa Confirmation Message</label>
          <textarea id="edit-exp-mpesa-msg" rows="2" oninput="App.onExpenseMpesaInput('edit')" placeholder="Paste M-Pesa SMS to auto-fill amount, charge &amp; code..." class="form-control text-xs font-mono"></textarea>
        </div>
        <div class="grid grid-cols-3 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Amount (KES) *</label>
            <input type="number" id="edit-exp-amount" required min="1" step="0.01" class="form-control text-xs font-mono font-bold">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Tx Charge (KES)</label>
            <input type="number" id="edit-exp-tx-cost" min="0" step="0.01" value="0" class="form-control text-xs font-mono">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Expense Date *</label>
            <input type="date" id="edit-exp-date" required class="form-control text-xs">
          </div>
        </div>
        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Payment Method</label>
            <select id="edit-exp-method" class="form-control text-xs">
              <option value="mpesa">M-Pesa</option>
              <option value="cash">Cash</option>
              <option value="bank">Bank Transfer</option>
            </select>
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Reference / M-Pesa Code</label>
            <input type="text" id="edit-exp-ref" class="form-control text-xs font-mono">
          </div>
        </div>
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Vendor / Payee</label>
          <input type="text" id="edit-exp-vendor" class="form-control text-xs">
        </div>
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Description</label>
          <textarea id="edit-exp-desc" rows="2" class="form-control text-xs"></textarea>
        </div>
        <div>
          <label class="block text-[11px] font-semibold text-slate-700 mb-1">Reason for Edit (Logged) *</label>
          <input type="text" id="edit-exp-reason" required placeholder="e.g. Corrected receipt amount" class="form-control text-xs">
        </div>
        <div class="flex gap-2 pt-2">
          <button type="button" onclick="App.closeEditExpenseModal()" class="btn btn-secondary btn-md flex-1">Cancel</button>
          <button type="submit" id="btn-save-edit-exp" class="btn btn-primary btn-md flex-1">Save &amp; Log Expense</button>
        </div>
      </form>
    </div>
  </div>

  <!-- ========================================================
       CHANGE LOGS VIEWER MODAL
       ======================================================== -->
  <div id="change-logs-modal" class="hidden fixed inset-0 z-[2200] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-lg w-full p-5 text-left shadow-2xl max-h-[88vh] flex flex-col">
      <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
        <div>
          <h3 id="change-logs-modal-title" class="font-bold text-sm text-slate-900">Change History &amp; Audit Log</h3>
          <p class="text-[11px] text-slate-500">Every modification with before &rarr; after values and user attribution</p>
        </div>
        <button type="button" onclick="App.closeChangeLogsModal()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none cursor-pointer">&times;</button>
      </div>
      <div id="change-logs-modal-body" class="space-y-2.5 overflow-y-auto flex-1 pr-1"></div>
      <div class="pt-3 mt-3 border-t border-slate-200 flex justify-end">
        <button type="button" onclick="App.closeChangeLogsModal()" class="btn btn-secondary btn-sm">Close</button>
      </div>
    </div>
  </div>

  <!-- ========================================================
       LIVE NOTIFICATIONS CENTER MODAL (With Sound Controls)
       ======================================================== -->
  <div id="notifications-modal" class="hidden fixed inset-0 z-[2200] bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white border border-slate-300 rounded-lg max-w-md w-full p-5 text-left shadow-2xl max-h-[86vh] flex flex-col">
      <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-200">
        <div>
          <h3 class="font-bold text-sm text-slate-900">Notifications &amp; Live Alerts</h3>
          <p class="text-[11px] text-slate-500">Sign-ups, pending approvals, new locations, referrers &amp; edits</p>
        </div>
        <button type="button" onclick="App.closeNotificationsModal()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none cursor-pointer">&times;</button>
      </div>
      <div class="flex items-center justify-between gap-2 pb-2.5 mb-2.5 border-b border-slate-100 text-xs">
        <label class="flex items-center gap-2 cursor-pointer font-semibold text-slate-700">
          <input type="checkbox" id="notif-modal-sound-cb" onchange="App.toggleSound(this.checked)" class="rounded text-emerald-600">
          <span>Notification Sound Enabled</span>
        </label>
        <button type="button" onclick="App.playNotificationSound('alert'); App.notify('Notification sound test!', 'info');" class="btn btn-secondary btn-sm text-[11px] py-1">Test Sound</button>
      </div>
      <div id="notifications-modal-list" class="space-y-2 overflow-y-auto flex-1 pr-1">
        <div class="text-center py-6 text-slate-400 text-xs">Loading notifications...</div>
      </div>
      <div class="pt-3 mt-3 border-t border-slate-200 flex items-center justify-between">
        <button type="button" onclick="App.pollNotifications(true)" class="text-xs font-semibold text-sky-700 hover:underline cursor-pointer">Refresh Now</button>
        <button type="button" onclick="App.closeNotificationsModal()" class="btn btn-primary btn-sm">Close</button>
      </div>
    </div>
  </div>

  <!-- ========================================================
       IN-APP TOAST NOTIFICATIONS & DIALOG MODAL (No Browser Popups)
       ======================================================== -->
  <div id="app-toast-stack" class="no-print fixed top-14 left-1/2 -translate-x-1/2 sm:left-auto sm:translate-x-0 sm:right-4 z-[3500] w-[calc(100%-1.5rem)] max-w-sm space-y-2 pointer-events-none" aria-live="polite"></div>

  <div id="app-dialog-modal" class="no-print hidden fixed inset-0 z-[3600] bg-slate-900/60 backdrop-blur-[2px] flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="app-dialog-title">
    <div class="app-dialog-card bg-white border border-slate-200 rounded-xl max-w-sm w-full p-5 text-left shadow-2xl">
      <div class="flex items-start gap-3 mb-3">
        <div id="app-dialog-icon" class="w-9 h-9 rounded-lg flex items-center justify-center shrink-0 bg-sky-100 text-sky-700"></div>
        <div class="min-w-0 flex-1">
          <h3 id="app-dialog-title" class="font-bold text-sm text-slate-900 leading-snug">Confirmation</h3>
          <div id="app-dialog-message" class="text-xs text-slate-600 mt-1 leading-relaxed whitespace-pre-line break-words"></div>
        </div>
      </div>

      <div id="app-dialog-input-wrap" class="hidden mb-4">
        <input type="text" id="app-dialog-input" class="form-control text-xs" placeholder="">
      </div>

      <div class="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
        <button type="button" id="app-dialog-cancel" class="btn btn-secondary btn-sm px-3.5">Cancel</button>
        <button type="button" id="app-dialog-confirm" class="btn btn-primary btn-sm px-4">Confirm</button>
      </div>
    </div>
  </div>

  <!-- Server-Rendered Initial Session State -->
  <script>
    window.INITIAL_USER = <?php echo $isAuthenticated ? json_encode($initUser) : 'null'; ?>;
    window.IS_AUTHENTICATED = <?php echo $isAuthenticated ? 'true' : 'false'; ?>;
  </script>

  <!-- App Core JavaScript Engine with Cachebuster -->
  <script src="assets/js/app.js?v=<?php echo $assetVersion; ?>"></script>
  <script src="assets/js/workspace.js?v=<?php echo $assetVersion; ?>"></script>
  <script src="assets/js/field-work.js?v=<?php echo $assetVersion; ?>"></script>
  <script src="assets/js/planning.js?v=<?php echo $assetVersion; ?>"></script>
  <script src="assets/js/choices.js?v=<?php echo $assetVersion; ?>"></script>
  <script src="assets/js/pdf-lib.min.js?v=<?php echo $assetVersion; ?>"></script>
  <script src="assets/js/share.js?v=<?php echo $assetVersion; ?>"></script>
  <script>
    document.addEventListener('DOMContentLoaded', () => {
      if (typeof App === 'undefined' || typeof Workspace === 'undefined' || !document.getElementById('app-stylesheet').sheet) {
        document.getElementById('workspace-load-error').hidden = false;
      }
    });
  </script>
</body>
</html>
