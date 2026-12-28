<?php

declare(strict_types=1);

namespace App\Models;

enum DraftState: string
{
    /** The program can still replace it. */
    case Open = 'draft';
    /** A person saved it, and it is theirs. */
    case TakenOver = 'taken_over';
    /** Readers see it. */
    case Published = 'published';
    /** It is in the bin, or its content is. */
    case Discarded = 'discarded';
}
