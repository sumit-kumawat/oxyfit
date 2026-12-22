/**
 * OxyFit Manager - Education & Institution SaaS Management Controller
 * Complete Multi-Tenant, Multi-Branch, RBAC, Financial Ledger, Comms & Audit Engine
 */

let appState = {
  activeTab: 'dashboard',
  activeAdminSec: 'branding',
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
  config: {
    appTitle: 'OxyFit Manager',
    appSubtitle: 'Where Champions Are Made',
    appVersion: 'v1.4.6',
    logoUrl: 'assets/oxyfit-icon.png',
    faviconUrl: 'assets/oxyfit-icon.png',
    regFee: 1000,
    monthlyFee: 2500,
    quarterlyFee: 7000,
    halfYearlyFee: 13000,
    uniformFee: 2500,
    receiptHeader: 'OXYFIT',
    receiptFooter: 'Thank you for training with OxyFit! For queries contact +917040925257.',
    whatsappSignature: 'OxyFit',
    primaryColor: '#d90429',
    contactPhone: '+917040925257',
    contactEmail: 'info@oxyfit.app',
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
  isAuthenticated: false
};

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

function getApiUrl(endpoint) {
  if (!endpoint) return '';
  if (typeof window !== 'undefined' && window.location && window.location.protocol === 'file:') {
    return 'http://127.0.0.1:8000' + endpoint;
  }
  return endpoint;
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

async function apiFetch(url, options = {}) {
  const opts = { ...options };
  opts.headers = getAuthHeaders(options.headers || {});
  const res = await fetch(getApiUrl(url), opts);
  if (res.status === 401 && appState.isAuthenticated && !url.includes('/login')) {
    triggerLogout(false);
  }
  return res;
}

async function fetchWithRetry(url, options = {}, retries = 2, delay = 400) {
  const timeoutMs = options.timeout || 15000;
  const controller = new AbortController();
  const timeoutId = setTimeout(() => controller.abort(), timeoutMs);
  const fetchOpts = { ...options, headers: getAuthHeaders(options.headers || {}), signal: controller.signal };
  delete fetchOpts.timeout;

  try {
    const response = await fetch(getApiUrl(url), fetchOpts);
    clearTimeout(timeoutId);
    const data = await response.json().catch(() => null);
    if (!response.ok) {
      throw new Error((data && data.error) || `HTTP ${response.status}`);
    }
    return { data, error: null };
  } catch (err) {
    clearTimeout(timeoutId);
    if (retries > 0 && err.name !== 'AbortError') {
      await new Promise(res => setTimeout(res, delay));
      return fetchWithRetry(url, options, retries - 1, delay * 2);
    }
    return { data: null, error: err.message || 'Request failed' };
  }
}

function setLoadingState(isLoading) {
  const pill = document.getElementById('global-loading-pill');
  if (pill) pill.classList.toggle('hidden', !isLoading);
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
// INITIALIZATION
// ==========================================
async function initApp() {
  const initializers = [
    setupBrowserHistoryNavigation,
    setupSyncChannel,
    setupNavigation,
    setupAuthHandlers,
    setupGoogleAuthHandlers,
    setupAdminProfileDropdown,
    setupResetPasswordModal,
    setupUserProfileModal,
    setupManagerSecurityModal,
    setupStudentDetailsModal,
    setupActivityLogsModal,
    setupLightboxSystem,
    setupGlobalPopupDismissal,
    setupGlobalSearchDropdown,
    setupLogoRefreshHandler,
    setupKioskScanner,
    setupPhotoUploader,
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
    setupSupportAndMemberPortalHandlers
  ];

  initializers.forEach(fn => {
    try {
      if (typeof fn === 'function') fn();
    } catch (err) {
      console.warn(`[Init Warning] ${fn.name || 'init'}:`, err);
    }
  });

  syncLoginBeltExamLinkVisibility();

  try {
    await checkAuth();
    if (appState.isAuthenticated) {
      await loadDatabase();
      await renderAllViews();
      if (canUserAccessModule('applications') && !isSuperAdminRole(appState.userRole)) {
        loadPendingAdmissions().catch(() => {});
      }
    }
  } catch (err) {
    console.error('[Init Auth Error]', err);
  }
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initApp);
} else {
  initApp();
}

// ==========================================
// ROLE & GRANULAR RBAC HELPERS
// ==========================================
function isSuperAdminRole(role) {
  const r = String(role || '').toLowerCase();
  if (r === 'root' || r === 'super_admin') return true;
  if (!role && appState.currentUser) {
    return Boolean(appState.currentUser.isRootUser) || String(appState.currentUser.username || '').toLowerCase() === 'root';
  }
  return false;
}

function isTenantAdminRole(role) {
  const r = String(role || '').toLowerCase();
  return r === 'admin' || r === 'tenant_admin';
}

async function syncLoginBeltExamLinkVisibility() {
  try {
    const res = await fetch(getApiUrl('/api/public/form-config'));
    if (!res.ok) return;
    const data = await res.json();
    const enabled = Boolean(data.beltExamEnabled);
    document.getElementById('login-belt-exam-link')?.classList.toggle('hidden', !enabled);
    document.getElementById('login-belt-exam-sep')?.classList.toggle('hidden', !enabled);
  } catch (e) {}
}

function canUserAccessModule(module, action = 'view') {
  const role = String(appState.userRole || 'viewer').toLowerCase();
  if (isSuperAdminRole(role)) return true;
  const user = appState.currentUser || {};
  const up = user.userPermissions || {};
  if (up && typeof up === 'object' && Array.isArray(up[module])) {
    return up[module].includes('*') || up[module].includes(action);
  }
  const gp = user.granularPermissions || {};
  if (gp['*'] && gp['*'].includes('*')) return true;
  if (Array.isArray(gp[module])) {
    return gp[module].includes('*') || gp[module].includes(action);
  }
  const perms = user.permissions || [];
  if (Array.isArray(perms) && (perms.includes('*') || (perms.includes(module) && action === 'view'))) {
    return true;
  }
  return false;
}

function isTabAllowedForRole(tabId, role, adminSec = null) {
  const r = String(role || 'viewer').toLowerCase();
  if (isSuperAdminRole(r)) {
    if (tabId === 'admin-dashboard') return true;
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
    if (tabId === 'admin-dashboard') return true;
    if (tabId === 'admin-settings') {
      const rootOnlySecs = ['institutions', 'branches', 'branding', 'versions', 'payments', 'students', 'fees', 'health', 'danger'];
      return !adminSec || !rootOnlySecs.includes(adminSec);
    }
    return false;
  }
  if (['admin-dashboard', 'admin-settings'].includes(tabId)) {
    if (tabId === 'admin-settings' && adminSec === 'rbac' && canUserAccessModule('rbac', 'manage')) {
      return true;
    }
    return false;
  }
  if (r === 'manager' || r === 'branch_manager') return tabId !== 'member-portal';
  if (r === 'receptionist' || r === 'staff' || r === 'viewer') {
    if (tabId === 'financials' || tabId === 'expenses') return canUserAccessModule('financials', 'view') || canUserAccessModule('expenses', 'view');
    if (tabId === 'manager-users') return canUserAccessModule('users', 'view');
    if (tabId === 'branches') return canUserAccessModule('branches', 'view');
    return ['dashboard', 'directory', 'attendance', 'staff-attendance', 'kiosk', 'idcards', 'belt-exam', 'schedule', 'support'].includes(tabId);
  }
  return false;
}

// ==========================================
// CONTEXT SWITCHER (INSTITUTION & BRANCH)
// ==========================================
function populateContextSwitchers() {
  const branchSel = document.getElementById('header-branch-switcher');
  const isRoot = isSuperAdminRole(appState.userRole);
  const isMember = isMemberPortalRole(appState.userRole);

  if (branchSel) {
    branchSel.classList.toggle('hidden', isRoot || isMember);
    if (!isRoot && !isMember) {
      const canSeeAll = isTenantAdminRole(appState.userRole) || appState.userRole === 'manager';
      const userBranches = appState.currentUser?.branchIds || [appState.currentUser?.branchId || 'HQ'];
      const visibleBranches = canSeeAll
        ? appState.branches
        : appState.branches.filter(b => userBranches.includes(b.id) || userBranches.includes(b.code));

      let html = canSeeAll ? `<option value="all" ${appState.activeBranchId === 'all' ? 'selected' : ''}>All Permitted Branches</option>` : '';
      html += visibleBranches.map(b => {
        const code = b.code || b.id;
        return `<option value="${escHtml(code)}" ${appState.activeBranchId === code ? 'selected' : ''}>${escHtml(b.name)} (${escHtml(code)})</option>`;
      }).join('');
      branchSel.innerHTML = html || '<option value="HQ">Main HQ Dojo (HQ)</option>';
    }
  }

  // Also populate module branch filter dropdowns dynamically
  const branchOptsHtml = `<option value="all">All Branches</option>` + (appState.branches || []).map(b => {
    const code = b.code || b.id;
    return `<option value="${escHtml(code)}">${escHtml(b.name)} (${escHtml(code)})</option>`;
  }).join('');
  const branchRequiredHtml = `<option value="">-- Choose Dojo Branch --</option>` + (appState.branches || []).map(b => {
    const code = b.code || b.id;
    return `<option value="${escHtml(code)}">${escHtml(b.name)} (${escHtml(code)})</option>`;
  }).join('');

  ['dir-branch-filter', 'attendance-branch-filter', 'idcards-branch-filter', 'expense-branch-filter', 'staff-branch-filter', 'schedule-branch-filter', 'wa-bulk-branch'].forEach(id => {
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
      } else {
        el.innerHTML = id === 'new-student-branch' ? branchRequiredHtml : (appState.branches || []).map(b => `<option value="${escHtml(b.code || b.id)}">${escHtml(b.name)} (${escHtml(b.code || b.id)})</option>`).join('');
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

function pushModalStack(modalEl) {
  if (!modalEl) return;
  if (typeof modalEl === 'string') modalEl = document.getElementById(modalEl);
  if (!modalEl) return;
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
  if (topModal) {
    topModal.classList.add('hidden');
    document.body.style.overflow = '';
    if (lightboxResolve) {
      lightboxResolve(null);
      lightboxResolve = null;
    }
  }
}

function setupGlobalPopupDismissal() {
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') closeTopmostModal();
  });
  document.addEventListener('click', (e) => {
    const backdrop = e.target.closest('.modal-backdrop-container');
    if (backdrop && e.target === backdrop && backdrop.getAttribute('data-dismissible') === 'true') {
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
  if (!isSuperAdminRole(appState.userRole) && appState.userRole !== 'manager' && appState.userRole !== 'branch_manager') {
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
  const hash = (window.location.hash || '').replace(/^#/, '');
  if (hash && hash !== 'login') {
    const parts = hash.split('/');
    appState.activeTab = parts[0] || 'dashboard';
    if (parts[0] === 'admin-settings' && parts[1]) appState.activeAdminSec = parts[1];
    if (parts[0] === 'member-portal' && parts[1]) appState.activeMemberSec = parts[1];
  }
  window.addEventListener('popstate', (event) => {
    const visibleModal = getVisibleModal();
    if (visibleModal) closeSpecificModal(visibleModal);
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
      switchTab(parts[0] || 'dashboard', false);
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
      (isSuper || !['root', 'super_admin'].includes(String(u.role || '').toLowerCase())) &&
      ((u.name || '').toLowerCase().includes(q) || (u.username || '').toLowerCase().includes(q) || (u.email || '').toLowerCase().includes(q))
    ).slice(0, 5);
    const bMatches = isSuper ? (appState.branches || []).filter(b =>
      (b.name || '').toLowerCase().includes(q) || (b.code || b.id || '').toLowerCase().includes(q)
    ).slice(0, 3) : [];
    const sMatches = isSuper ? (appState.students || []).filter(s =>
      (s.name || '').toLowerCase().includes(q) || (s.studentId || '').toLowerCase().includes(q) || (s.phone || '').toLowerCase().includes(q)
    ).slice(0, 4) : [];

    if (uMatches.length === 0 && bMatches.length === 0 && sMatches.length === 0) {
      dropdownEl.innerHTML = `<div class="p-4 text-center text-slate-400">No administration records found for "${escHtml(query)}"</div>`;
      dropdownEl.classList.remove('hidden');
      return;
    }

    let html = '';
    if (uMatches.length > 0) {
      html += `<div class="px-3 pb-2"><div class="text-[10px] font-bold text-sky-600 uppercase mb-1">Portal Users</div>`;
      html += uMatches.map(u => `
        <div onclick="clearGlobalSearch(); switchAdminSection('users');" class="p-2 hover:bg-slate-50 rounded-xl cursor-pointer flex items-center justify-between gap-2">
          <div><div class="font-bold text-slate-900">${escHtml(u.name || u.username)}</div><div class="text-[10px] text-slate-500 font-mono">@${escHtml(u.username)} • ${escHtml(u.branchId || 'HQ')}</div></div>
          <span class="role-badge role-${escHtml(u.role)}">${escHtml(String(u.role || '').toUpperCase())}</span>
        </div>
      `).join('') + `</div>`;
    }
    if (bMatches.length > 0) {
      html += `<div class="px-3 pt-1 pb-2 border-t border-slate-100"><div class="text-[10px] font-bold text-indigo-600 uppercase mb-1">Branches & Tenants</div>`;
      html += bMatches.map(b => `
        <div onclick="clearGlobalSearch(); switchAdminSection('institutions');" class="p-2 hover:bg-slate-50 rounded-xl cursor-pointer flex justify-between">
          <strong class="text-slate-900">${escHtml(b.name)}</strong>
          <span class="font-mono text-indigo-600 font-bold">${escHtml(b.code || b.id)}</span>
        </div>
      `).join('') + `</div>`;
    }
    if (sMatches.length > 0) {
      html += `<div class="px-3 pt-1 border-t border-slate-100"><div class="text-[10px] font-bold text-red-600 uppercase mb-1">Student Roster</div>`;
      html += sMatches.map(s => `
        <div onclick="clearGlobalSearch(); switchAdminSection('students');" class="p-2 hover:bg-slate-50 rounded-xl cursor-pointer flex items-center gap-2.5">
          <img class="w-7 h-7 rounded-full object-cover" src="${escHtml(s.avatar || DEFAULT_AVATAR)}" alt=""/>
          <div class="flex-1 overflow-hidden">
            <div class="font-bold text-slate-900 truncate">${escHtml(s.name)}</div>
            <div class="text-[10px] text-slate-500 font-mono">${escHtml(s.studentId)} • ${escHtml(s.branchId || 'HQ')}</div>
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

  if (sMatches.length === 0 && fMatches.length === 0) {
    dropdownEl.innerHTML = `<div class="p-4 text-center text-slate-400">No results found for "${escHtml(query)}"</div>`;
    dropdownEl.classList.remove('hidden');
    return;
  }

  let html = '';
  if (sMatches.length > 0) {
    html += `<div class="px-3 pb-2"><div class="text-[10px] font-bold text-red-600 uppercase mb-1">Students</div>`;
    html += sMatches.map(s => `
      <div onclick="selectSearchStudent('${escHtml(s.id)}')" class="p-2 hover:bg-slate-50 rounded-xl cursor-pointer flex items-center gap-2.5">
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
      <div onclick="selectSearchInvoice('${escHtml(f.id)}')" class="p-2 hover:bg-slate-50 rounded-xl cursor-pointer flex justify-between">
        <div><strong class="font-mono text-red-600">${escHtml(f.invoiceId || f.id)}</strong> • ${escHtml(f.studentName)}</div>
        <strong class="text-emerald-700">₹${Number(f.finalPaid || f.amount || 0).toLocaleString('en-IN')}</strong>
      </div>
    `).join('') + `</div>`;
  }
  dropdownEl.innerHTML = html;
  dropdownEl.classList.remove('hidden');
}

window.selectSearchStudent = function (id) {
  clearGlobalSearch();
  if (isSuperAdminRole(appState.userRole)) { switchAdminSection('students'); return; }
  if (isTenantAdminRole(appState.userRole)) { switchAdminSection('users'); return; }
  openStudentDetailsModal(id);
};
window.selectSearchInvoice = function (id) {
  clearGlobalSearch();
  if (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) return;
  switchTab('financials');
  openReceiptModal(id);
};

function setupLogoRefreshHandler() {
  document.getElementById('sidebar-logo-container')?.addEventListener('click', async () => {
    await loadDatabase();
    await renderAllViews();
    showToast('Portal data synchronized.');
  });
}

// ==========================================
// AUTHENTICATION & SESSION MANAGEMENT
// ==========================================
function clearSessionStore() {
  const token = localStorage.getItem('oxyfit_token') || sessionStorage.getItem('oxyfit_token');
  if (token) {
    fetch(getApiUrl('/api/logout'), { method: 'POST', headers: withCsrfHeaders({ 'Authorization': `Bearer ${token}` }) }).catch(() => {});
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
}

async function checkAuth() {
  const token = localStorage.getItem('oxyfit_token') || sessionStorage.getItem('oxyfit_token');
  if (token) {
    try {
      const res = await fetch(getApiUrl('/api/verify-session'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
        body: JSON.stringify({ token })
      });
      if (res.ok) {
        const data = await res.json();
        if (data && data.valid && data.user) {
          applyAuthenticatedSession(data.user, token, false);
          return true;
        }
      }
    } catch (e) {}
  }
  clearSessionStore();
  showLoginScreen();
  return false;
}

function isMemberPortalRole(role) {
  return ['member', 'student', 'candidate'].includes(String(role || '').toLowerCase());
}

function applyAuthenticatedSession(user, token, pushHistory) {
  appState.currentUser = user;
  appState.userRole = String(user.role || 'viewer').toLowerCase();
  appState.activeInstitutionId = user.institutionId || 'inst_default';
  if (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) {
    appState.activeBranchId = 'all';
  } else {
    appState.activeBranchId = user.activeBranchId || user.branchId || 'all';
  }
  appState.isAuthenticated = true;

  localStorage.setItem('oxyfit_token', token);
  localStorage.setItem('oxyfit_user', JSON.stringify(user));
  sessionStorage.setItem('oxyfit_token', token);
  sessionStorage.setItem('oxyfit_user', JSON.stringify(user));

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

  if (isMemberPortalRole(appState.userRole)) {
    const mSec = (hashTab === 'member-portal' && hashSec) ? hashSec : 'profile';
    switchMemberSection(mSec, pushHistory);
  } else if (!hashTab || hashTab === 'login') {
    if (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) switchTab('admin-dashboard', pushHistory);
    else switchTab('dashboard', pushHistory);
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
  syncLoginBeltExamLinkVisibility();
}

let _loginInFlight = false;

async function performLogin(username, password) {
  if (_loginInFlight) return false;
  const userVal = String(username || '').trim();
  const passVal = String(password ?? '');
  const loginErr = document.getElementById('login-error');
  const btn = document.getElementById('btn-login-submit');
  loginErr?.classList.add('hidden');

  if (!userVal || !passVal) {
    if (loginErr) { loginErr.textContent = 'Please enter username and password.'; loginErr.classList.remove('hidden'); }
    return false;
  }

  _loginInFlight = true;
  if (btn) btn.disabled = true;
  try {
    const res = await fetch(getApiUrl('/api/login'), {
      method: 'POST',
      headers: withCsrfHeaders({ 'Content-Type': 'application/json' }),
      credentials: 'same-origin',
      body: JSON.stringify({ username: userVal, password: passVal })
    });
    const data = await res.json().catch(() => null);
    if (res.ok && data && data.success && data.token && data.user) {
      applyAuthenticatedSession(data.user, data.token, true);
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
  return performLogin(document.getElementById('login-username')?.value || '', document.getElementById('login-password')?.value || '');
};
window.doLogin = performLogin;

function setupAuthHandlers() {
  document.getElementById('login-form')?.addEventListener('submit', window.handleLoginSubmit);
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

  // Handle the return from the Google OAuth callback: /?google_code=... or ?google_error=...
  try {
    const params = new URLSearchParams(window.location.search || '');
    const googleErr = params.get('google_error');
    const googleCode = params.get('google_code');

    if (googleErr) {
      showLoginError(decodeURIComponent(googleErr));
      showLoginScreen();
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
        const cleanUrl = window.location.pathname + (clean.toString() ? '?' + clean : '');
        window.history.replaceState(null, '', cleanUrl);
      } else {
      const clean = new URLSearchParams(window.location.search);
      const code = clean.get('google_code') || googleCode;
      clean.delete('google_code');
      clean.delete('google_error');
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
}

window.triggerLogout = async function (isInactivity = false) {
  if (!isInactivity) {
    document.getElementById('admin-profile-dropdown')?.classList.add('hidden');
    const ok = await showCustomConfirm({ title: 'Sign Out', message: 'Are you sure you want to sign out of your account?', confirmText: 'Sign Out', type: 'warning' });
    if (!ok) return;
  }
  if (inactivityTimer) clearTimeout(inactivityTimer);
  clearSessionStore();
  if (window.history && window.history.pushState) window.history.pushState(null, '', '#login');
  document.getElementById('inactivity-logout-alert')?.classList.toggle('hidden', !isInactivity);
  document.getElementById('admin-profile-dropdown')?.classList.add('hidden');
  document.querySelectorAll('.modal-backdrop-container').forEach(m => m.classList.add('hidden'));
  showLoginScreen();
  showToast(isInactivity ? 'Your session expired due to inactivity. Please sign in again.' : 'Signed out.');
};

function updateHeaderUserInfo() {
  const user = appState.currentUser;
  if (!user) return;
  const rawRole = String(user.role || 'viewer').toLowerCase();
  const badgeClassRole = isSuperAdminRole(rawRole) ? 'root' : (isMemberPortalRole(rawRole) ? 'member' : rawRole);
  const hName = document.getElementById('header-user-display');
  if (hName) hName.textContent = user.username || user.name;
  const rBadge = document.getElementById('header-role-badge');
  if (rBadge) { rBadge.textContent = rawRole.toUpperCase(); rBadge.className = `role-badge role-${badgeClassRole}`; }
  const dName = document.getElementById('dropdown-user-name');
  if (dName) dName.textContent = user.name || user.username;
  const dEmail = document.getElementById('dropdown-user-email');
  if (dEmail) dEmail.textContent = user.email || '';
  const dBadge = document.getElementById('dropdown-user-role-badge');
  if (dBadge) { dBadge.textContent = rawRole.toUpperCase(); dBadge.className = `role-badge role-${badgeClassRole}`; }
}

function applyRolePermissions() {
  const role = appState.userRole;
  const isRoot = isSuperAdminRole(role);
  const isTenantAdm = isTenantAdminRole(role);
  const isMember = isMemberPortalRole(role);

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
    document.querySelectorAll('.root-only-nav').forEach(el => el.classList.toggle('hidden', !isRoot));
    mobOpsNav?.classList.add('hidden');
    if (mobOpsNav) mobOpsNav.style.display = 'none';
    mobAdminNav?.classList.remove('hidden');
    if (mobAdminNav) mobAdminNav.style.display = '';
    document.getElementById('bottom-manager-users-box')?.classList.add('hidden');
    document.getElementById('header-admissions-btn')?.classList.add('hidden');
    document.getElementById('mobile-admissions-btn')?.classList.add('hidden');
    document.getElementById('usr-institution-wrapper')?.classList.toggle('hidden', !isRoot);
  } else {
    // Operational roles see Operations Console; System Administration hidden (except RBAC if manager explicitly granted)
    opsNav?.classList.remove('hidden');
    if (opsNav) opsNav.style.display = 'block';
    const mgrRbac = canUserAccessModule('rbac', 'manage');
    adminSec?.classList.toggle('hidden', !mgrRbac);
    if (adminSec) {
      adminSec.style.display = mgrRbac ? 'block' : 'none';
      if (mgrRbac) {
        adminSec.querySelectorAll('[data-tab]').forEach(el => {
          const sec = el.getAttribute('data-admin-sec');
          el.classList.toggle('hidden', sec !== 'rbac');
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

  // Toggle operational sidebar links based on permissions
  const hideOpsControls = isRoot || isTenantAdm;
  document.getElementById('nav-financials-link')?.classList.toggle('hidden', hideOpsControls || (!canUserAccessModule('financials', 'view') && !canUserAccessModule('expenses', 'view')));
  document.getElementById('nav-branches-link')?.classList.toggle('hidden', hideOpsControls || !canUserAccessModule('branches', 'view'));
  document.getElementById('nav-idcards-link')?.classList.toggle('hidden', hideOpsControls || !canUserAccessModule('idcards', 'view'));
  document.getElementById('nav-staff-attendance-link')?.classList.toggle('hidden', hideOpsControls || !canUserAccessModule('attendance', 'view'));
  document.getElementById('nav-ops-support-link')?.classList.toggle('hidden', hideOpsControls || !canUserAccessModule('support', 'view'));
  document.getElementById('nav-classes-link')?.classList.toggle('hidden', hideOpsControls || !canUserAccessModule('schedules', 'view'));

  const canWriteStudents = !hideOpsControls && canUserAccessModule('students', 'create');
  const canWriteFinance = !hideOpsControls && canUserAccessModule('financials', 'create');
  document.querySelectorAll('.open-add-student-modal').forEach(b => b.classList.toggle('hidden', !canWriteStudents));
  document.querySelectorAll('.open-record-payment-modal').forEach(b => b.classList.toggle('hidden', !canWriteFinance));
  document.querySelectorAll('.action-btn-write').forEach(el => {
    if (role === 'viewer') el.classList.add('hidden');
  });
}

function setupAdminProfileDropdown() {
  const btn = document.getElementById('admin-profile-btn');
  const drop = document.getElementById('admin-profile-dropdown');
  btn?.addEventListener('click', (e) => { e.stopPropagation(); drop?.classList.toggle('hidden'); });
  document.getElementById('mobile-profile-btn')?.addEventListener('click', openUserProfileModal);
  document.addEventListener('click', (e) => {
    if (drop && !drop.contains(e.target) && btn && !btn.contains(e.target)) drop.classList.add('hidden');
  });
  document.getElementById('menu-view-profile')?.addEventListener('click', (e) => { e.preventDefault(); drop?.classList.add('hidden'); openUserProfileModal(); });
  document.getElementById('menu-reset-password')?.addEventListener('click', (e) => { e.preventDefault(); drop?.classList.add('hidden'); openResetPasswordModal(); });
}

function setupResetPasswordModal() {
  const modal = document.getElementById('reset-password-modal');
  document.getElementById('close-reset-pass-modal')?.addEventListener('click', () => modal?.classList.add('hidden'));
  document.getElementById('btn-cancel-reset-pass')?.addEventListener('click', () => modal?.classList.add('hidden'));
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
      modal?.classList.add('hidden');
      e.target.reset();
      showLightbox({ title: 'Password Updated', message: 'Your password has been updated securely.', type: 'success' });
    } else {
      showLightbox({ title: 'Error', message: data.error || 'Failed to update password.', type: 'error' });
    }
  });
}

function openResetPasswordModal() {
  document.getElementById('reset-password-form')?.reset();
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
  const badgeCls = isSuperAdminRole(user.role) ? 'root' : (isMemberPortalRole(user.role) ? 'member' : user.role);
  if (rb) { rb.textContent = String(user.role || '').toUpperCase(); rb.className = `role-badge role-${badgeCls}`; }
  document.getElementById('prof-input-name').value = user.name || '';
  document.getElementById('prof-input-email').value = user.email || '';
  document.getElementById('prof-input-username').value = user.username;
  pushModalStack('user-profile-modal');
}

function setupManagerSecurityModal() {
  document.getElementById('close-mgr-verify-modal')?.addEventListener('click', () => closeSpecificModal('manager-verify-modal'));
  document.getElementById('btn-cancel-mgr-verify')?.addEventListener('click', () => closeSpecificModal('manager-verify-modal'));
  document.getElementById('mgr-verify-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const pass = document.getElementById('mgr-verify-password').value;
    const res = await fetch(getApiUrl('/api/login'), {
      method: 'POST',
      headers: withCsrfHeaders({ 'Content-Type': 'application/json' }),
      credentials: 'same-origin',
      body: JSON.stringify({ username: appState.currentUser.username, password: pass })
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.success) {
      sessionStorage.setItem('oxyfit_manager_verified', 'true');
      closeSpecificModal('manager-verify-modal');
      switchTab('manager-users');
    } else {
      document.getElementById('mgr-verify-error')?.classList.remove('hidden');
    }
  });
}

function handleManagerUserManagementClick() {
  if (isSuperAdminRole(appState.userRole)) { switchAdminSection('users'); return; }
  if (sessionStorage.getItem('oxyfit_manager_verified') === 'true') { switchTab('manager-users'); return; }
  document.getElementById('mgr-verify-error')?.classList.add('hidden');
  document.getElementById('mgr-verify-password').value = '';
  pushModalStack('manager-verify-modal');
}

// ==========================================
// ENTERPRISE LIGHTBOX MODAL SYSTEM
// ==========================================
let lightboxResolve = null;

function setupLightboxSystem() {
  document.getElementById('lb-btn-confirm')?.addEventListener('click', handleLightboxConfirm);
  document.getElementById('lb-btn-cancel')?.addEventListener('click', handleLightboxCancel);
  window.alert = (msg) => showCustomAlert({ title: 'Notice', message: String(msg || ''), type: 'info' });
}

function handleLightboxCancel() {
  document.getElementById('oxyfit-lightbox-modal')?.classList.add('hidden');
  if (lightboxResolve) { lightboxResolve(null); lightboxResolve = null; }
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
    modal?.classList.add('hidden');
    if (lightboxResolve) { lightboxResolve(resultObj); lightboxResolve = null; }
    return;
  }
  modal?.classList.add('hidden');
  if (lightboxResolve) { lightboxResolve(true); lightboxResolve = null; }
}

window.showCustomAlert = (opts = {}) => showLightbox({ ...opts, type: opts.type || 'info', isPrompt: false });
window.showCustomConfirm = (opts = {}) => showLightbox({ ...opts, type: 'confirm', isPrompt: false });
window.showCustomPrompt = (opts = {}) => showLightbox({ ...opts, type: opts.type || 'prompt', isPrompt: true });

function showLightbox(opts = {}) {
  return new Promise((resolve) => {
    lightboxResolve = resolve;
    const { title = 'System Message', message = '', type = 'info', confirmText = 'OK', cancelText = 'Cancel', fields = [], isPrompt = false } = opts;
    const modal = document.getElementById('oxyfit-lightbox-modal');
    if (!modal) { resolve(null); return; }
    document.getElementById('lb-title').textContent = title;
    document.getElementById('lb-message').textContent = message;
    document.getElementById('lb-confirm-text').textContent = confirmText;
    document.getElementById('lb-btn-cancel').textContent = cancelText;
    document.getElementById('lb-error-box')?.classList.add('hidden');

    const fc = document.getElementById('lb-fields-container');
    if (isPrompt && fields.length > 0 && fc) {
      fc.innerHTML = fields.map(f => {
        const req = f.required ? 'required' : '';
        const star = f.required ? '<span class="text-red-500">*</span>' : '';
        if (f.type === 'select') {
          const optsHtml = (f.options || []).map(o => {
            const ov = typeof o === 'object' ? o.value : o;
            const ol = typeof o === 'object' ? o.label : o;
            return `<option value="${escHtml(ov)}" ${String(ov) === String(f.value) ? 'selected' : ''}>${escHtml(ol)}</option>`;
          }).join('');
          return `<div><label class="block text-xs font-bold text-slate-700 mb-1">${escHtml(f.label)} ${star}</label><select name="${escHtml(f.name)}" data-label="${escHtml(f.label)}" ${req} class="w-full">${optsHtml}</select></div>`;
        }
        if (f.type === 'textarea') {
          return `<div><label class="block text-xs font-bold text-slate-700 mb-1">${escHtml(f.label)} ${star}</label><textarea name="${escHtml(f.name)}" data-label="${escHtml(f.label)}" rows="3" ${req} placeholder="${escHtml(f.placeholder || '')}" class="w-full">${escHtml(f.value || '')}</textarea></div>`;
        }
        return `<div><label class="block text-xs font-bold text-slate-700 mb-1">${escHtml(f.label)} ${star}</label><input type="${escHtml(f.type || 'text')}" name="${escHtml(f.name)}" data-label="${escHtml(f.label)}" value="${escHtml(f.value || '')}" ${req} placeholder="${escHtml(f.placeholder || '')}" class="w-full" /></div>`;
      }).join('');
      fc.classList.remove('hidden');
    } else if (fc) {
      fc.innerHTML = '';
      fc.classList.add('hidden');
    }

    _modalZSeq += 20;
    modal.style.zIndex = String(Math.max(1000, _modalZSeq + 200));
    document.getElementById('lb-btn-cancel')?.classList.toggle('hidden', type !== 'confirm' && !isPrompt);
    const iconEl = document.getElementById('lb-icon');
    const iconBox = document.getElementById('lb-icon-box');
    const confirmBtn = document.getElementById('lb-btn-confirm');
    const styles = {
      warning: ['warning', 'bg-amber-100 text-amber-600', 'bg-amber-600 hover:bg-amber-700'],
      success: ['check_circle', 'bg-emerald-100 text-emerald-600', 'bg-emerald-600 hover:bg-emerald-700'],
      error: ['error', 'bg-red-100 text-red-600', 'bg-red-600 hover:bg-red-700'],
      confirm: ['help', 'bg-blue-100 text-blue-600', 'bg-slate-900 hover:bg-slate-800'],
      prompt: ['edit_note', 'bg-blue-100 text-blue-600', 'bg-slate-900 hover:bg-slate-800'],
      info: ['info', 'bg-red-100 text-red-600', 'bg-red-600 hover:bg-red-700']
    };
    const [ic, ib, cb] = styles[type] || styles.info;
    if (iconEl) iconEl.textContent = ic;
    if (iconBox) iconBox.className = `w-12 h-12 rounded-xl flex items-center justify-center shrink-0 ${ib}`;
    if (confirmBtn) confirmBtn.className = `px-5 py-2.5 text-white rounded-lg shadow transition font-bold text-xs flex items-center gap-1.5 ${cb}`;

    modal.classList.remove('hidden');
    setTimeout(() => fc?.querySelector('input, select, textarea')?.focus(), 50);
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
  if (!syncChannel) return;
  syncChannel.onmessage = async (event) => {
    if (event.data && event.data.type === 'OxyFit_DB_UPDATE') {
      applyLoadedData(event.data.payload);
      await renderAllViews();
    }
  };
}

function updateDynamicBrandingUI() {
  const cfg = appState.config;
  const title = cfg.appTitle || 'OxyFit Manager';
  const subtitle = cfg.appSubtitle || 'Where Champions Are Made';
  const version = cfg.appVersion || 'v1.4.6';
  const logo = cfg.logoUrl || DEFAULT_LOGO;
  const appIcon = cfg.appIcon || logo;
  const footerText = cfg.footerText || subtitle;
  const footerLink = cfg.footerLink || '';
  const legalContent = cfg.legalContent || '';
  const googleSecretMasked = (cfg.googleClientSecret === '••••••••' || cfg.googleClientSecret === '') ? '••••••••' : '';

  document.title = `${title} - ${subtitle} (${version})`;
  const htmlTitleEl = document.getElementById('html-title');
  if (htmlTitleEl) htmlTitleEl.textContent = `${title} — Portal`;
  const metaDesc = document.querySelector('meta[name="description"]');
  if (metaDesc) metaDesc.setAttribute('content', `${title} — ${subtitle}`);
  const themeColor = document.querySelector('meta[name="theme-color"]');
  if (themeColor && cfg.primaryColor) themeColor.setAttribute('content', cfg.primaryColor);

  const fav = document.getElementById('html-favicon');
  if (fav) fav.href = cfg.faviconUrl || logo;
  const appIconEl = document.getElementById('html-app-icon');
  if (appIconEl) appIconEl.href = appIcon;

  document.querySelectorAll('#dash-title, #login-app-title').forEach(el => el.textContent = title);
  document.querySelectorAll('#dash-subtitle').forEach(el => el.textContent = subtitle);
  document.querySelectorAll('#app-version-badge').forEach(el => el.textContent = version);
  document.querySelectorAll('#login-logo').forEach(el => el.src = appIcon);
  const loginVersionLine = document.getElementById('login-app-version-line');
  if (loginVersionLine) loginVersionLine.textContent = version;

  const navTitle = document.getElementById('nav-app-title');
  const navSub = document.getElementById('nav-app-subtitle');
  const navLogo = document.getElementById('nav-logo');
  if (navTitle) navTitle.textContent = title;
  if (navSub) navSub.textContent = footerText;
  if (navLogo) navLogo.src = logo;

  // Login background image (server-rendered inline style; kept in sync live)
  const loginView = document.getElementById('view-login');
  if (loginView) {
    if (cfg.loginBackgroundUrl) {
      loginView.style.backgroundImage = `url("${String(cfg.loginBackgroundUrl).replace(/"/g, '\\"')}")`;
      loginView.style.backgroundSize = 'cover';
      loginView.style.backgroundPosition = 'center';
    } else {
      loginView.style.backgroundImage = '';
    }
  }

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

  const setV = (id, v) => { const el = document.getElementById(id); if (el) el.value = v; };
  const setChk = (id, v) => { const el = document.getElementById(id); if (el) el.checked = String(v) === 'true' || v === true; };
  setV('cfg-app-title', title);
  setV('cfg-app-subtitle', subtitle);
  setV('cfg-app-version', version);
  setV('cfg-logo-url', logo);
  setV('cfg-favicon-url', cfg.faviconUrl || '');
  setV('cfg-app-icon', cfg.appIcon || '');
  setV('cfg-footer-text', footerText);
  setV('cfg-footer-link', footerLink);
  setV('cfg-support-url', cfg.supportUrl || '');
  setV('cfg-privacy-url', cfg.privacyUrl || '');
  setV('cfg-terms-url', cfg.termsUrl || '');
  setV('cfg-login-background-url', cfg.loginBackgroundUrl || '');
  setV('cfg-legal-content', legalContent);
  setV('cfg-contact-phone', cfg.contactPhone || '');
  setV('cfg-contact-email', cfg.contactEmail || '');
  setV('cfg-primary-color', cfg.primaryColor || '#d90429');
  setV('cfg-receipt-header', cfg.receiptHeader || subtitle);
  setV('cfg-wa-signature', cfg.whatsappSignature || subtitle);
  setChk('cfg-google-oauth-enabled', cfg.googleOAuthEnabled);
  setV('cfg-google-client-id', cfg.googleClientId || '');
  setV('cfg-google-client-secret', googleSecretMasked);
  if (isSuperAdminRole(appState.userRole) && document.getElementById('admin-sec-branding')) {
    document.querySelectorAll('#admin-sec-branding .root-only-nav').forEach(el => el.classList.remove('hidden'));
  }

  const bBadge = document.getElementById('branding-scope-badge');
  if (bBadge) {
    bBadge.textContent = isSuperAdminRole(appState.userRole) ? 'Root Global Scope' : `Tenant Scope (${appState.activeInstitutionId})`;
  }
  const vBadge = document.getElementById('ver-current-badge');
  if (vBadge) vBadge.textContent = version;

  // Sync Application Console URLs & Belt Exam Config
  const admUrl = `${window.location.origin}/admission`;
  const admDisp = document.getElementById('public-admission-url-display');
  if (admDisp) admDisp.value = admUrl;
  const beUrl = `${window.location.origin}/belt-exam`;
  const beDisp = document.getElementById('belt-exam-url-display');
  if (beDisp) beDisp.value = beUrl;

  const beEnabled = String(cfg.beltExamEnabled ?? 'true') !== 'false' && String(cfg.belt_exam_active ?? '1') !== '0';
  const beChk = document.getElementById('cfg-belt-exam-enabled');
  if (beChk) beChk.checked = beEnabled;
  const beSel = document.getElementById('be-cfg-enabled');
  if (beSel) beSel.value = beEnabled ? 'true' : 'false';
  setV('be-cfg-limit', cfg.beltExamLimit || '0');
  setV('be-cfg-expiry', cfg.beltExamExpiry || '');
  const beBadge = document.getElementById('belt-exam-active-status-badge');
  if (beBadge) {
    beBadge.textContent = beEnabled ? 'Active' : 'Inactive';
    beBadge.className = `px-3 py-1 font-bold text-xs rounded-xl border ${beEnabled ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-red-50 text-red-700 border-red-200'}`;
  }
}

// ==========================================
// NAVIGATION & SIDEBAR ROUTING
// ==========================================
function setupNavigation() {
  document.addEventListener('click', (e) => {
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
  document.querySelectorAll('#operational-sidebar-nav [data-tab]').forEach(link => {
    const lt = link.getAttribute('data-tab');
    const isTarget = lt === tabId;
    link.classList.toggle('sidebar-nav-active', isTarget);
    link.classList.toggle('sidebar-nav-inactive', !isTarget);
  });

  document.querySelectorAll('#member-sidebar-nav [data-tab]').forEach(link => {
    const ms = link.getAttribute('data-member-sec') || 'profile';
    const isTarget = tabId === 'member-portal' && ms === memberSec;
    link.classList.toggle('sidebar-nav-active', isTarget);
    link.classList.toggle('sidebar-nav-inactive', !isTarget);
  });

  document.querySelectorAll('#administrative-sidebar-section [data-tab]').forEach(link => {
    const lt = link.getAttribute('data-tab');
    const ls = link.getAttribute('data-admin-sec');
    const isTarget = lt === 'admin-settings' ? (tabId === 'admin-settings' && ls === adminSec) : (lt === tabId);
    link.classList.toggle('sidebar-nav-active', isTarget);
    link.classList.toggle('sidebar-nav-inactive', !isTarget);
  });

  document.querySelectorAll('#mobile-ops-bottom-links [data-mob-tab]').forEach(link => {
    const mt = link.getAttribute('data-mob-tab');
    const isTarget = mt === tabId;
    link.className = isTarget
      ? 'flex flex-col items-center gap-1 p-1.5 rounded-[12px] text-red-600 font-bold'
      : 'flex flex-col items-center gap-1 p-1.5 rounded-[12px] text-slate-500 font-medium';
  });

  document.querySelectorAll('#mobile-member-bottom-links [data-member-sec]').forEach(link => {
    const ms = link.getAttribute('data-member-sec');
    const isTarget = tabId === 'member-portal' && ms === memberSec;
    link.className = isTarget
      ? 'flex flex-col items-center gap-1 p-1.5 rounded-[12px] text-red-600 font-semibold'
      : 'flex flex-col items-center gap-1 p-1.5 rounded-[12px] text-slate-500 font-medium';
  });

  document.querySelectorAll('#mobile-admin-bottom-links [data-mob-tab]').forEach(link => {
    const lt = link.getAttribute('data-tab');
    const ls = link.getAttribute('data-admin-sec');
    const isTarget = lt === 'admin-settings' ? (tabId === 'admin-settings' && ls === adminSec) : (lt === tabId);
    link.className = isTarget
      ? 'flex flex-col items-center gap-1 p-1.5 rounded-[12px] text-red-600 font-bold'
      : 'flex flex-col items-center gap-1 p-1.5 rounded-[12px] text-slate-500 font-medium';
  });
}

function switchTab(tabId, pushHistory = true) {
  let pendingFinSubTab = null;
  if (tabId === 'expenses') {
    tabId = 'financials';
    pendingFinSubTab = 'expenses';
  }
  if (tabId !== 'kiosk') stopCamera();
  if (isSuperAdminRole(appState.userRole)) {
    if (!['admin-dashboard', 'admin-settings'].includes(tabId)) {
      tabId = 'admin-dashboard';
    }
  } else if (isMemberPortalRole(appState.userRole)) {
    tabId = 'member-portal';
  } else if (isTenantAdminRole(appState.userRole)) {
    if (!isTabAllowedForRole(tabId, appState.userRole, appState.activeAdminSec)) {
      tabId = 'admin-dashboard';
    }
  } else {
    const allowedOp = isTabAllowedForRole(tabId, appState.userRole, appState.activeAdminSec);
    if (!allowedOp) {
      tabId = 'dashboard';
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
    window.history.pushState({ tab: tabId, sec: appState.activeAdminSec, memberSec: appState.activeMemberSec }, '', hashTarget);
  }

  let found = false;
  document.querySelectorAll('.tab-content').forEach(el => {
    if (el.id === `view-${tabId}`) {
      el.classList.remove('hidden');
      el.classList.add('active');
      el.style.display = 'block';
      found = true;
    } else {
      el.classList.add('hidden');
      el.classList.remove('active');
      el.style.display = 'none';
    }
  });
  if (!found) {
    const fbId = isMemberPortalRole(appState.userRole)
      ? 'view-member-portal'
      : ((isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) ? 'view-admin-dashboard' : 'view-dashboard');
    const fb = document.getElementById(fbId);
    if (fb) { fb.classList.remove('hidden'); fb.classList.add('active'); fb.style.display = 'block'; }
  }

  if (tabId === 'admin-settings') {
    const fallbackSec = isSuperAdminRole(appState.userRole) ? 'branding' : 'rbac';
    const sec = appState.activeAdminSec || fallbackSec;
    document.querySelectorAll('.admin-tab-area').forEach(el => el.classList.add('hidden'));
    document.getElementById(`admin-sec-${sec}`)?.classList.remove('hidden');
  }

  updateSidebarNavHighlight(tabId, appState.activeAdminSec, appState.activeMemberSec);
  const mainScroll = document.getElementById('app-main-scroll');
  if (mainScroll) mainScroll.scrollTo({ top: 0, behavior: 'smooth' });
  if (pendingFinSubTab && typeof switchFinanceTab === 'function') switchFinanceTab(pendingFinSubTab);
  if (tabId === 'support') loadSupportTickets('ops');
  if (tabId === 'member-portal') {
    const mSec = appState.activeMemberSec || 'profile';
    document.querySelectorAll('.member-sec-panel').forEach(p => p.classList.add('hidden'));
    document.getElementById(`member-sec-${mSec}`)?.classList.remove('hidden');
    loadMemberPortal();
  }
  renderAllViews();
  if (tabId === 'kiosk' && !isSuperAdminRole(appState.userRole) && !isMemberPortalRole(appState.userRole)) setTimeout(startAutoKioskCamera, 150);
}

window.switchMemberSection = function (secName, pushHistory = true) {
  const valid = ['profile', 'fees', 'support', 'attendance'];
  const target = valid.includes(secName) ? secName : 'profile';
  appState.activeMemberSec = target;
  switchTab('member-portal', pushHistory);
  document.querySelectorAll('.member-sec-panel').forEach(p => p.classList.add('hidden'));
  document.getElementById(`member-sec-${target}`)?.classList.remove('hidden');
  updateSidebarNavHighlight('member-portal', null, target);
};

function switchAdminSection(secName, pushHistory = true) {
  if (!isTabAllowedForRole('admin-settings', appState.userRole, secName)) {
    secName = canUserAccessModule('rbac', 'manage') && !isSuperAdminRole(appState.userRole) ? 'rbac' : (isSuperAdminRole(appState.userRole) ? 'branding' : 'rbac');
  }
  appState.activeAdminSec = secName;
  switchTab('admin-settings', pushHistory);
  document.querySelectorAll('.admin-tab-area').forEach(el => el.classList.add('hidden'));
  document.getElementById(`admin-sec-${secName}`)?.classList.remove('hidden');

  const titles = {
    branches: 'Multi-Branch Management',
    branding: 'Branding & Application Configuration',
    rbac: 'RBAC Policy Management',
    users: 'User Management',
    payments: 'Payment Gateway (Global)',
    bank: 'Institution Bank & UPI Details',
    support: 'Support Tickets',
    smtp: 'Email & SMTP Configuration',
    whatsapp: 'WhatsApp Configuration',
    templates: 'Dynamic Message Templates',
    notifications: 'Centralised Notification Management',
    workflows: 'Workflow Automation & Scheduled Follow-Ups',
    emails: 'Email Delivery Logs',
    versions: 'Centralised Version & Releases',
    exports: 'Centralised Data Export Center',
    logs: 'System & Audit Logs',
    danger: 'Root Danger Zone (Factory Wipe)'
  };
  const titleEl = document.getElementById('admin-section-title');
  if (titleEl) titleEl.textContent = titles[secName] || 'Configuration';
  updateSidebarNavHighlight('admin-settings', secName);

  if (secName === 'branches') renderRootBranchesSection();
  if (secName === 'rbac') loadRbacPolicyPage();
  if (secName === 'users') renderAdminUsersTable();
  if (secName === 'payments') loadAdminPaymentGateway();
  if (secName === 'bank') loadTenantBankDetails();
  if (secName === 'support') loadSupportTickets('admin');
  if (secName === 'smtp') loadSmtpConfigForm();
  if (secName === 'whatsapp') loadWhatsAppConfig();
  if (secName === 'templates') renderMessageTemplates();
  if (secName === 'notifications') loadNotificationsCenter();
  if (secName === 'workflows') renderWorkflowsSection();
  if (secName === 'versions') renderVersionsSection();
  if (secName === 'emails') loadAdminEmailLogs();
  if (secName === 'exports') renderExportsCenter();
  if (secName === 'logs') renderSystemLogsSection();
  if (secName === 'danger') setDangerWipeStep(1);
}

async function renderAllViews() {
  const safe = (fn) => { try { fn(); } catch (e) { console.error(e); } };
  safe(updateDynamicBrandingUI);
  safe(applyRolePermissions);

  const isRoot = isSuperAdminRole(appState.userRole);
  const isTenantAdm = isTenantAdminRole(appState.userRole);

  if (isRoot || isTenantAdm) {
    safe(renderAdminDashboard);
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
  if (canUserAccessModule('rbac', 'manage')) {
    safe(renderRbacPolicyMatrix);
  }
  try { await renderIDCards(); } catch (e) {}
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
    setT('adm-kpi-total-revenue', `₹${Number(ov.totalRevenue || 0).toLocaleString('en-IN')}`);
    setT('adm-kpi-total-expenses', `₹${Number(ov.totalExpenses || 0).toLocaleString('en-IN')}`);
    setT('adm-kpi-outstanding-dues', `₹${Number(ov.outstandingDues || 0).toLocaleString('en-IN')}`);
  } else {
    const students = appState.students || [];
    const users = appState.users || [];
    const activeStudents = students.filter(s => s.accountStatus !== 'inactive');
    const todayStr = getTodayDateStr();
    const presentToday = activeStudents.filter(s => getStudentAttendanceStatus(s, todayStr) === 'present').length;
    const attRate = activeStudents.length > 0 ? Math.round((presentToday / activeStudents.length) * 100) : 0;
    const revTotal = (appState.financials || []).reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
    const expTotal = (appState.expenses || []).reduce((sum, e) => sum + (parseFloat(e.amount) || 0), 0);
    const salTotal = (appState.staffSalaries || []).reduce((sum, s) => sum + (parseFloat(s.paidAmount ?? s.amount) || 0), 0);
    let outstandingDues = 0;
    activeStudents.forEach(s => {
      const paid = (appState.financials || []).filter(f => f.studentId === s.studentId).reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
      const expected = parseFloat(s.monthlyFee) || 2500;
      if (paid < expected) outstandingDues += (expected - paid);
    });
    setT('adm-kpi-total-institutions', (appState.institutions || []).length);
    setT('adm-kpi-total-branches', (appState.allBranches || appState.branches || []).length);
    setT('adm-kpi-total-students', students.length);
    setT('adm-kpi-students-sub', `${activeStudents.length} Active • ${students.length - activeStudents.length} Inactive`);
    setT('adm-kpi-total-staff', users.length);
    setT('adm-kpi-staff-sub', `${users.filter(u => u.status !== 'disabled').length} Active Staff`);
    setT('adm-kpi-attendance-rate', `${attRate}%`);
    setT('adm-kpi-attendance-sub', `${presentToday} Present Today`);
    setT('adm-kpi-total-revenue', `₹${revTotal.toLocaleString('en-IN')}`);
    setT('adm-kpi-total-expenses', `₹${(expTotal + salTotal).toLocaleString('en-IN')}`);
    setT('adm-kpi-outstanding-dues', `₹${outstandingDues.toLocaleString('en-IN')}`);
  }

  const isFinRestricted = !canUserAccessModule('financials', 'view');
  document.querySelectorAll('.financial-sensitive-ui').forEach(el => el.classList.toggle('hidden', isFinRestricted));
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

  const totalRev = (appState.financials || []).reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
  setT('stat-monthly-revenue', `₹${totalRev.toLocaleString('en-IN')}`);

  let totalDues = 0;
  active.forEach(s => {
    const paid = (appState.financials || []).filter(f => f.studentId === s.studentId).reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
    const expected = parseFloat(s.monthlyFee) || 2500;
    if (paid < expected) totalDues += (expected - paid);
  });
  setT('stat-total-dues-display', `₹${totalDues.toLocaleString('en-IN')}`);
}

// ==========================================
// ATTENDANCE (STUDENT & STAFF)
// ==========================================
function getTodayDateStr() { return new Date().toISOString().split('T')[0]; }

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
    if (branchFilter !== 'all' && (s.branchId || 'HQ') !== branchFilter) return false;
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
          <span class="px-1.5 py-0.5 bg-slate-100 text-slate-700 font-mono text-[10px] rounded-full font-bold mr-1">${escHtml(s.branchId || 'HQ')}</span>
          <span class="belt-badge ${getBeltClass(s.belt)}">${escHtml(s.belt)}</span>
        </td>
        <td class="py-3.5 px-6"><span class="status-badge status-${escHtml(curr)}">${escHtml(curr)}</span></td>
        <td class="py-3.5 px-6 text-right">
          ${!canEdit || s.accountStatus === 'inactive' ? `<span class="text-[10px] text-slate-400 font-bold uppercase">${s.accountStatus === 'inactive' ? 'Inactive' : 'Read-Only'}</span>` : `
            <div class="inline-flex items-center gap-1 bg-slate-100 p-1 rounded-lg">
              <button onclick="setStudentStatus('${escHtml(s.id)}', 'present', '${escHtml(selectedDate)}')" class="px-2.5 py-1 rounded-full text-[10px] font-bold transition ${curr === 'present' ? 'bg-emerald-600 text-white' : 'text-slate-600 hover:bg-slate-200'}">Present</button>
              <button onclick="setStudentStatus('${escHtml(s.id)}', 'excused', '${escHtml(selectedDate)}')" class="px-2.5 py-1 rounded-full text-[10px] font-bold transition ${curr === 'excused' ? 'bg-amber-500 text-white' : 'text-slate-600 hover:bg-slate-200'}">Excused</button>
              <button onclick="setStudentStatus('${escHtml(s.id)}', 'absent', '${escHtml(selectedDate)}')" class="px-2.5 py-1 rounded-full text-[10px] font-bold transition ${curr === 'absent' ? 'bg-red-600 text-white' : 'text-slate-600 hover:bg-slate-200'}">Absent</button>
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
    appState.attendance.unshift({ id: Date.now(), studentId: student.studentId, studentName: student.name, branchId: student.branchId || 'HQ', date: dateStr, time: new Date().toLocaleTimeString(), status });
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
  const targets = (appState.students || []).filter(s => s.accountStatus !== 'inactive' && (branchFilter === 'all' || (s.branchId || 'HQ') === branchFilter));
  let count = 0;
  for (const s of targets) {
    const res = await apiFetch('/api/attendance', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ studentId: s.studentId, date: dateStr, status, allowUpdate: true })
    });
    if (res.ok) count++;
  }
  await loadDatabase();
  await renderAllViews();
  showToast(`Updated attendance for ${count} students.`);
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
    const r = String(u.role || '').toLowerCase();
    const un = String(u.username || '').toLowerCase();
    return un === 'admin' || r === 'admin' || r === 'tenant_admin';
  };

  const staffList = (appState.users || [])
    .filter(u => !isSuperAdminRole(u.role) && String(u.status || 'active').toLowerCase() !== 'retired')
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
        <td class="py-3 px-6 font-mono text-xs">${escHtml(u.branchId || 'HQ')}</td>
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
              <button type="button" onclick="markStaffAttendance('${escHtml(u.id)}', 'present')" class="px-2 py-1 rounded-[12px] text-[10px] font-semibold ${st === 'present' ? 'bg-emerald-600 text-white' : 'text-slate-700'}">Present</button>
              <button type="button" onclick="markStaffAttendance('${escHtml(u.id)}', 'half_day')" class="px-2 py-1 rounded-[12px] text-[10px] font-semibold ${st === 'half_day' ? 'bg-amber-500 text-white' : 'text-slate-700'}">Half-Day</button>
              <button type="button" onclick="markStaffAttendance('${escHtml(u.id)}', 'absent')" class="px-2 py-1 rounded-[12px] text-[10px] font-semibold ${st === 'absent' ? 'bg-red-600 text-white' : 'text-slate-700'}">Absent</button>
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
    if (statusText) statusText.textContent = 'Camera unavailable. Use manual Student ID input below.';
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
  return `OxyFitSTD-${Math.abs(hash).toString(36).toUpperCase().padStart(4, 'X').slice(-4)}`;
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
  document.querySelectorAll('.student-select-checkbox').forEach(cb => {
    cb.checked = masterCb.checked;
    const id = cb.getAttribute('data-id');
    if (id) { if (masterCb.checked) selectedStudentIds.add(id); else selectedStudentIds.delete(id); }
  });
  updateStudentSelectionUI();
};

window.toggleStudentSelection = function (studentId) {
  if (selectedStudentIds.has(studentId)) selectedStudentIds.delete(studentId);
  else selectedStudentIds.add(studentId);
  updateStudentSelectionUI();
};

function updateStudentSelectionUI() {
  const bulkBar = document.getElementById('student-bulk-actions-bar');
  const countEl = document.getElementById('selected-students-count');
  if (countEl) countEl.textContent = `${selectedStudentIds.size} Athlete${selectedStudentIds.size === 1 ? '' : 's'} Selected`;
  bulkBar?.classList.toggle('hidden', selectedStudentIds.size === 0);
}

window.bulkChangeStudentBranch = async function () {
  if (selectedStudentIds.size === 0) return;
  const branchOptions = (appState.branches || []).map(b => ({ value: b.code || b.id, label: `${b.name} (${b.code || b.id})` }));
  if (branchOptions.length === 0) branchOptions.push({ value: 'HQ', label: 'Main HQ Dojo (HQ)' });

  const result = await showCustomPrompt({
    title: 'Move Selected Students to Branch',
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
  const headers = ['Student ID', 'Name', 'Belt Rank', 'Gender', 'DOB', 'Phone', 'Email', 'Branch', 'Monthly Fee', 'Join Date', 'Status'];
  const csvRows = [headers.join(',')];
  rows.forEach(s => {
    const vals = [s.studentId, s.name, s.belt, s.gender, s.dob, s.phone || s.contactPhone, s.email || s.contactEmail, s.branchId || 'HQ', s.monthlyFee || 2500, s.joinDate, s.accountStatus || 'active'];
    csvRows.push(vals.map(v => `"${String(v ?? '').replace(/"/g, '""')}"`).join(','));
  });
  const blob = new Blob(["\uFEFF" + csvRows.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `OxyFit_Students_${getTodayDateStr()}.csv`;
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
    if (selectedBranch !== 'all' && (s.branchId || 'HQ') !== selectedBranch) return false;
    if (selectedStatus === 'active' && s.accountStatus === 'inactive') return false;
    if (selectedStatus === 'inactive' && s.accountStatus !== 'inactive') return false;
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
  else if (sortBy === 'belt') filtered.sort((a, b) => (a.belt || '').localeCompare(b.belt || ''));

  const total = filtered.length;
  const pageSize = appState.directoryPageSize || 25;
  const totalPages = Math.max(1, Math.ceil(total / pageSize));
  if (appState.directoryPage > totalPages) appState.directoryPage = totalPages;
  const startIdx = (appState.directoryPage - 1) * pageSize;
  const pageItems = filtered.slice(startIdx, startIdx + pageSize);

  const canEdit = canUserAccessModule('students', 'edit');
  const canDelete = canUserAccessModule('students', 'delete');

  if (pageItems.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(7, 'groups', 'No Registered Students Found', 'Register a new student or adjust your search filters.');
  } else {
    tbody.innerHTML = pageItems.map(s => {
      const isInactive = s.accountStatus === 'inactive';
      const isChecked = selectedStudentIds.has(String(s.id));
      return `
        <tr class="hover:bg-slate-50 transition ${isInactive ? 'opacity-60' : ''}">
          <td class="py-3 px-3 sm:px-4 w-10 text-center">
            <input type="checkbox" data-id="${escHtml(s.id)}" class="student-select-checkbox rounded-lg border-slate-300 text-red-600 cursor-pointer" ${isChecked ? 'checked' : ''} onchange="toggleStudentSelection('${escHtml(s.id)}')"/>
          </td>
          <td class="py-3 px-3 sm:px-4 font-mono font-bold text-red-600 text-xs">${escHtml(s.studentId)}</td>
          <td class="py-3 px-3 sm:px-4">
            <div class="flex items-center gap-2.5 cursor-pointer" onclick="openStudentDetailsModal('${escHtml(s.id)}')">
              <img class="w-8 h-8 rounded-full object-cover border border-slate-200 shrink-0" src="${escHtml(s.avatar || DEFAULT_AVATAR)}" alt=""/>
              <div><div class="font-bold text-xs text-slate-900 hover:text-red-600">${escHtml(s.name)}</div><div class="text-[10px] text-slate-400">Joined: ${escHtml(s.joinDate || '2026')}</div></div>
            </div>
          </td>
          <td class="py-3 px-3 sm:px-4">
            <span class="px-1.5 py-0.5 bg-slate-100 text-slate-700 font-mono text-[10px] rounded-full font-bold mr-1">${escHtml(s.branchId || 'HQ')}</span>
            <span class="belt-badge ${getBeltClass(s.belt)} text-[10px]">${escHtml(s.belt)}</span>
          </td>
          <td class="py-3 px-3 sm:px-4 text-xs text-slate-600 hidden md:table-cell">
            <div class="font-mono font-bold text-slate-900 text-[11px]">${escHtml(s.contactPhone || s.phone || 'N/A')}</div>
            <div class="text-[10px] text-slate-400 truncate max-w-[150px]">${escHtml(s.contactEmail || s.email || '')}</div>
          </td>
          <td class="py-3 px-3 sm:px-4"><span class="status-badge ${isInactive ? 'status-inactive' : 'status-active'} text-[10px]">${isInactive ? 'Inactive' : 'Active'}</span></td>
          <td class="py-3 px-3 sm:px-4 text-right">
            <div class="inline-flex items-center gap-1">
              <button onclick="openStudentDetailsModal('${escHtml(s.id)}')" class="px-2.5 py-1.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-[10px] rounded-full">Details</button>
              <button onclick="openQuickStudentNotification('${escHtml(s.id)}')" class="px-2 py-1.5 bg-blue-50 hover:bg-blue-100 text-blue-700 font-semibold text-[10px] rounded-full" title="Send Individual Notification">Notify</button>
              ${canEdit ? `<button onclick="openEditStudentModal('${escHtml(s.id)}')" class="px-2.5 py-1.5 bg-amber-600 hover:bg-amber-700 text-white font-semibold text-[10px] rounded-full">Edit</button>` : ''}
              ${canDelete ? `<button onclick="deleteStudent('${escHtml(s.id)}')" class="px-2 py-1.5 bg-red-50 hover:bg-red-100 text-red-600 font-bold text-[10px] rounded-full">Delete</button>` : ''}
            </div>
          </td>
        </tr>
      `;
    }).join('');
  }

  if (pagEl) {
    pagEl.innerHTML = `
      <span class="text-slate-500 font-medium">Showing ${total === 0 ? 0 : startIdx + 1}–${Math.min(startIdx + pageSize, total)} of ${total} students</span>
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

async function generateStudentQRCodeBase64(memberCode) {
  const verifyUrl = `${window.location.origin}/verify?id=${encodeURIComponent(memberCode || '')}`;
  if (typeof QRCode !== 'undefined' && QRCode.toDataURL) {
    try { return await QRCode.toDataURL(verifyUrl, { width: 160, margin: 1 }); } catch (e) {}
  }
  return `https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=${encodeURIComponent(verifyUrl)}`;
}

window.openStudentDetailsModal = async function (studentIdStr) {
  const student = (appState.students || []).find(s => String(s.id) === String(studentIdStr) || s.studentId === studentIdStr);
  if (!student) return;
  appState.currentDetailStudentId = student.id;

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
  document.getElementById('sd-account-status').textContent = isInactive ? 'INACTIVE' : 'ACTIVE';
  document.getElementById('sd-contact-name').textContent = student.contactName || student.parentName || student.name;
  document.getElementById('sd-phone').textContent = student.contactPhone || student.phone || 'N/A';
  document.getElementById('sd-email').textContent = student.contactEmail || student.email || 'N/A';
  document.getElementById('sd-full-address').textContent = [student.address, student.city, student.state, student.pincode].filter(Boolean).join(', ') || 'N/A';
  document.getElementById('sd-emerg-name').textContent = student.emergName || 'N/A';
  document.getElementById('sd-emerg-phone').textContent = student.emergPhone || 'N/A';

  document.getElementById('sd-tab-btn-fees')?.classList.toggle('hidden', !canUserAccessModule('financials', 'view'));
  document.getElementById('sd-plan-fee').textContent = `₹${Number(student.monthlyFee || 2500).toLocaleString('en-IN')}`;
  const sInvoices = (appState.financials || []).filter(f => String(f.studentId) === String(student.studentId));
  const totalPaid = sInvoices.reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
  document.getElementById('sd-total-paid').textContent = `₹${totalPaid.toLocaleString('en-IN')}`;

  const invBody = document.getElementById('sd-invoices-list');
  if (invBody) {
    invBody.innerHTML = sInvoices.length === 0 ? `<tr><td colspan="5" class="py-4 text-center text-slate-400">No invoices found.</td></tr>` :
      sInvoices.map(inv => `
        <tr>
          <td class="py-2.5 px-4 font-mono font-bold text-red-600">${escHtml(inv.invoiceId || inv.id)}</td>
          <td class="py-2.5 px-4">${escHtml(inv.date || inv.dueDate || '')}</td>
          <td class="py-2.5 px-4">${escHtml(inv.paymentMethod)}</td>
          <td class="py-2.5 px-4 font-bold text-emerald-700">₹${Number(inv.finalPaid ?? inv.amount).toLocaleString('en-IN')}</td>
          <td class="py-2.5 px-4 text-right"><button onclick="openReceiptModal('${escHtml(inv.id)}')" class="px-2.5 py-1 bg-red-50 text-red-600 font-bold text-[10px] rounded-full">Receipt</button></td>
        </tr>
      `).join('');
  }

  const qr = await generateStudentQRCodeBase64(student.studentId);
  const cardMount = document.getElementById('sd-idcard-mount');
  if (cardMount) {
    cardMount.innerHTML = buildDigitalIdCardHtml({
      recordId: student.id,
      cardType: 'student',
      code: student.studentId,
      name: student.name,
      avatar: student.avatar || DEFAULT_AVATAR,
      badgeHtml: `<span class="belt-badge ${getBeltClass(student.belt)}">${escHtml(student.belt)}</span>`,
      branchId: student.branchId || 'HQ',
      institutionId: student.institutionId || appState.activeInstitutionId,
      qrSrc: qr
    });
  }

  const sAtt = (appState.attendance || []).filter(a => String(a.studentId) === String(student.studentId));
  const attBody = document.getElementById('sd-attendance-list');
  if (attBody) {
    attBody.innerHTML = sAtt.length === 0 ? `<tr><td colspan="3" class="py-4 text-center text-slate-400">No attendance history.</td></tr>` :
      sAtt.map(a => `<tr><td class="py-2 px-4 font-bold">${escHtml(a.date)}</td><td class="py-2 px-4 font-mono">${escHtml(a.time || a.timestamp || '')}</td><td class="py-2 px-4"><span class="status-badge status-${escHtml(a.status)}">${escHtml(a.status)}</span></td></tr>`).join('');
  }

  const toggleBox = document.getElementById('sd-status-toggle-box');
  if (toggleBox) {
    toggleBox.innerHTML = canUserAccessModule('students', 'edit')
      ? `<button onclick="toggleStudentActive('${escHtml(student.id)}')" class="px-4 py-2 ${isInactive ? 'bg-emerald-600' : 'bg-amber-600'} text-white font-bold text-xs rounded-xl">${isInactive ? 'Reactivate Account' : 'Deactivate Account'}</button>`
      : '';
  }

  switchStudentDetailTab('profile');
  pushModalStack('student-details-modal');
};

window.toggleStudentActive = async function (idStr) {
  const student = appState.students.find(s => String(s.id) === String(idStr));
  if (!student) return;
  const nextStatus = student.accountStatus === 'inactive' ? 'active' : 'inactive';
  const ok = await showCustomConfirm({
    title: nextStatus === 'inactive' ? 'Disable Student Account' : 'Enable Student Account',
    message: `Are you sure you want to ${nextStatus === 'inactive' ? 'disable' : 're-enable'} ${student.name} (${student.studentId})?`,
    confirmText: nextStatus === 'inactive' ? 'Disable' : 'Enable',
    type: nextStatus === 'inactive' ? 'warning' : 'info'
  });
  if (!ok) return;
  const res = await apiFetch('/api/students', {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ id: student.id, accountStatus: nextStatus })
  });
  if (res.ok) {
    student.accountStatus = nextStatus;
    renderAllViews();
    openStudentDetailsModal(student.id);
    showToast(`Student status set to ${nextStatus.toUpperCase()}`);
  }
};

window.deleteStudent = async function (idStr) {
  if (!isSuperAdminRole(appState.userRole)) {
    showLightbox({ title: 'Root Only Action', message: 'Permanent profile deletion is restricted strictly to Root Administrator. You may Disable/Deactivate the profile instead.', type: 'warning' });
    return;
  }
  const student = appState.students.find(s => String(s.id) === String(idStr));
  if (!student) return;
  const confirmed = await showCustomConfirm({ title: 'Delete Student Record', message: `Permanently delete ${student.name} (${student.studentId})?`, confirmText: 'Delete', type: 'warning' });
  if (!confirmed) return;

  const res = await apiFetch(`/api/students?id=${encodeURIComponent(student.id)}`, { method: 'DELETE' });
  const data = await res.json().catch(() => ({}));
  if (res.ok) {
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
  document.getElementById('edit-student-belt').value = student.belt || 'White Belt';
  document.getElementById('edit-student-phone').value = student.contactPhone || student.phone || '';
  document.getElementById('edit-student-email').value = student.contactEmail || student.email || '';
  document.getElementById('edit-student-emerg-name').value = student.emergName || '';
  document.getElementById('edit-student-emerg-phone').value = student.emergPhone || '';
  document.getElementById('edit-student-address').value = student.address || '';
  document.getElementById('edit-student-city').value = student.city || '';
  document.getElementById('edit-student-state').value = student.state || '';
  document.getElementById('edit-student-pincode').value = student.pincode || '';
  document.getElementById('edit-student-plan').value = student.membershipPlan || 'Monthly Plan';
  document.getElementById('edit-student-monthly-fee').value = student.monthlyFee || 2500;
  document.getElementById('edit-student-status').value = student.accountStatus || 'active';
  document.getElementById('edit-student-avatar').value = student.avatar || '';
  const brSel = document.getElementById('edit-student-branch');
  if (brSel) {
    brSel.innerHTML = (appState.branches || []).map(b => `<option value="${escHtml(b.code || b.id)}">${escHtml(b.name)} (${escHtml(b.code || b.id)})</option>`).join('') || '<option value="HQ">HQ</option>';
    brSel.value = student.branchId || 'HQ';
  }
  pushModalStack('edit-student-modal');
};

function getInstitutionBranding(institutionId) {
  const inst = (appState.institutions || []).find(i => i.id === institutionId);
  return {
    name: (inst && inst.name) || appState.config.receiptHeader || appState.config.appSubtitle || 'OxyFit',
    logo: (inst && inst.logoUrl) || appState.config.logoUrl || DEFAULT_INSTITUTE_LOGO
  };
}

function buildDigitalIdCardHtml({ recordId, cardType, code, name, avatar, badgeHtml, branchId, institutionId, qrSrc }) {
  const inst = getInstitutionBranding(institutionId);
  const typeLabel = cardType === 'staff' ? 'Authorized Staff ID' : 'Athlete Member ID';
  const verifyHref = `${window.location.origin}/verify?id=${encodeURIComponent(code || '')}`;
  return `
    <div class="oxyfit-idcard-light p-5 bg-white w-full max-w-sm flex flex-col justify-between space-y-4">
      <div class="flex items-center justify-between border-b border-slate-200 pb-3 gap-2">
        <div class="flex items-center gap-2.5 min-w-0">
          <img src="${escHtml(inst.logo)}" class="w-8 h-8 object-contain rounded-[12px] border border-slate-100 bg-white shrink-0" alt=""/>
          <div class="min-w-0">
            <div class="text-xs font-semibold uppercase text-slate-900 truncate">${escHtml(inst.name)}</div>
            <div class="text-[10px] text-slate-500 font-medium">${escHtml(typeLabel)}</div>
          </div>
        </div>
        <button onclick="downloadIDCardPNG('${escHtml(recordId)}','${escHtml(cardType)}')" class="px-2.5 py-1 bg-red-600 text-white text-[11px] font-medium rounded-[12px] shrink-0 hover:bg-red-700 transition inline-flex items-center gap-1" title="Download ID Card">
          <span class="material-symbols-outlined text-xs">download</span>
          <span>Download</span>
        </button>
      </div>
      <div class="flex items-center gap-3">
        <img src="${escHtml(avatar || DEFAULT_AVATAR)}" class="w-16 h-16 rounded-[12px] object-cover border border-slate-200 bg-slate-50 shrink-0" alt=""/>
        <div class="min-w-0">
          <h3 class="font-semibold text-sm text-slate-900 truncate">${escHtml(name)}</h3>
          <div class="font-mono text-xs font-semibold text-red-600">${escHtml(code)}</div>
          <div class="mt-1">${badgeHtml}</div>
        </div>
      </div>
      <div class="pt-3 border-t border-dashed border-slate-200 flex items-center justify-between gap-2">
        <div class="text-[10px] text-slate-500 space-y-0.5">
          <div>Branch: <strong class="text-slate-700">${escHtml(branchId || 'HQ')}</strong></div>
          <a href="${escHtml(verifyHref)}" target="_blank" rel="noopener noreferrer" class="text-indigo-600 hover:underline font-medium inline-block">Verify Profile &rarr;</a>
        </div>
        <div class="p-1.5 bg-white border border-slate-300 rounded-[12px] shadow-xs shrink-0">
          <img src="${escHtml(qrSrc)}" class="w-14 h-14 rounded-[12px] object-contain" alt="Verify QR"/>
        </div>
      </div>
    </div>
  `;
}

function collectIdCardEntries() {
  const q = (document.getElementById('idcards-search-input')?.value || '').toLowerCase().trim();
  const br = document.getElementById('idcards-branch-filter')?.value || 'all';
  const typeFilter = document.getElementById('idcards-type-filter')?.value || 'all';
  const entries = [];
  if (typeFilter === 'all' || typeFilter === 'student') {
    (appState.students || []).forEach(s => {
      if (br !== 'all' && (s.branchId || 'HQ') !== br) return;
      if (q && !(s.name || '').toLowerCase().includes(q) && !(s.studentId || '').toLowerCase().includes(q)) return;
      entries.push({
        recordId: s.id,
        cardType: 'student',
        code: s.studentId,
        name: s.name,
        avatar: s.avatar || DEFAULT_AVATAR,
        badgeHtml: `<span class="belt-badge ${getBeltClass(s.belt)}">${escHtml(s.belt)}</span>`,
        branchId: s.branchId || 'HQ',
        institutionId: s.institutionId || appState.activeInstitutionId
      });
    });
  }
  if (typeFilter === 'all' || typeFilter === 'staff') {
    (appState.users || []).filter(u => !isSuperAdminRole(u.role) && u.status !== 'retired').forEach(u => {
      const code = u.staffId || u.username;
      if (br !== 'all' && (u.branchId || 'HQ') !== br && (u.branchId || '') !== 'all') return;
      if (q && !(u.name || '').toLowerCase().includes(q) && !(code || '').toLowerCase().includes(q)) return;
      entries.push({
        recordId: u.id,
        cardType: 'staff',
        code,
        name: u.name,
        avatar: u.avatar || DEFAULT_AVATAR,
        badgeHtml: `<span class="px-2 py-0.5 bg-slate-100 text-slate-700 text-[10px] font-medium rounded-[12px] border border-slate-200 uppercase">${escHtml(u.designation || u.role || 'Staff')}</span>`,
        branchId: u.branchId || 'HQ',
        institutionId: u.institutionId || appState.activeInstitutionId
      });
    });
  }
  return entries;
}

window.openIdCardQuickView = async function (recordId, cardType = 'student') {
  const mount = document.getElementById('idcard-preview-mount');
  if (!mount) return;
  const entries = collectIdCardEntries();
  const item = entries.find(e => String(e.recordId) === String(recordId) && e.cardType === cardType);
  if (!item) return;
  const qr = await generateStudentQRCodeBase64(item.code);
  mount.innerHTML = buildDigitalIdCardHtml({ ...item, qrSrc: qr });
  pushModalStack('idcard-preview-modal');
};

async function renderIDCards() {
  const tbody = document.getElementById('idcards-table-body');
  if (!tbody) return;
  const entries = collectIdCardEntries();

  if (entries.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(6, 'badge', 'No Digital ID Cards Found', 'Adjust your filters or register students/staff.');
    return;
  }

  tbody.innerHTML = entries.map(item => {
    const verifyHref = `${window.location.origin}/verify?id=${encodeURIComponent(item.code || '')}`;
    return `
      <tr class="hover:bg-slate-50">
        <td class="py-3 px-5 font-mono font-semibold text-red-600">${escHtml(item.code)}</td>
        <td class="py-3 px-5">
          <div class="flex items-center gap-2.5">
            <img src="${escHtml(item.avatar)}" class="w-8 h-8 rounded-[12px] object-cover border border-slate-200 bg-white shrink-0" alt="" />
            <span class="font-semibold text-slate-900">${escHtml(item.name)}</span>
          </div>
        </td>
        <td class="py-3 px-5">
          <span class="px-1.5 py-0.5 text-[10px] font-mono uppercase rounded-[12px] mr-1 ${item.cardType === 'staff' ? 'bg-blue-50 text-blue-700 border border-blue-200' : 'bg-slate-100 text-slate-700 border border-slate-200'}">${escHtml(item.cardType)}</span>
          ${item.badgeHtml}
        </td>
        <td class="py-3 px-5 font-mono text-xs">${escHtml(item.branchId || 'HQ')}</td>
        <td class="py-3 px-5">
          <a href="${escHtml(verifyHref)}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 text-indigo-600 hover:underline font-medium text-xs">
            <span class="material-symbols-outlined text-sm shrink-0">verified</span>
            <span>Verify Link</span>
          </a>
        </td>
        <td class="py-3 px-5 text-right space-x-1.5 whitespace-nowrap">
          <button type="button" onclick="openIdCardQuickView('${escHtml(item.recordId)}','${escHtml(item.cardType)}')" class="p-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-[12px] border border-slate-200 inline-flex items-center justify-center" title="Quick View ID Card">
            <span class="material-symbols-outlined text-sm">visibility</span>
          </button>
          <button type="button" onclick="downloadIDCardPNG('${escHtml(item.recordId)}','${escHtml(item.cardType)}')" class="px-3 py-1.5 bg-red-600 hover:bg-red-700 text-white text-xs font-medium rounded-[12px] inline-flex items-center gap-1" title="Download ID Card">
            <span class="material-symbols-outlined text-sm shrink-0">download</span>
            <span>Download</span>
          </button>
        </td>
      </tr>
    `;
  }).join('');
}

window.downloadIDCardPNG = async function (recordIdStr, cardType = 'student') {
  let person = null;
  let code = '';
  let roleOrBelt = '';
  let branch = 'HQ';
  let instId = appState.activeInstitutionId;
  if (cardType === 'staff') {
    person = (appState.users || []).find(u => String(u.id) === String(recordIdStr) || String(u.staffId || u.username) === String(recordIdStr));
    if (person) {
      code = person.staffId || person.username;
      roleOrBelt = person.designation || (person.role || 'Staff').toUpperCase();
      branch = person.branchId || 'HQ';
      instId = person.institutionId || instId;
    }
  } else {
    person = (appState.students || []).find(s => String(s.id) === String(recordIdStr) || String(s.studentId) === String(recordIdStr));
    if (person) {
      code = person.studentId;
      roleOrBelt = person.belt;
      branch = person.branchId || 'HQ';
      instId = person.institutionId || instId;
    }
  }
  if (!person || typeof html2canvas === 'undefined') { showToast('ID Card capture unavailable.'); return; }
  const inst = getInstitutionBranding(instId);
  const qr = await generateStudentQRCodeBase64(code);
  const mount = document.createElement('div');
  mount.style.cssText = 'position:fixed;left:-9999px;top:-9999px;width:410px;padding:24px;background:#fff;border:2px solid #cbd5e1;border-radius:10px;font-family:sans-serif;';
  mount.innerHTML = `
    <div style="display:flex;align-items:center;gap:10px;border-bottom:2px solid #e2e8f0;padding-bottom:10px;margin-bottom:14px;">
      <img src="${escHtml(inst.logo)}" style="width:36px;height:36px;object-fit:contain;border-radius:5px;border:1px solid #e2e8f0;"/>
      <div><strong style="font-size:13px;text-transform:uppercase;color:#0f172a;">${escHtml(inst.name)}</strong><div style="font-size:11px;color:#d90429;">${cardType === 'staff' ? 'Authorized Staff ID' : 'Official Athlete Pass'} • ${escHtml(branch)}</div></div>
    </div>
    <div style="display:flex;gap:14px;align-items:center;margin-bottom:14px;">
      <img src="${escHtml(person.avatar || DEFAULT_AVATAR)}" style="width:76px;height:76px;object-fit:cover;border-radius:6px;border:2px solid #d90429;"/>
      <div><div style="font-size:16px;font-weight:700;color:#0f172a;">${escHtml(person.name)}</div><div style="font-family:monospace;color:#d90429;font-weight:700;font-size:13px;">${escHtml(code)}</div><div style="font-size:11px;color:#475569;">${escHtml(roleOrBelt)}</div></div>
    </div>
    <div style="display:flex;justify-content:space-between;align-items:center;border-top:1px dashed #cbd5e1;padding-top:10px;">
      <div style="font-size:10px;color:#475569;">Scan QR to verify authenticity</div>
      <div style="padding:5px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;"><img src="${escHtml(qr)}" style="width:62px;height:62px;border-radius:4px;display:block;"/></div>
    </div>
  `;
  document.body.appendChild(mount);
  try {
    const canvas = await html2canvas(mount, { scale: 2, useCORS: true, backgroundColor: '#ffffff' });
    const a = document.createElement('a');
    a.download = `${code}_IDCard.png`;
    a.href = canvas.toDataURL('image/png');
    a.click();
    showToast(`Downloaded ${code}_IDCard.png`);
  } finally {
    mount.remove();
  }
};

// ==========================================
// FINANCIALS, LEDGER, RECEIPTS & EXPORTS
// ==========================================
window.switchFinanceTab = function (tab) {
  const tabs = ['invoices', 'ledger', 'expenses', 'vendors'];
  tabs.forEach(t => {
    document.getElementById(`fin-sec-${t}`)?.classList.toggle('hidden', t !== tab);
    const btn = document.getElementById(`fin-tab-${t}`);
    if (btn) btn.className = `px-4 py-2 rounded-[12px] font-semibold text-xs ${t === tab ? 'bg-red-600 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200'}`;
  });
};

function renderFinancials() {
  const totalEarnings = (appState.financials || []).reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
  const totalExpenses = (appState.expenses || []).reduce((sum, e) => sum + (parseFloat(e.amount) || 0), 0) +
    (appState.staffSalaries || []).reduce((sum, s) => sum + (parseFloat(s.paidAmount ?? s.amount) || 0), 0);
  let totalDues = 0;
  (appState.students || []).filter(s => s.accountStatus !== 'inactive').forEach(s => {
    const paid = (appState.financials || []).filter(f => f.studentId === s.studentId).reduce((sum, f) => sum + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
    const exp = parseFloat(s.monthlyFee) || 2500;
    if (paid < exp) totalDues += (exp - paid);
  });

  const elEarn = document.getElementById('ledger-total-earnings');
  if (elEarn) elEarn.textContent = `₹${totalEarnings.toLocaleString('en-IN')}`;
  const elExp = document.getElementById('ledger-total-expenses');
  if (elExp) elExp.textContent = `₹${totalExpenses.toLocaleString('en-IN')}`;
  const elDue = document.getElementById('ledger-total-dues');
  if (elDue) elDue.textContent = `₹${totalDues.toLocaleString('en-IN')}`;

  const tbody = document.getElementById('financials-table-body');
  if (!tbody) return;
  if ((appState.financials || []).length === 0) {
    tbody.innerHTML = renderEmptyStateRow(8, 'payments', 'No Financial Transactions', 'Click Record Payment to create an official invoice.');
    return;
  }
  tbody.innerHTML = appState.financials.map(f => `
    <tr class="hover:bg-slate-50">
      <td class="py-3.5 px-6 font-mono font-bold text-slate-900">${escHtml(f.invoiceId || f.id)}</td>
      <td class="py-3.5 px-6 font-bold text-slate-900">${escHtml(f.studentName)}</td>
      <td class="py-3.5 px-6 text-xs">${escHtml(f.category || 'Tuition Fee')} • <span class="font-mono font-bold">${escHtml(f.branchId || 'HQ')}</span></td>
      <td class="py-3.5 px-6 text-slate-500">₹${Number(f.origAmount || f.amount || 0).toLocaleString('en-IN')}</td>
      <td class="py-3.5 px-6 text-red-600 font-bold">- ₹${Number(f.discount || 0).toLocaleString('en-IN')}</td>
      <td class="py-3.5 px-6 font-extrabold text-emerald-700">₹${Number(f.finalPaid ?? f.amount ?? 0).toLocaleString('en-IN')}</td>
      <td class="py-3.5 px-6"><span class="status-badge status-paid">${escHtml(f.status || 'Paid')}</span></td>
      <td class="py-3.5 px-6 text-right"><button onclick="openReceiptModal('${escHtml(f.id)}')" class="px-3 py-1 bg-red-50 text-red-600 border border-red-200 font-bold text-[10px] rounded-full">View Receipt</button></td>
    </tr>
  `).join('');
}

function renderFinancialLedger() {
  const entries = appState.financialLedger || [];
  let credits = 0, debits = 0;
  entries.forEach(e => {
    if (e.entryType === 'credit') credits += parseFloat(e.amount) || 0;
    else debits += parseFloat(e.amount) || 0;
  });
  const netEl = document.getElementById('ledger-net-balance');
  if (netEl) netEl.textContent = `₹${(credits - debits).toLocaleString('en-IN')}`;

  const tbody = document.getElementById('ledger-entries-table-body');
  if (!tbody) return;
  if (entries.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(6, 'balance', 'No Ledger Entries Yet', 'Payments, expenses, and payroll transactions automatically post to the general ledger.');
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
        <td class="py-3 px-6 text-right font-mono font-extrabold ${isCredit ? 'text-emerald-700' : 'text-red-600'}">${isCredit ? '+' : '-'} ₹${Number(e.amount || 0).toLocaleString('en-IN')}</td>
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
    a.download = `OxyFit_${dataset}_${getTodayDateStr()}.${ext}`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    showToast(`Exported ${dataset} (${format.toUpperCase()}).`);
  } else {
    const err = await res.json().catch(() => ({}));
    showLightbox({ title: 'Export Error', message: err.error || 'Permission denied or export failed.', type: 'error' });
  }
};

window.openReceiptModal = function (invoiceId) {
  const inv = (appState.financials || []).find(f => String(f.id) === String(invoiceId) || String(f.invoiceId) === String(invoiceId));
  if (!inv) return;
  const wrapper = document.getElementById('receipt-card-wrapper');
  if (wrapper) {
    wrapper.innerHTML = `
      <div id="receipt-printable-content" class="p-6 bg-white rounded-xl border border-slate-200 text-xs space-y-4">
        <div class="flex items-center justify-between border-b-2 border-red-600 pb-4">
          <div><h3 class="font-extrabold text-base uppercase">${escHtml(appState.config.receiptHeader || 'OXYFIT')}</h3><p class="text-[11px] text-slate-500">${escHtml(appState.config.appSubtitle || '')}</p></div>
          <div class="text-right"><span class="status-badge status-paid">PAID RECEIPT</span><div class="font-mono font-bold text-red-600 mt-1">${escHtml(inv.invoiceId || inv.id)}</div><div class="text-[10px] text-slate-400">${escHtml(inv.date || inv.dueDate || '')}</div></div>
        </div>
        <div class="p-3.5 bg-slate-50 rounded-xl border border-slate-200 flex justify-between">
          <div><span class="text-[10px] text-slate-400 uppercase font-bold">Billed To</span><div class="font-extrabold text-sm">${escHtml(inv.studentName)}</div><div class="font-mono text-red-600">${escHtml(inv.studentId)}</div></div>
          <div class="text-right"><span class="text-[10px] text-slate-400 uppercase font-bold">Method & Branch</span><div class="font-bold">${escHtml(inv.paymentMethod)}</div><div class="font-mono">${escHtml(inv.branchId || 'HQ')}</div></div>
        </div>
        <div class="flex justify-between font-extrabold text-sm border-t border-slate-200 pt-3">
          <span>Total Amount Received (${escHtml(inv.category || 'Tuition Fee')})</span>
          <span class="text-emerald-700 font-mono">₹${Number(inv.finalPaid ?? inv.amount ?? 0).toLocaleString('en-IN')}</span>
        </div>
      </div>
    `;
    document.getElementById('btn-download-receipt-pdf').onclick = () => {
      if (typeof html2pdf !== 'undefined') html2pdf().from(document.getElementById('receipt-printable-content')).save(`${inv.invoiceId || inv.id}.pdf`);
    };
    const waBtn = document.getElementById('btn-send-whatsapp');
    if (waBtn) waBtn.onclick = () => shareReceiptWhatsApp(inv);
    const emBtn = document.getElementById('btn-send-email');
    if (emBtn) emBtn.onclick = () => shareReceiptEmail(inv);
    pushModalStack('payment-receipt-modal');
  }
};

async function shareReceiptWhatsApp(inv) {
  const st = (appState.students || []).find(s => s.studentId === inv.studentId);
  const phone = (st?.phone || '').replace(/\D/g, '');
  const msg = `Official Receipt #${inv.invoiceId || inv.id}\nStudent: ${inv.studentName} (${inv.studentId})\nAmount Paid: ₹${inv.finalPaid ?? inv.amount}\nMethod: ${inv.paymentMethod}\nStatus: PAID`;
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
  const query = (document.getElementById('expense-search-input')?.value || '').toLowerCase().trim();
  const cat = document.getElementById('expense-category-filter')?.value || 'all';
  const br = document.getElementById('expense-branch-filter')?.value || 'all';

  const filtered = (appState.expenses || []).filter(e => {
    if (cat !== 'all' && e.category !== cat) return false;
    if (br !== 'all' && (e.branchId || 'HQ') !== br) return false;
    if (query && !(e.vendor || '').toLowerCase().includes(query) && !(e.description || '').toLowerCase().includes(query) && !(e.expenseId || e.id || '').toLowerCase().includes(query)) return false;
    return true;
  });

  if (filtered.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(8, 'receipt_long', 'No Expenses Found', 'Record operational expenses or adjust filters.');
    return;
  }
  const canApprove = canUserAccessModule('expenses', 'approve');
  const canDelete = canUserAccessModule('expenses', 'delete');
  tbody.innerHTML = filtered.map(e => `
    <tr class="hover:bg-slate-50">
      <td class="py-3 px-6 font-mono font-bold">${escHtml(e.expenseId || e.id)}</td>
      <td class="py-3 px-6"><span class="px-2 py-0.5 bg-amber-50 text-amber-800 font-bold text-[10px] rounded-full border border-amber-200">${escHtml(e.category)}</span></td>
      <td class="py-3 px-6 font-semibold">${escHtml(e.vendor || 'Payee')}</td>
      <td class="py-3 px-6 font-mono text-xs">${escHtml(e.branchId || 'HQ')}</td>
      <td class="py-3 px-6 font-mono">${escHtml(e.date || '')}</td>
      <td class="py-3 px-6 font-mono font-bold text-red-600">₹${Number(e.amount || 0).toLocaleString('en-IN')}</td>
      <td class="py-3 px-6"><span class="status-badge status-${escHtml(e.approvalStatus || 'approved')}">${escHtml(e.approvalStatus || 'approved')}</span></td>
      <td class="py-3 px-6 text-right space-x-1">
        ${canApprove && (e.approvalStatus === 'pending' || e.approvalStatus === 'pending_approval') ? `<button onclick="approveExpense('${escHtml(e.id)}', 'approved')" class="px-2 py-1 bg-emerald-600 text-white font-bold text-[10px] rounded-full">Approve</button>` : ''}
        ${canDelete ? `<button onclick="deleteExpense('${escHtml(e.id)}')" class="px-2 py-1 bg-red-50 text-red-600 font-bold text-[10px] rounded-full border border-red-200">Delete</button>` : ''}
      </td>
    </tr>
  `).join('');
}

function renderVendors() {
  const tbody = document.getElementById('vendors-table-body');
  if (!tbody) return;
  const list = appState.vendors || [];
  if (list.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(5, 'store', 'No Vendors Registered', 'Click + Add Vendor to register suppliers.');
    return;
  }
  tbody.innerHTML = list.map(v => `
    <tr class="hover:bg-slate-50">
      <td class="py-2.5 px-4 font-bold text-slate-900">${escHtml(v.name)}</td>
      <td class="py-2.5 px-4">${escHtml(v.category)}</td>
      <td class="py-2.5 px-4 font-mono text-xs">${escHtml(v.phone || '')} ${v.email ? '• ' + escHtml(v.email) : ''}</td>
      <td class="py-2.5 px-4 font-mono">${escHtml(v.branchId || 'HQ')}</td>
      <td class="py-2.5 px-4 text-right"><button onclick="deleteVendor('${escHtml(v.id)}')" class="px-2 py-1 bg-red-50 text-red-600 font-bold text-[10px] rounded-full">Delete</button></td>
    </tr>
  `).join('');
}

window.openAddVendorModal = async function () {
  const brOpts = (appState.branches || []).map(b => ({ value: b.code || b.id, label: b.name }));
  const result = await showCustomPrompt({
    title: 'Register Vendor',
    message: 'Enter supplier or vendor details:',
    confirmText: 'Save Vendor',
    fields: [
      { name: 'name', label: 'Vendor Name', required: true },
      { name: 'category', label: 'Category', type: 'select', options: ['Equipment', 'Utilities', 'Maintenance', 'Marketing', 'General'], value: 'Equipment' },
      { name: 'phone', label: 'Phone' },
      { name: 'email', label: 'Email' },
      { name: 'branchId', label: 'Branch', type: 'select', options: brOpts.length ? brOpts : [{ value: 'HQ', label: 'HQ' }], value: 'HQ' }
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
    message: 'Enter expense details:',
    confirmText: 'Save Expense',
    fields: [
      { name: 'vendor', label: 'Payee / Vendor Name', value: 'Dojo Supplies', required: true },
      { name: 'amount', label: 'Amount (₹)', type: 'number', value: '1500', required: true },
      { name: 'category', label: 'Category', type: 'select', options: ['Utilities', 'Equipment', 'Salaries', 'Marketing', 'Maintenance', 'Misc'], value: 'Utilities' },
      { name: 'branchId', label: 'Branch', type: 'select', options: brOpts.length ? brOpts : [{ value: 'HQ', label: 'HQ' }], value: 'HQ' },
      { name: 'description', label: 'Description', value: 'Operational expense' }
    ]
  });
  if (!result) return;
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
  if (isSuperAdminRole(appState.userRole)) { switchAdminSection('students'); return; }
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
    const bStudents = (appState.students || []).filter(s => (s.branchId || 'HQ') === code || (s.branchId || 'HQ') === b.id);
    const bStaff = (appState.users || []).filter(u => (u.branchId || 'HQ') === code || (u.branchId || 'HQ') === b.id);
    const rev = (appState.financials || []).filter(f => (f.branchId || 'HQ') === code).reduce((s, f) => s + (parseFloat(f.finalPaid ?? f.amount) || 0), 0);
    const exp = (appState.expenses || []).filter(e => (e.branchId || 'HQ') === code).reduce((s, e) => s + (parseFloat(e.amount) || 0), 0);

    return `
      <div ${canReorder ? `draggable="true" ondragstart="handleBranchDragStart(event, '${escHtml(b.id)}')" ondragend="handleBranchDragEnd(event)" ondragover="handleBranchDragOver(event)" ondragleave="handleBranchDragLeave(event)" ondrop="handleBranchDrop(event, '${escHtml(b.id)}', 'tenant')"` : ''}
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
              <span class="font-mono text-[10px] px-1.5 py-0.5 bg-slate-100 text-slate-600 rounded-[12px] border border-slate-200">${escHtml(code)}${b.serialCode ? ' • ' + escHtml(b.serialCode) : ''}</span>
              <span class="status-badge ${b.status === 'inactive' ? 'status-inactive' : 'status-active'}">${escHtml(b.status || 'active')}</span>
            </div>
            <div class="text-[11px] text-slate-500 mt-0.5">${escHtml(b.city || 'N/A')}${b.phone ? ' • ' + escHtml(b.phone) : ''}</div>
          </div>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs shrink-0">
          <button onclick="openBranchStudentDirectory('${escHtml(code)}')" class="px-3 py-1.5 bg-red-50 border border-red-200 rounded-[12px] text-center hover:bg-red-100 transition">
            <span class="text-[10px] font-medium text-red-700 block">Students</span>
            <strong class="text-xs font-semibold text-red-900">${bStudents.length}</strong>
          </button>
          <div class="px-3 py-1.5 bg-slate-50 border border-slate-200 rounded-[12px] text-center">
            <span class="text-[10px] font-medium text-slate-500 block">Staff</span>
            <strong class="text-xs font-semibold text-slate-900">${bStaff.length}</strong>
          </div>
          <div class="px-3 py-1.5 bg-emerald-50 border border-emerald-200 rounded-[12px] text-center">
            <span class="text-[10px] font-medium text-emerald-700 block">Revenue</span>
            <strong class="text-xs font-mono font-semibold text-emerald-800">₹${rev.toLocaleString('en-IN')}</strong>
          </div>
          <div class="px-3 py-1.5 bg-rose-50 border border-rose-200 rounded-[12px] text-center">
            <span class="text-[10px] font-medium text-rose-700 block">Expenses</span>
            <strong class="text-xs font-mono font-semibold text-rose-800">₹${exp.toLocaleString('en-IN')}</strong>
          </div>
        </div>

        <div class="flex items-center gap-1.5 shrink-0 flex-wrap justify-end">
          ${canReorder && !isTopDefault && branches.length > 1 ? `<button onclick="setBranchAsDefaultTop('${escHtml(b.id)}', 'tenant')" class="px-2.5 py-1.5 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-semibold text-xs rounded-[12px]" title="Move to top as Default Branch">Set Default</button>` : ''}
          <button onclick="openBranchStudentDirectory('${escHtml(code)}')" class="px-3 py-1.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[12px]">Directory</button>
          ${canEdit ? `<button onclick="openEditBranchModal('${escHtml(b.id)}')" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-xs rounded-[12px] border border-slate-200">Edit</button>` : ''}
          ${canDelete && code !== 'HQ' ? `<button onclick="openDeleteBranchModal('${escHtml(b.id)}')" class="px-3 py-1.5 bg-red-50 hover:bg-red-100 text-red-600 font-semibold text-xs rounded-[12px] border border-red-200">Delete</button>` : ''}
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
  return isSuperAdminRole(r) || isTenantAdminRole(r) || r === 'manager' || r === 'branch_manager' || canUserAccessModule('schedules', 'manage') || canUserAccessModule('schedules', 'edit');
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
        <td class="py-3.5 px-5 text-right space-x-1 whitespace-nowrap">
          <button type="button" onclick="openScheduleEditorModal('${escHtml(s.id)}')" class="px-2.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium text-xs rounded-[12px] border border-slate-200">Edit</button>
          <button type="button" onclick="deleteScheduleSlot('${escHtml(s.id)}')" class="px-2.5 py-1 bg-red-50 hover:bg-red-100 text-red-600 font-medium text-xs rounded-[12px] border border-red-200">Delete</button>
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

window.openAddBranchModal = async function () {
  const result = await showCustomPrompt({
    title: 'Create New Branch',
    message: 'Configure branch details:',
    confirmText: 'Create Branch',
    fields: [
      { name: 'name', label: 'Branch Name', required: true },
      { name: 'code', label: 'Branch Code (e.g. EAST)', required: true },
      { name: 'city', label: 'City', required: true },
      { name: 'address', label: 'Address' },
      { name: 'phone', label: 'Phone' }
    ]
  });
  if (!result) return;
  const res = await apiFetch('/api/branches', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(result) });
  const data = await res.json();
  if (res.ok && data.success) { appState.branches = data.branches; populateContextSwitchers(); renderBranches(); showToast('Branch created.'); }
  else showLightbox({ title: 'Error', message: data.error || 'Failed to create branch.', type: 'error' });
};

window.openEditBranchModal = async function (branchId) {
  const branch = (appState.branches || []).find(b => b.id === branchId || b.code === branchId);
  if (!branch) return;
  const result = await showCustomPrompt({
    title: `Edit Branch - ${branch.name}`,
    message: 'Update branch settings:',
    confirmText: 'Save Changes',
    fields: [
      { name: 'name', label: 'Branch Name', value: branch.name, required: true },
      { name: 'code', label: 'Code', value: branch.code || branch.id, required: true },
      { name: 'city', label: 'City', value: branch.city || '', required: true },
      { name: 'address', label: 'Address', value: branch.address || '' },
      { name: 'phone', label: 'Phone', value: branch.phone || '' },
      { name: 'status', label: 'Status', type: 'select', options: ['active', 'inactive'], value: branch.status || 'active' }
    ]
  });
  if (!result) return;
  const res = await apiFetch('/api/branches', { method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: branch.id, ...result }) });
  const data = await res.json();
  if (res.ok && data.success) { appState.branches = data.branches; populateContextSwitchers(); renderBranches(); showToast('Branch updated.'); }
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
      <tr draggable="true" ondragstart="handleBranchDragStart(event, '${escHtml(b.id)}')" ondragend="handleBranchDragEnd(event)" ondragover="handleBranchDragOver(event)" ondragleave="handleBranchDragLeave(event)" ondrop="handleBranchDrop(event, '${escHtml(b.id)}', 'root')" class="${isTopDefault ? 'bg-emerald-50/40' : 'hover:bg-slate-50'} cursor-grab active:cursor-grabbing transition">
        <td class="py-3 px-4 font-semibold text-slate-900">
          <div class="flex items-center gap-2">
            <span class="material-symbols-outlined text-slate-400 text-base select-none" title="Drag to top to set as Default Branch">drag_indicator</span>
            <div>
              <div class="flex items-center gap-1.5 flex-wrap">
                <span>${escHtml(b.name)}</span>
                ${isTopDefault ? `<span class="px-1.5 py-0.5 text-[9px] font-mono bg-emerald-600 text-white rounded-[12px]">DEFAULT</span>` : ''}
              </div>
              <div class="text-[11px] font-mono text-slate-500">Code: ${escHtml(code)}${b.serialCode ? ' • ' + escHtml(b.serialCode) : ''}</div>
            </div>
          </div>
        </td>
        <td class="py-3 px-4 text-slate-600">${escHtml(b.city || 'N/A')} ${b.phone ? '• ' + escHtml(b.phone) : ''}</td>
        <td class="py-3 px-4"><span class="status-badge ${isInactive ? 'status-inactive' : 'status-active'}">${escHtml((b.status || 'active').toUpperCase())}</span></td>
        <td class="py-3 px-4 text-right space-x-1.5 whitespace-nowrap">
          ${!isTopDefault && list.length > 1 ? `<button type="button" onclick="setBranchAsDefaultTop('${escHtml(b.id)}', 'root')" class="px-2.5 py-1 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-medium text-xs rounded-[12px]">Set Default</button>` : ''}
          <button type="button" onclick="openEditRootBranchModal('${escHtml(b.id)}')" class="px-2.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium text-xs rounded-[12px]">Edit</button>
          ${code !== 'HQ' ? `
            <button type="button" onclick="toggleRootBranchStatus('${escHtml(b.id)}', '${isInactive ? 'active' : 'inactive'}')" class="px-2.5 py-1 bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-200 font-medium text-xs rounded-[12px]">${isInactive ? 'Enable' : 'Disable'}</button>
            <button type="button" onclick="deleteRootBranch('${escHtml(b.id)}', '${escHtml(b.institutionId || 'inst_default')}')" class="px-2.5 py-1 bg-red-50 hover:bg-red-100 text-red-600 font-medium text-xs rounded-[12px] border border-red-200">Delete</button>
          ` : `<span class="text-[11px] font-mono text-slate-400 px-1">HQ</span>`}
        </td>
      </tr>
    `;
  }).join('');
}

window.toggleRootBranchStatus = async function (branchId, nextStatus) {
  if (!isSuperAdminRole(appState.userRole)) return;
  const ok = await showCustomConfirm({
    title: nextStatus === 'inactive' ? 'Disable Branch' : 'Enable Branch',
    message: `Are you sure you want to ${nextStatus === 'inactive' ? 'disable' : 'enable'} branch '${branchId}'?`,
    confirmText: nextStatus === 'inactive' ? 'Disable' : 'Enable',
    type: nextStatus === 'inactive' ? 'warning' : 'info'
  });
  if (!ok) return;
  const res = await apiFetch('/api/branches/status', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ id: branchId, status: nextStatus })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    appState.branches = data.branches;
    appState.allBranches = data.allBranches || data.branches;
    populateContextSwitchers();
    renderRootBranchesSection();
    showToast(data.message);
  } else {
    showLightbox({ title: 'Error', message: data.error || 'Failed to update branch status.', type: 'error' });
  }
};

window.openAddRootBranchModal = async function () {
  if (!isSuperAdminRole(appState.userRole)) return;
  const result = await showCustomPrompt({
    title: 'Create New Branch (Root Only)',
    message: 'Configure branch details:',
    confirmText: 'Create Branch',
    fields: [
      { name: 'name', label: 'Branch Name *', required: true },
      { name: 'code', label: 'Branch Code (e.g. EAST) *', required: true },
      { name: 'city', label: 'City', required: true },
      { name: 'address', label: 'Address' },
      { name: 'phone', label: 'Phone' }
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
    message: 'Update branch configuration:',
    confirmText: 'Save Changes',
    fields: [
      { name: 'name', label: 'Branch Name *', value: branch.name, required: true },
      { name: 'code', label: 'Code *', value: branch.code || branch.id, required: true },
      { name: 'city', label: 'City', value: branch.city || '', required: true },
      { name: 'address', label: 'Address', value: branch.address || '' },
      { name: 'phone', label: 'Phone', value: branch.phone || '' },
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
    const admCount = (appState.users || []).filter(u => (u.institutionId || 'inst_default') === i.id && ['tenant_admin', 'admin'].includes((u.role || '').toLowerCase()) && u.status !== 'retired').length;
    return `
    <div class="p-4 bg-slate-50 rounded-[12px] border border-slate-200 space-y-2 text-xs">
      <div class="flex items-center justify-between gap-2">
        <strong class="text-sm text-slate-900">${escHtml(i.name)}</strong>
        <span class="status-badge ${i.status === 'active' ? 'status-active' : 'status-inactive'}">${escHtml(i.status)}</span>
      </div>
      <div class="font-mono text-slate-500">Code: ${escHtml(i.code)} • Plan: ${escHtml(i.plan || 'enterprise')}</div>
      <div class="text-slate-600">${escHtml(i.city || '')} ${escHtml(i.email || '')}</div>
      <div class="text-[11px] text-slate-500">Branches: <strong class="text-slate-800">${brCount}</strong> • Admins: <strong class="text-slate-800">${admCount}</strong></div>
      <div class="pt-2 flex flex-wrap gap-2">
        <button onclick="switchInstitutionContext('${escHtml(i.id)}')" class="px-3 py-1 bg-indigo-600 text-white font-medium rounded-[12px]">Switch To</button>
        ${isRoot ? `<button onclick="openAddBranchForInstitutionModal('${escHtml(i.id)}')" class="px-3 py-1 bg-white border border-slate-300 text-slate-700 font-medium rounded-[12px] hover:bg-slate-100">+ Branch</button>` : ''}
        ${isRoot ? `<button onclick="openAssignInstitutionAdminModal('${escHtml(i.id)}')" class="px-3 py-1 bg-emerald-600 text-white font-medium rounded-[12px] hover:bg-emerald-700">+ Admin</button>` : ''}
        ${isRoot && i.id !== 'inst_default' ? `<button onclick="deleteInstitution('${escHtml(i.id)}')" class="px-3 py-1 bg-red-50 text-red-600 font-medium rounded-[12px]">Delete</button>` : ''}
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
      { name: 'address', label: 'Address' },
      { name: 'phone', label: 'Contact Phone' }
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
      { name: 'password', label: 'Temporary Password (min 8 chars)', type: 'password', required: true }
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
      role: 'tenant_admin',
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
    message: 'Add a new tenant organization:',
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
  const url = document.getElementById('public-admission-url-display')?.value || `${window.location.origin}/admission`;
  navigator.clipboard?.writeText(url);
  showToast('Public Admission URL copied.');
};

window.copyBeltExamUrl = function () {
  const url = document.getElementById('belt-exam-url-display')?.value || `${window.location.origin}/belt-exam`;
  navigator.clipboard?.writeText(url);
  showToast('Public Belt Exam URL copied.');
};

function setupAdmissionsHandlers() {
  document.getElementById('close-admissions-modal')?.addEventListener('click', () => closeSpecificModal('pending-admissions-modal'));
  document.getElementById('close-doc-preview-modal')?.addEventListener('click', () => closeSpecificModal('doc-preview-modal'));
}

window.openPendingAdmissionsModal = function () {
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
        <div onclick="selectAdmissionForReview('${escHtml(a.id)}')" class="p-3 rounded-xl border cursor-pointer flex items-center gap-3 ${a.id === currentSelectedAdmissionId ? 'bg-red-50 border-red-300' : 'bg-white border-slate-200 hover:bg-slate-50'}">
          <img class="w-10 h-10 rounded-full object-cover border border-slate-200 shrink-0" src="${escHtml(a.avatar || DEFAULT_AVATAR)}" alt=""/>
          <div class="overflow-hidden flex-1">
            <div class="font-bold text-xs text-slate-900 truncate">${escHtml(a.name)}</div>
            <div class="text-[10px] text-slate-500 font-mono">${escHtml(a.applicationId || a.id)} • ${escHtml(a.branchId || 'HQ')}</div>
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
        <div><h3 class="font-extrabold text-base">${escHtml(a.name)}</h3><div class="font-mono text-xs text-red-600">${escHtml(a.applicationId || a.id)} • Branch: ${escHtml(a.branchId || 'HQ')}</div></div>
      </div>
      <span class="status-badge status-${escHtml(a.status || 'pending')}">${escHtml(a.status || 'pending')}</span>
    </div>
    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
      <div class="p-3 bg-slate-50 rounded-xl border border-slate-200 space-y-1">
        <div><strong>DOB / Gender:</strong> ${escHtml(a.dob || 'N/A')} / ${escHtml(a.gender || 'N/A')}</div>
        <div><strong>Belt:</strong> ${escHtml(a.belt || 'White Belt')}</div>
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
        ${docs.map(d => `<div class="p-2.5 bg-slate-50 rounded-xl border border-slate-200 flex items-center justify-between"><span class="truncate font-bold">${escHtml(d.name)}</span><button onclick="previewAdmissionDoc('${escHtml(a.id)}','${escHtml(d.id)}')" class="px-2 py-1 bg-white border border-slate-200 rounded-xl font-bold">Preview</button></div>`).join('') || '<div class="text-slate-400">No documents attached.</div>'}
      </div>
    </div>
    ${a.status === 'pending' && canUserAccessModule('applications', 'approve') ? `
      <div class="p-4 bg-white border border-slate-200 rounded-xl space-y-3 text-xs">
        <div class="grid grid-cols-2 gap-3">
          <div><label class="font-bold block mb-1">Confirm Belt</label><select id="adm-confirm-belt" class="w-full"><option value="White Belt">White Belt</option><option value="Yellow Belt">Yellow Belt</option><option value="Orange Belt">Orange Belt</option><option value="Green Belt">Green Belt</option><option value="Blue Belt">Blue Belt</option><option value="Black Belt">Black Belt</option></select></div>
          <div><label class="font-bold block mb-1">Monthly Fee (₹)</label><input type="number" id="adm-confirm-fee" value="2500" class="w-full font-mono font-bold" /></div>
        </div>
        <div class="flex justify-between gap-2">
          <button onclick="rejectAdmission('${escHtml(a.id)}')" class="px-4 py-2 bg-slate-100 text-red-600 font-bold rounded-xl">Reject</button>
          <button onclick="approveAdmission('${escHtml(a.id)}')" class="px-5 py-2 bg-red-600 text-white font-bold rounded-xl">Approve & Enroll Student</button>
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
  document.getElementById('doc-preview-title').textContent = doc.name || 'Document';
  document.getElementById('doc-preview-download-btn').href = doc.data;
  const body = document.getElementById('doc-preview-body');
  if (doc.type?.startsWith('image/')) body.innerHTML = `<img src="${doc.data}" class="max-h-[580px] object-contain" alt=""/>`;
  else if (doc.type === 'application/pdf') body.innerHTML = `<embed src="${doc.data}" type="application/pdf" width="100%" height="580px"/>`;
  else body.innerHTML = `<div class="p-6 text-center text-xs">Click Download above to view this document.</div>`;
  pushModalStack('doc-preview-modal');
};

window.approveAdmission = async function (admissionId) {
  const ok = await showCustomConfirm({ title: 'Approve Admission', message: 'Approve this applicant and generate their active student record & initial fee invoice?', confirmText: 'Approve Admission', type: 'info' });
  if (!ok) return;
  const assignedBelt = document.getElementById('adm-confirm-belt')?.value || 'White Belt';
  const monthlyFee = parseInt(document.getElementById('adm-confirm-fee')?.value || 2500, 10);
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
    message: 'Enter rejection reason:',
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
    const enabled = document.getElementById('be-cfg-enabled')?.value || 'true';
    const limit = document.getElementById('be-cfg-limit')?.value || '0';
    const expiry = document.getElementById('be-cfg-expiry')?.value || '';
    const res = await apiFetch('/api/admin/config', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ beltExamEnabled: enabled, belt_exam_active: enabled === 'true' ? '1' : '0', beltExamLimit: limit, beltExamExpiry: expiry })
    });
    if (res.ok) {
      appState.config.beltExamEnabled = enabled;
      appState.config.beltExamLimit = limit;
      appState.config.beltExamExpiry = expiry;
      updateDynamicBrandingUI();
      showToast('Belt Exam configuration saved.');
    }
  });

  document.getElementById('custom-form-builder-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = {
      title: document.getElementById('cf-title').value.trim(),
      formType: document.getElementById('cf-type').value,
      branchId: document.getElementById('cf-branch').value || 'HQ',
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
  const ok = await showCustomConfirm({
    title: enabled ? 'Activate Belt Exam Portal' : 'Deactivate Belt Exam Portal',
    message: enabled ? 'Enable public access and login visibility for /belt-exam?' : 'Disable and block public access to /belt-exam?',
    confirmText: enabled ? 'Activate' : 'Deactivate',
    type: enabled ? 'info' : 'warning'
  });
  if (!ok) {
    const chk = document.getElementById('cfg-belt-exam-enabled');
    if (chk) chk.checked = !enabled;
    return;
  }
  const res = await apiFetch('/api/admin/config', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ beltExamEnabled: enabled ? 'true' : 'false', belt_exam_active: enabled ? '1' : '0' })
  });
  if (res.ok) {
    appState.config.beltExamEnabled = enabled ? 'true' : 'false';
    updateDynamicBrandingUI();
    syncLoginBeltExamLinkVisibility();
    showToast(`Belt Exam Portal ${enabled ? 'activated' : 'deactivated'}.`);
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
  if (filtered.length === 0) { tbody.innerHTML = renderEmptyStateRow(8, 'military_tech', 'No Belt Exam Applications', 'Submitted grading applications appear here.'); return; }

  const canApprove = canUserAccessModule('exams', 'approve');
  tbody.innerHTML = filtered.map(app => `
    <tr class="hover:bg-slate-50">
      <td class="py-3 px-4 font-mono font-bold">${escHtml(app.examAppId || app.id)}</td>
      <td class="py-3 px-4"><strong>${escHtml(app.candidateName)}</strong><div class="font-mono text-[10px] text-slate-400">${escHtml(app.studentId)}</div></td>
      <td class="py-3 px-4 font-mono text-xs">${escHtml(app.dojoBranch || 'HQ')}</td>
      <td class="py-3 px-4">${escHtml(app.currentBelt)}</td>
      <td class="py-3 px-4 font-bold text-red-600">${escHtml(app.targetBelt)}</td>
      <td class="py-3 px-4 font-mono">${escHtml((app.submittedAt || app.createdAt || '').split('T')[0])}</td>
      <td class="py-3 px-4"><span class="status-badge status-${escHtml(app.status || 'pending')}">${escHtml(app.status || 'pending')}</span></td>
      <td class="py-3 px-4 text-right space-x-1">
        ${canApprove && app.status === 'pending' ? `
          <button onclick="approveBeltExamApplication('${escHtml(app.id)}')" class="px-2.5 py-1 bg-emerald-600 text-white font-bold text-[10px] rounded-full">Approve</button>
          <button onclick="rejectBeltExamApplication('${escHtml(app.id)}')" class="px-2.5 py-1 bg-slate-100 text-slate-700 font-bold text-[10px] rounded-full">Reject</button>
        ` : ''}
        ${canUserAccessModule('exams', 'delete') ? `<button onclick="deleteBeltExamApplication('${escHtml(app.id)}')" class="px-2 py-1 bg-red-50 text-red-600 font-bold text-[10px] rounded-full">Delete</button>` : ''}
      </td>
    </tr>
  `).join('');
};

window.approveBeltExamApplication = async function (examId) {
  const ok = await showCustomConfirm({ title: 'Approve Belt Exam', message: 'Approve candidate grading exam application and record promotion?', confirmText: 'Approve', type: 'info' });
  if (!ok) return;
  const res = await apiFetch('/api/belt-exams/approve', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ examId }) });
  const data = await res.json();
  if (res.ok && data.success) { await loadDatabase(); renderAllViews(); showToast(data.message); }
};

window.rejectBeltExamApplication = async function (examId) {
  const ok = await showCustomConfirm({ title: 'Reject Belt Exam', message: 'Reject this belt exam application?', confirmText: 'Reject', type: 'warning' });
  if (!ok) return;
  const res = await apiFetch('/api/belt-exams/reject', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ examId }) });
  if (res.ok) { await loadDatabase(); renderAllViews(); showToast('Application rejected.'); }
};

window.deleteBeltExamApplication = async function (examId) {
  const ok = await showCustomConfirm({ title: 'Delete Belt Exam Application', message: 'Permanently delete this belt exam application?', confirmText: 'Delete', type: 'warning' });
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
    const base = f.formType === 'exam' ? '/belt-exam' : '/admission';
    const url = `${window.location.origin}${base}?slug=${encodeURIComponent(f.slug)}${f.accessMode === 'token' && f.accessToken ? '&token=' + encodeURIComponent(f.accessToken) : ''}`;
    return `
      <tr class="hover:bg-slate-50">
        <td class="py-3 px-4"><strong>${escHtml(f.title)}</strong><div class="text-[10px] text-slate-500 uppercase">${escHtml(f.formType)} • ${escHtml(f.accessMode)}</div></td>
        <td class="py-3 px-4 font-mono">${escHtml(f.branchId)}</td>
        <td class="py-3 px-4"><button onclick="navigator.clipboard?.writeText('${escHtml(url)}'); showToast('Link copied!');" class="px-2 py-1 bg-slate-100 border border-slate-200 rounded-full font-mono text-[10px] text-blue-700">Copy Link</button></td>
        <td class="py-3 px-4 font-mono text-[11px]">${escHtml(f.expiresAt ? f.expiresAt.replace('T', ' ') : 'Never')}</td>
        <td class="py-3 px-4 font-mono">${f.submissionCount || 0} / ${f.maxSubmissions || '∞'}</td>
        <td class="py-3 px-4"><span class="status-badge status-${escHtml(f.status)}">${escHtml(f.status)}</span></td>
        <td class="py-3 px-4 text-right"><button onclick="deleteApplicationForm('${escHtml(f.id)}')" class="px-2 py-1 bg-red-50 text-red-600 font-bold text-[10px] rounded-full">Delete</button></td>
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

  const filtered = (appState.users || []).filter(u => {
    const uname = String(u.username || '').toLowerCase();
    const urole = String(u.role || '').toLowerCase();
    if (!isSuperAdminRole(appState.userRole) && (uname === 'root' || urole === 'root' || urole === 'super_admin')) return false;
    if (roleF !== 'all' && u.role !== roleF) return false;
    if (brF !== 'all' && (u.branchId || 'HQ') !== brF) return false;
    if (stF !== 'all' && (u.status || 'active') !== stF) return false;
    if (q && !(u.name || '').toLowerCase().includes(q) && !(u.username || '').toLowerCase().includes(q) && !(u.staffId || '').toLowerCase().includes(q)) return false;
    return true;
  }).slice().sort((a, b) => {
    const ap = String(a.username || '').toLowerCase() === 'admin' ? 0 : 1;
    const bp = String(b.username || '').toLowerCase() === 'admin' ? 0 : 1;
    return ap - bp;
  });

  if (filtered.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(7, 'person', 'No Staff Members Found', 'Adjust your filters or create a new staff account.');
    return;
  }

  const isRoot = isSuperAdminRole(appState.userRole);
  const isTenantAdm = isTenantAdminRole(appState.userRole);
  const canChangeRoleOrStatus = isRoot || isTenantAdm;
  const showPayslip = !isRoot && !isTenantAdm && canUserAccessModule('financials', 'create');
  tbody.innerHTML = filtered.map(u => {
    const st = String(u.status || 'active').toLowerCase();
    const isInactive = st === 'disabled' || st === 'retired';
    const isAdminRow = ['admin', 'tenant_admin', 'root', 'super_admin'].includes(String(u.role || '').toLowerCase());
    const rowLocked = !isRoot && (isAdminRow || u.isSystemReserved);
    const badgeRole = isSuperAdminRole(u.role) ? 'root' : (isMemberPortalRole(u.role) ? 'member' : u.role);
    return `
      <tr class="hover:bg-slate-50 ${st === 'retired' ? 'opacity-75 bg-slate-50/70' : ''}">
        <td class="py-3 px-5 font-mono text-blue-600 font-semibold whitespace-nowrap">${escHtml(u.staffId || '-')}</td>
        <td class="py-3 px-5">
          <div class="flex items-center gap-2.5">
            <img class="w-8 h-8 rounded-[12px] object-cover border border-slate-200 bg-white shrink-0" src="${escHtml(u.avatar || DEFAULT_AVATAR)}" alt=""/>
            <div>
              <div class="font-semibold text-slate-900">${escHtml(u.name)}</div>
              <div class="text-[10px] font-mono text-slate-500">@${escHtml(u.username)}${u.email ? ' • ' + escHtml(u.email) : ''}</div>
            </div>
          </div>
        </td>
        <td class="py-3 px-5"><span class="role-badge role-${escHtml(badgeRole)}">${escHtml((u.role || '').replace('_', ' ').toUpperCase())}</span></td>
        <td class="py-3 px-5 text-xs">
          <span class="font-mono font-semibold text-slate-800">${escHtml(u.branchId || 'HQ')}</span>
          ${u.designation ? `<div class="text-[10px] text-slate-500">${escHtml(u.designation)}</div>` : ''}
        </td>
        <td class="py-3 px-5 font-mono font-semibold text-slate-800">₹${Number(u.monthlySalary || 0).toLocaleString('en-IN')}</td>
        <td class="py-3 px-5"><span class="status-badge ${isInactive ? 'status-inactive' : 'status-active'}">${escHtml(st.toUpperCase())}</span></td>
        <td class="py-3 px-5 text-right space-x-1 whitespace-nowrap">
          <button onclick="openStaffProfileModal('${escHtml(u.id)}')" class="px-2.5 py-1 bg-blue-600 hover:bg-blue-700 text-white font-medium text-[11px] rounded-[12px]">Profile</button>
          ${(isRoot || (isTenantAdm && !rowLocked)) ? `<button onclick="resetUserPasswordPrompt('${escHtml(u.id)}')" class="px-2.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium text-[11px] rounded-[12px] border border-slate-200">Reset Pass</button>` : ''}
          ${isRoot ? `<button onclick="openIndividualNotificationModal('user', '${escHtml(u.id)}')" class="px-2.5 py-1 bg-indigo-50 text-indigo-700 font-medium text-[11px] rounded-[12px] border border-indigo-200" title="Send Notification">Notify</button>` : ''}
          ${showPayslip ? `<button onclick="openStaffInvoiceModal('${escHtml(u.id)}')" class="px-2.5 py-1 bg-slate-100 text-slate-700 font-medium text-[11px] rounded-[12px] border border-slate-200" title="Payslip">Payslip</button>` : ''}
          ${canChangeRoleOrStatus && !rowLocked && st !== 'retired' ? `<button onclick="changeUserRolePrompt('${escHtml(u.id)}')" class="px-2.5 py-1 bg-indigo-50 text-indigo-700 font-medium text-[11px] rounded-[12px] border border-indigo-200">Role</button>` : ''}
          ${!rowLocked && st !== 'retired' && canUserAccessModule('users', 'edit') ? `<button onclick="toggleUserDisabled('${escHtml(u.id)}')" class="px-2.5 py-1 bg-amber-50 text-amber-800 font-medium text-[11px] rounded-[12px] border border-amber-200">${st === 'disabled' ? 'Enable' : 'Disable'}</button>` : ''}
          ${canChangeRoleOrStatus && !rowLocked && st === 'retired' ? `<button onclick="reactivateUserAccount('${escHtml(u.id)}')" class="px-2.5 py-1 bg-emerald-600 text-white font-medium text-[11px] rounded-[12px]">Reactivate</button>` : ''}
          ${canChangeRoleOrStatus && !rowLocked && st !== 'retired' ? `<button onclick="retireUserAccount('${escHtml(u.id)}')" class="px-2.5 py-1 bg-amber-50 text-amber-800 font-medium text-[11px] rounded-[12px] border border-amber-200">Retire</button>` : ''}
          ${isRoot && !u.isSystemReserved && u.username !== 'root' ? `<button onclick="deleteUserAccount('${escHtml(u.id)}')" class="px-2.5 py-1 bg-red-600 text-white font-medium text-[11px] rounded-[12px]">Delete</button>` : ''}
        </td>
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
  if (scopeBadge) scopeBadge.textContent = isRoot ? 'Global All-Users Directory (Root)' : 'Tenant & Branch Scoped';
  if (scopeDesc) scopeDesc.textContent = isRoot ? 'Root backend control across all platform users, tenants, roles & password resets.' : 'Manage managers and staff accounts across your branches (Default Admin pinned at top).';

  const q = (document.getElementById('adm-users-search')?.value || '').toLowerCase().trim();
  const roleF = document.getElementById('adm-users-role-filter')?.value || 'all';

  const list = (appState.users || []).filter(u => {
    const un = String(u.username || '').toLowerCase();
    const ur = String(u.role || '').toLowerCase();
    if (!isRoot && (un === 'root' || ur === 'root' || ur === 'super_admin')) return false;
    if (roleF !== 'all' && ur !== roleF) return false;
    if (q) {
      const hay = `${u.name || ''} ${u.username || ''} ${u.staffId || ''} ${u.email || ''} ${u.branchId || ''}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  }).slice().sort((a, b) => {
    const aUn = String(a.username || '').toLowerCase();
    const bUn = String(b.username || '').toLowerCase();
    const aRank = aUn === 'admin' ? 0 : (aUn === 'root' ? 1 : 2);
    const bRank = bUn === 'admin' ? 0 : (bUn === 'root' ? 1 : 2);
    if (aRank !== bRank) return aRank - bRank;
    return 0;
  });

  if (list.length === 0) {
    tbody.innerHTML = renderEmptyStateRow(6, 'manage_accounts', 'No Users Found', 'No accounts match your filter criteria.');
    return;
  }

  tbody.innerHTML = list.map(u => {
    const st = String(u.status || 'active').toLowerCase();
    const isInactive = st === 'disabled' || st === 'retired';
    const unLow = String(u.username || '').toLowerCase();
    const isReserved = Boolean(u.isSystemReserved) || ['root', 'admin'].includes(unLow);
    const isAdminRow = ['admin', 'tenant_admin', 'root', 'super_admin'].includes(String(u.role || '').toLowerCase());
    const rowLocked = isReserved || (!isRoot && isAdminRow);
    const badgeRole = isSuperAdminRole(u.role) ? 'root' : (isMemberPortalRole(u.role) ? 'member' : u.role);
    const isStickyAdmin = unLow === 'admin';
    return `
      <tr class="${isStickyAdmin ? 'bg-amber-50/70 border-b-2 border-amber-200' : 'hover:bg-slate-50'} ${st === 'retired' ? 'opacity-75 bg-slate-50/70' : ''}">
        <td class="py-2.5 px-4 font-semibold">
          <div class="flex items-center gap-1.5">
            <span>${escHtml(u.name)}</span>
            ${isStickyAdmin ? `<span class="px-1.5 py-0.5 text-[9px] font-mono bg-amber-100 text-amber-800 border border-amber-300 rounded-[12px]">PRIMARY ADMIN</span>` : ''}
          </div>
          <div class="text-[10px] font-mono text-slate-400">@${escHtml(u.username)} • Last: ${u.lastLoginAt ? escHtml(u.lastLoginAt.slice(0, 16).replace('T', ' ')) : 'Never'}</div>
        </td>
        <td class="py-2.5 px-4 font-mono text-blue-600 font-semibold">${escHtml(u.staffId || '-')}</td>
        <td class="py-2.5 px-4"><span class="role-badge role-${escHtml(badgeRole)}">${escHtml((u.role || '').replace('_', ' ').toUpperCase())}</span></td>
        <td class="py-2.5 px-4 font-mono">${escHtml((u.branchIds || [u.branchId || 'HQ']).join(', '))}${isRoot && u.institutionId ? ` <span class="text-[10px] text-slate-400">(${escHtml(u.institutionId)})</span>` : ''}</td>
        <td class="py-2.5 px-4"><span class="status-badge ${isInactive ? 'status-inactive' : 'status-active'}">${escHtml(st.toUpperCase())}</span></td>
        <td class="py-2.5 px-4 text-right space-x-1 whitespace-nowrap">
          <button onclick="openStaffProfileModal('${escHtml(u.id)}')" class="px-2 py-1 bg-blue-50 text-blue-600 font-medium text-[10px] rounded-[12px]">Profile</button>
          ${isRoot ? `<button onclick="openIndividualNotificationModal('user', '${escHtml(u.id)}')" class="px-2 py-1 bg-indigo-50 text-indigo-700 font-medium text-[10px] rounded-[12px]">Notify</button>` : ''}
          ${(isRoot || (!rowLocked && canChangeRoleOrStatus)) ? `<button onclick="resetUserPasswordPrompt('${escHtml(u.id)}')" class="px-2 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium text-[10px] rounded-[12px]">Reset Login</button>` : ''}
          ${!rowLocked && st !== 'retired' ? `
            ${canChangeRoleOrStatus ? `<button onclick="changeUserRolePrompt('${escHtml(u.id)}')" class="px-2 py-1 bg-indigo-50 text-indigo-700 font-medium text-[10px] rounded-[12px]">Role</button>` : ''}
            <button onclick="toggleUserDisabled('${escHtml(u.id)}')" class="px-2 py-1 bg-amber-100 text-amber-800 font-medium text-[10px] rounded-[12px]">${st === 'disabled' ? 'Enable' : 'Disable'}</button>
            ${canChangeRoleOrStatus ? `<button onclick="retireUserAccount('${escHtml(u.id)}')" class="px-2 py-1 bg-slate-100 text-slate-700 font-medium text-[10px] rounded-[12px]">Retire</button>` : ''}
          ` : ''}
          ${!rowLocked && st === 'retired' && canChangeRoleOrStatus ? `<button onclick="reactivateUserAccount('${escHtml(u.id)}')" class="px-2 py-1 bg-emerald-600 text-white font-medium text-[10px] rounded-[12px]">Reactivate</button>` : ''}
          ${isRoot && !isReserved ? `<button onclick="deleteUserAccount('${escHtml(u.id)}')" class="px-2 py-1 bg-red-600 text-white font-medium text-[10px] rounded-[12px]">Delete</button>` : ''}
          ${rowLocked ? `<span class="text-[10px] font-mono text-slate-400 px-1">${isReserved ? 'Reserved' : 'Admin Locked'}</span>` : ''}
        </td>
      </tr>
    `;
  }).join('');
}
window.renderAdminUsersTable = renderAdminUsersTable;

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
    title: isRoot ? 'Reset Login / Password (Root)' : 'Reset Login / Password (Admin)',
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
    Array.from(roleSel.options).forEach(opt => {
      if (['tenant_admin', 'admin', 'root', 'super_admin'].includes(opt.value)) {
        opt.hidden = !isRoot;
        opt.disabled = !isRoot;
      }
    });
    if (!isRoot && ['tenant_admin', 'admin', 'root', 'super_admin'].includes(roleSel.value)) {
      roleSel.value = 'manager';
    }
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
  if (!isRoot && ['admin', 'tenant_admin', 'root', 'super_admin'].includes((u.role || '').toLowerCase())) {
    showLightbox({ title: 'Locked Role', message: 'Admin role accounts can only be modified by Root.', type: 'warning' });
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
  const res = await apiFetch('/api/staff/status', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ staffId: u.id, status: nextStatus }) });
  const data = await res.json();
  if (res.ok) { await loadDatabase(); renderManagerUsers(); renderAdminUsersTable(); showToast(`User ${u.username} ${nextStatus}.`); }
  else showLightbox({ title: 'Action Blocked', message: data.error || 'Unable to update user status.', type: 'error' });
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
  const res = await apiFetch('/api/staff/status', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ staffId: u.id, status: 'active' }) });
  const data = await res.json();
  if (res.ok) { await loadDatabase(); renderManagerUsers(); renderAdminUsersTable(); showToast(`Reactivated ${u.username}.`); }
  else showLightbox({ title: 'Action Blocked', message: data.error || 'Unable to reactivate account.', type: 'error' });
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
  const res = await apiFetch('/api/staff/status', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ staffId: u.id, status: 'retired' }) });
  const data = await res.json();
  if (res.ok) { await loadDatabase(); renderManagerUsers(); renderAdminUsersTable(); showToast(`Marked ${u.username} as retired.`); }
  else showLightbox({ title: 'Action Blocked', message: data.error || 'Unable to retire user.', type: 'error' });
};

window.deleteUserAccount = async function (userId) {
  const u = appState.users.find(x => String(x.id) === String(userId));
  if (!u) return;
  const isRoot = isSuperAdminRole(appState.userRole);
  if (!isRoot) {
    showLightbox({ title: 'Root Only Action', message: 'Permanent profile deletion is restricted strictly to Root Administrator. Use Disable or Retire instead.', type: 'warning' });
    return;
  }
  const ok = await showCustomConfirm({
    title: 'Permanently Delete Profile',
    message: `Permanently delete ${u.name} (@${u.username}) from the database? This cannot be undone.`,
    confirmText: 'Delete Permanently',
    type: 'warning'
  });
  if (!ok) return;
  const res = await apiFetch('/api/staff/delete', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ staffId: u.id }) });
  const data = await res.json();
  if (res.ok) { await loadDatabase(); renderManagerUsers(); renderAdminUsersTable(); showToast(`Deleted ${u.username}.`); }
  else showLightbox({ title: 'Delete Blocked', message: data.error || 'Unable to delete user.', type: 'error' });
};

