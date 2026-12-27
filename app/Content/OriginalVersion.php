<?php

declare(strict_types=1);

namespace App\Content;

use App\Content\Reading\Languages;
use App\Models\EntryVersion;

/**
 * Keeps exactly one version of a content marked as the original: the one its source says, else the one in the
 * installation's main language, else the oldest. A version written here is the original only of a content that comes
 * from nowhere else.
 *
 * Call it with the header locked, after any change to which versions there are.
 */
final class OriginalVersion
{
    public function __construct(private readonly Languages $languages)
    {
    }

    /**
     * @param int|null $fresh the version whose values the caller holds
     * @return int the original's id
     */
    public function settle(int $entryId, ?int $fresh = null): int
    {
        $versions = EntryVersion::where('entry_id', $entryId)
            ->orderBy('id')
            ->get(['id', 'language', 'is_original', 'original_at_source', 'source_instance_id']);
        $main = $this->languages->default();

        $candidates = $versions->whereNotNull('source_instance_id');
        $original = $candidates->isEmpty()
            ? $versions->firstWhere('is_original', true) ?? $versions->first()
            : $candidates->firstWhere('original_at_source', true) ?? $candidates->firstWhere('language', $main) ?? $candidates->first();

        EntryVersion::withTrashed()->where('entry_id', $entryId)->where('is_original', true)->whereKeyNot($original->id)->toBase()->update(['is_original' => false]);
        if (! $original->is_original) {
            // The content's own values still are the previous original's. Without a fingerprint the next sync writes
            // this version again, and they become its own.
            $stale = $original->id === $fresh ? [] : ['fingerprint' => null];
            EntryVersion::whereKey($original->id)->toBase()->update(['is_original' => true] + $stale);
        }

        return $original->id;
    }
}
