<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Turmite\Joomla\ApiException;
use Turmite\Joomla\Gateway;

if (!class_exists('vmPSPlugin')) {
    return;
}

require_once __DIR__ . '/src/VirtuemartShop.php';

/**
 * VirtueMart loads this class by its name and calls the methods that start with "plgVm", so it has no namespace.
 */
class plgVmPaymentTurmite extends vmPSPlugin
{
    public function __construct(&$subject, $config)
    {
        parent::__construct($subject, $config);

        $this->_loggable   = true;
        $this->tableFields = array_keys($this->getTableSQLFields());
        $this->_tablepkey  = 'id';
        $this->_tableId    = 'id';
        $varsToPush        = $this->getVarsToPush();
        $this->addVarsToPushCore($varsToPush, 1);
        $this->setConfigParameterable($this->_configTableFieldName, $varsToPush);
        $this->setConvertable(['min_amount', 'max_amount', 'cost_per_transaction', 'cost_min_transaction']);
    }

    /**
     * Columns of the table that VirtueMart keeps for each payment plugin.
     */
    public function getTableSQLFields()
    {
        return [
            'id'                          => 'int(1) UNSIGNED NOT NULL AUTO_INCREMENT',
            'virtuemart_order_id'         => 'int(1) UNSIGNED',
            'order_number'                => 'char(64)',
            'virtuemart_paymentmethod_id' => 'mediumint(1) UNSIGNED',
            'payment_name'                => 'varchar(5000)',
            'order_total'                 => 'decimal(15,5) NOT NULL DEFAULT \'0.00000\'',
            'payment_order_total'         => 'decimal(15,5) NOT NULL DEFAULT \'0.00000\'',
            'payment_currency'            => 'char(3)',
            'cost_per_transaction'        => 'decimal(10,2)',
            'cost_min_transaction'        => 'decimal(10,2)',
            'cost_percent_total'          => 'decimal(10,2)',
            'tax_id'                      => 'smallint(1)',
        ];
    }

    /**
     * VirtueMart saved the order. Makes the invoice and sends the customer to it.
     */
    public function plgVmConfirmedOrder($cart, $order)
    {
        $details = $order['details']['BT'];
        $method  = $this->getMethod((int) $details->virtuemart_paymentmethod_id);

        if ($method === null) {
            return null;
        }

        $id = (int) $details->virtuemart_order_id;
        static::getPaymentCurrency($method, $details->payment_currency_id);
        $this->storePSPluginInternalData([
            'virtuemart_order_id'         => $id,
            'order_number'                => $details->order_number,
            'virtuemart_paymentmethod_id' => (int) $details->virtuemart_paymentmethod_id,
            'payment_name'                => $this->renderPluginName($method),
            'order_total'                 => $details->order_total,
            'payment_order_total'         => vmPSPlugin::getAmountValueInCurrency($details->order_total, $method->payment_currency),
            'payment_currency'            => shopFunctions::getCurrencyByID($method->payment_currency, 'currency_code_3'),
            'cost_per_transaction'        => $method->cost_per_transaction,
            'cost_min_transaction'        => $method->cost_min_transaction,
            'cost_percent_total'          => $method->cost_percent_total,
            'tax_id'                      => $method->tax_id,
        ]);

        // The order is made, but the cart stays until the customer has paid.
        $cart->_confirmDone   = false;
        $cart->_dataValidated = false;
        $cart->_inConfirm     = false;
        $cart->setCartIntoSession(false, true);

        $app      = Factory::getApplication();
        $shop     = new VirtuemartShop($this, $method);
        $language = '&lang=' . vRequest::getCmd('lang', '');
        $base     = Uri::root() . 'index.php?option=com_virtuemart&view=vmplg&pm=' . (int) $method->virtuemart_paymentmethod_id . $language;
        $end      = '&on=' . rawurlencode($details->order_number) . '&op=' . rawurlencode($details->order_pass)
            . '&Itemid=' . vRequest::getInt('Itemid', 0);

        try {
            $url = $this->getGateway($method, $shop)->getPaymentUrl(
                $shop->getOrder($id),
                $base . '&task=notify&tmpl=component',
                $base . '&task=pluginResponseReceived' . $end,
                $base . '&task=pluginUserPaymentCancel' . $end
            );
        } catch (ApiException) {
            $app->enqueueMessage(Text::_('PLG_VMPAYMENT_TURMITE_START_FAILED'), 'error');
            $url = Route::_('index.php?option=com_virtuemart&view=cart', false);
        }

        $app->redirect($url);
    }

    /**
     * Receives the payment updates of the Turmite server.
     */
    public function plgVmOnPaymentNotification(&$html = '')
    {
        $method = $this->getMethod(vRequest::getInt('pm', 0));

        if ($method === null) {
            return null;
        }

        $this->getGateway($method, new VirtuemartShop($this, $method))->answerIpn();
    }

