<?php

/**
 * Receivify for PrestaShop — upgrade to 1.3.0 (coin categories, checkout
 * appearance, order status mapping, debug logging, test connection).
 *
 * Writes the new appearance defaults only where a key is missing, so the
 * checkout looks exactly as before. The status mapping needs nothing: an
 * unset mapping means the 1.2 behaviour. Makes sure the media hook (which now
 * also loads the picker's search script) is registered.
 *
 * @license MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_3_0($module)
{
    $module->installAppearanceDefaults();
    if (!$module->isRegisteredInHook('actionFrontControllerSetMedia')) {
        return (bool) $module->registerHook('actionFrontControllerSetMedia');
    }

    return true;
}
