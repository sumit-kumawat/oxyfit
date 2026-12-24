<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['suffix' => 'Features & Role Permissions', 'tagline' => '', 'description' => 'Explore every capability OxyFit Manager offers and see which roles can access each feature with the interactive RBAC matrix.']);
?>

  <!-- ===== MAIN ===== -->
  <main id="main">

    <!-- PAGE HERO -->
    <section class="page-hero" aria-labelledby="page-heading">
      <div class="container">
        <nav class="breadcrumb" aria-label="Breadcrumb">
          <a href="index.php">Home</a>
          <span class="material-symbols-outlined">chevron_right</span>
          <span aria-current="page">Features</span>
        </nav>
        <div class="eyebrow"><span class="material-symbols-outlined">verified_user</span> Role-based access control</div>
        <h1 id="page-heading">Features &amp; role permissions</h1>
        <p class="lede">Every capability OxyFit Manager offers, mapped to the six roles it ships with. Search, expand and explore to find exactly what each person can do.</p>
        <div style="display:flex;flex-wrap:wrap;gap:12px;margin-top:22px">
          <div class="badge badge-red"><span class="material-symbols-outlined">groups</span> <span data-matrix-total>60+</span> capabilities across <span data-matrix-cats>11</span> categories</div>
          <div class="badge badge-slate">Same features on every plan</div>
        </div>
      </div>
    </section>

    <!-- MATRIX -->
    <section class="section" aria-labelledby="matrix-heading">
      <div class="container">
        <h2 class="sr-only" id="matrix-heading">Feature & permission matrix</h2>

        <!-- Toolbar -->
        <div class="matrix-toolbar glass-panel" id="matrix-toolbar">
          <div class="search-wrap">
            <span class="material-symbols-outlined" aria-hidden="true">search</span>
            <input
              class="search-input"
              type="search"
              placeholder="Search capabilities — e.g. &quot;attendance&quot;, &quot;fees&quot;, &quot;ID cards&quot;"
              aria-label="Search capabilities"
              id="feature-search" data-matrix-search>
          </div>
          <div class="toolbar-actions">
            <button class="btn btn-secondary btn-sm" id="expand-all" data-matrix-expand>
              <span class="material-symbols-outlined">unfold_more</span> Expand all
            </button>
            <button class="btn btn-secondary btn-sm" id="collapse-all" data-matrix-collapse>
              <span class="material-symbols-outlined">unfold_less</span> Collapse all
            </button>
          </div>
        </div>

        <!-- Legend -->
        <div class="legend" id="matrix-legend" role="list" aria-label="Legend">
          <div class="legend-item" role="listitem">
            <span class="flag flag--on"><span class="material-symbols-outlined">check_circle</span> Available</span>
            Role has access to this feature
          </div>
          <div class="legend-item" role="listitem">
            <span class="flag flag--off"><span class="material-symbols-outlined">remove_circle</span> Not available</span>
            Role does not have access
          </div>
        </div>

        <!-- Live region for screen readers -->
        <div class="sr-only" role="status" aria-live="polite" data-matrix-live></div>

        <!-- Matrix -->
        <div class="matrix-scroll" id="matrix-scroll">
          <div class="matrix" id="feature-matrix" data-matrix role="region" aria-label="Feature matrix — loading">
            <!-- Populated by site.js from data/features.json -->
          </div>
        </div>

        <!-- Empty state -->
        <div class="matrix-empty hidden" data-matrix-empty role="alert">
          No capabilities match your search. Try a different keyword.
        </div>

        <!-- Notes -->
        <div class="matrix-note hidden" id="matrix-note" data-matrix-notes hidden>
          <!-- Populated by site.js -->
        </div>

        <div class="notice" style="margin-top:24px">
          <span class="material-symbols-outlined">info</span>
          <span>All six roles — including the Member portal — are included on <strong>every subscription plan</strong>. <a href="pricing.php" class="card-link" style="display:inline-flex">View pricing <span class="material-symbols-outlined">arrow_forward</span></a></span>
        </div>
      </div>
    </section>

    <!-- CTA BAND -->
    <section class="section-tight">
      <div class="container">
        <div class="cta-band">
          <div>
            <h2>Like what you see?</h2>
            <p>Every plan includes the full feature set shown above. Choose the billing duration that suits your academy.</p>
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
