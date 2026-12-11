<?php

namespace Charchy\Send\Laravel\Events;

/**
 * An `email.*` event. `data` has `email_id`, `from`, `to`, `subject`,
 * `created_at` (when the email was accepted), `tags` and `test`.
 */
abstract class EmailEvent extends WebhookEvent
{
    /** `em_…` — what `CharchySend::emails()->send()` and the mailer returned. */
    public function emailId(): string
    {
        return $this->dataString('email_id') ?? '';
    }

    /**
     * The one address a per-recipient event is about (delivered, delivery
     * delayed, bounced, complained, suppressed) — possibly a cc or bcc. Null
     * on sent, failed, expired and canceled, which come once per email.
     */
    public function recipient(): ?string
    {
        return $this->dataString('recipient');
    }

    public function from(): string
    {
        return $this->dataString('from') ?? '';
    }

    /** @return list<string> */
    public function to(): array
    {
        $to = $this->data()['to'] ?? [];

        return is_array($to) ? array_values(array_filter($to, 'is_string')) : [];
    }

    public function subject(): string
    {
        return $this->dataString('subject') ?? '';
    }

    /** @return array<string, string> */
    public function tags(): array
    {
        $tags = $this->data()['tags'] ?? [];

        /** @var array<string, string> */
        return is_array($tags) ? array_filter($tags, 'is_string') : [];
    }

    /** True when the email was sent with a test key (`chy_test_…`). */
    public function sentWithTestKey(): bool
    {
        return ($this->data()['test'] ?? false) === true;
    }
}
