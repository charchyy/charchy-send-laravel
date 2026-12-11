<?php

namespace Charchy\Send\Laravel\Tests;

use Charchy\Send\Laravel\Events;
use Charchy\Send\Laravel\Exceptions\WebhookVerificationException;
use Charchy\Send\Laravel\Http\Middleware\VerifyWebhookSignature;
use Charchy\Send\Laravel\Testing\WebhookSigner;
use Charchy\Send\Laravel\Webhooks\WebhookEvents;
use Charchy\Send\Laravel\Webhooks\WebhookVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

class WebhookTest extends TestCase
{
    private const EMAIL_DATA = [
        'email_id' => 'em_8f2k1x9q4w7m3n5p6r0s2t4v',
        'from' => 'Darin Game <orders@daringaming.com>',
        'to' => ['customer@example.com'],
        'subject' => 'Your order #4821',
        'created_at' => '2026-11-16T09:00:00.120Z',
        'tags' => ['type' => 'order_confirmation'],
        'test' => false,
    ];

    /** @return array<string, mixed> */
    private static function event(string $type, array $data = self::EMAIL_DATA, string $id = 'evt_2b7k9x4m1q8w3n5p6r0s2t4v'): array
    {
        return ['id' => $id, 'type' => $type, 'created_at' => '2026-11-16T09:00:02.400Z', 'data' => $data];
    }

