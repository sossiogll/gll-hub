<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * That a program wrote a version, and whether a person took it over since. The text is the version's.
 */
class Draft extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'program', 'entry_version_id'];

    protected function casts(): array
    {
        return ['taken_over_at' => 'datetime'];
    }

    /** @return BelongsTo<EntryVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(EntryVersion::class, 'entry_version_id')->withTrashed();
    }

    public function state(): DraftState
    {
        return match (true) {
            $this->version->trashed() || $this->version->entry->trashed() => DraftState::Discarded,
            EntryVersion::visible()->whereKey($this->entry_version_id)->exists() => DraftState::Published,
            $this->taken_over_at !== null => DraftState::TakenOver,
            default => DraftState::Open,
        };
    }

    /**
     * Those that wait for a person.
     *
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('taken_over_at')->whereHas(
            'version',
            static fn (Builder $version): Builder => $version->whereNull('entry_versions.deleted_at')->whereHas('entry', static fn (Builder $entry): Builder => $entry->whereNull('entries.deleted_at')),
        );
    }
}
