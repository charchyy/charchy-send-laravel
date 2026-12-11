<?php

namespace Charchy\Send\Laravel\Events;

/** `domain.failed` — a sending domain's verification failed, or a verified one lost its DKIM records. */
class DomainFailed extends WebhookEvent
{
    /** The sending domain, e.g. `myapp.com`. */
    public function domain(): string
    {
        return $this->dataString('domain') ?? '';
    }
}
