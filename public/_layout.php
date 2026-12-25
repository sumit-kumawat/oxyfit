<?php
/**
 * Shared layout for the OxyFit product website (/public), served by the same PHP app.
 * Page content is rendered from public/data/*.json so prices, features and solutions
 * are edited in one place. The header shows the full logo only (no title text).
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

function oxyPublicEnvUrl(string $key, string $fallback): string {
    $val = getenv($key);
    if ($val !== false && trim((string)$val) !== '') {
        $candidate = trim((string)$val);
        if (preg_match('#^https?://[^\s]+$#i', $candidate)) {
            return rtrim($candidate, '/');
        }
    }
    return rtrim($fallback, '/');
}
define('OXY_PUBLIC_EMAIL', getenv('OXYFIT_PUBLIC_EMAIL') ?: 'oxyfit@conzex.com');
define('OXY_PUBLIC_URL', oxyPublicEnvUrl('OXYFIT_PUBLIC_SITE_URL', 'https://oxyfit.conzex.com'));
define('OXY_PUBLIC_PHONE', '+91 80070 60308');
define('OXY_PUBLIC_PHONE_E164', '+918007060308');
define('OXY_PUBLIC_WHATSAPP', 'https://wa.me/918007060308');
define('OXY_LOGIN_URL', oxyPublicEnvUrl('OXYFIT_LOGIN_URL', 'https://oxyfit-demo.conzex.com') . '/');

/**
 * Where the contact and demo forms send enquiries. Inside the app this is the app's own API;
 * when this folder is deployed on its own, it is the hosted OxyFit app.
 */
function oxyPublicApiBase(): string {
    return is_file(dirname(__DIR__) . '/api/router.php') ? '../api' : rtrim(OXY_LOGIN_URL, '/') . '/api';
}

/** URL of this folder ("/" or "/public/"), for pages served from an unknown depth. */
function oxyPublicFolderUrl(): string {
    $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
    return rtrim($dir, '/') . '/';
}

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

function oxyPublicData(string $name): array {
    static $cache = [];
    if (!isset($cache[$name])) {
        $file = __DIR__ . '/data/' . basename($name) . '.json';
        $decoded = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        $cache[$name] = is_array($decoded) ? $decoded : [];
    }
    return $cache[$name];
}

function oxyE($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function oxyMoney($amount, string $symbol = '₹'): string {
    $amount = (float)$amount;
    $whole = (string)(int)round($amount);
    // Indian digit grouping: 1,23,456
    $last3 = substr($whole, -3);
    $rest = substr($whole, 0, -3);
    if ($rest !== '') {
        $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
        $whole = $rest . ',' . $last3;
    }
    return $symbol . $whole;
}

function oxyPublicPlans(): array {
    $pricing = oxyPublicData('pricing');
    $base = (float)($pricing['baseMonthly'] ?? 0);
    $plans = [];
    foreach ($pricing['plans'] ?? [] as $p) {
        $months = max(1, (int)($p['months'] ?? 1));
        $price = (float)($p['price'] ?? 0);
        $p['perMonth'] = $price / $months;
        $p['saving'] = max(0, $base * $months - $price);
        $plans[] = $p;
    }
    return $plans;
}

function oxyPublicHeader(array $page): void {
    $b = oxyPublicBranding();
    $title = trim((string)($b['appTitle'] ?? '')) ?: 'OxyFit';
    $pageTitle = !empty($page['suffix']) ? ($page['suffix'] . ' — OxyFit') : 'OxyFit — Membership management software for fitness and sports businesses';
    $logo = oxyPublicAssetUrl((string)($b['logoUrl'] ?? ''), 'assets/img/oxyfit-logo.png');
    $favicon = oxyPublicAssetUrl((string)($b['faviconUrl'] ?? ($b['appIcon'] ?? '')), 'assets/img/oxyfit-icon.png');
    $color = preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)($b['primaryColor'] ?? '')) ? $b['primaryColor'] : '#d90429';
    $active = (string)($page['active'] ?? '');
    $slug = preg_replace('/\.php$/', '', (string)($page['file'] ?? ''));
    $canonical = OXY_PUBLIC_URL . '/public/' . ($slug === 'index' ? '' : $slug);
    $GLOBALS['oxyPublicChrome'] = ['logo' => $logo, 'title' => $title];
    $features = oxyPublicData('features')['categories'] ?? [];
    $solutions = oxyPublicData('solutions')['solutions'] ?? [];
    $plans = oxyPublicPlans();
    $fromPrice = $plans ? oxyMoney(min(array_column($plans, 'perMonth'))) : '';
    $isActive = fn(string $key) => $active === $key ? ' is-active' : '';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
