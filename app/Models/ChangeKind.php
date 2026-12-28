<?php

declare(strict_types=1);

namespace App\Models;

enum ChangeKind: string
{
    /** Also a change of version of a package that is there. */
    case Install = 'install';
    case Remove = 'remove';
}
