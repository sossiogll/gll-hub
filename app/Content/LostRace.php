<?php

declare(strict_types=1);

namespace App\Content;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

/** What to do when another writer got to a unique index first: read again and write again, a bounded number of times. */
final class LostRace
{
    private const ATTEMPTS = 10;

    private const PAUSE_MICROSECONDS = 20_000;

    /**
     * @template T
     * @param Closure(): T $write reads what is there and writes, all of it again at every attempt
     * @param string $what for the error, when every attempt was lost
     * @return T
     */
    public static function retry(Closure $write, string $what): mixed
    {
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            try {
                return $write();
            } catch (UniqueConstraintViolationException) {
                // The writers that lost together would lose together again without a different wait each.
                usleep(random_int(0, self::PAUSE_MICROSECONDS * $attempt));
            }
        }

        throw new RuntimeException("{$what}: lost to other writers " . self::ATTEMPTS . ' times');
    }
}
