# OxyFit — First-Time Installation Guide

Works on **cPanel**, **Hostinger**, **Apache**, **LiteSpeed / OpenLiteSpeed**, and conventional **PHP + MySQL/MariaDB** hosting.

## Requirements
- PHP **7.4+** (PHP **8.1+** recommended)
- Extensions: `pdo`, `pdo_mysql` and/or `pdo_sqlite`, `json`, `mbstring`, `openssl`, `curl` (GD recommended for images)
- MySQL 5.7+ / MariaDB 10.2+ (production) **or** SQLite (small / single-site)
- `mod_rewrite` (Apache) or equivalent rewrite support (LiteSpeed)
- DNS/TLS for `oxyfit.org`, `www.oxyfit.org`, `docs.oxyfit.org`, `oxyfit.app` and tenant subdomains (`*.oxyfit.app`); the core app resolves tenants strictly from validated hostnames. See `HOSTING.md` for the DNS/SSL/cPanel/LiteSpeed checklist.

No Docker, Redis, Node.js, or Supervisor is required for core operation.  
(Optional Node bridge is only for WhatsApp Web QR — Meta Cloud API needs none.)

## Install steps

1. **Upload** the deployment packages: `oxyfit-core-<version>.zip` to the SaaS host (`oxyfit.app` and tenant subdomains), `oxyfit-public-<version>.zip` to the public website host (`www.oxyfit.org`), and `oxyfit-docs-<version>.zip` to the documentation host (`docs.oxyfit.org`). Do not upload the public website into the core SaaS document root in production.
2. Ensure these directories are writable by PHP: `config/`, `uploads/`, `backups/`.
3. Create a MySQL database and user in cPanel (recommended for production).
4. Open `https://your-domain.com/setup` (or `/setup.php`).
5. Complete the wizard:
   - Requirements check  
   - Database connection (MySQL or SQLite)  
   - ROOT + Admin accounts  
   - **Organisation name** and **Business category** (Gym, Yoga, Martial Arts, Cricket, etc.)  
   - Optional branding (logo / icon / login background)
6. Save the credentials shown on the final step, then open the portal and sign in.

On every request after install, schema migrations run **incrementally and non-destructively** (`CREATE TABLE IF NOT EXISTS` + safe column adds). Existing customer data is preserved.

## Configuration templates
- `config/database.php.example` → copy to `config/database.php` (or let the wizard create it)
- `.env.example` → optional environment overrides (`DB_*`, `OXYFIT_ENV`, `OXYFIT_APP_KEY`, `OXYFIT_CRON_SECRET`, `OXYFIT_SITE_URL`, `OXYFIT_ALLOWED_HOSTS`, `OXYFIT_ALLOWED_ORIGINS`, `OXYFIT_TRUSTED_PROXIES`, public-site URLs/email)

Never commit real `config/database.php`, `config/app_key.php`, `config/.bootstrap_credentials.json`, or `config/installed.lock`. Domain separation defaults are centralised in `public/_domains.php` (packaged as `_domains.php` with the public/docs archives and `config/_domains.php` with the core archive).

## Security notes
- Set `OXYFIT_ENV=production` on live hosts and serve over HTTPS.
- The setup wizard's privileged actions require a valid setup session CSRF token; post-install privileged setup actions require an installed ROOT session.
- Migrations are additive/non-destructive. This release adds nullable `users.oauthIssuer` and `users.oauthSubject` columns for OIDC account binding and a new `public_bug_reports` table for the public Bug Tracker; existing member, staff, payment, CRM, admission, attendance, exam, audit, tenant, branch and historical data is untouched. Take a database backup before upgrading; rollback instructions are in `DEPLOYMENT.md` §9.
- First boot after upgrade applies migrations automatically; keep `config/`, `uploads/`, and `backups/` writable by PHP, and block direct web access to `config/`, `includes/`, `tests/`, and database files (root `.htaccess` does this for Apache/LiteSpeed).

## Verify the installation
Run the isolated test suites (temporary SQLite DB, no workspace data touched):
```bash
php tests/run_tests.php
php tests/test_fitness_platform.php
php tests/test_security_policy.php
php tests/test_hardening_regressions.php
```

## Cron (recommended)
Every 5 minutes, run either:
- CLI: `php /path/to/api/cron.php`
- Or URL cron with the secret printed by the setup wizard

## Upgrade
1. Take a backup (Admin → Database Health, or `mysqldump` / copy the SQLite file).
2. Upload the new files **over** the existing install (do not delete `config/`, `uploads/`, or the database).
3. Reload the site — migrations apply automatically.
4. Sign in and verify dashboards, payments, and branding.

## Troubleshooting
| Symptom | Fix |
| :--- | :--- |
| Redirect loop to HTTPS on localhost | Local hosts are excluded in `.htaccess`; clear browser HSTS if needed |
| Blank page after upload | Check PHP version and `error_log`; ensure `display_errors` stays Off in production |
| Setup says not writable | `chmod 755` on `config`, `uploads`, `backups` (or ownership to the web user) |
| 403 on `/api/...` | Confirm `mod_rewrite` / LiteSpeed rewrite is enabled |
| WhatsApp QR unavailable | Use Meta Cloud API, or install the optional `whatsapp-bridge` |

See also: `DEPLOYMENT.md`, `HOSTING.md`.
