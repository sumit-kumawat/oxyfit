<?php
/**
 * Shared layout for the public website (/public). Branding (name, logo, favicon,
 * theme colour, contact email) comes from the same config as the app; when the app
 * is not installed yet the OxyFit defaults are used.
 */

function oxyPublicBranding(): array {
    static $brand = null;
    if ($brand !== null) {
        return $brand;
    }
    $brand = [];
    $root = dirname(__DIR__);
    if (is_file($root . '/config/installed.lock') && is_file($root . '/config/database.php')) {
        try {
            require_once $root . '/config/app.php';
            require_once $root . '/includes/db.php';
            $brand = getPublicBrandingPayload(getDB()) ?: [];
        } catch (Throwable $e) {
            error_log('[public site] branding unavailable: ' . $e->getMessage());
            $brand = [];
        }
    }
    return $brand;
}

/** App-relative asset paths (assets/…, uploads/…) live one level above /public. */
function oxyPublicAssetUrl(string $url, string $fallback): string {
    $url = trim($url);
    if ($url === '' || strpos($url, '..') !== false) return $fallback;
    if (preg_match('#^https?://#i', $url)) return $url;
    if ($url[0] === '/' && substr($url, 0, 2) !== '//') return $url;
    if (preg_match('#^(assets|uploads)/[A-Za-z0-9._~\-/% ]+$#', $url)) return '../' . $url;
    return $fallback;
}

function oxyPublicHeader(array $page): void {
    $b = oxyPublicBranding();
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $title = trim((string)($b['appTitle'] ?? '')) ?: 'OxyFit Manager';
    $pageTitle = $title . (!empty($page['suffix']) ? ' — ' . $page['suffix'] : (!empty($page['tagline']) ? ' — ' . $page['tagline'] : ''));
    $logo = oxyPublicAssetUrl((string)($b['logoUrl'] ?? ''), 'assets/img/oxyfit-logo.png');
    $favicon = oxyPublicAssetUrl((string)($b['faviconUrl'] ?? ($b['appIcon'] ?? '')), 'assets/img/oxyfit-icon.png');
    $color = preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)($b['primaryColor'] ?? '')) ? $b['primaryColor'] : '#d90429';
    $GLOBALS['oxyPublicChrome'] = [
        'pbTitleHtml' => $e($title), 'pbTitleAttr' => $e($title), 'pbLogoAttr' => $e($logo),
        'pbEmailAttr' => $e(trim((string)($b['contactEmail'] ?? '')) ?: 'info@oxyfit.app'),
        'pbEmailHtml' => $e(trim((string)($b['contactEmail'] ?? '')) ?: 'info@oxyfit.app'),
    ];
    extract($GLOBALS['oxyPublicChrome']);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $e($pageTitle) ?></title>
<?php if (!empty($page['description'])): ?>
  <meta name="description" content="<?= $e($page['description']) ?>">
<?php endif; ?>
  <link rel="icon" type="image/png" href="<?= $e($favicon) ?>">
  <meta name="theme-color" content="<?= $e($color) ?>">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:ital,wght@0,400;0,500;0,600;0,700;0,800;1,400&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200">
  <link rel="stylesheet" href="assets/site.css">
