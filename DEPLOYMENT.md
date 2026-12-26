# OxyFit — Production Deployment & Operations Guide

## 1. System Requirements
- **PHP**: 8.1+ (tested on PHP 8.6.0)
- **Required PHP Extensions**: `pdo`, `pdo_mysql` (for MySQL/MariaDB) and/or `pdo_sqlite`, `curl`, `mbstring`, `openssl`, `gd`, `json`
- **Database**: MySQL 8.0+ / MariaDB 10.6+ (recommended for production) or SQLite 3 (local/single-node deployments)
- **Web Server**: Apache 2.4+ (`mod_rewrite` enabled for `.htaccess`) or Nginx

## 2. Database Configuration & Migrations
Database connection settings are managed in `config/database.php` and support environment variable overrides:

| Variable | Default | Description |
| :--- | :--- | :--- |
| `DB_DRIVER` | `auto` | `mysql` (strict MySQL), `sqlite` (SQLite file), or `auto` (tries MySQL, falls back to SQLite) |
| `DB_HOST` | `127.0.0.1` | MySQL hostname |
| `DB_PORT` | `3306` | MySQL port |
| `DB_NAME` | `oxyfit_manager` | MySQL database name |
| `DB_USER` | `root` | MySQL username |
| `DB_PASS` | *(empty)* | MySQL password |
| `SQLITE_FILE` | `<root>/oxyfit_manager.sqlite` | SQLite database file path when `DB_DRIVER` is `sqlite` or falls back in `auto` mode |

Additional optional environment variables are documented in `.env.example` (`OXYFIT_ENV`,
`OXYFIT_DEBUG`, `OXYFIT_APP_KEY`, `OXYFIT_CRON_SECRET`, `OXYFIT_SITE_URL`, `APP_URL`,
`OXYFIT_ALLOWED_HOSTS`, `OXYFIT_ALLOWED_ORIGINS`, `OXYFIT_TRUSTED_PROXIES`,
`OXYFIT_PRODUCT_SITE_ORIGINS`, `OXYFIT_PUBLIC_SITE_URL`, `OXYFIT_DOCS_URL`, `OXYFIT_SAAS_URL`,
`OXYFIT_LOGIN_URL`, `OXYFIT_API_URL`, `OXYFIT_DEMO_URL`, `OXYFIT_MOBILE_CONFIG_URL`,
`OXYFIT_APEX_REDIRECT_TO_PUBLIC`, `OXYFIT_PUBLIC_EMAIL`, `OXYFIT_PUBLIC_PHONE`,
`OXYFIT_DOCS_BASE_PATH`, `OXYFIT_DOCS_CANONICAL_BASE`, `OXYFIT_ROOT_PASSWORD`,
`OXYFIT_ADMIN_PASSWORD`, `WA_BRIDGE_URL`, `WA_BRIDGE_TOKEN`). All canonical defaults are
single-sourced in `public/_domains.php` (public `https://www.oxyfit.org`, docs
`https://docs.oxyfit.org`, SaaS `https://oxyfit.app`, tenant pattern
`https://{tenant}.oxyfit.app`, demo `https://demo.oxyfit.app`, API `https://oxyfit.app/api`).

### Initial Setup & Schema Migration
1. For MySQL production environments, set `DB_DRIVER=mysql` and credentials in your environment or `config/database.php`.
2. Run `/setup` (`/setup.php`) in the browser (or allow `includes/migrations.php` to execute automatically on first bootstrap).
3. Migrations are **non-destructive**:
   - Tables and indexes from `schema.sql` / `includes/migrations.php` are created idempotently (`CREATE TABLE IF NOT EXISTS` and safe column checks).
   - This release adds nullable OIDC account-binding columns to `users`: `oauthIssuer VARCHAR(255) NULL` and `oauthSubject VARCHAR(255) NULL`, plus the new private `public_bug_reports` table for public website bug submissions (separate from internal tenant `bug_reports`). Existing rows remain valid and are not rewritten or dropped. No public pricing tables/data are created; tenant subscription, billing and payment tables are untouched.
   - If `db.json` exists and the database has not been seeded yet, legacy records are imported into SQL without deleting `db.json`.
   - Default `email_templates`, `application_forms`, `institutions`, and `branches` are created only if missing.
   - Nested write transactions use savepoints so partial failures roll back cleanly without breaking the outer transaction.

## 3. Web Server & Security Checklist
- Ensure `config/`, `schema.sql`, `seed.php`, `db.json`, and any `.sqlite` files are blocked from direct HTTP access (Apache `.htaccess` already includes deny rules for `config/`, `schema.sql`, and `seed.php`; for Nginx, add explicit `deny all;` location blocks for `/config`, `/tests`, `/includes`, `/scripts`, and `*.sql|*.sqlite|*.json`).
- Serve the application over **HTTPS** in production so session cookies and Bearer auth tokens are encrypted in transit.
- Set strong file permissions (`0750` directories, `0640` files, writable only by the PHP process where SQLite or uploads are stored).
- Set `DB_DRIVER=mysql` explicitly in production so transient database outages fail closed via the built-in error handler rather than silently falling back to a local SQLite file.

