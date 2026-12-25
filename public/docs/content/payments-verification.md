## Payment rule

A payment is only counted as paid after confirmation. A browser success page, screenshot or member claim is never treated as proof.

## Member payment flow

1. The member opens **Fees & Payment** in the portal and chooses UPI, net banking or bank transfer.
2. They pay using your details and tap **I have paid** (a UTR/reference number is optional).
3. The payment shows as **Verifying** until staff confirm it in **Finance & Payments → Payment Verification**.
4. Staff check the amount and reference against the bank statement or UPI app.
5. **Approve & Record Fee** issues the receipt and updates dues; **Reject Payment** records the reason.

![Payment Verification queue](images/admin-payment-verification.jpg)

The queue combines payments and partial requests, with tabs and filters for type, status and method. Click a row to open a member profile deep link with the matching receipt highlighted; use the back button to return to the queue.

## Bank & payment details

Open **Finance & Payments → Bank & Payment Details** to enter bank name, account holder, account number, IFSC, UPI ID (VPA) and payment instructions. Select a branch at the top to override organisation details for that branch.

![Bank and UPI settings](images/admin-bank-upi.jpg)

The live UPI preview helps you confirm the VPA before saving.

## Payments at the desk

Use **Record Payment** only after receiving money in person. It records the payment directly, unlike the online verification queue.

## Partial payments

Members request a partial payment with an amount and reason. An Admin, Global Manager or Branch Manager approves or rejects it. Approval lasts 7 days and allows payment up to the approved amount.

## Online payment gateways

Gateways such as Razorpay, Stripe or Cashfree are connected by the platform provider. Gateway payments are confirmed by the gateway's server notification and an authoritative API check of order ID, amount and currency. OxyFit never stores card numbers or CVVs.

## Tax invoices

When tax is enabled for your organisation, receipts become tax invoices showing the registration number and tax split (for example CGST and SGST). Fees are treated as tax-inclusive.
