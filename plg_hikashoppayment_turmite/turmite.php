<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Turmite\Joomla\ApiException;
use Turmite\Joomla\Gateway;

if (!class_exists('hikashopPaymentPlugin')) {
    return;
}

require_once __DIR__ . '/src/HikashopShop.php';

/**
 * HikaShop loads this class by its name, so it has no namespace.
 */
class plgHikashoppaymentTurmite extends hikashopPaymentPlugin
{
    public $name = 'turmite';

    /** More than one payment method can use this plugin, for example with other groups or prices. */
    public $multiple = true;

    public $pluginConfig = [
        'url'             => ['PLG_HIKASHOPPAYMENT_TURMITE_URL', 'input', 'tooltip' => 'PLG_HIKASHOPPAYMENT_TURMITE_URL_DESC'],
        'api_key'         => ['PLG_HIKASHOPPAYMENT_TURMITE_API_KEY', 'secret', 'tooltip' => 'PLG_HIKASHOPPAYMENT_TURMITE_API_KEY_DESC'],
        'ipn_secret'      => ['PLG_HIKASHOPPAYMENT_TURMITE_IPN_SECRET', 'secret', 'tooltip' => 'PLG_HIKASHOPPAYMENT_TURMITE_IPN_SECRET_DESC'],
        'verified_status' => ['PLG_HIKASHOPPAYMENT_TURMITE_VERIFIED_STATUS', 'orderstatus'],
        'pending_status'  => ['PLG_HIKASHOPPAYMENT_TURMITE_PENDING_STATUS', 'orderstatus'],
        'invalid_status'  => ['PLG_HIKASHOPPAYMENT_TURMITE_INVALID_STATUS', 'orderstatus'],
        'refunded_status' => ['PLG_HIKASHOPPAYMENT_TURMITE_REFUNDED_STATUS', 'orderstatus'],
    ];

    /** Used by turmite_end.php. */
    public string $invoiceUrl = '';

    public function __construct(&$subject, $config)
    {
        parent::__construct($subject, $config);
        Factory::getApplication()->getLanguage()->load('plg_hikashoppayment_turmite', JPATH_ADMINISTRATOR);
    }

    /**
     * Defaults of a new payment method.
     */
    public function getPaymentDefaultValues(&$element)
    {
        $element->payment_name                     = Text::_('PLG_HIKASHOPPAYMENT_TURMITE_DEFAULT_NAME');
        $element->payment_description              = Text::_('PLG_HIKASHOPPAYMENT_TURMITE_DEFAULT_DESCRIPTION');
        $element->payment_params->verified_status = 'confirmed';
        $element->payment_params->pending_status  = 'pending';
        $element->payment_params->invalid_status  = 'cancelled';
        $element->payment_params->refunded_status = 'refunded';
    }

    /**
     * Shows a secret as a password field. The page never holds a saved secret.
     */
    public function pluginConfigDisplay($fieldType, $data, $type, $paramsType, $key, $element, $options = [])
    {
        $isSet = !empty($element->$paramsType->$key);

        return '<input type="password" class="form-control" autocomplete="new-password" id="data_' . $type . '_' . $paramsType . '_' . $key . '"'
            . ' name="data[' . $type . '][' . $paramsType . '][' . $key . ']" value=""'
            . ($isSet ? ' placeholder="' . Text::_('PLG_HIKASHOPPAYMENT_TURMITE_SAVED') . '"' : '') . '>';
    }

    /**
     * Checks the settings. An empty secret field keeps the saved value.
     */
    public function onPaymentConfigurationSave(&$element)
    {
        parent::onPaymentConfigurationSave($element);

        $params = $element->payment_params;
        $saved  = !empty($element->payment_id) && $this->pluginParams((int) $element->payment_id) ? $this->plugin_params : null;

        foreach (['api_key', 'ipn_secret'] as $name) {
            $params->$name = trim((string) ($params->$name ?? '')) ?: (string) ($saved->$name ?? '');
        }

        $url         = (string) ($params->url ?? '');
        $params->url = Gateway::cleanUrl($url);

        if ($params->url === '' && trim($url) !== '') {
            Factory::getApplication()->enqueueMessage(Text::_('PLG_HIKASHOPPAYMENT_TURMITE_URL_INVALID'), 'error');
        } elseif (!$this->getGateway($params)->isReady()) {
            Factory::getApplication()->enqueueMessage(Text::_('PLG_HIKASHOPPAYMENT_TURMITE_NOT_READY'), 'warning');
        }

        return true;
    }

