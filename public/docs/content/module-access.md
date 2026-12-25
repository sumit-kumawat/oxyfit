# Module access & gating

Admissions and belt exam applications can be switched on or off centrally for each organisation. Module availability and user permissions are separate checks: enabling a module does not grant access to users who lack permission, and disabling a module hides it without deleting data.

## Enabling or disabling modules

Open **System → Branding & Config → Module selection** (or choose modules during setup) and toggle:

- **Admissions** — new admission forms and online admission applications.
- **Belt Exams** — belt exam applications and the exam workflow.

Save the settings. The change applies across:

- sidebar and dashboard cards
- action buttons and keyboard shortcuts
- direct URLs (`/admission`, `/belt-exam`)
- authenticated API routes (`/api/admissions/*`, `/api/belt-exams/*`)

## Data and permissions

- Disabling a module preserves all existing admission and belt exam records.
- Re-enabling restores access to those records under the same permissions.
- Backend routes return a clear module-disabled error even if someone calls the API directly.
- Role permissions still apply: for example, a user without admissions permission cannot access admissions even when the module is enabled.

> [!TIP]
> Public admission and belt exam pages also resolve the organisation from the hostname. If a tenant disables a module, its hosted public form is unavailable while other tenants are unaffected.

## Implementation reference

- `getNewAdmissionGateStatus()` / `getBeltExamGateStatus()` evaluate module configuration for the active organisation.
- `oxyfitGetModuleGateStatus()` centralises the check.
- `oxyfitRequireModuleEnabled()` enforces it in authenticated API routes.
- UI elements use `.module-hide`, `.module-admissions-only` and `.module-exams-only` classes to stay in sync.