window.changeUserRolePrompt = async function (userId) {
  const u = appState.users.find(x => String(x.id) === String(userId));
  if (!u) return;
  const isRoot = isSuperAdminRole(appState.userRole);
  if (!isRoot && !isTenantAdminRole(appState.userRole)) {
    showLightbox({ title: 'Restricted', message: 'Only Admin or Root can change staff roles.', type: 'warning' });
    return;
  }
  if (!isRoot && ['admin', 'tenant_admin', 'root', 'super_admin'].includes((u.role || '').toLowerCase())) {
    showLightbox({ title: 'Locked Role', message: 'Tenant Admin role is locked and can only be modified by Root.', type: 'warning' });
    return;
  }
  const roleOptions = isRoot
    ? ['tenant_admin', 'manager', 'branch_manager', 'receptionist', 'staff', 'viewer', 'member']
    : ['manager', 'branch_manager', 'receptionist', 'staff', 'viewer', 'member'];
  const resPrompt = await showCustomPrompt({
    title: 'Change Staff Role',
    message: `Update role for ${u.name} (@${u.username}):`,
    confirmText: 'Save Role',
    fields: [
      { name: 'role', label: 'Assigned Role', type: 'select', options: roleOptions, value: u.role }
    ]
  });
  if (!resPrompt || !resPrompt.role) return;
  const res = await apiFetch('/api/staff', {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ staffId: u.id, role: resPrompt.role })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    await loadDatabase();
    renderManagerUsers();
    renderAdminUsersTable();
    showToast(`Role updated to ${resPrompt.role}.`);
  } else {
    showLightbox({ title: 'Role Update Failed', message: data.error || 'Could not update role.', type: 'error' });
  }
};

