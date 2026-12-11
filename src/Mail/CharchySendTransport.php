<?php

namespace Charchy\Send\Laravel\Mail;

use Charchy\Send\Laravel\CharchySend;
use Charchy\Send\Laravel\Exceptions\CharchySendException;
use Charchy\Send\Laravel\Support\AddressFormatter;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;

/**
 * The `charchy` mail transport: every Mailable, notification, Markdown mail
 * and Laravel's own password-reset and verification emails go through
 * `POST /v1/emails`.
 *
 * - From, To, Cc, Bcc, Reply-To, Subject, HTML and text bodies map to the
 *   API's fields; attachments to `attachments`, and inline images
 *   (`$message->embed()`) keep their `content_id`, so `<img src="cid:…">`
 *   still shows.
 * - The Envelope's `metadata` (and `tags`, as `name: true`) become the API's
 *   tags; your own headers become `headers`.
 * - CharchyHeaders' control headers set the idempotency key, `scheduled_at`
 *   and `expires_at`, and are never forwarded.
 * - Without an idempotency key the key is a hash of the email, so a retried
 *   queued job never sends twice (set `charchy-send.mail.content_idempotency`
 *   to false for a random key per send).
 * - The email's `em_…` id becomes the sent message's id
 *   (`Mail::send(...)->getMessageId()`) and its `X-Charchy-Email-Id` header,
 *   which `MessageSent` listeners can read.
 * - A refusal throws a CharchySendException (a Symfony transport exception,
 *   so a `failover` mailer moves on).
 *
 * @phpstan-import-type EmailInput from \Charchy\Send\Laravel\Emails
 */
class CharchySendTransport extends AbstractTransport
{
    /** Set by the API itself, refused if sent; lower-cased. `content-*` and `dkim-*`/`x-ses-*` are matched by prefix. */
    private const RESERVED_HEADERS = [
        'from', 'to', 'cc', 'bcc', 'subject', 'reply-to', 'sender', 'date', 'return-path', 'message-id', 'mime-version',
    ];

    private const RESERVED_HEADER_PREFIXES = ['content-', 'dkim-', 'x-ses-'];

    /** The API's rule for `content_id`. */
    private const CONTENT_ID_PATTERN = '/^[A-Za-z0-9._@-]{1,100}$/';

    public function __construct(
        private readonly CharchySend $client,
        private readonly bool $contentIdempotency = true,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        if (! $original instanceof Message) {
            throw CharchySendException::invalidInput('message', 'The charchy mailer sends Symfony Email messages, not raw MIME.');
        }
        $email = MessageConverter::toEmail($original);
        $headers = $email->getHeaders();

        $body = $this->payload($email);
        $idempotencyKey = $headers->get(CharchyHeaders::IDEMPOTENCY_KEY)?->getBodyAsString()
            ?? ($this->contentIdempotency ? 'laravel/'.hash('sha256', serialize($body)) : null);

        /** @var EmailInput $body */
        $accepted = $this->client->emails()->send($body, $idempotencyKey);

        $message->setMessageId($accepted['id']);
        $original->getHeaders()->remove(CharchyHeaders::EMAIL_ID);
        $original->getHeaders()->addTextHeader(CharchyHeaders::EMAIL_ID, $accepted['id']);
    }

    /**
     * The API's request body for this email.
     *
     * @return array<string, mixed>
     */
    public function payload(Email $email): array
    {
        $headers = $email->getHeaders();
        $from = $email->getFrom();
        $html = $this->bodyString($email->getHtmlBody());
        [$attachments, $html] = $this->attachments($email, $html);

        return array_filter([
            'from' => $from === [] ? null : $this->address($from[0], 'from'),
            'to' => $this->addresses($email->getTo(), 'to'),
            'cc' => $this->addresses($email->getCc(), 'cc'),
            'bcc' => $this->addresses($email->getBcc(), 'bcc'),
            'reply_to' => $this->addresses($email->getReplyTo(), 'reply_to'),
            'subject' => $email->getSubject(),
            'html' => $html,
            'text' => $this->bodyString($email->getTextBody()),
            'headers' => $this->customHeaders($email),
            'tags' => $this->tags($email),
            'scheduled_at' => $headers->get(CharchyHeaders::SCHEDULED_AT)?->getBodyAsString(),
            'expires_at' => $headers->get(CharchyHeaders::EXPIRES_AT)?->getBodyAsString(),
            'attachments' => $attachments,
        ], fn ($value) => $value !== null && $value !== []);
    }

