<?php

namespace Charchy\Send\Laravel\Webhooks;

use Charchy\Send\Laravel\Exceptions\WebhookVerificationException;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Verifies a Charchy Send webhook — the Standard Webhooks scheme
 * (standardwebhooks.com):
 *
 *     webhook-id         the event's id (`evt_…`), the same on every retry
 *     webhook-timestamp  Unix seconds when this attempt was signed
 *     webhook-signature  "v1,<base64 HMAC-SHA256 of `id.timestamp.body`>",
 *                        space-separated when two secrets sign (a rotation)
 *
 * The HMAC key is the base64-decoded part of the `whsec_…` secret. Usable
 * without the package's route:
 *
 *     $event = app(WebhookVerifier::class)->verify($request->getContent(), $request->headers);
 */
class WebhookVerifier
{
    /** The Standard Webhooks replay window, both ways. */
    public const DEFAULT_TOLERANCE_SECONDS = 300;

    private const SECRET_PREFIX = 'whsec_';

    public function __construct(
        private readonly ?string $secret,
        private readonly int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
    ) {}

    /**
     * Returns the verified event — `['id' => 'evt_…', 'type' => 'email.bounced', 'created_at' => …, 'data' => [...]]`.
     * Every `v1` signature in the header is tried (two during a secret
     * rotation), in constant time.
     *
     * @param  string  $payload  The RAW body, exactly as received: `$request->getContent()`. Never re-encoded JSON.
     * @param  HeaderBag|array<string, string|list<string>|null>  $headers  `$request->headers`, or a plain array.
     * @return array<string, mixed>
     *
     * @throws WebhookVerificationException
     */
    public function verify(string $payload, HeaderBag|array $headers): array
    {
        $key = self::secretKey($this->secret);
        $id = self::header($headers, 'webhook-id');
        $timestamp = self::header($headers, 'webhook-timestamp');
        $signatures = self::header($headers, 'webhook-signature');
        if ($id === null || $timestamp === null || $signatures === null) {
            throw new WebhookVerificationException(WebhookVerificationException::MISSING_HEADERS, 'The webhook-id, webhook-timestamp and webhook-signature headers are required.');
        }
        if (! ctype_digit($timestamp)) {
            throw new WebhookVerificationException(WebhookVerificationException::INVALID_TIMESTAMP, 'webhook-timestamp is not Unix seconds.');
        }
        if (abs(Carbon::now()->getTimestamp() - (int) $timestamp) > $this->toleranceSeconds) {
            throw new WebhookVerificationException(WebhookVerificationException::TIMESTAMP_OUT_OF_RANGE, "webhook-timestamp is more than {$this->toleranceSeconds} seconds from now: refused as a possible replay.");
        }

        $expected = hash_hmac('sha256', "{$id}.{$timestamp}.{$payload}", $key, true);
        $matched = false;
        foreach (explode(' ', $signatures) as $entry) {
            [$version, $signature] = array_pad(explode(',', $entry, 2), 2, '');
            $received = base64_decode($signature, true);
            // No early exit: every entry is compared, each in constant time.
            if ($version === 'v1' && $received !== false && hash_equals($expected, $received)) {
                $matched = true;
            }
        }
        if (! $matched) {
            throw new WebhookVerificationException(WebhookVerificationException::INVALID_SIGNATURE, 'No webhook-signature matches this body and secret. Check CHARCHY_WEBHOOK_SECRET, and verify the raw body exactly as received: re-encoded JSON never matches.');
        }

        $event = json_decode($payload, true);
        if (! is_array($event) || ($event !== [] && array_is_list($event))) {
            throw new WebhookVerificationException(WebhookVerificationException::INVALID_PAYLOAD, 'The signed body is not a JSON object.');
        }

        /** @var array<string, mixed> $event */
        return $event;
    }

    /** The base64 HMAC-SHA256 of `id.timestamp.payload` — what `webhook-signature` carries after `v1,`. */
    public static function sign(string $secret, string $id, int|string $timestamp, string $payload): string
    {
        return base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$payload}", self::secretKey($secret), true));
    }

    private static function secretKey(?string $secret): string
    {
        $secret = trim((string) $secret);
        if ($secret === '') {
            throw new WebhookVerificationException(WebhookVerificationException::MISSING_SECRET, 'No webhook secret. Set CHARCHY_WEBHOOK_SECRET (whsec_…) from Webhooks in the Charchy dashboard.');
        }
        $encoded = str_starts_with($secret, self::SECRET_PREFIX) ? substr($secret, strlen(self::SECRET_PREFIX)) : $secret;
        $key = base64_decode($encoded, true);
        if ($key === false || $key === '') {
            throw new WebhookVerificationException(WebhookVerificationException::INVALID_SECRET, 'CHARCHY_WEBHOOK_SECRET is not a whsec_… secret. Copy it from Webhooks in the Charchy dashboard.');
        }

        return $key;
    }

    /** @param  HeaderBag|array<string, string|list<string>|null>  $headers */
    private static function header(HeaderBag|array $headers, string $name): ?string
    {
        if ($headers instanceof HeaderBag) {
            $value = $headers->get($name);
        } else {
            $value = null;
            foreach ($headers as $key => $candidate) {
                if (strtolower((string) $key) === $name) {
                    $value = is_array($candidate) ? implode(' ', $candidate) : $candidate;
                    break;
                }
            }
        }
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }
}
