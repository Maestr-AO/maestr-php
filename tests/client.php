<?php
declare(strict_types=1);

use Maestr\Checkout\Client;
use Maestr\Checkout\MaestrException;
use Maestr\Checkout\Webhook;

require getenv('MAESTR_TEST_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php';

final class Sample extends Client
{
    public array $responses = [];
    public array $calls = [];

    protected function request(string $path, ?array $payload = null, ?string $idempotency = null): array
    {
        $this->calls[] = [$path, $payload, $idempotency];
        if (!$this->responses) {
            throw new RuntimeException('Unexpected request');
        }
        return array_shift($this->responses);
    }
}

$checks = 0;
function check(bool $condition): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException('Check failed after ' . $checks);
    }
    ++$checks;
}
function rejects(Closure $operation): void
{
    try {
        $operation();
    } catch (MaestrException $error) {
        check(!str_contains($error->getMessage(), 'private'));
        return;
    }
    throw new RuntimeException('Expected MaestrException');
}
function signEvent(array $event, string $secret, int $shift = 0): array
{
    $body = json_encode($event, JSON_THROW_ON_ERROR);
    $stamp = (string) (time() + $shift);
    return [$body, $stamp, 'sha256=' . hash_hmac('sha256', $stamp . '.' . $body, $secret), $secret];
}

$key = bin2hex(random_bytes(32));
$secret = bin2hex(random_bytes(32));
$sdk = new Sample($key, 'store');
$merchant = ['id' => 'store', 'payment_environment' => 'test', 'is_active' => true, 'currency' => 'EGP', 'allowed_payment_methods' => ['instapay']];
$request = ['merchant_order_id' => 'ORD-123', 'amount' => 12535, 'locale' => 'en',
    'success_url' => 'https://merchant.example/done', 'cancel_url' => 'https://merchant.example/back'];
$id = '00000000-0000-4000-8000-000000000001';
$ref = 'MSTR-20261201-ABCDEF123456';
$order = ['currency' => 'EGP', 'merchant_order_id' => 'ORD-123', 'amount' => 12535,
    'workspace_id' => 'store', 'environment' => 'test', 'payment_intent_id' => $id, 'payment_reference' => $ref];
$payment = ['id' => $id, 'amount_charged' => 12535, 'payment_reference' => $ref, 'status' => 'pending', 'amount' => 12535,
    'currency' => 'EGP', 'payment_environment' => 'test', 'merchant_order_id' => 'ORD-123',
    'metadata' => ['maestr_workspace' => 'store'], 'payment_methods' => ['instapay'],
    'refunded_amount' => 0, 'pending_refund_amount' => 0, 'checkout_url' => 'https://pay.maestr.com/checkout/' . $id];
$settled = ['status' => 'success'] + $payment;
$event = ['event_reference' => 'MWE-20261201-123456ABCDEF', 'id' => 'MWE-20261201-123456ABCDEF',
    'source' => 'maestr', 'type' => 'payment.status_changed', 'environment' => 'test', 'livemode' => false,
    'payment_intent_id' => $id, 'payment_reference' => $ref, 'data' => ['status' => 'success', 'metadata' => $payment['metadata']] + $order];
check(!str_contains(print_r($sdk, true), $key));
rejects(fn() => serialize($sdk));
foreach ([['amount' => true], ['amount' => 1.5], ['amount' => 0], ['amount' => 7000001],
    ['merchant_order_id' => "order\nID"], ['locale' => 'zz'], ['cancel_url' => 'javascript:bad'],
    ['success_url' => 'https://a:b@shop.example']] as $bad) {
    rejects(fn() => $sdk->createPayment($bad + $request));
}
check(!$sdk->calls);
$sdk->responses = [$merchant, $payment, $merchant, $payment];
check($sdk->createPayment($request)['id'] === $sdk->createPayment($request)['id']);
check($sdk->calls[1] === $sdk->calls[3] && $sdk->calls[1][2] === 'maestr:ORD-123:create:v1');
foreach ([['id' => 'other'], ['payment_environment' => 'live'], ['is_active' => false], ['allowed_payment_methods' => []]] as $bad) {
    $sdk->responses = [$bad + $merchant];
    rejects(fn() => $sdk->createPayment($request));
}
$sdk->responses = [$merchant, ['checkout_url' => 'https://pay.maestr.com.example/orders'] + $payment];
rejects(fn() => $sdk->createPayment($request));
$sdk->responses = [$merchant, ['available' => false, 'processing_fee_amount' => 100, 'amount' => 12635, 'principal_amount' => 12535,
    'payment_environment' => 'test', 'currency' => 'EGP', 'reasons' => ['outside_hours']]];
