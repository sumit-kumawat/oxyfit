# Multi-tenant domains & hosting

OxyFit resolves the active organisation from the request hostname, not from a query parameter. Each customer can use a subdomain on the platform domain, a custom domain, or a shared deployment with separate tenants.

## Host types

| Host pattern | Purpose | Behaviour |
| --- | --- | --- |
| `www.oxyfit.app`, `www.oxyfit.org` | Public marketing website | Public pages and login links |
| `docs.oxyfit.app`, `docs.oxyfit.org` | Documentation portal | Docs only; app/public paths return 421 |
| `oxyfit.app`, `oxyfit.org` | Bare platform domain | Redirects to `www` |
| `demo.oxyfit.app` | Demo tenant | Resolves to the demo organisation |
| `cust1.oxyfit.app` | Customer tenant | Resolves to that customer's organisation |
| Custom hostname | Customer-owned domain | Resolves through a validated host mapping |

All hosts are validated against an explicit allowlist built from environment values, platform domains and configured tenant domains. Unknown or malformed hosts are rejected with `400`, which prevents host-header injection and cross-tenant leakage.

## Central resolution

Host resolution lives in `includes/functions.php`:

- `oxyfitNormalizeRequestHost()` — normalises case, port and trailing dot.
- `oxyfitPlatformDomainList()` — lists configured platform domains.
- `oxyfitResolveHostContext()` — returns the host type, context and tenant mapping.
- `oxyfitIsHostAllowed()` — rejects unknown hosts.
- `resolveInstitutionIdByHost()` — maps the host to an organisation for auth, branding and public flows.

The API router, main app shell, public site, docs renderer, admission form and belt exam form all enforce host policy before serving content.

## Environment configuration

Set these in `.env` (or your hosting environment):

```ini
OXYFIT_PUBLIC_SITE_URL=https://www.oxyfit.app
OXYFIT_PLATFORM_DOMAINS=oxyfit.app,oxyfit.org
OXYFIT_ALLOWED_HOSTS=demo.oxyfit.app,cust1.oxyfit.app
OXYFIT_DOCS_CANONICAL_BASE=https://www.oxyfit.app/docs
# Only for local development:
OXYFIT_ALLOW_UNKNOWN_HOSTS=1
```

Deploy `public/` to the document root when using separate hosts. The bundled `.htaccess` files provide extension-free routes and `/docs` rewriting on Apache. On Nginx, add equivalent try-files rules and pass the original `Host` header to PHP.

## Sessions, branding and auth

- Session cookies are scoped to the resolved tenant. A user from another organisation cannot authenticate or keep a session on a tenant host.
- Tenant branding is applied only when configured and valid; missing logos or colours fall back to the central `oxyfit.app` defaults.
- Wildcard DNS (`*.oxyfit.app`) plus a valid TLS certificate is recommended for subdomain deployments. Custom domains need their own certificate and a mapping to the correct organisation.

> [!WARNING]
> Request parameters such as `?institution=...` are never trusted on their own. Tenant selection always requires the host to be configured and allowed. Do not enable `OXYFIT_ALLOW_UNKNOWN_HOSTS` in production.