window.openAddStaffModal = function () {
  const form = document.getElementById('add-staff-form');
  if (form) form.reset();
  const uname = document.getElementById('new-staff-username');
  if (uname) uname.dataset.manual = '';
  pushModalStack('add-staff-modal');
};
window.closeAddStaffModal = function () { closeSpecificModal('add-staff-modal'); };

window.openStaffProfileModal = function (staffId) {
  const staff = (appState.users || []).find(u => String(u.id) === String(staffId) || u.staffId === staffId);
  if (!staff) return;
  window.currentStaffProfileId = staff.id;
  document.getElementById('sp-header-photo').src = staff.avatar || DEFAULT_AVATAR;
  document.getElementById('sp-header-name').textContent = staff.name;
  document.getElementById('sp-header-role').textContent = staff.role.toUpperCase();
  document.getElementById('sp-header-id').textContent = staff.staffId || staff.username;
  document.getElementById('sp-overview-designation').textContent = staff.designation || 'Staff';
  document.getElementById('sp-overview-department').textContent = staff.department || 'Operations';
  document.getElementById('sp-overview-branch').textContent = staff.branchId || 'HQ';
  document.getElementById('sp-overview-joining').textContent = staff.joiningDate || 'N/A';
  document.getElementById('sp-overview-username').textContent = staff.username;
  document.getElementById('sp-overview-email').textContent = staff.email || '';
  document.getElementById('sp-overview-phone').textContent = staff.phone || '';
  document.getElementById('sp-overview-salary').textContent = `₹${Number(staff.monthlySalary || 0).toLocaleString('en-IN')}`;

  const hist = (appState.staffSalaries || []).filter(s => s.staffId === staff.staffId);
  document.getElementById('sp-salary-table-body').innerHTML = hist.length === 0 ? `<tr><td colspan="6" class="py-4 text-center text-slate-400">No salary disbursements.</td></tr>` :
    hist.map(s => `<tr><td class="py-2 px-4 font-mono font-bold">${escHtml(s.invoiceId || s.id)}</td><td class="py-2 px-4">${escHtml(s.month)}</td><td class="py-2 px-4 font-mono font-bold text-emerald-700">₹${Number(s.paidAmount || 0).toLocaleString('en-IN')}</td><td class="py-2 px-4">${escHtml(s.paymentMethod)}</td><td class="py-2 px-4 font-mono">${escHtml(s.paymentDate)}</td><td class="py-2 px-4 text-right"><span class="status-badge status-paid">PAID</span></td></tr>`).join('');

  document.querySelectorAll('#staff-profile-modal .sp-tab-btn').forEach(btn => {
    btn.onclick = () => {
      const target = btn.getAttribute('data-sp-tab');
      document.querySelectorAll('#staff-profile-modal .sp-tab-btn').forEach(b => b.className = b === btn ? 'sp-tab-btn px-4 py-3 border-b-2 border-blue-600 text-blue-600 font-bold' : 'sp-tab-btn px-4 py-3 border-b-2 border-transparent text-slate-600 font-bold');
      document.querySelectorAll('#staff-profile-modal .sp-tab-content').forEach(c => c.classList.toggle('hidden', c.id !== `sp-tab-content-${target}`));
    };
  });
  document.getElementById('close-sp-modal').onclick = () => closeSpecificModal('staff-profile-modal');
  pushModalStack('staff-profile-modal');
};
window.closeStaffProfileModal = () => closeSpecificModal('staff-profile-modal');

