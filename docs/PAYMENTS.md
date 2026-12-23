# Taking payments (merchant guide)

Every WentoCart shop comes with **Stripe** and **PayPal** installed. Add your keys and they appear at
checkout. You can also add them while installing (Admin Account step → *Take payments right away*).

## Stripe

1. **Admin → Payment methods → Stripe → Set up.**
2. Pick **Sandbox** to test, paste your test keys (`pk_test_…`, `sk_test_…`) from Stripe → Developers → API keys.
   Switch to **Production** with `pk_live_…` / `sk_live_…` when you go live.
3. **Webhooks:** click **Set up webhook automatically** once per mode. Your shop must be on a public HTTPS
   address. (On a local computer use the Stripe CLI to forward events to `/api/v1/payments/stripe/webhook`.)
4. **Checkout experience:** hosted Stripe page, on-page Payment Element, or Card Element.
5. **Wallets:** Apple Pay, Google Pay and Link work on the hosted page with no setup. For the on-page form,
   turn the wallets on in Stripe and click **Register this domain for wallets**. If Stripe asks for the
   Apple Pay domain file, paste it on **Admin → Payment methods → Apple Pay domain file**.

Test card: `4242 4242 4242 4242`, any future date, any CVC. Card that asks for 3-D Secure: `4000 0027 6000 3184`.

## PayPal

1. **Admin → Payment methods → PayPal → Set up.**
2. Create a REST app on the PayPal developer dashboard (Sandbox and Live) and paste the **Client ID** and **Secret**.
3. **Checkout style:** *Redirect* (default) or *Smart Buttons* (PayPal, Pay Later, Venmo and card buttons on
   your checkout page). Pay Later messages on product and cart pages are optional.
4. **Webhooks:** click **Create webhook automatically** (needs public HTTPS).
5. **Subscriptions:** ask PayPal to enable **Vaulting** on your business account. Card fields on your page
   need **advanced card payments** approved by PayPal.

## Subscriptions and saved payment methods

- When a signed-in customer buys a subscription, their card (Stripe) or PayPal account (PayPal Vault) is saved.
- Renewals are charged automatically on the renewal date.
  - If the bank asks the customer to confirm (3-D Secure), they get an email with a link to confirm.
  - If PayPal holds a renewal for review, the subscription stays active; if PayPal later declines it, the
    normal retry and "please pay" emails start from the original date.
  - With no usable saved method, the customer is emailed a payment link instead.
- Customers manage saved methods in **My account → Payment methods** (set default, remove).
- You see them on the customer page in the admin. To always send payment links instead of charging saved
  methods, turn off the `payments.charge_saved_methods` setting.

## Refunds

Open the order → **Refund**:
- **Refund an amount:** any amount up to what is left. Partial refunds can be repeated.
- **Refund products:** pick items and quantities (restocks them).

Refunds go back through Stripe or PayPal. Refunds you make in the Stripe or PayPal dashboard also show on the
order (when webhooks are set up). A refund larger than what is left is refused.

## Authorize now, capture later

Set **Payment action → Authorize only** in Stripe or PayPal settings. Orders are then created as
**Authorized**: the money is held, not taken, and nothing counts as paid yet (no paid email, gift cards,
seller payouts or subscription start).
- Ship-ready? Open the order → **Capture payment**.
- Not shipping? **Void** releases the hold. Cancelling the order also releases it.
- Holds expire (Stripe about 7 days, PayPal honours 3 days and allows capture up to 29). The order shows the expiry.

Subscription orders are always charged in full straight away.

## Disputes, fees and payouts

The order's payment panel shows the provider fee and the net amount, the amount refunded at the provider and
a red banner when the customer opens a dispute. The order status is never changed automatically by a dispute.

## Going live checklist

- Production keys saved and a real test order paid and refunded.
- Webhooks created in production mode.
- Shop on HTTPS with its own domain.
- For subscriptions on PayPal: Vaulting enabled.
