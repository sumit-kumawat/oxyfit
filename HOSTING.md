# OxyFit — cPanel / Hostinger Hosting

## What you're installing
This folder is the complete, production-ready OxyFit app. Create a release archive from the project folder
(excluding local config secrets, `config/installed.lock`, runtime uploads/backups, `*.sqlite*` and test/temp
files) so the deployment ships **without** a database and without an install lock, and the **Installation
Wizard runs exactly once** on first access.

## Release archives (same version for every package)

Run `./scripts/package-release.sh` from the project folder to build three deployment archives named with the
version in `version.txt`:

- `oxyfit-core-<version>.zip` — project core app for the application host (no `public/`, no local database,
  secrets, install lock, test files or runtime uploads/backups content).
- `oxyfit-public-<version>.zip` — contents of `public/` for the product website host (includes `public/docs/`
  so `https://oxyfit.conzex.com/docs` works; extract at that site's document root).
- `oxyfit-docs-<version>.zip` — contents of `public/docs/` for standalone documentation hosting such as
  `https://docs.conzex.com/oxyfit` (extract into that folder).

All three archives share the exact `version.txt` number. Keep `.htaccess` hidden files when uploading.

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
1. Upload your OxyFit release archive (or the application files) to your cPanel / Hostinger File Manager.
2. Extract it into `public_html/` (or a subfolder if installing in a subdirectory). Keep the app at a
   single document root; do not leave a nested `oxyfit.app/` wrapper folder in the URL path.
   (Alternatively, if your host allows a separate document root / sub-domain, point it at the extracted folder.)
3. Open your domain in the browser. The wizard appears.
5. Pick the database:
   - **MySQL** (recommended on shared hosting): create a DB + DB user in cPanel first, then enter
     the host, database name, user and password.
   - **SQLite**: no extra setup — it writes a local `.sqlite` file. Easiest for testing.
6. Set your ROOT and ADMIN credentials, finish. You're logged in on the portal.

## Requirements
- PHP 8.1+ recommended (7.4+ compatible) with the `pdo_sqlite` and/or `pdo_mysql` extensions,
  plus `curl`, `mbstring`, `openssl`, `json` (GD recommended for images).
- The `config/`, `uploads/` and `backups/` directories must be **writable** by the web server.
  If the wizard flags a permission problem, use its built-in "fix permissions" action (POST + CSRF
  protected) or `chmod 755` so the web user can write into `config/` and `uploads/`.
- Apache + `mod_rewrite` for clean URLs (the included `.htaccess` handles routing + security).
  On cPanel/Hostinger this is enabled by default.
- HTTPS in production. Set `OXYFIT_ENV=production`, `OXYFIT_SITE_URL`, and (if behind a CDN/proxy)
  `OXYFIT_TRUSTED_PROXIES` / `OXYFIT_ALLOWED_HOSTS` per `.env.example`. Do not set
  `OXYFIT_LOCAL_DEV_PASSWORD` in production.

## Post-install notes
- Cron (optional, for scheduled jobs): point a cron job every 5 min at
  `https://yourdomain.com/api/cron.php?secret=<cron_secret>` (generated at install and shown on the
  final setup step), or use the PHP CLI command `php /path/to/api/cron.php` in the cron Command field.
  Do **not** use `/api/cron/update` — that endpoint is the git self-updater, not the queue worker.
- WhatsApp integration (optional): Official Meta Cloud API (recommended) or Direct WhatsApp Web QR via the optional `whatsapp-bridge/` (see README). No third-party BSP providers. For remote/container QR bridge hosting set `WA_BRIDGE_HOST=0.0.0.0`, `WA_BRIDGE_PORT`, `WA_BRIDGE_TOKEN`, expose over HTTPS, and set `WA_BRIDGE_URL` on the PHP host.
- Keep `.htaccess` intact — it blocks direct web access to `config/`, `includes/`, `.sqlite`, `db.json`,
  `backups/` and other sensitive files, and sets CSP/security headers. `public/.htaccess` sets headers for
  the product website.
- First boot after an update runs additive, non-destructive migrations automatically (including the nullable
  `users.oauthIssuer` / `users.oauthSubject` OIDC binding columns). No table is dropped or recreated.
- Built-in database exports (ROOT only) redact password/token/secret columns and `config` secret keys. They
  cover the core operational tables; for complete disaster recovery use `mysqldump` or a filesystem snapshot
  of the SQLite file (see `DEPLOYMENT.md`).

## Re-running the installer on a live deployment

- Open `setup.php?force=1` (or delete `config/installed.lock` + `config/database.php` first).
  The wizard will re-verify the schema and **overwrite the `root` / `admin` passwords with the
  values you enter in the form** — so after finishing, logging in with those exact values works.
- For a **true fresh install** (e.g. after uploading new release files over an existing deployment),
  first delete the stale runtime files in the domain root, or the old database/lock is reused:
  - `db.json` (legacy import source)
  - `oxyfit_manager.sqlite`, `oxyfit_manager.sqlite-wal`, `oxyfit_manager.sqlite-shm` (SQLite runtime)
  - `config/installed.lock` and `config/database.php` (lock + old connection settings)
  - `config/.bootstrap_credentials.json` (old one-time generated passwords)
  Then run the wizard; in Step 1 choose "Fresh Install" when prompted.

## Troubleshooting (live host)

### "404 Not Found" on `/admission`, `/belt-exam`, `/verify` or links inside the portal
- The app **must run at the domain root** (step 3 above). If it sits in a folder like
  `public_html/demo/`, open `https://yourdomain.com/demo/` — clean URLs only resolve from
  the folder the `.htaccess` lives in. The `.htaccess` now works in sub-folders too (no
  `RewriteBase`), so either location is fine as long as you use the matching URL.
- If the host has `mod_rewrite` disabled (rare on cPanel/Hostinger — on by default),
  replace links with their `.php` form: `admission.php`, `belt_exam.php`, `setup.php`.
- The 404 is the host's "resource not found" page, not the app's: it means the rewrite
  never fired.

### "Invalid username or password" for root / admin after install
- Since the latest build, the wizard **verifies both logins before finishing**: it re-reads the
  `root` and `admin` rows and checks that the exact passwords from the form authenticate. If
  they didn't, the installer fails loudly instead of showing a finish screen.
- If logins still fail on an **existing** deployment (the wizard ran once long ago, or a new
  zip was extracted over the old one), re-run it with `setup.php?force=1` and enter the desired
  `root` / `admin` passwords — the finish screen shows "Verified" next to each account when
  the stored hash matches the form value.
- A reserved account left `disabled`/`retired` in the DB is also re-activated by the installer,
  so status can no longer silently block root/admin logins.
- The auto-generated admin password (when left blank in the form) is only available on that
  final step; after the wizard closes, the only server-side copy is
  `config/.bootstrap_credentials.json` (delete it after you set a known password).
- If logins fail with generic errors on old deployments, the cause is almost always the
  deployment path: login posts to `/api/login`, which requires the `.htaccess` rewrite (or a
  sub-folder URL that matches it). Once URLs resolve, logins work with the wizard's credentials.

## Updating the product website

The website lives in `public/` and needs its own `public/.htaccess` (a hidden file).

- **Inside the app** (`https://your-app/public/`): upload the matching `public/` folder alongside
  the core archive so `public/` and `public/.htaccess` are both present. Check that
  `https://your-app/api/public/version` reports the new version.
- **On its own domain** (for example `oxyfit.conzex.com`): upload `oxyfit-public-<version>.zip`
  and extract it in that domain's root folder, replacing the old files. Check that the hidden
  `.htaccess`, `data/`, `assets/` and `docs/` are present. Old `/public/...` links on that
  domain redirect to the same page at the root.
- Many file managers and FTP apps hide files that start with a dot. Turn on
  "show hidden files" and confirm `.htaccess` exists after uploading.
- Quick check: `/pricing` (or `/public/pricing`) loads the Pricing page, and an address such
  as `/does-not-exist` shows OxyFit's "Page not found" page, not the host's error page.

## Clean URLs, public pages and contact details

- Public website pages live in `public/` and resolve without extensions:
  `/public/` locally and `/` when `public/` is uploaded as the site document root.
  Canonical public addresses are `https://oxyfit.conzex.com/` plus `/about`, `/features`,
  `/solutions`, `/pricing`, `/contact`, `/support`, `/faq`, `/demo`, `/login`, `/privacy`,
  `/terms` and `/docs`.
- Keep `public/.htaccess` (hidden file) next to the public files. It redirects old
  `.php`/`.html` addresses to their clean form, serves clean pages, maps `/docs/*` to the
  docs front controller and returns OxyFit's own 404 page for unknown paths.
- The public **Login** button and `/login` always open the hosted app sign-in page
  (`https://oxyfit-demo.conzex.com/` by default). Override `OXYFIT_LOGIN_URL` if your
  app lives elsewhere.
- Central OxyFit contact details are `oxyfit@conzex.com` and `+91 80070 60308`.
  Override per deployment with `OXYFIT_PUBLIC_EMAIL` and `OXYFIT_PUBLIC_PHONE` in the
  server environment, or change them in ROOT Branding if a tenant needs different details.
  Legacy OxyFit demo values (`OxyFit Manager`, `info@oxyfit.app`, the old demo phone)
  fall back to the current OxyFit defaults automatically.
- The product website URL and docs URL are configurable with `OXYFIT_PUBLIC_SITE_URL`,
  `OXYFIT_DOCS_URL` and `OXYFIT_LOGIN_URL` (see `.env.example`).

## Documentation (`/docs` and `docs.conzex.com/oxyfit`)

The documentation site is self-contained in `public/docs/` and shares no app assets.

- **Inside the app / product domain**: keep `public/docs/` in place and upload
  `public/.htaccess`. `https://oxyfit.conzex.com/docs` and nested extension-free routes
  such as `/docs/getting-started` or `/docs/payments-verification` resolve through
  `public/docs/index.php`. The public website header/footer link to that canonical URL.
- **Standalone docs sub-site** (for example `https://docs.conzex.com/oxyfit`): upload the
  **contents** of `public/docs/` into that folder (including its `.htaccess`, `index.php`,
  `manifest.php`, `content/`, `assets/`, `images/`). The folder has its own `.htaccess`
  and routes nested clean URLs relative to the folder; no app config or database is
  required. If the base path cannot be detected automatically, set
  `OXYFIT_DOCS_BASE_PATH=/oxyfit`; set `OXYFIT_DOCS_CANONICAL_BASE=https://docs.conzex.com/oxyfit`
  for canonical links.
- Markdown sources (`content/*.md`), `manifest.php`, JSON data and dotfiles are blocked
  from direct HTTP access; unknown docs paths return the documentation 404 page.
- The docs header/footer/contact links use `OXYFIT_PUBLIC_SITE_URL`,
  `OXYFIT_PUBLIC_EMAIL`, `OXYFIT_PUBLIC_PHONE` and `OXYFIT_LOGIN_URL` defaults. When the
  docs folder sits inside the app and the app is installed, it also merges public branding
  (title/logo/contact) from the app database safely, falling back to the files if the DB
  is unavailable.

## Website banner and Instagram gallery (ROOT Branding)

- Sign in as ROOT and open **System & Admin → Branding & Application Configuration → Website**.
- **Main banner**: enable/disable, upload an image (stored under `uploads/branding/`) or
  paste an external image URL, set alt text, optional link, heading and short text. Images
  must be PNG/JPG/WebP/GIF/AVIF URLs; links must be safe http(s) addresses or paths.
- **Instagram gallery**: enable/disable, add an Instagram profile URL and optional post,
  reel or TV links (up to 24) with captions/alt text and optional images. No Instagram
  credentials are used and nothing is scraped. If no individual posts are added, the
  homepage links to the profile instead.
- Configuration is saved centrally through `/api/admin/config` (`mainBannerConfig`,
  `instagramGalleryConfig`) and rendered on the public website header/homepage with
  responsive, lazy-loaded images and fallbacks.
