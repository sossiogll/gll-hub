<?php

declare(strict_types=1);

namespace App\Content;

use App\Models\Entry;
use App\Models\EntryVersion;
use Gll\Hub\Contracts\Source\RemoteMedia;

/**
 * Removes the files a source no longer names. Without it a field that holds several files only grows: a source that
 * links a file by version names a new URL at every version. A file a person uploaded has no source URL and stays.
 */
final class RemoteMediaPruner
{
    /** @param list<RemoteMedia> $current the complete set the source names now for what this version holds */
    public function keepOnly(StoredVersion $stored, array $current): void
    {
        $kept = [];
        foreach ($current as $media) {
            $kept["{$media->field} {$media->url}"] = true;
        }

        $holders = [EntryVersion::find($stored->versionId), $stored->original ? Entry::find($stored->entryId) : null];
        foreach (array_filter($holders) as $holder) {
            foreach ($holder->media as $file) {
                $url = $file->getCustomProperty('source_url');
                if ($url !== null && ! isset($kept["{$file->collection_name} {$url}"])) {
                    $file->delete();
                }
            }
        }
    }
}
