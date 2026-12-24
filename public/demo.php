<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['suffix' => 'Request a Demo', 'tagline' => '', 'description' => 'Book a free, personalised demo of OxyFit Manager. See how it handles attendance, admissions, fees and more for your academy.']);
?>

  <!-- ===== MAIN ===== -->
  <main id="main">

    <!-- PAGE HERO -->
    <section class="page-hero" aria-labelledby="page-heading">
      <div class="container">
        <nav class="breadcrumb" aria-label="Breadcrumb">
          <a href="index.php">Home</a>
          <span class="material-symbols-outlined">chevron_right</span>
          <span aria-current="page">Request a Demo</span>
        </nav>
        <div class="eyebrow"><span class="material-symbols-outlined">play_circle</span> Free, personalised walkthrough</div>
        <h1 id="page-heading">See OxyFit in action</h1>
        <p class="lede">Book a free demo and our team will walk you through the platform, tailored to your academy's size and requirements. No commitment. No credit card.</p>
      </div>
    </section>

    <!-- WHAT TO EXPECT -->
    <section class="section section-alt" aria-labelledby="expect-heading">
      <div class="container">
        <div class="section-head center fade-up">
          <div class="eyebrow"><span class="material-symbols-outlined">calendar_month</span> What to expect</div>
          <h2 id="expect-heading">Your demo, your way</h2>
        </div>
        <div class="steps">
          <div class="step fade-up">
            <div class="step-num">1</div>
            <h3>Fill in the form</h3>
            <p>Tell us about your academy — its size, number of branches and what you're looking to fix or improve.</p>
          </div>
          <div class="step fade-up">
            <div class="step-num">2</div>
            <h3>We get in touch</h3>
            <p>A member of our team will reach out within one business day to confirm a time that suits you.</p>
          </div>
          <div class="step fade-up">
            <div class="step-num">3</div>
            <h3>Live walkthrough</h3>
            <p>We walk through the modules most relevant to you — attendance, finance, admissions, ID cards or all of them.</p>
          </div>
          <div class="step fade-up">
            <div class="step-num">4</div>
            <h3>Your questions answered</h3>
            <p>Ask anything about pricing, setup, data migration or how specific workflows work. No pressure to decide.</p>
          </div>
        </div>
      </div>
    </section>

    <!-- SCREENSHOT GALLERY -->
    <section class="section" aria-labelledby="gallery-heading">
      <div class="container">
        <div class="section-head fade-up">
          <div class="eyebrow"><span class="material-symbols-outlined">photo_library</span> Product tour</div>
          <h2 id="gallery-heading">A look inside OxyFit Manager</h2>
          <p class="section-sub">Click any screenshot to explore it in full detail.</p>
        </div>
        <div class="gallery-grid" role="list">

          <button class="gallery-card" data-gallery-open="0" role="listitem"
            data-gallery-item
            data-src="assets/gallery/dashboar.png"
            data-title="Dashboard Overview"
            data-desc="Role-specific home screen with KPIs, quick actions and academy-wide alerts."
            type="button"
            aria-label="View Dashboard Overview screenshot">
            <div class="gallery-thumb">
              <img src="assets/gallery/dashboar.png" alt="OxyFit dashboard overview" loading="lazy">
              <div class="gallery-zoom" aria-hidden="true"><span class="material-symbols-outlined">zoom_in</span></div>
            </div>
            <div class="gallery-body">
              <div class="gallery-tag"><span class="material-symbols-outlined">dashboard</span> Overview</div>
              <h3>Dashboard</h3>
              <p>Role-aware KPIs and quick-access actions for every staff level.</p>
            </div>
          </button>

          <button class="gallery-card" data-gallery-open="1" role="listitem"
            data-gallery-item
            data-src="assets/gallery/student.png"
            data-title="Student Directory"
            data-desc="Live student directory with belt rank, branch, contact info and fee status."
            type="button"
            aria-label="View Student Directory screenshot">
            <div class="gallery-thumb">
              <img src="assets/gallery/student.png" alt="Student directory interface" loading="lazy">
              <div class="gallery-zoom" aria-hidden="true"><span class="material-symbols-outlined">zoom_in</span></div>
            </div>
            <div class="gallery-body">
              <div class="gallery-tag"><span class="material-symbols-outlined">school</span> Students</div>
              <h3>Student Directory</h3>
              <p>Searchable, filterable live directory across all branches and belt ranks.</p>
            </div>
          </button>

          <button class="gallery-card" data-gallery-open="2" role="listitem"
            data-gallery-item
            data-src="assets/gallery/admission.png"
            data-title="Admission Management"
            data-desc="Review public admission submissions and manage the full enrolment workflow."
            type="button"
            aria-label="View Admission Management screenshot">
            <div class="gallery-thumb">
              <img src="assets/gallery/admission.png" alt="Admission management interface" loading="lazy">
              <div class="gallery-zoom" aria-hidden="true"><span class="material-symbols-outlined">zoom_in</span></div>
            </div>
            <div class="gallery-body">
              <div class="gallery-tag"><span class="material-symbols-outlined">input</span> Admissions</div>
              <h3>Admission Management</h3>
              <p>Public application links, review queues and approval workflows in one place.</p>
            </div>
          </button>

          <button class="gallery-card" data-gallery-open="3" role="listitem"
            data-gallery-item
            data-src="assets/gallery/application.png"
            data-title="Applications Console"
            data-desc="Belt exam applications, eligibility checks and promotion approval workflows."
            type="button"
            aria-label="View Applications Console screenshot">
            <div class="gallery-thumb">
              <img src="assets/gallery/application.png" alt="Applications console interface" loading="lazy">
              <div class="gallery-zoom" aria-hidden="true"><span class="material-symbols-outlined">zoom_in</span></div>
            </div>
            <div class="gallery-body">
              <div class="gallery-tag"><span class="material-symbols-outlined">military_tech</span> Belt Exams</div>
              <h3>Applications Console</h3>
              <p>Belt exam applications with eligibility checks and one-click promotion approvals.</p>
            </div>
          </button>

          <button class="gallery-card" data-gallery-open="4" role="listitem"
            data-gallery-item
            data-src="assets/gallery/financial.png"
            data-title="Financial Management"
            data-desc="Fee collection, expenses, vendor management and a full financial ledger."
            type="button"
            aria-label="View Financial Management screenshot">
            <div class="gallery-thumb">
              <img src="assets/gallery/financial.png" alt="Financial management interface" loading="lazy">
              <div class="gallery-zoom" aria-hidden="true"><span class="material-symbols-outlined">zoom_in</span></div>
            </div>
            <div class="gallery-body">
              <div class="gallery-tag"><span class="material-symbols-outlined">account_balance_wallet</span> Finance</div>
              <h3>Financial Management</h3>
              <p>Fees, expenses, ledger and branch-level financial summaries all in one screen.</p>
            </div>
          </button>

          <button class="gallery-card" data-gallery-open="5" role="listitem"
            data-gallery-item
            data-src="assets/gallery/member.png"
            data-title="Member Portal"
            data-desc="Self-service portal for students to view membership, pay dues and raise support tickets."
            type="button"
            aria-label="View Member Portal screenshot">
            <div class="gallery-thumb">
              <img src="assets/gallery/member.png" alt="Member portal interface" loading="lazy">
              <div class="gallery-zoom" aria-hidden="true"><span class="material-symbols-outlined">zoom_in</span></div>
            </div>
            <div class="gallery-body">
              <div class="gallery-tag"><span class="material-symbols-outlined">person</span> Member Portal</div>
              <h3>Member Portal</h3>
              <p>Self-service membership view, fee payment and support ticket submission for students.</p>
            </div>
          </button>

          <button class="gallery-card" data-gallery-open="6" role="listitem"
            data-gallery-item
            data-src="assets/gallery/reports.png"
            data-title="Reports & Analytics"
            data-desc="Financial and operational reports built from verified transactions across all branches."
            type="button"
            aria-label="View Reports & Analytics screenshot">
            <div class="gallery-thumb">
              <img src="assets/gallery/reports.png" alt="Reports and analytics interface" loading="lazy">
              <div class="gallery-zoom" aria-hidden="true"><span class="material-symbols-outlined">zoom_in</span></div>
            </div>
            <div class="gallery-body">
              <div class="gallery-tag"><span class="material-symbols-outlined">analytics</span> Reports</div>
              <h3>Reports &amp; Analytics</h3>
              <p>Exportable financial and operational reports across branches and date ranges.</p>
            </div>
          </button>

          <button class="gallery-card" data-gallery-open="7" role="listitem"
            data-gallery-item
            data-src="assets/gallery/admin.png"
            data-title="Admin Configuration"
            data-desc="Tenant configuration, branch setup, staff roles and RBAC policies in a central console."
            type="button"
            aria-label="View Admin Configuration screenshot">
            <div class="gallery-thumb">
              <img src="assets/gallery/admin.png" alt="Admin configuration interface" loading="lazy">
              <div class="gallery-zoom" aria-hidden="true"><span class="material-symbols-outlined">zoom_in</span></div>
            </div>
            <div class="gallery-body">
              <div class="gallery-tag"><span class="material-symbols-outlined">admin_panel_settings</span> Admin</div>
              <h3>Admin Configuration</h3>
              <p>Branches, staff accounts, RBAC policies and tenant settings in one admin console.</p>
            </div>
          </button>

        </div>
      </div>
    </section>

    <!-- DEMO REQUEST FORM -->
    <section class="section section-alt" id="request-form" aria-labelledby="form-heading">
      <div class="container" style="max-width:760px">
        <div class="section-head center fade-up">
          <div class="eyebrow"><span class="material-symbols-outlined">calendar_month</span> Book your demo</div>
          <h2 id="form-heading">Request a free demo</h2>
          <p class="section-sub">Fill in your details and we'll be in touch within one business day.</p>
        </div>

        <div class="demo-request-wrap glass-panel">

          <!-- Plan notice -->
          <div class="notice hidden" data-plan-notice aria-live="polite" hidden style="margin-bottom:18px"></div>

          <form data-contact-form novalidate aria-label="Demo request form">
            <div class="form-grid">

              <!-- Status -->
              <div class="form-status hidden" data-form-status hidden aria-live="polite"></div>

              <!-- Type (pre-select "demo") -->
              <div class="field">
                <label for="form-type">Enquiry type</label>
                <select id="form-type" name="type" class="select">
                  <option value="general">General enquiry</option>
                  <option value="subscription">Subscription / pricing</option>
                  <option value="demo" selected>Request a demo</option>
                  <option value="technical">Technical support</option>
                </select>
              </div>

              <div class="form-row">
                <div class="field">
                  <label for="form-name">Full name <span class="req" aria-hidden="true">*</span></label>
                  <input id="form-name" name="name" type="text" class="input" placeholder="Your full name" autocomplete="name" required>
                  <span class="field-error" role="alert"></span>
                </div>
                <div class="field">
                  <label for="form-email">Email address <span class="req" aria-hidden="true">*</span></label>
                  <input id="form-email" name="email" type="email" class="input" placeholder="you@example.com" autocomplete="email" required>
                  <span class="field-error" role="alert"></span>
                </div>
              </div>

              <div class="form-row">
                <div class="field">
                  <label for="form-phone">Phone / WhatsApp <span class="hint">(optional)</span></label>
                  <input id="form-phone" name="phone" type="tel" class="input" placeholder="+91 …" autocomplete="tel">
                  <span class="field-error" role="alert"></span>
                </div>
                <div class="field">
                  <label for="form-subject">Academy name <span class="hint">(optional)</span></label>
                  <input id="form-subject" name="subject" type="text" class="input" placeholder="e.g. Tiger Karate Academy">
                </div>
              </div>

              <!-- Plan select (populated by site.js) -->
              <div class="field">
                <label for="form-plan">Interested plan <span class="hint">(optional)</span></label>
                <select id="form-plan" name="plan" class="select" disabled>
                  <option value="">— Select a plan (optional) —</option>
                </select>
              </div>

              <div class="field">
                <label for="form-message">Tell us about your academy <span class="req" aria-hidden="true">*</span></label>
                <textarea id="form-message" name="message" class="textarea" placeholder="How many members, how many branches, what are you currently using to manage your academy?" required></textarea>
                <span class="field-error" role="alert"></span>
              </div>

              <!-- Captcha -->
              <div class="field">
                <label>Security check <span class="req" aria-hidden="true">*</span></label>
                <div class="captcha-row">
                  <span class="captcha-question" data-captcha-question aria-live="polite">
                    <span class="material-symbols-outlined">calculate</span>
                    Loading security question…
                  </span>
                  <input name="captchaAnswer" type="text" inputmode="numeric" class="input" placeholder="Answer" aria-label="Security question answer" autocomplete="off">
                  <button type="button" class="captcha-refresh" data-captcha-refresh aria-label="New question">
                    <span class="material-symbols-outlined">refresh</span> New question
                  </button>
                </div>
                <span class="field-error" role="alert"></span>
              </div>

              <!-- Honeypot -->
              <div class="hp-field" aria-hidden="true">
                <label for="form-website">Leave this blank</label>
                <input id="form-website" name="website" type="text" tabindex="-1" autocomplete="off">
              </div>

              <div>
                <button type="submit" class="btn btn-primary btn-lg" data-submit-btn aria-label="Send demo request">
                  <span class="material-symbols-outlined">calendar_month</span>
                  <span data-submit-label>Send enquiry</span>
                </button>
                <p class="form-disclaimer" style="margin-top:12px">
                  By submitting this form you agree to our <a href="privacy.php">Privacy Policy</a>. We will only use your details to arrange your demo.
                </p>
              </div>

            </div>
          </form>
        </div>
      </div>
    </section>

  </main>

  <!-- Lightbox dialog -->
  <dialog class="lightbox" id="gallery-dialog" data-lightbox aria-label="Screenshot viewer" aria-modal="true">
    <div class="lightbox-inner">
      <div class="lightbox-media">
        <img id="lightbox-img" data-lightbox-img src="" alt="" loading="lazy">
      </div>
      <div class="lightbox-bar">
        <div class="lightbox-copy">
          <strong id="lightbox-title" data-lightbox-title></strong>
          <span id="lightbox-desc" data-lightbox-desc></span>
        </div>
        <div class="lightbox-controls">
          <button class="lightbox-btn" id="lb-prev" data-lightbox-prev aria-label="Previous screenshot" type="button">
            <span class="material-symbols-outlined">chevron_left</span>
          </button>
          <span class="lightbox-count" id="lb-count" data-lightbox-count aria-live="polite">1 / 1</span>
          <button class="lightbox-btn" id="lb-next" data-lightbox-next aria-label="Next screenshot" type="button">
            <span class="material-symbols-outlined">chevron_right</span>
          </button>
          <button class="lightbox-btn" id="lb-close" data-lightbox-close aria-label="Close viewer" type="button">
            <span class="material-symbols-outlined">close</span>
          </button>
        </div>
      </div>
    </div>
  </dialog>

  <!-- ===== FOOTER ===== -->

<?php oxyPublicFooter(); ?>
