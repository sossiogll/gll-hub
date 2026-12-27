<?php

declare(strict_types=1);

namespace App\Http\Api;

/** How a reader names one entry: its type and its slug, in any language. */
final readonly class Address
{
    public function __construct(public string $type, public string $slug)
    {
    }
}
