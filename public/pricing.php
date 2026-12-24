<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['suffix' => 'Pricing', 'tagline' => '', 'description' => 'Transparent, India-first pricing for OxyFit Manager. Monthly, quarterly, half-yearly and yearly plans — all features included on every plan.']);
?>

  <!-- ===== MAIN ===== -->
  <main id="main">

    <!-- PAGE HERO -->
    <section class="page-hero" aria-labelledby="page-heading">
      <div class="container">
        <nav class="breadcrumb" aria-label="Breadcrumb">
          <a href="index.php">Home</a>
          <span class="material-symbols-outlined">chevron_right</span>
          <span aria-current="page">Pricing</span>
        </nav>
        <div class="eyebrow"><span class="material-symbols-outlined">payments</span> Transparent pricing</div>
        <h1 id="page-heading">Simple pricing. All features included.</h1>
        <p class="lede">Every plan gives your academy the full OxyFit feature set across all six roles. The only difference is billing duration — choose what suits your academy best.</p>
        <div style="margin-top:16px">
          <span class="badge badge-red"><span class="material-symbols-outlined">verified</span> <span data-pricing-guard>Same global application features for every plan.</span></span>
        </div>
      </div>
    </section>

    <!-- PRICING GRID -->
    <section class="section" aria-labelledby="plans-heading">
      <div class="container">
        <h2 class="sr-only" id="plans-heading">Subscription plans</h2>

        <!-- Fallback (shown if pricing.json fails) -->
        <div class="price-fallback hidden" data-price-fallback hidden>
          <span class="material-symbols-outlined">info</span>
          Pricing details could not be loaded right now. Please <a href="support.php">contact us</a> for current pricing or try refreshing the page.
        </div>

        <!-- Plans grid — hydrated by site.js -->
        <div class="pricing-grid" data-pricing-grid aria-live="polite">
          <!-- Populated by site.js from data/pricing.json -->
        </div>

        <!-- Notes (hidden until data loads) -->
        <div class="hidden" data-pricing-notes>
          <div class="pricing-note">
            <span class="material-symbols-outlined">info</span>
            <span>
              <strong data-pricing-tax>Prices are shown exclusive of applicable GST.</strong>
              <br>
              <span data-pricing-billing></span>
            </span>
          </div>
          <p style="margin-top:14px;font-size:0.86rem;color:var(--slate-500)" data-pricing-renewal></p>
        </div>

      </div>
    </section>

    <!-- WHAT'S INCLUDED -->
    <section class="section section-alt" aria-labelledby="included-heading">
      <div class="container">
        <div class="section-head center fade-up">
          <div class="eyebrow"><span class="material-symbols-outlined">check_circle</span> Every plan includes</div>
          <h2 id="included-heading">The complete OxyFit platform</h2>
          <p class="section-sub">No feature tiers. No add-ons. Everything in one subscription.</p>
        </div>
        <div class="grid grid-3">
          <div class="card fade-up">
            <div class="card-icon"><span class="material-symbols-outlined">groups</span></div>
            <h3>All six roles</h3>
            <p>Admin, Global Manager, Branch Manager, Receptionist, View Only and the Member self-service portal.</p>
          </div>
          <div class="card fade-up">
            <div class="card-icon"><span class="material-symbols-outlined">widgets</span></div>
            <h3>All modules</h3>
            <p>Attendance, admissions, belt exams, ID cards, finance, reporting, communications and support — all included.</p>
          </div>
          <div class="card fade-up">
            <div class="card-icon"><span class="material-symbols-outlined">cloud_done</span></div>
            <h3>Secure hosted access</h3>
            <p>Your academy runs on the official OxyFit platform. No server to manage. No software to install.</p>
          </div>
        </div>
      </div>
    </section>

    <!-- SUBSCRIPTION TERMS -->
    <section class="section" id="terms" aria-labelledby="terms-heading">
      <div class="container">
        <div class="section-head fade-up">
          <div class="eyebrow"><span class="material-symbols-outlined">gavel</span> Subscription terms</div>
          <h2 id="terms-heading">How subscriptions work</h2>
        </div>
        <div class="terms-grid" data-terms-grid aria-live="polite">
          <!-- Populated by site.js from pricing.json terms -->
        </div>
      </div>
    </section>

    <!-- FAQ -->
    <section class="section section-alt" aria-labelledby="faq-heading">
      <div class="container">
        <div class="section-head center fade-up">
          <h2 id="faq-heading">Frequently asked questions</h2>
        </div>
        <div class="faq" style="max-width:760px;margin:0 auto">
          <details>
            <summary>Do all plans include the same features? <span class="material-symbols-outlined">expand_more</span></summary>
            <p>Yes. Every subscription duration — Monthly, Quarterly, Half-Yearly and Yearly — provides identical access to all OxyFit modules and all six role levels. The only difference is the billing duration and price.</p>
          </details>
          <details>
            <summary>How many branches can I add? <span class="material-symbols-outlined">expand_more</span></summary>
            <p>OxyFit Manager supports multi-branch operations out of the box. Contact us to discuss your specific branch configuration requirements during the demo or onboarding process.</p>
          </details>
          <details>
            <summary>Can I change my plan later? <span class="material-symbols-outlined">expand_more</span></summary>
            <p>Yes. You can change your billing duration at renewal time. Contact the support team before your renewal date to switch to a different plan.</p>
          </details>
          <details>
            <summary>Is GST included in the displayed prices? <span class="material-symbols-outlined">expand_more</span></summary>
            <p>No. The prices shown on this page are exclusive of GST. Applicable GST is added at the time of invoicing, in line with Indian tax regulations.</p>
          </details>
          <details>
            <summary>How do I cancel? <span class="material-symbols-outlined">expand_more</span></summary>
            <p>Cancellation requests are handled by the support team. Contact us at <a href="mailto:info@oxyfit.app">info@oxyfit.app</a> before your renewal date and we will process your cancellation. Refunds, where applicable, are processed in line with the subscription terms agreed at purchase.</p>
          </details>
          <details>
            <summary>What payment methods are accepted? <span class="material-symbols-outlined">expand_more</span></summary>
            <p>Payment is completed through UPI, net banking or bank transfer as advised by the team during onboarding. Contact us for details about your preferred payment method.</p>
          </details>
        </div>
      </div>
    </section>

    <!-- CTA -->
    <section class="section-tight">
      <div class="container">
        <div class="cta-band">
          <div>
            <h2>Have questions before subscribing?</h2>
            <p>Book a free demo — no commitment. Our team will walk you through the platform and answer any questions about pricing and setup.</p>
          </div>
          <div class="cta-actions">
            <a href="demo.php" class="btn btn-primary btn-lg"><span class="material-symbols-outlined">calendar_month</span> Book a demo</a>
            <a href="support.php" class="btn btn-secondary btn-lg"><span class="material-symbols-outlined">mail</span> Contact sales</a>
          </div>
        </div>
      </div>
    </section>

  </main>

  <!-- ===== FOOTER ===== -->

<?php oxyPublicFooter(); ?>
