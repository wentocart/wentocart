# PayPal (certified extension) v1.1.0

PayPal Checkout for WentoCart on the PayPal Orders API v2 (REST, `PluginHttp`, no SDK on the server). Ships with every shop.

## Features

- **Credentials**: Sandbox / Live REST app Client ID + Secret, checked with PayPal OAuth on save
- **Checkout style**: redirect to PayPal, or **Smart Buttons** on the checkout page (PayPal, Pay Later, Venmo, debit/credit card button, optional **Advanced card fields**). PayPal shows only the options a shopper is eligible for. If the PayPal script cannot load, checkout falls back to the redirect.
- **Button style**: color, shape, label, layout; each funding source can be switched off
- **Pay Later messages** on product and cart pages (off by default)
- **Payment action**: capture immediately, or **authorize now, capture later** (order shows *Authorized*; capture or void from the order page; cancelling the order voids the hold; expiry date shown on the order)
- **Subscriptions / recurring payments**: when a signed-in customer buys a subscription, the PayPal account or card is saved with **PayPal Vault** (v3 payment tokens) and renewals are charged automatically (`ChargesSavedMethods`). If the PayPal account cannot vault, checkout still works, the admin sees a notice, and renewals fall back to an emailed payment link.
- **Refunds**: full and partial from the order page, cumulative tracking, over-refund refused, renewal orders refundable
- **Refund sync**: refunds made in the PayPal account and reversals (`PAYMENT.CAPTURE.REFUNDED` / `REVERSED`) update the shop order without double counting
- **Disputes**: `CUSTOMER.DISPUTE.CREATED/UPDATED/RESOLVED` add an order note and set `payment_details.gateway.dispute`
- **PayPal fee and net amount** on the order payment details
- **Create webhook automatically** (Webhooks API) for the current mode; stores the Webhook ID used for signature verification
- Signed webhooks only (PayPal verify-webhook-signature), searchable transaction list, downloadable log with secrets redacted

## Merchant setup

1. PayPal Developer Dashboard → Apps & Credentials → create a REST app (Sandbox and Live).
2. Settings → **Credentials**: paste Client ID + Secret, Save.
3. **Checkout experience**: pick Redirect or Smart Buttons; choose funding sources and button style.
4. **Webhooks**: click *Create webhook automatically* (needs the shop on a public HTTPS address).
5. For subscriptions: the PayPal business account must have **Vaulting** (save payment methods) enabled. Advanced card fields need **advanced card payments** approved.

Webhook events used: `CHECKOUT.ORDER.APPROVED`, `PAYMENT.CAPTURE.COMPLETED/PENDING/DENIED/DECLINED/REFUNDED/REVERSED`, `PAYMENT.AUTHORIZATION.VOIDED`, `VAULT.PAYMENT-TOKEN.CREATED/DELETED`, `CUSTOMER.DISPUTE.CREATED/UPDATED/RESOLVED`.

## Order payment details (`payment_details.gateway`)

`driver`, `paypal_order_id`, `capture_id`, `authorization_id`, `trans_status`, `authorization_status`, `captured`, `amount`, `currency`, `fee`, `net`, `refunded_amount`, `refund_ids`, `dispute`, `payer_email`, `vault_saved`.

## Saved methods

Saved method reference: `paypal:<token>`, `venmo:<token>` or `card:<token>` (driver `paypal`, brand `paypal` / card brand). Renewal charges create and capture an order with `payment_source.<source>.vault_id` and `PayPal-Request-Id` = the core idempotency key. `VAULT.PAYMENT-TOKEN.DELETED` revokes the saved method.

## Compatibility notes

- Controllers must not reference `Illuminate\` strings (security scanner)
- Code lives under `extensions/weblytic/wtspaypal/`; feature tests live in the repo `tests/`
- Smart Buttons run through the shop's own `/api/v1/checkout` payment-first session, so amounts always come from the server

## Out of scope

- PayPal-hosted Billing Plans (the shop's own subscriptions renew through vaulted tokens instead)