    /**
     * The customer comes back after the payment. This page shows the state of the order and does not change it.
     */
    public function plgVmOnPaymentResponseReceived(&$html, &$paymentResponse)
    {
        $method = $this->getMethod(vRequest::getInt('pm', 0));

        if ($method === null) {
            return null;
        }

        $row = $this->getOrderOfRequest($method);

        if ($row === null) {
            return false;
        }

        $id      = (int) $row->virtuemart_order_id;
        $shop    = new VirtuemartShop($this, $method);
        $gateway = $this->getGateway($method, $shop);
        $order   = $shop->getOrder($id);
        $link    = 'index.php?option=com_virtuemart&view=orders&layout=details&order_number=' . $row->order_number . '&order_pass=' . $row->order_pass;
        $url     = $gateway->getOpenInvoiceUrl($order);
        $text    = match (true) {
            $order->isPaid                 => 'PAID',
            $gateway->isPartiallyPaid($id) => 'PARTIAL',
            default                        => 'WAITING',
        };

        $paymentResponse = '';
        $html            = '<h1>' . vmText::_('PLG_VMPAYMENT_TURMITE_TITLE_' . $text) . '</h1><p>' . vmText::_('PLG_VMPAYMENT_TURMITE_' . $text) . '</p><p>'
            . ($url === null ? '' : '<a class="vm-button-correct" href="' . htmlspecialchars($url) . '">' . vmText::_('PLG_VMPAYMENT_TURMITE_OPEN') . '</a> ')
            . '<a class="vm-button-correct" href="' . htmlspecialchars(Route::_($link, false)) . '">'
            . vmText::_('COM_VIRTUEMART_ORDER_VIEW_ORDER') . '</a></p>';

        VirtueMartCart::getCart()->emptyCart();

        return true;
    }

    /**
     * The customer comes back without a payment. The order stays pending, and the cart is still there.
     */
    public function plgVmOnUserPaymentCancel()
    {
        $method = $this->getMethod(vRequest::getInt('pm', 0));
        $row    = $method === null ? null : $this->getOrderOfRequest($method);

        if ($row === null) {
            return null;
        }

        if ((new VirtuemartShop($this, $method))->getOrder((int) $row->virtuemart_order_id)->isOpen) {
            Factory::getApplication()->enqueueMessage(vmText::_('PLG_VMPAYMENT_TURMITE_CANCELED'), 'notice');
        }

        return true;
    }

    /**
     * The payment updates of an order, for the order page in the administration.
     */
    public function plgVmOnShowOrderBEPayment($orderId, $methodId)
    {
        $method = $this->selectedThisByMethodId($methodId) ? $this->getMethod((int) $methodId) : null;

        if ($method === null) {
            return null;
        }

        return (new VirtuemartShop($this, $method))->renderEvents((int) $orderId);
    }

    /**
     * Customers see the payment method when the URL, the key and the secret are set.
     */
    protected function checkConditions($cart, $method, $cart_prices)
    {
        return $this->getGateway($method, new VirtuemartShop($this, $method))->isReady() && parent::checkConditions($cart, $method, $cart_prices);
    }

    /**
     * What the plugin saved for the newest checkout of an order.
     */
    public function getSavedData(int $orderId): ?object
    {
        $rows = $this->getDatasByOrderId($orderId);

        return $rows ? end($rows) : null;
    }

    private function getMethod(int $id): ?object
    {
        $method = $id > 0 ? $this->getVmPluginMethod($id) : null;

        return $method && $this->selectedThisElement($method->payment_element) ? $method : null;
    }

    private function getGateway(object $method, VirtuemartShop $shop): Gateway
    {
        return new Gateway($shop, trim((string) $method->url), trim((string) $method->api_key), trim((string) $method->ipn_secret));
    }

    /**
     * The order in the URL. The customer must know its password.
     */
    private function getOrderOfRequest(object $method): ?object
    {
        $id  = (int) VirtueMartModelOrders::getOrderIdByOrderNumber(vRequest::getString('on', ''));
        $row = $id > 0 ? VmModel::getModel('orders')->getOrder($id)['details']['BT'] ?? null : null;

        if (
            $row === null || (int) $row->virtuemart_paymentmethod_id !== (int) $method->virtuemart_paymentmethod_id
            || !hash_equals((string) $row->order_pass, vRequest::getString('op', ''))
        ) {
            return null;
        }

        return $row;
    }

    // VirtueMart finds the functions of a plugin by these names. The base class does the work.

    public function plgVmOnStoreInstallPaymentPluginTable($jplugin_id)
    {
        return $this->onStoreInstallPluginTable($jplugin_id);
    }

    public function plgVmOnSelectCheckPayment(VirtueMartCart $cart, &$msg)
    {
        return $this->OnSelectCheck($cart);
    }

    public function plgVmDisplayListFEPayment(VirtueMartCart $cart, $selected, &$htmlIn)
    {
        return $this->displayListFE($cart, $selected, $htmlIn);
    }

    public function plgVmOnSelectedCalculatePricePayment(VirtueMartCart $cart, array &$cart_prices, &$cart_prices_name)
    {
        return $this->onSelectedCalculatePrice($cart, $cart_prices, $cart_prices_name);
    }

    public function plgVmgetPaymentCurrency($methodId, &$paymentCurrencyId)
    {
        $method = $this->getMethod((int) $methodId);

        if ($method === null) {
            return null;
        }

        static::getPaymentCurrency($method);
        $paymentCurrencyId = $method->payment_currency;

        return true;
    }

    public function plgVmOnCheckAutomaticSelectedPayment(VirtueMartCart $cart, array $cart_prices, &$paymentCounter)
    {
        return $this->onCheckAutomaticSelected($cart, $cart_prices, $paymentCounter);
    }

    public function plgVmOnShowOrderFEPayment($orderId, $methodId, &$payment_name)
    {
        $this->onShowOrderFE($orderId, $methodId, $payment_name);
    }

    public function plgVmOnShowOrderPrintPayment($order_number, $method_id)
    {
        return $this->onShowOrderPrint($order_number, $method_id);
    }

    public function plgVmDeclarePluginParamsPaymentVM3(&$data)
    {
        return $this->declarePluginParams('payment', $data);
    }

    public function plgVmSetOnTablePluginParamsPayment($name, $id, &$table)
    {
        return $this->setOnTablePluginParams($name, $id, $table);
    }
}
