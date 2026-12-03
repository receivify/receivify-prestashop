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

- Website: https://receivify.io
- Documentation: https://receivify.io/docs
- Terms of service: https://receivify.io/terms
- Integration guide: https://receivify.io/integrations/prestashop
- Help: https://receivify.io/support
- Issues with this plugin: [open an issue](https://github.com/receivify/receivify-prestashop/issues)

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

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

1. The customer picks **Pay with Bitcoin or crypto** at checkout and chooses a
   coin and network from the accepted coins (see *Coins* below). The `redirect`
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
   registers the `paymentOptions`, `displayPaymentReturn` and `actionFrontControllerSetMedia` (picker stylesheet) hooks, creates the
   `receivify_event` de-duplication table, and creates the **Awaiting crypto
   payment** order state.
3. **Configure** — one form in tabs; the single **Save all settings** button
   saves every tab, and switching tabs never loses what you typed. A refused
   value keeps its previous value and the error names the tab (e.g.
   "Checkout: …"); everything else is still saved.
   - **Connection** — *Your Receivify account* (read-only, from
     `GET /api/v1/account`, cached 5 minutes, **Refresh** link; plan and fee,
     features, payouts, failing webhooks, 30-day activity, dashboard links;
     hidden if the call fails), *Your webhook address*, **API key**
     (`rcv_live_…`), **Webhook secret** (`whsec_…`), **Save and test
     connection**, *Payout addresses* (accepted coins hidden at checkout for
     lack of a payout address). Under *More options*: **Receivify address**
     (API URL, default `https://receivify.io`), **Old webhook secret** and
     **Remove the old webhook secret** (for a rotation). Blank key/secret
     fields keep the saved values; they are never echoed back into the page.
   - **Coins** — **How customers pick a coin** (*Customer picks*, default, or
     *Always use one coin*), **Coins you accept** (default: BTC, LTC, ETH, USDT
     on Tron, USDT on Ethereum, USDC on Base, SOL; grouped by category with
     **All / None**, a search box and a "N of M selected" count), **The one
     coin** (only with *Always use one coin*).
   - **Checkout** — **Payment method name**, *Where customers pay* (always
     Receivify's hosted page), **After the customer has paid** (back
     automatically / button only), **Wait before going back** (0–30 seconds,
     default 3).
   - **Appearance** — **Coin list style** (*grid*, *list*, *dropdown*),
     **Show logos next to coins**, **Show network icons**, **Sort coins into
     groups** (off by default), **Highlight colour** (`#rrggbb`, emitted as
     `--receivify-accent`); under *More options*, **Custom CSS** (printed with
     the picker only; `<` is removed).
   - **Order handling** — the order-status mapping (see below).
   - **Advanced** — **Write a debug log** (off by default; Advanced Parameters
     → Logs, never a key, secret or signature).
   - **Save and test connection** saves, then calls `GET /api/v1/settings`
     with the saved key (account email, display currency, fee), the public
     `GET /api/v1/assets` (coins settleable now, and any ticked coin that is
     not), and checks both webhook secrets look like `whsec_…`.
4. Copy the **webhook address** shown in the Connection tab into
   Receivify as a webhook endpoint. It is also sent as the per-invoice
   `callback_url`, so payments work even before an account-level endpoint exists.
5. Modules → Payment → Preferences: make sure the module is enabled for the
   currencies, countries and carriers you want.
6. In your Receivify dashboard open **Webhooks → Send test** to confirm your store accepts the signed message, then place one small real order at the coin's minimum (a stablecoin on a cheap network costs a few cents in fees) and pay it from your own wallet.

## Coins

The checkout shows a radio-card picker under the payment option: each accepted
coin with its official logo, a small network badge (USDT with a Tron or an
Ethereum badge), its symbol and network. Real radios in a fieldset with a
legend, so it works with the keyboard and screen readers, and the grid wraps to
two columns on a phone. The checkout's own **Place order** button submits it.

- **Bundled logos.** Every logo ships inside the module (`views/assets/coins/`,
  `views/assets/chains/`), so the shop never loads an image from Receivify — no
  third-party request at checkout, and it works offline.
- **One generated list.** `lib/coins.php` (and `lib/coins.json`) is written by
  the Receivify repo's `scripts/build-plugin-assets.mjs` from the platform's real
  ticker list, filtered to the (asset, chain) pairs `POST /api/v1/invoices`
  accepts. Do not edit it by hand; rebuild the module zip instead.
- **Validated server-side.** The `redirect` controller re-checks the posted
  `receivify_coin` against the coins you enabled (or uses the fixed coin) before
  any order is created; anything else sends the customer back to choose again.
- **Categories and search.** With *Group coins by category* on, the picker
  shows a heading per category (popular coins first, never listed twice). A
  search box appears whenever more than 8 coins are shown (grid and list
  layouts); it filters by symbol, name, network and ticker
  (`views/assets/receivify-picker.js`, loaded on the checkout page only).
  *Compact dropdown* is a `<select>`, with `<optgroup>`s when grouped.
- **Restyle** with CSS variables in your theme, e.g.
  `.receivify-coins { --receivify-accent: #0a7cff; --receivify-radius: 4px; --receivify-coin-columns: 2; }`
  (all variables are listed at the top of `views/assets/receivify-coins.css`).

**Upgrading to 1.3.** `upgrade/upgrade-1.3.0.php` writes the new appearance
defaults (grid, logos and badges on, no grouping) and leaves the status mapping
unset, which means the 1.2 states below — the checkout and order flow are
unchanged until you change a setting.

**Upgrading from 1.1.** `upgrade/upgrade-1.2.0.php` runs automatically: your old
*Settlement coin* becomes the *Fixed coin* with mode *One fixed coin*, so your
checkout is unchanged until you switch to *Customer chooses*. The default coins
are pre-ticked for when you do.

## 1.4.3: Fee Guard

If you switch on **Fee Guard** in your Receivify dashboard (Settings, off by default), a coin whose network fee is unusually high is left out of the coin picker for a while and comes back by itself. The plugin reads it from the same assets answer it already uses for payout readiness (`fee_guard.hidden`): no extra request. If every coin would be hidden the full list stays, a fixed coin is never filtered, and a coin that was on the page when a customer opened it can still be paid. An older Receivify server, or an answer older than 15 minutes, changes nothing.

## 1.4.2: payment details on the order

Every order paid with Receivify carries a **Receivify payment** panel:

- **Order total (locked)** — the invoice's own fiat amount and currency, fixed
  when the invoice was created. Never a live conversion.
- **Crypto amount** — amount, symbol and network, e.g. *25.123 USDC on Base*,
  and what was received (with its value at that same locked rate).
- **Transactions** — every incoming payment (partial payments and top-ups add
  more), shortened for display with a **Copy** button and a link to the block
  explorer Receivify returns for that chain (`payments[].explorer_url`; only
  `http`/`https` links are ever printed). Confirmations per transaction.
- **Status**, **paid time**, and an honest **Underpaid: … short** /
  **Overpaid: … extra** line when the amount does not match.

The details are stored on the order from the signed webhook (which now carries
`asset`, `chain`, `decimals`, the locked fiat and `payments[]`), so the order
pages make no API call. Later webhooks refresh them (more confirmations, extra
payments). Repeated webhooks change nothing and add no note: each new
transaction gets exactly one order note, with its explorer link. A webhook from
an older Receivify without `payments` costs one read of the public status
endpoint instead.

Where it appears: the admin order page (`displayAdminOrderMain` on
PrestaShop 1.7.7+, `displayAdminOrder` on 1.7.0–1.7.6), the customer's
**Order history → Details** page (`displayOrderDetail`) and the order
confirmation page (`displayPaymentReturn`). Stored in the
`receivify_payment` table (one row per order); the upgrade to 1.4.2 creates
it and registers the hooks. Transaction notes are private order messages.
Strings are translatable under *International → Translations → Installed
modules → Receivify*.

## 1.4.0: return delay and payout addresses

- **After payment on the Receivify page** (module configuration → Checkout tab, "After the customer has paid"): *Return to my store
  automatically* after a delay of 0–30 seconds (default 3, what the hosted page
  always did), or *Show a Back to store button only*. Sent on invoice create as
  `return_redirect_seconds` (0 for the button), validated as a whole number and
  clamped to 0–30.
- **Payout addresses.** Receivify refuses to invoice a coin whose network has
  no active payout address (409 `payout_address_missing`). Coins without one are left out of the checkout picker and refused by the redirect controller (`offeredCoins()`); with none ready the payment option is not shown. The
  readiness is read from the authenticated `GET /api/v1/assets`
  (`payout_ready`) through `ReceivifyPayoutGate` in the bundled SDK: cached for
  5 minutes; if Receivify is unreachable the last known state is kept for up to
  an hour, then no coin is offered (fail safe). An invoice still refused with
  `payout_address_missing` sends the customer back with "This coin isn't
  available right now, please choose another" and re-reads the state.
  Payout addresses can only be changed in the Receivify dashboard, never from
  the store: the API key lives on the store server and must not be able to
  redirect funds.
- **On-site payment page designs** are a WooCommerce (and plain-php) feature:
  this module always uses Receivify's hosted checkout, so it has no on-site
  page to design.

### Test
1. Set *Wait before going back* to 10, pay a small order: the hosted paid screen counts
   down 10 s and returns to the store. Choose *Back to store button only*: no
   countdown, just the button. Type 45: it is saved as 30 (or refused).
2. Remove the payout address of one accepted coin's network in the Receivify
   dashboard: within 5 minutes that coin disappears from the checkout picker.
   Remove them all: the payment method is hidden at checkout. Set them again:
   it comes back within 5 minutes.

## Order-status mapping

Each event's state is configurable in the **Order handling** tab. The table
shows the defaults (the 1.2 behaviour). *Payment received* only offers paid
states; every other event only offers unpaid, unshipped states or *No status
change (add a note only)*, so a mapping can never mark an order paid before the
money is final. **A paid, shipped or delivered order is never moved by a
webhook** — a late expiry, a replayed event or a `failed` after payment only
adds a note (1.2 moved a paid order to `PS_OS_ERROR` on `invoice.failed`).

| Receivify event | Default order state |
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

## Server-side hook (1.6.0)

Payment happens on Receivify's hosted page, so there is no on-site live status.
After each verified webhook updates the order, the module runs
`Hook::exec('actionReceivifyPaymentStatus', ['order' => Order, 'status' =>
'paid|confirming|partial|expired|cancelled|failed', 'event' => 'invoice.paid',
'data' => invoice])`. Register your module on `actionReceivifyPaymentStatus`
and implement `hookActionReceivifyPaymentStatus($params)`.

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

## Not ported from the WooCommerce plugin

Kept out on purpose, to stay conventional for PrestaShop: text/background
colours, border radius, font scale, light/dark theme, button label, on-site
checkout (PrestaShop always redirects to the hosted page), stock timing,
min/max totals (use PrestaShop's payment restrictions), sending a test webhook
(use the Receivify dashboard), a webhook health readout, sandbox/testnet mode,
settings export/import and coin full names in the picker.

## Not verified

This module has **not** been installed or run against a live PrestaShop
instance. It follows 1.7/8 conventions and every PHP file passes `php -l`, but
the following have not been exercised:

- `install()` succeeding end to end (hook registration, `OrderState` creation,
  table creation) on your PrestaShop version,
- the `HelperForm` configuration screen rendering and saving,
- the `PaymentOption` appearing at checkout with your theme,
- `validateOrder()` + the subsequent redirect in a real cart,
- the exact `OrderHistory` transitions and the emails they trigger,
- the 1.3 settings screens (grouped coin grid, colour picker, status mapping
  selects, Test connection) — edited without PHP available and checked only by
  `scripts/check-php-balance.mjs`.

PrestaShop 1.6 is **not** supported (no `PaymentOption` API). Test on staging
by sending a test webhook from the dashboard and taking one small real payment before going live.
