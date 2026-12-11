# Charchy Send for Laravel

The official Laravel package for [Charchy Send](https://charchy.krd/docs): transactional email from your own domain, such as sign-in codes, password resets, receipts, and order and booking updates.

- **A mail transport.** Set `MAIL_MAILER=charchy` and your existing Mailables, notifications, Markdown mail and Laravel's own password-reset and verification emails go through the API.
- **A client and facade.** `CharchySend::emails()->send([...])` for sign-in codes, batches, scheduling and cancelling. It runs on Laravel's `Http` client, so `Http::fake()` works in your tests.
- **Webhooks as Laravel events.** A verified `POST /charchy/webhook` route dispatches `EmailBounced`, `EmailDelivered`, `BalanceLow`, … for you to listen to.

Laravel 11, 12 and 13 · PHP 8.2+

## Install

```bash
composer require charchy/send-laravel
```

```ini
CHARCHY_SEND_KEY=chy_test_…
MAIL_MAILER=charchy
```

Create the key under **API keys** in the Charchy dashboard. A test key (`chy_test_…`) goes through every check but never sends. A live key (`chy_live_…`) sends real mail from a domain you verified under **Domains**. That's all the setup: the service provider is auto-discovered, and the `charchy` mailer is registered for you.

To change the defaults (timeout, retries, webhook path), publish the config:

```bash
php artisan vendor:publish --tag=charchy-send-config
```

| `.env` | Default | |
|---|---|---|
| `CHARCHY_SEND_KEY` | none | Required. Checked when a request is made, not at boot, so `config:cache` and deploys without secrets work. |
| `CHARCHY_SEND_FROM` | `MAIL_FROM_*` | `from` for the facade when you leave it out: `"My App <no-reply@myapp.com>"` |
| `CHARCHY_WEBHOOK_SECRET` | none | `whsec_…` from **Webhooks** in the dashboard. Setting it turns the webhook route on. |
| `CHARCHY_SEND_TIMEOUT` | `30` | Seconds per attempt. |
| `CHARCHY_SEND_RETRIES` | `2` | Extra attempts for answers that are safe to retry. `0` turns retries off. |
| `CHARCHY_SEND_BASE_URL` | `https://api.charchy.krd` | Only for a local or staging API. |

## Send with a Mailable

Nothing changes in your Mailables:

```php
Mail::to($user)->send(new OrderShipped($order));
```

To steer a send, set tags and `CharchyHeaders`:

```php
use Charchy\Send\Laravel\Mail\CharchyHeaders;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

public function envelope(): Envelope
{
    return new Envelope(
        subject: "Order #{$this->order->id} has shipped",
        metadata: ['type' => 'order_shipped'], // sent as tags
    );
}

public function headers(): Headers
{
    return CharchyHeaders::make(
        idempotencyKey: "order-shipped/{$this->order->id}",
        expiresAt: now()->addHour(),            // dropped and refunded if it can't leave in time
        // scheduledAt: now()->addDay(),        // up to 7 days ahead; Growth plan or higher
        text: ['X-Entity-Ref-ID' => "order-{$this->order->id}"], // your own headers are forwarded
    );
}
```

| On the Mailable | Sent as |
|---|---|
| From, To, Cc, Bcc, Reply-To, Subject | `from`, `to`, `cc`, `bcc`, `reply_to`, `subject` |
| HTML and text views, Markdown | `html`, `text` |
| `attachments()` | `attachments`: up to 3 files, 3 MB in all |
| `$message->embed()` / `embedData()` | an inline attachment with its `content_id`, so `<img src="cid:…">` shows |
| Envelope `metadata: ['type' => 'x']` | `tags: {"type": "x"}` |
| Envelope `tags: ['welcome']` | `tags: {"welcome": "true"}` (Charchy tags are name/value pairs) |
| Your own headers | `headers`. Reserved ones (`Content-*`, `DKIM-*`, …) are left out. |
| `CharchyHeaders` | `Idempotency-Key`, `scheduled_at`, `expires_at`. Read by the transport, never forwarded. |

For a notification, add the same headers to its `MailMessage`:

```php
use Symfony\Component\Mime\Email;

return (new MailMessage)
    ->subject('Welcome')
    ->line('Thanks for signing up.')
    ->metadata('type', 'welcome')
    ->withSymfonyMessage(fn (Email $message) => CharchyHeaders::apply($message, idempotencyKey: "welcome/{$notifiable->id}"));
```

**The email's id.** `Mail::send()` returns the sent message, and its `getMessageId()` is the `em_…` id. `MessageSent` listeners can read it from the `X-Charchy-Email-Id` header: `$event->message->getHeaders()->get('X-Charchy-Email-Id')?->getBodyAsString()`.

**Idempotency.** Without `idempotencyKey`, the key is a hash of the email, so a queued mail job that is retried after a timeout never sends twice. The same email (same recipients, subject and body) within 24 hours is therefore also sent only once. If that's wrong for some mail, give a key built from the event behind it (`password-reset/{token id}`), or set `CHARCHY_SEND_CONTENT_IDEMPOTENCY=false` for a random key per send.

**Failures** throw a [`CharchySendException`](#errors). It is also a Symfony transport exception, so a `failover` mailer (`'mailers' => ['charchy', 'smtp']`) moves on to the next mailer.

## The client and facade

For mail that isn't a Mailable, such as a sign-in code someone is waiting for:

```php
use Charchy\Send\Laravel\Facades\CharchySend;

$accepted = CharchySend::emails()->send([
    'to' => $user->email,                         // a string, 'Name <a@b.com>', ['email' => …, 'name' => …], or a list
    'subject' => "Your sign-in code: {$code}",
    'text' => "Your code is {$code}. It expires in 10 minutes.",
    'expires_at' => now()->addMinutes(10),        // any DateTimeInterface, or an ISO 8601 string
    'tags' => ['type' => 'signin_code'],
], idempotencyKey: "signin-code/{$codeRow->id}");

$accepted['id'];     // "em_…"
$accepted['status']; // "queued", or "scheduled"
```

Field names are the API's ([API reference](https://charchy.krd/docs/api-reference)). `from` defaults to `CHARCHY_SEND_FROM`, else `MAIL_FROM_ADDRESS`. Each method returns the API's JSON answer as an array, or throws a `CharchySendException`.

| Method | API |
|---|---|
| `emails()->send(array $email, ?string $idempotencyKey = null)` | `POST /v1/emails` |
| `emails()->batch(array $emails, ?string $idempotencyKey = null)` | `POST /v1/emails/batch`: up to 100, no attachments, all accepted or none |
| `emails()->get(string $id)` | `GET /v1/emails/{id}`: status, recipients and events (30 days) |
| `emails()->list(['status' => 'bounced', 'tag' => 'type:invoice', 'limit' => 50, 'after' => $cursor])` | `GET /v1/emails` |
| `emails()->reschedule(string $id, DateTimeInterface\|string $at)` | `PATCH /v1/emails/{id}`: while `scheduled`; up to 7 days ahead, Growth plan or higher |
| `emails()->cancel(string $id)` | `POST /v1/emails/{id}/cancel`: while `scheduled` or `queued`; refunded |
| `images()->upload(string $path)` / `uploadContents($bytes, $filename)` | `POST /v1/images`: a hosted image URL for `<img src>` |
| `usage()` | `GET /v1/usage`: plan emails, credits, daily cap |
| `mode()` | `"test"`, `"live"` or `null` (no key set) |

Attachments take the API's shape (`filename`, base64 `content`, `content_type`, `content_id` for inline images), or a `path`, which is read for you:

```php
'attachments' => [['path' => storage_path("invoices/{$order->id}.pdf")]],
```

Inject the client instead of the facade if you prefer:

```php
use Charchy\Send\Laravel\CharchySend;

public function handle(CharchySend $charchy): void
{
    $charchy->emails()->send([...], idempotencyKey: "receipt/{$this->order->id}");
}
```

### Retries and idempotency

| Answer | Retried? |
|---|---|
| `429 rate_limit_exceeded`, `429 daily_limit_reached`, `409 idempotency_in_flight` | Yes, after `Retry-After`, unless that's over 60 s (a daily cap that resets in hours throws at once, with `$retryAfter`) |
| Network error, timeout, `5xx` | Yes, for sends, reads, reschedule and cancel. Not image uploads. |
| `402 insufficient_balance`, `409 idempotency_conflict`, every other `4xx`, a redirect | Never |

Up to `CHARCHY_SEND_RETRIES` (2) more attempts, with jittered backoff (up to 0.5 s, then 1 s, 2 s, …) or the `Retry-After` the API sent. Waits go through Laravel's `Sleep`, so `Sleep::fake()` skips them in tests.

**A retry never sends twice.** Without an `idempotencyKey`, `send` and `batch` make a random one, reused by every retry of that call. That only covers the package's own retries: calling `send` again is a new email. Give your own key, built from the event behind the email (`order-confirmation/{$order->id}`), and your own retries (a re-run job, a redelivered message) are safe too. Keys are 1–256 printable ASCII characters, kept 24 hours ([Idempotency](https://charchy.krd/docs/idempotency)).

In a queued job, let retryable failures go back on the queue and fail the job on a refusal:

```php
try {
    $id = $charchy->emails()->send([...], idempotencyKey: "receipt/{$this->order->id}")['id'];
} catch (CharchySendException $exception) {
    if (! $exception->isRetryable()) {
        $this->fail($exception); // 402, 403, 422…: a retry won't change it

        return;
    }
    throw $exception; // 429, 5xx, network: the queue retries with $backoff
}
```

## Webhooks

Set the signing secret, and `POST /charchy/webhook` is registered:

```ini
CHARCHY_WEBHOOK_SECRET=whsec_…
```

In the dashboard, under **Webhooks**, add `https://myapp.com/charchy/webhook`. Each request is verified ([Standard Webhooks](https://www.standardwebhooks.com): HMAC-SHA256 of the raw body, constant-time compare, every signature tried during a secret rotation, a timestamp more than 5 minutes off refused as a replay). Then `WebhookReceived` is dispatched, followed by the event's own class:

| Event type | Laravel event (`Charchy\Send\Laravel\Events\…`) | Helpers |
|---|---|---|
| `email.sent` | `EmailSent` | |
| `email.delivered` | `EmailDelivered` | `recipient()` |
| `email.delivery_delayed` | `EmailDeliveryDelayed` | `recipient()` |
| `email.bounced` | `EmailBounced` | `recipient()`, `bounce()`, `isPermanent()` |
| `email.complained` | `EmailComplained` | `recipient()` |
| `email.failed` | `EmailFailed` | `reason()` |
| `email.suppressed` | `EmailSuppressed` | `recipient()`, `reason()` |
| `email.expired` | `EmailExpired` | `reason()` |
| `email.canceled` | `EmailCanceled` | |
| `domain.verified` | `DomainVerified` | `domain()` |
| `domain.failed` | `DomainFailed` | `domain()` |
| `account.paused` | `AccountPaused` | `code()`, `reason()` |
| `account.resumed` | `AccountResumed` | |
| `balance.low` | `BalanceLow` | `usedPercent()`, `emailsLeft()` |
| every event, and types added later | `WebhookReceived` | |

Every event has `id()`, `type()`, `createdAt()`, `data()`, `isTestSample()` (a sample from **Send test event**) and `$payload` (the event as sent). Email events add `emailId()`, `from()`, `to()`, `subject()`, `tags()` and `sentWithTestKey()`. Full payloads: [Events reference](https://charchy.krd/docs/events).

```php
use Charchy\Send\Laravel\Events\EmailBounced;
use Illuminate\Contracts\Queue\ShouldQueue;

class MarkAddressUndeliverable implements ShouldQueue
{
    public function handle(EmailBounced $event): void
    {
        if ($event->isPermanent()) {
            User::where('email', $event->recipient())->update(['email_undeliverable_at' => now()]);
        }
    }
}
```

Laravel discovers listeners in `app/Listeners` by their type-hint. Otherwise register them with `Event::listen(EmailBounced::class, MarkAddressUndeliverable::class)`.

- **Answer fast.** Charchy Send waits 5 seconds. Make slow listeners `ShouldQueue` so the route answers `204` at once.
- **Expect duplicates and any order.** Dedupe by `$event->id()` and order by `createdAt()`.
- The route answers `400` to a request that fails verification. It answers `500` when the secret is missing or malformed, or a listener throws, so Charchy Send retries the event once you've fixed it.

**CSRF.** The package's route is outside the `web` middleware group, so it has no CSRF check and needs no exemption. If you add `web` to `charchy-send.webhooks.middleware`, or verify on a route of your own in `routes/web.php`, exempt it in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->validateCsrfTokens(except: ['charchy/webhook']); // Laravel 11 and 12
    // Laravel 13: $middleware->preventRequestForgery(except: ['charchy/webhook']) (it still accepts validateCsrfTokens)
})
```

**Your own route** instead of the package's (set `CHARCHY_WEBHOOK_ENABLED=false`):

```php
use Charchy\Send\Laravel\Http\Middleware\VerifyWebhookSignature;

Route::post('/webhooks/charchy', function (Request $request) {
    $event = $request->attributes->get(VerifyWebhookSignature::EVENT_ATTRIBUTE); // the verified array
    // …
    return response()->noContent();
})->middleware(VerifyWebhookSignature::class);
```

Or verify anywhere with the verifier, which throws a `WebhookVerificationException` with a `$reason`:

```php
use Charchy\Send\Laravel\Webhooks\WebhookVerifier;

$event = app(WebhookVerifier::class)->verify($request->getContent(), $request->headers); // the RAW body
```

| `charchy-send.webhooks.*` | Default | |
|---|---|---|
| `enabled` (`CHARCHY_WEBHOOK_ENABLED`) | `null` | `null`: on once a secret is set. `true` / `false`: your choice. |
| `path` (`CHARCHY_WEBHOOK_PATH`) | `charchy/webhook` | |
| `middleware` | `[]` | e.g. `['throttle:120,1']` |
| `tolerance` | `300` | Seconds a timestamp may be off. |

## Testing

**In your test suite**, keep everything local:

```php
use Illuminate\Support\Facades\Http;

Http::fake(['api.charchy.krd/*' => Http::response(['id' => 'em_test', 'status' => 'queued'])]);
```

`Mail::fake()` works as always: faked mail never reaches the transport. For the webhook route, sign your own payloads with `WebhookSigner` (it uses `CHARCHY_WEBHOOK_SECRET`):

```php
use Charchy\Send\Laravel\Testing\WebhookSigner;

$event = ['id' => 'evt_test_1', 'type' => 'email.bounced', 'created_at' => now()->toIso8601String(), 'data' => [
    'email_id' => 'em_test', 'recipient' => 'old@example.com', 'bounce' => ['type' => 'permanent'],
]];

$this->postJson('/charchy/webhook', $event, WebhookSigner::headers($event))->assertNoContent();
```

**Against the real API**, use a test key in development, staging and CI. It is free, goes through every check, and fires real webhooks, but nothing reaches an inbox. The magic addresses play out a known outcome with test and live keys alike:

| Address | Outcome | Webhooks |
|---|---|---|
| `delivered@sim.charchy.krd` | Delivered | `email.sent`, `email.delivered` |
| `bounced@sim.charchy.krd` | Hard bounce | `email.sent`, `email.bounced` |
| `complained@sim.charchy.krd` | Delivered, then marked as spam | `email.sent`, `email.delivered`, `email.complained` |
| `suppressed@sim.charchy.krd` | Skipped as suppressed | `email.suppressed` |
| `delayed@sim.charchy.krd` | Delayed, then delivered | `email.sent`, `email.delivery_delayed`, `email.delivered` |

Add a label to tell tests apart: `CharchySend::testAddress('bounced', 'signup')` gives `bounced+signup@sim.charchy.krd`. To try it from `php artisan tinker`:

```php
Mail::raw('It works.', fn ($message) => $message->to('delivered@sim.charchy.krd')->subject('Hello'));
```

It shows on the dashboard's **Emails** page a moment later. See [Test mode](https://charchy.krd/docs/test-mode).

## Errors

Every failure is a `Charchy\Send\Laravel\Exceptions\CharchySendException`:

| Property / method | |
|---|---|
| `$errorCode` | One of the [API's codes](https://charchy.krd/docs/errors), as constants: `CharchySendException::PLAN_REQUIRED`, `::INSUFFICIENT_BALANCE`, `::DOMAIN_NOT_VERIFIED`, `::SCHEDULE_OUT_OF_RANGE`, …. Or a package code: `::NETWORK_ERROR` (no answer, or a timeout) or `::INVALID_RESPONSE` (not the API's JSON: a proxy page, a redirect). Match on it, never on the message. |
| `getMessage()` | For people. It may change. |
| `$status` / `getCode()` | The HTTP status. `null` / `0` when no answer came back, or a local check refused the input and nothing was sent. |
| `$field` | The request field at fault (`to[1].name`, `scheduled_at`, `idempotency_key`). |
| `$docs` | The code's section of charchy.krd/docs/errors. |
| `$requestId` | `x-request-id`. Quote it to support@charchy.krd. |
| `$retryAfter` | `Retry-After` in seconds, when the API sent one. |
| `$items` | A refused batch: every invalid email as `['index', 'code', 'field', 'message']`. |
| `is(...$codes)` | `$exception->is(CharchySendException::PLAN_REQUIRED)` |
| `isRetryable()` | `true` for no answer, `429`, `5xx` and `409 idempotency_in_flight`. |

Laravel's log gets `charchy_error_code`, `charchy_request_id` and the rest as context when the exception is reported.

Your input is checked before anything is sent: a line break in an address, a malformed idempotency key, an id that isn't `em_…`. Each throws `validation_error` with `$field` set and `$status` `null`. A missing `CHARCHY_SEND_KEY` throws `missing_api_key` on the first send, saying what to set. A key that isn't `chy_live_…` / `chy_test_…` throws `invalid_api_key`, and the value is never echoed. A bad `base_url`, `timeout` or `retries` throws an `InvalidConfigurationException` naming the setting.

## Upgrading from the copy-paste Laravel guide

If you followed [charchy.krd/docs/guides/laravel](https://charchy.krd/docs/guides/laravel) before this package existed:

1. `composer require charchy/send-laravel`. Your `config/services.php` `charchy_send` keys still work, but `CHARCHY_SEND_KEY`, `CHARCHY_SEND_FROM` and `CHARCHY_WEBHOOK_SECRET` in `.env` are all it needs.
2. Delete `app/Services/CharchySend.php` and `app/Mail/CharchySendTransport.php`, and the `Mail::extend('charchy', …)` in `AppServiceProvider`. The package registers the `charchy` mailer. Replace `app(CharchySend::class)->send($email, $key)` with `CharchySend::emails()->send($email, $key)['id']`.
3. Mailables keep working. The `X-Charchy-Idempotency-Key` and `X-Charchy-Expires-At` headers are the same, and `CharchyHeaders::make()` writes them for you. Embedded images are now sent inline instead of dropped.
4. For webhooks, either delete your controller, its route and the CSRF exemption, and listen to the events above (the package's route is `/charchy/webhook`; update the URL in the dashboard), or keep your route and swap `standard-webhooks/standard-webhooks` for the `VerifyWebhookSignature` middleware.

## Versioning

Semantic versioning. Until 1.0, a minor version may change the API and a patch never does. See [CHANGELOG.md](CHANGELOG.md). Security issues: [SECURITY.md](SECURITY.md).

## License

MIT
