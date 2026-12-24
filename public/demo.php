<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'demo.php', 'active' => '', 'suffix' => 'Book a demo', 'description' => 'Book a free 30-minute OxyFit demo. See members, attendance, payments, CRM and WhatsApp working with your own setup.']);
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">Free demo</span>
      <h1>See OxyFit working for your business</h1>
      <p>A 30-minute video walkthrough, tailored to your business type. No obligation and no card required.</p>
    </div>
  </section>

  <section class="section" style="padding-top:16px">
    <div class="container contact-grid">
      <div>
        <div class="info-card">
          <h3 style="font-size:1.05rem;margin-bottom:6px">What we will cover</h3>
          <ul class="ticks" role="list">
            <li><span class="material-symbols-outlined">check_circle</span>Setting up your plans, fees and branches</li>
            <li><span class="material-symbols-outlined">check_circle</span>Admissions, attendance and QR check-in</li>
            <li><span class="material-symbols-outlined">check_circle</span>Online payments, verification and GST receipts</li>
            <li><span class="material-symbols-outlined">check_circle</span>Enquiries, reminders and WhatsApp messages</li>
            <li><span class="material-symbols-outlined">check_circle</span>Roles for managers, front desk and trainers</li>
          </ul>
        </div>
        <div style="margin-top:16px"><?php oxyPublicContactInfo(); ?></div>
      </div>
<?php oxyPublicContactForm('demo', 'Request your demo', 'Tell us a little about your business and we will suggest a time that suits you.'); ?>
    </div>
  </section>
</main>
<?php oxyPublicFooter(); ?>
