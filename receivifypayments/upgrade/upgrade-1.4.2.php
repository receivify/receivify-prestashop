<?php

/**
 * Receivify for PrestaShop — upgrade to 1.4.2 ("Receivify payment" on the
 * order: the locked fiat total, the coin and network, every transaction with
 * its explorer link, confirmations and paid time).
 *
 * Creates the `receivify_payment` table the details are kept in and registers
 * the order-view hooks (admin order page, customer order detail). No setting
 * changes.
 *
 * @license MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_4_2($module)
{
    return (bool) $module->installPaymentDetails();
}
