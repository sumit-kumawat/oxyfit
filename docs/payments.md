# Payments and verification

OxyFit only counts a payment once someone has confirmed the money arrived. A browser "success" page, a redirect, or a screenshot from a member is never treated as proof of payment.

## How a member payment flows

1. **The member submits.** In **Fees & Payment** they pay by UPI, net banking or bank transfer, then tap **I have paid**. The UTR / reference number is optional. The payment shows as **Verifying**, and its live status (Awaiting payment, Verifying, Paid, Failed or Expired) is visible to the member.
2. **Staff verify.** An Admin, or anyone allowed to verify payments, opens **Finance & Payments → Payment Verification**, finds the payment, and checks the amount (and UTR, if given) against the bank statement or UPI app.
3. **Approve or reject.**
   - Choose **Approve & Record Fee** only once the money is in the account. OxyFit issues the receipt, updates the member's dues and counts it in **Verified Income**.
   - Choose **Reject Payment** and give a reason if nothing arrived or the amount is wrong. The member sees that it was rejected.

![Payment Verification queue](images/admin-payment-verification.jpg)

Payments and partial payment requests are listed in one table, with a **Type** column to tell them apart. Use the **All**, **Payments** and **Partial Requests** tabs to narrow the list, the **Status** filter to see pending, approved, rejected or expired items, and the **Methods** filter to separate UPI, bank transfer and online gateways. Click a row to open the full record and its actions.

## Setting up where members pay (Admin)

Open **Finance & Payments → Bank & Payment Details**.

![Bank & Payment Details](images/admin-bank-upi.jpg)

1. Enter the **Bank Name**, **Account Holder Name**, **Account Number** and **IFSC Code**.
2. Enter your **UPI ID (VPA)**, for example `yourgym@hdfcbank`. The live preview shows the QR code members will scan.
3. Add short **Payment Instructions**, for example "Pay, then tap I have paid".
4. Switch on the payment methods you accept, then save.

To give one branch its own bank account or UPI ID, pick it from the selector at the top. Branches without their own details use the organisation's.

## What the member sees

![Member fee screen](images/member-fees.jpg)

Members see your bank and UPI details, what they owe, and a form to submit their reference number.

## Payments taken at the desk

When a member pays in person, staff use **Record Payment** instead. See the [Receptionist guide](receptionist.md#3-record-a-payment-taken-at-the-desk). That records the fee directly, so only use it after you have received the money.

## Online payment gateways

Card and online gateways such as Razorpay, Stripe or Cashfree are connected by your platform provider. Gateway payments are confirmed by the gateway's own server notification and authoritative API verification (order ID, amount and currency must match the payment order), not by the page the member returns to. A redirect or signature alone never marks a payment paid. OxyFit never stores card numbers or CVVs.

## Partial payments

Members always pay the full amount due unless a partial payment is approved.

1. The member taps **Request a partial payment** in **Fees & Payment**, enters an amount and a reason.
2. An Admin, General Manager or Branch Manager reviews it under **Finance & Payments → Payment Verification** (the **Partial Requests** tab, or the default **All** tab), then approves (optionally with a different amount) or rejects it.
3. An approval lasts 7 days. Within that time the member may pay any amount up to the approved figure.

## Real-time UPI confirmation

Without an online payment gateway, OxyFit cannot see your bank account, so a UPI payment stays **Verifying** until staff confirm it. Automatic real-time confirmation needs a gateway (for example Razorpay or Cashfree) set up by your platform provider; the gateway then confirms each payment directly.

## Tax invoices

If your platform provider has enabled tax for your organisation (for example GST at 18%), receipts become **Tax Invoices**. They show your registration number and split the tax (CGST and SGST for GST). Fees are treated as tax-inclusive.
