<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'support', 'active' => 'company', 'suffix' => 'Contact & support', 'description' => 'Contact the OxyFit team for product questions, subscriptions, demos or technical support. Email ' . oxyPublicContactEmail() . ' or call ' . oxyPublicContactPhone() . '.']);
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">Contact</span>
      <h1>How can we help?</h1>
      <p>Questions about the product, a demo or your account — send us a message and a real person will reply.</p>
    </div>
  </section>

  <section class="section" style="padding-top:16px">
    <div class="container contact-grid">
      <div>
<?php oxyPublicContactInfo(); ?>
        <div class="info-card" style="margin-top:16px">
          <h3 style="font-size:1rem">Already a customer?</h3>
          <p style="margin-top:6px;color:var(--muted);font-size:0.92rem">Log in and open <strong>Support Tickets</strong> to track a request with your team, or choose <em>Technical support</em> in this form.</p>
          <a href="<?= OXY_LOGIN_URL ?>" class="btn btn-ghost btn-sm" style="margin-top:14px">Customer log in</a>
        </div>
      </div>
<?php oxyPublicContactForm('general', 'Send us a message', 'Every message reaches our team at ' . oxyPublicContactEmail() . '.'); ?>
    </div>
  </section>

  <section class="section section-alt">
    <div class="container">
      <div class="section-head center"><h2>Common questions</h2></div>
      <div class="faq">
        <details><summary>How quickly can we start? <span class="material-symbols-outlined">add</span></summary><p>Most businesses are running within a few days: set your plans and branches, invite staff and import members from CSV.</p></details>
        <details><summary>Can you help move our existing data? <span class="material-symbols-outlined">add</span></summary><p>Yes. Send us your member list as a spreadsheet and we will help you import it during onboarding.</p></details>
        <details><summary>Do my members need to install an app? <span class="material-symbols-outlined">add</span></summary><p>No. The member portal works in any phone or computer browser.</p></details>
        <details><summary>Where do I report a problem? <span class="material-symbols-outlined">add</span></summary><p>Use our public <a class="text-link" href="bugs">Bug Tracker</a> for website or product issues, choose <em>Technical support</em> in the form above, or use <strong>Report a Bug</strong> inside the app after logging in.</p></details>
      </div>
    </div>
  </section>
</main>
<?php oxyPublicFooter(); ?>
