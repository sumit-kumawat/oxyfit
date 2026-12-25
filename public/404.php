<?php
require __DIR__ . '/_layout.php';
http_response_code(404);
oxyPublicHeader(['file' => 'index', 'active' => '', 'suffix' => 'Page not found', 'baseHref' => oxyPublicFolderUrl(), 'description' => 'The page you were looking for could not be found.']);
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">Error 404</span>
      <h1>We couldn't find that page</h1>
      <p>The address may be mistyped, or the page has moved. Try one of these instead.</p>
      <p style="margin-top:22px;display:flex;gap:10px;flex-wrap:wrap;justify-content:center">
        <a href="./" class="btn btn-primary">Go to the home page</a>
        <a href="features" class="btn btn-ghost">Explore features</a>
        <a href="support" class="btn btn-ghost">Contact us</a>
      </p>
    </div>
  </section>
</main>
<?php oxyPublicFooter(); ?>