## 4. Background Queue & Cron Setup
Asynchronous email retries, WhatsApp dispatches, and scheduled housekeeping are handled by `api/cron.php`.

Two supported ways to run the worker (the setup wizard prints both commands ready to copy):

**Option A — PHP CLI (cPanel "Add Cron Job", Plesk, system crontab).** Put the schedule in the schedule
fields and the command in the Command field — never paste the `*/5 * * * *` prefix into the command box:
- Schedule: `*/5 * * * *`
- Command: `/usr/bin/php /home/USER/public_html/api/cron.php` (use the PHP path your host provides, e.g.
  `php`, `/usr/local/bin/php`, or `/opt/cpanel/ea-php82/root/usr/bin/php`; the setup wizard writes the path
  from the PHP binary that ran the installer).

**Option B — URL cron (shared hosting without CLI).** Point the cron job at:
`https://yourdomain.com/api/cron.php?secret=<cron_secret>` (the wizard generates and shows this URL), or
send the header `X-Cron-Secret: <cron_secret>` to `https://yourdomain.com/api/cron.php`. The secret is stored
in the `config` table (`cron_secret`) and can be overridden with the `OXYFIT_CRON_SECRET` environment variable.

Manual verification via CLI:
```bash
php api/cron.php
```

## 5. Communications Configuration
### SMTP Profiles
- Configure one or more SMTP profiles under **System & Admin → Settings → SMTP Profiles** (supports SSL, STARTTLS, plain SMTP, and AUTH LOGIN).
- Use the **Test SMTP Connection** action before enabling notifications in production.

### WhatsApp Integration
Only two integration options are supported:
- Configure under **Admin → Settings → WhatsApp**:
  - **Official Meta WhatsApp Cloud API (`meta_cloud_api`)** — recommended for production. Set Phone Number ID, Business Account ID, permanent/system user Bearer Token, and verify connection status.
  - **Direct WhatsApp Web QR Connection (`whatsapp_web_qr`)** — authorised Admin/Manager scans a QR code to link their WhatsApp account. Optional on shared hosting; the bundled Node bridge in `whatsapp-bridge/` is only needed for this option:
    - Same server: `cd whatsapp-bridge && npm install && npm start` (listens on `http://127.0.0.1:3001`; auto-detected).
    - Remote: set `WA_BRIDGE_URL` / save the HTTPS bridge URL and token in Admin Settings.
    - Subject to WhatsApp terms and linked-device limits. Prefer Meta Cloud API for commercial volume.
- Third-party BSP providers are **not** supported. Legacy `approved_bsp` configs are remapped to Meta Cloud API.
- All dispatches and failures are logged in `whatsapp_logs`.
- Cron (`api/cron.php`) handles outbound queues without requiring Redis, Supervisor, or Docker.

## 6. Backups & Verification
- **Database Backups**: Super Administrators can export database backups from **System & Admin → Settings / Database Health** (ROOT only; secret/password/token columns and secret `config` keys are redacted as `[REDACTED]`). All backup/restore/retention actions require ROOT, tenant admin or `audit_logs:manage`.
- **Full DR snapshot**: For complete disaster recovery use `mysqldump --single-transaction` (MySQL/MariaDB) or a consistent copy of the SQLite file (stop writes or use `.backup`). The built-in export covers core operational tables and intentionally omits some newer tables (`custom_roles`, `payment_orders`, `partial_payment_requests`, enquiry/CRM and queue/rate-limit tables).
- **Automated Test Suites**: Run the HTTP integration and regression suites (each uses an isolated temporary SQLite database and leaves workspace data untouched):
```bash
php tests/run_tests.php
php tests/test_fitness_platform.php
php tests/test_security_policy.php
php tests/test_hardening_regressions.php
```
Static checks used during release verification:
```bash
find . -name '*.php' -not -path './.git/*' -print0 | xargs -0 -n1 php -l
node --check app.js && node --check public/assets/site.js
```

