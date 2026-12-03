<?php

/**
 * Receivify for PrestaShop — checkout redirect.
 *
 * Creates the PrestaShop order in "Awaiting crypto payment", then the Receivify
 * invoice, then sends the customer to the hosted checkout.
 *
 * The order is created FIRST so that the invoice `reference` is a real order id
 * — that is how the webhook finds its way back. If invoice creation fails the
 * order is left in the awaiting state with an explanatory message rather than
 * being silently deleted, so a merchant can see what happened.
 *
 * @license MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class ReceivifyPaymentsRedirectModuleFrontController extends ModuleFrontController
{
    /** @var ReceivifyPayments */
    public $module;

    public $ssl = true;

    public function postProcess()
    {
        $cart = $this->context->cart;

        if (!$this->isValidOrder($cart)) {
            Tools::redirect('index.php?controller=order&step=1');

            return;
        }

        $customer = new Customer($cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            Tools::redirect('index.php?controller=order&step=1');

            return;
        }

        // WHICH COIN, checked server-side BEFORE an order exists: the fixed coin,
        // or the picker's `receivify_coin`, which must be one the owner enabled.
        // A forged or stale value never reaches validateOrder() or the API.
        $enabled = $this->module->offeredCoins();   // enabled AND with an active payout address
        $ticker = $this->module->isChooseMode()
            ? strtolower(trim((string) Tools::getValue('receivify_coin', count($enabled) === 1 ? $enabled[0] : '')))
            : $this->module->fixedCoin();
        if (!in_array($ticker, $enabled, true)) {
            $this->module->debug('checkout refused coin "' . Tools::substr($ticker, 0, 40) . '" (not enabled)');
            $this->errors[] = $this->module->l('Please choose one of the listed coins to pay with.', 'redirect');
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true, null, ['step' => 3]));

            return;
        }
        $coins = ReceivifyPayments::coins();
        $coin = ['asset' => $coins[$ticker]['asset'], 'chain' => $coins[$ticker]['chain']];

        $currency = new Currency((int) $cart->id_currency);
        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);

        // Create the order in the awaiting state. validateOrder() also empties
        // the cart and reserves stock, exactly as any redirect gateway does.
        $this->module->validateOrder(
            (int) $cart->id,
            $this->module->getAwaitingStateId(),
            $total,
            $this->module->displayName,
            null,
            [],
            (int) $currency->id,
            false,
            $customer->secure_key
        );

        $idOrder = (int) $this->module->currentOrder;
        $order = new Order($idOrder);

        try {
            // Money as a STRING with the shop's decimal precision — never a float
            // on the wire.
            $amount = number_format($total, 2, '.', '');

            $client = $this->module->getClient();   // also loads the SDK
            $params = [
                'amount_fiat' => $amount,
                'currency' => $currency->iso_code,
                'asset' => $coin['asset'],
                'callback_url' => $this->module->getWebhookUrl(),
                // Back to the shop from the hosted checkout (https only).
                'return_url' => $this->context->link->getPageLink('order-confirmation', true, null, [
                    'id_cart' => (int) $cart->id,
                    'id_module' => (int) $this->module->id,
                    'id_order' => $idOrder,
                    'key' => $customer->secure_key,
                ]),
                'cancel_url' => $this->context->link->getPageLink('order', true, null, ['step' => 3]),
                // Hosted paid screen: seconds before it returns to return_url (0 = button only).
                'return_redirect_seconds' => (int) $this->module->returnRedirectSeconds(),
                'metadata' => [
                    'id_order' => $idOrder,
                    'order_reference' => $order->reference,
                    'source' => 'prestashop',
                    'coin' => $ticker,
                ],
            ];
            if ($coin['chain'] !== null) {
                $params['chain'] = $coin['chain'];
            }
            foreach (['return_url', 'cancel_url'] as $k) {
                if (strpos($params[$k], 'https://') !== 0) {
                    unset($params[$k]);   // a plain-http dev shop: Receivify accepts https only
                }
            }
            // `ps-<token>-<id_order>[-a<n>]`. createOrderInvoice reuses a still-open
            // invoice (double-submit safe) and moves to a fresh attempt when the
            // previous one expired, instead of replaying the dead invoice.
            $invoice = $client->createOrderInvoice($params, 'ps', $this->module->getStoreToken(), (string) $idOrder);

            $this->module->debug('invoice ' . (isset($invoice['id']) ? $invoice['id'] : '?') . ' for ' . $ticker . ', status ' . (isset($invoice['status']) ? $invoice['status'] : '?'), $idOrder);
            // 1.4.2: the locked fiat price and the coin, on the order from the start
            // (and the current attempt's invoice id, for the webhook).
            if (!empty($invoice['id'])) {
                $this->module->startPaymentDetails($idOrder, $invoice);
            }

            if (empty($invoice['checkout_url'])) {
                throw new Exception('Receivify returned no checkout_url.');
            }

            $this->addPrivateMessage(
                $idOrder,
                'Receivify invoice ' . (isset($invoice['id']) ? $invoice['id'] : '?')
                . ' created. Awaiting payment of ' . (isset($invoice['amount_expected']) ? $invoice['amount_expected'] : '?')
                . ' base units to ' . (isset($invoice['address']) ? $invoice['address'] : '?') . '.'
            );

            Tools::redirect($invoice['checkout_url']);
        } catch (Exception $e) {
            $detail = ($e instanceof ReceivifyApiError)
                ? '[' . $e->getErrorCode() . '] ' . $e->getDetail()
                : $e->getMessage();

            PrestaShopLogger::addLog('Receivify createInvoice failed: ' . $detail, 3, null, 'Order', $idOrder, true);
            $this->addPrivateMessage($idOrder, 'Receivify invoice could not be created: ' . $detail);

            if ($e instanceof ReceivifyApiError && $e->getErrorCode() === 'payout_address_missing') {
                // That coin has no payout address (the cached readiness was stale): re-read it next time.
                $this->module->payoutGate()->invalidate();
                $this->errors[] = $this->module->l('This coin is not available right now, please choose another.', 'redirect');
                $this->redirectWithNotifications($this->context->link->getPageLink('order', true, null, ['step' => 3]));

                return;
            }

            $this->errors[] = $this->module->l('The crypto payment could not be started. Please try again or choose another payment method.', 'redirect');
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true, null, ['step' => 3]));
        }
    }

    private function isValidOrder($cart)
    {
        if (!$cart || $cart->id_customer == 0 || $cart->id_address_delivery == 0 || $cart->id_address_invoice == 0) {
            return false;
        }
        if (!$this->module->active) {
            return false;
        }
        // The module must still be an offered payment option for this cart.
        foreach (Module::getPaymentModules() as $module) {
            if ($module['name'] == $this->module->name) {
                return true;
            }
        }

        return false;
    }

    private function addPrivateMessage($idOrder, $text)
    {
        try {
            $message = new Message();
            $message->id_order = (int) $idOrder;
            $message->private = true;
            $message->message = Tools::substr(strip_tags($text), 0, 1200);
            $message->add();
        } catch (Exception $e) {
            // A note is a nicety; never let it break the payment flow.
        }
    }
}
