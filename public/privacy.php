<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'privacy', 'active' => 'company', 'suffix' => 'Privacy policy', 'description' => 'How OxyFit collects, uses and protects personal data.']);
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">Legal</span>
      <h1>Privacy policy</h1>
      <p>How OxyFit collects, uses and protects personal data on the platform and this website.</p>
    </div>
  </section>

  <section class="section" style="padding-top:8px">
    <div class="container prose">
      <p class="updated">Last updated: December 2026</p>

      <h2>1. Who we are</h2>
      <?php $oxyPublicHostLabel = preg_replace('/^www\./i', '', (string)(parse_url(OXY_PUBLIC_URL, PHP_URL_HOST) ?: 'www.oxyfit.org')); ?>
      <p>OxyFit ("we", "us") provides the OxyFit membership management platform and this website at <a href="<?= oxyE(OXY_PUBLIC_URL) ?>"><?= oxyE($oxyPublicHostLabel) ?></a>. This policy explains what information we collect, why, and the choices you have.</p>

      <h2>2. Information we collect</h2>
      <p><strong>From subscribing businesses.</strong> Business and branch details, staff names, contact details and roles, and the member, attendance and payment records the business chooses to store.</p>
      <p><strong>From members.</strong> Details entered in the member portal or admission form, such as name, contact details, photo, plan, payment references and support requests.</p>
      <p><strong>From website visitors.</strong> The name, email, phone and message you submit through our forms, and standard server logs (IP address, browser, pages visited).</p>

      <h2>3. How we use it</h2>
      <ul>
        <li>To run the platform and the features a business has enabled.</li>
        <li>To reply to enquiries, demo requests and support tickets.</li>
        <li>To send service messages such as renewal reminders and security notices.</li>
        <li>To fix problems and improve the product, using aggregated data where possible.</li>
        <li>To meet legal and tax obligations.</li>
      </ul>

      <h2>4. Businesses and their members</h2>
      <p>For member data stored by a subscribing business, that business is the data controller and OxyFit processes the data on its behalf. Businesses are responsible for obtaining any consent required, including from parents or guardians of minors.</p>

      <h2>5. Security</h2>
      <ul>
        <li>Encrypted connections (HTTPS) for data in transit.</li>
        <li>Role-based access so staff only see what their role allows.</li>
        <li>Separated data for each organisation and audit logs of sensitive actions.</li>
        <li>Card numbers are never stored by OxyFit.</li>
      </ul>
      <p>No system is completely secure, but we work to protect your data and will notify affected customers of any serious incident.</p>

      <h2>6. Sharing</h2>
      <p>We do not sell or rent personal data. We share it only with service providers that help us run the platform (for example hosting, email and messaging providers chosen by the business), when the law requires it, or as part of a business transfer under equivalent protections.</p>

      <h2>7. Retention and your rights</h2>
      <p>We keep data while a subscription is active and for a reasonable period afterwards to meet legal obligations. You can ask to access, correct, export or delete your data by writing to <a href="mailto:<?= oxyE(oxyPublicContactEmail()) ?>"><?= oxyE(oxyPublicContactEmail()) ?></a>. Members should usually contact their business first, as it controls their records.</p>

      <h2>8. Cookies</h2>
      <p>We use only the cookies needed to keep you signed in, remember basic preferences and protect forms from abuse. We do not use advertising or third-party tracking cookies. See our <a href="cookie">Cookie Policy</a> for details.</p>

      <h2>9. Changes and contact</h2>
      <p>We will post any changes on this page with a new date. Questions? Email <a href="mailto:<?= oxyE(oxyPublicContactEmail()) ?>"><?= oxyE(oxyPublicContactEmail()) ?></a>, call <?= oxyE(oxyPublicContactPhone()) ?>, or use our <a href="support">contact form</a>.</p>
    </div>
  </section>
</main>
<?php oxyPublicFooter(); ?>
