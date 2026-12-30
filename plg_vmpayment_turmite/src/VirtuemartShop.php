<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Turmite\Joomla\Decision;
use Turmite\Joomla\Gateway;
use Turmite\Joomla\Order;
use Turmite\Joomla\Payment;
use Turmite\Joomla\ShopInterface;
use Turmite\Joomla\Store;

/**
 * Reads and changes the orders of VirtueMart.
 */
final class VirtuemartShop implements ShopInterface
{
    private const PENDING = 'P';

    /** Confirmed, shipped and completed. */
    private const PAID = ['C', 'S', 'F'];

    private readonly DatabaseInterface $db;

    public function __construct(private readonly plgVmPaymentTurmite $plugin, private readonly object $method)
    {
        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
    }

    public function getKey(): string
    {
        return 'virtuemart';
    }

    public function getOrder(int $id): ?Order
    {
        $row   = $this->load($id);
        $saved = $row === null ? null : $this->plugin->getSavedData($id);

        if ($saved === null || (int) $row->virtuemart_paymentmethod_id !== (int) $this->method->virtuemart_paymentmethod_id) {
            return null;
        }

        // The exchange rates of the shop can change. The price of the invoice is good while the total of the order is the same.
        $amount = abs((float) $saved->order_total - (float) $row->order_total) < 0.00001
            ? $saved->payment_order_total
            : vmPSPlugin::getAmountValueInCurrency($row->order_total, shopFunctions::getCurrencyIDByName($saved->payment_currency));
        $isOpen = \in_array($row->order_status, [self::PENDING, $this->method->status_hold], true);

        return new Order(
            $id,
            (string) $row->order_number,
            Payment::decimal(number_format((float) $amount, 5, '.', '')),
            strtoupper((string) $saved->payment_currency),
            $isOpen,
            !$isOpen && \in_array($row->order_status, [...self::PAID, $this->method->status_paid, $this->method->status_refunded], true)
        );
    }

    public function update(Order $order, Decision $decision, Payment $payment, string $note): void
    {
        $status = match ($decision->action) {
            Decision::PAY    => $this->method->status_paid,
            Decision::HOLD   => $this->method->status_hold,
            Decision::CANCEL,
            Decision::FAIL   => $this->method->status_canceled,
            Decision::REFUND => $this->method->status_refunded,
            default          => $this->load($order->id)->order_status,
        };

        VmModel::getModel('orders')->updateStatusForOneOrder($order->id, [
            'virtuemart_order_id' => $order->id,
            'order_status'        => $status,
            'comments'            => $note,
            'customer_notified'   => \in_array($decision->action, [Decision::PAY, Decision::REFUND], true) ? 1 : 0,
        ], true);

        if ($this->load($order->id)->order_status !== $status) {
            throw new RuntimeException("VirtueMart did not change the order $order->id to \"$status\".");
        }
    }

    /**
     * A table with the payment updates of an order.
     */
    public function renderEvents(int $orderId): string
    {
        Gateway::loadLanguage();
        $events = (new Store($this->db, $this->getKey()))->getEvents($orderId);
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES);
        $html   = '<table class="adminlist table"><thead><tr>';

        foreach (['TIME', 'PAYMENT', 'STATUS', 'RECEIVED'] as $column) {
            $html .= '<th>' . vmText::_('PLG_VMPAYMENT_TURMITE_COLUMN_' . $column) . '</th>';
        }

        $html .= '</tr></thead><tbody>';

        foreach ($events as $event) {
            $cells = [
                HTMLHelper::_('date', $event['created'], 'Y-m-d H:i:s'),
                $event['payment_id'],
                $event['status'],
                vmText::sprintf('PLG_VMPAYMENT_TURMITE_RECEIVED_OF', $event['received'], $event['pay_amount'], strtoupper($event['pay_currency'])),
            ];
            $html .= '<tr><td>' . implode('</td><td>', array_map($escape, $cells)) . '</td></tr>';
            $lines = array_filter([
                $event['transaction_hash'] === '' ? '' : vmText::sprintf('PLG_VMPAYMENT_TURMITE_TRANSACTION', $event['transaction_hash']),
                $event['note'] === '' ? '' : Text::_('LIB_TURMITE_NOTE_' . strtoupper($event['note'])),
                $event['mismatch'] === '' ? '' : '(' . $event['mismatch'] . ')',
            ]);

            // The box is too narrow for more columns, and a transaction hash has no place to break.
            if ($lines) {
                $html .= '<tr><td colspan="4" style="overflow-wrap: anywhere">' . $escape(implode(' ', $lines)) . '</td></tr>';
            }
        }

        if (!$events) {
            $html .= '<tr><td colspan="4">' . vmText::_('PLG_VMPAYMENT_TURMITE_NO_EVENTS') . '</td></tr>';
        }

        return $html . '</tbody></table>';
    }

    private function load(int $id): ?object
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['order_number', 'order_status', 'order_total', 'virtuemart_paymentmethod_id']))
            ->from($this->db->quoteName('#__virtuemart_orders'))
            ->where($this->db->quoteName('virtuemart_order_id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        return $this->db->setQuery($query)->loadObject();
    }
}
