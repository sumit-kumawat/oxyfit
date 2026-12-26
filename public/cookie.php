<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'cookie', 'active' => 'company', 'suffix' => 'Cookie policy', 'description' => 'How OxyFit uses cookies and similar technologies on the website and platform.']);
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">Legal</span>
      <h1>Cookie policy</h1>
      <p>How OxyFit uses cookies, local storage and similar technologies.</p>
    </div>
  </section>

  <section class="section" style="padding-top:8px">
    <div class="container prose">
      <p class="updated">Last updated: December 2026</p>

      <h2>1. What are cookies?</h2>
      <p>Cookies are small files stored by your browser. They help websites remember your choices, keep you securely signed in and protect forms from abuse. Similar technologies such as browser local storage can serve the same purpose.</p>

      <h2>2. Cookies we use</h2>
      <ul>
        <li><strong>Essential cookies:</strong> required to keep you signed in, protect your session and prevent cross-site request forgery.</li>
        <li><strong>Security cookies:</strong> short-lived values used to verify forms and limit automated abuse, such as our arithmetic security check and rate limiting.</li>
        <li><strong>Preference storage:</strong> basic interface choices such as a collapsed menu or setup progress may be stored locally on your device.</li>
      </ul>

      <h2>3. What we do not use</h2>
      <p>We do not use advertising cookies, cross-site tracking pixels or third-party analytics that follow you across other websites. Embedded payment gateway pages may set their own cookies when you choose to pay through them, under that provider's policy.</p>

      <h2>4. Managing cookies</h2>
      <p>You can block or delete cookies in your browser settings. Blocking essential cookies will prevent you from signing in to the platform or submitting protected forms.</p>

      <h2>5. More information</h2>
      <p>Read our <a href="privacy">Privacy Policy</a> for how we handle personal data, or contact us at <a href="mailto:<?= oxyE(oxyPublicContactEmail()) ?>"><?= oxyE(oxyPublicContactEmail()) ?></a> with any questions.</p>
    </div>
  </section>
</main>
<?php oxyPublicFooter(); ?>