check($sdk->availability(12535)['available'] === false);
$quote = ['available' => true, 'principal_amount' => 12535, 'processing_fee_amount' => 100, 'amount' => 12635,
    'payment_environment' => 'test', 'currency' => 'EGP', 'method' => 'instapay', 'max_amount' => 7000000,
    'reasons' => [], 'expires_at' => gmdate('c', time() + 60)];
$sdk->responses = [$merchant, $quote];
check($sdk->availability(12535)['amount'] === 12635);
foreach ([['max_amount' => 12634], ['max_amount' => null], ['method' => 'card'], ['reasons' => ['outside_hours']],
    ['expires_at' => '2001-01-01T00:00:00Z'], ['expires_at' => 'later'], ['expires_at' => null]] as $bad) {
    $sdk->responses = [$merchant, $bad + $quote];
    rejects(fn() => $sdk->availability(12535));
}
$exact = ['amount' => 6999900, 'processing_fee_amount' => 100, 'amount_charged' => 7000000];
$sdk->responses = [$merchant, $exact + $payment];
check($sdk->createPayment(['amount' => $exact['amount']] + $request)['amount_charged'] === 7000000);
foreach ([['amount_charged' => 12536], ['amount_charged' => null], ['processing_fee_amount' => null],
    ['processing_fee_amount' => -1, 'amount_charged' => 12534], ['processing_fee_amount' => '0'],
    ['amount' => 6999900, 'processing_fee_amount' => 101, 'amount_charged' => 7000001]] as $bad) {
    $sdk->responses = [$merchant, $bad + $payment];
    rejects(fn() => $sdk->createPayment(['amount' => $bad['amount'] ?? 12535] + $request));
}
$sdk->responses = [$payment, ['checkout_url' => 'https://foreign.invalid'] + $payment];
check($sdk->getPayment($id)['checkout_url'] === null);
check($sdk->getPayment($id)['checkout_url'] === null);
$args = signEvent($event, $secret);
check(Webhook::verify(...$args) === $event);
[$raw, $stamp, $sig] = $args;
$before = count($sdk->calls);
foreach ([[$raw . ' ', $stamp, $sig, $secret], [$raw, $stamp, $sig, 'wrong'], [$raw, $stamp, '', $secret],
    [$raw, $stamp, $sig . "\n", $secret], signEvent($event, $secret, -315), signEvent($event, $secret, 315)] as $bad) {
    rejects(fn() => Webhook::verify(...$bad));
}
foreach ([['type' => 'endpoint.test'], ['livemode' => true], ['environment' => 'live'], ['payment_reference' => 'other'], ['source' => 'other']] as $bad) {
    rejects(fn() => $sdk->confirmPayment(...[...signEvent($bad + $event, $secret), $order]));
}
foreach ([['amount' => 12536], ['currency' => 'USD'], ['metadata' => []], ['status' => 'pending'], ['status' => 'failed']] as $bad) {
    $change = ['data' => $bad + $event['data']] + $event;
    rejects(fn() => $sdk->confirmPayment(...[...signEvent($change, $secret), $order]));
}
check(count($sdk->calls) === $before);
foreach ([['amount' => 12536], ['currency' => 'USD'], ['metadata' => null], ['payment_methods' => ['card']],
    ['status' => 'pending'], ['refunded_amount' => 100], ['pending_refund_amount' => 50], ['refunded_amount' => null]] as $bad) {
    $sdk->responses = [$bad + $settled];
    rejects(fn() => $sdk->confirmPayment(...[...$args, $order]));
}
$sdk->responses = [$settled, $settled];
$proof = $sdk->confirmPayment(...[...$args, $order]);
check($proof === $sdk->confirmPayment(...[...$args, $order]));
check($proof['event_reference'] === $event['event_reference']);
echo $checks, " checks passed\n";
