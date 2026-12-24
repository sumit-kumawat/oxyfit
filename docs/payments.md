# Payments and verification

OxyFit only counts a payment once someone has confirmed the money arrived. A browser "success" page, a redirect, or a screenshot from a member is never treated as proof of payment.

## How a member payment flows

1. **The member submits.** In **Fees & Payment** they pay by UPI, net banking or bank transfer, then enter the UTR / reference number. The payment is saved as **Pending**.
2. **Staff verify.** An Admin, or anyone allowed to verify payments, opens **Finance & Payments → Payment Verification**, finds the payment, and checks the UTR and amount against the bank statement or UPI app.
3. **Approve or reject.**
   - Choose **Approve & Record Fee** only once the money is in the account. OxyFit issues the receipt, updates the member's dues and counts it in **Verified Income**.
   - Choose **Reject Payment** and give a reason if nothing arrived or the amount is wrong. The member sees that it was rejected.

![Payment Verification queue](images/admin-payment-verification.jpg)

Use the **Status** filter to see pending, approved or rejected payments, and the **Providers** filter to separate UPI, bank transfer and online gateways.

## Setting up where members pay (Admin)

Open **Finance & Payments → Bank & Payment Details**.

![Bank & Payment Details](images/admin-bank-upi.jpg)

1. Enter the **Bank Name**, **Account Holder Name**, **Account Number** and **IFSC Code**.
2. Enter your **UPI ID (VPA)**, for example `yourgym@hdfcbank`. The live preview shows the QR code members will scan.
3. Add short **Payment Instructions**, for example "Pay, then enter the UTR below".
4. Switch on the payment methods you accept, then save.

To give one branch its own bank account or UPI ID, pick it from the selector at the top. Branches without their own details use the organisation's.

## What the member sees

![Member fee screen](images/member-fees.jpg)

Members see your bank and UPI details, what they owe, and a form to submit their reference number.

## Payments taken at the desk

When a member pays in person, staff use **Record Payment** instead. See the [Receptionist guide](receptionist.md#3-record-a-payment-taken-at-the-desk). That records the fee directly, so only use it after you have received the money.

## Online payment gateways

Card and online gateways such as Razorpay, Stripe or Cashfree are connected by your platform provider. Gateway payments are confirmed by the gateway's own server notification, not by the page the member returns to. OxyFit never stores card numbers or CVVs.
