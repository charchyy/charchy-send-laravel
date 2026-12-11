<?php

namespace Charchy\Send\Laravel\Tests;

use Charchy\Send\Laravel\Exceptions\CharchySendException;
use Charchy\Send\Laravel\Facades\CharchySend;
use Charchy\Send\Laravel\Tests\Support\OpenApiContract;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class ErrorMappingTest extends TestCase
{
    /** The status each code is documented with (charchy.krd/docs/errors). */
    private const STATUS_BY_CODE = [
        'invalid_json' => 400,
        'validation_error' => 400,
        'invalid_idempotency_key' => 400,
        'missing_api_key' => 401,
        'invalid_api_key' => 401,
        'insufficient_balance' => 402,
        'restricted_api_key' => 403,
        'domain_not_verified' => 403,
        'sender_not_allowed' => 403,
        'not_approved' => 403,
        'sending_paused' => 403,
        'plan_required' => 403,
        'not_found' => 404,
        'idempotency_conflict' => 409,
        'idempotency_in_flight' => 409,
        'payload_too_large' => 413,
        'invalid_attachment' => 422,
        'too_many_recipients' => 422,
        'schedule_out_of_range' => 422,
        'rate_limit_exceeded' => 429,
        'daily_limit_reached' => 429,
        'internal_error' => 500,
        'sending_unavailable' => 503,
    ];

    /** @return array<string, array{0: string}> Every code in the vendored openapi.yaml. */
    public static function apiCodes(): array
    {
        $codes = [];
        foreach (OpenApiContract::errorCodes() as $code) {
            $codes[$code] = [$code];
        }

        return $codes;
    }

    #[DataProvider('apiCodes')]
    public function test_every_api_error_code_becomes_an_exception_with_its_details(string $code): void
    {
        $this->assertArrayHasKey($code, self::STATUS_BY_CODE, "Add {$code}'s status to STATUS_BY_CODE.");
        $status = self::STATUS_BY_CODE[$code];
        config(['charchy-send.retries' => 0]);
        Http::fake(['*' => self::apiError($status, $code, ['Retry-After' => '7'], ['field' => 'scheduled_at'])]);

        try {
            CharchySend::emails()->send(['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi', 'scheduled_at' => '2026-12-20T09:00:00Z']);
            $this->fail('Expected an exception.');
        } catch (CharchySendException $exception) {
            $this->assertSame($code, $exception->errorCode);
            $this->assertTrue($exception->is($code));
            $this->assertSame("Message for {$code}.", $exception->getMessage());
            $this->assertSame($status, $exception->status);
            $this->assertSame($status, $exception->getCode());
            $this->assertSame('scheduled_at', $exception->field);
            $this->assertSame("https://charchy.krd/docs/errors#{$code}", $exception->docs);
            $this->assertSame('req_123', $exception->requestId);
            $this->assertSame(7, $exception->retryAfter);
            $this->assertContains($code, CharchySendException::API_CODES);
            $this->assertSame(
                in_array($code, ['idempotency_in_flight', 'rate_limit_exceeded', 'daily_limit_reached', 'internal_error', 'sending_unavailable'], true),
                $exception->isRetryable(),
            );
            $this->assertInstanceOf(TransportExceptionInterface::class, $exception);
            $this->assertSame($code, $exception->context()['charchy_error_code']);
        }
    }

    public function test_a_refused_batch_lists_every_invalid_email(): void
    {
        Http::fake(['*' => self::apiError(422, 'validation_error', [], ['items' => [
            ['index' => 0, 'code' => 'validation_error', 'field' => 'emails[0].to', 'message' => '"ara@" is not an email address.'],
            ['index' => 7, 'code' => 'schedule_out_of_range', 'field' => 'emails[7].scheduled_at', 'message' => 'scheduled_at is more than 7 days ahead.'],
        ]])]);

        try {
            CharchySend::emails()->batch([['to' => 'ara@example.com', 'subject' => 'Hi', 'text' => 'Hi']]);
            $this->fail('Expected an exception.');
        } catch (CharchySendException $exception) {
            $this->assertCount(2, $exception->items);
            $this->assertSame(7, $exception->items[1]['index']);
            $this->assertSame('schedule_out_of_range', $exception->items[1]['code']);
            $this->assertSame('emails[7].scheduled_at', $exception->items[1]['field'] ?? null);
        }
    }

    /** @return array<string, array{0: int, 1: string, 2: string}> */
    public static function answersThatAreNotTheApis(): array
    {
        return [
            'a 502 page from a proxy' => [502, '<html>Bad gateway</html>', 'internal_error'],
            'a bare 429' => [429, '', 'rate_limit_exceeded'],
            'a 404 page' => [404, '<html>Not found</html>', 'invalid_response'],
            'a redirect' => [302, '', 'invalid_response'],
            'a 200 without JSON' => [200, 'OK', 'invalid_response'],
            'a 200 with a JSON list' => [200, '[1,2]', 'invalid_response'],
        ];
    }

    #[DataProvider('answersThatAreNotTheApis')]
    public function test_an_answer_that_is_not_the_apis_json_is_named_for_what_it_is(int $status, string $body, string $code): void
    {
        config(['charchy-send.retries' => 0]);
        Http::fake(['*' => Http::response($body, $status, $status === 302 ? ['Location' => 'https://elsewhere.example/'] : [])]);

        try {
            CharchySend::emails()->get('em_abc');
            $this->fail('Expected an exception.');
        } catch (CharchySendException $exception) {
            $this->assertSame($code, $exception->errorCode);
            $this->assertSame($status, $exception->status);
        }
        $this->assertCount(1, $this->sentRequests(), 'A redirect is never followed.');
    }

    public function test_package_codes_link_to_the_readme(): void
    {
        $exception = new CharchySendException(CharchySendException::NETWORK_ERROR, 'x');

        $this->assertSame('https://github.com/charchyy/charchy-send-laravel#errors', $exception->docs);
        $this->assertSame(0, $exception->getCode());
        $exception->appendDebug('one');
        $this->assertSame('one', $exception->getDebug());
    }
}