window.openStaffInvoiceModal = function (userId) {
  if (isSuperAdminRole(appState.userRole) || isTenantAdminRole(appState.userRole)) {
    showLightbox({ title: 'Feature Disabled', message: 'Payslips generation is disabled for Admin and Root accounts.', type: 'warning' });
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
const RBAC_MODULES = ['dashboard', 'branches', 'users', 'rbac', 'students', 'attendance', 'schedules', 'idcards', 'applications', 'exams', 'financials', 'expenses', 'ledger', 'communications', 'workflows', 'support', 'reports', 'audit_logs', 'settings'];
const RBAC_ROLES = ['admin', 'tenant_admin', 'manager', 'branch_manager', 'receptionist', 'staff', 'viewer', 'member'];
const RBAC_ACTIONS = ['view', 'create', 'edit', 'delete', 'approve', 'export', 'manage', 'configure'];

const RBAC_ROLE_LABELS = {
  admin: 'Default Admin',
  tenant_admin: 'Tenant Admin',
  manager: 'Manager',
  branch_manager: 'Branch Manager',
  receptionist: 'Receptionist',
  staff: 'Staff Member',
  viewer: 'Viewer',
  member: 'Candidate / Member Portal'
};

const RBAC_PERMISSION_GROUPS = [
  {
    group: 'Student & Candidate Management',
    icon: 'school',
    items: [
      { mod: 'students', act: 'view', label: 'View Student Directory' },
      { mod: 'students', act: 'create', label: 'Create New Admissions' },
      { mod: 'students', act: 'edit', label: 'Edit Student Information' },
      { mod: 'students', act: 'delete', label: 'Delete Student Records' },
      { mod: 'students', act: 'manage', label: 'Manage Student Records' },
      { mod: 'students', act: 'export', label: 'Export Student Directory' },
      { mod: 'idcards', act: 'view', label: 'View ID Cards' },
      { mod: 'idcards', act: 'create', label: 'Generate ID Cards' }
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
      { mod: 'schedules', act: 'manage', label: 'Manage Training Calendar Slots' }
    ]
  },
  {
    group: 'Application Console & Examinations',
    icon: 'folder_copy',
    items: [
      { mod: 'applications', act: 'view', label: 'View Admission Applications' },
      { mod: 'applications', act: 'create', label: 'Create Custom Applications' },
      { mod: 'applications', act: 'approve', label: 'Approve Admission Applications' },
      { mod: 'applications', act: 'manage', label: 'Manage Application Console' },
      { mod: 'applications', act: 'configure', label: 'Configure Dynamic Application Links' },
      { mod: 'exams', act: 'view', label: 'View Belt Exam Applications' },
      { mod: 'exams', act: 'approve', label: 'Approve Belt Exam Promotions' },
      { mod: 'exams', act: 'configure', label: 'Manage Exam Configuration' }
    ]
  },
  {
    group: 'Branches, Staff & RBAC Governance',
    icon: 'verified_user',
    items: [
      { mod: 'branches', act: 'view', label: 'View Branch Directory' },
      { mod: 'branches', act: 'create', label: 'Create New Branches' },
      { mod: 'branches', act: 'edit', label: 'Edit Branch Details' },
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
      { mod: 'financials', act: 'create', label: 'Record Fee Payments' },
      { mod: 'financials', act: 'manage', label: 'Manage Financial Records' },
      { mod: 'financials', act: 'export', label: 'Export Financial Records' },
      { mod: 'expenses', act: 'view', label: 'View Expenses & Vendors' },
      { mod: 'expenses', act: 'create', label: 'Submit Expense Requests' },
      { mod: 'expenses', act: 'approve', label: 'Approve Operational Expenses' },
      { mod: 'ledger', act: 'view', label: 'View Financial Ledger' },
      { mod: 'reports', act: 'view', label: 'View Financial Reports' },
      { mod: 'reports', act: 'export', label: 'Export Financial Reports' }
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
      { mod: 'settings', act: 'view', label: 'View Tenant Configuration' },
      { mod: 'settings', act: 'configure', label: 'Manage Email Configuration' },
      { mod: 'workflows', act: 'view', label: 'View Workflow Automations' },
      { mod: 'workflows', act: 'manage', label: 'Run Workflow Automations' },
      { mod: 'workflows', act: 'configure', label: 'Configure Workflow Rules' },
      { mod: 'support', act: 'view', label: 'View Support Tickets' },
      { mod: 'support', act: 'create', label: 'Create Support Tickets' },
      { mod: 'support', act: 'edit', label: 'Respond & Update Tickets' },
      { mod: 'support', act: 'manage', label: 'Manage All Support Tickets' },
      { mod: 'audit_logs', act: 'view', label: 'View System Audit Logs' },
      { mod: 'audit_logs', act: 'export', label: 'Manage System Audit Logs' }
    ]
  }
];

function getDefaultRbacRoleForEditor() {
  const isRoot = isSuperAdminRole(appState.userRole);
  if (!appState._activeRbacRole) {
    appState._activeRbacRole = isRoot ? 'admin' : 'manager';
  }
  if (!isRoot && ['admin', 'tenant_admin'].includes(appState._activeRbacRole)) {
    appState._activeRbacRole = 'manager';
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

async function loadRbacPolicyPage() {
  const res = await apiFetch('/api/rbac-policy');
  const data = await res.json().catch(() => ({}));
  if (res.ok && data.success) {
    appState.rbacGlobal = data.globalMatrix || {};
    appState.rbacEffective = data.effectiveMatrix || {};
    appState._rbacUserOverrides = data.userOverrides || [];
  }
  renderRbacPolicyMatrix();
}

function renderRbacPolicyMatrix() {
  const listEl = document.getElementById('rbac-full-permissions-list');
  if (!listEl) return;
  const isRoot = isSuperAdminRole(appState.userRole);
  const matrix = Object.keys(appState.rbacEffective || {}).length ? appState.rbacEffective : (appState.config.rbac_granular_matrix || {});
  const globalCeiling = appState.rbacGlobal || matrix;

  const badge = document.getElementById('rbac-scope-badge');
  if (badge) badge.textContent = isRoot ? 'Root Global Policy' : `Tenant Policy (${appState.activeInstitutionId})`;

  const editableRoles = RBAC_ROLES.filter(r => isRoot || (r !== 'admin' && r !== 'tenant_admin'));
  const activeRole = editableRoles.includes(getDefaultRbacRoleForEditor()) ? getDefaultRbacRoleForEditor() : editableRoles[0];
  appState._activeRbacRole = activeRole;

  const roleSelect = document.getElementById('rbac-active-role-select');
  if (roleSelect) {
    roleSelect.innerHTML = editableRoles.map(r => `<option value="${escHtml(r)}" ${r === activeRole ? 'selected' : ''}>${escHtml(RBAC_ROLE_LABELS[r] || r)}</option>`).join('');
  }
  const roleTabs = document.getElementById('rbac-role-selector-tabs');
  if (roleTabs) {
    roleTabs.innerHTML = editableRoles.map(r => `
      <button type="button" onclick="selectRbacRole('${escHtml(r)}')" class="px-3 py-1.5 rounded-lg text-xs font-semibold transition border ${r === activeRole ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-100'}">
        ${escHtml(RBAC_ROLE_LABELS[r] || r)}
      </button>
    `).join('');
  }

  const summaryEl = document.getElementById('rbac-summary-cards');
  if (summaryEl) {
    let totalGrants = 0;
    Object.values(matrix[activeRole] || {}).forEach(arr => { if (Array.isArray(arr)) totalGrants += arr.length; });
    summaryEl.innerHTML = `
      <div class="p-3.5 bg-slate-50 border border-slate-200 rounded-xl"><div class="text-[10px] font-semibold text-slate-500 uppercase">Selected Role</div><strong class="text-base text-slate-900">${escHtml(RBAC_ROLE_LABELS[activeRole] || activeRole)}</strong></div>
      <div class="p-3.5 bg-emerald-50 border border-emerald-200 rounded-xl"><div class="text-[10px] font-semibold text-emerald-700 uppercase">Active Role Grants</div><strong class="text-base text-emerald-900">${totalGrants} Permissions</strong></div>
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
              onclick="toggleRbacPermissionPill(this, 'role', '${escHtml(activeRole)}', '${escHtml(it.mod)}', '${escHtml(it.act)}')"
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

window.toggleRbacPermissionPill = async function (btnEl, scopeType, targetKey, mod, act) {
  const wasEnabled = btnEl.classList.contains('is-enabled');
  const nextEnabled = !wasEnabled;

  // Immediate optimistic visual update
  btnEl.classList.toggle('is-enabled', nextEnabled);
  const iconEl = btnEl.querySelector('.material-symbols-outlined');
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
      renderRbacPolicyMatrix();
    } else {
      // Revert optimistic state on backend rejection
      btnEl.classList.toggle('is-enabled', wasEnabled);
      if (iconEl) iconEl.textContent = wasEnabled ? 'check_circle' : 'radio_button_unchecked';
      showLightbox({ title: 'Permission Update Failed', message: data.error || 'Unable to save permission change.', type: 'error' });
    }
  } catch (err) {
    btnEl.classList.toggle('is-enabled', wasEnabled);
    if (iconEl) iconEl.textContent = wasEnabled ? 'check_circle' : 'radio_button_unchecked';
    showToast('Network error updating RBAC permission.');
  }
};

window.saveRbacPolicy = async function () {
  showToast('Role permissions are saved automatically on click.');
};

function renderAdminStudentsTable() {
  const tbody = document.getElementById('admin-students-table-body');
  if (!tbody) return;
  const students = appState.students || [];
  if (students.length === 0) { tbody.innerHTML = renderEmptyStateRow(5, 'groups', 'No Students', 'Register students to populate the root roster.'); return; }
  tbody.innerHTML = students.map(s => `
    <tr class="hover:bg-slate-50">
      <td class="py-2.5 px-4 font-mono font-bold text-red-600">${escHtml(s.studentId)}</td>
      <td class="py-2.5 px-4 font-bold">${escHtml(s.name)} <div class="text-[10px] text-slate-400">${escHtml(s.phone || '')}</div></td>
      <td class="py-2.5 px-4"><span class="belt-badge ${getBeltClass(s.belt)}">${escHtml(s.belt)}</span></td>
      <td class="py-2.5 px-4"><span class="status-badge ${s.accountStatus === 'inactive' ? 'status-inactive' : 'status-active'}">${escHtml(s.accountStatus || 'active')}</span></td>
      <td class="py-2.5 px-4 text-right space-x-1">
        <button onclick="openStudentDetailsModal('${escHtml(s.id)}')" class="px-2 py-1 bg-slate-900 text-white text-[10px] font-bold rounded-full">Details</button>
        <button onclick="openEditStudentModal('${escHtml(s.id)}')" class="px-2 py-1 bg-amber-600 text-white text-[10px] font-bold rounded-full">Edit</button>
        <button onclick="deleteStudent('${escHtml(s.id)}')" class="px-2 py-1 bg-red-50 text-red-600 text-[10px] font-bold rounded-full">Delete</button>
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

function setupWhatsAppConfigHandler() {
  document.getElementById('whatsapp-config-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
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
        apiBaseUrl: document.getElementById('wa-api-base-url')?.value.trim() || '',
        messageSignature: document.getElementById('wa-signature')?.value.trim() || '',
        consentRequired: document.getElementById('wa-consent-required')?.checked ?? true,
        status: document.getElementById('wa-status').value
      })
    });
    const data = await res.json();
    if (res.ok && data.success) { showToast(data.message); loadWhatsAppConfig(); }
    else showToast(data.error || 'Error saving WhatsApp config.');
  });
}

window.onWhatsAppProviderChange = function (provider) {
  const isRoot = isSuperAdminRole(appState.userRole);
  const isQr = !isRoot && provider === 'whatsapp_web_experimental';
  const isMeta = provider === 'meta_cloud_api';
  document.getElementById('wa-qr-pairing-panel')?.classList.toggle('hidden', !isQr);
  document.getElementById('wa-field-sender-name')?.classList.toggle('hidden', isQr);
  document.getElementById('wa-field-sender-phone')?.classList.toggle('hidden', isQr);
  document.getElementById('wa-field-phone-id')?.classList.toggle('hidden', !isMeta);
  document.getElementById('wa-field-waba-id')?.classList.toggle('hidden', !isMeta);
  document.getElementById('wa-field-api-token')?.classList.toggle('hidden', isQr);
  document.getElementById('wa-field-signature')?.classList.toggle('hidden', isQr);
  document.getElementById('wa-field-consent')?.classList.toggle('hidden', isQr);
  document.getElementById('wa-field-api-base-url')?.classList.toggle('hidden', isMeta || isQr);
};

function renderWhatsAppProviderCards(selectedId) {
  const compEl = document.getElementById('wa-providers-comparison');
  const isRoot = isSuperAdminRole(appState.userRole);
  const rawList = appState._waProviders || [];
  // Remove QR provider completely from Root role (Root configures Business APIs only)
  const list = isRoot ? rawList.filter(p => p.id !== 'whatsapp_web_experimental') : rawList;
  if (!compEl || !Array.isArray(list) || list.length === 0) return;
  compEl.innerHTML = list.map(p => {
    const isSelected = p.id === selectedId;
    const baseStyle = isSelected
      ? 'bg-white border-2 border-red-600 ring-2 ring-red-500/20 shadow-sm'
      : (p.recommended ? 'bg-emerald-50/70 border border-emerald-200 hover:border-emerald-400' : 'bg-amber-50/70 border border-amber-200 hover:border-amber-400');
    return `
      <button type="button" onclick="selectWhatsAppProvider('${escHtml(p.id)}')"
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
  if (isSuperAdminRole(appState.userRole) && providerId === 'whatsapp_web_experimental') {
    providerId = 'meta_cloud_api';
  }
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
  const isRoot = isSuperAdminRole(appState.userRole);
  let activeProvider = (data.config && data.config.provider) ? data.config.provider : (document.getElementById('wa-provider')?.value || 'meta_cloud_api');
  if (isRoot && activeProvider === 'whatsapp_web_experimental') activeProvider = 'meta_cloud_api';
  renderWhatsAppProviderCards(activeProvider);
  if (res.ok && data.config) {
    const c = data.config;
    document.getElementById('wa-provider').value = c.provider || 'meta_cloud_api';
    if (document.getElementById('wa-sender-name')) document.getElementById('wa-sender-name').value = c.senderName || '';
    document.getElementById('wa-phone-id').value = c.phoneNumberId || '';
    document.getElementById('wa-waba-id').value = c.businessAccountId || '';
    document.getElementById('wa-api-token').value = c.apiToken || '';
    if (document.getElementById('wa-api-base-url')) document.getElementById('wa-api-base-url').value = c.apiBaseUrl || '';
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
    const qrInfo = document.getElementById('wa-qr-connected-info');
    if (qrInfo) {
      const showConnected = c.provider === 'whatsapp_web_experimental' && c.connectionStatus === 'connected';
      qrInfo.classList.toggle('hidden', !showConnected);
      if (showConnected) {
        const devEl = document.getElementById('wa-qr-device-name');
        const accEl = document.getElementById('wa-qr-account-name');
        const phEl = document.getElementById('wa-qr-account-phone');
        if (devEl) devEl.textContent = c.connectedDevice || 'WhatsApp Web Device';
        if (accEl) accEl.textContent = c.connectedAccount || c.senderName || 'Linked Account';
        if (phEl) phEl.textContent = c.connectedPhone || c.senderPhone || '-';
      }
    }
  }
  const logsRes = await apiFetch('/api/whatsapp/logs');
  const lData = await logsRes.json().catch(() => ({}));
  const tbody = document.getElementById('whatsapp-logs-table-body');
  if (tbody) {
    const logs = lData.logs || [];
    tbody.innerHTML = logs.length === 0 ? `<tr><td colspan="5" class="py-4 text-center text-slate-400">No WhatsApp messages logged yet.</td></tr>` :
      logs.map(l => `<tr><td class="py-2 px-4 font-mono text-[10px]">${escHtml(l.createdAt)}</td><td class="py-2 px-4">${escHtml(l.recipientName)} (${escHtml(l.recipientPhone)})</td><td class="py-2 px-4">${escHtml(l.category)}</td><td class="py-2 px-4 truncate max-w-xs">${escHtml(l.messageText)}</td><td class="py-2 px-4"><span class="status-badge status-${escHtml(l.status)}">${escHtml(l.status)}</span></td></tr>`).join('');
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
  if (isSuperAdminRole(appState.userRole)) {
    showLightbox({ title: 'Restricted Action', message: 'WhatsApp QR pairing is disabled for Root; configure Business APIs only.', type: 'warning' });
    return;
  }
  const provEl = document.getElementById('wa-provider');
  if (provEl) provEl.value = 'whatsapp_web_experimental';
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
      provider: 'whatsapp_web_experimental',
      apiBaseUrl: document.getElementById('wa-api-base-url')?.value.trim() || '',
      apiToken: document.getElementById('wa-api-token')?.value.trim() || ''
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
      } else if (typeof QRCode !== 'undefined') {
        const url = await QRCode.toDataURL(data.qrData, { width: 208 });
        box.innerHTML = `<img src="${url}" class="w-52 h-52 border border-slate-200 rounded-[12px] bg-white p-1" alt="WhatsApp QR"/><p class="text-[11px] font-semibold text-slate-700 text-center">${escHtml(data.message || '')}</p>`;
      } else {
        box.innerHTML = `<p class="text-xs text-red-600 font-medium">QR library unavailable; paste raw payload or check CDN connectivity.</p>`;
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
    showLightbox({ title: 'QR Pairing Unavailable', message: data.error || 'Could not obtain QR from WhatsApp Web bridge.', type: 'warning' });
  }
};

window.disconnectWhatsApp = async function () {
  const ok = await showCustomConfirm({ title: 'Disconnect WhatsApp', message: 'Disconnect the active WhatsApp channel for this tenant?', confirmText: 'Disconnect', type: 'warning' });
  if (!ok) return;
  stopWhatsAppQrPolling();
  document.getElementById('wa-qr-display-box')?.classList.add('hidden');
  document.getElementById('wa-qr-bridge-hint')?.classList.add('hidden');
  const res = await apiFetch('/api/whatsapp/disconnect', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({}) });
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
      apiBaseUrl: document.getElementById('wa-api-base-url')?.value.trim() || '',
      apiToken: document.getElementById('wa-api-token').value.trim()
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
      renderVersionsSection();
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
    list.map(t => `<tr class="hover:bg-slate-50"><td class="py-2.5 px-4 font-semibold">${escHtml(t.name)} <div class="text-[10px] font-mono text-slate-400">${escHtml(t.code)}</div></td><td class="py-2.5 px-4 uppercase font-semibold text-[10px]">${escHtml(t.channel)}</td><td class="py-2.5 px-4 truncate max-w-xs text-slate-600">${escHtml(t.whatsappBodyText)}</td><td class="py-2.5 px-4"><span class="status-badge ${String(t.isActive) !== '0' ? 'status-active' : 'status-inactive'}">${String(t.isActive) !== '0' ? 'active' : 'inactive'}</span></td><td class="py-2.5 px-4 text-right"><button type="button" onclick="openTemplateEditorModal('${escHtml(t.code)}')" class="px-2.5 py-1 bg-indigo-50 text-indigo-700 font-semibold text-[10px] rounded-lg">Edit</button></td></tr>`).join('');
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
    return `<button type="button" onclick="insertNotificationDynamicTag('${escHtml(token)}', '${escHtml(targetTextareaId || '')}')" class="px-2 py-0.5 bg-white hover:bg-indigo-100 text-indigo-700 border border-indigo-200 rounded-[12px] font-mono text-[10px] font-medium transition">${escHtml(token)}</button>`;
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
          <td class="py-2 px-4 text-right">${(n.whatsappStatus === 'failed' || n.emailStatus === 'failed') ? `<button onclick="retryNotification('${escHtml(n.id)}')" class="px-2 py-1 bg-blue-50 text-blue-700 font-bold text-[10px] rounded-lg">Retry</button>` : ''}</td>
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
          <td class="py-2.5 px-4 text-right space-x-1">
            <button onclick="toggleWorkflowActive('${escHtml(w.id)}')" class="px-2 py-1 bg-amber-50 text-amber-800 font-bold text-[10px] rounded-lg">${String(w.isActive) !== '0' ? 'Pause' : 'Activate'}</button>
            <button onclick="deleteWorkflow('${escHtml(w.id)}')" class="px-2 py-1 bg-red-50 text-red-600 font-bold text-[10px] rounded-lg">Delete</button>
          </td>
        </tr>
      `).join('');
  }
  const ltbody = document.getElementById('workflow-logs-table-body');
  if (ltbody) {
    const logs = appState.workflowLogs || [];
    ltbody.innerHTML = logs.length === 0 ? `<tr><td colspan="4" class="py-4 text-center text-slate-400">No workflow executions yet.</td></tr>` :
      logs.map(l => `<tr><td class="py-2 px-3 font-mono text-[10px]">${escHtml(l.executedAt)}</td><td class="py-2 px-3 font-mono text-[11px]">${escHtml(l.triggerEvent)}</td><td class="py-2 px-3"><span class="status-badge status-${escHtml(l.status)}">${escHtml(l.status)}</span></td><td class="py-2 px-3 text-[11px]">${escHtml(l.details)}</td></tr>`).join('');
  }
}

window.toggleWorkflowActive = async function (id) {
  const w = (appState.automationWorkflows || []).find(x => String(x.id) === String(id));
  if (!w) return;
  const nextActive = String(w.isActive) === '0';
  const ok = await showCustomConfirm({
    title: nextActive ? 'Enable Workflow Automation' : 'Disable Workflow Automation',
    message: `Are you sure you want to ${nextActive ? 'enable' : 'pause'} workflow "${w.name || w.id}"?`,
    confirmText: nextActive ? 'Enable' : 'Pause',
    type: nextActive ? 'info' : 'warning'
  });
  if (!ok) return;
  await apiFetch('/api/workflows', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ ...w, isActive: nextActive })
  });
  await loadDatabase();
  renderWorkflowsSection();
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
  const parts = String(currentVer || '1.4.6').replace(/^v/i, '').trim().split('.').map(n => parseInt(n, 10) || 0);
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
  const cur = String(data.currentVersion || appState.config.appVersion || '1.4.6').replace(/^v/i, '');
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
      <td class="py-2.5 px-4 text-right space-x-1">
        <button onclick="openEmailPreviewModal('${escHtml(l.id)}')" class="px-2 py-1 bg-slate-100 font-bold text-[10px] rounded-full">Preview</button>
        ${l.status === 'failed' ? `<button onclick="retryFailedEmail('${escHtml(l.id)}')" class="px-2 py-1 bg-blue-50 text-blue-700 font-bold text-[10px] rounded-full">Retry</button>` : ''}
      </td>
    </tr>
  `).join('');
};

window.openEmailPreviewModal = function (logId) {
  const log = allAdminEmailLogs.find(l => l.id === logId);
  if (!log) return;
  document.getElementById('email-preview-subject-header').textContent = log.subject || '';
  document.getElementById('email-preview-meta-info').textContent = `To: ${log.targetEmail} • Status: ${log.status}`;
  document.getElementById('email-preview-container').innerHTML = `<div class="bg-white p-6 rounded-3xl border border-slate-200 w-full max-w-lg text-xs">${log.contentHtml || ''}</div>`;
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
    ['students', 'Student Directory', 'groups', 'Tenant & active branch scoped student roster'],
    ['staff', 'Staff Directory', 'badge', 'Branch-scoped non-reserved staff accounts'],
    ['attendance', 'Student Attendance', 'fact_check', 'Daily check-ins and absence records'],
    ['staff_attendance', 'Staff Attendance', 'schedule', 'Instructor & executive attendance logs'],
    ['admissions', 'Admission Applications', 'how_to_reg', 'Submitted candidate admission applications'],
    ['belt_exams', 'Belt Exam Applications', 'military_tech', 'Grading candidate applications and statuses'],
    ['financials', 'Fee Invoices', 'payments', 'Student fee invoices and receipts'],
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
      <td class="py-2.5 px-4 text-right whitespace-nowrap space-x-1.5">
        <button type="button" onclick="exportDataset('${key}', 'csv')" class="px-2.5 py-1 bg-white border border-slate-200 hover:bg-slate-100 font-semibold text-[11px] rounded-lg">CSV</button>
        <button type="button" onclick="exportDataset('${key}', 'excel')" class="px-2.5 py-1 bg-white border border-slate-200 hover:bg-slate-100 font-semibold text-[11px] rounded-lg">Excel</button>
        <button type="button" onclick="exportDataset('${key}', 'pdf')" class="px-2.5 py-1 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-[11px] rounded-lg">PDF</button>
      </td>
    </tr>
  `).join('');
}

