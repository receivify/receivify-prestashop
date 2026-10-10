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
            array(),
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

            $reference = $this->module->orderReference($idOrder);
            $invoice = $this->module->getClient()->createInvoice(
                array(
                    'amount_fiat' => $amount,
                    'currency' => $currency->iso_code,
                    'asset' => Configuration::get(ReceivifyPayments::CFG_ASSET) ?: 'btc',
                    'reference' => $reference,
                    'callback_url' => $this->module->getWebhookUrl(),
                    'metadata' => array(
                        'id_order' => $idOrder,
                        'order_reference' => $order->reference,
                        'source' => 'prestashop',
                    ),
                ),
                // Retrying this create can never mint a second invoice: the key
                // AND the `reference` both de-duplicate server-side.
                array('idempotency_key' => $reference)
            );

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

            $this->errors[] = $this->module->l('The crypto payment could not be started. Please try again or choose another payment method.', 'redirect');
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true, null, array('step' => 3)));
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
            $message->private = 1;
            $message->message = Tools::substr(strip_tags($text), 0, 1200);
            $message->add();
        } catch (Exception $e) {
            // A note is a nicety; never let it break the payment flow.
        }
    }
}
