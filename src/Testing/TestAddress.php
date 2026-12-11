<?php

namespace Charchy\Send\Laravel\Testing;

use InvalidArgumentException;

/**
 * Magic addresses that play out a known outcome — free, with test or live
 * keys, never reaching a real inbox (charchy.krd/docs/test-mode):
 *
 *     TestAddress::for('bounced', 'signup-42'); // "bounced+signup-42@sim.charchy.krd"
 */
final class TestAddress
{
    public const DELIVERED = 'delivered';

    public const BOUNCED = 'bounced';

    public const COMPLAINED = 'complained';

    public const SUPPRESSED = 'suppressed';

    public const DELAYED = 'delayed';

    public const OUTCOMES = [self::DELIVERED, self::BOUNCED, self::COMPLAINED, self::SUPPRESSED, self::DELAYED];

    public const DOMAIN = 'sim.charchy.krd';

    /**
     * The label (letters, digits, `_`, `-`, up to 40) tells your tests apart
     * in the dashboard. Throws on an unknown outcome or label: those are bugs
     * in the test, not answers.
     */
    public static function for(string $outcome, ?string $label = null): string
    {
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw new InvalidArgumentException('[charchy/send-laravel] Unknown simulated outcome. Use one of: '.implode(', ', self::OUTCOMES).'.');
        }
        if ($label === null) {
            return $outcome.'@'.self::DOMAIN;
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,40}$/', $label) !== 1) {
            throw new InvalidArgumentException('[charchy/send-laravel] A test address label is 1–40 letters, digits, _ or -.');
        }

        return "{$outcome}+{$label}@".self::DOMAIN;
    }
}
