<?php

namespace Charchy\Send\Laravel\Testing;

use Charchy\Send\Laravel\Webhooks\WebhookVerifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Signed webhook headers for your own feature tests:
 *
 *     $event = ['id' => 'evt_test', 'type' => 'email.bounced', 'created_at' => now()->toIso8601String(), 'data' => [...]];
 *
 *     $this->postJson('/charchy/webhook', $event, WebhookSigner::headers($event))->assertNoContent();
 *
 * An array payload is signed as `json_encode($payload)` — the bytes
 * `postJson()` sends. The secret defaults to `charchy-send.webhooks.secret`.
 */
final class WebhookSigner
{
    /**
     * @param  array<string, mixed>|string  $payload
     * @return array{webhook-id: string, webhook-timestamp: string, webhook-signature: string}
     */
    public static function headers(array|string $payload, ?string $secret = null, ?string $id = null, ?int $timestamp = null): array
    {
        $body = is_string($payload) ? $payload : (string) json_encode($payload);
        $id ??= is_array($payload) && is_string($payload['id'] ?? null) ? $payload['id'] : 'evt_'.Str::lower(Str::random(24));
        $timestamp ??= Carbon::now()->getTimestamp();
        $secret ??= config('charchy-send.webhooks.secret');

        return [
            'webhook-id' => $id,
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => 'v1,'.WebhookVerifier::sign(is_string($secret) ? $secret : '', $id, $timestamp, $body),
        ];
    }
}