<?php if (!empty($page['baseHref'])): ?>
  <base href="<?= oxyE($page['baseHref']) ?>">
<?php endif; ?>
  <meta name="oxy-api" content="<?= oxyE(oxyPublicApiBase()) ?>">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= oxyE($pageTitle) ?></title>
  <meta name="description" content="<?= oxyE($page['description'] ?? 'OxyFit is membership management software for gyms, studios and sports academies: members, attendance, fees, payments, CRM and WhatsApp in one place.') ?>">
  <link rel="canonical" href="<?= oxyE($canonical) ?>">
  <meta property="og:title" content="<?= oxyE($pageTitle) ?>">
  <meta property="og:url" content="<?= oxyE($canonical) ?>">
  <meta property="og:type" content="website">
  <link rel="icon" type="image/png" href="<?= oxyE($favicon) ?>">
  <meta name="theme-color" content="<?= oxyE($color) ?>">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,300..600,0..1,0">
  <link rel="stylesheet" href="assets/site.css">
  <script>document.documentElement.classList.add('js');</script>
</head>
<body>
  <a class="skip-link" href="#main">Skip to content</a>

  <header class="site-header" data-header>
    <div class="container header-row">
      <a href="./" class="brand" aria-label="<?= oxyE($title) ?> home">
        <img src="<?= oxyE($logo) ?>" alt="<?= oxyE($title) ?>" class="brand-logo">
      </a>

      <nav class="main-nav" aria-label="Main">
        <ul class="nav-list" role="list">
          <li class="nav-item" data-mega>
            <button type="button" class="nav-trigger<?= $isActive('features') ?>" aria-expanded="false" aria-controls="mega-product">Product <span class="material-symbols-outlined">expand_more</span></button>
            <div class="mega" id="mega-product" role="region" aria-label="Product">
              <div class="mega-inner mega-product">
                <ul class="mega-grid" role="list">
<?php foreach ($features as $c): ?>
                  <li><a class="mega-link" href="features#<?= oxyE($c['id']) ?>">
                    <span class="mega-ico"><span class="material-symbols-outlined"><?= oxyE($c['icon']) ?></span></span>
                    <span><strong><?= oxyE($c['title']) ?></strong><small><?= oxyE($c['summary']) ?></small></span>
                  </a></li>
<?php endforeach; ?>
                </ul>
                <aside class="mega-aside">
                  <p class="eyebrow">All-in-one</p>
                  <h3>Every feature in every plan</h3>
                  <p>Plans start at <strong><?= oxyE($fromPrice) ?>/month</strong> on yearly billing.</p>
                  <a href="features" class="btn btn-primary btn-sm">Explore all features</a>
                  <a href="pricing" class="text-link">See pricing <span class="material-symbols-outlined">arrow_forward</span></a>
                </aside>
              </div>
            </div>
          </li>
          <li class="nav-item" data-mega>
            <button type="button" class="nav-trigger<?= $isActive('solutions') ?>" aria-expanded="false" aria-controls="mega-solutions">Solutions <span class="material-symbols-outlined">expand_more</span></button>
            <div class="mega" id="mega-solutions" role="region" aria-label="Solutions">
              <div class="mega-inner mega-product">
                <ul class="mega-grid" role="list">
<?php foreach ($solutions as $s): ?>
                  <li><a class="mega-link" href="solutions#<?= oxyE($s['id']) ?>">
                    <span class="mega-ico"><span class="material-symbols-outlined"><?= oxyE($s['icon']) ?></span></span>
                    <span><strong><?= oxyE($s['title']) ?></strong><small><?= oxyE($s['summary']) ?></small></span>
                  </a></li>
