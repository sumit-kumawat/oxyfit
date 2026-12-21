# OxyFit Manager System Architecture

## Overview
OxyFit Manager is an enterprise-grade ERP and Martial Arts Academy Management Portal designed for Karate Academy India. Built with a high-performance PHP backend API router, a resilient MySQL data access layer, and an event-driven vanilla JS single-page web app.

## Core System Architecture

```
+-----------------------------------------------------------------------+
|                           CLIENT BROWSER                              |
|   Index.php SPA Shell | App.js Router & View Engines | Styles.css      |
+-----------------------------------+-----------------------------------+
                                    | HTTP / JSON API
                                    v
+-----------------------------------------------------------------------+
|                            PHP API ROUTER                             |
|                    (api/router.php & includes/*)                      |
+-----------------------------------+-----------------------------------+
                                    | PDO DB Access Layer
                                    v
+-----------------------------------------------------------------------+
|                          MYSQL DATABASE                               |
|         Tables: users, students, attendance, financials,              |
|   expenses, staff_salaries, pending_admissions, belt_exams, etc.      |
+-----------------------------------------------------------------------+
```

---

## Data Schema & Entities

- **`users`**: RBAC user credentials (Admin, Manager, Receptionist, Viewer), password hashes, staff IDs, and salaries.
- **`students`**: Student athlete directory, belt ranks, contact information, tuition plan, and attendance history.
- **`attendance`**: Daily check-in timestamps, mat hours, and attendance statuses (`present`, `absent`).
- **`financials`**: Tuition fee payments, invoice records, payment methods, and financial ledger data.
- **`expenses`**: Operational expenditures, equipment purchases, and vendor payments.
- **`staff_salaries`**: Salary payroll generation and direct bank transfer records.
- **`pending_admissions`**: Public online athlete admission applications and verification statuses (`pending`, `approved`, `rejected`).
- **`belt_exams`**: Online belt rank examination candidacy applications and promotion status (`pending`, `approved`, `rejected`).
- **`branches`**: Dojo branch locations, branch codes, and manager assignments.
- **`sessions`**: Bearer token session authentication records.
- **`email_logs`**: System activity notifications, automated email dispatches, and delivery logs.
- **`config`**: Dynamic system configuration settings and RBAC matrix policies.

---

## Role-Based Access Control (RBAC) & Navigation Architecture

### Sidebar Menu Isolation
- **Administrator (`role === 'admin'`)**: Accesses a dedicated **System Administration** sidebar (`#administrative-sidebar-section`). Operational console elements are hidden to eliminate menu duplication.
- **Non-Admin Users (`role === 'manager' | 'receptionist' | 'viewer'`)**: Access the **Operational Console** sidebar (`#operational-sidebar-nav`). System administration controls are hidden.

### Routing & Navigation Engine
- **`switchTab(tabId, pushHistory)`**: Toggles view container visibility (`.tab-content.active`), updates URL state (`#tabId`), and triggers non-blocking view renderers.
- **`updateSidebarNavHighlight(tabId, adminSec)`**: Computes active menu item highlighting dynamically based on active tab and user role.
- **`setupBrowserHistoryNavigation()`**: Handles browser `popstate` and `hashchange` events to ensure immediate navigation without page reloads.

---

## Resilience & Network Fetch Engine

- **`fetchWithRetry(url, options, retries, delay)`**:
  - Enforces a 15-second timeout via `AbortController`.
  - Performs 2 retries with exponential backoff on network failure.
  - Resolves cleanly to `{ data, error }` to prevent UI freezes or white/blank screens.

---

## Auto-Versioning System

- **`version.txt`**: Saved at repository root, tracks current version (starting at `1.0.0`).
- **`scripts/bump-version.js`**: Node.js script implementing segment rolling increments:
  - `1.0.0` → `1.0.1` ... → `1.0.9` → `1.1.0` ... → `1.1.9` → `1.2.0`.
- **`config/app.php`**: Reads `version.txt` dynamically to define `APP_VERSION`.
- **UI Header/Footer**: Displays `APP_VERSION` dynamically on login screens, navigation headers, and footers.
