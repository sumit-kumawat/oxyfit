<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'index.php', 'active' => '']);
$features = oxyPublicData('features')['categories'] ?? [];
$solutions = oxyPublicData('solutions')['solutions'] ?? [];
$plans = oxyPublicPlans();
$monthly = $plans[0] ?? null;
$lowest = $plans ? min(array_column($plans, 'perMonth')) : 0;
$featureCount = array_sum(array_map(fn($c) => count($c['items'] ?? []), $features));
$highlight = array_slice($features, 0, 6);
?>
<main id="main">
  <section class="hero">
    <div class="container hero-grid">
      <div>
        <span class="eyebrow"><span class="material-symbols-outlined">bolt</span> Membership management software</span>
        <h1>Run your <span class="rotator" data-rotator='["gym","studio","academy","sports club"]'><span class="rotator-word">gym</span></span><br>without the paperwork.</h1>
        <p class="hero-lede">OxyFit brings members, attendance, fees, payments, enquiries and WhatsApp into one simple system — for one branch or many.</p>
        <div class="hero-actions">
          <a href="demo" class="btn btn-primary btn-lg"><span class="material-symbols-outlined">calendar_month</span> Book a free demo</a>
          <a href="pricing" class="btn btn-ghost btn-lg">See pricing</a>
        </div>
        <ul class="hero-points" role="list">
          <li><span class="material-symbols-outlined">check_circle</span> Every feature in every plan</li>
          <li><span class="material-symbols-outlined">check_circle</span> No setup fee</li>
          <li><span class="material-symbols-outlined">check_circle</span> Works on any phone or computer</li>
        </ul>
      </div>
      <div class="hero-visual">
        <div class="browser">
          <div class="browser-bar"><i></i><i></i><i></i></div>
          <img src="assets/img/preview-dashboard.jpg" alt="OxyFit dashboard showing members, revenue, dues and attendance" width="1200" height="703" fetchpriority="high">
        </div>
        <div class="float-card float-a"><span class="material-symbols-outlined">verified</span><div><strong>Payment approved</strong><small>Receipt sent on WhatsApp</small></div></div>
        <div class="float-card float-b"><span class="material-symbols-outlined">qr_code_scanner</span><div><strong>Checked in</strong><small>QR scan at the front desk</small></div></div>
      </div>
    </div>
  </section>

  <section class="biz-strip" aria-label="Businesses OxyFit is built for">
    <div class="container">
      <p>Built for every kind of membership business</p>
      <div class="biz-list">
<?php foreach ($solutions as $s): ?>
        <a href="solutions#<?= oxyE($s['id']) ?>"><span class="material-symbols-outlined"><?= oxyE($s['icon']) ?></span><?= oxyE($s['title']) ?></a>
<?php endforeach; ?>
      </div>
    </div>
  </section>

  <section class="section">
    <div class="container">
      <div class="section-head center reveal">
        <span class="eyebrow">Everything in one place</span>
        <h2>The tools you use every day, working together</h2>
        <p>Stop switching between registers, spreadsheets and chat apps. Every module shares the same member record.</p>
      </div>
      <div class="card-grid">
<?php foreach ($highlight as $c): ?>
        <article class="card reveal">
          <div class="card-ico"><span class="material-symbols-outlined"><?= oxyE($c['icon']) ?></span></div>
          <h3><?= oxyE($c['title']) ?></h3>
          <p><?= oxyE($c['summary']) ?></p>
          <a class="text-link" href="features#<?= oxyE($c['id']) ?>">Learn more <span class="material-symbols-outlined">arrow_forward</span></a>
        </article>
<?php endforeach; ?>
      </div>
      <p style="text-align:center;margin-top:32px"><a href="features" class="btn btn-ghost">View all <?= (int)$featureCount ?> features</a></p>
    </div>
  </section>

  <section class="section section-alt">
    <div class="container">
      <div class="section-head center reveal">
        <span class="eyebrow">Get started</span>
        <h2>Live in days, not months</h2>
      </div>
      <div class="steps">
        <div class="step reveal"><h3>Tell us about your business</h3><p>Pick your business type. OxyFit sets the right wording, levels and defaults for you.</p></div>
        <div class="step reveal"><h3>Add plans, branches and staff</h3><p>Set your own fees, add branches and invite staff with the right role for each person.</p></div>
        <div class="step reveal"><h3>Bring members in</h3><p>Import your existing members from CSV or share the online admission form.</p></div>
      </div>
    </div>
  </section>

  <section class="section">
    <div class="container">
      <div class="stats">
        <div class="stat reveal"><strong><?= count($features) ?></strong><span>connected modules</span></div>
        <div class="stat reveal"><strong>7</strong><span>ready-made roles</span></div>
        <div class="stat reveal"><strong><?= count($solutions) ?></strong><span>business types</span></div>
        <div class="stat reveal"><strong><?= oxyE(oxyMoney($lowest)) ?></strong><span>per month, billed yearly</span></div>
      </div>
    </div>
  </section>

  <section class="section section-alt">
    <div class="container" style="display:grid;gap:28px;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));align-items:center">
      <div class="reveal">
        <span class="eyebrow">Simple pricing</span>
        <h2 style="font-size:clamp(1.8rem,3vw,2.4rem);margin-top:10px">One plan. Every feature.</h2>
        <p style="margin-top:14px;color:var(--muted)">Start at <?= $monthly ? oxyE(oxyMoney($monthly['price'])) : '' ?> per month. Choose quarterly, half-yearly or yearly billing to save more.</p>
        <a href="pricing" class="btn btn-primary" style="margin-top:22px">Compare billing options</a>
      </div>
      <ul class="ticks reveal" role="list" style="font-size:1rem">
<?php foreach (oxyPublicData('pricing')['included'] ?? [] as $inc): ?>
        <li><span class="material-symbols-outlined">check_circle</span><?= oxyE($inc) ?></li>
<?php endforeach; ?>
      </ul>
    </div>
  </section>

<?php oxyPublicInstagramGallery(); ?>

<?php oxyPublicCta(); ?>
</main>
<?php oxyPublicFooter(); ?>
