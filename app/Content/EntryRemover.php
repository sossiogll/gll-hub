<?php

declare(strict_types=1);

namespace App\Content;

use App\Models\Entry;
use App\Models\EntryVersion;
use Illuminate\Support\Facades\DB;

/**
 * Puts in the bin what a source no longer has. A content goes with the last version a source gives of it, translations
 * written here included; they keep their state, so they come back with it when a source lists it again.
 */
final class EntryRemover
{
    private const CHUNK = 500;

    public function __construct(private readonly OriginalVersion $originals)
    {
    }

    /**
     * @param list<string> $externalIds
     * @return int how many entries of the source were removed
     */
    public function remove(int $instanceId, array $externalIds): int
    {
        $removed = 0;
        foreach (array_chunk($externalIds, self::CHUNK) as $chunk) {
            $byContent = EntryVersion::where('source_instance_id', $instanceId)
                ->whereIn('external_id', $chunk)
                ->get(['id', 'entry_id'])
                ->groupBy('entry_id');
            foreach ($byContent as $entryId => $versions) {
                $removed += $this->removeVersions($entryId, $versions->modelKeys());
            }
        }

        return $removed;
    }

    /**
     * Removes the instance's entries that are not in $seen: only valid after a complete listing.
     *
     * @param list<string> $seen external ids the source returned
     */
    public function removeUnseen(int $instanceId, array $seen): int
    {
        $live = EntryVersion::where('source_instance_id', $instanceId)->pluck('external_id')->all();

        return $this->remove($instanceId, array_values(array_map('strval', array_diff($live, $seen))));
    }

    /** @param list<int> $versionIds */
    private function removeVersions(int $entryId, array $versionIds): int
    {
        return DB::transaction(function () use ($entryId, $versionIds): int {
            $entry = Entry::withTrashed()->lockForUpdate()->findOrFail($entryId);
            $removed = EntryVersion::whereKey($versionIds)->delete();

            if ($entry->versions()->whereNotNull('source_instance_id')->exists()) {
                $this->originals->settle($entry->id);
            } else {
                $entry->delete();
            }

            return $removed;
        });
    }
}
