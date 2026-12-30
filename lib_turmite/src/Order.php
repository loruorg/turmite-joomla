<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Turmite\Joomla;

\defined('_JEXEC') or die;

/**
 * What the library must know about an order of a shop.
 */
final class Order
{
    /**
     * @param int    $id       ID in the shop
     * @param string $number   Number that the customer sees
     * @param string $amount   Total as a decimal string
     * @param string $currency ISO code of the total
     * @param bool   $isOpen   The status says that the shop still waits for the payment
     * @param bool   $isPaid   The status says that the order is paid
     */
    public function __construct(
        public readonly int $id,
        public readonly string $number,
        public readonly string $amount,
        public readonly string $currency,
        public readonly bool $isOpen,
        public readonly bool $isPaid,
    ) {
    }
}
