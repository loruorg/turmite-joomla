<?php

/**
 * Unit tests without a framework and without Joomla. Run: php tests/unit.php
 * The signatures in fixtures/ come from the signing code of the Turmite server.
 */

declare(strict_types=1);

use Turmite\Joomla\Decision;
use Turmite\Joomla\Payment;
use Turmite\Joomla\Signature;

\define('_JEXEC', 1);
require __DIR__ . '/../lib_turmite/src/Signature.php';
require __DIR__ . '/../lib_turmite/src/Payment.php';
require __DIR__ . '/../lib_turmite/src/Decision.php';

$failures = 0;

function check(string $name, mixed $want, mixed $got): void
{
    global $failures;

    if ($want === $got) {
        echo "ok    $name\n";

        return;
    }

    ++$failures;
    echo "FAIL  $name: want " . json_encode($want) . ', got ' . json_encode($got) . "\n";
}

foreach (json_decode((string) file_get_contents(__DIR__ . '/fixtures/signatures.json'), true, 512, JSON_THROW_ON_ERROR) as $case) {
    ['name' => $name, 'body' => $body, 'secret' => $secret, 'signature_v1' => $signature] = $case;

    $time = (int) $case['timestamp'];
    $zero = 'v1=' . str_repeat('0', 64);
    check("$name: signature", true, Signature::verify($body, (string) $time, $signature, $secret, $time));
    check("$name: 300 s late", true, Signature::verify($body, (string) $time, $signature, $secret, $time + 300));
    check("$name: 301 s late", false, Signature::verify($body, (string) $time, $signature, $secret, $time + 301));
    check("$name: 301 s early", false, Signature::verify($body, (string) $time, $signature, $secret, $time - 301));
    check("$name: second of two values", true, Signature::verify($body, (string) $time, "$zero, $signature", $secret, $time));
    check("$name: wrong signature", false, Signature::verify($body, (string) $time, $zero, $secret, $time));
    check("$name: no signature", false, Signature::verify($body, (string) $time, '', $secret, $time));
    check("$name: other body", false, Signature::verify("$body ", (string) $time, $signature, $secret, $time));
    check("$name: other time", false, Signature::verify($body, (string) ($time + 1), $signature, $secret, $time));
    check("$name: time with a line end", false, Signature::verify($body, "$time\n", $signature, $secret, $time));
    check("$name: wrong secret", false, Signature::verify($body, (string) $time, $signature, 'wrong', $time));
    check("$name: empty secret", false, Signature::verify($body, (string) $time, 'v1=' . hash_hmac('sha256', "$time.$body", ''), '', $time));
}

foreach (['100.0' => '100', '25.50' => '25.5', '1e-7' => '0.0000001', '1.234e-6' => '0.000001234', '1.5E2' => '150', '0.0' => '0', '-1' => '', 'x' => ''] as $value => $want) {
    check("decimal $value", $want, Payment::decimal((string) $value));
}

$payment = Payment::fromJson('{"payment_id": 18446744073709551615, "payment_status": "finished", "invoice_id": 9, "price_amount": 100.0,
    "price_currency": "usd", "actually_paid": 1.5e-7, "payin_hash": null, "order_id": "12", "order_description": "Order \"1.50\" 2.0"}');
check('large payment ID', '18446744073709551615', $payment->id);
check('amount', '100', $payment->priceAmount);
check('small amount', '0.00000015', $payment->received);
check('no hash', '', $payment->transactionHash);
check('test event', null, Payment::fromJson('{"event": "test", "data": {"message": "Test event from Turmite."}}'));
check('payment ID that is no number', null, Payment::fromJson('{"payment_id": "12x", "payment_status": "finished"}'));
check('not JSON', null, Payment::fromJson('nope'));

/**
 * @param array<string, mixed>  $change Fields of the payment update
 * @param array<string, string> $seen
 */
function decide(array $change = [], string $state = Decision::STATE_WAITING, bool $wasPaid = false, bool $paidByThis = false, array $seen = []): string
{
    $payment = Payment::fromJson(json_encode($change + [
        'payment_id' => 50, 'payment_status' => 'finished', 'invoice_id' => 9, 'price_amount' => 12.5, 'price_currency' => 'eur',
        'updated_at' => '2027-01-01T00:00:00.000Z',
    ]));
    $decision = Decision::make($payment, '12.50', 'EUR', ['8', '9'], $state, $wasPaid, $paidByThis, $seen);

    return $decision->action . ':' . $decision->note . ':' . implode(',', $decision->mismatch);
}

$hold  = Decision::STATE_HOLD;
$other = Decision::STATE_OTHER;
$newer = ['60' => '2027-01-01T00:00:00.000Z'];
check('paid', 'pay::', decide());
check('paid after a part', 'pay::', decide(state: $hold));
check('paid after the order was canceled', 'pay::', decide(state: $other));
check('paid with an older payment', 'pay::', decide(seen: $newer));
check('more money', 'none:more:', decide(state: $other, wasPaid: true, paidByThis: true));
check('second payment', 'none:double:', decide(state: $other, wasPaid: true));
check('waiting', 'none::', decide(['payment_status' => 'waiting']));
check('confirming', 'none::', decide(['payment_status' => 'confirming']));
check('confirmed', 'none::', decide(['payment_status' => 'confirmed']));
check('part', 'hold:partial:', decide(['payment_status' => 'partially_paid']));
check('part again', 'none:partial:', decide(['payment_status' => 'partially_paid'], $hold));
check('part after the payment', 'none::', decide(['payment_status' => 'partially_paid'], $other, true));
check('part of an older payment', 'none:older:', decide(['payment_status' => 'partially_paid'], seen: $newer));
check('expired', 'cancel::', decide(['payment_status' => 'expired']));
check('expired after a part', 'none::', decide(['payment_status' => 'expired'], $hold));
check('expired after the payment', 'none::', decide(['payment_status' => 'expired'], $other, true));
check('older payment expired', 'none:older:', decide(['payment_status' => 'expired'], seen: $newer));
check('failed', 'fail::', decide(['payment_status' => 'failed']));
check('refunded', 'refund::', decide(['payment_status' => 'refunded'], $other, true, true));
check('another payment refunded', 'none::', decide(['payment_status' => 'refunded'], $other, true));
check('part refunded', 'refund::', decide(['payment_status' => 'refunded'], $hold));
check('paid, but the refund came first', 'none:late:', decide(seen: ['50' => '2027-01-02T00:00:00.000Z']));
check('wrong amount', 'hold:mismatch:price_amount', decide(['price_amount' => 0.01]));
check('wrong currency', 'hold:mismatch:price_currency', decide(['price_currency' => 'usd']));
check('wrong invoice', 'hold:mismatch:invoice_id', decide(['invoice_id' => 1]));
check('no invoice', 'hold:mismatch:invoice_id', decide(['invoice_id' => null]));
check('wrong amount after the payment', 'none:mismatch:price_amount', decide(['price_amount' => 1], $other, true));

echo $failures === 0 ? "All tests passed.\n" : "$failures tests failed.\n";
exit($failures === 0 ? 0 : 1);
