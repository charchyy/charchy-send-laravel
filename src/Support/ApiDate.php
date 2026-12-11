<?php

namespace Charchy\Send\Laravel\Support;

use Charchy\Send\Laravel\Exceptions\CharchySendException;
use DateTimeInterface;

/** `scheduled_at` and `expires_at` as the API reads them: ISO 8601 with a time zone. */
final class ApiDate
{
    /**
     * A `DateTimeInterface` (Carbon, `now()->addMinutes(10)`) becomes ISO 8601
     * with milliseconds and its offset; a string is sent as it is (the API
     * checks it — it must carry a time zone).
     *
     * @throws CharchySendException `validation_error`, nothing sent
     */
    public static function format(mixed $value, string $field): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::RFC3339_EXTENDED);
        }
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        throw CharchySendException::invalidInput($field, "{$field} must be a DateTimeInterface (like now()->addMinutes(10)) or an ISO 8601 string with a time zone.");
    }
}
