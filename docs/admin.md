# Admin guide

As **Admin** you run your organisation inside OxyFit: staff accounts, permissions, payment details, messaging and day-to-day oversight. Your badge is yellow.

Some platform settings (core branding, Google/OIDC sign-in, online payment gateway keys, ID format, security policy) belong to the platform owner. If you need one changed, contact your platform provider.

New to OxyFit? Read [Getting started](getting-started.md) first.

## 1. Administration Overview

The first screen after sign-in summarises the whole organisation: members, staff, **Total Income** (verified payments only), expenses, dues and today's attendance.

![Admin dashboard](images/admin-dashboard.jpg)

Use the branch selector at the top to look at one branch or all branches.

## 2. Create staff accounts

1. Open **Staff & Users → User Management**.
2. Click **+ Create User Account**.
3. Enter the person's name, username, email and phone, then choose a **Role** and **Branch**.
4. Set a starting password and share it with them privately. They must change it the first time they sign in.
5. Save. The new account appears in the list straight away.

![User Management](images/admin-users.jpg)

To edit, disable, or reset the password for an account, click its row to open the profile, then use the buttons at the bottom. The default Admin account is pinned at the top and marked *Reserved*.

**Choosing a role:**

| Role | Typical person |
|---|---|
| Global Manager | Operations head across several branches |
| Branch Manager | In charge of one branch |
| Receptionist | Front desk: admissions, payments, check-ins, enquiries |
| Instructor | Coach or trainer: attendance and classes |
| Viewer | Owner, accountant or auditor who only needs to look |
| Member | A member who uses the member portal |

## 3. Adjust permissions (RBAC Policy)

1. Open **Staff & Users → RBAC Policy**.
2. Pick a role from the row of role chips.
3. Click a permission to turn it on (green with a tick) or off (grey).

Changes save immediately and apply to everyone with that role.

![RBAC Policy](images/admin-rbac.jpg)

Tips:

- Give the fewest permissions that let people do their job.
- **Total Income** is only visible to Admin, Global Manager and Branch Manager unless you grant the income permission to another role.
- Menu items a role cannot use disappear from that role's sidebar, and the server also refuses the action.

## 4. Approve new members

Only members who sign up themselves, through the public sign-up page, Google or your single sign-on provider, wait for approval. Accounts that you or your staff create are approved immediately and never appear in this queue.

1. Open **Staff & Users → Member Approvals**.
2. Review each **Pending** account and approve or reject it.

![Member Approvals](images/admin-approvals.jpg)

## 5. Enquiries & CRM

Track every lead from first contact to admission. The pipeline is **New → Follow-up → In Progress → Interested → Converted / Lost**.

![CRM pipeline](images/admin-crm.jpg)

**Add an enquiry**

1. Open **CRM & Enquiries → Enquiries & CRM** and click **New Enquiry**.
2. Fill in the name and a phone number or email (one of the two is required).
3. Optionally add the interested programme, lead source, priority, assignee, follow-up date and notes.
4. Click **Register Enquiry**.

![New enquiry form](images/admin-crm-new.jpg)

If someone with the same phone or email already has an open enquiry, OxyFit shows the match so you don't create a duplicate. Click **Register Anyway** only if it really is a different person.

**Work an enquiry:** click the row to open it, then use the buttons at the bottom to:

- **Follow-up**: log a note and set the next follow-up date
- **Convert to Admission**: turn the lead into a member admission
- **Mark Lost**: close the lead with a reason

Enquiry IDs are generated automatically in your organisation's format.

## 6. Bank & UPI payment details

Members see these details when they pay their fees.

1. Open **Finance & Payments → Bank & Payment Details**.
2. Fill in the **Organisation** tab: bank name, account holder, account number, IFSC and payment instructions.
3. Enter your **UPI ID (VPA)**, payee name and brand name. The live QR preview shows exactly what members will scan.
4. Save.

![Bank and UPI details](images/admin-bank-upi.jpg)

Each branch inherits the organisation details. To give a branch its own account or UPI ID, click that branch's tab (for example *Downtown Branch*) and fill in only the fields that differ.

See [Payments and verification](payments.md) for how member payments are confirmed.

### Plans & Fees

Open **Finance & Payments → Plans & Fees** to set the standard prices for new registrations.

1. Enter the one-time **Registration fee** and **Joining kit fee**. Leave a fee at 0 if you don't charge it.
2. Set a price for each plan you offer: **Monthly**, **Quarterly**, **Half-yearly** and **Yearly**. Each card shows the price per month and the saving compared with paying monthly. A plan left at 0 is hidden from the registration form.
3. Check **What a new member pays** on the right, then click **Save Plans & Fees**.

You can still give any member a custom monthly fee from their profile.

## 7. Verify member payments

When a member pays by UPI or bank transfer and taps **I have paid**, the payment waits in **Finance & Payments → Payment Verification** with the status **Verifying**.

Payments and partial payment requests share one table. The **Type** column shows which is which. Use the **All**, **Payments** and **Partial Requests** tabs to narrow the list; each tab shows how many items are waiting. Click a row to see the full record with its actions.

1. Filter by status or method, then click **Refresh** to load the latest.
2. Check the amount and time against your bank statement or UPI app (the UTR is shown when the member entered one; it is optional).
3. Click **Approve & Record Fee** only when the money has arrived. Approving issues the receipt and updates the member's dues. Otherwise click **Reject Payment** and give a reason.

![Payment Verification Queue](images/admin-payment-verification.jpg)

OxyFit never marks a payment as paid just because a member uploaded a screenshot or returned from a payment page.

## 8. Email, WhatsApp and message templates

**Email (SMTP):** open **Communication → Email & SMTP Config**, enter your mail server details from your email or hosting provider, then click **Test Connection & Send Test Email**.

![SMTP settings](images/admin-smtp.jpg)

**WhatsApp:** open **Communication → WhatsApp Config** and choose a mode:

- **Official Meta WhatsApp Cloud API** (recommended for production): enter the sender phone number, Phone Number ID, Business Account ID and access token from Meta Business.
- **Direct WhatsApp Web QR Connection** (experimental): scan the QR code with the WhatsApp app on your business phone (*Linked devices → Link a device*). No token or URL is needed. Keep that phone online; you may need to scan again if the session disconnects.

To stop sending from a number on the Meta Cloud API, click **Remove Connection**. For a QR-linked phone, use the two icons at the end of the **Linked Device Session** row: the unlink icon removes this connection, and the log-out icon signs WhatsApp out of every linked device for your organisation. You will need to scan again to reconnect.

![WhatsApp settings](images/admin-whatsapp.jpg)

**Message Templates** set the wording of receipts, reminders and notices. **Notification Center** shows what was sent. **Workflow Automation** sends messages automatically, for example an overdue-fee reminder.

![Message templates](images/admin-templates.jpg)

![Notification Center](images/admin-notifications.jpg)

## 9. Support tickets

Members and staff can raise support cases. Open **Support Tickets** to reply, change status or escalate.

![Support tickets](images/admin-support.jpg)

## 10. Exports and audit logs

- **Exports** downloads members, finance and other records as CSV, Excel or PDF, plus full JSON and SQL backups, for your accountant or for safekeeping.
- **System & Audit Logs** shows who did what and when: sign-ins, changes, payments, messages. Filter by date, user, status or branch, and export to CSV or PDF.

![Exports](images/admin-exports.jpg)

![Audit logs](images/admin-audit-logs.jpg)

## Good practice

- Disable accounts for people who leave instead of sharing logins.
- Check **Payment Verification** daily.
- Review **Audit Logs** after any unexpected change.
