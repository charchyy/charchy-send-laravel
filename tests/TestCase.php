<?php

namespace Charchy\Send\Laravel\Tests;

use Charchy\Send\Laravel\CharchySendServiceProvider;
use Charchy\Send\Laravel\Facades\CharchySend;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    public const TEST_KEY = 'chy_test_0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    /** A whsec_ secret: base64 of 32 bytes. */
    public const WEBHOOK_SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
    }

    protected function getPackageProviders($app): array
    {
        return [CharchySendServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['CharchySend' => CharchySend::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('charchy-send.key', self::TEST_KEY);
        $app['config']->set('charchy-send.webhooks.secret', self::WEBHOOK_SECRET);
        $app['config']->set('mail.from', ['address' => 'no-reply@myapp.example', 'name' => 'My App']);
    }

    /** @return list<Request> */
    protected function sentRequests(): array
    {
        return array_map(fn (array $pair): Request => $pair[0], Http::recorded()->all());
    }

    /** @return array<string, mixed> */
    protected function sentJson(int $index = 0): array
    {
        $request = $this->sentRequests()[$index] ?? null;
        $this->assertNotNull($request, "No request #{$index} was sent.");

        /** @var array<string, mixed> */
        return json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * An API error answer.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $extra
     */
    protected static function apiError(int $status, string $code, array $headers = [], array $extra = []): PromiseInterface
    {
        return Http::response(['error' => [
            'code' => $code,
            'message' => "Message for {$code}.",
            'docs' => "https://charchy.krd/docs/errors#{$code}",
        ] + $extra], $status, $headers + ['x-request-id' => 'req_123']);
    }
}
