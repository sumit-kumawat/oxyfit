## I can't sign in

- Check the username (it may not be your email) and Caps Lock.
- Use **Forgot password?** if SMTP is configured.
- After 10 wrong attempts the account locks for 15 minutes.
- Ask your Admin to unlock or reactivate a disabled account.

## My new password is rejected

Use at least 6 characters with uppercase, lowercase and a number, avoid your username and do not reuse your last 3 passwords.

## A menu item is missing

Permissions are controlled in **RBAC Policy**. Ask your Admin to enable the screen. Some modules also depend on the feature being enabled for your business type.

## A payment isn't marked paid

UPI/bank transfers stay pending until approved in **Payment Verification**. Gateway payments wait for the gateway confirmation.

## Emails or WhatsApp messages aren't arriving

- **Email:** test SMTP in **Email & SMTP Config**.
- **WhatsApp:** check **WhatsApp Config** and re-scan the QR code if disconnected. Keep the business phone online.

## Public website pages show Not Found

The hidden `.htaccess` file may be missing, or the server rewrite module is disabled. Every folder that serves pages needs its `.htaccess`; when hosting `public/` on its own domain, upload its contents including `.htaccess`.

## Local development issues

Run `./start.sh` (or `start.bat`), which starts PHP with the required router. If port 8000 is busy, the script picks the next free port. Do not start with plain `php -S` without the router.

## Still stuck?

Email `oxyfit@oxyfit.org`, call `+91 80070 60308`, report a public website issue on the Bug Tracker at `https://www.oxyfit.org/bugs`, or use **Report a Bug** / **Support Tickets** inside the app.
