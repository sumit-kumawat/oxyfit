/**
 * OxyFit - Education & Institution SaaS Management Controller
 * Complete Multi-Tenant, Multi-Branch, RBAC, Financial Ledger, Comms & Audit Engine
 */

let appState = {
  activeTab: 'dashboard',
  activeAdminSec: 'users',
  activeMemberSec: 'profile',
  activeLogsTab: 'overview',
  activeStudentDetailTab: 'profile',
  currentDetailStudentId: null,
  currentUser: null,
  userRole: 'viewer',
  activeBranchId: 'all',
  activeInstitutionId: 'inst_default',
  directoryPage: 1,
  directoryPageSize: 25,
  terminology: {
    member: 'Member',
    member_plural: 'Members',
    member_student: 'Member (Student)',
    staff: 'Staff',
    staff_plural: 'Staff',
    instructor: 'Trainer',
    branch: 'Branch',
    branch_plural: 'Branches',
    class: 'Session',
    class_plural: 'Sessions',
    batch: 'Batch',
    level: 'Level',
    admission: 'Admission',
    exam: 'Assessment',
    exam_enabled: false,
    mat_hours: false
  },
  businessCategory: 'martial_arts',
  enabledModules: [],
  currency: 'INR',
  enquiries: [],
  enquiryPipeline: null,
  config: {
    appTitle: 'OxyFit',
    appSubtitle: '',
    appVersion: '',
    logoUrl: 'assets/oxyfit-icon.png',
    faviconUrl: 'assets/oxyfit-icon.png',
    regFee: 0,
    monthlyFee: 0,
    quarterlyFee: 0,
    halfYearlyFee: 0,
    uniformFee: 0,
    receiptHeader: '',
    receiptFooter: '',
    whatsappSignature: '',
    primaryColor: '#d90429',
    contactPhone: '',
    contactEmail: '',
    beltExamEnabled: 'false',
    beltExamLimit: '0',
    beltExamExpiry: ''
  },
  institutions: [],
  branches: [],
  allBranches: [],
  globalOverview: null,
  schedules: [],
  idFormats: null,
  users: [],
  students: [],
  financials: [],
  financialLedger: [],
  expenses: [],
  vendors: [],
  staffSalaries: [],
  attendance: [],
  staffAttendance: [],
  pendingAdmissions: [],
  beltExams: [],
  applicationForms: [],
  customApplications: [],
  activityLogs: [],
  auditLogs: [],
  emailLogs: [],
  whatsappLogs: [],
  rbacGlobal: {},
  rbacEffective: {},
  messageTemplates: [],
  notifications: [],
  automationWorkflows: [],
  workflowLogs: [],
  versionHistory: [],
  supportTickets: [],
  paymentGatewayLinks: null,
  gatewayOrder: null,
  paymentReturnHandled: false,
  memberUpiOrder: null,
  memberUpiStatusTimer: null,
  memberUpiStatusBusy: false,
  memberDues: null,
  memberAmountTouched: false,
  memberPaymentGateway: {},
  memberBankDetails: {},
  paymentOrders: [],
  isAuthenticated: false
};

/** Resolve institution default branch from live branch list (Ecosystem-aware). */
function oxyfitDefaultBranchId() {
  const list = Array.isArray(appState.branches) ? appState.branches : [];
  const preferred = list.find(b => Number(b.isDefault) === 1)
    || list.find(b => String(b.code || b.id || '').toUpperCase() === 'HQ')
    || list[0];
  if (preferred) {
    const code = String(preferred.code || preferred.id || '').trim();
    if (code) return code;
  }
  const fromUser = appState.currentUser?.branchId || appState.config?.defaultBranchId || appState.activeBranchId;
  const raw = String(fromUser || '').trim();
  if (raw && raw.toLowerCase() !== 'all') return raw;
  return 'HQ';
}
function oxyfitBranchOrDefault(branchId) {
  const raw = String(branchId || '').trim();
  if (!raw || raw.toLowerCase() === 'all' || raw === '*') return oxyfitDefaultBranchId();
  return raw;
}

const DEFAULT_AVATAR = 'assets/user.jpg';
const DEFAULT_INSTITUTE_LOGO = 'assets/oxyfit-icon.png';
const DEFAULT_LOGO = 'assets/oxyfit-icon.png';
const syncChannel = 'BroadcastChannel' in window ? new BroadcastChannel('oxyfit_manager_sync') : null;
let cameraStream = null;
let animFrameId = null;
let currentPhotoBase64 = '';
let searchDebounceTimer = null;
let currentLogFilter = 'all';
let allAdminEmailLogs = [];
let currentSelectedAdmissionId = null;
let currentPendingAdmissionsList = [];
let pendingCsvImportRecords = [];
window.currentStaffProfileId = null;

function escHtml(val) {
  if (val === null || val === undefined) return '';
  return String(val)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

// Install folder ("/" or e.g. "/oxyfit/"), taken from where app.js was served so
// sub-folder installs keep working without configuration.
const OXY_BASE = (() => {
  try {
    const src = document.currentScript && document.currentScript.src;
    if (src && /^https?:/i.test(src)) return new URL('.', src).pathname;
  } catch (_) { /* fall through */ }
  return '/';
})();

/** App-relative path ("admission", "/verify?id=1") -> path under the install folder. */
function appPath(path = '') {
  return OXY_BASE + String(path).replace(/^\/+/, '');
}

function appUrl(path = '') {
  return window.location.origin + appPath(path);
}

function getApiUrl(endpoint) {
  if (!endpoint) return '';
  if (typeof window !== 'undefined' && window.location && window.location.protocol === 'file:') {
    return 'http://127.0.0.1:8000' + endpoint;
  }
  return endpoint.startsWith('/') ? appPath(endpoint) : endpoint;
}

function getCsrfToken() {
  const m = (typeof document !== 'undefined' && document.cookie ? document.cookie : '').split('; ').find(c => c.startsWith('oxyfit_csrf='));
  return m ? decodeURIComponent(m.split('=').slice(1).join('=')) : '';
}

function withCsrfHeaders(extra = {}) {
  const h = { ...extra };
  const t = getCsrfToken();
  if (t) h['X-CSRF-Token'] = t;
  return h;
}

function getAuthHeaders(extra = {}) {
  const token = localStorage.getItem('oxyfit_token') || sessionStorage.getItem('oxyfit_token') || '';
  const headers = withCsrfHeaders(extra);
  if (token) headers['Authorization'] = `Bearer ${token}`;
  if (appState.activeBranchId) headers['X-Branch-Id'] = appState.activeBranchId;
  if (appState.activeInstitutionId) headers['X-Institution-Id'] = appState.activeInstitutionId;
  return headers;
}

// ==========================================
// SERVER-SIDE SESSION ENFORCEMENT HELPERS
// ==========================================
// The dashboard markup (#app-wrapper) is rendered by index.php ONLY for a live
// server-side session. When it is absent the page is the login-only shell and no
// authenticated view/API may be initialized.
function hasServerDashboardShell() {
  return !!document.getElementById('app-wrapper');
}

function isServerAuthenticatedShell() {
  return window.OXYFIT_SERVER_AUTHENTICATED === true;
}

function clearStoredCredentials() {
  try {
    localStorage.removeItem('oxyfit_token');
    localStorage.removeItem('oxyfit_user');
    sessionStorage.removeItem('oxyfit_token');
    sessionStorage.removeItem('oxyfit_user');
  } catch (e) {}
}

// Drop any token/user left in browser storage from a previous session without touching the DOM.
function revokeStaleClientSession() {
  let token = '';
  try {
    token = localStorage.getItem('oxyfit_token') || sessionStorage.getItem('oxyfit_token') || '';
  } catch (e) {}
  if (token) {
    // Best-effort server-side revocation so the orphaned token cannot be replayed.
    try {
      fetch(getApiUrl('/api/logout'), {
        method: 'POST',
        headers: withCsrfHeaders({ 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` }),
        credentials: 'same-origin',
        keepalive: true
      }).catch(() => {});
    } catch (e) {}
  }
  clearStoredCredentials();
  appState.currentUser = null;
  appState.isAuthenticated = false;
}

let _sessionExpiryRedirecting = false;

// Full document navigation back to the server: the server decides whether the
// authenticated dashboard or the login-only shell is emitted. No client-side
// show/hide of protected markup is used to "log out".
function redirectToServerLogin(reason = '') {
  if (_sessionExpiryRedirecting) return;
  _sessionExpiryRedirecting = true;
  try {
    clearStoredCredentials();
    if (reason) sessionStorage.setItem('oxyfit_last_logout_reason', reason);
    else sessionStorage.removeItem('oxyfit_last_logout_reason');
    sessionStorage.setItem('oxyfit_reauth_guard', '1');
  } catch (e) {}
  window.location.replace(appPath());
}

function authReasonFromServer(reason) {
  const r = String(reason || '').toLowerCase();
  if (r === 'inactivity' || r === 'expired' || r === 'invalid' || r === 'forced_signout') return r;
  return 'expired';
}

function handleSessionExpired(reason = 'expired') {
  redirectToServerLogin(authReasonFromServer(reason));
}

function applyAuthNoticeToLoginShell(rawReason) {
  const reason = String(rawReason || '').toLowerCase();
  // A deliberate user sign-out never shows an expiry/warning banner.
  const noticeReasons = ['inactivity', 'expired', 'invalid', 'forced_signout'];
  if (!noticeReasons.includes(reason)) return;
  const alertEl = document.getElementById('inactivity-logout-alert');
  if (!alertEl) return;
  const messages = {
    inactivity: 'Your session expired due to inactivity. Please sign in again.',
    expired: 'Your session expired. Please sign in again.',
    invalid: 'Your session is no longer valid. Please sign in again.',
    forced_signout: 'You have been signed out by an administrator. Please sign in again.'
  };
  const iconMap = {
    inactivity: 'timer_off',
    expired: 'schedule',
    invalid: 'lock_reset',
    forced_signout: 'logout'
  };
  const icon = alertEl.querySelector('.material-symbols-outlined');
  if (icon) icon.textContent = iconMap[reason] || 'info';
  const textSpan = alertEl.querySelector('[data-auth-notice-text]') || alertEl.querySelector('span:last-child');
  if (textSpan) textSpan.textContent = messages[reason];
  alertEl.classList.remove('hidden');
}

function isLoginRememberPreferred() {
  try {
    const el = document.getElementById('login-remember');
    if (el) return !!el.checked;
    return localStorage.getItem('oxyfit_remember') === '1';
  } catch (e) {
    return true;
  }
}

function storeSessionTokenForReload(user, token) {
  try {
    const remember = isLoginRememberPreferred();
    try { localStorage.setItem('oxyfit_remember', remember ? '1' : '0'); } catch (e) {}
    if (token) {
      sessionStorage.setItem('oxyfit_token', token);
      if (remember) localStorage.setItem('oxyfit_token', token);
      else localStorage.removeItem('oxyfit_token');
    }
    if (user) {
      sessionStorage.setItem('oxyfit_user', JSON.stringify(user));
      if (remember) localStorage.setItem('oxyfit_user', JSON.stringify(user));
      else localStorage.removeItem('oxyfit_user');
    }
    sessionStorage.removeItem('oxyfit_reauth_guard');
  } catch (e) {}
}

// Called after a successful credential exchange. On the login-only page the dashboard
// markup does not exist client-side, so navigate to let the server render it for the
// freshly established session. Returns true when the in-page app shell was entered.
function finishLoginAndEnterApp(user, token, pushHistory) {
  if (!hasServerDashboardShell()) {
    storeSessionTokenForReload(user, token);
    try { sessionStorage.removeItem('oxyfit_last_logout_reason'); } catch (e) {}
    window.location.replace(appPath() + (window.location.hash && window.location.hash !== '#login' ? window.location.hash : ''));
    return false;
  }
  applyAuthenticatedSession(user, token, pushHistory);
  return true;
}

async function apiFetch(url, options = {}) {
  const opts = { ...options };
  opts.headers = getAuthHeaders(options.headers || {});
  opts.credentials = opts.credentials || 'same-origin';
  opts.cache = opts.cache || 'no-store';
  const res = await fetch(getApiUrl(url), opts);
  if (res.status === 401 && !url.includes('/login') && !url.includes('/logout') && !url.includes('/verify-session')) {
    if (hasServerDashboardShell() || appState.isAuthenticated) {
      // Expired/invalid session: force a server-side re-auth with no interactive dialog.
      let reason = 'expired';
      try {
        const d = await res.clone().json();
        reason = authReasonFromServer(d && d.reason);
      } catch (e) {}
      handleSessionExpired(reason);
    }
  }
  return res;
}

async function fetchWithRetry(url, options = {}, retries = 2, delay = 400) {
  const timeoutMs = options.timeout || 15000;
  const controller = new AbortController();
  const timeoutId = setTimeout(() => controller.abort(), timeoutMs);
  const fetchOpts = { ...options, headers: getAuthHeaders(options.headers || {}), signal: controller.signal };
  delete fetchOpts.timeout;
  const method = String(options.method || 'GET').toUpperCase();
  // Non-idempotent requests (payments, enquiries, approvals) must never be replayed automatically.
  const isIdempotent = method === 'GET' || method === 'HEAD';

  try {
    const response = await fetch(getApiUrl(url), { ...fetchOpts, credentials: fetchOpts.credentials || 'same-origin', cache: 'no-store' });
    clearTimeout(timeoutId);
    if (response.status === 401 && !url.includes('/login') && !url.includes('/verify-session')) {
      if (hasServerDashboardShell() || appState.isAuthenticated) {
        let reason = 'expired';
        try {
          const d = await response.clone().json();
          reason = authReasonFromServer(d && d.reason);
        } catch (e) {}
        handleSessionExpired(reason);
      }
      return { data: null, error: 'Session expired. Redirecting to sign in…', status: 401 };
    }
    const data = await response.json().catch(() => null);
    if (!response.ok) {
      const httpErr = new Error((data && data.error) || `HTTP ${response.status}`);
      httpErr.httpStatus = response.status;
      httpErr.body = data;
      throw httpErr;
    }
    return { data, error: null, status: response.status };
  } catch (err) {
    clearTimeout(timeoutId);
    if (_sessionExpiryRedirecting) return { data: null, error: 'Session expired.' };
    const retryable = isIdempotent && err.name !== 'AbortError' && (!err.httpStatus || err.httpStatus >= 500);
    if (!retryable) {
      return { data: null, error: err.message || 'Request failed', status: err.httpStatus || 0, errorData: err.body || null };
    }
    if (retries > 0) {
      await new Promise(res => setTimeout(res, delay));
      return fetchWithRetry(url, options, retries - 1, delay * 2);
    }
    return { data: null, error: err.message || 'Request failed' };
  }
}

function setLoadingState(isLoading) {
  document.documentElement.classList.toggle('oxy-busy', !!isLoading);
}

function showDashboardError(msg) {
  const banner = document.getElementById('dashboard-error-banner');
  const txt = document.getElementById('dashboard-error-text');
  if (banner && txt) {
    txt.textContent = msg;
    banner.classList.remove('hidden');
  }
}

function hideDashboardError() {
  document.getElementById('dashboard-error-banner')?.classList.add('hidden');
}

window.retryLoadAllData = async function () {
  hideDashboardError();
  await loadDatabase();
  await renderAllViews();
};

window.toggleMobileSidebar = function (open) {
  // On small mobile devices the desktop sidebar is completely hidden by CSS and
  // navigation happens through the bottom app bar + "More" sheet instead.
  if (window.matchMedia('(max-width: 767px)').matches) return;
  const sidebar = document.getElementById('desktop-sidebar');
  const backdrop = document.getElementById('mobile-sidebar-backdrop');
  if (!sidebar || !backdrop) return;
  if (open) {
    sidebar.classList.remove('-translate-x-full');
    backdrop.classList.remove('hidden');
  } else {
    sidebar.classList.add('-translate-x-full');
    backdrop.classList.add('hidden');
  }
};

// ==========================================
// RESPONSIVE NAVIGATION (MOBILE / TABLET / DESKTOP)
// ==========================================
const SIDEBAR_COLLAPSE_KEY = 'oxyfit_sidebar_collapsed';

function applySidebarCollapsed(collapsed) {
  const sidebar = document.getElementById('desktop-sidebar');
  if (!sidebar) return;
  sidebar.classList.toggle('sidebar-collapsed', !!collapsed);
  const icon = document.getElementById('sidebar-collapse-icon');
  if (icon) icon.textContent = collapsed ? 'chevron_right' : 'chevron_left';
  const btn = document.getElementById('sidebar-collapse-toggle');
  if (btn) {
    btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    btn.title = collapsed ? 'Expand sidebar' : 'Collapse sidebar';
    btn.setAttribute('aria-label', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
  }
  sidebar.querySelectorAll('.sidebar-nav-item').forEach(link => {
    const label = link.querySelector('span.truncate')?.textContent?.trim();
    if (label) link.title = collapsed ? label : '';
  });
}

window.toggleSidebarCollapse = function (force) {
  const sidebar = document.getElementById('desktop-sidebar');
  if (!sidebar) return;
  const next = typeof force === 'boolean' ? force : !sidebar.classList.contains('sidebar-collapsed');
  applySidebarCollapsed(next);
  try { localStorage.setItem(SIDEBAR_COLLAPSE_KEY, next ? '1' : '0'); } catch (e) {}
};

function syncSidebarCollapseForViewport() {
  if (typeof hasServerDashboardShell === 'function' && !hasServerDashboardShell()) return;
  const isDesktop = window.matchMedia('(min-width: 1024px)').matches;
  if (isDesktop) {
    // Desktop & large screens: sidebar always visible and open by default.
    applySidebarCollapsed(false);
    return;
  }
  let stored = false;
  try { stored = localStorage.getItem(SIDEBAR_COLLAPSE_KEY) === '1'; } catch (e) {}
  applySidebarCollapsed(stored);
}

function refreshMobileMoreSheet() {
  const list = document.getElementById('mobile-more-list');
  if (!list) return;
  const title = document.getElementById('mobile-more-title');
  const subtitle = document.getElementById('mobile-more-subtitle');
  const groups = [
    { id: 'operational-sidebar-nav', title: 'Operations Menu' },
    { id: 'member-sidebar-nav', title: 'Member Portal' },
    { id: 'administrative-sidebar-section', title: 'Administration' }
  ];
  let activeGroup = null;
  for (const g of groups) {
    const el = document.getElementById(g.id);
    if (!el || el.classList.contains('hidden')) continue;
    if (window.getComputedStyle(el).display === 'none') continue;
    activeGroup = g;
    break;
  }
  list.innerHTML = '';
  if (!activeGroup) return;
  if (title) title.textContent = activeGroup.title;
  if (subtitle) subtitle.textContent = 'All menu items for your role';

  const rootUser = isSuperAdminRole(appState.userRole);
  const seen = new Set();
  const source = document.getElementById(activeGroup.id);
  source.querySelectorAll('a[data-tab]').forEach(link => {
    if (link.classList.contains('hidden')) return;
    if (link.closest('#bottom-manager-users-box.hidden')) return;
    if (link.classList.contains('root-only-nav') && !rootUser) return;
    if (link.style.display === 'none') return;
    const tab = link.getAttribute('data-tab');
    const adminSec = link.getAttribute('data-admin-sec');
    const memberSec = link.getAttribute('data-member-sec');
    if (!tab) return;
    if (!isTabAllowedForRole(tab, appState.userRole, adminSec)) return;
    const key = `${tab}|${adminSec || ''}|${memberSec || ''}`;
    if (seen.has(key)) return;
    seen.add(key);
    const clone = link.cloneNode(true);
    clone.removeAttribute('id');
    clone.querySelectorAll('[id]').forEach(n => n.removeAttribute('id'));
    clone.classList.add('mobile-more-item');
    list.appendChild(clone);
  });

  // Report a Bug stays available to every non-root role (hidden for root).
  const bugBtn = document.getElementById('sidebar-report-bug-btn');
  if (bugBtn && !bugBtn.classList.contains('hidden') && rootUser === false) {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'mobile-more-danger';
    btn.innerHTML = '<span class="material-symbols-outlined text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0">bug_report</span><span>Report a Bug</span>';
    btn.addEventListener('click', () => {
      window.toggleMobileMoreSheet(false);
      if (typeof window.openBugReportWizard === 'function') window.openBugReportWizard();
    });
    list.appendChild(btn);
  }
}

window.toggleMobileMoreSheet = function (open) {
  const sheet = document.getElementById('mobile-more-sheet');
  const backdrop = document.getElementById('mobile-more-backdrop');
  const btn = document.getElementById('mobile-more-btn');
  if (!sheet || !backdrop) return;
  const shouldOpen = typeof open === 'boolean' ? open : !sheet.classList.contains('is-open');
  if (shouldOpen) {
    refreshMobileMoreSheet();
    backdrop.classList.remove('hidden');
    sheet.classList.add('is-open');
    sheet.setAttribute('aria-hidden', 'false');
    document.body.classList.add('mobile-sheet-open');
    if (btn) btn.setAttribute('aria-expanded', 'true');
  } else {
    backdrop.classList.add('hidden');
    sheet.classList.remove('is-open');
    sheet.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('mobile-sheet-open');
    if (btn) btn.setAttribute('aria-expanded', 'false');
  }
};

function setupResponsiveNavigation() {
  syncSidebarCollapseForViewport();
  let resizeTimer = null;
  window.addEventListener('resize', () => {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(() => {
      syncSidebarCollapseForViewport();
      if (window.matchMedia('(min-width: 768px)').matches) {
        window.toggleMobileMoreSheet(false);
      }
    }, 120);
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') window.toggleMobileMoreSheet(false);
  });
}

// ==========================================
// INITIALIZATION
// ==========================================
const LOGIN_SAFE_INITIALIZERS = [
  setupAuthHandlers,
  setupPasswordResetHandlers,
  setupGoogleAuthHandlers,
  setupLightboxSystem,
  setupGlobalPopupDismissal,
  setupLogoRefreshHandler
];

function runInitializerSafe(fn) {
  try {
    if (typeof fn === 'function') fn();
  } catch (err) {
    console.warn(`[Init Warning] ${fn.name || 'init'}:`, err);
  }
}

async function initApp() {
  const hasShell = hasServerDashboardShell();

  // ---------------------------------------------------------------
  // LOGIN-ONLY SHELL (server did not emit the dashboard markup)
  // ---------------------------------------------------------------
  if (!hasShell) {
    // Wipe/revoke any stale client-side credentials from a previous session before
    // attaching handlers (e.g. the Google code exchange checks for stored tokens).
    revokeStaleClientSession();

    LOGIN_SAFE_INITIALIZERS.forEach(runInitializerSafe);
    syncLoginBeltExamLinkVisibility();

    // Surface the reason if the server bounced us here after expiry/inactivity.
    // A normal user-initiated sign-out ('logout') deliberately shows no banner.
    try {
      const storedReason = sessionStorage.getItem('oxyfit_last_logout_reason') || '';
      if (storedReason) sessionStorage.removeItem('oxyfit_last_logout_reason');
      const serverNotice = (document.body && document.body.dataset && document.body.dataset.authNotice) || '';
      const reason = storedReason || serverNotice;
      applyAuthNoticeToLoginShell(reason);
      sessionStorage.removeItem('oxyfit_reauth_guard');
    } catch (e) {}

    // Self-service reset link landing: /?reset_token=... opens the reset form on the login card.
    try {
      const bootParams = new URLSearchParams(window.location.search || '');
      const resetToken = bootParams.get('reset_token');
      if (resetToken) {
        const clean = new URLSearchParams(window.location.search);
        clean.delete('reset_token');
        const cleanUrl = window.location.pathname + (clean.toString() ? '?' + clean : '');
        window.history.replaceState(null, '', cleanUrl);
        showLoginScreen();
        window.openResetTokenPanel(resetToken);
      }
    } catch (e) {
      console.warn('[Reset Token Boot]', e);
    }
    return;
  }

  // ---------------------------------------------------------------
  // AUTHENTICATED SERVER-RENDERED SHELL
  // ---------------------------------------------------------------
  const initializers = [
    setupBrowserHistoryNavigation,
    setupSyncChannel,
    setupNavigation,
    setupAuthHandlers,
    setupPasswordResetHandlers,
    setupSecurityPolicyHandlers,
    setupGoogleAuthHandlers,
    setupAdminProfileDropdown,
    setupResetPasswordModal,
    setupUserProfileModal,
    setupStudentDetailsModal,
    setupActivityLogsModal,
    setupLightboxSystem,
    setupGlobalPopupDismissal,
    setupGlobalSearchDropdown,
    setupLogoRefreshHandler,
    setupKioskScanner,
    setupPhotoUploader,
    setupBrandingUploaders,
    setupFormsAndCalculators,
    setupAdminSettingsForms,
    setupPaymentStudentSearch,
    setupInactivityWatchdog,
    setupAdmissionsHandlers,
    setupCsvImportExportHandlers,
    setupDirectorySearchAndFilters,
    setupAttendanceTrackerEvents,
    setupSendEmailModalEvents,
    setupGlobalNotificationsCenterHandlers,
    setupHolidayNoticeFormHandler,
    setupStaffInvoiceFormHandler,
    setupBeltExamAndCustomFormsHandlers,
    setupWhatsAppConfigHandler,
    setupTemplatesNotificationsWorkflowsHandlers,
    setupSupportAndMemberPortalHandlers,
    setupResponsiveNavigation
  ];

  initializers.forEach(runInitializerSafe);
  syncLoginBeltExamLinkVisibility();
  setupSessionLifecycleGuards();

  try {
    const authed = await checkAuth();

    // Strip any reset-link token on an authenticated shell (reset flow is for the login view).
    try {
      const bootParams = new URLSearchParams(window.location.search || '');
      if (bootParams.has('reset_token')) {
        bootParams.delete('reset_token');
        window.history.replaceState(null, '', window.location.pathname + (bootParams.toString() ? '?' + bootParams : ''));
      }
    } catch (e) {}

    if (authed && appState.isAuthenticated) {
      await loadDatabase();
      await renderAllViews();
      if (canUserAccessModule('applications') && !isSuperAdminRole(appState.userRole)) {
        loadPendingAdmissions().catch(() => {});
      }
      try { await restoreMemberProfileFromLocation(); } catch (e) { console.warn('[Profile Deep Link]', e); }
    }
  } catch (err) {
    console.error('[Init Auth Error]', err);
  }
}

// Re-check the server session when the tab regains focus, and defeat the browser
// back/forward cache restoring a previously rendered authenticated document.
function setupSessionLifecycleGuards() {
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) window.location.reload();
  });
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState !== 'visible') return;
    if (!hasServerDashboardShell() || !appState.isAuthenticated || _sessionExpiryRedirecting) return;
    verifyActiveSession();
  });
}

let _sessionRevalidateInFlight = false;
async function verifyActiveSession() {
  if (_sessionRevalidateInFlight || _sessionExpiryRedirecting) return;
  _sessionRevalidateInFlight = true;
  try {
    const token = localStorage.getItem('oxyfit_token') || sessionStorage.getItem('oxyfit_token') || '';
    const headers = withCsrfHeaders({ 'Content-Type': 'application/json' });
    if (token) headers['Authorization'] = `Bearer ${token}`;
    const res = await fetch(getApiUrl('/api/verify-session'), {
      method: 'POST',
      headers,
      credentials: 'same-origin',
      cache: 'no-store',
      body: JSON.stringify(token ? { token } : {})
    });
    if (res.status === 401) handleSessionExpired();
  } catch (e) {
    // Network hiccup: keep the current view; normal API calls will surface real 401s.
  } finally {
    _sessionRevalidateInFlight = false;
  }
}

/** Copies each table's header text onto its cells so phones can show rows as labelled cards. */
function labelResponsiveTables(root = document) {
  root.querySelectorAll('table').forEach(table => {
    const heads = [...table.querySelectorAll('thead tr:last-child th')].map(th => th.textContent.replace(/\s+/g, ' ').trim());
    if (!heads.length) return;
    table.querySelectorAll('tbody tr').forEach(tr => {
      let col = 0;
      [...tr.children].forEach(td => {
        const label = heads[col] || '';
        if (td.dataset.label !== label) td.dataset.label = label;
        col += Math.max(1, td.colSpan || 1);
      });
    });
  });
}
let _tableLabelQueued = false;
function queueResponsiveTableLabels() {
  if (_tableLabelQueued) return;
  _tableLabelQueued = true;
  requestAnimationFrame(() => { _tableLabelQueued = false; labelResponsiveTables(); });
}
new MutationObserver(queueResponsiveTableLabels).observe(document.documentElement, { childList: true, subtree: true });

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initApp);
} else {
  initApp();
}

// ==========================================
// ROLE & GRANULAR RBAC HELPERS
// ==========================================
const OXYFIT_ROLES = ['root', 'admin', 'global_manager', 'branch_manager', 'receptionist', 'instructor', 'viewer', 'member'];
const OXYFIT_ASSIGNABLE_ROLES = ['admin', 'global_manager', 'branch_manager', 'receptionist', 'instructor', 'viewer', 'member'];
const OXYFIT_ROLE_LABELS = {
  root: 'OWNER',
  admin: 'ADMIN',
  global_manager: 'GLOBAL MANAGER',
  branch_manager: 'BRANCH MANAGER',
  receptionist: 'RECEPTIONIST',
  instructor: 'INSTRUCTOR',
  viewer: 'VIEWER',
  member: 'MEMBER'
};

function normalizeRoleKey(role) {
  const r = String(role || '').trim().toLowerCase();
  switch (r) {
    case 'super_admin': case 'root_user': return 'root';
    case 'tenant_admin': return 'admin';
    case 'manager': return 'global_manager';
    case 'staff': case 'instructur': case 'trainer': return 'instructor';
    case 'branch_admin': return 'branch_manager';
    case 'student': case 'candidate': return 'member';
    default: return r;
  }
}

function roleDisplayLabel(role) {
  const r = normalizeRoleKey(role);
  return OXYFIT_ROLE_LABELS[r] || r.toUpperCase() || 'VIEWER';
}

function isProtectedPrivilegedAccountJs(username, role) {
  const un = String(username || '').trim().toLowerCase();
  const r = normalizeRoleKey(role);
  return un === 'root' || un === 'admin' || r === 'root' || r === 'admin';
}

function isAssignableRoleKey(role) {
  return OXYFIT_ASSIGNABLE_ROLES.includes(normalizeRoleKey(role));
}

function isSuperAdminRole(role) {
  const r = normalizeRoleKey(role);
  if (r === 'root') return true;
  if (!role && appState.currentUser) {
    return Boolean(appState.currentUser.isRootUser) || String(appState.currentUser.username || '').toLowerCase() === 'root';
  }
  return false;
}

function isTenantAdminRole(role) {
  return normalizeRoleKey(role) === 'admin';
}

async function syncLoginBeltExamLinkVisibility() {
  try {
    const res = await fetch(getApiUrl('/api/public/form-config'));
    if (!res.ok) return;
    const data = await res.json();
    const beltEnabled = Boolean(data.beltExamEnabled);
    const admissionEnabled = data.newAdmissionEnabled !== undefined ? Boolean(data.newAdmissionEnabled) : true;
    const beltEl = document.getElementById('login-belt-exam-link');
    const admissionEl = document.getElementById('login-new-admission-link');
    const sepEl = document.getElementById('login-belt-exam-sep');
    const wrapEl = document.getElementById('login-public-links');
    beltEl?.classList.toggle('hidden', !beltEnabled);
    admissionEl?.classList.toggle('hidden', !admissionEnabled);
    // Separator only when both portal links are visible.
    sepEl?.classList.toggle('hidden', !(beltEnabled && admissionEnabled));
    wrapEl?.classList.toggle('hidden', !(beltEnabled || admissionEnabled));
  } catch (e) {}
}

// Keeps the Full Logo / Icon Only pair mutually exclusive and exclusive with each other (one must stay on).
window.syncLogoDisplayMode = function (area, checkbox) {
  const fullId = `cfg-${area}-logo-full`;
  const iconId = `cfg-${area}-logo-icon-only`;
  const full = document.getElementById(fullId);
  const icon = document.getElementById(iconId);
  if (!full || !icon) return;
  if (checkbox === full && full.checked) icon.checked = false;
  if (checkbox === icon && icon.checked) full.checked = false;
  if (!full.checked && !icon.checked) full.checked = true;
  applyLiveLogoDisplayClasses();
};

function applyLiveLogoDisplayClasses() {
  const loginFull = document.getElementById('cfg-login-logo-full')?.checked
    || (appState.config && appState.config.loginLogoIconOnly === false && appState.config.loginLogoFull !== false && !brandBoolSafe('loginLogoIconOnly', true));
  const loginIconOnly = document.getElementById('cfg-login-logo-icon-only')?.checked
    || brandBoolSafe('loginLogoIconOnly', true);
  const box = document.getElementById('login-logo-box');
  if (box) {
    box.classList.toggle('logo-display-full', !loginIconOnly);
    box.classList.toggle('logo-display-icon', !!loginIconOnly);
  }
  const sideIconOnly = brandBoolSafe('sidebarLogoIconOnly', true)
    || !!document.getElementById('cfg-sidebar-logo-icon-only')?.checked;
  const sideBox = document.getElementById('sidebar-logo-box');
  if (sideBox) {
    sideBox.classList.toggle('logo-display-full', !sideIconOnly);
    sideBox.classList.toggle('logo-display-icon', !!sideIconOnly);
  }
}

function brandBoolSafe(key, def = false) {
  const cfg = appState.config || {};
  const v = cfg[key];
  if (v === undefined || v === null || v === '') return def;
  if (typeof v === 'boolean') return v;
  const s = String(v).toLowerCase();
  if (['1', 'true', 'yes', 'on'].includes(s)) return true;
  if (['0', 'false', 'no', 'off'].includes(s)) return false;
  return def;
}

/** Total income / revenue KPIs — Admin, Global Manager, Branch Manager, Root only. */
function canViewTotalIncome() {
  const r = normalizeRoleKey(appState.userRole || '');
  if (isSuperAdminRole(r) || isTenantAdminRole(r)) return true;
  if (r === 'global_manager' || r === 'branch_manager') return true;
  return canUserAccessModule('financials', 'view_income');
}

function oxyfitBranchEcosystemSerial(branch) {
  const cfg = appState.idFormats || appState.config?.id_format_config || {};
  const bp = String(cfg.branchPrefix || 'B').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'B';
  const bd = Math.max(1, Math.min(5, parseInt(cfg.branchDigits || 3, 10) || 3));
  const sc = String((branch && branch.serialCode) || '').trim().toUpperCase();
  if (sc) {
    const m = sc.match(/(\d+)\s*$/);
    const num = m ? parseInt(m[1], 10) : NaN;
    if (!Number.isNaN(num) && num > 0) return bp + String(num).padStart(bd, '0');
  }
  const list = appState.allBranches?.length ? appState.allBranches : (appState.branches || []);
  const idx = Math.max(0, list.findIndex(b => (b.id === branch?.id || b.code === branch?.code)));
  return bp + String((idx >= 0 ? idx : 0) + 1).padStart(bd, '0');
}

/** Full branch ID as used in member and staff IDs, e.g. PFSB001 (organisation prefix + branch serial). */
function oxyfitFullBranchId(codeOrBranch) {
  const list = appState.allBranches?.length ? appState.allBranches : (appState.branches || []);
  const key = typeof codeOrBranch === 'object' && codeOrBranch ? (codeOrBranch.code || codeOrBranch.id) : codeOrBranch;
  const br = typeof codeOrBranch === 'object' && codeOrBranch ? codeOrBranch : list.find(b => b.code === key || b.id === key);
  if (!br) return String(key || '');
  const cfg = appState.idFormats || appState.config?.id_format_config || {};
  const org = String(cfg.orgPrefix || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
  return `${org}${oxyfitBranchEcosystemSerial(br)}`;
}

function oxyfitShowPreloader(on = true) {
  document.documentElement.classList.toggle('oxy-busy', !!on);
}
window.oxyfitShowPreloader = oxyfitShowPreloader;

// Row actions: a single Edit becomes a pencil button; anything else is opened by clicking
// the row, which shows the full record with its actions at the bottom (see openRecordModal).
function oxyfitRowActionsHtml(items) {
  const list = (items || []).filter(it => it && it.onclick);
  if (!list.length) return '';
  if (list.length === 1 && list[0].icon === 'edit') {
    const it = list[0];
    const label = escHtml(it.label || 'Edit');
    return `<button type="button" class="oxy-icon-btn" title="${label}" aria-label="${label}" onclick="event.stopPropagation(); ${it.onclick}"><span class="material-symbols-outlined">edit</span></button>`;
  }
  const data = list.map(it => ({ icon: it.icon || 'chevron_right', label: it.label || 'Action', onclick: it.onclick, danger: !!it.danger }));
  return `<span class="oxy-rec-actions" data-rec-actions="${escHtml(JSON.stringify(data))}"></span>`;
}

window.closeAllOxyRowActions = function () {
  document.querySelectorAll('tr.oxy-row-highlight').forEach(el => el.classList.remove('oxy-row-highlight'));
};

function oxyRecCellIsBare(td) {
  if (!td) return true;
  if (td.querySelector('button, a, input, select, textarea, img, svg')) return false;
  return !td.textContent.trim();
}

function oxySyncRecordRows() {
  const tables = new Set();
  document.querySelectorAll('.oxy-rec-actions:not([data-bound])').forEach(m => {
    m.dataset.bound = '1';
    const tr = m.closest('tr');
    if (!tr) return;
    tr.classList.add('oxy-rec-row');
    tr.tabIndex = 0;
    const t = tr.closest('table');
    if (t) tables.add(t);
  });
  tables.forEach(t => {
    const marker = t.querySelector('tbody .oxy-rec-actions');
    const idx = marker?.closest('td')?.cellIndex;
    if (idx == null || idx < 0) return;
    const rows = [...t.tBodies].flatMap(b => [...b.rows]).filter(r => r.cells.length > 1);
    const allBare = rows.every(r => oxyRecCellIsBare(r.cells[idx]));
    const headRow = t.tHead?.rows[t.tHead.rows.length - 1];
    const th = headRow?.cells[idx];
    if (th) th.classList.toggle('oxy-col-hidden', allBare);
    rows.forEach(r => r.cells[idx]?.classList.toggle('oxy-col-hidden', allBare));
  });
}

function oxyPlainText(el) {
  if (!el) return '';
  const c = el.cloneNode(true);
  c.querySelectorAll('.material-symbols-outlined, .oxy-rec-actions').forEach(x => x.remove());
  return c.textContent.replace(/\s+/g, ' ').trim();
}

function oxyRecordTitleFor(tr) {
  const area = tr.closest('.admin-tab-area, [id^="view-"], .modal-box');
  const h = area?.querySelector('.oxy-page-header h2, .oxy-page-header h3, h2, h3, h4');
  return oxyPlainText(h);
}

window.openRecordModal = function (tr) {
  const marker = tr?.querySelector('.oxy-rec-actions');
  if (!marker) return;
  let items = [];
  try { items = JSON.parse(marker.dataset.recActions || '[]'); } catch (_) { items = []; }
  const t = tr.closest('table');
  const headRow = t?.tHead?.rows[t.tHead.rows.length - 1];
  const markerIdx = marker.closest('td')?.cellIndex;
  let title = '';
  let titleRank = 0;
  const fields = [];
  [...tr.cells].forEach((td, i) => {
    if (i === markerIdx) return;
    if (td.querySelector('input[type="checkbox"]') && !td.textContent.trim()) return;
    const clone = td.cloneNode(true);
    clone.querySelectorAll('.oxy-rec-actions, [id]').forEach(el => {
      if (el.classList.contains('oxy-rec-actions')) el.remove(); else el.removeAttribute('id');
    });
    const text = oxyPlainText(clone);
    if (!text && !clone.querySelector('img')) return;
    const label = oxyPlainText(headRow?.cells[i]) || 'Details';
    const firstLine = oxyPlainText(clone.querySelector('strong, .font-semibold, .font-bold, .font-medium') || clone.querySelector('div, span') || clone).slice(0, 70);
    const rank = /name|member|user|candidate|vendor|template|title|subject|workflow|dataset|form|session|recipient|staff|student|enquir/i.test(label) ? 2 : (/branch/i.test(label) ? 1 : 0);
    if (!title || rank > titleRank) {
      titleRank = rank;
      title = firstLine || text.slice(0, 70);
    }
    fields.push(`<div class="oxy-rec-field"><dt>${escHtml(label)}</dt><dd>${clone.innerHTML}</dd></div>`);
  });
  const btns = items.map(it => {
    const cls = it.danger ? 'oxy-pa-btn oxy-pa-danger' : 'oxy-pa-btn';
    return `<button type="button" class="${cls}" onclick="closeLightbox(); ${it.onclick}"><span class="material-symbols-outlined">${escHtml(it.icon)}</span><span>${escHtml(it.label)}</span></button>`;
  }).join('');
  const section = oxyRecordTitleFor(tr);
  showLightbox({
    title: title || section || 'Record details',
    subtitle: section && section !== title ? section : '',
    icon: 'description',
    type: 'info',
    wide: true,
    hideActions: true,
    html: `<dl class="oxy-rec-grid">${fields.join('')}</dl>
      ${btns ? `<div class="oxy-profile-actions justify-end pt-4 mt-1 border-t border-slate-100">${btns}</div>` : ''}`
  });
};

document.addEventListener('click', (e) => {
  const tr = e.target.closest?.('tr.oxy-rec-row');
  if (!tr || tr.hasAttribute('onclick')) return;
  if (e.target.closest('button, a, input, select, textarea, label, details, summary')) return;
  openRecordModal(tr);
});
document.addEventListener('keydown', (e) => {
  if (e.key !== 'Enter') return;
  const tr = e.target?.closest?.('tr.oxy-rec-row');
  if (tr && e.target === tr && !tr.hasAttribute('onclick')) openRecordModal(tr);
});
let _oxyRecSyncQueued = false;
new MutationObserver(() => {
  if (_oxyRecSyncQueued) return;
  _oxyRecSyncQueued = true;
  requestAnimationFrame(() => { _oxyRecSyncQueued = false; oxySyncRecordRows(); });
}).observe(document.documentElement, { childList: true, subtree: true });

function canUserAccessModule(module, action = 'view') {
  const role = String(appState.userRole || 'viewer').toLowerCase();
  if (isSuperAdminRole(role)) return true;
  const user = appState.currentUser || {};
  const aliases = {
    students: ['students', 'members'],
    members: ['members', 'students'],
    enquiries: ['enquiries', 'crm', 'leads'],
    crm: ['enquiries', 'crm'],
    exams: ['exams', 'belt_exams'],
    belt_exams: ['exams', 'belt_exams']
  };
  const mods = aliases[module] || [module];
  const up = user.userPermissions || {};
  for (const mod of mods) {
    if (up && typeof up === 'object' && Array.isArray(up[mod])) {
      if (up[mod].includes('*') || up[mod].includes(action)) return true;
      if (Object.prototype.hasOwnProperty.call(up, mod)) return false;
    }
  }
  if (up && typeof up === 'object' && Object.prototype.hasOwnProperty.call(up, module) && !Array.isArray(up[module])) {
    return false;
  }
  const gp = user.granularPermissions || {};
  if (gp['*'] && gp['*'].includes('*')) return true;
  for (const mod of mods) {
    if (Array.isArray(gp[mod]) && (gp[mod].includes('*') || gp[mod].includes(action))) return true;
  }
  const perms = user.permissions || [];
  if (Array.isArray(perms) && (perms.includes('*') || (mods.some(m => perms.includes(m)) && action === 'view'))) {
    return true;
  }
  return false;
}

function hasRbacPermissionData() {
  const user = appState.currentUser || {};
  const up = user.userPermissions;
  if (up && typeof up === 'object' && Object.keys(up).length > 0) return true;
  const gp = user.granularPermissions;
  if (gp && typeof gp === 'object' && Object.keys(gp).length > 0) return true;
  const perms = user.permissions;
  if (Array.isArray(perms) && perms.length > 0) return true;
  return false;
}

// Canonical tab -> RBAC module/action requirements for operational (non-admin) roles.
const OPS_TAB_PERMISSION_MAP = {
  dashboard: [['dashboard', 'view']],
  directory: [['students', 'view'], ['members', 'view']],
  attendance: [['attendance', 'view']],
  'staff-attendance': [['attendance', 'view']],
  kiosk: [['attendance', 'view']],
  idcards: [['idcards', 'view']],
  'belt-exam': [['applications', 'view'], ['exams', 'view']],
  enquiries: [['enquiries', 'view']],
  financials: [['financials', 'view'], ['expenses', 'view'], ['ledger', 'view']],
  expenses: [['financials', 'view'], ['expenses', 'view']],
  branches: [['branches', 'view']],
  schedule: [['schedules', 'view']],
  support: [['support', 'view']],
  'manager-users': [['users', 'view']]
};

// Role-default fallback when a user has no granular permission payload yet (e.g. fresh install / legacy session).
const OPS_ROLE_DEFAULT_TABS = {
  global_manager: ['dashboard', 'directory', 'attendance', 'staff-attendance', 'kiosk', 'belt-exam', 'enquiries', 'financials', 'expenses', 'branches', 'schedule', 'support', 'manager-users'],
  branch_manager: ['dashboard', 'directory', 'attendance', 'staff-attendance', 'kiosk', 'belt-exam', 'enquiries', 'financials', 'expenses', 'branches', 'schedule', 'support', 'manager-users'],
  receptionist: ['dashboard', 'directory', 'attendance', 'staff-attendance', 'kiosk', 'belt-exam', 'enquiries', 'financials', 'expenses', 'schedule', 'support'],
  instructor: ['dashboard', 'directory', 'attendance', 'staff-attendance', 'kiosk', 'belt-exam', 'enquiries', 'schedule', 'support'],
  viewer: ['dashboard', 'directory', 'attendance', 'staff-attendance', 'kiosk', 'belt-exam', 'enquiries', 'schedule', 'support']
};

const OPS_TAB_PRIORITY = ['dashboard', 'directory', 'enquiries', 'attendance', 'staff-attendance', 'kiosk', 'belt-exam', 'financials', 'expenses', 'schedule', 'branches', 'support', 'manager-users'];

/** Resolve configurable industry terminology (Member / Trainer / Branch / etc.). */
function tTerm(key, fallback = '') {
  const terms = appState.terminology || {};
  if (terms[key] !== undefined && terms[key] !== null && String(terms[key]).trim() !== '') {
    return terms[key];
  }
  return fallback || key;
}

const TAB_MODULES = {
  dashboard: 'dashboard',
  directory: 'members',
  attendance: 'attendance',
  'staff-attendance': 'attendance',
  kiosk: 'attendance',
  'belt-exam': 'exams',
  enquiries: 'enquiries',
  financials: 'financials',
  expenses: 'expenses',
  schedule: 'schedules',
  branches: 'branches',
  support: 'support',
  'manager-users': 'users'
};
function isTabModuleEnabled(tab) {
  return !TAB_MODULES[tab] || isModuleEnabled(TAB_MODULES[tab]);
}

function isModuleEnabled(module) {
  const mods = appState.enabledModules;
  if (!Array.isArray(mods) || mods.length === 0) return true;
  const aliases = {
    students: 'members',
    directory: 'members',
    belt_exams: 'exams',
    'belt-exam': 'exams',
    kiosk: 'attendance',
    crm: 'enquiries',
    leads: 'enquiries',
    whatsapp: 'communications',
    schedule: 'schedules'
  };
  const normalized = aliases[module] || module;
  return mods.includes(normalized) || mods.includes(module);
}

// Roles allowed to review the member approval queue (mirrors backend $approvalManagerRoles).
function isMemberApprovalManagerRole(role) {
  const r = normalizeRoleKey(role);
  return ['admin', 'global_manager', 'branch_manager', 'receptionist'].includes(r);
}

function isTabAllowedForRole(tabId, role, adminSec = null) {
  const r = String(role || 'viewer').toLowerCase();
  if (isSuperAdminRole(r)) {
    if (tabId === 'admin-dashboard' || tabId === 'enquiries') return true;
    if (tabId === 'admin-settings') {
      const removedFromRoot = ['institutions', 'fees', 'students'];
      return !adminSec || !removedFromRoot.includes(adminSec);
    }
    return false;
  }
  if (isMemberPortalRole(r)) {
    return tabId === 'member-portal';
  }
  if (isTenantAdminRole(r)) {
    // Admin is strictly scoped to System Administration (Operations Console & Root Core are hidden deeply)
    if (tabId === 'admin-dashboard' || tabId === 'enquiries') return true;
    if (tabId === 'admin-settings') {
      // Core Branding & Config is ROOT-only. Tenant Admin uses Bank/UPI and gateway sections for payments.
      const rootOnlySecs = ['branding', 'institutions', 'branches', 'oidc', 'ecosystem-id', 'versions', 'payments', 'tax', 'students', 'fees', 'security', 'danger', 'bug-tracker', 'demo-data'];
      return !adminSec || !rootOnlySecs.includes(adminSec);
    }
    return false;
  }
  if (['admin-dashboard', 'admin-settings'].includes(tabId)) {
    if (tabId === 'admin-settings' && adminSec === 'rbac' && canUserAccessModule('rbac', 'manage')) {
      return true;
    }
    if (tabId === 'admin-settings' && adminSec === 'approvals' && isMemberApprovalManagerRole(r)) {
      return true;
    }
    return false;
  }
  const reqs = OPS_TAB_PERMISSION_MAP[tabId];
  if (!reqs) return false;
  if (!hasRbacPermissionData()) {
    const defaults = OPS_ROLE_DEFAULT_TABS[r];
    if (defaults) return defaults.includes(tabId);
    return false;
  }
  return reqs.some(([mod, act]) => canUserAccessModule(mod, act));
}

function getFirstAllowedTabForRole(role) {
  const r = String(role || 'viewer').toLowerCase();
  if (isSuperAdminRole(r) || isTenantAdminRole(r)) return 'admin-dashboard';
  if (isMemberPortalRole(r)) return 'member-portal';
  for (const tab of OPS_TAB_PRIORITY) {
    if (isTabAllowedForRole(tab, r)) return tab;
  }
  return 'dashboard';
}

// ==========================================
// CONTEXT SWITCHER (INSTITUTION & BRANCH)
// ==========================================
function getPermittedBranches() {
  const branches = appState.branches || [];
  const role = normalizeRoleKey(appState.userRole);
  const canSeeAll = isTenantAdminRole(appState.userRole) || role === 'global_manager';
  if (canSeeAll) return branches;
  const rawBranches = appState.currentUser?.branchIds || [appState.currentUser?.branchId || oxyfitDefaultBranchId()];
  const userBranches = (Array.isArray(rawBranches) ? rawBranches : [rawBranches]).map(v => String(v).trim()).filter(Boolean);
  if (userBranches.includes('*')) return branches;
  return branches.filter(b => userBranches.includes(String(b.id)) || userBranches.includes(String(b.code || b.id)));
}

function populateContextSwitchers() {
  const branchSel = document.getElementById('header-branch-switcher');
  const isRoot = isSuperAdminRole(appState.userRole);
  const isMember = isMemberPortalRole(appState.userRole);

  if (branchSel) {
    branchSel.classList.toggle('hidden', isRoot || isMember);
    if (!isRoot && !isMember) {
      const visibleBranches = getPermittedBranches();

      // Active Scope defaults to "All" for every role; backend clamps to permitted branches.
      let html = `<option value="all" ${appState.activeBranchId === 'all' ? 'selected' : ''}>All Permitted Branches</option>`;
      html += visibleBranches.map(b => {
        const code = b.code || b.id;
        return `<option value="${escHtml(code)}" ${appState.activeBranchId === code ? 'selected' : ''}>${escHtml(b.name)} (${escHtml(code)})</option>`;
      }).join('');
      branchSel.innerHTML = html || `<option value="${escHtml(oxyfitDefaultBranchId())}">Default branch (${escHtml(oxyfitDefaultBranchId())})</option>`;
    }
  }

  // Also populate module branch filter dropdowns dynamically (permitted branches only)
  const permittedBranches = getPermittedBranches();
  const branchOptionsFromList = (list) => list.map(b => {
    const code = b.code || b.id;
    return `<option value="${escHtml(code)}">${escHtml(b.name)} (${escHtml(code)})</option>`;
  }).join('');
  const branchOptsHtml = `<option value="all">All Branches</option>` + branchOptionsFromList(permittedBranches);
  const branchRequiredHtml = `<option value="">-- Choose ${escHtml(tTerm('branch', 'Branch'))} --</option>` + branchOptionsFromList(permittedBranches);

  ['dir-branch-filter', 'attendance-branch-filter', 'expense-branch-filter', 'staff-branch-filter', 'schedule-branch-filter', 'wa-bulk-branch'].forEach(id => {
    const el = document.getElementById(id);
    if (el) {
      const cur = el.value;
      el.innerHTML = branchOptsHtml;
      if (cur && Array.from(el.options).some(o => o.value === cur)) el.value = cur;
    }
  });

  const rootInstF = document.getElementById('root-branch-inst-filter');
  if (rootInstF && isSuperAdminRole(appState.userRole)) {
    const curI = rootInstF.value || 'all';
    rootInstF.innerHTML = `<option value="all">All Institutions</option>` + (appState.institutions || []).map(i => `<option value="${escHtml(i.id)}">${escHtml(i.name)} (${escHtml(i.code)})</option>`).join('');
    if (Array.from(rootInstF.options).some(o => o.value === curI)) rootInstF.value = curI;
  }

  ['new-student-branch', 'new-staff-branch', 'usr-branch', 'cf-branch', 'wf-branch', 'sched-branch'].forEach(id => {
    const el = document.getElementById(id);
    if (el) {
      const cur = el.value;
      if (id === 'wf-branch' || id === 'sched-branch') {
        el.innerHTML = branchOptsHtml;
      } else if (id === 'new-student-branch') {
        el.innerHTML = branchRequiredHtml;
      } else {
        el.innerHTML = branchOptionsFromList(permittedBranches);
      }
      if (cur && Array.from(el.options).some(o => o.value === cur)) el.value = cur;
    }
  });

  const usrInstSel = document.getElementById('usr-institution');
  if (usrInstSel && isSuperAdminRole(appState.userRole)) {
    usrInstSel.innerHTML = (appState.institutions || []).map(i => `<option value="${escHtml(i.id)}" ${i.id === appState.activeInstitutionId ? 'selected' : ''}>${escHtml(i.name)} (${escHtml(i.code)})</option>`).join('');
  }
}

window.switchInstitutionContext = async function (instId) {
  appState.activeInstitutionId = instId;
  appState.activeBranchId = 'all';
  await apiFetch('/api/auth/switch-branch', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ institutionId: instId, branchId: 'all' })
  });
  await loadDatabase();
  await renderAllViews();
  showToast(`Switched institution context.`);
};

window.switchBranchContext = async function (branchId) {
  appState.activeBranchId = branchId;
  await apiFetch('/api/auth/switch-branch', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ institutionId: appState.activeInstitutionId, branchId })
  });
  await loadDatabase();
  await renderAllViews();
  showToast(`Active branch scope: ${branchId === 'all' ? 'All Branches' : branchId}`);
};

// ==========================================
// ACTIVITY LOGS & MODALS
// ==========================================
function logActivity(title, subtitle, type = 'system') {
  appState.activityLogs.unshift({
    id: Date.now(),
    title,
    subtitle: subtitle || `${appState.currentUser ? appState.currentUser.username : 'system'} • ${new Date().toLocaleTimeString()}`,
    timestamp: new Date().toLocaleString('en-IN', { dateStyle: 'short', timeStyle: 'short' }),
    type,
    isRead: false
  });
  if (appState.activityLogs.length > 200) appState.activityLogs = appState.activityLogs.slice(0, 200);
}

async function markAllLogsAsRead() {
  (appState.activityLogs || []).forEach(l => l.isRead = true);
  try { await apiFetch('/api/logs/mark-all-read', { method: 'POST' }); } catch (e) {}
  renderActivityLogsList();
  renderAdminDashboard();
  renderDashboard();
  showToast('All system logs marked as read.');
}
window.markAllLogsAsRead = markAllLogsAsRead;

// ==========================================
// MODAL STACK MANAGER
// ==========================================
const activeModalStack = [];

let _modalZSeq = 200;

function pruneHiddenModalsFromStack() {
  for (let i = activeModalStack.length - 1; i >= 0; i--) {
    if (!activeModalStack[i] || activeModalStack[i].classList.contains('hidden')) activeModalStack.splice(i, 1);
  }
}

function pushModalStack(modalEl) {
  if (!modalEl) return;
  if (typeof modalEl === 'string') modalEl = document.getElementById(modalEl);
  if (!modalEl) return;
  pruneHiddenModalsFromStack();
  const idx = activeModalStack.indexOf(modalEl);
  if (idx !== -1) activeModalStack.splice(idx, 1);
  activeModalStack.push(modalEl);
  _modalZSeq += 10;
  modalEl.style.zIndex = String(_modalZSeq);
  modalEl.classList.remove('hidden');
  document.body.style.overflow = 'hidden';
}

function popModalStack() {
  if (activeModalStack.length === 0) {
    closeTopmostModal();
    return null;
  }
  const topModal = activeModalStack.pop();
  if (topModal) {
    topModal.classList.add('hidden');
    topModal.style.zIndex = '';
  }
  if (activeModalStack.length === 0) document.body.style.overflow = '';
  return topModal;
}

function closeSpecificModal(modalEl) {
  if (!modalEl) return;
  if (typeof modalEl === 'string') modalEl = document.getElementById(modalEl);
  if (!modalEl) return;
  const idx = activeModalStack.indexOf(modalEl);
  if (idx !== -1) activeModalStack.splice(idx, 1);
  modalEl.classList.add('hidden');
  modalEl.style.zIndex = '';
  pruneHiddenModalsFromStack();
  if (activeModalStack.length === 0) document.body.style.overflow = '';
}
window.pushModalStack = pushModalStack;
window.popModalStack = popModalStack;
window.closeSpecificModal = closeSpecificModal;

function getVisibleModal() {
  const candidates = Array.from(document.querySelectorAll('.modal-backdrop-container:not(.hidden), [id$="-modal"]:not(.hidden)'))
    .filter(m => m && m.id !== 'view-login' && m.id !== 'app-wrapper');
  if (candidates.length === 0) return null;
  candidates.sort((a, b) => (parseInt(window.getComputedStyle(b).zIndex, 10) || 0) - (parseInt(window.getComputedStyle(a).zIndex, 10) || 0));
  return candidates[0];
}

function closeTopmostModal() {
  const topModal = getVisibleModal();
  if (!topModal) {
    while (activeModalStack.length && activeModalStack[activeModalStack.length - 1].classList.contains('hidden')) {
      activeModalStack.pop();
    }
    if (activeModalStack.length === 0) document.body.style.overflow = '';
    return;
  }
  if (topModal.id === 'reset-password-modal' && appState.currentUser?.mustChangePassword) return;
  if (topModal.id === 'oxyfit-lightbox-modal') {
    handleLightboxCancel();
    return;
  }
  closeSpecificModal(topModal);
}

function setupModalAccessibility() {
  const syncModal = (modal) => {
    if (!modal || !modal.classList || !modal.classList.contains('modal-backdrop-container')) return;
    if (modal.getAttribute('role') !== 'dialog') modal.setAttribute('role', 'dialog');
    modal.setAttribute('aria-modal', 'true');
    modal.setAttribute('tabindex', '-1');
    if (!modal.hasAttribute('aria-label') && !modal.hasAttribute('aria-labelledby')) {
      const heading = modal.querySelector('h1, h2, h3, h4, [id$="-title"]');
      if (heading) {
        if (!heading.id) heading.id = (modal.id || 'oxy-modal') + '-title';
        modal.setAttribute('aria-labelledby', heading.id);
      } else {
        modal.setAttribute('aria-label', (modal.id || 'dialog').replace(/[-_]+/g, ' '));
      }
    }
    const isOpen = !modal.classList.contains('hidden') && (!modal.id || modal.id !== 'view-login');
    if (isOpen && !modal.dataset.oxyFocusRestore) {
      modal.dataset.oxyFocusRestore = '1';
      modal._oxyPreviousFocus = document.activeElement;
      if (!modal.contains(document.activeElement)) {
        const target = modal.querySelector('[autofocus], input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])');
        (target || modal).focus?.({ preventScroll: true });
      }
    } else if (!isOpen && modal.dataset.oxyFocusRestore) {
      delete modal.dataset.oxyFocusRestore;
      const prev = modal._oxyPreviousFocus;
      modal._oxyPreviousFocus = null;
      if (prev && document.contains(prev) && typeof prev.focus === 'function') {
        try { prev.focus({ preventScroll: true }); } catch (_) {}
      }
    }
  };
  const modals = Array.from(document.querySelectorAll('.modal-backdrop-container'));
  modals.forEach(m => {
    m.setAttribute('role', 'dialog');
    m.setAttribute('aria-modal', 'true');
    m.setAttribute('tabindex', '-1');
    syncModal(m);
    try {
      new MutationObserver(() => syncModal(m)).observe(m, { attributes: true, attributeFilter: ['class'] });
    } catch (_) {}
  });
  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Tab') return;
    const top = getVisibleModal();
    if (!top || top.id === 'view-login') return;
    const focusables = Array.from(top.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'))
      .filter(el => el.offsetParent !== null || el === document.activeElement);
    if (!focusables.length) { e.preventDefault(); top.focus(); return; }
    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    if (!top.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
    else if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  });
}

function setupGlobalPopupDismissal() {
  setupModalAccessibility();
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') closeTopmostModal();
  });
  document.addEventListener('click', (e) => {
    const backdrop = e.target.closest('.modal-backdrop-container');
    if (backdrop && e.target === backdrop && backdrop.getAttribute('data-dismissible') === 'true') {
      if (backdrop.id === 'reset-password-modal' && appState.currentUser?.mustChangePassword) return;
      if (backdrop.id === 'oxyfit-lightbox-modal') { handleLightboxCancel(); return; }
      closeSpecificModal(backdrop);
    }
  });
}

function setupActivityLogsModal() {
  const closeModal = () => closeSpecificModal('activity-logs-modal');
  document.getElementById('close-logs-modal')?.addEventListener('click', closeModal);
  document.getElementById('btn-close-logs-modal')?.addEventListener('click', closeModal);

  document.querySelectorAll('.log-filter-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      currentLogFilter = btn.getAttribute('data-log-filter') || 'all';
      document.querySelectorAll('.log-filter-btn').forEach(b => {
        b.className = 'log-filter-btn px-3 py-1.5 rounded-xl bg-white text-slate-600 hover:bg-slate-200 transition';
      });
      btn.className = 'log-filter-btn px-3 py-1.5 rounded-xl bg-slate-900 text-white font-bold transition';
      renderActivityLogsList();
    });
  });
}

window.openActivityLogsModal = function () {
  const logRole = normalizeRoleKey(appState.userRole);
  if (!isSuperAdminRole(logRole) && logRole !== 'global_manager' && logRole !== 'branch_manager') {
    showLightbox({ title: 'Access Restricted', message: 'System Activity Logs are restricted to Management roles.', type: 'warning' });
    return;
  }
  renderActivityLogsList();
  pushModalStack('activity-logs-modal');
};

function renderActivityLogsList() {
  const container = document.getElementById('logs-modal-container');
  if (!container) return;
  let filtered = appState.activityLogs || [];
  if (currentLogFilter !== 'all') filtered = filtered.filter(l => l.type === currentLogFilter);
  if (filtered.length === 0) {
    container.innerHTML = `<div class="py-12 text-center text-slate-400">No activity logs recorded</div>`;
    return;
  }
  container.innerHTML = filtered.map(log => `
    <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200 flex items-start gap-3">
      <div class="w-8 h-8 rounded-xl bg-slate-200 text-slate-700 flex items-center justify-center shrink-0">
        <span class="material-symbols-outlined text-base">notifications</span>
      </div>
      <div class="overflow-hidden flex-1">
        <div class="font-extrabold text-xs text-slate-900 flex items-center justify-between gap-2">
          <span class="truncate">${escHtml(log.title)}</span>
          <span class="text-[10px] text-slate-400 font-mono shrink-0">${escHtml(log.timestamp)}</span>
        </div>
        <div class="text-[11px] text-slate-600">${escHtml(log.subtitle)}</div>
      </div>
    </div>
  `).join('');
}

// ==========================================
// BROWSER HISTORY & GLOBAL SEARCH
// ==========================================
function setupBrowserHistoryNavigation() {
  if (!hasServerDashboardShell()) return;
  const hash = (window.location.hash || '').replace(/^#/, '');
  const initialProfileRoute = parseMemberProfileRouteHash();
  if (initialProfileRoute) {
    const st = window.history.state || null;
    const underlying = st && st.tab ? { tab: st.tab, sec: st.sec || null } : profileUnderlyingRoute();
    appState.activeTab = underlying.tab || getFirstAllowedTabForRole(appState.userRole);
    if (underlying.tab === 'admin-settings' && underlying.sec) appState.activeAdminSec = underlying.sec;
  } else if (hash && hash !== 'login') {
    const parts = hash.split('/');
    appState.activeTab = parts[0] || getFirstAllowedTabForRole(appState.userRole);
    if (parts[0] === 'admin-settings' && parts[1]) appState.activeAdminSec = parts[1];
    if (parts[0] === 'member-portal' && parts[1]) appState.activeMemberSec = parts[1];
  }
  window.addEventListener('popstate', (event) => {
    const profileRoute = parseMemberProfileRouteHash();
    if (profileRoute) {
      // Forward/back navigation into a member profile deep link: restore the same
      // underlying tab and re-open the profile (with transaction context if present).
      restoreMemberProfileFromLocation();
      return;
    }
    const h0 = (window.location.hash || '').replace(/^#/, '');
    const hasRouteChange = !!(event.state && event.state.tab) || (!!h0 && h0 !== 'login');
    const visibleModal = getVisibleModal();
    if (visibleModal && hasRouteChange) closeSpecificModal(visibleModal);
    if (event.state && event.state.tab) {
      if (event.state.tab === 'admin-settings') {
        const fallbackSec = isSuperAdminRole(appState.userRole) ? 'branding' : 'rbac';
        switchAdminSection(event.state.sec || appState.activeAdminSec || fallbackSec, false);
      } else if (event.state.tab === 'member-portal') {
        switchMemberSection(event.state.memberSec || appState.activeMemberSec || 'profile', false);
      } else {
        switchTab(event.state.tab, false);
      }
      return;
    }
    const h = (window.location.hash || '').replace(/^#/, '');
    if (!h || h === 'login') return;
    const parts = h.split('/');
    if (parts[0] === 'admin-settings') {
      const fallbackSec = isSuperAdminRole(appState.userRole) ? 'branding' : 'rbac';
      switchAdminSection(parts[1] || appState.activeAdminSec || fallbackSec, false);
    } else if (parts[0] === 'member-portal') {
      switchMemberSection(parts[1] || appState.activeMemberSec || 'profile', false);
    } else {
      switchTab(parts[0] || getFirstAllowedTabForRole(appState.userRole), false);
    }
  });
}

function clearGlobalSearch() {
  ['global-search-input', 'mobile-search-input'].forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });
  ['global-search-results-dropdown', 'mobile-search-dropdown'].forEach(id => { const el = document.getElementById(id); if (el) { el.classList.add('hidden'); el.innerHTML = ''; } });
  ['global-search-clear-btn', 'mobile-search-clear-btn'].forEach(id => { document.getElementById(id)?.classList.add('hidden'); });
}

function setupGlobalSearchDropdown() {
  const wire = (inId, dropId, clrId) => {
    const inp = document.getElementById(inId);
    const drop = document.getElementById(dropId);
    const clr = document.getElementById(clrId);
    const wrap = inp?.closest('.modern-search-wrapper');
    inp?.addEventListener('focus', () => wrap?.classList.add('is-active'));
    inp?.addEventListener('blur', () => wrap?.classList.remove('is-active'));
    inp?.addEventListener('input', () => {
      const q = inp.value.trim();
      clr?.classList.toggle('hidden', q.length === 0);
      clearTimeout(searchDebounceTimer);
      if (!q) { drop?.classList.add('hidden'); return; }
      searchDebounceTimer = setTimeout(() => renderSearchSuggestions(q, drop), 140);
    });
    clr?.addEventListener('click', (e) => { e.stopPropagation(); clearGlobalSearch(); inp?.focus(); });
  };
  wire('global-search-input', 'global-search-results-dropdown', 'global-search-clear-btn');
  wire('mobile-search-input', 'mobile-search-dropdown', 'mobile-search-clear-btn');
  document.addEventListener('click', (e) => {
    const d1 = document.getElementById('global-search-results-dropdown');
    const i1 = document.getElementById('global-search-input');
    if (d1 && !d1.contains(e.target) && i1 && !i1.contains(e.target)) d1.classList.add('hidden');
  });
}

function renderSearchSuggestions(query, dropdownEl) {
  if (!dropdownEl) return;
  const q = query.toLowerCase();
  const isSuper = isSuperAdminRole(appState.userRole);
  const isAdminOnly = isSuper || isTenantAdminRole(appState.userRole);

  if (isAdminOnly) {
    const uMatches = (appState.users || []).filter(u =>
      (isSuper || normalizeRoleKey(u.role) !== 'root') &&
      ((u.name || '').toLowerCase().includes(q) || (u.username || '').toLowerCase().includes(q) || (u.email || '').toLowerCase().includes(q))
    ).slice(0, 5);
    const bMatches = isSuper ? (appState.branches || []).filter(b =>
      (b.name || '').toLowerCase().includes(q) || (b.code || b.id || '').toLowerCase().includes(q)
    ).slice(0, 3) : [];
    const sMatches = isSuper ? (appState.students || []).filter(s =>
      (s.name || '').toLowerCase().includes(q) || (s.studentId || '').toLowerCase().includes(q) || (s.phone || '').toLowerCase().includes(q)
    ).slice(0, 4) : [];
    const eMatches = (canUserAccessModule('enquiries', 'view') || isSuper || isTenantAdminRole(appState.userRole))
      ? (appState.enquiries || []).filter(e =>
          (e.name || '').toLowerCase().includes(q) || (e.enquiryId || '').toLowerCase().includes(q) || (e.phone || '').toLowerCase().includes(q)
        ).slice(0, 4)
      : [];

    if (uMatches.length === 0 && bMatches.length === 0 && sMatches.length === 0 && eMatches.length === 0) {
      dropdownEl.innerHTML = `<div class="p-4 text-center text-slate-400">No administration records found for "${escHtml(query)}"</div>`;
      dropdownEl.classList.remove('hidden');
      return;
    }

    let html = '';
    if (eMatches.length > 0) {
      html += `<div class="px-3 pb-2"><div class="text-[10px] font-bold text-violet-600 uppercase mb-1">CRM Enquiries</div>`;
      html += eMatches.map(e => `
        <div onclick="clearGlobalSearch(); switchTab('enquiries'); openEnquiryDetail('${escHtmlJs(e.id)}');" class="p-2 hover:bg-slate-50 rounded-xl cursor-pointer">
          <div class="font-bold text-slate-900">${escHtml(e.name)}</div>
          <div class="text-[10px] text-slate-500 font-mono">${escHtml(e.enquiryId || e.id)} · ${escHtml(e.status || 'new')}</div>
        </div>
      `).join('') + `</div>`;
    }
    if (uMatches.length > 0) {
      html += `<div class="px-3 pb-2"><div class="text-[10px] font-bold text-sky-600 uppercase mb-1">Portal Users</div>`;
      html += uMatches.map(u => `
        <div onclick="clearGlobalSearch(); openStaffProfileModal('${escHtmlJs(u.id)}');" class="p-2 hover:bg-slate-50 rounded-xl cursor-pointer flex items-center justify-between gap-2">
          <div><div class="font-bold text-slate-900">${escHtml(u.name || u.username)}</div><div class="text-[10px] text-slate-500 font-mono">@${escHtml(u.username)} • ${escHtml(oxyfitBranchOrDefault(u.branchId))}</div></div>
          <span class="role-badge role-${escHtml(u.role)}">${escHtml(String(u.role || '').toUpperCase())}</span>
        </div>
      `).join('') + `</div>`;
    }
    if (bMatches.length > 0) {
      html += `<div class="px-3 pt-1 pb-2 border-t border-slate-100"><div class="text-[10px] font-bold text-indigo-600 uppercase mb-1">Branches & Tenants</div>`;
      html += bMatches.map(b => `
        <div onclick="clearGlobalSearch(); switchAdminSection('branches');" class="p-2 hover:bg-slate-50 rounded-xl cursor-pointer flex justify-between">
          <strong class="text-slate-900">${escHtml(b.name)}</strong>
          <span class="font-mono text-indigo-600 font-bold">${escHtml(b.code || b.id)}</span>
        </div>
      `).join('') + `</div>`;
    }
    if (sMatches.length > 0) {
      html += `<div class="px-3 pt-1 border-t border-slate-100"><div class="text-[10px] font-bold text-red-600 uppercase mb-1">${escHtml(tTerm('member', 'Member'))} Roster</div>`;
      html += sMatches.map(s => `
        <div onclick="selectSearchStudent('${escHtmlJs(s.id)}')" class="p-2 hover:bg-slate-50 rounded-xl cursor-pointer flex items-center gap-2.5">
          <img class="w-7 h-7 rounded-full object-cover" src="${escHtml(s.avatar || DEFAULT_AVATAR)}" alt=""/>
          <div class="flex-1 overflow-hidden">
            <div class="font-bold text-slate-900 truncate">${escHtml(s.name)}</div>
            <div class="text-[10px] text-slate-500 font-mono">${escHtml(s.studentId)} • ${escHtml(oxyfitBranchOrDefault(s.branchId))}</div>
          </div>
        </div>
      `).join('') + `</div>`;
    }
    dropdownEl.innerHTML = html;
    dropdownEl.classList.remove('hidden');
    return;
  }

  const sMatches = (appState.students || []).filter(s =>
    (s.name || '').toLowerCase().includes(q) || (s.studentId || '').toLowerCase().includes(q) || (s.phone || '').toLowerCase().includes(q)
  ).slice(0, 5);
  const fMatches = canUserAccessModule('financials') ? (appState.financials || []).filter(f =>
    (f.invoiceId || f.id || '').toLowerCase().includes(q) || (f.studentName || '').toLowerCase().includes(q)
  ).slice(0, 4) : [];
  const eMatches = canUserAccessModule('enquiries', 'view') ? (appState.enquiries || []).filter(e =>
    (e.name || '').toLowerCase().includes(q) || (e.enquiryId || '').toLowerCase().includes(q) || (e.phone || '').toLowerCase().includes(q)
  ).slice(0, 4) : [];

  if (sMatches.length === 0 && fMatches.length === 0 && eMatches.length === 0) {
    dropdownEl.innerHTML = `<div class="p-4 text-center text-slate-400">No results found for "${escHtml(query)}"</div>`;
    dropdownEl.classList.remove('hidden');
    return;
  }

  let html = '';
  if (eMatches.length > 0) {
    html += `<div class="px-3 pb-2"><div class="text-[10px] font-bold text-violet-600 uppercase mb-1">CRM Enquiries</div>`;
    html += eMatches.map(e => `
      <div onclick="clearGlobalSearch(); switchTab('enquiries'); openEnquiryDetail('${escHtmlJs(e.id)}');" class="p-2 hover:bg-slate-50 rounded-xl cursor-pointer">
        <div class="font-bold text-slate-900">${escHtml(e.name)}</div>
        <div class="text-[10px] text-slate-500 font-mono">${escHtml(e.enquiryId || e.id)} · ${escHtml(e.status || 'new')}</div>
      </div>
    `).join('') + `</div>`;
  }
  if (sMatches.length > 0) {
    html += `<div class="px-3 pb-2"><div class="text-[10px] font-bold text-red-600 uppercase mb-1">${escHtml(tTerm('member_plural', 'Members'))}</div>`;
    html += sMatches.map(s => `
      <div onclick="selectSearchStudent('${escHtmlJs(s.id)}')" class="p-2 hover:bg-slate-50 rounded-xl cursor-pointer flex items-center gap-2.5">
        <img class="w-7 h-7 rounded-full object-cover" src="${escHtml(s.avatar || DEFAULT_AVATAR)}" alt=""/>
        <div class="flex-1 overflow-hidden">
          <div class="font-bold text-slate-900 truncate">${escHtml(s.name)}</div>
          <div class="text-[10px] text-slate-500 font-mono">${escHtml(s.studentId)} • ${escHtml(s.belt)}</div>
        </div>
      </div>
    `).join('') + `</div>`;
  }
  if (fMatches.length > 0) {
    html += `<div class="px-3 pt-1 border-t border-slate-100"><div class="text-[10px] font-bold text-emerald-600 uppercase mb-1">Invoices</div>`;
    html += fMatches.map(f => `
      <div onclick="selectSearchInvoice('${escHtmlJs(f.id)}')" class="p-2 hover:bg-slate-50 rounded-xl cursor-pointer flex justify-between">
        <div><strong class="font-mono text-red-600">${escHtml(f.invoiceId || f.id)}</strong> • ${escHtml(f.studentName)}</div>
        <strong class="text-emerald-700">${formatMoney(Number(f.finalPaid || f.amount || 0))}</strong>
      </div>
    `).join('') + `</div>`;
  }
  dropdownEl.innerHTML = html;
  dropdownEl.classList.remove('hidden');
}

window.selectSearchStudent = function (id) {
  clearGlobalSearch();
  if (isSuperAdminRole(appState.userRole)) { switchAdminSection('users'); return; }
  if (isTenantAdminRole(appState.userRole)) { switchAdminSection('users'); return; }
  if (!isTabAllowedForRole('directory', appState.userRole)) return;
  openStudentDetailsModal(id);
};
window.selectSearchInvoice = function (id) {
  clearGlobalSearch();
  if (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) return;
  if (!isTabAllowedForRole('financials', appState.userRole)) return;
  switchTab('financials');
  openReceiptModal(id);
};

function setupLogoRefreshHandler() {
  if (!hasServerDashboardShell()) return;
  document.getElementById('sidebar-logo-container')?.addEventListener('click', async () => {
    await loadDatabase();
    await renderAllViews();
    showToast('Portal data synchronized.');
  });
}

// ==========================================
// AUTHENTICATION & SESSION MANAGEMENT
// ==========================================
// Revokes the session server-side (awaited by callers that log out) and clears local state.
function clearSessionStore(logoutReason = 'logout') {
  const token = localStorage.getItem('oxyfit_token') || sessionStorage.getItem('oxyfit_token');
  let revoke = Promise.resolve();
  const reason = ['logout', 'inactivity', 'forced_signout'].includes(logoutReason) ? logoutReason : 'logout';
  if (token) {
    revoke = fetch(getApiUrl('/api/logout'), {
      method: 'POST',
      headers: withCsrfHeaders({ 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` }),
      credentials: 'same-origin',
      keepalive: true,
      body: JSON.stringify({ reason })
    }).catch(() => {});
  }
  localStorage.clear();
  sessionStorage.clear();
  appState.currentUser = null;
  appState.userRole = 'viewer';
  appState.isAuthenticated = false;
  appState.students = [];
  appState.financials = [];
  appState.attendance = [];
  appState.users = [];
  appState.activityLogs = [];
  return revoke;
}

async function checkAuth() {
  const storedToken = localStorage.getItem('oxyfit_token') || sessionStorage.getItem('oxyfit_token') || '';
  // The HttpOnly oxyfit_session cookie is sent automatically (credentials: same-origin);
  // the Authorization header is added only when a token is stored client-side.
  const headers = withCsrfHeaders({ 'Content-Type': 'application/json' });
  if (storedToken) headers['Authorization'] = `Bearer ${storedToken}`;

  let data = null;
  try {
    const res = await fetch(getApiUrl('/api/verify-session'), {
      method: 'POST',
      headers,
      credentials: 'same-origin',
      cache: 'no-store',
      body: JSON.stringify(storedToken ? { token: storedToken } : {})
    });
    if (res.ok) data = await res.json().catch(() => null);
  } catch (e) {
    data = null;
  }

  if (data && data.valid && data.user) {
    const serverUserId = window.OXYFIT_SERVER_USER_ID;
    if (typeof serverUserId === 'string' && serverUserId && String(data.user.id) !== serverUserId) {
      // Stored client token resolves to a different account than the one the server
      // rendered the shell for. Never mix identities: drop the stale token and reload
      // so the server decides using its own session cookie.
      clearStoredCredentials();
      appState.currentUser = null;
      appState.isAuthenticated = false;
      let guard = false;
      try { guard = sessionStorage.getItem('oxyfit_reauth_guard') === '1'; } catch (e) {}
      if (!guard) {
        try { sessionStorage.setItem('oxyfit_reauth_guard', '1'); } catch (e) {}
        window.location.replace(appPath());
      } else {
        try { sessionStorage.removeItem('oxyfit_reauth_guard'); } catch (e) {}
        showLoginScreen();
      }
      return false;
    }
    try { sessionStorage.removeItem('oxyfit_reauth_guard'); } catch (e) {}
    const token = data.user.sessionToken || storedToken || '';
    applyAuthenticatedSession(data.user, token, false);
    return true;
  }

  // Server rejected/absent session: wipe local credentials and never uncover the dashboard.
  clearStoredCredentials();
  appState.currentUser = null;
  appState.isAuthenticated = false;
  let guard = false;
  try {
    guard = sessionStorage.getItem('oxyfit_reauth_guard') === '1';
    sessionStorage.setItem('oxyfit_reauth_guard', '1');
  } catch (e) {}
  if (hasServerDashboardShell() && !guard) {
    window.location.replace(appPath());
    return false;
  }
  try { sessionStorage.removeItem('oxyfit_reauth_guard'); } catch (e) {}
  showLoginScreen();
  return false;
}

function isMemberPortalRole(role) {
  return normalizeRoleKey(role) === 'member';
}

function applyAuthenticatedSession(user, token, pushHistory) {
  appState.currentUser = user;
  appState.userRole = normalizeRoleKey(user.role) || 'viewer';
  appState.activeInstitutionId = user.institutionId || 'inst_default';
  appState.activeBranchId = 'all';
  appState.isAuthenticated = true;

  storeSessionTokenForReload(user, token);

  const vLogin = document.getElementById('view-login');
  const aWrap = document.getElementById('app-wrapper');
  if (vLogin) { vLogin.classList.add('hidden'); vLogin.style.display = 'none'; }
  if (aWrap) { aWrap.classList.remove('hidden'); aWrap.style.display = ''; }

  updateHeaderUserInfo();
  applyRolePermissions();

  const currentHash = (window.location.hash || '').replace(/^#/, '');
  const hashParts = currentHash ? currentHash.split('/') : [];
  const hashTab = hashParts[0] || '';
  const hashSec = hashParts[1] || '';
  const profileRoute = parseMemberProfileRouteHash();

  if (profileRoute) {
    const st = window.history.state || null;
    const underlying = st && st.tab ? { tab: st.tab, sec: st.sec || null } : profileUnderlyingRoute();
    if (underlying.tab === 'admin-settings' && (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole))) {
      switchAdminSection(underlying.sec || 'orders', pushHistory);
    } else if (underlying.tab === 'directory' && isTabAllowedForRole('directory', appState.userRole) && !isSuperAdminRole(appState.userRole)) {
      switchTab('directory', pushHistory);
    } else {
      switchTab(underlying.tab || getFirstAllowedTabForRole(appState.userRole), pushHistory);
    }
  } else if (isMemberPortalRole(appState.userRole)) {
    const mSec = (hashTab === 'member-portal' && hashSec) ? hashSec : 'profile';
    switchMemberSection(mSec, pushHistory);
  } else if (!hashTab || hashTab === 'login') {
    if (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) switchTab('admin-dashboard', pushHistory);
    else switchTab(getFirstAllowedTabForRole(appState.userRole), pushHistory);
  } else if (hashTab === 'admin-settings' && (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole))) {
    const defaultSec = isSuperAdminRole(appState.userRole) ? 'branding' : 'rbac';
    switchAdminSection(hashSec || appState.activeAdminSec || defaultSec, pushHistory);
  } else {
    switchTab(hashTab, pushHistory);
  }

  if (user.mustChangePassword) {
    setTimeout(() => {
      openResetPasswordModal();
      showToast('Security Notice: Please change your initial setup password.');
    }, 350);
  }
}

function showLoginScreen() {
  const vLogin = document.getElementById('view-login');
  const aWrap = document.getElementById('app-wrapper');
  if (vLogin) { vLogin.classList.remove('hidden'); vLogin.style.display = 'flex'; }
  if (aWrap) { aWrap.classList.add('hidden'); aWrap.style.display = 'none'; }
  showLoginFormPanel();
  syncLoginBeltExamLinkVisibility();
}

let _loginInFlight = false;

async function performLogin(username, password, mfaCode) {
  if (_loginInFlight) return false;
  const userVal = String(username || '').trim();
  const passVal = String(password ?? '');
  const mfaVal = String(mfaCode ?? document.getElementById('login-mfa-code')?.value ?? '').trim();
  const mfaToken = String(document.getElementById('login-mfa-token')?.value || '').trim();
  const loginErr = document.getElementById('login-error');
  const btn = document.getElementById('btn-login-submit');
  const mfaWrap = document.getElementById('login-mfa-wrap');
  loginErr?.classList.add('hidden');

  if (!userVal || !passVal) {
    if (loginErr) { loginErr.textContent = 'Please enter username and password.'; loginErr.classList.remove('hidden'); }
    return false;
  }
  if (mfaWrap && !mfaWrap.classList.contains('hidden') && !mfaVal) {
    if (loginErr) { loginErr.textContent = 'Enter your authentication code to continue.'; loginErr.classList.remove('hidden'); }
    return false;
  }

  _loginInFlight = true;
  if (btn) btn.disabled = true;
  try {
    let res;
    let data;
    if (mfaToken && mfaVal) {
      res = await fetch(getApiUrl('/api/login/mfa'), {
        method: 'POST',
        headers: withCsrfHeaders({ 'Content-Type': 'application/json' }),
        credentials: 'same-origin',
        cache: 'no-store',
        body: JSON.stringify({ mfaToken, mfaCode: mfaVal })
      });
      data = await res.json().catch(() => null);
    } else {
      res = await fetch(getApiUrl('/api/login'), {
        method: 'POST',
        headers: withCsrfHeaders({ 'Content-Type': 'application/json' }),
        credentials: 'same-origin',
        cache: 'no-store',
        body: JSON.stringify({ username: userVal, password: passVal, mfaCode: mfaVal || undefined })
      });
      data = await res.json().catch(() => null);
    }
    if (data && data.mfaRequired) {
      if (mfaWrap) mfaWrap.classList.remove('hidden');
      const tok = document.getElementById('login-mfa-token');
      if (tok && data.mfaToken) tok.value = data.mfaToken;
      document.getElementById('login-mfa-code')?.focus();
      if (loginErr) { loginErr.textContent = data.error || 'Multi-factor authentication code required.'; loginErr.classList.remove('hidden'); }
      return false;
    }
    if (res.ok && data && data.success && data.token && data.user) {
      if (mfaWrap) mfaWrap.classList.add('hidden');
      const tok = document.getElementById('login-mfa-token');
      if (tok) tok.value = '';
      const codeEl = document.getElementById('login-mfa-code');
      if (codeEl) codeEl.value = '';
      const entered = finishLoginAndEnterApp(data.user, data.token, true);
      if (!entered) return true; // navigating to the server-rendered authenticated shell
      await loadDatabase();
      await renderAllViews();
      if (canUserAccessModule('applications') && !isSuperAdminRole(appState.userRole)) loadPendingAdmissions().catch(() => {});
      showToast(`Signed in as ${data.user.username} (${data.user.role.toUpperCase()})`);
      return true;
    } else {
      if (loginErr) { loginErr.textContent = (data && data.error) || 'Invalid username or password.'; loginErr.classList.remove('hidden'); }
      return false;
    }
  } catch (err) {
    if (loginErr) { loginErr.textContent = 'Network error connecting to server.'; loginErr.classList.remove('hidden'); }
    return false;
  } finally {
    _loginInFlight = false;
    if (btn) btn.disabled = false;
  }
}

window.handleLoginSubmit = async function (e) {
  if (e && e.preventDefault) e.preventDefault();
  return performLogin(
    document.getElementById('login-username')?.value || '',
    document.getElementById('login-password')?.value || '',
    document.getElementById('login-mfa-code')?.value || ''
  );
};
window.doLogin = performLogin;

function setupAuthHandlers() {
  document.getElementById('login-form')?.addEventListener('submit', window.handleLoginSubmit);
  const rememberEl = document.getElementById('login-remember');
  if (rememberEl) {
    try { rememberEl.checked = localStorage.getItem('oxyfit_remember') !== '0'; } catch (e) { rememberEl.checked = true; }
  }
  document.getElementById('btn-toggle-login-password')?.addEventListener('click', () => {
    const input = document.getElementById('login-password');
    const icon = document.getElementById('icon-toggle-login-password');
    const btn = document.getElementById('btn-toggle-login-password');
    if (!input) return;
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    if (icon) icon.textContent = show ? 'visibility_off' : 'visibility';
    if (btn) {
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      btn.title = show ? 'Hide password' : 'Show password';
    }
  });
}

// ==========================================
// SELF-SERVICE PASSWORD RESET (forgot-password request + ?reset_token= completion)
// ==========================================
function showLoginFormPanel() {
  document.getElementById('login-form')?.classList.remove('hidden');
  document.getElementById('login-forgot-panel')?.classList.add('hidden');
  document.getElementById('login-reset-panel')?.classList.add('hidden');
}

async function refreshForgotCaptcha() {
  try {
    const res = await fetch(getApiUrl('/api/public/captcha'), { credentials: 'same-origin', cache: 'no-store' });
    const data = await res.json().catch(() => ({}));
    const tok = document.getElementById('forgot-captcha-token');
    const q = document.getElementById('forgot-captcha-question');
    const ans = document.getElementById('forgot-captcha-answer');
    if (tok) tok.value = data.captchaToken || data.token || '';
    if (q) q.textContent = data.question ? `(${data.question})` : '';
    if (ans) ans.value = '';
  } catch (e) {
    const q = document.getElementById('forgot-captcha-question');
    if (q) q.textContent = '(unavailable — retry)';
  }
}

window.openForgotPasswordPanel = function () {
  const loginErr = document.getElementById('login-error');
  if (loginErr) loginErr.classList.add('hidden');
  document.getElementById('login-form')?.classList.add('hidden');
  document.getElementById('login-reset-panel')?.classList.add('hidden');
  const panel = document.getElementById('login-forgot-panel');
  if (panel) panel.classList.remove('hidden');
  document.getElementById('login-forgot-error')?.classList.add('hidden');
  document.getElementById('login-forgot-success')?.classList.add('hidden');
  const ident = document.getElementById('forgot-identifier');
  if (ident) { ident.value = ''; ident.focus(); }
  refreshForgotCaptcha();
};

window.openResetTokenPanel = function (token) {
  const val = String(token || '').trim();
  if (!val) return;
  document.getElementById('login-error')?.classList.add('hidden');
  document.getElementById('login-reset-success')?.classList.add('hidden');
  document.getElementById('login-form')?.classList.add('hidden');
  document.getElementById('login-forgot-panel')?.classList.add('hidden');
  const panel = document.getElementById('login-reset-panel');
  if (panel) panel.classList.remove('hidden');
  document.getElementById('reset-token-value').value = val;
  document.getElementById('reset-token-form')?.classList.remove('hidden');
  document.getElementById('btn-reset-back')?.classList.remove('hidden');
  document.getElementById('login-reset-panel-error')?.classList.add('hidden');
  document.getElementById('login-reset-panel-success')?.classList.add('hidden');
  const np = document.getElementById('reset-new-password');
  const cp = document.getElementById('reset-confirm-password');
  if (np) np.value = '';
  if (cp) cp.value = '';
  if (np) np.focus();
};

function setupPasswordResetHandlers() {
  document.getElementById('link-forgot-password')?.addEventListener('click', () => window.openForgotPasswordPanel());
  document.getElementById('btn-forgot-back')?.addEventListener('click', () => showLoginFormPanel());
  document.getElementById('btn-reset-back')?.addEventListener('click', () => showLoginFormPanel());

  document.getElementById('btn-forgot-captcha-refresh')?.addEventListener('click', () => refreshForgotCaptcha());
  document.getElementById('forgot-password-form')?.addEventListener('submit', async (e) => {
    if (e && e.preventDefault) e.preventDefault();
    const errEl = document.getElementById('login-forgot-error');
    const okEl = document.getElementById('login-forgot-success');
    const btn = document.getElementById('btn-forgot-submit');
    const input = document.getElementById('forgot-identifier');
    const identifier = String(input?.value || '').trim();
    const captchaToken = String(document.getElementById('forgot-captcha-token')?.value || '').trim();
    const captchaAnswer = String(document.getElementById('forgot-captcha-answer')?.value || '').trim();
    errEl?.classList.add('hidden');
    okEl?.classList.add('hidden');
    if (!identifier) {
      if (errEl) { errEl.textContent = 'Please enter your username or email address.'; errEl.classList.remove('hidden'); }
      return;
    }
    if (!captchaToken || captchaAnswer === '') {
      if (errEl) { errEl.textContent = 'Please complete the security check.'; errEl.classList.remove('hidden'); }
      return;
    }
    if (btn) btn.disabled = true;
    try {
      const res = await fetch(getApiUrl('/api/auth/request-reset'), {
        method: 'POST',
        headers: withCsrfHeaders({ 'Content-Type': 'application/json' }),
        credentials: 'same-origin',
        body: JSON.stringify({ identifier, captchaToken, captchaAnswer })
      });
      const data = await res.json().catch(() => null);
      if (res.ok && data && data.success) {
        if (okEl) {
          okEl.textContent = data.message || 'If an account with that information exists and has a valid email on file, a password reset link has been sent.';
          okEl.classList.remove('hidden');
        }
        if (input) input.value = '';
        refreshForgotCaptcha();
      } else {
        if (errEl) { errEl.textContent = (data && data.error) || 'Unable to send reset link. Please try again.'; errEl.classList.remove('hidden'); }
        refreshForgotCaptcha();
      }
    } catch (err) {
      if (errEl) { errEl.textContent = 'Network error connecting to server.'; errEl.classList.remove('hidden'); }
      refreshForgotCaptcha();
    } finally {
      if (btn) btn.disabled = false;
    }
  });

  document.getElementById('reset-token-form')?.addEventListener('submit', async (e) => {
    if (e && e.preventDefault) e.preventDefault();
    const errEl = document.getElementById('login-reset-panel-error');
    const okEl = document.getElementById('login-reset-panel-success');
    const btn = document.getElementById('btn-reset-token-submit');
    const token = String(document.getElementById('reset-token-value')?.value || '').trim();
    const newPass = String(document.getElementById('reset-new-password')?.value || '');
    const confirmPass = String(document.getElementById('reset-confirm-password')?.value || '');
    errEl?.classList.add('hidden');
    okEl?.classList.add('hidden');
    if (!token) {
      if (errEl) { errEl.textContent = 'Reset token is missing. Please open the link from your email again.'; errEl.classList.remove('hidden'); }
      return;
    }
    if (newPass.length < 6) {
      if (errEl) { errEl.textContent = 'Password must be at least 6 characters long.'; errEl.classList.remove('hidden'); }
      return;
    }
    if (newPass !== confirmPass) {
      if (errEl) { errEl.textContent = 'Passwords do not match.'; errEl.classList.remove('hidden'); }
      return;
    }
    if (btn) btn.disabled = true;
    try {
      const res = await fetch(getApiUrl('/api/auth/reset-password'), {
        method: 'POST',
        headers: withCsrfHeaders({ 'Content-Type': 'application/json' }),
        credentials: 'same-origin',
        body: JSON.stringify({ token, newPassword: newPass, confirmPassword: confirmPass })
      });
      const data = await res.json().catch(() => null);
      if (res.ok && data && data.success) {
        if (okEl) { okEl.textContent = data.message || 'Password updated successfully. You can now sign in.'; okEl.classList.remove('hidden'); }
        document.getElementById('reset-token-form')?.classList.add('hidden');
        document.getElementById('btn-reset-back')?.classList.add('hidden');
        const np = document.getElementById('reset-new-password');
        const cp = document.getElementById('reset-confirm-password');
        if (np) np.value = '';
        if (cp) cp.value = '';
        const loginOk = document.getElementById('login-reset-success');
        if (loginOk) { loginOk.textContent = data.message || 'Password updated successfully. You can now sign in.'; }
        setTimeout(() => {
          if (!appState.isAuthenticated) {
            showLoginFormPanel();
            if (loginOk) loginOk.classList.remove('hidden');
            const u = document.getElementById('login-username');
            if (u) u.focus();
          }
        }, 2200);
      } else {
        if (errEl) { errEl.textContent = (data && data.error) || 'Unable to reset password. Please try again.'; errEl.classList.remove('hidden'); }
      }
    } catch (err) {
      if (errEl) { errEl.textContent = 'Network error connecting to server.'; errEl.classList.remove('hidden'); }
    } finally {
      if (btn) btn.disabled = false;
    }
  });
}

// ==========================================
// GOOGLE SIGN-IN (OAuth) — start button + ?google_code= exchange at boot
// ==========================================
function setupGoogleAuthHandlers() {
  const loginErrEl = () => document.getElementById('login-error');
  const showLoginError = (msg) => { const el = loginErrEl(); if (el && msg) { el.textContent = msg; el.classList.remove('hidden'); } };

  document.getElementById('btn-google-login')?.addEventListener('click', async () => {
    loginErrEl()?.classList.add('hidden');
    try {
      const res = await fetch(getApiUrl('/api/auth/google/start'), { credentials: 'same-origin' });
      const data = await res.json().catch(() => null);
      if (res.ok && data && data.authUrl) {
        window.location.href = data.authUrl;
        return;
      }
      showLoginError((data && data.error) || 'Google sign-in is not available right now.');
    } catch (e) {
      showLoginError('Network error connecting to Google sign-in.');
    }
  });

  document.getElementById('btn-oidc-login')?.addEventListener('click', async () => {
    loginErrEl()?.classList.add('hidden');
    try {
      const res = await fetch(getApiUrl('/api/auth/oidc/start'), { credentials: 'same-origin' });
      const data = await res.json().catch(() => null);
      if (res.ok && data && data.authUrl) {
        window.location.href = data.authUrl;
        return;
      }
      showLoginError((data && data.error) || 'OIDC sign-in is not available right now.');
    } catch (e) {
      showLoginError('Network error connecting to OIDC sign-in.');
    }
  });

  // Handle the return from the Google OAuth callback: /?google_code=... or ?google_error=...
  try {
    const params = new URLSearchParams(window.location.search || '');
    const googleErr = params.get('google_error');
    const googleCode = params.get('google_code');
    const googleSignup = params.get('google_signup');

    if (googleErr) {
      showLoginError(decodeURIComponent(googleErr));
      showLoginScreen();
    }

    if (googleSignup) {
      const hasStoredSession = !!(localStorage.getItem('oxyfit_token') || sessionStorage.getItem('oxyfit_token'));
      const stripGoogleParams = () => {
        const clean = new URLSearchParams(window.location.search);
        clean.delete('google_code');
        clean.delete('google_error');
        clean.delete('google_signup');
        const cleanUrl = window.location.pathname + (clean.toString() ? '?' + clean : '');
        window.history.replaceState(null, '', cleanUrl);
      };
      if (hasStoredSession || appState.isAuthenticated) {
        stripGoogleParams();
      } else {
        showLoginScreen();
        (async () => {
          const proceed = await showCustomConfirm({
            title: 'Sign Up to Continue',
            message: 'No account is linked to this Google email. Would you like to create a Member (end user) account and continue?',
            confirmText: 'Sign Up & Continue',
            cancelText: 'Cancel',
            type: 'confirm'
          });
          if (!proceed) {
            stripGoogleParams();
            return;
          }
          let ok = false;
          let msg = '';
          let suData = null;
          try {
            const res = await fetch(getApiUrl('/api/auth/google/signup'), {
              method: 'POST',
              headers: withCsrfHeaders({ 'Content-Type': 'application/json' }),
              credentials: 'same-origin',
              body: JSON.stringify({ code: googleSignup })
            });
            suData = await res.json().catch(() => null);
            if (res.ok && suData && suData.success && suData.token && suData.user) {
              ok = true;
            } else {
              msg = (suData && suData.error) || 'Unable to create your account. Please try again.';
            }
          } catch (e) {
            msg = 'Network error creating your account.';
          }
          if (ok) {
            stripGoogleParams();
            const entered = finishLoginAndEnterApp(suData.user, suData.token, true);
            if (!entered) return;
            await loadDatabase();
            await renderAllViews();
            if (typeof window.showCustomAlert === 'function') {
              window.showCustomAlert({
                title: suData.autoSignedUp === false ? 'Signed In' : 'Welcome to OxyFit',
                message: suData.message || 'Your Member account is ready.',
                type: 'success'
              });
            }
          } else {
            stripGoogleParams();
            showLoginScreen();
            showLoginError(msg);
          }
        })();
      }
    }

    if (googleCode) {
      // Guard: if a session token is already stored (localStorage/sessionStorage),
      // skip the Google exchange and let the normal checkAuth() flow (run later in
      // init) be the source of truth. The google_code param on this URL was almost
      // certainly already consumed (single-use 60s marker), so re-exchanging it
      // here would fail and wrongly bounce a valid stored user back to the login
      // screen.
      const hasStoredSession = !!(localStorage.getItem('oxyfit_token') || sessionStorage.getItem('oxyfit_token'));
      if (hasStoredSession || appState.isAuthenticated) {
        const clean = new URLSearchParams(window.location.search);
        clean.delete('google_code');
        clean.delete('google_error');
        clean.delete('google_signup');
        const cleanUrl = window.location.pathname + (clean.toString() ? '?' + clean : '');
        window.history.replaceState(null, '', cleanUrl);
      } else {
      const clean = new URLSearchParams(window.location.search);
      const code = clean.get('google_code') || googleCode;
      clean.delete('google_code');
      clean.delete('google_error');
      clean.delete('google_signup');
      const cleanUrl = window.location.pathname + (clean.toString() ? '?' + clean : '');

      (async () => {
        let ok = false;
        let msg = '';
        let exData = null;
        try {
          const res = await fetch(getApiUrl('/api/auth/google/exchange'), {
            method: 'POST',
            headers: withCsrfHeaders({ 'Content-Type': 'application/json' }),
            credentials: 'same-origin',
            cache: 'no-store',
            body: JSON.stringify({ code })
          });
          exData = await res.json().catch(() => null);
          if (res.ok && exData && exData.success && exData.token && exData.user) {
            ok = true;
          } else {
            msg = (exData && exData.error) || 'Google sign-in did not complete. Please try again.';
          }
        } catch (e) {
          msg = 'Network error completing Google sign-in.';
        }
        if (ok) {
          if (!hasServerDashboardShell()) {
            storeSessionTokenForReload(exData.user, exData.token);
            try { sessionStorage.removeItem('oxyfit_last_logout_reason'); } catch (e) {}
            window.location.replace(appPath());
            return;
          }
          window.history.replaceState(null, '', cleanUrl);
          applyAuthenticatedSession(exData.user, exData.token, true);
          await loadDatabase();
          await renderAllViews();
        } else {
          window.history.replaceState(null, '', cleanUrl);
          showLoginScreen();
          showLoginError(msg);
        }
      })();
      } // else (!hasStoredSession)
    }
  } catch (e) {
    console.warn('[Google Auth Boot]', e);
  }

  // Handle generic OIDC return: /?oidc_code=... or ?oidc_error=...
  try {
    const params = new URLSearchParams(window.location.search || '');
    const oidcErr = params.get('oidc_error');
    const oidcCode = params.get('oidc_code');
    if (oidcErr) {
      showLoginError(decodeURIComponent(oidcErr) === 'invalid_state'
        ? 'OIDC sign-in could not be verified. Please try again.'
        : ('OIDC sign-in failed: ' + decodeURIComponent(oidcErr)));
      showLoginScreen();
      const clean = new URLSearchParams(window.location.search);
      clean.delete('oidc_error');
      clean.delete('oidc_code');
      window.history.replaceState(null, '', window.location.pathname + (clean.toString() ? '?' + clean : ''));
    }
    if (oidcCode) {
      const hasStoredSession = !!(localStorage.getItem('oxyfit_token') || sessionStorage.getItem('oxyfit_token'));
      const clean = new URLSearchParams(window.location.search);
      clean.delete('oidc_code');
      clean.delete('oidc_error');
      const cleanUrl = window.location.pathname + (clean.toString() ? '?' + clean : '');
      if (hasStoredSession || appState.isAuthenticated) {
        window.history.replaceState(null, '', cleanUrl);
      } else {
        (async () => {
          let ok = false;
          let msg = '';
          let exData = null;
          try {
            const res = await fetch(getApiUrl('/api/auth/oidc/exchange'), {
              method: 'POST',
              headers: withCsrfHeaders({ 'Content-Type': 'application/json' }),
              credentials: 'same-origin',
              cache: 'no-store',
              body: JSON.stringify({ code: oidcCode })
            });
            exData = await res.json().catch(() => null);
            if (res.ok && exData && exData.success && exData.token && exData.user) {
              ok = true;
            } else {
              msg = (exData && exData.error) || 'OIDC sign-in did not complete. Please try again.';
            }
          } catch (e) {
            msg = 'Network error completing OIDC sign-in.';
          }
          if (ok) {
            if (!hasServerDashboardShell()) {
              storeSessionTokenForReload(exData.user, exData.token);
              try { sessionStorage.removeItem('oxyfit_last_logout_reason'); } catch (e) {}
              window.location.replace(appPath());
              return;
            }
            window.history.replaceState(null, '', cleanUrl);
            applyAuthenticatedSession(exData.user, exData.token, true);
            await loadDatabase();
            await renderAllViews();
          } else {
            window.history.replaceState(null, '', cleanUrl);
            showLoginScreen();
            showLoginError(msg);
          }
        })();
      }
    }
  } catch (e) {
    console.warn('[OIDC Auth Boot]', e);
  }
}

window.triggerLogout = async function (isInactivity = false) {
  if (!isInactivity) {
    document.getElementById('admin-profile-dropdown')?.classList.add('hidden');
    const ok = await showCustomConfirm({ title: 'Sign Out', message: 'Are you sure you want to sign out of your account?', confirmText: 'Sign Out', type: 'warning' });
    if (!ok) return;
  }
  if (typeof stopMemberUpiStatusPolling === 'function') stopMemberUpiStatusPolling();
  if (inactivityTimer) clearTimeout(inactivityTimer);
  document.querySelectorAll('.modal-backdrop-container').forEach(m => m.classList.add('hidden'));
  document.getElementById('admin-profile-dropdown')?.classList.add('hidden');
  try {
    const revoke = clearSessionStore(isInactivity ? 'inactivity' : 'logout');
    if (revoke && typeof revoke.then === 'function') {
      await Promise.race([revoke, new Promise(res => setTimeout(res, 1200))]);
    }
  } catch (e) {}
  if (hasServerDashboardShell()) {
    // Full document navigation to the server-rendered login shell: the authenticated
    // DOM is discarded and cannot be restored from history or the back/forward cache.
    try {
      sessionStorage.setItem('oxyfit_last_logout_reason', isInactivity ? 'inactivity' : 'logout');
      sessionStorage.setItem('oxyfit_reauth_guard', '1');
    } catch (e) {}
    window.location.replace(appPath());
    return;
  }
  if (window.history && window.history.pushState) window.history.pushState(null, '', '#login');
  const alertEl = document.getElementById('inactivity-logout-alert');
  if (alertEl) {
    if (isInactivity) {
      applyAuthNoticeToLoginShell('inactivity');
    } else {
      alertEl.classList.add('hidden');
    }
  }
  showLoginScreen();
  showToast(isInactivity ? 'Your session expired due to inactivity. Please sign in again.' : 'Signed out.');
};

function updateHeaderUserInfo() {
  const user = appState.currentUser;
  if (!user) return;
  const rawRole = normalizeRoleKey(user.role || appState.userRole || 'viewer') || 'viewer';
  const displayRole = roleDisplayLabel(rawRole);
  const badgeClassRole = isSuperAdminRole(rawRole) ? 'root' : (isMemberPortalRole(rawRole) ? 'member' : normalizeRoleKey(rawRole));
  const hName = document.getElementById('header-user-display');
  if (hName) { hName.textContent = user.username || user.name; hName.title = `${user.name || user.username || ''} — ${displayRole}`; }
  const rBadge = document.getElementById('header-role-badge');
  if (rBadge) { rBadge.textContent = displayRole; rBadge.className = `role-badge role-${badgeClassRole}`; rBadge.title = `Assigned Role: ${displayRole}`; }
  const dName = document.getElementById('dropdown-user-name');
  if (dName) dName.textContent = user.name || user.username;
  const dEmail = document.getElementById('dropdown-user-email');
  if (dEmail) dEmail.textContent = user.email || '';
  const dBadge = document.getElementById('dropdown-user-role-badge');
  if (dBadge) { dBadge.textContent = displayRole; dBadge.className = `role-badge role-${badgeClassRole}`; }
}

function applyRolePermissions() {
  const role = appState.userRole;
  const isRoot = isSuperAdminRole(role);
  const isTenantAdm = isTenantAdminRole(role);
  const isMember = isMemberPortalRole(role);
  applyBusinessCategoryUi();

  const opsNav = document.getElementById('operational-sidebar-nav');
  const adminSec = document.getElementById('administrative-sidebar-section');
  const memberNav = document.getElementById('member-sidebar-nav');
  const mobOpsNav = document.getElementById('mobile-ops-bottom-links');
  const mobAdminNav = document.getElementById('mobile-admin-bottom-links');
  const mobMemberNav = document.getElementById('mobile-member-bottom-links');

  document.getElementById('global-search-input')?.closest('.modern-search-wrapper')?.classList.toggle('hidden', isMember);
  document.getElementById('mobile-search-input')?.closest('.relative')?.classList.toggle('hidden', isMember);
  document.getElementById('header-branch-switcher')?.classList.toggle('hidden', isRoot || isMember);
  // Payslips disabled for Admin and Root
  document.getElementById('sp-tab-btn-payslips')?.classList.toggle('hidden', isRoot || isTenantAdm);
  document.getElementById('sp-btn-generate-payslip')?.classList.toggle('hidden', isRoot || isTenantAdm);
  // Root reviews bug reports in the Bug Tracker and no longer has a Report Bug option.
  // Every other authorised role (including members) keeps the reporting wizard.
  document.getElementById('sidebar-report-bug-btn')?.classList.toggle('hidden', isRoot);

  if (isMember) {
    opsNav?.classList.add('hidden');
    if (opsNav) opsNav.style.display = 'none';
    adminSec?.classList.add('hidden');
    if (adminSec) adminSec.style.display = 'none';
    memberNav?.classList.remove('hidden');
    if (memberNav) memberNav.style.display = 'block';
    mobOpsNav?.classList.add('hidden');
    mobAdminNav?.classList.add('hidden');
    mobMemberNav?.classList.remove('hidden');
    if (mobMemberNav) mobMemberNav.style.display = 'flex';
    document.getElementById('bottom-manager-users-box')?.classList.add('hidden');
    document.getElementById('header-admissions-btn')?.classList.add('hidden');
    document.getElementById('mobile-admissions-btn')?.classList.add('hidden');
    document.getElementById('usr-institution-wrapper')?.classList.add('hidden');
    refreshMobileMoreSheet();
    return;
  }

  memberNav?.classList.add('hidden');
  if (memberNav) memberNav.style.display = 'none';
  mobMemberNav?.classList.add('hidden');
  if (mobMemberNav) mobMemberNav.style.display = 'none';

  if (isRoot || isTenantAdm) {
    // Both Root and Admin are deeply isolated to System Administration (Operations Console completely hidden)
    opsNav?.classList.add('hidden');
    if (opsNav) opsNav.style.display = 'none';
    adminSec?.classList.remove('hidden');
    if (adminSec) adminSec.style.display = 'block';
    document.querySelectorAll('.root-only-nav').forEach(el => {
      if (el.classList.contains('admin-tab-area')) return;
      el.classList.toggle('hidden', !isRoot);
    });
    mobOpsNav?.classList.add('hidden');
    if (mobOpsNav) mobOpsNav.style.display = 'none';
    mobAdminNav?.classList.remove('hidden');
    if (mobAdminNav) mobAdminNav.style.display = '';
    document.getElementById('bottom-manager-users-box')?.classList.add('hidden');
    document.getElementById('header-admissions-btn')?.classList.add('hidden');
    document.getElementById('mobile-admissions-btn')?.classList.add('hidden');
    document.getElementById('usr-institution-wrapper')?.classList.toggle('hidden', !isRoot);
  } else {
    // Operational roles see Operations Console; System Administration hidden (except RBAC / Member Approvals when permitted)
    opsNav?.classList.remove('hidden');
    if (opsNav) opsNav.style.display = 'block';
    const mgrRbac = canUserAccessModule('rbac', 'manage');
    // NOTE: tenant "admin" role is handled by the tenant-admin branch above. Operational roles
    // here are global_manager / branch_manager / receptionist (plus instructor / viewer).
    const canApprovals = isMemberApprovalManagerRole(role) && role !== 'admin';
    const showAdminSide = mgrRbac || canApprovals;
    adminSec?.classList.toggle('hidden', !showAdminSide);
    if (adminSec) {
      adminSec.style.display = showAdminSide ? 'block' : 'none';
      if (showAdminSide) {
        adminSec.querySelectorAll('[data-tab]').forEach(el => {
          const sec = el.getAttribute('data-admin-sec');
          const permitted = (sec === 'rbac' && mgrRbac) || (sec === 'approvals' && canApprovals);
          el.classList.toggle('hidden', !permitted);
        });
      }
    }
    document.querySelectorAll('.root-only-nav').forEach(el => el.classList.add('hidden'));
    mobOpsNav?.classList.remove('hidden');
    if (mobOpsNav) mobOpsNav.style.display = '';
    mobAdminNav?.classList.add('hidden');
    if (mobAdminNav) mobAdminNav.style.display = 'none';
    document.getElementById('bottom-manager-users-box')?.classList.toggle('hidden', !canUserAccessModule('users', 'view'));
    document.getElementById('usr-institution-wrapper')?.classList.add('hidden');
  }

  // Toggle navigation links on every surface (sidebar + mobile bottom bar) using the same RBAC rules.
  const hideOpsControls = isRoot || isTenantAdm;
  document.querySelectorAll('#operational-sidebar-nav [data-tab], #mobile-ops-bottom-links [data-tab]').forEach(el => {
    const tab = el.getAttribute('data-mob-tab') || el.getAttribute('data-tab');
    el.classList.toggle('hidden', hideOpsControls || !isTabAllowedForRole(tab, role) || !isTabModuleEnabled(tab));
  });
  document.querySelectorAll('#mobile-admin-bottom-links [data-tab]').forEach(el => {
    const lt = el.getAttribute('data-tab');
    const ls = el.getAttribute('data-admin-sec');
    el.classList.toggle('hidden', !isTabAllowedForRole(lt, role, ls));
  });
  // Operational roles already reach CRM from their own menu.
  if (!hideOpsControls) document.getElementById('nav-admin-enquiries-link')?.classList.add('hidden');

  const canWriteStudents = !hideOpsControls && canUserAccessModule('students', 'create');
  const canWriteFinance = !hideOpsControls && canUserAccessModule('financials', 'create');
  document.querySelectorAll('.open-add-student-modal').forEach(b => b.classList.toggle('hidden', !canWriteStudents));
  document.querySelectorAll('.open-record-payment-modal').forEach(b => b.classList.toggle('hidden', !canWriteFinance));

  // Gate every write action button by explicit data-perm="module:action" (or role fallback).
  document.querySelectorAll('.action-btn-write').forEach(el => {
    if (el.id === 'btn-add-schedule-slot') return; // managed by renderTrainingSchedule()
    const isRootOnly = el.classList.contains('root-only-nav');
    const perm = (el.getAttribute('data-perm') || '').trim();
    let allowed;
    if (isRoot || isTenantAdm) {
      allowed = isRootOnly ? isRoot : true;
    } else {
      allowed = !isRootOnly && (perm
        ? canUserAccessModule(perm.split(':')[0], perm.split(':')[1] || 'create')
        : role !== 'viewer');
    }
    el.classList.toggle('hidden', !allowed);
  });

  // Hide empty sidebar section labels (no visible links after RBAC filtering).
  document.querySelectorAll('#operational-sidebar-nav, #administrative-sidebar-section').forEach(nav => {
    nav.querySelectorAll('.sidebar-section-label').forEach(label => {
      let sib = label.nextElementSibling;
      let any = false;
      while (sib && !sib.classList.contains('sidebar-section-label')) {
        if (sib.matches('a,div') && !sib.classList.contains('hidden') && sib.style.display !== 'none') {
          if (sib.matches('a') || sib.querySelector('a:not(.hidden)')) any = true;
        }
        sib = sib.nextElementSibling;
      }
      label.classList.toggle('hidden', !any);
    });
  });

  applyStandardPageHeaders();
  capMobileBottomNav();
  refreshMobileMoreSheet();
  // Keep tablet collapse tooltips in sync after permission changes.
  const sidebar = document.getElementById('desktop-sidebar');
  if (sidebar?.classList.contains('sidebar-collapsed')) applySidebarCollapsed(true);
}

/** One header pattern for every operational page: icon, title, subtitle, actions (Enquiries & CRM style). */
const PAGE_HEADERS = {
  'admin-dashboard': { icon: 'analytics', color: 'text-red-600', title: 'Administration Overview', sub: 'Organisation health, members, revenue and activity at a glance' },
  dashboard: { icon: 'dashboard', color: 'text-red-600', title: 'Dashboard', sub: "Today's attendance, dues and activity for your branches" },
  attendance: { icon: 'event_available', color: 'text-emerald-600', title: 'Attendance', sub: 'Mark and review daily attendance', attendanceTabs: true },
  'staff-attendance': { icon: 'event_available', color: 'text-emerald-600', title: 'Attendance', sub: 'Staff check-ins for the selected date', attendanceTabs: true },
  kiosk: { icon: 'qr_code_scanner', color: 'text-red-600', title: 'QR Attendance Scan', sub: 'Scan a QR code or enter an ID to log attendance' },
  schedule: { icon: 'calendar_month', color: 'text-blue-600', title: 'Training Schedule', sub: 'Weekly sessions, timings and instructors' },
  directory: { icon: 'groups', color: 'text-blue-600', title: 'Member Directory', term: 'member', tpl: '{term} Directory', sub: 'Search, register and manage member records' },
  financials: { icon: 'account_balance_wallet', color: 'text-emerald-600', title: 'Finance, Ledger & Expenses', sub: 'Collections, dues, expenses and net position' },
  branches: { icon: 'apartment', color: 'text-teal-600', title: 'Branch Management', sub: 'Branches, contacts and the default branch' },
  'manager-users': { icon: 'badge', color: 'text-blue-600', title: 'Staff Directory', sub: 'Staff accounts, roles and access' },
  'belt-exam': { icon: 'folder_copy', color: 'text-amber-600', title: 'Applications Console', sub: 'Review admission and exam applications' },
  support: { icon: 'support_agent', color: 'text-indigo-600', title: 'Support Tickets', sub: 'Track and resolve member and staff requests' },
};

function applyStandardPageHeaders() {
  standardizeAdminSections();
  const role = appState.userRole;
  const bothAttendance = isTabAllowedForRole('attendance', role) && isTabAllowedForRole('staff-attendance', role);
  Object.entries(PAGE_HEADERS).forEach(([tab, meta]) => {
    const view = document.getElementById(`view-${tab}`);
    if (!view) return;
    let header = view.querySelector(':scope > .oxy-page-header');
    if (!header) {
      header = document.createElement('div');
      header.className = 'oxy-page-header';
      const termAttrs = meta.term ? ` data-term="${meta.term}" data-term-tpl="${escHtml(meta.tpl)}"` : '';
      header.innerHTML = `<div class="min-w-0">
          <h2 class="oxy-page-title text-base font-semibold text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined ${meta.color}">${meta.icon}</span><span${termAttrs}>${escHtml(meta.term ? meta.tpl.replace('{term}', tTerm(meta.term, 'Member')) : meta.title)}</span></h2>
          <p class="oxy-page-sub text-xs text-slate-500">${escHtml(meta.sub)}</p>
        </div>
        <div class="oxy-page-header-actions"></div>`;
      const actions = header.querySelector('.oxy-page-header-actions');
      const first = view.firstElementChild;
      if (first && first.matches('div.justify-end')) {
        while (first.firstChild) actions.appendChild(first.firstChild);
        first.remove();
      }
      if (meta.attendanceTabs) {
        const seg = document.createElement('div');
        seg.className = 'oxy-seg attendance-switch';
        seg.setAttribute('role', 'tablist');
        seg.innerHTML = `<button type="button" role="tab" data-att="attendance" aria-selected="${tab === 'attendance'}">${escHtml(tTerm('member_plural', 'Members'))}</button><button type="button" role="tab" data-att="staff-attendance" aria-selected="${tab === 'staff-attendance'}">Staff</button>`;
        seg.addEventListener('click', (e) => {
          const b = e.target.closest('[data-att]');
          if (b && b.dataset.att !== appState.activeTab) switchTab(b.dataset.att);
        });
        actions.prepend(seg);
      }
      view.prepend(header);
    }
    header.querySelector('.attendance-switch')?.classList.toggle('hidden', !bothAttendance);
  });
  // One Attendance menu entry covers members and staff when the user can see both.
  document.getElementById('nav-staff-attendance-link')?.classList.toggle('nav-merged', bothAttendance);
}

/** Settings sections use the same chrome as Enquiries & CRM: page header on the canvas, content in one card. */
function standardizeAdminSections() {
  document.querySelectorAll('#view-admin-settings .admin-tab-area:not(.oxy-sec)').forEach(area => {
    const head = area.firstElementChild;
    if (!head || !head.querySelector('h3')) return;
    area.classList.add('oxy-sec');
    head.classList.remove('border-b', 'border-slate-100', 'pb-3');
    head.classList.add('oxy-page-header', 'oxy-sec-header');
    const h3 = head.querySelector('h3');
    h3?.classList.add('oxy-page-title');
    if (h3 && h3.parentElement === head) {
      const group = document.createElement('div');
      group.className = 'min-w-0';
      head.insertBefore(group, h3);
      group.appendChild(h3);
      while (group.nextElementSibling && group.nextElementSibling.tagName === 'P') group.appendChild(group.nextElementSibling);
    }
    const rest = [...area.children].slice(1);
    if (!rest.length) return;
    const body = document.createElement('div');
    body.className = 'oxy-sec-body';
    rest.forEach(el => body.appendChild(el));
    area.appendChild(body);
  });
}

/** Mobile bar shows the first four permitted destinations; everything else lives under More. */
const MOBILE_BOTTOM_NAV_SLOTS = 4;
function capMobileBottomNav() {
  ['mobile-ops-bottom-links', 'mobile-admin-bottom-links', 'mobile-member-bottom-links'].forEach(id => {
    let shown = 0;
    document.querySelectorAll(`#${id} > a`).forEach(link => {
      link.classList.remove('mob-nav-overflow');
      if (link.classList.contains('hidden')) return;
      shown += 1;
      if (shown > MOBILE_BOTTOM_NAV_SLOTS) link.classList.add('mob-nav-overflow');
    });
  });
}

function setupAdminProfileDropdown() {
  const btn = document.getElementById('admin-profile-btn');
  const drop = document.getElementById('admin-profile-dropdown');
  const setOpen = (open) => {
    if (!drop) return;
    drop.classList.toggle('hidden', !open);
    btn?.setAttribute('aria-expanded', open ? 'true' : 'false');
  };
  btn?.setAttribute('aria-haspopup', 'menu');
  btn?.setAttribute('aria-expanded', 'false');
  btn?.addEventListener('click', (e) => { e.stopPropagation(); setOpen(drop?.classList.contains('hidden')); });
  document.getElementById('mobile-profile-btn')?.addEventListener('click', openUserProfileModal);
  document.addEventListener('click', (e) => {
    if (drop && !drop.contains(e.target) && btn && !btn.contains(e.target)) setOpen(false);
  });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && drop && !drop.classList.contains('hidden')) setOpen(false); });
  document.getElementById('menu-view-profile')?.addEventListener('click', (e) => { e.preventDefault(); setOpen(false); openUserProfileModal(); });
  document.getElementById('menu-reset-password')?.addEventListener('click', (e) => { e.preventDefault(); setOpen(false); openResetPasswordModal(); });
}

function setupResetPasswordModal() {
  const modal = document.getElementById('reset-password-modal');
  const dismiss = () => {
    if (appState.currentUser?.mustChangePassword) return;
    closeSpecificModal(modal);
  };
  document.getElementById('close-reset-pass-modal')?.addEventListener('click', dismiss);
  document.getElementById('btn-cancel-reset-pass')?.addEventListener('click', dismiss);
  document.getElementById('reset-password-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const oldPass = document.getElementById('reset-old-pass').value;
    const newPass = document.getElementById('reset-new-pass').value;
    const confirmPass = document.getElementById('reset-confirm-pass').value;
    if (newPass !== confirmPass) {
      showLightbox({ title: 'Password Mismatch', message: 'New password and confirmation do not match.', type: 'warning' });
      return;
    }
    if (newPass.length < 6) {
      showLightbox({ title: 'Weak Password', message: 'Password must be at least 6 characters long.', type: 'warning' });
      return;
    }
    const res = await apiFetch('/api/auth/change-password', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ currentPassword: oldPass, newPassword: newPass })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      if (appState.currentUser) appState.currentUser.mustChangePassword = false;
      document.getElementById('close-reset-pass-modal')?.classList.remove('hidden');
      document.getElementById('btn-cancel-reset-pass')?.classList.remove('hidden');
      closeSpecificModal(modal);
      e.target.reset();
      showLightbox({ title: 'Password Updated', message: 'Your password has been updated securely.', type: 'success' });
    } else {
      showLightbox({ title: 'Error', message: data.error || 'Failed to update password.', type: 'error' });
    }
  });
}

function openResetPasswordModal() {
  document.getElementById('reset-password-form')?.reset();
  const forced = !!appState.currentUser?.mustChangePassword;
  document.getElementById('close-reset-pass-modal')?.classList.toggle('hidden', forced);
  document.getElementById('btn-cancel-reset-pass')?.classList.toggle('hidden', forced);
  pushModalStack('reset-password-modal');
}

function setupUserProfileModal() {
  document.getElementById('close-user-profile-modal')?.addEventListener('click', () => closeSpecificModal('user-profile-modal'));
  document.getElementById('btn-cancel-profile')?.addEventListener('click', () => closeSpecificModal('user-profile-modal'));
  document.getElementById('user-profile-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!appState.currentUser) return;
    const newName = document.getElementById('prof-input-name').value.trim();
    const newEmail = document.getElementById('prof-input-email').value.trim();
    await apiFetch('/api/staff', {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: appState.currentUser.id, name: newName, email: newEmail })
    });
    appState.currentUser.name = newName;
    appState.currentUser.email = newEmail;
    updateHeaderUserInfo();
    closeSpecificModal('user-profile-modal');
    showToast('Profile updated.');
  });
}

function openUserProfileModal() {
  const user = appState.currentUser;
  if (!user) return;
  document.getElementById('prof-display-name').textContent = user.name || user.username;
  document.getElementById('prof-display-username').textContent = `@${user.username}`;
  const rb = document.getElementById('prof-role-badge');
  const badgeCls = isSuperAdminRole(user.role) ? 'root' : (isMemberPortalRole(user.role) ? 'member' : normalizeRoleKey(user.role));
  if (rb) { rb.textContent = roleDisplayLabel(user.role); rb.className = `role-badge role-${badgeCls}`; }
  document.getElementById('prof-input-name').value = user.name || '';
  document.getElementById('prof-input-email').value = user.email || '';
  pushModalStack('user-profile-modal');
}

function handleManagerUserManagementClick() {
  if (isSuperAdminRole(appState.userRole)) { switchAdminSection('users'); return; }
  switchTab('manager-users');
}

// ==========================================
// ENTERPRISE LIGHTBOX MODAL SYSTEM
// ==========================================
let lightboxResolve = null;

function setupLightboxSystem() {
  document.getElementById('lb-btn-confirm')?.addEventListener('click', handleLightboxConfirm);
  document.getElementById('lb-btn-cancel')?.addEventListener('click', handleLightboxCancel);
  document.getElementById('lb-btn-close')?.addEventListener('click', handleLightboxCancel);
  window.alert = (msg) => showCustomAlert({ title: 'Notice', message: String(msg || ''), type: 'info' });
}

function handleLightboxCancel() {
  closeSpecificModal(document.getElementById('oxyfit-lightbox-modal'));
  if (lightboxResolve) { lightboxResolve(null); lightboxResolve = null; }
}

function closeLightbox() {
  handleLightboxCancel();
}

function handleLightboxConfirm() {
  const modal = document.getElementById('oxyfit-lightbox-modal');
  const fieldsContainer = document.getElementById('lb-fields-container');
  const errorBox = document.getElementById('lb-error-box');
  if (fieldsContainer && !fieldsContainer.classList.contains('hidden')) {
    const inputs = fieldsContainer.querySelectorAll('input, select, textarea');
    const resultObj = {};
    for (const input of inputs) {
      const val = input.value.trim();
      if (input.hasAttribute('required') && !val) {
        if (errorBox) { errorBox.textContent = `Please fill out required field: ${input.dataset.label || input.name}`; errorBox.classList.remove('hidden'); }
        return;
      }
      if (input.name) resultObj[input.name] = val;
    }
    errorBox?.classList.add('hidden');
    closeSpecificModal(modal);
    if (lightboxResolve) { lightboxResolve(resultObj); lightboxResolve = null; }
    return;
  }
  closeSpecificModal(modal);
  if (lightboxResolve) { lightboxResolve(true); lightboxResolve = null; }
}

window.showCustomAlert = (opts = {}) => showLightbox({ ...opts, type: opts.type || 'info', isPrompt: false });
window.showCustomConfirm = (opts = {}) => showLightbox({ ...opts, type: 'confirm', isPrompt: false });
window.showCustomPrompt = (opts = {}) => showLightbox({ ...opts, type: opts.type || 'prompt', isPrompt: true });

function showLightbox(opts = {}) {
  try { window.oxyStandardSaveDone?.(false); } catch (e) {}
  return new Promise((resolve) => {
    if (lightboxResolve) {
      const pending = lightboxResolve;
      lightboxResolve = null;
      try { pending(null); } catch (_) {}
    }
    lightboxResolve = resolve;
    const { title = 'System Message', message = '', html = '', type = 'info', confirmText = 'OK', cancelText = 'Cancel', fields = [], isPrompt = false, wide = false } = opts;
    const modal = document.getElementById('oxyfit-lightbox-modal');
    if (!modal) { resolve(null); return; }
    const hasForm = !!html || (isPrompt && fields.length > 0);
    document.getElementById('lb-title').textContent = title;
    const subEl = document.getElementById('lb-subtitle');
    const subtitle = String(opts.subtitle ?? (hasForm ? message : '')).replace(/:\s*$/, '');
    if (subEl) { subEl.textContent = subtitle || ''; subEl.classList.toggle('hidden', !subtitle); }
    const msgEl = document.getElementById('lb-message');
    if (msgEl) {
      msgEl.classList.toggle('lb-html', !!html);
      if (html) {
        msgEl.innerHTML = html;
      } else {
        msgEl.textContent = hasForm ? '' : message;
      }
      msgEl.classList.toggle('hidden', !html && (hasForm || !message));
    }
    document.getElementById('lb-confirm-text').textContent = confirmText;
    document.getElementById('lb-btn-cancel').textContent = cancelText;
    document.getElementById('lb-error-box')?.classList.add('hidden');
    const twoCol = isPrompt && fields.length >= 4;
    const panel = modal.querySelector('[data-lb-panel]');
    if (panel) {
      panel.classList.toggle('max-w-lg', !(wide || twoCol));
      panel.classList.toggle('max-w-2xl', !!(wide || twoCol));
    }

    const fc = document.getElementById('lb-fields-container');
    if (isPrompt && fields.length > 0 && fc) {
      const label = (f, id) => `<label for="${id}" class="font-semibold text-slate-700 block mb-1">${escHtml(f.label)}${f.required ? ' *' : ''}</label>`;
      fc.innerHTML = fields.map((f, i) => {
        const id = `lb-f-${i}`;
        const req = f.required ? 'required' : '';
        const span = (twoCol && (f.type === 'textarea' || f.full)) ? ' class="sm:col-span-2"' : '';
        const common = `id="${id}" name="${escHtml(f.name)}" data-label="${escHtml(f.label)}" ${req} class="w-full"`;
        if (f.type === 'select') {
          const optsHtml = (f.options || []).map(o => {
            const ov = typeof o === 'object' ? o.value : o;
            const ol = typeof o === 'object' ? o.label : o;
            return `<option value="${escHtml(ov)}" ${String(ov) === String(f.value) ? 'selected' : ''}>${escHtml(ol)}</option>`;
          }).join('');
          return `<div${span}>${label(f, id)}<select ${common}>${optsHtml}</select></div>`;
        }
        if (f.type === 'textarea') {
          return `<div${span}>${label(f, id)}<textarea ${common} rows="3" placeholder="${escHtml(f.placeholder || '')}">${escHtml(f.value || '')}</textarea></div>`;
        }
        return `<div${span}>${label(f, id)}<input type="${escHtml(f.type || 'text')}" ${common} value="${escHtml(f.value || '')}" placeholder="${escHtml(f.placeholder || '')}" /></div>`;
      }).join('');
      fc.classList.toggle('sm:grid-cols-2', twoCol);
      fc.classList.remove('hidden');
    } else if (fc) {
      fc.innerHTML = '';
      fc.classList.add('hidden');
    }

    _modalZSeq += 20;
    modal.style.zIndex = String(Math.max(1000, _modalZSeq + 200));
    document.getElementById('lb-btn-cancel')?.classList.toggle('hidden', type !== 'confirm' && !isPrompt && !html);
    const iconEl = document.getElementById('lb-icon');
    const iconBox = document.getElementById('lb-icon-box');
    const confirmBtn = document.getElementById('lb-btn-confirm');
    const styles = {
      warning: ['warning', 'text-amber-600', 'oxy-btn-warning'],
      success: ['check_circle', 'text-emerald-600', 'oxy-btn-success'],
      error: ['error', 'text-red-600', 'oxy-btn-primary'],
      confirm: ['help', 'text-red-600', 'oxy-btn-primary'],
      prompt: ['edit_note', 'text-red-600', 'oxy-btn-primary'],
      info: ['info', 'text-red-600', 'oxy-btn-primary']
    };
    const [ic, ib, cb] = styles[type] || styles.info;
    if (iconEl) iconEl.textContent = opts.icon || ic;
    if (iconBox) iconBox.className = `oxy-modal-icon ${ib}`;
    if (confirmBtn) confirmBtn.className = `oxy-btn ${opts.danger ? 'oxy-btn-danger' : cb}`;

    // Content that brings its own form controls supplies its own submit/cancel buttons.
    const hideActions = opts.hideActions ?? /<form[\s>]/i.test(html);
    document.getElementById('lb-actions')?.classList.toggle('hidden', !!hideActions);

    pushModalStack(modal);
    modal.style.zIndex = String(Math.max(1000, _modalZSeq + 200));
    setTimeout(() => (fc?.querySelector('input, select, textarea') || msgEl?.querySelector('input, select, textarea') || document.getElementById('lb-btn-confirm'))?.focus(), 50);
  });
}

// ==========================================
// DATABASE LOAD & SAVE
// ==========================================
async function loadDatabase() {
  const token = localStorage.getItem('oxyfit_token') || sessionStorage.getItem('oxyfit_token');
  if (!token) return;
  setLoadingState(true);
  try {
    const branchParam = appState.activeBranchId || 'all';
    const { data, error } = await fetchWithRetry(`/api/db?branch=${encodeURIComponent(branchParam)}`);
    if (data) {
      hideDashboardError();
      applyLoadedData(data);
    } else if (error) {
      showDashboardError(`Failed to sync workspace data: ${error}`);
    }
  } finally {
    setLoadingState(false);
  }
}

function applyLoadedData(data) {
  if (data.supportTickets) appState.supportTickets = data.supportTickets;
  if (!data) return;
  if (data.config) appState.config = { ...appState.config, ...data.config };
  if (data.config?.terminology) appState.terminology = data.config.terminology;
  if (data.config?.currency) appState.currency = data.config.currency;
  if (data.config?.businessCategory) appState.businessCategory = data.config.businessCategory;
  if (data.currentUser) {
    appState.currentUser = data.currentUser;
    appState.userRole = String(data.currentUser.role || appState.userRole).toLowerCase();
  }
  appState.institutions = data.institutions || [];
  appState.branches = data.branches || [];
  appState.allBranches = data.allBranches || data.branches || [];
  appState.globalOverview = data.globalOverview || null;
  appState.schedules = data.schedules || [];
  if (data.idFormats) appState.idFormats = data.idFormats;
  appState.users = data.users || [];
  appState.students = data.students || [];
  appState.financials = data.financials || [];
  appState.financialLedger = data.financialLedger || [];
  appState.expenses = data.expenses || [];
  appState.vendors = data.vendors || [];
  appState.staffSalaries = data.staffSalaries || [];
  appState.attendance = data.attendance || [];
  appState.staffAttendance = data.staffAttendance || [];
  appState.pendingAdmissions = data.pendingAdmissions || [];
  appState.beltExams = data.beltExams || data.pendingBeltExams || [];
  appState.applicationForms = data.applicationForms || [];
  appState.customApplications = data.customApplications || [];
  appState.activityLogs = data.activityLogs || [];
  appState.emailLogs = data.emailLogs || [];
  appState.whatsappLogs = data.whatsappLogs || [];
  if (data.rbacGlobal) appState.rbacGlobal = data.rbacGlobal;
  if (data.rbacEffective) appState.rbacEffective = data.rbacEffective;
  if (data.messageTemplates) appState.messageTemplates = data.messageTemplates;
  if (data.notifications) appState.notifications = data.notifications;
  if (data.automationWorkflows) appState.automationWorkflows = data.automationWorkflows;
  if (data.workflowLogs) appState.workflowLogs = data.workflowLogs;
  if (data.versionHistory) appState.versionHistory = data.versionHistory;
  if (data.version) {
    const cleanVer = String(data.version).replace(/^v/i, '');
    appState.config.appVersion = 'v' + cleanVer;
    if (!window.activeServerVersion) window.activeServerVersion = cleanVer;
    else if (window.activeServerVersion !== cleanVer) triggerSystemUpdateSnackbar({ version: cleanVer });
  }

  if (data.buildId) {
    if (!window.activeServerBuildId) window.activeServerBuildId = data.buildId;
    else if (window.activeServerBuildId !== data.buildId) triggerSystemUpdateSnackbar();
  }

  populateContextSwitchers();
  updateDynamicBrandingUI();
  if (typeof loadAdminIdFormatsForm === 'function') loadAdminIdFormatsForm();
}

async function saveDatabase() {
  if (appState.userRole === 'viewer') return;
  if (syncChannel) syncChannel.postMessage({ type: 'OxyFit_DB_UPDATE', payload: appState });
  try {
    await apiFetch('/api/db', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        config: appState.config,
        students: appState.students,
        attendance: appState.attendance,
        beltExams: appState.beltExams
      })
    });
  } catch (e) {}
}

function setupSyncChannel() {
  if (!syncChannel || !hasServerDashboardShell()) return;
  syncChannel.onmessage = async (event) => {
    if (event.data && event.data.type === 'OxyFit_DB_UPDATE') {
      applyLoadedData(event.data.payload);
      await renderAllViews();
    }
  };
}

function formatVersionLabel(v) {
  const clean = String(v || '').replace(/^v/i, '').trim();
  return clean ? `v${clean}` : '';
}

function updateDynamicBrandingUI() {
  const cfg = appState.config;
  const title = cfg.appTitle || 'OxyFit';
  const subtitle = cfg.appSubtitle || '';
  const version = formatVersionLabel(cfg.appVersion || (window.activeServerVersion ? 'v' + window.activeServerVersion : ''));
  const logo = cfg.logoUrl || DEFAULT_LOGO;
  const appIcon = cfg.appIcon || cfg.faviconUrl || DEFAULT_LOGO;
  const footerText = cfg.footerText || subtitle;
  const footerLink = cfg.footerLink || '';
  const legalContent = cfg.legalContent || '';
  const googleSecretMasked = (cfg.googleClientSecret === '••••••••' || cfg.googleClientSecret === '') ? '••••••••' : '';

  // Per-area branding controls (mirrors includes/functions.php getSiteBrandingConfig)
  const brandBool = (key, def = true) => {
    if (!Object.prototype.hasOwnProperty.call(cfg, key)) return def;
    const v = cfg[key];
    if (v === true) return true;
    if (v === false) return false;
    if (v === null || v === undefined || v === '') return def;
    return !['0', 'false', 'off', 'no'].includes(String(v).trim().toLowerCase());
  };
  const sidebarShowLogo = brandBool('sidebarShowLogo', true);
  const sidebarShowTitle = brandBool('sidebarShowTitle', true);
  const sidebarShowSubtitle = brandBool('sidebarShowSubtitle', false);
  const sidebarLogoIconOnly = brandBool('sidebarLogoIconOnly', true);
  const sidebarLogo = cfg.sidebarLogoUrl || (sidebarLogoIconOnly ? appIcon : logo);
  const sidebarTitle = cfg.sidebarTitle || title;
  const sidebarSubtitle = cfg.sidebarSubtitle || footerText;
  const loginShowLogo = brandBool('loginShowLogo', true);
  const loginShowTitle = brandBool('loginShowTitle', true);
  const loginShowSubtitle = brandBool('loginShowSubtitle', true);
  const loginShowVersion = brandBool('loginShowVersion', true);
  const loginLogoIconOnly = brandBool('loginLogoIconOnly', true);
  const loginLogo = cfg.loginLogoUrl || (loginLogoIconOnly ? appIcon : logo);
  const loginTitle = cfg.loginTitle || title;
  const loginSubtitle = cfg.loginSubtitle || subtitle;
  const mobileShowLogo = brandBool('mobileShowLogo', true);
  const mobileShowTitle = brandBool('mobileShowTitle', true);
  const mobileLogoIconOnly = brandBool('mobileLogoIconOnly', true);
  const mobileLogo = cfg.mobileLogoUrl || (mobileLogoIconOnly ? appIcon : logo);
  const mobileTitle = cfg.mobileTitle || title;
  const idCardShowLogo = brandBool('idCardShowLogo', true);
  const idCardShowTitle = brandBool('idCardShowTitle', true);
  const idCardLogoIconOnly = brandBool('idCardLogoIconOnly', false);
  const idCardLogo = cfg.idCardLogoUrl || (idCardLogoIconOnly ? appIcon : logo);
  const idCardTitle = cfg.idCardTitle || title;
  const toggleEl = (el, show, showCls, hideCls) => {
    if (!el) return;
    el.classList.toggle(hideCls, !show);
    if (showCls) el.classList.toggle(showCls, show);
  };

  document.title = subtitle ? `${title} - ${subtitle}` : title;
  const htmlTitleEl = document.getElementById('html-title');
  if (htmlTitleEl) htmlTitleEl.textContent = `${title} — Portal`;
  const metaDesc = document.querySelector('meta[name="description"]');
  if (metaDesc) metaDesc.setAttribute('content', subtitle ? `${title} — ${subtitle}` : title);
  const themeColor = document.querySelector('meta[name="theme-color"]');
  if (themeColor && cfg.primaryColor) themeColor.setAttribute('content', cfg.primaryColor);

  const fav = document.getElementById('html-favicon');
  if (fav) fav.href = cfg.faviconUrl || logo;
  const appIconEl = document.getElementById('html-app-icon');
  if (appIconEl) appIconEl.href = appIcon;

  document.querySelectorAll('#dash-title').forEach(el => el.textContent = title);
  document.querySelectorAll('#dash-subtitle').forEach(el => el.textContent = subtitle);
  document.querySelectorAll('#app-version-badge').forEach(el => { if (version) el.textContent = version; });

  // Login view (separate controls)
  const loginTitleEl = document.getElementById('login-app-title');
  if (loginTitleEl) loginTitleEl.textContent = loginTitle;
  const loginTitleWrap = document.getElementById('login-title-wrap');
  toggleEl(loginTitleWrap, loginShowTitle, null, 'hidden');
  toggleEl(document.getElementById('login-logo-box'), loginShowLogo, 'flex', 'hidden');
  document.querySelectorAll('#login-logo').forEach(el => { el.src = loginLogo; el.alt = loginTitle; });
  applyLiveLogoDisplayClasses();
  const loginBox = document.getElementById('login-logo-box');
  if (loginBox) {
    loginBox.classList.toggle('logo-display-full', !loginLogoIconOnly);
    loginBox.classList.toggle('logo-display-icon', !!loginLogoIconOnly);
  }
  const loginSubEl = document.getElementById('login-subtitle');
  if (loginSubEl) {
    loginSubEl.textContent = loginSubtitle;
    toggleEl(loginSubEl, loginShowSubtitle && loginSubtitle !== '', null, 'hidden');
  }
  const loginVersionLine = document.getElementById('login-app-version-line');
  if (loginVersionLine) {
    if (version) loginVersionLine.textContent = version;
    toggleEl(loginVersionLine, loginShowVersion && version !== '', null, 'hidden');
  }

  // Sidebar header (separate controls)
  const navTitle = document.getElementById('nav-app-title');
  const navSub = document.getElementById('nav-app-subtitle');
  const navLogo = document.getElementById('nav-logo');
  if (navTitle) navTitle.textContent = sidebarTitle;
  if (navSub) navSub.textContent = sidebarSubtitle;
  if (navLogo) { navLogo.src = sidebarLogo; navLogo.alt = sidebarTitle; }
  toggleEl(document.getElementById('sidebar-logo-box'), sidebarShowLogo, 'flex', 'hidden');
  toggleEl(document.getElementById('sidebar-title-row'), sidebarShowTitle, 'flex', 'hidden');
  // A full (wordmark) logo already carries the brand name; a title beside it only truncates.
  const sidebarFullLogoShown = sidebarShowLogo && !sidebarLogoIconOnly;
  toggleEl(document.getElementById('sidebar-title-group'), !sidebarFullLogoShown && (sidebarShowTitle || sidebarShowSubtitle), null, 'hidden');
  toggleEl(document.getElementById('nav-app-subtitle'), sidebarShowSubtitle && sidebarSubtitle !== '', null, 'hidden');

  // Mobile header (separate controls)
  const mobLogo = document.getElementById('mobile-nav-logo');
  const mobTitle = document.getElementById('mobile-nav-title');
  if (mobLogo) { mobLogo.src = mobileLogo; mobLogo.alt = mobileTitle; }
  if (mobTitle) mobTitle.textContent = mobileTitle;
  toggleEl(document.getElementById('mobile-brand-box'), mobileShowLogo || mobileShowTitle, null, 'hidden');
  toggleEl(mobLogo, mobileShowLogo, null, 'hidden');
  toggleEl(mobTitle, mobileShowTitle && mobileTitle !== '', null, 'hidden');

  // Login background image via CSS variable (avoids CSS !important fights)
  const loginView = document.getElementById('view-login');
  if (loginView) {
    const bgUrl = String(cfg.loginBackgroundUrl || '').trim();
    if (bgUrl) {
      const safe = bgUrl.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
      loginView.style.setProperty('--login-bg-image', `url("${safe}")`);
      loginView.classList.add('has-login-bg');
    } else {
      loginView.style.removeProperty('--login-bg-image');
      loginView.classList.remove('has-login-bg');
    }
  }
  // Keep terminology + category on appState for dynamic labels
  if (cfg.terminology) appState.terminology = cfg.terminology;
  if (cfg.businessCategory) appState.businessCategory = cfg.businessCategory;
  if (cfg.enabledModules) appState.enabledModules = cfg.enabledModules;
  if (cfg.currency) appState.currency = cfg.currency;

  // External links: hidden when unconfigured, safe target/rel when configured
  const linkRules = [
    ['login-support-link', cfg.supportUrl],
    ['login-privacy-link', cfg.privacyUrl],
    ['login-terms-link', cfg.termsUrl],
    ['login-footer-link', footerLink]
  ];
  linkRules.forEach(([id, url]) => {
    const el = document.getElementById(id);
    if (!el) return;
    if (url) {
      el.classList.remove('hidden');
      if (id !== 'login-footer-link') el.href = url;
      el.target = '_blank';
      el.rel = 'noopener noreferrer';
    } else {
      el.classList.add('hidden');
    }
  });

  // Legal / copyright copy (plain text only — safe DOM, no innerHTML)
  const legalEl = document.getElementById('legal-copy');
  if (legalEl) {
    legalEl.textContent = legalContent;
    legalEl.classList.toggle('hidden', !legalContent);
  }

  // Only populate the branding form while the user is not mid-edit (dirty) — prevents
  // re-renders (tab switches, live sync, background data reloads) from clobbering unsaved input.
  const cfgForm = document.getElementById('admin-config-form');
  const cfgFormDirty = !!(cfgForm && cfgForm.dataset.dirty === '1');
  const setV = (id, v) => { if (cfgFormDirty) return; const el = document.getElementById(id); if (el && document.activeElement !== el) el.value = v; };
  const setChk = (id, v) => { if (cfgFormDirty) return; const el = document.getElementById(id); if (el && el.dataset.pending !== '1') el.checked = String(v) === 'true' || v === true; };
  const setChkDef = (id, key, def = true) => { if (cfgFormDirty) return; const el = document.getElementById(id); if (el && el.dataset.pending !== '1') el.checked = brandBool(key, def); };
  if (cfgForm && !cfgFormDirty) {
    setChkDef('cfg-sidebar-show-logo', 'sidebarShowLogo', true);
    setChkDef('cfg-sidebar-show-title', 'sidebarShowTitle', true);
    setChkDef('cfg-sidebar-show-subtitle', 'sidebarShowSubtitle', false);
    setChkDef('cfg-sidebar-logo-icon-only', 'sidebarLogoIconOnly', true);
    setChk('cfg-sidebar-logo-full', !brandBool('sidebarLogoIconOnly', true));
    setV('cfg-sidebar-logo-url', cfg.sidebarLogoUrl || '');
    setV('cfg-sidebar-title', cfg.sidebarTitle || '');
    setV('cfg-sidebar-subtitle', cfg.sidebarSubtitle || '');
    setChkDef('cfg-login-show-logo', 'loginShowLogo', true);
    setChkDef('cfg-login-show-title', 'loginShowTitle', true);
    setChkDef('cfg-login-show-subtitle', 'loginShowSubtitle', true);
    setChkDef('cfg-login-show-version', 'loginShowVersion', true);
    setChkDef('cfg-login-logo-icon-only', 'loginLogoIconOnly', true);
    setChk('cfg-login-logo-full', !brandBool('loginLogoIconOnly', true));
    setV('cfg-login-logo-url', cfg.loginLogoUrl || '');
    setV('cfg-login-title', cfg.loginTitle || '');
    setV('cfg-login-subtitle', cfg.loginSubtitle || '');
    setChkDef('cfg-mobile-show-logo', 'mobileShowLogo', true);
    setChkDef('cfg-mobile-show-title', 'mobileShowTitle', true);
    setChkDef('cfg-mobile-logo-icon-only', 'mobileLogoIconOnly', true);
    setChk('cfg-mobile-logo-full', !brandBool('mobileLogoIconOnly', true));
    setV('cfg-mobile-logo-url', cfg.mobileLogoUrl || '');
    setV('cfg-mobile-title', cfg.mobileTitle || '');
    setChkDef('cfg-idcard-show-logo', 'idCardShowLogo', true);
    setChkDef('cfg-idcard-show-title', 'idCardShowTitle', true);
    setChkDef('cfg-idcard-logo-icon-only', 'idCardLogoIconOnly', false);
    setChk('cfg-idcard-logo-full', !brandBool('idCardLogoIconOnly', false));
    setChkDef('cfg-idcard-show-branch', 'idCardShowBranch', true);
    setChkDef('cfg-idcard-show-contact', 'idCardShowContact', true);
    setChkDef('cfg-idcard-show-qr', 'idCardShowQr', true);
    setV('cfg-idcard-logo-url', cfg.idCardLogoUrl || '');
    setV('cfg-idcard-title', cfg.idCardTitle || '');
    setV('cfg-idcard-contact-phone', cfg.idCardContactPhone || '');
    setV('cfg-idcard-contact-email', cfg.idCardContactEmail || '');
    setV('cfg-idcard-footer-note', cfg.idCardFooterNote || '');
    // Form values: never inject demo/marketing defaults into inputs — empty = unset (placeholders guide the user).
    const blankIfDemo = (val, demos) => {
      const v = String(val || '').trim();
      if (!v) return '';
      return demos.some(d => v.toLowerCase() === String(d).toLowerCase()) ? '' : v;
    };
    setV('cfg-app-title', blankIfDemo(title, ['OxyFit', 'OxyFit']));
    setV('cfg-app-subtitle', blankIfDemo(subtitle, ['Where Champions Are Made']));
    setV('cfg-app-version', version);
    setV('cfg-logo-url', blankIfDemo(logo, ['assets/oxyfit-logo.png']));
    setV('cfg-favicon-url', blankIfDemo(cfg.faviconUrl, ['assets/oxyfit-icon.png', 'assets/oxyfit-logo.png']));
    setV('cfg-app-icon', blankIfDemo(cfg.appIcon, ['assets/oxyfit-icon.png', 'assets/oxyfit-logo.png']));
    setV('cfg-footer-text', blankIfDemo(footerText, ['OxyFit', 'OxyFit']));
    setV('cfg-footer-link', blankIfDemo(footerLink, ['https://www.oxyfit.app', 'http://www.oxyfit.app', 'https://oxyfit.app', 'http://oxyfit.app', 'https://www.oxyfit.org', 'http://www.oxyfit.org', 'https://oxyfit.org', 'http://oxyfit.org']));
    setV('cfg-support-url', cfg.supportUrl || '');
    setV('cfg-privacy-url', cfg.privacyUrl || '');
    setV('cfg-terms-url', cfg.termsUrl || '');
    setV('cfg-login-background-url', cfg.loginBackgroundUrl || '');
    setV('cfg-legal-content', legalContent || '');
    setV('cfg-contact-phone', cfg.contactPhone || '');
    setV('cfg-contact-email', cfg.contactEmail || '');
    setV('cfg-primary-color', cfg.primaryColor || '#d90429');
    setV('cfg-receipt-header', blankIfDemo(cfg.receiptHeader, ['OXYFIT', 'OxyFit', subtitle, title]));
    setV('cfg-wa-signature', blankIfDemo(cfg.whatsappSignature, [subtitle, title, 'Where Champions Are Made']));
    const bannerCfg = oxyCfgObject(cfg.mainBannerConfig);
    setChk('cfg-banner-enabled', !!bannerCfg.enabled);
    setV('cfg-banner-image-url', bannerCfg.imageUrl || '');
    setV('cfg-banner-alt', bannerCfg.alt || '');
    setV('cfg-banner-link-url', bannerCfg.linkUrl || '');
    setV('cfg-banner-heading', bannerCfg.heading || '');
    setV('cfg-banner-body', bannerCfg.body || '');
    const galleryCfg = oxyCfgObject(cfg.instagramGalleryConfig);
    setChk('cfg-gallery-enabled', !!galleryCfg.enabled);
    setV('cfg-gallery-profile-url', galleryCfg.profileUrl || '');
    setV('cfg-gallery-title', galleryCfg.title || '');
    setV('cfg-gallery-subtitle', galleryCfg.subtitle || '');
    window.__galleryItems = Array.isArray(galleryCfg.items) ? galleryCfg.items.map(it => ({ url: String(it.url || ''), imageUrl: String(it.imageUrl || ''), caption: String(it.caption || ''), alt: String(it.alt || '') })) : [];
    window.renderGalleryItems?.();
    window.syncBannerPreview?.();
  }
  // Dedicated OIDC / Google Sign-In panel (separate from Branding), own dirty guard.
  const oidcForm = document.getElementById('admin-oidc-form');
  const oidcFormDirty = !!(oidcForm && oidcForm.dataset.dirty === '1');
  if (oidcForm && !oidcFormDirty) {
    const oel = (id) => document.getElementById(id);
    const oen = oel('cfg-google-oauth-enabled');
    if (oen && oen.dataset.pending !== '1') oen.checked = String(cfg.googleOAuthEnabled) === 'true' || cfg.googleOAuthEnabled === true;
    const ocid = oel('cfg-google-client-id');
    if (ocid && document.activeElement !== ocid) ocid.value = cfg.googleClientId || '';
    const osec = oel('cfg-google-client-secret');
    if (osec && document.activeElement !== osec) osec.value = googleSecretMasked;
    // Generic OIDC fields are loaded from dedicated endpoint when ROOT opens the panel.
  }
  if (isSuperAdminRole(appState.userRole) && document.getElementById('admin-sec-branding')) {
    document.querySelectorAll('#admin-sec-branding .root-only-nav').forEach(el => el.classList.remove('hidden'));
  }

  const bBadge = document.getElementById('branding-scope-badge');
  if (bBadge) {
    bBadge.textContent = isSuperAdminRole(appState.userRole) ? 'All Organisations' : `Tenant Scope (${appState.activeInstitutionId})`;
  }
  const vBadge = document.getElementById('ver-current-badge');
  if (vBadge && version) vBadge.textContent = version;

  // Sync Application Console URLs & Belt Exam Config
  const admUrl = appUrl('admission');
  const admDisp = document.getElementById('public-admission-url-display');
  if (admDisp) admDisp.value = admUrl;
  const beUrl = appUrl('belt-exam');
  const beDisp = document.getElementById('belt-exam-url-display');
  if (beDisp) beDisp.value = beUrl;

  const beEnabled = String(cfg.beltExamEnabled ?? 'true') !== 'false' && String(cfg.belt_exam_active ?? '1') !== '0';
  const beChk = document.getElementById('cfg-belt-exam-enabled');
  if (beChk && beChk.dataset.pending !== '1') {
    beChk.checked = beEnabled;
    beChk.dataset.confirmed = beEnabled ? '1' : '0';
  }
  const beSel = document.getElementById('be-cfg-enabled');
  if (beSel) beSel.value = beEnabled ? 'true' : 'false';
  const setBeV = (id, v) => { const el = document.getElementById(id); if (el && document.activeElement !== el) el.value = v; };
  setBeV('be-cfg-limit', cfg.beltExamLimit || '0');
  setBeV('be-cfg-expiry', cfg.beltExamExpiry || '');
  const beBadge = document.getElementById('belt-exam-active-status-badge');
  if (beBadge) {
    beBadge.textContent = beEnabled ? 'Active' : 'Inactive';
    beBadge.className = `px-3 py-1 font-bold text-xs rounded-xl border ${beEnabled ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-red-50 text-red-700 border-red-200'}`;
  }

  // Sync Application Console: New Admission Portal toggle & status badge
  const admEnabled = String(cfg.newAdmissionEnabled ?? 'true') !== 'false' && String(cfg.new_admission_active ?? '1') !== '0';
  const admChk = document.getElementById('cfg-new-admission-enabled');
  if (admChk && admChk.dataset.pending !== '1') {
    admChk.checked = admEnabled;
    admChk.dataset.confirmed = admEnabled ? '1' : '0';
  }
  const admBadge = document.getElementById('new-admission-active-status-badge');
  if (admBadge) {
    admBadge.textContent = admEnabled ? 'Active' : 'Inactive';
    admBadge.className = `px-3 py-1 font-bold text-xs rounded-xl border ${admEnabled ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-red-50 text-red-700 border-red-200'}`;
  }
  const pubAdmLink = document.getElementById('public-admission-open-link');
  if (pubAdmLink) pubAdmLink.classList.toggle('opacity-50', !admEnabled);
  if (typeof window.refreshBrandingPreviews === 'function') window.refreshBrandingPreviews();
}

// ==========================================
// NAVIGATION & SIDEBAR ROUTING
// ==========================================
function setupNavigation() {
  document.addEventListener('click', (e) => {
    if (!hasServerDashboardShell()) return;
    const link = e.target.closest('[data-tab]');
    if (!link || link.getAttribute('target') === '_blank') return;
    e.preventDefault();
    const targetTab = link.getAttribute('data-tab');
    const adminSec = link.getAttribute('data-admin-sec');
    const memberSec = link.getAttribute('data-member-sec');
    if (!targetTab) return;

    if (!isTabAllowedForRole(targetTab, appState.userRole, adminSec)) {
      showLightbox({ title: 'Access Restricted', message: `Module '${adminSec || targetTab}' is not permitted for your role.`, type: 'warning' });
      return;
    }

    // Immediate active state change BEFORE rendering to eliminate click-to-highlight delay
    updateSidebarNavHighlight(targetTab, adminSec || appState.activeAdminSec, memberSec || appState.activeMemberSec);
    toggleMobileSidebar(false);
    window.toggleMobileMoreSheet(false);

    if (targetTab === 'manager-users') {
      handleManagerUserManagementClick();
      return;
    }
    if (memberSec && targetTab === 'member-portal') {
      switchMemberSection(memberSec, true);
    } else if (adminSec && targetTab === 'admin-settings') {
      switchAdminSection(adminSec, true);
    } else {
      switchTab(targetTab, true);
    }
  });
}

function updateSidebarNavHighlight(tabId, adminSec, memberSec = appState.activeMemberSec || 'profile') {
  const mergedStaffAtt = document.getElementById('nav-staff-attendance-link')?.classList.contains('nav-merged');
  const markCurrent = (link, isTarget) => {
    if (isTarget) link.setAttribute('aria-current', 'page');
    else link.removeAttribute('aria-current');
  };
  document.querySelectorAll('#operational-sidebar-nav [data-tab]').forEach(link => {
    const lt = link.getAttribute('data-tab');
    const isTarget = lt === tabId || (mergedStaffAtt && tabId === 'staff-attendance' && lt === 'attendance');
    link.classList.toggle('sidebar-nav-active', isTarget);
    link.classList.toggle('sidebar-nav-inactive', !isTarget);
    markCurrent(link, isTarget);
  });

  document.querySelectorAll('#member-sidebar-nav [data-tab]').forEach(link => {
    const ms = link.getAttribute('data-member-sec') || 'profile';
    const isTarget = tabId === 'member-portal' && ms === memberSec;
    link.classList.toggle('sidebar-nav-active', isTarget);
    link.classList.toggle('sidebar-nav-inactive', !isTarget);
    markCurrent(link, isTarget);
  });

  document.querySelectorAll('#administrative-sidebar-section [data-tab]').forEach(link => {
    const lt = link.getAttribute('data-tab');
    const ls = link.getAttribute('data-admin-sec');
    const isTarget = lt === 'admin-settings' ? (tabId === 'admin-settings' && ls === adminSec) : (lt === tabId);
    link.classList.toggle('sidebar-nav-active', isTarget);
    link.classList.toggle('sidebar-nav-inactive', !isTarget);
    markCurrent(link, isTarget);
  });

  const setMobileNavState = (link, isTarget, activeWeight) => {
    link.classList.toggle('text-red-600', isTarget);
    link.classList.toggle('text-slate-500', !isTarget);
    link.classList.toggle(activeWeight, isTarget);
    link.classList.toggle('font-medium', !isTarget);
    markCurrent(link, isTarget);
  };

  document.querySelectorAll('#mobile-ops-bottom-links [data-mob-tab]').forEach(link => {
    const mt = link.getAttribute('data-mob-tab');
    setMobileNavState(link, mt === tabId, 'font-bold');
  });

  document.querySelectorAll('#mobile-member-bottom-links [data-member-sec]').forEach(link => {
    const ms = link.getAttribute('data-member-sec');
    setMobileNavState(link, tabId === 'member-portal' && ms === memberSec, 'font-semibold');
  });

  document.querySelectorAll('#mobile-admin-bottom-links [data-mob-tab]').forEach(link => {
    const lt = link.getAttribute('data-tab');
    const ls = link.getAttribute('data-admin-sec');
    const isTarget = lt === 'admin-settings' ? (tabId === 'admin-settings' && ls === adminSec) : (lt === tabId);
    setMobileNavState(link, isTarget, 'font-semibold');
  });

  // Keep the mobile "More" sheet's active highlight in sync while open.
  if (document.getElementById('mobile-more-sheet')?.classList.contains('is-open')) {
    refreshMobileMoreSheet();
  }
}

function switchTab(tabId, pushHistory = true, options = {}) {
  let pendingFinSubTab = null;
  if (tabId === 'expenses') {
    tabId = 'financials';
    pendingFinSubTab = 'expenses';
  }
  if (tabId !== 'kiosk') stopCamera();
  const PRIVILEGED_DRILLDOWN_TABS = ['dashboard', 'directory', 'financials', 'attendance', 'staff-attendance', 'kiosk', 'belt-exam', 'support', 'schedule'];
  const privilegedDrilldown = !!options.allowPrivileged && PRIVILEGED_DRILLDOWN_TABS.includes(tabId);
  if (isSuperAdminRole(appState.userRole)) {
    // ROOT may open CRM enquiries in addition to admin surfaces, plus read-only
    // drill-down views opened from dashboard metric cards.
    if (!['admin-dashboard', 'admin-settings', 'enquiries'].includes(tabId) && !privilegedDrilldown) {
      tabId = 'admin-dashboard';
    }
  } else if (isMemberPortalRole(appState.userRole)) {
    tabId = 'member-portal';
  } else if (isTenantAdminRole(appState.userRole)) {
    if (tabId === 'enquiries') {
      // ADMIN full CRM within tenant
    } else if (!isTabAllowedForRole(tabId, appState.userRole, appState.activeAdminSec) && !privilegedDrilldown) {
      tabId = 'admin-dashboard';
    }
  } else {
    const allowedOp = isTabAllowedForRole(tabId, appState.userRole, appState.activeAdminSec);
    if (!allowedOp) {
      tabId = getFirstAllowedTabForRole(appState.userRole);
    }
  }
  appState.activeTab = tabId;
  if (pushHistory && window.history && window.history.pushState) {
    let hashTarget = `#${tabId}`;
    if (tabId === 'admin-settings' && appState.activeAdminSec) {
      hashTarget = `#admin-settings/${appState.activeAdminSec}`;
    } else if (tabId === 'member-portal' && appState.activeMemberSec) {
      hashTarget = `#member-portal/${appState.activeMemberSec}`;
    }
    window.history.pushState({ tab: tabId, sec: appState.activeAdminSec, memberSec: appState.activeMemberSec, privilegedDrilldown }, '', hashTarget);
  }

  let found = false;
  document.querySelectorAll('.tab-content').forEach(el => {
    if (el.id === `view-${tabId}`) {
      el.classList.remove('hidden');
      el.classList.add('active');
      found = true;
    } else {
      el.classList.add('hidden');
      el.classList.remove('active');
    }
  });
  if (!found) {
    let fbId;
    if (isMemberPortalRole(appState.userRole)) {
      fbId = 'view-member-portal';
    } else if (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) {
      fbId = 'view-admin-dashboard';
    } else {
      const firstTab = getFirstAllowedTabForRole(appState.userRole);
      fbId = document.getElementById(`view-${firstTab}`) ? `view-${firstTab}` : 'view-dashboard';
    }
    const fb = document.getElementById(fbId);
    if (fb) { fb.classList.remove('hidden'); fb.classList.add('active'); }
  }

  if (tabId === 'admin-settings') {
    const fallbackSec = isSuperAdminRole(appState.userRole) ? 'branding' : 'rbac';
    const sec = appState.activeAdminSec || fallbackSec;
    appState.activeAdminSec = sec;
    document.querySelectorAll('.admin-tab-area').forEach(el => el.classList.add('hidden'));
    document.getElementById(`admin-sec-${sec}`)?.classList.remove('hidden');
  } else {
    document.querySelectorAll('.admin-tab-area').forEach(el => el.classList.add('hidden'));
  }

  updateSidebarNavHighlight(tabId, appState.activeAdminSec, appState.activeMemberSec);
  const mainScroll = document.getElementById('app-main-scroll');
  if (mainScroll) mainScroll.scrollTo({ top: 0, behavior: 'smooth' });
  if (pendingFinSubTab && typeof switchFinanceTab === 'function') switchFinanceTab(pendingFinSubTab);
  if (tabId === 'support') loadSupportTickets('ops');
  if (tabId === 'enquiries') {
    try { loadEnquiries(); } catch (e) {}
  }
  if (tabId === 'member-portal') {
    const mSec = appState.activeMemberSec || 'profile';
    document.querySelectorAll('.member-sec-panel').forEach(p => p.classList.add('hidden'));
    document.getElementById(`member-sec-${mSec}`)?.classList.remove('hidden');
    loadMemberPortal();
  }
  renderAllViews();
  if (tabId === 'kiosk' && !isSuperAdminRole(appState.userRole) && !isMemberPortalRole(appState.userRole)) setTimeout(startAutoKioskCamera, 150);
}

window.openSupportSection = function () {
  if (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) {
    switchAdminSection('support');
  } else {
    switchTab('support');
  }
};

window.switchMemberSection = function (secName, pushHistory = true) {
  const valid = ['profile', 'fees', 'support', 'attendance'];
  const target = valid.includes(secName) ? secName : 'profile';
  if (target !== 'fees' && typeof stopMemberUpiStatusPolling === 'function') stopMemberUpiStatusPolling();
  appState.activeMemberSec = target;
  switchTab('member-portal', pushHistory);
  document.querySelectorAll('.member-sec-panel').forEach(p => p.classList.add('hidden'));
  document.getElementById(`member-sec-${target}`)?.classList.remove('hidden');
  updateSidebarNavHighlight('member-portal', null, target);
  if (target === 'fees' && appState.memberUpiOrder && !appState.memberApprovalRestricted && (appState.memberUpiOrder.serverStatus || 'pending') === 'pending') {
    if (typeof startMemberUpiStatusPolling === 'function') startMemberUpiStatusPolling(appState.memberUpiOrder.orderId);
  }
};

function switchAdminSection(secName, pushHistory = true) {
  if (!isTabAllowedForRole('admin-settings', appState.userRole, secName)) {
    secName = canUserAccessModule('rbac', 'manage') && !isSuperAdminRole(appState.userRole) ? 'rbac' : (isSuperAdminRole(appState.userRole) ? 'branding' : 'rbac');
  }
  appState.activeAdminSec = secName;
  switchTab('admin-settings', pushHistory);
  document.querySelectorAll('.admin-tab-area').forEach(el => el.classList.add('hidden'));
  document.getElementById(`admin-sec-${secName}`)?.classList.remove('hidden');

  updateSidebarNavHighlight('admin-settings', secName);

  if (secName === 'branding') {
    // Entering the Branding section always starts from the persisted server state.
    const cfgForm = document.getElementById('admin-config-form');
    if (cfgForm) cfgForm.dataset.dirty = '0';
    updateDynamicBrandingUI();
    loadBusinessCategorySettings();
  }
  if (secName === 'oidc') {
    const oidcForm = document.getElementById('admin-oidc-form');
    if (oidcForm) oidcForm.dataset.dirty = '0';
    updateDynamicBrandingUI();
  }
  if (secName === 'branches') renderRootBranchesSection();
  if (secName === 'ecosystem-id') loadAdminIdFormatsForm();
  if (secName === 'rbac') loadRbacPolicyPage();
  if (secName === 'users') renderAdminUsersTable();
  if (secName === 'approvals') loadMemberApprovalsSection();
  if (secName === 'payments') loadAdminPaymentGateway();
  if (secName === 'tax') loadTaxSettings();
  if (secName === 'plans') loadPlanFees();
  if (secName === 'bank') loadTenantBankDetails();
  if (secName === 'orders') loadAdminPaymentOrders();
  if (secName === 'support') loadSupportTickets('admin');
  if (secName === 'bug-tracker') loadBugTrackerSection();
  if (secName === 'smtp') loadSmtpConfigForm();
  if (secName === 'whatsapp') loadWhatsAppConfig();
  if (secName === 'templates') renderMessageTemplates();
  if (secName === 'notifications') loadNotificationsCenter();
  if (secName === 'workflows') renderWorkflowsSection();
  if (secName === 'versions') renderVersionsSection();
  if (secName === 'emails') loadAdminEmailLogs();
  if (secName === 'exports') renderExportsCenter();
  if (secName === 'logs') renderSystemLogsSection();
  if (secName === 'demo-data') loadDemoDataStatus();
  if (secName === 'security') loadSecurityPolicySection();
  if (secName === 'oidc') loadGenericOidcConfig();
  if (secName === 'danger') setDangerWipeStep(1);
  try { window.oxyStandardizeSaveButtons?.(document.getElementById('view-admin-settings')); } catch (e) {}
}

async function renderAllViews() {
  const safe = (fn) => { try { fn(); } catch (e) { console.error(e); } };
  safe(updateDynamicBrandingUI);
  safe(applyRolePermissions);

  const isRoot = isSuperAdminRole(appState.userRole);
  const isTenantAdm = isTenantAdminRole(appState.userRole);

  if (isRoot || isTenantAdm) {
    safe(renderAdminDashboard);
    if (canUserAccessModule('enquiries', 'view')) {
      try { await loadEnquiries(); } catch (e) { console.error(e); }
    }
    if (isRoot) safe(renderInstitutions);
    if (isRoot) safe(renderRootBranchesSection);
    safe(renderAdminUsersTable);
    safe(renderRbacPolicyMatrix);
    if (isRoot) safe(renderAdminStudentsTable);
    safe(renderExportsCenter);
    safe(renderMessageTemplates);
    safe(renderWorkflowsSection);
    safe(renderVersionsSection);
    if (appState.activeTab === 'admin-settings') {
      if (appState.activeAdminSec === 'rbac') loadRbacPolicyPage();
      if (appState.activeAdminSec === 'emails') loadAdminEmailLogs();
      if (appState.activeAdminSec === 'logs') renderSystemLogsSection();
      if (appState.activeAdminSec === 'whatsapp') loadWhatsAppConfig();
      if (appState.activeAdminSec === 'notifications') loadNotificationsCenter();
      if (appState.activeAdminSec === 'orders') loadAdminPaymentOrders();
      if (appState.activeAdminSec === 'approvals') loadMemberApprovalsSection();
      if (appState.activeAdminSec === 'bug-tracker') loadBugTrackerSection();
    }
    // Dashboard metric cards open read-only drill-down views of operational modules.
    if (!['admin-dashboard', 'admin-settings', 'enquiries'].includes(appState.activeTab)) {
      safe(renderDashboard);
      safe(renderAttendance);
      safe(renderDirectory);
      safe(renderFinancials);
      safe(renderFinancialLedger);
      safe(renderExpenses);
      safe(renderVendors);
      safe(renderBeltExamApplications);
      safe(applyTerminologyLabels);
    }
    return;
  }

  safe(renderDashboard);
  safe(renderTrainingSchedule);
  safe(renderAttendance);
  safe(renderStaffAttendance);
  safe(renderKioskLogs);
  safe(renderDirectory);
  safe(renderFinancials);
  safe(renderFinancialLedger);
  safe(renderExpenses);
  safe(renderVendors);
  safe(renderBranches);
  safe(renderManagerUsers);
  safe(renderBeltExamApplications);
  safe(renderApplicationForms);
  safe(applyTerminologyLabels);
  if (canUserAccessModule('enquiries', 'view')) {
    try { await loadEnquiries(); } catch (e) { console.error(e); }
  }
  if (canUserAccessModule('rbac', 'manage')) {
    safe(renderRbacPolicyMatrix);
  }
}

// ==========================================
// TENANT ADMINISTRATION CARDS & DASHBOARDS
// ==========================================
function renderTenantAdminManagementCards() {
  // The system-management hub cards were removed: every module they linked to is already
  // a dedicated item in the admin sidebar, so the dashboard no longer duplicates them.
}

function renderAdminDashboard() {
  renderTenantAdminManagementCards();
  const isRoot = isSuperAdminRole(appState.userRole);
  const kpiGrid = document.getElementById('admin-kpi-grid');
  if (kpiGrid) {
    kpiGrid.className = isRoot
      ? 'grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-4 items-stretch'
      : 'grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-3 gap-4 items-stretch';
  }
  const openTicketsCnt = (appState.supportTickets || []).filter(t => !['closed', 'resolved'].includes(String(t.status || '').toLowerCase())).length;
  const ov = appState.globalOverview;
  const setT = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
  setT('adm-kpi-open-tickets', openTicketsCnt);

  if (ov) {
    setT('adm-kpi-total-branches', ov.totalBranches ?? (appState.allBranches || appState.branches || []).length);
    setT('adm-kpi-total-students', ov.totalStudents || 0);
    setT('adm-kpi-students-sub', `${ov.activeStudents || 0} Active • ${Math.max(0, (ov.totalStudents || 0) - (ov.activeStudents || 0))} Inactive`);
    setT('adm-kpi-total-staff', ov.totalStaff || 0);
    setT('adm-kpi-staff-sub', `${ov.activeStaff || 0} Active Staff`);
    setT('adm-kpi-attendance-rate', `${ov.attendanceRate || 0}%`);
    setT('adm-kpi-attendance-sub', `${ov.presentToday || 0} Present Today`);
    setT('adm-kpi-total-revenue', `${formatMoney(Number(ov.totalRevenue || 0))}`);
    setT('adm-kpi-revenue-sub', `Today ${formatMoney(Number(ov.revenueToday || 0))} • This month ${formatMoney(Number(ov.revenueThisMonth || 0))}`);
    setT('adm-kpi-total-expenses', `${formatMoney(Number(ov.totalExpenses || 0))}`);
    setT('adm-kpi-outstanding-dues', `${formatMoney(Number(ov.outstandingDues || 0))}`);
    setT('adm-kpi-dues-sub', `${ov.dueStudents || 0} Due • ${ov.upcomingStudents || 0} Upcoming • ${ov.advanceStudents || 0} Advance`);
    setT('adm-fin-upcoming', `${formatMoney(Number(ov.upcomingExpected || 0))}`);
    setT('adm-fin-upcoming-sub', `${ov.upcomingStudents || 0} upcoming admission${(ov.upcomingStudents || 0) === 1 ? '' : 's'}`);
    setT('adm-fin-advance', `${formatMoney(Number(ov.totalAdvance || 0))}`);
    setT('adm-fin-advance-sub', `${ov.advanceStudents || 0} student${(ov.advanceStudents || 0) === 1 ? '' : 's'} in advance`);
    setT('adm-fin-due', `${formatMoney(Number(ov.outstandingDues || 0))}`);
    setT('adm-fin-due-sub', `${ov.dueStudents || 0} student${(ov.dueStudents || 0) === 1 ? '' : 's'} due`);
    setT('adm-fin-paid', `${formatMoney(Number(ov.totalRevenue || 0))}`);
    setT('adm-fin-paid-sub', `${ov.paidStudents || 0} fully paid student${(ov.paidStudents || 0) === 1 ? '' : 's'}`);
  } else {
    const students = appState.students || [];
    const users = (appState.users || []).filter(u => !['root', 'member'].includes(String(u.role || '').toLowerCase()));
    const activeStudents = students.filter(s => s.accountStatus !== 'inactive');
    const todayStr = getTodayDateStr();
    const presentToday = activeStudents.filter(s => getStudentAttendanceStatus(s, todayStr) === 'present').length;
    const attRate = activeStudents.length > 0 ? Math.round((presentToday / activeStudents.length) * 100) : 0;
    const verifiedFin = (appState.financials || []).filter(isVerifiedPaidFinancial);
    const revTotal = verifiedFin.reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
    const expTotal = (appState.expenses || []).reduce((sum, e) => sum + (parseFloat(e.amount) || 0), 0);
    const salTotal = (appState.staffSalaries || []).reduce((sum, s) => sum + (parseFloat(s.paidAmount ?? s.amount) || 0), 0);
    let outstandingDues = 0, totalAdvance = 0, upcomingExpected = 0, dueStudents = 0, advanceStudents = 0, upcomingStudents = 0, paidStudents = 0;
    activeStudents.forEach(s => {
      const st = getStudentFeeStatus(s);
      if (st.key === 'due') { outstandingDues += st.dueAmount; dueStudents++; }
      else if (st.key === 'advance') { totalAdvance += st.advanceAmount; advanceStudents++; }
      else if (st.key === 'upcoming') { upcomingExpected += st.expected; upcomingStudents++; }
      else paidStudents++;
    });
    const todayRev = verifiedFin.filter(f => String(f.date || '') === todayStr).reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
    const monthPrefix = todayStr.slice(0, 7);
    const monthRev = verifiedFin.filter(f => String(f.date || '').startsWith(monthPrefix)).reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
    setT('adm-kpi-total-institutions', (appState.institutions || []).length);
    setT('adm-kpi-total-branches', (appState.allBranches || appState.branches || []).length);
    setT('adm-kpi-total-students', students.length);
    setT('adm-kpi-students-sub', `${activeStudents.length} Active • ${students.length - activeStudents.length} Inactive`);
    setT('adm-kpi-total-staff', users.length);
    setT('adm-kpi-staff-sub', `${users.filter(u => u.status !== 'disabled').length} Active Staff`);
    setT('adm-kpi-attendance-rate', `${attRate}%`);
    setT('adm-kpi-attendance-sub', `${presentToday} Present Today`);
    setT('adm-kpi-total-revenue', `${formatMoney(revTotal)}`);
    setT('adm-kpi-revenue-sub', `Today ${formatMoney(todayRev)} • This month ${formatMoney(monthRev)}`);
    setT('adm-kpi-total-expenses', `${formatMoney((expTotal + salTotal))}`);
    setT('adm-kpi-outstanding-dues', `${formatMoney(outstandingDues)}`);
    setT('adm-kpi-dues-sub', `${dueStudents} Due • ${upcomingStudents} Upcoming • ${advanceStudents} Advance`);
    setT('adm-fin-upcoming', `${formatMoney(upcomingExpected)}`);
    setT('adm-fin-upcoming-sub', `${upcomingStudents} upcoming admission${upcomingStudents === 1 ? '' : 's'}`);
    setT('adm-fin-advance', `${formatMoney(totalAdvance)}`);
    setT('adm-fin-advance-sub', `${advanceStudents} student${advanceStudents === 1 ? '' : 's'} in advance`);
    setT('adm-fin-due', `${formatMoney(outstandingDues)}`);
    setT('adm-fin-due-sub', `${dueStudents} student${dueStudents === 1 ? '' : 's'} due`);
    setT('adm-fin-paid', `${formatMoney(revTotal)}`);
    setT('adm-fin-paid-sub', `${paidStudents} fully paid student${paidStudents === 1 ? '' : 's'}`);
  }

  renderAdminFinanceHistory();

  const isFinRestricted = !canUserAccessModule('financials', 'view');
  document.querySelectorAll('.financial-sensitive-ui').forEach(el => {
    if (el.classList.contains('income-sensitive-ui') || el.hasAttribute('data-income-card') || el.id === 'stat-revenue-card' || el.id === 'dash-kpi-revenue-card') return;
    el.classList.toggle('hidden', isFinRestricted);
  });
  const hideIncome = !canViewTotalIncome();
  document.querySelectorAll('[data-income-card], #stat-revenue-card, #dash-kpi-revenue-card, .income-sensitive-ui').forEach(el => {
    if (!el) return;
    el.classList.toggle('is-hidden-income', hideIncome);
    el.classList.toggle('hidden', hideIncome);
  });
  if (hideIncome) {
    const rev = document.getElementById('adm-kpi-total-revenue');
    const sub = document.getElementById('adm-kpi-revenue-sub');
    const ops = document.getElementById('stat-monthly-revenue');
    if (rev) rev.textContent = '••••';
    if (sub) sub.textContent = 'Restricted';
    if (ops) ops.textContent = '••••';
  }
}

// A financial record is verified income only when its status is "paid" (case-insensitive).
function isVerifiedPaidFinancial(f) {
  return String((f && f.status) || '').trim().toLowerCase() === 'paid';
}

function renderAdminFinanceHistory() {
  const body = document.getElementById('adm-fin-history-body');
  if (!body) return;
  const rows = (appState.financials || [])
    .filter(isVerifiedPaidFinancial)
    .slice()
    .sort((a, b) => String(b.date || b.createdAt || '').localeCompare(String(a.date || a.createdAt || '')));
  const cnt = document.getElementById('adm-fin-history-count');
  if (cnt) cnt.textContent = `${rows.length} transaction${rows.length === 1 ? '' : 's'}`;
  if (!rows.length) {
    body.innerHTML = '<tr><td colspan="7" class="px-3 py-6 text-center text-slate-400">No verified payments recorded yet.</td></tr>';
    return;
  }
  const statusColor = { paid: 'bg-emerald-50 text-emerald-700', pending: 'bg-amber-50 text-amber-700', failed: 'bg-rose-50 text-rose-700' };
  body.innerHTML = rows.slice(0, 100).map(f => {
    const st = String(f.status || '').trim().toLowerCase();
    const cls = statusColor[st] || 'bg-slate-100 text-slate-600';
    const amt = parseFloat(f.finalPaid ?? f.amount) || 0;
    return `<tr>
      <td class="px-3 py-2 whitespace-nowrap text-slate-600">${escHtml(String(f.date || (f.createdAt || '').slice(0, 10) || '—'))}</td>
      <td class="px-3 py-2 text-slate-800">${escHtml(String(f.studentName || f.studentId || '—'))}</td>
      <td class="px-3 py-2 text-slate-600">${escHtml(String(f.category || f.feeType || 'Fee'))}</td>
      <td class="px-3 py-2 text-slate-600">${escHtml(String(f.paymentMethod || '—'))}</td>
      <td class="px-3 py-2 text-slate-500 font-mono text-[10px]">${escHtml(String(f.transactionRef || f.invoiceId || '—'))}</td>
      <td class="px-3 py-2 text-right font-semibold text-slate-800">${formatMoney(amt)}</td>
      <td class="px-3 py-2"><span class="px-2 py-0.5 rounded-full text-[10px] font-semibold ${cls}">${escHtml(st ? st.charAt(0).toUpperCase() + st.slice(1) : 'Paid')}</span></td>
    </tr>`;
  }).join('');
}
window.renderAdminDashboard = renderAdminDashboard;

function renderDashboard() {
  const students = appState.students || [];
  const active = students.filter(s => s.accountStatus !== 'inactive');
  const todayStr = getTodayDateStr();
  const present = active.filter(s => getStudentAttendanceStatus(s, todayStr) === 'present').length;
  const absent = active.filter(s => getStudentAttendanceStatus(s, todayStr) === 'absent').length;
  const rate = active.length > 0 ? Math.round((present / active.length) * 100) : 0;

  const setT = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
  setT('stat-total-students', students.length);
  setT('stat-attendance-rate', `${rate}%`);
  setT('stat-present-count', `${present} Present`);
  setT('stat-absent-count', `${absent} Absent`);

  const curMonth = new Date().toISOString().slice(0, 7);
  setT('stat-new-admissions', students.filter(s => (s.joinDate || '').startsWith(curMonth)).length);
  setT('stat-pending-admissions', (appState.pendingAdmissions || []).filter(a => a.status === 'pending').length);
  setT('stat-belt-candidates', `${(appState.beltExams || []).filter(e => e.status === 'pending').length} Ready`);
  setT('stat-open-tickets', (appState.supportTickets || []).filter(t => !['closed', 'resolved'].includes(String(t.status || '').toLowerCase())).length);

  const ovDash = appState.globalOverview;
  const monthKey = todayStr.slice(0, 7);
  const verifiedFinDash = (appState.financials || []).filter(isVerifiedPaidFinancial);
  if (canViewTotalIncome() && !ovDash?.incomeRestricted) {
    const totalRev = ovDash && typeof ovDash.revenueThisMonth === 'number'
      ? ovDash.revenueThisMonth
      : verifiedFinDash.filter(f => String(f.date || '').startsWith(monthKey)).reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
    setT('stat-monthly-revenue', `${formatMoney(totalRev)}`);
  } else {
    setT('stat-monthly-revenue', '—');
  }

  let totalDues = 0;
  active.forEach(s => {
    const st = getStudentFeeStatus(s);
    if (st.key === 'due') totalDues += st.dueAmount;
  });
  setT('stat-total-dues-display', `${formatMoney(totalDues)}`);
}

// ==========================================
// ATTENDANCE (STUDENT & STAFF)
// ==========================================
function getTodayDateStr() {
  const d = new Date();
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

function isValidYmdDate(v) {
  return /^\d{4}-\d{2}-\d{2}$/.test(String(v || '').trim());
}

/**
 * Admission-date driven fee status:
 *  - admission date in future => upcoming (no dues yet)
 *  - admission date today/past => paid (paid == expected), due (paid < expected), advance (paid > expected)
 * Prefers backend-computed fee fields (feeStatusKey/feeDueAmount/feeAdvanceAmount/feeExpectedAmount/feePaidAmount).
 */
/** Money in the organisation's configured currency and locale. */
function formatMoney(amount) {
  const currency = appState.currency || appState.config?.currency || 'INR';
  const locale = appState.config?.locale || 'en-IN';
  const n = Number(amount) || 0;
  try {
    return new Intl.NumberFormat(locale, { style: 'currency', currency, minimumFractionDigits: 0, maximumFractionDigits: 2 }).format(n);
  } catch (e) {
    return `${currency} ${n.toLocaleString(locale)}`;
  }
}

function formatDate(value) {
  if (!value) return '';
  const d = new Date(/^\d{4}-\d{2}-\d{2}$/.test(String(value)) ? `${value}T00:00:00` : value);
  if (Number.isNaN(d.getTime())) return String(value);
  const locale = appState.config?.locale || 'en-IN';
  try { return d.toLocaleDateString(locale, { day: '2-digit', month: 'short', year: 'numeric' }); } catch (_) { return d.toDateString(); }
}

function orgMonthlyFee() {
  return parseFloat(appState.config?.monthlyFee) || 0;
}

function getStudentFeeStatus(student) {
  const today = getTodayDateStr();
  const expected = parseFloat(student.feeExpectedAmount) || parseFloat(student.monthlyFee) || orgMonthlyFee();
  const backendKey = String(student.feeStatusKey || '').toLowerCase();
  if (['upcoming', 'paid', 'due', 'advance'].includes(backendKey)) {
    return {
      key: backendKey,
      label: student.feeStatusLabel || (backendKey.charAt(0).toUpperCase() + backendKey.slice(1)),
      badgeClass: `status-${backendKey}`,
      dueAmount: Number(student.feeDueAmount) || 0,
      advanceAmount: Number(student.feeAdvanceAmount) || 0,
      expected,
      paid: Number(student.feePaidAmount) || 0,
      admissionDate: student.joinDate || student.admissionDate || ''
    };
  }
  const admRaw = String(student.joinDate || student.admissionDate || '').trim();
  const admissionDate = isValidYmdDate(admRaw) ? admRaw : today;
  const paid = (appState.financials || [])
    .filter(f => isVerifiedPaidFinancial(f) && String(f.studentId) === String(student.studentId))
    .reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
  if (admissionDate > today) {
    return { key: 'upcoming', label: 'Upcoming', badgeClass: 'status-upcoming', dueAmount: 0, advanceAmount: 0, expected, paid, admissionDate };
  }
  const diff = Math.round((paid - expected) * 100) / 100;
  if (diff < 0) return { key: 'due', label: 'Due', badgeClass: 'status-due', dueAmount: Math.abs(diff), advanceAmount: 0, expected, paid, admissionDate };
  if (diff > 0) return { key: 'advance', label: 'Advance', badgeClass: 'status-advance', dueAmount: 0, advanceAmount: diff, expected, paid, admissionDate };
  return { key: 'paid', label: 'Paid', badgeClass: 'status-paid', dueAmount: 0, advanceAmount: 0, expected, paid, admissionDate };
}

function renderFeeStatusBadge(student) {
  const st = getStudentFeeStatus(student);
  return `<span class="status-badge ${st.badgeClass} text-[10px]" title="Admission date: ${escHtml(st.admissionDate)} • Expected ${formatMoney(Number(st.expected))} • Paid ${formatMoney(Number(st.paid))}">${escHtml(st.label)}</span>`;
}

function getStudentAttendanceStatus(student, dateStr) {
  const targetDate = dateStr || getTodayDateStr();
  const rec = (appState.attendance || []).find(a => String(a.studentId) === String(student.studentId) && a.date === targetDate);
  return rec && rec.status ? rec.status : 'unmarked';
}

function renderAttendance() {
  const tbody = document.getElementById('attendance-table-body');
  if (!tbody) return;
  const dateInput = document.getElementById('attendance-date');
  let selectedDate = dateInput?.value || getTodayDateStr();
  if (dateInput && !dateInput.value) dateInput.value = selectedDate;

  const query = (document.getElementById('attendance-search-input')?.value || '').toLowerCase().trim();
  const beltFilter = document.getElementById('attendance-belt-filter')?.value || 'all';
  const branchFilter = document.getElementById('attendance-branch-filter')?.value || 'all';
  const canEdit = canUserAccessModule('attendance', 'create');

  const filtered = (appState.students || []).filter(s => {
    if (beltFilter !== 'all' && s.belt !== beltFilter) return false;
    if (branchFilter !== 'all' && oxyfitBranchOrDefault(s.branchId) !== branchFilter) return false;
    if (query && !(s.name || '').toLowerCase().includes(query) && !(s.studentId || '').toLowerCase().includes(query)) return false;
    return true;
  });

  if (filtered.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(5, 'fact_check', 'No attendance records found', 'No students match the selected filters.');
    updateAttendanceCounters(selectedDate, filtered);
    return;
  }

  tbody.innerHTML = filtered.map(s => {
    const curr = getStudentAttendanceStatus(s, selectedDate);
    return `
      <tr class="hover:bg-slate-50 transition ${s.accountStatus === 'inactive' ? 'opacity-60' : ''}">
        <td class="py-3.5 px-6">
          <div class="flex items-center gap-3">
            <img class="w-8 h-8 rounded-full object-cover border border-slate-200" src="${escHtml(s.avatar || DEFAULT_AVATAR)}" alt=""/>
            <div class="font-bold text-xs text-slate-900">${escHtml(s.name)}</div>
          </div>
        </td>
        <td class="py-3.5 px-6 font-mono font-bold text-slate-900 text-xs">${escHtml(s.studentId)}</td>
        <td class="py-3.5 px-6">
          <span class="px-1.5 py-0.5 bg-slate-100 text-slate-700 font-mono text-[10px] rounded-full font-bold mr-1">${escHtml(oxyfitBranchOrDefault(s.branchId))}</span>
          <span class="belt-badge ${getBeltClass(s.belt)}">${escHtml(s.belt)}</span>
        </td>
        <td class="py-3.5 px-6"><span class="status-badge status-${escHtml(curr)}">${escHtml(curr)}</span></td>
        <td class="py-3.5 px-6 text-right">
          ${!canEdit || s.accountStatus === 'inactive' ? `<span class="text-[10px] text-slate-400 font-bold uppercase">${s.accountStatus === 'inactive' ? 'Inactive' : 'Read-Only'}</span>` : `
            <div class="inline-flex items-center gap-1 bg-slate-100 p-1 rounded-lg">
              <button onclick="setStudentStatus('${escHtmlJs(s.id)}', 'present', '${escHtmlJs(selectedDate)}')" class="px-2.5 py-1 rounded-full text-[10px] font-bold transition ${curr === 'present' ? 'bg-emerald-600 text-white' : 'text-slate-600 hover:bg-slate-200'}">Present</button>
              <button onclick="setStudentStatus('${escHtmlJs(s.id)}', 'excused', '${escHtmlJs(selectedDate)}')" class="px-2.5 py-1 rounded-full text-[10px] font-bold transition ${curr === 'excused' ? 'bg-amber-500 text-white' : 'text-slate-600 hover:bg-slate-200'}">Excused</button>
              <button onclick="setStudentStatus('${escHtmlJs(s.id)}', 'absent', '${escHtmlJs(selectedDate)}')" class="px-2.5 py-1 rounded-full text-[10px] font-bold transition ${curr === 'absent' ? 'bg-red-600 text-white' : 'text-slate-600 hover:bg-slate-200'}">Absent</button>
            </div>
          `}
        </td>
      </tr>
    `;
  }).join('');

  updateAttendanceCounters(selectedDate, filtered);
}

function updateAttendanceCounters(dateStr, list) {
  const active = (list || appState.students || []).filter(s => s.accountStatus !== 'inactive');
  let p = 0, e = 0, a = 0;
  active.forEach(s => {
    const st = getStudentAttendanceStatus(s, dateStr);
    if (st === 'present') p++;
    else if (st === 'excused') e++;
    else if (st === 'absent') a++;
  });
  const setT = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
  setT('count-present', p);
  setT('count-excused', e);
  setT('count-absent', a);
}

window.setStudentStatus = async function (idStr, status, targetDate) {
  if (!canUserAccessModule('attendance', 'create')) {
    showLightbox({ title: 'Permission Denied', message: 'You do not have permission to mark attendance.', type: 'error' });
    return;
  }
  const student = appState.students.find(s => String(s.id) === String(idStr));
  if (!student || student.accountStatus === 'inactive') return;

  const dateStr = targetDate || document.getElementById('attendance-date')?.value || getTodayDateStr();
  const existing = (appState.attendance || []).find(a => String(a.studentId) === String(student.studentId) && a.date === dateStr);

  if (existing && !canUserAccessModule('attendance', 'edit')) {
    showLightbox({ title: 'Duplicate Attendance Prevented', message: 'Attendance is already marked for this student today. Correction permission is required to modify it.', type: 'warning' });
    return;
  }

  const res = await apiFetch('/api/attendance', {
    method: existing ? 'PUT' : 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ studentId: student.studentId, date: dateStr, status, allowUpdate: true, correctionReason: existing ? 'Tracker update' : '' })
  });
  const data = await res.json();
  if (!res.ok) {
    showToast(data.error || 'Failed to update attendance.');
    return;
  }

  if (existing) {
    existing.status = status;
  } else {
    appState.attendance.unshift({ id: Date.now(), studentId: student.studentId, studentName: student.name, branchId: student.branchId || oxyfitDefaultBranchId(), date: dateStr, time: new Date().toLocaleTimeString(), status });
  }
  if (dateStr === getTodayDateStr()) student.status = status;

  if ((student.email || student.contactEmail) && (status === 'present' || status === 'absent')) {
    apiFetch('/api/attendance/notify', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ studentId: student.studentId, studentName: student.name, studentEmail: student.email || student.contactEmail, status, date: dateStr, time: new Date().toLocaleTimeString() })
    }).catch(() => {});
  }

  logActivity(`Attendance Marked (${dateStr}): ${student.name}`, `${student.studentId} -> ${status.toUpperCase()}`, 'attendance');
  renderAllViews();
  showToast(`Marked ${student.name} as ${status.toUpperCase()} for ${dateStr}.`);
};

async function markBulkAttendance(status) {
  const dateStr = document.getElementById('attendance-date')?.value || getTodayDateStr();
  const branchFilter = document.getElementById('attendance-branch-filter')?.value || 'all';
  const targets = (appState.students || []).filter(s => s.accountStatus !== 'inactive' && (branchFilter === 'all' || oxyfitBranchOrDefault(s.branchId) === branchFilter));
  const canEdit = canUserAccessModule('attendance', 'edit');
  const existingByStudent = new Map();
  (appState.attendance || []).forEach(a => {
    if (a.date === dateStr) existingByStudent.set(String(a.studentId), a);
  });
  let count = 0;
  let skipped = 0;
  for (const s of targets) {
    const existing = existingByStudent.get(String(s.studentId));
    if (existing && !canEdit) { skipped++; continue; }
    const res = await apiFetch('/api/attendance', {
      method: existing ? 'PUT' : 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        studentId: s.studentId,
        date: dateStr,
        status,
        allowUpdate: true,
        correctionReason: existing ? 'Bulk attendance update' : ''
      })
    });
    if (res.ok) count++;
    else if (res.status === 409) skipped++;
  }
  await loadDatabase();
  await renderAllViews();
  showToast(skipped > 0
    ? `Updated attendance for ${count} students (${skipped} skipped — already marked and you lack correction permission).`
    : `Updated attendance for ${count} students.`);
}

function setupAttendanceTrackerEvents() {
  document.getElementById('attendance-date')?.addEventListener('change', renderAttendance);
  document.getElementById('btn-attendance-today')?.addEventListener('click', () => {
    const el = document.getElementById('attendance-date');
    if (el) el.value = getTodayDateStr();
    renderAttendance();
  });
  document.getElementById('attendance-search-input')?.addEventListener('input', renderAttendance);
  document.getElementById('attendance-belt-filter')?.addEventListener('change', renderAttendance);
  document.getElementById('mark-all-present-btn')?.addEventListener('click', () => markBulkAttendance('present'));
  document.getElementById('export-attendance-csv')?.addEventListener('click', () => exportDataset('attendance', 'csv'));
}

// Staff Attendance (ADMIN sticks at top & all Attendance options disabled; rest below)
function renderStaffAttendance() {
  const tbody = document.getElementById('staff-attendance-table-body');
  if (!tbody) return;
  const dateEl = document.getElementById('staff-attendance-date');
  const selectedDate = dateEl?.value || getTodayDateStr();
  if (dateEl && !dateEl.value) dateEl.value = selectedDate;

  const isAdminAcc = (u) => {
    const r = normalizeRoleKey(u.role);
    const un = String(u.username || '').toLowerCase();
    return un === 'admin' || r === 'admin';
  };

  const staffList = (appState.users || [])
    .filter(u => !isSuperAdminRole(u.role) && !isMemberPortalRole(u.role) && String(u.status || 'active').toLowerCase() !== 'retired')
    .slice()
    .sort((a, b) => {
      const aAdm = isAdminAcc(a) ? 0 : 1;
      const bAdm = isAdminAcc(b) ? 0 : 1;
      if (aAdm !== bAdm) return aAdm - bAdm;
      return String(a.name || '').localeCompare(String(b.name || ''));
    });

  if (staffList.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(6, 'badge', 'No Staff Found', 'Create staff accounts to track daily staff attendance.');
    return;
  }
  const canMark = canUserAccessModule('attendance', 'create');

  tbody.innerHTML = staffList.map(u => {
    const stfId = u.staffId || u.id;
    const isAdminRow = isAdminAcc(u);
    const rec = (appState.staffAttendance || []).find(sa => (sa.staffId === stfId || sa.userId === u.id) && sa.date === selectedDate);
    const st = isAdminRow ? 'exempt' : (rec?.status || 'unmarked');
    return `
      <tr class="${isAdminRow ? 'bg-amber-50/60 border-b-2 border-amber-200' : 'hover:bg-slate-50'}">
        <td class="py-3 px-6 font-semibold text-slate-900">
          ${escHtml(u.name)}
          ${isAdminRow ? '<span class="ml-1.5 px-1.5 py-0.5 text-[9px] font-mono bg-amber-100 text-amber-800 border border-amber-300 rounded-[12px]">STICKY ADMIN</span>' : ''}
        </td>
        <td class="py-3 px-6"><span class="font-mono text-blue-600 font-semibold">${escHtml(stfId)}</span> • <span class="role-badge role-${escHtml(u.role)}">${escHtml((u.role || '').toUpperCase())}</span></td>
        <td class="py-3 px-6 font-mono text-xs">${escHtml(oxyfitBranchOrDefault(u.branchId))}</td>
        <td class="py-3 px-6"><span class="status-badge ${isAdminRow ? 'status-unmarked' : `status-${escHtml(st)}`}">${isAdminRow ? 'ADMIN EXEMPT' : escHtml(st)}</span></td>
        <td class="py-3 px-6 font-mono text-slate-500">${isAdminRow ? '—' : escHtml(rec?.time || '-')}</td>
        <td class="py-3 px-6 text-right">
          ${isAdminRow ? `
            <div class="inline-flex gap-1 bg-slate-100 p-1 rounded-[12px] opacity-55 cursor-not-allowed" title="All attendance options are disabled for Admin">
              <button type="button" disabled class="px-2 py-1 rounded-[12px] text-[10px] font-medium text-slate-400 cursor-not-allowed">Present</button>
              <button type="button" disabled class="px-2 py-1 rounded-[12px] text-[10px] font-medium text-slate-400 cursor-not-allowed">Half-Day</button>
              <button type="button" disabled class="px-2 py-1 rounded-[12px] text-[10px] font-medium text-slate-400 cursor-not-allowed">Absent</button>
            </div>
          ` : (canMark ? `
            <div class="inline-flex gap-1 bg-slate-100 p-1 rounded-[12px]">
              <button type="button" onclick="markStaffAttendance('${escHtmlJs(u.id)}', 'present')" class="px-2 py-1 rounded-[12px] text-[10px] font-semibold ${st === 'present' ? 'bg-emerald-600 text-white' : 'text-slate-700'}">Present</button>
              <button type="button" onclick="markStaffAttendance('${escHtmlJs(u.id)}', 'half_day')" class="px-2 py-1 rounded-[12px] text-[10px] font-semibold ${st === 'half_day' ? 'bg-amber-500 text-white' : 'text-slate-700'}">Half-Day</button>
              <button type="button" onclick="markStaffAttendance('${escHtmlJs(u.id)}', 'absent')" class="px-2 py-1 rounded-[12px] text-[10px] font-semibold ${st === 'absent' ? 'bg-red-600 text-white' : 'text-slate-700'}">Absent</button>
            </div>
          ` : '<span class="text-slate-400">Read-Only</span>')}
        </td>
      </tr>
    `;
  }).join('');
}

window.markStaffAttendance = async function (userId, status) {
  const date = document.getElementById('staff-attendance-date')?.value || getTodayDateStr();
  const res = await apiFetch('/api/staff-attendance', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ userId, date, status })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    await loadDatabase();
    renderStaffAttendance();
    showToast(data.message);
  } else {
    showToast(data.error || 'Failed to mark staff attendance.');
  }
};

// ==========================================
// QR KIOSK SCANNER
// ==========================================
function setupKioskScanner() {
  document.getElementById('toggle-camera-btn')?.addEventListener('click', toggleCameraScanner);
  document.getElementById('manual-qr-submit')?.addEventListener('click', () => {
    const inp = document.getElementById('manual-qr-input');
    if (inp && inp.value.trim()) {
      processScannedQR(inp.value.trim());
      inp.value = '';
    }
  });
}

async function startAutoKioskCamera() {
  if (!cameraStream) await toggleCameraScanner();
}

async function toggleCameraScanner() {
  const video = document.getElementById('qr-video');
  const placeholder = document.getElementById('camera-placeholder');
  const btn = document.getElementById('toggle-camera-btn');
  const statusText = document.getElementById('camera-status-text');
  const retryBtn = document.getElementById('retry-camera-btn');

  if (cameraStream) { stopCamera(); if (btn) btn.innerHTML = `<span class="material-symbols-outlined text-sm">videocam</span><span>Toggle Camera Scanner</span>`; return; }

  try {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) throw new Error('Camera unavailable');
    if (statusText) statusText.textContent = 'Initializing device camera...';
    cameraStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
    if (video) {
      video.srcObject = cameraStream;
      video.classList.remove('hidden');
      placeholder?.classList.add('hidden');
      if (btn) btn.innerHTML = `<span class="material-symbols-outlined text-sm">videocam_off</span><span>Stop Camera Scanner</span>`;
      startLiveQRFrameScanner();
    }
  } catch (err) {
    if (statusText) statusText.textContent = 'Camera unavailable. Use manual Member ID input below.';
    retryBtn?.classList.remove('hidden');
  }
}

function stopCamera() {
  if (cameraStream) { cameraStream.getTracks().forEach(t => t.stop()); cameraStream = null; }
  if (animFrameId) { cancelAnimationFrame(animFrameId); animFrameId = null; }
  document.getElementById('qr-video')?.classList.add('hidden');
  document.getElementById('camera-placeholder')?.classList.remove('hidden');
}

function startLiveQRFrameScanner() {
  const video = document.getElementById('qr-video');
  const canvas = document.getElementById('qr-canvas');
  if (!video || !canvas) return;
  const ctx = canvas.getContext('2d');
  function scanFrame() {
    if (video.readyState === video.HAVE_ENOUGH_DATA && typeof jsQR !== 'undefined') {
      canvas.height = video.videoHeight;
      canvas.width = video.videoWidth;
      ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
      const imageData = ctx.getImageData(0, 0, canvas.width, canvas.height);
      const code = jsQR(imageData.data, imageData.width, imageData.height, { inversionAttempts: 'dontInvert' });
      if (code && code.data) processScannedQR(code.data);
    }
    if (cameraStream) animFrameId = requestAnimationFrame(scanFrame);
  }
  animFrameId = requestAnimationFrame(scanFrame);
}

function getStudentPublicRef(studentOrId) {
  const idStr = typeof studentOrId === 'object' ? String(studentOrId.studentId || studentOrId.id || '') : String(studentOrId || '');
  let hash = 0;
  for (let i = 0; i < idStr.length; i++) { hash = ((hash << 5) - hash) + idStr.charCodeAt(i); hash |= 0; }
  const prefix = String(appState.config?.appTitle || 'OxyFit').replace(/[^A-Za-z0-9]/g, '') || 'OxyFit';
  return `${prefix}STD-${Math.abs(hash).toString(36).toUpperCase().padStart(4, 'X').slice(-4)}`;
}

async function processScannedQR(qrCodeStr) {
  const cleanCode = qrCodeStr.trim().toUpperCase();
  const lastResultBox = document.getElementById('kiosk-last-result');
  const student = (appState.students || []).find(s =>
    String(s.studentId).toUpperCase() === cleanCode ||
    String(s.id).toUpperCase() === cleanCode ||
    getStudentPublicRef(s).toUpperCase() === cleanCode ||
    cleanCode.includes(getStudentPublicRef(s).toUpperCase())
  );

  if (!student) {
    if (lastResultBox) lastResultBox.innerHTML = `<div class="p-4 bg-red-50 border border-red-200 rounded-xl text-center"><h4 class="font-extrabold text-sm text-red-800">Unrecognized ID: ${escHtml(cleanCode)}</h4></div>`;
    return;
  }
  if (student.accountStatus === 'inactive') {
    if (lastResultBox) lastResultBox.innerHTML = `<div class="p-4 bg-slate-100 border border-slate-300 rounded-xl text-center"><h4 class="font-extrabold text-sm text-slate-800">Account Inactive: ${escHtml(student.name)}</h4></div>`;
    return;
  }

  const today = getTodayDateStr();
  const res = await apiFetch('/api/attendance', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ studentId: student.studentId, date: today, status: 'present' })
  });
  const data = await res.json();
  if (!res.ok) {
    if (lastResultBox) lastResultBox.innerHTML = `<div class="p-4 bg-amber-50 border border-amber-200 rounded-xl text-center"><h4 class="font-extrabold text-sm text-amber-900">Already Checked In</h4><p class="text-xs text-amber-800">${escHtml(data.error || '')}</p></div>`;
    return;
  }

  if (lastResultBox) {
    lastResultBox.innerHTML = `<div class="p-4 bg-emerald-50 border border-emerald-200 rounded-xl space-y-2 text-center"><h4 class="font-extrabold text-base text-emerald-950">${escHtml(student.name)}</h4><div class="text-xs font-mono font-bold text-emerald-700">VERIFIED (${escHtml(student.studentId)})</div></div>`;
  }
  await loadDatabase();
  renderAllViews();
  showToast(`Check-In verified for ${student.name}`);
}

function renderKioskLogs() {
  const container = document.getElementById('kiosk-recent-list');
  if (!container) return;
  const list = (appState.attendance || []).slice(0, 6);
  if (list.length === 0) { container.innerHTML = `<div class="py-4 text-center text-slate-400 text-xs">No scan records today.</div>`; return; }
  container.innerHTML = list.map(a => `
    <div class="py-2.5 flex items-center justify-between">
      <div><div class="font-bold text-slate-900">${escHtml(a.studentName)}</div><div class="text-[10px] text-slate-400 font-mono">${escHtml(a.studentId)} • ${escHtml(a.time || a.timestamp || '')}</div></div>
      <span class="status-badge status-${escHtml(a.status || 'present')}">${escHtml(a.status || 'present')}</span>
    </div>
  `).join('');
}

// ==========================================
// STUDENT DIRECTORY, PAGINATION & BULK ACTIONS
// ==========================================
let selectedStudentIds = new Set();

function setupDirectorySearchAndFilters() {
  ['dir-search-input', 'dir-belt-filter', 'dir-status-filter', 'dir-branch-filter', 'dir-sort-select'].forEach(id => {
    document.getElementById(id)?.addEventListener(id === 'dir-search-input' ? 'input' : 'change', () => {
      appState.directoryPage = 1;
      renderDirectory();
    });
  });
}

window.toggleSelectAllStudents = function (masterCb) {
  const select = !!(masterCb && masterCb.checked);
  document.querySelectorAll('.student-select-checkbox').forEach(cb => {
    cb.checked = select;
    const id = cb.getAttribute('data-id');
    if (id) { if (select) selectedStudentIds.add(id); else selectedStudentIds.delete(id); }
  });
  updateStudentSelectionUI();
};

window.toggleStudentSelection = function (studentId) {
  const cb = document.querySelector(`.student-select-checkbox[data-id="${CSS.escape(String(studentId))}"]`);
  if (cb) {
    // Trust the actual checkbox state (avoids toggle desync on rapid clicks)
    if (cb.checked) selectedStudentIds.add(String(studentId));
    else selectedStudentIds.delete(String(studentId));
  } else if (selectedStudentIds.has(String(studentId))) {
    selectedStudentIds.delete(String(studentId));
  } else {
    selectedStudentIds.add(String(studentId));
  }
  updateStudentSelectionUI();
};

function pruneStudentSelection() {
  const validIds = new Set((appState.students || []).map(s => String(s.id)));
  for (const id of Array.from(selectedStudentIds)) {
    if (!validIds.has(String(id))) selectedStudentIds.delete(id);
  }
}

function updateStudentSelectionUI() {
  pruneStudentSelection();
  const bulkBar = document.getElementById('student-bulk-actions-bar');
  const countEl = document.getElementById('selected-students-count');
  if (countEl) countEl.textContent = `${selectedStudentIds.size} Athlete${selectedStudentIds.size === 1 ? '' : 's'} Selected`;
  bulkBar?.classList.toggle('hidden', selectedStudentIds.size === 0);

  const masterCb = document.getElementById('select-all-students-checkbox');
  if (masterCb) {
    const boxes = Array.from(document.querySelectorAll('.student-select-checkbox'));
    const checkedCount = boxes.filter(cb => cb.checked).length;
    masterCb.checked = boxes.length > 0 && checkedCount === boxes.length;
    masterCb.indeterminate = checkedCount > 0 && checkedCount < boxes.length;
    masterCb.disabled = boxes.length === 0;
  }
}

window.bulkChangeStudentBranch = async function () {
  if (selectedStudentIds.size === 0) return;
  const branchOptions = (appState.branches || []).map(b => ({ value: b.code || b.id, label: `${b.name} (${b.code || b.id})` }));
  if (branchOptions.length === 0) branchOptions.push({ value: oxyfitDefaultBranchId(), label: `Default branch (${oxyfitDefaultBranchId()})` });

  const result = await showCustomPrompt({
    title: 'Move Selected Members to Branch',
    message: `Select target branch for ${selectedStudentIds.size} selected student(s):`,
    confirmText: 'Update Branch',
    fields: [{ name: 'branchId', label: 'Target Branch', type: 'select', options: branchOptions, value: branchOptions[0].value, required: true }]
  });
  if (!result) return;

  const res = await apiFetch('/api/students/bulk-branch', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ branchId: result.branchId, studentIds: Array.from(selectedStudentIds) })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    selectedStudentIds.clear();
    await loadDatabase();
    renderAllViews();
    showToast(data.message);
  } else {
    showToast(data.error || 'Failed to update branch.');
  }
};

function exportStudentsToCSV(list) {
  const rows = (list || appState.students || []);
  if (rows.length === 0) { showToast('No students to export.'); return; }
  const headers = ['Member ID', 'Name', tTerm('level', 'Level'), 'Gender', 'DOB', 'Phone', 'Email', 'Branch', 'Monthly Fee', 'Join Date', 'Status'];
  const csvRows = [headers.join(',')];
  rows.forEach(s => {
    const vals = [s.studentId, s.name, s.belt, s.gender, s.dob, s.phone || s.contactPhone, s.email || s.contactEmail, s.branchId || oxyfitDefaultBranchId(), s.monthlyFee || orgMonthlyFee(), s.joinDate, s.accountStatus || 'active'];
    csvRows.push(vals.map(v => `"${String(v ?? '').replace(/"/g, '""')}"`).join(','));
  });
  const blob = new Blob(["\uFEFF" + csvRows.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `${String(appState.config?.appTitle || 'OxyFit').replace(/[^A-Za-z0-9]+/g, '_')}_Students_${getTodayDateStr()}.csv`;
  a.click();
  showToast(`Exported ${rows.length} student records.`);
}
window.exportStudentsToCSV = exportStudentsToCSV;

window.bulkExportSelectedStudents = function () {
  if (selectedStudentIds.size === 0) { showToast('Please select at least one student.'); return; }
  const list = appState.students.filter(s => selectedStudentIds.has(String(s.id)) || selectedStudentIds.has(String(s.studentId)));
  exportStudentsToCSV(list);
};

window.bulkSendIdCardsEmail = async function () {
  if (selectedStudentIds.size === 0) return;
  const list = appState.students.filter(s => selectedStudentIds.has(String(s.id)) || selectedStudentIds.has(String(s.studentId)));
  let count = 0;
  for (const s of list) {
    const em = s.email || s.contactEmail;
    if (em) {
      const r = await apiFetch('/api/students/idcard-email', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ studentId: s.studentId, targetEmail: em, targetName: s.name, belt: s.belt })
      });
      if (r.ok) count++;
    }
  }
  showToast(`Dispatched Digital ID Card emails to ${count} students.`);
};

function renderDirectory() {
  const tbody = document.getElementById('student-directory-table-body');
  const pagEl = document.getElementById('directory-pagination');
  if (!tbody) return;

  const query = (document.getElementById('dir-search-input')?.value || '').trim().toLowerCase();
  const selectedBelt = document.getElementById('dir-belt-filter')?.value || 'all';
  const selectedStatus = document.getElementById('dir-status-filter')?.value || 'all';
  const selectedBranch = document.getElementById('dir-branch-filter')?.value || 'all';
  const sortBy = document.getElementById('dir-sort-select')?.value || 'newest';

  let filtered = (appState.students || []).filter(s => {
    if (selectedBelt !== 'all' && s.belt !== selectedBelt) return false;
    if (selectedBranch !== 'all' && oxyfitBranchOrDefault(s.branchId) !== selectedBranch) return false;
    if (selectedStatus === 'active' && s.accountStatus === 'inactive') return false;
    if (selectedStatus === 'inactive' && s.accountStatus !== 'inactive') return false;
    if (selectedStatus === 'due' && (s.accountStatus === 'inactive' || getStudentFeeStatus(s).key !== 'due')) return false;
    if (query) {
      return (s.name || '').toLowerCase().includes(query) ||
        (s.studentId || '').toLowerCase().includes(query) ||
        (s.phone || s.contactPhone || '').toLowerCase().includes(query) ||
        (s.email || s.contactEmail || '').toLowerCase().includes(query);
    }
    return true;
  });

  if (sortBy === 'name_asc') filtered.sort((a, b) => (a.name || '').localeCompare(b.name || ''));
  else if (sortBy === 'id_asc') filtered.sort((a, b) => (a.studentId || '').localeCompare(b.studentId || ''));
  else if (sortBy === 'belt') {
    const order = getMemberLevelOptions();
    const rank = (v) => { const i = order.indexOf(v || ''); return i === -1 ? order.length : i; };
    filtered.sort((a, b) => rank(a.belt) - rank(b.belt) || (a.belt || '').localeCompare(b.belt || ''));
  }

  const total = filtered.length;
  const pageSize = appState.directoryPageSize || 25;
  const totalPages = Math.max(1, Math.ceil(total / pageSize));
  if (appState.directoryPage > totalPages) appState.directoryPage = totalPages;
  const startIdx = (appState.directoryPage - 1) * pageSize;
  const pageItems = filtered.slice(startIdx, startIdx + pageSize);

  const canEdit = canUserAccessModule('students', 'edit');
  const canDelete = canUserAccessModule('students', 'delete');

  if (pageItems.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(6, 'groups', 'No Registered Members Found', 'Register a new student or adjust your search filters.');
  } else {
    tbody.innerHTML = pageItems.map(s => {
      const isInactive = s.accountStatus === 'inactive';
      const isChecked = selectedStudentIds.has(String(s.id));
      return `
        <tr class="hover:bg-slate-50 transition cursor-pointer ${isInactive ? 'opacity-60' : ''}" onclick="if(!event.target.closest('input,button,a,.oxy-row-actions'))openStudentDetailsModal('${escHtmlJs(s.id)}')">
          <td class="py-3 px-3 sm:px-4 w-10 text-center" onclick="event.stopPropagation()">
            <input type="checkbox" data-id="${escHtml(s.id)}" class="student-select-checkbox oxy-check cursor-pointer" ${isChecked ? 'checked' : ''} onchange="toggleStudentSelection('${escHtmlJs(s.id)}')" aria-label="Select ${escHtml(s.name)}"/>
          </td>
          <td class="py-3 px-3 sm:px-4 font-mono font-bold text-red-600 text-xs">${escHtml(s.studentId)}</td>
          <td class="py-3 px-3 sm:px-4">
            <div class="flex items-center gap-2.5">
              <img class="w-8 h-8 rounded-full object-cover border border-slate-200 shrink-0" src="${escHtml(s.avatar || DEFAULT_AVATAR)}" alt=""/>
              <div><div class="font-bold text-xs text-slate-900 hover:text-red-600">${escHtml(s.name)}</div><div class="text-[10px] text-slate-400">Admitted: ${escHtml(s.joinDate || 'N/A')}</div></div>
            </div>
          </td>
          <td class="py-3 px-3 sm:px-4">
            <span class="px-1.5 py-0.5 bg-slate-100 text-slate-700 font-mono text-[10px] rounded-full font-bold mr-1">${escHtml(oxyfitBranchOrDefault(s.branchId))}</span>
            <span class="belt-badge ${getBeltClass(s.belt)} text-[10px]">${escHtml(s.belt)}</span>
          </td>
          <td class="py-3 px-3 sm:px-4 text-xs text-slate-600 hidden md:table-cell">
            <div class="font-mono font-bold text-slate-900 text-[11px]">${escHtml(s.contactPhone || s.phone || 'N/A')}</div>
            <div class="text-[10px] text-slate-400 truncate max-w-[150px]">${escHtml(s.contactEmail || s.email || '')}</div>
          </td>
          <td class="py-3 px-3 sm:px-4"><div class="flex flex-col items-start gap-1"><span class="status-badge ${isInactive ? 'status-inactive' : 'status-active'} text-[10px]">${isInactive ? 'Inactive' : 'Active'}</span>${renderFeeStatusBadge(s)}</div></td>
        </tr>
      `;
    }).join('');
  }

  if (pagEl) {
    pagEl.innerHTML = `
      <span class="text-slate-500 font-medium">Showing ${total === 0 ? 0 : startIdx + 1}–${Math.min(startIdx + pageSize, total)} of ${total} ${escHtml(tTerm('member_plural', 'Members').toLowerCase())}</span>
      <div class="flex items-center gap-1.5">
        <button type="button" ${appState.directoryPage <= 1 ? 'disabled' : ''} onclick="appState.directoryPage--; renderDirectory()" class="px-2.5 py-1 bg-white border border-slate-200 rounded-lg font-bold disabled:opacity-40">Prev</button>
        <span class="px-2 font-mono font-bold">Page ${appState.directoryPage} / ${totalPages}</span>
        <button type="button" ${appState.directoryPage >= totalPages ? 'disabled' : ''} onclick="appState.directoryPage++; renderDirectory()" class="px-2.5 py-1 bg-white border border-slate-200 rounded-lg font-bold disabled:opacity-40">Next</button>
      </div>
    `;
  }
  updateStudentSelectionUI();
}

// ==========================================
// STUDENT DETAILS, EDIT, DELETE & ID CARDS
// ==========================================
function setupStudentDetailsModal() {
  const close = () => closeSpecificModal('student-details-modal');
  document.getElementById('close-sd-modal')?.addEventListener('click', close);
  document.getElementById('btn-close-sd-modal')?.addEventListener('click', close);
  document.querySelectorAll('.sd-tab-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      const target = btn.getAttribute('data-sd-tab');
      if (target === 'fees' && !canUserAccessModule('financials', 'view')) {
        showLightbox({ title: 'Access Restricted', message: 'Financial details are restricted.', type: 'warning' });
        return;
      }
      switchStudentDetailTab(target);
    });
  });
}

function switchStudentDetailTab(tabKey) {
  appState.activeStudentDetailTab = tabKey;
  document.querySelectorAll('.sd-tab-btn').forEach(btn => {
    const active = btn.getAttribute('data-sd-tab') === tabKey;
    btn.className = active
      ? 'sd-tab-btn px-4 py-3 border-b-2 border-red-600 text-red-600 flex items-center gap-1.5 font-bold'
      : 'sd-tab-btn px-4 py-3 border-b-2 border-transparent text-slate-600 flex items-center gap-1.5 font-bold';
  });
  document.querySelectorAll('.sd-tab-content').forEach(c => c.classList.toggle('hidden', c.id !== `sd-tab-${tabKey}`));
}

function buildVerifyUrl(memberCode) {
  const configured = String((appState.config && appState.config.siteUrl) || '').trim();
  const base = (configured || appUrl('')).replace(/\/+$/, '');
  return `${base}/verify?id=${encodeURIComponent(memberCode || '')}`;
}

async function generateStudentQRCodeBase64(memberCode) {
  const verifyUrl = buildVerifyUrl(memberCode);
  if (typeof QRCode !== 'undefined' && QRCode.toDataURL) {
    try { return await QRCode.toDataURL(verifyUrl, { width: 512, margin: 2, errorCorrectionLevel: 'M' }); } catch (e) {}
  }
  return `https://api.qrserver.com/v1/create-qr-code/?size=512x512&ecc=M&data=${encodeURIComponent(verifyUrl)}`;
}

window.copyVerifyLink = async function (memberCode) {
  const url = buildVerifyUrl(memberCode);
  try {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      await navigator.clipboard.writeText(url);
    } else {
      const ta = document.createElement('textarea');
      ta.value = url; ta.style.position = 'fixed'; ta.style.left = '-9999px';
      document.body.appendChild(ta); ta.select(); document.execCommand('copy'); ta.remove();
    }
    showToast(`Verify link copied: ${url}`);
  } catch (e) {
    showLightbox({ title: 'Verify Link', message: url, type: 'info' });
  }
};

window.openStudentDetailsModal = async function (studentIdStr, options = {}) {
  const paymentCtx = options.paymentContext || null;
  const student = (appState.students || []).find(s => String(s.id) === String(studentIdStr) || s.studentId === studentIdStr)
    || options.member
    || (paymentCtx && paymentCtx.student)
    || null;
  if (!student) return;
  appState.currentDetailStudentId = student.id || student.studentId;
  appState.currentProfilePaymentContext = paymentCtx;

  const isInactive = student.accountStatus === 'inactive';
  document.getElementById('sd-header-photo').src = student.avatar || DEFAULT_AVATAR;
  document.getElementById('sd-header-name').textContent = student.name;
  document.getElementById('sd-header-id').textContent = student.studentId;
  const beltEl = document.getElementById('sd-header-belt');
  if (beltEl) { beltEl.textContent = student.belt; beltEl.className = `belt-badge ${getBeltClass(student.belt)} text-[10px]`; }
  const stEl = document.getElementById('sd-header-status');
  if (stEl) { stEl.textContent = isInactive ? 'Inactive' : 'Active'; stEl.className = `status-badge ${isInactive ? 'status-inactive' : 'status-active'} text-[9px]`; }

  document.getElementById('sd-gender').textContent = student.gender || 'N/A';
  document.getElementById('sd-dob').textContent = student.dob || 'N/A';
  document.getElementById('sd-joindate').textContent = student.joinDate || 'N/A';
  const sdFeeSt = getStudentFeeStatus(student);
  const sdFeeBadge = document.getElementById('sd-fee-status-badge');
  if (sdFeeBadge) { sdFeeBadge.textContent = sdFeeSt.label; sdFeeBadge.className = `status-badge ${sdFeeSt.badgeClass} text-[10px]`; }
  const sdNote = document.getElementById('sd-fee-status-note');
  if (sdNote) sdNote.textContent = sdFeeSt.key === 'upcoming' ? `Upcoming admission (${sdFeeSt.admissionDate}) — no dues yet` : sdFeeSt.key === 'due' ? `Pending dues: ${formatMoney(sdFeeSt.dueAmount)}` : sdFeeSt.key === 'advance' ? `Advance balance: ${formatMoney(sdFeeSt.advanceAmount)}` : 'All dues cleared';
  const sdDueEl = document.getElementById('sd-fee-due');
  if (sdDueEl) sdDueEl.textContent = `${formatMoney(Number(sdFeeSt.key === 'due' ? sdFeeSt.dueAmount : 0))}`;
  document.getElementById('sd-account-status').textContent = isInactive ? 'INACTIVE' : 'ACTIVE';
  document.getElementById('sd-contact-name').textContent = student.contactName || student.parentName || student.name;
  document.getElementById('sd-phone').textContent = student.contactPhone || student.phone || 'N/A';
  document.getElementById('sd-email').textContent = student.contactEmail || student.email || 'N/A';
  document.getElementById('sd-full-address').textContent = [student.address, student.city, student.state, student.pincode].filter(Boolean).join(', ') || 'N/A';
  document.getElementById('sd-emerg-name').textContent = student.emergName || 'N/A';
  document.getElementById('sd-emerg-phone').textContent = student.emergPhone || 'N/A';

  document.getElementById('sd-tab-btn-fees')?.classList.toggle('hidden', !canUserAccessModule('financials', 'view'));
  document.getElementById('sd-plan-fee').textContent = formatMoney(Number(student.monthlyFee || orgMonthlyFee()));
  const sInvoices = paymentCtx
    ? (Array.isArray(paymentCtx.invoices) ? paymentCtx.invoices : [])
    : (appState.financials || []).filter(f => String(f.studentId) === String(student.studentId));
  const totalPaid = sInvoices.reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
  document.getElementById('sd-total-paid').textContent = formatMoney(totalPaid);

  const highlightInvoiceId = paymentCtx ? String(paymentCtx.highlightInvoiceId || '') : '';
  const invBody = document.getElementById('sd-invoices-list');
  if (invBody) {
    invBody.innerHTML = sInvoices.length === 0 ? `<tr><td colspan="5" class="py-4 text-center text-slate-400">No invoices found.</td></tr>` :
      sInvoices.map(inv => {
        const invKey = String(inv.id || inv.invoiceId || '');
        const isHighlight = !!highlightInvoiceId && (invKey === highlightInvoiceId || String(inv.invoiceId || '') === highlightInvoiceId || String(inv.transactionRef || '') === highlightInvoiceId);
        return `
        <tr class="${isHighlight ? 'oxy-txn-highlight' : ''}" data-invoice-id="${escHtml(invKey)}"${isHighlight ? ' data-highlighted-transaction="true" aria-current="true"' : ''}>
          <td class="py-2.5 px-4 font-mono font-bold text-red-600">${escHtml(inv.invoiceId || inv.id)}${isHighlight ? '<div class="text-[9px] font-sans font-bold uppercase tracking-wide text-amber-700 mt-0.5">Selected payment</div>' : ''}</td>
          <td class="py-2.5 px-4">${escHtml(formatDate(inv.date || inv.dueDate))}</td>
          <td class="py-2.5 px-4">${escHtml(inv.paymentMethod)}</td>
          <td class="py-2.5 px-4 font-bold text-emerald-700">${escHtml(formatMoney(Number(inv.finalPaid ?? inv.amount ?? 0)))}</td>
          <td class="py-2.5 px-4 text-right"><button onclick="openReceiptModal('${escHtmlJs(inv.id)}')" class="px-2.5 py-1 bg-red-50 text-red-600 font-bold text-[10px] rounded-full">Receipt</button></td>
        </tr>`;
      }).join('');
  }

  const txnCtxEl = document.getElementById('sd-txn-context');
  if (txnCtxEl) {
    if (paymentCtx) {
      const rec = paymentCtx.order || paymentCtx.partial || {};
      const isPartial = String(paymentCtx.type || '') === 'partial';
      const amount = isPartial
        ? Number(rec.approvedAmount || rec.requestedAmount || 0)
        : Number(rec.finalPaid ?? rec.orderAmount ?? 0);
      const statusRaw = String(rec.status || '').toLowerCase();
      const statusLabel = isPartial
        ? ({ requested: 'Awaiting decision', approved: 'Approved', rejected: 'Declined', revoked: 'Revoked', expired: 'Expired' }[statusRaw] || statusRaw || '—')
        : ({ pending: 'Verifying', paid: 'Approved', failed: 'Rejected', expired: 'Expired' }[statusRaw] || statusRaw || '—');
      const providerLabel = String(rec.provider || (isPartial ? 'Partial request' : 'Payment')).replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
      const ref = String(rec.transactionRef || rec.customerUpi || rec.id || '');
      txnCtxEl.innerHTML = `
        <div class="min-w-0 flex-1">
          <div><strong>${isPartial ? 'Partial payment request' : 'Payment verification record'}</strong> — ${escHtml(formatMoney(amount))} · ${escHtml(providerLabel)} · <strong>${escHtml(statusLabel)}</strong></div>
          <div class="oxy-txn-context-meta">
            <span>Record: <span class="font-mono">${escHtml(String(rec.id || paymentCtx.order?.id || paymentCtx.partial?.id || ''))}</span></span>
            <span>Reference: <span class="font-mono">${escHtml(ref || '—')}</span></span>
            <span>${highlightInvoiceId ? 'Matching receipt is highlighted below.' : (isPartial ? 'Partial approvals apply to the member\'s next fee payments.' : 'No matching fee receipt was recorded yet.')}</span>
          </div>
        </div>
        <span class="oxy-txn-context-pill">${escHtml(isPartial ? 'Partial request' : 'Verification')}</span>`;
      txnCtxEl.classList.remove('hidden');
    } else {
      txnCtxEl.classList.add('hidden');
      txnCtxEl.innerHTML = '';
    }
  }
  const backBtn = document.getElementById('sd-back-to-verification');
  if (backBtn) {
    const showBack = !!(paymentCtx || options.fromPaymentVerification);
    backBtn.classList.toggle('hidden', !showBack);
    backBtn.classList.toggle('flex', showBack);
  }

  const qr = await generateStudentQRCodeBase64(student.studentId);
  const cardMount = document.getElementById('sd-idcard-mount');
  if (cardMount) {
    const cardItem = canUserAccessModule('idcards', 'view') ? getIdCardEntry(student.id, 'student') : null;
    cardMount.innerHTML = cardItem ? `
      <div class="flex flex-col items-center gap-3">
        <div class="max-w-full overflow-hidden">${buildIdCardFace(cardItem, qr)}</div>
        <div class="flex flex-wrap justify-center gap-2 text-xs font-semibold">
          <button type="button" onclick="downloadIDCardPNG('${escHtmlJs(student.id)}','student')" class="px-3 py-1.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white inline-flex items-center gap-1"><span class="material-symbols-outlined text-sm">download</span>Download</button>
          <button type="button" onclick="openIdCardQuickView('${escHtmlJs(student.id)}','student')" class="px-3 py-1.5 rounded-xl bg-white border border-slate-300 hover:bg-slate-50 text-slate-800 inline-flex items-center gap-1"><span class="material-symbols-outlined text-sm">print</span>Print / Share</button>
        </div>
      </div>` : '';
  }

  const sAtt = (appState.attendance || []).filter(a => String(a.studentId) === String(student.studentId));
  const attBody = document.getElementById('sd-attendance-list');
  if (attBody) {
    attBody.innerHTML = sAtt.length === 0 ? `<tr><td colspan="3" class="py-4 text-center text-slate-400">No attendance history.</td></tr>` :
      sAtt.map(a => `<tr><td class="py-2 px-4 font-bold">${escHtml(a.date)}</td><td class="py-2 px-4 font-mono">${escHtml(a.time || a.timestamp || '')}</td><td class="py-2 px-4"><span class="status-badge status-${escHtml(a.status)}">${escHtml(a.status)}</span></td></tr>`).join('');
  }

  const toggleBox = document.getElementById('sd-status-toggle-box');
  if (toggleBox) {
    const sid = escHtmlJs(student.id);
    renderProfileActions(toggleBox, 'student-details-modal', [
      { icon: 'notifications', label: 'Notify', onclick: `openQuickStudentNotification('${sid}')` },
      ...(canUserAccessModule('students', 'edit') ? [
        { icon: 'edit', label: 'Edit', onclick: `openEditStudentModal('${sid}')` },
        { icon: isInactive ? 'check_circle' : 'block', label: isInactive ? 'Reactivate' : 'Deactivate', onclick: `toggleStudentActive('${sid}')`, keepOpen: true }
      ] : []),
      ...(isSuperAdminRole(appState.userRole) && canUserAccessModule('students', 'delete') ? [{ icon: 'delete', label: 'Delete', onclick: `deleteStudent('${sid}')`, danger: true }] : [])
    ]);
  }

  switchStudentDetailTab(paymentCtx ? 'fees' : 'profile');
  pushModalStack('student-details-modal');
  if (paymentCtx) {
    setTimeout(() => {
      document.querySelector('#sd-invoices-list tr.oxy-txn-highlight')?.scrollIntoView({ block: 'nearest' });
    }, 40);
  }
};

window.toggleStudentActive = async function (idStr) {
  const student = appState.students.find(s => String(s.id) === String(idStr));
  if (!student) return;
  if (student._busy) return;
  const nextStatus = student.accountStatus === 'inactive' ? 'active' : 'inactive';
  const ok = await showCustomConfirm({
    title: nextStatus === 'inactive' ? 'Disable Member Account' : 'Enable Member Account',
    message: `Are you sure you want to ${nextStatus === 'inactive' ? 'disable' : 're-enable'} ${student.name} (${student.studentId})?`,
    confirmText: nextStatus === 'inactive' ? 'Disable' : 'Enable',
    type: nextStatus === 'inactive' ? 'warning' : 'info'
  });
  if (!ok) return;
  student._busy = true;
  try {
    const res = await apiFetch('/api/students', {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: student.id, accountStatus: nextStatus })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success !== false) {
      student.accountStatus = nextStatus;
      renderAllViews();
      openStudentDetailsModal(student.id);
      showToast(`Student status set to ${nextStatus.toUpperCase()}`);
    } else {
      showLightbox({ title: 'Member Update Failed', message: data.error || 'Unable to update student account status.', type: 'error' });
    }
  } catch (err) {
    showLightbox({ title: 'Member Update Failed', message: 'Network error — student account status was not changed.', type: 'error' });
  } finally {
    student._busy = false;
  }
};

window.deleteStudent = async function (idStr) {
  if (!isSuperAdminRole(appState.userRole)) {
    showLightbox({ title: 'Not Permitted', message: 'Permanent profile deletion is not available for your account. You may Disable/Deactivate the profile instead.', type: 'warning' });
    return;
  }
  const student = appState.students.find(s => String(s.id) === String(idStr));
  if (!student) return;
  const confirmed = await showCustomConfirm({ title: 'Delete Member Record', message: `Permanently delete ${student.name} (${student.studentId})?`, confirmText: 'Delete', type: 'warning' });
  if (!confirmed) return;

  const res = await apiFetch(`/api/students?id=${encodeURIComponent(student.id)}`, { method: 'DELETE' });
  const data = await res.json().catch(() => ({}));
  if (res.ok) {
    selectedStudentIds.delete(String(student.id));
    await loadDatabase();
    renderAllViews();
    closeSpecificModal('student-details-modal');
    showToast(`Deleted student ${student.name}.`);
  } else {
    showLightbox({ title: 'Delete Blocked', message: data.error || 'Could not delete student.', type: 'error' });
  }
};

window.openEditStudentModal = function (idStr) {
  const student = appState.students.find(s => String(s.id) === String(idStr));
  if (!student) return;
  document.getElementById('edit-student-id-hidden').value = student.id;
  document.getElementById('edit-student-name').value = student.name || '';
  document.getElementById('edit-student-gender').value = student.gender || 'Male';
  document.getElementById('edit-student-dob').value = student.dob || '';
  const editAdmInput = document.getElementById('edit-student-join-date');
  if (editAdmInput) editAdmInput.value = (isValidYmdDate(student.joinDate) ? student.joinDate : (isValidYmdDate(student.admissionDate) ? student.admissionDate : getTodayDateStr()));
  const editLevelSel = document.getElementById('edit-student-belt');
  ensureSelectOption(editLevelSel, student.belt);
  editLevelSel.value = student.belt || getMemberLevelOptions()[0];
  document.getElementById('edit-student-phone').value = student.contactPhone || student.phone || '';
  document.getElementById('edit-student-email').value = student.contactEmail || student.email || '';
  document.getElementById('edit-student-emerg-name').value = student.emergName || '';
  document.getElementById('edit-student-emerg-phone').value = student.emergPhone || '';
  document.getElementById('edit-student-address').value = student.address || '';
  document.getElementById('edit-student-city').value = student.city || '';
  document.getElementById('edit-student-state').value = student.state || '';
  document.getElementById('edit-student-pincode').value = student.pincode || '';
  document.getElementById('edit-student-plan').value = student.membershipPlan || 'Monthly Plan';
  document.getElementById('edit-student-monthly-fee').value = student.monthlyFee || orgMonthlyFee();
  document.getElementById('edit-student-status').value = student.accountStatus || 'active';
  document.getElementById('edit-student-avatar').value = student.avatar || '';
  const brSel = document.getElementById('edit-student-branch');
  if (brSel) {
    const permitted = getPermittedBranches();
    const list = permitted.length ? permitted : (appState.branches || []);
    brSel.innerHTML = list.map(b => `<option value="${escHtml(b.code || b.id)}">${escHtml(b.name)} (${escHtml(b.code || b.id)})</option>`).join('') || `<option value="${oxyfitDefaultBranchId()}">HQ</option>`;
    const targetBranch = student.branchId || oxyfitDefaultBranchId();
    const matchedOpt = Array.from(brSel.options).find(o => o.value === String(targetBranch));
    if (matchedOpt) {
      brSel.value = matchedOpt.value;
    } else {
      const rec = findBranchRecord(targetBranch) || list.find(b => String(b.id) === String(targetBranch) || String(b.code || '') === String(targetBranch));
      if (rec) brSel.value = rec.code || rec.id;
    }
  }
  pushModalStack('edit-student-modal');
};

function findBranchRecord(branchId) {
  if (branchId === null || branchId === undefined || branchId === '') return null;
  const list = [...(appState.branches || []), ...(appState.allBranches || [])];
  return list.find(x => String(x.code || '') === String(branchId) || String(x.id) === String(branchId)) || null;
}

function getInstitutionBranding(institutionId, branchId) {
  const cfg = appState.config || {};
  const b = (key, def = true) => {
    if (!Object.prototype.hasOwnProperty.call(cfg, key)) return def;
    const v = cfg[key];
    if (v === true) return true;
    if (v === false) return false;
    if (v === null || v === undefined || v === '') return def;
    return !['0', 'false', 'off', 'no'].includes(String(v).trim().toLowerCase());
  };
  const inst = (appState.institutions || []).find(i => i.id === institutionId);
  const br = findBranchRecord(branchId);
  const coreTitle = cfg.appTitle || 'OxyFit';
  const appIcon = cfg.appIcon || cfg.faviconUrl || cfg.logoUrl || DEFAULT_INSTITUTE_LOGO;
  const idCardLogoIconOnly = b('idCardLogoIconOnly', false);
  const logoUrl = appIcon;
  const addressParts = br ? [br.address, br.city, br.state].map(v => String(v || '').trim()).filter(Boolean) : [];
  // Deduplicate consecutive identical parts (e.g. city repeated in address)
  const address = addressParts.filter((v, i) => i === 0 || v.toLowerCase() !== addressParts[i - 1].toLowerCase()).join(', ');
  return {
    name: cfg.idCardTitle || (inst && inst.name) || cfg.receiptHeader || cfg.appSubtitle || coreTitle,
    logo: cfg.idCardLogoUrl || (idCardLogoIconOnly ? logoUrl : ((br && br.logoUrl) || (inst && inst.logoUrl) || cfg.logoUrl || DEFAULT_INSTITUTE_LOGO)),
    showLogo: b('idCardShowLogo', true),
    showTitle: b('idCardShowTitle', true),
    logoIconOnly: idCardLogoIconOnly,
    accentColor: (br && /^#[0-9a-fA-F]{6}$/.test(String(br.accentColor || '')) ? br.accentColor : '') || (/^#[0-9a-fA-F]{6}$/.test(String(cfg.primaryColor || '')) ? cfg.primaryColor : '#d90429'),
    branchName: br && br.name ? br.name : '',
    branchCode: br ? (br.code || br.id) : (branchId || oxyfitDefaultBranchId()),
    branchAddress: address,
    showBranch: b('idCardShowBranch', true),
    showContact: b('idCardShowContact', true),
    showQr: b('idCardShowQr', true),
    contactPhone: cfg.idCardContactPhone || (br && br.phone) || (inst && inst.phone) || cfg.contactPhone || '',
    contactEmail: cfg.idCardContactEmail || (br && br.email) || (inst && inst.email) || cfg.contactEmail || '',
    footerNote: cfg.idCardFooterNote || 'Scan QR to verify authenticity'
  };
}

function getBranchLabel(branchId) {
  const code = branchId || oxyfitDefaultBranchId();
  const br = findBranchRecord(code);
  return br && br.name ? `${br.name} (${br.code || code})` : code;
}

function getIdCardEntry(recordId, cardType = 'student') {
  if (recordId === 'self') return appState.memberIdCardItem || null;
  if (cardType === 'staff') {
    const u = (appState.users || []).find(x => String(x.id) === String(recordId) || String(x.staffId || x.username) === String(recordId));
    if (!u || isSuperAdminRole(u.role) || isTenantAdminRole(u.role)) return null;
    return {
      recordId: u.id, cardType: 'staff', code: u.staffId || u.username, name: u.name,
      avatar: u.avatar || DEFAULT_AVATAR, subtitle: u.designation || roleDisplayLabel(u.role),
      branchId: u.branchId || oxyfitDefaultBranchId(), institutionId: u.institutionId || appState.activeInstitutionId,
      since: u.joiningDate || u.createdAt || ''
    };
  }
  const st = (appState.students || []).find(x => String(x.id) === String(recordId) || String(x.studentId) === String(recordId));
  if (!st) return null;
  return {
    recordId: st.id, cardType: 'student', code: st.studentId, name: st.name,
    avatar: st.avatar || DEFAULT_AVATAR, subtitle: st.belt || tTerm('member', 'Member'),
    branchId: st.branchId || oxyfitDefaultBranchId(), institutionId: st.institutionId || appState.activeInstitutionId,
    since: st.joinDate || st.admissionDate || ''
  };
}

function roleDisplayLabel(role) {
  const r = String(role || '').toLowerCase();
  const map = { admin: 'Administrator', global_manager: 'General Manager', manager: 'General Manager', branch_manager: 'Branch Manager', receptionist: 'Front Desk', instructor: tTerm('instructor', 'Trainer'), viewer: 'Staff', member: tTerm('member', 'Member') };
  return map[r] || (r ? r.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase()) : 'Staff');
}

/** Standard CR80 (85.6 × 54 mm) card face. Inline styles so PNG capture matches the preview. */
function buildIdCardFace(item, qrSrc) {
  const inst = getInstitutionBranding(item.institutionId, item.branchId);
  if (item.institutionName && !appState.config?.idCardTitle) inst.name = item.institutionName;
  const accent = /^#[0-9a-fA-F]{6}$/.test(String(inst.accentColor || '')) ? inst.accentColor : '#d90429';
  const typeLabel = item.cardType === 'staff' ? 'STAFF' : tTerm('member', 'Member').toUpperCase();
  const branch = inst.branchName || inst.branchCode || '';
  const since = item.since ? formatDate(String(item.since).slice(0, 10)) : '';
  const contact = inst.showContact ? [inst.contactPhone, inst.contactEmail].filter(Boolean).join('  •  ') : '';
  return `
  <div class="oxy-idcard-face" style="width:340px;height:214px;border-radius:14px;overflow:hidden;background:#ffffff;border:1px solid #e2e8f0;box-shadow:0 10px 30px -12px rgba(15,23,42,.35);font-family:Inter,system-ui,sans-serif;display:flex;flex-direction:column;box-sizing:border-box;">
    <div style="height:46px;background:linear-gradient(120deg, ${accent} 0%, #0f172a 130%);display:flex;align-items:center;justify-content:space-between;padding:0 12px;gap:8px;">
      <div style="display:flex;align-items:center;gap:8px;min-width:0;">
        ${inst.showLogo && inst.logo ? `<div style="width:30px;height:30px;border-radius:8px;background:#fff;display:flex;align-items:center;justify-content:center;flex-shrink:0;"><img src="${escHtml(inst.logo)}" alt="" style="max-width:24px;max-height:24px;object-fit:contain;" crossorigin="anonymous"/></div>` : ''}
        ${inst.showTitle ? `<div style="color:#fff;font-weight:800;font-size:12px;letter-spacing:.02em;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${escHtml(inst.name)}</div>` : ''}
      </div>
      <div style="color:#fff;font-size:9px;font-weight:800;letter-spacing:.14em;border:1px solid rgba(255,255,255,.6);border-radius:999px;padding:2px 8px;flex-shrink:0;">${escHtml(typeLabel)}</div>
    </div>
    <div style="flex:1;display:flex;gap:10px;padding:10px 12px 6px;min-height:0;">
      <img src="${escHtml(item.avatar || DEFAULT_AVATAR)}" alt="" style="width:70px;height:86px;border-radius:10px;object-fit:cover;border:2px solid ${accent};background:#f8fafc;flex-shrink:0;" crossorigin="anonymous"/>
      <div style="flex:1;min-width:0;display:flex;flex-direction:column;gap:2px;">
        <div style="font-size:14px;font-weight:800;color:#0f172a;line-height:1.15;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;">${escHtml(item.name || '')}</div>
        <div style="font-family:ui-monospace,Menlo,monospace;font-size:10.5px;font-weight:700;color:${accent};">${escHtml(item.code || '')}</div>
        <div style="font-size:10px;color:#334155;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${escHtml(item.subtitle || '')}</div>
        ${inst.showBranch && branch ? `<div style="font-size:9px;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Branch: <b style="color:#334155">${escHtml(branch)}</b></div>` : ''}
        ${since ? `<div style="font-size:9px;color:#64748b;">Since: <b style="color:#334155">${escHtml(since)}</b></div>` : ''}
      </div>
      ${inst.showQr && qrSrc ? `<div style="width:78px;height:78px;padding:4px;border:1px solid #e2e8f0;border-radius:8px;background:#fff;flex-shrink:0;align-self:flex-start;"><img src="${escHtml(qrSrc)}" alt="QR" style="width:68px;height:68px;display:block;image-rendering:pixelated;"/></div>` : ''}
    </div>
    <div style="height:22px;background:#f8fafc;border-top:1px solid #e2e8f0;display:flex;align-items:center;justify-content:space-between;padding:0 12px;gap:8px;font-size:8.5px;color:#64748b;">
      <span style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${escHtml(contact || inst.footerNote || '')}</span>
      ${inst.showQr ? `<span style="white-space:nowrap;flex-shrink:0;">Scan to verify</span>` : ''}
    </div>
  </div>`;
}

async function renderMemberIdCard(allowed = true) {
  const section = document.getElementById('mp-idcard-section');
  const mount = document.getElementById('mp-idcard-mount');
  const item = appState.memberIdCardItem;
  if (!section || !mount) return;
  section.classList.toggle('hidden', !(allowed && item));
  if (!allowed || !item) return;
  const qr = await generateStudentQRCodeBase64(item.code);
  mount.innerHTML = buildIdCardFace(item, qr);
}

window.openIdCardQuickView = async function (recordId, cardType = 'student') {
  const mount = document.getElementById('idcard-preview-mount');
  const item = getIdCardEntry(recordId, cardType);
  if (!mount || !item) { showToast('ID card unavailable.'); return; }
  const qr = await generateStudentQRCodeBase64(item.code);
  mount.innerHTML = `
    <div class="flex flex-col items-center gap-4 w-full">
      <div id="idcard-capture">${buildIdCardFace(item, qr)}</div>
      <div class="flex flex-wrap justify-center gap-2 text-xs font-semibold w-full">
        <button type="button" onclick="downloadIDCardPNG('${escHtmlJs(item.recordId)}','${escHtmlJs(item.cardType)}')" class="px-4 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white inline-flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">download</span>Download</button>
        <button type="button" onclick="printDocumentHtml('${escHtmlJs(item.code)} ID Card', document.getElementById('idcard-capture').innerHTML)" class="px-4 py-2 rounded-xl bg-white border border-slate-300 hover:bg-slate-50 text-slate-800 inline-flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">print</span>Print</button>
        <button type="button" onclick="copyVerifyLink('${escHtmlJs(item.code)}')" class="px-4 py-2 rounded-xl bg-white border border-slate-300 hover:bg-slate-50 text-slate-800 inline-flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">link</span>Copy Verify Link</button>
      </div>
    </div>`;
  pushModalStack('idcard-preview-modal');
};

window.downloadIDCardPNG = async function (recordIdStr, cardType = 'student') {
  const item = getIdCardEntry(recordIdStr, cardType);
  if (!item || typeof html2canvas === 'undefined') { showToast('ID card capture unavailable.'); return; }
  const qr = await generateStudentQRCodeBase64(item.code);
  const mount = document.createElement('div');
  mount.style.cssText = 'position:fixed;left:-10000px;top:0;padding:0;background:transparent;';
  mount.innerHTML = buildIdCardFace(item, qr);
  document.body.appendChild(mount);
  try {
    const canvas = await html2canvas(mount.firstElementChild, { scale: 4, useCORS: true, backgroundColor: null });
    const a = document.createElement('a');
    a.download = `${item.code}_ID_Card.png`;
    a.href = canvas.toDataURL('image/png');
    a.click();
    showToast(`Downloaded ${item.code}_ID_Card.png`);
  } finally {
    mount.remove();
  }
};

// ==========================================
// FINANCIALS, LEDGER, RECEIPTS & EXPORTS
// ==========================================
window.switchFinanceTab = function (tab) {
  const tabs = ['invoices', 'ledger', 'expenses', 'vendors'];
  const canFin = isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole);
  const allowedMap = {
    invoices: canFin || canUserAccessModule('financials', 'view'),
    ledger: canFin || canUserAccessModule('financials', 'view') || canUserAccessModule('ledger', 'view'),
    expenses: canFin || canUserAccessModule('expenses', 'view') || canUserAccessModule('financials', 'view'),
    vendors: canFin || canUserAccessModule('expenses', 'view') || canUserAccessModule('financials', 'view')
  };
  const allowedTabs = tabs.filter(t => allowedMap[t]);
  const target = allowedMap[tab] ? tab : (allowedTabs[0] || null);
  tabs.forEach(t => {
    document.getElementById(`fin-sec-${t}`)?.classList.toggle('hidden', t !== target);
    const btn = document.getElementById(`fin-tab-${t}`);
    if (!btn) return;
    btn.classList.toggle('hidden', !allowedMap[t]);
    const isActive = t === target;
    btn.classList.toggle('bg-red-600', isActive);
    btn.classList.toggle('text-white', isActive);
    btn.classList.toggle('bg-slate-100', !isActive);
    btn.classList.toggle('text-slate-700', !isActive);
    btn.classList.toggle('hover:bg-slate-200', !isActive);
  });
};

/** Finance period + search filter shared by every finance table. */
function finPeriodRange(period = appState.finPeriod || 'month') {
  const now = new Date();
  const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  if (period === 'all') return null;
  if (period === 'last-month') {
    return { from: ymd(new Date(now.getFullYear(), now.getMonth() - 1, 1)), to: ymd(new Date(now.getFullYear(), now.getMonth(), 0)) };
  }
  if (period === '90d') return { from: ymd(new Date(now.getFullYear(), now.getMonth(), now.getDate() - 89)), to: ymd(now) };
  if (period === 'year') return { from: `${now.getFullYear()}-01-01`, to: ymd(now) };
  return { from: ymd(new Date(now.getFullYear(), now.getMonth(), 1)), to: ymd(now) };
}
function finInPeriod(dateStr, range = finPeriodRange()) {
  if (!range) return true;
  const d = String(dateStr || '').slice(0, 10);
  return d !== '' && d >= range.from && d <= range.to;
}
function finMatches(q, ...fields) {
  if (!q) return true;
  return fields.some(v => String(v || '').toLowerCase().includes(q));
}
function finQuery() {
  return (document.getElementById('fin-search-input')?.value || '').trim().toLowerCase();
}
const FIN_PERIOD_LABELS = { month: 'this month', 'last-month': 'last month', '90d': 'in the last 90 days', year: 'this year', all: 'all time' };

function finSalaryDate(s) { return s.paymentDate || (s.month ? `${s.month}-01` : s.createdAt); }

function renderFinanceOverview() {
  const range = finPeriodRange();
  const label = FIN_PERIOD_LABELS[appState.finPeriod || 'month'];
  const fins = (appState.financials || []).filter(f => finInPeriod(f.date || f.createdAt, range));
  const exps = (appState.expenses || []).filter(e => finInPeriod(e.date || e.createdAt, range));
  const sals = (appState.staffSalaries || []).filter(x => finInPeriod(finSalaryDate(x), range));
  const collected = fins.reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
  const spent = exps.reduce((sum, e) => sum + (parseFloat(e.amount) || 0), 0) + sals.reduce((sum, x) => sum + (parseFloat(x.paidAmount ?? x.amount) || 0), 0);
  let dues = 0, dueCount = 0;
  (appState.students || []).filter(st => st.accountStatus !== 'inactive').forEach(st => {
    const fs = getStudentFeeStatus(st);
    if (fs.key === 'due') { dues += fs.dueAmount; dueCount += 1; }
  });
  const net = collected - spent;
  const setText = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
  setText('ledger-total-earnings', formatMoney(collected));
  setText('fin-kpi-earn-sub', `${fins.length} receipt${fins.length === 1 ? '' : 's'} ${label}`);
  setText('ledger-total-expenses', formatMoney(spent));
  setText('fin-kpi-exp-sub', `${exps.length + sals.length} payment${exps.length + sals.length === 1 ? '' : 's'} ${label}`);
  setText('ledger-total-dues', formatMoney(dues));
  setText('fin-kpi-due-sub', `${dueCount} ${dueCount === 1 ? tTerm('member', 'member').toLowerCase() : tTerm('member_plural', 'members').toLowerCase()} with dues today`);
  setText('ledger-net-balance', formatMoney(net));
  setText('fin-kpi-net-sub', collected > 0 ? `${Math.round((net / collected) * 100)}% of collections ${label}` : `No collections ${label}`);
  const netEl = document.getElementById('ledger-net-balance');
  if (netEl) { netEl.classList.toggle('text-blue-700', net >= 0); netEl.classList.toggle('text-red-600', net < 0); }

  const chart = document.getElementById('fin-trend-chart');
  if (!chart) return;
  const now = new Date();
  const months = [];
  for (let i = 5; i >= 0; i--) {
    const d = new Date(now.getFullYear(), now.getMonth() - i, 1);
    months.push({ key: `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`, label: d.toLocaleString(undefined, { month: 'short' }), inc: 0, exp: 0 });
  }
  const byKey = Object.fromEntries(months.map(m => [m.key, m]));
  (appState.financials || []).forEach(f => { const m = byKey[String(f.date || f.createdAt || '').slice(0, 7)]; if (m) m.inc += parseFloat(f.finalPaid ?? f.amount) || 0; });
  (appState.expenses || []).forEach(e => { const m = byKey[String(e.date || e.createdAt || '').slice(0, 7)]; if (m) m.exp += parseFloat(e.amount) || 0; });
  (appState.staffSalaries || []).forEach(x => { const m = byKey[String(finSalaryDate(x) || '').slice(0, 7)]; if (m) m.exp += parseFloat(x.paidAmount ?? x.amount) || 0; });
  const max = Math.max(1, ...months.map(m => Math.max(m.inc, m.exp)));
  chart.innerHTML = months.map(m => `
    <div class="fin-trend-col" title="${escHtml(m.label)}: collected ${escHtml(formatMoney(m.inc))}, expenses ${escHtml(formatMoney(m.exp))}">
      <div class="fin-trend-bars">
        <span class="fin-bar fin-bar-inc" style="height:${Math.round((m.inc / max) * 100)}%"></span>
        <span class="fin-bar fin-bar-exp" style="height:${Math.round((m.exp / max) * 100)}%"></span>
      </div>
      <span class="fin-trend-label">${escHtml(m.label)}</span>
    </div>`).join('');
}

function setupFinanceControls() {
  if (setupFinanceControls.done) return;
  setupFinanceControls.done = true;
  appState.finPeriod = appState.finPeriod || 'month';
  document.getElementById('fin-period-seg')?.addEventListener('click', (e) => {
    const b = e.target.closest('[data-period]');
    if (!b) return;
    appState.finPeriod = b.dataset.period;
    document.querySelectorAll('#fin-period-seg [data-period]').forEach(x => x.setAttribute('aria-selected', String(x === b)));
    rerenderFinance();
  });
  let t = null;
  document.getElementById('fin-search-input')?.addEventListener('input', () => { clearTimeout(t); t = setTimeout(rerenderFinance, 150); });
  document.getElementById('fin-kpi-grid')?.addEventListener('click', (e) => {
    const tile = e.target.closest('[data-fin-target]');
    if (!tile) return;
    const target = tile.dataset.finTarget;
    if (target === 'dues') {
      const sel = document.getElementById('dir-status-filter');
      if (sel) sel.value = 'due';
      switchTab('directory');
      if (typeof renderDirectory === 'function') renderDirectory();
      return;
    }
    switchFinanceTab(target);
  });
}
function rerenderFinance() {
  renderFinancials();
  renderFinancialLedger();
  renderExpenses();
  renderVendors();
}

function renderFinancials() {
  setupFinanceControls();
  renderFinanceOverview();
  const tbody = document.getElementById('financials-table-body');
  if (!tbody) return;
  const q = finQuery();
  const range = finPeriodRange();
  const rows = (appState.financials || []).filter(f => finInPeriod(f.date || f.createdAt, range) &&
    finMatches(q, f.invoiceId, f.id, f.studentName, f.studentId, f.category, f.paymentMethod));
  if (rows.length === 0) {
    tbody.innerHTML = (appState.financials || []).length === 0
      ? renderEmptyStateRow(8, 'payments', 'No Financial Transactions', 'Click Record Payment to create an official invoice.')
      : renderEmptyStateRow(8, 'filter_alt', 'No Matching Receipts', 'Try another period or search term.');
    return;
  }
  tbody.innerHTML = rows.map(f => `
    <tr class="hover:bg-slate-50 cursor-pointer" onclick="if(!event.target.closest('button,a,.oxy-row-actions'))openReceiptModal('${escHtmlJs(f.id)}')">
      <td class="py-3.5 px-6 font-mono font-bold text-slate-900">${escHtml(f.invoiceId || f.id)}</td>
      <td class="py-3.5 px-6 font-bold text-slate-900">${escHtml(f.studentName)}</td>
      <td class="py-3.5 px-6 text-xs">${escHtml(f.category || 'Tuition Fee')} • <span class="font-mono font-bold">${escHtml(oxyfitBranchOrDefault(f.branchId))}</span></td>
      <td class="py-3.5 px-6 text-slate-500">${formatMoney(Number(f.origAmount || f.amount || 0))}</td>
      <td class="py-3.5 px-6 text-red-600 font-bold">- ${formatMoney(Number(f.discount || 0))}</td>
      <td class="py-3.5 px-6 font-extrabold text-emerald-700">${formatMoney(Number(f.finalPaid ?? f.amount ?? 0))}</td>
      <td class="py-3.5 px-6"><span class="status-badge status-paid">${escHtml(f.status || 'Paid')}</span></td>
      <td class="py-3.5 px-6 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
        ${oxyfitRowActionsHtml([{ icon: 'receipt_long', label: 'View Receipt', onclick: `openReceiptModal('${escHtmlJs(f.id)}')` }])}
      </td>
    </tr>
  `).join('');
}

function renderFinancialLedger() {
  const q = finQuery();
  const range = finPeriodRange();
  const all = appState.financialLedger || [];
  const entries = all.filter(e => finInPeriod(e.txnDate || e.createdAt, range) &&
    finMatches(q, e.entryNo, e.category, e.description, e.partyName, e.paymentMethod));
  const tbody = document.getElementById('ledger-entries-table-body');
  if (!tbody) return;
  if (entries.length === 0) {
    tbody.innerHTML = all.length === 0
      ? renderEmptyStateRow(6, 'balance', 'No Ledger Entries Yet', 'Payments, expenses, and payroll transactions automatically post to the general ledger.')
      : renderEmptyStateRow(6, 'filter_alt', 'No Matching Entries', 'Try another period or search term.');
    return;
  }
  tbody.innerHTML = entries.map(e => {
    const isCredit = e.entryType === 'credit';
    return `
      <tr class="hover:bg-slate-50">
        <td class="py-3 px-6 font-mono font-bold text-slate-900">${escHtml(e.entryNo)}</td>
        <td class="py-3 px-6 font-mono text-slate-600">${escHtml(e.txnDate)}</td>
        <td class="py-3 px-6"><span class="status-badge ${isCredit ? 'status-paid' : 'status-absent'}">${isCredit ? 'CREDIT (+)' : 'DEBIT (-)'}</span></td>
        <td class="py-3 px-6"><strong>${escHtml(e.category)}</strong><div class="text-[11px] text-slate-500">${escHtml(e.description)}</div></td>
        <td class="py-3 px-6">${escHtml(e.partyName || '-')} • <span class="font-mono font-bold">${escHtml(e.branchId)}</span></td>
        <td class="py-3 px-6 text-right font-mono font-extrabold ${isCredit ? 'text-emerald-700' : 'text-red-600'}">${isCredit ? '+' : '-'} ${formatMoney(Number(e.amount || 0))}</td>
      </tr>
    `;
  }).join('');
}

window.downloadFinancialLedgerPDF = async function () {
  showToast('Generating Financial Ledger PDF Statement...');
  const branch = appState.activeBranchId || 'all';
  const res = await apiFetch(`/api/reports/financial-ledger-pdf?branch=${encodeURIComponent(branch)}`);
  if (res.ok) {
    const blob = await res.blob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `Financial_Ledger_Statement_${getTodayDateStr()}.pdf`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    showToast('Financial Ledger PDF downloaded.');
  } else {
    showToast('Failed to download PDF statement.');
  }
};

window.exportDataset = async function (dataset, format = 'csv') {
  const branch = appState.activeBranchId || 'all';
  const res = await apiFetch(`/api/exports/data?dataset=${encodeURIComponent(dataset)}&format=${encodeURIComponent(format)}&branch=${encodeURIComponent(branch)}`);
  if (res.ok) {
    const blob = await res.blob();
    const ext = format === 'excel' ? 'xls' : (format === 'pdf' ? 'pdf' : 'csv');
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `${String(appState.config?.appTitle || 'OxyFit').replace(/[^A-Za-z0-9]+/g, '_')}_${dataset}_${getTodayDateStr()}.${ext}`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    showToast(`Exported ${dataset} (${format.toUpperCase()}).`);
  } else {
    const err = await res.json().catch(() => ({}));
    showLightbox({ title: 'Export Error', message: err.error || 'Permission denied or export failed.', type: 'error' });
  }
};

function amountInWords(amount) {
  const n = Math.round(Number(amount || 0) * 100) / 100;
  const whole = Math.floor(n);
  const paise = Math.round((n - whole) * 100);
  const ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
  const tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
  const two = (x) => x < 20 ? ones[x] : `${tens[Math.floor(x / 10)]}${x % 10 ? ' ' + ones[x % 10] : ''}`;
  const three = (x) => `${x >= 100 ? ones[Math.floor(x / 100)] + ' Hundred' + (x % 100 ? ' ' : '') : ''}${x % 100 ? two(x % 100) : ''}`;
  const currency = appState.currency || appState.config?.currency || 'INR';
  let words;
  if (whole === 0) words = 'Zero';
  else if (currency === 'INR') {
    const parts = [];
    const crore = Math.floor(whole / 10000000), lakh = Math.floor((whole % 10000000) / 100000), thousand = Math.floor((whole % 100000) / 1000), rest = whole % 1000;
    if (crore) parts.push(`${three(crore)} Crore`);
    if (lakh) parts.push(`${two(lakh)} Lakh`);
    if (thousand) parts.push(`${two(thousand)} Thousand`);
    if (rest) parts.push(three(rest));
    words = parts.join(' ');
  } else {
    const parts = [];
    const scales = [[1e9, 'Billion'], [1e6, 'Million'], [1e3, 'Thousand']];
    let r = whole;
    scales.forEach(([v, label]) => { if (r >= v) { parts.push(`${three(Math.floor(r / v))} ${label}`); r %= v; } });
    if (r) parts.push(three(r));
    words = parts.join(' ');
  }
  const unit = currency === 'INR' ? ['Rupees', 'Paise'] : [currency, 'Cents'];
  return `${unit[0]} ${words}${paise ? ` and ${two(paise)} ${unit[1]}` : ''} Only`;
}

/** Organisation details used on receipts, ID cards and other documents. */
function getDocumentOrg(overrides = {}) {
  const cfg = appState.config || {};
  const inst = (appState.institutions || []).find(i => i.id === (appState.activeInstitutionId || appState.currentUser?.institutionId)) || {};
  const tax = cfg.tax || {};
  const isProductName = (v) => /^\s*oxyfit(\s+manager)?\s*$/i.test(String(v || ''));
  const header = isProductName(cfg.receiptHeader) ? '' : cfg.receiptHeader;
  return Object.assign({
    name: header || inst.name || tax.legalName || cfg.appTitle || 'OxyFit',
    legalName: tax.legalName || inst.legalName || '',
    logo: cfg.appIcon || cfg.faviconUrl || inst.logoUrl || cfg.logoUrl || '',
    address: [inst.address, inst.city, inst.state].filter(Boolean).join(', '),
    phone: inst.phone || '',
    email: inst.email || '',
    footer: cfg.receiptFooter || inst.receiptFooter || '',
  }, overrides);
}

function buildReceiptHtml(inv, org = getDocumentOrg()) {
  const paid = Number(inv.finalPaid ?? inv.amount ?? 0);
  const orig = Number(inv.origAmount ?? inv.amount ?? paid);
  const disc = Math.max(0, Number(inv.discount || 0));
  const taxRate = Number(inv.taxRate || 0);
  const taxAmt = Number(inv.taxAmount || 0);
  const hasTax = taxRate > 0 && taxAmt > 0;
  const taxable = hasTax ? Number(inv.taxableAmount ?? (paid - taxAmt)) : paid;
  const taxLabel = inv.taxLabel || 'GST';
  const isGst = /^GST$/i.test(taxLabel);
  const statusKey = String(inv.status || 'Paid').toLowerCase();
  const statusLabel = statusKey === 'paid' ? 'PAID' : statusKey.toUpperCase();
  const row = (label, value, cls = '') => `<tr class="${cls}"><td class="py-1.5 pr-3 text-slate-600">${escHtml(label)}</td><td class="py-1.5 text-right font-mono">${escHtml(value)}</td></tr>`;
  const taxRows = hasTax
    ? (isGst
        ? row(`CGST @ ${taxRate / 2}%`, formatMoney(taxAmt / 2)) + row(`SGST @ ${taxRate / 2}%`, formatMoney(taxAmt - taxAmt / 2))
        : row(`${taxLabel} @ ${taxRate}%`, formatMoney(taxAmt)))
    : '';
  return `
    <div id="receipt-printable-content" class="oxy-doc bg-white text-slate-800 text-xs">
      <div class="flex items-start justify-between gap-4 pb-4 border-b-2 border-slate-900">
        <div class="flex items-start gap-3 min-w-0">
          ${org.logo ? `<img src="${escHtml(org.logo)}" alt="" class="w-12 h-12 object-contain rounded-lg border border-slate-200 bg-white p-1 shrink-0" onerror="this.remove()" />` : ''}
          <div class="min-w-0">
            <div class="font-extrabold text-base text-slate-900 leading-tight">${escHtml(org.name)}</div>
            ${org.legalName && org.legalName !== org.name ? `<div class="text-[11px] text-slate-600">${escHtml(org.legalName)}</div>` : ''}
            ${org.address ? `<div class="text-[10px] text-slate-500">${escHtml(org.address)}</div>` : ''}
            ${(org.phone || org.email) ? `<div class="text-[10px] text-slate-500">${escHtml([org.phone, org.email].filter(Boolean).join(' • '))}</div>` : ''}
            ${hasTax && inv.taxId ? `<div class="text-[10px] font-semibold text-slate-700 mt-0.5">${escHtml(isGst ? 'GSTIN' : `${taxLabel} No.`)}: <span class="font-mono">${escHtml(inv.taxId)}</span></div>` : ''}
          </div>
        </div>
        <div class="text-right shrink-0">
          <div class="text-[10px] uppercase tracking-wider font-bold text-slate-500">${hasTax ? 'Tax Invoice' : 'Payment Receipt'}</div>
          <div class="font-mono font-bold text-sm text-slate-900">${escHtml(inv.invoiceId || inv.id)}</div>
          <div class="text-[10px] text-slate-500">${escHtml(formatDate(inv.date || inv.createdAt || inv.dueDate))}</div>
          <span class="inline-block mt-1 px-2 py-0.5 rounded-md text-[10px] font-bold border ${statusKey === 'paid' ? 'border-emerald-600 text-emerald-700' : 'border-amber-500 text-amber-700'}">${escHtml(statusLabel)}</span>
        </div>
      </div>
      <div class="grid grid-cols-2 gap-4 py-4 border-b border-slate-200">
        <div class="min-w-0">
          <div class="text-[10px] uppercase tracking-wider font-bold text-slate-400">Received from</div>
          <div class="font-bold text-sm text-slate-900 truncate">${escHtml(inv.studentName || '—')}</div>
          <div class="font-mono text-[11px] text-slate-500">${escHtml(inv.studentId || '')}</div>
        </div>
        <div class="text-right min-w-0">
          <div class="text-[10px] uppercase tracking-wider font-bold text-slate-400">Payment</div>
          <div class="font-semibold text-slate-900">${escHtml(inv.paymentMethod || '—')}</div>
          ${inv.transactionRef ? `<div class="font-mono text-[10px] text-slate-500 break-all">Ref ${escHtml(inv.transactionRef)}</div>` : ''}
          ${inv.branchId ? `<div class="text-[10px] text-slate-500">Branch ${escHtml(oxyfitBranchOrDefault(inv.branchId))}</div>` : ''}
        </div>
      </div>
      <table class="keep-grid w-full mt-3">
        <thead><tr class="border-b border-slate-200 text-[10px] uppercase tracking-wider text-slate-400"><th class="py-1.5 text-left font-bold">Description</th><th class="py-1.5 text-right font-bold">Amount</th></tr></thead>
        <tbody>
          ${row(inv.category || 'Membership Fee', formatMoney(orig))}
          ${disc > 0 ? row('Discount', `- ${formatMoney(disc)}`) : ''}
          ${hasTax ? row('Taxable value', formatMoney(taxable), 'border-t border-slate-100') : ''}
          ${taxRows}
        </tbody>
        <tfoot><tr class="border-t-2 border-slate-900"><td class="py-2 font-extrabold text-sm text-slate-900">Total received</td><td class="py-2 text-right font-extrabold text-sm font-mono text-slate-900">${escHtml(formatMoney(paid))}</td></tr></tfoot>
      </table>
      <div class="text-[10px] text-slate-500 italic">${escHtml(amountInWords(paid))}${hasTax ? ` • Amount inclusive of ${escHtml(taxLabel)}` : ''}</div>
      <div class="mt-5 pt-3 border-t border-slate-200 flex items-end justify-between gap-4 text-[10px] text-slate-500">
        <div class="min-w-0">${org.footer ? `<div class="text-slate-600">${escHtml(org.footer)}</div>` : ''}<div>This is a computer-generated receipt and does not require a signature.</div></div>
        <div class="text-right shrink-0"><div class="font-semibold text-slate-700">${escHtml(org.name)}</div><div>Authorised</div></div>
      </div>
    </div>`;
}

function printDocumentHtml(title, html) {
  const w = window.open('', '_blank', 'noopener=no,width=900,height=1000');
  if (!w) { showToast('Allow pop-ups to print.'); return; }
  const css = [...document.querySelectorAll('link[rel="stylesheet"], style')].map(n => n.outerHTML).join('');
  w.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>${escHtml(title)}</title>${css}<style>body{background:#fff;padding:24px;font-family:inherit}@page{margin:14mm}</style></head><body>${html}</body></html>`);
  w.document.close();
  w.onload = () => { w.focus(); w.print(); };
}

function showReceiptModal(inv, { org, canShare = true } = {}) {
  const wrapper = document.getElementById('receipt-card-wrapper');
  if (!wrapper || !inv) return;
  wrapper.innerHTML = buildReceiptHtml(inv, org || getDocumentOrg());
  const name = `${inv.invoiceId || inv.id}.pdf`;
  const pdfBtn = document.getElementById('btn-download-receipt-pdf');
  if (pdfBtn) pdfBtn.onclick = () => {
    const el = document.getElementById('receipt-printable-content');
    if (typeof html2pdf !== 'undefined') html2pdf().set({ margin: 10, filename: name, html2canvas: { scale: 2 }, jsPDF: { format: 'a4' } }).from(el).save();
    else printDocumentHtml(name, el.outerHTML);
  };
  const printBtn = document.getElementById('btn-print-receipt');
  if (printBtn) printBtn.onclick = () => printDocumentHtml(inv.invoiceId || 'Receipt', document.getElementById('receipt-printable-content').outerHTML);
  const waBtn = document.getElementById('btn-send-whatsapp');
  const emBtn = document.getElementById('btn-send-email');
  [waBtn, emBtn].forEach(b => b && b.classList.toggle('hidden', !canShare));
  if (waBtn) waBtn.onclick = () => shareReceiptWhatsApp(inv);
  if (emBtn) emBtn.onclick = () => shareReceiptEmail(inv);
  pushModalStack('payment-receipt-modal');
}

window.openReceiptModal = function (invoiceId) {
  const inv = (appState.financials || []).find(f => String(f.id) === String(invoiceId) || String(f.invoiceId) === String(invoiceId));
  if (!inv) { showToast(`Receipt ${invoiceId} is not in the current branch view. Open Finance, Ledger & Expenses to find it.`); return; }
  showReceiptModal(inv, { canShare: canUserAccessModule('financials', 'edit') || canUserAccessModule('financials', 'create') });
};

window.openMemberReceipt = function (invoiceId) {
  const inv = (appState.memberInvoices || []).find(f => String(f.id) === String(invoiceId) || String(f.invoiceId) === String(invoiceId));
  if (!inv) return;
  const p = appState.memberProfile || {};
  showReceiptModal(inv, { canShare: false, org: getDocumentOrg({ name: p.institutionName || getDocumentOrg().name, logo: p.institutionLogo || getDocumentOrg().logo }) });
};

async function shareReceiptWhatsApp(inv) {
  const st = (appState.students || []).find(s => s.studentId === inv.studentId);
  const phone = (st?.phone || '').replace(/\D/g, '');
  const msg = `${getDocumentOrg().name}\nReceipt #${inv.invoiceId || inv.id}\n${inv.studentName} (${inv.studentId})\nAmount: ${formatMoney(Number(inv.finalPaid ?? inv.amount ?? 0))}\nMethod: ${inv.paymentMethod}\nStatus: ${String(inv.status || 'Paid').toUpperCase()}`;
  const res = await apiFetch('/api/whatsapp/send', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ recipientName: inv.studentName, recipientPhone: phone, category: 'receipt', messageText: msg })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    showToast('Receipt sent via WhatsApp Business API.');
  } else {
    window.open(`https://wa.me/${phone.length === 10 ? '91' + phone : phone}?text=${encodeURIComponent(msg)}`, '_blank');
  }
}

async function shareReceiptEmail(inv) {
  const st = (appState.students || []).find(s => s.studentId === inv.studentId);
  const email = st?.email || st?.contactEmail || '';
  if (!email) { showToast('No student email on file.'); return; }
  const res = await apiFetch('/api/email-receipt', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ invoiceId: inv.invoiceId || inv.id, studentEmail: email, studentName: inv.studentName, invoiceObj: inv })
  });
  const data = await res.json();
  showToast(data.message || data.error || 'Receipt email processed.');
}

// ==========================================
// EXPENSES & VENDORS
// ==========================================
function renderExpenses() {
  const tbody = document.getElementById('expenses-table-body');
  if (!tbody) return;
  const query = (document.getElementById('expense-search-input')?.value || '').toLowerCase().trim() || finQuery();
  const cat = document.getElementById('expense-category-filter')?.value || 'all';
  const br = document.getElementById('expense-branch-filter')?.value || 'all';
  const range = finPeriodRange();

  const filtered = (appState.expenses || []).filter(e => {
    if (!finInPeriod(e.date || e.createdAt, range)) return false;
    if (cat !== 'all' && e.category !== cat) return false;
    if (br !== 'all' && oxyfitBranchOrDefault(e.branchId) !== br) return false;
    if (query && !(e.vendor || '').toLowerCase().includes(query) && !(e.description || '').toLowerCase().includes(query) && !(e.expenseId || e.id || '').toLowerCase().includes(query)) return false;
    return true;
  });

  if (filtered.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(8, 'receipt_long', 'No Expenses Found', 'Record operational expenses or adjust the period and filters.');
    renderFinanceOverview();
    return;
  }
  renderFinanceOverview();
  const canApprove = canUserAccessModule('expenses', 'approve');
  const canDelete = canUserAccessModule('expenses', 'delete');
  tbody.innerHTML = filtered.map(e => `
    <tr class="hover:bg-slate-50">
      <td class="py-3 px-6 font-mono font-bold">${escHtml(e.expenseId || e.id)}</td>
      <td class="py-3 px-6"><span class="px-2 py-0.5 bg-amber-50 text-amber-800 font-bold text-[10px] rounded-full border border-amber-200">${escHtml(e.category)}</span></td>
      <td class="py-3 px-6 font-semibold">${escHtml(e.vendor || 'Payee')}</td>
      <td class="py-3 px-6 font-mono text-xs">${escHtml(oxyfitBranchOrDefault(e.branchId))}</td>
      <td class="py-3 px-6 font-mono">${escHtml(e.date || '')}</td>
      <td class="py-3 px-6 font-mono font-bold text-red-600">${formatMoney(Number(e.amount || 0))}</td>
      <td class="py-3 px-6"><span class="status-badge status-${escHtml(e.approvalStatus || 'approved')}">${escHtml(e.approvalStatus || 'approved')}</span></td>
      <td class="py-3 px-6 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
        ${oxyfitRowActionsHtml([
          ...(canApprove && (e.approvalStatus === 'pending' || e.approvalStatus === 'pending_approval') ? [{ icon: 'check_circle', label: 'Approve', onclick: `approveExpense('${escHtmlJs(e.id)}', 'approved')` }] : []),
          ...(canDelete ? [{ icon: 'delete', label: 'Delete', onclick: `deleteExpense('${escHtmlJs(e.id)}')`, danger: true }] : [])
        ])}
      </td>
    </tr>
  `).join('');
}

function renderVendors() {
  const tbody = document.getElementById('vendors-table-body');
  if (!tbody) return;
  const q = finQuery();
  const all = appState.vendors || [];
  const list = all.filter(v => finMatches(q, v.name, v.category, v.phone, v.email));
  if (list.length === 0) {
    tbody.innerHTML = all.length === 0
      ? renderEmptyStateRow(5, 'store', 'No Vendors Registered', 'Click + Add Vendor to register suppliers.')
      : renderEmptyStateRow(5, 'filter_alt', 'No Matching Vendors', 'Try another search term.');
    return;
  }
  tbody.innerHTML = list.map(v => `
    <tr class="hover:bg-slate-50">
      <td class="py-2.5 px-4 font-bold text-slate-900">${escHtml(v.name)}</td>
      <td class="py-2.5 px-4">${escHtml(v.category)}</td>
      <td class="py-2.5 px-4 font-mono text-xs">${escHtml(v.phone || '')} ${v.email ? '• ' + escHtml(v.email) : ''}</td>
      <td class="py-2.5 px-4 font-mono">${escHtml(oxyfitBranchOrDefault(v.branchId))}</td>
      <td class="py-2.5 px-4 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
        ${oxyfitRowActionsHtml([{ icon: 'delete', label: 'Delete', onclick: `deleteVendor('${escHtmlJs(v.id)}')`, danger: true }])}
      </td>
    </tr>
  `).join('');
}

window.openAddVendorModal = async function () {
  const brOpts = (appState.branches || []).map(b => ({ value: b.code || b.id, label: b.name }));
  const result = await showCustomPrompt({
    title: 'Register Vendor',
    message: 'Save a supplier so expenses can be linked to it',
    confirmText: 'Save Vendor',
    fields: [
      { name: 'name', label: 'Vendor Name', required: true },
      { name: 'category', label: 'Category', type: 'select', options: ['Equipment', 'Utilities', 'Maintenance', 'Marketing', 'General'], value: 'Equipment' },
      { name: 'phone', label: 'Phone' },
      { name: 'email', label: 'Email' },
      { name: 'branchId', label: 'Branch', type: 'select', options: brOpts.length ? brOpts : [{ value: oxyfitDefaultBranchId(), label: oxyfitDefaultBranchId() }], value: oxyfitDefaultBranchId() }
    ]
  });
  if (!result) return;
  const res = await apiFetch('/api/vendors', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(result) });
  const data = await res.json();
  if (res.ok && data.success) { appState.vendors = data.vendors; renderVendors(); showToast('Vendor saved.'); }
};

window.deleteVendor = async function (id) {
  const ok = await showCustomConfirm({ title: 'Delete Vendor', message: 'Are you sure you want to remove this vendor?', confirmText: 'Delete', type: 'warning' });
  if (!ok) return;
  const res = await apiFetch(`/api/vendors?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
  if (res.ok) { await loadDatabase(); renderVendors(); showToast('Vendor deleted.'); }
};

window.openAddExpenseModal = async function () {
  const brOpts = (appState.branches || []).map(b => ({ value: b.code || b.id, label: `${b.name} (${b.code || b.id})` }));
  const result = await showCustomPrompt({
    title: 'Record Operational Expense',
    message: 'Record a business expense against a branch',
    confirmText: 'Save Expense',
    fields: [
      { name: 'vendor', label: 'Payee / Vendor Name', value: '', required: true },
      { name: 'amount', label: 'Amount', type: 'number', value: '', required: true },
      { name: 'category', label: 'Category', type: 'select', options: ['Utilities', 'Equipment', 'Salaries', 'Marketing', 'Maintenance', 'Misc'], value: 'Utilities' },
      { name: 'branchId', label: 'Branch', type: 'select', options: brOpts.length ? brOpts : [{ value: oxyfitDefaultBranchId(), label: oxyfitDefaultBranchId() }], value: oxyfitDefaultBranchId() },
      { name: 'description', label: 'Description', value: '' }
    ]
  });
  if (!result) return;
  if (!(parseFloat(result.amount) > 0)) {
    showToast('Enter an expense amount greater than zero.');
    return;
  }
  const res = await apiFetch('/api/expenses', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ ...result, amount: parseFloat(result.amount) || 0, date: getTodayDateStr() })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    await loadDatabase();
    renderAllViews();
    showToast('Expense recorded and posted to ledger.');
  } else {
    showToast(data.error || 'Error saving expense.');
  }
};

window.approveExpense = async function (id, decision) {
  const ok = await showCustomConfirm({
    title: decision === 'approved' ? 'Approve Expense' : 'Reject Expense',
    message: `Confirm ${decision} decision for expense #${id}?`,
    confirmText: decision === 'approved' ? 'Approve' : 'Reject',
    type: decision === 'approved' ? 'info' : 'warning'
  });
  if (!ok) return;
  const res = await apiFetch('/api/expenses/approve', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id, decision }) });
  if (res.ok) { await loadDatabase(); renderAllViews(); showToast(`Expense ${decision}.`); }
};

window.deleteExpense = async function (expId) {
  const confirmed = await showCustomConfirm({ title: 'Delete Expense', message: `Delete expense #${expId}?`, confirmText: 'Delete', type: 'warning' });
  if (!confirmed) return;
  const res = await apiFetch(`/api/expenses?id=${encodeURIComponent(expId)}`, { method: 'DELETE' });
  if (res.ok) { await loadDatabase(); renderAllViews(); showToast('Expense deleted.'); }
};

// ==========================================
// BRANCHES & INSTITUTIONS
// ==========================================
window.openBranchStudentDirectory = function (branchCode) {
  if (isSuperAdminRole(appState.userRole)) { switchAdminSection('users'); return; }
  if (!isTabAllowedForRole('directory', appState.userRole)) {
    switchTab(getFirstAllowedTabForRole(appState.userRole));
    return;
  }
  const sel = document.getElementById('dir-branch-filter');
  if (sel) sel.value = branchCode;
  switchTab('directory');
  renderDirectory();
};

let __dragBranchId = null;

window.handleBranchDragStart = function (e, branchId) {
  __dragBranchId = String(branchId || '');
  if (e && e.dataTransfer) {
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', __dragBranchId);
  }
  if (e && e.currentTarget) e.currentTarget.classList.add('opacity-60');
};

window.handleBranchDragEnd = function (e) {
  if (e && e.currentTarget) e.currentTarget.classList.remove('opacity-60');
  document.querySelectorAll('.branch-drag-over').forEach(el => el.classList.remove('branch-drag-over', 'ring-2', 'ring-red-500'));
};

window.handleBranchDragOver = function (e) {
  e.preventDefault();
  if (e.dataTransfer) e.dataTransfer.dropEffect = 'move';
  const target = e.currentTarget;
  if (target && !target.classList.contains('branch-drag-over')) {
    target.classList.add('branch-drag-over', 'ring-2', 'ring-red-500');
  }
};

window.handleBranchDragLeave = function (e) {
  if (e.currentTarget) e.currentTarget.classList.remove('branch-drag-over', 'ring-2', 'ring-red-500');
};

window.handleBranchDrop = async function (e, targetBranchId, scope = 'tenant') {
  e.preventDefault();
  if (e.currentTarget) e.currentTarget.classList.remove('branch-drag-over', 'ring-2', 'ring-red-500');
  const srcId = __dragBranchId || (e.dataTransfer ? e.dataTransfer.getData('text/plain') : '');
  __dragBranchId = null;
  if (!srcId || srcId === String(targetBranchId)) return;

  const sourceList = scope === 'root' && appState.allBranches && appState.allBranches.length
    ? appState.allBranches.slice()
    : (appState.branches || []).slice();
  const ids = sourceList.map(b => String(b.id));
  const fromIdx = ids.indexOf(String(srcId));
  const toIdx = ids.indexOf(String(targetBranchId));
  if (fromIdx === -1 || toIdx === -1) return;

  const [moved] = ids.splice(fromIdx, 1);
  ids.splice(toIdx, 0, moved);
  await saveBranchOrder(ids, scope);
};

window.setBranchAsDefaultTop = async function (branchId, scope = 'tenant') {
  const sourceList = scope === 'root' && appState.allBranches && appState.allBranches.length
    ? appState.allBranches.slice()
    : (appState.branches || []).slice();
  const ids = sourceList.map(b => String(b.id)).filter(id => id !== String(branchId));
  ids.unshift(String(branchId));
  await saveBranchOrder(ids, scope);
};

async function saveBranchOrder(orderedIds, scope = 'tenant') {
  const instId = (isSuperAdminRole(appState.userRole) && appState.allBranches && appState.allBranches.length)
    ? ((appState.allBranches.find(b => String(b.id) === String(orderedIds[0])) || {}).institutionId || 'inst_default')
    : (appState.activeInstitutionId || 'inst_default');
  const res = await apiFetch('/api/branches/reorder', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ orderedIds, institutionId: instId })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    appState.branches = data.branches || appState.branches;
    appState.allBranches = data.allBranches || appState.branches;
    populateContextSwitchers();
    renderBranches();
    renderRootBranchesSection();
    showToast(data.message || 'Default branch updated.');
  } else {
    showLightbox({ title: 'Reorder Error', message: data.error || 'Could not reorder branches.', type: 'error' });
  }
}

function renderBranches() {
  const container = document.getElementById('branches-container');
  const createBtn = document.getElementById('btn-create-branch-header');
  const isRoot = isSuperAdminRole(appState.userRole);
  if (createBtn) createBtn.classList.toggle('hidden', !isRoot);
  if (!container) return;

  const branches = appState.branches || [];
  const canEdit = isRoot;
  const canDelete = isRoot;
  const canReorder = isRoot || isTenantAdminRole(appState.userRole) || canUserAccessModule('branches', 'edit') || canUserAccessModule('branches', 'manage');
  if (branches.length === 0) {
    container.innerHTML = `<div class="py-12 bg-white rounded-[12px] border border-slate-200 text-center p-6 text-xs text-slate-500">No branches configured.</div>`;
    return;
  }

  container.innerHTML = branches.map((b, idx) => {
    const code = b.code || b.id;
    const isTopDefault = idx === 0 || Number(b.isDefault) === 1 || branches.length === 1;
    const bStudents = (appState.students || []).filter(s => oxyfitBranchOrDefault(s.branchId) === code || oxyfitBranchOrDefault(s.branchId) === b.id);
    const bStaff = (appState.users || []).filter(u => oxyfitBranchOrDefault(u.branchId) === code || oxyfitBranchOrDefault(u.branchId) === b.id);
    const rev = (appState.financials || []).filter(f => isVerifiedPaidFinancial(f) && (oxyfitBranchOrDefault(f.branchId) === code || oxyfitBranchOrDefault(f.branchId) === b.id)).reduce((s, f) => s + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
    const exp = (appState.expenses || []).filter(e => oxyfitBranchOrDefault(e.branchId) === code).reduce((s, e) => s + (parseFloat(e.amount) || 0), 0);

    return `
      <div ${canReorder ? `draggable="true" ondragstart="handleBranchDragStart(event, '${escHtmlJs(b.id)}')" ondragend="handleBranchDragEnd(event)" ondragover="handleBranchDragOver(event)" ondragleave="handleBranchDragLeave(event)" ondrop="handleBranchDrop(event, '${escHtmlJs(b.id)}', 'tenant')"` : ''}
        class="bg-white rounded-[12px] border ${isTopDefault ? 'border-emerald-300 bg-emerald-50/20' : 'border-slate-200'} p-4 shadow-sm flex flex-col lg:flex-row lg:items-center justify-between gap-4 transition ${canReorder ? 'cursor-grab active:cursor-grabbing' : ''}">
        <div class="flex items-center gap-3 min-w-0">
          ${canReorder ? `<span class="material-symbols-outlined text-slate-400 hover:text-slate-700 text-lg shrink-0 select-none" title="Drag to reorder / set default">drag_indicator</span>` : ''}
          <div class="w-10 h-10 rounded-[12px] ${isTopDefault ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-red-50 text-red-600 border-red-200'} border flex items-center justify-center shrink-0">
            <span class="material-symbols-outlined text-lg">apartment</span>
          </div>
          <div class="min-w-0">
            <div class="flex items-center gap-2 flex-wrap">
              <h3 class="font-semibold text-slate-900 text-sm">${escHtml(b.name)}</h3>
              ${isTopDefault ? `<span class="font-mono text-[10px] px-2 py-0.5 bg-emerald-600 text-white rounded-[12px] font-semibold">DEFAULT</span>` : ''}
              <span class="font-mono text-[10px] px-1.5 py-0.5 bg-slate-100 text-slate-600 rounded-[12px] border border-slate-200">${escHtml(code)} • ${escHtml(oxyfitBranchEcosystemSerial(b))}</span>
              <span class="status-badge ${b.status === 'inactive' ? 'status-inactive' : 'status-active'}">${escHtml(b.status || 'active')}</span>
            </div>
            <div class="text-[11px] text-slate-500 mt-0.5">${escHtml(b.city || 'N/A')}${b.phone ? ' • ' + escHtml(b.phone) : ''}</div>
          </div>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs shrink-0">
          <button onclick="openBranchStudentDirectory('${escHtmlJs(code)}')" class="px-3 py-1.5 bg-red-50 border border-red-200 rounded-[12px] text-center hover:bg-red-100 transition">
            <span class="text-[10px] font-medium text-red-700 block">${escHtml(tTerm('member_plural', 'Members'))}</span>
            <strong class="text-xs font-semibold text-red-900">${bStudents.length}</strong>
          </button>
          <div class="px-3 py-1.5 bg-slate-50 border border-slate-200 rounded-[12px] text-center">
            <span class="text-[10px] font-medium text-slate-500 block">Staff</span>
            <strong class="text-xs font-semibold text-slate-900">${bStaff.length}</strong>
          </div>
          ${canViewTotalIncome() ? `<div class="px-3 py-1.5 bg-emerald-50 border border-emerald-200 rounded-[12px] text-center">
            <span class="text-[10px] font-medium text-emerald-700 block">Verified Income</span>
            <strong class="text-xs font-mono font-semibold text-emerald-800">${formatMoney(rev)}</strong>
          </div>` : ''}
          <div class="px-3 py-1.5 bg-rose-50 border border-rose-200 rounded-[12px] text-center">
            <span class="text-[10px] font-medium text-rose-700 block">Expenses</span>
            <strong class="text-xs font-mono font-semibold text-rose-800">${formatMoney(exp)}</strong>
          </div>
        </div>

        <div class="flex items-center gap-1.5 shrink-0 flex-wrap justify-end">
          ${canReorder && !isTopDefault && branches.length > 1 ? `<button onclick="setBranchAsDefaultTop('${escHtmlJs(b.id)}', 'tenant')" class="px-2.5 py-1.5 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-semibold text-xs rounded-[12px]" title="Move to top as Default Branch">Set Default</button>` : ''}
          <button onclick="openBranchStudentDirectory('${escHtmlJs(code)}')" class="px-3 py-1.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[12px]">Directory</button>
          ${canEdit ? `<button onclick="openEditBranchModal('${escHtmlJs(b.id)}')" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-xs rounded-[12px] border border-slate-200">Edit</button>` : ''}
          ${canDelete && !isTopDefault ? `<button onclick="openDeleteBranchModal('${escHtmlJs(b.id)}')" class="px-3 py-1.5 bg-red-50 hover:bg-red-100 text-red-600 font-semibold text-xs rounded-[12px] border border-red-200">Delete</button>` : ''}
        </div>
      </div>
    `;
  }).join('');
}

// ==========================================
// TRAINING SCHEDULE & TIMINGS (EDITABLE)
// ==========================================
function canManageTrainingSchedule() {
  const r = String(appState.userRole || '').toLowerCase();
  return isSuperAdminRole(r) || isTenantAdminRole(r) || normalizeRoleKey(r) === 'global_manager' || normalizeRoleKey(r) === 'branch_manager' || canUserAccessModule('schedules', 'manage') || canUserAccessModule('schedules', 'edit');
}

function renderTrainingSchedule() {
  const tbody = document.getElementById('training-schedule-table-body');
  if (!tbody) return;
  const canManage = canManageTrainingSchedule();
  document.getElementById('btn-add-schedule-slot')?.classList.toggle('hidden', !canManage);
  document.querySelectorAll('.schedule-manage-col').forEach(el => el.classList.toggle('hidden', !canManage));

  const q = (document.getElementById('schedule-search-input')?.value || '').toLowerCase().trim();
  const br = document.getElementById('schedule-branch-filter')?.value || 'all';
  const filtered = (appState.schedules || []).filter(s => {
    if (br !== 'all' && s.branchId !== 'all' && s.branchId !== br) return false;
    if (q) {
      const hay = `${s.dayOfWeek} ${s.sessionTitle} ${s.programFocus || ''} ${s.instructorName || ''}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });

  if (filtered.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(canManage ? 8 : 7, 'calendar_month', 'No Schedule Slots Found', 'Adjust filters or add a new training session timing.');
    return;
  }

  tbody.innerHTML = filtered.map(s => `
    <tr class="hover:bg-slate-50 ${Number(s.isActive ?? 1) === 0 ? 'opacity-60' : ''}">
      <td class="py-3.5 px-5 font-semibold text-slate-900">${escHtml(s.dayOfWeek)}</td>
      <td class="py-3.5 px-5 font-mono text-xs text-slate-700">${escHtml(s.startTime || '')} - ${escHtml(s.endTime || '')}</td>
      <td class="py-3.5 px-5 font-semibold text-red-600">${escHtml(s.sessionTitle)}</td>
      <td class="py-3.5 px-5 text-slate-600">${escHtml(s.programFocus || '-')}</td>
      <td class="py-3.5 px-5 text-slate-700">${escHtml(s.instructorName || '-')}</td>
      <td class="py-3.5 px-5 font-mono text-xs">${escHtml(s.branchId === 'all' ? 'All Branches' : (s.branchId || 'all'))}</td>
      <td class="py-3.5 px-5"><span class="status-badge ${Number(s.isActive ?? 1) ? 'status-active' : 'status-inactive'}">${Number(s.isActive ?? 1) ? 'ACTIVE' : 'INACTIVE'}</span></td>
      ${canManage ? `
        <td class="py-3.5 px-5 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
          ${oxyfitRowActionsHtml([
            { icon: 'edit', label: 'Edit', onclick: `openScheduleEditorModal('${escHtmlJs(s.id)}')` },
            { icon: 'delete', label: 'Delete', onclick: `deleteScheduleSlot('${escHtmlJs(s.id)}')`, danger: true }
          ])}
        </td>
      ` : ''}
    </tr>
  `).join('');
}

window.openScheduleEditorModal = function (schedId = null) {
  if (!canManageTrainingSchedule()) {
    showLightbox({ title: 'Restricted', message: 'Only Admin or Manager can edit Training Schedule.', type: 'warning' });
    return;
  }
  const form = document.getElementById('schedule-editor-form');
  if (form) form.reset();
  const slot = schedId ? (appState.schedules || []).find(s => String(s.id) === String(schedId)) : null;
  document.getElementById('sched-modal-title').textContent = slot ? `Edit Schedule — ${slot.dayOfWeek}` : 'Add Training Schedule Slot';
  document.getElementById('sched-id').value = slot ? slot.id : '';
  document.getElementById('sched-day').value = slot ? slot.dayOfWeek : 'Monday';
  document.getElementById('sched-branch').value = slot ? (slot.branchId || 'all') : 'all';
  document.getElementById('sched-start').value = slot ? (slot.startTime || '17:30') : '17:30';
  document.getElementById('sched-end').value = slot ? (slot.endTime || '19:00') : '19:00';
  document.getElementById('sched-title').value = slot ? (slot.sessionTitle || '') : '';
  document.getElementById('sched-focus').value = slot ? (slot.programFocus || '') : '';
  document.getElementById('sched-instructor').value = slot ? (slot.instructorName || '') : '';
  document.getElementById('sched-active').checked = slot ? (Number(slot.isActive ?? 1) !== 0) : true;
  pushModalStack('schedule-editor-modal');
};

window.deleteScheduleSlot = async function (schedId) {
  const ok = await showCustomConfirm({ title: 'Delete Schedule Slot', message: 'Remove this training schedule entry?', confirmText: 'Delete', type: 'warning' });
  if (!ok) return;
  const res = await apiFetch(`/api/schedules?id=${encodeURIComponent(schedId)}`, { method: 'DELETE' });
  const data = await res.json().catch(() => ({}));
  if (res.ok && data.success) {
    appState.schedules = (appState.schedules || []).filter(s => String(s.id) !== String(schedId));
    renderTrainingSchedule();
    showToast('Schedule slot deleted.');
  } else {
    showLightbox({ title: 'Error', message: data.error || 'Could not delete schedule slot.', type: 'error' });
  }
};

const BRANCH_IDCARD_BRANDING_FIELDS = [
  { name: 'email', label: 'Branch Contact Email (shown on ID card)', type: 'email' },
  { name: 'logoUrl', label: 'Branch Logo URL / Path (shown on ID card)', type: 'url' },
  { name: 'accentColor', label: 'Accent Color (hex, e.g. #d90429)' }
];

window.openAddBranchModal = async function () {
  const result = await showCustomPrompt({
    title: 'Create New Branch',
    message: 'Add a location with its contact details and ID card branding',
    icon: 'add_business',
    confirmText: 'Create Branch',
    fields: [
      { name: 'name', label: 'Branch Name', required: true },
      { name: 'code', label: 'Branch Code (e.g. EAST)', required: true },
      { name: 'city', label: 'City', required: true },
      { name: 'state', label: 'State' },
      { name: 'address', label: 'Address' },
      { name: 'phone', label: 'Phone' },
      ...BRANCH_IDCARD_BRANDING_FIELDS
    ]
  });
  if (!result) return;
  const res = await apiFetch('/api/branches', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(result) });
  const data = await res.json();
  if (res.ok && data.success) { appState.branches = data.branches; appState.allBranches = data.allBranches || data.branches; populateContextSwitchers(); renderBranches(); showToast('Branch created.'); }
  else showLightbox({ title: 'Error', message: data.error || 'Failed to create branch.', type: 'error' });
};

window.openEditBranchModal = async function (branchId) {
  const branch = (appState.branches || []).find(b => b.id === branchId || b.code === branchId);
  if (!branch) return;
  const result = await showCustomPrompt({
    title: `Edit Branch - ${branch.name}`,
    message: 'Update contact details and ID card branding for this branch',
    confirmText: 'Save Changes',
    fields: [
      { name: 'name', label: 'Branch Name', value: branch.name, required: true },
      { name: 'code', label: 'Code', value: branch.code || branch.id, required: true },
      { name: 'city', label: 'City', value: branch.city || '', required: true },
      { name: 'state', label: 'State', value: branch.state || '' },
      { name: 'address', label: 'Address', value: branch.address || '' },
      { name: 'phone', label: 'Phone', value: branch.phone || '' },
      { name: 'email', label: 'Branch Contact Email (shown on ID card)', type: 'email', value: branch.email || '' },
      { name: 'logoUrl', label: 'Branch Logo URL / Path (shown on ID card)', type: 'url', value: branch.logoUrl || '' },
      { name: 'accentColor', label: 'Accent Color (hex, e.g. #d90429)', value: branch.accentColor || '#d90429' },
      { name: 'status', label: 'Status', type: 'select', options: ['active', 'inactive'], value: branch.status || 'active' }
    ]
  });
  if (!result) return;
  const res = await apiFetch('/api/branches', { method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: branch.id, ...result }) });
  const data = await res.json();
  if (res.ok && data.success) { appState.branches = data.branches; appState.allBranches = data.allBranches || data.branches; populateContextSwitchers(); renderBranches(); showToast('Branch updated.'); }
  else showLightbox({ title: 'Error', message: data.error || 'Failed to update branch.', type: 'error' });
};

window.openDeleteBranchModal = async function (branchId) {
  const ok = await showCustomConfirm({ title: 'Delete Branch', message: `Delete branch ${branchId}?`, confirmText: 'Delete', type: 'warning' });
  if (!ok) return;
  const res = await apiFetch(`/api/branches?id=${encodeURIComponent(branchId)}`, { method: 'DELETE' });
  const data = await res.json();
  if (res.ok && data.success) { appState.branches = data.branches; appState.allBranches = data.allBranches || data.branches; populateContextSwitchers(); renderBranches(); renderRootBranchesSection(); showToast('Branch deleted.'); }
};

// ROOT-ONLY MULTI-BRANCH MANAGEMENT (SINGLE INSTITUTION + DRAG-AND-DROP DEFAULT)
function renderRootBranchesSection() {
  const tbody = document.getElementById('root-branches-table-body');
  if (!tbody || !isSuperAdminRole(appState.userRole)) return;

  const list = appState.allBranches && appState.allBranches.length ? appState.allBranches : (appState.branches || []);
  if (list.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(4, 'apartment', 'No Branches Found', 'Create a new branch using the button above.');
    return;
  }

  tbody.innerHTML = list.map((b, idx) => {
    const code = b.code || b.id;
    const isInactive = String(b.status || 'active').toLowerCase() === 'inactive';
    const isTopDefault = idx === 0 || Number(b.isDefault) === 1 || list.length === 1;
    return `
      <tr draggable="true" ondragstart="handleBranchDragStart(event, '${escHtmlJs(b.id)}')" ondragend="handleBranchDragEnd(event)" ondragover="handleBranchDragOver(event)" ondragleave="handleBranchDragLeave(event)" ondrop="handleBranchDrop(event, '${escHtmlJs(b.id)}', 'root')" class="${isTopDefault ? 'bg-emerald-50/40' : 'hover:bg-slate-50'} cursor-grab active:cursor-grabbing transition">
        <td class="py-3 px-4 font-semibold text-slate-900">
          <div class="flex items-center gap-2">
            <span class="material-symbols-outlined text-slate-400 text-base select-none" title="Drag to top to set as Default Branch">drag_indicator</span>
            <div>
              <div class="flex items-center gap-1.5 flex-wrap">
                <span>${escHtml(b.name)}</span>
                ${isTopDefault ? `<span class="px-1.5 py-0.5 text-[9px] font-mono bg-emerald-600 text-white rounded-[12px]">DEFAULT</span>` : ''}
              </div>
              <div class="text-[11px] font-mono text-slate-500">Code: ${escHtml(code)} • ${escHtml(oxyfitBranchEcosystemSerial(b))}</div>
            </div>
          </div>
        </td>
        <td class="py-3 px-4 text-slate-600">${escHtml(b.city || 'N/A')} ${b.phone ? '• ' + escHtml(b.phone) : ''}</td>
        <td class="py-3 px-4"><span class="status-badge ${isInactive ? 'status-inactive' : 'status-active'}">${escHtml((b.status || 'active').toUpperCase())}</span></td>
        <td class="py-3 px-4 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
          ${oxyfitRowActionsHtml([
                ...(!isTopDefault && list.length > 1 ? [{ icon: 'star', label: 'Set Default', onclick: `setBranchAsDefaultTop('${escHtmlJs(b.id)}', 'root')` }] : []),
                { icon: 'edit', label: 'Edit', onclick: `openEditRootBranchModal('${escHtmlJs(b.id)}')` },
                ...(!isTopDefault ? [
                  { icon: isInactive ? 'check_circle' : 'block', label: isInactive ? 'Enable' : 'Disable', onclick: `toggleRootBranchStatus('${escHtmlJs(b.id)}', '${isInactive ? 'active' : 'inactive'}')` },
                  { icon: 'delete', label: 'Delete', onclick: `deleteRootBranch('${escHtmlJs(b.id)}', '${escHtmlJs(b.institutionId || 'inst_default')}')`, danger: true }
                ] : [])
              ])}
        </td>
      </tr>
    `;
  }).join('');
}

window.toggleRootBranchStatus = async function (branchId, nextStatus) {
  if (!isSuperAdminRole(appState.userRole)) return;
  if (window._branchStatusBusy) return;
  const ok = await showCustomConfirm({
    title: nextStatus === 'inactive' ? 'Disable Branch' : 'Enable Branch',
    message: `Are you sure you want to ${nextStatus === 'inactive' ? 'disable' : 'enable'} branch '${branchId}'?`,
    confirmText: nextStatus === 'inactive' ? 'Disable' : 'Enable',
    type: nextStatus === 'inactive' ? 'warning' : 'info'
  });
  if (!ok) return;
  window._branchStatusBusy = true;
  try {
    const res = await apiFetch('/api/branches/status', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: branchId, status: nextStatus })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success !== false) {
      appState.branches = data.branches;
      appState.allBranches = data.allBranches || data.branches;
      populateContextSwitchers();
      renderRootBranchesSection();
      showToast(data.message || `Branch ${branchId} set to ${nextStatus}.`);
    } else {
      showLightbox({ title: 'Error', message: data.error || 'Failed to update branch status.', type: 'error' });
    }
  } catch (err) {
    showLightbox({ title: 'Error', message: 'Network error — branch status was not changed.', type: 'error' });
  } finally {
    window._branchStatusBusy = false;
  }
};

window.openAddRootBranchModal = async function () {
  if (!isSuperAdminRole(appState.userRole)) return;
  const result = await showCustomPrompt({
    title: 'Create New Branch',
    message: 'Add a location with its contact details and ID card branding',
    confirmText: 'Create Branch',
    fields: [
      { name: 'name', label: 'Branch Name *', required: true },
      { name: 'code', label: 'Branch Code (e.g. EAST) *', required: true },
      { name: 'city', label: 'City', required: true },
      { name: 'state', label: 'State' },
      { name: 'address', label: 'Address' },
      { name: 'phone', label: 'Phone' },
      ...BRANCH_IDCARD_BRANDING_FIELDS
    ]
  });
  if (!result) return;
  const res = await apiFetch('/api/branches', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ ...result, institutionId: 'inst_default' })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    appState.branches = data.branches;
    appState.allBranches = data.allBranches || data.branches;
    populateContextSwitchers();
    renderRootBranchesSection();
    showToast('Branch created.');
  } else {
    showLightbox({ title: 'Error', message: data.error || 'Failed to create branch.', type: 'error' });
  }
};

window.openEditRootBranchModal = async function (branchId) {
  if (!isSuperAdminRole(appState.userRole)) return;
  const source = appState.allBranches && appState.allBranches.length ? appState.allBranches : (appState.branches || []);
  const branch = source.find(b => b.id === branchId || b.code === branchId);
  if (!branch) return;
  const result = await showCustomPrompt({
    title: `Edit Branch - ${branch.name}`,
    message: 'Update contact details and ID card branding for this branch',
    confirmText: 'Save Changes',
    fields: [
      { name: 'name', label: 'Branch Name *', value: branch.name, required: true },
      { name: 'code', label: 'Code *', value: branch.code || branch.id, required: true },
      { name: 'city', label: 'City', value: branch.city || '', required: true },
      { name: 'state', label: 'State', value: branch.state || '' },
      { name: 'address', label: 'Address', value: branch.address || '' },
      { name: 'phone', label: 'Phone', value: branch.phone || '' },
      { name: 'email', label: 'Branch Contact Email (shown on ID card)', type: 'email', value: branch.email || '' },
      { name: 'logoUrl', label: 'Branch Logo URL / Path (shown on ID card)', type: 'url', value: branch.logoUrl || '' },
      { name: 'accentColor', label: 'Accent Color (hex, e.g. #d90429)', value: branch.accentColor || '#d90429' },
      { name: 'status', label: 'Status', type: 'select', options: ['active', 'inactive'], value: branch.status || 'active' }
    ]
  });
  if (!result) return;
  const res = await apiFetch('/api/branches', {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ id: branch.id, institutionId: branch.institutionId || 'inst_default', ...result })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    appState.branches = data.branches;
    appState.allBranches = data.allBranches || data.branches;
    populateContextSwitchers();
    renderRootBranchesSection();
    showToast('Branch updated.');
  } else {
    showLightbox({ title: 'Error', message: data.error || 'Failed to update branch.', type: 'error' });
  }
};

window.deleteRootBranch = async function (branchId, instId) {
  const ok = await showCustomConfirm({ title: 'Delete Branch', message: `Permanently delete branch '${branchId}'?`, confirmText: 'Delete Branch', type: 'warning' });
  if (!ok) return;
  const res = await apiFetch(`/api/branches?id=${encodeURIComponent(branchId)}&institutionId=${encodeURIComponent(instId || '')}`, { method: 'DELETE' });
  const data = await res.json();
  if (res.ok && data.success) {
    appState.branches = data.branches;
    appState.allBranches = data.allBranches || data.branches;
    populateContextSwitchers();
    renderRootBranchesSection();
    showToast('Branch deleted.');
  } else {
    showLightbox({ title: 'Error', message: data.error || 'Failed to delete branch.', type: 'error' });
  }
};

function renderInstitutions() {
  const container = document.getElementById('institutions-container');
  if (!container) return;
  const list = appState.institutions || [];
  const isRoot = isSuperAdminRole(appState.userRole);
  container.innerHTML = list.map(i => {
    const brCount = (appState.branches || []).filter(b => (b.institutionId || 'inst_default') === i.id).length;
    const admCount = (appState.users || []).filter(u => (u.institutionId || 'inst_default') === i.id && ['admin'].includes(normalizeRoleKey(u.role)) && u.status !== 'retired').length;
    return `
    <div class="p-4 bg-slate-50 rounded-[12px] border border-slate-200 space-y-2 text-xs">
      <div class="flex items-center justify-between gap-2">
        <strong class="text-sm text-slate-900">${escHtml(i.name)}</strong>
        <span class="status-badge ${i.status === 'active' ? 'status-active' : 'status-inactive'}">${escHtml(i.status)}</span>
      </div>
      <div class="font-mono text-slate-500">Code: ${escHtml(i.code)} • Plan: ${escHtml(i.plan || 'enterprise')}</div>
      <div class="text-slate-600">${escHtml(i.city || '')} ${escHtml(i.email || '')}</div>
      <div class="text-[11px] text-slate-500">Branches: <strong class="text-slate-800">${brCount}</strong> • Admins: <strong class="text-slate-800">${admCount}</strong></div>
      <div class="pt-2 flex justify-end">
        ${oxyfitRowActionsHtml([
          { icon: 'swap_horiz', label: 'Switch To', onclick: `switchInstitutionContext('${escHtmlJs(i.id)}')` },
          ...(isRoot ? [{ icon: 'add_business', label: '+ Branch', onclick: `openAddBranchForInstitutionModal('${escHtmlJs(i.id)}')` }] : []),
          ...(isRoot ? [{ icon: 'person_add', label: '+ Admin', onclick: `openAssignInstitutionAdminModal('${escHtmlJs(i.id)}')` }] : []),
          ...(isRoot && i.id !== 'inst_default' ? [{ icon: 'delete', label: 'Delete', onclick: `deleteInstitution('${escHtmlJs(i.id)}')`, danger: true }] : [])
        ])}
      </div>
    </div>
  `;
  }).join('') || '<div class="text-xs text-slate-400">No institutions found.</div>';
}

window.openAddBranchForInstitutionModal = async function (institutionId) {
  const inst = (appState.institutions || []).find(x => x.id === institutionId);
  const resPrompt = await showCustomPrompt({
    title: 'Create Branch for Institution',
    message: `Add a branch under ${inst?.name || institutionId}:`,
    confirmText: 'Create Branch',
    fields: [
      { name: 'name', label: 'Branch Name', required: true },
      { name: 'code', label: 'Branch Code (e.g. BR02)', required: true },
      { name: 'city', label: 'City' },
      { name: 'state', label: 'State' },
      { name: 'address', label: 'Address' },
      { name: 'phone', label: 'Contact Phone' },
      { name: 'email', label: 'Contact Email (ID card)', type: 'email' },
      { name: 'logoUrl', label: 'Logo URL / Path (ID card)', type: 'url' },
      { name: 'accentColor', label: 'Accent Color (hex, e.g. #d90429)' }
    ]
  });
  if (!resPrompt) return;
  const res = await apiFetch('/api/branches', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ ...resPrompt, institutionId })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    await loadDatabase();
    await renderAllViews();
    showToast('Branch created for institution.');
  } else {
    showLightbox({ title: 'Branch Error', message: data.error || 'Failed to create branch.', type: 'error' });
  }
};

window.openAssignInstitutionAdminModal = async function (institutionId) {
  const inst = (appState.institutions || []).find(x => x.id === institutionId);
  const resPrompt = await showCustomPrompt({
    title: 'Assign Institution Admin',
    message: `Create Tenant Admin for ${inst?.name || institutionId} (username auto-generated from name):`,
    confirmText: 'Assign Admin',
    fields: [
      { name: 'name', label: 'Full Name', required: true },
      { name: 'email', label: 'Email Address', type: 'email', required: true },
      { name: 'password', label: 'Temporary Password (min. 6 characters)', type: 'password', required: true }
    ]
  });
  if (!resPrompt) return;
  if (!isValidEmailAddress(resPrompt.email)) {
    showLightbox({ title: 'Invalid Email', message: 'Please enter a valid email address.', type: 'error' });
    return;
  }
  const res = await apiFetch('/api/staff', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      name: resPrompt.name,
      email: resPrompt.email,
      password: resPrompt.password,
      role: 'admin',
      institutionId,
      branchId: 'all'
    })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    await loadDatabase();
    await renderAllViews();
    showLightbox({ title: 'Institution Admin Assigned', message: data.message, type: 'success' });
  } else {
    showLightbox({ title: 'Error', message: data.error || 'Failed to assign institution admin.', type: 'error' });
  }
};

window.openAddInstitutionModal = async function () {
  const resPrompt = await showCustomPrompt({
    title: 'Create New SaaS Institution',
    message: 'Create a separate organisation with its own branches and staff',
    confirmText: 'Create Institution',
    fields: [
      { name: 'name', label: 'Organization Name', required: true },
      { name: 'code', label: 'Short Code (e.g. KMP)', required: true },
      { name: 'email', label: 'Admin Email' },
      { name: 'city', label: 'City' },
      { name: 'plan', label: 'SaaS Plan', type: 'select', options: ['starter', 'pro', 'enterprise'], value: 'enterprise' }
    ]
  });
  if (!resPrompt) return;
  const res = await apiFetch('/api/institutions', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(resPrompt) });
  const data = await res.json();
  if (res.ok && data.success) { appState.institutions = data.institutions; populateContextSwitchers(); renderInstitutions(); showToast('Institution created.'); }
  else showToast(data.error || 'Error creating institution.');
};

window.deleteInstitution = async function (id) {
  const ok = await showCustomConfirm({ title: 'Delete Institution', message: 'Delete this institution tenant?', confirmText: 'Delete', type: 'warning' });
  if (!ok) return;
  const res = await apiFetch(`/api/institutions?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
  const data = await res.json();
  if (res.ok && data.success) { appState.institutions = data.institutions; populateContextSwitchers(); renderInstitutions(); }
};

// ==========================================
// APPLICATION CONSOLE (ADMISSIONS, EXAMS & CUSTOM LINKS)
// ==========================================
window.switchAppConsoleTab = function (tabName) {
  document.getElementById('app-console-sec-admissions')?.classList.toggle('hidden', tabName !== 'admissions');
  document.getElementById('app-console-sec-beltexams')?.classList.toggle('hidden', tabName !== 'beltexams');
  document.getElementById('app-console-sec-customforms')?.classList.toggle('hidden', tabName !== 'customforms');
  ['admissions', 'beltexams', 'customforms'].forEach(t => {
    const btn = document.getElementById(`app-console-tab-${t}`);
    if (btn) btn.className = `px-4 py-2.5 rounded-2xl font-extrabold text-xs transition flex items-center gap-2 ${t === tabName ? 'bg-red-600 text-white shadow-sm' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'}`;
  });
  if (tabName === 'admissions') loadPendingAdmissions();
  if (tabName === 'beltexams') renderBeltExamApplications();
  if (tabName === 'customforms') renderApplicationForms();
};

window.copyAdmissionUrl = function () {
  const url = document.getElementById('public-admission-url-display')?.value || appUrl('admission');
  navigator.clipboard?.writeText(url);
  showToast('Public Admission URL copied.');
};

window.copyBeltExamUrl = function () {
  const url = document.getElementById('belt-exam-url-display')?.value || appUrl('belt-exam');
  navigator.clipboard?.writeText(url);
  showToast(`Public ${tTerm('exam', 'Exam')} URL copied.`);
};

function setupAdmissionsHandlers() {
  document.getElementById('close-admissions-modal')?.addEventListener('click', () => closeSpecificModal('pending-admissions-modal'));
  document.getElementById('close-doc-preview-modal')?.addEventListener('click', () => closeSpecificModal('doc-preview-modal'));
}

window.openPendingAdmissionsModal = function () {
  if (!isModuleEnabled('admissions')) {
    showLightbox({ title: 'Module Disabled', message: 'The Admissions module is disabled for this organisation.', type: 'warning' });
    return;
  }
  if (!canUserAccessModule('applications', 'view')) {
    showLightbox({ title: 'Access Restricted', message: 'Admission verification is restricted.', type: 'warning' });
    return;
  }
  loadPendingAdmissions();
  pushModalStack('pending-admissions-modal');
};

async function loadPendingAdmissions() {
  if (!appState.isAuthenticated || !canUserAccessModule('applications', 'view')) return;
  const statusFilter = document.getElementById('adm-status-filter')?.value || 'pending';
  const { data } = await fetchWithRetry(`/api/admissions/pending?status=${encodeURIComponent(statusFilter)}`);
  if (data && data.success) {
    currentPendingAdmissionsList = data.admissions || [];
    const pendingCnt = currentPendingAdmissionsList.filter(a => a.status === 'pending').length;
    const setT = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
    setT('header-admissions-badge', pendingCnt);
    setT('mobile-admissions-badge', pendingCnt);
    setT('adm-modal-count-badge', `${pendingCnt} Pending`);
    setT('admissions-console-count-badge', currentPendingAdmissionsList.length);
    setT('beltexam-console-count-badge', (appState.beltExams || []).length);
    document.getElementById('header-admissions-btn')?.classList.toggle('hidden', pendingCnt === 0);
    document.getElementById('mobile-admissions-btn')?.classList.toggle('hidden', pendingCnt === 0);
    renderPendingAdmissionsList();
  }
}

function renderPendingAdmissionsList() {
  const containers = [document.getElementById('admissions-list-container'), document.getElementById('console-admissions-list')].filter(Boolean);
  containers.forEach(c => {
    if (currentPendingAdmissionsList.length === 0) {
      c.innerHTML = `<div class="py-10 text-center text-slate-400 text-xs">No admission applications found.</div>`;
    } else {
      c.innerHTML = currentPendingAdmissionsList.map(a => `
        <div onclick="selectAdmissionForReview('${escHtmlJs(a.id)}')" class="p-3 rounded-xl border cursor-pointer flex items-center gap-3 ${a.id === currentSelectedAdmissionId ? 'bg-red-50 border-red-300' : 'bg-white border-slate-200 hover:bg-slate-50'}">
          <img class="w-10 h-10 rounded-full object-cover border border-slate-200 shrink-0" src="${escHtml(a.avatar || DEFAULT_AVATAR)}" alt=""/>
          <div class="overflow-hidden flex-1">
            <div class="font-bold text-xs text-slate-900 truncate">${escHtml(a.name)}</div>
            <div class="text-[10px] text-slate-500 font-mono">${escHtml(a.applicationId || a.id)} • ${escHtml(oxyfitBranchOrDefault(a.branchId))}</div>
            <span class="status-badge status-${escHtml(a.status || 'pending')} text-[9px]">${escHtml(a.status || 'pending')}</span>
          </div>
        </div>
      `).join('');
    }
  });
  if (!currentSelectedAdmissionId && currentPendingAdmissionsList.length > 0) {
    selectAdmissionForReview(currentPendingAdmissionsList[0].id);
  }
}

window.selectAdmissionForReview = function (admissionId) {
  currentSelectedAdmissionId = admissionId;
  renderPendingAdmissionsList();
  const a = currentPendingAdmissionsList.find(x => x.id === admissionId);
  const panes = [document.getElementById('admission-detail-pane'), document.getElementById('console-admission-detail')].filter(Boolean);
  if (!a) return;
  const docs = Array.isArray(a.documents) ? a.documents : [];
  const html = `
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 p-4 bg-slate-50 rounded-xl border border-slate-200">
      <div class="flex items-center gap-3">
        <img src="${escHtml(a.avatar || DEFAULT_AVATAR)}" class="w-14 h-14 rounded-full object-cover border-2 border-red-500" alt=""/>
        <div><h3 class="font-extrabold text-base">${escHtml(a.name)}</h3><div class="font-mono text-xs text-red-600">${escHtml(a.applicationId || a.id)} • Branch: ${escHtml(oxyfitBranchOrDefault(a.branchId))}</div></div>
      </div>
      <span class="status-badge status-${escHtml(a.status || 'pending')}">${escHtml(a.status || 'pending')}</span>
    </div>
    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
      <div class="p-3 bg-slate-50 rounded-xl border border-slate-200 space-y-1">
        <div><strong>DOB / Gender:</strong> ${escHtml(a.dob || 'N/A')} / ${escHtml(a.gender || 'N/A')}</div>
        <div><strong>${escHtml(tTerm('level', 'Level'))}:</strong> ${escHtml(a.belt || getMemberLevelOptions()[0] || '')}</div>
        <div><strong>Plan:</strong> ${escHtml(a.membershipPlan || 'Monthly')}</div>
      </div>
      <div class="p-3 bg-slate-50 rounded-xl border border-slate-200 space-y-1">
        <div><strong>Phone:</strong> ${escHtml(a.phone)}</div>
        <div><strong>Email:</strong> ${escHtml(a.email)}</div>
        <div><strong>Gov ID:</strong> ${escHtml(a.govIdType || '')} ${escHtml(a.govIdNumber || '')}</div>
      </div>
    </div>
    <div class="space-y-2 text-xs">
      <strong>Documents (${docs.length})</strong>
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
        ${docs.map(d => `<div class="p-2.5 bg-slate-50 rounded-xl border border-slate-200 flex items-center justify-between"><span class="truncate font-bold">${escHtml(d.name)}</span><button onclick="previewAdmissionDoc('${escHtmlJs(a.id)}','${escHtmlJs(d.id)}')" class="px-2 py-1 bg-white border border-slate-200 rounded-xl font-bold">Preview</button></div>`).join('') || '<div class="text-slate-400">No documents attached.</div>'}
      </div>
    </div>
    ${a.status === 'pending' && canUserAccessModule('applications', 'approve') ? `
      <div class="p-4 bg-white border border-slate-200 rounded-xl space-y-3 text-xs">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div><label class="font-bold block mb-1">Confirm ${escHtml(tTerm('level', 'Level'))}</label><select id="adm-confirm-belt" class="w-full">${getMemberLevelOptions().map(v => `<option value="${escHtml(v)}"${v === a.belt ? ' selected' : ''}>${escHtml(v)}</option>`).join('')}</select></div>
          <div><label class="font-bold block mb-1">Monthly Fee</label><input type="number" id="adm-confirm-fee" value="${escHtml(String(orgMonthlyFee() || ""))}" class="w-full font-mono font-bold" /></div>
        </div>
        <div class="flex justify-between gap-2">
          <button onclick="rejectAdmission('${escHtmlJs(a.id)}')" class="px-4 py-2 bg-slate-100 text-red-600 font-bold rounded-xl">Reject</button>
          <button onclick="approveAdmission('${escHtmlJs(a.id)}')" class="px-5 py-2 bg-red-600 text-white font-bold rounded-xl">Approve & Enroll Student</button>
        </div>
      </div>
    ` : ''}
  `;
  panes.forEach(p => { p.innerHTML = html; });
};

window.previewAdmissionDoc = function (admissionId, docId) {
  const a = currentPendingAdmissionsList.find(x => x.id === admissionId);
  const doc = (a?.documents || []).find(d => d.id === docId);
  if (!doc) return;
  const data = String(doc.data || '');
  const safeData = /^(data:image\/(png|jpe?g|webp|gif);base64,[a-z0-9+/=\s]+|https?:\/\/)/i.test(data) || /^\/(?!\/)/.test(data) ? data : '';
  const isPdf = doc.type === 'application/pdf';
  if (!safeData) return;
  document.getElementById('doc-preview-title').textContent = doc.name || 'Document';
  const dl = document.getElementById('doc-preview-download-btn');
  if (dl) { dl.href = safeData; dl.setAttribute('download', doc.name || 'document'); }
  const body = document.getElementById('doc-preview-body');
  if (!body) return;
  body.textContent = '';
  if (String(doc.type || '').startsWith('image/') && !isPdf) {
    const img = document.createElement('img');
    img.src = safeData;
    img.className = 'max-h-[580px] object-contain';
    img.alt = doc.name || 'Document preview';
    body.appendChild(img);
  } else if (isPdf) {
    const embed = document.createElement('embed');
    embed.src = safeData;
    embed.type = 'application/pdf';
    embed.width = '100%';
    embed.height = '580px';
    body.appendChild(embed);
  } else {
    const msg = document.createElement('div');
    msg.className = 'p-6 text-center text-xs';
    msg.textContent = 'Click Download above to view this document.';
    body.appendChild(msg);
  }
  pushModalStack('doc-preview-modal');
};

window.approveAdmission = async function (admissionId) {
  const ok = await showCustomConfirm({ title: 'Approve Admission', message: 'Approve this applicant and generate their active student record & initial fee invoice?', confirmText: 'Approve Admission', type: 'info' });
  if (!ok) return;
  const assignedBelt = document.getElementById('adm-confirm-belt')?.value || getMemberLevelOptions()[0] || '';
  const monthlyFee = parseInt(document.getElementById('adm-confirm-fee')?.value || orgMonthlyFee(), 10);
  const res = await apiFetch('/api/admissions/approve', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ admissionId, assignedBelt, monthlyFee })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    showLightbox({ title: 'Admission Approved!', message: data.message, type: 'success' });
    await loadDatabase();
    await renderAllViews();
    await loadPendingAdmissions();
  } else {
    showLightbox({ title: 'Error', message: data.error || 'Approval failed.', type: 'error' });
  }
};

window.rejectAdmission = async function (admissionId) {
  const promptRes = await showCustomPrompt({
    title: 'Reject Admission',
    message: 'The applicant will see this reason',
    confirmText: 'Reject',
    fields: [{ name: 'reason', label: 'Reason', value: 'Incomplete documentation', required: true }]
  });
  if (!promptRes) return;
  const res = await apiFetch('/api/admissions/reject', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ admissionId, rejectionReason: promptRes.reason })
  });
  if (res.ok) { showToast('Admission rejected.'); await loadPendingAdmissions(); }
};

function setupBeltExamAndCustomFormsHandlers() {
  document.getElementById('belt-exam-config-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    if (form.dataset.busy === '1') return;
    const submitBtn = form.querySelector('button[type="submit"]');
    const enabled = document.getElementById('be-cfg-enabled')?.value || 'true';
    const limit = document.getElementById('be-cfg-limit')?.value || '0';
    const expiry = document.getElementById('be-cfg-expiry')?.value || '';
    form.dataset.busy = '1';
    if (submitBtn) submitBtn.disabled = true;
    try {
      const res = await apiFetch('/api/admin/config', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ beltExamEnabled: enabled, belt_exam_active: enabled === 'true' ? '1' : '0', beltExamLimit: limit, beltExamExpiry: expiry })
      });
      const data = await res.json().catch(() => ({}));
      if (res.ok && data.success !== false) {
        appState.config.beltExamEnabled = enabled;
        appState.config.belt_exam_active = enabled === 'true' ? '1' : '0';
        appState.config.beltExamLimit = limit;
        appState.config.beltExamExpiry = expiry;
        updateDynamicBrandingUI();
        syncLoginBeltExamLinkVisibility();
        showToast(`${tTerm('exam', 'Exam')} configuration saved.`);
      } else {
        showLightbox({ title: 'Save Failed', message: data.error || `${tTerm('exam', 'Exam')} configuration could not be saved.`, type: 'error' });
      }
    } catch (err) {
      showLightbox({ title: 'Save Failed', message: `Network error — ${tTerm('exam', 'Exam')} configuration was not saved.`, type: 'error' });
    } finally {
      form.dataset.busy = '0';
      if (submitBtn) submitBtn.disabled = false;
    }
  });

  document.getElementById('custom-form-builder-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = {
      title: document.getElementById('cf-title').value.trim(),
      formType: document.getElementById('cf-type').value,
      branchId: document.getElementById('cf-branch').value || oxyfitDefaultBranchId(),
      expiresAt: document.getElementById('cf-expires').value || '',
      maxSubmissions: parseInt(document.getElementById('cf-max').value || '0', 10),
      accessMode: document.getElementById('cf-access').value,
      description: document.getElementById('cf-desc').value.trim()
    };
    const res = await apiFetch('/api/application-forms', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
    const data = await res.json();
    if (res.ok && data.success) {
      e.target.reset();
      closeSpecificModal('custom-form-modal');
      await loadDatabase();
      renderApplicationForms();
      showToast('Dynamic application link generated!');
    } else {
      showToast(data.error || 'Failed to create form.');
    }
  });
}

window.openCustomFormModal = function () {
  const form = document.getElementById('custom-form-builder-form');
  if (form) form.reset();
  const sel = document.getElementById('cf-branch');
  if (sel && Array.isArray(appState.branches) && appState.branches.length > 0) {
    sel.innerHTML = appState.branches.map(b => `<option value="${escHtml(b.code || b.id)}">${escHtml(b.name)}</option>`).join('');
  }
  pushModalStack('custom-form-modal');
};

window.toggleBeltExamActivation = async function (enabled) {
  const chk = document.getElementById('cfg-belt-exam-enabled');
  // Re-entry guard: ignore rapid repeat clicks while a confirm/save is in flight.
  if (chk && chk.dataset.pending === '1') {
    chk.checked = chk.dataset.confirmed === '1';
    return;
  }
  const previous = chk ? !enabled : false;
  if (chk) chk.dataset.pending = '1';
  try {
    const ok = await showCustomConfirm({
      title: `${enabled ? 'Activate' : 'Deactivate'} ${tTerm('exam', 'Exam')} Portal`,
      message: enabled ? 'Enable public access and login visibility for /belt-exam?' : 'Disable and block public access to /belt-exam?',
      confirmText: enabled ? 'Activate' : 'Deactivate',
      type: enabled ? 'info' : 'warning'
    });
    if (!ok) {
      if (chk) chk.checked = previous;
      return;
    }
    if (chk) chk.disabled = true;
    const res = await apiFetch('/api/admin/config', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ beltExamEnabled: enabled ? 'true' : 'false', belt_exam_active: enabled ? '1' : '0' })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success !== false) {
      appState.config.beltExamEnabled = enabled ? 'true' : 'false';
      appState.config.belt_exam_active = enabled ? '1' : '0';
      if (chk) chk.dataset.confirmed = enabled ? '1' : '0';
      updateDynamicBrandingUI();
      syncLoginBeltExamLinkVisibility();
      showToast(`${tTerm('exam', 'Exam')} Portal ${enabled ? 'activated' : 'deactivated'}.`);
    } else {
      if (chk) chk.checked = previous;
      showLightbox({ title: 'Update Failed', message: data.error || `Could not update ${tTerm('exam', 'Exam')} Portal access.`, type: 'error' });
    }
  } catch (err) {
    if (chk) chk.checked = previous;
    showLightbox({ title: 'Update Failed', message: `Network error — ${tTerm('exam', 'Exam')} Portal access was not changed.`, type: 'error' });
  } finally {
    if (chk) {
      chk.dataset.pending = '0';
      chk.disabled = false;
    }
  }
};

window.toggleNewAdmissionActivation = async function (enabled) {
  const chk = document.getElementById('cfg-new-admission-enabled');
  if (chk && chk.dataset.pending === '1') {
    chk.checked = chk.dataset.confirmed === '1';
    return;
  }
  const previous = chk ? chk.dataset.confirmed === '1' : !enabled;
  if (chk) chk.dataset.pending = '1';
  try {
    const ok = await showCustomConfirm({
      title: enabled ? 'Enable New Admission' : 'Disable New Admission',
      message: enabled ? 'Show the New Admission option on the login form and accept public applications on /admission?' : 'Hide the New Admission option from the login form and block public submissions on /admission?',
      confirmText: enabled ? 'Enable' : 'Disable',
      type: enabled ? 'info' : 'warning'
    });
    if (!ok) {
      if (chk) chk.checked = previous;
      return;
    }
    if (chk) chk.disabled = true;
    const res = await apiFetch('/api/admin/config', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ newAdmissionEnabled: enabled ? 'true' : 'false', new_admission_active: enabled ? '1' : '0' })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success !== false) {
      appState.config.newAdmissionEnabled = enabled ? 'true' : 'false';
      appState.config.new_admission_active = enabled ? '1' : '0';
      if (chk) chk.dataset.confirmed = enabled ? '1' : '0';
      updateDynamicBrandingUI();
      syncLoginBeltExamLinkVisibility();
      showToast(`New Admission ${enabled ? 'enabled' : 'disabled'}.`);
    } else {
      if (chk) chk.checked = previous;
      showLightbox({ title: 'New Admission Update Failed', message: data.error || 'Could not update New Admission settings.', type: 'error' });
    }
  } catch (err) {
    if (chk) chk.checked = previous;
    showLightbox({ title: 'New Admission Update Failed', message: 'Network error — New Admission settings were not changed.', type: 'error' });
  } finally {
    if (chk) {
      chk.dataset.pending = '0';
      chk.disabled = false;
    }
  }
};

window.renderBeltExamApplications = function () {
  const tbody = document.getElementById('belt-exam-table-body');
  if (!tbody) return;
  const statusFilter = document.getElementById('be-status-filter')?.value || 'all';
  const q = (document.getElementById('be-search-input')?.value || '').toLowerCase().trim();
  const filtered = (appState.beltExams || []).filter(e => {
    if (statusFilter !== 'all' && (e.status || 'pending').toLowerCase() !== statusFilter) return false;
    if (q && !(e.candidateName || '').toLowerCase().includes(q) && !(e.studentId || '').toLowerCase().includes(q)) return false;
    return true;
  });
  if (filtered.length === 0) { tbody.innerHTML = renderEmptyStateRow(8, 'military_tech', `No ${tTerm('exam', 'Exam')} Applications`, 'Submitted applications appear here.'); return; }

  const canApprove = canUserAccessModule('exams', 'approve');
  tbody.innerHTML = filtered.map(app => `
    <tr class="hover:bg-slate-50">
      <td class="py-3 px-4 font-mono font-bold">${escHtml(app.examAppId || app.id)}</td>
      <td class="py-3 px-4"><strong>${escHtml(app.candidateName)}</strong><div class="font-mono text-[10px] text-slate-400">${escHtml(app.studentId)}</div></td>
      <td class="py-3 px-4 font-mono text-xs">${escHtml(oxyfitBranchOrDefault(app.dojoBranch))}</td>
      <td class="py-3 px-4">${escHtml(app.currentBelt)}</td>
      <td class="py-3 px-4 font-bold text-red-600">${escHtml(app.targetBelt)}</td>
      <td class="py-3 px-4 font-mono">${escHtml((app.submittedAt || app.createdAt || '').split('T')[0])}</td>
      <td class="py-3 px-4"><span class="status-badge status-${escHtml(app.status || 'pending')}">${escHtml(app.status || 'pending')}</span></td>
      <td class="py-3 px-4 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
        ${oxyfitRowActionsHtml([
          ...(canApprove && app.status === 'pending' ? [
            { icon: 'check_circle', label: 'Approve', onclick: `approveBeltExamApplication('${escHtmlJs(app.id)}')` },
            { icon: 'cancel', label: 'Reject', onclick: `rejectBeltExamApplication('${escHtmlJs(app.id)}')` }
          ] : []),
          ...(canUserAccessModule('exams', 'delete') ? [{ icon: 'delete', label: 'Delete', onclick: `deleteBeltExamApplication('${escHtmlJs(app.id)}')`, danger: true }] : [])
        ])}
      </td>
    </tr>
  `).join('');
};

window.approveBeltExamApplication = async function (examId) {
  const ok = await showCustomConfirm({ title: `Approve ${tTerm('exam', 'Exam')}`, message: 'Approve this application and record the promotion?', confirmText: 'Approve', type: 'info' });
  if (!ok) return;
  const res = await apiFetch('/api/belt-exams/approve', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ examId }) });
  const data = await res.json();
  if (res.ok && data.success) { await loadDatabase(); renderAllViews(); showToast(data.message); }
};

window.rejectBeltExamApplication = async function (examId) {
  const ok = await showCustomConfirm({ title: `Reject ${tTerm('exam', 'Exam')}`, message: 'Reject this application?', confirmText: 'Reject', type: 'warning' });
  if (!ok) return;
  const res = await apiFetch('/api/belt-exams/reject', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ examId }) });
  if (res.ok) { await loadDatabase(); renderAllViews(); showToast('Application rejected.'); }
};

window.deleteBeltExamApplication = async function (examId) {
  const ok = await showCustomConfirm({ title: `Delete ${tTerm('exam', 'Exam')} Application`, message: 'Permanently delete this application?', confirmText: 'Delete', type: 'warning' });
  if (!ok) return;
  const res = await apiFetch(`/api/belt-exams?id=${encodeURIComponent(examId)}`, { method: 'DELETE' });
  if (res.ok) { await loadDatabase(); renderAllViews(); showToast('Deleted.'); }
};

function renderApplicationForms() {
  const tbody = document.getElementById('application-forms-table-body');
  if (!tbody) return;
  const forms = appState.applicationForms || [];
  if (forms.length === 0) { tbody.innerHTML = renderEmptyStateRow(7, 'dynamic_form', 'No Custom Forms', 'Create a dynamic application link above.'); return; }
  tbody.innerHTML = forms.map(f => {
    const base = f.formType === 'exam' ? 'belt-exam' : 'admission';
    const url = `${appUrl(base)}?slug=${encodeURIComponent(f.slug)}${f.accessMode === 'token' && f.accessToken ? '&token=' + encodeURIComponent(f.accessToken) : ''}`;
    return `
      <tr class="hover:bg-slate-50">
        <td class="py-3 px-4"><strong>${escHtml(f.title)}</strong><div class="text-[10px] text-slate-500 uppercase">${escHtml(f.formType)} • ${escHtml(f.accessMode)}</div></td>
        <td class="py-3 px-4 font-mono">${escHtml(f.branchId)}</td>
        <td class="py-3 px-4"><button onclick="navigator.clipboard?.writeText('${escHtmlJs(url)}'); showToast('Link copied!');" class="px-2 py-1 bg-slate-100 border border-slate-200 rounded-full font-mono text-[10px] text-blue-700">Copy Link</button></td>
        <td class="py-3 px-4 font-mono text-[11px]">${escHtml(f.expiresAt ? f.expiresAt.replace('T', ' ') : 'Never')}</td>
        <td class="py-3 px-4 font-mono">${f.submissionCount || 0} / ${f.maxSubmissions || '∞'}</td>
        <td class="py-3 px-4"><span class="status-badge status-${escHtml(f.status)}">${escHtml(f.status)}</span></td>
        <td class="py-3 px-4 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
          ${oxyfitRowActionsHtml([
            { icon: 'content_copy', label: 'Copy Link', onclick: `navigator.clipboard?.writeText('${escHtmlJs(url)}'); showToast('Link copied!')` },
            { icon: 'delete', label: 'Delete', onclick: `deleteApplicationForm('${escHtmlJs(f.id)}')`, danger: true }
          ])}
        </td>
      </tr>
    `;
  }).join('');
}

window.deleteApplicationForm = async function (id) {
  const ok = await showCustomConfirm({ title: 'Delete Application Form', message: 'Permanently delete this shareable application form link?', confirmText: 'Delete Link', type: 'warning' });
  if (!ok) return;
  const res = await apiFetch(`/api/application-forms?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
  if (res.ok) { await loadDatabase(); renderApplicationForms(); showToast('Form link deleted.'); }
};

// ==========================================
// STAFF MANAGEMENT & RBAC POLICY MATRIX
// ==========================================
function renderManagerUsers() {
  renderAdminUsersTable();
  const tbody = document.getElementById('staff-directory-table-body');
  if (!tbody) return;

  const q = (document.getElementById('staff-search-input')?.value || '').toLowerCase().trim();
  const roleF = document.getElementById('staff-role-filter')?.value || 'all';
  const brF = document.getElementById('staff-branch-filter')?.value || 'all';
  const stF = document.getElementById('staff-status-filter')?.value || 'all';

  const isRoot = isSuperAdminRole(appState.userRole);
  const primaryRank = (u) => {
    const un = String(u.username || '').toLowerCase();
    const rk = normalizeRoleKey(u.role);
    if (isRoot) {
      if (un === 'root' || rk === 'root') return 0;
      if (un === 'admin' || rk === 'admin') return 1;
      return 2;
    }
    if (un === 'admin' || rk === 'admin') return 0;
    return 1;
  };
  const filtered = (appState.users || []).filter(u => {
    const uname = String(u.username || '').toLowerCase();
    const urole = normalizeRoleKey(u.role);
    if (!isRoot && (uname === 'root' || urole === 'root')) return false;
    if (roleF !== 'all' && urole !== normalizeRoleKey(roleF)) return false;
    if (brF !== 'all' && oxyfitBranchOrDefault(u.branchId) !== brF) return false;
    if (stF !== 'all' && (u.status || 'active') !== stF) return false;
    if (q && !(u.name || '').toLowerCase().includes(q) && !(u.username || '').toLowerCase().includes(q) && !(u.staffId || '').toLowerCase().includes(q)) return false;
    return true;
  }).slice().sort((a, b) => {
    const ap = primaryRank(a);
    const bp = primaryRank(b);
    if (ap !== bp) return ap - bp;
    return 0;
  });

  if (filtered.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(6, 'person', 'No Staff Members Found', 'Adjust your filters or create a new staff account.');
    return;
  }

  const isTenantAdm = isTenantAdminRole(appState.userRole);
  const canChangeRoleOrStatus = isRoot || isTenantAdm;
  const showPayslip = !isRoot && !isTenantAdm && canUserAccessModule('financials', 'create');
  tbody.innerHTML = filtered.map(u => {
    const st = String(u.status || 'active').toLowerCase();
    const isInactive = st === 'disabled' || st === 'retired';
    const roleKey = normalizeRoleKey(u.role) || 'viewer';
    const roleLbl = roleDisplayLabel(u.role);
    const isProtected = isProtectedPrivilegedAccountJs(u.username, u.role);
    const rowLocked = isRoot ? isProtected : (isProtected || u.isSystemReserved);
    const badgeRole = isSuperAdminRole(roleKey) ? 'root' : (isMemberPortalRole(roleKey) ? 'member' : roleKey);
    const unLow = String(u.username || '').toLowerCase();
    const isPrimary = isRoot ? (unLow === 'root' || roleKey === 'root') : (unLow === 'admin' || roleKey === 'admin');
    return `
      <tr class="${isPrimary ? 'bg-amber-50/70 border-b-2 border-amber-200' : 'hover:bg-slate-50'} cursor-pointer ${st === 'retired' ? 'opacity-75 bg-slate-50/70' : ''}" onclick="if(!event.target.closest('button,a,.oxy-row-actions'))openStaffProfileModal('${escHtmlJs(u.id)}')">
        <td class="py-3 px-5 font-mono text-blue-600 font-semibold whitespace-nowrap">${escHtml(u.staffId || '-')}</td>
        <td class="py-3 px-5">
          <div class="flex items-center gap-2.5">
            <img class="w-8 h-8 rounded-[12px] object-cover border border-slate-200 bg-white shrink-0" src="${escHtml(u.avatar || DEFAULT_AVATAR)}" alt=""/>
            <div>
              <div class="font-semibold text-slate-900 flex flex-wrap items-center gap-1.5 min-w-0"><span class="truncate">${escHtml(u.name)}</span>${isPrimary ? `<span class="px-1.5 py-0.5 text-[9px] font-mono bg-amber-100 text-amber-800 border border-amber-300 rounded-[12px]">PRIMARY ${escHtml(isRoot ? 'OWNER' : 'ADMIN')}</span>` : ''}</div>
              <div class="text-[10px] font-mono text-slate-500">@${escHtml(u.username)}${u.email ? ' • ' + escHtml(u.email) : ''}</div>
            </div>
          </div>
        </td>
        <td class="py-3 px-5"><span class="role-badge role-${escHtml(badgeRole)}">${escHtml(roleLbl)}</span></td>
        <td class="py-3 px-5 text-xs">
          <span class="font-mono font-semibold text-slate-800">${escHtml(oxyfitBranchOrDefault(u.branchId))}</span>
          ${u.designation ? `<div class="text-[10px] text-slate-500">${escHtml(u.designation)}</div>` : ''}
        </td>
        <td class="py-3 px-5 font-mono font-semibold text-slate-800">${escHtml(formatMoney(Number(u.monthlySalary || 0)))}</td>
        <td class="py-3 px-5"><span class="status-badge ${isInactive ? 'status-inactive' : 'status-active'}">${escHtml(st.toUpperCase())}</span></td>
      </tr>
    `;
  }).join('');
}

function renderAdminUsersTable() {
  const tbody = document.getElementById('admin-users-table-body');
  if (!tbody) return;
  const isRoot = isSuperAdminRole(appState.userRole);
  const canChangeRoleOrStatus = isRoot || isTenantAdminRole(appState.userRole);

  const scopeBadge = document.getElementById('adm-users-scope-badge');
  const scopeDesc = document.getElementById('adm-users-scope-desc');
  if (scopeBadge) scopeBadge.textContent = isRoot ? 'All Users Directory' : 'Tenant & Branch Scoped';
  if (scopeDesc) scopeDesc.textContent = isRoot ? 'Platform-wide control of users, organisations, roles and password resets.' : 'Manage managers and staff accounts across your branches (Default Admin pinned at top).';

  const q = (document.getElementById('adm-users-search')?.value || '').toLowerCase().trim();
  const roleF = document.getElementById('adm-users-role-filter')?.value || 'all';

  const primaryRank = (u) => {
    const un = String(u.username || '').toLowerCase();
    const rk = normalizeRoleKey(u.role);
    if (isRoot) {
      if (un === 'root' || rk === 'root') return 0;
      if (un === 'admin' || rk === 'admin') return 1;
      return 2;
    }
    if (un === 'admin' || rk === 'admin') return 0;
    return 1;
  };
  const list = (appState.users || []).filter(u => {
    const un = String(u.username || '').toLowerCase();
    const ur = normalizeRoleKey(u.role);
    if (!isRoot && (un === 'root' || ur === 'root')) return false;
    if (roleF !== 'all' && ur !== normalizeRoleKey(roleF)) return false;
    if (q) {
      const hay = `${u.name || ''} ${u.username || ''} ${u.staffId || ''} ${u.email || ''} ${u.branchId || ''}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  }).slice().sort((a, b) => primaryRank(a) - primaryRank(b));

  if (list.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(5, 'manage_accounts', 'No Users Found', 'No accounts match your filter criteria.');
    return;
  }

  tbody.innerHTML = list.map(u => {
    const st = String(u.status || 'active').toLowerCase();
    const isInactive = st === 'disabled' || st === 'retired';
    const unLow = String(u.username || '').toLowerCase();
    const roleKey = normalizeRoleKey(u.role) || 'viewer';
    const roleLbl = roleDisplayLabel(u.role);
    const isReserved = Boolean(u.isSystemReserved) || ['root', 'admin'].includes(unLow);
    const isProtected = isProtectedPrivilegedAccountJs(u.username, u.role);
    const rowLocked = isProtected || (!isRoot && isReserved);
    const badgeRole = isSuperAdminRole(roleKey) ? 'root' : (isMemberPortalRole(roleKey) ? 'member' : roleKey);
    const isPrimary = isRoot ? (unLow === 'root' || roleKey === 'root') : (unLow === 'admin' || roleKey === 'admin');
    const primaryLabel = isRoot ? 'PRIMARY OWNER' : 'PRIMARY ADMIN';
    return `
      <tr class="${isPrimary ? 'bg-amber-50/70 border-b-2 border-amber-200' : 'hover:bg-slate-50'} cursor-pointer ${st === 'retired' ? 'opacity-75 bg-slate-50/70' : ''}" onclick="if(!event.target.closest('button,a,.oxy-row-actions'))openStaffProfileModal('${escHtmlJs(u.id)}')">
        <td class="py-2.5 px-4 font-semibold">
          <div class="flex flex-wrap items-center gap-1.5 min-w-0">
            <span class="truncate">${escHtml(u.name)}</span>
            ${isPrimary ? `<span class="px-1.5 py-0.5 text-[9px] font-mono bg-amber-100 text-amber-800 border border-amber-300 rounded-[12px]">${primaryLabel}</span>` : ''}
          </div>
          <div class="text-[10px] font-mono text-slate-400">@${escHtml(u.username)} • Last: ${u.lastLoginAt ? escHtml(u.lastLoginAt.slice(0, 16).replace('T', ' ')) : 'Never'}</div>
        </td>
        <td class="py-2.5 px-4 font-mono text-blue-600 font-semibold">${escHtml(u.staffId || '-')}</td>
        <td class="py-2.5 px-4"><span class="role-badge role-${escHtml(badgeRole)}">${escHtml(roleLbl)}</span></td>
        <td class="py-2.5 px-4"><div class="flex flex-wrap gap-1">${(u.branchIds?.length ? u.branchIds : [u.branchId || oxyfitDefaultBranchId()]).map(b => `<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-[12px] bg-slate-100 border border-slate-200 font-mono text-[11px] text-slate-700" title="Branch code ${escHtml(b)}">${escHtml(oxyfitFullBranchId(b))}<span class="text-slate-400">${escHtml(b)}</span></span>`).join('')}</div>${isRoot && u.institutionId ? `<div class="text-[10px] text-slate-400 mt-0.5">${escHtml(u.institutionId)}</div>` : ''}</td>
        <td class="py-2.5 px-4"><span class="status-badge ${isInactive ? 'status-inactive' : 'status-active'}">${escHtml(st.toUpperCase())}</span></td>
      </tr>
    `;
  }).join('');
}
window.renderAdminUsersTable = renderAdminUsersTable;

// ==========================================
// MEMBER APPROVAL WORKFLOW (Pending / Approved / Rejected with History)
// ==========================================
let memberApprovalsFilter = 'pending';
appState.memberApprovals = appState.memberApprovals || [];

function approvalStatusBadge(status) {
  const st = String(status || 'pending').toLowerCase();
  if (st === 'approved') return '<span class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">APPROVED</span>';
  if (st === 'rejected') return '<span class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-red-50 text-red-700 border border-red-200">REJECTED</span>';
  return '<span class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200">PENDING</span>';
}

function updateApprovalsFilterButtons() {
  document.querySelectorAll('#approvals-status-tabs .approvals-filter-btn').forEach(btn => {
    const active = btn.getAttribute('data-approval-status') === memberApprovalsFilter;
    btn.classList.toggle('bg-amber-600', active);
    btn.classList.toggle('text-white', active);
    btn.classList.toggle('border-amber-600', active);
    btn.classList.toggle('bg-white', !active);
    btn.classList.toggle('text-slate-700', !active);
    btn.classList.toggle('border-slate-200', !active);
  });
}

function updateApprovalsCounts(counts = {}) {
  const set = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = String(Number(v) || 0); };
  set('approvals-count-pending', counts.pending || 0);
  set('approvals-count-approved', counts.approved || 0);
  set('approvals-count-rejected', counts.rejected || 0);
  const badge = document.getElementById('nav-admin-approvals-badge');
  if (badge) {
    const pendingCount = Number(counts.pending) || 0;
    badge.textContent = pendingCount > 99 ? '99+' : String(pendingCount);
    badge.classList.toggle('hidden', pendingCount <= 0);
  }
}

window.setMemberApprovalsFilter = function (status) {
  const valid = ['pending', 'approved', 'rejected', 'all'];
  memberApprovalsFilter = valid.includes(status) ? status : 'pending';
  loadMemberApprovalsSection();
};

async function loadMemberApprovalsSection(status) {
  if (typeof status === 'string' && ['pending', 'approved', 'rejected', 'all'].includes(status)) {
    memberApprovalsFilter = status;
  }
  updateApprovalsFilterButtons();
  const list = document.getElementById('admin-approvals-list');
  if (list) list.innerHTML = '<div class="py-8 text-center text-xs text-slate-400">Loading member approvals...</div>';
  try {
    const res = await apiFetch(`/api/member-approvals?status=${encodeURIComponent(memberApprovalsFilter)}`);
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) {
      const msg = data.error || data.message || 'Could not load member approvals.';
      if (list) list.innerHTML = `<div class="rounded-xl border border-red-200 bg-red-50 text-red-700 text-xs px-3 py-2.5">${escHtml(msg)}</div>`;
      return;
    }
    const members = data.members || [];
    appState.memberApprovals = members;
    updateApprovalsCounts(data.counts || {});
    if (!list) return;
    if (members.length === 0) {
      list.innerHTML = `<div class="py-10 text-center text-xs text-slate-400">No ${escHtml(memberApprovalsFilter === 'all' ? '' : memberApprovalsFilter)} member accounts found.</div>`;
      return;
    }
    list.innerHTML = members.map(m => {
      const st = String(m.approvalStatus || 'pending').toLowerCase();
      const name = escHtml(m.name || m.username || 'Member');
      const uname = escHtml(m.username || '');
      const email = escHtml(m.email || '—');
      const phone = escHtml(m.phone || '—');
      const roleLabel = escHtml(m.roleLabel || 'Member');
      const branches = Array.isArray(m.branchIds) && m.branchIds.length ? m.branchIds.filter(Boolean).join(', ') : oxyfitBranchOrDefault(m.branchId);
      const created = m.createdAt ? String(m.createdAt).replace('T', ' ').slice(0, 16) : '—';
      let statusMeta = '';
      if (st === 'approved' && (m.approvedByName || m.approvedAt)) {
        statusMeta = `<div class="text-[11px] text-emerald-700">Approved by <strong>${escHtml(m.approvedByName || 'Manager')}</strong>${m.approvedAt ? ' on ' + escHtml(String(m.approvedAt).replace('T', ' ').slice(0, 16)) : ''}</div>`;
      } else if (st === 'rejected') {
        statusMeta = `<div class="text-[11px] text-red-700">Rejected${m.rejectedAt ? ' on ' + escHtml(String(m.rejectedAt).replace('T', ' ').slice(0, 16)) : ''}${m.rejectionReason ? ' — ' + escHtml(m.rejectionReason) : ''}</div>`;
      }
      const actions = [];
      if (st !== 'approved') actions.push(`<button type="button" onclick="approveMemberAccount('${escHtmlJs(m.id)}')" class="px-2.5 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white text-[11px] font-semibold rounded-xl inline-flex items-center gap-1"><span class="material-symbols-outlined text-sm">check_circle</span>Approve</button>`);
      if (st !== 'rejected') actions.push(`<button type="button" onclick="rejectMemberAccount('${escHtmlJs(m.id)}')" class="px-2.5 py-1.5 bg-red-600 hover:bg-red-700 text-white text-[11px] font-semibold rounded-xl inline-flex items-center gap-1"><span class="material-symbols-outlined text-sm">cancel</span>Reject</button>`);
      actions.push(`<button type="button" onclick="viewMemberApprovalHistory('${escHtmlJs(m.id)}')" class="px-2.5 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 text-[11px] font-semibold rounded-xl border border-slate-200 inline-flex items-center gap-1"><span class="material-symbols-outlined text-sm">history</span>History</button>`);
      return `
        <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-3.5 flex flex-col sm:flex-row sm:items-start justify-between gap-3" data-member-id="${escHtml(m.id)}">
          <div class="flex items-start gap-3 min-w-0">
            <img src="${escHtml(m.avatar || DEFAULT_AVATAR)}" onerror="this.src='${escHtmlJs(DEFAULT_AVATAR)}'" class="w-10 h-10 rounded-full object-cover border border-slate-200 shrink-0" alt="">
            <div class="min-w-0 space-y-0.5">
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-semibold text-sm text-slate-900 truncate">${name}</span>
                <span class="text-[10px] font-mono text-slate-500">@${uname}</span>
                <span class="text-[10px] px-1.5 py-0.5 rounded-full bg-slate-100 border border-slate-200 text-slate-600">${roleLabel}</span>
                ${approvalStatusBadge(st)}
              </div>
              <div class="text-[11px] text-slate-600 flex flex-wrap gap-x-3 gap-y-0.5">
                <span class="inline-flex items-center gap-1"><span class="material-symbols-outlined text-xs">mail</span>${email}</span>
                <span class="inline-flex items-center gap-1"><span class="material-symbols-outlined text-xs">call</span>${phone}</span>
                <span class="inline-flex items-center gap-1"><span class="material-symbols-outlined text-xs">store</span>${escHtml(branches)}</span>
                <span class="inline-flex items-center gap-1"><span class="material-symbols-outlined text-xs">schedule</span>Registered ${escHtml(created)}</span>
              </div>
              ${statusMeta}
            </div>
          </div>
          <div class="flex flex-wrap items-center gap-1.5 shrink-0">${actions.join('')}</div>
        </div>
      `;
    }).join('');
  } catch (e) {
    if (list) list.innerHTML = '<div class="rounded-xl border border-red-200 bg-red-50 text-red-700 text-xs px-3 py-2.5">Network error while loading member approvals.</div>';
  }
}
window.loadMemberApprovalsSection = loadMemberApprovalsSection;

window.approveMemberAccount = async function (userId) {
  const m = (appState.memberApprovals || []).find(x => String(x.id) === String(userId));
  const label = m ? `${m.name || m.username} (@${m.username})` : 'this member';
  const ok = await showCustomConfirm({
    title: 'Approve Member',
    message: `Approve ${label} and grant access to restricted portal features?`,
    confirmText: 'Approve',
    type: 'info'
  });
  if (!ok) return;
  try {
    const res = await apiFetch('/api/member-approvals/approve', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ userId })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      showToast(data.message || 'Member approved successfully.');
      loadMemberApprovalsSection();
    } else {
      showLightbox({ title: 'Approval Failed', message: data.error || data.message || 'Could not approve member.', type: 'error' });
    }
  } catch (e) {
    showLightbox({ title: 'Approval Failed', message: 'Network error — member was not approved.', type: 'error' });
  }
};

window.rejectMemberAccount = async function (userId) {
  const m = (appState.memberApprovals || []).find(x => String(x.id) === String(userId));
  const label = m ? `${m.name || m.username} (@${m.username})` : 'this member';
  const result = await showCustomPrompt({
    title: 'Reject Member Registration',
    message: `Reject ${label}? A reason is required and will be shown in the approval history.`,
    confirmText: 'Reject',
    fields: [{ name: 'reason', label: 'Rejection Reason', type: 'textarea', required: true, placeholder: 'Explain why this registration is being rejected...' }]
  });
  if (!result || !result.reason) return;
  try {
    const res = await apiFetch('/api/member-approvals/reject', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ userId, reason: result.reason })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      showToast(data.message || 'Member registration rejected.');
      loadMemberApprovalsSection();
    } else {
      showLightbox({ title: 'Rejection Failed', message: data.error || data.message || 'Could not reject member.', type: 'error' });
    }
  } catch (e) {
    showLightbox({ title: 'Rejection Failed', message: 'Network error — member was not rejected.', type: 'error' });
  }
};

window.viewMemberApprovalHistory = async function (userId) {
  const m = (appState.memberApprovals || []).find(x => String(x.id) === String(userId));
  const label = m ? `${m.name || m.username} (@${m.username})` : 'Member';
  try {
    const res = await apiFetch(`/api/member-approvals/history?userId=${encodeURIComponent(userId)}`);
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) {
      showLightbox({ title: 'Approval History', message: data.error || data.message || 'Could not load approval history.', type: 'error' });
      return;
    }
    const events = data.events || [];
    const lines = events.length === 0
      ? 'No approval history recorded yet.'
      : events.map(ev => {
          const when = ev.createdAt ? String(ev.createdAt).replace('T', ' ').slice(0, 16) : '';
          const actor = ev.actorName ? `${ev.actorName}${ev.actorRole ? ' (' + ev.actorRole + ')' : ''}` : 'System';
          const note = ev.note ? ` — ${ev.note}` : '';
          return `[${when}] ${ev.actionLabel || ev.action} by ${actor} (${ev.fromStatus || '—'} → ${ev.toStatus || '—'})${note}`;
        }).join('\n');
    showLightbox({ title: `Approval History — ${label}`, message: lines, type: 'info' });
  } catch (e) {
    showLightbox({ title: 'Approval History', message: 'Network error while loading approval history.', type: 'error' });
  }
};


window.sendUserResetLink = async function (userId) {
  const isRoot = isSuperAdminRole(appState.userRole);
  if (!isRoot) {
    showLightbox({ title: 'Restricted', message: 'You do not have permission to send password reset links.', type: 'warning' });
    return;
  }
  const u = (appState.users || []).find(x => String(x.id) === String(userId));
  if (!u) return;
  if (isProtectedPrivilegedAccountJs(u.username, u.role)) {
    showLightbox({ title: 'Exempt Account', message: 'Administrator accounts are exempt from password reset links.', type: 'info' });
    return;
  }
  const ok = await showCustomConfirm({
    title: 'Send Password Reset Link',
    message: `Generate a secure password reset link and email it to ${u.name} (@${u.username})${u.email ? ' at ' + u.email : ''}?`,
    confirmText: 'Send Reset Link',
    type: 'info'
  });
  if (!ok) return;
  try {
    const res = await apiFetch('/api/staff/send-reset-link', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ userId: u.id })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      showLightbox({ title: 'Reset Link Sent', message: `${data.message || 'Password reset link sent.'}${data.expiresAt ? '\nValid until: ' + String(data.expiresAt).replace('T', ' ').slice(0, 16) : ''}`, type: 'success' });
    } else {
      showLightbox({ title: 'Reset Link Failed', message: data.error || data.message || 'Could not send password reset link.', type: 'error' });
    }
  } catch (err) {
    showLightbox({ title: 'Reset Link Failed', message: 'Network error — reset link was not sent.', type: 'error' });
  }
};

window.resetUserPasswordPrompt = async function (userId) {
  const isRoot = isSuperAdminRole(appState.userRole);
  const isAdm = isTenantAdminRole(appState.userRole);
  if (!isRoot && !isAdm) return;
  const u = (appState.users || []).find(x => String(x.id) === String(userId));
  if (!u) return;
  const unLow = String(u.username || '').toLowerCase();
  const isReserved = Boolean(u.isSystemReserved) || ['root', 'admin'].includes(unLow);
  const fields = [];
  if (!isReserved) {
    fields.push({ name: 'newUsername', label: 'Login Username', type: 'text', value: u.username, required: true });
  }
  fields.push({ name: 'newPassword', label: 'New Password (min 6 chars, optional if only changing username)', type: 'password', required: isReserved });

  const resPrompt = await showCustomPrompt({
    title: isRoot ? 'Reset Login / Password' : 'Reset Login / Password',
    message: `Update login credentials for ${u.name} (@${u.username}):`,
    confirmText: 'Update Credentials',
    fields
  });
  if (!resPrompt) return;
  const payload = { userId: u.id };
  if (resPrompt.newPassword && resPrompt.newPassword.trim() !== '') payload.newPassword = resPrompt.newPassword;
  if (!isReserved && resPrompt.newUsername && resPrompt.newUsername.trim() !== '' && resPrompt.newUsername.trim() !== u.username) {
    payload.newUsername = resPrompt.newUsername.trim();
  }
  if (!payload.newPassword && !payload.newUsername) {
    showToast('No changes submitted.');
    return;
  }
  const res = await apiFetch('/api/staff/reset-password', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload)
  });
  const data = await res.json();
  if (res.ok && data.success) {
    if (data.username) u.username = data.username;
    renderAdminUsersTable();
    renderManagerUsers();
    showToast(data.message);
  } else {
    showLightbox({ title: 'Reset Failed', message: data.error || 'Could not reset credentials.', type: 'error' });
  }
};

function isValidEmailAddress(email) {
  const v = String(email || '').trim();
  if (!v) return true;
  return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v);
}

window.autoFillUsernameFromName = function (nameInput, targetId) {
  const target = document.getElementById(targetId);
  if (!target || target.dataset.manual === 'true') return;
  const slug = String(nameInput?.value || '')
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9]+/g, '.')
    .replace(/^\.+|\.+$/g, '')
    .slice(0, 24);
  target.value = slug;
};

window.openCreateUserModal = function () {
  const form = document.getElementById('admin-create-user-form');
  if (form) form.reset();
  const uname = document.getElementById('usr-username');
  if (uname) uname.dataset.manual = '';
  const isRoot = isSuperAdminRole(appState.userRole);
  document.getElementById('usr-institution-wrapper')?.classList.toggle('hidden', !isRoot);
  const roleSel = document.getElementById('usr-role');
  if (roleSel) {
    const canonicalOptions = isRoot
      ? OXYFIT_ASSIGNABLE_ROLES
      : OXYFIT_ASSIGNABLE_ROLES.filter(r => r !== 'admin');
    roleSel.innerHTML = canonicalOptions.map(r => `<option value="${r}">${escHtml(OXYFIT_ROLE_LABELS[r] || r.toUpperCase())}</option>`).join('');
    if (!canonicalOptions.includes(roleSel.value)) {
      roleSel.value = 'receptionist';
    }
    if (window.updateCreateUserRoleHints) window.updateCreateUserRoleHints();
  }
  const bSel = document.getElementById('usr-branch');
  if (bSel && Array.isArray(appState.branches) && appState.branches.length > 0) {
    bSel.innerHTML = appState.branches.map(b => `<option value="${escHtml(b.code || b.id)}">${escHtml(b.name)}</option>`).join('');
  }
  pushModalStack('create-user-modal');
};

window.toggleUserDisabled = async function (userId) {
  const u = appState.users.find(x => String(x.id) === String(userId));
  if (!u) return;
  if (u.status === 'retired') {
    return window.reactivateUserAccount(userId);
  }
  const isRoot = isSuperAdminRole(appState.userRole);
  if (!isRoot && isProtectedPrivilegedAccountJs(u.username, u.role)) {
    showLightbox({ title: 'Locked Role', message: 'Administrator accounts are locked and cannot be changed here.', type: 'warning' });
    return;
  }
  const nextStatus = u.status === 'disabled' ? 'active' : 'disabled';
  const ok = await showCustomConfirm({
    title: nextStatus === 'disabled' ? 'Disable User Account' : 'Enable User Account',
    message: `Are you sure you want to ${nextStatus === 'disabled' ? 'disable' : 'enable'} @${u.username}?`,
    confirmText: nextStatus === 'disabled' ? 'Disable' : 'Enable',
    type: nextStatus === 'disabled' ? 'warning' : 'info'
  });
  if (!ok) return;
  if (u._statusBusy) return;
  u._statusBusy = true;
  try {
    const res = await apiFetch('/api/staff/status', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ staffId: u.id, status: nextStatus }) });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success !== false) { await loadDatabase(); renderManagerUsers(); renderAdminUsersTable(); showToast(`User ${u.username} ${nextStatus}.`); }
    else showLightbox({ title: 'Action Blocked', message: data.error || 'Unable to update user status.', type: 'error' });
  } catch (err) {
    showLightbox({ title: 'Action Blocked', message: 'Network error — user status was not changed.', type: 'error' });
  } finally {
    u._statusBusy = false;
  }
};

window.reactivateUserAccount = async function (userId) {
  const u = appState.users.find(x => String(x.id) === String(userId));
  if (!u) return;
  const ok = await showCustomConfirm({
    title: 'Reactivate Rejoined Member',
    message: `Reactivate retired profile ${u.name} (@${u.username}) so they can rejoin active service?`,
    confirmText: 'Reactivate Account',
    type: 'info'
  });
  if (!ok) return;
  if (u._statusBusy) return;
  u._statusBusy = true;
  try {
    const res = await apiFetch('/api/staff/status', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ staffId: u.id, status: 'active' }) });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success !== false) { await loadDatabase(); renderManagerUsers(); renderAdminUsersTable(); showToast(`Reactivated ${u.username}.`); }
    else showLightbox({ title: 'Action Blocked', message: data.error || 'Unable to reactivate account.', type: 'error' });
  } catch (err) {
    showLightbox({ title: 'Action Blocked', message: 'Network error — account was not reactivated.', type: 'error' });
  } finally {
    u._statusBusy = false;
  }
};

window.retireUserAccount = async function (userId) {
  const u = appState.users.find(x => String(x.id) === String(userId));
  if (!u) return;
  const ok = await showCustomConfirm({
    title: 'Retire Profile',
    message: `Mark ${u.name} (@${u.username}) as RETIRED? They can be reactivated later if they rejoin.`,
    confirmText: 'Mark Retired',
    type: 'warning'
  });
  if (!ok) return;
  if (u._statusBusy) return;
  u._statusBusy = true;
  try {
    const res = await apiFetch('/api/staff/status', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ staffId: u.id, status: 'retired' }) });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success !== false) { await loadDatabase(); renderManagerUsers(); renderAdminUsersTable(); showToast(`Marked ${u.username} as retired.`); }
    else showLightbox({ title: 'Action Blocked', message: data.error || 'Unable to retire user.', type: 'error' });
  } catch (err) {
    showLightbox({ title: 'Action Blocked', message: 'Network error — account was not retired.', type: 'error' });
  } finally {
    u._statusBusy = false;
  }
};

window.deleteUserAccount = async function (userId) {
  const u = appState.users.find(x => String(x.id) === String(userId));
  if (!u) return;
  const isRoot = isSuperAdminRole(appState.userRole);
  if (!isRoot) {
    showLightbox({ title: 'Not Permitted', message: 'Permanent profile deletion is not available for your account. Use Disable or Retire instead.', type: 'warning' });
    return;
  }
  const ok = await showCustomConfirm({
    title: 'Permanently Delete Profile',
    message: `Permanently delete ${u.name} (@${u.username}) from the database? This cannot be undone.`,
    confirmText: 'Delete Permanently',
    type: 'warning'
  });
  if (!ok) return;
  if (u._statusBusy) return;
  u._statusBusy = true;
  try {
    const res = await apiFetch('/api/staff/delete', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ staffId: u.id }) });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success !== false) { await loadDatabase(); renderManagerUsers(); renderAdminUsersTable(); showToast(`Deleted ${u.username}.`); }
    else showLightbox({ title: 'Delete Blocked', message: data.error || 'Unable to delete user.', type: 'error' });
  } catch (err) {
    showLightbox({ title: 'Delete Blocked', message: 'Network error — user was not deleted.', type: 'error' });
  } finally {
    u._statusBusy = false;
  }
};

window.changeUserRolePrompt = async function (userId) {
  const u = appState.users.find(x => String(x.id) === String(userId));
  if (!u) return;
  const isRoot = isSuperAdminRole(appState.userRole);
  if (!isRoot && !isTenantAdminRole(appState.userRole)) {
    showLightbox({ title: 'Restricted', message: 'Only an Administrator can change staff roles.', type: 'warning' });
    return;
  }
  if (!isRoot && isProtectedPrivilegedAccountJs(u.username, u.role)) {
    showLightbox({ title: 'Locked Role', message: 'Administrator accounts are locked and cannot be changed here.', type: 'warning' });
    return;
  }
  if (isProtectedPrivilegedAccountJs(u.username, u.role)) {
    showLightbox({ title: 'Reserved Account', message: 'This reserved system account role is locked and cannot be changed.', type: 'warning' });
    return;
  }
  const roleOptions = isRoot
    ? OXYFIT_ASSIGNABLE_ROLES
    : OXYFIT_ASSIGNABLE_ROLES.filter(r => r !== 'admin');
  const currentRole = normalizeRoleKey(u.role);
  const resPrompt = await showCustomPrompt({
    title: 'Change Staff Role',
    message: `Update role for ${u.name} (@${u.username}):`,
    confirmText: 'Save Role',
    fields: [
      { name: 'role', label: 'Assigned Role', type: 'select', options: roleOptions, value: roleOptions.includes(currentRole) ? currentRole : roleOptions[0] }
    ]
  });
  if (!resPrompt || !resPrompt.role) return;
  const res = await apiFetch('/api/staff', {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ staffId: u.id, role: normalizeRoleKey(resPrompt.role) })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    await loadDatabase();
    renderManagerUsers();
    renderAdminUsersTable();
    renderRbacPolicyMatrix();
    showToast(`Role updated to ${roleDisplayLabel(resPrompt.role)}.`);
  } else {
    showLightbox({ title: 'Role Update Failed', message: data.error || 'Could not update role.', type: 'error' });
  }
};

window.openAddStaffModal = function () {
  const form = document.getElementById('add-staff-form');
  if (form) form.reset();
  const uname = document.getElementById('new-staff-username');
  if (uname) uname.dataset.manual = '';
  const isRoot = isSuperAdminRole(appState.userRole);
  const roleSel = document.getElementById('new-staff-role');
  if (roleSel) {
    const allowed = isRoot
      ? OXYFIT_ASSIGNABLE_ROLES
      : OXYFIT_ASSIGNABLE_ROLES.filter(r => r !== 'admin');
    roleSel.innerHTML = allowed.map(r => `<option value="${r}">${escHtml(OXYFIT_ROLE_LABELS[r] || r.toUpperCase())}</option>`).join('');
    if (!allowed.includes(roleSel.value)) roleSel.value = 'receptionist';
  }
  const bSel = document.getElementById('new-staff-branch');
  if (bSel && Array.isArray(appState.branches) && appState.branches.length > 0) {
    bSel.innerHTML = appState.branches.map(b => `<option value="${escHtml(b.code || b.id)}">${escHtml(b.name)}</option>`).join('');
  }
  if (window.updateCreateUserRoleHints) window.updateCreateUserRoleHints();
  pushModalStack('add-staff-modal');
};
window.closeAddStaffModal = function () { closeSpecificModal('add-staff-modal'); };

// ==========================================
// DYNAMIC DEPENDENT RBAC HINTS ON ROLE SELECTION
// ==========================================
const OXYFIT_ROLE_DESCRIPTIONS = {
  root: 'Full platform owner access across every tenant, branch, and system setting.',
  admin: 'Tenant administrator: full operations console for users, finance, RBAC, and configuration.',
  global_manager: 'Multi-branch operations manager: students, attendance, schedules, applications, exams, finance, expenses, support, and reports across all branches.',
  branch_manager: 'Single-branch manager: students, attendance, schedules, applications, exams, finance, expenses, and support for one branch.',
  receptionist: 'Front desk: students, attendance, schedules, ID cards, applications, exams, fee collection, and support tickets.',
  instructor: 'Training staff: student directory, attendance marking, schedules, and support tickets.',
  viewer: 'Read-only access: dashboard, students, attendance, schedules, ID cards, applications, exams, and reports.',
  member: 'Member portal: view membership and ID card, submit payments, and raise support tickets.'
};

const OXYFIT_MODULE_LABELS = {
  dashboard: 'Dashboard',
  branches: 'Branches',
  users: 'Staff Directory',
  rbac: 'RBAC Policy',
  students: 'Members (Students)',
  attendance: 'Attendance',
  schedules: 'Schedules',
  idcards: 'ID Cards',
  applications: 'Applications',
  exams: 'Exams & Assessments',
  financials: 'Financials',
  expenses: 'Expenses',
  ledger: 'Ledger',
  communications: 'Communications',
  workflows: 'Workflows',
  support: 'Support Tickets',
  reports: 'Reports',
  audit_logs: 'Audit Logs',
  settings: 'Settings',
  membership: 'Membership',
  payments: 'Payments'
};

function getFallbackRbacMatrix() {
  return {
    admin: {
      dashboard: ['view'], branches: ['view'], users: ['view', 'create', 'edit', 'manage'],
      rbac: ['view', 'manage', 'configure'], students: ['view', 'create', 'edit', 'export', 'manage'],
      attendance: ['view', 'create', 'edit', 'approve', 'export', 'manage'],
      schedules: ['view', 'create', 'edit', 'delete', 'manage'], idcards: ['view', 'create', 'export'],
      applications: ['view', 'create', 'edit', 'delete', 'approve', 'export', 'manage', 'configure'],
      exams: ['view', 'create', 'edit', 'delete', 'approve', 'export', 'manage', 'configure'],
      financials: ['view', 'create', 'edit', 'export', 'manage'],
      expenses: ['view', 'create', 'edit', 'delete', 'approve', 'export', 'manage'],
      ledger: ['view', 'export'], communications: ['view', 'create', 'edit', 'manage', 'configure'],
      workflows: ['view', 'create', 'edit', 'delete', 'manage', 'configure'], reports: ['view', 'export'],
      audit_logs: ['view', 'export'], support: ['view', 'create', 'edit', 'manage'], settings: ['view', 'configure']
    },
    global_manager: {
      dashboard: ['view'], branches: ['view'], users: ['view', 'create', 'edit'],
      students: ['view', 'create', 'edit', 'export', 'manage'],
      attendance: ['view', 'create', 'edit', 'approve', 'export', 'manage'],
      schedules: ['view', 'create', 'edit', 'delete', 'manage'], idcards: ['view', 'create', 'export'],
      applications: ['view', 'create', 'edit', 'approve', 'export', 'manage', 'configure'],
      exams: ['view', 'create', 'edit', 'approve', 'export', 'manage', 'configure'],
      financials: ['view', 'create', 'edit', 'export', 'manage'],
      expenses: ['view', 'create', 'edit', 'approve', 'export', 'manage'],
      ledger: ['view', 'export'], communications: ['view', 'create', 'manage'],
      workflows: ['view', 'create', 'manage'], support: ['view', 'create', 'edit', 'manage'],
      reports: ['view', 'export'], audit_logs: ['view']
    },
    branch_manager: {
      dashboard: ['view'], branches: ['view'], users: ['view', 'create', 'edit'],
      students: ['view', 'create', 'edit', 'export', 'manage'],
      attendance: ['view', 'create', 'edit', 'approve', 'export', 'manage'],
      schedules: ['view', 'create', 'edit', 'manage'], idcards: ['view', 'create', 'export'],
      applications: ['view', 'create', 'edit', 'approve', 'export'],
      exams: ['view', 'create', 'edit', 'approve', 'export'],
      financials: ['view', 'create', 'edit', 'export'], expenses: ['view', 'create', 'edit', 'export'],
      ledger: ['view', 'export'], communications: ['view', 'create'],
      support: ['view', 'create', 'edit', 'manage'], reports: ['view', 'export']
    },
    receptionist: {
      dashboard: ['view'], students: ['view', 'create', 'edit'], attendance: ['view', 'create'],
      schedules: ['view'], idcards: ['view'], applications: ['view', 'create'], exams: ['view'],
      financials: ['view', 'create'], support: ['view', 'create'], communications: ['view', 'create']
    },
    instructor: {
      dashboard: ['view'], students: ['view'], attendance: ['view', 'create'], schedules: ['view'],
      idcards: ['view'], applications: ['view'], exams: ['view'], support: ['view', 'create']
    },
    viewer: {
      dashboard: ['view'], students: ['view'], attendance: ['view'], schedules: ['view'],
      idcards: ['view'], applications: ['view'], exams: ['view'], reports: ['view'],
      support: ['view', 'create']
    },
    member: {
      membership: ['view'], idcards: ['view'], payments: ['create'], support: ['view', 'create']
    }
  };
}

function getRoleMatrixForKey(roleKey) {
  const key = normalizeRoleKey(roleKey);
  const sources = [appState.rbacEffective, appState.rbacGlobal, (() => {
    const raw = appState.config?.rbac_granular_matrix;
    if (!raw) return null;
    if (typeof raw === 'object') return raw;
    try { return JSON.parse(raw); } catch (e) { return null; }
  })(), getFallbackRbacMatrix()];
  for (const matrix of sources) {
    if (matrix && typeof matrix === 'object' && matrix[key] && typeof matrix[key] === 'object' && Object.keys(matrix[key]).length > 0) {
      return matrix[key];
    }
  }
  return {};
}

function summarizeRolePermissions(roleKey) {
  const key = normalizeRoleKey(roleKey);
  if (key === 'root') return { modules: ['All modules'], detail: 'Unrestricted platform access.' };
  const matrix = getRoleMatrixForKey(key);
  if (matrix && Array.isArray(matrix['*']) && matrix['*'].includes('*')) {
    return { modules: ['All modules'], detail: 'Full access to all modules.' };
  }
  const mods = Object.keys(matrix);
  const labels = mods.map(m => {
    const full = OXYFIT_MODULE_LABELS[m] || (m.charAt(0).toUpperCase() + m.slice(1));
    const acts = Array.isArray(matrix[m]) ? matrix[m] : [];
    if (acts.includes('*')) return full;
    return full;
  });
  return { modules: labels, detail: `${mods.length} module${mods.length === 1 ? '' : 's'} enabled` };
}

function renderRoleHintForSelect(selectId, hintId, roleKey) {
  const hint = document.getElementById(hintId);
  if (!hint) return;
  const key = normalizeRoleKey(roleKey);
  const desc = OXYFIT_ROLE_DESCRIPTIONS[key] || '';
  const sum = summarizeRolePermissions(key);
  const moduleChips = sum.modules.slice(0, 10).map(m => `<span class="inline-flex items-center px-1.5 py-0.5 rounded-md bg-white border border-slate-200 text-[10px] font-semibold text-slate-700 mr-1 mb-1">${escHtml(m)}</span>`).join('');
  const more = sum.modules.length > 10 ? `<span class="text-[10px] font-semibold text-slate-500">+${sum.modules.length - 10} more</span>` : '';
  hint.innerHTML = `
    <div class="font-bold text-slate-800 mb-0.5">${escHtml(OXYFIT_ROLE_LABELS[key] || key.toUpperCase())} — dependent permissions</div>
    <div class="mb-1.5">${escHtml(desc)}</div>
    <div class="flex flex-wrap items-center">${moduleChips}${more}</div>
    <div class="mt-1.5 text-[10px] text-slate-500">${escHtml(sum.detail)} · Permissions follow the Role Policy matrix and update dynamically.</div>
  `;
}

window.updateCreateUserRoleHints = function () {
  renderRoleHintForSelect('usr-role', 'usr-role-hint', document.getElementById('usr-role')?.value || 'receptionist');
  renderRoleHintForSelect('new-staff-role', 'new-staff-role-hint', document.getElementById('new-staff-role')?.value || 'receptionist');
};

/** Account actions for a staff/user record; shown at the bottom of the staff profile. */
function staffAccountActionItems(u) {
  const isRoot = isSuperAdminRole(appState.userRole);
  const isTenantAdm = isTenantAdminRole(appState.userRole);
  const canChangeRoleOrStatus = isRoot || isTenantAdm;
  const showPayslip = !isRoot && !isTenantAdm && canUserAccessModule('financials', 'create');
  const st = String(u.status || 'active').toLowerCase();
  const unLow = String(u.username || '').toLowerCase();
  const isProtected = isProtectedPrivilegedAccountJs(u.username, u.role);
  const isReserved = Boolean(u.isSystemReserved) || ['root', 'admin'].includes(unLow);
  const rowLocked = isProtected || (!isRoot && isReserved);
  const id = escHtmlJs(u.id);
  const items = [];
  if (!isMemberPortalRole(u.role) && !isSuperAdminRole(u.role) && !isTenantAdminRole(u.role) && canUserAccessModule('idcards', 'view')) items.push({ icon: 'badge', label: 'ID Card', onclick: `openIdCardQuickView('${id}','staff')` });
  if (rowLocked) return { items, locked: isProtected ? 'Reserved account — managed by the platform.' : 'Default administrator — protected from changes.' };
  if (showPayslip) items.push({ icon: 'receipt_long', label: 'Payslip', onclick: `openStaffInvoiceModal('${id}')` });
  if (isRoot) {
    items.push({ icon: 'mail', label: 'Send Reset Link', onclick: `sendUserResetLink('${id}')` });
    items.push({ icon: 'notifications', label: 'Notify', onclick: `openIndividualNotificationModal('user', '${id}')` });
  }
  if (canChangeRoleOrStatus) items.push({ icon: 'lock_reset', label: 'Reset Password', onclick: `resetUserPasswordPrompt('${id}')` });
  if (st !== 'retired' && canChangeRoleOrStatus) items.push({ icon: 'admin_panel_settings', label: 'Change Role', onclick: `changeUserRolePrompt('${id}')` });
  if (st !== 'retired' && (canChangeRoleOrStatus || canUserAccessModule('users', 'edit'))) items.push({ icon: st === 'disabled' ? 'check_circle' : 'block', label: st === 'disabled' ? 'Enable' : 'Disable', onclick: `toggleUserDisabled('${id}')` });
  if (st !== 'retired' && canChangeRoleOrStatus) items.push({ icon: 'person_off', label: 'Retire', onclick: `retireUserAccount('${id}')` });
  if (st === 'retired' && canChangeRoleOrStatus) items.push({ icon: 'restart_alt', label: 'Reactivate', onclick: `reactivateUserAccount('${id}')` });
  if (isRoot && !isReserved) items.push({ icon: 'delete', label: 'Delete', onclick: `deleteUserAccount('${id}')`, danger: true });
  return { items, locked: '' };
}

/** Renders profile action buttons; each closes the profile first unless keepOpen is set. */
function renderProfileActions(container, modalId, items, note = '') {
  if (!container) return;
  const btns = items.map(it => {
    const run = it.keepOpen ? it.onclick : `closeSpecificModal('${modalId}'); ${it.onclick}`;
    const cls = it.danger ? 'oxy-pa-btn oxy-pa-danger' : 'oxy-pa-btn';
    return `<button type="button" class="${cls}" onclick="${escHtml(run)}"><span class="material-symbols-outlined">${escHtml(it.icon)}</span><span>${escHtml(it.label)}</span></button>`;
  }).join('');
  container.innerHTML = `${note ? `<span class="oxy-pa-note"><span class="material-symbols-outlined">lock</span>${escHtml(note)}</span>` : ''}${btns}`;
  container.classList.toggle('hidden', !btns && !note);
}

window.openStaffProfileModal = function (staffId) {
  const staff = (appState.users || []).find(u => String(u.id) === String(staffId) || u.staffId === staffId);
  if (!staff) return;
  window.currentStaffProfileId = staff.id;
  document.getElementById('sp-header-photo').src = staff.avatar || DEFAULT_AVATAR;
  document.getElementById('sp-header-name').textContent = staff.name;
  const spRoleEl = document.getElementById('sp-header-role');
  if (spRoleEl) {
    const spRoleKey = normalizeRoleKey(staff.role) || 'viewer';
    const spBadgeRole = isSuperAdminRole(spRoleKey) ? 'root' : (isMemberPortalRole(spRoleKey) ? 'member' : spRoleKey);
    spRoleEl.textContent = roleDisplayLabel(staff.role);
    spRoleEl.className = `role-badge role-${spBadgeRole}`;
  }
  document.getElementById('sp-header-id').textContent = staff.staffId || staff.username;
  document.getElementById('sp-overview-designation').textContent = staff.designation || 'Staff';
  document.getElementById('sp-overview-department').textContent = staff.department || 'Operations';
  document.getElementById('sp-overview-branch').textContent = staff.branchId || oxyfitDefaultBranchId();
  document.getElementById('sp-overview-joining').textContent = staff.joiningDate || 'N/A';
  const joinedAt = staff.joiningDate || staff.createdAt || '';
  const tenureDays = joinedAt ? Math.max(0, Math.floor((Date.now() - new Date(joinedAt).getTime()) / 86400000)) : null;
  const tenureText = tenureDays === null || Number.isNaN(tenureDays) ? '—'
    : tenureDays >= 365 ? `${Math.floor(tenureDays / 365)} yr ${Math.floor((tenureDays % 365) / 30)} mo`
    : tenureDays >= 30 ? `${Math.floor(tenureDays / 30)} mo ${tenureDays % 30} days` : `${tenureDays} days`;
  const setSp = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
  setSp('sp-header-tenure', tenureText);
  setSp('sp-overview-tenure-full', tenureText);
  const spSt = String(staff.status || 'active').toLowerCase();
  const spStEl = document.getElementById('sp-header-status');
  if (spStEl) { spStEl.textContent = spSt.toUpperCase(); spStEl.className = `status-badge ${spSt === 'active' ? 'status-active' : 'status-inactive'} text-[9px]`; }
  document.getElementById('sp-overview-username').textContent = staff.username;
  document.getElementById('sp-overview-email').textContent = staff.email || '';
  document.getElementById('sp-overview-phone').textContent = staff.phone || '';
  document.getElementById('sp-overview-salary').textContent = `${formatMoney(Number(staff.monthlySalary || 0))}`;

  const hist = (appState.staffSalaries || []).filter(s => s.staffId === staff.staffId);
  document.getElementById('sp-salary-table-body').innerHTML = hist.length === 0 ? `<tr><td colspan="6" class="py-4 text-center text-slate-400">No salary disbursements.</td></tr>` :
    hist.map(s => `<tr><td class="py-2 px-4 font-mono font-bold">${escHtml(s.invoiceId || s.id)}</td><td class="py-2 px-4">${escHtml(s.month)}</td><td class="py-2 px-4 font-mono font-bold text-emerald-700">${formatMoney(Number(s.paidAmount || 0))}</td><td class="py-2 px-4">${escHtml(s.paymentMethod)}</td><td class="py-2 px-4 font-mono">${escHtml(s.paymentDate)}</td><td class="py-2 px-4 text-right"><span class="status-badge status-paid">PAID</span></td></tr>`).join('');

  const activateSpTab = (target) => {
    document.querySelectorAll('#staff-profile-modal .sp-tab-btn').forEach(b => {
      b.className = b.getAttribute('data-sp-tab') === target ? 'sp-tab-btn px-4 py-3 border-b-2 border-blue-600 text-blue-600 font-bold' : 'sp-tab-btn px-4 py-3 border-b-2 border-transparent text-slate-600 font-bold';
    });
    document.querySelectorAll('#staff-profile-modal .sp-tab-content').forEach(c => c.classList.toggle('hidden', c.id !== `sp-tab-content-${target}`));
  };
  document.querySelectorAll('#staff-profile-modal .sp-tab-btn').forEach(btn => {
    btn.onclick = () => activateSpTab(btn.getAttribute('data-sp-tab'));
  });
  activateSpTab('overview');
  const acts = staffAccountActionItems(staff);
  renderProfileActions(document.getElementById('sp-actions-footer'), 'staff-profile-modal', acts.items, acts.locked);
  document.getElementById('close-sp-modal').onclick = () => closeSpecificModal('staff-profile-modal');
  pushModalStack('staff-profile-modal');
};
window.closeStaffProfileModal = () => closeSpecificModal('staff-profile-modal');

window.openStaffInvoiceModal = function (userId) {
  if (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) {
    showLightbox({ title: 'Feature Disabled', message: 'Payslips generation is disabled for Administrator accounts.', type: 'warning' });
    return;
  }
  const staff = (appState.users || []).find(u => String(u.id) === String(userId));
  if (!staff) return;
  document.getElementById('staff-invoice-user-id').value = staff.id;
  document.getElementById('staff-invoice-name').value = staff.name;
  document.getElementById('staff-invoice-id').value = staff.staffId || staff.id;
  document.getElementById('staff-invoice-month').value = new Date().toLocaleString('default', { month: 'long', year: 'numeric' });
  document.getElementById('staff-invoice-amount').value = staff.monthlySalary || 15000;
  pushModalStack('staff-invoice-modal');
};
window.closeStaffInvoiceModal = () => closeSpecificModal('staff-invoice-modal');

function setupStaffInvoiceFormHandler() {
  document.getElementById('staff-invoice-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const staffId = document.getElementById('staff-invoice-id').value;
    const month = document.getElementById('staff-invoice-month').value.trim();
    const amount = parseFloat(document.getElementById('staff-invoice-amount').value || '0');
    const res = await apiFetch('/api/staff/invoice', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ staffId, month, amount })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      closeStaffInvoiceModal();
      await loadDatabase();
      renderAllViews();
      showToast(data.message);
    } else {
      showLightbox({ title: 'Payroll Error', message: data.error || 'Failed to generate salary invoice.', type: 'error' });
    }
  });
}

// Dedicated RBAC Policy Page Logic (Full Meaningful Names + Single-Click Instant Persistence + 2s White Tooltip)
const RBAC_MODULES = ['dashboard', 'branches', 'users', 'rbac', 'students', 'members', 'attendance', 'schedules', 'batches', 'idcards', 'applications', 'enquiries', 'exams', 'financials', 'expenses', 'ledger', 'equipment', 'communications', 'workflows', 'support', 'reports', 'audit_logs', 'settings'];
const RBAC_SYSTEM_ROLES = ['admin', 'global_manager', 'branch_manager', 'receptionist', 'instructor', 'viewer', 'member'];
let RBAC_ROLES = RBAC_SYSTEM_ROLES.slice();
const RBAC_ACTIONS = [
  'view', 'create', 'edit', 'delete', 'approve', 'reject', 'verify',
  'export', 'import', 'print', 'download', 'configure', 'manage',
  'assign', 'transfer', 'publish', 'activate', 'deactivate', 'restore',
  'refund', 'reconcile', 'override'
];

const RBAC_ROLE_LABELS = {
  admin: 'Default Admin (Admin)',
  global_manager: 'Global Manager',
  branch_manager: 'Branch Manager',
  receptionist: 'Receptionist',
  instructor: 'Instructor',
  viewer: 'Viewer',
  member: 'Member Portal'
};

const RBAC_PERMISSION_GROUPS = [
  {
    group: 'Member & Candidate Management',
    icon: 'groups',
    items: [
      { mod: 'students', act: 'view', label: 'View Member Directory' },
      { mod: 'students', act: 'create', label: 'Create New Members' },
      { mod: 'students', act: 'edit', label: 'Edit Member Information' },
      { mod: 'students', act: 'delete', label: 'Delete Member Records' },
      { mod: 'students', act: 'approve', label: 'Approve Member Profiles' },
      { mod: 'students', act: 'reject', label: 'Reject Member Profiles' },
      { mod: 'students', act: 'manage', label: 'Manage Member Records' },
      { mod: 'students', act: 'export', label: 'Export Member Directory' },
      { mod: 'idcards', act: 'view', label: 'View ID Cards' },
      { mod: 'idcards', act: 'create', label: 'Generate ID Cards' }
    ]
  },
  {
    group: 'CRM — Enquiries & Follow-ups',
    icon: 'handshake',
    items: [
      { mod: 'enquiries', act: 'view', label: 'View Enquiries & Leads' },
      { mod: 'enquiries', act: 'create', label: 'Register New Enquiries' },
      { mod: 'enquiries', act: 'edit', label: 'Update Enquiries & Follow-ups' },
      { mod: 'enquiries', act: 'approve', label: 'Convert Enquiries to Admission' },
      { mod: 'enquiries', act: 'reject', label: 'Mark Enquiries as Lost' },
      { mod: 'enquiries', act: 'delete', label: 'Delete Enquiries' },
      { mod: 'enquiries', act: 'export', label: 'Export Enquiry Reports' },
      { mod: 'enquiries', act: 'manage', label: 'Manage CRM Pipeline' }
    ]
  },
  {
    group: 'Attendance & Training Schedule',
    icon: 'event_available',
    items: [
      { mod: 'attendance', act: 'view', label: 'View Attendance Records' },
      { mod: 'attendance', act: 'create', label: 'Mark Daily Attendance' },
      { mod: 'attendance', act: 'edit', label: 'Correct Attendance Entries' },
      { mod: 'attendance', act: 'approve', label: 'Approve Attendance Records' },
      { mod: 'attendance', act: 'manage', label: 'Manage Staff Attendance' },
      { mod: 'attendance', act: 'export', label: 'Export Attendance Reports' },
      { mod: 'schedules', act: 'view', label: 'View Training Schedule' },
      { mod: 'schedules', act: 'edit', label: 'Edit Training Schedule & Timings' },
      { mod: 'schedules', act: 'manage', label: 'Manage Training Calendar Slots' },
      { mod: 'batches', act: 'view', label: 'View Batches / Classes' },
      { mod: 'batches', act: 'manage', label: 'Manage Batches & Coach Allocation' }
    ]
  },
  {
    group: 'Application Console & Examinations',
    icon: 'folder_copy',
    items: [
      { mod: 'applications', act: 'view', label: 'View Admission Applications' },
      { mod: 'applications', act: 'create', label: 'Create Custom Applications' },
      { mod: 'applications', act: 'approve', label: 'Approve Admission Applications' },
      { mod: 'applications', act: 'reject', label: 'Reject Admission Applications' },
      { mod: 'applications', act: 'manage', label: 'Manage Application Console' },
      { mod: 'applications', act: 'configure', label: 'Configure Dynamic Application Links' },
      { mod: 'exams', act: 'view', label: 'View Exam / Assessment Applications' },
      { mod: 'exams', act: 'approve', label: 'Approve Exam Promotions' },
      { mod: 'exams', act: 'reject', label: 'Reject Exam Applications' },
      { mod: 'exams', act: 'configure', label: 'Manage Exam Configuration' }
    ]
  },
  {
    group: 'Branches, Staff & RBAC Governance',
    icon: 'verified_user',
    items: [
      { mod: 'branches', act: 'view', label: 'View Branch Directory' },
      { mod: 'branches', act: 'create', label: 'Create New Branches' },
      { mod: 'branches', act: 'edit', label: 'Edit Branch Operations (not Name/ID)' },
      { mod: 'branches', act: 'delete', label: 'Delete Branches' },
      { mod: 'branches', act: 'manage', label: 'Manage Branches' },
      { mod: 'users', act: 'view', label: 'View Staff Directory' },
      { mod: 'users', act: 'create', label: 'Create Staff Members' },
      { mod: 'users', act: 'edit', label: 'Edit Staff Members' },
      { mod: 'users', act: 'delete', label: 'Delete Staff Members' },
      { mod: 'users', act: 'manage', label: 'Manage Staff Members' },
      { mod: 'rbac', act: 'view', label: 'View RBAC Policies' },
      { mod: 'rbac', act: 'manage', label: 'Manage User Permissions' },
      { mod: 'rbac', act: 'configure', label: 'Configure Role Policies' }
    ]
  },
  {
    group: 'Financial Management & Ledger',
    icon: 'account_balance_wallet',
    items: [
      { mod: 'financials', act: 'view', label: 'View Financial Records' },
      { mod: 'financials', act: 'view_income', label: 'View Total Income / Revenue KPIs' },
      { mod: 'financials', act: 'create', label: 'Record Fee Payments' },
      { mod: 'financials', act: 'edit', label: 'Edit Financial Records' },
      { mod: 'financials', act: 'manage', label: 'Manage Financial Records' },
      { mod: 'financials', act: 'verify', label: 'Verify Manual Payments' },
      { mod: 'financials', act: 'approve', label: 'Approve Fee Adjustments' },
      { mod: 'financials', act: 'refund', label: 'Process Refunds' },
      { mod: 'financials', act: 'reconcile', label: 'Reconcile Transactions' },
      { mod: 'financials', act: 'export', label: 'Export Financial Records' },
      { mod: 'financials', act: 'print', label: 'Print Receipts & Statements' },
      { mod: 'payments', act: 'view', label: 'View Payment Gateways & Orders' },
      { mod: 'payments', act: 'create', label: 'Initiate Member Payments' },
      { mod: 'payments', act: 'manage', label: 'Manage Payment Settings' },
      { mod: 'payments', act: 'configure', label: 'Configure Gateways & Bank Details' },
      { mod: 'membership', act: 'view', label: 'View Membership Portal Data' },
      { mod: 'membership', act: 'manage', label: 'Manage Membership Plans' },
      { mod: 'expenses', act: 'view', label: 'View Expenses & Vendors' },
      { mod: 'expenses', act: 'create', label: 'Submit Expense Requests' },
      { mod: 'expenses', act: 'edit', label: 'Edit Expense Entries' },
      { mod: 'expenses', act: 'approve', label: 'Approve Operational Expenses' },
      { mod: 'expenses', act: 'manage', label: 'Manage Expense Catalog' },
      { mod: 'ledger', act: 'view', label: 'View Financial Ledger' },
      { mod: 'ledger', act: 'export', label: 'Export Ledger' },
      { mod: 'reports', act: 'view', label: 'View Financial Reports' },
      { mod: 'reports', act: 'export', label: 'Export Financial Reports' },
      { mod: 'reports', act: 'download', label: 'Download Report Files' }
    ]
  },
  {
    group: 'Platform Settings & Assets',
    icon: 'tune',
    items: [
      { mod: 'dashboard', act: 'view', label: 'View Operations Dashboard' },
      { mod: 'settings', act: 'view', label: 'View Tenant Settings' },
      { mod: 'settings', act: 'configure', label: 'Configure Tenant Settings' },
      { mod: 'equipment', act: 'view', label: 'View Equipment Assets' },
      { mod: 'equipment', act: 'create', label: 'Add Equipment Assets' },
      { mod: 'equipment', act: 'edit', label: 'Edit Equipment Assets' },
      { mod: 'equipment', act: 'manage', label: 'Manage Equipment Inventory' },
      { mod: 'members', act: 'view', label: 'View Members Module' },
      { mod: 'members', act: 'manage', label: 'Manage Members Module' }
    ]
  },
  {
    group: 'Communications, Automation & Logs',
    icon: 'notifications_active',
    items: [
      { mod: 'communications', act: 'view', label: 'View Communication Logs' },
      { mod: 'communications', act: 'create', label: 'Send Individual Notifications' },
      { mod: 'communications', act: 'manage', label: 'Manage Communication Settings' },
      { mod: 'communications', act: 'configure', label: 'Manage WhatsApp Integration' },
      { mod: 'communications', act: 'export', label: 'Export Communication Logs' },
      { mod: 'settings', act: 'view', label: 'View Tenant Configuration' },
      { mod: 'settings', act: 'configure', label: 'Manage Email Configuration' },
      { mod: 'workflows', act: 'view', label: 'View Workflow Automations' },
      { mod: 'workflows', act: 'create', label: 'Create Workflow Automations' },
      { mod: 'workflows', act: 'manage', label: 'Run Workflow Automations' },
      { mod: 'workflows', act: 'configure', label: 'Configure Workflow Rules' },
      { mod: 'support', act: 'view', label: 'View Support Tickets' },
      { mod: 'support', act: 'create', label: 'Create Support Tickets' },
      { mod: 'support', act: 'edit', label: 'Respond & Update Tickets' },
      { mod: 'support', act: 'manage', label: 'Manage All Support Tickets' },
      { mod: 'support', act: 'delete', label: 'Delete Support Tickets' },
      { mod: 'audit_logs', act: 'view', label: 'View System Audit Logs' },
      { mod: 'audit_logs', act: 'export', label: 'Export System Audit Logs' },
      { mod: 'audit_logs', act: 'manage', label: 'Manage System Audit Logs' }
    ]
  }
];

function getDefaultRbacRoleForEditor() {
  const isRoot = isSuperAdminRole(appState.userRole);
  const editable = RBAC_ROLES.filter(r => isRoot || r !== 'admin');
  if (!appState._activeRbacRole) {
    appState._activeRbacRole = isRoot ? 'admin' : 'global_manager';
  }
  if (!editable.includes(appState._activeRbacRole)) {
    appState._activeRbacRole = editable[0] || 'viewer';
  }
  return appState._activeRbacRole;
}

function showRbacTooltip(targetEl, isEnabled) {
  document.querySelectorAll('.rbac-action-tooltip').forEach(el => el.remove());
  if (!targetEl) return;
  const rect = targetEl.getBoundingClientRect();
  const tip = document.createElement('div');
  tip.className = `rbac-action-tooltip ${isEnabled ? 'is-on' : 'is-off'}`;
  tip.textContent = isEnabled ? 'Enabled' : 'Disabled';
  const leftPos = Math.min(window.innerWidth - 60, Math.max(60, rect.left + rect.width / 2));
  const topPos = rect.top > 48 ? rect.top - 8 : rect.bottom + 34;
  tip.style.left = `${leftPos}px`;
  tip.style.top = `${topPos}px`;
  tip.style.transform = 'translate(-50%, -100%)';
  document.body.appendChild(tip);
  setTimeout(() => tip.remove(), 2000);
}

window.selectRbacRole = function (roleKey) {
  appState._activeRbacRole = roleKey;
  renderRbacPolicyMatrix();
};

function rbacRoleLabel(roleKey) {
  if (RBAC_ROLE_LABELS[roleKey] || OXYFIT_ROLE_LABELS[roleKey]) return roleDisplayLabel(roleKey);
  if (appState._rbacRoleLabels && appState._rbacRoleLabels[roleKey]) return appState._rbacRoleLabels[roleKey];
  return String(roleKey || '').replace(/^custom_/, '').replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
}

async function loadRbacPolicyPage() {
  const res = await apiFetch('/api/rbac-policy');
  const data = await res.json().catch(() => ({}));
  if (res.ok && data.success) {
    appState.rbacGlobal = data.globalMatrix || {};
    appState.rbacEffective = data.effectiveMatrix || {};
    appState._rbacUserOverrides = data.userOverrides || [];
    appState._customRoles = data.customRoles || [];
    appState._rbacRoleLabels = Object.assign({}, RBAC_ROLE_LABELS, data.roleLabels || {});
    const fromApi = Array.isArray(data.editableRoles) ? data.editableRoles.filter(Boolean) : [];
    const customKeys = (data.customRoles || []).map(r => r.roleKey).filter(Boolean);
    RBAC_ROLES = Array.from(new Set([
      ...RBAC_SYSTEM_ROLES,
      ...fromApi,
      ...customKeys
    ]));
  }
  renderRbacPolicyMatrix();
}

window.createCustomRbacRole = async function () {
  const label = document.getElementById('rbac-custom-label')?.value.trim() || '';
  const baseRole = document.getElementById('rbac-custom-base')?.value || 'viewer';
  if (label.length < 2) {
    showToast('Enter a custom role label (min 2 characters).');
    return;
  }
  const res = await apiFetch('/api/rbac-policy/custom-role', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      label,
      baseRole,
      institutionId: appState.activeInstitutionId || undefined
    })
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || data.success === false) {
    showLightbox({ title: 'Custom role failed', message: data.error || 'Could not create custom role.', type: 'error' });
    return;
  }
  if (data.effectiveMatrix) appState.rbacEffective = data.effectiveMatrix;
  if (data.customRole?.roleKey) {
    appState._activeRbacRole = data.customRole.roleKey;
    document.getElementById('rbac-custom-label').value = '';
  }
  showToast(data.message || 'Custom role created.');
  await loadRbacPolicyPage();
};

window.archiveCustomRbacRole = async function (roleKey) {
  roleKey = roleKey || appState._activeRbacRole || '';
  if (!String(roleKey).startsWith('custom_')) {
    showToast('Select a custom role first.');
    return;
  }
  const ok = await showCustomConfirm({
    title: 'Archive custom role',
    message: `Archive ${rbacRoleLabel(roleKey)}? Users must be reassigned first.`,
    confirmText: 'Archive',
    type: 'warning'
  });
  if (!ok) return;
  const res = await apiFetch('/api/rbac-policy/custom-role', {
    method: 'DELETE',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ roleKey, institutionId: appState.activeInstitutionId || undefined })
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || data.success === false) {
    showLightbox({ title: 'Archive failed', message: data.error || 'Could not archive role.', type: 'error' });
    return;
  }
  if (appState._activeRbacRole === roleKey) appState._activeRbacRole = 'viewer';
  showToast(data.message || 'Custom role archived.');
  await loadRbacPolicyPage();
};

function renderRbacPolicyMatrix() {
  const listEl = document.getElementById('rbac-full-permissions-list');
  if (!listEl) return;
  const isRoot = isSuperAdminRole(appState.userRole);
  const matrix = Object.keys(appState.rbacEffective || {}).length ? appState.rbacEffective : (appState.config.rbac_granular_matrix || {});
  const globalCeiling = appState.rbacGlobal || matrix;

  const badge = document.getElementById('rbac-scope-badge');
  if (badge) badge.textContent = isRoot ? 'Platform Policy' : `Tenant Policy (${appState.activeInstitutionId})`;

  const editableRoles = RBAC_ROLES.filter(r => isRoot || r !== 'admin');
  const activeRole = getDefaultRbacRoleForEditor();
  appState._activeRbacRole = activeRole;
  window.__oxyfitActiveRbacRole = activeRole;

  const roleSelect = document.getElementById('rbac-active-role-select');
  if (roleSelect) {
    roleSelect.innerHTML = editableRoles.map(r => `<option value="${escHtml(r)}" ${r === activeRole ? 'selected' : ''}>${escHtml(rbacRoleLabel(r))}</option>`).join('');
  }
  const copySelect = document.getElementById('rbac-copy-from-role');
  if (copySelect) {
    const prevCopy = copySelect.value;
    copySelect.innerHTML = `<option value="">Choose role…</option>` + editableRoles
      .filter(r => r !== activeRole)
      .map(r => `<option value="${escHtml(r)}" ${r === prevCopy ? 'selected' : ''}>${escHtml(rbacRoleLabel(r))}</option>`)
      .join('');
  }
  const archiveBtn = document.getElementById('rbac-archive-custom-btn');
  if (archiveBtn) {
    const isCustom = String(activeRole).startsWith('custom_') || (appState._customRoles || []).some(c => c.roleKey === activeRole);
    archiveBtn.classList.toggle('hidden', !isCustom);
  }
  const roleTabs = document.getElementById('rbac-role-selector-tabs');
  if (roleTabs) {
    roleTabs.innerHTML = editableRoles.map(r => `
      <button type="button" onclick="selectRbacRole('${escHtmlJs(r)}')" class="oxy-role-chip${r === activeRole ? ' is-active' : ''}" aria-pressed="${r === activeRole}">
        <span class="oxy-role-chip-dot role-${escHtml(r)}">${escHtml(rbacRoleLabel(r).charAt(0))}</span>
        <span>${escHtml(rbacRoleLabel(r))}</span>
      </button>`).join('');
  }
  const previewEl = document.getElementById('rbac-effective-preview');
  if (previewEl) {
    previewEl.textContent = `Effective grants for ${rbacRoleLabel(activeRole)}: ${countRbacRoleGrants(activeRole)} permissions (role matrix + inheritance ceiling).`;
  }

  const summaryEl = document.getElementById('rbac-summary-cards');
  if (summaryEl) {
    const totalGrants = countRbacRoleGrants(activeRole);
    summaryEl.innerHTML = `
      <div class="p-3.5 bg-slate-50 border border-slate-200 rounded-xl"><div class="text-[10px] font-semibold text-slate-500 uppercase">Selected Role</div><strong class="text-base text-slate-900">${escHtml(rbacRoleLabel(activeRole))}</strong></div>
      <div class="p-3.5 bg-emerald-50 border border-emerald-200 rounded-xl"><div class="text-[10px] font-semibold text-emerald-700 uppercase">Active Role Grants</div><strong id="rbac-active-grants-count" class="text-base text-emerald-900">${totalGrants} Permissions</strong></div>
    `;
  }

  const roleMatrix = matrix[activeRole] || {};
  const roleCeiling = globalCeiling[activeRole] || {};
  listEl.innerHTML = RBAC_PERMISSION_GROUPS.map(grp => `
    <div class="p-3.5 bg-white border border-slate-200 rounded-xl space-y-2.5">
      <div class="flex items-center gap-2 border-b border-slate-100 pb-2 text-xs font-bold text-slate-900">
        <span class="material-symbols-outlined text-base text-amber-600">${grp.icon}</span>
        <span>${escHtml(grp.group)}</span>
      </div>
      <div class="flex flex-wrap gap-1.5">
        ${grp.items.map(it => {
          const acts = Array.isArray(roleMatrix[it.mod]) ? roleMatrix[it.mod] : [];
          const enabled = acts.includes('*') || acts.includes(it.act);
          const ceilActs = Array.isArray(roleCeiling[it.mod]) ? roleCeiling[it.mod] : [];
          const allowedByRoot = isRoot || ceilActs.includes('*') || ceilActs.includes(it.act) || canUserAccessModule(it.mod, it.act);
          return `
            <button type="button" ${!allowedByRoot ? 'disabled' : ''}
              onclick="toggleRbacPermissionPill(this, 'role', '${escHtmlJs(activeRole)}', '${escHtmlJs(it.mod)}', '${escHtmlJs(it.act)}')"
              class="rbac-perm-pill ${enabled ? 'is-enabled' : ''}">
              <span class="material-symbols-outlined text-sm">${enabled ? 'check_circle' : 'radio_button_unchecked'}</span>
              <span>${escHtml(it.label)}</span>
            </button>
          `;
        }).join('')}
      </div>
    </div>
  `).join('');
}
window.renderRbacPolicyMatrix = renderRbacPolicyMatrix;

function countRbacRoleGrants(roleKey) {
  const matrix = Object.keys(appState.rbacEffective || {}).length ? appState.rbacEffective : (appState.config.rbac_granular_matrix || {});
  let total = 0;
  Object.values(matrix[roleKey] || {}).forEach(arr => { if (Array.isArray(arr)) total += arr.length; });
  return total;
}

function applyRbacGrantToMatrix(matrix, roleKey, mod, act, enabled) {
  if (!matrix || !roleKey) return;
  if (!matrix[roleKey] || typeof matrix[roleKey] !== 'object') matrix[roleKey] = {};
  const roleMap = matrix[roleKey];
  let acts = Array.isArray(roleMap[mod]) ? roleMap[mod].slice() : [];
  if (enabled) {
    if (!acts.includes(act) && !acts.includes('*')) acts.push(act);
  } else {
    acts = acts.filter(a => a !== act);
  }
  if (acts.length > 0) roleMap[mod] = acts;
  else delete roleMap[mod];
}

window.toggleRbacPermissionPill = async function (btnEl, scopeType, targetKey, mod, act) {
  if (!btnEl) return;
  if (btnEl._rbacBusy) return;
  const wasEnabled = btnEl.classList.contains('is-enabled');
  const nextEnabled = !wasEnabled;
  const iconEl = btnEl.querySelector('.material-symbols-outlined');
  const wasDisabled = btnEl.disabled;

  btnEl._rbacBusy = true;
  btnEl.classList.add('rbac-pill-busy');

  // Immediate optimistic visual update
  btnEl.classList.toggle('is-enabled', nextEnabled);
  if (iconEl) iconEl.textContent = nextEnabled ? 'check_circle' : 'radio_button_unchecked';
  showRbacTooltip(btnEl, nextEnabled);

  const payload = {
    scopeType,
    module: mod,
    action: act,
    enabled: nextEnabled
  };
  if (scopeType === 'role') {
    payload.role = targetKey;
    payload.scope = isSuperAdminRole(appState.userRole) ? 'global' : appState.activeInstitutionId;
  } else {
    payload.userId = targetKey;
  }

  const revert = () => {
    if (!btnEl.isConnected) return;
    btnEl.classList.toggle('is-enabled', wasEnabled);
    if (iconEl) iconEl.textContent = wasEnabled ? 'check_circle' : 'radio_button_unchecked';
    showRbacTooltip(btnEl, wasEnabled);
  };

  try {
    const res = await apiFetch('/api/rbac-policy/toggle', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      if (data.effectiveMatrix) appState.rbacEffective = data.effectiveMatrix;
      if (scopeType === 'user' && data.userPermissions) {
        const u = (appState.users || []).find(x => String(x.id) === String(targetKey));
        if (u) u.userPermissions = data.userPermissions;
      }
      // Update local matrices without rebuilding the whole matrix DOM (avoids flicker).
      if (scopeType === 'role') {
        if (!data.effectiveMatrix) applyRbacGrantToMatrix(appState.rbacEffective, targetKey, mod, act, nextEnabled);
        if (isSuperAdminRole(appState.userRole)) {
          if (!data.globalMatrix) applyRbacGrantToMatrix(appState.rbacGlobal, targetKey, mod, act, nextEnabled);
          if (!appState.config.rbac_granular_matrix) appState.config.rbac_granular_matrix = {};
          applyRbacGrantToMatrix(appState.config.rbac_granular_matrix, targetKey, mod, act, nextEnabled);
        }
        if (appState._activeRbacRole === targetKey) {
          const countEl = document.getElementById('rbac-active-grants-count');
          if (countEl) countEl.textContent = `${countRbacRoleGrants(targetKey)} Permissions`;
        }
      }
      // Keep button visual state exactly as the backend confirmed it.
      btnEl.classList.toggle('is-enabled', nextEnabled);
      if (iconEl) iconEl.textContent = nextEnabled ? 'check_circle' : 'radio_button_unchecked';
    } else {
      // Revert optimistic state on backend rejection
      revert();
      showLightbox({ title: 'Permission Update Failed', message: data.error || 'Unable to save permission change.', type: 'error' });
    }
  } catch (err) {
    revert();
    showToast('Network error updating RBAC permission.');
  } finally {
    btnEl._rbacBusy = false;
    btnEl.classList.remove('rbac-pill-busy');
    btnEl.disabled = wasDisabled;
  }
};

window.saveRbacPolicy = async function () {
  showToast('Role permissions are saved automatically on click.');
};

window.rbacSelectAllForActiveRole = async function (enable) {
  const role = appState._activeRbacRole || getDefaultRbacRoleForEditor();
  const isRoot = isSuperAdminRole(appState.userRole);
  const ceiling = appState.rbacGlobal || {};
  const roleCeiling = ceiling[role] || {};
  const items = RBAC_PERMISSION_GROUPS.flatMap(g => g.items);
  let changed = 0;
  for (const it of items) {
    const ceilActs = Array.isArray(roleCeiling[it.mod]) ? roleCeiling[it.mod] : [];
    const allowedByRoot = isRoot || ceilActs.includes('*') || ceilActs.includes(it.act) || canUserAccessModule(it.mod, it.act);
    if (!allowedByRoot) continue;
    const matrix = Object.keys(appState.rbacEffective || {}).length ? appState.rbacEffective : {};
    const acts = Array.isArray((matrix[role] || {})[it.mod]) ? (matrix[role] || {})[it.mod] : [];
    const currentlyOn = acts.includes('*') || acts.includes(it.act);
    if (currentlyOn === !!enable) continue;
    const res = await apiFetch('/api/rbac-policy/toggle', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        scopeType: 'role',
        role,
        module: it.mod,
        action: it.act,
        enabled: !!enable,
        scope: isRoot ? 'global' : appState.activeInstitutionId
      })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      if (data.effectiveMatrix) appState.rbacEffective = data.effectiveMatrix;
      else applyRbacGrantToMatrix(appState.rbacEffective, role, it.mod, it.act, !!enable);
      changed++;
    }
  }
  renderRbacPolicyMatrix();
  showToast(`${enable ? 'Enabled' : 'Disabled'} ${changed} permission${changed === 1 ? '' : 's'} for ${rbacRoleLabel(role)}.`);
};

window.rbacCopyPermissionsFromRole = async function () {
  const targetRole = appState._activeRbacRole || getDefaultRbacRoleForEditor();
  const sourceRole = document.getElementById('rbac-copy-from-role')?.value || '';
  if (!sourceRole || sourceRole === targetRole) {
    showToast('Choose a different source role to copy from.');
    return;
  }
  const ok = await showCustomConfirm({
    title: 'Copy role permissions',
    message: `Replace permissions for ${rbacRoleLabel(targetRole)} with those from ${rbacRoleLabel(sourceRole)}?`,
    confirmText: 'Copy permissions',
    type: 'warning'
  });
  if (!ok) return;
  const matrix = Object.keys(appState.rbacEffective || {}).length ? appState.rbacEffective : (appState.config.rbac_granular_matrix || {});
  const sourceMap = matrix[sourceRole] || {};
  const targetMap = matrix[targetRole] || {};
  const isRoot = isSuperAdminRole(appState.userRole);
  const allItems = RBAC_PERMISSION_GROUPS.flatMap(g => g.items);
  // Disable extras on target, then enable source grants.
  for (const it of allItems) {
    const srcActs = Array.isArray(sourceMap[it.mod]) ? sourceMap[it.mod] : [];
    const tgtActs = Array.isArray(targetMap[it.mod]) ? targetMap[it.mod] : [];
    const want = srcActs.includes('*') || srcActs.includes(it.act);
    const have = tgtActs.includes('*') || tgtActs.includes(it.act);
    if (want === have) continue;
    await apiFetch('/api/rbac-policy/toggle', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        scopeType: 'role',
        role: targetRole,
        module: it.mod,
        action: it.act,
        enabled: want,
        scope: isRoot ? 'global' : appState.activeInstitutionId
      })
    }).then(async (res) => {
      const data = await res.json().catch(() => ({}));
      if (res.ok && data.effectiveMatrix) appState.rbacEffective = data.effectiveMatrix;
    }).catch(() => {});
  }
  await loadRbacPolicyPage();
  showToast(`Copied permissions from ${rbacRoleLabel(sourceRole)}.`);
};

function renderAdminStudentsTable() {
  const tbody = document.getElementById('admin-students-table-body');
  if (!tbody) return;
  const students = appState.students || [];
  if (students.length === 0) { tbody.innerHTML = renderEmptyStateRow(5, 'groups', 'No Members', 'Register students to populate the root roster.'); return; }
  tbody.innerHTML = students.map(s => `
    <tr class="hover:bg-slate-50">
      <td class="py-2.5 px-4 font-mono font-bold text-red-600">${escHtml(s.studentId)}</td>
      <td class="py-2.5 px-4 font-bold">${escHtml(s.name)} <div class="text-[10px] text-slate-400">${escHtml(s.phone || '')}</div></td>
      <td class="py-2.5 px-4"><span class="belt-badge ${getBeltClass(s.belt)}">${escHtml(s.belt)}</span></td>
      <td class="py-2.5 px-4"><span class="status-badge ${s.accountStatus === 'inactive' ? 'status-inactive' : 'status-active'}">${escHtml(s.accountStatus || 'active')}</span></td>
      <td class="py-2.5 px-4 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
        ${oxyfitRowActionsHtml([
          { icon: 'person', label: 'Details', onclick: `openStudentDetailsModal('${escHtmlJs(s.id)}')` },
          { icon: 'edit', label: 'Edit', onclick: `openEditStudentModal('${escHtmlJs(s.id)}')` },
          ...(isSuperAdminRole(appState.userRole) ? [{ icon: 'delete', label: 'Delete', onclick: `deleteStudent('${escHtmlJs(s.id)}')`, danger: true }] : [])
        ])}
      </td>
    </tr>
  `).join('');
}

// ==========================================
// COMMUNICATIONS (SMTP, WHATSAPP, EMAIL LOGS)
// ==========================================
function loadSmtpConfigForm() {
  const smtp = appState.config.smtp || {};
  const setV = (id, v) => { const el = document.getElementById(id); if (el) el.value = v || ''; };
  setV('smtp-host', smtp.host || 'smtp.gmail.com');
  setV('smtp-port', smtp.port || '465');
  setV('smtp-encryption', smtp.encryption || 'ssl');
  setV('smtp-user', smtp.username);
  setV('smtp-pass', smtp.password);
  setV('smtp-from-name', smtp.fromName);
  setV('smtp-from-email', smtp.fromEmail);
}

window.applySmtpPreset = function (provider) {
  const map = {
    gmail: ['smtp.gmail.com', '465', 'ssl'],
    hostinger: ['smtp.hostinger.com', '465', 'ssl'],
    zoho: ['smtp.zoho.com', '465', 'ssl'],
    outlook: ['smtp.office365.com', '587', 'tls'],
    custom: ['mail.yourdomain.com', '465', 'ssl']
  };
  const [h, p, e] = map[provider] || map.custom;
  document.getElementById('smtp-host').value = h;
  document.getElementById('smtp-port').value = p;
  document.getElementById('smtp-encryption').value = e;
  document.getElementById('smtp-gmail-guide-box')?.classList.toggle('hidden', provider !== 'gmail');
  showToast(`Applied ${provider} SMTP preset.`);
};

async function refreshWhatsAppLiveStatus() {
  const provider = document.getElementById('wa-provider')?.value || '';
  if (provider !== 'whatsapp_web_qr' && provider !== 'whatsapp_web_experimental') return null;
  try {
    const res = await apiFetch('/api/whatsapp/qr/status');
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data) return null;
    if (data.status === 'connected') {
      const b = document.getElementById('wa-connection-badge');
      if (b) {
        b.textContent = 'CONNECTED';
        b.className = 'status-badge status-active';
      }
      const qrInfo = document.getElementById('wa-qr-connected-info');
      qrInfo?.classList.remove('hidden');
      const setT = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v || '—'; };
      setT('wa-qr-device-name', data.connectedDevice || 'Linked device');
      setT('wa-qr-account-name', data.connectedAccount || 'Linked account');
      setT('wa-qr-account-phone', data.connectedPhone || '—');
    }
    return data;
  } catch (e) {
    return null;
  }
}

function setupWhatsAppConfigHandler() {
  document.getElementById('whatsapp-config-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    oxyfitShowPreloader(true);
    try {
      const res = await apiFetch('/api/whatsapp/config', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          provider: document.getElementById('wa-provider').value,
          senderName: document.getElementById('wa-sender-name')?.value.trim() || '',
          senderPhone: document.getElementById('wa-sender-phone').value.trim(),
          phoneNumberId: document.getElementById('wa-phone-id').value.trim(),
          businessAccountId: document.getElementById('wa-waba-id').value.trim(),
          apiToken: document.getElementById('wa-api-token').value.trim(),
          messageSignature: document.getElementById('wa-signature')?.value.trim() || '',
          consentRequired: document.getElementById('wa-consent-required')?.checked ?? true,
          status: document.getElementById('wa-status').value
          // Do not send connectionStatus — server preserves linked session fields.
        })
      });
      const data = await res.json();
      if (res.ok && data.success) {
        showToast(data.message);
        await loadWhatsAppConfig();
        await refreshWhatsAppLiveStatus();
      } else {
        showToast(data.error || 'Error saving WhatsApp config.');
      }
    } finally {
      oxyfitShowPreloader(false);
    }
  });
}

window.onWhatsAppProviderChange = function (provider) {
  const isQr = provider === 'whatsapp_web_qr' || provider === 'whatsapp_web_experimental';
  const isMeta = provider === 'meta_cloud_api';
  document.getElementById('wa-qr-pairing-panel')?.classList.toggle('hidden', !isQr);
  document.getElementById('wa-field-sender-name')?.classList.toggle('hidden', isQr);
  document.getElementById('wa-field-sender-phone')?.classList.toggle('hidden', isQr);
  document.getElementById('wa-field-phone-id')?.classList.toggle('hidden', !isMeta);
  document.getElementById('wa-field-waba-id')?.classList.toggle('hidden', !isMeta);
  document.getElementById('wa-field-api-token')?.classList.toggle('hidden', isQr);
  document.getElementById('wa-field-signature')?.classList.toggle('hidden', isQr);
  document.getElementById('wa-field-consent')?.classList.toggle('hidden', isQr);
  document.getElementById('btn-wa-remove-meta')?.classList.toggle('hidden', isQr);
};

function renderWhatsAppProviderCards(selectedId) {
  const compEl = document.getElementById('wa-providers-comparison');
  const list = appState._waProviders || [];
  if (!compEl || !Array.isArray(list) || list.length === 0) return;
  compEl.innerHTML = list.map(p => {
    const isSelected = p.id === selectedId;
    const baseStyle = isSelected
      ? 'bg-white border-2 border-red-600 ring-2 ring-red-500/20 shadow-sm'
      : (p.recommended ? 'bg-emerald-50/70 border border-emerald-200 hover:border-emerald-400' : 'bg-amber-50/70 border border-amber-200 hover:border-amber-400');
    return `
      <button type="button" onclick="selectWhatsAppProvider('${escHtmlJs(p.id)}')"
        class="text-left p-4 rounded-xl transition cursor-pointer space-y-2 flex flex-col justify-between ${baseStyle}">
        <div class="space-y-1.5 w-full">
          <div class="flex items-start justify-between gap-2">
            <strong class="text-slate-900 text-xs">${escHtml(p.name)}</strong>
            <div class="flex items-center gap-1 shrink-0">
              ${isSelected ? `<span class="text-[10px] font-semibold uppercase px-2 py-0.5 rounded-full bg-red-600 text-white">Selected</span>` : ''}
              <span class="text-[10px] font-semibold uppercase px-2 py-0.5 rounded-full ${p.recommended ? 'bg-emerald-600 text-white' : 'bg-amber-600 text-white'}">${p.recommended ? 'Production' : 'Experimental'}</span>
            </div>
          </div>
          <div class="text-[11px] font-medium text-slate-700">${escHtml(p.tier)}</div>
          <p class="text-[11px] text-slate-600">${escHtml(p.costSummary)}</p>
        </div>
        <div class="text-[11px] text-slate-500 pt-1 border-t border-slate-200/60 w-full">${(p.limitations || []).map(l => `• ${escHtml(l)}`).join('<br/>')}</div>
      </button>
    `;
  }).join('');
}

window.selectWhatsAppProvider = function (providerId) {
  const input = document.getElementById('wa-provider');
  if (input) input.value = providerId;
  renderWhatsAppProviderCards(providerId);
  onWhatsAppProviderChange(providerId);
};

async function loadWhatsAppConfig() {
  const res = await apiFetch('/api/whatsapp/config');
  const data = await res.json().catch(() => ({}));
  if (Array.isArray(data.providers)) {
    appState._waProviders = data.providers;
  }
  const activeProvider = (data.config && data.config.provider) ? data.config.provider : (document.getElementById('wa-provider')?.value || 'meta_cloud_api');
  renderWhatsAppProviderCards(activeProvider);
  if (res.ok && data.config) {
    const c = data.config;
    document.getElementById('wa-provider').value = c.provider || 'meta_cloud_api';
    if (document.getElementById('wa-sender-name')) document.getElementById('wa-sender-name').value = c.senderName || '';
    document.getElementById('wa-phone-id').value = c.phoneNumberId || '';
    document.getElementById('wa-waba-id').value = c.businessAccountId || '';
    document.getElementById('wa-api-token').value = c.apiToken || '';
    document.getElementById('wa-sender-phone').value = c.senderPhone || '';
    if (document.getElementById('wa-signature')) document.getElementById('wa-signature').value = c.messageSignature || '';
    if (document.getElementById('wa-consent-required')) document.getElementById('wa-consent-required').checked = String(c.consentRequired ?? '1') !== '0';
    document.getElementById('wa-status').value = c.status || 'inactive';
    onWhatsAppProviderChange(c.provider || 'meta_cloud_api');
    const b = document.getElementById('wa-connection-badge');
    if (b) {
      b.textContent = (c.connectionStatus || 'disconnected').toUpperCase();
      b.className = `status-badge status-${c.connectionStatus === 'connected' ? 'active' : (c.connectionStatus === 'disconnected' ? 'disconnected' : 'pending')}`;
    }
    const isQrProvider = (c.provider === 'whatsapp_web_qr' || c.provider === 'whatsapp_web_experimental');
    const qrInfo = document.getElementById('wa-qr-connected-info');
    if (qrInfo) {
      const hasPhone = !!(c.connectedPhone || c.senderPhone);
      const connected = isQrProvider && (c.connectionStatus === 'connected' || hasPhone);
      qrInfo.classList.remove('hidden');
      const devEl = document.getElementById('wa-qr-device-name');
      const accEl = document.getElementById('wa-qr-account-name');
      const phEl = document.getElementById('wa-qr-account-phone');
      if (devEl) devEl.textContent = connected ? (c.connectedDevice || 'Linked device') : (isQrProvider ? 'Awaiting QR scan' : 'Provider mode');
      if (accEl) accEl.textContent = connected ? (c.connectedAccount || c.senderName || 'Linked account') : (c.senderName || '—');
      if (phEl) phEl.textContent = connected ? (c.connectedPhone || c.senderPhone || '—') : (c.senderPhone || '—');
    }
    if (isQrProvider && c.connectionStatus !== 'connected') {
      refreshWhatsAppLiveStatus();
    }
  }
  const logsRes = await apiFetch('/api/whatsapp/logs');
  const lData = await logsRes.json().catch(() => ({}));
  const tbody = document.getElementById('whatsapp-logs-table-body');
  if (tbody) {
    const logs = lData.logs || [];
    tbody.innerHTML = logs.length === 0
      ? `<tr><td colspan="5" class="py-6 text-center text-slate-400 text-xs">Delivery activity will appear here after messages are sent.</td></tr>`
      : logs.map(l => `<tr>
          <td class="font-mono text-[10px]">${escHtml(String(l.createdAt || '').replace('T', ' ').slice(0, 16))}</td>
          <td>${escHtml(l.recipientName || '—')} <span class="text-[10px] text-slate-400 font-mono">${escHtml(l.recipientPhone || '')}</span></td>
          <td>${escHtml(l.category || '—')}</td>
          <td class="truncate max-w-[14rem]">${escHtml(l.messageText || '')}</td>
          <td><span class="status-badge status-${escHtml(l.status || 'pending')}">${escHtml(l.status || 'pending')}</span></td>
        </tr>`).join('');
  }
}

let _waQrPollTimer = null;
function stopWhatsAppQrPolling() {
  if (_waQrPollTimer) { clearInterval(_waQrPollTimer); _waQrPollTimer = null; }
}

function startWhatsAppQrPolling() {
  stopWhatsAppQrPolling();
  _waQrPollTimer = setInterval(async () => {
    if (!appState.isAuthenticated || appState.activeTab !== 'admin-settings' || appState.activeAdminSec !== 'whatsapp') {
      stopWhatsAppQrPolling();
      return;
    }
    try {
      const res = await apiFetch('/api/whatsapp/qr/status');
      const data = await res.json().catch(() => ({}));
      if (res.ok && data.status === 'connected') {
        stopWhatsAppQrPolling();
        document.getElementById('wa-qr-display-box')?.classList.add('hidden');
        showToast(`WhatsApp Connected: ${data.connectedAccount || ''} (${data.connectedPhone || ''})`);
        loadWhatsAppConfig();
      }
    } catch (e) {}
  }, 3000);
}

window.requestWhatsAppQr = async function () {
  const provEl = document.getElementById('wa-provider');
  if (provEl) provEl.value = 'whatsapp_web_qr';
  const box = document.getElementById('wa-qr-display-box');
  const hintBox = document.getElementById('wa-qr-bridge-hint');
  hintBox?.classList.add('hidden');
  if (box) {
    box.classList.remove('hidden');
    box.innerHTML = `<div class="py-4 text-xs text-slate-500 flex items-center gap-2"><span class="material-symbols-outlined text-sm animate-spin text-amber-600">sync</span><span>Connecting to WhatsApp Web QR Bridge...</span></div>`;
  }

  const res = await apiFetch('/api/whatsapp/qr', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      provider: 'whatsapp_web_qr'
    })
  });
  const data = await res.json().catch(() => ({}));
  if (res.ok && data.success) {
    if (data.status === 'connected') {
      box?.classList.add('hidden');
      stopWhatsAppQrPolling();
      showToast(`WhatsApp Linked: ${data.connectedAccount || ''} (${data.connectedPhone || ''})`);
      await loadWhatsAppConfig();
      return;
    }
    if (data.qrData && box) {
      box.classList.remove('hidden');
      if (String(data.qrData).startsWith('data:image')) {
        box.innerHTML = `<img src="${escHtml(data.qrData)}" class="w-52 h-52 border border-slate-200 rounded-[12px] bg-white p-1" alt="WhatsApp QR"/><p class="text-[11px] font-semibold text-slate-700 text-center">${escHtml(data.message || '')}</p>`;
      } else {
        try {
          const url = await oxyfitQrToDataUrl(data.qrData, 208);
          box.innerHTML = `<img src="${url}" class="w-52 h-52 border border-slate-200 rounded-[12px] bg-white p-1" alt="WhatsApp QR"/><p class="text-[11px] font-semibold text-slate-700 text-center">${escHtml(data.message || '')}</p>`;
        } catch (qrErr) {
          box.innerHTML = `<p class="text-xs text-red-600 font-medium">Could not render QR. Save config and try Generate QR again.</p>`;
        }
      }
      startWhatsAppQrPolling();
    }
    const b = document.getElementById('wa-connection-badge');
    if (b) {
      b.textContent = (data.status || 'awaiting_qr_scan').toUpperCase();
      b.className = 'status-badge status-pending';
    }
  } else {
    box?.classList.add('hidden');
    stopWhatsAppQrPolling();
    if (hintBox && data.bridgeOffline) {
      hintBox.classList.remove('hidden');
      hintBox.innerHTML = `<strong>WhatsApp Web QR Bridge Required:</strong> ${escHtml(data.error || '')}`;
    }
    const msg = data.bridgeOffline
      ? 'The WhatsApp connection service is not running on this server. Ask your server administrator to start it, then try again.'
      : (data.error || 'Could not generate a pairing QR right now. Please try again in a moment.');
    if (hintBox) {
      hintBox.classList.remove('hidden');
      hintBox.innerHTML = `<strong>Pairing unavailable:</strong> ${escHtml(msg)}`;
    }
    showLightbox({ title: 'QR Pairing Unavailable', message: msg, type: 'warning' });
  }
};

window.disconnectWhatsApp = async function (all = false) {
  const ok = await showCustomConfirm(all
    ? { title: 'Log Out All Devices', message: 'Log out every WhatsApp number linked to this organisation, including branch connections? Messages stop sending until a number is linked again.', confirmText: 'Log Out All', type: 'warning' }
    : { title: 'Remove Connection', message: 'Remove the WhatsApp connection? The linked phone is logged out and messages stop sending until it is linked again.', confirmText: 'Remove', type: 'warning' });
  if (!ok) return;
  stopWhatsAppQrPolling();
  document.getElementById('wa-qr-display-box')?.classList.add('hidden');
  document.getElementById('wa-qr-bridge-hint')?.classList.add('hidden');
  const res = await apiFetch('/api/whatsapp/disconnect', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(all ? { all: true } : {}) });
  const data = await res.json();
  showToast(data.message || data.error || 'Disconnected.');
  loadWhatsAppConfig();
};

window.testWhatsAppConnection = async function () {
  const res = await apiFetch('/api/whatsapp/test', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      provider: document.getElementById('wa-provider').value,
      phoneNumberId: document.getElementById('wa-phone-id').value.trim(),
      apiToken: document.getElementById('wa-provider').value === 'meta_cloud_api' ? document.getElementById('wa-api-token').value.trim() : ''
    })
  });
  const data = await res.json();
  showLightbox({ title: data.success ? 'WhatsApp Connected' : 'WhatsApp Test Failed', message: data.message || data.error, type: data.success ? 'success' : 'error' });
  loadWhatsAppConfig();
};

// ==========================================
// DYNAMIC TEMPLATES, NOTIFICATIONS, WORKFLOWS & VERSIONS
// ==========================================
function setupTemplatesNotificationsWorkflowsHandlers() {
  const vars = ['{studentName}', '{parentName}', '{branchName}', '{institutionName}', '{applicationNumber}', '{paymentAmount}', '{outstandingBalance}', '{attendanceDate}', '{examDetails}', '{receiptLink}'];
  const chips = document.getElementById('mt-variable-chips');
  if (chips) {
    chips.innerHTML = vars.map(v => `<button type="button" onclick="appendTemplateVar('${v}')" class="px-2 py-1 bg-white border border-slate-200 hover:bg-indigo-50 hover:border-indigo-300 font-mono text-[10px] font-bold rounded-lg text-indigo-700">${v}</button>`).join('');
  }

  document.getElementById('message-template-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const res = await apiFetch('/api/message-templates', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        code: document.getElementById('mt-code').value,
        name: document.getElementById('mt-name').value.trim(),
        channel: document.getElementById('mt-channel').value,
        subject: document.getElementById('mt-subject').value.trim(),
        whatsappTemplateName: document.getElementById('mt-wa-name').value.trim(),
        whatsappBodyText: document.getElementById('mt-wa-body').value.trim(),
        emailBodyHtml: document.getElementById('mt-email-body').value.trim(),
        isActive: document.getElementById('mt-active').checked
      })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      closeSpecificModal('template-editor-modal');
      await loadDatabase();
      renderMessageTemplates();
      showToast(data.message);
    } else showToast(data.error || 'Error saving template.');
  });

  document.getElementById('workflow-automation-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const res = await apiFetch('/api/workflows', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        name: document.getElementById('wf-name').value.trim(),
        category: document.getElementById('wf-category').value,
        triggerEvent: document.getElementById('wf-trigger').value,
        scheduleCron: document.getElementById('wf-schedule').value,
        templateCode: document.getElementById('wf-template').value.trim(),
        channel: document.getElementById('wf-channel').value,
        branchId: document.getElementById('wf-branch').value,
        isActive: document.getElementById('wf-active').checked
      })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      e.target.reset();
      closeSpecificModal('workflow-editor-modal');
      await loadDatabase();
      renderWorkflowsSection();
      showToast(data.message);
    } else showToast(data.error || 'Failed to save workflow.');
  });

  document.getElementById('version-release-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const bumpType = document.getElementById('ver-bump-type').value;
    const ok = await showCustomConfirm({
      title: 'Publish New Platform Release',
      message: `Increment platform version (${bumpType}) and publish release notes across all tenants?`,
      confirmText: 'Publish Release',
      type: 'warning'
    });
    if (!ok) return;
    const res = await apiFetch('/api/admin/versions', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        bumpType,
        title: document.getElementById('ver-release-title').value.trim(),
        notes: document.getElementById('ver-release-notes').value.trim()
      })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      e.target.reset();
      if (data.version) {
        window.activeServerVersion = String(data.version).replace(/^v/i, '');
        appState.config.appVersion = `v${window.activeServerVersion}`;
      }
      await loadDatabase();
      await renderVersionsSection();
      updateDynamicBrandingUI();
      triggerSystemUpdateSnackbar({
        version: data.version,
        releaseTitle: data.releaseTitle || `Release v${data.version}`,
        updates: Array.isArray(data.updates) ? data.updates : []
      });
      showLightbox({ title: `Released v${data.version}`, message: data.message, type: 'success' });
    } else {
      showLightbox({ title: 'Release Error', message: data.error || 'Failed to publish release.', type: 'error' });
    }
  });
}

window.appendTemplateVar = function (token) {
  const ta = document.getElementById('mt-wa-body');
  if (ta) { ta.value = (ta.value ? ta.value + ' ' : '') + token; ta.focus(); }
};

window.loadSelectedMessageTemplate = function (code) {
  const t = (appState.messageTemplates || []).find(x => x.code === code);
  if (!t) return;
  document.getElementById('mt-code').value = t.code;
  document.getElementById('mt-name').value = t.name || '';
  document.getElementById('mt-channel').value = t.channel || 'both';
  document.getElementById('mt-subject').value = t.subject || '';
  document.getElementById('mt-wa-name').value = t.whatsappTemplateName || '';
  document.getElementById('mt-wa-body').value = t.whatsappBodyText || '';
  document.getElementById('mt-email-body').value = t.emailBodyHtml || '';
  document.getElementById('mt-active').checked = String(t.isActive) !== '0';
};

window.openTemplateEditorModal = function (code = '') {
  const form = document.getElementById('message-template-form');
  const titleEl = document.getElementById('template-modal-title');
  if (code) {
    if (titleEl) titleEl.textContent = 'Edit Message Template';
    loadSelectedMessageTemplate(code);
  } else {
    if (titleEl) titleEl.textContent = 'Create Message Template';
    if (form) form.reset();
    const codeEl = document.getElementById('mt-code');
    if (codeEl && codeEl.options.length > 0) loadSelectedMessageTemplate(codeEl.options[0].value);
  }
  pushModalStack('template-editor-modal');
};

window.openWorkflowEditorModal = function () {
  const form = document.getElementById('workflow-automation-form');
  if (form) form.reset();
  const sel = document.getElementById('wf-branch');
  if (sel && Array.isArray(appState.branches)) {
    sel.innerHTML = `<option value="all">All Branches</option>` + appState.branches.map(b => `<option value="${escHtml(b.code || b.id)}">${escHtml(b.name)}</option>`).join('');
  }
  pushModalStack('workflow-editor-modal');
};

function renderMessageTemplates() {
  const tbody = document.getElementById('message-templates-table-body');
  if (!tbody) return;
  const list = appState.messageTemplates || [];
  tbody.innerHTML = list.length === 0 ? `<tr><td colspan="5" class="py-4 text-center text-slate-400">No templates configured.</td></tr>` :
    list.map(t => `<tr class="hover:bg-slate-50">
      <td class="py-2.5 px-4 font-semibold">${escHtml(t.name)} <div class="text-[10px] font-mono text-slate-400">${escHtml(t.code)}</div></td>
      <td class="py-2.5 px-4 uppercase font-semibold text-[10px]">${escHtml(t.channel)}</td>
      <td class="py-2.5 px-4 truncate max-w-xs text-slate-600">${escHtml(t.whatsappBodyText)}</td>
      <td class="py-2.5 px-4"><span class="status-badge ${String(t.isActive) !== '0' ? 'status-active' : 'status-inactive'}">${String(t.isActive) !== '0' ? 'active' : 'inactive'}</span></td>
      <td class="py-2.5 px-4 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
        ${oxyfitRowActionsHtml([{ icon: 'edit', label: 'Edit', onclick: `openTemplateEditorModal('${escHtmlJs(t.code)}')` }])}
      </td>
    </tr>`).join('');
}

const DYNAMIC_NOTIFICATION_TAGS = [
  'studentName', 'parentName', 'branchName', 'institutionName',
  'applicationNumber', 'paymentAmount', 'outstandingBalance',
  'attendanceDate', 'examDetails', 'receiptLink'
];

function renderDynamicNotificationTagChips(containerId, targetTextareaId) {
  const el = document.getElementById(containerId);
  if (!el) return;
  el.innerHTML = DYNAMIC_NOTIFICATION_TAGS.map(tag => {
    const token = `{${tag}}`;
    return `<button type="button" onclick="insertNotificationDynamicTag('${escHtmlJs(token)}', '${escHtmlJs(targetTextareaId || '')}')" class="px-2 py-0.5 bg-white hover:bg-indigo-100 text-indigo-700 border border-indigo-200 rounded-[12px] font-mono text-[10px] font-medium transition">${escHtml(token)}</button>`;
  }).join('');
}

window.insertNotificationDynamicTag = function (tagToken, targetTextareaId) {
  if (targetTextareaId) {
    const inp = document.getElementById(targetTextareaId);
    if (inp) {
      const start = inp.selectionStart ?? inp.value.length;
      const end = inp.selectionEnd ?? inp.value.length;
      inp.value = inp.value.slice(0, start) + tagToken + inp.value.slice(end);
      inp.focus();
      showToast(`Inserted ${tagToken}`);
      return;
    }
  }
  navigator.clipboard?.writeText(tagToken);
  showToast(`Copied ${tagToken} to clipboard`);
};

async function loadNotificationsCenter() {
  renderDynamicNotificationTagChips('nt-dynamic-tags-bar', '');
  const res = await apiFetch('/api/notifications');
  const data = await res.json().catch(() => ({}));
  const list = data.notifications || appState.notifications || [];
  const s = data.stats || { total: list.length, sent: 0, failed: 0, pending: 0 };
  const setT = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
  setT('nt-stat-total', s.total);
  setT('nt-stat-sent', s.sent);
  setT('nt-stat-failed', s.failed);
  setT('nt-stat-pending', s.pending);

  const tbody = document.getElementById('notifications-center-table-body');
  if (tbody) {
    tbody.innerHTML = list.length === 0 ? `<tr><td colspan="6" class="py-4 text-center text-slate-400">No notifications dispatched yet.</td></tr>` :
      list.map(n => `
        <tr class="hover:bg-slate-50">
          <td class="py-2 px-4 font-mono text-[10px]">${escHtml(n.createdAt)}<div class="text-slate-700 font-bold">${escHtml(n.eventCode)}</div></td>
          <td class="py-2 px-4"><strong>${escHtml(n.recipientName)}</strong><div class="text-[10px] font-mono text-slate-500">${escHtml(n.recipientPhone || '')} ${n.recipientEmail ? '• ' + escHtml(n.recipientEmail) : ''}</div></td>
          <td class="py-2 px-4"><span class="status-badge status-${escHtml(n.whatsappStatus)}">${escHtml(n.whatsappStatus)}</span></td>
          <td class="py-2 px-4"><span class="status-badge status-${escHtml(n.emailStatus)}">${escHtml(n.emailStatus)}</span></td>
          <td class="py-2 px-4 text-[11px] text-red-600 max-w-xs truncate">${escHtml(n.lastError || '-')}</td>
          <td class="py-2 px-4 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
            ${(n.whatsappStatus === 'failed' || n.emailStatus === 'failed')
              ? oxyfitRowActionsHtml([{ icon: 'replay', label: 'Retry', onclick: `retryNotification('${escHtmlJs(n.id)}')` }])
              : '<span class="text-[10px] text-slate-400">—</span>'}
          </td>
        </tr>
      `).join('');
  }
}

window.retryNotification = async function (id) {
  const res = await apiFetch('/api/notifications/retry', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id }) });
  const data = await res.json();
  showToast(data.success ? 'Notification delivered on retry.' : (data.error || 'Retry failed.'));
  loadNotificationsCenter();
};

function renderWorkflowsSection() {
  const tbody = document.getElementById('workflows-table-body');
  if (tbody) {
    const wfs = appState.automationWorkflows || [];
    tbody.innerHTML = wfs.length === 0 ? `<tr><td colspan="5" class="py-4 text-center text-slate-400">No automation workflows configured.</td></tr>` :
      wfs.map(w => `
        <tr class="hover:bg-slate-50">
          <td class="py-2.5 px-4 font-bold">${escHtml(w.name)}<div class="text-[10px] uppercase text-slate-400">${escHtml(w.category)}</div></td>
          <td class="py-2.5 px-4 font-mono text-[11px]">${escHtml(w.triggerEvent)}<div class="text-[10px] text-slate-400">${escHtml(w.scheduleCron || 'immediate')}</div></td>
          <td class="py-2.5 px-4 text-[11px]">${escHtml(w.channel)} • <strong>${escHtml(w.branchId)}</strong></td>
          <td class="py-2.5 px-4"><span class="status-badge ${String(w.isActive) !== '0' ? 'status-active' : 'status-inactive'}">${String(w.isActive) !== '0' ? 'active' : 'paused'}</span></td>
          <td class="py-2.5 px-4 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
            ${oxyfitRowActionsHtml([
              { icon: String(w.isActive) !== '0' ? 'pause' : 'play_arrow', label: String(w.isActive) !== '0' ? 'Pause' : 'Activate', onclick: `toggleWorkflowActive('${escHtmlJs(w.id)}')` },
              { icon: 'delete', label: 'Delete', onclick: `deleteWorkflow('${escHtmlJs(w.id)}')`, danger: true }
            ])}
          </td>
        </tr>
      `).join('');
  }
}

window.toggleWorkflowActive = async function (id) {
  const w = (appState.automationWorkflows || []).find(x => String(x.id) === String(id));
  if (!w) return;
  if (w._busy) return;
  const nextActive = String(w.isActive) === '0';
  const ok = await showCustomConfirm({
    title: nextActive ? 'Enable Workflow Automation' : 'Disable Workflow Automation',
    message: `Are you sure you want to ${nextActive ? 'enable' : 'pause'} workflow "${w.name || w.id}"?`,
    confirmText: nextActive ? 'Enable' : 'Pause',
    type: nextActive ? 'info' : 'warning'
  });
  if (!ok) return;
  w._busy = true;
  try {
    const res = await apiFetch('/api/workflows', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...w, isActive: nextActive })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success !== false) {
      await loadDatabase();
      renderWorkflowsSection();
      showToast(`Workflow ${nextActive ? 'enabled' : 'paused'}.`);
    } else {
      showLightbox({ title: 'Workflow Update Failed', message: data.error || 'Unable to update workflow status.', type: 'error' });
    }
  } catch (err) {
    showLightbox({ title: 'Workflow Update Failed', message: 'Network error — workflow status was not changed.', type: 'error' });
  } finally {
    w._busy = false;
  }
};

window.deleteWorkflow = async function (id) {
  const ok = await showCustomConfirm({ title: 'Delete Automation Workflow', message: 'Are you sure you want to delete this scheduled workflow rule?', confirmText: 'Delete Workflow', type: 'warning' });
  if (!ok) return;
  const res = await apiFetch(`/api/workflows?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
  if (res.ok) { await loadDatabase(); renderWorkflowsSection(); showToast('Workflow deleted.'); }
};

window.runScheduledWorkflowsNow = async function () {
  const ok = await showCustomConfirm({ title: 'Run Scheduled Workflows', message: 'Execute active workflow rules across permitted recipients now?', confirmText: 'Run Now', type: 'info' });
  if (!ok) return;
  const res = await apiFetch('/api/workflows/run', { method: 'POST' });
  const data = await res.json();
  await loadDatabase();
  renderWorkflowsSection();
  showToast(data.message || 'Scheduled workflows executed.');
};

function computeNextSemanticVersion(currentVer, bumpType = 'patch') {
  const parts = String(currentVer || '0.0.0').replace(/^v/i, '').trim().split('.').map(n => parseInt(n, 10) || 0);
  while (parts.length < 3) parts.push(0);
  let [major, minor, patch] = parts;
  if (bumpType === 'major') {
    major += 1; minor = 0; patch = 0;
  } else if (bumpType === 'minor') {
    minor += 1; patch = 0;
    if (minor >= 10) { minor = 0; major += 1; }
  } else {
    patch += 1;
    if (patch >= 10) {
      patch = 0;
      minor += 1;
      if (minor >= 10) { minor = 0; major += 1; }
    }
  }
  return `${major}.${minor}.${patch}`;
}

async function renderVersionsSection() {
  const res = await apiFetch('/api/admin/versions');
  const data = await res.json().catch(() => ({}));
  const cur = String(data.currentVersion || appState.config.appVersion || window.activeServerVersion || '0.0.0').replace(/^v/i, '').trim() || '0.0.0';
  if (data.currentVersion) {
    const latest = String(data.currentVersion).replace(/^v/i, '').trim();
    const changed = appState.config.appVersion !== `v${latest}`;
    appState.config.appVersion = `v${latest}`;
    window.activeServerVersion = latest;
    if (data.buildId) window.activeServerBuildId = data.buildId;
    if (changed) updateDynamicBrandingUI();
  }
  const sel = document.getElementById('ver-bump-type');
  if (sel) {
    sel.innerHTML = `
      <option value="patch">Patch Auto Rollover (v${escHtml(cur)} &rarr; v${escHtml(computeNextSemanticVersion(cur, 'patch'))})</option>
      <option value="minor">Minor Rollover (v${escHtml(cur)} &rarr; v${escHtml(computeNextSemanticVersion(cur, 'minor'))})</option>
      <option value="major">Major Release (v${escHtml(cur)} &rarr; v${escHtml(computeNextSemanticVersion(cur, 'major'))})</option>
    `;
  }
  const list = data.history || appState.versionHistory || [];
  const tbody = document.getElementById('version-history-table-body');
  if (tbody) {
    tbody.innerHTML = list.length === 0 ? `<tr><td colspan="4" class="py-4 text-center text-slate-400">No release history.</td></tr>` :
      list.map(v => `<tr><td class="py-2.5 px-4 font-mono font-bold text-red-600">v${escHtml(v.version)}</td><td class="py-2.5 px-4"><strong>${escHtml(v.title)}</strong><div class="text-[11px] text-slate-500 whitespace-pre-line">${escHtml(v.notes || '')}</div></td><td class="py-2.5 px-4 font-mono">${escHtml(v.releasedBy)}</td><td class="py-2.5 px-4 text-right font-mono text-[10px]">${escHtml(v.releasedAt)}</td></tr>`).join('');
  }
}

async function loadAdminEmailLogs() {
  const res = await apiFetch('/api/emails/logs');
  const data = await res.json().catch(() => ({}));
  if (res.ok && data.success) {
    allAdminEmailLogs = data.logs || [];
    const s = data.stats || { total: 0, sent: 0, failed: 0 };
    document.getElementById('email-stat-total').textContent = s.total;
    document.getElementById('email-stat-sent').textContent = s.sent;
    document.getElementById('email-stat-failed').textContent = s.failed;
    document.getElementById('email-stat-rate').textContent = (s.total > 0 ? Math.round((s.sent / s.total) * 100) : 100) + '%';
    filterAdminEmailLogs();
  }
}

window.filterAdminEmailLogs = function () {
  const tbody = document.getElementById('admin-email-logs-table-body');
  if (!tbody) return;
  const st = document.getElementById('email-filter-status')?.value || 'all';
  const cat = document.getElementById('email-filter-category')?.value || 'all';
  const q = (document.getElementById('email-search-input')?.value || '').toLowerCase();
  const filtered = allAdminEmailLogs.filter(l => {
    if (st !== 'all' && l.status !== st) return false;
    if (cat !== 'all' && l.category !== cat) return false;
    if (q && !(l.recipientEmail || l.targetEmail || '').toLowerCase().includes(q) && !(l.subject || '').toLowerCase().includes(q)) return false;
    return true;
  });
  if (filtered.length === 0) { tbody.innerHTML = renderEmptyStateRow(6, 'mail', 'No Email Logs', 'Outbound emails appear here.'); return; }
  tbody.innerHTML = filtered.map(l => `
    <tr class="hover:bg-slate-50">
      <td class="py-2.5 px-4 font-mono text-[10px] text-slate-500">${escHtml(l.timestamp)}</td>
      <td class="py-2.5 px-4"><strong>${escHtml(l.recipientName || l.targetName)}</strong><div class="text-[10px] font-mono text-slate-400">${escHtml(l.recipientEmail || l.targetEmail)}</div></td>
      <td class="py-2.5 px-4 font-mono text-[10px]">${escHtml(l.category)}</td>
      <td class="py-2.5 px-4 truncate max-w-xs">${escHtml(l.subject)}</td>
      <td class="py-2.5 px-4"><span class="status-badge status-${escHtml(l.status)}">${escHtml(l.status)}</span></td>
      <td class="py-2.5 px-4 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
        ${oxyfitRowActionsHtml([
          { icon: 'visibility', label: 'Preview', onclick: `openEmailPreviewModal('${escHtmlJs(l.id)}')` },
          ...(l.status === 'failed' ? [{ icon: 'replay', label: 'Retry', onclick: `retryFailedEmail('${escHtmlJs(l.id)}')` }] : [])
        ])}
      </td>
    </tr>
  `).join('');
};

window.openEmailPreviewModal = function (logId) {
  const log = allAdminEmailLogs.find(l => l.id === logId);
  if (!log) return;
  document.getElementById('email-preview-subject-header').textContent = log.subject || '';
  document.getElementById('email-preview-meta-info').textContent = `To: ${log.targetEmail} • Status: ${log.status}`;
  const previewContainer = document.getElementById('email-preview-container');
  previewContainer.textContent = '';
  const frame = document.createElement('iframe');
  frame.setAttribute('sandbox', '');
  frame.setAttribute('title', 'Email preview');
  frame.className = 'bg-white rounded-2xl border border-slate-200 w-full max-w-lg text-xs';
  frame.style.minHeight = '420px';
  frame.srcdoc = '<!DOCTYPE html><html><head><meta charset="UTF-8"><base target="_blank"></head><body style="margin:0;padding:16px;font-family:system-ui,-apple-system,sans-serif;background:#fff;color:#0f172a;">' + (log.contentHtml || '') + '</body></html>';
  previewContainer.appendChild(frame);
  pushModalStack('email-preview-modal');
};
window.closeEmailPreviewModal = () => closeSpecificModal('email-preview-modal');

window.retryFailedEmail = async function (logId) {
  const res = await apiFetch('/api/emails/retry', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ logId }) });
  const data = await res.json();
  showToast(data.message || data.error);
  loadAdminEmailLogs();
};

window.clearAllEmailLogs = async function () {
  const ok = await showCustomConfirm({ title: 'Clear Email Logs', message: 'Clear all email history logs?', confirmText: 'Clear', type: 'warning' });
  if (!ok) return;
  await apiFetch('/api/emails/clear-logs', { method: 'POST' });
  loadAdminEmailLogs();
};

// ==========================================
// DATA EXPORTS & CENTRALISED SYSTEM LOGS
// ==========================================
function renderExportsCenter() {
  const tbody = document.getElementById('exports-center-table-body');
  if (!tbody) return;
  const datasets = [
    ['students', 'Member Directory', 'groups', 'Tenant & active branch scoped member roster'],
    ['staff', 'Staff Directory', 'badge', 'Branch-scoped non-reserved staff accounts'],
    ['attendance', 'Member Attendance', 'fact_check', 'Daily check-ins and absence records'],
    ['staff_attendance', 'Staff Attendance', 'schedule', 'Instructor & executive attendance logs'],
    ['admissions', 'Admission Applications', 'how_to_reg', 'Submitted candidate admission applications'],
    ['belt_exams', 'Belt Exam Applications', 'military_tech', 'Grading candidate applications and statuses'],
    ['financials', 'Fee Invoices', 'payments', 'Member fee invoices and receipts'],
    ['expenses', 'Operational Expenses', 'receipt_long', 'Branch expenditure vouchers and approvals'],
    ['ledger', 'Financial Ledger', 'balance', 'Credit/debit transaction audit entries'],
    ['branches', 'Branches Report', 'storefront', 'Branch metrics and configuration summary'],
    ['audit_logs', 'System Audit Trail', 'history', 'Tenant-isolated RBAC, comms, and audit trail']
  ];
  tbody.innerHTML = datasets.map(([key, label, icon, desc]) => `
    <tr class="hover:bg-slate-50">
      <td class="py-2.5 px-4">
        <div class="flex items-center gap-2 font-semibold text-slate-900">
          <span class="material-symbols-outlined text-red-600 text-base">${icon}</span>
          <span>${escHtml(label)}</span>
        </div>
      </td>
      <td class="py-2.5 px-4 text-slate-500 text-[11px]">${escHtml(desc)}</td>
      <td class="py-2.5 px-4 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
        ${oxyfitRowActionsHtml([
          { icon: 'description', label: 'Export CSV', onclick: `exportDataset('${key}', 'csv')` },
          { icon: 'table_view', label: 'Export Excel', onclick: `exportDataset('${key}', 'excel')` },
          { icon: 'picture_as_pdf', label: 'Export PDF', onclick: `exportDataset('${key}', 'pdf')` }
        ])}
      </td>
    </tr>
  `).join('');
}

const SYSTEM_LOG_TABS = [
  { key: 'overview', label: 'Overview' },
  { key: 'user_activity', label: 'User Activity' },
  { key: 'auth_login', label: 'Authentication & Login' },
  { key: 'student_activity', label: 'Member Activity' },
  { key: 'staff_activity', label: 'Staff Activity' },
  { key: 'application_logs', label: 'Application Logs' },
  { key: 'financial_transactions', label: 'Financial Transactions' },
  { key: 'email_logs', label: 'Email Logs' },
  { key: 'whatsapp_logs', label: 'WhatsApp Logs' },
  { key: 'notification_logs', label: 'Notification Logs' },
  { key: 'background_jobs', label: 'Background Jobs & Queue' },
  { key: 'system_events', label: 'System Events' },
  { key: 'config_changes', label: 'Configuration Changes' },
  { key: 'security_access', label: 'Security & Access Logs' }
];
let _sysLogsDebounce = null;
let _cachedSysLogs = [];

function renderSystemLogsSection() {
  const tabsBar = document.getElementById('system-logs-tabs-bar');
  if (tabsBar) {
    const active = appState.activeLogsTab || 'overview';
    tabsBar.innerHTML = SYSTEM_LOG_TABS.map(t => `
      <button type="button" onclick="loadSystemLogsTab('${t.key}')"
        class="px-2.5 py-1.5 rounded-lg font-semibold transition border ${t.key === active ? 'bg-slate-900 text-white border-slate-900' : 'bg-slate-50 text-slate-600 border-slate-200 hover:bg-slate-100'}">
        ${escHtml(t.label)}
      </button>
    `).join('');
  }

  const uSel = document.getElementById('syslog-user-filter');
  if (uSel) {
    const cur = uSel.value;
    const isRoot = isSuperAdminRole(appState.userRole);
    const visibleUsers = (appState.users || []).filter(u => isRoot || normalizeRoleKey(u.role) !== 'root');
    uSel.innerHTML = `<option value="all">All Users</option>` + visibleUsers.map(u => `<option value="${escHtml(u.username)}">${escHtml(u.name)} (@${escHtml(u.username)})</option>`).join('');
    if (cur) uSel.value = cur;
  }

  const bSel = document.getElementById('syslog-branch-filter');
  if (bSel) {
    const cur = bSel.value;
    bSel.innerHTML = `<option value="all">All Permitted Branches</option>` + (appState.branches || []).map(b => `<option value="${escHtml(b.code || b.id)}">${escHtml(b.name)} (${escHtml(b.code || b.id)})</option>`).join('');
    if (cur) bSel.value = cur;
  }

  const iWrap = document.getElementById('syslog-inst-filter-wrap');
  const iSel = document.getElementById('syslog-inst-filter');
  const isRoot = isSuperAdminRole(appState.userRole);
  iWrap?.classList.toggle('hidden', !isRoot);
  if (iSel && isRoot) {
    const cur = iSel.value;
    iSel.innerHTML = `<option value="">Active Tenant Only</option><option value="all">All Organisations</option>` +
      (appState.institutions || []).map(i => `<option value="${escHtml(i.id)}">${escHtml(i.name)} (${escHtml(i.code)})</option>`).join('');
    if (cur) iSel.value = cur;
  }

  const hintEl = document.getElementById('logs-isolation-hint');
  if (hintEl) {
    hintEl.textContent = isRoot
      ? 'Platform view: administrative logs across all organisations.'
      : 'Showing events within your organisation.';
  }

  loadSystemLogsTab(appState.activeLogsTab || 'overview');
}

window.debounceSystemLogsLoad = function () {
  clearTimeout(_sysLogsDebounce);
  _sysLogsDebounce = setTimeout(() => loadSystemLogsTab(appState.activeLogsTab || 'overview'), 200);
};

window.loadSystemLogsTab = async function (tabKey) {
  if (tabKey) appState.activeLogsTab = tabKey;
  const active = appState.activeLogsTab || 'overview';
  const tabsBar = document.getElementById('system-logs-tabs-bar');
  if (tabsBar) {
    tabsBar.querySelectorAll('button').forEach((btn, idx) => {
      const k = SYSTEM_LOG_TABS[idx]?.key;
      btn.className = `px-2.5 py-1.5 rounded-lg font-semibold transition border ${k === active ? 'bg-slate-900 text-white border-slate-900' : 'bg-slate-50 text-slate-600 border-slate-200 hover:bg-slate-100'}`;
    });
  }

  const params = new URLSearchParams({
    tab: active,
    q: document.getElementById('syslog-search')?.value.trim() || '',
    dateFrom: document.getElementById('syslog-date-from')?.value || '',
    dateTo: document.getElementById('syslog-date-to')?.value || '',
    user: document.getElementById('syslog-user-filter')?.value || 'all',
    branch: document.getElementById('syslog-branch-filter')?.value || 'all',
    status: document.getElementById('syslog-status-filter')?.value || 'all',
    institutionId: document.getElementById('syslog-inst-filter')?.value || ''
  });

  const res = await apiFetch(`/api/system-logs?${params.toString()}`);
  const data = await res.json().catch(() => ({}));
  const tbody = document.getElementById('system-logs-unified-body');
  const overviewEl = document.getElementById('system-logs-overview-cards');
  const retInp = document.getElementById('syslog-retention-days');
  if (retInp && data.retentionDays) retInp.value = data.retentionDays;
  const retControls = document.getElementById('syslog-retention-controls');
  if (retControls) {
    const canManageRetention = isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole) || canUserAccessModule('audit_logs', 'manage');
    retControls.classList.toggle('hidden', !canManageRetention);
  }

  if (overviewEl) {
    if (active === 'overview' && data.overview) {
      overviewEl.classList.remove('hidden');
      const o = data.overview;
      overviewEl.innerHTML = `
        <div class="p-3 bg-slate-50 border border-slate-200 rounded-xl"><div class="text-[10px] font-semibold uppercase text-slate-500">Audit Events</div><strong class="text-base text-slate-900">${o.auditTotal || 0}</strong></div>
        <div class="p-3 bg-red-50 border border-red-200 rounded-xl"><div class="text-[10px] font-semibold uppercase text-red-700">Failed / Security</div><strong class="text-base text-red-700">${o.auditFailed || 0}</strong></div>
        <div class="p-3 bg-blue-50 border border-blue-200 rounded-xl"><div class="text-[10px] font-semibold uppercase text-blue-700">Emails Sent</div><strong class="text-base text-blue-800">${o.emails || 0}</strong></div>
        <div class="p-3 bg-emerald-50 border border-emerald-200 rounded-xl"><div class="text-[10px] font-semibold uppercase text-emerald-700">WhatsApp Logs</div><strong class="text-base text-emerald-800">${o.whatsapp || 0}</strong></div>
        <div class="p-3 bg-amber-50 border border-amber-200 rounded-xl"><div class="text-[10px] font-semibold uppercase text-amber-700">Queue Jobs</div><strong class="text-base text-amber-800">${o.jobs || 0}</strong></div>
      `;
    } else {
      overviewEl.classList.add('hidden');
    }
  }

  _cachedSysLogs = data.logs || [];
  if (!tbody) return;
  if (_cachedSysLogs.length === 0) {
    tbody.innerHTML = `<tr><td colspan="6" class="py-10 text-center text-slate-400">No log entries found for the selected tab & filters.</td></tr>`;
    return;
  }

  tbody.innerHTML = _cachedSysLogs.map((l, idx) => {
    const st = String(l.status || 'success').toLowerCase();
    const stBadge = (st === 'failed' || st === 'failure') ? 'status-failed' : (st === 'pending' ? 'status-pending' : 'status-active');
    const actorName = l.actorName || '';
    const actorUser = l.actorUsername || l.actor || 'system';
    const actorId = l.actorUserId || '';
    const actorLine = actorName
      ? `${escHtml(actorName)} <span class="font-mono text-[10px] text-slate-600">@${escHtml(actorUser)}</span>`
      : `<span class="font-mono">@${escHtml(actorUser)}</span>`;
    const idLine = actorId ? `<div class="text-[10px] font-mono text-slate-400">ID: ${escHtml(actorId)}</div>` : '';
    return `
      <tr class="hover:bg-slate-50">
        <td class="py-2 px-3 font-mono text-[10px] text-slate-500 whitespace-nowrap">${escHtml(l.timestamp)}${l.timezone ? `<div class="text-[9px] text-slate-400">${escHtml(l.timezone)}</div>` : ''}</td>
        <td class="py-2 px-3 font-semibold">${actorLine}${idLine}<div class="text-[10px] font-medium text-slate-500">${escHtml(String(l.actorRole || '').toUpperCase())} · ${escHtml(oxyfitBranchOrDefault(l.branchId))}</div></td>
        <td class="py-2 px-3 font-mono text-[10px] text-slate-700">${escHtml(l.category)}</td>
        <td class="py-2 px-3 text-slate-800">${escHtml(l.summary)}${l.entityId ? `<div class="text-[10px] font-mono text-slate-400">${escHtml(l.entityType || 'record')}: ${escHtml(l.entityId)}</div>` : ''}</td>
        <td class="py-2 px-3"><span class="status-badge ${stBadge}">${escHtml(st || 'success')}</span></td>
        <td class="py-2 px-3 text-right">
          <button type="button" onclick="inspectSystemLogEntry(${idx})" class="px-2 py-0.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded text-[10px] font-semibold">Inspect</button>
          <span class="font-mono text-[10px] text-slate-400 ml-1">${escHtml(l.ipAddress || '-')}</span>
        </td>
      </tr>
    `;
  }).join('');
};

window.inspectSystemLogEntry = function (idx) {
  const item = _cachedSysLogs[idx];
  if (!item) return;
  const actorUser = item.actorUsername || item.actor || 'system';
  const actorId = item.actorUserId || '—';
  const actorName = item.actorName || '—';
  showLightbox({
    title: `${item.category} (${String(item.status || '').toUpperCase()})`,
    message: `${item.summary}\n\nUsername: @${actorUser}\nUser ID: ${actorId}\nName: ${actorName}\nRole: ${item.actorRole || 'system'}\nTenant: ${item.institutionId || '—'} · Branch: ${item.branchId || oxyfitDefaultBranchId()}\nTime: ${item.timestamp}${item.timezone ? ' (' + item.timezone + ')' : ''}\nIP: ${item.ipAddress || '—'}\nDetails: ${item.details || '{}'}`,
    type: (item.status === 'failed' || item.status === 'failure') ? 'warning' : 'info'
  });
};

window.saveLogRetentionPolicy = async function (pruneNow = false) {
  if (!(isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole) || canUserAccessModule('audit_logs', 'manage'))) {
    showLightbox({ title: 'Not Permitted', message: 'You do not have permission to change log retention settings.', type: 'warning' });
    return;
  }
  const days = parseInt(document.getElementById('syslog-retention-days')?.value || '90', 10) || 90;
  if (pruneNow) {
    const ok = await showCustomConfirm({ title: 'Prune Expired Logs', message: `Remove email/WhatsApp/notification delivery logs older than ${days} days? Immutable compliance audit trail entries are preserved.`, confirmText: 'Prune Now', type: 'warning' });
    if (!ok) return;
  }
  const res = await apiFetch('/api/system-logs/retention', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ retentionDays: days, pruneNow })
  });
  const data = await res.json().catch(() => ({}));
  showToast(data.message || data.error || 'Retention policy updated.');
  if (pruneNow) loadSystemLogsTab(appState.activeLogsTab || 'overview');
};

window.exportSystemLogs = async function (format = 'csv') {
  const active = appState.activeLogsTab || 'overview';
  const params = new URLSearchParams({
    tab: active,
    format,
    q: document.getElementById('syslog-search')?.value.trim() || '',
    dateFrom: document.getElementById('syslog-date-from')?.value || '',
    dateTo: document.getElementById('syslog-date-to')?.value || '',
    user: document.getElementById('syslog-user-filter')?.value || 'all',
    branch: document.getElementById('syslog-branch-filter')?.value || 'all',
    status: document.getElementById('syslog-status-filter')?.value || 'all',
    institutionId: document.getElementById('syslog-inst-filter')?.value || ''
  });
  const res = await apiFetch(`/api/system-logs/export?${params.toString()}`);
  if (res.ok) {
    const blob = await res.blob();
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `${String(appState.config?.appTitle || 'OxyFit').replace(/[^A-Za-z0-9]+/g, '_')}_SystemLogs_${active}_${getTodayDateStr()}.${format === 'excel' ? 'xls' : format}`;
    a.click();
    showToast(`Exported system logs (${format.toUpperCase()}).`);
  } else {
    showToast('Export failed or access denied.');
  }
};

window.clearAllAdminLogs = async function () {
  const confirmed = await showCustomConfirm({
    title: 'Clear Activity — Deep System Clean',
    message: 'This permanently deletes ALL system logs: activity feed, audit trail, email delivery logs, WhatsApp logs and notification records for the selected scope. This action cannot be undone.',
    confirmText: 'Purge All Logs',
    type: 'error'
  });
  if (!confirmed) return;
  const instParam = isSuperAdminRole(appState.userRole) ? (document.getElementById('syslog-inst-filter')?.value || 'all') : (appState.activeInstitutionId || 'inst_default');
  const res = await apiFetch('/api/logs/clear', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ institutionId: instParam })
  });
  const data = await res.json().catch(() => ({}));
  if (res.ok && data.success) {
    appState.activityLogs = [];
    renderActivityLogsList();
    loadSystemLogsTab(appState.activeLogsTab || 'overview');
    showToast(data.message || 'All system logs permanently purged.');
  } else {
    showLightbox({ title: 'Clear Failed', message: data.error || 'Unable to clear activity logs.', type: 'error' });
  }
};

// ==========================================
// GLOBAL HEADER NOTIFICATION CENTER & INDIVIDUAL MODAL
// ==========================================
function setupGlobalNotificationsCenterHandlers() {
  document.getElementById('gnt-bulk-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const res = await apiFetch('/api/notifications/bulk', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        audience: document.getElementById('gnt-bulk-audience')?.value || 'all_students',
        branchId: document.getElementById('gnt-bulk-branch')?.value || 'all',
        channel: document.getElementById('gnt-bulk-channel')?.value || 'both',
        templateCode: 'announcement',
        subject: document.getElementById('gnt-bulk-subject')?.value.trim() || '',
        messageText: document.getElementById('gnt-bulk-message')?.value.trim() || ''
      })
    });
    const data = await res.json().catch(() => ({}));
    showLightbox({
      title: data.dispatched > 0 ? 'Bulk Notification Dispatched' : 'Bulk Broadcast Info',
      message: data.message || data.error || 'Completed.',
      type: data.success ? 'success' : 'warning'
    });
    await loadDatabase();
    loadGlobalNotificationsHistory();
  });

  document.getElementById('individual-notification-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const targetType = document.getElementById('ind-notif-target-type')?.value || 'student';
    const targetId = document.getElementById('ind-notif-target-id')?.value || '';
    const eventCode = document.getElementById('ind-notif-event')?.value || 'announcement';
    const channel = document.getElementById('ind-notif-channel')?.value || 'both';
    const recipientPhone = document.getElementById('ind-notif-phone')?.value.trim() || '';
    const recipientEmail = document.getElementById('ind-notif-email')?.value.trim() || '';
    const messageText = document.getElementById('ind-notif-message')?.value.trim() || '';

    const payload = {
      eventCode,
      templateCode: eventCode,
      channel,
      recipientPhone,
      recipientEmail,
      messageText
    };
    if (targetType === 'student') payload.studentId = targetId;
    else payload.userId = targetId;

    const res = await apiFetch('/api/notifications/send', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) closeSpecificModal('individual-notification-modal');
    showLightbox({
      title: res.ok && data.success ? 'Notification Dispatched' : 'Delivery Recorded as Failed',
      message: res.ok && data.success ? `WhatsApp: ${data.whatsappStatus} | Email: ${data.emailStatus}` : (data.error || 'WhatsApp or Email provider rejected delivery.'),
      type: res.ok && data.success ? 'success' : 'warning'
    });
    await loadDatabase();
  });
}

window.openGlobalNotificationsModal = function (defaultTab = 'history') {
  renderDynamicNotificationTagChips('gnt-dynamic-tags-bar', 'gnt-bulk-message');
  const bSel = document.getElementById('gnt-bulk-branch');
  if (bSel) {
    bSel.innerHTML = `<option value="all">All Permitted Branches</option>` + (appState.branches || []).map(b => `<option value="${escHtml(b.code || b.id)}">${escHtml(b.name)} (${escHtml(b.code || b.id)})</option>`).join('');
  }
  switchGlobalNotifTab(defaultTab === 'bulk' ? 'bulk' : 'history');
  loadGlobalNotificationsHistory();
  pushModalStack('global-notifications-modal');
};

window.openIndividualNotificationModal = function (targetType = 'student', targetId = '') {
  renderDynamicNotificationTagChips('ind-dynamic-tags-bar', 'ind-notif-message');
  if (targetType === 'user' && !isSuperAdminRole(appState.userRole)) {
    showLightbox({ title: 'Restricted Action', message: 'Sending direct notifications to portal users is not available for your account.', type: 'warning' });
    return;
  }
  const item = targetType === 'student'
    ? (appState.students || []).find(s => String(s.id) === String(targetId))
    : (appState.users || []).find(u => String(u.id) === String(targetId));
  if (!item) { showToast('Recipient not found.'); return; }
  document.getElementById('ind-notif-target-type').value = targetType;
  document.getElementById('ind-notif-target-id').value = item.id;
  const subEl = document.getElementById('ind-notif-subtitle');
  const nameEl = document.getElementById('ind-notif-target-name');
  const metaEl = document.getElementById('ind-notif-target-meta');
  if (subEl) subEl.textContent = targetType === 'student' ? 'Direct student/parent notification via WhatsApp & Email' : 'Direct staff/user notification via WhatsApp & Email';
  if (nameEl) nameEl.textContent = item.name || item.username || 'Recipient';
  if (metaEl) metaEl.textContent = targetType === 'student' ? `${item.studentId || ''} • Branch: ${item.branchId || oxyfitDefaultBranchId()}` : `@${item.username || ''} • Role: ${roleDisplayLabel(item.role || 'instructor')}`;
  document.getElementById('ind-notif-phone').value = item.phone || item.contactPhone || '';
  document.getElementById('ind-notif-email').value = item.email || item.contactEmail || '';
  document.getElementById('ind-notif-message').value = '';
  onIndividualEventPresetChange();
  pushModalStack('individual-notification-modal');
};

window.openQuickStudentNotification = function (studentId) {
  openIndividualNotificationModal('student', studentId);
};

window.switchGlobalNotifTab = function (tab) {
  const activeTab = tab === 'bulk' ? 'bulk' : 'history';
  ['history', 'bulk'].forEach(t => {
    const btn = document.getElementById(`gnt-tab-${t}`);
    if (btn) btn.className = `px-3.5 py-1.5 rounded-lg ${t === activeTab ? 'bg-slate-900 text-white' : 'bg-white text-slate-700 hover:bg-slate-200'}`;
  });
  document.getElementById('gnt-sec-history')?.classList.toggle('hidden', activeTab !== 'history');
  document.getElementById('gnt-bulk-form')?.classList.toggle('hidden', activeTab !== 'bulk');
};

window.loadGlobalNotificationsHistory = async function () {
  const st = document.getElementById('gnt-filter-status')?.value || 'all';
  const ch = document.getElementById('gnt-filter-channel')?.value || 'all';
  const ev = document.getElementById('gnt-filter-event')?.value || 'all';
  const params = new URLSearchParams({
    status: st === 'unread' ? 'all' : st,
    channel: ch,
    eventCode: ev,
    unreadOnly: st === 'unread' ? '1' : ''
  });
  const res = await apiFetch(`/api/notifications?${params.toString()}`);
  const data = await res.json().catch(() => ({}));
  const list = data.notifications || [];
  if (res.ok && data.success) {
    appState.notifications = list;
  }
  const container = document.getElementById('gnt-history-list');
  if (!container) return;
  if (list.length === 0) {
    container.innerHTML = `<div class="py-12 text-center text-slate-400">No notifications matching filters.</div>`;
    return;
  }
  container.innerHTML = list.map(n => {
    const isUnread = !n.isRead || String(n.isRead) === '0';
    return `
      <div class="p-3.5 rounded-xl border ${isUnread ? 'bg-red-50/40 border-red-200' : 'bg-slate-50 border-slate-200'} flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div class="space-y-1 min-w-0">
          <div class="flex items-center gap-2 flex-wrap">
            ${isUnread ? `<span class="w-2 h-2 rounded-full bg-red-600 shrink-0"></span>` : ''}
            <strong class="text-slate-900">${escHtml(n.recipientName || 'Recipient')}</strong>
            <span class="px-2 py-0.5 bg-white border border-slate-200 rounded-full text-[10px] font-mono text-slate-600">${escHtml(n.eventCode)}</span>
            <span class="status-badge status-${escHtml(n.whatsappStatus)}">WA: ${escHtml(n.whatsappStatus)}</span>
            <span class="status-badge status-${escHtml(n.emailStatus)}">Email: ${escHtml(n.emailStatus)}</span>
          </div>
          <div class="text-[11px] text-slate-700">${escHtml(n.messageText || n.subject || '')}</div>
          ${n.lastError ? `<div class="text-[10px] text-red-600 font-semibold">${escHtml(n.lastError)}</div>` : ''}
          <div class="text-[10px] text-slate-400 font-mono">${escHtml(n.createdAt)} • Branch: ${escHtml(oxyfitBranchOrDefault(n.branchId))}</div>
        </div>
        <div class="flex items-center gap-1.5 shrink-0">
          <button type="button" onclick="toggleNotificationRead('${escHtmlJs(n.id)}', ${isUnread ? 'true' : 'false'})" class="px-2.5 py-1 bg-white border border-slate-200 hover:bg-slate-100 rounded-lg text-[10px] font-semibold">
            ${isUnread ? 'Mark Read' : 'Mark Unread'}
          </button>
          ${(n.whatsappStatus === 'failed' || n.emailStatus === 'failed') ? `<button type="button" onclick="retryNotification('${escHtmlJs(n.id)}').then(() => loadGlobalNotificationsHistory())" class="px-2.5 py-1 bg-blue-50 text-blue-700 rounded-lg text-[10px] font-semibold">Retry</button>` : ''}
        </div>
      </div>
    `;
  }).join('');
};

window.toggleNotificationRead = async function (id, markAsRead) {
  if (window._notifToggleBusy) return;
  window._notifToggleBusy = true;
  try {
    const res = await apiFetch('/api/notifications/mark-read', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id, isRead: Boolean(markAsRead) })
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || data.success === false) {
      showLightbox({ title: 'Notification Update Failed', message: data.error || 'Unable to update notification state.', type: 'error' });
      return;
    }
    loadGlobalNotificationsHistory();
  } catch (err) {
    showLightbox({ title: 'Notification Update Failed', message: 'Network error — notification state was not changed.', type: 'error' });
  } finally {
    window._notifToggleBusy = false;
  }
};

window.markAllNotificationsRead = async function () {
  if (window._notifToggleBusy) return;
  window._notifToggleBusy = true;
  try {
    const res = await apiFetch('/api/notifications/mark-read', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ markAll: true })
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || data.success === false) {
      showLightbox({ title: 'Notification Update Failed', message: data.error || 'Unable to mark notifications as read.', type: 'error' });
      return;
    }
    (appState.notifications || []).forEach(n => n.isRead = 1);
    (appState.activityLogs || []).forEach(l => l.isRead = true);
    loadGlobalNotificationsHistory();
    showToast('All notifications marked as read.');
  } catch (err) {
    showLightbox({ title: 'Notification Update Failed', message: 'Network error — notifications were not marked as read.', type: 'error' });
  } finally {
    window._notifToggleBusy = false;
  }
};

window.onIndividualEventPresetChange = function () {
  const ev = document.getElementById('ind-notif-event')?.value || 'announcement';
  const msgEl = document.getElementById('ind-notif-message');
  if (!msgEl) return;
  const defaults = {
    fee_overdue: 'Friendly reminder: please clear your pending tuition fee balance at the earliest.',
    admission_approved: 'Congratulations! Your admission application status has been updated to APPROVED.',
    attendance_absent: 'Attendance update: you were marked absent in today’s session.',
    exam_notification: 'Reminder: The upcoming examination schedule has been published.',
    announcement: ''
  };
  if (!msgEl.value.trim() || Object.values(defaults).includes(msgEl.value.trim())) {
    msgEl.value = defaults[ev] || '';
  }
};

// ==========================================
// FORMS, STUDENT REGISTRATION, PAYMENTS & EMAILS
// ==========================================
const LEGACY_BELT_LEVELS = ['White Belt', 'Yellow Belt', 'Orange Belt', 'Green Belt', 'Blue Belt', 'Purple Belt', 'Brown Belt', 'Black Belt'];

function getMemberLevelOptions() {
  const opts = appState.terminology?.level_options;
  return Array.isArray(opts) && opts.length ? opts.map(String) : LEGACY_BELT_LEVELS;
}

function ensureSelectOption(sel, value) {
  if (!sel || !value) return;
  if (![...sel.options].some(o => o.value === value)) sel.add(new Option(value, value));
}

/** Registration plan prices come from the organisation's configured fees. */
function populateRegistrationPlans() {
  const sel = document.getElementById('new-student-plan');
  if (!sel) return;
  const cfg = appState.config || {};
  const plans = [['monthlyFee', 'Monthly', 1], ['quarterlyFee', 'Quarterly', 3], ['halfYearlyFee', 'Half-Yearly', 6], ['yearlyFee', 'Yearly', 12]]
    .map(([key, label, months]) => [label, parseFloat(cfg[key]) || 0, months])
    .filter(([, fee]) => fee > 0);
  const idx = Math.max(0, sel.selectedIndex);
  sel.innerHTML = plans.length
    ? plans.map(([label, fee, months]) => `<option value="${fee}" data-plan="${escHtml(label)}" data-months="${months}">${escHtml(label)} Plan (${formatMoney(fee)})</option>`).join('')
    : '<option value="0" data-plan="Monthly" data-months="1">No plans configured</option>';
  sel.selectedIndex = Math.min(idx, Math.max(0, plans.length - 1));
  if (typeof window.updateRegCalc === 'function') window.updateRegCalc();
}

/** Rebuild level / belt dropdowns from the business category, keeping any value already in use. */
function populateMemberLevelSelects() {
  const levels = getMemberLevelOptions();
  const inUse = (appState.students || []).map(s => s.belt).filter(Boolean);
  ['attendance-belt-filter', 'dir-belt-filter'].forEach(id => {
    const sel = document.getElementById(id);
    if (!sel) return;
    const current = sel.value;
    [...sel.options].filter(o => o.value !== 'all').forEach(o => o.remove());
    [...new Set([...levels, ...inUse])].forEach(v => sel.add(new Option(v, v)));
    sel.value = [...sel.options].some(o => o.value === current) ? current : 'all';
  });
  ['new-student-belt', 'edit-student-belt'].forEach(id => {
    const sel = document.getElementById(id);
    if (!sel) return;
    const current = sel.value;
    sel.innerHTML = '';
    levels.forEach(v => sel.add(new Option(v, v)));
    if (current && id === 'edit-student-belt') ensureSelectOption(sel, current);
    sel.value = levels.includes(current) || id === 'edit-student-belt' && current ? current : levels[0];
  });
}

function getBeltClass(belt) {
  const map = { 'White Belt': 'belt-white', 'Yellow Belt': 'belt-yellow', 'Orange Belt': 'belt-orange', 'Green Belt': 'belt-green', 'Blue Belt': 'belt-blue', 'Purple Belt': 'belt-purple', 'Brown Belt': 'belt-brown', 'Black Belt': 'belt-black' };
  return map[belt] || 'belt-white';
}

function renderEmptyStateRow(colSpan, icon, title, message) {
  return `<tr><td colspan="${colSpan}" class="py-12 text-center text-slate-400"><span class="material-symbols-outlined text-4xl text-slate-300 block mb-1">${icon}</span><div class="font-extrabold text-sm text-slate-700">${escHtml(title)}</div><p class="text-xs">${escHtml(message)}</p></td></tr>`;
}

function setupPhotoUploader() {
  document.getElementById('new-student-photo-file')?.addEventListener('change', (e) => {
    const file = e.target.files[0];
    if (!file || file.size > 5 * 1024 * 1024) return;
    const reader = new FileReader();
    reader.onload = (ev) => { currentPhotoBase64 = ev.target.result; document.getElementById('photo-preview-img').src = currentPhotoBase64; };
    reader.readAsDataURL(file);
  });
  document.getElementById('new-student-photo-url')?.addEventListener('input', (e) => {
    currentPhotoBase64 = e.target.value.trim();
    if (currentPhotoBase64) document.getElementById('photo-preview-img').src = currentPhotoBase64;
  });
}

function setupBrandingUploaders() {
  const form = document.getElementById('admin-config-form');
  if (!form) return;

  const BRANDING_FALLBACKS = {
    'cfg-logo-url': 'assets/oxyfit-logo.png',
    'cfg-favicon-url': '',
    'cfg-app-icon': '',
    'cfg-login-background-url': '',
    'cfg-sidebar-logo-url': '',
    'cfg-login-logo-url': '',
    'cfg-mobile-logo-url': '',
    'cfg-idcard-logo-url': '',
    'cfg-banner-image-url': ''
  };

  const refreshPreview = (targetId, previewId) => {
    const input = document.getElementById(targetId);
    const img = document.getElementById(previewId);
    if (!img) return;
    const cfg = appState.config || {};
    let src = (input ? String(input.value || '').trim() : '');
    if (!src) {
      const coreLogo = cfg.logoUrl || DEFAULT_LOGO;
      const appIcon = cfg.appIcon || coreLogo;
      if (targetId === 'cfg-logo-url') src = coreLogo;
      else if (targetId === 'cfg-favicon-url') src = cfg.faviconUrl || coreLogo;
      else if (targetId === 'cfg-app-icon') src = appIcon;
      else if (targetId === 'cfg-sidebar-logo-url') src = appIcon;
      else if (targetId === 'cfg-login-logo-url') src = appIcon;
      else if (targetId === 'cfg-mobile-logo-url') src = appIcon;
      else if (targetId === 'cfg-idcard-logo-url') src = coreLogo;
      else src = BRANDING_FALLBACKS[targetId] || '';
    }
    if (src) {
      img.src = src;
      img.style.visibility = 'visible';
    } else {
      img.removeAttribute('src');
      img.style.visibility = 'hidden';
    }
  };

  const refreshAllPreviews = () => {
    form.querySelectorAll('.brand-upload-input').forEach(inp => {
      refreshPreview(inp.dataset.brandTarget, inp.dataset.brandPreview);
    });
  };
  window.refreshBrandingPreviews = refreshAllPreviews;
  refreshAllPreviews();

  form.querySelectorAll('.brand-upload-input').forEach(input => {
    input.addEventListener('change', async (e) => {
      const file = input.files && input.files[0];
      if (!file) return;
      const targetId = input.dataset.brandTarget;
      const previewId = input.dataset.brandPreview;
      const kind = input.dataset.brandKind;
      const allowed = ['image/png', 'image/jpeg', 'image/webp'];
      if (!allowed.includes(file.type)) {
        showToast('Only PNG, JPG or WebP images are allowed.');
        input.value = '';
        return;
      }
      if (file.size > 5 * 1024 * 1024) {
        showToast('Image is too large. Maximum size is 5MB.');
        input.value = '';
        return;
      }
      try {
        const dataUri = await new Promise((resolve, reject) => {
          const reader = new FileReader();
          reader.onload = (ev) => resolve(ev.target.result);
          reader.onerror = () => reject(new Error('Could not read file'));
          reader.readAsDataURL(file);
        });
        const res = await apiFetch('/api/admin/branding/upload', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ dataUri, kind })
        });
        const data = await res.json().catch(() => null);
        if (!res.ok || !data || !data.success) {
          throw new Error((data && data.error) || 'Upload failed');
        }
        const target = document.getElementById(targetId);
        if (target) target.value = data.url;
        form.dataset.dirty = '1';
        refreshPreview(targetId, previewId);
        showToast(data.message || 'Image uploaded. Save branding settings to apply.');
      } catch (err) {
        showToast(err.message || 'Upload failed. Please try again.');
      } finally {
        input.value = '';
      }
    });
  });

  form.querySelectorAll('[data-brand-reset]').forEach(btn => {
    btn.addEventListener('click', () => {
      const targetId = btn.dataset.brandReset;
      const previewId = btn.dataset.brandPreview;
      const target = document.getElementById(targetId);
      if (target) target.value = '';
      form.dataset.dirty = '1';
      refreshPreview(targetId, previewId);
    });
  });

  // Refresh preview when URL is typed manually (only while the form is dirty/being edited).
  form.addEventListener('input', (e) => {
    const t = e.target;
    if (t && t.id && form.querySelector(`.brand-upload-input[data-brand-target="${t.id}"]`)) {
      const inp = form.querySelector(`.brand-upload-input[data-brand-target="${t.id}"]`);
      refreshPreview(t.id, inp.dataset.brandPreview);
    }
  });
}

function refreshNewStudentBranchOptions() {
  const sel = document.getElementById('new-student-branch');
  if (!sel) return;
  const permitted = getPermittedBranches();
  const list = permitted.length ? permitted : (appState.branches || []);
  sel.innerHTML = `<option value="">-- Choose ${escHtml(tTerm('branch', 'Branch'))} --</option>` + list.map(b => {
    const code = b.code || b.id;
    return `<option value="${escHtml(code)}">${escHtml(b.name)} (${escHtml(code)})</option>`;
  }).join('');
  // Pre-select the active branch when a specific permitted branch is active.
  const active = String(appState.activeBranchId || '');
  if (active && active !== 'all' && Array.from(sel.options).some(o => o.value === active)) {
    sel.value = active;
  }
}

function setupFormsAndCalculators() {
  document.querySelectorAll('.open-add-student-modal').forEach(b => b.addEventListener('click', () => {
    refreshNewStudentBranchOptions();
    populateRegistrationPlans();
    if (typeof window.updateRegCalc === 'function') window.updateRegCalc();
    pushModalStack('add-student-modal');
  }));
  document.getElementById('close-add-student-modal')?.addEventListener('click', () => closeSpecificModal('add-student-modal'));
  document.querySelectorAll('.open-record-payment-modal').forEach(b => b.addEventListener('click', () => { populatePaymentStudentDropdown(); pushModalStack('record-payment-modal'); }));
  document.getElementById('close-record-payment-modal')?.addEventListener('click', () => closeSpecificModal('record-payment-modal'));
  document.getElementById('close-receipt-modal')?.addEventListener('click', () => closeSpecificModal('payment-receipt-modal'));
  document.getElementById('close-edit-student-modal')?.addEventListener('click', () => closeSpecificModal('edit-student-modal'));
  document.getElementById('btn-cancel-edit-student')?.addEventListener('click', () => closeSpecificModal('edit-student-modal'));

  const planSel = document.getElementById('new-student-plan');
  const discIn = document.getElementById('new-student-discount');
  const unifChk = document.getElementById('new-student-uniform-check');
  const updateRegCalc = () => {
    const plan = parseInt(planSel?.value || orgMonthlyFee(), 10) || 0;
    const disc = Math.min(plan, Math.max(0, parseInt(discIn?.value || 0, 10) || 0));
    const reg = parseInt(appState.config.regFee || 0, 10) || 0;
    const kitFee = parseInt(appState.config.uniformFee || 0, 10) || 0;
    const unif = unifChk?.checked ? kitFee : 0;
    document.getElementById('new-student-kit-row')?.classList.toggle('hidden', kitFee <= 0);
    document.getElementById('calc-uniform-row')?.classList.toggle('hidden', unif <= 0);
    const setT = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
    setT('calc-kit-label', `+ ${formatMoney(kitFee)}`);
    setT('calc-kit', `+ ${formatMoney(unif)}`);
    setT('calc-reg-display', formatMoney(reg));
    setT('calc-orig', formatMoney(plan));
    setT('calc-disc', `- ${formatMoney(disc)}`);
    setT('calc-final', formatMoney(plan + reg + unif - disc));
  };
  window.updateRegCalc = updateRegCalc;
  planSel?.addEventListener('change', updateRegCalc);
  discIn?.addEventListener('input', updateRegCalc);
  unifChk?.addEventListener('change', updateRegCalc);

  document.getElementById('add-student-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const branchId = document.getElementById('new-student-branch').value;
    if (!branchId) { showLightbox({ title: 'Branch Required', message: 'Please select a branch.', type: 'warning' }); return; }
    const admDate = document.getElementById('new-student-join-date')?.value || '';
    if (!isValidYmdDate(admDate)) { showLightbox({ title: 'Admission Date Required', message: 'Please select a valid admission date.', type: 'warning' }); return; }
    const emailVal = document.getElementById('new-student-contact-email').value.trim();
    if (emailVal && !isValidEmailAddress(emailVal)) {
      showLightbox({ title: 'Invalid Email', message: 'Please enter a valid email address.', type: 'warning' });
      return;
    }
    const plan = parseInt(planSel?.value || orgMonthlyFee(), 10);
    const disc = Math.max(0, parseInt(discIn?.value || 0, 10) || 0);
    const reg = parseInt(appState.config.regFee || 0, 10);
    const unif = unifChk?.checked ? parseInt(appState.config.uniformFee || 0, 10) : 0;
    const total = plan + reg + unif - disc;

    const res = await apiFetch('/api/students', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        branchId,
        joinDate: document.getElementById('new-student-join-date')?.value || getTodayDateStr(),
        firstName: document.getElementById('new-student-first-name').value.trim(),
        middleName: document.getElementById('new-student-middle-name').value.trim(),
        lastName: document.getElementById('new-student-last-name').value.trim(),
        belt: document.getElementById('new-student-belt').value,
        gender: document.getElementById('new-student-gender').value,
        dob: document.getElementById('new-student-dob').value,
        address: document.getElementById('new-student-address').value.trim(),
        city: document.getElementById('new-student-city').value.trim(),
        state: document.getElementById('new-student-state').value.trim(),
        pincode: document.getElementById('new-student-pincode').value.trim(),
        phone: document.getElementById('new-student-contact-phone').value.trim(),
        email: emailVal,
        emergName: document.getElementById('new-student-emerg-name').value.trim(),
        emergPhone: document.getElementById('new-student-emerg-phone').value.trim(),
        avatar: currentPhotoBase64 || DEFAULT_AVATAR,
        membershipPlan: planSel?.selectedOptions?.[0]?.dataset.plan || 'Monthly',
        monthlyFee: Math.round((plan / Math.max(1, parseInt(planSel?.selectedOptions?.[0]?.dataset.months || '1', 10))) * 100) / 100,
        origAmount: plan + reg + unif,
        discount: disc,
        initialFeePaid: total
      })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      closeSpecificModal('add-student-modal');
      e.target.reset();
      const newAdmInput = document.getElementById('new-student-join-date');
      if (newAdmInput) newAdmInput.value = getTodayDateStr();
      currentPhotoBase64 = '';
      await loadDatabase();
      await renderAllViews();
      showLightbox({ title: 'Member Registered', message: data.message, type: 'success' });
    } else {
      showLightbox({ title: 'Error', message: data.error || 'Registration failed.', type: 'error' });
    }
  });

  document.getElementById('edit-student-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const editAdmDate = document.getElementById('edit-student-join-date')?.value || '';
    if (!isValidYmdDate(editAdmDate)) { showLightbox({ title: 'Admission Date Required', message: 'Please select a valid admission date.', type: 'warning' }); return; }
    const editEmail = document.getElementById('edit-student-email').value.trim();
    if (editEmail && !isValidEmailAddress(editEmail)) {
      showLightbox({ title: 'Invalid Email', message: 'Please enter a valid email address.', type: 'warning' });
      return;
    }
    const res = await apiFetch('/api/students', {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        id: document.getElementById('edit-student-id-hidden').value,
        name: document.getElementById('edit-student-name').value.trim(),
        gender: document.getElementById('edit-student-gender').value,
        dob: document.getElementById('edit-student-dob').value,
        joinDate: editAdmDate,
        admissionDate: editAdmDate,
        belt: document.getElementById('edit-student-belt').value,
        phone: document.getElementById('edit-student-phone').value.trim(),
        email: editEmail,
        emergName: document.getElementById('edit-student-emerg-name').value.trim(),
        emergPhone: document.getElementById('edit-student-emerg-phone').value.trim(),
        address: document.getElementById('edit-student-address').value.trim(),
        city: document.getElementById('edit-student-city').value.trim(),
        state: document.getElementById('edit-student-state').value.trim(),
        pincode: document.getElementById('edit-student-pincode').value.trim(),
        monthlyFee: parseFloat(document.getElementById('edit-student-monthly-fee').value || 0),
        accountStatus: document.getElementById('edit-student-status').value,
        branchId: document.getElementById('edit-student-branch').value,
        avatar: document.getElementById('edit-student-avatar').value.trim()
      })
    });
    const data = await res.json();
    if (res.ok) {
      closeSpecificModal('edit-student-modal');
      await loadDatabase();
      await renderAllViews();
      showToast('Member profile updated.');
    } else {
      showLightbox({ title: 'Update Failed', message: data.error || 'Could not update student profile.', type: 'error' });
    }
  });

  const payOrig = document.getElementById('pay-orig-amount');
  const payDisc = document.getElementById('pay-discount-amount');
  const updatePayCalc = () => {
    const o = Math.max(0, parseFloat(payOrig?.value || 0));
    const d = Math.min(o, Math.max(0, parseFloat(payDisc?.value || 0)));
    document.getElementById('pay-final-amount').textContent = `${formatMoney((o - d))}`;
  };
  payOrig?.addEventListener('input', updatePayCalc);
  payDisc?.addEventListener('input', updatePayCalc);

  document.getElementById('record-payment-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const selVal = document.getElementById('pay-student-selected-id')?.value || document.getElementById('pay-student-select')?.value;
    const student = (appState.students || []).find(s => String(s.id) === String(selVal) || String(s.studentId) === String(selVal));
    if (!student) { showToast('Please select a member.'); return; }

    const res = await apiFetch('/api/financials', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        studentId: student.studentId,
        studentName: student.name,
        branchId: student.branchId || oxyfitDefaultBranchId(),
        feeType: document.getElementById('pay-fee-type').value,
        origAmount: parseFloat(payOrig.value || 0),
        discount: parseFloat(payDisc.value || 0),
        paymentMethod: document.getElementById('pay-method').value,
        transactionRef: document.getElementById('pay-txn-ref').value.trim()
      })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      closeSpecificModal('record-payment-modal');
      e.target.reset();
      await loadDatabase();
      await renderAllViews();
      showToast(data.message);
      if (data.invoice) openReceiptModal(data.invoice.id);
    } else {
      showLightbox({ title: 'Payment Error', message: data.error || 'Failed to record payment.', type: 'error' });
    }
  });
}

function setupAdminSettingsForms() {
  // Track unsaved edits in the Branding form so background re-renders / tab switches never
  // reset what the Root administrator is typing.
  const adminCfgForm = document.getElementById('admin-config-form');
  if (adminCfgForm) {
    const markDirty = () => { adminCfgForm.dataset.dirty = '1'; };
    adminCfgForm.addEventListener('input', markDirty);
    adminCfgForm.addEventListener('change', markDirty);
  }
  // Track unsaved edits in the dedicated OIDC / Google Sign-In form separately.
  const adminOidcForm = document.getElementById('admin-oidc-form');
  if (adminOidcForm) {
    const markOidcDirty = () => { adminOidcForm.dataset.dirty = '1'; };
    adminOidcForm.addEventListener('input', markOidcDirty);
    adminOidcForm.addEventListener('change', markOidcDirty);
  }
  document.addEventListener('submit', async (e) => {
    const form = e.target;
    if (!form) return;

    if (form.id === 'add-staff-form' || form.id === 'admin-create-user-form') {
      e.preventDefault();
      const isAdd = form.id === 'add-staff-form';
      const emailVal = form.querySelector(isAdd ? '#new-staff-email' : '#usr-email').value.trim();
      if (emailVal && !isValidEmailAddress(emailVal)) {
        showLightbox({ title: 'Invalid Email', message: 'Please enter a valid email address.', type: 'warning' });
        return;
      }
      const payload = {
        name: form.querySelector(isAdd ? '#new-staff-name' : '#usr-name').value.trim(),
        username: form.querySelector(isAdd ? '#new-staff-username' : '#usr-username').value.trim(),
        email: emailVal,
        phone: form.querySelector('#new-staff-phone')?.value.trim() || '',
        password: form.querySelector(isAdd ? '#new-staff-password' : '#usr-password').value,
        role: form.querySelector(isAdd ? '#new-staff-role' : '#usr-role').value,
        institutionId: isSuperAdminRole(appState.userRole) ? (document.getElementById('usr-institution')?.value || appState.activeInstitutionId) : appState.activeInstitutionId,
        branchId: form.querySelector(isAdd ? '#new-staff-branch' : '#usr-branch')?.value || oxyfitDefaultBranchId(),
        designation: form.querySelector('#new-staff-designation')?.value.trim() || '',
        department: form.querySelector('#new-staff-department')?.value.trim() || 'Operations',
        joiningDate: form.querySelector('#new-staff-joining')?.value || getTodayDateStr(),
        monthlySalary: parseFloat(form.querySelector('#new-staff-salary')?.value || 0)
      };
      const res = await apiFetch('/api/staff', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
      const data = await res.json();
      if (res.ok && data.success) {
        form.reset();
        if (isAdd) closeAddStaffModal();
        else closeSpecificModal('create-user-modal');
        await loadDatabase();
        renderManagerUsers();
        renderAdminUsersTable();
        showLightbox({ title: 'User Created', message: data.message, type: 'success' });
      } else {
        showLightbox({ title: 'Error', message: data.error || 'Failed to create user.', type: 'error' });
      }
    }

    if (form.id === 'admin-config-form') {
      e.preventDefault();
      if (!isSuperAdminRole(appState.userRole)) {
        showLightbox({ title: 'Restricted', message: 'Branding & Application Configuration is not available for your account.', type: 'warning' });
        return;
      }
      const v = (id) => document.getElementById(id)?.value.trim() || '';
      const cfg = {
        appTitle: v('cfg-app-title'),
        appSubtitle: v('cfg-app-subtitle'),
        logoUrl: v('cfg-logo-url'),
        faviconUrl: v('cfg-favicon-url'),
        appIcon: v('cfg-app-icon'),
        primaryColor: v('cfg-primary-color') || '#d90429',
        footerText: v('cfg-footer-text'),
        footerLink: v('cfg-footer-link'),
        supportUrl: v('cfg-support-url'),
        privacyUrl: v('cfg-privacy-url'),
        termsUrl: v('cfg-terms-url'),
        loginBackgroundUrl: v('cfg-login-background-url'),
        legalContent: document.getElementById('cfg-legal-content')?.value || '',
        receiptHeader: v('cfg-receipt-header'),
        whatsappSignature: v('cfg-wa-signature'),
        contactPhone: v('cfg-contact-phone'),
        contactEmail: v('cfg-contact-email')
      };
      // Per-area branding controls (Section Branding & Visibility, root-only)
      const chk = (id) => (document.getElementById(id)?.checked ? 'true' : 'false');
      cfg.sidebarShowLogo = chk('cfg-sidebar-show-logo');
      cfg.sidebarShowTitle = chk('cfg-sidebar-show-title');
      cfg.sidebarShowSubtitle = chk('cfg-sidebar-show-subtitle');
      cfg.sidebarLogoIconOnly = chk('cfg-sidebar-logo-icon-only');
      cfg.sidebarLogoUrl = v('cfg-sidebar-logo-url');
      cfg.sidebarTitle = v('cfg-sidebar-title');
      cfg.sidebarSubtitle = v('cfg-sidebar-subtitle');
      cfg.loginShowLogo = chk('cfg-login-show-logo');
      cfg.loginShowTitle = chk('cfg-login-show-title');
      cfg.loginShowSubtitle = chk('cfg-login-show-subtitle');
      cfg.loginShowVersion = chk('cfg-login-show-version');
      cfg.loginLogoIconOnly = chk('cfg-login-logo-icon-only');
      cfg.loginLogoUrl = v('cfg-login-logo-url');
      cfg.loginTitle = v('cfg-login-title');
      cfg.loginSubtitle = v('cfg-login-subtitle');
      cfg.mobileShowLogo = chk('cfg-mobile-show-logo');
      cfg.mobileShowTitle = chk('cfg-mobile-show-title');
      cfg.mobileLogoIconOnly = chk('cfg-mobile-logo-icon-only');
      cfg.mobileLogoUrl = v('cfg-mobile-logo-url');
      cfg.mobileTitle = v('cfg-mobile-title');
      cfg.idCardShowLogo = chk('cfg-idcard-show-logo');
      cfg.idCardShowTitle = chk('cfg-idcard-show-title');
      cfg.idCardShowBranch = chk('cfg-idcard-show-branch');
      cfg.idCardShowContact = chk('cfg-idcard-show-contact');
      cfg.idCardShowQr = chk('cfg-idcard-show-qr');
      cfg.idCardLogoIconOnly = chk('cfg-idcard-logo-icon-only');
      cfg.idCardLogoUrl = v('cfg-idcard-logo-url');
      cfg.idCardTitle = v('cfg-idcard-title');
      cfg.idCardContactPhone = v('cfg-idcard-contact-phone');
      cfg.idCardContactEmail = v('cfg-idcard-contact-email');
      cfg.idCardFooterNote = v('cfg-idcard-footer-note');
      cfg.mainBannerConfig = {
        enabled: !!document.getElementById('cfg-banner-enabled')?.checked,
        imageUrl: v('cfg-banner-image-url'),
        alt: v('cfg-banner-alt'),
        linkUrl: v('cfg-banner-link-url'),
        heading: v('cfg-banner-heading'),
        body: v('cfg-banner-body')
      };
      cfg.instagramGalleryConfig = {
        enabled: !!document.getElementById('cfg-gallery-enabled')?.checked,
        profileUrl: v('cfg-gallery-profile-url'),
        title: v('cfg-gallery-title'),
        subtitle: v('cfg-gallery-subtitle'),
        items: (window.__galleryItems || []).map(it => ({
          url: String(it.url || '').trim(),
          imageUrl: String(it.imageUrl || '').trim(),
          caption: String(it.caption || '').trim(),
          alt: String(it.alt || '').trim()
        })).filter(it => it.url)
      };
      // Google/OIDC settings live in the dedicated OIDC panel and are saved via #admin-oidc-form.

      const res = await apiFetch('/api/admin/config', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(cfg) });
      const data = await res.json().catch(() => ({}));
      if (res.ok && data.success !== false) {
        Object.assign(appState.config, cfg);
        form.dataset.dirty = '0';
        updateDynamicBrandingUI();
        syncLoginBeltExamLinkVisibility();
        showToast('Branding configuration saved.');
      } else {
        showLightbox({ title: 'Configuration Error', message: data.error || `Failed to save configuration (HTTP ${res.status}).`, type: 'error' });
      }
    }

    if (form.id === 'admin-oidc-form') {
      e.preventDefault();
      if (!isSuperAdminRole(appState.userRole)) {
        showLightbox({ title: 'Restricted', message: 'OIDC / Google Sign-In configuration is not available for your account.', type: 'warning' });
        return;
      }
      const v = (id) => document.getElementById(id)?.value.trim() || '';
      const cfg = {
        googleOAuthEnabled: document.getElementById('cfg-google-oauth-enabled')?.checked ? 'true' : 'false',
        googleClientId: v('cfg-google-client-id')
      };
      const secretVal = document.getElementById('cfg-google-client-secret')?.value.trim() || '';
      // Masked value ('••••••••') or empty = keep the currently stored secret; a new value replaces it.
      if (secretVal && secretVal !== '••••••••') cfg.googleClientSecret = secretVal;

      const res = await apiFetch('/api/admin/config', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(cfg) });
      const data = await res.json().catch(() => ({}));

      const oidcBody = {
        enabled: !!document.getElementById('cfg-oidc-enabled')?.checked,
        issuer: v('cfg-oidc-issuer'),
        clientId: v('cfg-oidc-client-id'),
        providerLabel: v('cfg-oidc-label') || 'OpenID Connect',
        scopes: v('cfg-oidc-scopes') || 'openid email profile',
        confirmPassword: document.getElementById('cfg-oidc-confirm-password')?.value || ''
      };
      const oidcSecret = document.getElementById('cfg-oidc-client-secret')?.value.trim() || '';
      if (oidcSecret && oidcSecret !== '••••••••') oidcBody.clientSecret = oidcSecret;
      const oidcRes = await apiFetch('/api/admin/oidc-config', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(oidcBody)
      });
      const oidcData = await oidcRes.json().catch(() => ({}));

      if (res.ok && data.success !== false && oidcRes.ok && oidcData.success !== false) {
        Object.assign(appState.config, cfg);
        if (secretVal && secretVal !== '••••••••') appState.config.googleClientSecret = '••••••••';
        else if (secretVal === '') appState.config.googleClientSecret = '';
        form.dataset.dirty = '0';
        const confirmEl = document.getElementById('cfg-oidc-confirm-password');
        if (confirmEl) confirmEl.value = '';
        updateDynamicBrandingUI();
        showToast('OIDC configuration saved.');
      } else {
        const err = data.error || oidcData.error || `Failed to save OIDC configuration (HTTP ${res.status}/${oidcRes.status}).`;
        showLightbox({ title: 'Configuration Error', message: err, type: 'error' });
      }
      return;
    }

    if (form.id === 'admin-smtp-config-form') {
      e.preventDefault();
      const v = (id) => document.getElementById(id)?.value.trim() || '';
      // The password field is pre-filled with the '••••••••' mask (GET /api/data).
      // Send '' (or a real new value) so the backend "keep existing" rule applies
      // cleanly instead of storing the literal mask string.
      const smtpPassRaw = document.getElementById('smtp-pass')?.value || '';
      const smtp = {
        host: v('smtp-host'),
        port: v('smtp-port'),
        encryption: document.getElementById('smtp-encryption')?.value || 'tls',
        username: v('smtp-user'),
        password: (smtpPassRaw === '••••••••' || smtpPassRaw === '********') ? '' : smtpPassRaw,
        fromName: v('smtp-from-name'),
        fromEmail: v('smtp-from-email'),
        isDefault: true
      };
      if (!smtp.host) {
        showLightbox({ title: 'SMTP Missing', message: 'Please provide the SMTP host before saving.', type: 'warning' });
        return;
      }
      if (isSuperAdminRole(appState.userRole)) {
        // Root: persist through the global config pipeline (encrypts the password server-side)
        const res = await apiFetch('/api/admin/config', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ smtp }) });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
          showLightbox({ title: 'SMTP Error', message: data.error || `Failed to save SMTP profile (HTTP ${res.status}).`, type: 'error' });
          return;
        }
      } else {
        // Staff: save a tenant SMTP profile
        const res = await apiFetch('/api/smtp-profiles', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ...smtp, id: 'default', name: smtp.host }) });
        if (!res.ok) {
          const data = await res.json().catch(() => ({}));
          showLightbox({ title: 'SMTP Error', message: data.error || `Failed to save SMTP profile (HTTP ${res.status}).`, type: 'error' });
          return;
        }
      }
      appState.config.smtp = { ...smtp, password: '••••••••' };
      showToast('SMTP profile saved.');
    }
  });

  document.getElementById('btn-test-smtp-config')?.addEventListener('click', async () => {
    const res = await apiFetch('/api/admin/test-email', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        host: document.getElementById('smtp-host').value.trim(),
        port: document.getElementById('smtp-port').value.trim(),
        encryption: document.getElementById('smtp-encryption').value,
        username: document.getElementById('smtp-user').value.trim(),
        password: document.getElementById('smtp-pass').value.trim(),
        fromName: document.getElementById('smtp-from-name').value.trim(),
        fromEmail: document.getElementById('smtp-from-email').value.trim(),
        testEmail: document.getElementById('smtp-from-email').value.trim() || document.getElementById('smtp-user').value.trim()
      })
    });
    const data = await res.json();
    showLightbox({ title: res.ok ? 'SMTP Verified' : 'SMTP Failed', message: data.message || data.error, type: res.ok ? 'success' : 'error' });
  });
}

function populatePaymentStudentDropdown() {
  const select = document.getElementById('pay-student-select');
  if (!select) return;
  select.innerHTML = `<option value="">-- Choose Member --</option>` + (appState.students || []).map(s => `<option value="${escHtml(s.id)}">${escHtml(s.name)} (${escHtml(s.studentId)})</option>`).join('');
}

function setupPaymentStudentSearch() {
  const inp = document.getElementById('pay-student-search-input');
  const drop = document.getElementById('pay-student-suggestions-dropdown');
  const sel = document.getElementById('pay-student-select');
  inp?.addEventListener('input', () => {
    const q = inp.value.trim().toLowerCase();
    if (!q || !drop) { drop?.classList.add('hidden'); return; }
    const matches = (appState.students || []).filter(s => (s.name || '').toLowerCase().includes(q) || (s.studentId || '').toLowerCase().includes(q)).slice(0, 6);
    drop.innerHTML = matches.map(s => `<div onclick="selectPaymentStudent('${escHtmlJs(s.id)}')" class="px-3 py-2 hover:bg-slate-50 cursor-pointer font-bold">${escHtml(s.name)} (${escHtml(s.studentId)})</div>`).join('') || '<div class="p-3 text-slate-400">No matches</div>';
    drop.classList.remove('hidden');
  });
  sel?.addEventListener('change', () => { if (sel.value) selectPaymentStudent(sel.value); });
}

window.selectPaymentStudent = function (id) {
  const s = (appState.students || []).find(x => String(x.id) === String(id));
  if (!s) return;
  document.getElementById('pay-student-selected-id').value = s.id;
  document.getElementById('pay-student-select').value = s.id;
  document.getElementById('pay-student-search-input').value = `${s.name} (${s.studentId})`;
  document.getElementById('pay-orig-amount').value = s.monthlyFee || orgMonthlyFee();
  document.getElementById('pay-final-amount').textContent = `${formatMoney(Number(s.monthlyFee || orgMonthlyFee()))}`;
  document.getElementById('pay-student-suggestions-dropdown')?.classList.add('hidden');
};

function setupCsvImportExportHandlers() {
  document.getElementById('btn-export-students-csv')?.addEventListener('click', () => exportStudentsToCSV(appState.students));
  document.getElementById('btn-import-students-csv')?.addEventListener('click', () => document.getElementById('students-csv-file-input')?.click());
  document.getElementById('students-csv-file-input')?.addEventListener('change', (e) => {
    const file = e.target.files[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = (ev) => {
      const lines = ev.target.result.split(/\r?\n/).filter(Boolean);
      if (lines.length < 2) { showToast('CSV has no data rows.'); return; }
      pendingCsvImportRecords = lines.slice(1).map(line => {
        const cols = line.split(',').map(c => c.replace(/^"|"$/g, '').trim());
        const name = cols[0] || '';
        const phone = cols[1] || '';
        const email = cols[2] || '';
        const belt = cols[3] || getMemberLevelOptions()[0] || '';
        const isValid = name.length >= 2 && phone.length >= 10;
        return { isValid, name, phone, email, belt, gender: cols[4] || 'Male', dob: cols[5] || '', error: isValid ? 'Ready' : 'Name & 10-digit phone required' };
      });
      document.getElementById('csv-total-count').textContent = pendingCsvImportRecords.length;
      document.getElementById('csv-valid-count').textContent = pendingCsvImportRecords.filter(r => r.isValid).length;
      document.getElementById('csv-error-count').textContent = pendingCsvImportRecords.filter(r => !r.isValid).length;
      document.getElementById('csv-review-table-body').innerHTML = pendingCsvImportRecords.map(r => `<tr><td class="p-2 font-bold ${r.isValid ? 'text-emerald-700' : 'text-red-600'}">${r.isValid ? 'VALID' : 'ERROR'}</td><td class="p-2">${escHtml(r.name)}</td><td class="p-2">${escHtml(r.belt)}</td><td class="p-2 font-mono">${escHtml(r.phone)}</td><td class="p-2">${escHtml(r.email)}</td><td class="p-2">${escHtml(r.gender)}</td><td class="p-2">${escHtml(r.dob)}</td><td class="p-2">${escHtml(r.error)}</td></tr>`).join('');
      pushModalStack('csv-import-review-modal');
    };
    reader.readAsText(file);
    e.target.value = '';
  });
  document.getElementById('close-csv-modal')?.addEventListener('click', () => closeSpecificModal('csv-import-review-modal'));
  document.getElementById('btn-cancel-csv-import')?.addEventListener('click', () => closeSpecificModal('csv-import-review-modal'));
  document.getElementById('btn-confirm-csv-import')?.addEventListener('click', async () => {
    const valid = pendingCsvImportRecords.filter(r => r.isValid);
    let count = 0;
    const br = appState.activeBranchId !== 'all' ? appState.activeBranchId : oxyfitBranchOrDefault(appState.currentUser?.branchId);
    for (const r of valid) {
      const parts = r.name.split(' ');
      const res = await apiFetch('/api/students', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ branchId: br, firstName: parts[0], lastName: parts.slice(1).join(' ') || '-', name: r.name, phone: r.phone, email: r.email, belt: r.belt, gender: r.gender, dob: r.dob })
      });
      if (res.ok) count++;
    }
    closeSpecificModal('csv-import-review-modal');
    await loadDatabase();
    await renderAllViews();
    showToast(`Imported ${count} students.`);
  });
}

window.openSendEmailModal = function (studentId = null) {
  const stSel = document.getElementById('send-email-student-select');
  const catSel = document.getElementById('send-email-category-select');
  if (stSel) {
    stSel.innerHTML = `<option value="">-- Choose Athlete --</option><option value="__custom__">Custom Recipient</option>` +
      (appState.students || []).map(s => `<option value="${escHtml(s.id)}">${escHtml(s.name)} (${escHtml(s.studentId)})</option>`).join('');
    if (studentId) stSel.value = studentId;
  }
  if (catSel) {
    catSel.innerHTML = `<option value="announcement">General Notice</option><option value="receipt">Fee Receipt</option><option value="attendance_present">Attendance Update</option><option value="custom">Custom Message</option>`;
  }
  stSel.onchange = () => {
    const s = (appState.students || []).find(x => String(x.id) === stSel.value);
    if (s) {
      document.getElementById('send-email-target-name').value = s.name;
      document.getElementById('send-email-target-email').value = s.email || s.contactEmail || '';
    }
  };
  pushModalStack('send-email-modal');
};
window.closeSendEmailModal = () => closeSpecificModal('send-email-modal');

function setupSendEmailModalEvents() {
  document.getElementById('header-send-email-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const res = await apiFetch('/api/send-email', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        category: document.getElementById('send-email-category-select').value,
        targetName: document.getElementById('send-email-target-name').value.trim(),
        targetEmail: document.getElementById('send-email-target-email').value.trim(),
        subject: document.getElementById('send-email-subject').value.trim(),
        contentHtml: document.getElementById('send-email-body').value.trim()
      })
    });
    const data = await res.json();
    closeSendEmailModal();
    showLightbox({ title: res.ok && data.success ? 'Email Dispatched' : 'Email Failed', message: data.message || data.error, type: res.ok && data.success ? 'success' : 'error' });
  });
}

window.openHolidayNoticeModal = () => {
  const el = document.getElementById('holiday-date-input');
  if (el) el.value = getTodayDateStr();
  pushModalStack('holiday-notice-modal');
};
window.closeHolidayNoticeModal = () => closeSpecificModal('holiday-notice-modal');

function setupHolidayNoticeFormHandler() {
  document.getElementById('holiday-notice-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const res = await apiFetch('/api/attendance/holiday', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        holidayName: document.getElementById('holiday-name-input').value.trim(),
        date: document.getElementById('holiday-date-input').value,
        notes: document.getElementById('holiday-notes-input').value.trim()
      })
    });
    const data = await res.json();
    closeHolidayNoticeModal();
    showToast(data.message || 'Holiday notice queued.');
  });
}

let inactivityTimer = null;
const INACTIVITY_TIMEOUT_MS = 15 * 60 * 1000;
function resetInactivityTimer() {
  clearTimeout(inactivityTimer);
  if (!appState.isAuthenticated) return;
  inactivityTimer = setTimeout(() => { if (appState.isAuthenticated) triggerLogout(true); }, INACTIVITY_TIMEOUT_MS);
}
function setupInactivityWatchdog() {
  if (!hasServerDashboardShell()) return;
  ['mousemove', 'keydown', 'mousedown', 'touchstart', 'click'].forEach(ev => window.addEventListener(ev, resetInactivityTimer, { passive: true }));
}

function showToast(message, type = 'info') {
  try { window.oxyStandardSaveDone?.(type !== 'error'); } catch (e) {}
  document.querySelector('.oxyfit-toast')?.remove();
  const t = document.createElement('div');
  t.className = 'oxyfit-toast fixed bottom-20 right-6 lg:bottom-8 lg:right-8 bg-slate-900 text-white px-5 py-3 rounded-[12px] shadow-2xl z-[1200] flex items-center gap-3 border border-slate-700 text-xs font-medium';
  t.innerHTML = `<span class="material-symbols-outlined ${type === 'error' ? 'text-red-400' : 'text-emerald-400'} text-sm">${type === 'error' ? 'error' : 'notifications'}</span><span>${escHtml(message)}</span>`;
  document.body.appendChild(t);
  setTimeout(() => t.remove(), 3500);
}

window.toggleUpdateChangelogDropdown = function () {
  const panel = document.getElementById('update-snackbar-dropdown');
  const chev = document.getElementById('update-snackbar-chevron');
  if (!panel) return;
  const nowHidden = panel.classList.toggle('hidden');
  if (chev) chev.style.transform = nowHidden ? '' : 'rotate(180deg)';
};

window.triggerSystemUpdateSnackbar = async function (info = null) {
  let payload = info;
  if (!payload || !Array.isArray(payload.updates) || payload.updates.length === 0 || !payload.releaseTitle) {
    try {
      const r = await fetch(getApiUrl('/api/version?t=' + Date.now()));
      const d = await r.json();
      if (d && d.success) {
        payload = {
          ...(payload || {}),
          ...d,
          releaseTitle: (payload && payload.releaseTitle) || d.releaseTitle,
          updates: (payload && Array.isArray(payload.updates) && payload.updates.length > 0) ? payload.updates : d.updates
        };
      }
    } catch (e) {}
  }
  const bar = document.getElementById('update-notification-snackbar');
  if (!bar) return;

  const verEl = document.getElementById('update-snackbar-version');
  const titleEl = document.getElementById('update-snackbar-title');
  const toggleLbl = document.getElementById('update-snackbar-toggle-label');
  const ul = document.getElementById('update-snackbar-points');
  const verClean = payload?.version ? String(payload.version).replace(/^v/i, '') : '';
  const ver = verClean ? `v${verClean}` : '';
  if (verEl) {
    verEl.textContent = ver;
    verEl.classList.toggle('hidden', !ver);
  }
  const pts = Array.isArray(payload?.updates)
    ? payload.updates.map(p => String(p || '').trim()).filter(Boolean)
    : [];
  const validDesc = (payload?.releaseTitle && String(payload.releaseTitle).trim()) || pts[0] || (ver ? `Version ${ver} is ready. Refresh to start using it.` : 'A new version is ready. Refresh to start using it.');
  if (titleEl) {
    titleEl.textContent = validDesc;
  }
  if (toggleLbl) {
    toggleLbl.textContent = pts.length > 0 ? `What's new (${pts.length})` : "What's new";
  }
  if (ul) {
    ul.innerHTML = (pts.length > 0 ? pts : [validDesc]).map(p => `<li>${escHtml(p)}</li>`).join('');
  }
  bar.classList.remove('hidden');
};
window.dismissUpdateSnackbar = () => document.getElementById('update-notification-snackbar')?.classList.add('hidden');
setInterval(() => {
  fetch(getApiUrl('/api/version')).then(r => r.json()).then(d => {
    if (!d) return;
    const verChanged = d.version && window.activeServerVersion && window.activeServerVersion !== String(d.version).replace(/^v/i, '');
    const buildChanged = d.buildId && window.activeServerBuildId && window.activeServerBuildId !== d.buildId;
    if (buildChanged || verChanged) triggerSystemUpdateSnackbar(d);
  }).catch(() => {});
}, 30000);

// ==========================================
// SUPPORT TICKETS, PAYMENT GATEWAY, TENANT BANK & MEMBER PORTAL
// ==========================================
// Escalation chain: Branch Manager (0) → Global Manager (1) → Admin (2) → Root (3)
const SUPPORT_TIER_LABELS = ['Branch Manager', 'Global Manager', 'Admin', 'Platform Support'];

function getSupportTicketTierForRole(role) {
  const r = normalizeRoleKey(role);
  if (r === 'root') return 3;
  if (r === 'admin') return 2;
  if (r === 'global_manager') return 1;
  if (r === 'branch_manager') return 0;
  return -1;
}

function getSupportTicketTierLabel(level) {
  const lv = Math.max(0, Math.min(3, Number(level) || 0));
  return SUPPORT_TIER_LABELS[lv] || SUPPORT_TIER_LABELS[0];
}

function normalizeSupportTicketLevel(t) {
  const raw = t && t.escalationLevel !== undefined && t.escalationLevel !== null ? Number(t.escalationLevel) : NaN;
  if (Number.isFinite(raw)) return Math.max(0, Math.min(3, raw));
  const roleKey = normalizeRoleKey(t && t.assignedRole);
  if (roleKey === 'root') return 3;
  if (roleKey === 'admin') return 2;
  if (roleKey === 'global_manager') return 1;
  return 0;
}

function formatSupportTicketEvents(events) {
  const rows = Array.isArray(events) ? events : [];
  if (rows.length === 0) return 'No activity recorded yet.';
  return rows.map(ev => {
    const when = String(ev.createdAt || '').replace('T', ' ').slice(0, 16);
    const who = `${ev.actorName || ev.actorId || 'System'}${ev.actorRole ? ` (${String(ev.actorRole).replace(/_/g, ' ')})` : ''}`;
    const action = String(ev.action || 'update').replace(/_/g, ' ');
    let line = `• [${when}] ${action.toUpperCase()} by ${who}`;
    if (ev.action === 'escalated' && (ev.fromLevel !== undefined || ev.toLevel !== undefined)) {
      line += ` — L${Number(ev.fromLevel ?? 0)} → L${Number(ev.toLevel ?? 0)} (${getSupportTicketTierLabel(ev.toLevel)})`;
    }
    if (ev.note) line += `: ${ev.note}`;
    return line;
  }).join('\n');
}

async function fetchSupportTicketEvents(ticketId) {
  try {
    const res = await apiFetch(`/api/support-tickets/events?id=${encodeURIComponent(ticketId)}`);
    const data = await res.json();
    if (res.ok && data.success) return data.events || [];
  } catch (e) {
    console.warn('Ticket events load failed:', e);
  }
  return [];
}

function buildSupportTicketSummary(t, events) {
  const level = normalizeSupportTicketLevel(t);
  return [
    `Subject: ${t.subject || '-'}`,
    `Requester: ${t.requesterName || '-'}${t.requesterRole ? ` (${String(t.requesterRole).replace(/_/g, ' ')})` : ''}`,
    `Category: ${t.category || 'General'}`,
    `Priority: ${String(t.priority || 'medium').toUpperCase()}`,
    `Branch: ${t.branchId || oxyfitDefaultBranchId()}`,
    `Status: ${String(t.status || 'open').replace(/_/g, ' ').toUpperCase()}`,
    `Escalation Tier: L${level} · ${getSupportTicketTierLabel(level)}${t.escalatedBy ? ` (escalated by ${t.escalatedBy})` : ''}`,
    `Details: ${t.description || '-'}`,
    `Reply: ${t.adminReply || 'No resolution reply recorded.'}`,
    '',
    'Handling History:',
    formatSupportTicketEvents(events)
  ].join('\n');
}

async function loadSupportTickets(scope = 'ops') {
  const statusFilter = document.getElementById(scope === 'admin' ? 'admin-support-status-filter' : 'ops-support-status-filter')?.value || '';
  const url = statusFilter ? `/api/support-tickets?status=${encodeURIComponent(statusFilter)}` : '/api/support-tickets';
  try {
    const res = await apiFetch(url);
    const data = await res.json();
    if (res.ok && data.success) {
      appState.supportTickets = data.tickets || [];
      renderSupportTicketsTable(scope);
    }
  } catch (e) {
    console.warn('Support load failed:', e);
  }
}

function getTicketStatusBadge(status) {
  const st = String(status || 'open').toLowerCase();
  const map = {
    open: 'bg-red-50 text-red-700 border-red-200',
    in_progress: 'bg-amber-50 text-amber-700 border-amber-200',
    resolved: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    closed: 'bg-slate-100 text-slate-600 border-slate-200'
  };
  return `<span class="px-2 py-0.5 text-[10px] font-medium uppercase rounded-[12px] border ${map[st] || map.open}">${escHtml(st.replace('_', ' '))}</span>`;
}

function renderSupportTicketsTable(scope = 'ops') {
  const tbody = document.getElementById(scope === 'admin' ? 'admin-support-tickets-table-body' : 'ops-support-tickets-table-body');
  if (!tbody) return;
  const isRoot = isSuperAdminRole(appState.userRole);
  const list = appState.supportTickets || [];
  if (list.length === 0) {
    tbody.innerHTML = `<tr><td colspan="6" class="py-8 text-center text-slate-400 text-xs">No support tickets found.</td></tr>`;
    return;
  }
  const userTier = getSupportTicketTierForRole(appState.userRole);
  const canEditSupport = isRoot || isTenantAdminRole(appState.userRole) || canUserAccessModule('support', 'edit') || canUserAccessModule('support', 'manage');
  tbody.innerHTML = list.map(t => {
    const isClosed = String(t.status || '').toLowerCase() === 'closed';
    const level = normalizeSupportTicketLevel(t);
    const tierLabel = getSupportTicketTierLabel(level);
    const tierBadgeCls = level >= 3
      ? 'bg-purple-50 text-purple-700 border-purple-200'
      : level === 2
        ? 'bg-blue-50 text-blue-700 border-blue-200'
        : level === 1
          ? 'bg-teal-50 text-teal-700 border-teal-200'
          : 'bg-slate-50 text-slate-600 border-slate-200';
    const canManage = isRoot || (!isClosed && canEditSupport && userTier >= 0 && userTier >= level);
    const canEscalate = level < 3 && (isRoot || (!isClosed && userTier >= 0 && userTier >= level));
    return `
    <tr class="hover:bg-slate-50">
      <td class="py-3 px-4 font-mono font-semibold text-red-600">${escHtml(t.ticketId || t.id)}</td>
      <td class="py-3 px-4">
        <div class="text-slate-800 font-medium">${escHtml(t.requesterName || '')}</div>
        <div class="text-[10px] font-mono text-slate-400">${escHtml(t.studentId || t.branchId || oxyfitDefaultBranchId())}</div>
      </td>
      <td class="py-3 px-4">
        <div class="font-medium text-slate-900">${escHtml(t.subject)}</div>
        <div class="text-[11px] text-slate-500 line-clamp-1">${escHtml(t.description || '')}</div>
        ${String(t.screenshot || '').startsWith('data:image/') || String(t.screenshot || '').startsWith('https://')
          ? `<button type="button" onclick="viewTicketScreenshot('${escHtmlJs(t.id)}')" class="mt-1.5 inline-flex items-center gap-1.5 text-[10px] font-medium text-indigo-600 hover:underline">
               <img src="${escHtml(t.screenshot)}" alt="Screenshot thumbnail" loading="lazy" class="w-8 h-8 object-cover rounded border border-slate-200 bg-slate-100" />
               <span>View Screenshot</span>
             </button>`
          : ''}
      </td>
      <td class="py-3 px-4">
        <div>${getTicketStatusBadge(t.status)}</div>
        <span class="mt-1 inline-flex items-center gap-1 px-2 py-0.5 text-[10px] font-medium rounded-[12px] border ${tierBadgeCls}" title="Current handling tier">L${level} · ${escHtml(tierLabel)}</span>
        ${t.escalatedBy ? `<div class="mt-1 text-[10px] text-slate-400">by ${escHtml(t.escalatedBy)}</div>` : ''}
      </td>
      <td class="py-3 px-4 font-mono text-[10px] text-slate-500">${escHtml(String(t.createdAt || '').slice(0, 10))}</td>
      <td class="py-3 px-4 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
        ${oxyfitRowActionsHtml([
          ...(isRoot || canManage
            ? [{ icon: 'manage_accounts', label: isClosed && isRoot ? 'Edit' : 'Manage', onclick: `openReplySupportTicketModal('${escHtmlJs(t.id)}','${escHtmlJs(scope)}')` }]
            : [{ icon: 'visibility', label: isClosed ? 'View (Closed)' : 'View', onclick: `viewSupportTicketModal('${escHtmlJs(t.id)}')` }]),
          ...(canEscalate ? [{ icon: 'keyboard_double_arrow_up', label: 'Escalate', onclick: `escalateSupportTicket('${escHtmlJs(t.id)}','${escHtmlJs(scope)}')` }] : []),
          ...(isRoot ? [{ icon: 'delete', label: 'Delete', onclick: `deleteSupportTicket('${escHtmlJs(t.id)}','${escHtmlJs(scope)}')`, danger: true }] : [])
        ])}
      </td>
    </tr>
  `;
  }).join('');
}

window.viewSupportTicketModal = async function (ticketId) {
  const t = (appState.supportTickets || []).find(x => String(x.id) === String(ticketId) || String(x.ticketId) === String(ticketId));
  if (!t) return;
  const events = await fetchSupportTicketEvents(t.id);
  const isClosed = String(t.status || '').toLowerCase() === 'closed';
  showLightbox({
    title: `Ticket ${t.ticketId || t.id}${isClosed ? ' (Closed · Read-Only)' : ' (Read-Only)'}`,
    message: buildSupportTicketSummary(t, events),
    type: 'info'
  });
};

window.viewClosedSupportTicketModal = function (ticketId) {
  return window.viewSupportTicketModal(ticketId);
};

window.escalateSupportTicket = async function (ticketId, scope = 'ops') {
  const t = (appState.supportTickets || []).find(x => String(x.id) === String(ticketId) || String(x.ticketId) === String(ticketId));
  if (!t) return;
  const isRoot = isSuperAdminRole(appState.userRole);
  const userTier = getSupportTicketTierForRole(appState.userRole);
  const level = normalizeSupportTicketLevel(t);
  if (!isRoot && (userTier < 0 || userTier < level)) {
    showLightbox({ title: 'Escalation Not Allowed', message: `This ticket is currently at ${getSupportTicketTierLabel(level)} (L${level}) and can only be escalated at that tier or above.`, type: 'warning' });
    return;
  }
  if (level >= 3) {
    showLightbox({ title: 'Already Escalated', message: 'This ticket is already at the highest escalation level.', type: 'info' });
    return;
  }
  const nextLevel = Math.min(3, Math.max(level, userTier) + 1);
  const nextLabel = getSupportTicketTierLabel(nextLevel);
  const resPrompt = await showCustomPrompt({
    title: `Escalate Ticket ${t.ticketId || t.id}`,
    message: `Subject: ${t.subject || '-'}\nCurrent tier: L${level} · ${getSupportTicketTierLabel(level)}\nEscalating moves this ticket to: L${nextLevel} · ${nextLabel}.\nAdd an optional note for the next handler.`,
    confirmText: 'Escalate Ticket',
    fields: [
      { name: 'note', label: 'Escalation Note (optional)', type: 'textarea', value: '' }
    ]
  });
  if (!resPrompt) return;
  const res = await apiFetch('/api/support-tickets/escalate', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ id: t.id, note: resPrompt.note || '' })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    showToast(data.message || `Ticket escalated to ${nextLabel}.`);
    await loadSupportTickets(scope);
  } else {
    showLightbox({ title: 'Escalation Failed', message: data.error || 'Could not escalate ticket.', type: 'error' });
  }
};

window.deleteSupportTicket = async function (ticketId, scope = 'ops') {
  if (!isSuperAdminRole(appState.userRole)) {
    showLightbox({ title: 'Not Permitted', message: 'You do not have permission to delete support tickets.', type: 'warning' });
    return;
  }
  const ok = await showCustomConfirm({
    title: 'Delete Support Ticket',
    message: 'Permanently delete this support ticket from the system?',
    confirmText: 'Delete Ticket',
    type: 'warning'
  });
  if (!ok) return;
  const res = await apiFetch(`/api/support-tickets?id=${encodeURIComponent(ticketId)}`, { method: 'DELETE' });
  const data = await res.json();
  if (res.ok && data.success) {
    showToast(data.message || 'Ticket deleted.');
    await loadSupportTickets(scope);
  } else {
    showLightbox({ title: 'Delete Failed', message: data.error || 'Could not delete ticket.', type: 'error' });
  }
};

window.filterSupportTicketPersonOptions = function () {
  const sel = document.getElementById('tkt-person-select');
  if (!sel) return;
  const q = (document.getElementById('tkt-person-search')?.value || '').toLowerCase().trim();
  const isRoot = isSuperAdminRole(appState.userRole);
  const roleLow = String(appState.userRole || '').toLowerCase();
  const canPickAny = isRoot || isTenantAdminRole(roleLow) || normalizeRoleKey(roleLow) === 'global_manager' || normalizeRoleKey(roleLow) === 'branch_manager';
  const curId = appState.currentUser ? String(appState.currentUser.id) : '';
  const options = [];

  (appState.users || []).filter(u => !isSuperAdminRole(u.role) && String(u.status || 'active') !== 'retired').forEach(u => {
    const code = u.staffId || u.username;
    const instTag = isRoot && u.institutionId ? ` (${u.institutionId})` : '';
    const label = `[Staff: ${(u.role || '').replace('_', ' ').toUpperCase()}] ${u.name} (${code}) • ${u.branchId || oxyfitDefaultBranchId()}${instTag}`;
    if (!q || u.name.toLowerCase().includes(q) || code.toLowerCase().includes(q) || (u.username || '').toLowerCase().includes(q)) {
      options.push(`<option value="staff:${escHtml(u.id)}">${escHtml(label)}</option>`);
    }
  });

  if (canPickAny || (appState.students || []).length > 0) {
    (appState.students || []).forEach(s => {
      const instTag = isRoot && s.institutionId ? ` (${s.institutionId})` : '';
      const label = `[Candidate] ${s.name} (${s.studentId}) • ${s.branchId || oxyfitDefaultBranchId()}${instTag}`;
      if (!q || s.name.toLowerCase().includes(q) || s.studentId.toLowerCase().includes(q)) {
        options.push(`<option value="student:${escHtml(s.studentId)}">${escHtml(label)}</option>`);
      }
    });
  }

  sel.innerHTML = options.length > 0 ? options.join('') : '<option value="" disabled>No matching user or candidate found</option>';
  if (!q && curId) {
    const ownVal = `staff:${curId}`;
    if (Array.from(sel.options).some(o => o.value === ownVal)) {
      sel.value = ownVal;
      return;
    }
  }
  if (options.length > 0 && !sel.value) sel.selectedIndex = 0;
};

window.openCreateSupportTicketModal = function (scope = 'ops') {
  const form = document.getElementById('support-ticket-create-form');
  if (form) form.reset();
  const sc = document.getElementById('tkt-scope-hidden');
  if (sc) sc.value = scope;
  const srch = document.getElementById('tkt-person-search');
  if (srch) srch.value = '';
  filterSupportTicketPersonOptions();
  pushModalStack('support-ticket-modal');
};

window.openReplySupportTicketModal = async function (ticketId, scope = 'ops') {
  const t = (appState.supportTickets || []).find(x => String(x.id) === String(ticketId) || String(x.ticketId) === String(ticketId));
  if (!t) return;
  const isRoot = isSuperAdminRole(appState.userRole);
  const level = normalizeSupportTicketLevel(t);
  const userTier = getSupportTicketTierForRole(appState.userRole);
  const canEditSupport = isRoot || isTenantAdminRole(appState.userRole) || canUserAccessModule('support', 'edit') || canUserAccessModule('support', 'manage');
  if (String(t.status || '').toLowerCase() === 'closed' && !isRoot) {
    return window.viewSupportTicketModal(ticketId);
  }
  if (!isRoot && (!canEditSupport || userTier < 0 || userTier < level)) {
    return window.viewSupportTicketModal(ticketId);
  }
  const events = await fetchSupportTicketEvents(t.id);
  const resPrompt = await showCustomPrompt({
    title: `Ticket ${t.ticketId || t.id}`,
    message: `${t.subject} — ${t.description || ''}\n\nTier: L${level} · ${getSupportTicketTierLabel(level)}\n\nHandling History:\n${formatSupportTicketEvents(events)}`,
    confirmText: 'Save Response',
    fields: [
      { name: 'status', label: 'Status', type: 'select', options: ['open', 'in_progress', 'resolved', 'closed'], value: t.status || 'open' },
      { name: 'adminReply', label: 'Resolution / Reply Notes', type: 'textarea', value: t.adminReply || '' }
    ]
  });
  if (!resPrompt) return;
  const res = await apiFetch('/api/support-tickets', {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ id: t.id, ...resPrompt })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    showToast(`Ticket ${t.ticketId || t.id} updated.`);
    await loadSupportTickets(scope);
  } else {
    showLightbox({ title: 'Update Failed', message: data.error || 'Could not update ticket.', type: 'error' });
  }
};

// ==========================================
// QUICK BUG REPORT WIZARD (2-step lightbox from sidebar footer)
// ==========================================
let _bugScreenshotData = '';

window.openBugReportWizard = function () {
  if (isSuperAdminRole(appState.userRole)) {
    showLightbox({ title: 'Bug Tracker', message: 'Review submitted bug reports in the Bug Tracker section.', type: 'info' });
    return;
  }
  ['bug-type', 'bug-priority', 'bug-subject', 'bug-description'].forEach(id => {
    const el = document.getElementById(id);
    if (!el) return;
    if (el.tagName === 'SELECT') el.selectedIndex = el.id === 'bug-priority' ? 1 : 0;
    else el.value = '';
  });
  _bugScreenshotData = '';
  const fileInp = document.getElementById('bug-screenshot-file');
  if (fileInp) fileInp.value = '';
  const urlInp = document.getElementById('bug-screenshot-url');
  if (urlInp) urlInp.value = '';
  document.getElementById('bug-screenshot-preview')?.classList.add('hidden');
  goToBugStep(1);
  pushModalStack('bug-report-wizard');
};

window.goToBugStep = function (n) {
  if (n === 2) {
    const subject = document.getElementById('bug-subject')?.value.trim();
    const description = document.getElementById('bug-description')?.value.trim();
    if (!subject || !description) {
      showLightbox({ title: 'Missing Details', message: 'Please fill the bug type details (subject and description) before continuing.', type: 'error' });
      return;
    }
  }
  [1, 2].forEach(x => document.getElementById(`bug-wizard-step-${x}`)?.classList.toggle('hidden', x !== n));
};

window.onBugScreenshotFile = function (input) {
  const file = input.files && input.files[0];
  if (!file) return;
  if (file.size > 5 * 1024 * 1024) {
    showLightbox({ title: 'File Too Large', message: 'Screenshot must be under 5 MB.', type: 'error' });
    input.value = '';
    return;
  }
  const reader = new FileReader();
  reader.onload = (e) => {
    _bugScreenshotData = e.target.result;
    const urlInp = document.getElementById('bug-screenshot-url');
    if (urlInp) urlInp.value = '';
    document.getElementById('bug-screenshot-img').src = _bugScreenshotData;
    document.getElementById('bug-screenshot-preview')?.classList.remove('hidden');
  };
  reader.readAsDataURL(file);
};

window.onBugScreenshotUrl = function (input) {
  _bugScreenshotData = input.value.trim();
  const fileInp = document.getElementById('bug-screenshot-file');
  if (fileInp) fileInp.value = '';
  const preview = document.getElementById('bug-screenshot-preview');
  const img = document.getElementById('bug-screenshot-img');
  if (_bugScreenshotData) {
    img.src = _bugScreenshotData;
    preview.classList.remove('hidden');
  } else {
    img.src = '';
    preview.classList.add('hidden');
  }
};

window.clearBugScreenshot = function () {
  _bugScreenshotData = '';
  const fileInp = document.getElementById('bug-screenshot-file');
  if (fileInp) fileInp.value = '';
  const urlInp = document.getElementById('bug-screenshot-url');
  if (urlInp) urlInp.value = '';
  document.getElementById('bug-screenshot-img').src = '';
  document.getElementById('bug-screenshot-preview')?.classList.add('hidden');
};

window.submitBugReport = async function () {
  const bugType = document.getElementById('bug-type')?.value || 'Bug';
  const priority = document.getElementById('bug-priority')?.value || 'normal';
  const subject = document.getElementById('bug-subject')?.value.trim();
  const description = document.getElementById('bug-description')?.value.trim();
  if (!subject || !description) {
    showLightbox({ title: 'Missing Details', message: 'Please complete the bug summary and description.', type: 'error' });
    return;
  }
  const btn = document.getElementById('bug-submit-btn');
  if (btn) { btn.disabled = true; btn.textContent = 'Submitting…'; }
  const payload = {
    subject,
    description,
    bugType,
    priority,
    errorInfo: getBugReportErrorInfo(),
    pageUrl: window.location.href,
    userAgent: navigator.userAgent || '',
    screenshot: _bugScreenshotData
  };
  try {
    const res = await apiFetch('/api/bug-reports', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (res.ok && data.success) {
      closeSpecificModal('bug-report-wizard');
      showToast(data.message || 'Bug report submitted.');
    } else {
      showLightbox({ title: 'Submit Failed', message: data.error || 'Could not submit bug report.', type: 'error' });
    }
  } catch (e) {
    console.warn('Bug report submit failed:', e);
    showLightbox({ title: 'Submit Failed', message: 'Could not submit bug report. Please try again.', type: 'error' });
  } finally {
    if (btn) { btn.disabled = false; btn.textContent = 'Submit Bug Report'; }
  }
};

// ==========================================
// ROOT-ONLY BUG TRACKER
// ==========================================
(function initBugErrorCapture() {
  window.__oxyfitLastErrors = [];
  const pushErr = (entry) => {
    try {
      window.__oxyfitLastErrors.push(entry);
      if (window.__oxyfitLastErrors.length > 10) window.__oxyfitLastErrors.shift();
      window.__oxyfitLastError = entry;
    } catch (e) {}
  };
  window.addEventListener('error', (ev) => {
    if (!ev) return;
    const msg = ev.message || (ev.error && ev.error.message) || 'Script error';
    const loc = `${ev.filename || ''}:${ev.lineno || 0}:${ev.colno || 0}`;
    pushErr({ type: 'error', message: msg, location: loc, at: new Date().toISOString() });
  });
  window.addEventListener('unhandledrejection', (ev) => {
    const reason = ev && ev.reason;
    const msg = reason && reason.message ? reason.message : String(reason || 'Unhandled rejection');
    pushErr({ type: 'unhandledrejection', message: msg, at: new Date().toISOString() });
  });
})();

function getBugReportErrorInfo() {
  const parts = [];
  const errs = Array.isArray(window.__oxyfitLastErrors) ? window.__oxyfitLastErrors : [];
  if (errs.length) {
    parts.push('Recent client errors:');
    errs.slice(-5).forEach(e => {
      parts.push(`- [${e.type}] ${e.message}${e.location ? ' @ ' + e.location : ''} (${e.at})`);
    });
  }
  try {
    parts.push(`Viewport: ${window.innerWidth}x${window.innerHeight} | Screen: ${screen.width}x${screen.height} | DPR: ${window.devicePixelRatio || 1}`);
  } catch (e) {}
  parts.push(`Page: ${window.location.href}`);
  parts.push(`User Agent: ${navigator.userAgent || ''}`);
  parts.push(`Timestamp: ${new Date().toISOString()}`);
  return parts.join('\n');
}

function getBugTrackerStatusBadge(status) {
  const st = String(status || 'open').toLowerCase();
  const map = {
    open: 'bg-red-50 text-red-700 border-red-200',
    in_progress: 'bg-amber-50 text-amber-700 border-amber-200',
    resolved: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    closed: 'bg-slate-100 text-slate-600 border-slate-200'
  };
  return `<span class="px-2 py-0.5 text-[10px] font-medium uppercase rounded-[12px] border ${map[st] || map.open}">${escHtml(st.replace('_', ' '))}</span>`;
}

async function loadBugTrackerSection() {
  if (!isSuperAdminRole(appState.userRole)) return;
  const filter = document.getElementById('bug-tracker-status-filter')?.value || 'all';
  const url = filter && filter !== 'all' ? `/api/bug-reports?status=${encodeURIComponent(filter)}` : '/api/bug-reports';
  try {
    const res = await apiFetch(url);
    const data = await res.json();
    if (res.ok && data.success) {
      appState.bugReports = data.reports || [];
      appState.bugReportStats = data.stats || { open: 0, in_progress: 0, resolved: 0, closed: 0, total: 0 };
      renderBugTrackerSection();
    } else {
      showToast(data.error || 'Could not load bug reports.');
    }
  } catch (e) {
    console.warn('Bug tracker load failed:', e);
  }
}

function renderBugTrackerSection() {
  const statsEl = document.getElementById('bug-tracker-stats');
  const stats = appState.bugReportStats || {};
  if (statsEl) {
    const cards = [
      { key: 'open', label: 'Open', cls: 'bg-red-50 border-red-200 text-red-700' },
      { key: 'in_progress', label: 'In Progress', cls: 'bg-amber-50 border-amber-200 text-amber-700' },
      { key: 'resolved', label: 'Resolved', cls: 'bg-emerald-50 border-emerald-200 text-emerald-700' },
      { key: 'closed', label: 'Closed', cls: 'bg-slate-50 border-slate-200 text-slate-600' },
      { key: 'total', label: 'Total', cls: 'bg-indigo-50 border-indigo-200 text-indigo-700' }
    ];
    statsEl.innerHTML = cards.map(c => `
      <div class="rounded-xl border ${c.cls} px-3 py-2.5">
        <div class="text-[10px] uppercase font-semibold tracking-wide opacity-80">${c.label}</div>
        <div class="text-lg font-bold leading-tight">${Number(stats[c.key] || 0)}</div>
      </div>`).join('');
  }
  const badge = document.getElementById('nav-admin-bug-tracker-badge');
  if (badge) {
    const openCnt = Number(stats.open || 0) + Number(stats.in_progress || 0);
    badge.textContent = String(openCnt);
    badge.classList.toggle('hidden', openCnt <= 0);
  }

  const tbody = document.getElementById('bug-tracker-table-body');
  const emptyEl = document.getElementById('bug-tracker-empty');
  if (!tbody) return;
  const list = appState.bugReports || [];
  if (emptyEl) emptyEl.classList.toggle('hidden', list.length > 0);
  if (list.length === 0) {
    tbody.innerHTML = `<tr><td colspan="6" class="py-8 text-center text-slate-400 text-xs">No bug reports found.</td></tr>`;
    return;
  }
  const statuses = [['open', 'Open'], ['in_progress', 'In Progress'], ['resolved', 'Resolved'], ['closed', 'Closed']];
  tbody.innerHTML = list.map(r => {
    const st = String(r.status || 'open').toLowerCase();
    const shot = String(r.screenshot || '');
    const hasShot = shot.startsWith('data:image/') || shot.startsWith('https://') || shot.startsWith('http://');
    const created = r.createdAt ? new Date(r.createdAt) : null;
    const createdLabel = created && !isNaN(created) ? created.toLocaleString() : escHtml(r.createdAt || '');
    const roleLabel = escHtml(r.reporterRole || 'unknown');
    const prio = String(r.priority || 'normal').toLowerCase();
    const prioCls = prio === 'urgent' ? 'bg-red-100 text-red-700 border-red-200' : prio === 'high' ? 'bg-orange-100 text-orange-700 border-orange-200' : prio === 'low' ? 'bg-slate-100 text-slate-600 border-slate-200' : 'bg-blue-50 text-blue-700 border-blue-200';
    return `
    <tr class="hover:bg-slate-50 align-top">
      <td class="py-3 px-3 cell-wrap">
        <div class="font-mono text-[10px] text-slate-400">${escHtml(r.id)}</div>
        <div class="font-semibold text-slate-900 mt-0.5">${escHtml(r.subject || '')}</div>
        <div class="mt-1 flex flex-wrap gap-1">
          <span class="px-1.5 py-0.5 text-[10px] rounded border bg-red-50 text-red-700 border-red-200">${escHtml(r.bugType || 'Other')}</span>
          <span class="px-1.5 py-0.5 text-[10px] rounded border ${prioCls}">${escHtml(prio)}</span>
        </div>
      </td>
      <td class="py-3 px-3">
        <div class="font-medium text-slate-800">${escHtml(r.reporterName || '—')}</div>
        <div class="text-[10px] text-slate-500">${escHtml(r.reporterEmail || '')}</div>
        <div class="text-[10px] text-slate-500">${escHtml(r.reporterPhone || '')}</div>
        <div class="mt-1 flex flex-wrap gap-1">
          <span class="px-1.5 py-0.5 text-[10px] rounded border bg-slate-100 text-slate-700 border-slate-200 uppercase">${roleLabel}</span>
          <span class="px-1.5 py-0.5 text-[10px] rounded border bg-slate-50 text-slate-600 border-slate-200">${escHtml(oxyfitBranchOrDefault(r.branchId))}</span>
        </div>
      </td>
      <td class="py-3 px-3 max-w-[420px]">
        <div class="text-slate-700 whitespace-pre-wrap break-words">${escHtml(r.description || '')}</div>
        ${r.errorInfo ? `<details class="mt-1.5"><summary class="cursor-pointer text-[11px] font-medium text-indigo-600">Error information</summary><pre class="mt-1 p-2 rounded-lg bg-slate-900 text-slate-100 text-[10px] whitespace-pre-wrap break-all max-h-48 overflow-auto">${escHtml(r.errorInfo)}</pre></details>` : ''}
        ${r.pageUrl ? `<div class="mt-1 text-[10px] text-slate-400 break-all">Page: ${escHtml(r.pageUrl)}</div>` : ''}
        ${r.userAgent ? `<div class="mt-0.5 text-[10px] text-slate-400 break-all">UA: ${escHtml(r.userAgent)}</div>` : ''}
        ${hasShot ? `<button type="button" onclick="viewBugReportScreenshot('${escHtmlJs(r.id)}')" class="mt-1.5 inline-flex items-center gap-1.5 text-[10px] font-medium text-red-600 hover:underline">
          <img src="${escHtml(shot)}" alt="Bug screenshot thumbnail" loading="lazy" class="w-10 h-10 object-cover rounded border border-slate-200 bg-slate-100" />
          <span>View Screenshot</span></button>` : ''}
        ${r.adminNotes ? `<div class="mt-1.5 text-[11px] text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-2 py-1"><span class="font-semibold">Admin Notes:</span> ${escHtml(r.adminNotes)}</div>` : ''}
        <div class="mt-1 text-[10px] text-slate-400">
          ${r.reviewedBy ? `Reviewed by ${escHtml(r.reviewedBy)}${r.reviewedAt ? ' • ' + escHtml(new Date(r.reviewedAt).toLocaleString()) : ''}<br/>` : ''}
          ${r.resolvedBy ? `Resolved by ${escHtml(r.resolvedBy)}${r.resolvedAt ? ' • ' + escHtml(new Date(r.resolvedAt).toLocaleString()) : ''}<br/>` : ''}
          ${r.closedBy ? `Closed by ${escHtml(r.closedBy)}${r.closedAt ? ' • ' + escHtml(new Date(r.closedAt).toLocaleString()) : ''}` : ''}
        </div>
      </td>
      <td class="py-3 px-3">
        ${getBugTrackerStatusBadge(st)}
        <div class="mt-1.5">
          <select onchange="updateBugReportStatus('${escHtmlJs(r.id)}', this.value)" class="bg-white border border-slate-300 text-[11px] rounded-lg px-2 py-1 w-full">
            ${statuses.map(([v, l]) => `<option value="${v}" ${v === st ? 'selected' : ''}>${l}</option>`).join('')}
          </select>
        </div>
      </td>
      <td class="py-3 px-3 text-[11px] text-slate-500 whitespace-nowrap">${createdLabel}</td>
      <td class="py-3 px-3 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
        ${oxyfitRowActionsHtml([
          { icon: 'sticky_note_2', label: 'Notes', onclick: `editBugReportNotes('${escHtmlJs(r.id)}')` },
          ...(hasShot ? [{ icon: 'image', label: 'Screenshot', onclick: `viewBugReportScreenshot('${escHtmlJs(r.id)}')` }] : [])
        ])}
      </td>
    </tr>`;
  }).join('');
}

window.viewBugReportScreenshot = function (reportId) {
  const r = (appState.bugReports || []).find(x => String(x.id) === String(reportId));
  const shot = r && String(r.screenshot || '');
  if (!shot) return;
  const img = document.getElementById('ticket-screenshot-img');
  if (!img) return;
  img.src = shot;
  const titleEl = document.getElementById('ticket-screenshot-title');
  if (titleEl) titleEl.textContent = `Bug ${r.id} — ${r.subject || ''}`;
  pushModalStack('ticket-screenshot-modal');
};

window.updateBugReportStatus = async function (reportId, status) {
  if (!isSuperAdminRole(appState.userRole)) {
    showLightbox({ title: 'Access Denied', message: 'You do not have permission to update bug report statuses.', type: 'error' });
    return;
  }
  try {
    const res = await apiFetch('/api/bug-reports', {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: reportId, status })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      showToast(data.message || 'Bug report status updated.');
      loadBugTrackerSection();
    } else {
      showLightbox({ title: 'Update Failed', message: data.error || 'Could not update bug report status.', type: 'error' });
      loadBugTrackerSection();
    }
  } catch (e) {
    showLightbox({ title: 'Update Failed', message: 'Could not update bug report status.', type: 'error' });
  }
};

window.editBugReportNotes = async function (reportId) {
  if (!isSuperAdminRole(appState.userRole)) return;
  const r = (appState.bugReports || []).find(x => String(x.id) === String(reportId));
  if (!r) return;
  const result = await showCustomPrompt({
    title: 'Admin Notes',
    message: `Add or update internal review notes for "${r.subject || reportId}".`,
    confirmText: 'Save Notes',
    fields: [{ name: 'adminNotes', label: 'Admin Notes', type: 'textarea', value: r.adminNotes || '', placeholder: 'Internal review notes...' }]
  });
  if (!result || typeof result !== 'object') return;
  const notesVal = String(result.adminNotes ?? '');
  try {
    const res = await apiFetch('/api/bug-reports', {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: reportId, status: String(r.status || 'open'), adminNotes: notesVal })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      showToast('Admin notes saved.');
      loadBugTrackerSection();
    } else {
      showLightbox({ title: 'Save Failed', message: data.error || 'Could not save notes.', type: 'error' });
    }
  } catch (e) {
    showLightbox({ title: 'Save Failed', message: 'Could not save notes.', type: 'error' });
  }
};

window.viewTicketScreenshot = function (ticketId) {
  const t = (appState.supportTickets || []).find(x => String(x.id) === String(ticketId) || String(x.ticketId) === String(ticketId));
  const shot = t && String(t.screenshot || '');
  if (!shot) return;
  const img = document.getElementById('ticket-screenshot-img');
  if (!img) return;
  img.src = shot;
  const titleEl = document.getElementById('ticket-screenshot-title');
  if (titleEl) titleEl.textContent = `Ticket ${t.ticketId || t.id} — ${t.subject || ''}`;
  pushModalStack('ticket-screenshot-modal');
};

async function loadGenericOidcConfig() {
  if (!isSuperAdminRole(appState.userRole)) return;
  try {
    const res = await apiFetch('/api/admin/oidc-config');
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) return;
    const o = data.oidc || {};
    const setV = (id, val) => { const el = document.getElementById(id); if (el && document.activeElement !== el) el.value = val || ''; };
    const en = document.getElementById('cfg-oidc-enabled');
    if (en) en.checked = !!o.enabled;
    setV('cfg-oidc-issuer', o.issuer || '');
    setV('cfg-oidc-client-id', o.clientId || '');
    setV('cfg-oidc-label', o.providerLabel || 'OpenID Connect');
    setV('cfg-oidc-scopes', o.scopes || 'openid email profile');
    const sec = document.getElementById('cfg-oidc-client-secret');
    if (sec && document.activeElement !== sec) sec.value = o.clientSecretSet ? '••••••••' : '';
    const redir = document.getElementById('oidc-redirect-uri-display');
    if (redir && o.redirectUri) redir.textContent = o.redirectUri;
  } catch (e) {}
}

async function loadSecurityPolicySection() {
  if (!isSuperAdminRole(appState.userRole)) return;
  try {
    const res = await apiFetch('/api/admin/security-policy');
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) {
      showToast(data.error || 'Unable to load security policy.');
      return;
    }
    const p = data.policy || {};
    const setVal = (id, v) => { const el = document.getElementById(id); if (el) el.value = v; };
    const setChk = (id, v) => { const el = document.getElementById(id); if (el) el.checked = !!v; };
    setVal('sec-min-length', p.minLength ?? 6);
    setVal('sec-root-min-length', p.rootMinLength ?? 12);
    setVal('sec-history', p.historyCount ?? 3);
    setVal('sec-root-history', p.rootHistoryCount ?? 5);
    setVal('sec-max-fails', p.maxFailedAttempts ?? 10);
    setVal('sec-root-max-fails', p.rootMaxFailedAttempts ?? 5);
    setVal('sec-lockout', p.lockoutMinutes ?? 15);
    setVal('sec-root-lockout', p.rootLockoutMinutes ?? 30);
    setVal('sec-stepup', p.stepUpSeconds ?? 900);
    setChk('sec-req-upper', p.requireUpper !== false);
    setChk('sec-req-lower', p.requireLower !== false);
    setChk('sec-req-digit', p.requireDigit !== false);
    setChk('sec-req-special', !!p.requireSpecial);
    setChk('sec-root-req-special', p.rootRequireSpecial !== false);
    setChk('sec-mfa-global', !!p.mfaEnabledGlobally);
    setChk('sec-root-mfa-required', !!p.rootMfaRequired);
    const st = document.getElementById('sec-mfa-status');
    if (st) st.textContent = data.rootMfa?.enabled
      ? `Status: enabled${data.rootMfa.enabledAt ? ' since ' + data.rootMfa.enabledAt : ''}`
      : 'Status: disabled';
  } catch (e) {
    showToast('Unable to load security policy.');
  }
}

function setupSecurityPolicyHandlers() {
  document.getElementById('btn-save-security-policy')?.addEventListener('click', async () => {
    const confirmPassword = document.getElementById('sec-confirm-password')?.value || '';
    if (!confirmPassword) {
      showLightbox({ title: 'Password Required', message: 'Re-enter your password to save the security policy.', type: 'warning' });
      return;
    }
    const policy = {
      minLength: Number(document.getElementById('sec-min-length')?.value || 6),
      rootMinLength: Number(document.getElementById('sec-root-min-length')?.value || 12),
      historyCount: Number(document.getElementById('sec-history')?.value || 3),
      rootHistoryCount: Number(document.getElementById('sec-root-history')?.value || 5),
      maxFailedAttempts: Number(document.getElementById('sec-max-fails')?.value || 10),
      rootMaxFailedAttempts: Number(document.getElementById('sec-root-max-fails')?.value || 5),
      lockoutMinutes: Number(document.getElementById('sec-lockout')?.value || 15),
      rootLockoutMinutes: Number(document.getElementById('sec-root-lockout')?.value || 30),
      stepUpSeconds: Number(document.getElementById('sec-stepup')?.value || 900),
      requireUpper: !!document.getElementById('sec-req-upper')?.checked,
      requireLower: !!document.getElementById('sec-req-lower')?.checked,
      requireDigit: !!document.getElementById('sec-req-digit')?.checked,
      requireSpecial: !!document.getElementById('sec-req-special')?.checked,
      rootRequireSpecial: !!document.getElementById('sec-root-req-special')?.checked,
      mfaEnabledGlobally: !!document.getElementById('sec-mfa-global')?.checked,
      rootMfaRequired: !!document.getElementById('sec-root-mfa-required')?.checked,
    };
    const res = await apiFetch('/api/admin/security-policy', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ policy, confirmPassword })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      showToast('Security policy saved.');
      const pw = document.getElementById('sec-confirm-password');
      if (pw) pw.value = '';
      loadSecurityPolicySection();
    } else {
      showLightbox({ title: 'Save Failed', message: data.error || 'Could not save security policy.', type: 'error' });
    }
  });

  document.getElementById('btn-mfa-setup')?.addEventListener('click', async () => {
    const confirmPassword = document.getElementById('sec-confirm-password')?.value
      || document.getElementById('sec-mfa-confirm-password')?.value
      || '';
    if (!confirmPassword) {
      showLightbox({ title: 'Password Required', message: 'Enter your password (in the Save field or MFA confirm field) to begin MFA setup.', type: 'warning' });
      return;
    }
    const res = await apiFetch('/api/admin/security/mfa/setup', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ confirmPassword })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      const box = document.getElementById('sec-mfa-setup-box');
      if (box) box.classList.remove('hidden');
      const sec = document.getElementById('sec-mfa-secret');
      if (sec) sec.textContent = data.secret || '';
      showToast('MFA secret generated. Confirm with a 6-digit code.');
    } else {
      showLightbox({ title: 'MFA Setup Failed', message: data.error || 'Could not start MFA setup.', type: 'error' });
    }
  });

  document.getElementById('btn-mfa-enable')?.addEventListener('click', async () => {
    const confirmPassword = document.getElementById('sec-mfa-confirm-password')?.value
      || document.getElementById('sec-confirm-password')?.value
      || '';
    const mfaCode = document.getElementById('sec-mfa-code')?.value || '';
    const res = await apiFetch('/api/admin/security/mfa/enable', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ confirmPassword, mfaCode })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      showToast('Two-factor authentication enabled.');
      document.getElementById('sec-mfa-setup-box')?.classList.add('hidden');
      loadSecurityPolicySection();
    } else {
      showLightbox({ title: 'MFA Enable Failed', message: data.error || 'Invalid code or password.', type: 'error' });
    }
  });

  document.getElementById('btn-mfa-disable')?.addEventListener('click', async () => {
    const confirmPassword = document.getElementById('sec-confirm-password')?.value
      || document.getElementById('sec-mfa-confirm-password')?.value
      || '';
    if (!confirmPassword) {
      showLightbox({ title: 'Password Required', message: 'Enter your password to disable MFA.', type: 'warning' });
      return;
    }
    const res = await apiFetch('/api/admin/security/mfa/disable', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ confirmPassword })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      showToast('Two-factor authentication disabled.');
      loadSecurityPolicySection();
    } else {
      showLightbox({ title: 'MFA Disable Failed', message: data.error || 'Could not disable MFA.', type: 'error' });
    }
  });
}

window.downloadFullDatabaseBackup = async function (format = 'json') {
  if (!isSuperAdminRole(appState.userRole)) {
    showLightbox({ title: 'Not Permitted', message: 'Full platform database export is not available for your account.', type: 'warning' });
    return;
  }
  const res = await apiFetch(`/api/admin/backup?format=${encodeURIComponent(format)}`);
  if (!res.ok) {
    showToast('Database export failed.');
    return;
  }
  const blob = await res.blob();
  const ext = format === 'sql' ? 'sql' : (format === 'csv' ? 'csv' : 'json');
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `${String(appState.config?.appTitle || 'OxyFit').replace(/[^A-Za-z0-9]+/g, '_')}_Full_Database_${getTodayDateStr()}.${ext}`;
  a.click();
  showToast(`Downloaded full ${ext.toUpperCase()} database export.`);
};

window.setDangerWipeStep = function (stepNum) {
  [1, 2].forEach(n => {
    document.getElementById(`wipe-wizard-step-${n}`)?.classList.toggle('hidden', n !== stepNum);
  });
  const step3 = document.getElementById('danger-wipe-wizard-form');
  if (step3) step3.classList.toggle('hidden', stepNum !== 3);
  const b = document.getElementById('wipe-step-badge');
  if (b) b.textContent = `Step ${stepNum} of 3`;
};

window.validateWipeStep2 = function () {
  const inp = document.getElementById('wipe-confirm-phrase');
  const phrase = (inp?.value || '').trim().toUpperCase();
  if (inp) inp.value = phrase;
  if (phrase !== 'DESTROY ALL DATA') {
    showLightbox({ title: 'Phrase Mismatch', message: 'Please type exact phrase: DESTROY ALL DATA', type: 'warning' });
    return;
  }
  setDangerWipeStep(3);
};

window.renderIdFormatPreview = function () {
  const defaultOrg = String(appState.config?.appTitle || 'OxyFit').replace(/[^A-Za-z0-9]/g, '').toUpperCase() || 'OXYFIT';
  const org = (document.getElementById('idfmt-org')?.value || defaultOrg).toUpperCase().replace(/[^A-Z0-9]/g, '') || defaultOrg;
  const bp = (document.getElementById('idfmt-branch-prefix')?.value || 'B').toUpperCase().replace(/[^A-Z0-9]/g, '');
  const bd = Math.max(1, Math.min(5, parseInt(document.getElementById('idfmt-branch-digits')?.value || '3', 10) || 3));
  const df = document.getElementById('idfmt-date-format')?.value || 'YYYYMM';
  const sd = Math.max(2, Math.min(6, parseInt(document.getElementById('idfmt-seq-digits')?.value || '3', 10) || 3));
  const bSeg = bp + '1'.padStart(bd, '0');
  const now = new Date();
  const yyyy = String(now.getFullYear());
  const mm = String(now.getMonth() + 1).padStart(2, '0');
  const dd = String(now.getDate()).padStart(2, '0');
  let dSeg = yyyy + mm;
  if (df === 'YYYY') dSeg = yyyy;
  else if (df === 'YYMM') dSeg = yyyy.slice(2) + mm;
  else if (df === 'YYYYMMDD') dSeg = yyyy + mm + dd;
  else if (df === 'NONE') dSeg = '';
  const seq = '1'.padStart(sd, '0');

  const entities = {
    staff: (document.getElementById('idfmt-ent-staff')?.value || 'STF').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'STF',
    student: (document.getElementById('idfmt-ent-student')?.value || 'STD').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'STD',
    ticket: (document.getElementById('idfmt-ent-ticket')?.value || 'TKT').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'TKT',
    admission: (document.getElementById('idfmt-ent-admission')?.value || 'ADM').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'ADM',
    exam: (document.getElementById('idfmt-ent-exam')?.value || 'EXM').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'EXM',
    invoice: (document.getElementById('idfmt-ent-invoice')?.value || 'INV').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'INV',
    expense: (document.getElementById('idfmt-ent-expense')?.value || 'EXP').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'EXP',
    ledger: (document.getElementById('idfmt-ent-ledger')?.value || 'LED').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'LED',
    salary: (document.getElementById('idfmt-ent-salary')?.value || 'SAL').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'SAL',
    enquiry: (document.getElementById('idfmt-ent-enquiry')?.value || 'ENQ').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'ENQ'
  };

  const liveEl = document.getElementById('idfmt-live-preview');
  if (liveEl) liveEl.textContent = `${org}${bSeg}${entities.student}${dSeg}${seq}`;
  const badgesEl = document.getElementById('idfmt-sample-badges');
  if (badgesEl) {
    badgesEl.innerHTML = Object.entries(entities).map(([k, code]) =>
      `<span class="px-2 py-0.5 bg-white border border-slate-200 rounded-[12px]"><strong>${escHtml(k.toUpperCase())}:</strong> ${escHtml(org + bSeg + code + dSeg + seq)}</span>`
    ).join('');
  }
};

function loadAdminIdFormatsForm() {
  const cfg = appState.idFormats || appState.config?.id_format_config;
  if (!cfg || !document.getElementById('idfmt-org')) return;
  document.getElementById('idfmt-org').value = cfg.orgPrefix || String(appState.config?.appTitle || 'OxyFit').replace(/[^A-Za-z0-9]/g, '').toUpperCase() || 'OXYFIT';
  document.getElementById('idfmt-branch-prefix').value = cfg.branchPrefix ?? 'B';
  document.getElementById('idfmt-branch-digits').value = cfg.branchDigits ?? 3;
  document.getElementById('idfmt-date-format').value = cfg.dateFormat || 'YYYYMM';
  document.getElementById('idfmt-seq-digits').value = cfg.seqDigits ?? 3;
  const ents = cfg.entities || {};
  ['staff', 'student', 'ticket', 'admission', 'exam', 'invoice', 'expense', 'ledger', 'salary', 'enquiry'].forEach(k => {
    const el = document.getElementById(`idfmt-ent-${k}`);
    if (el && ents[k]) el.value = ents[k];
  });
  renderIdFormatPreview();
}

async function loadAdminPaymentGateway() {
  if (!isSuperAdminRole(appState.userRole)) return;
  try {
    const res = await apiFetch('/api/admin/payment-gateway');
    const data = await res.json();
    if (!res.ok || !data.success) return;
    const gw = data.gateway || {};
    const setV = (id, v) => { const el = document.getElementById(id); if (el && document.activeElement !== el) el.value = v || ''; };
    const chk = document.getElementById('pg-enabled');
    const pending = chk ? chk.dataset.pending === '1' : false;
    if (chk && !pending) chk.checked = String(gw.enabled) === '1' || gw.enabled === true;
    setV('pg-provider', gw.provider || 'razorpay');
    setV('pg-mode', gw.mode || 'test');
    setV('pg-currency', gw.currency || 'INR');
    setV('pg-key-id', gw.keyId || '');
    setV('pg-key-secret', '');
    setV('pg-webhook-secret', '');
    setV('pg-client-id', '');
    setV('pg-hmac-key', '');
    setV('pg-merchant-id', '');
    setV('pg-item-code', gw.itemCode || 'DIRECT');
    setV('pg-uat-prefix', gw.uatPrefix || '');
    setV('pg-merchant-logo', gw.merchantLogo || '');
    setV('pg-sdk-base', gw.sdkBase || '');
    setV('pg-retry-count', gw.retryCount !== undefined && gw.retryCount !== '' ? gw.retryCount : '3');
    const childSel = document.getElementById('pg-child-window');
    if (childSel) childSel.value = String(gw.childWindow === true || gw.childWindow === 'true' ? 'true' : 'false');
    if (chk) chk.dataset.confirmed = (chk.checked ? '1' : '0');
    const badge = document.getElementById('pg-ready-badge');
    const ready = Boolean(gw.providerReady);
    if (badge) {
      badge.textContent = ready ? 'Credentials present' : 'Incomplete';
      badge.className = `text-[11px] px-2.5 py-0.5 rounded-xl ${ready ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'}`;
      badge.title = ready ? 'Stored credentials look complete — not a live provider connection test.' : 'Save required credentials for the selected gateway.';
    }
    const siteUrlLabel = document.getElementById('pg-site-url-label');
    if (siteUrlLabel && data.siteUrl) siteUrlLabel.textContent = data.siteUrl;
    appState.paymentGatewayLinks = data.links || null;
    appState.paymentGatewayReady = ready;
    appState.paymentGatewayProvider = gw.provider || document.getElementById('pg-provider')?.value || 'razorpay';
    renderGatewayLinks();
    if (typeof window.onPaymentProviderChange === 'function') window.onPaymentProviderChange();
  } catch (e) {}
}

window.togglePaymentGatewayEnabled = async function (checked) {
  // Single-click toggle with re-entry guard so rapid clicks never race each other.
  const chk = document.getElementById('pg-enabled');
  if (chk && chk.dataset.pending === '1') {
    chk.checked = chk.dataset.confirmed === '1';
    return;
  }
  const previous = chk ? !checked : false;
  if (chk) {
    chk.dataset.pending = '1';
    chk.dataset.confirmed = checked ? '1' : '0';
    chk.checked = !!checked;
    chk.disabled = true;
  }
  try {
    const payload = {
      enabled: !!checked,
      provider: document.getElementById('pg-provider')?.value || 'razorpay',
      mode: document.getElementById('pg-mode')?.value || 'test',
      keyId: document.getElementById('pg-key-id')?.value.trim() || '',
      keySecret: document.getElementById('pg-key-secret')?.value.trim() || ''
    };
    const res = await apiFetch('/api/admin/payment-gateway', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      showToast(checked ? 'Online payment gateway enabled for member portal.' : 'Online payment gateway disabled.');
    } else {
      if (chk) {
        chk.dataset.confirmed = previous ? '1' : '0';
        chk.checked = previous;
      }
      showLightbox({ title: 'Gateway Error', message: data.error || 'Could not update gateway settings.', type: 'error' });
    }
  } catch (e) {
    if (chk) {
      chk.dataset.confirmed = previous ? '1' : '0';
      chk.checked = previous;
    }
    showLightbox({ title: 'Gateway Error', message: 'Network error — gateway setting not changed.', type: 'error' });
  } finally {
    if (chk) {
      chk.dataset.pending = '0';
      chk.disabled = false;
    }
  }
};

// ==========================================
// ADMIN: MEMBER MANUAL PAYMENT VERIFICATION QUEUE
// ==========================================
window.loadAdminPaymentOrders = async function () {
  const tbody = document.getElementById('admin-payment-orders-table-body');
  if (tbody && !appState.paymentOrders.length && !(appState.partialRequests || []).length) {
    tbody.innerHTML = `<tr><td colspan="9" class="py-8 text-center text-slate-400 text-xs">Loading payments...</td></tr>`;
  }
  const status = document.getElementById('admin-orders-status-filter')?.value || 'all';
  const provider = document.getElementById('admin-orders-provider-filter')?.value || 'all';
  const branch = appState.activeBranchId || 'all';
  const orderStatus = { pending: 'pending', approved: 'paid', rejected: 'failed', expired: 'expired' }[status] || 'all';
  const partialStatus = { pending: 'requested', approved: 'approved', rejected: 'rejected', expired: 'expired' }[status] || 'all';
  const qs = new URLSearchParams({ status: orderStatus, provider, branch });
  const getJson = async (url) => {
    try {
      const res = await apiFetch(url);
      return { res, data: await res.json().catch(() => ({})) };
    } catch (_) { return { res: null, data: {} }; }
  };
  const [ord, par] = await Promise.all([
    getJson(`/api/admin/payment-orders?${qs.toString()}`),
    getJson(`/api/admin/partial-payments?status=${encodeURIComponent(partialStatus)}&branch=${encodeURIComponent(branch)}`)
  ]);
  if (!ord.res) { appState.paymentOrders = []; renderAdminPaymentOrdersTable('Network error while loading payments.'); return; }
  appState.paymentOrders = (ord.res.ok && ord.data.success) ? (ord.data.orders || []) : [];
  appState.partialAllowed = !!par.res && par.res.status !== 403;
  appState.partialRequests = (appState.partialAllowed && par.res.ok && par.data.success) ? (par.data.requests || []) : [];
  document.querySelector('#pv-tabs [data-pv-tab="partial"]')?.classList.toggle('hidden', !appState.partialAllowed);
  if (!appState.partialAllowed && appState.pvTab === 'partial') appState.pvTab = 'all';
  const oc = document.getElementById('pv-count-orders');
  if (oc) oc.textContent = String(appState.paymentOrders.filter(o => String(o.status || '').toLowerCase() === 'pending' && o.stage !== 'awaiting_payment').length || '');
  const pc = document.getElementById('pv-count-partial');
  if (pc) pc.textContent = String(appState.partialRequests.filter(r => r.status === 'requested').length || '');
  if (!ord.res.ok || !ord.data.success) {
    if (ord.res.status !== 403 && ord.data.error) showToast(ord.data.error);
    if (!appState.partialRequests.length) { renderAdminPaymentOrdersTable(ord.data.error || 'Could not load payments.'); return; }
  }
  applyPaymentVerificationTab();
};

function getPaymentOrderStatusBadge(status, stage = '') {
  let st = String(status || 'pending').toLowerCase();
  if (st === 'pending' && stage === 'awaiting_payment') st = 'awaiting_payment';
  const map = {
    awaiting_payment: ['Awaiting', 'bg-slate-50 text-slate-600 border-slate-200'],
    pending: ['Verifying', 'bg-amber-50 text-amber-700 border-amber-200'],
    paid: ['Approved', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
    failed: ['Rejected', 'bg-red-50 text-red-700 border-red-200'],
    expired: ['Expired', 'bg-slate-100 text-slate-600 border-slate-200']
  };
  const [label, cls] = map[st] || [st, map.pending[1]];
  return `<span class="px-2 py-0.5 text-[10px] font-medium uppercase rounded-[12px] border ${cls}">${escHtml(label)}</span>`;
}

function paymentRowOpenAttrs(type, id) {
  const t = escHtml(type);
  const jsId = escHtmlJs(String(id || ''));
  return `data-payment-open="${t}" data-payment-id="${escHtml(String(id || ''))}" tabindex="0" role="link" aria-label="Open member profile for this ${type === 'partial' ? 'partial payment request' : 'payment'}" onclick="if(!event.target.closest('button,a,input,.oxy-row-actions'))openPaymentVerificationContext('${t}','${jsId}')" onkeydown="if((event.key==='Enter'||event.key===' ')&&!event.target.closest('button,a,input,.oxy-row-actions')){event.preventDefault();openPaymentVerificationContext('${t}','${jsId}');}"`;
}

function renderAdminPaymentOrdersTable(errorMessage = '') {
  const tbody = document.getElementById('admin-payment-orders-table-body');
  if (!tbody) return;
  const canManage = isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole) || canUserAccessModule('financials', 'manage');
  if (errorMessage) {
    tbody.innerHTML = `<tr><td colspan="9" class="py-8 text-center text-slate-500 text-xs">${escHtml(errorMessage)}</td></tr>`;
    return;
  }
  const tab = appState.pvTab || 'all';
  const providerLabel = (p) => {
    const k = String(p || '').toLowerCase();
    const map = { upi: 'UPI', bank_transfer: 'Bank Transfer', netbanking: 'Net Banking', razorpay: 'Razorpay', stripe: 'Stripe', cashfree: 'Cashfree', billdesk: 'BillDesk' };
    return map[k] || (k ? k.charAt(0).toUpperCase() + k.slice(1) : 'Manual');
  };
  const typeBadge = (kind) => kind === 'partial'
    ? '<span class="inline-flex items-center gap-1 px-2 py-0.5 text-[10px] font-semibold rounded-[12px] bg-indigo-50 text-indigo-700 border border-indigo-200"><span class="material-symbols-outlined text-[13px]">call_split</span>Partial request</span>'
    : '<span class="inline-flex items-center gap-1 px-2 py-0.5 text-[10px] font-semibold rounded-[12px] bg-emerald-50 text-emerald-700 border border-emerald-200"><span class="material-symbols-outlined text-[13px]">payments</span>Payment</span>';
  const memberCell = (name, id) => `<td><div class="font-medium text-slate-800 truncate">${escHtml(name || '—')}</div><div class="text-[10px] text-slate-400 font-mono truncate">${escHtml(id || '—')}</div></td>`;
  const branchCell = (b) => `<td><span class="px-2 py-0.5 text-[10px] font-medium rounded-[12px] bg-slate-100 text-slate-600 border border-slate-200">${escHtml(oxyfitBranchOrDefault(b))}</span></td>`;
  const partialBadge = { requested: ['Awaiting', 'bg-amber-50 text-amber-700 border-amber-200'], approved: ['Approved', 'bg-emerald-50 text-emerald-700 border-emerald-200'], rejected: ['Declined', 'bg-red-50 text-red-700 border-red-200'], expired: ['Expired', 'bg-slate-100 text-slate-600 border-slate-200'], revoked: ['Revoked', 'bg-slate-100 text-slate-600 border-slate-200'] };
  const rows = [];
  if (tab !== 'partial') {
    (appState.paymentOrders || []).forEach(o => {
      const st = String(o.status || 'pending').toLowerCase();
      const id = String(o.id || '');
      const recorded = o.recordedInvoiceId ? String(o.recordedInvoiceId) : (o.invoiceId ? String(o.invoiceId) : '');
      const items = [];
      if (st === 'pending' && canManage) {
        items.push({ icon: 'check_circle', label: 'Approve & Record Fee', onclick: `approvePaymentOrder('${escHtmlJs(id)}')` });
        items.push({ icon: 'cancel', label: 'Reject Payment', danger: true, onclick: `rejectPaymentOrder('${escHtmlJs(id)}')` });
      }
      if (st === 'paid' && recorded) items.push({ icon: 'receipt_long', label: 'View Receipt', onclick: `openReceiptModal('${escHtmlJs(recorded)}')` });
      if (o.studentId) items.push({ icon: 'person', label: 'Open Member', onclick: `openStudentProfileFromOrder('${escHtmlJs(o.studentId)}','${escHtmlJs(id)}','order')` });
      const amount = Number(o.finalPaid ?? o.orderAmount ?? 0);
      rows.push({ ts: String(o.createdAt || ''), html: `
    <tr class="hover:bg-slate-50" ${paymentRowOpenAttrs('order', id)}>
      <td>${typeBadge('order')}<div class="text-[10px] font-mono text-slate-400 mt-1 truncate">${escHtml(id)}</div></td>
      ${memberCell(o.studentName, o.studentId)}
      ${branchCell(o.branchId)}
      <td class="font-bold text-slate-900">${escHtml(formatMoney(amount))}${o.partialApprovalId ? '<div class="text-[10px] font-medium text-indigo-600">Approved partial</div>' : ''}</td>
      <td class="font-medium text-slate-700">${escHtml(providerLabel(o.provider))}</td>
      <td class="font-mono text-[11px] text-slate-700 truncate">${escHtml(o.transactionRef || o.customerUpi || '—')}</td>
      <td class="text-[10px] text-slate-500">${escHtml(String(o.createdAt || '').replace('T', ' ').slice(0, 16))}</td>
      <td>${getPaymentOrderStatusBadge(st, o.stage)}${st === 'failed' && o.failureReason ? `<div class="text-[10px] text-slate-400 mt-0.5">${escHtml(o.failureReason)}</div>` : ''}</td>
      <td class="text-right">${oxyfitRowActionsHtml(items)}</td>
    </tr>` });
    });
  }
  if (tab !== 'orders' && appState.partialAllowed !== false) {
    (appState.partialRequests || []).forEach(r => {
      const items = [];
      if (r.status === 'requested') {
        items.push({ icon: 'check_circle', label: 'Approve', onclick: `decidePartialRequest('${escHtmlJs(r.id)}','approve')` });
        items.push({ icon: 'cancel', label: 'Decline', danger: true, onclick: `decidePartialRequest('${escHtmlJs(r.id)}','reject')` });
      } else if (r.status === 'approved') {
        items.push({ icon: 'block', label: 'Revoke', danger: true, onclick: `decidePartialRequest('${escHtmlJs(r.id)}','revoke')` });
      }
      if (r.studentId) items.push({ icon: 'person', label: 'Open Member', onclick: `openStudentProfileFromOrder('${escHtmlJs(r.studentId)}','${escHtmlJs(r.id)}','partial')` });
      const [label, cls] = partialBadge[r.status] || partialBadge.expired;
      rows.push({ ts: String(r.createdAt || ''), html: `
    <tr class="hover:bg-slate-50" ${paymentRowOpenAttrs('partial', r.id)}>
      <td>${typeBadge('partial')}</td>
      ${memberCell(r.studentName, r.studentId)}
      ${branchCell(r.branchId)}
      <td class="font-bold text-slate-900">${escHtml(formatMoney(r.status === 'approved' ? r.approvedAmount : r.requestedAmount))}${r.status === 'approved' && Number(r.approvedAmount) !== Number(r.requestedAmount) ? `<div class="text-[10px] text-slate-400">requested ${escHtml(formatMoney(r.requestedAmount))}</div>` : ''}</td>
      <td class="text-slate-600 whitespace-normal">${escHtml(r.reason || '—')}</td>
      <td class="text-[11px] text-slate-400">—</td>
      <td class="text-[10px] text-slate-500">${escHtml(String(r.createdAt || '').replace('T', ' ').slice(0, 16))}</td>
      <td><span class="px-2 py-0.5 text-[10px] font-medium uppercase rounded-[12px] border ${cls}">${escHtml(label)}</span>${r.decidedByName ? `<div class="text-[10px] text-slate-400 mt-0.5">by ${escHtml(r.decidedByName)}</div>` : ''}</td>
      <td class="text-right">${oxyfitRowActionsHtml(items)}</td>
    </tr>` });
    });
  }
  if (!rows.length) {
    const empty = { all: 'No payments or partial requests match the selected filters.', orders: 'No payments match the selected filters.', partial: 'No partial payment requests match the selected filters.' }[tab];
    tbody.innerHTML = `<tr><td colspan="9" class="py-8 text-center text-slate-400 text-xs">${escHtml(empty)}</td></tr>`;
    return;
  }
  rows.sort((a, b) => b.ts.localeCompare(a.ts));
  tbody.innerHTML = rows.map(r => r.html).join('');
}

const PLAN_FEE_KEYS = ['regFee', 'uniformFee', 'monthlyFee', 'quarterlyFee', 'halfYearlyFee', 'yearlyFee'];

window.loadPlanFees = async function () {
  try {
    const res = await apiFetch('/api/tenant/fees');
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) { showToast(data.error || 'Could not load plan fees.'); return; }
    PLAN_FEE_KEYS.forEach(k => {
      const el = document.getElementById(`fee-${k}`);
      const v = Number(data.fees?.[k] || 0);
      if (el) el.value = v > 0 ? String(v) : '';
    });
    updatePlanFeePreview();
  } catch (_) { showToast('Network error — could not load plan fees.'); }
};

window.updatePlanFeePreview = function () {
  const val = (k) => Math.max(0, parseFloat(document.getElementById(`fee-${k}`)?.value || '0') || 0);
  const oneTime = val('regFee') + val('uniformFee');
  const monthly = val('monthlyFee');
  const sym = (formatMoney(0).match(/^[^\d\s-]+/) || ['₹'])[0];
  document.querySelectorAll('#admin-sec-plans [data-cur-symbol]').forEach(el => { el.textContent = sym; });
  const rows = [];
  document.querySelectorAll('#admin-sec-plans [data-plan-card]').forEach(card => {
    const key = card.dataset.planCard;
    const months = parseInt(card.dataset.months, 10) || 1;
    const price = val(key);
    const state = card.querySelector('[data-plan-state]');
    const meta = card.querySelector('[data-plan-meta]');
    card.classList.toggle('is-off', price <= 0);
    if (state) { state.textContent = price > 0 ? 'Offered' : 'Hidden'; state.className = `oxy-plan-state ${price > 0 ? 'is-on' : ''}`; }
    if (meta) {
      if (price <= 0) meta.textContent = 'Not shown on the registration form';
      else if (months === 1) meta.textContent = `${formatMoney(price)} per month`;
      else {
        const perMonth = price / months;
        const saving = monthly > 0 ? Math.round((1 - price / (monthly * months)) * 100) : 0;
        meta.innerHTML = `${escHtml(formatMoney(Math.round(perMonth)))} per month${saving > 0 ? ` <span class="oxy-plan-save">Save ${saving}%</span>` : (saving < 0 && monthly > 0 ? ` <span class="oxy-plan-warn">Costs more than monthly</span>` : '')}`;
      }
    }
    if (price > 0) rows.push(`<li class="flex items-center justify-between gap-2 p-2.5 rounded-xl bg-slate-50 border border-slate-200"><span class="font-semibold text-slate-700">${escHtml(card.querySelector('h5')?.textContent || key)}</span><span class="font-bold text-slate-900">${escHtml(formatMoney(price + oneTime))}</span></li>`);
  });
  const list = document.getElementById('plan-fee-preview');
  if (list) list.innerHTML = rows.length ? rows.join('') + (oneTime > 0 ? `<li class="text-[10px] text-slate-500 px-1">Includes ${escHtml(formatMoney(oneTime))} one-time charges.</li>` : '') : '<li class="text-[11px] text-slate-500 p-2.5 rounded-xl bg-amber-50 border border-amber-200">No plans are offered yet. Set a price for at least one plan.</li>';
};

window.savePlanFees = async function () {
  const body = {};
  PLAN_FEE_KEYS.forEach(k => { body[k] = parseFloat(document.getElementById(`fee-${k}`)?.value || '0') || 0; });
  try {
    const res = await apiFetch('/api/tenant/fees', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) { showLightbox({ title: 'Not Saved', message: data.error || 'Could not save plan fees.', type: 'error' }); return; }
    Object.assign(appState.config, data.fees || {});
    if (typeof populateRegistrationPlans === 'function') populateRegistrationPlans();
    showToast(data.message || 'Plan fees saved.');
  } catch (_) { showToast('Network error — plan fees not saved.'); }
};

window.loadTaxSettings = async function () {
  const sel = document.getElementById('tax-inst-select');
  if (!sel) return;
  try {
    const res = await apiFetch('/api/admin/tax-settings');
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) { showToast(data.error || 'Could not load tax settings.'); return; }
    appState.taxSettings = data.institutions || [];
    const cur = sel.value;
    sel.innerHTML = appState.taxSettings.map(i => `<option value="${escHtml(i.institutionId)}">${escHtml(i.name)}</option>`).join('');
    if (cur && appState.taxSettings.some(i => i.institutionId === cur)) sel.value = cur;
    renderTaxSettingsForm();
  } catch (_) { showToast('Network error — could not load tax settings.'); }
};

window.renderTaxSettingsForm = function () {
  const id = document.getElementById('tax-inst-select')?.value;
  const t = (appState.taxSettings || []).find(i => i.institutionId === id) || {};
  const set = (el, v) => { const n = document.getElementById(el); if (n) n.value = v ?? ''; };
  const en = document.getElementById('tax-enabled');
  if (en) en.checked = !!t.enabled;
  set('tax-label', t.label || 'GST');
  set('tax-id', t.taxId || '');
  set('tax-rate', t.rate ? String(t.rate) : '');
  set('tax-legal-name', t.legalName || '');
  updateTaxPreview();
};

function updateTaxPreview() {
  const box = document.getElementById('tax-preview');
  if (!box) return;
  const on = document.getElementById('tax-enabled')?.checked;
  const rate = parseFloat(document.getElementById('tax-rate')?.value || '0') || 0;
  const label = (document.getElementById('tax-label')?.value || 'GST').toUpperCase();
  if (!on || rate <= 0) { box.textContent = 'Tax is off — receipts are issued as plain payment receipts.'; return; }
  const gross = 1000;
  const taxable = Math.round(gross * 100 / (100 + rate) * 100) / 100;
  const tax = Math.round((gross - taxable) * 100) / 100;
  const split = label === 'GST' ? ` (CGST ${formatMoney(tax / 2)} + SGST ${formatMoney(tax - tax / 2)})` : '';
  box.textContent = `Example: a ${formatMoney(gross)} fee prints as taxable value ${formatMoney(taxable)} + ${label} ${rate}% ${formatMoney(tax)}${split}.`;
}
['tax-enabled', 'tax-rate', 'tax-label'].forEach(id => document.addEventListener('input', (e) => { if (e.target && e.target.id === id) updateTaxPreview(); }));
document.addEventListener('change', (e) => { if (e.target && e.target.id === 'tax-enabled') updateTaxPreview(); });

window.saveTaxSettings = async function () {
  const body = {
    institutionId: document.getElementById('tax-inst-select')?.value || '',
    enabled: !!document.getElementById('tax-enabled')?.checked,
    label: document.getElementById('tax-label')?.value.trim() || 'GST',
    taxId: document.getElementById('tax-id')?.value.trim() || '',
    rate: parseFloat(document.getElementById('tax-rate')?.value || '0') || 0,
    legalName: document.getElementById('tax-legal-name')?.value.trim() || ''
  };
  try {
    const res = await apiFetch('/api/admin/tax-settings', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) { showLightbox({ title: 'Not Saved', message: data.error || 'Could not save tax settings.', type: 'error' }); return; }
    showToast(data.message || 'Tax settings saved.');
    await loadTaxSettings();
  } catch (_) { showToast('Network error — tax settings not saved.'); }
};

function applyPaymentVerificationTab() {
  const tab = appState.pvTab || 'all';
  document.querySelectorAll('#pv-tabs [data-pv-tab]').forEach(b => b.classList.toggle('active', b.dataset.pvTab === tab));
  const prov = document.getElementById('admin-orders-provider-filter');
  if (prov) prov.classList.toggle('hidden', tab === 'partial');
  const sum = document.getElementById('pv-summary');
  if (sum) sum.classList.toggle('hidden', tab === 'orders');
  renderAdminPaymentOrdersTable();
}

window.setPaymentVerificationTab = function (tab) {
  appState.pvTab = ['all', 'orders', 'partial'].includes(tab) ? tab : 'all';
  applyPaymentVerificationTab();
};

window.loadAdminPartialRequests = () => window.loadAdminPaymentOrders();

window.decidePartialRequest = async function (id, decision) {
  const r = (appState.partialRequests || []).find(x => x.id === id);
  if (!r) return;
  const fields = [{ name: 'note', label: decision === 'approve' ? 'Note for the member (optional)' : 'Reason', type: 'textarea', value: '', placeholder: decision === 'approve' ? 'e.g. Balance due by month end' : 'Explain the decision' }];
  if (decision === 'approve') fields.unshift({ name: 'approvedAmount', label: 'Approved amount', type: 'number', value: String(r.requestedAmount || ''), required: true });
  const titles = { approve: 'Approve Partial Payment', reject: 'Decline Partial Payment', revoke: 'Revoke Approval' };
  const result = await showCustomPrompt({
    title: titles[decision],
    message: `${r.studentName || r.studentId} requested ${formatMoney(r.requestedAmount)}.`,
    confirmText: titles[decision].split(' ')[0],
    fields
  });
  if (!result) return;
  try {
    const res = await apiFetch('/api/admin/partial-payments/decide', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id, decision, note: String(result.note || '').trim(), approvedAmount: parseFloat(result.approvedAmount || r.requestedAmount) || 0 })
    });
    const data = await res.json().catch(() => ({}));
    showToast(data.message || data.error || 'Done.');
    if (res.ok) loadAdminPartialRequests();
  } catch (_) { showToast('Network error — please try again.'); }
};

window.openStudentProfileFromOrder = function (studentId, recordId, recordType = 'order') {
  if (recordId) {
    openPaymentVerificationContext(recordType, recordId);
    return;
  }
  if (!studentId) return;
  const row = (appState.students || []).find(s => String(s.studentId) === String(studentId) || String(s.id) === String(studentId));
  const key = row ? (row.id || row.studentId) : studentId;
  if (typeof openStudentDetailsModal === 'function') openStudentDetailsModal(key);
  else switchTab('directory');
};

function findStudentForProfile(studentKey) {
  return (appState.students || []).find(s => String(s.id) === String(studentKey) || String(s.studentId) === String(studentKey)) || null;
}

function parseMemberProfileRouteHash(rawHash = (window.location.hash || '')) {
  const h = String(rawHash || '').replace(/^#/, '');
  if (!h) return null;
  const decode = (v) => { try { return decodeURIComponent(v); } catch (_) { return v; } };
  const parts = h.split('/').map(decode).filter((p, i) => i < 2 || p !== '');
  if (parts[0] === 'member-profile' && parts[1]) {
    const route = { studentKey: parts[1], payment: null };
    if (parts[2] === 'txn' && parts[3] && parts[4]) route.payment = { type: parts[3], id: parts[4] };
    return route;
  }
  if (parts[0] === 'directory' && parts[1] === 'profile' && parts[2]) {
    const route = { studentKey: parts[2], payment: null };
    if (parts[3] === 'txn' && parts[4] && parts[5]) route.payment = { type: parts[4], id: parts[5] };
    return route;
  }
  return null;
}

function buildMemberProfileHash(studentKey, payment) {
  let hash = `#member-profile/${encodeURIComponent(String(studentKey || ''))}`;
  if (payment && payment.type && payment.id) {
    hash += `/txn/${encodeURIComponent(payment.type)}/${encodeURIComponent(payment.id)}`;
  }
  return hash;
}

function profileUnderlyingRoute() {
  if (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) {
    return canUserAccessModule('students', 'view') && isTabAllowedForRole('directory', appState.userRole)
      ? { tab: 'directory' }
      : { tab: 'admin-settings', sec: 'orders' };
  }
  if (isTabAllowedForRole('directory', appState.userRole)) return { tab: 'directory' };
  return { tab: getFirstAllowedTabForRole(appState.userRole) };
}

window.openPaymentVerificationContext = async function (type, id, opts = {}) {
  const kind = String(type || 'order').toLowerCase() === 'partial' ? 'partial' : 'order';
  const recordId = String(id || '').trim();
  if (!recordId) return;
  const qs = new URLSearchParams({ type: kind, id: recordId });
  let data = null;
  try {
    const res = await apiFetch(`/api/admin/payment-orders/context?${qs.toString()}`);
    data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) {
      showLightbox({ title: 'Payment Context Unavailable', message: data.error || 'Could not open this payment record.', type: 'error' });
      return;
    }
  } catch (_) {
    showLightbox({ title: 'Network Error', message: 'Could not load the payment record. Please try again.', type: 'error' });
    return;
  }
  const student = data.student || (data.order && findStudentForProfile(data.order.studentId)) || (data.partial && findStudentForProfile(data.partial.studentId));
  if (!student) {
    showLightbox({ title: 'Member Not Found', message: 'This payment is not linked to a member profile you can access.', type: 'warning' });
    return;
  }
  const studentKey = String(student.id || student.studentId || '');
  const payment = { type: kind, id: recordId };
  const underlying = profileUnderlyingRoute();
  const from = { tab: 'admin-settings', sec: 'orders' };

  if (window.history && window.history.pushState && !opts.skipHistory) {
    const state = { tab: underlying.tab, sec: underlying.sec || null, profile: studentKey, payment, from };
    window.history.pushState(state, '', buildMemberProfileHash(studentKey, payment));
  }
  if (underlying.tab === 'admin-settings') {
    if (appState.activeTab !== 'admin-settings' || appState.activeAdminSec !== (underlying.sec || 'orders')) {
      switchAdminSection(underlying.sec || 'orders', false);
    }
  } else if (!isSuperAdminRole(appState.userRole)) {
    switchTab(underlying.tab, false);
  }
  await openStudentDetailsModal(studentKey, {
    paymentContext: data,
    member: student,
    fromPaymentVerification: true,
    skipHistory: true
  });
};

async function restoreMemberProfileFromLocation() {
  const route = parseMemberProfileRouteHash();
  if (!route) return false;
  if (!canUserAccessModule('students', 'view')) {
    try { window.history.replaceState(null, '', appPath()); } catch (_) {}
    return false;
  }
  const routeState = window.history.state || null;
  const underlying = routeState && routeState.tab
    ? (routeState.tab === 'admin-settings'
        ? { tab: 'admin-settings', sec: routeState.sec || 'orders' }
        : { tab: routeState.tab, sec: routeState.sec || null })
    : profileUnderlyingRoute();
  if (underlying.tab === 'admin-settings') {
    if (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) switchAdminSection(underlying.sec || 'orders', false);
    else switchTab('directory', false);
  } else if (underlying.tab === 'directory' && !isSuperAdminRole(appState.userRole)) {
    switchTab('directory', false);
  }
  if (route.payment) {
    await openPaymentVerificationContext(route.payment.type, route.payment.id, { skipHistory: true });
    return true;
  }
  const member = findStudentForProfile(route.studentKey);
  if (member) {
    await openStudentDetailsModal(member.id || member.studentId, { skipHistory: true });
    return true;
  }
  return false;
}
window.restoreMemberProfileFromLocation = restoreMemberProfileFromLocation;

window.returnFromPaymentVerification = function () {
  const st = window.history.state;
  closeSpecificModal('student-details-modal');
  appState.currentProfilePaymentContext = null;
  if (st && st.from) {
    // The previous history entry is the verification queue we navigated from.
    if (window.history.length > 1) { window.history.back(); return; }
  }
  if (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) {
    if (window.history && window.history.replaceState) {
      try { window.history.replaceState({ tab: 'admin-settings', sec: 'orders' }, '', '#admin-settings/orders'); } catch (_) {}
    }
    switchAdminSection('orders', false);
  } else if (isTabAllowedForRole('directory', appState.userRole)) {
    switchTab('directory', false);
  }
};

window.approvePaymentOrder = async function (orderId) {
  const order = (appState.paymentOrders || []).find(o => String(o.id) === String(orderId));
  if (!order) { showToast('Payment order not found.'); return; }
  const amount = Number(order.finalPaid ?? order.orderAmount ?? 0);
  const result = await showCustomPrompt({
    title: 'Approve Payment & Record Fee',
    message: `Confirm receipt of ${formatMoney(amount)} from ${order.studentName || 'student'} (${order.studentId || '—'}) via ${order.provider === 'upi' ? 'UPI' : (order.provider === 'netbanking' ? 'Net Banking' : 'Bank Transfer')}. Approving records the fee receipt and clears dues.`,
    confirmText: 'Approve & Record Fee',
    fields: [
      { name: 'transactionRef', label: order.provider === 'upi' ? 'UPI Reference / UTR (optional)' : 'Transaction Reference / UTR', type: 'text', value: order.transactionRef || '', required: order.provider !== 'upi', placeholder: order.provider === 'upi' ? 'Leave blank if confirmed in your UPI / bank app' : 'Enter the bank reference' },
      { name: 'reason', label: 'Verification Note (optional)', type: 'textarea', value: '', placeholder: 'Internal note for audit trail' }
    ]
  });
  if (!result) return;
  const ref = String(result.transactionRef || '').trim();
  if (!ref && order.provider !== 'upi') { showToast('Transaction reference / UTR is required.'); return; }
  try {
    const res = await apiFetch('/api/admin/payment-orders/verify', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ orderId, action: 'approve', transactionRef: ref, reason: String(result.reason || '').trim() })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      showLightbox({ title: data.alreadyRecorded ? 'Already Verified' : 'Payment Approved', message: data.message || 'Payment verified and recorded.', type: 'success' });
      await loadAdminPaymentOrders();
      try { await loadDatabase(); } catch (e) {}
    } else {
      showLightbox({ title: 'Approval Failed', message: data.error || 'Could not approve this payment order.', type: 'error' });
    }
  } catch (e) {
    showLightbox({ title: 'Network Error', message: 'Could not reach the server. Please try again.', type: 'error' });
  }
};

window.rejectPaymentOrder = async function (orderId) {
  const order = (appState.paymentOrders || []).find(o => String(o.id) === String(orderId));
  if (!order) { showToast('Payment order not found.'); return; }
  const amount = Number(order.finalPaid ?? order.orderAmount ?? 0);
  const result = await showCustomPrompt({
    title: 'Reject Payment Order',
    message: `Reject ${formatMoney(amount)} payment submitted by ${order.studentName || 'student'} (${order.studentId || '—'})? The member will be able to submit a new payment reference.`,
    confirmText: 'Reject Payment',
    fields: [
      { name: 'reason', label: 'Rejection Reason', type: 'textarea', value: '', placeholder: 'e.g. UTR not found in bank statement' }
    ]
  });
  if (!result) return;
  try {
    const res = await apiFetch('/api/admin/payment-orders/verify', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ orderId, action: 'reject', reason: String(result.reason || '').trim() })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      showToast(data.message || 'Payment order rejected.');
      await loadAdminPaymentOrders();
    } else {
      showLightbox({ title: 'Rejection Failed', message: data.error || 'Could not reject this payment order.', type: 'error' });
    }
  } catch (e) {
    showLightbox({ title: 'Network Error', message: 'Could not reach the server. Please try again.', type: 'error' });
  }
};

function populateBankConfigBranchSelect() {
  const sel = document.getElementById('bank-config-branch');
  if (!sel) return;
  const current = sel.value;
  const branches = Array.isArray(appState.branches) ? appState.branches : [];
  sel.innerHTML = `<option value="">Organisation defaults</option>` + branches.map(b => {
    const code = b.code || b.id;
    return `<option value="${escHtml(code)}">${escHtml(b.name || code)} (${escHtml(oxyfitBranchEcosystemSerial(b))})</option>`;
  }).join('');
  if ([...sel.options].some(o => o.value === current)) sel.value = current;
  const chips = document.getElementById('bank-branch-chips');
  if (chips) {
    const active = sel.value || '';
    const chip = (code, label, meta, icon) => `<button type="button" class="oxy-role-chip oxy-scope-chip${active === code ? ' is-active' : ''}" aria-pressed="${active === code}" onclick="selectBankConfigScope('${escHtmlJs(code)}')">
        <span class="oxy-role-chip-dot oxy-scope-chip-ico"><span class="material-symbols-outlined">${icon}</span></span>
        <span>${escHtml(label)}</span>${meta ? `<span class="oxy-scope-chip-meta">${escHtml(meta)}</span>` : ''}
      </button>`;
    chips.innerHTML = [chip('', 'Organisation defaults', '', 'domain')]
      .concat(branches.map(b => chip(b.code || b.id, b.name || b.code || b.id, oxyfitFullBranchId(b), 'storefront')))
      .join('');
  }
}

window.selectBankConfigScope = function (code) {
  const sel = document.getElementById('bank-config-branch');
  if (!sel) return;
  sel.value = code;
  loadTenantBankDetails();
};

async function loadTenantBankDetails() {
  try {
    populateBankConfigBranchSelect();
    const branchId = document.getElementById('bank-config-branch')?.value || '';
    const qs = new URLSearchParams({ institutionId: appState.activeInstitutionId || 'inst_default' });
    if (branchId) qs.set('branchId', branchId);
    const res = await apiFetch(`/api/tenant/bank-details?${qs.toString()}`);
    const data = await res.json();
    if (!res.ok || !data.success) return;
    const b = data.bankDetails || data.bank || {};
    const setV = (id, v) => { const el = document.getElementById(id); if (el) el.value = v || ''; };
    setV('bank-name', b.bankName);
    setV('bank-account-name', b.bankAccountName);
    setV('bank-account-number', b.bankAccountNumber);
    setV('bank-ifsc', b.bankIfsc);
    setV('bank-upi-id', b.upiId);
    setV('bank-upi-payee-name', b.upiPayeeName);
    setV('bank-upi-brand-name', b.upiBrandName);
    setV('bank-upi-branch-label', b.upiBranchLabel);
    setV('bank-upi-logo-url', b.upiLogoUrl);
    setV('bank-instructions', b.paymentInstructions);
    const upiChk = document.getElementById('bank-upi-enabled');
    if (upiChk) upiChk.checked = b.upiEnabled !== false && Number(b.upiEnabled) !== 0;
    const btChk = document.getElementById('bank-transfer-enabled');
    if (btChk) btChk.checked = b.bankTransferEnabled !== false && Number(b.bankTransferEnabled) !== 0;
    const nbChk = document.getElementById('bank-netbanking-enabled');
    if (nbChk) nbChk.checked = b.netBankingEnabled !== false && Number(b.netBankingEnabled) !== 0;

    const revertBtn = document.getElementById('bank-revert-branch-btn');
    if (revertBtn) revertBtn.classList.toggle('hidden', !branchId);
    const banner = document.getElementById('bank-scope-banner');
    if (banner) {
      if (branchId) {
        const overrides = Array.isArray(b.overrides) ? b.overrides : [];
        banner.classList.remove('hidden');
        banner.textContent = overrides.length
          ? `Branch override active (${overrides.length} field${overrides.length === 1 ? '' : 's'}). Other fields inherit organisation defaults.`
          : 'Editing branch scope — currently fully inherited from organisation defaults. Saving will create branch overrides.';
      } else {
        banner.classList.add('hidden');
      }
    }
    if (typeof window.renderAdminUpiPreview === 'function') window.renderAdminUpiPreview();
  } catch (e) {}
}

window.revertBranchPaymentOverrides = async function () {
  const branchId = document.getElementById('bank-config-branch')?.value || '';
  if (!branchId) return;
  const ok = await showCustomConfirm({
    title: 'Revert branch payments',
    message: 'Remove all payment overrides for this branch and use organisation defaults?',
    confirmText: 'Revert',
    type: 'warning'
  });
  if (!ok) return;
  const res = await apiFetch('/api/tenant/bank-details', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      institutionId: appState.activeInstitutionId || 'inst_default',
      branchId,
      revertToOrganisation: true
    })
  });
  const data = await res.json().catch(() => ({}));
  if (res.ok && data.success !== false) {
    showToast('Branch payment details reverted to organisation defaults.');
    await loadTenantBankDetails();
  } else {
    showLightbox({ title: 'Revert failed', message: data.error || 'Unable to revert branch payment details.', type: 'error' });
  }
};

function oxyfitIsValidUpiVpa(vpa) {
  const v = String(vpa || '').trim().toLowerCase();
  return /^[a-z0-9._-]{2,256}@[a-z][a-z0-9.-]{1,63}$/.test(v);
}

function oxyfitQrToDataUrl(text, size = 160) {
  const payload = String(text || '');
  if (!payload) return Promise.reject(new Error('Empty QR payload'));

  // qrcode npm (toDataURL / toCanvas)
  const lib = (typeof QRCode !== 'undefined' && QRCode) || (typeof qrcode !== 'undefined' && qrcode) || null;
  if (lib && typeof lib.toDataURL === 'function') {
    return Promise.resolve(lib.toDataURL(payload, { width: size, margin: 1, errorCorrectionLevel: 'M' }))
      .then((url) => (typeof url === 'string' ? url : Promise.reject(new Error('Invalid QR data URL'))));
  }
  if (lib && typeof lib.toCanvas === 'function') {
    return new Promise((resolve, reject) => {
      const canvas = document.createElement('canvas');
      lib.toCanvas(canvas, payload, { width: size, margin: 1, errorCorrectionLevel: 'M' }, (err) => {
        if (err) reject(err);
        else resolve(canvas.toDataURL('image/png'));
      });
    });
  }

  // qrcodejs (constructor draws into a DOM node)
  if (typeof QRCode === 'function') {
    return new Promise((resolve, reject) => {
      try {
        const host = document.createElement('div');
        host.style.cssText = 'position:fixed;left:-9999px;top:-9999px;opacity:0;pointer-events:none;';
        document.body.appendChild(host);
        // eslint-disable-next-line no-new
        new QRCode(host, {
          text: payload,
          width: size,
          height: size,
          correctLevel: (QRCode.CorrectLevel && QRCode.CorrectLevel.M) || 0
        });
        const finish = () => {
          const img = host.querySelector('img');
          const canvas = host.querySelector('canvas');
          let url = '';
          if (img && img.src) url = img.src;
          else if (canvas && typeof canvas.toDataURL === 'function') url = canvas.toDataURL('image/png');
          host.remove();
          if (url) resolve(url);
          else reject(new Error('QR render produced no image'));
        };
        setTimeout(finish, 40);
      } catch (err) {
        reject(err);
      }
    });
  }

  return Promise.reject(new Error('QR library unavailable'));
}

function renderAdminUpiPreview() {
  const getV = (id) => document.getElementById(id)?.value.trim() || '';
  const upiIdRaw = getV('bank-upi-id');
  const upiId = upiIdRaw.toLowerCase();
  const payeeName = getV('bank-upi-payee-name');
  const brandName = getV('bank-upi-brand-name');
  const branchLabel = getV('bank-upi-branch-label');
  const logoUrl = getV('bank-upi-logo-url');
  const enabled = document.getElementById('bank-upi-enabled')?.checked !== false;
  const vpaValid = oxyfitIsValidUpiVpa(upiId);

  const brandEl = document.getElementById('bank-upi-preview-brand');
  if (brandEl) brandEl.textContent = brandName || appState.config?.appTitle || 'Brand Name';
  const branchEl = document.getElementById('bank-upi-preview-branch');
  if (branchEl) branchEl.textContent = branchLabel || 'Branch / Desk label';
  const payeeEl = document.getElementById('bank-upi-preview-payee');
  if (payeeEl) payeeEl.textContent = payeeName || brandName || 'Payee Name';
  const vpaEl = document.getElementById('bank-upi-preview-vpa');
  if (vpaEl) {
    vpaEl.textContent = upiId || 'vpa@bank';
    vpaEl.classList.toggle('text-red-600', !!upiId && !vpaValid);
  }
  const errEl = document.getElementById('bank-upi-preview-error');
  if (errEl) {
    if (!upiId) {
      errEl.textContent = 'Enter a UPI ID (VPA) to preview QR';
      errEl.classList.remove('hidden');
    } else if (!vpaValid) {
      errEl.textContent = 'Invalid VPA format. Use name@bank (letters, numbers, . _ -).';
      errEl.classList.remove('hidden');
    } else {
      errEl.classList.add('hidden');
    }
  }

  const logoImg = document.getElementById('bank-upi-preview-logo');
  const logoFb = document.getElementById('bank-upi-preview-logo-fallback');
  if (logoImg && logoFb) {
    if (logoUrl) {
      logoImg.src = logoUrl;
      logoImg.classList.remove('hidden');
      logoImg.style.display = '';
      logoFb.classList.add('hidden');
      logoImg.onerror = () => { logoImg.classList.add('hidden'); logoImg.style.display = 'none'; logoFb.classList.remove('hidden'); };
    } else {
      logoImg.classList.add('hidden');
      logoImg.style.display = 'none';
      logoFb.classList.remove('hidden');
    }
  }
  const disabledNote = document.getElementById('bank-upi-preview-disabled');
  if (disabledNote) disabledNote.classList.toggle('hidden', enabled);

  const qr = document.getElementById('bank-upi-preview-qr');
  if (!qr) return;
  if (!upiId || !vpaValid) {
    qr.innerHTML = '<div class="text-[11px] text-slate-400 p-2 text-center max-w-[7rem]">Enter a valid UPI ID (VPA) to preview QR</div>';
    qr.dataset.previewToken = '';
    return;
  }
  const params = new URLSearchParams();
  params.set('pa', upiId);
  params.set('pn', payeeName || brandName || appState.config?.appTitle || 'OxyFit');
  params.set('cu', 'INR');
  const sampleAmt = parseFloat(getV('bank-upi-preview-amount') || '1') || 1;
  params.set('am', sampleAmt.toFixed(2));
  const tn = (branchLabel || brandName || '').slice(0, 50);
  if (tn) params.set('tn', tn);
  const sampleUrl = `upi://pay?${params.toString()}`;
  const token = `${upiId}|${params.get('pn')}|${params.get('am')}|${tn}`;
  if (qr.dataset.previewToken === token && qr.querySelector('img')) return;
  qr.dataset.previewToken = token;
  qr.innerHTML = '<div class="text-[11px] text-slate-400 p-2 text-center">Generating QR…</div>';
  oxyfitQrToDataUrl(sampleUrl, 160)
    .then(url => {
      if (qr.dataset.previewToken !== token) return;
      qr.innerHTML = `<img src="${url}" class="w-28 h-28" width="112" height="112" alt="UPI QR preview">`;
    })
    .catch(() => {
      if (qr.dataset.previewToken !== token) return;
      qr.innerHTML = '<div class="text-[11px] text-amber-700 p-2 text-center">QR library not ready — save details and refresh, or re-enter VPA</div>';
    });
}
window.renderAdminUpiPreview = renderAdminUpiPreview;

async function loadMemberPortal() {
  try {
    const res = await apiFetch('/api/member/overview');
    const data = await res.json();
    if (!res.ok || !data.success) return;
    const prof = data.profile || {};
    appState.memberProfile = prof;
    appState.memberIdCardItem = prof.memberCode ? {
      recordId: 'self', cardType: 'student', code: prof.memberCode, name: prof.name, avatar: prof.avatar || DEFAULT_AVATAR,
      subtitle: prof.belt || tTerm('member', 'Member'), branchId: prof.branchId, institutionId: appState.currentUser?.institutionId || appState.activeInstitutionId,
      since: prof.joinDate || '', institutionName: prof.institutionName || ''
    } : null;
    renderMemberIdCard(!data.isPendingApproval && !data.isRejectedApproval);
    appState.memberInvoices = data.invoices || [];
    const setText = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val || '-'; };
    const code = prof.memberCode || appState.currentUser?.username || '-';

    const avEl = document.getElementById('mp-avatar');
    if (avEl) avEl.src = prof.avatar || DEFAULT_AVATAR;
    setText('mp-name', prof.name || appState.currentUser?.name);
    setText('mp-code', code);
    setText('mp-rank', prof.belt || (prof.role || 'Member').toUpperCase());
    setText('mp-inst', prof.institutionName || appState.config?.appTitle || 'OxyFit');
    setText('mp-branch', prof.branchId || oxyfitDefaultBranchId());
    setText('mp-plan', prof.membershipPlan || (prof.accountStatus || 'ACTIVE').toUpperCase());
    setText('mp-attendance', String(prof.attendanceDays ?? 0));
    setText('mp-join-date', prof.joinDate || '-');
    setText('mp-fee', `${formatMoney(Number(prof.monthlyFee || orgMonthlyFee()))}`);

    // Server-computed dues / dynamic payable amount
    const dues = data.dues || null;
    appState.memberDues = dues;
    renderMemberDuesSummary(dues);
    const amtInput = document.getElementById('mp-pay-amount');
    if (amtInput) {
      if (dues && Number(dues.payable) > 0 && !appState.memberAmountTouched) {
        amtInput.value = Number(dues.payable);
      } else if (!amtInput.value) {
        amtInput.value = prof.monthlyFee || orgMonthlyFee();
      }
    }
    appState.memberPlatformBranding = {
      name: data.platformName || appState.config?.appTitle || 'OxyFit',
      logo: data.platformLogo || appState.config?.logoUrl || ''
    };

    const verifyLink = document.getElementById('mp-verify-link');
    if (verifyLink) verifyLink.href = buildVerifyUrl(code);

    // Approval status: pending / rejected members remain blocked from restricted portal features
    const isPendingApproval = Boolean(prof.isPendingApproval || data.isPendingApproval);
    const isRejectedApproval = Boolean(prof.isRejectedApproval || data.isRejectedApproval);
    const approvalRestricted = isPendingApproval || isRejectedApproval;
    const accessEl = document.getElementById('mp-portal-access-status');
    if (accessEl) {
      if (isPendingApproval) { accessEl.textContent = 'Pending Approval'; accessEl.className = 'text-amber-700'; }
      else if (isRejectedApproval) { accessEl.textContent = 'Rejected'; accessEl.className = 'text-red-700'; }
      else { accessEl.textContent = 'Active'; accessEl.className = 'text-emerald-700'; }
    }
    const approvalBanner = document.getElementById('member-approval-banner');
    if (approvalBanner) {
      if (isPendingApproval) {
        approvalBanner.className = 'rounded-xl border p-4 text-xs bg-amber-50 border-amber-200 text-amber-800';
        approvalBanner.innerHTML = `<div class="flex items-start gap-2"><span class="material-symbols-outlined text-base">hourglass_top</span><div><div class="font-semibold text-sm mb-0.5">Pending Approval</div><div>${escHtml(prof.approvalMessage || 'Your member account is pending approval by a manager or receptionist. Restricted portal features are locked until approval.')}</div></div></div>`;
        approvalBanner.classList.remove('hidden');
      } else if (isRejectedApproval) {
        approvalBanner.className = 'rounded-xl border p-4 text-xs bg-red-50 border-red-200 text-red-800';
        approvalBanner.innerHTML = `<div class="flex items-start gap-2"><span class="material-symbols-outlined text-base">block</span><div><div class="font-semibold text-sm mb-0.5">Registration Rejected</div><div>${escHtml(prof.approvalMessage || 'Your member registration was rejected. Please contact the administration.')}</div></div></div>`;
        approvalBanner.classList.remove('hidden');
      } else {
        approvalBanner.classList.add('hidden');
        approvalBanner.innerHTML = '';
      }
    }
    // Lock restricted member actions in the UI (server also enforces this)
    appState.memberApprovalRestricted = approvalRestricted;
    if (approvalRestricted && typeof stopMemberUpiStatusPolling === 'function') stopMemberUpiStatusPolling();
    const payForm = document.getElementById('member-pay-form');
    if (payForm) {
      payForm.querySelectorAll('input, select, textarea, button').forEach(el => { el.disabled = approvalRestricted; });
      const payLock = document.getElementById('member-approval-pay-lock');
      if (approvalRestricted) {
        if (!payLock) {
          const note = document.createElement('div');
          note.id = 'member-approval-pay-lock';
          note.className = 'rounded-xl border border-amber-200 bg-amber-50 text-amber-800 text-[11px] px-3 py-2';
          note.textContent = isRejectedApproval ? 'Fee payments are disabled because your registration was rejected.' : 'Fee payments unlock once your member account is approved.';
          payForm.parentElement?.insertBefore(note, payForm);
        }
      } else if (payLock) payLock.remove();
    }
    const supportForm = document.getElementById('member-support-form');
    if (supportForm) {
      supportForm.querySelectorAll('input, select, textarea, button').forEach(el => { el.disabled = approvalRestricted; });
      const lock = document.getElementById('member-approval-support-lock');
      if (approvalRestricted) {
        if (!lock) {
          const note = document.createElement('div');
          note.id = 'member-approval-support-lock';
          note.className = 'rounded-xl border border-amber-200 bg-amber-50 text-amber-800 text-[11px] px-3 py-2';
          note.textContent = 'Support tickets unlock once your member account is approved.';
          supportForm.parentElement?.insertBefore(note, supportForm);
        }
      } else if (lock) lock.remove();
    }

    // Gateway / Bank Details panels
    const gw = data.paymentGateway || {};
    const bank = data.bankDetails || {};
    appState.memberPaymentGateway = gw;
    appState.memberBankDetails = bank;
    renderMemberPayModePanels();
    // Always refresh avatar UPI QR thumb from branch/org bank branding when VPA exists.
    if (bank.upiId && !(bank.upiEnabled === false || Number(bank.upiEnabled) === 0)) {
      const params = new URLSearchParams();
      params.set('pa', String(bank.upiId).toLowerCase());
      params.set('pn', bank.upiPayeeName || bank.upiBrandName || bank.bankAccountName || appState.config?.appTitle || 'OxyFit');
      params.set('cu', 'INR');
      const tn = bank.upiBranchLabel || bank.upiBrandName || '';
      if (tn) params.set('tn', String(tn).slice(0, 50));
      const upiUrl = `upi://pay?${params.toString()}`;
      oxyfitQrToDataUrl(upiUrl, 96)
        .then(url => updateMemberAvatarUpiThumb(url, upiUrl))
        .catch(() => updateMemberAvatarUpiThumb(bank.upiLogoUrl || appState.config?.logoUrl || '', upiUrl));
    } else {
      updateMemberAvatarUpiThumb('', '');
    }
    if (!approvalRestricted && appState.activeMemberSec === 'fees' && appState.memberUpiOrder && (appState.memberUpiOrder.serverStatus || 'pending') === 'pending') {
      startMemberUpiStatusPolling(appState.memberUpiOrder.orderId);
    }
    const gwBtn = document.getElementById('mp-btn-pay-gateway');
    const gwBadge = document.getElementById('mp-gateway-badge');
    if (gw.enabled) {
      gwBtn?.classList.remove('hidden');
      if (gwBadge) {
        gwBadge.textContent = `Online Gateway (${String(gw.provider || 'Active').toUpperCase()})`;
        gwBadge.className = 'text-xs px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200';
      }
    } else {
      gwBtn?.classList.add('hidden');
      if (gwBadge) {
        gwBadge.textContent = 'Bank / UPI Transfer';
        gwBadge.className = 'text-xs px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-600';
      }
    }

    const bankBox = document.getElementById('mp-bank-details-box');
    if (bankBox) {
      const upiId = bank.upiId || '';
      const upiEnabled = upiId && !(bank.upiEnabled === false || Number(bank.upiEnabled) === 0);
      const brandName = escHtml(bank.upiBrandName || bank.bankName || prof.institutionName || appState.config?.appTitle || 'OxyFit');
      const branchLabel = escHtml(bank.upiBranchLabel || bank.bankName || '');
      const payeeName = escHtml(bank.upiPayeeName || bank.bankAccountName || bank.bankName || '');
      const hasBankInfo = Boolean(bank.bankName || bank.upiId || bank.upiPayeeName || bank.upiBrandName);
      let logoHtml = '';
      if (bank.upiLogoUrl) {
        logoHtml = `<img id="mp-bank-logo-img" src="${escHtml(bank.upiLogoUrl)}" class="w-10 h-10 rounded-xl object-contain bg-white border p-1" alt="UPI logo" onerror="this.style.display='none';document.getElementById('mp-bank-logo-fallback').classList.remove('hidden')">`;
      } else {
        logoHtml = `<div id="mp-bank-logo-fallback" class="w-10 h-10 rounded-xl bg-indigo-100 border border-indigo-200 flex items-center justify-center text-indigo-700 text-xs font-semibold">QR</div>`;
      }
      const upiCard = upiId && upiEnabled
        ? `
          <div class="border border-indigo-100 rounded-xl p-2.5 mb-3 bg-indigo-50">
            <div class="flex items-center gap-2 mb-1.5">
              ${logoHtml}
              <div class="flex flex-col leading-tight">
                <div class="font-semibold text-indigo-900 text-sm">${brandName}</div>
                <div class="text-[10px] text-indigo-600">${branchLabel}</div>
              </div>
            </div>
            <div class="text-[11px] text-slate-600 mb-1">${payeeName}</div>
            <div class="flex items-center gap-2 mb-1.5">
              <div class="font-mono text-indigo-700 text-sm font-semibold flex-1">${escHtml(bank.upiId)}</div>
              <button type="button" onclick="copyMemberUpiVpa()" class="px-2 py-1 bg-indigo-100 text-indigo-700 rounded text-[10px] font-semibold hover:bg-indigo-200 transition" title="Copy UPI ID">Copy</button>
            </div>
          </div>
        ` : '';
      const bankLines = [];
      if (bank.bankName) bankLines.push(`Bank: <strong>${escHtml(bank.bankName)}</strong>`);
      if (bank.bankAccountName) bankLines.push(`A/C Name: <strong>${escHtml(bank.bankAccountName)}</strong>`);
      if (bank.bankAccountNumber) bankLines.push(`A/C No: <strong class="font-mono">${escHtml(bank.bankAccountNumber)}</strong>`);
      if (bank.bankIfsc) bankLines.push(`IFSC: <strong class="font-mono">${escHtml(bank.bankIfsc)}</strong>`);
      let bankHtml = '';
      if (bankLines.length) bankHtml = `<div class="text-xs text-slate-700 space-y-0.5">${bankLines.join(' • ')}</div>`;
      if (bank.paymentInstructions) bankHtml += `<div class="text-[11px] text-slate-500 mt-1.5">${escHtml(bank.paymentInstructions)}</div>`;
      let disabledNote = '';
      const nbOn = !(bank.netBankingEnabled === false || Number(bank.netBankingEnabled) === 0);
      const btOn = !(bank.bankTransferEnabled === false || Number(bank.bankTransferEnabled) === 0);
      if (bank.upiId && !upiEnabled) disabledNote += '<div class="text-[11px] text-amber-700 mt-1.5">UPI payments are currently disabled.</div>';
      if (!nbOn) disabledNote += '<div class="text-[11px] text-amber-700 mt-1.5">Net Banking payments are currently disabled.</div>';
      if (!btOn) disabledNote += '<div class="text-[11px] text-amber-700 mt-1.5">Bank transfer payments are currently disabled.</div>';
      bankBox.innerHTML = hasBankInfo
        ? `
          <div class="font-semibold text-slate-800 mb-1">Institution Bank &amp; UPI Details</div>
          ${upiCard}
          ${bankHtml}
          ${disabledNote}
        `
        : '<div class="text-slate-500">Branch bank / UPI details have not been configured yet.</div>';
    }

    // Invoices
    const invTbody = document.getElementById('mp-invoices-body');
    if (invTbody) {
      const invs = data.invoices || [];
      invTbody.innerHTML = invs.length === 0
        ? '<tr><td colspan="4" class="py-4 text-center text-slate-400 text-xs">No fee receipts yet.</td></tr>'
        : invs.map(p => `<tr class="hover:bg-slate-50 cursor-pointer" onclick="openMemberReceipt('${escHtmlJs(p.id || p.invoiceId)}')" title="View receipt"><td class="py-2 px-3 font-mono text-red-600">${escHtml(p.invoiceId || p.id)}</td><td class="py-2 px-3">${escHtml(p.category || 'Membership Fee')}</td><td class="py-2 px-3 font-semibold text-emerald-700">${escHtml(formatMoney(Number(p.finalPaid ?? p.amount ?? 0)))}</td><td class="py-2 px-3 text-slate-500">${escHtml(formatDate(p.date))}</td></tr>`).join('');
    }

    // Member Support Tickets
    const tktTbody = document.getElementById('mp-tickets-body');
    if (tktTbody) {
      const tkts = data.tickets || [];
      tktTbody.innerHTML = tkts.length === 0
        ? '<tr><td colspan="4" class="py-4 text-center text-slate-400 text-xs">No support queries submitted yet.</td></tr>'
        : tkts.map(t => {
            const lv = normalizeSupportTicketLevel(t);
            return `<tr><td class="py-2 px-3 font-mono text-red-600">${escHtml(t.ticketId || t.id)}</td><td class="py-2 px-3">${escHtml(t.subject)}<div class="text-[10px] text-slate-400">${escHtml(getSupportTicketTierLabel(lv))} (L${lv})</div></td><td class="py-2 px-3">${getTicketStatusBadge(t.status)}</td><td class="py-2 px-3 text-slate-500">${escHtml(t.adminReply || 'Pending review')}</td></tr>`;
          }).join('');
    }

    // Member Attendance History
    const attTbody = document.getElementById('mp-attendance-body');
    if (attTbody) {
      const logs = data.attendanceLogs || [];
      attTbody.innerHTML = logs.length === 0
        ? '<tr><td colspan="4" class="py-4 text-center text-slate-400 text-xs">No attendance logs recorded yet.</td></tr>'
        : logs.map(a => `<tr><td class="py-2 px-3 font-mono">${escHtml(a.date || '')}</td><td class="py-2 px-3 font-mono text-slate-500">${escHtml(a.time || '-')}</td><td class="py-2 px-3">${escHtml(oxyfitBranchOrDefault(a.branchId))}</td><td class="py-2 px-3"><span class="status-badge ${a.status === 'absent' ? 'status-inactive' : 'status-active'}">${escHtml((a.status || 'present').toUpperCase())}</span></td></tr>`).join('');
    }

    // Member Training Schedule
    const schTbody = document.getElementById('mp-schedule-body');
    if (schTbody) {
      const sch = data.schedules || [];
      schTbody.innerHTML = sch.length === 0
        ? '<tr><td colspan="3" class="py-4 text-center text-slate-400 text-xs">No training schedule slots published yet.</td></tr>'
        : sch.map(s => `<tr><td class="py-2 px-3 font-semibold text-slate-800">${escHtml(s.dayOfWeek)}</td><td class="py-2 px-3 font-mono text-slate-600">${escHtml(s.startTime)} - ${escHtml(s.endTime)}</td><td class="py-2 px-3"><div class="font-medium text-slate-900">${escHtml(s.sessionTitle)}</div>${s.instructorName ? `<div class="text-[10px] text-slate-500">${escHtml(s.instructorName)}</div>` : ''}</td></tr>`).join('');
    }

    // Gateway return handler: ?payment=success/failed&order=...#member-portal
    // NOTE: The return URL is only a trigger to ask the server for the authoritative status.
    // It is never treated as proof of payment — the server verifies with the gateway or admin approval.
    const params = new URLSearchParams(window.location.search);
    const retPay = params.get('payment');
    const retOrder = params.get('order');
    if (!appState.paymentReturnHandled && retPay && retOrder && typeof window.switchMemberSection === 'function' && appState.userRole && normalizeRoleKey(appState.userRole) === 'member') {
      params.delete('payment');
      params.delete('order');
      const cleanUrl = window.location.pathname + (params.toString() ? '?' + params.toString() : '') + window.location.hash;
      try { window.history.replaceState(null, '', cleanUrl); } catch (_) {}
      appState.paymentReturnHandled = true;
      (async () => {
        try {
          // First read the authoritative server status (never trust the query string).
          const stRes = await apiFetch(`/api/member/payments/status?orderId=${encodeURIComponent(retOrder)}`);
          const st = await stRes.json();
          if (!stRes.ok || !st.success) {
            showLightbox({ title: 'Payment Error', message: (st && st.error) || 'Could not verify payment.', type: 'error' });
            return;
          }
          if ((st.orderMode || '') !== 'gateway') {
            // Manual (UPI / bank / netbanking) orders are only confirmed by the server (admin verification).
            if (st.status === 'paid') {
              showLightbox({ title: 'Payment Successful', message: st.message || 'Payment verified and recorded.', type: 'success' });
            } else if (st.status === 'failed' || st.status === 'expired') {
              showLightbox({ title: 'Payment Failed', message: st.failureReason || st.message || 'Payment was not completed.', type: 'error' });
            } else {
              showToast('Payment is pending server-side verification.');
            }
            return;
          }
          // Gateway order: ask the server to verify directly with the provider.
          const res = await apiFetch('/api/member/payments/verify', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ orderId: retOrder })
          });
          const result = await res.json();
          if (res.ok && result.success) {
            if (result.status === 'paid') {
              showLightbox({ title: 'Payment Successful', message: result.message || 'Payment verified and recorded.', type: 'success' });
            } else if (result.status === 'failed') {
              showLightbox({ title: 'Payment Failed', message: result.message || 'Payment was not completed.', type: 'error' });
            } else {
              showToast('Payment is still pending — complete it in the gateway window.');
            }
          } else {
            showLightbox({ title: 'Payment Error', message: (result && result.error) || 'Could not verify payment.', type: 'error' });
          }
        } catch (_) {} finally {
          window.switchMemberSection('fees', false);
        }
      })();
    }
  } catch (e) {
    console.warn('Member overview load error:', e);
  }
}

function getMemberPayMode() {
  return document.querySelector('input[name="mp-pay-mode"]:checked')?.value || '';
}

function renderMemberDuesSummary(dues) {
  const badge = document.getElementById('mp-dues-badge');
  const dueEl = document.getElementById('mp-dues-due');
  const paidEl = document.getElementById('mp-dues-paid');
  const payEl = document.getElementById('mp-dues-payable');
  const noteEl = document.getElementById('mp-pay-amount-note');
  if (!badge && !dueEl && !paidEl && !payEl) return;
  const fmt = (n) => formatMoney(Number(n || 0));
  renderMemberPartialBox(dues);
  if (!dues || !dues.key) {
    if (badge) { badge.textContent = '—'; badge.className = 'text-[10px] px-2 py-0.5 rounded-full bg-slate-200 text-slate-700 font-semibold'; }
    if (dueEl) dueEl.textContent = fmt(0);
    if (paidEl) paidEl.textContent = fmt(0);
    if (payEl) payEl.textContent = fmt(0);
    return;
  }
  const palette = {
    due: 'bg-red-100 text-red-700',
    upcoming: 'bg-indigo-100 text-indigo-700',
    advance: 'bg-emerald-100 text-emerald-700',
    paid: 'bg-emerald-100 text-emerald-700'
  };
  if (badge) {
    badge.textContent = dues.label || dues.key;
    badge.className = `text-[10px] px-2 py-0.5 rounded-full font-semibold ${palette[dues.key] || 'bg-slate-200 text-slate-700'}`;
  }
  if (dueEl) dueEl.textContent = fmt(dues.key === 'due' ? dues.dueAmount : (dues.key === 'upcoming' ? dues.expected : 0));
  if (paidEl) paidEl.textContent = fmt(dues.paid);
  if (payEl) payEl.textContent = fmt(dues.payable);
  const payLabel = document.getElementById('mp-dues-payable-label');
  if (payLabel) payLabel.textContent = (dues.key === 'paid' || dues.key === 'advance') ? 'Next Cycle' : 'Payable Now';
  if (noteEl) {
    if (dues.key === 'due') noteEl.textContent = `Pending dues of ${fmt(dues.dueAmount)} — amount is set by your fitness centre and cannot be changed here.`;
    else if (dues.key === 'upcoming') noteEl.textContent = `Your admission starts on ${dues.admissionDate || 'a future date'} — payable ${fmt(dues.expected)} is set by administration.`;
    else if (dues.key === 'advance') noteEl.textContent = `Advance balance ${fmt(dues.advanceAmount)}. Payable ${fmt(dues.expected)} is controlled by administration.`;
    else if (dues.key === 'paid') noteEl.textContent = `Your fees are paid up. You can pay the next cycle (${fmt(dues.payable)}) in advance; the amount is set by your fitness centre.`;
    else noteEl.textContent = `Payable ${fmt(dues.payable)} is set by your fitness centre. Contact reception for changes.`;
  }
  const amtInput = document.getElementById('mp-pay-amount');
  if (amtInput) {
    const approval = dues.partialApproval;
    const cap = approval ? Math.max(Number(dues.payable || 0), Number(approval.approvedAmount || 0)) : 0;
    amtInput.readOnly = !approval;
    amtInput.classList.toggle('bg-slate-50', !approval);
    amtInput.classList.toggle('cursor-default', !approval);
    amtInput.setAttribute('aria-readonly', approval ? 'false' : 'true');
    if (approval) amtInput.max = String(cap); else amtInput.removeAttribute('max');
    amtInput.value = approval
      ? (Number(approval.approvedAmount || 0) || Number(dues.payable || 0) || '')
      : (Number(dues.payable || 0) > 0 ? Number(dues.payable) : '');
    appState.memberAmountTouched = false;
  }
}

function renderMemberPartialBox(dues) {
  const box = document.getElementById('mp-partial-box');
  const statusEl = document.getElementById('mp-partial-status');
  const btn = document.getElementById('mp-partial-request-btn');
  if (!box || !statusEl || !btn) return;
  if (!dues || !dues.key || Number(dues.payable || 0) <= 0) { box.classList.add('hidden'); return; }
  const approval = dues.partialApproval;
  const req = dues.partialRequest;
  box.classList.remove('hidden');
  let html = 'Need to pay a different amount? Your administrator or manager must approve it first.';
  let canRequest = true;
  if (approval) {
    html = `<span class="font-semibold text-emerald-700">Partial payment approved</span> — you can pay up to ${escHtml(formatMoney(Math.max(Number(dues.payable || 0), Number(approval.approvedAmount || 0))))}${approval.expiresAt ? ` until ${escHtml(formatDate(approval.expiresAt))}` : ''}.`;
    canRequest = false;
  } else if (req && req.status === 'requested') {
    html = `<span class="font-semibold text-amber-700">Partial payment request pending</span> — ${escHtml(formatMoney(req.requestedAmount))} requested on ${escHtml(formatDate(req.createdAt))}.`;
    canRequest = false;
  } else if (req && req.status === 'rejected') {
    html = `<span class="font-semibold text-red-700">Your last partial payment request was declined</span>${req.decisionNote ? ` — ${escHtml(req.decisionNote)}` : '.'}`;
  }
  statusEl.innerHTML = html;
  btn.classList.toggle('hidden', !canRequest);
}

window.openMemberPartialRequest = function () {
  showLightbox({
    title: 'Request a Partial Payment',
    type: 'info',
    html: `<form id="mp-partial-form" class="space-y-3 text-left text-xs">
      <div><label class="block font-semibold text-slate-700 mb-1">Amount you can pay now *</label><input type="number" id="mp-partial-amount" min="1" step="0.01" required class="w-full" placeholder="Enter amount" /></div>
      <div><label class="block font-semibold text-slate-700 mb-1">Reason *</label><textarea id="mp-partial-reason" rows="3" required maxlength="500" class="w-full" placeholder="Briefly explain why you need to pay in parts"></textarea></div>
      <div class="flex justify-end gap-2 pt-1">
        <button type="button" onclick="closeLightbox()" class="px-4 py-2 rounded-xl bg-slate-100 text-slate-700 font-semibold">Cancel</button>
        <button type="submit" class="px-4 py-2 rounded-xl bg-slate-900 text-white font-semibold">Send Request</button>
      </div>
    </form>`
  });
  document.getElementById('mp-partial-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const amount = parseFloat(document.getElementById('mp-partial-amount')?.value || '0');
    const reason = document.getElementById('mp-partial-reason')?.value.trim() || '';
    if (!(amount > 0) || !reason) { showToast('Enter an amount and a reason.'); return; }
    try {
      const res = await apiFetch('/api/member/partial-payment', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ amount, reason }) });
      const data = await res.json();
      if (!res.ok || !data.success) { showToast(data.error || 'Could not send the request.'); return; }
      closeLightbox();
      showToast(data.message || 'Request sent.');
      await loadMemberPortal();
    } catch (_) { showToast('Network error — request not sent.'); }
  });
};

function renderMemberPayModePanels() {
  const bank = appState.memberBankDetails || {};
  const gw = appState.memberPaymentGateway || {};
  const isFlagOn = (v) => !(v === false || Number(v) === 0);
  const upiEnabled = Boolean(bank.upiId && isFlagOn(bank.upiEnabled));
  const netbankingEnabled = isFlagOn(bank.netBankingEnabled);
  const bankTransferEnabled = isFlagOn(bank.bankTransferEnabled);
  const gwShow = Boolean(gw.enabled && gw.provider);

  // Show only payment methods enabled for this institution; disabled ones are hidden and unselectable.
  const setOption = (modeKey, visible) => {
    const opt = document.getElementById(`mp-pay-mode-${modeKey}-option`);
    const radio = document.getElementById(`mp-pay-mode-${modeKey}`);
    if (opt) { opt.classList.toggle('hidden', !visible); opt.classList.toggle('flex', visible); }
    if (radio) { radio.disabled = !visible; if (!visible && radio.checked) radio.checked = false; }
  };
  setOption('upi', upiEnabled);
  setOption('netbanking', netbankingEnabled);
  setOption('bank_transfer', bankTransferEnabled);
  const gwOption = document.getElementById('mp-pay-gateway-option');
  if (gwOption) {
    gwOption.classList.toggle('hidden', !gwShow);
    gwOption.classList.toggle('flex', gwShow);
  }
  const gwRadio = gwOption ? gwOption.querySelector('input[name="mp-pay-mode"]') : null;
  if (gwRadio) { gwRadio.disabled = !gwShow; if (!gwShow && gwRadio.checked) gwRadio.checked = false; }

  const availableModes = [];
  if (gwShow) availableModes.push('gateway');
  if (upiEnabled) availableModes.push('upi');
  if (netbankingEnabled) availableModes.push('netbanking');
  if (bankTransferEnabled) availableModes.push('bank_transfer');
  let mode = getMemberPayMode();
  if (!mode || !availableModes.includes(mode)) {
    mode = (availableModes.find(m => m !== 'gateway') || availableModes[0] || '');
    const radio = mode ? document.getElementById(`mp-pay-mode-${mode}`) : null;
    if (radio) radio.checked = true;
  }

  const noMethods = document.getElementById('mp-pay-no-methods');
  if (noMethods) noMethods.classList.toggle('hidden', availableModes.length > 0);

  const gwLabel = document.getElementById('mp-gw-provider-label');
  if (gwLabel && gw.provider) gwLabel.textContent = gw.provider;

  // UPI QR box + customer UPI field visible only in upi mode
  const upiBox = document.getElementById('mp-upi-qr-box');
  if (upiBox) {
    const showUpi = mode === 'upi' && upiEnabled;
    upiBox.classList.toggle('hidden', !showUpi);
    if (showUpi) renderUpiQrCode();
  }
  const custWrap = document.getElementById('mp-pay-customer-upi-wrap');
  if (custWrap) custWrap.classList.toggle('hidden', mode !== 'upi');

  // Ref / UTR wraps: bank_transfer and netbanking show Transaction/UTR
  const refWrap = document.getElementById('mp-pay-ref-wrap');
  const refInput = document.getElementById('mp-pay-ref');
  const refLabel = document.getElementById('mp-pay-ref-label');
  const amtInput = document.getElementById('mp-pay-amount');
  const curAmount = parseFloat(amtInput ? amtInput.value : '0') || 0;
  const order = appState.memberUpiOrder;
  const matchingOrder = Boolean(order && Number(order.amount) === curAmount);
  const isRefMode = mode === 'bank_transfer' || mode === 'netbanking';
  if (refWrap && refInput) {
    refWrap.classList.toggle('hidden', !isRefMode);
    if (mode === 'netbanking') {
      refInput.placeholder = 'Enter Net Banking UTR / Reference';
      if (refLabel) refLabel.innerHTML = 'Net Banking Reference / UTR * <span class="font-normal text-slate-400">(net banking only)</span>';
    } else {
      refInput.placeholder = 'Enter Bank/UPI Reference (UTR)';
      if (refLabel) refLabel.innerHTML = 'Transaction / UTR Reference * <span class="font-normal text-slate-400">(Bank transfer only)</span>';
    }
  }
  const orderNote = document.getElementById('mp-upi-order-note');
  const payNowBtn = document.getElementById('mp-upi-pay-now-btn');
  const openLink = document.getElementById('mp-upi-open-link');
  const utrToggle = document.getElementById('mp-upi-utr-toggle');
  const utrWrap = document.getElementById('mp-upi-utr-wrap');
  const statusBox = document.getElementById('mp-upi-status-box');
  const showOrderUi = mode === 'upi' && matchingOrder;
  if (payNowBtn) payNowBtn.classList.toggle('hidden', showOrderUi);
  if (openLink) {
    const showLink = Boolean(showOrderUi && order.upiPayloadUrl);
    openLink.classList.toggle('hidden', !showLink);
    openLink.style.display = showLink ? 'flex' : 'none';
  }
  if (utrToggle) utrToggle.classList.toggle('hidden', !showOrderUi);
  if (utrWrap) utrWrap.classList.toggle('hidden', !(showOrderUi && appState.memberUpiUtrOpen));
  if (statusBox) statusBox.classList.toggle('hidden', !showOrderUi);
  if (orderNote) {
    orderNote.classList.add('hidden');
  }
  if (showOrderUi) renderMemberUpiStatus({
    orderId: order.orderId,
    status: order.serverStatus || order.status || 'pending',
    stage: order.stage || '',
    isVerified: Boolean(order.isVerified),
    invoiceId: order.invoiceId || '',
    failureReason: order.failureReason || '',
    message: order.statusMessage || ''
  });
  const bankBtn = document.getElementById('mp-btn-pay-bank');
  if (bankBtn) {
    bankBtn.textContent = mode === 'upi' ? 'Pay Now' : (mode === 'netbanking' ? 'Submit Net Banking Payment' : 'Submit Bank / UPI Payment');
    bankBtn.classList.toggle('hidden', availableModes.length === 0 || (mode === 'gateway' && gwShow) || (mode === 'upi' && matchingOrder));
    bankBtn.disabled = availableModes.length === 0;
  }
  const gwBtn = document.getElementById('mp-btn-pay-gateway');
  if (gwBtn) gwBtn.classList.toggle('hidden', !(mode === 'gateway' && gwShow));
}

function renderMemberUpiPlatformBranding(order) {
  const brand = appState.memberPlatformBranding || {};
  const nameEl = document.getElementById('mp-upi-platform-name');
  const logoEl = document.getElementById('mp-upi-platform-logo');
  if (nameEl) nameEl.textContent = (order && order.platformName) || brand.name || appState.config?.appTitle || 'OxyFit';
  if (logoEl) {
    const logo = (order && order.platformLogo) || brand.logo || appState.config?.logoUrl || '';
    if (logo) {
      logoEl.src = logo;
      logoEl.classList.remove('hidden');
      logoEl.onerror = () => { logoEl.classList.add('hidden'); };
    } else {
      logoEl.classList.add('hidden');
    }
  }
}

window.renderUpiQrCode = function () {
  const box = document.getElementById('mp-upi-qr-box');
  const bank = appState.memberBankDetails || {};
  if (!bank.upiId || !box || box.classList.contains('hidden')) return;
  const amount = Math.max(0, parseFloat(document.getElementById('mp-pay-amount')?.value || '0'));
  const brandName = escHtml(bank.upiBrandName || bank.bankName || appState.config?.appTitle || 'OxyFit');
  const branchLabel = escHtml(bank.upiBranchLabel || bank.bankName || '');
  const payeeName = escHtml(bank.upiPayeeName || bank.bankAccountName || bank.bankName || brandName);

  renderMemberUpiPlatformBranding(appState.memberUpiOrder);

  const logoImg = document.getElementById('mp-upi-logo');
  const logoFb = document.getElementById('mp-upi-logo-fallback');
  if (logoImg && logoFb) {
    if (bank.upiLogoUrl) {
      logoImg.src = bank.upiLogoUrl;
      logoImg.style.display = '';
      logoFb.classList.add('hidden');
      logoImg.onerror = () => { logoImg.style.display = 'none'; logoFb.classList.remove('hidden'); };
    } else {
      logoImg.style.display = 'none';
      logoFb.classList.remove('hidden');
    }
  }
  const brandEl = document.getElementById('mp-upi-brand-name');
  if (brandEl) brandEl.textContent = brandName;
  const branchEl = document.getElementById('mp-upi-branch-label');
  if (branchEl) branchEl.textContent = branchLabel;
  const payeeEl = document.getElementById('mp-upi-payee-name');
  if (payeeEl) payeeEl.textContent = payeeName;
  const amountEl = document.getElementById('mp-upi-amount-label');
  if (amountEl) amountEl.textContent = formatMoney(amount);

  const order = appState.memberUpiOrder;
  const matchingOrder = order && Number(order.amount) === amount;
  let upiUrl;
  if (matchingOrder && order.upiPayloadUrl) {
    upiUrl = order.upiPayloadUrl;
  } else {
    const params = new URLSearchParams();
    params.set('pa', bank.upiId);
    params.set('pn', payeeName.replace(/\s+/g, '_'));
    if (amount > 0) params.set('am', String(amount.toFixed(2)));
    params.set('cu', 'INR');
    const tn = branchLabel || brandName;
    if (tn) params.set('tn', tn);
    upiUrl = `upi://pay?${params.toString()}`;
  }
  const openLink = document.getElementById('mp-upi-open-link');
  if (openLink) {
    openLink.href = upiUrl;
    openLink.dataset.amount = String(amount);
  }
  const payNowBtn = document.getElementById('mp-upi-pay-now-btn');
  if (payNowBtn) payNowBtn.classList.toggle('hidden', Boolean(matchingOrder));
  if (openLink) {
    const showLink = Boolean(matchingOrder && order.upiPayloadUrl);
    openLink.classList.toggle('hidden', !showLink);
    openLink.style.display = showLink ? 'flex' : 'none';
  }

  const canvas = document.getElementById('mp-upi-qr-canvas');
  if (canvas) {
    canvas.innerHTML = '';
    oxyfitQrToDataUrl(upiUrl, 180)
      .then(url => {
        const img = document.createElement('img');
        img.src = url;
        img.className = 'w-44 h-44';
        canvas.appendChild(img);
        updateMemberAvatarUpiThumb(url, upiUrl);
      })
      .catch(() => {
        canvas.innerHTML = `<div class="text-[11px] font-mono text-slate-600 p-2">Scan with any UPI app to pay ${amount ? formatMoney(amount) : '—'} to <strong>${payeeName}</strong></div>`;
        updateMemberAvatarUpiThumb('', upiUrl);
      });
  } else {
    updateMemberAvatarUpiThumb('', upiUrl);
  }
};

function updateMemberAvatarUpiThumb(dataUrl, upiUrl) {
  const btn = document.getElementById('mp-avatar-upi-btn');
  const thumb = document.getElementById('mp-avatar-upi-thumb');
  const bank = appState.memberBankDetails || {};
  const brandingLogo = bank.upiLogoUrl || appState.memberPlatformBranding?.logo || appState.config?.logoUrl || '';
  if (!btn || !thumb) return;
  if (!bank.upiId || bank.upiEnabled === false || Number(bank.upiEnabled) === 0) {
    btn.classList.add('hidden');
    return;
  }
  btn.classList.remove('hidden');
  appState._memberAvatarUpiUrl = upiUrl || '';
  if (dataUrl) {
    thumb.src = dataUrl;
  } else if (brandingLogo) {
    thumb.src = brandingLogo;
  }
}

window.openMemberAvatarUpiQr = function () {
  const bank = appState.memberBankDetails || {};
  if (!bank.upiId) {
    showToast('UPI is not configured for your branch yet.');
    return;
  }
  // Jump to fees + show UPI QR panel
  const feesLink = document.querySelector('[data-member-sec="fees"]');
  if (feesLink) feesLink.click();
  const upiRadio = document.getElementById('mp-pay-mode-upi');
  if (upiRadio) {
    upiRadio.checked = true;
    upiRadio.dispatchEvent(new Event('change', { bubbles: true }));
  }
  const box = document.getElementById('mp-upi-qr-box');
  if (box) {
    box.classList.remove('hidden');
    box.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
  renderUpiQrCode();
};

function stopMemberUpiStatusPolling() {
  if (appState.memberUpiStatusTimer) {
    clearInterval(appState.memberUpiStatusTimer);
    appState.memberUpiStatusTimer = null;
  }
}

function startMemberUpiStatusPolling(orderId) {
  stopMemberUpiStatusPolling();
  if (!orderId) return;
  appState.memberUpiStatusTimer = setInterval(() => {
    const cur = appState.memberUpiOrder;
    if (!cur || cur.orderId !== orderId || appState.memberApprovalRestricted) { stopMemberUpiStatusPolling(); return; }
    if (document.hidden) return;
    refreshMemberUpiStatus(true);
  }, 4000);
}

function renderMemberUpiStatus(data) {
  const statusBox = document.getElementById('mp-upi-status-box');
  if (!statusBox) return;
  const status = String((data && data.status) || 'pending').toLowerCase();
  const stage = String((data && data.stage) || (status === 'pending' ? 'awaiting_payment' : status)).toLowerCase();
  const badge = document.getElementById('mp-upi-status-badge');
  const title = document.getElementById('mp-upi-status-title');
  const text = document.getElementById('mp-upi-status-text');
  const orderIdEl = document.getElementById('mp-upi-order-id');
  const refreshBtn = document.getElementById('mp-upi-refresh-status-btn');
  const confirmBtn = document.getElementById('mp-upi-confirm-paid-btn');
  const stepsEl = document.getElementById('mp-upi-steps');
  const palette = {
    paid: { badge: 'bg-emerald-100 text-emerald-800', box: 'bg-emerald-50 border-emerald-200', label: 'Successful', title: 'Receipt issued' },
    failed: { badge: 'bg-red-100 text-red-800', box: 'bg-red-50 border-red-200', label: 'Failed', title: 'Payment not completed' },
    expired: { badge: 'bg-slate-200 text-slate-700', box: 'bg-slate-50 border-slate-200', label: 'Expired', title: 'Start a new payment' },
    verifying: { badge: 'bg-indigo-100 text-indigo-800', box: 'bg-indigo-50 border-indigo-200', label: 'Verifying', title: 'Confirmation in progress' },
    awaiting_payment: { badge: 'bg-amber-100 text-amber-800', box: 'bg-amber-50 border-amber-200', label: 'Pending', title: 'Complete payment in your UPI app' }
  };
  const p = palette[stage] || palette.awaiting_payment;
  statusBox.className = `rounded-xl border p-2.5 space-y-1.5 text-[11px] ${p.box}`;
  if (badge) { badge.textContent = p.label; badge.className = `px-2 py-0.5 rounded-full text-[10px] font-semibold ${p.badge}`; }
  if (title) title.textContent = p.title;
  if (stepsEl) {
    const order = ['created', 'awaiting_payment', 'verifying', 'paid'];
    const labels = { created: 'Created', awaiting_payment: 'Pay in app', verifying: 'Verifying', paid: 'Successful' };
    const reached = ['failed', 'expired'].includes(stage) ? 1 : Math.max(0, order.indexOf(stage));
    stepsEl.innerHTML = order.map((k, i) => {
      const done = i < reached || stage === 'paid';
      const cur = i === reached && stage !== 'paid' && !['failed', 'expired'].includes(stage);
      const cls = done ? 'bg-emerald-600 text-white' : (cur ? 'bg-white border border-indigo-300 text-indigo-700' : 'bg-white/60 border border-slate-200 text-slate-400');
      const lbl = (i === order.length - 1 && ['failed', 'expired'].includes(stage)) ? p.label : labels[k];
      const failCls = (i === order.length - 1 && ['failed', 'expired'].includes(stage)) ? 'bg-red-600 text-white' : cls;
      return `<li class="rounded-lg py-1 px-1 truncate ${failCls}">${escHtml(lbl)}</li>`;
    }).join('');
  }
  if (text) {
    if (stage === 'paid') text.textContent = data.message || `Payment verified${data.invoiceId ? ` • Receipt ${data.invoiceId}` : ''}.`;
    else if (stage === 'failed') text.textContent = data.failureReason || data.message || 'The payment was not completed. Please try again.';
    else if (stage === 'expired') text.textContent = data.message || 'This payment request has expired. Tap Pay Now to start a new one.';
    else if (stage === 'verifying') text.textContent = data.message || 'Your payment is being verified. The receipt is issued automatically once it is confirmed.';
    else text.textContent = 'Scan the QR or open your UPI app and pay. Then tap "I have paid" — no reference number needed.';
  }
  if (confirmBtn) confirmBtn.classList.toggle('hidden', stage !== 'awaiting_payment');
  if (orderIdEl) orderIdEl.textContent = data && data.orderId ? `Order ${data.orderId}` : '';
  if (refreshBtn) refreshBtn.classList.toggle('hidden', !['awaiting_payment', 'verifying'].includes(stage));
}

window.confirmMemberUpiPaid = async function () {
  const order = appState.memberUpiOrder;
  if (!order || !order.orderId) return;
  const btn = document.getElementById('mp-upi-confirm-paid-btn');
  if (btn) btn.disabled = true;
  try {
    const res = await apiFetch('/api/member/payments/verify', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ orderId: order.orderId }) });
    const data = await res.json();
    if (!res.ok || !data.success) { showToast(data.error || 'Could not update the payment.'); return; }
    order.stage = data.stage || 'verifying';
    order.statusMessage = data.message || '';
    renderMemberUpiStatus({ orderId: order.orderId, status: 'pending', stage: order.stage, message: order.statusMessage });
    if (!appState.memberUpiStatusTimer) startMemberUpiStatusPolling(order.orderId);
  } catch (_) {
    showToast('Network error — please try again.');
  } finally {
    if (btn) btn.disabled = false;
  }
};

window.toggleMemberUpiUtr = function () {
  appState.memberUpiUtrOpen = !appState.memberUpiUtrOpen;
  const wrap = document.getElementById('mp-upi-utr-wrap');
  if (wrap) wrap.classList.toggle('hidden', !appState.memberUpiUtrOpen || !appState.memberUpiOrder);
  if (appState.memberUpiUtrOpen) {
    const utrIn = document.getElementById('mp-upi-utr');
    if (utrIn) utrIn.focus();
  }
};

window.refreshMemberUpiStatus = async function (silent = false) {
  const order = appState.memberUpiOrder;
  const orderId = order && order.orderId;
  if (!orderId || appState.memberUpiStatusBusy) return;
  appState.memberUpiStatusBusy = true;
  if (!silent) {
    const btn = document.getElementById('mp-upi-refresh-status-btn');
    if (btn) btn.disabled = true;
  }
  try {
    const res = await apiFetch(`/api/member/payments/status?orderId=${encodeURIComponent(orderId)}`);
    const data = await res.json();
    if (!res.ok || !data.success) {
      if (!silent) showToast((data && data.error) || 'Could not refresh payment status.');
      return;
    }
    const cur = appState.memberUpiOrder;
    if (!cur || cur.orderId !== data.orderId) return; // ignore stale responses
    cur.serverStatus = String(data.status || 'pending').toLowerCase();
    cur.stage = data.stage || cur.stage;
    cur.isVerified = Boolean(data.isVerified);
    cur.invoiceId = data.invoiceId || '';
    cur.failureReason = data.failureReason || '';
    cur.statusMessage = data.message || '';
    renderMemberUpiStatus(data);
    if (cur.serverStatus === 'paid') {
      stopMemberUpiStatusPolling();
      appState.memberUpiOrder = null;
      appState.memberUpiUtrOpen = false;
      const utrWrap = document.getElementById('mp-upi-utr-wrap');
      if (utrWrap) utrWrap.classList.add('hidden');
      renderMemberPayModePanels();
      showLightbox({
        title: 'Payment Successful',
        html: `${escHtml(data.message || 'Payment verified and recorded.')}${data.invoiceId ? `<br><br>Receipt No: <strong>${escHtml(data.invoiceId)}</strong>` : ''}<br>Amount: <strong>${escHtml(formatMoney(Number(data.amount || 0)))}</strong>`,
        type: 'success'
      });
      appState.memberAmountTouched = false;
      await loadMemberPortal();
    } else if (cur.serverStatus === 'failed' || cur.serverStatus === 'expired') {
      stopMemberUpiStatusPolling();
      if (!silent) showToast(data.failureReason || data.message || 'Payment request ' + cur.serverStatus + '.');
    } else {
      if (!appState.memberUpiStatusTimer) startMemberUpiStatusPolling(orderId);
    }
  } catch (_) {
    if (!silent) showToast('Network error — could not check payment status.');
  } finally {
    appState.memberUpiStatusBusy = false;
    const btn = document.getElementById('mp-upi-refresh-status-btn');
    if (btn) btn.disabled = false;
  }
};

window.initiateMemberUpiOrder = async function () {
  const bank = appState.memberBankDetails || {};
  const upiEnabled = Boolean(bank.upiId && !(bank.upiEnabled === false || Number(bank.upiEnabled) === 0));
  if (!bank.upiId || !upiEnabled) { showLightbox({ title: 'UPI Not Configured', message: 'UPI ID (VPA) is not configured or UPI payments are disabled for this institution.', type: 'error' }); return; }
  const amount = parseFloat(document.getElementById('mp-pay-amount')?.value || '0');
  if (!amount || amount <= 0) { showToast('Enter a valid amount.'); return; }
  const customerUpi = document.getElementById('mp-pay-customer-upi')?.value.trim() || '';
  stopMemberUpiStatusPolling();
  try {
    const res = await apiFetch('/api/member/payments/initiate', {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ amount, paymentMode: 'upi', customerUpi })
    });
    const data = await res.json();
    if (!res.ok || !data.success) {
      showLightbox({ title: 'Payment Error', message: data.error || 'Could not start UPI payment.', type: 'error' }); return;
    }
    appState.memberUpiOrder = Object.assign({}, data, { serverStatus: String(data.status || 'pending').toLowerCase(), isVerified: false });
    appState.memberUpiUtrOpen = false;
    renderMemberPayModePanels();
    renderUpiQrCode();
    startMemberUpiStatusPolling(data.orderId);
    const isTouch = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
    showToast(isTouch ? 'Order created — tap Open UPI App to pay.' : 'Order created — scan the QR with any UPI app to pay.');
    if (isTouch) document.getElementById('mp-upi-open-link')?.focus();
  } catch (e) {
    showLightbox({ title: 'Payment Error', message: 'Network error — could not start UPI payment.', type: 'error' });
  }
};

window.copyMemberUpiVpa = async function () {
  const bank = appState.memberBankDetails || {};
  const text = bank.upiId || '';
  if (!text) { showToast('No UPI ID to copy.'); return; }
  await window.oxyfitCopyText(text, 'UPI ID');
};

window.submitMemberGatewayPayment = async function () {
  const amount = parseFloat(document.getElementById('mp-pay-amount')?.value || '0');
  if (!amount || amount <= 0) { showToast('Enter a valid amount.'); return; }
  const ok = await showCustomConfirm({
    title: 'Confirm Online Payment',
    message: `Proceed with online gateway payment of ${formatMoney(amount)}?`,
    confirmText: 'Pay Online Now',
    type: 'info'
  });
  if (!ok) return;
  const res = await apiFetch('/api/member/payments/initiate', {
    method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ amount, paymentMode: 'gateway' })
  });
  const data = await res.json();
  if (!res.ok || !data.success) {
    showLightbox({ title: 'Payment Error', message: data.error || 'Could not start online checkout.', type: 'error' }); return;
  }
  openGatewayCheckout(data, amount);
};

window.openGatewayCheckout = function (data, amount) {
  const modal = document.getElementById('oxyfit-gateway-modal');
  if (!modal) { showLightbox({ title: 'Payment Error', message: 'Checkout modal not found.', type: 'error' }); return; }
  const provider = String(data.provider || '').toLowerCase();
  const instName = data.institutionName || appState.config?.appTitle || 'OxyFit';
  const gw = appState.memberPaymentGateway || {};
  const orderRef = document.getElementById('gw-modal-order-ref');
  const titleEl = document.getElementById('gw-modal-title');
  const subtitleEl = document.getElementById('gw-modal-subtitle');
  const amountEl = document.getElementById('gw-modal-amount');
  const statusEl = document.getElementById('gw-modal-status');
  const loadingEl = document.getElementById('gw-modal-loading');
  const mountEl = document.getElementById('gw-modal-mount');
  const frameEl = document.getElementById('gw-modal-frame');
  const verifyBtn = document.getElementById('gw-modal-verify-btn');

  if (loadingEl) loadingEl.classList.remove('hidden');
  if (mountEl) { mountEl.classList.add('hidden'); mountEl.innerHTML = ''; }
  if (frameEl) { frameEl.classList.add('hidden'); frameEl.src = ''; }
  if (verifyBtn) verifyBtn.classList.add('hidden');
  if (statusEl) statusEl.textContent = 'Initialising secure gateway session…';
  if (titleEl) titleEl.textContent = `${provider.charAt(0).toUpperCase() + provider.slice(1)} Secure Checkout`;
  if (subtitleEl) subtitleEl.textContent = `Fee payment — ${instName}`;
  if (amountEl) amountEl.textContent = `${formatMoney(Number(data.amountDisplay || amount))}`;
  if (orderRef) orderRef.textContent = `Order ${data.orderId}`;

  try { pushModalStack('oxyfit-gateway-modal'); } catch (_) {}
  modal.classList.remove('hidden');
  appState.gatewayOrder = data;

  const runAfterLoad = () => {
    if (loadingEl) loadingEl.classList.add('hidden');
    if (statusEl) statusEl.textContent = `Complete payment securely in the ${provider.charAt(0).toUpperCase() + provider.slice(1)} window, then tap Verify.`;
    if (verifyBtn) verifyBtn.classList.remove('hidden');
  };

  if (provider === 'razorpay') {
    const script = document.createElement('script');
    script.src = 'https://checkout.razorpay.com/v1/checkout.js';
    script.onload = () => {
      if (!window.Razorpay) { runAfterLoad(); return; }
      const gw = appState.memberPaymentGateway || {};
      const rzp = new window.Razorpay({
        key: data.providerKeyId || '',
        order_id: data.providerOrderId,
        amount: data.amount,
        currency: data.currency || 'INR',
        name: instName,
        description: 'Fee Payment',
        prefill: { name: '', email: '', contact: '' },
        theme: { color: '#059669' },
        handler: (resp) => {
          if (appState.gatewayOrder) appState.gatewayOrder.razorpayPaymentId = resp.razorpay_payment_id;
          window.verifyGatewayCheckout();
        },
        modal: { ondismiss: () => {
          if (statusEl) statusEl.textContent = 'Checkout closed. Tap Verify if you already paid.';
          if (verifyBtn) verifyBtn.classList.remove('hidden');
        } }
      });
      rzp.open();
      runAfterLoad();
    };
    script.onerror = () => {
      if (loadingEl) loadingEl.classList.add('hidden');
      if (mountEl) { mountEl.classList.remove('hidden'); mountEl.innerHTML = `<div class="text-center text-slate-700">Razorpay checkout could not be loaded. Use <a href="${escHtml(data.redirectUrl || '#')}" target="_blank" rel="noopener">this payment link</a> or tap Verify after paying.</div>`; }
      if (statusEl) statusEl.textContent = 'Checkout window unavailable.';
      if (verifyBtn) verifyBtn.classList.remove('hidden');
    };
    document.head.appendChild(script);
  } else if (provider === 'stripe') {
    if (frameEl) { frameEl.classList.remove('hidden'); frameEl.src = data.redirectUrl; }
    if (mountEl) {
      mountEl.classList.remove('hidden');
      mountEl.innerHTML = `<div class="text-center text-slate-700 mt-4"><a href="${escHtml(data.redirectUrl)}" target="_blank" rel="noopener" class="underline">Open Stripe Checkout in a new tab</a></div>`;
    }
    runAfterLoad();
  } else if (provider === 'cashfree') {
    const script = document.createElement('script');
    script.src = 'https://sdk.cashfree.com/js/v3/cashfree.js';
    script.onload = () => {
      try {
        if (window.Cashfree) {
          const cf = window.Cashfree({ mode: data.environment || 'sandbox' });
          cf.checkout({ paymentSessionId: data.paymentSessionId, redirectTarget: '_modal' });
        }
      } catch (_) {}
      runAfterLoad();
    };
    script.onerror = () => {
      if (frameEl) { frameEl.classList.remove('hidden'); frameEl.src = data.redirectUrl; }
      if (mountEl) {
        mountEl.classList.remove('hidden');
        mountEl.innerHTML = `<div class="text-center text-slate-700 mt-4"><a href="${escHtml(data.redirectUrl || '#')}" target="_blank" rel="noopener" class="underline">Open Cashfree Checkout in a new tab</a></div>`;
      }
      runAfterLoad();
    };
    document.head.appendChild(script);
  } else if (provider === 'billdesk') {
    loadBillDeskSdkAndOpen(data, runAfterLoad);
  } else {
    runAfterLoad();
  }
};

window.closeGatewayCheckout = function () {
  closeSpecificModal('oxyfit-gateway-modal');
  const loadingEl = document.getElementById('gw-modal-loading');
  const mountEl = document.getElementById('gw-modal-mount');
  const frameEl = document.getElementById('gw-modal-frame');
  const verifyBtn = document.getElementById('gw-modal-verify-btn');
  if (loadingEl) loadingEl.classList.add('hidden');
  if (mountEl) { mountEl.classList.add('hidden'); mountEl.innerHTML = ''; }
  if (frameEl) { frameEl.classList.add('hidden'); frameEl.src = ''; }
  if (verifyBtn) verifyBtn.classList.add('hidden');
  appState.gatewayOrder = null;
};

window.verifyGatewayCheckout = async function () {
  const order = appState.gatewayOrder;
  if (!order || !order.orderId) return;
  if (window.__gwVerifying) return;
  window.__gwVerifying = true;
  const statusEl = document.getElementById('gw-modal-status');
  if (statusEl) statusEl.textContent = 'Verifying payment with gateway…';
  try {
    const body = { orderId: order.orderId };
    if (order.provider === 'razorpay' && order.razorpayPaymentId) body.razorpayPaymentId = order.razorpayPaymentId;
    const res = await apiFetch('/api/member/payments/verify', {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
    });
    const data = await res.json();
    closeSpecificModal('oxyfit-gateway-modal');
    appState.gatewayOrder = null;
    window.__gwVerifying = false;
    if (res.ok && data.success && data.status === 'paid') {
      showLightbox({ title: 'Payment Successful', message: data.message || 'Payment verified and recorded.', type: 'success' });
      await loadMemberPortal();
    } else if (res.ok && data.success && data.status === 'failed') {
      showLightbox({ title: 'Payment Failed', message: data.message || 'Payment was not completed.', type: 'error' });
    } else if (res.ok && data.success) {
      showToast('Payment is still pending — complete it in the gateway window.');
    } else {
      showLightbox({ title: 'Payment Error', message: (data && data.error) || 'Could not verify payment.', type: 'error' });
    }
  } catch (e) {
    window.__gwVerifying = false;
    showLightbox({ title: 'Payment Error', message: 'Network error — could not verify payment.', type: 'error' });
  }
};

async function loadBillDeskSdkAndOpen(data, onReady) {
  const sdkBase = data.sdkBase || 'https://uat.billdesk.com/jssdk/v1/dist/';
  const mountEl = document.getElementById('gw-modal-mount');
  const statusEl = document.getElementById('gw-modal-status');
  const verifyBtn = document.getElementById('gw-modal-verify-btn');
  const loadingEl = document.getElementById('gw-modal-loading');

  const idCss = 'bd-sdk-css';
  const idEs = 'bd-sdk-esm';
  const idNm = 'bd-sdk-nomodule';
  if (!document.getElementById(idCss)) {
    const link = document.createElement('link');
    link.id = idCss; link.rel = 'stylesheet'; link.href = sdkBase + 'billdesksdk/billdesksdk.css';
    document.head.appendChild(link);
  }
  if (!document.getElementById(idEs)) {
    const s = document.createElement('script');
    s.id = idEs; s.type = 'module'; s.src = sdkBase + 'billdesksdk/billdesksdk.esm.js';
    document.head.appendChild(s);
  }
  if (!document.getElementById(idNm)) {
    const s = document.createElement('script');
    s.id = idNm; s.nomodule = ''; s.src = sdkBase + 'billdesksdk.js';
    document.head.appendChild(s);
  }

  let tried = 0;
  const poll = setInterval(() => {
    tried++;
    if (window.loadBillDeskSdk) {
      clearInterval(poll);
      if (loadingEl) loadingEl.classList.add('hidden');
      try {
        window.loadBillDeskSdk({
          responseHandler: (txn) => {
            if (Number(txn?.status) === 200) {
              if (appState.gatewayOrder) appState.gatewayOrder.billdeskTxn = txn;
              window.verifyGatewayCheckout();
            } else {
              if (statusEl) statusEl.textContent = 'Payment was not completed. You can retry in the window or tap Verify.';
              if (verifyBtn) verifyBtn.classList.remove('hidden');
            }
          },
          merchantLogo: data.merchantLogo || undefined,
          flowConfig: {
            merchantId: data.merchantId,
            authToken: data.authToken,
            bdOrderId: data.bdOrderId,
            childWindow: !!data.childWindow,
            retryCount: Number(data.retryCount) || 3
          },
          flowType: 'payments'
        });
      } catch (_) {
        if (mountEl) { mountEl.classList.remove('hidden'); mountEl.innerHTML = `<div class="text-center text-slate-700 mt-4"><a href="${escHtml(data.redirectUrl || '#')}" target="_blank" rel="noopener" class="underline">Open BillDesk Checkout in a new tab</a></div>`; }
        if (verifyBtn) verifyBtn.classList.remove('hidden');
      }
      if (typeof onReady === 'function') onReady();
      return;
    }
    if (tried > 20) {
      clearInterval(poll);
      if (loadingEl) loadingEl.classList.add('hidden');
      if (mountEl) { mountEl.classList.remove('hidden'); mountEl.innerHTML = `<div class="text-center text-slate-700 mt-4">BillDesk SDK did not load. <a href="${escHtml(data.redirectUrl || '#')}" target="_blank" rel="noopener" class="underline">Open BillDesk Checkout in a new tab</a> or tap Verify after paying.</div>`; }
      if (verifyBtn) verifyBtn.classList.remove('hidden');
      if (typeof onReady === 'function') onReady();
    }
  }, 400);
}

window.oxyfitCopyText = async function (text, label) {
  if (!text) return false;
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(text);
    } else {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed'; ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      document.body.removeChild(ta);
    }
    showToast(`${label || 'Text'} copied!`);
    return true;
  } catch (e) {
    showToast('Could not copy to clipboard.');
    return false;
  }
};

window.onPaymentProviderChange = function () {
  const provider = document.getElementById('pg-provider')?.value || 'razorpay';
  const mode = document.getElementById('pg-mode')?.value || 'test';
  const bdFields = document.getElementById('pg-billdesk-fields');
  if (bdFields) bdFields.classList.toggle('hidden', provider !== 'billdesk');

  const keyIdLabel = document.getElementById('pg-key-id-label');
  const keySecretLabel = document.getElementById('pg-key-secret-label');
  const keyIdInput = document.getElementById('pg-key-id');
  const keySecretInput = document.getElementById('pg-key-secret');
  const sdkBaseInput = document.getElementById('pg-sdk-base');

  if (keyIdInput) keyIdInput.placeholder = '';
  if (keySecretInput) keySecretInput.placeholder = '';
  if (keyIdLabel) keyIdLabel.textContent = 'Key ID';
  if (keySecretLabel) keySecretLabel.textContent = 'Secret Key';
  if (sdkBaseInput) sdkBaseInput.placeholder = (mode === 'live' ? 'https://pay.billdesk.com/jssdk/v1/dist/' : 'https://uat.billdesk.com/jssdk/v1/dist/');

  if (provider === 'razorpay') {
    if (keyIdLabel) keyIdLabel.textContent = 'Key ID';
    if (keySecretLabel) keySecretLabel.textContent = 'Secret Key';
    if (keyIdInput) keyIdInput.placeholder = 'rzp_test_… or rzp_live_…';
    if (keySecretInput) keySecretInput.placeholder = 'your_secret';
  } else if (provider === 'stripe') {
    if (keyIdLabel) keyIdLabel.textContent = 'Publishable Key';
    if (keySecretLabel) keySecretLabel.textContent = 'Secret Key';
    if (keyIdInput) keyIdInput.placeholder = 'pk_test_… or pk_live_…';
    if (keySecretInput) keySecretInput.placeholder = 'sk_test_… or sk_live_…';
  } else if (provider === 'cashfree') {
    if (keyIdLabel) keyIdLabel.textContent = 'App ID';
    if (keySecretLabel) keySecretLabel.textContent = 'Secret Key';
    if (keyIdInput) keyIdInput.placeholder = 'TEST… or LIVE…';
    if (keySecretInput) keySecretInput.placeholder = 'your_secret';
  } else if (provider === 'billdesk') {
    if (keyIdLabel) keyIdLabel.textContent = 'BillDesk Key ID';
    if (keySecretLabel) keySecretLabel.textContent = 'Secret Key';
  }
  renderGatewayLinks();
};

function renderGatewayLinks() {
  const body = document.getElementById('pg-links-body');
  const links = appState.paymentGatewayLinks || {};
  if (!body) return;
  const selected = (document.getElementById('pg-provider')?.value || 'razorpay').toLowerCase();
  const mode = (document.getElementById('pg-mode')?.value || 'test').toLowerCase();
  const cards = {
    razorpay: { label: 'Razorpay', dashboardHint: 'Dashboard → Webhooks: add the webhook URL below. Events: payment.captured, payment.failed, order.paid.', docs: 'https://razorpay.com/docs/webhooks/' },
    stripe: { label: 'Stripe', dashboardHint: 'Dashboard → Webhooks → Add endpoint. Event: checkout.session.completed. Signing secret = Webhook Secret above.', docs: 'https://dashboard.stripe.com/webhooks' },
    cashfree: { label: 'Cashfree', dashboardHint: 'Dashboard → Webhook configuration. Events: PAYMENT_SUCCESS_WEBHOOK, PAYMENT_FAILED_WEBHOOK.', docs: 'https://docs.cashfree.com/docs/webhooks' },
    billdesk: { label: 'BillDesk', dashboardHint: 'Return URL handles browser POST/redirect; webhook URL receives the JWS transaction_response.', docs: 'https://docs.billdesk.com/' }
  };
  const c = cards[selected] || cards.razorpay;
  const info = links[selected] || {};
  const webhookUrl = info.webhookUrl || '';
  const returnUrl = info.returnUrl || '';
  const ready = !!(appState.paymentGatewayReady && (appState.paymentGatewayProvider || selected) === selected);
  body.innerHTML = `
    <div class="border rounded-xl p-3.5 ring-2 ring-emerald-500 bg-emerald-50/70 space-y-2.5" data-provider="${escHtml(selected)}">
      <div class="flex items-center gap-2 flex-wrap">
        <div class="font-semibold text-slate-900 text-sm">${escHtml(c.label)} setup</div>
        <span class="text-[10px] px-2 py-0.5 rounded-full border ${mode === 'live' ? 'bg-amber-50 text-amber-800 border-amber-200' : 'bg-slate-100 text-slate-600 border-slate-200'}">${mode === 'live' ? 'Live / Production' : 'Sandbox / Test'}</span>
        <span class="text-[10px] px-2 py-0.5 rounded-full border ${ready ? 'bg-emerald-100 text-emerald-800 border-emerald-200' : 'bg-slate-100 text-slate-500 border-slate-200'}">${ready ? 'Credentials present' : 'Credentials incomplete'}</span>
      </div>
      <p class="text-[11px] text-slate-600 leading-relaxed">${escHtml(c.dashboardHint)}</p>
      <div class="space-y-1.5">
        <div class="flex items-center gap-2">
          <div class="font-mono text-[10px] text-slate-400 w-16 shrink-0">Webhook</div>
          <div class="flex-1 truncate text-[11px] text-slate-800 font-mono">${escHtml(webhookUrl || '—')}</div>
          <button type="button" onclick="oxyfitCopyText('${escHtmlJs(webhookUrl)}', 'Webhook URL')" class="text-[10px] text-indigo-600 underline shrink-0">Copy</button>
        </div>
        <div class="flex items-center gap-2">
          <div class="font-mono text-[10px] text-slate-400 w-16 shrink-0">Return</div>
          <div class="flex-1 truncate text-[11px] text-slate-800 font-mono">${escHtml(returnUrl || '—')}</div>
          <button type="button" onclick="oxyfitCopyText('${escHtmlJs(returnUrl)}', 'Return URL')" class="text-[10px] text-indigo-600 underline shrink-0">Copy</button>
        </div>
      </div>
      <a href="${escHtml(c.docs)}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 text-[11px] font-semibold text-indigo-700 hover:underline">
        <span class="material-symbols-outlined text-sm">open_in_new</span>
        <span>Provider documentation</span>
      </a>
      <p class="text-[10px] text-slate-500">Status reflects stored credentials only — not a live connection test with the provider.</p>
    </div>`;
}

function escHtmlJs(s) {
  // Safe inside a single-quoted JS string nested in a double-quoted HTML attribute:
  // quote/ampersand/line-break characters are emitted as JS hex escapes so the HTML
  // parser can never decode them into attribute or script breakouts.
  return String(s)
    .replace(/\\/g, '\\\\')
    .replace(/'/g, '\\\'')
    .replace(/"/g, '\\x22')
    .replace(/&/g, '\\x26')
    .replace(/</g, '\\x3c')
    .replace(/>/g, '\\x3e')
    .replace(/\r/g, '\\r')
    .replace(/\n/g, '\\n')
    .replace(/\u2028/g, '\\u2028')
    .replace(/\u2029/g, '\\u2029');
}

function setupSupportAndMemberPortalHandlers() {
  document.getElementById('admin-payment-gateway-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    if (form.dataset.busy === '1') return;
    const chk = document.getElementById('pg-enabled');
    if (chk && chk.dataset.pending === '1') {
      showToast('Please wait for the gateway toggle to finish.');
      return;
    }
    form.dataset.busy = '1';
    const submitBtn = form.querySelector('button[type="submit"]');
    if (submitBtn) submitBtn.disabled = true;
    try {
      const payload = {
        enabled: !!chk?.checked,
        provider: document.getElementById('pg-provider')?.value || 'razorpay',
        mode: document.getElementById('pg-mode')?.value || 'test',
        keyId: document.getElementById('pg-key-id')?.value.trim() || '',
        keySecret: document.getElementById('pg-key-secret')?.value.trim() || '',
        currency: document.getElementById('pg-currency')?.value.trim() || 'INR',
        webhookSecret: document.getElementById('pg-webhook-secret')?.value.trim() || '',
        clientId: document.getElementById('pg-client-id')?.value.trim() || '',
        hmacKey: document.getElementById('pg-hmac-key')?.value.trim() || '',
        merchantId: document.getElementById('pg-merchant-id')?.value.trim() || '',
        itemCode: document.getElementById('pg-item-code')?.value.trim() || 'DIRECT',
        uatPrefix: document.getElementById('pg-uat-prefix')?.value.trim() || '',
        merchantLogo: document.getElementById('pg-merchant-logo')?.value.trim() || '',
        sdkBase: document.getElementById('pg-sdk-base')?.value.trim() || '',
        childWindow: document.getElementById('pg-child-window')?.value === 'true',
        retryCount: parseInt(document.getElementById('pg-retry-count')?.value || '3', 10) || 3
      };
      const res = await apiFetch('/api/admin/payment-gateway', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
      const data = await res.json().catch(() => ({}));
      if (res.ok && data.success) {
        if (chk) chk.dataset.confirmed = payload.enabled ? '1' : '0';
        showToast('Payment gateway saved.');
        await loadAdminPaymentGateway();
      } else {
        showLightbox({ title: 'Gateway Error', message: data.error || 'Could not save gateway settings.', type: 'error' });
      }
    } catch (err) {
      showLightbox({ title: 'Gateway Error', message: 'Network error — gateway settings were not saved.', type: 'error' });
    } finally {
      form.dataset.busy = '0';
      if (submitBtn) submitBtn.disabled = false;
    }
  });

  document.getElementById('tenant-bank-details-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    if (form.dataset.busy === '1') return;
    form.dataset.busy = '1';
    const submitBtn = form.querySelector('button[type="submit"]');
    if (submitBtn) submitBtn.disabled = true;
    try {
      const upiId = (document.getElementById('bank-upi-id')?.value.trim() || '').toLowerCase();
      if (upiId && !oxyfitIsValidUpiVpa(upiId)) {
        showLightbox({ title: 'Invalid UPI ID', message: 'Use a valid VPA such as name@bank before saving.', type: 'error' });
        return;
      }
      const branchId = document.getElementById('bank-config-branch')?.value || '';
      const payload = {
        institutionId: appState.activeInstitutionId || 'inst_default',
        branchId: branchId || undefined,
        bankName: document.getElementById('bank-name')?.value.trim() || '',
        bankAccountName: document.getElementById('bank-account-name')?.value.trim() || '',
        bankAccountNumber: document.getElementById('bank-account-number')?.value.trim() || '',
        bankIfsc: document.getElementById('bank-ifsc')?.value.trim().toUpperCase() || '',
        upiId,
        upiPayeeName: document.getElementById('bank-upi-payee-name')?.value.trim() || '',
        upiBrandName: document.getElementById('bank-upi-brand-name')?.value.trim() || '',
        upiLogoUrl: document.getElementById('bank-upi-logo-url')?.value.trim() || '',
        upiBranchLabel: document.getElementById('bank-upi-branch-label')?.value.trim() || '',
        upiEnabled: document.getElementById('bank-upi-enabled')?.checked === true,
        bankTransferEnabled: document.getElementById('bank-transfer-enabled')?.checked === true,
        netBankingEnabled: document.getElementById('bank-netbanking-enabled')?.checked === true,
        paymentInstructions: document.getElementById('bank-instructions')?.value.trim() || ''
      };
      const res = await apiFetch('/api/tenant/bank-details', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
      const data = await res.json().catch(() => ({}));
      if (res.ok && data.success) {
        showToast(branchId ? 'Branch bank & UPI details updated.' : 'Organisation bank & UPI details updated.');
        await loadTenantBankDetails();
      }
      else showLightbox({ title: 'Error', message: data.error || 'Could not save bank details.', type: 'error' });
    } catch (err) {
      showLightbox({ title: 'Error', message: 'Network error — bank details were not saved.', type: 'error' });
    } finally {
      form.dataset.busy = '0';
      if (submitBtn) submitBtn.disabled = false;
    }
  });

  document.getElementById('member-pay-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const mode = getMemberPayMode();
    if (!mode) { showToast('Please select a payment mode first.'); return; }
    const amount = parseFloat(document.getElementById('mp-pay-amount')?.value || '0');
    if (!amount || amount <= 0) { showToast('Enter a valid amount.'); return; }

    const bank = appState.memberBankDetails || {};
    const gw = appState.memberPaymentGateway || {};
    const isFlagOn = (v) => !(v === false || Number(v) === 0);
    const upiEnabled = Boolean(bank.upiId && isFlagOn(bank.upiEnabled));
    const netbankingEnabled = isFlagOn(bank.netBankingEnabled);
    const bankTransferEnabled = isFlagOn(bank.bankTransferEnabled);

    if (mode === 'gateway') {
      if (!(gw.enabled && gw.provider)) { showToast('Online payment gateway is not configured.'); return; }
      await submitMemberGatewayPayment();
      return;
    }

    const customerUpi = document.getElementById('mp-pay-customer-upi')?.value.trim() || '';
    const txRef = document.getElementById('mp-pay-ref')?.value.trim() || '';
    const order = appState.memberUpiOrder;
    const matchingOrder = order && Number(order.amount) === amount;

    if (mode === 'upi') {
      if (!bank.upiId || !upiEnabled) { showLightbox({ title: 'UPI Not Configured', message: 'UPI ID (VPA) is not configured or UPI payments are disabled for this institution.', type: 'error' }); return; }
      const order = appState.memberUpiOrder;
      const matchingOrder = order && Number(order.amount) === amount;
      if (!matchingOrder) {
        // Pay Now: create a server-side UPI order and show the QR / deep link.
        await initiateMemberUpiOrder();
        return;
      }
      if (!appState.memberUpiUtrOpen) {
        // No UTR submitted — just refresh the authoritative server status.
        await refreshMemberUpiStatus(false);
        return;
      }
      const upiUtr = document.getElementById('mp-upi-utr')?.value.trim() || '';
      if (!upiUtr) {
        const utrIn = document.getElementById('mp-upi-utr');
        if (utrIn) utrIn.focus();
        showToast('Enter the UPI reference / UTR shown in your UPI app after paying.');
        return;
      }
      const ok = await showCustomConfirm({
        title: 'Submit UPI Reference',
        message: `Submit UPI reference #${upiUtr} for ${formatMoney(amount)}? The payment remains Pending until the server verifies it with the administration.`,
        confirmText: 'Submit Reference',
        type: 'info'
      });
      if (!ok) return;
      const res = await apiFetch('/api/member/payments/verify', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ orderId: order.orderId, transactionRef: upiUtr, customerUpi })
      });
      const data = await res.json();
      if (res.ok && data.success) {
        const st = String(data.status || 'pending').toLowerCase();
        appState.memberUpiUtrOpen = false;
        const utrWrap = document.getElementById('mp-upi-utr-wrap');
        if (utrWrap) utrWrap.classList.add('hidden');
        const utrInput = document.getElementById('mp-upi-utr');
        if (utrInput) utrInput.value = '';
        if (st === 'paid') {
          stopMemberUpiStatusPolling();
          appState.memberUpiOrder = null;
          renderMemberPayModePanels();
          showLightbox({ title: 'Payment Successful', html: escHtml(data.message || 'Payment verified and recorded.') + (data.invoiceId ? `<br><br>Receipt No: <strong>${escHtml(data.invoiceId)}</strong>` : ''), type: 'success' });
          appState.memberAmountTouched = false;
          await loadMemberPortal();
        } else if (st === 'failed' || st === 'expired') {
          stopMemberUpiStatusPolling();
          order.serverStatus = st;
          order.failureReason = data.failureReason || data.message || '';
          renderMemberUpiStatus({ orderId: order.orderId, status: st, failureReason: order.failureReason, message: data.message || '' });
          showLightbox({ title: 'Payment ' + (st === 'expired' ? 'Expired' : 'Failed'), message: data.failureReason || data.message || 'The payment was not completed.', type: 'error' });
        } else {
          order.transactionRef = data.transactionRef || upiUtr;
          order.statusMessage = data.message || 'UPI reference submitted. Payment stays pending until verified by the server.';
          renderMemberPayModePanels();
          showLightbox({ title: 'Reference Submitted — Awaiting Verification', message: order.statusMessage, type: 'info' });
          startMemberUpiStatusPolling(order.orderId);
        }
      } else {
        showLightbox({ title: 'Payment Error', message: data.error || 'UPI payment submission failed.', type: 'error' });
      }
      return;
    }

    // netbanking — disabled check + Transaction / UTR Reference required
    if (mode === 'netbanking' && !netbankingEnabled) {
      showLightbox({ title: 'Net Banking Disabled', message: 'Net Banking payments are currently disabled for this institution.', type: 'error' }); return;
    }
    // bank_transfer — disabled check + Transaction / UTR Reference required
    if (mode === 'bank_transfer' && !bankTransferEnabled) {
      showLightbox({ title: 'Bank Transfer Disabled', message: 'Bank transfer payments are currently disabled for this institution.', type: 'error' }); return;
    }
    if (!txRef) { showToast(mode === 'netbanking' ? 'Enter the Net Banking UTR / Reference received after your net banking transfer.' : 'Enter the Transaction / UTR Reference received after your bank transfer.'); return; }
    const ok2 = await showCustomConfirm({
      title: mode === 'netbanking' ? 'Confirm Net Banking Payment' : 'Confirm Bank / UPI Payment',
      message: `Submit ${mode === 'netbanking' ? 'net banking' : 'bank transfer'} of ${formatMoney(amount)} with Ref #${txRef}${customerUpi ? ` (payer: ${customerUpi})` : ''}?`,
      confirmText: 'Submit Payment',
      type: 'info'
    });
    if (!ok2) return;
    const res = await apiFetch('/api/member/payments/initiate', {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ amount, paymentMode: mode, transactionRef: txRef, customerUpi })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      e.target.reset();
      appState.memberUpiOrder = null;
      renderMemberPayModePanels();
      if (String(data.status || '') === 'pending') {
        showLightbox({ title: 'Payment Submitted — Awaiting Verification', message: data.message || `Your ${mode === 'netbanking' ? 'net banking' : 'bank transfer'} reference has been submitted and is awaiting verification by the administration.`, type: 'info' });
      } else {
        showLightbox({ title: 'Payment Recorded', message: data.message || 'Fee payment recorded.', type: 'success' });
      }
      appState.memberAmountTouched = false;
      await loadMemberPortal();
    } else {
      showLightbox({ title: 'Payment Error', message: data.error || 'Payment submission failed.', type: 'error' });
    }
  });

  document.querySelectorAll('input[name="mp-pay-mode"]')?.forEach(r => r.addEventListener('change', renderMemberPayModePanels));
  document.addEventListener('change', (e) => { if (e.target?.name === 'mp-pay-mode') renderMemberPayModePanels(); });

  document.getElementById('member-support-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const subject = document.getElementById('mp-tkt-subject')?.value.trim() || '';
    const category = document.getElementById('mp-tkt-category')?.value || 'general';
    const description = document.getElementById('mp-tkt-desc')?.value.trim() || '';
    if (!subject || !description) { showToast('Subject and details are required.'); return; }
    const res = await apiFetch('/api/support-tickets', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ subject, category, description, priority: 'normal' })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      e.target.reset();
      showLightbox({ title: 'Support Query Submitted', message: `Unique Ticket ID: ${data.ticketId || ''}`, type: 'success' });
      await loadMemberPortal();
    } else {
      showLightbox({ title: 'Error', message: data.error || 'Failed to submit support query.', type: 'error' });
    }
  });

  document.getElementById('support-ticket-create-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const selVal = document.getElementById('tkt-person-select')?.value || '';
    if (!selVal || !selVal.includes(':')) {
      showLightbox({ title: 'Selection Required', message: 'Please select a valid Candidate or Staff member from the searchable list.', type: 'warning' });
      return;
    }
    const [relatedType, ...rest] = selVal.split(':');
    const relatedId = rest.join(':');
    const scope = document.getElementById('tkt-scope-hidden')?.value || 'ops';
    const res = await apiFetch('/api/support-tickets', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        relatedType,
        relatedId,
        category: document.getElementById('tkt-category')?.value || 'general',
        priority: document.getElementById('tkt-priority')?.value || 'normal',
        subject: document.getElementById('tkt-subject')?.value.trim() || '',
        description: document.getElementById('tkt-description')?.value.trim() || ''
      })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      closeSpecificModal('support-ticket-modal');
      e.target.reset();
      showLightbox({ title: 'Ticket Created', message: `Ticket ${data.ticketId || ''} created.`, type: 'success' });
      await loadSupportTickets(scope);
    } else {
      showLightbox({ title: 'Ticket Error', message: data.error || 'Could not create support ticket.', type: 'error' });
    }
  });

  document.getElementById('wipe-confirm-phrase')?.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') {
      e.preventDefault();
      validateWipeStep2();
    }
  });

  document.getElementById('danger-wipe-wizard-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const phrase = (document.getElementById('wipe-confirm-phrase')?.value || '').trim().toUpperCase();
    const rootPassword = document.getElementById('wipe-root-password')?.value || '';
    const purgeBackups = !!document.getElementById('wipe-purge-backups')?.checked;
    const submitBtn = e.target.querySelector('button[type="submit"]');
    if (submitBtn) submitBtn.disabled = true;
    try {
      const res = await apiFetch('/api/admin/danger-wipe', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ confirmPhrase: phrase, rootPassword, purgeBackups })
      });
      const data = await res.json().catch(() => ({}));
      if (res.ok && data.success) {
        document.getElementById('wipe-confirm-phrase').value = '';
        document.getElementById('wipe-root-password').value = '';
        setDangerWipeStep(1);
        await loadDatabase();
        await renderAllViews();
        showLightbox({ title: 'System Deep Cleaned', message: data.message || 'Database reset completed.', type: 'success' });
      } else {
        showLightbox({ title: 'Wipe Blocked', message: data.error || `Danger Zone wipe failed (HTTP ${res.status}).`, type: 'error' });
      }
    } catch (err) {
      showLightbox({ title: 'Wipe Error', message: err.message || 'Network or server error during factory reset.', type: 'error' });
    } finally {
      if (submitBtn) submitBtn.disabled = false;
    }
  });

  document.getElementById('schedule-editor-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const id = document.getElementById('sched-id')?.value.trim() || '';
    const payload = {
      id,
      dayOfWeek: document.getElementById('sched-day')?.value || 'Monday',
      branchId: document.getElementById('sched-branch')?.value || 'all',
      startTime: document.getElementById('sched-start')?.value || '17:30',
      endTime: document.getElementById('sched-end')?.value || '19:00',
      sessionTitle: document.getElementById('sched-title')?.value.trim() || '',
      programFocus: document.getElementById('sched-focus')?.value.trim() || '',
      instructorName: document.getElementById('sched-instructor')?.value.trim() || '',
      isActive: !!document.getElementById('sched-active')?.checked
    };
    const res = await apiFetch('/api/schedules', {
      method: id ? 'PUT' : 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      appState.schedules = data.schedules || appState.schedules;
      closeSpecificModal('schedule-editor-modal');
      renderTrainingSchedule();
      showToast(data.message || 'Training schedule saved.');
    } else {
      showLightbox({ title: 'Schedule Error', message: data.error || 'Could not save training schedule.', type: 'error' });
    }
  });

  document.getElementById('root-id-format-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!isSuperAdminRole(appState.userRole)) return;
    const payload = {
      orgPrefix: document.getElementById('idfmt-org')?.value.trim() || String(appState.config?.appTitle || 'OxyFit').replace(/[^A-Za-z0-9]/g, '').toUpperCase() || 'OXYFIT',
      branchPrefix: document.getElementById('idfmt-branch-prefix')?.value.trim() || 'B',
      branchDigits: parseInt(document.getElementById('idfmt-branch-digits')?.value || '3', 10) || 3,
      dateFormat: document.getElementById('idfmt-date-format')?.value || 'YYYYMM',
      seqDigits: parseInt(document.getElementById('idfmt-seq-digits')?.value || '3', 10) || 3,
      entities: {
        staff: document.getElementById('idfmt-ent-staff')?.value.trim() || 'STF',
        student: document.getElementById('idfmt-ent-student')?.value.trim() || 'STD',
        ticket: document.getElementById('idfmt-ent-ticket')?.value.trim() || 'TKT',
        admission: document.getElementById('idfmt-ent-admission')?.value.trim() || 'ADM',
        exam: document.getElementById('idfmt-ent-exam')?.value.trim() || 'EXM',
        invoice: document.getElementById('idfmt-ent-invoice')?.value.trim() || 'INV',
        expense: document.getElementById('idfmt-ent-expense')?.value.trim() || 'EXP',
        ledger: document.getElementById('idfmt-ent-ledger')?.value.trim() || 'LED',
        salary: document.getElementById('idfmt-ent-salary')?.value.trim() || 'SAL',
        enquiry: document.getElementById('idfmt-ent-enquiry')?.value.trim() || 'ENQ'
      }
    };
    const res = await apiFetch('/api/admin/id-formats', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      appState.idFormats = data.idFormats;
      loadAdminIdFormatsForm();
      renderIdFormatPreview();
      showToast(data.message || 'Ecosystem ID format variables saved.');
    } else {
      showLightbox({ title: 'Save Failed', message: data.error || 'Could not update ID format variables.', type: 'error' });
    }
  });

  document.getElementById('ops-support-status-filter')?.addEventListener('change', () => loadSupportTickets('ops'));
  document.getElementById('admin-support-status-filter')?.addEventListener('change', () => loadSupportTickets('admin'));
}

// ==========================================
// CRM ENQUIRIES + DASHBOARD DETAIL LIGHTBOXES
// ==========================================
const ENQUIRY_STATUS_LABELS = {
  new: 'New',
  follow_up: 'Follow-up',
  in_progress: 'In Progress',
  interested: 'Interested',
  converted: 'Converted',
  lost: 'Lost'
};

async function loadEnquiries() {
  if (!canUserAccessModule('enquiries', 'view')) return;
  const branch = appState.activeBranchId || 'all';
  const { data, error } = await fetchWithRetry(`/api/enquiries?branch=${encodeURIComponent(branch)}`);
  if (error || !data?.success) return;
  appState.enquiries = data.enquiries || [];
  appState.enquiryPipeline = data.pipeline || null;
  renderEnquiryPipeline();
  renderEnquiriesTable();
  const openEl = document.getElementById('stat-open-enquiries');
  if (openEl && data.pipeline) {
    const openCount = (data.pipeline.new || 0) + (data.pipeline.follow_up || 0) + (data.pipeline.in_progress || 0) + (data.pipeline.interested || 0);
    openEl.textContent = String(openCount);
  }
}

function renderEnquiryPipeline() {
  const el = document.getElementById('enquiry-pipeline-cards');
  if (!el) return;
  const p = appState.enquiryPipeline || {};
  const cards = [
    ['new', 'New', 'bg-sky-50 text-sky-700 border-sky-200'],
    ['follow_up', 'Follow-up', 'bg-amber-50 text-amber-700 border-amber-200'],
    ['in_progress', 'In Progress', 'bg-indigo-50 text-indigo-700 border-indigo-200'],
    ['interested', 'Interested', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
    ['converted', 'Converted', 'bg-teal-50 text-teal-700 border-teal-200'],
    ['lost', 'Lost', 'bg-slate-50 text-slate-600 border-slate-200']
  ];
  el.innerHTML = cards.map(([key, label, cls]) => `
    <button type="button" onclick="document.getElementById('enquiry-status-filter').value='${key}'; renderEnquiriesTable();" class="p-3 rounded-xl border ${cls} text-left hover:shadow transition">
      <div class="text-[10px] font-semibold uppercase tracking-wider opacity-80">${label}</div>
      <div class="text-xl font-bold mt-1">${Number(p[key] || 0)}</div>
    </button>`).join('');
}

function renderEnquiriesTable() {
  const body = document.getElementById('enquiries-table-body');
  if (!body) return;
  const q = String(document.getElementById('enquiry-search')?.value || '').toLowerCase().trim();
  const st = String(document.getElementById('enquiry-status-filter')?.value || '');
  let rows = appState.enquiries || [];
  if (st) rows = rows.filter(r => String(r.status || '') === st);
  if (q) {
    rows = rows.filter(r => [r.enquiryId, r.name, r.phone, r.email, r.interest, r.assignedName]
      .some(v => String(v || '').toLowerCase().includes(q)));
  }
  if (!rows.length) {
    body.innerHTML = `<tr><td colspan="8" class="px-4 py-8 text-center text-slate-400">No enquiries found.</td></tr>`;
    return;
  }
  const canEdit = canUserAccessModule('enquiries', 'edit');
  const canConvert = canUserAccessModule('enquiries', 'approve');
  const canLose = canUserAccessModule('enquiries', 'reject');
  body.innerHTML = rows.map(r => `
    <tr class="hover:bg-slate-50 cursor-pointer" onclick="openEnquiryDetail('${escHtmlJs(r.id)}')">
      <td class="px-4 py-3 font-mono text-[11px] font-semibold text-violet-700">${escHtml(r.enquiryId || r.id)}</td>
      <td class="px-4 py-3 font-semibold text-slate-900">${escHtml(r.name || '')}</td>
      <td class="px-4 py-3 text-slate-600">${escHtml(r.phone || '—')}<div class="text-[10px] text-slate-400">${escHtml(r.email || '')}</div></td>
      <td class="px-4 py-3 text-slate-600 max-w-[180px] truncate" title="${escHtml(r.interest || '')}">${escHtml(r.interest || '—')}</td>
      <td class="px-4 py-3"><span class="status-badge status-${escHtml(r.status || 'new')}">${escHtml(ENQUIRY_STATUS_LABELS[r.status] || r.status)}</span></td>
      <td class="px-4 py-3 text-slate-600">${escHtml((r.nextFollowUpAt || '').slice(0, 16).replace('T', ' ') || '—')}</td>
      <td class="px-4 py-3 text-slate-600">${escHtml(r.assignedName || 'Unassigned')}</td>
      <td class="px-4 py-3 text-right oxy-row-actions-cell" onclick="event.stopPropagation()">
        ${oxyfitRowActionsHtml([
          { icon: 'visibility', label: 'Open', onclick: `openEnquiryDetail('${escHtmlJs(r.id)}')` },
          ...(canEdit ? [{ icon: 'event', label: 'Follow-up', onclick: `openEnquiryDetail('${escHtmlJs(r.id)}')` }] : []),
          ...(canConvert && r.status !== 'converted' ? [{ icon: 'how_to_reg', label: 'Convert', onclick: `convertEnquiry('${escHtmlJs(r.id)}')` }] : []),
          ...(canLose && r.status !== 'lost' ? [{ icon: 'cancel', label: 'Mark Lost', onclick: `loseEnquiry('${escHtmlJs(r.id)}')`, danger: true }] : [])
        ])}
      </td>
    </tr>`).join('');
}

async function openEnquiryDetail(id) {
  const { data, error } = await fetchWithRetry(`/api/enquiries/${encodeURIComponent(id)}`);
  if (error || !data?.success) {
    showToast(error || data?.error || 'Failed to load enquiry', 'error');
    return;
  }
  const e = data.enquiry;
  const acts = data.activities || [];
  const canEdit = canUserAccessModule('enquiries', 'edit');
  const canConvert = canUserAccessModule('enquiries', 'approve');
  const canLose = canUserAccessModule('enquiries', 'reject');
  const statusOpts = Object.entries(ENQUIRY_STATUS_LABELS).map(([k, v]) =>
    `<option value="${k}" ${e.status === k ? 'selected' : ''}>${v}</option>`).join('');
  const timeline = acts.map(a => `
    <div class="border-l-2 border-violet-200 pl-3 py-1.5">
      <div class="text-[11px] font-semibold text-slate-800">${escHtml(a.activityType || 'note')} · ${escHtml((a.createdAt || '').slice(0, 16).replace('T', ' '))}</div>
      <div class="text-[11px] text-slate-600">${escHtml(a.note || '')}</div>
      <div class="text-[10px] text-slate-400">${escHtml(a.actorName || '')}</div>
    </div>`).join('') || '<p class="text-xs text-slate-400">No activity yet.</p>';

  showLightbox({
    title: `Enquiry ${e.enquiryId || e.id}`,
    type: 'info',
    wide: true,
    html: `
      <div class="space-y-4 text-left text-xs">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div><label class="font-semibold text-slate-600">Name</label><div class="font-bold text-slate-900 text-sm">${escHtml(e.name)}</div></div>
          <div><label class="font-semibold text-slate-600">Status</label>
            <select id="enq-detail-status" class="w-full mt-1 rounded-lg border border-slate-200 px-2 py-1.5" ${canEdit ? '' : 'disabled'}>${statusOpts}</select>
          </div>
          <div><label class="font-semibold text-slate-600">Phone</label><div>${escHtml(e.phone || '—')}</div></div>
          <div><label class="font-semibold text-slate-600">Email</label><div>${escHtml(e.email || '—')}</div></div>
          <div class="sm:col-span-2"><label class="font-semibold text-slate-600">Interest</label><div>${escHtml(e.interest || '—')}</div></div>
          <div class="sm:col-span-2"><label class="font-semibold text-slate-600">Notes</label><div class="whitespace-pre-wrap">${escHtml(e.notes || '—')}</div></div>
          <div class="sm:col-span-2"><label class="font-semibold text-slate-600">Follow-up note</label>
            <textarea id="enq-detail-note" rows="2" class="w-full mt-1 rounded-lg border border-slate-200 px-2 py-1.5" placeholder="Add follow-up note…" ${canEdit ? '' : 'disabled'}></textarea>
          </div>
          <div><label class="font-semibold text-slate-600">Next follow-up</label>
            <input type="datetime-local" id="enq-detail-followup" class="w-full mt-1 rounded-lg border border-slate-200 px-2 py-1.5" ${canEdit ? '' : 'disabled'} />
          </div>
        </div>
        <div class="space-y-1 max-h-40 overflow-y-auto"><h4 class="font-bold text-slate-800">Activity</h4>${timeline}</div>
        <div class="flex flex-wrap gap-2 justify-end pt-2 border-t border-slate-100">
          ${canEdit ? `<button type="button" class="px-3 py-1.5 rounded-xl bg-violet-600 text-white font-semibold" onclick="saveEnquiryFollowUp('${escHtmlJs(e.id)}')">Save Follow-up</button>` : ''}
          ${canConvert && e.status !== 'converted' ? `<button type="button" class="px-3 py-1.5 rounded-xl bg-emerald-600 text-white font-semibold" onclick="convertEnquiry('${escHtmlJs(e.id)}')">Convert to Admission</button>` : ''}
          ${canLose && e.status !== 'lost' ? `<button type="button" class="px-3 py-1.5 rounded-xl bg-slate-700 text-white font-semibold" onclick="loseEnquiry('${escHtmlJs(e.id)}')">Mark Lost</button>` : ''}
        </div>
      </div>`
  });
}

async function saveEnquiryFollowUp(id) {
  const note = document.getElementById('enq-detail-note')?.value || '';
  const status = document.getElementById('enq-detail-status')?.value || '';
  const next = document.getElementById('enq-detail-followup')?.value || '';
  const body = { status, activityNote: note || 'Follow-up saved.', nextFollowUpAt: next ? new Date(next).toISOString() : null, markContacted: true };
  const { data, error } = await fetchWithRetry(`/api/enquiries/${encodeURIComponent(id)}/follow-up`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
  if (error || !data?.success) { showToast(error || data?.error || 'Save failed', 'error'); return; }
  showToast('Follow-up saved');
  await loadEnquiries();
  openEnquiryDetail(id);
}

async function convertEnquiry(id) {
  const { data, error } = await fetchWithRetry(`/api/enquiries/${encodeURIComponent(id)}/convert`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
  if (error || !data?.success) { showToast(error || data?.error || 'Convert failed', 'error'); return; }
  showToast(`Converted to admission ${data.admissionId || ''}`);
  await loadEnquiries();
  closeLightbox?.();
}

async function loseEnquiry(id) {
  const reason = prompt('Lost reason:') || 'Not interested';
  const { data, error } = await fetchWithRetry(`/api/enquiries/${encodeURIComponent(id)}/lose`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ reason }) });
  if (error || !data?.success) { showToast(error || data?.error || 'Update failed', 'error'); return; }
  showToast('Marked as lost');
  await loadEnquiries();
  closeLightbox?.();
}

function openEnquiryCreateModal() {
  const inputCls = 'w-full mt-1 rounded-lg border border-slate-200 px-2 py-1.5';
  const staffOpts = (appState.users || [])
    .filter(u => String(u.role || '').toLowerCase() !== 'member' && String(u.status || 'active').toLowerCase() === 'active')
    .map(u => `<option value="${escHtml(u.id)}">${escHtml(u.name || u.username)} (${escHtml(u.role || '')})</option>`).join('');
  showLightbox({
    title: 'New Enquiry',
    subtitle: 'Capture a walk-in, call or website lead and plan the follow-up',
    icon: 'person_add',
    type: 'info',
    wide: true,
    html: `
      <form id="enq-create-form" class="space-y-4 text-left text-xs" onsubmit="return submitNewEnquiry(event)">
        <fieldset class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <legend class="text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Contact</legend>
          <div class="sm:col-span-2"><label for="enq-new-name" class="font-semibold">Name *</label><input required id="enq-new-name" autocomplete="name" class="${inputCls}" /></div>
          <div><label for="enq-new-phone" class="font-semibold">Phone</label><input id="enq-new-phone" type="tel" autocomplete="tel" class="${inputCls}" placeholder="Phone or email is required" /></div>
          <div><label for="enq-new-email" class="font-semibold">Email</label><input type="email" id="enq-new-email" autocomplete="email" class="${inputCls}" /></div>
        </fieldset>
        <fieldset class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <legend class="text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">Lead details</legend>
          <div class="sm:col-span-2"><label for="enq-new-interest" class="font-semibold">Interested service / programme</label><input id="enq-new-interest" class="${inputCls}" /></div>
          <div><label for="enq-new-source" class="font-semibold">Lead source</label>
            <select id="enq-new-source" class="${inputCls}">
              <option value="walk_in">Walk-in</option><option value="phone">Phone</option><option value="website">Website</option>
              <option value="referral">Referral</option><option value="social">Social Media</option><option value="other">Other</option>
            </select>
          </div>
          <div><label for="enq-new-priority" class="font-semibold">Priority</label>
            <select id="enq-new-priority" class="${inputCls}">
              <option value="low">Low</option><option value="normal" selected>Normal</option><option value="high">High</option><option value="urgent">Urgent</option>
            </select>
          </div>
          <div><label for="enq-new-assignee" class="font-semibold">Assign to</label>
            <select id="enq-new-assignee" class="${inputCls}"><option value="">Unassigned</option>${staffOpts}</select>
          </div>
          <div><label for="enq-new-followup" class="font-semibold">Follow-up date</label><input type="datetime-local" id="enq-new-followup" class="${inputCls}" /></div>
          <div class="sm:col-span-2"><label for="enq-new-notes" class="font-semibold">Notes</label><textarea id="enq-new-notes" rows="2" class="${inputCls}"></textarea></div>
        </fieldset>
        <div id="enq-new-duplicate" class="hidden rounded-xl border border-amber-200 bg-amber-50 p-3 text-amber-800"></div>
        <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
          <button type="button" onclick="closeLightbox()" class="oxy-btn oxy-btn-secondary">Cancel</button>
          <button type="submit" id="enq-new-submit" class="oxy-btn oxy-btn-primary"><span class="material-symbols-outlined">person_add</span>Save Enquiry</button>
        </div>
      </form>`
  });
}

async function submitNewEnquiry(ev) {
  ev.preventDefault();
  const form = document.getElementById('enq-create-form');
  const submitBtn = document.getElementById('enq-new-submit');
  if (form?.dataset.busy === '1') return false;
  const val = (id) => document.getElementById(id)?.value?.trim() || '';
  const followUp = val('enq-new-followup');
  const body = {
    name: val('enq-new-name'),
    phone: val('enq-new-phone'),
    email: val('enq-new-email'),
    interest: val('enq-new-interest'),
    source: val('enq-new-source') || 'walk_in',
    priority: val('enq-new-priority') || 'normal',
    assignedTo: val('enq-new-assignee'),
    nextFollowUpAt: followUp ? new Date(followUp).toISOString() : null,
    notes: val('enq-new-notes'),
    confirmDuplicate: form?.dataset.confirmDuplicate === '1',
    branchId: appState.activeBranchId === 'all' ? oxyfitBranchOrDefault(appState.currentUser?.branchId) : appState.activeBranchId
  };
  if (!body.phone && !body.email) {
    showToast('Enter a phone number or email address.', 'error');
    return false;
  }
  if (form) form.dataset.busy = '1';
  if (submitBtn) submitBtn.disabled = true;
  const { data, error, status, errorData } = await fetchWithRetry('/api/enquiries', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
  if (form) form.dataset.busy = '0';
  if (submitBtn) submitBtn.disabled = false;
  if (status === 409 && errorData?.duplicate) {
    const box = document.getElementById('enq-new-duplicate');
    if (box && form) {
      box.innerHTML = `<div class="font-semibold mb-1">Possible duplicate — an open enquiry already exists:</div>`
        + (errorData.duplicates || []).map(d => `<div>${escHtml(d.enquiryId || d.id)} · ${escHtml(d.name)} · ${escHtml(d.phone || d.email || '')} · ${escHtml(ENQUIRY_STATUS_LABELS[d.status] || d.status)}</div>`).join('')
        + `<div class="mt-1">Submit again to register it anyway.</div>`;
      box.classList.remove('hidden');
      form.dataset.confirmDuplicate = '1';
      if (submitBtn) submitBtn.textContent = 'Register Anyway';
    }
    return false;
  }
  if (error || !data?.success) { showToast(error || data?.error || 'Create failed', 'error'); return false; }
  showToast(`Enquiry ${data.enquiry?.enquiryId || ''} registered`);
  closeLightbox?.();
  await loadEnquiries();
  return false;
}

/** Central dashboard metric -> module/filter mapping (shared by ROOT/Admin and Operations dashboards). */
const DASHBOARD_METRIC_ROUTES = {
  branches: {
    adminOnly: true,
    adminTarget: { adminSec: 'branches' }
  },
  members: {
    target: {
      tab: 'directory', privileged: true,
      apply: () => applyDirectoryMetric({ status: 'all', belt: 'all', branch: 'all', sort: 'newest', search: '' })
    }
  },
  staff: {
    target: { tab: 'manager-users', apply: () => { const s = document.getElementById('staff-search-input'); if (s) s.value = ''; } },
    adminTarget: { adminSec: 'users' }
  },
  revenue: {
    target: {
      tab: 'financials', privileged: true,
      apply: (surface) => applyFinanceMetric('invoices', surface === 'admin' ? 'all' : 'month')
    }
  },
  expenses: {
    target: {
      tab: 'financials', privileged: true,
      apply: () => applyFinanceMetric('expenses', 'all')
    }
  },
  dues: {
    target: {
      tab: 'directory', privileged: true,
      apply: () => applyDirectoryMetric({ status: 'due', belt: 'all', branch: 'all', sort: 'newest', search: '' })
    }
  },
  attendance: {
    target: { tab: 'attendance', privileged: true, apply: () => applyAttendanceMetric() }
  },
  admissions: {
    target: {
      tab: 'directory', privileged: true,
      apply: () => applyDirectoryMetric({ status: 'all', belt: 'all', branch: 'all', sort: 'newest', search: '' })
    }
  },
  pendingAdmissions: {
    target: {
      tab: 'belt-exam', privileged: true,
      apply: () => {
        const sel = document.getElementById('adm-status-filter');
        if (sel) sel.value = 'pending';
        switchAppConsoleTab('admissions');
      }
    }
  },
  exams: {
    target: {
      tab: 'belt-exam', privileged: true,
      apply: () => {
        const sel = document.getElementById('be-status-filter');
        if (sel) sel.value = 'pending';
        const search = document.getElementById('be-search-input');
        if (search) search.value = '';
        switchAppConsoleTab('beltexams');
      }
    }
  },
  enquiries: {
    target: { tab: 'enquiries' }
  },
  support: {
    target: { tab: 'support' },
    adminTarget: { adminSec: 'support' }
  },
  tickets: {
    adminOnly: true,
    adminTarget: { adminSec: 'support' }
  }
};

function applyDirectoryMetric(filters) {
  appState.directoryPage = 1;
  const set = (id, val) => { const el = document.getElementById(id); if (el && val !== undefined) el.value = val; };
  set('dir-status-filter', filters.status || 'all');
  set('dir-belt-filter', filters.belt || 'all');
  set('dir-branch-filter', filters.branch || 'all');
  set('dir-sort-select', filters.sort || 'newest');
  set('dir-search-input', filters.search || '');
  renderDirectory();
}

function applyFinanceMetric(tab, period) {
  appState.finPeriod = period || 'month';
  document.querySelectorAll('#fin-period-seg [data-period]').forEach(btn => {
    btn.setAttribute('aria-selected', String(btn.dataset.period === appState.finPeriod));
  });
  const search = document.getElementById('fin-search-input');
  if (search) search.value = '';
  switchFinanceTab(tab);
  rerenderFinance();
}

function applyAttendanceMetric() {
  const dateInput = document.getElementById('attendance-date');
  if (dateInput) dateInput.value = getTodayDateStr();
  const set = (id, val) => { const el = document.getElementById(id); if (el) el.value = val; };
  set('attendance-search-input', '');
  set('attendance-belt-filter', 'all');
  set('attendance-branch-filter', 'all');
  renderAttendance();
}

window.openDashboardMetric = function (kind) {
  const route = DASHBOARD_METRIC_ROUTES[kind];
  if (!route) return;
  if (kind === 'revenue' && !canViewTotalIncome()) {
    showToast('Total income is restricted to Admin, Global Manager and Branch Manager roles.', 'error');
    return;
  }
  const role = appState.userRole;
  const isAdminSurface = isSuperAdminRole(role) || isTenantAdminRole(role);
  if (route.adminOnly && !isAdminSurface) {
    showToast('This module is not available for your role.', 'error');
    return;
  }
  const surface = appState.activeTab === 'admin-dashboard' ? 'admin' : 'ops';
  const target = (surface === 'admin' && route.adminTarget)
    ? route.adminTarget
    : (route.target || route.adminTarget);
  if (!target) return;

  if (target.adminSec) {
    if (!isTabAllowedForRole('admin-settings', role, target.adminSec)) {
      showToast('You do not have permission to open this module.', 'error');
      return;
    }
    switchAdminSection(target.adminSec);
    return;
  }

  const allowed = isAdminSurface
    ? true
    : (isTabAllowedForRole(target.tab, role) && isTabModuleEnabled(target.tab));
  if (!allowed) {
    showToast('You do not have permission to open this module.', 'error');
    return;
  }
  switchTab(target.tab, true, { allowPrivileged: !!target.privileged });
  if (typeof target.apply === 'function') target.apply(surface);
};

function applyTerminologyLabels() {
  document.querySelectorAll('.term-members-label').forEach(el => { el.textContent = `${tTerm('member', 'Member')} Directory`; });
  document.querySelectorAll('.term-members-plural').forEach(el => { el.textContent = `Total ${tTerm('member_plural', 'Members')}`; });
  document.querySelectorAll('.term-attendance-label').forEach(el => { el.textContent = 'Attendance'; });
  document.querySelectorAll('.term-exam-label').forEach(el => { el.textContent = `${tTerm('exam', 'Exam')} Candidates`; });
  applyBusinessCategoryUi();
}

/** Drive labels, placeholders, and module visibility from business category / terminology. */
function applyBusinessCategoryUi() {
  const term = appState.terminology || {};
  const member = term.member || 'Member';
  const memberPlural = term.member_plural || 'Members';
  const branch = term.branch || 'Branch';
  const admission = term.admission || 'Admission';
  const exam = term.exam || 'Exam';
  const examEnabled = !!(term.exam_enabled) || isModuleEnabled('exams');
  const modules = Array.isArray(appState.enabledModules) ? appState.enabledModules : [];

  document.querySelectorAll('[data-term]').forEach(el => {
    const key = el.getAttribute('data-term');
    const tpl = el.getAttribute('data-term-tpl') || '{term}';
    if (key && term[key]) el.textContent = tpl.replace('{term}', term[key]);
  });
  populateMemberLevelSelects();
  populateRegistrationPlans();
  document.querySelectorAll('[data-term-placeholder]').forEach(el => {
    const key = el.getAttribute('data-term-placeholder');
    const tpl = el.getAttribute('data-term-placeholder-tpl') || '{term}';
    if (key && term[key]) el.setAttribute('placeholder', tpl.replace('{term}', term[key]));
  });

  // Admission / assessment naming
  document.querySelectorAll('.term-admission-label').forEach(el => { el.textContent = admission; });
  document.querySelectorAll('.term-exam-name').forEach(el => { el.textContent = exam; });
  document.querySelectorAll('.term-branch-label').forEach(el => { el.textContent = branch; });

  // Module visibility from business category enabledModules. Uses a dedicated class so
  // toggling a module never fights role-based `.hidden` visibility or leaves stale state.
  const moduleNavMap = {
    exams: ['[data-tab="belt-exam"]', '#nav-belt-exam-link', '.module-exams-only', '[data-module="exams"]', '#app-console-tab-beltexams', '#app-console-sec-beltexams'],
    admissions: ['[data-tab="admin-settings"][data-admin-sec="approvals"]', '#nav-admin-approvals-link', '.module-admissions-only', '[data-module="admissions"]', '#stat-new-admissions-card', '#stat-pending-admissions-card', '#app-console-tab-admissions', '#app-console-sec-admissions', '#public-admission-open-link'],
    enquiries: ['[data-tab="enquiries"]', '#nav-enquiries-link', '#nav-admin-enquiries-link', '#view-enquiries'],
    schedules: ['[data-tab="schedule"]', '#nav-classes-link', '#view-schedule'],
    expenses: ['[data-tab="expenses"]'],
    payroll: ['[data-tab="payroll"]'],
    idcards: ['[data-idcard-action]']
  };
  Object.entries(moduleNavMap).forEach(([mod, sels]) => {
    let on = !modules.length || modules.includes(mod) || isModuleEnabled(mod);
    if (mod === 'exams') on = on && examEnabled;
    sels.forEach(sel => document.querySelectorAll(sel).forEach(el => el.classList.toggle('module-hide', !on)));
  });

  // Dynamic placeholders for admission / exam / CRM
  const setPh = (id, text) => { const el = document.getElementById(id); if (el && text) el.setAttribute('placeholder', text); };
  setPh('enquiry-search', `Search ${member.toLowerCase()} name, phone, email, ID…`);
  setPh('enq-new-interest', `${admission} interest / programme`);
  document.querySelectorAll('label[for="be-cfg-enabled"], .term-exam-label').forEach(el => {
    if (el && exam) el.textContent = el.textContent.replace(/Belt Exam|Exam|Assessment/i, exam);
  });
  const newAdmChk = document.getElementById('cfg-new-admission-enabled') || document.getElementById('na-cfg-enabled');
  if (newAdmChk) {
    const lab = document.querySelector(`label[for="${newAdmChk.id}"]`);
    if (lab) lab.textContent = `Enable new ${admission.toLowerCase()} applications`;
  }

  applyLiveLogoDisplayClasses();
}

// ==========================================
// WHITE-LABEL BUSINESS CATEGORY SETTINGS
// ==========================================
async function loadBusinessCategorySettings() {
  const sel = document.getElementById('cfg-business-category');
  if (!sel) return;
  const { data, error } = await fetchWithRetry('/api/admin/business-categories');
  if (error || !data?.success) return;
  const cats = data.categories || [];
  const cur = data.current || {};
  sel.innerHTML = cats.map(c =>
    `<option value="${escHtml(c.id)}" ${c.id === cur.businessCategory ? 'selected' : ''}>${escHtml(c.name)}</option>`
  ).join('');
  const terms = cur.terminology || {};
  const setV = (id, v) => { const el = document.getElementById(id); if (el) el.value = v || ''; };
  setV('cfg-term-member', terms.member);
  setV('cfg-term-member-plural', terms.member_plural);
  setV('cfg-term-staff', terms.staff);
  setV('cfg-term-branch', terms.branch);
  setV('cfg-currency', cur.currency || 'INR');
  setV('cfg-timezone', cur.timezone || 'Asia/Kolkata');
  setV('cfg-institution-domain', cur.domain || '');
  appState._businessCategories = cats;
  appState.businessCategory = cur.businessCategory;
  if (cur.terminology) appState.terminology = cur.terminology;
  if (cur.enabledModules) appState.enabledModules = cur.enabledModules;
  applyTerminologyLabels();
}

async function saveBusinessCategorySettings() {
  const body = {
    businessCategory: document.getElementById('cfg-business-category')?.value || 'gym_fitness',
    terminology: {
      member: document.getElementById('cfg-term-member')?.value?.trim() || '',
      member_plural: document.getElementById('cfg-term-member-plural')?.value?.trim() || '',
      staff: document.getElementById('cfg-term-staff')?.value?.trim() || '',
      branch: document.getElementById('cfg-term-branch')?.value?.trim() || ''
    },
    currency: document.getElementById('cfg-currency')?.value?.trim() || 'INR',
    timezone: document.getElementById('cfg-timezone')?.value?.trim() || 'Asia/Kolkata',
    domain: document.getElementById('cfg-institution-domain')?.value?.trim() || ''
  };
  const { data, error } = await fetchWithRetry('/api/admin/business-category', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body)
  });
  if (error || !data?.success) {
    showToast(error || data?.error || 'Failed to save business category', 'error');
    return;
  }
  showToast(data.message || 'Business category saved');
  if (data.result?.terminology) appState.terminology = data.result.terminology;
  if (data.result?.enabledModules) appState.enabledModules = data.result.enabledModules;
  if (data.result?.businessCategory) appState.businessCategory = data.result.businessCategory;
  applyTerminologyLabels();
  await loadBusinessCategorySettings();
}

window.setBrandingTab = function (tab) {
  const root = document.getElementById('admin-sec-branding');
  if (!root) return;
  const key = root.querySelector(`[data-cfg-panel="${tab}"]`) ? tab : 'business';
  root.querySelectorAll('[data-cfg-tab]').forEach(b => b.classList.toggle('active', b.dataset.cfgTab === key));
  root.querySelectorAll('[data-cfg-panel]').forEach(p => p.classList.toggle('hidden', p.dataset.cfgPanel !== key));
  document.getElementById('branding-savebar')?.classList.toggle('hidden', !['identity', 'links', 'placement', 'idcard', 'website'].includes(key));
  const hex = document.getElementById('cfg-primary-color')?.value || '';
  const sw = root.querySelector('.oxy-cfg-swatch');
  if (sw && /^#[0-9a-fA-F]{6}$/.test(hex)) sw.value = hex;
  if (key === 'website') {
    window.renderGalleryItems?.();
    window.syncBannerPreview?.();
    window.refreshBrandingPreviews?.();
  }
};

function oxyCfgObject(value) {
  if (value && typeof value === 'object' && !Array.isArray(value)) return value;
  if (typeof value === 'string' && value.trim()) {
    try { const parsed = JSON.parse(value); if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) return parsed; } catch (_) {}
  }
  return {};
}

window.syncBannerPreview = function () {
  const wrap = document.getElementById('cfg-banner-preview');
  if (!wrap) return;
  const url = (document.getElementById('cfg-banner-image-url')?.value || '').trim();
  const enabled = !!document.getElementById('cfg-banner-enabled')?.checked;
  const img = document.getElementById('cfg-banner-preview-img');
  const heading = document.getElementById('cfg-banner-preview-heading');
  const body = document.getElementById('cfg-banner-preview-body');
  const safe = /^(https?:\/\/|assets\/|uploads\/)/i.test(url) && !url.includes('..');
  if (img) {
    if (safe) { img.src = url; img.style.display = 'block'; img.alt = (document.getElementById('cfg-banner-alt')?.value || 'Banner preview'); }
    else { img.removeAttribute('src'); img.style.display = 'none'; }
  }
  if (heading) heading.textContent = (document.getElementById('cfg-banner-heading')?.value || '').trim() || (enabled ? 'Main banner' : 'Banner preview');
  if (body) body.textContent = (document.getElementById('cfg-banner-body')?.value || '').trim() || (enabled ? 'This banner will appear near the top of public website pages.' : 'Enable the banner and choose an image to preview it here.');
  wrap.classList.toggle('is-disabled', !enabled);
};

window.renderGalleryItems = function () {
  const wrap = document.getElementById('cfg-gallery-items');
  const preview = document.getElementById('cfg-gallery-preview');
  if (!wrap) return;
  const items = Array.isArray(window.__galleryItems) ? window.__galleryItems : (window.__galleryItems = []);
  wrap.innerHTML = '';
  if (preview) preview.innerHTML = '';
  if (!items.length) {
    const empty = document.createElement('p');
    empty.className = 'text-[11px] text-slate-400 border border-dashed border-slate-200 rounded-lg p-3 text-center';
    empty.textContent = 'No post links yet. Add post or reel URLs, or leave empty to show a profile fallback card.';
    wrap.appendChild(empty);
    return;
  }
  items.forEach((item, idx) => {
    const row = document.createElement('div');
    row.className = 'oxy-gallery-row';
    row.innerHTML = `
      <div class="oxy-gallery-row-head">
        <span class="font-semibold text-slate-700">Item ${idx + 1}${item.url ? ' · <span class="font-normal text-slate-400">' + escHtml(String(item.url).replace(/^https?:\/\/(www\.)?instagram\.com/i, 'instagram.com')) + '</span>' : ''}</span>
        <span class="flex items-center gap-1">
          <button type="button" class="oxy-icon-btn" onclick="window.moveGalleryItem(${idx}, -1)" ${idx === 0 ? 'disabled' : ''} aria-label="Move item ${idx + 1} up" title="Move up"><span class="material-symbols-outlined">arrow_upward</span></button>
          <button type="button" class="oxy-icon-btn" onclick="window.moveGalleryItem(${idx}, 1)" ${idx === items.length - 1 ? 'disabled' : ''} aria-label="Move item ${idx + 1} down" title="Move down"><span class="material-symbols-outlined">arrow_downward</span></button>
          <button type="button" class="oxy-icon-btn danger" onclick="window.removeGalleryItem(${idx})" aria-label="Remove item ${idx + 1}" title="Remove"><span class="material-symbols-outlined">delete</span></button>
        </span>
      </div>
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
        <div class="sm:col-span-2"><label class="font-semibold text-slate-600 block mb-1">Instagram post, reel or TV URL</label><input type="text" class="w-full" value="${escHtml(item.url || '')}" placeholder="https://www.instagram.com/p/XXXX/" oninput="window.updateGalleryItem(${idx}, 'url', this.value); window.renderGalleryPreview?.()" /></div>
        <div><label class="font-semibold text-slate-600 block mb-1">Image URL (optional)</label><input type="text" class="w-full" value="${escHtml(item.imageUrl || '')}" placeholder="uploads/branding/post.jpg or https://..." oninput="window.updateGalleryItem(${idx}, 'imageUrl', this.value); window.renderGalleryPreview?.()" /></div>
        <div><label class="font-semibold text-slate-600 block mb-1">Caption (optional)</label><input type="text" class="w-full" maxlength="160" value="${escHtml(item.caption || '')}" oninput="window.updateGalleryItem(${idx}, 'caption', this.value)" /></div>
        <div class="sm:col-span-2"><label class="font-semibold text-slate-600 block mb-1">Alt text (optional)</label><input type="text" class="w-full" maxlength="160" value="${escHtml(item.alt || '')}" oninput="window.updateGalleryItem(${idx}, 'alt', this.value)" /></div>
      </div>`;
    wrap.appendChild(row);
  });
  window.renderGalleryPreview?.();
};

window.renderGalleryPreview = function () {
  const preview = document.getElementById('cfg-gallery-preview');
  if (!preview) return;
  const items = Array.isArray(window.__galleryItems) ? window.__galleryItems : [];
  if (!items.length) { preview.innerHTML = ''; return; }
  preview.innerHTML = '';
  items.slice(0, 8).forEach((item) => {
    const card = document.createElement('div');
    card.className = 'oxy-gallery-preview-card';
    const imgUrl = String(item.imageUrl || '').trim();
    const safe = /^(https?:\/\/|assets\/|uploads\/)/i.test(imgUrl) && !imgUrl.includes('..');
    const thumb = document.createElement('span');
    thumb.className = 'oxy-gallery-preview-thumb';
    if (safe) {
      const img = document.createElement('img');
      img.src = imgUrl; img.alt = item.alt || item.caption || 'Gallery preview';
      img.onerror = () => { img.remove(); thumb.innerHTML = '<span class="material-symbols-outlined">photo_camera</span>'; };
      thumb.appendChild(img);
    } else {
      thumb.innerHTML = '<span class="material-symbols-outlined">photo_camera</span>';
    }
    const cap = document.createElement('strong');
    cap.textContent = item.caption || 'Instagram post';
    card.append(thumb, cap);
    preview.appendChild(card);
  });
};

window.updateGalleryItem = function (idx, field, value) {
  if (!Array.isArray(window.__galleryItems) || !window.__galleryItems[idx]) return;
  window.__galleryItems[idx][field] = value;
};
window.addGalleryItem = function (item) {
  if (!Array.isArray(window.__galleryItems)) window.__galleryItems = [];
  if (window.__galleryItems.length >= 24) { showToast('Instagram gallery supports at most 24 posts.', 'error'); return; }
  window.__galleryItems.push(item && typeof item === 'object' ? item : { url: '', imageUrl: '', caption: '', alt: '' });
  window.renderGalleryItems?.();
};
window.removeGalleryItem = function (idx) {
  if (!Array.isArray(window.__galleryItems)) return;
  window.__galleryItems.splice(idx, 1);
  window.renderGalleryItems?.();
};
window.moveGalleryItem = function (idx, dir) {
  const arr = window.__galleryItems;
  if (!Array.isArray(arr) || !arr[idx]) return;
  const next = idx + dir;
  if (next < 0 || next >= arr.length) return;
  const tmp = arr[idx]; arr[idx] = arr[next]; arr[next] = tmp;
  window.renderGalleryItems?.();
};
document.addEventListener('DOMContentLoaded', () => {
  window.setBrandingTab?.('business');
  document.getElementById('admin-config-form')?.addEventListener('input', (e) => {
    if (e.target && ['cfg-banner-alt', 'cfg-banner-image-url', 'cfg-banner-heading', 'cfg-banner-body', 'cfg-banner-enabled'].includes(e.target.id)) {
      window.syncBannerPreview?.();
    }
  });
  // Required fields on a hidden tab would otherwise block the save silently.
  document.getElementById('admin-config-form')?.addEventListener('invalid', (e) => {
    const panel = e.target.closest?.('[data-cfg-panel]');
    if (!panel || !panel.classList.contains('hidden')) return;
    window.setBrandingTab(panel.dataset.cfgPanel);
    setTimeout(() => e.target.reportValidity?.(), 0);
  }, true);
});

/* ==========================================================================
   SHARED SAVE / UPDATE / SUBMIT / APPLY ACTION COMPONENT
   Standardises primary settings actions (visuals + duplicate-submit guard +
   loading/success/error states + permission gate) across the whole app while
   preserving user input on every outcome.
   ========================================================================== */
(function setupOxyStandardSaveActions() {
  const activeButtons = new Set();
  const STANDARD_TEXT_RE = /^(save|update|apply|submit)\b/i;

  function buttonLabelText(btn) {
    if (!btn) return '';
    const clone = btn.cloneNode(true);
    clone.querySelectorAll('.material-symbols-outlined, .oxy-save-spinner').forEach(n => n.remove());
    return (clone.textContent || '').replace(/\s+/g, ' ').trim();
  }

  function standardizeOne(btn) {
    if (!btn || btn.dataset.oxySaveSkip === '1') return;
    const text = buttonLabelText(btn);
    const isExplicit = btn.dataset.oxySave === '1';
    if (!isExplicit && !STANDARD_TEXT_RE.test(text)) return;
    if (btn.classList.contains('oxy-btn') && btn.classList.contains('oxy-btn-primary')) {
      btn.dataset.oxySave = '1';
      return;
    }
    const keep = Array.from(btn.classList).filter(c => {
      if (c === 'oxy-btn' || c === 'oxy-btn-primary') return false;
      return !/^(bg-|hover:bg-|text-(white|slate|red|indigo|emerald|amber|green)|px-|py-|p-|rounded|shadow|font-|border|tracking-)/.test(c);
    });
    btn.className = ['oxy-btn', 'oxy-btn-primary', ...keep].join(' ');
    btn.dataset.oxySave = '1';
  }

  window.oxyStandardizeSaveButtons = function (root) {
    const scope = root && root.querySelectorAll ? root : document;
    scope.querySelectorAll('#app-wrapper button[type="submit"], #app-wrapper button[data-oxy-save], #app-wrapper form button[type="submit"]').forEach(standardizeOne);
  };

  function restoreButton(btn) {
    if (!btn) return;
    if (btn._oxySaveTimer) { clearTimeout(btn._oxySaveTimer); btn._oxySaveTimer = null; }
    if (btn._oxyOrigHtml !== undefined) {
      btn.innerHTML = btn._oxyOrigHtml;
      delete btn._oxyOrigHtml;
    }
    btn.disabled = false;
    btn.classList.remove('is-saving');
    btn.removeAttribute('aria-busy');
    delete btn.dataset.oxySaving;
    activeButtons.delete(btn);
  }

  window.oxyStandardSaveDone = function (success = true) {
    Array.from(activeButtons).forEach(btn => {
      restoreButton(btn);
      const stateClass = success ? 'is-success' : 'is-error';
      btn.classList.add(stateClass);
      setTimeout(() => btn.classList.remove(stateClass), success ? 900 : 2500);
    });
    document.querySelectorAll('#app-wrapper form[data-oxy-saving="1"]').forEach(f => { delete f.dataset.oxySaving; });
  };

  window.oxyStandardSaveFail = function (btn, message) {
    if (!btn) return;
    if (message && typeof showToast === 'function') showToast(message, 'error');
    if (btn._oxySaveTimer) { clearTimeout(btn._oxySaveTimer); btn._oxySaveTimer = null; }
    if (btn._oxyOrigHtml !== undefined) {
      btn.innerHTML = btn._oxyOrigHtml;
      delete btn._oxyOrigHtml;
    }
    btn.disabled = false;
    btn.classList.remove('is-saving');
    btn.classList.add('is-error');
    btn.removeAttribute('aria-busy');
    delete btn.dataset.oxySaving;
    activeButtons.delete(btn);
    setTimeout(() => btn.classList.remove('is-error'), 2500);
  };

  function checkPermission(trigger, btn) {
    const perm = (btn && btn.dataset.requiredPerm) || (trigger && trigger.dataset && trigger.dataset.requiredPerm) || '';
    if (perm && perm.includes(':')) {
      const [mod, action] = perm.split(':');
      if (typeof canUserAccessModule === 'function' && !canUserAccessModule(mod, action || 'manage')) {
        showLightbox({ title: 'Permission Required', message: `You do not have permission to ${action || 'manage'} ${mod}.`, type: 'warning' });
        return false;
      }
    }
    const rootOnly = (btn && btn.dataset.requiredRoot === '1') || (trigger && trigger.dataset && trigger.dataset.requiredRoot === '1');
    if (rootOnly && !(typeof isSuperAdminRole === 'function' && isSuperAdminRole(appState.userRole))) {
      showLightbox({ title: 'Restricted', message: 'This configuration is restricted to the platform administrator.', type: 'warning' });
      return false;
    }
    return true;
  }

  function beginSave(trigger, btn, label) {
    if (!btn || btn.dataset.oxySaving === '1') return false;
    if (trigger && trigger.dataset && trigger.dataset.oxySaving === '1') return false;
    if (!checkPermission(trigger, btn)) return false;
    if (trigger && trigger.dataset) trigger.dataset.oxySaving = '1';
    btn.dataset.oxySaving = '1';
    btn._oxyOrigHtml = btn.innerHTML;
    btn.disabled = true;
    btn.classList.add('is-saving');
    btn.setAttribute('aria-busy', 'true');
    const shortLabel = label || (/update/i.test(buttonLabelText(btn)) ? 'Updating' : (/apply/i.test(buttonLabelText(btn)) ? 'Applying' : (/submit/i.test(buttonLabelText(btn)) ? 'Submitting' : 'Saving')));
    btn.innerHTML = `<span class="oxy-save-spinner" aria-hidden="true"></span><span>${escHtml(shortLabel)}…</span>`;
    activeButtons.add(btn);
    btn._oxySaveTimer = setTimeout(() => restoreButton(btn), 20000);
    return true;
  }

  // Capture phase: runs before any app submit handler so duplicate clicks/submits
  // are rejected before they can mutate data. Inputs are never reset here.
  document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!form || !form.closest || !form.closest('#app-wrapper')) return;
    if (form.dataset.oxySaveSkip === '1') return;
    if (form.closest('#admin-sec-danger')) return;
    const btn = e.submitter || form.querySelector('button[type="submit"].oxy-btn-primary, button[type="submit"][data-oxy-save], button[type="submit"]');
    if (btn && !btn.dataset.oxySave) standardizeOne(btn);
    if (!btn || !btn.dataset.oxySave) return;
    if (form.dataset.oxySaving === '1') {
      e.preventDefault();
      e.stopImmediatePropagation();
      return;
    }
    if (!checkPermission(form, btn)) {
      e.preventDefault();
      e.stopImmediatePropagation();
      return;
    }
    if (!beginSave(form, btn)) {
      e.preventDefault();
      e.stopImmediatePropagation();
    }
  }, true);

  // Button-style save actions (onclick handlers) carry data-oxy-save="1"; standardise
  // on demand so dynamically rendered sections and RBAC-revealed buttons are covered.
  document.addEventListener('click', (e) => {
    const btn = e.target && e.target.closest ? e.target.closest('#app-wrapper button') : null;
    if (!btn || btn.type === 'submit' || btn.closest('form')) return;
    if (!btn.dataset.oxySave) standardizeOne(btn);
    if (btn.dataset.oxySave !== '1') return;
    if (btn.dataset.oxySaving === '1') {
      e.preventDefault();
      e.stopImmediatePropagation();
      return;
    }
    if (!beginSave(btn, btn)) {
      e.preventDefault();
      e.stopImmediatePropagation();
    }
  }, true);

  // Recover from unexpected handler failures so buttons never stay stuck.
  window.addEventListener('unhandledrejection', () => { try { window.oxyStandardSaveDone?.(false); } catch (e) {} });
  window.addEventListener('error', () => { try { window.oxyStandardSaveDone?.(false); } catch (e) {} });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => {
      window.oxyStandardizeSaveButtons();
      setTimeout(() => window.oxyStandardizeSaveButtons(), 400);
    });
  } else {
    window.oxyStandardizeSaveButtons();
    setTimeout(() => window.oxyStandardizeSaveButtons(), 400);
  }

  // Keep newly rendered cards, modals and role-revealed sections on the same component.
  let standardizeTimer = null;
  const scheduleStandardize = () => {
    if (standardizeTimer) return;
    standardizeTimer = setTimeout(() => {
      standardizeTimer = null;
      window.oxyStandardizeSaveButtons();
    }, 60);
  };
  const attachObserver = () => {
    const wrapper = document.getElementById('app-wrapper');
    if (!wrapper || typeof MutationObserver === 'undefined') return;
    new MutationObserver((mutations) => {
      for (const m of mutations) {
        if (m.addedNodes && m.addedNodes.length) { scheduleStandardize(); return; }
      }
    }).observe(wrapper, { childList: true, subtree: true });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', attachObserver);
  else attachObserver();
})();


/* ==========================================================================
   ROOT DEMO DATA MANAGEMENT UI
   ========================================================================== */
function demoFmtDate(v) {
  if (!v) return '—';
  const d = new Date(v);
  return isNaN(d.getTime()) ? String(v) : d.toLocaleString();
}

function renderDemoDataStatus(data) {
  const d = data || {};
  const setText = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
  setText('demo-status-active', d.active ? 'Demo dataset active' : 'No active demo dataset');
  setText('demo-status-batch', d.activeBatchId ? 'Batch: ' + d.activeBatchId : 'Import demo data to create a marked batch.');
  setText('demo-status-total', String(Number(d.total || 0)));
  setText('demo-status-auto', d.autoRestoreEnabled ? 'Enabled' : 'Disabled');
  setText('demo-status-next', d.nextRestoreAt ? 'Next run: ' + demoFmtDate(d.nextRestoreAt) : (d.autoRestoreEnabled ? 'Scheduled on next hourly cron' : 'Hourly restoration is off'));
  setText('demo-status-restored', demoFmtDate(d.lastRestoredAt || d.lastImportedAt));
  setText('demo-status-run', (d.lastRunStatus ? 'Last run: ' + d.lastRunStatus : 'No runs yet') + (d.lastRunAt ? ' · ' + demoFmtDate(d.lastRunAt) : ''));
  setText('demo-data-run-message', d.lastRunMessage || '');
  const toggle = document.getElementById('demo-auto-restore-toggle');
  if (toggle) toggle.checked = !!d.autoRestoreEnabled;
  const countsEl = document.getElementById('demo-data-counts');
  if (countsEl) {
    const cats = Array.isArray(d.categories) ? d.categories : [];
    countsEl.innerHTML = cats.map(c => `
      <div class="oxy-card">
        <span class="oxy-card-sub flex items-center gap-1.5"><span class="material-symbols-outlined text-[16px] text-slate-400">${escHtml(c.icon || 'category')}</span>${escHtml(c.label || c.table)}</span>
        <strong class="oxy-card-title">${Number(c.count || 0)}</strong>
        <span class="oxy-card-sub">${escHtml(c.group || '')}</span>
      </div>`).join('');
  }
  const runsEl = document.getElementById('demo-data-runs-body');
  if (runsEl) {
    const runs = Array.isArray(d.recentRuns) ? d.recentRuns : [];
    if (!runs.length) {
      runsEl.innerHTML = '<tr><td colspan="6" class="py-4 px-3 text-center text-slate-400">No demo data runs recorded yet.</td></tr>';
    } else {
      runsEl.innerHTML = runs.map(r => {
        const ok = String(r.status || '').toLowerCase() === 'success';
        const skip = String(r.status || '').toLowerCase() === 'skipped';
        const badge = ok ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : (skip ? 'bg-slate-100 text-slate-600 border-slate-200' : 'bg-red-50 text-red-700 border-red-200');
        return `<tr>
          <td class="py-2.5 px-3 whitespace-nowrap">${escHtml(demoFmtDate(r.completedAt))}</td>
          <td class="py-2.5 px-3">${escHtml(String(r.runType || '').replace(/_/g, ' '))}</td>
          <td class="py-2.5 px-3">${escHtml(r.triggerSource || '—')}</td>
          <td class="py-2.5 px-3"><span class="px-2 py-0.5 rounded-full text-[10px] font-bold border ${badge}">${escHtml(String(r.status || '').toUpperCase())}</span></td>
          <td class="py-2.5 px-3 max-w-[260px] truncate" title="${escHtml(r.message || '')}">${escHtml(r.message || '—')}</td>
          <td class="py-2.5 px-3">${escHtml(r.actor || 'system')}</td>
        </tr>`;
      }).join('');
    }
  }
}

async function loadDemoDataStatus() {
  if (!isSuperAdminRole(appState.userRole)) return;
  try {
    const res = await apiFetch('/api/admin/demo-data');
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) {
      showToast(data.error || 'Unable to load demo data status.');
      return;
    }
    renderDemoDataStatus(data);
  } catch (e) {
    showToast('Unable to load demo data status.');
  }
}
window.loadDemoDataStatus = loadDemoDataStatus;

async function demoDataPostAction(url, body, successFallback) {
  try {
    const res = await apiFetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body || {})
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) {
      showLightbox({ title: 'Demo Data Action Failed', message: data.error || 'The demo data operation could not be completed.', type: 'error' });
      return;
    }
    if (data.status) renderDemoDataStatus(data.status);
    showToast(data.message || successFallback);
  } catch (e) {
    showLightbox({ title: 'Demo Data Action Failed', message: 'Network error while contacting the server.', type: 'error' });
  }
}

window.demoDataImport = async function () {
  await demoDataPostAction('/api/admin/demo-data/import', {}, 'Demo data imported.');
};

window.demoDataRestore = async function () {
  await demoDataPostAction('/api/admin/demo-data/restore', {}, 'Default demo data restored.');
};

window.demoDataRunNow = async function () {
  await demoDataPostAction('/api/admin/demo-data/run', {}, 'Demo restoration completed.');
};

window.demoDataDelete = async function () {
  const ok = await showLightbox({
    title: 'Delete Demo Data',
    message: 'Delete all marked demo records for this organisation? Genuine records, settings, users and configuration are never touched.',
    type: 'confirm',
    confirmText: 'Delete Demo Data',
    danger: true
  });
  if (!ok) return;
  await demoDataPostAction('/api/admin/demo-data/delete', {}, 'Demo data deleted.');
};

window.demoDataSaveSettings = async function () {
  const enabled = !!document.getElementById('demo-auto-restore-toggle')?.checked;
  await demoDataPostAction('/api/admin/demo-data/settings', { autoRestoreEnabled: enabled }, 'Demo settings saved.');
};