## 7. Security Hardening Summary (this release)
- **RBAC ceiling**: non-ROOT callers cannot edit their own permissions, cannot modify `admin`/`global_manager` targets, and cannot grant permissions they do not themselves hold. Role matrix saves are clamped; only ROOT/admin manages global managers, only management creates branch managers, and the `admin` role is reserved. Custom roles support create/copy/clear/archive.
- **Tenant & branch isolation**: API routes enforce institution/branch ownership; `/api/db` returns redacted/role-projected payloads (no staff email/phone/salary/permissions without `users:view`, no bank/UPI/tax/payment secrets or hidden branches for unprivileged roles, masked secrets, stripped `local_dev_*` keys).
- **Installer**: `/setup` privileged actions require an installed ROOT/SUPER_ADMIN session; `fix_perms` is POST-only with setup-session CSRF; DB password whitespace is preserved; bootstrap credential write failures fail loudly; dynamic installer output is escaped.
- **OIDC / Google sign-in**: fail-closed ID token validation (RS256 only, HTTPS JWKS only, issuer/audience/expiry/nonce/`email_verified` required). Accounts bind by `(oauthIssuer, oauthSubject)`; verified-email linking applies only to non-ROOT accounts; ROOT can never be linked or signed in via OIDC; new OIDC users are provisioned as pending members.
- **Member & payments**: member routes are member-role only; payer identity comes solely from explicit `users.linkedStudentId` within the same institution (unlinked accounts get 403 on payment initiation). Gateway completion verifies provider order ID, authoritative amount/currency and idempotency; redirect signatures or API failures never mark an order paid. Partial-payment approvals expire.
- **Communications & uploads**: HTML email bodies are sanitized and previewed in a sandboxed iframe; WhatsApp secrets are masked; uploaded documents are normalized/validated (extension/MIME/size) with safe client-side previews.
- **Request security**: CSRF double-submit cookie + header requires exact scheme/host/effective-port origin matching; CORS allowlist honors `OXYFIT_ALLOWED_ORIGINS`; captcha is rate-limited and pruned; login/password-reset ambiguities return generic responses; CSP and security headers are set on app and public site.
- **Transactional & privacy guards**: attendance/notification/ID-card endpoints restrict recipients by tenant/role; admission and belt-exam approvals validate institution levels/ranks; workflow updates preserve tenant ownership; backup exports redact secrets.
- **Frontend UX/accessibility**: shared modal/lightbox stack (focus trap, focus restore, Escape/backdrop close, topmost-only), standard row action menus, permission/module-based visibility, safe HTML/JS escaping, responsive mobile navigation using the same `admin-profile-dropdown`/modal components.

## 8. Known Limitations
- The built-in ROOT database export does not include every newer table (see §6); schedule full `mysqldump`/SQLite snapshots for DR.
- Custom-role archive requires affected users to be reassigned first; role changes take effect on the next session refresh/bootstrap.
- OIDC requires an HTTPS callback URL reachable by the browser and provider; local HTTP testing must use a provider configured for localhost.
- SQLite is suitable for single-node/small deployments; use MySQL/MariaDB for concurrent multi-branch production traffic.
- Product website (`/public`), documentation (`public/docs`) and SaaS redirects/emails use the central configuration in `public/_domains.php`. Deploy `oxyfit-public-<version>.zip` to `www.oxyfit.org`, `oxyfit-docs-<version>.zip` to `docs.oxyfit.org`, and `oxyfit-core-<version>.zip` to `oxyfit.app`/tenant hosts. Legacy `www.oxyfit.app`/`docs.oxyfit.app`/HTTP/apex redirects are enforced by the bundled `.htaccess` and host policy; if you override domains through `OXYFIT_PUBLIC_SITE_URL`, `OXYFIT_DOCS_URL`, `OXYFIT_SAAS_URL`, `OXYFIT_LOGIN_URL`, `OXYFIT_API_URL`, `OXYFIT_DEMO_URL`, `OXYFIT_MOBILE_CONFIG_URL`, `OXYFIT_PUBLIC_EMAIL` or `OXYFIT_PUBLIC_PHONE`, update DNS/TLS and server redirects to match. Mobile apps must use the central API/mobile-config URL and resolve tenants by host, never a hardcoded tenant or the public website.
- Public `.htaccess` rewrite rules are validated against the local PHP router and reviewed for Apache/LiteSpeed; live production rewrite behavior should be confirmed on the target host after upload (hidden `.htaccess` files must be included).

## 9. Upgrade, Rollback & Recovery
### Upgrade
1. Take a full database backup (`mysqldump` / SQLite snapshot) and archive the current application files.
2. Deploy the new files over the existing install without deleting `config/`, `uploads/`, `backups/`, or the database.
3. Load the app once so additive migrations run, then verify login, dashboards, payments and a test backup export.
4. Ensure `OXYFIT_ENV=production` and HTTPS are active; keep `config/`, `uploads/`, `backups/` writable only as needed.

### Rollback
1. Put the site in maintenance mode or stop cron workers.
2. Restore the previous application release files (keep the current `config/` and `uploads/` unless restoring a full snapshot). Keep the pre-domain-migration backup archive/database snapshot and public/docs release archives available.
3. The schema changes in this release are additive (nullable OIDC columns and the new `public_bug_reports` table), with no destructive rewrite of member, staff, payment, CRM, admission, attendance, exam, audit, tenant, branch or historical data. The previous release can read the same database; if a full snapshot is preferred, restore the pre-upgrade database dump/SQLite copy. Root-managed legacy branding defaults are normalised at render time and do not require changing stored tenant values, so rollback is safe without a data migration reversal.
4. Clear any PHP OPcache/session cache on the host, reload the app, and re-run the test suites against a temporary database to confirm integrity.

### Data recovery
- MySQL/MariaDB: restore with `mysql -u USER -p DB_NAME < backup.sql`.
- SQLite: stop writes, replace the database file with the snapshot, remove stale `-wal`/`-shm` files, and verify `PRAGMA integrity_check;`.
- After restoring, confirm `config/installed.lock` and `config/database.php` point at the restored database and remove any temporary credentials file (`config/.bootstrap_credentials.json`) once strong passwords are set.