<?php endforeach; ?>
                </ul>
                <aside class="mega-aside">
                  <p class="eyebrow">Built for your business</p>
                  <h3>One platform, set up your way</h3>
                  <p>OxyFit uses your own words for members, trainers and branches, and switches on the modules your business needs.</p>
                  <a href="solutions" class="btn btn-primary btn-sm">Explore all solutions</a>
                  <a href="demo" class="text-link">Book a demo <span class="material-symbols-outlined">arrow_forward</span></a>
                </aside>
              </div>
            </div>
          </li>
          <li class="nav-item"><a class="nav-trigger<?= $isActive('pricing') ?>" href="pricing">Pricing</a></li>
          <li class="nav-item" data-mega>
            <button type="button" class="nav-trigger<?= $isActive('company') ?>" aria-expanded="false" aria-controls="mega-company">Company <span class="material-symbols-outlined">expand_more</span></button>
            <div class="mega" id="mega-company" role="region" aria-label="Company">
              <div class="mega-inner mega-product">
                <ul class="mega-grid" role="list">
                  <li><a class="mega-link" href="about"><span class="mega-ico"><span class="material-symbols-outlined">apartment</span></span><span><strong>About OxyFit</strong><small>Who we are and how we work</small></span></a></li>
                  <li><a class="mega-link" href="support"><span class="mega-ico"><span class="material-symbols-outlined">mail</span></span><span><strong>Contact &amp; support</strong><small>Sales, billing and technical help</small></span></a></li>
                  <li><a class="mega-link" href="demo"><span class="mega-ico"><span class="material-symbols-outlined">calendar_month</span></span><span><strong>Book a demo</strong><small>A free 30-minute walkthrough</small></span></a></li>
                  <li><a class="mega-link" href="support?type=technical#contact-form"><span class="mega-ico"><span class="material-symbols-outlined">bug_report</span></span><span><strong>Report a problem</strong><small>Tell us what isn't working</small></span></a></li>
                  <li><a class="mega-link" href="privacy"><span class="mega-ico"><span class="material-symbols-outlined">shield_lock</span></span><span><strong>Privacy policy</strong><small>How we handle your data</small></span></a></li>
                  <li><a class="mega-link" href="terms"><span class="mega-ico"><span class="material-symbols-outlined">gavel</span></span><span><strong>Terms of service</strong><small>Subscription terms</small></span></a></li>
                </ul>
                <aside class="mega-aside">
                  <p class="eyebrow">Talk to us</p>
                  <h3>We're here to help</h3>
                  <p><a class="text-link" href="mailto:<?= OXY_PUBLIC_EMAIL ?>"><?= OXY_PUBLIC_EMAIL ?></a></p>
                  <p>Call or WhatsApp <a class="text-link" href="tel:<?= OXY_PUBLIC_PHONE_E164 ?>"><?= OXY_PUBLIC_PHONE ?></a></p>
                  <a href="<?= OXY_PUBLIC_WHATSAPP ?>" class="btn btn-primary btn-sm" target="_blank" rel="noopener">Chat on WhatsApp</a>
                  <a href="<?= OXY_LOGIN_URL ?>" class="text-link">Customer log in <span class="material-symbols-outlined">arrow_forward</span></a>
                </aside>
              </div>
            </div>
          </li>
        </ul>
      </nav>

      <div class="header-actions">
        <a class="btn btn-ghost btn-sm" href="<?= OXY_LOGIN_URL ?>">Log in</a>
        <a class="btn btn-primary btn-sm" href="demo">Book a demo</a>
        <button type="button" class="nav-toggle" data-nav-toggle aria-controls="mobile-nav" aria-expanded="false" aria-label="Open menu"><span class="material-symbols-outlined">menu</span></button>
      </div>
    </div>

    <div class="mobile-nav" id="mobile-nav" hidden>
      <details class="m-group"><summary>Product <span class="material-symbols-outlined">expand_more</span></summary>
        <div class="m-links">
<?php foreach ($features as $c): ?>
          <a href="features#<?= oxyE($c['id']) ?>"><span class="material-symbols-outlined"><?= oxyE($c['icon']) ?></span><?= oxyE($c['title']) ?></a>
<?php endforeach; ?>
        </div>
      </details>
      <details class="m-group"><summary>Solutions <span class="material-symbols-outlined">expand_more</span></summary>
        <div class="m-links">
<?php foreach ($solutions as $s): ?>
          <a href="solutions#<?= oxyE($s['id']) ?>"><span class="material-symbols-outlined"><?= oxyE($s['icon']) ?></span><?= oxyE($s['title']) ?></a>
<?php endforeach; ?>
        </div>
      </details>
      <a class="m-top" href="pricing">Pricing</a>
      <details class="m-group"><summary>Company <span class="material-symbols-outlined">expand_more</span></summary>
        <div class="m-links">
          <a href="about"><span class="material-symbols-outlined">apartment</span>About OxyFit</a>
          <a href="support"><span class="material-symbols-outlined">mail</span>Contact &amp; support</a>
          <a href="demo"><span class="material-symbols-outlined">calendar_month</span>Book a demo</a>
          <a href="support?type=technical#contact-form"><span class="material-symbols-outlined">bug_report</span>Report a problem</a>
          <a href="privacy"><span class="material-symbols-outlined">shield_lock</span>Privacy policy</a>
          <a href="terms"><span class="material-symbols-outlined">gavel</span>Terms of service</a>
        </div>
      </details>
      <div class="m-actions">
        <a href="<?= OXY_LOGIN_URL ?>" class="btn btn-ghost">Log in</a>
        <a href="demo" class="btn btn-primary">Book a demo</a>
      </div>
    </div>
  </header>
  <div class="mega-scrim" data-mega-scrim></div>
