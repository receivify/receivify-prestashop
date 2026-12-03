<?php

/**
 * Receivify for PrestaShop — upgrade to 1.4.1 (configure page reorganised into
 * tabs with plain-English labels; "Your Receivify account" panel).
 *
 * No setting or table changes: every Configuration key and value is kept.
 * Re-runs the missing-defaults writer, which only fills keys that are absent.
 *
 * @license MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_4_1($module)
{
    return (bool) $module->installAppearanceDefaults();
}
