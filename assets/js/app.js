/**
 * LaserTag Pro Kenya - Single Page Mobile App Engine
 * Handles Leaflet Map, Geolocation, Duplicate Prospecting Detection,
 * M-Pesa confirmation message approval, Thermal Mini-Receipts, and Manager Analytics.
 */

const App = {
  currentUser: null,
  map: null,
  markersLayer: null,
  timelineLayer: null,
  userLocationMarker: null,
  currentCoords: { lat: -1.286389, lon: 36.817223 },
  countiesData: {},
  locationsList: [],
  selectedPartnerForBooking: null,
  partsCatalog: {},
  allAdminUsers: [],
  selectedUserForModules: null,
  modulesCatalog: {
    'app_map': { name: 'Territory Map Explorer', view: 'map', category: 'Field Operations', icon: 'map', desc: 'Interactive OpenStreetMap, county & sub-county filter, live GPS coordinate locator.' },
    'app_pins': { name: 'Field Prospecting & Pins', view: 'pin', category: 'Field Operations', icon: 'pin', desc: 'Pin partner visits (car washes, garages, petrol stations), photo upload & 100m duplicate prevention.' },
    'app_sales': { name: 'Bookings & Tagging Sales', view: 'sales', category: 'Commerce', icon: 'sales', desc: 'Client vehicle tagging booking, dynamic pricing calculator, partner referral commission attribution.' },
    'app_jobs': { name: 'Technician Jobs Queue', view: 'jobs', category: 'Technical', icon: 'jobs', desc: 'Installer work queue, 1-tap customer phone call, 1-tap Google Maps turn-by-turn GPS route & job completion.' },
    'app_receipts': { name: 'Thermal Mini-Receipts', view: 'receipt', category: 'Commerce', icon: 'receipt', desc: '58mm and 80mm ESC/POS Bluetooth thermal printing with dynamic anti-counterfeit QR verification.' },
    'app_referrals': { name: 'Referrals & Commissions', view: 'referrals', category: 'Affiliate', icon: 'referrals', desc: 'Partner referral tracking, vehicle referral submissions, commission balance and payout history.' },
    'app_dashboard': { name: 'Operations Live Dashboard', view: 'manager', category: 'Management', icon: 'dashboard', desc: 'Real-time KPIs, marketer GPS movement route trails, partner leaderboard & raw CSV accounting exports.' },
    'app_accounting': { name: 'Accounting, Expenses & P&L', view: 'accounting', category: 'Finance', icon: 'accounting', desc: 'Profit & Loss dashboard, expense recording, custom expense types, approval workflows & role-based financial access.' },
    'app_admin': { name: 'Administration & Settings', view: 'admin', category: 'System', icon: 'admin', desc: 'Dynamic SMTP email configuration, pricing catalog, staff roles, per-user module management & database backups.' }
  },

  authToken: null,

  init: async function () {
    this.initPWA();
    this.authToken = localStorage.getItem('lasertag_auth_token') || null;

    if (window.INITIAL_USER) {
      this.currentUser = window.INITIAL_USER;
    }

    await this.checkAuth();
    this.setupNavigation();
    this.setupEventListeners();

    if (this.currentUser && this.currentUser.id) {
      this.switchView('home');
      await this.loadCounties();
      await this.loadPartsCatalog();
      this.initMap();
      this.requestLiveLocation();
      this.loadLocations();
      this.startNotificationsPoller();
    }
  },

  initPWA: function () {
    document.addEventListener('input', event => {
      if (event.target.form && event.target.type !== 'search') event.target.form.dataset.edited = 'true';
    });
    document.addEventListener('reset', event => { delete event.target.dataset.edited; });
    if ('serviceWorker' in navigator) {
      navigator.serviceWorker.register('./sw.js').catch(err => {
        console.log('SW registration error:', err);
      });
    }
  },

  refreshWindow: function (button) {
    const forms = Array.from(document.forms).filter(form => form.getClientRects().length);
    if (forms.some(form => form.dataset.saving === 'true')) {
      this.notify('Wait for the current save to finish before refreshing.', 'warning');
      return;
    }
    if (forms.some(form => form.dataset.edited === 'true') &&
        !window.confirm('Refresh the app? Unsaved changes will be lost.')) return;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    window.location.reload();
  },

  getAuthHeaders: function (customHeaders = {}) {
    const headers = Object.assign({}, customHeaders);
    const token = this.authToken || localStorage.getItem('lasertag_auth_token');
    if (token) {
      headers['Authorization'] = `Bearer ${token}`;
    }
    return headers;
  },

  // -----------------------------------------------------------
  // AUTHENTICATION & MODULE PRIVILEGES
  // -----------------------------------------------------------
  dataMode: 'production',
  financialLock: { unlocked: false, unlocked_by: '', unlocked_at: '', reason: '' },
  _accountingExpensesCache: [],
  _accountingTypesCache: [],

  esc: function (v) {
    return String(v === null || v === undefined ? '' : v)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  },

  // -----------------------------------------------------------
  // IN-APP NOTIFICATION TOASTS, SOUND ENGINE & DIALOGS
  // -----------------------------------------------------------
  soundEnabled: (typeof localStorage !== 'undefined' ? localStorage.getItem('lasertag_sound_enabled') !== '0' : true),
  _audioCtx: null,
  _seenNotifIds: new Set(),
  _notifInitialized: false,
  _notifTimer: null,
  _latestNotifications: [],

  playNotificationSound: function (tone = 'info') {
    if (!this.soundEnabled) return;
    try {
      const AudioCtx = window.AudioContext || window.webkitAudioContext;
      if (!AudioCtx) return;
      if (!this._audioCtx) this._audioCtx = new AudioCtx();
      const ctx = this._audioCtx;
      if (ctx.state === 'suspended') {
        ctx.resume().catch(() => { });
      }

      const now = ctx.currentTime;
      const playTone = (freq, startOffset, duration, vol = 0.14, type = 'sine') => {
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = type;
        osc.frequency.setValueAtTime(freq, now + startOffset);
        gain.gain.setValueAtTime(0.001, now + startOffset);
        gain.gain.exponentialRampToValueAtTime(vol, now + startOffset + 0.015);
        gain.gain.exponentialRampToValueAtTime(0.001, now + startOffset + duration);
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start(now + startOffset);
        osc.stop(now + startOffset + duration + 0.02);
      };

      if (tone === 'success') {
        playTone(587.33, 0, 0.14, 0.12);     // D5
        playTone(880.00, 0.11, 0.22, 0.13);  // A5
      } else if (tone === 'error') {
        playTone(330.00, 0, 0.16, 0.14, 'triangle');
        playTone(246.94, 0.14, 0.24, 0.14, 'triangle');
      } else if (tone === 'warning' || tone === 'alert') {
        playTone(783.99, 0, 0.13, 0.15);     // G5
        playTone(1046.50, 0.13, 0.16, 0.16); // C6
        playTone(783.99, 0.30, 0.16, 0.12);  // G5
      } else {
        playTone(740.00, 0, 0.18, 0.11);     // F#5
      }
    } catch (e) { }
  },

  toggleSound: function (forceVal) {
    if (typeof forceVal === 'boolean') {
      this.soundEnabled = forceVal;
    } else {
      this.soundEnabled = !this.soundEnabled;
    }
    try { localStorage.setItem('lasertag_sound_enabled', this.soundEnabled ? '1' : '0'); } catch (e) { }
    this.updateSoundUI();
    if (this.soundEnabled) {
      this.playNotificationSound('success');
      this.notify('Notification sound enabled.', 'success', 2200, { silent: true });
    } else {
      this.notify('Notification sound muted.', 'info', 2200, { silent: true });
    }
  },

  updateSoundUI: function () {
    const onIcon = document.getElementById('sound-icon-on');
    const offIcon = document.getElementById('sound-icon-off');
    const cb = document.getElementById('notif-modal-sound-cb');
    if (onIcon) onIcon.classList.toggle('hidden', !this.soundEnabled);
    if (offIcon) offIcon.classList.toggle('hidden', this.soundEnabled);
    if (cb) cb.checked = this.soundEnabled;
  },

  startNotificationsPoller: function () {
    if (this._notifTimer) clearInterval(this._notifTimer);
    this.updateSoundUI();
    this.pollNotifications(false);
    this._notifTimer = setInterval(() => {
      if (this.currentUser && this.currentUser.id) {
        this.pollNotifications(false);
      }
    }, 30000);
  },

  pollNotifications: async function (manual = false) {
    if (!this.currentUser || !this.currentUser.id) return;
    try {
      const res = await fetch('api/sales.php?action=notifications', { headers: this.getAuthHeaders() });
      const data = await res.json();
      if (!data.success) return;

      const alerts = data.alerts || [];
      this._latestNotifications = alerts;

      const badge = document.getElementById('notif-bell-badge');
      const count = parseInt(data.badge_count || 0);
      if (badge) {
        badge.textContent = count > 99 ? '99+' : String(count);
        badge.classList.toggle('hidden', count <= 0);
      }

      if (!this._notifInitialized) {
        alerts.forEach(a => this._seenNotifIds.add(a.uid));
        this._notifInitialized = true;
      } else {
        const fresh = alerts.filter(a => !this._seenNotifIds.has(a.uid));
        fresh.forEach(a => {
          this._seenNotifIds.add(a.uid);
          this.notify(`${a.title}: ${a.body}`, a.tone === 'warning' ? 'warning' : (a.tone === 'success' ? 'success' : 'info'), 6000, { soundTone: 'alert' });
        });
      }

      this.renderNotificationsList();
      if (manual) {
        this.notify('Notifications refreshed.', 'info', 2000, { silent: true });
      }
    } catch (e) { }
  },

  openNotificationsModal: function () {
    const modal = document.getElementById('notifications-modal');
    if (!modal) return;
    this.updateSoundUI();
    modal.classList.remove('hidden');
    this.pollNotifications(false);
  },

  closeNotificationsModal: function () {
    document.getElementById('notifications-modal')?.classList.add('hidden');
  },

  renderNotificationsList: function () {
    const list = document.getElementById('notifications-modal-list');
    if (!list) return;
    const alerts = this._latestNotifications || [];
    if (!alerts.length) {
      list.innerHTML = '<div class="text-center py-6 text-slate-400 text-xs">All caught up! No pending notifications.</div>';
      return;
    }
    list.innerHTML = alerts.map(a => {
      const badgeCls = a.type === 'pending_approval'
        ? 'bg-amber-100 text-amber-900 border-amber-300'
        : (a.type === 'signup'
          ? 'bg-sky-100 text-sky-900 border-sky-300'
          : (a.type === 'location' ? 'bg-emerald-100 text-emerald-900 border-emerald-300' : 'bg-indigo-100 text-indigo-900 border-indigo-300'));
      return `
        <button type="button" onclick="App.closeNotificationsModal(); App.switchView('${this.esc(a.view || 'manager')}');" class="w-full text-left p-2.5 rounded border border-slate-200 hover:bg-slate-50 transition cursor-pointer block">
          <div class="flex items-center justify-between gap-2 mb-0.5">
            <span class="text-[10px] font-bold px-1.5 py-0.5 rounded border ${badgeCls} uppercase">${this.esc(a.title)}</span>
            <span class="text-[10px] text-slate-400 font-mono">${this.esc((a.created_at || '').substring(5, 16))}</span>
          </div>
          <div class="text-xs text-slate-800 font-medium">${this.esc(a.body)}</div>
        </button>
      `;
    }).join('');
  },

  notify: function (message, type = 'auto', durationMs = 4500, opts = {}) {
    const text = String(message || '').trim();
    if (!text) return;

    let tone = type;
    if (tone === 'auto') {
      const low = text.toLowerCase();
      if (/\b(error|failed|denied|invalid|unable|restricted|cannot|duplicate|rejected)\b/.test(low)) {
        tone = 'error';
      } else if (/\b(please|paste|select|warning|no movement|offline|disabled|locked|pending)\b/.test(low)) {
        tone = 'warning';
      } else if (/\b(success|welcome|approved|updated|saved|copied|recorded|completed|plotted|logged out|re-established|active & connected|added|received|switched|reset|triggered|marked)\b/.test(low)) {
        tone = 'success';
      } else {
        tone = 'info';
      }
    }

    if (!opts.silent) {
      this.playNotificationSound(opts.soundTone || tone);
    }

    const styles = {
      success: {
        wrap: 'bg-white border-emerald-200 border-l-4 border-l-emerald-600 text-slate-900',
        iconBg: 'bg-emerald-100 text-emerald-700',
        svg: '<svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"></polyline></svg>'
      },
      error: {
        wrap: 'bg-white border-rose-200 border-l-4 border-l-rose-600 text-slate-900',
        iconBg: 'bg-rose-100 text-rose-700',
        svg: '<svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line></svg>'
      },
      warning: {
        wrap: 'bg-white border-amber-200 border-l-4 border-l-amber-500 text-slate-900',
        iconBg: 'bg-amber-100 text-amber-700',
        svg: '<svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>'
      },
      info: {
        wrap: 'bg-white border-sky-200 border-l-4 border-l-sky-600 text-slate-900',
        iconBg: 'bg-sky-100 text-sky-700',
        svg: '<svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>'
      }
    };
    const st = styles[tone] || styles.info;

    let stack = document.getElementById('app-toast-stack');
    if (!stack) {
      stack = document.createElement('div');
      stack.id = 'app-toast-stack';
      stack.className = 'no-print fixed top-14 left-1/2 -translate-x-1/2 sm:left-auto sm:translate-x-0 sm:right-4 z-[3500] w-[calc(100%-1.5rem)] max-w-sm space-y-2 pointer-events-none';
      document.body.appendChild(stack);
    }

    const toast = document.createElement('div');
    toast.className = `app-toast rounded-lg border shadow-lg px-3.5 py-3 flex items-start gap-2.5 ${st.wrap}`;
    toast.innerHTML = `
      <div class="w-6 h-6 rounded-full flex items-center justify-center shrink-0 mt-0.5 ${st.iconBg}">${st.svg}</div>
      <div class="min-w-0 flex-1 text-xs font-medium leading-snug whitespace-pre-line break-words">${this.esc(text)}</div>
      <button type="button" aria-label="Dismiss" class="text-slate-400 hover:text-slate-700 text-base font-bold leading-none px-1 cursor-pointer shrink-0">&times;</button>
    `;

    const dismiss = () => {
      if (toast.dataset.closing) return;
      toast.dataset.closing = '1';
      toast.classList.add('app-toast-leaving');
      setTimeout(() => toast.remove(), 220);
    };
    toast.querySelector('button').addEventListener('click', dismiss);

    // Keep max 4 visible toasts
    while (stack.children.length >= 4) {
      stack.firstElementChild.remove();
    }
    stack.appendChild(toast);

    const ms = tone === 'error' ? Math.max(durationMs, 5500) : durationMs;
    setTimeout(dismiss, ms);
  },

  _openDialog: function (opts) {
    return new Promise((resolve) => {
      const modal = document.getElementById('app-dialog-modal');
      const titleEl = document.getElementById('app-dialog-title');
      const msgEl = document.getElementById('app-dialog-message');
      const iconEl = document.getElementById('app-dialog-icon');
      const inputWrap = document.getElementById('app-dialog-input-wrap');
      const inputEl = document.getElementById('app-dialog-input');
      const cancelBtn = document.getElementById('app-dialog-cancel');
      const confirmBtn = document.getElementById('app-dialog-confirm');

      if (!modal || !confirmBtn || !cancelBtn) {
        resolve(opts.mode === 'prompt' ? (opts.defaultValue || '') : true);
        return;
      }

      const tone = opts.tone || 'info';
      const toneCfg = {
        success: {
          iconCls: 'bg-emerald-100 text-emerald-700',
          btnCls: 'btn btn-success btn-sm px-4',
          svg: '<svg class="w-5 h-5 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"></polyline></svg>'
        },
        danger: {
          iconCls: 'bg-rose-100 text-rose-700',
          btnCls: 'btn btn-danger btn-sm px-4',
          svg: '<svg class="w-5 h-5 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>'
        },
        warning: {
          iconCls: 'bg-amber-100 text-amber-700',
          btnCls: 'btn btn-primary btn-sm px-4',
          svg: '<svg class="w-5 h-5 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>'
        },
        info: {
          iconCls: 'bg-sky-100 text-sky-700',
          btnCls: 'btn btn-primary btn-sm px-4',
          svg: '<svg class="w-5 h-5 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>'
        }
      }[tone] || {
        iconCls: 'bg-sky-100 text-sky-700',
        btnCls: 'btn btn-primary btn-sm px-4',
        svg: '<svg class="w-5 h-5 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>'
      };

      titleEl.textContent = opts.title || (opts.mode === 'alert' ? 'Notice' : 'Confirm Action');
      msgEl.textContent = opts.message || '';
      iconEl.className = `w-9 h-9 rounded-lg flex items-center justify-center shrink-0 ${toneCfg.iconCls}`;
      iconEl.innerHTML = toneCfg.svg;

      confirmBtn.textContent = opts.confirmText || (opts.mode === 'alert' ? 'OK' : 'Confirm');
      confirmBtn.className = toneCfg.btnCls;
      cancelBtn.textContent = opts.cancelText || 'Cancel';
      cancelBtn.classList.toggle('hidden', opts.mode === 'alert');

      if (opts.mode === 'prompt') {
        inputWrap.classList.remove('hidden');
        inputEl.value = opts.defaultValue || '';
        inputEl.placeholder = opts.placeholder || 'Enter value...';
      } else {
        inputWrap.classList.add('hidden');
        inputEl.value = '';
      }

      const cleanup = (result) => {
        modal.classList.add('hidden');
        confirmBtn.removeEventListener('click', onConfirm);
        cancelBtn.removeEventListener('click', onCancel);
        modal.removeEventListener('click', onBackdrop);
        document.removeEventListener('keydown', onKey);
        resolve(result);
      };
      const onConfirm = () => cleanup(opts.mode === 'prompt' ? inputEl.value : true);
      const onCancel = () => cleanup(opts.mode === 'prompt' ? null : false);
      const onBackdrop = (e) => { if (e.target === modal) onCancel(); };
      const onKey = (e) => {
        if (e.key === 'Escape') { e.preventDefault(); onCancel(); }
        if (e.key === 'Enter' && (opts.mode !== 'prompt' || document.activeElement === inputEl)) {
          e.preventDefault();
          onConfirm();
        }
      };

      confirmBtn.addEventListener('click', onConfirm);
      cancelBtn.addEventListener('click', onCancel);
      modal.addEventListener('click', onBackdrop);
      document.addEventListener('keydown', onKey);

      modal.classList.remove('hidden');
      if (opts.mode === 'prompt') {
        setTimeout(() => { inputEl.focus(); inputEl.select(); }, 40);
      } else {
        setTimeout(() => confirmBtn.focus(), 40);
      }
    });
  },

  confirmDialog: function (message, opts = {}) {
    return this._openDialog(Object.assign({ mode: 'confirm', title: 'Please Confirm', message }, opts));
  },

  promptDialog: function (message, defaultValue = '', opts = {}) {
    return this._openDialog(Object.assign({ mode: 'prompt', title: 'Input Required', message, defaultValue }, opts));
  },

  alertDialog: function (title, message, tone = 'info') {
    return this._openDialog({ mode: 'alert', title, message, tone, confirmText: 'Got It' });
  },

  isActualAdmin: function () {
    const u = this.currentUser || {};
    return (u.actual_role || u.role) === 'admin';
  },

  checkAuth: async function () {
    try {
      const res = await fetch('api/auth.php?action=me', {
        headers: this.getAuthHeaders()
      });
      const data = await res.json();
      if (data.authenticated && data.user) {
        this.currentUser = data.user;
        this.dataMode = data.data_mode || 'production';
        if (data.financial_lock) this.financialLock = data.financial_lock;
        this.updateDataModeUI();
        this.updateFinancialLockUI();
        if (data.token) {
          this.authToken = data.token;
          localStorage.setItem('lasertag_auth_token', data.token);
        }
        localStorage.setItem('lasertag_auth_user', JSON.stringify(data.user));
        this.showAppInterior();
        this.updateUserUI();
      } else {
        this.handleUnauthenticated();
      }
    } catch (e) {
      const savedUser = localStorage.getItem('lasertag_auth_user');
      if (savedUser && this.authToken) {
        try {
          this.currentUser = JSON.parse(savedUser);
          this.showAppInterior();
          this.updateUserUI();
          return;
        } catch (err) { }
      }
      this.handleUnauthenticated();
    }
  },

  handleUnauthenticated: function () {
    this.currentUser = null;
    this.authToken = null;
    localStorage.removeItem('lasertag_auth_token');
    localStorage.removeItem('lasertag_auth_user');

    // Display only the auth gateway section
    document.querySelectorAll('.view-section').forEach(sec => {
      if (sec.id === 'view-auth') {
        sec.classList.remove('hidden');
      } else {
        sec.classList.add('hidden');
      }
    });

    const bNav = document.getElementById('bottom-app-nav') || document.querySelector('.bottom-nav');
    if (bNav) {
      bNav.classList.add('hidden');
      bNav.style.setProperty('display', 'none', 'important');
    }

    this.updateUserUI();
  },

  showAppInterior: function () {
    const authSec = document.getElementById('view-auth');
    if (authSec) authSec.classList.add('hidden');

    const bNav = document.getElementById('bottom-app-nav') || document.querySelector('.bottom-nav');
    if (bNav) {
      bNav.classList.remove('hidden');
      bNav.style.removeProperty('display');
    }
  },

  showAuthMode: function (mode) {
    const tabReg = document.getElementById('tab-auth-register');
    const tabLog = document.getElementById('tab-auth-login');
    const formReg = document.getElementById('auth-gate-register-form');
    const formLog = document.getElementById('auth-gate-login-form');

    // Also ensure #view-auth is visible
    const authSec = document.getElementById('view-auth');
    if (authSec) {
      document.querySelectorAll('.view-section').forEach(sec => {
        if (sec.id === 'view-auth') {
          sec.classList.remove('hidden');
        } else {
          sec.classList.add('hidden');
        }
      });
    }

    if (mode === 'login') {
      if (tabLog) {
        tabLog.className = 'py-2 rounded-md transition text-center cursor-pointer bg-white text-slate-900 shadow-sm font-bold';
      }
      if (tabReg) {
        tabReg.className = 'py-2 rounded-md transition text-center cursor-pointer text-slate-600 hover:text-slate-900 font-medium';
      }
      if (formLog) formLog.classList.remove('hidden');
      if (formReg) formReg.classList.add('hidden');
    } else {
      if (tabReg) {
        tabReg.className = 'py-2 rounded-md transition text-center cursor-pointer bg-white text-slate-900 shadow-sm font-bold';
      }
      if (tabLog) {
        tabLog.className = 'py-2 rounded-md transition text-center cursor-pointer text-slate-600 hover:text-slate-900 font-medium';
      }
      if (formReg) formReg.classList.remove('hidden');
      if (formLog) formLog.classList.add('hidden');
    }
  },

  handleAuthSuccess: async function (data, type) {
    this.currentUser = data.user;
    if (data.token) {
      this.authToken = data.token;
      localStorage.setItem('lasertag_auth_token', data.token);
    }
    localStorage.setItem('lasertag_auth_user', JSON.stringify(data.user));
    if (data.data_mode) this.dataMode = data.data_mode;
    if (data.financial_lock) this.financialLock = data.financial_lock;
    this.updateDataModeUI();
    this.updateFinancialLockUI();

    this.showAppInterior();
    this.updateUserUI();
    this.switchView('home');

    // Initialize required data on first authenticated entry
    await this.loadCounties();
    await this.loadPartsCatalog();
    this.initMap();
    this.requestLiveLocation();
    this.loadLocations();
    this.startNotificationsPoller();

  },

  submitGateRegister: async function (e) {
    e.preventDefault();
    const btn = document.getElementById('btn-gate-register');
    const origHtml = btn ? btn.innerHTML : '';
    if (btn) {
      btn.disabled = true;
      btn.innerHTML = '<span>Creating account...</span>';
    }

    try {
      const payload = {
        name: document.getElementById('gate-reg-name')?.value,
        email: document.getElementById('gate-reg-email')?.value,
        phone: document.getElementById('gate-reg-phone')?.value,
        password: document.getElementById('gate-reg-password')?.value
      };

      const res = await fetch('api/auth.php?action=register', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
      const data = await res.json();

      if (data.success) {
        document.getElementById('auth-gate-register-form')?.reset();
        App.notify(data.message || 'Registration received. Your account is pending Admin approval.');
        this.showAuthMode('login');
      } else {
        App.notify(data.error || 'Registration failed. Please check your details.');
      }
    } catch (err) {
      App.notify('Network error while completing registration.');
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = origHtml;
      }
    }
  },

  submitGateLogin: async function (e) {
    e.preventDefault();
    const btn = document.getElementById('btn-gate-login');
    const origHtml = btn ? btn.innerHTML : '';
    if (btn) {
      btn.disabled = true;
      btn.innerHTML = '<span>Signing in...</span>';
    }

    try {
      const email = document.getElementById('gate-login-email')?.value;
      const password = document.getElementById('gate-login-password')?.value;

      const res = await fetch('api/auth.php?action=login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ email, password })
      });
      const data = await res.json();

      if (data.success && data.user) {
        document.getElementById('auth-gate-login-form')?.reset();
        App.notify(`Welcome back, ${data.user.name}!`);
        await this.handleAuthSuccess(data, 'login');
      } else {
        App.notify(data.error || 'Invalid email or password.');
      }
    } catch (err) {
      App.notify('Network error while signing in.');
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = origHtml;
      }
    }
  },

  hasModuleAccess: function (moduleKey) {
    if (!this.currentUser) return false;
    if (this.currentUser.role === 'admin') return true;
    const mods = this.currentUser.effective_modules;
    if (Array.isArray(mods) && mods.length > 0) {
      return mods.includes(moduleKey);
    }
    const defaults = {
      'admin': ['app_map', 'app_pins', 'app_sales', 'app_jobs', 'app_receipts', 'app_referrals', 'app_dashboard', 'app_accounting', 'app_admin'],
      'manager': ['app_map', 'app_pins', 'app_sales', 'app_jobs', 'app_receipts', 'app_referrals', 'app_dashboard', 'app_accounting'],
      'marketer': ['app_map', 'app_pins', 'app_sales', 'app_receipts', 'app_referrals', 'app_accounting'],
      'sales': ['app_map', 'app_pins', 'app_sales', 'app_receipts', 'app_referrals', 'app_accounting'],
      'installer': ['app_jobs', 'app_receipts'],
      'technician': ['app_jobs', 'app_receipts'],
      'referrer': ['app_referrals', 'app_sales', 'app_receipts'],
      'partner': ['app_referrals', 'app_sales', 'app_receipts']
    };
    return (defaults[this.currentUser.role] || defaults['referrer']).includes(moduleKey);
  },

  updateUserUI: function () {
    const badge = document.getElementById('user-role-badge');
    const nameEl = document.getElementById('user-name-display');
    const mgrTab = document.getElementById('nav-manager-tab');
    const accTab = document.getElementById('nav-accounting-tab');
    const pinTab = document.getElementById('nav-pin-tab');
    const salesTab = document.getElementById('nav-sales-tab');
    const jobsTab = document.getElementById('nav-jobs-tab');
    const refTab = document.getElementById('nav-referrals-tab');
    const receiptTab = document.getElementById('nav-receipt-tab');
    const mapTab = document.getElementById('nav-map-tab');

    const role = (this.currentUser && this.currentUser.role) ? this.currentUser.role : 'admin';
    const isAdmin = (role === 'admin');
    const isManager = (role === 'manager');
    const isDual = (role === 'marketer_installer');
    const isInstaller = (role === 'installer' || role === 'technician');
    const isReferrer = (role === 'referrer' || role === 'partner');

    if (nameEl && this.currentUser) {
      nameEl.textContent = (this.currentUser.name || 'Leoivard').split(' ')[0];
    }
    const avatarInitialEl = document.getElementById('user-avatar-initial');
    if (avatarInitialEl && this.currentUser) {
      const parts = (this.currentUser.name || 'Leoivard Ongule').trim().split(' ');
      const initials = parts.length >= 2 ? (parts[0][0] + parts[1][0]).toUpperCase() : parts[0].substring(0, 2).toUpperCase();
      avatarInitialEl.textContent = initials;
    }

    if (badge) {
      if (isAdmin) {
        badge.textContent = 'Admin';
        badge.style.display = 'inline-block';
        badge.className = 'text-[9px] bg-slate-900 text-white px-1.5 py-0.5 rounded font-bold uppercase shrink-0 truncate max-w-[78px]';
      } else if (isManager) {
        // Tag "Manager" removed from being visible per requirement
        badge.style.display = 'none';
        badge.textContent = '';
      } else if (isDual) {
        badge.textContent = 'Mkt+Inst';
        badge.style.display = 'inline-block';
        badge.className = 'text-[9px] bg-teal-700 text-white px-1.5 py-0.5 rounded font-bold uppercase shrink-0 truncate max-w-[78px]';
      } else if (isInstaller) {
        badge.textContent = 'Installer';
        badge.style.display = 'inline-block';
        badge.className = 'text-[9px] bg-emerald-700 text-white px-1.5 py-0.5 rounded font-bold uppercase shrink-0 truncate max-w-[78px]';
      } else if (isReferrer) {
        badge.textContent = 'Referrer';
        badge.style.display = 'inline-block';
        badge.className = 'text-[9px] bg-indigo-700 text-white px-1.5 py-0.5 rounded font-bold uppercase shrink-0 truncate max-w-[78px]';
      } else {
        badge.textContent = 'Marketer';
        badge.style.display = 'inline-block';
        badge.className = 'text-[9px] bg-sky-700 text-white px-1.5 py-0.5 rounded font-bold uppercase shrink-0 truncate max-w-[78px]';
      }
    }

    // Helper to strictly hide/show navigation tabs
    const setTabVisibility = (tab, isVisible) => {
      if (!tab) return;
      if (isVisible) {
        tab.classList.remove('hidden');
        tab.removeAttribute('hidden');
        tab.style.removeProperty('display');
      } else {
        tab.classList.add('hidden');
        tab.setAttribute('hidden', 'true');
        tab.style.setProperty('display', 'none', 'important');
      }
    };

    // Module-Based Dock Navigation Visibility (Strictly hidden if no access)
    setTabVisibility(mapTab, this.hasModuleAccess('app_map'));
    setTabVisibility(pinTab, this.hasModuleAccess('app_pins'));
    setTabVisibility(salesTab, this.hasModuleAccess('app_sales'));
    setTabVisibility(document.getElementById('nav-invoices-tab'), Workspace.can('invoices'));
    setTabVisibility(document.getElementById('nav-projects-tab'), Workspace.can('projects'));
    setTabVisibility(jobsTab, this.hasModuleAccess('app_jobs'));
    setTabVisibility(refTab, this.hasModuleAccess('app_referrals'));
    setTabVisibility(receiptTab, this.hasModuleAccess('app_receipts'));
    setTabVisibility(mgrTab, this.hasModuleAccess('app_dashboard'));
    setTabVisibility(accTab, this.hasModuleAccess('app_accounting'));

    // Cross-App Action Buttons Visibility (Hidden if target app is inaccessible)
    const mapPinBtn = document.getElementById('map-action-btn-pin');
    const mapSalesBtn = document.getElementById('map-action-btn-sales');
    const mapActionsRow = document.getElementById('map-action-buttons-row');
    const hasPinMod = this.hasModuleAccess('app_pins');
    const hasSalesMod = this.hasModuleAccess('app_sales');

    if (mapPinBtn) mapPinBtn.style.display = hasPinMod ? 'inline-flex' : 'none';
    if (mapSalesBtn) mapSalesBtn.style.display = hasSalesMod ? 'inline-flex' : 'none';
    if (mapActionsRow) {
      if (!hasPinMod && !hasSalesMod) {
        mapActionsRow.style.display = 'none';
      } else {
        mapActionsRow.style.display = 'grid';
        if (hasPinMod && hasSalesMod) {
          mapActionsRow.className = 'grid grid-cols-2 gap-3 mb-6';
        } else {
          mapActionsRow.className = 'grid grid-cols-1 gap-3 mb-6';
        }
      }
    }

    const receiptNewBookingBtn = document.getElementById('btn-receipt-new-booking');
    if (receiptNewBookingBtn) receiptNewBookingBtn.style.display = hasSalesMod ? 'inline-flex' : 'none';

    const referNowBtn = document.getElementById('btn-refer-vehicle-now');
    if (referNowBtn) referNowBtn.style.display = hasSalesMod ? 'inline-flex' : 'none';

    const adminBackDashBtn = document.getElementById('btn-admin-back-dashboard');
    if (adminBackDashBtn) adminBackDashBtn.style.display = this.hasModuleAccess('app_dashboard') ? 'inline-flex' : 'none';

    const hasAdminMod = this.hasModuleAccess('app_admin');
    const adminSettingsCard = document.getElementById('admin-settings-card');
    if (adminSettingsCard) {
      adminSettingsCard.style.display = hasAdminMod ? 'block' : 'none';
      if (hasAdminMod) {
        this.loadAdminSettings();
      }
    }

    // Ensure currently active view is accessible; if not, switch to first accessible view
    const viewToModule = {
      'map': 'app_map',
      'pin': 'app_pins',
      'sales': 'app_sales',
      'jobs': 'app_jobs',
      'receipt': 'app_receipts',
      'referrals': 'app_referrals',
      'manager': 'app_dashboard',
      'accounting': 'app_accounting',
      'admin': 'app_admin'
    };
    const activeSec = document.querySelector('.view-section:not(.hidden)');
    const currentView = activeSec ? activeSec.id.replace('view-', '') : '';
    const currentMod = viewToModule[currentView];
    if (currentMod && !this.hasModuleAccess(currentMod)) {
      this.switchView('home');
    }

    // Header guest vs authenticated button toggle
    const profileBtn = document.getElementById('btn-user-profile');
    const guestAuth = document.getElementById('header-guest-auth');
    const soundBtn = document.getElementById('btn-sound-toggle');
    const bellBtn = document.getElementById('btn-notifications-bell');
    if (this.currentUser && this.currentUser.id) {
      if (profileBtn) profileBtn.style.display = 'inline-flex';
      if (soundBtn) soundBtn.style.display = 'inline-flex';
      if (bellBtn) bellBtn.style.display = 'inline-flex';
      if (guestAuth) guestAuth.style.display = 'none';
      this.updateSoundUI();
    } else {
      if (profileBtn) profileBtn.style.display = 'none';
      if (soundBtn) soundBtn.style.display = 'none';
      if (bellBtn) bellBtn.style.display = 'none';
      if (guestAuth) guestAuth.style.display = 'flex';
    }
  },

  // -----------------------------------------------------------
  // PROFILE & ADMIN AREA MODAL CONTROLS
  // -----------------------------------------------------------
  openProfileModal: function () {
    const modal = document.getElementById('profile-modal') || document.getElementById('role-switch-modal');
    if (!modal) return;

    const u = this.currentUser || {};
    const nameEl = document.getElementById('profile-modal-name');
    const emailEl = document.getElementById('profile-modal-email');
    const phoneEl = document.getElementById('profile-modal-phone');
    const roleBadge = document.getElementById('profile-modal-role-badge');
    const avatarEl = document.getElementById('profile-modal-avatar');
    const adminBlock = document.getElementById('profile-admin-access-block');

    if (nameEl) nameEl.textContent = u.name || 'User';
    if (emailEl) emailEl.textContent = u.email || '';
    if (phoneEl) phoneEl.textContent = u.phone || '+254112831700';

    if (avatarEl) {
      const parts = (u.name || 'LO').trim().split(' ');
      const initials = parts.length >= 2 ? (parts[0][0] + parts[1][0]).toUpperCase() : parts[0].substring(0, 2).toUpperCase();
      avatarEl.textContent = initials;
    }

    const isAdmin = (u.role === 'admin');
    const isManager = (u.role === 'manager');
    const isInstaller = (u.role === 'installer');
    const isReferrer = (u.role === 'referrer' || u.role === 'partner');

    if (roleBadge) {
      if (isAdmin) {
        roleBadge.textContent = 'App Admin';
        roleBadge.style.display = 'inline-block';
        roleBadge.className = 'text-[10px] bg-slate-900 text-white px-2 py-0.5 rounded font-bold uppercase';
      } else if (isManager) {
        // Tag "Manager" removed from being visible per requirement
        roleBadge.style.display = 'none';
        roleBadge.textContent = '';
      } else if (isInstaller) {
        roleBadge.textContent = 'Installer';
        roleBadge.style.display = 'inline-block';
        roleBadge.className = 'text-[10px] bg-emerald-700 text-white px-2 py-0.5 rounded font-bold uppercase';
      } else if (isReferrer) {
        roleBadge.textContent = 'Referrer (Default)';
        roleBadge.style.display = 'inline-block';
        roleBadge.className = 'text-[10px] bg-indigo-700 text-white px-2 py-0.5 rounded font-bold uppercase';
      } else {
        roleBadge.textContent = 'Marketer';
        roleBadge.style.display = 'inline-block';
        roleBadge.className = 'text-[10px] bg-sky-700 text-white px-2 py-0.5 rounded font-bold uppercase';
      }
    }

    // App Admin Action Button: Only visible if user has app_admin module access
    if (adminBlock) {
      adminBlock.style.display = this.hasModuleAccess('app_admin') ? 'block' : 'none';
    }

    // Admin-only tools: active role switcher & demo/production data toggle
    const adminTools = document.getElementById('profile-admin-tools');
    if (adminTools) {
      adminTools.style.display = this.isActualAdmin() ? 'block' : 'none';
    }
    const roleLabel = document.getElementById('profile-active-role-label');
    if (roleLabel) {
      roleLabel.textContent = (u.role || 'admin').toUpperCase() + (u.is_role_switched ? ' (previewing)' : '');
    }
    document.querySelectorAll('.role-switch-btn').forEach(btn => {
      const active = btn.getAttribute('data-role') === (u.role || 'admin');
      btn.className = 'role-switch-btn p-2 rounded border text-[11px] font-semibold cursor-pointer transition ' +
        (active ? 'border-sky-600 bg-sky-50 text-sky-800' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50');
    });
    this.updateDataModeUI();
    this.updateFinancialLockUI();

    modal.classList.remove('hidden');
  },

  // -----------------------------------------------------------
  // ADMIN-ONLY: FINANCIAL RECORDS EDIT LOCK / UNLOCK
  // -----------------------------------------------------------
  updateFinancialLockUI: function () {
    const fl = this.financialLock || { unlocked: false };
    const unlocked = !!fl.unlocked;
    const isAdmin = this.isActualAdmin();

    document.querySelectorAll('.fin-lock-banner').forEach(banner => {
      banner.className = 'fin-lock-banner card p-3 mb-4 flex flex-col sm:flex-row sm:items-center justify-between gap-2 border ' +
        (unlocked ? 'border-amber-400 bg-amber-50' : 'border-slate-300 bg-slate-50');
      const title = banner.querySelector('.fin-lock-title');
      const desc = banner.querySelector('.fin-lock-desc');
      const icon = banner.querySelector('.fin-lock-icon');
      const actions = banner.querySelector('.fin-lock-admin-actions');
      if (title) {
        title.textContent = unlocked ? 'Financial Records: UNLOCKED FOR EDITING' : 'Financial Records: LOCKED';
        title.className = 'fin-lock-title font-bold ' + (unlocked ? 'text-amber-950' : 'text-slate-900');
      }
      if (desc) {
        desc.textContent = unlocked
          ? `Unlocked by ${fl.unlocked_by || 'Admin'}${fl.unlocked_at ? ' at ' + fl.unlocked_at : ''}${fl.reason ? ' • ' + fl.reason : ''}. Re-lock once finished.`
          : 'Payments, booking discounts & accounting expenses are locked. App Admin must unlock financial records before editing.';
      }
      if (icon) {
        icon.className = 'fin-lock-icon w-7 h-7 rounded flex items-center justify-center shrink-0 ' + (unlocked ? 'bg-amber-200 text-amber-900' : 'bg-slate-200 text-slate-700');
        icon.innerHTML = unlocked
          ? '<svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 9.9-1"></path></svg>'
          : '<svg class="w-4 h-4 stroke-current stroke-2 fill-none" viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>';
      }
      if (actions) actions.classList.toggle('hidden', !isAdmin);
    });

    document.querySelectorAll('.fin-lock-toggle-btn').forEach(btn => {
      btn.textContent = unlocked ? 'Re-Lock Financial Records' : 'Unlock Financial Records';
      if (btn.classList.contains('btn')) {
        btn.className = 'fin-lock-toggle-btn btn btn-sm text-[11px] ' + (unlocked ? 'btn-danger' : 'btn-primary');
      }
    });

    const profLbl = document.getElementById('profile-fin-lock-label');
    if (profLbl) {
      profLbl.textContent = unlocked ? 'UNLOCKED' : 'LOCKED';
      profLbl.className = 'text-[10px] font-bold px-2 py-0.5 rounded ' + (unlocked ? 'bg-amber-100 text-amber-900 border border-amber-300' : 'bg-slate-200 text-slate-800');
    }
  },

  toggleFinancialLock: async function (explicitUnlock) {
    if (!this.isActualAdmin()) {
      this.notify('Access Denied: Only App Admin can unlock or lock financial records.', 'error');
      return false;
    }
    const targetUnlock = (typeof explicitUnlock === 'boolean') ? explicitUnlock : !this.financialLock?.unlocked;
    let reason = '';
    if (targetUnlock) {
      const inp = await this.promptDialog('Enter the reason for unlocking financial records for editing (logged in audit trail):', 'Correcting payment / expense entry', {
        title: 'Unlock Financial Records',
        confirmText: 'Unlock Records',
        tone: 'warning',
        placeholder: 'Reason for unlocking'
      });
      if (inp === null) return false;
      reason = inp.trim();
    } else {
      const ok = await this.confirmDialog('Re-lock financial records now? No payment, discount, or expense edits will be allowed until unlocked again.', {
        title: 'Re-Lock Financial Records',
        confirmText: 'Lock Now',
        tone: 'info'
      });
      if (!ok) return false;
      reason = 'Re-locked by Admin';
    }

    try {
      const res = await fetch('api/admin.php?action=set_financial_lock', {
        method: 'POST',
        headers: this.getAuthHeaders({ 'Content-Type': 'application/json' }),
        body: JSON.stringify({ unlocked: targetUnlock ? 1 : 0, reason })
      });
      const data = await res.json();
      if (data.success && data.financial_lock) {
        this.financialLock = data.financial_lock;
        this.updateFinancialLockUI();
        this.notify(data.message, targetUnlock ? 'warning' : 'success');
        this.loadDashboardChangeLogs();
        return true;
      } else {
        this.notify(data.error || 'Failed to update financial lock.', 'error');
        return false;
      }
    } catch (e) {
      this.notify('Network error updating financial lock.', 'error');
      return false;
    }
  },

  ensureFinancialUnlocked: async function () {
    if (this.financialLock && this.financialLock.unlocked) return true;
    if (this.isActualAdmin()) {
      const wantUnlock = await this.confirmDialog('Financial records are currently LOCKED. Would you like to unlock them now so you can edit this financial record?', {
        title: 'Financial Records Locked',
        confirmText: 'Unlock Now',
        tone: 'warning'
      });
      if (!wantUnlock) return false;
      return await this.toggleFinancialLock(true);
    }
    this.notify('Financial records are LOCKED. App Admin must unlock financial records before editing.', 'warning');
    return false;
  },

  // -----------------------------------------------------------
  // ADMIN-ONLY: PRODUCTION / DEMO DATA TOGGLE
  // -----------------------------------------------------------
  updateDataModeUI: function () {
    const isDemo = this.dataMode === 'demo';
    const banner = document.getElementById('demo-mode-banner');
    if (banner) banner.classList.toggle('hidden', !isDemo);
    const label = document.getElementById('profile-data-mode-label');
    if (label) {
      label.textContent = isDemo ? 'DEMO DATA' : 'PRODUCTION DATA';
      label.className = 'text-[10px] font-bold px-2 py-0.5 rounded ' + (isDemo ? 'bg-amber-100 text-amber-800 border border-amber-300' : 'bg-emerald-100 text-emerald-800 border border-emerald-300');
    }
    const prodBtn = document.getElementById('btn-mode-production');
    const demoBtn = document.getElementById('btn-mode-demo');
    if (prodBtn) prodBtn.className = 'p-2 rounded border text-[11px] font-bold cursor-pointer ' + (!isDemo ? 'border-emerald-600 bg-emerald-50 text-emerald-800' : 'border-slate-200 bg-white text-slate-700');
    if (demoBtn) demoBtn.className = 'p-2 rounded border text-[11px] font-bold cursor-pointer ' + (isDemo ? 'border-amber-600 bg-amber-50 text-amber-800' : 'border-slate-200 bg-white text-slate-700');
  },

  setDataMode: async function (mode) {
    if (!this.isActualAdmin()) {
      App.notify('Only App Admin can switch between demo and production data.');
      return;
    }
    if (mode === this.dataMode) return;
    if (mode === 'production' || await this.confirmDialog('Switch to DEMO DATA? You will see sample records only. Production data stays untouched.', { title: 'Switch to Demo Data', confirmText: 'Switch to Demo', tone: 'warning' })) {
      try {
        const res = await fetch('api/admin.php?action=set_data_mode', {
          method: 'POST',
          headers: this.getAuthHeaders({ 'Content-Type': 'application/json' }),
          body: JSON.stringify({ mode })
        });
        const data = await res.json();
        if (data.success) {
          this.dataMode = data.data_mode;
          this.notify(data.message, 'success');
          setTimeout(() => window.location.reload(), 800);
        } else {
          this.notify(data.error || 'Failed to switch data mode.', 'error');
        }
      } catch (e) {
        this.notify('Network error while switching data mode.', 'error');
      }
    }
  },

  resetDemoData: async function () {
    if (!this.isActualAdmin()) return;
    if (!await this.confirmDialog('Reset the DEMO dataset? This only affects demo data, never production.', { title: 'Reset Demo Dataset', confirmText: 'Reset Demo', tone: 'danger' })) return;
    try {
      const res = await fetch('api/admin.php?action=reset_demo_data', {
        method: 'POST',
        headers: this.getAuthHeaders({ 'Content-Type': 'application/json' })
      });
      const data = await res.json();
      this.notify(data.message || data.error || 'Done', data.success ? 'success' : 'error');
      if (data.success && this.dataMode === 'demo') setTimeout(() => window.location.reload(), 800);
    } catch (e) {
      this.notify('Network error while resetting demo data.', 'error');
    }
  },

  closeProfileModal: function () {
    const modal = document.getElementById('profile-modal') || document.getElementById('role-switch-modal');
    if (modal) modal.classList.add('hidden');
  },

  openRoleSwitchModal: function () {
    this.openProfileModal();
  },

  closeRoleSwitchModal: function () {
    this.closeProfileModal();
  },

  openAdminArea: function () {
    this.closeProfileModal();
    if (this.currentUser.role !== 'admin') {
      App.notify('Access Denied: Only App Admin can access the Administration Area.');
      return;
    }
    this.switchView('admin');
  },

  // STRICTLY ADMIN-ONLY: preview the app as another role (no fake accounts)
  switchRoleAccount: async function (targetRole) {
    if (!this.isActualAdmin()) {
      App.notify('Only App Admin can switch active roles.');
      return;
    }
    try {
      const res = await fetch('api/auth.php?action=switch_active_role', {
        method: 'POST',
        headers: this.getAuthHeaders({ 'Content-Type': 'application/json' }),
        body: JSON.stringify({ role: targetRole })
      });
      const data = await res.json();
      if (data.success && data.user) {
        this.closeProfileModal();
        await this.handleAuthSuccess(data, 'switch');
      } else {
        App.notify(data.error || 'Failed to switch role.');
      }
    } catch (e) {
      console.log('Error switching role:', e);
    }
  },

  // -----------------------------------------------------------
  // PUBLIC USER REGISTRATION (DEFAULT: REFERRER)
  // -----------------------------------------------------------
  openRegisterModal: function () {
    this.closeProfileModal();
    const modal = document.getElementById('register-modal');
    if (modal) modal.classList.remove('hidden');
  },

  closeRegisterModal: function () {
    const modal = document.getElementById('register-modal');
    if (modal) modal.classList.add('hidden');
  },

  submitPublicRegistration: async function (e) {
    e.preventDefault();
    const btn = document.getElementById('btn-submit-register');
    const origText = btn ? btn.innerHTML : '';
    if (btn) {
      btn.disabled = true;
      btn.textContent = 'Registering account...';
    }

    try {
      const payload = {
        name: document.getElementById('reg-name')?.value,
        email: document.getElementById('reg-email')?.value,
        phone: document.getElementById('reg-phone')?.value,
        password: document.getElementById('reg-password')?.value
      };

      const res = await fetch('api/auth.php?action=register', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
      const data = await res.json();

      if (data.success) {
        this.closeRegisterModal();
        document.getElementById('public-register-form')?.reset();
        App.notify(data.message || 'Registration received. Your account is pending Admin approval.');
      } else {
        App.notify(data.error || 'Registration failed. Please check your details.');
      }
    } catch (err) {
      App.notify('Network error while completing registration.');
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = origText;
      }
    }
  },

  // -----------------------------------------------------------
  // TAB NAVIGATION
  // -----------------------------------------------------------
  setupNavigation: function () {
    const tabs = document.querySelectorAll('.bottom-nav-item');
    tabs.forEach(tab => {
      tab.addEventListener('click', () => {
        const targetView = tab.getAttribute('data-view');
        if (['sales', 'invoices', 'projects'].includes(targetView) && Workspace.can(targetView)) {
          Workspace.open(targetView);
          return;
        }
        this.switchView(targetView);
      });
    });
  },

  switchView: function (viewName, workspaceMode = '') {
    const viewToModule = {
      'map': 'app_map',
      'pin': 'app_pins',
      'sales': 'app_sales',
      'jobs': 'app_jobs',
      'receipt': 'app_receipts',
      'referrals': 'app_referrals',
      'manager': 'app_dashboard',
      'accounting': 'app_accounting',
      'admin': 'app_admin'
    };

    const targetModule = viewToModule[viewName];
    if (targetModule && !this.hasModuleAccess(targetModule)) {
      const modInfo = this.modulesCatalog[targetModule];
      App.notify(`Access Restricted: The "${modInfo ? modInfo.name : viewName}" app is deactivated for your account. Please contact App Admin Leoivard Ongule.`);
      return;
    }

    document.querySelectorAll('.view-section').forEach(sec => sec.classList.add('hidden'));
    document.querySelectorAll('.bottom-nav-item').forEach(tab => {
      tab.classList.remove('active');
      tab.removeAttribute('aria-current');
    });

    const activeSec = document.getElementById('view-' + viewName);
    const navView = viewName === 'workspace' ? workspaceMode : viewName;
    const activeNav = document.querySelector(`.bottom-nav-item[data-view="${navView}"]`);
    if (activeSec) activeSec.classList.remove('hidden');
    if (activeNav) {
      activeNav.classList.add('active');
      activeNav.setAttribute('aria-current', 'page');
    }

    if (viewName === 'home') {
      Workspace.renderHome();
    } else if (viewName === 'map') {
      setTimeout(() => {
        if (this.map) this.map.invalidateSize();
      }, 200);
    } else if (viewName === 'manager') {
      this.loadDashboardData();
      this.loadPendingApprovals();
      this.loadDashboardChangeLogs();
    } else if (viewName === 'sales') {
      document.getElementById('workspace-sales-link').classList.toggle('hidden', !Workspace.can('sales'));
      this.populateReferralPartnersDropdown();
      this.loadBookedOrders();
    } else if (viewName === 'jobs') {
      this.loadJobsQueue();
    } else if (viewName === 'admin') {
      this.loadFullAdminSettings();
    } else if (viewName === 'accounting') {
      const accountingTitles = { purchases: 'Purchases', expenses: 'Expenses' };
      document.getElementById('acc-view-title').textContent = accountingTitles[workspaceMode] || 'Accounting & Profit / Loss';
      document.getElementById('acc-subtab-record').textContent = workspaceMode === 'purchases' ? '+ Record Purchase' : workspaceMode === 'expenses' ? '+ Record Expense' : '+ Record Expense / Capital';
      document.getElementById('workspace-invoices-link').classList.toggle('hidden', !Workspace.can('invoices'));
      this.loadAccountingData();
    } else if (viewName === 'referrals') {
      this.loadReferralsPortal();
    }
    window.scrollTo({ top: 0, behavior: 'smooth' });
  },

  // -----------------------------------------------------------
  // APPS LAUNCHER DRAWER
  // -----------------------------------------------------------
  openAppsLauncher: function () {
    this.renderAppsLauncher();
    const modal = document.getElementById('apps-launcher-modal');
    if (modal) modal.classList.remove('hidden');
    const uName = document.getElementById('apps-launcher-username');
    if (uName) uName.textContent = this.currentUser ? this.currentUser.name : 'Guest';
    const adminConfigBtn = document.getElementById('btn-launcher-admin-config');
    if (adminConfigBtn) {
      adminConfigBtn.style.display = this.isActualAdmin() ? 'inline-flex' : 'none';
    }
  },

  closeAppsLauncher: function () {
    const modal = document.getElementById('apps-launcher-modal');
    if (modal) modal.classList.add('hidden');
  },

  renderAppsLauncher: function () {
    const grid = document.getElementById('apps-launcher-grid');
    if (!grid) return;

    // Requirement: if a user has no access to an app then it should not be visible
    const accessibleKeys = Object.keys(this.modulesCatalog).filter(k => this.hasModuleAccess(k));

    if (accessibleKeys.length === 0) {
      grid.innerHTML = `
        <div class="col-span-1 sm:col-span-2 p-6 text-center text-slate-400 text-xs bg-slate-50 border border-slate-200 rounded-lg">
          No apps are currently assigned to your account. Please contact Administrator Leoivard Ongule to activate your modules.
        </div>
      `;
      return;
    }

    let html = '';
    accessibleKeys.forEach(k => {
      const mod = this.modulesCatalog[k];
      html += `
        <div onclick="App.launchApp('${mod.view}', '${k}')" class="p-3.5 rounded-lg border border-slate-200 bg-white hover:border-sky-500 hover:bg-sky-50/40 text-left transition shadow-sm cursor-pointer flex flex-col justify-between group">
          <div>
            <div class="flex items-center justify-between gap-1 mb-1.5">
              <span class="text-[10px] font-semibold text-slate-500 uppercase tracking-wide">${mod.category}</span>
              <span class="text-[9px] font-bold text-emerald-800 bg-emerald-50 border border-emerald-200 px-1.5 py-0.5 rounded uppercase">Active</span>
            </div>
            <div class="font-bold text-xs text-slate-900 group-hover:text-sky-700 leading-tight">${mod.name}</div>
            <div class="text-[11px] text-slate-500 mt-1 leading-snug">${mod.desc}</div>
          </div>
          <div class="mt-2.5 pt-2 border-t border-slate-100 flex items-center justify-between text-[11px]">
            <span class="text-slate-400 font-mono text-[10px]">${k}</span>
            <span class="font-bold text-sky-700 group-hover:underline flex items-center gap-1">Open App &rarr;</span>
          </div>
        </div>
      `;
    });

    grid.innerHTML = html;
  },

  launchApp: function (viewName, moduleKey) {
    if (!this.hasModuleAccess(moduleKey)) {
      App.notify(`The module "${moduleKey}" is deactivated for your account. Please contact App Admin Leoivard Ongule.`);
      return;
    }
    this.closeAppsLauncher();
    this.switchView(viewName);
  },

  // -----------------------------------------------------------
  // USER SIGN IN & SIGN OUT MODAL CONTROLS
  // -----------------------------------------------------------
  openSignInModal: function () {
    this.closeProfileModal();
    this.closeRegisterModal();
    const modal = document.getElementById('auth-login-modal');
    if (modal) modal.classList.remove('hidden');
  },

  closeSignInModal: function () {
    const modal = document.getElementById('auth-login-modal');
    if (modal) modal.classList.add('hidden');
  },

  submitLogin: async function (e) {
    e.preventDefault();
    const btn = document.getElementById('btn-submit-login');
    const origText = btn ? btn.innerHTML : '';
    if (btn) {
      btn.disabled = true;
      btn.textContent = 'Signing in...';
    }

    try {
      const email = document.getElementById('login-email')?.value;
      const password = document.getElementById('login-password')?.value;

      const res = await fetch('api/auth.php?action=login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ email, password })
      });
      const data = await res.json();

      if (data.success && data.user) {
        this.closeSignInModal();
        document.getElementById('auth-login-form')?.reset();
        App.notify(`Welcome back, ${data.user.name}!`);
        await this.handleAuthSuccess(data, 'login');
      } else {
        App.notify(data.error || 'Invalid email or password.');
      }
    } catch (err) {
      App.notify('Network error while signing in.');
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = origText;
      }
    }
  },

  signOut: async function () {
    try {
      await fetch('api/auth.php?action=logout', {
        method: 'POST',
        headers: this.getAuthHeaders()
      });
    } catch (e) { }

    this.closeProfileModal();
    this.handleUnauthenticated();
    App.notify('You have logged out successfully.');
  },

  // -----------------------------------------------------------
  // AREAS, REFERRERS & COMMISSIONS DIRECTORY (app_referrals - Staff Only)
  // -----------------------------------------------------------
  referrersList: [],

  populateRefSubCounties: function (countyName) {
    const subSel = document.getElementById('ref-reg-subcounty');
    if (!subSel) return;
    subSel.innerHTML = '<option value="">-- Select Sub-County --</option>';
    const countyObj = this.countiesData[countyName];
    if (countyObj) {
      Object.keys(countyObj).forEach(sc => {
        subSel.innerHTML += `<option value="${this.esc(sc)}">${this.esc(sc)}</option>`;
      });
    }
  },

  loadReferralsPortal: async function () {
    const cSel = document.getElementById('ref-reg-county');
    if (cSel && cSel.options.length <= 1 && this.countiesData) {
      Object.keys(this.countiesData).forEach(c => {
        cSel.innerHTML += `<option value="${this.esc(c)}">${this.esc(c)}</option>`;
      });
    }

    const search = document.getElementById('referrers-dir-search')?.value || '';
    const showCancelled = document.getElementById('ref-show-cancelled')?.checked ? '&include_cancelled=1' : '';
    try {
      const res = await fetch(`api/locations.php?action=list_referrers&all=1&search=${encodeURIComponent(search)}${showCancelled}`);
      const data = await res.json();

      if (data.success && data.summary) {
        const s = data.summary;
        const areasEl = document.getElementById('ref-metric-areas');
        const refsEl = document.getElementById('ref-metric-referrers');
        const refCommEl = document.getElementById('ref-metric-earned');
        const mktCommEl = document.getElementById('ref-metric-mkt-earned');

        if (areasEl) areasEl.textContent = s.total_areas || 0;
        if (refsEl) refsEl.textContent = s.total_referrers || 0;
        if (refCommEl) refCommEl.textContent = `KES ${parseFloat(s.total_referrer_commission || 0).toLocaleString()}`;
        if (mktCommEl) mktCommEl.textContent = `KES ${parseFloat(s.total_marketer_commission || 0).toLocaleString()}`;

        this.referrersList = data.referrers || [];
        const tbody = document.getElementById('referrals-table-body');
        if (tbody) {
          if (!this.referrersList.length) {
            tbody.innerHTML = `<tr><td colspan="6" class="p-4 text-center text-slate-400">No areas or referrers recorded yet. Use the form above or Pin Visit to register one!</td></tr>`;
          } else {
            tbody.innerHTML = this.referrersList.map(r => {
              const isCancelled = (r.status === 'cancelled');
              const isMgr = (this.currentUser?.role === 'admin' || this.currentUser?.role === 'manager');
              const isOwner = (parseInt(r.marketer_id) === parseInt(this.currentUser?.id));
              const canAct = isMgr || isOwner;
              const actBtn = canAct
                ? (isCancelled
                  ? `<button type="button" onclick="App.restoreReferrerEntry(${r.id}, '${this.esc(r.referrer_name)}')" class="btn btn-secondary btn-sm text-[10px] py-1 px-2 text-emerald-700 border-emerald-200">Restore</button>`
                  : `<button type="button" onclick="App.cancelReferrerEntry(${r.id}, '${this.esc(r.referrer_name)}')" class="btn btn-secondary btn-sm text-[10px] py-1 px-2 text-rose-700 border-rose-200">Cancel</button>`)
                : '';
              return `
              <tr class="border-b border-slate-100 hover:bg-slate-50 ${isCancelled ? 'opacity-60 bg-rose-50/30' : ''}">
                <td class="p-2">
                  <div class="flex items-center gap-1.5 flex-wrap">
                    <span class="font-bold text-slate-900 ${isCancelled ? 'line-through' : ''}">${this.esc(r.referrer_name)}</span>
                    ${isCancelled ? '<span class="text-[9px] font-bold uppercase px-1.5 py-0.5 rounded bg-rose-100 text-rose-800 border border-rose-200">Cancelled</span>' : ''}
                  </div>
                  <div class="text-[11px] text-indigo-700 font-mono font-semibold">${this.esc(r.mpesa_number)}</div>
                  ${r.business_name ? `<div class="text-[10px] text-slate-500">${this.esc(r.business_name)}</div>` : ''}
                </td>
                <td class="p-2">
                  <div class="font-semibold text-slate-800">${this.esc(r.area_name || '-')}</div>
                  <div class="text-[10px] text-slate-500">${this.esc(r.county || '')}${r.sub_county ? ' &bull; ' + this.esc(r.sub_county) : ''}</div>
                </td>
                <td class="p-2">
                  <div class="font-medium text-slate-800">${this.esc(r.marketer_name || 'Staff')}</div>
                  <div class="text-[10px] text-slate-400">${this.esc((r.created_at || '').substring(0, 10))}</div>
                </td>
                <td class="p-2 text-center font-mono font-bold text-slate-900">${r.referrals_count || 0}</td>
                <td class="p-2 text-right font-mono">
                  <div class="text-emerald-700 font-bold">Ref: KES ${parseFloat(r.referrer_commission_total || 0).toLocaleString()}</div>
                  <div class="text-[10px] text-sky-700 font-semibold">Mkt 10%: KES ${parseFloat(r.marketer_commission_total || 0).toLocaleString()}</div>
                </td>
                <td class="p-2 text-right">${actBtn}</td>
              </tr>`;
            }).join('');
          }
        }
      }
    } catch (e) {
      console.log('Error loading referrers directory:', e);
    }
  },

  submitRegisterReferrer: async function (e) {
    e.preventDefault();
    const btn = document.getElementById('btn-submit-referrer');
    const orig = btn ? btn.textContent : '+ Register Area & Referrer';
    const payload = {
      county: document.getElementById('ref-reg-county')?.value || '',
      sub_county: document.getElementById('ref-reg-subcounty')?.value || '',
      area_name: document.getElementById('ref-reg-area')?.value?.trim() || '',
      referrer_name: document.getElementById('ref-reg-name')?.value?.trim() || '',
      mpesa_number: document.getElementById('ref-reg-mpesa')?.value?.trim() || '',
      business_name: document.getElementById('ref-reg-biz')?.value?.trim() || ''
    };
    if (btn) { btn.disabled = true; btn.textContent = 'Saving...'; }
    try {
      const res = await fetch('api/locations.php?action=register_referrer', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Area & Referrer registered!', 'success');
        document.getElementById('register-referrer-form')?.reset();
        this.loadReferralsPortal();
      } else {
        this.notify(data.error || 'Failed to register referrer.', 'error');
      }
    } catch (err) {
      this.notify('Network error while registering referrer.', 'error');
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = orig; }
    }
  },

  openNewReferralForm: function () {
    this.switchView('sales');
  },

  // -----------------------------------------------------------
  // ADMIN USER ACCESS, ROLES & MULTIPLE AREAS MANAGER
  // -----------------------------------------------------------
  _modalAssignedAreas: [],

  getRoleDefaultModules: function (role) {
    const defaults = {
      'admin': ['app_map', 'app_pins', 'app_sales', 'app_jobs', 'app_receipts', 'app_referrals', 'app_dashboard', 'app_accounting', 'app_admin'],
      'manager': ['app_map', 'app_pins', 'app_sales', 'app_jobs', 'app_receipts', 'app_referrals', 'app_dashboard', 'app_accounting'],
      'marketer': ['app_map', 'app_pins', 'app_sales', 'app_receipts', 'app_referrals', 'app_accounting'],
      'sales': ['app_map', 'app_pins', 'app_sales', 'app_receipts', 'app_referrals', 'app_accounting'],
      'installer': ['app_jobs', 'app_receipts'],
      'technician': ['app_jobs', 'app_receipts'],
      'marketer_installer': ['app_map', 'app_pins', 'app_sales', 'app_jobs', 'app_receipts', 'app_referrals', 'app_accounting']
    };
    return defaults[role] || defaults['marketer'];
  },

  formatRoleBadgeHtml: function (role) {
    if (role === 'admin') return '<span class="bg-slate-900 text-white text-[10px] px-1.5 py-0.5 rounded font-bold uppercase">App Admin</span>';
    if (role === 'manager') return '<span class="bg-slate-700 text-white text-[10px] px-1.5 py-0.5 rounded font-bold uppercase">Manager</span>';
    if (role === 'marketer_installer') return '<span class="bg-teal-700 text-white text-[10px] px-1.5 py-0.5 rounded font-bold uppercase">Marketer + Installer</span>';
    if (role === 'installer' || role === 'technician') return '<span class="bg-emerald-700 text-white text-[10px] px-1.5 py-0.5 rounded font-bold uppercase">Installer</span>';
    return '<span class="bg-sky-700 text-white text-[10px] px-1.5 py-0.5 rounded font-bold uppercase">Marketer</span>';
  },

  populateUserModalAreaPicker: function () {
    const picker = document.getElementById('mod-area-picker');
    if (!picker) return;
    const counties = Object.keys(this.countiesData || {}).sort();
    const markedAreas = [];
    const seen = new Set();
    (this.pinnedAreasData || []).forEach(a => {
      const aw = (a.area_ward || '').trim();
      if (aw && !seen.has(aw.toLowerCase())) {
        seen.add(aw.toLowerCase());
        markedAreas.push({ name: aw, county: a.county || '', count: a.pin_count || 0 });
      }
    });

    let opts = '<option value="">-- Select County or Marked Area --</option>';
    if (counties.length > 0) {
      opts += '<optgroup label="Counties">';
      counties.forEach(c => {
        const cnt = this.countyPinCounts?.[c] || 0;
        opts += `<option value="${this.esc(c)}">${this.esc(c)}${cnt > 0 ? ` (${cnt} pins)` : ''}</option>`;
      });
      opts += '</optgroup>';
    }
    if (markedAreas.length > 0) {
      opts += '<optgroup label="Marked Areas / Wards">';
      markedAreas.forEach(m => {
        opts += `<option value="${this.esc(m.name)}">${this.esc(m.name)}${m.county ? ' — ' + this.esc(m.county) : ''} (${m.count} pin${m.count === 1 ? '' : 's'})</option>`;
      });
      opts += '</optgroup>';
    }
    picker.innerHTML = opts;
  },

  renderUserAssignedAreasPills: function () {
    const box = document.getElementById('mod-assigned-areas-pills');
    if (!box) return;
    const areas = this._modalAssignedAreas || [];
    if (areas.length === 0) {
      box.innerHTML = '<span class="inline-flex items-center gap-1 text-[11px] font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200 px-2.5 py-1 rounded-full">All Areas (Unrestricted)</span>';
      return;
    }
    box.innerHTML = areas.map((area, idx) => `
      <span class="inline-flex items-center gap-1.5 text-[11px] font-semibold bg-indigo-50 text-indigo-900 border border-indigo-200 px-2.5 py-1 rounded-full">
        <span>${this.esc(area)}</span>
        <button type="button" onclick="App.removeAssignedAreaFromUserModal(${idx})" class="text-indigo-600 hover:text-rose-700 font-bold leading-none cursor-pointer" title="Remove area">&times;</button>
      </span>
    `).join('');
  },

  addSelectedAreaToUserModal: function () {
    const picker = document.getElementById('mod-area-picker');
    const val = (picker?.value || '').trim();
    if (!val) {
      this.notify('Select a county or marked area first.', 'warning');
      return;
    }
    if (!this._modalAssignedAreas.some(a => a.toLowerCase() === val.toLowerCase())) {
      this._modalAssignedAreas.push(val);
      this.renderUserAssignedAreasPills();
    }
    if (picker) picker.value = '';
  },

  addCustomAreaToUserModal: function () {
    const inp = document.getElementById('mod-custom-area-input');
    const val = (inp?.value || '').trim();
    if (!val) {
      this.notify('Type an area, town, or county name to add.', 'warning');
      return;
    }
    if (!this._modalAssignedAreas.some(a => a.toLowerCase() === val.toLowerCase())) {
      this._modalAssignedAreas.push(val);
      this.renderUserAssignedAreasPills();
    }
    if (inp) inp.value = '';
  },

  removeAssignedAreaFromUserModal: function (idx) {
    this._modalAssignedAreas.splice(idx, 1);
    this.renderUserAssignedAreasPills();
  },

  clearUserAssignedAreas: function () {
    this._modalAssignedAreas = [];
    this.renderUserAssignedAreasPills();
  },

  onModalRoleSelectChange: function (newRole) {
    const badgeEl = document.getElementById('mod-modal-user-role-badge');
    if (badgeEl) badgeEl.innerHTML = this.formatRoleBadgeHtml(newRole);
    const terrSection = document.getElementById('mod-territory-areas-section');
    if (terrSection) {
      terrSection.classList.toggle('opacity-60', newRole === 'admin' || newRole === 'manager');
    }
  },

  applyUserAccessPreset: function (presetRole) {
    const isRoot = this.selectedUserForModules && (parseInt(this.selectedUserForModules.id) === 1 || (this.selectedUserForModules.email && this.selectedUserForModules.email.toLowerCase() === 'leoivardomondi@flowcode.co.ke'));
    const roleSel = document.getElementById('mod-edit-role');
    if (roleSel && !isRoot) {
      roleSel.value = presetRole;
      this.onModalRoleSelectChange(presetRole);
    }
    const roleMods = this.getRoleDefaultModules(presetRole);
    document.querySelectorAll('.user-mod-cb').forEach(cb => {
      if (isRoot && cb.value === 'app_admin') { cb.checked = true; return; }
      cb.checked = roleMods.includes(cb.value);
    });
  },

  openUserModulesModal: async function (userId) {
    const user = (this.allAdminUsers || []).find(u => parseInt(u.id) === parseInt(userId));
    if (!user) {
      App.notify('User details not found. Please refresh the staff list.');
      return;
    }

    if (!this.countiesData || Object.keys(this.countiesData).length === 0) {
      await this.loadCounties();
    }

    this.selectedUserForModules = user;
    this._modalAssignedAreas = Array.isArray(user.assigned_areas) ? [...user.assigned_areas] : [];

    const modal = document.getElementById('user-modules-modal');
    if (!modal) return;

    const isRootAdmin = (parseInt(user.id) === 1 || (user.email && user.email.toLowerCase() === 'leoivardomondi@flowcode.co.ke'));
    const totalMods = Object.keys(this.modulesCatalog).length;

    document.getElementById('mod-modal-user-name').textContent = user.name;
    document.getElementById('mod-modal-user-email').textContent = `${user.email} • ID #${user.id}`;
    const headingEl = document.getElementById('mod-modal-modules-heading');
    if (headingEl) headingEl.textContent = `App Areas & Modules (${totalMods})`;

    const roleBadgeEl = document.getElementById('mod-modal-user-role-badge');
    if (roleBadgeEl) roleBadgeEl.innerHTML = this.formatRoleBadgeHtml(user.role);

    const nameInp = document.getElementById('mod-edit-name');
    const phoneInp = document.getElementById('mod-edit-phone');
    const roleSel = document.getElementById('mod-edit-role');
    const statusSel = document.getElementById('mod-edit-status');
    const passInp = document.getElementById('mod-edit-password');

    if (nameInp) nameInp.value = user.name || '';
    if (phoneInp) phoneInp.value = user.phone || '';
    if (roleSel) {
      roleSel.value = ['marketer', 'installer', 'marketer_installer', 'manager', 'admin'].includes(user.role) ? user.role : 'marketer';
      roleSel.disabled = isRootAdmin;
    }
    if (statusSel) {
      statusSel.value = user.account_status || 'active';
      statusSel.disabled = isRootAdmin;
    }
    if (passInp) passInp.value = '';
    this.onModalRoleSelectChange(roleSel ? roleSel.value : user.role);

    const container = document.getElementById('user-modules-checkboxes-container');
    if (!container) return;

    const userMods = Array.isArray(user.effective_modules) ? user.effective_modules : [];

    let html = '';
    Object.keys(this.modulesCatalog).forEach(k => {
      const mod = this.modulesCatalog[k];
      const isChecked = userMods.includes(k) || (isRootAdmin && k === 'app_admin');
      const isDisabled = (isRootAdmin && k === 'app_admin') ? 'disabled' : '';

      html += `
        <label class="flex items-start gap-2.5 p-2.5 rounded border border-slate-200 bg-slate-50/50 hover:bg-white hover:border-slate-300 cursor-pointer transition">
          <input type="checkbox" value="${k}" ${isChecked ? 'checked' : ''} ${isDisabled} class="user-mod-cb mt-1 rounded text-sky-600 focus:ring-0">
          <div class="min-w-0 flex-1">
            <div class="flex items-center justify-between gap-1">
              <span class="font-bold text-xs text-slate-900">${this.esc(mod.name)}</span>
              <span class="text-[9px] uppercase font-semibold text-slate-500 bg-slate-200/60 px-1 py-0.5 rounded shrink-0">${this.esc(mod.category)}</span>
            </div>
            <div class="text-[11px] text-slate-500 mt-0.5">${this.esc(mod.desc)}</div>
          </div>
        </label>
      `;
    });

    container.innerHTML = html;
    this.populateUserModalAreaPicker();
    this.renderUserAssignedAreasPills();
    modal.classList.remove('hidden');
  },

  closeUserModulesModal: function () {
    const modal = document.getElementById('user-modules-modal');
    if (modal) modal.classList.add('hidden');
    this.selectedUserForModules = null;
    this._modalAssignedAreas = [];
  },

  toggleAllModuleCheckboxes: function (checked) {
    const isRoot = this.selectedUserForModules && (parseInt(this.selectedUserForModules.id) === 1 || (this.selectedUserForModules.email && this.selectedUserForModules.email.toLowerCase() === 'leoivardomondi@flowcode.co.ke'));
    document.querySelectorAll('.user-mod-cb').forEach(cb => {
      if (isRoot && cb.value === 'app_admin') return;
      cb.checked = checked;
    });
  },

  resetModulesToRoleDefault: function () {
    if (!this.selectedUserForModules) return;
    const roleSel = document.getElementById('mod-edit-role');
    const role = (roleSel && roleSel.value) ? roleSel.value : (this.selectedUserForModules.role || 'marketer');
    const roleMods = this.getRoleDefaultModules(role);

    document.querySelectorAll('.user-mod-cb').forEach(cb => {
      cb.checked = roleMods.includes(cb.value);
    });
  },

  saveUserModules: async function () {
    if (!this.selectedUserForModules) return;
    const userId = this.selectedUserForModules.id;
    const btn = document.getElementById('btn-save-user-modules');
    const origHtml = btn ? btn.innerHTML : '';

    const selectedMods = [];
    document.querySelectorAll('.user-mod-cb:checked').forEach(cb => {
      selectedMods.push(cb.value);
    });

    const name = document.getElementById('mod-edit-name')?.value?.trim() || this.selectedUserForModules.name;
    const phone = document.getElementById('mod-edit-phone')?.value?.trim() || '';
    const role = document.getElementById('mod-edit-role')?.value || this.selectedUserForModules.role;
    const accountStatus = document.getElementById('mod-edit-status')?.value || (this.selectedUserForModules.account_status || 'active');
    const newPassword = document.getElementById('mod-edit-password')?.value || '';

    if (newPassword && newPassword.length < 6) {
      this.notify('New password must be at least 6 characters long.', 'warning');
      return;
    }

    if (btn) {
      btn.disabled = true;
      btn.textContent = 'Saving access...';
    }

    try {
      const res = await fetch('api/admin.php?action=update_user_access', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          user_id: userId,
          name,
          phone,
          role,
          account_status: accountStatus,
          modules: selectedMods,
          assigned_areas: this._modalAssignedAreas || [],
          new_password: newPassword
        })
      });
      const data = await res.json();

      if (data.success) {
        App.notify(data.message || 'User access, role & areas updated successfully!', 'success');
        this.closeUserModulesModal();
        this.loadAdminUsersList();
        this.loadDashboardChangeLogs();

        // If updated user is current user, update session UI immediately
        if (this.currentUser && parseInt(this.currentUser.id) === parseInt(userId) && data.user) {
          this.currentUser.name = data.user.name;
          this.currentUser.phone = data.user.phone;
          this.currentUser.role = data.user.role;
          this.currentUser.effective_modules = data.user.effective_modules || selectedMods;
          this.currentUser.assigned_areas = data.user.assigned_areas || [];
          this.updateUserUI();
        }
      } else {
        App.notify(data.error || 'Failed to update user access.', 'error');
      }
    } catch (e) {
      App.notify('Network error while updating user access.', 'error');
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = origHtml;
      }
    }
  },

  // -----------------------------------------------------------
  // INTERACTIVE MAP
  // -----------------------------------------------------------
  initMap: function () {
    if (this.map || typeof L === 'undefined') return;

    this.map = L.map('map', {
      zoomControl: false,
      attributionControl: false
    }).setView([this.currentCoords.lat, this.currentCoords.lon], 14);

    L.control.zoom({ position: 'bottomright' }).addTo(this.map);

    // OpenStreetMap Carto tiles (fast, high contrast, clean)
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
    }).addTo(this.map);

    this.markersLayer = L.layerGroup().addTo(this.map);
    this.timelineLayer = L.layerGroup().addTo(this.map);

    // Tap map to set coordinate for new pin
    this.map.on('click', (e) => {
      const { lat, lng } = e.latlng;
      this.updatePinCoordinates(lat, lng, 'Manual Map Tap');
    });
  },

  requestLiveLocation: function (forceRecenter = false) {
    const locStatus = document.getElementById('gps-status-pill');
    if ('geolocation' in navigator) {
      if (locStatus) {
        locStatus.className = 'text-xs px-2 py-1 rounded border border-amber-200 bg-amber-50 text-amber-800 flex items-center gap-1.5 font-medium whitespace-nowrap shrink-0';
        locStatus.innerHTML = '<span class="w-2 h-2 rounded-full bg-amber-500 shrink-0 inline-block"></span><span>Locating GPS...</span>';
      }
      navigator.geolocation.getCurrentPosition(
        (pos) => {
          this.currentCoords.lat = pos.coords.latitude;
          this.currentCoords.lon = pos.coords.longitude;
          if (locStatus) {
            locStatus.className = 'text-xs px-2 py-1 rounded border border-emerald-200 bg-emerald-50 text-emerald-800 flex items-center gap-1.5 font-medium whitespace-nowrap shrink-0';
            locStatus.innerHTML = '<span class="w-2 h-2 rounded-full bg-emerald-600 shrink-0 inline-block"></span><span>GPS Active</span>';
          }
          this.updatePinCoordinates(this.currentCoords.lat, this.currentCoords.lon, 'High Accuracy Device GPS');

          if (this.map) {
            const hasMapFilter = Boolean(
              document.getElementById('map-filter-county')?.value ||
              document.getElementById('map-filter-subcounty')?.value ||
              document.getElementById('map-filter-area')?.value ||
              document.getElementById('map-filter-search')?.value?.trim()
            );
            if (forceRecenter || (!hasMapFilter && (!this.locationsList || this.locationsList.length === 0))) {
              this.map.setView([this.currentCoords.lat, this.currentCoords.lon], 16);
            }
            if (this.userLocationMarker) {
              this.userLocationMarker.setLatLng([this.currentCoords.lat, this.currentCoords.lon]);
            } else {
              this.userLocationMarker = L.circleMarker([this.currentCoords.lat, this.currentCoords.lon], {
                radius: 8,
                fillColor: '#0284c7',
                color: '#ffffff',
                weight: 2,
                opacity: 1,
                fillOpacity: 0.9
              }).addTo(this.map).bindPopup('<b>Your Current Position</b>');
            }
          }
        },
        (err) => {
          if (locStatus) {
            locStatus.className = 'text-xs px-2 py-1 rounded border border-slate-200 bg-slate-100 text-slate-600 flex items-center gap-1.5 font-medium whitespace-nowrap shrink-0';
            locStatus.innerHTML = '<span class="w-2 h-2 rounded-full bg-slate-400 shrink-0 inline-block"></span><span>GPS Default</span>';
          }
        },
        { enableHighAccuracy: true, timeout: 10000, maximumAge: 10000 }
      );
    }
  },

  updatePinCoordinates: function (lat, lon, sourceLabel) {
    const latInp = document.getElementById('pin-lat');
    const lonInp = document.getElementById('pin-lon');
    const displayEl = document.getElementById('coords-badge-display');
    if (latInp) latInp.value = lat.toFixed(6);
    if (lonInp) lonInp.value = lon.toFixed(6);
    if (displayEl) {
      displayEl.textContent = `${lat.toFixed(5)}, ${lon.toFixed(5)} (${sourceLabel || 'Selected'})`;
    }
    // Check for duplicate proximity
    this.runDuplicateCheck();
  },

  // -----------------------------------------------------------
  // LOAD DATA & DROPDOWNS
  // -----------------------------------------------------------
  countyPinCounts: {},
  pinnedAreasData: [],
  markerMap: {},
  renderedMarkerLatLngs: [],
  _mapSearchTimer: null,

  loadCounties: async function () {
    try {
      const res = await fetch('api/locations.php?action=counties');
      const data = await res.json();
      if (data.success && data.counties) {
        this.countiesData = data.counties;
        this.countyPinCounts = data.county_counts || {};
        this.pinnedAreasData = data.pinned_areas || [];
        this.populateCountyDropdowns();
        const curCounty = document.getElementById('map-filter-county')?.value || '';
        const curSub = document.getElementById('map-filter-subcounty')?.value || '';
        this.populateMapFilterAreas(curCounty, curSub);
      }
    } catch (e) {
      console.log('Error loading counties:', e);
    }
  },

  populateCountyDropdowns: function () {
    const countySelect = document.getElementById('pin-county');
    const filterCounty = document.getElementById('map-filter-county');

    const allCounties = Object.keys(this.countiesData || {}).sort();

    if (countySelect) {
      const prevPinCounty = countySelect.value || '';
      let pinOpts = '<option value="">-- Select County --</option>';
      allCounties.forEach(c => {
        pinOpts += `<option value="${this.esc(c)}">${this.esc(c)}</option>`;
      });
      countySelect.innerHTML = pinOpts;
      if (prevPinCounty && allCounties.includes(prevPinCounty)) countySelect.value = prevPinCounty;
    }

    if (filterCounty) {
      const prevFilterCounty = filterCounty.value || '';
      const withPins = allCounties
        .filter(c => (this.countyPinCounts[c] || 0) > 0)
        .sort((a, b) => (this.countyPinCounts[b] || 0) - (this.countyPinCounts[a] || 0));
      const withoutPins = allCounties.filter(c => !(this.countyPinCounts[c] > 0));

      let fOpts = '<option value="">All Counties</option>';
      if (withPins.length > 0) {
        fOpts += '<optgroup label="Counties with Marked Pins">';
        withPins.forEach(c => {
          const cnt = this.countyPinCounts[c] || 0;
          fOpts += `<option value="${this.esc(c)}">${this.esc(c)} (${cnt} pin${cnt === 1 ? '' : 's'})</option>`;
        });
        fOpts += '</optgroup>';
      }
      if (withoutPins.length > 0) {
        fOpts += '<optgroup label="Other Counties">';
        withoutPins.forEach(c => {
          fOpts += `<option value="${this.esc(c)}">${this.esc(c)}</option>`;
        });
        fOpts += '</optgroup>';
      }
      filterCounty.innerHTML = fOpts;
      if (prevFilterCounty && allCounties.includes(prevFilterCounty)) {
        filterCounty.value = prevFilterCounty;
      }
    }
  },

  populateMapFilterSubCounties: function (countyName) {
    const filterSubCounty = document.getElementById('map-filter-subcounty');
    if (!filterSubCounty) return;

    if (!countyName || !this.countiesData[countyName] || Object.keys(this.countiesData[countyName]).length === 0) {
      filterSubCounty.innerHTML = '<option value="">All Sub-Counties</option>';
      filterSubCounty.disabled = true;
      filterSubCounty.value = '';
      this.populateMapFilterAreas(countyName, '');
      return;
    }

    let options = `<option value="">All Sub-Counties in ${this.esc(countyName)}</option>`;
    const subCounties = this.countiesData[countyName];
    for (let sc in subCounties) {
      options += `<option value="${this.esc(sc)}">${this.esc(sc)}</option>`;
    }
    filterSubCounty.innerHTML = options;
    filterSubCounty.disabled = false;
    this.populateMapFilterAreas(countyName, '');
  },

  populateMapFilterAreas: function (countyName, subCountyName) {
    const filterArea = document.getElementById('map-filter-area');
    if (!filterArea) return;

    const prevArea = filterArea.value || '';
    const cLower = (countyName || '').trim().toLowerCase();
    const scLower = (subCountyName || '').trim().toLowerCase();

    // Aggregate marked areas matching county / sub-county
    const markedMap = new Map();
    (this.pinnedAreasData || []).forEach(a => {
      const ac = (a.county || '').trim();
      const asc = (a.sub_county || '').trim();
      const aw = (a.area_ward || '').trim();
      if (!aw) return;
      if (cLower && ac.toLowerCase() !== cLower) return;
      if (scLower && asc.toLowerCase() !== scLower) return;
      const key = aw.toLowerCase();
      if (!markedMap.has(key)) {
        markedMap.set(key, { name: aw, county: ac, count: 0 });
      }
      markedMap.get(key).count += parseInt(a.pin_count || 0);
    });

    // Also include catalog wards for the chosen county/sub-county
    const extraWards = [];
    if (countyName && this.countiesData[countyName]) {
      const scObj = this.countiesData[countyName];
      const scKeys = subCountyName && scObj[subCountyName] ? [subCountyName] : Object.keys(scObj);
      scKeys.forEach(sc => {
        (scObj[sc] || []).forEach(w => {
          const cleanW = String(w || '').trim();
          if (cleanW && !markedMap.has(cleanW.toLowerCase()) && !extraWards.some(x => x.toLowerCase() === cleanW.toLowerCase())) {
            extraWards.push(cleanW);
          }
        });
      });
    }

    const markedArr = Array.from(markedMap.values()).sort((a, b) => b.count - a.count || a.name.localeCompare(b.name));
    extraWards.sort((a, b) => a.localeCompare(b));

    let opts = `<option value="">${countyName ? 'All Areas in ' + this.esc(countyName) : 'All Marked Areas'}</option>`;
    if (markedArr.length > 0) {
      opts += '<optgroup label="Marked Areas (With Pins)">';
      markedArr.forEach(m => {
        const suffix = (!countyName && m.county) ? ` — ${m.county}` : '';
        opts += `<option value="${this.esc(m.name)}">${this.esc(m.name)}${this.esc(suffix)} (${m.count} pin${m.count === 1 ? '' : 's'})</option>`;
      });
      opts += '</optgroup>';
    }
    if (extraWards.length > 0) {
      opts += '<optgroup label="Other Areas / Wards">';
      extraWards.forEach(w => {
        opts += `<option value="${this.esc(w)}">${this.esc(w)}</option>`;
      });
      opts += '</optgroup>';
    }

    filterArea.innerHTML = opts;
    const validVals = [...markedArr.map(m => m.name), ...extraWards];
    if (prevArea && validVals.includes(prevArea)) {
      filterArea.value = prevArea;
    } else {
      filterArea.value = '';
    }
  },

  populateSubCounties: function (countyName) {
    const subCountySelect = document.getElementById('pin-sub-county');
    const wardSelect = document.getElementById('pin-ward-select');
    if (!subCountySelect) return;

    if (!countyName || !this.countiesData[countyName]) {
      subCountySelect.innerHTML = '<option value="">-- Select County first --</option>';
      if (wardSelect) {
        wardSelect.innerHTML = '<option value="">-- Select Sub-County first --</option>';
      }
      return;
    }

    let options = `<option value="">-- Select Sub-County in ${countyName} --</option>`;
    const subCounties = this.countiesData[countyName];
    for (let sc in subCounties) {
      options += `<option value="${sc}">${sc}</option>`;
    }
    subCountySelect.innerHTML = options;
    if (wardSelect) {
      wardSelect.innerHTML = '<option value="">-- Select Sub-County first --</option>';
    }
  },

  populateWards: function (countyName, subCountyName) {
    const wardSelect = document.getElementById('pin-ward-select');
    if (!wardSelect) return;

    if (!countyName || !subCountyName || !this.countiesData[countyName] || !this.countiesData[countyName][subCountyName]) {
      wardSelect.innerHTML = '<option value="">-- Select Sub-County first --</option>';
      return;
    }

    let options = `<option value="">-- Select Key Hub in ${subCountyName} --</option>`;
    const wards = this.countiesData[countyName][subCountyName];
    wards.forEach(w => {
      options += `<option value="${w}">${w}</option>`;
    });
    options += '<option value="custom">+ Other / Custom Landmark</option>';
    wardSelect.innerHTML = options;
  },

  loadPartsCatalog: async function () {
    try {
      const res = await fetch('api/sales.php?action=parts_catalog');
      const data = await res.json();
      if (data.success && data.catalog) {
        this.partsCatalog = data.catalog;
        this.renderPartsCheckboxes();
      }
    } catch (e) {
      console.log('Error loading parts catalog:', e);
    }
  },

  renderPartsCheckboxes: function () {
    const container = document.getElementById('parts-checklist-container');
    if (!container) return;

    let html = '';
    for (let key in this.partsCatalog) {
      const item = this.partsCatalog[key];
      const isPkg = key === 'full_exterior_package' || key.includes('full');
      html += `
        <label class="flex items-center justify-between p-3 rounded border ${isPkg ? 'border-sky-600 bg-sky-50 text-slate-900 font-semibold' : 'border-slate-200 bg-white text-slate-800'} text-xs cursor-pointer hover:border-slate-300">
          <div class="flex items-center space-x-2.5">
            <input type="checkbox" name="parts[]" value="${item.name}" data-key="${key}" data-price="${item.price}" class="part-checkbox rounded border-slate-300 text-sky-600 focus:ring-0">
            <span>${item.name}</span>
          </div>
          <span class="font-mono font-bold text-slate-900">KES ${item.price.toLocaleString()}</span>
        </label>
      `;
    }
    container.innerHTML = html;

    // Attach price change calculation
    container.querySelectorAll('.part-checkbox').forEach(cb => {
      cb.addEventListener('change', () => this.calculateSalesTotal());
    });
  },

  calculateSalesTotal: function () {
    const checkboxes = document.querySelectorAll('.part-checkbox:checked');
    let total = 0;
    checkboxes.forEach(cb => {
      total += parseFloat(cb.getAttribute('data-price') || 0);
    });

    const discountInp = document.getElementById('sale-discount');
    const discount = parseFloat(discountInp ? discountInp.value : 0) || 0;
    const finalTotal = Math.max(0, total - discount);

    const totalDisplay = document.getElementById('sale-total-display');
    const totalInput = document.getElementById('sale-total-amount');
    const paidInput = document.getElementById('sale-paid-amount');

    if (totalDisplay) totalDisplay.textContent = 'KES ' + finalTotal.toLocaleString();
    if (totalInput) totalInput.value = total;
    const payNowChecked = document.getElementById('sale-pay-now-toggle')?.checked;
    if (paidInput) {
      if (payNowChecked && !paidInput.dataset.manual) {
        paidInput.value = finalTotal;
      } else if (!payNowChecked) {
        paidInput.value = 0;
      }
    }
    this.updateBookingCommissionPreview();
  },

  copyPochiNumber: function (btn) {
    const num = '0112831700';
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(num).then(() => {
        if (btn) {
          const orig = btn.textContent;
          btn.textContent = 'Copied!';
          setTimeout(() => { btn.textContent = orig; }, 1800);
        }
      }).catch(() => App.notify('M-PESA Pochi La Biashara Number: ' + num + ' (LEOIVARD ONGULE)'));
    } else {
      App.notify('M-PESA Pochi La Biashara Number: ' + num + ' (LEOIVARD ONGULE)');
    }
  },

  toggleBookNowPayment: function () {
    const checked = document.getElementById('sale-pay-now-toggle')?.checked;
    const wrap = document.getElementById('sale-payment-fields-wrapper');
    const paidInput = document.getElementById('sale-paid-amount');
    const payeeName = document.getElementById('sale-payee-name');
    const payeePhone = document.getElementById('sale-payee-phone');
    const totalInput = document.getElementById('sale-total-amount');
    const btnLabel = document.getElementById('btn-submit-sale-label');

    if (wrap) wrap.classList.toggle('hidden', !checked);
    if (checked) {
      if (paidInput && (!paidInput.value || parseFloat(paidInput.value) <= 0)) {
        paidInput.value = totalInput ? totalInput.value : 0;
      }
      // Pre-fill payee name/phone from client fields for convenience if empty
      const custName = document.querySelector('#sales-booking-form input[name="customer_name"]')?.value || '';
      const custPhone = document.querySelector('#sales-booking-form input[name="customer_phone"]')?.value || '';
      if (payeeName && !payeeName.value && custName) payeeName.value = custName;
      if (payeePhone && !payeePhone.value && custPhone) payeePhone.value = custPhone;
      if (btnLabel) btnLabel.textContent = 'Book Order & Submit M-Pesa Payment for Approval';
    } else {
      if (paidInput) {
        paidInput.value = 0;
        delete paidInput.dataset.manual;
      }
      if (btnLabel) btnLabel.textContent = 'Book Vehicle Order';
    }
  },

  // -----------------------------------------------------------
  // LOAD & RENDER PINNED LOCATIONS ON MAP (Multi-Pin Auto-Fit)
  // -----------------------------------------------------------
  loadLocations: async function () {
    try {
      const filterCat = document.getElementById('map-filter-category')?.value || '';
      const filterCounty = document.getElementById('map-filter-county')?.value || '';
      const filterSubCounty = document.getElementById('map-filter-subcounty')?.value || '';
      const filterArea = document.getElementById('map-filter-area')?.value || '';
      const filterSearch = document.getElementById('map-filter-search')?.value?.trim() || '';

      const hasAnyFilter = Boolean(filterCat || filterCounty || filterSubCounty || filterArea || filterSearch);
      const clearBtn = document.getElementById('btn-clear-map-filters');
      if (clearBtn) clearBtn.classList.toggle('hidden', !hasAnyFilter);

      const qs = new URLSearchParams({ action: 'list', all_marketers: '1' });
      if (filterCat) qs.set('category', filterCat);
      if (filterCounty) qs.set('county', filterCounty);
      if (filterSubCounty) qs.set('sub_county', filterSubCounty);
      if (filterArea) qs.set('area', filterArea);
      if (filterSearch) qs.set('search', filterSearch);
      if (document.getElementById('map-show-cancelled')?.checked) qs.set('include_cancelled', '1');

      const res = await fetch(`api/locations.php?${qs.toString()}`);
      const data = await res.json();
      if (data.success && Array.isArray(data.locations)) {
        this.locationsList = data.locations;
        this.renderMapMarkers(data.locations);
        this.renderLocationsFeed(data.locations);

        // Update live summary banner above map
        const summaryEl = document.getElementById('map-pins-summary-text');
        const feedCountEl = document.getElementById('locations-feed-count');
        const n = data.locations.length;
        if (feedCountEl) feedCountEl.textContent = `${n} pin${n === 1 ? '' : 's'}`;
        if (summaryEl) {
          const scopeParts = [];
          if (filterCounty) scopeParts.push(filterCounty);
          if (filterSubCounty) scopeParts.push(filterSubCounty);
          if (filterArea) scopeParts.push(filterArea);
          if (filterCat) scopeParts.push(filterCat.replace('_', ' '));
          if (filterSearch) scopeParts.push(`"${filterSearch}"`);
          const scopeText = scopeParts.length ? `in ${scopeParts.join(' • ')}` : 'across all counties';
          summaryEl.textContent = n > 0
            ? `Showing ${n} marked pin${n === 1 ? '' : 's'} ${scopeText}`
            : `No marked pins found ${scopeText}`;
        }

        // Automatically fit map to show ALL matching multiple pins (or center on selected county if 0 pins)
        if (n > 0) {
          this.fitMapToMarkers();
        } else if (filterCounty && this.map) {
          const countyCenters = {
            'Kisumu': [-0.0917, 34.7680],
            'Kakamega': [0.2827, 34.7519],
            'Nairobi': [-1.286389, 36.817223],
            'Kiambu': [-1.1714, 36.8356],
            'Machakos': [-1.5177, 37.2634],
            'Nakuru': [-0.3031, 36.0800],
            'Mombasa': [-4.0435, 39.6682],
            'Uasin Gishu': [0.5143, 35.2698],
            'Bungoma': [0.5635, 34.5606],
            'Busia': [0.4608, 34.1115],
            'Vihiga': [0.0768, 34.7223],
            'Siaya': [0.0612, 34.2881],
            'Kisii': [-0.6817, 34.7667],
            'Homa Bay': [-0.5273, 34.4571],
            'Migori': [-1.0634, 34.4731],
            'Kericho': [-0.3689, 35.2863],
            'Kajiado': [-1.8524, 36.7768],
            'Nyeri': [-0.4197, 36.9511],
            'Meru': [0.0463, 37.6559],
            'Kilifi': [-3.6305, 39.8499]
          };
          if (countyCenters[filterCounty]) {
            this.map.setView(countyCenters[filterCounty], 12);
          }
        }
      }
    } catch (e) {
      console.log('Error loading pins:', e);
    }
  },

  fitMapToMarkers: function () {
    if (!this.map) return;
    const pts = this.renderedMarkerLatLngs || [];
    if (pts.length === 0) {
      this.notify('No marked pins to show for the current filter.', 'info');
      return;
    }
    this.map.invalidateSize();
    if (pts.length === 1) {
      this.map.setView(pts[0], 16);
    } else {
      const bounds = L.latLngBounds(pts);
      this.map.fitBounds(bounds, { padding: [45, 45], maxZoom: 16 });
    }
  },

  clearMapFilters: function () {
    const setVal = (id, v) => { const el = document.getElementById(id); if (el) el.value = v; };
    setVal('map-filter-county', '');
    setVal('map-filter-subcounty', '');
    setVal('map-filter-area', '');
    setVal('map-filter-category', '');
    setVal('map-filter-search', '');
    this.populateMapFilterSubCounties('');
    this.loadLocations();
  },

  renderMapMarkers: function (locations) {
    if (!this.markersLayer) return;
    this.markersLayer.clearLayers();
    this.markerMap = {};
    this.renderedMarkerLatLngs = [];

    // Group overlapping/co-located pins (within ~13m) so multiple pins at the same hub stay individually clickable
    const coordGroups = {};
    const validLocs = [];
    locations.forEach(loc => {
      const lat = parseFloat(loc.latitude);
      const lon = parseFloat(loc.longitude);
      if (isNaN(lat) || isNaN(lon) || (lat === 0 && lon === 0)) return;
      const bucket = `${Math.round(lat * 8000)}_${Math.round(lon * 8000)}`;
      if (!coordGroups[bucket]) coordGroups[bucket] = [];
      coordGroups[bucket].push(loc);
      validLocs.push({ loc, lat, lon, bucket });
    });

    const catSvgIcons = {
      car_wash: '<svg viewBox="0 0 24 24"><path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"></path></svg>',
      auto_garage: '<svg viewBox="0 0 24 24"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"></path></svg>',
      filling_station: '<svg viewBox="0 0 24 24"><line x1="3" y1="22" x2="15" y2="22"></line><line x1="4" y1="9" x2="14" y2="9"></line><path d="M4 22V4a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v18"></path><path d="M14 13h2a2 2 0 0 1 2 2v2a2 2 0 0 0 2 2h0a2 2 0 0 0 2-2V9.83a2 2 0 0 0-.59-1.42L18 5"></path></svg>',
      spare_parts: '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>',
      other: '<svg viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7z"></path></svg>'
    };

    const bucketSeen = {};
    validLocs.forEach(({ loc, lat, lon, bucket }) => {
      let displayLat = lat;
      let displayLon = lon;
      const grp = coordGroups[bucket];
      if (grp.length > 1) {
        const idx = bucketSeen[bucket] || 0;
        bucketSeen[bucket] = idx + 1;
        const angle = (2 * Math.PI * idx) / grp.length;
        const radius = 0.00014; // ~15m visual separation
        displayLat = lat + radius * Math.cos(angle);
        displayLon = lon + radius * Math.sin(angle);
      }

      const catKey = loc.category || 'other';
      const markerSvg = catSvgIcons[catKey] || catSvgIcons.other;
      const markerHtml = `<div class="custom-pin pin-${catKey.replace('_', '-')}" style="width: 32px; height: 32px;">${markerSvg}</div>`;

      const customIcon = L.divIcon({
        className: 'div-marker',
        html: markerHtml,
        iconSize: [32, 32],
        iconAnchor: [16, 16]
      });

      const marker = L.marker([displayLat, displayLon], { icon: customIcon });
      marker.bindTooltip(`${this.esc(loc.business_name)}${loc.area_ward ? ' • ' + this.esc(loc.area_ward) : ''}`, {
        direction: 'top',
        offset: [0, -14]
      });

      const popupContent = `
        <div style="font-family: inherit; font-size: 13px; min-width: 220px; color: #0f172a;">
          <div style="font-weight: bold; font-size: 14px; margin-bottom: 2px;">${this.esc(loc.business_name)}</div>
          <div style="color: #64748b; font-size: 11px; margin-bottom: 6px;">
            <span class="badge-category badge-${catKey.replace('_', '-')}">${this.esc(catKey.replace('_', ' '))}</span> &bull; ${this.esc(loc.area_ward || '')}${loc.sub_county ? ', ' + this.esc(loc.sub_county) : ''}, ${this.esc(loc.county || '')}
          </div>
          <div style="margin: 4px 0;"><strong>Contact:</strong> ${this.esc(loc.contact_person || 'Owner')} (${this.esc(loc.phone || '')})</div>
          <div style="margin: 4px 0;"><strong>Commission:</strong> KES ${parseFloat(loc.commission_agreed || 0).toLocaleString()} / vehicle</div>
          <div style="margin: 4px 0;"><strong>Poster Placed:</strong> ${loc.poster_issued == 1 ? 'Yes (' + (loc.poster_count || 1) + ' posters)' : 'No'}</div>
          <div style="margin: 4px 0; color: #0369a1; font-weight: bold;"><strong>Leads Generated:</strong> ${loc.real_leads_count || loc.leads_count || 0} (${loc.real_sales_count || loc.sales_count || 0} completed)</div>
          ${loc.photo_url ? `<div style="margin: 6px 0;"><img src="${this.esc(loc.photo_url)}" style="width: 100%; height: 90px; object-fit: cover; border-radius: 4px; border: 1px solid #cbd5e1;"></div>` : ''}
          <div style="margin-top: 10px; display: flex; gap: 6px; flex-wrap: wrap;">
            <a href="tel:${this.esc(loc.phone || '')}" class="btn btn-secondary btn-sm" style="flex: 1; text-align: center; text-decoration: none;">Call</a>
            <button onclick="App.openEditLocationModal(${loc.id})" class="btn btn-secondary btn-sm" style="flex: 1; text-align: center;">Edit</button>
            <button onclick="App.startBookingFromPartner(${loc.id})" class="btn btn-success btn-sm" style="flex: 2; text-align: center;">Book Client</button>
          </div>
        </div>
      `;

      marker.bindPopup(popupContent);
      this.markersLayer.addLayer(marker);
      this.markerMap[loc.id] = marker;
      this.renderedMarkerLatLngs.push([displayLat, displayLon]);
    });
  },

  renderLocationsFeed: function (locations) {
    const container = document.getElementById('locations-feed-container');
    if (!container) return;

    if (locations.length === 0) {
      container.innerHTML = '<div class="text-center py-6 text-slate-400 text-xs">No marked partner locations found for the selected filter. Try clearing filters or pin a new location.</div>';
      return;
    }

    let html = '';
    locations.slice(0, 100).forEach(loc => {
      const isCancelled = (loc.status === 'cancelled');
      const catBadge = `<span class="badge-category badge-${(loc.category || 'other').replace('_', '-')}">${this.esc((loc.category || 'other').replace('_', ' '))}</span>`;
      const cancelledBadge = isCancelled ? '<span class="text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-rose-100 text-rose-800 border border-rose-200">Cancelled</span>' : '';
      const cancelOrRestoreBtn = isCancelled
        ? `<button onclick="App.restoreLocationEntry(${loc.id}, '${this.esc(loc.business_name)}')" class="btn btn-secondary btn-sm text-[11px] text-emerald-700 border-emerald-200">Restore</button>`
        : `<button onclick="App.cancelLocationEntry(${loc.id}, '${this.esc(loc.business_name)}')" class="btn btn-secondary btn-sm text-[11px] text-rose-700 border-rose-200">Cancel</button>`;
      html += `
        <div class="p-4 ${isCancelled ? 'bg-rose-50/40 border-rose-200 opacity-75' : 'bg-white border-slate-200'} rounded border flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div class="flex-1 min-w-0">
            <div class="flex items-center gap-2 flex-wrap">
              <span class="font-bold text-sm text-slate-900 truncate ${isCancelled ? 'line-through' : ''}">${this.esc(loc.business_name)}</span>
              ${catBadge}
              ${cancelledBadge}
            </div>
            <div class="text-xs text-slate-500 mt-0.5">${this.esc(loc.area_ward || '')}${loc.sub_county ? ', ' + this.esc(loc.sub_county) : ''}${loc.county ? ', ' + this.esc(loc.county) : ''}</div>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-600 mt-2">
              <span>Contact: <strong class="text-slate-900 font-mono">${this.esc(loc.phone || '')}</strong> (${this.esc(loc.contact_person || 'Manager')})</span>
              <span>Commission: <strong class="text-slate-900 font-mono">KES ${parseFloat(loc.commission_agreed || 0).toLocaleString()}</strong></span>
              <span>Poster: <strong class="${loc.poster_issued == 1 ? 'text-emerald-700' : 'text-slate-500'}">${loc.poster_issued == 1 ? 'Yes (' + (loc.poster_count || 1) + ')' : 'No'}</strong></span>
            </div>
            <div class="flex items-center gap-4 text-xs text-slate-500 mt-1">
              <span>Marketer: <span class="text-slate-700 font-medium">${this.esc(loc.marketer_name || 'Staff')}</span></span>
              <span>Leads: <strong class="text-slate-900 font-mono">${loc.real_leads_count || 0}</strong></span>
              <span>Completed Jobs: <strong class="text-emerald-700 font-mono">${loc.real_sales_count || 0}</strong></span>
            </div>
          </div>
          <div class="flex flex-wrap sm:flex-col gap-1.5 shrink-0">
            <button onclick="App.zoomToPin(${loc.latitude}, ${loc.longitude}, ${loc.id})" class="btn btn-secondary btn-sm text-[11px]">
              <svg viewBox="0 0 24 24"><polygon points="1 6 1 22 8 18 16 22 23 18 23 2 16 6 8 2 1 6"></polygon><line x1="8" y1="2" x2="8" y2="18"></line><line x1="16" y1="6" x2="16" y2="22"></line></svg>
              <span>Map</span>
            </button>
            ${!isCancelled ? `<button onclick="App.openEditLocationModal(${loc.id})" class="btn btn-secondary btn-sm text-[11px]">Edit</button>` : ''}
            ${cancelOrRestoreBtn}
            <button onclick="App.openChangeLogsModal('location', ${loc.id}, '${this.esc(loc.business_name)}')" class="btn btn-secondary btn-sm text-[11px]">Logs</button>
            ${!isCancelled ? `<button onclick="App.startBookingFromPartner(${loc.id})" class="btn btn-success btn-sm text-[11px]"><span>Book Client</span></button>` : ''}
          </div>
        </div>
      `;
    });
    container.innerHTML = html;
  },

  zoomToPin: function (lat, lon, locId) {
    this.switchView('map');
    if (this.map) {
      const marker = locId && this.markerMap ? this.markerMap[locId] : null;
      const targetLatLng = marker ? marker.getLatLng() : [lat, lon];
      this.map.setView(targetLatLng, 17);
      if (marker) {
        setTimeout(() => marker.openPopup(), 200);
      }
      document.getElementById('map')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
  },

  // -----------------------------------------------------------
  // DUPLICATE PROSPECTING PREVENTION USING LAT/LONG & PHONE
  // Handles multiple distinct locations in a 100m range cluster
  // -----------------------------------------------------------
  duplicateCheckTimeout: null,

  debounceDuplicateCheck: function () {
    clearTimeout(this.duplicateCheckTimeout);
    this.duplicateCheckTimeout = setTimeout(() => {
      this.runDuplicateCheck();
    }, 350);
  },

  runDuplicateCheck: async function () {
    const lat = document.getElementById('pin-lat')?.value || this.currentCoords.lat;
    const lon = document.getElementById('pin-lon')?.value || this.currentCoords.lon;
    const phone = document.getElementById('pin-phone')?.value || '';
    const name = document.getElementById('pin-business-name')?.value || '';

    const alertBox = document.getElementById('duplicate-alert-box');
    if (!alertBox) return;

    if (!phone && (!lat || !lon) && !name) {
      alertBox.classList.add('hidden');
      return;
    }

    try {
      const url = `api/locations.php?action=check_duplicate&lat=${lat}&lon=${lon}&phone=${encodeURIComponent(phone)}&name=${encodeURIComponent(name)}`;
      const res = await fetch(url);
      const data = await res.json();

      // Case 1: HARD DUPLICATE (Matching Phone Number OR Same Establishment within 100m)
      if (data.has_duplicate && data.hard_duplicates && data.hard_duplicates.length > 0) {
        const dup = data.hard_duplicates[0];
        const loc = dup.location;
        alertBox.className = 'alert-box alert-danger';
        alertBox.classList.remove('hidden');
        alertBox.innerHTML = `
          <div class="flex items-start gap-3">
            <svg class="w-5 h-5 text-red-700 shrink-0 stroke-2" viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
            <div class="flex-1">
              <div class="font-bold text-sm text-red-900">Duplicate Partner Detected</div>
              <p class="text-xs text-red-800 mt-1">
                <strong>"${loc.business_name}"</strong> was already pinned by <strong>${loc.marketer_name || 'Another Marketer'}</strong> on ${loc.created_at.substring(0, 10)}.
              </p>
              <div class="mt-2 p-2 bg-red-100/70 border border-red-300 rounded text-xs font-mono text-red-950">
                ${dup.reason}
              </div>
              <div class="mt-3 flex flex-wrap gap-2 items-center">
                <button type="button" onclick="App.startBookingFromPartner(${loc.id})" class="btn btn-success btn-sm">
                  Book Tagging for Existing Partner
                </button>
                <label class="text-xs text-slate-700 flex items-center gap-1.5 cursor-pointer ml-1">
                  <input type="checkbox" id="override-dup-checkbox" name="override_duplicate" value="1" class="rounded border-slate-300">
                  <span>Manager Override (Separate Branch)</span>
                </label>
              </div>
            </div>
          </div>
        `;
        return;
      }

      // Case 2: MULTIPLE LOCATIONS WITHIN 100M HUB (Legitimate Neighbors, Different Phones)
      if (data.nearby_neighbors && data.nearby_neighbors.length > 0) {
        let neighborItems = '';
        data.nearby_neighbors.forEach(n => {
          neighborItems += `
            <div class="flex justify-between items-center py-1 border-b border-blue-200 text-xs">
              <span class="font-medium text-slate-800">${n.business_name} <span class="text-slate-500">(${n.category.replace('_', ' ')})</span></span>
              <span class="text-slate-700 font-mono">${n.distance_meters}m away &bull; Tel: ${n.phone}</span>
            </div>
          `;
        });

        alertBox.className = 'alert-box alert-info';
        alertBox.classList.remove('hidden');
        alertBox.innerHTML = `
          <div class="flex items-start gap-3">
            <svg class="w-5 h-5 text-blue-700 shrink-0 stroke-2" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7z"></path><circle cx="12" cy="9" r="2.5"></circle></svg>
            <div class="flex-1">
              <div class="font-bold text-xs text-blue-900 flex justify-between items-center">
                <span>100-Meter Area Cluster (${data.nearby_neighbors_count} existing neighbor partner${data.nearby_neighbors_count > 1 ? 's' : ''})</span>
                <span class="px-2 py-0.5 rounded bg-blue-100 text-blue-800 font-semibold text-[11px] border border-blue-200">Separate Business OK</span>
              </div>
              <p class="text-xs text-blue-900 mt-1">
                There are other automotive establishments within 100m of these coordinates:
              </p>
              <div class="my-2 bg-white p-2.5 rounded border border-blue-200 max-h-32 overflow-y-auto">
                ${neighborItems}
              </div>
              <p class="text-xs text-blue-950 font-medium">
                <strong>Distinct Phone & Name:</strong> Because your entered phone number and business name are unique, this will be saved as a new separate partner establishment.
              </p>
            </div>
          </div>
        `;
        return;
      }

      // No duplicate and no nearby neighbors
      alertBox.classList.add('hidden');
    } catch (e) {
      console.log('Error checking duplicate:', e);
    }
  },

  // -----------------------------------------------------------
  // RECORD PINNED LOCATION FORM SUBMISSION
  // -----------------------------------------------------------
  submitPinForm: async function (e) {
    e.preventDefault();
    const form = document.getElementById('pin-location-form');
    const submitBtn = document.getElementById('btn-submit-pin');
    const msgEl = document.getElementById('pin-form-message');

    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.textContent = 'Saving & Verifying GPS...';
    }

    const formData = new FormData(form);

    try {
      const res = await fetch('api/locations.php?action=create', {
        method: 'POST',
        body: formData
      });
      const data = await res.json();

      if (data.success) {
        msgEl.className = 'alert-box alert-success mt-3';
        msgEl.textContent = 'Location pinned successfully. Added to operations timeline.';
        msgEl.classList.remove('hidden');
        form.reset();
        document.getElementById('duplicate-alert-box')?.classList.add('hidden');
        this.loadCounties();
        this.loadLocations();
        setTimeout(() => {
          msgEl.classList.add('hidden');
          this.switchView('map');
        }, 1500);
      } else {
        msgEl.className = 'alert-box alert-danger mt-3';
        msgEl.textContent = data.error || data.duplicate_reason || 'Failed to save location.';
        msgEl.classList.remove('hidden');
      }
    } catch (err) {
      msgEl.className = 'alert-box alert-danger mt-3';
      msgEl.textContent = 'Network error or server unreachable. Please check connection.';
      msgEl.classList.remove('hidden');
    } finally {
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.textContent = 'Save & Pin Location';
      }
    }
  },

  // -----------------------------------------------------------
  // VEHICLE LASER TAGGING BOOKING & SALES
  // -----------------------------------------------------------
  populateReferralPartnersDropdown: async function () {
    const select = document.getElementById('sale-referral-partner');
    if (select) {
      let options = '<option value="">-- Direct Customer (No Referral Partner) --</option>';
      this.locationsList.forEach(loc => {
        const selected = (this.selectedPartnerForBooking && this.selectedPartnerForBooking == loc.id) ? 'selected' : '';
        options += `<option value="${loc.id}" data-phone="${this.esc(loc.phone || '')}" ${selected}>${this.esc(loc.business_name)} (${this.esc(loc.area_ward || loc.county || '')}) - ${this.esc(loc.phone || '')}</option>`;
      });
      select.innerHTML = options;
    }

    const refSel = document.getElementById('sale-referrer-select');
    if (refSel) {
      try {
        const res = await fetch('api/locations.php?action=list_referrers&all=1');
        const data = await res.json();
        if (data.success && Array.isArray(data.referrers)) {
          this.referrersList = data.referrers;
          let opts = '<option value="">-- Select Recorded Referrer (or pick Partner / type M-Pesa below) --</option>';
          data.referrers.forEach(r => {
            opts += `<option value="${r.id}" data-mpesa="${this.esc(r.mpesa_number || '')}" data-loc="${r.location_id || ''}">${this.esc(r.referrer_name)} (${this.esc(r.mpesa_number)}) — ${this.esc(r.area_name || r.county || '')} [by ${this.esc(r.marketer_name || 'Staff')}]</option>`;
          });
          refSel.innerHTML = opts;
        }
      } catch (e) { }
    }
    this.updateBookingCommissionPreview();
  },

  onBookingReferrerSelect: function () {
    const refSel = document.getElementById('sale-referrer-select');
    const opt = refSel?.options[refSel.selectedIndex];
    const mpesa = opt?.getAttribute('data-mpesa') || '';
    const locId = opt?.getAttribute('data-loc') || '';
    const mpesaInp = document.getElementById('sale-referrer-mpesa');
    const partnerSel = document.getElementById('sale-referral-partner');
    if (mpesa && mpesaInp) mpesaInp.value = mpesa;
    if (locId && partnerSel) partnerSel.value = locId;
    this.updateBookingCommissionPreview();
  },

  onBookingPartnerSelect: function () {
    const partnerSel = document.getElementById('sale-referral-partner');
    const opt = partnerSel?.options[partnerSel.selectedIndex];
    const phone = opt?.getAttribute('data-phone') || '';
    const mpesaInp = document.getElementById('sale-referrer-mpesa');
    if (phone && mpesaInp && !mpesaInp.value) mpesaInp.value = phone;
    this.updateBookingCommissionPreview();
  },

  updateBookingCommissionPreview: function () {
    const box = document.getElementById('sale-commission-preview');
    if (!box) return;
    const net = parseFloat(document.getElementById('sale-total-amount')?.value || 0);
    const hasRef = !!(document.getElementById('sale-referrer-select')?.value || document.getElementById('sale-referral-partner')?.value || (document.getElementById('sale-referrer-mpesa')?.value || '').trim());
    const refComm = (hasRef && net >= 3000) ? 200 : 0;
    const mktComm = hasRef ? Math.round(net * 0.10) : 0;
    if (!hasRef) {
      box.innerHTML = '<strong>Commission Rule:</strong> Referrer gets <strong>KES 200</strong> on services &ge; KES 3,000 &bull; Marketer gets <strong>10%</strong> on any service from their recorded referrer or added area.';
      return;
    }
    box.innerHTML = `<strong>Estimated Commissions (Service: KES ${net.toLocaleString()}):</strong> Referrer: <strong>KES ${refComm.toLocaleString()}</strong>${net < 3000 ? ' <span class="text-amber-700">(below KES 3,000)</span>' : ''} &bull; Originating Marketer (10%): <strong>KES ${mktComm.toLocaleString()}</strong>`;
  },

  startBookingFromPartner: function (partnerId) {
    this.selectedPartnerForBooking = partnerId;
    this.switchView('sales');
    this.populateReferralPartnersDropdown();
    const partnerSelect = document.getElementById('sale-referral-partner');
    if (partnerSelect) partnerSelect.value = partnerId;
  },

  submitSalesBooking: async function (e) {
    e.preventDefault();
    const form = document.getElementById('sales-booking-form');
    const submitBtn = document.getElementById('btn-submit-sale');
    const msgEl = document.getElementById('sale-form-message');

    // Collect parts & structured service items
    const selectedParts = [];
    const selectedServiceItems = [];
    document.querySelectorAll('.part-checkbox:checked').forEach(cb => {
      const name = cb.value;
      const key = cb.getAttribute('data-key') || 'custom';
      const price = parseFloat(cb.getAttribute('data-price') || 0);
      selectedParts.push(name);
      selectedServiceItems.push({ key, name, qty: 1, unit_price: price, line_total: price });
    });

    if (selectedParts.length === 0) {
      App.notify('Please select at least one service / car part to include on the quotation.');
      return;
    }

    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.textContent = 'Processing Booking...';
    }

    const formData = new FormData(form);
    const payload = {};
    formData.forEach((val, key) => {
      if (key !== 'parts[]') payload[key] = val;
    });
    payload.parts_tagged = selectedParts;
    payload.service_items = selectedServiceItems;
    payload.latitude = this.currentCoords.lat;
    payload.longitude = this.currentCoords.lon;
    payload.payment_method = 'mpesa';

    const payNow = document.getElementById('sale-pay-now-toggle')?.checked;
    if (!payNow) {
      payload.paid_amount = 0;
      payload.payee_name = '';
      payload.payee_phone = '';
      payload.mpesa_confirmation_message = '';
    } else {
      const paidAmt = parseFloat(payload.paid_amount || 0);
      if (!payload.payee_name || !payload.payee_name.trim()) {
        App.notify('Please enter the Payee Name.');
        if (submitBtn) { submitBtn.disabled = false; }
        return;
      }
      if (!payload.payee_phone || payload.payee_phone.replace(/[^0-9]/g, '').length < 9) {
        App.notify('Please enter a valid Payee M-Pesa Number.');
        if (submitBtn) { submitBtn.disabled = false; }
        return;
      }
      if (paidAmt <= 0) {
        App.notify('Please enter the M-Pesa Amount Paid (KES), or uncheck "Register M-Pesa Payment Now" to book without paying yet.');
        if (submitBtn) { submitBtn.disabled = false; }
        return;
      }
      if ((payload.mpesa_confirmation_message || '').trim().length < 30) {
        App.notify('Paste the FULL M-Pesa confirmation message sent to M-PESA POCHI LA BIASHARA 0112831700 (LEOIVARD ONGULE).');
        if (submitBtn) { submitBtn.disabled = false; }
        return;
      }
    }

    try {
      const res = await fetch('api/sales.php?action=create', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
      const data = await res.json();

      if (data.success) {
        msgEl.className = 'alert-box alert-success mt-3';
        msgEl.innerHTML = `
          <div class="font-bold">Quotation ${this.esc(data.booking_ref)} booked!</div>
          <div class="text-xs mt-0.5">${this.esc(data.message || '')}</div>
          <div class="flex flex-wrap gap-2 mt-2.5">
            <button type="button" onclick="App.viewReceiptForBooking(${data.booking_id})" class="btn btn-success btn-sm text-[11px]">View / Download Quotation</button>
            <button type="button" onclick="App.openEditBookingModal(${data.booking_id})" class="btn btn-secondary btn-sm text-[11px]">Edit Quotation Services</button>
          </div>
        `;
        msgEl.classList.remove('hidden');
        this.notify(`Quotation ${data.booking_ref} created. You can download or edit services now.`, 'success');
        form.reset();
        const toggle = document.getElementById('sale-pay-now-toggle');
        if (toggle) toggle.checked = false;
        this.toggleBookNowPayment();
        const prev = document.getElementById('mpesa-analysis-preview');
        if (prev) prev.innerHTML = '';
        this.calculateSalesTotal();
        this.loadBookedOrders();
      } else {
        msgEl.className = 'alert-box alert-danger mt-3';
        msgEl.textContent = data.error || 'Failed to book order.';
        msgEl.classList.remove('hidden');
      }
    } catch (err) {
      msgEl.className = 'alert-box alert-danger mt-3';
      msgEl.textContent = 'Connection error.';
      msgEl.classList.remove('hidden');
    } finally {
      if (submitBtn) {
        submitBtn.disabled = false;
        const lbl = document.getElementById('btn-submit-sale-label');
        if (lbl) lbl.textContent = document.getElementById('sale-pay-now-toggle')?.checked ? 'Book Order & Submit M-Pesa Payment for Approval' : 'Book Vehicle Order';
      }
    }
  },

  // -----------------------------------------------------------
  // BOOKED ORDERS LIST & REGISTER M-PESA PAYMENT MODAL
  // -----------------------------------------------------------
  bookedOrdersCache: [],

  loadBookedOrders: async function () {
    const container = document.getElementById('booked-orders-list');
    if (!container) return;
    const search = document.getElementById('booked-orders-search')?.value || '';
    try {
      const res = await fetch(`api/sales.php?action=list&search=${encodeURIComponent(search)}`);
      const data = await res.json();
      if (data.success && Array.isArray(data.bookings)) {
        this.bookedOrdersCache = data.bookings;
        this.renderBookedOrders(data.bookings);
      }
    } catch (e) {
      container.innerHTML = '<div class="text-xs text-rose-600 text-center py-4">Error loading booked orders.</div>';
    }
  },

  renderBookedOrders: function (bookings) {
    const container = document.getElementById('booked-orders-list');
    if (!container) return;
    if (!bookings.length) {
      container.innerHTML = '<div class="text-center py-6 text-slate-400 text-xs">No booked orders yet. Create a booking above — no payment required upfront.</div>';
      return;
    }

    container.innerHTML = bookings.slice(0, 40).map(b => {
      const appStatus = b.payment_approval_status || 'awaiting_payment';
      const isCancelled = (b.order_status === 'cancelled' || !!b.is_cancelled);
      const isLocked = !isCancelled && (!!b.is_locked_sales_order || appStatus === 'approved' || b.order_status === 'completed');
      const hasPayment = (parseFloat(b.paid_amount || 0) > 0 || appStatus === 'approved' || appStatus === 'pending_approval');
      const net = Math.max(0, parseFloat(b.total_amount || 0) - parseFloat(b.discount_amount || 0));
      const svcCount = (b.service_items_list && b.service_items_list.length)
        ? b.service_items_list.length
        : (b.parts_tagged_list ? b.parts_tagged_list.length : 0);
      const isMgr = (this.currentUser?.role === 'admin' || this.currentUser?.role === 'manager');

      const docPill = isCancelled
        ? '<span class="text-[10px] bg-rose-700 text-white border border-rose-700 px-1.5 py-0.5 rounded font-bold uppercase">Cancelled</span>'
        : (isLocked
          ? `<span class="text-[10px] bg-slate-900 text-white border border-slate-900 px-1.5 py-0.5 rounded font-bold uppercase">Locked Sales Order${b.lock_trigger ? ' &bull; ' + this.esc(b.lock_trigger) : ''}</span>`
          : '<span class="text-[10px] bg-indigo-100 text-indigo-800 border border-indigo-300 px-1.5 py-0.5 rounded font-bold uppercase">Quotation &bull; Editable</span>');

      let payPill = '';
      if (isCancelled) {
        payPill = b.cancel_reason ? `<span class="text-[10px] text-rose-700 italic">Reason: ${this.esc(b.cancel_reason)}</span>` : '';
      } else if (appStatus === 'approved') {
        payPill = '<span class="text-[10px] bg-emerald-100 text-emerald-800 border border-emerald-300 px-1.5 py-0.5 rounded font-bold uppercase">Payment Approved</span>';
      } else if (appStatus === 'pending_approval') {
        payPill = '<span class="text-[10px] bg-sky-100 text-sky-800 border border-sky-300 px-1.5 py-0.5 rounded font-bold uppercase">Pending Manager Approval</span>';
      } else if (appStatus === 'rejected') {
        payPill = '<span class="text-[10px] bg-rose-100 text-rose-800 border border-rose-300 px-1.5 py-0.5 rounded font-bold uppercase">Payment Rejected</span>';
      } else {
        payPill = '<span class="text-[10px] bg-amber-100 text-amber-900 border border-amber-300 px-1.5 py-0.5 rounded font-bold uppercase">Awaiting Payment</span>';
      }

      const canRegister = (!isCancelled && appStatus !== 'approved');
      const canResetQuote = (isCancelled || isLocked) && (isMgr || (!isLocked && parseInt(b.marketer_id) === parseInt(this.currentUser?.id)));
      const canCancelPay = (!isCancelled && hasPayment) && (appStatus !== 'approved' || isMgr);
      const canCancelOrder = (!isCancelled) && (!isLocked || isMgr);

      return `
        <div class="border ${isCancelled ? 'border-rose-200 bg-rose-50/40 opacity-80' : (isLocked ? 'border-slate-300 bg-slate-50/40' : 'border-indigo-200 bg-white')} rounded p-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
          <div class="min-w-0">
            <div class="flex items-center gap-1.5 flex-wrap">
              <span class="font-mono font-bold text-sm text-slate-900 ${isCancelled ? 'line-through' : ''}">${this.esc(b.vehicle_reg)}</span>
              ${docPill}
              ${payPill}
            </div>
            <div class="text-[11px] text-slate-600 mt-0.5">
              <strong>${this.esc(b.customer_name)}</strong> (${this.esc(b.customer_phone)})${b.vehicle_make_model ? ' &bull; ' + this.esc(b.vehicle_make_model) : ''} &bull; <span class="font-mono text-slate-400">${this.esc(b.booking_ref)}</span>
            </div>
            <div class="text-[11px] text-slate-500 mt-0.5">
              <span>${svcCount} service${svcCount === 1 ? '' : 's'}</span> &bull;
              Total: <strong class="font-mono text-slate-900">KES ${net.toLocaleString()}</strong>
              ${parseFloat(b.paid_amount || 0) > 0 ? ` &bull; Paid: <strong class="font-mono text-emerald-700">KES ${parseFloat(b.paid_amount).toLocaleString()}</strong>` : ''}
              ${b.payee_name ? ` &bull; Payee: <strong>${this.esc(b.payee_name)}</strong> (${this.esc(b.payee_phone || '')})` : ''}
            </div>
          </div>
          <div class="flex flex-wrap items-center gap-1.5 shrink-0">
            <button type="button" onclick="App.viewReceiptForBooking(${b.id})" class="btn btn-success btn-sm text-[11px]">${isCancelled ? 'Void Slip' : (isLocked ? 'Sales Order Receipt' : 'Quotation Slip')}</button>
            ${!isCancelled ? `<button type="button" onclick="App.openEditBookingModal(${b.id})" class="btn btn-secondary btn-sm text-[11px]">${isLocked ? 'Edit Order' : 'Edit Quotation'}</button>` : ''}
            ${canRegister ? `<button type="button" onclick="App.openRegisterPaymentModal(${b.id})" class="btn btn-primary btn-sm text-[11px]">${appStatus === 'pending_approval' ? 'Edit Payment' : 'Register M-Pesa Payment'}</button>` : ''}
            ${(!isCancelled && appStatus === 'approved' && isMgr) ? `<button type="button" onclick="App.openEditPaymentModal(${b.id})" class="btn btn-secondary btn-sm text-[11px]">Edit Payment</button>` : ''}
            ${canCancelPay ? `<button type="button" onclick="App.cancelPayment(${b.id}, ${appStatus === 'approved' ? 'true' : 'false'})" class="btn btn-secondary btn-sm text-[11px] text-amber-800 border-amber-300">Cancel Payment</button>` : ''}
            ${canResetQuote ? `<button type="button" onclick="App.resetOrderToQuotation(${b.id}, ${(isLocked || appStatus === 'approved' || parseFloat(b.paid_amount || 0) > 0) ? 'true' : 'false'})" class="btn btn-secondary btn-sm text-[11px] text-indigo-700 border-indigo-200">Set to Quotation</button>` : ''}
            ${canCancelOrder ? `<button type="button" onclick="App.cancelOrder(${b.id}, ${isLocked ? 'true' : 'false'})" class="btn btn-secondary btn-sm text-[11px] text-rose-700 border-rose-200">${isLocked ? 'Cancel Invoice' : 'Cancel'}</button>` : ''}
            <button type="button" onclick="App.openChangeLogsModal('booking_or_payment', ${b.id}, '${this.esc(b.booking_ref)} (${this.esc(b.vehicle_reg)})')" class="btn btn-secondary btn-sm text-[11px]">Logs</button>
          </div>
        </div>
      `;
    }).join('');
  },

  // -----------------------------------------------------------
  // CANCEL INVOICE / SET BACK TO QUOTATION / CANCEL PAYMENT / CANCEL ANY ENTRY
  // -----------------------------------------------------------
  cancelOrder: async function (bookingId, isLockedOrder = false) {
    if (isLockedOrder && !await this.ensureFinancialUnlocked()) return;
    const reason = await this.promptDialog(
      isLockedOrder
        ? 'Cancel this Locked Sales Order / Invoice? Revenue and commissions will be reversed and logged. Enter reason:'
        : 'Cancel this Quotation entry? Enter reason (optional):',
      { title: isLockedOrder ? 'Cancel Invoice / Sales Order' : 'Cancel Quotation', placeholder: 'e.g. Duplicate entry / client cancelled', confirmText: 'Cancel Entry', tone: 'danger' }
    );
    if (reason === null) return;
    try {
      const res = await fetch('api/sales.php?action=cancel_order', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: bookingId, reason })
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Entry cancelled.', 'success');
        this.loadBookedOrders();
        this.loadJobsQueue();
        this.loadDashboardChangeLogs();
        this.loadPendingApprovals();
        if (this.currentReceiptData?.booking && parseInt(this.currentReceiptData.booking.id) === parseInt(bookingId)) {
          this.loadThermalReceipt(bookingId);
        }
      } else {
        this.notify(data.error || 'Failed to cancel entry.', 'error');
      }
    } catch (e) {
      this.notify('Network error cancelling entry.', 'error');
    }
  },

  resetOrderToQuotation: async function (bookingId, needsUnlock = false) {
    if (needsUnlock && !await this.ensureFinancialUnlocked()) return;
    const reason = await this.promptDialog(
      'Set this record back to an editable QUOTATION? Any lock/cancellation/payment on it will be cleared so services can be edited again. Enter reason:',
      { title: 'Set Back to Quotation', placeholder: 'e.g. Client wants to add/remove services', confirmText: 'Set to Quotation', tone: 'primary' }
    );
    if (reason === null) return;
    try {
      const res = await fetch('api/sales.php?action=reset_to_quotation', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: bookingId, reason })
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Set back to editable Quotation.', 'success');
        this.loadBookedOrders();
        this.loadJobsQueue();
        this.loadDashboardChangeLogs();
        this.loadPendingApprovals();
        if (this.currentReceiptData?.booking && parseInt(this.currentReceiptData.booking.id) === parseInt(bookingId)) {
          this.loadThermalReceipt(bookingId);
        }
      } else {
        this.notify(data.error || 'Failed to reset to quotation.', 'error');
      }
    } catch (e) {
      this.notify('Network error resetting to quotation.', 'error');
    }
  },

  cancelPayment: async function (bookingId, wasApproved = false) {
    if (wasApproved && !await this.ensureFinancialUnlocked()) return;
    const reason = await this.promptDialog(
      wasApproved
        ? 'Cancel this APPROVED M-Pesa payment? The booking will remain open with full balance due and the M-Pesa code will be freed. Enter reason:'
        : 'Cancel this pending M-Pesa payment? Enter reason:',
      { title: 'Cancel Payment', placeholder: 'e.g. Wrong M-Pesa message pasted / reversed', confirmText: 'Cancel Payment', tone: 'danger' }
    );
    if (reason === null) return;
    try {
      const res = await fetch('api/sales.php?action=cancel_payment', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: bookingId, reason })
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Payment cancelled.', 'success');
        this.loadBookedOrders();
        this.loadJobsQueue();
        this.loadDashboardChangeLogs();
        this.loadPendingApprovals();
        if (this.currentReceiptData?.booking && parseInt(this.currentReceiptData.booking.id) === parseInt(bookingId)) {
          this.loadThermalReceipt(bookingId);
        }
      } else {
        this.notify(data.error || 'Failed to cancel payment.', 'error');
      }
    } catch (e) {
      this.notify('Network error cancelling payment.', 'error');
    }
  },

  cancelExpense: async function (expenseId, wasApproved = false) {
    if (wasApproved && !await this.ensureFinancialUnlocked()) return;
    const reason = await this.promptDialog(
      wasApproved
        ? 'Cancel this APPROVED expense? It will be removed from P&L totals and logged. Enter reason:'
        : 'Cancel this expense entry? Enter reason:',
      { title: 'Cancel Expense Entry', placeholder: 'e.g. Entered in error / duplicate', confirmText: 'Cancel Expense', tone: 'danger' }
    );
    if (reason === null) return;
    try {
      const res = await fetch('api/accounting.php?action=cancel_expense', {
        method: 'POST',
        headers: this.getAuthHeaders({ 'Content-Type': 'application/json' }),
        body: JSON.stringify({ id: expenseId, reason })
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Expense cancelled.', 'success');
        await this.loadAccountingData();
        this.loadDashboardChangeLogs();
      } else {
        this.notify(data.error || 'Unable to cancel expense.', 'error');
      }
    } catch (e) {
      this.notify('Network error cancelling expense.', 'error');
    }
  },

  restoreExpense: async function (expenseId) {
    const ok = await this.confirmDialog('Restore this cancelled expense back to Pending Approval?', { title: 'Restore Expense', confirmText: 'Restore', tone: 'primary' });
    if (!ok) return;
    try {
      const res = await fetch('api/accounting.php?action=restore_expense', {
        method: 'POST',
        headers: this.getAuthHeaders({ 'Content-Type': 'application/json' }),
        body: JSON.stringify({ id: expenseId })
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Expense restored to Pending.', 'success');
        await this.loadAccountingData();
        this.loadDashboardChangeLogs();
      } else {
        this.notify(data.error || 'Unable to restore expense.', 'error');
      }
    } catch (e) {
      this.notify('Network error restoring expense.', 'error');
    }
  },

  cancelLocationEntry: async function (locId, name) {
    const reason = await this.promptDialog(
      `Cancel pinned location "${name}"? It will be removed from the active map and logged.`,
      { title: 'Cancel Location Entry', placeholder: 'e.g. Wrong pin / business closed', confirmText: 'Cancel Location', tone: 'danger' }
    );
    if (reason === null) return;
    try {
      const res = await fetch('api/locations.php?action=cancel_location', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: locId, reason })
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Location entry cancelled.', 'success');
        this.loadCounties();
        this.loadLocations();
        this.loadDashboardChangeLogs();
      } else {
        this.notify(data.error || 'Failed to cancel location.', 'error');
      }
    } catch (e) {
      this.notify('Network error cancelling location.', 'error');
    }
  },

  restoreLocationEntry: async function (locId, name) {
    const ok = await this.confirmDialog(`Restore cancelled location "${name}" back to the active map?`, { title: 'Restore Location', confirmText: 'Restore', tone: 'primary' });
    if (!ok) return;
    try {
      const res = await fetch('api/locations.php?action=restore_location', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: locId })
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Location restored.', 'success');
        this.loadCounties();
        this.loadLocations();
        this.loadDashboardChangeLogs();
      } else {
        this.notify(data.error || 'Failed to restore location.', 'error');
      }
    } catch (e) {
      this.notify('Network error restoring location.', 'error');
    }
  },

  cancelReferrerEntry: async function (refId, name) {
    const reason = await this.promptDialog(
      `Cancel referrer entry "${name}"? It will be removed from active referrers and logged.`,
      { title: 'Cancel Referrer Entry', placeholder: 'e.g. Duplicate / wrong number', confirmText: 'Cancel Referrer', tone: 'danger' }
    );
    if (reason === null) return;
    try {
      const res = await fetch('api/locations.php?action=cancel_referrer', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: refId, reason })
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Referrer cancelled.', 'success');
        this.loadReferralsPortal();
        this.loadDashboardChangeLogs();
      } else {
        this.notify(data.error || 'Failed to cancel referrer.', 'error');
      }
    } catch (e) {
      this.notify('Network error cancelling referrer.', 'error');
    }
  },

  restoreReferrerEntry: async function (refId, name) {
    const ok = await this.confirmDialog(`Restore cancelled referrer "${name}"?`, { title: 'Restore Referrer', confirmText: 'Restore', tone: 'primary' });
    if (!ok) return;
    try {
      const res = await fetch('api/locations.php?action=restore_referrer', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: refId })
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Referrer restored.', 'success');
        this.loadReferralsPortal();
        this.loadDashboardChangeLogs();
      } else {
        this.notify(data.error || 'Failed to restore referrer.', 'error');
      }
    } catch (e) {
      this.notify('Network error restoring referrer.', 'error');
    }
  },

  openRegisterPaymentModal: function (bookingIdOrObj) {
    let bk = typeof bookingIdOrObj === 'object' ? bookingIdOrObj : null;
    if (!bk) {
      bk = (this.bookedOrdersCache || []).find(x => parseInt(x.id) === parseInt(bookingIdOrObj))
        || (this.jobsCache || []).find(x => parseInt(x.id) === parseInt(bookingIdOrObj))
        || (this.currentReceiptData?.booking && parseInt(this.currentReceiptData.booking.id) === parseInt(bookingIdOrObj) ? this.currentReceiptData.booking : null);
    }
    const id = bk ? bk.id : bookingIdOrObj;
    const modal = document.getElementById('register-payment-modal');
    if (!modal) return;

    const net = bk ? Math.max(0, parseFloat(bk.total_amount || 0) - parseFloat(bk.discount_amount || 0)) : 0;
    document.getElementById('reg-pay-booking-id').value = id;
    document.getElementById('reg-pay-booking-subtitle').textContent = bk
      ? `${bk.vehicle_reg} • ${bk.booking_ref} • Client: ${bk.customer_name} (Total: KES ${net.toLocaleString()})`
      : `Booking #${id}`;
    document.getElementById('reg-pay-name').value = (bk && (bk.payee_name || bk.customer_name)) || '';
    document.getElementById('reg-pay-phone').value = (bk && (bk.payee_phone || bk.customer_phone)) || '';
    document.getElementById('reg-pay-amount').value = bk ? (parseFloat(bk.paid_amount || 0) > 0 ? parseFloat(bk.paid_amount) : net) : '';
    document.getElementById('reg-pay-message').value = '';
    const analysisBox = document.getElementById('reg-pay-analysis');
    if (analysisBox) analysisBox.innerHTML = '';

    modal.classList.remove('hidden');
  },

  closeRegisterPaymentModal: function () {
    document.getElementById('register-payment-modal')?.classList.add('hidden');
  },

  // -----------------------------------------------------------
  // EDIT PINNED LOCATION, BOOKED CLIENT & PAYMENT (WITH AUDIT LOGS)
  // -----------------------------------------------------------
  openEditLocationModal: function (locId) {
    const loc = (this.locationsList || []).find(x => parseInt(x.id) === parseInt(locId));
    if (!loc) { this.notify('Location details not found. Please refresh.', 'warning'); return; }
    document.getElementById('edit-loc-id').value = loc.id;
    document.getElementById('edit-loc-name').value = loc.business_name || '';
    document.getElementById('edit-loc-category').value = loc.category || 'car_wash';
    document.getElementById('edit-loc-county').value = loc.county || '';
    document.getElementById('edit-loc-subcounty').value = loc.sub_county || '';
    document.getElementById('edit-loc-area').value = loc.area_ward || '';
    document.getElementById('edit-loc-contact').value = loc.contact_person || '';
    document.getElementById('edit-loc-phone').value = loc.phone || '';
    document.getElementById('edit-loc-notes').value = loc.notes || '';
    document.getElementById('edit-loc-reason').value = '';
    document.getElementById('edit-location-modal')?.classList.remove('hidden');
  },

  closeEditLocationModal: function () {
    document.getElementById('edit-location-modal')?.classList.add('hidden');
  },

  submitEditLocation: async function (e) {
    e.preventDefault();
    const btn = document.getElementById('btn-save-edit-loc');
    const orig = btn ? btn.textContent : 'Save & Log Changes';
    const payload = {
      id: parseInt(document.getElementById('edit-loc-id').value || 0),
      business_name: document.getElementById('edit-loc-name').value.trim(),
      category: document.getElementById('edit-loc-category').value,
      county: document.getElementById('edit-loc-county').value.trim(),
      sub_county: document.getElementById('edit-loc-subcounty').value.trim(),
      area_ward: document.getElementById('edit-loc-area').value.trim(),
      contact_person: document.getElementById('edit-loc-contact').value.trim(),
      phone: document.getElementById('edit-loc-phone').value.trim(),
      notes: document.getElementById('edit-loc-notes').value.trim(),
      edit_reason: document.getElementById('edit-loc-reason').value.trim()
    };
    if (btn) { btn.disabled = true; btn.textContent = 'Saving...'; }
    try {
      const res = await fetch('api/locations.php?action=update', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Pinned location updated.', 'success');
        this.closeEditLocationModal();
        this.loadCounties();
        this.loadLocations();
        this.loadDashboardChangeLogs();
      } else {
        this.notify(data.error || 'Failed to update location.', 'error');
      }
    } catch (err) {
      this.notify('Network error updating location.', 'error');
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = orig; }
    }
  },

  _editBookingState: { id: 0, isLocked: false, canEditServices: true, paidAmount: 0, items: [] },

  populateEditBookingCatalogSelect: function () {
    const sel = document.getElementById('edit-bk-catalog-select');
    if (!sel) return;
    let opts = '<option value="">-- Choose service from catalog --</option>';
    for (const key in this.partsCatalog) {
      const it = this.partsCatalog[key];
      opts += `<option value="${this.esc(key)}">${this.esc(it.name)} — KES ${parseFloat(it.price || 0).toLocaleString()}</option>`;
    }
    sel.innerHTML = opts;
  },

  renderEditBookingServices: function () {
    const list = document.getElementById('edit-bk-services-list');
    const addControls = document.getElementById('edit-bk-add-service-controls');
    if (!list) return;

    const editable = !!this._editBookingState.canEditServices;
    const items = this._editBookingState.items || [];

    if (addControls) {
      addControls.classList.toggle('hidden', !editable);
    }

    if (!items.length) {
      list.innerHTML = '<div class="text-xs text-slate-400 text-center py-2">No services added yet.</div>';
      this.recalcEditBookingTotals();
      return;
    }

    list.innerHTML = items.map((it, idx) => {
      const qty = Math.max(1, parseInt(it.qty || 1));
      const price = Math.max(0, parseFloat(it.unit_price || 0));
      const lineTotal = qty * price;
      if (!editable) {
        return `
          <div class="bg-white border border-slate-200 rounded p-2 flex items-center justify-between gap-2 text-xs">
            <div class="min-w-0">
              <div class="font-semibold text-slate-900">${this.esc(it.name)}</div>
              <div class="text-[11px] text-slate-500">Qty: ${qty} &times; KES ${price.toLocaleString()}</div>
            </div>
            <div class="font-mono font-bold text-slate-900 shrink-0">KES ${lineTotal.toLocaleString()}</div>
          </div>
        `;
      }
      return `
        <div class="bg-white border border-slate-200 rounded p-2 space-y-1.5">
          <div class="flex items-center gap-1.5">
            <input type="text" value="${this.esc(it.name)}" placeholder="Service description"
              oninput="App.updateEditBookingServiceField(${idx}, 'name', this.value)"
              class="form-control text-xs flex-1 font-medium" data-svc-name-idx="${idx}">
            <button type="button" onclick="App.removeServiceFromEditModal(${idx})" title="Remove service"
              class="w-7 h-7 rounded border border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100 font-bold text-sm leading-none shrink-0 cursor-pointer">&times;</button>
          </div>
          <div class="grid grid-cols-3 gap-1.5 items-center text-[11px]">
            <div>
              <label class="text-[10px] text-slate-500 block">Qty</label>
              <input type="number" min="1" step="1" value="${qty}"
                oninput="App.updateEditBookingServiceField(${idx}, 'qty', this.value)"
                class="form-control text-xs font-mono">
            </div>
            <div>
              <label class="text-[10px] text-slate-500 block">Unit Price (KES)</label>
              <input type="number" min="0" step="50" value="${price}"
                oninput="App.updateEditBookingServiceField(${idx}, 'unit_price', this.value)"
                class="form-control text-xs font-mono">
            </div>
            <div class="text-right pt-3">
              <div class="text-[10px] text-slate-400 uppercase">Line Total</div>
              <div id="edit-bk-line-total-${idx}" class="font-mono font-bold text-slate-900">KES ${lineTotal.toLocaleString()}</div>
            </div>
          </div>
        </div>
      `;
    }).join('');

    this.recalcEditBookingTotals();
  },

  updateEditBookingServiceField: function (idx, field, value) {
    const it = (this._editBookingState.items || [])[idx];
    if (!it) return;
    if (field === 'name') {
      it.name = value;
    } else if (field === 'qty') {
      it.qty = Math.max(1, parseInt(value || 1));
    } else if (field === 'unit_price') {
      it.unit_price = Math.max(0, parseFloat(value || 0));
    }
    it.line_total = Math.round(it.qty * it.unit_price * 100) / 100;
    const lineEl = document.getElementById(`edit-bk-line-total-${idx}`);
    if (lineEl) lineEl.textContent = 'KES ' + it.line_total.toLocaleString();
    this.recalcEditBookingTotals();
  },

  addCatalogServiceToEditModal: function () {
    if (!this._editBookingState.canEditServices) {
      this.notify('This Sales Order is locked. Services cannot be added unless App Admin unlocks financial records.', 'warning');
      return;
    }
    const sel = document.getElementById('edit-bk-catalog-select');
    const key = sel ? sel.value : '';
    if (!key || !this.partsCatalog[key]) {
      this.notify('Choose a service from the catalog dropdown first.', 'warning');
      return;
    }
    const cat = this.partsCatalog[key];
    const price = parseFloat(cat.price || 0);
    this._editBookingState.items.push({
      key,
      name: cat.name,
      qty: 1,
      unit_price: price,
      line_total: price
    });
    if (sel) sel.value = '';
    this.renderEditBookingServices();
  },

  addCustomServiceToEditModal: function () {
    if (!this._editBookingState.canEditServices) {
      this.notify('This Sales Order is locked. Services cannot be added unless App Admin unlocks financial records.', 'warning');
      return;
    }
    this._editBookingState.items.push({
      key: 'custom',
      name: '',
      qty: 1,
      unit_price: 0,
      line_total: 0
    });
    this.renderEditBookingServices();
    const lastIdx = this._editBookingState.items.length - 1;
    setTimeout(() => {
      document.querySelector(`[data-svc-name-idx="${lastIdx}"]`)?.focus();
    }, 50);
  },

  removeServiceFromEditModal: function (idx) {
    if (!this._editBookingState.canEditServices) {
      this.notify('This Sales Order is locked. Services cannot be removed unless App Admin unlocks financial records.', 'warning');
      return;
    }
    if (this._editBookingState.items.length <= 1) {
      this.notify('At least one service must remain on the quotation.', 'warning');
      return;
    }
    this._editBookingState.items.splice(idx, 1);
    this.renderEditBookingServices();
  },

  recalcEditBookingTotals: function () {
    const items = this._editBookingState.items || [];
    const subtotal = items.reduce((sum, it) => sum + (Math.max(1, parseInt(it.qty || 1)) * Math.max(0, parseFloat(it.unit_price || 0))), 0);
    const discount = Math.max(0, parseFloat(document.getElementById('edit-bk-discount')?.value || 0));
    const net = Math.max(0, subtotal - discount);
    const paid = parseFloat(this._editBookingState.paidAmount || 0);
    const bal = Math.max(0, net - paid);

    const subEl = document.getElementById('edit-bk-subtotal-display');
    const netEl = document.getElementById('edit-bk-net-display');
    const balEl = document.getElementById('edit-bk-balance-display');
    if (subEl) subEl.textContent = 'KES ' + subtotal.toLocaleString();
    if (netEl) netEl.textContent = 'KES ' + net.toLocaleString();
    if (balEl) balEl.textContent = 'KES ' + bal.toLocaleString();
  },

  openEditBookingModal: async function (bookingId) {
    let bk = null;
    try {
      const res = await fetch(`api/sales.php?action=get&id=${bookingId}`);
      const d = await res.json();
      if (d.success && d.receipt) bk = d.receipt.booking;
    } catch (e) { }
    if (!bk) {
      bk = (this.bookedOrdersCache || []).find(x => parseInt(x.id) === parseInt(bookingId))
        || (this.jobsCache || []).find(x => parseInt(x.id) === parseInt(bookingId));
    }
    if (!bk) { this.notify('Booking not found.', 'error'); return; }

    if (!this.partsCatalog || Object.keys(this.partsCatalog).length === 0) {
      await this.loadPartsCatalog();
    }
    this.populateEditBookingCatalogSelect();

    const isLocked = !!bk.is_locked_sales_order || (bk.payment_approval_status === 'approved') || (bk.order_status === 'completed');
    const isMgrOrAdmin = (this.currentUser?.role === 'admin' || this.currentUser?.role === 'manager' || this.currentUser?.actual_role === 'admin');
    const finUnlocked = !!(this.financialLock && this.financialLock.unlocked);
    const canEditServices = !isLocked || (finUnlocked && isMgrOrAdmin);

    const rawItems = Array.isArray(bk.service_items_list) && bk.service_items_list.length
      ? bk.service_items_list
      : (Array.isArray(bk.parts_tagged_list) ? bk.parts_tagged_list.map(name => ({ key: 'custom', name, qty: 1, unit_price: 0, line_total: 0 })) : []);

    this._editBookingState = {
      id: parseInt(bk.id),
      isLocked,
      canEditServices,
      paidAmount: parseFloat(bk.paid_amount || 0),
      items: rawItems.map(it => ({
        key: it.key || 'custom',
        name: it.name || '',
        qty: Math.max(1, parseInt(it.qty || 1)),
        unit_price: Math.max(0, parseFloat(it.unit_price || 0)),
        line_total: Math.max(0, parseFloat(it.line_total || ((it.qty || 1) * (it.unit_price || 0))))
      }))
    };

    const titleEl = document.getElementById('edit-bk-modal-title');
    const bannerEl = document.getElementById('edit-bk-lock-banner');
    const svcBadge = document.getElementById('edit-bk-services-badge');
    const discInp = document.getElementById('edit-bk-discount');
    const refInp = document.getElementById('edit-bk-ref-mpesa');

    if (titleEl) titleEl.textContent = isLocked ? 'Edit Locked Sales Order' : 'Edit Quotation & Services';
    if (bannerEl) {
      bannerEl.classList.remove('hidden');
      if (!isLocked) {
        bannerEl.className = 'rounded-lg p-2.5 mb-3 text-xs border bg-indigo-50 border-indigo-200 text-indigo-900';
        bannerEl.innerHTML = '<strong>OPEN QUOTATION:</strong> Add, edit, or remove services and adjust pricing freely. Becomes a <strong>Locked Sales Order</strong> once payment is approved or the installer marks the job completed.';
      } else if (canEditServices) {
        bannerEl.className = 'rounded-lg p-2.5 mb-3 text-xs border bg-amber-50 border-amber-300 text-amber-950';
        bannerEl.innerHTML = `<strong>LOCKED SALES ORDER (ADMIN UNLOCKED):</strong> Trigger: ${this.esc(bk.lock_trigger || 'Finalized')}. Financial editing is temporarily unlocked by App Admin &mdash; every change is logged.`;
      } else {
        bannerEl.className = 'rounded-lg p-2.5 mb-3 text-xs border bg-rose-50 border-rose-300 text-rose-900';
        bannerEl.innerHTML = `<strong>LOCKED SALES ORDER (${this.esc(bk.lock_trigger || 'Paid / Job Done')}):</strong> Services, quantities, prices, and discounts are locked. App Admin must unlock financial records to edit financial lines. Non-financial client details remain editable.`;
      }
    }
    if (svcBadge) {
      svcBadge.textContent = !isLocked ? 'Editable Quotation' : (canEditServices ? 'Admin Unlocked' : 'Locked Sales Order');
      svcBadge.className = !isLocked
        ? 'text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-indigo-100 text-indigo-800 border border-indigo-200'
        : (canEditServices
          ? 'text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-amber-100 text-amber-900 border border-amber-300'
          : 'text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-slate-900 text-white border border-slate-900');
    }
    if (discInp) discInp.disabled = !canEditServices;
    if (refInp) refInp.disabled = isLocked && !canEditServices;

    document.getElementById('edit-bk-id').value = bk.id;
    document.getElementById('edit-bk-is-locked').value = isLocked ? '1' : '0';
    document.getElementById('edit-bk-subtitle').textContent = `${bk.booking_ref} • ${bk.vehicle_reg}`;
    document.getElementById('edit-bk-name').value = bk.customer_name || '';
    document.getElementById('edit-bk-phone').value = bk.customer_phone || '';
    document.getElementById('edit-bk-reg').value = bk.vehicle_reg || '';
    document.getElementById('edit-bk-model').value = bk.vehicle_make_model || '';
    document.getElementById('edit-bk-color').value = bk.vehicle_color || '';
    document.getElementById('edit-bk-ref-mpesa').value = bk.referrer_mpesa || '';
    document.getElementById('edit-bk-date').value = bk.appointment_date || '';
    document.getElementById('edit-bk-time').value = bk.appointment_time || '';
    document.getElementById('edit-bk-discount').value = parseFloat(bk.discount_amount || 0);
    document.getElementById('edit-bk-notes').value = bk.notes || '';
    document.getElementById('edit-bk-reason').value = '';

    this.renderEditBookingServices();
    document.getElementById('edit-booking-modal')?.classList.remove('hidden');
  },

  closeEditBookingModal: function () {
    document.getElementById('edit-booking-modal')?.classList.add('hidden');
  },

  submitEditBooking: async function (e) {
    e.preventDefault();
    const btn = document.getElementById('btn-save-edit-bk');
    const orig = btn ? btn.textContent : 'Save & Log Changes';

    const canEditServices = !!this._editBookingState.canEditServices;
    const cleanedItems = (this._editBookingState.items || []).map(it => ({
      key: it.key || 'custom',
      name: (it.name || '').trim(),
      qty: Math.max(1, parseInt(it.qty || 1)),
      unit_price: Math.max(0, parseFloat(it.unit_price || 0))
    })).filter(it => it.name !== '');

    if (canEditServices && cleanedItems.length === 0) {
      this.notify('Please keep at least one named service on the quotation.', 'warning');
      return;
    }

    const payload = {
      id: parseInt(document.getElementById('edit-bk-id').value || 0),
      customer_name: document.getElementById('edit-bk-name').value.trim(),
      customer_phone: document.getElementById('edit-bk-phone').value.trim(),
      vehicle_reg: document.getElementById('edit-bk-reg').value.trim(),
      vehicle_make_model: document.getElementById('edit-bk-model').value.trim(),
      vehicle_color: document.getElementById('edit-bk-color').value.trim(),
      referrer_mpesa: document.getElementById('edit-bk-ref-mpesa').value.trim(),
      appointment_date: document.getElementById('edit-bk-date').value,
      appointment_time: document.getElementById('edit-bk-time').value,
      discount_amount: parseFloat(document.getElementById('edit-bk-discount').value || 0),
      notes: document.getElementById('edit-bk-notes').value.trim(),
      edit_reason: document.getElementById('edit-bk-reason').value.trim()
    };
    if (canEditServices) {
      payload.service_items = cleanedItems;
    }

    if (btn) { btn.disabled = true; btn.textContent = 'Saving...'; }
    try {
      const res = await fetch('api/sales.php?action=update_booking', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Quotation updated.', 'success');
        this.closeEditBookingModal();
        this.loadBookedOrders();
        this.loadJobsQueue();
        this.loadDashboardChangeLogs();
        if (this.currentReceiptData && this.currentReceiptData.booking && parseInt(this.currentReceiptData.booking.id) === payload.id) {
          this.loadThermalReceipt(payload.id);
        }
      } else {
        this.notify(data.error || 'Failed to update quotation.', 'error');
      }
    } catch (err) {
      this.notify('Network error updating booking.', 'error');
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = orig; }
    }
  },

  openEditPaymentModal: async function (bookingId) {
    if (!await this.ensureFinancialUnlocked()) return;
    let bk = null;
    try {
      const res = await fetch(`api/sales.php?action=get&id=${bookingId}`);
      const d = await res.json();
      if (d.success && d.receipt) bk = d.receipt.booking;
    } catch (e) { }
    if (!bk) {
      bk = (this.bookedOrdersCache || []).find(x => parseInt(x.id) === parseInt(bookingId));
    }
    if (!bk) { this.notify('Booking payment details not found.', 'error'); return; }
    document.getElementById('edit-pay-id').value = bk.id;
    document.getElementById('edit-pay-subtitle').textContent = `${bk.booking_ref} • ${bk.vehicle_reg} (${bk.customer_name})`;
    document.getElementById('edit-pay-name').value = bk.payee_name || bk.customer_name || '';
    document.getElementById('edit-pay-phone').value = bk.payee_phone || bk.customer_phone || '';
    document.getElementById('edit-pay-amount').value = parseFloat(bk.paid_amount || bk.total_amount || 0);
    document.getElementById('edit-pay-message').value = bk.mpesa_confirmation_message || '';
    document.getElementById('edit-pay-reason').value = '';
    document.getElementById('edit-payment-modal')?.classList.remove('hidden');
  },

  closeEditPaymentModal: function () {
    document.getElementById('edit-payment-modal')?.classList.add('hidden');
  },

  submitEditPayment: async function (e) {
    e.preventDefault();
    const btn = document.getElementById('btn-save-edit-pay');
    const orig = btn ? btn.textContent : 'Save & Log Payment';
    const payload = {
      id: parseInt(document.getElementById('edit-pay-id').value || 0),
      payee_name: document.getElementById('edit-pay-name').value.trim(),
      payee_phone: document.getElementById('edit-pay-phone').value.trim(),
      paid_amount: parseFloat(document.getElementById('edit-pay-amount').value || 0),
      mpesa_confirmation_message: document.getElementById('edit-pay-message').value.trim(),
      edit_reason: document.getElementById('edit-pay-reason').value.trim()
    };
    if (btn) { btn.disabled = true; btn.textContent = 'Saving...'; }
    try {
      const res = await fetch('api/sales.php?action=update_payment', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Payment updated and logged.', 'success');
        this.closeEditPaymentModal();
        this.loadBookedOrders();
        this.loadPendingApprovals();
        this.loadDashboardChangeLogs();
      } else {
        this.notify(data.error || 'Failed to update payment.', 'error');
      }
    } catch (err) {
      this.notify('Network error updating payment.', 'error');
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = orig; }
    }
  },

  renderChangeLogEntries: function (logs) {
    if (!logs || !logs.length) {
      return '<div class="text-center py-6 text-slate-400 text-xs">No edit changes recorded yet.</div>';
    }
    return logs.map(l => {
      const typeCls = l.entity_type === 'payment'
        ? 'bg-emerald-100 text-emerald-800 border-emerald-300'
        : (l.entity_type === 'expense'
          ? 'bg-teal-100 text-teal-800 border-teal-300'
          : (l.entity_type === 'financial_lock'
            ? 'bg-rose-100 text-rose-800 border-rose-300'
            : (l.entity_type === 'user' || l.entity_type === 'referrer'
              ? 'bg-indigo-100 text-indigo-800 border-indigo-300'
              : (l.entity_type === 'booking' ? 'bg-sky-100 text-sky-800 border-sky-300' : 'bg-amber-100 text-amber-800 border-amber-300'))));
      const diffs = Object.entries(l.changes || {}).map(([field, val]) => `
        <div class="text-[11px] bg-slate-50 rounded px-2 py-1 border border-slate-100">
          <span class="font-bold text-slate-700">${this.esc(field.replace(/_/g, ' '))}:</span>
          <span class="text-rose-700 line-through">${this.esc(val.old || '(empty)')}</span>
          <span class="mx-1 text-slate-400">&rarr;</span>
          <span class="text-emerald-700 font-semibold">${this.esc(val.new || '(empty)')}</span>
        </div>
      `).join('');
      return `
        <div class="border border-slate-200 rounded p-2.5 bg-white">
          <div class="flex items-center justify-between gap-2 mb-1">
            <div class="flex items-center gap-1.5 flex-wrap">
              <span class="text-[9px] font-bold uppercase px-1.5 py-0.5 rounded border ${typeCls}">${this.esc(l.entity_type)}</span>
              <span class="font-bold text-xs text-slate-900">${this.esc(l.entity_ref || ('#' + l.entity_id))}</span>
            </div>
            <span class="text-[10px] text-slate-400 font-mono">${this.esc(l.created_at || '')}</span>
          </div>
          <div class="text-[11px] text-slate-600 mb-1.5">
            Edited by <strong>${this.esc(l.changed_by_name)}</strong> (${this.esc(l.changed_by_role || 'staff')})${l.reason ? ` &bull; Reason: <em>${this.esc(l.reason)}</em>` : ''}
          </div>
          <div class="space-y-1">${diffs}</div>
        </div>
      `;
    }).join('');
  },

  openChangeLogsModal: async function (entityType, entityId, label) {
    const modal = document.getElementById('change-logs-modal');
    const title = document.getElementById('change-logs-modal-title');
    const body = document.getElementById('change-logs-modal-body');
    if (!modal || !body) return;
    if (title) title.textContent = label ? `Change Logs: ${label}` : 'Change History & Audit Log';
    body.innerHTML = '<div class="text-center py-6 text-slate-400 text-xs">Loading change history...</div>';
    modal.classList.remove('hidden');
    try {
      const res = await fetch(`api/sales.php?action=change_logs&entity_type=${encodeURIComponent(entityType)}&entity_id=${entityId}`);
      const data = await res.json();
      body.innerHTML = data.success ? this.renderChangeLogEntries(data.logs) : `<div class="text-xs text-rose-600">${this.esc(data.error || 'Error')}</div>`;
    } catch (e) {
      body.innerHTML = '<div class="text-xs text-rose-600">Network error loading change logs.</div>';
    }
  },

  closeChangeLogsModal: function () {
    document.getElementById('change-logs-modal')?.classList.add('hidden');
  },

  loadDashboardChangeLogs: async function () {
    const body = document.getElementById('dashboard-change-logs-body');
    if (!body) return;
    const filter = document.getElementById('dash-logs-filter')?.value || 'all';
    try {
      const res = await fetch(`api/sales.php?action=change_logs&entity_type=${encodeURIComponent(filter)}&limit=30`);
      const data = await res.json();
      body.innerHTML = data.success ? this.renderChangeLogEntries(data.logs) : '<div class="text-xs text-rose-600">Unable to load change logs.</div>';
    } catch (e) {
      body.innerHTML = '<div class="text-xs text-rose-600">Network error loading change logs.</div>';
    }
  },

  previewRegisterPaymentMpesa: async function () {
    const msg = document.getElementById('reg-pay-message')?.value || '';
    const amt = document.getElementById('reg-pay-amount')?.value || 0;
    const bid = document.getElementById('reg-pay-booking-id')?.value || 0;
    const payee_name = document.getElementById('reg-pay-name')?.value || '';
    const payee_phone = document.getElementById('reg-pay-phone')?.value || '';
    const box = document.getElementById('reg-pay-analysis');
    if (!box) return;
    if (msg.trim().length < 20) { box.innerHTML = ''; return; }
    try {
      const res = await fetch('api/sales.php?action=analyze_mpesa', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ message: msg, amount: amt, booking_id: bid, payee_name, payee_phone })
      });
      const data = await res.json();
      if (data.success) box.innerHTML = this.renderMpesaAnalysis(data.analysis);
    } catch (e) { }
  },

  submitRegisterPayment: async function (e) {
    e.preventDefault();
    const btn = document.getElementById('btn-submit-reg-payment');
    const orig = btn ? btn.textContent : 'Submit for Approval';
    const payload = {
      id: parseInt(document.getElementById('reg-pay-booking-id')?.value || 0),
      payee_name: document.getElementById('reg-pay-name')?.value?.trim() || '',
      payee_phone: document.getElementById('reg-pay-phone')?.value?.trim() || '',
      paid_amount: parseFloat(document.getElementById('reg-pay-amount')?.value || 0),
      mpesa_confirmation_message: document.getElementById('reg-pay-message')?.value?.trim() || ''
    };
    if (payload.mpesa_confirmation_message.length < 30) {
      App.notify('Paste the FULL M-Pesa confirmation message sent to 0112831700 (LEOIVARD ONGULE).');
      return;
    }
    if (btn) { btn.disabled = true; btn.textContent = 'Submitting...'; }
    try {
      const res = await fetch('api/sales.php?action=register_payment', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.success) {
        App.notify(data.message || 'M-Pesa payment registered and sent for Manager approval.');
        this.closeRegisterPaymentModal();
        this.loadBookedOrders();
        this.loadJobsQueue();
        if (this.currentReceiptData && this.currentReceiptData.booking && parseInt(this.currentReceiptData.booking.id) === payload.id) {
          this.loadThermalReceipt(payload.id);
        }
      } else {
        App.notify(data.error || 'Failed to register payment.');
      }
    } catch (err) {
      App.notify('Network error while registering payment.');
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = orig; }
    }
  },

  // -----------------------------------------------------------
  // M-PESA CONFIRMATION MESSAGE: LIVE AUTHENTICITY PREVIEW
  // -----------------------------------------------------------
  renderMpesaAnalysis: function (a) {
    if (!a) return '';
    const labels = {
      looks_authentic: ['Looks authentic', 'bg-emerald-50 text-emerald-800 border-emerald-300'],
      needs_review: ['Needs careful review', 'bg-amber-50 text-amber-800 border-amber-300'],
      suspicious: ['Suspicious', 'bg-rose-50 text-rose-800 border-rose-300'],
      duplicate: ['DUPLICATE CODE', 'bg-rose-100 text-rose-900 border-rose-400'],
      manual_review: ['Cash/Bank - manual review', 'bg-slate-50 text-slate-800 border-slate-300']
    };
    const [txt, cls] = labels[a.score] || labels.needs_review;
    const checks = (a.checks || []).map(c => `<li class="${c.ok ? 'text-emerald-700' : 'text-rose-700'}">${c.ok ? '&#10003;' : '&#10007;'} ${this.esc(c.label)}</li>`).join('');
    return `<div class="mt-2 p-2 rounded border ${cls} text-[11px]"><div class="font-bold mb-1">Verdict: ${txt}${a.code ? ' &bull; Code ' + this.esc(a.code) : ''}</div><ul class="space-y-0.5">${checks}</ul></div>`;
  },

  previewMpesaMessage: async function () {
    const msg = document.getElementById('sale-mpesa-message')?.value || '';
    const amt = document.getElementById('sale-paid-amount')?.value || 0;
    const payee_name = document.getElementById('sale-payee-name')?.value || '';
    const payee_phone = document.getElementById('sale-payee-phone')?.value || '';
    const box = document.getElementById('mpesa-analysis-preview');
    if (!box) return;
    if (msg.trim().length < 20) { box.innerHTML = ''; return; }
    try {
      const res = await fetch('api/sales.php?action=analyze_mpesa', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ message: msg, amount: amt, payee_name, payee_phone })
      });
      const data = await res.json();
      if (data.success) box.innerHTML = this.renderMpesaAnalysis(data.analysis);
    } catch (e) { }
  },

  togglePaymentFields: function () {
    const method = document.getElementById('sale-payment-method')?.value;
    const box = document.getElementById('mpesa-message-box');
    if (box) box.style.display = method === 'mpesa' ? 'block' : 'none';
  },

  // -----------------------------------------------------------
  // MANAGER: PENDING M-PESA PAYMENT APPROVALS
  // -----------------------------------------------------------
  loadPendingApprovals: async function () {
    const container = document.getElementById('payment-approvals-container');
    if (!container) return;
    const role = this.currentUser ? this.currentUser.role : '';
    const card = document.getElementById('payment-approvals-card');
    const commCard = document.getElementById('commission-search-card');
    const isMgr = (role === 'admin' || role === 'manager');
    if (card) card.style.display = isMgr ? 'block' : 'none';
    if (commCard) commCard.style.display = isMgr ? 'block' : 'none';
    if (!isMgr) return;

    try {
      const res = await fetch('api/sales.php?action=pending_approvals');
      const data = await res.json();
      const countEl = document.getElementById('pending-approvals-count');
      if (countEl) countEl.textContent = data.count || 0;
      if (!data.success) { container.innerHTML = `<div class="text-xs text-rose-600">${this.esc(data.error || 'Error')}</div>`; return; }
      if (!data.bookings.length) {
        container.innerHTML = '<div class="text-center py-4 text-slate-400 text-xs">No payments awaiting approval.</div>';
        return;
      }
      container.innerHTML = data.bookings.map(b => `
        <div class="border border-slate-200 rounded p-3 bg-white">
          <div class="flex items-start justify-between gap-2 mb-1.5">
            <div>
              <div class="font-mono font-bold text-sm text-slate-900">${this.esc(b.vehicle_reg)} <span class="text-[10px] text-slate-400">${this.esc(b.booking_ref)}</span></div>
              <div class="text-[11px] text-slate-600">${this.esc(b.customer_name)} &bull; ${this.esc(b.customer_phone)} &bull; keyed in by <strong>${this.esc(b.marketer_name || '-')}</strong></div>
              <div class="text-[11px] text-emerald-800 mt-0.5">
                <strong>Payee:</strong> ${this.esc(b.payee_name || b.customer_name || '-')} &bull; <span class="font-mono">${this.esc(b.payee_phone || b.customer_phone || '-')}</span> &bull; <strong>To:</strong> Pochi 0112831700 (LEOIVARD ONGULE)
              </div>
            </div>
            <div class="text-right">
              <div class="font-mono font-bold text-sm text-slate-900">KES ${parseFloat(b.paid_amount).toLocaleString()}</div>
              <div class="text-[10px] uppercase font-bold text-emerald-700">M-PESA ONLY</div>
            </div>
          </div>
          <div class="bg-slate-50 border border-slate-200 rounded p-2 text-[11px] font-mono text-slate-800 whitespace-pre-wrap break-words">${this.esc(b.mpesa_confirmation_message || '(No M-Pesa message attached)')}</div>
          ${this.renderMpesaAnalysis(b.analysis)}
          <div class="flex flex-wrap gap-2 mt-2 justify-end">
            <button type="button" onclick="App.openEditPaymentModal(${b.id})" class="btn btn-secondary btn-sm text-[11px]">Edit Payment</button>
            <button type="button" onclick="App.openChangeLogsModal('booking_or_payment', ${b.id}, '${this.esc(b.booking_ref)} (${this.esc(b.vehicle_reg)})')" class="btn btn-secondary btn-sm text-[11px]">Logs</button>
            <button type="button" onclick="App.rejectPayment(${b.id})" class="btn btn-secondary btn-sm text-[11px] text-rose-700 border-rose-200">Reject</button>
            <button type="button" onclick="App.approvePayment(${b.id})" class="btn btn-success btn-sm text-[11px]">Approve &amp; Issue Receipt</button>
          </div>
        </div>
      `).join('');
    } catch (e) {
      container.innerHTML = '<div class="text-xs text-rose-600">Error loading approvals.</div>';
    }
  },

  approvePayment: async function (id) {
    if (!await this.confirmDialog('Approve this payment? Confirm the M-Pesa message is authentic and the money is in M-Pesa Pochi 0112831700 (LEOIVARD ONGULE).', { title: 'Approve M-Pesa Payment', confirmText: 'Approve & Unlock Receipt', tone: 'success' })) return;
    try {
      const res = await fetch('api/sales.php?action=approve_payment', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id })
      });
      const data = await res.json();
      this.notify(data.message || data.error, data.success ? 'success' : 'error');
      if (data.success) {
        this.loadPendingApprovals();
        if (await this.confirmDialog('Payment approved! Would you like to open the thermal receipt now?', { title: 'Receipt Ready', confirmText: 'Open Receipt', cancelText: 'Later', tone: 'success' })) {
          this.viewReceiptForBooking(id);
        }
      }
    } catch (e) { this.notify('Network error.', 'error'); }
  },

  rejectPayment: async function (id) {
    const reason = await this.promptDialog('Enter the reason for rejecting this payment:', 'M-Pesa message could not be verified', { title: 'Reject Payment', confirmText: 'Reject Payment', tone: 'danger', placeholder: 'Reason for rejection' });
    if (reason === null) return;
    try {
      const res = await fetch('api/sales.php?action=reject_payment', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id, reason })
      });
      const data = await res.json();
      this.notify(data.message || data.error, data.success ? 'warning' : 'error');
      if (data.success) this.loadPendingApprovals();
    } catch (e) { this.notify('Network error.', 'error'); }
  },

  resubmitMpesaMessage: async function (id) {
    const msg = document.getElementById('resubmit-mpesa-msg')?.value || '';
    if (msg.trim().length < 30) { App.notify('Paste the FULL M-Pesa confirmation message.'); return; }
    try {
      const res = await fetch('api/sales.php?action=submit_mpesa_message', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id, mpesa_confirmation_message: msg })
      });
      const data = await res.json();
      App.notify(data.message || data.error);
      if (data.success) this.loadThermalReceipt(id);
    } catch (e) { App.notify('Network error.'); }
  },

  // -----------------------------------------------------------
  // MANAGER: COMMISSION PAYOUT SEARCH BY REFERRER M-PESA NUMBER
  // -----------------------------------------------------------
  searchCommission: async function () {
    const q = document.getElementById('commission-search-input')?.value || '';
    const box = document.getElementById('commission-search-results');
    if (!box) return;
    box.innerHTML = '<div class="text-xs text-slate-400 py-2">Searching...</div>';
    try {
      const res = await fetch('api/sales.php?action=commission_search&q=' + encodeURIComponent(q));
      const data = await res.json();
      if (!data.success) { box.innerHTML = `<div class="text-xs text-rose-600 py-2">${this.esc(data.error)}</div>`; return; }

      const refs = (data.referrers || []).map(r => `<li><strong>${this.esc(r.referrer_name)}</strong>${r.business_name ? ' (' + this.esc(r.business_name) + ')' : ''} &bull; <span class="font-mono">${this.esc(r.mpesa_number)}</span> &bull; Area: <strong>${this.esc(r.area_name || r.county || '-')}</strong> &bull; Recorded by <strong>${this.esc(r.recorded_by_marketer || '-')}</strong> on ${this.esc((r.created_at || '').substring(0, 10))}</li>`).join('');
      const partners = (data.partners || []).map(p => `<li><strong>${this.esc(p.business_name)}</strong> (${this.esc(p.contact_person || '-')}) &bull; <span class="font-mono">${this.esc(p.phone)}</span> &bull; Area: ${this.esc(p.area_ward || p.county || '-')} &bull; Added by <strong>${this.esc(p.pinned_by_marketer || '-')}</strong></li>`).join('');
      const rows = (data.bookings || []).map(b => {
        const eligible = b.order_status === 'completed' && (b.payment_approval_status || 'approved') === 'approved';
        const refPayable = eligible && b.commission_status !== 'paid' && parseFloat(b.commission_amount || 0) > 0;
        const mktPayable = eligible && (b.marketer_commission_status || 'pending') !== 'paid' && parseFloat(b.marketer_commission_amount || 0) > 0;
        const net = Math.max(0, parseFloat(b.total_amount || 0) - parseFloat(b.discount_amount || 0));
        return `<tr class="border-b border-slate-100">
          <td class="p-1.5">${(refPayable || mktPayable) ? `<input type="checkbox" class="comm-pay-cb" value="${b.id}">` : ''}</td>
          <td class="p-1.5"><div class="font-mono font-bold">${this.esc(b.vehicle_reg)}</div><div class="text-[10px] text-slate-400">${this.esc(b.booking_ref)} &bull; KES ${net.toLocaleString()}</div></td>
          <td class="p-1.5">${this.esc(b.customer_name)}<div class="text-[10px] text-slate-500">Client keyed by: <strong>${this.esc(b.client_keyed_by || '-')}</strong></div>${b.referrer_keyed_by ? `<div class="text-[10px] text-sky-700">Referrer/Area by: <strong>${this.esc(b.referrer_keyed_by)}</strong></div>` : ''}</td>
          <td class="p-1.5 text-right font-mono">
            <div>KES ${parseFloat(b.commission_amount || 0).toLocaleString()}</div>
            <div class="text-[10px] uppercase ${b.commission_status === 'paid' ? 'text-emerald-700' : 'text-slate-500'}">${net < 3000 ? 'Below 3k' : this.esc(b.commission_status)}</div>
          </td>
          <td class="p-1.5 text-right font-mono">
            <div class="text-sky-800 font-bold">KES ${parseFloat(b.marketer_commission_amount || 0).toLocaleString()}</div>
            <div class="text-[10px] uppercase ${(b.marketer_commission_status || '') === 'paid' ? 'text-emerald-700' : 'text-slate-500'}">${this.esc(b.marketer_commission_status || 'pending')}</div>
          </td>
        </tr>`;
      }).join('');

      box.innerHTML = `
        ${refs ? `<div class="mb-2"><div class="text-[11px] font-bold uppercase text-slate-500">Recorded Referrers &amp; Areas</div><ul class="text-xs list-disc list-inside space-y-0.5">${refs}</ul></div>` : ''}
        ${(!refs && partners) ? `<div class="mb-2"><div class="text-[11px] font-bold uppercase text-slate-500">Pinned Partner Locations</div><ul class="text-xs list-disc list-inside space-y-0.5">${partners}</ul></div>` : ''}
        <div class="flex flex-wrap gap-4 text-xs font-bold text-slate-900 mb-2 bg-slate-50 p-2 rounded border border-slate-200">
          <span>Unpaid Referrer Comm. (KES 200 on &ge;3k): <strong class="font-mono text-emerald-700">KES ${parseFloat(data.unpaid_commission || 0).toLocaleString()}</strong></span>
          <span>Unpaid Marketer 10% Comm.: <strong class="font-mono text-sky-700">KES ${parseFloat(data.unpaid_marketer_commission || 0).toLocaleString()}</strong></span>
        </div>
        ${rows ? `<div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead><tr class="text-[10px] uppercase text-slate-500 bg-slate-50"><th class="p-1.5"></th><th class="p-1.5">Vehicle / Net</th><th class="p-1.5">Client &amp; Attribution</th><th class="p-1.5 text-right">Ref (200)</th><th class="p-1.5 text-right">Mkt (10%)</th></tr></thead><tbody>${rows}</tbody></table></div>
          <div class="flex flex-wrap gap-2 mt-2">
            <button type="button" onclick="App.markCommissionPaid('referrer')" class="btn btn-success btn-sm text-[11px]">Mark Referrer Comm. Paid</button>
            <button type="button" onclick="App.markCommissionPaid('marketer')" class="btn btn-primary btn-sm text-[11px]">Mark Marketer 10% Paid</button>
          </div>` : '<div class="text-xs text-slate-400">No bookings credited to this M-Pesa number.</div>'}
      `;
    } catch (e) {
      box.innerHTML = '<div class="text-xs text-rose-600 py-2">Network error.</div>';
    }
  },

  markCommissionPaid: async function (target = 'referrer') {
    const ids = Array.from(document.querySelectorAll('.comm-pay-cb:checked')).map(cb => parseInt(cb.value));
    if (!ids.length) { this.notify('Select at least one completed booking.', 'warning'); return; }
    const label = target === 'marketer' ? 'marketer 10% commission(s)' : 'referrer commission(s) (KES 200)';
    if (!await this.confirmDialog(`Mark ${ids.length} ${label} as PAID? Do this only after sending the M-Pesa payout.`, { title: 'Confirm Commission Payout', confirmText: 'Mark Paid', tone: 'success' })) return;
    try {
      const res = await fetch('api/sales.php?action=mark_commission_paid', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ids, target })
      });
      const data = await res.json();
      this.notify(data.message || data.error, data.success ? 'success' : 'error');
      if (data.success) this.searchCommission();
    } catch (e) { this.notify('Network error.', 'error'); }
  },

  // -----------------------------------------------------------
  // INSTALLER: UPLOAD PHOTO OF THE VEHICLE BEING TAGGED
  // -----------------------------------------------------------
  uploadVehiclePhoto: async function (bookingId, input) {
    const file = input.files && input.files[0];
    if (!file) return;
    const fd = new FormData();
    fd.append('id', bookingId);
    fd.append('photo', file);
    const label = document.getElementById(`veh-photo-label-${bookingId}`);
    if (label) label.textContent = 'Uploading...';
    try {
      const res = await fetch('api/sales.php?action=upload_vehicle_photo', { method: 'POST', body: fd });
      const data = await res.json();
      if (data.success) {
        this.loadJobsQueue();
      } else {
        App.notify(data.error || 'Upload failed.');
        if (label) label.textContent = 'Take Vehicle Photo';
      }
    } catch (e) {
      App.notify('Network error while uploading photo.');
      if (label) label.textContent = 'Take Vehicle Photo';
    }
  },

  // -----------------------------------------------------------
  // PAYSTACK / M-PESA STK PUSH PROMPT
  // -----------------------------------------------------------
  triggerPaystackMpesaPrompt: async function (bookingId, phone, email, amount) {
    const modal = document.getElementById('mpesa-prompt-modal');
    const statusText = document.getElementById('mpesa-modal-status');
    const phoneDisplay = document.getElementById('mpesa-modal-phone');
    const amountDisplay = document.getElementById('mpesa-modal-amount');

    if (modal) modal.classList.remove('hidden');
    if (phoneDisplay) phoneDisplay.textContent = phone;
    if (amountDisplay) amountDisplay.textContent = 'KES ' + parseFloat(amount).toLocaleString();
    if (statusText) statusText.textContent = 'Connecting to Safaricom Daraja via Paystack...';

    try {
      const res = await fetch('api/paystack.php?action=charge_mpesa', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ booking_id: bookingId, phone: phone, email: email, amount: amount })
      });
      const data = await res.json();

      if (data.success) {
        if (statusText) {
          statusText.innerHTML = `
            <div class="text-emerald-400 font-bold mb-1">STK Push Prompt Sent to Phone!</div>
            <div class="text-xs text-slate-300">Please enter your <strong>M-Pesa PIN</strong> on your handset now.</div>
          `;
        }

        // Start checking for verification
        this.pollPaymentVerification(data.reference, bookingId);
      } else {
        if (statusText) statusText.textContent = 'Failed to trigger prompt: ' + (data.error || 'Network error');
      }
    } catch (e) {
      if (statusText) statusText.textContent = 'Error triggering M-Pesa prompt.';
    }
  },

  pollPaymentVerification: function (reference, bookingId) {
    let attempts = 0;
    const interval = setInterval(async () => {
      attempts++;
      try {
        const res = await fetch(`api/paystack.php?action=verify&reference=${reference}&booking_id=${bookingId}`);
        const data = await res.json();
        if (data.verified) {
          clearInterval(interval);
          const statusText = document.getElementById('mpesa-modal-status');
          if (statusText) {
            statusText.innerHTML = '<span class="text-emerald-700 font-bold text-sm">Payment Verified & Confirmed</span>';
          }
          setTimeout(() => {
            document.getElementById('mpesa-prompt-modal')?.classList.add('hidden');
            this.loadThermalReceipt(bookingId);
          }, 1500);
        }
      } catch (e) { }

      if (attempts > 12) {
        clearInterval(interval);
        // Sandbox fallback button allows one-tap test completion
        const statusText = document.getElementById('mpesa-modal-status');
        if (statusText) {
          statusText.innerHTML += `
            <div class="mt-3">
              <button onclick="App.simulateMpesaConfirm('${reference}', ${bookingId})" class="px-3 py-1.5 bg-emerald-600 text-white rounded text-xs font-bold">
                Confirm Simulated Sandbox Payment
              </button>
            </div>
          `;
        }
      }
    }, 2500);
  },

  simulateMpesaConfirm: async function (reference, bookingId) {
    App.notify('Simulated payments are disabled in production. Paste the M-Pesa confirmation message instead.');
  },

  // -----------------------------------------------------------
  // THERMAL MINI-RECEIPT / QUOTATION (Same 58mm / 80mm size)
  // Quotation before payment/completion -> Locked Sales Order after
  // -----------------------------------------------------------
  currentReceiptData: null,

  loadThermalReceipt: async function (bookingId) {
    try {
      const res = await fetch(`api/sales.php?action=receipt&id=${bookingId}`);
      const data = await res.json();
      if (data.success && data.receipt) {
        this.currentReceiptData = data.receipt;
        this.renderThermalReceipt(data.receipt);
        this.switchView('receipt');
      } else {
        App.notify(data.error || 'Unable to load quotation / receipt.');
      }
    } catch (e) {
      console.log('Error loading receipt:', e);
    }
  },

  renderThermalReceipt: function (r) {
    const container = document.getElementById('thermal-receipt-box');
    if (!container) return;

    const b = r.booking;
    const biz = r.business;
    const isCancelled = (b.order_status === 'cancelled' || !!b.is_cancelled);
    const isLocked = !isCancelled && !!(r.is_locked_sales_order || b.is_locked_sales_order);
    const appStatus = b.payment_approval_status || 'awaiting_payment';
    const hasPayment = (parseFloat(b.paid_amount || 0) > 0 || appStatus === 'approved' || appStatus === 'pending_approval');
    const isMgr = (this.currentUser?.role === 'admin' || this.currentUser?.role === 'manager');
    const items = (Array.isArray(b.service_items_list) && b.service_items_list.length)
      ? b.service_items_list
      : (Array.isArray(b.parts_tagged_list) ? b.parts_tagged_list.map(name => ({ name, qty: 1, unit_price: 0, line_total: 0 })) : []);

    const subtotal = parseFloat(b.total_amount || 0);
    const discount = parseFloat(b.discount_amount || 0);
    const netTotal = Math.max(0, subtotal - discount);
    const paid = parseFloat(b.paid_amount || 0);
    const balance = Math.max(0, netTotal - paid);

    // Update top toolbar dynamically
    const titleEl = document.getElementById('receipt-view-title');
    const badgeEl = document.getElementById('receipt-view-doc-badge');
    const dlLabel = document.getElementById('btn-download-receipt-label');
    const prLabel = document.getElementById('btn-print-receipt-label');
    const editBtn = document.getElementById('btn-receipt-edit-quotation');
    const sendBtn = document.getElementById('btn-receipt-send');
    sendBtn.classList.toggle('hidden', isCancelled);
    sendBtn.onclick = isCancelled ? null : () => SalesShare.open({
      type: isLocked ? 'Sales order receipt' : 'Quotation', ref: b.booking_ref, business: biz,
      name: b.customer_name, phone: b.customer_phone, date: b.created_at, address: b.vehicle_reg,
      lines: items.map(item => ({
        name: item.name, quantity_units: Number(item.qty || 1) * 1000,
        price_cents: Math.round(Number(item.unit_price || 0) * 100),
        subtotal_cents: Math.round(Number(item.line_total || (item.qty || 1) * (item.unit_price || 0)) * 100)
      })),
      discount: Math.round(discount * 100), total: Math.round(netTotal * 100),
      paid: isLocked || paid ? Math.round(paid * 100) : null
    });
    const payBtn = document.getElementById('btn-receipt-register-payment');
    const resetQuoteBtn = document.getElementById('btn-receipt-reset-quotation');
    const cancelPayBtn = document.getElementById('btn-receipt-cancel-payment');
    const cancelOrderBtn = document.getElementById('btn-receipt-cancel-order');

    if (titleEl) titleEl.textContent = isCancelled ? 'Cancelled / Void Slip' : (isLocked ? 'Locked Sales Order Receipt' : 'Quotation Slip');
    if (badgeEl) {
      badgeEl.classList.remove('hidden');
      if (isCancelled) {
        badgeEl.textContent = 'CANCELLED / VOID';
        badgeEl.className = 'text-[10px] font-bold uppercase px-2 py-0.5 rounded border bg-rose-700 text-white border-rose-700';
      } else if (isLocked) {
        badgeEl.textContent = `LOCKED SALES ORDER${r.lock_trigger ? ' • ' + r.lock_trigger : ''}`;
        badgeEl.className = 'text-[10px] font-bold uppercase px-2 py-0.5 rounded border bg-slate-900 text-white border-slate-900';
      } else {
        badgeEl.textContent = 'QUOTATION • EDITABLE';
        badgeEl.className = 'text-[10px] font-bold uppercase px-2 py-0.5 rounded border bg-indigo-100 text-indigo-800 border-indigo-300';
      }
    }
    if (dlLabel) dlLabel.textContent = isCancelled ? 'Download Void Slip' : (isLocked ? 'Download Sales Order' : 'Download Quotation');
    if (prLabel) prLabel.textContent = isCancelled ? 'Print Void Slip' : (isLocked ? 'Print Sales Order' : 'Print Quotation');

    if (editBtn) {
      const canEditQuote = this.hasModuleAccess('app_sales');
      if (!isCancelled && !isLocked && canEditQuote) {
        editBtn.classList.remove('hidden');
        editBtn.onclick = () => this.openEditBookingModal(b.id);
      } else {
        editBtn.classList.add('hidden');
      }
    }
    if (payBtn) {
      if (!isCancelled && appStatus !== 'approved') {
        payBtn.classList.remove('hidden');
        payBtn.textContent = appStatus === 'pending_approval' ? 'Update M-Pesa Payment' : 'Register M-Pesa Payment';
        payBtn.onclick = () => this.openRegisterPaymentModal(b.id);
      } else {
        payBtn.classList.add('hidden');
      }
    }
    if (resetQuoteBtn) {
      const canReset = (isCancelled || isLocked) && (isMgr || (!isLocked && parseInt(b.marketer_id) === parseInt(this.currentUser?.id)));
      if (canReset) {
        resetQuoteBtn.classList.remove('hidden');
        resetQuoteBtn.onclick = () => this.resetOrderToQuotation(b.id, isLocked || appStatus === 'approved' || paid > 0);
      } else {
        resetQuoteBtn.classList.add('hidden');
      }
    }
    if (cancelPayBtn) {
      const canCP = (!isCancelled && hasPayment) && (appStatus !== 'approved' || isMgr);
      if (canCP) {
        cancelPayBtn.classList.remove('hidden');
        cancelPayBtn.onclick = () => this.cancelPayment(b.id, appStatus === 'approved');
      } else {
        cancelPayBtn.classList.add('hidden');
      }
    }
    if (cancelOrderBtn) {
      const canCO = (!isCancelled) && (!isLocked || isMgr);
      if (canCO) {
        cancelOrderBtn.classList.remove('hidden');
        cancelOrderBtn.textContent = isLocked ? 'Cancel Invoice' : 'Cancel Quotation';
        cancelOrderBtn.onclick = () => this.cancelOrder(b.id, isLocked);
      } else {
        cancelOrderBtn.classList.add('hidden');
      }
    }

    let partsHtml = '';
    items.forEach(it => {
      const qty = Math.max(1, parseInt(it.qty || 1));
      const lineTotal = parseFloat(it.line_total || (qty * parseFloat(it.unit_price || 0)));
      const label = qty > 1 ? `${this.esc(it.name)} (x${qty})` : this.esc(it.name);
      partsHtml += `
        <div class="receipt-row" style="gap: 8px; align-items: flex-start;">
          <span style="flex: 1;">&bull; ${label}</span>
          <span style="white-space: nowrap; font-weight: bold;">${lineTotal > 0 ? 'KES ' + lineTotal.toLocaleString() : (isLocked ? 'TAGGED' : 'INCL.')}</span>
        </div>
      `;
    });

    const docBannerHtml = isCancelled
      ? `
        <div style="border: 2px solid #991b1b; padding: 5px 6px; text-align: center; margin-bottom: 8px; background: #fee2e2; color: #991b1b;">
          <div style="font-weight: 800; font-size: 13px; letter-spacing: 1px;">*** CANCELLED / VOID ***</div>
          <div style="font-size: 10px;">${this.esc(b.cancel_reason || 'THIS ENTRY HAS BEEN CANCELLED')}</div>
        </div>
      `
      : (isLocked
        ? `
          <div style="border: 2px solid #000; padding: 5px 6px; text-align: center; margin-bottom: 8px; background: #000; color: #fff;">
            <div style="font-weight: 800; font-size: 13px; letter-spacing: 1px;">*** SALES ORDER RECEIPT ***</div>
            <div style="font-size: 10px; letter-spacing: 0.5px;">LOCKED &bull; ${this.esc((r.lock_trigger || 'FINALIZED').toUpperCase())}</div>
          </div>
        `
        : `
          <div style="border: 1.5px dashed #000; padding: 5px 6px; text-align: center; margin-bottom: 8px; background: #f8fafc;">
            <div style="font-weight: 800; font-size: 13px; letter-spacing: 1px;">*** QUOTATION ***</div>
            <div style="font-size: 10px;">DRAFT SLIP &bull; SERVICES EDITABLE UNTIL PAID OR DONE</div>
          </div>
        `);

    const statusText = isCancelled
      ? 'CANCELLED / VOID'
      : (isLocked
        ? (appStatus === 'approved' && b.order_status === 'completed'
          ? 'LOCKED • PAID & COMPLETED'
          : (appStatus === 'approved' ? 'LOCKED • PAID (APPROVED)' : 'LOCKED • DONE (BALANCE DUE)'))
        : (appStatus === 'pending_approval' ? 'QUOTATION • PAYMENT PENDING APPROVAL' : 'QUOTATION (OPEN)'));

    container.innerHTML = `
      <div class="thermal-receipt-container" id="active-thermal-slip">
        <div class="receipt-header">
          <h2>${this.esc(biz.name)}</h2>
          <div style="font-size: 11px;">${this.esc(biz.tagline)}</div>
          <div style="font-size: 11px;">Tel: ${this.esc(biz.phone)}</div>
          <div style="font-size: 10px;">${this.esc(biz.location)}</div>
        </div>

        ${docBannerHtml}

        <div class="receipt-row">
          <span>${isLocked ? 'SALES ORDER #:' : 'QUOTATION #:'}</span>
          <span style="font-weight: bold;">${this.esc(b.booking_ref)}</span>
        </div>
        <div class="receipt-row">
          <span>DATE:</span>
          <span>${this.esc(b.created_at)}</span>
        </div>
        <div class="receipt-row">
          <span>MARKETER:</span>
          <span>${this.esc(b.marketer_name || 'Staff')}</span>
        </div>

        <div class="receipt-dashed-line"></div>

        <div class="receipt-row">
          <span>CLIENT:</span>
          <span style="font-weight: bold;">${this.esc(b.customer_name)}</span>
        </div>
        <div class="receipt-row">
          <span>PHONE:</span>
          <span>${this.esc(b.customer_phone)}</span>
        </div>

        <div class="receipt-vehicle-highlight">
          VEHICLE REG: ${this.esc(b.vehicle_reg)}
        </div>
        <div class="receipt-row">
          <span>MAKE/MODEL:</span>
          <span>${this.esc(b.vehicle_make_model || 'N/A')}${b.vehicle_color ? ' (' + this.esc(b.vehicle_color) + ')' : ''}</span>
        </div>
        <div class="receipt-row">
          <span>REFERRED BY:</span>
          <span>${this.esc(b.partner_name || 'Direct Customer')}</span>
        </div>

        <div class="receipt-dashed-line"></div>
        <div style="font-weight: bold; margin-bottom: 4px;">${isLocked ? 'SERVICES / ENGRAVED PARTS:' : 'QUOTED SERVICES:'}</div>
        ${partsHtml}

        <div class="receipt-dashed-line"></div>
        <div class="receipt-row">
          <span>SUBTOTAL:</span>
          <span>KES ${subtotal.toLocaleString()}</span>
        </div>
        ${discount > 0 ? `
          <div class="receipt-row">
            <span>DISCOUNT:</span>
            <span>- KES ${discount.toLocaleString()}</span>
          </div>
        ` : ''}
        <div class="receipt-row" style="font-weight: bold; font-size: 14px;">
          <span>${isLocked ? 'ORDER TOTAL:' : 'QUOTED TOTAL:'}</span>
          <span>KES ${netTotal.toLocaleString()}</span>
        </div>
        <div class="receipt-row">
          <span>PAID (M-PESA POCHI):</span>
          <span style="font-weight: bold;">KES ${paid.toLocaleString()}</span>
        </div>
        <div class="receipt-row" style="font-weight: bold;">
          <span>BALANCE DUE:</span>
          <span>KES ${balance.toLocaleString()}</span>
        </div>

        <div class="receipt-dashed-line"></div>
        <div style="font-size: 11px; margin: 4px 0;">
          <div style="font-weight: bold;">M-PESA POCHI LA BIASHARA ONLY:</div>
          <div>NO: <strong>0112831700</strong> &bull; NAME: <strong>LEOIVARD ONGULE</strong></div>
        </div>
        ${b.payee_name ? `
        <div class="receipt-row">
          <span>PAYEE:</span>
          <span>${this.esc(b.payee_name)}${b.payee_phone ? ' (' + this.esc(b.payee_phone) + ')' : ''}</span>
        </div>` : ''}
        ${b.mpesa_code ? `
        <div class="receipt-row">
          <span>M-PESA CODE:</span>
          <span style="font-weight: bold;">${this.esc(b.mpesa_code)}</span>
        </div>` : ''}
        ${b.payment_approved_by_name ? `
        <div class="receipt-row">
          <span>VERIFIED BY:</span>
          <span>${this.esc(b.payment_approved_by_name)}</span>
        </div>` : ''}
        ${b.tagged_by_name ? `
        <div class="receipt-row">
          <span>INSTALLER:</span>
          <span>${this.esc(b.tagged_by_name)}</span>
        </div>` : ''}
        <div class="receipt-row">
          <span>STATUS:</span>
          <span style="font-weight: bold;">${statusText}</span>
        </div>

        <div class="receipt-dashed-line"></div>
        <div style="text-align: center; margin: 10px 0;">
          <div style="font-size: 10px; font-weight: bold; margin-bottom: 4px;">${isLocked ? 'SECURITY AUTHENTICATION QR' : 'QUOTATION VERIFICATION QR'}</div>
          <div id="receipt-qr-code" style="display: inline-block; padding: 6px; background: white; border: 1px solid #000; min-width: 116px; min-height: 116px;"></div>
          <div style="font-size: 9px; margin-top: 4px; word-break: break-all;">
            <a id="receipt-verify-link" href="#" target="_blank" style="color: #0369a1; text-decoration: underline;">Scan QR or tap to verify ${this.esc(b.booking_ref)}</a>
          </div>
        </div>

        <div class="receipt-footer">
          ${isLocked
        ? `
              <p style="margin: 0 0 3px 0; font-weight: bold;">PERMANENT ANTI-THEFT LASER MARKING</p>
              <p style="margin: 0 0 3px 0;">Locked Sales Order. Guaranteed lifetime visibility.</p>
            `
        : `
              <p style="margin: 0 0 3px 0; font-weight: bold;">OFFICIAL QUOTATION — LASER TAG PRO</p>
              <p style="margin: 0 0 3px 0;">Services can be adjusted before payment or completion. Becomes a Locked Sales Order once paid or completed.</p>
            `}
          <p style="margin: 0; font-size: 10px;">Generated: ${this.esc(r.print_timestamp)}</p>
        </div>
      </div>
    `;

    // Build live scannable verification URL (short URL avoids qrcodejs length-overflow bug and opens verify.php)
    const fallbackVerifyUrl = `${window.location.origin}${window.location.pathname.replace(/\/[^/]*$/, '/')}verify.php?ref=${encodeURIComponent(b.booking_ref || '')}`;
    const verifyUrl = (r.verify_url && r.verify_url.startsWith('http')) ? r.verify_url : fallbackVerifyUrl;
    const verifyLinkEl = document.getElementById('receipt-verify-link');
    if (verifyLinkEl) verifyLinkEl.href = verifyUrl;

    // Render crisp scannable QR Code (CorrectLevel.L keeps modules larger & easier to scan on 58mm thermal paper)
    const qrContainer = document.getElementById('receipt-qr-code');
    if (qrContainer) {
      qrContainer.innerHTML = '';
      let qrRendered = false;
      if (typeof QRCode !== 'undefined') {
        try {
          new QRCode(qrContainer, {
            text: verifyUrl,
            width: 112,
            height: 112,
            colorDark: "#000000",
            colorLight: "#ffffff",
            correctLevel: QRCode.CorrectLevel.L
          });
          qrRendered = true;
        } catch (qrErr) {
          console.warn('QRCode render fallback triggered:', qrErr);
        }
      }
      if (!qrRendered) {
        const img = document.createElement('img');
        img.alt = 'Verification QR Code';
        img.width = 112;
        img.height = 112;
        img.crossOrigin = 'anonymous';
        img.src = `https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=${encodeURIComponent(verifyUrl)}`;
        qrContainer.appendChild(img);
      }
    }
  },

  downloadThermalReceipt: function () {
    const r = this.currentReceiptData;
    if (!r || !r.booking) {
      this.notify('Open a Quotation or Sales Order first before downloading.', 'warning');
      return;
    }

    const b = r.booking;
    const biz = r.business || {};
    const isCancelled = (b.order_status === 'cancelled' || !!b.is_cancelled);
    const isLocked = !isCancelled && !!(r.is_locked_sales_order || b.is_locked_sales_order);
    const appStatus = b.payment_approval_status || 'awaiting_payment';
    const items = (Array.isArray(b.service_items_list) && b.service_items_list.length)
      ? b.service_items_list
      : (Array.isArray(b.parts_tagged_list) ? b.parts_tagged_list.map(name => ({ name, qty: 1, unit_price: 0, line_total: 0 })) : []);

    const subtotal = parseFloat(b.total_amount || 0);
    const discount = parseFloat(b.discount_amount || 0);
    const netTotal = Math.max(0, subtotal - discount);
    const paid = parseFloat(b.paid_amount || 0);
    const balance = Math.max(0, netTotal - paid);

    // Exact same narrow 58mm / 80mm thermal slip width (380px at 2x retina = 760px)
    const scale = 2;
    const W = 380;
    const padX = 16;
    const contentW = W - padX * 2;
    const fontMono = '"Courier New", Courier, monospace';

    // Helper to wrap text cleanly on thermal slip width
    const measureCanvas = document.createElement('canvas');
    const mCtx = measureCanvas.getContext('2d');
    const wrapLines = (text, maxW, fontSpec) => {
      mCtx.font = fontSpec;
      const words = String(text || '').split(/\s+/);
      const lines = [];
      let cur = '';
      words.forEach(w => {
        const test = cur ? cur + ' ' + w : w;
        if (mCtx.measureText(test).width > maxW && cur) {
          lines.push(cur);
          cur = w;
        } else {
          cur = test;
        }
      });
      if (cur) lines.push(cur);
      return lines.length ? lines : [''];
    };

    // Build draw operations dynamically so canvas height fits exact content cleanly
    const ops = [];
    let y = 20;

    const addCenter = (text, size, bold, extraAfter = 4, color = '#000000') => {
      const font = `${bold ? 'bold ' : ''}${size}px ${fontMono}`;
      const lines = wrapLines(text, contentW, font);
      lines.forEach(ln => {
        ops.push({ type: 'center', text: ln, y: y + size, font, color });
        y += size + 4;
      });
      y += extraAfter;
    };

    const addDash = () => {
      y += 6;
      ops.push({ type: 'dash', y });
      y += 10;
    };

    const addRow = (left, right, bold = false, size = 12) => {
      const fontL = `${bold ? 'bold ' : ''}${size}px ${fontMono}`;
      const fontR = `${bold ? 'bold ' : ''}${size}px ${fontMono}`;
      mCtx.font = fontR;
      const rW = mCtx.measureText(String(right || '')).width;
      const maxLeftW = Math.max(80, contentW - rW - 10);
      const leftLines = wrapLines(left, maxLeftW, fontL);
      leftLines.forEach((ln, i) => {
        ops.push({ type: 'row', left: ln, right: i === 0 ? String(right || '') : '', y: y + size, fontL, fontR });
        y += size + 5;
      });
    };

    // 1. Business header
    addCenter(biz.name || 'LaserTag Pro Kenya', 15, true, 2);
    addCenter(biz.tagline || 'Vehicle Anti-Theft Permanent Laser Identification', 10, false, 2);
    addCenter('Tel: ' + (biz.phone || '+254112831700'), 11, false, 2);
    addCenter(biz.location || '', 10, false, 4);
    addDash();

    // 2. Document Banner (QUOTATION vs LOCKED SALES ORDER vs CANCELLED)
    const bannerH = 38;
    ops.push({
      type: 'banner',
      y,
      h: bannerH,
      filled: isLocked,
      title: isCancelled ? '*** CANCELLED / VOID ***' : (isLocked ? '*** SALES ORDER RECEIPT ***' : '*** QUOTATION ***'),
      sub: isCancelled
        ? String(b.cancel_reason || 'THIS ENTRY HAS BEEN CANCELLED').substring(0, 42)
        : (isLocked ? `LOCKED • ${(r.lock_trigger || 'FINALIZED').toUpperCase()}` : 'DRAFT SLIP • EDITABLE UNTIL PAID OR DONE')
    });
    y += bannerH + 10;

    // 3. Metadata
    addRow(isLocked ? 'SALES ORDER #:' : 'QUOTATION #:', b.booking_ref || '', true, 12);
    addRow('DATE:', b.created_at || '', false, 11);
    addRow('MARKETER:', b.marketer_name || 'Staff', false, 11);
    addDash();

    // 4. Client & Vehicle Highlight
    addRow('CLIENT:', b.customer_name || '', true, 12);
    addRow('PHONE:', b.customer_phone || '', false, 11);
    y += 4;
    ops.push({ type: 'vehicle_box', y, h: 32, text: 'VEHICLE REG: ' + (b.vehicle_reg || '') });
    y += 40;
    addRow('MAKE/MODEL:', (b.vehicle_make_model || 'N/A') + (b.vehicle_color ? ` (${b.vehicle_color})` : ''), false, 11);
    addRow('REFERRED BY:', b.partner_name || 'Direct Customer', false, 11);
    addDash();

    // 5. Itemized Services
    ops.push({ type: 'left', text: isLocked ? 'SERVICES / ENGRAVED PARTS:' : 'QUOTED SERVICES:', y: y + 12, font: `bold 12px ${fontMono}` });
    y += 18;
    items.forEach(it => {
      const qty = Math.max(1, parseInt(it.qty || 1));
      const lineTotal = parseFloat(it.line_total || (qty * parseFloat(it.unit_price || 0)));
      const lbl = '• ' + it.name + (qty > 1 ? ` (x${qty})` : '');
      const rTxt = lineTotal > 0 ? 'KES ' + lineTotal.toLocaleString() : (isLocked ? 'TAGGED' : 'INCL.');
      addRow(lbl, rTxt, false, 11);
    });
    addDash();

    // 6. Totals
    addRow('SUBTOTAL:', 'KES ' + subtotal.toLocaleString(), false, 12);
    if (discount > 0) addRow('DISCOUNT:', '- KES ' + discount.toLocaleString(), false, 12);
    addRow(isLocked ? 'ORDER TOTAL:' : 'QUOTED TOTAL:', 'KES ' + netTotal.toLocaleString(), true, 13);
    addRow('PAID (M-PESA POCHI):', 'KES ' + paid.toLocaleString(), true, 12);
    addRow('BALANCE DUE:', 'KES ' + balance.toLocaleString(), true, 12);
    addDash();

    // 7. M-Pesa Pochi & Verification details
    ops.push({ type: 'left', text: 'M-PESA POCHI LA BIASHARA ONLY:', y: y + 11, font: `bold 11px ${fontMono}` });
    y += 15;
    ops.push({ type: 'left', text: 'NO: 0112831700 | LEOIVARD ONGULE', y: y + 11, font: `bold 11px ${fontMono}` });
    y += 17;
    if (b.payee_name) addRow('PAYEE:', b.payee_name + (b.payee_phone ? ` (${b.payee_phone})` : ''), false, 11);
    if (b.mpesa_code) addRow('M-PESA CODE:', b.mpesa_code, true, 11);
    if (b.payment_approved_by_name) addRow('VERIFIED BY:', b.payment_approved_by_name, false, 11);
    if (b.tagged_by_name) addRow('INSTALLER:', b.tagged_by_name, false, 11);

    const statusText = isLocked
      ? (appStatus === 'approved' && b.order_status === 'completed'
        ? 'LOCKED • PAID & DONE'
        : (appStatus === 'approved' ? 'LOCKED • PAID' : 'LOCKED • DONE (BAL DUE)'))
      : (appStatus === 'pending_approval' ? 'QUOTATION • PAY PENDING' : 'QUOTATION (OPEN)');
    addRow('STATUS:', statusText, true, 11);
    addDash();

    // 8. QR Code
    addCenter(isLocked ? 'SECURITY AUTHENTICATION QR' : 'QUOTATION VERIFICATION QR', 10, true, 4);
    const qrY = y;
    const qrSize = 112;
    ops.push({ type: 'qr', x: Math.round((W - qrSize) / 2), y: qrY, size: qrSize });
    y += qrSize + 10;
    addDash();

    // 9. Footer
    if (isLocked) {
      addCenter('PERMANENT ANTI-THEFT LASER MARKING', 10, true, 2);
      addCenter('Locked Sales Order. Guaranteed lifetime visibility.', 10, false, 2);
    } else {
      addCenter('OFFICIAL QUOTATION - LASER TAG PRO', 10, true, 2);
      addCenter('Becomes a Locked Sales Order once paid or completed.', 10, false, 2);
    }
    addCenter('Generated: ' + (r.print_timestamp || ''), 10, false, 6);

    const H = y + 12;
    const canvas = document.createElement('canvas');
    canvas.width = W * scale;
    canvas.height = H * scale;
    const ctx = canvas.getContext('2d');
    ctx.scale(scale, scale);

    // White thermal paper background + crisp black border
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, W, H);
    ctx.strokeStyle = '#000000';
    ctx.lineWidth = 1.5;
    ctx.strokeRect(1, 1, W - 2, H - 2);

    // Render all operations (prefer synchronously drawn canvas from qrcodejs so PNG always includes crisp QR)
    const qrCanvas = document.querySelector('#receipt-qr-code canvas');
    const qrImg = document.querySelector('#receipt-qr-code img');
    const qrSource = (qrCanvas && qrCanvas.width > 0)
      ? qrCanvas
      : ((qrImg && qrImg.complete && qrImg.naturalWidth > 0) ? qrImg : null);

    ops.forEach(op => {
      if (op.type === 'center') {
        ctx.font = op.font;
        ctx.fillStyle = op.color || '#000000';
        ctx.textAlign = 'center';
        ctx.fillText(op.text, W / 2, op.y);
      } else if (op.type === 'left') {
        ctx.font = op.font;
        ctx.fillStyle = '#000000';
        ctx.textAlign = 'left';
        ctx.fillText(op.text, padX, op.y);
      } else if (op.type === 'row') {
        ctx.fillStyle = '#000000';
        ctx.font = op.fontL;
        ctx.textAlign = 'left';
        ctx.fillText(op.left, padX, op.y);
        if (op.right) {
          ctx.font = op.fontR;
          ctx.textAlign = 'right';
          ctx.fillText(op.right, W - padX, op.y);
        }
      } else if (op.type === 'dash') {
        ctx.save();
        ctx.beginPath();
        ctx.setLineDash([4, 3]);
        ctx.strokeStyle = '#000000';
        ctx.lineWidth = 1;
        ctx.moveTo(padX, op.y);
        ctx.lineTo(W - padX, op.y);
        ctx.stroke();
        ctx.restore();
      } else if (op.type === 'banner') {
        ctx.save();
        if (op.filled) {
          ctx.fillStyle = '#000000';
          ctx.fillRect(padX, op.y, contentW, op.h);
          ctx.fillStyle = '#ffffff';
        } else {
          ctx.fillStyle = '#f8fafc';
          ctx.fillRect(padX, op.y, contentW, op.h);
          ctx.setLineDash([4, 3]);
          ctx.strokeStyle = '#000000';
          ctx.lineWidth = 1.5;
          ctx.strokeRect(padX, op.y, contentW, op.h);
          ctx.fillStyle = '#000000';
        }
        ctx.textAlign = 'center';
        ctx.font = `bold 13px ${fontMono}`;
        ctx.fillText(op.title, W / 2, op.y + 17);
        ctx.font = `10px ${fontMono}`;
        ctx.fillText(op.sub, W / 2, op.y + 31);
        ctx.restore();
      } else if (op.type === 'vehicle_box') {
        ctx.save();
        ctx.fillStyle = '#f8fafc';
        ctx.fillRect(padX, op.y, contentW, op.h);
        ctx.strokeStyle = '#000000';
        ctx.lineWidth = 1.2;
        ctx.strokeRect(padX, op.y, contentW, op.h);
        ctx.fillStyle = '#000000';
        ctx.textAlign = 'center';
        ctx.font = `bold 14px ${fontMono}`;
        ctx.fillText(op.text, W / 2, op.y + 21);
        ctx.restore();
      } else if (op.type === 'qr') {
        ctx.save();
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(op.x - 4, op.y - 4, op.size + 8, op.size + 8);
        ctx.strokeStyle = '#000000';
        ctx.lineWidth = 1;
        ctx.strokeRect(op.x - 4, op.y - 4, op.size + 8, op.size + 8);
        if (qrSource) {
          try { ctx.drawImage(qrSource, op.x, op.y, op.size, op.size); } catch (e) { }
        }
        ctx.restore();
      }
    });

    const prefix = isCancelled ? 'CANCELLED' : (isLocked ? 'SALES_ORDER' : 'QUOTATION');
    const safeReg = String(b.vehicle_reg || 'VEHICLE').replace(/[^A-Za-z0-9_-]/g, '');
    const safeRef = String(b.booking_ref || 'REF').replace(/[^A-Za-z0-9_-]/g, '');
    const fileName = `${prefix}_${safeReg}_${safeRef}.png`;

    try {
      const dataUrl = canvas.toDataURL('image/png');
      const a = document.createElement('a');
      a.href = dataUrl;
      a.download = fileName;
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      this.notify(`${isLocked ? 'Sales Order Receipt' : 'Quotation'} downloaded (${fileName}).`, 'success');
    } catch (err) {
      this.notify('Unable to download image directly. Use Print -> Save as PDF.', 'warning');
    }
  },

  printReceipt: function () {
    window.print();
  },

  // -----------------------------------------------------------
  // INSTALLER & FIELD TECHNICIAN JOBS QUEUE
  // -----------------------------------------------------------
  jobsCache: [],

  loadJobsQueue: async function () {
    const container = document.getElementById('installer-jobs-container');
    const status = document.getElementById('jobs-status-filter')?.value || 'all';
    const search = document.getElementById('jobs-search-input')?.value || '';

    try {
      const url = `api/sales.php?action=list&all_marketers=1&status=${status === 'all' ? '' : status}&search=${encodeURIComponent(search)}`;
      const res = await fetch(url);
      const data = await res.json();

      if (data.success && data.bookings) {
        this.jobsCache = data.bookings;
        this.renderJobsQueue(data.bookings);
      }
    } catch (e) {
      if (container) container.innerHTML = '<div class="card p-6 text-center text-red-600 text-xs">Error loading jobs queue.</div>';
    }
  },

  renderJobsQueue: function (jobs) {
    const container = document.getElementById('installer-jobs-container');
    if (!container) return;

    if (jobs.length === 0) {
      container.innerHTML = '<div class="card p-8 text-center text-slate-400 text-xs">No vehicle tagging jobs found matching current status filter.</div>';
      return;
    }

    let html = '';
    jobs.forEach(j => {
      let parts = [];
      try {
        parts = typeof j.parts_tagged === 'string' ? JSON.parse(j.parts_tagged || '[]') : (j.parts_tagged || []);
      } catch (e) {
        parts = [j.parts_tagged];
      }

      const isCancelledJob = (j.order_status === 'cancelled' || !!j.is_cancelled);
      const statusBadge = isCancelledJob
        ? '<span class="text-[10px] bg-rose-700 text-white border border-rose-700 px-2 py-0.5 rounded font-bold uppercase">Cancelled</span>'
        : (j.order_status === 'completed'
          ? '<span class="text-[10px] bg-emerald-100 text-emerald-800 border border-emerald-300 px-2 py-0.5 rounded font-bold uppercase">Completed</span>'
          : (j.order_status === 'in_progress'
            ? '<span class="text-[10px] bg-sky-100 text-sky-800 border border-sky-300 px-2 py-0.5 rounded font-bold uppercase">In Progress</span>'
            : '<span class="text-[10px] bg-amber-100 text-amber-800 border border-amber-300 px-2 py-0.5 rounded font-bold uppercase">Pending Tagging</span>'));

      const appStatus = j.payment_approval_status || 'awaiting_payment';
      const isApproved = (appStatus === 'approved');
      const isLockedOrder = !isCancelledJob && (!!j.is_locked_sales_order || isApproved || j.order_status === 'completed');
      const docBadge = isCancelledJob
        ? '<span class="text-[10px] bg-rose-100 text-rose-800 border border-rose-300 px-2 py-0.5 rounded font-bold uppercase">Void / Cancelled</span>'
        : (isLockedOrder
          ? '<span class="text-[10px] bg-slate-900 text-white border border-slate-900 px-2 py-0.5 rounded font-bold uppercase">Locked Sales Order</span>'
          : '<span class="text-[10px] bg-indigo-100 text-indigo-800 border border-indigo-300 px-2 py-0.5 rounded font-bold uppercase">Quotation</span>');
      const payBadge = isCancelledJob
        ? '<span class="text-rose-700 font-bold text-xs">Cancelled' + (j.cancel_reason ? ' &mdash; ' + this.esc(j.cancel_reason) : '') + '</span>'
        : (isApproved
          ? '<span class="text-emerald-700 font-bold text-xs">M-Pesa Payment Approved (KES ' + parseFloat(j.paid_amount).toLocaleString() + ')</span>'
          : (appStatus === 'pending_approval'
            ? '<span class="text-sky-700 font-bold text-xs">M-Pesa Submitted (KES ' + parseFloat(j.paid_amount).toLocaleString() + ') &mdash; Pending Manager Approval</span>'
            : (appStatus === 'rejected'
              ? '<span class="text-rose-700 font-bold text-xs">Payment Rejected &mdash; Re-register M-Pesa Payment</span>'
              : '<span class="text-amber-700 font-bold text-xs">Unpaid Quotation (Due: KES ' + parseFloat(j.balance_amount || j.total_amount).toLocaleString() + ') &mdash; Pay via M-Pesa Pochi 0112831700</span>')));
      const registerPayBtn = (!isCancelledJob && !isApproved)
        ? `<button type="button" onclick="App.openRegisterPaymentModal(${j.id})" class="btn btn-primary btn-sm text-[11px]">${appStatus === 'pending_approval' ? 'Update M-Pesa' : 'Register M-Pesa Payment'}</button>`
        : '';

      const photoBlock = j.vehicle_photo
        ? `<div class="mb-3 flex items-center gap-2"><a href="${this.esc(j.vehicle_photo)}" target="_blank"><img src="${this.esc(j.vehicle_photo)}" alt="Tagged vehicle" class="w-20 h-14 object-cover rounded border border-slate-300"></a><span class="text-[11px] text-emerald-700 font-semibold">Vehicle photo shared${j.tagged_by_name ? ' by ' + this.esc(j.tagged_by_name) : ''}</span></div>`
        : (!isCancelledJob && j.order_status !== 'completed' ? `<div class="mb-3 p-2 rounded border border-amber-200 bg-amber-50 text-[11px] text-amber-900">Installer must share a photo of the vehicle being tagged before marking the job done (which converts it to a Locked Sales Order).</div>` : '');

      const photoBtn = (!isCancelledJob && j.order_status !== 'completed') ? `
        <label class="btn btn-secondary btn-sm text-[11px] cursor-pointer">
          <span id="veh-photo-label-${j.id}">${j.vehicle_photo ? 'Retake Photo' : 'Take Vehicle Photo'}</span>
          <input type="file" accept="image/*" capture="environment" class="hidden" onchange="App.uploadVehiclePhoto(${j.id}, this)">
        </label>` : '';

      const partnerAddress = j.partner_name ? `${j.partner_name} (${(j.partner_category || 'Partner').replace('_', ' ')})` : 'Direct Client Appointment';
      const gpsBtn = (j.partner_latitude && j.partner_longitude)
        ? `<a href="https://maps.google.com/?q=${j.partner_latitude},${j.partner_longitude}" target="_blank" class="btn btn-secondary btn-sm text-[11px]"><svg class="w-3.5 h-3.5 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><polygon points="1 6 1 22 8 18 16 22 23 18 23 2 16 6 8 2 1 6"></polygon></svg><span>Google Maps GPS</span></a>`
        : '';

      html += `
        <div class="card p-4 border border-slate-200">
          <div class="flex items-start justify-between gap-2 pb-2.5 mb-2.5 border-b border-slate-100">
            <div>
              <div class="flex items-center gap-1.5 flex-wrap">
                <span class="font-mono font-bold text-base text-slate-900 tracking-wider">${j.vehicle_reg}</span>
                ${docBadge}
                ${statusBadge}
              </div>
              <div class="text-xs text-slate-600 mt-0.5">${j.vehicle_make_model || ''} &bull; ${j.vehicle_color || ''}</div>
            </div>
            <div class="text-right">
              <div class="font-mono font-bold text-sm text-slate-900">KES ${Math.max(0, parseFloat(j.total_amount || 0) - parseFloat(j.discount_amount || 0)).toLocaleString()}</div>
              <div class="text-[10px] text-slate-400 font-mono">${j.booking_ref}</div>
            </div>
          </div>

          <div class="space-y-1.5 text-xs text-slate-600 mb-3">
            <div><strong>Location:</strong> ${partnerAddress}</div>
            <div class="flex flex-wrap items-center justify-between gap-2">
              <span><strong>Client:</strong> ${j.customer_name} (<a href="tel:${j.customer_phone}" class="text-sky-700 font-mono font-bold underline">${j.customer_phone}</a>)</span>
              <span><strong>Scheduled:</strong> ${j.appointment_date || 'Today'} ${j.appointment_time || ''}</span>
            </div>
            <div class="pt-1">${payBadge}</div>
          </div>

          <!-- Parts Tagging Checklist -->
          <div class="bg-slate-50 border border-slate-200 rounded p-2.5 mb-3 text-xs">
            <div class="font-semibold text-slate-700 mb-1 text-[11px] uppercase">Parts / Services On Order:</div>
            <ul class="list-disc list-inside space-y-0.5 text-slate-800">
              ${parts.map(p => `<li>${this.esc(p)}</li>`).join('')}
            </ul>
          </div>

          ${photoBlock}

          <!-- Action Buttons -->
          <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-100">
            <div class="flex gap-2">
              <a href="tel:${j.customer_phone}" class="btn btn-secondary btn-sm text-[11px]">
                <svg class="w-3.5 h-3.5 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path></svg>
                <span>Call Client</span>
              </a>
              ${gpsBtn}
            </div>
            <div class="flex flex-wrap gap-2">
              ${registerPayBtn}
              ${photoBtn}
              ${(j.order_status === 'pending' || j.order_status === 'booked') ? `
                <button type="button" onclick="App.updateJobStatus(${j.id}, 'in_progress')" class="btn btn-primary btn-sm text-[11px]">Start Tagging</button>
              ` : ''}
              ${j.order_status === 'in_progress' ? `
                <button type="button" onclick="App.updateJobStatus(${j.id}, 'completed')" ${j.vehicle_photo ? '' : 'disabled title="Upload a photo of the tagged vehicle first"'} class="btn btn-success btn-sm text-[11px]">Mark Done (Lock Sales Order)</button>
              ` : ''}
              <button type="button" onclick="App.viewReceiptForBooking(${j.id})" class="btn btn-secondary btn-sm text-[11px]">${isLockedOrder ? 'Sales Order Receipt' : 'Quotation Slip'}</button>
            </div>
          </div>
        </div>
      `;
    });

    container.innerHTML = html;
  },

  updateJobStatus: async function (bookingId, newStatus) {
    if (newStatus === 'completed') {
      const ok = await this.confirmDialog(
        'Mark this job as DONE / COMPLETED? This will permanently convert the quotation into a LOCKED SALES ORDER.',
        { title: 'Complete & Lock Sales Order', confirmText: 'Mark Done & Lock', tone: 'primary' }
      );
      if (!ok) return;
    }
    try {
      const payload = { id: bookingId, order_status: newStatus };
      const res = await fetch('api/sales.php?action=update_status', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.success) {
        if (newStatus === 'completed') {
          App.notify(data.message || 'Job marked COMPLETED. Converted to a LOCKED SALES ORDER.', 'success');
          this.loadBookedOrders();
          this.loadJobsQueue();
          this.viewReceiptForBooking(bookingId);
        } else {
          this.loadJobsQueue();
        }
      } else {
        App.notify(data.error || 'Failed to update job status.', 'error');
      }
    } catch (e) {
      App.notify('Error updating job status.', 'error');
    }
  },

  viewReceiptForBooking: function (bookingId) {
    this.switchView('receipt');
    this.loadThermalReceipt(bookingId);
  },

  // -----------------------------------------------------------
  // MANAGER LIVE DASHBOARD & TIMELINE MOVEMENT
  // -----------------------------------------------------------
  loadDashboardData: async function () {
    const period = document.getElementById('mgr-period-filter')?.value || 'all';
    try {
      const res = await fetch(`api/reports.php?action=dashboard&period=${period}`);
      const data = await res.json();
      if (data.success) {
        this.renderDashboardMetrics(data.metrics);
        this.renderLeaderboard(data.leaderboard);
        this.renderTopPartners(data.top_partners);
      }
    } catch (e) {
      console.log('Error loading dashboard:', e);
    }
  },

  renderDashboardMetrics: function (m) {
    const set = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
    set('metric-total-areas', m.total_areas || 0);
    set('metric-total-referrers', m.total_referrers || 0);
    set('metric-total-pins', m.total_pins || 0);
    set('metric-total-bookings', m.total_bookings || 0);
    set('metric-completed-vehicles', m.completed_vehicles || 0);
    set('metric-revenue', 'KES ' + (m.collected_revenue || 0).toLocaleString());
    set('metric-commissions', 'KES ' + (m.total_commissions || 0).toLocaleString());
    set('metric-marketer-commissions', 'KES ' + (m.total_marketer_commissions || 0).toLocaleString());
  },

  renderLeaderboard: function (leaders) {
    const container = document.getElementById('marketer-leaderboard-body');
    if (!container) return;

    let html = '';
    leaders.forEach((u, idx) => {
      html += `
        <tr class="border-b border-slate-200 text-xs">
          <td class="p-2.5 font-bold text-slate-700">#${idx + 1}</td>
          <td class="p-2.5 font-semibold text-slate-900">${this.esc(u.name)}</td>
          <td class="p-2.5 text-center font-bold text-indigo-700 font-mono">${u.areas_count || 0}</td>
          <td class="p-2.5 text-center font-bold text-violet-700 font-mono">${u.referrers_count || 0}</td>
          <td class="p-2.5 text-center font-bold text-sky-800 font-mono">${u.bookings_count || 0}</td>
          <td class="p-2.5 text-right font-mono font-bold text-slate-900">KES ${parseFloat(u.revenue_generated || 0).toLocaleString()}</td>
          <td class="p-2.5 text-right font-mono font-bold text-emerald-700">KES ${parseFloat(u.marketer_commission_earned || 0).toLocaleString()}</td>
        </tr>
      `;
    });
    container.innerHTML = html;
  },

  renderTopPartners: function (partners) {
    const container = document.getElementById('top-partners-table-body');
    if (!container) return;

    let html = '';
    partners.forEach(p => {
      html += `
        <tr class="border-b border-slate-200 text-xs">
          <td class="p-3 font-semibold text-slate-900">${p.business_name}</td>
          <td class="p-3 capitalize text-slate-600">${p.category.replace('_', ' ')}</td>
          <td class="p-3 text-slate-600">${p.county}</td>
          <td class="p-3 text-center font-bold text-slate-900 font-mono">${p.total_leads}</td>
          <td class="p-3 text-center font-bold text-emerald-700 font-mono">${p.completed_sales}</td>
          <td class="p-3 text-right font-mono font-bold text-slate-900">KES ${parseFloat(p.total_commission_accrued).toLocaleString()}</td>
        </tr>
      `;
    });
    container.innerHTML = html;
  },

  loadMarketerTimelineTrail: async function () {
    const marketerId = document.getElementById('mgr-timeline-marketer')?.value || '';
    const date = document.getElementById('mgr-timeline-date')?.value || '';

    if (!this.map) return;
    this.switchView('map');

    try {
      const res = await fetch(`api/reports.php?action=timeline&marketer_id=${marketerId}&date=${date}`);
      const data = await res.json();

      if (data.success && data.timeline.length > 0) {
        if (this.timelineLayer) this.timelineLayer.clearLayers();

        const latLngs = [];
        data.timeline.forEach((point, i) => {
          const lat = parseFloat(point.latitude);
          const lon = parseFloat(point.longitude);
          latLngs.push([lat, lon]);

          // Breadcrumb marker
          const numMarker = L.circleMarker([lat, lon], {
            radius: 9,
            fillColor: '#f59e0b',
            color: '#ffffff',
            weight: 2,
            opacity: 1,
            fillOpacity: 0.9
          });
          numMarker.bindPopup(`<b>Stop #${i + 1} (${point.created_at.substring(11, 16)})</b><br>${point.location_label || point.activity_type}`);
          this.timelineLayer.addLayer(numMarker);
        });

        // Draw connecting route polyline
        const routeLine = L.polyline(latLngs, {
          color: '#f59e0b',
          weight: 4,
          opacity: 0.8,
          dashArray: '6, 8'
        });
        this.timelineLayer.addLayer(routeLine);

        this.map.fitBounds(routeLine.getBounds(), { padding: [40, 40] });
        App.notify(`Route trail plotted with ${data.timeline.length} movement stops!`);
      } else {
        App.notify('No movement logs found for this marketer on the selected date.');
      }
    } catch (e) {
      App.notify('Error fetching timeline route.');
    }
  },

  // -----------------------------------------------------------
  // APP ADMIN SETTINGS & DYNAMIC CONTROL CENTER (Leoivard Ongule)
  // -----------------------------------------------------------
  loadAdminSettings: async function () {
    try {
      const res = await fetch('api/admin.php?action=status');
      const data = await res.json();
      if (data.success) {
        if (data.db_health) {
          this.renderDbHealth(data.db_health);
        } else if (data.system) {
          const dbStatus = document.getElementById('admin-db-status');
          if (dbStatus) {
            dbStatus.textContent = `${data.system.db_driver.toUpperCase()} (${data.system.sqlite_size})`;
          }
        }
      }
      this.loadAdminUsersList();
    } catch (e) {
      console.log('Error loading admin settings:', e);
    }
  },

  switchAdminSubTab: function (tabName) {
    const tabs = ['smtp', 'pricing', 'biz', 'users', 'system'];
    tabs.forEach(t => {
      const panel = document.getElementById('admin-panel-' + t);
      const btn = document.getElementById('admin-subtab-' + t);
      if (panel) {
        if (t === tabName) {
          panel.classList.remove('hidden');
        } else {
          panel.classList.add('hidden');
        }
      }
      if (btn) {
        if (t === tabName) {
          btn.className = 'px-3.5 py-2 rounded border border-sky-600 bg-sky-50 text-sky-800 whitespace-nowrap transition cursor-pointer font-bold';
        } else {
          btn.className = 'px-3.5 py-2 rounded border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 whitespace-nowrap transition cursor-pointer font-medium';
        }
      }
    });

    if (tabName === 'users') {
      this.loadAdminUsersList();
    } else if (tabName === 'system') {
      this.checkDbStatus(false);
      this.loadEmailLogs();
    }
  },

  loadFullAdminSettings: async function () {
    try {
      const res = await fetch('api/admin.php?action=get_settings');
      const data = await res.json();
      if (!data.success) {
        App.notify(data.error || 'Failed to load app settings.');
        return;
      }

      const s = data.settings || {};
      const sys = data.system || {};

      // 1. Mail Settings
      const isSmtp = (s.mail_driver === 'smtp');
      const mailRadio = document.getElementById('driver-mail');
      const smtpRadio = document.getElementById('driver-smtp');
      if (mailRadio) mailRadio.checked = !isSmtp;
      if (smtpRadio) smtpRadio.checked = isSmtp;
      this.toggleMailDriver(isSmtp ? 'smtp' : 'mail');

      const hostInp = document.getElementById('setting-smtp-host');
      const portInp = document.getElementById('setting-smtp-port');
      const encSelect = document.getElementById('setting-smtp-encryption');
      const userInp = document.getElementById('setting-smtp-username');
      const passInp = document.getElementById('setting-smtp-password');
      const fromEmailInp = document.getElementById('setting-smtp-from-email');
      const fromNameInp = document.getElementById('setting-smtp-from-name');
      const alertEmailInp = document.getElementById('setting-alert-email');

      if (hostInp) hostInp.value = s.smtp_host || 'mail.flowcode.co.ke';
      if (portInp) portInp.value = s.smtp_port || '465';
      if (encSelect) encSelect.value = s.smtp_encryption || 'ssl';
      if (userInp) userInp.value = s.smtp_username || 'leoivardomondi@flowcode.co.ke';
      if (passInp) passInp.value = '';
      if (fromEmailInp) fromEmailInp.value = s.smtp_from_email || 'leoivardomondi@flowcode.co.ke';
      if (fromNameInp) fromNameInp.value = s.smtp_from_name || 'LaserTag Pro Kenya';
      if (alertEmailInp) alertEmailInp.value = s.alert_email || 'leoivardomondi@flowcode.co.ke';

      // Checkboxes
      const chkAlerts = document.getElementById('setting-send-alerts');
      const chkSignup = document.getElementById('setting-alert-signup');
      const chkPin = document.getElementById('setting-alert-pin');
      const chkRef = document.getElementById('setting-alert-referrer');
      const chkPend = document.getElementById('setting-alert-pending');
      const chkBook = document.getElementById('setting-alert-booking');
      if (chkAlerts) chkAlerts.checked = (s.send_email_alerts !== '0' && s.send_email_alerts !== 0);
      if (chkSignup) chkSignup.checked = (s.alert_on_signup !== '0' && s.alert_on_signup !== 0);
      if (chkPin) chkPin.checked = (s.alert_on_pin !== '0' && s.alert_on_pin !== 0);
      if (chkRef) chkRef.checked = (s.alert_on_referrer !== '0' && s.alert_on_referrer !== 0);
      if (chkPend) chkPend.checked = (s.alert_on_pending_approval !== '0' && s.alert_on_pending_approval !== 0);
      if (chkBook) chkBook.checked = (s.alert_on_booking !== '0' && s.alert_on_booking !== 0);

      // Pre-fill test recipient
      const testToInp = document.getElementById('smtp-test-recipient');
      if (testToInp && !testToInp.value) {
        testToInp.value = s.alert_email || 'leoivardomondi@flowcode.co.ke';
      }

      // 2. Dynamic Pricing Settings
      const priceExt = document.getElementById('setting-price-exterior');
      const priceTyres = document.getElementById('setting-price-tyres');
      const priceMirrors = document.getElementById('setting-price-mirrors');
      const defaultComm = document.getElementById('setting-default-comm');

      if (priceExt) priceExt.value = s.pricing_exterior_only || '3000';
      if (priceTyres) priceTyres.value = s.pricing_tyres_addon || '1000';
      if (priceMirrors) priceMirrors.value = s.pricing_mirrors_only || '1500';
      if (defaultComm) defaultComm.value = s.default_commission || '300';

      // 3. Business Profile
      const bizName = document.getElementById('setting-biz-name');
      const bizPhone = document.getElementById('setting-biz-phone');
      const bizEmail = document.getElementById('setting-biz-email');
      const bizLoc = document.getElementById('setting-biz-location');
      const rcptFooter = document.getElementById('setting-receipt-footer');

      if (bizName) bizName.value = s.biz_name || 'LaserTag Pro Kenya';
      if (bizPhone) bizPhone.value = s.biz_phone || '+254112831700';
      if (bizEmail) bizEmail.value = s.biz_email || 'leoivardomondi@flowcode.co.ke';
      if (bizLoc) bizLoc.value = s.biz_location || 'Maziwa Road, Kakamega & Along Obote Road, Kisumu';
      if (rcptFooter) rcptFooter.value = s.receipt_footer || 'Authentic Laser Anti-Theft Marking. Verified in Kenya.';

      // 4. System Diagnostics
      const dbSizeEl = document.getElementById('admin-system-db-size');
      if (dbSizeEl) dbSizeEl.textContent = sys.sqlite_size || 'N/A';

      if (data.db_health) {
        this.renderDbHealth(data.db_health);
      } else {
        this.checkDbStatus(false);
      }

      // Load Users and Logs
      this.loadAdminUsersList();
      this.loadEmailLogs();
    } catch (e) {
      console.log('Error loading full admin settings:', e);
    }
  },

  toggleMailDriver: function (driver) {
    const container = document.getElementById('smtp-fields-container');
    if (!container) return;
    if (driver === 'smtp') {
      container.classList.remove('opacity-60');
      container.querySelectorAll('input, select').forEach(el => el.disabled = false);
    } else {
      container.classList.add('opacity-60');
      // Keep inputs enabled so admin can configure them even while on host mail()
    }
  },

  togglePasswordVisibility: function (inputId) {
    const inp = document.getElementById(inputId);
    if (!inp) return;
    inp.type = (inp.type === 'password') ? 'text' : 'password';
  },

  saveEmailSettings: async function () {
    const btn = document.getElementById('btn-save-email-settings');
    const origHtml = btn ? btn.innerHTML : '';
    if (btn) {
      btn.disabled = true;
      btn.innerHTML = '<span>Saving settings...</span>';
    }

    try {
      const isSmtp = document.getElementById('driver-smtp')?.checked;
      const payload = {
        mail_driver: isSmtp ? 'smtp' : 'mail',
        smtp_host: document.getElementById('setting-smtp-host')?.value || '',
        smtp_port: document.getElementById('setting-smtp-port')?.value || '465',
        smtp_encryption: document.getElementById('setting-smtp-encryption')?.value || 'ssl',
        smtp_username: document.getElementById('setting-smtp-username')?.value || '',
        smtp_from_email: document.getElementById('setting-smtp-from-email')?.value || '',
        smtp_from_name: document.getElementById('setting-smtp-from-name')?.value || 'LaserTag Pro Kenya',
        alert_email: document.getElementById('setting-alert-email')?.value || '',
        send_email_alerts: document.getElementById('setting-send-alerts')?.checked ? '1' : '0',
        alert_on_signup: document.getElementById('setting-alert-signup')?.checked ? '1' : '0',
        alert_on_pin: document.getElementById('setting-alert-pin')?.checked ? '1' : '0',
        alert_on_referrer: document.getElementById('setting-alert-referrer')?.checked ? '1' : '0',
        alert_on_pending_approval: document.getElementById('setting-alert-pending')?.checked ? '1' : '0',
        alert_on_booking: document.getElementById('setting-alert-booking')?.checked ? '1' : '0'
      };

      const passVal = document.getElementById('setting-smtp-password')?.value;
      if (passVal && passVal.trim() !== '') {
        payload.smtp_password = passVal;
      }

      const res = await fetch('api/admin.php?action=save_settings', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.success) {
        App.notify('Email and SMTP server settings updated successfully.');
      } else {
        App.notify(data.error || 'Failed to save email settings.');
      }
    } catch (e) {
      App.notify('Network error while saving email settings.');
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = origHtml;
      }
    }
  },

  runSmtpTest: async function () {
    const btn = document.getElementById('btn-run-smtp-test');
    const consoleBox = document.getElementById('smtp-test-console');
    const recipient = document.getElementById('smtp-test-recipient')?.value || 'leoivardomondi@flowcode.co.ke';

    if (btn) {
      btn.disabled = true;
      btn.textContent = 'Connecting to server...';
    }
    if (consoleBox) {
      consoleBox.classList.remove('hidden');
      consoleBox.textContent = `[Init] Initiating connection test to ${recipient}...\n[Time] ${new Date().toLocaleTimeString()}\nConnecting to socket...\n`;
    }

    try {
      const isSmtp = document.getElementById('driver-smtp')?.checked;
      const testPayload = {
        recipient: recipient,
        mail_driver: isSmtp ? 'smtp' : 'mail',
        smtp_host: document.getElementById('setting-smtp-host')?.value || '',
        smtp_port: document.getElementById('setting-smtp-port')?.value || '465',
        smtp_encryption: document.getElementById('setting-smtp-encryption')?.value || 'ssl',
        smtp_username: document.getElementById('setting-smtp-username')?.value || '',
        smtp_from_email: document.getElementById('setting-smtp-from-email')?.value || '',
        smtp_from_name: document.getElementById('setting-smtp-from-name')?.value || 'LaserTag Pro Kenya'
      };

      const passVal = document.getElementById('setting-smtp-password')?.value;
      if (passVal && passVal.trim() !== '') {
        testPayload.smtp_password = passVal;
      }

      const res = await fetch('api/admin.php?action=test_smtp', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(testPayload)
      });
      const data = await res.json();

      let logText = '';
      if (data.diagnostics && Array.isArray(data.diagnostics)) {
        logText = data.diagnostics.join('\n');
      } else {
        logText = `Result: ${data.message || 'No log details available.'}`;
      }

      if (data.sent) {
        logText += `\n\n========================================\n[STATUS: SUCCESS] Verification email accepted by host for ${data.recipient}! Check inbox.\n========================================`;
      } else {
        logText += `\n\n========================================\n[STATUS: ERROR] Test email dispatch failed. Review server codes above.\n========================================`;
      }

      if (consoleBox) {
        consoleBox.textContent = logText;
      }
    } catch (e) {
      if (consoleBox) {
        consoleBox.textContent += `\n[Fatal Client Error] Unable to complete test request: ${e.message}`;
      }
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = `<svg class="w-4 h-4 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg><span>Test Connection & Send Ping</span>`;
      }
    }
  },

  savePricingSettings: async function () {
    const btn = document.getElementById('btn-save-pricing');
    const origHtml = btn ? btn.innerHTML : '';
    if (btn) {
      btn.disabled = true;
      btn.innerHTML = '<span>Saving pricing...</span>';
    }

    try {
      const payload = {
        pricing_exterior_only: document.getElementById('setting-price-exterior')?.value || '3000',
        pricing_tyres_addon: document.getElementById('setting-price-tyres')?.value || '1000',
        pricing_mirrors_only: document.getElementById('setting-price-mirrors')?.value || '1500',
        default_commission: document.getElementById('setting-default-comm')?.value || '300'
      };

      const res = await fetch('api/admin.php?action=save_settings', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.success) {
        App.notify('Dynamic pricing updated. Booking calculator has refreshed with the new rates.');
        // Refresh catalog in memory
        this.loadPartsCatalog();
      } else {
        App.notify(data.error || 'Failed to save pricing.');
      }
    } catch (e) {
      App.notify('Network error while saving pricing.');
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = origHtml;
      }
    }
  },

  saveBusinessSettings: async function () {
    const btn = document.getElementById('btn-save-biz');
    const origHtml = btn ? btn.innerHTML : '';
    if (btn) {
      btn.disabled = true;
      btn.innerHTML = '<span>Saving profile...</span>';
    }

    try {
      const payload = {
        biz_name: document.getElementById('setting-biz-name')?.value || 'LaserTag Pro Kenya',
        biz_phone: document.getElementById('setting-biz-phone')?.value || '+254112831700',
        biz_email: document.getElementById('setting-biz-email')?.value || 'leoivardomondi@flowcode.co.ke',
        biz_location: document.getElementById('setting-biz-location')?.value || 'Maziwa Road, Kakamega & Along Obote Road, Kisumu',
        receipt_footer: document.getElementById('setting-receipt-footer')?.value || 'Authentic Laser Anti-Theft Marking. Verified in Kenya.'
      };

      const res = await fetch('api/admin.php?action=save_settings', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.success) {
        App.notify('Business profile and receipt metadata updated successfully.');
      } else {
        App.notify(data.error || 'Failed to save business settings.');
      }
    } catch (e) {
      App.notify('Network error while saving business profile.');
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = origHtml;
      }
    }
  },

  loadAdminUsersList: async function () {
    try {
      const res = await fetch('api/admin.php?action=users');
      const data = await res.json();
      if (!data.success || !data.users) return;

      this.allAdminUsers = data.users;

      const fullTbody = document.getElementById('admin-full-users-tbody');
      const dashTbody = document.getElementById('admin-users-table-body');

      let fullHtml = '';
      let dashHtml = '';

      const totalMods = Object.keys(this.modulesCatalog).length;

      data.users.forEach(u => {
        const roleBadge = this.formatRoleBadgeHtml(u.role);
        const assignedAreas = Array.isArray(u.assigned_areas) ? u.assigned_areas : [];
        const areasHtml = (u.role === 'admin' || u.role === 'manager' || assignedAreas.length === 0)
          ? '<div class="text-[10px] text-emerald-700 font-semibold mt-1">Areas: All Areas</div>'
          : `<div class="text-[10px] text-indigo-800 font-semibold mt-1">Areas: ${assignedAreas.map(a => this.esc(a)).join(', ')}</div>`;

        const isRoot = (parseInt(u.id) === 1 || (u.email && u.email.toLowerCase() === 'leoivardomondi@flowcode.co.ke'));
        const isSelf = this.currentUser && parseInt(this.currentUser.id) === parseInt(u.id);
        const roleChanger = isRoot
          ? '<span class="text-slate-500 font-bold text-[11px]">&bull; Root Super Admin</span>'
          : `
            <div class="flex items-center gap-1.5">
              <select id="user-role-select-${u.id}" class="form-control text-[11px] py-1 px-1.5 w-44">
                <option value="marketer" ${u.role === 'marketer' ? 'selected' : ''}>Marketer</option>
                <option value="installer" ${u.role === 'installer' ? 'selected' : ''}>Installer</option>
                <option value="marketer_installer" ${u.role === 'marketer_installer' ? 'selected' : ''}>Marketer + Installer (Both)</option>
                <option value="manager" ${u.role === 'manager' ? 'selected' : ''}>Manager</option>
                <option value="admin" ${u.role === 'admin' ? 'selected' : ''}>App Admin</option>
              </select>
              <button type="button" onclick="App.updateUserRole(${u.id})" class="btn btn-secondary btn-sm text-[11px] py-1 px-2.5 shrink-0">
                Change
              </button>
            </div>
          `;

        const activeModCount = Array.isArray(u.effective_modules) ? u.effective_modules.length : 0;
        const deleteBtn = (!isRoot && !isSelf)
          ? `<button type="button" onclick="App.deleteUserAccount(${u.id}, '${this.esc(u.name)}')" class="btn btn-secondary btn-sm text-[11px] py-1 px-2 text-rose-700 border-rose-200 cursor-pointer" title="Delete user">Delete</button>`
          : '';
        const manageAppsBtn = `
          <div class="flex flex-wrap items-center gap-1.5">
            <button type="button" onclick="App.openUserModulesModal(${u.id})" class="btn btn-primary btn-sm text-[11px] py-1 px-2.5 flex items-center gap-1.5 whitespace-nowrap cursor-pointer">
              <svg class="w-3.5 h-3.5 stroke-white stroke-2 fill-none" viewBox="0 0 24 24"><rect x="3" y="3" width="5" height="5" rx="1"></rect><rect x="10" y="3" width="5" height="5" rx="1"></rect><rect x="17" y="3" width="5" height="5" rx="1"></rect><rect x="3" y="10" width="5" height="5" rx="1"></rect><rect x="10" y="10" width="5" height="5" rx="1"></rect><rect x="17" y="10" width="5" height="5" rx="1"></rect><rect x="3" y="17" width="5" height="5" rx="1"></rect><rect x="10" y="17" width="5" height="5" rx="1"></rect><rect x="17" y="17" width="5" height="5" rx="1"></rect></svg>
              <span>Manage Access (${activeModCount}/${totalMods})</span>
            </button>
            ${deleteBtn}
          </div>
        `;

        const status = u.account_status || 'active';
        const statusBadge = status === 'active'
          ? '<span class="text-[10px] font-bold text-emerald-800 bg-emerald-50 border border-emerald-200 px-1.5 py-0.5 rounded uppercase">Active</span>'
          : (status === 'pending_approval'
            ? '<span class="text-[10px] font-bold text-amber-800 bg-amber-50 border border-amber-200 px-1.5 py-0.5 rounded uppercase">Pending Approval</span>'
            : '<span class="text-[10px] font-bold text-rose-800 bg-rose-50 border border-rose-200 px-1.5 py-0.5 rounded uppercase">Suspended</span>');
        const accessBtns = isRoot ? '' : (status === 'active'
          ? `<button type="button" onclick="App.setUserStatus(${u.id}, 'suspended')" class="btn btn-secondary btn-sm text-[11px] py-1 px-2 text-rose-700 border-rose-200">Suspend</button>`
          : `<button type="button" onclick="App.setUserStatus(${u.id}, 'active')" class="btn btn-success btn-sm text-[11px] py-1 px-2">Approve Access</button>`);

        fullHtml += `
          <tr class="border-b border-slate-100 hover:bg-slate-50">
            <td class="p-2">
              <div class="font-bold text-slate-900">${this.esc(u.name)}</div>
              <div class="text-[11px] text-slate-500 font-mono">${this.esc(u.email)} &bull; M-Pesa: ${this.esc(u.phone || 'None')}</div>
              <div class="mt-1 flex items-center gap-1.5">${statusBadge} ${accessBtns}</div>
            </td>
            <td class="p-2">${roleBadge}${areasHtml}</td>
            <td class="p-2">${roleChanger}</td>
            <td class="p-2">${manageAppsBtn}</td>
          </tr>
        `;

        dashHtml += `
          <tr class="border-b border-slate-100 hover:bg-slate-50">
            <td class="p-2 font-semibold text-slate-900">${this.esc(u.name)}</td>
            <td class="p-2">${roleBadge}</td>
            <td class="p-2 font-mono text-slate-600">${this.esc(u.email)}</td>
            <td class="p-2 font-mono text-slate-600">${this.esc(u.phone || '-')}</td>
          </tr>
        `;
      });

      if (fullTbody) fullTbody.innerHTML = fullHtml;
      if (dashTbody) dashTbody.innerHTML = dashHtml;
    } catch (e) {
      console.log('Error loading users list:', e);
    }
  },

  setUserStatus: async function (userId, status) {
    try {
      const res = await fetch('api/admin.php?action=update_user_status', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ user_id: userId, account_status: status })
      });
      const data = await res.json();
      App.notify(data.message || data.error);
      if (data.success) this.loadAdminUsersList();
    } catch (e) {
      App.notify('Error updating account access.');
    }
  },

  deleteUserAccount: async function (userId, userName) {
    const ok = await this.confirmDialog(
      `Permanently delete user account "${userName}"? They will immediately lose app access.`,
      { title: 'Delete User Account', confirmText: 'Delete User', tone: 'danger' }
    );
    if (!ok) return;
    try {
      const res = await fetch('api/admin.php?action=delete_user', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ user_id: userId })
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'User account deleted.', 'success');
        this.loadAdminUsersList();
        this.loadDashboardChangeLogs();
      } else {
        this.notify(data.error || 'Failed to delete user.', 'error');
      }
    } catch (e) {
      this.notify('Network error deleting user account.', 'error');
    }
  },

  updateUserRole: async function (userId) {
    const select = document.getElementById(`user-role-select-${userId}`);
    if (!select) return;
    const newRole = select.value;

    try {
      const res = await fetch('api/admin.php?action=update_user_role', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ user_id: userId, role: newRole })
      });
      const data = await res.json();

      if (data.success) {
        App.notify(data.message || `User role updated successfully to ${newRole.toUpperCase()}!`);
        this.loadAdminUsersList();
      } else {
        App.notify(data.error || 'Failed to update user role.');
      }
    } catch (err) {
      App.notify('Error updating user role.');
    }
  },

  createStaffAccount: async function (e) {
    e.preventDefault();
    const name = document.getElementById('staff-new-name')?.value;
    const email = document.getElementById('staff-new-email')?.value;
    const phone = document.getElementById('staff-new-phone')?.value;
    const role = document.getElementById('staff-new-role')?.value;
    const password = document.getElementById('staff-new-pass')?.value;

    try {
      const res = await fetch('api/admin.php?action=create_user', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ name, email, phone, role, password })
      });
      const data = await res.json();
      if (data.success) {
        App.notify(data.message || 'Staff member added successfully!');
        document.getElementById('admin-add-staff-form')?.reset();
        this.loadAdminUsersList();
      } else {
        App.notify(data.error || 'Failed to add staff member.');
      }
    } catch (err) {
      App.notify('Error creating staff account.');
    }
  },

  loadEmailLogs: async function () {
    const box = document.getElementById('admin-email-logs-container');
    if (!box) return;

    try {
      const res = await fetch('api/admin.php?action=email_logs');
      const data = await res.json();
      if (data.success && data.logs && data.logs.length > 0) {
        box.textContent = data.logs.join('\n');
      } else {
        box.textContent = 'No email dispatch logs recorded yet. Logs will appear here once notifications are triggered.';
      }
    } catch (e) {
      box.textContent = 'Unable to read email logs.';
    }
  },

  sendTestEmail: async function () {
    const btn = document.getElementById('btn-test-mail');
    if (btn) {
      btn.disabled = true;
      btn.textContent = 'Sending mail ping...';
    }
    try {
      const res = await fetch('api/admin.php?action=test_email');
      const data = await res.json();
      App.notify(data.message || 'Test email triggered to Leoivard Ongule!');
    } catch (e) {
      App.notify('Error triggering test email.');
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = `<svg class="w-3.5 h-3.5 stroke-slate-700 stroke-2 fill-none" viewBox="0 0 24 24"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg><span>Send Test Email Ping to Leoivard</span>`;
      }
    }
  },

  // -----------------------------------------------------------
  // SQLITE DATABASE HEALTH & RECONNECT TRIGGERS (Leoivard Ongule)
  // -----------------------------------------------------------
  checkDbStatus: async function (showToast = false) {
    const testBtns = [
      document.getElementById('btn-test-db-connection'),
      document.querySelector('#admin-header-db-pill')?.parentElement?.querySelector('button')
    ].filter(Boolean);

    testBtns.forEach(b => {
      b.disabled = true;
      b.classList.add('opacity-70');
    });

    try {
      const res = await fetch('api/admin.php?action=db_status');
      const data = await res.json();
      if (data && data.health) {
        this.renderDbHealth(data.health, 'Diagnostic ping check executed');
        if (showToast) {
          const h = data.health;
          if (h.status === 'active') {
            App.notify(`SQLite Database is ACTIVE & CONNECTED\n\nâ€¢ Response Latency: ${h.latency_ms} ms\nâ€¢ Storage Engine: SQLite 3 (${h.journal_mode} Mode)\nâ€¢ Integrity Check: ${h.integrity}\nâ€¢ Verified Tables: ${h.tables_count}\nâ€¢ Storage File: ${h.sqlite_file} (${h.file_size_formatted})`);
          } else {
            App.notify(`Database Status Alert:\n${h.message || 'Database offline or unresponsive.'}\n\nPlease click "Reconnect SQLite" to restore connection.`);
          }
        }
      } else {
        throw new Error(data.error || 'Invalid server response');
      }
    } catch (e) {
      console.error('Database health check failed:', e);
      this.renderDbHealth({
        status: 'offline',
        connected: false,
        driver: 'sqlite',
        latency_ms: 0,
        message: e.message || 'Connection test failed',
        tables_count: 0,
        tables: []
      }, 'Diagnostic check failed: ' + e.message);
      if (showToast) {
        App.notify('Database connection test failed: ' + (e.message || 'Server error. Click "Reconnect SQLite" to attempt reconnection.'));
      }
    } finally {
      testBtns.forEach(b => {
        b.disabled = false;
        b.classList.remove('opacity-70');
      });
    }
  },

  reconnectDatabase: async function () {
    const confirmReconnect = await this.confirmDialog('Trigger explicit reconnection & schema verification for SQLite database?', { title: 'Reconnect SQLite', confirmText: 'Reconnect', tone: 'info' });
    if (!confirmReconnect) return;

    const reconnectBtns = [
      document.getElementById('btn-reconnect-db'),
      document.querySelectorAll('#admin-settings-card button')[1]
    ].filter(Boolean);

    reconnectBtns.forEach(b => {
      b.disabled = true;
      b.classList.add('opacity-70');
    });

    try {
      const res = await fetch('api/admin.php?action=reconnect_db', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ force: true })
      });
      const data = await res.json();
      if (data && data.health) {
        this.renderDbHealth(data.health, 'Explicit SQLite Reconnection Handshake: ' + (data.message || 'Success'));
        const h = data.health;
        if (data.success && h.status === 'active') {
          App.notify(`SQLite Connection Re-established Successfully!\n\nâ€¢ Status: ACTIVE\nâ€¢ Response Latency: ${h.latency_ms} ms\nâ€¢ Journal Mode: ${h.journal_mode}\nâ€¢ Foreign Keys: ${h.foreign_keys}\nâ€¢ Integrity Check: ${h.integrity}\nâ€¢ Tables Verified: ${h.tables_count}`);
        } else {
          App.notify('Reconnection result: ' + (data.message || 'Could not verify database. Check server error logs.'));
        }
      } else {
        App.notify(data.error || 'Failed to reconnect database.');
      }
    } catch (e) {
      App.notify('Error triggering SQLite reconnection: ' + (e.message || 'Network error'));
    } finally {
      reconnectBtns.forEach(b => {
        b.disabled = false;
        b.classList.remove('opacity-70');
      });
    }
  },

  renderDbHealth: function (h, logMessage = null) {
    if (!h) return;
    const isActive = (h.status === 'active' && h.connected);

    // 1. Admin Header Pill
    const headerPill = document.getElementById('admin-header-db-pill');
    if (headerPill) {
      if (isActive) {
        headerPill.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded text-xs font-bold bg-emerald-50 text-emerald-800 border border-emerald-300';
        headerPill.innerHTML = `<span class="w-2 h-2 rounded-full bg-emerald-600 animate-pulse"></span> SQLite Active (${h.latency_ms} ms | ${h.journal_mode || 'WAL'})`;
      } else {
        headerPill.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded text-xs font-bold bg-rose-50 text-rose-800 border border-rose-300';
        headerPill.innerHTML = `<span class="w-2 h-2 rounded-full bg-rose-600"></span> Database Inactive`;
      }
    }

    // 2. Manager Dashboard Card status text
    const dashDbStatus = document.getElementById('admin-db-status');
    if (dashDbStatus) {
      if (isActive) {
        dashDbStatus.textContent = `SQLite (${h.file_size_formatted || ''}) â€¢ Active (${h.latency_ms} ms)`;
        dashDbStatus.className = 'font-mono text-emerald-700 font-bold';
      } else {
        dashDbStatus.textContent = 'SQLite Inactive / Error';
        dashDbStatus.className = 'font-mono text-rose-700 font-bold';
      }
    }

    // 3. System Subpanel Badge
    const panelBadge = document.getElementById('admin-db-status-badge');
    if (panelBadge) {
      if (isActive) {
        panelBadge.className = 'inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-xs font-bold bg-emerald-100 text-emerald-800 border border-emerald-300';
        panelBadge.innerHTML = `<span class="w-2 h-2 rounded-full bg-emerald-600 animate-pulse"></span> Active & Connected`;
      } else {
        panelBadge.className = 'inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-xs font-bold bg-rose-100 text-rose-800 border border-rose-300';
        panelBadge.innerHTML = `<span class="w-2 h-2 rounded-full bg-rose-600"></span> Inactive / Offline`;
      }
    }

    // 4. Metric Boxes
    const statStatus = document.getElementById('admin-db-stat-status');
    if (statStatus) {
      statStatus.innerHTML = isActive ? '<span class="text-emerald-700">â— Active</span>' : '<span class="text-rose-700">â— Offline</span>';
    }
    const statPing = document.getElementById('admin-db-stat-ping');
    if (statPing) {
      statPing.textContent = `Ping: ${h.latency_ms || 0} ms`;
    }
    const statJournal = document.getElementById('admin-db-stat-journal');
    if (statJournal) {
      statJournal.textContent = `SQLite 3 (${h.journal_mode || 'WAL'})`;
    }
    const statFk = document.getElementById('admin-db-stat-fk');
    if (statFk) {
      statFk.textContent = `Driver: ${h.driver || 'sqlite'} | FK: ${h.foreign_keys || 'ON'}`;
    }
    const statSize = document.getElementById('admin-db-stat-size');
    if (statSize) {
      statSize.textContent = h.file_size_formatted || '0 KB';
    }
    const statPerm = document.getElementById('admin-db-stat-perm');
    if (statPerm) {
      const rw = (h.is_readable ? 'Read: YES' : 'Read: NO') + ' | ' + (h.is_writable ? 'Write: YES' : 'Write: NO');
      statPerm.textContent = rw;
      statPerm.className = (h.is_readable && h.is_writable) ? 'text-[10px] text-emerald-700 font-mono mt-0.5' : 'text-[10px] text-rose-700 font-mono mt-0.5';
    }
    const statTables = document.getElementById('admin-db-stat-tables');
    if (statTables) {
      statTables.textContent = `${h.tables_count || 0} Tables`;
    }
    const statIntegrity = document.getElementById('admin-db-stat-integrity');
    if (statIntegrity) {
      statIntegrity.textContent = `Integrity: ${h.integrity || 'OK'}`;
      statIntegrity.className = (h.integrity === 'ok') ? 'text-[10px] text-emerald-700 font-mono mt-0.5' : 'text-[10px] text-amber-700 font-mono mt-0.5';
    }
    const statPath = document.getElementById('admin-db-stat-path');
    if (statPath) {
      statPath.textContent = h.sqlite_path || 'api/laser_marketing.sqlite';
    }
    const statDir = document.getElementById('admin-db-stat-dir');
    if (statDir) {
      statDir.textContent = h.dir_writable ? 'Writable (Permits SQLite WAL journaling)' : 'Warning: Directory not writable';
      statDir.className = h.dir_writable ? 'text-emerald-700 font-semibold' : 'text-rose-700 font-semibold';
    }
    const totalTablesLabel = document.getElementById('admin-db-total-tables-label');
    if (totalTablesLabel) {
      totalTablesLabel.textContent = `${h.tables_count || 0} tables verified`;
    }

    // 5. Render Tables Breakdown Grid
    const tablesListEl = document.getElementById('admin-db-tables-list');
    if (tablesListEl && h.tables && Array.isArray(h.tables)) {
      if (h.tables.length === 0) {
        tablesListEl.innerHTML = '<div class="p-2 bg-rose-50 text-rose-700 border border-rose-200 rounded col-span-2 sm:col-span-4">No application tables detected. Click "Reconnect SQLite" to initialize schema.</div>';
      } else {
        const counts = h.table_counts || {};
        tablesListEl.innerHTML = h.tables.map(tbl => {
          const count = counts[tbl] !== undefined ? counts[tbl] : 0;
          return `
            <div class="p-2 bg-slate-50 border border-slate-200 rounded flex items-center justify-between">
              <span class="font-mono text-slate-800 text-[11px] truncate" title="${tbl}">${tbl}</span>
              <span class="bg-white px-1.5 py-0.5 border border-slate-200 rounded font-bold text-slate-700 text-[10px] ml-1">${count}</span>
            </div>
          `;
        }).join('');
      }
    }

    // 6. Diagnostic Console output
    const consoleBox = document.getElementById('admin-db-diagnostic-console');
    if (consoleBox) {
      const now = new Date().toLocaleTimeString();
      const reportLines = [
        `[${now}] ${logMessage || 'Database Health Check Event'}`,
        `  â”œâ”€ Status        : ${h.status.toUpperCase()} (${h.connected ? 'Connected' : 'Offline'})`,
        `  â”œâ”€ Response Ping : ${h.latency_ms} ms`,
        `  â”œâ”€ Storage Engine: SQLite 3 (${h.journal_mode || 'WAL'} Mode) | Foreign Keys: ${h.foreign_keys || 'ON'}`,
        `  â”œâ”€ Integrity     : ${h.integrity || 'N/A'}`,
        `  â”œâ”€ File Path     : ${h.sqlite_path || 'api/laser_marketing.sqlite'}`,
        `  â”œâ”€ File Size     : ${h.file_size_formatted || '0 KB'} (Readable: ${h.is_readable ? 'YES' : 'NO'}, Writable: ${h.is_writable ? 'YES' : 'NO'})`,
        `  â”œâ”€ Dir Writable  : ${h.dir_writable ? 'YES' : 'NO'}`,
        `  â”œâ”€ Schema Tables : ${h.tables_count || 0} active [${(h.tables || []).join(', ')}]`,
        `  â””â”€ Verdict       : ${h.message || (isActive ? 'Healthy and ready for queries' : 'Connection issues detected')}`
      ];
      consoleBox.textContent = reportLines.join('\n');
    }
  },

  // -----------------------------------------------------------
  // ACCOUNTING, EXPENSES, EXPENSE TYPES & PROFIT/LOSS (P&L)
  // -----------------------------------------------------------
  accountingData: null,
  activeAccountingSubTab: 'pnl',
  _accountingStaffList: [],

  switchAccountingSubTab: function (tabName) {
    const perms = this.accountingData ? (this.accountingData.permissions || {}) : {};
    if ((tabName === 'pnl' || tabName === 'types' || tabName === 'capital') && perms.can_view_pnl === false) {
      tabName = 'record';
    }
    this.activeAccountingSubTab = tabName;

    const tabs = ['pnl', 'record', 'ledger', 'capital', 'types'];
    tabs.forEach(t => {
      const panel = document.getElementById('acc-panel-' + t);
      const btn = document.getElementById('acc-subtab-' + t);
      if (panel) {
        if (t === tabName) panel.classList.remove('hidden');
        else panel.classList.add('hidden');
      }
      if (btn) {
        if (t === tabName) {
          btn.className = 'px-3.5 py-2 rounded border border-emerald-600 bg-emerald-50 text-emerald-800 whitespace-nowrap transition cursor-pointer font-bold';
        } else {
          btn.className = 'px-3.5 py-2 rounded border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 whitespace-nowrap transition cursor-pointer font-medium';
        }
      }
    });
  },

  loadAccountingData: async function () {
    try {
      const period = document.getElementById('acc-period-select')?.value || 'this_month';
      const statusFilter = document.getElementById('acc-filter-status')?.value || '';
      const typeFilter = document.getElementById('acc-filter-type')?.value || '';
      const fundingFilter = document.getElementById('acc-filter-funding')?.value || '';

      const qs = new URLSearchParams({
        action: 'summary',
        period: period,
        status: statusFilter,
        expense_type_id: typeFilter
      });
      if (fundingFilter) qs.set('funding', fundingFilter);

      const res = await fetch('api/accounting.php?' + qs.toString(), {
        headers: this.getAuthHeaders()
      });
      const data = await res.json();
      if (!data.success) {
        const msg = data.error || 'Unable to load accounting data.';
        App.notify(msg, 'error');
        const tbody = document.getElementById('pnl-statement-tbody');
        if (tbody) tbody.innerHTML = `<tr><td class="py-3 text-rose-600 text-center" colspan="2">${this.esc(msg)}</td></tr>`;
        return;
      }

      this.accountingData = data;
      this.renderAccountingUI(data);
    } catch (e) {
      console.error('Error loading accounting data:', e);
      const tbody = document.getElementById('pnl-statement-tbody');
      if (tbody) tbody.innerHTML = '<tr><td class="py-3 text-rose-600 text-center" colspan="2">Failed to load financial statement. Please refresh or try again.</td></tr>';
    }
  },

  populateAccountingStaffSelects: function (staffList) {
    this._accountingStaffList = staffList || [];
    const buildOpts = (placeholder) => {
      let html = `<option value="">${placeholder}</option>`;
      this._accountingStaffList.forEach(s => {
        html += `<option value="${s.id}">${this.esc(s.name)} (${this.esc(s.role)})</option>`;
      });
      return html;
    };
    const recSel = document.getElementById('exp-paid-by-staff-id');
    if (recSel) {
      const prev = recSel.value;
      recSel.innerHTML = buildOpts('-- Select Staff Member --');
      if (prev) recSel.value = prev;
      else if (this.currentUser?.id) recSel.value = String(this.currentUser.id);
    }
    const editSel = document.getElementById('edit-exp-staff-id');
    if (editSel) {
      const prevE = editSel.value;
      editSel.innerHTML = buildOpts('-- Select Staff --');
      if (prevE) editSel.value = prevE;
    }
  },

  onExpenseKindOrFundingChange: function () {
    const kind = document.getElementById('exp-entry-kind')?.value || 'expense';
    const paidByEl = document.getElementById('exp-paid-by-type');
    const capCb = document.getElementById('exp-is-capital-share');
    const staffWrap = document.getElementById('exp-staff-payer-wrapper');
    const typeSel = document.getElementById('exp-type-id');

    if (kind === 'investment') {
      if (paidByEl && paidByEl.value === 'company') {
        paidByEl.value = 'staff_capital';
      }
      if (capCb) capCb.checked = true;
      // Auto-select Starting Investment category if none selected
      if (typeSel && !typeSel.value) {
        const match = (this._accountingTypesCache || []).find(t => t.category_group === 'capital');
        if (match) typeSel.value = String(match.id);
      }
    } else if (kind === 'product_purchase') {
      if (typeSel && !typeSel.value) {
        const match = (this._accountingTypesCache || []).find(t => (t.name || '').toLowerCase().includes('product'));
        if (match) typeSel.value = String(match.id);
      }
    }

    const paidBy = paidByEl ? paidByEl.value : 'company';
    if (paidBy === 'staff_capital' && capCb) {
      capCb.checked = true;
    } else if (kind === 'expense' && paidBy !== 'staff_capital' && capCb) {
      capCb.checked = false;
    }

    if (staffWrap) {
      staffWrap.classList.toggle('opacity-70', paidBy === 'company');
    }
  },

  openRecordCapitalShortcut: function (kind) {
    this.switchAccountingSubTab('record');
    const kindSel = document.getElementById('exp-entry-kind');
    const paidSel = document.getElementById('exp-paid-by-type');
    const capCb = document.getElementById('exp-is-capital-share');
    const typeSel = document.getElementById('exp-type-id');
    if (kindSel) kindSel.value = kind;
    if (typeSel) typeSel.value = '';
    if (kind === 'investment') {
      if (paidSel) paidSel.value = 'staff_capital';
      if (capCb) capCb.checked = true;
    } else if (kind === 'product_purchase') {
      if (paidSel) paidSel.value = 'company';
      if (capCb) capCb.checked = false;
    }
    this.onExpenseKindOrFundingChange();
    document.getElementById('exp-amount')?.focus();
  },

  filterUnreimbursedLedger: function () {
    const fSel = document.getElementById('acc-filter-funding');
    const sSel = document.getElementById('acc-filter-status');
    if (fSel) fSel.value = 'unreimbursed';
    if (sSel) sSel.value = '';
    this.switchAccountingSubTab('ledger');
    this.loadAccountingData();
  },

  renderCapitalAndShares: function (pnl) {
    if (!pnl) return;
    const fmt = (n) => 'KES ' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
    const cap = pnl.capital_summary || {};
    const reimb = pnl.reimbursements_summary || {};

    const set = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
    set('cap-kpi-total-pool', fmt(cap.total_capital_pool || 0));
    set('cap-kpi-starting', fmt(cap.starting_investments_total || 0));
    set('cap-kpi-products', fmt(cap.product_purchases_total || 0));
    set('cap-kpi-products-cap', 'In Shares: ' + fmt(cap.product_purchases_capital || 0));
    set('cap-kpi-reimb-owed', fmt(reimb.total_owed || 0));
    set('cap-kpi-reimb-paid', 'Reimbursed: ' + fmt(reimb.total_reimbursed || 0));

    const shBody = document.getElementById('acc-shareholders-tbody');
    if (shBody) {
      const list = cap.shareholders || [];
      if (!list.length) {
        shBody.innerHTML = '<tr><td colspan="5" class="p-4 text-center text-slate-400">No approved starting investments or capital contributions recorded yet.</td></tr>';
      } else {
        shBody.innerHTML = list.map(s => `
          <tr class="hover:bg-slate-50">
            <td class="p-2.5 font-bold text-slate-900">
              ${this.esc(s.contributor_name)}
              ${s.product_purchase_amt > 0 ? `<div class="text-[10px] font-normal text-slate-500">Incl. Product Purchases: ${fmt(s.product_purchase_amt)}</div>` : ''}
            </td>
            <td class="p-2.5 text-center font-mono text-slate-700">${s.entries_count}</td>
            <td class="p-2.5 text-right font-mono font-bold text-indigo-800">${fmt(s.capital_amount)}</td>
            <td class="p-2.5">
              <div class="flex items-center gap-2">
                <div class="w-24 bg-slate-200 rounded-full h-2 overflow-hidden">
                  <div class="bg-indigo-600 h-2 rounded-full" style="width: ${Math.min(100, Number(s.share_pct || 0))}%"></div>
                </div>
                <span class="font-mono font-bold text-slate-900">${Number(s.share_pct || 0).toFixed(2)}%</span>
              </div>
            </td>
            <td class="p-2.5 text-right font-mono font-bold text-emerald-700">${fmt(s.realized_profit_share || 0)}</td>
          </tr>
        `).join('');
      }
    }

    const rBody = document.getElementById('acc-reimbursements-tbody');
    if (rBody) {
      const rList = reimb.by_staff || [];
      if (!rList.length) {
        rBody.innerHTML = '<tr><td colspan="4" class="p-4 text-center text-slate-400">No staff-paid reimbursable expenses recorded yet.</td></tr>';
      } else {
        rBody.innerHTML = rList.map(r => `
          <tr class="hover:bg-slate-50">
            <td class="p-2.5 font-bold text-slate-900">${this.esc(r.staff_name)}</td>
            <td class="p-2.5 text-center font-mono">${r.unreimbursed_count || 0}</td>
            <td class="p-2.5 text-right font-mono font-bold ${Number(r.owed_amount) > 0 ? 'text-amber-700' : 'text-slate-400'}">${fmt(r.owed_amount || 0)}</td>
            <td class="p-2.5 text-right font-mono font-semibold text-emerald-700">${fmt(r.reimbursed_amount || 0)}</td>
          </tr>
        `).join('');
      }
    }
  },

  renderAccountingUI: function (data) {
    if (data.financial_lock) {
      this.financialLock = data.financial_lock;
      this.updateFinancialLockUI();
    }
    const perms = data.permissions || {};
    const level = perms.access_level || 'none';
    const groups = data.category_groups || {};

    // 1. Access Level Badge & Header
    const badgeEl = document.getElementById('acc-access-level-badge');
    const subEl = document.getElementById('acc-header-subtitle');
    if (badgeEl) {
      if (level === 'full_admin') {
        badgeEl.textContent = 'Full Admin Access';
        badgeEl.className = 'text-[10px] bg-slate-900 text-white px-2 py-0.5 rounded font-bold uppercase';
        if (subEl) subEl.textContent = 'Full Profit & Loss control, approvals, expense types & audit deletion';
      } else if (level === 'manager') {
        badgeEl.textContent = 'Manager P&L Access';
        badgeEl.className = 'text-[10px] bg-emerald-700 text-white px-2 py-0.5 rounded font-bold uppercase';
        if (subEl) subEl.textContent = 'Profit & Loss dashboard, expense recording, approvals & CSV export';
      } else {
        badgeEl.textContent = 'Field Expense Claims Only';
        badgeEl.className = 'text-[10px] bg-sky-700 text-white px-2 py-0.5 rounded font-bold uppercase';
        if (subEl) subEl.textContent = 'Submit your field expenses and track Manager/Admin approval status';
      }
    }

    // 2. Enforce Tab & Button Visibility Based on Access Level
    const pnlTabBtn = document.getElementById('acc-subtab-pnl');
    const capitalTabBtn = document.getElementById('acc-subtab-capital');
    const typesTabBtn = document.getElementById('acc-subtab-types');
    const exportBtn = document.getElementById('btn-acc-export-csv');
    const staffNotice = document.getElementById('acc-staff-submit-notice');
    const mySummary = document.getElementById('acc-my-claims-summary');

    if (pnlTabBtn) pnlTabBtn.style.display = perms.can_view_pnl ? 'inline-block' : 'none';
    if (capitalTabBtn) capitalTabBtn.style.display = perms.can_view_pnl ? 'inline-block' : 'none';
    if (typesTabBtn) typesTabBtn.style.display = perms.can_manage_types ? 'inline-block' : 'none';
    if (exportBtn) {
      if (perms.can_export) exportBtn.classList.remove('hidden');
      else exportBtn.classList.add('hidden');
    }
    if (staffNotice) {
      if (!perms.can_approve) staffNotice.classList.remove('hidden');
      else staffNotice.classList.add('hidden');
    }
    if (mySummary) {
      if (!perms.can_view_pnl && data.my_stats) {
        mySummary.classList.remove('hidden');
        const fmt = (n) => 'KES ' + Number(n || 0).toLocaleString();
        const myApp = document.getElementById('acc-my-approved');
        const myPen = document.getElementById('acc-my-pending');
        const myRej = document.getElementById('acc-my-rejected');
        if (myApp) myApp.textContent = fmt(data.my_stats.approved_total);
        if (myPen) myPen.textContent = fmt(data.my_stats.pending_total);
        if (myRej) myRej.textContent = fmt(data.my_stats.rejected_total);
      } else {
        mySummary.classList.add('hidden');
      }
    }

    // If user cannot view P&L and currently on pnl/types/capital, switch to record tab
    if (!perms.can_view_pnl && (this.activeAccountingSubTab === 'pnl' || this.activeAccountingSubTab === 'types' || this.activeAccountingSubTab === 'capital')) {
      this.switchAccountingSubTab('record');
    } else {
      this.switchAccountingSubTab(this.activeAccountingSubTab);
    }

    this.populateAccountingStaffSelects(data.staff_list || []);

    // 3. Populate Expense Type Dropdowns (Record form & Ledger filter)
    const activeTypes = (data.expense_types || []).filter(t => Number(t.is_active) === 1);
    const formSelect = document.getElementById('exp-type-id');
    if (formSelect) {
      const prev = formSelect.value;
      const grouped = {};
      activeTypes.forEach(t => {
        const gLabel = groups[t.category_group] || t.category_group;
        if (!grouped[gLabel]) grouped[gLabel] = [];
        grouped[gLabel].push(t);
      });
      let optsHtml = '<option value="">Select Expense Type...</option>';
      Object.keys(grouped).forEach(gLabel => {
        optsHtml += `<optgroup label="${gLabel}">`;
        grouped[gLabel].forEach(t => {
          optsHtml += `<option value="${t.id}">${t.name}</option>`;
        });
        optsHtml += '</optgroup>';
      });
      formSelect.innerHTML = optsHtml;
      if (prev) formSelect.value = prev;
    }

    const filterTypeSelect = document.getElementById('acc-filter-type');
    if (filterTypeSelect) {
      const prevF = filterTypeSelect.value;
      let fHtml = '<option value="">All Expense Types</option>';
      (data.expense_types || []).forEach(t => {
        fHtml += `<option value="${t.id}">${t.name}</option>`;
      });
      filterTypeSelect.innerHTML = fHtml;
      if (prevF) filterTypeSelect.value = prevF;
    }

    // 4. Render P&L Dashboard & Capital/Shares Panel (Admin & Manager only)
    if (perms.can_view_pnl && data.pnl) {
      this.renderPnlDashboard(data.pnl, groups);
      this.renderCapitalAndShares(data.pnl);
    }

    // 5. Render Expense Ledger
    this.renderExpenseLedger(data.expenses || [], perms, groups);

    // 6. Render Expense Types Management
    if (perms.can_manage_types) {
      this.renderExpenseTypes(data.expense_types || [], perms, groups);
    }
  },

  renderPnlDashboard: function (pnl, groups) {
    const fmt = (n) => 'KES ' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });

    // Pending approval banner
    const pendBanner = document.getElementById('acc-pending-banner');
    const pendCountTxt = document.getElementById('acc-pending-count-text');
    if (pendBanner && pendCountTxt) {
      if (pnl.pending_count > 0) {
        pendBanner.classList.remove('hidden');
        pendCountTxt.textContent = `${pnl.pending_count} pending expense claim(s) totaling ${fmt(pnl.total_pending_expenses)}`;
      } else {
        pendBanner.classList.add('hidden');
      }
    }

    // 4 KPI Cards
    const setEl = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
    setEl('pnl-kpi-revenue', fmt(pnl.collected_revenue));
    setEl('pnl-kpi-billed', `Billed: ${fmt(pnl.gross_billed_revenue)}`);
    setEl('pnl-kpi-expenses', fmt(pnl.total_approved_expenses));
    setEl('pnl-kpi-pending', `Pending approval: ${fmt(pnl.total_pending_expenses)}`);
    setEl('pnl-kpi-net', (pnl.net_profit < 0 ? '-' : '') + fmt(Math.abs(pnl.net_profit)));
    setEl('pnl-kpi-margin', `${pnl.net_margin_pct}%`);
    setEl('pnl-kpi-gross-margin', `Gross Margin: ${pnl.gross_margin_pct}%`);
    setEl('pnl-statement-period', `${pnl.period_label} â€¢ Cash Collected vs. Approved Expenses`);

    const netEl = document.getElementById('pnl-kpi-net');
    const statusEl = document.getElementById('pnl-kpi-status');
    const netCard = document.getElementById('pnl-kpi-net-card');
    if (pnl.net_profit >= 0) {
      if (netEl) netEl.className = 'text-lg font-black text-emerald-700 font-mono mt-1';
      if (statusEl) { statusEl.textContent = 'Net Profit'; statusEl.className = 'text-[10px] font-semibold text-emerald-700 mt-0.5'; }
      if (netCard) netCard.className = 'card p-3.5 border-l-4 border-l-emerald-600';
    } else {
      if (netEl) netEl.className = 'text-lg font-black text-rose-700 font-mono mt-1';
      if (statusEl) { statusEl.textContent = 'Net Loss'; statusEl.className = 'text-[10px] font-semibold text-rose-700 mt-0.5'; }
      if (netCard) netCard.className = 'card p-3.5 border-l-4 border-l-rose-600';
    }

    // Formal P&L Statement Table
    const tbody = document.getElementById('pnl-statement-tbody');
    if (tbody) {
      const netColor = pnl.net_profit >= 0 ? 'text-emerald-700' : 'text-rose-700';
      tbody.innerHTML = `
        <tr class="bg-slate-50 font-bold text-slate-700 uppercase text-[10px]"><td colspan="2" class="py-1.5 px-2">1. Revenue / Income</td></tr>
        <tr><td class="py-2 px-2 text-slate-600">Gross Billed Sales (${pnl.total_bookings} bookings, ${pnl.total_invoices || 0} invoices${pnl.total_unbilled_orders ? `, ${pnl.total_unbilled_orders} uninvoiced orders` : ''})</td><td class="py-2 px-2 text-right font-mono text-slate-700">${fmt(pnl.gross_billed_revenue)}</td></tr>
        <tr><td class="py-2 px-2 text-slate-500 pl-5">Less: Unpaid Customer Receivables</td><td class="py-2 px-2 text-right font-mono text-amber-700">(${fmt(pnl.unpaid_receivables)})</td></tr>
        <tr class="bg-sky-50/60 font-bold"><td class="py-2 px-2 text-sky-900">Total Collected Cash Revenue</td><td class="py-2 px-2 text-right font-mono text-sky-900">${fmt(pnl.collected_revenue)}</td></tr>

        <tr class="bg-slate-50 font-bold text-slate-700 uppercase text-[10px]"><td colspan="2" class="py-1.5 px-2">2. Direct Costs / Cost of Goods Sold (COGS)</td></tr>
        <tr><td class="py-2 px-2 text-slate-600">Direct Tagging Consumables &amp; COGS Expenses</td><td class="py-2 px-2 text-right font-mono text-rose-700">(${fmt(pnl.cogs_expenses)})</td></tr>
        <tr class="bg-slate-50 font-bold"><td class="py-2 px-2 text-slate-900">Gross Profit (${pnl.gross_margin_pct}% margin)</td><td class="py-2 px-2 text-right font-mono text-slate-900">${fmt(pnl.gross_profit)}</td></tr>

        <tr class="bg-slate-50 font-bold text-slate-700 uppercase text-[10px]"><td colspan="2" class="py-1.5 px-2">3. Operating Expenses (OpEx)</td></tr>
        <tr><td class="py-2 px-2 text-slate-600">Marketing &amp; Field Operations (Fuel, Posters, Travel)</td><td class="py-2 px-2 text-right font-mono text-rose-700">(${fmt(pnl.marketing_expenses)})</td></tr>
        <tr><td class="py-2 px-2 text-slate-600">Staff Wages, Installer &amp; Marketer Allowances</td><td class="py-2 px-2 text-right font-mono text-rose-700">(${fmt(pnl.payroll_expenses)})</td></tr>
        <tr><td class="py-2 px-2 text-slate-600">Laser Equipment &amp; Maintenance</td><td class="py-2 px-2 text-right font-mono text-rose-700">(${fmt(pnl.equipment_expenses)})</td></tr>
        <tr><td class="py-2 px-2 text-slate-600">General Operating (Rent, Airtime, Permits, Utilities)</td><td class="py-2 px-2 text-right font-mono text-rose-700">(${fmt(Math.max(0, Number(pnl.operating_expenses || 0) - Number(pnl.transaction_charges || 0)))})</td></tr>
        <tr><td class="py-2 px-2 text-slate-600">M-Pesa &amp; Transaction Charges</td><td class="py-2 px-2 text-right font-mono text-rose-700">(${fmt(pnl.transaction_charges || 0)})</td></tr>
        <tr class="font-semibold"><td class="py-2 px-2 text-slate-800">Total Operating Expenses</td><td class="py-2 px-2 text-right font-mono text-rose-800">(${fmt(pnl.total_opex)})</td></tr>

        <tr class="bg-slate-900 text-white font-bold text-xs">
          <td class="py-2.5 px-2.5">NET PROFIT / (LOSS) (${pnl.net_margin_pct}% Margin)</td>
          <td class="py-2.5 px-2.5 text-right font-mono ${pnl.net_profit >= 0 ? 'text-emerald-300' : 'text-rose-300'}">${pnl.net_profit < 0 ? '-' : ''}${fmt(Math.abs(pnl.net_profit))}</td>
        </tr>
        <tr class="bg-slate-50 text-[11px]">
          <td class="py-2 px-2 text-slate-500">Memo: Accrued Booking Referral Commissions (${fmt(pnl.booking_commissions)}) &rarr; Net After Commissions</td>
          <td class="py-2 px-2 text-right font-mono font-semibold ${netColor}">${pnl.net_profit_after_commissions < 0 ? '-' : ''}${fmt(Math.abs(pnl.net_profit_after_commissions))}</td>
        </tr>
      `;
    }

    // Breakdown by Expense Type (Horizontal Bars)
    const breakdownBox = document.getElementById('pnl-breakdown-by-type');
    if (breakdownBox) {
      const items = pnl.breakdown_by_type || [];
      const totalExp = pnl.total_approved_expenses || 0;
      if (items.length === 0 || totalExp <= 0) {
        breakdownBox.innerHTML = '<div class="text-slate-400 text-center py-6">No approved expenses recorded in this period.</div>';
      } else {
        breakdownBox.innerHTML = items.map(item => {
          const amt = Number(item.total_amount || 0);
          const pct = Math.min(100, Math.round((amt / totalExp) * 100));
          const grp = groups[item.category_group] || item.category_group;
          return `
            <div>
              <div class="flex items-center justify-between text-[11px] mb-1">
                <div class="font-semibold text-slate-800 truncate pr-2">${item.expense_type_name} <span class="text-[10px] font-normal text-slate-400">(${item.entry_count})</span></div>
                <div class="font-mono font-bold text-slate-900 shrink-0">${fmt(amt)} <span class="text-[10px] text-slate-500 font-normal">(${pct}%)</span></div>
              </div>
              <div class="w-full bg-slate-100 rounded-full h-2 overflow-hidden">
                <div class="bg-emerald-600 h-2 rounded-full" style="width: ${pct}%"></div>
              </div>
              <div class="text-[9px] text-slate-400 mt-0.5">${grp}</div>
            </div>
          `;
        }).join('');
      }
    }

    // 6-Month P&L Trend Table
    const trendTbody = document.getElementById('pnl-monthly-trend-tbody');
    if (trendTbody) {
      const trend = pnl.monthly_trend || [];
      trendTbody.innerHTML = trend.map(m => {
        const netCls = m.net_profit >= 0 ? 'text-emerald-700 font-bold' : 'text-rose-700 font-bold';
        return `
          <tr>
            <td class="p-2 font-sans font-semibold text-slate-800">${m.month}</td>
            <td class="p-2 text-right text-sky-800">${Number(m.revenue).toLocaleString()}</td>
            <td class="p-2 text-right text-rose-700">${Number(m.expenses).toLocaleString()}</td>
            <td class="p-2 text-right ${netCls}">${m.net_profit < 0 ? '-' : ''}${Number(Math.abs(m.net_profit)).toLocaleString()}</td>
          </tr>
        `;
      }).join('');
    }
  },

  renderExpenseLedger: function (expenses, perms, groups) {
    this._accountingExpensesCache = expenses || [];
    const container = document.getElementById('acc-expenses-list');
    if (!container) return;

    if (!expenses || expenses.length === 0) {
      container.innerHTML = '<div class="text-slate-400 text-center py-8 bg-slate-50 rounded border border-slate-200">No expense records found for the selected period &amp; filters.</div>';
      return;
    }

    const fmt = (n) => 'KES ' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });

    container.innerHTML = expenses.map(exp => {
      const isCancelledExp = (exp.status === 'cancelled');
      let statusBadge = '<span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 border border-emerald-200">Approved</span>';
      if (exp.status === 'pending') {
        statusBadge = '<span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-amber-100 text-amber-800 border border-amber-200">Pending</span>';
      } else if (exp.status === 'rejected') {
        statusBadge = '<span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-rose-100 text-rose-800 border border-rose-200">Rejected</span>';
      } else if (isCancelledExp) {
        statusBadge = '<span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-rose-700 text-white border border-rose-700">Cancelled</span>';
      }

      const grpLabel = groups[exp.category_group] || exp.category_group;
      const entryKind = exp.entry_kind || 'expense';
      const paidByType = exp.paid_by_type || 'company';
      const isCapShare = Number(exp.is_capital_share || 0) === 1 || entryKind === 'investment' || paidByType === 'staff_capital' || exp.category_group === 'capital';
      const reimbStatus = exp.reimbursement_status || 'not_applicable';

      let kindBadge = '';
      if (entryKind === 'investment') {
        kindBadge = '<span class="text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-indigo-100 text-indigo-800 border border-indigo-300">Investment / Capital</span>';
      } else if (entryKind === 'product_purchase') {
        kindBadge = '<span class="text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-sky-100 text-sky-800 border border-sky-300">Product Purchase</span>';
      }
      const shareBadge = isCapShare
        ? '<span class="text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-purple-100 text-purple-900 border border-purple-300">Counts Toward Shares</span>'
        : '';

      let fundingBadge = '<span class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-slate-200 text-slate-700">Paid by Company</span>';
      if (paidByType === 'staff_reimburse') {
        fundingBadge = reimbStatus === 'reimbursed'
          ? '<span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-800 border border-emerald-200">Staff Paid &bull; Reimbursed</span>'
          : '<span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-amber-100 text-amber-900 border border-amber-300">Staff Paid &bull; To Be Reimbursed</span>';
      } else if (paidByType === 'staff_capital') {
        fundingBadge = '<span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-indigo-50 text-indigo-800 border border-indigo-200">Staff Paid &bull; Capital / Shares</span>';
      }

      const isOwner = Number(exp.recorded_by) === Number(this.currentUser?.id);
      const canCancelThis = !isCancelledExp && (perms.can_approve || (isOwner && exp.status !== 'approved'));
      const canRestoreThis = isCancelledExp && (perms.can_approve || isOwner);
      const canDeleteThis = perms.can_delete_approved || (exp.status !== 'approved' && (perms.can_approve || isOwner));

      let actionsHtml = '';
      if (perms.can_approve && exp.status === 'pending') {
        actionsHtml += `
          <button type="button" onclick="App.updateExpenseStatus(${exp.id}, 'approved')" class="btn btn-primary btn-sm text-[11px] h-8 px-2.5 bg-emerald-700 hover:bg-emerald-800">Approve</button>
          <button type="button" onclick="App.updateExpenseStatus(${exp.id}, 'rejected')" class="btn btn-secondary btn-sm text-[11px] h-8 px-2.5 text-rose-700 border-rose-200">Reject</button>
        `;
      }
      if (perms.can_approve && exp.status === 'approved' && paidByType === 'staff_reimburse') {
        if (reimbStatus !== 'reimbursed') {
          actionsHtml += `
            <button type="button" onclick="App.markExpenseReimbursed(${exp.id}, 'reimbursed', '${this.esc(exp.paid_by_staff_name || 'Staff')}')" class="btn btn-success btn-sm text-[11px] h-8 px-2.5">Mark Reimbursed</button>
          `;
        } else {
          actionsHtml += `
            <button type="button" onclick="App.markExpenseReimbursed(${exp.id}, 'unreimbursed', '${this.esc(exp.paid_by_staff_name || 'Staff')}')" class="btn btn-secondary btn-sm text-[11px] h-8 px-2 text-amber-800 border-amber-200">Undo Reimburse</button>
          `;
        }
      }
      if (perms.can_approve && !isCancelledExp) {
        actionsHtml += `
          <button type="button" onclick="App.openEditExpenseModal(${exp.id})" class="btn btn-secondary btn-sm text-[11px] h-8 px-2" title="Edit expense (requires Admin unlock)">Edit</button>
        `;
      }
      if (canCancelThis) {
        actionsHtml += `
          <button type="button" onclick="App.cancelExpense(${exp.id}, ${exp.status === 'approved' ? 'true' : 'false'})" class="btn btn-secondary btn-sm text-[11px] h-8 px-2 text-amber-800 border-amber-300" title="Cancel expense entry">Cancel</button>
        `;
      }
      if (canRestoreThis) {
        actionsHtml += `
          <button type="button" onclick="App.restoreExpense(${exp.id})" class="btn btn-secondary btn-sm text-[11px] h-8 px-2 text-emerald-700 border-emerald-200">Restore</button>
        `;
      }
      if (perms.can_approve) {
        actionsHtml += `
          <button type="button" onclick="App.openChangeLogsModal('expense', ${exp.id}, '${this.esc(exp.expense_ref)}')" class="btn btn-secondary btn-sm text-[11px] h-8 px-2">Logs</button>
        `;
      }
      if (canDeleteThis) {
        actionsHtml += `
          <button type="button" onclick="App.deleteExpense(${exp.id})" class="btn btn-secondary btn-sm text-[11px] h-8 px-2 text-rose-700 border-rose-200" title="Delete expense">Delete</button>
        `;
      }

      return `
        <div class="p-3 ${isCancelledExp ? 'bg-rose-50/40 border-rose-200 opacity-75' : (isCapShare ? 'bg-indigo-50/30 border-indigo-200' : 'bg-slate-50 border-slate-200')} border rounded-lg flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-1.5">
              <strong class="text-slate-900 text-xs">${this.esc(exp.expense_type_name)}</strong>
              ${statusBadge}
              ${kindBadge}
              ${shareBadge}
              ${fundingBadge}
              <span class="text-[10px] px-1.5 py-0.5 rounded bg-white border border-slate-200 text-slate-600">${this.esc(grpLabel)}</span>
            </div>
            <div class="text-[11px] text-slate-600 mt-1 flex flex-wrap gap-x-3 gap-y-0.5">
              <span>Date: <strong class="font-mono">${this.esc(exp.expense_date)}</strong></span>
              <span>Ref: <strong class="font-mono">${this.esc(exp.expense_ref)}</strong></span>
              ${exp.paid_by_staff_name ? `<span>Paid by Staff: <strong class="text-indigo-900">${this.esc(exp.paid_by_staff_name)}</strong></span>` : ''}
              ${exp.vendor_payee ? `<span>Vendor/Payee: <strong>${this.esc(exp.vendor_payee)}</strong></span>` : ''}
              <span>Via: <strong class="uppercase">${this.esc(exp.payment_method)}</strong>${exp.reference_no ? ` (${this.esc(exp.reference_no)})` : ''}</span>
            </div>
            ${exp.description ? `<div class="text-[11px] text-slate-500 mt-1">${this.esc(exp.description)}</div>` : ''}
            <div class="text-[10px] text-slate-400 mt-1">
              Recorded by: <strong>${this.esc(exp.recorded_by_name || 'Staff')}</strong>
              ${exp.approved_by_name ? ` &bull; Reviewed by: <strong>${this.esc(exp.approved_by_name)}</strong>` : ''}
              ${exp.reimbursed_by_name ? ` &bull; Reimbursed by: <strong class="text-emerald-700">${this.esc(exp.reimbursed_by_name)}</strong>` : ''}
            </div>
          </div>
          <div class="flex sm:flex-col items-center sm:items-end justify-between gap-2 shrink-0 border-t sm:border-t-0 border-slate-200 pt-2 sm:pt-0">
            <div class="text-right">
              <div class="text-sm font-black font-mono text-slate-900">${fmt(exp.amount)}</div>
              ${Number(exp.transaction_cost || 0) > 0 ? `<div class="text-[10px] font-mono text-rose-700">+ Fee: ${fmt(exp.transaction_cost)} (Total: ${fmt(Number(exp.amount) + Number(exp.transaction_cost))})</div>` : ''}
            </div>
            ${actionsHtml ? `<div class="flex flex-wrap items-center gap-1.5 justify-end">${actionsHtml}</div>` : ''}
          </div>
        </div>
      `;
    }).join('');
  },

  renderExpenseTypes: function (types, perms, groups) {
    this._accountingTypesCache = types || [];
    const list = document.getElementById('acc-types-list');
    if (!list) return;

    if (!types || types.length === 0) {
      list.innerHTML = '<div class="py-4 text-center text-slate-400">No expense types configured.</div>';
      return;
    }

    list.innerHTML = types.map(t => {
      const isActive = Number(t.is_active) === 1;
      const grpLabel = groups[t.category_group] || t.category_group;
      const toggleBtn = perms.can_toggle_types
        ? `<button type="button" onclick="App.toggleExpenseType(${t.id}, ${isActive ? 0 : 1})" class="btn btn-secondary btn-sm text-[11px] h-8 px-2.5">${isActive ? 'Deactivate' : 'Activate'}</button>`
        : '';

      return `
        <div class="py-2.5 flex items-center justify-between gap-3 ${isActive ? '' : 'opacity-60'}">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-1.5">
              <strong class="text-slate-900">${t.name}</strong>
              <span class="text-[10px] px-1.5 py-0.5 rounded bg-slate-100 border border-slate-200 text-slate-700 font-semibold">${grpLabel}</span>
              <span class="text-[10px] px-1.5 py-0.5 rounded font-bold uppercase ${isActive ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-slate-200 text-slate-600'}">${isActive ? 'Active' : 'Inactive'}</span>
            </div>
            ${t.description ? `<div class="text-[11px] text-slate-500 mt-0.5">${t.description}</div>` : ''}
          </div>
          <div class="shrink-0">${toggleBtn}</div>
        </div>
      `;
    }).join('');
  },

  markExpenseReimbursed: async function (expenseId, newStatus, staffName) {
    if (newStatus === 'unreimbursed' && !await this.ensureFinancialUnlocked()) return;
    const reason = await this.promptDialog(
      newStatus === 'reimbursed'
        ? `Confirm that the company has reimbursed ${staffName} for this expense? Optional M-Pesa / receipt note:`
        : `Revert reimbursement for ${staffName} back to Unreimbursed? Enter reason:`,
      { title: newStatus === 'reimbursed' ? 'Mark Staff Reimbursed' : 'Undo Reimbursement', placeholder: 'e.g. Sent via M-Pesa code...', confirmText: newStatus === 'reimbursed' ? 'Mark Reimbursed' : 'Revert', tone: newStatus === 'reimbursed' ? 'primary' : 'danger' }
    );
    if (reason === null) return;
    try {
      const res = await fetch('api/accounting.php?action=mark_reimbursed', {
        method: 'POST',
        headers: this.getAuthHeaders({ 'Content-Type': 'application/json' }),
        body: JSON.stringify({ id: expenseId, reimbursement_status: newStatus, reason })
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Reimbursement status updated.', 'success');
        await this.loadAccountingData();
        this.loadDashboardChangeLogs();
      } else {
        this.notify(data.error || 'Unable to update reimbursement status.', 'error');
      }
    } catch (e) {
      this.notify('Network error updating reimbursement status.', 'error');
    }
  },

  parseMpesaOutgoing: function (msg) {
    const text = String(msg || '').trim();
    if (!text) return null;
    const codeM = text.match(/\b([A-Z0-9]{10})\b\s+Confirmed/i) || text.match(/\b([A-Z]{2}[A-Z0-9]{8})\b/);
    const amtM = text.match(/Ksh\s*([0-9,]+(?:\.[0-9]{1,2})?)/i);
    const txM = text.match(/Transaction\s+cost[,:\s]*Ksh\s*([0-9,]+(?:\.[0-9]{1,2})?)/i);
    const payeeM = text.match(/(?:sent|paid)\s+to\s+(.+?)(?:\s+on\s+\d|\.\s+on\s+\d|\.\s*New\s+M-?PESA|$)/i)
      || text.match(/Withdraw\s+Ksh[0-9,.]+\s+from\s+(.+?)(?:\s+New\s+M-?PESA|$)/i);
    const dateM = text.match(/\bon\s+(\d{1,2})\/(\d{1,2})\/(\d{2,4})\b/i);
    let isoDate = '';
    if (dateM) {
      const yr = dateM[3].length === 2 ? '20' + dateM[3] : dateM[3];
      isoDate = `${yr}-${dateM[2].padStart(2, '0')}-${dateM[1].padStart(2, '0')}`;
    }
    return {
      code: codeM ? codeM[1].toUpperCase() : '',
      amount: amtM ? parseFloat(amtM[1].replace(/,/g, '')) : 0,
      transaction_cost: txM ? parseFloat(txM[1].replace(/,/g, '')) : 0,
      payee: payeeM ? payeeM[1].replace(/\s+/g, ' ').replace(/[.\s]+$/, '') : '',
      date: isoDate
    };
  },

  onExpenseMpesaInput: function (mode) {
    const pfx = mode === 'edit' ? 'edit-exp-' : 'exp-';
    const msgEl = document.getElementById(pfx + 'mpesa-msg');
    const parsedEl = document.getElementById('exp-mpesa-parsed');
    const parsed = this.parseMpesaOutgoing(msgEl?.value || '');
    if (!parsed) {
      if (parsedEl && mode !== 'edit') parsedEl.textContent = '';
      return;
    }
    const amtEl = document.getElementById(pfx + 'amount');
    const txEl = document.getElementById(pfx + 'tx-cost');
    const refEl = document.getElementById(mode === 'edit' ? 'edit-exp-ref' : 'exp-ref-no');
    const vendorEl = document.getElementById(pfx + 'vendor');
    const dateEl = document.getElementById(pfx + 'date');
    const methodEl = document.getElementById(mode === 'edit' ? 'edit-exp-method' : 'exp-payment-method');
    if (methodEl) methodEl.value = 'mpesa';
    if (amtEl && parsed.amount > 0) amtEl.value = parsed.amount;
    if (txEl) txEl.value = parsed.transaction_cost;
    if (refEl && parsed.code) refEl.value = parsed.code;
    if (vendorEl && parsed.payee && !vendorEl.value.trim()) vendorEl.value = parsed.payee;
    if (dateEl && parsed.date) dateEl.value = parsed.date;
    if (parsedEl && mode !== 'edit') {
      const parts = [];
      if (parsed.amount > 0) parts.push(`Used: KES ${parsed.amount.toLocaleString()}`);
      parts.push(`Fee: KES ${parsed.transaction_cost.toLocaleString()}`);
      if (parsed.code) parts.push(`Ref: ${parsed.code}`);
      parsedEl.textContent = parts.join(' · ');
    }
  },

  openEditExpenseModal: async function (expenseId) {
    if (!await this.ensureFinancialUnlocked()) return;
    const exp = (this._accountingExpensesCache || []).find(x => parseInt(x.id) === parseInt(expenseId));
    if (!exp) { this.notify('Expense record not found.', 'error'); return; }

    const typeSel = document.getElementById('edit-exp-type');
    if (typeSel) {
      typeSel.innerHTML = (this._accountingTypesCache || []).map(t =>
        `<option value="${t.id}" ${parseInt(t.id) === parseInt(exp.expense_type_id) ? 'selected' : ''}>${this.esc(t.name)}</option>`
      ).join('');
    }
    this.populateAccountingStaffSelects(this._accountingStaffList || []);
    document.getElementById('edit-exp-id').value = exp.id;
    document.getElementById('edit-exp-subtitle').textContent = `${exp.expense_ref} • ${exp.expense_type_name}`;
    document.getElementById('edit-exp-entry-kind').value = exp.entry_kind || 'expense';
    document.getElementById('edit-exp-paid-by-type').value = exp.paid_by_type || 'company';
    document.getElementById('edit-exp-staff-id').value = exp.paid_by_staff_id ? String(exp.paid_by_staff_id) : '';
    document.getElementById('edit-exp-staff-custom').value = (!exp.paid_by_staff_id && exp.paid_by_staff_name) ? exp.paid_by_staff_name : '';
    document.getElementById('edit-exp-is-capital').checked = (Number(exp.is_capital_share || 0) === 1);
    document.getElementById('edit-exp-mpesa-msg').value = exp.mpesa_message || '';
    document.getElementById('edit-exp-amount').value = parseFloat(exp.amount || 0);
    document.getElementById('edit-exp-tx-cost').value = parseFloat(exp.transaction_cost || 0);
    document.getElementById('edit-exp-date').value = exp.expense_date || '';
    document.getElementById('edit-exp-method').value = exp.payment_method || 'mpesa';
    document.getElementById('edit-exp-ref').value = exp.reference_no || '';
    document.getElementById('edit-exp-vendor').value = exp.vendor_payee || '';
    document.getElementById('edit-exp-desc').value = exp.description || '';
    document.getElementById('edit-exp-reason').value = '';
    document.getElementById('edit-expense-modal')?.classList.remove('hidden');
  },

  closeEditExpenseModal: function () {
    document.getElementById('edit-expense-modal')?.classList.add('hidden');
  },

  submitEditExpense: async function (e) {
    e.preventDefault();
    const btn = document.getElementById('btn-save-edit-exp');
    const orig = btn ? btn.textContent : 'Save & Log Expense';
    const staffIdVal = document.getElementById('edit-exp-staff-id')?.value || '';
    const staffCustomVal = document.getElementById('edit-exp-staff-custom')?.value?.trim() || '';
    const payload = {
      id: parseInt(document.getElementById('edit-exp-id').value || 0),
      expense_type_id: parseInt(document.getElementById('edit-exp-type').value || 0),
      entry_kind: document.getElementById('edit-exp-entry-kind')?.value || 'expense',
      paid_by_type: document.getElementById('edit-exp-paid-by-type')?.value || 'company',
      paid_by_staff_id: staffIdVal ? parseInt(staffIdVal) : null,
      paid_by_staff_name: staffCustomVal,
      is_capital_share: document.getElementById('edit-exp-is-capital')?.checked ? 1 : 0,
      mpesa_message: document.getElementById('edit-exp-mpesa-msg')?.value?.trim() || '',
      amount: parseFloat(document.getElementById('edit-exp-amount').value || 0),
      transaction_cost: parseFloat(document.getElementById('edit-exp-tx-cost')?.value || 0),
      expense_date: document.getElementById('edit-exp-date').value,
      payment_method: document.getElementById('edit-exp-method').value,
      reference_no: document.getElementById('edit-exp-ref').value.trim(),
      vendor_payee: document.getElementById('edit-exp-vendor').value.trim(),
      description: document.getElementById('edit-exp-desc').value.trim(),
      edit_reason: document.getElementById('edit-exp-reason').value.trim()
    };
    if (btn) { btn.disabled = true; btn.textContent = 'Saving...'; }
    try {
      const res = await fetch('api/accounting.php?action=update_expense', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.success) {
        this.notify(data.message || 'Expense updated and logged.', 'success');
        this.closeEditExpenseModal();
        this.loadAccountingData();
      } else {
        this.notify(data.error || 'Failed to update expense.', 'error');
      }
    } catch (err) {
      this.notify('Network error updating expense.', 'error');
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = orig; }
    }
  },

  submitExpenseForm: async function (e) {
    e.preventDefault();
    const btn = document.getElementById('btn-submit-expense');
    const origHtml = btn ? btn.innerHTML : '';
    if (btn) {
      btn.disabled = true;
      btn.textContent = 'Saving...';
    }

    try {
      const staffIdVal = document.getElementById('exp-paid-by-staff-id')?.value || '';
      const staffCustomVal = document.getElementById('exp-paid-by-staff-custom')?.value?.trim() || '';
      const entryKind = document.getElementById('exp-entry-kind')?.value || 'expense';
      const paidByType = document.getElementById('exp-paid-by-type')?.value || 'company';
      const isCapShare = document.getElementById('exp-is-capital-share')?.checked ? 1 : 0;

      const paymentMethod = document.getElementById('exp-payment-method')?.value || 'mpesa';
      const mpesaMsg = document.getElementById('exp-mpesa-msg')?.value?.trim() || '';
      if (paymentMethod === 'mpesa' && !mpesaMsg) {
        App.notify('Please paste the M-Pesa confirmation message so amount used and transaction charges are recorded.', 'warning');
        return;
      }

      const payload = {
        expense_type_id: document.getElementById('exp-type-id')?.value,
        entry_kind: entryKind,
        paid_by_type: paidByType,
        paid_by_staff_id: staffIdVal ? parseInt(staffIdVal) : null,
        paid_by_staff_name: staffCustomVal,
        is_capital_share: isCapShare,
        mpesa_message: mpesaMsg,
        amount: document.getElementById('exp-amount')?.value,
        transaction_cost: document.getElementById('exp-tx-cost')?.value || 0,
        expense_date: document.getElementById('exp-date')?.value,
        payment_method: paymentMethod,
        vendor_payee: document.getElementById('exp-vendor')?.value,
        reference_no: document.getElementById('exp-ref-no')?.value,
        description: document.getElementById('exp-description')?.value
      };

      const res = await fetch('api/accounting.php?action=create_expense', {
        method: 'POST',
        headers: this.getAuthHeaders({ 'Content-Type': 'application/json' }),
        body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.success) {
        App.notify(data.message || 'Entry recorded successfully.', 'success');
        document.getElementById('accounting-expense-form')?.reset();
        const dateInp = document.getElementById('exp-date');
        if (dateInp) dateInp.value = new Date().toISOString().split('T')[0];
        this.onExpenseKindOrFundingChange();
        await this.loadAccountingData();
        const canPnl = this.accountingData?.permissions?.can_view_pnl;
        if (canPnl && (isCapShare === 1 || entryKind === 'investment')) {
          this.switchAccountingSubTab('capital');
        } else {
          this.switchAccountingSubTab(canPnl ? 'pnl' : 'ledger');
        }
      } else {
        App.notify(data.error || 'Failed to save expense.');
      }
    } catch (err) {
      App.notify('Network error while recording expense.');
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = origHtml;
      }
    }
  },

  updateExpenseStatus: async function (id, status) {
    const label = status === 'approved' ? 'APPROVE' : 'REJECT';
    if (!await this.confirmDialog(`Confirm ${label} for this expense claim?`, { title: 'Update Expense Claim', confirmText: label, tone: status === 'approved' ? 'success' : 'danger' })) return;

    try {
      const res = await fetch('api/accounting.php?action=update_expense_status', {
        method: 'POST',
        headers: this.getAuthHeaders({ 'Content-Type': 'application/json' }),
        body: JSON.stringify({ id, status })
      });
      const data = await res.json();
      if (data.success) {
        await this.loadAccountingData();
      } else {
        App.notify(data.error || 'Unable to update expense status.');
      }
    } catch (e) {
      App.notify('Network error updating expense status.');
    }
  },

  deleteExpense: async function (id) {
    const exp = (this._accountingExpensesCache || []).find(x => parseInt(x.id) === parseInt(id));
    if (exp && exp.status === 'approved') {
      if (!await this.ensureFinancialUnlocked()) return;
    }
    if (!await this.confirmDialog('Permanently delete this expense record? This action cannot be undone.', { title: 'Delete Expense', confirmText: 'Delete', tone: 'danger' })) return;

    try {
      const res = await fetch('api/accounting.php?action=delete_expense', {
        method: 'POST',
        headers: this.getAuthHeaders({ 'Content-Type': 'application/json' }),
        body: JSON.stringify({ id })
      });
      const data = await res.json();
      if (data.success) {
        await this.loadAccountingData();
      } else {
        App.notify(data.error || 'Unable to delete expense.');
      }
    } catch (e) {
      App.notify('Network error deleting expense.');
    }
  },

  submitExpenseType: async function (e) {
    e.preventDefault();
    const btn = document.getElementById('btn-add-exp-type');
    if (btn) btn.disabled = true;

    try {
      const payload = {
        name: document.getElementById('new-exp-type-name')?.value,
        category_group: document.getElementById('new-exp-type-group')?.value,
        description: document.getElementById('new-exp-type-desc')?.value
      };

      const res = await fetch('api/accounting.php?action=create_expense_type', {
        method: 'POST',
        headers: this.getAuthHeaders({ 'Content-Type': 'application/json' }),
        body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.success) {
        App.notify(data.message || 'Expense type added.');
        document.getElementById('accounting-type-form')?.reset();
        await this.loadAccountingData();
      } else {
        App.notify(data.error || 'Failed to add expense type.');
      }
    } catch (err) {
      App.notify('Network error adding expense type.');
    } finally {
      if (btn) btn.disabled = false;
    }
  },

  toggleExpenseType: async function (id, isActive) {
    try {
      const res = await fetch('api/accounting.php?action=toggle_expense_type', {
        method: 'POST',
        headers: this.getAuthHeaders({ 'Content-Type': 'application/json' }),
        body: JSON.stringify({ id, is_active: isActive })
      });
      const data = await res.json();
      if (data.success) {
        await this.loadAccountingData();
      } else {
        App.notify(data.error || 'Failed to update expense type.');
      }
    } catch (e) {
      App.notify('Network error updating expense type.');
    }
  },

  filterPendingExpenses: function () {
    const sel = document.getElementById('acc-filter-status');
    if (sel) sel.value = 'pending';
    this.switchAccountingSubTab('ledger');
    this.loadAccountingData();
  },

  exportAccountingCsv: function () {
    const period = document.getElementById('acc-period-select')?.value || 'this_month';
    window.location.href = `api/accounting.php?action=export_csv&period=${encodeURIComponent(period)}`;
  },

  // -----------------------------------------------------------
  // EVENT LISTENERS INITIALIZATION
  // -----------------------------------------------------------
  setupEventListeners: function () {
    // Pin visit form
    const pinForm = document.getElementById('pin-location-form');
    if (pinForm) pinForm.addEventListener('submit', (e) => this.submitPinForm(e));

    // County & Sub-county change in Pin Visit Form
    const pinCounty = document.getElementById('pin-county');
    if (pinCounty) {
      pinCounty.addEventListener('change', (e) => {
        this.populateSubCounties(e.target.value);
      });
    }

    const pinSubCounty = document.getElementById('pin-sub-county');
    if (pinSubCounty) {
      pinSubCounty.addEventListener('change', (e) => {
        const c = document.getElementById('pin-county')?.value || '';
        this.populateWards(c, e.target.value);
      });
    }

    const pinWardSelect = document.getElementById('pin-ward-select');
    if (pinWardSelect) {
      pinWardSelect.addEventListener('change', (e) => {
        const pinWardInp = document.getElementById('pin-ward');
        if (pinWardInp && e.target.value && e.target.value !== 'custom') {
          pinWardInp.value = e.target.value;
        }
      });
    }

    // Live duplicate check triggers (instant input check with debounce + blur)
    const pinPhone = document.getElementById('pin-phone');
    const pinName = document.getElementById('pin-business-name');
    if (pinPhone) {
      pinPhone.addEventListener('input', () => this.debounceDuplicateCheck());
      pinPhone.addEventListener('blur', () => this.runDuplicateCheck());
    }
    if (pinName) {
      pinName.addEventListener('input', () => this.debounceDuplicateCheck());
      pinName.addEventListener('blur', () => this.runDuplicateCheck());
    }

    // Sales booking form
    const salesForm = document.getElementById('sales-booking-form');
    if (salesForm) salesForm.addEventListener('submit', (e) => this.submitSalesBooking(e));

    // M-Pesa message live authenticity preview & booked orders search
    const mpesaMsg = document.getElementById('sale-mpesa-message');
    if (mpesaMsg) {
      mpesaMsg.addEventListener('input', () => {
        clearTimeout(this._mpesaTimer);
        this._mpesaTimer = setTimeout(() => this.previewMpesaMessage(), 500);
      });
    }
    const regPayMsg = document.getElementById('reg-pay-message');
    if (regPayMsg) {
      regPayMsg.addEventListener('input', () => {
        clearTimeout(this._regPayTimer);
        this._regPayTimer = setTimeout(() => this.previewRegisterPaymentMpesa(), 500);
      });
    }
    const bookedSearch = document.getElementById('booked-orders-search');
    if (bookedSearch) {
      bookedSearch.addEventListener('input', () => {
        clearTimeout(this._bookedSearchTimer);
        this._bookedSearchTimer = setTimeout(() => this.loadBookedOrders(), 300);
      });
    }
    const refDirSearch = document.getElementById('referrers-dir-search');
    if (refDirSearch) {
      refDirSearch.addEventListener('input', () => {
        clearTimeout(this._refDirTimer);
        this._refDirTimer = setTimeout(() => this.loadReferralsPortal(), 300);
      });
    }
    const refMpesaInp = document.getElementById('sale-referrer-mpesa');
    if (refMpesaInp) {
      refMpesaInp.addEventListener('input', () => this.updateBookingCommissionPreview());
    }
    const salePaidInp = document.getElementById('sale-paid-amount');
    if (salePaidInp) {
      salePaidInp.addEventListener('input', () => { salePaidInp.dataset.manual = '1'; });
    }
    const commSearch = document.getElementById('commission-search-input');
    if (commSearch) {
      commSearch.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); this.searchCommission(); } });
    }

    // Discounts listener
    const discountInp = document.getElementById('sale-discount');
    if (discountInp) discountInp.addEventListener('input', () => this.calculateSalesTotal());

    // Map filters (Category, County, Sub-County, Area/Ward, and Search)
    const filterCat = document.getElementById('map-filter-category');
    const filterCounty = document.getElementById('map-filter-county');
    const filterSubCounty = document.getElementById('map-filter-subcounty');
    const filterArea = document.getElementById('map-filter-area');
    const filterSearch = document.getElementById('map-filter-search');

    if (filterCat) filterCat.addEventListener('change', () => this.loadLocations());
    if (filterCounty) {
      filterCounty.addEventListener('change', (e) => {
        this.populateMapFilterSubCounties(e.target.value);
        this.loadLocations();
      });
    }
    if (filterSubCounty) {
      filterSubCounty.addEventListener('change', (e) => {
        const curCounty = filterCounty ? filterCounty.value : '';
        this.populateMapFilterAreas(curCounty, e.target.value);
        this.loadLocations();
      });
    }
    if (filterArea) {
      filterArea.addEventListener('change', () => this.loadLocations());
    }
    if (filterSearch) {
      filterSearch.addEventListener('input', () => {
        clearTimeout(this._mapSearchTimer);
        this._mapSearchTimer = setTimeout(() => this.loadLocations(), 300);
      });
    }

    // Print Receipt button
    const printBtn = document.getElementById('btn-print-receipt');
    if (printBtn) printBtn.addEventListener('click', () => this.printReceipt());

    // Locate Me Button (explicit recenter)
    const locateBtn = document.getElementById('btn-locate-me');
    if (locateBtn) locateBtn.addEventListener('click', () => this.requestLiveLocation(true));

    // Image preview for photo uploads
    const photoInput = document.getElementById('pin-photo');
    if (photoInput) {
      photoInput.addEventListener('change', (e) => {
        const file = e.target.files[0];
        const preview = document.getElementById('photo-preview-img');
        if (file && preview) {
          const reader = new FileReader();
          reader.onload = (evt) => {
            preview.src = evt.target.result;
            preview.classList.remove('hidden');
          };
          reader.readAsDataURL(file);
        }
      });
    }
    // Jobs Search input
    const jobsSearch = document.getElementById('jobs-search-input');
    if (jobsSearch) {
      jobsSearch.addEventListener('input', () => {
        clearTimeout(this._jobSearchTimer);
        this._jobSearchTimer = setTimeout(() => this.loadJobsQueue(), 300);
      });
    }
  }
};

// Auto boot on DOM loaded
document.addEventListener('DOMContentLoaded', () => {
  App.init();
});
