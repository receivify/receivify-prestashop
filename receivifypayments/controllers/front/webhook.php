<?php

/**
 * Receivify for PrestaShop — signed webhook receiver.
 *
 *   https://yourshop/module/receivifypayments/webhook
 *
 * Order of operations, and none of it is negotiable:
 *   1. read the RAW body — never re-encoded JSON, or the HMAC cannot match;
 *   2. verify the signature against the CURRENT and PREVIOUS secrets, in
 *      constant time, with a 300-second replay window;
 *   3. claim (event, sequence) in the de-duplication table, because delivery is
 *      at-least-once and a manual replay re-sends the identical bytes;
 *   4. only then touch the order.
 *
 * @license MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class ReceivifyPaymentsWebhookModuleFrontController extends ModuleFrontController
{
    /** @var ReceivifyPayments */
    public $module;

    public $ssl = true;
    public $auth = false;
    public $guestAllowed = true;
    /** No template, no theme, no session work — this is a machine endpoint. */
    public $ajax = true;

    public function postProcess()
    {
        // 1. THE RAW BYTES. Deliberately the plain PHP call, not
        //    Tools::file_get_contents() — that wrapper is meant for remote URLs
        //    and can rewrite or refuse a stream.
        $raw = file_get_contents('php://input');
        if ($raw === false) {
            $raw = '';
        }
        $header = isset($_SERVER['HTTP_X_RECEIVIFY_SIGNATURE']) ? (string) $_SERVER['HTTP_X_RECEIVIFY_SIGNATURE'] : '';

        // 2. Verify before trusting anything at all.
        $event = $this->module->getClient()->readWebhook($raw, $header);
        if ($event === null) {
            PrestaShopLogger::addLog('Receivify webhook rejected: signature verification failed.', 2, null, 'Order', null, true);
            $this->respond(401, 'bad signature');

            return;
        }

        $name = Receivify::eventName($event);
        $data = Receivify::webhookData($event);
        $dedupeKey = Receivify::dedupeKey($event);          // "invoice.paid:42"
        // 0 when the reference is another shop's (see ReceivifyPayments::orderReference).
        $idOrder = isset($data['reference']) ? $this->module->orderIdFromReference($data['reference']) : 0;

        $this->module->debug('webhook ' . $dedupeKey . ' verified, order ' . $idOrder, $idOrder ?: null);

        // 3. Claim it. A repeat delivery is acknowledged and changes nothing.
        if (!$this->claimEvent($dedupeKey, $idOrder)) {
            $this->module->debug('webhook ' . $dedupeKey . ' is a duplicate, ignored', $idOrder ?: null);
            $this->respond(200, 'duplicate');

            return;
        }

        if ($idOrder > 0) {
            $order = new Order($idOrder);
            if (Validate::isLoadedObject($order)) {
                try {
                    // 1.4.2: what was paid (locked fiat, coin, txids) first, so each
                    // new transaction's note precedes the status note.
                    $class = Receivify::classifyEvent($name, $data);
                    if ($class !== 'test' && $class !== 'ignore') {
                        $this->module->recordPayment($order, $data);
                    }
                    $this->applyEvent($order, $name, $data);
                } catch (Exception $e) {
                    // Give the claim back and answer 500 so Receivify retries;
                    // acknowledging would lose a paid event to a transient error.
                    Db::getInstance()->delete('receivify_event', "event_key = '" . pSQL($dedupeKey) . "'");
                    PrestaShopLogger::addLog('Receivify: failed to apply ' . $dedupeKey . ', will retry: ' . $e->getMessage(), 3, null, 'Order', $idOrder, true);
                    $this->respond(500, 'retry');

                    return;
                }
            }
        }

        // 4. Any 2xx marks the delivery delivered; anything else is retried for
        //    up to 24 hours.
        $this->respond(200, 'ok');
    }

    /**
     * Apply one verified event: a private note always, and the order state the
     * merchant mapped to this event (module settings, "Order status mapping";
     * the defaults are the 1.2 behaviour). A paid, shipped or delivered order
     * is never moved — see ReceivifyPayments::canMoveOrder().
     */
    private function applyEvent(Order $order, $name, array $data)
    {
        $invoiceId = isset($data['id']) ? $data['id'] : '';
        // A "paid" event only counts when data.status is paid/swept (defence in depth).
        $class = Receivify::classifyEvent($name, $data);
        if ($class === 'partial_forwarded') {
            // invoice.partial_forwarded: a part payment was forwarded. The
            // invoice is NOT paid — a private note only, the state stays.
            $this->note($order, 'Receivify: a part payment was forwarded ('
                . (isset($data['amount_received']) ? $data['amount_received'] : '?') . ' of '
                . (isset($data['amount_expected']) ? $data['amount_expected'] : '?')
                . ' base units). The order is NOT paid. Needs a human.');

            return;
        }
        $events = [
            'paid' => 'paid',
            'confirming' => 'confirming',
            'underpaid' => 'partial',
            'underpaid_expired' => 'partial',
            'expired' => 'expired',
            'cancelled' => 'cancelled',
            'failed' => 'failed',
        ];
        if (!isset($events[$class])) {
            // 'test'   — POST /api/v1/webhooks/test. Acknowledge, change nothing.
            // 'ignore' — forward.* and any event name added after this module was
            //            written. Receivers MUST ignore names they do not know.
            $this->module->debug('webhook ' . $name . ' acknowledged, nothing to do', (int) $order->id);

            return;
        }
        $event = $events[$class];
        if ($event === 'paid') {
            // 1.4.5: the invoice must cover the order as it is NOW. The total can
            // change after an invoice was made, and the earlier link stays payable.
            $currency = new Currency((int) $order->id_currency);
            $problem = Receivify::paidProblem($data, $order->total_paid, (string) $currency->iso_code);
            if ($problem !== '' && $this->module->canMoveOrder($order)) {
                $review = (int) $this->module->mappedState('partial');
                if ($review && $name === 'invoice.paid') {
                    $this->setState($order, $review);
                }
                $this->note($order, 'Receivify: invoice ' . $invoiceId . ' was paid, but it does not cover this order ('
                    . $problem . '). Do not ship. Needs manual review.');
                Hook::exec('actionReceivifyPaymentStatus', [
                    'order' => $order, 'status' => 'review', 'event' => $name, 'data' => $data,
                ]);

                return;
            }
        }

        switch ($event) {
            case 'paid':
                $note = 'Receivify: payment confirmed on-chain (' . $name . '). Invoice ' . $invoiceId . '.';
                break;
            case 'confirming':
                // Seen on-chain but NOT final. Do not release goods.
                $note = 'Receivify: payment detected, awaiting confirmations. Do not ship yet.';
                break;
            case 'partial':
                $note = 'Receivify: under-payment — received '
                    . (isset($data['amount_received']) ? $data['amount_received'] : '?') . ' of '
                    . (isset($data['amount_expected']) ? $data['amount_expected'] : '?')
                    . ' base units. Needs a human.';
                break;
            case 'failed':
                $note = 'Receivify: settlement failed. Needs review.';
                break;
            default:
                $note = 'Receivify: invoice ' . $name . ' without payment.';
        }

        $target = (int) $this->module->mappedState($event);
        if ($target && $this->module->canMoveOrder($order)) {
            $this->setState($order, $target);
            $this->module->debug('webhook ' . $name . ': order state -> ' . $target, (int) $order->id);
        } elseif ($target) {
            // invoice.paid, invoice.swept and sweep.sent are three events for ONE
            // payment, and a late expiry must not undo a payment: leave it.
            $this->module->debug('webhook ' . $name . ': order already paid/shipped, state left alone', (int) $order->id);
        } else {
            $this->module->debug('webhook ' . $name . ': mapped to "no status change", note only', (int) $order->id);
        }
        $this->note($order, $note);

        // Server-side hook (1.6.0): a module registered on
        // actionReceivifyPaymentStatus gets the order after it was updated.
        // status: paid, review (paid, but not enough for this order), confirming,
        // partial, expired, cancelled, failed.
        Hook::exec('actionReceivifyPaymentStatus', [
            'order' => $order, 'status' => $event, 'event' => $name, 'data' => $data,
        ]);
    }

    /** Move the order, unless it is already there. */
    private function setState(Order $order, $idState)
    {
        if (!$idState || (int) $order->getCurrentState() === (int) $idState) {
            return;
        }
        $history = new OrderHistory();
        $history->id_order = (int) $order->id;
        $history->changeIdOrderState((int) $idState, (int) $order->id, true);
        $history->addWithemail(true);
    }

    private function note(Order $order, $text)
    {
        try {
            $message = new Message();
            $message->id_order = (int) $order->id;
            $message->private = true;
            $message->message = Tools::substr(strip_tags($text), 0, 1200);
            $message->add();
        } catch (Exception $e) {
            // A note is a nicety; never let it fail the delivery.
        }
    }

    /**
     * Insert the event key, or report that it is a repeat.
     *
     * @return bool true when this request owns the event
     */
    private function claimEvent($dedupeKey, $idOrder)
    {
        $db = Db::getInstance();
        $key = pSQL($dedupeKey);

        $existing = $db->getValue(
            'SELECT `event_key` FROM `' . _DB_PREFIX_ . "receivify_event` WHERE `event_key` = '" . $key . "'"
        );
        if ($existing) {
            return false;
        }

        $inserted = $db->execute(
            'INSERT INTO `' . _DB_PREFIX_ . 'receivify_event` (`event_key`, `id_order`, `date_add`) VALUES '
            . "('" . $key . "', " . (int) $idOrder . ', NOW())'
        );
        if (!$inserted) {
            // Either a concurrent delivery won the primary-key race — this one
            // IS a duplicate — or the table is missing and the module needs
            // reinstalling. Refuse to act rather than risk acting twice.
            PrestaShopLogger::addLog('Receivify webhook de-duplication failed for ' . $dedupeKey, 2, null, 'Order', (int) $idOrder, true);

            return false;
        }

        return true;
    }

    private function respond($status, $body)
    {
        header('Content-Type: text/plain; charset=utf-8', true, (int) $status);
        echo $body;
        exit;
    }
}
