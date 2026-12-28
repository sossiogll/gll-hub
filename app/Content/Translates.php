<?php

declare(strict_types=1);

namespace App\Content;

/** Which content a draft translates, and which text of the original the program had before it. */
final readonly class Translates
{
    /** @param string $revision the hash of the original's text */
    public function __construct(public string $slug, public string $revision)
    {
    }
}
