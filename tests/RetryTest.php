<?php

namespace Charchy\Send\Laravel\Tests;

use Carbon\CarbonInterval;
use Charchy\Send\Laravel\Exceptions\CharchySendException;
use Charchy\Send\Laravel\Facades\CharchySend;
use Charchy\Send\Laravel\Http\ApiClient;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;

class RetryTest extends TestCase
{
    /** @var list<int> Milliseconds slept, in order. */
    private array $slept = [];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::whenFakingSleep(function (CarbonInterval $duration): void {
            $this->slept[] = (int) $duration->totalMilliseconds;
        });
    }

    /** @return array<string, array{0: \Closure(): PromiseInterface}> */
    public static function retryableAnswers(): array
    {
        return [
            '500 internal_error' => [fn () => self::apiError(500, 'internal_error')],
            '503 sending_unavailable' => [fn () => self::apiError(503, 'sending_unavailable', ['Retry-After' => '2'])],
            '502 from a proxy (no error body)' => [fn () => Http::response('<html>Bad gateway</html>', 502)],
            '429 rate_limit_exceeded' => [fn () => self::apiError(429, 'rate_limit_exceeded', ['Retry-After' => '1'])],
            '429 daily_limit_reached, soon' => [fn () => self::apiError(429, 'daily_limit_reached', ['Retry-After' => '30'])],
            '409 idempotency_in_flight' => [fn () => self::apiError(409, 'idempotency_in_flight', ['Retry-After' => '1'])],
        ];
    }

    /** @param  \Closure(): PromiseInterface  $failure */
    #[DataProvider('retryableAnswers')]
    public function test_a_retryable_answer_is_retried_with_the_same_idempotency_key(\Closure $failure): void
    {
        Http::fake(['*' => Http::sequence()->pushResponse($failure())->push(['id' => 'em_abc', 'status' => 'queued'])]);

        $accepted = CharchySend::emails()->send(['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi']);

        $this->assertSame('em_abc', $accepted['id']);
        $requests = $this->sentRequests();
        $this->assertCount(2, $requests);
        $this->assertNotSame([], $requests[0]->header('Idempotency-Key'));
        $this->assertSame($requests[0]->header('Idempotency-Key'), $requests[1]->header('Idempotency-Key'));
        $this->assertSame($requests[0]->body(), $requests[1]->body());
        $this->assertCount(1, $this->slept);
    }

    public function test_retry_after_is_waited_out(): void
    {
        Http::fake(['*' => Http::sequence()
            ->pushResponse(self::apiError(429, 'rate_limit_exceeded', ['Retry-After' => '3']))
            ->push(['id' => 'em_abc', 'status' => 'queued'])]);

        CharchySend::emails()->send(['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi']);

        $this->assertGreaterThanOrEqual(3000, $this->slept[0]);
        $this->assertLessThanOrEqual(3250, $this->slept[0]);
    }

    public function test_a_network_error_is_retried(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response(['id' => 'em_abc', 'status' => 'queued']);
        });

        $this->assertSame('em_abc', CharchySend::emails()->send(['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi'])['id']);
        $this->assertSame(2, $attempts);
    }

    public function test_a_network_error_that_never_clears_throws_network_error_after_every_retry(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('Could not resolve host');
        });

        try {
            CharchySend::emails()->get('em_abc');
            $this->fail('Expected an exception.');
        } catch (CharchySendException $exception) {
            $this->assertSame(CharchySendException::NETWORK_ERROR, $exception->errorCode);
            $this->assertNull($exception->status);
            $this->assertTrue($exception->isRetryable());
            $this->assertStringContainsString('Could not resolve host', $exception->getMessage());
        }
        $this->assertSame(3, $attempts, 'One attempt and the default 2 retries.');
        $this->assertCount(2, $this->slept);
    }

    public function test_backoff_grows_between_attempts(): void
    {
        Http::fake(['*' => self::apiError(500, 'internal_error')]);

        try {
            CharchySend::emails()->get('em_abc');
        } catch (CharchySendException) {
        }

        $this->assertCount(2, $this->slept);
        $this->assertGreaterThanOrEqual(250, $this->slept[0]);
        $this->assertLessThanOrEqual(500, $this->slept[0]);
        $this->assertGreaterThanOrEqual(500, $this->slept[1]);
        $this->assertLessThanOrEqual(1000, $this->slept[1]);
    }

    /** @return array<string, array{0: int, 1: string, 2?: array<string, string>}> */
    public static function refusals(): array
    {
        return [
            '402 insufficient_balance' => [402, 'insufficient_balance'],
            '403 plan_required' => [403, 'plan_required'],
            '403 domain_not_verified' => [403, 'domain_not_verified'],
            '409 idempotency_conflict' => [409, 'idempotency_conflict'],
            '422 validation_error' => [422, 'validation_error'],
            '422 schedule_out_of_range' => [422, 'schedule_out_of_range'],
            '401 invalid_api_key' => [401, 'invalid_api_key'],
            '429 daily_limit_reached for hours' => [429, 'daily_limit_reached', ['Retry-After' => '7200']],
        ];
    }

    /** @param  array<string, string>  $headers */
    #[DataProvider('refusals')]
    public function test_a_refusal_is_never_retried(int $status, string $code, array $headers = []): void
    {
        Http::fake(['*' => self::apiError($status, $code, $headers)]);

        try {
            CharchySend::emails()->send(['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi']);
            $this->fail('Expected an exception.');
        } catch (CharchySendException $exception) {
            $this->assertSame($code, $exception->errorCode);
            $this->assertSame($status, $exception->status);
        }
        $this->assertCount(1, $this->sentRequests());
        $this->assertSame([], $this->slept);
    }

    public function test_the_last_error_is_thrown_once_retries_run_out(): void
    {
        Http::fake(['*' => Http::sequence()
            ->pushResponse(self::apiError(500, 'internal_error'))
            ->pushResponse(self::apiError(500, 'internal_error'))
            ->pushResponse(self::apiError(503, 'sending_unavailable', ['Retry-After' => '1']))]);

        try {
            CharchySend::emails()->send(['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi']);
            $this->fail('Expected an exception.');
        } catch (CharchySendException $exception) {
            $this->assertSame(CharchySendException::SENDING_UNAVAILABLE, $exception->errorCode);
            $this->assertSame(1, $exception->retryAfter);
        }
        $this->assertCount(3, $this->sentRequests());
    }

    public function test_retries_can_be_turned_off(): void
    {
        config(['charchy-send.retries' => 0]);
        Http::fake(['*' => self::apiError(500, 'internal_error')]);

        try {
            CharchySend::emails()->send(['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi']);
        } catch (CharchySendException) {
        }

        $this->assertCount(1, $this->sentRequests());
    }

    public function test_the_number_of_retries_is_configurable(): void
    {
        config(['charchy-send.retries' => 4]);
        Http::fake(['*' => self::apiError(500, 'internal_error')]);

        try {
            CharchySend::emails()->get('em_abc');
        } catch (CharchySendException) {
        }

        $this->assertCount(5, $this->sentRequests());
    }

    public function test_an_image_upload_is_not_retried_after_a_5xx_but_is_after_a_429(): void
    {
        Http::fake(['*' => Http::sequence()
            ->pushResponse(self::apiError(500, 'internal_error'))
            ->pushResponse(self::apiError(429, 'rate_limit_exceeded', ['Retry-After' => '1']))
            ->push(['id' => 'img_1', 'url' => 'https://files.charchy.krd/i/1/logo.png', 'content_type' => 'image/png', 'size' => 3])]);

        try {
            CharchySend::images()->uploadContents('PNG', 'logo.png');
            $this->fail('Expected an exception.');
        } catch (CharchySendException $exception) {
            $this->assertSame(CharchySendException::INTERNAL_ERROR, $exception->errorCode);
        }
        $this->assertCount(1, $this->sentRequests());

        $this->assertSame('img_1', CharchySend::images()->uploadContents('PNG', 'logo.png')['id']);
        $this->assertCount(3, $this->sentRequests());
    }

    public function test_retry_after_accepts_an_http_date(): void
    {
        $this->assertSame(5, ApiClient::readRetryAfter('5'));
        $this->assertNull(ApiClient::readRetryAfter(''));
        $this->assertNull(ApiClient::readRetryAfter('soon'));
        $inTenSeconds = gmdate('D, d M Y H:i:s \G\M\T', time() + 10);
        $this->assertEqualsWithDelta(10, ApiClient::readRetryAfter($inTenSeconds), 1);
    }

    public function test_every_attempt_carries_the_same_idempotency_key_and_body_for_a_batch_too(): void
    {
        Http::fake(['*' => Http::sequence()
            ->pushResponse(self::apiError(500, 'internal_error'))
            ->push(['emails' => [['id' => 'em_1', 'status' => 'queued']]])]);

        CharchySend::emails()->batch([['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi']]);

        [$first, $second] = $this->sentRequests();
        $this->assertSame($first->header('Idempotency-Key'), $second->header('Idempotency-Key'));
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.charchy.krd/v1/emails/batch');
    }
}
