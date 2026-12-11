<?php

namespace Charchy\Send\Laravel\Exceptions;

use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * An error the Charchy Send API answered, or one the package hit before an
 * answer came back. Match on `$errorCode` (one of the constants below), never
 * on the message: messages are for people and may change.
 *
 * It is also a Symfony mailer transport exception, so a `failover` mailer
 * moves on to its next mailer when Charchy Send refuses an email.
 */
class CharchySendException extends RuntimeException implements TransportExceptionInterface
{
    // ─── The API's codes (openapi.yaml `ErrorCode`; tests/ContractTest keeps them in step) ───

    public const INVALID_JSON = 'invalid_json';

    public const INVALID_IDEMPOTENCY_KEY = 'invalid_idempotency_key';

    public const VALIDATION_ERROR = 'validation_error';

    public const MISSING_API_KEY = 'missing_api_key';

    public const INVALID_API_KEY = 'invalid_api_key';

    public const RESTRICTED_API_KEY = 'restricted_api_key';

    public const DOMAIN_NOT_VERIFIED = 'domain_not_verified';

    public const SENDER_NOT_ALLOWED = 'sender_not_allowed';

    public const NOT_APPROVED = 'not_approved';

    public const SENDING_PAUSED = 'sending_paused';

    public const PLAN_REQUIRED = 'plan_required';

    public const NOT_FOUND = 'not_found';

    public const IDEMPOTENCY_CONFLICT = 'idempotency_conflict';

    public const IDEMPOTENCY_IN_FLIGHT = 'idempotency_in_flight';

    public const PAYLOAD_TOO_LARGE = 'payload_too_large';

    public const INVALID_ATTACHMENT = 'invalid_attachment';

    public const TOO_MANY_RECIPIENTS = 'too_many_recipients';

    public const SCHEDULE_OUT_OF_RANGE = 'schedule_out_of_range';

    public const INSUFFICIENT_BALANCE = 'insufficient_balance';

    public const RATE_LIMIT_EXCEEDED = 'rate_limit_exceeded';

    public const DAILY_LIMIT_REACHED = 'daily_limit_reached';

    public const INTERNAL_ERROR = 'internal_error';

    public const SENDING_UNAVAILABLE = 'sending_unavailable';

    // ─── Codes only this package produces ───

    /** The request failed or timed out before Charchy Send answered. */
    public const NETWORK_ERROR = 'network_error';

    /** An answer came back that is not the API's JSON: a proxy page, a redirect, an empty body. */
    public const INVALID_RESPONSE = 'invalid_response';

    /** Every code the API can answer. */
    public const API_CODES = [
        self::INVALID_JSON,
        self::INVALID_IDEMPOTENCY_KEY,
        self::VALIDATION_ERROR,
        self::MISSING_API_KEY,
        self::INVALID_API_KEY,
        self::RESTRICTED_API_KEY,
        self::DOMAIN_NOT_VERIFIED,
        self::SENDER_NOT_ALLOWED,
        self::NOT_APPROVED,
        self::SENDING_PAUSED,
        self::PLAN_REQUIRED,
        self::NOT_FOUND,
        self::IDEMPOTENCY_CONFLICT,
        self::IDEMPOTENCY_IN_FLIGHT,
        self::PAYLOAD_TOO_LARGE,
        self::INVALID_ATTACHMENT,
        self::TOO_MANY_RECIPIENTS,
        self::SCHEDULE_OUT_OF_RANGE,
        self::INSUFFICIENT_BALANCE,
        self::RATE_LIMIT_EXCEEDED,
        self::DAILY_LIMIT_REACHED,
        self::INTERNAL_ERROR,
        self::SENDING_UNAVAILABLE,
    ];

    /** Codes only this package produces. */
    public const PACKAGE_CODES = [
        self::NETWORK_ERROR,
        self::INVALID_RESPONSE,
    ];

    private const ERRORS_DOCS = 'https://charchy.krd/docs/errors';

    private const PACKAGE_ERRORS_DOCS = 'https://github.com/charchyy/charchy-send-laravel#errors';

    /** The code's section of charchy.krd/docs/errors. */
    public readonly string $docs;

    private string $debug = '';

    /**
     * @param  string  $errorCode  One of the constants above. Match on it.
     * @param  int|null  $status  The HTTP status; null when no answer came back, or a local check failed and nothing was sent.
     * @param  string|null  $field  The request field at fault, when there is one.
     * @param  string|null  $requestId  The `x-request-id` header. Quote it to support@charchy.krd.
     * @param  int|null  $retryAfter  Seconds the API asked you to wait (`Retry-After`), when it said.
     * @param  list<array{index: int, code: string, field?: string, message: string}>  $items  A refused batch: every invalid email, by index.
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $field = null,
        ?string $docs = null,
        public readonly ?string $requestId = null,
        public readonly ?int $retryAfter = null,
        public readonly array $items = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status ?? 0, $previous);
        $this->docs = $docs ?? self::docsFor($errorCode);
    }

    /** A local check of your input failed; nothing was sent. */
    public static function invalidInput(string $field, string $message): self
    {
        return new self(self::VALIDATION_ERROR, $message, field: $field);
    }

    public static function docsFor(string $errorCode): string
    {
        return in_array($errorCode, self::PACKAGE_CODES, true)
            ? self::PACKAGE_ERRORS_DOCS
            : self::ERRORS_DOCS.'#'.$errorCode;
    }

    /** Whether the error is one of these codes: `$exception->is(CharchySendException::PLAN_REQUIRED)`. */
    public function is(string ...$codes): bool
    {
        return in_array($this->errorCode, $codes, true);
    }

    /**
     * Whether sending the same request again later may succeed: no answer,
     * `429`, `5xx` or `409 idempotency_in_flight`. A refusal (`402`, `403`,
     * `422`, …) will not change on a retry — fail the job instead.
     */
    public function isRetryable(): bool
    {
        return $this->errorCode === self::NETWORK_ERROR
            || $this->errorCode === self::IDEMPOTENCY_IN_FLIGHT
            || $this->status === 429
            || ($this->status !== null && $this->status >= 500);
    }

    /**
     * Added to the log entry when Laravel reports this exception.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return array_filter([
            'charchy_error_code' => $this->errorCode,
            'charchy_status' => $this->status,
            'charchy_field' => $this->field,
            'charchy_request_id' => $this->requestId,
            'charchy_retry_after' => $this->retryAfter,
            'charchy_docs' => $this->docs,
        ], fn ($value) => $value !== null);
    }

    public function getDebug(): string
    {
        return $this->debug;
    }

    public function appendDebug(string $debug): void
    {
        $this->debug .= $debug;
    }
}
