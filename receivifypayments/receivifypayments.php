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
    const CFG_API_URL = 'RECEIVIFYPAY_API_URL';
    const CFG_API_KEY = 'RECEIVIFYPAY_API_KEY';
    const CFG_SECRET = 'RECEIVIFYPAY_WEBHOOK_SECRET';
    const CFG_SECRET_PREV = 'RECEIVIFYPAY_WEBHOOK_SECRET_PREV';
    const CFG_ASSET = 'RECEIVIFYPAY_ASSET';
    const CFG_TITLE = 'RECEIVIFYPAY_TITLE';
    const CFG_OS_AWAITING = 'RECEIVIFYPAY_OS_AWAITING';
    /** Per-install token that makes invoice references unique to this shop. Survives uninstall on purpose. */
    const CFG_STORE_TOKEN = 'RECEIVIFYPAY_STORE_TOKEN';

    public function __construct()
    {
        $this->name = 'receivifypayments';
        $this->tab = 'payments_gateways';
        $this->version = '1.0.0';
        $this->author = 'Receivify';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->controllers = array('redirect', 'webhook');
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->ps_versions_compliancy = array('min' => '1.7.0.0', 'max' => _PS_VERSION_);

        parent::__construct();

        $this->displayName = $this->l('Receivify (Bitcoin & crypto)');
        $this->description = $this->l('Accept Bitcoin and crypto with fiat pricing. Non-custodial, hosted checkout, signed webhooks.');
        $this->confirmUninstall = $this->l('Uninstall Receivify? Your API key and webhook secret will be removed from this shop.');
    }

    /* ------------------------------------------------------------- install */

    public function install()
    {
        return parent::install()
            && $this->registerHook('paymentOptions')
            && $this->registerHook('displayPaymentReturn')
            && $this->installEventTable()
            && $this->installOrderState()
            && $this->installDefaults();
    }

    public function uninstall()
    {
        foreach (array(
            self::CFG_API_URL, self::CFG_API_KEY, self::CFG_SECRET,
            self::CFG_SECRET_PREV, self::CFG_ASSET, self::CFG_TITLE,
        ) as $key) {
            Configuration::deleteByName($key);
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
        Configuration::updateValue(self::CFG_TITLE, $this->l('Pay with Bitcoin or crypto'));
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
        $state->name = array();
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

    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('submit' . $this->name)) {
            $apiUrl = trim((string) Tools::getValue(self::CFG_API_URL));
            $apiKey = trim((string) Tools::getValue(self::CFG_API_KEY));

            if (!$apiUrl || !Validate::isAbsoluteUrl($apiUrl)) {
                $output .= $this->displayError($this->l('A valid Receivify API URL is required.'));
            } elseif (!$apiKey) {
                $output .= $this->displayError($this->l('An API key is required.'));
            } else {
                Configuration::updateValue(self::CFG_API_URL, rtrim($apiUrl, '/'));
                Configuration::updateValue(self::CFG_API_KEY, $apiKey);
                Configuration::updateValue(self::CFG_SECRET, trim((string) Tools::getValue(self::CFG_SECRET)));
                Configuration::updateValue(self::CFG_SECRET_PREV, trim((string) Tools::getValue(self::CFG_SECRET_PREV)));
                Configuration::updateValue(self::CFG_ASSET, Tools::getValue(self::CFG_ASSET));
                Configuration::updateValue(self::CFG_TITLE, Tools::getValue(self::CFG_TITLE));
                $output .= $this->displayConfirmation($this->l('Settings updated.'));
            }
        }

        $output .= $this->displayInformation(
            $this->l('Webhook / callback URL — paste this into Receivify:') . '<br/><code>'
            . htmlspecialchars($this->getWebhookUrl(), ENT_QUOTES, 'UTF-8') . '</code>'
        );

        return $output . $this->renderForm();
    }

    private function renderForm()
    {
        $assets = array();
        foreach (array(
            'btc' => 'Bitcoin', 'ltc' => 'Litecoin', 'doge' => 'Dogecoin',
            'bch' => 'Bitcoin Cash', 'xmr' => 'Monero', 'eth' => 'Ethereum',
            'usdt' => 'Tether (USDT)', 'usdc' => 'USD Coin (USDC)',
        ) as $code => $name) {
            $assets[] = array('id' => $code, 'name' => $name);
        }

        $fields = array(
            'form' => array(
                'legend' => array('title' => $this->l('Receivify settings'), 'icon' => 'icon-cogs'),
                'input' => array(
                    array(
                        'type' => 'text',
                        'label' => $this->l('Receivify API URL'),
                        'name' => self::CFG_API_URL,
                        'required' => true,
                        'desc' => $this->l('Base URL of your Receivify instance, e.g. https://receivify.io'),
                    ),
                    array(
                        'type' => 'password',
                        'label' => $this->l('API key'),
                        'name' => self::CFG_API_KEY,
                        'required' => true,
                        'desc' => $this->l('Your rcv_live_... key. Server-side only — it is never sent to the browser.'),
                    ),
                    array(
                        'type' => 'password',
                        'label' => $this->l('Webhook secret'),
                        'name' => self::CFG_SECRET,
                        'desc' => $this->l('Your whsec_... secret. Every callback is verified against it before the order is touched.'),
                    ),
                    array(
                        'type' => 'password',
                        'label' => $this->l('Previous webhook secret'),
                        'name' => self::CFG_SECRET_PREV,
                        'desc' => $this->l('Only while a rotation is inside its grace window (24h by default). Receivify signs with the CURRENT secret, but the previous one stays acceptable until it expires, so a receiver must accept either. Clear this afterwards.'),
                    ),
                    array(
                        'type' => 'select',
                        'label' => $this->l('Settlement coin'),
                        'name' => self::CFG_ASSET,
                        'options' => array('query' => $assets, 'id' => 'id', 'name' => 'name'),
                        'desc' => $this->l('The coin customers pay in. It must be enabled AND settleable in your Receivify admin.'),
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Payment method title'),
                        'name' => self::CFG_TITLE,
                        'desc' => $this->l('Shown to the customer at checkout.'),
                    ),
                ),
                'submit' => array('title' => $this->l('Save')),
            ),
        );

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->submit_action = 'submit' . $this->name;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->tpl_vars = array(
            'fields_value' => array(
                self::CFG_API_URL => Configuration::get(self::CFG_API_URL),
                self::CFG_API_KEY => Configuration::get(self::CFG_API_KEY),
                self::CFG_SECRET => Configuration::get(self::CFG_SECRET),
                self::CFG_SECRET_PREV => Configuration::get(self::CFG_SECRET_PREV),
                self::CFG_ASSET => Configuration::get(self::CFG_ASSET),
                self::CFG_TITLE => Configuration::get(self::CFG_TITLE),
            ),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        );

        return $helper->generateForm(array($fields));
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
            return array();
        }
        if (!Configuration::get(self::CFG_API_KEY) || !Configuration::get(self::CFG_API_URL)) {
            return array();
        }

        $option = new \PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText(Configuration::get(self::CFG_TITLE) ?: $this->l('Pay with Bitcoin or crypto'))
            ->setAction($this->context->link->getModuleLink($this->name, 'redirect', array(), true))
            ->setAdditionalInformation($this->fetch('module:' . $this->name . '/views/templates/hook/payment_info.tpl'));

        return array($option);
    }

    public function hookDisplayPaymentReturn($params)
    {
        if (!$this->active) {
            return '';
        }
        return $this->fetch('module:' . $this->name . '/views/templates/hook/payment_return.tpl');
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
            array(
                // Current secret first, previous second — during a rotation two
                // secrets are legitimately valid at the same time.
                'webhook_secrets' => array_filter(array(
                    (string) Configuration::get(self::CFG_SECRET),
                    (string) Configuration::get(self::CFG_SECRET_PREV),
                )),
                'timeout' => 30,
                'user_agent' => 'prestashop/' . _PS_VERSION_,
            )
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

    private function getStoreToken()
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
        return $this->context->link->getModuleLink($this->name, 'webhook', array(), true);
    }

    /** The "Awaiting crypto payment" state id, falling back to PS_OS_PREPARATION. */
    public function getAwaitingStateId()
    {
        $id = (int) Configuration::get(self::CFG_OS_AWAITING);
        return $id ?: (int) Configuration::get('PS_OS_PREPARATION');
    }
}
