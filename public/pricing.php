<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'pricing', 'active' => 'pricing', 'suffix' => 'Pricing', 'description' => 'OxyFit pricing: one plan with every feature, from ₹1,799 per month. Save with quarterly, half-yearly or yearly billing.']);
$pricing = oxyPublicData('pricing');
$plans = oxyPublicPlans();
$features = oxyPublicData('features')['categories'] ?? [];
$popular = null;
foreach ($plans as $p) { if (!empty($p['popular'])) { $popular = $p; break; } }
$popular = $popular ?: ($plans[0] ?? null);
$jsonPlans = json_encode(['baseMonthly' => $pricing['baseMonthly'] ?? 0, 'plans' => array_map(fn($p) => array_intersect_key($p, array_flip(['id', 'name', 'months', 'price', 'badge', 'popular', 'summary'])), $plans)], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
?>
<main id="main">
  <section class="page-hero center">
    <div class="container">
      <span class="eyebrow">Pricing</span>
      <h1>Simple pricing. Every feature included.</h1>
      <p>One plan for your whole business. Pick how often you want to pay — longer billing cycles cost less per month.</p>
    </div>
  </section>

  <section class="section" style="padding-top:8px" data-pricing>
    <div class="container">
      <div style="text-align:center">
        <div class="cycle-switch" role="group" aria-label="Billing cycle">
<?php foreach ($plans as $p): ?>
          <button type="button" data-cycle="<?= oxyE($p['id']) ?>" aria-pressed="<?= $popular && $p['id'] === $popular['id'] ? 'true' : 'false' ?>"><?= oxyE($p['name']) ?><?php if (!empty($p['badge'])): ?><span class="cs-badge"><?= oxyE($p['badge']) ?></span><?php endif; ?></button>
<?php endforeach; ?>
        </div>
      </div>

      <div class="price-wrap">
        <div class="price-card">
<?php if ($popular): ?>
          <span class="plan-badge" data-plan-badge<?= empty($popular['badge']) ? ' hidden' : '' ?>><?= oxyE($popular['badge'] ?? '') ?></span>
          <div class="plan-name" data-plan-name><?= oxyE($popular['name']) ?> plan</div>
          <div class="price-figure"><strong data-plan-price><?= oxyE(oxyMoney($popular['price'])) ?></strong><span data-plan-period><?= (int)$popular['months'] === 1 ? '/ month' : '/ ' . (int)$popular['months'] . ' months' ?></span></div>
          <p class="price-meta" data-plan-meta><?= (int)$popular['months'] === 1 ? 'Billed monthly.' : 'Works out to ' . oxyE(oxyMoney($popular['perMonth'])) . ' / month.' ?><?php if ($popular['saving'] > 0): ?> <span class="save">You save <?= oxyE(oxyMoney($popular['saving'])) ?>.</span><?php endif; ?></p>
          <p style="margin-top:6px;color:var(--muted);font-size:0.9rem" data-plan-summary><?= oxyE($popular['summary'] ?? '') ?></p>
          <a href="demo?plan=<?= oxyE($popular['id']) ?>" class="btn btn-primary btn-lg" data-plan-cta>Get started</a>
          <a href="support?type=subscription" class="btn btn-ghost" style="margin-top:10px">Talk to sales</a>
          <p class="price-note"><?= oxyE($pricing['taxNote'] ?? '') ?></p>
<?php endif; ?>
        </div>
        <div class="price-included">
          <h3>Included in every plan</h3>
          <ul class="ticks" role="list">
<?php foreach ($pricing['included'] ?? [] as $inc): ?>
            <li><span class="material-symbols-outlined">check_circle</span><?= oxyE($inc) ?></li>
<?php endforeach; ?>
          </ul>
          <p style="margin-top:20px;font-size:0.9rem;color:var(--muted)"><?= oxyE($pricing['billingNote'] ?? '') ?></p>
        </div>
      </div>

      <table class="plan-table" aria-label="Billing options">
        <thead><tr><th>Billing cycle</th><th>Price</th><th>Per month</th><th>You save</th></tr></thead>
        <tbody>
<?php foreach ($plans as $p): ?>
          <tr data-plan-row="<?= oxyE($p['id']) ?>" tabindex="0" role="button" style="cursor:pointer"<?= $popular && $p['id'] === $popular['id'] ? ' class="is-current"' : '' ?>>
            <td><strong><?= oxyE($p['name']) ?></strong></td>
            <td class="num"><?= oxyE(oxyMoney($p['price'])) ?></td>
            <td><?= oxyE(oxyMoney($p['perMonth'])) ?></td>
            <td><?= $p['saving'] > 0 ? oxyE(oxyMoney($p['saving'])) : '—' ?></td>
          </tr>
<?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <script type="application/json" id="pricing-data"><?= $jsonPlans ?></script>
  </section>

  <section class="section section-alt">
    <div class="container" data-feature-explorer>
      <div class="section-head center">
        <span class="eyebrow">What you get</span>
        <h2>Every feature, explained</h2>
        <p>Open any section to see what is included and how it works.</p>
      </div>
      <div class="acc-tools">
        <label class="acc-search"><span class="material-symbols-outlined">search</span><span class="sr-only">Search features</span><input type="search" placeholder="Search features, e.g. WhatsApp or GST" data-feature-search></label>
        <button type="button" class="acc-toggle-all" data-toggle-all>Expand all</button>
      </div>
<?php foreach ($features as $c): ?>
      <details class="acc" id="<?= oxyE($c['id']) ?>">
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
      <p class="acc-empty" data-feature-empty hidden>No features match your search.</p>
    </div>
  </section>

  <section class="section">
    <div class="container">
      <div class="section-head center"><h2>Pricing questions</h2></div>
      <div class="faq">
<?php foreach ($pricing['faq'] ?? [] as $f): ?>
        <details><summary><?= oxyE($f['q']) ?> <span class="material-symbols-outlined">add</span></summary><p><?= oxyE($f['a']) ?></p></details>
<?php endforeach; ?>
      </div>
    </div>
  </section>

<?php oxyPublicCta(); ?>
</main>
<?php oxyPublicFooter(); ?>
