# OxyFit Manager Architectural Decisions & Remediation Log

## Decision 1: Role-Based Sidebar Isolation (Eliminating Admin Menu Duplication)
- **Problem**: When logged in as `admin`, both operational user menu items and system administration items were visible in the sidebar, causing duplication and visual clutter.
- **Decision**: Enforced strict role-based sidebar isolation in `applyRolePermissions()` and `updateSidebarNavHighlight()`. When `appState.userRole === 'admin'`, `#operational-sidebar-nav` is hidden (`classList.add('hidden')`) and `#administrative-sidebar-section` is displayed (`classList.remove('hidden')`). For non-admin roles, `#administrative-sidebar-section` is hidden.

---

## Decision 2: Routing & Synchronous Navigation Highlights
- **Problem**: Clicking a sidebar item changed the URL hash but the page content did not update and the item did not highlight without a hard refresh.
- **Decision**: Refactored `switchTab()` and `updateSidebarNavHighlight()`. Resolved blocking async calls inside `renderAllViews()` so that view rendering proceeds non-blockingly without hanging on secondary tasks. Added `popstate` and `hashchange` listeners to synchronize active states across page loads, link clicks, and browser back/forward buttons.

---

## Decision 3: Resilient Fetch Contract & Blank Page Prevention
- **Problem**: Async API requests occasionally hung, causing empty/blank pages when navigating between tabs.
- **Decision**: Implemented a global `fetchWithRetry()` helper function with an explicit 15-second `AbortController` timeout and exponential backoff retries. Enforced structured error boundary cards with inline Retry buttons across all view container renderers (`#view-dashboard`, `#view-admin-dashboard`, `#view-directory`, `#view-attendance`, `#view-belt-exam`, etc.).

---

## Decision 4: Applications Console End-to-End Remediation
- **Problem**: Tab switching inside Applications Console (`#view-belt-exam`) was broken due to missing `switchAppConsoleTab()` function in `app.js`.
- **Decision**: Implemented `window.switchAppConsoleTab(tabName)` in `app.js` to toggle between **New Admission Applications** and **Belt Exam Applications**. Connected backend endpoints (`/api/admissions/pending`, `/api/admissions/approve`, `/api/admissions/reject`, `/api/belt-exam`, `/api/db`) for real-time application processing, candidate search, status filtering, and belt promotions.

---

## Decision 5: Rolling Auto-Versioning Strategy
- **Problem**: Versioning numbers were static or inconsistent across files.
- **Decision**: Standardized auto-versioning via `version.txt` at repo root starting at `1.0.0`. Created `scripts/bump-version.js` automating segment rolling increments (`1.0.0` → `1.0.1` ... → `1.0.9` → `1.1.0`). Configured `config/app.php` to dynamically load `APP_VERSION` from `version.txt`, which is displayed in UI headers and footers.
