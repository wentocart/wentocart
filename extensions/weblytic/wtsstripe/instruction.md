# Stripe All-in-One for WentoCart — Installation and Configuration

- **Extension:** `weblytic/wtsstripe`
- **Version:** `1.1.0`

This extension integrates Stripe card and digital payment processing into your WentoCart shop.
The shop can be at the domain root (`https://example.com/`) or in a subfolder (`https://example.com/shop/`).

---

## Requirements

- **WentoCart:** `1.0.0` or newer
- **PHP:** `8.3` or newer
- **Stripe Account:** Test mode credentials for testing, Live credentials for production
- **HTTPS:** The checkout page must be served over HTTPS (or `http://localhost` for local testing). Stripe requires a secure context.

---

## 1. Installation

1. In the WentoCart admin, open **Design → Extensions**.
2. Click **Upload Extension** and select `weblytic-wtsstripe.zip`.
3. Locate **Stripe All-in-One** in the list and click **Enable**.
4. Navigate to **Extensions → Stripe** to configure your credentials.

> **Note:** Installing the extension does not automatically show it on checkout. Turn on **"Show Stripe on checkout"** on the Checkout experience tab after saving your credentials.

---

## 2. Sandbox (Test) Credentials

Use Sandbox mode until test transactions succeed.

1. Log in to your Stripe Dashboard and toggle to **Test mode**.
2. Go to **Developers → API keys**.
3. Copy your **Publishable key** (`pk_test_...`) and **Secret key** (`sk_test_...`).
4. On the **Keys** tab of the extension in WentoCart:
   - Set **Stripe mode** to `Sandbox`.
   - Enter your **Stripe sandbox publishable key** and **Stripe sandbox secret key**.
5. Click **Save settings**. The keys will be validated and securely stored on your server.
6. The Secret Key is masked (`••••••••••••••••`) in the admin. Leave the field blank on subsequent saves to preserve the saved key.

> **Security Note:** Never share your Secret Key or place it in storefront themes or public settings.

- Test API calls use `https://api.stripe.com` with `sk_test_...`
- Live API calls use `https://api.stripe.com` with `sk_live_...`

---

## 3. Form and Checkout Settings

Open the **Checkout experience** tab:

- **Payment type:** Choose how customers complete payment:
  - **Redirect to Stripe:** Redirects the customer to Stripe's secure hosted Checkout page. You can customize the Shop name, Shop description, and checkout redirect message.
  - **Payment Element:** Embeds Stripe's modern, multi-method payment form directly on your checkout page. Customize the form layout (Tabs, Accordion) and theme (Stripe, Flat, Night).
  - **Card Element:** Classic on-page card inputs (number, expiry, CVC).
- **Checkout label:** Required for the shop's default language. Shoppers see the translation for their language when one is saved.
- **Checkout description:** Optional secondary text shown next to the payment option at checkout.

---

## 4. Payment action and order statuses

Open the **Payment action** tab to choose capture or authorize only and map your shop's order statuses:

- **Order status in case of successful payment** (default: `Processing`)
- **Order status in case of a Failed/Canceled payment** (default: `Cancelled`)

---

## 5. Webhook Setup

Open the **Webhooks** tab. Webhooks are required: they confirm delayed payments, record refunds made in Stripe,
flag disputes and keep saved cards in step.

**Automatic (recommended):** click **Set up webhook automatically**, turn on the confirmation and submit. The
extension creates the endpoint in your Stripe account for the current mode and saves its signing secret. Run it
once in Sandbox and once again after switching to Production. Your shop must be reachable over HTTPS.

**By hand:** in Stripe go to **Developers → Webhooks → Add endpoint**, paste

```text
https://your-shop-domain.com/api/v1/payments/stripe/webhook
```

select the events listed on the Webhooks tab, then paste the endpoint's **Signing secret** (`whsec_...`) into
**Webhook signing secret** and save.

---

## 5a. Saved cards and subscriptions

- Signed-in customers buying a subscription always have their payment method kept with Stripe; renewals are
  charged automatically. If the bank asks for 3-D Secure, the customer receives a link to confirm the payment.
- **Offer "Save card for next time"** and **Show saved cards at checkout** control saved cards for normal orders
  (Payment element and Redirect to Stripe; the Card element offers saving but not picking a saved card).

## 5b. Authorize only

Under **Payment action** choose **Authorize only** to hold the amount at checkout. Capture it from the order's
Payment panel before shipping. Stripe releases holds that are not captured within about 7 days. Cancelling the
order releases the hold. Subscription orders are always charged immediately.

## 5c. Apple Pay, Google Pay and Link

- Redirect to Stripe: nothing to set up.
- Payment element: enable the wallets in Stripe (**Settings → Payment methods**), then click **Register this
  domain for wallets** on the Checkout experience tab.

---

## 6. Live Payments (Production)

1. Complete a test transaction in Sandbox mode over HTTPS and verify the order is created.
2. Switch **Stripe mode** to `Production`.
3. Enter your **Live publishable key** (`pk_live_...`) and **Live secret key** (`sk_live_...`) from your live Stripe Dashboard.
4. Register the same webhook URL in your live Stripe Dashboard (or click **Set up webhook automatically** again in Production mode).
5. Click **Save settings**.

---

## 7. Refunds, Transactions, and Logs

- **Refunds:** Initiate full or partial refunds directly from the standard WentoCart Order detail page, including subscription renewals. Refunds made in the Stripe dashboard appear on the order automatically (webhook required).
- **Disputes:** When a customer disputes a payment, the order gets a note with the reason and the evidence due date. Respond in the Stripe dashboard.
- **Fees:** The Stripe fee and net amount show on the order's payment details.
- **Transactions:** Click the top-level **Transactions** tab to view all Stripe orders with KPI summaries, column filters (Order #, Customer, Amount, Status, Method, Payment Intent, Date), 1.5-second debounce, pagination, and direct order **View** buttons.
- **Download Log:** Under **Advanced**, click **Download Log** to export diagnostic logs. Sensitive API keys and card numbers are automatically redacted.

---

## 8. Test Card Numbers

Open the **Advanced** tab in the extension settings to view valid test card numbers (Visa, MasterCard, American Express, and 3-D Secure test cards). Use any future expiration date and any 3-digit CVC.
