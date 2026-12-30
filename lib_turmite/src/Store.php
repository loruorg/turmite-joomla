<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Turmite\Joomla;

\defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * The invoices and payment updates of the orders of one shop, and the locks.
 */
final class Store
{
    private const LOCK_TIMEOUT = 25;

    public function __construct(private readonly DatabaseInterface $db, private readonly string $shop)
    {
    }

    /**
     * @param array{id: string, url: string, expires: int} $invoice
     */
    public function addInvoice(Order $order, array $invoice): void
    {
        $row = (object) [
            'invoice_id'  => $invoice['id'],
            'shop'        => $this->shop,
            'order_id'    => $order->id,
            'invoice_url' => $invoice['url'],
            'amount'      => $order->amount,
            'currency'    => $order->currency,
            'expires'     => $invoice['expires'],
            'created'     => gmdate('Y-m-d H:i:s'),
        ];
        $this->db->insertObject('#__turmite_invoices', $row);
    }

    /**
     * @return array<int, array<string, string>> newest first
     */
    public function getInvoices(int $orderId): array
    {
        return $this->select('#__turmite_invoices', $orderId, $this->db->quoteName('created') . ' DESC, ' . $this->db->quoteName('expires') . ' DESC');
    }

    /**
     * Saves a payment update before its change of the order. Call setApplied() after the change.
     */
    public function addEvent(int $orderId, Payment $payment, Decision $decision): int
    {
        $row = (object) [
            'id'               => null,
            'shop'             => $this->shop,
            'order_id'         => $orderId,
            'payment_id'       => $payment->id,
            'status'           => $payment->status,
            'received'         => substr($payment->received, 0, 80),
            'pay_amount'       => substr($payment->payAmount, 0, 80),
            'pay_currency'     => substr($payment->payCurrency, 0, 32),
            'network'          => substr($payment->network, 0, 32),
            'transaction_hash' => substr($payment->transactionHash, 0, 128),
            'payment_updated'  => substr($payment->updated, 0, 32),
            'action'           => $decision->action,
            'note'             => $decision->note,
            'mismatch'         => implode(', ', $decision->mismatch),
            'created'          => gmdate('Y-m-d H:i:s'),
        ];
        $this->db->insertObject('#__turmite_events', $row, 'id');

        return (int) $row->id;
    }

    public function setApplied(int $id): void
    {
        $query = $this->db->createQuery()
            ->update($this->db->quoteName('#__turmite_events'))
            ->set($this->db->quoteName('applied') . ' = 1')
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $this->db->setQuery($query)->execute();
    }

    /**
     * @return array<int, array<string, string>> oldest first
     */
    public function getEvents(int $orderId): array
    {
        return $this->select('#__turmite_events', $orderId, $this->db->quoteName('id'));
    }

    /**
     * Runs the task while no other request works on the same order.
     *
     * @template T
     *
     * @param callable(): T $task
     *
     * @return T
     */
    public function locked(int $orderId, callable $task): mixed
    {
        // MySQL locks have one name space for all databases of the server.
        $name = 'SHA1(CONCAT(DATABASE(), ' . $this->db->quote($this->db->getPrefix() . "turmite:$this->shop:$orderId") . '))';

        if ((int) $this->db->setQuery("SELECT GET_LOCK($name, " . self::LOCK_TIMEOUT . ')')->loadResult() !== 1) {
            throw new \RuntimeException("Another request works on the order $orderId.");
        }

        try {
            return $task();
        } finally {
            $this->db->setQuery("SELECT RELEASE_LOCK($name)")->loadResult();
        }
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function select(string $table, int $orderId, string $order): array
    {
        $shop  = $this->shop;
        $query = $this->db->createQuery()
            ->select('*')
            ->from($this->db->quoteName($table))
            ->where($this->db->quoteName('shop') . ' = :shop')
            ->where($this->db->quoteName('order_id') . ' = :order')
            ->bind(':shop', $shop)
            ->bind(':order', $orderId, ParameterType::INTEGER)
            ->order($order);

        return array_map(
            static fn (array $row): array => array_map(strval(...), $row),
            $this->db->setQuery($query)->loadAssocList()
        );
    }
}