const SYSTEM_LOG_TABS = [
  { key: 'overview', label: 'Overview' },
  { key: 'user_activity', label: 'User Activity' },
  { key: 'auth_login', label: 'Authentication & Login' },
  { key: 'student_activity', label: 'Student Activity' },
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
    const visibleUsers = (appState.users || []).filter(u => isRoot || !['root', 'super_admin'].includes(String(u.role || '').toLowerCase()));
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
    iSel.innerHTML = `<option value="">Active Tenant Only</option><option value="all">All Tenants (Root View)</option>` +
      (appState.institutions || []).map(i => `<option value="${escHtml(i.id)}">${escHtml(i.name)} (${escHtml(i.code)})</option>`).join('');
    if (cur) iSel.value = cur;
  }

  const hintEl = document.getElementById('logs-isolation-hint');
  if (hintEl) {
    hintEl.textContent = isRoot
      ? 'Platform Root View: includes private core administrative logs across tenants.'
      : 'Tenant-Isolated Logs: showing events strictly within your assigned organization (Root logs remain private).';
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
    const stBadge = l.status === 'failed' ? 'status-failed' : (l.status === 'pending' ? 'status-pending' : 'status-active');
    return `
      <tr class="hover:bg-slate-50">
        <td class="py-2 px-3 font-mono text-[10px] text-slate-500 whitespace-nowrap">${escHtml(l.timestamp)}</td>
        <td class="py-2 px-3 font-semibold">${escHtml(l.actor)} <span class="text-[10px] font-mono text-slate-400">(${escHtml(l.branchId || 'HQ')})</span></td>
        <td class="py-2 px-3 font-mono text-[10px] text-slate-700">${escHtml(l.category)}</td>
        <td class="py-2 px-3 text-slate-800">${escHtml(l.summary)}</td>
        <td class="py-2 px-3"><span class="status-badge ${stBadge}">${escHtml(l.status || 'success')}</span></td>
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
  showLightbox({
    title: `${item.category} (${String(item.status || '').toUpperCase()})`,
    message: `${item.summary}\n\nActor: ${item.actor} (${item.actorRole}) • Branch: ${item.branchId} • Time: ${item.timestamp}\nDetails: ${item.details || '{}'}`,
    type: item.status === 'failed' ? 'warning' : 'info'
  });
};

window.saveLogRetentionPolicy = async function (pruneNow = false) {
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
    a.download = `OxyFit_SystemLogs_${active}_${getTodayDateStr()}.${format === 'excel' ? 'xls' : format}`;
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
    showLightbox({ title: 'Restricted Action', message: 'Sending direct notifications to portal users is restricted to Root Administrator.', type: 'warning' });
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
  if (metaEl) metaEl.textContent = targetType === 'student' ? `${item.studentId || ''} • Branch: ${item.branchId || 'HQ'}` : `@${item.username || ''} • Role: ${item.role || 'staff'}`;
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
          <div class="text-[10px] text-slate-400 font-mono">${escHtml(n.createdAt)} • Branch: ${escHtml(n.branchId || 'HQ')}</div>
        </div>
        <div class="flex items-center gap-1.5 shrink-0">
          <button type="button" onclick="toggleNotificationRead('${escHtml(n.id)}', ${isUnread ? 'true' : 'false'})" class="px-2.5 py-1 bg-white border border-slate-200 hover:bg-slate-100 rounded-lg text-[10px] font-semibold">
            ${isUnread ? 'Mark Read' : 'Mark Unread'}
          </button>
          ${(n.whatsappStatus === 'failed' || n.emailStatus === 'failed') ? `<button type="button" onclick="retryNotification('${escHtml(n.id)}').then(() => loadGlobalNotificationsHistory())" class="px-2.5 py-1 bg-blue-50 text-blue-700 rounded-lg text-[10px] font-semibold">Retry</button>` : ''}
        </div>
      </div>
    `;
  }).join('');
};

