<?php

namespace Charchy\Send\Laravel\Events;

/** `domain.verified` — a sending domain is verified and ready to send from. */
class DomainVerified extends WebhookEvent
{
    /** The sending domain, e.g. `myapp.com`. */
    public function domain(): string
    {
        return $this->dataString('domain') ?? '';
    }
}
