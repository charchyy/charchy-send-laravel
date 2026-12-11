<?php

namespace Charchy\Send\Laravel\Events;

/** `email.failed` — it couldn't be sent and won't be retried. Refunded. */
class EmailFailed extends EmailEvent
{
    /** Why, in words. */
    public function reason(): ?string
    {
        $failed = $this->data()['failed'] ?? null;

        return is_array($failed) && is_string($failed['reason'] ?? null) ? $failed['reason'] : null;
    }
}