window.toggleNotificationRead = async function (id, markAsRead) {
  await apiFetch('/api/notifications/mark-read', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ id, isRead: Boolean(markAsRead) })
  });
  loadGlobalNotificationsHistory();
};

window.markAllNotificationsRead = async function () {
  await apiFetch('/api/notifications/mark-read', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ markAll: true })
  });
  (appState.notifications || []).forEach(n => n.isRead = 1);
  (appState.activityLogs || []).forEach(l => l.isRead = true);
  loadGlobalNotificationsHistory();
  showToast('All notifications marked as read.');
};

window.onIndividualEventPresetChange = function () {
  const ev = document.getElementById('ind-notif-event')?.value || 'announcement';
  const msgEl = document.getElementById('ind-notif-message');
  if (!msgEl) return;
  const defaults = {
    fee_overdue: 'Friendly reminder: please clear your pending tuition fee balance at the earliest.',
    admission_approved: 'Congratulations! Your admission application status has been updated to APPROVED.',
    attendance_absent: 'Attendance update: you were marked absent in today’s session.',
    exam_notification: 'Reminder: Upcoming Belt Examination schedule is published.',
    announcement: ''
  };
  if (!msgEl.value.trim() || Object.values(defaults).includes(msgEl.value.trim())) {
    msgEl.value = defaults[ev] || '';
  }
};