<?php if (!empty($page['suffix'])): ?>
  <script>window.OXYFIT_PAGE_SUFFIX = <?= json_encode((string)$page['suffix'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<?php endif; ?>
</head>
<body>

  <a class="skip-link" href="#main">Skip to content</a>

  <!-- ===== HEADER ===== -->
  <header class="site-header" role="banner">
    <div class="container">
      <nav class="nav-inner" aria-label="Main navigation">
        <a href="index.php" class="brand" aria-label="<?= $pbTitleAttr ?> home">
          <img src="<?= $pbLogoAttr ?>" alt="<?= $pbTitleAttr ?>" data-pb-logo width="36" height="36">
          <span class="brand-text">
            <span class="brand-name" data-pb-title><?= $pbTitleHtml ?></span>
          </span>
        </a>

        <ul class="nav-list nav-links" role="list">
          <li class="nav-item has-mega">
            <button class="nav-mega-trigger" aria-expanded="false" aria-haspopup="true">
              Product <span class="material-symbols-outlined nav-chevron">expand_more</span>
            </button>
            <div class="mega-panel" role="region" aria-label="Product menu">
              <div class="mega-grid">
                <div>
                  <p class="mega-col-label">Platform</p>
                  <ul class="mega-links" role="list">
                    <li>
                      <a class="mega-item" href="features.php">
                        <span class="mega-ico"><span class="material-symbols-outlined">verified_user</span></span>
                        <span class="mega-copy"><strong>Features &amp; RBAC</strong><small>Role-by-role capability matrix</small></span>
                      </a>
                    </li>
                    <li>
                      <a class="mega-item" href="services.php">
                        <span class="mega-ico"><span class="material-symbols-outlined">widgets</span></span>
                        <span class="mega-copy"><strong>Services</strong><small>What OxyFit does for your academy</small></span>
                      </a>
                    </li>
                  </ul>
                </div>
                <div>
                  <p class="mega-col-label">Get started</p>
                  <ul class="mega-links" role="list">
                    <li>
                      <a class="mega-item" href="pricing.php">
                        <span class="mega-ico"><span class="material-symbols-outlined">payments</span></span>
                        <span class="mega-copy"><strong>Pricing</strong><small>Monthly, quarterly, half-yearly &amp; yearly</small></span>
                      </a>
                    </li>
                    <li>
                      <a class="mega-item" href="demo.php">
                        <span class="mega-ico"><span class="material-symbols-outlined">play_circle</span></span>
                        <span class="mega-copy"><strong>Request a Demo</strong><small>See OxyFit in action</small></span>
                      </a>
                    </li>
                  </ul>
                </div>
              </div>
              <div class="mega-cta">
                <a href="demo.php" class="btn btn-primary btn-sm"><span class="material-symbols-outlined">calendar_month</span> Book a demo</a>
                <a href="support.php" class="btn btn-secondary btn-sm"><span class="material-symbols-outlined">mail</span> Contact sales</a>
              </div>
            </div>
          </li>
          <li class="nav-item"><a class="nav-link" href="pricing.php">Pricing</a></li>
          <li class="nav-item"><a class="nav-link" href="about.php">About</a></li>
          <li class="nav-item"><a class="nav-link" href="support.php">Contact</a></li>
        </ul>

        <div class="nav-actions">
          <a class="btn btn-secondary btn-sm" href="../index.php">Log in</a>
          <a class="btn btn-primary btn-sm" href="demo.php"><span class="material-symbols-outlined">calendar_month</span> Get a demo</a>
        </div>

        <button class="nav-toggle" data-nav-toggle aria-controls="mobile-nav" aria-expanded="false" aria-label="Open menu">
          <span class="material-symbols-outlined" data-nav-icon>menu</span>
        </button>
      </nav>
    </div>

    <nav class="mobile-nav" id="mobile-nav" aria-label="Mobile navigation">
      <a href="index.php"><span class="material-symbols-outlined">home</span> Home <span class="material-symbols-outlined">chevron_right</span></a>
      <a href="features.php"><span class="material-symbols-outlined">verified_user</span> Features <span class="material-symbols-outlined">chevron_right</span></a>
      <a href="services.php"><span class="material-symbols-outlined">widgets</span> Services <span class="material-symbols-outlined">chevron_right</span></a>
      <a href="pricing.php"><span class="material-symbols-outlined">payments</span> Pricing <span class="material-symbols-outlined">chevron_right</span></a>
      <a href="about.php"><span class="material-symbols-outlined">groups</span> About <span class="material-symbols-outlined">chevron_right</span></a>
      <a href="support.php"><span class="material-symbols-outlined">support_agent</span> Contact <span class="material-symbols-outlined">chevron_right</span></a>
      <div class="mobile-actions">
        <a href="../index.php" class="btn btn-secondary">Log in</a>
        <a href="demo.php" class="btn btn-primary">Get a demo</a>
      </div>
    </nav>
  </header>
<?php
}

function oxyPublicFooter(): void {
    extract($GLOBALS['oxyPublicChrome'] ?? []);
    ?>
  <footer class="site-footer" role="contentinfo">
    <div class="container">
      <div class="footer-grid">
        <div class="footer-brand">
          <img src="<?= $pbLogoAttr ?>" alt="<?= $pbTitleAttr ?>" data-pb-logo width="120" height="38">
          <p data-pb-footer-text>OxyFit Manager is a modern gym &amp; martial-arts academy management platform built for India.</p>
          <p class="footer-tagline">Built for academies. Designed for growth.</p>
        </div>
        <div class="footer-col">
          <h4>Product</h4>
          <ul>
            <li><a href="features.php">Features &amp; RBAC</a></li>
            <li><a href="services.php">Services</a></li>
            <li><a href="pricing.php">Pricing</a></li>
            <li><a href="demo.php">Request a demo</a></li>
          </ul>
        </div>
        <div class="footer-col">
          <h4>Company</h4>
          <ul>
            <li><a href="about.php">About</a></li>
            <li><a href="support.php">Contact</a></li>
            <li><a href="support.php">Support</a></li>
            <li><a href="mailto:<?= $pbEmailAttr ?>"><?= $pbEmailHtml ?></a></li>
          </ul>
        </div>
        <div class="footer-col">
          <h4>Legal</h4>
          <ul>
            <li><a href="privacy.php">Privacy Policy</a></li>
            <li><a href="terms.php">Terms of Service</a></li>
            <li><a data-pb="support" href="support.php" class="hidden">Support</a></li>
          </ul>
        </div>
      </div>
      <div class="footer-bottom">
        <div>
          <p>&copy; <span data-year><?= date('Y') ?></span> <?= $pbTitleHtml ?>. All rights reserved.</p>
          <p class="footer-legal" data-pb-legal-copy hidden></p>
        </div>
        <nav class="footer-links-inline" aria-label="Footer legal links">
          <a href="privacy.php">Privacy</a>
          <a href="terms.php">Terms</a>
          <a href="support.php">Contact</a>
        </nav>
      </div>
    </div>
  </footer>
<!-- Bug reporter -->
  <a href="support.php?type=technical#contact-form" class="bug-reporter" aria-label="Report a bug or access the app">
    <span class="material-symbols-outlined">bug_report</span>
    <span class="bug-reporter-label">Report Bug</span>
  </a>
  <script src="assets/public-branding.js" defer></script>
  <script src="assets/site.js" defer></script>
</body>
</html>
<?php
}
