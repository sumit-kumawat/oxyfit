# OxyFit Final UI/UX Refinement — Change Log

## 1.5.4 — 2026-12-24

### Fixed
- Local app: `./start.sh` / `start.bat` start the built-in server with the router (auto-picks a free port); `api/index.php` keeps `/api/*` working without the router.
- Public website: pages are now PHP in `public/` using the app's branding; `.html` links redirect; logos resolve; mobile nav no longer overflows.
- Install wizard: hidden-step validation no longer fails silently; ID prefix comes from the organisation; app title is the organisation name; the category's default fees apply on a fresh install; no sample training sessions are seeded.
- OIDC redirect URI derives from the site URL instead of a stale localhost value.
- Version screen records the running release from `config/release_notes.json`.
- Attendance status case normalised (migration `migration_attendance_status_case_v1`), so dashboard counts are correct.
- Terminology (`level`, `member`, `branch`) now reaches logged-in screens. Level dropdowns, labels, plan prices and the default level follow the business category, and stored values are never rewritten.
- Member portal logins use the linked member ID, are excluded from staff ID cards and staff attendance, and are not publicly verifiable as staff.
- New staff/member accounts must change their password at first sign-in (server-enforced).
- Removed the sample vendor/amount from the expense form, a hardcoded "Jaipur" city default, and leftover "academy"/"dojo"/"athlete" wording.
- CRM floating action button removed for all roles (sidebar entry remains).
- Payment verification header layout and gateway setup links; "Next Cycle" label when fees are paid.

### Added
- `docs/`: customer guides with screenshots for Admin, Global Manager, Branch Manager, Receptionist, Instructor, Viewer and Member, plus Getting started, Payments and Troubleshooting. Screenshots use a fictional demo organisation.


Date: 2026-12-24

## Files changed
- `index.php` — sidebar logo/header, grouped navigation labels, CRM admin link, login logo chrome, member payable amount (read-only), removed global preloader markup, CRM FAB label
- `styles.css` — sidebar logo slot (no card), rainbow search focus, inline busy indicator (replaced full-screen preloader), full-logo rules
- `app.js` — CRM access for ROOT/ADMIN, FAB create flow, row-click profiles, dashboard lightbox search/pagination, branding form blank-demo values, locked member payment amount, search CRM results, logo display classes

## Bugs fixed
- ROOT/ADMIN could not open CRM (`switchTab` forced admin-only tabs; FAB blocked admin roles)
- Sidebar logo rendered inside a bordered card that fought full-logo mode
- Member payment amount defaulted to `2500` and was editable
- Global preloader blocked the full viewport on every tab switch
- Dashboard lightbox lacked search/pagination
- Branding form injected marketing defaults into empty fields

## CRM functionality
- Pipeline UI + API already present; now reachable for ROOT (admin sidebar + tab) and ADMIN
- FAB **CRM — New Enquiry** visible to any role with `enquiries:create` (incl. ROOT/ADMIN)
- Opens enquiries tab and new-enquiry modal when permitted
- Global search includes CRM enquiries when authorised
- Conversion / follow-up / lost flows unchanged (existing `api/routes/crm.php`)

## Roles verified (logic paths)
| Role | CRM view | CRM create (FAB) |
|------|----------|------------------|
| ROOT | Yes (Enquiries tab) | Yes |
| ADMIN | Yes | Yes |
| Global/Branch Manager | Yes (ops sidebar) | If `enquiries:create` |
| Receptionist | Yes | If permitted |
| Viewer | Read-only if `enquiries:view` | No |
| Member | No | No |

## Payment workflow
- Payable amount is server-computed dues only
- Member amount field is read-only
- Pay Now / UPI QR still use that locked amount
- Verification remains server-side (existing queue / gateway paths)

## UI/UX standardisation completed
- Grouped sidebar labels (Dashboard, CRM, Members, Operations, Finance, Support, System)
- Sticky table scroll + ⋮ secondary actions + row → profile
- Shared search chrome + subtle rainbow focus ring
- Standard dashboard lightbox with search + pagination
- Inline busy indicator instead of full-page preloader

## Remaining external integrations
- WhatsApp QR still requires running `whatsapp-bridge` (or configured bridge URL/token)
- Live payment gateways require provider credentials in Payment Gateway config
- Public marketing site under `/public` is static and uses `/api/public/*` where configured

## 1.5.3 — Stabilisation pass (2026-12-24)

### Fixed
- **CRM "Module 'enquiries' is not permitted for your role"**: ADMIN and ROOT can always open CRM. Viewer and Instructor gain read-only `enquiries:view` through a one-time migration (`migration_crm_readonly_roles_v1`). The migration only adds the permission where it is missing and never overwrites custom matrices.
- **Enquiry IDs**: `generateEnquiryId()` passed shifted arguments and always fell back to a random ID. It now uses the Ecosystem format (`enquiry` entity, default `ENQ`), which can be configured in ID Format settings.
- **WhatsApp Web QR "A server error occurred"**: `array_merge()` renumbered integer cURL option keys. These are now merged with a key-preserving union.
- **Hardcoded `HQ`**: sync, application-form, contact-form and branch delete/disable paths resolve the institution's default branch instead of the literal `HQ`.
- **Fresh install**: seeding aborted because `logAudit()` needed the identifiers service. `includes/db.php` now loads it.
- **Tests**: `tests/test_fitness_platform.php` previously wrote to the live database. It now runs on an isolated temp SQLite file.

### Security
- The forced first-login password change is enforced server-side. All non-GET API calls return `403 password_change_required` until the password is changed, and the client modal cannot be dismissed.
- Localhost-only default accounts: requests carrying proxy-forwarding headers (`X-Forwarded-For`, `Forwarded`, `X-Real-IP`, `CF-Connecting-IP` and others) are never treated as local.
- Total Income: `/api/db` strips revenue and income breakdowns for roles that may not view income (only ROOT, ADMIN, Global Manager, Branch Manager, or `financials:view_income` can). The dashboard shows "—" instead.

### CRM
- The New Enquiry form has contact and lead sections, priority, assignee, and a follow-up date. Phone or email is required.
- Duplicate detection: open enquiries are matched on the last 10 phone digits or the email. The API returns `409` with the matches, and the user can choose **Register Anyway**.
- Page and table padding leave room for the CRM floating action button.

### White-label and UI
- "Student" is replaced by "Member" in visible labels, using `data-term` where a label is contextual. The admission table keeps "Member (Student)".
- Fresh installs start with blank contact, address and receipt-footer branding, and a neutral "Main Branch" name. Branch serials follow the Ecosystem branch prefix and digit settings.
- Login keyboard order is Username, Password, Remember, Sign in, alternative sign-in, then Forgot password, which is reachable by keyboard.
- The sidebar logo uses the full width without a card.
- The localhost dev bootstrap password no longer appears in source or release packages. It is read from the gitignored `config/local_dev_password.txt` or `OXYFIT_LOCAL_DEV_PASSWORD`. Without either, root and admin get random one-time secrets, as on customer installs. Login still rejects the well-known dev password on non-local hosts, matched by SHA-256 fingerprint.
