<?php

namespace Charchy\Send\Laravel;

use Charchy\Send\Laravel\Exceptions\CharchySendException;
use Charchy\Send\Laravel\Http\ApiClient;
use Charchy\Send\Laravel\Support\AddressFormatter;
use Charchy\Send\Laravel\Support\ApiDate;
use DateTimeInterface;
use Illuminate\Support\Str;
use Symfony\Component\Mime\MimeTypes;

/**
 * The `/v1/emails` endpoints. Every method returns the API's JSON answer as
 * an array (snake_case keys, as documented at charchy.krd/docs/api-reference)
 * or throws a CharchySendException.
 *
 * @phpstan-type AddressInput string|array{email?: string, address?: string, name?: string}|\Symfony\Component\Mime\Address|\Illuminate\Mail\Mailables\Address
 * @phpstan-type Attachment array{filename?: string, content?: string, content_type?: string, content_id?: string, path?: string}
 * @phpstan-type EmailInput array{
 *     from?: AddressInput,
 *     to: AddressInput|list<AddressInput>,
 *     cc?: AddressInput|list<AddressInput>,
 *     bcc?: AddressInput|list<AddressInput>,
 *     reply_to?: AddressInput|list<AddressInput>,
 *     subject: string,
 *     html?: string,
 *     text?: string,
 *     headers?: array<string, string>,
 *     tags?: array<string, string>|list<array{name: string, value: string}>,
 *     scheduled_at?: DateTimeInterface|string,
 *     expires_at?: DateTimeInterface|string,
 *     attachments?: list<Attachment>,
 * }
 * @phpstan-type AcceptedEmail array{id: string, status: string}
 */
class Emails
{
    /** The API's rule: 1–256 printable ASCII characters. */
    private const IDEMPOTENCY_KEY_PATTERN = '/^[\x20-\x7e]{1,256}$/';

    private const EMAIL_ID_PATTERN = '/^em_[A-Za-z0-9]+$/';

    public function __construct(
        private readonly ApiClient $api,
        private readonly ?string $defaultFrom = null,
    ) {}

    /**
     * `POST /v1/emails` — accept one email; the answer comes back at once.
     *
     *     CharchySend::emails()->send([
     *         'to' => $user->email,
     *         'subject' => 'Your sign-in code: 482910',
     *         'text' => 'Your code is 482910.',
     *         'expires_at' => now()->addMinutes(10),
     *         'tags' => ['type' => 'signin_code'],
     *     ], idempotencyKey: "signin-code/{$code->id}");
     *
     * `from` defaults to CHARCHY_SEND_FROM, else MAIL_FROM_ADDRESS. Without an
     * `$idempotencyKey` a random one is made and reused by every retry of this
     * call — so a retry never sends twice; give your own, built from the event
     * behind the email, to make your own retries (a re-run job) safe too.
     *
     * @param  EmailInput  $email
     * @return AcceptedEmail
     *
     * @throws CharchySendException
     */
    public function send(array $email, ?string $idempotencyKey = null): array
    {
        $key = $this->idempotencyKey($idempotencyKey);
        $body = $this->prepareEmail($email, '', allowAttachments: true);

        /** @var AcceptedEmail */
        return $this->api->request('POST', '/emails', json: $body, idempotencyKey: $key);
    }

    /**
     * `POST /v1/emails/batch` — up to 100 emails without attachments; all
     * accepted or none (`422` lists every invalid email in `$exception->items`).
     *
     * @param  list<EmailInput>  $emails
     * @return array{emails: list<AcceptedEmail>} The ids, in the order sent.
     *
     * @throws CharchySendException
     */
    public function batch(array $emails, ?string $idempotencyKey = null): array
    {
        $key = $this->idempotencyKey($idempotencyKey);
        $prepared = [];
        foreach ($emails as $email) {
            $index = count($prepared);
            $prepared[] = $this->prepareEmail($email, "emails[{$index}].", allowAttachments: false);
        }

        /** @var array{emails: list<AcceptedEmail>} */
        return $this->api->request('POST', '/emails/batch', json: ['emails' => $prepared], idempotencyKey: $key);
    }

    /**
     * `GET /v1/emails/{id}` — status, recipients, tags and the event timeline (kept 30 days).
     *
     * @return array{id: string, status: string, from: string, to: list<string>, cc: list<string>, bcc: list<string>, reply_to: list<string>, subject: string, tags: array<string, string>, test: bool, created_at: string, scheduled_at: string|null, expires_at: string|null, events: list<array<string, mixed>>}
     *
     * @throws CharchySendException
     */
    public function get(string $id): array
    {
        /** @phpstan-ignore return.type */
        return $this->api->request('GET', '/emails/'.$this->checkId($id));
    }

