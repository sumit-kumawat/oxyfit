## Secure sign-in

- Passwords are hashed and never stored in plain text.
- New or reset accounts must change their password at first sign-in.
- Repeated failed sign-ins trigger a temporary lockout.
- Sessions can be revoked; authenticated pages and API responses are marked no-store.
- Optional Google/OIDC sign-in binds accounts to verified identities and fails closed when misconfigured.

## Organisation and branch isolation

Every API request checks the authenticated user's organisation and branch scope, plus the required permission. Cross-tenant or cross-branch identifiers are rejected server-side.

## Safe payments

- UPI and bank payments require staff verification.
- Gateway payments require a server notification plus an authoritative gateway API check of order ID, amount and currency.
- Payment webhooks are idempotent and reject mismatches.
- Card numbers and CVVs are never stored.

## Privacy

Members should contact their business for access or correction of their records, since the business controls that data. OxyFit only exposes minimal public information on verification pages. Public forms use a captcha/security check and cross-origin restrictions.

## Reporting a concern

Report suspected security issues to `oxyfit@oxyfit.org` via the public Bug Tracker at `https://www.oxyfit.org/bugs` or **Report a Bug** inside the app. Include steps to reproduce and avoid sharing real member data.
