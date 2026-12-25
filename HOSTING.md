# OxyFit — Hosting, Domains & Deployment

This guide covers cPanel/Hostinger, Apache/LiteSpeed and Nginx deployments, the three release archives, the 10-step installation wizard, multi-domain/tenant routing, the documentation portal, demo-data cron jobs, HTTPS/canonical URLs and known limitations.

## What you are installing

This project folder is the complete OxyFit application. Create release archives from it (excluding local config secrets, `config/installed.lock`, runtime uploads/backups, `*.sqlite*` and test/temp files) so a deployment ships **without** a database and without an install lock, and the **10-step Installation Wizard runs on first access**.

### Release archives (same version for every package)

Run `./scripts/package-release.sh` from the project folder to build three archives using the version in `version.txt`:

- `oxyfit-core-<version>.zip` — core application for the app host (no `public/`, local database, secrets, install lock, tests or runtime uploads/backups content).
- `oxyfit-public-<version>.zip` — contents of `public/` for the public website host. It includes `public/docs/` so `https://www.oxyfit.app/docs` works when extracted at that site's document root.
- `oxyfit-docs-<version>.zip` — contents of `public/docs/` for standalone documentation hosting such as `https://docs.oxyfit.app` or `https://docs.oxyfit.org` (extract at that host's root, or into a subfolder with the matching base-path variables).

All three archives share the exact `version.txt` number. Keep hidden `.htaccess` files when uploading.

## Requirements

- PHP 7.4+ compatible, PHP 8.1+ recommended, with `pdo_sqlite` and/or `pdo_mysql`, `curl`, `mbstring`, `openssl`, `json` (GD recommended for images).
- `config/`, `uploads/` and `backups/` must be **writable** by the web server. The wizard's **Create & Fix Permissions** action is POST + CSRF protected (and requires a ROOT session on an installed site); otherwise `chmod 755` as appropriate for your host.
- Apache + `mod_rewrite` (or LiteSpeed equivalent) is recommended so the bundled `.htaccess` rules provide clean URLs, `/docs` routing, security headers and private-file blocking. cPanel/Hostinger enable this by default.
- HTTPS in production. Set `OXYFIT_ENV=production`, `OXYFIT_SITE_URL`/`APP_URL` and, behind a CDN/proxy, `OXYFIT_TRUSTED_PROXIES`. Do not set `OXYFIT_LOCAL_DEV_PASSWORD` in production.
- A cron facility (cPanel cron, system crontab or an external URL cron) for scheduled jobs and optional hourly demo-data restoration.

## Installation wizard (10 steps)

On a fresh deployment, opening `/` redirects to the clean `/setup` URL (never exposed as `.php`).

1. **Welcome** — overview and safety notes.
2. **Environment Check** — PHP version/extensions and writable directories, with a permission fixer.
3. **Database Configuration** — choose MySQL/MariaDB or SQLite, enter credentials and run **Test Database Connection**. Existing databases can be synced (keep data, add missing tables/columns) or reset in fresh mode.
4. **Application Configuration** — application title/subtitle, timezone, optional base URL and optional branding uploads/URLs.
5. **Organisation / Tenant Setup** — organisation name/code and business category (sets default modules, terminology and fee presets).
6. **ROOT / Administrator Account** — create the platform owner (`root`, fixed username) and the default organisation administrator (`admin`), with your own passwords. There are no universal passwords or auth bypasses.
7. **Module Selection** — choose optional modules such as New Admissions and Belt Exams. Core modules are always included; module access can be changed later without deleting data.
8. **Optional Demo Data Import** — opt in to a clearly marked demo dataset (five records per applicable category with valid relationships). Skip for a clean production install.
9. **Review & Apply** — confirm all values and install.
10. **Installation Complete** — download the one-time credentials/DB backup (`.txt`/`.json`) and launch the portal.

Progress and non-secret draft values are stored in the browser session so a refresh does not lose entries; **passwords are never stored in the browser**. Each step validates before advancing and the server re-validates on submit. The install button locks while submitting and restores on failure, and database changes are migrations that are safe to retry. After success the wizard writes `config/installed.lock` and `config/database.php`, verifies the created accounts, and closes; reopening requires an authenticated platform administrator (`/setup?force=1`).

## cPanel / Hostinger steps

1. Upload the release archive (or application files) in File Manager and extract into `public_html/` or the site's document root. Keep the app at a single document root; avoid leaving a nested wrapper folder in the URL path.
2. For a separate public website or docs host, upload `oxyfit-public-<version>.zip` or `oxyfit-docs-<version>.zip` to that host's document root instead.
3. Keep hidden files such as `.htaccess` (enable "show hidden files" in the file manager/FTP client).
4. Open the domain in a browser. The wizard appears on first access.
5. Choose **MySQL/MariaDB** (create a DB + user in cPanel first) or **SQLite** (single local file, simplest for testing). Run the connection test.
6. Complete all 10 steps. Sign in at the end with the administrator account you created.
7. Set up cron (below) and confirm HTTPS is active for every hostname you use.

## Domains, DNS and HTTPS

OxyFit resolves the active organisation from the validated request hostname, never from a query parameter. The central resolver lives in `includes/functions.php` (`oxyfitNormalizeRequestHost`, `oxyfitPlatformDomainList`, `oxyfitResolveHostContext`, `oxyfitIsHostAllowed`, `oxyfitEnforceHostPolicy`, `resolveInstitutionIdByHost`). It is enforced by the API router, app shell, public website, docs renderer, admission form, belt exam form and verification page.

| Host pattern | Purpose | Behaviour |
| --- | --- | --- |
| `www.oxyfit.app`, `www.oxyfit.org` | Public marketing website | Public pages and login links |
| `docs.oxyfit.app`, `docs.oxyfit.org` | Documentation portal | Docs only; app/API paths return 421 |
| `oxyfit.app`, `oxyfit.org` | Bare platform domain | 301 redirect to `https://www.<domain>` |
| `app.oxyfit.app` | Hosted app (reserved) | Default platform tenant |
| `demo.oxyfit.app`, `cust1.oxyfit.app`, … | Tenant subdomains | Resolved against tenant code/ID/domain mapping |
| Custom hostname | Customer-owned domain | Resolved through a validated host mapping |
| `localhost`, `127.0.0.1`, `::1` | Local development only | App context for the default tenant |

- **Unknown or malformed hosts** are rejected with HTTP 400 before authentication or routing, preventing host-header injection, cross-tenant leakage and cache poisoning.
- **Tenant isolation** — on tenant-bound hosts, login and existing sessions for users belonging to another organisation are rejected (`oxyfitUserAllowedOnHostTenant`); platform administrators can still access tenants. Session cookies remain tenant-scoped to the host that issued them.
- **Branding fallback** — custom tenant branding applies only when configured and valid; missing logos, icons or backgrounds fall back to the central `oxyfit.app` defaults.

### DNS and TLS checklist

- Point `oxyfit.app`, `www.oxyfit.app`, `www.oxyfit.org`, `docs.oxyfit.app`, `docs.oxyfit.org`, `app.oxyfit.app` (and any used tenant labels) to the correct servers with A/AAAA or CNAME records.
- For subdomain tenants (`demo.oxyfit.app`, `cust1.oxyfit.app`, …), add a wildcard DNS record such as `*.oxyfit.app` and a TLS certificate covering `*.oxyfit.app` (or individual certificates per host). Without wildcard DNS/TLS, each tenant subdomain must be added separately.
- Custom domains need their own DNS record and TLS certificate. The custom hostname must also be configured on the tenant (`institutions.domain`) and permitted by the host allowlist/environment. Do not rely on request parameters for tenant selection.
- Redirect all HTTP traffic to HTTPS at the web server or CDN. Canonical bare domains redirect to `https://www.oxyfit.app/...` / `https://www.oxyfit.org/...`.
- Set environment values in `.env` or hosting environment variables:

```ini
OXYFIT_ENV=production
OXYFIT_PUBLIC_SITE_URL=https://www.oxyfit.app
OXYFIT_LOGIN_URL=https://app.oxyfit.app
OXYFIT_DOCS_URL=https://www.oxyfit.app/docs
OXYFIT_PLATFORM_BASE_DOMAIN=oxyfit.app
OXYFIT_PLATFORM_DOMAINS=oxyfit.app,oxyfit.org
OXYFIT_ALLOWED_HOSTS=demo.oxyfit.app,cust1.oxyfit.app
OXYFIT_DOCS_CANONICAL_BASE=https://www.oxyfit.app/docs
# OXYFIT_PUBLIC_EMAIL=oxyfit@oxyfit.app
# OXYFIT_PUBLIC_PHONE=+91 80070 60308
# Never enable in production:
# OXYFIT_ALLOW_UNKNOWN_HOSTS=1
```

### Nginx equivalents

The bundled `.htaccess` files provide routing for Apache/LiteSpeed. On Nginx, forward the original `Host` header and replicate the rules. Example app host (`app.oxyfit.app` and tenant subdomains, core at `/var/www/oxyfit-core`):

```nginx
server {
    listen 443 ssl http2;
    server_name app.oxyfit.app demo.oxyfit.app cust1.oxyfit.app;
    root /var/www/oxyfit-core;
    index index.php;

    location ~ ^/(config|includes|scripts|tests|backups)/ { deny all; }
    location ~* \.(sqlite|sqlite-wal|sqlite-shm|sql|lock|log|bak|env|zip|tar|gz)$ { deny all; }

    location /api/ { rewrite ^/api/(.*)$ /api/router.php last; }
    location ~ ^/(admission|belt-exam|verify|setup)/?$ {
        rewrite ^/(admission|belt-exam|verify|setup)/?$ /$1.php last;
    }
    location / { try_files $uri $uri/ /index.php?$query_string; }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param HTTP_HOST $http_host;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }
}
```

Public website host (root `/var/www/oxyfit-public`):

```nginx
server {
    listen 443 ssl http2;
    server_name www.oxyfit.app www.oxyfit.org;
    root /var/www/oxyfit-public;
    index index.php;

    location ~ ^/docs/(content|manifest\.php) { return 404; }
    location ~ ^/docs/.*\.(md|json)$ { return 404; }
    location /docs/ { try_files $uri $uri/ /docs/index.php?$query_string; }
    location = /docs { try_files /docs/index.php =404; }
    location / { try_files $uri $uri/ /404.php; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param HTTP_HOST $http_host;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }
}
```

Standalone docs host (`root /var/www/oxyfit-docs`):

```nginx
server {
    listen 443 ssl http2;
    server_name docs.oxyfit.app docs.oxyfit.org;
    root /var/www/oxyfit-docs;
    index index.php;

    location ~ ^/(content|manifest\.php) { rewrite ^ /index.php last; }
    location ~ \.(md|json)$ { rewrite ^ /index.php last; }
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param HTTP_HOST $http_host;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }
}
```

Set `OXYFIT_DOCS_BASE_PATH` and `OXYFIT_DOCS_CANONICAL_BASE` when the standalone docs folder is deployed under a subfolder.

## Cron, scheduled jobs and demo restoration

Scheduled jobs and the queue worker run through `api/cron.php`. The hourly demo restoration is idempotent and uses a short-lived database lock to prevent overlapping runs.

- **CLI (recommended)** — schedule every 5 minutes (or hourly if you only need demo restoration):

```cron
*/5 * * * * /usr/bin/php /home/USER/public_html/api/cron.php >> /home/USER/oxyfit-cron.log 2>&1
```

Never paste the `*/5 * * * *` schedule into a cPanel **Command** field; cPanel has separate schedule fields.

- **URL cron** — call `https://app.oxyfit.app/api/cron.php` with header `X-Cron-Secret: <secret>` (shown on the wizard completion screen and stored encrypted in config). Secrets are accepted only via the header, never the query string. Do not use `/api/cron/update` — that is the git self-updater, not the queue worker.
- **Demo restoration only** — `https://app.oxyfit.app/api/cron/demo-restore` accepts `GET`/`POST` with the same `X-Cron-Secret` header, CLI access, or an authenticated ROOT session (the UI **Run Restoration Now** button uses the ROOT API). Use `force=1` only when an immediate recreation is intended.
- Restoration creates the demo batch only for organisations with an active demo batch and automatic restoration enabled. If no demo batch exists, or the next run is not yet due, the scheduler skips without creating data. Results, errors, timestamps and the next due time appear in **System → Demo Data Management** and the audit log.

## Documentation (`/docs`, `docs.oxyfit.app`, `docs.oxyfit.org`)

The documentation portal is self-contained in `public/docs/` and has 26 sections across eight categories (including Deployment & tenancy), with search, breadcrumbs, previous/next links, an on-page table of contents, callouts, version badge and responsive layout.

- **Inside the app / public website**: keep `public/docs/` in place. `/docs` and `/docs/` both open the same homepage with no portal capture and no redirect loop; nested routes such as `/docs/getting-started` and `/docs/multi-tenant-domains` resolve through the clean URL front controller. Assets (`/docs/assets/...`) are served directly. Can add `www.oxyfit.app/docs`, `www.oxyfit.org/docs`, `docs.oxyfit.app` and `docs.oxyfit.org` where deployed.
- **Standalone docs sub-site**: upload `oxyfit-docs-<version>.zip` to the docs host's document root. The folder has its own `.htaccess` and routes nested clean URLs relative to the folder; no app config or database is required. Override `OXYFIT_DOCS_BASE_PATH` / `OXYFIT_DOCS_CANONICAL_BASE` for subfolder hosting.
- Markdown sources (`content/*.md`), `manifest.php`, JSON data and dotfiles are blocked from direct HTTP access; unknown docs paths return the documentation's own 404 page. No `.php`/`.html` addresses are exposed (old ones redirect or 404).
- Docs hosts serving app/API paths return 421; unknown hosts return 400. The docs renderer merges safe public branding from the app database when available and falls back to central `oxyfit.app` defaults.

## Public website and contact details

- Public pages live in `public/` and resolve without extensions: `/public/` locally and `/` on the `www.oxyfit.app` / `www.oxyfit.org` hosts. Canonical addresses are `https://www.oxyfit.app/` plus `/about`, `/features`, `/solutions`, `/pricing`, `/contact`, `/support`, `/faq`, `/demo`, `/login`, `/privacy`, `/terms` and `/docs` (the `.org` host uses its own domain).
- Keep `public/.htaccess` next to the public files. It redirects old `.php`/`.html` addresses to clean URLs, serves clean pages, maps `/docs/*` to the docs front controller, blocks internal files and returns OxyFit's own 404 page. Old `/public/...` links on a standalone public host redirect to the same page at the root.
- The public **Login** button and `/login` open the hosted app sign-in page (`https://app.oxyfit.app/` by default; override `OXYFIT_LOGIN_URL`).
- Central product contact details are `oxyfit@oxyfit.app` and `+91 80070 60308`. Override per deployment with `OXYFIT_PUBLIC_EMAIL` and `OXYFIT_PUBLIC_PHONE`, or set tenant-specific details in Branding & Application Configuration.

## Branding and white-label

Default core product branding is centralised as `oxyfit.app` across the app, setup wizard, public website, docs, emails/notifications, documents and error screens. Custom branding is configured in **System & Admin → Branding & Application Configuration** (tenant-scoped when a custom domain/subdomain resolves a tenant). Tenant overrides apply only when configured and valid; missing custom logo/icon/background assets fall back to the central `oxyfit.app` defaults. The **Website** tab supports a main banner and an Instagram gallery (up to 24 post links, no Instagram credentials or scraping).

## Post-install security and updates

- Setup locks itself after completion and redirects away from `/setup`. Use `/setup?force=1` only from an authenticated platform-administrator session (or delete `config/installed.lock` + `config/database.php` for a deliberate reinstall).
- Keep `.htaccess` intact — it blocks direct web access to `config/`, `includes/`, `scripts/`, `tests/`, backups, archives, `.sqlite`, `db.json`, `version.txt` and dotfiles, and sets CSP/security headers. `public/.htaccess` and `public/docs/.htaccess` protect the website/docs deployments.
- Built-in database exports (platform administrator only) redact password/token/secret columns and `config` secret keys. For complete disaster recovery use `mysqldump` or a filesystem snapshot of the SQLite file.
- First boot after an update runs additive, non-destructive migrations automatically (including demo-data marker columns/tables and session/auth columns). No existing business table is dropped or recreated.
- Delete `config/.bootstrap_credentials.json` after recording the generated passwords safely; the wizard's one-time credential download expires after 15 minutes.
- Normal sign-out clears the auth notice. Inactivity/expired/invalid/forced-sign-out reasons are classified by the backend and shown only when genuine.

## Re-running the installer on a live deployment

- Open `/setup?force=1` as an authenticated platform administrator. The wizard re-verifies the schema and **overwrites the `root` / `admin` passwords with the values you enter**. After finishing, log in with those exact values.
- For a **true fresh install** (for example after uploading a new release over an old deployment), first delete stale runtime files from the domain root, or the old database/lock is reused:
  - `db.json` (legacy import source)
  - `oxyfit_manager.sqlite`, `oxyfit_manager.sqlite-wal`, `oxyfit_manager.sqlite-shm`
  - `config/installed.lock` and `config/database.php`
  - `config/.bootstrap_credentials.json`
  Then run the wizard and choose fresh database mode when prompted.

## Troubleshooting

### HTTP 400 "Unrecognized host" on a new domain or tenant subdomain
The host is not in the configured platform domains, tenant mappings or allowlist. Add the DNS record, set the tenant's `domain` (or code/subdomain label) in the database, and include it in `OXYFIT_ALLOWED_HOSTS` if it is not under the configured platform domains. Never enable `OXYFIT_ALLOW_UNKNOWN_HOSTS` in production. Confirm the proxy/web server passes the original `Host` header.

### HTTP 421 on `docs.oxyfit.app` or `docs.oxyfit.org`
The docs host is serving the app/API entry point. Docs hosts only serve documentation; app/API requests belong on `app.oxyfit.app` or the tenant host.

### `/docs` fails or loops
Ensure the Apache `.htaccess` is present (hidden file) or the Nginx rules above are applied, and that `public/docs/` is deployed. `/docs` and `/docs/` must both land on the same documentation homepage; `.php`/`.html` docs addresses are not exposed. Unknown docs paths should return the docs 404 page, not the host's page.

### "404 Not Found" on `/admission`, `/belt-exam`, `/verify` or links inside the portal
Rewrite support (`mod_rewrite` or Nginx equivalent) is required for clean URLs. The app can run at the document root or in a subfolder as long as URLs include the matching prefix. Check that `.htaccess` is present and that the host did not strip it.

### Login redirects back with an expiry message
Check HTTPS/proxy configuration (`OXYFIT_TRUSTED_PROXIES`, `X-Forwarded-Proto`) and server clock. Normal logout should not show "Your session expired due to inactivity"; that message is only for genuine inactivity expiry. Tenant-host logins for another organisation's account are intentionally rejected with a domain-authorization message.

### Setup wizard shows "Invalid username or password" after install
The installer verifies both accounts before finishing. Re-run `/setup?force=1` as a platform administrator and enter the desired passwords; the completion screen shows verified status. A reserved account left disabled/retired is reactivated by the installer.

### Demo data cron does not restore
Automatic restoration requires an active demo batch, **Save Demo Settings → automatic restoration enabled**, and a working cron hitting `api/cron.php` or `/api/cron/demo-restore` with the secret header (or manual **Run Restoration Now**). Check the recent-runs table and audit log for lock/skip/failure reasons. A not-yet-due run is skipped by design.

### Website or docs old `.php`/`.html` links
The bundled rules redirect GET/HEAD requests to clean URLs, return docs/website 404 pages for unknown routes, and block markdown/manifest/internal source files. If your proxy does not pass `THE_REQUEST` or rewrites rules, apply equivalent redirect/server rules.

## Known limitations

- The bundled `.htaccess` routing, canonical redirects and security headers target Apache/LiteSpeed. Nginx and other servers require equivalent configuration (examples above); host-specific rewrite behaviour must be verified on the target host.
- Multi-domain routing depends on DNS and TLS being provisioned for each hostname. Wildcard certificates/records are recommended for arbitrary tenant subdomains; custom domains require per-domain configuration and certificates.
- Tenant selection is hostname-based and requires configured mappings; arbitrary hostnames are rejected by design. Platform administrators can cross tenant boundaries; tenant admins cannot.
- Automatic demo restoration relies on an external cron trigger; OxyFit does not run a background daemon. Manual runs are available from the UI/API/CLI.
- Mail, WhatsApp, payment gateway and OIDC integrations are optional and require their own credentials/network access; unavailable providers do not block core operations.
- Demo data is clearly marked and intended for demonstrations/training. Verify what is enabled before sharing a public demo environment.
