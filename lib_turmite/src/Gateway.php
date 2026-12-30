<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Turmite\Joomla;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;

/**
 * The payment method of one shop: it makes the invoices and applies the payment updates.
 */
final class Gateway
{
    /** An open invoice must have this many seconds left to be used again. */
    private const TIME_TO_PAY = 600;

    private readonly Store $store;

    public function __construct(
        private readonly ShopInterface $shop,
        private readonly string $url,
        private readonly string $apiKey,
        private readonly string $ipnSecret,
    ) {
        $this->store = new Store(Factory::getContainer()->get(DatabaseInterface::class), $shop->getKey());
        self::loadLanguage();
    }

    /**
     * Whether the merchant filled in all settings. Without them, customers must not see the payment method.
     */
    public function isReady(): bool
    {
        return self::cleanUrl($this->url) !== '' && $this->apiKey !== '' && $this->ipnSecret !== '';
    }

    /**
     * A site URL without the slash at the end, or "" when the value is no http or https URL.
     */
    public static function cleanUrl(string $url): string
    {
        $url   = rtrim(trim($url), '/');
        $parts = parse_url($url) ?: [];

        if (
            !\in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])
        ) {
            return '';
        }

        return $url;
    }

    /**
     * Gives the URL of the page where the customer pays. An open invoice for the same order and total is used again.
     *
     * @throws ApiException when the Turmite server makes no invoice. The reason is in the log already.
     */
    public function getPaymentUrl(Order $order, string $ipnUrl, string $successUrl, string $cancelUrl): string
    {
        return $this->store->locked($order->id, function () use ($order, $ipnUrl, $successUrl, $cancelUrl): string {
            $open = $this->getOpenInvoiceUrl($order);

            if ($open !== null) {
                return $open;
            }

            try {
                $invoice = (new Api(self::cleanUrl($this->url), $this->apiKey))->createInvoice([
                    'price_amount'      => $order->amount,
                    'price_currency'    => strtolower($order->currency),
                    'order_id'          => (string) $order->id,
                    'order_description' => Text::sprintf('LIB_TURMITE_ORDER_NUMBER', $order->number),
                    'ipn_callback_url'  => $ipnUrl,
                    'success_url'       => $successUrl,
                    'cancel_url'        => $cancelUrl,
                ]);
            } catch (ApiException $e) {
                self::log(
                    \sprintf('No invoice for the order %d. HTTP status %d, code "%s": %s', $order->id, $e->status, $e->errorCode, $e->getMessage())
                );

                throw $e;
            }

            $this->store->addInvoice($order, $invoice);

            return $invoice['url'];
        });
    }

    /**
     * Payment page of an order that the customer can still pay.
     */
    public function getOpenInvoiceUrl(Order $order): ?string
    {
        $invoice = $this->store->getInvoices($order->id)[0] ?? null;

        if (
            $invoice === null || !$order->isOpen || $order->isPaid
            || $invoice['amount'] !== $order->amount || $invoice['currency'] !== $order->currency
        ) {
            return null;
        }

        return $this->isPartiallyPaid($order->id) || (int) $invoice['expires'] > time() + self::TIME_TO_PAY ? $invoice['invoice_url'] : null;
    }

    /**
     * Whether the customer sent only a part of the amount.
     */
    public function isPartiallyPaid(int $orderId): bool
    {
        // Updates can arrive in another order than Turmite made them.
        $events = $this->store->getEvents($orderId);
        usort($events, static fn (array $a, array $b): int => strcmp($a['payment_updated'], $b['payment_updated']));

        return $events && end($events)['status'] === 'partially_paid';
    }

    /**
     * Answers a payment update (IPN) and ends the request. The sender has no session: the signature protects this endpoint.
     */
    public function answerIpn(): never
    {
        $app       = Factory::getApplication();
        $server    = $app->getInput()->server;
        $body      = (string) file_get_contents('php://input');
        $timestamp = $server->getString('HTTP_X_TURMITE_TIMESTAMP', '');
        $signature = $server->getString('HTTP_X_TURMITE_SIGNATURE', '');

        [$status, $error] = $this->handleIpn($body, $timestamp, $signature);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($error === '' ? ['ok' => true] : ['ok' => false, 'error' => $error]);
        $app->close();
    }

    /**
     * @return array{int, string} HTTP status and error text
     */
    private function handleIpn(string $body, string $timestamp, string $signature): array
    {
        if (!Signature::verify($body, $timestamp, $signature, $this->ipnSecret)) {
            return [401, 'bad signature'];
        }

        if (!\is_array(json_decode($body, true))) {
            return [400, 'bad json'];
        }

        $payment = Payment::fromJson($body);

        if ($payment === null) {
            // A test event has no payment.
            return [200, ''];
        }

        try {
            return $this->apply($payment) ? [200, ''] : [404, 'order not found'];
        } catch (\Throwable $e) {
            self::log(\sprintf('The update of the payment %s for the order "%s" failed: %s', $payment->id, $payment->orderId, $e->getMessage()));

            return [500, 'internal error'];
        }
    }

    /**
     * @return bool false when the shop has no such order
     */
    private function apply(Payment $payment): bool
    {
        if (preg_match('/^\d{1,10}$/D', $payment->orderId) !== 1) {
            return false;
        }

        return $this->store->locked((int) $payment->orderId, function () use ($payment): bool {
            $order = $this->shop->getOrder((int) $payment->orderId);

            if ($order === null) {
                return false;
            }

            $events = $this->store->getEvents($order->id);

            foreach ($events as $event) {
                if (
                    $event['payment_id'] === $payment->id && $event['status'] === $payment->status
                    && $event['received'] === $payment->received
                ) {
                    if ($event['applied'] !== '1') {
                        // An error stopped this change the first time.
                        $this->change((int) $event['id'], $order, Decision::fromEvent($event), $payment);
                    }

                    return true;
                }
            }

            $decision = $this->decide($payment, $order, $events);
            $this->change($this->store->addEvent($order->id, $payment, $decision), $order, $decision, $payment);

            return true;
        });
    }

    /**
     * @param array<int, array<string, string>> $events
     */
    private function decide(Payment $payment, Order $order, array $events): Decision
    {
        $seen    = [];
        $paidBy  = [];
        $wasHeld = false;

        foreach ($events as $event) {
            $seen[$event['payment_id']] = max($seen[$event['payment_id']] ?? '', $event['payment_updated']);
            $wasHeld                    = $wasHeld || $event['action'] === Decision::HOLD;

            if ($event['action'] === Decision::PAY) {
                $paidBy[] = $event['payment_id'];
            }
        }

        $state = $wasHeld ? Decision::STATE_HOLD : Decision::STATE_WAITING;

        return Decision::make(
            $payment,
            $order->amount,
            $order->currency,
            array_column($this->store->getInvoices($order->id), 'invoice_id'),
            $order->isOpen ? $state : Decision::STATE_OTHER,
            $order->isPaid || $paidBy !== [],
            \in_array($payment->id, $paidBy, true),
            $seen
        );
    }

    private function change(int $eventId, Order $order, Decision $decision, Payment $payment): void
    {
        if ($decision->action !== Decision::NONE || $decision->note !== '') {
            $this->shop->update($order, $decision, $payment, self::describe($decision, $payment));
        }

        $this->store->setApplied($eventId);
    }

    /**
     * Text for the history of the order.
     */
    private static function describe(Decision $decision, Payment $payment): string
    {
        $text = Text::sprintf(
            'LIB_TURMITE_EVENT',
            $payment->id,
            $payment->status,
            $payment->received,
            $payment->payAmount,
            strtoupper($payment->payCurrency)
        );

        if ($payment->transactionHash !== '') {
            $text .= ' ' . Text::sprintf('LIB_TURMITE_TRANSACTION', $payment->transactionHash);
        }

        if ($decision->note !== '') {
            $text .= ' ' . Text::_('LIB_TURMITE_NOTE_' . strtoupper($decision->note));
        }

        return $decision->mismatch ? $text . ' (' . implode(', ', $decision->mismatch) . ')' : $text;
    }

    public static function loadLanguage(): void
    {
        Factory::getApplication()->getLanguage()->load('lib_turmite', JPATH_LIBRARIES . '/turmite');
    }

    /**
     * Writes to administrator/logs/turmite.php.
     */
    private static function log(string $message): void
    {
        Log::addLogger(['text_file' => 'turmite.php'], Log::ALL, ['turmite']);
        Log::add($message, Log::ERROR, 'turmite');
    }
}
