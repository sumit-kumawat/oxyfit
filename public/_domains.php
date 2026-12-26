<?php
/**
 * OxyFit — Central domain & ecosystem configuration.
 *
 * Single source of truth for every OxyFit URL:
 *   - Public website:  https://www.oxyfit.org   (bare oxyfit.org -> www)
 *   - Documentation:   https://docs.oxyfit.org  (docs only)
 *   - SaaS / tenants:  https://oxyfit.app, https://<tenant>.oxyfit.app, https://demo.oxyfit.app
 *   - API / mobile:    https://oxyfit.app/api
 *
 * Every link, canonical tag, redirect, e-mail template, setup wizard screen,
 * deployment script and mobile configuration reads from here. Never hardcode a
 * domain elsewhere. Deployments may override values through the environment,
 * but the defaults always follow the public / docs / SaaS separation.
 */

if (!function_exists('oxyfitDomainEnv')) {
    function oxyfitDomainEnv(string $key, string $default = ''): string
    {
        $value = getenv($key);
        if ($value === false || trim((string)$value) === '') {
            return $default;
        }
        return trim((string)$value);
    }
}

if (!function_exists('oxyfitDomainBoolEnv')) {
    function oxyfitDomainBoolEnv(string $key, bool $default = false): bool
    {
        $value = strtolower(oxyfitDomainEnv($key, $default ? '1' : '0'));
        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }
}

if (!function_exists('oxyfitDomainNormalizeUrl')) {
    function oxyfitDomainNormalizeUrl(string $url, string $fallback): string
    {
        $url = rtrim(trim($url), '/');
        if ($url === '' || !preg_match('#^https?://[^\s/]+#i', $url)) {
            return rtrim($fallback, '/');
        }
        return $url;
    }
}

if (!function_exists('oxyfitDomainConfig')) {
    /**
     * Resolve the complete central domain configuration (cached per request).
     */
    function oxyfitDomainConfig(): array
    {
        static $config = null;
        if (is_array($config)) {
            return $config;
        }

        $publicUrl = oxyfitDomainNormalizeUrl(
            oxyfitDomainEnv('OXYFIT_PUBLIC_SITE_URL', ''),
            'https://www.oxyfit.org'
        );
        $publicHost = strtolower((string)(parse_url($publicUrl, PHP_URL_HOST) ?: 'www.oxyfit.org'));
        $publicBareHost = preg_replace('/^www\./i', '', $publicHost) ?: 'oxyfit.org';

        $saasDomain = strtolower(oxyfitDomainEnv('OXYFIT_PLATFORM_BASE_DOMAIN', 'oxyfit.app'));
        $saasDomain = preg_replace('/[^a-z0-9.-]/', '', $saasDomain) ?: 'oxyfit.app';
        $saasUrl = oxyfitDomainNormalizeUrl(
            oxyfitDomainEnv('OXYFIT_SAAS_URL', ''),
            'https://' . $saasDomain
        );
        $saasHost = strtolower((string)(parse_url($saasUrl, PHP_URL_HOST) ?: $saasDomain));

        $docsUrl = oxyfitDomainNormalizeUrl(
            oxyfitDomainEnv('OXYFIT_DOCS_URL', ''),
            'https://docs.oxyfit.org'
        );
        $docsHost = strtolower((string)(parse_url($docsUrl, PHP_URL_HOST) ?: 'docs.oxyfit.org'));

        $loginUrl = rtrim(oxyfitDomainNormalizeUrl(
            oxyfitDomainEnv('OXYFIT_LOGIN_URL', ''),
            $saasUrl
        ), '/') . '/';

        $apiUrl = rtrim(oxyfitDomainNormalizeUrl(
            oxyfitDomainEnv('OXYFIT_API_URL', ''),
            $saasUrl . '/api'
        ), '/');

        $demoUrl = rtrim(oxyfitDomainNormalizeUrl(
            oxyfitDomainEnv('OXYFIT_DEMO_URL', ''),
            'https://demo.' . $saasDomain
        ), '/');

        $mobileConfigUrl = rtrim(oxyfitDomainNormalizeUrl(
            oxyfitDomainEnv('OXYFIT_MOBILE_CONFIG_URL', ''),
            $apiUrl . '/public/mobile-config'
        ), '/');

        $emailEnv = oxyfitDomainEnv('OXYFIT_PUBLIC_EMAIL', '');
        $productEmail = filter_var($emailEnv, FILTER_VALIDATE_EMAIL) ? $emailEnv : 'oxyfit@oxyfit.org';
        $phoneEnv = oxyfitDomainEnv('OXYFIT_PUBLIC_PHONE', '');
        $productPhone = preg_match('/^\+?[0-9][0-9\s\-().]{5,29}$/', $phoneEnv) ? $phoneEnv : '+91 80070 60308';

        $config = [
            'publicUrl' => $publicUrl,
            'publicHost' => $publicHost,
            'publicBareHost' => $publicBareHost,
            'docsUrl' => $docsUrl,
            'docsHost' => $docsHost,
            'saasDomain' => $saasDomain,
            'saasHost' => $saasHost,
            'saasUrl' => $saasUrl,
            'loginUrl' => $loginUrl,
            'apiUrl' => $apiUrl,
            'demoUrl' => $demoUrl,
            'demoHost' => strtolower((string)(parse_url($demoUrl, PHP_URL_HOST) ?: ('demo.' . $saasDomain))),
            'tenantPattern' => 'https://{tenant}.' . $saasDomain,
            'mobileConfigUrl' => $mobileConfigUrl,
            'contactEmail' => $productEmail,
            'contactPhone' => $productPhone,
            'contactPhoneE164' => '+' . preg_replace('/\D+/', '', $productPhone),
            'whatsappUrl' => 'https://wa.me/' . ltrim('+' . preg_replace('/\D+/', '', $productPhone), '+'),
            'legacyPublicHost' => 'www.' . $saasDomain,
            'legacyDocsHost' => 'docs.' . $saasDomain,
            'apexRedirectToPublic' => oxyfitDomainBoolEnv('OXYFIT_APEX_REDIRECT_TO_PUBLIC', false),
            'localHosts' => ['localhost', '127.0.0.1', '::1', '[::1]'],
        ];
        return $config;
    }
}

