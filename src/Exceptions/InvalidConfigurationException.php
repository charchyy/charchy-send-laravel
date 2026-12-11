<?php

namespace Charchy\Send\Laravel\Exceptions;

use InvalidArgumentException;

/** A value in config/charchy-send.php can't be used. The message says which and how to fix it. */
class InvalidConfigurationException extends InvalidArgumentException
{
    public static function because(string $message): self
    {
        return new self('[charchy/send-laravel] '.$message);
    }
}
