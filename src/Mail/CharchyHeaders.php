<?php

namespace Charchy\Send\Laravel\Mail;

use Charchy\Send\Laravel\Support\ApiDate;
use DateTimeInterface;
use Illuminate\Mail\Mailables\Headers;
use Symfony\Component\Mime\Email;

/**
 * The headers a Mailable or notification sets to steer its send through the
 * `charchy` mailer. The transport reads them and never forwards them.
 *
 *     public function headers(): Headers
 *     {
 *         return CharchyHeaders::make(
 *             idempotencyKey: "order-shipped/{$this->order->id}",
 *             expiresAt: now()->addHour(),
 *         );
 *     }
 *
 * Tags come from the Envelope's `metadata` (and `tags`); see the README.
 */
final class CharchyHeaders
{
    /** Sent as the `Idempotency-Key` request header. */
    public const IDEMPOTENCY_KEY = 'X-Charchy-Idempotency-Key';

    /** Sent as `scheduled_at` (ISO 8601; up to 7 days ahead, Growth plan or higher). */
    public const SCHEDULED_AT = 'X-Charchy-Scheduled-At';

    /** Sent as `expires_at` (ISO 8601): dropped and refunded if it can't leave by then. */
    public const EXPIRES_AT = 'X-Charchy-Expires-At';

    /** Set by the transport on the sent message: the email's `em_…` id. */
    public const EMAIL_ID = 'X-Charchy-Email-Id';

    /** The control headers above that are read and never forwarded, lower-cased. */
    public const CONTROL_HEADERS = ['x-charchy-idempotency-key', 'x-charchy-scheduled-at', 'x-charchy-expires-at', 'x-charchy-email-id'];

    /**
     * A Mailable's `headers()`.
     *
     * @param  array<string, string>  $text  Your own headers, forwarded as the API's `headers` (e.g. `X-Entity-Ref-ID`).
     * @param  list<string>  $references
     */
    public static function make(
        ?string $idempotencyKey = null,
        DateTimeInterface|string|null $scheduledAt = null,
        DateTimeInterface|string|null $expiresAt = null,
        array $text = [],
        ?string $messageId = null,
        array $references = [],
    ): Headers {
        return new Headers(
            messageId: $messageId,
            references: $references,
            text: self::values($idempotencyKey, $scheduledAt, $expiresAt) + $text,
        );
    }

    /**
     * The same, on a Symfony message — for a notification's `MailMessage`:
     *
     *     ->withSymfonyMessage(fn (Email $message) => CharchyHeaders::apply($message, idempotencyKey: "welcome/{$user->id}"))
     */
    public static function apply(
        Email $message,
        ?string $idempotencyKey = null,
        DateTimeInterface|string|null $scheduledAt = null,
        DateTimeInterface|string|null $expiresAt = null,
    ): Email {
        foreach (self::values($idempotencyKey, $scheduledAt, $expiresAt) as $name => $value) {
            $message->getHeaders()->remove($name);
            $message->getHeaders()->addTextHeader($name, $value);
        }

        return $message;
    }

    /** @return array<string, string> */
    private static function values(?string $idempotencyKey, DateTimeInterface|string|null $scheduledAt, DateTimeInterface|string|null $expiresAt): array
    {
        return array_filter([
            self::IDEMPOTENCY_KEY => $idempotencyKey,
            self::SCHEDULED_AT => $scheduledAt === null ? null : ApiDate::format($scheduledAt, 'scheduled_at'),
            self::EXPIRES_AT => $expiresAt === null ? null : ApiDate::format($expiresAt, 'expires_at'),
        ], fn ($value) => $value !== null);
    }
}
