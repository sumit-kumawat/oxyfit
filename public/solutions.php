<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'solutions.php', 'active' => 'solutions', 'suffix' => 'Solutions', 'description' => 'OxyFit for gyms, personal training studios, yoga centres, dance academies, martial arts, cricket, sports and swimming centres.']);
$solutions = oxyPublicData('solutions')['solutions'] ?? [];
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">Solutions</span>
      <h1>One system, shaped around your business</h1>
      <p>Choose your business type during setup. OxyFit adjusts its wording, levels and defaults so it feels made for you.</p>
    </div>
  </section>

  <section class="section" style="padding-top:16px">
    <div class="container">
<?php foreach ($solutions as $s): ?>
      <article class="solution reveal" id="<?= oxyE($s['id']) ?>">
        <div class="card-ico"><span class="material-symbols-outlined"><?= oxyE($s['icon']) ?></span></div>
        <div>
          <h2><?= oxyE($s['title']) ?></h2>
          <p><?= oxyE($s['summary']) ?></p>
          <ul class="ticks" role="list">
<?php foreach ($s['points'] ?? [] as $pt): ?>
            <li><span class="material-symbols-outlined">check_circle</span><?= oxyE($pt) ?></li>
<?php endforeach; ?>
          </ul>
        </div>
        <a class="btn btn-ghost btn-sm" href="demo.php?business=<?= oxyE($s['id']) ?>">Book a demo</a>
      </article>
<?php endforeach; ?>
    </div>
  </section>

<?php oxyPublicCta(); ?>
</main>
<?php oxyPublicFooter(); ?>
