<?php
declare(strict_types=1);

namespace Maestr\Checkout;

class Client
{
    private const ORIGIN = 'https://pay.maestr.com';
    private const ORDER = '/^[A-Za-z0-9_-]{3,96}$/D';
    private const ID = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D';
    private const REFERENCE = '/^MSTR-[0-9]{8}-[A-F0-9]{12}$/D';

    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $workspaceId,
        private readonly string $environment = 'test'
    ) {
        self::check(preg_match('/^[!-~]{1,512}$/D', $apiKey)
            && preg_match('/^[A-Za-z0-9_-]{1,120}$/D', $workspaceId)
            && in_array($environment, ['test', 'live'], true), 'configuration');
    }

    public function __debugInfo(): array
    {
        return ['environment' => $this->environment];
    }

    public function __serialize(): array
    {
        throw new MaestrException('configuration');
    }

    private static function check(bool $valid, string $reason = 'mismatch'): void
    {
        if (!$valid) {
            throw new MaestrException($reason);
        }
    }

    private static function valid(mixed $value, string $pattern): bool
    {
        return is_string($value) && (bool) preg_match($pattern, $value);
    }

    private static function minor(mixed $value): bool
    {
        return is_int($value) && $value > 0 && $value <= 7_000_000;
    }

    private static function returnUrl(mixed $value): string
    {
        self::check(is_string($value) && strlen($value) <= 2048 && str_starts_with($value, 'https://')
            && !preg_match('/[\x00-\x20\x7f#\\\\]/', $value) && filter_var($value, FILTER_VALIDATE_URL), 'input');
        $parts = parse_url($value);
        self::check(is_array($parts) && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']), 'input');
        return $value;
    }

    /** Override only in a local test double. The SDK always calls a fixed API origin. */
    protected function request(string $path, ?array $payload = null, ?string $idempotency = null): array
    {
        $headers = ['Accept: application/json', 'X-API-Key: ' . $this->apiKey];
        if ($idempotency !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotency;
        }
        $handle = curl_init(self::ORIGIN . '/api/v1/' . $path);
        if (!$handle) {
            throw new MaestrException('network');
        }
        $raw = '';
        $tooLarge = false;
        $options = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$raw, &$tooLarge): int {
                if (strlen($raw) + strlen($chunk) > 1048576) {
                    $tooLarge = true;
                    return 0;
                }
                $raw .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        $ok = curl_setopt_array($handle, $options) && curl_exec($handle) !== false;
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        self::check(!$tooLarge, 'response');
        self::check($ok, 'network');
        if ($status < 200 || $status >= 300) {
            throw new MaestrException('http', $status);
        }
        try {
            $response = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new MaestrException('response');
        }
        self::check(is_array($response) && !array_is_list($response), 'response');
        return $response;
    }

    public function workspace(): array
    {
        $result = $this->request('merchant');
        self::check(($result['id'] ?? null) === $this->workspaceId
            && ($result['payment_environment'] ?? null) === $this->environment
            && ($result['is_active'] ?? null) === true && ($result['currency'] ?? null) === 'EGP'
            && is_array($result['allowed_payment_methods'] ?? null)
            && in_array('instapay', $result['allowed_payment_methods'], true), 'workspace');
        return $result;
    }

    public function availability(mixed $amount): array
    {
        self::check(is_int($amount) && $amount > 0 && $amount <= 9007199254740991, 'input');
        $this->workspace();
        $data = $this->request('payment-methods/instapay/availability', ['amount' => $amount, 'currency' => 'EGP']);
        $fee = $data['processing_fee_amount'] ?? null;
        self::check(is_bool($data['available'] ?? null) && ($data['payment_environment'] ?? null) === $this->environment
            && ($data['currency'] ?? null) === 'EGP' && ($data['principal_amount'] ?? null) === $amount
            && is_int($fee) && $fee >= 0 && is_int($data['amount'] ?? null)
            && $data['amount'] === $amount + $fee && is_array($data['reasons'] ?? null), 'response');
        if ($data['available']) {
            $quote = $data + ['method' => 'instapay', 'max_amount' => 7000000];
            $expiry = $data['expires_at'] ?? null;
            self::check($quote['method'] === 'instapay' && $quote['reasons'] === []
                && self::minor($quote['amount']) && is_int($quote['max_amount']) && $quote['amount'] <= $quote['max_amount']
                && self::valid($expiry, '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D')
                && strtotime($expiry) > time(), 'response');
        }
        return $data;
    }

    private function matches(array $payment, array $order): bool
    {
        return ($payment['payment_environment'] ?? null) === $this->environment
            && ($payment['merchant_order_id'] ?? null) === $order['merchant_order_id']
            && ($payment['amount'] ?? null) === $order['amount'] && ($payment['currency'] ?? null) === 'EGP'
            && ($payment['metadata']['maestr_workspace'] ?? null) === $this->workspaceId
            && ($payment['payment_methods'] ?? null) === ['instapay'];
    }

    public function createPayment(array $order): array
    {
        $id = $order['merchant_order_id'] ?? null;
        $locale = $order['locale'] ?? 'en';
        self::check(self::valid($id, self::ORDER) && self::minor($order['amount'] ?? null)
            && in_array($locale, ['en', 'ar'], true), 'input');
        $payload = [
            'merchant_order_id' => $id, 'amount' => $order['amount'], 'currency' => 'EGP',
            'locale' => $locale, 'payment_methods' => ['instapay'],
            'success_url' => self::returnUrl($order['success_url'] ?? null),
            'cancel_url' => self::returnUrl($order['cancel_url'] ?? null),
            'metadata' => ['maestr_workspace' => $this->workspaceId],
        ];
        $this->workspace();
        $payment = $this->request('payment-intents', $payload, 'maestr:' . $id . ':create:v1');
        self::check(self::valid($payment['id'] ?? null, self::ID)
            && self::valid($payment['payment_reference'] ?? null, self::REFERENCE)
            && $this->matches($payment, $order));
        self::check(($payment['status'] ?? null) === 'pending', 'closed');
        // Recheck the quoted total before presenting a checkout link.
        $fee = array_key_exists('processing_fee_amount', $payment) ? $payment['processing_fee_amount'] : 0;
        $total = $payment['amount_charged'] ?? null;
        self::check(is_int($fee) && $fee >= 0 && self::minor($total) && $order['amount'] + $fee === $total, 'response');
        $base = self::ORIGIN . '/checkout/' . $payment['id'];
        $url = $payment['checkout_url'] ?? null;
        self::check(is_string($url) && strlen($url) <= 4096 && !preg_match('/[\x00-\x20\x7f#\\\\]/', $url)
            && ($url === $base || str_starts_with($url, $base . '?')), 'checkout');
        return $payment;
    }

    public function getPayment(string $id): array
    {
        self::check(self::valid($id, self::ID), 'input');
        $payment = $this->request('payment-intents/' . $id);
        self::check(($payment['id'] ?? null) === $id && ($payment['payment_environment'] ?? null) === $this->environment
            && ($payment['currency'] ?? null) === 'EGP'
            && ($payment['metadata']['maestr_workspace'] ?? null) === $this->workspaceId
            && self::valid($payment['payment_reference'] ?? null, self::REFERENCE) && self::minor($payment['amount'] ?? null)
            && in_array($payment['status'] ?? null, ['pending', 'success', 'failed', 'canceled', 'refunded'], true));
        self::check(self::valid($payment['merchant_order_id'] ?? null, self::ORDER));
        $payment['checkout_url'] = null;
        return $payment;
    }

    /** Returns verified evidence for the store's atomic transaction. Never writes to an order. */
    public function confirmPayment(
        #[\SensitiveParameter] string $raw,
        string $timestamp,
        #[\SensitiveParameter] string $signature,
        #[\SensitiveParameter] string $secret,
        array $order
    ): array {
        $event = Webhook::verify($raw, $timestamp, $signature, $secret);
        self::check(($order['workspace_id'] ?? null) === $this->workspaceId
            && ($order['environment'] ?? null) === $this->environment && ($order['currency'] ?? null) === 'EGP'
            && self::valid($order['merchant_order_id'] ?? null, self::ORDER)
            && self::valid($order['payment_intent_id'] ?? null, self::ID)
            && self::valid($order['payment_reference'] ?? null, self::REFERENCE) && self::minor($order['amount'] ?? null), 'order');
        $data = $event['data'];
        self::check($event['type'] === 'payment.status_changed' && $event['environment'] === $this->environment
            && ($event['payment_intent_id'] ?? null) === $order['payment_intent_id']
            && ($event['payment_reference'] ?? null) === $order['payment_reference']
            && ($data['status'] ?? null) === 'success'
            && ($data['metadata']['maestr_workspace'] ?? null) === $this->workspaceId, 'event');
        foreach (['payment_intent_id', 'payment_reference', 'merchant_order_id', 'amount', 'currency'] as $field) {
            self::check(($data[$field] ?? null) === $order[$field], 'event');
        }
        $payment = $this->getPayment($order['payment_intent_id']);
        self::check($this->matches($payment, $order) && $payment['payment_reference'] === $order['payment_reference']
            && $payment['status'] === 'success' && ($payment['refunded_amount'] ?? null) === 0
            && ($payment['pending_refund_amount'] ?? null) === 0, 'review');
        return [
            'event_reference' => $event['event_reference'], 'payment_reference' => $payment['payment_reference'],
            'payment_intent_id' => $payment['id'], 'merchant_order_id' => $order['merchant_order_id'],
        ];
    }
}
