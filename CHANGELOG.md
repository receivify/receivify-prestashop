# Changelog

All notable changes to Receivify for PrestaShop. Versions follow [semver](https://semver.org).

## 1.4.6 (2026-12-31)

- **Security hardening:** a payment whose reference is a bare order number is ignored, because another shop on the same Receivify account could have made it. Orders paid through this plugin are not affected.

## 1.4.5 (2026-12-26)

- **Security: a paid invoice completes an order only when its price and currency cover the order's current total.** If the total went up after the invoice was made, the order is flagged for review instead.
- A webhook counts as paid only when the invoice in it is itself paid; a forwarded part payment never completes an order (bundled PHP library).

## 1.4.4 (2026-12-03)

- Fix: the payment method name on orders read `Bitcoin &amp; crypto` (HTML-escaped); it now shows "Receivify (Bitcoin & crypto)". Orders placed before keep the old text.
- Fix: dates in the Receivify payment panel include the time again on PrestaShop 8 (`Tools::displayDate()` signature change); PrestaShop 1.7 unchanged.
- Module logo (`logo.png`) added.
- Code formatted with PrestaShop's coding standard; phpstan clean-ups (no behaviour change).
- Bundled PHP library updated to Receivify PHP SDK 2.3.0 (adds payment-link and account calls; checkout and webhook code unchanged).
- Tested end to end on PrestaShop 8.2.9 / PHP 8.1 (install, checkout, signed webhooks, duplicates, bad signatures, uninstall/reinstall).

## 1.4.3

- Fee Guard (opt-in in your Receivify dashboard): a coin whose network fee is unusually high is left out of the coin picker for a while and comes back by itself.

## 1.4.2

- "Receivify payment" on the order: locked fiat total, crypto amount and network, every transaction ID with an explorer link, confirmations and status.

## 1.4.0

- After payment on the Receivify page: return to the store automatically after 0–30 seconds, or show a Back to store button only.
- Payout-address status: coins without a payout address are hidden at checkout.
- Hook `actionReceivifyPaymentStatus` after each verified webhook.

## 1.0.0

- Previous GitHub release (hosted checkout, fiat-priced invoices, signed webhooks). See the git history for details.
