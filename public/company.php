<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'company', 'active' => 'company', 'suffix' => 'Company', 'description' => 'About the company behind OxyFit — our mission, values, security approach and how to reach us.']);
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">Company</span>
      <h1>We build calm, dependable software for fitness businesses</h1>
      <p>OxyFit is created by a small, focused team who understand how busy gyms, studios and academies really run. Our goal is simple: fewer spreadsheets, fewer missed payments and more time for members.</p>
    </div>
  </section>

  <section class="section" style="padding-top:16px">
    <div class="container card-grid">
      <article class="card reveal">
        <div class="card-ico"><span class="material-symbols-outlined">flag</span></div>
        <h3>Our mission</h3>
        <p>Give every membership business — from a single studio to a multi-branch academy — the tools to run professionally without expensive complexity.</p>
      </article>
      <article class="card reveal">
        <div class="card-ico"><span class="material-symbols-outlined">handshake</span></div>
        <h3>How we work</h3>
        <p>We listen first, ship practical improvements and support every customer with clear documentation and real people on email and WhatsApp.</p>
      </article>
      <article class="card reveal">
        <div class="card-ico"><span class="material-symbols-outlined">shield_lock</span></div>
        <h3>What we protect</h3>
        <p>Your member data belongs to you. We isolate each business, limit access by role, verify payments before recording them and keep an audit trail.</p>
      </article>
    </div>
  </section>

  <section class="section section-alt">
    <div class="container" style="max-width:820px">
      <div class="section-head"><span class="eyebrow">Our principles</span><h2>Simple, secure and on your side</h2></div>
      <ul class="ticks" role="list" style="font-size:1rem;gap:14px">
        <li><span class="material-symbols-outlined">check_circle</span>Clarity over features: every screen has a clear purpose and consistent layout.</li>
        <li><span class="material-symbols-outlined">check_circle</span>Your vocabulary: plans, levels and labels follow your business type.</li>
        <li><span class="material-symbols-outlined">check_circle</span>No lock-in: export your records whenever you need them.</li>
        <li><span class="material-symbols-outlined">check_circle</span>Responsible communication: email and WhatsApp messages respect provider rules and consent.</li>
      </ul>
    </div>
  </section>

  <section class="section">
    <div class="container contact-grid">
      <div>
<?php oxyPublicContactInfo(); ?>
        <div class="info-card" style="margin-top:16px">
          <h3 style="font-size:1rem">Public resources</h3>
          <p style="margin-top:6px;color:var(--muted);font-size:0.92rem">Read the <a class="text-link" href="<?= oxyE(OXY_DOCS_URL) ?>">documentation</a>, browse the <a class="text-link" href="faq">FAQ</a> or report an issue on the <a class="text-link" href="bugs">Bug Tracker</a>.</p>
        </div>
      </div>
      <div class="form-card">
        <h2>Talk to us</h2>
        <p>We welcome questions about the product, onboarding, security reviews or partnerships.</p>
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:18px">
          <a href="contact" class="btn btn-primary">Contact the team</a>
          <a href="demo" class="btn btn-ghost">Book a demo</a>
        </div>
        <p style="margin-top:14px;color:var(--muted);font-size:0.9rem">Email <a class="text-link" href="mailto:<?= oxyE(oxyPublicContactEmail()) ?>"><?= oxyE(oxyPublicContactEmail()) ?></a> or call <a class="text-link" href="tel:<?= oxyE(oxyPublicContactPhoneE164()) ?>"><?= oxyE(oxyPublicContactPhone()) ?></a>.</p>
      </div>
    </div>
  </section>

<?php oxyPublicCta(); ?>
</main>
<?php oxyPublicFooter(); ?>
