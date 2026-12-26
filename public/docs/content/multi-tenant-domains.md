# Multi-tenant domains & hosting

OxyFit separates its public website, documentation portal and SaaS application onto distinct domains. The active organisation is always resolved from the validated request hostname, never from a query parameter or arbitrary header.

## Domain separation

| Host pattern | Purpose | Behaviour |
| --- | --- | --- |
| `www.oxyfit.org` | Public website | Marketing, legal, support, FAQ, demo booking and the public Bug Tracker |
| `oxyfit.org` | Bare public domain | `301` redirect to `https://www.oxyfit.org/` |
| `docs.oxyfit.org` | Documentation | Docs only; app/API/public paths return `421` |
| `www.oxyfit.app` | Legacy public host | `301` redirect to `https://www.oxyfit.org/` |
| `docs.oxyfit.app` | Legacy docs host | `301` redirect to `https://docs.oxyfit.org/` (strips `/docs`) |
| `oxyfit.app` | SaaS base / API | App shell, APIs and mobile config; designated public redirect only when enabled |
| `demo.oxyfit.app` | Demo tenant | Resolves to the demo organisation and never redirects to the public site |
| `cust1.oxyfit.app` | Customer tenant | Resolves to that customer's organisation and never redirects |
| `app.oxyfit.app` | Hosted app host | Reserved platform app host |
| Custom hostname | Customer-owned domain | Resolves through a validated host mapping |

All hosts are validated against the central domain configuration and an explicit allowlist. Unknown or malformed hosts are rejected with `400`, which prevents host-header injection and cross-tenant leakage. `oxyfit.app` bare host redirects to the public site only when `OXYFIT_APEX_REDIRECT_TO_PUBLIC=1` is set; API and cron paths remain available for mobile clients.

## Central configuration

Every domain and URL is defined once in `public/_domains.php`:

- `oxyfitDomainConfig()` — canonical public, docs, SaaS, API, mobile, demo, contact and phone settings.
- `oxyfitDomainClassifyHost()` — classifies reserved hosts and legacy redirects.
- `oxyfitPublicUrl()`, `oxyfitDocsUrl()`, `oxyfitTenantUrl()` — URL builders for the public site, docs and tenant subdomains.
- `oxyfitDomainDefineConstants()` — publishes `OXYFIT_PUBLIC_URL`, `OXYFIT_DOCS_URL`, `OXYFIT_SAAS_URL`, `OXYFIT_API_URL`, `OXYFIT_LOGIN_URL`, `OXYFIT_DEMO_URL`, `OXYFIT_TENANT_PATTERN`, `OXYFIT_MOBILE_CONFIG_URL`, `OXYFIT_PRODUCT_EMAIL` and related constants.

Host resolution lives in `includes/functions.php`:

- `oxyfitNormalizeRequestHost()` — normalises case, port and trailing dot.
- `oxyfitPlatformDomainList()` — lists configured platform domains.
- `oxyfitResolveHostContext()` — returns the host type, context and tenant mapping.
- `oxyfitEnforceHostPolicy()` — enforces canonical HTTPS, legacy redirects and strict entry separation.
- `resolveInstitutionIdByHost()` — maps the host to an organisation for auth, branding and public flows.

The API router, main app shell, public site, docs renderer, admission form and belt exam form all enforce host policy before serving content.

## Environment configuration

Set these in `.env` (or in your hosting environment) only when overriding the central defaults:

```ini
# Central defaults (shown for reference — these are used when unset)
OXYFIT_PUBLIC_SITE_URL=https://www.oxyfit.org
OXYFIT_DOCS_URL=https://docs.oxyfit.org
OXYFIT_SAAS_URL=https://oxyfit.app
OXYFIT_API_URL=https://oxyfit.app/api
OXYFIT_DEMO_URL=https://demo.oxyfit.app
OXYFIT_MOBILE_CONFIG_URL=https://oxyfit.app/api/public/mobile-config
OXYFIT_PLATFORM_BASE_DOMAIN=oxyfit.app
OXYFIT_PUBLIC_EMAIL=oxyfit@oxyfit.org
OXYFIT_PUBLIC_PHONE=+91 80070 60308

# Optional deployment overrides
OXYFIT_ALLOWED_HOSTS=demo.oxyfit.app,cust1.oxyfit.app
OXYFIT_APEX_REDIRECT_TO_PUBLIC=0
# Only for local development:
OXYFIT_ALLOW_UNKNOWN_HOSTS=1
```

Deploy `public/` to the public website document root, `public/docs/` to the documentation host root, and the core app to the SaaS host. The bundled `.htaccess` files provide extension-free routes, canonical redirects and security headers on Apache/LiteSpeed. On Nginx, add equivalent try-files rules and pass the original `Host` header to PHP.

## Sessions, branding and auth

- Session cookies are scoped to the resolved tenant. A user from another organisation cannot authenticate or keep a session on a tenant host.
- Tenant branding is applied only when configured and valid; missing logos or colours fall back to the central OxyFit defaults.
- Mobile apps must use the SaaS API base URL and resolve the tenant from the selected tenant subdomain or validated host; never hardcode a single customer tenant.
- Wildcard DNS (`*.oxyfit.app`) plus a valid TLS certificate is recommended for subdomain deployments. Custom domains need their own certificate and a mapping to the correct organisation.

> [!WARNING]
> Request parameters such as `?institution=...` are never trusted on their own. Tenant selection always requires the host to be configured and allowed. Do not enable `OXYFIT_ALLOW_UNKNOWN_HOSTS` in production.
