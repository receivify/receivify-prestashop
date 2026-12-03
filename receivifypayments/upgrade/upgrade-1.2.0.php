<?php

/**
 * Receivify for PrestaShop — upgrade to 1.2.0 (multi-coin checkout picker).
 *
 * Keeps the old single "Settlement coin" as the fixed coin (mode "fixed"), so
 * the shop's checkout does not change on upgrade, pre-ticks the default accepted
 * coins, and registers the hook that loads the picker's stylesheet.
 *
 * @license MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_2_0($module)
{
    $module->migrateCoinSettings();

    return (bool) $module->registerHook('actionFrontControllerSetMedia');
}
