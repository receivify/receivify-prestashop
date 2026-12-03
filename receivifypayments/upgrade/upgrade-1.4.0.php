<?php

/**
 * Receivify for PrestaShop — upgrade to 1.4.0 ("After payment on the Receivify
 * page": return automatically after N seconds, or a Back to store button only).
 *
 * Writes the new defaults (automatic, 3 seconds: what the hosted page already
 * did) only where a key is missing.
 *
 * @license MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_4_0($module)
{
    return (bool) $module->installAppearanceDefaults();
}
