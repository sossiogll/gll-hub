<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change of the installed packages that a person asked for in the panel, and how it ended.
 *
 * @property ChangeKind $kind
 * @property string $package
 * @property string|null $version the one asked for, then the one installed
 * @property ChangeStatus $status
 * @property string|null $problem a stable code
 * @property string|null $message the details, for a person
 */
class PackageChange extends Model
{
    protected $fillable = ['kind', 'package', 'version', 'status', 'problem', 'message', 'requested_by', 'finished_at'];

    protected function casts(): array
    {
        return ['kind' => ChangeKind::class, 'status' => ChangeStatus::class, 'finished_at' => 'datetime'];
    }

    /**
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeUnfinished(Builder $query): Builder
    {
        return $query->whereIn('status', [ChangeStatus::Waiting, ChangeStatus::Running]);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
