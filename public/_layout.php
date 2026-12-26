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

require_once __DIR__ . '/_domains.php';

// Host policy: when running inside the installed app use the central resolver; when the
// public folder is deployed standalone validate against the central domain configuration.
(function () {
    $appRoot = dirname(__DIR__);
    $insideApp = is_file($appRoot . '/api/router.php');
    if ($insideApp && is_file($appRoot . '/config/installed.lock') && is_file($appRoot . '/config/database.php')) {
        require_once $appRoot . '/config/app.php';
        require_once $appRoot . '/includes/db.php';
        require_once $appRoot . '/includes/functions.php';
        $db = null;
        try { if (checkDBConnection()) $db = getDB(); } catch (Throwable $e) {}
        oxyfitEnforceHostPolicy($db, 'public');
        return;
    }
    $rawHost = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    $host = preg_replace('/:\d+$/', '', $rawHost);
    $domain = oxyfitDomainConfig();
    $valid = $host !== '' && strpos($rawHost, "\n") === false && strpos($rawHost, "\r") === false
        && strpos($rawHost, ' ') === false && strpos($rawHost, '/') === false && strpos($rawHost, ',') === false
        && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host);
    if (!$valid) {
        http_response_code(400);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Unrecognized host</title></head><body style="font-family:system-ui,sans-serif;padding:2rem"><h1>400 — Unrecognized host</h1><p>This domain is not configured for this OxyFit deployment.</p></body></html>';
        exit;
    }
    if (in_array($host, $domain['localHosts'], true)) return;
    $allowUnknown = in_array(strtolower(trim((string)(getenv('OXYFIT_ALLOW_UNKNOWN_HOSTS') ?: ''))), ['1', 'true', 'yes'], true);
    $class = oxyfitDomainClassifyHost($host);
    $kind = (string)($class['kind'] ?? 'unknown');
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    if ($uri === '' || $uri[0] !== '/') $uri = '/';
    $query = (string)($_SERVER['QUERY_STRING'] ?? '');
    $redirect = static function (string $target) use ($uri, $query): void {
        $target = rtrim($target, '/') . ($uri === '/' ? '/' : $uri);
        if ($query !== '') $target .= '?' . $query;
        header('Location: ' . $target, true, 301);
        exit;
    };
    // Legacy hostnames and the bare public domain always canonicalise to their own domain.
    if ($kind === 'public_legacy') {
        $redirect($domain['publicUrl']);
    }
    if ($kind === 'docs_legacy') {
        $docPath = $uri;
        if (preg_match('#^/(?:public/)?docs(?:/(.*))?$#', $uri, $dm)) {
            $docPath = '/' . (string)($dm[1] ?? '');
        }
        $docTarget = rtrim($domain['docsUrl'], '/') . ($docPath === '/' ? '/' : $docPath);
        if ($query !== '') $docTarget .= '?' . $query;
        header('Location: ' . $docTarget, true, 301);
        exit;
    }
    if ($host === $domain['publicBareHost']) {
        $redirect($domain['publicUrl']);
    }
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https';
    if ($kind === 'public' && !$isHttps) {
        $redirect($domain['publicUrl']);
    }
    $allowed = [$domain['publicHost'], $domain['publicBareHost']];
    foreach (['OXYFIT_ALLOWED_HOSTS', 'OXYFIT_PLATFORM_DOMAINS'] as $envKey) {
        foreach (preg_split('/[\s,]+/', (string)(getenv($envKey) ?: '')) as $h) {
            $h = strtolower(trim($h));
            if ($h !== '') $allowed[] = $h;
        }
    }
    foreach (['OXYFIT_PUBLIC_SITE_URL', 'OXYFIT_DOCS_URL', 'OXYFIT_LOGIN_URL'] as $envKey) {
        $u = trim((string)(getenv($envKey) ?: ''));
        $ph = $u !== '' ? strtolower((string)(parse_url($u, PHP_URL_HOST) ?: '')) : '';
        if ($ph !== '') $allowed[] = $ph;
    }
    if (!$allowUnknown && !in_array($host, array_unique($allowed), true)) {
        http_response_code(400);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Unrecognized host</title></head><body style="font-family:system-ui,sans-serif;padding:2rem"><h1>400 — Unrecognized host</h1><p>This domain is not configured for this OxyFit deployment.</p></body></html>';
        exit;
    }
})();

