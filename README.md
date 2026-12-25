# OxyFit

Multi-branch management for gyms, fitness studios and sports or martial-arts academies. It covers members, attendance, fees and payment verification, CRM, staff, ID cards and a member portal, with white-label branding. It is plain PHP, with SQLite or MySQL/MariaDB.

## Try it on your computer

Requires PHP 7.4 or newer (PHP 8 recommended).

```bash
./start.sh          # macOS / Linux  (Windows: double-click start.bat)
```

Open the address it prints (normally `http://127.0.0.1:8000`). The first visit starts the installation wizard. The public website is at `/public/`.

## Host it

See [INSTALL.md](INSTALL.md) and [HOSTING.md](HOSTING.md) for cPanel, Apache and LiteSpeed.

## User guides

The public documentation portal is in [public/docs/](public/docs/index.php) and is served at `/docs` locally (canonical `https://oxyfit.conzex.com/docs`). Role-based guides with screenshots are also available in [docs/](docs/README.md):
[Admin](docs/admin.md) · [Global Manager](docs/global-manager.md) · [Branch Manager](docs/branch-manager.md) · [Receptionist](docs/receptionist.md) · [Instructor](docs/instructor.md) · [Viewer](docs/viewer.md) · [Member](docs/member.md) · [Payments](docs/payments.md) · [Troubleshooting](docs/troubleshooting.md)

## Tests

```bash
php tests/run_tests.php && php tests/test_fitness_platform.php && php tests/test_security_policy.php && php tests/test_hardening_regressions.php
```