    /**
     * POSTs a raw body, as Charchy Send does.
     *
     * @param  array<string, string>  $headers
     */
    private function postWebhook(string $body, array $headers, string $uri = '/charchy/webhook'): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => 'Charchy-Webhooks/1.0 (+https://charchy.krd/docs/webhooks)'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', $uri, [], [], [], $server, $body);
    }

    /** @return array<string, array{0: string, 1: class-string<Events\WebhookEvent>, 2: array<string, mixed>}> */
    public static function eventTypes(): array
    {
        $email = self::EMAIL_DATA;

        return [
            'email.sent' => ['email.sent', Events\EmailSent::class, $email],
            'email.delivered' => ['email.delivered', Events\EmailDelivered::class, $email + ['recipient' => 'customer@example.com']],
            'email.delivery_delayed' => ['email.delivery_delayed', Events\EmailDeliveryDelayed::class, $email + ['recipient' => 'customer@example.com']],
            'email.bounced' => ['email.bounced', Events\EmailBounced::class, $email + ['recipient' => 'customer@example.com', 'bounce' => ['type' => 'permanent', 'sub_type' => 'no_email', 'message' => 'Gone.']]],
            'email.complained' => ['email.complained', Events\EmailComplained::class, $email + ['recipient' => 'customer@example.com']],
            'email.failed' => ['email.failed', Events\EmailFailed::class, $email + ['failed' => ['reason' => 'clinic.example is no longer verified.']]],
            'email.suppressed' => ['email.suppressed', Events\EmailSuppressed::class, $email + ['recipient' => 'old@example.com', 'suppressed' => ['reason' => 'previous_bounce']]],
            'email.expired' => ['email.expired', Events\EmailExpired::class, $email + ['expired' => ['reason' => 'It could not leave before its expires_at.']]],
            'email.canceled' => ['email.canceled', Events\EmailCanceled::class, $email],
            'domain.verified' => ['domain.verified', Events\DomainVerified::class, ['domain' => 'daringaming.com']],
            'domain.failed' => ['domain.failed', Events\DomainFailed::class, ['domain' => 'daringaming.com']],
            'account.paused' => ['account.paused', Events\AccountPaused::class, ['code' => 'bounce_rate', 'reason' => 'Too many bounces.']],
            'account.resumed' => ['account.resumed', Events\AccountResumed::class, []],
            'balance.low' => ['balance.low', Events\BalanceLow::class, ['used_percent' => 80, 'emails_left' => 2000]],
        ];
    }

    /**
     * @param  class-string<Events\WebhookEvent>  $class
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('eventTypes')]
    public function test_each_event_type_dispatches_its_own_event_and_webhook_received(string $type, string $class, array $data): void
    {
        Event::fake();
        $event = self::event($type, $data);

        $this->postJson('/charchy/webhook', $event, WebhookSigner::headers($event))->assertNoContent();

        Event::assertDispatched(Events\WebhookReceived::class, fn (Events\WebhookReceived $received) => $received->payload === $event);
        Event::assertDispatched($class, fn (Events\WebhookEvent $dispatched) => $dispatched->payload === $event && $dispatched->type() === $type);
        $this->assertSame($class, WebhookEvents::CLASSES[$type]);
    }

    public function test_an_unknown_type_dispatches_webhook_received_only(): void
    {
        Event::fake();
        $event = self::event('email.opened_someday', []);

        $this->postJson('/charchy/webhook', $event, WebhookSigner::headers($event))->assertNoContent();

        Event::assertDispatched(Events\WebhookReceived::class);
        Event::assertDispatchedTimes(Events\WebhookReceived::class, 1);
        foreach (WebhookEvents::CLASSES as $class) {
            Event::assertNotDispatched($class);
        }
    }

    public function test_the_event_classes_read_their_data(): void
    {
        $bounced = new Events\EmailBounced(self::event('email.bounced', [
            'recipient' => 'customer@example.com',
            'test' => true,
            'bounce' => ['type' => 'permanent', 'sub_type' => 'no_email', 'message' => 'Gone.', 'diagnostic_code' => 'smtp; 550 5.1.1'],
        ] + self::EMAIL_DATA));
        $this->assertSame('evt_2b7k9x4m1q8w3n5p6r0s2t4v', $bounced->id());
        $this->assertSame('email.bounced', $bounced->type());
        $this->assertSame('2026-11-16T09:00:02+00:00', $bounced->createdAt()?->toIso8601String());
        $this->assertSame('em_8f2k1x9q4w7m3n5p6r0s2t4v', $bounced->emailId());
        $this->assertSame('customer@example.com', $bounced->recipient());
        $this->assertSame('Darin Game <orders@daringaming.com>', $bounced->from());
        $this->assertSame(['customer@example.com'], $bounced->to());
        $this->assertSame('Your order #4821', $bounced->subject());
        $this->assertSame(['type' => 'order_confirmation'], $bounced->tags());
        $this->assertTrue($bounced->sentWithTestKey());
        $this->assertFalse($bounced->isTestSample());
        $this->assertTrue($bounced->isPermanent());
        $this->assertSame('no_email', $bounced->bounce()['sub_type']);

        $this->assertNull((new Events\EmailSent(self::event('email.sent')))->recipient());
        $this->assertSame('previous_complaint', (new Events\EmailSuppressed(self::event('email.suppressed', ['suppressed' => ['reason' => 'previous_complaint']])))->reason());
        $this->assertSame('x', (new Events\EmailFailed(self::event('email.failed', ['failed' => ['reason' => 'x']])))->reason());
        $this->assertSame('y', (new Events\EmailExpired(self::event('email.expired', ['expired' => ['reason' => 'y']])))->reason());
        $this->assertSame('daringaming.com', (new Events\DomainFailed(self::event('domain.failed', ['domain' => 'daringaming.com'])))->domain());
        $paused = new Events\AccountPaused(self::event('account.paused', ['code' => 'manual', 'reason' => 'Review.']) + ['test' => true]);
        $this->assertSame(['manual', 'Review.', true], [$paused->code(), $paused->reason(), $paused->isTestSample()]);
        $low = new Events\BalanceLow(self::event('balance.low', ['used_percent' => 100, 'emails_left' => 0]));
        $this->assertSame([100, 0], [$low->usedPercent(), $low->emailsLeft()]);
    }

    public function test_a_raw_body_signed_by_charchy_send_is_accepted_as_received_bytes(): void
    {
        Event::fake();
        // Spacing and key order the way the sender wrote them; re-encoding would change the bytes.
        $body = "{\"type\":\"email.delivered\", \"id\":\"evt_1\",\n \"created_at\":\"2026-11-16T09:00:02.400Z\",\"data\":{\"recipient\":\"میران@example.com\"}}";
        $timestamp = Carbon::now()->getTimestamp();
        $signature = WebhookVerifier::sign(self::WEBHOOK_SECRET, 'evt_1', $timestamp, $body);

        $this->postWebhook($body, ['webhook-id' => 'evt_1', 'webhook-timestamp' => (string) $timestamp, 'webhook-signature' => "v1,{$signature}"])
            ->assertNoContent();

        Event::assertDispatched(Events\EmailDelivered::class);
    }

    /** @return array<string, array{0: \Closure(array<string, string>, string): array{0: string, 1: array<string, string>}}> */
    public static function refusedRequests(): array
    {
        return [
            'a tampered body' => [fn (array $headers, string $body) => [str_replace('customer', 'attacker', $body), $headers]],
            'a wrong secret' => [fn (array $headers, string $body) => [$body, WebhookSigner::headers($body, 'whsec_'.base64_encode('another secret!!'), $headers['webhook-id'])]],
            'a signature from another id' => [fn (array $headers, string $body) => [$body, ['webhook-id' => 'evt_other'] + $headers]],
            'no signature header' => [fn (array $headers, string $body) => [$body, array_diff_key($headers, ['webhook-signature' => true])]],
            'no id header' => [fn (array $headers, string $body) => [$body, array_diff_key($headers, ['webhook-id' => true])]],
            'no timestamp header' => [fn (array $headers, string $body) => [$body, array_diff_key($headers, ['webhook-timestamp' => true])]],
            'a timestamp that is not Unix seconds' => [fn (array $headers, string $body) => [$body, ['webhook-timestamp' => '2026-11-16T09:00:00Z'] + $headers]],
            'an unknown signature version' => [fn (array $headers, string $body) => [$body, ['webhook-signature' => str_replace('v1,', 'v2,', $headers['webhook-signature'])] + $headers]],
            'a signature that is not base64' => [fn (array $headers, string $body) => [$body, ['webhook-signature' => 'v1,not*base64'] + $headers]],
            'an expired timestamp (a replay)' => [fn (array $headers, string $body) => [$body, WebhookSigner::headers($body, id: $headers['webhook-id'], timestamp: Carbon::now()->getTimestamp() - 301)]],
            'a timestamp too far ahead' => [fn (array $headers, string $body) => [$body, WebhookSigner::headers($body, id: $headers['webhook-id'], timestamp: Carbon::now()->getTimestamp() + 301)]],
        ];
    }

    /** @param  \Closure(array<string, string>, string): array{0: string, 1: array<string, string>}  $tamper */
    #[DataProvider('refusedRequests')]
    public function test_an_unverified_request_is_refused_with_400_and_dispatches_nothing(\Closure $tamper): void
    {
        Event::fake();
        $body = (string) json_encode(self::event('email.bounced', self::EMAIL_DATA + ['recipient' => 'customer@example.com']));
        [$body, $headers] = $tamper(WebhookSigner::headers($body, id: 'evt_2b7k9x4m1q8w3n5p6r0s2t4v'), $body);

        $this->postWebhook($body, $headers)->assertStatus(400)->assertSee('Invalid webhook');

        Event::assertNotDispatched(Events\WebhookReceived::class);
        Event::assertNotDispatched(Events\EmailBounced::class);
    }

    public function test_a_timestamp_within_five_minutes_either_way_is_accepted(): void
    {
        Event::fake();
        $body = (string) json_encode(self::event('email.sent'));

        $this->postWebhook($body, WebhookSigner::headers($body, timestamp: Carbon::now()->getTimestamp() - 299))->assertNoContent();
        $this->postWebhook($body, WebhookSigner::headers($body, timestamp: Carbon::now()->getTimestamp() + 299))->assertNoContent();
    }

    public function test_a_captured_request_replayed_later_is_refused(): void
    {
        Event::fake();
        $body = (string) json_encode(self::event('email.sent'));
        $headers = WebhookSigner::headers($body);
        $this->postWebhook($body, $headers)->assertNoContent();

        $this->travel(6)->minutes();

        $this->postWebhook($body, $headers)->assertStatus(400);
    }

    public function test_during_a_secret_rotation_either_signature_is_enough(): void
    {
        Event::fake();
        $body = (string) json_encode(self::event('email.sent'));
        $timestamp = Carbon::now()->getTimestamp();
        $old = WebhookVerifier::sign('whsec_'.base64_encode('the old secret, retired'), 'evt_1', $timestamp, $body);
        $new = WebhookVerifier::sign(self::WEBHOOK_SECRET, 'evt_1', $timestamp, $body);

        $this->postWebhook($body, ['webhook-id' => 'evt_1', 'webhook-timestamp' => (string) $timestamp, 'webhook-signature' => "v1,{$old} v1,{$new}"])
            ->assertNoContent();
        $this->postWebhook($body, ['webhook-id' => 'evt_1', 'webhook-timestamp' => (string) $timestamp, 'webhook-signature' => "v1,{$new} v1,{$old}"])
            ->assertNoContent();
    }

    public function test_a_body_that_is_not_a_json_object_is_refused(): void
    {
        foreach (['not json', '[1,2,3]'] as $body) {
            $this->postWebhook($body, WebhookSigner::headers($body))->assertStatus(400);
        }
    }

    public function test_a_listener_that_throws_answers_500_so_charchy_send_retries(): void
    {
        Event::listen(Events\EmailBounced::class, function (): void {
            throw new \RuntimeException('database down');
        });
        $event = self::event('email.bounced', self::EMAIL_DATA + ['recipient' => 'customer@example.com']);

        $this->postJson('/charchy/webhook', $event, WebhookSigner::headers($event))->assertStatus(500);
    }

    public function test_the_route_is_not_registered_without_a_secret(): void
    {
        $this->refreshApplicationWith(['charchy-send.webhooks.secret' => null]);

        $this->assertFalse(Route::has('charchy-send.webhook'));
        $this->post('/charchy/webhook')->assertNotFound();
    }

    public function test_enabled_without_a_secret_answers_500_misconfigured(): void
    {
        $this->refreshApplicationWith(['charchy-send.webhooks.secret' => null, 'charchy-send.webhooks.enabled' => true]);

        $body = (string) json_encode(self::event('email.sent'));
        $this->postWebhook($body, WebhookSigner::headers($body, self::WEBHOOK_SECRET))
            ->assertStatus(500)
            ->assertSee('misconfigured');
    }

    public function test_a_malformed_secret_answers_500_misconfigured(): void
    {
        $this->refreshApplicationWith(['charchy-send.webhooks.secret' => 'whsec_***']);

        $body = (string) json_encode(self::event('email.sent'));
        $this->postWebhook($body, WebhookSigner::headers($body, self::WEBHOOK_SECRET))->assertStatus(500);
    }

    public function test_the_route_can_be_disabled(): void
    {
        $this->refreshApplicationWith(['charchy-send.webhooks.enabled' => false]);

        $this->assertFalse(Route::has('charchy-send.webhook'));
    }

    public function test_the_path_and_middleware_are_configurable(): void
    {
        $this->refreshApplicationWith([
            'charchy-send.webhooks.path' => '/hooks/charchy-send',
            'charchy-send.webhooks.middleware' => ['throttle:60,1'],
        ]);
        Event::fake();

        $route = Route::getRoutes()->getByName('charchy-send.webhook');
        $this->assertNotNull($route);
        $this->assertSame('hooks/charchy-send', $route->uri());
        $this->assertSame(['throttle:60,1'], $route->gatherMiddleware());
        $this->assertSame(['POST'], $route->methods());

        $event = self::event('email.sent');
        $this->postJson('/hooks/charchy-send', $event, WebhookSigner::headers($event))->assertNoContent();
    }

    public function test_the_package_route_has_no_csrf_check(): void
    {
        $route = Route::getRoutes()->getByName('charchy-send.webhook');

        $this->assertNotNull($route);
        $this->assertNotContains('web', $route->gatherMiddleware());
    }

    public function test_the_middleware_verifies_a_route_of_your_own(): void
    {
        Route::post('/webhooks/mine', fn (Request $request) => response()->json($request->attributes->get(VerifyWebhookSignature::EVENT_ATTRIBUTE)))
            ->middleware(VerifyWebhookSignature::class);
        $event = self::event('domain.verified', ['domain' => 'myapp.example']);

        $this->postJson('/webhooks/mine', $event, WebhookSigner::headers($event))->assertOk()->assertJsonPath('data.domain', 'myapp.example');
        $this->postJson('/webhooks/mine', $event, ['webhook-signature' => 'v1,AAAA'] + WebhookSigner::headers($event))->assertStatus(400);
    }

    public function test_the_verifier_works_standalone_with_an_array_of_headers(): void
    {
        $body = (string) json_encode(self::event('email.sent'));
        $headers = WebhookSigner::headers($body);
        $verifier = new WebhookVerifier(self::WEBHOOK_SECRET);

        $this->assertSame('email.sent', $verifier->verify($body, array_change_key_case($headers, CASE_UPPER))['type']);
        $this->assertSame('email.sent', $verifier->verify($body, ['webhook-signature' => [$headers['webhook-signature']]] + $headers)['type']);
        // Without the whsec_ prefix, as some tools store it.
        $this->assertSame('email.sent', (new WebhookVerifier(substr(self::WEBHOOK_SECRET, 6)))->verify($body, $headers)['type']);
    }

    /** @return array<string, array{0: string|null, 1: string}> */
    public static function secretFailures(): array
    {
        return [
            'no secret' => [null, WebhookVerificationException::MISSING_SECRET],
            'an empty secret' => ['  ', WebhookVerificationException::MISSING_SECRET],
            'not base64' => ['whsec_***', WebhookVerificationException::INVALID_SECRET],
        ];
    }

    #[DataProvider('secretFailures')]
    public function test_a_misconfigured_secret_is_reported_as_such(?string $secret, string $reason): void
    {
        try {
            (new WebhookVerifier($secret))->verify('{}', []);
            $this->fail('Expected an exception.');
        } catch (WebhookVerificationException $exception) {
            $this->assertSame($reason, $exception->reason);
            $this->assertTrue($exception->isMisconfiguration());
        }
    }

    public function test_the_tolerance_is_configurable(): void
    {
        $body = (string) json_encode(self::event('email.sent'));
        $headers = WebhookSigner::headers($body, timestamp: Carbon::now()->getTimestamp() - 100);

        try {
            (new WebhookVerifier(self::WEBHOOK_SECRET, toleranceSeconds: 60))->verify($body, $headers);
            $this->fail('Expected an exception.');
        } catch (WebhookVerificationException $exception) {
            $this->assertSame(WebhookVerificationException::TIMESTAMP_OUT_OF_RANGE, $exception->reason);
            $this->assertFalse($exception->isMisconfiguration());
        }
    }

    /** @param  array<string, mixed>  $config */
    private function refreshApplicationWith(array $config): void
    {
        $this->afterApplicationCreated(fn () => null);
        $this->app?->flush();
        $this->app = null;
        $this->overrides = $config;
        $this->refreshApplication();
    }

    /** @var array<string, mixed> */
    private array $overrides = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        foreach ($this->overrides as $key => $value) {
            $app['config']->set($key, $value);
        }
    }
}