if (!function_exists('oxyfitDomainDefineConstants')) {
    /**
     * Publish the central domain values as constants for legacy call sites.
     */
    function oxyfitDomainDefineConstants(): void
    {
        $c = oxyfitDomainConfig();
        $definitions = [
            'OXYFIT_PUBLIC_DOMAIN' => $c['publicHost'],
            'OXYFIT_PUBLIC_BARE_DOMAIN' => $c['publicBareHost'],
            'OXYFIT_PUBLIC_URL' => $c['publicUrl'],
            'OXYFIT_PRODUCT_URL' => $c['publicUrl'],
            'OXYFIT_DOCS_DOMAIN' => $c['docsHost'],
            'OXYFIT_DOCS_URL' => $c['docsUrl'],
            'OXYFIT_SAAS_DOMAIN' => $c['saasHost'],
            'OXYFIT_PLATFORM_BASE_DOMAIN' => $c['saasDomain'],
            'OXYFIT_SAAS_URL' => $c['saasUrl'],
            'OXYFIT_LOGIN_URL' => $c['loginUrl'],
            'OXYFIT_API_URL' => $c['apiUrl'],
            'OXYFIT_DEMO_URL' => $c['demoUrl'],
            'OXYFIT_TENANT_PATTERN' => $c['tenantPattern'],
            'OXYFIT_MOBILE_CONFIG_URL' => $c['mobileConfigUrl'],
            'OXYFIT_PRODUCT_EMAIL' => $c['contactEmail'],
            'OXYFIT_PRODUCT_PHONE' => $c['contactPhone'],
            'OXYFIT_PRODUCT_PHONE_E164' => $c['contactPhoneE164'],
            'OXYFIT_PRODUCT_WHATSAPP' => $c['whatsappUrl'],
        ];
        foreach ($definitions as $name => $value) {
            if (!defined($name)) {
                define($name, $value);
            }
        }
    }
}

