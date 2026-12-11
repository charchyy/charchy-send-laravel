<?php

namespace Charchy\Send\Laravel\Events;

/** `balance.low` — 80% of your emails since your last top-up are used (usedPercent() 80), or all of them (100). */
class BalanceLow extends WebhookEvent
{
    /** `80` or `100`. */
    public function usedPercent(): int
    {
        $value = $this->data()['used_percent'] ?? 0;

        return is_int($value) ? $value : 0;
    }

    /** Plan emails plus credits left now. */
    public function emailsLeft(): int
    {
        $value = $this->data()['emails_left'] ?? 0;

        return is_int($value) ? $value : 0;
    }
}
