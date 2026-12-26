# Troubleshooting

## I can't sign in

- Check the username. It is not your email address unless your Admin set it up that way.
- Passwords are case-sensitive. Check Caps Lock.
- Click **Forgot password?** on the sign-in page to get a reset link by email. This needs email (SMTP) to be set up by your Admin.
- After 10 wrong attempts the account is locked for 15 minutes. Wait, then try again, or ask your Admin to unlock it.
- If your account was disabled or retired, ask your Admin.

## My new password is rejected

Passwords must be at least 6 characters and include an upper-case letter, a lower-case letter and a number. They cannot contain your username, and you cannot reuse your last 3 passwords. For example, `Peak!Studio26` works but `admin123` does not. Your Admin or platform provider may set stricter rules.

## A menu item from the guide is missing

Your Admin controls what each role can see in **RBAC Policy**. Ask them to switch on the screen you need. Some screens only appear when that feature is enabled for your type of business.

## A member's payment isn't showing as paid

Payments made by UPI or bank transfer stay **Pending** until staff approve them in **Payment Verification**. See [Payments and verification](payments.md).

## Emails or WhatsApp messages aren't arriving

- **Email:** the Admin should open **Communication → Email & SMTP Config** and click **Test Connection & Send Test Email**. Any error it shows comes from your mail provider.
- **WhatsApp:** open **Communication → WhatsApp Config**. If it shows **DISCONNECTED** or *Not linked*, scan the QR code again from the WhatsApp app on the business phone (**Linked devices → Link a device**). Keep that phone online.

## Running OxyFit on your own computer

These steps are for trying OxyFit on a laptop. A live site runs on your web host.

1. Install PHP 7.4 or newer. PHP 8 is recommended.
2. In the OxyFit folder, run `./start.sh` on macOS or Linux, or double-click `start.bat` on Windows.
3. Open the address it prints, usually `http://127.0.0.1:8000`.

**"Address already in use" / the page shows a different app.** Another program is using that port. `start.sh` picks the next free port automatically and prints it, so use the address it shows. To choose a port yourself, run `./start.sh 8123`.

**The page loads but nothing works, or sign-in spins forever.** OxyFit was probably started without its router, for example with `php -S localhost:8000` on its own. Stop it and use `./start.sh`, which runs `php -S 127.0.0.1:8000 router.php` for you.

**The setup wizard appears again.** OxyFit could not find its configuration. Make sure you start it from the same folder you installed it in.

## The public website

The public pages (home, product, features, solutions, support, demo, bug tracker and so on) are at `/public/` locally and on the public website host (`https://www.oxyfit.org/`). They use the OxyFit brand and central contact details; tenant branding stays inside the SaaS workspace.

Page addresses have no `.php` or `.html` ending, for example `/public/product` or `/bugs`. Old links with an ending redirect automatically.

**Pages other than the home page show "Not Found".** The hidden `.htaccess` file was not uploaded. Every OxyFit folder that serves pages needs it: the main folder, and `public/`. If the website is hosted on its own domain, upload the contents of `public/` including `public/.htaccess`. Many file managers and FTP apps hide files starting with a dot, so turn on "show hidden files" before uploading. The server also needs Apache's rewrite module (`mod_rewrite`), which cPanel and Hostinger enable by default.

## Still stuck?

Click **Report a Bug** at the bottom of the menu, or raise a support case. Say what you were doing, what you expected, and what happened instead.
