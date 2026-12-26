<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'terms', 'active' => 'company', 'suffix' => 'Terms of service', 'description' => 'The terms that apply to OxyFit subscriptions and use of the platform.']);
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">Legal</span>
      <h1>Terms of service</h1>
      <p>The terms that apply when your business subscribes to and uses OxyFit.</p>
    </div>
  </section>

  <section class="section" style="padding-top:8px">
    <div class="container prose">
      <p class="updated">Last updated: December 2026</p>

      <h2>1. The service</h2>
      <p>OxyFit is a hosted membership management platform. Your subscription covers the modules agreed during onboarding and is described in your order confirmation or quote.</p>

      <h2>2. Accounts</h2>
      <p>The subscribing business is responsible for its users, for keeping passwords safe and for the accuracy of the data it enters. Administrators decide which staff and members get access and with which role.</p>

      <h2>3. Billing and renewal</h2>
      <ul>
        <li>Subscriptions are billed in advance for the chosen cycle (monthly, quarterly, half-yearly or yearly).</li>
        <li>Subscriptions renew at the end of each cycle at the current price for that cycle unless cancelled before the renewal date.</li>
        <li>Applicable taxes are added as shown on your invoice or order confirmation.</li>
        <li>Payment is by the method agreed during onboarding, such as UPI, net banking or bank transfer.</li>
      </ul>

      <h2>4. Cancellation</h2>
      <p>You can cancel by writing to <a href="mailto:<?= oxyE(oxyPublicContactEmail()) ?>"><?= oxyE(oxyPublicContactEmail()) ?></a> before your renewal date. Access continues until the end of the paid cycle. Refunds, where applicable, follow the terms agreed at purchase. Contact <a href="contact">our team</a> for subscription options or billing questions.</p>

      <h2>5. Your data</h2>
      <p>You own the data you store in OxyFit. You can export it at any time. After cancellation we keep it for a limited period so you can export it, then delete it, unless the law requires us to keep it longer.</p>

      <h2>6. Acceptable use</h2>
      <p>Do not use OxyFit to send spam, store unlawful content, break the law, or attempt to access other organisations' data or disrupt the service. Messages sent through WhatsApp or email must follow those providers' policies.</p>

      <h2>7. Availability and changes</h2>
      <p>We work to keep OxyFit available and secure, and may improve or change features over time. We will give notice of changes that materially reduce the service.</p>

      <h2>8. Liability</h2>
      <p>To the extent permitted by law, OxyFit is not liable for indirect or consequential losses, and our total liability is limited to the fees paid for the twelve months before the claim.</p>

      <h2>9. Contact</h2>
      <p>Questions about these terms: <a href="mailto:<?= oxyE(oxyPublicContactEmail()) ?>"><?= oxyE(oxyPublicContactEmail()) ?></a> or <a href="support">contact us</a>.</p>
    </div>
  </section>
</main>
<?php oxyPublicFooter(); ?>
