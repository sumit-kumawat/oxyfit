## How access works

OxyFit combines a **role** with per-role **permissions**. Menus, buttons and API requests all check the same permission set — hiding a menu is never the only protection.

| Role | Typical person |
|---|---|
| Admin | Runs the organisation: staff, permissions, payments, messaging |
| Global Manager | Operations head across assigned branches |
| Branch Manager | Runs one branch day to day |
| Receptionist | Front desk: admissions, payments, check-ins, enquiries |
| Instructor | Attendance and class schedules |
| Viewer | Read-only dashboards and records |
| Member | Member portal only |

Platform owner (**ROOT**) settings — core branding, identity providers, payment gateway keys and platform security policy — are managed outside tenant Admin control.

## Adjust permissions (RBAC Policy)

1. Open **Staff & Users → RBAC Policy**.
2. Select a role using the role chips.
3. Click a permission chip to switch it on (tick) or off.
4. Changes save immediately and apply to everyone with that role.

The matrix supports select-all and copying permissions from another role. A role can never be granted permissions above the ceiling allowed for your account.

Tips:

- Grant the fewest permissions needed for the job.
- **Total Income** is restricted to Admin, Global Manager and Branch Manager unless explicitly granted.
- Server-side checks enforce organisation, branch and permission rules even if a request is crafted manually.
