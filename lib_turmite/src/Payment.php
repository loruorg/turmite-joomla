<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Turmite\Joomla;

\defined('_JEXEC') or die;

/**
 * A payment of the Turmite server, from the body of a payment update (IPN).
 */
final class Payment
{
    private function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly string $orderId,
        public readonly string $invoiceId,
        public readonly string $priceAmount,
        public readonly string $priceCurrency,
        public readonly string $payAmount,
        public readonly string $received,
        public readonly string $payCurrency,
        public readonly string $network,
        public readonly string $transactionHash,
        public readonly string $updated,
    ) {
    }

    /**
     * @return self|null null when the body is not a JSON object with a payment
     */
    public static function fromJson(string $body): ?self
    {
        // Numbers become strings, so an amount and an ID keep each digit.
        $body = (string) preg_replace_callback(
            '/"(?:[^"\\\\]++|\\\\.)*+"|-?\d[\d.eE+-]*/s',
            static fn (array $token): string => $token[0][0] === '"' ? $token[0] : '"' . $token[0] . '"',
            $body
        );
        $data = json_decode($body, true, 64);

        if (!\is_array($data)) {
            return null;
        }

        $text   = static fn (string $key): string => \is_string($data[$key] ?? null) ? $data[$key] : '';
        $id     = $text('payment_id');
        $status = $text('payment_status');

        if (preg_match('/^\d{1,20}$/D', $id) !== 1 || preg_match('/^[a-z_-]{1,32}$/D', $status) !== 1) {
            return null;
        }

        return new self(
            $id,
            $status,
            $text('order_id'),
            $text('invoice_id'),
            self::decimal($text('price_amount')),
            strtoupper($text('price_currency')),
            self::decimal($text('pay_amount')),
            self::decimal($text('actually_paid')),
            $text('pay_currency'),
            $text('network'),
            $text('payin_hash'),
            $text('updated_at'),
        );
    }

    /**
     * A number without an exponent and without zeros at the end: 1.50e-7 is "0.00000015". Other text gives "".
     */
    public static function decimal(string $value): string
    {
        if (preg_match('/^(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d{1,2}))?$/D', $value, $part) !== 1) {
            return '';
        }

        $digits = $part[1] . ($part[2] ?? '');
        $point  = \strlen($part[1]) + (int) ($part[3] ?? 0);

        if ($point < 1) {
            $digits = str_repeat('0', 1 - $point) . $digits;
            $point  = 1;
        }

        $digits   = str_pad($digits, $point, '0');
        $whole    = ltrim(substr($digits, 0, $point), '0');
        $fraction = rtrim(substr($digits, $point), '0');

        return ($whole === '' ? '0' : $whole) . ($fraction === '' ? '' : '.' . $fraction);
    }
}