// ==========================================
// FORMS, STUDENT REGISTRATION, PAYMENTS & EMAILS
// ==========================================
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

function setupFormsAndCalculators() {
  document.querySelectorAll('.open-add-student-modal').forEach(b => b.addEventListener('click', () => pushModalStack('add-student-modal')));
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
    const plan = parseInt(planSel?.value || 2500, 10);
    const disc = Math.min(plan, Math.max(0, parseInt(discIn?.value || 0, 10) || 0));
    const reg = parseInt(appState.config.regFee || 1000, 10);
    const unif = unifChk?.checked ? parseInt(appState.config.uniformFee || 2500, 10) : 0;
    document.getElementById('calc-reg-display').textContent = `₹${reg.toLocaleString('en-IN')}`;
    document.getElementById('calc-orig').textContent = `₹${plan.toLocaleString('en-IN')}`;
    document.getElementById('calc-disc').textContent = `- ₹${disc.toLocaleString('en-IN')}`;
    document.getElementById('calc-final').textContent = `₹${(plan + reg + unif - disc).toLocaleString('en-IN')}`;
  };
  planSel?.addEventListener('change', updateRegCalc);
  discIn?.addEventListener('input', updateRegCalc);
  unifChk?.addEventListener('change', updateRegCalc);

  document.getElementById('add-student-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const branchId = document.getElementById('new-student-branch').value;
    if (!branchId) { showLightbox({ title: 'Branch Required', message: 'Please select a branch.', type: 'warning' }); return; }
    const emailVal = document.getElementById('new-student-contact-email').value.trim();
    if (emailVal && !isValidEmailAddress(emailVal)) {
      showLightbox({ title: 'Invalid Email', message: 'Please enter a valid email address.', type: 'warning' });
      return;
    }
    const plan = parseInt(planSel?.value || 2500, 10);
    const disc = Math.max(0, parseInt(discIn?.value || 0, 10) || 0);
    const reg = parseInt(appState.config.regFee || 1000, 10);
    const unif = unifChk?.checked ? parseInt(appState.config.uniformFee || 2500, 10) : 0;
    const total = plan + reg + unif - disc;

    const res = await apiFetch('/api/students', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        branchId,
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
        monthlyFee: plan,
        origAmount: plan + reg + unif,
        discount: disc,
        initialFeePaid: total
      })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      closeSpecificModal('add-student-modal');
      e.target.reset();
      currentPhotoBase64 = '';
      await loadDatabase();
      await renderAllViews();
      showLightbox({ title: 'Student Registered', message: data.message, type: 'success' });
    } else {
      showLightbox({ title: 'Error', message: data.error || 'Registration failed.', type: 'error' });
    }
  });

  document.getElementById('edit-student-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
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
        belt: document.getElementById('edit-student-belt').value,
        phone: document.getElementById('edit-student-phone').value.trim(),
        email: editEmail,
        emergName: document.getElementById('edit-student-emerg-name').value.trim(),
        emergPhone: document.getElementById('edit-student-emerg-phone').value.trim(),
        address: document.getElementById('edit-student-address').value.trim(),
        city: document.getElementById('edit-student-city').value.trim(),
        state: document.getElementById('edit-student-state').value.trim(),
        pincode: document.getElementById('edit-student-pincode').value.trim(),
        monthlyFee: parseFloat(document.getElementById('edit-student-monthly-fee').value || 2500),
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
      showToast('Student profile updated.');
    } else {
      showLightbox({ title: 'Update Failed', message: data.error || 'Could not update student profile.', type: 'error' });
    }
  });

  const payOrig = document.getElementById('pay-orig-amount');
  const payDisc = document.getElementById('pay-discount-amount');
  const updatePayCalc = () => {
    const o = Math.max(0, parseFloat(payOrig?.value || 0));
    const d = Math.min(o, Math.max(0, parseFloat(payDisc?.value || 0)));
    document.getElementById('pay-final-amount').textContent = `₹${(o - d).toLocaleString('en-IN')}`;
  };
  payOrig?.addEventListener('input', updatePayCalc);
  payDisc?.addEventListener('input', updatePayCalc);

  document.getElementById('record-payment-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const selVal = document.getElementById('pay-student-selected-id')?.value || document.getElementById('pay-student-select')?.value;
    const student = (appState.students || []).find(s => String(s.id) === String(selVal) || String(s.studentId) === String(selVal));
    if (!student) { showToast('Please select a student.'); return; }

    const res = await apiFetch('/api/financials', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        studentId: student.studentId,
        studentName: student.name,
        branchId: student.branchId || 'HQ',
        feeType: document.getElementById('pay-fee-type').value,
        origAmount: parseFloat(payOrig.value || 2500),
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
        branchId: form.querySelector(isAdd ? '#new-staff-branch' : '#usr-branch')?.value || 'HQ',
        designation: form.querySelector('#new-staff-designation')?.value.trim() || '',
        department: form.querySelector('#new-staff-department')?.value.trim() || 'Operations',
        joiningDate: form.querySelector('#new-staff-joining')?.value || getTodayDateStr(),
        monthlySalary: parseFloat(form.querySelector('#new-staff-salary')?.value || 25000)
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
        showLightbox({ title: 'Restricted', message: 'Branding & Application Configuration is restricted to Root.', type: 'warning' });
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
      // Google OAuth (root-only card)
      cfg.googleOAuthEnabled = document.getElementById('cfg-google-oauth-enabled')?.checked ? 'true' : 'false';
      cfg.googleClientId = v('cfg-google-client-id');
      const secretVal = document.getElementById('cfg-google-client-secret')?.value.trim() || '';
      // Masked value ('••••••••') or empty = keep the currently stored secret; a new value replaces it.
      if (secretVal && secretVal !== '••••••••') cfg.googleClientSecret = secretVal;

      const res = await apiFetch('/api/admin/config', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(cfg) });
      const data = await res.json().catch(() => ({}));
      if (res.ok && data.success !== false) {
        Object.assign(appState.config, cfg);
        if (secretVal && secretVal !== '••••••••') appState.config.googleClientSecret = '••••••••';
        else if (secretVal === '') appState.config.googleClientSecret = '';
        updateDynamicBrandingUI();
        showToast('Branding configuration saved.');
      } else {
        showLightbox({ title: 'Configuration Error', message: data.error || `Failed to save configuration (HTTP ${res.status}).`, type: 'error' });
      }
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
  select.innerHTML = `<option value="">-- Choose Student --</option>` + (appState.students || []).map(s => `<option value="${escHtml(s.id)}">${escHtml(s.name)} (${escHtml(s.studentId)})</option>`).join('');
}

