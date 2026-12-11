<?php

namespace Charchy\Send\Laravel\Webhooks;

use Charchy\Send\Laravel\Events;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Turns a verified event into Laravel events: `WebhookReceived` for every
 * one, then the event class for its type. A type this package doesn't know
 * yet gets `WebhookReceived` only.
 */
class WebhookEvents
{
    /** Every event type Charchy Send sends (openapi.yaml; tests/ContractTest keeps them in step). */
    public const CLASSES = [
        'email.sent' => Events\EmailSent::class,
        'email.delivered' => Events\EmailDelivered::class,
        'email.delivery_delayed' => Events\EmailDeliveryDelayed::class,
        'email.bounced' => Events\EmailBounced::class,
        'email.complained' => Events\EmailComplained::class,
        'email.failed' => Events\EmailFailed::class,
        'email.suppressed' => Events\EmailSuppressed::class,
        'email.expired' => Events\EmailExpired::class,
        'email.canceled' => Events\EmailCanceled::class,
        'domain.verified' => Events\DomainVerified::class,
        'domain.failed' => Events\DomainFailed::class,
        'account.paused' => Events\AccountPaused::class,
        'account.resumed' => Events\AccountResumed::class,
        'balance.low' => Events\BalanceLow::class,
    ];

    public function __construct(private readonly Dispatcher $events) {}

    /** @param  array<string, mixed>  $event  A verified event (WebhookVerifier::verify). */
    public function dispatch(array $event): void
    {
        $this->events->dispatch(new Events\WebhookReceived($event));

        $type = $event['type'] ?? null;
        $class = is_string($type) ? (self::CLASSES[$type] ?? null) : null;
        if ($class !== null) {
            $this->events->dispatch(new $class($event));
        }
    }
}
