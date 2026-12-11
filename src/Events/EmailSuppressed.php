<?php

namespace Charchy\Send\Laravel\Events;

/** `email.suppressed` — a recipient was skipped: it is on your suppression list. Not charged. One per recipient. */
class EmailSuppressed extends EmailEvent
{
    /** `previous_bounce` or `previous_complaint`. */
    public function reason(): ?string
    {
        $suppressed = $this->data()['suppressed'] ?? null;

        return is_array($suppressed) && is_string($suppressed['reason'] ?? null) ? $suppressed['reason'] : null;
    }
}
