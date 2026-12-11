<?php

namespace Charchy\Send\Laravel\Tests;

use Charchy\Send\Laravel\CharchySend as CharchySendClient;
use Charchy\Send\Laravel\CharchySendServiceProvider;
use Charchy\Send\Laravel\Exceptions\CharchySendException;
use Charchy\Send\Laravel\Exceptions\InvalidConfigurationException;
use Charchy\Send\Laravel\Facades\CharchySend;
use Charchy\Send\Laravel\Http\ApiClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

class ConfigurationTest extends TestCase
{
    private function rebuildClient(): void
    {
        $this->app?->forgetInstance(ApiClient::class);
        $this->app?->forgetInstance(CharchySendClient::class);
        CharchySend::clearResolvedInstances();
    }

    public function test_a_missing_key_says_what_to_set_and_sends_nothing(): void
    {
        config(['charchy-send.key' => null]);
        $this->rebuildClient();
        Http::fake();

        // Resolving the client never needs the key: config:cache and route:list keep working.
        $this->assertNull(CharchySend::mode());

        try {
            CharchySend::emails()->send(['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi']);
            $this->fail('Expected an exception.');
        } catch (CharchySendException $exception) {
            $this->assertSame(CharchySendException::MISSING_API_KEY, $exception->errorCode);
            $this->assertNull($exception->status);
            $this->assertStringContainsString('CHARCHY_SEND_KEY', $exception->getMessage());
            $this->assertStringContainsString('config:clear', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_the_mailer_without_a_key_fails_with_the_same_message(): void
    {
        config(['charchy-send.key' => '']);
        $this->rebuildClient();
        Mail::purge('charchy');
        Http::fake();

        $this->expectException(CharchySendException::class);
        $this->expectExceptionMessage('Set CHARCHY_SEND_KEY');

        Mail::mailer('charchy')->raw('Hi', fn ($message) => $message->to('a@example.com')->subject('Hi'));
    }

    public function test_a_value_that_is_not_a_key_is_refused_without_being_echoed(): void
    {
        config(['charchy-send.key' => 're_live_a1b2c3secret']);
        $this->rebuildClient();
        Http::fake();

        try {
            CharchySend::emails()->get('em_abc');
            $this->fail('Expected an exception.');
        } catch (CharchySendException $exception) {
            $this->assertSame(CharchySendException::INVALID_API_KEY, $exception->errorCode);
            $this->assertStringNotContainsString('a1b2c3secret', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_a_key_in_config_services_works_too(): void
    {
        config(['charchy-send.key' => null, 'services.charchy_send.key' => 'chy_live_'.str_repeat('b', 64)]);
        $this->rebuildClient();
        Http::fake(['*' => Http::response(['id' => 'em_abc', 'status' => 'queued'])]);

        $this->assertSame('live', CharchySend::mode());
        CharchySend::emails()->cancel('em_abc');

        Http::assertSent(fn (Request $request) => $request->header('Authorization') === ['Bearer chy_live_'.str_repeat('b', 64)]);
    }

    public function test_the_base_url_can_point_at_a_local_api(): void
    {
        config(['charchy-send.base_url' => 'http://localhost:3210/']);
        $this->rebuildClient();
        Http::fake(['*' => Http::response(['id' => 'em_abc', 'status' => 'queued'])]);

        CharchySend::emails()->get('em_abc');

        Http::assertSent(fn (Request $request) => $request->url() === 'http://localhost:3210/v1/emails/em_abc');
    }

    /** @return array<string, array{0: string, 1: mixed, 2: string}> */
    public static function invalidSettings(): array
    {
        return [
            'plain http to a remote host' => ['charchy-send.base_url', 'http://api.charchy.krd', 'must be https://'],
            'not a URL' => ['charchy-send.base_url', 'api.charchy.krd', 'is not a URL'],
            'a URL with credentials' => ['charchy-send.base_url', 'https://user:pass@api.charchy.krd', 'credentials'],
            'a timeout of 0' => ['charchy-send.timeout', 0, 'CHARCHY_SEND_TIMEOUT'],
            'a timeout over 10 minutes' => ['charchy-send.timeout', 601, 'CHARCHY_SEND_TIMEOUT'],
            'negative retries' => ['charchy-send.retries', -1, 'CHARCHY_SEND_RETRIES'],
            'too many retries' => ['charchy-send.retries', 11, 'CHARCHY_SEND_RETRIES'],
        ];
    }

    #[DataProvider('invalidSettings')]
    public function test_an_unusable_setting_is_explained(string $key, mixed $value, string $message): void
    {
        config([$key => $value]);
        $this->rebuildClient();

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        app(CharchySendClient::class);
    }

    public function test_the_config_file_is_publishable(): void
    {
        $paths = ServiceProvider::pathsToPublish(CharchySendServiceProvider::class, 'charchy-send-config');

        $this->assertCount(1, $paths);
        $this->assertFileExists((string) array_key_first($paths));
        $this->assertSame(config_path('charchy-send.php'), array_values($paths)[0]);
    }

    public function test_a_mailer_already_in_config_mail_is_left_alone(): void
    {
        $this->assertSame(['transport' => 'charchy'], config('mail.mailers.charchy'));

        config(['mail.mailers.charchy' => ['transport' => 'charchy', 'custom' => true]]);
        (new CharchySendServiceProvider($this->app))->register();

        $this->assertSame(['transport' => 'charchy', 'custom' => true], config('mail.mailers.charchy'));
    }

    public function test_the_version_constant_matches_the_changelog(): void
    {
        $changelog = (string) file_get_contents(__DIR__.'/../CHANGELOG.md');
        preg_match('/^## (\d+\.\d+\.\d+)/m', $changelog, $match);

        $this->assertSame(CharchySendClient::VERSION, $match[1] ?? null, 'Bump CharchySend::VERSION and add a CHANGELOG.md entry together.');
    }

    public function test_the_key_is_masked_for_logs(): void
    {
        $this->assertSame('chy_live_…cdef', ApiClient::maskKey('chy_live_0123456789abcdef'));
    }
}