function setupPaymentStudentSearch() {
  const inp = document.getElementById('pay-student-search-input');
  const drop = document.getElementById('pay-student-suggestions-dropdown');
  const sel = document.getElementById('pay-student-select');
  inp?.addEventListener('input', () => {
    const q = inp.value.trim().toLowerCase();
    if (!q || !drop) { drop?.classList.add('hidden'); return; }
    const matches = (appState.students || []).filter(s => (s.name || '').toLowerCase().includes(q) || (s.studentId || '').toLowerCase().includes(q)).slice(0, 6);
    drop.innerHTML = matches.map(s => `<div onclick="selectPaymentStudent('${escHtml(s.id)}')" class="px-3 py-2 hover:bg-slate-50 cursor-pointer font-bold">${escHtml(s.name)} (${escHtml(s.studentId)})</div>`).join('') || '<div class="p-3 text-slate-400">No matches</div>';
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
  document.getElementById('pay-orig-amount').value = s.monthlyFee || 2500;
  document.getElementById('pay-final-amount').textContent = `₹${Number(s.monthlyFee || 2500).toLocaleString('en-IN')}`;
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
        const belt = cols[3] || 'White Belt';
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
    const br = appState.activeBranchId !== 'all' ? appState.activeBranchId : (appState.currentUser?.branchId || 'HQ');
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
  ['mousemove', 'keydown', 'mousedown', 'touchstart', 'click'].forEach(ev => window.addEventListener(ev, resetInactivityTimer, { passive: true }));
}

function showToast(message) {
  document.querySelector('.oxyfit-toast')?.remove();
  const t = document.createElement('div');
  t.className = 'oxyfit-toast fixed bottom-20 right-6 lg:bottom-8 lg:right-8 bg-slate-900 text-white px-5 py-3 rounded-[12px] shadow-2xl z-[1200] flex items-center gap-3 border border-slate-700 text-xs font-medium';
  t.innerHTML = `<span class="material-symbols-outlined text-red-500 text-sm">notifications</span><span>${escHtml(message)}</span>`;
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
  const validDesc = (payload?.releaseTitle && String(payload.releaseTitle).trim()) || pts[0] || (ver ? `Platform release ${ver} is ready.` : 'New platform updates are ready.');
  if (titleEl) {
    titleEl.textContent = validDesc;
  }
  if (toggleLbl) {
    toggleLbl.textContent = pts.length > 0 ? `Updates & Fixes (${pts.length})` : 'Updates & Fixes';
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
  tbody.innerHTML = list.map(t => {
    const isClosed = String(t.status || '').toLowerCase() === 'closed';
    return `
    <tr class="hover:bg-slate-50">
      <td class="py-3 px-4 font-mono font-semibold text-red-600">${escHtml(t.ticketId || t.id)}</td>
      <td class="py-3 px-4">
        <div class="text-slate-800 font-medium">${escHtml(t.requesterName || '')}</div>
        <div class="text-[10px] font-mono text-slate-400">${escHtml(t.studentId || t.branchId || 'HQ')}</div>
      </td>
      <td class="py-3 px-4">
        <div class="font-medium text-slate-900">${escHtml(t.subject)}</div>
        <div class="text-[11px] text-slate-500 line-clamp-1">${escHtml(t.description || '')}</div>
        ${String(t.screenshot || '').startsWith('data:image/') || String(t.screenshot || '').startsWith('https://')
          ? `<button type="button" onclick="viewTicketScreenshot('${escHtml(t.id)}')" class="mt-1.5 inline-flex items-center gap-1.5 text-[10px] font-medium text-indigo-600 hover:underline">
               <img src="${escHtml(t.screenshot)}" alt="Screenshot thumbnail" loading="lazy" class="w-8 h-8 object-cover rounded border border-slate-200 bg-slate-100" />
               <span>View Screenshot</span>
             </button>`
          : ''}
      </td>
      <td class="py-3 px-4">${getTicketStatusBadge(t.status)}</td>
      <td class="py-3 px-4 font-mono text-[10px] text-slate-500">${escHtml(String(t.createdAt || '').slice(0, 10))}</td>
      <td class="py-3 px-4 text-right space-x-1 whitespace-nowrap">
        ${isClosed && !isRoot
          ? `<button type="button" onclick="viewClosedSupportTicketModal('${escHtml(t.id)}')" class="px-2.5 py-1 bg-slate-100 text-slate-700 border border-slate-200 rounded-[12px] text-[11px] font-medium">View (Closed)</button>`
          : `<button type="button" onclick="openReplySupportTicketModal('${escHtml(t.id)}','${escHtml(scope)}')" class="px-2.5 py-1 bg-indigo-50 text-indigo-700 border border-indigo-200 rounded-[12px] text-[11px] font-medium hover:bg-indigo-100">${isClosed ? 'Edit' : 'Manage'}</button>`}
        ${isRoot ? `<button type="button" onclick="deleteSupportTicket('${escHtml(t.id)}','${escHtml(scope)}')" class="px-2 py-1 bg-red-50 text-red-600 border border-red-200 rounded-[12px] text-[11px] font-medium hover:bg-red-100">Delete</button>` : ''}
      </td>
    </tr>
  `;
  }).join('');
}

window.viewClosedSupportTicketModal = function (ticketId) {
  const t = (appState.supportTickets || []).find(x => String(x.id) === String(ticketId) || String(x.ticketId) === String(ticketId));
  if (!t) return;
  showLightbox({
    title: `Closed Ticket ${t.ticketId || t.id} (Read-Only)`,
    message: `Subject: ${t.subject}\nRequester: ${t.requesterName || '-'}\nDetails: ${t.description || '-'}\nReply: ${t.adminReply || 'No resolution reply recorded.'}`,
    type: 'info'
  });
};

window.deleteSupportTicket = async function (ticketId, scope = 'ops') {
  if (!isSuperAdminRole(appState.userRole)) {
    showLightbox({ title: 'Root Only Action', message: 'Only Root Administrator can delete support tickets.', type: 'warning' });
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
  const canPickAny = isRoot || isTenantAdminRole(roleLow) || roleLow === 'manager' || roleLow === 'branch_manager';
  const curId = appState.currentUser ? String(appState.currentUser.id) : '';
  const options = [];

  (appState.users || []).filter(u => !isSuperAdminRole(u.role) && String(u.status || 'active') !== 'retired').forEach(u => {
    const code = u.staffId || u.username;
    const instTag = isRoot && u.institutionId ? ` (${u.institutionId})` : '';
    const label = `[Staff: ${(u.role || '').replace('_', ' ').toUpperCase()}] ${u.name} (${code}) • ${u.branchId || 'HQ'}${instTag}`;
    if (!q || u.name.toLowerCase().includes(q) || code.toLowerCase().includes(q) || (u.username || '').toLowerCase().includes(q)) {
      options.push(`<option value="staff:${escHtml(u.id)}">${escHtml(label)}</option>`);
    }
  });

  if (canPickAny || (appState.students || []).length > 0) {
    (appState.students || []).forEach(s => {
      const instTag = isRoot && s.institutionId ? ` (${s.institutionId})` : '';
      const label = `[Candidate] ${s.name} (${s.studentId}) • ${s.branchId || 'HQ'}${instTag}`;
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
  if (String(t.status || '').toLowerCase() === 'closed' && !isRoot) {
    return window.viewClosedSupportTicketModal(ticketId);
  }
  const resPrompt = await showCustomPrompt({
    title: `Ticket ${t.ticketId || t.id}`,
    message: `${t.subject} — ${t.description || ''}`,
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
    priority,
    category: `Bug Report: ${bugType}`,
    selfReport: true,
    screenshot: _bugScreenshotData
  };
  try {
    const res = await apiFetch('/api/support-tickets', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (res.ok && data.success) {
      closeSpecificModal('bug-report-wizard');
      showToast(data.message || 'Bug report submitted.');
      loadSupportTickets('ops');
      loadSupportTickets('admin');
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

window.downloadFullDatabaseBackup = async function (format = 'json') {
  if (!isSuperAdminRole(appState.userRole)) {
    showLightbox({ title: 'Root Only Action', message: 'Full platform database export is restricted to Root Administrator.', type: 'warning' });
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
  a.download = `OxyFit_Full_Database_${getTodayDateStr()}.${ext}`;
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
  const org = (document.getElementById('idfmt-org')?.value || 'OxyFit').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'OxyFit';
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
    salary: (document.getElementById('idfmt-ent-salary')?.value || 'SAL').toUpperCase().replace(/[^A-Z0-9]/g, '') || 'SAL'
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
  document.getElementById('idfmt-org').value = cfg.orgPrefix || 'OxyFit';
  document.getElementById('idfmt-branch-prefix').value = cfg.branchPrefix ?? 'B';
  document.getElementById('idfmt-branch-digits').value = cfg.branchDigits ?? 3;
  document.getElementById('idfmt-date-format').value = cfg.dateFormat || 'YYYYMM';
  document.getElementById('idfmt-seq-digits').value = cfg.seqDigits ?? 3;
  const ents = cfg.entities || {};
  ['staff', 'student', 'ticket', 'admission', 'exam', 'invoice', 'expense', 'ledger', 'salary'].forEach(k => {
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
    const setV = (id, v) => { const el = document.getElementById(id); if (el) el.value = v || ''; };
    const chk = document.getElementById('pg-enabled');
    if (chk) chk.checked = String(gw.enabled) === '1' || gw.enabled === true;
    setV('pg-provider', gw.provider || 'razorpay');
    setV('pg-mode', gw.mode || 'test');
    setV('pg-key-id', gw.keyId || '');
    setV('pg-key-secret', '');
  } catch (e) {}
}

window.togglePaymentGatewayEnabled = async function (checked) {
  // Single-click optimistic toggle, same pattern as RBAC permission pills.
  const chk = document.getElementById('pg-enabled');
  if (chk) chk.checked = !!checked;
  try {
    const payload = {
      enabled: !!checked,
      provider: document.getElementById('pg-provider')?.value || 'razorpay',
      mode: document.getElementById('pg-mode')?.value || 'test',
      keyId: document.getElementById('pg-key-id')?.value.trim() || '',
      keySecret: document.getElementById('pg-key-secret')?.value.trim() || ''
    };
    const res = await apiFetch('/api/admin/payment-gateway', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
    const data = await res.json();
    if (res.ok && data.success) showToast(checked ? 'Online payment gateway enabled for member portal.' : 'Online payment gateway disabled.');
    else { if (chk) chk.checked = !checked; showLightbox({ title: 'Gateway Error', message: data.error || 'Could not update gateway settings.', type: 'error' }); }
  } catch (e) {
    if (chk) chk.checked = !checked;
    showLightbox({ title: 'Gateway Error', message: 'Network error — gateway setting not changed.', type: 'error' });
  }
};

async function loadTenantBankDetails() {
  try {
    const res = await apiFetch(`/api/tenant/bank-details?institutionId=${encodeURIComponent(appState.activeInstitutionId || 'inst_default')}`);
    const data = await res.json();
    if (!res.ok || !data.success) return;
    const b = data.bankDetails || data.bank || {};
    const setV = (id, v) => { const el = document.getElementById(id); if (el) el.value = v || ''; };
    setV('bank-name', b.bankName);
    setV('bank-account-name', b.bankAccountName);
    setV('bank-account-number', b.bankAccountNumber);
    setV('bank-ifsc', b.bankIfsc);
    setV('bank-upi-id', b.upiId);
    setV('bank-instructions', b.paymentInstructions);
  } catch (e) {}
}

async function loadMemberPortal() {
  try {
    const res = await apiFetch('/api/member/overview');
    const data = await res.json();
    if (!res.ok || !data.success) return;
    const prof = data.profile || {};
    const setText = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val || '-'; };
    const code = prof.memberCode || appState.currentUser?.username || '-';

    const avEl = document.getElementById('mp-avatar');
    if (avEl) avEl.src = prof.avatar || DEFAULT_AVATAR;
    setText('mp-name', prof.name || appState.currentUser?.name);
    setText('mp-code', code);
    setText('mp-rank', prof.belt || (prof.role || 'Member').toUpperCase());
    setText('mp-inst', prof.institutionName || 'OxyFit');
    setText('mp-branch', prof.branchId || 'HQ');
    setText('mp-plan', prof.membershipPlan || (prof.accountStatus || 'ACTIVE').toUpperCase());
    setText('mp-attendance', String(prof.attendanceDays ?? 0));
    setText('mp-join-date', prof.joinDate || '-');
    setText('mp-fee', `₹${Number(prof.monthlyFee || 2500).toLocaleString('en-IN')}`);

    const amtInput = document.getElementById('mp-pay-amount');
    if (amtInput && !amtInput.value) amtInput.value = prof.monthlyFee || 2500;

    const verifyLink = document.getElementById('mp-verify-link');
    if (verifyLink) verifyLink.href = `${window.location.origin}/verify?id=${encodeURIComponent(code)}`;

    // Gateway / Bank Details panels
    appState.memberPaymentGateway = gw;
    appState.memberBankDetails = data.bankDetails || {};
    renderMemberPayModePanels();
    const gwBtn = document.getElementById('mp-btn-pay-gateway');
    const gwBadge = document.getElementById('mp-gateway-badge');
    const gw = data.paymentGateway || {};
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
    const bank = data.bankDetails || {};
    if (bankBox) {
      bankBox.innerHTML = bank.bankName || bank.upiId
        ? `
          <div class="font-semibold text-slate-800 mb-1">Institution Bank &amp; UPI Details</div>
          <div>Bank: <strong>${escHtml(bank.bankName || '-')}</strong> • A/C Name: <strong>${escHtml(bank.bankAccountName || '-')}</strong></div>
          <div>A/C No: <strong class="font-mono">${escHtml(bank.bankAccountNumber || '-')}</strong> • IFSC: <strong class="font-mono">${escHtml(bank.bankIfsc || '-')}</strong></div>
          <div>UPI ID: <strong class="font-mono text-indigo-700">${escHtml(bank.upiId || '-')}</strong></div>
          ${bank.paymentInstructions ? `<div class="text-slate-500 mt-1">${escHtml(bank.paymentInstructions)}</div>` : ''}
        `
        : '<div class="text-slate-500">Branch bank / UPI details have not been configured yet.</div>';
    }

    // Invoices
    const invTbody = document.getElementById('mp-invoices-body');
    if (invTbody) {
      const invs = data.invoices || [];
      invTbody.innerHTML = invs.length === 0
        ? '<tr><td colspan="4" class="py-4 text-center text-slate-400 text-xs">No fee receipts yet.</td></tr>'
        : invs.map(p => `<tr><td class="py-2 px-3 font-mono text-red-600">${escHtml(p.invoiceId || p.id)}</td><td class="py-2 px-3">${escHtml(p.category || 'Tuition Fee')}</td><td class="py-2 px-3 font-semibold text-emerald-700">₹${Number(p.finalPaid ?? p.amount ?? 0).toLocaleString('en-IN')}</td><td class="py-2 px-3 text-slate-500">${escHtml(p.date || '')}</td></tr>`).join('');
    }

    // Member Support Tickets
    const tktTbody = document.getElementById('mp-tickets-body');
    if (tktTbody) {
      const tkts = data.tickets || [];
      tktTbody.innerHTML = tkts.length === 0
        ? '<tr><td colspan="4" class="py-4 text-center text-slate-400 text-xs">No support queries submitted yet.</td></tr>'
        : tkts.map(t => `<tr><td class="py-2 px-3 font-mono text-red-600">${escHtml(t.ticketId || t.id)}</td><td class="py-2 px-3">${escHtml(t.subject)}</td><td class="py-2 px-3">${getTicketStatusBadge(t.status)}</td><td class="py-2 px-3 text-slate-500">${escHtml(t.adminReply || 'Pending review')}</td></tr>`).join('');
    }

    // Member Attendance History
    const attTbody = document.getElementById('mp-attendance-body');
    if (attTbody) {
      const logs = data.attendanceLogs || [];
      attTbody.innerHTML = logs.length === 0
        ? '<tr><td colspan="4" class="py-4 text-center text-slate-400 text-xs">No attendance logs recorded yet.</td></tr>'
        : logs.map(a => `<tr><td class="py-2 px-3 font-mono">${escHtml(a.date || '')}</td><td class="py-2 px-3 font-mono text-slate-500">${escHtml(a.time || '-')}</td><td class="py-2 px-3">${escHtml(a.branchId || 'HQ')}</td><td class="py-2 px-3"><span class="status-badge ${a.status === 'absent' ? 'status-inactive' : 'status-active'}">${escHtml((a.status || 'present').toUpperCase())}</span></td></tr>`).join('');
    }

    // Member Training Schedule
    const schTbody = document.getElementById('mp-schedule-body');
    if (schTbody) {
      const sch = data.schedules || [];
      schTbody.innerHTML = sch.length === 0
        ? '<tr><td colspan="3" class="py-4 text-center text-slate-400 text-xs">No training schedule slots published yet.</td></tr>'
        : sch.map(s => `<tr><td class="py-2 px-3 font-semibold text-slate-800">${escHtml(s.dayOfWeek)}</td><td class="py-2 px-3 font-mono text-slate-600">${escHtml(s.startTime)} - ${escHtml(s.endTime)}</td><td class="py-2 px-3"><div class="font-medium text-slate-900">${escHtml(s.sessionTitle)}</div>${s.instructorName ? `<div class="text-[10px] text-slate-500">${escHtml(s.instructorName)}</div>` : ''}</td></tr>`).join('');
    }
  } catch (e) {
    console.warn('Member overview load error:', e);
  }
}

function getMemberPayMode() {
  return document.querySelector('input[name="mp-pay-mode"]:checked')?.value || '';
}

function renderMemberPayModePanels() {
  const mode = getMemberPayMode();
  const bank = appState.memberBankDetails || {};
  const gw = appState.memberPaymentGateway || {};

  // Gateway option only visible when platform gateway is enabled
  const gwOption = document.getElementById('mp-pay-gateway-option');
  if (gwOption) gwOption.classList.toggle('hidden', !(gw.enabled && gw.provider));
  const gwLabel = document.getElementById('mp-gw-provider-label');
  if (gwLabel && gw.provider) gwLabel.textContent = gw.provider;

  // UPI QR box + customer UPI field visible only in upi mode
  const upiBox = document.getElementById('mp-upi-qr-box');
  if (upiBox) {
    const showUpi = mode === 'upi' && !!bank.upiId;
    upiBox.classList.toggle('hidden', !showUpi);
    if (showUpi) renderUpiQrCode();
  }
  const custWrap = document.getElementById('mp-pay-customer-upi-wrap');
  if (custWrap) custWrap.classList.toggle('hidden', mode !== 'upi');

  // Ref label copy per mode
  const refWrap = document.getElementById('mp-pay-ref-wrap');
  const refInput = document.getElementById('mp-pay-ref');
  if (refWrap && refInput) {
    refWrap.classList.toggle('hidden', mode === 'gateway');
    refInput.placeholder = mode === 'upi' ? 'Enter UPI UTR / Ref after transfer' : 'Enter Bank/UPI Reference (UTR)';
    if (mode === 'gateway') refInput.value = '';
  }
  const bankBtn = document.getElementById('mp-btn-pay-bank');
  if (bankBtn) bankBtn.textContent = mode === 'upi' ? 'Submit UPI Payment' : 'Submit Bank / UPI Payment';
}

window.renderUpiQrCode = function () {
  const box = document.getElementById('mp-upi-qr-box');
  const bank = appState.memberBankDetails || {};
  if (!bank.upiId || !box || box.classList.contains('hidden')) return;
  const amount = Math.max(0, parseFloat(document.getElementById('mp-pay-amount')?.value || '0'));
  const vpaLabel = document.getElementById('mp-upi-vpa-label');
  if (vpaLabel) vpaLabel.textContent = bank.upiId;
  const params = new URLSearchParams();
  params.set('pa', bank.upiId);
  params.set('pn', (bank.bankAccountName || bank.bankName || 'OxyFit').replace(/\s+/g, '_'));
  if (amount > 0) params.set('am', String(amount));
  params.set('cu', 'INR');
  const upiUrl = `upi://pay?${params.toString()}`;
  const canvas = document.getElementById('mp-upi-qr-canvas');
  if (canvas && typeof QRCode !== 'undefined') {
    canvas.innerHTML = '';
    QRCode.toDataURL(upiUrl, { width: 180, margin: 1, errorCorrectionLevel: 'M' })
      .then(url => { const img = document.createElement('img'); img.src = url; img.className = 'w-44 h-44'; canvas.appendChild(img); })
      .catch(() => { canvas.innerHTML = `<div class="text-[11px] font-mono text-slate-600 p-2">Pay to UPI ID: <strong>${escHtml(bank.upiId)}</strong> (₹${amount || '—'})</div>`; });
  }
};

window.submitMemberGatewayPayment = async function () {
  const amount = parseFloat(document.getElementById('mp-pay-amount')?.value || '0');
  if (!amount || amount <= 0) { showToast('Enter a valid amount.'); return; }
  const ok = await showCustomConfirm({
    title: 'Confirm Online Payment',
    message: `Proceed with online gateway payment of ₹${amount.toLocaleString('en-IN')}?`,
    confirmText: 'Pay Online Now',
    type: 'info'
  });
  if (!ok) return;
  const res = await apiFetch('/api/member/pay-online', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ amount, paymentMode: 'gateway' })
  });
  const data = await res.json();
  if (res.ok && data.success) {
    showLightbox({ title: 'Payment Successful', message: data.message || 'Online fee payment recorded.', type: 'success' });
    await loadMemberPortal();
  } else {
    showLightbox({ title: 'Payment Error', message: data.error || 'Online payment failed.', type: 'error' });
  }
};

function setupSupportAndMemberPortalHandlers() {
  document.getElementById('admin-payment-gateway-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = {
      enabled: !!document.getElementById('pg-enabled')?.checked,
      provider: document.getElementById('pg-provider')?.value || 'razorpay',
      mode: document.getElementById('pg-mode')?.value || 'test',
      keyId: document.getElementById('pg-key-id')?.value.trim() || '',
      keySecret: document.getElementById('pg-key-secret')?.value.trim() || '',
      currency: 'INR'
    };
    const res = await apiFetch('/api/admin/payment-gateway', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
    const data = await res.json();
    if (res.ok && data.success) showToast('Payment gateway saved.');
    else showLightbox({ title: 'Gateway Error', message: data.error || 'Could not save gateway settings.', type: 'error' });
  });

  document.getElementById('tenant-bank-details-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = {
      institutionId: appState.activeInstitutionId || 'inst_default',
      bankName: document.getElementById('bank-name')?.value.trim() || '',
      bankAccountName: document.getElementById('bank-account-name')?.value.trim() || '',
      bankAccountNumber: document.getElementById('bank-account-number')?.value.trim() || '',
      bankIfsc: document.getElementById('bank-ifsc')?.value.trim().toUpperCase() || '',
      upiId: document.getElementById('bank-upi-id')?.value.trim() || '',
      paymentInstructions: document.getElementById('bank-instructions')?.value.trim() || ''
    };
    const res = await apiFetch('/api/tenant/bank-details', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
    const data = await res.json();
    if (res.ok && data.success) showToast('Institution bank & UPI details updated.');
    else showLightbox({ title: 'Error', message: data.error || 'Could not save bank details.', type: 'error' });
  });

  document.getElementById('member-pay-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const mode = getMemberPayMode();
    if (!mode) { showToast('Please select a payment mode first.'); return; }
    const amount = parseFloat(document.getElementById('mp-pay-amount')?.value || '0');
    if (!amount || amount <= 0) { showToast('Enter a valid amount.'); return; }

    if (mode === 'gateway') {
      await submitMemberGatewayPayment();
      return;
    }

    // UPI QR mode: customer pays via UPI app; UTR reference is still required for records.
    const txRef = document.getElementById('mp-pay-ref')?.value.trim() || '';
    if (!txRef) { showToast('Enter the UPI / Bank UTR transaction reference received after transfer.'); return; }
    const customerUpi = document.getElementById('mp-pay-customer-upi')?.value.trim() || '';
    const ok = await showCustomConfirm({
      title: mode === 'upi' ? 'Confirm UPI Payment' : 'Confirm Bank / UPI Payment',
      message: `Submit payment of ₹${amount.toLocaleString('en-IN')} with Ref #${txRef}${customerUpi ? ` (payer: ${customerUpi})` : ''}?`,
      confirmText: 'Submit Payment',
      type: 'info'
    });
    if (!ok) return;
    const res = await apiFetch('/api/member/pay-online', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ amount, paymentMode: mode, transactionRef: txRef })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      e.target.reset();
      renderMemberPayModePanels();
      showLightbox({ title: 'Payment Recorded', message: data.message || 'Fee payment recorded.', type: 'success' });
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
      orgPrefix: document.getElementById('idfmt-org')?.value.trim() || 'OxyFit',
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
        salary: document.getElementById('idfmt-ent-salary')?.value.trim() || 'SAL'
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
      renderIdFormatPreview();
      showToast(data.message || 'Ecosystem ID format variables saved.');
    } else {
      showLightbox({ title: 'Save Failed', message: data.error || 'Could not update ID format variables.', type: 'error' });
    }
  });

  document.getElementById('ops-support-status-filter')?.addEventListener('change', () => loadSupportTickets('ops'));
  document.getElementById('admin-support-status-filter')?.addEventListener('change', () => loadSupportTickets('admin'));
  document.getElementById('idcards-type-filter')?.addEventListener('change', () => renderIDCards());
}
