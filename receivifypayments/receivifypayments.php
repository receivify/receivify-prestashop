<?php

/**
 * Receivify for PrestaShop — main module class.
 *
 * Accept Bitcoin & crypto. Non-custodial: funds settle to your own payout
 * addresses; the shop only ever sees a hosted checkout URL and a signed webhook.
 *
 * The module is deliberately thin. All HTTP and HMAC work is done by the shared
 * PHP SDK vendored at lib/Receivify.php — the module class registers the payment
 * option and owns configuration; the two front controllers do the work.
 *
 * @author    Receivify
 * @license   MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class ReceivifyPayments extends PaymentModule
{
    /** Configuration keys owned by this module. */
    public const CFG_API_URL = 'RECEIVIFYPAY_API_URL';
    public const CFG_API_KEY = 'RECEIVIFYPAY_API_KEY';
    public const CFG_SECRET = 'RECEIVIFYPAY_WEBHOOK_SECRET';
    public const CFG_SECRET_PREV = 'RECEIVIFYPAY_WEBHOOK_SECRET_PREV';
    /** The FIXED coin (a Receivify ticker). Before 1.2.0 the only coin setting ("Settlement coin"). */
    public const CFG_ASSET = 'RECEIVIFYPAY_ASSET';
    /** 'choose' (customer picks from CFG_COINS at checkout) or 'fixed' (CFG_ASSET only). */
    public const CFG_COIN_MODE = 'RECEIVIFYPAY_COIN_MODE';
    /** Accepted coins, comma-separated Receivify tickers (`btc,usdt_tron,usdc_base`). */
    public const CFG_COINS = 'RECEIVIFYPAY_COINS';
    /** Enabled on a fresh install, and the fallback when nothing is ticked. */
    public const DEFAULT_COINS = 'btc,ltc,eth,usdt_tron,usdt,usdc_base,sol';
    public const CFG_TITLE = 'RECEIVIFYPAY_TITLE';
    public const CFG_OS_AWAITING = 'RECEIVIFYPAY_OS_AWAITING';
    /* 1.3.0: checkout appearance, status mapping, debug logging. */
    /** '1' = group the checkout picker by coin category. Default off (one flat grid, as before). */
    public const CFG_GROUP = 'RECEIVIFYPAY_GROUP_PICKER';
    /** Picker layout: 'grid' (default), 'list' or 'compact' (a dropdown). */
    public const CFG_LAYOUT = 'RECEIVIFYPAY_LAYOUT';
    public const CFG_SHOW_LOGOS = 'RECEIVIFYPAY_SHOW_LOGOS';
    public const CFG_SHOW_BADGES = 'RECEIVIFYPAY_SHOW_BADGES';
    /** '#rrggbb' or '' for the stylesheet's default. Emitted as --receivify-accent. */
    public const CFG_ACCENT = 'RECEIVIFYPAY_ACCENT';
    /** Extra CSS printed with the picker. "<" is stripped so it can never leave its <style> tag. */
    public const CFG_CUSTOM_CSS = 'RECEIVIFYPAY_CUSTOM_CSS';
    /** '1' = write debug lines to the PrestaShop log (Advanced Parameters > Logs). Never secrets. */
    public const CFG_DEBUG = 'RECEIVIFYPAY_DEBUG';
    /** Status mapping: one key per event, e.g. RECEIVIFYPAY_OS_MAP_PAID. 0 = no status change (note only). */
    public const CFG_OS_MAP = 'RECEIVIFYPAY_OS_MAP_';
    /** The picker's search box appears above this many coins. */
    public const SEARCH_THRESHOLD = 8;
    /** Per-install token that makes invoice references unique to this shop. Survives uninstall on purpose. */
    public const CFG_STORE_TOKEN = 'RECEIVIFYPAY_STORE_TOKEN';
    /* 1.4.0: what Receivify's hosted page does after payment. */
    /** 'auto' (count down, then back to the shop) or 'button' (a "Back to store" button only). */
    public const CFG_RETURN_MODE = 'RECEIVIFYPAY_RETURN_MODE';
    /** Seconds of that countdown, 0-30 (default 3). */
    public const CFG_RETURN_DELAY = 'RECEIVIFYPAY_RETURN_DELAY';
    /** Payout-address readiness cache (JSON, no secrets) for ReceivifyPayoutGate. */
    public const CFG_PAYOUT_STATE = 'RECEIVIFYPAY_PAYOUT_STATE';
    /* 1.4.1: cached GET /api/v1/account for the "Your Receivify account" panel (JSON, no secrets). */
    public const CFG_ACCOUNT_CACHE = 'RECEIVIFYPAY_ACCOUNT_CACHE';

    public function __construct()
    {
        $this->name = 'receivifypayments';
        $this->tab = 'payments_gateways';
        $this->version = '1.4.4';
        $this->author = 'Receivify';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->controllers = ['redirect', 'webhook'];
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->ps_versions_compliancy = ['min' => '1.7.0.0', 'max' => _PS_VERSION_];

        parent::__construct();

        // l() returns HTML-escaped text (&amp;). The display name is also stored as the
        // order's payment method and PrestaShop escapes it again on output, so keep it plain.
        $this->displayName = html_entity_decode($this->l('Receivify (Bitcoin & crypto)'), ENT_QUOTES, 'UTF-8');
        $this->description = $this->l('Accept Bitcoin and crypto with fiat pricing. Non-custodial, hosted checkout, signed webhooks.');
        $this->confirmUninstall = $this->l('Uninstall Receivify? Your API key and webhook secret will be removed from this shop.');
    }

    /* ------------------------------------------------------------- install */

    public function install()
    {
        return parent::install()
            && $this->registerHook('paymentOptions')
            && $this->registerHook('displayPaymentReturn')
            && $this->registerHook('actionFrontControllerSetMedia')
            && $this->installEventTable()
            && $this->installPaymentDetails()
            && $this->installOrderState()
            && $this->installDefaults();
    }

    public function uninstall()
    {
        foreach ([
            self::CFG_API_URL, self::CFG_API_KEY, self::CFG_SECRET,
            self::CFG_SECRET_PREV, self::CFG_ASSET, self::CFG_TITLE,
            self::CFG_COIN_MODE, self::CFG_COINS,
            self::CFG_GROUP, self::CFG_LAYOUT, self::CFG_SHOW_LOGOS, self::CFG_SHOW_BADGES,
            self::CFG_ACCENT, self::CFG_CUSTOM_CSS, self::CFG_DEBUG,
            self::CFG_RETURN_MODE, self::CFG_RETURN_DELAY, self::CFG_PAYOUT_STATE,
            self::CFG_ACCOUNT_CACHE,
        ] as $key) {
            Configuration::deleteByName($key);
        }
        foreach (self::statusEvents() as $event) {
            Configuration::deleteByName(self::CFG_OS_MAP . strtoupper($event));
        }

        // The order state, the event table and CFG_STORE_TOKEN are deliberately KEPT:
        //  - pending orders' invoices carry the store token in their reference,
        //    and a new token would make their webhooks look like another shop's;
        //  - historical orders still reference the state;
        //  - dropping the event table would let already-applied webhooks apply
        //    again after a reinstall.
        return parent::uninstall();
    }

    private function installDefaults()
    {
        Configuration::updateValue(self::CFG_API_URL, 'https://receivify.io');
        Configuration::updateValue(self::CFG_ASSET, 'btc');
        Configuration::updateValue(self::CFG_COIN_MODE, 'choose');
        Configuration::updateValue(self::CFG_COINS, self::DEFAULT_COINS);
        Configuration::updateValue(self::CFG_TITLE, $this->l('Pay with Bitcoin or crypto'));
        $this->installAppearanceDefaults();

        return true;
    }

    /**
     * Defaults for the 1.3.0 settings, written only when a key is missing, so
     * the checkout looks exactly as before. Also run by upgrade/upgrade-1.3.0.php.
     * The status mapping needs no defaults: an unset key means "as before".
     */
    public function installAppearanceDefaults()
    {
        $defaults = [
            self::CFG_GROUP => '0',
            self::CFG_LAYOUT => 'grid',
            self::CFG_SHOW_LOGOS => '1',
            self::CFG_SHOW_BADGES => '1',
            self::CFG_ACCENT => '',
            self::CFG_CUSTOM_CSS => '',
            self::CFG_DEBUG => '0',
            self::CFG_RETURN_MODE => 'auto',
            self::CFG_RETURN_DELAY => '3',
        ];
        foreach ($defaults as $key => $value) {
            if (Configuration::get($key) === false) {
                Configuration::updateValue($key, $value);
            }
        }

        return true;
    }

    /** Webhook de-duplication. `event_key` is "<event>:<sequence>". */
    private function installEventTable()
    {
        return (bool) Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'receivify_event` ('
            . '`event_key` VARCHAR(191) NOT NULL,'
            . '`id_order` INT(11) UNSIGNED NOT NULL DEFAULT 0,'
            . '`date_add` DATETIME NOT NULL,'
            . 'PRIMARY KEY (`event_key`)'
            . ') ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4;'
        );
    }

    /** "Awaiting crypto payment" — the state an order sits in until a webhook lands. */
    private function installOrderState()
    {
        $existing = (int) Configuration::get(self::CFG_OS_AWAITING);
        if ($existing) {
            $state = new OrderState($existing);
            if (Validate::isLoadedObject($state)) {
                return true;
            }
        }

        $state = new OrderState();
        $state->name = [];
        foreach (Language::getLanguages(false) as $language) {
            $state->name[(int) $language['id_lang']] = 'Awaiting crypto payment (Receivify)';
        }
        $state->send_email = false;
        $state->color = '#F7931A';
        $state->hidden = false;
        $state->delivery = false;
        $state->logable = false;   // not a paid state
        $state->invoice = false;
        $state->paid = false;
        $state->unremovable = false;
        $state->module_name = $this->name;

        if (!$state->add()) {
            return false;
        }
        Configuration::updateValue(self::CFG_OS_AWAITING, (int) $state->id);

        return true;
    }

    /* ------------------------------------------------------- configuration */

    /**
     * The configure page: ONE HelperForm split into tabs, so a single Save
     * button saves every tab and switching tabs never loses what was typed.
     * "Save and test connection" (Connection tab) saves first, then tests.
     */
    public function getContent()
    {
        $this->migrateCoinSettings();
        $output = '';

        $test = Tools::isSubmit('submitReceivifyTest');
        if ($test || Tools::isSubmit('submit' . $this->name)) {
            // POSTed to this AdminModules page, so PrestaShop has already checked
            // the employee's session and the page token before we get here.
            $errors = $this->postProcess();
            foreach ($errors as $error) {
                $output .= $this->displayError($error);
            }
            $output .= $this->displayConfirmation($errors
                ? $this->l('Your other settings were saved.')
                : $this->l('Settings saved.'));
            if ($test) {
                try {
                    $this->payoutGate()->invalidate();   // re-read payout readiness now
                } catch (Exception $e) {
                    // The test below reports connection problems.
                }
                $output .= $this->renderConnectionTest();
            }
        }

        return $output . $this->renderForm();
    }

    /** Tab key => title, in display order. Also used to prefix error messages. */
    private function formTabs()
    {
        return [
            'connection' => $this->l('Connection'),
            'coins' => $this->l('Coins'),
            'checkout' => $this->l('Checkout'),
            'appearance' => $this->l('Appearance'),
            'orders' => $this->l('Order handling'),
            'advanced' => $this->l('Advanced'),
        ];
    }

    /** "Checkout: <message>" — tells the merchant which tab to look at. */
    private function tabError($tab, $message)
    {
        $tabs = $this->formTabs();

        return (isset($tabs[$tab]) ? $tabs[$tab] . ': ' : '') . $message;
    }

    /**
     * Save every posted setting. A value that fails its check is not saved
     * (the previous one is kept) and an error says how to fix it; every other
     * setting is still saved. Returns the error messages (plain text).
     */
    private function postProcess()
    {
        $errors = [];

        /* Connection */
        $apiUrl = trim((string) Tools::getValue(self::CFG_API_URL));
        if ($apiUrl === '' || !Validate::isAbsoluteUrl($apiUrl)) {
            $errors[] = $this->tabError('connection', $this->l('The Receivify address must be a full web address, like https://receivify.io. The previous address was kept.'));
        } else {
            Configuration::updateValue(self::CFG_API_URL, rtrim($apiUrl, '/'));
        }
        // Key and secrets are password fields, never re-filled: blank = keep the saved value.
        $apiKey = trim((string) Tools::getValue(self::CFG_API_KEY));
        if ($apiKey !== '') {
            Configuration::updateValue(self::CFG_API_KEY, $apiKey);
        } elseif (!Configuration::get(self::CFG_API_KEY)) {
            $errors[] = $this->tabError('connection', $this->l('Paste your API key (it starts with rcv_live_). You find it in your Receivify dashboard under API keys. Until then the payment method is hidden at checkout.'));
        }
        $secret = trim((string) Tools::getValue(self::CFG_SECRET));
        if ($secret !== '') {
            Configuration::updateValue(self::CFG_SECRET, $secret);
        }
        // The previous secret is cleared with its own switch once a rotation's grace window is over.
        $previous = trim((string) Tools::getValue(self::CFG_SECRET_PREV));
        if (Tools::getValue('RECEIVIFYPAY_CLEAR_PREV')) {
            Configuration::updateValue(self::CFG_SECRET_PREV, '');
        } elseif ($previous !== '') {
            Configuration::updateValue(self::CFG_SECRET_PREV, $previous);
        }

        /* Coins */
        $coins = self::coins();
        $fixed = (string) Tools::getValue(self::CFG_ASSET);
        Configuration::updateValue(self::CFG_ASSET, isset($coins[$fixed]) ? $fixed : 'btc');
        $mode = Tools::getValue(self::CFG_COIN_MODE) === 'fixed' ? 'fixed' : 'choose';
        Configuration::updateValue(self::CFG_COIN_MODE, $mode);
        // Only real tickers; nothing ticked = the defaults (an empty picker sells nothing).
        $ticked = Tools::getValue(self::CFG_COINS);
        $list = $this->sanitizeCoins(is_array($ticked) ? $ticked : []);
        if (!$list && $mode === 'choose') {
            $errors[] = $this->tabError('coins', $this->l('No coin was ticked, so the default coins (BTC, LTC, ETH, USDT, USDC, SOL) were switched on. Tick at least one coin you want to accept.'));
        }
        Configuration::updateValue(self::CFG_COINS, implode(',', $list ? $list : explode(',', self::DEFAULT_COINS)));

        /* Checkout */
        $title = trim((string) Tools::getValue(self::CFG_TITLE));
        Configuration::updateValue(self::CFG_TITLE, $title !== '' ? $title : $this->l('Pay with Bitcoin or crypto'));
        Configuration::updateValue(self::CFG_RETURN_MODE, Tools::getValue(self::CFG_RETURN_MODE) === 'button' ? 'button' : 'auto');
        $delay = trim((string) Tools::getValue(self::CFG_RETURN_DELAY));
        if ($delay !== '' && !ctype_digit($delay)) {
            $errors[] = $this->tabError('checkout', $this->l('"Wait before going back" must be a whole number from 0 to 30, like 3. The previous value was kept.'));
        } else {
            Configuration::updateValue(self::CFG_RETURN_DELAY, (string) self::clampDelay($delay));
        }

        /* Appearance */
        $layout = (string) Tools::getValue(self::CFG_LAYOUT);
        Configuration::updateValue(self::CFG_LAYOUT, in_array($layout, ['grid', 'list', 'compact'], true) ? $layout : 'grid');
        Configuration::updateValue(self::CFG_GROUP, Tools::getValue(self::CFG_GROUP) ? '1' : '0');
        Configuration::updateValue(self::CFG_SHOW_LOGOS, Tools::getValue(self::CFG_SHOW_LOGOS) ? '1' : '0');
        Configuration::updateValue(self::CFG_SHOW_BADGES, Tools::getValue(self::CFG_SHOW_BADGES) ? '1' : '0');
        $accent = trim((string) Tools::getValue(self::CFG_ACCENT));
        if ($accent === '' || preg_match('/^#[0-9a-fA-F]{6}$/', $accent)) {
            Configuration::updateValue(self::CFG_ACCENT, Tools::strtolower($accent));
        } else {
            $errors[] = $this->tabError('appearance', $this->l('The highlight colour must be a # followed by 6 letters or digits, like #0a7cff, or empty for the default. The previous colour was kept.'));
        }
        Configuration::updateValue(self::CFG_CUSTOM_CSS, self::cleanCss((string) Tools::getValue(self::CFG_CUSTOM_CSS)));

        /* Order handling */
        foreach (self::statusEvents() as $event) {
            $key = self::CFG_OS_MAP . strtoupper($event);
            $value = (int) Tools::getValue($key);
            $allowed = [];
            foreach ($this->statusOptions($event) as $option) {
                $allowed[] = (int) $option['id'];
            }
            if (in_array($value, $allowed, true)) {
                Configuration::updateValue($key, (string) $value);
            } else {
                $errors[] = $this->tabError('orders', sprintf($this->l('That order status cannot be used for "%s". Pick one from the list. The previous choice was kept.'), $this->statusEventLabel($event)));
            }
        }

        /* Advanced */
        Configuration::updateValue(self::CFG_DEBUG, Tools::getValue(self::CFG_DEBUG) ? '1' : '0');

        return $errors;
    }

    private function renderForm()
    {
        $h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
        $assets = [];
        foreach (self::coins() as $ticker => $c) {
            $assets[] = ['id' => $ticker, 'name' => $c['label']];
        }
        $keySaved = (bool) Configuration::get(self::CFG_API_KEY);
        $secretSaved = (bool) Configuration::get(self::CFG_SECRET);
        $prevSaved = (bool) Configuration::get(self::CFG_SECRET_PREV);

        $inputs = [];

        /* ---- Connection ---- */
        $account = $this->renderAccountPanel();
        if ($account !== '') {
            $inputs[] = [
                'type' => 'html',
                'tab' => 'connection',
                'label' => $this->l('Your Receivify account'),
                'name' => 'rcv_account',
                'html_content' => $account,
            ];
        }
        $inputs[] = [
            'type' => 'html',
            'tab' => 'connection',
            'label' => $this->l('Your webhook address'),
            'name' => 'rcv_webhook_url',
            'html_content' => '<input type="text" class="form-control" readonly onclick="this.select()" value="' . $h($this->getWebhookUrl()) . '">'
                . '<p class="help-block">' . $h($this->l('Copy this into your Receivify dashboard under Webhooks. Receivify uses it to tell your shop when an order is paid.')) . '</p>',
        ];
        $inputs[] = [
            'type' => 'password',
            'tab' => 'connection',
            'label' => $this->l('API key'),
            'name' => self::CFG_API_KEY,
            'required' => !$keySaved,
            'desc' => ($keySaved ? $this->l('A key is saved. Leave blank to keep it.') . ' ' : '')
                . $this->l('From your Receivify dashboard, under API keys. Starts with rcv_live_. It stays on your server and is never shown to customers.'),
        ];
        $inputs[] = [
            'type' => 'password',
            'tab' => 'connection',
            'label' => $this->l('Webhook secret'),
            'name' => self::CFG_SECRET,
            'desc' => ($secretSaved ? $this->l('A secret is saved. Leave blank to keep it.') . ' ' : '')
                . $this->l('From your Receivify dashboard, under Webhooks. Starts with whsec_. Without it, orders are never marked as paid.'),
        ];
        $inputs[] = [
            'type' => 'html',
            'tab' => 'connection',
            'label' => $this->l('Check the connection'),
            'name' => 'rcv_test',
            'html_content' => '<button type="submit" name="submitReceivifyTest" value="1" class="btn btn-default"><i class="icon-plug"></i> ' . $h($this->l('Save and test connection')) . '</button>'
                . '<p class="help-block">' . $h($this->l('Saves all tabs, then checks your API key, the coins Receivify can accept right now, and your webhook secret.')) . '</p>',
        ];
        $inputs[] = [
            'type' => 'html',
            'tab' => 'connection',
            'label' => $this->l('Payout addresses'),
            'name' => 'rcv_payout_status',
            'html_content' => $this->renderPayoutStatus(),
        ];
        $inputs[] = $this->moreOptions('connection', 'rcv_more_connection');
        $inputs[] = [
            'type' => 'text',
            'tab' => 'connection',
            'label' => $this->l('Receivify address'),
            'name' => self::CFG_API_URL,
            'required' => true,
            'desc' => $this->l('Only change this if you were given a different server address. Default: https://receivify.io'),
        ];
        $inputs[] = [
            'type' => 'password',
            'tab' => 'connection',
            'label' => $this->l('Old webhook secret'),
            'name' => self::CFG_SECRET_PREV,
            'desc' => ($prevSaved ? $this->l('An old secret is saved. Leave blank to keep it.') . ' ' : '')
                . $this->l('Only when you have just made a new webhook secret: paste the old one here so payments already in progress still go through. Receivify accepts it for 24 hours, then remove it below.'),
        ];
        $inputs[] = $this->switchInput('connection', 'RECEIVIFYPAY_CLEAR_PREV', $this->l('Remove the old webhook secret'), $this->l('Turn on and save to delete the old secret once the 24 hours are over. Default: off.'));

        /* ---- Coins ---- */
        $inputs[] = $this->radioInput('coins', self::CFG_COIN_MODE, $this->l('How customers pick a coin'), [
            'choose' => $this->l('Customer picks from the coins ticked below (recommended)'),
            'fixed' => $this->l('Always use one coin (no choice shown)'),
        ], $this->l('Default: customer picks.'));
        $inputs[] = [
            'type' => 'html',
            'tab' => 'coins',
            'label' => $this->l('Coins you accept'),
            'name' => self::CFG_COINS,
            'html_content' => $this->renderCoinGrid(),
            'desc' => $this->l('Tick each coin on the network you want, e.g. USDT on Tron. Each one also needs a payout address in your Receivify dashboard, or it is hidden at checkout.'),
        ];
        $inputs[] = [
            'type' => 'select',
            'tab' => 'coins',
            'label' => $this->l('The one coin'),
            'name' => self::CFG_ASSET,
            'options' => ['query' => $assets, 'id' => 'id', 'name' => 'name'],
            'desc' => $this->l('Only used with "Always use one coin". Default: Bitcoin.'),
        ];

        /* ---- Checkout ---- */
        $inputs[] = [
            'type' => 'text',
            'tab' => 'checkout',
            'label' => $this->l('Payment method name'),
            'name' => self::CFG_TITLE,
            'desc' => $this->l('What customers see in the list of payment methods. Default: Pay with Bitcoin or crypto.'),
        ];
        $inputs[] = [
            'type' => 'html',
            'tab' => 'checkout',
            'label' => $this->l('Where customers pay'),
            'name' => 'rcv_where_pay',
            'html_content' => '<p class="form-control-static">' . $h($this->l('On Receivify\'s secure payment page. After "Place order" the customer is sent there to pay, then comes back to your shop.')) . '</p>',
        ];
        $inputs[] = $this->radioInput('checkout', self::CFG_RETURN_MODE, $this->l('After the customer has paid'), [
            'auto' => $this->l('Send them back to my shop automatically'),
            'button' => $this->l('Show a "Back to store" button only'),
        ], $this->l('What the payment page does once the payment is received. Default: send them back automatically.'));
        $inputs[] = [
            'type' => 'text',
            'tab' => 'checkout',
            'label' => $this->l('Wait before going back'),
            'name' => self::CFG_RETURN_DELAY,
            'class' => 'fixed-width-sm',
            'suffix' => $this->l('seconds'),
            'desc' => $this->l('How long the "Payment received" screen shows before returning to your shop. 0 to 30; 0 shows the button only. Default: 3 seconds.'),
        ];

        /* ---- Appearance ---- */
        $inputs[] = $this->radioInput('appearance', self::CFG_LAYOUT, $this->l('Coin list style'), [
            'grid' => $this->l('Cards in a grid'),
            'list' => $this->l('A list, one coin per row'),
            'compact' => $this->l('A dropdown menu (takes the least space)'),
        ], $this->l('How the coins look under the payment method at checkout. Default: cards in a grid.'));
        $inputs[] = $this->switchInput('appearance', self::CFG_SHOW_LOGOS, $this->l('Show logos next to coins'), $this->l('The coin\'s logo, e.g. the orange Bitcoin "B". Default: on.'));
        $inputs[] = $this->switchInput('appearance', self::CFG_SHOW_BADGES, $this->l('Show network icons'), $this->l('A small icon on each token showing its network, e.g. the Tron icon on USDT. Default: on.'));
        $inputs[] = $this->switchInput('appearance', self::CFG_GROUP, $this->l('Sort coins into groups'), $this->l('Adds headings such as Popular and Stablecoins. Default: off. A search box appears on its own when more than 8 coins are shown.'));
        $inputs[] = [
            'type' => 'color',
            'tab' => 'appearance',
            'label' => $this->l('Highlight colour'),
            'name' => self::CFG_ACCENT,
            'desc' => $this->l('The border around the coin the customer selected. Example: #0a7cff. Leave empty for the default blue.'),
        ];
        $inputs[] = $this->moreOptions('appearance', 'rcv_more_appearance');
        $inputs[] = [
            'type' => 'textarea',
            'tab' => 'appearance',
            'label' => $this->l('Custom CSS'),
            'name' => self::CFG_CUSTOM_CSS,
            'rows' => 6,
            'desc' => $this->l('For web designers. Added to the coin list only; style .receivify-coins and what is inside it. The character "<" is removed. Default: empty.'),
        ];

        /* ---- Order handling ---- */
        $inputs[] = [
            'type' => 'html',
            'tab' => 'orders',
            'name' => 'rcv_orders_intro',
            'html_content' => '<p class="form-control-static">' . $h($this->l('The order status to set at each step of a payment. A paid, shipped or delivered order is never moved back. A new order starts as "Awaiting crypto payment (Receivify)".')) . '</p>',
        ];
        foreach (self::statusEvents() as $event) {
            $default = $this->defaultState($event);
            $inputs[] = [
                'type' => 'select',
                'tab' => 'orders',
                'label' => $this->statusEventLabel($event),
                'name' => self::CFG_OS_MAP . strtoupper($event),
                'options' => ['query' => $this->statusOptions($event), 'id' => 'id', 'name' => 'name'],
                'desc' => $this->statusEventDesc($event) . ' ' . sprintf($this->l('Default: %s.'), $this->stateName($default)),
            ];
        }
        $inputs[] = [
            'type' => 'html',
            'tab' => 'orders',
            'name' => 'rcv_orders_more',
            'html_content' => '<p class="help-block">' . $h($this->l('Which currencies, countries and carriers can use this payment method is set in PrestaShop under Payment > Preferences.')) . '</p>',
        ];

        /* ---- Advanced ---- */
        $inputs[] = $this->switchInput('advanced', self::CFG_DEBUG, $this->l('Write a debug log'), $this->l('Records each payment step under Advanced Parameters > Logs, to help find a problem. Never records keys or secrets. Default: off; leave it off in normal use.'));

        $form = [
            'form' => [
                'legend' => ['title' => $this->l('Receivify settings'), 'icon' => 'icon-cogs'],
                'tabs' => $this->formTabs(),
                'input' => $inputs,
                'submit' => ['title' => $this->l('Save all settings')],
            ],
        ];

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->submit_action = 'submit' . $this->name;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->tpl_vars = [
            'fields_value' => [
                self::CFG_API_URL => Configuration::get(self::CFG_API_URL),
                // Never echo a key or secret back into the page: blank = keep the saved value.
                self::CFG_API_KEY => '',
                self::CFG_SECRET => '',
                self::CFG_SECRET_PREV => '',
                self::CFG_ASSET => $this->fixedCoin(),
                self::CFG_COIN_MODE => $this->isChooseMode() ? 'choose' : 'fixed',
                self::CFG_COINS => Configuration::get(self::CFG_COINS),
                self::CFG_TITLE => Configuration::get(self::CFG_TITLE),
                self::CFG_LAYOUT => $this->layout(),
                self::CFG_GROUP => (int) $this->flag(self::CFG_GROUP, false),
                self::CFG_SHOW_LOGOS => (int) $this->flag(self::CFG_SHOW_LOGOS, true),
                self::CFG_SHOW_BADGES => (int) $this->flag(self::CFG_SHOW_BADGES, true),
                self::CFG_ACCENT => $this->accent(),
                self::CFG_CUSTOM_CSS => (string) Configuration::get(self::CFG_CUSTOM_CSS),
                self::CFG_DEBUG => (int) $this->flag(self::CFG_DEBUG, false),
                self::CFG_RETURN_MODE => Configuration::get(self::CFG_RETURN_MODE) === 'button' ? 'button' : 'auto',
                self::CFG_RETURN_DELAY => (string) self::clampDelay(Configuration::get(self::CFG_RETURN_DELAY)),
                'RECEIVIFYPAY_CLEAR_PREV' => 0,
                // Display-only rows (no stored value).
                'rcv_account' => '',
                'rcv_webhook_url' => '',
                'rcv_test' => '',
                'rcv_payout_status' => '',
                'rcv_more_connection' => '',
                'rcv_where_pay' => '',
                'rcv_more_appearance' => '',
                'rcv_orders_intro' => '',
                'rcv_orders_more' => '',
            ],
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];

        foreach (self::statusEvents() as $event) {
            $helper->tpl_vars['fields_value'][self::CFG_OS_MAP . strtoupper($event)] = $this->mappedState($event);
        }

        return $helper->generateForm([$form]);
    }

    /**
     * Which accepted coins can be paid right now. Receivify refuses a coin
     * whose network has no payout address, so the checkout hides it; this
     * says which ones, so the merchant knows what to fix (in the dashboard).
     */
    private function renderPayoutStatus()
    {
        $h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
        if (!Configuration::get(self::CFG_API_KEY) || !Configuration::get(self::CFG_API_URL)) {
            return '<p class="form-control-static">' . $h($this->l('Save your API key to see which coins are ready to be paid.')) . '</p>';
        }
        try {
            $ready = $this->payoutGate()->readySymbols();
        } catch (Exception $e) {
            return '<p class="form-control-static text-warning">' . $h($this->l('Could not check right now. Try "Save and test connection".')) . '</p>';
        }
        if ($ready === null) {
            return '<p class="form-control-static">' . $h($this->l('All coins you accept are offered at checkout.')) . '</p>';
        }
        $coins = self::coins();
        $enabled = $this->enabledCoins();
        $missing = [];
        foreach ($enabled as $ticker) {
            if (!in_array(Tools::strtolower((string) $coins[$ticker]['asset']), $ready, true)) {
                $missing[] = $coins[$ticker]['label'];
            }
        }
        if (!$missing) {
            return '<p class="form-control-static text-success">' . $h(sprintf($this->l('Ready: all %d coins you accept have a payout address.'), count($enabled))) . '</p>';
        }

        return '<p class="form-control-static text-warning">' . $h(sprintf($this->l('Hidden at checkout until you add a payout address for them in your Receivify dashboard: %s.'), implode(', ', $missing))) . '</p>'
            . '<p class="help-block">' . $h($this->l('Payout addresses can only be changed in the Receivify dashboard, never from your shop. Changes show here within 5 minutes.')) . '</p>';
    }

    /**
     * GET /api/v1/account with the saved key, cached 5 minutes per API URL +
     * key. Returns the decoded body, or null on any problem (fail soft).
     */
    private function accountSummary($refresh)
    {
        $apiUrl = rtrim((string) Configuration::get(self::CFG_API_URL), '/');
        $apiKey = (string) Configuration::get(self::CFG_API_KEY);
        if ($apiUrl === '' || $apiKey === '') {
            return null;
        }
        $fp = md5($apiUrl . '|' . $apiKey);
        $cache = json_decode((string) Configuration::get(self::CFG_ACCOUNT_CACHE), true);
        if (!$refresh && is_array($cache) && isset($cache['fp'], $cache['t']) && $cache['fp'] === $fp && time() - (int) $cache['t'] < 300) {
            return isset($cache['body']) && is_array($cache['body']) ? $cache['body'] : null;
        }
        $res = $this->httpJson($apiUrl . '/api/v1/account', $apiKey);
        $body = ($res['status'] === 200 && is_array($res['body'])) ? $res['body'] : null;
        // Failures are cached too, so a missing endpoint is not called on every page view.
        Configuration::updateValue(self::CFG_ACCOUNT_CACHE, json_encode(['fp' => $fp, 't' => time(), 'body' => $body]));

        return $body;
    }

    /** The read-only "Your Receivify account" panel. Empty string when there is nothing to show. */
    private function renderAccountPanel()
    {
        $a = $this->accountSummary(Tools::getValue('receivify_refresh_account') || Tools::isSubmit('submitReceivifyTest'));
        if (!is_array($a)) {
            return '';
        }
        $h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
        $get = function ($arr, $key) { return is_array($arr) && isset($arr[$key]) ? $arr[$key] : null; };
        $money = function ($v) { return '$' . number_format((float) $v, 0); };
        $pct = function ($bps) { return rtrim(rtrim(number_format(((float) $bps) / 100, 2, '.', ''), '0'), '.') . '%'; };
        $rows = [];

        $plan = $get($a, 'plan');
        $fees = $get($a, 'fees');
        $line = [];
        if ($get($fees, 'fee_bps') !== null) {
            $line[] = sprintf($this->l('%s fee'), $pct($get($fees, 'fee_bps')));
        }
        $tier = $get($fees, 'tier_name') ?: $get($plan, 'name');
        if ($tier) {
            $line[] = (string) $tier;
        }
        $text = implode(' · ', $line);
        $next = $get($fees, 'next_tier');
        if (is_array($next) && $get($next, 'remaining_usd') !== null && $get($next, 'fee_bps') !== null) {
            $text .= '. ' . sprintf($this->l('%s more this month for %s'), $money($get($next, 'remaining_usd')), $pct($get($next, 'fee_bps')));
        }
        if ($text !== '') {
            $rows[] = [$this->l('Plan'), $h($text)];
        }

        $features = $get($a, 'features');
        if (is_array($features)) {
            foreach ($features as $key => $f) {
                if (!is_array($f)) {
                    continue;
                }
                $name = ucfirst(str_replace('_', ' ', (string) $key));
                $rows[] = [$name, !empty($f['unlocked'])
                    ? '<span class="text-success">' . $h($this->l('Unlocked')) . '</span>'
                    : '<span class="text-muted">' . $h($this->l('Locked')) . '</span>' . ($get($f, 'how_to_unlock') ? ' — ' . $h($get($f, 'how_to_unlock')) : '')];
            }
        }

        $payouts = $get($a, 'payouts');
        if (is_array($payouts)) {
            $ready = is_array($get($payouts, 'ready_networks')) ? $get($payouts, 'ready_networks') : [];
            $missing = is_array($get($payouts, 'missing_networks')) ? $get($payouts, 'missing_networks') : [];
            $held = is_array($get($payouts, 'held')) ? count($get($payouts, 'held')) : 0;
            $t = sprintf($this->l('%d networks ready'), count($ready));
            if ($missing) {
                $t .= ' · ' . sprintf($this->l('missing: %s'), implode(', ', array_map('strval', $missing)));
            }
            if ($held) {
                $t .= ' · ' . sprintf($this->l('%d payments held'), $held);
            }
            $rows[] = [$this->l('Payouts'), $h($t)];
        }

        $hooks = $get($a, 'webhooks');
        if (is_array($hooks) && !empty($hooks['failing'])) {
            $rows[] = [$this->l('Webhooks'), '<span class="text-danger">' . $h(sprintf($this->l('Failing: %d failed deliveries in 24 hours. Orders may not be marked paid. Check the webhook address above.'), (int) $get($hooks, 'failures_24h'))) . '</span>'];
        }

        $act = $get($a, 'activity');
        if (is_array($act)) {
            $rows[] = [$this->l('Last 30 days'), $h(sprintf($this->l('%d payments, %s'), (int) $get($act, 'payments_30d'), $money($get($act, 'volume_30d_usd'))))];
        }

        $links = [];
        $names = ['dashboard' => $this->l('Dashboard'), 'payouts' => $this->l('Payout addresses'), 'billing' => $this->l('Billing'), 'customer_emails' => $this->l('Customer emails'), 'webhooks' => $this->l('Webhooks')];
        $l = $get($a, 'links');
        foreach ($names as $key => $label) {
            $url = (string) $get($l, $key);
            if ($url !== '' && preg_match('#^https?://#i', $url)) {
                $links[] = '<a href="' . $h($url) . '" target="_blank" rel="noopener noreferrer">' . $h($label) . '</a>';
            }
        }

        $acct = $get($a, 'account');
        $html = '<div class="well well-sm" style="margin:0">';
        if ($get($acct, 'email_masked')) {
            $html .= '<strong>' . $h($get($acct, 'email_masked')) . '</strong>'
                . (isset($acct['email_verified']) && !$acct['email_verified'] ? ' <span class="text-warning">(' . $h($this->l('email not verified')) . ')</span>' : '');
        }
        $refresh = AdminController::$currentIndex . '&configure=' . $this->name . '&token=' . Tools::getAdminTokenLite('AdminModules') . '&receivify_refresh_account=1';
        $html .= ' <a href="' . $h($refresh) . '" class="pull-right">' . $h($this->l('Refresh')) . '</a>';
        $html .= '<table class="table table-condensed" style="margin:6px 0 0;background:transparent">';
        foreach ($rows as $r) {
            $html .= '<tr><td style="width:35%">' . $h($r[0]) . '</td><td>' . $r[1] . '</td></tr>';
        }
        $html .= '</table>' . ($links ? '<p style="margin:6px 0 0">' . implode(' · ', $links) . '</p>' : '') . '</div>';

        return $html;
    }

    /** A small "More options" heading that separates common from rare settings in a tab. */
    private function moreOptions($tab, $name)
    {
        return [
            'type' => 'html',
            'tab' => $tab,
            'name' => $name,
            'html_content' => '<h4 style="margin:18px 0 0;padding-top:12px;border-top:1px solid #e5e5e5;color:#6c868e;font-size:13px;text-transform:uppercase">'
                . htmlspecialchars($this->l('More options'), ENT_QUOTES, 'UTF-8') . '</h4>',
        ];
    }

    /**
     * The accepted-coins checkbox grid, grouped by category: a heading per
     * group with "All" / "None" buttons, a search box and a count of the coins
     * ticked. Each coin shows its logo and network badge (bundled files).
     * The inline script only helps with ticking; the saved value is still the
     * plain checkbox list, validated on save.
     */
    private function renderCoinGrid()
    {
        $h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
        $on = $this->enabledCoins(true);
        $base = $this->_path . 'views/assets/';
        $html = '<style>'
            . '.rcv-coins{max-width:980px;border:0;margin:0;padding:0}'
            . '.rcv-coins .rcv-tools{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin:0 0 10px}'
            . '.rcv-coins .rcv-tools input{max-width:280px}'
            . '.rcv-coins .rcv-group{margin:0 0 14px}'
            . '.rcv-coins .rcv-group h4{display:flex;align-items:center;gap:8px;margin:0 0 6px;font-size:13px;font-weight:600}'
            . '.rcv-coins .rcv-group h4 button{font-size:11px;padding:1px 6px}'
            . '.rcv-coins .rcv-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:6px}'
            . '.rcv-coins label{display:flex;align-items:center;gap:8px;padding:6px 8px;border:1px solid #dcdcde;border-radius:6px;background:#fff;cursor:pointer;font-weight:normal;margin:0}'
            . '.rcv-coins label[hidden],.rcv-coins .rcv-group[hidden]{display:none}'
            . '.rcv-coins .rcv-ic{position:relative;flex:none;width:24px;height:24px}'
            . '.rcv-coins .rcv-ic img{width:24px;height:24px;border-radius:50%;display:block}'
            . '.rcv-coins .rcv-ic img.rcv-b{position:absolute;right:-3px;bottom:-3px;width:12px;height:12px;background:#fff;box-shadow:0 0 0 1.5px #fff}'
            . '.rcv-coins small{display:block;color:#6c868e}'
            . '</style><fieldset class="rcv-coins" id="rcv-coins"><legend class="sr-only">' . $h($this->l('Accepted coins')) . '</legend>'
            . '<div class="rcv-tools"><input type="search" class="form-control" id="rcv-coin-search" placeholder="' . $h($this->l('Search coins or networks')) . '" aria-label="' . $h($this->l('Search coins or networks')) . '">'
            . '<span id="rcv-coin-count" aria-live="polite"></span></div>';
        foreach ($this->groupCoins(array_keys(self::coins())) as $group) {
            $html .= '<div class="rcv-group" data-rcv-group><h4>' . $h($group['label'])
                . ' <button type="button" class="btn btn-default btn-xs" data-rcv-all="1">' . $h($this->l('All')) . '</button>'
                . '<button type="button" class="btn btn-default btn-xs" data-rcv-all="0">' . $h($this->l('None')) . '</button></h4><div class="rcv-grid">';
            foreach ($group['coins'] as $ticker) {
                $c = self::coins()[$ticker];
                $search = Tools::strtolower($c['symbol'] . ' ' . $c['name'] . ' ' . $c['network_label'] . ' ' . $ticker);
                $html .= '<label data-rcv-search="' . $h($search) . '"><input type="checkbox" name="' . self::CFG_COINS . '[]" value="' . $h($ticker) . '"'
                    . (in_array($ticker, $on, true) ? ' checked' : '') . '>'
                    . '<span class="rcv-ic" aria-hidden="true"><img src="' . $h($base . $c['logo']) . '" alt="">'
                    . ($c['chain_logo'] ? '<img class="rcv-b" src="' . $h($base . $c['chain_logo']) . '" alt="">' : '')
                    . '</span><span><strong>' . $h($c['symbol']) . '</strong><small>' . $h($c['network_label']) . '</small></span></label>';
            }
            $html .= '</div></div>';
        }
        $selectedText = $this->l('%d of %d selected');
        $html .= '</fieldset><script>(function(){'
            . 'var root=document.getElementById("rcv-coins");if(!root)return;'
            . 'var boxes=root.querySelectorAll("input[type=checkbox]"),count=document.getElementById("rcv-coin-count"),fmt=' . json_encode($selectedText) . ';'
            . 'function upd(){var n=0;for(var i=0;i<boxes.length;i++)if(boxes[i].checked)n++;count.textContent=fmt.replace("%d",n).replace("%d",boxes.length);}'
            . 'root.addEventListener("change",upd);'
            . 'root.addEventListener("click",function(e){var b=e.target;if(!b.hasAttribute||!b.hasAttribute("data-rcv-all"))return;e.preventDefault();'
            . 'var g=b.parentNode.parentNode,on=b.getAttribute("data-rcv-all")==="1",l=g.querySelectorAll("label");'
            . 'for(var i=0;i<l.length;i++)if(!l[i].hidden)l[i].querySelector("input").checked=on;upd();});'
            . 'document.getElementById("rcv-coin-search").addEventListener("input",function(){var q=this.value.toLowerCase().trim(),l=root.querySelectorAll("label[data-rcv-search]");'
            . 'for(var i=0;i<l.length;i++)l[i].hidden=q!==""&&l[i].getAttribute("data-rcv-search").indexOf(q)===-1;'
            . 'var g=root.querySelectorAll("[data-rcv-group]");for(var j=0;j<g.length;j++)g[j].hidden=!g[j].querySelector("label:not([hidden])");});'
            . 'document.getElementById("rcv-coin-search").addEventListener("keydown",function(e){if(e.keyCode===13)e.preventDefault();});'
            . 'upd();})();</script>';

        return $html;
    }

    /** An on/off switch for HelperForm, on the given tab. */
    private function switchInput($tab, $name, $label, $desc)
    {
        return [
            'type' => 'switch',
            'tab' => $tab,
            'label' => $label,
            'name' => $name,
            'is_bool' => true,
            'desc' => $desc,
            'values' => [
                ['id' => $name . '_on', 'value' => 1, 'label' => $this->l('On')],
                ['id' => $name . '_off', 'value' => 0, 'label' => $this->l('Off')],
            ],
        ];
    }

    /** Radio buttons for a choice of 2-5, on the given tab. $choices: value => label. */
    private function radioInput($tab, $name, $label, array $choices, $desc)
    {
        $values = [];
        foreach ($choices as $value => $text) {
            $values[] = ['id' => $name . '_' . $value, 'value' => $value, 'label' => $text];
        }

        return [
            'type' => 'radio',
            'tab' => $tab,
            'label' => $label,
            'name' => $name,
            'values' => $values,
            'desc' => $desc,
        ];
    }

    /** A return delay as an int 0-30; empty or not a whole number = 3. */
    public static function clampDelay($value)
    {
        $value = trim((string) $value);
        if ($value === '' || !ctype_digit($value)) {
            return 3;
        }

        return max(0, min(30, (int) $value));
    }

    /** `return_redirect_seconds` for a new invoice: 0 for "button only", else the delay. */
    public function returnRedirectSeconds()
    {
        if (Configuration::get(self::CFG_RETURN_MODE) === 'button') {
            return 0;
        }

        return self::clampDelay(Configuration::get(self::CFG_RETURN_DELAY));
    }

    /**
     * Custom CSS made safe to print inside a <style> element: no "<" at all
     * (so no "</style>"), no NUL bytes, at most 20 000 characters.
     */
    public static function cleanCss($css)
    {
        $css = str_replace(['<', "\0"], '', (string) $css);

        return Tools::substr($css, 0, 20000);
    }

    /** A yes/no setting, with its default when it was never saved. */
    public function flag($key, $default)
    {
        $v = Configuration::get($key);
        if ($v === false || $v === '' || $v === null) {
            return (bool) $default;
        }

        return $v === '1' || $v === 1 || $v === true;
    }

    /** 'grid', 'list' or 'compact'. */
    public function layout()
    {
        $v = (string) Configuration::get(self::CFG_LAYOUT);

        return in_array($v, ['grid', 'list', 'compact'], true) ? $v : 'grid';
    }

    /** The accent colour as #rrggbb, or ''. */
    public function accent()
    {
        $v = (string) Configuration::get(self::CFG_ACCENT);

        return preg_match('/^#[0-9a-f]{6}$/i', $v) ? $v : '';
    }

    /* ------------------------------------------------------- categories */

    /** Category id => label, in display order. "popular" is a curated flag shown first. */
    public function categoryLabels()
    {
        return [
            'popular' => $this->l('Popular'),
            'stablecoins' => $this->l('Stablecoins'),
            'payments' => $this->l('Bitcoin & payments coins'),
            'native' => $this->l('Ethereum & L2 native'),
            'defi' => $this->l('DeFi & other tokens'),
            'wrapped' => $this->l('Wrapped & bridged'),
            'meme' => $this->l('Meme'),
        ];
    }

    /**
     * Tickers grouped by category, in category order, keeping the given order
     * inside a group. A popular coin goes in "Popular" instead of its own
     * group, so no coin is listed twice; an unknown category counts as "defi".
     *
     * @return array list of array('id', 'label', 'coins' => tickers)
     */
    public function groupCoins(array $tickers)
    {
        $coins = self::coins();
        $labels = $this->categoryLabels();
        $buckets = [];
        foreach (array_keys($labels) as $id) {
            $buckets[$id] = [];
        }
        foreach ($tickers as $ticker) {
            if (!isset($coins[$ticker])) {
                continue;
            }
            $c = $coins[$ticker];
            $cat = !empty($c['popular']) ? 'popular' : (isset($c['category']) ? (string) $c['category'] : 'defi');
            if (!isset($buckets[$cat])) {
                $cat = 'defi';
            }
            $buckets[$cat][] = $ticker;
        }
        $out = [];
        foreach ($buckets as $id => $list) {
            if ($list) {
                $out[] = ['id' => $id, 'label' => $labels[$id], 'coins' => $list];
            }
        }

        return $out;
    }

    /* --------------------------------------------------- status mapping */

    /** The events a merchant can map to an order state. */
    public static function statusEvents()
    {
        return ['confirming', 'paid', 'partial', 'expired', 'cancelled', 'failed'];
    }

    private function statusEventLabel($event)
    {
        $labels = [
            'confirming' => $this->l('When a payment is first seen'),
            'paid' => $this->l('When the payment is complete'),
            'partial' => $this->l('When the customer paid too little'),
            'expired' => $this->l('When the time to pay runs out'),
            'cancelled' => $this->l('When the payment is cancelled'),
            'failed' => $this->l('When the payment fails'),
        ];

        return isset($labels[$event]) ? $labels[$event] : $event;
    }

    /** One line for each status-mapping row: what has happened at that point. */
    private function statusEventDesc($event)
    {
        $descs = [
            'confirming' => $this->l('The money is on its way but not final yet. Do not ship.'),
            'paid' => $this->l('The money is final. Safe to ship. Only "paid" statuses can be chosen here.'),
            'partial' => $this->l('Less than the order total arrived. A note says how much.'),
            'expired' => $this->l('The customer did not pay in time (usually 30 minutes).'),
            'cancelled' => $this->l('The payment was cancelled in Receivify.'),
            'failed' => $this->l('Receivify could not complete the payment.'),
        ];

        return isset($descs[$event]) ? $descs[$event] : '';
    }

    /** An order state's name in the employee's language, or "No status change" for 0. */
    private function stateName($idState)
    {
        if (!(int) $idState) {
            return $this->l('No status change (add a note only)');
        }
        $state = new OrderState((int) $idState, (int) $this->context->language->id);

        return Validate::isLoadedObject($state) ? (string) $state->name : '#' . (int) $idState;
    }

    /** The state each event used before 1.3.0 (0 = no state change, note only). */
    private function defaultState($event)
    {
        switch ($event) {
            case 'paid':
                return (int) Configuration::get('PS_OS_PAYMENT');
            case 'expired':
            case 'cancelled':
                return (int) Configuration::get('PS_OS_CANCELED');
            case 'failed':
                return (int) Configuration::get('PS_OS_ERROR');
            default:
                return 0;
        }
    }

    /**
     * The order states an event may move an order to. "paid" may only pick a
     * paid state; every other event only an unpaid, unshipped one — so a
     * mapping can never mark an order paid before the money is final.
     */
    private function statusOptions($event)
    {
        $options = [];
        if ($event !== 'paid') {
            $options[] = ['id' => 0, 'name' => $this->l('No status change (add a note only)')];
        }
        foreach (OrderState::getOrderStates((int) $this->context->language->id) as $state) {
            $paid = !empty($state['paid']) || !empty($state['logable']);
            $shipped = !empty($state['shipped']) || !empty($state['delivery']);
            if ($event === 'paid' ? ($paid && !$shipped) : (!$paid && !$shipped)) {
                $options[] = ['id' => (int) $state['id_order_state'], 'name' => $state['name']];
            }
        }

        return $options;
    }

    /** The order state id for an event (0 = leave the state alone). */
    public function mappedState($event)
    {
        $v = Configuration::get(self::CFG_OS_MAP . strtoupper($event));
        if ($v === false || $v === '' || $v === null) {
            return $this->defaultState($event);
        }

        return (int) $v;
    }

    /**
     * May a webhook move this order at all? Never once it is paid, shipped or
     * delivered: a late "expired", a replayed "confirming" or a "failed" must
     * not drag a fulfilled order backwards, and a second "paid" event (swept,
     * sweep.sent) must not re-apply.
     */
    public function canMoveOrder(Order $order)
    {
        return !$order->hasBeenPaid() && !$order->hasBeenShipped() && !$order->hasBeenDelivered();
    }

    /* ------------------------------------------------------ debug log */

    /**
     * One debug line in the PrestaShop log, when "Debug logging" is on.
     * Callers pass ids, event names and statuses only — never a key, secret
     * or signature.
     */
    public function debug($message, $idOrder = null)
    {
        if (!$this->flag(self::CFG_DEBUG, false)) {
            return;
        }
        PrestaShopLogger::addLog('Receivify debug: ' . Tools::substr((string) $message, 0, 900), 1, null, $idOrder ? 'Order' : null, $idOrder ? (int) $idOrder : null, true);
    }

    /* ------------------------------------------------- test connection */

    /**
     * "Test connection": the account behind the saved key (GET /api/v1/settings),
     * the coins it can settle now (public GET /api/v1/assets) against the coins
     * ticked here, and the webhook secret's format. Read-only calls.
     */
    private function renderConnectionTest()
    {
        $h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
        $apiUrl = rtrim((string) Configuration::get(self::CFG_API_URL), '/');
        $apiKey = (string) Configuration::get(self::CFG_API_KEY);
        $lines = [];
        $ok = true;

        if ($apiUrl === '' || $apiKey === '') {
            return $this->displayError($this->l('Save an API URL and an API key first.'));
        }

        $account = $this->httpJson($apiUrl . '/api/v1/settings', $apiKey);
        if ($account['status'] === 200 && is_array($account['body'])) {
            $b = $account['body'];
            $lines[] = sprintf(
                $this->l('API key accepted. Account: %s, display currency %s, fee %s bps.'),
                $h(isset($b['email']) ? $b['email'] : '?'),
                $h(isset($b['display_currency']) ? $b['display_currency'] : '?'),
                $h(isset($b['fee_bps']) ? $b['fee_bps'] : '?')
            );
        } elseif ($account['status'] === 401) {
            $ok = false;
            $lines[] = $this->l('The API key was rejected (401). Paste a current rcv_live_... key.');
        } else {
            $ok = false;
            $lines[] = sprintf($this->l('Could not reach Receivify at %s (%s).'), $h($apiUrl), $h($account['error'] !== '' ? $account['error'] : 'HTTP ' . $account['status']));
        }

        $assets = $this->httpJson($apiUrl . '/api/v1/assets', '');
        if ($assets['status'] === 200 && isset($assets['body']['data']) && is_array($assets['body']['data'])) {
            $live = [];
            foreach ($assets['body']['data'] as $a) {
                if (!empty($a['symbol']) && !empty($a['live'])) {
                    $live[] = Tools::strtolower((string) $a['symbol']);
                }
            }
            $lines[] = sprintf($this->l('Coins the platform can settle now: %s.'), $h($live ? Tools::strtoupper(implode(', ', $live)) : '-'));
            $coins = self::coins();
            $dead = [];
            foreach ($this->enabledCoins() as $ticker) {
                if (!in_array($coins[$ticker]['asset'], $live, true)) {
                    $dead[] = $coins[$ticker]['label'];
                }
            }
            if ($dead) {
                $ok = false;
                $lines[] = sprintf($this->l('Enabled here but not settleable right now (customers will get an error): %s.'), $h(implode(', ', $dead)));
            }
        } else {
            $ok = false;
            $lines[] = $this->l('Could not read the public coin list (GET /api/v1/assets).');
        }

        foreach ([self::CFG_SECRET => $this->l('Webhook secret'), self::CFG_SECRET_PREV => $this->l('Previous webhook secret')] as $key => $label) {
            $secret = (string) Configuration::get($key);
            if ($secret === '') {
                if ($key === self::CFG_SECRET) {
                    $ok = false;
                    $lines[] = $this->l('Webhook secret is empty: every webhook will be rejected and orders will never be marked paid.');
                }
                continue;
            }
            if (!preg_match('/^whsec_[A-Za-z0-9_\-]{8,}$/', $secret)) {
                $ok = false;
                $lines[] = sprintf($this->l('%s does not look like a whsec_... secret.'), $h($label));
            } else {
                $lines[] = sprintf($this->l('%s format OK.'), $h($label));
            }
        }

        $html = implode('<br>', $lines);

        return $ok ? $this->displayConfirmation($html) : $this->displayWarning($html);
    }

    /**
     * A small JSON GET for the connection test (no SDK method exists for
     * GET /api/v1/settings). Returns status, decoded body (or null) and a
     * transport error message (or '').
     */
    private function httpJson($url, $apiKey)
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => null, 'error' => 'PHP cURL is not installed'];
        }
        $headers = ['Accept: application/json'];
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_USERAGENT, 'prestashop/' . _PS_VERSION_ . ' receivifypayments/' . $this->version);
        $raw = curl_exec($ch);
        $error = $raw === false ? (string) curl_error($ch) : '';
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $body = is_string($raw) ? json_decode($raw, true) : null;

        return ['status' => $status, 'body' => is_array($body) ? $body : null, 'error' => $error];
    }

    /* --------------------------------------------------------------- coins */

    /** @var array|null */
    private static $coinCache;

    /**
     * The generated catalogue (lib/coins.php, written by the Receivify repo's
     * scripts/build-plugin-assets.mjs): ticker => asset, chain|null, symbol,
     * name, network_label, label, logo, chain_logo. Only pairs the invoice API
     * accepts; the logos are bundled in views/assets/.
     */
    public static function coins()
    {
        if (self::$coinCache === null) {
            $data = require dirname(__FILE__) . '/lib/coins.php';
            self::$coinCache = is_array($data) ? $data : [];
        }

        return self::$coinCache;
    }

    /** Keep only known tickers, de-duplicated, in catalogue order. */
    private function sanitizeCoins(array $list)
    {
        $list = array_map('strval', $list);
        $out = [];
        foreach (array_keys(self::coins()) as $ticker) {
            if (in_array($ticker, $list, true)) {
                $out[] = $ticker;
            }
        }

        return $out;
    }

    /** True when the customer picks the coin (false = one fixed coin). */
    public function isChooseMode()
    {
        return Configuration::get(self::CFG_COIN_MODE) !== 'fixed';
    }

    /** The fixed coin's ticker (always a valid one). */
    public function fixedCoin()
    {
        $t = (string) Configuration::get(self::CFG_ASSET);
        $coins = self::coins();

        return isset($coins[$t]) ? $t : 'btc';
    }

    /**
     * The coins a customer may pay with: the fixed coin, or the ticked ones.
     * $ignoreMode = the ticked list even in fixed mode (for the admin grid).
     */
    /**
     * The enabled coins that can be invoiced now: those with an active payout
     * address (`payout_ready`). Receivify refuses the others with 409
     * `payout_address_missing`. Cached 5 minutes; when Receivify cannot be
     * reached the last known state is kept for an hour, then nothing is offered.
     * Payout addresses are changed in the Receivify dashboard only, never with
     * the API key (which lives on this server).
     */
    public function offeredCoins()
    {
        $enabled = $this->enabledCoins();
        try {
            $ready = $this->payoutGate()->readySymbols();
        } catch (Exception $e) {
            $ready = [];
        }
        if ($ready === null) {
            return $enabled;
        }
        $coins = self::coins();
        $out = [];
        foreach ($enabled as $ticker) {
            if (isset($coins[$ticker]) && in_array(Tools::strtolower((string) $coins[$ticker]['asset']), $ready, true)) {
                $out[] = $ticker;
            }
        }

        return $out;
    }

    /**
     * What the checkout picker shows: offeredCoins() minus the coins Fee Guard (opt-in, server side) has hidden
     * for the moment because their network fee is unusually high. Choose mode only (a fixed coin is never
     * filtered); if every coin is hidden the full list is kept. The redirect controller still accepts a hidden
     * coin (it checks offeredCoins()), so a page loaded earlier never fails.
     */
    public function shownCoins()
    {
        $out = $this->offeredCoins();
        if (!$this->isChooseMode()) {
            return $out;
        }
        try {
            $hidden = $this->payoutGate()->hiddenPairs();
        } catch (Exception $e) {
            $hidden = [];
        }
        if ($hidden) {
            $kept = [];
            foreach ($out as $ticker) {
                if (!in_array(Tools::strtolower((string) $ticker), $hidden, true)) {
                    $kept[] = $ticker;
                }
            }
            if ($kept) {
                $out = $kept;
            }
        }

        return $out;
    }

    /** @return ReceivifyPayoutGate */
    public function payoutGate()
    {
        $client = $this->getClient();   // also loads the SDK
        $fingerprint = md5((string) Configuration::get(self::CFG_API_URL) . '|' . (string) Configuration::get(self::CFG_API_KEY));

        return new ReceivifyPayoutGate(
            $client,
            function () use ($fingerprint) {
                $state = json_decode((string) Configuration::get(self::CFG_PAYOUT_STATE), true);

                return is_array($state) && isset($state['fp']) && $state['fp'] === $fingerprint ? $state : null;
            },
            function (array $state) use ($fingerprint) {
                $state['fp'] = $fingerprint;
                Configuration::updateValue(self::CFG_PAYOUT_STATE, json_encode($state));
            }
        );
    }

    public function enabledCoins($ignoreMode = false)
    {
        if (!$ignoreMode && !$this->isChooseMode()) {
            return [$this->fixedCoin()];
        }
        $list = $this->sanitizeCoins(explode(',', (string) Configuration::get(self::CFG_COINS)));

        return $list ? $list : $this->sanitizeCoins(explode(',', self::DEFAULT_COINS));
    }

    /**
     * One-time migration to 1.2.0 (also run by upgrade/upgrade-1.2.0.php):
     * an install that predates coin choice had ONE "Settlement coin" — keep it
     * as the fixed coin, so nothing changes for its customers, and pre-tick the
     * default accepted coins so switching to "Customer chooses" is one click.
     */
    public function migrateCoinSettings()
    {
        if (Configuration::get(self::CFG_COIN_MODE) !== false && Configuration::get(self::CFG_COIN_MODE) !== '') {
            return;
        }
        $old = (string) Configuration::get(self::CFG_ASSET);
        $coins = self::coins();
        Configuration::updateValue(self::CFG_COIN_MODE, $old !== '' ? 'fixed' : 'choose');
        Configuration::updateValue(self::CFG_ASSET, isset($coins[$old]) ? $old : 'btc');
        if (!Configuration::get(self::CFG_COINS)) {
            Configuration::updateValue(self::CFG_COINS, self::DEFAULT_COINS);
        }
    }

    /* --------------------------------------------------------------- hooks */

    /**
     * Offer the payment option. The action URL is our `redirect` front
     * controller, which creates the order, then the invoice, then sends the
     * customer to the hosted checkout.
     */
    public function hookPaymentOptions($params)
    {
        if (!$this->active || !$this->checkCurrency($params['cart'])) {
            return [];
        }
        if (!Configuration::get(self::CFG_API_KEY) || !Configuration::get(self::CFG_API_URL)) {
            return [];
        }

        $this->migrateCoinSettings();
        $action = $this->context->link->getModuleLink($this->name, 'redirect', [], true);
        $option = new PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText(Configuration::get(self::CFG_TITLE) ?: $this->l('Pay with Bitcoin or crypto'))
            ->setAction($action)
            ->setAdditionalInformation($this->fetch('module:' . $this->name . '/views/templates/hook/payment_info.tpl'));

        // The coin picker. A form set on the option is submitted by the
        // checkout's own "Place order" button, posting `receivify_coin` to the
        // redirect controller, which re-checks it against the enabled list.
        $base = $this->_path . 'views/assets/';
        $coins = self::coins();
        $enabled = $this->shownCoins();
        if (!$enabled) {
            return [];   // no accepted coin has an active payout address: hide the method
        }
        // Grouped by category only when the setting is on; otherwise one
        // unlabeled group, which renders exactly like the 1.2 flat grid.
        $groups = $this->flag(self::CFG_GROUP, false)
            ? $this->groupCoins($enabled)
            : [['id' => 'all', 'label' => '', 'coins' => $enabled]];
        $cards = [];
        $cardGroups = [];
        foreach ($groups as $group) {
            $list = [];
            foreach ($group['coins'] as $ticker) {
                $c = $coins[$ticker];
                $card = [
                    'id' => $ticker,
                    'symbol' => $c['symbol'],
                    'name' => $c['name'],
                    'network' => $c['network_label'],
                    'label' => $c['label'],
                    'logo' => $base . $c['logo'],
                    'chain_logo' => $c['chain_logo'] ? $base . $c['chain_logo'] : '',
                    'search' => Tools::strtolower($c['symbol'] . ' ' . $c['name'] . ' ' . $c['network_label'] . ' ' . $ticker),
                ];
                $list[] = $card;
                $cards[] = $card;
            }
            $cardGroups[] = ['label' => $group['label'], 'cards' => $list];
        }
        $layout = $this->layout();
        $classes = 'receivify-coins receivify-coins--' . $layout;
        if (!$this->flag(self::CFG_SHOW_LOGOS, true)) {
            $classes .= ' receivify-coins--no-logos';
        }
        if (!$this->flag(self::CFG_SHOW_BADGES, true)) {
            $classes .= ' receivify-coins--no-badges';
        }
        $this->context->smarty->assign([
            'receivify_action' => $action,
            'receivify_cards' => $cards,
            'receivify_groups' => $cardGroups,
            'receivify_count' => count($cards),
            'receivify_selected' => $cards ? $cards[0]['id'] : '',
            'receivify_layout' => $layout,
            'receivify_classes' => $classes,
            'receivify_search' => $layout !== 'compact' && count($cards) > self::SEARCH_THRESHOLD,
            'receivify_accent' => $this->accent(),
            'receivify_custom_css' => self::cleanCss((string) Configuration::get(self::CFG_CUSTOM_CSS)),
        ]);
        $option->setForm($this->fetch('module:' . $this->name . '/views/templates/hook/coin_picker.tpl'));

        return [$option];
    }

    /** The picker's stylesheet and search script, on the checkout page only. */
    public function hookActionFrontControllerSetMedia($params)
    {
        $controller = $this->context->controller;
        if (!isset($controller->php_self) || $controller->php_self !== 'order') {
            return;
        }
        $controller->registerStylesheet(
            'module-receivifypayments-coins',
            'modules/' . $this->name . '/views/assets/receivify-coins.css',
            ['media' => 'all', 'priority' => 150]
        );
        // The picker's search box (only acts on a picker that has one).
        $controller->registerJavascript(
            'module-receivifypayments-picker',
            'modules/' . $this->name . '/views/assets/receivify-picker.js',
            ['position' => 'bottom', 'priority' => 150]
        );
    }

    public function hookDisplayPaymentReturn($params)
    {
        if (!$this->active) {
            return '';
        }
        $html = $this->fetch('module:' . $this->name . '/views/templates/hook/payment_return.tpl');
        // 1.4.2: once anything is known about the payment, show it here too.
        $order = isset($params['order']) && $params['order'] instanceof Order ? $params['order'] : null;

        return $html . ($order ? $this->paymentPanel((int) $order->id, true) : '');
    }

    /* ------------------------------------------- payment details (1.4.2) */

    /**
     * "Receivify payment" on the order: the order total LOCKED at invoice
     * creation, the crypto amount, symbol and network, every incoming
     * transaction (shortened, Copy button, the explorer URL Receivify returned
     * for that chain — http/https only), confirmations, status, paid time and
     * an honest under/overpaid line. Kept in `receivify_payment` (one row per
     * order) from the redirect and the signed webhook, so the order pages
     * never call the API. Shown on the admin order page (displayAdminOrderMain
     * on 1.7.7+, displayAdminOrder before) and the customer order detail page
     * (displayOrderDetail) and order confirmation (displayPaymentReturn).
     */
    public function installPaymentDetails()
    {
        $ok = (bool) Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'receivify_payment` ('
            . '`id_order` INT(11) UNSIGNED NOT NULL,'
            . '`invoice_id` VARCHAR(64) NOT NULL DEFAULT \'\','
            . '`details` MEDIUMTEXT NOT NULL,'
            . '`date_upd` DATETIME NOT NULL,'
            . 'PRIMARY KEY (`id_order`)'
            . ') ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4;'
        );
        foreach (['displayAdminOrderMain', 'displayAdminOrder', 'displayOrderDetail'] as $hook) {
            if (!$this->isRegisteredInHook($hook)) {
                $ok = $this->registerHook($hook) && $ok;
            }
        }

        return $ok;
    }

    /** The stored details for an order, or null. */
    public function getPaymentDetails($idOrder)
    {
        $json = Db::getInstance()->getValue(
            'SELECT `details` FROM `' . _DB_PREFIX_ . 'receivify_payment` WHERE `id_order` = ' . (int) $idOrder
        );
        $details = $json ? json_decode((string) $json, true) : null;

        return is_array($details) && isset($details['v']) ? $details : null;
    }

    private function savePaymentDetails($idOrder, array $details)
    {
        $json = json_encode($details);
        if ($json === false) {
            return false;
        }

        return (bool) Db::getInstance()->execute(
            'INSERT INTO `' . _DB_PREFIX_ . 'receivify_payment` (`id_order`, `invoice_id`, `details`, `date_upd`) VALUES ('
            . (int) $idOrder . ", '" . pSQL((string) $details['invoice_id']) . "', '" . pSQL($json, true) . "', NOW())"
            . ' ON DUPLICATE KEY UPDATE `invoice_id` = VALUES(`invoice_id`), `details` = VALUES(`details`), `date_upd` = NOW()'
        );
    }

    /** At invoice creation (redirect controller): the new attempt becomes the current one. */
    public function startPaymentDetails($idOrder, array $invoice)
    {
        $this->loadSdk();
        try {
            $this->savePaymentDetails($idOrder, Receivify::orderPayment($invoice, $this->getPaymentDetails($idOrder)));
        } catch (Exception $e) {
            // Display information only; never block the checkout.
            $this->debug('could not store payment details: ' . $e->getMessage(), (int) $idOrder);
        }
    }

    /**
     * From a verified webhook: merge (txids accumulate, confirmations only
     * grow, a paid invoice never reads unpaid again) and add ONE private note
     * per new transaction. A repeat changes nothing and notes nothing. An
     * event for an EARLIER attempt with no money never replaces the current
     * one. A webhook from a Receivify that predates `payments` costs one public
     * status read instead.
     */
    public function recordPayment(Order $order, array $data)
    {
        $this->loadSdk();
        $idOrder = (int) $order->id;
        $invoiceId = isset($data['id']) ? (string) $data['id'] : '';
        if ($invoiceId === '') {
            return;
        }
        $before = $this->getPaymentDetails($idOrder);
        $money = (isset($data['amount_received']) && (string) $data['amount_received'] !== '0') || !empty($data['payments']);
        if ($before && $before['invoice_id'] !== '' && $before['invoice_id'] !== $invoiceId && !$money) {
            return;
        }
        $invoice = $data;
        if (!array_key_exists('payments', $data)) {
            try {
                $invoice = array_merge($data, $this->getClient()->getPublicInvoice($invoiceId));
            } catch (Exception $e) {
                $this->debug('could not read invoice ' . $invoiceId . ' for its payment details: ' . $e->getMessage(), $idOrder);
            }
        }
        $after = Receivify::orderPayment($invoice, $before);
        if (!Receivify::orderPaymentChanged($before, $after)) {
            return;
        }
        $this->savePaymentDetails($idOrder, $after);
        foreach (Receivify::newPayments($before, $after) as $tx) {
            $amount = Receivify::paymentAmountText($after, $tx);
            $text = sprintf(
                $this->l('Receivify: payment transaction %1$s (%2$s on %3$s).'),
                $tx['txid'],
                $amount !== '' ? $amount : $after['symbol'],
                $after['network'] !== '' ? $after['network'] : $after['symbol']
            );
            if ($tx['explorer_url'] !== '') {
                $text .= ' ' . $tx['explorer_url'];
            }
            try {
                $message = new Message();
                $message->id_order = $idOrder;
                $message->private = true;
                $message->message = Tools::substr(strip_tags($text), 0, 1200);
                $message->add();
            } catch (Exception $e) {
                // A note is a nicety; never let it fail the delivery.
            }
        }
    }

    /** PrestaShop 1.7.7+ order page. */
    public function hookDisplayAdminOrderMain($params)
    {
        return isset($params['id_order']) ? $this->paymentPanel((int) $params['id_order'], false) : '';
    }

    /** PrestaShop 1.7.0 - 1.7.6 order page (1.7.7+ also fires it: shown once, via the hook above). */
    public function hookDisplayAdminOrder($params)
    {
        if (version_compare(_PS_VERSION_, '1.7.7.0', '>=')) {
            return '';
        }

        return isset($params['id_order']) ? $this->paymentPanel((int) $params['id_order'], false) : '';
    }

    /** My account > Order history > order details. */
    public function hookDisplayOrderDetail($params)
    {
        $order = isset($params['order']) && $params['order'] instanceof Order ? $params['order'] : null;
        if (!$order || $order->module !== $this->name) {
            return '';
        }

        return $this->paymentPanel((int) $order->id, true);
    }

    /** The panel, escaped by Receivify::paymentPanelHtml() (htmlspecialchars, http(s)-only links). */
    private function paymentPanel($idOrder, $customer)
    {
        $details = $idOrder > 0 ? $this->getPaymentDetails($idOrder) : null;
        if (!$details) {
            return '';
        }
        if ($customer && empty($details['payments']) && !in_array($details['status'], ['confirming', 'partial', 'paid', 'swept'], true)) {
            return '';
        }
        $this->loadSdk();
        $panel = Receivify::paymentPanelHtml($details, $this->paymentLabels(), [
            'heading_tag' => $customer ? 'h3' : 'h4',
            'format_date' => function ($iso) {
                $ts = strtotime((string) $iso);

                if ($ts === false) {
                    return (string) $iso;
                }
                // PrestaShop 8 dropped the $id_lang argument: displayDate($date, $full).
                $args = version_compare(_PS_VERSION_, '8.0.0', '>=')
                    ? [date('Y-m-d H:i:s', $ts), true]
                    : [date('Y-m-d H:i:s', $ts), null, true];

                return call_user_func_array(['Tools', 'displayDate'], $args);
            },
        ]);
        if ($panel === '') {
            return '';
        }

        return $customer
            ? '<section class="box receivify-payment-box">' . $panel . '</section>'
            : '<div class="card panel receivify-payment-box"><div class="card-body">' . $panel . '</div></div>';
    }

    /** The panel labels, translatable in Translations > Modules > receivifypayments. */
    private function paymentLabels()
    {
        return [
            'title' => $this->l('Receivify payment'),
            'fiat' => $this->l('Order total (locked)'),
            'crypto' => $this->l('Crypto amount'),
            'on_network' => $this->l('%1$s on %2$s'),
            'received' => $this->l('Received'),
            'status' => $this->l('Status'),
            'paid_at' => $this->l('Paid at'),
            'transactions' => $this->l('Transactions'),
            'no_transactions' => $this->l('No transaction seen yet.'),
            'copy' => $this->l('Copy'),
            'copied' => $this->l('Copied'),
            'view' => $this->l('View on the block explorer'),
            'confirmations' => $this->l('%1$d of %2$d confirmations'),
            'confirmed' => $this->l('Confirmed'),
            'underpaid' => $this->l('Underpaid: %s short.'),
            'overpaid' => $this->l('Overpaid: %s extra.'),
            'status_pending' => $this->l('Awaiting payment'),
            'status_confirming' => $this->l('Payment detected, confirming'),
            'status_partial' => $this->l('Underpaid'),
            'status_paid' => $this->l('Paid'),
            'status_swept' => $this->l('Paid'),
            'status_expired' => $this->l('Expired'),
            'status_cancelled' => $this->l('Cancelled'),
            'status_failed' => $this->l('Failed'),
        ];
    }

    private function loadSdk()
    {
        if (!class_exists('Receivify')) {
            require_once dirname(__FILE__) . '/lib/Receivify.php';
        }
    }

    public function checkCurrency($cart)
    {
        $currency_order = new Currency($cart->id_currency);
        $currencies_module = $this->getCurrency($cart->id_currency);
        if (is_array($currencies_module)) {
            foreach ($currencies_module as $currency_module) {
                if ($currency_order->id == $currency_module['id_currency']) {
                    return true;
                }
            }
        }

        return false;
    }

    /* ------------------------------------------------------------- shared */

    /**
     * A configured SDK client. Every controller goes through here so there is
     * exactly one place that knows how credentials are stored.
     *
     * @return Receivify
     */
    public function getClient()
    {
        if (!class_exists('Receivify')) {
            require_once dirname(__FILE__) . '/lib/Receivify.php';
        }

        return new Receivify(
            (string) Configuration::get(self::CFG_API_URL),
            (string) Configuration::get(self::CFG_API_KEY),
            [
                // Current secret first, previous second — during a rotation two
                // secrets are legitimately valid at the same time.
                'webhook_secrets' => array_filter([
                    (string) Configuration::get(self::CFG_SECRET),
                    (string) Configuration::get(self::CFG_SECRET_PREV),
                ]),
                'timeout' => 30,
                'user_agent' => 'prestashop/' . _PS_VERSION_,
            ]
        );
    }

    /**
     * The invoice `reference` (and Idempotency-Key) for an order:
     * `ps-<store token>-<id_order>`. A bare order id collides when two shops
     * share one Receivify account, or a reinstalled shop restarts its order
     * numbers — Receivify would replay the other order's invoice or refuse
     * with 409. The token is created once per shop and never changes.
     */
    public function orderReference($idOrder)
    {
        $this->getClient();   // loads the SDK

        return Receivify::orderReference('ps', $this->getStoreToken(), (string) (int) $idOrder);
    }

    /** The id_order in a webhook `reference`, or 0 when it is another shop's. */
    public function orderIdFromReference($reference)
    {
        $this->getClient();
        $id = Receivify::parseOrderReference((string) $reference, 'ps', $this->getStoreToken());

        return ($id !== null && ctype_digit($id)) ? (int) $id : 0;
    }

    public function getStoreToken()
    {
        $token = (string) Configuration::get(self::CFG_STORE_TOKEN);
        if (!preg_match('/^[a-f0-9]{10}$/', $token)) {
            $token = Receivify::newStoreToken();
            Configuration::updateValue(self::CFG_STORE_TOKEN, $token);
        }

        return $token;
    }

    public function getWebhookUrl()
    {
        return $this->context->link->getModuleLink($this->name, 'webhook', [], true);
    }

    /** The "Awaiting crypto payment" state id, falling back to PS_OS_PREPARATION. */
    public function getAwaitingStateId()
    {
        $id = (int) Configuration::get(self::CFG_OS_AWAITING);

        return $id ?: (int) Configuration::get('PS_OS_PREPARATION');
    }
}
