# Receivify for PrestaShop

[![CI](https://github.com/receivify/receivify-prestashop/actions/workflows/ci.yml/badge.svg)](https://github.com/receivify/receivify-prestashop/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/receivify/receivify-prestashop)](https://github.com/receivify/receivify-prestashop/releases/latest)
[![License: MIT](https://img.shields.io/badge/license-MIT-a3e635.svg)](LICENSE)

Accept Bitcoin, Ethereum, USDT, USDC and other crypto in your PrestaShop store with [Receivify](https://receivify.io).
Customers pay on a hosted checkout, the payment is checked on the blockchain, and the money is forwarded
straight to **your own wallet**, minus a 1% fee. Non-custodial, no ID checks, signed webhooks mark orders paid.

This repository is the full, readable source of the official plugin, so you can audit exactly what runs in your store.

## Requirements

- PrestaShop 1.7 or 8.x (1.6 is not supported)
- PHP 7.4 or newer
- A Receivify account (free) with an API key and webhook secret

## Install

1. Download `receivify-prestashop.zip` from the [latest release](https://github.com/receivify/receivify-prestashop/releases/latest)
   (or from [receivify.io/plugins/receivify-prestashop.zip](https://receivify.io/plugins/receivify-prestashop.zip)).
2. In the back office go to **Modules → Module Manager → Upload a module**.
3. Upload `receivify-prestashop.zip`, then click **Configure**.

## Configure

In your Receivify dashboard create an **API key** (Dashboard → API keys) and copy your **webhook secret**
(Dashboard → Webhooks), then paste both into the plugin settings. The module's webhook URL is sent with every invoice automatically, so there is nothing to paste.

## Test before going live

1. In the Receivify dashboard open **Webhooks → Send test** and check your store accepts the signed message.
2. Place one small real order at the coin's minimum (a stablecoin on a cheap network costs a few cents in fees),
   pay it from your own wallet, and watch the order move to paid when the webhook lands.

## Support

- Documentation: https://receivify.io/docs
- Integration guide: https://receivify.io/integrations/prestashop
- Help: https://receivify.io/support
- Issues with this plugin: [open an issue](https://github.com/receivify/receivify-prestashop/issues)

## Security

Please report vulnerabilities privately to **security@receivify.io** (see our
[disclosure policy](https://receivify.io/bug-bounty)). Do not open public issues for security problems.

## License

MIT. See [LICENSE](LICENSE).

---

## Detailed guide

Accept Bitcoin & crypto in PrestaShop via Receivify. Non-custodial: funds settle
to your own payout addresses; the shop only ever sees a hosted checkout URL and a
signed webhook.

Targets **PrestaShop 1.7.x and 8.x**.

## How it works

1. The customer picks **Pay with Bitcoin or crypto** at checkout. The `redirect`
   front controller calls `validateOrder()` to create the order in a custom
   **Awaiting crypto payment** state, then creates a **fiat-priced** invoice
   (`POST /api/v1/invoices` with `amount_fiat` + the order currency) using the
   reference `ps-<store token>-<id_order>`.
2. The customer is redirected to Receivify's hosted checkout and pays.
3. Receivify POSTs a **signed** webhook to
   `https://yourshop/module/receivifypayments/webhook`. The `webhook` front
   controller verifies the HMAC, de-duplicates on `(event, sequence)`, and only
   then moves the order.

All HTTP and HMAC work is the shared [PHP SDK](../php-sdk/README.md), vendored at
`lib/Receivify.php`. The module contains no HTTP client and no crypto of its own.

> The module class is `ReceivifyPayments` in the folder `receivifypayments` —
> deliberately not `Receivify`, because PrestaShop requires the module class to be
> named after its folder and that would collide with the SDK's `Receivify` class.

## Install

1. Copy the `receivifypayments/` folder into `modules/` so you have
   `modules/receivifypayments/receivifypayments.php`.
   (Or zip that folder and upload it via Modules → Module Manager → Upload.)
2. Modules → Module Manager → search **Receivify** → **Install**. This
   registers the `paymentOptions` and `displayPaymentReturn` hooks, creates the
   `receivify_event` de-duplication table, and creates the **Awaiting crypto
   payment** order state.
3. **Configure**:
   - **Receivify API URL** — e.g. `https://receivify.io`
   - **API key** — your `rcv_live_…` key (dashboard → API keys)
   - **Webhook secret** — your `whsec_…` secret
   - **Settlement coin** — must be enabled *and* settleable in Receivify admin → Assets
   - **Payment method title** — what the customer sees
4. Copy the **webhook URL** shown at the top of the configuration page into
   Receivify as a webhook endpoint. It is also sent as the per-invoice
   `callback_url`, so payments work even before an account-level endpoint exists.
5. Modules → Payment → Preferences: make sure the module is enabled for the
   currencies, countries and carriers you want.
6. In your Receivify dashboard open **Webhooks → Send test** to confirm your store accepts the signed message, then place one small real order at the coin's minimum (a stablecoin on a cheap network costs a few cents in fees) and pay it from your own wallet.

## Order-status mapping

| Receivify event | Order state |
|---|---|
| *(order placed)* | **Awaiting crypto payment (Receivify)** — custom state created on install |
| `invoice.confirming` | unchanged + private message (do **not** ship yet) |
| `invoice.paid`, `invoice.swept`, `sweep.sent` | `PS_OS_PAYMENT` (Payment accepted) |
| `invoice.partial`, `invoice.partial_expired` | unchanged + private message naming received vs expected base units |
| `invoice.expired`, `invoice.cancelled` | `PS_OS_CANCELED` |
| `invoice.failed` | `PS_OS_ERROR` |
| `test`, `forward.*`, anything unknown | 200, nothing changed |

State changes go through `OrderHistory::changeIdOrderState()` + `addWithemail()`,
so PrestaShop's own stock, invoice and customer-email logic runs normally. A
state change is skipped when the order is already in that state.

## Webhook security

- `X-Receivify-Signature: t=<unix>,v1=<hex>` where
  `v1 = HMAC-SHA256(secret, "<t>.<rawBody>")`.
- Verified against the **raw** `php://input` bytes — never re-encoded JSON — in
  constant time, with a 300-second replay window.
- A failed verification answers **401** and writes nothing.
- **Rotation:** put the new secret in *Webhook secret* and the old one in
  *Previous webhook secret*. Receivify signs with the current secret, but the
  previous one stays acceptable until its grace window closes (24h by default),
  so a receiver must accept either. Clear the previous field afterwards.

## Idempotency

- **Outbound:** `reference` and `Idempotency-Key` are both
  `ps-<store token>-<id_order>` (token in `RECEIVIFYPAY_STORE_TOKEN`, kept on
  uninstall). Both de-duplicate server-side, so a retried checkout can never
  mint a second invoice.
  The store token is random, created once per install and never changed, so two
  shops on one Receivify account (or a reinstalled shop that restarts its order
  numbers) never collide. Webhooks carrying another shop's token are
  acknowledged and ignored; bare references from older invoices still work.
- **Inbound:** every delivery is claimed in `PREFIX_receivify_event` keyed on
  `"<event>:<sequence>"` before anything is written. A retry or a manual replay
  answers `200 duplicate` and changes nothing. The table and the custom order
  state survive an uninstall on purpose.

## Notes and gotchas

- **Maintenance mode** blocks front controllers. Add your Receivify webhook
  source to the maintenance IP allowlist, or expect deliveries to fail (they are
  retried for 24 hours).
- **Friendly URLs off?** The webhook URL becomes
  `index.php?fc=module&module=receivifypayments&controller=webhook`. Always copy
  the URL the configuration page prints rather than typing one.
- Do not let a proxy strip the `X-Receivify-Signature` header.
- `logo.png` is not shipped. PrestaShop will show a placeholder in the module
  list; drop a 32×32 PNG into the module folder if you want a branded icon.
- The module ships no translation catalogues; strings are English via `$this->l()`.

## Not verified

This module has **not** been installed or run against a live PrestaShop
instance. It follows 1.7/8 conventions and every PHP file passes `php -l`, but
the following have not been exercised:

- `install()` succeeding end to end (hook registration, `OrderState` creation,
  table creation) on your PrestaShop version,
- the `HelperForm` configuration screen rendering and saving,
- the `PaymentOption` appearing at checkout with your theme,
- `validateOrder()` + the subsequent redirect in a real cart,
- the exact `OrderHistory` transitions and the emails they trigger.

PrestaShop 1.6 is **not** supported (no `PaymentOption` API). Test on staging
by sending a test webhook from the dashboard and taking one small real payment before going live.