if (!function_exists('oxyfitPublicUrl')) {
    /** Build an absolute URL on the canonical public website. */
    function oxyfitPublicUrl(string $path = ''): string
    {
        $c = oxyfitDomainConfig();
        $path = trim($path);
        if ($path === '' || $path === '/') return $c['publicUrl'] . '/';
        return $c['publicUrl'] . '/' . ltrim($path, '/');
    }
}

if (!function_exists('oxyfitDocsUrl')) {
    /** Build an absolute URL on the canonical documentation host. */
    function oxyfitDocsUrl(string $path = ''): string
    {
        $c = oxyfitDomainConfig();
        $path = trim($path);
        if ($path === '' || $path === '/') return $c['docsUrl'] . '/';
        return $c['docsUrl'] . '/' . ltrim($path, '/');
    }
}

if (!function_exists('oxyfitTenantUrl')) {
    /** Build a tenant subdomain URL under the SaaS base domain. */
    function oxyfitTenantUrl(string $tenant, string $path = ''): string
    {
        $c = oxyfitDomainConfig();
        $label = strtolower(trim($tenant));
        $label = preg_replace('/[^a-z0-9-]/', '', $label);
        if ($label === '') return $c['saasUrl'] . '/';
        $url = 'https://' . $label . '.' . $c['saasDomain'];
        $path = trim($path);
        return $url . ($path === '' || $path === '/' ? '/' : '/' . ltrim($path, '/'));
    }
}

if (!function_exists('oxyfitDomainClassifyHost')) {
    /**
     * Pure reserved-host classification shared by the app, public site and docs.
     * Tenant/custom hosts are resolved against the database by the app resolver.
     */
    function oxyfitDomainClassifyHost(string $host): array
    {
        $c = oxyfitDomainConfig();
        $host = strtolower(trim($host));
        $host = preg_replace('/:\d+$/', '', $host) ?? '';
        $out = ['host' => $host, 'kind' => 'unknown', 'canonicalHost' => $host, 'redirect' => '', 'isLocal' => false];

        if ($host === '') return $out;
        if (in_array($host, $c['localHosts'], true)) {
            $out['kind'] = 'local';
            $out['isLocal'] = true;
            return $out;
        }
        if ($host === $c['publicHost']) {
            $out['kind'] = 'public';
            return $out;
        }
        if ($host === $c['publicBareHost']) {
            $out['kind'] = 'public';
            $out['canonicalHost'] = $c['publicHost'];
            $out['redirect'] = $c['publicUrl'];
            return $out;
        }
        if ($host === $c['docsHost']) {
            $out['kind'] = 'docs';
            return $out;
        }
        if ($host === $c['legacyDocsHost']) {
            $out['kind'] = 'docs_legacy';
            $out['canonicalHost'] = $c['docsHost'];
            $out['redirect'] = $c['docsUrl'];
            return $out;
        }
        if ($host === $c['legacyPublicHost']) {
            $out['kind'] = 'public_legacy';
            $out['canonicalHost'] = $c['publicHost'];
            $out['redirect'] = $c['publicUrl'];
            return $out;
        }
        if ($host === $c['saasDomain']) {
            // The SaaS apex always routes as the app host; oxyfitEnforceHostPolicy
            // optionally redirects public GET/HEAD traffic to the website while
            // keeping /api and /cron available for mobile and API clients.
            $out['kind'] = 'app';
            return $out;
        }
        if ($host === 'app.' . $c['saasDomain']) {
            $out['kind'] = 'app';
            return $out;
        }
        if ($host === $c['demoHost']) {
            $out['kind'] = 'tenant_candidate';
            return $out;
        }
        $suffix = '.' . $c['saasDomain'];
        if (substr($host, -strlen($suffix)) === $suffix) {
            $label = substr($host, 0, -strlen($suffix));
            if ($label !== '' && strpos($label, '.') === false) {
                if (in_array($label, ['www', 'docs', 'app', 'api', 'admin', 'static', 'cdn', 'mail'], true)) {
                    return $out;
                }
                $out['kind'] = 'tenant_candidate';
                return $out;
            }
        }
        return $out;
    }
}
