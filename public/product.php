<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'product', 'active' => 'product', 'suffix' => 'Product overview', 'description' => 'OxyFit product overview: one connected workspace for members, attendance, fees, payments, CRM, communication, staff, branches and reporting.']);
$features = oxyPublicData('features')['categories'] ?? [];
$solutions = oxyPublicData('solutions')['solutions'] ?? [];
$total = array_sum(array_map(fn($c) => count($c['items'] ?? []), $features));
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">Product overview</span>
      <h1>One workspace for every part of your membership business</h1>
      <p>OxyFit connects front desk, coaching, finance and communication around a single member record. Everyone sees the right data for their role, and every branch stays in sync.</p>
      <p style="margin-top:22px;display:flex;gap:10px;flex-wrap:wrap">
        <a href="demo" class="btn btn-primary">Book a free demo</a>
        <a href="features" class="btn btn-ghost">View all features</a>
      </p>
    </div>
  </section>

  <section class="section" style="padding-top:16px">
    <div class="container">
      <div class="section-head center reveal">
        <span class="eyebrow">How it fits together</span>
        <h2>From first enquiry to renewal</h2>
      </div>
      <div class="steps">
        <div class="step reveal"><h3>Capture and admit</h3><p>Track enquiries in the CRM and convert them into admissions. Share an online admission form or import existing members.</p></div>
        <div class="step reveal"><h3>Run the day</h3><p>Mark attendance with QR check-in, manage classes and schedules, and keep staff and branches organised.</p></div>
        <div class="step reveal"><h3>Get paid accurately</h3><p>Verify UPI and bank transfers, reconcile payments, issue receipts or tax invoices and track dues with reminders.</p></div>
        <div class="step reveal"><h3>Keep everyone informed</h3><p>Send email and WhatsApp updates through configurable templates, automations and notifications.</p></div>
      </div>
    </div>
  </section>

  <section class="section section-alt">
    <div class="container">
      <div class="section-head center reveal">
        <span class="eyebrow">Modules</span>
        <h2><?= (int)$total ?> features across <?= count($features) ?> connected modules</h2>
        <p>Each business type gets the right vocabulary and defaults from day one — from Fitness Level for gyms to Belt for martial arts academies.</p>
      </div>
      <div class="card-grid">
<?php foreach ($features as $c): ?>
        <article class="card reveal">
          <div class="card-ico"><span class="material-symbols-outlined"><?= oxyE($c['icon']) ?></span></div>
          <h3><?= oxyE($c['title']) ?></h3>
          <p><?= oxyE($c['summary']) ?></p>
          <a class="text-link" href="features#<?= oxyE($c['id']) ?>">See details <span class="material-symbols-outlined">arrow_forward</span></a>
        </article>
<?php endforeach; ?>
      </div>
    </div>
  </section>

  <section class="section">
    <div class="container" style="display:grid;gap:28px;grid-template-columns:repeat(auto-fit,minmax(280px,1fr))">
      <article class="card reveal">
        <div class="card-ico"><span class="material-symbols-outlined">groups</span></div>
        <h3>Buy-in from day one</h3>
        <p>Front desk, managers, trainers and owners each get a role with only the permissions they need. Screens stay simple and consistent everywhere.</p>
      </article>
      <article class="card reveal">
        <div class="card-ico"><span class="material-symbols-outlined">shield_lock</span></div>
        <h3>Isolated and audited</h3>
        <p>Each organisation is separated at the server, sessions are validated against the configured tenant host and sensitive actions are recorded in the audit log.</p>
      </article>
      <article class="card reveal">
        <div class="card-ico"><span class="material-symbols-outlined">devices</span></div>
        <h3>Works everywhere</h3>
        <p>Use OxyFit on desktop, tablet, laptop or phone. Member portals and admission forms work in any modern browser without installing anything.</p>
      </article>
    </div>
  </section>

  <section class="section section-alt">
    <div class="container">
      <div class="section-head center reveal">
        <span class="eyebrow">Business types</span>
        <h2>Shaped around how you already work</h2>
      </div>
      <div class="biz-list" style="display:flex;flex-wrap:wrap;gap:10px;justify-content:center">
<?php foreach ($solutions as $s): ?>
        <a class="btn btn-ghost btn-sm" href="solutions#<?= oxyE($s['id']) ?>"><span class="material-symbols-outlined"><?= oxyE($s['icon']) ?></span> <?= oxyE($s['title']) ?></a>
<?php endforeach; ?>
      </div>
      <p style="text-align:center;margin-top:32px">Need a closer look? <a class="text-link" href="demo">Book a demo</a> and we will tailor the walkthrough to your business.</p>
    </div>
  </section>

<?php oxyPublicCta(); ?>
</main>
<?php oxyPublicFooter(); ?>