    /**
     * Customers see the payment method when the URL, the key and the secret are set.
     */
    public function checkPaymentDisplay(&$method, &$order)
    {
        return $this->getGateway($method->payment_params)->isReady();
    }

    /**
     * HikaShop saved the order. Makes the invoice and shows a page that sends the customer to it.
     */
    public function onAfterOrderConfirm(&$order, &$methods, $method_id)
    {
        parent::onAfterOrderConfirm($order, $methods, $method_id);

        $shop    = new HikashopShop($this, (int) $method_id, $this->payment_params);
        $gateway = $this->getGateway($this->payment_params, $shop);
        $base    = Uri::root() . 'index.php?option=com_hikashop&';
        $end     = '&order_id=' . (int) $order->order_id . $this->url_itemid . '&lang=' . $this->locale;

        try {
            $this->invoiceUrl = $gateway->getPaymentUrl(
                $shop->getOrder((int) $order->order_id),
                $base . 'ctrl=checkout&task=notify&notif_payment=turmite&tmpl=component&notif_id=' . (int) $method_id . '&lang=' . $this->locale,
                $base . 'ctrl=checkout&task=after_end' . $end,
                $base . 'ctrl=order&task=cancel_order' . $end
            );
        } catch (ApiException) {
            // The cart is still there, so the customer can select another payment method.
            $id = (int) $order->order_id;
            $this->modifyOrder($id, $this->payment_params->invalid_status, ['data' => Text::_('PLG_HIKASHOPPAYMENT_TURMITE_NO_INVOICE')], null);
            $this->app->enqueueMessage(Text::_('PLG_HIKASHOPPAYMENT_TURMITE_START_FAILED'), 'error');
            $this->app->redirect(hikashop_completeLink('checkout' . (empty($GLOBALS['Itemid']) ? '' : '&Itemid=' . (int) $GLOBALS['Itemid']), false, true));
        }

        $this->showPage('end');
    }

    /**
     * Receives the payment updates of the Turmite server.
     */
    public function onPaymentNotification(&$statuses)
    {
        $id = Factory::getApplication()->getInput()->getInt('notif_id', 0);

        if ($id > 0 && $this->pluginParams($id)) {
            $this->payment_params = $this->plugin_params;
        } else {
            $this->payment_params = new stdClass();
        }

        $this->getGateway($this->payment_params, new HikashopShop($this, $id, $this->payment_params))->answerIpn();
    }

    /**
     * The page after the payment says that the order waits, and has a link to the invoice.
     */
    public function onHikashopThankYouDisplay(&$order, &$blocks)
    {
        if (($order->order_payment_method ?? '') !== $this->name || !$this->pluginParams((int) $order->order_payment_id)) {
            return;
        }

        $shop    = new HikashopShop($this, (int) $order->order_payment_id, $this->plugin_params);
        $gateway = $this->getGateway($this->plugin_params, $shop);
        $url     = $gateway->getOpenInvoiceUrl($shop->getOrder((int) $order->order_id));

        if ($url !== null) {
            $text     = $gateway->isPartiallyPaid((int) $order->order_id) ? 'PARTIAL' : 'WAITING';
            $blocks[] = [
                'title' => Text::_('PLG_HIKASHOPPAYMENT_TURMITE_DEFAULT_NAME'),
                'html'  => '<p>' . Text::_('PLG_HIKASHOPPAYMENT_TURMITE_' . $text) . '</p><p><a class="hikabtn" href="'
                    . htmlspecialchars($url) . '">' . Text::_('PLG_HIKASHOPPAYMENT_TURMITE_OPEN') . '</a></p>',
            ];
        }
    }

    /**
     * The payment ID that HikaShop shows with the order.
     */
    public function getPaymentReference(&$order)
    {
        $id = (string) ($order->order_payment_params->turmite_payment_id ?? '');

        return $id === '' ? null : (object) ['provider' => 'turmite', 'type' => 'payment', 'id' => $id];
    }

    private function getGateway(object $params, ?HikashopShop $shop = null): Gateway
    {
        return new Gateway(
            $shop ?? new HikashopShop($this, 0, $params),
            (string) ($params->url ?? ''),
            (string) ($params->api_key ?? ''),
            (string) ($params->ipn_secret ?? '')
        );
    }
}
