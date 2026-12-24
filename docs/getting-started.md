# Getting started

## Signing in

1. Open your OxyFit address in a browser (for example `https://app.yourbusiness.com`).
2. Enter your **Username or Email** and **Password**.
3. Tick **Remember me on this device** only on a personal device.
4. Click **Sign In to Portal**.

![Sign-in page](images/login.jpg)

You can move through the form with the **Tab** key: Username → Password → Remember me → Sign In → Google sign-in (if enabled) → Forgot password.

The sign-in page works on phones too:

![Sign-in on a phone](images/login-mobile.jpg)

### Sign in with Google

If your organisation has turned on Google sign-in, click **Continue with Google** and choose your work account. A new account created this way must be approved by your Admin before it can be used.

## Your first sign-in: change your password

If your account was just created for you, or an administrator reset your password, OxyFit asks you to choose a new password straight away. Until you do, you cannot save any changes.

Your new password must:

- be at least 6 characters long
- contain an uppercase letter, a lowercase letter and a number (a symbol makes it stronger)
- not contain your username
- not be one of your last 3 passwords

## Forgot your password

1. On the sign-in page click **Forgot password?**
2. Enter your username or email address.
3. Answer the small security check (for example "What is 2 + 3?").
4. Click **Send Reset Link** and open the link in the email you receive.

![Forgot password](images/forgot-password.jpg)

If no email arrives, check your spam folder. Otherwise ask your Admin to reset your password from **User Management**.

## Finding your way around

- The **sidebar** on the left lists everything your role can open, grouped into sections (Dashboard, CRM & Enquiries, Members & Admissions, Operations & Classes, Finance & Payments, Support).
- The **search box** at the top finds members, staff and records.
- The **branch selector** at the top switches between the branches you are allowed to see. Choose *All Permitted Branches* to see everything at once.
- Your **role badge** sits at the top-right. Click your name there to change your password or sign out.
- On a phone, the main sections are in the bottom bar; tap **More** for the rest.
- In the Member, Staff and User directories, click a row to open the full profile. Actions such as Edit, Reset Password, Deactivate or Delete are at the bottom of the profile.
- In other tables, click a row to open the full record. Its actions (for example Approve, Retry or Delete) are at the bottom of that box. Rows that can only be edited show a pencil icon instead.

## Running OxyFit on your own computer (trial or testing)

You need PHP 7.4 or newer (PHP 8 recommended).

- **macOS / Linux:** open a terminal in the OxyFit folder and run `./start.sh`
- **Windows:** double-click `start.bat`

The script prints the address to open, normally `http://localhost:8000`. If that port is taken by another program, it picks the next free one. The public website is at `/public/` on the same address.

The first time you open it, the **installation wizard** guides you through five steps:

1. **Prerequisites**: checks PHP and folder permissions.
2. **Database**: choose MySQL/MariaDB (hosting) or SQLite (single file, good for trials), then click **Verify Database Connection** before you continue.
3. **Owner Account**: the platform owner's password, your **Organisation Name**, and the Admin account details.
4. **Branding**: optional; you can skip it and set it later.
5. **Finish & Backup**: download the credentials backup file and keep it somewhere safe.

The Admin account created by the wizard must change its password at first sign-in. Member, invoice and staff IDs start with your organisation's initials (for example *Peak Fitness Studio* → `PFS…`).

For web hosting (cPanel, Apache, LiteSpeed), see [HOSTING.md](../HOSTING.md) and [INSTALL.md](../INSTALL.md).
