<?php

namespace Charchy\Send\Laravel\Events;

/** `email.bounced` — a recipient's server refused it. A permanent bounce suppresses the address. One per recipient. */
class EmailBounced extends EmailEvent
{
    /**
     * `type` (`permanent`, `transient`, `undetermined`), `sub_type`, `message` and, when the server gave one, `diagnostic_code`.
     *
     * @return array<string, string>
     */
    public function bounce(): array
    {
        $bounce = $this->data()['bounce'] ?? [];

        /** @var array<string, string> */
        return is_array($bounce) ? array_filter($bounce, 'is_string') : [];
    }

    /** A hard bounce: the address does not exist and is now suppressed. */
    public function isPermanent(): bool
    {
        return ($this->bounce()['type'] ?? null) === 'permanent';
    }
}
