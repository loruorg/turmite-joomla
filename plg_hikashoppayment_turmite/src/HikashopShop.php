<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Turmite\Joomla\Decision;
use Turmite\Joomla\Order;
use Turmite\Joomla\Payment;
use Turmite\Joomla\ShopInterface;

/**
 * Reads and changes the orders of HikaShop.
 */
final class HikashopShop implements ShopInterface
{
    public function __construct(
        private readonly plgHikashoppaymentTurmite $plugin,
        private readonly int $methodId,
        private readonly object $params,
    ) {
    }

    public function getKey(): string
    {
        return 'hikashop';
    }

    public function getOrder(int $id): ?Order
    {
        $row = hikashop_get('class.order')->get($id);

        if (
            empty($row->order_id) || $row->order_type !== 'sale' || $row->order_payment_method !== $this->plugin->name
            || (int) $row->order_payment_id !== $this->methodId
        ) {
            return null;
        }

        $config     = hikashop_config();
        $currencies = null;
        $currencyId = (int) $row->order_currency_id;
        $class      = hikashop_get('class.currency');
        $currency   = $class->getCurrencies($currencyId, $currencies)[$currencyId];
        $statuses   = static fn (string $names): array => array_filter(array_map('trim', explode(',', $names)));
        $open       = [
            ...$statuses((string) $config->get('order_unpaid_statuses', 'created')),
            (string) $config->get('order_created_status', 'created'),
            $this->params->pending_status,
        ];
        $paid = [
            ...$statuses((string) $config->get('invoice_order_statuses', 'confirmed,shipped')),
            $this->params->verified_status,
            $this->params->refunded_status,
        ];
        $isOpen = \in_array($row->order_status, $open, true);

        return new Order(
            (int) $row->order_id,
            (string) $row->order_number,
            Payment::decimal(number_format((float) $row->order_full_price, $class->getRounding($currencyId), '.', '')),
            strtoupper($currency->currency_code),
            $isOpen,
            !$isOpen && \in_array($row->order_status, $paid, true)
        );
    }

    public function update(Order $order, Decision $decision, Payment $payment, string $note): void
    {
        $status = match ($decision->action) {
            Decision::PAY    => $this->params->verified_status,
            Decision::HOLD   => $this->params->pending_status,
            Decision::CANCEL,
            Decision::FAIL   => $this->params->invalid_status,
            Decision::REFUND => $this->params->refunded_status,
            default          => null,
        };

        if ($payment->transactionHash !== '') {
            $note .= ' ' . Text::sprintf('PLG_HIKASHOPPAYMENT_TURMITE_TRANSACTION', $payment->transactionHash);
        }

        $history = ['data' => $note, 'notified' => \in_array($decision->action, [Decision::PAY, Decision::REFUND], true)];
        $data    = $decision->action === Decision::PAY ? (object) ['turmite_payment_id' => $payment->id] : null;
        $id      = $order->id;

        // The text goes to the address for payment notifications, when the merchant set one.
        $this->plugin->modifyOrder($id, $status, $history, $status === null ? null : $note, $data);

        if ($status !== null && hikashop_get('class.order')->get($id)->order_status !== $status) {
            throw new RuntimeException("HikaShop did not change the order $id to \"$status\".");
        }
    }
}
