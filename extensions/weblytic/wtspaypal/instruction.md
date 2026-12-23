# PayPal Extension - Setup & User Guide

The **PayPal** extension (`weblytic/wtspaypal`) accepts PayPal, Pay Later, Venmo and cards through PayPal Checkout (Orders API v2), including subscription renewals.

---

## 1. PayPal account and API credentials

1. Use a **PayPal Business** account.
2. In the [PayPal Developer Dashboard](https://developer.paypal.com) → **Apps & Credentials**, create a REST app and copy its **Client ID** and **Secret** (Sandbox for testing, Live for real payments).
3. For subscriptions, ask PayPal to enable **Vaulting** (save payment methods) on the account. For card fields on your checkout page, apply for **advanced card payments**.

## 2. Settings (Extensions → PayPal → Configure)

- **Credentials**: mode, Client ID and Secret. Saving checks them with PayPal.
- **Checkout experience**: Redirect or Smart Buttons; Pay Later, Venmo, card button, advanced card fields; button color, shape, label, layout; Pay Later messages on product and cart pages.
- **Payment action**: capture immediately, or authorize only and capture from the order page later (up to 29 days, best within 3).
- **Subscriptions**: save PayPal / cards for automatic renewals. A notice appears here if PayPal refuses vaulting for the account; renewals then use emailed payment links.
- **Webhooks**: click **Create webhook automatically** (shop must be on public HTTPS). It stores the Webhook ID used to verify every event.
- **Advanced**: order statuses and the downloadable log.

## 3. Daily use

- **Refunds**: from the order page, full or partial. Refunds made in your PayPal account appear on the order automatically (webhooks).
- **Authorized orders**: use Capture on the order when you ship; cancelling the order voids the authorization.
- **Disputes**: a note is added to the order when a buyer opens a dispute; respond in the PayPal Resolution Center.
- The order's PayPal card shows the PayPal fee and net amount.
