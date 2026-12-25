## Configure SMTP

Open **Communication → Email & SMTP Config** and enter:

- SMTP host and port
- encryption (TLS/SSL) as required by your provider
- username and password/app password
- from name and from email address

Save the settings, then click **Test Connection & Send Test Email**. Any error shown comes from your mail provider — check host, port, credentials and whether the mailbox allows SMTP access.

## Sender identity

Use an address on your own domain where possible so messages are trusted by recipients. Ensure SPF, DKIM and DMARC records are configured with your domain provider for best deliverability.

## Password reset and notifications

Password reset emails and system notifications depend on working SMTP. If password reset messages do not arrive, test SMTP first and check spam folders.

Never share SMTP passwords in chat. Rotate them if a mailbox is compromised.
