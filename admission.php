<?php
require_once __DIR__ . '/config/app.php';

$lockFile = __DIR__ . '/config/installed.lock';
$configFile = __DIR__ . '/config/database.php';

if (!file_exists($lockFile) || !file_exists($configFile)) {
    header("Location: setup");
    exit;
}

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
if (!checkDBConnection()) {
    renderDatabaseErrorPage();
    exit;
}
oxyfitEnforceHostPolicy(getDB(), 'web');
$hostTenantId = resolveInstitutionIdByHost(getDB(), 'inst_default');
$publicBrand = getSiteBrandingConfig(getDB(), $hostTenantId ?: 'inst_default', false);
$publicBrandTitle = trim((string)($publicBrand['appTitle'] ?? '')) ?: 'OxyFit';
$publicBrandFavicon = trim((string)($publicBrand['faviconUrl'] ?? '')) ?: 'assets/oxyfit-icon.png';
$publicBrandLogo = trim((string)($publicBrand['logoUrl'] ?? '')) ?: 'assets/oxyfit-logo.png';
$admissionGate = getNewAdmissionGateStatus(getDB());
$admissionHasCustomForm = trim((string)($_GET['slug'] ?? '')) !== '';
$admissionGateOpen = !empty($admissionGate['enabled']) || $admissionHasCustomForm;
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Online Student Admission - <?= htmlspecialchars($publicBrandTitle, ENT_QUOTES, 'UTF-8') ?></title>

  <!-- Favicon -->
  <link rel="icon" type="image/png" href="<?= htmlspecialchars($publicBrandFavicon, ENT_QUOTES, 'UTF-8') ?>">

  <!-- Google Fonts & Material Symbols -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link
    href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap"
    rel="stylesheet">
  <link rel="stylesheet"
    href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" />

  <!-- Tailwind CSS CDN -->
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          fontFamily: {
            sans: ['Plus Jakarta Sans', 'sans-serif']
          }
        }
      }
    }
  </script>
  <link rel="stylesheet" href="styles.css">
  <script>window.OXYFIT_PAGE_SUFFIX = 'Admissions';</script>
  <script src="assets/public-branding.js" defer></script>

  <style>
    body {
      background: #f8fafc;
      color: #0f172a;
      font-family: 'Plus Jakarta Sans', -apple-system, sans-serif;
    }
  </style>
</head>

