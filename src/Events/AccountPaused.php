<?php

namespace Charchy\Send\Laravel\Events;

/** `account.paused` — live sending was paused for your workspace; new live sends answer sending_paused. */
class AccountPaused extends WebhookEvent
{
    /** `bounce_rate`, `complaint_rate`, `not_transactional`, `provider_paused`, `reputation_finding` or `manual`. */
    public function code(): ?string
    {
        return $this->dataString('code');
    }

    /** Why, in words, with the numbers when there are some. */
    public function reason(): ?string
    {
        return $this->dataString('reason');
    }
}
