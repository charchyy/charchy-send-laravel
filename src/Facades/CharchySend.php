<?php

namespace Charchy\Send\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Charchy\Send\Laravel\Emails emails()
 * @method static \Charchy\Send\Laravel\Images images()
 * @method static array{plan: array<string, mixed>|null, credits: array<string, mixed>|null, daily: array<string, mixed>, rate_limit: array<string, mixed>, test: array<string, mixed>} usage()
 * @method static string|null mode()
 * @method static string testAddress(string $outcome, string|null $label = null)
 *
 * @see \Charchy\Send\Laravel\CharchySend
 */
class CharchySend extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Charchy\Send\Laravel\CharchySend::class;
    }
}