if (!defined('OXY_PUBLIC_EMAIL')) {
    $oxyDomain = oxyfitDomainConfig();
    $oxyPublicEmailEnv = trim((string)(getenv('OXYFIT_PUBLIC_EMAIL') ?: ''));
    define('OXY_PUBLIC_EMAIL', filter_var($oxyPublicEmailEnv, FILTER_VALIDATE_EMAIL) ? $oxyPublicEmailEnv : $oxyDomain['contactEmail']);
    define('OXY_PUBLIC_URL', $oxyDomain['publicUrl']);
    $oxyPublicPhoneEnv = trim((string)(getenv('OXYFIT_PUBLIC_PHONE') ?: ''));
    define('OXY_PUBLIC_PHONE', preg_match('/^\+?[0-9][0-9\s\-().]{5,29}$/', $oxyPublicPhoneEnv) ? $oxyPublicPhoneEnv : $oxyDomain['contactPhone']);
    define('OXY_PUBLIC_PHONE_E164', '+' . preg_replace('/\D+/', '', OXY_PUBLIC_PHONE));
    define('OXY_PUBLIC_WHATSAPP', 'https://wa.me/' . ltrim(OXY_PUBLIC_PHONE_E164, '+'));
    define('OXY_LOGIN_URL', $oxyDomain['loginUrl']);
    define('OXY_DOCS_URL', $oxyDomain['docsUrl']);
}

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
    $fileConfig = __DIR__ . '/data/site-config.json';
    if (is_file($fileConfig)) {
        $decoded = json_decode((string)file_get_contents($fileConfig), true);
        if (is_array($decoded)) $brand = $decoded;
    }
    if (is_file($root . '/config/installed.lock') && is_file($root . '/config/database.php')) {
        try {
            require_once $root . '/config/app.php';
            require_once $root . '/includes/db.php';
            $dbBrand = getPublicBrandingPayload(getDB()) ?: [];
            if (!empty($dbBrand)) $brand = array_merge($brand, $dbBrand);
        } catch (Throwable $e) {
            error_log('[public site] branding unavailable: ' . $e->getMessage());
        }
    }
    return $brand;
}

/** Central contact values exposed to public pages (env file config can override defaults). */
function oxyPublicContactEmail(): string {
    $b = oxyPublicBranding();
    $v = trim((string)($b['contactEmail'] ?? ''));
    if (in_array(strtolower($v), ['oxyfit@oxyfit.app', 'info@oxyfit.app'], true)) $v = '';
    return filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : OXY_PUBLIC_EMAIL;
}

function oxyPublicContactPhone(): string {
    $b = oxyPublicBranding();
    $v = trim((string)($b['contactPhone'] ?? ''));
    return preg_match('/^\+?[0-9][0-9\s\-().]{5,29}$/', $v) ? $v : OXY_PUBLIC_PHONE;
}

function oxyPublicContactPhoneE164(): string {
    $digits = preg_replace('/\D+/', '', oxyPublicContactPhone());
    return $digits !== '' ? '+' . $digits : OXY_PUBLIC_PHONE_E164;
}

function oxyPublicWhatsappUrl(): string {
    return 'https://wa.me/' . ltrim(oxyPublicContactPhoneE164(), '+');
}

function oxyPublicMainBannerConfig(): array {
    $b = oxyPublicBranding();
    $cfg = $b['mainBannerConfig'] ?? [];
    if (is_string($cfg)) {
        $decoded = json_decode($cfg, true);
        $cfg = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($cfg)) $cfg = [];
    $defaults = ['enabled' => false, 'imageUrl' => '', 'alt' => '', 'linkUrl' => '', 'heading' => '', 'body' => ''];
    return array_merge($defaults, $cfg);
}

function oxyPublicGalleryConfig(): array {
    $b = oxyPublicBranding();
    $cfg = $b['instagramGalleryConfig'] ?? [];
    if (is_string($cfg)) {
        $decoded = json_decode($cfg, true);
        $cfg = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($cfg)) $cfg = [];
    $defaults = ['enabled' => false, 'profileUrl' => '', 'title' => '', 'subtitle' => '', 'items' => []];
    $out = array_merge($defaults, $cfg);
    if (!is_array($out['items'])) $out['items'] = [];
    return $out;
}

/**
 * Resolve a stored branding asset URL for the public website.
 * Public bundled assets (e.g. assets/img/…) stay relative so they work both in the app
 * (/public/) and when this folder is deployed on its own. App-root paths such as
 * uploads/branding/… or the legacy assets/oxyfit-logo.png resolve one level up when the
 * app is present. Missing files fall back to the caller's default.
 */
