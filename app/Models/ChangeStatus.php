<?php

declare(strict_types=1);

namespace App\Models;

enum ChangeStatus: string
{
    case Waiting = 'waiting';
    case Running = 'running';
    case Done = 'done';
    /** Nothing changed: `problem` and `message` say why. */
    case Failed = 'failed';
}
