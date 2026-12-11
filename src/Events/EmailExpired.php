<?php

namespace Charchy\Send\Laravel\Events;

/** `email.expired` — it couldn't leave before its expires_at, or was held 3 days past its due time. Refunded. */
class EmailExpired extends EmailEvent
{
    /** Why, in words. */
    public function reason(): ?string
    {
        $expired = $this->data()['expired'] ?? null;

        return is_array($expired) && is_string($expired['reason'] ?? null) ? $expired['reason'] : null;
    }
}
