<?php

namespace Charchy\Send\Laravel;

use Charchy\Send\Laravel\Exceptions\CharchySendException;
use Charchy\Send\Laravel\Http\ApiClient;
use Charchy\Send\Laravel\Testing\TestAddress;

/**
 * The Charchy Send client — `CharchySend::emails()->send([...])` through the
 * facade, or injected:
 *
 *     public function handle(CharchySend $charchy): void
 *     {
 *         $charchy->emails()->send([...], idempotencyKey: "receipt/{$order->id}");
 *     }
 *
 * Creating it never needs the key: it is checked when a request is made, so
 * `php artisan config:cache`, `route:list` and deploys without secrets work.
 */
class CharchySend
{
    /** This package's version, sent in the User-Agent. Kept equal to CHANGELOG.md by a test. */
    public const VERSION = '0.1.0';

    private readonly Emails $emails;

    private readonly Images $images;

    public function __construct(
        private readonly ApiClient $api,
        ?string $defaultFrom = null,
    ) {
        $this->emails = new Emails($api, $defaultFrom);
        $this->images = new Images($api);
    }

    /** Send, batch, read, list, reschedule and cancel emails. */
    public function emails(): Emails
    {
        return $this->emails;
    }

    /** Host images on files.charchy.krd. */
    public function images(): Images
    {
        return $this->images;
    }

    /**
     * `GET /v1/usage` — plan emails, credits, today's cap, the rate limit and
     * test sends. Any key may call it.
     *
     * @return array{plan: array<string, mixed>|null, credits: array<string, mixed>|null, daily: array<string, mixed>, rate_limit: array<string, mixed>, test: array<string, mixed>}
     *
     * @throws CharchySendException
     */
    public function usage(): array
    {
        /** @phpstan-ignore return.type */
        return $this->api->request('GET', '/usage');
    }

    /** `test` (a `chy_test_` key: never sends), `live`, or null while CHARCHY_SEND_KEY is unset or malformed. */
    public function mode(): ?string
    {
        return $this->api->mode();
    }

    /** A magic address with a known outcome: `testAddress('bounced', 'signup')` → `bounced+signup@sim.charchy.krd`. */
    public function testAddress(string $outcome, ?string $label = null): string
    {
        return TestAddress::for($outcome, $label);
    }
}