    public function __toString(): string
    {
        return 'charchy';
    }

    private function address(Address $address, string $field): string
    {
        return AddressFormatter::write($address->getAddress(), $address->getName(), $field);
    }

    /**
     * @param  Address[]  $addresses
     * @return list<string>
     */
    private function addresses(array $addresses, string $field): array
    {
        return array_map(
            fn (Address $address, int $index) => $this->address($address, "{$field}[{$index}]"),
            array_values($addresses),
            array_keys(array_values($addresses)),
        );
    }

    /** @param  resource|string|null  $body */
    private function bodyString(mixed $body): ?string
    {
        if (is_resource($body)) {
            $contents = stream_get_contents($body);

            return $contents === false ? null : $contents;
        }

        return is_string($body) ? $body : null;
    }

    /**
     * The Envelope's `metadata` as tags; a Laravel `tag('welcome')` as `welcome: true`.
     *
     * @return array<string, string>
     */
    private function tags(Email $email): array
    {
        $tags = [];
        foreach ($email->getHeaders()->all() as $header) {
            if ($header instanceof TagHeader) {
                $tags[$header->getValue()] ??= 'true';
            }
        }
        foreach ($email->getHeaders()->all() as $header) {
            if ($header instanceof MetadataHeader) {
                $tags[$header->getKey()] = $header->getValue();
            }
        }

        return $tags;
    }

    /**
     * Every header that is not a reserved one, a tag or metadata, or a Charchy control header.
     *
     * @return array<string, string>
     */
    private function customHeaders(Email $email): array
    {
        $custom = [];
        foreach ($email->getHeaders()->all() as $header) {
            if (! $header instanceof HeaderInterface || $header instanceof TagHeader || $header instanceof MetadataHeader) {
                continue;
            }
            $name = strtolower($header->getName());
            if (in_array($name, self::RESERVED_HEADERS, true) || in_array($name, CharchyHeaders::CONTROL_HEADERS, true)) {
                continue;
            }
            foreach (self::RESERVED_HEADER_PREFIXES as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    continue 2;
                }
            }
            $custom[$header->getName()] = $header->getBodyAsString();
        }

        return $custom;
    }

    /**
     * The API's attachments, and the HTML with inline-image references
     * rewritten when an image needed a new content id.
     *
     * An inline image (`$message->embed()` / `embedData()`, or an attachment
     * the HTML references as `cid:<name>`) is sent with a `content_id`, the
     * one the HTML points at.
     *
     * @return array{0: list<array<string, string>>, 1: string|null}
     */
    private function attachments(Email $email, ?string $html): array
    {
        $attachments = [];
        $replacements = [];
        foreach ($email->getAttachments() as $part) {
            $name = $part->getFilename() ?? $part->getName();
            $referencedByName = $name !== null && $html !== null && str_contains($html, 'cid:'.$name);
            $inline = $part->getDisposition() === 'inline' || $referencedByName
                || ($part->hasContentId() && $html !== null && str_contains($html, 'cid:'.$part->getContentId()));

            $attachment = [
                'filename' => $name ?? ($part->hasContentId() ? $part->getContentId() : 'attachment'),
                'content' => base64_encode($part->getBody()),
                'content_type' => $part->getContentType(),
            ];
            if ($inline) {
                $contentId = $part->hasContentId() ? $part->getContentId() : null;
                if ($contentId === null || preg_match(self::CONTENT_ID_PATTERN, $contentId) !== 1) {
                    $contentId = $name !== null && preg_match(self::CONTENT_ID_PATTERN, $name) === 1
                        ? $name
                        : bin2hex(random_bytes(16)).'@charchy';
                }
                if ($name !== null && $referencedByName && $name !== $contentId) {
                    $replacements['cid:'.$name] = 'cid:'.$contentId;
                }
                if ($part->hasContentId() && $part->getContentId() !== $contentId) {
                    $replacements['cid:'.$part->getContentId()] = 'cid:'.$contentId;
                }
                $attachment['content_id'] = $contentId;
            }
            $attachments[] = $attachment;
        }

        return [$attachments, $html === null || $replacements === [] ? $html : strtr($html, $replacements)];
    }
}
