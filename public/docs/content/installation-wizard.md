# Installation wizard

OxyFit ships with a guided 10-step installation wizard that runs the first time you open the application before it is installed.

## Before you start

- PHP 7.4 or newer (PHP 8 recommended) with PDO SQLite or MySQL support.
- A writable application directory for configuration and uploads.
- Database credentials if you are using MySQL. SQLite needs no server and is the default for local use.
- Optional SMTP and branding details; you can also change these later in the app.

> [!NOTE]
> The wizard never ships a universal default password and cannot be bypassed. Account credentials you create are verified by the installer before it writes the installed lock.

## The 10 steps

1. **Welcome** — overview and prerequisites.
2. **Environment Check** — PHP version, extensions, directory permissions and write access.
3. **Database Configuration** — choose SQLite or MySQL, enter connection details and run **Test Connection**.
4. **Application Configuration** — application title, base URL, timezone and optional branding.
5. **Organisation / Tenant Setup** — organisation name, code and business category.
6. **ROOT / Administrator Account** — create the platform owner and default organisation administrator with your own passwords (no universal passwords).
7. **Module Selection** — choose which optional modules start enabled (for example admissions and belt exams).
8. **Demo Data** *(optional)* — import a clearly marked demo dataset with five records per category. You can skip this and add or remove it later.
9. **Review & Apply** — confirm settings and start installation.
10. **Installation Complete** — download your one-time credential summary and open the portal.

## Progress, recovery and safety

- Progress and non-secret draft values are stored in the browser session so a refresh does not lose form entries. Passwords are never saved in browser storage.
- **Next** validates the current step before moving forward; required fields are checked again on the server.
- The **Install** button locks while a request is running to prevent duplicate submissions.
- Database changes run in migrations and are safe to retry. If a step fails, the error is shown and your inputs remain on screen.
- The installer writes a lock file only after the administrator account is verified and the database is ready. Once installed, the wizard is closed and can only be reopened by an authenticated administrator for maintenance actions.

## After installation

- Sign in with the administrator account you created. The first sign-in requires a password change if the account was provisioned by setup.
- If you enabled demo data, review it under **System → Demo Data Management** and remove or schedule it as needed.
- Review **Environment** settings in your web server and `config/` permissions so the app cannot be reinstalled.

> [!WARNING]
> Keep the downloaded credential summary private. OxyFit does not store or display the original password again and has no universal recovery password.
