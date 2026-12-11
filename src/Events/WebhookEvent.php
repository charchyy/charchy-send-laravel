<?php

namespace Charchy\Send\Laravel\Events;

use Illuminate\Support\Carbon;

/**
 * A verified Charchy Send webhook. `$payload` is the event exactly as sent
 * (snake_case keys): `id`, `type`, `created_at`, `data` and, on a sample from
 * "Send test event", `test`.
 *
 * Events can arrive twice and out of order: dedupe by `id()`, order by
 * `createdAt()`, and never move a status backwards.
 */
abstract class WebhookEvent
{
    /** @param  array<string, mixed>  $payload */
    public function __construct(public readonly array $payload) {}

    /** `evt_…` — the `webhook-id` header, the same on every retry. Dedupe by it. */
    public function id(): string
    {
        return is_string($this->payload['id'] ?? null) ? $this->payload['id'] : '';
    }

    /** `email.delivered`, `domain.verified`, … */
    public function type(): string
    {
        return is_string($this->payload['type'] ?? null) ? $this->payload['type'] : '';
    }

    /** When it happened. */
    public function createdAt(): ?Carbon
    {
        return is_string($this->payload['created_at'] ?? null) ? Carbon::parse($this->payload['created_at']) : null;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        /** @var array<string, mixed> */
        return is_array($this->payload['data'] ?? null) ? $this->payload['data'] : [];
    }

    /** True on a sample from "Send test event" in the dashboard (no real email behind it). */
    public function isTestSample(): bool
    {
        return ($this->payload['test'] ?? false) === true;
    }

    protected function dataString(string $key): ?string
    {
        $value = $this->data()[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
