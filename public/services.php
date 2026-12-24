<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['suffix' => 'Services', 'tagline' => '', 'description' => 'Explore every service OxyFit Manager provides — from student management and QR attendance to belt exams, ID cards and financial reporting.']);
?>

  <!-- ===== MAIN ===== -->
  <main id="main">

    <!-- PAGE HERO -->
    <section class="page-hero" aria-labelledby="page-heading">
      <div class="container">
        <nav class="breadcrumb" aria-label="Breadcrumb">
          <a href="index.php">Home</a>
          <span class="material-symbols-outlined">chevron_right</span>
          <span aria-current="page">Services</span>
        </nav>
        <div class="eyebrow"><span class="material-symbols-outlined">widgets</span> Platform modules</div>
        <h1 id="page-heading">Every service your academy needs</h1>
        <p class="lede">OxyFit Manager is a fully integrated platform — not a collection of add-ons. Every module listed below is included on every subscription plan.</p>
      </div>
    </section>

    <!-- SERVICES GRID (hydrated by site.js from data/services.json) -->
    <section class="section" aria-labelledby="services-grid-heading">
      <div class="container">
        <h2 class="sr-only" id="services-grid-heading">Platform services</h2>
        <div class="services-grid" id="services-grid" aria-live="polite">
          <!-- site.js renders service cards here from data/services.json -->
          <!-- Static fallback cards shown while JS loads -->
          <article class="service-card fade-up">
            <div class="service-icon"><span class="material-symbols-outlined">school</span></div>
            <h3>Student &amp; Member Management</h3>
            <p class="text-slate">Maintain a live directory of every student and candidate across all branches with photo, belt rank, contact info, medical notes and fee status.</p>
            <ul class="service-bullets">
              <li><span class="material-symbols-outlined">check_circle</span><span>Searchable, filterable student directory</span></li>
              <li><span class="material-symbols-outlined">check_circle</span><span>Belt rank and grading history</span></li>
              <li><span class="material-symbols-outlined">check_circle</span><span>Branch assignment and transfer records</span></li>
              <li><span class="material-symbols-outlined">check_circle</span><span>Export to CSV for offline use</span></li>
            </ul>
          </article>
          <article class="service-card fade-up">
            <div class="service-icon"><span class="material-symbols-outlined">event_available</span></div>
            <h3>Attendance &amp; QR Kiosk</h3>
            <p class="text-slate">Mark daily attendance from the console or let members check in themselves with a QR kiosk — no hardware required beyond any device with a camera.</p>
            <ul class="service-bullets">
              <li><span class="material-symbols-outlined">check_circle</span><span>Daily attendance from the console</span></li>
              <li><span class="material-symbols-outlined">check_circle</span><span>QR-code self-check-in kiosk mode</span></li>
              <li><span class="material-symbols-outlined">check_circle</span><span>Staff attendance and shift tracking</span></li>
              <li><span class="material-symbols-outlined">check_circle</span><span>Exportable attendance reports</span></li>
            </ul>
          </article>
          <article class="service-card fade-up">
            <div class="service-icon"><span class="material-symbols-outlined">account_balance_wallet</span></div>
            <h3>Financial Management</h3>
            <p class="text-slate">Collect fees, record expenses, track vendor payments and maintain a complete financial ledger — all in one place for every branch.</p>
            <ul class="service-bullets">
              <li><span class="material-symbols-outlined">check_circle</span><span>Fee collection and payment recording</span></li>
              <li><span class="material-symbols-outlined">check_circle</span><span>Expense and vendor management</span></li>
              <li><span class="material-symbols-outlined">check_circle</span><span>Full financial ledger with history</span></li>
              <li><span class="material-symbols-outlined">check_circle</span><span>Export financials for accounting</span></li>
            </ul>
          </article>
        </div>
      </div>
    </section>

    <!-- PUBLIC PORTALS -->
    <section class="section section-alt" aria-labelledby="portals-heading">
      <div class="container">
        <div class="section-head center fade-up">
          <div class="eyebrow"><span class="material-symbols-outlined">public</span> Public portals</div>
          <h2 id="portals-heading">Browser-based portals — no app download</h2>
          <p class="section-sub">Every public-facing workflow in OxyFit runs in a standard web browser with no installation required for students, candidates or verifiers.</p>
        </div>
        <div class="grid grid-3">
          <a href="support.php?type=subscription" class="portal-card fade-up">
            <div class="card-icon"><span class="material-symbols-outlined">input</span></div>
            <div>
              <h3>New Admission Portal</h3>
              <p>A public, browser-based form for prospective students and candidates to submit an admission application from any device.</p>
            </div>
            <span class="material-symbols-outlined portal-go">arrow_forward</span>
          </a>
          <a href="support.php?type=general" class="portal-card fade-up">
            <div class="card-icon"><span class="material-symbols-outlined">military_tech</span></div>
            <div>
              <h3>Belt Exam Portal</h3>
              <p>A public portal for belt exam applications, eligibility information and submission tracking — open to candidates from any browser.</p>
            </div>
            <span class="material-symbols-outlined portal-go">arrow_forward</span>
          </a>
          <a href="features.php" class="portal-card fade-up">
            <div class="card-icon"><span class="material-symbols-outlined">qr_code_scanner</span></div>
            <div>
              <h3>Public Verification</h3>
              <p>A QR-linked public verification profile for ID cards, allowing instant verification of a member or candidate without login.</p>
            </div>
            <span class="material-symbols-outlined portal-go">arrow_forward</span>
          </a>
        </div>
      </div>
    </section>

    <!-- CTA -->
    <section class="section-tight">
      <div class="container">
        <div class="cta-band">
          <div>
            <h2>Everything included. No hidden extras.</h2>
            <p>All modules are available on every plan. The only difference between plans is billing duration.</p>
          </div>
          <div class="cta-actions">
            <a href="pricing.php" class="btn btn-primary btn-lg"><span class="material-symbols-outlined">payments</span> View pricing</a>
            <a href="demo.php" class="btn btn-secondary btn-lg"><span class="material-symbols-outlined">calendar_month</span> Book a demo</a>
          </div>
        </div>
      </div>
    </section>

  </main>

  <!-- ===== FOOTER ===== -->

<?php oxyPublicFooter(); ?>
