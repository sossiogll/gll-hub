<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HoldsFieldFiles;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;

/**
 * The header of a content: what it is in whatever language it is read. Its texts are in its versions, one per language
 * (EntryVersion).
 *
 * `fields` holds the values the source owns (they follow the original version), `curated` the values the person owns (a
 * sync never touches them); of both, only those of fields that are not translatable. The files of such Media fields
 * live here too, plus `thumbnail`.
 *
 * @property array<string, mixed> $fields
 * @property array<string, mixed> $curated
 */
class Entry extends Model implements HasMedia
{
    use HoldsFieldFiles;
    use SoftDeletes;

    public const THUMBNAIL = 'thumbnail';

    protected $fillable = ['type', 'translation_key', 'fields', 'curated', 'published_at', 'author_id'];

    protected $attributes = [
        'fields' => '[]',
        'curated' => '[]',
    ];

    protected static function booted(): void
    {
        // The database would cascade to the versions, and leave their files behind.
        static::forceDeleting(static fn (Entry $entry) => $entry->versions()->withTrashed()->get()->each->forceDelete());
    }

    protected function casts(): array
    {
        return [
            'fields' => 'array',
            'curated' => 'array',
            'published_at' => 'datetime',
        ];
    }

    /** The content no longer comes from anywhere: the person owns all of it. */
    public function isHandWritten(): bool
    {
        return $this->originalVersion === null || $this->originalVersion->isHandWritten();
    }

    /** @return HasMany<EntryVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(EntryVersion::class);
    }

    /**
     * The version the others are translated from. Still there when the content is in the bin.
     *
     * @return HasOne<EntryVersion, $this>
     */
    public function originalVersion(): HasOne
    {
        return $this->hasOne(EntryVersion::class)->withTrashed()->where('is_original', true);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return HasMany<EntryReference, $this> */
    public function references(): HasMany
    {
        return $this->hasMany(EntryReference::class);
    }

    /** @return HasMany<EntryReference, $this> the links other contents have to this one */
    public function referencedBy(): HasMany
    {
        return $this->hasMany(EntryReference::class, 'target_entry_id');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::THUMBNAIL)->singleFile();
        $this->addFieldCollections(translatable: false);
    }
}
