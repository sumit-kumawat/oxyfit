# OxyFit

Multi-branch management for gyms, fitness studios and sports or martial-arts academies. OxyFit covers members, admissions, attendance, fees and payment verification, CRM, belt exams, staff, ID cards, member and staff portals, public website pages and a documentation portal — with multi-tenant branding and safe module controls. It is plain PHP with SQLite or MySQL/MariaDB.

## Try it on your computer

Requires PHP 7.4 or newer (PHP 8 recommended).

```bash
./start.sh          # macOS / Linux  (Windows: double-click start.bat)
```

Open the address it prints (normally `http://127.0.0.1:8000`). The first visit opens the guided 10-step installation wizard. The public website is at `/public/` (canonical production host `https://www.oxyfit.org/`) and the documentation preview is at `/docs` (canonical `https://docs.oxyfit.org/`).

## What's new in OxyFit 2.0

- **10-step installation wizard** — Welcome, Environment Check, Database (with live connection test), Application, Organisation/Tenant, Administrator account, Module Selection, optional Demo Data Import, Review & Apply and Installation Complete. Draft progress is kept in the browser session without passwords, submissions are locked against duplicates, and the installer locks itself after a verified install. Demo data is optional and never forced on production installs.
- **Demo Data Management** — a platform-administrator-only **System → Demo Data Management** page to import, restore, delete and enable/disable hourly restoration of a clearly marked demo dataset (five records per applicable category with valid relationships). Every demo row carries an explicit demo marker and batch ID; transactional, dependency-safe cleanup never touches genuine records, configuration or production data.
- **Central OxyFit branding** — default product branding across login, dashboard, sidebar/header/footer, page titles, metadata, favicon, logo, setup wizard, public website, docs, emails, notifications, documents, messages and error screens. Tenant custom branding overrides only when configured and valid; missing assets fall back to the central defaults, and white-label overrides remain supported.
- **Strict public / docs / SaaS domain separation** — `www.oxyfit.org` is the public website (marketing, legal, FAQ, contact, demo booking, public Bug Tracker), `docs.oxyfit.org` is documentation only, and `oxyfit.app` with tenant subdomains such as `demo.oxyfit.app` and `cust1.oxyfit.app` is the dashboard/API/mobile platform. Legacy `www.oxyfit.app` and `docs.oxyfit.app` hosts redirect to their canonical domains, unknown/malformed hosts are rejected, tenant sessions are bound to their organisation, and request parameters are never trusted for tenant selection. All domains come from the single-source central configuration in `public/_domains.php`.
- **Public website rebuilt without public pricing** — clear product, features, solutions, company, support, FAQ, legal, cookie and demo pages with responsive mega menus, canonical/OG metadata, working contact/demo forms with server-side validation and spam protection, and a private public-bug-report intake. Public pricing tables/cards were removed; tenant subscription, billing and payment features remain intact.
- **Module access gating** — New Admissions and Exam Forms are gated through central module configuration across sidebar, dashboard, buttons, shortcuts, direct URLs and backend APIs. Module availability and user permission are checked separately; disabling a module preserves existing data and re-enabling restores access.
- **Shared layout, cards and Save actions** — global responsive card/layout stabilisation for every role, module, hidden/dynamic card, content length and viewport; standardised multi-section spacing/headings and a shared Save/Update/Submit/Apply action component with validation, duplicate-submit prevention, loading/success/error states, input preservation and permission checks.
- **Accurate logout messages** — a normal sign-out no longer shows "Your session expired due to inactivity"; user logout, inactivity expiry, invalid sessions, authentication failure and forced sign-out are distinguished end-to-end while genuine expiry messages remain.
- **Documentation portal** — 26 documentation sections grouped into categories with search, navigation, breadcrumbs, previous/next links, table of contents, callouts, responsive layout and clean URLs. Canonical documentation lives at `https://docs.oxyfit.org/`; local development previews it at `/docs`.

## Host it

See [INSTALL.md](INSTALL.md) and [HOSTING.md](HOSTING.md) for cPanel, Hostinger, Apache, LiteSpeed and Nginx requirements, release archives, domains/TLS, cron and troubleshooting.

## User guides

The self-contained documentation portal lives in [public/docs/](public/docs/index.php) and has the single canonical domain `https://docs.oxyfit.org/` (previewed at `/docs` locally; legacy docs hosts and `/docs` links on other hosts redirect there). Role-based guides are also available in [docs/](docs/README.md):
[Admin](docs/admin.md) · [Global Manager](docs/global-manager.md) · [Branch Manager](docs/branch-manager.md) · [Receptionist](docs/receptionist.md) · [Instructor](docs/instructor.md) · [Viewer](docs/viewer.md) · [Member](docs/member.md) · [Payments](docs/payments.md) · [Troubleshooting](docs/troubleshooting.md)

## Tests

```bash
php tests/run_tests.php && php tests/test_fitness_platform.php && php tests/test_security_policy.php && php tests/test_hardening_regressions.php
```

Release archives for the core app, public website and docs are built with `./scripts/package-release.sh`.

## Contact

OxyFit product contact: `oxyfit@oxyfit.org` · `+91 80070 60308` (overridable per deployment with `OXYFIT_PUBLIC_EMAIL` and `OXYFIT_PUBLIC_PHONE`).
