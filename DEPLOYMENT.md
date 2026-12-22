# OxyFit Manager — Production Deployment & Operations Guide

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

### Initial Setup & Schema Migration
1. For MySQL production environments, set `DB_DRIVER=mysql` and credentials in your environment or `config/database.php`.
2. Run `/setup.php` in the browser (or allow `includes/migrations.php` to execute automatically on first bootstrap).
3. Migrations are **non-destructive**:
   - Tables and indexes from `schema.sql` / `includes/migrations.php` are created idempotently (`CREATE TABLE IF NOT EXISTS` and safe column checks).
   - If `db.json` exists and the database has not been seeded yet, legacy records are imported into SQL without deleting `db.json`.
   - Default `email_templates`, `application_forms`, `institutions`, and `branches` are created only if missing.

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
- Configure under **Admin → Settings → WhatsApp**:
  - **Official Meta Cloud API (`meta_cloud_api`)**: Set Phone Number ID, Business Account ID, permanent/system user Bearer Token, and verify connection status.
  - **Approved BSP REST Gateway (`approved_bsp`)**: Set your BSP endpoint URL (public HTTPS), API Key/Bearer token, and sender number.
  - **Experimental WhatsApp Web QR Bridge (`whatsapp_web_experimental`)**: Link a phone by scanning a QR code (Settings → Linked Devices). Available to Root and tenant admins. Works with the bundled Node bridge on the PHP server, or on a remote/container host:
    - Same server: `cd whatsapp-bridge && npm install && npm start` (listens on `http://127.0.0.1:3001`; auto-detected).
    - Remote/Docker: start the bridge with `WA_BRIDGE_HOST=0.0.0.0`, `WA_BRIDGE_PORT`, `WA_BRIDGE_TOKEN`, expose it over HTTPS, then set `WA_BRIDGE_URL` on the PHP host or save the HTTPS URL in **Gateway / QR Bridge URL** and the token in **Bridge API Token**. `WA_BRIDGE_HOST`/`WA_BRIDGE_PORT`/`WA_BRIDGE_SCHEME` are also honoured on the PHP host when no URL is saved. Private/local non-loopback IPs are rejected as bridge URLs.
    - See `whatsapp-bridge/README.md` (architecture reference: [OpenWA](https://github.com/rmyndharis/OpenWA)). Unofficial automation — non-zero ban risk, use a dedicated number.
- All dispatches and failures are logged in `whatsapp_logs`.

## 6. Backups & Verification
- **Database Backups**: Super Administrators can export full database backups from **System & Admin → Settings / Database Health**, or automate `mysqldump` daily via cron.
- **Automated Test Suite**: Run the HTTP integration test suite (uses an isolated temporary SQLite database in `/tmp` and leaves workspace data untouched):
```bash
php tests/run_tests.php
```
