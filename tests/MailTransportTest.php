<?php

namespace Charchy\Send\Laravel\Tests;

use Charchy\Send\Laravel\Exceptions\CharchySendException;
use Charchy\Send\Laravel\Mail\CharchyHeaders;
use Charchy\Send\Laravel\Mail\CharchySendTransport;
use Charchy\Send\Laravel\Tests\Fixtures\OrderShipped;
use Charchy\Send\Laravel\Tests\Fixtures\WelcomeNotification;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Symfony\Component\Mime\Email;

class MailTransportTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('mail.default', 'charchy');
    }

    protected function setUp(): void
    {
        parent::setUp();
        View::addLocation(__DIR__.'/Fixtures/views');
        Http::fake(['api.charchy.krd/v1/emails' => Http::response(['id' => 'em_8f2k1x9q4w7m3n5p6r0s2t4v', 'status' => 'queued'])]);
    }

    public function test_the_charchy_mailer_is_registered_without_editing_config_mail(): void
    {
        $this->assertSame(['transport' => 'charchy'], config('mail.mailers.charchy'));
        $this->assertInstanceOf(CharchySendTransport::class, Mail::mailer('charchy')->getSymfonyTransport());
        $this->assertSame('charchy', (string) Mail::mailer('charchy')->getSymfonyTransport());
    }

    public function test_a_mailable_maps_to_the_api_fields(): void
    {
        $sent = Mail::to(['customer@example.com', ['email' => 'ara@example.com', 'name' => 'Ara Karim']])
            ->cc('accounts@example.com')
            ->bcc('audit@example.com')
            ->send(new OrderShipped);

        $this->assertNotNull($sent);
        $this->assertSame('em_8f2k1x9q4w7m3n5p6r0s2t4v', $sent->getMessageId());

        $body = $this->sentJson();
        $this->assertSame('Darin Game <orders@daringaming.com>', $body['from']);
        $this->assertSame(['customer@example.com', 'Ara Karim <ara@example.com>'], $body['to']);
        $this->assertSame(['accounts@example.com'], $body['cc']);
        $this->assertSame(['audit@example.com'], $body['bcc']);
        $this->assertSame(['support@daringaming.com'], $body['reply_to']);
        $this->assertSame('Order #4821 has shipped', $body['subject']);
        $this->assertSame('<p>Your order #4821 has shipped.</p>', $body['html']);
        $this->assertSame("Your order #4821 has shipped.\n", $body['text']);
        $this->assertSame(['shipping' => 'true', 'type' => 'order_shipped', 'order_id' => '4821'], $body['tags']);
        $this->assertSame(['X-Entity-Ref-ID' => 'order-4821'], $body['headers']);
        $this->assertSame('2026-11-20T09:00:00.000+03:00', $body['scheduled_at']);
        $this->assertSame('2026-11-21T09:00:00Z', $body['expires_at']);
        $this->assertSame([[
            'filename' => 'invoice-4821.pdf',
            'content' => base64_encode('%PDF-1.4 invoice'),
            'content_type' => 'application/pdf',
        ]], $body['attachments']);
        Http::assertSent(fn (Request $request) => $request->header('Idempotency-Key') === ['order-shipped/4821']);
    }

    public function test_the_email_id_is_on_the_message_that_message_sent_listeners_get(): void
    {
        $emailIds = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$emailIds): void {
            $emailIds[] = $event->message->getHeaders()->get(CharchyHeaders::EMAIL_ID)?->getBodyAsString();
        });

        Mail::to('customer@example.com')->send(new OrderShipped);

        $this->assertSame(['em_8f2k1x9q4w7m3n5p6r0s2t4v'], $emailIds);
    }

    public function test_an_embedded_image_keeps_the_content_id_the_html_points_at(): void
    {
        $cid = null;
        Mail::send([], [], function (Message $message) use (&$cid): void {
            $cid = $message->embedData('PNGDATA', 'logo.png', 'image/png');
            $message->to('customer@example.com')->subject('Logo')->html('<img src="'.$cid.'" alt="Logo"><p>Hi</p>');
        });

        $body = $this->sentJson();
        $this->assertIsString($cid);
        $contentId = substr($cid, strlen('cid:'));
        $this->assertSame([[
            'filename' => 'logo.png',
            'content' => base64_encode('PNGDATA'),
            'content_type' => 'image/png',
            'content_id' => $contentId,
        ]], $body['attachments']);
        $this->assertSame('<img src="cid:'.$contentId.'" alt="Logo"><p>Hi</p>', $body['html']);
    }

    public function test_a_symfony_style_embed_referenced_by_name_is_inline(): void
    {
        $email = (new Email)
            ->from('no-reply@myapp.example')
            ->to('customer@example.com')
            ->subject('Logo')
            ->html('<img src="cid:logo"><img src="cid:my logo.png">')
            ->embed('PNG1', 'logo', 'image/png')
            ->embed('PNG2', 'my logo.png', 'image/png')
            ->attach('%PDF', 'terms.pdf', 'application/pdf');

        Mail::mailer('charchy')->getSymfonyTransport()->send($email);

        $body = $this->sentJson();
        $this->assertSame('logo', $body['attachments'][0]['content_id']);
        $generated = $body['attachments'][1]['content_id'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}@charchy$/', $generated);
        $this->assertSame('<img src="cid:logo"><img src="cid:'.$generated.'">', $body['html']);
        $this->assertArrayNotHasKey('content_id', $body['attachments'][2]);
    }

    public function test_reserved_and_control_headers_are_never_forwarded(): void
    {
        Mail::raw('Hi', function (Message $message): void {
            $message->to('customer@example.com')->subject('Hi');
            $headers = $message->getSymfonyMessage()->getHeaders();
            $headers->addTextHeader('List-Unsubscribe', '<https://myapp.example/off>');
            $headers->addTextHeader('Content-Language', 'ckb');
            $headers->addTextHeader('X-SES-Configuration-Set', 'nope');
            $headers->addTextHeader('DKIM-Signature', 'nope');
            $headers->addTextHeader(CharchyHeaders::EXPIRES_AT, '2026-11-21T09:00:00Z');
        });

        $body = $this->sentJson();
        $this->assertSame(['List-Unsubscribe' => '<https://myapp.example/off>'], $body['headers']);
        $this->assertSame('2026-11-21T09:00:00Z', $body['expires_at']);
        $this->assertSame('Hi', $body['text']);
        $this->assertArrayNotHasKey('html', $body);
    }

    public function test_without_a_key_the_idempotency_key_is_a_hash_of_the_email(): void
    {
        $send = fn () => Mail::raw('It works.', fn (Message $message) => $message->to('delivered@sim.charchy.krd')->subject('Hello'));
        $send();
        $send();
        Mail::raw('Something else.', fn (Message $message) => $message->to('delivered@sim.charchy.krd')->subject('Hello'));

        $keys = array_map(fn (Request $request) => $request->header('Idempotency-Key')[0] ?? null, $this->sentRequests());
        $this->assertMatchesRegularExpression('/^laravel\/[0-9a-f]{64}$/', (string) $keys[0]);
        $this->assertSame($keys[0], $keys[1], 'The same email gets the same key: a retried job never sends twice.');
        $this->assertNotSame($keys[0], $keys[2]);
    }

    public function test_content_idempotency_can_be_turned_off(): void
    {
        config(['charchy-send.mail.content_idempotency' => false]);
        Mail::purge('charchy');

        Mail::raw('It works.', fn (Message $message) => $message->to('a@example.com')->subject('Hello'));
        Mail::raw('It works.', fn (Message $message) => $message->to('a@example.com')->subject('Hello'));

        [$first, $second] = $this->sentRequests();
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $first->header('Idempotency-Key')[0] ?? '');
        $this->assertNotSame($first->header('Idempotency-Key'), $second->header('Idempotency-Key'));
    }

    public function test_a_markdown_notification_is_sent_with_html_text_metadata_and_its_key(): void
    {
        Notification::route('mail', 'new-user@example.com')->notify(new WelcomeNotification);

        $body = $this->sentJson();
        $this->assertSame(['new-user@example.com'], $body['to']);
        $this->assertSame('My App <no-reply@myapp.example>', $body['from']);
        $this->assertSame('Welcome to My App', $body['subject']);
        $this->assertStringContainsString('Thanks for signing up.', $body['html']);
        $this->assertStringContainsString('https://myapp.example/dashboard', $body['html']);
        $this->assertStringContainsString('Thanks for signing up.', $body['text']);
        $this->assertSame(['type' => 'welcome'], $body['tags']);
        $this->assertArrayNotHasKey('headers', $body);
        Http::assertSent(fn (Request $request) => $request->header('Idempotency-Key') === ['welcome/user-1']);
    }

    public function test_laravels_password_reset_email_goes_through_the_api(): void
    {
        ResetPassword::createUrlUsing(fn (object $notifiable, string $token) => "https://myapp.example/reset/{$token}");

        Notification::route('mail', 'forgetful@example.com')->notify(new ResetPassword('token-123'));

        $body = $this->sentJson();
        $this->assertSame(['forgetful@example.com'], $body['to']);
        $this->assertStringContainsStringIgnoringCase('reset', $body['subject']); // the wording changes between Laravel versions
        $this->assertStringContainsString('https://myapp.example/reset/token-123', $body['html']);
        $this->assertStringContainsString('https://myapp.example/reset/token-123', $body['text']);
        ResetPassword::createUrlUsing(null);
    }

    public function test_a_refusal_throws_a_charchy_send_exception(): void
    {
        $this->swapHttpFakeTo(self::apiError(403, 'domain_not_verified', [], ['field' => 'from']));

        try {
            Mail::raw('Hi', fn (Message $message) => $message->to('a@example.com')->subject('Hi'));
            $this->fail('Expected an exception.');
        } catch (CharchySendException $exception) {
            $this->assertSame(CharchySendException::DOMAIN_NOT_VERIFIED, $exception->errorCode);
            $this->assertSame(403, $exception->status);
            $this->assertSame('from', $exception->field);
            $this->assertSame('https://charchy.krd/docs/errors#domain_not_verified', $exception->docs);
        }
    }

    public function test_a_failover_mailer_moves_on_when_charchy_send_refuses(): void
    {
        $this->swapHttpFakeTo(self::apiError(402, 'insufficient_balance'));
        config(['mail.mailers.failover' => ['transport' => 'failover', 'mailers' => ['charchy', 'array']]]);

        $sent = Mail::mailer('failover')->raw('Hi', fn (Message $message) => $message->to('a@example.com')->subject('Hi'));

        $this->assertNotNull($sent, 'The array mailer took over.');
        $this->assertNotSame('em_8f2k1x9q4w7m3n5p6r0s2t4v', $sent->getMessageId());
        $this->assertCount(1, $this->sentRequests());
    }

    public function test_mail_fake_still_works(): void
    {
        Mail::fake();

        Mail::to('customer@example.com')->send(new OrderShipped);

        Mail::assertSent(OrderShipped::class);
        Http::assertNothingSent();
    }

    private function swapHttpFakeTo(PromiseInterface $response): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.charchy.krd/v1/emails' => $response]);
    }
}
