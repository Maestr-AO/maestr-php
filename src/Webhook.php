<?php
declare(strict_types=1);

namespace Maestr\Checkout;

final class Webhook
{
    /** Authenticate the untouched request body, including whitespace, before parsing. */
    public static function verify(
        #[\SensitiveParameter] string $raw,
        string $timestamp,
        #[\SensitiveParameter] string $signature,
        #[\SensitiveParameter] string $secret
    ): array {
        if ($raw === '' || strlen($raw) > 1048576 || !preg_match('/^[0-9]{1,12}$/D', $timestamp)
            || abs(time() - (int) $timestamp) > 300 || !preg_match('/^sha256=[a-f0-9]{64}$/D', $signature)
            || !preg_match('/^[!-~]{1,512}$/D', $secret)
            || !hash_equals('sha256=' . hash_hmac('sha256', $timestamp . '.' . $raw, $secret), $signature)) {
            throw new MaestrException('signature');
        }
        try {
            $event = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new MaestrException('event');
        }
        $id = $event['event_reference'] ?? null;
        if (!is_array($event) || ($event['source'] ?? null) !== 'maestr' || ($event['id'] ?? null) !== $id
            || !is_string($id) || !preg_match('/^MWE-[0-9]{8}-[A-F0-9]{12}$/D', $id)
            || !is_string($event['type'] ?? null) || !is_array($event['data'] ?? null)
            || !in_array($event['environment'] ?? null, ['test', 'live'], true)
            || ($event['livemode'] ?? null) !== ($event['environment'] === 'live')) {
            throw new MaestrException('event');
        }
        return $event;
    }
}