function oxyPublicAssetUrl(string $url, string $fallback): string {
    $url = trim($url);
    if ($url === '' || strpos($url, '..') !== false) return $fallback;
    if (preg_match('#^https?://#i', $url)) return $url;
    if ($url[0] === '/' && substr($url, 0, 2) !== '//') return $url;
    if (!preg_match('#^(assets|uploads)/[A-Za-z0-9._~\-/% ]+$#', $url)) return $fallback;
    if (is_file(__DIR__ . '/' . $url)) return $url;
    if (is_file(dirname(__DIR__) . '/' . $url)) return '../' . $url;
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

function oxyPublicMenuData(): array {
    $features = oxyPublicData('features')['categories'] ?? [];
    $solutions = oxyPublicData('solutions')['solutions'] ?? [];
    $menu = [
        'product' => [
            'label' => 'Product',
            'id' => 'mega-product',
            'items' => array_map(static fn($c) => [
                'href' => 'features#' . ($c['id'] ?? ''),
                'icon' => $c['icon'] ?? 'bolt',
                'title' => $c['title'] ?? '',
                'desc' => $c['summary'] ?? '',
            ], $features),
            'aside' => [
                'eyebrow' => 'All-in-one platform',
                'heading' => 'One workspace for your whole business',
                'text' => 'Members, attendance, fees, payments, CRM and WhatsApp work together on one shared member record.',
                'buttons' => [
                    ['label' => 'Product overview', 'href' => 'product', 'class' => 'btn btn-primary btn-sm'],
                    ['label' => 'Explore all features', 'href' => 'features', 'class' => 'text-link'],
                ],
            ],
        ],
        'solutions' => [
            'label' => 'Solutions',
            'id' => 'mega-solutions',
            'items' => array_map(static fn($s) => [
                'href' => 'solutions#' . ($s['id'] ?? ''),
                'icon' => $s['icon'] ?? 'apartment',
                'title' => $s['title'] ?? '',
                'desc' => $s['summary'] ?? '',
            ], $solutions),
            'aside' => [
                'eyebrow' => 'Built for your business',
                'heading' => 'One platform, set up your way',
                'text' => 'OxyFit uses your own words for members, trainers and branches, and switches on the modules your business needs.',
                'buttons' => [
                    ['label' => 'Explore all solutions', 'href' => 'solutions', 'class' => 'btn btn-primary btn-sm'],
                    ['label' => 'Book a demo', 'href' => 'demo', 'class' => 'text-link'],
                ],
            ],
        ],
        'docs' => [
            'label' => 'Docs',
            'href' => OXY_DOCS_URL,
        ],
        'company' => [
            'label' => 'Company',
            'id' => 'mega-company',
            'items' => [
                ['href' => 'about', 'icon' => 'apartment', 'title' => 'About OxyFit', 'desc' => 'Who we are and how we work'],
                ['href' => 'company', 'icon' => 'corporate_fare', 'title' => 'Company', 'desc' => 'Our mission, values and contact details'],
                ['href' => 'product', 'icon' => 'apps', 'title' => 'Product overview', 'desc' => 'How the platform fits together'],
                ['href' => 'contact', 'icon' => 'mail', 'title' => 'Contact us', 'desc' => 'Sales, billing and technical help'],
                ['href' => 'faq', 'icon' => 'help', 'title' => 'FAQ', 'desc' => 'Answers to common questions'],
                ['href' => OXY_DOCS_URL, 'icon' => 'menu_book', 'title' => 'Documentation', 'desc' => 'Step-by-step user guides'],
                ['href' => 'demo', 'icon' => 'calendar_month', 'title' => 'Book a demo', 'desc' => 'A free 30-minute walkthrough'],
                ['href' => 'bugs', 'icon' => 'bug_report', 'title' => 'Bug Tracker', 'desc' => 'Report a public website or product issue'],
                ['href' => 'privacy', 'icon' => 'shield_lock', 'title' => 'Privacy policy', 'desc' => 'How we handle your data'],
                ['href' => 'terms', 'icon' => 'gavel', 'title' => 'Terms of service', 'desc' => 'Subscription terms'],
                ['href' => 'cookie', 'icon' => 'cookie', 'title' => 'Cookie policy', 'desc' => 'How cookies are used'],
            ],
            'aside' => [
                'eyebrow' => 'Talk to us',
                'heading' => "We're here to help",
                'contacts' => true,
                'buttons' => [
                    ['label' => 'Chat on WhatsApp', 'href' => oxyPublicWhatsappUrl(), 'class' => 'btn btn-primary btn-sm', 'external' => true],
                    ['label' => 'Customer log in', 'href' => OXY_LOGIN_URL, 'class' => 'text-link'],
                ],
            ],
        ],
    ];
    return $menu;
}

/** Reusable mega-menu component for Product / Solutions / Company (desktop nav). */
function oxyPublicMegaMenu(string $key, array $menu, string $activeKey): void {
    $item = $menu[$key] ?? null;
    if (!$item || empty($item['items'])) return;
    $isActive = $activeKey === $key ? ' is-active' : '';
    $id = $item['id'] ?? ('mega-' . $key);
    $label = $item['label'] ?? ucfirst($key);
    $aside = $item['aside'] ?? [];
    ?>
          <li class="nav-item" data-mega>
            <button type="button" class="nav-trigger<?= $isActive ?>" aria-expanded="false" aria-controls="<?= oxyE($id) ?>"><?= oxyE($label) ?> <span class="material-symbols-outlined">expand_more</span></button>
            <div class="mega" id="<?= oxyE($id) ?>" role="region" aria-label="<?= oxyE($label) ?>">
              <div class="mega-inner mega-product">
                <ul class="mega-grid<?= $key === 'company' ? ' mega-grid-4' : '' ?>" role="list">
<?php foreach ($item['items'] as $link): ?>
                  <li><a class="mega-link" href="<?= oxyE($link['href']) ?>">
                    <span class="mega-ico"><span class="material-symbols-outlined"><?= oxyE($link['icon']) ?></span></span>
                    <span><strong><?= oxyE($link['title']) ?></strong><small><?= oxyE($link['desc']) ?></small></span>
                  </a></li>
<?php endforeach; ?>
                </ul>
                <aside class="mega-aside">
<?php if (!empty($aside['eyebrow'])): ?>
                  <p class="eyebrow"><?= oxyE($aside['eyebrow']) ?></p>
<?php endif; ?>
<?php if (!empty($aside['heading'])): ?>
                  <h3><?= oxyE($aside['heading']) ?></h3>
<?php endif; ?>
<?php if (!empty($aside['text'])): ?>
                  <p><?= oxyE($aside['text']) ?></p>
<?php endif; ?>
<?php if (!empty($aside['contacts'])): ?>
                  <p><a class="text-link" href="mailto:<?= oxyE(oxyPublicContactEmail()) ?>"><?= oxyE(oxyPublicContactEmail()) ?></a></p>
                  <p>Call or WhatsApp <a class="text-link" href="tel:<?= oxyE(oxyPublicContactPhoneE164()) ?>"><?= oxyE(oxyPublicContactPhone()) ?></a></p>
<?php endif; ?>
<?php foreach (($aside['buttons'] ?? []) as $btn): ?>
                  <a href="<?= oxyE($btn['href']) ?>" class="<?= oxyE($btn['class'] ?? 'text-link') ?>"<?= !empty($btn['external']) ? ' target="_blank" rel="noopener"' : '' ?>><?= oxyE($btn['label']) ?><?php if (strpos((string)($btn['class'] ?? ''), 'text-link') !== false): ?> <span class="material-symbols-outlined">arrow_forward</span><?php endif; ?></a>
<?php endforeach; ?>
                </aside>
              </div>
            </div>
          </li>
<?php
}

/** Main website banner configured by ROOT (stored centrally in config). */
function oxyPublicMainBanner(): void {
    $cfg = oxyPublicMainBannerConfig();
    $enabled = filter_var($cfg['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $imageRaw = trim((string)($cfg['imageUrl'] ?? ''));
    if (!$enabled || $imageRaw === '' || strpos($imageRaw, '..') !== false) return;
    if (!preg_match('#^(https?://|assets/|uploads/)#i', $imageRaw)) return;
    $image = oxyPublicAssetUrl($imageRaw, '');
    if ($image === '') return;
    $alt = trim((string)($cfg['alt'] ?? '')) ?: 'OxyFit announcement';
    $link = trim((string)($cfg['linkUrl'] ?? ''));
    if ($link !== '' && !preg_match('#^(https?://|/|assets/|uploads/|[a-z0-9\-]+(?:\?.*)?$)#i', $link)) $link = '';
    $heading = trim((string)($cfg['heading'] ?? ''));
    $body = trim((string)($cfg['body'] ?? ''));
    $img = '<img src="' . oxyE($image) . '" alt="' . oxyE($alt) . '" loading="eager" decoding="async">';
    ?>
  <section class="site-banner" aria-label="Announcement banner">
    <div class="container">
<?php if ($link !== ''): ?>
      <a class="site-banner-card" href="<?= oxyE($link) ?>">
        <?= $img ?>
<?php if ($heading !== '' || $body !== ''): ?>
        <span class="site-banner-copy"><?php if ($heading !== ''): ?><strong><?= oxyE($heading) ?></strong><?php endif; ?><?php if ($body !== ''): ?><small><?= oxyE($body) ?></small><?php endif; ?></span>
<?php endif; ?>
      </a>
<?php else: ?>
      <div class="site-banner-card">
        <?= $img ?>
<?php if ($heading !== '' || $body !== ''): ?>
        <div class="site-banner-copy"><?php if ($heading !== ''): ?><strong><?= oxyE($heading) ?></strong><?php endif; ?><?php if ($body !== ''): ?><small><?= oxyE($body) ?></small><?php endif; ?></div>
<?php endif; ?>
      </div>
<?php endif; ?>
    </div>
  </section>
<?php
}

/** Homepage Instagram gallery section (profile/post links only, no scraping). */
function oxyPublicInstagramGallery(): void {
    $cfg = oxyPublicGalleryConfig();
    $enabled = filter_var($cfg['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if (!$enabled) return;
    $profile = trim((string)($cfg['profileUrl'] ?? ''));
    $items = array_values(array_filter((array)($cfg['items'] ?? []), static function ($it) {
        return is_array($it) && !empty($it['url']) && preg_match('#^https://(www\.)?instagram\.com/(p|reel|tv)/[A-Za-z0-9_\-]+/?$#', (string)$it['url']);
    }));
    if ($profile !== '' && !preg_match('#^https://(www\.)?instagram\.com/[_A-Za-z0-9.]+/?$#', $profile)) $profile = '';
    if ($profile === '' && empty($items)) return;
    $title = trim((string)($cfg['title'] ?? '')) ?: 'Follow OxyFit on Instagram';
    $subtitle = trim((string)($cfg['subtitle'] ?? '')) ?: 'Behind-the-scenes from gyms, academies and studios running on OxyFit.';
    ?>
  <section class="section instagram-section" id="instagram" aria-labelledby="instagram-title">
    <div class="container">
      <div class="section-head center reveal">
        <span class="eyebrow"><span class="material-symbols-outlined">photo_camera</span> Instagram</span>
        <h2 id="instagram-title"><?= oxyE($title) ?></h2>
        <p><?= oxyE($subtitle) ?></p>
        <?php if ($profile !== ''): ?>
        <p style="margin-top:16px"><a class="btn btn-primary" href="<?= oxyE($profile) ?>" target="_blank" rel="noopener">Follow on Instagram <span class="material-symbols-outlined">open_in_new</span></a></p>
        <?php endif; ?>
      </div>
<?php if (!empty($items)): ?>
      <div class="instagram-grid">
<?php foreach ($items as $it): ?>
<?php
    $itemImage = '';
    $itemImageRaw = trim((string)($it['imageUrl'] ?? ''));
    if ($itemImageRaw !== '' && preg_match('#^(https?://|assets/|uploads/)#i', $itemImageRaw)) {
        $itemImage = oxyPublicAssetUrl($itemImageRaw, '');
    }
?>
        <a class="instagram-card reveal" href="<?= oxyE($it['url']) ?>" target="_blank" rel="noopener" aria-label="<?= oxyE(($it['caption'] ?? '') ?: 'View Instagram post') ?>">
          <span class="instagram-thumb">
<?php if ($itemImage !== ''): ?>
            <img src="<?= oxyE($itemImage) ?>" alt="<?= oxyE(($it['alt'] ?? '') ?: ($it['caption'] ?? 'Instagram post')) ?>" loading="lazy" decoding="async" onerror="this.style.display='none'">
<?php endif; ?>
            <span class="instagram-fallback"><span class="material-symbols-outlined">photo_camera</span></span>
          </span>
          <span class="instagram-meta">
            <strong><?= oxyE(($it['caption'] ?? '') ?: 'View post on Instagram') ?></strong>
            <small>View on Instagram <span class="material-symbols-outlined">arrow_forward</span></small>
          </span>
        </a>
<?php endforeach; ?>
      </div>
<?php elseif ($profile !== ''): ?>
      <div class="instagram-profile-fallback reveal">
        <span class="material-symbols-outlined">photo_camera</span>
        <div><strong>Our latest posts live on Instagram</strong><p>Visit our profile to see what businesses are doing with OxyFit.</p></div>
        <a class="btn btn-ghost" href="<?= oxyE($profile) ?>" target="_blank" rel="noopener">Visit profile</a>
      </div>
<?php endif; ?>
    </div>
  </section>
<?php
}

function oxyPublicHeader(array $page): void {
    $b = oxyPublicBranding();
    $title = trim((string)($b['appTitle'] ?? '')) ?: 'OxyFit';
    $pageTitle = !empty($page['suffix']) ? ($page['suffix'] . ' — ' . $title) : ($title . ' — Membership management software for fitness and sports businesses');
    $logo = oxyPublicAssetUrl((string)($b['logoUrl'] ?? ''), 'assets/img/oxyfit-logo.png');
    $favicon = oxyPublicAssetUrl((string)($b['faviconUrl'] ?? ($b['appIcon'] ?? '')), 'assets/img/oxyfit-icon.png');
    $color = preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)($b['primaryColor'] ?? '')) ? $b['primaryColor'] : '#d90429';
    $active = (string)($page['active'] ?? '');
    $slug = preg_replace('/\.php$/', '', (string)($page['file'] ?? ''));
    $canonical = !empty($page['canonical']) ? (string)$page['canonical'] : (OXY_PUBLIC_URL . '/' . ($slug === 'index' || $slug === '' ? '' : $slug));
    $GLOBALS['oxyPublicChrome'] = ['logo' => $logo, 'title' => $title];
    $menu = oxyPublicMenuData();
    $features = $menu['product']['items'] ?? [];
    $solutions = $menu['solutions']['items'] ?? [];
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
  <meta name="oxy-contact-email" content="<?= oxyE(oxyPublicContactEmail()) ?>">
  <meta name="oxy-contact-phone" content="<?= oxyE(oxyPublicContactPhone()) ?>">
  <meta name="oxy-contact-whatsapp" content="<?= oxyE(oxyPublicWhatsappUrl()) ?>">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= oxyE($pageTitle) ?></title>
  <meta name="description" content="<?= oxyE($page['description'] ?? 'OxyFit is membership management software for gyms, studios and sports academies: members, attendance, fees, payments, CRM and WhatsApp in one place.') ?>">
  <link rel="canonical" href="<?= oxyE($canonical) ?>">
  <meta name="robots" content="index, follow">
  <meta property="og:site_name" content="<?= oxyE($title) ?>">
  <meta property="og:title" content="<?= oxyE($pageTitle) ?>">
  <meta property="og:description" content="<?= oxyE($page['description'] ?? 'OxyFit is membership management software for gyms, studios and sports academies.') ?>">
  <meta property="og:url" content="<?= oxyE($canonical) ?>">
  <meta property="og:type" content="website">
  <meta property="og:image" content="<?= oxyE(OXY_PUBLIC_URL . '/assets/img/preview-dashboard.jpg') ?>">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="<?= oxyE($pageTitle) ?>">
  <meta name="twitter:description" content="<?= oxyE($page['description'] ?? 'OxyFit is membership management software for gyms, studios and sports academies.') ?>">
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
<?php oxyPublicMegaMenu('product', $menu, $active); ?>
<?php oxyPublicMegaMenu('solutions', $menu, $active); ?>
          <li class="nav-item"><a class="nav-trigger<?= $isActive('docs') ?>" href="<?= oxyE(OXY_DOCS_URL) ?>">Docs</a></li>
<?php oxyPublicMegaMenu('company', $menu, $active); ?>
        </ul>
      </nav>

      <div class="header-actions">
        <a class="btn btn-ghost btn-sm" href="<?= OXY_LOGIN_URL ?>">Log in</a>
        <a class="btn btn-primary btn-sm" href="demo">Book a demo</a>
        <button type="button" class="nav-toggle" data-nav-toggle aria-controls="mobile-nav" aria-expanded="false" aria-label="Open menu"><span class="material-symbols-outlined">menu</span></button>
      </div>
    </div>

    <div class="mobile-nav" id="mobile-nav" hidden>
      <details class="m-group"><summary><?= oxyE($menu['product']['label']) ?> <span class="material-symbols-outlined">expand_more</span></summary>
        <div class="m-links">
<?php foreach ($features as $c): ?>
          <a href="<?= oxyE($c['href']) ?>"><span class="material-symbols-outlined"><?= oxyE($c['icon']) ?></span><?= oxyE($c['title']) ?></a>
<?php endforeach; ?>
        </div>
      </details>
      <details class="m-group"><summary><?= oxyE($menu['solutions']['label']) ?> <span class="material-symbols-outlined">expand_more</span></summary>
        <div class="m-links">
<?php foreach ($solutions as $s): ?>
          <a href="<?= oxyE($s['href']) ?>"><span class="material-symbols-outlined"><?= oxyE($s['icon']) ?></span><?= oxyE($s['title']) ?></a>
<?php endforeach; ?>
        </div>
      </details>
      <a class="m-top" href="<?= oxyE(OXY_DOCS_URL) ?>">Docs</a>
      <details class="m-group"><summary><?= oxyE($menu['company']['label']) ?> <span class="material-symbols-outlined">expand_more</span></summary>
        <div class="m-links">
<?php foreach ($menu['company']['items'] as $c): ?>
          <a href="<?= oxyE($c['href']) ?>"><span class="material-symbols-outlined"><?= oxyE($c['icon']) ?></span><?= oxyE($c['title']) ?></a>
<?php endforeach; ?>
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
    oxyPublicMainBanner();
}

function oxyPublicCta(): void {
    ?>
    <section class="section">
      <div class="container">
        <div class="cta-band reveal">
          <div>
            <h2>See OxyFit with your own data</h2>
            <p>Book a 30-minute walkthrough. We will set up your branches, roles and workflows with you.</p>
          </div>
          <div class="cta-actions">
            <a href="demo" class="btn btn-light">Book a demo</a>
            <a href="contact" class="btn btn-outline-light">Contact our team</a>
          </div>
        </div>
      </div>
    </section>
<?php
}

/** Contact / demo request form. Posts to /api/public/contact; leads go to the CRM and to the OxyFit inbox. */
function oxyPublicContactForm(string $defaultType, string $heading, string $intro): void {
    $solutions = oxyPublicData('solutions')['solutions'] ?? [];
    $types = [
        'demo' => 'Book a demo',
        'subscription' => 'Subscription & billing',
        'general' => 'General question',
        'technical' => 'Technical support',
    ];
    $userBands = ['1–10', '11–25', '26–50', '51–100', '101–250', '250+'];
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
                  <label for="f-name">Contact person <span class="req">*</span></label>
                  <input id="f-name" name="name" class="input" autocomplete="name" placeholder="Your full name" required>
                  <span class="field-error"></span>
                </div>
                <div class="field">
                  <label for="f-business">Business name <span class="req" data-demo-only>*</span></label>
                  <input id="f-business" name="business" class="input" autocomplete="organization" placeholder="Your gym, studio or academy">
                  <span class="field-error"></span>
                </div>
                <div class="field">
                  <label for="f-email">Work email <span class="req">*</span></label>
                  <input id="f-email" name="email" type="email" class="input" autocomplete="email" placeholder="you@business.com" required>
                  <span class="field-error"></span>
                </div>
                <div class="field">
                  <label for="f-phone">Phone / WhatsApp <span class="req" data-demo-only>*</span></label>
                  <input id="f-phone" name="phone" type="tel" class="input" autocomplete="tel" placeholder="+91 98765 43210">
                  <span class="field-error"></span>
                </div>
                <div class="field">
                  <label for="f-btype">Business category <span class="req" data-demo-only>*</span></label>
                  <select id="f-btype" name="businessType" class="select">
                    <option value="">Select your business category</option>
<?php foreach ($solutions as $s): ?>
                    <option value="<?= oxyE($s['title']) ?>" data-id="<?= oxyE($s['id']) ?>"><?= oxyE($s['title']) ?></option>
<?php endforeach; ?>
                    <option value="Other">Other</option>
                  </select>
                  <span class="field-error"></span>
                </div>
                <div class="field">
                  <label for="f-users">Approximate users <span class="req" data-demo-only>*</span></label>
                  <select id="f-users" name="approximateUsers" class="select">
                    <option value="">Select approximate users</option>
<?php foreach ($userBands as $band): ?>
                    <option value="<?= oxyE($band) ?>"><?= oxyE($band) ?> members</option>
<?php endforeach; ?>
                  </select>
                  <span class="field-error"></span>
                </div>
                <div class="field">
                  <label for="f-date">Preferred demo date <span class="req" data-demo-only>*</span></label>
                  <input id="f-date" name="preferredDate" type="date" class="input">
                  <span class="field-error"></span>
                </div>
                <div class="field">
                  <label for="f-time">Preferred demo time <span class="req" data-demo-only>*</span></label>
                  <select id="f-time" name="preferredTime" class="select">
                    <option value="">Select a time slot</option>
                    <option value="Morning (10 AM – 12 PM)">Morning (10 AM – 12 PM)</option>
                    <option value="Afternoon (12 PM – 4 PM)">Afternoon (12 PM – 4 PM)</option>
                    <option value="Evening (4 PM – 7 PM)">Evening (4 PM – 7 PM)</option>
                  </select>
                  <span class="field-error"></span>
                </div>
                <div class="field full">
                  <label for="f-pref">Preferred demo details <span class="opt">(optional)</span></label>
                  <input id="f-pref" name="preferredDetails" class="input" placeholder="Any specific workflow or feature you want to see, or scheduling notes">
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
                  <small>We reply from <a href="mailto:<?= oxyE(oxyPublicContactEmail()) ?>"><?= oxyE(oxyPublicContactEmail()) ?></a>, usually within one business day. See our <a href="privacy">privacy policy</a>.</small>
                  <button type="submit" class="btn btn-primary" data-submit>Send message</button>
                </div>
              </div>
            </form>
          </div>
<?php
}

function oxyPublicContactInfo(): void {
    $hostLabel = preg_replace('/^www\./i', '', (string)(parse_url(OXY_PUBLIC_URL, PHP_URL_HOST) ?: 'www.oxyfit.org'));
    ?>
          <aside class="info-card">
            <div class="info-row"><span class="material-symbols-outlined">mail</span><div><strong>Email</strong><a href="mailto:<?= oxyE(oxyPublicContactEmail()) ?>"><?= oxyE(oxyPublicContactEmail()) ?></a><small>Sales, billing and support</small></div></div>
            <div class="info-row"><span class="material-symbols-outlined">call</span><div><strong>Phone / WhatsApp</strong><a href="tel:<?= oxyE(oxyPublicContactPhoneE164()) ?>"><?= oxyE(oxyPublicContactPhone()) ?></a><small>Mon – Sat, 10 AM – 6 PM IST · <a href="<?= oxyE(oxyPublicWhatsappUrl()) ?>" target="_blank" rel="noopener">Chat on WhatsApp</a></small></div></div>
            <div class="info-row"><span class="material-symbols-outlined">language</span><div><strong>Website</strong><a href="<?= oxyE(OXY_PUBLIC_URL) ?>"><?= oxyE($hostLabel) ?></a><small>Customer log in from the top of any page</small></div></div>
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
        <a href="mailto:<?= oxyE(oxyPublicContactEmail()) ?>" class="footer-contact"><span class="material-symbols-outlined">mail</span><?= oxyE(oxyPublicContactEmail()) ?></a>
        <a href="tel:<?= oxyE(oxyPublicContactPhoneE164()) ?>" class="footer-contact"><span class="material-symbols-outlined">call</span><?= oxyE(oxyPublicContactPhone()) ?></a>
      </div>
      <div class="footer-col">
        <h4>Product</h4>
        <ul role="list">
          <li><a href="product">Product overview</a></li>
<?php foreach ($features as $c): ?>
          <li><a href="features#<?= oxyE($c['id']) ?>"><?= oxyE($c['title']) ?></a></li>
<?php endforeach; ?>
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
          <li><a href="company">Company</a></li>
          <li><a href="contact">Contact</a></li>
          <li><a href="faq">FAQ</a></li>
          <li><a href="<?= oxyE(OXY_DOCS_URL) ?>">Documentation</a></li>
          <li><a href="support">Support</a></li>
          <li><a href="demo">Book a demo</a></li>
          <li><a href="bugs">Bug Tracker</a></li>
          <li><a href="<?= OXY_LOGIN_URL ?>">Customer log in</a></li>
        </ul>
      </div>
    </div>
    <div class="container footer-bottom">
      <p>&copy; <?= date('Y') ?> <?= oxyE($chrome['title'] ?? 'OxyFit') ?>. All rights reserved.</p>
      <nav aria-label="Legal"><a href="privacy">Privacy</a><a href="terms">Terms</a><a href="cookie">Cookies</a><a href="contact">Contact</a><a href="faq">FAQ</a><a href="<?= oxyE(OXY_DOCS_URL) ?>">Docs</a></nav>
    </div>
  </footer>
  <script src="assets/site.js" defer></script>
</body>
</html>
<?php
}
