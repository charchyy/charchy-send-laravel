<?php

namespace Charchy\Send\Laravel\Exceptions;

use RuntimeException;

/**
 * A webhook request must be refused. `$reason` says why; answer `400`,
 * except for the two misconfiguration reasons (the secret), which are your
 * endpoint's fault — answer `500` so Charchy Send retries once it is fixed.
 */
class WebhookVerificationException extends RuntimeException
{
    /** CHARCHY_WEBHOOK_SECRET is not set. */
    public const MISSING_SECRET = 'missing_secret';

    /** The secret is not a `whsec_…` secret. */
    public const INVALID_SECRET = 'invalid_secret';

    /** webhook-id, webhook-timestamp or webhook-signature is missing. */
    public const MISSING_HEADERS = 'missing_headers';

    /** webhook-timestamp is not Unix seconds. */
    public const INVALID_TIMESTAMP = 'invalid_timestamp';

    /** webhook-timestamp is more than the tolerance (5 minutes) from now: a possible replay. */
    public const TIMESTAMP_OUT_OF_RANGE = 'timestamp_out_of_range';

    /** No signature matches the body and the secret. */
    public const INVALID_SIGNATURE = 'invalid_signature';

    /** The signed body is not a JSON object. */
    public const INVALID_PAYLOAD = 'invalid_payload';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    /** The secret is missing or malformed: the endpoint's fault, not the request's. */
    public function isMisconfiguration(): bool
    {
        return $this->reason === self::MISSING_SECRET || $this->reason === self::INVALID_SECRET;
    }
}
