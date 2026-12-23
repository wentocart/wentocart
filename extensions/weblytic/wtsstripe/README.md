# Stripe Payment Extension for WentoCart

Accept card and digital payments in WentoCart using Stripe Checkout, Payment Element, or Card Element.

- **Vendor:** Weblytic Labs
- **Extension:** `weblytic/wtsstripe`
- **Category:** Payment
- **Version:** `1.1.0`

---

## Features

- **Environments:** Seamless switching between Sandbox (test) and Production (live) modes with separate API keys.
- **Multiple Checkout Flows:**
  - **Redirect to Stripe:** Hosted Stripe Checkout page with customizable shop name, description, and redirect message.
  - **Payment Element:** Modern on-site payment form supporting cards and digital wallets with customizable layouts (tabs, accordion) and themes.
  - **Card Element:** Standard embedded on-page credit/debit card fields.
- **Wallets:** Apple Pay, Google Pay and Link through Stripe Checkout and the Payment Element, with one-click domain registration.
- **Saved cards:** Signed-in customers can save a card for next time and reuse saved cards at checkout.
- **Subscriptions:** Reusable payment methods are kept for subscription carts and renewals are charged off-session, with a secure 3-D Secure confirmation page when the bank asks for it.
- **Authorize now, capture later:** Hold the amount at checkout and capture it from the order; cancelling the order releases the hold.
- **Disputes:** Dispute alerts on the order with the evidence due date.
- **Fees:** Stripe fee and net amount on each order.
- **Payment-First Checkout:** Order is placed in WentoCart only after successful gateway approval.
- **Webhooks:** Payment, refund, dispute and saved-card updates verified with the Stripe signing secret (`whsec_...`). "Set up webhook automatically" creates the endpoint for you.
- **Admin Refunds:** Full and partial refunds from the order screen, including subscription renewals. Refunds made in the Stripe dashboard show on the order.
- **Transactions Management:** Dedicated Catalog-style transactions screen with live KPI summary blocks, column filters, 1.5-second debounce, pagination, and direct order view buttons.
- **Security & Privacy:** Secret keys and webhook secrets are masked in the admin UI and never sent to the client browser. All cardholder data is tokenized securely via Stripe.js.
- **Test Cards Reference:** Built-in test card numbers section with a direct Download Log diagnostic export.

---

## Installation

1. In the WentoCart admin, navigate to **Design → Extensions**.
2. Click **Upload Extension** and select `weblytic-wtsstripe.zip`.
3. Locate **Stripe All-in-One** in the extensions list and click **Enable**.
4. Open **Extensions → Stripe** to configure credentials.

---

## Configuration

Navigate to **Extensions → Stripe**. The interface is organized into two primary tabs:

### 1. Configuration
- **Keys:** Sandbox or Production mode and the publishable and secret keys.
- **Checkout experience:** Payment type (Redirect, Payment Element, Card Element), form appearance, checkout label and description, wallet domain registration.
- **Payment action:** Capture immediately or authorize only, and the order statuses for paid and failed payments.
- **Saved cards & subscriptions:** "Save card for next time" and showing saved cards at checkout.
- **Webhooks:** Notification URL, signing secret, and the automatic setup button.
- **Advanced:** Statement descriptor suffix, test cards and the diagnostic log.

### 2. Transactions
View all orders processed through Stripe with live KPI summaries, searchable column filters (Order #, Customer, Amount, Status, Method, Intent, Date), sortable headers, and pagination controls.

---

## Webhooks

- **Notification URL:** `/api/v1/payments/stripe/webhook`
- **Supported Events:** `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.amount_capturable_updated`, `payment_intent.canceled`, `charge.succeeded`, `charge.failed`, `charge.captured`, `charge.updated`, `charge.refunded`, `charge.refund.updated`, `charge.dispute.created`, `charge.dispute.updated`, `charge.dispute.closed`, `payment_method.detached`.

---

## Security

- **Card Data:** Customer card numbers never touch your WentoCart server; tokenization is handled securely by Stripe.js.
- **API Secrets:** The Stripe Secret Key remains strictly on the server and is never exposed in frontend scripts or DOM attributes.
- **Log Sanitization:** Extension error logs automatically redact secrets, tokens, and PANs.
