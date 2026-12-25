<?php
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
$verifyDb = null;
if (is_file(__DIR__ . '/config/installed.lock') && is_file(__DIR__ . '/config/database.php')) {
    require_once __DIR__ . '/includes/db.php';
    if (checkDBConnection()) $verifyDb = getDB();
}
oxyfitEnforceHostPolicy($verifyDb, 'web');
$memberId = trim((string)($_GET['id'] ?? ($_GET['studentId'] ?? '')));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Official ID Verification - OxyFit</title>
  <link rel="icon" type="image/png" href="assets/oxyfit-icon.png" />
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet" />
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap" rel="stylesheet" />
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="stylesheet" href="styles.css?v=<?= htmlspecialchars(APP_VERSION) ?>" />
  <script>window.OXYFIT_PAGE_SUFFIX = 'ID Verification';</script>
  <script src="assets/public-branding.js" defer></script>
</head>
<body class="bg-slate-50 text-slate-900 min-h-screen flex flex-col items-center justify-center p-4">
  <div class="w-full max-w-md bg-white rounded-2xl border border-slate-200 shadow-lg overflow-hidden">
    <div class="p-4 bg-slate-900 text-white flex items-center gap-3">
      <img id="verify-inst-logo" data-pb-logo src="assets/oxyfit-icon.png" alt="Logo" class="w-9 h-9 rounded-lg bg-white p-1 object-contain shrink-0" />
      <div class="min-w-0">
        <div id="verify-inst-name" data-pb-title class="text-sm font-semibold truncate">OxyFit</div>
        <div class="text-xs text-slate-300">Official Digital ID Verification</div>
      </div>
    </div>

    <div id="verify-loading" class="p-8 text-center text-sm text-slate-500">Verifying credential...</div>

    <div id="verify-error" class="hidden p-8 text-center space-y-2">
      <span class="material-symbols-outlined text-4xl text-red-500">gpp_bad</span>
      <h2 class="text-base font-semibold text-slate-900">Record Not Verified</h2>
      <p id="verify-error-text" class="text-xs text-slate-500">No authentic active member or staff record matched this ID.</p>
    </div>

    <div id="verify-card" class="hidden p-6 space-y-5">
      <div class="flex items-center gap-4">
        <img id="verify-avatar" src="assets/user.jpg" alt="Profile" class="w-20 h-20 rounded-xl object-cover border-2 border-red-600 bg-white shrink-0" />
        <div class="min-w-0 space-y-1">
          <div class="flex items-center gap-2 flex-wrap">
            <span id="verify-type-badge" class="px-2.5 py-0.5 rounded-full text-xs font-medium bg-indigo-50 text-indigo-700 border border-indigo-200">Member</span>
            <span id="verify-status-badge" class="status-badge status-active">ACTIVE</span>
          </div>
          <h1 id="verify-name" class="text-lg font-semibold text-slate-900 truncate">-</h1>
          <div id="verify-code" class="font-mono text-xs text-red-600">-</div>
        </div>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 p-4 rounded-xl bg-slate-50 border border-slate-200 text-xs">
        <div>
          <span class="text-slate-400 block">Designation / Rank</span>
          <strong id="verify-rank" class="text-slate-800 font-medium">-</strong>
        </div>
        <div id="verify-branch-cell">
          <span class="text-slate-400 block">Branch</span>
          <strong id="verify-branch" class="text-slate-800 font-medium">-</strong>
        </div>
        <div>
          <span class="text-slate-400 block">Member Since</span>
          <strong id="verify-join" class="text-slate-800 font-medium">-</strong>
        </div>
        <div>
          <span class="text-slate-400 block">Authenticity</span>
          <strong class="text-emerald-700 font-medium inline-flex items-center gap-1"><span class="material-symbols-outlined text-sm">verified</span> Verified</strong>
        </div>
      </div>

      <div id="verify-contact-box" class="hidden p-4 rounded-xl bg-slate-50 border border-slate-200 text-xs space-y-1.5">
        <div class="text-slate-400 font-medium uppercase tracking-wide text-[10px]">Branch / Organisation Contact</div>
        <div id="verify-contact-address" class="hidden text-slate-700"></div>
        <div id="verify-contact-phone" class="hidden text-slate-700"></div>
        <div id="verify-contact-email" class="hidden text-slate-700"></div>
      </div>

      <p id="verify-privacy-note" class="text-[11px] text-slate-400 text-center">Private personal contact details are hidden for privacy protection.</p>
    </div>

    <div class="p-3 bg-slate-50 border-t border-slate-200 text-center text-xs text-slate-500">
      <a href="./" class="text-red-600 hover:underline font-medium">Return to Portal</a>
    </div>
  </div>

  <script>
    (async () => {
      const id = <?= json_encode($memberId) ?>;
      const loadingEl = document.getElementById('verify-loading');
      const errEl = document.getElementById('verify-error');
      const cardEl = document.getElementById('verify-card');
      if (!id) {
        loadingEl.classList.add('hidden');
        errEl.classList.remove('hidden');
        return;
      }
      try {
        const res = await fetch('api/public/verify-athlete?id=' + encodeURIComponent(id));
        const data = await res.json();
        loadingEl.classList.add('hidden');
        const m = data.member || data.student;
        if (!res.ok || !data.verified || !m) {
          errEl.classList.remove('hidden');
          if (data.error) document.getElementById('verify-error-text').textContent = data.error;
          return;
        }
        const instNameEl = document.getElementById('verify-inst-name');
        const brandTitle = (m.brandTitle || m.institutionName || instNameEl.textContent || 'OxyFit').trim();
        instNameEl.textContent = brandTitle;
        if (m.brandLogo || m.institutionLogo) {
          document.getElementById('verify-inst-logo').src = m.brandLogo || m.institutionLogo;
        }
        document.title = 'Official ID Verification - ' + brandTitle;
        document.getElementById('verify-avatar').src = m.avatar || 'assets/user.jpg';
        document.getElementById('verify-type-badge').textContent = m.memberType || 'Student';
        document.getElementById('verify-name').textContent = m.name || '-';
        document.getElementById('verify-code').textContent = m.memberCode || m.studentId || m.staffId || id;
        document.getElementById('verify-rank').textContent = m.roleOrBelt || m.belt || 'Member';
        const branchText = m.branchName && m.branchCode && m.branchName !== m.branchCode
          ? m.branchName + ' (' + m.branchCode + ')'
          : (m.branchName || m.branchCode || m.branchId || m.defaultBranchId || '—');
        document.getElementById('verify-branch').textContent = branchText;
        if (m.idCardShowBranch === false) {
          document.getElementById('verify-branch-cell').classList.add('hidden');
        }
        document.getElementById('verify-join').textContent = m.joinDate || 'N/A';
        const st = String(m.status || m.accountStatus || 'active').toLowerCase();
        const stBadge = document.getElementById('verify-status-badge');
        stBadge.textContent = st.toUpperCase();
        stBadge.className = 'status-badge ' + (st === 'active' ? 'status-active' : 'status-inactive');

        // Dynamic branch / organisation contact block (public org contacts only; never member personal data)
        if (m.idCardShowContact !== false) {
          const addr = (m.branchAddress || '').trim();
          const phone = (m.branchPhone || m.contactPhone || '').trim();
          const email = (m.branchEmail || m.contactEmail || '').trim();
          const setLine = (elId, label, value) => {
            const el = document.getElementById(elId);
            if (!value) { el.classList.add('hidden'); return; }
            el.textContent = label + ': ' + value;
            el.classList.remove('hidden');
          };
          setLine('verify-contact-address', 'Address', addr);
          setLine('verify-contact-phone', 'Phone', phone);
          setLine('verify-contact-email', 'Email', email);
          if (addr || phone || email) {
            document.getElementById('verify-contact-box').classList.remove('hidden');
          }
        }
        cardEl.classList.remove('hidden');
      } catch (e) {
        loadingEl.classList.add('hidden');
        errEl.classList.remove('hidden');
      }
    })();
  </script>
</body>
</html>