<body class="min-h-screen flex flex-col justify-between antialiased selection:bg-red-500 selection:text-white">

  <!-- TOP HEADER -->
  <header class="bg-white border-b border-slate-200 sticky top-0 z-40 shadow-sm">
    <div class="max-w-4xl mx-auto px-4 h-16 flex items-center justify-between">
      <div class="flex items-center gap-3">
        <div
          class="w-12 h-12 rounded-xl bg-white p-1 flex items-center justify-center shadow-sm border border-slate-200">
          <img id="adm-header-logo" data-pb-logo src="<?= htmlspecialchars($publicBrandLogo, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($publicBrandTitle, ENT_QUOTES, 'UTF-8') ?> Logo"
            class="max-w-full max-h-full object-contain"
            onerror="this.onerror=null; this.style.display='none';" />
        </div>
        <div>
          <h1 class="font-extrabold text-base tracking-tight text-slate-900 flex items-center gap-2">
            <span id="adm-header-title" data-pb-title><?= htmlspecialchars($publicBrandTitle, ENT_QUOTES, 'UTF-8') ?></span>
            <span
              class="text-[10px] font-mono px-2 py-0.5 rounded-full border border-red-200 bg-red-50 text-red-600 font-bold uppercase">Admissions
              2026</span>
          </h1>
          <p class="text-xs text-slate-500 font-medium">Official Online Athlete Enrollment Portal</p>
        </div>
      </div>

      <a href="./"
        class="px-3.5 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs transition flex items-center gap-1.5 border border-slate-200">
        <span class="material-symbols-outlined text-sm">login</span>
        <span>Staff Login</span>
      </a>
    </div>
  </header>

  <!-- MAIN ADMISSION CONTAINER -->
  <main class="max-w-4xl mx-auto px-4 py-8 flex-1 w-full space-y-6">

    <!-- HERO BANNER -->
    <div
      class="bg-gradient-to-r from-slate-900 via-slate-800 to-red-950 text-white rounded-3xl p-6 sm:p-8 shadow-xl relative overflow-hidden">
      <div
        class="absolute right-0 top-0 bottom-0 w-1/3 opacity-10 flex items-center justify-center pointer-events-none">
        <span class="material-symbols-outlined text-[180px]">sports_martial_arts</span>
      </div>
      <div class="relative z-10 space-y-2 max-w-2xl">
        <div
          class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-red-600/30 border border-red-500/40 text-red-300 text-xs font-bold uppercase tracking-wider">
          <span class="w-2 h-2 rounded-full <?= $admissionGateOpen ? 'bg-red-400 animate-ping' : 'bg-slate-400' ?>"></span>
          <span><?= $admissionGateOpen ? 'New Admissions Open' : 'New Admissions Closed' ?></span>
        </div>
        <h2 class="text-2xl sm:text-3xl font-extrabold tracking-tight">Join <span data-pb-name>OxyFit</span></h2>
        <p class="text-slate-300 text-xs sm:text-sm leading-relaxed">
          Complete the step-by-step registration wizard below. After submission, your application will be verified by
          the Academy Manager to generate your permanent Student ID (<span
            class="font-mono text-red-400 font-bold" data-pb-id-sample="STD20XXXXX">OxyFitSTD20XXXXX</span>) and Digital Mat Pass.
        </p>
      </div>
    </div>

    <!-- FORM EXPIRED / DISABLED NOTICE -->
    <div id="admission-unavailable-card" class="<?= $admissionGateOpen ? 'hidden' : '' ?> bg-white rounded-3xl border border-amber-200 shadow-sm p-8 text-center space-y-3">
      <span class="material-symbols-outlined text-4xl text-amber-600">event_busy</span>
      <h3 class="text-xl font-extrabold text-slate-900">Application Link Unavailable</h3>
      <p id="admission-unavailable-reason" class="text-xs text-slate-600"><?= htmlspecialchars((string)($admissionGate['reason'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>
      <a href="./" class="inline-block px-5 py-2.5 bg-slate-900 text-white font-bold text-xs rounded-xl">Return to Portal</a>
    </div>

    <!-- ADMISSION FORM CONTAINER -->
    <div id="admission-form-card" class="<?= $admissionGateOpen ? '' : 'hidden' ?> bg-white rounded-3xl border border-slate-200 shadow-sm p-6 sm:p-8 space-y-6">

      <!-- WIZARD STEP PROGRESS TRACKER -->
      <div class="space-y-4">
        <!-- STEP BADGES / INDICATOR LINE -->
        <div class="flex items-center justify-between relative px-2">
          <!-- Step 1 Indicator -->
          <button type="button" onclick="goToWizardStep(1)"
            class="flex flex-col items-center gap-1.5 z-10 focus:outline-none group">
            <div id="step-pill-1"
              class="w-9 h-9 rounded-full bg-red-600 text-white font-extrabold text-xs flex items-center justify-center shadow ring-4 ring-red-100 transition-all duration-300">
              1</div>
            <span id="step-label-1" class="text-xs font-extrabold text-red-600 hidden sm:inline-block">Personal
              Details</span>
          </button>

          <div id="step-line-1" class="flex-1 h-1 bg-slate-200 mx-2 rounded-full transition-all duration-300"></div>

          <!-- Step 2 Indicator -->
          <button type="button" onclick="goToWizardStep(2)"
            class="flex flex-col items-center gap-1.5 z-10 focus:outline-none group">
            <div id="step-pill-2"
              class="w-9 h-9 rounded-full bg-slate-100 text-slate-400 font-bold text-xs flex items-center justify-center border border-slate-200 transition-all duration-300">
              2</div>
            <span id="step-label-2" class="text-xs font-medium text-slate-400 hidden sm:inline-block">Contact &
              Address</span>
          </button>

          <div id="step-line-2" class="flex-1 h-1 bg-slate-200 mx-2 rounded-full transition-all duration-300"></div>

          <!-- Step 3 Indicator -->
          <button type="button" onclick="goToWizardStep(3)"
            class="flex flex-col items-center gap-1.5 z-10 focus:outline-none group">
            <div id="step-pill-3"
              class="w-9 h-9 rounded-full bg-slate-100 text-slate-400 font-bold text-xs flex items-center justify-center border border-slate-200 transition-all duration-300">
              3</div>
            <span id="step-label-3" class="text-xs font-medium text-slate-400 hidden sm:inline-block">ID, Photo & Docs</span>
          </button>

          <div id="step-line-3" class="flex-1 h-1 bg-slate-200 mx-2 rounded-full transition-all duration-300"></div>

          <!-- Step 4 Indicator -->
          <button type="button" onclick="goToWizardStep(4)"
            class="flex flex-col items-center gap-1.5 z-10 focus:outline-none group">
            <div id="step-pill-4"
              class="w-9 h-9 rounded-full bg-slate-100 text-slate-400 font-bold text-xs flex items-center justify-center border border-slate-200 transition-all duration-300">
              4</div>
            <span id="step-label-4" class="text-xs font-medium text-slate-400 hidden sm:inline-block">Declaration</span>
          </button>
        </div>

        <!-- PROGRESS PERCENTAGE BAR -->
        <div class="w-full bg-slate-100 h-2 rounded-full overflow-hidden border border-slate-200 flex items-center">
          <div id="wizard-progress-bar"
            class="h-full bg-gradient-to-r from-red-600 to-amber-500 rounded-full transition-all duration-500"
            style="width: 0%;"></div>
        </div>
        <div class="flex items-center justify-between text-[11px] font-bold text-slate-500">
          <span id="wizard-step-title">Step 1 of 4: Athlete Personal Information</span>
          <span id="wizard-progress-pct" class="font-mono text-red-600">0% Completed</span>
        </div>
      </div>

      <form id="public-admission-form" class="space-y-6">

        <!-- ========================================== -->
        <!-- WIZARD STEP 1: ATHLETE PERSONAL INFO -->
        <!-- ========================================== -->
        <div id="wizard-step-1" class="wizard-step-container space-y-4">
          <div class="flex items-center gap-2 pb-2 border-b border-slate-100">
            <span class="material-symbols-outlined text-red-600">person</span>
            <h3 class="font-extrabold text-sm text-slate-900 uppercase tracking-wider">Step 1: Athlete Personal
              Information</h3>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">First Name *</label>
              <input type="text" id="adm-first-name" required placeholder="e.g. Aryan"
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-medium focus:ring-2 focus:ring-red-600 focus:outline-none" />
            </div>
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">Middle Name</label>
              <input type="text" id="adm-middle-name" placeholder="e.g. Ramesh"
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-medium focus:ring-2 focus:ring-red-600 focus:outline-none" />
            </div>
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">Last Name *</label>
              <input type="text" id="adm-last-name" required placeholder="e.g. Sharma"
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-medium focus:ring-2 focus:ring-red-600 focus:outline-none" />
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">Gender *</label>
              <select id="adm-gender" required
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-bold focus:ring-2 focus:ring-red-600 focus:outline-none">
                <option value="Male">Male</option>
                <option value="Female">Female</option>
                <option value="Other">Other</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">Date of Birth *</label>
              <input type="date" id="adm-dob" required
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-bold focus:ring-2 focus:ring-red-600 focus:outline-none" />
            </div>
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">Admission Date *</label>
              <input type="date" id="adm-admission-date" required value="<?= date('Y-m-d') ?>"
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-bold focus:ring-2 focus:ring-red-600 focus:outline-none" />
            </div>
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">Preferred Branch *</label>
              <select id="adm-branch" required
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-bold focus:ring-2 focus:ring-red-600 focus:outline-none">
                <option value="">Select branch</option>
              </select>
            </div>
          </div>

          <div>
            <label class="block text-xs font-bold text-slate-700 mb-1">Medical Conditions / Allergies / Notes (If
              any)</label>
            <input type="text" id="adm-medical" placeholder="e.g. None / Asthma / Previous injuries"
              class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-medium focus:ring-2 focus:ring-red-600 focus:outline-none" />
          </div>
        </div>

        <!-- ========================================== -->
        <!-- WIZARD STEP 2: CONTACT & ADDRESS -->
        <!-- ========================================== -->
        <div id="wizard-step-2" class="wizard-step-container hidden space-y-4">
          <div class="flex items-center gap-2 pb-2 border-b border-slate-100">
            <span class="material-symbols-outlined text-red-600">contact_phone</span>
            <h3 class="font-extrabold text-sm text-slate-900 uppercase tracking-wider">Step 2: Primary Contact &
              Residential Information</h3>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">Parent / Guardian Name *</label>
              <input type="text" id="adm-parent-name" required placeholder="e.g. Ramesh Sharma"
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-medium focus:ring-2 focus:ring-red-600 focus:outline-none" />
            </div>
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">Primary Mobile Number (10 Digits) *</label>
              <input type="tel" id="adm-phone" required maxlength="10" inputmode="numeric" pattern="[0-9]{10}" placeholder="e.g. 9876543210"
                oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,10)"
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-mono text-slate-900 focus:ring-2 focus:ring-red-600 focus:outline-none" />
            </div>
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">Primary Email Address (Optional)</label>
              <input type="email" id="adm-email" placeholder="e.g. parent@gmail.com (optional)"
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-medium focus:ring-2 focus:ring-red-600 focus:outline-none" />
            </div>
          </div>

          <div>
            <label class="block text-xs font-bold text-slate-700 mb-1">Residential Address *</label>
            <input type="text" id="adm-address" required placeholder="Flat No., Building Name, Street / Area"
              class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-medium focus:ring-2 focus:ring-red-600 focus:outline-none" />
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">City *</label>
              <input type="text" id="adm-city" required placeholder="City"
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-medium focus:ring-2 focus:ring-red-600 focus:outline-none" />
            </div>
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">State *</label>
              <input type="text" id="adm-state" required placeholder="State"
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-medium focus:ring-2 focus:ring-red-600 focus:outline-none" />
            </div>
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">Pincode *</label>
              <input type="text" id="adm-pincode" required placeholder="Pincode"
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-mono text-slate-900 focus:ring-2 focus:ring-red-600 focus:outline-none" />
            </div>
          </div>
        </div>

        <!-- ========================================== -->
        <!-- WIZARD STEP 3: GOV ID, PHOTO & DOCUMENTS -->
        <!-- ========================================== -->
        <div id="wizard-step-3" class="wizard-step-container hidden space-y-4">
          <div class="flex items-center gap-2 pb-2 border-b border-slate-100">
            <span class="material-symbols-outlined text-red-600">badge</span>
            <h3 class="font-extrabold text-sm text-slate-900 uppercase tracking-wider">Step 3: Government ID, Photograph & Supporting Documents</h3>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">Government ID Proof Type *</label>
              <select id="adm-govid-type" required
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-bold focus:ring-2 focus:ring-red-600 focus:outline-none">
                <option value="Aadhaar Card">Aadhaar Card (UIDAI)</option>
                <option value="Passport">Passport</option>
                <option value="Birth Certificate">Birth Certificate</option>
                <option value="School ID">School / College ID Card</option>
                <option value="PAN Card">PAN Card</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-bold text-slate-700 mb-1">Government ID Number *</label>
              <input type="text" id="adm-govid-num" required placeholder="e.g. 1234 5678 9012"
                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-mono text-slate-900 focus:ring-2 focus:ring-red-600 focus:outline-none" />
            </div>
          </div>

          <!-- PHOTO UPLOAD CONTAINER WITH LIVE PREVIEW -->
          <div class="p-4 bg-slate-50 rounded-xl border border-slate-200 space-y-3">
            <div class="flex flex-col sm:flex-row items-center gap-4">
              <div
                class="w-24 h-24 rounded-2xl overflow-hidden border-2 border-red-500 bg-white shadow-sm shrink-0 flex items-center justify-center">
                <img id="photo-preview"
                  src="assets/oxyfit-logo.png"
                  alt="Preview" class="w-full h-full object-cover" />
              </div>
              <div class="flex-1 space-y-1.5 text-center sm:text-left">
                <label class="block text-xs font-extrabold text-slate-900">Passport-Size Photograph (Optional)</label>
                <p class="text-[11px] text-slate-500">Upload a clear front-facing photograph if available (JPG or PNG, max 5MB).</p>
                <input type="file" id="adm-photo-file" accept="image/*"
                  class="text-xs text-slate-600 file:mr-3 file:py-1.5 file:px-3.5 file:rounded-lg file:border-0 file:text-xs file:font-bold file:bg-red-600 file:text-white hover:file:bg-red-700 cursor-pointer" />
              </div>
            </div>
          </div>

          <!-- DOCUMENT ATTACHMENTS CONTAINER (OPTIONAL) -->
          <div class="p-4 bg-slate-50 rounded-xl border border-slate-200 space-y-3">
            <div class="flex items-center justify-between flex-wrap gap-2">
              <div>
                <span class="text-xs font-bold text-slate-800">Government ID / Supporting Document Uploads (Optional)</span>
                <p class="text-[11px] text-slate-500">Attach Government ID proof or supporting documents where permitted by institutional policy (PDF, PNG, JPG, max 5MB each).</p>
              </div>
              <label
                class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs rounded-xl shadow cursor-pointer transition flex items-center gap-1.5">
                <span class="material-symbols-outlined text-sm">upload_file</span>
                <span>+ Add Document</span>
                <input type="file" id="adm-doc-file" accept="application/pdf,image/*" class="hidden" />
              </label>
            </div>

            <!-- DYNAMIC ATTACHED DOCUMENTS LIST -->
            <div id="attached-docs-list" class="space-y-2 pt-2">
              <div class="text-xs text-slate-400 italic py-2 text-center" id="no-docs-text">No documents attached (optional).</div>
            </div>
          </div>
        </div>

        <!-- ========================================== -->
        <!-- WIZARD STEP 4: SECURITY CAPTCHA & DECLARATION -->
        <!-- ========================================== -->
        <div id="wizard-step-4" class="wizard-step-container hidden space-y-4">
          <div class="flex items-center gap-2 pb-2 border-b border-slate-100">
            <span class="material-symbols-outlined text-red-600">security</span>
            <h3 class="font-extrabold text-sm text-slate-900 uppercase tracking-wider">Step 4: Security Verification & Declaration</h3>
          </div>

          <div class="flex flex-col sm:flex-row items-center gap-4 bg-slate-50 p-4 rounded-2xl border border-slate-200">
            <div
              class="flex items-center gap-2 font-mono font-extrabold text-sm text-slate-900 bg-white px-4 py-2.5 rounded-xl border border-slate-200 shrink-0 shadow-sm">
              <span id="captcha-question">Loading CAPTCHA...</span>
              <button type="button" id="btn-refresh-captcha" class="text-slate-400 hover:text-red-600 transition"
                title="Reload CAPTCHA">
                <span class="material-symbols-outlined text-base">refresh</span>
              </button>
            </div>
            <input type="hidden" id="captcha-token" />
            <input type="number" id="captcha-answer" required placeholder="Enter answer"
              class="w-full sm:w-48 px-3.5 py-2.5 bg-white border border-slate-200 rounded-xl font-mono text-slate-900 font-bold focus:ring-2 focus:ring-red-600 focus:outline-none" />
          </div>

          <div class="p-4 bg-amber-50 rounded-2xl border border-amber-200 space-y-2">
            <span class="text-xs font-extrabold text-amber-900 block">Review Summary & Terms</span>
            <p class="text-[11px] text-amber-800 leading-relaxed">
              By submitting this form, you certify that all information provided across Steps 1 to 4 is accurate. Your
              application will be sent to the <span data-pb-name>OxyFit</span> management team for review.
            </p>
            <label class="flex items-start gap-3 cursor-pointer pt-2">
              <input type="checkbox" id="adm-declaration" required class="oxy-check mt-0.5" />
              <span class="text-xs text-slate-700 font-medium leading-relaxed">
                I hereby declare that the information provided above is true and correct. I agree to abide by the rules,
                discipline, and training guidelines of <strong data-pb-name>OxyFit</strong>.
              </span>
            </label>
          </div>
        </div>

        <!-- ERROR MESSAGE CONTAINER -->
        <div id="form-error-box"
          class="hidden p-4 rounded-2xl bg-red-50 border border-red-200 text-xs font-bold text-red-700 flex items-center gap-2">
          <span class="material-symbols-outlined text-lg shrink-0">error</span>
          <span id="form-error-text"></span>
        </div>

        <!-- WIZARD FOOTER NAVIGATION CONTROLS -->
        <div class="pt-4 border-t border-slate-100 flex items-center justify-between gap-3">
          <button type="button" id="btn-prev-step" onclick="prevWizardStep()"
            class="hidden px-5 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-extrabold text-xs rounded-xl transition flex items-center gap-1.5 border border-slate-200">
            <span class="material-symbols-outlined text-sm">arrow_back</span>
            <span>Back</span>
          </button>

          <div class="flex items-center gap-3 ml-auto">
            <button type="button" id="btn-next-step" onclick="nextWizardStep()"
              class="px-6 py-3 bg-red-600 hover:bg-red-700 text-white font-extrabold text-xs rounded-xl shadow transition flex items-center gap-1.5">
              <span id="btn-next-step-text">Continue to Step 2</span>
              <span class="material-symbols-outlined text-sm">arrow_forward</span>
            </button>

            <button type="submit" id="btn-submit-admission"
              class="hidden px-8 py-3.5 bg-red-600 hover:bg-red-700 text-white font-extrabold text-xs rounded-xl shadow-lg transition flex items-center justify-center gap-2">
              <span class="material-symbols-outlined text-base">send</span>
              <span>Submit Admission Application</span>
            </button>
          </div>
        </div>

      </form>

    </div>

  </main>

  <!-- SUCCESS CONFIRMATION MODAL -->
  <div id="success-modal"
    class="hidden fixed inset-0 z-50 flex items-center justify-center bg-slate-900/70 backdrop-blur-sm p-4">
    <div
      class="bg-white rounded-3xl border border-slate-200 shadow-2xl p-6 sm:p-8 max-w-lg w-full text-center space-y-4">
      <div class="w-16 h-16 rounded-full bg-emerald-100 text-emerald-700 mx-auto flex items-center justify-center">
        <span class="material-symbols-outlined text-3xl">check_circle</span>
      </div>
      <h3 class="text-xl font-extrabold text-slate-900">Application Submitted!</h3>
      <p class="text-xs text-slate-600 leading-relaxed" id="success-msg-text">
        Your admission application has been received and queued for Academy Manager review.
      </p>
      <div class="bg-slate-50 p-4 rounded-2xl border border-slate-200 space-y-1">
        <span class="text-[10px] uppercase font-bold text-slate-400 tracking-wider">Application Reference ID</span>
        <div class="font-mono text-base font-extrabold text-red-600" id="success-app-id">OxyFitADM2026001</div>
      </div>
      <div class="pt-2">
        <button onclick="window.location.reload()"
          class="w-full py-3 bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs rounded-xl shadow transition">
          Done / Submit Another Application
        </button>
      </div>
    </div>
  </div>

  <!-- FOOTER -->
  <footer class="bg-white border-t border-slate-200 py-6 mt-12 text-center text-xs text-slate-500">
    <div class="max-w-4xl mx-auto px-4 flex flex-col sm:flex-row items-center justify-between gap-3">
      <div>
        <strong id="adm-footer-text" data-pb-footer-text>OxyFit Management Portal</strong>
      </div>
      <div>
        <a id="adm-footer-link" data-pb-footer-link href="<?= htmlspecialchars(OXYFIT_PUBLIC_URL, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="oxyfit-brand-text font-extrabold hover:underline">OxyFit</a>
      </div>
    </div>
  </footer>

  <!-- CLIENT-SIDE APPLICATION SCRIPT -->
  <script>
    let attachedDocuments = [];
    let currentPhotoBase64 = '';

    // WIZARD NAVIGATION STATE & LOGIC
    let currentWizardStep = 1;
    const totalWizardSteps = 4;
    const stepTitles = [
      'Step 1 of 4: Athlete Personal Information',
      'Step 2 of 4: Primary Contact & Residential Address',
      'Step 3 of 4: Government ID, ID Card Photograph & Document Attachments',
      'Step 4 of 4: Security Verification & Declaration'
    ];

    function updateWizardUI() {
      for (let i = 1; i <= totalWizardSteps; i++) {
        const stepEl = document.getElementById(`wizard-step-${i}`);
        if (stepEl) stepEl.classList.toggle('hidden', i !== currentWizardStep);

        const pill = document.getElementById(`step-pill-${i}`);
        const label = document.getElementById(`step-label-${i}`);
        const line = document.getElementById(`step-line-${i}`);

        if (pill) {
          if (i < currentWizardStep) {
            pill.className = 'w-9 h-9 rounded-full bg-emerald-500 text-white font-bold text-xs flex items-center justify-center shadow transition-all duration-300';
            pill.innerHTML = '<span class="material-symbols-outlined text-base">check</span>';
          } else if (i === currentWizardStep) {
            pill.className = 'w-9 h-9 rounded-full bg-red-600 text-white font-extrabold text-xs flex items-center justify-center shadow ring-4 ring-red-100 transition-all duration-300';
            pill.textContent = i;
          } else {
            pill.className = 'w-9 h-9 rounded-full bg-slate-100 text-slate-400 font-bold text-xs flex items-center justify-center border border-slate-200 transition-all duration-300';
            pill.textContent = i;
          }
        }

        if (label) {
          if (i === currentWizardStep) {
            label.className = 'text-xs font-extrabold text-red-600 hidden sm:inline-block';
          } else if (i < currentWizardStep) {
            label.className = 'text-xs font-bold text-emerald-600 hidden sm:inline-block';
          } else {
            label.className = 'text-xs font-medium text-slate-400 hidden sm:inline-block';
          }
        }

        if (line) {
          line.className = i < currentWizardStep ? 'flex-1 h-1 bg-emerald-500 mx-2 rounded-full transition-all duration-300' : 'flex-1 h-1 bg-slate-200 mx-2 rounded-full transition-all duration-300';
        }
      }

      const pct = Math.round(((currentWizardStep - 1) / (totalWizardSteps - 1)) * 100);
      const progressBar = document.getElementById('wizard-progress-bar');
      if (progressBar) progressBar.style.width = `${pct}%`;
      const pctText = document.getElementById('wizard-progress-pct');
      if (pctText) pctText.textContent = `${pct}% Completed`;

      const titleEl = document.getElementById('wizard-step-title');
      if (titleEl) titleEl.textContent = stepTitles[currentWizardStep - 1];

      const btnPrev = document.getElementById('btn-prev-step');
      const btnNext = document.getElementById('btn-next-step');
      const btnSubmit = document.getElementById('btn-submit-admission');

      if (btnPrev) btnPrev.classList.toggle('hidden', currentWizardStep === 1);

      if (btnNext) {
        if (currentWizardStep === totalWizardSteps) {
          btnNext.classList.add('hidden');
        } else {
          btnNext.classList.remove('hidden');
          const nextTextEl = document.getElementById('btn-next-step-text');
          if (nextTextEl) nextTextEl.textContent = `Continue to Step ${currentWizardStep + 1}`;
        }
      }

      if (btnSubmit) btnSubmit.classList.toggle('hidden', currentWizardStep !== totalWizardSteps);

      // Hide error box when navigating steps
      document.getElementById('form-error-box')?.classList.add('hidden');

      // Scroll to form header smoothly
      document.getElementById('public-admission-form')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function validateWizardStep(stepNum) {
      const errBox = document.getElementById('form-error-box');
      const errText = document.getElementById('form-error-text');
      errBox?.classList.add('hidden');

      if (stepNum === 1) {
        const fn = document.getElementById('adm-first-name').value.trim();
        const ln = document.getElementById('adm-last-name').value.trim();
        const dob = document.getElementById('adm-dob').value;
        const admissionDate = document.getElementById('adm-admission-date')?.value || '';
        if (!fn || !ln || !dob || !admissionDate) {
          showWizardError('Please complete all required personal details (First Name, Last Name, Date of Birth, Admission Date).');
          return false;
        }
      } else if (stepNum === 2) {
        const parent = document.getElementById('adm-parent-name').value.trim();
        const phone = document.getElementById('adm-phone').value.trim();
        const email = document.getElementById('adm-email').value.trim();
        const address = document.getElementById('adm-address').value.trim();
        const city = document.getElementById('adm-city').value.trim();
        const state = document.getElementById('adm-state').value.trim();
        const pincode = document.getElementById('adm-pincode').value.trim();
        if (!parent || !phone || !address || !city || !state || !pincode) {
          showWizardError('Please enter Parent / Guardian Name, 10-digit Mobile Number, and complete Residential Address.');
          return false;
        }
        if (!/^[0-9]{10}$/.test(phone)) {
          showWizardError('Primary mobile number must be exactly 10 numeric digits.');
          return false;
        }
        if (email !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
          showWizardError('Please enter a valid email address or leave the email field empty.');
          return false;
        }
      } else if (stepNum === 3) {
        const govIdType = (document.getElementById('adm-govid-type')?.value || '').toLowerCase();
        const govIdNum = (document.getElementById('adm-govid-num')?.value || '').trim().toUpperCase().replace(/\s+/g, '');
        if (!govIdNum) {
          showWizardError('Please enter Government ID Number.');
          return false;
        }
        if (govIdType.includes('aadhaar') || govIdType.includes('aadhar')) {
          if (!/^\d{12}$/.test(govIdNum)) {
            showWizardError('Aadhaar number must be exactly 12 digits (no letters or special characters).');
            return false;
          }
        } else if (govIdType.includes('pan')) {
          if (!/^[A-Z]{3}[PCHFATBLJG][A-Z](?!0000)\d{4}[A-Z]$/.test(govIdNum)) {
            showWizardError('PAN must be 10 characters: AAA-ZZZ + holder status (P/C/H/F/A/T/B/L/J/G) + 5th letter + 4 digits (0001-9999) + check letter.');
            return false;
          }
        } else if (govIdType.includes('passport')) {
          if (!/^[A-Z]\d{7}$/.test(govIdNum)) {
            showWizardError('Passport number must be 8 characters: 1 letter followed by 7 digits.');
            return false;
          }
        }
      }
      return true;
    }

    function showWizardError(msg) {
      const errBox = document.getElementById('form-error-box');
      const errText = document.getElementById('form-error-text');
      if (errText) errText.textContent = msg;
      if (errBox) errBox.classList.remove('hidden');
    }

    function nextWizardStep() {
      if (validateWizardStep(currentWizardStep)) {
        if (currentWizardStep < totalWizardSteps) {
          currentWizardStep++;
          updateWizardUI();
        }
      }
    }

    function prevWizardStep() {
      if (currentWizardStep > 1) {
        currentWizardStep--;
        updateWizardUI();
      }
    }

    function goToWizardStep(stepNum) {
      if (stepNum < currentWizardStep) {
        currentWizardStep = stepNum;
        updateWizardUI();
      } else if (stepNum === currentWizardStep + 1 && validateWizardStep(currentWizardStep)) {
        currentWizardStep = stepNum;
        updateWizardUI();
      }
    }

    let dynamicFormSlug = new URLSearchParams(window.location.search).get('slug') || '';
    let dynamicFormToken = new URLSearchParams(window.location.search).get('token') || '';

    function escHtml(val) {
      return String(val ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    }

    async function loadFormConfig() {
      try {
        const qs = new URLSearchParams();
        if (dynamicFormSlug) qs.set('slug', dynamicFormSlug);
        if (dynamicFormToken) qs.set('token', dynamicFormToken);
        const res = await fetch('api/public/form-config' + (qs.toString() ? '?' + qs.toString() : ''));
        const data = await res.json();
        if (data.newAdmissionEnabled === false && !data.form) {
          document.getElementById('admission-unavailable-reason').textContent = data.newAdmissionReason || 'New admissions are currently closed.';
          document.getElementById('admission-unavailable-card').classList.remove('hidden');
          document.getElementById('admission-form-card').classList.add('hidden');
          return;
        }
        if (data.formError) {
          document.getElementById('admission-unavailable-reason').textContent = data.formError;
          document.getElementById('admission-unavailable-card').classList.remove('hidden');
          document.getElementById('admission-form-card').classList.add('hidden');
          return;
        }
        const branchSel = document.getElementById('adm-branch');
        if (branchSel && Array.isArray(data.branches) && data.branches.length > 0) {
          const sorted = data.branches.slice().sort((a, b) => Number(b.isDefault || 0) - Number(a.isDefault || 0));
          branchSel.innerHTML = sorted.map(b => {
            const code = escHtml(b.code || b.id);
            const name = escHtml(b.name);
            return `<option value="${code}">${name} (${code})</option>`;
          }).join('');
          const preferred = (data.form && data.form.branchId)
            || (sorted.find(b => Number(b.isDefault) === 1)?.code || sorted.find(b => Number(b.isDefault) === 1)?.id)
            || (sorted[0].code || sorted[0].id);
          if (preferred) branchSel.value = preferred;
        }
      } catch (e) {}
    }

    // Fetch CAPTCHA Challenge from Server
    async function loadCaptcha() {
      try {
        const res = await fetch('api/public/captcha');
        const data = await res.json();
        const tok = data.captchaToken || data.token;
        if (tok && data.question) {
          document.getElementById('captcha-question').textContent = `${data.question} = ?`;
          document.getElementById('captcha-token').value = tok;
          document.getElementById('captcha-answer').value = '';
        }
      } catch (e) {
        document.getElementById('captcha-question').textContent = 'CAPTCHA unavailable (click refresh)';
      }
    }

    document.getElementById('btn-refresh-captcha')?.addEventListener('click', loadCaptcha);

    function showAdmissionAlert(msg) {
      const errBox = document.getElementById('form-error-box');
      const errText = document.getElementById('form-error-text');
      if (errBox && errText) {
        errText.textContent = msg;
        errBox.classList.remove('hidden');
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    }

    // Photo File Input Handler
    document.getElementById('adm-photo-file')?.addEventListener('change', (e) => {
      const file = e.target.files[0];
      if (!file) return;
      if (file.size > 5 * 1024 * 1024) {
        showAdmissionAlert('Passport photo size must be less than 5MB.');
        return;
      }
      const reader = new FileReader();
      reader.onload = (re) => {
        currentPhotoBase64 = re.target.result;
        document.getElementById('photo-preview').src = currentPhotoBase64;
      };
      reader.readAsDataURL(file);
    });

    // Document File Upload Handler (Up to 5 Attachments)
    document.getElementById('adm-doc-file')?.addEventListener('change', (e) => {
      const file = e.target.files[0];
      if (!file) return;
      if (attachedDocuments.length >= 5) {
        showAdmissionAlert('Maximum 5 documents can be attached.');
        return;
      }
      if (file.size > 5 * 1024 * 1024) {
        showAdmissionAlert('Document size must be less than 5MB.');
        return;
      }

      const reader = new FileReader();
      reader.onload = (re) => {
        attachedDocuments.push({
          name: file.name,
          size: file.size,
          type: file.type,
          data: re.target.result
        });
        renderAttachedDocsList();
        e.target.value = '';
      };
      reader.readAsDataURL(file);
    });

    function removeDoc(idx) {
      attachedDocuments.splice(idx, 1);
      renderAttachedDocsList();
    }

    function renderAttachedDocsList() {
      const listEl = document.getElementById('attached-docs-list');
      if (!listEl) return;

      if (attachedDocuments.length === 0) {
        listEl.innerHTML = '<div class="text-xs text-slate-400 italic py-2 text-center" id="no-docs-text">No documents attached (optional).</div>';
        return;
      }

      listEl.innerHTML = attachedDocuments.map((doc, idx) => `
        <div class="flex items-center justify-between bg-white p-3 rounded-xl border border-slate-200 text-xs">
          <div class="flex items-center gap-2 overflow-hidden">
            <span class="material-symbols-outlined text-red-600 text-lg">description</span>
            <div class="truncate">
              <span class="font-bold text-slate-800">${escHtml(doc.name)}</span>
              <span class="text-[10px] text-slate-400 font-mono">(${(doc.size / 1024).toFixed(1)} KB)</span>
            </div>
          </div>
          <button type="button" onclick="removeDoc(${idx})" class="text-red-500 hover:text-red-700 font-bold p-1">
            <span class="material-symbols-outlined text-base">delete</span>
          </button>
        </div>
      `).join('');
    }

    // Form Submission
    document.getElementById('public-admission-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const errBox = document.getElementById('form-error-box');
      const errText = document.getElementById('form-error-text');
      const submitBtn = document.getElementById('btn-submit-admission');

      errBox.classList.add('hidden');

      if (!validateWizardStep(1) || !validateWizardStep(2) || !validateWizardStep(3) || !validateWizardStep(4)) {
        return;
      }

      const captchaAnswer = document.getElementById('captcha-answer').value.trim();
      const declaration = document.getElementById('adm-declaration').checked;

      if (!captchaAnswer) {
        showWizardError('Please answer the security CAPTCHA question.');
        return;
      }
      if (!declaration) {
        showWizardError('Please check the declaration box to confirm your application.');
        return;
      }

      const firstName = document.getElementById('adm-first-name').value.trim();
      const middleName = document.getElementById('adm-middle-name').value.trim();
      const lastName = document.getElementById('adm-last-name').value.trim();
      const fullName = [firstName, middleName, lastName].filter(Boolean).join(' ');

      const payload = {
        name: fullName,
        firstName,
        middleName,
        lastName,
        branchId: document.getElementById('adm-branch')?.value || '',
        formSlug: dynamicFormSlug || '',
        gender: document.getElementById('adm-gender').value,
        dob: document.getElementById('adm-dob').value,
        admissionDate: document.getElementById('adm-admission-date')?.value || '',
        medicalNotes: document.getElementById('adm-medical').value.trim(),
        parentName: document.getElementById('adm-parent-name').value.trim(),
        phone: document.getElementById('adm-phone').value.trim(),
        email: document.getElementById('adm-email').value.trim(),
        address: document.getElementById('adm-address').value.trim(),
        city: document.getElementById('adm-city').value.trim(),
        state: document.getElementById('adm-state').value.trim(),
        pincode: document.getElementById('adm-pincode').value.trim(),
        govIdType: document.getElementById('adm-govid-type').value,
        govIdNumber: document.getElementById('adm-govid-num').value.trim(),
        avatar: currentPhotoBase64,
        documents: attachedDocuments,
        captchaToken: document.getElementById('captcha-token').value,
        captchaAnswer
      };

      submitBtn.disabled = true;
      submitBtn.innerHTML = '<span class="material-symbols-outlined animate-spin text-base">progress_activity</span><span>Submitting Application...</span>';

      try {
        const res = await fetch('api/public/admissions', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });

        const data = await res.json();
        if (res.ok && data.success) {
          document.getElementById('success-app-id').textContent = data.applicationId;
          document.getElementById('success-msg-text').textContent = data.message;
          document.getElementById('success-modal').classList.remove('hidden');
        } else {
          errText.textContent = data.error || 'Failed to submit admission application.';
          errBox.classList.remove('hidden');
          loadCaptcha();
        }
      } catch (err) {
        errText.textContent = 'Server network connection error. Please try again.';
        errBox.classList.remove('hidden');
        loadCaptcha();
      } finally {
        submitBtn.disabled = false;
        submitBtn.innerHTML = '<span class="material-symbols-outlined text-base">send</span><span>Submit Admission Application</span>';
      }
    });

    // Initialize Form Config, CAPTCHA and Wizard UI on page load
    loadFormConfig();
    loadCaptcha();
    updateWizardUI();
  </script>
</body>

</html>