# OxyFit — cPanel / Hostinger Hosting

## What you're installing
This folder is the complete, production-ready OxyFit app. A host-ready zip ships **without** a database and
without an install lock, so the **Installation Wizard runs exactly once** on first access.

## How the "wizard only the first time" works
- On first hit of `/`, `index.php` detects that `config/installed.lock` and `config/database.php`
  don't exist yet and redirects you to `setup.php` (the wizard).
- The wizard creates those two files **on the server** and provisions the database + ROOT/ADMIN accounts.
- From then on, `index.php` and `setup.php` see the files and go straight to the portal.
  `setup.php` even bounces back to `index.php` if you try to open it again.
- This state lives in the server filesystem, so **any new browser, user, or device never sees the
  wizard again.** It's a one-time setup per installation, not per visitor.

To re-run the wizard intentionally: delete `config/installed.lock` and `config/database.php`
(or open `setup.php?force=1`).

## cPanel / Hostinger steps
1. Upload `oxyfit.app.zip` to your cPanel / Hostinger File Manager.
2. Unzip it. You'll get a folder: `public_html/oxyfit.app/`
3. Move the **contents** of that folder up into the domain root so the app runs at the domain
   root, not under `/oxyfit.app/`:
   - `public_html/oxyfit.app/*`  →  `public_html/`
   (or, if your host allows a separate document root / sub-domain, point it at `oxyfit.app/`.)
4. Open your domain in the browser. The wizard appears.
5. Pick the database:
   - **MySQL** (recommended on shared hosting): create a DB + DB user in cPanel first, then enter
     the host, database name, user and password.
   - **SQLite**: no extra setup — it writes a local `.sqlite` file. Easiest for testing.
6. Set your ROOT and ADMIN credentials, finish. You're logged in on the portal.

## Requirements
- PHP 7.4+ (8.x works) with the `pdo_sqlite` and/or `pdo_mysql` extensions.
- The `config/`, `uploads/` and `backups/` directories must be **writable** by the web server.
  If the wizard flags a permission problem, use its built-in "fix permissions" action or `chmod 755`
  the folder and `chmod 755` (dirs) so the web user can write into `config/`.
- Apache + `mod_rewrite` for clean URLs (the included `.htaccess` handles routing + security).
  On cPanel/Hostinger this is enabled by default.

## Post-install notes
- Cron (optional, for scheduled jobs): point a cron job every 5 min at
  `https://yourdomain.com/api/cron/update`.
- WhatsApp integration (optional): see `whatsapp-bridge/README.md`.
- Keep `.htaccess` intact — it blocks direct web access to `config/`, `includes/`, `.sqlite`, `db.json`,
  `backups/` and other sensitive files.
