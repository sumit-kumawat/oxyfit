# OxyFit Final UI/UX Refinement — Change Log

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
