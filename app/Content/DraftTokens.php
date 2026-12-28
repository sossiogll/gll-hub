<?php

declare(strict_types=1);

namespace App\Content;

use App\Models\User;
use InvalidArgumentException;

/**
 * What a program shows to write drafts, and nothing else. Its name says which program it is: a new token with the
 * same name goes on with the same drafts.
 */
final class DraftTokens
{
    public const ABILITY = 'drafts';

    public const MAX_NAME = 100;

    /** @return string the token, which is not stored and cannot be read again */
    public static function issue(User $by, string $program, int $days): string
    {
        $program = trim($program);
        $max = (int) config('gllhub.drafts.token_days');
        if ($program === '' || mb_strlen($program) > self::MAX_NAME || $days < 1 || $days > $max) {
            throw new InvalidArgumentException("A token needs a name and lasts from 1 to {$max} days.");
        }

        return $by->createToken($program, [self::ABILITY], now()->addDays($days))->plainTextToken;
    }
}