<?php
}

function oxyPublicCta(): void {
    ?>
    <section class="section">
      <div class="container">
        <div class="cta-band reveal">
          <div>
            <h2>See OxyFit with your own data</h2>
            <p>Book a 30-minute walkthrough. We will set up your plans, branches and roles with you.</p>
          </div>
          <div class="cta-actions">
            <a href="demo" class="btn btn-light">Book a demo</a>
            <a href="pricing" class="btn btn-outline-light">View pricing</a>
          </div>
        </div>
      </div>
    </section>
<?php
}

/** Contact / demo request form. Posts to /api/public/contact; leads go to the CRM and to the OxyFit inbox. */
function oxyPublicContactForm(string $defaultType, string $heading, string $intro): void {
    $solutions = oxyPublicData('solutions')['solutions'] ?? [];
    $plans = oxyPublicPlans();
    $types = ['demo' => 'Book a demo', 'subscription' => 'Pricing & subscription', 'general' => 'General question', 'technical' => 'Technical support'];
    ?>
          <div class="form-card" id="contact-form">
            <h2><?= oxyE($heading) ?></h2>
            <p><?= oxyE($intro) ?></p>
            <form data-contact-form novalidate>
              <div class="form-grid">
                <div class="form-status" data-form-status role="status" aria-live="polite" hidden></div>
                <div class="field">
                  <label for="f-type">I would like to <span class="req">*</span></label>
                  <select id="f-type" name="type" class="select">
<?php foreach ($types as $k => $label): ?>
                    <option value="<?= $k ?>"<?= $k === $defaultType ? ' selected' : '' ?>><?= oxyE($label) ?></option>
<?php endforeach; ?>
                  </select>
                </div>
                <div class="field">
                  <label for="f-plan">Billing preference <span class="opt">(optional)</span></label>
                  <select id="f-plan" name="plan" class="select">
                    <option value="">Not sure yet</option>
<?php foreach ($plans as $p): ?>
                    <option value="<?= oxyE($p['id']) ?>"><?= oxyE($p['name'] . ' — ' . oxyMoney($p['price'])) ?></option>
<?php endforeach; ?>
                  </select>
                </div>
                <div class="field">
                  <label for="f-name">Full name <span class="req">*</span></label>
                  <input id="f-name" name="name" class="input" autocomplete="name" placeholder="Your name" required>
                  <span class="field-error"></span>
                </div>
                <div class="field">
                  <label for="f-email">Work email <span class="req">*</span></label>
                  <input id="f-email" name="email" type="email" class="input" autocomplete="email" placeholder="you@business.com" required>
                  <span class="field-error"></span>
                </div>
                <div class="field">
                  <label for="f-phone">Phone / WhatsApp <span class="opt">(optional)</span></label>
                  <input id="f-phone" name="phone" type="tel" class="input" autocomplete="tel" placeholder="+91 98765 43210">
                  <span class="field-error"></span>
                </div>
                <div class="field">
                  <label for="f-business">Business name <span class="opt">(optional)</span></label>
                  <input id="f-business" name="business" class="input" autocomplete="organization" placeholder="Your business">
                </div>
                <div class="field full">
                  <label for="f-btype">Business type <span class="opt">(optional)</span></label>
                  <select id="f-btype" name="businessType" class="select">
                    <option value="">Select your business type</option>
<?php foreach ($solutions as $s): ?>
                    <option value="<?= oxyE($s['title']) ?>" data-id="<?= oxyE($s['id']) ?>"><?= oxyE($s['title']) ?></option>
<?php endforeach; ?>
                    <option value="Other">Other</option>
                  </select>
                </div>
                <div class="field full">
                  <label for="f-message">How can we help? <span class="req">*</span></label>
                  <textarea id="f-message" name="message" class="textarea" placeholder="Tell us about your members, branches and what you want to improve." required></textarea>
                  <span class="field-error"></span>
                </div>
                <div class="field full">
                  <label for="f-captcha">Security check <span class="req">*</span></label>
                  <div class="verify-box">
                    <span class="verify-q" data-captcha-question aria-live="polite"><span class="material-symbols-outlined">shield</span>Loading…</span>
                    <input id="f-captcha" name="captchaAnswer" class="input" inputmode="numeric" autocomplete="off" placeholder="Answer" aria-describedby="f-captcha-help">
                    <button type="button" class="verify-refresh" data-captcha-refresh><span class="material-symbols-outlined">refresh</span>New check</button>
                  </div>
                  <small id="f-captcha-help" style="color:var(--muted);font-size:0.8rem">Solve the sum so we know you are not a bot.</small>
                  <span class="field-error"></span>
                </div>
                <div class="hp-field" aria-hidden="true"><label for="f-website">Leave this empty</label><input id="f-website" name="website" tabindex="-1" autocomplete="off"></div>
                <div class="form-foot">
                  <small>We reply from <a href="mailto:<?= OXY_PUBLIC_EMAIL ?>"><?= OXY_PUBLIC_EMAIL ?></a>, usually within one business day. See our <a href="privacy">privacy policy</a>.</small>
                  <button type="submit" class="btn btn-primary" data-submit>Send message</button>
                </div>
              </div>
            </form>
          </div>
<?php
}

