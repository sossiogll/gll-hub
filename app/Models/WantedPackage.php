<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A package that was asked for, at the version it was installed. What it needs is not here: Composer brings it.
 *
 * @property string $name
 * @property string $version
 * @property string|null $left_out why it is not in use, when it no longer fits the core
 */
class WantedPackage extends Model
{
    protected $primaryKey = 'name';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['name', 'version', 'left_out'];
}
