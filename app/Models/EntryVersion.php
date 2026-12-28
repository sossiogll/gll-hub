<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HoldsFieldFiles;
use Gll\Hub\Contracts\Source\BodyFormat;
use Gll\Hub\Contracts\Support\Fingerprint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Spatie\MediaLibrary\HasMedia;

/**
 * A content in one language: its texts, its address, and where they come from. `fields` and `curated` hold only the
 * values of translatable fields, and the files of such Media fields live here.
 *
 * @property array<string, mixed> $fields
 * @property array<string, mixed> $curated
 */
class EntryVersion extends Model implements HasMedia
{
    use HoldsFieldFiles;
    use SoftDeletes;

    protected $fillable = [
        'entry_id', 'type', 'language', 'slug', 'title', 'summary', 'body', 'body_format', 'fields', 'curated',
        'is_original', 'published', 'canonical_url',
    ];

    protected $attributes = [
        'body_format' => 'markdown',
        'fields' => '[]',
        'curated' => '[]',
        'is_original' => false,
        'original_at_source' => false,
        'published' => false,
        'language_corrected' => false,
    ];

    protected static function booted(): void
    {
        static::saving(static function (EntryVersion $version): void {
            $version->text_hash = self::hashOfText($version->title, $version->summary, $version->body, $version->fields, $version->curated);
        });
    }

    /**
     * What a translation is a translation of. Not the source's fingerprint, which also changes for what is not text.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $curated
     */
    public static function hashOfText(string $title, ?string $summary, ?string $body, array $fields, array $curated): string
    {
        ksort($fields);
        ksort($curated);

        return Fingerprint::of($title, $summary, $body, json_encode($fields, JSON_THROW_ON_ERROR), json_encode($curated, JSON_THROW_ON_ERROR));
    }

    protected function casts(): array
    {
        return [
            'fields' => 'array',
            'curated' => 'array',
            'body_format' => BodyFormat::class,
            'is_original' => 'boolean',
            'original_at_source' => 'boolean',
            'published' => 'boolean',
            'language_corrected' => 'boolean',
            'source_updated_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    /**
     * What readers may see: a published version of a content whose date has come.
     *
     * @param Builder<EntryVersion> $query
     * @return Builder<EntryVersion>
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query
            ->join('entries', 'entries.id', '=', 'entry_versions.entry_id')
            ->whereNull('entries.deleted_at')
            ->where('entries.published_at', '<=', now())
            ->where('entry_versions.published', true)
            ->select('entry_versions.*');
    }

    /**
     * No source instance = the person owns every column. A version whose instance was deleted becomes hand-written
     * too: the content is kept, and nothing is left to overwrite it.
     */
    public function isHandWritten(): bool
    {
        return $this->source_instance_id === null;
    }

    /** The original of a content written here is not one, though a person wrote it too. */
    public function isTranslationByHand(): bool
    {
        return $this->isHandWritten() && ! $this->is_original;
    }

    /** The original's text is no longer the one a person confirmed this translation against. */
    public function isToReview(EntryVersion $original): bool
    {
        return $this->isTranslationByHand() && $this->translated_from !== null && $this->translated_from !== $original->text_hash;
    }

    /**
     * The same as isToReview(), for a list.
     *
     * @param Builder<EntryVersion> $query
     * @return Builder<EntryVersion>
     */
    public function scopeToReview(Builder $query): Builder
    {
        return $query
            ->whereNull('entry_versions.source_instance_id')
            ->where('entry_versions.is_original', false)
            ->whereExists(static fn (QueryBuilder $original) => $original
                ->from('entry_versions as original')
                ->whereColumn('original.entry_id', 'entry_versions.entry_id')
                ->where('original.is_original', true)
                ->whereColumn('original.text_hash', '!=', 'entry_versions.translated_from'));
    }

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class)->withTrashed();
    }

    /** @return BelongsTo<SourceInstance, $this> */
    public function sourceInstance(): BelongsTo
    {
        return $this->belongsTo(SourceInstance::class);
    }

    /** @return HasOne<Draft, $this> what a program wrote here, while no person has taken it over */
    public function openDraft(): HasOne
    {
        return $this->hasOne(Draft::class)->whereNull('taken_over_at');
    }

    /** Who holds the files of a Media field shown with this version: itself, or the content. */
    public function holderOf(string $collection): Entry|self
    {
        return $this->getMediaCollection($collection) === null ? $this->entry : $this;
    }

    public function registerMediaCollections(): void
    {
        $this->addFieldCollections(translatable: true);
    }
}
