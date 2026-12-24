<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['suffix' => 'Contact & Support', 'tagline' => '', 'description' => 'Contact the OxyFit team for sales enquiries, demo requests, subscription questions or technical support.']);
?>

  <!-- ===== MAIN ===== -->
  <main id="main">

    <!-- PAGE HERO -->
    <section class="page-hero" aria-labelledby="page-heading">
      <div class="container">
        <nav class="breadcrumb" aria-label="Breadcrumb">
          <a href="index.php">Home</a>
          <span class="material-symbols-outlined">chevron_right</span>
          <span aria-current="page">Contact &amp; Support</span>
        </nav>
        <div class="eyebrow"><span class="material-symbols-outlined">support_agent</span> Get in touch</div>
        <h1 id="page-heading">Contact &amp; support</h1>
        <p class="lede">Reach out for sales enquiries, subscription questions, demo requests or technical support. We respond to every message.</p>
      </div>
    </section>

    <!-- CONTACT SECTION -->
    <section class="section" aria-labelledby="contact-heading">
      <div class="container">
        <h2 class="sr-only" id="contact-heading">Contact form and details</h2>
        <div class="contact-grid">

          <!-- Contact info -->
          <aside>
            <div class="contact-card glass-panel">
              <h2 style="font-size:1.25rem;margin-bottom:20px">Get in touch</h2>
              <div class="contact-item">
                <div class="contact-ico"><span class="material-symbols-outlined">mail</span></div>
                <div>
                  <strong>Email</strong>
                  <a href="mailto:info@oxyfit.app">info@oxyfit.app</a>
                  <small>We aim to respond within one business day</small>
                </div>
              </div>
              <div class="contact-item">
                <div class="contact-ico"><span class="material-symbols-outlined">call</span></div>
                <div>
                  <strong>Phone / WhatsApp</strong>
                  <a href="tel:+917040925257">+91 70409 25257</a>
                  <small>Available during business hours (IST)</small>
                </div>
              </div>
              <div class="contact-item">
                <div class="contact-ico"><span class="material-symbols-outlined">schedule</span></div>
                <div>
                  <strong>Business hours</strong>
                  <span>Mon – Sat, 10 AM – 6 PM IST</span>
                  <small>Response times may vary on public holidays</small>
                </div>
              </div>
              <div class="contact-item">
                <div class="contact-ico"><span class="material-symbols-outlined">location_on</span></div>
                <div>
                  <strong>Based in</strong>
                  <span>India</span>
                  <small>Serving academies across the country</small>
                </div>
              </div>
            </div>

            <!-- Quick links -->
            <div style="margin-top:16px;display:grid;gap:10px">
              <a href="demo.php" class="portal-card">
                <div class="card-icon"><span class="material-symbols-outlined">calendar_month</span></div>
                <div>
                  <h3>Request a demo</h3>
                  <p>See OxyFit in action with a personalised walkthrough.</p>
                </div>
                <span class="material-symbols-outlined portal-go">arrow_forward</span>
              </a>
              <a href="pricing.php" class="portal-card">
                <div class="card-icon"><span class="material-symbols-outlined">payments</span></div>
                <div>
                  <h3>View pricing</h3>
                  <p>Transparent, all-inclusive plans billed in INR.</p>
                </div>
                <span class="material-symbols-outlined portal-go">arrow_forward</span>
              </a>
            </div>
          </aside>

          <!-- Enquiry form -->
          <div>
            <div class="demo-request-wrap">
              <h2 style="font-size:1.3rem;margin-bottom:6px">Send us a message</h2>
              <p style="color:var(--slate-600);font-size:0.9rem;margin-bottom:24px">Fill in the form below and we'll get back to you as soon as possible.</p>

              <!-- Plan notice (shown when arriving via pricing card) -->
              <div class="notice hidden" data-plan-notice aria-live="polite" hidden style="margin-bottom:18px"></div>

              <form data-contact-form novalidate aria-label="Enquiry form">
                <div class="form-grid">

                  <!-- Status -->
                  <div class="form-status hidden" data-form-status hidden aria-live="polite"></div>

                  <!-- Type -->
                  <div class="field">
                    <label for="form-type">Enquiry type <span class="req" aria-hidden="true">*</span></label>
                    <select id="form-type" name="type" class="select" required>
                      <option value="general">General enquiry</option>
                      <option value="subscription">Subscription / pricing</option>
                      <option value="demo">Request a demo</option>
                      <option value="technical">Technical support</option>
                    </select>
                  </div>

                  <!-- Name + email row -->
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

                  <!-- Phone + subject row -->
                  <div class="form-row">
                    <div class="field">
                      <label for="form-phone">Phone number <span class="hint">(optional)</span></label>
                      <input id="form-phone" name="phone" type="tel" class="input" placeholder="+91 …" autocomplete="tel">
                      <span class="field-error" role="alert"></span>
                    </div>
                    <div class="field">
                      <label for="form-subject">Subject <span class="hint">(optional)</span></label>
                      <input id="form-subject" name="subject" type="text" class="input" placeholder="Brief subject line">
                    </div>
                  </div>

                  <!-- Plan select (populated by site.js) -->
                  <div class="field">
                    <label for="form-plan">Interested plan <span class="hint">(optional)</span></label>
                    <select id="form-plan" name="plan" class="select" disabled>
                      <option value="">— Select a plan (optional) —</option>
                    </select>
                    <span class="hint">Loaded from current pricing data</span>
                  </div>

                  <!-- Message -->
                  <div class="field">
                    <label for="form-message">Message <span class="req" aria-hidden="true">*</span></label>
                    <textarea id="form-message" name="message" class="textarea" placeholder="Tell us about your academy and how we can help…" required></textarea>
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

                  <!-- Honeypot (hidden from humans) -->
                  <div class="hp-field" aria-hidden="true">
                    <label for="form-website">Leave this blank</label>
                    <input id="form-website" name="website" type="text" tabindex="-1" autocomplete="off">
                  </div>

                  <!-- Submit -->
                  <div>
                    <button type="submit" class="btn btn-primary" data-submit-btn aria-label="Send enquiry">
                      <span class="material-symbols-outlined">send</span>
                      <span data-submit-label>Send enquiry</span>
                    </button>
                    <p class="form-disclaimer" style="margin-top:12px">
                      By submitting this form you agree to our <a href="privacy.php">Privacy Policy</a>. We will only use your details to respond to your enquiry.
                    </p>
                  </div>

                </div>
              </form>
            </div>
          </div>

        </div>
      </div>
    </section>

    <!-- FAQ -->
    <section class="section section-alt" aria-labelledby="faq-heading">
      <div class="container">
        <div class="section-head center fade-up">
          <h2 id="faq-heading">Common questions</h2>
        </div>
        <div class="faq" style="max-width:760px;margin:0 auto">
          <details>
            <summary>How do I get started with OxyFit? <span class="material-symbols-outlined">expand_more</span></summary>
            <p>Book a free demo using the form above or the button in the header. We'll walk you through the platform, understand your academy's needs and guide you through onboarding.</p>
          </details>
          <details>
            <summary>How long does onboarding take? <span class="material-symbols-outlined">expand_more</span></summary>
            <p>Most academies are live within a few days of subscribing. The main steps are configuring your branches, setting up staff accounts and optionally importing existing student records.</p>
          </details>
          <details>
            <summary>What if I need help after going live? <span class="material-symbols-outlined">expand_more</span></summary>
            <p>Use this contact form with the "Technical support" type, or email <a href="mailto:info@oxyfit.app">info@oxyfit.app</a> directly. For urgent issues, WhatsApp us at +91 70409 25257.</p>
          </details>
          <details>
            <summary>Can existing customers log in here? <span class="material-symbols-outlined">expand_more</span></summary>
            <p>Yes — your academy portal is accessible via the Log in button in the top-right corner of this page. Use the credentials your administrator provided during onboarding.</p>
          </details>
        </div>
      </div>
    </section>

  </main>

  <!-- ===== FOOTER ===== -->

<?php oxyPublicFooter(); ?>
