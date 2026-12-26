<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'about', 'active' => 'company', 'suffix' => 'About', 'description' => 'OxyFit builds simple, reliable membership management software for fitness and sports businesses.']);
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">About OxyFit</span>
      <h1>Software that lets owners get back to coaching</h1>
      <p>OxyFit started with a simple goal: replace registers, spreadsheets and scattered chats with one dependable system that any member of staff can use on day one.</p>
    </div>
  </section>

  <section class="section" style="padding-top:16px">
    <div class="container card-grid">
      <article class="card reveal"><div class="card-ico"><span class="material-symbols-outlined">touch_app</span></div><h3>Simple by default</h3><p>Every screen follows the same layout, so front-desk staff, trainers and managers learn it once and use it everywhere.</p></article>
      <article class="card reveal"><div class="card-ico"><span class="material-symbols-outlined">verified_user</span></div><h3>Secure by design</h3><p>Role-based access, separated organisation data, audited actions and payments that are only confirmed after verification.</p></article>
      <article class="card reveal"><div class="card-ico"><span class="material-symbols-outlined">tune</span></div><h3>Made to fit</h3><p>Your fees, your levels, your wording and your branches. OxyFit adapts to how you already run your business.</p></article>
    </div>
  </section>

  <section class="section section-alt">
    <div class="container" style="max-width:820px">
      <div class="section-head"><span class="eyebrow">How we work</span><h2>Straightforward, real support</h2></div>
      <ul class="ticks" role="list" style="font-size:1rem;gap:14px">
        <li><span class="material-symbols-outlined">check_circle</span>One connected platform with every module ready when you need it.</li>
        <li><span class="material-symbols-outlined">check_circle</span>Your data stays yours, and you can export it whenever you like.</li>
        <li><span class="material-symbols-outlined">check_circle</span>Onboarding help is included, and email support is answered by real people.</li>
      </ul>
    </div>
  </section>

<?php oxyPublicCta(); ?>
</main>
<?php oxyPublicFooter(); ?>