    /**
     * `GET /v1/emails` — one page of the last 30 days, newest first.
     *
     * @param  array{limit?: int, after?: string, status?: string, tag?: string, to?: string}  $filters  `tag` as `key:value`; `after` is the previous page's `next_cursor`.
     * @return array{data: list<array<string, mixed>>, has_more: bool, next_cursor?: string}
     *
     * @throws CharchySendException
     */
    public function list(array $filters = []): array
    {
        /** @phpstan-ignore return.type */
        return $this->api->request('GET', '/emails', query: array_intersect_key($filters, array_flip(['limit', 'after', 'status', 'tag', 'to'])));
    }

    /**
     * `PATCH /v1/emails/{id}` — a new `scheduled_at` while the email is still
     * `scheduled`: up to 7 days ahead, Growth plan or higher (`403 plan_required`).
     *
     * @return array{id: string, status: string, scheduled_at: string}
     *
     * @throws CharchySendException
     */
    public function reschedule(string $id, DateTimeInterface|string $scheduledAt): array
    {
        $id = $this->checkId($id);

        /** @var array{id: string, status: string, scheduled_at: string} */
        return $this->api->request('PATCH', "/emails/{$id}", json: ['scheduled_at' => ApiDate::format($scheduledAt, 'scheduled_at')]);
    }

    /**
     * `POST /v1/emails/{id}/cancel` — while `scheduled` or `queued`; refunded.
     * Canceling twice answers the same.
     *
     * @return AcceptedEmail
     *
     * @throws CharchySendException
     */
    public function cancel(string $id): array
    {
        $id = $this->checkId($id);

        /** @var AcceptedEmail */
        return $this->api->request('POST', "/emails/{$id}/cancel");
    }

    /** Your key, checked; or a random one so this call's own retries can't send twice. */
    private function idempotencyKey(?string $given): string
    {
        if ($given === null) {
            return (string) Str::uuid();
        }
        if (preg_match(self::IDEMPOTENCY_KEY_PATTERN, $given) !== 1) {
            throw CharchySendException::invalidInput('idempotency_key', 'The idempotency key must be 1–256 printable ASCII characters (no line breaks, tabs or non-Latin letters), e.g. "order-confirmation/4821".');
        }

        return $given;
    }

    /** An `em_…` id, checked before it becomes part of the URL. */
    private function checkId(string $id): string
    {
        if (preg_match(self::EMAIL_ID_PATTERN, $id) !== 1) {
            throw CharchySendException::invalidInput('id', 'The id must be an email id like "em_8f2k1x9q4w7m3n5p6r0s2t4v".');
        }

        return $id;
    }

    /**
     * @param  array<mixed>  $email
     * @return array<string, mixed>
     */
    private function prepareEmail(array $email, string $prefix, bool $allowAttachments): array
    {
        if (! array_key_exists('from', $email) && $this->defaultFrom !== null && $this->defaultFrom !== '') {
            $email['from'] = $this->defaultFrom;
        }
        if (array_key_exists('from', $email)) {
            $email['from'] = AddressFormatter::format($email['from'], $prefix.'from');
        }
        foreach (['to', 'cc', 'bcc', 'reply_to'] as $field) {
            if (array_key_exists($field, $email) && $email[$field] !== null) {
                $email[$field] = AddressFormatter::formatList($email[$field], $prefix.$field);
            }
        }
        foreach (['scheduled_at', 'expires_at'] as $field) {
            if (array_key_exists($field, $email) && $email[$field] !== null) {
                $email[$field] = ApiDate::format($email[$field], $prefix.$field);
            }
        }
        if ($allowAttachments && is_array($email['attachments'] ?? null)) {
            $email['attachments'] = array_map(
                fn (mixed $attachment, int $index) => $this->prepareAttachment($attachment, "{$prefix}attachments[{$index}]"),
                array_values($email['attachments']),
                array_keys(array_values($email['attachments'])),
            );
        }

        /** @var array<string, mixed> */
        return array_filter($email, fn ($value) => $value !== null);
    }

    /**
     * `['path' => storage_path('invoice.pdf')]` is read and base64-encoded,
     * its filename and content type filled in; `content` is sent as given
     * (base64).
     *
     * @return array<string, mixed>
     */
    private function prepareAttachment(mixed $attachment, string $field): array
    {
        if (! is_array($attachment)) {
            throw CharchySendException::invalidInput($field, "{$field} must be an array: ['path' => …] or ['filename' => …, 'content' => base64, 'content_type' => …].");
        }
        $path = $attachment['path'] ?? null;
        unset($attachment['path']);
        if (! is_string($path) || array_key_exists('content', $attachment)) {
            /** @var array<string, mixed> */
            return $attachment;
        }
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            throw CharchySendException::invalidInput("{$field}.path", "{$field}.path is not a readable file.");
        }

        /** @var array<string, mixed> */
        return [
            'filename' => $attachment['filename'] ?? basename($path),
            'content' => base64_encode($contents),
            'content_type' => $attachment['content_type'] ?? (MimeTypes::getDefault()->guessMimeType($path) ?? 'application/octet-stream'),
        ] + $attachment;
    }
}