function oxyPublicContactInfo(): void {
    ?>
          <aside class="info-card">
            <div class="info-row"><span class="material-symbols-outlined">mail</span><div><strong>Email</strong><a href="mailto:<?= OXY_PUBLIC_EMAIL ?>"><?= OXY_PUBLIC_EMAIL ?></a><small>Sales, billing and support</small></div></div>
            <div class="info-row"><span class="material-symbols-outlined">call</span><div><strong>Phone / WhatsApp</strong><a href="tel:<?= OXY_PUBLIC_PHONE_E164 ?>"><?= OXY_PUBLIC_PHONE ?></a><small>Mon – Sat, 10 AM – 6 PM IST · <a href="<?= OXY_PUBLIC_WHATSAPP ?>" target="_blank" rel="noopener">Chat on WhatsApp</a></small></div></div>
            <div class="info-row"><span class="material-symbols-outlined">language</span><div><strong>Website</strong><a href="<?= OXY_PUBLIC_URL ?>">oxyfit.conzex.com</a><small>Customer log in from the top of any page</small></div></div>
          </aside>
<?php
}

function oxyPublicFooter(): void {
    $chrome = $GLOBALS['oxyPublicChrome'] ?? ['logo' => 'assets/img/oxyfit-logo.png', 'title' => 'OxyFit'];
    $features = array_slice(oxyPublicData('features')['categories'] ?? [], 0, 6);
    $solutions = array_slice(oxyPublicData('solutions')['solutions'] ?? [], 0, 6);
    ?>
  <footer class="site-footer">
    <div class="container footer-grid">
      <div class="footer-brand">
        <img src="<?= oxyE($chrome['logo']) ?>" alt="<?= oxyE($chrome['title']) ?>" class="footer-logo">
        <p>Membership management software for gyms, studios and sports academies.</p>
        <a href="mailto:<?= OXY_PUBLIC_EMAIL ?>" class="footer-contact"><span class="material-symbols-outlined">mail</span><?= OXY_PUBLIC_EMAIL ?></a>
        <a href="tel:<?= OXY_PUBLIC_PHONE_E164 ?>" class="footer-contact"><span class="material-symbols-outlined">call</span><?= OXY_PUBLIC_PHONE ?></a>
      </div>
      <div class="footer-col">
        <h4>Product</h4>
        <ul role="list">
<?php foreach ($features as $c): ?>
          <li><a href="features#<?= oxyE($c['id']) ?>"><?= oxyE($c['title']) ?></a></li>
<?php endforeach; ?>
          <li><a href="pricing">Pricing</a></li>
        </ul>
      </div>
      <div class="footer-col">
        <h4>Solutions</h4>
        <ul role="list">
<?php foreach ($solutions as $s): ?>
          <li><a href="solutions#<?= oxyE($s['id']) ?>"><?= oxyE($s['title']) ?></a></li>
<?php endforeach; ?>
        </ul>
      </div>
      <div class="footer-col">
        <h4>Company</h4>
        <ul role="list">
          <li><a href="about">About</a></li>
          <li><a href="support">Contact &amp; support</a></li>
          <li><a href="demo">Book a demo</a></li>
          <li><a href="support?type=technical#contact-form">Report a problem</a></li>
          <li><a href="<?= OXY_LOGIN_URL ?>">Customer log in</a></li>
        </ul>
      </div>
    </div>
    <div class="container footer-bottom">
      <p>&copy; <?= date('Y') ?> OxyFit. All rights reserved.</p>
      <nav aria-label="Legal"><a href="privacy">Privacy</a><a href="terms">Terms</a><a href="support">Contact</a></nav>
    </div>
  </footer>
  <script src="assets/site.js" defer></script>
</body>
</html>
<?php
}
