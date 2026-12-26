<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'features', 'active' => 'features', 'suffix' => 'Features', 'description' => 'Every OxyFit feature: members, attendance, classes, payments, GST receipts, finance, CRM, WhatsApp, roles, ID cards and the member portal.']);
$features = oxyPublicData('features')['categories'] ?? [];
$total = array_sum(array_map(fn($c) => count($c['items'] ?? []), $features));
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">Features</span>
      <h1>Everything you need to run a membership business</h1>
      <p><?= (int)$total ?> features across <?= count($features) ?> modules — all part of one connected platform. Search or open a section to see how each one works.</p>
    </div>
  </section>

  <section class="section" style="padding-top:16px">
    <div class="container" data-feature-explorer>
      <div class="acc-tools">
        <label class="acc-search"><span class="material-symbols-outlined">search</span><span class="sr-only">Search features</span><input type="search" placeholder="Search features, e.g. QR, UPI or payslip" data-feature-search></label>
        <button type="button" class="acc-toggle-all" data-toggle-all>Expand all</button>
      </div>
<?php foreach ($features as $i => $c): ?>
      <details class="acc" id="<?= oxyE($c['id']) ?>"<?= $i === 0 ? ' open' : '' ?>>
        <summary>
          <span class="acc-ico"><span class="material-symbols-outlined"><?= oxyE($c['icon']) ?></span></span>
          <span class="acc-title"><strong><?= oxyE($c['title']) ?></strong><small><?= oxyE($c['summary']) ?></small></span>
          <span class="acc-count"><?= count($c['items'] ?? []) ?> features</span>
          <span class="material-symbols-outlined acc-chev">expand_more</span>
        </summary>
        <div class="acc-body">
<?php foreach ($c['items'] ?? [] as $it): ?>
          <div class="acc-item"><strong><span class="material-symbols-outlined">check_circle</span><span data-hl><?= oxyE($it['name']) ?></span></strong><p data-hl><?= oxyE($it['description']) ?></p></div>
<?php endforeach; ?>
        </div>
      </details>
<?php endforeach; ?>
      <p class="acc-empty" data-feature-empty hidden>No features match your search. <a class="text-link" href="support?type=general">Ask us instead</a></p>
    </div>
  </section>

<?php oxyPublicCta(); ?>
</main>
<?php oxyPublicFooter(); ?>
