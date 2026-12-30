<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Turmite\Joomla;

\defined('_JEXEC') or die;

/**
 * A shop component. Each payment plugin gives one to the library.
 */
interface ShopInterface
{
    /**
     * Key of the shop in the tables of the library, 16 characters at most.
     */
    public function getKey(): string;

    /**
     * Loads an order from the database, not from a cache.
     *
     * @return Order|null null when the shop has no such order for this payment method
     */
    public function getOrder(int $id): ?Order;

    /**
     * Changes the status of an order and adds a note to its history. It must be safe to call it two times.
     *
     * @param Decision $decision The action can be Decision::NONE. Then only the note is new.
     * @param string   $note     Text for the merchant
     */
    public function update(Order $order, Decision $decision, Payment $payment, string $note): void;
}
