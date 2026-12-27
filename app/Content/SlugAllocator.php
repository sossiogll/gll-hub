<?php

declare(strict_types=1);

namespace App\Content;

use App\Models\EntryVersion;
use Closure;

/**
 * Picks the first free slug for a type and language: "title", then "title-2"...
 * The unique index (type, language, slug) stays the judge, since two writers can
 * pick the same slug at once; this only makes losing that race rare.
 */
class SlugAllocator
{
    public function free(string $type, string $language, string $base): string
    {
        // Versions in the bin keep their slug: the index still counts them.
        $taken = EntryVersion::withTrashed()
            ->where('type', $type)
            ->where('language', $language)
            ->where(fn ($q) => $q->where('slug', $base)->orWhere('slug', 'like', $base . '-%'))
            ->pluck('slug')
            ->flip();

        $slug = $base;
        for ($n = 2; $taken->has($slug); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    /**
     * Stores with a free slug, choosing again when another writer claimed it first.
     *
     * @template T
     * @param Closure(string): T $store writes with the slug it is given and returns what to hand back
     * @return T
     */
    public function claim(string $type, string $language, string $base, Closure $store): mixed
    {
        return LostRace::retry(
            fn (): mixed => $store($this->free($type, $language, $base)),
            "No free slug for \"{$base}\"",
        );
    }
}
