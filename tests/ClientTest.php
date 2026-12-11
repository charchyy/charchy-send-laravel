<?php

namespace Charchy\Send\Laravel\Tests;

use Charchy\Send\Laravel\CharchySend as CharchySendClient;
use Charchy\Send\Laravel\Exceptions\CharchySendException;
use Charchy\Send\Laravel\Facades\CharchySend;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Mailables\Address as MailableAddress;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\Address;

class ClientTest extends TestCase
{
    public function test_send_posts_the_email_with_the_key_an_idempotency_key_and_a_user_agent(): void
    {
        Http::fake(['api.charchy.krd/v1/emails' => Http::response(['id' => 'em_abc', 'status' => 'queued'])]);

        $accepted = CharchySend::emails()->send([
            'from' => 'Darin Game <orders@daringaming.com>',
            'to' => 'customer@example.com',
            'subject' => 'Your order #4821',
            'html' => '<p>Thanks!</p>',
            'tags' => ['type' => 'order_confirmation'],
        ]);

        $this->assertSame(['id' => 'em_abc', 'status' => 'queued'], $accepted);
        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.charchy.krd/v1/emails'
                && $request->header('Authorization') === ['Bearer '.self::TEST_KEY]
                && $request->header('Accept') === ['application/json']
                && preg_match('/^[0-9a-f-]{36}$/', $request->header('Idempotency-Key')[0] ?? '') === 1
                && str_starts_with($request->header('User-Agent')[0] ?? '', 'charchy-send-laravel/'.CharchySendClient::VERSION.' (PHP ');
        });
        $this->assertSame([
            'from' => 'Darin Game <orders@daringaming.com>',
            'to' => ['customer@example.com'],
            'subject' => 'Your order #4821',
            'html' => '<p>Thanks!</p>',
            'tags' => ['type' => 'order_confirmation'],
        ], $this->sentJson());
    }

    public function test_send_uses_the_given_idempotency_key(): void
    {
        Http::fake(['*' => Http::response(['id' => 'em_abc', 'status' => 'queued'])]);

        CharchySend::emails()->send(['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi'], idempotencyKey: 'signin-code/42');

        Http::assertSent(fn (Request $request) => $request->header('Idempotency-Key') === ['signin-code/42']);
    }

    public function test_a_malformed_idempotency_key_is_refused_before_anything_is_sent(): void
    {
        Http::fake();

        try {
            CharchySend::emails()->send(['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi'], idempotencyKey: "two\nlines");
            $this->fail('Expected an exception.');
        } catch (CharchySendException $exception) {
            $this->assertSame(CharchySendException::VALIDATION_ERROR, $exception->errorCode);
            $this->assertSame('idempotency_key', $exception->field);
            $this->assertNull($exception->status);
        }
        Http::assertNothingSent();
    }

    public function test_from_defaults_to_the_mail_config_and_charchy_send_from_overrides_it(): void
    {
        Http::fake(['*' => Http::response(['id' => 'em_abc', 'status' => 'queued'])]);

        CharchySend::emails()->send(['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi']);
        $this->assertSame('My App <no-reply@myapp.example>', $this->sentJson()['from']);

        config(['charchy-send.from' => 'Billing <billing@myapp.example>']);
        $this->app?->forgetInstance(CharchySendClient::class);
        CharchySend::clearResolvedInstances();
        CharchySend::emails()->send(['to' => 'a@example.com', 'subject' => 'Hi', 'text' => 'Hi']);
        $this->assertSame('Billing <billing@myapp.example>', $this->sentJson(1)['from']);
    }

    public function test_addresses_dates_and_attachments_are_written_for_the_api(): void
    {
        Http::fake(['*' => Http::response(['id' => 'em_abc', 'status' => 'scheduled'])]);
        $path = __DIR__.'/Fixtures/invoice.pdf';

        CharchySend::emails()->send([
            'from' => ['email' => 'orders@daringaming.com', 'name' => 'Darin, Game'],
            'to' => ['a@example.com', new Address('b@example.com', 'Ara Karim'), new MailableAddress('c@example.com', 'Shilan')],
            'cc' => ['address' => 'cc@example.com'],
            'reply_to' => 'Support <support@daringaming.com>',
            'subject' => 'Invoice',
            'text' => 'Attached.',
            'scheduled_at' => Carbon::parse('2026-11-20T09:00:00+03:00'),
            'expires_at' => '2026-11-21T09:00:00Z',
            'attachments' => [
                ['path' => $path],
                ['filename' => 'logo.png', 'content' => base64_encode('PNG'), 'content_type' => 'image/png', 'content_id' => 'logo'],
            ],
        ]);

        $body = $this->sentJson();
        $this->assertSame('"Darin, Game" <orders@daringaming.com>', $body['from']);
        $this->assertSame(['a@example.com', 'Ara Karim <b@example.com>', 'Shilan <c@example.com>'], $body['to']);
        $this->assertSame(['cc@example.com'], $body['cc']);
        $this->assertSame(['Support <support@daringaming.com>'], $body['reply_to']);
        $this->assertSame('2026-11-20T09:00:00.000+03:00', $body['scheduled_at']);
        $this->assertSame('2026-11-21T09:00:00Z', $body['expires_at']);
        $this->assertSame([
            ['filename' => 'invoice.pdf', 'content' => base64_encode((string) file_get_contents($path)), 'content_type' => 'application/pdf'],
            ['filename' => 'logo.png', 'content' => base64_encode('PNG'), 'content_type' => 'image/png', 'content_id' => 'logo'],
        ], $body['attachments']);
    }

    public function test_a_line_break_in_an_address_is_refused_before_anything_is_sent(): void
    {
        Http::fake();

        try {
            CharchySend::emails()->send(['to' => ['ok@example.com', ['email' => 'a@example.com', 'name' => "Ara\r\nBcc: x@evil.example"]], 'subject' => 'Hi', 'text' => 'Hi']);
            $this->fail('Expected an exception.');
        } catch (CharchySendException $exception) {
            $this->assertSame('to[1].name', $exception->field);
        }
        Http::assertNothingSent();
    }

    public function test_batch_sends_every_email_under_one_idempotency_key(): void
    {
        Http::fake(['api.charchy.krd/v1/emails/batch' => Http::response(['emails' => [
            ['id' => 'em_1', 'status' => 'queued'],
            ['id' => 'em_2', 'status' => 'scheduled'],
        ]])]);

        $result = CharchySend::emails()->batch([
            ['to' => 'ara@example.com', 'subject' => 'Invoice', 'html' => '<p>Hi Ara</p>'],
            ['to' => 'shilan@example.com', 'subject' => 'Invoice', 'html' => '<p>Hi Shilan</p>', 'scheduled_at' => '2026-11-17T08:00:00+03:00'],
        ], idempotencyKey: 'november-invoices/2026-11');

        $this->assertSame(['em_1', 'em_2'], array_column($result['emails'], 'id'));
        $body = $this->sentJson();
        $this->assertCount(2, $body['emails']);
        $this->assertSame(['ara@example.com'], $body['emails'][0]['to']);
        $this->assertSame('My App <no-reply@myapp.example>', $body['emails'][1]['from']);
        Http::assertSent(fn (Request $request) => $request->header('Idempotency-Key') === ['november-invoices/2026-11']);
    }

    public function test_get_list_reschedule_cancel_and_usage_call_their_endpoints(): void
    {
        Http::fake([
            'api.charchy.krd/v1/emails/em_abc/cancel' => Http::response(['id' => 'em_abc', 'status' => 'canceled']),
            'api.charchy.krd/v1/emails/em_abc' => Http::response(['id' => 'em_abc', 'status' => 'delivered']),
            'api.charchy.krd/v1/emails?*' => Http::response(['data' => [], 'has_more' => false]),
            'api.charchy.krd/v1/usage' => Http::response(['plan' => null, 'credits' => null, 'daily' => [], 'rate_limit' => [], 'test' => []]),
        ]);

        $this->assertSame('delivered', CharchySend::emails()->get('em_abc')['status']);
        $this->assertFalse(CharchySend::emails()->list(['status' => 'bounced', 'tag' => 'type:invoice', 'limit' => 50, 'ignored' => 'x'])['has_more']);
        CharchySend::emails()->reschedule('em_abc', Carbon::parse('2026-11-20T08:00:00Z'));
        $this->assertSame('canceled', CharchySend::emails()->cancel('em_abc')['status']);
        $this->assertNull(CharchySend::usage()['plan']);

        $requests = $this->sentRequests();
        $this->assertSame(['GET', 'https://api.charchy.krd/v1/emails/em_abc'], [$requests[0]->method(), $requests[0]->url()]);
        $this->assertSame(['GET', 'https://api.charchy.krd/v1/emails?status=bounced&tag=type%3Ainvoice&limit=50'], [$requests[1]->method(), $requests[1]->url()]);
        $this->assertSame(['PATCH', 'https://api.charchy.krd/v1/emails/em_abc'], [$requests[2]->method(), $requests[2]->url()]);
        $this->assertSame(['scheduled_at' => '2026-11-20T08:00:00.000+00:00'], $requests[2]->data());
        $this->assertSame(['POST', 'https://api.charchy.krd/v1/emails/em_abc/cancel'], [$requests[3]->method(), $requests[3]->url()]);
        $this->assertSame(['GET', 'https://api.charchy.krd/v1/usage'], [$requests[4]->method(), $requests[4]->url()]);
    }

    public function test_an_id_that_is_not_an_email_id_never_reaches_the_url(): void
    {
        Http::fake();

        foreach (['../usage', 'em_abc/cancel', '', 'evt_123'] as $id) {
            try {
                CharchySend::emails()->get($id);
                $this->fail("Expected {$id} to be refused.");
            } catch (CharchySendException $exception) {
                $this->assertSame('id', $exception->field);
            }
        }
        Http::assertNothingSent();
    }

    public function test_images_upload_sends_a_multipart_file(): void
    {
        Http::fake(['api.charchy.krd/v1/images' => Http::response(['id' => 'img_1', 'url' => 'https://files.charchy.krd/i/1/logo.png', 'content_type' => 'image/png', 'size' => 3])]);

        $image = CharchySend::images()->uploadContents('PNG', 'logo.png');

        $this->assertSame('img_1', $image['id']);
        Http::assertSent(fn (Request $request) => $request->isMultipart()
            && $request->url() === 'https://api.charchy.krd/v1/images'
            && $request->data()[0]['name'] === 'file'
            && $request->data()[0]['filename'] === 'logo.png');
    }

    public function test_the_facade_and_the_container_share_one_client(): void
    {
        $this->assertSame(app(CharchySendClient::class), CharchySend::getFacadeRoot());
        $this->assertSame(app('charchy-send'), app(CharchySendClient::class));
        $this->assertSame('test', CharchySend::mode());
        $this->assertSame('bounced+signup-42@sim.charchy.krd', CharchySend::testAddress('bounced', 'signup-42'));
    }
}
